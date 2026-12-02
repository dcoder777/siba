<?php

declare(strict_types=1);

namespace core;

use PDO;

final class TeacherAccess
{
    public static function isScopedTeacher(array $context): bool
    {
        $user = $context['user'] ?? [];
        $roles = $user['roles'] ?? [$user['role_name'] ?? ''];
        if (!is_array($roles)) {
            $roles = [$roles];
        }

        return in_array('teacher', $roles, true)
            && !array_intersect(['admin', 'owner'], $roles);
    }

    public static function canAccessStudent(PDO $pdo, int $userId, int $studentId): bool
    {
        $stmt = $pdo->prepare(
            "SELECT 1
             FROM student_enrollments se
             JOIN students student_scope
               ON student_scope.id = se.student_id AND student_scope.deleted_at IS NULL
             JOIN teacher_class_assignments tca
               ON tca.teacher_user_id = :user_id
              AND tca.is_active = 1
              AND tca.class_name = se.class_name
              AND (tca.section_name = '' OR tca.section_name = COALESCE(NULLIF(TRIM(se.section_name), ''), 'A'))
             WHERE se.student_id = :student_id AND se.is_current = 1
             LIMIT 1"
        );
        $stmt->execute(['user_id' => $userId, 'student_id' => $studentId]);

        return (bool) $stmt->fetchColumn();
    }

    public static function canAccessClassAssignment(
        PDO $pdo,
        int $userId,
        string $className,
        ?string $sectionName
    ): bool {
        $where = 'teacher_user_id = :user_id AND is_active = 1 AND class_name = :class_name';
        $params = ['user_id' => $userId, 'class_name' => $className];
        if ($sectionName === null || trim($sectionName) === '') {
            $where .= " AND section_name = ''";
        } else {
            $where .= " AND (section_name = '' OR section_name = :section_name)";
            $params['section_name'] = $sectionName;
        }

        $stmt = $pdo->prepare('SELECT 1 FROM teacher_class_assignments WHERE ' . $where . ' LIMIT 1');
        $stmt->execute($params);

        return (bool) $stmt->fetchColumn();
    }
}
