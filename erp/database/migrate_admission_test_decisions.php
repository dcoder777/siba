<?php

declare(strict_types=1);

use core\Database;

$config = require dirname(__DIR__) . '/bootstrap.php';
$pdo = Database::connection($config['db']);

$applicationColumns = $pdo->query('SHOW COLUMNS FROM applications')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('entrance_test_result', $applicationColumns, true)) {
    $pdo->exec(
        "ALTER TABLE applications ADD COLUMN entrance_test_result ENUM('not_recorded','passed','failed') NOT NULL DEFAULT 'not_recorded' AFTER status"
    );
}
if (!in_array('entrance_test_date', $applicationColumns, true)) {
    $pdo->exec('ALTER TABLE applications ADD COLUMN entrance_test_date DATE NULL AFTER entrance_test_result');
}
if (!in_array('entrance_test_score', $applicationColumns, true)) {
    $pdo->exec('ALTER TABLE applications ADD COLUMN entrance_test_score DECIMAL(5,2) NULL AFTER entrance_test_date');
}

$pdo->exec(
    "CREATE TABLE IF NOT EXISTS admission_decision_events (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        application_id BIGINT UNSIGNED NOT NULL,
        actor_user_id INT NOT NULL,
        previous_status VARCHAR(50) NULL,
        new_status VARCHAR(50) NOT NULL,
        entrance_test_result ENUM('not_recorded','passed','failed') NOT NULL,
        entrance_test_date DATE NULL,
        entrance_test_score DECIMAL(5,2) NULL,
        notes TEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_admission_decision_application (application_id, created_at),
        KEY idx_admission_decision_actor (actor_user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

echo "Admission test decision migration completed.\n";
