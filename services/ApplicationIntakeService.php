<?php
require_once __DIR__ . '/EligibilityService.php';
require_once __DIR__ . '/ValidIdVerificationService.php';
require_once __DIR__ . '/../models/Document.php';

/**
 * The Eligibility Checker in front of the new application form (docs/eligibility-gate-plan.md, docs/valid-id-verification-plan.md):
 *
 *   Part 1 Questions  the three eligibility questions; the situation answer becomes the category
 *   Part 2 Valid ID   a photo of a PhilSys ID or Driver's License, verified automatically (ValidIdVerificationService): read on
 *                     the server by Tesseract, or on the Solo Parent's phone by Tesseract.js when the server cannot run it
 *   Result            "You're eligible", then the form's own steps 1-4 (Personal Info, Children, Documents, Review)
 *
 * A Solo Parent with no application is sent to the checker after login until it is passed or they are stopped (gateOpen()).
 *
 * All of it lives in the application draft:
 *   intro        'eligibility' | 'valid_id' | 'passed' | 'done'  (the form opens once it is 'done')
 *   eligibility  answers, check id, when, flags (not_resident, unclear), categoryId (null when the situation was "not sure")
 *   validId      type, file (staged photo), status (verified | not_verified | stopped | manual), tries, result, consent
 */
final class ApplicationIntakeService
{
    /** Answers given within this many days are offered again instead of asking the questions anew. */
    public const ANSWERS_VALID_DAYS = 30;
    public const DOC_KEY = 'validId';
    public const DOC_LABEL = 'Valid ID (PhilSys National ID or Driver\'s License)';

    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /** Draft keys for a new draft. */
    public static function freshFields(): array
    {
        return ['intro' => 'eligibility', 'eligibility' => null, 'validId' => self::freshValidId()];
    }

    public static function freshValidId(): array
    {
        return ['type' => '', 'file' => null, 'status' => null, 'tries' => 0, 'result' => null, 'consent' => false];
    }

    /** The intro step the draft must show, or 'done'. */
    public static function current(array $draft): string
    {
        $intro = (string) ($draft['intro'] ?? 'eligibility');
        if ($intro === 'valid_id' && !ValidIdVerificationService::enabled()) {
            return 'passed'; // the administrator switched the Valid ID part off while this draft waited on it
        }
        return in_array($intro, ['eligibility', 'valid_id', 'passed', 'done'], true) ? $intro : 'eligibility';
    }

    /** The part after the questions: the valid ID part when it is on and not settled, else the result. */
    public static function afterEligibility(array $draft): string
    {
        $status = $draft['validId']['status'] ?? null;
        return ValidIdVerificationService::enabled() && !in_array($status, ['verified', 'manual'], true) ? 'valid_id' : 'passed';
    }

    /** Stopped by the checker: "none of these apply", no child, or an ID with another name or already used. */
    public static function stopped(array $draft): bool
    {
        return !empty($draft['eligibility']['stopped']) || ($draft['validId']['status'] ?? null) === ValidIdVerificationService::STOPPED;
    }

    /**
     * Whether this Solo Parent must stay on the checker (decisions 1-2 of docs/eligibility-gate-plan.md): only an account with no
     * application of any kind (so no Solo Parent ID either), whose checker is not passed yet and who was not stopped. A stopped
     * Solo Parent may open the dashboard; renewals and existing applicants are never held.
     */
    public static function gateOpen(array $applications, ?array $draft): bool
    {
        if ($applications) {
            return false;
        }
        $draft ??= self::freshFields();
        return self::current($draft) !== 'done' && !self::stopped($draft);
    }

    // ---- Step 1: eligibility ----

    /**
     * The rules for the three answers (decisions E1a–E1d):
     *   "None of these apply to me" or not solely caring for a child → stop, with the reason
     *   not a Virac resident → continue, flag not_resident;  any "I'm not sure" → continue, flag unclear
     * @return array{stop: ?string, flags: list<string>, categoryName: ?string}
     */
    public static function judge(array $answers): array
    {
        $flags = [];
        if ($answers['circ'] === EligibilityService::NONE_OPTION) {
            return ['stop' => 'Your situation does not match the circumstances listed under RA 8972 / RA 11861, so a Solo Parent ID cannot be applied for.', 'flags' => [], 'categoryName' => null];
        }
        if ($answers['child'] === 'No') {
            return ['stop' => 'The Solo Parent ID requires that you solely care for a qualifying child.', 'flags' => [], 'categoryName' => null];
        }
        if ($answers['resident'] === 'No') {
            $flags[] = 'not_resident';
        }
        if (in_array(EligibilityService::UNSURE_OPTION, $answers, true)) {
            $flags[] = 'unclear';
        }
        $category = in_array($answers['circ'], [EligibilityService::NONE_OPTION, EligibilityService::UNSURE_OPTION], true) ? null : $answers['circ'];
        return ['stop' => null, 'flags' => $flags, 'categoryName' => $category];
    }

    /** Recent answers (last ANSWERS_VALID_DAYS days) of this account, as stored by the eligibility check, or null. */
    public function recentAnswers(int $userId): ?array
    {
        $latest = (new EligibilityService($this->pdo))->latestForUser($userId);
        if (!$latest || strtotime((string) $latest['checkedAt']) < strtotime('-' . self::ANSWERS_VALID_DAYS . ' days')) {
            return null;
        }
        return $latest;
    }

    /**
     * Applies answers to the draft. A new check is stored (it appears in the administrator's Eligibility Logs) unless $checkId says
     * these are answers already stored. Returns the draft and the stop reason (null to go on).
     * @return array{0: array, 1: ?string}
     */
    public function applyAnswers(array $user, array $draft, array $answers, ?int $checkId = null, ?string $checkedAt = null): array
    {
        $eligibility = new EligibilityService($this->pdo);
        if ($checkId === null) {
            $checkId = (int) ($eligibility->record($answers, (int) $user['id'])['id'] ?? 0);
            $checkedAt = date('Y-m-d H:i:s');
        }
        $judged = self::judge($answers);
        $categoryId = null;
        if ($judged['categoryName'] !== null) {
            $stmt = $this->pdo->prepare('SELECT id FROM categories WHERE name = ? AND is_active = 1');
            $stmt->execute([$judged['categoryName']]);
            $categoryId = ($id = $stmt->fetchColumn()) ? (int) $id : null;
        }
        $draft['eligibility'] = ['answers' => $answers, 'checkId' => $checkId, 'at' => $checkedAt ?? date('Y-m-d H:i:s'),
            'flags' => $judged['flags'], 'categoryId' => $categoryId, 'stopped' => $judged['stop']];
        if ($judged['stop'] !== null) {
            $draft['intro'] = 'eligibility';
            return [$draft, $judged['stop']];
        }
        if ($categoryId !== null) {
            $draft['categoryId'] = $categoryId;
        }
        $draft['intro'] = self::afterEligibility($draft);
        return [$draft, null];
    }

    // ---- Step 2: valid ID ----

    /**
     * Stages the chosen photo, reads and checks it, and records the try. A not verified result counts as a failed try; a verified
     * result fills the form fields (name and birthdate are then locked, see lockFields()).
     * $phoneText is what the Solo Parent's browser read (Tesseract.js), used only when this server cannot read IDs itself.
     * @return array{0: array, 1: ?string} [draft, upload error]
     */
    public function verifyId(array $user, array $draft, string $type, array $file, string $draftDir, DocumentValidationService $files, ?string $phoneText = null): array
    {
        $id = ($draft['validId'] ?? []) + self::freshValidId();
        if (!isset(ValidIdVerificationService::TYPES[$type])) {
            return [$draft, 'Choose the type of your ID.'];
        }
        $stored = $files->storeDocument($file, $draftDir, true);
        if (!$stored['ok']) {
            return [$draft, $stored['error']];
        }
        if (!empty($id['file']['stored_name'])) {
            @unlink($draftDir . '/' . basename((string) $id['file']['stored_name']));
        }
        $meta = $stored['meta'];
        $meta['path'] = $draftDir . '/' . basename((string) $meta['stored_name']);
        $reader = new ValidIdVerificationService($this->pdo);
        $result = self::readerMissing()
            ? $reader->verifyReadText($meta['path'], $type, $phoneText, (string) $user['full_name'], (int) $user['id'])
            : $reader->verify($meta['path'], $type, (string) $user['full_name'], (int) $user['id']);
        $id['type'] = $type;
        $id['file'] = $meta;
        $id['result'] = $result;
        $id['status'] = $result['status'];
        $id['consent'] = true;
        if ($result['status'] === ValidIdVerificationService::NOT_VERIFIED) {
            $id['tries'] = (int) $id['tries'] + 1;
        }
        $draft['validId'] = $id;
        if ($result['status'] === ValidIdVerificationService::VERIFIED) {
            $fields = $result['fields'];
            $draft['fullName'] = (string) $user['full_name'];
            $draft['birthdate'] = (string) $fields['birthdate'];
            foreach (['sex' => 'sex', 'address' => 'address', 'barangay' => 'barangay'] as $from => $to) {
                if (!empty($fields[$from])) {
                    $draft[$to] = (string) $fields[$from];
                }
            }
            $draft['intro'] = 'passed';
        }
        audit_log($this->pdo, (int) $user['id'], $user['full_name'], $user['role'], 'Valid ID Check', 'user', (int) $user['id'],
            ValidIdVerificationService::TYPES[$type] . ': ' . $result['status'] . (($result['read_on'] ?? '') === 'phone' ? ' (read on the phone)' : '') . ($result['reason'] ? ' — ' . $result['reason'] : ''));
        return [$draft, null];
    }

    /**
     * The Solo Parent may type the details instead (the account name stays locked) after MAX_TRIES failed tries, or when this
     * server cannot read IDs and their phone could not load the reader either (an old browser, or no connection to download it).
     */
    public static function canTypeManually(array $draft): bool
    {
        $id = $draft['validId'] ?? [];
        if (($id['status'] ?? null) === ValidIdVerificationService::STOPPED) {
            return false;
        }
        if (self::readerMissing() && !empty($id['phoneReaderFailed'])) {
            return true;
        }
        return (int) ($id['tries'] ?? 0) >= ValidIdVerificationService::MAX_TRIES && ($id['status'] ?? null) === ValidIdVerificationService::NOT_VERIFIED;
    }

    /** No reader on this server: the details are typed and the application is marked "not verified by the system". */
    public static function readerMissing(): bool
    {
        return !ValidIdVerificationService::readerAvailable();
    }

    // ---- The form's locks ----

    /**
     * The barangay written in a complete address ("Purok 1, Brgy. Concepcion, Virac" → "Concepcion"; "BARANGAY 133, CALOOCAN" → "133"),
     * or '' when the address does not name one. The form has no separate barangay field: it is taken from the address.
     */
    public static function barangayFromAddress(string $address): string
    {
        if (!preg_match('/\b(?:BRGY|BARANGAY|BGY)\.?\s*([\p{L}0-9][\p{L}0-9 .\-]{0,60}?)\s*(?:,|$)/iu', trim($address), $m)) {
            return '';
        }
        $name = trim($m[1], ' .-');
        return mb_substr(ctype_upper(preg_replace('/[^A-Za-z]/', '', $name)) ? mb_convert_case(mb_strtolower($name), MB_CASE_TITLE) : $name, 0, 100);
    }

    /** Which Personal Info fields are fixed: name and birthdate from a verified ID, the name when typed manually, the category from the situation. */
    public static function locks(array $draft): array
    {
        $status = $draft['validId']['status'] ?? null;
        return [
            'fullName' => in_array($status, ['verified', 'manual'], true),
            'birthdate' => $status === 'verified',
            // The Driver's License shows sex; the front of the National ID does not, so there it stays a choice.
            'sex' => $status === 'verified' && in_array($draft['validId']['result']['fields']['sex'] ?? null, ['Male', 'Female'], true),
            'category' => !empty($draft['eligibility']['categoryId']),
        ];
    }

    /** Puts the locked values back, whatever the form sent (the account name is the draft's accountName, set when it is loaded). */
    public static function lockFields(array $draft): array
    {
        $locks = self::locks($draft);
        if ($locks['fullName'] && (string) ($draft['accountName'] ?? '') !== '') {
            $draft['fullName'] = (string) $draft['accountName'];
        }
        if ($locks['birthdate'] && !empty($draft['validId']['result']['fields']['birthdate'])) {
            $draft['birthdate'] = (string) $draft['validId']['result']['fields']['birthdate'];
        }
        if ($locks['sex']) {
            $draft['sex'] = (string) $draft['validId']['result']['fields']['sex'];
        }
        if ($locks['category']) {
            $draft['categoryId'] = (int) $draft['eligibility']['categoryId'];
        }
        return $draft;
    }

    /** Why the draft cannot be submitted yet because of the Eligibility Checker (null when it can). */
    public static function submitProblem(array $draft): ?string
    {
        if (self::current($draft) !== 'done' || empty($draft['eligibility']) || !empty($draft['eligibility']['stopped'])) {
            return 'Finish the Eligibility Checker first.';
        }
        $status = $draft['validId']['status'] ?? null;
        if (ValidIdVerificationService::enabled() && !in_array($status, ['verified', 'manual'], true)) {
            return 'Verify your valid ID first.';
        }
        return null;
    }

    /** Flags for staff: the eligibility flags plus "address on the ID outside Virac". */
    public static function flags(array $draft): array
    {
        $flags = $draft['eligibility']['flags'] ?? [];
        $fields = $draft['validId']['result']['fields'] ?? null;
        if (($draft['validId']['status'] ?? null) === 'verified' && $fields && empty($fields['virac'])) {
            $flags[] = 'address_outside_virac';
        }
        if (($draft['validId']['status'] ?? null) === 'manual') {
            $flags[] = 'id_not_verified';
        }
        if (($draft['validId']['status'] ?? null) === 'verified' && ($draft['validId']['result']['read_on'] ?? null) === 'phone') {
            $flags[] = 'id_read_on_phone';
        }
        return array_values(array_unique($flags));
    }

    public const FLAG_LABELS = [
        'not_resident' => 'Answered "not a resident of Virac"',
        'unclear' => 'Eligibility unclear (answered "I\'m not sure")',
        'address_outside_virac' => 'Address on the ID is outside Virac',
        'id_not_verified' => 'Valid ID not verified by the system (details typed manually)',
        'id_read_on_phone' => 'Valid ID read on the Solo Parent\'s phone: compare the photo with the details',
        // Renewal "Confirm your situation" (RenewalService::CONFIRMATIONS)
        'renewal_not_resident' => 'Renewal: answered no longer living in Virac',
        'renewal_situation_changed' => 'Renewal: answered situation changed (category may need updating)',
    ];

    // ---- Submission ----

    /**
     * Inside the submission transaction: stores the ID photo with the application (doc_key validId; Verified by the system when it
     * was verified, otherwise waiting for staff) and the answers and result. Returns final path => draft path for the moved file.
     */
    public function storeWithApplication(int $applicationId, array $user, array $draft, ApplicationService $applications): array
    {
        // The table already exists here: ApplicationService::submit() makes it before the transaction (CREATE TABLE would commit it).
        $id = $draft['validId'] ?? self::freshValidId();
        $moved = [];
        $documentId = null;
        if (!empty($id['file']['stored_name']) && in_array($id['status'], ['verified', 'manual'], true)) {
            $meta = $id['file'];
            $meta['path'] = $applications->draftDir((int) $user['id']) . '/' . basename((string) $meta['stored_name']);
            $moved = $applications->storeDraftDocuments($applicationId, [self::DOC_KEY => $meta], $user);
            $stmt = $this->pdo->prepare('SELECT id FROM application_documents WHERE application_id = ? AND doc_key = ?');
            $stmt->execute([$applicationId, self::DOC_KEY]);
            $documentId = (int) $stmt->fetchColumn() ?: null;
            if ($documentId && $id['status'] === 'verified') {
                $this->pdo->prepare("UPDATE application_documents SET verification_status = 'VERIFIED', verified_at = NOW(), staff_remarks = ? WHERE id = ?")
                    ->execute(['Verified automatically by the system.', $documentId]);
                (new Document($this->pdo))->addStatusHistory($documentId, $applicationId, self::DOC_KEY, 'FOR_VERIFICATION', 'VERIFIED',
                    'Verified automatically by the system (valid ID check).', ['id' => null, 'full_name' => 'System (automatic check)', 'role' => 'system']);
            }
        }
        $fields = $id['result']['fields'] ?? [];
        $this->pdo->prepare('INSERT INTO application_intake (application_id, user_id, eligibility_json, flags_json, id_type, id_number, id_status, id_tries, id_fields_json, id_checks_json, id_document_id)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([
                $applicationId, (int) $user['id'],
                json_encode(['answers' => $draft['eligibility']['answers'] ?? null, 'at' => $draft['eligibility']['at'] ?? null, 'checkId' => $draft['eligibility']['checkId'] ?? null]),
                json_encode(self::flags($draft)),
                $id['type'] ?: null,
                $id['status'] === 'verified' ? ($fields['id_number'] ?? null) : null,
                $id['status'] === 'verified' ? 'verified' : ($id['status'] === 'manual' ? 'not_verified' : null),
                (int) $id['tries'],
                $fields ? json_encode($fields) : null,
                !empty($id['result']['checks']) ? json_encode($id['result']['checks']) : null,
                $documentId,
            ]);
        return $moved;
    }
}
