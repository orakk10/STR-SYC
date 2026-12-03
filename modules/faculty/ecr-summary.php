<?php
session_start();

// 1. Correct Path Resolution using __DIR__
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/PromotionVerification.php';
require_once __DIR__ . '/../../core/EcrSubjectTerm.php';

// Optional helper load
$transmutation_file = __DIR__ . '/../../core/DepEdTransmutation.php';
if (file_exists($transmutation_file)) {
    require_once $transmutation_file;
}

// Instantiate PDO connection
$pdo = getDBConnection();

// 2. Access Control: Ensure only Faculty or Advisers can enter
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['faculty', 'adviser', 'admin'])) {
    header("Location: ../../manifest/login.php");
    exit();
}
ensurePromotionVerificationTable($pdo);

$user_id   = $_SESSION['user_id'];
$user_role = $_SESSION['role'];
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// Variables for dynamic navigation sidebar
$user_role_clean = strtolower($_SESSION['role'] ?? 'faculty');
$is_adviser_or_admin = in_array($user_role_clean, ['adviser', 'admin'], true);
$current_page = basename($_SERVER['PHP_SELF']);

// Fetch pending avatars count for adviser badge if applicable
$pending_avatar_count = 0;
if ($is_adviser_or_admin) {
    if (strtolower($user_role) === 'admin') {
        $avatar_count_query = $pdo->query("SELECT COUNT(*) as total FROM users WHERE avatar_status = 'pending'");
        $pending_avatar_count = (int) ($avatar_count_query->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);
    } else {
        $avatar_count_query = $pdo->prepare("
            SELECT COUNT(*) as total 
            FROM users u
            JOIN sections s ON u.section_id = s.id
            WHERE s.adviser_id = ? AND u.avatar_status = 'pending'
        ");
        $avatar_count_query->execute([$user_id]);
        $pending_avatar_count = (int) ($avatar_count_query->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);
    }
}

// 3. Subject Assignment & Section Query Parameters
$assignment_id = isset($_GET['assignment_id']) ? (int)$_GET['assignment_id'] : 0;

$nav_assignment_param = !empty($assignment_id) ? "?assignment_id={$assignment_id}" : "";
$nav_term_param = !empty($assignment_id) 
    ? "?assignment_id={$assignment_id}&term=" . ($term ?? 1) 
    : "?term=" . ($term ?? 1);

// Fetch Active Faculty Subject Load
$assignments_stmt = $pdo->prepare("
    SELECT sa.id AS assignment_id, sub.subject_name, sub.subject_code,
           sub.curriculum_version, sub.`term` AS subject_curriculum_term,
           sec.id AS section_id, sec.section_name, sec.grade_level
    FROM subject_assignments sa
    JOIN subjects sub ON sa.subject_id = sub.id
    JOIN sections sec ON sa.section_id = sec.id
    WHERE sa.faculty_id = :faculty_id
      AND NOT EXISTS (
          SELECT 1 FROM resource_archives ra
          WHERE ra.resource_type = 'assignment' AND ra.resource_id = sa.id
      )
      AND NOT EXISTS (
          SELECT 1 FROM resource_archives ra
          WHERE ra.resource_type = 'subject' AND ra.resource_id = sub.id
      )
      AND NOT EXISTS (
          SELECT 1 FROM resource_archives ra
          WHERE ra.resource_type = 'section' AND ra.resource_id = sec.id
      )
      AND (
          sec.strand_id IS NULL OR NOT EXISTS (
              SELECT 1 FROM resource_archives ra
              WHERE ra.resource_type = 'strand' AND ra.resource_id = sec.strand_id
          )
      )
      AND (
          sub.strand_id IS NULL OR NOT EXISTS (
              SELECT 1 FROM resource_archives ra
              WHERE ra.resource_type = 'strand' AND ra.resource_id = sub.strand_id
          )
      )
    ORDER BY sec.grade_level ASC, sec.section_name ASC, sub.subject_name ASC
");
$assignments_stmt->execute(['faculty_id' => $user_id]);
$my_assignments = $assignments_stmt->fetchAll(PDO::FETCH_ASSOC);

if ($assignment_id === 0 && !empty($my_assignments)) {
    $assignment_id = (int)$my_assignments[0]['assignment_id'];
}

// Fetch Active Assignment Metadata
$subject_name = "";
$subject_code = "";
$section_id   = 0;
$section_name = "";
$grade_level  = "";
$strand_code  = "N/A";
$curriculum_version = "";
$subject_curriculum_term = "";

if ($assignment_id > 0) {
    $info_stmt = $pdo->prepare("
        SELECT sub.subject_name, sub.subject_code, sub.curriculum_version,
               sub.`term` AS subject_curriculum_term,
               sa.section_id, sec.section_name, sec.grade_level, st.strand_code
        FROM subject_assignments sa
        JOIN subjects sub ON sa.subject_id = sub.id
        JOIN sections sec ON sa.section_id = sec.id
        LEFT JOIN strands st ON sec.strand_id = st.id
        WHERE sa.id = :assignment_id
    ");
    $info_stmt->execute(['assignment_id' => $assignment_id]);
    $info_data = $info_stmt->fetch(PDO::FETCH_ASSOC);

    if ($info_data) {
        $subject_name = $info_data['subject_name'] ?? "";
        $subject_code = $info_data['subject_code'] ?? "";
        $section_id   = (int)$info_data['section_id'];
        $grade_level  = $info_data['grade_level'] ?? "";
        $section_name = "Grade " . $grade_level . " - " . ($info_data['section_name'] ?? "");
        $strand_code  = $info_data['strand_code'] ?? "N/A";
        $curriculum_version = trim((string)($info_data['curriculum_version'] ?? ''));
        $subject_curriculum_term = trim((string)($info_data['subject_curriculum_term'] ?? ''));
    }
}

// Helper Function for Letter Grades Fallback
if (!function_exists('getDepEdDescriptor')) {
    function getDepEdDescriptor(float $grade, bool $useShortCode = true): string {
        if (class_exists('DepEdTransmutation') && method_exists('DepEdTransmutation', 'getLetterGrade')) {
            return DepEdTransmutation::getLetterGrade($grade, $useShortCode);
        }
        if ($grade >= 90) return 'O';
        if ($grade >= 85) return 'VS';
        if ($grade >= 80) return 'S';
        if ($grade >= 75) return 'FS';
        return $useShortCode ? 'DNM' : 'Did Not Meet Expectations';
    }
}

// 4. Fetch Active Student Roster and Term Grades
$males = [];
$females = [];
$na_students = [];

if ($section_id > 0) {
    // Fetch Males
    $m_stmt = $pdo->prepare("
        SELECT u.id, u.full_name AS name,
               ts.term1_transmuted AS term1,
               ts.term2_transmuted AS term2,
               ts.term3_transmuted AS term3,
               ts.final_grade,
               ts.letter_grade,
               ts.remarks
        FROM users u
        LEFT JOIN student_profiles sp ON u.id = sp.user_id
        LEFT JOIN (
            SELECT student_id, assignment_id,
                   MAX(term1_transmuted) AS term1_transmuted,
                   MAX(term2_transmuted) AS term2_transmuted,
                   MAX(term3_transmuted) AS term3_transmuted,
                   MAX(final_grade) AS final_grade,
                   MAX(letter_grade) AS letter_grade,
                   MAX(remarks) AS remarks
            FROM ecr_term_summaries
            WHERE assignment_id = :assignment_id
            GROUP BY student_id, assignment_id
        ) ts ON u.id = ts.student_id
        WHERE u.section_id = :section_id AND u.role = 'student' AND sp.gender = 'Male'
        ORDER BY u.full_name ASC
    ");
    $m_stmt->execute(['section_id' => $section_id, 'assignment_id' => $assignment_id]);
    $males = $m_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Fetch Females
    $f_stmt = $pdo->prepare("
        SELECT u.id, u.full_name AS name,
               ts.term1_transmuted AS term1,
               ts.term2_transmuted AS term2,
               ts.term3_transmuted AS term3,
               ts.final_grade,
               ts.letter_grade,
               ts.remarks
        FROM users u
        LEFT JOIN student_profiles sp ON u.id = sp.user_id
        LEFT JOIN (
            SELECT student_id, assignment_id,
                   MAX(term1_transmuted) AS term1_transmuted,
                   MAX(term2_transmuted) AS term2_transmuted,
                   MAX(term3_transmuted) AS term3_transmuted,
                   MAX(final_grade) AS final_grade,
                   MAX(letter_grade) AS letter_grade,
                   MAX(remarks) AS remarks
            FROM ecr_term_summaries
            WHERE assignment_id = :assignment_id
            GROUP BY student_id, assignment_id
        ) ts ON u.id = ts.student_id
        WHERE u.section_id = :section_id AND u.role = 'student' AND sp.gender = 'Female'
        ORDER BY u.full_name ASC
    ");
    $f_stmt->execute(['section_id' => $section_id, 'assignment_id' => $assignment_id]);
    $females = $f_stmt->fetchAll(PDO::FETCH_ASSOC);

    $na_stmt = $pdo->prepare("
        SELECT u.id, u.full_name AS name,
               ts.term1_transmuted AS term1,
               ts.term2_transmuted AS term2,
               ts.term3_transmuted AS term3,
               ts.final_grade,
               ts.letter_grade,
               ts.remarks
        FROM users u
        LEFT JOIN student_profiles sp ON u.id = sp.user_id
        LEFT JOIN (
            SELECT student_id, assignment_id,
                   MAX(term1_transmuted) AS term1_transmuted,
                   MAX(term2_transmuted) AS term2_transmuted,
                   MAX(term3_transmuted) AS term3_transmuted,
                   MAX(final_grade) AS final_grade,
                   MAX(letter_grade) AS letter_grade,
                   MAX(remarks) AS remarks
            FROM ecr_term_summaries
            WHERE assignment_id = :assignment_id
            GROUP BY student_id, assignment_id
        ) ts ON u.id = ts.student_id
        WHERE u.section_id = :section_id AND u.role = 'student'
          AND (sp.gender = 'N/A' OR sp.gender IS NULL)
        ORDER BY u.full_name ASC
    ");
    $na_stmt->execute(['section_id' => $section_id, 'assignment_id' => $assignment_id]);
    $na_students = $na_stmt->fetchAll(PDO::FETCH_ASSOC);

    $verification_stmt = $pdo->prepare("
        SELECT student_id
        FROM ecr_promotion_verifications_by_assignment
        WHERE assignment_id = :assignment_id
    ");
    $verification_stmt->execute(['assignment_id' => $assignment_id]);
    $verified_student_ids = array_fill_keys(
        array_map('intval', $verification_stmt->fetchAll(PDO::FETCH_COLUMN)),
        true
    );
} else {
    $verified_student_ids = [];
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ECR Final Grades Summary | STRAND-SYNC</title>
    <link rel="stylesheet" href="../../assets/css/dashboard.css">
    <link rel="stylesheet" href="../../assets/css/style.css">
    <style>
        body {
            margin: 0;
            padding: 0;
            overflow: hidden;
            background-color: #f8fafc;
            font-family: 'Inter', system-ui, -apple-system, sans-serif;
        }

        .dashboard-wrapper {
            display: flex;
            height: 100vh;
            width: 100%;
            overflow: hidden;
            position: relative;
        }

        main.content {
            flex-grow: 1;
            margin-left: 260px;
            padding: 15px;
            width: 100%;
            max-width: 100% !important;
            height: 100vh;
            box-sizing: border-box;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            transition: margin-left 0.3s cubic-bezier(0.4, 0, 0.2, 1), width 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }

        #sidebar:not(.active) ~ main.content {
            margin-left: 0;
            width: 100%;
        }

        .nav-badge {
            background: #ef4444;
            color: white;
            font-size: 0.7rem;
            font-weight: 700;
            padding: 2px 6px;
            border-radius: 10px;
            float: right;
            margin-top: 2px;
        }

        .ecr-card-master {
            background: #ffffff;
            border-radius: 12px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.03);
            display: flex;
            flex-direction: column;
            height: 100%;
            overflow: hidden;
        }

        .ecr-header-toolbar {
            padding: 15px 20px;
            border-bottom: 1px solid #e2e8f0;
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: #ffffff;
        }

        .header-title-group h1 {
            font-size: 1.1rem;
            font-weight: 700;
            margin: 0;
            display: flex;
            align-items: center;
            gap: 10px;
            color: #0f172a;
            padding-left: 20px;
        }

        .subject-badge { 
            background-color: #eff6ff; 
            color: #1d4ed8; 
            padding: 3px 10px; 
            border-radius: 20px; 
            font-weight: 600; 
            font-size: 0.78rem; 
            border: 1px solid #bfdbfe;
        }

        .btn-action { 
            background-color: #2563eb; 
            color: white; 
            padding: 7px 14px; 
            border-radius: 6px; 
            border: none; 
            font-weight: 600; 
            font-size: 0.8rem;
            cursor: pointer; 
            transition: all 0.2s ease;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .btn-action:hover { 
            background-color: #1d4ed8; 
            box-shadow: 0 2px 6px rgba(37, 99, 235, 0.3);
        }

        .ecr-control-strip {
            padding: 10px 20px;
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
        }

        .selector-box {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .selector-box label {
            font-size: 0.8rem;
            font-weight: 600;
            color: #64748b;
        }

        .selector-box select {
            padding: 6px 12px;
            border-radius: 6px;
            border: 1px solid #cbd5e1;
            font-size: 0.82rem;
            color: #0f172a;
            outline: none;
            background: #ffffff;
        }

        .roster-info-pill {
            font-size: 0.8rem;
            font-weight: 600;
            color: #64748b;
        }

        .roster-info-pill span {
            color: #0f172a;
        }

        .ecr-tab-bar {
            display: flex;
            background: #f8fafc;
            padding: 0 20px;
            border-bottom: 1px solid #e2e8f0;
            gap: 4px;
        }

        .tab-link {
            padding: 10px 18px;
            font-size: 0.8rem;
            font-weight: 600;
            color: #64748b;
            text-decoration: none;
            border-bottom: 2px solid transparent;
            transition: all 0.2s ease;
        }

        .tab-link:hover {
            color: #2563eb;
        }

        .tab-link.active {
            color: #2563eb;
            border-bottom-color: #2563eb;
            background: #ffffff;
        }

        .table-viewport-container {
            flex: 1;
            overflow: auto;
            position: relative;
            background: #ffffff;
        }

        table.ecr-grid {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            font-size: 0.82rem;
        }

        table.ecr-grid th, 
        table.ecr-grid td {
            border-right: 1px solid #e2e8f0;
            border-bottom: 1px solid #e2e8f0;
            text-align: center;
            vertical-align: middle;
            box-sizing: border-box;
            padding: 8px 12px;
        }

        table.ecr-grid thead th {
            position: sticky;
            top: 0;
            z-index: 20;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.02em;
            background: #f8fafc;
            color: #475569;
        }

        .col-sticky-name { 
            position: sticky; 
            left: 0; 
            background-color: #ffffff; 
            z-index: 30; 
            width: 240px;
            min-width: 240px;
            text-align: left !important;
            padding: 8px 16px !important;
            box-shadow: 2px 0 4px rgba(0,0,0,0.04); 
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            font-weight: 600;
            color: #1e293b;
        }

        thead .col-sticky-name {
            z-index: 40 !important;
            background-color: #f8fafc !important;
        }

        tr.group-header td {
            background: #f1f5f9;
            font-weight: 700;
            color: #475569;
            text-align: left !important;
            padding: 6px 16px !important;
            font-size: 0.75rem;
            letter-spacing: 0.05em;
        }

        tr.summary-row:hover td {
            background-color: #f8fafc;
        }

        tr.summary-row:hover .col-sticky-name {
            background-color: #f8fafc;
        }

        .cell-final {
            font-weight: 700;
            color: #2563eb;
            background-color: #eff6ff;
        }

        .badge-remark {
            display: inline-block;
            padding: 3px 10px;
            border-radius: 12px;
            font-size: 0.72rem;
            font-weight: 700;
        }

        .badge-remark.passed {
            background: #dcfce7;
            color: #15803d;
        }

        .badge-remark.failed {
            background: #fee2e2;
            color: #b91c1c;
        }

        .promotion-status {
            display: inline-block;
            margin: 0 4px;
            padding: 4px 8px;
            border-radius: 12px;
            font-size: 0.72rem;
            font-weight: 700;
        }

        .promotion-status.verified {
            background: #dcfce7;
            color: #15803d;
        }

        .promotion-status.unverified {
            background: #f1f5f9;
            color: #64748b;
        }

        .promotion-toggle {
            margin: 3px;
            padding: 5px 8px;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            background: #ffffff;
            color: #334155;
            font-size: 0.7rem;
            font-weight: 600;
            cursor: pointer;
        }

        .promotion-toggle:disabled {
            cursor: wait;
            opacity: 0.6;
        }

        /* Printable Official Header Section (Hidden on Screen) */
        .print-header {
            display: none;
        }

        .mobile-toggle {
            display: block;
            position: fixed;
            top: 10px;
            left: 10px;
            z-index: 1100;
            background: #2563eb;
            color: #ffffff;
            border: none;
            padding: 10px 15px;
            border-radius: 4px;
        }

        .sidebar {
            height: 100vh;
            overflow-y: auto;
            overflow-x: hidden;
            box-sizing: border-box;
        }

         @media (max-width: 1024px) {
            html,
            body:has(.dashboard-wrapper) {
                height: auto;
                min-height: 100%;
                overflow-x: hidden;
                overflow-y: auto;
            }

            .dashboard-wrapper {
                height: auto;
                min-height: 100vh;
                width: 100%;
                overflow: visible;
            }

            main.content {
                margin-left: 0 !important;
                width: 100% !important;
                min-width: 0;
                min-height: 100vh;
                height: auto;
                overflow: visible;
                padding: 60px 10px 12px;
            }

            .ecr-card-master {
                flex: 0 0 auto;
                height: auto;
                min-height: calc(100vh - 72px);
                overflow: visible;
            }

            .ecr-header-toolbar {
                align-items: flex-start;
                flex-wrap: wrap;
                gap: 10px;
                padding: 12px;
            }

            .header-title-group h1 {
                flex-wrap: wrap;
                font-size: 1rem;
                padding-left: 0;
            }

            .ecr-control-strip {
                align-items: stretch;
                flex-direction: column;
                gap: 10px;
                padding: 10px 12px;
            }

            .selector-box {
                flex-wrap: wrap;
                gap: 8px;
            }

            .selector-box select {
                flex: 1 1 100%;
                min-width: 0;
                max-width: 100%;
            }

            .roster-info-pill {
                white-space: normal;
            }

            .ecr-tab-bar {
                overflow-x: auto;
                padding: 0 8px;
                white-space: nowrap;
                -webkit-overflow-scrolling: touch;
            }

            .tab-link {
                flex: 0 0 auto;
                padding: 10px 12px;
            }

            .table-viewport-container {
                flex: 0 0 auto;
                max-height: none;
                overflow-x: auto;
                overflow-y: visible;
                -webkit-overflow-scrolling: touch;
            }

            table.ecr-grid {
                width: max-content;
                min-width: 900px;
            }

            .col-sticky-name {
                width: 160px;
                min-width: 160px;
            }
        }

        /* ------------------------------------------------------------- */
        /* OFFICIAL PRINT FORMATTING RULES (LANDSCAPE PRINTABLE FILE) */
        /* ------------------------------------------------------------- */
        @media print {
            @page {
                size: A4 landscape;
                margin: 12mm;
            }

            html, body {
                background: #ffffff !important;
                color: #000000 !important;
                overflow: visible !important;
                height: auto !important;
                width: 100% !important;
                margin: 0 !important;
                padding: 0 !important;
                font-family: Arial, sans-serif !important;
            }

            /* Hide Web App UI Navigation & Controls */
            .sidebar, 
            .mobile-toggle, 
            .ecr-header-toolbar, 
            .ecr-control-strip, 
            .ecr-tab-bar, 
            .promotion-toggle {
                display: none !important;
            }

            .dashboard-wrapper, 
            main.content, 
            .ecr-card-master, 
            .table-viewport-container {
                display: block !important;
                position: static !important;
                margin: 0 !important;
                padding: 0 !important;
                width: 100% !important;
                height: auto !important;
                box-shadow: none !important;
                border: none !important;
                overflow: visible !important;
            }

            /* Render Official Document Print Header */
            .print-header {
                display: block !important;
                text-align: center;
                margin-bottom: 15px;
                border-bottom: 2px solid #000000;
                padding-bottom: 10px;
            }

            .print-header h2 {
                margin: 0;
                font-size: 14pt;
                text-transform: uppercase;
                font-weight: bold;
            }

            .print-header h3 {
                margin: 3px 0;
                font-size: 11pt;
                font-weight: normal;
            }

            .print-meta-grid {
                display: flex;
                justify-content: space-between;
                margin-top: 10px;
                font-size: 9pt;
                text-align: left;
            }

            /* Clean Table Grid for Paper / PDF Export */
            table.ecr-grid {
                width: 100% !important;
                border-collapse: collapse !important;
                font-size: 9pt !important;
                page-break-inside: auto;
            }

            table.ecr-grid th, 
            table.ecr-grid td {
                border: 1px solid #000000 !important;
                color: #000000 !important;
                padding: 6px 8px !important;
                background: transparent !important;
                box-shadow: none !important;
            }

            table.ecr-grid thead th {
                position: static !important;
                background-color: #f1f5f9 !important;
                font-weight: bold !important;
            }

            .col-sticky-name {
                position: static !important;
                width: auto !important;
                min-width: 0 !important;
                box-shadow: none !important;
                padding: 6px 8px !important;
            }

            tr.summary-row {
                page-break-inside: avoid;
            }

            tr.group-header td {
                background-color: #e2e8f0 !important;
                font-weight: bold !important;
            }

            .badge-remark, .promotion-status {
                background: none !important;
                color: #000000 !important;
                padding: 0 !important;
                font-weight: bold !important;
            }
        }
    </style>
</head>

<body>
    <button class="mobile-toggle" id="mobileBurger" onclick="toggleSidebar()">☰</button>

    <div class="dashboard-wrapper">
        <!-- Sidebar Navigation -->
        <nav class="sidebar" id="sidebar">
            <div class="sidebar-header" style="display: flex; justify-content: space-between; align-items: center; width: 100%;">
                <h3>STRAND-SYNC</h3>
                <button class="sidebar-close" onclick="toggleSidebar()">✕</button>
            </div>
            <ul class="menu">
                <li>
                    <a href="faculty_dashboard.php" class="<?= $current_page == 'faculty_dashboard.php' ? 'active' : '' ?>">
                        Dashboard
                    </a>
                </li>
                <li>
                    <a href="faculty_schedule.php" class="<?= $current_page == 'faculty_schedule.php' ? 'active' : '' ?>">
                        My Schedule
                    </a>
                </li>
                <li>
                    <a href="ecr-inputdata.php<?= $nav_assignment_param ?>" class="<?= $current_page == 'ecr-inputdata.php' ? 'active' : '' ?>">
                        ECR Setup &amp; Roster
                    </a>
                </li>
                <li>
                    <a href="ecr-view.php<?= $nav_term_param ?>" class="<?= $current_page == 'ecr-view.php' ? 'active' : '' ?>">
                        Encode Term Grades
                    </a>
                </li>
                <li>
                    <a href="ecr-summary.php<?= $nav_assignment_param ?>" class="<?= $current_page == 'ecr-summary.php' ? 'active' : '' ?>">
                        ECR Summary
                    </a>
                </li>

                <?php if ($is_adviser_or_admin): ?>
                    <!-- Official DepEd Advisory Forms Section -->
                    <li class="menu-divider" style="padding: 12px 16px 4px 16px; font-size: 0.7rem; font-weight: 700; color: #94a3b8; text-transform: uppercase; letter-spacing: 0.05em;">
                        Advisory Forms
                    </li>
                    <li>
                        <a href="review_avatars.php" class="<?= $current_page == 'review_avatars.php' ? 'active' : '' ?>">
                            Review Avatars 
                            <?php if ($pending_avatar_count > 0): ?>
                                <span class="nav-badge"><?= $pending_avatar_count ?></span>
                            <?php endif; ?>
                        </a>
                    </li>
                    <li>
                        <a href="sf9-reportcard.php<?= $nav_assignment_param ?>" class="<?= $current_page == 'sf9-reportcard.php' ? 'active' : '' ?>">
                            SF9 (Report Card)
                        </a>
                    </li>
                    <li>
                        <a href="sf10-record.php<?= $nav_assignment_param ?>" class="<?= $current_page == 'sf10-record.php' ? 'active' : '' ?>">
                            SF10 (Permanent Record)
                        </a>
                    </li>
                <?php endif; ?>

                <li>
                    <a href="../../manifest/logout.php" class="logout">Logout</a>
                </li>
            </ul>
        </nav>

        <!-- Main Content Area -->
        <main class="content">
            <div class="ecr-card-master">
                
                <!-- Master Header Toolbar -->
                <header class="ecr-header-toolbar">
                    <div class="header-title-group">
                        <h1>
                            Final Grades Summary
                            <?php if ($subject_name): ?>
                                <span class="subject-badge"><?= htmlspecialchars($subject_name) ?></span>
                            <?php endif; ?>
                        </h1>
                    </div>
                    <div>
                        <button onclick="window.print()" class="btn-action">🖨️ Print Summary / Save PDF</button>
                    </div>
                </header>

                <!-- Official Printable Document Header (Rendered on Print) -->
                <div class="print-header">
                    <h2>DEPARTMENT OF EDUCATION</h2>
                    <h3>ELECTRONIC CLASS RECORD - FINAL SUMMARY</h3>
                    <div class="print-meta-grid">
                        <div>
                            <strong>SUBJECT:</strong> <?= htmlspecialchars($subject_name) ?> (<?= htmlspecialchars($subject_code) ?>)<br>
                            <strong>SECTION:</strong> <?= htmlspecialchars($section_name) ?>
                        </div>
                        <div>
                            <strong>STRAND:</strong> <?= htmlspecialchars($strand_code) ?><?php if ($curriculum_version !== ''): ?> &middot; <strong>CURRICULUM:</strong> <?= htmlspecialchars($curriculum_version === 'Legacy' ? 'Matatag' : 'Strengthened') ?><?php endif; ?><br>
                            <strong>DATE GENERATED:</strong> <?= date('F d, Y') ?>
                        </div>
                    </div>
                </div>

                <!-- Subject Assignment Selector Strip -->
                <div class="ecr-control-strip">
                    <div class="selector-box">
                        <label for="assignmentSelect">Assigned Subject:</label>
                        <select id="assignmentSelect" onchange="switchSubjectAssignment(this.value)">
                            <?php if (empty($my_assignments)): ?>
                                <option value="0">No teaching subjects assigned</option>
                            <?php else: ?>
                                <?php foreach ($my_assignments as $assign): ?>
                                    <option value="<?= $assign['assignment_id'] ?>" <?= $assign['assignment_id'] == $assignment_id ? 'selected' : '' ?>>
                                        Grade <?= htmlspecialchars($assign['grade_level'] . ' - ' . $assign['section_name']) ?> | <?= htmlspecialchars($assign['subject_name'] . ' (' . $assign['subject_code'] . ')') ?>
                                    </option>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </select>
                    </div>
                    <?php if ($section_name): ?>
                        <div class="roster-info-pill">
                            Active Roster: <span><?= htmlspecialchars($section_name) ?></span>
                            (Strand: <?= htmlspecialchars($strand_code) ?><?php if ($curriculum_version !== ''): ?> &middot; Curriculum: <span><?= htmlspecialchars($curriculum_version === 'Legacy' ? 'Matatag' : 'Strengthened') ?></span><?php endif; ?>)
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Navigation Tab Strip carrying context -->
                <nav class="ecr-tab-bar">
                    <a href="ecr-inputdata.php?assignment_id=<?= $assignment_id ?>" class="tab-link">INPUT DATA</a>
                    <?php foreach ([1, 2, 3] as $tab_term): ?>
                        <?php
                        $tab_available = isCurriculumSubjectAvailableForEcrTerm(
                            $curriculum_version,
                            $subject_curriculum_term,
                            'Term ' . $tab_term
                        );
                        ?>
                        <a href="ecr-view.php?assignment_id=<?= $assignment_id ?>&term=<?= $tab_term ?>" class="tab-link">
                            TERM <?= $tab_term ?><?= $tab_available ? '' : ' (VIEW ONLY)' ?>
                        </a>
                    <?php endforeach; ?>
                    <a href="ecr-summary.php?assignment_id=<?= $assignment_id ?>" class="tab-link active">SUMMARY</a>
                </nav>

                <!-- Summary Grid Matrix -->
                <div class="table-viewport-container">
                    <table class="ecr-grid">
                        <thead>
                            <tr>
                                <th class="col-sticky-name">LEARNERS' NAMES</th>
                                <th>TERM 1</th>
                                <th>TERM 2</th>
                                <th>TERM 3</th>
                                <th>FINAL GRADE</th>
                                <th>DESCRIPTOR</th>
                                <th>REMARKS</th>
                                <th>PROMOTION VERIFICATION</th>
                            </tr>
                        </thead>
                        <tbody>
                            <!-- MALE LEARNERS -->
                            <tr class="group-header">
                                <td colspan="8">MALE LEARNERS</td>
                            </tr>
                            <?php if (empty($males)): ?>
                                <tr>
                                    <td colspan="8" style="padding: 12px !important; color: #94a3b8; text-align: center;">No male students enrolled in this section.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($males as $index => $student): ?>
                                    <?php 
                                        $t1 = $student['term1'] ?? null;
                                        $t2 = $student['term2'] ?? null;
                                        $t3 = $student['term3'] ?? null;
                                        
                                        $validTerms = array_filter([$t1, $t2, $t3], fn($v) => $v !== null);
                                        $average = count($validTerms) > 0 ? round(array_sum($validTerms) / count($validTerms), 2) : ($student['final_grade'] ?? null);
                                        
                                        $letter     = $average !== null ? getDepEdDescriptor($average, true) : '-';
                                        $letterFull = $average !== null ? getDepEdDescriptor($average, false) : '';
                                        $remarks    = $average !== null ? ($average >= 75 ? 'PASSED' : 'FAILED') : '-';
                                    ?>
                                    <tr class="summary-row" data-id="<?= $student['id'] ?>">
                                        <td class="col-sticky-name" title="<?= htmlspecialchars($student['name']) ?>">
                                            <?= ($index + 1) . '. ' . htmlspecialchars($student['name']) ?>
                                        </td>
                                        <td><?= $t1 !== null ? number_format($t1, 0) : '-' ?></td>
                                        <td><?= $t2 !== null ? number_format($t2, 0) : '-' ?></td>
                                        <td><?= $t3 !== null ? number_format($t3, 0) : '-' ?></td>
                                        <td class="cell-final"><?= $average !== null ? number_format($average, 2) : '-' ?></td>
                                        <td style="color: #64748b; font-weight: 600;" title="<?= htmlspecialchars($letterFull) ?>"><?= htmlspecialchars($letter) ?></td>
                                        <td>
                                            <?php if ($remarks === 'PASSED'): ?>
                                                <span class="badge-remark passed">Passed</span>
                                            <?php elseif ($remarks === 'FAILED'): ?>
                                                <span class="badge-remark failed">Failed</span>
                                            <?php else: ?>
                                                <span style="color: #94a3b8;">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php $promotion_verified = isset($verified_student_ids[(int)$student['id']]); ?>
                                            <?php $promotion_blocked = $average === null || $remarks === 'FAILED'; ?>
                                            <span class="promotion-status <?= $promotion_verified ? 'verified' : 'unverified' ?>">
                                                <?= $promotion_verified ? 'Qualified to move up / graduate' : 'Not verified' ?>
                                            </span>
                                            <button
                                                type="button"
                                                class="promotion-toggle"
                                                data-student-id="<?= (int)$student['id'] ?>"
                                                data-verified="<?= $promotion_verified ? '1' : '0' ?>"
                                                data-ineligible="<?= $promotion_blocked ? '1' : '0' ?>"
                                                <?= $promotion_blocked && !$promotion_verified ? 'disabled title="' . ($average === null ? 'A grade is required before this student can be verified.' : 'Students with a failing grade cannot be verified.') . '"' : '' ?>
                                                onclick="togglePromotionVerification(this)"
                                            ><?= $promotion_verified ? 'Undo verification' : 'Verify qualification' ?></button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>

                            <!-- FEMALE LEARNERS -->
                            <tr class="group-header">
                                <td colspan="8">FEMALE LEARNERS</td>
                            </tr>
                            <?php if (empty($females)): ?>
                                <tr>
                                    <td colspan="8" style="padding: 12px !important; color: #94a3b8; text-align: center;">No female students enrolled in this section.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($females as $index => $student): ?>
                                    <?php 
                                        $t1 = $student['term1'] ?? null;
                                        $t2 = $student['term2'] ?? null;
                                        $t3 = $student['term3'] ?? null;
                                        
                                        $validTerms = array_filter([$t1, $t2, $t3], fn($v) => $v !== null);
                                        $average = count($validTerms) > 0 ? round(array_sum($validTerms) / count($validTerms), 2) : ($student['final_grade'] ?? null);
                                        
                                        $letter     = $average !== null ? getDepEdDescriptor($average, true) : '-';
                                        $letterFull = $average !== null ? getDepEdDescriptor($average, false) : '';
                                        $remarks    = $average !== null ? ($average >= 75 ? 'PASSED' : 'FAILED') : '-';
                                    ?>
                                    <tr class="summary-row" data-id="<?= $student['id'] ?>">
                                        <td class="col-sticky-name" title="<?= htmlspecialchars($student['name']) ?>">
                                            <?= ($index + 1) . '. ' . htmlspecialchars($student['name']) ?>
                                        </td>
                                        <td><?= $t1 !== null ? number_format($t1, 0) : '-' ?></td>
                                        <td><?= $t2 !== null ? number_format($t2, 0) : '-' ?></td>
                                        <td><?= $t3 !== null ? number_format($t3, 0) : '-' ?></td>
                                        <td class="cell-final"><?= $average !== null ? number_format($average, 2) : '-' ?></td>
                                        <td style="color: #64748b; font-weight: 600;" title="<?= htmlspecialchars($letterFull) ?>"><?= htmlspecialchars($letter) ?></td>
                                        <td>
                                            <?php if ($remarks === 'PASSED'): ?>
                                                <span class="badge-remark passed">Passed</span>
                                            <?php elseif ($remarks === 'FAILED'): ?>
                                                <span class="badge-remark failed">Failed</span>
                                            <?php else: ?>
                                                <span style="color: #94a3b8;">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php $promotion_verified = isset($verified_student_ids[(int)$student['id']]); ?>
                                            <?php $promotion_blocked = $average === null || $remarks === 'FAILED'; ?>
                                            <span class="promotion-status <?= $promotion_verified ? 'verified' : 'unverified' ?>">
                                                <?= $promotion_verified ? 'Qualified to move up / graduate' : 'Not verified' ?>
                                            </span>
                                            <button
                                                type="button"
                                                class="promotion-toggle"
                                                data-student-id="<?= (int)$student['id'] ?>"
                                                data-verified="<?= $promotion_verified ? '1' : '0' ?>"
                                                data-ineligible="<?= $promotion_blocked ? '1' : '0' ?>"
                                                <?= $promotion_blocked && !$promotion_verified ? 'disabled title="' . ($average === null ? 'A grade is required before this student can be verified.' : 'Students with a failing grade cannot be verified.') . '"' : '' ?>
                                                onclick="togglePromotionVerification(this)"
                                            ><?= $promotion_verified ? 'Undo verification' : 'Verify qualification' ?></button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>

                            <!-- N/A LEARNERS -->
                            <tr class="group-header">
                                <td colspan="8">N/A LEARNERS</td>
                            </tr>
                            <?php if (empty($na_students)): ?>
                                <tr>
                                    <td colspan="8" style="padding: 12px !important; color: #94a3b8; text-align: center;">No learners with N/A gender enrolled in this section.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($na_students as $index => $student): ?>
                                    <?php
                                        $t1 = $student['term1'] ?? null;
                                        $t2 = $student['term2'] ?? null;
                                        $t3 = $student['term3'] ?? null;
                                        $validTerms = array_filter([$t1, $t2, $t3], fn($v) => $v !== null);
                                        $average = count($validTerms) > 0 ? round(array_sum($validTerms) / count($validTerms), 2) : ($student['final_grade'] ?? null);
                                        $letter     = $average !== null ? getDepEdDescriptor($average, true) : '-';
                                        $letterFull = $average !== null ? getDepEdDescriptor($average, false) : '';
                                        $remarks    = $average !== null ? ($average >= 75 ? 'PASSED' : 'FAILED') : '-';
                                    ?>
                                    <tr class="summary-row" data-id="<?= $student['id'] ?>">
                                        <td class="col-sticky-name" title="<?= htmlspecialchars($student['name']) ?>">
                                            <?= ($index + 1) . '. ' . htmlspecialchars($student['name']) ?>
                                        </td>
                                        <td><?= $t1 !== null ? number_format($t1, 0) : '-' ?></td>
                                        <td><?= $t2 !== null ? number_format($t2, 0) : '-' ?></td>
                                        <td><?= $t3 !== null ? number_format($t3, 0) : '-' ?></td>
                                        <td class="cell-final"><?= $average !== null ? number_format($average, 2) : '-' ?></td>
                                        <td style="color: #64748b; font-weight: 600;" title="<?= htmlspecialchars($letterFull) ?>"><?= htmlspecialchars($letter) ?></td>
                                        <td>
                                            <?php if ($remarks === 'PASSED'): ?>
                                                <span class="badge-remark passed">Passed</span>
                                            <?php elseif ($remarks === 'FAILED'): ?>
                                                <span class="badge-remark failed">Failed</span>
                                            <?php else: ?>
                                                <span style="color: #94a3b8;">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php $promotion_verified = isset($verified_student_ids[(int)$student['id']]); ?>
                                            <?php $promotion_blocked = $average === null || $remarks === 'FAILED'; ?>
                                            <span class="promotion-status <?= $promotion_verified ? 'verified' : 'unverified' ?>">
                                                <?= $promotion_verified ? 'Qualified to move up / graduate' : 'Not verified' ?>
                                            </span>
                                            <button
                                                type="button"
                                                class="promotion-toggle"
                                                data-student-id="<?= (int)$student['id'] ?>"
                                                data-verified="<?= $promotion_verified ? '1' : '0' ?>"
                                                data-ineligible="<?= $promotion_blocked ? '1' : '0' ?>"
                                                <?= $promotion_blocked && !$promotion_verified ? 'disabled title="' . ($average === null ? 'A grade is required before this student can be verified.' : 'Students with a failing grade cannot be verified.') . '"' : '' ?>
                                                onclick="togglePromotionVerification(this)"
                                            ><?= $promotion_verified ? 'Undo verification' : 'Verify qualification' ?></button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
    </div>

    <!-- JS Scripts -->
    <script src="../../assets/js/app.js"></script>
    <script>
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

        function switchSubjectAssignment(assignmentId) {
            if (assignmentId > 0) {
                window.location.href = `ecr-summary.php?assignment_id=${assignmentId}`;
            }
        }

        async function togglePromotionVerification(button) {
            const currentlyVerified = button.dataset.verified === '1';
            button.disabled = true;

            try {
                const response = await fetch('../../api/faculty/verify-promotion.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        assignment_id: <?= (int)$assignment_id ?>,
                        student_id: Number(button.dataset.studentId),
                        verified: !currentlyVerified,
                        csrf_token: <?= json_encode($csrf_token) ?>
                    })
                });
                const result = await response.json();
                if (!response.ok || result.status !== 'success') {
                    throw new Error(result.message || 'Unable to save promotion verification.');
                }

                const status = button.parentElement.querySelector('.promotion-status');
                const verified = !currentlyVerified;
                button.dataset.verified = verified ? '1' : '0';
                status.textContent = verified ? 'Qualified to move up / graduate' : 'Not verified';
                status.classList.toggle('verified', verified);
                status.classList.toggle('unverified', !verified);
                button.textContent = verified ? 'Undo verification' : 'Verify qualification';
            } catch (error) {
                alert(error.message);
            } finally {
                button.disabled = button.dataset.ineligible === '1' && button.dataset.verified !== '1';
            }
        }
    </script>
</body>

</html>