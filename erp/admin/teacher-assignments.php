<?php

declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '1');

require __DIR__ . '/bootstrap.php';
require_admin_login();

$user = admin_user();
$userRoles = fetch_user_roles($pdo, (int) ($user['id'] ?? 0), (string) ($user['role'] ?? ''));
if (!array_intersect(['owner', 'admin'], $userRoles)) {
    http_response_code(403);
    exit('Forbidden');
}

$error = '';
$success = htmlspecialchars((string) ($_GET['success'] ?? ''), ENT_QUOTES, 'UTF-8');
$classSections = [];
$classStmt = $pdo->query(
    "SELECT DISTINCT class_name, section_name
     FROM student_enrollments
     WHERE is_current = 1 AND class_name IS NOT NULL AND TRIM(class_name) <> ''
     ORDER BY class_name, section_name"
);
foreach ($classStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $className = (string) $row['class_name'];
    if (!isset($classSections[$className])) {
        $classSections[$className] = [];
    }
    $sectionName = trim((string) ($row['section_name'] ?? ''));
    if ($sectionName !== '') {
        $classSections[$className][] = $sectionName;
    }
}
foreach ($classSections as &$sections) {
    $sections = array_values(array_unique($sections));
}
unset($sections);

$teacherSql = "SELECT u.id, u.name, u.email
               FROM users u
               WHERE u.is_active = 1
                 AND (
                    EXISTS (SELECT 1 FROM roles r WHERE r.id = u.role_id AND r.name = 'teacher')
                    OR EXISTS (
                        SELECT 1
                        FROM user_role_assignments ura
                        JOIN roles r ON r.id = ura.role_id
                        WHERE ura.user_id = u.id AND ura.is_active = 1 AND r.name = 'teacher'
                    )
                 )
               ORDER BY u.name, u.id";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Your session token expired. Refresh the page and try again.';
    } else {
        $action = trim((string) ($_POST['action'] ?? ''));
        try {
            if ($action === 'save_mapping') {
                $teacherId = filter_var($_POST['teacher_user_id'] ?? null, FILTER_VALIDATE_INT);
                $className = trim((string) ($_POST['class_name'] ?? ''));
                $sectionName = trim((string) ($_POST['section_name'] ?? ''));
                if ($teacherId === false || $teacherId <= 0 || $className === '') {
                    throw new RuntimeException('Select a teacher and class.');
                }
                if (!array_key_exists($className, $classSections)) {
                    throw new RuntimeException('The selected class has no current enrollment.');
                }
                if ($sectionName !== '' && !in_array($sectionName, $classSections[$className], true)) {
                    throw new RuntimeException('The selected section is not in the current class enrollment.');
                }

                $teacherCheck = $pdo->prepare(
                    "SELECT COUNT(*)
                     FROM users u
                     WHERE u.id = :id AND u.is_active = 1
                       AND (
                         EXISTS (SELECT 1 FROM roles r WHERE r.id = u.role_id AND r.name = 'teacher')
                         OR EXISTS (
                           SELECT 1
                           FROM user_role_assignments ura
                           JOIN roles r ON r.id = ura.role_id
                           WHERE ura.user_id = u.id AND ura.is_active = 1 AND r.name = 'teacher'
                         )
                       )"
                );
                $teacherCheck->execute(['id' => $teacherId]);
                if ((int) $teacherCheck->fetchColumn() !== 1) {
                    throw new RuntimeException('The selected account is not an active teacher account.');
                }

                $pdo->prepare(
                    'INSERT INTO teacher_class_assignments
                        (teacher_user_id, class_name, section_name, is_active, created_by)
                     VALUES (:teacher_id, :class_name, :section_name, 1, :created_by)
                     ON DUPLICATE KEY UPDATE is_active = 1, updated_at = NOW()'
                )->execute([
                    'teacher_id' => $teacherId,
                    'class_name' => $className,
                    'section_name' => $sectionName,
                    'created_by' => (int) $user['id'],
                ]);
                header('Location: teacher-assignments.php?success=' . urlencode('Teacher assignment saved.'));
                exit;
            }

            if ($action === 'set_mapping_status') {
                $mappingId = filter_var($_POST['mapping_id'] ?? null, FILTER_VALIDATE_INT);
                $isActive = filter_var($_POST['is_active'] ?? null, FILTER_VALIDATE_INT);
                if ($mappingId === false || $mappingId <= 0 || !in_array($isActive, [0, 1], true)) {
                    throw new RuntimeException('Invalid mapping status request.');
                }

                if ($isActive === 1) {
                    $mappingStmt = $pdo->prepare(
                        'SELECT teacher_user_id, class_name, section_name
                         FROM teacher_class_assignments
                         WHERE id = :id'
                    );
                    $mappingStmt->execute(['id' => $mappingId]);
                    $mapping = $mappingStmt->fetch(PDO::FETCH_ASSOC);
                    if (!$mapping
                        || !isset($classSections[$mapping['class_name']])
                        || ($mapping['section_name'] !== '' && !in_array($mapping['section_name'], $classSections[$mapping['class_name']], true))
                    ) {
                        throw new RuntimeException('This mapping cannot be reactivated because its class or section is no longer current.');
                    }

                    $teacherCheck = $pdo->prepare(
                        "SELECT COUNT(*)
                         FROM users u
                         WHERE u.id = :id AND u.is_active = 1
                           AND (
                             EXISTS (SELECT 1 FROM roles r WHERE r.id = u.role_id AND r.name = 'teacher')
                             OR EXISTS (
                               SELECT 1
                               FROM user_role_assignments ura
                               JOIN roles r ON r.id = ura.role_id
                               WHERE ura.user_id = u.id AND ura.is_active = 1 AND r.name = 'teacher'
                             )
                           )"
                    );
                    $teacherCheck->execute(['id' => $mapping['teacher_user_id']]);
                    if ((int) $teacherCheck->fetchColumn() !== 1) {
                        throw new RuntimeException('This mapping cannot be reactivated because the account is not an active teacher.');
                    }
                }

                $pdo->prepare(
                    'UPDATE teacher_class_assignments
                     SET is_active = :is_active, updated_at = NOW()
                     WHERE id = :id'
                )->execute(['is_active' => $isActive, 'id' => $mappingId]);
                header('Location: teacher-assignments.php?success=' . urlencode($isActive ? 'Teacher assignment activated.' : 'Teacher assignment deactivated.'));
                exit;
            }

            throw new RuntimeException('Unsupported action.');
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
        }
    }
}

$teachers = $pdo->query($teacherSql)->fetchAll(PDO::FETCH_ASSOC);
$mappings = $pdo->query(
    'SELECT tca.id, tca.teacher_user_id, tca.class_name, tca.section_name,
            tca.is_active, tca.created_at, u.name AS teacher_name, u.email AS teacher_email
     FROM teacher_class_assignments tca
     JOIN users u ON u.id = tca.teacher_user_id
     ORDER BY tca.is_active DESC, tca.class_name, tca.section_name, u.name'
)->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Teacher Class Assignments – SIBA ERP</title>
    <link rel="stylesheet" href="../assets/vendor/bootstrap/bootstrap.min.css">
    <link rel="stylesheet" href="../assets/erp-ui.css?v=<?= filemtime(__DIR__ . '/../assets/erp-ui.css') ?>">
</head>
<body style="min-height:100vh;">
<div class="admin-layout">
    <?php $activePage = basename(__FILE__); include __DIR__ . '/_sidebar.php'; ?>
    <main class="admin-main stack" style="padding:1.5rem;">
        <section class="hero-banner" style="margin-bottom:1rem;">
            <div class="stack" style="gap:.4rem;">
                <span class="eyebrow">Academics & access</span>
                <h1>Teacher Class Assignments</h1>
                <p>Map an active teacher account to a current class and, optionally, one section.</p>
            </div>
        </section>

        <?php if ($error !== ''): ?>
            <div class="flash" role="alert" style="background:#fee2e2;border:1px solid #fecaca;color:#991b1b;margin-bottom:1rem;"><?= e($error) ?></div>
        <?php endif; ?>
        <?php if ($success !== ''): ?>
            <div class="flash" role="status" style="background:#d1fae5;border:1px solid #a7f3d0;color:#065f46;margin-bottom:1rem;"><?= e($success) ?></div>
        <?php endif; ?>

        <section class="panel stack" style="padding:1.25rem;">
            <h2 style="margin:0;">Add or reactivate a mapping</h2>
            <p class="muted">“All sections” grants access to every current section in the selected class. Use a specific section for narrower access.</p>
            <?php if (!$teachers || !$classSections): ?>
                <div class="flash">Add an active teacher login and current student enrollment before creating a mapping.</div>
            <?php else: ?>
                <form method="post" class="stack" style="gap:1rem;">
                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="save_mapping">
                    <div class="toolbar" style="align-items:flex-end;gap:1rem;flex-wrap:wrap;">
                        <label class="stack" style="gap:.35rem;flex:1;min-width:220px;">
                            <span>Teacher account</span>
                            <select class="form-select" name="teacher_user_id" required>
                                <option value="">Select teacher</option>
                                <?php foreach ($teachers as $teacher): ?>
                                    <option value="<?= (int) $teacher['id'] ?>"><?= e($teacher['name'] . ' (' . $teacher['email'] . ')') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="stack" style="gap:.35rem;flex:1;min-width:180px;">
                            <span>Current class</span>
                            <select class="form-select" id="className" name="class_name" required>
                                <option value="">Select class</option>
                                <?php foreach ($classSections as $className => $sections): ?>
                                    <option value="<?= e($className) ?>" data-sections="<?= e((string) json_encode($sections, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>"><?= e($className) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="stack" style="gap:.35rem;flex:1;min-width:180px;">
                            <span>Section</span>
                            <select class="form-select" id="sectionName" name="section_name">
                                <option value="">All sections</option>
                            </select>
                        </label>
                        <button class="btn btn-primary" type="submit">Save mapping</button>
                    </div>
                </form>
            <?php endif; ?>
        </section>

        <section class="panel stack" style="padding:1.25rem;">
            <h2 style="margin:0;">Current and historical mappings</h2>
            <?php if (!$mappings): ?>
                <p class="muted">No teacher class assignments have been configured.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table align-middle">
                        <thead>
                            <tr><th>Teacher</th><th>Class</th><th>Section</th><th>Status</th><th>Updated</th><th>Action</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($mappings as $mapping): ?>
                            <tr>
                                <td><strong><?= e($mapping['teacher_name']) ?></strong><br><span class="muted"><?= e($mapping['teacher_email']) ?></span></td>
                                <td><?= e($mapping['class_name']) ?></td>
                                <td><?= $mapping['section_name'] === '' ? 'All sections' : e($mapping['section_name']) ?></td>
                                <td><?= (int) $mapping['is_active'] === 1 ? 'Active' : 'Inactive' ?></td>
                                <td><?= e((string) $mapping['created_at']) ?></td>
                                <td>
                                    <form method="post">
                                        <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="set_mapping_status">
                                        <input type="hidden" name="mapping_id" value="<?= (int) $mapping['id'] ?>">
                                        <input type="hidden" name="is_active" value="<?= (int) $mapping['is_active'] === 1 ? 0 : 1 ?>">
                                        <button class="btn btn-sm <?= (int) $mapping['is_active'] === 1 ? 'btn-outline-danger' : 'btn-outline-primary' ?>" type="submit">
                                            <?= (int) $mapping['is_active'] === 1 ? 'Deactivate' : 'Reactivate' ?>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </main>
</div>
<script>
(() => {
    const classSelect = document.getElementById('className');
    const sectionSelect = document.getElementById('sectionName');
    if (!classSelect || !sectionSelect) return;
    const refreshSections = () => {
        const option = classSelect.options[classSelect.selectedIndex];
        const sections = option && option.dataset.sections ? JSON.parse(option.dataset.sections) : [];
        sectionSelect.replaceChildren(new Option('All sections', ''));
        sections.forEach(section => sectionSelect.add(new Option(section, section)));
    };
    classSelect.addEventListener('change', refreshSections);
    refreshSections();
})();
</script>
</body>
</html>
