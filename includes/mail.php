<?php
declare(strict_types=1);

/** Email is off until a sending address and its app password are set. */
function mail_enabled(): bool
{
    return (string) config('mail.user') !== '' && (string) config('mail.pass') !== '';
}

/**
 * Who may be emailed. By default only the sending address itself, so that a demo
 * with public logins cannot be used to email strangers. MAIL_ALLOW lists more
 * addresses, or "*" for anyone.
 */
function mail_may_send(string $to): bool
{
    $allowed = array_filter(array_map('trim', explode(',', strtolower((string) config('mail.allow')))));
    $allowed[] = strtolower((string) config('mail.user'));
    return filter_var($to, FILTER_VALIDATE_EMAIL) !== false
        && (in_array('*', $allowed, true) || in_array(strtolower($to), $allowed, true));
}

/** Send a command (or nothing) and require a reply starting with the expected code. */
function smtp_expect($stream, ?string $command, string $code): void
{
    if ($command !== null) {
        fwrite($stream, $command . "\r\n");
    }
    do {
        $line = fgets($stream, 1024);
        if ($line === false) {
            throw new RuntimeException('The mail server stopped responding.');
        }
    } while (isset($line[3]) && $line[3] === '-');
    if (!str_starts_with($line, $code)) {
        throw new RuntimeException('The mail server refused the request (' . substr($line, 0, 3) . ').');
    }
}

/**
 * Send plain text emails over one connection.
 *
 * @param array<int, array{to:string, subject:string, body:string}> $messages
 * @return int number sent
 */
function smtp_send(array $messages): int
{
    $host = (string) config('mail.host');
    if (!str_contains($host, '://')) {
        $host = 'ssl://' . $host; // certificates are verified by default
    }
    $stream = @stream_socket_client($host . ':' . (int) config('mail.port'), $errno, $error, 10);
    if (!$stream) {
        throw new RuntimeException('Could not connect to the mail server.');
    }
    stream_set_timeout($stream, 15);
    $from = (string) config('mail.user');
    $sent = 0;
    try {
        smtp_expect($stream, null, '220');
        smtp_expect($stream, 'EHLO localhost', '250');
        smtp_expect($stream, 'AUTH LOGIN', '334');
        smtp_expect($stream, base64_encode($from), '334');
        smtp_expect($stream, base64_encode(str_replace(' ', '', (string) config('mail.pass'))), '235');
        foreach ($messages as $m) {
            if (filter_var($m['to'], FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            smtp_expect($stream, "MAIL FROM:<$from>", '250');
            smtp_expect($stream, "RCPT TO:<{$m['to']}>", '250');
            smtp_expect($stream, 'DATA', '354');
            $headers = [
                'Date: ' . date(DATE_RFC2822),
                "From: <$from>",
                "To: <{$m['to']}>",
                'Subject: =?UTF-8?B?' . base64_encode($m['subject']) . '?=',
                'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: base64',
            ];
            // Base64 lines never start with a dot, so no dot-stuffing is needed.
            smtp_expect($stream, implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($m['body'])) . '.', '250');
            $sent++;
        }
        fwrite($stream, "QUIT\r\n");
    } finally {
        fclose($stream);
    }
    return $sent;
}

function payslip_email(array $slip, string $period): array
{
    $lines = [
        "Hello {$slip['name']},",
        '',
        'Your payslip for ' . period_label($period) . ':',
        '',
        'Gross pay:        ' . money($slip['gross_pay']),
        'EPF (employee):   ' . money($slip['epf_employee']),
        'APIT:             ' . money($slip['apit']),
        'Other deductions: ' . money($slip['other_deductions']),
        'Net pay:          ' . money($slip['net_pay']),
        '',
        'Sign in to see the full payslip.',
        (string) config('company'),
    ];
    return ['to' => $slip['email'], 'subject' => 'Payslip for ' . period_label($period), 'body' => implode("\n", $lines)];
}

/**
 * Email every payslip in a finalized run to its employee.
 *
 * @return array{sent:int, skipped:int}
 */
function email_payslips(array $run): array
{
    $slips = all(
        'SELECT p.*, e.name, e.email FROM payslips p JOIN employees e ON e.id = p.employee_id
          WHERE p.run_id = ? ORDER BY e.emp_no',
        [(int) $run['id']]
    );
    $messages = [];
    foreach ($slips as $slip) {
        if (mail_may_send($slip['email'])) {
            $messages[] = payslip_email($slip, $run['period']);
        }
    }
    $sent = $messages ? smtp_send($messages) : 0;
    return ['sent' => $sent, 'skipped' => count($slips) - count($messages)];
}
