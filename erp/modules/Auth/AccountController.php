<?php

declare(strict_types=1);

namespace modules\Auth;

use core\Controller;
use core\Request;

class AccountController extends Controller
{
    public function updateProfile(array $context): void
    {
        $userId = (int) ($context['user']['id'] ?? 0);
        $payload = Request::json();
        $unsupported = array_diff(array_keys($payload), ['name', 'email', 'phone']);
        if ($userId <= 0 || !$payload || $unsupported) {
            $this->fail('A valid profile update is required', 422);
            return;
        }

        $stmt = $this->pdo->prepare(
            'SELECT u.name, u.email, p.id AS parent_id, p.phone
             FROM users u
             LEFT JOIN parents p ON p.user_id = u.id
             WHERE u.id = :user_id
             LIMIT 1'
        );
        $stmt->execute(['user_id' => $userId]);
        $current = $stmt->fetch();
        if (!$current) {
            $this->fail('User not found', 404);
            return;
        }

        $name = $current['name'];
        if (array_key_exists('name', $payload)) {
            if (!is_string($payload['name'])) {
                $this->fail('Name must be text', 422);
                return;
            }
            $name = trim($payload['name']);
        }
        $email = $current['email'];
        if (array_key_exists('email', $payload)) {
            if (!is_string($payload['email'])) {
                $this->fail('Email must be text', 422);
                return;
            }
            $email = trim($payload['email']);
        }
        $phone = $current['phone'];
        if (array_key_exists('phone', $payload)) {
            if (!$current['parent_id'] || !is_string($payload['phone'])) {
                $this->fail('Phone can only be updated for a linked parent account', 422);
                return;
            }
            $phone = preg_replace('/\D+/', '', $payload['phone']);
            if (strlen($phone) < 10 || strlen($phone) > 15) {
                $this->fail('Enter a valid phone number', 422);
                return;
            }
        }

        $maxNameLength = $current['parent_id'] ? 100 : 120;
        $maxEmailLength = $current['parent_id'] ? 100 : 120;
        if ($name === '' || strlen($name) > $maxNameLength) {
            $this->fail('Name is required and must be within the supported length', 422);
            return;
        }
        if (strlen($email) > $maxEmailLength || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->fail('Enter a valid email address', 422);
            return;
        }

        $duplicateEmail = $this->pdo->prepare(
            'SELECT id FROM users WHERE email = :email AND id <> :user_id LIMIT 1'
        );
        $duplicateEmail->execute(['email' => $email, 'user_id' => $userId]);
        if ($duplicateEmail->fetchColumn()) {
            $this->fail('That email address is already in use', 409);
            return;
        }
        if (array_key_exists('phone', $payload)) {
            $duplicatePhone = $this->pdo->prepare(
                'SELECT id FROM parents WHERE phone = :phone AND id <> :parent_id LIMIT 1'
            );
            $duplicatePhone->execute(['phone' => $phone, 'parent_id' => (int) $current['parent_id']]);
            if ($duplicatePhone->fetchColumn()) {
                $this->fail('That phone number is already in use', 409);
                return;
            }
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                'UPDATE users SET name = :name, email = :email, updated_at = NOW() WHERE id = :user_id'
            )->execute(['name' => $name, 'email' => $email, 'user_id' => $userId]);
            if ($current['parent_id']) {
                $this->pdo->prepare(
                    'UPDATE parents SET name = :name, email = :email, phone = :phone WHERE id = :parent_id'
                )->execute([
                    'name' => $name,
                    'email' => $email,
                    'phone' => $phone,
                    'parent_id' => (int) $current['parent_id'],
                ]);
            }
            $this->pdo->commit();
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }

        $this->ok([
            'user' => ['id' => $userId, 'name' => $name, 'email' => $email],
            'phone' => $current['parent_id'] ? $phone : null,
        ], 'Profile updated');
    }

    public function updatePassword(array $context): void
    {
        $userId = (int) ($context['user']['id'] ?? 0);
        $payload = Request::json();
        $currentPassword = $payload['current_password'] ?? null;
        $newPassword = $payload['new_password'] ?? null;
        if ($userId <= 0 || !is_string($currentPassword) || !is_string($newPassword)) {
            $this->fail('Current and new passwords are required', 422);
            return;
        }
        if (strlen($newPassword) < 8 || strlen($newPassword) > 72) {
            $this->fail('New password must be between 8 and 72 characters', 422);
            return;
        }

        $stmt = $this->pdo->prepare('SELECT password_hash FROM users WHERE id = :user_id AND is_active = 1');
        $stmt->execute(['user_id' => $userId]);
        $currentHash = $stmt->fetchColumn();
        if (!$currentHash || !password_verify($currentPassword, (string) $currentHash)) {
            $this->fail('Current password is incorrect', 401);
            return;
        }

        $token = Request::bearerToken();
        if ($token === null) {
            $this->fail('Unauthorized', 401);
            return;
        }
        if (!$this->replacePassword($userId, $newPassword, hash('sha256', $token))) {
            $this->fail('Unable to update password', 500);
            return;
        }
        $this->ok([], 'Password updated');
    }

    public function forgotPassword(): void
    {
        $payload = Request::json();
        $email = is_string($payload['email'] ?? null) ? trim($payload['email']) : '';
        $genericResponse = ['accepted' => true];

        if ($email === '' || strlen($email) > 120 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->ok($genericResponse, 'If the account exists, password reset instructions will be sent', 202);
            return;
        }

        $stmt = $this->pdo->prepare(
            'SELECT id, name, email FROM users WHERE LOWER(email) = LOWER(:email) AND is_active = 1 LIMIT 1'
        );
        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch();
        if (!$user) {
            $this->ok($genericResponse, 'If the account exists, password reset instructions will be sent', 202);
            return;
        }

        $limitStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM api_password_resets
             WHERE user_id = :user_id AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)'
        );
        $limitStmt->execute(['user_id' => (int) $user['id']]);
        if ((int) $limitStmt->fetchColumn() >= 3) {
            $this->ok($genericResponse, 'If the account exists, password reset instructions will be sent', 202);
            return;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $codeHash = password_hash($code, PASSWORD_DEFAULT);
        if ($codeHash === false) {
            $this->fail('Unable to create a password reset code', 500);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                'UPDATE api_password_resets SET used_at = NOW()
                 WHERE user_id = :user_id AND used_at IS NULL'
            )->execute(['user_id' => (int) $user['id']]);
            $this->pdo->prepare(
                'INSERT INTO api_password_resets (user_id, code_hash, expires_at)
                 VALUES (:user_id, :code_hash, DATE_ADD(NOW(), INTERVAL 15 MINUTE))'
            )->execute(['user_id' => (int) $user['id'], 'code_hash' => $codeHash]);
            $resetId = (int) $this->pdo->lastInsertId();
            $this->pdo->commit();
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }

        $headers = "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nFrom: noreply@sibapublicschool.com\r\n";
        $message = "Hello {$user['name']},\n\n"
            . "Your password reset code is {$code}. It expires in 15 minutes. "
            . "If you did not request this, you can ignore this email.";
        $sent = mail((string) $user['email'], 'SIBA password reset code', $message, $headers);
        if (!$sent) {
            $this->pdo->prepare('UPDATE api_password_resets SET used_at = NOW() WHERE id = :id')
                ->execute(['id' => $resetId]);
            error_log('Password reset email delivery failed for user id ' . (int) $user['id']);
        }

        $this->ok($genericResponse, 'If the account exists, password reset instructions will be sent', 202);
    }

    public function resetPassword(): void
    {
        $payload = Request::json();
        $email = is_string($payload['email'] ?? null) ? trim($payload['email']) : '';
        $code = $payload['code'] ?? null;
        $newPassword = $payload['new_password'] ?? null;
        if (!is_string($code) || preg_match('/^\d{6}$/', $code) !== 1) {
            $this->fail('A valid six-digit reset code is required', 422);
            return;
        }
        if (!is_string($newPassword) || strlen($newPassword) < 8 || strlen($newPassword) > 72) {
            $this->fail('New password must be between 8 and 72 characters', 422);
            return;
        }
        if ($email === '' || strlen($email) > 120 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->fail('Invalid or expired reset code', 400);
            return;
        }

        $stmt = $this->pdo->prepare(
            'SELECT r.id, r.user_id, r.code_hash
             FROM api_password_resets r
             JOIN users u ON u.id = r.user_id
             WHERE LOWER(u.email) = LOWER(:email)
               AND u.is_active = 1
               AND r.used_at IS NULL
               AND r.expires_at > NOW()
               AND r.attempts < 5
             ORDER BY r.created_at DESC
             LIMIT 1'
        );
        $stmt->execute(['email' => $email]);
        $reset = $stmt->fetch();
        if (!$reset) {
            $this->fail('Invalid or expired reset code', 400);
            return;
        }

        if (!password_verify($code, $reset['code_hash'])) {
            $this->pdo->prepare(
                'UPDATE api_password_resets
                     SET used_at = IF(attempts >= 4, NOW(), used_at),
                         attempts = attempts + 1
                 WHERE id = :id'
            )->execute(['id' => (int) $reset['id']]);
            $this->fail('Invalid or expired reset code', 400);
            return;
        }

        if (!$this->replacePassword((int) $reset['user_id'], $newPassword)) {
            $this->fail('Unable to update password', 500);
            return;
        }
        $this->ok(['requires_login' => true], 'Password reset successful. Please sign in again.');
    }

    private function replacePassword(int $userId, string $password, ?string $preserveTokenHash = null): bool
    {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        if ($hash === false) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                'UPDATE users SET password_hash = :password_hash, updated_at = NOW() WHERE id = :user_id'
            )->execute(['password_hash' => $hash, 'user_id' => $userId]);
            $this->pdo->prepare('UPDATE parents SET password = :password WHERE user_id = :user_id')
                ->execute(['password' => $hash, 'user_id' => $userId]);
            $this->pdo->prepare('UPDATE admins SET password = :password WHERE user_id = :user_id')
                ->execute(['password' => $hash, 'user_id' => $userId]);

            if ($preserveTokenHash === null) {
                $this->pdo->prepare('DELETE FROM api_tokens WHERE user_id = :user_id')
                    ->execute(['user_id' => $userId]);
            } else {
                $this->pdo->prepare(
                    'DELETE FROM api_tokens WHERE user_id = :user_id AND token <> :token'
                )->execute(['user_id' => $userId, 'token' => $preserveTokenHash]);
            }
            $this->pdo->prepare(
                'UPDATE api_password_resets SET used_at = NOW()
                 WHERE user_id = :user_id AND used_at IS NULL'
            )->execute(['user_id' => $userId]);
            $this->pdo->commit();
            return true;
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

}
