<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../includes/application_fee.php';
require_admin_login();
ensure_application_payment_amount_column($pdo);

$user = admin_user();
$isSuperAdmin = ($user['role'] ?? '') === 'admin';
$isOwner = ($user['role'] ?? '') === 'owner';
$explicitModules = fetch_user_module_access($pdo, (int) $user['id']);
$userRoles = fetch_user_roles($pdo, (int) $user['id'], (string) ($user['role'] ?? 'admin'));
$menus = menu_for_roles($userRoles, $explicitModules);
$entityMap = entity_config();
$error = '';
$errors = [];
$success = '';
$generatedPhone = '';
$generatedPassword = '';
$generatedAppNo = '';
$generatedAppId = 0;
$parentLoginUrl = 'https://sibapublicschool.com/parent/login.php';

$classOptions = ['Pre Nursery', 'Nursery', 'Class 1', 'Class 2', 'Class 3', 'Class 4', 'Class 5', 'Class 6', 'Class 7', 'Class 8'];
$genderOptions = ['Male', 'Female', 'Other'];
$bloodGroupOptions = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
$incomeOptions = ['Below 1 Lakh', '1 - 2.5 Lakhs', '2.5 - 5 Lakhs', '5 - 10 Lakhs', 'Above 10 Lakhs'];
$casteOptions = ['General', 'OBC', 'SC', 'ST', 'Other'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $parentName = trim((string) ($_POST['parent_name'] ?? ''));
    $parentEmail = trim((string) ($_POST['parent_email'] ?? ''));
    $parentPhone = preg_replace('/\D/', '', $_POST['parent_phone'] ?? '');
    $parentPassword = trim((string) ($_POST['parent_password'] ?? ''));

    $studentName = trim((string) ($_POST['student_name'] ?? ''));
    $middleName = trim((string) ($_POST['middle_name'] ?? ''));
    $lastName = trim((string) ($_POST['last_name'] ?? ''));
    $classSought = trim((string) ($_POST['class_sought'] ?? ''));
    $dob = trim((string) ($_POST['dob'] ?? ''));
    $gender = trim((string) ($_POST['gender'] ?? ''));
    $bloodGroup = trim((string) ($_POST['blood_group'] ?? ''));
    $religion = trim((string) ($_POST['religion'] ?? ''));
    $aadhaarNo = trim((string) ($_POST['aadhaar_no'] ?? ''));
    $caste = trim((string) ($_POST['caste'] ?? ''));
    $disability = trim((string) ($_POST['disability'] ?? ''));
    $disabilityDetails = trim((string) ($_POST['disability_details'] ?? ''));
    $previousSchool = trim((string) ($_POST['previous_school'] ?? ''));
    $previousClass = trim((string) ($_POST['previous_class'] ?? ''));
    $fatherName = trim((string) ($_POST['father_name'] ?? ''));
    $fatherOccupation = trim((string) ($_POST['father_occupation'] ?? ''));
    $motherName = trim((string) ($_POST['mother_name'] ?? ''));
    $motherOccupation = trim((string) ($_POST['mother_occupation'] ?? ''));
    $guardianName = trim((string) ($_POST['guardian_name'] ?? ''));
    $guardianOccupation = trim((string) ($_POST['guardian_occupation'] ?? ''));
    $familyIncome = trim((string) ($_POST['family_annual_income'] ?? ''));
    $fatherAadhaarNo = trim((string) ($_POST['father_aadhaar_no'] ?? ''));
    $motherAadhaarNo = trim((string) ($_POST['mother_aadhaar_no'] ?? ''));
    $fatherVoterNo = trim((string) ($_POST['father_voter_no'] ?? ''));
    $motherVoterNo = trim((string) ($_POST['mother_voter_no'] ?? ''));
    $addressLine1 = trim((string) ($_POST['address_line1'] ?? ''));
    $addressLine2 = trim((string) ($_POST['address_line2'] ?? ''));
    $postOffice = trim((string) ($_POST['post_office'] ?? ''));
    $policeStation = trim((string) ($_POST['police_station'] ?? ''));
    $district = trim((string) ($_POST['district'] ?? ''));
    $villageCity = trim((string) ($_POST['village_city'] ?? ''));
    $pin = trim((string) ($_POST['pin'] ?? ''));
    $state = trim((string) ($_POST['state'] ?? ''));
    $country = trim((string) ($_POST['country'] ?? 'India'));
    $paymentMethod = trim((string) ($_POST['payment_method'] ?? 'Offline'));

    $errors = [];
    if ($parentName === '') $errors['parent_name'] = 'Parent name is required.';
    if ($parentEmail !== '' && !filter_var($parentEmail, FILTER_VALIDATE_EMAIL)) $errors['parent_email'] = 'Please enter a valid email address.';
    if (strlen($parentPhone) !== 10) $errors['parent_phone'] = 'Parent phone must be exactly 10 digits.';
    if ($studentName === '') $errors['student_name'] = 'Student name is required.';
    if ($classSought === '' || !in_array($classSought, $classOptions, true)) $errors['class_sought'] = 'A valid class must be selected.';
    if ($dob === '') $errors['dob'] = 'Date of birth is required.';
    if ($fatherName === '') $errors['father_name'] = 'Father name is required.';
    if ($motherName === '') $errors['mother_name'] = 'Mother name is required.';

    if (empty($errors)) {
        if ($parentPassword === '') {
            $parentPassword = substr(bin2hex(random_bytes(4)), 0, 8);
        }
        $passwordHash = password_hash($parentPassword, PASSWORD_DEFAULT);

        try {
            // Auto-migrate new columns (DDL implicitly commits; run outside the transaction)
            $migrations = [
                "ALTER TABLE applications ADD COLUMN father_aadhaar_no VARCHAR(20) AFTER father_name",
                "ALTER TABLE applications ADD COLUMN mother_aadhaar_no VARCHAR(20) AFTER mother_name",
                "ALTER TABLE applications ADD COLUMN father_voter_no VARCHAR(30) AFTER father_occupation",
                "ALTER TABLE applications ADD COLUMN mother_voter_no VARCHAR(30) AFTER mother_occupation",
            ];
            foreach ($migrations as $mig) {
                try { $pdo->exec($mig); } catch (\Throwable $e) {}
            }

            $pdo->beginTransaction();

            // Find existing parent by phone — reuse if found (allows multiple applications per parent)
            $check = $pdo->prepare("SELECT id, user_id, name, email, phone FROM parents WHERE phone = :phone LIMIT 1");
            $check->execute(['phone' => $parentPhone]);
            $existingParent = $check->fetch();

            if ($existingParent) {
                // Reuse existing parent
                $parentId = (int) $existingParent['id'];
                $userId = (int) $existingParent['user_id'];
            } else {
                // Create new parent + user
                if ($parentEmail === '') {
                    $parentEmail = $parentPhone . '@sibapublicschool.com';
                }

                $stmt = $pdo->prepare("INSERT INTO parents (name, email, phone, password, created_at) VALUES (:name, :email, :phone, :password, NOW())");
                $stmt->execute(['name' => $parentName, 'email' => $parentEmail, 'phone' => $parentPhone, 'password' => $passwordHash]);
                $parentId = (int) $pdo->lastInsertId();

                $role = $pdo->query("SELECT id FROM roles WHERE name = 'parent' LIMIT 1")->fetch();
                if (!$role) throw new \RuntimeException('Parent role not found in the system.');
                $roleId = (int) $role['id'];

                $stmt = $pdo->prepare("INSERT INTO users (role_id, name, email, password_hash, is_active, created_at, updated_at) VALUES (:role_id, :name, :email, :password_hash, 1, NOW(), NOW())");
                $stmt->execute(['role_id' => $roleId, 'name' => $parentName, 'email' => $parentEmail, 'password_hash' => $passwordHash]);
                $userId = (int) $pdo->lastInsertId();

                $stmt = $pdo->prepare("INSERT IGNORE INTO user_role_assignments (user_id, role_id, is_active, created_at, updated_at) VALUES (:user_id, :role_id, 1, NOW(), NOW())");
                $stmt->execute(['user_id' => $userId, 'role_id' => $roleId]);

                $pdo->prepare("UPDATE parents SET user_id = :user_id WHERE id = :id")
                    ->execute(['user_id' => $userId, 'id' => $parentId]);
            }

            $nameParts = explode(' ', trim($studentName), 2);
            $firstName = $nameParts[0] ?: $studentName;

            $addrParts = array_filter([$addressLine1, $addressLine2, $villageCity ?: $district, $state, $pin]);
            $combinedAddress = implode(', ', $addrParts);

            // File uploads
            $uploadDir = __DIR__ . '/../../uploads/docs/';
            $birthCert = '';
            $aadhaarFile = '';
            $leavingCert = '';
            $prevMarksheet = '';
            $photo = '';
            $casteCert = '';
            $fatherPhoto = '';
            $motherPhoto = '';
            $fatherAadhaar = '';
            $motherAadhaar = '';
            $fatherVoter = '';
            $motherVoter = '';
            $disabilityCert = '';
            $guardianSig = '';
            $allowed = ['image/jpeg', 'image/png', 'image/jpg', 'application/pdf'];

            if (isset($_FILES['birth_cert']) && $_FILES['birth_cert']['error'] === UPLOAD_ERR_OK && in_array($_FILES['birth_cert']['type'], $allowed)) {
                $birthCert = time() . '_bc_' . basename($_FILES['birth_cert']['name']);
                move_uploaded_file($_FILES['birth_cert']['tmp_name'], $uploadDir . $birthCert);
            }
            if (isset($_FILES['aadhaar_file']) && $_FILES['aadhaar_file']['error'] === UPLOAD_ERR_OK && in_array($_FILES['aadhaar_file']['type'], $allowed)) {
                $aadhaarFile = time() . '_aa_' . basename($_FILES['aadhaar_file']['name']);
                move_uploaded_file($_FILES['aadhaar_file']['tmp_name'], $uploadDir . $aadhaarFile);
            }
            if (isset($_FILES['leaving_cert']) && $_FILES['leaving_cert']['error'] === UPLOAD_ERR_OK && in_array($_FILES['leaving_cert']['type'], $allowed)) {
                $leavingCert = time() . '_lc_' . basename($_FILES['leaving_cert']['name']);
                move_uploaded_file($_FILES['leaving_cert']['tmp_name'], $uploadDir . $leavingCert);
            }
            if (isset($_FILES['prev_marksheet']) && $_FILES['prev_marksheet']['error'] === UPLOAD_ERR_OK && in_array($_FILES['prev_marksheet']['type'], $allowed)) {
                $prevMarksheet = time() . '_pm_' . basename($_FILES['prev_marksheet']['name']);
                move_uploaded_file($_FILES['prev_marksheet']['tmp_name'], $uploadDir . $prevMarksheet);
            }
            if (isset($_FILES['photo']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK && in_array($_FILES['photo']['type'], $allowed)) {
                $photo = time() . '_ph_' . basename($_FILES['photo']['name']);
                move_uploaded_file($_FILES['photo']['tmp_name'], $uploadDir . $photo);
            }
            if (isset($_FILES['caste_cert']) && $_FILES['caste_cert']['error'] === UPLOAD_ERR_OK && in_array($_FILES['caste_cert']['type'], $allowed)) {
                $casteCert = time() . '_cc_' . basename($_FILES['caste_cert']['name']);
                move_uploaded_file($_FILES['caste_cert']['tmp_name'], $uploadDir . $casteCert);
            }
            if (isset($_FILES['father_photo']) && $_FILES['father_photo']['error'] === UPLOAD_ERR_OK && in_array($_FILES['father_photo']['type'], $allowed)) {
                $fatherPhoto = time() . '_fp_' . basename($_FILES['father_photo']['name']);
                move_uploaded_file($_FILES['father_photo']['tmp_name'], $uploadDir . $fatherPhoto);
            }
            if (isset($_FILES['mother_photo']) && $_FILES['mother_photo']['error'] === UPLOAD_ERR_OK && in_array($_FILES['mother_photo']['type'], $allowed)) {
                $motherPhoto = time() . '_mp_' . basename($_FILES['mother_photo']['name']);
                move_uploaded_file($_FILES['mother_photo']['tmp_name'], $uploadDir . $motherPhoto);
            }
            if (isset($_FILES['father_aadhaar']) && $_FILES['father_aadhaar']['error'] === UPLOAD_ERR_OK && in_array($_FILES['father_aadhaar']['type'], $allowed)) {
                $fatherAadhaar = time() . '_fa_' . basename($_FILES['father_aadhaar']['name']);
                move_uploaded_file($_FILES['father_aadhaar']['tmp_name'], $uploadDir . $fatherAadhaar);
            }
            if (isset($_FILES['mother_aadhaar']) && $_FILES['mother_aadhaar']['error'] === UPLOAD_ERR_OK && in_array($_FILES['mother_aadhaar']['type'], $allowed)) {
                $motherAadhaar = time() . '_ma_' . basename($_FILES['mother_aadhaar']['name']);
                move_uploaded_file($_FILES['mother_aadhaar']['tmp_name'], $uploadDir . $motherAadhaar);
            }
            if (isset($_FILES['father_voter']) && $_FILES['father_voter']['error'] === UPLOAD_ERR_OK && in_array($_FILES['father_voter']['type'], $allowed)) {
                $fatherVoter = time() . '_fv_' . basename($_FILES['father_voter']['name']);
                move_uploaded_file($_FILES['father_voter']['tmp_name'], $uploadDir . $fatherVoter);
            }
            if (isset($_FILES['mother_voter']) && $_FILES['mother_voter']['error'] === UPLOAD_ERR_OK && in_array($_FILES['mother_voter']['type'], $allowed)) {
                $motherVoter = time() . '_mv_' . basename($_FILES['mother_voter']['name']);
                move_uploaded_file($_FILES['mother_voter']['tmp_name'], $uploadDir . $motherVoter);
            }
            if (isset($_FILES['disability_cert']) && $_FILES['disability_cert']['error'] === UPLOAD_ERR_OK && in_array($_FILES['disability_cert']['type'], $allowed)) {
                $disabilityCert = time() . '_dc_' . basename($_FILES['disability_cert']['name']);
                move_uploaded_file($_FILES['disability_cert']['tmp_name'], $uploadDir . $disabilityCert);
            }
            if (isset($_FILES['guardian_signature']) && $_FILES['guardian_signature']['error'] === UPLOAD_ERR_OK && in_array($_FILES['guardian_signature']['type'], $allowed)) {
                $guardianSig = time() . '_gs_' . basename($_FILES['guardian_signature']['name']);
                move_uploaded_file($_FILES['guardian_signature']['tmp_name'], $uploadDir . $guardianSig);
            }

            // Generate application number
            $year = date('Y');
            $prefix = "SBA-{$year}-";
            $countStmt = $pdo->query("SELECT COUNT(*) AS c FROM applications WHERE application_no LIKE '{$prefix}%'");
            $appCount = (int) $countStmt->fetch()['c'];
            $appNo = $prefix . str_pad((string) ($appCount + 1), 4, '0', STR_PAD_LEFT);

            $appFeeAmount = get_application_fee_amount($pdo);
            $stmt = $pdo->prepare("INSERT INTO applications (parent_id, application_no, student_name, first_name, middle_name, last_name, dob, gender, religion, blood_group, aadhaar_no, caste, disability, disability_details, previous_school, previous_class, class_sought, address_line1, address_line2, post_office, police_station, district, village_city, pin, state, country, father_name, father_occupation, father_aadhaar_no, mother_name, mother_occupation, mother_aadhaar_no, guardian_name, guardian_occupation, family_annual_income, father_voter_no, mother_voter_no, address, birth_cert, aadhaar, leaving_cert, prev_marksheet, photo, caste_cert, father_photo, mother_photo, father_aadhaar, mother_aadhaar, father_voter, mother_voter, disability_cert, guardian_signature, payment_method, payment_status, payment_amount, status, applied_at) VALUES (:parent_id, :application_no, :student_name, :first_name, :middle_name, :last_name, :dob, :gender, :religion, :blood_group, :aadhaar_no, :caste, :disability, :disability_details, :previous_school, :previous_class, :class_sought, :address_line1, :address_line2, :post_office, :police_station, :district, :village_city, :pin, :state, :country, :father_name, :father_occupation, :father_aadhaar_no, :mother_name, :mother_occupation, :mother_aadhaar_no, :guardian_name, :guardian_occupation, :family_annual_income, :father_voter_no, :mother_voter_no, :address, :birth_cert, :aadhaar, :leaving_cert, :prev_marksheet, :photo, :caste_cert, :father_photo, :mother_photo, :father_aadhaar, :mother_aadhaar, :father_voter, :mother_voter, :disability_cert, :guardian_signature, :payment_method, :payment_status, :payment_amount, 'Application started', NOW())");
            $stmt->execute([
                'parent_id' => $parentId, 'application_no' => $appNo, 'student_name' => $studentName, 'first_name' => $firstName,
                'middle_name' => $middleName ?: null, 'last_name' => $lastName ?: null, 'dob' => $dob,
                'gender' => $gender ?: null, 'religion' => $religion ?: null, 'blood_group' => $bloodGroup ?: null,
                'aadhaar_no' => $aadhaarNo ?: null, 'caste' => $caste ?: null, 'disability' => $disability ?: null,
                'disability_details' => $disabilityDetails ?: null,
                'previous_school' => $previousSchool ?: null,
                'previous_class' => $previousClass ?: null, 'class_sought' => $classSought,
                'address_line1' => $addressLine1 ?: null, 'address_line2' => $addressLine2 ?: null,
                'post_office' => $postOffice ?: null, 'police_station' => $policeStation ?: null,
                'district' => $district ?: null, 'village_city' => $villageCity ?: null,
                'pin' => $pin ?: null, 'state' => $state ?: null, 'country' => $country ?: null,
                'father_name' => $fatherName, 'father_occupation' => $fatherOccupation ?: null,
                'father_aadhaar_no' => $fatherAadhaarNo ?: null,
                'mother_name' => $motherName, 'mother_occupation' => $motherOccupation ?: null,
                'mother_aadhaar_no' => $motherAadhaarNo ?: null,
                'guardian_name' => $guardianName ?: null, 'guardian_occupation' => $guardianOccupation ?: null,
                'family_annual_income' => $familyIncome ?: null,
                'father_voter_no' => $fatherVoterNo ?: null, 'mother_voter_no' => $motherVoterNo ?: null,
                'address' => $combinedAddress ?: null,
                'birth_cert' => $birthCert ?: null, 'aadhaar' => $aadhaarFile ?: null,
                'leaving_cert' => $leavingCert ?: null, 'prev_marksheet' => $prevMarksheet ?: null,
                'photo' => $photo ?: null, 'caste_cert' => $casteCert ?: null,
                'father_photo' => $fatherPhoto ?: null, 'mother_photo' => $motherPhoto ?: null,
                'father_aadhaar' => $fatherAadhaar ?: null, 'mother_aadhaar' => $motherAadhaar ?: null,
                'father_voter' => $fatherVoter ?: null, 'mother_voter' => $motherVoter ?: null,
                'disability_cert' => $disabilityCert ?: null, 'guardian_signature' => $guardianSig ?: null,
                'payment_method' => $paymentMethod, 'payment_status' => 'Pending', 'payment_amount' => $appFeeAmount,
            ]);

            $generatedAppId = (int) $pdo->lastInsertId();

            $pdo->commit();

            $generatedPhone = $parentPhone;
            $generatedPassword = $parentPassword;

            $emailSent = false;
            if ($parentEmail !== $parentPhone . '@sibapublicschool.com') {
                $subject = 'SIBA Public School – Application Submitted & Parent Portal Credentials';
                $loginUrl = $parentLoginUrl;
                $receiptUrl = 'https://sibapublicschool.com/parent/receipt.php?app_id=' . $generatedAppId . '&download=1';
                $emailBody = <<<HTML
<!doctype html>
<html>
<head><meta charset="utf-8"></head>
<body style="font-family:Arial,sans-serif;padding:20px;color:#333;">
    <h2>Application Submitted – SIBA Public School</h2>
    <p>Dear {$parentName},</p>
    <p>An admission application for <strong>{$studentName}</strong> has been submitted on your behalf.</p>
    <table style="background:#f5f5f5;padding:15px;border-radius:8px;margin:15px 0;">
        <tr><td><strong>Application No:</strong></td><td>{$appNo}</td></tr>
        <tr><td><strong>Student Name:</strong></td><td>{$studentName}</td></tr>
        <tr><td><strong>Class Applied:</strong></td><td>{$classSought}</td></tr>
        <tr><td><strong>Status:</strong></td><td>Application started</td></tr>
    </table>
    <p><a href="{$receiptUrl}" style="background:#1e293b;color:#fff;padding:10px 20px;border-radius:6px;text-decoration:none;">Download Application Receipt</a></p>
    <p>A parent portal account has been created for you. Use these credentials to log in and track your application status:</p>
    <table style="background:#f5f5f5;padding:15px;border-radius:8px;margin:15px 0;">
        <tr><td><strong>Portal URL:</strong></td><td><a href="{$loginUrl}">{$loginUrl}</a></td></tr>
        <tr><td><strong>Phone:</strong></td><td>{$parentPhone}</td></tr>
        <tr><td><strong>Password:</strong></td><td>{$parentPassword}</td></tr>
    </table>
    <p>Please keep this information safe. You can change your password after logging in.</p>
    <p>Best regards,<br>SIBA Public School Administration</p>
</body>
</html>
HTML;
                $headers = "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\nFrom: noreply@sibapublicschool.com\r\n";
                try {
                    $emailSent = mail($parentEmail, $subject, $emailBody, $headers);
                } catch (\Throwable) {
                    $emailSent = false;
                }
            }

            $success = 'Application submitted successfully! Parent account and student application have been created.';
            if ($parentEmail === $parentPhone . '@sibapublicschool.com') {
                $success .= ' No email was provided — credentials are shown below. Please share them with the parent.';
            } elseif (!$emailSent) {
                $success .= ' Email notification could not be sent; please share the credentials manually (shown below).';
            } else {
                $success .= ' An email with login credentials has been sent to the parent.';
            }
            $generatedAppNo = $appNo;
        } catch (\RuntimeException $e) {
            try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (\Throwable) {}
            $error = $e->getMessage();
        } catch (\Throwable $e) {
            try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (\Throwable) {}
            $error = 'An unexpected error occurred: ' . $e->getMessage();
        }
    } else {
        $error = implode('<br>', array_values($errors));
    }
}

function field_error(string $field, array $errors): string {
    return isset($errors[$field]) ? ' is-invalid' : '';
}
function field_feedback(string $field, array $errors): string {
    return isset($errors[$field]) ? '<div class="invalid-feedback">' . e($errors[$field]) . '</div>' : '';
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Admission Application — SIBA ERP Admin</title>
    <link rel="stylesheet" href="../assets/vendor/bootstrap/bootstrap.min.css">
    <link rel="stylesheet" href="../assets/erp-ui.css?v=<?php echo filemtime(__DIR__ . '/../assets/erp-ui.css'); ?>">
    <style>
        .cred-box { background:#e8f5e9; border:1px solid #a5d6a7; border-radius:8px; padding:1rem 1.25rem; margin-bottom:1rem; }
        .cred-box strong { color:#2e7d32; }
        .cred-box code { background:#fff; padding:2px 8px; border-radius:4px; font-size:1rem; }
        .photo-crop-backdrop { position:fixed;inset:0;z-index:2000;background:rgba(15,23,42,.72);display:flex;align-items:center;justify-content:center;padding:1rem; }
        .photo-crop-backdrop[hidden] { display:none; }
        .photo-crop-dialog { width:min(100%,440px);max-height:calc(100vh - 2rem);overflow:auto;background:#fff;border-radius:14px;padding:1.25rem;box-shadow:0 20px 60px rgba(0,0,0,.3); }
        .photo-crop-dialog h2 { margin:0 0 .4rem;font-size:1.2rem; }
        .photo-crop-dialog p { margin:0 0 1rem;color:#64748b;font-size:.9rem; }
        .photo-crop-canvas-wrap { position:relative;width:min(100%,360px);max-height:55vh;margin:0 auto 1rem; }
        #photoCropCanvas { display:block;width:100%;height:auto;max-height:55vh;background:#e2e8f0;touch-action:none;border-radius:8px; }
        .photo-crop-drag-handle { position:absolute;top:50%;z-index:1;display:grid;place-items:center;width:38px;height:38px;padding:0;border:1px solid #cbd5e1;border-radius:50%;background:rgba(255,255,255,.92);color:#334155;box-shadow:0 2px 8px rgba(15,23,42,.22);font-size:1.15rem;line-height:1;transform:translateY(-50%);cursor:grab;touch-action:none;user-select:none; }
        .photo-crop-drag-handle:active { cursor:grabbing; }
        .photo-crop-drag-handle.left { left:6px; }
        .photo-crop-drag-handle.right { right:6px; }
        .photo-crop-zoom { display:flex;align-items:center;gap:.75rem;margin-bottom:.75rem; }
        .photo-crop-zoom input { flex:1; }
        .photo-crop-rotate { display:flex;align-items:center;gap:.5rem;margin-bottom:.75rem;flex-wrap:wrap; }
        .photo-crop-rotate-label { margin-right:auto;color:#475569;font-size:.9rem; }
        .photo-crop-angle { display:block;margin-bottom:.75rem;color:#475569;font-size:.9rem; }
        .photo-crop-angle > span { display:flex;justify-content:space-between;margin-bottom:.25rem; }
        .photo-crop-angle input { display:block;width:100%;margin:0; }
        .photo-crop-status { min-height:1.25rem;color:#b91c1c;font-size:.85rem;margin-bottom:.75rem; }
        .photo-crop-actions { display:flex;justify-content:flex-end;gap:.5rem;flex-wrap:wrap; }
        @media (max-width:480px) { .photo-crop-dialog { padding:1rem; } }
    </style>
</head>
<body>
<div class="admin-layout">
    <?php $activePage = basename(__FILE__); include __DIR__ . '/_sidebar.php'; ?>

    <main class="admin-main stack">
        <section class="hero-banner" style="margin-bottom:1rem;">
            <div class="toolbar">
                <div class="stack" style="gap:.55rem">
                    <span class="eyebrow">Admissions</span>
                    <h1>Admission Application</h1>
                    <p>This form creates a parent portal account and an admission application in one step. The parent will receive their login credentials via email.</p>
                </div>
            </div>
        </section>

        <?php if ($error !== ''): ?>
            <div class="flash" style="background:#fdecea;border-color:#f3c8c5;color:#8f1c13"><?= $error ?></div>
        <?php endif; ?>

        <?php if ($success !== ''): ?>
            <div class="flash" style="background:#e8f5e9;border-color:#a5d6a7;color:#2e7d32"><?= $success ?></div>
            <?php if ($generatedPhone !== ''): ?>
                <div class="cred-box">
                    <strong>Application Created</strong><br>
                    Application No: <code><?= e($generatedAppNo) ?></code><br>
                    <a class="btn btn-sm" style="margin-top:.5rem;background:#0d6efd;color:#fff;padding:.4rem 1rem;border-radius:6px;text-decoration:none;" href="application-receipt.php?app_id=<?= (int) $generatedAppId ?>&download=1" target="_blank" rel="noopener"><i class="fas fa-download"></i> Download Receipt</a>
                </div>
                <div class="cred-box">
                    <strong>Parent Login Credentials</strong><br>
                    Portal: <a href="<?= e($parentLoginUrl) ?>"><?= e($parentLoginUrl) ?></a><br>
                    Phone: <code><?= e($generatedPhone) ?></code><br>
                    Password: <code><?= e($generatedPassword) ?></code>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <form id="applicationIntakeForm" method="post" enctype="multipart/form-data" class="stack" style="gap:1.5rem;" novalidate>
            <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
            <div class="panel" style="padding:.8rem 1rem;color:#475569;">
                Image uploads can be cropped, resized, and rotated before submission. PDF documents are uploaded unchanged.
            </div>

            <section class="panel" style="padding:1.25rem">
                <div class="section-title" style="margin-bottom:1rem;">
                    <h2>Parent Account Details</h2>
                    <p>These credentials will be used by the parent to log into the parent portal.</p>
                </div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="parent_name">Full Name *</label>
                        <input class="form-control<?= field_error('parent_name', $errors) ?>" id="parent_name" name="parent_name" type="text" value="<?= e($_POST['parent_name'] ?? '') ?>">
                        <?= field_feedback('parent_name', $errors) ?>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="parent_email">Email Address <span class="text-muted">(Optional)</span></label>
                        <input class="form-control<?= field_error('parent_email', $errors) ?>" id="parent_email" name="parent_email" type="email" value="<?= e($_POST['parent_email'] ?? '') ?>">
                        <?= field_feedback('parent_email', $errors) ?>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="parent_phone">Phone Number *</label>
                        <input class="form-control<?= field_error('parent_phone', $errors) ?>" id="parent_phone" name="parent_phone" type="tel" maxlength="10" value="<?= e($_POST['parent_phone'] ?? '') ?>" placeholder="10-digit mobile number">
                        <?= field_feedback('parent_phone', $errors) ?>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="parent_password">Password <span class="text-muted fw-normal">(leave empty to auto-generate)</span></label>
                        <input class="form-control" id="parent_password" name="parent_password" type="text" value="<?= e($_POST['parent_password'] ?? '') ?>" placeholder="Auto-generate if empty">
                    </div>
                </div>
            </section>

            <section class="panel" style="padding:1.25rem">
                <div class="section-title" style="margin-bottom:1rem;">
                    <h2>Student Details</h2>
                    <p>Enter the student's details for the admission application.</p>
                </div>
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label" for="student_name">First name *</label>
                        <input class="form-control<?= field_error('student_name', $errors) ?>" id="student_name" name="student_name" type="text" value="<?= e($_POST['student_name'] ?? '') ?>">
                        <?= field_feedback('student_name', $errors) ?>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="middle_name">Middle Name</label>
                        <input class="form-control" id="middle_name" name="middle_name" type="text" value="<?= e($_POST['middle_name'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="last_name">Last Name</label>
                        <input class="form-control" id="last_name" name="last_name" type="text" value="<?= e($_POST['last_name'] ?? '') ?>">
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="photo">Passport Size Photo</label>
                        <div class="d-flex gap-3 align-items-end">
                            <div id="photoPreview" style="width:100px;height:120px;border:2px solid #cbd5e1;border-radius:4px;display:flex;align-items:center;justify-content:center;background:#f8fafc;overflow:hidden;flex-shrink:0;">
                                <span style="font-size:.7rem;color:#94a3b8;text-align:center;">No Photo</span>
                            </div>
                            <div class="d-flex flex-column gap-2 flex-grow-1" style="min-width:0;">
                                <input class="form-control" id="photo" name="photo" type="file" accept="image/*" onchange="openPhotoCropper(this,'photoPreview','portrait')">
                                <small class="text-muted">You can crop and resize the photo after selecting it.</small>
                                <div>
                                    <button type="button" class="btn btn-soft btn-sm" onclick="document.getElementById('photo_camera').click()">📷 Take Photo</button>
                                    <input id="photo_camera" type="file" accept="image/*" capture="environment" style="display:none" onchange="handleCameraCapture(this,'photo','photoPreview')">
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="class_sought">Class Applying For *</label>
                        <select class="form-select<?= field_error('class_sought', $errors) ?>" id="class_sought" name="class_sought">
                            <option value="">— Select Class —</option>
                            <?php foreach ($classOptions as $opt): ?>
                                <option value="<?= e($opt) ?>" <?= ($_POST['class_sought'] ?? '') === $opt ? 'selected' : '' ?>><?= e($opt) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?= field_feedback('class_sought', $errors) ?>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="dob">Date of Birth *</label>
                        <input class="form-control<?= field_error('dob', $errors) ?>" id="dob" name="dob" type="date" value="<?= e($_POST['dob'] ?? '') ?>">
                        <?= field_feedback('dob', $errors) ?>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="gender">Gender</label>
                        <select class="form-select" id="gender" name="gender">
                            <option value="">— Select —</option>
                            <?php foreach ($genderOptions as $opt): ?>
                                <option value="<?= e($opt) ?>" <?= ($_POST['gender'] ?? '') === $opt ? 'selected' : '' ?>><?= e($opt) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="blood_group">Blood Group</label>
                        <select class="form-select" id="blood_group" name="blood_group">
                            <option value="">— Select —</option>
                            <?php foreach ($bloodGroupOptions as $opt): ?>
                                <option value="<?= e($opt) ?>" <?= ($_POST['blood_group'] ?? '') === $opt ? 'selected' : '' ?>><?= e($opt) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="religion">Religion</label>
                        <input class="form-control" id="religion" name="religion" type="text" value="<?= e($_POST['religion'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="aadhaar_no">Aadhaar Number</label>
                        <input class="form-control" id="aadhaar_no" name="aadhaar_no" type="text" value="<?= e($_POST['aadhaar_no'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="aadhaar_file">Aadhaar Card</label>
                        <div class="d-flex flex-column gap-2">
                            <input class="form-control" id="aadhaar_file" name="aadhaar_file" type="file" accept="image/*,application/pdf" onchange="openPhotoCropper(this)">
                            <div>
                                <button type="button" class="btn btn-soft btn-sm" onclick="document.getElementById('aadhaar_file_camera').click()">📷 Take Photo</button>
                                <input id="aadhaar_file_camera" type="file" accept="image/*" capture="environment" style="display:none" onchange="handleCameraCapture(this,'aadhaar_file')">
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="caste">Caste</label>
                        <select class="form-select" id="caste" name="caste">
                            <option value="">— Select —</option>
                            <?php foreach ($casteOptions as $opt): ?>
                                <option value="<?= e($opt) ?>" <?= ($_POST['caste'] ?? '') === $opt ? 'selected' : '' ?>><?= e($opt) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="caste_cert">Caste Certificate</label>
                        <div class="d-flex flex-column gap-2">
                            <input class="form-control" id="caste_cert" name="caste_cert" type="file" accept="image/*,application/pdf" onchange="openPhotoCropper(this)">
                            <div>
                                <button type="button" class="btn btn-soft btn-sm" onclick="document.getElementById('caste_cert_camera').click()">📷 Take Photo</button>
                                <input id="caste_cert_camera" type="file" accept="image/*" capture="environment" style="display:none" onchange="handleCameraCapture(this,'caste_cert')">
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="disability">Disability</label>
                        <select class="form-select" id="disability" name="disability" onchange="document.getElementById('disabilityDetailsRow').style.display=this.value==='Yes'?'block':'none'">
                            <option value="">— Select —</option>
                            <option value="No" <?= ($_POST['disability'] ?? '') === 'No' ? 'selected' : '' ?>>No</option>
                            <option value="Yes" <?= ($_POST['disability'] ?? '') === 'Yes' ? 'selected' : '' ?>>Yes</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="disability_cert">Disability Certificate</label>
                        <div class="d-flex flex-column gap-2">
                            <input class="form-control" id="disability_cert" name="disability_cert" type="file" accept="image/*,application/pdf" onchange="openPhotoCropper(this)">
                            <div>
                                <button type="button" class="btn btn-soft btn-sm" onclick="document.getElementById('disability_cert_camera').click()">📷 Take Photo</button>
                                <input id="disability_cert_camera" type="file" accept="image/*" capture="environment" style="display:none" onchange="handleCameraCapture(this,'disability_cert')">
                            </div>
                        </div>
                    </div>
                    <div id="disabilityDetailsRow" class="col-12" style="display:<?= (($_POST['disability'] ?? '') === 'Yes') ? 'block' : 'none' ?>">
                        <label class="form-label" for="disability_details">Disability Details</label>
                        <textarea class="form-control" id="disability_details" name="disability_details" rows="2"><?= e($_POST['disability_details'] ?? '') ?></textarea>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="previous_school">Previous School</label>
                        <input class="form-control" id="previous_school" name="previous_school" type="text" value="<?= e($_POST['previous_school'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="leaving_cert">School Leaving Certificate / TC</label>
                        <div class="d-flex flex-column gap-2">
                            <input class="form-control" id="leaving_cert" name="leaving_cert" type="file" accept="image/*,application/pdf" onchange="openPhotoCropper(this)">
                            <div>
                                <button type="button" class="btn btn-soft btn-sm" onclick="document.getElementById('leaving_cert_camera').click()">📷 Take Photo</button>
                                <input id="leaving_cert_camera" type="file" accept="image/*" capture="environment" style="display:none" onchange="handleCameraCapture(this,'leaving_cert')">
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="previous_class">Previous Class</label>
                        <input class="form-control" id="previous_class" name="previous_class" type="text" value="<?= e($_POST['previous_class'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="prev_marksheet">Previous Class Marksheet</label>
                        <div class="d-flex flex-column gap-2">
                            <input class="form-control" id="prev_marksheet" name="prev_marksheet" type="file" accept="image/*,application/pdf" onchange="openPhotoCropper(this)">
                            <div>
                                <button type="button" class="btn btn-soft btn-sm" onclick="document.getElementById('prev_marksheet_camera').click()">📷 Take Photo</button>
                                <input id="prev_marksheet_camera" type="file" accept="image/*" capture="environment" style="display:none" onchange="handleCameraCapture(this,'prev_marksheet')">
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="birth_cert">Student Birth Certificate</label>
                        <div class="d-flex flex-column gap-2">
                            <input class="form-control" id="birth_cert" name="birth_cert" type="file" accept="image/*,application/pdf" onchange="openPhotoCropper(this)">
                            <div>
                                <button type="button" class="btn btn-soft btn-sm" onclick="document.getElementById('birth_cert_camera').click()">📷 Take Photo</button>
                                <input id="birth_cert_camera" type="file" accept="image/*" capture="environment" style="display:none" onchange="handleCameraCapture(this,'birth_cert')">
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <section class="panel" style="padding:1.25rem">
                <div class="section-title" style="margin-bottom:1rem;">
                    <h2>Parent / Guardian Details</h2>
                </div>
                <div class="row g-3">
                    <div class="col-12" style="margin-top:.25rem;margin-bottom:-.25rem;">
                        <h4 style="font-size:.92rem;font-weight:700;color:var(--text-heading,#1e3a8a);border-bottom:1px solid #e2e8f0;padding-bottom:.4rem;display:flex;align-items:center;gap:.5rem;">
                            <span>👨</span> Father's Information
                        </h4>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="father_name">Father's Name *</label>
                        <input class="form-control<?= field_error('father_name', $errors) ?>" id="father_name" name="father_name" type="text" value="<?= e($_POST['father_name'] ?? '') ?>">
                        <?= field_feedback('father_name', $errors) ?>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="father_photo">Father's Photo</label>
                        <div class="d-flex gap-3 align-items-end">
                            <div id="fatherPhotoPreview" style="width:80px;height:100px;border:2px solid #cbd5e1;border-radius:4px;display:flex;align-items:center;justify-content:center;background:#f8fafc;overflow:hidden;flex-shrink:0;">
                                <span style="font-size:.65rem;color:#94a3b8;text-align:center;">No Photo</span>
                            </div>
                            <div class="d-flex flex-column gap-2 flex-grow-1" style="min-width:0;">
                                <input class="form-control" id="father_photo" name="father_photo" type="file" accept="image/*" onchange="openPhotoCropper(this,'fatherPhotoPreview','portrait')">
                                <small class="text-muted">You can crop and resize the photo after selecting it.</small>
                                <div>
                                    <button type="button" class="btn btn-soft btn-sm" onclick="document.getElementById('father_photo_camera').click()">📷 Take Photo</button>
                                    <input id="father_photo_camera" type="file" accept="image/*" capture="environment" style="display:none" onchange="handleCameraCapture(this,'father_photo','fatherPhotoPreview')">
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="father_occupation">Father's Occupation</label>
                        <input class="form-control" id="father_occupation" name="father_occupation" type="text" value="<?= e($_POST['father_occupation'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="father_aadhaar_no">Father's Aadhaar Number</label>
                        <input class="form-control" id="father_aadhaar_no" name="father_aadhaar_no" type="text" inputmode="numeric" pattern="[0-9]*" maxlength="12" value="<?= e($_POST['father_aadhaar_no'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="father_aadhaar">Father Aadhaar</label>
                        <div class="d-flex flex-column gap-2">
                            <input class="form-control" id="father_aadhaar" name="father_aadhaar" type="file" accept="image/*,application/pdf" onchange="openPhotoCropper(this)">
                            <div>
                                <button type="button" class="btn btn-soft btn-sm" onclick="document.getElementById('father_aadhaar_camera').click()">📷 Take Photo</button>
                                <input id="father_aadhaar_camera" type="file" accept="image/*" capture="environment" style="display:none" onchange="handleCameraCapture(this,'father_aadhaar')">
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="father_voter_no">Father's Voter ID Number</label>
                        <input class="form-control" id="father_voter_no" name="father_voter_no" type="text" value="<?= e($_POST['father_voter_no'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="father_voter">Father Voter Card</label>
                        <div class="d-flex flex-column gap-2">
                            <input class="form-control" id="father_voter" name="father_voter" type="file" accept="image/*,application/pdf" onchange="openPhotoCropper(this)">
                            <div>
                                <button type="button" class="btn btn-soft btn-sm" onclick="document.getElementById('father_voter_camera').click()">📷 Take Photo</button>
                                <input id="father_voter_camera" type="file" accept="image/*" capture="environment" style="display:none" onchange="handleCameraCapture(this,'father_voter')">
                            </div>
                        </div>
                    </div>

                    <!-- Mother's Details (New Row) -->
                    <div class="col-12" style="margin-top:1.25rem;margin-bottom:-.25rem;">
                        <h4 style="font-size:.92rem;font-weight:700;color:var(--text-heading,#1e3a8a);border-bottom:1px solid #e2e8f0;padding-bottom:.4rem;display:flex;align-items:center;gap:.5rem;">
                            <span>👩</span> Mother's Information
                        </h4>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="mother_name">Mother's Name *</label>
                        <input class="form-control<?= field_error('mother_name', $errors) ?>" id="mother_name" name="mother_name" type="text" value="<?= e($_POST['mother_name'] ?? '') ?>">
                        <?= field_feedback('mother_name', $errors) ?>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="mother_photo">Mother's Photo</label>
                        <div class="d-flex gap-3 align-items-end">
                            <div id="motherPhotoPreview" style="width:80px;height:100px;border:2px solid #cbd5e1;border-radius:4px;display:flex;align-items:center;justify-content:center;background:#f8fafc;overflow:hidden;flex-shrink:0;">
                                <span style="font-size:.65rem;color:#94a3b8;text-align:center;">No Photo</span>
                            </div>
                            <div class="d-flex flex-column gap-2 flex-grow-1" style="min-width:0;">
                                <input class="form-control" id="mother_photo" name="mother_photo" type="file" accept="image/*" onchange="openPhotoCropper(this,'motherPhotoPreview','portrait')">
                                <small class="text-muted">You can crop and resize the photo after selecting it.</small>
                                <div>
                                    <button type="button" class="btn btn-soft btn-sm" onclick="document.getElementById('mother_photo_camera').click()">📷 Take Photo</button>
                                    <input id="mother_photo_camera" type="file" accept="image/*" capture="environment" style="display:none" onchange="handleCameraCapture(this,'mother_photo','motherPhotoPreview')">
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="mother_occupation">Mother's Occupation</label>
                        <input class="form-control" id="mother_occupation" name="mother_occupation" type="text" value="<?= e($_POST['mother_occupation'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="mother_aadhaar_no">Mother's Aadhaar Number</label>
                        <input class="form-control" id="mother_aadhaar_no" name="mother_aadhaar_no" type="text" inputmode="numeric" pattern="[0-9]*" maxlength="12" value="<?= e($_POST['mother_aadhaar_no'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="mother_aadhaar">Mother Aadhaar</label>
                        <div class="d-flex flex-column gap-2">
                            <input class="form-control" id="mother_aadhaar" name="mother_aadhaar" type="file" accept="image/*,application/pdf" onchange="openPhotoCropper(this)">
                            <div>
                                <button type="button" class="btn btn-soft btn-sm" onclick="document.getElementById('mother_aadhaar_camera').click()">📷 Take Photo</button>
                                <input id="mother_aadhaar_camera" type="file" accept="image/*" capture="environment" style="display:none" onchange="handleCameraCapture(this,'mother_aadhaar')">
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="mother_voter_no">Mother's Voter ID Number</label>
                        <input class="form-control" id="mother_voter_no" name="mother_voter_no" type="text" value="<?= e($_POST['mother_voter_no'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="mother_voter">Mother Voter Card</label>
                        <div class="d-flex flex-column gap-2">
                            <input class="form-control" id="mother_voter" name="mother_voter" type="file" accept="image/*,application/pdf" onchange="openPhotoCropper(this)">
                            <div>
                                <button type="button" class="btn btn-soft btn-sm" onclick="document.getElementById('mother_voter_camera').click()">📷 Take Photo</button>
                                <input id="mother_voter_camera" type="file" accept="image/*" capture="environment" style="display:none" onchange="handleCameraCapture(this,'mother_voter')">
                            </div>
                        </div>
                    </div>

                    <!-- Guardian & Financial Details (New Row) -->
                    <div class="col-12" style="margin-top:1.25rem;margin-bottom:-.25rem;">
                        <h4 style="font-size:.92rem;font-weight:700;color:var(--text-heading,#1e3a8a);border-bottom:1px solid #e2e8f0;padding-bottom:.4rem;display:flex;align-items:center;gap:.5rem;">
                            <span>👥</span> Guardian &amp; Financial Information
                        </h4>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="guardian_name">Guardian Name <span class="text-muted fw-normal">(if different)</span></label>
                        <input class="form-control" id="guardian_name" name="guardian_name" type="text" value="<?= e($_POST['guardian_name'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="guardian_occupation">Guardian Occupation</label>
                        <input class="form-control" id="guardian_occupation" name="guardian_occupation" type="text" value="<?= e($_POST['guardian_occupation'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="family_annual_income">Family Annual Income</label>
                        <select class="form-select" id="family_annual_income" name="family_annual_income">
                            <option value="">— Select —</option>
                            <?php foreach ($incomeOptions as $opt): ?>
                                <option value="<?= e($opt) ?>" <?= ($_POST['family_annual_income'] ?? '') === $opt ? 'selected' : '' ?>><?= e($opt) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="guardian_signature">Guardian Signature</label>
                        <div class="d-flex flex-column gap-2">
                            <input class="form-control" id="guardian_signature" name="guardian_signature" type="file" accept="image/*" onchange="openPhotoCropper(this)">
                            <div>
                                <button type="button" class="btn btn-soft btn-sm" onclick="document.getElementById('guardian_signature_camera').click()">📷 Take Photo</button>
                                <input id="guardian_signature_camera" type="file" accept="image/*" capture="environment" style="display:none" onchange="handleCameraCapture(this,'guardian_signature')">
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <section class="panel" style="padding:1.25rem">
                <div class="section-title" style="margin-bottom:1rem;">
                    <h2>Address Details</h2>
                </div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="address_line1">Address Line 1</label>
                        <input class="form-control" id="address_line1" name="address_line1" type="text" value="<?= e($_POST['address_line1'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="address_line2">Address Line 2</label>
                        <input class="form-control" id="address_line2" name="address_line2" type="text" value="<?= e($_POST['address_line2'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="post_office">Post Office</label>
                        <input class="form-control" id="post_office" name="post_office" type="text" value="<?= e($_POST['post_office'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="police_station">Police Station</label>
                        <input class="form-control" id="police_station" name="police_station" type="text" value="<?= e($_POST['police_station'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="district">District</label>
                        <input class="form-control" id="district" name="district" type="text" value="<?= e($_POST['district'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="village_city">Village / City</label>
                        <input class="form-control" id="village_city" name="village_city" type="text" value="<?= e($_POST['village_city'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="pin">PIN Code</label>
                        <input class="form-control" id="pin" name="pin" type="text" maxlength="10" inputmode="numeric" pattern="[0-9]*" oninput="this.value=this.value.replace(/\D/g,'')" value="<?= e($_POST['pin'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="state">State</label>
                        <select class="form-select" id="state" name="state">
                            <option value="">Select State</option>
                            <?php $states = ['Andhra Pradesh','Arunachal Pradesh','Assam','Bihar','Chhattisgarh','Goa','Gujarat','Haryana','Himachal Pradesh','Jharkhand','Karnataka','Kerala','Madhya Pradesh','Maharashtra','Manipur','Meghalaya','Mizoram','Nagaland','Odisha','Punjab','Rajasthan','Sikkim','Tamil Nadu','Telangana','Tripura','Uttar Pradesh','Uttarakhand','West Bengal','Andaman & Nicobar','Chandigarh','Dadra & Nagar Haveli','Daman & Diu','Delhi','Jammu & Kashmir','Ladakh','Lakshadweep','Puducherry']; ?>
                            <?php foreach ($states as $st): ?>
                                <option value="<?= e($st) ?>" <?= ($_POST['state'] ?? '') === $st ? 'selected' : '' ?>><?= e($st) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="country">Country</label>
                        <input class="form-control" id="country" name="country" type="text" value="<?= e($_POST['country'] ?? 'India') ?>">
                    </div>
                </div>
            </section>

            <section class="panel" style="padding:1.25rem">
                <div class="section-title" style="margin-bottom:1rem;">
                    <h2>Payment</h2>
                    <p>Select the payment method for this application.</p>
                </div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="payment_method">Payment Method</label>
                        <select class="form-select" id="payment_method" name="payment_method">
                            <option value="Offline" selected>Offline (Cash/Cheque)</option>
                        </select>
                    </div>
                </div>
            </section>

            <div class="action-row">
                <button type="submit" class="btn" style="padding:0.75rem 2.5rem;font-size:1rem;">
                    <span class="sidebar-icon">📋</span> Submit Application
                </button>
                <a href="application-intake.php" class="btn btn-soft" style="padding:0.75rem 1.5rem;">Reset Form</a>
            </div>
        </form>
        <div id="photoCropBackdrop" class="photo-crop-backdrop" hidden>
            <section class="photo-crop-dialog" role="dialog" aria-modal="true" aria-labelledby="photoCropTitle" tabindex="-1">
                <h2 id="photoCropTitle">Crop or resize image</h2>
                <p>Drag the image to position it. Drag either side handle up or down to straighten, or use the controls for precise rotation.</p>
                <div class="photo-crop-canvas-wrap">
                    <canvas id="photoCropCanvas" width="600" height="720" aria-label="Portrait crop preview"></canvas>
                    <div id="photoCropRotateHandleLeft" class="photo-crop-drag-handle left" aria-hidden="true">↺</div>
                    <div id="photoCropRotateHandleRight" class="photo-crop-drag-handle right" aria-hidden="true">↻</div>
                </div>
                <label class="photo-crop-zoom" for="photoCropZoom">
                    <span>Zoom</span>
                    <input id="photoCropZoom" type="range" min="1" max="4" step="0.01" value="1">
                </label>
                <div class="photo-crop-rotate" role="group" aria-label="Rotate image">
                    <span class="photo-crop-rotate-label">Rotate</span>
                    <button id="photoCropRotateLeft" type="button" class="btn btn-soft" aria-label="Rotate left 90 degrees">Rotate left</button>
                    <button id="photoCropRotateRight" type="button" class="btn btn-soft" aria-label="Rotate right 90 degrees">Rotate right</button>
                </div>
                <label class="photo-crop-angle" for="photoCropFineRotation">
                    <span><span>Fine angle</span><output id="photoCropRotationValue" for="photoCropFineRotation">0°</output></span>
                    <input id="photoCropFineRotation" type="range" min="-15" max="15" step="0.1" value="0">
                </label>
                <div id="photoCropStatus" class="photo-crop-status" role="status" aria-live="polite"></div>
                <div class="photo-crop-actions">
                    <button id="photoCropCancel" type="button" class="btn btn-soft">Cancel</button>
                    <button id="photoCropOriginal" type="button" class="btn btn-soft">Use Original</button>
                    <button id="photoCropApply" type="button" class="btn">Use Cropped Photo</button>
                </div>
            </section>
        </div>
    </main>
</div>
<script>
var photoCropBackdrop = document.getElementById('photoCropBackdrop');
var photoCropCanvas = document.getElementById('photoCropCanvas');
var photoCropContext = photoCropCanvas.getContext('2d');
var photoCropZoom = document.getElementById('photoCropZoom');
var photoCropFineRotation = document.getElementById('photoCropFineRotation');
var photoCropRotationValue = document.getElementById('photoCropRotationValue');
var photoCropStatus = document.getElementById('photoCropStatus');
var photoCropState = null;
var photoCropRotationDrag = null;
var committedPhotoFiles = new WeakMap();
var photoPreviewUrls = new WeakMap();

function assignPhotoFile(input, file) {
    var transfer = new DataTransfer();
    if (file) transfer.items.add(file);
    input.files = transfer.files;
}

function restoreManualUpload(targetInput) {
    if (!targetInput || !targetInput.id) return;
    var camInput = document.getElementById(targetInput.id + '_camera');
    if (!camInput) return;
    if (!targetInput.name && camInput.name) {
        targetInput.name = camInput.name;
    }
    camInput.name = '';
    camInput.value = '';
}

function renderPhotoCrop() {
    if (!photoCropState || !photoCropState.loaded) return;
    var state = photoCropState;
    var scale = state.baseScale * state.zoom;
    var width = state.image.naturalWidth * scale;
    var height = state.image.naturalHeight * scale;
    var radians = state.rotation * Math.PI / 180;
    var cos = Math.cos(radians);
    var sin = Math.sin(radians);
    var absCos = Math.abs(cos);
    var absSin = Math.abs(sin);
    var halfCanvasWidth = photoCropCanvas.width / 2;
    var halfCanvasHeight = photoCropCanvas.height / 2;
    var maxImageOffsetX = Math.max(0, width / 2 - absCos * halfCanvasWidth - absSin * halfCanvasHeight);
    var maxImageOffsetY = Math.max(0, height / 2 - absSin * halfCanvasWidth - absCos * halfCanvasHeight);
    var imageOffsetX = cos * state.offsetX + sin * state.offsetY;
    var imageOffsetY = -sin * state.offsetX + cos * state.offsetY;
    imageOffsetX = Math.max(-maxImageOffsetX, Math.min(maxImageOffsetX, imageOffsetX));
    imageOffsetY = Math.max(-maxImageOffsetY, Math.min(maxImageOffsetY, imageOffsetY));
    state.offsetX = cos * imageOffsetX - sin * imageOffsetY;
    state.offsetY = sin * imageOffsetX + cos * imageOffsetY;

    photoCropContext.clearRect(0, 0, photoCropCanvas.width, photoCropCanvas.height);
    photoCropContext.save();
    photoCropContext.translate(
        photoCropCanvas.width / 2 + state.offsetX,
        photoCropCanvas.height / 2 + state.offsetY
    );
    photoCropContext.rotate(state.rotation * Math.PI / 180);
    photoCropContext.drawImage(
        state.image,
        -width / 2,
        -height / 2,
        width,
        height
    );
    photoCropContext.restore();
}

function updatePhotoCropGeometry(state) {
    var sideways = Math.abs(state.baseRotation) % 180 === 90;
    if (state.cropMode !== 'portrait') {
        var canvasWidth = sideways ? state.baseCanvasHeight : state.baseCanvasWidth;
        var canvasHeight = sideways ? state.baseCanvasWidth : state.baseCanvasHeight;
        if (photoCropCanvas.width !== canvasWidth) photoCropCanvas.width = canvasWidth;
        if (photoCropCanvas.height !== canvasHeight) photoCropCanvas.height = canvasHeight;
    }
    var radians = state.rotation * Math.PI / 180;
    var absCos = Math.abs(Math.cos(radians));
    var absSin = Math.abs(Math.sin(radians));
    state.baseScale = Math.max(
        (absCos * photoCropCanvas.width + absSin * photoCropCanvas.height) / state.image.naturalWidth,
        (absSin * photoCropCanvas.width + absCos * photoCropCanvas.height) / state.image.naturalHeight
    );
}

function rotatePhotoCrop(degrees) {
    if (!photoCropState || !photoCropState.loaded) return;
    photoCropState.baseRotation = (photoCropState.baseRotation + degrees + 360) % 360;
    photoCropState.rotation = photoCropState.baseRotation + Number(photoCropFineRotation.value);
    updatePhotoCropGeometry(photoCropState);
    renderPhotoCrop();
}

function updatePhotoCropFineRotation() {
    if (!photoCropState) return;
    var fineAngle = Number(photoCropFineRotation.value);
    photoCropRotationValue.textContent = fineAngle === 0
        ? '0°'
        : (fineAngle > 0 ? '+' : '') + fineAngle.toFixed(1) + '°';
    if (!photoCropState.loaded) return;
    photoCropState.rotation = photoCropState.baseRotation + fineAngle;
    updatePhotoCropGeometry(photoCropState);
    renderPhotoCrop();
}

function startPhotoCropHandleDrag(event, direction) {
    if (!photoCropState || !photoCropState.loaded) return;
    event.preventDefault();
    photoCropRotationDrag = {
        pointerId: event.pointerId,
        startY: event.clientY,
        startAngle: Number(photoCropFineRotation.value),
        direction: direction
    };
    event.currentTarget.setPointerCapture(event.pointerId);
}

function movePhotoCropHandleDrag(event) {
    if (!photoCropRotationDrag || event.pointerId !== photoCropRotationDrag.pointerId) return;
    var drag = photoCropRotationDrag;
    var fineAngle = drag.startAngle + drag.direction * (event.clientY - drag.startY) * 0.1;
    fineAngle = Math.max(-15, Math.min(15, Math.round(fineAngle * 10) / 10));
    photoCropFineRotation.value = String(fineAngle);
    updatePhotoCropFineRotation();
}

function endPhotoCropHandleDrag(event) {
    if (!photoCropRotationDrag || event.pointerId !== photoCropRotationDrag.pointerId) return;
    photoCropRotationDrag = null;
}

function openPhotoCropper(input, previewId, cropMode) {
    if (photoCropState || !input.files || !input.files[0]) return;
    if (input.files[0].type && input.files[0].type.indexOf('image/') !== 0) {
        committedPhotoFiles.set(input, input.files[0]);
        return;
    }

    var image = new Image();
    var state = {
        input: input,
        previewId: previewId,
        cropMode: cropMode || 'image',
        previousFile: committedPhotoFiles.get(input) || null,
        image: image,
        objectUrl: URL.createObjectURL(input.files[0]),
        zoom: 1,
        baseRotation: 0,
        rotation: 0,
        offsetX: 0,
        offsetY: 0,
        loaded: false
    };
    photoCropState = state;
    photoCropStatus.textContent = '';
    photoCropZoom.value = '1';
    photoCropFineRotation.value = '0';
    photoCropRotationValue.textContent = '0°';
    photoCropBackdrop.hidden = false;
    document.body.style.overflow = 'hidden';

    image.onload = function() {
        if (photoCropState !== state) return;
        var aspectRatio = state.cropMode === 'portrait'
            ? 5 / 6
            : Math.max(0.5, Math.min(2, image.naturalWidth / image.naturalHeight));
        if (aspectRatio >= 600 / 720) {
            photoCropCanvas.width = 600;
            photoCropCanvas.height = Math.round(600 / aspectRatio);
        } else {
            photoCropCanvas.height = 720;
            photoCropCanvas.width = Math.round(720 * aspectRatio);
        }
        state.baseCanvasWidth = photoCropCanvas.width;
        state.baseCanvasHeight = photoCropCanvas.height;
        state.loaded = true;
        updatePhotoCropFineRotation();
        document.getElementById('photoCropCancel').focus();
    };
    image.onerror = function() {
        if (photoCropState === state) {
            photoCropStatus.textContent = 'This image could not be opened. Please choose another photo.';
        }
    };
    image.src = state.objectUrl;
}

function closePhotoCropper(keepCrop) {
    if (!photoCropState) return;
    var state = photoCropState;
    if (!keepCrop) {
        try {
            assignPhotoFile(state.input, state.previousFile);
        } catch (error) {
            state.input.value = '';
        }
        if (!state.previousFile) committedPhotoFiles.delete(state.input);
    }

    URL.revokeObjectURL(state.objectUrl);
    photoCropState = null;
    photoCropRotationDrag = null;
    photoCropBackdrop.hidden = true;
    document.body.style.overflow = '';
    photoCropContext.clearRect(0, 0, photoCropCanvas.width, photoCropCanvas.height);
}

function showPhotoPreview(input, previewId, file) {
    if (previewId) {
        var preview = document.getElementById(previewId);
        var oldUrl = photoPreviewUrls.get(preview);
        if (oldUrl) URL.revokeObjectURL(oldUrl);
        var url = URL.createObjectURL(file);
        photoPreviewUrls.set(preview, url);
        preview.innerHTML = '';
        var image = document.createElement('img');
        image.src = url;
        image.alt = 'Selected image preview';
        image.style.cssText = 'width:100%;height:100%;object-fit:cover;';
        preview.appendChild(image);
    }
    committedPhotoFiles.set(input, file);
}

function applyPhotoCrop() {
    if (!photoCropState || !photoCropState.loaded) return;
    var state = photoCropState;
    photoCropStatus.textContent = '';
    photoCropCanvas.toBlob(function(blob) {
        if (photoCropState !== state) return;
        if (!blob) {
            photoCropStatus.textContent = 'Could not process this image. Please try another photo.';
            return;
        }
        try {
            var originalName = state.input.files[0] ? state.input.files[0].name : 'portrait';
            var baseName = originalName.replace(/\.[^.]+$/, '');
            var croppedFile = new File([blob], baseName + '-cropped.jpg', {
                type: 'image/jpeg',
                lastModified: Date.now()
            });
            assignPhotoFile(state.input, croppedFile);
            showPhotoPreview(state.input, state.previewId, croppedFile);
            closePhotoCropper(true);
        } catch (error) {
            photoCropStatus.textContent = 'Your browser could not apply the crop. Please use a recent browser and try again.';
        }
    }, 'image/jpeg', 0.9);
}

function useOriginalPhoto() {
    if (!photoCropState) return;
    var state = photoCropState;
    var originalFile = state.input.files[0];
    if (!originalFile) return;
    showPhotoPreview(state.input, state.previewId, originalFile);
    closePhotoCropper(true);
}

photoCropZoom.addEventListener('input', function() {
    if (!photoCropState) return;
    photoCropState.zoom = Number(photoCropZoom.value);
    renderPhotoCrop();
});

var cropDrag = null;
photoCropCanvas.addEventListener('pointerdown', function(event) {
    if (!photoCropState || !photoCropState.loaded) return;
    cropDrag = { x: event.clientX, y: event.clientY };
    photoCropCanvas.setPointerCapture(event.pointerId);
});
photoCropCanvas.addEventListener('pointermove', function(event) {
    if (!cropDrag || !photoCropState) return;
    var rect = photoCropCanvas.getBoundingClientRect();
    photoCropState.offsetX += (event.clientX - cropDrag.x) * photoCropCanvas.width / rect.width;
    photoCropState.offsetY += (event.clientY - cropDrag.y) * photoCropCanvas.height / rect.height;
    cropDrag = { x: event.clientX, y: event.clientY };
    renderPhotoCrop();
});
photoCropCanvas.addEventListener('pointerup', function() { cropDrag = null; });
photoCropCanvas.addEventListener('pointercancel', function() { cropDrag = null; });
document.getElementById('photoCropCancel').addEventListener('click', function() { closePhotoCropper(false); });
document.getElementById('photoCropOriginal').addEventListener('click', useOriginalPhoto);
document.getElementById('photoCropApply').addEventListener('click', applyPhotoCrop);
document.getElementById('photoCropRotateLeft').addEventListener('click', function() { rotatePhotoCrop(-90); });
document.getElementById('photoCropRotateRight').addEventListener('click', function() { rotatePhotoCrop(90); });
photoCropFineRotation.addEventListener('input', updatePhotoCropFineRotation);
var photoCropRotateHandleLeft = document.getElementById('photoCropRotateHandleLeft');
var photoCropRotateHandleRight = document.getElementById('photoCropRotateHandleRight');
photoCropRotateHandleLeft.addEventListener('pointerdown', function(event) { startPhotoCropHandleDrag(event, -1); });
photoCropRotateHandleRight.addEventListener('pointerdown', function(event) { startPhotoCropHandleDrag(event, 1); });
[photoCropRotateHandleLeft, photoCropRotateHandleRight].forEach(function(handle) {
    handle.addEventListener('pointermove', movePhotoCropHandleDrag);
    handle.addEventListener('pointerup', endPhotoCropHandleDrag);
    handle.addEventListener('pointercancel', endPhotoCropHandleDrag);
    handle.addEventListener('lostpointercapture', endPhotoCropHandleDrag);
});
document.addEventListener('keydown', function(event) {
    if (event.key === 'Escape' && photoCropState) closePhotoCropper(false);
});

function handleCameraCapture(camInput, targetId, previewId) {
    if (!camInput.files || !camInput.files[0]) return;
    var targetInput = document.getElementById(targetId);
    if (!targetInput) return;
    try {
        assignPhotoFile(targetInput, camInput.files[0]);
        openPhotoCropper(targetInput, previewId || null, previewId ? 'portrait' : 'image');
        camInput.value = '';
    } catch (err) {
        if (!camInput.name) {
            camInput.name = targetInput.name;
            targetInput.name = '';
        }
        openPhotoCropper(camInput, previewId || null, previewId ? 'portrait' : 'image');
    }
}

document.querySelectorAll('input[type="file"][id$="_camera"]').forEach(function(camInput) {
    var targetId = camInput.id.slice(0, -'_camera'.length);
    var targetInput = document.getElementById(targetId);
    if (targetInput) {
        targetInput.addEventListener('change', function() {
            restoreManualUpload(targetInput);
        });
    }
});

photoCropBackdrop.addEventListener('click', function(event) {
    if (event.target === photoCropBackdrop) closePhotoCropper(false);
});

document.getElementById('applicationIntakeForm').addEventListener('submit', function(event) {
    if (photoCropState) {
        event.preventDefault();
        photoCropStatus.textContent = 'Finish cropping or cancel the current photo before submitting.';
    }
});
</script>
<script src="../assets/erp.js?v=<?php echo filemtime(dirname(__DIR__) . '/assets/erp.js'); ?>"></script>
<?php include __DIR__ . '/_theme-js.php'; ?>
</body>
</html>
