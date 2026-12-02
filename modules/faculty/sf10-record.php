<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (!isset($_SESSION['user_id']) || !in_array(strtolower($_SESSION['role'] ?? ''), ['adviser', 'faculty', 'admin'], true)) {
    header("Location: ../../manifest/login.php");
    exit();
}

$user_id             = (int) $_SESSION['user_id'];
$user_role           = strtolower($_SESSION['role']);
$is_admin            = $user_role === 'admin';
$is_adviser_or_admin = in_array($user_role, ['adviser', 'admin'], true);

require_once __DIR__ . '/../../config/database.php';
$conn = getDBConnection();

/* ==========================================
   0. ALUMNI RECORD REQUEST CHECK (ADMIN)
   ========================================== */
$record_request_id        = (int) ($_GET['record_request_id'] ?? 0);
$is_alumni_record_request = $record_request_id > 0;
$record_request           = null;

if ($is_alumni_record_request) {
    if (!$is_admin) {
        http_response_code(403);
        exit('Administrator access is required to print this record.');
    }

    $recordRequestStmt = $conn->prepare("
        SELECT rr.id, rr.alumni_id, rr.record_type
        FROM alumni_record_requests rr
        INNER JOIN users u ON u.id = rr.alumni_id AND u.role = 'alumni'
        WHERE rr.id = :request_id
          AND rr.record_type = 'SF10'
          AND rr.status = 'approved'
        LIMIT 1
    ");
    $recordRequestStmt->execute([':request_id' => $record_request_id]);
    $record_request = $recordRequestStmt->fetch(PDO::FETCH_ASSOC);

    if (!$record_request) {
        http_response_code(404);
        exit('This request is not available for printing.');
    }
}

/* ==========================================
   1. FETCH PENDING AVATARS COUNT
   ========================================== */
$pending_avatar_count = 0;
if ($is_adviser_or_admin) {
    if ($is_admin) {
        $avatar_count_query = $conn->query("SELECT COUNT(*) AS total FROM users WHERE avatar_status = 'pending'");
        $pending_avatar_count = (int) ($avatar_count_query->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);
    } else {
        $avatar_count_query = $conn->prepare("
            SELECT COUNT(*) AS total
            FROM users u
            JOIN sections s ON u.section_id = s.id
            WHERE s.adviser_id = ? AND u.avatar_status = 'pending'
        ");
        $avatar_count_query->execute([$user_id]);
        $pending_avatar_count = (int) ($avatar_count_query->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);
    }
}

/* ==========================================
   2. FETCH ACCESSIBLE STUDENT ROSTER
   ========================================== */
$roster_sql = "
    SELECT u.id, u.full_name,
           COALESCE(NULLIF(u.lrn, ''), u.username) AS lrn
    FROM users u
";

if (!$is_admin) {
    $roster_sql .= "
        INNER JOIN sections s ON s.id = u.section_id
        WHERE u.role = 'student'
          AND s.adviser_id = :adviser_id
    ";
} else {
    $roster_sql .= " WHERE u.role IN ('student', 'alumni')";
}

$roster_sql .= " ORDER BY u.full_name ASC";

$roster_stmt = $conn->prepare($roster_sql);
if (!$is_admin) {
    $roster_stmt->execute(['adviser_id' => $user_id]);
} else {
    $roster_stmt->execute();
}
$roster = $roster_stmt->fetchAll(PDO::FETCH_ASSOC);

/* ==========================================
   3. RESOLVE ACTIVE LEARNER
   ========================================== */
$roster_ids           = array_map('intval', array_column($roster, 'id'));
$requested_student_id = isset($_GET['student_id']) ? (int) $_GET['student_id'] : 0;

if ($is_alumni_record_request) {
    $student_id = (int) $record_request['alumni_id'];
} elseif ($requested_student_id > 0 && in_array($requested_student_id, $roster_ids, true)) {
    $student_id = $requested_student_id;
} elseif (!empty($roster) && !$is_admin) {
    $student_id = (int) $roster[0]['id'];
} else {
    $student_id = 0;
}

$sf9_page = $is_admin ? '../admin/print_report_card.php' : 'sf9-reportcard.php';

/* ==========================================
   4. FETCH LEARNER PROFILE & ACADEMIC RECORDS
   ========================================== */
$db_student       = null;
$academic_records = [];

function computeSubjectFinal(array $row): array
{
    if ($row['final_grade'] !== null && $row['final_grade'] !== '') {
        $final  = (int) round((float) $row['final_grade']);
        $remark = trim((string) ($row['remarks'] ?? ''));
        return [
            'final'  => $final,
            'remark' => $remark !== '' ? strtoupper($remark) : ($final >= 75 ? 'PASSED' : 'FAILED'),
        ];
    }

    $terms = array_filter(
        [$row['t1'], $row['t2'], $row['t3']],
        static fn($v) => $v !== null && $v !== ''
    );

    if (empty($terms)) {
        return ['final' => '', 'remark' => ''];
    }

    $final = (int) round(array_sum($terms) / count($terms));
    return [
        'final'  => $final,
        'remark' => $final >= 75 ? 'PASSED' : 'FAILED',
    ];
}

function classifySf10Subject(?string $type): string
{
    $norm = strtolower(trim((string) $type));
    if ($norm === 'core') {
        return 'Core';
    }
    if ($norm === 'applied') {
        return 'Applied';
    }
    if ($norm === 'specialized') {
        return 'Specialized';
    }
    return $type !== null && trim($type) !== '' ? ucwords(trim($type)) : 'Elective';
}

if ($student_id > 0) {
    $student_scope_sql = $is_admin
        ? ''
        : " AND EXISTS (
            SELECT 1
            FROM sections owned_section
            WHERE owned_section.id = u.section_id
              AND owned_section.adviser_id = :adviser_id
        )";

    $stmt = $conn->prepare("
        SELECT
            u.id AS user_id,
            u.full_name,
            COALESCE(NULLIF(u.lrn, ''), u.username) AS lrn,
            u.section_id AS current_section_id,
            sp.birthdate,
            sp.gender,
            sec.grade_level AS current_grade_level,
            sec.section_name AS current_section_name,
            st.strand_code AS current_strand_code,
            st.strand_name AS current_strand_name,
            adv.full_name AS current_adviser_name
        FROM users u
        LEFT JOIN student_profiles sp ON u.id = sp.user_id
        LEFT JOIN sections sec ON u.section_id = sec.id
        LEFT JOIN strands st ON sec.strand_id = st.id
        LEFT JOIN users adv ON sec.adviser_id = adv.id
        WHERE u.id = :student_id
        $student_scope_sql
        LIMIT 1
    ");

    $params = ['student_id' => $student_id];
    if (!$is_admin) {
        $params['adviser_id'] = $user_id;
    }

    $stmt->execute($params);
    $db_student = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($db_student) {
        $records_stmt = $conn->prepare("
            SELECT
                sa.academic_year,
                sec.grade_level,
                sec.section_name,
                st.strand_code,
                st.strand_name,
                adv.full_name AS adviser_name,
                sub.id AS subject_id,
                sub.subject_code,
                sub.subject_name,
                sub.type AS subject_type,
                COALESCE(sub.units, 3) AS units,
                MAX(ets.term1_transmuted) AS t1,
                MAX(ets.term2_transmuted) AS t2,
                MAX(ets.term3_transmuted) AS t3,
                MAX(ets.final_grade) AS final_grade,
                MAX(ets.remarks) AS remarks
            FROM ecr_term_summaries ets
            INNER JOIN subject_assignments sa ON sa.id = ets.assignment_id
            INNER JOIN subjects sub ON sa.subject_id = sub.id
            INNER JOIN sections sec ON sa.section_id = sec.id
            LEFT JOIN strands st ON sec.strand_id = st.id
            LEFT JOIN users adv ON sec.adviser_id = adv.id
            WHERE ets.student_id = :student_id
              AND sa.academic_year IS NOT NULL
              AND sa.academic_year != ''
            GROUP BY
                sa.academic_year,
                sec.grade_level,
                sec.section_name,
                st.strand_code,
                st.strand_name,
                adv.full_name,
                sub.id,
                sub.subject_code,
                sub.subject_name,
                sub.type,
                sub.units
            ORDER BY sa.academic_year ASC, sec.grade_level ASC, sub.type ASC, sub.subject_name ASC
        ");
        $records_stmt->execute(['student_id' => $student_id]);
        $rows = $records_stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $sy = (string) $row['academic_year'];
            if (!isset($academic_records[$sy])) {
                $strandLabel = trim(($row['strand_code'] ?? '') . (!empty($row['strand_name']) ? ' - ' . $row['strand_name'] : ''));
                $academic_records[$sy] = [
                    'academic_year' => $sy,
                    'grade_level'   => $row['grade_level'] ?? 'N/A',
                    'section_name'  => $row['section_name'] ?? 'N/A',
                    'strand'        => $strandLabel !== '' ? $strandLabel : 'Academic Track',
                    'adviser_name'  => !empty($row['adviser_name']) ? strtoupper($row['adviser_name']) : 'RICHARD R. RAQUEÑO',
                    'subjects'      => [],
                ];
            }

            $t1 = $row['t1'] !== null ? (int) round((float) $row['t1']) : null;
            $t2 = $row['t2'] !== null ? (int) round((float) $row['t2']) : null;
            $t3 = $row['t3'] !== null ? (int) round((float) $row['t3']) : null;

            $computed = computeSubjectFinal([
                't1'          => $t1,
                't2'          => $t2,
                't3'          => $t3,
                'final_grade' => $row['final_grade'],
                'remarks'     => $row['remarks'],
            ]);

            $academic_records[$sy]['subjects'][] = [
                'classification' => classifySf10Subject($row['subject_type'] ?? ''),
                'subject_code'   => $row['subject_code'] ?? '',
                'subject_name'   => $row['subject_name'] ?? '',
                'units'          => (int) ($row['units'] ?? 3),
                't1'             => $t1,
                't2'             => $t2,
                't3'             => $t3,
                'final'          => $computed['final'],
                'remark'         => $computed['remark'],
            ];
        }

        if (empty($academic_records) && !empty($db_student['current_section_id'])) {
            $fallback_stmt = $conn->prepare("
                SELECT
                    sa.academic_year,
                    sub.subject_code,
                    sub.subject_name,
                    sub.type AS subject_type,
                    COALESCE(sub.units, 3) AS units
                FROM subject_assignments sa
                INNER JOIN subjects sub ON sa.subject_id = sub.id
                WHERE sa.section_id = :sec_id
                ORDER BY sa.academic_year DESC, sub.type ASC, sub.subject_name ASC
            ");
            $fallback_stmt->execute(['sec_id' => $db_student['current_section_id']]);
            $fallback_rows = $fallback_stmt->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($fallback_rows)) {
                $sy = $fallback_rows[0]['academic_year'] ?: '2026-2027';
                $strandLabel = trim(($db_student['current_strand_code'] ?? '') . (!empty($db_student['current_strand_name']) ? ' - ' . $db_student['current_strand_name'] : ''));
                $academic_records[$sy] = [
                    'academic_year' => $sy,
                    'grade_level'   => $db_student['current_grade_level'] ?? 'N/A',
                    'section_name'  => $db_student['current_section_name'] ?? 'N/A',
                    'strand'        => $strandLabel !== '' ? $strandLabel : 'Academic Track',
                    'adviser_name'  => !empty($db_student['current_adviser_name']) ? strtoupper($db_student['current_adviser_name']) : 'RICHARD R. RAQUEÑO',
                    'subjects'      => [],
                ];

                foreach ($fallback_rows as $fRow) {
                    if (($fRow['academic_year'] ?: $sy) !== $sy) {
                        continue;
                    }
                    $academic_records[$sy]['subjects'][] = [
                        'classification' => classifySf10Subject($fRow['subject_type'] ?? ''),
                        'subject_code'   => $fRow['subject_code'] ?? '',
                        'subject_name'   => $fRow['subject_name'] ?? '',
                        'units'          => (int) ($fRow['units'] ?? 3),
                        't1'             => null,
                        't2'             => null,
                        't3'             => null,
                        'final'          => '',
                        'remark'         => '',
                    ];
                }
            }
        }
    }
}

$birthdate_formatted = 'N/A';
if (!empty($db_student['birthdate']) && $db_student['birthdate'] !== '0000-00-00') {
    try {
        $birthdate_formatted = (new DateTime($db_student['birthdate']))->format('m/d/Y');
    } catch (Exception $e) {
        $birthdate_formatted = 'N/A';
    }
}

$learner_track = 'Academic Track';
if (!empty($db_student['current_strand_code']) || !empty($db_student['current_strand_name'])) {
    $learner_track = 'Academic / ' . trim(($db_student['current_strand_code'] ?? '') . ' ' . ($db_student['current_strand_name'] ?? ''));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SF10-SHS Learner's Permanent Academic Record (Legal) | San Juan De Valdez IS</title>

    <link rel="stylesheet" href="../../assets/css/dashboard.css">
    <link rel="stylesheet" href="../../assets/css/style.css">
    <link rel="stylesheet" href="../../assets/css/security-lock.css">
    <script src="../../assets/js/security-lock.js" defer></script>

    <style>
        *, *::before, *::after {
            box-sizing: border-box;
        }

        html, body {
            min-height: 100%;
            margin: 0;
            padding: 0;
            background-color: #f1f5f9;
            font-family: 'Times New Roman', Times, serif;
            color: #000;
        }

        .dashboard-wrapper {
            display: flex;
            min-height: 100vh;
            width: 100%;
            position: relative;
        }

        main.content {
            flex-grow: 1;
            margin-left: 260px;
            padding: 16px 20px;
            width: calc(100% - 260px);
            min-width: 0;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            transition: margin-left 0.3s ease, width 0.3s ease;
        }

        #sidebar:not(.active) ~ main.content {
            margin-left: 0;
            width: 100%;
        }

        .nav-badge {
            background: #ef4444;
            color: #fff;
            font-size: 0.7rem;
            font-weight: 700;
            padding: 2px 6px;
            border-radius: 10px;
            float: right;
            margin-top: 2px;
        }

        /* Toolbar */
        .sf10-toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            background: #fff;
            padding: 12px 16px;
            border-radius: 8px;
            margin-bottom: 16px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
            font-family: 'Inter', system-ui, sans-serif;
        }

        .toolbar-left {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }

        .mobile-burger-btn {
            background: #2563eb;
            color: #fff;
            border: none;
            border-radius: 6px;
            padding: 8px 12px;
            font-size: 1.05rem;
            cursor: pointer;
        }

        .btn-print {
            background: #2563eb;
            color: #fff;
            border: none;
            padding: 8px 16px;
            border-radius: 6px;
            font-weight: 600;
            cursor: pointer;
            font-size: 0.85rem;
        }

        .btn-print:hover {
            background: #1d4ed8;
        }

        /* Legal Size Sheet (8.5in x 14in Portrait) */
        .sf10-wrapper {
            display: flex;
            justify-content: center;
            padding-bottom: 24px;
            overflow-x: auto;
        }

        .sf10-sheet {
            width: 8.5in;
            max-width: 100%;
            min-height: 14in;
            background: #fff;
            border: 1px solid #cbd5e1;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.06);
            padding: 0.35in 0.4in;
            font-size: 11px;
            line-height: 1.28;
        }

        .sf10-header {
            position: relative;
            text-align: center;
            margin-bottom: 10px;
            padding: 0 54px;
        }

        .sf10-form-tag {
            position: absolute;
            left: 0;
            top: 0;
            font-size: 9.5px;
            font-weight: bold;
            font-family: Arial, sans-serif;
        }

        .vector-deped-seal {
            position: absolute;
            left: 0;
            top: 16px;
            width: 44px;
            height: 44px;
        }

        .school-logo-box {
            position: absolute;
            right: 0;
            top: 16px;
            width: 44px;
            height: 44px;
            border: 1px dashed #000;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 8px;
            font-family: sans-serif;
            text-align: center;
        }

        .sf10-banner {
            background: #d9e1f2;
            border: 1px solid #000;
            font-weight: bold;
            text-transform: uppercase;
            padding: 3px 6px;
            font-size: 11px;
            margin: 8px 0 4px;
            letter-spacing: 0.03em;
        }

        .info-grid {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 6px;
            font-size: 11px;
        }

        .info-grid td {
            padding: 3px 4px;
            vertical-align: bottom;
        }

        .underline-val {
            display: inline-block;
            border-bottom: 1px solid #000;
            padding: 0 4px;
            font-weight: bold;
            min-width: 90px;
        }

        .sy-block {
            border: 1px solid #000;
            margin-bottom: 10px;
            padding: 6px;
            break-inside: avoid;
            page-break-inside: avoid;
        }

        .sy-meta-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 4px;
            font-size: 10.5px;
        }

        .sy-meta-table td {
            padding: 2px 4px;
        }

        table.grades-table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            font-size: 10.5px;
            margin-bottom: 4px;
        }

        table.grades-table th,
        table.grades-table td {
            border: 1px solid #000;
            padding: 3px 4px;
            text-align: center;
            overflow-wrap: anywhere;
        }

        table.grades-table th {
            background: #f1f5f9;
            font-weight: bold;
        }

        table.grades-table td.text-left {
            text-align: left;
        }

        .sy-sign-row {
            display: flex;
            justify-content: space-between;
            gap: 16px;
            margin-top: 8px;
            font-size: 10.5px;
        }

        .sy-sign-box {
            flex: 1;
            text-align: center;
        }

        .sy-sign-line {
            border-top: 1px solid #000;
            margin-top: 18px;
            padding-top: 2px;
            font-weight: bold;
        }

        .cert-box {
            border: 1px solid #000;
            padding: 8px 10px;
            margin-top: 8px;
            font-size: 11px;
            break-inside: avoid;
            page-break-inside: avoid;
        }

        @media screen and (max-width: 900px) {
            main.content {
                margin-left: 0 !important;
                width: 100% !important;
                padding: 12px !important;
            }
            .sf10-sheet {
                width: 100%;
                min-height: auto;
                padding: 14px;
            }
        }

        @media print {
            @page {
                size: legal portrait;
                margin: 6mm 8mm;
            }

            html, body {
                width: 215.9mm !important;
                background: #fff !important;
                margin: 0 !important;
                padding: 0 !important;
            }

            .sidebar,
            .sf10-toolbar,
            .no-print {
                display: none !important;
            }

            main.content {
                margin: 0 !important;
                padding: 0 !important;
                width: 100% !important;
            }

            .sf10-wrapper {
                padding: 0 !important;
                overflow: visible !important;
            }

            .sf10-sheet {
                max-width: none !important;
                width: 100% !important;
                min-height: 0 !important;
                border: none !important;
                box-shadow: none !important;
                padding: 0 !important;
                font-size: 10.5px !important;
            }

            * {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
        }
    </style>
</head>
<body>
<div class="dashboard-wrapper">

    <!-- SIDEBAR NAVIGATION -->
    <nav class="sidebar" id="sidebar">
        <div class="sidebar-header" style="display:flex;justify-content:space-between;align-items:center;width:100%;">
            <h3>STRAND-SYNC</h3>
            <?php if (!$is_admin): ?>
            <button class="sidebar-close" onclick="toggleSidebar()">✕</button>
            <?php endif; ?>
        </div>

        <ul class="menu">
            <li><a href="faculty_dashboard.php">Dashboard</a></li>
            <li><a href="faculty_schedule.php">My Schedule</a></li>
            <li><a href="ecr-inputdata.php">ECR Setup &amp; Roster</a></li>
            <li><a href="ecr-view.php">Encode Term Grades</a></li>
            <li><a href="ecr-summary.php">ECR Summary</a></li>

            <?php if ($is_adviser_or_admin): ?>
                <li class="menu-divider" style="padding:12px 16px 4px;font-size:0.7rem;font-weight:700;color:#94a3b8;text-transform:uppercase;">
                    Advisory Forms
                </li>
                <li>
                    <a href="review_avatars.php">
                        Review Avatars
                        <?php if ($pending_avatar_count > 0): ?>
                            <span class="nav-badge"><?= $pending_avatar_count ?></span>
                        <?php endif; ?>
                    </a>
                </li>
                <li><a href="<?= htmlspecialchars($sf9_page) ?>">SF9 (Report Card)</a></li>
                <li><a href="sf10-record.php" class="active">SF10 (Permanent Record)</a></li>
            <?php endif; ?>

            <li><a href="../../manifest/logout.php" class="logout">Logout</a></li>
        </ul>
    </nav>

    <main class="content">

        <!-- TOOLBAR -->
        <div class="sf10-toolbar no-print">
            <div class="toolbar-left">
                <?php if (!$is_admin): ?>
                <button class="mobile-burger-btn" onclick="toggleSidebar()" title="Toggle Sidebar">☰</button>
                <?php endif; ?>

                <?php if (!$is_alumni_record_request): ?>
                    <form method="GET" action="sf10-record.php" id="sf10FilterForm" style="margin:0;display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                        <label for="student_id" style="font-size:0.85rem;font-weight:600;color:#334155;">Learner:</label>
                        <select name="student_id" id="student_id" onchange="document.getElementById('sf10FilterForm').submit();" style="padding:6px 12px;border-radius:6px;border:1px solid #cbd5e1;font-size:0.85rem;background:#fff;">
                            <?php if (empty($roster)): ?>
                                <option value="">NO LEARNERS FOUND</option>
                            <?php else: ?>
                                <?php if ($is_admin && $student_id === 0): ?>
                                    <option value="">-- Select Learner --</option>
                                <?php endif; ?>
                                <?php foreach ($roster as $s): ?>
                                    <option value="<?= (int) $s['id'] ?>" <?= (int) $s['id'] === $student_id ? 'selected' : '' ?>>
                                        <?= htmlspecialchars(strtoupper($s['full_name'])) ?> (LRN: <?= htmlspecialchars($s['lrn'] ?: 'N/A') ?>)
                                    </option>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </select>
                    </form>
                <?php endif; ?>
            </div>

            <?php if ($db_student): ?>
                <button type="button" class="btn-print" onclick="window.print()">Print Official SF10-SHS (Legal)</button>
            <?php endif; ?>
        </div>

        <!-- SF10 DOCUMENT -->
        <div class="sf10-wrapper">
            <?php if ($db_student): ?>
                <div class="sf10-sheet">

                    <!-- HEADER -->
                    <div class="sf10-header">
                        <span class="sf10-form-tag">SF10-SHS</span>

                        <svg class="vector-deped-seal" viewBox="0 0 100 100">
                            <circle cx="50" cy="50" r="46" fill="none" stroke="#003366" stroke-width="4"/>
                            <circle cx="50" cy="50" r="38" fill="none" stroke="#C5A059" stroke-width="2"/>
                            <text x="50" y="30" font-size="9" text-anchor="middle" font-weight="bold" fill="#003366">KAGAWARAN NG EDUKASYON</text>
                            <polygon points="50,38 54,48 64,48 56,54 59,64 50,58 41,64 44,54 36,48 46,48" fill="#C5A059"/>
                            <text x="50" y="78" font-size="8" text-anchor="middle" font-weight="bold" fill="#003366">REPUBLIKA NG PILIPINAS</text>
                        </svg>

                        <div class="school-logo-box">School<br>Logo</div>

                        <div>REPUBLIC OF THE PHILIPPINES</div>
                        <div>DEPARTMENT OF EDUCATION</div>
                        <div style="font-weight:bold;font-size:13px;margin-top:2px;">
                            SENIOR HIGH SCHOOL STUDENT PERMANENT RECORD
                        </div>
                    </div>

                    <!-- LEARNER INFORMATION -->
                    <div class="sf10-banner">LEARNER'S INFORMATION</div>
                    <table class="info-grid">
                        <tr>
                            <td style="width:52%;">
                                NAME:
                                <span class="underline-val" style="min-width:230px;">
                                    <?= htmlspecialchars(strtoupper($db_student['full_name'])) ?>
                                </span>
                            </td>
                            <td style="width:28%;">
                                LRN:
                                <span class="underline-val" style="min-width:120px;">
                                    <?= htmlspecialchars($db_student['lrn'] ?: 'N/A') ?>
                                </span>
                            </td>
                            <td style="width:20%;">
                                SEX:
                                <span class="underline-val" style="min-width:55px;">
                                    <?= htmlspecialchars(strtoupper($db_student['gender'] ?? 'N/A')) ?>
                                </span>
                            </td>
                        </tr>
                        <tr>
                            <td>
                                DATE OF BIRTH (MM/DD/YYYY):
                                <span class="underline-val" style="min-width:110px;">
                                    <?= htmlspecialchars($birthdate_formatted) ?>
                                </span>
                            </td>
                            <td colspan="2">
                                TRACK / STRAND:
                                <span class="underline-val" style="min-width:210px;">
                                    <?= htmlspecialchars($learner_track) ?>
                                </span>
                            </td>
                        </tr>
                    </table>

                    <!-- ELIGIBILITY FOR SHS ENROLMENT -->
                    <div class="sf10-banner">ELIGIBILITY FOR SHS ENROLMENT</div>
                    <table class="info-grid">
                        <tr>
                            <td style="width:55%;">
                                [ &check; ] High School Completer* &nbsp;&nbsp; Gen. Ave: <span class="underline-val" style="min-width:45px;">&nbsp;</span>
                            </td>
                            <td style="width:45%;">
                                Date of Graduation/Completion: <span class="underline-val" style="min-width:90px;">&nbsp;</span>
                            </td>
                        </tr>
                        <tr>
                            <td colspan="2">
                                Name of School: <span class="underline-val" style="min-width:240px;">SAN JUAN DE VALDEZ INTEGRATED SCHOOL</span>
                                &nbsp;&nbsp; School ID: <span class="underline-val" style="min-width:75px;">&nbsp;</span>
                            </td>
                        </tr>
                    </table>

                    <!-- SCHOLASTIC RECORD -->
                    <div class="sf10-banner">SCHOLASTIC RECORD</div>

                    <?php if (!empty($academic_records)): ?>
                        <?php foreach ($academic_records as $syBlock): ?>
                            <?php
                            $finalGrades = [];
                            $totalUnits  = 0;
                            foreach ($syBlock['subjects'] as $s) {
                                $totalUnits += (int) $s['units'];
                                if ($s['final'] !== '' && $s['final'] !== null) {
                                    $finalGrades[] = (float) $s['final'];
                                }
                            }
                            $syGenAvg = !empty($finalGrades) ? (int) round(array_sum($finalGrades) / count($finalGrades)) : '';
                            $syRemark = $syGenAvg !== '' ? ($syGenAvg >= 75 ? 'PASSED' : 'FAILED') : '';
                            ?>
                            <div class="sy-block">
                                <table class="sy-meta-table">
                                    <tr>
                                        <td style="width:45%;">SCHOOL: <strong>SAN JUAN DE VALDEZ INTEGRATED SCHOOL</strong></td>
                                        <td style="width:20%;">GRADE LEVEL: <strong><?= htmlspecialchars((string) $syBlock['grade_level']) ?></strong></td>
                                        <td style="width:35%;">SY: <strong><?= htmlspecialchars((string) $syBlock['academic_year']) ?></strong></td>
                                    </tr>
                                    <tr>
                                        <td colspan="2">TRACK/STRAND: <strong><?= htmlspecialchars((string) $syBlock['strand']) ?></strong></td>
                                        <td>SECTION: <strong><?= htmlspecialchars((string) $syBlock['section_name']) ?></strong></td>
                                    </tr>
                                </table>

                                <table class="grades-table">
                                    <colgroup>
                                        <col style="width:15%;">
                                        <col style="width:41%;">
                                        <col style="width:6%;">
                                        <col style="width:6%;">
                                        <col style="width:6%;">
                                        <col style="width:9%;">
                                        <col style="width:7%;">
                                        <col style="width:10%;">
                                    </colgroup>
                                    <thead>
                                        <tr>
                                            <th rowspan="2">Indicate if Subject is CORE, APPLIED, or SPECIALIZED</th>
                                            <th rowspan="2">SUBJECTS</th>
                                            <th colspan="3">TERM</th>
                                            <th rowspan="2">FINAL GRADE</th>
                                            <th rowspan="2">UNITS</th>
                                            <th rowspan="2">ACTION TAKEN</th>
                                        </tr>
                                        <tr>
                                            <th>1</th>
                                            <th>2</th>
                                            <th>3</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (!empty($syBlock['subjects'])): ?>
                                            <?php foreach ($syBlock['subjects'] as $subj): ?>
                                                <tr>
                                                    <td><?= htmlspecialchars($subj['classification']) ?></td>
                                                    <td class="text-left"><?= htmlspecialchars($subj['subject_name']) ?></td>
                                                    <td><?= $subj['t1'] ?? '' ?></td>
                                                    <td><?= $subj['t2'] ?? '' ?></td>
                                                    <td><?= $subj['t3'] ?? '' ?></td>
                                                    <td><strong><?= $subj['final'] ?></strong></td>
                                                    <td><?= (int) $subj['units'] ?></td>
                                                    <td><strong><?= htmlspecialchars($subj['remark']) ?></strong></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <tr>
                                                <td colspan="8" style="font-style:italic;color:#64748b;">No subject records encoded for this school year.</td>
                                            </tr>
                                        <?php endif; ?>
                                        <tr style="background:#f8fafc;font-weight:bold;">
                                            <td colspan="5" style="text-align:right;padding-right:8px;">General Ave. for the School Year:</td>
                                            <td><?= $syGenAvg ?></td>
                                            <td><?= $totalUnits ?></td>
                                            <td><?= htmlspecialchars($syRemark) ?></td>
                                        </tr>
                                    </tbody>
                                </table>

                                <div class="sy-sign-row">
                                    <div class="sy-sign-box">
                                        <div class="sy-sign-line"><?= htmlspecialchars($syBlock['adviser_name']) ?></div>
                                        <div>Signature of Adviser over Printed Name</div>
                                    </div>
                                    <div class="sy-sign-box">
                                        <div class="sy-sign-line">SCHOOL HEAD / REGISTRAR</div>
                                        <div>Certified True and Correct</div>
                                    </div>
                                    <div class="sy-sign-box">
                                        <div class="sy-sign-line"><?= date('m/d/Y') ?></div>
                                        <div>Date Checked (MM/DD/YYYY)</div>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="sy-block" style="text-align:center;color:#64748b;padding:14px;">
                            No academic grade records found for this learner yet.
                        </div>
                    <?php endif; ?>

                    <!-- CERTIFICATION -->
                    <div class="sf10-banner">CERTIFICATION</div>
                    <div class="cert-box">
                        I CERTIFY that this is a true record of
                        <span class="underline-val" style="min-width:220px;">
                            <?= htmlspecialchars(strtoupper($db_student['full_name'])) ?>
                        </span>
                        with LRN
                        <span class="underline-val" style="min-width:120px;">
                            <?= htmlspecialchars($db_student['lrn'] ?: 'N/A') ?>
                        </span>
                        and that he/she is eligible for admission to Grade <span class="underline-val" style="min-width:45px;">&nbsp;</span>.

                        <div class="sy-sign-row" style="margin-top:14px;">
                            <div class="sy-sign-box">
                                <div class="sy-sign-line"><?= date('F j, Y') ?></div>
                                <div>Date Issued</div>
                            </div>
                            <div class="sy-sign-box">
                                <div class="sy-sign-line">SCHOOL HEAD NAME</div>
                                <div>School Head / Authorized Representative</div>
                            </div>
                            <div class="sy-sign-box" style="border:1px dashed #64748b;padding:8px;font-size:9.5px;color:#475569;">
                                Not Valid Without<br>School Dry Seal
                            </div>
                        </div>
                    </div>

                </div>
            <?php else: ?>
                <p class="no-print" style="font-family:sans-serif;color:#475569;">
                    Select a learner from the dropdown above to view and print their official SF10-SHS permanent record.
                </p>
            <?php endif; ?>
        </div>

    </main>
</div>

<script src="../../assets/js/app.js"></script>
<script>
    function toggleSidebar() {
        const sidebar = document.getElementById('sidebar');
        if (sidebar) {
            sidebar.classList.toggle('active');
        }
    }

    <?php if (isset($_GET['print']) && $_GET['print'] === '1' && $db_student): ?>
    window.addEventListener('load', function () {
        window.print();
    });
    <?php endif; ?>
</script>
</body>
</html>