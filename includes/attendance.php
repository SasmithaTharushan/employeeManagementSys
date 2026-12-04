<?php
declare(strict_types=1);

/** A normal working day, in hours at work: 8 hours plus a 1 hour meal break. */
const ATTENDANCE_DAY_HOURS = 9.0;
/** Longer than this is treated as a forgotten clock-out and earns no overtime. */
const ATTENDANCE_MAX_HOURS = 16.0;

/** Creates the table on first use, so databases installed before attendance existed keep working. */
function ensure_attendance_table(): void
{
    static $done = [];
    $key = spl_object_id(db());
    if (isset($done[$key])) {
        return;
    }
    db()->exec('CREATE TABLE IF NOT EXISTS attendance (
        employee_id INT NOT NULL,
        work_date DATE NOT NULL,
        clock_in DATETIME NOT NULL,
        clock_out DATETIME NULL,
        PRIMARY KEY (employee_id, work_date),
        FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
    )');
    $done[$key] = true;
}

/** Overtime for one day, counted in completed half hours. */
function overtime_for_day(string $in, ?string $out): float
{
    if ($out === null) {
        return 0.0;
    }
    $hours = (strtotime($out) - strtotime($in)) / 3600;
    if ($hours > ATTENDANCE_MAX_HOURS) {
        return 0.0;
    }
    return max(0.0, floor(($hours - ATTENDANCE_DAY_HOURS) * 2) / 2);
}

/** Total overtime hours recorded for an employee in a month (Y-m). */
function attendance_overtime(int $employeeId, string $period): float
{
    ensure_attendance_table();
    $rows = all(
        'SELECT clock_in, clock_out FROM attendance WHERE employee_id = ? AND work_date >= ? AND work_date <= ?',
        [$employeeId, $period . '-01', date('Y-m-t', strtotime($period . '-01'))]
    );
    return (float) array_sum(array_map(fn($r) => overtime_for_day($r['clock_in'], $r['clock_out']), $rows));
}

/** Clock in, or clock out if already in today. Returns 'in', 'out' or 'done'. */
function attendance_punch(int $employeeId, ?int $now = null): string
{
    ensure_attendance_table();
    $now ??= time();
    $stamp = date('Y-m-d H:i:s', $now);
    // A shift that started yesterday evening can still be closed after midnight.
    $open = one(
        'SELECT work_date FROM attendance WHERE employee_id = ? AND clock_out IS NULL AND clock_in >= ? ORDER BY clock_in DESC',
        [$employeeId, date('Y-m-d H:i:s', $now - (int) (ATTENDANCE_MAX_HOURS * 3600))]
    );
    if ($open) {
        q('UPDATE attendance SET clock_out = ? WHERE employee_id = ? AND work_date = ?', [$stamp, $employeeId, $open['work_date']]);
        return 'out';
    }
    if (one('SELECT 1 AS found FROM attendance WHERE employee_id = ? AND work_date = ?', [$employeeId, date('Y-m-d', $now)])) {
        return 'done';
    }
    q('INSERT INTO attendance (employee_id, work_date, clock_in) VALUES (?, ?, ?)', [$employeeId, date('Y-m-d', $now), $stamp]);
    return 'in';
}
