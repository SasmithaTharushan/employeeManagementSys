<?php
/** Login lockout tests against a throwaway SQLite database. Run: php tests/login_lockout_test.php */
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
$path = tempnam(sys_get_temp_dir(), 'hr');
$GLOBALS['config'] = ['db' => ['driver' => 'sqlite', 'sqlite_path' => $path]];

require APP_ROOT . '/includes/helpers.php';
require APP_ROOT . '/includes/db.php';
require APP_ROOT . '/includes/session.php';
require APP_ROOT . '/includes/payroll.php';
require APP_ROOT . '/includes/auth.php';

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $failures += $ok ? 0 : 1;
}

db(); // creates the schema and demo data
$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
$email = 'nobody@company.test';

for ($i = 1; $i < MAX_LOGIN_ATTEMPTS; $i++) {
    attempt_login('admin', $email, 'wrong');
}
check('not locked before the limit', login_lock_remaining('admin', $email) === 0);

attempt_login('admin', $email, 'wrong');
check('locked at the limit', login_lock_remaining('admin', $email) > 0);

$_SESSION = [];
check('a new session does not clear the lock', login_lock_remaining('admin', $email) > 0);
check('capital letters do not dodge the lock', login_lock_remaining('admin', strtoupper($email)) > 0);
check('another account is unaffected', login_lock_remaining('admin', 'other@company.test') === 0);

$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
check('another visitor is unaffected', login_lock_remaining('admin', $email) === 0);

attempt_login('admin', $email, 'wrong');
clear_login_failures('admin', $email);
check('a successful login clears the count', scalar('SELECT COUNT(*) FROM login_attempts') == 1);

unlink($path);
exit($failures ? 1 : 0);
