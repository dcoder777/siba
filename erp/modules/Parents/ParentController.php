<?php

declare(strict_types=1);

namespace modules\Parents;

use core\Controller;
use core\Request;

class ParentController extends Controller
{
    protected function paginationMeta(int $page, int $limit, int $total): array
    {
        return [
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
            'total_pages' => (int) ceil(max($total, 1) / $limit),
        ];
    }

    public function list(): void
    {
        [$page, $limit, $offset] = $this->pagination();
        $q = trim((string) Request::query('q', ''));

        $where = [];
        $params = [];

        if ($q !== '') {
            $where[] = '(p.name LIKE :q OR p.email LIKE :q2 OR p.phone LIKE :q3)';
            $like = '%' . $q . '%';
            $params[':q'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
        }

        $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM parents p $whereSql");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT p.id, p.name, p.email, p.phone, p.user_id, p.created_at,
                       (SELECT COUNT(*) FROM applications WHERE parent_id = p.id) AS application_count
                FROM parents p $whereSql
                ORDER BY p.id DESC
                LIMIT $limit OFFSET $offset";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $parents = $stmt->fetchAll();

        $this->ok([
            'parents' => $parents,
            'pagination' => $this->paginationMeta($page, $limit, $total),
        ]);
    }

    public function get(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            $this->fail('Invalid parent ID', 422);
            return;
        }

        $stmt = $this->pdo->prepare(
            'SELECT p.id, p.name, p.email, p.phone, p.user_id, p.created_at,
                    (SELECT COUNT(*) FROM applications WHERE parent_id = p.id) AS application_count
             FROM parents p WHERE p.id = :id'
        );
        $stmt->execute(['id' => $id]);
        $parent = $stmt->fetch();

        if (!$parent) {
            $this->fail('Parent not found', 404);
            return;
        }

        $this->ok(['parent' => $parent]);
    }

    public function update(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            $this->fail('Invalid parent ID', 422);
            return;
        }

        $payload = Request::json();
        if (empty($payload)) {
            $this->fail('Request body is required', 422);
            return;
        }

        $name = trim((string) ($payload['name'] ?? ''));
        $email = trim((string) ($payload['email'] ?? ''));
        $phone = preg_replace('/\D/', '', (string) ($payload['phone'] ?? ''));

        if ($name === '') {
            $this->fail('Parent name is required', 422);
            return;
        }

        $this->pdo->prepare(
            'UPDATE parents SET name = :name, email = :email, phone = :phone WHERE id = :id'
        )->execute(['name' => $name, 'email' => $email, 'phone' => $phone, 'id' => $id]);

        // Also update linked user if exists
        $parent = $this->pdo->prepare('SELECT user_id FROM parents WHERE id = ?');
        $parent->execute([$id]);
        $row = $parent->fetch();
        if ($row && $row['user_id']) {
            $this->pdo->prepare('UPDATE users SET name = :name, email = :email WHERE id = :id')
                ->execute(['name' => $name, 'email' => $email, 'id' => $row['user_id']]);
        }

        $this->ok([], 'Parent updated successfully');
    }

    public function meApplications(array $context): void
    {
        $user = $context['user'] ?? null;
        if (!$user) {
            $this->fail('Unauthorized', 401);
            return;
        }

        $stmt = $this->pdo->prepare('SELECT id FROM parents WHERE user_id = :uid LIMIT 1');
        $stmt->execute(['uid' => $user['id']]);
        $parent = $stmt->fetch();

        if (!$parent) {
            $this->fail('Parent profile not found for this account', 404);
            return;
        }

        $this->applications(['id' => (int) $parent['id']], $context);
    }

    public function meChildren(array $context): void
    {
        $parentId = $this->parentIdForUser($context);
        if ($parentId === null) {
            return;
        }

        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT s.id AS student_id, s.admission_no, s.first_name, s.last_name,
                    se.class_name, se.section_name, se.roll_no, se.session_label, se.status AS enrollment_status
             FROM parent_student_links psl
             JOIN students s ON s.id = psl.student_id
             LEFT JOIN student_enrollments se ON se.student_id = s.id AND se.is_current = 1
             WHERE psl.parent_id = :parent_id AND psl.status = "active"
             ORDER BY s.first_name, s.last_name, s.id'
        );
        $stmt->execute(['parent_id' => $parentId]);

        $this->ok(['children' => $stmt->fetchAll()], 'Linked children');
    }

    public function childProfile(array $params, array $context): void
    {
        $studentId = (int) ($params['student_id'] ?? 0);
        if (!$this->authorizeChild($studentId, $context)) {
            return;
        }

        $stmt = $this->pdo->prepare(
            'SELECT s.id AS student_id, s.admission_no, s.first_name, s.last_name,
                    se.class_name, se.section_name, se.roll_no, se.session_label, se.status AS enrollment_status
             FROM students s
             LEFT JOIN student_enrollments se ON se.student_id = s.id AND se.is_current = 1
             WHERE s.id = :student_id
             LIMIT 1'
        );
        $stmt->execute(['student_id' => $studentId]);
        $student = $stmt->fetch();
        if (!$student) {
            $this->fail('Student not found', 404);
            return;
        }

        $student['assigned_teachers'] = !empty($student['class_name'])
            ? $this->assignedTeachers((string) $student['class_name'], $student['section_name'])
            : [];
        $this->ok(['child' => $student], 'Child profile');
    }

    public function childAttendance(array $params, array $context): void
    {
        $studentId = (int) ($params['student_id'] ?? 0);
        if (!$this->authorizeChild($studentId, $context)) {
            return;
        }

        $month = trim((string) Request::query('month', ''));
        if (
            $month !== ''
            && (
                preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1
                || (int) substr($month, 0, 4) < 1
            )
        ) {
            $this->fail('month must use YYYY-MM format', 422);
            return;
        }

        [$page, $limit, $offset] = $this->pagination();
        $where = 'student_id = :student_id';
        $parameters = ['student_id' => $studentId];
        if ($month !== '') {
            $monthStart = $month . '-01';
            $monthEnd = date('Y-m-d', strtotime($monthStart . ' +1 month'));
            $where .= ' AND attendance_date >= :month_start AND attendance_date < :month_end';
            $parameters['month_start'] = $monthStart;
            $parameters['month_end'] = $monthEnd;
        }

        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM attendance_records WHERE ' . $where);
        $countStmt->execute($parameters);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->pdo->prepare(
            'SELECT attendance_date, status, created_at
             FROM attendance_records
             WHERE ' . $where . '
             ORDER BY attendance_date DESC
             LIMIT :limit OFFSET :offset'
        );
        foreach ($parameters as $key => $value) {
            $stmt->bindValue(':' . $key, $value);
        }
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();

        $this->listResponse($stmt->fetchAll(), $total, $page, $limit, 'attendance');
    }

    public function childLeaveRequests(array $params, array $context): void
    {
        $studentId = (int) ($params['student_id'] ?? 0);
        if (!$this->authorizeChild($studentId, $context)) {
            return;
        }

        $parentId = $this->parentIdForUser($context);
        if ($parentId === null) {
            return;
        }
        $stmt = $this->pdo->prepare(
            'SELECT id, start_date, end_date, reason, status, review_note, reviewed_at, created_at
             FROM student_leave_requests
             WHERE student_id = :student_id AND parent_id = :parent_id
             ORDER BY created_at DESC, id DESC'
        );
        $stmt->execute(['student_id' => $studentId, 'parent_id' => $parentId]);

        $this->ok(['leave_requests' => $stmt->fetchAll()], 'Child leave requests');
    }

    public function createChildLeaveRequest(array $params, array $context): void
    {
        $studentId = (int) ($params['student_id'] ?? 0);
        if (!$this->authorizeChild($studentId, $context)) {
            return;
        }

        $parentId = $this->parentIdForUser($context);
        if ($parentId === null) {
            return;
        }
        $payload = Request::json();
        $startDate = $payload['start_date'] ?? null;
        $endDate = $payload['end_date'] ?? null;
        $reason = is_string($payload['reason'] ?? null) ? trim($payload['reason']) : '';
        $validDate = static function ($value): bool {
            if (!is_string($value)) {
                return false;
            }
            $date = \DateTime::createFromFormat('!Y-m-d', $value);
            return $date !== false && $date->format('Y-m-d') === $value;
        };
        if (!$validDate($startDate) || !$validDate($endDate) || $startDate > $endDate) {
            $this->fail('Valid start_date and end_date are required, and start_date must not be after end_date', 422);
            return;
        }
        if ($reason === '' || strlen($reason) > 2000) {
            $this->fail('A leave reason of 1 to 2000 characters is required', 422);
            return;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO student_leave_requests (student_id, parent_id, start_date, end_date, reason)
             VALUES (:student_id, :parent_id, :start_date, :end_date, :reason)'
        );
        $stmt->execute([
            'student_id' => $studentId,
            'parent_id' => $parentId,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'reason' => $reason,
        ]);
        $this->ok(['id' => (int) $this->pdo->lastInsertId(), 'status' => 'pending'], 'Leave request submitted', 201);
    }

    public function listStudentLeaveRequests(): void
    {
        [$page, $limit, $offset] = $this->pagination();
        $status = trim((string) Request::query('status', ''));
        $where = '';
        $parameters = [];
        if ($status !== '') {
            if (!in_array($status, ['pending', 'approved', 'rejected'], true)) {
                $this->fail('Invalid leave request status', 422);
                return;
            }
            $where = ' WHERE r.status = :status';
            $parameters['status'] = $status;
        }
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM student_leave_requests r' . $where);
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $stmt = $this->pdo->prepare(
            'SELECT r.*, s.first_name, s.last_name, s.admission_no, p.name AS parent_name, p.phone AS parent_phone
             FROM student_leave_requests r
             JOIN students s ON s.id = r.student_id
             LEFT JOIN parents p ON p.id = r.parent_id' . $where . '
             ORDER BY r.created_at DESC, r.id DESC
             LIMIT :limit OFFSET :offset'
        );
        foreach ($parameters as $key => $value) {
            $stmt->bindValue(':' . $key, $value);
        }
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();
        $this->listResponse($stmt->fetchAll(), $total, $page, $limit, 'leave_requests');
    }

    public function reviewStudentLeaveRequest(array $params, array $context): void
    {
        $id = (int) ($params['id'] ?? 0);
        $payload = Request::json();
        $status = $payload['status'] ?? '';
        $reviewNote = is_string($payload['review_note'] ?? null) ? trim($payload['review_note']) : '';
        if ($id <= 0 || !in_array($status, ['approved', 'rejected'], true) || strlen($reviewNote) > 2000) {
            $this->fail('A valid request ID and approved/rejected status are required', 422);
            return;
        }
        $stmt = $this->pdo->prepare(
            "UPDATE student_leave_requests
             SET status = :status, review_note = :review_note, reviewed_by = :reviewed_by, reviewed_at = NOW()
             WHERE id = :id AND status = 'pending'"
        );
        $stmt->execute([
            'status' => $status,
            'review_note' => $reviewNote !== '' ? $reviewNote : null,
            'reviewed_by' => (int) ($context['user']['id'] ?? 0),
            'id' => $id,
        ]);
        if ($stmt->rowCount() !== 1) {
            $this->fail('Pending leave request not found', 404);
            return;
        }
        $this->ok(['id' => $id, 'status' => $status], 'Leave request reviewed');
    }

    public function childTimetable(array $params, array $context): void
    {
        $studentId = (int) ($params['student_id'] ?? 0);
        if (!$this->authorizeChild($studentId, $context)) {
            return;
        }

        $enrollment = $this->currentEnrollment($studentId);
        if (!$enrollment || empty($enrollment['class_name'])) {
            $this->fail('Current class enrollment is not available', 409);
            return;
        }

        $dayName = trim((string) Request::query('day_name', ''));
        $validDays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        if ($dayName !== '' && !in_array($dayName, $validDays, true)) {
            $this->fail('day_name must be a weekday name', 422);
            return;
        }
        $sectionSql = $enrollment['section_name'] === null
            ? 'section_name IS NULL'
            : '(section_name IS NULL OR section_name = :section_name)';
        $where = 'class_name = :class_name AND ' . $sectionSql;
        $parameters = ['class_name' => $enrollment['class_name']];
        if ($enrollment['section_name'] !== null) {
            $parameters['section_name'] = $enrollment['section_name'];
        }
        if ($dayName !== '') {
            $where .= ' AND day_name = :day_name';
            $parameters['day_name'] = $dayName;
        }

        [$page, $limit, $offset] = $this->pagination();
        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM timetables WHERE ' . $where);
        $countStmt->execute($parameters);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->pdo->prepare(
            'SELECT day_name, period_no, subject_name, teacher_name, start_time, end_time
             FROM timetables
             WHERE ' . $where . '
             ORDER BY FIELD(day_name, "Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"), period_no
             LIMIT :limit OFFSET :offset'
        );
        foreach ($parameters as $key => $value) {
            $stmt->bindValue(':' . $key, $value);
        }
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();

        $this->listResponse($stmt->fetchAll(), $total, $page, $limit, 'timetable');
    }

    public function childAssignments(array $params, array $context): void
    {
        $studentId = (int) ($params['student_id'] ?? 0);
        if (!$this->authorizeChild($studentId, $context)) {
            return;
        }

        $enrollment = $this->currentEnrollment($studentId);
        if (!$enrollment || empty($enrollment['class_name'])) {
            $this->fail('Current class enrollment is not available', 409);
            return;
        }

        $sectionSql = $enrollment['section_name'] === null
            ? 'a.section_name IS NULL'
            : '(a.section_name IS NULL OR a.section_name = :section_name)';
        $where = 'a.class_name = :class_name AND ' . $sectionSql;
        $parameters = ['class_name' => $enrollment['class_name']];
        if ($enrollment['section_name'] !== null) {
            $parameters['section_name'] = $enrollment['section_name'];
        }

        [$page, $limit, $offset] = $this->pagination();
        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM assignments a WHERE ' . $where);
        $countStmt->execute($parameters);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->pdo->prepare(
            'SELECT a.id, a.title, a.description, a.class_name, a.section_name, a.due_date,
                    u.id AS teacher_user_id, u.name AS assigned_by_name,
                    sub.status AS submission_status, sub.submitted_at, sub.submission_note,
                    sub.marks_awarded
             FROM assignments a
             LEFT JOIN users u ON u.id = a.assigned_by
             LEFT JOIN assignment_submissions sub
               ON sub.assignment_id = a.id AND sub.student_id = :student_id
             WHERE ' . $where . '
             ORDER BY a.due_date DESC, a.id DESC
             LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue(':student_id', $studentId, \PDO::PARAM_INT);
        foreach ($parameters as $key => $value) {
            $stmt->bindValue(':' . $key, $value);
        }
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();

        $this->listResponse($stmt->fetchAll(), $total, $page, $limit, 'assignments');
    }

    public function childExams(array $params, array $context): void
    {
        $studentId = (int) ($params['student_id'] ?? 0);
        if (!$this->authorizeChild($studentId, $context)) {
            return;
        }

        $enrollment = $this->currentEnrollment($studentId);
        if (!$enrollment || empty($enrollment['session_label'])) {
            $this->fail('Current academic session is not available', 409);
            return;
        }

        [$page, $limit, $offset] = $this->pagination();
        $where = '(academic_year = :academic_year) AND (class_name IS NULL OR class_name = :class_name)';
        $parameters = [
            'academic_year' => $enrollment['session_label'],
            'class_name' => $enrollment['class_name'],
        ];
        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM exams WHERE ' . $where);
        $countStmt->execute($parameters);
        $total = (int) $countStmt->fetchColumn();
        $stmt = $this->pdo->prepare(
            'SELECT title, academic_year, start_date, end_date, status
             FROM exams
             WHERE ' . $where . '
             ORDER BY start_date DESC, id DESC
             LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue(':academic_year', $enrollment['session_label']);
        $stmt->bindValue(':class_name', $enrollment['class_name']);
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();

        $this->listResponse($stmt->fetchAll(), $total, $page, $limit, 'exams');
    }

    public function childResults(array $params, array $context): void
    {
        $studentId = (int) ($params['student_id'] ?? 0);
        if (!$this->authorizeChild($studentId, $context)) {
            return;
        }

        [$page, $limit, $offset] = $this->pagination();
        $count = $this->pdo->prepare(
            'SELECT COUNT(*) FROM exam_results WHERE student_id = :student_id AND published_at IS NOT NULL'
        );
        $count->execute(['student_id' => $studentId]);
        $total = (int) $count->fetchColumn();
        $stmt = $this->pdo->prepare(
            'SELECT er.exam_name, sb.subject_code, sb.subject_name, er.max_marks,
                    er.obtained_marks, er.grade, er.result_date, er.published_at
             FROM exam_results er
             JOIN subjects sb ON sb.id = er.subject_id
             WHERE er.student_id = :student_id AND er.published_at IS NOT NULL
             ORDER BY er.result_date DESC, er.exam_name, sb.subject_name
             LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue(':student_id', $studentId, \PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();
        $this->listResponse($stmt->fetchAll(), $total, $page, $limit, 'results');
    }

    public function childFees(array $params, array $context): void
    {
        $studentId = (int) ($params['student_id'] ?? 0);
        if (!$this->authorizeChild($studentId, $context)) {
            return;
        }

        [$page, $limit, $offset] = $this->pagination();
        $duesCount = $this->pdo->prepare('SELECT COUNT(*) FROM student_fee_dues WHERE student_id = :student_id');
        $duesCount->execute(['student_id' => $studentId]);
        $duesTotal = (int) $duesCount->fetchColumn();

        $duesStmt = $this->pdo->prepare(
            'SELECT d.id, d.due_date, d.amount, d.paid_amount, d.status, fs.fee_head, fs.academic_session
             FROM student_fee_dues d
             JOIN fee_structures fs ON fs.id = d.fee_structure_id
             WHERE d.student_id = :student_id
             ORDER BY d.due_date DESC, d.id DESC
             LIMIT :limit OFFSET :offset'
        );
        $duesStmt->bindValue(':student_id', $studentId, \PDO::PARAM_INT);
        $duesStmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $duesStmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $duesStmt->execute();

        $paymentsCount = $this->pdo->prepare('SELECT COUNT(*) FROM payments WHERE student_id = :student_id');
        $paymentsCount->execute(['student_id' => $studentId]);
        $paymentsTotal = (int) $paymentsCount->fetchColumn();

        $paymentsStmt = $this->pdo->prepare(
            'SELECT p.id, p.fee_due_id, p.amount, p.payment_date, p.payment_mode, p.reference_no, r.receipt_no
             FROM payments p
             LEFT JOIN receipts r ON r.payment_id = p.id
             WHERE p.student_id = :student_id
             ORDER BY p.payment_date DESC, p.id DESC
             LIMIT :limit OFFSET :offset'
        );
        $paymentsStmt->bindValue(':student_id', $studentId, \PDO::PARAM_INT);
        $paymentsStmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $paymentsStmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $paymentsStmt->execute();

        $this->ok([
            'dues' => $duesStmt->fetchAll(),
            'dues_pagination' => $this->paginationMeta($page, $limit, $duesTotal),
            'payments' => $paymentsStmt->fetchAll(),
            'payments_pagination' => $this->paginationMeta($page, $limit, $paymentsTotal),
        ], 'Child fees and payments');
    }

    public function childTransport(array $params, array $context): void
    {
        $studentId = (int) ($params['student_id'] ?? 0);
        if (!$this->authorizeChild($studentId, $context)) {
            return;
        }

        $stmt = $this->pdo->prepare(
            'SELECT tr.route_name, tr.vehicle_no, tr.driver_name, tr.attendant_name,
                    ta.pickup_point, ta.drop_point
             FROM transport_allocations ta
             JOIN transport_routes tr ON tr.id = ta.route_id
             WHERE ta.student_id = :student_id AND ta.status = "active"
             ORDER BY ta.id DESC'
        );
        $stmt->execute(['student_id' => $studentId]);

        $this->ok(['allocations' => $stmt->fetchAll()], 'Child transport details');
    }

    private function parentIdForUser(array $context): ?int
    {
        $userId = (int) ($context['user']['id'] ?? 0);
        if ($userId <= 0) {
            $this->fail('Unauthorized', 401);
            return null;
        }

        $stmt = $this->pdo->prepare('SELECT id FROM parents WHERE user_id = :user_id LIMIT 1');
        $stmt->execute(['user_id' => $userId]);
        $parentId = $stmt->fetchColumn();
        if (!$parentId) {
            $this->fail('Parent profile not found for this account', 404);
            return null;
        }

        return (int) $parentId;
    }

    private function authorizeChild(int $studentId, array $context): bool
    {
        if ($studentId <= 0) {
            $this->fail('Invalid student ID', 422);
            return false;
        }

        $parentId = $this->parentIdForUser($context);
        if ($parentId === null) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM parent_student_links
             WHERE parent_id = :parent_id AND student_id = :student_id AND status = "active"
             LIMIT 1'
        );
        $stmt->execute(['parent_id' => $parentId, 'student_id' => $studentId]);
        if (!$stmt->fetchColumn()) {
            $this->fail('Child not found for this parent', 404);
            return false;
        }

        return true;
    }

    private function currentEnrollment(int $studentId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT class_name, section_name, roll_no, session_label
             FROM student_enrollments
             WHERE student_id = :student_id AND is_current = 1
             LIMIT 1'
        );
        $stmt->execute(['student_id' => $studentId]);
        $enrollment = $stmt->fetch();

        return $enrollment ?: null;
    }

    private function assignedTeachers(string $className, ?string $sectionName): array
    {
        $sectionSql = $sectionName === null || trim($sectionName) === ''
            ? "tca.section_name = ''"
            : "(tca.section_name = '' OR tca.section_name = :section_name)";
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT u.id AS teacher_user_id, u.name AS teacher_name, tca.section_name
             FROM teacher_class_assignments tca
             JOIN users u ON u.id = tca.teacher_user_id AND u.is_active = 1
             WHERE tca.class_name = :class_name AND tca.is_active = 1 AND ' . $sectionSql . '
             ORDER BY u.name'
        );
        $parameters = ['class_name' => $className];
        if ($sectionName !== null && trim($sectionName) !== '') {
            $parameters['section_name'] = $sectionName;
        }
        $stmt->execute($parameters);

        return $stmt->fetchAll();
    }

    public function applications(array $params, array $context = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            $this->fail('Invalid parent ID', 422);
            return;
        }

        $user = $context['user'] ?? null;
        if ($user && ($user['role_name'] ?? '') === 'parent') {
            $checkStmt = $this->pdo->prepare('SELECT id FROM parents WHERE user_id = :uid LIMIT 1');
            $checkStmt->execute(['uid' => $user['id']]);
            $parentRec = $checkStmt->fetch();
            if (!$parentRec || (int) $parentRec['id'] !== $id) {
                $this->fail('Forbidden', 403);
                return;
            }
        }

        [$page, $limit, $offset] = $this->pagination();

        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM applications WHERE parent_id = ?');
        $countStmt->execute([$id]);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->pdo->prepare(
            'SELECT id, application_no, application_no AS application_number, student_name, class_sought, status, payment_status, payment_amount, applied_at
             FROM applications WHERE parent_id = ?
             ORDER BY applied_at DESC
             LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $stmt->execute([$id]);
        $applications = $stmt->fetchAll();

        $this->ok([
            'applications' => $applications,
            'pagination' => $this->paginationMeta($page, $limit, $total),
        ]);
    }
}
