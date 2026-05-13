<?php
require_once 'config.php';
require_once 'includes/layout.php';
requireLogin();

$db   = getDB();
$id   = (int)($_GET['id'] ?? 0);
$back = $_GET['back'] ?? $_POST['back'] ?? '';

$lead = $db->prepare("SELECT * FROM leads WHERE id = ?");
$lead->execute([$id]);
$lead = $lead->fetch();

if (!$lead) {
    setFlash('error', 'Lead not found.');
    header('Location: leads.php');
    exit;
}

$errors = [];
$data   = $lead;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fields = ['first_name','last_name','email','phone','gender','address_line1','address_line2',
               'city','county','postcode','country','qualification','experience','status','source','device_type','notes','preferred_name',
               'shipping_address_line1','shipping_address_line2','shipping_city','shipping_county','shipping_postcode','shipping_country','shipping_phone'];
    foreach ($fields as $f) {
        $data[$f] = trim($_POST[$f] ?? '');
    }

    if (!$data['first_name']) $errors[] = 'First name is required.';
    if (!$data['last_name'])  $errors[] = 'Last name is required.';
    if (!$data['email'])      $errors[] = 'Email is required.';
    elseif (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Invalid email address.';

    if (!$errors) {
        $stmt = $db->prepare("
            UPDATE leads SET first_name=?, last_name=?, email=?, phone=?, gender=?,
            address_line1=?, address_line2=?, city=?, county=?, postcode=?, country=?,
            qualification=?, experience=?, status=?, source=?, device_type=?, notes=?, preferred_name=?,
            shipping_address_line1=?, shipping_address_line2=?, shipping_city=?, shipping_county=?,
            shipping_postcode=?, shipping_country=?, shipping_phone=?, updated_at=NOW()
            WHERE id=?
        ");
        $stmt->execute([
            $data['first_name'], $data['last_name'], $data['email'], $data['phone'], $data['gender'],
            $data['address_line1'], $data['address_line2'], $data['city'], $data['county'],
            $data['postcode'], $data['country'], $data['qualification'], $data['experience'],
            $data['status'], $data['source'], $data['device_type'], $data['notes'], $data['preferred_name'],
            $data['shipping_address_line1'], $data['shipping_address_line2'], $data['shipping_city'],
            $data['shipping_county'], $data['shipping_postcode'], $data['shipping_country'], $data['shipping_phone'],
            $id
        ]);
        logActivity($id, null, 'Lead Updated', 'Lead details updated by ' . (currentUser()['full_name'] ?? 'staff'));
        if ($data['status'] !== $lead['status']) {
            require_once __DIR__ . '/includes/email_trigger.php';
            $emailCheck = checkEmailsForLeadStatusChange($db, $id, $data['status']);
            if (!empty($emailCheck['matching_rules']) || !empty($emailCheck['existing_pending'])) {
                $_SESSION['email_lead_check_pending'] = [
                    'lead_id'          => $id,
                    'status'           => $data['status'],
                    'matching_rules'   => $emailCheck['matching_rules'],
                    'existing_pending' => $emailCheck['existing_pending'],
                ];
            }
            require_once __DIR__ . '/includes/sms_trigger.php';
            $smsCheck = checkSmsForLeadStatusChange($db, $id, $data['status']);
            if (!empty($smsCheck['matching_rules']) || !empty($smsCheck['existing_pending'])) {
                $_SESSION['sms_lead_check_pending'] = [
                    'lead_id'          => $id,
                    'status'           => $data['status'],
                    'matching_rules'   => $smsCheck['matching_rules'],
                    'existing_pending' => $smsCheck['existing_pending'],
                ];
            }
        }
        setFlash('success', 'Lead updated successfully!');
        header("Location: lead_view.php?id=$id" . ($back === 'form_leads' ? '&back=form_leads' : ''));
        exit;
    }
}

$isFormLead = (stripos($lead['source'] ?? '', 'Elementor Form:') === 0);
$activeNav  = ($isFormLead && $lead['status'] !== 'enrolled') ? 'form-leads' : 'leads';
renderHeader('Edit Lead', $activeNav);
?>

<?php if ($errors): ?>
<div class="flash error">✕ <?= implode('<br>', array_map('htmlspecialchars', $errors)) ?></div>
<?php endif; ?>

<div class="card">
  <div class="card-header">
    <span class="card-title">Edit — <?= clean($lead['first_name'] . ' ' . $lead['last_name']) ?></span>
    <div style="display:flex;gap:8px">
      <a href="lead_view.php?id=<?= $id ?><?= $back === 'form_leads' ? '&back=form_leads' : '' ?>" class="btn btn-secondary btn-sm">← Back</a>
    </div>
  </div>

  <form method="POST">
    <input type="hidden" name="back" value="<?= clean($back) ?>">
    <div class="section-title">Personal Information</div>
    <div class="form-grid">
      <div class="form-group"><label>First Name *</label><input type="text" name="first_name" value="<?= clean($data['first_name']) ?>" required></div>
      <div class="form-group"><label>Last Name *</label><input type="text" name="last_name" value="<?= clean($data['last_name']) ?>" required></div>
      <div class="form-group"><label>Email *</label><input type="email" name="email" value="<?= clean($data['email']) ?>" required></div>
      <div class="form-group"><label>Phone</label><input type="tel" name="phone" value="<?= clean($data['phone']) ?>"></div>
      <div class="form-group">
        <label>Gender</label>
        <select name="gender">
          <option value="">— Select —</option>
          <?php foreach (['Male','Female','Other','Prefer not to say'] as $g): ?>
          <option value="<?= $g ?>" <?= $data['gender'] === $g ? 'selected' : '' ?>><?= $g ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label>Status</label>
        <select name="status">
          <?php foreach (getLeadStatuses() as $val => $label): ?>
          <option value="<?= $val ?>" <?= $data['status'] === $val ? 'selected' : '' ?>><?= $label ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group full">
        <label>Preferred Name on Certificate</label>
        <input type="text" name="preferred_name" value="<?= clean($data['preferred_name'] ?? '') ?>" placeholder="Name to appear on certificate (if different from above)">
      </div>
    </div>

    <div class="section-title">Billing Address</div>
    <div class="form-grid">
      <div class="form-group full"><label>Address Line 1</label><input type="text" name="address_line1" value="<?= clean($data['address_line1']) ?>"></div>
      <div class="form-group"><label>City / Town</label><input type="text" name="city" value="<?= clean($data['city']) ?>"></div>
      <div class="form-group"><label>County</label><input type="text" name="county" value="<?= clean($data['county']) ?>"></div>
      <div class="form-group"><label>Postcode</label><input type="text" name="postcode" value="<?= clean($data['postcode']) ?>"></div>
      <div class="form-group"><label>Country</label><input type="text" name="country" value="<?= clean($data['country']) ?>"></div>
    </div>

    <div class="section-title">Shipping Address</div>
    <div class="form-grid">
      <div class="form-group full"><label>Shipping Address Line 1</label><input type="text" name="shipping_address_line1" value="<?= clean($data['shipping_address_line1'] ?? '') ?>"></div>
      <div class="form-group full"><label>Shipping Address Line 2</label><input type="text" name="shipping_address_line2" value="<?= clean($data['shipping_address_line2'] ?? '') ?>"></div>
      <div class="form-group"><label>Shipping City / Town</label><input type="text" name="shipping_city" value="<?= clean($data['shipping_city'] ?? '') ?>"></div>
      <div class="form-group"><label>Shipping County</label><input type="text" name="shipping_county" value="<?= clean($data['shipping_county'] ?? '') ?>"></div>
      <div class="form-group"><label>Shipping Postcode</label><input type="text" name="shipping_postcode" value="<?= clean($data['shipping_postcode'] ?? '') ?>"></div>
      <div class="form-group"><label>Shipping Country</label><input type="text" name="shipping_country" value="<?= clean($data['shipping_country'] ?? '') ?>"></div>
      <div class="form-group"><label>Shipping Phone</label><input type="tel" name="shipping_phone" value="<?= clean($data['shipping_phone'] ?? '') ?>"></div>
    </div>

    <div class="section-title">Professional Details</div>
    <div class="form-grid">
      <div class="form-group"><label>Qualification</label><input type="text" name="qualification" value="<?= clean($data['qualification']) ?>"></div>
      <div class="form-group">
        <label>Experience</label>
        <input type="text" name="experience" value="<?= clean($data['experience']) ?>" placeholder="e.g. 2 years, None, 5+ years">
      </div>
    </div>

    <div class="section-title">Source</div>
    <div class="form-grid">
      <div class="form-group">
        <label>Lead Source</label>
        <select name="source">
          <option value="">— Unknown —</option>
          <?php foreach (['Google','Facebook','Instagram','Referral','Direct','Email','Other'] as $src): ?>
          <option value="<?= $src ?>" <?= $data['source'] === $src ? 'selected' : '' ?>><?= $src ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label>Device Type</label>
        <select name="device_type">
          <option value="">— Unknown —</option>
          <?php foreach (['Mobile','Desktop','Tablet'] as $d): ?>
          <option value="<?= $d ?>" <?= $data['device_type'] === $d ? 'selected' : '' ?>><?= $d ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group full"><label>Notes</label><textarea name="notes"><?= clean($data['notes']) ?></textarea></div>
    </div>

    <div style="margin-top:24px;display:flex;gap:10px">
      <button type="submit" class="btn btn-primary">Save Changes</button>
      <a href="lead_view.php?id=<?= $id ?>" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</div>

<?php renderFooter(); ?>
