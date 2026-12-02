<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require_admin_login();

$user = admin_user();
$isSuperAdmin = ($user['role'] ?? '') === 'admin';
$isOwner = ($user['role'] ?? '') === 'owner';
$explicitModules = fetch_user_module_access($pdo, (int) $user['id']);
$userRoles = fetch_user_roles($pdo, (int) $user['id'], (string) ($user['role'] ?? 'admin'));
$menus = menu_for_roles($userRoles, $explicitModules);
$entityMap = entity_config();

$appId = (int) ($_GET['app_id'] ?? 0);
if (!$appId) {
    header("Location: applications-list.php");
    exit();
}

// ── Self-healing schema synchronization for student identification & dossier columns ──
try {
    $testCol = $pdo->query("SHOW COLUMNS FROM students LIKE 'registration_no'")->fetchColumn();
    if (!$testCol) {
        try { $pdo->exec("ALTER TABLE students ADD COLUMN student_id_code VARCHAR(50) NULL DEFAULT NULL AFTER admission_no"); } catch (\Throwable $e) {}
        try { $pdo->exec("ALTER TABLE students ADD COLUMN registration_no VARCHAR(50) NULL DEFAULT NULL AFTER student_id_code"); } catch (\Throwable $e) {}
        try { $pdo->exec("ALTER TABLE students ADD COLUMN roll_no VARCHAR(50) NULL DEFAULT NULL AFTER registration_no"); } catch (\Throwable $e) {}
        try { $pdo->exec("ALTER TABLE students ADD COLUMN deleted_at TIMESTAMP NULL DEFAULT NULL"); } catch (\Throwable $e) {}
    }
} catch (\Throwable $e) {}

try {
    $testColEnr = $pdo->query("SHOW COLUMNS FROM student_enrollments LIKE 'section_name'")->fetchColumn();
    if (!$testColEnr) {
        try { $pdo->exec("ALTER TABLE student_enrollments ADD COLUMN section_name VARCHAR(50) NULL DEFAULT NULL AFTER class_name"); } catch (\Throwable $e) {}
        try { $pdo->exec("ALTER TABLE student_enrollments ADD COLUMN roll_no VARCHAR(50) NULL DEFAULT NULL AFTER section_name"); } catch (\Throwable $e) {}
    }
} catch (\Throwable $e) {}

try {
    $testColApp = $pdo->query("SHOW COLUMNS FROM applications LIKE 'student_id_code'")->fetchColumn();
    if (!$testColApp) {
        try { $pdo->exec("ALTER TABLE applications ADD COLUMN section_name VARCHAR(50) NULL DEFAULT NULL AFTER class_sought"); } catch (\Throwable $e) {}
        try { $pdo->exec("ALTER TABLE applications ADD COLUMN student_id_code VARCHAR(50) NULL DEFAULT NULL AFTER section_name"); } catch (\Throwable $e) {}
        try { $pdo->exec("ALTER TABLE applications ADD COLUMN registration_no VARCHAR(50) NULL DEFAULT NULL AFTER student_id_code"); } catch (\Throwable $e) {}
        try { $pdo->exec("ALTER TABLE applications ADD COLUMN roll_no VARCHAR(50) NULL DEFAULT NULL AFTER registration_no"); } catch (\Throwable $e) {}
        try { $pdo->exec("ALTER TABLE applications ADD COLUMN deleted_at TIMESTAMP NULL DEFAULT NULL"); } catch (\Throwable $e) {}
    }
} catch (\Throwable $e) {}

$stCols = [];
try { $stCols = $pdo->query("SHOW COLUMNS FROM students")->fetchAll(PDO::FETCH_COLUMN); } catch (\Throwable $e) {}
$hasStCode = in_array('student_id_code', $stCols, true);
$hasStReg = in_array('registration_no', $stCols, true);
$hasStRoll = in_array('roll_no', $stCols, true);

$enrCols = [];
try { $enrCols = $pdo->query("SHOW COLUMNS FROM student_enrollments")->fetchAll(PDO::FETCH_COLUMN); } catch (\Throwable $e) {}
$hasEnrSec = in_array('section_name', $enrCols, true);
$hasEnrRoll = in_array('roll_no', $enrCols, true);

$appCols = [];
try { $appCols = $pdo->query("SHOW COLUMNS FROM applications")->fetchAll(PDO::FETCH_COLUMN); } catch (\Throwable $e) {}
$hasAppDel = in_array('deleted_at', $appCols, true);

$colStCode = $hasStCode ? "s.student_id_code AS student_code" : "NULL AS student_code";
$colStReg = $hasStReg ? "s.registration_no AS st_reg_no" : "NULL AS st_reg_no";
$colStRoll = $hasStRoll ? "s.roll_no AS st_roll_no" : "NULL AS st_roll_no";
$colEnrSec = $hasEnrSec ? "se.section_name AS enr_section" : "NULL AS enr_section";
$colEnrRoll = $hasEnrRoll ? "se.roll_no AS enr_roll_no" : "NULL AS enr_roll_no";
$whereDel = $hasAppDel ? "AND a.deleted_at IS NULL" : "";

$stmt = $pdo->prepare("
    SELECT a.*, 
           p.name AS parent_name, p.email AS parent_email, p.phone AS parent_phone,
           {$colStCode}, {$colStReg}, {$colStRoll},
           {$colEnrSec}, {$colEnrRoll}
    FROM applications a 
    LEFT JOIN parents p ON p.id = a.parent_id 
    LEFT JOIN students s ON s.id = a.student_id
    LEFT JOIN student_enrollments se ON se.student_id = a.student_id AND se.is_current = 1
    WHERE a.id = :id {$whereDel}
");
$stmt->execute(['id' => $appId]);
$app = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$app) {
    header("Location: applications-list.php");
    exit();
}

$sectionVal = !empty($app['section_name']) ? $app['section_name'] : ($app['enr_section'] ?? '');
$studentIdCodeVal = !empty($app['student_id_code']) ? $app['student_id_code'] : ($app['student_code'] ?? '');
$regNoVal = !empty($app['registration_no']) ? $app['registration_no'] : ($app['st_reg_no'] ?? '');
$rollNoVal = !empty($app['roll_no']) ? $app['roll_no'] : (!empty($app['enr_roll_no']) ? $app['enr_roll_no'] : ($app['st_roll_no'] ?? ''));

$success = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_application']) && !verify_csrf()) {
    $error = 'Your form session expired. Please reload the page and try again.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_application']) && verify_csrf()) {
    $uploadDir = __DIR__ . '/../../uploads/docs/';
    $allowed = ['image/jpeg', 'image/png', 'image/jpg', 'application/pdf'];

    $oldStatus        = (string) ($app['status'] ?? '');
    $oldPaymentStatus = (string) ($app['payment_status'] ?? '');

    $postedStatus = trim((string) ($_POST['status'] ?? $oldStatus));
    $testResult = trim((string) ($_POST['entrance_test_result'] ?? ($app['entrance_test_result'] ?? 'not_recorded')));
    $testDate = trim((string) ($_POST['entrance_test_date'] ?? ($app['entrance_test_date'] ?? '')));
    $testScore = trim((string) ($_POST['entrance_test_score'] ?? ($app['entrance_test_score'] ?? '')));
    $decisionNote = trim((string) ($_POST['decision_note'] ?? ''));
    $oldTestResult = (string) ($app['entrance_test_result'] ?? 'not_recorded');
    $oldTestDate = (string) ($app['entrance_test_date'] ?? '');
    $oldTestScore = (string) ($app['entrance_test_score'] ?? '');

    if (!in_array($postedStatus, ['Application started', 'Under review', 'Admitted', 'Rejected'], true)) {
        $error = 'Choose a valid application status.';
    } elseif (!in_array($testResult, ['not_recorded', 'passed', 'failed'], true)) {
        $error = 'Choose a valid entrance test result.';
    } elseif (
        $testDate !== ''
        && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $testDate)
            || !checkdate((int) substr($testDate, 5, 2), (int) substr($testDate, 8, 2), (int) substr($testDate, 0, 4)))
    ) {
        $error = 'Enter a valid entrance test date.';
    } elseif ($testScore !== '' && (!is_numeric($testScore) || (float) $testScore < 0 || (float) $testScore > 100)) {
        $error = 'Entrance test score must be between 0 and 100.';
    } elseif (strlen($decisionNote) > 2000) {
        $error = 'Decision notes must be 2000 characters or fewer.';
    } elseif (
        $postedStatus === 'Admitted'
        && ($oldStatus !== 'Admitted' || empty($app['student_id']))
        && $testResult !== 'passed'
    ) {
        $error = 'Record a passing entrance test result before admitting this applicant.';
    }

    $fields = [
        'student_name', 'dob', 'gender', 'religion', 'blood_group', 'aadhaar_no',
        'caste', 'disability', 'disability_details', 'previous_school', 'previous_class', 'class_sought',
        'section_name', 'student_id_code', 'registration_no', 'roll_no',
        'father_name', 'father_occupation', 'father_aadhaar_no', 'mother_name', 'mother_occupation',
        'mother_aadhaar_no', 'guardian_name', 'guardian_occupation', 'family_annual_income',
        'father_voter_no', 'mother_voter_no',
        'address_line1', 'address_line2', 'post_office', 'police_station', 'district',
        'village_city', 'pin', 'state', 'country',
        'contact_no', 'email',
        'status', 'payment_method', 'payment_status', 'admission_no',
        'entrance_test_result', 'entrance_test_date', 'entrance_test_score',
    ];

    $updates = [];
    $params = [];
    foreach ($fields as $f) {
        if (isset($_POST[$f])) {
            $updates[] = "$f = :$f";
            $value = trim((string) $_POST[$f]);
            $params[":$f"] = in_array($f, ['entrance_test_date', 'entrance_test_score'], true) && $value === ''
                ? null
                : $value;
        }
    }

    $fileFields = [
        'aadhaar', 'birth_cert', 'leaving_cert', 'prev_marksheet', 'photo', 'caste_cert',
        'father_photo', 'mother_photo', 'father_aadhaar', 'mother_aadhaar',
        'father_voter', 'mother_voter', 'disability_cert', 'guardian_signature',
    ];
    foreach ($fileFields as $ff) {
        if (isset($_FILES[$ff]) && $_FILES[$ff]['error'] === UPLOAD_ERR_OK && in_array($_FILES[$ff]['type'], $allowed)) {
            $newFile = time() . '_' . substr($ff, 0, 3) . '_' . basename($_FILES[$ff]['name']);
            move_uploaded_file($_FILES[$ff]['tmp_name'], $uploadDir . $newFile);
            $updates[] = "$ff = :$ff";
            $params[":$ff"] = $newFile;
        }
    }

    if (!empty($updates) && $error === '') {
        try {
        $pdo->beginTransaction();
        $params[':id'] = $appId;
        $sql = "UPDATE applications SET " . implode(', ', $updates) . " WHERE id = :id";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $stmt = $pdo->prepare("SELECT a.*, p.name AS parent_name, p.email AS parent_email, p.phone AS parent_phone FROM applications a LEFT JOIN parents p ON p.id = a.parent_id WHERE a.id = :id AND a.deleted_at IS NULL");
        $stmt->execute(['id' => $appId]);
        $app = $stmt->fetch(PDO::FETCH_ASSOC);

        $postedStatus  = trim((string) ($_POST['status'] ?? ''));
        $sectionName   = trim((string) ($_POST['section_name'] ?? ''));
        $studentIdCode = trim((string) ($_POST['student_id_code'] ?? ''));
        $regNo         = trim((string) ($_POST['registration_no'] ?? ''));
        $rollNo        = trim((string) ($_POST['roll_no'] ?? ''));
        $admissionNo   = trim((string) ($_POST['admission_no'] ?? ''));
        $classSought   = trim((string) ($_POST['class_sought'] ?? ($app['class_sought'] ?? '')));

        if ($postedStatus === 'Admitted' && empty($app['student_id'])) {
            try {
                $appLock = $pdo->prepare('SELECT student_id FROM applications WHERE id = :id FOR UPDATE');
                $appLock->execute(['id' => $appId]);
                $lockedStudentId = $appLock->fetchColumn();
                $sessionLock = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'academic_year' LIMIT 1 FOR UPDATE");
                $sessionLock->execute();
                $sessionLabel = $sessionLock->fetchColumn() ?: date('Y') . '-' . (date('y') + 1);
                if ($lockedStudentId) {
                    $studentId = (int) $lockedStudentId;
                    $app['student_id'] = $studentId;
                    $enrollmentCheck = $pdo->prepare(
                        'SELECT id FROM student_enrollments WHERE student_id = :student_id AND is_current = 1 LIMIT 1'
                    );
                    $enrollmentCheck->execute(['student_id' => $studentId]);
                    if (!$enrollmentCheck->fetchColumn()) {
                        $pdo->prepare("INSERT INTO student_enrollments (student_id, class_name, section_name, roll_no, session_label, status, is_current) VALUES (:student_id, :class_name, :section_name, :roll_no, :session_label, 'active', 1)")
                            ->execute([
                                'student_id' => $studentId,
                                'class_name' => $classSought,
                                'section_name' => $sectionName,
                                'roll_no' => $rollNo,
                                'session_label' => $sessionLabel,
                            ]);
                    }
                } else {
            $nameParts = explode(' ', trim($app['student_name']), 2);
            $firstName = $nameParts[0];
            $lastName = $nameParts[1] ?? '';

            $maxAdm = (int) $pdo->query("SELECT MAX(CAST(SUBSTRING(admission_no, 4) AS UNSIGNED)) FROM students WHERE admission_no LIKE 'ADM%'")->fetchColumn();
            if ($maxAdm <= 0) {
                $maxAdm = (int) $pdo->query("SELECT COUNT(*) FROM students")->fetchColumn();
            }
            $generatedAdmNo = sprintf("ADM%04d", $maxAdm + 1);

            if (empty($admissionNo)) {
                $admissionNo = $generatedAdmNo;
            } else {
                $checkAdm = $pdo->prepare("SELECT id FROM students WHERE admission_no = :ano LIMIT 1");
                $checkAdm->execute(['ano' => $admissionNo]);
                if ($checkAdm->fetchColumn()) {
                    $admissionNo = $generatedAdmNo;
                }
            }
            if (empty($studentIdCode)) {
                $studentIdCode = sprintf("STU-%s-%05d", date('Y'), $maxAdm + 1);
            }

            $addrParts = array_filter([$app['address_line1'], $app['address_line2'], $app['village_city'] ?? $app['district'], $app['state'], $app['pin']]);
            $addr = implode(', ', $addrParts);

            $insStmt = $pdo->prepare("INSERT INTO students (admission_no, student_id_code, registration_no, roll_no, first_name, last_name, gender, dob, blood_group, phone, email, address, created_at) VALUES (:admission_no, :student_id_code, :registration_no, :roll_no, :first_name, :last_name, :gender, :dob, :blood_group, :phone, :email, :address, NOW())");
            $insStmt->execute([
                'admission_no' => $admissionNo,
                'student_id_code' => $studentIdCode,
                'registration_no' => $regNo,
                'roll_no' => $rollNo,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'gender' => $app['gender'],
                'dob' => $app['dob'],
                'blood_group' => $app['blood_group'],
                'phone' => $app['contact_no'],
                'email' => $app['email'],
                'address' => $addr,
            ]);
            $studentId = (int) $pdo->lastInsertId();

            $enrollStmt = $pdo->prepare("INSERT INTO student_enrollments (student_id, class_name, section_name, roll_no, session_label, status, is_current) VALUES (:student_id, :class_name, :section_name, :roll_no, :session_label, 'active', 1)");
            $enrollStmt->execute([
                'student_id' => $studentId,
                'class_name' => $classSought,
                'section_name' => $sectionName,
                'roll_no' => $rollNo,
                'session_label' => $sessionLabel,
            ]);

            $pdo->prepare("UPDATE applications SET student_id = :sid, admission_no = :ano, student_id_code = :scode, registration_no = :regno, roll_no = :roll, section_name = :sec WHERE id = :id")
                ->execute([
                    'sid' => $studentId,
                    'ano' => $admissionNo,
                    'scode' => $studentIdCode,
                    'regno' => $regNo,
                    'roll' => $rollNo,
                    'sec' => $sectionName,
                    'id' => $appId
                ]);
                }
            } catch (Throwable $conversionError) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = 'Admission conversion failed: ' . $conversionError->getMessage();
            }
        } elseif (!empty($app['student_id'])) {
            $studentId = (int) $app['student_id'];

            // Sync students table
            $stUpdates = [];
            $stParams = [':sid' => $studentId];
            if (isset($_POST['student_id_code'])) {
                $stUpdates[] = "student_id_code = :student_id_code";
                $stParams[':student_id_code'] = $studentIdCode;
            }
            if (isset($_POST['registration_no'])) {
                $stUpdates[] = "registration_no = :registration_no";
                $stParams[':registration_no'] = $regNo;
            }
            if (isset($_POST['roll_no'])) {
                $stUpdates[] = "roll_no = :roll_no";
                $stParams[':roll_no'] = $rollNo;
            }
            if (!empty($admissionNo)) {
                $stUpdates[] = "admission_no = :admission_no";
                $stParams[':admission_no'] = $admissionNo;
            }
            if (!empty($stUpdates)) {
                $pdo->prepare("UPDATE students SET " . implode(', ', $stUpdates) . " WHERE id = :sid")->execute($stParams);
            }

            // Sync student_enrollments table
            $checkEnr = $pdo->prepare("SELECT id FROM student_enrollments WHERE student_id = :sid AND is_current = 1 LIMIT 1");
            $checkEnr->execute(['sid' => $studentId]);
            if ($checkEnr->fetchColumn()) {
                $pdo->prepare("UPDATE student_enrollments SET section_name = :sec, roll_no = :roll, class_name = :cls WHERE student_id = :sid AND is_current = 1")
                    ->execute(['sec' => $sectionName, 'roll' => $rollNo, 'cls' => $classSought, 'sid' => $studentId]);
            } else {
                $sessionStmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'academic_year' LIMIT 1");
                $sessionStmt->execute();
                $sessionLabel = $sessionStmt->fetchColumn() ?: date('Y') . '-' . (date('y') + 1);

                $pdo->prepare("INSERT INTO student_enrollments (student_id, class_name, section_name, roll_no, session_label, status, is_current) VALUES (:sid, :cls, :sec, :roll, :sess, 'active', 1)")
                    ->execute([
                        'sid' => $studentId,
                        'cls' => $classSought,
                        'sec' => $sectionName,
                        'roll' => $rollNo,
                        'sess' => $sessionLabel,
                    ]);
            }
        }

        if ($error === '' && $postedStatus === 'Admitted') {
            $parentId = (int) ($app['parent_id'] ?? 0);
            $linkedStudentId = (int) ($studentId ?? 0);
            if ($parentId <= 0 || $linkedStudentId <= 0) {
                throw new RuntimeException('An admitted application must have a parent and student record.');
            }

            $pdo->prepare(
                "INSERT INTO parent_student_links (parent_id, student_id, status)
                 VALUES (:parent_id, :student_id, 'active')
                 ON DUPLICATE KEY UPDATE status = 'active', revoked_at = NULL"
            )->execute([
                'parent_id' => $parentId,
                'student_id' => $linkedStudentId,
            ]);
        }

        if ($error === '' && $pdo->inTransaction()) {
            $decisionChanged = $oldStatus !== $postedStatus
                || $oldTestResult !== $testResult
                || $oldTestDate !== $testDate
                || $oldTestScore !== $testScore
                || $decisionNote !== '';
            if ($decisionChanged) {
                $pdo->prepare(
                    'INSERT INTO admission_decision_events
                        (application_id, actor_user_id, previous_status, new_status, entrance_test_result, entrance_test_date, entrance_test_score, notes)
                     VALUES (:application_id, :actor_user_id, :previous_status, :new_status, :test_result, :test_date, :test_score, :notes)'
                )->execute([
                    'application_id' => $appId,
                    'actor_user_id' => (int) $user['id'],
                    'previous_status' => $oldStatus,
                    'new_status' => $postedStatus,
                    'test_result' => $testResult,
                    'test_date' => $testDate !== '' ? $testDate : null,
                    'test_score' => $testScore !== '' ? $testScore : null,
                    'notes' => $decisionNote !== '' ? $decisionNote : null,
                ]);
            }
            $pdo->commit();
        }

        if ($error !== '') {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
        } catch (Throwable $saveError) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Failed to save application: ' . $saveError->getMessage();
        }

        // Reload fresh application data including joined student and enrollment details
        $stmt = $pdo->prepare("
            SELECT a.*, 
                   p.name AS parent_name, p.email AS parent_email, p.phone AS parent_phone,
                   s.student_id_code AS student_code, s.registration_no AS st_reg_no, s.roll_no AS st_roll_no,
                   se.section_name AS enr_section, se.roll_no AS enr_roll_no
            FROM applications a 
            LEFT JOIN parents p ON p.id = a.parent_id 
            LEFT JOIN students s ON s.id = a.student_id
            LEFT JOIN student_enrollments se ON se.student_id = a.student_id AND se.is_current = 1
            WHERE a.id = :id AND a.deleted_at IS NULL
        ");
        $stmt->execute(['id' => $appId]);
        $app = $stmt->fetch(PDO::FETCH_ASSOC);

        $sectionVal = !empty($app['section_name']) ? $app['section_name'] : ($app['enr_section'] ?? '');
        $studentIdCodeVal = !empty($app['student_id_code']) ? $app['student_id_code'] : ($app['student_code'] ?? '');
        $regNoVal = !empty($app['registration_no']) ? $app['registration_no'] : ($app['st_reg_no'] ?? '');
        $rollNoVal = !empty($app['roll_no']) ? $app['roll_no'] : (!empty($app['enr_roll_no']) ? $app['enr_roll_no'] : ($app['st_roll_no'] ?? ''));

        $success = $error === '' ? 'Application updated successfully.' : '';
        $emailNotified = false;
        $notifyEmail = '';

        $newStatus = (string) ($_POST['status'] ?? $oldStatus);
        if ($error === '' && $newStatus !== $oldStatus && !empty($app['parent_email'])) {
            $parentEmail = $app['parent_email'];
            $studentName = $app['student_name'] ?? '';
            $appNo = $app['application_no'] ?? ('#' . $appId);
            $receiptUrl = 'https://sibapublicschool.com/parent/receipt.php?app_id=' . $appId . '&download=1';
            $loginUrl = 'https://sibapublicschool.com/parent/login.php';
            $subject = 'SIBA Public School – Application Status Update (' . $appNo . ')';
            $body = <<<HTML
<!doctype html>
<html>
<head><meta charset="utf-8"></head>
<body style="font-family:Arial,sans-serif;padding:20px;color:#333;">
    <h2>Application Status Update – SIBA Public School</h2>
    <p>Dear {$app['parent_name']},</p>
    <p>The status of the admission application for <strong>{$studentName}</strong> has been updated.</p>
    <table style="background:#f5f5f5;padding:15px;border-radius:8px;margin:15px 0;">
        <tr><td><strong>Application No:</strong></td><td>{$appNo}</td></tr>
        <tr><td><strong>Previous Status:</strong></td><td>{$oldStatus}</td></tr>
        <tr><td><strong>New Status:</strong></td><td><strong>{$newStatus}</strong></td></tr>
    </table>
    <p>You can view the full application details in your parent portal.</p>
    <p><a href="{$receiptUrl}" style="background:#1e293b;color:#fff;padding:10px 20px;border-radius:6px;text-decoration:none;">Download Application Receipt</a></p>
    <p><a href="{$loginUrl}">Log in to the Parent Portal</a></p>
    <p>Best regards,<br>SIBA Public School Administration</p>
</body>
</html>
HTML;
            $headers = "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\nFrom: noreply@sibapublicschool.com\r\n";
            try {
                $emailNotified = @mail($parentEmail, $subject, $body, $headers);
            } catch (\Throwable) {}
            $notifyEmail = $parentEmail;
        }

        $newPaymentStatus = (string) ($_POST['payment_status'] ?? $oldPaymentStatus);
        if ($newPaymentStatus !== $oldPaymentStatus && !empty($app['parent_email'])) {
            $parentEmail = $app['parent_email'];
            $studentName = $app['student_name'] ?? '';
            $appNo = $app['application_no'] ?? ('#' . $appId);
            $receiptUrl = 'https://sibapublicschool.com/parent/receipt.php?app_id=' . $appId . '&download=1';
            $loginUrl = 'https://sibapublicschool.com/parent/login.php';
            $subject = 'SIBA Public School – Payment Status Update (' . $appNo . ')';
            $body = <<<HTML
<!doctype html>
<html>
<head><meta charset="utf-8"></head>
<body style="font-family:Arial,sans-serif;padding:20px;color:#333;">
    <h2>Payment Status Update – SIBA Public School</h2>
    <p>Dear {$app['parent_name']},</p>
    <p>The payment status for the admission application of <strong>{$studentName}</strong> has been updated.</p>
    <table style="background:#f5f5f5;padding:15px;border-radius:8px;margin:15px 0;">
        <tr><td><strong>Application No:</strong></td><td>{$appNo}</td></tr>
        <tr><td><strong>Previous Payment Status:</strong></td><td>{$oldPaymentStatus}</td></tr>
        <tr><td><strong>New Payment Status:</strong></td><td><strong>{$newPaymentStatus}</strong></td></tr>
    </table>
    <p>You can view the full application details in your parent portal.</p>
    <p><a href="{$receiptUrl}" style="background:#1e293b;color:#fff;padding:10px 20px;border-radius:6px;text-decoration:none;">Download Application Receipt</a></p>
    <p><a href="{$loginUrl}">Log in to the Parent Portal</a></p>
    <p>Best regards,<br>SIBA Public School Administration</p>
</body>
</html>
HTML;
            $headers = "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\nFrom: noreply@sibapublicschool.com\r\n";
            try {
                $emailNotified = @mail($parentEmail, $subject, $body, $headers) || $emailNotified;
            } catch (\Throwable) {}
            $notifyEmail = $parentEmail;
        }

        if ($emailNotified && $notifyEmail) {
            $success .= ' An email notification has been sent to ' . htmlspecialchars($notifyEmail) . '.';
        }
    }
}

$decisionHistoryStmt = $pdo->prepare(
    'SELECT actor_user_id, previous_status, new_status, entrance_test_result, entrance_test_date, entrance_test_score, notes, created_at
     FROM admission_decision_events
     WHERE application_id = :application_id
     ORDER BY created_at DESC, id DESC
     LIMIT 20'
);
$decisionHistoryStmt->execute(['application_id' => $appId]);
$decisionHistory = $decisionHistoryStmt->fetchAll(PDO::FETCH_ASSOC);

$statusBadge = match ($app['status']) {
    'Application started' => '<span class="badge" style="background:#e2e8f0;color:#475569">Application started</span>',
    'Under review' => '<span class="badge" style="background:#fef3c7;color:#92400e">Under review</span>',
    'Admitted' => '<span class="badge" style="background:#d1fae5;color:#065f46">Admitted</span>',
    'Rejected' => '<span class="badge" style="background:#fee2e2;color:#991b1b">Rejected</span>',
    default => '<span class="badge">' . e($app['status']) . '</span>',
};

$payStatusBadge = ($app['payment_status'] ?? 'Pending') === 'Paid'
    ? '<span class="badge" style="background:#d1fae5;color:#065f46">Paid</span>'
    : '<span class="badge" style="background:#fef3c7;color:#92400e">Pending</span>';

$docs = [
    'aadhaar' => ['label' => 'Student Aadhaar Card', 'file' => $app['aadhaar'] ?? ''],
    'birth_cert' => ['label' => 'Student Birth Certificate', 'file' => $app['birth_cert'] ?? ''],
    'leaving_cert' => ['label' => 'Previous School TC/LC', 'file' => $app['leaving_cert'] ?? ''],
    'prev_marksheet' => ['label' => 'Previous Marksheet', 'file' => $app['prev_marksheet'] ?? ''],
    'photo' => ['label' => 'Student Photo', 'file' => $app['photo'] ?? ''],
    'caste_cert' => ['label' => 'Caste Certificate', 'file' => $app['caste_cert'] ?? ''],
    'father_photo' => ['label' => 'Father Photo', 'file' => $app['father_photo'] ?? ''],
    'mother_photo' => ['label' => 'Mother Photo', 'file' => $app['mother_photo'] ?? ''],
    'father_aadhaar' => ['label' => 'Father Aadhaar', 'file' => $app['father_aadhaar'] ?? ''],
    'mother_aadhaar' => ['label' => 'Mother Aadhaar', 'file' => $app['mother_aadhaar'] ?? ''],
    'father_voter' => ['label' => 'Father Voter Card', 'file' => $app['father_voter'] ?? ''],
    'mother_voter' => ['label' => 'Mother Voter Card', 'file' => $app['mother_voter'] ?? ''],
    'disability_cert' => ['label' => 'Disability Certificate', 'file' => $app['disability_cert'] ?? ''],
    'guardian_signature' => ['label' => 'Guardian Signature', 'file' => $app['guardian_signature'] ?? ''],
];

$stateList = ['Andhra Pradesh','Arunachal Pradesh','Assam','Bihar','Chhattisgarh','Goa','Gujarat','Haryana','Himachal Pradesh','Jharkhand','Karnataka','Kerala','Madhya Pradesh','Maharashtra','Manipur','Meghalaya','Mizoram','Nagaland','Odisha','Punjab','Rajasthan','Sikkim','Tamil Nadu','Telangana','Tripura','Uttar Pradesh','Uttarakhand','West Bengal','Andaman & Nicobar','Chandigarh','Dadra & Nagar Haveli','Daman & Diu','Delhi','Jammu & Kashmir','Ladakh','Lakshadweep','Puducherry'];
$classOptions = ['Pre Nursery', 'Nursery', 'Class 1', 'Class 2', 'Class 3', 'Class 4', 'Class 5', 'Class 6', 'Class 7', 'Class 8'];
$casteOptions = ['General', 'OBC', 'SC', 'ST', 'Other'];
$incomeOptions = ['Below 1 Lakh', '1-2 Lakhs', '2-5 Lakhs', '5-8 Lakhs', 'Above 8 Lakhs'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Edit Application <?= e($app['application_no'] ?? '#' . $appId) ?> – SIBA ERP</title>
    <link rel="stylesheet" href="../assets/vendor/bootstrap/bootstrap.min.css">
    <link rel="stylesheet" href="../assets/erp-ui.css?v=<?php echo filemtime(__DIR__ . '/../assets/erp-ui.css'); ?>">
    <style>
        .detail-grid { display:grid; grid-template-columns:1fr 1fr; gap:1.5rem; }
        .detail-grid .full-col { grid-column:1 / -1; }
        .detail-card { background:#fff; border:1px solid #e2e8f0; border-radius:10px; overflow:hidden; }
        .detail-card .head { background:#f8fafc; padding:.75rem 1.25rem; font-weight:700; font-size:.95rem; border-bottom:1px solid #e2e8f0; color:#1e293b; }
        .detail-card .head i { margin-right:.5rem; color:#64748b; }
        .detail-card .body { padding:1rem 1.25rem; }
        .field-row { display:flex; align-items:center; padding:.45rem 0; border-bottom:1px solid #f1f5f9; font-size:.875rem; gap:.75rem; }
        .field-row:last-child { border-bottom:none; }
        .field-row .lbl { width:35%; color:#64748b; flex-shrink:0; }
        .field-row .inp { width:65%; }
        .field-row input[type="text"], .field-row input[type="date"], .field-row input[type="tel"],
        .field-row input[type="email"], .field-row input[type="number"], .field-row select,
        .field-row textarea {
            width:100%; padding:.4rem .6rem; border:1px solid #cbd5e1; border-radius:6px; font-size:.85rem; box-sizing:border-box;
        }
        .field-row textarea { resize:vertical; }
        .doc-link { display:inline-block; padding:.2rem .6rem; background:#eaf4fb; color:#2563eb; border-radius:6px; font-size:.8rem; text-decoration:none; font-weight:600; }
        .doc-link:hover { background:#2563eb; color:#fff; }
        .photo-thumb { width:80px; height:80px; border-radius:50%; object-fit:cover; border:3px solid #e2e8f0; }
        .doc-card { background:#f9f9f9; border-radius:8px; padding:.75rem 1rem; text-align:center; }
        .doc-card .doc-label { font-size:.78rem; color:#64748b; margin-bottom:.3rem; font-weight:600; }
        .doc-card .doc-actions { display:flex; flex-direction:column; gap:.3rem; align-items:center; }
        @media (max-width:768px) { .detail-grid { grid-template-columns:1fr; } .field-row { flex-direction:column; align-items:stretch; } .field-row .lbl { width:100%; } .field-row .inp { width:100%; } }
    </style>
</head>
<body style="min-height:100vh;">
<div class="admin-layout">
    <?php $activePage = basename(__FILE__); include __DIR__ . '/_sidebar.php'; ?>

    <main class="admin-main stack" style="padding:1.5rem;">
        <section class="hero-banner" style="margin-bottom:1rem;">
            <div class="toolbar">
                <div class="stack" style="gap:.55rem">
                    <span class="eyebrow">Admissions</span>
                    <h1>Application <?= e($app['application_no'] ?? '#' . $appId) ?></h1>
                    <p>Submitted on <?= date('d M Y, h:i A', strtotime($app['applied_at'])) ?> &middot; <?= $statusBadge ?> &middot; Payment: <?= $payStatusBadge ?></p>
                </div>
                <div style="display:flex;gap:.75rem;">
                    <?php if (!empty($app['student_id'])): ?>
                        <a href="student-lifecycle.php?q=<?= urlencode($app['admission_no'] ?? '') ?>" target="_blank" class="btn btn-primary" style="display:inline-flex;align-items:center;gap:.4rem;">
                            <span>👤</span> View Student 360°
                        </a>
                    <?php endif; ?>
                    <a href="applications-list.php" class="btn btn-soft">Back to List</a>
                </div>
            </div>
        </section>

        <?php if ($success): ?>
            <div class="flash" style="background:#e8f5e9;border-color:#a5d6a7;color:#2e7d32;padding:.75rem 1rem;border-radius:6px;margin-bottom:1rem;"><?= $success ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="flash" style="background:#fdecea;border-color:#f3c8c5;color:#8f1c13;padding:.75rem 1rem;border-radius:6px;margin-bottom:1rem;"><?= $error ?></div>
        <?php endif; ?>

        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="save_application" value="1">
            <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">

            <div class="detail-grid">
                <!-- Student Info -->
                <div class="detail-card">
                    <div class="head">Student Information</div>
                    <div class="body">
                        <?php if ($app['photo']): ?>
                            <div style="text-align:center;margin-bottom:.75rem;">
                                <img src="../../uploads/docs/<?= rawurlencode($app['photo']) ?>" alt="Photo" class="photo-thumb">
                            </div>
                        <?php endif; ?>
                        <div class="field-row"><span class="lbl">Full Name *</span><span class="inp"><input type="text" name="student_name" required value="<?= e($app['student_name']) ?>"></span></div>
                        <div class="field-row"><span class="lbl">Date of Birth *</span><span class="inp"><input type="date" name="dob" required value="<?= e($app['dob']) ?>"></span></div>
                        <div class="field-row"><span class="lbl">Gender</span><span class="inp">
                            <select name="gender"><option value="">— Select —</option>
                                <?php foreach (['Male','Female','Other'] as $g): ?>
                                    <option value="<?= $g ?>" <?= ($app['gender'] ?? '') === $g ? 'selected' : '' ?>><?= $g ?></option>
                                <?php endforeach; ?>
                            </select>
                        </span></div>
                        <div class="field-row"><span class="lbl">Religion</span><span class="inp"><input type="text" name="religion" value="<?= e($app['religion'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Blood Group</span><span class="inp">
                            <select name="blood_group"><option value="">— Select —</option>
                                <?php foreach (['A+','A-','B+','B-','AB+','AB-','O+','O-'] as $bg): ?>
                                    <option value="<?= $bg ?>" <?= ($app['blood_group'] ?? '') === $bg ? 'selected' : '' ?>><?= $bg ?></option>
                                <?php endforeach; ?>
                            </select>
                        </span></div>
                        <div class="field-row"><span class="lbl">Aadhaar No.</span><span class="inp"><input type="text" name="aadhaar_no" maxlength="12" inputmode="numeric" pattern="[0-9]*" value="<?= e($app['aadhaar_no'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Caste</span><span class="inp">
                            <select name="caste"><option value="">— Select —</option>
                                <?php foreach ($casteOptions as $c): ?>
                                    <option value="<?= $c ?>" <?= ($app['caste'] ?? '') === $c ? 'selected' : '' ?>><?= $c ?></option>
                                <?php endforeach; ?>
                            </select>
                        </span></div>
                        <div class="field-row"><span class="lbl">Disability</span><span class="inp">
                            <select name="disability" onchange="document.getElementById('disDetails').style.display=this.value==='Yes'?'block':'none'">
                                <option value="">— Select —</option>
                                <option value="No" <?= ($app['disability'] ?? '') === 'No' ? 'selected' : '' ?>>No</option>
                                <option value="Yes" <?= ($app['disability'] ?? '') === 'Yes' ? 'selected' : '' ?>>Yes</option>
                            </select>
                        </span></div>
                        <div id="disDetails" style="display:<?= ($app['disability'] ?? '') === 'Yes' ? 'block' : 'none' ?>">
                            <div class="field-row"><span class="lbl">Disability Details</span><span class="inp"><textarea name="disability_details" rows="2"><?= e($app['disability_details'] ?? '') ?></textarea></span></div>
                        </div>
                        <div class="field-row"><span class="lbl">Previous School</span><span class="inp"><input type="text" name="previous_school" value="<?= e($app['previous_school'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Previous Class</span><span class="inp"><input type="text" name="previous_class" value="<?= e($app['previous_class'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Admission Class *</span><span class="inp">
                            <select name="class_sought" required>
                                <option value="">— Select —</option>
                                <?php foreach ($classOptions as $cl): ?>
                                    <option value="<?= $cl ?>" <?= ($app['class_sought'] ?? '') === $cl ? 'selected' : '' ?>><?= $cl ?></option>
                                <?php endforeach; ?>
                            </select>
                        </span></div>
                        <div class="field-row"><span class="lbl">Section</span><span class="inp"><input type="text" name="section_name" placeholder="e.g. A, B, C, Rose, Lotus" value="<?= e($sectionVal) ?>"></span></div>
                        <div class="field-row"><span class="lbl">Student Roll No</span><span class="inp"><input type="text" name="roll_no" placeholder="e.g. 01, 15, 24" value="<?= e($rollNoVal) ?>"></span></div>
                    </div>
                </div>

                <!-- Parent / Guardian -->
                <div class="detail-card">
                    <div class="head">Parent / Guardian</div>
                    <div class="body">
                        <div class="field-row"><span class="lbl">Father's Name *</span><span class="inp"><input type="text" name="father_name" required value="<?= e($app['father_name']) ?>"></span></div>
                        <div class="field-row"><span class="lbl">Father's Occupation</span><span class="inp"><input type="text" name="father_occupation" value="<?= e($app['father_occupation'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Father Aadhaar No</span><span class="inp"><input type="text" name="father_aadhaar_no" maxlength="12" inputmode="numeric" pattern="[0-9]*" value="<?= e($app['father_aadhaar_no'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Father Voter No</span><span class="inp"><input type="text" name="father_voter_no" value="<?= e($app['father_voter_no'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Mother's Name *</span><span class="inp"><input type="text" name="mother_name" required value="<?= e($app['mother_name']) ?>"></span></div>
                        <div class="field-row"><span class="lbl">Mother's Occupation</span><span class="inp"><input type="text" name="mother_occupation" value="<?= e($app['mother_occupation'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Mother Aadhaar No</span><span class="inp"><input type="text" name="mother_aadhaar_no" maxlength="12" inputmode="numeric" pattern="[0-9]*" value="<?= e($app['mother_aadhaar_no'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Mother Voter No</span><span class="inp"><input type="text" name="mother_voter_no" value="<?= e($app['mother_voter_no'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Guardian Name</span><span class="inp"><input type="text" name="guardian_name" value="<?= e($app['guardian_name'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Guardian Occupation</span><span class="inp"><input type="text" name="guardian_occupation" value="<?= e($app['guardian_occupation'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Annual Income</span><span class="inp">
                            <select name="family_annual_income"><option value="">— Select —</option>
                                <?php foreach ($incomeOptions as $inc): ?>
                                    <option value="<?= $inc ?>" <?= ($app['family_annual_income'] ?? '') === $inc ? 'selected' : '' ?>><?= $inc ?></option>
                                <?php endforeach; ?>
                            </select>
                        </span></div>
                    </div>
                </div>

                <!-- Address -->
                <div class="detail-card">
                    <div class="head">Address</div>
                    <div class="body">
                        <div class="field-row"><span class="lbl">Address Line 1</span><span class="inp"><input type="text" name="address_line1" value="<?= e($app['address_line1'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Address Line 2</span><span class="inp"><input type="text" name="address_line2" value="<?= e($app['address_line2'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Post Office</span><span class="inp"><input type="text" name="post_office" value="<?= e($app['post_office'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Police Station</span><span class="inp"><input type="text" name="police_station" value="<?= e($app['police_station'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">District</span><span class="inp"><input type="text" name="district" value="<?= e($app['district'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Village / City</span><span class="inp"><input type="text" name="village_city" value="<?= e($app['village_city'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">PIN Code</span><span class="inp"><input type="text" name="pin" maxlength="10" inputmode="numeric" pattern="[0-9]*" value="<?= e($app['pin'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">State</span><span class="inp">
                            <select name="state"><option value="">Select State</option>
                                <?php foreach ($stateList as $st): ?>
                                    <option value="<?= $st ?>" <?= ($app['state'] ?? '') === $st ? 'selected' : '' ?>><?= $st ?></option>
                                <?php endforeach; ?>
                            </select>
                        </span></div>
                        <div class="field-row"><span class="lbl">Country</span><span class="inp"><input type="text" name="country" value="<?= e($app['country'] ?? 'India') ?>"></span></div>
                    </div>
                </div>

                <!-- Parent Account & Status -->
                <div class="detail-card">
                    <div class="head">Enrollment, Account & Status</div>
                    <div class="body">
                        <div class="field-row"><span class="lbl">Student ID</span><span class="inp"><input type="text" name="student_id_code" placeholder="e.g. STU-2026-00044" value="<?= e($studentIdCodeVal) ?>"></span></div>
                        <div class="field-row"><span class="lbl">Student Registration No</span><span class="inp"><input type="text" name="registration_no" placeholder="e.g. REG-2026-9812" value="<?= e($regNoVal) ?>"></span></div>
                        <div class="field-row"><span class="lbl">Admission No</span><span class="inp"><input type="text" name="admission_no" placeholder="e.g. ADM0044" value="<?= e($app['admission_no'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Status</span><span class="inp">
                            <select name="status">
                                <?php foreach (['Application started','Under review','Admitted','Rejected'] as $s): ?>
                                    <option value="<?= $s ?>" <?= ($app['status'] ?? '') === $s ? 'selected' : '' ?>><?= $s ?></option>
                                <?php endforeach; ?>
                            </select>
                        </span></div>
                        <div class="field-row"><span class="lbl">Entrance Test Result</span><span class="inp">
                            <select name="entrance_test_result">
                                <?php foreach (['not_recorded' => 'Not recorded', 'passed' => 'Passed', 'failed' => 'Failed'] as $value => $label): ?>
                                    <option value="<?= e($value) ?>" <?= ($app['entrance_test_result'] ?? 'not_recorded') === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </span></div>
                        <div class="field-row"><span class="lbl">Test Date</span><span class="inp"><input type="date" name="entrance_test_date" value="<?= e($app['entrance_test_date'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Test Score (0–100)</span><span class="inp"><input type="number" name="entrance_test_score" min="0" max="100" step="0.01" value="<?= e($app['entrance_test_score'] ?? '') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Decision Note</span><span class="inp"><textarea name="decision_note" rows="2" maxlength="2000"></textarea></span></div>
                        <div class="field-row"><span class="lbl">Parent Name</span><span class="inp"><input type="text" value="<?= e($app['parent_name'] ?? '—') ?>" disabled style="background:#f1f5f9;"></span></div>
                        <div class="field-row"><span class="lbl">Phone</span><span class="inp"><input type="text" value="<?= e($app['parent_phone'] ?? '—') ?>" disabled style="background:#f1f5f9;"></span></div>
                        <div class="field-row"><span class="lbl">Email</span><span class="inp"><input type="text" value="<?= e($app['parent_email'] ?? '—') ?>" disabled style="background:#f1f5f9;"></span></div>
                        <div class="field-row"><span class="lbl">Payment Method</span><span class="inp"><input type="text" name="payment_method" value="<?= e($app['payment_method'] ?? 'Offline') ?>"></span></div>
                        <div class="field-row"><span class="lbl">Payment Status</span><span class="inp">
                            <select name="payment_status">
                                <option value="Pending" <?= ($app['payment_status'] ?? '') === 'Pending' ? 'selected' : '' ?>>Pending</option>
                                <option value="Paid" <?= ($app['payment_status'] ?? '') === 'Paid' ? 'selected' : '' ?>>Paid</option>
                            </select>
                        </span></div>
                        <div class="field-row"><span class="lbl">Applied On</span><span class="inp"><input type="text" value="<?= date('d M Y, h:i A', strtotime($app['applied_at'])) ?>" disabled style="background:#f1f5f9;"></span></div>
                        <?php if (!empty($app['student_id'])): ?>
                            <div class="field-row"><span class="lbl">Student 360° Dossier</span><span class="inp">
                                <a href="student-lifecycle.php?q=<?= urlencode($app['admission_no'] ?? '') ?>" target="_blank" class="btn btn-sm" style="background:#2563eb;color:#fff;text-decoration:none;display:inline-flex;align-items:center;gap:.35rem;padding:.3rem .75rem;border-radius:6px;font-weight:600;font-size:.8rem;">
                                    👤 Open 360° Dossier Popup
                                </a>
                            </span></div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Documents -->
                <div class="detail-card full-col">
                    <div class="head">Uploaded Documents</div>
                    <div class="body">
                        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:.75rem;">
                            <?php foreach ($docs as $col => $doc): ?>
                                <div class="doc-card">
                                    <div class="doc-label"><?= $doc['label'] ?></div>
                                    <div class="doc-actions">
                                        <?php if ($doc['file']): ?>
                                            <a href="../../uploads/docs/<?= rawurlencode($doc['file']) ?>" target="_blank" class="doc-link">View</a>
                                        <?php else: ?>
                                            <span style="color:#999;font-size:.8rem;">Not uploaded</span>
                                        <?php endif; ?>
                                        <input type="file" name="<?= $col ?>" accept="image/*,application/pdf" >
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <p style="font-size:.78rem;color:#94a3b8;margin-top:.5rem;">Upload a new file to replace the existing document. Leave blank to keep current.</p>
                    </div>
                </div>
            </div>

            <div style="margin-top:1.5rem;display:flex;gap:.75rem;justify-content:flex-end;">
                <a href="applications-list.php" class="btn btn-soft" style="padding:.75rem 1.5rem;">Cancel</a>
                <button type="submit" class="btn" style="padding:.75rem 2rem;">Save Changes</button>
            </div>
        </form>

        <section class="detail-card" style="margin-top:1.5rem;">
            <div class="head">Admission Decision History</div>
            <div class="body">
                <?php if ($decisionHistory === []): ?>
                    <p style="margin:0;color:#64748b;">No admission decisions have been recorded yet.</p>
                <?php else: ?>
                    <?php foreach ($decisionHistory as $event): ?>
                        <article style="padding:.7rem 0;border-bottom:1px solid #e2e8f0;">
                            <strong><?= e(date('d M Y, h:i A', strtotime($event['created_at']))) ?></strong>
                            <span> · User #<?= (int) $event['actor_user_id'] ?></span>
                            <div>Status: <?= e($event['previous_status'] ?? '—') ?> → <?= e($event['new_status']) ?></div>
                            <div>
                                Test: <?= e(ucfirst(str_replace('_', ' ', $event['entrance_test_result']))) ?>
                                <?php if (!empty($event['entrance_test_date'])): ?> · <?= e($event['entrance_test_date']) ?><?php endif; ?>
                                <?php if ($event['entrance_test_score'] !== null): ?> · Score <?= e((string) $event['entrance_test_score']) ?>/100<?php endif; ?>
                            </div>
                            <?php if (!empty($event['notes'])): ?>
                                <div><?= nl2br(e($event['notes'])) ?></div>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>
    </main>
</div>
<script src="../assets/erp.js?v=<?php echo filemtime(dirname(__DIR__) . '/assets/erp.js'); ?>"></script>
<?php include __DIR__ . '/_theme-js.php'; ?>
</body>
</html>
