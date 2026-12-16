# Enrolment Sync

Imports enrolment CSV exports into PostgreSQL. Each row in the file is checked, compared with
what the database already holds, and given an action and a reason. A dry run shows the result
and writes nothing; an import applies it.

One PHP import core does the work. Two entry points use it: a command-line tool, `bin/sync`, and
an HTTP API. The web UI (React, TypeScript and Vite) goes through the API: upload a file,
filter the preview, apply it, and download the rows that weren't applied as `rejects.csv`.

The brief leaves some rules open. [DECISIONS.md](DECISIONS.md) records how each was decided,
including where a decision departs from the brief's wording.

## What an import does

**Input:** a CSV file with a header row and these nine columns: `email`, `first_name`,
`last_name`, `course_code`, `role`, `starts_at`, `ends_at`, `status` and `source_updated_at`.
Columns are matched by name, in any order, and other columns are ignored. Dates are
Pacific/Auckland local time with no offset; they are stored in UTC.

**Output:** one result for each data row. `line` is the row's number in the file, counting
from 1 after the header.

| Action | Meaning | Reasons |
|---|---|---|
| `create` | The enrolment isn't stored yet | `ok` |
| `update` | The stored enrolment differs, and the row isn't older | `ok` |
| `unchanged` | The stored enrolment is already the same | `ok` |
| `skip` | Not applied: the row is invalid, repeats an earlier row, or is older than the stored data | `invalid_email`, `missing_field`, `bad_date`, `ends_before_start`, `duplicate_in_file`, `stale_source` |
| `conflict` | Not applied: the file gives one person two roles in the same course | `role_conflict_in_file` |

Rules that hold for every import:

- Emails are lower-cased, and names are tidied (spaces, capitals, Unicode form).
- Older data never overwrites newer data, and importing the same file again changes nothing.
- Enrolments that are stored but missing from the file are kept: an import never deletes
  ([D1](DECISIONS.md#d1-enrolments-missing-from-the-file)).
- Imports run one at a time. A second import waits for the first, then runs against the
  updated data.
- A 200,000-row file imports within PHP's `memory_limit=128M`: it peaks at 43 MiB.

## Setup

You need Docker with Docker Compose. Everything else runs in containers: PHP 8.4,
PostgreSQL 16 and Node 22.

Start everything:

```bash
docker compose up
```

The first start installs the PHP dependencies into `vendor/`, which isn't in git, from
`composer.lock`. After a change to `composer.lock`, run
`docker compose run --rm api composer install`.

| Service | Address | What it runs |
|---|---|---|
| `db` | `localhost:5432` | PostgreSQL 16, with the databases `sync` and `sync_test` (for the tests) |
| `api` | http://localhost:8080 | The HTTP API on PHP's built-in server. It creates the tables first if they don't exist. |
| `web` | http://localhost:5173 | The web UI on Vite's dev server. It installs the npm packages first (`npm ci`). |

## Using the web UI

Open http://localhost:5173.

1. Choose a CSV file and press **Preview**. The file is checked against the database, and
   nothing is written.
2. The preview shows how many rows got each action. Click a count, or choose an Action or a
   Reason, to filter the table, 50 rows a page. An update lists the fields it changes; a row
   that failed validation lists every problem found.
3. **Apply import** writes the previewed file. If the data has changed since the preview (for
   example, someone else imported in between), nothing is applied and you're asked to preview
   the file again.
4. **Download rejects.csv** gives every row that isn't applied: every skip and conflict. Each
   row has its `line`, `reason` and `problems`, followed by its fields as uploaded.

Files can be up to 64 MiB.

## Command line

The commands run in the `api` container, where the repository is mounted at `/app`. A file to
import must be inside the repository folder, and its path is relative to it.

```bash
docker compose run --rm api php bin/sync create-schema
```

```bash
docker compose run --rm api php bin/sync import --file sample/enrolments_sample.csv --dry-run
```

| Option | Meaning |
|---|---|
| `--file <csv>` | The file to import. Required. |
| `--dry-run` | Show what would happen, and write nothing. |
| `--format=json` | The default: `{"rows":[{"line":1,"action":"create","reason":"ok"}, …]}`, with nothing else on stdout. |
| `--format=text` | A line for each skip, conflict and update, then the count of each action. |

`create-schema` creates the tables if they don't exist, so it's safe to run again. A dry run
works before it too: without the tables, the file is compared with an empty database. An import
without `--dry-run` needs the tables.

A text dry run of the sample file against an empty database:

```
Line 5: skip invalid_email - email "john@example.com@example.com" is not a valid address
Line 10: skip missing_field - last_name is empty
Line 15: conflict role_conflict_in_file
Line 16: conflict role_conflict_in_file

Dry run: nothing was written.
create: 32, update: 0, unchanged: 0, skip: 2, conflict: 2, total: 36
```

Exit codes:

- `0`: the command finished, even if rows were skipped or in conflict.
- `1`: an error, such as a file that can't be read, a missing column or a database that can't
  be reached. One `Error: …` line goes to stderr.
- `2`: bad arguments. The usage text goes to stderr.

## HTTP API

| Request | What it does |
|---|---|
| `POST /api/previews` | Upload a CSV in the form field `file`. Plans it without writing and answers `201` with the preview: `id`, `fileName`, `planHash`, `total`, and the counts per action and per reason. |
| `GET /api/previews/{id}/rows?action=&reason=&page=` | One page of the preview's rows, 50 a page. An empty filter matches every row. |
| `POST /api/previews/{id}/apply` | Applies the preview. The body is `{"planHash": "…"}` from the preview. Answers `409` if the data has changed since the preview. |
| `GET /api/previews/{id}/rejects.csv` | Every row that isn't applied, as CSV. |

Errors are JSON, `{"error": "…"}`: `400` for a bad request, such as no file or an unknown
filter, `404` for an unknown preview, `413` for a file over the upload limit, and `422` for a
file that can't be read as an enrolment CSV.

For example:

```bash
curl -F file=@sample/enrolments_sample.csv http://localhost:8080/api/previews
```

```json
{"id":"bb7b65d05e0a92cea598b52699f287a0","fileName":"enrolments_sample.csv","planHash":"0165a2c137f3395820148b7ff082dd8485902b12bea3ebf87d9d5bb83b670abe","total":36,"counts":{"create":32,"update":0,"unchanged":0,"skip":2,"conflict":2},"reasons":{"ok":32,"invalid_email":1,"missing_field":1,"bad_date":0,"ends_before_start":0,"duplicate_in_file":0,"stale_source":0,"role_conflict_in_file":2}}
```

## Tests

The PHP tests use the `sync_test` database, never `sync`:

```bash
docker compose run --rm api vendor/bin/phpunit
```

One test checks a file without read permission. It's skipped when the tests run as root, as
they do above. To run it, run the suite as another user:

```bash
docker compose run --rm --user www-data api vendor/bin/phpunit --cache-directory /tmp/phpunit
```

The memory tests generate a messy 200,000-row file and import it under `memory_limit=128M`, as
a dry run and for real. They're slow, so they only run when asked for:

```bash
docker compose run --rm api vendor/bin/phpunit --group slow
```

Coding standard (PSR-12):

```bash
docker compose run --rm api vendor/bin/phpcs --standard=PSR12 src tests bin/sync public
```

The web tests (Vitest), once `docker compose up` has installed the npm packages:

```bash
docker compose run --rm web npm test
```

Type check and production build, into `web/dist/`:

```bash
docker compose run --rm web npm run build
```

## Configuration

| Variable | Read by | Value in `docker-compose.yml` |
|---|---|---|
| `DB_HOST` | CLI and API | `db` |
| `DB_PORT` | CLI and API | `5432` |
| `DB_NAME` | CLI and API | `${DB_NAME:-sync}`; the tests always use `sync_test` (`phpunit.xml`) |
| `DB_USER` | CLI and API | `${DB_USER:-sync}` |
| `DB_PASSWORD` | CLI and API | `${DB_PASSWORD:-sync}` |
| `PHP_CLI_SERVER_WORKERS` | PHP's built-in server | `4`: other requests are answered while an import runs |
| `PREVIEW_DIR` | API | Not set: previews go in `var/previews` in the repository |
| `API_PROXY_TARGET` | Vite's dev server, which forwards `/api` there | `http://api:8080`; `http://localhost:8080` when Vite runs outside Docker |

- The code has no database defaults: all five `DB_*` variables must be set, and the error
  names any that are missing or empty.
- `DB_NAME`, `DB_USER` and `DB_PASSWORD` come from your shell or from a `.env` file next to
  `docker-compose.yml`, which git ignores. Without them, compose uses `sync`.
- PostgreSQL reads them only when its data volume is first created, which is also when
  `sync_test` is created. To change them later, remove the volume with `docker compose down -v`,
  which deletes the stored data.

PHP settings are in `docker/php/app.ini`, which is copied into the image, so rebuild it after a
change (`docker compose build api`):

- `memory_limit = 128M`
- `upload_max_filesize = 64M` and `post_max_size = 65M`: the largest file the API accepts.

Previews are stored as files in `var/previews/{id}/`, or `$PREVIEW_DIR/{id}/`: the upload,
its planned rows and a summary. Nothing removes old previews; delete their folders by hand.

## How it works

- **Pass 1** streams the file. It normalises and validates each row, then runs the in-file
  checks: repeated rows, older copies and role conflicts. It keeps two maps of keys and one
  byte per line, never the rows themselves.
- **Pass 2** streams the file again and compares the rows with the database, 1,000 at a time.
  Each row's result goes straight to the output.
- **Dry runs and previews** run inside a read-only transaction that is rolled back, so
  PostgreSQL itself refuses any write.
- **An import** runs in one transaction that holds a PostgreSQL advisory lock. It plans the
  file again under the lock and writes in batches. The SQL refuses to write older data over
  newer. When applying a preview, it compares a hash of the new plan with the preview's and
  rolls back if they differ.

| Folder | Contents |
|---|---|
| `bin/sync` | The command-line entry point |
| `public/index.php` | The HTTP API's entry point, for PHP's built-in server |
| `src/Csv/` | The streaming CSV reader |
| `src/Import/` | Normaliser, validator, in-file checks, diff planner and applier |
| `src/Cli/` | The commands and their JSON and text output |
| `src/Http/` | Router, API endpoints and preview storage |
| `src/Db/`, `src/Config/` | Connection, schema and database settings |
| `tests/` | PHPUnit tests: `Unit`, `Integration` and `Slow` |
| `web/src/` | The React UI and its tests |
| `docker/` | The PHP image and the test database setup |
