<?php
/**
 * Reset Access and the Solo Parent's Change Password form (offline: reads the page source and runs the password rules; no database, no network).
 *
 * A Solo Parent whose access was reset is sent to My Profile and cannot use anything else until they change the temporary password there.
 * Once the form lost its CSRF token and its "change_password" action, so submitting it only produced "Invalid or expired form
 * submission" and the Solo Parent stayed locked out. This test keeps that from coming back.
 *
 *   php database/test_temporary_password_form.php
 */
$root = dirname(__DIR__);
require $root . '/config/constants.php';
require $root . '/services/UserManagementService.php';
$failures = 0; $checks = 0;
$check = function (bool $ok, string $message) use (&$failures, &$checks): void { $checks++; if (!$ok) { $failures++; echo 'FAIL: ' . $message . "\n"; } };

// 1. The form on My Profile: a CSRF token and the action the controller looks for.
$profile = file_get_contents($root . '/views/applicant/profile.php');
preg_match_all('#<form\b[^\n]*class="profile-password-form">(.*?)</form>#s', $profile, $forms);
$passwordForm = '';
foreach ($forms[1] as $body) { if (str_contains($body, 'name="current_password"')) { $passwordForm = $body; } }
$check($passwordForm !== '', 'the Change Password form is on My Profile');
$check(str_contains($passwordForm, 'csrf_field()'), 'the Change Password form must carry the CSRF token');
$check(preg_match('#name="action"\s+value="change_password"#', $passwordForm) === 1, 'the Change Password form must post action=change_password');
foreach (['current_password', 'new_password', 'new_password_confirm'] as $field) {
    $check(str_contains($passwordForm, 'name="' . $field . '"'), "the form has the $field field");
}
// ... and the controller reads exactly those names.
$controller = file_get_contents($root . '/controllers/ApplicantController.php');
$check(str_contains($controller, "\$action === 'change_password'") && str_contains($controller, "\$_POST['current_password']") && str_contains($controller, "\$_POST['new_password_confirm']"), 'the controller reads the same fields');

// 2. Reset Access: a refresh of the admin page must not repeat it (post, redirect, get).
$admin = file_get_contents($root . '/controllers/AdminController.php');
$userEdit = substr($admin, strpos($admin, 'public function userEdit'), 2500);
$check(preg_match('#flash\(\$success\);\s*\$this->redirectTo\(\'admin/user_edit\.php\?id=#', $userEdit) === 1, 'the account page redirects after an action, so a refresh cannot issue a second temporary password');

// 3. The temporary password meets the rules the Solo Parent's new-password check also applies (so it can be typed and later replaced).
for ($i = 0; $i < 200; $i++) {
    $temp = UserManagementService::temporaryPassword();
    if (strlen($temp) !== 12 || !preg_match('/[A-Za-z]/', $temp) || !preg_match('/\d/', $temp) || preg_match('/[0O1lI]/', $temp)) { $check(false, 'a temporary password breaks its own rules: ' . $temp); break; }
}
$check(true, 'temporary passwords: 12 characters, letters and digits, no look-alike characters (200 tried)');

echo $failures ? "FAILED: $failures of $checks checks.\n" : "PASS: $checks checks: the Change Password form can be submitted, Reset Access cannot be repeated by a refresh, temporary passwords follow the rules.\n";
exit($failures ? 1 : 0);
