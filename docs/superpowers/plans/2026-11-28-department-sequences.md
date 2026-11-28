# Department email sequences: plan

**Spec:** `docs/superpowers/specs/2026-11-28-department-sequences-design.md`
**Executed inline (Native), TDD per task; whole suite green after each task.**

## Global constraints
- General set = `sequence_steps` rows with `department_id` null; must stay exactly the current rows (no data change).
- Every production query on `sequence_steps` names its set; no unscoped `where('position', n)`.
- A set is ready when step 1 has a subject and all three steps have a body.

### Task 1: sets in the data, chosen when a lead is added
- Migration `2026_11_28_000002_department_sequences`: `sequence_steps.department_id` nullable FK cascadeOnDelete, unique (`department_id`,`position`) replacing unique `position`; `leads.sequence_department_id` nullable FK.
- `SequenceStep`: `scopeForSet($q, ?int $departmentId)`, `allReady(?int $departmentId = null)`, `setFor(?int $departmentId): ?int` (the department id when its set is ready, else null), `ensureSet(int $departmentId)` (creates its 3 rows with gaps 0/2/4 if missing).
- `CreateLead::save`: stores `sequence_department_id = SequenceStep::setFor(department_id)`, due dates from that set (cache per set).
- Tests: `test_lead_gets_its_departments_set_when_complete`, `test_partly_written_set_falls_back_to_general`, `test_no_department_uses_general`.

### Task 2: Sender uses the lead's set
- `Sender::compose` and `afterSent` read steps `forSet($lead->sequence_department_id)`.
- Tests: `test_follow_ups_use_the_set_chosen_at_add` (department set written after the lead was added: lead still gets General), `test_department_set_text_and_gaps_are_used`.

### Task 3: Settings picker and paste message
- `GET /settings?set={id}`; form posts hidden `set`; General keeps required rules; a department set accepts empty fields (then it uses General) but saves what is filled.
- Departments list: "Own emails" / "Uses General" + "Edit emails" link.
- Paste flash adds `Operations emails: 5, General: 7.`
- Tests: `test_settings_edits_a_department_set_without_touching_general`, `test_department_set_may_be_left_empty`, `test_paste_message_names_the_sets`, `test_deleting_a_department_deletes_its_set`.

### Task 4: review, deploy, push (push after owner says so)
