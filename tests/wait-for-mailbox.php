<?php

use DirectoryTree\ImapEngine\Mailbox;

require __DIR__.'/../vendor/autoload.php';

$host = getenv('MAILBOX_HOST') ?: '127.0.0.1';

$mailbox = new Mailbox([
    'host' => $host,
    'port' => (int) (getenv('MAILBOX_PORT') ?: 3993),
    'username' => getenv('MAILBOX_USERNAME') ?: 'user@localhost.com',
    'password' => getenv('MAILBOX_PASSWORD') ?: 'password',
    'encryption' => getenv('MAILBOX_ENCRYPTION') ?: 'tls',
    'validate_cert' => ! in_array($host, ['localhost', '127.0.0.1'], true),
    'timeout' => 1,
]);

for ($attempt = 1; $attempt <= 30; $attempt++) {
    try {
        $mailbox->connect();
        $mailbox->disconnect();

        exit(0);
    } catch (Exception $exception) {
        $mailbox->disconnect();

        if ($attempt === 30) {
            throw $exception;
        }

        sleep(1);
    }
}
