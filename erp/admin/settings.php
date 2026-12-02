<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_admin_login();

$user = admin_user();
if (function_exists('fetch_user_roles')) {
    $userRoles = fetch_user_roles($pdo, (int) ($user['id'] ?? 0), (string) ($user['role'] ?? ''));
    if (!array_intersect(['owner', 'admin'], $userRoles)) {
        http_response_code(403);
        exit('Forbidden');
    }
}

$pdo->exec("CREATE TABLE IF NOT EXISTS settings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    setting_key VARCHAR(100) UNIQUE NOT NULL,
    setting_value TEXT,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)");

$defaultSettings = [
    'cashfree_enabled' => '0',
    'cashfree_environment' => 'sandbox',
    'cashfree_api_version' => '2023-08-01',
    'cashfree_app_id' => '',
    'cashfree_secret_key' => '',
    'cashfree_webhook_secret' => '',
    'cashfree_return_url' => '',
    'cashfree_notify_url' => '',
];

$seedStmt = $pdo->prepare('INSERT IGNORE INTO settings (setting_key, setting_value) VALUES (:k, :v)');
foreach ($defaultSettings as $key => $val) {
    $seedStmt->execute(['k' => $key, 'v' => $val]);
}

function load_cashfree_settings(PDO $pdo, array $defaults): array
{
    $keys = array_keys($defaults);
    $placeholders = implode(',', array_fill(0, count($keys), '?'));
    $stmt = $pdo->prepare("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ($placeholders)");
    $stmt->execute($keys);
    $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

    $result = $defaults;
    foreach ($rows as $k => $v) {
        if (array_key_exists($k, $result)) {
            $result[$k] = (string) ($v ?? '');
        }
    }
    return $result;
}

function cashfree_missing_requirements(array $cfg): array
{
    $missing = [];
    if (trim((string) ($cfg['cashfree_app_id'] ?? '')) === '') {
        $missing[] = 'App ID (Client ID)';
    }
    if (trim((string) ($cfg['cashfree_secret_key'] ?? '')) === '') {
        $missing[] = 'Secret Key';
    }
    if (!in_array((string) ($cfg['cashfree_environment'] ?? ''), ['sandbox', 'production'], true)) {
        $missing[] = 'Environment (Sandbox or Production)';
    }
    if (trim((string) ($cfg['cashfree_api_version'] ?? '')) === '') {
        $missing[] = 'API Version';
    }
    $returnUrl = trim((string) ($cfg['cashfree_return_url'] ?? ''));
    if ($returnUrl === '' || !filter_var($returnUrl, FILTER_VALIDATE_URL)) {
        $missing[] = 'Valid Return URL (http:// or https://)';
    }
    return $missing;
}

$current = load_cashfree_settings($pdo, $defaultSettings);
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Your session expired. Please reload the page and try again.';
    } else {
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'toggle-cashfree') {
            $requested = (string) ($_POST['cashfree_enabled'] ?? '0') === '1' ? '1' : '0';
            $missing = cashfree_missing_requirements($current);

            if ($requested === '1' && !empty($missing)) {
                $pdo->prepare("UPDATE settings SET setting_value = '0' WHERE setting_key = 'cashfree_enabled'")->execute();
                $error = 'Cannot enable Cashfree gateway. Missing required configuration: ' . implode(', ', $missing) . '.';
            } else {
                $pdo->prepare("UPDATE settings SET setting_value = :v WHERE setting_key = 'cashfree_enabled'")
                    ->execute(['v' => $requested]);
                $success = $requested === '1'
                    ? 'Cashfree payment gateway is now enabled.'
                    : 'Cashfree payment gateway has been disabled.';
            }
            $current = load_cashfree_settings($pdo, $defaultSettings);
        } elseif ($action === 'save-cashfree-settings') {
            $env = (string) ($_POST['cashfree_environment'] ?? 'sandbox');
            if (!in_array($env, ['sandbox', 'production'], true)) {
                $env = 'sandbox';
            }

            $appId = trim((string) ($_POST['cashfree_app_id'] ?? ''));
            $secretInput = trim((string) ($_POST['cashfree_secret_key'] ?? ''));
            $secretKey = $secretInput !== '' ? $secretInput : $current['cashfree_secret_key'];

            $webhookInput = trim((string) ($_POST['cashfree_webhook_secret'] ?? ''));
            $webhookSecret = $webhookInput !== '' ? $webhookInput : $current['cashfree_webhook_secret'];

            $apiVersion = trim((string) ($_POST['cashfree_api_version'] ?? '2023-08-01'));
            if ($apiVersion === '') {
                $apiVersion = '2023-08-01';
            }

            $returnUrl = trim((string) ($_POST['cashfree_return_url'] ?? ''));
            $notifyUrl = trim((string) ($_POST['cashfree_notify_url'] ?? ''));
            $requestedEnabled = isset($_POST['cashfree_enabled']) && $_POST['cashfree_enabled'] === '1' ? '1' : '0';

            if ($notifyUrl !== '' && !filter_var($notifyUrl, FILTER_VALIDATE_URL)) {
                $error = 'Notify (Webhook) URL must be a valid URL starting with http:// or https://.';
            } else {
                $candidate = [
                    'cashfree_environment' => $env,
                    'cashfree_api_version' => $apiVersion,
                    'cashfree_app_id' => $appId,
                    'cashfree_secret_key' => $secretKey,
                    'cashfree_webhook_secret' => $webhookSecret,
                    'cashfree_return_url' => $returnUrl,
                    'cashfree_notify_url' => $notifyUrl,
                ];

                $missing = cashfree_missing_requirements($candidate);
                $finalEnabled = ($requestedEnabled === '1' && empty($missing)) ? '1' : '0';
                if (!empty($missing)) {
                    $finalEnabled = '0';
                }
                $candidate['cashfree_enabled'] = $finalEnabled;

                try {
                    $upsert = $pdo->prepare(
                        'INSERT INTO settings (setting_key, setting_value)
                         VALUES (:k, :v)
                         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
                    );
                    foreach ($candidate as $k => $v) {
                        $upsert->execute(['k' => $k, 'v' => $v]);
                    }

                    $current = load_cashfree_settings($pdo, $defaultSettings);

                    if ($requestedEnabled === '1' && !empty($missing)) {
                        $error = 'Settings were saved, but Cashfree could not be enabled because the following required fields are missing or invalid: ' . implode(', ', $missing) . '.';
                    } else {
                        $success = $finalEnabled === '1'
                            ? 'Cashfree settings saved and gateway enabled.'
                            : 'Cashfree settings saved (gateway is disabled).';
                    }
                } catch (Throwable $exception) {
                    $error = 'Could not save Cashfree settings: ' . $exception->getMessage();
                }
            }
        } else {
            $error = 'Invalid request.';
        }
    }
}

$missingRequirements = cashfree_missing_requirements($current);
$canEnable = empty($missingRequirements);
$isEnabled = $current['cashfree_enabled'] === '1' && $canEnable;
$hasSecretSaved = trim($current['cashfree_secret_key']) !== '';
$hasWebhookSecretSaved = trim($current['cashfree_webhook_secret']) !== '';
$curlAvailable = extension_loaded('curl');
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Settings — SIBA ERP Admin</title>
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
                    <span class="eyebrow">My Account &amp; Integrations</span>
                    <h1>Settings</h1>
                    <p>Configure and control the Cashfree Payment Gateway for online fee and admission payments.</p>
                </div>
            </div>
        </section>

        <?php if ($error !== ''): ?>
            <div class="notice error" role="alert"><p><?= e($error) ?></p></div>
        <?php endif; ?>
        <?php if ($success !== ''): ?>
            <div class="notice success" role="status"><p><?= e($success) ?></p></div>
        <?php endif; ?>

        <section class="panel stack" style="padding:1.5rem;max-width:860px;gap:1.25rem;">
            <div class="toolbar" style="justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem;">
                <div>
                    <h2 style="margin:0;">Cashfree Payment Gateway</h2>
                    <p class="muted" style="margin:.25rem 0 0;">
                        Status:
                        <strong style="color:<?= $isEnabled ? '#15803d' : '#b91c1c' ?>;">
                            <?= $isEnabled ? 'Enabled (' . strtoupper(e($current['cashfree_environment'])) . ')' : 'Disabled' ?>
                        </strong>
                        &middot;
                        PHP cURL:
                        <strong style="color:<?= $curlAvailable ? '#15803d' : '#b91c1c' ?>;">
                            <?= $curlAvailable ? 'Available' : 'Missing' ?>
                        </strong>
                    </p>
                </div>

                <form method="post" style="margin:0;">
                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="toggle-cashfree">
                    <input type="hidden" name="cashfree_enabled" value="<?= $isEnabled ? '0' : '1' ?>">
                    <button
                        type="submit"
                        class="btn <?= $isEnabled ? 'btn-outline-danger' : 'btn-primary' ?>"
                        <?= (!$isEnabled && !$canEnable) ? 'disabled title="Complete all required Cashfree fields before enabling"' : '' ?>
                    >
                        <?= $isEnabled ? 'Disable Gateway' : 'Enable Gateway' ?>
                    </button>
                </form>
            </div>

            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:1rem;">
                <div style="font-weight:600;margin-bottom:.5rem;">Readiness Checklist (required to enable)</div>
                <div style="display:flex;flex-wrap:wrap;gap:.5rem 1.25rem;font-size:.9rem;">
                    <span><?= trim($current['cashfree_app_id']) !== '' ? '✅' : '❌' ?> App ID</span>
                    <span><?= $hasSecretSaved ? '✅' : '❌' ?> Secret Key</span>
                    <span><?= in_array($current['cashfree_environment'], ['sandbox', 'production'], true) ? '✅' : '❌' ?> Environment</span>
                    <span><?= trim($current['cashfree_api_version']) !== '' ? '✅' : '❌' ?> API Version</span>
                    <span><?= filter_var($current['cashfree_return_url'], FILTER_VALIDATE_URL) ? '✅' : '❌' ?> Return URL</span>
                </div>
                <?php if (!$canEnable): ?>
                    <p class="muted" style="margin:.6rem 0 0;color:#b91c1c;font-size:.88rem;">
                        Gateway cannot be enabled until all required fields above are configured and saved.
                    </p>
                <?php endif; ?>
            </div>

            <form method="post" id="cashfreeSettingsForm" class="stack" style="gap:1rem;">
                <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="save-cashfree-settings">

                <div class="field-grid">
                    <div>
                        <label for="cashfree_environment">Environment *</label>
                        <select id="cashfree_environment" name="cashfree_environment" required>
                            <option value="sandbox" <?= $current['cashfree_environment'] === 'sandbox' ? 'selected' : '' ?>>Sandbox (Testing)</option>
                            <option value="production" <?= $current['cashfree_environment'] === 'production' ? 'selected' : '' ?>>Production (Live)</option>
                        </select>
                    </div>

                    <div>
                        <label for="cashfree_api_version">API Version *</label>
                        <input
                            type="text"
                            id="cashfree_api_version"
                            name="cashfree_api_version"
                            value="<?= e($current['cashfree_api_version']) ?>"
                            placeholder="2023-08-01"
                            required
                        >
                    </div>

                    <div>
                        <label for="cashfree_app_id">App ID (Client ID) *</label>
                        <input
                            type="text"
                            id="cashfree_app_id"
                            name="cashfree_app_id"
                            value="<?= e($current['cashfree_app_id']) ?>"
                            placeholder="CF..."
                            autocomplete="off"
                        >
                    </div>

                    <div>
                        <label for="cashfree_secret_key">
                            Secret Key *
                            <span class="muted" style="font-weight:400;">
                                (<?= $hasSecretSaved ? 'Saved — leave blank to keep existing' : 'Not set' ?>)
                            </span>
                        </label>
                        <input
                            type="password"
                            id="cashfree_secret_key"
                            name="cashfree_secret_key"
                            value=""
                            placeholder="<?= $hasSecretSaved ? '•••••••••••• (leave blank to keep)' : 'Enter Cashfree Secret Key' ?>"
                            autocomplete="new-password"
                        >
                    </div>

                    <div>
                        <label for="cashfree_return_url">Return URL *</label>
                        <input
                            type="url"
                            id="cashfree_return_url"
                            name="cashfree_return_url"
                            value="<?= e($current['cashfree_return_url']) ?>"
                            placeholder="https://yourdomain.com/payment-return.php?order_id={order_id}"
                        >
                    </div>

                    <div>
                        <label for="cashfree_notify_url">Notify / Webhook URL (Optional)</label>
                        <input
                            type="url"
                            id="cashfree_notify_url"
                            name="cashfree_notify_url"
                            value="<?= e($current['cashfree_notify_url']) ?>"
                            placeholder="https://yourdomain.com/erp/api/v1/payments/cashfree/webhook"
                        >
                    </div>

                    <div class="full-col">
                        <label for="cashfree_webhook_secret">
                            Webhook Secret (Optional)
                            <span class="muted" style="font-weight:400;">
                                (<?= $hasWebhookSecretSaved ? 'Saved — leave blank to keep existing' : 'Defaults to Secret Key if blank' ?>)
                            </span>
                        </label>
                        <input
                            type="password"
                            id="cashfree_webhook_secret"
                            name="cashfree_webhook_secret"
                            value=""
                            placeholder="<?= $hasWebhookSecretSaved ? '•••••••••••• (leave blank to keep)' : 'Optional separate webhook signing secret' ?>"
                            autocomplete="new-password"
                        >
                    </div>
                </div>

                <div style="display:flex;align-items:center;gap:.65rem;padding:.75rem 1rem;border:1px solid #e2e8f0;border-radius:8px;background:#fff;">
                    <input
                        type="checkbox"
                        id="cashfree_enabled_checkbox"
                        name="cashfree_enabled"
                        value="1"
                        <?= $isEnabled ? 'checked' : '' ?>
                        style="width:18px;height:18px;"
                    >
                    <label for="cashfree_enabled_checkbox" style="margin:0;cursor:pointer;font-weight:600;">
                        Enable Cashfree Payment Gateway
                    </label>
                    <span id="enableHint" class="muted" style="font-size:.85rem;margin-left:auto;"></span>
                </div>

                <div style="display:flex;gap:.75rem;align-items:center;">
                    <button type="submit" class="btn btn-primary">Save Settings</button>
                </div>
            </form>
        </section>
    </main>
</div>

<script>
(() => {
    const hasSavedSecret = <?= $hasSecretSaved ? 'true' : 'false' ?>;
    const appId = document.getElementById('cashfree_app_id');
    const secretKey = document.getElementById('cashfree_secret_key');
    const env = document.getElementById('cashfree_environment');
    const apiVer = document.getElementById('cashfree_api_version');
    const returnUrl = document.getElementById('cashfree_return_url');
    const enableBox = document.getElementById('cashfree_enabled_checkbox');
    const hint = document.getElementById('enableHint');

    const isValidHttpUrl = (val) => {
        try {
            const u = new URL(val);
            return u.protocol === 'http:' || u.protocol === 'https:';
        } catch {
            return false;
        }
    };

    const syncEnableState = () => {
        const ready =
            appId.value.trim() !== '' &&
            (secretKey.value.trim() !== '' || hasSavedSecret) &&
            (env.value === 'sandbox' || env.value === 'production') &&
            apiVer.value.trim() !== '' &&
            isValidHttpUrl(returnUrl.value.trim());

        enableBox.disabled = !ready;
        if (!ready) {
            enableBox.checked = false;
            hint.textContent = 'Fill App ID, Secret Key, API Version & valid Return URL to enable.';
            hint.style.color = '#b91c1c';
        } else {
            hint.textContent = 'All required fields present.';
            hint.style.color = '#15803d';
        }
    };

    [appId, secretKey, env, apiVer, returnUrl].forEach((el) => {
        el.addEventListener('input', syncEnableState);
        el.addEventListener('change', syncEnableState);
    });
    syncEnableState();
})();
</script>
</body>
</html>
