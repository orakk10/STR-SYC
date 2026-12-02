<?php
session_start();
require_once __DIR__ . '/../../config/database.php';
$conn = getDBConnection();

// Access Control
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../../manifest/login.php");
    exit();
}

$conn->exec("
    CREATE TABLE IF NOT EXISTS alumni_record_requests (
        id INT(11) NOT NULL AUTO_INCREMENT,
        alumni_id INT(11) NOT NULL,
        record_type ENUM('SF9','SF10','Certificate') NOT NULL DEFAULT 'SF9',
        purpose VARCHAR(255) DEFAULT NULL,
        status ENUM('pending','approved','denied','completed') NOT NULL DEFAULT 'pending',
        admin_notes VARCHAR(255) DEFAULT NULL,
        requested_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        processed_at TIMESTAMP NULL DEFAULT NULL,
        PRIMARY KEY (id),
        KEY alumni_id_status (alumni_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
");

$conn->exec("
    DELETE FROM alumni_record_requests
    WHERE status = 'completed'
      AND processed_at IS NOT NULL
      AND processed_at <= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 10 DAY)
");

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION['csrf_token'];
$record_request_message = '';
$record_request_error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'complete_record_request') {
    if (!hash_equals($csrf_token, (string) ($_POST['csrf_token'] ?? ''))) {
        $record_request_error = 'Invalid request. Please refresh the page and try again.';
    } else {
        $request_id = (int) ($_POST['request_id'] ?? 0);
        try {
            $requestStmt = $conn->prepare("
                SELECT rr.id, rr.record_type, rr.purpose, rr.admin_notes,
                       u.full_name, u.lrn, u.username
                FROM alumni_record_requests rr
                INNER JOIN users u ON u.id = rr.alumni_id
                WHERE rr.id = :request_id AND rr.status = 'approved'
            ");
            $requestStmt->execute([':request_id' => $request_id]);
            $requestRow = $requestStmt->fetch(PDO::FETCH_ASSOC);

            if (!$requestRow) {
                $record_request_error = 'Only an approved request can be marked complete.';
            } else {
                $conn->beginTransaction();
                $completeStmt = $conn->prepare("
                    UPDATE alumni_record_requests
                    SET status = 'completed', processed_at = CURRENT_TIMESTAMP
                    WHERE id = :request_id AND status = 'approved'
                ");
                $completeStmt->execute([':request_id' => $request_id]);
                if ($completeStmt->rowCount() === 1) {
                    $logStmt = $conn->prepare("
                        INSERT INTO activity_logs (user_id, action, affected_table, ip_address, details)
                        VALUES (:user_id, 'COMPLETE_ALUMNI_RECORD_REQUEST', 'alumni_record_requests', :ip_address, :details)
                    ");
                    $logStmt->execute([
                        ':user_id' => (int) $_SESSION['user_id'],
                        ':ip_address' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
                        ':details' => json_encode([
                            'request_id' => $request_id,
                            'alumni_name' => $requestRow['full_name'],
                            'lrn' => $requestRow['lrn'],
                            'record_type' => $requestRow['record_type'],
                            'purpose' => $requestRow['purpose'],
                            'admin_notes' => $requestRow['admin_notes'],
                        ]),
                    ]);
                    $conn->commit();
                    $record_request_message = 'The alumni record request has been marked complete.';
                } else {
                    $conn->rollBack();
                    $record_request_error = 'Only an approved request can be marked complete.';
                }
            }
        } catch (Throwable $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            error_log('Alumni record request completion failed: ' . $e->getMessage());
            $record_request_error = 'The request could not be completed. Please try again.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'process_record_request') {
    if (!hash_equals($csrf_token, (string) ($_POST['csrf_token'] ?? ''))) {
        $record_request_error = 'Invalid request. Please refresh the page and try again.';
    } else {
        $request_id = (int) ($_POST['request_id'] ?? 0);
        $status = (string) ($_POST['status'] ?? '');
        $admin_notes = trim((string) ($_POST['admin_notes'] ?? ''));
        if (strlen($admin_notes) > 255) {
            $admin_notes = substr($admin_notes, 0, 255);
        }
        if ($request_id > 0 && in_array($status, ['approved', 'denied'], true)) {
            try {
                $requestStmt = $conn->prepare("
                    SELECT rr.id, rr.record_type, rr.purpose,
                           u.full_name, u.lrn, u.username
                    FROM alumni_record_requests rr
                    INNER JOIN users u ON u.id = rr.alumni_id
                    WHERE rr.id = :request_id AND rr.status = 'pending'
                ");
                $requestStmt->execute([':request_id' => $request_id]);
                $requestRow = $requestStmt->fetch(PDO::FETCH_ASSOC);

                if (!$requestRow) {
                    $record_request_error = 'This request is no longer pending and was not changed.';
                } else {
                    $conn->beginTransaction();
                    $processStmt = $conn->prepare("
                        UPDATE alumni_record_requests
                        SET status = :status, admin_notes = :admin_notes, processed_at = CURRENT_TIMESTAMP
                        WHERE id = :request_id AND status = 'pending'
                    ");
                    $processStmt->execute([
                        ':status' => $status,
                        ':admin_notes' => $admin_notes !== '' ? $admin_notes : null,
                        ':request_id' => $request_id,
                    ]);
                    if ($processStmt->rowCount() === 1) {
                        $action = $status === 'approved'
                            ? 'APPROVE_ALUMNI_RECORD_REQUEST'
                            : 'DENY_ALUMNI_RECORD_REQUEST';
                        $logStmt = $conn->prepare("
                            INSERT INTO activity_logs (user_id, action, affected_table, ip_address, details)
                            VALUES (:user_id, :action, 'alumni_record_requests', :ip_address, :details)
                        ");
                        $logStmt->execute([
                            ':user_id' => (int) $_SESSION['user_id'],
                            ':action' => $action,
                            ':ip_address' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
                            ':details' => json_encode([
                                'request_id' => $request_id,
                                'status' => $status,
                                'alumni_name' => $requestRow['full_name'],
                                'lrn' => $requestRow['lrn'],
                                'record_type' => $requestRow['record_type'],
                                'purpose' => $requestRow['purpose'],
                                'admin_notes' => $admin_notes !== '' ? $admin_notes : null,
                            ]),
                        ]);
                        $conn->commit();
                        $record_request_message = 'The alumni record request has been updated.';
                    } else {
                        $conn->rollBack();
                        $record_request_error = 'This request is no longer pending and was not changed.';
                    }
                }
            } catch (Throwable $e) {
                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }
                error_log('Alumni record request processing failed: ' . $e->getMessage());
                $record_request_error = 'The request could not be updated. Please try again.';
            }
        } else {
            $record_request_error = 'Choose approve or deny for a pending request.';
        }
    }
}

// Fetch one page of archived students with Strand details
$archive_limit = 30;
$archive_total = (int) $conn->query("SELECT COUNT(*) FROM archived_students")->fetchColumn();
$archive_total_pages = max(1, (int) ceil($archive_total / $archive_limit));
$archive_page = max(1, (int) ($_GET['archive_page'] ?? 1));
$archive_page = min($archive_page, $archive_total_pages);
$archive_offset = ($archive_page - 1) * $archive_limit;

$query = "SELECT a.*, s.strand_name 
           FROM archived_students a 
           LEFT JOIN strands s ON a.strand_id = s.id 
           ORDER BY a.batch_year DESC, a.full_name ASC
           LIMIT $archive_limit OFFSET $archive_offset";
$archive_list = $conn->query($query)->fetchAll(PDO::FETCH_ASSOC);

// Fetch unique years and strands for the filter dropdowns
$years_query = $conn->query("SELECT DISTINCT batch_year FROM archived_students ORDER BY batch_year DESC")->fetchAll(PDO::FETCH_ASSOC);
$strands_query = $conn->query("SELECT * FROM strands ORDER BY strand_name ASC")->fetchAll(PDO::FETCH_ASSOC);

$grade11_sections = $conn->query("
    SELECT s.id, s.section_name, s.strand_id, s.academic_year, s.curriculum_version,
           COALESCE(st.strand_name, 'General / Multi-Cluster') AS strand_name,
           COUNT(u.id) AS student_count
    FROM sections s
    INNER JOIN users u ON u.section_id = s.id AND u.role = 'student'
    LEFT JOIN strands st ON st.id = s.strand_id
    WHERE s.grade_level = 11
    GROUP BY s.id, s.section_name, s.strand_id, s.academic_year, s.curriculum_version, st.strand_name
    ORDER BY s.academic_year DESC, s.section_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$grade12_sections = $conn->query("
    SELECT s.id, s.section_name, s.strand_id, s.academic_year, s.curriculum_version,
           COALESCE(st.strand_name, 'General / Multi-Cluster') AS strand_name
    FROM sections s
    LEFT JOIN strands st ON st.id = s.strand_id
    WHERE s.grade_level = 12
    ORDER BY s.academic_year DESC, s.section_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$requests_limit = 5;
$requests_total = (int) $conn->query("
    SELECT COUNT(*)
    FROM alumni_record_requests rr
    INNER JOIN users u ON u.id = rr.alumni_id
")->fetchColumn();
$requests_total_pages = max(1, (int) ceil($requests_total / $requests_limit));
$requests_page = max(1, (int) ($_GET['requests_page'] ?? 1));
$requests_page = min($requests_page, $requests_total_pages);
$requests_offset = ($requests_page - 1) * $requests_limit;

$record_requests = $conn->query("
    SELECT rr.id, rr.alumni_id, rr.record_type, rr.purpose, rr.status,
           rr.admin_notes, rr.requested_at, rr.processed_at,
           u.full_name, u.username, u.lrn
    FROM alumni_record_requests rr
    INNER JOIN users u ON u.id = rr.alumni_id
    ORDER BY
        CASE rr.status WHEN 'pending' THEN 1 WHEN 'approved' THEN 2 ELSE 3 END,
        rr.requested_at DESC,
        rr.id DESC
    LIMIT $requests_limit OFFSET $requests_offset
")->fetchAll(PDO::FETCH_ASSOC);

$archive_showing_from = $archive_total > 0 ? $archive_offset + 1 : 0;
$archive_showing_to = min($archive_offset + $archive_limit, $archive_total);
$requests_showing_from = $requests_total > 0 ? $requests_offset + 1 : 0;
$requests_showing_to = min($requests_offset + $requests_limit, $requests_total);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Graduate Archive | STRAND-SYNC</title>
    <link rel="stylesheet" href="../../assets/css/dashboard.css">
    <style>
        /* Base Viewport Layout Setup */
        body { 
            margin: 0;
            padding: 0;
            overflow-x: hidden;
            overflow-y: auto;
        }

        .dashboard-wrapper { 
            display: flex; 
            min-height: 100vh; 
            height: auto;
            width: 100%;
            overflow: visible;
            position: relative;
        }

        /* Fluid Content Area Configuration */
        main.content { 
            flex-grow: 1;
            margin-left: 260px; /* Desktop Sidebar Width */
            padding: 30px;
            width: 100%;
            max-width: 100%;
            min-height: 100vh;
            height: auto;
            box-sizing: border-box;
            display: flex; 
            flex-direction: column; 
            transition: margin-left 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            overflow: visible;
        }

        .table-container { 
            height: auto;
            overflow-y: visible;
            overflow-x: auto; 
            background: white;
            padding: 25px;
            border-radius: 12px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);
        }

        /* Archive-Specific Styling */
        .batch-year-tag { 
            background: #dbeafe; 
            color: #1e40af; 
            padding: 4px 10px; 
            border-radius: 999px; 
            font-weight: bold; 
            font-size: 0.75rem; 
        }
        
        .filter-bar {
            background: white;
            padding: 20px;
            border-radius: 12px;
            margin-bottom: 25px;
            border: 1px solid #e2e8f0;
            display: flex;
            flex-wrap: wrap;
            gap: 15px;
            align-items: center;
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
        }

        .filter-group { 
            display: flex; 
            flex-direction: column; 
            gap: 5px; flex: 1; 
            min-width: 200px; 
        }

        .filter-group label { 
            font-size: 0.75rem; 
            font-weight: bold; 
            color: #64748b; 
            text-transform: uppercase; 
        }

        .filter-group input, .filter-group select { 
            padding: 10px; 
            border: 1px solid #cbd5e1; 
            border-radius: 8px; 
            font-size: 0.9rem;
        }

        .btn-restore-action {
            background: #6366f1;
            color: white;
            padding: 6px 12px;
            border: 0;
            border-radius: 6px;
            text-decoration: none;
            font-size: 0.8rem;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.2s;
        }

        .btn-restore-action:hover { 
            background: #4f46e5; 
        }

        .archive-banner {
            background: #1e293b;
            color: white;
            padding: 25px;
            border-radius: 12px;
            margin-bottom: 25px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .btn-run-archive {
            background: #ef4444;
            color: white;
            border: none;
            padding: 12px 24px;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 700;
            transition: transform 0.1s;
        }
        .btn-run-archive:hover { 
            background: #dc2626; 
            transform: scale(1.02); 
        }

        .promotion-banner {
            background: #334155;
            color: white;
            padding: 22px;
            border-radius: 12px;
            margin-bottom: 25px;
            display: grid;
            grid-template-columns: minmax(260px, 1fr) minmax(360px, 1fr);
            align-items: center;
            gap: 24px;
        }

        .promotion-banner h2 {
            margin: 0 0 6px;
            font-size: 1.15rem;
        }

        .promotion-banner p {
            margin: 0;
            opacity: 0.85;
            font-size: 0.9rem;
            line-height: 1.5;
        }

        .promotion-controls {
            display: grid;
            gap: 8px;
        }

        .promotion-controls select {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid #cbd5e1;
            border-radius: 7px;
            font-size: 0.9rem;
        }

        .promotion-controls select:disabled {
            background: #cbd5e1;
            color: #475569;
        }

        .btn-promote {
            justify-self: start;
            background: #ef4444;
            color: white;
            border: 0;
            padding: 10px 20px;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 700;
        }

        .btn-promote:hover {
            background: #dc2626;
        }

        .record-request-panel {
            background: white;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);
            margin-bottom: 25px;
            padding: 20px;
            overflow-x: auto;
        }

        .record-request-panel h2 {
            margin: 0 0 15px;
        }

        .record-request-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 900px;
        }

        .record-request-table th,
        .record-request-table td {
            border: 1px solid #e2e8f0;
            padding: 10px;
            text-align: left;
            vertical-align: middle;
        }

        .record-request-table th {
            background: #f8fafc;
        }

        .table-pagination {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-top: 14px;
            color: #64748b;
            font-size: 0.9rem;
        }

        .table-pagination-controls {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .table-pagination a {
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            padding: 7px 11px;
            color: #334155;
            background: white;
            text-decoration: none;
        }

        .table-pagination a:hover {
            background: #f1f5f9;
        }

        .request-action-form {
            display: grid;
            grid-template-columns: 120px 1fr auto;
            gap: 8px;
        }

        .request-action-form select,
        .request-action-form input {
            width: 100%;
            box-sizing: border-box;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            padding: 8px;
        }

        .request-action-form button {
            border: 0;
            border-radius: 6px;
            background: #2563eb;
            color: white;
            padding: 8px 12px;
            cursor: pointer;
        }

        .request-complete-form {
            display: inline-block;
            margin-left: 6px;
        }

        .request-complete-form button {
            border: 0;
            border-radius: 6px;
            background: #16a34a;
            color: white;
            padding: 8px 12px;
            cursor: pointer;
        }

        /* --- BURGER TOGGLE UTILITIES --- */
        .mobile-toggle {
            display: none;
            transition: opacity 0.2s ease, visibility 0.2s ease;
            z-index: 999;
        }

        /* Hide burger when sidebar menu slides open */
        .mobile-toggle.hidden {
            opacity: 0;
            visibility: hidden;
            pointer-events: none;
        }

        .sidebar-close {
            display: none;
            background: none;
            border: none;
            color: white;
            font-size: 1.5rem;
            cursor: pointer;
            padding: 0 5px;
            line-height: 1;
        }

        .sidebar {
            height: 100vh;
            overflow-y: auto;
            overflow-x: hidden;
            box-sizing: border-box;
        }

        .sidebar::-webkit-scrollbar {
            width: 6px;
        }

        .sidebar::-webkit-scrollbar-track {
            background: transparent;
        }

        .sidebar::-webkit-scrollbar-thumb {
            background-color: rgba(255, 255, 255, 0.25);
            border-radius: 10px;
        }

        .sidebar::-webkit-scrollbar-thumb:hover {
            background-color: rgba(255, 255, 255, 0.4);
        }


        /* Viewport Breakpoints Override Rules */
        @media (max-width: 1024px) {
            body { overflow: auto; }
            
            .sidebar { 
                position: fixed; 
                left: -260px; 
                transition: 0.3s; 
                z-index: 1050; 
            }
            .sidebar.active { left: 0; }
            
            .mobile-toggle { 
                display: block; 
                position: fixed; 
                top: 15px; 
                left: 15px; 
                z-index: 1100; 
                background: #2563eb; 
                color: white; 
                border: none; 
                padding: 10px 15px; 
                border-radius: 4px; 
            }

            main.content { 
                margin-left: 0 !important; 
                width: 100%; 
                height: auto; 
                overflow: visible;
                padding: 15px; 
                padding-top: 60px;
            }

            .table-container { 
                overflow-y: visible; 
                max-height: none; 
                padding: 15px;
            }

            #sidebar.active .sidebar-close {
                display: block;
            }

            .filter-bar { 
                flex-direction: column; 
                align-items: stretch; 
            }
            .archive-banner { 
                flex-direction: column; 
                text-align: center; 
                gap: 20px; 
            }
            .promotion-banner {
                grid-template-columns: 1fr;
                gap: 16px;
            }
        }

        #sidebar:not(.active) ~ main.content { 
            margin-left: 0; 
            width: 100%; 
        }
    </style>
</head>
<body>
    <button class="mobile-toggle" id="mobileBurger" onclick="toggleSidebar()">☰</button>

    <div class="dashboard-wrapper">
        <nav class="sidebar" id="sidebar">
            <div class="sidebar-header" style="display: flex; justify-content: space-between; align-items: center; width: 100%;">
                <h3>STRAND-SYNC</h3>
                <button class="sidebar-close" onclick="toggleSidebar()">✕</button>
            </div>
            <ul class="menu">
                <li><a href="admin_dashboard.php">Dashboard</a></li>
                <li><a href="manage_strands.php">Manage Strands</a></li>
                <li><a href="curriculum_guide.php">Curriculum Guide</a></li>
                <li><a href="manage_sections.php">Manage Sections</a></li>
                <li><a href="manage_assignments.php">Teaching Assignments</a></li>
                <li><a href="admin_schedule.php">Manage Schedule</a></li>
                <li><a href="manage_users.php">Manage Users</a></li>
                <li><a href="admin_master_list.php">Master List</a></li>
                <li><a href="admin_logs.php">Activity Logs</a></li>
                <li><a href="admin_archive.php" class="active">Graduate Archive</a></li>
                <!-- <li><a href="admin_archive.php#record-requests">Alumni Record Requests</a></li> -->
                <li><a href="../../manifest/logout.php" class="logout">Logout</a></li>
            </ul>
        </nav>

        <main class="content">
            <header class="content-header">
                <h1>Graduate Archive</h1>
                <p>Manage and search historical records of graduated students.</p>
            </header>

            <?php if (isset($_GET['status'])): ?>
                <?php
                    $statusMessages = [
                        'archived' => ['Eligible Grade 12 students were archived. Students must be verified for every subject assignment and have a passing grade (75+) in each; all others remain active.', '#dcfce7', '#166534', '#bbf7d0'],
                        'promoted' => ['Students verified for every subject assignment were moved to Grade 12. Students missing any verification remained in Grade 11.', '#dcfce7', '#166534', '#bbf7d0'],
                        'no_students' => ['No eligible students were found for that operation. No records were changed.', '#fffbeb', '#92400e', '#fef3c7'],
                        'restored' => ['Student account restored successfully.', '#dcfce7', '#166534', '#bbf7d0'],
                        'error' => ['The requested archive operation could not be completed. No records were changed.', '#fee2e2', '#991b1b', '#fecaca']
                    ];
                    $status = $statusMessages[$_GET['status']] ?? null;
                ?>
                <?php if ($status): ?>
                    <div role="status" style="background: <?= $status[1] ?>; color: <?= $status[2] ?>; padding: 15px; border-radius: 8px; margin-bottom: 20px; border: 1px solid <?= $status[3] ?>;">
                        <?= htmlspecialchars($status[0], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($record_request_message): ?>
                <div role="status" style="background:#dcfce7;color:#166534;padding:15px;border-radius:8px;margin-bottom:20px;border:1px solid #bbf7d0;">
                    <?php echo htmlspecialchars($record_request_message, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>
            <?php if ($record_request_error): ?>
                <div role="alert" style="background:#fee2e2;color:#991b1b;padding:15px;border-radius:8px;margin-bottom:20px;border:1px solid #fecaca;">
                    <?php echo htmlspecialchars($record_request_error, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <section class="record-request-panel" id="record-requests">
                <h2>Alumni Record Requests</h2>
                <?php if (!empty($record_requests)): ?>
                    <table class="record-request-table">
                        <thead>
                            <tr>
                                <th>Alumni</th>
                                <th>LRN</th>
                                <th>Record</th>
                                <th>Purpose</th>
                                <th>Requested</th>
                                <th>Status / Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($record_requests as $request): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($request['full_name'], ENT_QUOTES, 'UTF-8'); ?></strong><br><?php echo htmlspecialchars($request['username'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($request['lrn'] ?: 'N/A', ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($request['record_type'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($request['purpose'] ?: 'Not specified', ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($request['requested_at'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td>
                                        <strong><?php echo htmlspecialchars(ucfirst($request['status']), ENT_QUOTES, 'UTF-8'); ?></strong>
                                        <?php if ($request['status'] === 'pending'): ?>
                                            <form method="post" class="request-action-form">
                                                <input type="hidden" name="action" value="process_record_request">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="request_id" value="<?php echo (int) $request['id']; ?>">
                                                <select name="status" aria-label="Request decision" required>
                                                    <option value="approved">Approve</option>
                                                    <option value="denied">Deny</option>
                                                </select>
                                                <input type="text" name="admin_notes" maxlength="255" value="<?php echo htmlspecialchars($request['admin_notes'] ?: '', ENT_QUOTES, 'UTF-8'); ?>" placeholder="Admin notes">
                                                <button type="submit">Update</button>
                                            </form>
                                        <?php elseif ($request['status'] === 'approved'): ?>
                                            <?php if ($request['record_type'] === 'SF9'): ?>
                                                <a class="btn-restore-action" href="../faculty/sf9-reportcard.php?record_request_id=<?php echo (int) $request['id']; ?>&amp;print=1" target="_blank">Print SF9 copy</a>
                                            <?php elseif ($request['record_type'] === 'SF10'): ?>
                                                <a class="btn-restore-action" href="../faculty/sf10-record.php?record_request_id=<?php echo (int) $request['id']; ?>&amp;print=1" target="_blank">Print SF10 copy</a>
                                            <?php endif; ?>
                                            <form method="post" class="request-complete-form" data-confirm-title="Confirm Completion" data-confirm-label="Mark Complete" data-confirm-message="Confirm that the requested copy has been printed and mark this request complete?">
                                                <input type="hidden" name="action" value="complete_record_request">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="request_id" value="<?php echo (int) $request['id']; ?>">
                                                <button type="submit">Mark Complete</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if (!empty($request['admin_notes'])): ?>
                                            <div><?php echo htmlspecialchars($request['admin_notes'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <p>No alumni record requests have been submitted.</p>
                <?php endif; ?>
                <nav class="table-pagination" aria-label="Alumni record request pages">
                    <span>Showing <?php echo $requests_showing_from; ?>–<?php echo $requests_showing_to; ?> of <?php echo $requests_total; ?> requests</span>
                    <div class="table-pagination-controls">
                        <?php if ($requests_page > 1): ?>
                            <a href="?requests_page=<?php echo $requests_page - 1; ?>&amp;archive_page=<?php echo $archive_page; ?>#record-requests">Previous</a>
                        <?php endif; ?>
                        <span>Page <?php echo $requests_page; ?> of <?php echo $requests_total_pages; ?></span>
                        <?php if ($requests_page < $requests_total_pages): ?>
                            <a href="?requests_page=<?php echo $requests_page + 1; ?>&amp;archive_page=<?php echo $archive_page; ?>#record-requests">Next</a>
                        <?php endif; ?>
                    </div>
                </nav>
            </section>

            <div class="archive-banner">
                <div>
                    <h3 style="margin: 0; font-size: 1.2rem;">Run End-of-Year Archive</h3>
                    <p style="margin: 5px 0 0; opacity: 0.8; font-size: 0.9rem;">Only active Grade 12 students verified for every subject assignment and passing (75+) in each subject are archived as alumni. All others remain active. Batch year comes from each section’s academic year.</p>
                </div>
                <form action="process_archive.php" method="POST" data-confirm-title="Confirm Archiving" data-confirm-label="Start Archiving" data-confirm-variant="danger" data-confirm-message="Archive eligible Grade 12 students who are verified for every subject and have passing grades (75+) in each subject? Other students will remain active.">
                    <button type="submit" name="trigger_archive" class="btn-run-archive">📦 Start Archiving</button>
                </form>
            </div>

            <section class="promotion-banner">
                <div>
                    <h2>Promote Grade 11 Students</h2>
                    <p>Choose the current Grade 11 section and its Grade 12 destination. Students must be verified for every subject assignment before they can move.</p>
                </div>
                <form class="promotion-controls" action="process_promote.php" method="POST" data-confirm-title="Confirm Promotion" data-confirm-label="Promote" data-confirm-message="Promote only students verified for every subject assignment to the selected Grade 12 section?">
                    <select id="sourceSection" name="source_section_id" required>
                        <option value="">Select Grade 11 section</option>
                        <?php foreach ($grade11_sections as $section): ?>
                            <option
                                value="<?php echo (int) $section['id']; ?>"
                                data-strand="<?php echo (int) ($section['strand_id'] ?? 0); ?>"
                                data-curriculum="<?php echo htmlspecialchars($section['curriculum_version'], ENT_QUOTES, 'UTF-8'); ?>"
                            ><?php echo htmlspecialchars($section['section_name'] . ' · ' . $section['strand_name'] . ' · ' . $section['academic_year'] . ' (' . (int) $section['student_count'] . ' students)', ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select id="destinationSection" name="destination_section_id" required disabled>
                        <option value="">Select Grade 12 destination</option>
                        <?php foreach ($grade12_sections as $section): ?>
                            <option
                                value="<?php echo (int) $section['id']; ?>"
                                data-strand="<?php echo (int) ($section['strand_id'] ?? 0); ?>"
                                data-curriculum="<?php echo htmlspecialchars($section['curriculum_version'], ENT_QUOTES, 'UTF-8'); ?>"
                            ><?php echo htmlspecialchars($section['section_name'] . ' · ' . $section['strand_name'] . ' · ' . $section['academic_year'], ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn-promote" id="promoteButton" disabled>Promote Verified Students</button>
                </form>
            </section>

            <div class="filter-bar">
                <div class="filter-group" style="flex: 2;">
                    <label>Quick Search</label>
                    <input type="text" id="archiveSearch" placeholder="Search by name, LRN, or username..." onkeyup="runFilters()">
                </div>
                <div class="filter-group">
                    <label>Batch Year</label>
                    <select id="batchFilter" onchange="runFilters()">
                        <option value="">All Batches</option>
                       <?php foreach ($years_query as $y): ?>
                            <option value="<?php echo $y['batch_year']; ?>">Batch <?php echo $y['batch_year']; ?></option>
                       <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-group">
                    <label>Strand</label>
                    <select id="strandFilter" onchange="runFilters()">
                        <option value="">All Strands</option>
                        <?php foreach ($strands_query as $s): ?>
                            <option value="<?php echo htmlspecialchars($s['strand_name']); ?>"><?php echo htmlspecialchars($s['strand_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="table-container" id="archived-alumni">
                <table>
                    <thead>
                        <tr style="text-align: left;">
                            <th>LRN / Username</th>
                            <th>Student Name</th>
                            <th>Strand</th>
                            <th>Batch</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody id="archiveTableBody">
                        <?php if (!empty($archive_list)): ?>
                            <?php foreach ($archive_list as $row): ?>
                            <tr data-archive-row>
                                <td style="font-family: monospace; font-weight: bold;"><?php echo htmlspecialchars($row['lrn'] ?: ($row['username'] ?? 'N/A'), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($row['full_name'] ?? 'Unassigned', ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><span class="strand-cell"><?php echo htmlspecialchars($row['strand_name'] ?? 'Unassigned', ENT_QUOTES, 'UTF-8'); ?></span></td>
                                <td><span class="batch-year-tag"><?php echo htmlspecialchars((string)($row['batch_year'] ?? 'N/A'), ENT_QUOTES, 'UTF-8'); ?></span></td>
                                <td style="text-align: right;">
                                    <form action="process_restore.php" method="POST" data-confirm-title="Confirm Restore" data-confirm-label="Restore" data-confirm-message="Restore this student account to active student status?">
                                        <input type="hidden" name="id" value="<?php echo (int)$row['id']; ?>">
                                        <button type="submit" class="btn-restore-action">🔄 Restore</button>
                                    </form>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr data-empty-row><td colspan="5" style="text-align:center; padding: 40px; color: #64748b;">No archived records found.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <nav class="table-pagination" aria-label="Archived alumni pages">
                <span>Showing <?php echo $archive_showing_from; ?>–<?php echo $archive_showing_to; ?> of <?php echo $archive_total; ?> alumni</span>
                <div class="table-pagination-controls">
                    <?php if ($archive_page > 1): ?>
                        <a href="?archive_page=<?php echo $archive_page - 1; ?>&amp;requests_page=<?php echo $requests_page; ?>#archived-alumni">Previous</a>
                    <?php endif; ?>
                    <span>Page <?php echo $archive_page; ?> of <?php echo $archive_total_pages; ?></span>
                    <?php if ($archive_page < $archive_total_pages): ?>
                        <a href="?archive_page=<?php echo $archive_page + 1; ?>&amp;requests_page=<?php echo $requests_page; ?>#archived-alumni">Next</a>
                    <?php endif; ?>
                </div>
            </nav>
        </main>
    </div>

    <script src="../../assets/js/admin-form-confirmation.js"></script>
    <script>
        const sourceSection = document.getElementById('sourceSection');
        const destinationSection = document.getElementById('destinationSection');
        const promoteButton = document.getElementById('promoteButton');
        const destinationOptions = Array.from(destinationSection.options).slice(1);

        sourceSection.addEventListener('change', function () {
            const selectedSource = sourceSection.options[sourceSection.selectedIndex];
            const sourceStrand = selectedSource.dataset.strand;
            const sourceCurriculum = selectedSource.dataset.curriculum;
            let hasDestination = false;

            destinationOptions.forEach(function (option) {
                const matches = Boolean(sourceSection.value)
                    && option.dataset.strand === sourceStrand
                    && option.dataset.curriculum === sourceCurriculum;
                option.hidden = !matches;
                option.disabled = !matches;
                hasDestination = hasDestination || matches;
            });

            destinationSection.value = '';
            destinationSection.disabled = !hasDestination;
            promoteButton.disabled = !hasDestination;
        });

        destinationSection.addEventListener('change', function () {
            promoteButton.disabled = !destinationSection.value;
        });

        function toggleSidebar() { 
            const sidebar = document.getElementById('sidebar');
            const burger = document.getElementById('mobileBurger');
            
            sidebar.classList.toggle('active'); 
            
            if (sidebar.classList.contains('active')) {
                burger.classList.add('hidden');
            } else {
                burger.classList.remove('hidden');
            }
        }

        function runFilters() {
            const search = document.getElementById('archiveSearch').value.toLowerCase();
            const batch = document.getElementById('batchFilter').value;
            const strand = document.getElementById('strandFilter').value.toLowerCase();
            const rows = document.querySelectorAll("#archiveTableBody tr");

            rows.forEach(row => {
                // Ignore empty-state row if it exists
                if (!row.hasAttribute('data-archive-row')) return;

                const rowText = row.innerText.toLowerCase();
                const rowBatch = row.querySelector('.batch-year-tag')?.innerText || '';
                const rowStrand = row.querySelector('.strand-cell')?.innerText.toLowerCase() || '';

                const matchesSearch = rowText.includes(search);
                const matchesBatch = (batch === "") || (rowBatch === batch);
                const matchesStrand = (strand === "") || (rowStrand.includes(strand));

                row.style.display = (matchesSearch && matchesBatch && matchesStrand) ? "" : "none";
            });
        }
    </script>
</body>
</html>