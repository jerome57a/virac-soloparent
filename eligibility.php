<?php
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/functions.php';
require __DIR__ . '/includes/csrf.php';
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/controllers/PublicEligibilityController.php';

$user = current_user($pdo);
// The eligibility check is now step 1 of the new application (docs/valid-id-verification-plan.md). Old links, bookmarks and
// printed QR codes keep working: they lead to the application, through sign-in for a visitor.
header('Location: ' . base_url($user ? 'applicant/dashboard.php?section=apply' : 'login.php'), true, 302);
exit;
$pageTitle = 'Eligibility Checker — ' . setting('system_name');
require __DIR__ . '/includes/header.php';

(new PublicEligibilityController($pdo))->handle($user);

$footerVariant = 'portal';
require __DIR__ . '/includes/footer.php';
