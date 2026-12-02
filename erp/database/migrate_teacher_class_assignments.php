<?php

declare(strict_types=1);

use core\Database;

$config = require dirname(__DIR__) . '/bootstrap.php';
$pdo = Database::connection($config['db']);

$pdo->exec(
    'CREATE TABLE IF NOT EXISTS teacher_class_assignments (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        teacher_user_id INT NOT NULL,
        class_name VARCHAR(50) NOT NULL,
        section_name VARCHAR(50) NOT NULL DEFAULT \'\',
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_by INT NULL,
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_teacher_class_section (teacher_user_id, class_name, section_name),
        KEY idx_teacher_assignment_active (teacher_user_id, is_active),
        KEY idx_teacher_assignment_class (class_name, section_name, is_active),
        CONSTRAINT fk_teacher_assignment_user FOREIGN KEY (teacher_user_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_teacher_assignment_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
);

echo "Teacher class assignment migration completed.\n";
