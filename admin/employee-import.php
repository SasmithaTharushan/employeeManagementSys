<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once APP_ROOT . '/includes/import.php';
require_admin();

$errors = [];
if (is_post()) {
    verify_csrf();
    $file = $_FILES['csv'] ?? null;
    if (!$file || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        $errors = ['Choose a CSV file to upload.'];
    } elseif ($file['size'] > 200000) {
        $errors = ['That file is too large. The limit is 200 KB.'];
    } else {
        $result = import_employees((string) file_get_contents($file['tmp_name']));
        $errors = $result['errors'];
        if (!$errors) {
            flash('success', "{$result['added']} employee(s) imported. Set each one's password from Edit before they sign in.");
            redirect('admin/employees.php');
        }
    }
}

render_header('Import employees', 'admin', 'employees', 'Add many employees from a spreadsheet saved as CSV.');
?>
<div class="card-app p-4">
    <?php if ($errors): ?>
        <div class="alert alert-danger" role="alert">
            <strong>Nothing was imported.</strong>
            <ul class="mb-0"><?php foreach (array_slice($errors, 0, 20) as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>
    <p>The first line must name the columns. Required: <code>emp_no, name, email, basic_salary</code>.
       Optional: <code>nic, department, designation, join_date, fixed_allowance, other_allowance</code>.
       Departments must already exist.</p>
    <pre class="border rounded p-3">emp_no,name,email,department,designation,join_date,basic_salary
EMP101,Sample Person,sample@example.com,,Clerk,2026-01-15,85000</pre>
    <form method="post" enctype="multipart/form-data" class="d-flex flex-wrap gap-2">
        <?= csrf_field() ?>
        <input class="form-control w-auto" type="file" name="csv" accept=".csv,text/csv" required aria-label="CSV file">
        <button class="btn btn-primary">Import</button>
        <a class="btn btn-outline-secondary" href="<?= e(url('admin/employees.php')) ?>">Cancel</a>
    </form>
</div>
<?php render_footer(); ?>
