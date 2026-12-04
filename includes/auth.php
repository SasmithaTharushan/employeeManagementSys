<?php
declare(strict_types=1);

const MAX_LOGIN_ATTEMPTS = 5;
const LOGIN_LOCK_SECONDS = 60;

function admin_user(): ?array
{
    static $user = false;
    if ($user === false) {
        $id = $_SESSION['admin_id'] ?? null;
        $user = $id ? one('SELECT id, name, email, created_at FROM admins WHERE id = ?', [$id]) : null;
    }
    return $user;
}

function employee_user(): ?array
{
    static $user = false;
    if ($user === false) {
        $id = $_SESSION['employee_id'] ?? null;
        $user = $id ? one(
            "SELECT e.*, d.name AS department
               FROM employees e LEFT JOIN departments d ON d.id = e.department_id
              WHERE e.id = ? AND e.status = 'active'",
            [$id]
        ) : null;
    }
    return $user;
}

function require_admin(): array
{
    $user = admin_user();
    if (!$user) {
        redirect('admin/login.php');
    }
    return $user;
}

function require_employee(): array
{
    $user = employee_user();
    if (!$user) {
        redirect('employee/login.php');
    }
    return $user;
}

/**
 * Failed logins are counted in the database per account and visitor address, so
 * clearing cookies doesn't reset the count and a stranger can't lock out the real user.
 */
function ensure_login_attempts_table(): void
{
    static $ready = false;
    if (!$ready) {
        // Created on demand, so existing installations don't need a manual migration.
        q('CREATE TABLE IF NOT EXISTS login_attempts (
            attempt_key CHAR(64) PRIMARY KEY,
            failures INT NOT NULL,
            locked_until BIGINT NOT NULL,
            updated_at BIGINT NOT NULL
        )');
        $ready = true;
    }
}

function client_ip(): string
{
    // Vercel sets X-Real-IP itself. Elsewhere the header could be forged, so it is ignored.
    if (getenv('VERCEL') && !empty($_SERVER['HTTP_X_REAL_IP'])) {
        return $_SERVER['HTTP_X_REAL_IP'];
    }
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

function login_attempt_key(string $role, string $email): string
{
    return hash('sha256', $role . '|' . mb_strtolower(trim($email)) . '|' . client_ip());
}

/** Seconds left before another login attempt is allowed (0 = allowed). */
function login_lock_remaining(string $role, string $email): int
{
    ensure_login_attempts_table();
    $until = (int) scalar('SELECT locked_until FROM login_attempts WHERE attempt_key = ?', [login_attempt_key($role, $email)]);
    return max(0, $until - time());
}

function record_login_failure(string $role, string $email): void
{
    ensure_login_attempts_table();
    $key = login_attempt_key($role, $email);
    $now = time();
    q('DELETE FROM login_attempts WHERE updated_at < ?', [$now - 86400]);
    $count = 'UPDATE login_attempts SET failures = failures + 1, updated_at = ? WHERE attempt_key = ?';
    if (q($count, [$now, $key])->rowCount() === 0) {
        try {
            q('INSERT INTO login_attempts (attempt_key, failures, locked_until, updated_at) VALUES (?, 1, 0, ?)', [$key, $now]);
        } catch (PDOException $e) {
            q($count, [$now, $key]); // another request created the row first
        }
    }
    q(
        'UPDATE login_attempts SET failures = 0, locked_until = ? WHERE attempt_key = ? AND failures >= ?',
        [$now + LOGIN_LOCK_SECONDS, $key, MAX_LOGIN_ATTEMPTS]
    );
}

function clear_login_failures(string $role, string $email): void
{
    ensure_login_attempts_table();
    q('DELETE FROM login_attempts WHERE attempt_key = ?', [login_attempt_key($role, $email)]);
}

function attempt_login(string $role, string $email, string $password): bool
{
    // Checked here too, so no caller can skip the lock.
    if (login_lock_remaining($role, $email) > 0) {
        return false;
    }

    $table = $role === 'admin' ? 'admins' : 'employees';
    $extra = $role === 'admin' ? '' : ', status';
    $row = one("SELECT id, password_hash$extra FROM $table WHERE email = ?", [mb_strtolower($email)]);

    $ok = $row && password_verify($password, $row['password_hash'])
        && ($role === 'admin' || $row['status'] === 'active');

    if (!$ok) {
        record_login_failure($role, $email);
        return false;
    }
    clear_login_failures($role, $email);

    if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
        update($table, ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], (int) $row['id']);
    }

    session_regenerate_id(true);
    unset($_SESSION['admin_id'], $_SESSION['employee_id']);
    $_SESSION[$role . '_id'] = (int) $row['id'];
    return true;
}

function logout(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

/**
 * Shared "change password" handler. Returns an error message, or null on success.
 */
function change_password(string $table, int $id, string $current, string $new, string $confirm): ?string
{
    $hash = scalar("SELECT password_hash FROM $table WHERE id = ?", [$id]);
    if (!$hash || !password_verify($current, $hash)) {
        return 'Your current password is incorrect.';
    }
    if (strlen($new) < 8) {
        return 'The new password must be at least 8 characters.';
    }
    if ($new !== $confirm) {
        return 'The new passwords do not match.';
    }
    update($table, ['password_hash' => password_hash($new, PASSWORD_DEFAULT)], $id);
    return null;
}
