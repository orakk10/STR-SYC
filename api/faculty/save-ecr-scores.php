<?php
// api/faculty/save-ecr-scores.php
header('Content-Type: application/json');
session_start();

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/DepEdTransmutation.php';
require_once __DIR__ . '/../../core/EcrDraftStore.php';
require_once __DIR__ . '/../../core/EcrTermLock.php';
require_once __DIR__ . '/../../core/EcrSubjectTerm.php';
require_once __DIR__ . '/../../core/ActivityLogger.php';

// Check authorization
$userRole = strtolower((string)($_SESSION['role'] ?? ''));
$userId = (int)($_SESSION['user_id'] ?? 0);

if ($userId <= 0 || !in_array($userRole, ['faculty', 'adviser', 'admin'], true)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized access.']);
    exit();
}

$data = json_decode(file_get_contents('php://input'), true);

if (!is_array($data) || !isset($data['assignment_id'], $data['term'], $data['scores']) || !is_array($data['scores'])) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid or missing payload structure.']);
    exit();
}

$assignmentId = (int)$data['assignment_id'];
if ($assignmentId <= 0) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid subject assignment.']);
    exit();
}

$termMatch = [];
if (!preg_match('/^Term ([1-3])$/', (string)$data['term'], $termMatch)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid term.']);
    exit();
}

$activeTermNumber = (int)$termMatch[1];
$termName = "Term {$activeTermNumber}";

try {
    $db = getDBConnection();
    ensureEcrDraftTable($db);
    $db->beginTransaction();

    // Lock assignment row and verify not archived
    $stmtAssignmentLock = $db->prepare("
        SELECT sa.id, sa.section_id, sa.subject_id, sa.faculty_id,
               sec.strand_id AS section_strand_id,
               sub.strand_id AS subject_strand_id
        FROM subject_assignments sa
        JOIN sections sec ON sec.id = sa.section_id
        JOIN subjects sub ON sub.id = sa.subject_id
        WHERE sa.id = :assignment_id
            AND NOT EXISTS (
                SELECT 1 FROM resource_archives ra
                WHERE ra.resource_type = 'assignment' AND ra.resource_id = sa.id
            )
            AND NOT EXISTS (
                SELECT 1 FROM resource_archives ra
                WHERE ra.resource_type = 'section' AND ra.resource_id = sec.id
            )
            AND NOT EXISTS (
                SELECT 1 FROM resource_archives ra
                WHERE ra.resource_type = 'subject' AND ra.resource_id = sub.id
            )
            AND NOT EXISTS (
                SELECT 1 FROM resource_archives ra
                WHERE ra.resource_type = 'strand'
                    AND ra.resource_id IN (sec.strand_id, sub.strand_id)
            )
        FOR UPDATE
    ");
    $stmtAssignmentLock->execute(['assignment_id' => $assignmentId]);
    $assignment = $stmtAssignmentLock->fetch(PDO::FETCH_ASSOC);

    if (!$assignment) {
        $db->rollBack();
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'Subject assignment was not found.']);
        exit();
    }

    if ($userRole !== 'admin' && (int)$assignment['faculty_id'] !== $userId) {
        $db->rollBack();
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'You are not assigned to this class.']);
        exit();
    }

    // Check if grades are locked
    $stmtLock = $db->prepare("
        SELECT summaries.is_locked
        FROM ecr_term_summaries summaries
        JOIN users students
            ON students.id = summaries.student_id
            AND students.section_id = :section_id
            AND students.role = 'student'
        WHERE summaries.assignment_id = :assignment_id
            AND summaries.is_locked = 1
        LIMIT 1
    ");
    $stmtLock->execute([
        'assignment_id' => $assignmentId,
        'section_id'    => (int)$assignment['section_id']
    ]);
    $isLocked = $stmtLock->fetchColumn();

    if ((int)$isLocked === 1 && $userRole !== 'admin') {
        $db->rollBack();
        http_response_code(423);
        echo json_encode(['status' => 'error', 'message' => 'Grades are locked and cannot be updated.']);
        exit();
    }

    if (!isEcrAssignmentAvailableForTerm($db, $assignmentId, $termName)) {
        $db->rollBack();
        http_response_code(409);
        echo json_encode([
            'status' => 'error',
            'message' => "{$termName} is not configured for this subject in the curriculum and cannot accept grades."
        ]);
        exit();
    }

    if (isEcrTermLocked($db, $assignmentId, $termName)) {
        $db->rollBack();
        http_response_code(409);
        echo json_encode([
            'status' => 'error',
            'message' => "{$termName} has already been saved and is now read-only."
        ]);
        exit();
    }

    // Fetch valid students in this section
    $stmtStudents = $db->prepare("
        SELECT id
        FROM users
        WHERE section_id = :section_id
          AND role = 'student'
    ");
    $stmtStudents->execute(['section_id' => (int)$assignment['section_id']]);
    $validStudentIds = array_flip(array_map('intval', $stmtStudents->fetchAll(PDO::FETCH_COLUMN)));

    // Fetch valid components & HPS for this assignment and term
    $stmtComponents = $db->prepare("
        SELECT id, category, highest_possible_score
        FROM ecr_assessment_components
        WHERE assignment_id = :assignment_id
          AND term = :term
    ");
    $stmtComponents->execute([
        'assignment_id' => $assignmentId,
        'term'          => $termName
    ]);
    $componentsById = [];
    foreach ($stmtComponents->fetchAll(PDO::FETCH_ASSOC) as $comp) {
        $componentsById[(int)$comp['id']] = [
            'category' => strtoupper(trim((string)$comp['category'])),
            'hps'      => (float)$comp['highest_possible_score']
        ];
    }

    // 1. Validate & Batch Upsert Raw Scores
    $stmtScore = $db->prepare("
        INSERT INTO ecr_student_scores (component_id, student_id, score)
        VALUES (:component_id, :student_id, :score)
        ON DUPLICATE KEY UPDATE score = VALUES(score)
    ");

    $savedScoresCount = 0;
    foreach ($data['scores'] as $item) {
        if (!isset($item['component_id'], $item['student_id'], $item['score'])) {
            continue;
        }

        $componentId = (int)$item['component_id'];
        $studentId = (int)$item['student_id'];
        $rawScore = $item['score'];

        if (
            !is_numeric($rawScore)
            || !is_finite((float)$rawScore)
            || (float)$rawScore < 0
            || (float)$rawScore > 100
        ) {
            $db->rollBack();
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Student scores must be between 0 and 100.']);
            exit();
        }

        $scoreVal = round((float)$rawScore, 2);

        if (!isset($validStudentIds[$studentId])) {
            $db->rollBack();
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'One or more students do not belong to this section.']);
            exit();
        }

        if (!isset($componentsById[$componentId])) {
            $db->rollBack();
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Invalid assessment component for this term.']);
            exit();
        }

        $hps = $componentsById[$componentId]['hps'];
        if ($hps > 0 && $scoreVal > $hps) {
            $db->rollBack();
            http_response_code(400);
            echo json_encode([
                'status' => 'error',
                'message' => "Score ({$scoreVal}) cannot exceed Highest Possible Score ({$hps})."
            ]);
            exit();
        }

        $stmtScore->execute([
            'component_id' => $componentId,
            'student_id'   => $studentId,
            'score'        => $scoreVal
        ]);
        $savedScoresCount++;
    }

    // 2. Process Term Summaries
    $targetStudentIds = [];
    if (isset($data['summaries']) && is_array($data['summaries'])) {
        foreach ($data['summaries'] as $summary) {
            if (isset($summary['student_id']) && isset($validStudentIds[(int)$summary['student_id']])) {
                $targetStudentIds[(int)$summary['student_id']] = $summary;
            }
        }
    }
    foreach (array_keys($validStudentIds) as $sid) {
        if (!isset($targetStudentIds[$sid])) {
            $targetStudentIds[$sid] = ['student_id' => $sid];
        }
    }

    if (!empty($targetStudentIds)) {
        // Compute current-term initial grades from saved scores & HPS when available
        $computedInitials = [];
        if (!empty($componentsById)) {
            $weights = DepEdTransmutation::getDefaultWeights((string)($data['curriculum'] ?? 'strengthened'));

            $hpsTotals = ['WW' => 0.0, 'PT' => 0.0, 'QA' => 0.0];
            foreach ($componentsById as $comp) {
                $cat = $comp['category'];
                if (isset($hpsTotals[$cat])) {
                    $hpsTotals[$cat] += $comp['hps'];
                }
            }

            $compIds = array_keys($componentsById);
            $placeholders = implode(',', array_fill(0, count($compIds), '?'));
            $stmtSavedScores = $db->prepare("
                SELECT student_id, component_id, score
                FROM ecr_student_scores
                WHERE component_id IN ({$placeholders})
            ");
            $stmtSavedScores->execute($compIds);

            $studentCategoryScores = [];
            foreach ($stmtSavedScores->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $sid = (int)$row['student_id'];
                $cid = (int)$row['component_id'];
                $cat = $componentsById[$cid]['category'] ?? '';
                if (isset($hpsTotals[$cat])) {
                    $studentCategoryScores[$sid][$cat] = ($studentCategoryScores[$sid][$cat] ?? 0.0) + (float)$row['score'];
                }
            }

            foreach (array_keys($validStudentIds) as $sid) {
                $initial = 0.0;
                foreach (['WW', 'PT', 'QA'] as $cat) {
                    if ($hpsTotals[$cat] > 0) {
                        $earned = $studentCategoryScores[$sid][$cat] ?? 0.0;
                        $ps = ($earned / $hpsTotals[$cat]) * 100.0;
                        $initial += $ps * ($weights[$cat] ?? 0.0);
                    }
                }
                $computedInitials[$sid] = round($initial, 2);
            }
        }

        $stmtExistingSummaries = $db->prepare("
            SELECT id, term1_transmuted, term2_transmuted, term3_transmuted
            FROM ecr_term_summaries
            WHERE student_id = :student_id AND assignment_id = :assignment_id
            ORDER BY id ASC
            FOR UPDATE
        ");
        $stmtUpdateSummary = $db->prepare("
            UPDATE ecr_term_summaries
            SET term1_transmuted = :t1,
                term2_transmuted = :t2,
                term3_transmuted = :t3,
                final_grade = :final_grade,
                letter_grade = :letter_grade,
                remarks = :remarks,
                submitted_at = NOW()
            WHERE id = :id
        ");
        $stmtDeleteDuplicateSummaries = $db->prepare("
            DELETE FROM ecr_term_summaries
            WHERE student_id = :student_id
              AND assignment_id = :assignment_id
              AND id <> :keep_id
        ");
        $stmtInsertSummary = $db->prepare("
            INSERT INTO ecr_term_summaries (
                student_id, assignment_id, term1_transmuted, term2_transmuted, term3_transmuted,
                final_grade, letter_grade, remarks, is_locked, submitted_at
            ) VALUES (
                :student_id, :assignment_id, :t1, :t2, :t3,
                :final_grade, :letter_grade, :remarks, 0, NOW()
            )
        ");

        foreach ($targetStudentIds as $studentId => $summary) {
            $stmtExistingSummaries->execute([
                'student_id'    => $studentId,
                'assignment_id' => $assignmentId
            ]);
            $existingSummaries = $stmtExistingSummaries->fetchAll(PDO::FETCH_ASSOC);

            $terms = [
                'term1_transmuted' => null,
                'term2_transmuted' => null,
                'term3_transmuted' => null
            ];
            foreach ($existingSummaries as $existingSummary) {
                foreach ($terms as $column => $value) {
                    if ($terms[$column] === null && $existingSummary[$column] !== null) {
                        $terms[$column] = (int)$existingSummary[$column];
                    }
                }
            }

            // Update active term from server-computed initial grade (or fallback to payload initial)
            $activeCol = "term{$activeTermNumber}_transmuted";
            $activeInitialKey = "term{$activeTermNumber}_initial";
            if (isset($computedInitials[$studentId])) {
                $terms[$activeCol] = DepEdTransmutation::transmute($computedInitials[$studentId]);
            } elseif (isset($summary[$activeInitialKey]) && is_numeric($summary[$activeInitialKey])) {
                $terms[$activeCol] = DepEdTransmutation::transmute((float)$summary[$activeInitialKey]);
            }

            // Allow explicit initial values for other terms only when provided in payload
            foreach ([1, 2, 3] as $tNum) {
                if ($tNum === $activeTermNumber) {
                    continue;
                }
                $initialKey = "term{$tNum}_initial";
                $termCol = "term{$tNum}_transmuted";
                if (isset($summary[$initialKey]) && is_numeric($summary[$initialKey])) {
                    $terms[$termCol] = DepEdTransmutation::transmute((float)$summary[$initialKey]);
                }
            }

            $t1 = $terms['term1_transmuted'];
            $t2 = $terms['term2_transmuted'];
            $t3 = $terms['term3_transmuted'];

            $validTerms = array_values(array_filter([$t1, $t2, $t3], static fn($v) => $v !== null));

            $finalGrade  = null;
            $letterGrade = null;
            $remarks     = null;

            if (count($validTerms) > 0) {
                $finalGrade  = round(array_sum($validTerms) / count($validTerms), 2);
                $letterGrade = DepEdTransmutation::getLetterGrade($finalGrade);
                $remarks     = DepEdTransmutation::getRemark($finalGrade);
            }

            $summaryValues = [
                't1'           => $t1,
                't2'           => $t2,
                't3'           => $t3,
                'final_grade'  => $finalGrade,
                'letter_grade' => $letterGrade,
                'remarks'      => $remarks
            ];

            if ($existingSummaries) {
                $keepId = (int)$existingSummaries[0]['id'];
                $stmtUpdateSummary->execute($summaryValues + ['id' => $keepId]);
                $stmtDeleteDuplicateSummaries->execute([
                    'student_id'    => $studentId,
                    'assignment_id' => $assignmentId,
                    'keep_id'       => $keepId
                ]);
            } else {
                $stmtInsertSummary->execute($summaryValues + [
                    'student_id'    => $studentId,
                    'assignment_id' => $assignmentId
                ]);
            }
        }
    }

    // 3. Log Activity using ActivityLogger
    ActivityLogger::log(
        $db,
        $userId,
        'SAVE_ECR_SCORES',
        'ecr_student_scores',
        [
            'assignment_id' => $assignmentId,
            'term'          => $termName,
            'scores_saved'  => $savedScoresCount,
            'ip'            => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
        ]
    );

    $stmtDeleteDraft = $db->prepare("
        DELETE FROM ecr_score_drafts
        WHERE user_id = :user_id AND assignment_id = :assignment_id AND term = :term
    ");
    $stmtDeleteDraft->execute([
        'user_id'       => $userId,
        'assignment_id' => $assignmentId,
        'term'          => $termName
    ]);

    $db->commit();

    echo json_encode([
        'status'  => 'success',
        'message' => "Successfully saved {$savedScoresCount} student score entries and updated term summaries."
    ]);

} catch (PDOException $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Database error: ' . $e->getMessage()]);
}