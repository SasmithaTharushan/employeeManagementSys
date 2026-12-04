<?php
declare(strict_types=1);

const IMPORT_COLUMNS = ['emp_no', 'name', 'email', 'nic', 'department', 'designation', 'join_date',
                        'basic_salary', 'fixed_allowance', 'other_allowance'];
const IMPORT_MAX_ROWS = 500;

/**
 * Add employees from CSV text. Nothing is saved unless every row is valid.
 * Imported accounts get a random password; an admin sets a real one from Edit.
 *
 * @return array{added:int, errors:string[]}
 */
function import_employees(string $csv): array
{
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
    $stream = fopen('php://temp', 'r+');
    fwrite($stream, $csv);
    rewind($stream);

    $header = fgetcsv($stream, null, ',', '"', '');
    $header = array_map(fn($h) => strtolower(trim((string) $h)), $header ?: []);
    $missing = array_diff(['emp_no', 'name', 'email', 'basic_salary'], $header);
    if ($missing) {
        return ['added' => 0, 'errors' => ['The first line must name these columns: ' . implode(', ', $missing) . '.']];
    }

    $departments = [];
    foreach (all('SELECT id, name FROM departments') as $d) {
        $departments[mb_strtolower($d['name'])] = (int) $d['id'];
    }

    $rows = $errors = $emails = $numbers = [];
    $line = 1;
    while (($cells = fgetcsv($stream, null, ',', '"', '')) !== false) {
        $line++;
        if (count(array_filter($cells, fn($c) => trim((string) $c) !== '')) === 0) continue;
        if (count($rows) + count($errors) >= IMPORT_MAX_ROWS) {
            $errors[] = 'Import at most ' . IMPORT_MAX_ROWS . ' employees at a time.';
            break;
        }
        $r = [];
        foreach (IMPORT_COLUMNS as $column) {
            $i = array_search($column, $header, true);
            $r[$column] = $i === false ? '' : trim((string) ($cells[$i] ?? ''));
        }
        $r['email'] = mb_strtolower($r['email']);
        $r['nic'] = strtoupper(str_replace(' ', '', $r['nic']));
        foreach (['fixed_allowance', 'other_allowance'] as $m) {
            if ($r[$m] === '') $r[$m] = '0';
        }

        $problem = null;
        if ($r['emp_no'] === '' || $r['name'] === '') $problem = 'employee number and name are required';
        elseif (!filter_var($r['email'], FILTER_VALIDATE_EMAIL)) $problem = 'the email address is not valid';
        elseif ($r['nic'] !== '' && !preg_match('/^(\d{9}[VX]|\d{12})$/', $r['nic'])) $problem = 'the NIC is not valid';
        elseif ($r['join_date'] !== '' && !valid_date($r['join_date'])) $problem = 'join_date must look like 2026-01-31';
        elseif (!is_numeric($r['basic_salary']) || (float) $r['basic_salary'] <= 0) $problem = 'basic_salary must be more than 0';
        elseif (!is_numeric($r['fixed_allowance']) || !is_numeric($r['other_allowance']) || min((float) $r['fixed_allowance'], (float) $r['other_allowance']) < 0) $problem = 'allowances must be 0 or more';
        elseif ($r['department'] !== '' && !isset($departments[mb_strtolower($r['department'])])) $problem = 'there is no department called ' . $r['department'];
        elseif (isset($emails[$r['email']]) || scalar('SELECT 1 FROM employees WHERE email = ?', [$r['email']])) $problem = 'that email is already used';
        elseif (isset($numbers[strtolower($r['emp_no'])]) || scalar('SELECT 1 FROM employees WHERE emp_no = ?', [$r['emp_no']])) $problem = 'that employee number is already used';

        if ($problem) {
            $errors[] = "Line $line: $problem.";
            continue;
        }
        $emails[$r['email']] = $numbers[strtolower($r['emp_no'])] = true;

        $r['department_id'] = $r['department'] === '' ? null : $departments[mb_strtolower($r['department'])];
        unset($r['department']);
        foreach (['nic', 'designation', 'join_date'] as $nullable) {
            if ($r[$nullable] === '') $r[$nullable] = null;
        }
        $rows[] = $r;
    }
    fclose($stream);

    if ($errors || !$rows) {
        return ['added' => 0, 'errors' => $errors ?: ['The file has no employees in it.']];
    }

    db()->beginTransaction();
    try {
        foreach ($rows as $r) {
            insert('employees', $r + [
                'status' => 'active',
                'created_at' => date('Y-m-d H:i:s'),
                'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
            ]);
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
    return ['added' => count($rows), 'errors' => []];
}
