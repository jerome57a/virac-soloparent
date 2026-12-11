# Renewal: valid ID on file for staff, and two confirmations — plan (built 2026-12-11)

Decided 2026-12-11: do recommendations **1** and **3** from the renewal inspection.
Not doing: asking for the ID photo again (2), `.webp` conversion on renewal uploads (4).

## 1. Staff see the valid ID from the original application

**Today**
- The "Eligibility and valid ID" card (`views/partials/intake-card.php`) shows only on the new application that went through the Eligibility Checker.
- A renewal has no card. Staff can't see that the person's ID was verified by the system before.

**Plan**
- **Where:** on the staff renewal page and the admin monitoring page, right after the existing "Renewal of …" box. Nothing is added to the Solo Parent's pages.
- **Finding the original:** follow `renewal_of_id` back to the first new application, because a renewal can renew a renewal. Stop after 10 steps as a safety limit. Use the application-intake record of that application.
- **What the card shows** (read-only), titled **"Valid ID on file"** with the line "From the original application VIRAC-SP-…, verified on <date>":
  - the badge (Verified by the system / Not verified by the system);
  - ID type, ID number, birthdate on the ID, address on the ID;
  - the ID photo, for staff with the right to process applications, as now;
  - "What the system checked".
  - The original eligibility answers are left out: that part of the card shows the renewal's own confirmations (section 3).
- **No original record** (older records made before the checker, or walk-in encodings): the card isn't shown. Staff check the ID at the interview, as the renewal declaration already says.
- **Unchanged:** the photo stays a document of the original application. It isn't copied into the renewal or its checklist.

## 3. Two confirmations on the renewal (flag, never block)

**Today**
- Renewal checks the children's ages and keeps name, birthdate, sex, category and civil status locked.
- It doesn't ask whether the Solo Parent still lives in Virac or whether their situation is still the same. The address is free text, and the system has no list of Virac barangays to check it against.

**Plan.** A new section on the renewal form (`views/applicant/renewal/confirmation.php`), after "Civil status":

> **Confirm your situation**
> 1. Do you still live in Virac, Catanduanes? — Yes / No
> 2. Is your situation still the same as on your Solo Parent ID (*<category>*)? — Yes / No

- **Both must be answered** before the renewal can be submitted ("Please answer both questions.").
- **A "No" does not block.** It shows a note right away: *"MSWDO will check this at your interview."* It also flags the renewal for staff:
  - `renewal_not_resident`: "Renewal: answered no longer living in Virac".
  - `renewal_situation_changed`: "Renewal: answered situation changed (category may need updating)".
- **Saved in the renewal draft,** so Save draft keeps the answers.
- **Stored at submission** as an application-intake record for the renewal:
  - the answers in `eligibility_json` with `kind: renewal`;
  - the flags in `flags_json`;
  - no ID fields.
  - The table is created before the submission's transaction, the same rule as new applications (CREATE TABLE would end the transaction).
- **Staff card on the renewal shows:**
  - the flags, as on new applications;
  - "Renewal confirmations: Still lives in Virac — Yes/No; Situation unchanged — Yes/No";
  - the "Valid ID on file" part from section 1.
- **Not written to the administrator's Eligibility Logs:** those log the three Home/new-application questions; these are different questions.
- **Filipino translations** for all new text.

## Not changed
- New application flow.
- Renewal locks, children rule, documents and the renewal period.
- SMS.

## Tests when built
- **Unit:** the flags for each answer pair; finding the original application through a renewal of a renewal.
- **Browser, on a scratch copy:**
  - renewal account: questions shown; unanswered → error; "No" → note shown, renewal submits, staff page shows the flag;
  - staff renewal page shows "Valid ID on file" for an account whose original went through the checker, and no card for an older record;
  - dark mode and phone width.

## Open questions
1. Add **"I'm not sure"** as a third answer (flagged like "No")? The new application's questions have it. **Recommended: no.** Renewing Solo Parents know where they live and whether their situation changed.
2. Should the **ID photo** in the "Valid ID on file" card be shown on renewals? **Recommended: yes.** Staff can compare it with the person at the interview, and the same access rule applies.
