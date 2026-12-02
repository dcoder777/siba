<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_admin_login();

$user = admin_user();
$error = '';
$success = '';
$defaultNotice = 'Admissions Open for Academic Year 2026–27';

$pdo->exec("CREATE TABLE IF NOT EXISTS settings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    setting_key VARCHAR(100) UNIQUE NOT NULL,
    setting_value TEXT,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)");

$seedSetting = $pdo->prepare("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES (:setting_key, :setting_value)");
$seedSetting->execute(['setting_key' => 'header_notice_text', 'setting_value' => $defaultNotice]);
$seedSetting->execute(['setting_key' => 'header_notice_enabled', 'setting_value' => '1']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Your session expired. Please reload the page and try again.';
    } elseif (($_POST['action'] ?? '') !== 'save-header-notice') {
        $error = 'Invalid request.';
    } elseif (!is_string($_POST['header_notice_text'] ?? null)) {
        $error = 'Please enter a valid notice message.';
    } else {
        $noticeText = trim($_POST['header_notice_text']);
        $noticeEnabled = ($_POST['header_notice_enabled'] ?? null) === '1' ? '1' : '0';

        $noticeLength = preg_match_all('/./us', $noticeText);
        if ($noticeLength === false) {
            $error = 'Please use valid UTF-8 text for the notice message.';
        } elseif ($noticeText === '') {
            $error = 'The notice message cannot be empty.';
        } elseif ($noticeLength > 300) {
            $error = 'The notice message cannot exceed 300 characters.';
        } else {
            try {
                $pdo->beginTransaction();
                $saveSetting = $pdo->prepare("
                    INSERT INTO settings (setting_key, setting_value)
                    VALUES (:setting_key, :setting_value)
                    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
                ");
                $saveSetting->execute(['setting_key' => 'header_notice_text', 'setting_value' => $noticeText]);
                $saveSetting->execute(['setting_key' => 'header_notice_enabled', 'setting_value' => $noticeEnabled]);
                $pdo->commit();
                $success = 'Website header notice settings saved.';
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = 'Could not save the header notice: ' . $exception->getMessage();
            }
        }
    }
}

$stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = :setting_key LIMIT 1");
$stmt->execute(['setting_key' => 'header_notice_text']);
$storedNoticeText = $stmt->fetchColumn();
$noticeText = is_string($storedNoticeText) && $storedNoticeText !== '' ? $storedNoticeText : $defaultNotice;
$stmt->execute(['setting_key' => 'header_notice_enabled']);
$noticeEnabled = $stmt->fetchColumn() === '1';
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Website Header Notice — SIBA ERP Admin</title>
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
                    <span class="eyebrow">Communication &amp; Content</span>
                    <h1>Website Header Notice</h1>
                    <p>Edit the scrolling notice shown above the navigation on the public website.</p>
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
                <h2>Scrolling Notice</h2>
            </div>
            <p style="margin-bottom:1.25rem;color:var(--text-light);">
                Status:
                <strong style="color:<?= $noticeEnabled ? '#15803d' : '#64748b' ?>;">
                    <?= $noticeEnabled ? 'Visible on the website' : 'Hidden from the website' ?>
                </strong>
            </p>
            <form method="post">
                <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="save-header-notice">
                <div style="margin-bottom:1rem;">
                    <label for="header_notice_text">Notice message</label>
                    <input id="header_notice_text" name="header_notice_text" type="text" maxlength="300" required value="<?= e($noticeText) ?>">
                    <small style="display:block;margin-top:.4rem;color:var(--text-light);">Maximum 300 characters. The notice scrolls across the website header.</small>
                </div>
                <label style="display:flex;align-items:center;gap:.6rem;margin-bottom:1.25rem;font-weight:500;">
                    <input type="checkbox" name="header_notice_enabled" value="1" <?= $noticeEnabled ? 'checked' : '' ?> style="width:auto;min-height:auto;">
                    Show this notice on the public website
                </label>
                <button type="submit" class="btn">Save Header Notice</button>
            </form>
        </section>
    </main>
</div>
</body>
</html>
