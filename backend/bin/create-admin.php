<?php

declare(strict_types=1);

/**
 * Creates an LGU Administrator account from the command line so that no
 * default credentials ever exist in the SQL seed files.
 *
 * Usage:
 *   php backend/bin/create-admin.php "Full Name" admin@example.gov.ph
 * The password is then read from standard input (min. 12 characters).
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Config\Database;

[$script, $fullName, $email] = array_pad($argv, 3, null);
if (!$fullName || !$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Usage: php {$script} \"Full Name\" email@example.com\n");
    exit(1);
}

fwrite(STDOUT, 'Password (min. 12 characters): ');
$password = rtrim((string) fgets(STDIN), "\r\n");
if (strlen($password) < 12) {
    fwrite(STDERR, "Password must be at least 12 characters.\n");
    exit(1);
}

$pdo = Database::connection();
$roleId = $pdo->query("SELECT role_id FROM roles WHERE role_key = 'administrator'")->fetchColumn();
if ($roleId === false) {
    fwrite(STDERR, "Administrator role not found. Import schema.sql and seed.sql first.\n");
    exit(1);
}

$exists = $pdo->prepare('SELECT 1 FROM users WHERE email = ?');
$exists->execute([strtolower($email)]);
if ($exists->fetchColumn()) {
    fwrite(STDERR, "An account with that email already exists.\n");
    exit(1);
}

$insert = $pdo->prepare(
    'INSERT INTO users (role_id, full_name, email, password_hash, account_status) VALUES (?, ?, ?, ?, ?)'
);
$insert->execute([(int) $roleId, trim($fullName), strtolower($email), password_hash($password, PASSWORD_DEFAULT), 'active']);

fwrite(STDOUT, "Administrator account created for {$email}.\n");
