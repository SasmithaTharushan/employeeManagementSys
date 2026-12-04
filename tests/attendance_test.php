<?php
/** Attendance and automatic overtime tests against a throwaway SQLite database. Run: php tests/attendance_test.php */
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
date_default_timezone_set('Asia/Colombo');
$path = tempnam(sys_get_temp_dir(), 'hr');
$GLOBALS['config'] = ['db' => ['driver' => 'sqlite', 'sqlite_path' => $path]];

require APP_ROOT . '/includes/helpers.php';
require APP_ROOT . '/includes/db.php';
require APP_ROOT . '/includes/payroll.php';

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $failures += $ok ? 0 : 1;
}

db(); // creates the schema and demo data
$id = (int) scalar("SELECT id FROM employees WHERE status = 'active' ORDER BY id");
$period = '2030-03';

check('a normal day earns no overtime', overtime_for_day('2030-03-04 08:30:00', '2030-03-04 17:30:00') === 0.0);
check('overtime counts completed half hours', overtime_for_day('2030-03-04 08:00:00', '2030-03-04 19:45:00') === 2.5);
check('a forgotten clock-out earns nothing', overtime_for_day('2030-03-04 08:00:00', '2030-03-05 08:00:00') === 0.0);

$at = fn(string $t) => strtotime($t);
check('first punch clocks in', attendance_punch($id, $at('2030-03-04 08:00:00')) === 'in');
check('second punch clocks out', attendance_punch($id, $at('2030-03-04 19:00:00')) === 'out');
check('a third punch the same day is ignored', attendance_punch($id, $at('2030-03-04 20:00:00')) === 'done');
attendance_punch($id, $at('2030-03-05 20:00:00'));
check('a night shift closes after midnight', attendance_punch($id, $at('2030-03-06 07:00:00')) === 'out');
check('the month adds up', attendance_overtime($id, $period) === 4.0);

$run = create_payroll_run($period, 1);
check('draft payroll picks up the overtime', (float) scalar('SELECT ot_hours FROM payslips WHERE run_id = ? AND employee_id = ?', [$run, $id]) === 4.0);

unlink($path);
exit($failures ? 1 : 0);
