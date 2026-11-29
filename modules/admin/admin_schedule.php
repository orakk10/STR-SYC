<?php
session_start();
require_once __DIR__ . '/../../config/database.php';
$conn = getDBConnection();

// 1. Access Control
if (!isset($_SESSION['user_id']) || strtolower($_SESSION['role'] ?? '') !== 'admin') {
    header("Location: ../../manifest/login.php");
    exit();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = "";
$earliest_schedule_time = '06:00';
$latest_schedule_time = '17:00';
$schedule_days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

// 2. Handle Schedule Creation and Updates with Room & Section Conflict Checks
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['add_schedule'])) {
    $schedule_id_input = $_POST['schedule_id'] ?? '';
    $schedule_id = $schedule_id_input === '' ? 0 : filter_var($schedule_id_input, FILTER_VALIDATE_INT);
    $section_id = filter_input(INPUT_POST, 'section_id', FILTER_VALIDATE_INT) ?: 0;
    $subject_id = filter_input(INPUT_POST, 'subject_id', FILTER_VALIDATE_INT) ?: 0;
    $day        = $_POST['day_of_week'] ?? '';
    $start      = $_POST['start_time'] ?? '';
    $end        = $_POST['end_time'] ?? '';
    $room       = trim($_POST['room_number'] ?? '');
    $valid_days = $schedule_days;
    $repeat_selected_days = ($_POST['repeat_selected_days'] ?? '') === '1';
    $selected_days_input = $_POST['schedule_days'] ?? [];
    $selected_days = [];
    $selected_days_are_valid = is_array($selected_days_input);
    if (is_array($selected_days_input)) {
        foreach ($selected_days_input as $selected_day) {
            if (is_string($selected_day) && in_array($selected_day, $valid_days, true)) {
                $selected_days[] = $selected_day;
            } else {
                $selected_days_are_valid = false;
            }
        }
    }
    $selected_days = array_values(array_unique($selected_days));

    if (
        empty($_SESSION['csrf_token'])
        || !hash_equals($_SESSION['csrf_token'], (string) ($_POST['csrf_token'] ?? ''))
    ) {
        $message = "invalid_request";
    } elseif ($schedule_id === false || $schedule_id < 0) {
        $message = "invalid_schedule";
    } elseif ($schedule_id > 0) {
        $schedule_stmt = $conn->prepare("
            SELECT id FROM schedules
            WHERE id = ?
              AND NOT EXISTS (
                  SELECT 1 FROM resource_archives ra
                  WHERE ra.resource_type = 'schedule' AND ra.resource_id = schedules.id
              )
            LIMIT 1
        ");
        $schedule_stmt->execute([$schedule_id]);
        if (!$schedule_stmt->fetchColumn()) {
            $message = "invalid_schedule";
        }
    }

    if ($message === "" && (!$section_id || !$subject_id || $room === '')) {
        $message = "missing_fields";
    } elseif ($message === "" && (
        ($repeat_selected_days && (!$selected_days_are_valid || !$selected_days))
        || (!$repeat_selected_days && !in_array($day, $valid_days, true))
    )) {
        $message = "invalid_day";
    } elseif ($message === "" && (
        !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $start)
        || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $end)
        || $start < $earliest_schedule_time
        || $end > $latest_schedule_time
        || $end <= $start
    )) {
        $message = "invalid_time";
    } elseif ($message === "" && strlen($room) > 50) {
        $message = "invalid_room";
    } elseif ($message === "") {
        $assignment_stmt = $conn->prepare("
            SELECT sa.faculty_id
            FROM sections sec
            INNER JOIN subject_assignments sa
                ON sa.section_id = sec.id
                AND sa.academic_year = sec.academic_year
            WHERE sec.id = :section_id AND sa.subject_id = :subject_id
                AND NOT EXISTS (
                    SELECT 1 FROM resource_archives ra
                    WHERE ra.resource_type = 'section' AND ra.resource_id = sec.id
                )
                AND NOT EXISTS (
                    SELECT 1 FROM resource_archives ra
                    WHERE ra.resource_type = 'assignment' AND ra.resource_id = sa.id
                )
                AND NOT EXISTS (
                    SELECT 1 FROM resource_archives ra
                    WHERE ra.resource_type = 'subject' AND ra.resource_id = sa.subject_id
                )
                AND NOT EXISTS (
                    SELECT 1 FROM resource_archives ra
                    WHERE ra.resource_type = 'strand' AND ra.resource_id = sec.strand_id
                )
                AND NOT EXISTS (
                    SELECT 1
                    FROM subjects active_subject
                    INNER JOIN resource_archives subject_strand_archive
                        ON subject_strand_archive.resource_type = 'strand'
                        AND subject_strand_archive.resource_id = active_subject.strand_id
                    WHERE active_subject.id = sa.subject_id
                )
            LIMIT 1
        ");
        $assignment_stmt->execute([
            ':section_id' => $section_id,
            ':subject_id' => $subject_id,
        ]);
        $faculty_id = $assignment_stmt->fetchColumn();

        if ($faculty_id === false) {
            $message = "invalid_subject";
        } else {
            $days_to_schedule = $repeat_selected_days ? $selected_days : [$day];
            $matching_group_by_day = [];
            $excluded_schedule_ids = [];

            if ($schedule_id > 0 && $repeat_selected_days) {
                $group_source_stmt = $conn->prepare("
                    SELECT section_id, subject_id, start_time, end_time, room_number
                    FROM schedules
                    WHERE id = ?
                      AND NOT EXISTS (
                          SELECT 1 FROM resource_archives ra
                          WHERE ra.resource_type = 'schedule' AND ra.resource_id = schedules.id
                      )
                    LIMIT 1
                ");
                $group_source_stmt->execute([$schedule_id]);
                $group_source = $group_source_stmt->fetch(PDO::FETCH_ASSOC);

                if (!$group_source) {
                    $message = "invalid_schedule";
                } else {
                    $group_stmt = $conn->prepare("
                        SELECT id, day_of_week
                        FROM schedules
                        WHERE section_id = :section_id
                          AND subject_id = :subject_id
                          AND start_time = :start_time
                          AND end_time = :end_time
                          AND LOWER(TRIM(room_number)) = LOWER(TRIM(:room))
                          AND day_of_week IN ('Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday')
                          AND NOT EXISTS (
                              SELECT 1 FROM resource_archives ra
                              WHERE ra.resource_type = 'schedule' AND ra.resource_id = schedules.id
                          )
                    ");
                    $group_stmt->execute([
                        ':section_id' => $group_source['section_id'],
                        ':subject_id' => $group_source['subject_id'],
                        ':start_time' => $group_source['start_time'],
                        ':end_time' => $group_source['end_time'],
                        ':room' => $group_source['room_number'],
                    ]);
                    foreach ($group_stmt->fetchAll(PDO::FETCH_ASSOC) as $group_record) {
                        $group_day = $group_record['day_of_week'];
                        $group_id = (int) $group_record['id'];
                        $matching_group_by_day[$group_day][] = $group_id;
                        $excluded_schedule_ids[] = $group_id;
                    }
                }
            } elseif ($schedule_id > 0) {
                $excluded_schedule_ids[] = $schedule_id;
            }

            $schedule_exclusion = '';
            $exclusion_parameters = [];
            if ($excluded_schedule_ids) {
                $exclusion_placeholders = [];
                foreach (array_values(array_unique($excluded_schedule_ids)) as $index => $excluded_id) {
                    $placeholder = ':excluded_schedule_' . $index;
                    $exclusion_placeholders[] = $placeholder;
                    $exclusion_parameters[$placeholder] = $excluded_id;
                }
                $schedule_exclusion = 'AND sch.id NOT IN (' . implode(', ', $exclusion_placeholders) . ')';
            }

            $check_query = "
                SELECT sch.section_id, sch.room_number,
                    EXISTS (
                        SELECT 1
                        FROM sections scheduled_section
                        INNER JOIN subject_assignments scheduled_assignment
                            ON scheduled_assignment.section_id = scheduled_section.id
                            AND scheduled_assignment.academic_year = scheduled_section.academic_year
                        WHERE scheduled_section.id = sch.section_id
                            AND scheduled_assignment.subject_id = sch.subject_id
                            AND scheduled_assignment.faculty_id = :faculty_id_select
                            AND NOT EXISTS (
                                SELECT 1 FROM resource_archives ra
                                WHERE ra.resource_type = 'section' AND ra.resource_id = scheduled_section.id
                            )
                            AND NOT EXISTS (
                                SELECT 1 FROM resource_archives ra
                                WHERE ra.resource_type = 'strand' AND ra.resource_id = scheduled_section.strand_id
                            )
                            AND NOT EXISTS (
                                SELECT 1 FROM resource_archives ra
                                WHERE ra.resource_type = 'assignment' AND ra.resource_id = scheduled_assignment.id
                            )
                    ) AS faculty_conflict
                FROM schedules sch
                WHERE sch.day_of_week = :day
                    AND NOT EXISTS (
                        SELECT 1 FROM resource_archives ra
                        WHERE ra.resource_type = 'schedule' AND ra.resource_id = sch.id
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM resource_archives ra
                        WHERE ra.resource_type = 'section' AND ra.resource_id = sch.section_id
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM resource_archives ra
                        WHERE ra.resource_type = 'subject' AND ra.resource_id = sch.subject_id
                    )
                    AND NOT EXISTS (
                        SELECT 1
                        FROM sections archived_strand_section
                        INNER JOIN resource_archives strand_archive
                            ON strand_archive.resource_type = 'strand'
                            AND strand_archive.resource_id = archived_strand_section.strand_id
                        WHERE archived_strand_section.id = sch.section_id
                    )
                    AND NOT EXISTS (
                        SELECT 1
                        FROM subjects archived_strand_subject
                        INNER JOIN resource_archives strand_archive
                            ON strand_archive.resource_type = 'strand'
                            AND strand_archive.resource_id = archived_strand_subject.strand_id
                        WHERE archived_strand_subject.id = sch.subject_id
                    )
                    AND (
                        sch.section_id = :section_id
                        OR sch.room_number = :room
                        OR EXISTS (
                            SELECT 1
                            FROM sections scheduled_section
                            INNER JOIN subject_assignments scheduled_assignment
                                ON scheduled_assignment.section_id = scheduled_section.id
                                AND scheduled_assignment.academic_year = scheduled_section.academic_year
                            WHERE scheduled_section.id = sch.section_id
                                AND scheduled_assignment.subject_id = sch.subject_id
                                AND scheduled_assignment.faculty_id = :faculty_id_match
                                AND NOT EXISTS (
                                    SELECT 1 FROM resource_archives ra
                                    WHERE ra.resource_type = 'section' AND ra.resource_id = scheduled_section.id
                                )
                                AND NOT EXISTS (
                                    SELECT 1 FROM resource_archives ra
                                    WHERE ra.resource_type = 'strand' AND ra.resource_id = scheduled_section.strand_id
                                )
                                AND NOT EXISTS (
                                    SELECT 1 FROM resource_archives ra
                                    WHERE ra.resource_type = 'assignment' AND ra.resource_id = scheduled_assignment.id
                                )
                        )
                    )
                    {$schedule_exclusion}
                    AND sch.start_time < :end_time AND sch.end_time > :start_time
                LIMIT 1
            ";

            $check_stmt = $conn->prepare($check_query);
            $conflict = false;
            foreach ($days_to_schedule as $target_day) {
                $check_parameters = array_merge([
                    ':day' => $target_day,
                    ':section_id' => $section_id,
                    ':room' => $room,
                    ':end_time' => $end,
                    ':start_time' => $start,
                    ':faculty_id_select' => $faculty_id,
                    ':faculty_id_match' => $faculty_id,
                ], $exclusion_parameters);
                $check_stmt->execute($check_parameters);
                $conflict = $check_stmt->fetch(PDO::FETCH_ASSOC);
                if ($conflict) {
                    break;
                }
            }

            if ($message === "" && $conflict) {
                if ((int) $conflict['section_id'] === $section_id) {
                    $message = "section_conflict";
                } elseif (strcasecmp($conflict['room_number'], $room) === 0) {
                    $message = "room_conflict";
                } elseif ((int) $conflict['faculty_conflict'] === 1) {
                    $message = "faculty_conflict";
                }
            } elseif ($message === "") {
                try {
                    $conn->beginTransaction();

                    if ($repeat_selected_days) {
                        $update_schedule_stmt = $conn->prepare("
                            UPDATE schedules
                            SET section_id = :section_id, subject_id = :subject_id,
                                day_of_week = :day, start_time = :start_time,
                                end_time = :end_time, room_number = :room
                            WHERE id = :schedule_id
                              AND NOT EXISTS (
                                  SELECT 1 FROM resource_archives ra
                                  WHERE ra.resource_type = 'schedule' AND ra.resource_id = schedules.id
                              )
                        ");
                        $insert_schedule_stmt = $conn->prepare("
                            INSERT INTO schedules (section_id, subject_id, day_of_week, start_time, end_time, room_number)
                            VALUES (:section_id, :subject_id, :day, :start_time, :end_time, :room)
                        ");
                        $archive_schedule_stmt = $conn->prepare("
                            INSERT INTO resource_archives (resource_type, resource_id, archived_by)
                            VALUES ('schedule', ?, ?)
                        ");
                        $still_active_stmt = $conn->prepare("
                            SELECT id FROM schedules
                            WHERE id = ?
                              AND NOT EXISTS (
                                  SELECT 1 FROM resource_archives ra
                                  WHERE ra.resource_type = 'schedule' AND ra.resource_id = schedules.id
                              )
                            LIMIT 1
                        ");

                        foreach ($valid_days as $target_day) {
                            $matching_schedule_ids = $matching_group_by_day[$target_day] ?? [];
                            if ($matching_schedule_ids) {
                                if (in_array($target_day, $days_to_schedule, true)) {
                                    foreach ($matching_schedule_ids as $matching_schedule_id) {
                                        $update_schedule_stmt->execute([
                                            ':section_id' => $section_id,
                                            ':subject_id' => $subject_id,
                                            ':day' => $target_day,
                                            ':start_time' => $start,
                                            ':end_time' => $end,
                                            ':room' => $room,
                                            ':schedule_id' => $matching_schedule_id,
                                        ]);
                                        if ($update_schedule_stmt->rowCount() === 0) {
                                            $still_active_stmt->execute([$matching_schedule_id]);
                                            if (!$still_active_stmt->fetchColumn()) {
                                                throw new RuntimeException('A selected-day schedule is no longer available to update.');
                                            }
                                        }
                                    }
                                } else {
                                    foreach ($matching_schedule_ids as $matching_schedule_id) {
                                        $archive_schedule_stmt->execute([
                                            $matching_schedule_id,
                                            (int) $_SESSION['user_id'],
                                        ]);
                                    }
                                }
                            } elseif (in_array($target_day, $days_to_schedule, true)) {
                                $insert_schedule_stmt->execute([
                                    ':section_id' => $section_id,
                                    ':subject_id' => $subject_id,
                                    ':day' => $target_day,
                                    ':start_time' => $start,
                                    ':end_time' => $end,
                                    ':room' => $room,
                                ]);
                            }
                        }
                        $action = ($schedule_id > 0 ? 'Synchronized' : 'Created')
                            . " schedules for selected days (" . implode(', ', $days_to_schedule)
                            . ") for section {$section_id}, subject {$subject_id}.";
                        $message = $schedule_id > 0 ? 'schedule_updated' : 'success';
                    } elseif ($schedule_id > 0) {
                        $stmt = $conn->prepare("
                            UPDATE schedules
                            SET section_id = :section_id, subject_id = :subject_id,
                                day_of_week = :day, start_time = :start_time,
                                end_time = :end_time, room_number = :room
                            WHERE id = :schedule_id
                              AND NOT EXISTS (
                                  SELECT 1 FROM resource_archives ra
                                  WHERE ra.resource_type = 'schedule' AND ra.resource_id = schedules.id
                              )
                        ");
                        $stmt->execute([
                            ':section_id' => $section_id,
                            ':subject_id' => $subject_id,
                            ':day' => $day,
                            ':start_time' => $start,
                            ':end_time' => $end,
                            ':room' => $room,
                            ':schedule_id' => $schedule_id,
                        ]);
                        if ($stmt->rowCount() === 0) {
                            $still_active_stmt = $conn->prepare("
                                SELECT id FROM schedules
                                WHERE id = ?
                                  AND NOT EXISTS (
                                      SELECT 1 FROM resource_archives ra
                                      WHERE ra.resource_type = 'schedule' AND ra.resource_id = schedules.id
                                  )
                                LIMIT 1
                            ");
                            $still_active_stmt->execute([$schedule_id]);
                            if (!$still_active_stmt->fetchColumn()) {
                                throw new RuntimeException('The schedule is no longer available to update.');
                            }
                        }
                        $action = "Updated schedule {$schedule_id} for section {$section_id}, subject {$subject_id}.";
                        $message = 'schedule_updated';
                    } else {
                        $insert_query = "INSERT INTO schedules (section_id, subject_id, day_of_week, start_time, end_time, room_number) VALUES (:section_id, :subject_id, :day, :start_time, :end_time, :room)";
                        $stmt = $conn->prepare($insert_query);
                        $stmt->execute([
                            ':section_id' => $section_id,
                            ':subject_id' => $subject_id,
                            ':day' => $day,
                            ':start_time' => $start,
                            ':end_time' => $end,
                            ':room' => $room,
                        ]);
                        $schedule_id = (int)$conn->lastInsertId();
                        $action = "Created schedule {$schedule_id} for section {$section_id}, subject {$subject_id}.";
                        $message = 'success';
                    }

                    $logStmt = $conn->prepare("
                        INSERT INTO activity_logs (user_id, action, affected_table, ip_address)
                        VALUES (:user_id, :action, 'schedules', :ip_address)
                    ");
                    $logStmt->execute([
                        'user_id'    => (int)$_SESSION['user_id'],
                        'action'     => $action,
                        'ip_address' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
                    ]);

                    $conn->commit();
                } catch (Exception $e) {
                    if ($conn->inTransaction()) {
                        $conn->rollBack();
                    }
                    error_log("Schedule save failed: " . $e->getMessage());
                    $message = "save_failed";
                }
            }
        }
    }
}

// 4. Data for Stats & Select Inputs
$activeSchedulesFilter = "
    NOT EXISTS (
        SELECT 1 FROM resource_archives ra
        WHERE ra.resource_type = 'schedule' AND ra.resource_id = schedules.id
    )
    AND EXISTS (
        SELECT 1
        FROM sections active_section
        WHERE active_section.id = schedules.section_id
            AND NOT EXISTS (
                SELECT 1 FROM resource_archives ra
                WHERE ra.resource_type = 'section' AND ra.resource_id = active_section.id
            )
            AND NOT EXISTS (
                SELECT 1 FROM resource_archives ra
                WHERE ra.resource_type = 'strand' AND ra.resource_id = active_section.strand_id
            )
    )
    AND EXISTS (
        SELECT 1
        FROM subjects active_subject
        WHERE active_subject.id = schedules.subject_id
            AND NOT EXISTS (
                SELECT 1 FROM resource_archives ra
                WHERE ra.resource_type = 'subject' AND ra.resource_id = active_subject.id
            )
            AND NOT EXISTS (
                SELECT 1 FROM resource_archives ra
                WHERE ra.resource_type = 'strand' AND ra.resource_id = active_subject.strand_id
            )
    )
    AND EXISTS (
        SELECT 1
        FROM subject_assignments active_assignment
        WHERE active_assignment.section_id = schedules.section_id
            AND active_assignment.subject_id = schedules.subject_id
            AND NOT EXISTS (
                SELECT 1 FROM resource_archives ra
                WHERE ra.resource_type = 'assignment' AND ra.resource_id = active_assignment.id
            )
    )";
$total_classes = (int) $conn->query("SELECT COUNT(*) FROM schedules WHERE {$activeSchedulesFilter}")->fetchColumn();
$total_rooms   = (int) $conn->query("SELECT COUNT(DISTINCT room_number) FROM schedules WHERE {$activeSchedulesFilter}")->fetchColumn();
$sections = $conn->query("
    SELECT s.id, s.section_name
    FROM sections s
    WHERE NOT EXISTS (
        SELECT 1 FROM resource_archives ra
        WHERE ra.resource_type = 'section' AND ra.resource_id = s.id
    )
    AND (
        s.strand_id IS NULL OR NOT EXISTS (
            SELECT 1 FROM resource_archives ra
            WHERE ra.resource_type = 'strand' AND ra.resource_id = s.strand_id
        )
    )
    ORDER BY s.section_name
")->fetchAll(PDO::FETCH_ASSOC);

// 5. Fetch Table Data with Filters
$filter_section = isset($_GET['filter_section']) ? (int) $_GET['filter_section'] : null;
$sched_query = "SELECT sch.*, s.section_name, sub.subject_name, sub.subject_code 
                FROM schedules sch 
                JOIN sections s ON sch.section_id = s.id 
                JOIN subjects sub ON sch.subject_id = sub.id
                WHERE NOT EXISTS (
                    SELECT 1 FROM resource_archives ra
                    WHERE ra.resource_type = 'schedule' AND ra.resource_id = sch.id
                )
                AND NOT EXISTS (
                    SELECT 1 FROM resource_archives ra
                    WHERE ra.resource_type = 'section' AND ra.resource_id = s.id
                )
                AND NOT EXISTS (
                    SELECT 1 FROM resource_archives ra
                    WHERE ra.resource_type = 'strand' AND ra.resource_id = s.strand_id
                )
                AND NOT EXISTS (
                    SELECT 1 FROM resource_archives ra
                    WHERE ra.resource_type = 'subject' AND ra.resource_id = sub.id
                )
                AND NOT EXISTS (
                    SELECT 1 FROM resource_archives ra
                    WHERE ra.resource_type = 'strand' AND ra.resource_id = s.strand_id
                )
                AND NOT EXISTS (
                    SELECT 1 FROM resource_archives ra
                    WHERE ra.resource_type = 'strand' AND ra.resource_id = sub.strand_id
                )
                AND (
                    sub.strand_id IS NULL OR NOT EXISTS (
                        SELECT 1 FROM resource_archives ra
                        WHERE ra.resource_type = 'strand' AND ra.resource_id = sub.strand_id
                    )
                )
                AND EXISTS (
                    SELECT 1
                    FROM subject_assignments sa
                    WHERE sa.section_id = sch.section_id
                        AND sa.subject_id = sch.subject_id
                        AND NOT EXISTS (
                            SELECT 1 FROM resource_archives ra
                            WHERE ra.resource_type = 'assignment' AND ra.resource_id = sa.id
                        )
                )";
$params = [];
if ($filter_section > 0) {
    $sched_query .= " AND sch.section_id = :section_id";
    $params[':section_id'] = $filter_section;
}
$sched_query .= " ORDER BY FIELD(day_of_week, 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'), start_time ASC";
$sched_stmt = $conn->prepare($sched_query);
$sched_stmt->execute($params);
$schedules = $sched_stmt->fetchAll(PDO::FETCH_ASSOC);
$matching_schedule_groups = [];
foreach ($schedules as $schedule_row) {
    if (!in_array($schedule_row['day_of_week'], $schedule_days, true)) {
        continue;
    }

    $group_key = implode('|', [
        (int) $schedule_row['section_id'],
        (int) $schedule_row['subject_id'],
        substr($schedule_row['start_time'], 0, 5),
        substr($schedule_row['end_time'], 0, 5),
        strtolower(trim((string) ($schedule_row['room_number'] ?? ''))),
    ]);
    $matching_schedule_groups[$group_key][$schedule_row['day_of_week']][] = (int) $schedule_row['id'];
}
$selected_days_by_schedule_id = [];
foreach ($matching_schedule_groups as $matching_schedule_group) {
    $matching_days = [];
    foreach ($schedule_days as $schedule_day) {
        if (!empty($matching_schedule_group[$schedule_day])) {
            $matching_days[] = $schedule_day;
        }
    }
    if (count($matching_days) > 1) {
        foreach ($matching_days as $matching_day) {
            foreach ($matching_schedule_group[$matching_day] as $schedule_id) {
                $selected_days_by_schedule_id[$schedule_id] = $matching_days;
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Schedules | STRAND-SYNC</title>
    <link rel="stylesheet" href="../../assets/css/dashboard.css">
    <style>
        /* Layered Sidebar Fixes */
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

        main.content { 
            flex-grow: 1;
            margin-left: 260px;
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

        .mobile-toggle {
            transition: opacity 0.2s ease, visibility 0.2s ease;
            z-index: 999;
        }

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

       @media (max-width: 1024px) {
            html,
            body {
                height: auto;
                min-height: 100%;
                overflow-x: hidden;
                overflow-y: auto;
            }

            .dashboard-wrapper {
                display: flex;
                flex-direction: column;
                width: 100%;
                height: auto;
                min-height: 100vh;
                overflow: visible;
            }

            main.content {
                margin-left: 0 !important;
                width: 100%;
                height: auto;
                min-height: 100vh;
                overflow: visible;
                padding: 15px;
                box-sizing: border-box;
            }

            .admin-layout {
                grid-template-columns: 1fr;
                width: 100%;
            }

            .table-container {
                width: 100%;
                max-height: none;
                height: auto;
                overflow-x: auto;
                overflow-y: visible;
                box-sizing: border-box;
            }

            #sidebar.active .sidebar-close {
                display: block;
            }
        }

        #sidebar:not(.active) ~ main.content { 
            margin-left: 0; 
            width: 100%; 
        }
        .admin-layout { 
            display: grid; 
            grid-template-columns: 350px 1fr; 
            gap: 25px; margin-top: 20px; 
            align-items: start; 
        }
        @media (max-width: 1100px) { 
            .admin-layout { grid-template-columns: 1fr; } 
        }
        .content-header h1 { 
            margin: 0; 
            font-size: 1.70rem; 
            color: #111827; 
        }

        .card { 
            background: white; 
            padding: 25px; 
            border-radius: 12px; 
            border: 1px solid #e5e7eb; 
            box-shadow: 0 2px 4px rgba(0,0,0,0.05); 
        }
        .form-group { 
            margin-bottom: 15px; 
        }
        .form-group label { 
            display: block; 
            margin-bottom: 6px; 
            font-weight: 600; 
            font-size: 0.85rem; 
            color: #475569; 
        }
        .form-group select, .form-group input { 
            width: 100%; 
            padding: 10px; 
            border: 1px solid #e2e8f0; 
            border-radius: 8px; 
            font-family: inherit; 
        }
        .schedule-time-panel {
            margin-bottom: 15px;
            padding: 15px;
            border: 1px solid #dbeafe;
            border-radius: 12px;
            background: linear-gradient(135deg, #f8fbff, #eff6ff);
        }
        .schedule-time-heading {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 10px;
            margin-bottom: 14px;
        }
        .schedule-time-heading h4 {
            margin: 0;
            color: #1e3a8a;
            font-size: 0.95rem;
        }
        .schedule-time-heading p {
            margin: 4px 0 0;
            color: #64748b;
            font-size: 0.75rem;
            line-height: 1.4;
        }
        .schedule-time-window {
            flex: 0 0 auto;
            padding: 5px 8px;
            border-radius: 999px;
            background: #dbeafe;
            color: #1d4ed8;
            font-size: 0.7rem;
            font-weight: 700;
        }
        .schedule-time-fields {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
        }
        .schedule-time-field label {
            display: block;
            margin-bottom: 6px;
            color: #475569;
            font-size: 0.7rem;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-transform: uppercase;
        }
        .schedule-day-selection {
            margin: -4px 0 15px;
        }
        .schedule-day-selection-toggle {
            display: flex;
            align-items: center;
            gap: 8px;
            margin: 0;
            color: #334155;
            font-size: 0.85rem;
            font-weight: 600;
            cursor: pointer;
        }
        .schedule-day-selection-toggle input {
            width: 16px;
            height: 16px;
            margin: 0;
            accent-color: #2563eb;
        }
        .schedule-day-selection > small {
            display: block;
            margin: 5px 0 0 24px;
            color: #64748b;
            font-size: 0.72rem;
            line-height: 1.4;
        }
        .schedule-selected-days {
            margin: 12px 0 0 24px;
        }
        .schedule-selected-days[hidden] {
            display: none;
        }
        .schedule-selected-days-title {
            display: block;
            margin-bottom: 7px;
            color: #475569;
            font-size: 0.75rem;
        }
        .schedule-day-options {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 7px;
        }
        .schedule-day-option {
            display: flex;
            align-items: center;
            gap: 5px;
            min-width: 0;
            padding: 7px 6px;
            border: 1px solid #e2e8f0;
            border-radius: 7px;
            background: #fff;
            color: #334155;
            font-size: 0.72rem;
            cursor: pointer;
        }
        .schedule-day-option input {
            flex: 0 0 auto;
            width: 14px;
            height: 14px;
            margin: 0;
            accent-color: #2563eb;
        }
        .schedule-days-error {
            min-height: 16px;
            margin-top: 5px;
            color: #b91c1c;
            font-size: 0.72rem;
        }
        .schedule-time-trigger {
            display: flex;
            align-items: center;
            justify-content: space-between;
            width: 100%;
            min-height: 46px;
            padding: 9px 11px;
            border: 1px solid #cbd5e1;
            border-radius: 9px;
            background: #fff;
            color: #0f172a;
            font: inherit;
            text-align: left;
            cursor: pointer;
            transition: border-color 0.2s, box-shadow 0.2s;
        }
        .schedule-time-trigger:hover,
        .schedule-time-trigger:focus-visible {
            border-color: #7c3aed;
            outline: none;
            box-shadow: 0 0 0 3px rgba(124, 58, 237, 0.14);
        }
        .schedule-time-value {
            color: #0f172a;
            font-size: 1rem;
            font-weight: 700;
        }
        .schedule-time-value.is-empty {
            color: #94a3b8;
            font-weight: 500;
        }
        .schedule-time-trigger svg {
            flex: 0 0 auto;
            color: #64748b;
        }
        .schedule-time-field small {
            display: block;
            margin-top: 5px;
            color: #64748b;
            font-size: 0.7rem;
        }
        @media (min-width: 1101px) {
            .schedule-time-fields {
                grid-template-columns: minmax(0, 1fr);
            }
        }
        body.schedule-time-dialog-open {
            overflow: hidden;
        }
        .schedule-time-dialog-backdrop {
            position: fixed;
            inset: 0;
            z-index: 12000;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 16px;
            background: rgba(15, 23, 42, 0.18);
        }
        .schedule-time-dialog-backdrop[hidden] {
            display: none;
        }
        .schedule-time-dialog {
            width: min(440px, 100%);
            padding: 28px 28px 18px;
            border-radius: 8px;
            background: #fff;
            box-shadow: 0 18px 55px rgba(15, 23, 42, 0.22);
        }
        .schedule-time-dialog h2 {
            margin: 0 0 26px;
            color: #4b5563;
            font-size: 1.15rem;
            font-weight: 700;
            letter-spacing: 0.08em;
        }
        .schedule-time-entry {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 18px minmax(0, 1fr) 76px;
            align-items: start;
            gap: 9px;
        }
        .schedule-time-entry input {
            box-sizing: border-box;
            width: 100%;
            height: 92px;
            padding: 5px;
            border: 2px solid #e5e7eb;
            border-radius: 8px;
            background: #e5e5e5;
            color: #111827;
            font: inherit;
            font-size: clamp(2.5rem, 10vw, 4.5rem);
            line-height: 1;
            text-align: center;
        }
        .schedule-time-entry input:focus {
            border-color: #6d28d9;
            outline: none;
            background: #fff;
            box-shadow: 0 0 0 2px rgba(109, 40, 217, 0.12);
        }
        .schedule-time-entry input::placeholder {
            color: #9ca3af;
            opacity: 1;
        }
        .schedule-time-part label {
            display: block;
            margin-top: 7px;
            color: #6b7280;
            font-size: 0.9rem;
        }
        .schedule-time-dialog-separator {
            padding-top: 25px;
            color: #111827;
            font-size: 2.5rem;
            font-weight: 700;
            line-height: 1;
            text-align: center;
        }
        .schedule-time-period {
            overflow: hidden;
            border: 2px solid #d1d5db;
            border-radius: 8px;
        }
        .schedule-time-period button {
            display: block;
            width: 100%;
            height: 44px;
            border: 0;
            background: #fff;
            color: #4b5563;
            font: inherit;
            font-size: 1rem;
            cursor: pointer;
        }
        .schedule-time-period button + button {
            border-top: 1px solid #d1d5db;
        }
        .schedule-time-period button[aria-pressed="true"] {
            background: #f3e8ff;
            color: #6d28d9;
            font-weight: 700;
        }
        .schedule-time-error {
            min-height: 20px;
            margin: 10px 0 0;
            color: #b91c1c;
            font-size: 0.8rem;
        }
        .schedule-time-dialog-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-top: 12px;
        }
        .schedule-time-dialog-clock {
            color: #4b5563;
        }
        .schedule-time-dialog-actions {
            display: flex;
            gap: 16px;
        }
        .schedule-time-dialog-actions button {
            padding: 8px 4px;
            border: 0;
            background: transparent;
            color: #6d28d9;
            font: inherit;
            font-size: 0.95rem;
            font-weight: 700;
            cursor: pointer;
        }
        .schedule-time-dialog-actions button:hover {
            color: #4c1d95;
        }
        @media (max-width: 380px) {
            .schedule-time-dialog {
                padding: 22px 16px 14px;
            }
            .schedule-time-entry {
                grid-template-columns: minmax(0, 1fr) 12px minmax(0, 1fr) 62px;
                gap: 5px;
            }
            .schedule-time-entry input {
                height: 76px;
                font-size: 2.5rem;
            }
            .schedule-time-period button {
                height: 36px;
            }
        }
        
        .btn-primary { 
            background: #2563eb; 
            color: white; 
            border: none; 
            padding: 12px; 
            width: 100%; 
            border-radius: 8px; 
            font-weight: 700; 
            cursor: pointer; 
            transition: 0.2s; 
        }
        .btn-primary:hover { 
            background: #1d4ed8; 
        }
        
        .status-msg { 
            padding: 12px; 
            border-radius: 8px; 
            margin-bottom: 15px; 
            font-size: 0.85rem; 
            font-weight: 600; 
        }
        .msg-success { 
            background: #f0fdf4; 
            color: #16a34a; 
            border: 1px solid #bbf7d0; 
        }
        .msg-conflict { 
            background: #fef2f2; 
            color: #dc2626; 
            border: 1px solid #fecaca; 
        }
        
        .schedule-table { width: 100%; min-width: 720px; table-layout: fixed; border-collapse: collapse; font-size: 0.85rem; }
        .schedule-table th,
        .schedule-table td { padding: 10px; text-align: left; vertical-align: middle; overflow-wrap: anywhere; }
        .schedule-table th:last-child,
        .schedule-table td:last-child { text-align: center; }
        .schedule-actions { display: flex; justify-content: center; align-items: center; gap: 8px; }
        .schedule-actions form { display: inline-flex; margin: 0; }
        .schedule-action-btn {
            display: inline-flex; justify-content: center; align-items: center;
            min-width: 68px; padding: 6px 10px; border: 1px solid transparent;
            border-radius: 6px;
            font: inherit; font-size: 0.78rem; font-weight: 700; line-height: 1.2;
            text-decoration: none; cursor: pointer; transition: background-color 0.2s, border-color 0.2s;
        }
        .schedule-action-edit { color: #1d4ed8; background: #eff6ff; border-color: #bfdbfe; }
        .schedule-action-edit:hover { background: #dbeafe; }
        .schedule-action-archive { color: #b91c1c; background: #fef2f2; border-color: #fecaca; }
        .schedule-action-archive:hover { background: #fee2e2; }
        .table-header-flex { 
            display: flex; 
            justify-content: space-between; 
            align-items: center; 
            margin-bottom: 15px; 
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
                <li><a href="curriculum_guide.php">Manage Subjects</a></li>
                <li><a href="manage_sections.php">Manage Sections</a></li>
                <li><a href="manage_assignments.php">Teaching Assignments</a></li>
                <li><a href="admin_schedule.php" class="active">Manage Schedules</a></li>
                <li><a href="manage_users.php">Manage Users</a></li>
                <li><a href="admin_master_list.php">Master List</a></li>
                <li><a href="admin_logs.php">Activity Logs</a></li>
                <li><a href="admin_archive.php">Graduate Archive</a></li>
                <li><a href="../../manifest/logout.php" class="logout">Logout</a></li>
            </ul>
        </nav>

        <main class="content">
            <header class="content-header">
                <h1>Schedule Management</h1>
                <p>Assign subjects to sections and rooms while avoiding conflicts.</p>
            </header>

            <div class="stats-grid">
                <div class="stat-card">
                    <div class="stat-icon" style="background:#eff6ff; color:#3b82f6;">📅</div>
                    <div class="stat-info"><h3>Total Classes</h3><div class="number"><?= htmlspecialchars((string) $total_classes); ?></div></div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon" style="background:#fef2f2; color:#ef4444;">🏫</div>
                    <div class="stat-info"><h3>Active Rooms</h3><div class="number"><?= htmlspecialchars((string) $total_rooms); ?></div></div>
                </div>
            </div>

            <div class="admin-layout">
                <div class="card">
                    <h3 id="scheduleFormTitle">Add New Entry</h3>
                    <?php if($message == "success"): ?><div class="status-msg msg-success">✔ Schedule saved successfully!</div><?php endif; ?>
                    <?php if($message == "schedule_updated"): ?><div class="status-msg msg-success">✔ Schedule updated successfully!</div><?php endif; ?>
                    <?php if($message == "invalid_request"): ?><div class="status-msg msg-conflict">⚠ The request could not be verified. Please refresh the page and try again.</div><?php endif; ?>
                    <?php if($message == "invalid_schedule"): ?><div class="status-msg msg-conflict">⚠ This schedule is no longer available to edit.</div><?php endif; ?>
                    <?php if($message == "section_conflict"): ?><div class="status-msg msg-conflict">⚠ Section is already busy during this time!</div><?php endif; ?>
                    <?php if($message == "room_conflict"): ?><div class="status-msg msg-conflict">⚠ Room is already occupied by another class!</div><?php endif; ?>
                    <?php if($message == "faculty_conflict"): ?><div class="status-msg msg-conflict">⚠ The assigned teacher already has a class during this time!</div><?php endif; ?>
                    <?php if($message == "invalid_subject"): ?><div class="status-msg msg-conflict">⚠ Assign this subject to the selected section for its academic year before scheduling it.</div><?php endif; ?>
                    <?php if($message == "invalid_time"): ?><div class="status-msg msg-conflict">⚠ Schedule times must be between 6:00 AM and 5:00 PM, and end time must be later than start time.</div><?php endif; ?>
                    <?php if($message == "invalid_day"): ?><div class="status-msg msg-conflict">⚠ Select a valid day for the schedule.</div><?php endif; ?>
                    <?php if($message == "invalid_room"): ?><div class="status-msg msg-conflict">⚠ Room number must be 50 characters or fewer.</div><?php endif; ?>
                    <?php if($message == "missing_fields"): ?><div class="status-msg msg-conflict">⚠ Complete all required schedule fields.</div><?php endif; ?>
                    <?php if($message == "save_failed"): ?><div class="status-msg msg-conflict">⚠ The schedule could not be saved. Please try again.</div><?php endif; ?>
                    <?php if(($_GET['msg'] ?? '') === 'archived'): ?><div class="status-msg msg-success">✔ Schedule archived and sent to the super admin for review.</div><?php endif; ?>
                    
                    <form
                        id="scheduleForm"
                        method="POST"
                        data-confirm-title="Confirm Schedule"
                        data-confirm-label="Add Schedule"
                        data-confirm-message="Add this schedule?"
                    >
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="schedule_id" id="scheduleId" value="">
                        <div class="form-group">
                            <label>Section</label>
                            <select name="section_id" id="sectionSelect" onchange="fetchSubjects(this.value)" required>
                                <option value="">Select Section</option>
                                <?php foreach ($sections as $s): ?>
                                    <option value="<?= $s['id']; ?>"><?= htmlspecialchars($s['section_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Subject</label>
                            <select name="subject_id" id="subjectSelect" required disabled>
                                <option value="">Select a section first</option>
                            </select>
                        </div>
                        <div class="form-group" id="scheduleSingleDayField">
                            <label>Day of Week</label>
                            <select name="day_of_week" id="scheduleDay" required>
                                <option value="Monday">Monday</option>
                                <option value="Tuesday">Tuesday</option>
                                <option value="Wednesday">Wednesday</option>
                                <option value="Thursday">Thursday</option>
                                <option value="Friday">Friday</option>
                                <option value="Saturday">Saturday</option>
                            </select>
                        </div>
                        <div class="schedule-day-selection">
                            <label for="repeatSelectedDays" class="schedule-day-selection-toggle">
                                <input type="checkbox" name="repeat_selected_days" id="repeatSelectedDays" value="1">
                                <span>Repeat on selected days</span>
                            </label>
                            <small>Choose any days Monday–Saturday. When editing, unchecked occurrences are archived.</small>
                            <div class="schedule-selected-days" id="scheduleSelectedDaysPanel" hidden>
                                <strong class="schedule-selected-days-title">Choose days</strong>
                                <div class="schedule-day-options">
                                    <?php foreach ($schedule_days as $schedule_day): ?>
                                        <label class="schedule-day-option">
                                            <input type="checkbox" name="schedule_days[]" value="<?= htmlspecialchars($schedule_day, ENT_QUOTES, 'UTF-8') ?>">
                                            <span><?= htmlspecialchars(substr($schedule_day, 0, 3), ENT_QUOTES, 'UTF-8') ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                <div class="schedule-days-error" id="scheduleDaysError" aria-live="polite"></div>
                            </div>
                        </div>
                        <div class="schedule-time-panel">
                            <div class="schedule-time-heading">
                                <div>
                                    <h4>Class time</h4>
                                    <p>Choose when this class begins and ends.</p>
                                </div>
                                <span class="schedule-time-window">6:00 AM–5:00 PM</span>
                            </div>
                            <div class="schedule-time-fields">
                                <div class="schedule-time-field">
                                    <label for="scheduleStartTrigger">Starts</label>
                                    <input type="hidden" name="start_time" id="scheduleStart">
                                    <button type="button" class="schedule-time-trigger" id="scheduleStartTrigger" data-time-trigger="scheduleStart" aria-haspopup="dialog" aria-controls="scheduleTimeDialog">
                                        <span class="schedule-time-value is-empty" id="scheduleStartDisplay">Choose time</span>
                                        <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                            <circle cx="12" cy="12" r="9"></circle><path d="M12 7v5l3 2"></path>
                                        </svg>
                                    </button>
                                    <small>Class begins</small>
                                </div>
                                <div class="schedule-time-field">
                                    <label for="scheduleEndTrigger">Ends</label>
                                    <input type="hidden" name="end_time" id="scheduleEnd">
                                    <button type="button" class="schedule-time-trigger" id="scheduleEndTrigger" data-time-trigger="scheduleEnd" aria-haspopup="dialog" aria-controls="scheduleTimeDialog">
                                        <span class="schedule-time-value is-empty" id="scheduleEndDisplay">Choose time</span>
                                        <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                            <circle cx="12" cy="12" r="9"></circle><path d="M12 7v5l3 2"></path>
                                        </svg>
                                    </button>
                                    <small>Class finishes</small>
                                </div>
                            </div>
                        </div>
                        <div class="form-group"><label>Room Number</label><input type="text" name="room_number" id="scheduleRoom" placeholder="e.g., Room 301" required></div>
                        <button type="submit" name="add_schedule" id="scheduleSubmit" class="btn-primary">Save Schedule</button>
                        <button type="button" id="cancelScheduleEdit" class="btn-primary" style="display: none; margin-top: 8px; background: #64748b;">Cancel Edit</button>
                    </form>
                </div>

                <div class="table-container">
                    <div class="table-header-flex">
                        <h2>Timetable Overview</h2>
                        <form method="GET">
                            <select name="filter_section" onchange="this.form.submit()" style="padding:8px; border-radius:6px; border:1px solid #ddd;">
                                <option value="">All Sections</option>
                                <?php foreach ($sections as $s): ?>
                                    <option value="<?= $s['id']; ?>" <?= ($filter_section == (int) $s['id']) ? 'selected' : ''; ?>><?= htmlspecialchars($s['section_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                    </div>
                    <table class="schedule-table">
                        <colgroup>
                            <col style="width: 15%;">
                            <col style="width: 13%;">
                            <col style="width: 26%;">
                            <col style="width: 20%;">
                            <col style="width: 12%;">
                            <col style="width: 14%;">
                        </colgroup>
                        <thead>
                            <tr style="border-bottom: 2px solid #e2e8f0; text-align: left; background: #f8fafc;">
                                <th>Section</th><th>Day</th><th>Subject</th><th>Time</th><th>Room</th><th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($schedules)): ?>
                                <?php foreach ($schedules as $row): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($row['section_name']); ?></strong></td>
                                    <td><?= htmlspecialchars($row['day_of_week']); ?></td>
                                    <td><?= htmlspecialchars($row['subject_name']); ?></td>
                                    <td><?= date("g:i A", strtotime($row['start_time'])); ?> - <?= date("g:i A", strtotime($row['end_time'])); ?></td>
                                    <td><span style="background:#f1f5f9; padding:4px 8px; border-radius:4px;"><?= htmlspecialchars($row['room_number']); ?></span></td>
                                    <td>
                                        <div class="schedule-actions">
                                            <button
                                                type="button"
                                                class="schedule-action-btn schedule-action-edit"
                                                data-edit-schedule
                                                data-schedule-id="<?= (int) $row['id'] ?>"
                                                data-section-id="<?= (int) $row['section_id'] ?>"
                                                data-subject-id="<?= (int) $row['subject_id'] ?>"
                                                data-day="<?= htmlspecialchars($row['day_of_week'], ENT_QUOTES, 'UTF-8') ?>"
                                                data-selected-days="<?= htmlspecialchars(implode(',', $selected_days_by_schedule_id[(int) $row['id']] ?? []), ENT_QUOTES, 'UTF-8') ?>"
                                                data-start="<?= htmlspecialchars(date('H:i', strtotime($row['start_time'])), ENT_QUOTES, 'UTF-8') ?>"
                                                data-end="<?= htmlspecialchars(date('H:i', strtotime($row['end_time'])), ENT_QUOTES, 'UTF-8') ?>"
                                                data-room="<?= htmlspecialchars($row['room_number'], ENT_QUOTES, 'UTF-8') ?>"
                                            >Edit</button>
                                            <form method="POST" action="archive_resource.php" data-confirm-title="Confirm Archive" data-confirm-label="Archive" data-confirm-variant="danger" data-confirm-message="Archive this schedule? The super admin can restore or permanently delete it.">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                                                <input type="hidden" name="resource_type" value="schedule">
                                                <input type="hidden" name="resource_id" value="<?= (int) $row['id'] ?>">
                                                <input type="hidden" name="filter_section" value="<?= (int) $filter_section ?>">
                                                <button type="submit" class="schedule-action-btn schedule-action-archive">Archive</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr><td colspan="6" style="text-align:center; padding:20px; color:#64748b;">No schedules found.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
    </div>

    <div class="schedule-time-dialog-backdrop" id="scheduleTimeDialogBackdrop" hidden>
        <section class="schedule-time-dialog" id="scheduleTimeDialog" role="dialog" aria-modal="true" aria-labelledby="scheduleTimeDialogTitle" tabindex="-1">
            <h2 id="scheduleTimeDialogTitle">ENTER TIME</h2>
            <div class="schedule-time-entry">
                <div class="schedule-time-part">
                    <input type="text" id="scheduleTimeHour" inputmode="numeric" pattern="[0-9]*" maxlength="2" placeholder="--" aria-label="Hour" autocomplete="off">
                    <label for="scheduleTimeHour">Hour</label>
                </div>
                <span class="schedule-time-dialog-separator" aria-hidden="true">:</span>
                <div class="schedule-time-part">
                    <input type="text" id="scheduleTimeMinute" inputmode="numeric" pattern="[0-9]*" maxlength="2" placeholder="00" aria-label="Minute" autocomplete="off">
                    <label for="scheduleTimeMinute">Minute</label>
                </div>
                <div class="schedule-time-period" role="group" aria-label="AM or PM">
                    <button type="button" data-time-period="AM" aria-pressed="true">AM</button>
                    <button type="button" data-time-period="PM" aria-pressed="false">PM</button>
                </div>
            </div>
            <p class="schedule-time-error" id="scheduleTimeError" role="alert"></p>
            <div class="schedule-time-dialog-footer">
                <svg class="schedule-time-dialog-clock" aria-hidden="true" width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                    <circle cx="12" cy="12" r="9"></circle><path d="M12 7v5l3 2"></path>
                </svg>
                <div class="schedule-time-dialog-actions">
                    <button type="button" id="scheduleTimeCancel">CANCEL</button>
                    <button type="button" id="scheduleTimeConfirm">OK</button>
                </div>
            </div>
        </section>
    </div>

    <script src="../../assets/js/admin-form-confirmation.js"></script>
    <script>
        function toggleSidebar() { document.getElementById('sidebar').classList.toggle('active'); }

        const scheduleForm = document.getElementById('scheduleForm');
        const scheduleTitle = document.getElementById('scheduleFormTitle');
        const scheduleSubmit = document.getElementById('scheduleSubmit');
        const cancelScheduleEdit = document.getElementById('cancelScheduleEdit');
        const sectionSelect = document.getElementById('sectionSelect');
        const subjectSelect = document.getElementById('subjectSelect');
        const repeatSelectedDays = document.getElementById('repeatSelectedDays');
        const scheduleSingleDayField = document.getElementById('scheduleSingleDayField');
        const scheduleDaySelect = document.getElementById('scheduleDay');
        const scheduleSelectedDaysPanel = document.getElementById('scheduleSelectedDaysPanel');
        const scheduleDaysError = document.getElementById('scheduleDaysError');
        const scheduleDayCheckboxes = Array.from(document.querySelectorAll('[name="schedule_days[]"]'));
        const scheduleTimeDialogBackdrop = document.getElementById('scheduleTimeDialogBackdrop');
        const scheduleTimeHour = document.getElementById('scheduleTimeHour');
        const scheduleTimeMinute = document.getElementById('scheduleTimeMinute');
        const scheduleTimeError = document.getElementById('scheduleTimeError');
        let activeScheduleTimePrefix = '';
        let selectedScheduleTimePeriod = 'AM';

        function updateScheduleConfirmationMessage() {
            const isEditing = document.getElementById('scheduleId').value !== '';
            if (repeatSelectedDays.checked) {
                scheduleForm.dataset.confirmMessage = `${isEditing ? 'Save' : 'Add'} this schedule on the selected days?`;
            } else {
                scheduleForm.dataset.confirmMessage = isEditing
                    ? 'Save changes to this schedule?'
                    : 'Add this schedule?';
            }
        }

        function updateScheduleDaySelectionMode() {
            const useSelectedDays = repeatSelectedDays.checked;
            scheduleSingleDayField.hidden = useSelectedDays;
            scheduleDaySelect.disabled = useSelectedDays;
            scheduleSelectedDaysPanel.hidden = !useSelectedDays;
            if (!useSelectedDays) {
                scheduleDaysError.textContent = '';
            }
        }

        repeatSelectedDays.addEventListener('change', () => {
            updateScheduleDaySelectionMode();
            updateScheduleConfirmationMessage();
        });
        scheduleDayCheckboxes.forEach(checkbox => {
            checkbox.addEventListener('change', () => {
                scheduleDaysError.textContent = '';
            });
        });

        function setScheduleTimePicker(prefix, time) {
            const [hour24Text, minute] = time.split(':');
            const hour24 = Number(hour24Text);
            const hour12 = hour24 % 12 || 12;
            document.getElementById(prefix).value = time;
            const display = document.getElementById(`${prefix}Display`);
            display.textContent = `${String(hour12).padStart(2, '0')}:${minute} ${hour24 < 12 ? 'AM' : 'PM'}`;
            display.classList.remove('is-empty');
        }

        function resetScheduleTimePicker(prefix) {
            document.getElementById(prefix).value = '';
            const display = document.getElementById(`${prefix}Display`);
            display.textContent = 'Choose time';
            display.classList.add('is-empty');
        }

        function setScheduleTimePeriod(period) {
            selectedScheduleTimePeriod = period;
            document.querySelectorAll('[data-time-period]').forEach(button => {
                button.setAttribute('aria-pressed', String(button.dataset.timePeriod === period));
            });
        }

        function openScheduleTimeDialog(prefix) {
            activeScheduleTimePrefix = prefix;
            const currentTime = document.getElementById(prefix).value;
            if (currentTime) {
                const [hour24Text, minute] = currentTime.split(':');
                const hour24 = Number(hour24Text);
                scheduleTimeHour.value = String(hour24 % 12 || 12).padStart(2, '0');
                scheduleTimeMinute.value = minute;
                setScheduleTimePeriod(hour24 < 12 ? 'AM' : 'PM');
            } else {
                scheduleTimeHour.value = '';
                scheduleTimeMinute.value = '00';
                setScheduleTimePeriod('AM');
            }
            scheduleTimeError.textContent = '';
            scheduleTimeDialogBackdrop.hidden = false;
            document.body.classList.add('schedule-time-dialog-open');
            scheduleTimeHour.focus();
        }

        function closeScheduleTimeDialog() {
            const previousPrefix = activeScheduleTimePrefix;
            scheduleTimeDialogBackdrop.hidden = true;
            document.body.classList.remove('schedule-time-dialog-open');
            activeScheduleTimePrefix = '';
            if (previousPrefix) {
                document.getElementById(`${previousPrefix}Trigger`).focus();
            }
        }

        function confirmScheduleTimeDialog() {
            const hourText = scheduleTimeHour.value.trim();
            const minuteText = scheduleTimeMinute.value.trim();
            if (!/^\d{1,2}$/.test(hourText) || !/^\d{1,2}$/.test(minuteText)) {
                scheduleTimeError.textContent = 'Enter a valid hour and minute.';
                return;
            }

            const hour = Number(hourText);
            const minute = Number(minuteText);
            if (hour < 1 || hour > 12 || minute < 0 || minute > 59) {
                scheduleTimeError.textContent = 'Enter an hour from 1 to 12 and a minute from 00 to 59.';
                return;
            }

            const hour24 = (hour % 12) + (selectedScheduleTimePeriod === 'PM' ? 12 : 0);
            const minutesFromMidnight = hour24 * 60 + minute;
            if (minutesFromMidnight < 360 || minutesFromMidnight > 1020) {
                scheduleTimeError.textContent = 'Choose a time between 6:00 AM and 5:00 PM.';
                return;
            }

            const time = `${String(hour24).padStart(2, '0')}:${String(minute).padStart(2, '0')}`;
            setScheduleTimePicker(activeScheduleTimePrefix, time);
            closeScheduleTimeDialog();
        }

        document.querySelectorAll('[data-time-trigger]').forEach(button => {
            button.addEventListener('click', () => openScheduleTimeDialog(button.dataset.timeTrigger));
        });
        document.querySelectorAll('[data-time-period]').forEach(button => {
            button.addEventListener('click', () => setScheduleTimePeriod(button.dataset.timePeriod));
        });
        document.getElementById('scheduleTimeCancel').addEventListener('click', closeScheduleTimeDialog);
        document.getElementById('scheduleTimeConfirm').addEventListener('click', confirmScheduleTimeDialog);
        scheduleTimeDialogBackdrop.addEventListener('click', event => {
            if (event.target === scheduleTimeDialogBackdrop) {
                closeScheduleTimeDialog();
            }
        });
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !scheduleTimeDialogBackdrop.hidden) {
                closeScheduleTimeDialog();
            }
        });
        [scheduleTimeHour, scheduleTimeMinute].forEach(input => {
            input.addEventListener('input', () => {
                input.value = input.value.replace(/\D/g, '').slice(0, 2);
                scheduleTimeError.textContent = '';
            });
        });
        window.addEventListener('submit', event => {
            if (event.target !== scheduleForm) {
                return;
            }
            if (repeatSelectedDays.checked && !scheduleDayCheckboxes.some(checkbox => checkbox.checked)) {
                event.preventDefault();
                event.stopImmediatePropagation();
                scheduleDaysError.textContent = 'Select at least one day.';
                scheduleDayCheckboxes[0].focus();
                return;
            }
            const missingPrefix = ['scheduleStart', 'scheduleEnd'].find(prefix => !document.getElementById(prefix).value);
            if (!missingPrefix) {
                return;
            }
            event.preventDefault();
            event.stopImmediatePropagation();
            openScheduleTimeDialog(missingPrefix);
            scheduleTimeError.textContent = `Choose a ${missingPrefix === 'scheduleStart' ? 'start' : 'end'} time to continue.`;
        }, true);

        async function fetchSubjects(sectionId, selectedSubjectId = '') {
            if (!sectionId) {
                subjectSelect.innerHTML = '<option value="">Select a section first</option>';
                subjectSelect.disabled = true;
                return false;
            }
            subjectSelect.innerHTML = '<option value="">Loading subjects...</option>';
            subjectSelect.disabled = true;
            try {
                const response = await fetch(`get_filtered_subjects.php?section_id=${encodeURIComponent(sectionId)}`);
                if (!response.ok) {
                    throw new Error('Could not load the assigned subjects.');
                }

                const data = await response.json();
                subjectSelect.innerHTML = '<option value="">Select Subject</option>';
                if (data.length === 0) {
                    subjectSelect.innerHTML = '<option value="">No assigned subjects for this section/year</option>';
                    subjectSelect.disabled = true;
                    return false;
                }

                data.forEach(sub => {
                    const option = document.createElement('option');
                    option.value = sub.id;
                    option.textContent = `${sub.subject_name} (${sub.subject_code})`;
                    subjectSelect.appendChild(option);
                });
                subjectSelect.disabled = false;
                if (selectedSubjectId && data.some(subject => String(subject.id) === String(selectedSubjectId))) {
                    subjectSelect.value = selectedSubjectId;
                }
                return true;
            } catch (error) {
                subjectSelect.innerHTML = '<option value="">Unable to load subjects</option>';
                subjectSelect.disabled = true;
                console.error(error);
                return false;
            }
        }

        document.querySelectorAll('[data-edit-schedule]').forEach(button => {
            button.addEventListener('click', async () => {
                document.getElementById('scheduleId').value = button.dataset.scheduleId;
                sectionSelect.value = button.dataset.sectionId;
                document.getElementById('scheduleDay').value = button.dataset.day;
                const selectedDays = button.dataset.selectedDays
                    ? button.dataset.selectedDays.split(',')
                    : [];
                repeatSelectedDays.checked = selectedDays.length > 1;
                scheduleDayCheckboxes.forEach(checkbox => {
                    checkbox.checked = selectedDays.includes(checkbox.value);
                });
                updateScheduleDaySelectionMode();
                setScheduleTimePicker('scheduleStart', button.dataset.start);
                setScheduleTimePicker('scheduleEnd', button.dataset.end);
                document.getElementById('scheduleRoom').value = button.dataset.room;

                if (!await fetchSubjects(button.dataset.sectionId, button.dataset.subjectId)) {
                    resetScheduleForm();
                    window.alert('Could not load this schedule’s assigned subject. Please try again.');
                    return;
                }

                scheduleTitle.textContent = 'Edit Schedule';
                scheduleSubmit.textContent = 'Save Schedule Changes';
                scheduleForm.dataset.confirmTitle = 'Confirm Schedule Changes';
                scheduleForm.dataset.confirmLabel = 'Save Changes';
                updateScheduleConfirmationMessage();
                cancelScheduleEdit.style.display = 'block';
                scheduleForm.scrollIntoView({ behavior: 'smooth', block: 'start' });
            });
        });

        function resetScheduleForm() {
            scheduleForm.reset();
            updateScheduleDaySelectionMode();
            ['scheduleStart', 'scheduleEnd'].forEach(resetScheduleTimePicker);
            document.getElementById('scheduleId').value = '';
            scheduleTitle.textContent = 'Add New Entry';
            scheduleSubmit.textContent = 'Save Schedule';
            scheduleForm.dataset.confirmTitle = 'Confirm Schedule';
            scheduleForm.dataset.confirmLabel = 'Add Schedule';
            updateScheduleConfirmationMessage();
            cancelScheduleEdit.style.display = 'none';
            fetchSubjects('');
        }

        cancelScheduleEdit.addEventListener('click', resetScheduleForm);
    </script>
</body>
</html>