<?php
session_start();
require_once __DIR__ . '/../../config/database.php';
$conn = getDBConnection();

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'alumni') {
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

if (empty($_SESSION['alumni_request_csrf'])) {
    $_SESSION['alumni_request_csrf'] = bin2hex(random_bytes(32));
}
$request_message = '';
$request_error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'request_record') {
    if (!hash_equals($_SESSION['alumni_request_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $request_error = 'Invalid request. Please refresh the page and try again.';
    } else {
        $record_type = (string) ($_POST['record_type'] ?? 'SF9');
        if (!in_array($record_type, ['SF9', 'SF10', 'Certificate'], true)) {
            $record_type = 'SF9';
        }
        $purpose = trim((string) ($_POST['purpose'] ?? ''));
        if (strlen($purpose) > 255) {
            $purpose = substr($purpose, 0, 255);
        }

        $pendingStmt = $conn->prepare("
            SELECT id FROM alumni_record_requests
            WHERE alumni_id = :alumni_id AND record_type = :record_type AND status = 'pending'
            LIMIT 1
        ");
        $pendingStmt->execute([
            ':alumni_id' => (int) $_SESSION['user_id'],
            ':record_type' => $record_type,
        ]);

        if ($pendingStmt->fetchColumn()) {
            $request_error = 'You already have a pending request for this record.';
        } else {
            try {
                $conn->beginTransaction();
                $insertStmt = $conn->prepare("
                    INSERT INTO alumni_record_requests (alumni_id, record_type, purpose, status)
                    VALUES (:alumni_id, :record_type, :purpose, 'pending')
                ");
                $insertStmt->execute([
                    ':alumni_id' => (int) $_SESSION['user_id'],
                    ':record_type' => $record_type,
                    ':purpose' => $purpose !== '' ? $purpose : null,
                ]);
                $requestId = (int) $conn->lastInsertId();

                $logStmt = $conn->prepare("
                    INSERT INTO activity_logs (user_id, action, affected_table, ip_address, details)
                    VALUES (:user_id, 'SUBMIT_ALUMNI_RECORD_REQUEST', 'alumni_record_requests', :ip_address, :details)
                ");
                $logStmt->execute([
                    ':user_id' => (int) $_SESSION['user_id'],
                    ':ip_address' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
                    ':details' => json_encode([
                        'request_id' => $requestId,
                        'record_type' => $record_type,
                        'purpose' => $purpose !== '' ? $purpose : null,
                    ]),
                ]);

                $conn->commit();
                $request_message = 'Your request was submitted to the administrator.';
            } catch (Throwable $e) {
                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }
                error_log('Alumni record request submission failed: ' . $e->getMessage());
                $request_error = 'Your request could not be submitted. Please try again.';
            }
        }
    }
}

$stmt = $conn->prepare("
    SELECT u.full_name, u.username, COALESCE(NULLIF(u.lrn, ''), a.lrn) AS lrn,
           a.batch_year, st.strand_name, s.grade_level, s.section_name
    FROM users u
    LEFT JOIN archived_students a ON a.original_id = u.id
    LEFT JOIN strands st ON st.id = a.strand_id
    LEFT JOIN sections s ON s.id = a.section_id
    WHERE u.id = :user_id AND u.role = 'alumni'
    LIMIT 1
");
$stmt->execute([':user_id' => (int) $_SESSION['user_id']]);
$user_data = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user_data) {
    header("Location: ../../manifest/login.php");
    exit();
}

$gradesStmt = $conn->prepare("
    SELECT
        sub.subject_name,
        sub.subject_code,
        sub.grade_level,
        sub.term AS subject_term,
        sa.academic_year,
        ets.term1_transmuted,
        ets.term2_transmuted,
        ets.term3_transmuted,
        ets.final_grade,
        ets.remarks
    FROM ecr_term_summaries ets
    INNER JOIN subject_assignments sa ON ets.assignment_id = sa.id
    INNER JOIN subjects sub ON sa.subject_id = sub.id
    WHERE ets.student_id = :user_id
    ORDER BY
        sub.grade_level ASC,
        sa.academic_year ASC,
        CASE sub.term
            WHEN '1st' THEN 1
            WHEN '1st Sem' THEN 1
            WHEN '2nd' THEN 2
            WHEN '2nd Sem' THEN 2
            WHEN '3rd' THEN 3
            ELSE 4
        END ASC,
        sub.subject_name ASC
");
$gradesStmt->execute([':user_id' => (int) $_SESSION['user_id']]);
$academic_records = [];
foreach ($gradesStmt->fetchAll(PDO::FETCH_ASSOC) as $record) {
    $academic_records[$record['grade_level']][$record['academic_year']][$record['subject_term']][] = $record;
}

$requestsStmt = $conn->prepare("
    SELECT id, record_type, purpose, status, admin_notes, requested_at, processed_at
    FROM alumni_record_requests
    WHERE alumni_id = :alumni_id
    ORDER BY requested_at DESC, id DESC
");
$requestsStmt->execute([':alumni_id' => (int) $_SESSION['user_id']]);
$record_requests = $requestsStmt->fetchAll(PDO::FETCH_ASSOC);

$escape = static function ($value): string {
    return htmlspecialchars((string) ($value ?? 'N/A'), ENT_QUOTES, 'UTF-8');
};
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Unofficial Academic Record | STRAND-SYNC</title>
    <link rel="stylesheet" href="../../assets/css/dashboard.css">
    <style>
        body {
            background-color: #f1f5f9;
            font-family: 'Inter', system-ui, -apple-system, sans-serif;
        }

        .alumni-container {
            max-width: 1100px;
            margin: 80px auto;
            padding: 0 20px;
        }

        .portal-card {
            background: white;
            border-radius: 16px;
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.1), 0 8px 10px -6px rgba(0, 0, 0, 0.1);
            overflow: hidden;
            border: 1px solid #e2e8f0;
        }

        .portal-header {
            background: linear-gradient(135deg, #1e293b 0%, #334155 100%);
            color: white;
            padding: 40px 30px;
            text-align: center;
        }

        .portal-header h1 {
            margin: 0;
            font-size: 1.8rem;
            font-weight: 700;
        }

        .portal-header p {
            opacity: 0.8;
            margin-top: 8px;
            font-size: 0.95rem;
        }

        .portal-body {
            padding: 30px;
        }

        .info-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }

        .info-item {
            padding: 15px;
            background: #f8fafc;
            border-radius: 10px;
            border: 1px solid #f1f5f9;
        }

        .info-label {
            display: block;
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #64748b;
            font-weight: 600;
            margin-bottom: 4px;
        }

        .info-value {
            display: block;
            font-size: 1.1rem;
            color: #1e293b;
            font-weight: 500;
        }

        .archive-notice {
            background: #fffbeb;
            border: 1px solid #fef3c7;
            padding: 15px;
            border-radius: 8px;
            color: #92400e;
            font-size: 0.85rem;
            line-height: 1.5;
            margin-bottom: 25px;
        }

        .btn-logout {
            display: block;
            width: 100%;
            text-align: center;
            background: #e2e8f0;
            color: #475569;
            padding: 12px;
            border-radius: 8px;
            text-decoration: none;
            font-weight: 600;
            transition: all 0.2s;
        }

        .btn-logout:hover {
            background: #cbd5e1;
            color: #1e293b;
        }

        .brand-footer {
            text-align: center;
            margin-top: 20px;
            color: #94a3b8;
            font-size: 0.8rem;
        }

        .record-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            margin: 36px 0 16px;
        }

        .record-heading h2 {
            margin: 0;
            color: #1e293b;
        }

        .record-year {
            margin: 0 0 20px;
            color: #64748b;
            font-weight: 600;
        }

        .grade-level-section {
            margin-bottom: 24px;
            padding: 20px;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            background: #fff;
        }

        .grade-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 24px;
            font-size: 0.9rem;
        }

        .grade-table th,
        .grade-table td {
            padding: 11px 12px;
            border: 1px solid #e2e8f0;
            text-align: center;
        }

        .grade-table th {
            background: #1e293b;
            color: white;
            font-size: 0.75rem;
            text-transform: uppercase;
        }

        .grade-table th:first-child,
        .grade-table td:first-child {
            text-align: left;
        }

        .subject-code {
            display: block;
            color: #64748b;
            font-size: 0.78rem;
        }

        .record-term {
            color: #334155;
            font-size: 1rem;
            margin: 20px 0 10px;
        }

        .record-status {
            margin: 0 0 25px;
            padding: 15px;
            border: 1px solid #fecaca;
            border-radius: 8px;
            background: #fef2f2;
            color: #991b1b;
            text-align: center;
            font-weight: 800;
            letter-spacing: 0.04em;
        }

        .record-disclaimer {
            margin: 0 0 24px;
            color: #64748b;
            font-size: 0.9rem;
            line-height: 1.5;
        }

        .portal-actions {
            display: flex;
            gap: 12px;
            margin-top: 25px;
        }

        .btn-print,
        .btn-logout {
            flex: 1;
            border: 0;
            cursor: pointer;
            font: inherit;
        }

        .btn-print {
            background: #2563eb;
            color: white;
            padding: 12px;
            border-radius: 8px;
            font-weight: 600;
        }

        .btn-print:hover {
            background: #1d4ed8;
        }

        .request-panel {
            margin: 24px 0;
            padding: 20px;
            border: 1px solid #bfdbfe;
            border-radius: 12px;
            background: #eff6ff;
        }

        .request-panel h2 {
            margin: 0 0 14px;
            color: #1e3a8a;
        }

        .request-form {
            display: grid;
            grid-template-columns: minmax(150px, 220px) 1fr auto;
            gap: 12px;
            align-items: end;
        }

        .request-form label {
            display: block;
            margin-bottom: 6px;
            color: #334155;
            font-size: 0.8rem;
            font-weight: 700;
        }

        .request-form select,
        .request-form input {
            width: 100%;
            box-sizing: border-box;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            padding: 11px;
            background: white;
        }

        .btn-request {
            border: 0;
            border-radius: 8px;
            padding: 12px 16px;
            background: #2563eb;
            color: white;
            font-weight: 700;
            cursor: pointer;
        }

        .request-alert {
            padding: 12px;
            border-radius: 8px;
            margin-bottom: 14px;
        }

        .request-success {
            background: #dcfce7;
            color: #166534;
        }

        .request-error {
            background: #fee2e2;
            color: #991b1b;
        }

        .request-list {
            width: 100%;
            border-collapse: collapse;
            margin-top: 14px;
            background: white;
        }

        .request-list th,
        .request-list td {
            border: 1px solid #e2e8f0;
            padding: 10px;
            text-align: left;
        }

        .request-status {
            display: inline-block;
            border-radius: 999px;
            padding: 4px 9px;
            font-size: 0.75rem;
            font-weight: 800;
            text-transform: uppercase;
        }

        .status-pending { background: #fef3c7; color: #92400e; }
        .status-approved { background: #dbeafe; color: #1e40af; }
        .status-denied { background: #fee2e2; color: #991b1b; }
        .status-completed { background: #dcfce7; color: #166534; }

        @media (max-width: 640px) {
            .alumni-container {
                margin: 24px auto;
                padding: 0 12px;
            }

            .portal-header,
            .portal-body {
                padding: 24px 18px;
            }

            .record-heading,
            .portal-actions {
                align-items: stretch;
                flex-direction: column;
            }

            .table-wrap {
                overflow-x: auto;
            }

            .grade-table {
                min-width: 650px;
            }

            .request-form {
                grid-template-columns: 1fr;
            }
        }

        @media print {
            body {
                background: white;
            }

            .alumni-container {
                max-width: none;
                margin: 0;
                padding: 0;
            }

            .portal-card {
                border: 0;
                box-shadow: none;
            }

            .portal-header {
                background: white;
                color: #1e293b;
                padding: 16px 0;
            }

            .portal-header p {
                color: #475569;
            }

            .portal-body {
                padding: 16px 0;
            }

            .portal-actions,
            .brand-footer {
                display: none;
            }

            .info-item,
            .grade-level-section,
            .grade-table tr {
                break-inside: avoid;
            }

            .grade-table th {
                background: #e2e8f0 !important;
                color: #0f172a !important;
                print-color-adjust: exact;
            }
        }
    </style>
</head>
<body>

    <div class="alumni-container">
        <div class="portal-card">
            <header class="portal-header">
                <h1>Welcome, <?php echo $escape($user_data['full_name']); ?>!</h1>
                <p>Alumni Account Access</p>
            </header>

            <div class="portal-body">
                <div class="info-grid">
                    <div class="info-item">
                        <span class="info-label">Graduation Year</span>
                        <span class="info-value"><?php echo $escape($user_data['batch_year']); ?></span>
                    </div>
                    <div class="info-item">
                        <span class="info-label">Username</span>
                        <span class="info-value"><?php echo $escape($user_data['username']); ?></span>
                    </div>
                    <div class="info-item">
                        <span class="info-label">Learner Reference Number</span>
                        <span class="info-value"><?php echo $escape($user_data['lrn']); ?></span>
                    </div>
                    <?php if (!empty($user_data['strand_name'])): ?>
                        <div class="info-item">
                            <span class="info-label">Strand</span>
                            <span class="info-value"><?php echo $escape($user_data['strand_name']); ?></span>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($user_data['section_name'])): ?>
                        <div class="info-item">
                            <span class="info-label">Last Section</span>
                            <span class="info-value"><?php echo $escape($user_data['section_name']); ?></span>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="archive-notice">
                    <strong>Note:</strong> Your account is currently in <strong>Archive Mode</strong>. Profile modifications are restricted. For official transcript requests or record corrections, please contact the School Registrar.
                </div>

                <div class="record-status">UNOFFICIAL COPY — FOR PERSONAL REFERENCE ONLY</div>
                <p class="record-disclaimer">
                    The academic history below is provided for your personal reference. Viewing or printing it does not make it an official transcript or school-certified record. Contact the School Registrar for official records.
                </p>

                <section class="request-panel">
                    <h2>Request an Official Record</h2>
                    <?php if ($request_message): ?>
                        <div class="request-alert request-success"><?php echo $escape($request_message); ?></div>
                    <?php endif; ?>
                    <?php if ($request_error): ?>
                        <div class="request-alert request-error"><?php echo $escape($request_error); ?></div>
                    <?php endif; ?>
                    <form method="post" class="request-form">
                        <input type="hidden" name="action" value="request_record">
                        <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['alumni_request_csrf']); ?>">
                        <div>
                            <label for="record_type">Record Type</label>
                            <select id="record_type" name="record_type" required>
                                <option value="SF9">SF9 - Report Card</option>
                                <option value="SF10">SF10 - Permanent Record</option>
                                <option value="Certificate">Certificate / Other Record</option>
                            </select>
                        </div>
                        <div>
                            <label for="purpose">Purpose</label>
                            <input id="purpose" name="purpose" maxlength="255" placeholder="Example: Employment or school enrollment">
                        </div>
                        <button type="submit" class="btn-request">Submit Request</button>
                    </form>

                    <?php if (!empty($record_requests)): ?>
                        <div class="table-wrap">
                            <table class="request-list">
                                <thead>
                                    <tr>
                                        <th>Record</th>
                                        <th>Purpose</th>
                                        <th>Status</th>
                                        <th>Admin Response</th>
                                        <th>Requested</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($record_requests as $request): ?>
                                        <tr>
                                            <td><?php echo $escape($request['record_type']); ?></td>
                                            <td><?php echo $escape($request['purpose'] ?: 'Not specified'); ?></td>
                                            <td><span class="request-status status-<?php echo $escape($request['status']); ?>"><?php echo $escape($request['status']); ?></span></td>
                                            <td><?php echo $escape($request['admin_notes'] ?: 'Waiting for administrator review'); ?></td>
                                            <td><?php echo $escape($request['requested_at']); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>

                <div class="record-heading">
                    <h2>Past Academic Records</h2>
                </div>
                <?php if (!empty($academic_records)): ?>
                    <?php foreach ($academic_records as $grade_level => $school_years): ?>
                        <?php foreach ($school_years as $school_year => $terms): ?>
                            <section class="grade-level-section">
                                <h3 class="record-year">
                                    Grade <?php echo $escape($grade_level); ?>
                                    <?php if (!empty($school_year)): ?>
                                        &middot; School Year <?php echo $escape($school_year); ?>
                                    <?php endif; ?>
                                </h3>
                                <?php foreach ($terms as $term => $subjects): ?>
                                    <h4 class="record-term"><?php echo $escape($term); ?></h4>
                                    <div class="table-wrap">
                                        <table class="grade-table">
                                            <thead>
                                                <tr>
                                                    <th>Subject</th>
                                                    <th>Term 1</th>
                                                    <th>Term 2</th>
                                                    <th>Term 3</th>
                                                    <th>Final</th>
                                                    <th>Remarks</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($subjects as $record): ?>
                                                    <?php
                                                    $final = (float) ($record['final_grade'] ?? 0);
                                                    $remarks = $record['remarks'];
                                                    if (empty($remarks)) {
                                                        $remarks = $final >= 75
                                                            ? 'Passed'
                                                            : ($final > 0 ? 'Failed' : 'Pending');
                                                    }
                                                    ?>
                                                    <tr>
                                                        <td>
                                                            <?php echo $escape($record['subject_name']); ?>
                                                            <span class="subject-code"><?php echo $escape($record['subject_code']); ?></span>
                                                        </td>
                                                        <td><?php echo $record['term1_transmuted'] !== null ? number_format((float) $record['term1_transmuted'], 1) : '-'; ?></td>
                                                        <td><?php echo $record['term2_transmuted'] !== null ? number_format((float) $record['term2_transmuted'], 1) : '-'; ?></td>
                                                        <td><?php echo $record['term3_transmuted'] !== null ? number_format((float) $record['term3_transmuted'], 1) : '-'; ?></td>
                                                        <td><?php echo $record['final_grade'] !== null && $final > 0 ? number_format($final, 1) : '-'; ?></td>
                                                        <td><?php echo $escape($remarks); ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endforeach; ?>
                            </section>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="archive-notice">
                        No past academic records were found for this account.
                    </div>
                <?php endif; ?>

                <div class="portal-actions">
                    <a href="../../manifest/logout.php" class="btn-logout">Secure Logout</a>
                </div>
            </div>
        </div>
        
        <div class="brand-footer">
            STRAND-SYNC | Student Record Management System
        </div>
    </div>
    <script src="../../assets/js/security-lock.js?v=<?php echo time(); ?>"></script>

</body>
</html>