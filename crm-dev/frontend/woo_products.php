<?php
require_once '../backend/config.php';
require_once '../backend/includes/layout.php';
require_once '../backend/services/WooProductsService.php';
requireLogin();

$_currentUser = currentUser();

ensureWooProductsTables();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    handleWooProductActions();
}

$data = getWooProductsData();
$products      = $data['products'];
$total         = $data['total'];
$lastSync      = $data['lastSync'];
$totalAttrKeys = $data['totalAttrKeys'];
$attrMap       = $data['attrMap'];
$attrRegistry  = $data['attrRegistry'];

$editId = (int)($_GET['edit'] ?? 0);

renderHeader('Product Master List', 'products');
?>

<style>
    /* Fixed Table Layout to prevent overlapping */
    .master-table {
        width: 100%;
        border-collapse: collapse;
    }

    .master-table th {
        font-size: 11px;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        color: var(--muted);
        padding: 12px 15px;
        text-align: left;
        border-bottom: 2px solid var(--border);
    }

    .master-table td {
        padding: 14px 15px;
        vertical-align: top;
        border-bottom: 1px solid var(--border);
    }

    .attr-stack {
        display: flex;
        flex-direction: column;
        gap: 6px;
        max-width: 260px;
    }

    .attr-item {
        background: var(--bg);
        border: 1px solid var(--border);
        padding: 4px 8px;
        border-radius: 6px;
        font-size: 11px;
        line-height: 1.4;
        display: block;
    }

    .attr-item strong {
        color: var(--teal);
        font-weight: 600;
    }

    .product-title {
        font-weight: 700;
        color: var(--navy);
        font-size: 14px;
        margin-bottom: 4px;
    }

    .address-text {
        font-size: 12px;
        color: var(--muted);
        max-width: 220px;
        line-height: 1.4;
    }

    .tag-list {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin-top: 10px;
    }

    .tag-item {
        background: white;
        border: 1px solid var(--border);
        border-radius: 8px;
        padding: 4px 10px;
        font-size: 12px;
        display: flex;
        align-items: center;
        gap: 6px;
    }

    .tag-item code {
        color: var(--teal);
        font-weight: bold;
        font-family: monospace;
    }
</style>

<div class="card">
    <div class="card-header">
        <span class="card-title">Product Master List</span>
        <?php if (($_currentUser['role'] ?? '') === 'admin'): ?>
        <button class="btn btn-secondary btn-sm" onclick="toggleAddForm()">+ Add Manual</button>
        <?php endif; ?>
    </div>

    <!-- Stats summary -->
    <div style="display:flex; gap:30px; padding:20px; border-bottom:1px solid var(--border); flex-wrap:wrap; align-items: center;">
        <div>
            <div style="font-size:24px; font-weight:800; color:var(--navy)"><?= $total ?></div>
            <div style="font-size:10px; font-weight:700; color:var(--muted); text-transform:uppercase;">Products</div>
        </div>
        <div>
            <div style="font-size:24px; font-weight:800; color:var(--teal)"><?= $totalAttrKeys ?></div>
            <div style="font-size:10px; font-weight:700; color:var(--muted); text-transform:uppercase;">Attribute Types</div>
        </div>
        <div style="margin-left:auto; text-align:right">
            <div style="font-size:13px; color:var(--muted)">Last Sync: <strong><?= $lastSync ? date('d M, Y g:i A', strtotime($lastSync)) : '—' ?></strong></div>
            <div style="font-size:11px; color:var(--muted-light)">Sync via CRM Bridge Plugin</div>
        </div>
    </div>

    <?php if (($_currentUser['role'] ?? '') === 'admin'): ?>
    <div id="add-form" style="display:none; background:var(--bg); border: 1px solid var(--border); border-radius: 12px; padding: 20px; margin: 20px;">
        <div style="font-size:12px; font-weight:800; color:var(--teal); text-transform:uppercase; margin-bottom:15px;">Add New Product</div>
        <form method="POST">
            <input type="hidden" name="add_product" value="1">
            <div class="form-grid" style="gap: 15px;">
                <div class="form-group"><label>Product Name *</label><input type="text" name="name" required></div>
                <div class="form-group"><label>Location</label><input type="text" name="location"></div>
                <div class="form-group"><label>Course Type</label><input type="text" name="course_type"></div>
                <div class="form-group"><label>Duration</label><input type="text" name="duration"></div>
                <div class="form-group" style="grid-column: 1 / -1;"><label>Address</label><textarea name="address" style="min-height:60px"></textarea></div>
            </div>
            <div style="display:flex; gap:10px; margin-top: 15px;">
                <button type="submit" class="btn btn-primary btn-sm">Add Product</button>
                <button type="button" class="btn btn-secondary btn-sm" onclick="toggleAddForm()">Cancel</button>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <?php if (!empty($attrRegistry)): ?>
    <div style="padding: 20px 20px 0;">
        <div style="background:#f0fdfa; border:1px solid #ccfbf1; border-radius:12px; padding:15px;">
            <div style="font-size:11px; font-weight:800; color:var(--teal); text-transform:uppercase; letter-spacing:0.05em;">Template Variables</div>
            <div class="tag-list">
                <?php foreach ($attrRegistry as $reg): ?>
                <div class="tag-item">
                    <code><?= clean($reg['var_tag']) ?></code>
                    <span style="color:var(--muted)"><?= clean($reg['attr_label']) ?></span>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div class="table-wrap" style="padding: 20px;">
        <table class="master-table">
            <thead>
                <tr>
                    <th style="width: 30%;">Product</th>
                    <th style="width: 35%;">Location & Address</th>
                    <th style="width: 30%;">Attributes</th>
                    <th style="text-align:right"></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($products as $p): 
                    $isEditing = ($editId === (int)$p['id']);
                    $prodAttrs = $attrMap[(int)$p['woo_product_id']] ?? [];
                ?>
                
                <?php if ($isEditing && ($_currentUser['role'] ?? '') === 'admin'): ?>
                <tr style="background: #f8fafc;">
                    <td colspan="4" style="padding: 20px;">
                        <form method="POST">
                            <input type="hidden" name="save_product" value="1">
                            <input type="hidden" name="product_id" value="<?= $p['id'] ?>">
                            <div class="form-grid" style="gap: 12px;">
                                <div class="form-group"><label>Product Name</label><input type="text" name="name" value="<?= clean($p['name']) ?>" required></div>
                                <div class="form-group"><label>Location</label><input type="text" name="location" value="<?= clean($p['location']) ?>"></div>
                                <div class="form-group"><label>Course Type</label><input type="text" name="course_type" value="<?= clean($p['course_type']) ?>"></div>
                                <div class="form-group"><label>Duration</label><input type="text" name="duration" value="<?= clean($p['duration']) ?>"></div>
                                <div class="form-group" style="grid-column: 1/-1"><label>Address</label><textarea name="address" style="min-height:60px"><?= clean($p['address']) ?></textarea></div>
                            </div>
                            <?php if ($prodAttrs): ?>
                            <div style="margin-top:15px; padding:15px; background:white; border:1px solid var(--border); border-radius:8px;">
                                <div style="font-size:11px; font-weight:800; color:var(--muted); text-transform:uppercase; margin-bottom:10px;">Custom Attributes</div>
                                <div class="form-grid" style="grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 10px;">
                                    <?php foreach ($prodAttrs as $pa): ?>
                                    <div class="form-group">
                                        <label style="font-size:11px;"><?= clean($pa['attr_label']) ?></label>
                                        <input type="text" name="attr[<?= clean($pa['attr_key'] ?? '') ?>]" value="<?= clean($pa['attr_value']) ?>">
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <?php endif; ?>
                            <div style="display:flex; gap:10px; margin-top:15px;">
                                <button type="submit" class="btn btn-primary btn-sm">Save Changes</button>
                                <a href="woo_products.php" class="btn btn-secondary btn-sm">Cancel</a>
                            </div>
                        </form>
                    </td>
                </tr>
                <?php else: ?>
                <tr>
                    <td>
                        <div class="product-title"><?= clean($p['name']) ?></div>
                        <?php if ($p['woo_product_id']): ?>
                        <span style="font-family:monospace; font-size:11px; color:var(--muted)">#<?= $p['woo_product_id'] ?></span>
                        <?php else: ?>
                        <span style="font-size:10px; color:var(--muted-light); text-transform:uppercase">Manual Entry</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div style="font-weight:600; color:var(--navy); margin-bottom:2px;"><?= clean($p['location'] ?: '—') ?></div>
                        <div class="address-text"><?= nl2br(clean($p['address'])) ?></div>
                    </td>
                    <td>
                        <div class="attr-stack">
                            <?php if ($prodAttrs): ?>
                                <?php foreach ($prodAttrs as $pa): ?>
                                <div class="attr-item">
                                    <strong><?= clean($pa['attr_label']) ?>:</strong> <?= clean($pa['attr_value']) ?>
                                </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <span style="color:var(--muted-light); font-size: 11px;">—</span>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td style="text-align:right">
                        <?php if (($_currentUser['role'] ?? '') === 'admin'): ?>
                        <div style="display:flex; justify-content: flex-end; gap:6px">
                            <a href="woo_products.php?edit=<?= $p['id'] ?>" class="btn btn-secondary btn-sm">Edit</a>
                            <form method="POST" style="margin:0" onsubmit="return confirm('Remove product?')">
                                <input type="hidden" name="delete_product" value="1">
                                <input type="hidden" name="product_id" value="<?= $p['id'] ?>">
                                <button type="submit" class="btn btn-danger btn-sm">&times;</button>
                            </form>
                        </div>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endif; ?>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
function toggleAddForm() {
    var f = document.getElementById('add-form');
    f.style.display = f.style.display === 'none' ? 'block' : 'none';
}
</script>

<?php renderFooter(); ?>
