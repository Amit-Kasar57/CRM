<?php
/**
 * Course handlers: courses (read-only catalogue)
 */

function handle_courses(): void
{
    $claims  = auth_required();
    $db      = getDB();
    $courses = $db->query("
        SELECT id, name, location, course_type, price, duration, max_capacity, description
        FROM   courses
        WHERE  is_active = 1
        ORDER  BY name ASC
    ")->fetchAll();
    respond(true, 'OK', ['courses' => $courses]);
}
