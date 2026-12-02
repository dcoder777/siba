<?php

declare(strict_types=1);

use core\Database;

$config = require dirname(__DIR__) . '/bootstrap.php';
$pdo = Database::connection($config['db']);

$pdo->exec(
    "CREATE TABLE IF NOT EXISTS parent_student_links (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        parent_id INT NOT NULL,
        student_id BIGINT NOT NULL,
        relationship_type VARCHAR(40) NULL,
        status ENUM('active', 'revoked') NOT NULL DEFAULT 'active',
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        revoked_at DATETIME NULL,
        UNIQUE KEY uniq_parent_student_link (parent_id, student_id),
        KEY idx_parent_student_link_status (parent_id, status, student_id),
        KEY idx_student_parent_link_status (student_id, status, parent_id),
        CONSTRAINT fk_parent_student_link_parent FOREIGN KEY (parent_id) REFERENCES parents(id) ON DELETE CASCADE,
        CONSTRAINT fk_parent_student_link_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
    )"
);

echo "Parent/student link migration completed.\n";
