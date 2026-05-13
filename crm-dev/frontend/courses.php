<?php
require_once '../backend/config.php';
require_once '../backend/includes/layout.php';
require_once '../backend/services/CourseService.php';
requireLogin();

// Handle all actions (POST add/edit, GET delete) via service
handleCourseActions();

$editCourse = null;
if (isset($_GET['edit'])) {
    $editCourse = getCourseForEdit((int)$_GET['edit']);
}

$courses = getAllCoursesWithStats();

renderHeader('Courses', 'courses');
?>

<div class="main-aside">

  <!-- Courses List -->
  <div class="card">
    <div class="card-header">
      <span class="card-title">Courses (<?= count($courses) ?>)</span>
    </div>

    <?php if ($courses): ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr><th>Course</th><th>Location</th><th>Type</th><th>Price</th><th>Bookings</th><th>Revenue</th><th>Active</th><th></th></tr>
        </thead>
        <tbody>
          <?php foreach ($courses as $c): ?>
          <tr>
            <td><strong><?= clean($c['name']) ?></strong><br><small style="color:var(--muted)"><?= clean($c['duration']) ?></small></td>
            <td><?= clean($c['location'] ?: '—') ?></td>
            <td><span class="badge" style="background:var(--teal-light);color:var(--teal-dark);border:1px solid #99f6e4"><?= clean($c['course_type']) ?></span></td>
            <td><strong><?= formatMoney($c['price']) ?></strong></td>
            <td><?= $c['booking_count'] ?></td>
            <td style="color:var(--success)"><?= formatMoney($c['total_revenue']) ?></td>
            <td><?= $c['is_active'] ? '✅' : '❌' ?></td>
            <td>
              <div style="display:flex;gap:6px">
                <a href="?edit=<?= $c['id'] ?>" class="btn btn-secondary btn-sm">Edit</a>
                <?php if ($c['booking_count'] == 0): ?>
                <a href="?delete=<?= $c['id'] ?>" class="btn btn-danger btn-sm" onclick="return confirm('Delete this course?')">Del</a>
                <?php endif; ?>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php else: ?>
    <div class="empty-state"><div class="icon">📚</div><h3>No courses yet</h3></div>
    <?php endif; ?>
  </div>

  <!-- Add/Edit Form -->
  <div class="card">
    <div class="card-header">
      <span class="card-title"><?= $editCourse ? 'Edit Course' : 'Add Course' ?></span>
      <?php if ($editCourse): ?><a href="courses.php" class="btn btn-secondary btn-sm">Cancel</a><?php endif; ?>
    </div>

    <form method="POST">
      <?php if ($editCourse): ?>
      <input type="hidden" name="edit_id" value="<?= $editCourse['id'] ?>">
      <?php endif; ?>

      <div class="form-group" style="margin-bottom:14px">
        <label>Course Name *</label>
        <input type="text" name="name" value="<?= clean($editCourse['name'] ?? '') ?>" placeholder="Earwax Removal Course" required>
      </div>
      <div class="form-group" style="margin-bottom:14px">
        <label>Location</label>
        <input type="text" name="location" value="<?= clean($editCourse['location'] ?? '') ?>" placeholder="Southampton">
      </div>
      <div class="form-group" style="margin-bottom:14px">
        <label>Course Type</label>
        <select name="course_type">
          <?php foreach (['Training Only','Training + Equipment','Equipment Only','Online'] as $t): ?>
          <option value="<?= $t ?>" <?= ($editCourse['course_type'] ?? '') === $t ? 'selected' : '' ?>><?= $t ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="two-col-grid" style="gap:10px;margin-bottom:14px">
        <div class="form-group">
          <label>Price (£) *</label>
          <input type="number" name="price" value="<?= $editCourse['price'] ?? '' ?>" step="0.01" placeholder="1250.00" required>
        </div>
        <div class="form-group">
          <label>Duration</label>
          <input type="text" name="duration" value="<?= clean($editCourse['duration'] ?? '1 day') ?>">
        </div>
      </div>
      <div class="form-group" style="margin-bottom:14px">
        <label>Max Capacity</label>
        <input type="number" name="max_capacity" value="<?= $editCourse['max_capacity'] ?? 10 ?>">
      </div>
      <div class="form-group" style="margin-bottom:14px">
        <label>Description</label>
        <textarea name="description" style="min-height:70px"><?= clean($editCourse['description'] ?? '') ?></textarea>
      </div>
      <div style="display:flex;align-items:center;gap:8px;margin-bottom:18px">
        <input type="checkbox" name="is_active" id="isActive" value="1" <?= ($editCourse['is_active'] ?? 1) ? 'checked' : '' ?> style="width:auto">
        <label for="isActive" style="margin:0;cursor:pointer">Active (visible for bookings)</label>
      </div>

      <button type="submit" class="btn btn-primary" style="width:100%"><?= $editCourse ? 'Update Course' : 'Add Course' ?></button>
    </form>
  </div>
</div>

<?php renderFooter(); ?>
