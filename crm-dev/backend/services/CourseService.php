<?php
/**
 * CourseService.php
 * Handles backend logic for course management, including add, edit, delete and stats fetching.
 */

/**
 * Handles course add, edit, and delete actions.
 * @return void
 */
function handleCourseActions(): void
{
    $db = getDB();

    // Handle add/edit
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $editId   = (int)($_POST['edit_id'] ?? 0);
        $name     = trim($_POST['name'] ?? '');
        $location = trim($_POST['location'] ?? '');
        $type     = trim($_POST['course_type'] ?? 'Training Only');
        $price    = (float)($_POST['price'] ?? 0);
        $duration = trim($_POST['duration'] ?? '1 day');
        $capacity = (int)($_POST['max_capacity'] ?? 10);
        $desc     = trim($_POST['description'] ?? '');
        $active   = isset($_POST['is_active']) ? 1 : 0;

        if ($name && $price) {
            if ($editId) {
                $db->prepare("UPDATE courses SET name=?,location=?,course_type=?,price=?,duration=?,max_capacity=?,description=?,is_active=? WHERE id=?")
                   ->execute([$name, $location, $type, $price, $duration, $capacity, $desc, $active, $editId]);
                setFlash('success', 'Course updated.');
            } else {
                $db->prepare("INSERT INTO courses (name,location,course_type,price,duration,max_capacity,description,is_active) VALUES (?,?,?,?,?,?,?,?)")
                   ->execute([$name, $location, $type, $price, $duration, $capacity, $desc, $active]);
                setFlash('success', 'Course created.');
            }
            header('Location: courses.php');
            exit;
        }
    }

    // Handle delete
    if (isset($_GET['delete'])) {
        $deleteId = (int)$_GET['delete'];
        $count = $db->prepare("SELECT COUNT(*) FROM appointments WHERE course_id=?");
        $count->execute([$deleteId]);
        if ($count->fetchColumn() > 0) {
            setFlash('error', 'Cannot delete a course that has appointments.');
        } else {
            $db->prepare("DELETE FROM courses WHERE id=?")->execute([$deleteId]);
            setFlash('success', 'Course deleted.');
        }
        header('Location: courses.php');
        exit;
    }
}

/**
 * Fetches a single course for editing.
 * @param int $id
 * @return array|null
 */
function getCourseForEdit(int $id): ?array
{
    $db = getDB();
    $stmt = $db->prepare("SELECT * FROM courses WHERE id=?");
    $stmt->execute([$id]);
    $course = $stmt->fetch();
    return $course ?: null;
}

/**
 * Fetches all courses with booking counts and revenue stats.
 * @return array
 */
function getAllCoursesWithStats(): array
{
    $db = getDB();
    return $db->query("
        SELECT c.*, COUNT(a.id) AS booking_count, COALESCE(SUM(a.amount_paid),0) AS total_revenue
        FROM courses c
        LEFT JOIN appointments a ON a.course_id = c.id AND a.status NOT IN ('cancelled','refunded')
        GROUP BY c.id
        ORDER BY c.is_active DESC, c.name
    ")->fetchAll();
}
