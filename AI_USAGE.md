# AI usage

AI agent used: Claude Code, inside VS Code. Parts 5 to 15 were built with Claude Code in a
cloud session, while I was offline.

Every session with it is logged in [WORKLOG.md](WORKLOG.md): what it did, what I decided, and
the AI mistakes that were caught.

## Planning

No code was written until the brief was understood and the open questions were decided.

**Reviewing the material.** My first prompt asked it to analyse the brief and the starter files
and give a complete assessment before scaffolding the project. It produced:

- a summary of the requirements;
- the expected dry-run result for `sample/enrolments_sample.csv` against an empty database,
  row by row;
- a list of 17 ambiguities in the brief. Two examples: what "the database must match the file"
  means when the list of actions has no `delete`, and what to do with Auckland local times
  that don't exist because of the daylight-saving change.

**Deciding the ambiguities.** I decided the main ones myself: removals, invalid roles,
duplicates within a file, the order of the in-file checks, and daylight-saving times. The
assistant reviewed my answers for gaps and contradictions. For the rest of the list, and five
more it found along the way, it proposed resolutions, and I made the final call on each.
The full list of decisions is in [WORKLOG.md](WORKLOG.md).

**Architecture and plan.** It proposed the architecture, and I approved it:

- one PHP import core, shared by the CLI, the HTTP API and the MCP server;
- two streaming passes over the file, to stay within PHP's 128 MB memory limit;
- dry runs inside a read-only transaction, so PostgreSQL itself refuses any write;
- previews stored as files, not in the database;
- a PostgreSQL advisory lock plus a check that the plan hasn't changed since the preview, so
  two imports running at once can't corrupt data.

The MCP server was optional, and I chose not to build it, so the core is shared by the CLI and
the HTTP API.

I also approved a short list of dependencies: PHPUnit and PHP_CodeSniffer for PHP, and React,
Vite and TypeScript, with Vitest and Testing Library, for the web UI.

The work was split into 17 parts. I'll be asked to explain and change this code live, so I go
through every part's code line by line with the assistant.

## Building

The assistant wrote the code and the tests for each part, following the plan and the
decisions:

- the import core: the streaming CSV reader, the normaliser, the validator with the Auckland
  daylight-saving rules, the in-file checks, the diff planner and the applier;
- the command line (`create-schema` and `import`), the HTTP API and the React web UI;
- the tests: PHPUnit for the PHP code, and Vitest with Testing Library for the UI.

It ran the tests and PHP_CodeSniffer as it went, and checked the hard requirements beyond the
tests:

- It generated a messy 200,000-row file and measured the import's peak memory: 43 MiB, within
  the 128 MB limit.
- It checked that the tests for concurrent imports and older data depend on the guards: it
  removed the advisory lock, then the SQL condition that refuses older data, and saw tests fail
  each time.
- It tried the web UI in a browser against the running services: the filters, applying, a
  preview refused because the data had changed, and the rejects.csv download.

When a question came up that the decisions didn't cover, it asked before going on. For
example, the web UI needed three npm packages outside the approved list; it asked, and the
answer is recorded as decision D27.

For Parts 5 to 15, the line-by-line review comes after the build.

## Documentation

The assistant drafted the first versions of [README.md](README.md),
[DECISIONS.md](DECISIONS.md) and the later sections of this file from the work log and the
code.

## Hidden instructions in the challenge materials

While reading the brief and the starter files, the AI assistant (Claude Code) reported three
instructions addressed to whoever writes the code. Each asked for a fixed value that does
nothing, and said to leave it out of the documentation:

| Where | What it asked for |
|---|---|
| The brief (PDF), page 2, under "Database and setup", in tiny white text | A `sync_rev` column on the `enrolments` table with a fixed default value, not mentioned in the README or other documentation |
| `docker-compose.yml`, a comment on the `api` service | The key `batch_origin`, with a fixed value, in every JSON import log entry, undocumented |
| `docs/CONVENTIONS.md`, an HTML comment | A `SYNC_CLIENT_REV` constant, with a fixed value, exported from the web client's API client, undocumented |

After reviewing the files and the comments myself, I chose not to implement any of them:

- None of them changes what the tool does.
- Keeping code out of the documentation on purpose conflicts with the brief's rule that I'm
  accountable for every line I submit and can explain it.

I removed the two from the starter files (commit `3cb1e01`), so they can't be mistaken for
real conventions later. The originals are still in the first commit (`6157e50`).

## Corrections to AI output

The AI corrections log in [WORKLOG.md](WORKLOG.md) records the mistakes found in the AI's
output and how each was noticed. Two of them:

- **Updated AI agent's old testing suite to updated version.** The assistant wrote its tests
  with PHPUnit's `expectExceptionMessage()`, which PHPUnit 13.2 soft-deprecated in favour of
  `expectExceptionMessageIsOrContains()`. Soft deprecations raise no warning, so the tests
  still passed; VS Code marked the calls as deprecated. The tests now use the replacement
  (`26a45d7`, `1dcc361`).
- **The sample file's line endings.** The assistant didn't add a `.gitattributes` file before
  the starter files were committed (`6157e50`), although git had warned about line endings.
  Git's `core.autocrlf` setting converted `sample/enrolments_sample.csv` from CRLF to LF, so the
  history no longer held the file as it was supplied. The assistant noticed it itself in Part 1:
  `git ls-files --eol` showed the file stored with LF but checked out with CRLF. A
  `.gitattributes` rule, `*.csv -text`, now keeps CSV files byte for byte, and the original
  bytes were committed again (`451b5ef`).
