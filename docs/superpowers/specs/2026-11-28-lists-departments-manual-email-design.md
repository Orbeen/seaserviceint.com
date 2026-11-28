# Lead lists, departments and one-off emails: design

## Why
The owner works from spreadsheets of shipping companies, addressed per department
(Operations, Purchasing, Technical, ...). Today the Leads page adds one lead at a time.
They want three ways to send:
1. **One-off email:** pick one of the three mailboxes, type subject and body, send to one address. No follow-ups.
2. **List from one mailbox:** paste many leads; a lead with a chosen mailbox gets email 1 and both follow-ups from that mailbox.
3. **List on Auto:** leads marked Auto are spread over the connected mailboxes in turn (today's "All (split)").

They also want departments they manage themselves (about 6 to 10), used in the greeting
("Dear Ocean Line Operations team,") and as a filter to check emails per department later.

## Goals
- Paste box on the Leads page replaces the single-lead form (one line = one lead).
- Departments: create, rename, delete in Settings; filter Leads and Replies by department.
- `{{department}}` placeholder for the greeting.
- "New email" page for one-off emails; their replies show on Replies like any other.

## Non-goals
- CSV file upload, spreadsheet import from Google, editing leads after adding them.
- A different sequence per department (all leads get the same three emails).
- Scheduling one-off emails for later.

## Anti-goals (a failure even if it works)
- A typo in a pasted line silently creates a wrong lead or a new department.
- Half a list saved after an error: the owner can no longer tell which lines went in.
- A one-off email that can reach an address that unsubscribed or bounced.

## Approaches considered
- **A. Paste box (chosen by the owner):** copy rows from Excel/Sheets, paste; comma or tab separated. Fewest steps; one box covers one lead or many.
- B. CSV upload: extra save-as step, column order mistakes; only better for thousands of rows.
- C. Row-by-row form: slow past ~20 leads.
One-off email has one sensible shape: a form that reuses the transports and stores the email as a message of a lead, so reply matching (by Message-ID, see `app/Replies/ReplyProcessor.php`) works unchanged.

## Decided
**Paste format.** One lead per line: `email, company, department, mailbox`.
- Separator: tab or comma (per line, tab wins if present). Surrounding spaces trimmed. Blank lines ignored.
  A first line whose first cell is "email" (any case) is a header and skipped.
- `email`: required, same rules as today (valid, not one of our own mailboxes, not already a lead).
- `company`: required (the greeting needs it), max 150, one line.
- `department`: optional; if given it must match an existing department name, ignoring case.
- `mailbox`: optional; `auto` or empty = Auto (rotation), else `gmail`, `office` or `agency` (any case).
  A named mailbox that is not connected is an error for that line. Auto with one connected mailbox is fine. *Claude's call.*
- A line with more than 4 cells is an error ("Line N: too many columns; a comma in a company name? Paste from the
  spreadsheet, which uses tabs"). No CSV quoting. *Claude's call.*
- All or nothing: any bad line (or the same email twice in the paste) rejects the whole paste and lists every
  problem with its line number, e.g. "Line 12: no department called 'Opertions'". The pasted text stays in the box.
- At most 1000 lines per paste.
- Success message: "N leads added: x Gmail, y Office, z Agency."
- The daily limit per mailbox still applies; leads simply wait their turn.

**Name.** The paste has no name column. The `name` column and `{{name}}` stay for existing leads ("there" when empty).

**Auto.** Shown as "Auto" in the UI (was "All (split)"); stored value stays `both`, rotation stays `MailboxPicker`.
Rotation order across one paste continues from the last Auto lead, exactly as single adds do today.

**Departments.**
- New table `departments` (`id`, `name` unique, max 60). `leads.department_id` nullable, FK.
- Settings gets a Departments section: add, rename, delete.
- Deleting a department that still has leads is refused ("Rename it instead, or ..."); *builder's call made by Claude, owner did not object*.
- `{{department}}` renders the department name, or nothing when the lead has none. The greeting
  "Dear {{company}} {{department}} team," must render "Dear Ocean Line team," (single space) when department is empty.
- After deploy, Claude changes only the greeting line of email 1, 2 and 3 in Settings (live data, written by Claude
  yesterday) to "Dear {{company}} {{department}} team,". No data migration; seed/default templates get the same greeting.
- When both company and department are empty (only old leads), the greeting is "Dear team,"; `{{company}}` elsewhere in
  the body keeps its "your company" stand-in. *Claude's call.*

**Filters.** Leads page: a department filter next to the status filter (both combine). Replies page: a department filter.
"No department" is a filter option too.

**One-off email ("New email" page, in the nav).**
- Fields: send from (connected mailboxes only), to, company (optional), department (optional), subject, body.
- If the address is already a lead, the email is attached to that lead; company/department typed in the form only
  fill fields the lead has empty (*Claude's call*);
  otherwise a new lead is created with status `manual`, `send_choice` = the mailbox key, and no scheduled emails.
- Refused if the lead is unsubscribed or bounced. Allowed for every other status.
- **Owner's decision:** a one-off email to a lead whose sequence is still running does not touch the sequence;
  its follow-ups still go on their days (in their own thread). A real reply to either thread stops the sequence,
  as replies do today. The lead's status is unchanged by sending (an existing lead stays Active/Stopped/...).
- Sent right away (like a Replies answer, see `app/Replies/ManualReply.php`: save as `sending`, then send, then `sent`;
  refused send removes the row; unclear outcome is kept as `unknown`). Adds the unsubscribe line, since it is a first contact.
  Does not count against the daily limit. Same 60-second duplicate guard as answers.
- A real reply to it shows on Replies and can be answered there; the lead becomes `replied`.
- New `LeadStatus::Manual` ("Manual"), shown in the Leads status filter.

## Left to the builder
- How the paste is parsed into rows and how errors are collected (one action class next to `CreateLead`, reusing its rules).
- Page layout and copy, following the existing pages.
- Migration details (existing leads get no department).
