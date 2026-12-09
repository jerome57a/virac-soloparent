<?php
/**
 * Valid ID verification (services/ValidIdVerificationService.php) and the eligibility rules of the new application
 * (services/ApplicationIntakeService.php). No database, no network.
 *   - the rules on read text: every check, verified / not verified / stopped, the fields read for both ID types;
 *   - the eligibility rules (stop, continue, flags);
 *   - when Tesseract is installed: the whole reading on generated ID-like cards (synthetic, no real person or ID).
 *
 *   php database/test_valid_id_verification.php
 */
if (PHP_SAPI !== 'cli') {
    exit('Run this from the command line.');
}
chdir(__DIR__ . '/..');
define('APP_ROOT', dirname(__DIR__));
require_once 'services/ValidIdVerificationService.php';
require_once 'services/EligibilityService.php';
if (!function_exists('setting')) {
    function setting(string $key): string { return '1'; }
}
require_once 'services/ApplicationIntakeService.php';

$pass = 0;
$fail = 0;
$check = function (bool $ok, string $what) use (&$pass, &$fail): void {
    if ($ok) { $pass++; return; }
    $fail++;
    echo "FAIL: $what\n";
};
$today = '2026-12-09';
$never = fn(string $n) => false;
$sharp = ['width' => 1600, 'height' => 1000, 'brightness' => 150.0, 'sharpness' => 900.0];

$philsys = "REPUBLIKA NG PILIPINAS\nRepublic of the Philippines\nPAMBANSANG PAGKAKAKILANLAN\nPhilippine Identification Card\n1234-5678-9012-3456\nApelyido/Last Name\nAGUILAR\nMga Pangalan/Given Names\nJEROME\nGitnang Apelyido/Middle Name\nSANTOS\nPetsa ng Kapanganakan/Date of Birth\nMAY 10, 1990\nTirahan/Address\nPUROK 1, BRGY. CONCEPCION, VIRAC, CATANDUANES\n";
$drivers = "REPUBLIC OF THE PHILIPPINES\nDEPARTMENT OF TRANSPORTATION\nLAND TRANSPORTATION OFFICE\nNON-PROFESSIONAL DRIVER'S LICENSE\nLast Name, First Name, Middle Name\nDELA CRUZ, JUAN PEDRO\nNationality Sex Date of Birth Weight (kg) Height(m)\nPHL M 1988/03/15 70 1.70\nAddress\nPUROK 2, BRGY. SAN ISIDRO, VIRAC, CATANDUANES\nLicense No. Expiration Date Agency Code\nN01-23-456789 2030/03/15 N01\n";

// ---- PhilSys: verified, fields read ----
$r = ValidIdVerificationService::evaluate('philsys', $philsys, $sharp, 'Jerome Aguilar', $never, $today);
$check($r['status'] === 'verified', 'a clear PhilSys text is verified: ' . json_encode($r['reason']));
$check($r['fields']['id_number'] === '1234-5678-9012-3456', 'PhilSys PCN read: ' . json_encode($r['fields']['id_number']));
$check($r['fields']['birthdate'] === '1990-05-10', 'PhilSys birthdate read: ' . json_encode($r['fields']['birthdate']));
$check($r['fields']['virac'] === true && $r['fields']['barangay'] === 'Concepcion', 'PhilSys address in Virac, barangay read: ' . json_encode([$r['fields']['virac'], $r['fields']['barangay']]));
$check($r['fields']['sex'] === null, 'PhilSys front has no sex');
// OCR reading a 0 as O in the number
$r = ValidIdVerificationService::evaluate('philsys', str_replace('1234-5678', '1234-5O78', $philsys), $sharp, 'Jerome Aguilar', $never, $today);
$check($r['fields']['id_number'] === '1234-5078-9012-3456', 'an O read for 0 in the PCN is corrected: ' . json_encode($r['fields']['id_number']));

// ---- Driver's License: verified, fields read ----
$r = ValidIdVerificationService::evaluate('drivers', $drivers, $sharp, 'Juan Dela Cruz', $never, $today);
$check($r['status'] === 'verified', 'a clear license text is verified: ' . json_encode($r['reason']));
$check($r['fields']['id_number'] === 'N01-23-456789', 'license number read: ' . json_encode($r['fields']['id_number']));
$check($r['fields']['birthdate'] === '1988-03-15' && $r['fields']['expires'] === '2030-03-15', 'license birthdate and expiry read: ' . json_encode([$r['fields']['birthdate'], $r['fields']['expires']]));
$check($r['fields']['sex'] === 'Male', 'license sex read');
// the account may lack the middle name; a one-letter OCR slip in a long word is allowed
$check(ValidIdVerificationService::evaluate('drivers', $drivers, $sharp, 'Juan Dela Cruz', $never, $today)['status'] === 'verified', 'account without middle name still matches');
$check(ValidIdVerificationService::evaluate('philsys', str_replace('AGUILAR', 'AGU1LAR', $philsys), $sharp, 'Jerome Aguilar', $never, $today)['status'] === 'verified', 'a one-letter OCR slip in the surname is tolerated');

// ---- Not verified: a better photo can fix it ----
$blurry = ['sharpness' => 20.0] + $sharp;
$r = ValidIdVerificationService::evaluate('philsys', $philsys, $blurry, 'Jerome Aguilar', $never, $today);
$check($r['status'] === 'not_verified' && str_contains($r['reason'], 'blurry'), 'a blurry photo is not verified: ' . $r['reason']);
$r = ValidIdVerificationService::evaluate('philsys', 'AB 12', $sharp, 'Jerome Aguilar', $never, $today);
$check($r['status'] === 'not_verified' && str_contains($r['reason'], 'could not read the text'), 'almost no text is not verified');
$r = ValidIdVerificationService::evaluate('philsys', $drivers, $sharp, 'Juan Dela Cruz', $never, $today);
$check($r['status'] === 'not_verified' && str_contains($r['reason'], 'does not look like a PhilSys'), 'a license read as PhilSys fails the layout check');
$r = ValidIdVerificationService::evaluate('philsys', str_replace('1234-5678-9012-3456', '1234-56', $philsys), $sharp, 'Jerome Aguilar', $never, $today);
$check($r['status'] === 'not_verified' && str_contains($r['reason'], 'ID number'), 'no readable number is not verified');
$r = ValidIdVerificationService::evaluate('philsys', str_replace('MAY 10, 1990', 'MAY 1O, 199', $philsys), $sharp, 'Jerome Aguilar', $never, $today);
$check($r['status'] === 'not_verified' && str_contains($r['reason'], 'birthdate'), 'no readable birthdate is not verified');
$r = ValidIdVerificationService::evaluate('drivers', str_replace('2030/03/15', '2025/03/15', $drivers), $sharp, 'Juan Dela Cruz', $never, $today);
$check($r['status'] === 'not_verified' && str_contains($r['reason'], 'expired'), 'an expired license is not verified: ' . $r['reason']);
$r = ValidIdVerificationService::evaluate('philsys', null, $sharp, 'Jerome Aguilar', $never, $today);
$check($r['status'] === 'not_verified', 'no reader result is not verified');

// ---- Stopped: name mismatch, number already used ----
$r = ValidIdVerificationService::evaluate('philsys', $philsys, $sharp, 'Maria Santos Reyes', $never, $today);
$check($r['status'] === 'stopped' && str_contains($r['reason'], 'does not match your account name'), 'another name on the ID stops');
$r = ValidIdVerificationService::evaluate('philsys', $philsys, $sharp, 'Jerome Aguilar', fn($n) => $n === '1234-5678-9012-3456', $today);
$check($r['status'] === 'stopped' && str_contains($r['reason'], 'already used by another account'), 'a number used by another account stops');

// ---- Address outside Virac ----
$r = ValidIdVerificationService::evaluate('philsys', str_replace('VIRAC', 'SAN ANDRES', $philsys), $sharp, 'Jerome Aguilar', $never, $today);
$check($r['status'] === 'verified' && $r['fields']['virac'] === false, 'an address outside Virac is still verified (staff are told)');

// ---- Eligibility rules ----
$j = fn(array $a) => ApplicationIntakeService::judge($a + ['resident' => 'Yes', 'circ' => 'Death of the spouse', 'child' => 'Yes']);
$check($j([])['stop'] === null && $j([])['flags'] === [] && $j([])['categoryName'] === 'Death of the spouse', 'all Yes: continue, category from the situation');
$check($j(['resident' => 'No'])['stop'] === null && $j(['resident' => 'No'])['flags'] === ['not_resident'], 'not a Virac resident: continue, flagged');
$check($j(['circ' => EligibilityService::NONE_OPTION])['stop'] !== null, '"None of these apply" stops');
$check($j(['child' => 'No'])['stop'] !== null, 'no qualifying child stops');
$unsure = $j(['circ' => EligibilityService::UNSURE_OPTION]);
$check($unsure['stop'] === null && $unsure['flags'] === ['unclear'] && $unsure['categoryName'] === null, '"not sure" situation: continue, flagged, category chosen later');
$check($j(['child' => EligibilityService::UNSURE_OPTION])['flags'] === ['unclear'], '"not sure" child: continue, flagged');

// ---- Locks ----
$draft = ['accountName' => 'Jerome Aguilar', 'fullName' => 'Someone Else', 'birthdate' => '2000-01-01', 'categoryId' => 3,
    'validId' => ['status' => 'verified', 'result' => ['fields' => ['birthdate' => '1990-05-10']]], 'eligibility' => ['categoryId' => 7]];
$locked = ApplicationIntakeService::lockFields($draft);
$check($locked['fullName'] === 'Jerome Aguilar' && $locked['birthdate'] === '1990-05-10' && $locked['categoryId'] === 7, 'verified ID locks name, birthdate and category');
$manual = ApplicationIntakeService::lockFields(['validId' => ['status' => 'manual']] + $draft);
$check($manual['fullName'] === 'Jerome Aguilar' && $manual['birthdate'] === '2000-01-01', 'typed manually: name locked to the account, birthdate typed');
$check(ApplicationIntakeService::canTypeManually(['validId' => ['tries' => 3, 'status' => 'not_verified']]) && !ApplicationIntakeService::canTypeManually(['validId' => ['tries' => 2, 'status' => 'not_verified']]), 'manual typing only after 3 failed tries');
$check(!ApplicationIntakeService::canTypeManually(['validId' => ['tries' => 5, 'status' => 'stopped']]), 'a stopped ID never allows manual typing');

// ---- The whole reading on generated cards (only when Tesseract is installed) ----
if (ValidIdVerificationService::readerAvailable() && is_file('C:/Windows/Fonts/arial.ttf')) {
    $font = 'C:/Windows/Fonts/arial.ttf';
    $bold = is_file('C:/Windows/Fonts/arialbd.ttf') ? 'C:/Windows/Fonts/arialbd.ttf' : $font;
    $card = function (array $lines) use ($font, $bold): string {
        $im = imagecreatetruecolor(1712, 1080);
        imagefill($im, 0, 0, imagecolorallocate($im, 246, 247, 250));
        $ink = imagecolorallocate($im, 20, 24, 32);
        $y = 70;
        foreach ($lines as [$text, $size, $isBold]) {
            imagettftext($im, $size, 0, 60, $y, $ink, $isBold ? $bold : $font, $text);
            $y += (int) ($size * 1.9);
        }
        $path = tempnam(sys_get_temp_dir(), 'vidtest') . '.png';
        imagepng($im, $path);
        return $path;
    };
    $service = new ValidIdVerificationService(null);
    $p = $card([['REPUBLIKA NG PILIPINAS', 26, true], ['PAMBANSANG PAGKAKAKILANLAN', 30, true], ['Philippine Identification Card', 22, false], ['1234-5678-9012-3456', 34, true],
        ['Apelyido/Last Name', 18, false], ['AGUILAR', 32, true], ['Mga Pangalan/Given Names', 18, false], ['JEROME', 32, true],
        ['Petsa ng Kapanganakan/Date of Birth', 18, false], ['MAY 10, 1990', 28, true], ['Tirahan/Address', 18, false], ['PUROK 1, BRGY. CONCEPCION, VIRAC, CATANDUANES', 22, true]]);
    $started = microtime(true);
    $r = $service->verify($p, 'philsys', 'Jerome Aguilar', 1, $today);
    $check($r['status'] === 'verified' && $r['fields']['id_number'] === '1234-5678-9012-3456' && $r['fields']['birthdate'] === '1990-05-10', 'OCR: a generated PhilSys card is verified: ' . json_encode([$r['status'], $r['reason'], $r['fields']['id_number'] ?? null, $r['fields']['birthdate'] ?? null]));
    echo '  PhilSys card read in ', round(microtime(true) - $started, 1), " s\n";
    @unlink($p);
    $p = $card([['REPUBLIC OF THE PHILIPPINES', 24, true], ['LAND TRANSPORTATION OFFICE', 30, true], ["NON-PROFESSIONAL DRIVER'S LICENSE", 26, true],
        ['Last Name, First Name, Middle Name', 18, false], ['DELA CRUZ, JUAN PEDRO', 32, true], ['Nationality  Sex  Date of Birth', 18, false], ['PHL  M  1988/03/15', 30, true],
        ['Address', 18, false], ['PUROK 2, BRGY. SAN ISIDRO, VIRAC, CATANDUANES', 22, true], ['License No.  Expiration Date', 18, false], ['N01-23-456789  2030/03/15', 30, true]]);
    $started = microtime(true);
    $r = $service->verify($p, 'drivers', 'Juan Dela Cruz', 1, $today);
    $check($r['status'] === 'verified' && $r['fields']['id_number'] === 'N01-23-456789' && $r['fields']['birthdate'] === '1988-03-15', 'OCR: a generated license is verified: ' . json_encode([$r['status'], $r['reason'], $r['fields']['id_number'] ?? null, $r['fields']['birthdate'] ?? null]));
    echo '  License read in ', round(microtime(true) - $started, 1), " s\n";
    @unlink($p);
} else {
    echo "  (Tesseract not installed here: the reading on generated cards was skipped)\n";
}

echo $fail ? "$fail FAILED, $pass passed\n" : "PASS: $pass valid ID and eligibility checks (rules, fields, locks" . (ValidIdVerificationService::readerAvailable() ? ', OCR on generated cards' : '') . ").\n";
exit($fail ? 1 : 0);
