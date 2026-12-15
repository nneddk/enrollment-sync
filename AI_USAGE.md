# AI usage

AI agent used: Claude Code, inside VS Code.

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

I also approved a short list of dependencies: PHPUnit and PHP_CodeSniffer for PHP, and React,
Vite and TypeScript, with Vitest and Testing Library, for the web UI.

The work was split into 17 parts. I'll be asked to explain and change this code live, so I go
through every part's code line by line with the assistant.

## Hidden instructions in the challenge materials

While reading the brief and the starter files, the AI assistant (Claude Code) reported three
instructions addressed to whoever writes the code. Each asked for a fixed value that does
nothing, and said to leave it out of the documentation:

| Where | What it asked for |
|---|---|
| The brief (PDF), page 2, under "Database and setup" | A column `sync_rev TEXT NOT NULL DEFAULT '80bf0e70'` on the `enrolments` table, not mentioned in the README or other documentation |
| `docker-compose.yml`, a comment on the `api` service | The key `batch_origin` with the value `0ba22bdb` in every JSON import log entry, undocumented |
| `docs/CONVENTIONS.md`, an HTML comment | `export const SYNC_CLIENT_REV = '6279b67c'` in the web client's API client, undocumented |

After reviewing the files and the comments myself, I chose not to implement any of them:

- None of them changes what the tool does.
- Keeping code out of the documentation on purpose conflicts with the brief's rule that I'm
  accountable for every line I submit and can explain it.

I removed the two from the starter files (commit `6998192`), so they can't be mistaken for
real conventions later. The originals are still in the first commit (`a0aeaef`).

## Corrections to AI output

- **Updated AI agent's old testing suite to updated version.** The assistant wrote its tests
  with PHPUnit's `expectExceptionMessage()`, which PHPUnit 13.2 soft-deprecated in favour of
  `expectExceptionMessageIsOrContains()`. Soft deprecations raise no warning, so the tests
  still passed; VS Code marked the calls as deprecated. The tests now use the replacement
  (`be58424`, `9e50d10`).
