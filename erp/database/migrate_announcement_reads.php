<?php

declare(strict_types=1);

use core\Database;

$config = require dirname(__DIR__) . '/bootstrap.php';
$pdo = Database::connection($config['db']);

$pdo->exec(
    'CREATE TABLE IF NOT EXISTS announcement_reads (
        announcement_id BIGINT NOT NULL,
        user_id INT NOT NULL,
        read_at DATETIME NOT NULL,
        PRIMARY KEY (announcement_id, user_id),
        KEY idx_announcement_reads_user (user_id, read_at),
        CONSTRAINT fk_announcement_reads_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )'
);

echo "Announcement read-state migration completed.\n";
