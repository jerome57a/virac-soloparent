# Eligibility Checker right after login — plan (built 2026-12-10)

Flow wanted:

```
Log in / Create account ──► Eligibility Checker ──► Application form (details from the ID)
                            (questions + valid ID read by OCR)
```

## Decisions already made (2026-12-10)

| # | Decision |
|---|----------|
| 1 | The checker opens **right after login or registration**, not only from the Apply button. |
| 2 | The checker keeps the eligibility questions **and** the automated valid ID check (OCR). |
| 3 | The checker is a **separate stage before the form**. The form itself shows **Step 1 of 4** (Personal, Children, Documents, Review). |
| 4 | Failure handling stays as now: unreadable photo → try again; name differs from the account → stopped; not a Virac address → flagged for staff; reader not available → type the details, staff check them. |
| 5 | The automated check must also work on the **live site** (InfinityFree cannot run Tesseract). |
| 6 | **Renewal is not changed.** |

## What changes

### A. Where people land after login / registration
- `AuthController` sends a Solo Parent to the checker instead of the dashboard **when the checker applies to them** (see who below).
- While the checker is not finished, opening the dashboard, Documents, Appointments, etc. returns them to the checker.
- Logout, My Profile and Help stay reachable so nobody is trapped.

**Who gets the checker** (proposal): accounts with no submitted application and no Solo Parent ID record. Not shown to:
- people who already applied, have an ID or are on renewal;
- staff and admin.

### B. The checker screen
- Reuses the existing Eligibility and Valid ID screens. They are labelled **"Eligibility Checker — Part 1 of 2: Questions"** and **"Part 2 of 2: Valid ID"** instead of steps 1–2 of 6.
- It ends on a short **"You're eligible"** result. The button **"Continue to the application form"** opens form Step 1 with the details from the ID filled in and locked, as now.
- If stopped (no child, "none of these apply", name mismatch), the result page explains why. The Solo Parent can log out or go back and change their answer, but cannot open the form.

### C. The form
- `screenStep()` and the step badges show **1–4**, no longer 3–6. The dashboard draft card also says "Step x of 4".
- "Back" on form Step 1 goes to the checker result, not into the ID screen.
- Discarding the draft returns to the checker start.

### D. Reading the ID on the live site
- Today the server runs Tesseract. On InfinityFree that is impossible, so live shows "Automatic ID reading is not available right now".
- **Proposal: Tesseract.js** reads the photo in the Solo Parent's own browser when the server has no reader. The same checks run on the result: ID type layout, name vs account, birthdate, address/Virac, and the ID number not used before.
- **Weakness:** a result read in the browser can be tampered with by a skilled user. To cover it, the photo is still saved and the result is marked **"read on the phone"** for staff, who confirm it at review.
- **Cost:** about 10–15 MB downloaded the first time on the phone, then cached.

### E. Not changed
- Renewal flow.
- The public Home page.
- Staff and admin review screens, apart from the "read on the phone" note.
- The SMS behaviour.

## Decided (2026-12-10, second round)
1. **Who gets the checker:** as in A. Only accounts with no submitted application and no Solo Parent ID record.
2. **Stopped users:** they can still open the dashboard **read-only**. They can also change their answers or log out, but cannot open the form.
3. **Live reading:** **Tesseract.js** in the browser when the server has no reader, with the "read on the phone" note for staff (proposal D).
   - Use the smaller "fast" English data (a few MB) so the first download stays light on phones.
4. **Sex on the National ID:** left as is. It locks only when the ID itself shows sex (for example, a Driver's License).

All decisions are made.

## As built (2026-12-10)
- **Stages:** the draft's `intro` is `eligibility | valid_id | passed | done`.
  - `passed` is the "You're eligible" screen (`views/applicant/application/checker-passed.php`).
  - Its Continue button (`checker_continue`) opens the form.
- **Gate:** `ApplicationIntakeService::gateOpen()`, applied in `ApplicantController::handle()`.
  - While it is open, only `apply`, `profile`, `help`, `requirements` and `notifications` stay open. The menu hides Dashboard and calls Apply "Eligibility Checker".
  - Login and registration need no change: they go to the dashboard, which sends the Solo Parent on to the checker.
- **Form:** shows Step 1–4, with an "Eligibility Checker passed · View" chip that opens the result.
- **Phone reading:**
  - Tesseract.js 6.0.1 is bundled in `public/ocr/tesseract` (about 7 MB on first use) and loaded by `public/js/valid-id.js` only when `ValidIdVerificationService::readerAvailable()` is false.
  - The phone reads the photo four ways (whole page, sparse, dark print, one block) and stops early once the account name, an ID number and a date are read.
  - The server runs the same `evaluate()` on that text (`verifyReadText()`) and marks it `read_on = phone`, which raises the staff flag `id_read_on_phone`.
  - If the phone cannot load the reader, typing the details is allowed at once.
- **Testing:** the env var `VALID_ID_SERVER_READER=off` makes a server behave like one without Tesseract.
- **Tested:**
  - Unit: `database/test_valid_id_verification.php`, 62 checks.
  - Browser, on a scratch copy of the database, 10 checks:
    - registration lands on the checker; the dashboard is held; profile and help stay open;
    - verified → result → Step 1 of 4 with the ID details;
    - the chip opens the result and returns to the form;
    - stopped by the questions, or by another name on the ID → dashboard opens;
    - a renewal account goes to the dashboard;
    - the phone reads and verifies the ID (3.6 s in desktop Chrome);
    - the phone cannot load the reader → typing is allowed;
    - dark mode and phone width;
    - a full phone-read submission is flagged on the staff card.

## Testing when built
- On a scratch copy of the database:
  - register → lands on the checker;
  - existing applicant / renewal account → lands on the dashboard;
  - stopped → cannot reach the form;
  - verified → form Step 1 of 4 filled in;
  - dark mode and phone width.
- On a second copy with the server reader switched off: the browser reader path.
- Unit checks in `database/test_valid_id_verification.php` are updated for the new step numbers.
