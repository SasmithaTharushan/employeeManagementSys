<?php
/** Employee CSV import tests against a throwaway SQLite database. Run: php tests/import_test.php */
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
$path = tempnam(sys_get_temp_dir(), 'hr');
$GLOBALS['config'] = ['db' => ['driver' => 'sqlite', 'sqlite_path' => $path]];

require APP_ROOT . '/includes/helpers.php';
require APP_ROOT . '/includes/db.php';
require APP_ROOT . '/includes/payroll.php';
require APP_ROOT . '/includes/import.php';

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $failures += $ok ? 0 : 1;
}

db(); // creates the schema and demo data
$before = (int) scalar('SELECT COUNT(*) FROM employees');
$head = "emp_no,name,email,basic_salary\n";

$bad = import_employees($head . "X1,Good,good@x.test,1000\nX2,Bad,not-an-email,1000\n");
check('one bad line imports nothing', $bad['added'] === 0 && (int) scalar('SELECT COUNT(*) FROM employees') === $before);
check('the bad line is named', str_starts_with($bad['errors'][0], 'Line 3'));

$dupe = import_employees($head . "X1,A,a@x.test,1000\nX1,B,b@x.test,1000\n");
check('repeated employee numbers are refused', $dupe['added'] === 0);

$ok = import_employees("\xEF\xBB\xBF" . $head . "X1,\"Perera, K\",K@x.test,85000\n\n");
check('a valid file is imported', $ok['added'] === 1);
check('quoted names and email case are handled', scalar("SELECT name FROM employees WHERE email = 'k@x.test'") === 'Perera, K');
check('importing it again is refused', import_employees($head . "X9,Z,k@x.test,1\n")['added'] === 0);
check('missing columns are reported', import_employees("name\nA\n")['added'] === 0);

unlink($path);
exit($failures ? 1 : 0);
