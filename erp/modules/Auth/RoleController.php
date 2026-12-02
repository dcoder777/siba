<?php

declare(strict_types=1);

namespace modules\Auth;

use core\Controller;
use core\Request;

class RoleController extends Controller
{
    public function list(): void
    {
        $roles = $this->pdo->query('SELECT id, name FROM roles ORDER BY name')->fetchAll();
        $this->ok(['roles' => $roles], 'Available roles');
    }

    public function myRoles(array $context): void
    {
        $userId = (int) ($context['user']['id'] ?? 0);
        $roleData = $this->roleData($userId);
        if ($roleData === null) {
            $this->fail('User not found', 404);
            return;
        }
        $this->ok($roleData, 'Current user roles');
    }

    public function getUserRoles(array $params): void
    {
        $userId = filter_var($params['id'] ?? null, FILTER_VALIDATE_INT);
        if ($userId === false || $userId <= 0) {
            $this->fail('Invalid user ID', 422);
            return;
        }
        $roleData = $this->roleData($userId);
        if ($roleData === null) {
            $this->fail('User not found', 404);
            return;
        }
        $this->ok($roleData, 'User roles');
    }

    public function updateUserRoles(array $params): void
    {
        $userId = filter_var($params['id'] ?? null, FILTER_VALIDATE_INT);
        $payload = Request::json();
        $unsupported = array_diff(array_keys($payload), ['primary_role_id', 'role_ids']);
        if ($userId === false || $userId <= 0 || !$payload || $unsupported) {
            $this->fail('A valid role update is required', 422);
            return;
        }

        $userStmt = $this->pdo->prepare(
            'SELECT u.role_id, r.name AS primary_role
             FROM users u JOIN roles r ON r.id = u.role_id
             WHERE u.id = :user_id LIMIT 1'
        );
        $userStmt->execute(['user_id' => $userId]);
        $target = $userStmt->fetch();
        if (!$target) {
            $this->fail('User not found', 404);
            return;
        }

        $newPrimaryRoleId = (int) $target['role_id'];
        if (array_key_exists('primary_role_id', $payload)) {
            $newPrimaryRoleId = filter_var($payload['primary_role_id'], FILTER_VALIDATE_INT);
            if ($newPrimaryRoleId === false || $newPrimaryRoleId <= 0) {
                $this->fail('Invalid primary role ID', 422);
                return;
            }
        }

        $roleIds = null;
        if (array_key_exists('role_ids', $payload)) {
            if (!is_array($payload['role_ids'])) {
                $this->fail('role_ids must be an array', 422);
                return;
            }
            $roleIds = [];
            foreach ($payload['role_ids'] as $roleId) {
                $validatedRoleId = filter_var($roleId, FILTER_VALIDATE_INT);
                if ($validatedRoleId === false || $validatedRoleId <= 0) {
                    $this->fail('Each role ID must be a positive integer', 422);
                    return;
                }
                $roleIds[] = $validatedRoleId;
            }
            $roleIds = array_values(array_unique($roleIds));
        }
        if ($roleIds === null && !array_key_exists('primary_role_id', $payload)) {
            $this->fail('Provide primary_role_id or role_ids', 422);
            return;
        }

        $allRoleIds = array_values(array_unique(array_merge([$newPrimaryRoleId], $roleIds ?? [])));
        $placeholders = implode(',', array_fill(0, count($allRoleIds), '?'));
        $roleCheck = $this->pdo->prepare("SELECT id FROM roles WHERE id IN ($placeholders)");
        $roleCheck->execute($allRoleIds);
        if (count($roleCheck->fetchAll()) !== count($allRoleIds)) {
            $this->fail('One or more role IDs do not exist', 422);
            return;
        }
        if ($target['primary_role'] === 'owner') {
            $newPrimaryCheck = $this->pdo->prepare('SELECT name FROM roles WHERE id = :id');
            $newPrimaryCheck->execute(['id' => $newPrimaryRoleId]);
            if ($newPrimaryCheck->fetchColumn() !== 'owner') {
                $this->fail('The primary owner role cannot be removed', 409);
                return;
            }
        }

        $this->pdo->beginTransaction();
        try {
            if ($newPrimaryRoleId !== (int) $target['role_id']) {
                $this->pdo->prepare(
                    'UPDATE users SET role_id = :role_id, updated_at = NOW() WHERE id = :user_id'
                )->execute(['role_id' => $newPrimaryRoleId, 'user_id' => $userId]);
            }
            if ($roleIds !== null) {
                $this->pdo->prepare(
                    'UPDATE user_role_assignments SET is_active = 0, updated_at = NOW()
                     WHERE user_id = :user_id'
                )->execute(['user_id' => $userId]);
                $assignment = $this->pdo->prepare(
                    'INSERT INTO user_role_assignments (user_id, role_id, is_active, created_at, updated_at)
                     VALUES (:user_id, :role_id, 1, NOW(), NOW())
                     ON DUPLICATE KEY UPDATE is_active = VALUES(is_active), updated_at = NOW()'
                );
                foreach ($roleIds as $roleId) {
                    $assignment->execute(['user_id' => $userId, 'role_id' => $roleId]);
                }
            }
            $this->pdo->commit();
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }

        $this->ok($this->roleData($userId) ?? [], 'User roles updated');
    }

    private function roleData(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.role_id, r.name AS primary_role
             FROM users u JOIN roles r ON r.id = u.role_id
             WHERE u.id = :user_id LIMIT 1'
        );
        $stmt->execute(['user_id' => $userId]);
        $user = $stmt->fetch();
        if (!$user) {
            return null;
        }

        $assignedStmt = $this->pdo->prepare(
            'SELECT r.id, r.name
             FROM user_role_assignments ura
             JOIN roles r ON r.id = ura.role_id
             WHERE ura.user_id = :user_id AND ura.is_active = 1
             ORDER BY r.name'
        );
        $assignedStmt->execute(['user_id' => $userId]);
        $assigned = $assignedStmt->fetchAll();
        $moduleStmt = $this->pdo->prepare(
            'SELECT module_key FROM user_module_access
             WHERE user_id = :user_id AND can_access = 1
             ORDER BY module_key'
        );
        $moduleStmt->execute(['user_id' => $userId]);

        $roles = [$user['primary_role']];
        foreach ($assigned as $role) {
            $roles[] = (string) $role['name'];
        }

        return [
            'user_id' => (int) $user['id'],
            'primary_role' => [
                'id' => (int) $user['role_id'],
                'name' => (string) $user['primary_role'],
            ],
            'assigned_roles' => array_map(
                static fn(array $role): array => ['id' => (int) $role['id'], 'name' => (string) $role['name']],
                $assigned
            ),
            'roles' => array_values(array_unique($roles)),
            'module_access' => $moduleStmt->fetchAll(\PDO::FETCH_COLUMN),
        ];
    }
}
