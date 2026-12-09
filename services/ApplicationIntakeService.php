<?php
require_once __DIR__ . '/EligibilityService.php';
require_once __DIR__ . '/ValidIdVerificationService.php';
require_once __DIR__ . '/../models/Document.php';

/**
 * The two steps in front of the new application form (docs/valid-id-verification-plan.md):
 *
 *   1 Eligibility  the three questions (moved here from the Home page); the situation answer becomes the category
 *   2 Valid ID     a photo of a PhilSys ID or Driver's License, verified automatically (ValidIdVerificationService)
 *
 * Both live in the application draft:
 *   intro        'eligibility' | 'valid_id' | 'done'  (the form's own steps 1-4 open once it is 'done')
 *   eligibility  answers, check id, when, flags (not_resident, unclear), categoryId (null when the situation was "not sure")
 *   validId      type, file (staged photo), status (verified | not_verified | stopped | manual), tries, result, consent
 *
 * The rest of the wizard keeps its own step numbers 1-4; on screen they are shown as steps 3-6.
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
            return 'done'; // the administrator switched the Valid ID step off while this draft waited on it
        }
        return in_array($intro, ['eligibility', 'valid_id', 'done'], true) ? $intro : 'eligibility';
    }

    /** The step after the eligibility step: the valid ID step when it is on and not settled, else the form. */
    public static function afterEligibility(array $draft): string
    {
        $status = $draft['validId']['status'] ?? null;
        return ValidIdVerificationService::enabled() && !in_array($status, ['verified', 'manual'], true) ? 'valid_id' : 'done';
    }

    /** The step number shown on screen (1 Eligibility, 2 Valid ID, 3-6 the form's steps 1-4). */
    public static function screenStep(array $draft): int
    {
        return match (self::current($draft)) {
            'eligibility' => 1,
            'valid_id' => 2,
            default => (int) $draft['step'] + 2,
        };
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
     * @return array{0: array, 1: ?string} [draft, upload error]
     */
    public function verifyId(array $user, array $draft, string $type, array $file, string $draftDir, DocumentValidationService $files): array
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
        $result = (new ValidIdVerificationService($this->pdo))->verify($meta['path'], $type, (string) $user['full_name'], (int) $user['id']);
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
            $draft['intro'] = 'done';
        }
        audit_log($this->pdo, (int) $user['id'], $user['full_name'], $user['role'], 'Valid ID Check', 'user', (int) $user['id'],
            ValidIdVerificationService::TYPES[$type] . ': ' . $result['status'] . ($result['reason'] ? ' — ' . $result['reason'] : ''));
        return [$draft, null];
    }

    /** After MAX_TRIES failed tries the Solo Parent may type the details instead (the account name stays locked). */
    public static function canTypeManually(array $draft): bool
    {
        $id = $draft['validId'] ?? [];
        return (int) ($id['tries'] ?? 0) >= ValidIdVerificationService::MAX_TRIES && ($id['status'] ?? null) === ValidIdVerificationService::NOT_VERIFIED;
    }

    /** No reader on this server: the details are typed and the application is marked "not verified by the system". */
    public static function readerMissing(): bool
    {
        return !ValidIdVerificationService::readerAvailable();
    }

    // ---- The form's locks ----

    /** Which Personal Info fields are fixed: name and birthdate from a verified ID, the name when typed manually, the category from the situation. */
    public static function locks(array $draft): array
    {
        $status = $draft['validId']['status'] ?? null;
        return [
            'fullName' => in_array($status, ['verified', 'manual'], true),
            'birthdate' => $status === 'verified',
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
        if ($locks['category']) {
            $draft['categoryId'] = (int) $draft['eligibility']['categoryId'];
        }
        return $draft;
    }

    /** Why the draft cannot be submitted yet because of steps 1-2 (null when it can). */
    public static function submitProblem(array $draft): ?string
    {
        if (self::current($draft) !== 'done' || empty($draft['eligibility']) || !empty($draft['eligibility']['stopped'])) {
            return 'Finish the Eligibility step first.';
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
        return array_values(array_unique($flags));
    }

    public const FLAG_LABELS = [
        'not_resident' => 'Answered "not a resident of Virac"',
        'unclear' => 'Eligibility unclear (answered "I\'m not sure")',
        'address_outside_virac' => 'Address on the ID is outside Virac',
        'id_not_verified' => 'Valid ID not verified by the system (details typed manually)',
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
