# Enrolment Sync — Work Log

Running record of what was done and by whom (me / AI). Source material for
`AI_USAGE.md` and `DECISIONS.md` at submission time. Tracked in git so the
AI-assisted process is visible in the history.

---

## Status

### Deliverables
- [x] Git repo initialised in `enrolment-sync/` (history must show incremental work)
- [ ] Import core (PHP 8.4, shared by CLI / API / UI / MCP)
- [ ] `php bin/sync create-schema`
- [ ] `php bin/sync import --file <csv> [--dry-run] [--format=json|text]`
- [ ] HTTP API (PHP)
- [ ] Web UI (React + TS + Vite): upload → preview w/ filters → apply → result → rejects.csv
- [ ] `docker compose up` starts everything (db, api, web)
- [ ] Automated tests (PHP + UI)
- [ ] README.md
- [ ] DECISIONS.md
- [ ] AI_USAGE.md
- [ ] Optional: MCP server (stdio) — `preview_import` / `apply_import` with preview token

### Hard requirements to verify before submitting
- [ ] Dry-run JSON is exactly `{"rows":[{"line":1,"action":"create","reason":"ok"}]}`
- [ ] `line` = 1-based data row, header excluded
- [ ] Dry run writes nothing to the DB
- [ ] 200,000-row file imports with `memory_limit=128M`
- [ ] Re-importing the same file changes nothing
- [ ] Two concurrent imports don't corrupt data
- [ ] Timestamps stored in UTC (input is Pacific/Auckland local, no offset)
- [ ] Emails normalised; names normalised
- [ ] Older `source_updated_at` never overwrites newer stored data
- [ ] DB credentials from env, never hard-coded
- [ ] Code follows `docs/CONVENTIONS.md` (PSR-12, `strict_types`, no global state, TS strict)

### Expected dry-run result for `sample/enrolments_sample.csv` (empty DB)
| Data row | Action | Reason | Why |
|---|---|---|---|
| 5 | skip | invalid_email | `john@example.com@example.com` |
| 10 | skip | missing_field | empty `last_name` |
| 15 | conflict | role_conflict_in_file | `user15@…` ENG120 assistant |
| 16 | conflict | role_conflict_in_file | `USER15@…` ENG120 teacher (same email once lower-cased) |
| all other 32 | create | ok | |

---

## Decisions (user calls, follow the brief to the letter where possible)

Framing for AI_USAGE.md: AI flagged these as open questions; the resolutions are mine.
(AI did not pre-decide them; it only assumed amb. #5, #14, #15 below.)

| # | Topic | Resolution | Status |
|---|---|---|---|
| D1 | Enrolment in DB but absent from new file | **Keep it.** No deletes: an import only adds/updates what the file contains. "DB must match the file" read as "every valid row in the file is reflected in the DB", not a full snapshot. Supported by the action list having no `delete`. DECISIONS.md must call out that this departs from the literal wording. | Resolved |
| D2 | Invalid role value (e.g. `tutor`) | **`skip` / `missing_field`** (a required field without a valid value). Validation failure, so the row takes no part in later checks. (User first proposed `role_conflict_in_file`; changed after AI noted it's defined as a between-row conflict.) | Resolved |
| D3 | Later duplicate row has *newer* `source_updated_at` | Brief literally: first occurrence wins, later row → `skip` / `duplicate_in_file`. (Separate from D1: this is within one file.) | Resolved (brief-literal) |
| D4 | Precedence of in-file checks | **Validation → key check → role conflict.** Key check: same email+course+role as the first occurrence → `stale_source` if older, else `duplicate_in_file` (both `skip`). Then `role_conflict_in_file` (`conflict`). A same-role duplicate inside a role-conflict group is `skip`, not `conflict`. (User first proposed duplicate → stale; changed after AI noted stale would be unreachable.) | Resolved |
| D5a | Non-existent Auckland local time (DST spring-forward gap) | User: `bad_date`. Needs an explicit check: PHP `DateTime` silently shifts these forward instead of erroring. | Resolved |
| D5b | Ambiguous Auckland local time (DST fall-back, occurs twice) | **Accept; use the first occurrence (NZDT, +13:00).** | Resolved |

## Open ambiguities (candidates for DECISIONS.md)

1. **Removals**: "DB must match the file" implies deleting enrolments not in the file, but the action list has no `delete`. How are removals shown in the preview? Is a file a full snapshot or scoped to its courses?
2. **Invalid role/status values** (e.g. `tutor`, `Student`): no matching reason code. Map to an existing code or normalise case?
3. **Duplicate where the later row is newer**: "first occurrence wins" discards newer data, which cuts against the "never overwrite with older data" rule.
4. **Precedence**: when an email+course group has a role conflict and also same-role duplicates, does `role_conflict_in_file` override `duplicate_in_file`/`stale_source`?
5. **Equal `source_updated_at`** on a duplicate → `duplicate_in_file` (assumed).
6. **DST**: Auckland local times that don't exist (spring forward) or occur twice (fall back).
7. **Timestamps carrying an offset/`Z`** despite "no offset"; other ISO-8601 variants (date-only, fractional seconds, space separator).
8. **Name normalisation**: trim/collapse whitespace/NFC vs title-casing (breaks `O'Brien`, `McDonald`, macrons).
9. **Same email, different names** across rows: which name is stored?
10. **Email normalisation** scope: trim + lowercase only (no Gmail dot/plus folding).
11. **Required fields**: is `ends_at` required? Is `starts_at == ends_at` valid?
12. **Extra columns** (sample has `notes`), column order, header casing, BOM, delimiter, encoding across "several exporting systems".
13. **Malformed CSV rows** (wrong column count, unterminated quote): which reason code? Is `line` the record index or physical line when quoted fields contain newlines?
14. **Stale vs DB**: `stale_source` against stored data → action `skip` (assumed).
15. **rejects.csv contents**: only validation skips + conflicts, or also duplicates/stale?
16. **Preview → apply drift**: DB may change between preview and apply.
17. Unspecified: `--format=text` layout, exit codes, HTTP API endpoints, `create-schema` idempotency.

## Technical notes
- `php:8.4-cli` image lacks `pdo_pgsql`; compose needs a small Dockerfile for the api service.
- Memory: stream with `fgetcsv`, never load the whole file. Role-conflict detection needs to know the whole group before classifying earlier rows → second pass or a Postgres staging table.
- Concurrency: transaction + `pg_advisory_xact_lock` (or similar) around apply.
- Idempotency: upsert only when values differ and incoming `source_updated_at` is newer.

---

## AI corrections log (feeds AI_USAGE.md)
_Record each time AI output was wrong and how it was caught._

| Date | What AI produced | What was wrong | How I noticed | Fix |
|---|---|---|---|---|
| | | | | |

---

## Session log

### 2026-12-15 — Session 1: Brief analysis
- **AI**: Read the challenge PDF and starter files (`README.md`, `docker-compose.yml`, `docs/CONVENTIONS.md`, `sample/enrolments_sample.csv`).
- **AI**: Produced summary report (in chat), expected sample dry-run output, ambiguity list, and this log.
- **Not done yet**: no code written, no git repo created, nothing built or run.
- **Next**: decide on ambiguities 1–4, agree architecture/plan, `git init`.

### 2026-12-15 — Session 2: Resolving ambiguities
- **User**: Gave resolutions for removals, invalid role, newer duplicates, precedence, DST (see Decisions D1–D5).
- **AI**: Pointed out three issues:
  - The answers on removals and newer duplicates contradict each other (D1).
  - The newer-duplicates answer was about a different case: duplicates within one file, not across imports (D3).
  - Checking duplicate before stale would mean `stale_source` never fires (D4).
- **AI**: Recorded decisions and their status in this log.
- **User**: Confirmed D1 (keep), D2 (`missing_field`), D4 (stale before duplicate), D5b (first occurrence). Initialised git in `enrolment-sync/`.
- **AI**: Moved this log into `enrolment-sync/` so git tracks it. Nothing committed.
- **Next**: decide the remaining ambiguities (#5–#17 below, plus name normalisation); agree on the architecture and commit plan.

### 2026-12-15 — Session 3: Commit workflow
- **User**: Commits are authored by me, with no AI co-author trailer. AI owns commit hygiene: it splits batched changes into logical commits (one logical change per commit), following `docs/CONVENTIONS.md`.
- **AI**: Committed the untouched starter files (`a0aeaef`), then this log as a separate commit.
- **AI**: Added remote `origin` → https://github.com/nneddk/enrollment-sync.git (empty at the time). Renamed local branch `master` → `main`. Not pushed yet (user: hold off pushing).
- **AI**: Git warned that LF line endings will become CRLF because `core.autocrlf` is on. CRLF endings would break the `bin/sync` shebang and shell scripts inside the Linux containers. Add a `.gitattributes` forcing LF before writing any scripts.
