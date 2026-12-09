<?php
/**
 * Eligibility and valid ID steps of the new application (docs/valid-id-verification-plan.md): adds the application_intake table
 * (the eligibility answers, flags for staff, and the valid ID result of each new application).
 *
 *   php database/migrate_valid_id.php          show what would change (changes nothing)
 *   php database/migrate_valid_id.php apply    make the change
 *
 * Back the database up first. Safe to run again. The system also creates the table by itself the first time it is needed.
 */
if (PHP_SAPI !== 'cli') {
    exit('Run this from the command line.');
}
chdir(__DIR__ . '/..');
require 'config/database.php';
require_once 'includes/functions.php';
require_once 'services/ValidIdVerificationService.php';

$apply = ($argv[1] ?? '') === 'apply';
$exists = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'application_intake'")->fetchColumn() > 0;
echo 'Database: ', $pdo->query('SELECT DATABASE()')->fetchColumn(), $apply ? '  (APPLY)' : '  (check only)', "\n";
if ($exists) {
    echo "Nothing to change: application_intake already exists.\n";
    exit(0);
}
echo ($apply ? '[done] ' : '[would] '), "create table application_intake\n";
if ($apply) {
    ValidIdVerificationService::ensureTable($pdo);
}
