<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require_admin_login();

$user = admin_user();
$roles = fetch_user_roles($pdo, (int) ($user['id'] ?? 0), (string) ($user['role'] ?? ''));
if (!array_intersect(['owner', 'admin', 'hr'], $roles)) {
    http_response_code(403);
    exit('Forbidden');
}

$error = '';
$success = htmlspecialchars((string) ($_GET['success'] ?? ''), ENT_QUOTES, 'UTF-8');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Your session token expired. Refresh the page and try again.';
    } else {
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        $status = trim((string) ($_POST['status'] ?? ''));
        $note = trim((string) ($_POST['review_note'] ?? ''));
        if ($id === false || $id <= 0 || !in_array($status, ['approved', 'rejected'], true) || strlen($note) > 2000) {
            $error = 'Select a pending request and a valid decision.';
        } else {
            $stmt = $pdo->prepare(
                "UPDATE student_leave_requests
                 SET status = :status, review_note = :note, reviewed_by = :reviewed_by, reviewed_at = NOW()
                 WHERE id = :id AND status = 'pending'"
            );
            $stmt->execute([
                'status' => $status,
                'note' => $note !== '' ? $note : null,
                'reviewed_by' => (int) $user['id'],
                'id' => $id,
            ]);
            if ($stmt->rowCount() !== 1) {
                $error = 'The request is no longer pending or could not be found.';
            } else {
                header('Location: student-leave-requests.php?success=' . urlencode('Leave request ' . $status . '.'));
                exit;
            }
        }
    }
}

$requests = $pdo->query(
    "SELECT r.id, r.start_date, r.end_date, r.reason, r.status, r.created_at,
            s.first_name, s.last_name, s.admission_no, p.name AS parent_name, p.phone AS parent_phone
     FROM student_leave_requests r
     JOIN students s ON s.id = r.student_id
     LEFT JOIN parents p ON p.id = r.parent_id
     WHERE r.status = 'pending'
     ORDER BY r.start_date, r.id"
)->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Student Leave Requests – SIBA ERP</title>
    <link rel="stylesheet" href="../assets/vendor/bootstrap/bootstrap.min.css">
    <link rel="stylesheet" href="../assets/erp-ui.css?v=<?= filemtime(__DIR__ . '/../assets/erp-ui.css') ?>">
</head>
<body style="min-height:100vh;">
<div class="admin-layout">
    <?php $activePage = basename(__FILE__); include __DIR__ . '/_sidebar.php'; ?>
    <main class="admin-main stack" style="padding:1.5rem;">
        <section class="hero-banner">
            <div class="stack" style="gap:.4rem;">
                <span class="eyebrow">Student services</span>
                <h1>Student Leave Requests</h1>
                <p>Review leave applications submitted by parents.</p>
            </div>
        </section>
        <?php if ($error !== ''): ?>
            <div class="flash" role="alert" style="background:#fee2e2;color:#991b1b;"><?= e($error) ?></div>
        <?php endif; ?>
        <?php if ($success !== ''): ?>
            <div class="flash" role="status" style="background:#d1fae5;color:#065f46;"><?= e($success) ?></div>
        <?php endif; ?>
        <section class="panel" style="padding:1rem;overflow:auto;">
            <?php if (!$requests): ?>
                <p class="muted">There are no pending student leave requests.</p>
            <?php else: ?>
                <table class="table">
                    <thead><tr><th>Student</th><th>Parent</th><th>Dates</th><th>Reason</th><th>Decision</th></tr></thead>
                    <tbody>
                    <?php foreach ($requests as $request): ?>
                        <tr>
                            <td><strong><?= e(trim($request['first_name'] . ' ' . $request['last_name'])) ?></strong><br><span class="muted"><?= e($request['admission_no']) ?></span></td>
                            <td><?= e($request['parent_name'] ?? 'Parent') ?><br><span class="muted"><?= e($request['parent_phone'] ?? '') ?></span></td>
                            <td><?= e($request['start_date']) ?> – <?= e($request['end_date']) ?></td>
                            <td><?= nl2br(e($request['reason'])) ?></td>
                            <td>
                                <form method="post" class="stack" style="min-width:220px;">
                                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="id" value="<?= (int) $request['id'] ?>">
                                    <input type="text" name="review_note" maxlength="2000" placeholder="Optional note">
                                    <div style="display:flex;gap:.5rem;">
                                        <button class="btn btn-sm btn-primary" name="status" value="approved">Approve</button>
                                        <button class="btn btn-sm btn-outline-primary" name="status" value="rejected">Reject</button>
                                    </div>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>
    </main>
</div>
</body>
</html>
