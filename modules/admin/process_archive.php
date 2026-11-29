<?php
session_start();
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/GraduateArchive.php';
require_once __DIR__ . '/../../core/PromotionVerification.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../../manifest/login.php');
    exit();
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: admin_archive.php?status=error');
    exit();
}

$conn = getDBConnection();

try {
    ensurePromotionVerificationTable($conn);
    $conn->beginTransaction();

    $archiveCandidates = $conn->query("
        SELECT u.id, u.lrn, u.username, u.full_name, u.section_id,
               s.strand_id, s.academic_year,
               sa.id AS assignment_id,
               pv.student_id AS verified_student_id,
               grades.term1_transmuted, grades.term2_transmuted,
               grades.term3_transmuted, grades.final_grade
        FROM users u
        INNER JOIN sections s ON s.id = u.section_id
        LEFT JOIN subject_assignments sa ON sa.section_id = s.id
        LEFT JOIN ecr_promotion_verifications_by_assignment pv
            ON pv.student_id = u.id AND pv.assignment_id = sa.id
        LEFT JOIN (
            SELECT student_id, assignment_id,
                   MAX(term1_transmuted) AS term1_transmuted,
                   MAX(term2_transmuted) AS term2_transmuted,
                   MAX(term3_transmuted) AS term3_transmuted,
                   MAX(final_grade) AS final_grade
            FROM ecr_term_summaries
            GROUP BY student_id, assignment_id
        ) grades ON grades.student_id = u.id AND grades.assignment_id = sa.id
        WHERE u.role = 'student' AND s.grade_level = 12
        ORDER BY u.id, sa.id
        FOR UPDATE
    ")->fetchAll(PDO::FETCH_ASSOC);

    $students = [];
    foreach ($archiveCandidates as $candidate) {
        $studentId = (int) $candidate['id'];
        if (!isset($students[$studentId])) {
            $students[$studentId] = [
                'student' => $candidate,
                'assignment_count' => 0,
                'eligible' => true,
            ];
        }

        if ($candidate['assignment_id'] === null) {
            $students[$studentId]['eligible'] = false;
            continue;
        }

        $students[$studentId]['assignment_count']++;
        if ($candidate['verified_student_id'] === null) {
            $students[$studentId]['eligible'] = false;
            continue;
        }

        $termGrades = array_filter(
            [
                $candidate['term1_transmuted'],
                $candidate['term2_transmuted'],
                $candidate['term3_transmuted'],
            ],
            static fn($grade) => $grade !== null
        );
        $finalGrade = count($termGrades) > 0
            ? round(array_sum($termGrades) / count($termGrades), 2)
            : ($candidate['final_grade'] !== null ? (float) $candidate['final_grade'] : null);

        if ($finalGrade === null || $finalGrade < 75) {
            $students[$studentId]['eligible'] = false;
        }
    }

    $activeStudents = [];
    foreach ($students as $student) {
        if ($student['eligible'] && $student['assignment_count'] > 0) {
            $activeStudents[] = $student['student'];
        }
    }

    if (empty($activeStudents)) {
        $conn->rollBack();
        header('Location: admin_archive.php?status=no_students');
        exit();
    }

    foreach ($activeStudents as $student) {
        archiveGraduateRecord($conn, $student);
    }

    $studentIds = array_map('intval', array_column($activeStudents, 'id'));
    $placeholders = implode(',', array_fill(0, count($studentIds), '?'));
    $updateStudents = $conn->prepare("
        UPDATE users
        SET role = 'alumni', section_id = NULL
        WHERE role = 'student' AND id IN ($placeholders)
    ");
    $updateStudents->execute($studentIds);

    // Log the bulk archive action utilizing the structured details column
    $logStmt = $conn->prepare("
        INSERT INTO activity_logs (user_id, action, affected_table, ip_address, details)
        VALUES (:user_id, :action, 'archived_students', :ip_address, :details)
    ");
    $logStmt->execute([
        'user_id'    => (int) $_SESSION['user_id'],
        'action'     => 'BATCH_ARCHIVE_ALL_GRADUATES',
        'ip_address' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
        'details'    => json_encode([
            'archived_count' => count($activeStudents)
        ])
    ]);

    $conn->commit();
    header('Location: admin_archive.php?status=archived');
    exit();
} catch (Throwable $e) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }
    error_log('Student archive failed: ' . $e->getMessage());
    header('Location: admin_archive.php?status=error');
    exit();
}