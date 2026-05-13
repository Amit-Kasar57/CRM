<?php
require_once 'config.php';
require_once 'includes/layout.php';
requireLogin();

$db = getDB();
$_currentUser = currentUser();
if (($_currentUser['role'] ?? '') !== 'admin') {
    header('Location: index.php');
    exit;
}

// ─── Date range (default: last 30 days) ────────────────────────────────────
$defaultFrom = date('Y-m-d', strtotime('-29 days'));
$defaultTo   = date('Y-m-d');
$from = $_GET['from'] ?? $defaultFrom;
$to   = $_GET['to']   ?? $defaultTo;
$formFilter = trim($_GET['form_name'] ?? '');

// Validate dates
$fromTs = strtotime($from);
$toTs   = strtotime($to);
if (!$fromTs || !$toTs || $fromTs > $toTs) {
    $from = $defaultFrom; $to = $defaultTo;
    $fromTs = strtotime($from); $toTs = strtotime($to);
}

// Prior comparison window: same length ending the day before $from
$rangeDays  = (int)(($toTs - $fromTs) / 86400) + 1;
$priorTo    = date('Y-m-d', strtotime($from . ' -1 day'));
$priorFrom  = date('Y-m-d', strtotime($priorTo . ' -' . ($rangeDays - 1) . ' day'));

// ─── Form name filter dropdown ──────────────────────────────────────────────
$formNames = $db->query(
    "SELECT DISTINCT REPLACE(source, 'Elementor Form: ', '') AS form_name
       FROM leads
      WHERE source LIKE 'Elementor Form:%' AND (archived IS NULL OR archived = 0)
      ORDER BY form_name"
)->fetchAll(PDO::FETCH_COLUMN);

// ─── Fetch form messages for current + prior periods ───────────────────────
$baseSQL = "
    SELECT id, first_name, last_name, email, source, submission_id,
           COALESCE(lead_date, DATE(created_at)) AS msg_date,
           notes
      FROM leads
     WHERE source LIKE 'Elementor Form:%'
       AND (archived IS NULL OR archived = 0)
       AND notes IS NOT NULL AND notes <> ''
       AND COALESCE(lead_date, DATE(created_at)) BETWEEN ? AND ?
";
$params = [];
if ($formFilter !== '') {
    $baseSQL .= " AND source = ?";
}

$currentParams = [$from, $to];
if ($formFilter !== '') $currentParams[] = 'Elementor Form: ' . $formFilter;
$stmt = $db->prepare($baseSQL . " ORDER BY msg_date DESC, id DESC");
$stmt->execute($currentParams);
$currentMessages = $stmt->fetchAll();

$priorParams = [$priorFrom, $priorTo];
if ($formFilter !== '') $priorParams[] = 'Elementor Form: ' . $formFilter;
$priorStmt = $db->prepare($baseSQL);
$priorStmt->execute($priorParams);
$priorMessages = $priorStmt->fetchAll();

// ─── Keyword / phrase extraction ────────────────────────────────────────────
$stopwords = array_flip([
    // articles, pronouns, conjunctions, common verbs
    'a','an','the','and','or','but','if','then','so','because','as','of','at','by','for','with','about','against',
    'between','into','through','during','before','after','above','below','to','from','up','down','in','out','on','off',
    'over','under','again','further','once','here','there','when','where','why','how','all','any','both','each',
    'few','more','most','other','some','such','no','nor','not','only','own','same','than','too','very','can','will',
    'just','don','should','now','i','me','my','myself','we','our','ours','ourselves','you','your','yours','yourself',
    'yourselves','he','him','his','himself','she','her','hers','herself','it','its','itself','they','them','their',
    'theirs','themselves','what','which','who','whom','this','that','these','those','am','is','are','was','were','be',
    'been','being','have','has','had','having','do','does','did','doing','would','could','should','may','might','must',
    'shall','also','please','hi','hello','hey','dear','thanks','thank','regards','kind','best','sir','madam',
    'would','like','want','need','get','got','let','know','able',
    // generic words people use in inquiries
    'course','training','class','session','one','two','any','question','questions','enquiry','inquiry','enquire','inquire',
    'message','info','information','details','detail','help','interested','interest','interesting','hello','am','m',
    'name','phone','email','re',
]);

/**
 * Tokenise a message into:
 *   - unigrams (single words ≥3 chars, not in stopwords)
 *   - bigrams (two consecutive non-stopword tokens)
 * Returns an array with both buckets.
 */
function fm_extract_terms(string $text, array $stopwords): array {
    $text = strtolower($text);
    // Replace punctuation/numbers/non-letters with space
    $text = preg_replace('/[^a-z\s]+/u', ' ', $text);
    $words = preg_split('/\s+/', trim($text));
    $clean = [];
    foreach ($words as $w) {
        if ($w === '' || mb_strlen($w) < 3) continue;
        if (isset($stopwords[$w])) continue;
        $clean[] = $w;
    }
    $unigrams = $clean;
    $bigrams = [];
    for ($i = 0; $i < count($clean) - 1; $i++) {
        $bigrams[] = $clean[$i] . ' ' . $clean[$i + 1];
    }
    return ['unigrams' => $unigrams, 'bigrams' => $bigrams];
}

function fm_count_terms(array $messages, array $stopwords): array {
    $uni = []; $bi = [];
    foreach ($messages as $m) {
        $t = fm_extract_terms($m['notes'] ?? '', $stopwords);
        // De-dupe within a single message so one long message doesn't dominate
        foreach (array_unique($t['unigrams']) as $u) {
            $uni[$u] = ($uni[$u] ?? 0) + 1;
        }
        foreach (array_unique($t['bigrams']) as $b) {
            $bi[$b] = ($bi[$b] ?? 0) + 1;
        }
    }
    return ['unigrams' => $uni, 'bigrams' => $bi];
}

$currentTerms = fm_count_terms($currentMessages, $stopwords);
$priorTerms   = fm_count_terms($priorMessages, $stopwords);

// ─── Top asked (overall volume) — combine bigrams (preferred) + unigrams ───
// Prefer bigrams: more meaningful as "questions". Show top of each in same panel.
arsort($currentTerms['bigrams']);
arsort($currentTerms['unigrams']);
$topBigrams  = array_slice($currentTerms['bigrams'], 0, 12, true);
$topUnigrams = array_slice($currentTerms['unigrams'], 0, 12, true);

// ─── Top growing — terms with biggest absolute growth vs prior period ──────
// Use unigrams + bigrams, score = (current - prior). Require min current count.
$growth = [];
$minCurrent = 2;
foreach (['unigrams','bigrams'] as $bucket) {
    foreach ($currentTerms[$bucket] as $term => $cnt) {
        if ($cnt < $minCurrent) continue;
        $prior = $priorTerms[$bucket][$term] ?? 0;
        $delta = $cnt - $prior;
        if ($delta <= 0) continue;
        $pct = $prior === 0 ? null : (($cnt - $prior) / $prior) * 100;
        $growth[] = [
            'term'   => $term,
            'kind'   => $bucket === 'bigrams' ? 'phrase' : 'word',
            'current'=> $cnt,
            'prior'  => $prior,
            'delta'  => $delta,
            'pct'    => $pct,
        ];
    }
}
usort($growth, function ($a, $b) {
    if ($a['delta'] !== $b['delta']) return $b['delta'] - $a['delta'];
    return $b['current'] - $a['current'];
});
$topGrowing = array_slice($growth, 0, 12);

// ─── Stats ──────────────────────────────────────────────────────────────────
$totalMessages   = count($currentMessages);
$priorTotal      = count($priorMessages);
$totalDelta      = $totalMessages - $priorTotal;
$totalDeltaPct   = $priorTotal === 0 ? null : ($totalDelta / $priorTotal) * 100;
$uniqueSubmitters = count(array_unique(array_filter(array_map(fn($m) => strtolower(trim($m['email'] ?? '')), $currentMessages))));
$avgLen = $totalMessages
    ? (int)round(array_sum(array_map(fn($m) => mb_strlen($m['notes'] ?? ''), $currentMessages)) / $totalMessages)
    : 0;

// Helper to highlight a term inside a snippet
function fm_snippet(string $text, ?string $term = null, int $len = 160): string {
    $text = trim(preg_replace('/\s+/', ' ', $text));
    if ($term && ($pos = mb_stripos($text, $term)) !== false) {
        $start = max(0, $pos - 40);
        $snippet = ($start > 0 ? '… ' : '') . mb_substr($text, $start, $len);
        if (mb_strlen($text) > $start + $len) $snippet .= ' …';
        return $snippet;
    }
    return mb_strlen($text) > $len ? mb_substr($text, 0, $len) . ' …' : $text;
}

// Optional drill-down: when ?term=foo, list messages containing that term
$drillTerm = trim($_GET['term'] ?? '');
$drillMessages = [];
if ($drillTerm !== '') {
    foreach ($currentMessages as $m) {
        if (mb_stripos($m['notes'] ?? '', $drillTerm) !== false) {
            $drillMessages[] = $m;
        }
    }
}

renderHeader('Form Message Insights', 'reports');
?>

<div style="display:flex;align-items:center;gap:10px;margin-bottom:14px">
  <a href="reports.php" style="color:var(--muted);font-size:13px;text-decoration:none">← Reports</a>
  <span style="color:var(--muted)">/</span>
  <span style="font-weight:600">Form Message Insights</span>
</div>

<!-- Filters -->
<form method="GET">
  <div class="filter-row" style="margin-bottom:18px">
    <label style="font-size:13px;color:var(--muted);flex-shrink:0">Date range:</label>
    <div class="date-range">
      <input type="date" name="from" value="<?= clean($from) ?>" class="filter-input">
      <span class="date-range-sep">to</span>
      <input type="date" name="to" value="<?= clean($to) ?>" class="filter-input">
    </div>
    <?php if ($formNames): ?>
    <select name="form_name" style="width:auto">
      <option value="">All Forms</option>
      <?php foreach ($formNames as $fn): ?>
        <option value="<?= clean($fn) ?>" <?= $formFilter === $fn ? 'selected' : '' ?>><?= clean($fn) ?></option>
      <?php endforeach; ?>
    </select>
    <?php endif; ?>
    <button type="submit" class="btn btn-secondary btn-sm">Apply</button>
    <a href="report_form_messages.php" class="btn btn-secondary btn-sm">Reset</a>
    <span style="margin-left:auto;font-size:12px;color:var(--muted)">
      Comparing to <?= formatDate($priorFrom) ?> – <?= formatDate($priorTo) ?>
    </span>
  </div>
</form>

<!-- Summary Stats -->
<div class="stats-grid">
  <div class="stat-card blue">
    <div class="stat-label">Form Messages</div>
    <div class="stat-value"><?= $totalMessages ?></div>
    <?php if ($priorTotal > 0): ?>
    <div class="stat-sub">
      <?php if ($totalDelta >= 0): ?>
        <span style="color:#10b981">▲ <?= $totalDelta ?></span>
      <?php else: ?>
        <span style="color:#ef4444">▼ <?= abs($totalDelta) ?></span>
      <?php endif; ?>
      vs prior <?= $rangeDays ?> days
      <?php if ($totalDeltaPct !== null): ?>
        (<?= ($totalDeltaPct >= 0 ? '+' : '') . number_format($totalDeltaPct, 0) ?>%)
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
  <div class="stat-card teal">
    <div class="stat-label">Unique Submitters</div>
    <div class="stat-value"><?= $uniqueSubmitters ?></div>
  </div>
  <div class="stat-card purple">
    <div class="stat-label">Avg Message Length</div>
    <div class="stat-value"><?= $avgLen ?> <span style="font-size:14px;color:var(--muted);font-weight:500">chars</span></div>
  </div>
  <div class="stat-card green">
    <div class="stat-label">Distinct Phrases Tracked</div>
    <div class="stat-value"><?= count($currentTerms['bigrams']) ?></div>
    <div class="stat-sub"><?= count($currentTerms['unigrams']) ?> distinct words</div>
  </div>
</div>

<div class="dash-grid" style="margin-bottom:20px">

  <!-- Top Growing Questions -->
  <div class="card">
    <div class="card-header">
      <span class="card-title">📈 Top Growing Questions</span>
      <span style="font-size:12px;color:var(--muted)">vs prior <?= $rangeDays ?> days</span>
    </div>
    <?php if ($topGrowing): ?>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Term / Phrase</th>
              <th style="text-align:right">Now</th>
              <th style="text-align:right">Prior</th>
              <th style="text-align:right">Δ</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($topGrowing as $g): ?>
              <?php
                $qs = http_build_query(array_filter([
                    'from' => $from, 'to' => $to,
                    'form_name' => $formFilter ?: null,
                    'term' => $g['term'],
                ]));
              ?>
              <tr>
                <td>
                  <a href="?<?= $qs ?>#drill" style="color:var(--teal);text-decoration:none;font-weight:600;font-size:13px">
                    <?= clean($g['term']) ?>
                  </a>
                  <span style="font-size:10px;color:var(--muted);margin-left:6px;text-transform:uppercase;letter-spacing:0.04em"><?= $g['kind'] ?></span>
                </td>
                <td style="text-align:right;font-weight:700"><?= $g['current'] ?></td>
                <td style="text-align:right;color:var(--muted)"><?= $g['prior'] ?></td>
                <td style="text-align:right">
                  <span style="display:inline-block;background:#dcfce7;color:#15803d;border:1px solid #bbf7d0;padding:1px 8px;border-radius:10px;font-size:11px;font-weight:700">
                    +<?= $g['delta'] ?><?php if ($g['pct'] !== null): ?> · <?= number_format($g['pct'], 0) ?>%<?php endif; ?>
                  </span>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else: ?>
      <div class="empty-state" style="padding:30px"><div class="icon">🌱</div><h3>No growth detected</h3><p>No terms appearing more often than in the prior period.</p></div>
    <?php endif; ?>
  </div>

  <!-- Most Asked (Overall Volume) -->
  <div class="card">
    <div class="card-header">
      <span class="card-title">🔥 Most Asked Questions</span>
      <span style="font-size:12px;color:var(--muted)">overall volume</span>
    </div>
    <?php if ($topBigrams || $topUnigrams): ?>
      <?php if ($topBigrams): ?>
      <div style="font-size:11px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:8px">Top Phrases</div>
      <?php
        $maxBi = max($topBigrams ?: [1]);
        foreach ($topBigrams as $term => $cnt):
          $pct = $cnt / max(1, $maxBi) * 100;
          $qs = http_build_query(array_filter(['from' => $from, 'to' => $to, 'form_name' => $formFilter ?: null, 'term' => $term]));
      ?>
        <div style="margin-bottom:8px">
          <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:3px">
            <a href="?<?= $qs ?>#drill" style="color:var(--slate);text-decoration:none"><?= clean($term) ?></a>
            <strong><?= $cnt ?></strong>
          </div>
          <div style="background:var(--border);border-radius:4px;height:6px">
            <div style="background:#d53f8c;height:6px;border-radius:4px;width:<?= $pct ?>%"></div>
          </div>
        </div>
      <?php endforeach; ?>
      <?php endif; ?>

      <?php if ($topUnigrams): ?>
      <div style="font-size:11px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:0.05em;margin:18px 0 8px">Top Keywords</div>
      <div style="display:flex;flex-wrap:wrap;gap:6px">
        <?php
          $maxUni = max($topUnigrams ?: [1]);
          foreach ($topUnigrams as $term => $cnt):
            $weight = 0.6 + (($cnt / max(1, $maxUni)) * 0.4);
            $qs = http_build_query(array_filter(['from' => $from, 'to' => $to, 'form_name' => $formFilter ?: null, 'term' => $term]));
        ?>
          <a href="?<?= $qs ?>#drill"
             style="display:inline-flex;align-items:center;gap:5px;font-size:12px;
                    background:rgba(13,148,136,<?= $weight ?>);
                    color:#fff;padding:3px 10px;border-radius:14px;text-decoration:none;font-weight:600">
            <?= clean($term) ?>
            <span style="background:rgba(255,255,255,0.25);padding:0 6px;border-radius:10px;font-size:11px"><?= $cnt ?></span>
          </a>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    <?php else: ?>
      <div class="empty-state" style="padding:30px"><div class="icon">💬</div><h3>No form messages</h3><p>No form messages found for this period.</p></div>
    <?php endif; ?>
  </div>
</div>

<!-- Drill-down (when ?term= is set) -->
<?php if ($drillTerm !== ''): ?>
<div id="drill" class="card" style="margin-bottom:20px">
  <div class="card-header">
    <span class="card-title">Messages containing "<?= clean($drillTerm) ?>"
      <span style="font-size:13px;color:var(--muted);font-weight:400">(<?= count($drillMessages) ?>)</span>
    </span>
    <a href="?<?= http_build_query(array_filter(['from' => $from, 'to' => $to, 'form_name' => $formFilter ?: null])) ?>"
       class="btn btn-secondary btn-sm">✕ Clear</a>
  </div>
  <?php if ($drillMessages): ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th style="width:130px">Date</th>
            <th style="width:180px">Lead</th>
            <th style="width:160px">Form</th>
            <th>Message</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($drillMessages as $m):
            $formLabel = preg_replace('/^Elementor Form:\s*/i', '', $m['source'] ?? '');
          ?>
            <tr>
              <td style="font-size:12px;color:var(--muted);white-space:nowrap"><?= formatDate($m['msg_date']) ?></td>
              <td>
                <a href="lead_view.php?id=<?= (int)$m['id'] ?>&back=form_leads"
                   style="color:var(--teal);font-weight:600;text-decoration:none;font-size:13px">
                  <?= clean(trim(($m['first_name'] ?? '') . ' ' . ($m['last_name'] ?? ''))) ?: '—' ?>
                </a>
              </td>
              <td>
                <span style="display:inline-block;font-size:11px;font-weight:500;background:#fdf4ff;color:#d53f8c;border:1px solid #f0abfc;padding:1px 8px;border-radius:20px;white-space:nowrap">
                  <?= clean($formLabel ?: '—') ?>
                </span>
              </td>
              <td style="font-size:13px;line-height:1.55"><?= clean(fm_snippet($m['notes'] ?? '', $drillTerm, 220)) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php else: ?>
    <div class="empty-state" style="padding:30px"><div class="icon">🔎</div><h3>No matching messages in this period</h3></div>
  <?php endif; ?>
</div>
<?php else: ?>

<!-- Recent messages -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header">
    <span class="card-title">Recent Form Messages
      <span style="font-size:13px;color:var(--muted);font-weight:400">(<?= $totalMessages ?>)</span>
    </span>
  </div>
  <?php if ($currentMessages): ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th style="width:130px">Date</th>
            <th style="width:180px">Lead</th>
            <th style="width:160px">Form</th>
            <th>Message</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach (array_slice($currentMessages, 0, 25) as $m):
            $formLabel = preg_replace('/^Elementor Form:\s*/i', '', $m['source'] ?? '');
          ?>
            <tr>
              <td style="font-size:12px;color:var(--muted);white-space:nowrap"><?= formatDate($m['msg_date']) ?></td>
              <td>
                <a href="lead_view.php?id=<?= (int)$m['id'] ?>&back=form_leads"
                   style="color:var(--teal);font-weight:600;text-decoration:none;font-size:13px">
                  <?= clean(trim(($m['first_name'] ?? '') . ' ' . ($m['last_name'] ?? ''))) ?: '—' ?>
                </a>
              </td>
              <td>
                <span style="display:inline-block;font-size:11px;font-weight:500;background:#fdf4ff;color:#d53f8c;border:1px solid #f0abfc;padding:1px 8px;border-radius:20px;white-space:nowrap">
                  <?= clean($formLabel ?: '—') ?>
                </span>
              </td>
              <td style="font-size:13px;line-height:1.55"><?= clean(fm_snippet($m['notes'] ?? '', null, 200)) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($totalMessages > 25): ?>
    <div style="text-align:center;padding:12px 0;font-size:12px;color:var(--muted)">
      Showing 25 of <?= $totalMessages ?>. Click any term above to drill in.
    </div>
    <?php endif; ?>
  <?php else: ?>
    <div class="empty-state" style="padding:30px"><div class="icon">📋</div><h3>No form messages in this period</h3></div>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php renderFooter(); ?>
