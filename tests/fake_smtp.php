<?php
/** A one-connection mail server for tests. Writes everything it receives to argv[2]. */
$server = stream_socket_server('tcp://127.0.0.1:' . $argv[1]);
echo "ready\n";
$c = stream_socket_accept($server, 20);
$say = fn(string $s) => fwrite($c, $s . "\r\n");
$say('220 test');
$data = false;
$auth = 0;
while (($line = fgets($c)) !== false) {
    file_put_contents($argv[2], $line, FILE_APPEND);
    $line = rtrim($line, "\r\n");
    if ($data) {
        if ($line === '.') { $data = false; $say('250 queued'); }
    } elseif (str_starts_with($line, 'EHLO')) { $say("250-test\r\n250 AUTH LOGIN"); }
    elseif ($line === 'AUTH LOGIN') { $auth = 2; $say('334 VXNlcg=='); }
    elseif ($auth > 0) { $say(--$auth ? '334 UGFzcw==' : '235 ok'); }
    elseif ($line === 'DATA') { $data = true; $say('354 go'); }
    elseif ($line === 'QUIT') { break; }
    else { $say('250 ok'); }
}
