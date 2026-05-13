<?php
require_once '../backend/config.php';
require_once '../backend/includes/layout.php';
requireLogin();

$db = getDB();

$preselectedLeadId = (int)($_GET['lead_id'] ?? 0);

$courses     = $db->query("SELECT * FROM courses WHERE is_active=1 ORDER BY name")->fetchAll();
$wooProducts = [];
try {
    $wooProducts = $db->query("SELECT * FROM woo_products ORDER BY name ASC")->fetchAll();
} catch (Exception $e) {}
$leads = $db->query("SELECT id, first_name, last_name, email FROM leads ORDER BY first_name, last_name")->fetchAll();

// Default course_id fallback used when a WooCommerce product is selected
$defaultCourseId = !empty($courses) ? (int)$courses[0]['id'] : 0;

$errors = [];
$data   = [
    'lead_id'          => $preselectedLeadId ?: '',
    'course_id'        => '',
    'appointment_ref'  => 'APT-' . strtoupper(substr(uniqid(), -6)),
    'woo_order_id'     => '',
    'order_ref'        => '',
    'appointment_date' => '',
    'appointment_time' => '09:00',
    'duration'         => '1 day',
    'amount_paid'      => '',
    'transaction_fee'  => '',
    'payment_method'   => 'Card',
    'payment_ref'      => '',
    'payment_date'     => date('Y-m-d'),
    'status'           => 'pending',
    'notes'            => '',
];

require_once '../backend/services/AppointmentService.php';
$res = handleAppointmentAdd($_POST, $wooProducts, $courses);
$errors = $res['errors'];
$data = $res['data'];

renderHeader('New Booking', 'appt-add');
?>

<?php if ($errors): ?>
<div class="flash error">✕ <?= implode('<br>', array_map('htmlspecialchars', $errors)) ?></div>
<?php endif; ?>

<div class="card" style="max-width:900px;min-width:360px">
  <div class="card-header">
    <span class="card-title">New Appointment / Booking</span>
    <a href="appointments.php" class="btn btn-secondary btn-sm">← Back</a>
  </div>

  <form method="POST">
    <div class="section-title">Booking Details</div>
    <div class="form-grid">
      <div class="form-group" style="position:relative">
        <label>Student *</label>
        <input type="hidden" name="lead_id" id="leadIdInput" value="<?= (int)$data['lead_id'] ?>">
        <?php
          $preselectedLabel = '— Select Student —';
          if ($data['lead_id']) {
              foreach ($leads as $l) {
                  if ((int)$l['id'] === (int)$data['lead_id']) {
                      $preselectedLabel = $l['first_name'] . ' ' . $l['last_name'] . ' — ' . $l['email'];
                      break;
                  }
              }
          }
        ?>
        <!-- Trigger: looks like a <select> -->
        <div id="leadTrigger"
             style="display:flex;align-items:center;justify-content:space-between;gap:8px;
                    height:42px;padding:0 13px;border:2px solid var(--border);border-radius:9px;
                    background:#f8fafc;cursor:pointer;user-select:none;transition:border-color .2s,box-shadow .2s">
          <span id="leadTriggerLabel"
                style="font-size:14px;color:<?= $data['lead_id'] ? 'var(--navy)' : 'var(--muted-light)' ?>;
                       overflow:hidden;text-overflow:ellipsis;white-space:nowrap;flex:1">
            <?= clean($preselectedLabel) ?>
          </span>
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor"
               stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"
               style="flex-shrink:0;color:var(--muted)">
            <polyline points="6 9 12 15 18 9"/>
          </svg>
        </div>
        <!-- Dropdown panel -->
        <div id="leadDropdown"
             style="display:none;position:absolute;top:calc(100% + 4px);left:0;right:0;background:#fff;
                    border:2px solid var(--teal);border-radius:9px;z-index:300;
                    box-shadow:0 8px 24px rgba(0,0,0,.12);overflow:hidden">
          <div style="padding:8px 8px 6px;border-bottom:1px solid var(--border)">
            <input type="text" id="leadSearch" autocomplete="off" placeholder="Search by name or email..."
                   style="width:100%;height:36px;padding:0 10px;border:1.5px solid var(--border);
                          border-radius:7px;font-size:13px;font-family:inherit;outline:none;
                          background:#f8fafc;color:var(--navy);box-sizing:border-box">
          </div>
          <div id="leadList" style="max-height:220px;overflow-y:auto"></div>
        </div>
      </div>
      <div class="form-group">
        <label>Course / Product *</label>
        <select name="course_id" required id="courseSelect">
          <option value="">— Select Course —</option>
          <?php foreach ($wooProducts as $wp): ?>
          <option value="w_<?= $wp['woo_product_id'] ?>"
            data-location="<?= clean($wp['location']) ?>"
            data-address="<?= clean($wp['address']) ?>"
            <?= $data['course_id'] === 'w_'.$wp['woo_product_id'] ? 'selected' : '' ?>>
            <?= clean($wp['name']) ?>
          </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label>Appointment Reference</label>
        <input type="text" name="appointment_ref" value="<?= clean($data['appointment_ref']) ?>">
      </div>
      <div class="form-group">
        <label>WooCommerce Order ID</label>
        <input type="text" name="woo_order_id" value="<?= clean($data['woo_order_id']) ?>" placeholder="e.g. 15534">
      </div>
      <div class="form-group">
        <label>Appointment Date *</label>
        <input type="date" name="appointment_date" value="<?= clean($data['appointment_date']) ?>" required>
      </div>
      <div class="form-group">
        <label>Duration</label>
        <input type="text" name="duration" value="<?= clean($data['duration']) ?>" placeholder="e.g. 1 day, 2 days">
      </div>
    </div>

    <div class="section-title">Payment</div>
    <div class="form-grid">
      <?php if (($_currentUser['role'] ?? '') === 'admin'): ?>
      <div class="form-group">
        <label>Amount Paid (£) *</label>
        <input type="number" name="amount_paid" value="<?= clean($data['amount_paid']) ?>" step="0.01" id="amountPaid">
      </div>
      <div class="form-group">
        <label>Transaction Fee (£)</label>
        <input type="number" name="transaction_fee" value="<?= clean($data['transaction_fee']) ?>" step="0.01" placeholder="0.00">
      </div>
      <?php endif; ?>
      <div class="form-group">
        <label>Payment Method</label>
        <select name="payment_method">
          <?php foreach (['Card','BACS Transfer','Cash','Stripe','PayPal','Other'] as $pm): ?>
          <option value="<?= $pm ?>" <?= $data['payment_method'] === $pm ? 'selected' : '' ?>><?= $pm ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label>Payment Reference / Transaction ID</label>
        <input type="text" name="payment_ref" value="<?= clean($data['payment_ref']) ?>" placeholder="e.g. pi_3TLoig...">
      </div>
      <div class="form-group">
        <label>Payment Date</label>
        <input type="date" name="payment_date" value="<?= clean($data['payment_date']) ?>">
      </div>
      <div class="form-group">
        <label>Status</label>
        <select name="status">
          <?php foreach (['pending','paid','confirmed','attended','cancelled','refunded','no-show'] as $s): ?>
          <option value="<?= $s ?>" <?= $data['status'] === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group full">
        <label>Notes</label>
        <textarea name="notes"><?= clean($data['notes']) ?></textarea>
      </div>
    </div>

    <div style="margin-top:24px;display:flex;gap:10px">
      <button type="submit" class="btn btn-primary">Create Booking</button>
      <a href="appointments.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</div>

<script>
document.getElementById('courseSelect').addEventListener('change', function() {
  const opt = this.selectedOptions[0];
  if (!opt) return;
  if (opt.dataset.price) document.getElementById('amountPaid').value = opt.dataset.price;
});

(function() {
  var ALL_LEADS = <?= json_encode(array_map(fn($l) => [
    'id'    => (int)$l['id'],
    'name'  => $l['first_name'] . ' ' . $l['last_name'],
    'email' => $l['email'],
  ], $leads)) ?>;

  var triggerEl  = document.getElementById('leadTrigger');
  var labelEl    = document.getElementById('leadTriggerLabel');
  var hiddenEl   = document.getElementById('leadIdInput');
  var dropdownEl = document.getElementById('leadDropdown');
  var searchEl   = document.getElementById('leadSearch');
  var listEl     = document.getElementById('leadList');
  var activeIdx  = -1;
  var isOpen     = false;

  function escHtml(s) {
    return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
  }

  function renderList(items) {
    listEl.innerHTML = '';
    activeIdx = -1;
    if (!items.length) {
      listEl.innerHTML = '<div style="padding:12px 14px;font-size:13px;color:var(--muted)">No students found</div>';
      return;
    }
    items.forEach(function(lead, i) {
      var div = document.createElement('div');
      div.dataset.id    = lead.id;
      div.dataset.label = lead.name + ' — ' + lead.email;
      div.style.cssText = 'padding:9px 14px;cursor:pointer;font-size:13px;border-bottom:1px solid #f1f5f9;transition:background .1s';
      div.innerHTML = '<div style="font-weight:600;color:var(--navy)">' + escHtml(lead.name) + '</div>'
                    + '<div style="color:var(--muted);font-size:12px;margin-top:1px">' + escHtml(lead.email) + '</div>';
      div.addEventListener('mousedown', function(e) { e.preventDefault(); pick(this); });
      div.addEventListener('mouseover', function() { highlight(i); });
      listEl.appendChild(div);
    });
  }

  function highlight(idx) {
    var items = listEl.children;
    if (activeIdx >= 0 && items[activeIdx]) items[activeIdx].style.background = '';
    activeIdx = idx;
    if (activeIdx >= 0 && items[activeIdx]) {
      items[activeIdx].style.background = 'var(--teal-light)';
      items[activeIdx].scrollIntoView({ block: 'nearest' });
    }
  }

  function pick(el) {
    hiddenEl.value = el.dataset.id;
    labelEl.textContent = el.dataset.label;
    labelEl.style.color = 'var(--navy)';
    close();
  }

  function open() {
    renderList(ALL_LEADS);
    dropdownEl.style.display = 'block';
    triggerEl.style.borderColor = 'var(--teal)';
    triggerEl.style.boxShadow = '0 0 0 3px rgba(13,148,136,.1)';
    searchEl.value = '';
    isOpen = true;
    setTimeout(function() { searchEl.focus(); }, 30);
  }

  function close() {
    dropdownEl.style.display = 'none';
    triggerEl.style.borderColor = '';
    triggerEl.style.boxShadow = '';
    isOpen = false;
  }

  triggerEl.addEventListener('click', function(e) {
    e.stopPropagation();
    isOpen ? close() : open();
  });

  searchEl.addEventListener('input', function() {
    var q = this.value.trim().toLowerCase();
    var filtered = q
      ? ALL_LEADS.filter(function(l) {
          return (l.name + ' ' + l.email).toLowerCase().indexOf(q) !== -1;
        }).slice(0, 40)
      : ALL_LEADS;
    renderList(filtered);
  });

  searchEl.addEventListener('keydown', function(e) {
    var items = listEl.children;
    if (e.key === 'ArrowDown') { e.preventDefault(); highlight(Math.min(activeIdx + 1, items.length - 1)); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); highlight(Math.max(activeIdx - 1, 0)); }
    else if (e.key === 'Enter' && activeIdx >= 0) { e.preventDefault(); pick(items[activeIdx]); }
    else if (e.key === 'Escape') { close(); }
  });

  document.addEventListener('click', function(e) {
    if (!e.target.closest('#leadTrigger') && !e.target.closest('#leadDropdown')) close();
  });

  /* Require a valid selection on submit */
  triggerEl.closest('form').addEventListener('submit', function(e) {
    if (!hiddenEl.value) {
      e.preventDefault();
      triggerEl.style.borderColor = 'var(--danger)';
      triggerEl.style.boxShadow = '0 0 0 3px rgba(239,68,68,.15)';
      setTimeout(function(){ triggerEl.style.borderColor=''; triggerEl.style.boxShadow=''; }, 2000);
      open();
    }
  });
})();
</script>

<?php renderFooter(); ?>
