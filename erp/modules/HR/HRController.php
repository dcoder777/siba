<?php

declare(strict_types=1);

namespace modules\HR;

use core\Controller;
use core\Request;

class HRController extends Controller
{
    public function listEmployees(): void
    {
        [$page, $limit, $offset] = $this->pagination();
        $q = trim((string) Request::query('q', ''));
        $department = trim((string) Request::query('department', ''));
        $status = trim((string) Request::query('status', ''));
        $where = [];
        $params = [];
        if ($q !== '') {
            $where[] = '(employee_code LIKE :q OR name LIKE :q OR designation LIKE :q)';
            $params['q'] = '%' . $q . '%';
        }
        if ($department !== '') {
            $where[] = 'department = :department';
            $params['department'] = $department;
        }
        if ($status !== '') {
            $where[] = 'status = :status';
            $params['status'] = $status;
        }
        $whereSql = empty($where) ? '' : ' WHERE ' . implode(' AND ', $where);
        $countStmt = $this->pdo->prepare('SELECT COUNT(*) AS c FROM employees' . $whereSql);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetch()['c'];

        $stmt = $this->pdo->prepare('SELECT * FROM employees' . $whereSql . ' ORDER BY id DESC LIMIT :limit OFFSET :offset');
        foreach ($params as $k => $v) {
            $stmt->bindValue(':' . $k, $v);
        }
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();
        $this->listResponse($stmt->fetchAll(), $total, $page, $limit, 'employees');
    }

    public function createEmployee(): void
    {
        $payload = Request::json();
        if (empty($payload['employee_code']) || empty($payload['name']) || empty($payload['department']) || empty($payload['designation'])) {
            $this->fail('employee_code, name, department and designation are required', 422);
            return;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO employees (
                employee_code, name, department, designation, joining_date, ctc, payout_account, created_at
             ) VALUES (
                :employee_code, :name, :department, :designation, :joining_date, :ctc, :payout_account, NOW()
             )'
        );
        $stmt->execute([
            'employee_code' => $payload['employee_code'],
            'name' => $payload['name'],
            'department' => $payload['department'],
            'designation' => $payload['designation'],
            'joining_date' => $payload['joining_date'] ?? null,
            'ctc' => $payload['ctc'] ?? 0,
            'payout_account' => $payload['payout_account'] ?? null,
        ]);

        $this->ok(['employee_id' => (int) $this->pdo->lastInsertId()], 'Employee created');
    }

    public function updateEmployee(array $params): void
    {
        $payload = Request::json();
        $this->pdo->prepare(
            'UPDATE employees
             SET employee_code = :employee_code, name = :name, department = :department, designation = :designation,
                 joining_date = :joining_date, ctc = :ctc, payout_account = :payout_account, status = :status
             WHERE id = :id'
        )->execute([
            'id' => $params['id'],
            'employee_code' => $payload['employee_code'] ?? '',
            'name' => $payload['name'] ?? '',
            'department' => $payload['department'] ?? '',
            'designation' => $payload['designation'] ?? '',
            'joining_date' => $payload['joining_date'] ?? null,
            'ctc' => $payload['ctc'] ?? 0,
            'payout_account' => $payload['payout_account'] ?? null,
            'status' => $payload['status'] ?? 'active',
        ]);
        $this->ok([], 'Employee updated');
    }

    public function deleteEmployee(array $params): void
    {
        $this->pdo->prepare('DELETE FROM employees WHERE id = :id')->execute(['id' => $params['id']]);
        $this->ok([], 'Employee deleted');
    }

    public function listLeaveRequests(array $context = []): void
    {
        [$page, $limit, $offset] = $this->pagination();
        $employeeId = Request::query('employee_id');
        $status = trim((string) Request::query('status', ''));

        if ($this->isTeacherRole($context) && ($employeeId === null || $employeeId === '')) {
            $ownId = $this->resolveEmployeeIdForUser($context);
            if ($ownId === null) {
                $this->listResponse([], 0, $page, $limit, 'leave_requests');
                return;
            }
            $employeeId = (string) $ownId;
        }

        $where = [];
        $params = [];
        if ($employeeId !== null && $employeeId !== '') {
            $where[] = 'lr.employee_id = :employee_id';
            $params['employee_id'] = $employeeId;
        }
        if ($status !== '') {
            $where[] = 'lr.status = :status';
            $params['status'] = $status;
        }
        $whereSql = empty($where) ? '' : ' WHERE ' . implode(' AND ', $where);
        $countStmt = $this->pdo->prepare('SELECT COUNT(*) AS c FROM leave_requests lr' . $whereSql);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetch()['c'];

        $stmt = $this->pdo->prepare(
            'SELECT lr.*, e.employee_code, e.name
             FROM leave_requests lr
             JOIN employees e ON e.id = lr.employee_id' . $whereSql . '
             ORDER BY lr.id DESC LIMIT :limit OFFSET :offset'
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue(':' . $k, $v);
        }
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();
        $this->listResponse($stmt->fetchAll(), $total, $page, $limit, 'leave_requests');
    }

    public function leaveRequest(array $context): void
    {
        $payload = Request::json();
        $employeeId = $this->resolveTargetEmployeeId($context, $payload['employee_id'] ?? null, 'Teachers can only request leave for themselves');
        if ($employeeId === -1) {
            return;
        }
        if ($employeeId === null || empty($payload['from_date']) || empty($payload['to_date']) || empty($payload['leave_type'])) {
            $this->fail('employee_id (or matching employee email), from_date, to_date and leave_type are required', 422);
            return;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO leave_requests (
                employee_id, leave_type, from_date, to_date, reason, status, requested_by, created_at
             ) VALUES (
                :employee_id, :leave_type, :from_date, :to_date, :reason, "pending", :requested_by, NOW()
             )'
        );
        $stmt->execute([
            'employee_id' => $employeeId,
            'leave_type' => $payload['leave_type'],
            'from_date' => $payload['from_date'],
            'to_date' => $payload['to_date'],
            'reason' => $payload['reason'] ?? null,
            'requested_by' => $context['user']['id'] ?? null,
        ]);

        $this->ok(['employee_id' => $employeeId], 'Leave request submitted');
    }

    public function updateLeaveRequest(array $params): void
    {
        $payload = Request::json();
        $this->pdo->prepare(
            'UPDATE leave_requests
             SET employee_id = :employee_id, leave_type = :leave_type, from_date = :from_date,
                 to_date = :to_date, reason = :reason, status = :status
             WHERE id = :id'
        )->execute([
            'id' => $params['id'],
            'employee_id' => $payload['employee_id'] ?? null,
            'leave_type' => $payload['leave_type'] ?? '',
            'from_date' => $payload['from_date'] ?? date('Y-m-d'),
            'to_date' => $payload['to_date'] ?? date('Y-m-d'),
            'reason' => $payload['reason'] ?? null,
            'status' => $payload['status'] ?? 'pending',
        ]);
        $this->ok([], 'Leave request updated');
    }

    public function deleteLeaveRequest(array $params): void
    {
        $this->pdo->prepare('DELETE FROM leave_requests WHERE id = :id')->execute(['id' => $params['id']]);
        $this->ok([], 'Leave request deleted');
    }

    public function approveLeave(array $context): void
    {
        $payload = Request::json();
        if (empty($payload['leave_request_id']) || empty($payload['status'])) {
            $this->fail('leave_request_id and status are required', 422);
            return;
        }

        $this->pdo->prepare(
            'UPDATE leave_requests
             SET status = :status, approved_by = :approved_by, approved_at = NOW()
             WHERE id = :id'
        )->execute([
            'status' => $payload['status'],
            'approved_by' => $context['user']['id'] ?? null,
            'id' => $payload['leave_request_id'],
        ]);

        $this->ok([], 'Leave request updated');
    }

    public function listPayrollRuns(): void
    {
        [$page, $limit, $offset] = $this->pagination();
        $month = trim((string) Request::query('month_label', ''));
        $whereSql = '';
        $params = [];
        if ($month !== '') {
            $whereSql = ' WHERE month_label = :month_label';
            $params['month_label'] = $month;
        }
        $countStmt = $this->pdo->prepare('SELECT COUNT(*) AS c FROM payroll_runs' . $whereSql);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetch()['c'];

        $stmt = $this->pdo->prepare('SELECT * FROM payroll_runs' . $whereSql . ' ORDER BY id DESC LIMIT :limit OFFSET :offset');
        foreach ($params as $k => $v) {
            $stmt->bindValue(':' . $k, $v);
        }
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();
        $this->listResponse($stmt->fetchAll(), $total, $page, $limit, 'payroll_runs');
    }

    public function listPayrollItems(): void
    {
        [$page, $limit, $offset] = $this->pagination();
        $runId = Request::query('payroll_run_id');
        $whereSql = '';
        $params = [];
        if ($runId !== null && $runId !== '') {
            $whereSql = ' WHERE pi.payroll_run_id = :payroll_run_id';
            $params['payroll_run_id'] = $runId;
        }
        $countStmt = $this->pdo->prepare('SELECT COUNT(*) AS c FROM payroll_items pi' . $whereSql);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetch()['c'];

        $stmt = $this->pdo->prepare(
            'SELECT pi.*, e.employee_code, e.name
             FROM payroll_items pi
             JOIN employees e ON e.id = pi.employee_id' . $whereSql . '
             ORDER BY pi.id DESC LIMIT :limit OFFSET :offset'
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue(':' . $k, $v);
        }
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();
        $this->listResponse($stmt->fetchAll(), $total, $page, $limit, 'payroll_items');
    }

    public function generatePayroll(): void
    {
        $payload = Request::json();
        if (empty($payload['month_label'])) {
            $this->fail('month_label is required (example: 2026-04)', 422);
            return;
        }

        $employees = $this->pdo->query('SELECT id, ctc FROM employees WHERE status = "active"')->fetchAll();
        $this->pdo->beginTransaction();

        try {
            $this->pdo->prepare(
                'INSERT INTO payroll_runs (month_label, generated_at, generated_by) VALUES (:month_label, NOW(), :generated_by)'
            )->execute([
                'month_label' => $payload['month_label'],
                'generated_by' => $payload['generated_by'] ?? null,
            ]);

            $runId = (int) $this->pdo->lastInsertId();
            $itemStmt = $this->pdo->prepare(
                'INSERT INTO payroll_items (
                    payroll_run_id, employee_id, ctc_amount, gross_amount, deductions_amount, net_payout
                 ) VALUES (
                    :payroll_run_id, :employee_id, :ctc_amount, :gross_amount, :deductions_amount, :net_payout
                 )'
            );

            foreach ($employees as $employee) {
                $monthlyGross = ((float) $employee['ctc']) / 12;
                $deductions = $monthlyGross * 0.12;
                $net = $monthlyGross - $deductions;

                $itemStmt->execute([
                    'payroll_run_id' => $runId,
                    'employee_id' => $employee['id'],
                    'ctc_amount' => $employee['ctc'],
                    'gross_amount' => $monthlyGross,
                    'deductions_amount' => $deductions,
                    'net_payout' => $net,
                ]);
            }

            $this->pdo->commit();
            $this->ok(['payroll_run_id' => $runId, 'count' => count($employees)], 'Payroll generated');
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            $this->fail('Payroll generation failed: ' . $e->getMessage(), 500);
        }
    }

    public function deletePayrollRun(array $params): void
    {
        $this->pdo->prepare('DELETE FROM payroll_runs WHERE id = :id')->execute(['id' => $params['id']]);
        $this->ok([], 'Payroll run deleted');
    }

    private function ensureTeacherAttendanceTable(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS teacher_attendance (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                employee_id BIGINT NOT NULL,
                attendance_date DATE NOT NULL,
                status ENUM(\'present\', \'absent\', \'late\', \'half_day\', \'leave\') NOT NULL DEFAULT \'present\',
                check_in TIME NULL,
                check_out TIME NULL,
                remark VARCHAR(255) NULL,
                marked_by INT NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_teacher_attendance (employee_id, attendance_date),
                CONSTRAINT fk_teacher_att_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
                CONSTRAINT fk_teacher_att_marked_by FOREIGN KEY (marked_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    }

    private function isTeacherRole(array $context): bool
    {
        $role = strtolower((string) ($context['user']['role_name'] ?? $context['user']['role'] ?? ''));
        return $role === 'teacher';
    }

    private function resolveTargetEmployeeId(array $context, mixed $rawEmployeeId, string $forbiddenMsg): ?int
    {
        $explicitId = is_numeric($rawEmployeeId) && (int) $rawEmployeeId > 0 ? (int) $rawEmployeeId : null;
        if ($this->isTeacherRole($context)) {
            $ownId = $this->resolveEmployeeIdForUser($context);
            if ($explicitId !== null && $ownId !== null && $explicitId !== $ownId) {
                $this->fail($forbiddenMsg, 403);
                return -1;
            }
            return $explicitId ?? $ownId;
        }

        return $explicitId ?? $this->resolveEmployeeIdForUser($context);
    }

    private function resolveEmployeeIdForUser(array $context): ?int
    {
        $email = trim((string) ($context['user']['email'] ?? ''));
        if ($email === '') {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT id FROM employees WHERE LOWER(email) = LOWER(:email) LIMIT 1');
        $stmt->execute(['email' => $email]);
        $id = $stmt->fetchColumn();
        return $id !== false ? (int) $id : null;
    }

    public function listTeacherAttendance(array $context = []): void
    {
        $this->ensureTeacherAttendanceTable();
        [$page, $limit, $offset] = $this->pagination();

        $employeeId = Request::query('employee_id');
        $date = trim((string) Request::query('date', ''));
        $fromDate = trim((string) Request::query('from_date', ''));
        $toDate = trim((string) Request::query('to_date', ''));
        $status = trim((string) Request::query('status', ''));

        if ($this->isTeacherRole($context) && ($employeeId === null || $employeeId === '')) {
            $ownId = $this->resolveEmployeeIdForUser($context);
            if ($ownId === null) {
                $this->listResponse([], 0, $page, $limit, 'teacher_attendance');
                return;
            }
            $employeeId = (string) $ownId;
        }

        $where = [];
        $params = [];
        if ($employeeId !== null && $employeeId !== '') {
            $where[] = 'ta.employee_id = :employee_id';
            $params['employee_id'] = (int) $employeeId;
        }
        if ($date !== '') {
            $where[] = 'ta.attendance_date = :attendance_date';
            $params['attendance_date'] = $date;
        }
        if ($fromDate !== '') {
            $where[] = 'ta.attendance_date >= :from_date';
            $params['from_date'] = $fromDate;
        }
        if ($toDate !== '') {
            $where[] = 'ta.attendance_date <= :to_date';
            $params['to_date'] = $toDate;
        }
        if ($status !== '') {
            $where[] = 'ta.status = :status';
            $params['status'] = $status;
        }

        $whereSql = empty($where) ? '' : ' WHERE ' . implode(' AND ', $where);

        $countStmt = $this->pdo->prepare('SELECT COUNT(*) AS c FROM teacher_attendance ta' . $whereSql);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetch()['c'];

        $stmt = $this->pdo->prepare(
            'SELECT ta.*, e.employee_code, e.name, e.department, e.designation
             FROM teacher_attendance ta
             JOIN employees e ON e.id = ta.employee_id' . $whereSql . '
             ORDER BY ta.attendance_date DESC, ta.id DESC
             LIMIT :limit OFFSET :offset'
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue(':' . $k, $v);
        }
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();

        $this->listResponse($stmt->fetchAll(), $total, $page, $limit, 'teacher_attendance');
    }

    public function markTeacherAttendance(array $context): void
    {
        $this->ensureTeacherAttendanceTable();
        $payload = Request::json();

        $employeeId = $this->resolveTargetEmployeeId($context, $payload['employee_id'] ?? null, 'Teachers can only mark their own attendance');
        if ($employeeId === -1) {
            return;
        }

        if ($employeeId === null || $employeeId <= 0) {
            $this->fail('employee_id is required (or user email must match an employee record)', 422);
            return;
        }

        $empCheck = $this->pdo->prepare('SELECT id FROM employees WHERE id = :id LIMIT 1');
        $empCheck->execute(['id' => $employeeId]);
        if (!$empCheck->fetch()) {
            $this->fail('Employee not found', 404);
            return;
        }

        $date = trim((string) ($payload['date'] ?? ($payload['attendance_date'] ?? date('Y-m-d'))));
        $status = strtolower(trim((string) ($payload['status'] ?? 'present')));
        $allowedStatuses = ['present', 'absent', 'late', 'half_day', 'leave'];
        if (!in_array($status, $allowedStatuses, true)) {
            $this->fail('status must be one of: ' . implode(', ', $allowedStatuses), 422);
            return;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO teacher_attendance (employee_id, attendance_date, status, check_in, check_out, remark, marked_by, created_at)
             VALUES (:employee_id, :attendance_date, :status, :check_in, :check_out, :remark, :marked_by, NOW())
             ON DUPLICATE KEY UPDATE
                status = VALUES(status),
                check_in = COALESCE(VALUES(check_in), check_in),
                check_out = COALESCE(VALUES(check_out), check_out),
                remark = COALESCE(VALUES(remark), remark),
                marked_by = VALUES(marked_by)'
        );
        $stmt->execute([
            'employee_id' => $employeeId,
            'attendance_date' => $date,
            'status' => $status,
            'check_in' => isset($payload['check_in']) && trim((string) $payload['check_in']) !== '' ? trim((string) $payload['check_in']) : null,
            'check_out' => isset($payload['check_out']) && trim((string) $payload['check_out']) !== '' ? trim((string) $payload['check_out']) : null,
            'remark' => isset($payload['remark']) ? trim((string) $payload['remark']) : null,
            'marked_by' => $context['user']['id'] ?? null,
        ]);

        $this->ok([
            'employee_id' => $employeeId,
            'attendance_date' => $date,
            'status' => $status,
        ], 'Teacher attendance saved');
    }

    public function updateTeacherAttendance(array $params): void
    {
        $this->ensureTeacherAttendanceTable();
        $id = (int) ($params['id'] ?? 0);
        $existingStmt = $this->pdo->prepare('SELECT * FROM teacher_attendance WHERE id = :id LIMIT 1');
        $existingStmt->execute(['id' => $id]);
        $existing = $existingStmt->fetch();
        if (!$existing) {
            $this->fail('Attendance record not found', 404);
            return;
        }

        $payload = Request::json();
        $status = array_key_exists('status', $payload) ? strtolower(trim((string) $payload['status'])) : $existing['status'];
        $allowedStatuses = ['present', 'absent', 'late', 'half_day', 'leave'];
        if (!in_array($status, $allowedStatuses, true)) {
            $this->fail('status must be one of: ' . implode(', ', $allowedStatuses), 422);
            return;
        }

        $this->pdo->prepare(
            'UPDATE teacher_attendance
             SET status = :status, check_in = :check_in, check_out = :check_out, remark = :remark
             WHERE id = :id'
        )->execute([
            'id' => $id,
            'status' => $status,
            'check_in' => array_key_exists('check_in', $payload) ? ($payload['check_in'] !== '' ? $payload['check_in'] : null) : $existing['check_in'],
            'check_out' => array_key_exists('check_out', $payload) ? ($payload['check_out'] !== '' ? $payload['check_out'] : null) : $existing['check_out'],
            'remark' => array_key_exists('remark', $payload) ? $payload['remark'] : $existing['remark'],
        ]);

        $this->ok([], 'Teacher attendance updated');
    }

    public function deleteTeacherAttendance(array $params): void
    {
        $this->ensureTeacherAttendanceTable();
        $this->pdo->prepare('DELETE FROM teacher_attendance WHERE id = :id')->execute(['id' => (int) ($params['id'] ?? 0)]);
        $this->ok([], 'Teacher attendance deleted');
    }
}
