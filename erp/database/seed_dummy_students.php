<?php

declare(strict_types=1);

use core\Database;

$isCli = PHP_SAPI === 'cli';

if ($isCli) {
    $config = require dirname(__DIR__) . '/bootstrap.php';
    $pdo = Database::connection($config['db']);
} else {
    require_once dirname(__DIR__) . '/admin/bootstrap.php';
    require_admin_login();
    $user = admin_user();
    if (function_exists('fetch_user_roles')) {
        $roles = fetch_user_roles($pdo, (int) ($user['id'] ?? 0), (string) ($user['role'] ?? ''));
        if (!array_intersect(['owner', 'admin'], $roles)) {
            http_response_code(403);
            exit('Forbidden');
        }
    }
    header('Content-Type: text/plain; charset=utf-8');
}

$dummyStudents = [
    ['admission_no' => 'DEMO-2026-001', 'first_name' => 'Aarav', 'last_name' => 'Sharma', 'gender' => 'Male', 'dob' => '2019-04-12', 'blood_group' => 'O+', 'phone' => '9876500001', 'email' => 'aarav.demo@siba.local', 'address' => '12 MG Road, Kolkata', 'class_name' => '1', 'section_name' => 'A', 'guardian_name' => 'Rajesh Sharma', 'relation_type' => 'Father'],
    ['admission_no' => 'DEMO-2026-002', 'first_name' => 'Ananya', 'last_name' => 'Das', 'gender' => 'Female', 'dob' => '2018-07-23', 'blood_group' => 'A+', 'phone' => '9876500002', 'email' => 'ananya.demo@siba.local', 'address' => '45 Park Street, Kolkata', 'class_name' => '2', 'section_name' => 'A', 'guardian_name' => 'Subrata Das', 'relation_type' => 'Father'],
    ['admission_no' => 'DEMO-2026-003', 'first_name' => 'Vivaan', 'last_name' => 'Roy', 'gender' => 'Male', 'dob' => '2017-01-15', 'blood_group' => 'B+', 'phone' => '9876500003', 'email' => 'vivaan.demo@siba.local', 'address' => '8 Salt Lake Sector 2, Kolkata', 'class_name' => '3', 'section_name' => 'B', 'guardian_name' => 'Mitali Roy', 'relation_type' => 'Mother'],
    ['admission_no' => 'DEMO-2026-004', 'first_name' => 'Diya', 'last_name' => 'Sen', 'gender' => 'Female', 'dob' => '2016-09-05', 'blood_group' => 'AB+', 'phone' => '9876500004', 'email' => 'diya.demo@siba.local', 'address' => '22 Ballygunge Place, Kolkata', 'class_name' => '4', 'section_name' => 'A', 'guardian_name' => 'Arindam Sen', 'relation_type' => 'Father'],
    ['admission_no' => 'DEMO-2026-005', 'first_name' => 'Kabir', 'last_name' => 'Ghosh', 'gender' => 'Male', 'dob' => '2015-11-19', 'blood_group' => 'O+', 'phone' => '9876500005', 'email' => 'kabir.demo@siba.local', 'address' => '19 Behala Chowrasta, Kolkata', 'class_name' => '5', 'section_name' => 'B', 'guardian_name' => 'Suman Ghosh', 'relation_type' => 'Father'],
    ['admission_no' => 'DEMO-2026-006', 'first_name' => 'Meera', 'last_name' => 'Banerjee', 'gender' => 'Female', 'dob' => '2014-03-28', 'blood_group' => 'A-', 'phone' => '9876500006', 'email' => 'meera.demo@siba.local', 'address' => '7 Gariahat Road, Kolkata', 'class_name' => '6', 'section_name' => 'A', 'guardian_name' => 'Anindita Banerjee', 'relation_type' => 'Mother'],
    ['admission_no' => 'DEMO-2026-007', 'first_name' => 'Rohan', 'last_name' => 'Mukherjee', 'gender' => 'Male', 'dob' => '2013-06-10', 'blood_group' => 'B+', 'phone' => '9876500007', 'email' => 'rohan.demo@siba.local', 'address' => '31 New Town Action Area 1, Kolkata', 'class_name' => '7', 'section_name' => 'C', 'guardian_name' => 'Debashis Mukherjee', 'relation_type' => 'Father'],
    ['admission_no' => 'DEMO-2026-008', 'first_name' => 'Ishita', 'last_name' => 'Chatterjee', 'gender' => 'Female', 'dob' => '2012-08-14', 'blood_group' => 'O-', 'phone' => '9876500008', 'email' => 'ishita.demo@siba.local', 'address' => '54 Dum Dum Road, Kolkata', 'class_name' => '8', 'section_name' => 'B', 'guardian_name' => 'Pradip Chatterjee', 'relation_type' => 'Father'],
    ['admission_no' => 'DEMO-2026-009', 'first_name' => 'Aditya', 'last_name' => 'Mondal', 'gender' => 'Male', 'dob' => '2011-12-02', 'blood_group' => 'A+', 'phone' => '9876500009', 'email' => 'aditya.demo@siba.local', 'address' => '16 Jadavpur Station Road, Kolkata', 'class_name' => '9', 'section_name' => 'A', 'guardian_name' => 'Tapas Mondal', 'relation_type' => 'Father'],
    ['admission_no' => 'DEMO-2026-010', 'first_name' => 'Saanvi', 'last_name' => 'Dutta', 'gender' => 'Female', 'dob' => '2010-05-27', 'blood_group' => 'B-', 'phone' => '9876500010', 'email' => 'saanvi.demo@siba.local', 'address' => '90 Tollygunge Circular Road, Kolkata', 'class_name' => '10', 'section_name' => 'A', 'guardian_name' => 'Ritu Dutta', 'relation_type' => 'Mother'],
];

$sessionLabel = '2026-2027';

$findStudentStmt = $pdo->prepare('SELECT id FROM students WHERE admission_no = :admission_no LIMIT 1');
$insertStudentStmt = $pdo->prepare(
    'INSERT INTO students (admission_no, first_name, last_name, gender, dob, blood_group, phone, email, address, created_at)
     VALUES (:admission_no, :first_name, :last_name, :gender, :dob, :blood_group, :phone, :email, :address, NOW())'
);
$checkEnrollmentStmt = $pdo->prepare(
    'SELECT id FROM student_enrollments WHERE student_id = :student_id AND is_current = 1 LIMIT 1'
);
$insertEnrollmentStmt = $pdo->prepare(
    'INSERT INTO student_enrollments (student_id, class_name, section_name, session_label, status, is_current, created_at)
     VALUES (:student_id, :class_name, :section_name, :session_label, \'active\', 1, NOW())'
);
$checkGuardianStmt = $pdo->prepare('SELECT id FROM guardians WHERE student_id = :student_id LIMIT 1');
$insertGuardianStmt = $pdo->prepare(
    'INSERT INTO guardians (student_id, name, relation_type, phone, email, created_at)
     VALUES (:student_id, :name, :relation_type, :phone, :email, NOW())'
);

$inserted = 0;
$skipped = 0;

try {
    $pdo->beginTransaction();

    foreach ($dummyStudents as $row) {
        $findStudentStmt->execute(['admission_no' => $row['admission_no']]);
        $existingId = $findStudentStmt->fetchColumn();

        if ($existingId !== false) {
            $studentId = (int) $existingId;
            $skipped++;
        } else {
            $insertStudentStmt->execute([
                'admission_no' => $row['admission_no'],
                'first_name' => $row['first_name'],
                'last_name' => $row['last_name'],
                'gender' => $row['gender'],
                'dob' => $row['dob'],
                'blood_group' => $row['blood_group'],
                'phone' => $row['phone'],
                'email' => $row['email'],
                'address' => $row['address'],
            ]);
            $studentId = (int) $pdo->lastInsertId();
            $inserted++;
        }

        $checkEnrollmentStmt->execute(['student_id' => $studentId]);
        if ($checkEnrollmentStmt->fetchColumn() === false) {
            $insertEnrollmentStmt->execute([
                'student_id' => $studentId,
                'class_name' => $row['class_name'],
                'section_name' => $row['section_name'],
                'session_label' => $sessionLabel,
            ]);
        }

        $checkGuardianStmt->execute(['student_id' => $studentId]);
        if ($checkGuardianStmt->fetchColumn() === false) {
            $insertGuardianStmt->execute([
                'student_id' => $studentId,
                'name' => $row['guardian_name'],
                'relation_type' => $row['relation_type'],
                'phone' => $row['phone'],
                'email' => $row['email'],
            ]);
        }
    }

    $pdo->commit();
    echo "Dummy students seed completed. Inserted: {$inserted}, Already existed: {$skipped}.\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (!$isCli) {
        http_response_code(500);
    }
    echo 'Failed to seed dummy students: ' . $e->getMessage() . "\n";
    exit(1);
}
