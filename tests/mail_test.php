<?php
/** Payslip email tests against a fake local mail server. Run: php tests/mail_test.php */
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
$path = tempnam(sys_get_temp_dir(), 'hr');
$log = tempnam(sys_get_temp_dir(), 'smtp');
$port = random_int(20000, 40000);
$GLOBALS['config'] = [
    'company' => 'Test Co',
    'db' => ['driver' => 'sqlite', 'sqlite_path' => $path],
    'mail' => ['host' => 'tcp://127.0.0.1', 'port' => $port, 'user' => 'sender@example.com', 'pass' => 'abcd efgh', 'allow' => ''],
];

require APP_ROOT . '/includes/helpers.php';
require APP_ROOT . '/includes/db.php';
require APP_ROOT . '/includes/payroll.php';
require APP_ROOT . '/includes/mail.php';

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $failures += $ok ? 0 : 1;
}

db(); // creates the schema and demo data
check('only the sending address is allowed by default', mail_may_send('Sender@example.com') && !mail_may_send('other@example.com'));
$GLOBALS['config']['mail']['allow'] = '*';
check('a star allows anyone', mail_may_send('other@example.com'));
check('invalid addresses are never allowed', !mail_may_send("a@b.com\r\nBcc: x@y.com"));

$target = scalar('SELECT email FROM employees ORDER BY emp_no');
$GLOBALS['config']['mail']['allow'] = $target;
$runId = create_payroll_run('2030-04', 1);

$server = proc_open([PHP_BINARY, __DIR__ . '/fake_smtp.php', (string) $port, $log], [1 => ['pipe', 'w']], $pipes);
fgets($pipes[1]); // wait until it is listening
$result = email_payslips(['id' => $runId, 'period' => '2030-04']);
proc_close($server);
$sent = file_get_contents($log);

check('only the allowed employee is emailed', $result['sent'] === 1 && $result['skipped'] > 0);
check('it goes to that employee', str_contains($sent, "RCPT TO:<$target>"));
check('the password is sent without spaces', str_contains($sent, base64_encode('abcdefgh')));
preg_match('/Content-Transfer-Encoding: base64\r\n\r\n(.*?)\r\n\.\r\n/s', $sent, $m);
check('the body shows the net pay', str_contains((string) base64_decode($m[1] ?? ''), 'Net pay:'));

unlink($path);
unlink($log);
exit($failures ? 1 : 0);
