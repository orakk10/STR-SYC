<?php
session_start();
require_once __DIR__ . '/../../config/database.php';
$conn = getDBConnection();

// 1. Access Control
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header('Location: ../../manifest/login.php');
    exit();
}

// 2. Request Method Check
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: curriculum_guide.php?error=invalid_request');
    exit();
}

// 3. Extract and Sanitize Inputs
$subject_id   = isset($_POST['subject_id']) ? (int) $_POST['subject_id'] : 0;
$strand_id    = isset($_POST['strand_id']) && $_POST['strand_id'] !== '' ? (int) $_POST['strand_id'] : null;
$curriculum_version = trim($_POST['curriculum_version'] ?? '');
$type         = trim($_POST['type'] ?? 'Core');
$grade_level  = isset($_POST['grade_level']) ? (int) $_POST['grade_level'] : 0;
$term         = trim($_POST['term'] ?? '');
$subject_code = trim($_POST['subject_code'] ?? '');
$subject_name = trim($_POST['subject_name'] ?? '');
$units        = isset($_POST['units']) ? (int) $_POST['units'] : 3;

// Fallback check if the frontend still submits 'semester' instead of 'term'
if (empty($term) && isset($_POST['semester'])) {
    $term = trim($_POST['semester']);
}

// 4. Validate Inputs
if (
    !in_array($curriculum_version, ['Legacy', 'Strengthened'], true)
    || !in_array($type, ['Core', 'Applied', 'Specialized', 'Elective'], true)
    || !in_array($grade_level, [11, 12], true)
    || $units < 1
    || $term === ''
    || $subject_code === ''
    || $subject_name === ''
) {
    header('Location: curriculum_guide.php?error=missing_fields');
    exit();
}

if ($curriculum_version === 'Legacy' && in_array($term, ['1st', '2nd', '3rd', 'Full Year'], true)) {
    header('Location: curriculum_guide.php?version=Legacy&error=invalid_term');
    exit();
}

if ($curriculum_version === 'Strengthened' && in_array($term, ['1st Sem', '2nd Sem'], true)) {
    header('Location: curriculum_guide.php?version=Strengthened&error=invalid_term');
    exit();
}

try {
    $conn->beginTransaction();

    // 5. Insert or Update Database Record
    if ($subject_id > 0) {
        // Update existing subject
        $stmt = $conn->prepare('UPDATE subjects SET curriculum_version = ?, strand_id = ?, type = ?, grade_level = ?, term = ?, subject_code = ?, subject_name = ?, units = ? WHERE id = ?');
        $stmt->execute([$curriculum_version, $strand_id, $type, $grade_level, $term, $subject_code, $subject_name, $units, $subject_id]);
        $action = 'UPDATE_SUBJECT';
    } else {
        // Insert new subject
        $stmt = $conn->prepare('INSERT INTO subjects (curriculum_version, strand_id, type, grade_level, term, subject_code, subject_name, units) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$curriculum_version, $strand_id, $type, $grade_level, $term, $subject_code, $subject_name, $units]);
        $subject_id = (int) $conn->lastInsertId();
        $action = 'CREATE_SUBJECT';
    }

    // Log the subject creation or update utilizing the structured details column
    $logStmt = $conn->prepare("
        INSERT INTO activity_logs (user_id, action, affected_table, ip_address, details)
        VALUES (:user_id, :action, 'subjects', :ip_address, :details)
    ");
    $logStmt->execute([
        'user_id'    => (int) $_SESSION['user_id'],
        'action'     => $action,
        'ip_address' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
        'details'    => json_encode([
            'subject_id'   => $subject_id,
            'strand_id'    => $strand_id,
            'subject_code' => $subject_code,
            'subject_name' => $subject_name,
            'grade_level'  => $grade_level,
            'term'         => $term,
            'type'         => $type,
            'units'        => $units,
            'curriculum_version' => $curriculum_version
        ])
    ]);

    $conn->commit();
    header('Location: curriculum_guide.php?version=' . urlencode($curriculum_version) . '&msg=success');
    exit();
} catch (Exception $e) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }
    error_log('Subject save failed: ' . $e->getMessage());
    header('Location: curriculum_guide.php?error=save_failed');
    exit();
}