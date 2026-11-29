<?php
session_start();
require_once __DIR__ . '/../../config/database.php';
$conn = getDBConnection();

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header('Location: ../../manifest/login.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: curriculum_guide.php?error=invalid_request');
    exit();
}

$id = isset($_POST['subject_id']) ? (int) $_POST['subject_id'] : 0;
$strand_id = isset($_POST['strand_id']) && $_POST['strand_id'] !== '' ? (int) $_POST['strand_id'] : null;
$curriculum_version = trim($_POST['curriculum_version'] ?? '');
$type = trim($_POST['type'] ?? 'Core');
$grade_level = isset($_POST['grade_level']) ? (int) $_POST['grade_level'] : 0;
$term = trim($_POST['term'] ?? '');
$subject_code = trim($_POST['subject_code'] ?? '');
$subject_name = trim($_POST['subject_name'] ?? '');
$units = isset($_POST['units']) ? (int) $_POST['units'] : 3;

if (
    $id <= 0 ||
    !in_array($curriculum_version, ['Legacy', 'Strengthened'], true) ||
    !in_array($type, ['Core', 'Applied', 'Specialized', 'Elective'], true) ||
    !in_array($grade_level, [11, 12], true) ||
    $units < 1 ||
    $term === '' ||
    $subject_code === '' ||
    $subject_name === ''
) {
    header('Location: curriculum_guide.php?error=missing_fields');
    exit();
}

try {
    $conn->beginTransaction();

    if ($curriculum_version === 'Legacy' && in_array($term, ['1st', '2nd', '3rd', 'Full Year'], true)) {
        throw new Exception('invalid_term');
    }
    if ($curriculum_version === 'Strengthened' && in_array($term, ['1st Sem', '2nd Sem'], true)) {
        throw new Exception('invalid_term');
    }

    $stmt = $conn->prepare('UPDATE subjects SET curriculum_version = ?, strand_id = ?, type = ?, grade_level = ?, term = ?, subject_code = ?, subject_name = ?, units = ? WHERE id = ?');
    $stmt->execute([$curriculum_version, $strand_id, $type, $grade_level, $term, $subject_code, $subject_name, $units, $id]);

    if ($stmt->rowCount() === 0) {
        $existsStmt = $conn->prepare('SELECT curriculum_version FROM subjects WHERE id = ?');
        $existsStmt->execute([$id]);
        $curr_version = $existsStmt->fetchColumn();
    } else {
        $curr_version = $curriculum_version;
    }
    if ($curr_version === false) {
        throw new Exception('subject_not_found');
    }

    // Log the subject update utilizing the structured details column
    $logStmt = $conn->prepare("
        INSERT INTO activity_logs (user_id, action, affected_table, ip_address, details)
        VALUES (:user_id, :action, 'subjects', :ip_address, :details)
    ");
    $logStmt->execute([
        'user_id'    => (int) $_SESSION['user_id'],
        'action'     => 'UPDATE_SUBJECT',
        'ip_address' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
        'details'    => json_encode([
            'subject_id'         => $id,
            'strand_id'          => $strand_id,
            'subject_code'       => $subject_code,
            'subject_name'       => $subject_name,
            'grade_level'        => $grade_level,
            'term'               => $term,
            'type'               => $type,
            'units'              => $units,
            'curriculum_version' => $curr_version
        ])
    ]);

    $conn->commit();
    $redirect_version = is_string($curr_version) ? $curr_version : 'Strengthened';
    header('Location: curriculum_guide.php?version=' . urlencode($redirect_version) . '&msg=success');
    exit();
} catch (Exception $e) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }
    error_log('Subject update failed: ' . $e->getMessage());
    $err = $e->getMessage();
    if (!in_array($err, ['subject_not_found', 'invalid_term'], true)) {
        $err = 'update_failed';
    }
    $redirect_version = in_array($curriculum_version, ['Legacy', 'Strengthened'], true)
        ? $curriculum_version
        : 'Strengthened';
    header('Location: curriculum_guide.php?version=' . urlencode($redirect_version) . '&error=' . urlencode($err));
    exit();
}