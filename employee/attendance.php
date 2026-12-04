<?php
require_once __DIR__ . '/../includes/bootstrap.php';
$me = require_employee();
$id = (int) $me['id'];
ensure_attendance_table();

if (is_post()) {
    verify_csrf();
    $result = attendance_punch($id);
    flash('success', ['in' => 'You are clocked in.', 'out' => 'You are clocked out.', 'done' => 'Today is already recorded.'][$result]);
    redirect('employee/attendance.php');
}

$period = date('Y-m');
$rows = all(
    'SELECT * FROM attendance WHERE employee_id = ? AND work_date >= ? ORDER BY work_date DESC',
    [$id, $period . '-01']
);
$open = $rows && $rows[0]['clock_out'] === null && time() - strtotime($rows[0]['clock_in']) < ATTENDANCE_MAX_HOURS * 3600;
$doneToday = !$open && $rows && $rows[0]['work_date'] === date('Y-m-d');

render_header('Attendance', 'employee', 'attendance', 'Overtime starts after ' . (float) ATTENDANCE_DAY_HOURS . ' hours at work and is added to your payslip.');
?>
<div class="card-app p-4 mb-3">
    <form method="post" class="d-flex flex-wrap align-items-center gap-3">
        <?= csrf_field() ?>
        <button class="btn btn-primary btn-lg" <?= $doneToday ? 'disabled' : '' ?>><?= $open ? 'Clock out' : 'Clock in' ?></button>
        <span><?= $doneToday ? 'Today is recorded.' : ($open ? 'Clocked in at ' . e(date('H:i', strtotime($rows[0]['clock_in']))) : 'You have not clocked in today.') ?></span>
        <span class="ms-auto fw-semibold">Overtime this month: <?= attendance_overtime($id, $period) ?> h</span>
    </form>
</div>
<div class="card-app p-3 table-responsive">
    <?php if ($rows): ?>
        <table class="table mb-0">
            <thead><tr><th>Date</th><th>In</th><th>Out</th><th class="text-end">Overtime (h)</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td><?= e(fmt_date($r['work_date'])) ?></td>
                    <td><?= e(date('H:i', strtotime($r['clock_in']))) ?></td>
                    <td><?= $r['clock_out'] ? e(date('H:i', strtotime($r['clock_out']))) : '—' ?></td>
                    <td class="text-end"><?= overtime_for_day($r['clock_in'], $r['clock_out']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <div class="empty-state py-4"><i class="bi bi-clock"></i>No attendance recorded this month.</div>
    <?php endif; ?>
</div>
<?php render_footer(); ?>
