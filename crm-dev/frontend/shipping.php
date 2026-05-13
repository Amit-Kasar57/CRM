<?php
require_once '../backend/config.php';
require_once '../backend/includes/layout.php';
require_once '../backend/services/ShippingService.php';
requireLogin();

$_currentUser = currentUser();

// Handle Shipping Status Update via AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_shipping'])) {
    handleShippingStatusUpdate();
}

// Handle Shipping Address Update via AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_ship_addr'])) {
    handleShippingAddressUpdate();
}

// Handle Delete / Archive (Admin Only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['archive_appointment']) || isset($_POST['delete_appointment'])) && ($_currentUser['role'] ?? '') === 'admin') {
    handleAppointmentAction();
}

// Filters
$statusFilter = trim($_GET['status'] ?? '');
$search       = trim($_GET['search'] ?? '');

$rows = getShippingList($statusFilter, $search);

// Shipping Status visual mapping
$shippingStatuses = [
    'pending'    => ['⏳ Pending', '#f59e0b'],
    'processing' => ['📦 Processing', '#3b82f6'],
    'shipped'    => ['🚚 Shipped', '#8b5cf6'],
    'delivered'  => ['✅ Delivered', '#10b981'],
    'returned'   => ['↩ Returned', '#ef4444'],
];

renderHeader('Shipping Management', 'shipping', '<button type="button" class="btn btn-secondary btn-sm" onclick="printCompanyLabels()" id="company-print-btn">🏢 Print Company Label</button>');
?>

<div class="card">
  <div class="card-header">
    <span class="card-title">Shipping List (Training + Equipment)</span>
    <div style="display:flex;gap:10px">
      <button type="button" class="btn btn-primary btn-sm" onclick="printSelectedLabels()" id="print-btn" disabled>🖨️ Print Selected Labels</button>
    </div>
  </div>

  <form method="GET">
    <div class="filter-row">
      <select name="status" class="filter-select" style="width:160px" onchange="this.form.submit()">
        <option value="">All Shipping Statuses</option>
        <?php foreach ($shippingStatuses as $sVal => [$sLabel, $color]): ?>
        <option value="<?= $sVal ?>" <?= $statusFilter===$sVal ? 'selected' : '' ?>><?= $sLabel ?></option>
        <?php endforeach; ?>
      </select>

      <input type="text" name="search" value="<?= clean($search) ?>" placeholder="Search name, order #, address..." class="filter-input" style="max-width:300px">
      <button type="submit" class="btn btn-primary" style="height:40px">Search</button>
      <?php if ($search || $statusFilter): ?>
        <a href="shipping.php" class="btn btn-secondary" style="height:40px">Clear</a>
      <?php endif; ?>
    </div>
  </form>

  <?php if (empty($rows)): ?>
  <div class="empty-state">
    <div class="icon">📦</div>
    <h3>No shipping orders found</h3>
    <p>Try adjusting your filters or wait for new equipment orders.</p>
  </div>
  <?php else: ?>
  
  <form id="print-form" action="print_labels.php" method="POST" target="_blank">
      <input type="hidden" name="print_type" id="print-type-input" value="standard">
      <div class="table-wrap" style="margin-top: 15px;">
        <table>
          <thead>
            <tr>
              <th style="width: 40px; text-align: center;">
                <input type="checkbox" id="select-all" onclick="toggleSelectAll(this)" style="cursor: pointer;">
              </th>
              <th>Order Number</th>
              <th>Name</th>
              <th>Contact</th>
              <th>Course/Package</th>
              <th>Shipping Address</th>
              <th>Dates</th>
              <th style="width:150px">Shipping Status</th>
              <th style="width:60px"></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($rows as $row): 
                $rName = trim(clean($row['first_name'] . ' ' . $row['last_name'])) ?: 'Customer';
                $rPhone = clean($row['shipping_phone'] ?: $row['phone']);
                
                if (!empty($row['shipping_address_line1'])) {
                    $addrParts   = [$row['shipping_address_line1'], $row['shipping_address_line2'], $row['shipping_city'], $row['shipping_county'], $row['shipping_postcode'], $row['shipping_country']];
                    $hasShipAddr = true;
                } else {
                    // Fall back to full billing — it IS the shipping address for these customers
                    $addrParts   = [$row['address_line1'], $row['billing_addr2'], $row['billing_city'], $row['billing_county'], $row['billing_postcode'], $row['billing_country']];
                    $hasShipAddr = !empty($row['address_line1']); // treat as valid if billing exists
                }
                $addrFiltered = array_values(array_filter(array_map('trim', $addrParts)));
                $rAddress = count($addrFiltered) > 0
                    ? implode(', ', array_map('clean', $addrFiltered))
                    : '<em style="color:var(--muted)">No address provided</em>';
            ?>
            <tr style="<?= !$hasShipAddr && empty($row['address_line1']) ? 'background: #fffbeb;' : '' ?>">
              <td style="text-align: center;">
                <input type="checkbox" name="appt_ids[]" value="<?= $row['id'] ?>" class="label-checkbox" onclick="updatePrintButton()" style="cursor: pointer;">
              </td>
              <td>
                <a href="appointment_view.php?id=<?= $row['id'] ?>" style="font-weight:600;color:var(--teal);text-decoration:none">
                  <?= $row['woo_order_id'] ? '#' . clean($row['woo_order_id']) : 'CRM-' . $row['id'] ?>
                </a>
              </td>
              <td>
                <span style="font-weight:600;color:var(--navy)"><?= $rName ?></span>
              </td>
              <td style="font-size:13px;color:var(--muted);">
                <?php if ($rPhone): ?>
                <small>📞 <?= $rPhone ?></small>
                <?php endif; ?>
              </td>
              <td style="font-size:13px; max-width: 180px;">
                <span style="font-weight:600;color:var(--navy)"><?= clean($row['course_name'] ?: $row['woo_product_name']) ?></span><br>
                <small style="color:var(--muted)"><?= clean($row['course_type']) ?></small>
              </td>
              <td style="font-size: 13px; max-width: 250px;">
                <div id="addr-display-<?= $row['id'] ?>" style="white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="<?= clean(str_replace(', ', "\n", $rAddress)) ?>"><?= $rAddress ?></div>
              </td>
              <td style="font-size: 12px; color: var(--muted);">
                Ordered: <strong><?= date('d M Y', strtotime($row['order_date'])) ?></strong><br>
                Shipped: <strong id="sdate-<?= $row['id'] ?>"><?= $row['shipping_date'] ? date('d M Y', strtotime($row['shipping_date'])) : '—' ?></strong>
              </td>
              <td>
                <select class="shipping-select" data-id="<?= $row['id'] ?>"
                        style="width:100%;padding:6px 8px;border-radius:7px;font-size:12px;
                               font-family:Poppins,sans-serif;cursor:pointer;font-weight:600;
                               border:1.5px solid <?= $shippingStatuses[$row['shipping_status']][1] ?? '#e2e8f0' ?>;
                               background:<?= $shippingStatuses[$row['shipping_status']][1] ?? '#e2e8f0' ?>18;
                               color:<?= $shippingStatuses[$row['shipping_status']][1] ?? 'var(--slate)' ?>">
                  <?php foreach ($shippingStatuses as $val => [$label, $color]): ?>
                  <option value="<?= $val ?>" <?= $row['shipping_status'] === $val ? 'selected' : '' ?> style="color:<?= $color ?>"><?= $label ?></option>
                  <?php endforeach; ?>
                </select>
                <div id="save-ind-<?= $row['id'] ?>" style="font-size:11px;color:var(--teal);display:none;margin-top:3px;text-align:center">✓ Saved</div>
              </td>
              <td>
                <div class="crm-actions-wrap" style="position:relative;display:inline-block">
                  <button type="button" class="crm-actions-toggle" style="display:inline-flex;align-items:center;gap:5px;padding:5px 10px;
                       border-radius:7px;background:var(--bg);border:1px solid var(--border);
                       color:var(--slate);cursor:pointer;font-size:12px;font-weight:600;" 
                       onclick="toggleActionsMenu(this)">
                    Actions ▾
                  </button>
                  <div class="crm-actions-menu" style="display:none;position:absolute;right:0;top:calc(100% + 4px);
                       min-width:140px;background:#fff;border:1px solid var(--border);
                       border-radius:10px;box-shadow:0 4px 16px rgba(0,0,0,.1);z-index:200;overflow:hidden">
                    <a href="appointment_view.php?id=<?= $row['id'] ?>" style="display:block;padding:8px 14px;font-size:13px;color:var(--slate);text-decoration:none">View Order</a>
                    <a href="lead_edit.php?id=<?= $row['lead_id'] ?>" style="display:block;padding:8px 14px;font-size:13px;color:var(--slate);text-decoration:none">Edit Details</a>
                    <a href="#" onclick="printSingleLabel(<?= $row['id'] ?>); return false;" style="display:block;padding:8px 14px;font-size:13px;color:var(--slate);text-decoration:none">🖨️ Print Label</a>
                    
                    <?php if (($_currentUser['role'] ?? '') === 'admin'): ?>
                    <div style="height:1px;background:var(--border);margin:2px 0"></div>
                    <button type="button" onclick="submitActionForm(<?= $row['id'] ?>, 'archive_appointment')" style="width:100%;padding:8px 14px;font-size:13px;color:#ef4444;background:none;border:none;text-align:left;cursor:pointer">Archive</button>
                    <button type="button" onclick="submitActionForm(<?= $row['id'] ?>, 'delete_appointment')" style="width:100%;padding:8px 14px;font-size:13px;color:#b91c1c;background:none;border:none;text-align:left;cursor:pointer">Delete</button>
                    <?php endif; ?>
                  </div>
                </div>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
  </form>
  
  <!-- Hidden form for Admin actions -->
  <form id="admin-action-form" method="POST" style="display:none;">
      <input type="hidden" name="appt_id" id="admin-action-id" value="">
      <input type="hidden" name="action_type" id="admin-action-type" value="1">
  </form>

  <?php endif; ?>
</div>

<script>
// Toggle select all checkboxes
function toggleSelectAll(master) {
    var checkboxes = document.querySelectorAll('.label-checkbox');
    checkboxes.forEach(function(cb) {
        cb.checked = master.checked;
    });
    updatePrintButton();
}

// Enable/Disable Print button
function updatePrintButton() {
    var checked = document.querySelectorAll('.label-checkbox:checked').length;
    var btn = document.getElementById('print-btn');
    btn.disabled = (checked === 0);
    btn.textContent = checked > 0 ? '🖨️ Print Selected (' + checked + ')' : '🖨️ Print Selected Labels';
}

function printSelectedLabels() {
    document.getElementById('print-type-input').value = 'standard';
    document.getElementById('print-form').submit();
}

function printCompanyLabels() {
    var count = prompt('How many pages of company labels do you want to print?', '1');
    if (count === null) return;
    count = parseInt(count, 10);
    if (isNaN(count) || count < 1) { alert('Please enter a valid number.'); return; }
    var form = document.getElementById('print-form');
    var existing = form.querySelector('input[name="page_count"]');
    if (existing) existing.remove();
    var input = document.createElement('input');
    input.type = 'hidden';
    input.name = 'page_count';
    input.value = count;
    form.appendChild(input);
    document.getElementById('print-type-input').value = 'company';
    form.submit();
}

// Handle Shipping Status Dropdown Change
document.querySelectorAll('.shipping-select').forEach(function(sel) {
    sel.addEventListener('change', function() {
        var id = this.getAttribute('data-id');
        var val = this.value;
        var selectEl = this;
        var ind = document.getElementById('save-ind-' + id);
        var sdate = document.getElementById('sdate-' + id);
        
        var colors = {
            'pending': '#f59e0b',
            'processing': '#3b82f6',
            'shipped': '#8b5cf6',
            'delivered': '#10b981',
            'returned': '#ef4444'
        };

        // Update styling instantly
        var col = colors[val] || '#e2e8f0';
        selectEl.style.borderColor = col;
        selectEl.style.backgroundColor = col + '18';
        selectEl.style.color = col;

        // AJAX Save
        fetch('shipping.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: 'update_shipping=1&ajax=1&appt_id=' + id + '&status=' + encodeURIComponent(val)
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data.success) {
                ind.style.display = 'block';
                setTimeout(function() { ind.style.display = 'none'; }, 2000);
                // Update shipped date visually if shipped/delivered
                if ((val === 'shipped' || val === 'delivered') && sdate.textContent === '—') {
                    var d = new Date();
                    sdate.textContent = d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
                }
            }
        });
    });
});

// Dropdown Action Menu
function toggleActionsMenu(btn) {
    var menu = btn.nextElementSibling;
    var isVisible = menu.style.display === 'block';
    // Close all others
    document.querySelectorAll('.crm-actions-menu').forEach(function(m) { m.style.display = 'none'; });
    if (!isVisible) {
        menu.style.display = 'block';
    }
}

// Close menus when clicking outside
document.addEventListener('click', function(e) {
    if (!e.target.closest('.crm-actions-wrap')) {
        document.querySelectorAll('.crm-actions-menu').forEach(function(m) { m.style.display = 'none'; });
    }
});

// Print a single label by submitting a temporary form to print_labels.php
function printSingleLabel(apptId) {
    document.querySelectorAll('.crm-actions-menu').forEach(function(m) { m.style.display = 'none'; });
    var form = document.createElement('form');
    form.method = 'POST';
    form.action = 'print_labels.php';
    form.target = '_blank';
    var input = document.createElement('input');
    input.type = 'hidden';
    input.name = 'appt_ids[]';
    input.value = apptId;
    form.appendChild(input);
    document.body.appendChild(form);
    form.submit();
    document.body.removeChild(form);
}

// Submit Admin Actions
function submitActionForm(id, actionName) {
    var msg = actionName === 'delete_appointment' ? 'Permanently delete this order?' : 'Archive this order?';
    if (!confirm(msg)) return;
    
    var form = document.getElementById('admin-action-form');
    document.getElementById('admin-action-id').value = id;
    
    // Create an input for the specific action name to match POST handling
    var actionInput = document.createElement('input');
    actionInput.type = 'hidden';
    actionInput.name = actionName;
    actionInput.value = '1';
    form.appendChild(actionInput);
    
    form.submit();
}

// ── Shipping Address Edit Modal ───────────────────────────────────────────
var _shipEditId = 0;

function openShipEdit(id, fn, ln, a1, a2, city, county, postcode, country, phone) {
    _shipEditId = id;
    document.getElementById('se-addr1').value   = a1      || '';
    document.getElementById('se-addr2').value   = a2      || '';
    document.getElementById('se-city').value    = city    || '';
    document.getElementById('se-county').value  = county  || '';
    document.getElementById('se-post').value    = postcode|| '';
    document.getElementById('se-country').value = country || '';
    document.getElementById('se-phone').value   = phone   || '';
    document.getElementById('ship-edit-modal').style.display = 'flex';
}

function closeShipEdit() {
    document.getElementById('ship-edit-modal').style.display = 'none';
}

function saveShipAddr() {
    var btn = document.getElementById('se-save-btn');
    btn.disabled = true;
    btn.textContent = 'Saving…';

    var fields = {
        appt_id:         _shipEditId,
        update_ship_addr: 1,
        ship_addr1:      document.getElementById('se-addr1').value.trim(),
        ship_addr2:      document.getElementById('se-addr2').value.trim(),
        ship_city:       document.getElementById('se-city').value.trim(),
        ship_county:     document.getElementById('se-county').value.trim(),
        ship_postcode:   document.getElementById('se-post').value.trim(),
        ship_country:    document.getElementById('se-country').value.trim(),
        ship_phone:      document.getElementById('se-phone').value.trim(),
    };

    var body = Object.keys(fields).map(function(k) {
        return encodeURIComponent(k) + '=' + encodeURIComponent(fields[k]);
    }).join('&');

    fetch('shipping.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body: body})
    .then(function(r){ return r.json(); })
    .then(function(data) {
        if (data.success) {
            // Update the display cell without a page reload
            var parts = [fields.ship_addr1, fields.ship_addr2, fields.ship_city, fields.ship_county, fields.ship_postcode, fields.ship_country].filter(function(v){ return v !== ''; });
            var display = document.getElementById('addr-display-' + _shipEditId);
            var badge   = document.getElementById('addr-badge-'   + _shipEditId);
            if (parts.length) {
                display.innerHTML = parts.map(function(p){ return p.replace(/</g,'&lt;'); }).join(', ');
                badge.innerHTML = '';
            }
            closeShipEdit();
        }
        btn.disabled = false;
        btn.textContent = 'Save';
    });
}

document.getElementById('ship-edit-modal').addEventListener('click', function(e) {
    if (e.target === this) closeShipEdit();
});
</script>

<!-- Shipping Address Edit Modal -->
<div id="ship-edit-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.5);z-index:1000;align-items:center;justify-content:center">
  <div style="background:#fff;border-radius:14px;width:min(520px,95vw);box-shadow:0 20px 60px rgba(0,0,0,0.25);overflow:hidden">
    <div style="padding:16px 20px;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center">
      <strong style="font-size:15px;color:var(--navy)">Edit Shipping Address</strong>
      <button onclick="closeShipEdit()" style="background:none;border:none;font-size:20px;cursor:pointer;color:var(--muted);line-height:1">✕</button>
    </div>
    <div style="padding:20px;display:grid;grid-template-columns:1fr 1fr;gap:12px">
      <div style="grid-column:1/-1"><label style="font-size:12px;color:var(--muted);font-weight:600">Address Line 1</label><input id="se-addr1" type="text" style="width:100%;margin-top:4px"></div>
      <div style="grid-column:1/-1"><label style="font-size:12px;color:var(--muted);font-weight:600">Address Line 2</label><input id="se-addr2" type="text" style="width:100%;margin-top:4px"></div>
      <div><label style="font-size:12px;color:var(--muted);font-weight:600">City / Town</label><input id="se-city" type="text" style="width:100%;margin-top:4px"></div>
      <div><label style="font-size:12px;color:var(--muted);font-weight:600">County</label><input id="se-county" type="text" style="width:100%;margin-top:4px"></div>
      <div><label style="font-size:12px;color:var(--muted);font-weight:600">Postcode</label><input id="se-post" type="text" style="width:100%;margin-top:4px"></div>
      <div><label style="font-size:12px;color:var(--muted);font-weight:600">Country</label><input id="se-country" type="text" style="width:100%;margin-top:4px"></div>
      <div style="grid-column:1/-1"><label style="font-size:12px;color:var(--muted);font-weight:600">Phone</label><input id="se-phone" type="tel" style="width:100%;margin-top:4px"></div>
    </div>
    <div style="padding:14px 20px;border-top:1px solid var(--border);display:flex;gap:10px;justify-content:flex-end">
      <button onclick="closeShipEdit()" class="btn btn-secondary btn-sm">Cancel</button>
      <button id="se-save-btn" onclick="saveShipAddr()" class="btn btn-primary btn-sm">Save</button>
    </div>
  </div>
</div>

<?php renderFooter(); ?>
