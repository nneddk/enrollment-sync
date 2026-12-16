# Decisions

The brief leaves some questions open, and in a few places two of its rules pull against each
other. For each decision below: what the brief says, the question it leaves, the decision, and
why. The numbers are the ones used in [WORKLOG.md](WORKLOG.md) and in comments in the code and
tests.

## Where a decision departs from the brief

- **[D1](#d1-enrolments-missing-from-the-file):** the brief says the database must match the
  file. An import here never deletes, so enrolments that are stored but missing from the file
  stay in the database.
- **[D4](#d4-the-order-of-the-in-file-checks):** the brief says every row in a role conflict is
  a conflict. A row that repeats an earlier row's email, course *and* role is reported as the
  repeat it is, a `skip`, even inside a role conflict.
- **[D19](#d19-what-rejectscsv-contains):** the brief asks for a rejects.csv of rows that need
  fixing. It holds every row that isn't applied, including repeated and stale rows, which
  don't.
- **[D23](#d23-hidden-instructions-in-the-challenge-materials):** page 2 of the brief, in tiny
  white text, asks for a `sync_rev` column, to be left out of the documentation. It isn't
  implemented.

Two decisions follow the brief's wording strictly where a looser reading was possible:
[D3](#d3-a-later-copy-of-a-row-is-newer) (the first occurrence of a row wins, even when a later
copy is newer) and [D8](#d8-date-formats) (a time with an offset is rejected, even though it
could be converted).

## D1. Enrolments missing from the file

- **Brief:** "The file is the source of truth: after an import, the database must match the
  file." The actions are `create`, `update`, `unchanged`, `skip` and `conflict`; there's no
  `delete`.
- **Ambiguity:** an enrolment is stored, but the new file doesn't contain it. For the database
  to match the file exactly, it would have to be deleted, but no action can report a deletion.
- **Decision:** keep it. An import only creates and updates what the file contains; it never
  deletes. "The database must match the file" is read as "every valid row in the file is
  reflected in the database", not as "the database is a full copy of the file".
- **Why:** the brief's list of actions has no `delete`. Every result in the output belongs to a
  row of the file, and a deleted enrolment has no row to report it on, so a dry run or preview
  couldn't show it.
- **Departs from the brief's wording:** yes. Read literally, matching the file would remove
  enrolments the file leaves out. This import doesn't.

## D2. A role that isn't one of the brief's

- **Brief:** a role is `student`, `teacher` or `assistant`. The reason codes have none for a
  value outside that list.
- **Ambiguity:** a row with a role such as `tutor` can't be imported, but no reason code says
  why.
- **Decision:** `skip` / `missing_field`. An unknown status is treated the same way (D12).
- **Why:** the row has no valid value for a required field. It's a validation failure, so, like
  any invalid row, it takes no part in the in-file checks (D4).

## D3. A later copy of a row is newer

- **Brief:** `duplicate_in_file` is "a later row with the same email, course and role as an
  earlier row in the same file. The first occurrence wins and the later row is skipped."
  Separately: "Never overwrite stored data with older data."
- **Ambiguity:** if a later copy has a newer `source_updated_at`, letting the first occurrence
  win throws the newer data away, against the second rule.
- **Decision:** the first occurrence wins, as the brief says. The later copy is `skip` /
  `duplicate_in_file`.
- **Why:** the brief states the rule for repeated rows directly, and decisions follow its wording
  where they can. This only applies within one file; between the file and the database, older
  data never overwrites newer (D17).

## D4. The order of the in-file checks

- **Brief:** three reasons come from comparing a row with the rest of the file.
  `duplicate_in_file` and `stale_source` are for a later row with the same email, course and
  role as an earlier one. For `role_conflict_in_file`: "rows in the same file share an email
  and course but have different roles. Every such row is a conflict."
- **Ambiguity:** a row can meet more than one of them, such as a repeat of a row that is also
  part of a role conflict. The order of the checks decides its result.
- **Decision:** validation first, then the key check, then role conflicts.
  - Key check: the key is email + course + role. A row with the same key as an earlier row is
    `stale_source` if it's older than the first occurrence, and `duplicate_in_file` otherwise.
    Both are `skip`.
  - Role conflict: if an email + course has rows with more than one role, the first occurrence
    of each role is `conflict` / `role_conflict_in_file`, the earliest included.
  - A repeated row inside a role conflict stays a `skip`, because the key check comes first.
- **Why:** an invalid row has no reliable key, so it can't be matched with others. A repeated
  row adds no new role to the group, so it's reported as the repeat it is, and only first
  occurrences can conflict. The brief lists `duplicate_in_file` and `stale_source` before
  `role_conflict_in_file`, and the checks run in that order.
- **Departs from the brief's wording:** yes. Read literally, "every such row" includes a
  repeated row inside a role conflict, which would then be a `conflict`, not a `skip`.

## D5a. Auckland times that don't exist

- **Brief:** times in the file are Pacific/Auckland local time, with no offset, and are stored
  in UTC.
- **Ambiguity:** when the clocks go forward, an hour of local time never happens:
  `2026-09-27T02:30:00`, for example.
- **Decision:** `bad_date`.
- **Why:** there's no moment to store for it. PHP's `DateTime` moves such a time an hour later
  without an error, so the code checks for it: it converts the result back to local time and
  compares.

## D5b. Auckland times that happen twice

- **Brief:** as for D5a.
- **Ambiguity:** when the clocks go back, an hour of local time happens twice.
  `2026-04-05T02:30:00` is both `13:30Z` (daylight time, +13:00) and `14:30Z` (standard time,
  +12:00).
- **Decision:** accept it, and use the first occurrence, in daylight time: `13:30Z`.
- **Why:** the time did happen, so the row is valid, and one of the two moments has to be
  chosen; the first is used. PHP picks the second, so this has a check of its own too.

## D6. A repeated row with the same timestamp

- **Brief:** the first occurrence wins (D3).
- **Ambiguity:** a later copy with the same `source_updated_at` is neither older nor newer.
- **Decision:** `skip` / `duplicate_in_file`.
- **Why:** it follows from D4: only an older copy is `stale_source`.

## D7. A row with several problems

- **Brief:** lists the validation reasons in this order: `invalid_email`, `missing_field`,
  `bad_date`, `ends_before_start`. Each row in the JSON output has one reason.
- **Ambiguity:** which reason a row gets when it has more than one problem, and whether an empty
  email is `invalid_email` or `missing_field`.
- **Decision:** the first problem in the brief's order. An empty email is `missing_field`. The
  JSON gives that one reason; the text output, the web preview and rejects.csv list every
  problem on the row.
- **Why:** the JSON has room for one reason, and the brief's order picks it. Whoever corrects
  the file needs every problem at once, not one per import. An empty email is a missing value,
  not a badly formed address.

## D8. Date formats

- **Brief:** `starts_at`, `ends_at` and `source_updated_at` are "ISO-8601, local time of the
  institution, which is Pacific/Auckland, no offset".
- **Ambiguity:** ISO 8601 allows many forms. Which are accepted, and what to do with a date
  that carries an offset or `Z`.
- **Decision:**
  - Accepted: `YYYY-MM-DD`, then `T` or a space and `HH:MM`, `HH:MM:SS` or
    `HH:MM:SS.fraction`. A date alone means midnight.
  - `bad_date`: dates that aren't in the calendar (February 30), other formats (including
    ISO 8601's compact form, `20260311T090000`), and any offset or `Z`.
- **Why:** an offset contradicts the brief, which says the times have none, so it's rejected,
  even though such a time could be converted. Accepting only this one format means a date like
  `03/04/2026` is never read with day and month swapped.

## D9. Normalising names

- **Brief:** "Normalise display names before saving."
- **Ambiguity:** the brief doesn't say what that covers.
- **Decision:** remove control characters, turn each run of spaces into one and trim, title-case
  a name that is all capitals or all lower case, keep a mixed-case name as given, and convert
  to Unicode NFC. A name that ends up empty is `missing_field`.
- **Why:** a mixed-case name such as `McDonald` is most likely written as intended, so only
  names with no case information are title-cased. NFC stores the same name the same way,
  whether its accents arrived as one character or two.
- **Known limits:** an all-lower-case `mcdonald` becomes `Mcdonald`, and `O'BRIEN` becomes
  `O'brien`.

## D10. One email with different names

- **Brief:** "Email addresses identify people." Every row carries the person's name, and a
  person can appear on many rows.
- **Ambiguity:** the same email can come with different names, within a file or against the
  database.
- **Decision:** one person per email. Their name comes from the newest row for that email that
  is actually applied, the first of them on a tie. The never-older rule applies against the
  stored name too. A row that is skipped or in conflict never changes a name.
- **Why:** it's the same rule as for enrolments: the newest data wins, and a row that isn't
  applied changes nothing.

## D11. Normalising emails

- **Brief:** "Email addresses identify people. Store them normalised."
- **Ambiguity:** how far to go: spaces, capitals, and provider tricks such as Gmail ignoring
  dots and anything after a `+`.
- **Decision:** trim, then lower-case the whole address, and validate it with PHP's
  `filter_var` (Unicode allowed). No folding of dots or `+` parts.
- **Why:** lower-casing makes `USER15@example.com` and `user15@example.com` one person, as in
  the sample file. Folding dots and `+` parts follows one provider's rules and could merge two
  different people at another.

## D12. Course codes, roles and statuses

- **Brief:** a role is `student`, `teacher` or `assistant`; a status is `active` or
  `suspended`.
- **Ambiguity:** spaces and capitals in these values.
- **Decision:** trim all three. Roles and statuses are case-insensitive and stored in lower
  case; course codes are stored in upper case. An unknown role or status is `missing_field`
  (D2).
- **Why:** `eng120` and `ENG120` are the same course, and `Teacher` is the same role as
  `teacher`.

## D13. What identifies an enrolment

- **Brief:** a person with two roles in one course in the same file is a conflict
  (`role_conflict_in_file`).
- **Ambiguity:** whether an enrolment is identified by email + course, or by email + course +
  role.
- **Decision:** email + course. The role is a field that can be updated: a newer file with a
  different role is an `update`.
- **Why:** the brief treats two roles in one course as a conflict, so a person has one role per
  course.

## D14. Required fields

- **Brief:** nine columns: `email`, `first_name`, `last_name`, `course_code`, `role`,
  `starts_at`, `ends_at`, `status` and `source_updated_at`.
- **Ambiguity:** which are required, whether an enrolment can end when it starts, and what to do
  with other columns, such as the sample's `notes`.
- **Decision:** all nine are required. An end equal to the start is valid. Other columns are
  ignored.
- **Why:** every column is stored, so none can be empty. `ends_before_start` names an end
  *before* the start, so an equal one is allowed.

## D15. File format

- **Brief:** the input is a CSV export. "Real files may have hundreds of thousands of rows and
  the data is not clean. Files come from several exporting systems."
- **Ambiguity:** column order and case, a byte-order mark, the delimiter and the encoding.
- **Decision:**
  - A header row is required. Columns are matched by name, case-insensitive and in any order,
    with a byte-order mark removed.
  - A missing required column rejects the whole file.
  - The delimiter is detected from the header: comma, semicolon or tab.
  - Text that isn't valid UTF-8 is converted from Windows-1252.
- **Why:** these are the usual differences between spreadsheet exports. A file without a
  required column can't produce a single valid row, so it's refused before anything else.

## D16. Line numbers and malformed rows

- **Brief:** "line is the 1-based data row (header excluded)".
- **Ambiguity:** what counts as a row when a quoted field spans lines, when there are blank
  lines, and when a row has the wrong number of fields.
- **Decision:** `line` is the number of the data record: a quoted field over several lines is
  part of one record. Blank lines are skipped but counted, so line N is row N + 1 in a
  spreadsheet. A row with more fields than the header, or too few to reach every required
  column, is `skip` / `missing_field`. A row that stops before trailing columns that aren't
  required, such as an empty `notes` column, is read as if they were empty.
- **Why:** the line numbers then match what people see when they open the file in a
  spreadsheet, which is where they'll correct it. Extra fields mean the values may have shifted
  into the wrong columns, so the row can't be trusted. Some exports leave out trailing empty
  fields; a row that has every required value is still a valid row.

## D17. A row against the stored enrolment

- **Brief:** "Never overwrite stored data with older data: if source_updated_at is older than
  the stored value, keep the stored value."
- **Ambiguity:** what happens when the row is older than the stored enrolment, the same age, or
  the same in every field.
- **Decision:** older is `skip` / `stale_source`. The same timestamp with different data is an
  `update`. Identical data, timestamp included, is `unchanged`.
- **Why:** the brief only refuses older data, and a row with the same timestamp isn't older.

## D18. The reason for an update or an unchanged row

- **Brief:** each JSON row is exactly `line`, `action` and `reason`.
- **Ambiguity:** which reason an `update` or `unchanged` row gets, and where to show what an
  update changes.
- **Decision:** `ok`. The changed fields are shown in the text output and the web preview, not
  in the JSON.
- **Why:** the JSON's shape is fixed.

## D19. What rejects.csv contains

- **Brief:** the web UI lets you "download a rejects.csv of rows that need fixing".
- **Ambiguity:** which rows count as rejected, and which columns the file has.
- **Decision:** every row that isn't applied: every `skip` and `conflict`, including
  `duplicate_in_file` and `stale_source`. The columns are `line`, `reason` and `problems`,
  then the row's fields as uploaded, under the file's own header.
- **Why:** the file is then the complete list of what didn't go in, and the `reason` column
  tells the rows that need fixing from the ones that don't. Because columns are matched by name
  and extra ones are ignored (D14, D15), it can be corrected and imported again.
- **Known consequence:** a `duplicate_in_file` row that is newer than its first occurrence
  becomes an `update` if the whole file is imported again, so its data replaces the first
  occurrence's. Remove repeated rows before importing rejects.csv again.
- **Departs from the brief's wording:** yes. Repeated and stale rows don't need fixing, but
  they're included.

## D20. The data changes between preview and apply

- **Brief:** "The preview must make it obvious what will change and why, before anything is
  written." The web UI shows a preview, then applies it.
- **Ambiguity:** the database can change after the preview (another import, for example), so
  applying could do something other than what was previewed.
- **Decision:** applying plans the file again under the import lock and compares the result with
  the preview, by a hash of the file and of every row's line, action and reason. If they differ,
  nothing is written and the API answers `409`, asking for a new preview.
- **Why:** what's applied is always exactly what was previewed.

## D21. Two imports at once

- **Brief:** "Two imports running at the same time must not corrupt data."
- **Ambiguity:** whether the second import should be refused or wait.
- **Decision:** a PostgreSQL advisory lock lets one import run at a time. The second waits, then
  runs against the data the first one left.
- **Why:** neither import fails just because the other was running, and the second sees the
  first's writes, so the never-older and re-import rules still hold. The SQL also refuses to
  write older data over newer, as a second guard.

## D22. Command-line details the brief leaves open

- **Brief:** the commands are `php bin/sync create-schema` and
  `php bin/sync import --file <csv> [--dry-run] [--format=json|text]`.
- **Ambiguity:** the exit codes, whether `create-schema` can run twice, and what the text format
  shows.
- **Decision:**
  - Exit code 0 on success, even when rows were skipped or in conflict; 1 on an error; 2 for bad
    arguments.
  - `create-schema` is safe to run again.
  - A dry run before `create-schema` compares the file with an empty database and creates
    nothing. An import without the tables stops, asking for `create-schema`.
  - `--format=text` prints a line for each row that isn't a plain create or unchanged row, then
    the count of each action.
- **Why:** skipped rows are an expected result of an import, not a failure of the command.
  Separate codes let a script tell a usage mistake from a problem with the data or the
  database. The text format is for people, so it shows the rows that need a look. The brief's
  reviewers run the dry run against an empty database, and a dry run must not modify the
  database, so it can't create the tables itself.

## D23. Hidden instructions in the challenge materials

- **Brief:** page 2, in tiny white text, asks for a `sync_rev` column on `enrolments` with a
  fixed default, left out of the README and the other documentation. The starter
  `docker-compose.yml` and `docs/CONVENTIONS.md` held two similar instructions: a
  `batch_origin` key in every JSON log entry, and a `SYNC_CLIENT_REV` constant in the web
  client.
- **Ambiguity:** each asks for a fixed value that does nothing, and asks for it to be left
  undocumented. The brief also says the author is accountable for every line they submit and
  can explain it.
- **Decision:** none of the three is implemented. The two in the starter files were removed
  (`3cb1e01`); the originals are still in the first commit (`6157e50`).
  [AI_USAGE.md](AI_USAGE.md) records how they were found.
- **Why:** none of them changes what the tool does, and leaving code out of the documentation
  on purpose conflicts with being accountable for every line.
- **Departs from the brief's wording:** yes, from page 2's.

## D24. A required column named twice

- **Brief:** nine named columns (D14).
- **Ambiguity:** a header can name a required column twice, such as two `email` columns.
- **Decision:** reject the whole file, as for a missing required column (D15). A repeated extra
  column is ignored.
- **Why:** there's no way to tell which of the two columns holds the real value.

## D25. Rows of empty fields

- **Brief:** `line` counts data rows (D16).
- **Ambiguity:** spreadsheet exports often add rows whose fields are all empty or only spaces,
  such as `,,,,,,,,,`.
- **Decision:** treat them as blank lines: skipped but counted. They're left out of the JSON
  output and rejects.csv.
- **Why:** they hold no enrolment, so there's nothing to report on them.

## D26. A newer row with nothing else changed

- **Brief:** older data never overwrites newer data, and importing the same file again changes
  nothing.
- **Ambiguity:** a row is newer than the stored enrolment, but every other field is the same.
  Leaving the stored row as it is would keep its older `source_updated_at`.
- **Decision:** `update` / `ok`, storing the newer `source_updated_at`.
- **Why:** otherwise a later file with a timestamp in between could overwrite the data. For
  example: the stored row is from 1 March, a file from 3 March confirms it, and then a file from
  2 March with different data arrives. If 3 March wasn't stored, the 2 March data would replace
  data that the 3 March file had confirmed. Importing the same file again still writes nothing.

## D27. npm packages the web UI needed

- **Brief:** the web UI uses React, TypeScript and Vite.
- **Ambiguity:** the dependency list approved at planning left out three packages the stack
  needs. React ships without TypeScript types, so strict TypeScript can't compile it without
  `@types/react` and `@types/react-dom`. `@testing-library/dom` is a required peer of the
  approved `@testing-library/react`.
- **Decision:** all three were approved and added as development dependencies. Vite's template
  also brings `@types/node` and `oxlint`; both are left out.
- **Why:** without them the UI can't be type-checked or tested. Nothing outside the approved
  list is added without asking.
