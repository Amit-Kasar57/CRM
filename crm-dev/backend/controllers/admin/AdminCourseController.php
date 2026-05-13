<?php
/**
 * Admin course handlers: courses (read — all, including inactive)
 */

function admin_courses(array $user): void
{
    $db      = getDB();
    $courses = $db->query("
        SELECT id, name, location, course_type, price, duration,
               max_capacity, is_active, description
        FROM   courses
        ORDER  BY name ASC
    ")->fetchAll();

    respond(true, 'OK', ['courses' => $courses, 'total' => count($courses)]);
}

// ── Mutations ─────────────────────────────────────────────────────────────────

function admin_course_create(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();
    $b  = body();

    $name = s($b['name'] ?? '');
    if (!$name) respond(false, 'name is required.', [], 400, 'ERR_VALIDATION');

    $db->prepare("
        INSERT INTO courses (name, location, course_type, price, duration, max_capacity, description, is_active)
        VALUES (?,?,?,?,?,?,?,?)
    ")->execute([
        $name,
        s($b['location']     ?? ''),
        s($b['course_type']  ?? ''),
        (float)($b['price']        ?? 0),
        s($b['duration']     ?? ''),
        (int)($b['max_capacity'] ?? 0),
        s($b['description']  ?? ''),
        isset($b['is_active']) ? (int)(bool)$b['is_active'] : 1,
    ]);

    $id = (int)$db->lastInsertId();
    admin_log($user, 'Course Created', "Course '{$name}' created via admin panel.");
    respond(true, 'Course created.', ['id' => $id], 201);
}

function admin_course_update(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();
    $b  = body();

    $id = (int)($b['id'] ?? 0);
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT * FROM courses WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $course = $stmt->fetch();
    if (!$course) respond(false, 'Course not found.', [], 404, 'ERR_NOT_FOUND');

    $sets   = [];
    $params = [];

    $stringFields = ['name','location','course_type','duration','description'];
    foreach ($stringFields as $f) {
        if (!array_key_exists($f, $b)) continue;
        $sets[]   = "{$f} = ?";
        $params[] = s($b[$f]);
    }
    if (array_key_exists('price', $b)) {
        $sets[]   = 'price = ?';
        $params[] = (float)$b['price'];
    }
    if (array_key_exists('max_capacity', $b)) {
        $sets[]   = 'max_capacity = ?';
        $params[] = (int)$b['max_capacity'];
    }
    if (array_key_exists('is_active', $b)) {
        $sets[]   = 'is_active = ?';
        $params[] = (int)(bool)$b['is_active'];
    }

    if (empty($sets)) respond(false, 'No fields provided to update.', [], 400, 'ERR_VALIDATION');

    $params[] = $id;
    $db->prepare("UPDATE courses SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);
    admin_log($user, 'Course Updated', "Course #{$id} updated via admin panel.");

    $stmt = $db->prepare("SELECT * FROM courses WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    respond(true, 'Course updated.', ['course' => $stmt->fetch()]);
}

function admin_course_delete(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();
    $b  = body();

    $id = (int)($b['id'] ?? 0);
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id FROM courses WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    if (!$stmt->fetch()) respond(false, 'Course not found.', [], 404, 'ERR_NOT_FOUND');

    $linked = (int)$db->prepare("SELECT COUNT(*) FROM appointments WHERE course_id = ?")->execute([$id]) ? $db->prepare("SELECT COUNT(*) FROM appointments WHERE course_id = ?")->execute([$id]) : 0;
    $chk = $db->prepare("SELECT COUNT(*) FROM appointments WHERE course_id = ?");
    $chk->execute([$id]);
    if ((int)$chk->fetchColumn() > 0) {
        respond(false, 'Cannot delete — appointments are linked to this course.', [], 409, 'ERR_CONFLICT');
    }

    $db->prepare("DELETE FROM courses WHERE id = ?")->execute([$id]);
    admin_log($user, 'Course Deleted', "Course #{$id} deleted via admin panel.");
    respond(true, 'Course deleted.', ['deleted' => true]);
}

function admin_course_toggle(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'POST required.', [], 405, 'ERR_METHOD');
    admin_require_role($user);
    $db = getDB();
    $b  = body();

    $id = (int)($b['id'] ?? 0);
    if (!$id) respond(false, 'id is required.', [], 400, 'ERR_VALIDATION');

    $stmt = $db->prepare("SELECT id, is_active FROM courses WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $course = $stmt->fetch();
    if (!$course) respond(false, 'Course not found.', [], 404, 'ERR_NOT_FOUND');

    $newActive = $course['is_active'] ? 0 : 1;
    $db->prepare("UPDATE courses SET is_active = ? WHERE id = ?")->execute([$newActive, $id]);
    admin_log($user, 'Course Toggled', "Course #{$id} " . ($newActive ? 'activated' : 'deactivated') . '.');

    respond(true, 'Course toggled.', ['id' => $id, 'is_active' => (bool)$newActive]);
}
