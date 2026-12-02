<?php

declare(strict_types=1);

use core\Database;

$config = require dirname(__DIR__) . '/bootstrap.php';
$pdo = Database::connection($config['db']);

$pdo->exec(
    "CREATE TABLE IF NOT EXISTS exams (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(150) NOT NULL,
        academic_year VARCHAR(30) NOT NULL DEFAULT '2025-2026',
        class_name VARCHAR(50) NULL,
        teacher_id INT NULL DEFAULT NULL,
        teacher_name VARCHAR(120) NULL DEFAULT NULL,
        start_date DATE NOT NULL,
        end_date DATE NOT NULL,
        status ENUM('Upcoming','Ongoing','Completed','Cancelled') NOT NULL DEFAULT 'Upcoming',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

$columns = $pdo->query("SHOW COLUMNS FROM exams")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('class_name', $columns, true)) {
    $pdo->exec('ALTER TABLE exams ADD COLUMN class_name VARCHAR(50) NULL AFTER academic_year');
}

$resultColumns = $pdo->query("SHOW COLUMNS FROM exam_results")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('published_at', $resultColumns, true)) {
    $pdo->exec('ALTER TABLE exam_results ADD COLUMN published_at DATETIME NULL AFTER result_date');
}

echo "Parent academic visibility migration completed.\n";
