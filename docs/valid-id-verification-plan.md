# Plan: eligibility check and automatic valid ID verification (new application)

Status: **built on December 9, 2026** (the accuracy test with real ID photos was skipped at the owner's request). All decisions
confirmed with the project owner on December 9, 2026.

As built: `services/ValidIdVerificationService.php` (reading and checks), `services/ApplicationIntakeService.php` (steps 1-2,
locks, saving), views `step-eligibility.php`, `step-valid-id.php`, `valid-id-result.php`, `valid-id-checks.php`, the staff card
`views/partials/intake-card.php`, `public/css/intake.css`, `public/js/valid-id.js`, the table `application_intake`
(`database/migrate_valid_id.php`; also created automatically), the setting `valid_id_check` (System Settings → Valid ID Check),
and the test `database/test_valid_id_verification.php`. A stopped ID shows "Try again", so the Solo Parent can continue after
MSWDO corrects the account name; the same checks apply again.

## 1. Goal

A Solo Parent who starts a **new application** first answers the eligibility questions, then takes a photo of their valid ID
(or uploads one). The system reads the ID with Tesseract OCR, **verifies it automatically** and **fills the application form**
with what it read. The eligibility answers are connected to the form too: the situation becomes the category, and the
residence answer is compared with the address on the ID.

- The eligibility check **moves from the Home page into the application** (the public checker is removed).
- MSWDO staff do not check the valid ID on screen; they compare it with the physical ID at the interview.
- Unchanged: renewals, and the checking of the other supporting documents (MSWDO staff still verify those).

## 2. The new application, step by step

| # | Step | Status |
|---|---|---|
| 1 | **Eligibility** | moved here from the Home page |
| 2 | **Valid ID** | new |
| 3 | Personal Info | filled in from steps 1 and 2 |
| 4 | Children | as today |
| 5 | Documents | as today |
| 6 | Review | as today, plus the eligibility answers and the ID result |

### Step 1 – Eligibility

The three questions, unchanged:

1. Are you a resident of Virac, Catanduanes?
2. Which best describes your situation? (the nine Solo Parent categories, "None of these apply to me", "I'm not sure")
3. Are you solely caring for a child below 22 years old?

- If they answered within the **last 30 days**, the step shows a summary ("May be eligible · Death of the spouse") with
  **Change answers** and **Continue**. Older answers are asked again.

| Answer | What happens |
|---|---|
| Not a resident of Virac | **continue**, flagged for staff: "Not a Virac resident" |
| "None of these apply to me" | **stop**: the reason and "If you think this is wrong, contact MSWDO" (no category to apply under) |
| Not solely caring for a qualifying child | **stop**: the reason and "If you think this is wrong, contact MSWDO" |
| Any "I'm not sure" | **continue**, flagged for staff: "Eligibility unclear" |
| Everything else | **continue** |

### Step 2 – Valid ID

1. Choose the ID type: **PhilSys National ID** or **Driver's License**.
2. **Take a photo** (opens the phone camera: a file input with `capture`, which works without HTTPS) or **Upload a photo**.
3. Tick the consent: "I agree that MSWDO stores this ID photo for my application."
4. Press **Verify my ID**. The screen shows "Checking your ID…" for a few seconds.
5. Result:
   - **Verified** → go to Personal Info, with the details filled in.
   - **Not verified** → a plain reason ("The photo is blurry", "We could not read the ID number") and **Retake**. This counts
     as a failed try. After the **3rd** failed try, **Type my details instead** appears, and the application is marked
     **"Valid ID not verified by the system"**.
   - **Stopped** (not counted as a try, no manual option):
     - the name on the ID does not match the account name: "The name on your ID does not match your account name. Please
       contact MSWDO." (an administrator can correct the account name in User Management);
     - the ID number is already used on another account: "This ID is already used by another account. Please contact MSWDO."

### Step 3 – Personal Info

| Field | Verified ID | Typed manually (after 3 failed tries) |
|---|---|---|
| Full name | from the ID, **locked** | the account name, **locked** (so the manual route cannot change the name) |
| Birthdate | from the ID, **locked** | typed |
| Sex, address, barangay | filled in when read, **editable** | typed |
| Category | from the situation answer, **locked** (change it through "Change answers"); chosen here only when the situation was "I'm not sure" | same |
| Civil status, contact | as today | as today |

Residence: when the address read from the ID contains "Virac", the step shows "Residence confirmed by your valid ID";
otherwise staff see a flag ("Address on the ID is outside Virac"). It never stops the application: IDs are often outdated,
and the barangay certificate shows the current address.

## 3. What the system checks on the valid ID

| Check | Passes when |
|---|---|
| Clear photo | sharp enough, bright enough, large enough (the existing image quality check) |
| Readable | Tesseract reads enough text |
| Real ID layout | the words expected on that ID type are found (PhilSys: "PHILIPPINE IDENTIFICATION", "REPUBLIC OF THE PHILIPPINES"; Driver's License: "LAND TRANSPORTATION OFFICE", "DRIVER'S LICENSE") |
| ID number | matches the type's format: PhilSys PCN, 16 digits (`1234-5678-9012-3456`); Driver's License `A12-34-567890` |
| Name | every word of the account name appears in the name on the ID, in any order (the account may lack the middle name; a one-letter OCR slip is allowed in words of 5+ letters, as in the existing document name check) |
| Birthdate | read, and a real date in the past |
| Not expired | Driver's License only (PhilSys cards have no expiry) |
| Not reused | the ID number is not on another account's application |

What is read, by ID type:

| Field | PhilSys (front) | Driver's License |
|---|---|---|
| Name | Last Name, Given Names, Middle Name | Last Name, First Name, Middle Name |
| Birthdate | Date of Birth (e.g. JANUARY 01, 1990) | Date of Birth (YYYY/MM/DD) |
| Sex | not on the front | Sex (M/F) |
| Address | Address | Address |
| ID number | PCN | License No. |
| Expiry | none | Expiration Date |

## 4. What staff and the administrator see

- **Staff, on the application:** an **"Eligibility and valid ID"** card with
  - the three answers and any flag ("Not a Virac resident", "Eligibility unclear", "Address on the ID is outside Virac");
  - the ID photo, ID type, ID number and the details read;
  - "Verified by the system" or "Not verified by the system (typed manually)".
  They compare it with the physical ID at the interview (the interview checklist already has "valid ID (name and birthdate
  match)").
- **Administrator:** an on/off switch for the valid ID step in System Settings (off: the form skips step 2 and works as
  today). Eligibility Logs stay; new checks all come from signed-in Solo Parents.

## 5. What is removed or changed outside the form

| Place | Change |
|---|---|
| Home page (`includes/portal/overview.php`) | the "Check eligibility" button and section removed; the "Who is eligible" information list stays, ending with "Create an account to apply" |
| Menu (`includes/header.php`) | the "Check eligibility" link removed |
| Site search (`includes/portal/search.php`) | the "Eligibility Checker" result removed |
| `eligibility.php` and `views/home/eligibility*.php` | the page sends visitors to sign-in / Apply (old links, bookmarks and printed QR codes keep working) |
| Guest checks (`EligibilityService::claimForUser`) | no new guest checks; existing ones stay in the logs |
| Solo Parent dashboard | the "Your preliminary eligibility check" note removed (the application's step 1 replaces it) |
| Translations, Help/FAQ, README, manuscript | updated to the new place |

## 6. What gets built

| Part | Where |
|---|---|
| Eligibility step | new `views/applicant/application/step-eligibility.php`, reusing `EligibilityService` (questions, rules, saving); the answers saved with the draft and linked to the application |
| Valid ID reading and checks | new `services/ValidIdVerificationService.php`: improves the photo (greyscale, contrast, enlarge) with GD, runs Tesseract (reusing `AutoVerificationService::ocrBinary()`), reads the fields per ID type, runs the checks, returns verified / not verified / stopped with reasons |
| Valid ID step | new `views/applicant/application/step-valid-id.php` |
| Form flow | the six steps in `services/ApplicationService.php` and `controllers/ApplicationController.php`; locked fields and the residence note in `step-personal.php`; the step bar shows six steps |
| Saving | the ID photo kept in the draft folder, then saved with the application as the document **"Valid ID"** ("Verified by: System", or "Pending" for staff when typed manually); new columns on `applications`: eligibility check, ID type, ID number, verification result, what was read and each check's result; a database migration script |
| Staff card | the "Eligibility and valid ID" card on the application page |
| Admin switch | System Settings |
| Home page removal | the files in section 5 |
| Drafts | a draft started before this goes live opens at step 1 |
| Translations | Filipino text for every new message |
| Tests | reading and checks on generated ID-like images (both types, each failure, name mismatch, reused number, expired license); the eligibility step rules (stop, continue, flag, 30 days) |

## 7. Order of work

1. **Accuracy test, before anything is built.** Run Tesseract on real phone photos of a PhilSys ID and a Driver's License
   (front, normal light, 5 to 10 photos). Measure, per photo, whether the name, birthdate and ID number were read correctly.
   Go ahead only if the **name and ID number are read correctly in at least 8 of 10 photos**. If not, try better photo
   preparation, then Tesseract.js, before going on. The photos are used for the test only and are not kept in the project.
2. `ValidIdVerificationService` and its test.
3. The Eligibility step and the Home page removal.
4. The Valid ID step, the locked fields, saving the results, the migration.
5. The staff card and the admin switch.
6. Full browser test of a new application (light, dark, phone), on a copy of the database.
7. Update `docs/automated-verification.md`, the Help/FAQ, the README and the manuscript.

## 8. All decisions

| # | Question | Decision |
|---|---|---|
| V1 | Which IDs | PhilSys National ID and Driver's License only, to start |
| V2 | Editing what was read | name and birthdate locked; sex, address, barangay editable |
| V3 | Verification keeps failing | after 3 failed tries, type the details manually; marked "not verified by the system" |
| V4 | ID name differs from the account name | stop; no manual fallback, no account change |
| V5 | Where it runs | the XAMPP server (Tesseract 5.4 installed) |
| V6 | Renewals | not included |
| E0 | Home page eligibility check | removed; moved into the application as step 1 |
| E1 | Not a Virac resident / "None of these" / no qualifying child / "not sure" | continue, flagged / stop / stop / continue, flagged |
| E2 | Category | locked to the situation answer (except "not sure") |
| E3 | ID address outside Virac | flag for staff, do not stop |
| E4 | How long a check counts | 30 days |

## 9. Known limits

- **Fakes:** OCR reads text; it cannot tell a real card from a printed or edited one. The interview with the physical ID is the
  safeguard.
- **Accuracy:** phone photos with glare or tilt may be misread; the retake and the manual route cover this.
- **Hosting:** Tesseract runs on the XAMPP server. An online host must be able to run it (or the reading moves to Tesseract.js
  in the browser).
- **Privacy (RA 10173):** ID photos and numbers are sensitive personal information. Consent is asked before the photo is sent;
  the photo is stored with the other application documents (not publicly reachable) and follows the same retention.
