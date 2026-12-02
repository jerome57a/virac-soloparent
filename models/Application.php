<?php
require_once __DIR__ . '/Model.php';
require_once __DIR__ . '/../services/InterviewDateFeature.php';

/** Data access for applications and their status history, as seen by the owning applicant. */
class Application extends Model
{
    public const EDITABLE_STATUSES = ['Pending Review', 'Under Verification', 'For Revision'];
    public const CHECKLIST_EDITABLE_STATUSES = ['Pending Review', 'Under Verification', 'For Revision', 'Interview Scheduled'];
    public const STATUSES = ['Pending Review', 'Under Verification', 'For Revision', 'Interview Scheduled', 'Approved', 'ID Released', 'Rejected'];
    public const ELIGIBILITY_STATUSES = ['Not Assessed', 'Eligible', 'Not Eligible'];
    /** Still being processed by MSWD -- documents can be verified. After a final decision they are frozen. */
    public const IN_PROGRESS_STATUSES = ['Pending Review', 'Under Verification', 'For Revision', 'Interview Scheduled'];

    /**
     * The controlled processing workflow: which status MSWD staff may move an
     * application to from each status. "Interview Scheduled" is only ever set
     * by booking/scheduling an appointment; Rejected and ID Released are final.
     * (These are the spec's Pending / Under Review / For Revision / Interview
     * Scheduled / Approved / Rejected, plus ID Released after approval.)
     */
    public const TRANSITIONS = [
        'Pending Review'      => ['Under Verification', 'For Revision', 'Rejected'],
        'Under Verification'  => ['For Revision', 'Approved', 'Rejected'],
        'For Revision'        => ['Under Verification', 'Rejected'],
        'Interview Scheduled' => ['Under Verification', 'For Revision', 'Approved', 'Rejected'],
        'Approved'            => [],
        'ID Released'         => [],
        'Rejected'            => [],
    ];
    /** Decisions the applicant must be given a reason for. */
    public const REASON_REQUIRED = ['For Revision', 'Rejected'];
    /** Button wording for each target status on the staff decision panel. */
    public const ACTION_LABELS = [
        'Under Verification' => 'Start Review',
        'For Revision'       => 'Request Corrections',
        'Approved'           => 'Approve',
        'Rejected'           => 'Reject',
    ];

    // ---- Staff queue / search ----

    /** Staff queue search. $filters: status, type, barangay, q (each optional). Returns ['rows', 'total', 'page', 'totalPages']. */
    public function search(array $filters, int $page, int $perPage): array
    {
        $where = '1=1';
        $params = [];
        if (in_array($filters['status'] ?? '', self::STATUSES, true)) {
            $where .= ' AND a.status = ?';
            $params[] = $filters['status'];
        }
        if (($filters['queue'] ?? '') === 'interview_pending') {
            // Not given an interview yet: still being reviewed, verified or corrected (the dashboard's New applications / Renewals).
            $where .= " AND a.status IN ('Pending Review','Under Verification','For Revision')";
        }
        if (in_array($filters['type'] ?? '', ['new', 'renewal'], true)) {
            $where .= ' AND a.type = ?';
            $params[] = $filters['type'];
        }
        if (in_array($filters['auto'] ?? '', ['ready', 'review', 'fix'], true)) {
            // The latest saved automated-verification result (application_auto_checks).
            $where .= ' AND (SELECT c.verdict FROM application_auto_checks c WHERE c.application_id = a.id ORDER BY c.id DESC LIMIT 1) = ?';
            $params[] = $filters['auto'];
        }
        if (($filters['waiting'] ?? 0) > 0) {
            // Pending Review / Under Verification with no status change for N days (the admin's "waiting" watch).
            $where .= " AND a.status IN ('Pending Review','Under Verification')"
                . ' AND COALESCE((SELECT MAX(h.changed_at) FROM application_status_history h WHERE h.application_id = a.id), a.submitted_at) < (NOW() - INTERVAL ' . (int) $filters['waiting'] . ' DAY)';
        }
        if (($filters['barangay'] ?? '') !== '') {
            $where .= ' AND a.barangay LIKE ?';
            $params[] = '%' . $filters['barangay'] . '%';
        }
        if (($filters['q'] ?? '') !== '') {
            $where .= ' AND (a.reference_no LIKE ? OR a.full_name LIKE ?)';
            $params[] = '%' . $filters['q'] . '%';
            $params[] = '%' . $filters['q'] . '%';
        }

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM applications a WHERE $where");
        $countStmt->execute($params);
        $pager = paginate((int) $countStmt->fetchColumn(), $page, $perPage);

        $stmt = $this->pdo->prepare(
            "SELECT a.*, c.name AS category_name FROM applications a JOIN categories c ON c.id = a.category_id
             WHERE $where ORDER BY a.submitted_at DESC, a.id DESC LIMIT {$pager['perPage']} OFFSET {$pager['offset']}"
        );
        $stmt->execute($params);
        return ['rows' => $stmt->fetchAll()] + $pager;
    }

    /** status => count across all applications. */
    public function countsByStatus(): array
    {
        return $this->pdo->query('SELECT status, COUNT(*) AS n FROM applications GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** Every application with category and reviewer name, newest first, for the CSV export. */
    public function allForExport(): array
    {
        return $this->pdo->query(
            'SELECT a.reference_no, a.type, a.full_name, c.name AS category_name, a.status, a.mobile, a.email, r.full_name AS reviewer_name, a.submitted_at
             FROM applications a
             JOIN categories c ON c.id = a.category_id
             LEFT JOIN users r ON r.id = a.reviewed_by
             ORDER BY a.submitted_at DESC'
        )->fetchAll();
    }

    /** Count of applications matching a fixed, code-supplied WHERE clause (never user input). */
    /**
     * New forms on the staff dashboard, oldest first: a Solo Parent stays here until staff ACT on the form, not just open it.
     * Staff have not acted while the application is Pending Review or Under Verification and no interview date was ever given
     * (no appointment) and no correction was ever asked for: no document is marked Needs Correction now, no correction text
     * (document_correction) was logged for it, and it was never For Revision. Giving the interview date, or asking for a correction,
     * takes it off this list (it then shows under the action that follows: after the Solo Parent sends the file again, under
     * "Re-uploaded documents"); so does verifying every document, which puts it under "Set the interview date" (the dashboard
     * removes those, see StaffController::workLists).
     *
     * @return array<int, array{id: int, reference_no: string, full_name: string, type: string}>
     */
    public function newFormCandidates(): array
    {
        return $this->pdo->query(
            "SELECT a.id, a.reference_no, a.full_name, a.type FROM applications a
             WHERE a.status IN ('Pending Review','Under Verification')
               AND NOT EXISTS (SELECT 1 FROM appointments i WHERE i.application_id = a.id)
               AND NOT EXISTS (SELECT 1 FROM application_status_history h WHERE h.application_id = a.id AND h.status = 'For Revision')
               AND NOT EXISTS (SELECT 1 FROM application_documents d WHERE d.application_id = a.id AND d.verification_status = 'NEEDS_CORRECTION')
               AND NOT EXISTS (SELECT 1 FROM sms_logs s WHERE s.application_id = a.id AND s.template_key = 'document_correction')
             ORDER BY a.submitted_at, a.id"
        )->fetchAll();
    }

    /**
     * The staff dashboard list that comes straight from the applications table, oldest first:
     *   release_date Approved with no ID release date set yet.
     * (New forms: see newFormCandidates.)
     *
     * @return array{rows: array, total: int}
     */
    public function dashboardList(string $kind, int $limit = 5): array
    {
        $inProgress = "a.status IN ('" . implode("','", self::IN_PROGRESS_STATUSES) . "')";
        $when = 'NULL';
        $order = 'a.submitted_at, a.id';
        if ($kind === 'release_date') {
            $from = "applications a LEFT JOIN id_release_schedules r ON r.application_id = a.id AND r.released_at IS NULL WHERE a.status = 'Approved' AND r.scheduled_at IS NULL";
        } elseif ($kind === 'interview_booked') {
            // Interview date set and the interview not recorded yet (the day itself and later stay here until staff decide).
            $from = "applications a JOIN appointments i ON i.application_id = a.id WHERE $inProgress AND i.status = 'BOOKED'";
            [$when, $order] = ['i.scheduled_at', 'i.scheduled_at, a.id'];
        } elseif ($kind === 'handover') {
            // The ID release day has come (today, or earlier and not handed over): staff must confirm the handover and the ID's
            // expiration date. Approved, release date set, ID not yet released.
            $from = "applications a JOIN id_release_schedules r ON r.application_id = a.id WHERE a.status = 'Approved' AND r.released_at IS NULL AND r.scheduled_at IS NOT NULL AND DATE(r.scheduled_at) <= CURDATE()";
            [$when, $order] = ['r.scheduled_at', 'r.scheduled_at, a.id'];
        } elseif ($kind === 'release_scheduled') {
            // Approved, release date set and still ahead (when the day comes it moves to Handover ID).
            $from = "applications a JOIN id_release_schedules r ON r.application_id = a.id WHERE a.status = 'Approved' AND r.released_at IS NULL AND r.scheduled_at IS NOT NULL AND DATE(r.scheduled_at) > CURDATE()";
            [$when, $order] = ['r.scheduled_at', 'r.scheduled_at, a.id'];
        } elseif ($kind === 'renewals') {
            // Every renewal still in progress (not yet released or rejected), whatever step it is at; oldest first.
            $from = "applications a WHERE a.type = 'renewal' AND a.status NOT IN ('ID Released','Rejected')";
            [$when, $order] = ['a.submitted_at', 'a.submitted_at, a.id'];
        } else {
            return ['rows' => [], 'total' => 0];
        }
        $total = (int) $this->pdo->query("SELECT COUNT(*) FROM $from")->fetchColumn();
        $rows = $this->pdo->query("SELECT a.id, a.reference_no, a.full_name, a.type, a.status, $when AS when_at FROM $from ORDER BY $order LIMIT " . max(1, $limit))->fetchAll();
        return ['rows' => $rows, 'total' => $total];
    }

    public function countWhere(string $where): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM applications WHERE $where")->fetchColumn();
    }

    /** Shared staff activity, including work done before a new staff account was created. */
    public function recentlyReviewed(int $limit = 5): array
    {
        return $this->pdo->query(
            'SELECT a.*, r.full_name AS reviewer_name FROM applications a
             LEFT JOIN users r ON r.id = a.reviewed_by
             WHERE a.reviewed_by IS NOT NULL
             ORDER BY a.updated_at DESC, a.id DESC LIMIT ' . max(1, (int) $limit)
        )->fetchAll();
    }

    // ---- Single application (staff review) ----

    public function findForReview(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.*, c.name AS category_name, r.full_name AS reviewer_name,
                    acct.mobile AS account_mobile, acct.mobile_verified_at AS account_mobile_verified_at
             FROM applications a
             JOIN categories c ON c.id = a.category_id
             JOIN users acct ON acct.id = a.user_id
             LEFT JOIN users r ON r.id = a.reviewed_by
             WHERE a.id = ?'
        );
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public function children(int $applicationId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM application_children WHERE application_id = ?');
        $stmt->execute([$applicationId]);
        return $stmt->fetchAll();
    }

    public function history(int $applicationId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM application_status_history WHERE application_id = ? ORDER BY changed_at DESC, id DESC');
        $stmt->execute([$applicationId]);
        return $stmt->fetchAll();
    }

    /** Sets status + reviewer; new and renewed IDs expire one year after release. */
    public function setReviewedStatus(int $applicationId, string $status, int $staffId): void
    {
        if ($status === 'ID Released') {
            $this->pdo->prepare('UPDATE applications SET status = ?, reviewed_by = ?, id_expires_at = DATE_ADD(CURDATE(), INTERVAL 1 YEAR) WHERE id = ?')
                ->execute([$status, $staffId, $applicationId]);
            return;
        }
        $this->pdo->prepare('UPDATE applications SET status = ?, reviewed_by = ? WHERE id = ?')->execute([$status, $staffId, $applicationId]);
    }

    public function setEligibility(int $applicationId, string $status, ?string $remarks): void
    {
        $this->pdo->prepare('UPDATE applications SET eligibility_status = ?, eligibility_remarks = ? WHERE id = ?')
            ->execute([$status, $remarks, $applicationId]);
    }

    /** Every application of one applicant, newest first, with category name and interview (if any). */
    public function forUserDetailed(int $userId): array
    {
        // date_only is selected only when the column is proven present; absent or unknown keeps the legacy query.
        $dateOnlyColumn = InterviewDateFeature::dateOnlyColumnPresence($this->pdo) === 'present' ? ', i.date_only AS interview_date_only' : '';
        $stmt = $this->pdo->prepare(
            "SELECT a.*, c.name AS category_name, i.scheduled_at AS interview_at, i.location AS interview_location, i.status AS interview_status" . $dateOnlyColumn . "
             FROM applications a
             JOIN categories c ON c.id = a.category_id
             LEFT JOIN appointments i ON i.application_id = a.id AND i.status <> 'CANCELLED'
             WHERE a.user_id = ? ORDER BY a.submitted_at DESC"
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }

    public function forUser(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM applications WHERE user_id = ? ORDER BY submitted_at DESC');
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }

    /** The applicant's newest application that isn't Rejected (being processed, approved, or ID released), or null. */
    public function blockingForNewApplication(int $userId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM applications WHERE user_id = ? AND status <> 'Rejected' ORDER BY submitted_at DESC, id DESC LIMIT 1");
        $stmt->execute([$userId]);
        return $stmt->fetch() ?: null;
    }

    /** A renewal of this applicant's that is still being processed (not yet released or rejected), or null. */
    public function activeRenewal(int $userId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM applications WHERE user_id = ? AND type = 'renewal' AND status NOT IN ('ID Released', 'Rejected') ORDER BY id DESC LIMIT 1");
        $stmt->execute([$userId]);
        return $stmt->fetch() ?: null;
    }

    /** The record a renewal renews (reference, status, details) -- for staff "what changed" views. */
    public function findWithChildren(int $applicationId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT a.*, c.name AS category_name FROM applications a JOIN categories c ON c.id = a.category_id WHERE a.id = ?');
        $stmt->execute([$applicationId]);
        $app = $stmt->fetch();
        if (!$app) {
            return null;
        }
        $app['children'] = $this->children($applicationId);
        return $app;
    }

    public function findOwned(int $applicationId, int $userId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, user_id, reference_no, full_name, status, category_id FROM applications WHERE id = ? AND user_id = ?');
        $stmt->execute([$applicationId, $userId]);
        return $stmt->fetch() ?: null;
    }

    public function findByReference(string $ref): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM applications WHERE reference_no = ?');
        $stmt->execute([$ref]);
        return $stmt->fetch() ?: null;
    }

    /** Latest renewal filed for this particular ID, including its final outcome. */
    public function latestRenewalFor(int $applicationId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT reference_no, status FROM applications WHERE renewal_of_id = ? ORDER BY submitted_at DESC, id DESC LIMIT 1');
        $stmt->execute([$applicationId]);
        return $stmt->fetch() ?: null;
    }

    /** The applicant's current Solo Parent ID: their most recently released application, new or renewal. */
    public function latestReleased(int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT a.*, c.name AS category_name FROM applications a
             JOIN categories c ON c.id = a.category_id
             WHERE a.user_id = ? AND a.status = 'ID Released'
             ORDER BY a.submitted_at DESC, a.id DESC LIMIT 1"
        );
        $stmt->execute([$userId]);
        return $stmt->fetch() ?: null;
    }

    /** Inserts the application row and returns its id. $type is 'new' or 'renewal' ($renewalOfId: the ID being renewed). */
    public function create(string $refNumber, int $userId, string $type, array $fields, string $now, ?int $renewalOfId = null): int
    {
        $this->pdo->prepare(
            "INSERT INTO applications
                (reference_no, user_id, type, renewal_of_id, full_name, barangay, address, mobile, email, birthdate, sex, civil_status, category_id, emergency_contact_name, emergency_contact_relation, emergency_contact_phone, emergency_contact_address, status, consent_at, submitted_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending Review', ?, ?)"
        )->execute([
            $refNumber, $userId, $type, $renewalOfId, $fields['full_name'], $fields['barangay'], $fields['address'],
            $fields['mobile'], $fields['email'], $fields['birthdate'], $fields['sex'],
            $fields['civil_status'], $fields['category_id'],
            $fields['emergency_contact_name'] ?? null, $fields['emergency_contact_relation'] ?? null,
            $fields['emergency_contact_phone'] ?? null, $fields['emergency_contact_address'] ?? null, $now, $now,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    public function addChild(int $applicationId, string $name, string $birthdate, bool $hasDisability = false): void
    {
        if (self::childDisabilityReady($this->pdo)) {
            $this->pdo->prepare('INSERT INTO application_children (application_id, full_name, birthdate, has_disability) VALUES (?, ?, ?, ?)')
                ->execute([$applicationId, $name, $birthdate, $hasDisability ? 1 : 0]);
            return;
        }
        $this->pdo->prepare('INSERT INTO application_children (application_id, full_name, birthdate) VALUES (?, ?, ?)')
            ->execute([$applicationId, $name, $birthdate]);
    }

    /** True when application_children.has_disability exists (database/migrate_child_disability.sql). Checked once per connection. */
    public static function childDisabilityReady(PDO $pdo): bool
    {
        static $memo = [];
        $key = spl_object_id($pdo);
        if (!isset($memo[$key])) {
            try {
                $stmt = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'application_children' AND COLUMN_NAME = 'has_disability'");
                $memo[$key] = (int) $stmt->fetchColumn() === 1;
            } catch (Throwable $e) {
                $memo[$key] = false;
            }
        }
        return $memo[$key];
    }

    /**
     * The status the application had before its most recent "Interview
     * Scheduled" -- where it goes back to when that appointment is cancelled
     * or missed. Defaults to Under Verification if the history has none.
     */
    public function statusBeforeInterview(int $applicationId): string
    {
        $stmt = $this->pdo->prepare(
            "SELECT status FROM application_status_history
             WHERE application_id = ? AND status <> 'Interview Scheduled'
               AND id < COALESCE((SELECT MAX(id) FROM application_status_history WHERE application_id = ? AND status = 'Interview Scheduled'), 2147483647)
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$applicationId, $applicationId]);
        $status = $stmt->fetchColumn();
        return $status !== false ? (string) $status : 'Under Verification';
    }

    /** True when applications.id_valid_from exists (database/migrate_id_valid_from.sql). Checked once per connection. */
    public static function validFromReady(PDO $pdo): bool
    {
        static $memo = [];
        $key = spl_object_id($pdo);
        if (!isset($memo[$key])) {
            try {
                $stmt = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'applications' AND COLUMN_NAME = 'id_valid_from'");
                $memo[$key] = (int) $stmt->fetchColumn() === 1;
            } catch (Throwable $e) {
                $memo[$key] = false;
            }
        }
        return $memo[$key];
    }

    /** The ID was handed over: ID Released with the start and expiration dates printed on the card (Y-m-d). */
    public function markIdReleased(int $applicationId, int $staffId, string $validFrom, string $expiresAt): void
    {
        if (self::validFromReady($this->pdo)) {
            $this->pdo->prepare("UPDATE applications SET status = 'ID Released', reviewed_by = ?, id_valid_from = ?, id_expires_at = ? WHERE id = ?")
                ->execute([$staffId, $validFrom, $expiresAt, $applicationId]);
            return;
        }
        $this->pdo->prepare("UPDATE applications SET status = 'ID Released', reviewed_by = ?, id_expires_at = ? WHERE id = ?")
            ->execute([$staffId, $expiresAt, $applicationId]);
    }

    /** A correction of the dates printed on a released ID. */
    public function updateIdDates(int $applicationId, string $validFrom, string $expiresAt): void
    {
        if (self::validFromReady($this->pdo)) {
            $this->pdo->prepare('UPDATE applications SET id_valid_from = ?, id_expires_at = ? WHERE id = ?')->execute([$validFrom, $expiresAt, $applicationId]);
            return;
        }
        $this->pdo->prepare('UPDATE applications SET id_expires_at = ? WHERE id = ?')->execute([$expiresAt, $applicationId]);
    }

    public function setStatus(int $applicationId, string $status): void
    {
        $this->pdo->prepare('UPDATE applications SET status = ? WHERE id = ?')->execute([$status, $applicationId]);
    }

    /** Moves the application to $to only if it is still $from (so two requests can't both move it). True if it moved. */
    public function moveStatus(int $applicationId, string $from, string $to): bool
    {
        $stmt = $this->pdo->prepare('UPDATE applications SET status = ? WHERE id = ? AND status = ?');
        $stmt->execute([$to, $applicationId, $from]);
        return $stmt->rowCount() === 1;
    }

    /** $changedBy is the display-name snapshot; $changedByUserId links the account that made the change. */
    public function addHistory(int $applicationId, string $status, ?string $remarks, string $changedBy, ?int $changedByUserId): void
    {
        $this->pdo->prepare('INSERT INTO application_status_history (application_id, status, remarks, changed_by, changed_by_user_id) VALUES (?, ?, ?, ?, ?)')
            ->execute([$applicationId, $status, $remarks, $changedBy, $changedByUserId]);
    }

    /** Every MSWD decision on the application, newest first, with the deciding staff member's name. */
    public function decisions(int $applicationId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT d.*, u.full_name AS decided_by_name FROM application_decisions d
             LEFT JOIN users u ON u.id = d.decided_by WHERE d.application_id = ? ORDER BY d.decided_at DESC, d.id DESC'
        );
        $stmt->execute([$applicationId]);
        return $stmt->fetchAll();
    }

    /** Internal MSWD case notes, newest first. */
    public function notes(int $applicationId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM application_notes WHERE application_id = ? ORDER BY created_at DESC, id DESC');
        $stmt->execute([$applicationId]);
        return $stmt->fetchAll();
    }

    /** $decision is APPROVED, REJECTED or NEEDS_CORRECTION. */
    public function recordDecision(int $applicationId, string $decision, ?string $reason, int $decidedBy): void
    {
        $this->pdo->prepare('INSERT INTO application_decisions (application_id, decision, reason, decided_by) VALUES (?, ?, ?, ?)')
            ->execute([$applicationId, $decision, $reason, $decidedBy]);
    }
}
