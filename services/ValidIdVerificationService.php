<?php
require_once __DIR__ . '/AutoVerificationService.php';

/**
 * Automatic valid ID verification for a new application (docs/valid-id-verification-plan.md).
 *
 * The Solo Parent takes a photo of (or uploads) a PhilSys National ID or a Driver's License. The photo is prepared with GD (EXIF
 * rotation, size, greyscale, contrast), read with Tesseract, and checked:
 *
 *   clear photo · readable · the ID type's layout words · ID number format · the account name is on the ID · birthdate ·
 *   not expired (Driver's License) · the ID number is not on another account's application
 *
 * Result status:
 *   verified      every check passed; the details read fill the application form
 *   not_verified  a check failed that a better photo can fix (counts as a failed try; after MAX_TRIES the Solo Parent may type
 *                 the details instead)
 *   stopped       the name on the ID is not the account name, or the ID number is already used by another account (no retry,
 *                 no manual route: the Solo Parent contacts MSWDO)
 *
 * evaluate() and parse() are pure functions of the text, so every rule is tested offline (database/test_valid_id_verification.php).
 * OCR only reads text: it cannot tell a real card from a printed or edited one. MSWDO staff compare it with the physical ID at the
 * interview.
 */
final class ValidIdVerificationService
{
    public const TYPES = ['philsys' => 'PhilSys National ID', 'drivers' => "Driver's License"];
    public const VERIFIED = 'verified';
    public const NOT_VERIFIED = 'not_verified';
    public const STOPPED = 'stopped';
    /** Failed tries before "Type my details instead" is offered. */
    public const MAX_TRIES = 3;
    /** The least text (letters and digits) that counts as a readable card. */
    public const MIN_TEXT_CHARS = 30;
    private const OCR_TIMEOUT_SECONDS = 20;
    private const OCR_BUDGET_SECONDS = 40;

    /** Words that only appear on that type of card (normalised text). At least one must be read. */
    private const LAYOUT_WORDS = [
        // The card (PhilID) and the newer/digital "Philippine National ID" design. "PAMBANSANG" alone is enough: OCR often misreads
        // a letter of "PAGKAKAKILANLAN" on the card's coloured background.
        'philsys' => ['PHILIPPINE IDENTIFICATION', 'PHILIPPINE NATIONAL ID', 'PAMBANSANG PAGKAKAKILANLAN', 'PAMBANSANG', 'PHILSYS', 'PHILID', 'PHIL ID'],
        'drivers' => ['LAND TRANSPORTATION', 'DRIVER S LICENSE', 'DRIVERS LICENSE', 'DRIVER LICENSE', 'DRIVERS LICENCE', 'NON PROFESSIONAL'],
    ];
    private const MONTHS = ['JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12];

    private ?PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo;
    }

    /** The step is on (System Settings → Valid ID check; on by default). */
    public static function enabled(): bool
    {
        return setting('valid_id_check') !== '0';
    }

    /** Tesseract can be run on this server. */
    public static function readerAvailable(): bool
    {
        if (getenv('VALID_ID_SERVER_READER') === 'off') {
            return false; // tests: behave like a host without Tesseract, so the phone reads the ID
        }
        return AutoVerificationService::ocrAvailable() && function_exists('imagecreatefromjpeg');
    }

    /** Longest text accepted from the phone's reader (a whole ID read four ways is well under this). */
    public const PHONE_TEXT_MAX = 20000;

    /**
     * The same checks as verify() on text the Solo Parent's browser read from the photo (Tesseract.js), for servers that cannot
     * run Tesseract. The photo itself is still measured here. The result carries read_on = 'phone' so staff know to compare the
     * photo with the details (the text comes from the Solo Parent's device).
     */
    public function verifyReadText(string $path, string $type, ?string $text, string $accountName, int $userId, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        if (!isset(self::TYPES[$type])) {
            return self::result(self::NOT_VERIFIED, $type, 'Choose the type of your ID.', [], []);
        }
        $measure = AutoVerificationService::measureImage($path);
        $text = $text === null ? null : mb_substr(trim(str_replace("\0", '', $text)), 0, self::PHONE_TEXT_MAX);
        if ($text === '' || $text === null) {
            $result = self::result(self::NOT_VERIFIED, $type, 'Your phone could not read the ID. Try again with a clear photo, or type your details instead.',
                [['key' => 'readable', 'label' => 'Readable', 'ok' => false, 'message' => 'The ID could not be read on this phone.']], []);
        } else {
            $result = self::evaluate($type, $text, $measure, $accountName, fn(string $number) => $this->numberUsedElsewhere($number, $userId), $today);
        }
        $result['read_on'] = 'phone';
        return $result;
    }

    // ---- The whole check, for one photo ----

    /**
     * Reads and checks one ID photo. $accountName is the signed-in account's full name; $userId is used for the "not reused" check.
     * Tries the prepared photo with Tesseract's automatic layout first, then the other layouts, until the result is settled.
     */
    public function verify(string $path, string $type, string $accountName, int $userId, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        if (!isset(self::TYPES[$type])) {
            return self::result(self::NOT_VERIFIED, $type, 'Choose the type of your ID.', [], []);
        }
        $measure = AutoVerificationService::measureImage($path);
        if ($measure === null) {
            return self::result(self::NOT_VERIFIED, $type, 'We could not open this photo. Take a new photo, or upload a JPG or PNG picture.', [], []);
        }
        $used = fn(string $number) => $this->numberUsedElsewhere($number, $userId);
        $grey = self::prepare($path);              // greyscale, enlarged
        $dark = self::prepare($path, true);        // only the dark print: removes coloured security patterns
        if (function_exists('set_time_limit')) {
            @set_time_limit(self::OCR_BUDGET_SECONDS + 30);
        }
        $started = microtime(true);
        $texts = [];
        $result = null;
        // Every reading adds to the text. Only "verified" ends early: a name or number missed by one reading may be found by the next,
        // so "stopped" (name mismatch) is decided only on everything read.
        foreach ([[$grey, '11'], [$grey, '6'], [$dark, '11'], [$grey, '3']] as [$image, $psm]) {
            if ($image === null || microtime(true) - $started > self::OCR_BUDGET_SECONDS) {
                continue;
            }
            $text = self::ocr($image, $psm);
            if ($text !== null) {
                $texts[] = $text;
            }
            $result = self::evaluate($type, $texts ? implode("\n", $texts) : null, $measure, $accountName, $used, $today);
            if ($result['status'] === self::VERIFIED) {
                break;
            }
        }
        foreach ([$grey, $dark] as $file) {
            if ($file !== null) {
                @unlink($file);
            }
        }
        return $result ?? self::evaluate($type, null, $measure, $accountName, $used, $today);
    }

    // ---- The rules (pure) ----

    /**
     * @param ?string  $text    everything Tesseract read (null: it could not run)
     * @param ?array   $measure AutoVerificationService::measureImage()
     * @param callable $numberUsedElsewhere fn(string $idNumber): bool
     * @return array{status: string, type: string, reason: ?string, checks: list<array>, fields: array}
     */
    public static function evaluate(string $type, ?string $text, ?array $measure, string $accountName, callable $numberUsedElsewhere, string $today): array
    {
        $checks = [];
        $check = function (string $key, string $label, bool $ok, string $message) use (&$checks): bool {
            $checks[] = ['key' => $key, 'label' => $label, 'ok' => $ok, 'message' => $message];
            return $ok;
        };
        $label = self::TYPES[$type] ?? 'ID';
        $stop = fn(string $status, string $reason, array $fields = []) => self::result($status, $type, $reason, $checks, $fields);

        $issues = $measure ? AutoVerificationService::imageIssues($measure) : ['We could not open this photo.'];
        if (!$check('photo', 'Clear photo', !$issues, $issues ? $issues[0] : 'Sharp, bright and large enough.')) {
            return $stop(self::NOT_VERIFIED, self::photoAdvice($issues[0]));
        }
        $readable = $text !== null && strlen(preg_replace('/[^A-Za-z0-9]/', '', $text)) >= self::MIN_TEXT_CHARS;
        if (!$check('readable', 'Readable', $readable, $readable ? 'The text on the ID could be read.' : 'Almost no text could be read.')) {
            return $stop(self::NOT_VERIFIED, $text === null
                ? 'We could not read your ID right now. Please try again in a moment.'
                : 'We could not read the text on your ID. Take the photo closer, in good light, without glare, with the whole front of the ID showing.');
        }
        $fields = self::parse($type, $text, $today);
        if (!$check('layout', $label . ' layout', $fields['layout'], $fields['layout'] ? 'The words printed on a ' . $label . ' were found.' : 'The words printed on a ' . $label . ' were not found.')) {
            return $stop(self::NOT_VERIFIED, 'This does not look like a ' . $label . '. Check the ID type you chose, and take a photo of the front of the ID.', $fields);
        }
        $numberOk = $fields['id_number'] !== null;
        if (!$check('number', 'ID number', $numberOk, $numberOk ? 'Read: ' . $fields['id_number'] . '.' : 'The ID number could not be read in the expected format.')) {
            return $stop(self::NOT_VERIFIED, 'We could not read the ID number. Take the photo again, holding the ID flat and close, without glare on the number.', $fields);
        }
        $nameOk = AutoVerificationService::nameScore($text, $accountName) >= 1.0;
        if (!$check('name', 'Name', $nameOk, $nameOk ? 'Your account name is on the ID.' : 'Your account name (' . $accountName . ') was not found on the ID.')) {
            return $stop(self::STOPPED, 'The name on your ID does not match your account name. Please contact MSWDO.', $fields);
        }
        $birthOk = $fields['birthdate'] !== null;
        if (!$check('birthdate', 'Birthdate', $birthOk, $birthOk ? 'Read: ' . date('F j, Y', strtotime($fields['birthdate'])) . '.' : 'The birthdate could not be read.')) {
            return $stop(self::NOT_VERIFIED, 'We could not read your birthdate on the ID. Take the photo again, in good light and without glare.', $fields);
        }
        if ($type === 'drivers') {
            $notExpired = $fields['expires'] === null || $fields['expires'] >= $today;
            if (!$check('expiry', 'Not expired', $notExpired, $fields['expires'] === null ? 'No expiry date was read.' : ($notExpired ? 'Valid until ' . date('F j, Y', strtotime($fields['expires'])) . '.' : 'Expired on ' . date('F j, Y', strtotime($fields['expires'])) . '.'))) {
                return $stop(self::NOT_VERIFIED, 'Your driver\'s license expired on ' . date('F j, Y', strtotime($fields['expires'])) . '. Please use an ID that has not expired.', $fields);
            }
        }
        $reused = $numberUsedElsewhere($fields['id_number']);
        if (!$check('unique', 'Not used by another account', !$reused, $reused ? 'This ID number is already on another account\'s application.' : 'No other account uses this ID number.')) {
            return $stop(self::STOPPED, 'This ID is already used by another account. Please contact MSWDO.', $fields);
        }
        return self::result(self::VERIFIED, $type, null, $checks, $fields);
    }

    /** Short advice for the first photo problem. */
    private static function photoAdvice(string $issue): string
    {
        return match (true) {
            str_contains($issue, 'dark') => 'The photo is too dark. Take it again in good light.',
            str_contains($issue, 'washed out') => 'The photo is too bright or washed out. Take it again without the flash or glare on the ID.',
            str_contains($issue, 'blurry') => 'The photo is blurry. Hold the phone steady, let it focus, and take the photo again.',
            str_contains($issue, 'resolution') => 'The photo is too small. Take it closer, so the ID fills most of the photo.',
            default => 'We could not use this photo. Please take it again.',
        };
    }

    /**
     * The fields read from the text: layout (bool), id_number, birthdate, expires (Y-m-d), sex (Male/Female), address, barangay,
     * virac (the address mentions Virac). Values are null when not read.
     */
    public static function parse(string $type, string $text, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $upper = mb_strtoupper(str_replace(["\r\n", "\r"], "\n", $text));
        $norm = ' ' . AutoVerificationService::normalizeText($upper) . ' ';
        $lines = array_values(array_filter(array_map('trim', explode("\n", $upper)), fn($l) => $l !== ''));

        $layout = false;
        foreach (self::LAYOUT_WORDS[$type] ?? [] as $words) {
            if (str_contains($norm, ' ' . $words . ' ')) {
                $layout = true;
                break;
            }
        }

        $number = null;
        if ($type === 'philsys') {
            // PhilSys Card Number (PCN): 16 digits in groups of four. OCR may read a 0 as O.
            $digits = preg_replace_callback('/[0-9OQD]{4}(?:(?:\s|-|–|\.){0,3}[0-9OQD]{4}){3}/u', fn($m) => strtr($m[0], ['O' => '0', 'Q' => '0', 'D' => '0']), $upper);
            if (preg_match('/(?<![0-9])(\d{4})(?:\s|-|–|\.){0,3}(\d{4})(?:\s|-|–|\.){0,3}(\d{4})(?:\s|-|–|\.){0,3}(\d{4})(?![0-9])/u', $digits, $m)) {
                $number = $m[1] . '-' . $m[2] . '-' . $m[3] . '-' . $m[4];
            }
        } elseif (preg_match('/(?<![A-Z0-9])([A-Z])\s?([0-9OQDIL]{2,3})\s?(?:-|–)\s?(\d{2})\s?(?:-|–)\s?(\d{6})(?![0-9])/u', $upper, $m)) {
            // LTO license number, e.g. N01-23-456789. OCR reads the 0 after the letter as O and sometimes doubles it ("N0O1"):
            // the two digits are the last two after mapping O/Q/D to 0 and I/L to 1.
            $office = substr(strtr($m[2], ['O' => '0', 'Q' => '0', 'D' => '0', 'I' => '1', 'L' => '1']), -2);
            $number = $m[1] . $office . '-' . $m[3] . '-' . $m[4];
        }

        $dates = self::dates($upper);
        $birth = self::labelledDate($lines, ['BIRTH', 'KAPANGANAKAN'], $today) ;
        if ($birth === null) {
            foreach ($dates as $d) { // the earliest date that gives a plausible age
                $age = (int) date_diff(date_create($d), date_create($today))->y;
                if ($d < $today && $age >= 15 && $age <= 100) {
                    $birth = $d;
                    break;
                }
            }
        }
        $expires = null;
        if ($type === 'drivers') {
            $expires = self::labelledDate($lines, ['EXPIRATION', 'EXPIRY', 'VALID UNTIL'], null);
            if ($expires === null && $birth !== null) {
                $later = array_filter($dates, fn($d) => $d > date('Y-m-d', strtotime($birth . ' +16 years')));
                $expires = $later ? max($later) : null;
            }
        }

        $sex = null;
        if (preg_match('/\bSEX\b[^A-Z\n]{0,6}\n?\s*([MF])\b/', $upper, $m) || preg_match('/\bPHL\s+([MF])\b/', $upper, $m)) {
            $sex = $m[1] === 'M' ? 'Male' : 'Female';
        }

        // The address: the rest of the label's line and the lines after it (a card prints it on up to three lines, e.g.
        // "PUROK 1, BRGY. CONCEPCION," / "VIRAC, CATANDUANES"), up to the next printed label. Blank lines are skipped.
        $address = null;
        // Stops: the next label, or the card's own heading (several readings of the card are joined one after another).
        $nextLabel = '/LICENSE|EXPIRATION|AGENCY|DIGITAL ID|SIGNATURE|LAGDA|BLOOD|WEIGHT|HEIGHT|NATIONALITY|DATE OF|PETSA|SEX\b|KASARIAN|CONDITIONS|RESTRICTION|EYES|COLOR'
            . '|REPUBLI|PAMBANSANG|IDENTIFICATION|NATIONAL ID|TRANSPORTATION|DEPARTMENT|APELYIDO|LAST NAME|PANGALAN|GIVEN NAME/';
        foreach ($lines as $i => $line) {
            if (!preg_match('/ADDRESS|TIRAHAN/', $line)) {
                continue;
            }
            $parts = [];
            $after = trim(preg_replace('/^.*(ADDRESS|TIRAHAN)[^A-Z0-9]*/', '', $line)); // after the last label word ("TIRAHAN/ADDRESS")
            if (strlen($after) >= 3) {
                $parts[] = $after;
            }
            for ($j = $i + 1; $j < count($lines) && count($parts) < 3; $j++) {
                $next = trim($lines[$j]);
                if ($next === '') {
                    continue;
                }
                // An address line has words: stray marks, the "PHL" logo or the digital ID number ("AVG671") are not one.
                if (preg_match($nextLabel, $next) || strlen(preg_replace('/[^A-Z]/', '', $next)) < 5 || !preg_match('/[A-Z0-9][ ,]+[A-Z0-9]/', $next)) {
                    break;
                }
                $parts[] = $next;
            }
            $candidate = implode(', ', $parts);
            $candidate = preg_replace('/[^A-Z0-9Ñ .,\-#\/]/u', ' ', $candidate);
            $candidate = trim(preg_replace(['/\s+/', '/\s*,[\s,]*/'], [' ', ', '], $candidate), ' ,.');
            if (strlen($candidate) >= 8) {
                $address = $candidate;
                break;
            }
        }
        $barangay = null;
        if ($address !== null && preg_match('/\b(?:BRGY|BARANGAY|BGY)\.?\s+([A-Z0-9][A-Z0-9 .\-]{0,40}?)(?:,|$)/', $address, $m)) {
            $barangay = ucwords(strtolower(trim($m[1], ' .-')));
        }
        $virac = $address !== null ? str_contains(AutoVerificationService::normalizeText($address), 'VIRAC') : str_contains($norm, ' VIRAC ');

        return [
            'layout' => $layout,
            'id_number' => $number,
            'birthdate' => $birth,
            'expires' => $expires,
            'sex' => $sex,
            'address' => $address !== null ? ucwords(strtolower($address)) : null,
            'barangay' => $barangay,
            'virac' => $virac,
        ];
    }

    /** Every date in the text as Y-m-d, oldest first: "JANUARY 01, 1990", "JAN. 1, 1990", "1990/01/01", "1990-01-01". */
    public static function dates(string $upper): array
    {
        $found = [];
        if (preg_match_all('/\b(JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)[A-Z]*\.?\s+(\d{1,2}),?\s+((?:19|20)\d{2})\b/', $upper, $all, PREG_SET_ORDER)) {
            foreach ($all as $m) {
                $found[] = [(int) $m[3], self::MONTHS[$m[1]], (int) $m[2]];
            }
        }
        if (preg_match_all('/\b((?:19|20)\d{2})\s?[\/\-.]\s?(\d{1,2})\s?[\/\-.]\s?(\d{1,2})\b/', $upper, $all, PREG_SET_ORDER)) {
            foreach ($all as $m) {
                $found[] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            }
        }
        $dates = [];
        foreach ($found as [$y, $mo, $d]) {
            if (checkdate($mo, $d, $y)) {
                $dates[] = sprintf('%04d-%02d-%02d', $y, $mo, $d);
            }
        }
        $dates = array_values(array_unique($dates));
        sort($dates);
        return $dates;
    }

    /** The date on the line with one of $labels, or on the next line. Birth dates ($today given) must be in the past. */
    private static function labelledDate(array $lines, array $labels, ?string $today): ?string
    {
        foreach ($lines as $i => $line) {
            foreach ($labels as $label) {
                if (!str_contains($line, $label)) {
                    continue;
                }
                foreach ([$line, $lines[$i + 1] ?? '', $lines[$i + 2] ?? ''] as $candidate) {
                    $dates = self::dates($candidate);
                    if ($today !== null) {
                        $dates = array_values(array_filter($dates, fn($d) => $d < $today));
                    }
                    if ($dates) {
                        return $dates[0];
                    }
                }
            }
        }
        return null;
    }

    private static function result(string $status, string $type, ?string $reason, array $checks, array $fields): array
    {
        return ['status' => $status, 'type' => $type, 'reason' => $reason, 'checks' => $checks, 'fields' => $fields, 'checked_at' => date('Y-m-d H:i:s')];
    }

    // ---- Reading ----

    /**
     * A copy of the photo prepared for reading: turned upright (EXIF), doubled when it is small (under 1400px wide), at most 2400px wide, greyscale. With $darkOnly,
     * only the dark print is kept (black on white): a pixel is print when even its brightest colour channel is dark, so the card's
     * coloured security pattern (light in at least one channel) disappears. (More contrast was tried and washed the print out on the
     * National ID.) A temporary PNG the caller deletes, or null when the photo cannot be prepared.
     */
    public static function prepare(string $path, bool $darkOnly = false): ?string
    {
        $info = @getimagesize($path);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) || $info[0] * $info[1] > 40_000_000) {
            return null;
        }
        $image = $info[2] === IMAGETYPE_PNG ? @imagecreatefrompng($path) : @imagecreatefromjpeg($path);
        if (!$image) {
            return null;
        }
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $orientation = (int) (@exif_read_data($path)['Orientation'] ?? 1);
            $angle = [3 => 180, 6 => -90, 8 => 90][$orientation] ?? 0;
            if ($angle !== 0) {
                $rotated = imagerotate($image, $angle, 0);
                if ($rotated) {
                    $image = $rotated;
                }
            }
        }
        $width = imagesx($image);
        // Small photos are doubled (an exact 2x keeps letters crisp); a photo wide enough is not resized up, only down to 2400px.
        $target = $width < 1400 ? $width * 2 : min(2400, $width);
        if ($target !== $width) {
            $scaled = imagescale($image, $target, -1, IMG_BICUBIC);
            if ($scaled) {
                $image = $scaled;
            }
        }
        if ($darkOnly) {
            $w = imagesx($image);
            $h = imagesy($image);
            $black = imagecolorallocate($image, 0, 0, 0);
            $white = imagecolorallocate($image, 255, 255, 255);
            for ($y = 0; $y < $h; $y++) {
                for ($x = 0; $x < $w; $x++) {
                    $p = imagecolorat($image, $x, $y);
                    imagesetpixel($image, $x, $y, max(($p >> 16) & 255, ($p >> 8) & 255, $p & 255) < 150 ? $black : $white);
                }
            }
        } else {
            imagefilter($image, IMG_FILTER_GRAYSCALE);
        }
        $out = tempnam(sys_get_temp_dir(), 'vid');
        if ($out === false) {
            return null;
        }
        $png = $out . '.png';
        @unlink($out);
        return imagepng($image, $png) ? $png : null;
    }

    /** What Tesseract reads from one image with one page layout mode, or null when it cannot run or times out. */
    public static function ocr(string $image, string $psm): ?string
    {
        $binary = AutoVerificationService::ocrBinary();
        if ($binary === null || !function_exists('proc_open') || !is_file($image)) {
            return null;
        }
        $base = tempnam(sys_get_temp_dir(), 'vidocr');
        if ($base === false) {
            return null;
        }
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $process = @proc_open([$binary, $image, $base, '-l', 'eng', '--psm', $psm], [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
        if (!is_resource($process)) {
            @unlink($base);
            return null;
        }
        $deadline = time() + self::OCR_TIMEOUT_SECONDS;
        $exit = null;
        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                $exit = $status['exitcode'];
                break;
            }
            if (time() >= $deadline) {
                proc_terminate($process);
                break;
            }
            usleep(100000);
        }
        proc_close($process);
        $text = is_file($base . '.txt') ? (string) @file_get_contents($base . '.txt', false, null, 0, 200000) : null;
        @unlink($base . '.txt');
        @unlink($base);
        return $exit === 0 ? $text : null;
    }

    // ---- Saving ----

    public const CREATE_SQL = "CREATE TABLE IF NOT EXISTS application_intake (
  application_id   INT NOT NULL PRIMARY KEY,
  user_id          INT NOT NULL,
  eligibility_json TEXT NULL,                       -- the three answers and when they were given
  flags_json       TEXT NULL,                       -- not_resident, unclear, address_outside_virac
  id_type          VARCHAR(20) NULL,                -- philsys | drivers
  id_number        VARCHAR(40) NULL,
  id_status        VARCHAR(20) NULL,                -- verified | not_verified (typed manually) | NULL (step off)
  id_tries         TINYINT NOT NULL DEFAULT 0,
  id_fields_json   TEXT NULL,                       -- what was read
  id_checks_json   TEXT NULL,                       -- each check and its result
  id_document_id   INT NULL,                        -- the ID photo (application_documents, doc_key validId)
  created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_intake_id_number (id_number),
  CONSTRAINT fk_intake_app FOREIGN KEY (application_id) REFERENCES applications(id) ON DELETE CASCADE
) ENGINE=InnoDB";

    private static bool $tableReady = false;

    public static function ensureTable(PDO $pdo): void
    {
        if (!self::$tableReady) {
            $pdo->exec(self::CREATE_SQL);
            self::$tableReady = true;
        }
    }

    /** True when the ID number is on an application of another account. */
    public function numberUsedElsewhere(string $number, int $userId): bool
    {
        if ($this->pdo === null) {
            return false;
        }
        self::ensureTable($this->pdo);
        $stmt = $this->pdo->prepare('SELECT 1 FROM application_intake WHERE id_number = ? AND user_id <> ? LIMIT 1');
        $stmt->execute([$number, $userId]);
        return (bool) $stmt->fetchColumn();
    }

    /** The saved eligibility answers and valid ID result of one application, decoded, or null. */
    /**
     * For a renewal: the valid ID record of the original new application it goes back to (a renewal can renew a renewal), with that
     * application's id, reference_no and submitted_at; null when there is none (older records, walk-in encodings, step switched off).
     */
    public function originalForRenewal(int $applicationId): ?array
    {
        if ($this->pdo === null) {
            return null;
        }
        $find = $this->pdo->prepare('SELECT id, type, renewal_of_id, reference_no, submitted_at FROM applications WHERE id = ?');
        $app = null;
        $id = $applicationId;
        for ($step = 0; $step < 10 && $id; $step++) {   // a limit, in case of a broken chain
            $find->execute([$id]);
            $app = $find->fetch() ?: null;
            if (!$app || $app['type'] !== 'renewal') {
                break;
            }
            $id = (int) ($app['renewal_of_id'] ?? 0);
            $app = null;
        }
        if (!$app || (int) $app['id'] === $applicationId) {
            return null;
        }
        $intake = $this->forApplication((int) $app['id']);
        if (!$intake || $intake['id_status'] === null) {
            return null;
        }
        return $intake + ['origin_id' => (int) $app['id'], 'origin_reference' => (string) $app['reference_no'], 'origin_submitted_at' => $app['submitted_at']];
    }

    public function forApplication(int $applicationId): ?array
    {
        if ($this->pdo === null) {
            return null;
        }
        self::ensureTable($this->pdo);
        $stmt = $this->pdo->prepare('SELECT * FROM application_intake WHERE application_id = ?');
        $stmt->execute([$applicationId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        foreach (['eligibility_json' => 'eligibility', 'flags_json' => 'flags', 'id_fields_json' => 'fields', 'id_checks_json' => 'checks'] as $col => $key) {
            $row[$key] = json_decode((string) $row[$col], true) ?: [];
        }
        return $row;
    }
}
