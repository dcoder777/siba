<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_admin_login();

$user = admin_user();
$error = '';
$success = '';

$pdo->exec("CREATE TABLE IF NOT EXISTS settings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    setting_key VARCHAR(100) UNIQUE NOT NULL,
    setting_value TEXT,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)");
$pdo->prepare("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('admission_open', '0')")->execute();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Your session expired. Please reload the page and try again.';
    } elseif (($_POST['action'] ?? '') !== 'save-admission-status') {
        $error = 'Invalid request.';
    } else {
        $status = (string) ($_POST['admission_open'] ?? '');
        if (!in_array($status, ['0', '1'], true)) {
            $error = 'Please choose a valid application status.';
        } else {
            try {
                $stmt = $pdo->prepare("UPDATE settings SET setting_value = :value WHERE setting_key = 'admission_open'");
                $stmt->execute(['value' => $status]);
                $success = $status === '1'
                    ? 'Online admission applications are now open.'
                    : 'Online admission applications are now closed.';
            } catch (Throwable $exception) {
                $error = 'Could not update application availability: ' . $exception->getMessage();
            }
        }
    }
}

$stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'admission_open' LIMIT 1");
$stmt->execute();
$admissionsOpen = $stmt->fetchColumn() === '1';
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Application Settings — SIBA ERP Admin</title>
    <link rel="stylesheet" href="../assets/vendor/bootstrap/bootstrap.min.css">
    <link rel="stylesheet" href="../assets/erp-ui.css?v=<?php echo filemtime(__DIR__ . '/../assets/erp-ui.css'); ?>">
</head>
<body>
<div class="admin-layout">
    <?php $activePage = basename(__FILE__); include __DIR__ . '/_sidebar.php'; ?>

    <main class="admin-main stack">
        <section class="hero-banner" style="margin-bottom:1rem;">
            <div class="toolbar">
                <div class="stack" style="gap:.55rem">
                    <span class="eyebrow">Admissions</span>
                    <h1>Application Settings</h1>
                    <p>Control whether parents can submit online admission applications for the current session.</p>
                </div>
            </div>
        </section>

        <?php if ($error): ?>
            <div class="notice error"><p><?= e($error) ?></p></div>
        <?php endif; ?>
        <?php if ($success): ?>
            <div class="notice success"><p><?= e($success) ?></p></div>
        <?php endif; ?>

        <section class="panel" style="padding:1.5rem;max-width:760px;">
            <div class="section-title" style="margin-bottom:1rem;">
                <h2>Online Applications</h2>
            </div>
            <p style="margin-bottom:1.25rem;color:var(--text-light);">
                Current status:
                <strong style="color:<?= $admissionsOpen ? '#15803d' : '#b91c1c' ?>;">
                    <?= $admissionsOpen ? 'Open — accepting applications' : 'Closed — not accepting applications' ?>
                </strong>
            </p>
            <form method="post">
                <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="save-admission-status">
                <div class="field-grid" style="margin-bottom:1rem;">
                    <div class="full-col">
                        <label for="admission_open">Application availability</label>
                        <select id="admission_open" name="admission_open">
                            <option value="0" <?= !$admissionsOpen ? 'selected' : '' ?>>Closed — parents can register but cannot submit an application</option>
                            <option value="1" <?= $admissionsOpen ? 'selected' : '' ?>>Open — parents can submit applications</option>
                        </select>
                    </div>
                </div>
                <button type="submit" class="btn">Save Application Status</button>
            </form>
        </section>
    </main>
</div>
</body>
</html>
