<?php
require_once '../backend/config.php';
require_once '../backend/includes/layout.php';
require_once '../backend/services/LeadService.php';
requireLogin();

$errors = handleLeadAdd();

$data = [
    'first_name'    => $_POST['first_name'] ?? '',
    'last_name'     => $_POST['last_name'] ?? '',
    'email'         => $_POST['email'] ?? '',
    'phone'         => $_POST['phone'] ?? '',
    'gender'        => $_POST['gender'] ?? '',
    'address_line1' => $_POST['address_line1'] ?? '',
    'address_line2' => $_POST['address_line2'] ?? '',
    'city'          => $_POST['city'] ?? '',
    'county'        => $_POST['county'] ?? '',
    'postcode'      => $_POST['postcode'] ?? '',
    'qualification' => $_POST['qualification'] ?? '',
    'experience'    => $_POST['experience'] ?? 'none',
    'lead_date'     => $_POST['lead_date'] ?? date('Y-m-d'),
    'status'        => $_POST['status'] ?? 'new',
    'device_type'   => $_POST['device_type'] ?? '',
    'notes'         => $_POST['notes'] ?? '',
    'preferred_name' => $_POST['preferred_name'] ?? '',
    'woo_order'     => isset($_POST['woo_order']),
    'woo_order_id'  => $_POST['woo_order_id'] ?? '',
    'woo_order_status' => $_POST['woo_order_status'] ?? '',
];

renderHeader('Add New Lead', 'lead-add');
?>

<?php if ($errors): ?>
<div class="flash error">✕ <?= implode('<br>', array_map('htmlspecialchars', $errors)) ?></div>
<?php endif; ?>

<div class="card" style="max-width:900px;min-width:360px">
  <div class="card-header">
    <span class="card-title">Add New Lead</span>
    <a href="leads.php" class="btn btn-secondary btn-sm">← Back</a>
  </div>

  <form method="POST">

    <div class="section-title">Personal Information</div>
    <div class="form-grid">
      <div class="form-group">
        <label>First Name *</label>
        <input type="text" name="first_name" value="<?= clean($data['first_name']) ?>" required>
      </div>
      <div class="form-group">
        <label>Last Name *</label>
        <input type="text" name="last_name" value="<?= clean($data['last_name']) ?>" required>
      </div>
      <div class="form-group">
        <label>Email Address *</label>
        <input type="email" name="email" value="<?= clean($data['email']) ?>" required>
      </div>
      <div class="form-group">
        <label>Contact Number</label>
        <input type="tel" name="phone" value="<?= clean($data['phone']) ?>">
      </div>
      <div class="form-group">
        <label>Gender</label>
        <select name="gender">
          <option value="">— Select —</option>
          <?php foreach (['Male','Female','Other'] as $g): ?>
          <option value="<?= $g ?>" <?= $data['gender']===$g?'selected':'' ?>><?= $g ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group full">
        <label>Preferred Name on Certificate</label>
        <input type="text" name="preferred_name" value="<?= clean($data['preferred_name']) ?>" placeholder="Name to appear on certificate (if different from above)">
      </div>
    </div>

    <div class="section-title">Address</div>
    <div class="form-grid">
      <div class="form-group full">
        <label>Address Line 1</label>
        <input type="text" name="address_line1" value="<?= clean($data['address_line1']) ?>" placeholder="Street address">
      </div>
      <div class="form-group"><label>City</label><input type="text" name="city" value="<?= clean($data['city']) ?>"></div>
      <div class="form-group"><label>County</label><input type="text" name="county" value="<?= clean($data['county']) ?>"></div>
      <div class="form-group"><label>Postcode</label><input type="text" name="postcode" value="<?= clean($data['postcode']) ?>"></div>
    </div>

    <div class="section-title">Professional Details</div>
    <div class="form-grid">
      <div class="form-group">
        <label>Qualification</label>
        <input type="text" name="qualification" value="<?= clean($data['qualification']) ?>" placeholder="e.g. Registered Nurse, GP, Pharmacist">
      </div>
      <div class="form-group">
        <label>Earwax Removal Experience</label>
        <input type="text" name="experience" value="<?= clean($data['experience']) ?>" placeholder="e.g. 2 years, None, 5+ years">
      </div>
    </div>

    <div class="section-title">Lead Information</div>
    <div class="form-grid">
      <div class="form-group">
        <label>Lead Date</label>
        <input type="date" name="lead_date" value="<?= clean($data['lead_date']) ?>">
      </div>
      <div class="form-group">
        <label>Status</label>
        <select name="status">
          <?php foreach (getLeadStatuses() as $val => $label): ?>
          <option value="<?= $val ?>" <?= $data['status']===$val?'selected':'' ?>><?= $label ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>

    <!-- WooCommerce Order Checkbox -->
    <div style="margin:18px 0 12px;padding:14px 16px;background:var(--bg);border-radius:10px;border:1px solid var(--border)">
      <label style="display:flex;align-items:center;gap:10px;cursor:pointer;font-size:14px;font-weight:500;color:var(--navy)">
        <input type="checkbox" name="woo_order" id="wooCheck" value="1" <?= $data['woo_order']?'checked':'' ?> style="width:auto;accent-color:var(--teal);width:16px;height:16px">
        This lead has a WooCommerce order
      </label>
    </div>

    <div id="wooFields" style="display:<?= $data['woo_order']?'block':'none' ?>">
      <div class="form-grid">
        <div class="form-group">
          <label>WooCommerce Order Number</label>
          <input type="text" name="woo_order_id" value="<?= clean($data['woo_order_id']) ?>" placeholder="e.g. 15534">
        </div>
        <div class="form-group">
          <label>Order Status</label>
          <select name="woo_order_status">
            <option value="">— Select —</option>
            <?php foreach (['pending'=>'Pending','processing'=>'Processing','completed'=>'Completed','cancelled'=>'Cancelled','refunded'=>'Refunded','failed'=>'Failed','on-hold'=>'On Hold'] as $v=>$l): ?>
            <option value="<?= $v ?>" <?= $data['woo_order_status']===$v?'selected':'' ?>><?= $l ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
    </div>

    <div class="section-title">Additional Info</div>
    <div class="form-grid">
      <div class="form-group">
        <label>Device Type</label>
        <select name="device_type">
          <option value="">— Select —</option>
          <?php foreach (['Mobile','Desktop','Tablet'] as $d): ?>
          <option value="<?= $d ?>" <?= $data['device_type']===$d?'selected':'' ?>><?= $d ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group full">
        <label>Notes</label>
        <textarea name="notes" placeholder="Any additional notes..."><?= clean($data['notes']) ?></textarea>
      </div>
    </div>

    <div style="margin-top:24px;display:flex;gap:10px">
      <button type="submit" class="btn btn-primary">Save Lead</button>
      <a href="leads.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</div>

<script>
document.getElementById('wooCheck').addEventListener('change', function() {
    document.getElementById('wooFields').style.display = this.checked ? 'block' : 'none';
});
</script>

<?php renderFooter(); ?>
