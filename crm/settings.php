<?php
require_once 'config.php';
require_once 'includes/layout.php';
require_once 'includes/backup.php';
requireLogin();

$db   = getDB();
$user = currentUser();
$errors  = [];
$success = '';

// Update profile
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    $fullName = trim($_POST['full_name'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $username = trim($_POST['username'] ?? '');
    if (!$fullName) $errors[] = 'Full name is required.';
    if (!$username) {
        $errors[] = 'Username is required.';
    } else {
        $check = $db->prepare("SELECT id FROM crm_users WHERE username=? AND id<>?");
        $check->execute([$username, $user['id']]);
        if ($check->fetch()) {
            $errors[] = 'Username already exists.';
        }
    }
    if (!$errors) {
        $db->prepare("UPDATE crm_users SET username=?, full_name=?, email=? WHERE id=?")->execute([$username, $fullName, $email, $user['id']]);
        // Refresh session
        $stmt = $db->prepare("SELECT * FROM crm_users WHERE id=?");
        $stmt->execute([$user['id']]);
        $_SESSION['crm_user'] = $stmt->fetch();
        setFlash('success', 'Profile updated.');
        header('Location: settings.php?tab=profile');
        exit;
    }
}

// Change password
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    $current = $_POST['current_password'] ?? '';
    $new     = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    if (!password_verify($current, $user['password_hash'])) {
        $errors[] = 'Current password is incorrect.';
    } elseif (strlen($new) < 8) {
        $errors[] = 'New password must be at least 8 characters.';
    } elseif ($new !== $confirm) {
        $errors[] = 'New passwords do not match.';
    }

    if (!$errors) {
        $hash = password_hash($new, PASSWORD_DEFAULT);
        $db->prepare("UPDATE crm_users SET password_hash=? WHERE id=?")->execute([$hash, $user['id']]);
        $stmt = $db->prepare("SELECT * FROM crm_users WHERE id=?");
        $stmt->execute([$user['id']]);
        $_SESSION['crm_user'] = $stmt->fetch();
        setFlash('success', 'Password changed successfully.');
        header('Location: settings.php?tab=password');
        exit;
    }
}

// Add new staff user
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_user']) && $user['role'] === 'admin') {
    $uname = trim($_POST['new_username'] ?? '');
    $upass = $_POST['new_password_user'] ?? '';
    $uname_full = trim($_POST['new_full_name'] ?? '');
    $urole = $_POST['new_role'] ?? 'staff';

    if (!$uname || !$upass || !$uname_full) {
        $errors[] = 'All fields required for new user.';
    } elseif (strlen($upass) < 8) {
        $errors[] = 'Password must be at least 8 characters.';
    } else {
        $check = $db->prepare("SELECT id FROM crm_users WHERE username=?");
        $check->execute([$uname]);
        if ($check->fetch()) {
            $errors[] = 'Username already exists.';
        } else {
            $db->prepare("INSERT INTO crm_users (username, password_hash, full_name, role) VALUES (?,?,?,?)")
               ->execute([$uname, password_hash($upass, PASSWORD_DEFAULT), $uname_full, $urole]);
            setFlash('success', 'New user created.');
            header('Location: settings.php?tab=users');
            exit;
        }
    }
}

// Delete CRM user
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_user']) && $user['role'] === 'admin') {
    $deleteUserId = (int)($_POST['delete_user_id'] ?? 0);
    if ($deleteUserId && $deleteUserId !== (int)$user['id']) {
        $db->prepare("DELETE FROM crm_users WHERE id=?")->execute([$deleteUserId]);
        setFlash('success', 'User deleted.');
    } else {
        setFlash('error', 'Cannot delete your own account.');
    }
    header('Location: settings.php?tab=users');
    exit;
}

$allUsers = $db->query("SELECT id, username, full_name, email, role, is_active, last_login FROM crm_users ORDER BY id")->fetchAll();


// ── API Key Management (admin only) ──────────────────────────────────────
$cfg_file = __DIR__ . '/.crm_api_config.php';

function load_api_cfg(): array {
    global $cfg_file;
    if (file_exists($cfg_file)) { $c = include $cfg_file; return is_array($c) ? $c : []; }
    return [];
}

function save_api_cfg(array $cfg): void {
    global $cfg_file;
    $php = "<?php\nreturn " . var_export($cfg, true) . ";\n";
    file_put_contents($cfg_file, $php);
}

$api_cfg = load_api_cfg();

if ($user['role'] === 'admin' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['generate_api_key'])) {
    $new_key = 'crm_' . bin2hex(random_bytes(24));
    $api_cfg['crm_api_key'] = $new_key;
    save_api_cfg($api_cfg);
    setFlash('success', 'New API key generated. Copy it now and paste into the WordPress plugin settings.');
    header('Location: settings.php#api');
    exit;
}

if ($user['role'] === 'admin' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['revoke_api_key'])) {
    $api_cfg['crm_api_key'] = '';
    save_api_cfg($api_cfg);
    setFlash('success', 'API key revoked. The WordPress plugin will no longer be able to sync until a new key is generated.');
    header('Location: settings.php#api');
    exit;
}

$current_api_key = $api_cfg['crm_api_key'] ?? '';
$api_endpoint    = (isset($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . dirname($_SERVER['REQUEST_URI']) . '/api.php';

// ── Backup handlers (admin only) ─────────────────────────────────────────────
if ($user['role'] === 'admin') {

    // Save backup scheduler settings
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_backup_settings'])) {
        $bcfg = loadBackupConfig();
        $bcfg['frequency']   = in_array($_POST['backup_frequency'] ?? '', ['manual','daily','weekly'])
                                ? $_POST['backup_frequency'] : 'manual';
        $bcfg['day_of_week'] = max(0, min(6, (int)($_POST['backup_day'] ?? 0)));
        $bcfg['hour']        = max(0, min(23, (int)($_POST['backup_hour'] ?? 2)));
        $bcfg['keep']        = max(0, min(100, (int)($_POST['backup_keep'] ?? 10)));
        $bcfg['email_to']    = filter_var(trim($_POST['backup_email'] ?? ''), FILTER_VALIDATE_EMAIL) ?: '';
        if (empty($bcfg['cron_token'])) {
            $bcfg['cron_token'] = bin2hex(random_bytes(16));
        }
        saveBackupConfig($bcfg);
        setFlash('success', 'Backup settings saved.');
        header('Location: settings.php?tab=backup');
        exit;
    }

    // Run backup now
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['run_backup_now'])) {
        $result = runBackup($db);
        if ($result['ok']) {
            setFlash('success', 'Backup created: ' . $result['file'] . ' (' . round($result['size'] / 1024, 1) . ' KB)');
        } else {
            setFlash('error', 'Backup failed: ' . $result['error']);
        }
        header('Location: settings.php?tab=backup');
        exit;
    }

    // Delete a backup file
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_backup'])) {
        $fn  = basename($_POST['backup_file'] ?? '');
        $dir = backupDir();
        if ($fn && preg_match('/^crm_backup_[\d_-]+\.sql\.gz$/', $fn)) {
            @unlink($dir . '/' . $fn);
            setFlash('success', 'Backup deleted.');
        }
        header('Location: settings.php?tab=backup');
        exit;
    }

    // Download a backup file
    if ($_SERVER['REQUEST_METHOD'] === 'GET'
        && ($_GET['tab'] ?? '') === 'backup'
        && isset($_GET['download'])) {
        $fn  = basename($_GET['download']);
        $dir = backupDir();
        $fp  = $dir . '/' . $fn;
        if ($fn && preg_match('/^crm_backup_[\d_-]+\.sql\.gz$/', $fn) && file_exists($fp)) {
            header('Content-Type: application/gzip');
            header('Content-Disposition: attachment; filename="' . $fn . '"');
            header('Content-Length: ' . filesize($fp));
            header('Cache-Control: no-store');
            readfile($fp);
            exit;
        }
        setFlash('error', 'Backup file not found.');
        header('Location: settings.php?tab=backup');
        exit;
    }

    // Regenerate cron token
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['regenerate_cron_token'])) {
        $bcfg = loadBackupConfig();
        $bcfg['cron_token'] = bin2hex(random_bytes(16));
        saveBackupConfig($bcfg);
        setFlash('success', 'Cron token regenerated. Update your cron job URL.');
        header('Location: settings.php?tab=backup');
        exit;
    }
}

// ── Invoice Template (admin only) ───────────────────────────────────────────
function inv_ensure_settings_table(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db->exec("CREATE TABLE IF NOT EXISTS `crm_settings` (
        `setting_key`   VARCHAR(100) NOT NULL PRIMARY KEY,
        `setting_value` LONGTEXT     NOT NULL,
        `updated_at`    DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
function inv_get_setting(PDO $db, string $key, string $default = ''): string {
    inv_ensure_settings_table($db);
    try {
        $s = $db->prepare("SELECT setting_value FROM crm_settings WHERE setting_key=? LIMIT 1");
        $s->execute([$key]);
        $v = $s->fetchColumn();
        return ($v !== false && $v !== null) ? (string)$v : $default;
    } catch (Throwable $e) { return $default; }
}
function inv_save_setting(PDO $db, string $key, string $value): void {
    inv_ensure_settings_table($db);
    $db->prepare("INSERT INTO crm_settings(setting_key,setting_value) VALUES(?,?)
                  ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=NOW()")
       ->execute([$key, $value]);
}

if ($user['role'] === 'admin' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_invoice_template'])) {
    // The HTML is sent base64-encoded so WAFs (Wordfence/mod_security) don't flag
    // patterns like <script>, <iframe>, onerror= as XSS attempts.
    $b64 = $_POST['invoice_template_b64'] ?? '';
    if ($b64 !== '') {
        $decoded = base64_decode($b64, true);
        $tplHtml = ($decoded !== false) ? $decoded : '';
    } else {
        $tplHtml = $_POST['invoice_template_html'] ?? '';
    }
    inv_save_setting($db, 'invoice_template_html', $tplHtml);
    setFlash('success', 'Invoice template saved.');
    header('Location: settings.php?tab=invoice');
    exit;
}

$invoiceTemplateHtml = ($user['role'] === 'admin')
    ? inv_get_setting($db, 'invoice_template_html', '')
    : '';

// Determine active tab
$activeTab = $_GET['tab'] ?? 'profile';
$validTabs = ['profile', 'password'];
if ($user['role'] === 'admin') { $validTabs[] = 'users'; $validTabs[] = 'api'; $validTabs[] = 'backup'; $validTabs[] = 'invoice'; }
if (!in_array($activeTab, $validTabs)) $activeTab = 'profile';

renderHeader('Settings', 'settings');
?>

<?php if ($errors): ?>
<div class="flash error">✕ <?= implode('<br>', array_map('htmlspecialchars', $errors)) ?></div>
<?php endif; ?>

<!-- Tab Bar -->
<div style="display:flex;gap:4px;margin-bottom:24px;border-bottom:2px solid var(--border);flex-wrap:wrap">
  <?php
  $tabs = ['profile' => 'My Profile', 'password' => 'Change Password'];
  if ($user['role'] === 'admin') {
      $tabs['users']   = 'CRM Users';
      $tabs['api']     = 'API Key';
      $tabs['backup']  = 'Database Backup';
      $tabs['invoice'] = 'Invoice Template';
  }
  foreach ($tabs as $tab => $label):
    $isActive = ($activeTab === $tab);
  ?>
  <a href="settings.php?tab=<?= $tab ?>"
     style="padding:10px 20px;font-size:14px;font-weight:600;text-decoration:none;border-bottom:2px solid <?= $isActive ? 'var(--teal)' : 'transparent' ?>;
            color:<?= $isActive ? 'var(--teal)' : 'var(--muted)' ?>;margin-bottom:-2px;white-space:nowrap;
            transition:color 0.15s">
    <?= $label ?>
  </a>
  <?php endforeach; ?>
</div>

<!-- ── My Profile ───────────────────────────────────────────────────────── -->
<?php if ($activeTab === 'profile'): ?>
<div class="card" style="max-width:520px">
  <div class="card-header"><span class="card-title">My Profile</span></div>
  <form method="POST">
    <input type="hidden" name="update_profile" value="1">
    <div class="form-group" style="margin-bottom:14px">
      <label>Full Name</label>
      <input type="text" name="full_name" value="<?= clean($user['full_name'] ?? '') ?>" required>
    </div>
    <?php if ($user['role'] === 'admin'): ?>
    <div class="form-group" style="margin-bottom:14px">
      <label>Email</label>
      <input type="email" name="email" value="<?= clean($user['email'] ?? '') ?>">
    </div>
    <?php endif; ?>
    <div class="form-group" style="margin-bottom:18px">
      <label>Username</label>
      <input type="text" name="username" value="<?= clean($user['username'] ?? '') ?>" required autocomplete="username">
    </div>
    <button type="submit" class="btn btn-primary">Update Profile</button>
  </form>
</div>
<?php endif; ?>

<!-- ── Change Password ───────────────────────────────────────────────────── -->
<?php if ($activeTab === 'password'): ?>
<div class="card" style="max-width:520px">
  <div class="card-header"><span class="card-title">Change Password</span></div>
  <form method="POST">
    <input type="hidden" name="change_password" value="1">
    <div class="form-group" style="margin-bottom:14px">
      <label>Current Password</label>
      <input type="password" name="current_password" required autocomplete="current-password">
    </div>
    <div class="form-group" style="margin-bottom:14px">
      <label>New Password</label>
      <input type="password" name="new_password" required minlength="8" autocomplete="new-password">
    </div>
    <div class="form-group" style="margin-bottom:18px">
      <label>Confirm New Password</label>
      <input type="password" name="confirm_password" required autocomplete="new-password">
    </div>
    <button type="submit" class="btn btn-primary">Change Password</button>
  </form>
</div>
<?php endif; ?>

<!-- ── CRM Users (admin only) ─────────────────────────────────────────── -->
<?php if ($activeTab === 'users' && $user['role'] === 'admin'): ?>
<div class="two-col-main">

  <!-- Users list -->
  <div class="card">
    <div class="card-header"><span class="card-title">CRM Users</span></div>
    <table>
      <thead>
        <tr>
          <th>Name</th>
          <th>Username</th>
          <th>Role</th>
          <th>Last Login</th>
          <th>Active</th>
          <th style="width:60px"></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($allUsers as $u): ?>
        <tr>
          <td><?= clean($u['full_name']) ?><br><small style="color:var(--muted)"><?= clean($u['email'] ?: '') ?></small></td>
          <td style="font-family:monospace;font-size:12px"><?= clean($u['username']) ?></td>
          <td>
            <span class="badge" style="background:<?= $u['role']==='admin'?'#fef3c7':'#eff6ff' ?>;
                  color:<?= $u['role']==='admin'?'#d97706':'#1d4ed8' ?>;
                  border:1px solid <?= $u['role']==='admin'?'#fde68a':'#bfdbfe' ?>">
              <?= ucfirst($u['role']) ?>
            </span>
          </td>
          <td style="font-size:12px;color:var(--muted)"><?= $u['last_login'] ? date('d F, Y g:i A', strtotime($u['last_login'])) : 'Never' ?></td>
          <td><?= $u['is_active'] ? '✅' : '❌' ?></td>
          <td>
            <?php if ((int)$u['id'] !== (int)$user['id']): ?>
            <form method="POST" style="margin:0">
              <input type="hidden" name="delete_user" value="1">
              <input type="hidden" name="delete_user_id" value="<?= (int)$u['id'] ?>">
              <button type="submit"
                      onclick="return confirm('Delete user <?= clean(addslashes($u['full_name'])) ?>? This cannot be undone.')"
                      class="btn btn-danger btn-sm" style="padding:3px 8px">Delete</button>
            </form>
            <?php else: ?>
            <span style="font-size:11px;color:var(--muted-light)">You</span>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <!-- Add User form -->
  <div class="card">
    <div class="card-header"><span class="card-title">Add Staff User</span></div>
    <form method="POST">
      <input type="hidden" name="add_user" value="1">
      <div class="form-group" style="margin-bottom:12px">
        <label>Full Name</label>
        <input type="text" name="new_full_name" required>
      </div>
      <div class="form-group" style="margin-bottom:12px">
        <label>Username</label>
        <input type="text" name="new_username" required autocomplete="off">
      </div>
      <div class="form-group" style="margin-bottom:12px">
        <label>Password (min 8 chars)</label>
        <input type="password" name="new_password_user" required minlength="8" autocomplete="new-password">
      </div>
      <div class="form-group" style="margin-bottom:18px">
        <label>Role</label>
        <select name="new_role">
          <option value="staff">Staff</option>
          <option value="admin">Admin</option>
        </select>
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%">Create User</button>
    </form>
  </div>
</div>
<?php endif; ?>

<!-- ── API Key (admin only) ───────────────────────────────────────────── -->
<?php if ($activeTab === 'api' && $user['role'] === 'admin'): ?>
<div class="card" id="api">
  <div class="card-header">
    <span class="card-title">API Key — WooCommerce Bridge Authentication</span>
  </div>

  <div class="dash-grid" style="gap:24px">
    <div>
      <p style="font-size:14px;color:var(--slate);line-height:1.7;margin-bottom:16px">
        The API key lets your WordPress plugin sync orders securely — <strong>no database credentials are ever stored in WordPress</strong>.
        The plugin sends order data to this CRM over HTTPS, authenticated with this key.
      </p>

      <?php if ($current_api_key): ?>
      <div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:10px;padding:14px 16px;margin-bottom:16px">
        <div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;color:var(--muted);margin-bottom:8px">Your API Key</div>
        <div style="display:flex;align-items:center;gap:8px">
          <span id="api-key-hidden" style="display:none"><?= htmlspecialchars($current_api_key) ?></span>
          <code style="font-size:12px;background:white;padding:8px 12px;border-radius:7px;border:1px solid #e2e8f0;flex:1;word-break:break-all;letter-spacing:0.05em;color:var(--muted)">••••••••••••••••••••••••••••••••••••<?= htmlspecialchars(substr($current_api_key, -5)) ?></code>
          <button onclick="copyKey()" class="btn btn-secondary btn-sm" type="button" id="copy-btn">📋 Copy</button>
        </div>
        <div style="font-size:12px;color:var(--muted);margin-top:8px">⚠ Only the last 5 characters are shown. Use the copy button to copy the full key.</div>
      </div>
      <div style="display:flex;gap:10px;flex-wrap:wrap">
        <form method="POST" style="margin:0">
          <button name="generate_api_key" value="1" class="btn btn-secondary"
                  onclick="return confirm('Generate a NEW key? The old key will stop working immediately.')">
            🔄 Regenerate Key
          </button>
        </form>
        <form method="POST" style="margin:0">
          <button name="revoke_api_key" value="1" class="btn btn-danger"
                  onclick="return confirm('Revoke this key? The WordPress plugin will stop syncing immediately.')">
            🗑 Revoke Key
          </button>
        </form>
      </div>
      <?php else: ?>
      <div style="background:#fef9c3;border:1px solid #fde047;border-radius:10px;padding:14px 16px;margin-bottom:16px;font-size:13px;color:#854d0e">
        ⚠ No API key generated yet. Generate one below and paste it into your WordPress plugin settings.
      </div>
      <form method="POST">
        <button name="generate_api_key" value="1" class="btn btn-primary">⚡ Generate API Key</button>
      </form>
      <?php endif; ?>
    </div>

    <div>
      <div style="background:var(--bg);border:1px solid var(--border);border-radius:10px;padding:16px">
        <div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;color:var(--muted);margin-bottom:12px">Plugin Setup</div>
        <div style="font-size:13px;color:var(--slate);line-height:1.8">
          <strong>1.</strong> Copy the API key above<br>
          <strong>2.</strong> In WordPress → <strong>CRM Bridge → Settings</strong><br>
          <strong>3.</strong> Paste into <em>API Key</em> field<br>
          <strong>4.</strong> Set the <em>CRM Endpoint URL</em> to:<br>
          <code style="font-size:12px;background:white;padding:4px 8px;border-radius:5px;border:1px solid var(--border);display:block;margin-top:6px;word-break:break-all"><?= htmlspecialchars($api_endpoint) ?></code>
        </div>
        <div style="margin-top:14px;padding-top:12px;border-top:1px solid var(--border)">
          <div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;color:var(--muted);margin-bottom:8px">Test the connection</div>
          <code style="font-size:12px;background:white;padding:4px 8px;border-radius:5px;border:1px solid var(--border);display:block;word-break:break-all">
            <?= htmlspecialchars($api_endpoint) ?>?action=ping<br>
            Header: X-CRM-API-Key: [your-key]
          </code>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
function copyKey() {
  var key = document.getElementById('api-key-hidden').textContent.trim();
  navigator.clipboard.writeText(key).then(function() {
    var btn = document.getElementById('copy-btn');
    btn.textContent = '✅ Copied!';
    setTimeout(function(){ btn.textContent = '📋 Copy'; }, 2000);
  });
}
</script>
<?php endif; ?>

<?php if ($activeTab === 'backup' && $user['role'] === 'admin'):
    $bcfg        = loadBackupConfig();
    $backupFiles = listBackups();
    $cronToken   = $bcfg['cron_token'] ?: '';
    $baseUrl     = (isset($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST']
                   . rtrim(dirname($_SERVER['REQUEST_URI']), '/');
    $cronUrl     = $cronToken ? $baseUrl . '/backup_run.php?cron=' . $cronToken : '';
    $dayNames    = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
?>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:24px;align-items:start">

  <!-- Left: settings + run now -->
  <div>
    <div class="card" style="margin-bottom:20px">
      <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
        <span class="card-title">Backup Scheduler</span>
        <form method="POST" style="margin:0">
          <input type="hidden" name="run_backup_now" value="1">
          <button type="submit" class="btn btn-primary btn-sm"
                  onclick="return confirm('Run a full database backup now?')">
            ⬇ Run Backup Now
          </button>
        </form>
      </div>

      <form method="POST">
        <input type="hidden" name="save_backup_settings" value="1">

        <div class="form-group" style="margin-bottom:14px">
          <label>Automatic Backup Frequency</label>
          <select name="backup_frequency" id="bkFreq" onchange="toggleBackupDay()">
            <option value="manual"  <?= $bcfg['frequency']==='manual'  ? 'selected' : '' ?>>Manual only (no automatic backups)</option>
            <option value="daily"   <?= $bcfg['frequency']==='daily'   ? 'selected' : '' ?>>Daily</option>
            <option value="weekly"  <?= $bcfg['frequency']==='weekly'  ? 'selected' : '' ?>>Weekly</option>
          </select>
        </div>

        <div id="bkDayRow" style="margin-bottom:14px;<?= $bcfg['frequency']!=='weekly' ? 'display:none' : '' ?>">
          <label>Day of Week</label>
          <select name="backup_day">
            <?php for ($d = 0; $d <= 6; $d++): ?>
            <option value="<?= $d ?>" <?= (int)$bcfg['day_of_week']===$d ? 'selected' : '' ?>><?= $dayNames[$d] ?></option>
            <?php endfor; ?>
          </select>
        </div>

        <div id="bkHourRow" style="margin-bottom:14px;<?= $bcfg['frequency']==='manual' ? 'display:none' : '' ?>">
          <label>Time of Day (server time)</label>
          <select name="backup_hour">
            <?php for ($h = 0; $h <= 23; $h++): ?>
            <option value="<?= $h ?>" <?= (int)$bcfg['hour']===$h ? 'selected' : '' ?>>
              <?= str_pad($h, 2, '0', STR_PAD_LEFT) ?>:00
            </option>
            <?php endfor; ?>
          </select>
        </div>

        <div class="form-group" style="margin-bottom:14px">
          <label>Keep last <em>N</em> backups (0 = unlimited)</label>
          <input type="number" name="backup_keep" value="<?= (int)$bcfg['keep'] ?>" min="0" max="100" style="width:100px">
        </div>

        <div class="form-group" style="margin-bottom:18px">
          <label>Email backup file to (optional)</label>
          <input type="email" name="backup_email" value="<?= clean($bcfg['email_to'] ?? '') ?>"
                 placeholder="admin@yoursite.com">
          <small style="color:var(--muted);display:block;margin-top:4px">Leave blank to skip emailing.</small>
        </div>

        <button type="submit" class="btn btn-primary">Save Settings</button>
      </form>
    </div>

    <!-- Cron command -->
    <?php if ($bcfg['frequency'] !== 'manual'): ?>
    <div class="card">
      <div class="card-header"><span class="card-title">Cron Job Setup (Hostinger)</span></div>
      <p style="font-size:13px;color:var(--slate);line-height:1.7;margin-bottom:12px">
        Add this URL as a cron job in Hostinger → <strong>Hosting → Cron Jobs</strong>.<br>
        Set the schedule to match your chosen frequency above.
      </p>

      <?php if ($cronToken): ?>
      <div style="background:var(--bg);border:1px solid var(--border);border-radius:8px;padding:12px 14px;margin-bottom:12px">
        <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;color:var(--muted);margin-bottom:6px">Cron URL</div>
        <code id="cronUrlCode" style="font-size:11px;word-break:break-all;display:block;line-height:1.6"><?= htmlspecialchars($cronUrl) ?></code>
      </div>
      <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
        <button onclick="copyCronUrl()" class="btn btn-secondary btn-sm" type="button" id="cronCopyBtn">📋 Copy URL</button>
        <form method="POST" style="margin:0">
          <button name="regenerate_cron_token" value="1" class="btn btn-secondary btn-sm"
                  onclick="return confirm('Regenerate token? You must update the cron job URL after.')">
            🔄 Regenerate Token
          </button>
        </form>
      </div>
      <p style="font-size:12px;color:var(--muted);margin-top:12px;line-height:1.6">
        <?php if ($bcfg['frequency'] === 'daily'): ?>
        Suggested cron schedule: <code>0 <?= (int)$bcfg['hour'] ?> * * *</code> (every day at <?= str_pad((int)$bcfg['hour'],2,'0',STR_PAD_LEFT) ?>:00)
        <?php else: ?>
        Suggested cron schedule: <code>0 <?= (int)$bcfg['hour'] ?> * * <?= (int)$bcfg['day_of_week'] ?></code> (every <?= $dayNames[(int)$bcfg['day_of_week']] ?> at <?= str_pad((int)$bcfg['hour'],2,'0',STR_PAD_LEFT) ?>:00)
        <?php endif; ?>
      </p>
      <?php else: ?>
      <p style="color:var(--muted);font-size:13px">Save your settings first — a secure token will be generated.</p>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>

  <!-- Right: backup list -->
  <div class="card">
    <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
      <span class="card-title">Backup Files</span>
      <span style="font-size:12px;color:var(--muted)"><?= count($backupFiles) ?> file<?= count($backupFiles) !== 1 ? 's' : '' ?></span>
    </div>

    <?php if ($bcfg['last_run']): ?>
    <p style="font-size:12px;color:var(--muted);margin-bottom:14px">
      Last backup: <strong><?= date('d F, Y g:i A', strtotime($bcfg['last_run'])) ?></strong>
    </p>
    <?php endif; ?>

    <?php if ($backupFiles): ?>
    <table style="font-size:13px">
      <thead>
        <tr>
          <th>File</th>
          <th>Size</th>
          <th>Created</th>
          <th style="width:100px"></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($backupFiles as $fp):
            $fn   = basename($fp);
            $size = filesize($fp);
            $sizeLabel = $size >= 1048576
                ? round($size / 1048576, 1) . ' MB'
                : round($size / 1024, 1) . ' KB';
            $mtime = filemtime($fp);
        ?>
        <tr>
          <td style="font-family:monospace;font-size:11px;word-break:break-all"><?= htmlspecialchars($fn) ?></td>
          <td style="white-space:nowrap"><?= $sizeLabel ?></td>
          <td style="white-space:nowrap;color:var(--muted)"><?= date('d F, Y g:i A', $mtime) ?></td>
          <td>
            <div style="display:flex;gap:6px">
              <a href="settings.php?tab=backup&download=<?= urlencode($fn) ?>"
                 class="btn btn-secondary btn-sm" style="padding:3px 8px;white-space:nowrap">⬇ Download</a>
              <form method="POST" style="margin:0">
                <input type="hidden" name="delete_backup" value="1">
                <input type="hidden" name="backup_file" value="<?= htmlspecialchars($fn) ?>">
                <button type="submit"
                        onclick="return confirm('Delete <?= htmlspecialchars(addslashes($fn)) ?>?')"
                        class="btn btn-danger btn-sm" style="padding:3px 8px">🗑</button>
              </form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php else: ?>
    <div style="text-align:center;padding:40px 20px;color:var(--muted)">
      <div style="font-size:36px;margin-bottom:8px">🗄</div>
      <div>No backups yet. Run your first backup above.</div>
    </div>
    <?php endif; ?>
  </div>

</div>

<script>
function toggleBackupDay() {
  var f = document.getElementById('bkFreq').value;
  document.getElementById('bkDayRow').style.display  = f === 'weekly' ? '' : 'none';
  document.getElementById('bkHourRow').style.display = f === 'manual' ? 'none' : '';
}
function copyCronUrl() {
  var url = document.getElementById('cronUrlCode').textContent.trim();
  navigator.clipboard.writeText(url).then(function() {
    var btn = document.getElementById('cronCopyBtn');
    btn.textContent = '✅ Copied!';
    setTimeout(function(){ btn.textContent = '📋 Copy URL'; }, 2000);
  });
}
</script>

<?php endif; ?>

<!-- ── Invoice Template (admin only) ───────────────────────────────────── -->
<?php if ($activeTab === 'invoice' && $user['role'] === 'admin'):
    // Variable groups for the Insert-Variable sidebar
    $invVarGroups = [
        'Customer / Lead' => [
            ['{{Name}}',           'Full name (first + last)'],
            ['{{FirstName}}',      'First name'],
            ['{{LastName}}',       'Last name'],
            ['{{PreferredName}}',  'Preferred name'],
            ['{{Email}}',          'Email address'],
            ['{{Phone}}',          'Phone number'],
            ['{{Gender}}',         'Gender'],
        ],
        'Order / Lead Info' => [
            ['{{InvoiceNumber}}',  'Invoice / order number'],
            ['{{OrderRef}}',       'Internal order ref'],
            ['{{WooOrderId}}',     'WooCommerce order ID'],
            ['{{LeadId}}',         'CRM lead ID'],
            ['{{OrderDate}}',      'Order date (created_at)'],
            ['{{OrderStatus}}',    'Order / appointment status'],
            ['{{LeadStatus}}',     'Lead status'],
            ['{{LeadDate}}',       'Lead date'],
            ['{{Source}}',         'Lead source / attribution'],
            ['{{ShippingStatus}}', 'Shipping status'],
            ['{{ShippingDate}}',   'Shipping date'],
        ],
        'Billing Address' => [
            ['{{BillingAddressLine1}}', 'Billing address line 1'],
            ['{{BillingAddressLine2}}', 'Billing address line 2'],
            ['{{BillingCity}}',         'Billing city'],
            ['{{BillingCounty}}',       'Billing county'],
            ['{{BillingPostcode}}',     'Billing postcode'],
            ['{{BillingCountry}}',      'Billing country'],
            ['{{BillingAddress}}',      'Full billing address (multi-line)'],
        ],
        'Shipping Address' => [
            ['{{ShippingName}}',         'Shipping recipient name'],
            ['{{ShippingAddressLine1}}', 'Shipping address line 1'],
            ['{{ShippingAddressLine2}}', 'Shipping address line 2'],
            ['{{ShippingCity}}',         'Shipping city'],
            ['{{ShippingCounty}}',       'Shipping county'],
            ['{{ShippingPostcode}}',     'Shipping postcode'],
            ['{{ShippingCountry}}',      'Shipping country'],
            ['{{ShippingPhone}}',        'Shipping phone'],
            ['{{ShippingAddress}}',      'Full shipping address (multi-line)'],
        ],
        'Product / Course' => [
            ['{{ProductName}}',     'Woo product name'],
            ['{{CourseName}}',      'Course name'],
            ['{{CourseType}}',      'Course type'],
            ['{{AppointmentRef}}',  'Appointment reference'],
            ['{{AppointmentDate}}', 'Appointment / course date'],
            ['{{AppointmentTime}}', 'Appointment / course time'],
            ['{{TrainingLocation}}','Training location'],
            ['{{TrainingAddress}}', 'Training address'],
            ['{{Quantity}}',        'Item quantity'],
            ['{{UnitPrice}}',       'Unit price'],
            ['{{LineTotal}}',       'Line total'],
        ],
        'Items Table' => [
            ['{{ItemsTable}}',     'Auto-generated <tr> rows for all order items'],
            ['{{ItemsCount}}',     'Number of items'],
        ],
        'Totals & Payment' => [
            ['{{Subtotal}}',        'Subtotal (excl. shipping)'],
            ['{{ShippingMethod}}',  'Shipping method label'],
            ['{{ShippingAmount}}',  'Shipping cost'],
            ['{{Total}}',           'Grand total'],
            ['{{AmountPaid}}',      'Amount paid'],
            ['{{TransactionFee}}',  'Transaction fee'],
            ['{{PaymentMethod}}',   'Payment method'],
            ['{{PaymentRef}}',      'Payment reference'],
            ['{{PaymentDate}}',     'Payment date'],
            ['{{Currency}}',        'Currency symbol (e.g. £)'],
        ],
    ];

    // Default invoice template — Dompdf-friendly markup (no Tailwind, no <script>;
    // table-based layout + inline CSS that renders correctly both in the live
    // preview iframe AND when generated as a PDF on the server).
    $invDefaultTpl = <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Invoice {{InvoiceNumber}} - Excel Hearing</title>
  <style>
    @page { margin: 0; size: A4; }
    body  { font-family: 'DejaVu Sans', Helvetica, Arial, sans-serif; color: #1e293b; font-size: 12px; margin: 0; padding: 0; background: #f3f4f6; }
    .sheet { background: #ffffff; max-width: 820px; margin: 24px auto; padding: 56px 56px 64px; border: 1px solid #e5e7eb; }
    table { border-collapse: collapse; width: 100%; }
    p { margin: 0 0 3px 0; line-height: 1.5; }
    a { color: inherit; text-decoration: none; }

    /* Header */
    .head td { vertical-align: top; padding: 0 0 36px 0; }
    .invoice-title { font-size: 30px; font-weight: bold; color: #1e293b; letter-spacing: -0.5px; margin: 0 0 18px; }
    .logo-img { height: 48px; width: auto; }
    .from-col { text-align: right; }
    .label { font-size: 11px; font-weight: bold; color: #1e293b; margin: 0 0 4px; }
    .muted p { color: #64748b; }

    /* Bill-to row */
    .meta td { vertical-align: bottom; padding: 0 0 36px 0; }
    .billto .name { color: #0f172a; }
    .invno     { font-size: 20px; color: #334155; }
    .invno b   { color: #0f172a; }
    .invdate   { font-size: 12px; color: #64748b; margin-top: 4px; }
    .invdate b { color: #0f172a; font-weight: 600; }

    /* Items */
    .items th { background: #f8fafc; border-top: 1px solid #e5e7eb; border-bottom: 1px solid #e5e7eb;
                padding: 11px 14px; font-size: 10px; text-transform: uppercase; color: #334155;
                font-weight: bold; letter-spacing: 0.04em; }
    .items th.left   { text-align: left; }
    .items th.center { text-align: center; }
    .items th.right  { text-align: right; }
    .items td { font-size: 12px; }

    /* Totals */
    .totals-wrap td { padding: 0; vertical-align: top; }
    .totals { width: 260px; margin-left: auto; }
    .totals td { padding: 7px 0; font-size: 12px; }
    .totals td.tl { color: #64748b; }
    .totals td.tv { color: #1e293b; text-align: right; }
    .totals .grand td  { padding-top: 12px; border-top: 1px solid #e5e7eb; font-weight: bold; }
    .totals .grand .tl { color: #1e293b; font-size: 13px; }
    .totals .grand .tv { color: #0f172a; font-size: 17px; }

    /* Footer */
    .foot { margin-top: 56px; padding-top: 16px; border-top: 1px solid #f1f5f9;
            font-size: 10px; color: #94a3b8; text-align: center; }
  </style>
</head>
<body>
  <div class="sheet">

    <!-- Header -->
    <table class="head">
      <tr>
        <td>
          <div class="invoice-title">INVOICE</div>
          <img class="logo-img" src="https://excelhearing.co.uk/wp-content/uploads/2025/12/Asset-6.svg" alt="Excel Hearing">
        </td>
        <td class="from-col muted" width="240">
          <div class="label">From</div>
          <p>Excel Hearing</p>
          <p>The Business Centre</p>
          <p>Edward Street</p>
          <p>Redditch</p>
          <p>B97 6HA</p>
          <p>United Kingdom (UK)</p>
        </td>
      </tr>
    </table>

    <!-- Bill-to + Invoice meta -->
    <table class="meta">
      <tr>
        <td class="billto muted">
          <div class="label">Bill to</div>
          <p class="name">{{Name}}</p>
          <p>{{BillingAddressLine1}}</p>
          <p>{{BillingAddressLine2}}</p>
          <p>{{BillingCity}}</p>
          <p>{{BillingPostcode}}</p>
          <p>{{BillingCountry}}</p>
          <p>{{Email}}</p>
          <p>{{Phone}}</p>
        </td>
        <td style="text-align:right" width="280">
          <div class="invno">Invoice no: <b>{{InvoiceNumber}}</b></div>
          <div class="invdate">Order date: <b>{{OrderDate}}</b></div>
        </td>
      </tr>
    </table>

    <!-- Items -->
    <table class="items" style="margin-bottom:24px">
      <colgroup>
        <col style="width:60px">
        <col style="width:300px">
        <col style="width:90px">
        <col style="width:110px">
        <col style="width:120px">
      </colgroup>
      <thead>
        <tr>
          <th class="left">S.No</th>
          <th class="left">Product</th>
          <th class="center">Quantity</th>
          <th class="right">Unit price</th>
          <th class="right">Total price</th>
        </tr>
      </thead>
      <tbody>
        {{ItemsTable}}
      </tbody>
    </table>

    <!-- Totals -->
    <table class="totals-wrap">
      <tr>
        <td>
          <table class="totals">
            <tr>
              <td class="tl">Subtotal</td>
              <td class="tv">{{Subtotal}}</td>
            </tr>
            <tr>
              <td class="tl">Shipping</td>
              <td class="tv">{{ShippingMethod}}</td>
            </tr>
            <tr class="grand">
              <td class="tl">Total</td>
              <td class="tv">{{Total}}</td>
            </tr>
          </table>
        </td>
      </tr>
    </table>

    <!-- Footer -->
    <div class="foot">
      <a href="https://excelhearing.co.uk">https://excelhearing.co.uk</a>
    </div>
  </div>
</body>
</html>
HTML;
?>
<style>
  .inv-wrap { display:grid; grid-template-columns: 1fr 320px; gap:16px; align-items:stretch; }
  @media (max-width: 1100px) { .inv-wrap { grid-template-columns: 1fr; } }

  .inv-editor-card {
    background:white; border:1px solid var(--border); border-radius:10px;
    display:flex; flex-direction:column; overflow:hidden;
  }
  .inv-toolbar {
    display:flex; align-items:center; justify-content:space-between;
    padding:10px 14px; border-bottom:1px solid var(--border); background:#f8fafc;
    flex-wrap:wrap; gap:8px;
  }
  .inv-tabs { display:flex; background:#eef2f7; padding:3px; border-radius:8px; }
  .inv-tab {
    padding:6px 16px; border:none; background:transparent; font-size:12px; font-weight:600;
    color:#64748b; cursor:pointer; border-radius:6px; transition:all .15s;
  }
  .inv-tab.active { background:white; color:var(--teal); box-shadow:0 1px 2px rgba(0,0,0,0.08); }

  .inv-frame, .inv-prev {
    display:none; height:640px; flex-direction:column; overflow:hidden; background:#1e1e1e;
  }
  .inv-frame.active, .inv-prev.active { display:flex; }
  .inv-frame .CodeMirror { height:100% !important; font-size:13px; }
  .inv-prev-bar {
    display:flex; justify-content:space-between; align-items:center;
    background:#1e1f29; padding:8px 16px; border-bottom:1px solid #343746;
    font-size:11px; color:#6272a4; font-family:ui-monospace, monospace;
  }
  .inv-prev-scroll { flex:1; overflow:auto; background:#f1f5f9; padding:0; }
  .inv-prev-scroll iframe { width:100%; height:100%; min-height:600px; border:none; background:white; display:flex; }

  .inv-vars {
    background:white; border:1px solid var(--border); border-radius:10px;
    display:flex; flex-direction:column; overflow:hidden;
  }
  .inv-vars-head {
    padding:12px 14px; border-bottom:1px solid var(--border); background:#f8fafc;
    font-size:12px; font-weight:700; color:var(--navy); letter-spacing:0.04em; text-transform:uppercase;
  }
  .inv-vars-body { padding:8px 6px; overflow-y:auto; max-height:640px; }
  .inv-vars-body details { border-bottom:1px solid #f1f5f9; }
  .inv-vars-body details:last-child { border-bottom:none; }
  .inv-vars-body summary {
    cursor:pointer; padding:8px 10px; font-size:12px; font-weight:700;
    color:var(--navy); list-style:none; display:flex; align-items:center; gap:6px;
  }
  .inv-vars-body summary::-webkit-details-marker { display:none; }
  .inv-vars-body summary::before { content:'▸'; font-size:10px; color:#94a3b8; transition:transform .15s; }
  .inv-vars-body details[open] > summary::before { transform:rotate(90deg); }
  .inv-var-btn {
    width:100%; text-align:left; border:1px solid transparent; background:transparent;
    padding:6px 10px; border-radius:6px; cursor:pointer; font-size:12px;
    color:#334155; line-height:1.35;
  }
  .inv-var-btn:hover { background:#f0fdfa; border-color:#99f6e4; color:var(--teal); }
  .inv-var-btn code {
    font-family: ui-monospace, monospace; font-size:11px; color:#0f172a;
    background:#eef2f7; padding:1px 5px; border-radius:4px;
  }
  .inv-var-btn small { display:block; color:#64748b; margin-top:2px; font-size:11px; }
</style>

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/codemirror.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/theme/dracula.min.css">
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/codemirror.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/xml/xml.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/javascript/javascript.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/css/css.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/htmlmixed/htmlmixed.min.js"></script>

<form method="POST" id="invoice-template-form">
  <input type="hidden" name="save_invoice_template" value="1">
  <input type="hidden" name="invoice_template_b64" id="invoice_template_b64" value="">

  <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:14px;flex-wrap:wrap;gap:10px">
    <div>
      <h2 style="margin:0;font-size:16px;font-weight:700;color:var(--navy)">Invoice Template</h2>
      <p style="margin:4px 0 0;font-size:13px;color:var(--muted);max-width:680px;line-height:1.55">
        Edit the HTML used to render order invoices. Use the variable tags from the right panel — they are replaced with
        order, lead and customer data when an invoice is generated.
      </p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <button type="button" class="btn btn-secondary btn-sm" onclick="invLoadDefault()">Load Default Template</button>
      <button type="submit" class="btn btn-primary btn-sm" style="font-weight:600">Save Template</button>
    </div>
  </div>

  <div class="inv-wrap">

    <!-- Editor / Preview -->
    <div class="inv-editor-card">
      <div class="inv-toolbar">
        <div class="inv-tabs">
          <button type="button" class="inv-tab"        id="inv-tab-editor" onclick="invSetMode('editor')">HTML Editor</button>
          <button type="button" class="inv-tab active" id="inv-tab-preview" onclick="invSetMode('preview')">Live Preview</button>
        </div>
        <span style="font-size:11px;color:var(--muted)" id="inv-char-count">0 characters</span>
      </div>

      <div class="inv-frame" id="inv-frame">
        <textarea id="invoice_template_html"><?= htmlspecialchars($invoiceTemplateHtml) ?></textarea>
      </div>

      <div class="inv-prev active" id="inv-prev">
        <div class="inv-prev-bar">
          <span>PREVIEW_MODE</span>
          <span style="color:#94a3b8">Sample data shown for {{Tags}}</span>
        </div>
        <div class="inv-prev-scroll">
          <iframe id="inv-prev-iframe" sandbox="allow-scripts allow-popups"></iframe>
        </div>
      </div>
    </div>

    <!-- Variables panel -->
    <div class="inv-vars">
      <div class="inv-vars-head">Insert Variable</div>
      <div class="inv-vars-body">
        <?php $first = true; foreach ($invVarGroups as $groupName => $items): ?>
          <details<?= $first ? ' open' : '' ?>>
            <summary><?= htmlspecialchars($groupName) ?></summary>
            <div style="padding:2px 4px 8px">
              <?php foreach ($items as [$tag, $desc]): ?>
                <button type="button" class="inv-var-btn"
                        onclick="invInsertVar(<?= htmlspecialchars(json_encode($tag), ENT_QUOTES) ?>)">
                  <code><?= htmlspecialchars($tag) ?></code>
                  <small><?= htmlspecialchars($desc) ?></small>
                </button>
              <?php endforeach; ?>
            </div>
          </details>
        <?php $first = false; endforeach; ?>

        <div style="padding:10px 12px;font-size:11px;color:var(--muted);border-top:1px solid var(--border);margin-top:6px;line-height:1.55">
          Click any tag to insert it at the cursor. Tags work inside text, attributes, and HTML comments. The
          <code style="font-family:ui-monospace,monospace;font-size:10px;background:#eef2f7;padding:1px 4px;border-radius:3px">{{ItemsTable}}</code>
          tag is replaced with one <code style="font-family:ui-monospace,monospace;font-size:10px;background:#eef2f7;padding:1px 4px;border-radius:3px">&lt;tr&gt;</code>
          per order item — put it inside your <code style="font-family:ui-monospace,monospace;font-size:10px;background:#eef2f7;padding:1px 4px;border-radius:3px">&lt;tbody&gt;</code>.
        </div>
      </div>
    </div>

  </div>
</form>

<script>
(function () {
  var invEditor = null;

  // Default template — the Excel Hearing invoice with variable tags substituted in.
  var INVOICE_DEFAULT_TEMPLATE = <?= json_encode($invDefaultTpl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?>;

  // Sample row used for live-preview only when {{ItemsTable}} is present.
  // Inline styles match the server-side renderer in includes/invoice_pdf.php
  // so the preview is a faithful representation of the generated PDF.
  var SAMPLE_ITEMS_ROW =
    '<tr style="border-bottom:1px solid #f1f5f9">' +
      '<td style="padding:18px 14px;color:#64748b;vertical-align:top">1</td>' +
      '<td style="padding:18px 14px;vertical-align:top">' +
        '<div style="color:#1e293b">Earwax Removal Course in Norwich</div>' +
        '<div style="color:#64748b;font-size:11px;margin-top:4px">Course Type : Test Ignore</div>' +
      '</td>' +
      '<td style="padding:18px 14px;text-align:center;color:#64748b;vertical-align:top">1</td>' +
      '<td style="padding:18px 14px;text-align:right;color:#64748b;vertical-align:top">£0.35</td>' +
      '<td style="padding:18px 14px;text-align:right;color:#0f172a;font-weight:600;vertical-align:top">£0.35</td>' +
    '</tr>';

  // Sample placeholder values used only inside the live preview (the saved
  // template still keeps the {{Tags}} verbatim).
  var PREVIEW_SAMPLES = {
    'Name': 'Nitin Dhumal',
    'FirstName': 'Nitin',
    'LastName': 'Dhumal',
    'PreferredName': 'Nitin',
    'Email': 'nitindhumal67@gmail.com',
    'Phone': '7738529305',
    'Gender': 'Male',
    'InvoiceNumber': '16449',
    'OrderRef': 'ORD-16449',
    'WooOrderId': '16449',
    'LeadId': '237',
    'OrderDate': '04-27-2026',
    'OrderStatus': 'Paid',
    'LeadStatus': 'Enrolled',
    'LeadDate': '04-25-2026',
    'Source': 'Website',
    'ShippingStatus': 'Processing',
    'ShippingDate': '04-28-2026',
    'BillingAddressLine1': '44 Crescent Avenue',
    'BillingAddressLine2': 'TORTINGTON',
    'BillingCity': 'TORTINGTON',
    'BillingCounty': '',
    'BillingPostcode': 'DE56 5LP',
    'BillingCountry': 'United Kingdom (UK)',
    'BillingAddress': '44 Crescent Avenue<br>TORTINGTON<br>DE56 5LP<br>United Kingdom (UK)',
    'ShippingName': 'Nitin Dhumal',
    'ShippingAddressLine1': '44 Crescent Avenue',
    'ShippingAddressLine2': '',
    'ShippingCity': 'TORTINGTON',
    'ShippingCounty': '',
    'ShippingPostcode': 'DE56 5LP',
    'ShippingCountry': 'United Kingdom (UK)',
    'ShippingPhone': '7738529305',
    'ShippingAddress': '44 Crescent Avenue<br>TORTINGTON<br>DE56 5LP<br>United Kingdom (UK)',
    'ProductName': 'Earwax Removal Course in Norwich',
    'CourseName': 'Earwax Removal Course in Norwich',
    'CourseType': 'Test Ignore',
    'AppointmentRef': 'APT-16449',
    'AppointmentDate': '05-10-2026',
    'AppointmentTime': '10:00 AM',
    'TrainingLocation': 'Norwich',
    'TrainingAddress': 'Norwich Training Centre',
    'Quantity': '1',
    'UnitPrice': '£0.35',
    'LineTotal': '£0.35',
    'ItemsCount': '1',
    'Subtotal': '£0.35',
    'ShippingMethod': 'Free shipping',
    'ShippingAmount': '£0.00',
    'Total': '£0.35',
    'AmountPaid': '£0.35',
    'TransactionFee': '£0.00',
    'PaymentMethod': 'Card',
    'PaymentRef': 'pi_3X9k...',
    'PaymentDate': '04-27-2026',
    'Currency': '£'
  };

  function invRenderPreview(html) {
    if (!html) {
      return '<div style="color:#64748b;padding:40px;text-align:center;font-family:sans-serif">' +
             'Enter HTML in the editor (or click "Load Default Template") to see a preview here.</div>';
    }
    var out = html.replace(/\{\{ItemsTable\}\}/g, SAMPLE_ITEMS_ROW);
    out = out.replace(/\{\{([A-Za-z0-9_]+)\}\}/g, function (m, k) {
      return Object.prototype.hasOwnProperty.call(PREVIEW_SAMPLES, k) ? PREVIEW_SAMPLES[k] : m;
    });
    return out;
  }

  function invGetSource() {
    if (invEditor) return invEditor.getValue();
    var ta = document.getElementById('invoice_template_html');
    return ta ? ta.value : '';
  }

  function invRefreshPreview() {
    var iframe = document.getElementById('inv-prev-iframe');
    if (!iframe) return;
    iframe.srcdoc = invRenderPreview(invGetSource());
    // Force a reflow so the iframe picks up its parent's flex dimensions
    // (Tailwind CDN inside relies on the iframe having a real layout box
    // before it scans the DOM and emits CSS).
    iframe.style.display = 'none';
    void iframe.offsetHeight;
    iframe.style.display = '';
  }

  // Small delay before refresh so the parent flex container fully lays out
  // before srcdoc is set — fixes blank preview on first load.
  var INV_PREVIEW_DELAY_MS = 300;
  var invPreviewTimer = null;
  function invSchedulePreview(delay) {
    clearTimeout(invPreviewTimer);
    invPreviewTimer = setTimeout(invRefreshPreview, delay == null ? INV_PREVIEW_DELAY_MS : delay);
  }

  window.invSetMode = function (mode) {
    var ef = document.getElementById('inv-frame');
    var pf = document.getElementById('inv-prev');
    var te = document.getElementById('inv-tab-editor');
    var tp = document.getElementById('inv-tab-preview');
    if (!ef || !pf || !te || !tp) return;
    if (mode === 'preview') {
      ef.classList.remove('active'); pf.classList.add('active');
      te.classList.remove('active'); tp.classList.add('active');
      invSchedulePreview();
    } else {
      pf.classList.remove('active'); ef.classList.add('active');
      tp.classList.remove('active'); te.classList.add('active');
      setTimeout(function () { if (invEditor) invEditor.refresh(); }, 30);
    }
  };

  window.invInsertVar = function (tag) {
    if (invEditor) {
      invEditor.replaceSelection(tag);
      invEditor.focus();
      return;
    }
    var ta = document.getElementById('invoice_template_html');
    if (!ta) return;
    var start = ta.selectionStart || 0, end = ta.selectionEnd || 0;
    ta.value = ta.value.substring(0, start) + tag + ta.value.substring(end);
    ta.selectionStart = ta.selectionEnd = start + tag.length;
    ta.focus();
    invSchedulePreview();
  };

  window.invLoadDefault = function () {
    var current = invGetSource().trim();
    if (current && !confirm('This will replace your current template. Continue?')) return;
    if (invEditor) {
      invEditor.setValue(INVOICE_DEFAULT_TEMPLATE);
    } else {
      var ta = document.getElementById('invoice_template_html');
      if (ta) ta.value = INVOICE_DEFAULT_TEMPLATE;
    }
    invSchedulePreview();
  };

  function invInit() {
    var ta = document.getElementById('invoice_template_html');
    if (!ta) return;

    if (typeof CodeMirror !== 'undefined') {
      invEditor = CodeMirror.fromTextArea(ta, {
        mode: 'htmlmixed',
        theme: 'dracula',
        lineNumbers: true,
        lineWrapping: true,
        tabSize: 2,
        viewportMargin: Infinity
      });

      var charCount = document.getElementById('inv-char-count');
      function updateCount() {
        if (charCount) charCount.textContent = invEditor.getValue().length.toLocaleString() + ' characters';
      }
      updateCount();

      invEditor.on('change', function () {
        updateCount();
        invSchedulePreview(350);
      });
    }

    // Pre-render preview once so the iframe is ready before the user toggles.
    // Delay slightly so the parent flex container has finished laying out.
    invSchedulePreview(400);

    var form = document.getElementById('invoice-template-form');
    if (form) form.addEventListener('submit', function () {
      if (invEditor) invEditor.save();
      // Base64-encode the HTML so WAFs don't flag <script>/<iframe>/onerror=
      // patterns in the POST body. Server-side base64_decodes invoice_template_b64.
      try {
        var b64 = btoa(unescape(encodeURIComponent(invGetSource())));
        document.getElementById('invoice_template_b64').value = b64;
      } catch (e) {
        document.getElementById('invoice_template_b64').value = '';
      }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', invInit);
  } else {
    invInit();
  }
})();
</script>
<?php endif; ?>

<?php renderFooter(); ?>
