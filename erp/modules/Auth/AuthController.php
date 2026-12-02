<?php

declare(strict_types=1);

namespace modules\Auth;

use core\Auth;
use core\Controller;
use core\Request;

class AuthController extends Controller
{
    public function login(): void
    {
        $payload = Request::json();
        $identifier = trim((string) ($payload['identifier'] ?? ''));
        if ($identifier === '') {
            $identifier = trim((string) ($payload['email'] ?? $payload['phone'] ?? ''));
        }
        $password = (string) ($payload['password'] ?? '');

        if ($identifier === '' || $password === '') {
            $this->fail('Email or phone and password are required', 422);
            return;
        }

        $email = $identifier;
        if (filter_var($identifier, FILTER_VALIDATE_EMAIL) === false) {
            $phone = preg_replace('/\D+/', '', $identifier);
            if ($phone === '' || strlen($phone) > 15) {
                $this->fail('Email or phone and password are required', 422);
                return;
            }

            $stmt = $this->pdo->prepare(
                'SELECT u.email
                 FROM parents p
                 JOIN users u ON u.id = p.user_id
                 WHERE p.phone = :phone AND u.is_active = 1
                 LIMIT 1'
            );
            $stmt->execute(['phone' => $phone]);
            $email = (string) ($stmt->fetchColumn() ?: '');
        }

        $config = require dirname(__DIR__, 2) . '/config/config.php';
        $auth = new Auth($this->pdo, $config['auth']);
        $result = $auth->login($email, $password);

        if ($result === null) {
            $this->fail('Invalid credentials', 401);
            return;
        }

        $this->ok($result, 'Login successful');
    }

    public function me(array $context): void
    {
        $this->ok(['user' => $context['user'] ?? null], 'Current user');
    }
}
