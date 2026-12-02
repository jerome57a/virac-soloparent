<?php
require_once __DIR__ . '/SMSService.php';
require_once __DIR__ . '/../models/SmsLog.php';

/**
 * Texts that did not reach the Solo Parent (the administrator's "Texts not delivered" page).
 *
 * The system sends its automatic texts at the moment something happens. When the internet is down at that moment the text fails
 * and is logged FAILED; nothing re-sends it by itself. This service lists those texts for the administrator and sorts each into:
 *   ready      can be sent again now (still useful, attempts left)
 *   stale      no longer useful: the day it was about has passed (an interview reminder after the interview, the ID release text after
 *              the release day, a status text after 7 days). It is not sent by "Retry all"; the administrator may still send it.
 *   limit      the retry limit was reached (SMS_MAX_ATTEMPTS real attempts); contact the Solo Parent another way
 *   staff      a document-correction text: staff must confirm it afresh on the application page (it can contradict the record)
 * "Retry all" is for the administrator only. It sends the ready ones, one attempt each, and stops early when the internet is still
 * down or the SMS token is rejected, so a click never wastes attempts. An attempt that never reached the SMS service (no internet)
 * is not counted against the retry limit.
 */
class SmsDeliveryService
{
    /** Failed texts older than this are no longer listed. */
    public const LIST_DAYS = 30;
    /** A text that is not tied to a day (status changes, submitted...) stays useful for this many days. */
    public const USEFUL_DAYS = 7;
    /** "Retry all" tries at most this many texts per click. */
    public const RETRY_ALL_LIMIT = 100;

    private const APPOINTMENT_TEXTS = ['appointment_reminder', 'interview_scheduled', 'interview_date_assigned', 'interview_date_booked', 'appointment_cancelled', 'appointment_missed', 'interview_custom'];
    private const RELEASE_TEXTS = ['id_release_scheduled', 'id_release_custom'];
    /** Plain names for texts that have no entry in SMSService::TEMPLATES. */
    private const LABELS = ['id_release_scheduled' => 'ID release date', 'id_release_custom' => 'ID release date (custom message)', 'interview_custom' => 'Interview date (custom message)',
        'interview_booking_open' => 'Interview booking open', 'interview_booking_custom' => 'Interview booking (custom message)', 'interview_booking_reminder' => 'Interview booking reminder'];

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Failed real texts of the last LIST_DAYS days that were not replaced by a newer text of the same kind, newest first, each with
     * 'state' (ready|stale|limit|staff), 'label', 'why' (the reason in plain words) and 'when_text' (what day the text was about).
     * Codes the Solo Parent requests for themselves are not listed (they just ask for a new one).
     */
    public function undelivered(int $limit = 300): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT s.id, s.application_id, s.mobile, s.template_key, s.attempts, s.error, s.sent_at,
                    a.reference_no, a.full_name, a.status AS app_status, a.id_expires_at
             FROM sms_logs s LEFT JOIN applications a ON a.id = s.application_id
             WHERE s.status = 'FAILED' AND s.test_mode = 0
               AND (s.template_key IS NULL OR s.template_key NOT IN ('password_reset', 'mobile_verification', 'test_message'))
               AND s.sent_at >= DATE_SUB(NOW(), INTERVAL " . self::LIST_DAYS . " DAY)
               AND NOT EXISTS (SELECT 1 FROM sms_logs n WHERE n.application_id <=> s.application_id AND n.template_key <=> s.template_key AND n.id > s.id)
             ORDER BY s.id DESC LIMIT " . max(1, min(500, $limit))
        );
        $stmt->execute();
        $rows = $stmt->fetchAll();
        $appointment = $this->pdo->prepare('SELECT scheduled_at FROM appointments WHERE application_id = ? ORDER BY id DESC LIMIT 1');
        $release = $this->pdo->prepare('SELECT scheduled_at, released_at FROM id_release_schedules WHERE application_id = ? ORDER BY id DESC LIMIT 1');
        $today = date('Y-m-d');
        foreach ($rows as &$r) {
            $key = (string) ($r['template_key'] ?? '');
            $r['label'] = SMSService::TEMPLATES[$key][0] ?? (self::LABELS[$key] ?? ($key !== '' ? ucfirst(str_replace('_', ' ', $key)) : 'Text message'));
            $r['why'] = SMSService::failureHelp($r['error'])['cause'];
            $r['when_text'] = '';
            $stale = false;
            $appId = (int) $r['application_id'];
            if (in_array($key, self::APPOINTMENT_TEXTS, true) && $appId > 0) {
                $appointment->execute([$appId]);
                $at = $appointment->fetchColumn();
                if ($at) {
                    $r['when_text'] = 'Appointment ' . date('M j, Y', strtotime((string) $at));
                    $stale = substr((string) $at, 0, 10) < $today;
                }
            } elseif (in_array($key, self::RELEASE_TEXTS, true) && $appId > 0) {
                $release->execute([$appId]);
                $rel = $release->fetch();
                if ($rel) {
                    $r['when_text'] = 'ID release ' . date('M j, Y', strtotime((string) $rel['scheduled_at']));
                    $stale = !empty($rel['released_at']) || $r['app_status'] === 'ID Released' || substr((string) $rel['scheduled_at'], 0, 10) < $today;
                }
            } elseif ($key === 'renewal_reminder' && !empty($r['id_expires_at'])) {
                $r['when_text'] = 'ID expires ' . date('M j, Y', strtotime((string) $r['id_expires_at']));
                $stale = (string) $r['id_expires_at'] < $today;
            }
            if ($r['when_text'] === '') {
                $stale = strtotime((string) $r['sent_at']) < strtotime('-' . self::USEFUL_DAYS . ' days');
            }
            $offline = SMSService::failureHelp($r['error'])['kind'] === 'no-internet';
            if (in_array($key, SmsLog::NOT_RETRYABLE, true)) {
                $r['state'] = 'staff';
            } elseif ($stale) {
                $r['state'] = 'stale';
            } elseif ((int) $r['attempts'] >= SMS_MAX_ATTEMPTS && !$offline) {
                $r['state'] = 'limit';
            } else {
                $r['state'] = 'ready';
            }
        }
        return $rows;
    }

    /** How many are waiting for the administrator (ready, or past the retry limit): the dashboard number. Never throws. */
    public function waitingCount(): int
    {
        try {
            return count(array_filter($this->undelivered(500), fn($r) => in_array($r['state'], ['ready', 'limit'], true)));
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * Sends every ready text once. Stops early after two failures in a row that mean the internet is still down, or at once when the
     * SMS token or credit is refused, and says so. Returns ['sent', 'failed', 'not_tried', 'stopped' => string|null, 'ready' => int].
     */
    public function retryAll(): array
    {
        $ready = array_values(array_filter($this->undelivered(500), fn($r) => $r['state'] === 'ready'));
        $ready = array_reverse($ready); // oldest first: the longest-waiting Solo Parent is texted first
        $ready = array_slice($ready, 0, self::RETRY_ALL_LIMIT);
        $sms = new SMSService($this->pdo);
        $out = ['sent' => 0, 'failed' => 0, 'not_tried' => 0, 'stopped' => null, 'ready' => count($ready)];
        $offlineRun = 0;
        foreach ($ready as $i => $r) {
            [$error, $result] = $sms->retry((int) $r['id'], true);
            if ($error !== null) {
                $out['failed']++;
                continue;
            }
            if ($result['status'] === 'SENT') {
                $out['sent']++;
                $offlineRun = 0;
                continue;
            }
            $out['failed']++;
            $kind = SMSService::failureHelp($result['error'])['kind'];
            $offlineRun = in_array($kind, ['no-internet', 'timeout'], true) ? $offlineRun + 1 : 0;
            if ($offlineRun >= 2) {
                $out['stopped'] = 'The SMS service still cannot be reached. Check the internet connection, then press Retry all again.';
            } elseif ($kind === 'token-or-credit') {
                $out['stopped'] = 'The SMS service refused the token or has no credit left. Fix that first, then press Retry all again.';
            }
            if ($out['stopped'] !== null) {
                $out['not_tried'] = count($ready) - $i - 1;
                break;
            }
        }
        return $out;
    }
}
