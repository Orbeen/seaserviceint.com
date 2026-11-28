# Lead lists, departments and one-off emails: implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Paste many leads at once (each with company, department and mailbox or Auto), manage departments, greet "Dear {company} {department} team,", filter by department, and send one-off emails.

**Architecture:** A `departments` table and `leads.department_id`. `App\Leads\ImportLeads` parses the paste and saves all lines in one transaction through `CreateLead`'s save step and `MailboxPicker`. `Renderer` gains `{{department}}` plus a combined greeting token. `App\Leads\OneOffEmail` sends right away, modelled on `App\Replies\ManualReply`, and stores the email as a message of a lead, so `ReplyProcessor` matches replies without change.

**Tech Stack:** Laravel 13, PHP 8.3, Blade + Tailwind v4, PHPUnit feature tests on SQLite (`php artisan test`).

**Spec:** `docs/superpowers/specs/2026-11-28-lists-departments-manual-email-design.md`

## Global Constraints
- Paste line: `email, company, department, mailbox`; tab or comma (tab wins if the line has one); trim cells; skip blank lines; skip line 1 if its first cell is `email` (any case).
- Company required, max 150, one line. Department optional, must match an existing name ignoring case. Mailbox: empty/`auto` → `both`; else `gmail`/`office`/`agency` any case; named but not connected → line error.
- More than 4 cells → error `Line N: too many columns. A comma in a company name? Paste straight from the spreadsheet (it uses tabs).`
- All or nothing; every error listed as `Line N: ...`; the paste stays in the box; max 1000 lead lines.
- Success flash: `N leads added: x Gmail, y Office, z Agency.` (only mailboxes with x > 0).
- UI label "Auto" (stored value stays `both`).
- Department name unique (case-insensitive), max 60, one line. Delete refused while leads use it: `Leads use this department. Rename it instead.`
- Greeting: `Dear {{company}} {{department}} team,` → `Dear Ocean Line Operations team,` / `Dear Ocean Line team,` / `Dear team,` (both empty). `{{company}}` alone keeps `your company`; `{{department}}` alone renders the name or nothing.
- One-off email: refused for unsubscribed or bounced leads; any other status allowed; never touches the lead's scheduled emails or status (new leads get status `manual`); adds the unsubscribe line; not counted in the daily limit (already true: `Sender::hasRoom` counts only `step` not null); 60-second duplicate guard.

## Review Focus
1. A paste with Auto lines after a single earlier Auto lead continues the rotation (not restarting at Gmail).
2. The same email twice in one paste, in different case → one line error, nothing saved.
3. Department filter `none` on Leads/Replies shows only leads without a department.
4. One-off email to an existing Active lead leaves its scheduled emails `scheduled`.
5. A send refused by the mail server leaves no message row and, for a new address, no lead.

---

### Task 1: Departments (table, model, Settings section)

**Files:**
- Create: `database/migrations/2026_11_28_000001_create_departments.php`, `app/Models/Department.php`, `app/Http/Controllers/DepartmentController.php`
- Modify: `app/Models/Lead.php` (add `department(): BelongsTo`), `routes/web.php` (auth group), `resources/views/settings.blade.php` (new section after the form), `app/Http/Controllers/SettingsController.php` (pass `departments`)
- Test: `tests/Feature/DepartmentTest.php`

**Interfaces:**
- Produces: `Department` model (`id`, `name`, `hasMany leads`); `Lead::department()`; `leads.department_id` nullable FK (`nullOnDelete` not needed: delete is guarded); routes `departments.store` POST `/departments`, `departments.update` PUT `/departments/{department}`, `departments.destroy` DELETE `/departments/{department}`, all redirecting to `settings.edit`.

- [ ] **Step 1: Write failing tests** in `DepartmentTest`: `test_owner_adds_renames_and_deletes_a_department`, `test_duplicate_name_is_refused_ignoring_case` (adding "operations" when "Operations" exists → session error on `name`), `test_department_with_leads_cannot_be_deleted` (asserts session `error` = `Leads use this department. Rename it instead.` and the row still exists), `test_settings_page_lists_departments`.
- [ ] **Step 2:** `php artisan test --filter=DepartmentTest` → FAIL (route/table missing).
- [ ] **Step 3:** Migration (create `departments`, add `department_id` to `leads` with `constrained()`), model, controller (validate `name` required, string, max:60, `not_regex:/[\r\n]/`, unique case-insensitive via a `whereRaw('lower(name) = ?')` check on store and update excluding self), routes, Settings section: list with inline rename form and Delete button per row, plus an Add form. Settings page copy: mention `@{{department}}` next to `@{{name}}` and `@{{company}}`.
- [ ] **Step 4:** `php artisan test` → all PASS.
- [ ] **Step 5:** Commit `feat: departments managed in Settings`.

### Task 2: `{{department}}` and the greeting in Renderer

**Files:** Modify `app/Sequence/Renderer.php`; Test `tests/Feature/SenderTest.php` (or a new `tests/Feature/RendererTest.php`).

**Interfaces:** Consumes `Lead::department()`. Produces no new API; `render()` unchanged in signature.

- [ ] **Step 1: Failing tests** `test_greeting_uses_company_and_department` with body `"Dear {{company}} {{department}} team,\n{{company}}'s ships"` →
  - company Ocean Line, dept Operations → `Dear Ocean Line Operations team,\nOcean Line's ships`
  - company Ocean Line, no dept → `Dear Ocean Line team,\nOcean Line's ships`
  - no company, no dept → `Dear team,\nyour company's ships`
  - and `{{department}}` alone renders `Operations` or empty.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Keep the single `strtr` pass (it matches the longest key first). Add keys:
  `' {{company}} {{department}}'` => `$team === '' ? '' : ' '.$team` where `$team = trim(($lead->company ?? '').' '.($lead->department?->name ?? ''))`, and `'{{department}}'` => department name or `''`.
- [ ] **Step 4:** `php artisan test` → PASS.
- [ ] **Step 5:** Commit `feat: {{department}} and team greeting`.

### Task 3: Paste box (ImportLeads)

**Files:**
- Create: `app/Leads/ImportLeads.php`
- Modify: `app/Leads/CreateLead.php` (extract `save(array $valid, Mailbox $mailbox): Lead` from the transaction body, now also storing `department_id`; `handle()` keeps working and calls `save`), `app/Http/Controllers/LeadController.php` (`store` takes `leads` text), `resources/views/leads/index.blade.php` (textarea `leads`, rows 8, placeholder showing the 4-column format and an example; error list; "Auto" label; Department column in the table)
- Test: `tests/Feature/ImportLeadsTest.php`; update `tests/Feature/LeadTest.php` where it posts the old single-lead form (switch to `leads` text).

**Interfaces:**
- Consumes: `Department` (Task 1), `MailboxPicker::pick(string): Mailbox`, `CreateLead::save()`.
- Produces: `ImportLeads::handle(string $text): Collection<Lead>`; throws `ValidationException` with key `leads` holding one message per bad line.

- [ ] **Step 1: Failing tests** (each asserts DB state):
  - `test_tab_and_comma_lines_are_added_with_department_and_mailbox` (2 lines, header line skipped; dept matched ignoring case; `office` line → office mailbox; flash text exact).
  - `test_auto_lines_take_turns_and_continue_the_rotation` (one earlier Auto lead on gmail; paste 3 Auto lines with all three connected → office, agency, gmail; the turn order is key order agency, gmail, office, wrapping around).
  - `test_any_bad_line_saves_nothing_and_lists_every_problem` (unknown dept on line 2, missing company on line 3, duplicate email in different case on line 4 → 3 errors `Line 2: ...` etc., `Lead::count() === 0`, old input kept).
  - `test_too_many_columns_is_an_error`, `test_named_mailbox_not_connected_is_an_error`, `test_existing_lead_and_own_mailbox_addresses_are_errors`, `test_more_than_1000_lines_is_refused`, `test_templates_must_be_written_first`.
- [ ] **Step 2:** `php artisan test --filter=ImportLeadsTest` → FAIL.
- [ ] **Step 3:** Implement. Validate every line first (collect errors, reuse CreateLead's email rule set and messages, prefixed `Line N: `), check templates ready, then in one `DB::transaction` pick the mailbox per line in order and `save()`. Picker reads the latest `both` lead inside the transaction, so rotation continues naturally.
- [ ] **Step 4:** `php artisan test` → all PASS (LeadTest updated).
- [ ] **Step 5:** Commit `feat: paste a list of leads with department and mailbox`.

### Task 4: Department filters on Leads and Replies

**Files:** Modify `LeadController::index`, `ReplyController::index`, `resources/views/leads/index.blade.php`, `resources/views/replies/index.blade.php`. Test: `tests/Feature/ImportLeadsTest.php` (Leads) and `tests/Feature/RepliesPageTest.php` (Replies).

**Interfaces:** Query param `department` = a department id or `none`; combines with `status` on Leads (links keep the other param via `withQueryString`/merged query).

- [ ] **Step 1: Failing tests:** `test_leads_page_filters_by_department` (id and `none`), `test_replies_page_filters_by_department`.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** `->when($dept === 'none', fn ($q) => $q->whereNull('department_id'))->when(ctype_digit($dept), fn ($q) => $q->where('department_id', $dept))`; a `<select>` that submits on change (small GET form, no JS needed besides `onchange="this.form.submit()"` plus a visible Filter button for keyboard users).
- [ ] **Step 4:** `php artisan test` → PASS.
- [ ] **Step 5:** Commit `feat: filter leads and replies by department`.

### Task 5: One-off email page

**Files:**
- Create: `app/Leads/OneOffEmail.php`, `app/Http/Controllers/OneOffEmailController.php`, `resources/views/emails/create.blade.php`
- Modify: `app/Enums/LeadStatus.php` (add `Manual = 'manual'`), `routes/web.php` (`emails.create` GET `/emails/new`, `emails.store` POST `/emails`), `resources/views/layouts/app.blade.php` (nav item "New email" → `/emails/new`)
- Test: `tests/Feature/OneOffEmailTest.php`

**Interfaces:**
- Consumes: `Transports::for()`, `OutgoingMail`, `Mailbox::isConnected()`, `Department`.
- Produces: `OneOffEmail::send(array $data): Message` with keys `mailbox` (key), `to`, `company?`, `department_id?`, `subject`, `body`; throws `ValidationException`, `MailNotSent`, `MailOutcomeUnknown` like `ManualReply::send`.

- [ ] **Step 1: Failing tests** (fake transports as in `RepliesPageTest` setUp):
  - `test_new_address_becomes_a_manual_lead_and_the_email_is_sent` (lead status `manual`, `send_choice` = mailbox key, no scheduled rows, message `sent` with `step` null, body ends with the unsubscribe line, subject as typed).
  - `test_existing_active_lead_keeps_its_sequence` (its 3 scheduled rows stay `scheduled`, status stays `active`; empty company filled from the form, non-empty company unchanged).
  - `test_unsubscribed_or_bounced_lead_is_refused`.
  - `test_refused_send_leaves_no_row_and_no_new_lead`.
  - `test_same_email_twice_within_a_minute_is_refused`.
  - `test_reply_to_a_one_off_email_shows_on_replies` (run `ReplyProcessor::process` with an incoming mail whose In-Reply-To is the sent Message-ID; lead appears on `/replies`).
  - `test_unconnected_mailbox_is_refused`.
- [ ] **Step 2:** `php artisan test --filter=OneOffEmailTest` → FAIL.
- [ ] **Step 3:** Implement following `ManualReply`'s save-as-`sending` / send / mark `sent` pattern. Validation: `to` like CreateLead's email rule (minus `unique`), not own mailbox; `subject` required, max 200, one line; `body` required, max 20000. Lead lookup by lowercased email; create inside a transaction with the `sending` row; on `MailNotSent` delete the row and a lead created by this call. Body = typed body + `"\n\n--\nTo stop these emails: ".route('unsubscribe', token)`; pass `unsubscribeUrl` too.
- [ ] **Step 4:** `php artisan test` → all PASS.
- [ ] **Step 5:** Commit `feat: New email page for one-off emails`.

### Task 6: Deploy and greeting update

- [ ] `npm run build`, commit if `public/build` is tracked (it is not: it ships via `build.tar.gz`), run the DEPLOY.md update procedure, then check `/login` loads and `/.env` is 403/404.
- [ ] Change only the first line of email 1, 2 and 3 on the server from `Hi {{name}},` to `Dear {{company}} {{department}} team,` (tinker, `str_replace` on that exact first line; print the first line of each after).
- [ ] Push to GitHub after the owner says so (not automatic).
