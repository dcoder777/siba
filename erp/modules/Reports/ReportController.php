<?php

declare(strict_types=1);

namespace modules\Reports;

use core\Controller;
use core\TeacherAccess;

class ReportController extends Controller
{
    public function roleDashboard(array $context): void
    {
        $user = $context['user'] ?? [];
        $roles = $user['roles'] ?? [$user['role_name'] ?? ''];
        $roles = array_values(array_unique(array_filter($roles)));
        $metrics = [];

        if (array_intersect(['owner', 'admin'], $roles)) {
            $metrics['students'] = (int) $this->pdo->query('SELECT COUNT(*) FROM students')->fetchColumn();
            $metrics['employees'] = (int) $this->pdo->query('SELECT COUNT(*) FROM employees')->fetchColumn();
            $metrics['finance'] = $this->financeMetrics();
            $metrics['student_attendance_today'] = $this->studentAttendanceToday();
            $metrics['staff_attendance_today'] = $this->staffAttendanceToday();
            $metrics['pending_leave_requests'] = (int) $this->pdo
                ->query('SELECT COUNT(*) FROM leave_requests WHERE status = "pending"')
                ->fetchColumn();
            $metrics['admissions'] = $this->admissionMetrics();
        } else {
            if (TeacherAccess::isScopedTeacher($context)) {
                $metrics['teacher'] = $this->teacherMetrics((int) ($user['id'] ?? 0));
            }
            if (in_array('finance', $roles, true)) {
                $metrics['finance'] = $this->financeMetrics();
            }
            if (in_array('hr', $roles, true)) {
                $metrics['employees'] = (int) $this->pdo->query('SELECT COUNT(*) FROM employees')->fetchColumn();
                $metrics['staff_attendance_today'] = $this->staffAttendanceToday();
                $metrics['pending_leave_requests'] = (int) $this->pdo
                    ->query('SELECT COUNT(*) FROM leave_requests WHERE status = "pending"')
                    ->fetchColumn();
            }
            if (in_array('parent', $roles, true)) {
                $parentStmt = $this->pdo->prepare('SELECT id FROM parents WHERE user_id = :user_id LIMIT 1');
                $parentStmt->execute(['user_id' => (int) ($user['id'] ?? 0)]);
                $parentId = $parentStmt->fetchColumn();
                $metrics['applications'] = ['total' => 0, 'by_status' => []];
                if ($parentId) {
                    $applicationStmt = $this->pdo->prepare(
                        'SELECT status, COUNT(*) AS total
                         FROM applications
                         WHERE parent_id = :parent_id
                         GROUP BY status'
                    );
                    $applicationStmt->execute(['parent_id' => (int) $parentId]);
                    foreach ($applicationStmt->fetchAll() as $row) {
                        $count = (int) $row['total'];
                        $metrics['applications']['total'] += $count;
                        $metrics['applications']['by_status'][(string) $row['status']] = $count;
                    }
                }
            }
        }

        $this->ok([
            'user' => [
                'id' => (int) ($user['id'] ?? 0),
                'name' => $user['name'] ?? '',
                'email' => $user['email'] ?? '',
                'role' => $user['role_name'] ?? '',
            ],
            'roles' => $roles,
            'metrics' => $metrics,
        ], 'Dashboard data');
    }

    private function teacherMetrics(int $userId): array
    {
        $mappingStmt = $this->pdo->prepare(
            'SELECT class_name, section_name
             FROM teacher_class_assignments
             WHERE teacher_user_id = :user_id AND is_active = 1
             ORDER BY class_name, section_name'
        );
        $mappingStmt->execute(['user_id' => $userId]);
        $classes = $mappingStmt->fetchAll();

        $studentStmt = $this->pdo->prepare(
            "SELECT COUNT(DISTINCT s.id)
             FROM students s
             JOIN student_enrollments se ON se.student_id = s.id
             JOIN teacher_class_assignments tca
               ON tca.teacher_user_id = :user_id
              AND tca.is_active = 1
              AND tca.class_name = se.class_name
              AND (tca.section_name = '' OR tca.section_name = COALESCE(NULLIF(TRIM(se.section_name), ''), 'A'))
             WHERE s.deleted_at IS NULL AND se.is_current = 1 AND se.status = 'active'"
        );
        $studentStmt->execute(['user_id' => $userId]);
        $students = (int) $studentStmt->fetchColumn();

        $attendanceStmt = $this->pdo->prepare(
            "SELECT COUNT(DISTINCT s.id)
             FROM students s
             JOIN student_enrollments se ON se.student_id = s.id
             JOIN teacher_class_assignments tca
               ON tca.teacher_user_id = :user_id
              AND tca.is_active = 1
              AND tca.class_name = se.class_name
              AND (tca.section_name = '' OR tca.section_name = COALESCE(NULLIF(TRIM(se.section_name), ''), 'A'))
             WHERE s.deleted_at IS NULL
               AND se.is_current = 1
               AND se.status = 'active'
               AND NOT EXISTS (
                   SELECT 1
                   FROM attendance_records ar
                   WHERE ar.student_id = s.id AND ar.attendance_date = CURDATE()
               )"
        );
        $attendanceStmt->execute(['user_id' => $userId]);
        $attendancePending = (int) $attendanceStmt->fetchColumn();

        $timetableStmt = $this->pdo->prepare(
            "SELECT COUNT(*)
             FROM timetables t
             WHERE t.day_name = :day_name
               AND EXISTS (
                   SELECT 1
                   FROM teacher_class_assignments tca
                   WHERE tca.teacher_user_id = :user_id
                     AND tca.is_active = 1
                     AND tca.class_name = t.class_name
                     AND (
                         t.section_name IS NULL
                         OR t.section_name = ''
                         OR tca.section_name = ''
                         OR tca.section_name = t.section_name
                     )
               )"
        );
        $timetableStmt->execute(['day_name' => date('l'), 'user_id' => $userId]);

        $reviewStmt = $this->pdo->prepare(
            "SELECT COUNT(*)
             FROM assignment_submissions sub
             JOIN assignments a ON a.id = sub.assignment_id
             JOIN students s ON s.id = sub.student_id AND s.deleted_at IS NULL
             JOIN student_enrollments se
               ON se.student_id = s.id
              AND se.is_current = 1
              AND se.status = 'active'
              AND se.class_name = a.class_name
              AND (
                  a.section_name IS NULL
                  OR a.section_name = ''
                  OR a.section_name = COALESCE(NULLIF(TRIM(se.section_name), ''), 'A')
              )
             WHERE a.assigned_by = :user_id
               AND sub.status IN ('submitted', 'late')
               AND EXISTS (
                   SELECT 1
                   FROM teacher_class_assignments tca
                   WHERE tca.teacher_user_id = :mapping_user_id
                     AND tca.is_active = 1
                     AND tca.class_name = se.class_name
                     AND (tca.section_name = '' OR tca.section_name = COALESCE(NULLIF(TRIM(se.section_name), ''), 'A'))
               )"
        );
        $reviewStmt->execute(['user_id' => $userId, 'mapping_user_id' => $userId]);

        return [
            'assigned_classes' => $classes,
            'students' => $students,
            'attendance_pending' => $attendancePending,
            'today_timetable_periods' => (int) $timetableStmt->fetchColumn(),
            'assignments_awaiting_evaluation' => (int) $reviewStmt->fetchColumn(),
        ];
    }

    public function dashboard(): void
    {
        $students = (int) $this->pdo->query('SELECT COUNT(*) AS c FROM students')->fetch()['c'];
        $employees = (int) $this->pdo->query('SELECT COUNT(*) AS c FROM employees')->fetch()['c'];

        $this->ok([
            'students' => $students,
            'employees' => $employees,
            'finance' => $this->financeMetrics(),
        ], 'Dashboard metrics');
    }

    private function financeMetrics(): array
    {
        return $this->pdo->query(
            'SELECT
                SUM(amount) AS total_due,
                SUM(paid_amount) AS total_paid,
                SUM(amount - paid_amount) AS total_pending,
                (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE payment_date = CURDATE()) AS collected_today
             FROM student_fee_dues'
        )->fetch();
    }

    private function studentAttendanceToday(): array
    {
        return $this->attendanceCounts('attendance_records', 'attendance_date', [
            'present' => 0,
            'absent' => 0,
            'late' => 0,
            'leave' => 0,
        ]);
    }

    private function staffAttendanceToday(): array
    {
        $tableCheck = $this->pdo->query("SHOW TABLES LIKE 'staff_attendance'");
        if (!$tableCheck->fetchColumn()) {
            return ['available' => false];
        }

        return $this->attendanceCounts('staff_attendance', 'attendance_date', [
            'present' => 0,
            'absent' => 0,
            'half-day' => 0,
            'on-leave' => 0,
        ]);
    }

    private function attendanceCounts(string $table, string $dateColumn, array $counts): array
    {
        $stmt = $this->pdo->query(
            'SELECT status, COUNT(*) AS total FROM ' . $table .
            ' WHERE ' . $dateColumn . ' = CURDATE() GROUP BY status'
        );
        foreach ($stmt->fetchAll() as $row) {
            $status = strtolower((string) $row['status']);
            if (array_key_exists($status, $counts)) {
                $counts[$status] = (int) $row['total'];
            }
        }

        return ['available' => true, 'counts' => $counts];
    }

    private function admissionMetrics(): array
    {
        $stmt = $this->pdo->query(
            'SELECT status, COUNT(*) AS total
             FROM applications
             GROUP BY status
             ORDER BY status'
        );
        $byStatus = [];
        $total = 0;
        foreach ($stmt->fetchAll() as $row) {
            $count = (int) $row['total'];
            $total += $count;
            $byStatus[(string) $row['status']] = $count;
        }

        return ['total' => $total, 'by_status' => $byStatus];
    }

    public function payrollExport(): void
    {
        $month = $_GET['month'] ?? date('Y-m');
        $stmt = $this->pdo->prepare(
            'SELECT
                e.employee_code, e.name, pi.ctc_amount, pi.gross_amount, pi.deductions_amount, pi.net_payout
             FROM payroll_items pi
             JOIN payroll_runs pr ON pr.id = pi.payroll_run_id
             JOIN employees e ON e.id = pi.employee_id
             WHERE pr.month_label = :month
             ORDER BY e.name ASC'
        );
        $stmt->execute(['month' => $month]);
        $rows = $stmt->fetchAll();

        $filename = "payroll_{$month}.csv";
        header('Content-Type: text/csv');
        header("Content-Disposition: attachment; filename={$filename}");

        $out = fopen('php://output', 'w');
        fputcsv($out, ['Employee Code', 'Name', 'CTC', 'Gross', 'Deductions', 'Net Payout']);
        foreach ($rows as $row) {
            fputcsv($out, $row);
        }
        fclose($out);
    }
}
