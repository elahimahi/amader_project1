<?php
/**
 * Mark or update attendance for students in a course
 * POST /faculty/mark-attendance
 * 
 * Expected JSON body:
 * {
 *   "faculty_id": 1,
 *   "course_id": 2,
 *   "attendance_records": [
 *     {"enrollment_id": 5, "date": "2024-03-17", "status": "present"},
 *     {"enrollment_id": 6, "date": "2024-03-17", "status": "absent"},
 *     {"enrollment_id": 7, "date": "2024-03-17", "status": "late"}
 *   ]
 * }
 */

require_once __DIR__ . '/../core/db_connect.php';
header('Content-Type: application/json');

$data = json_decode(file_get_contents('php://input'), true);

$faculty_id = $data['faculty_id'] ?? null;
$course_id = $data['course_id'] ?? null;
$attendance_records = $data['attendance_records'] ?? [];

if (!$faculty_id || !$course_id || empty($attendance_records)) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing required fields: faculty_id, course_id, or attendance_records']);
    exit;
}

try {
    // Verify faculty is the instructor of this course
    $verify_stmt = $pdo->prepare('SELECT id FROM courses WHERE id = ? AND instructor_id = ?');
    $verify_stmt->execute([$course_id, $faculty_id]);
    $course = $verify_stmt->fetch();
    
    if (!$course) {
        http_response_code(403);
        echo json_encode(['error' => 'Unauthorized: You are not the instructor for this course']);
        exit;
    }

    $successful = 0;
    $failed = 0;
    $errors = [];

    foreach ($attendance_records as $record) {
        $enrollment_id = $record['enrollment_id'] ?? null;
        $date = $record['date'] ?? null;
        $status = $record['status'] ?? 'present';

        // Validate status
        if (!in_array($status, ['present', 'absent', 'late'])) {
            $failed++;
            $errors[] = "Invalid status for enrollment $enrollment_id: $status";
            continue;
        }

        if (!$enrollment_id || !$date) {
            $failed++;
            $errors[] = "Missing enrollment_id or date in record";
            continue;
        }

        // Verify enrollment exists and belongs to this course
        $verify_enrollment = $pdo->prepare('SELECT id FROM enrollments WHERE id = ? AND course_id = ?');
        $verify_enrollment->execute([$enrollment_id, $course_id]);
        if (!$verify_enrollment->fetch()) {
            $failed++;
            $errors[] = "Enrollment $enrollment_id not found in this course";
            continue;
        }

        try {
            // Try to insert new attendance record
            $insert_stmt = $pdo->prepare('
                INSERT INTO attendance (enrollment_id, date, status) 
                VALUES (?, CAST(? AS DATE), ?)
            ');
            $insert_stmt->execute([$enrollment_id, $date, $status]);
            $successful++;
        } catch (Exception $e) {
            // If duplicate (record already exists), update it
            $error_msg = strtoupper($e->getMessage());
            if (strpos($error_msg, 'UNIQUE') !== false || strpos($error_msg, 'DUPLICATE') !== false) {
                try {
                    $update_stmt = $pdo->prepare('
                        UPDATE attendance 
                        SET status = ? 
                        WHERE enrollment_id = ? AND CAST(date AS DATE) = CAST(? AS DATE)
                    ');
                    $update_stmt->execute([$status, $enrollment_id, $date]);
                    $successful++;
                } catch (Exception $update_error) {
                    $failed++;
                    $errors[] = "Failed to update attendance for enrollment $enrollment_id: " . $update_error->getMessage();
                }
            } else {
                $failed++;
                $errors[] = "Failed to insert attendance for enrollment $enrollment_id: " . $e->getMessage();
            }
        }
    }

    http_response_code(200);
    echo json_encode([
        'success' => true,
        'message' => "Attendance records processed: $successful successful, $failed failed",
        'successful' => $successful,
        'failed' => $failed,
        'errors' => $errors
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Server error', 'details' => $e->getMessage()]);
}
?>
