<?php
// Used as sendmail_path by the CLI tests: stores each message instead of delivering it.
// Usage: php fake-sendmail.php /absolute/outbox
$outbox = $argv[1] ?? '';
if ($outbox === '' || !is_dir($outbox)) exit(1);
file_put_contents($outbox . '/' . sprintf('%.6f', microtime(true)) . '-' . bin2hex(random_bytes(3)) . '.eml', stream_get_contents(STDIN));
