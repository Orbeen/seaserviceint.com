# Department email sequences: design (short)

## Why
Each department (Operations, Agency, Recruitment, HR, Repairing, ...) is written to in its own words.
Today every lead gets the same three emails.

## Decided (owner approved 2026-11-28)
- **Sets:** a "General" set (today's three emails, kept as they are) plus an optional set per department:
  subject of email 1, three texts, day gaps for emails 2 and 3.
- **Which set a lead gets:** its department's set when all four fields are written, otherwise General
  (no department, or a set only partly written). Owner chose this over "every department must have its own".
- **Fixed at add** (*Claude's call, approved with the design*): the set is chosen when the lead is added
  and stored on the lead, so one lead never gets email 1 from General and email 2 from its department.
  Text edits to that set still reach emails not yet sent (rendered at send time, as today).
- **Settings:** a picker (General, then each department) chooses which set the form shows and saves.
  Departments list shows "own emails" or "uses General" with a link to edit them.
- **Paste message:** adds which set the leads got, e.g. "Operations emails: 5, General: 7."
- **Rule to add leads:** only the General set must be complete (unchanged).
- Deleting a department (allowed only without leads) deletes its set.

## Approaches
- **Chosen:** `department_id` on `sequence_steps` (null = General) and `sequence_department_id` on `leads`.
- Rejected: a separate "sequences" table that departments point to; it allows sharing a set, which nobody asked for.

## Left to the builder
Exact layout and copy of the picker; migration details.
