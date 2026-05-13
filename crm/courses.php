<?php
require_once 'config.php';
require_once 'includes/layout.php';
requireLogin();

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

$editCourse = null;
if (isset($_GET['edit'])) {
    $stmt = $db->prepare("SELECT * FROM courses WHERE id=?");
    $stmt->execute([(int)$_GET['edit']]);
    $editCourse = $stmt->fetch();
}

$courses = $db->query("
    SELECT c.*, COUNT(a.id) AS booking_count, COALESCE(SUM(a.amount_paid),0) AS total_revenue
    FROM courses c
    LEFT JOIN appointments a ON a.course_id = c.id AND a.status NOT IN ('cancelled','refunded')
    GROUP BY c.id
    ORDER BY c.is_active DESC, c.name
")->fetchAll();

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
