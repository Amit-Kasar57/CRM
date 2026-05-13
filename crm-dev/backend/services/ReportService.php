<?php
/**
 * ReportService.php
 * Handles backend logic for generating reports and fetching statistics.
 */

/**
 * Fetches report summary statistics.
 * @param string $from
 * @param string $to
 * @return array
 */
function getReportSummary(string $from, string $to): array
{
    $db = getDB();
    $netExpr = "(amount_paid * 0.982 - 0.30)";
    
    $summary = $db->prepare("
        SELECT
            COUNT(*) AS total_bookings,
            COALESCE(SUM(amount_paid), 0) AS gross_revenue,
            COALESCE(SUM($netExpr), 0) AS net_revenue,
            COALESCE(AVG(amount_paid), 0) AS avg_booking_value
        FROM appointments
        WHERE status NOT IN ('cancelled','refunded')
        AND DATE(COALESCE(payment_date, created_at)) BETWEEN ? AND ?
    ");
    $summary->execute([$from, $to]);
    return $summary->fetch();
}

/**
 * Fetches monthly revenue statistics.
 * @param string $from
 * @param string $to
 * @return array
 */
function getMonthlyRevenue(string $from, string $to): array
{
    $db = getDB();
    $netExpr = "(amount_paid * 0.982 - 0.30)";
    
    $monthly = $db->prepare("
        SELECT
            DATE_FORMAT(COALESCE(payment_date, created_at), '%Y-%m') AS ym,
            DATE_FORMAT(COALESCE(payment_date, created_at), '%b %Y') AS label,
            COUNT(*) AS bookings,
            SUM(amount_paid) AS gross,
            SUM($netExpr) AS net
        FROM appointments
        WHERE status NOT IN ('cancelled','refunded')
        AND DATE(COALESCE(payment_date, created_at)) BETWEEN ? AND ?
        GROUP BY ym, label
        ORDER BY ym ASC
    ");
    $monthly->execute([$from, $to]);
    return $monthly->fetchAll();
}

/**
 * Fetches monthly revenue statistics grouped by location.
 * @param string $from
 * @param string $to
 * @return array
 */
function getLocationMonthlyRevenue(string $from, string $to): array
{
    $db = getDB();
    $locationMonthly = $db->prepare("
        SELECT
            DATE_FORMAT(COALESCE(a.payment_date, a.created_at), '%Y-%m') AS ym,
            DATE_FORMAT(COALESCE(a.payment_date, a.created_at), '%b %Y') AS month_label,
            COALESCE(NULLIF(a.training_location,''), NULLIF(c.location,''), 'Unknown') AS location,
            COUNT(*) AS enrollments,
            SUM(a.amount_paid) AS gross,
            SUM(a.amount_paid * 0.982 - 0.30) AS net
        FROM appointments a
        LEFT JOIN courses c ON c.id = a.course_id
        WHERE a.status NOT IN ('cancelled','refunded')
        AND DATE(COALESCE(a.payment_date, a.created_at)) BETWEEN ? AND ?
        GROUP BY ym, month_label, location
        ORDER BY ym ASC, location ASC
    ");
    $locationMonthly->execute([$from, $to]);
    $locationMonthlyRows = $locationMonthly->fetchAll();

    $locationByMonth = [];
    $allLocations = [];
    foreach ($locationMonthlyRows as $row) {
        $locationByMonth[$row['month_label']][$row['location']] = $row;
        $allLocations[$row['location']] = true;
    }
    ksort($allLocations);
    
    return [
        'locationByMonth' => $locationByMonth,
        'allLocations' => array_keys($allLocations)
    ];
}

/**
 * Fetches lead source statistics.
 * @return array
 */
function getSourceStats(): array
{
    $db = getDB();
    return $db->query("
        SELECT COALESCE(source,'Unknown') AS source, COUNT(*) AS cnt FROM leads GROUP BY source ORDER BY cnt DESC LIMIT 8
    ")->fetchAll();
}

/**
 * Fetches student qualification statistics.
 * @return array
 */
function getQualificationStats(): array
{
    $db = getDB();
    return $db->query("
        SELECT COALESCE(qualification,'Not specified') AS qualification, COUNT(*) AS cnt
        FROM leads GROUP BY qualification ORDER BY cnt DESC LIMIT 8
    ")->fetchAll();
}

/**
 * Fetches new leads added per month.
 * @return array
 */
function getLeadsPerMonth(): array
{
    $db = getDB();
    return $db->query("
        SELECT DATE_FORMAT(created_at,'%b %Y') AS label,
               DATE_FORMAT(created_at,'%Y-%m') AS ym,
               COUNT(*) AS cnt
        FROM leads
        GROUP BY ym, label
        ORDER BY ym ASC
        LIMIT 12
    ")->fetchAll();
}

/**
 * Fetches recent cancellations and refunds.
 * @return array
 */
function getRecentCancellations(): array
{
    $db = getDB();
    return $db->query("
        SELECT a.*, CONCAT(l.first_name,' ',l.last_name) AS student_name,
               COALESCE(NULLIF(a.woo_product_name,''), c.name) AS course_name
        FROM appointments a
        JOIN leads l ON l.id = a.lead_id
        LEFT JOIN courses c ON c.id = a.course_id
        WHERE a.status IN ('cancelled','refunded')
        ORDER BY a.updated_at DESC LIMIT 6
    ")->fetchAll();
}

/**
 * Fetches form names from Elementor Form submissions.
 * @return array
 */
function getFormNames(): array
{
    $db = getDB();
    return $db->query(
        "SELECT DISTINCT REPLACE(source, 'Elementor Form: ', '') AS form_name
           FROM leads
          WHERE source LIKE 'Elementor Form:%' AND (archived IS NULL OR archived = 0)
          ORDER BY form_name"
    )->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Tokenise a message into:
 *   - unigrams (single words ≥3 chars, not in stopwords)
 *   - bigrams (two consecutive non-stopword tokens)
 */
function fm_extract_terms(string $text, array $stopwords): array
{
    $text = strtolower($text);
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

/**
 * Counts unigrams and bigrams from a list of messages.
 */
function fm_count_terms(array $messages, array $stopwords): array
{
    $uni = []; $bi = [];
    foreach ($messages as $m) {
        $t = fm_extract_terms($m['notes'] ?? '', $stopwords);
        foreach (array_unique($t['unigrams']) as $u) {
            $uni[$u] = ($uni[$u] ?? 0) + 1;
        }
        foreach (array_unique($t['bigrams']) as $b) {
            $bi[$b] = ($bi[$b] ?? 0) + 1;
        }
    }
    return ['unigrams' => $uni, 'bigrams' => $bi];
}

/**
 * Fetches form messages for a specific period and form.
 */
function getFormMessages(string $from, string $to, string $formFilter): array
{
    $db = getDB();
    $sql = "
        SELECT id, first_name, last_name, email, source, submission_id,
               COALESCE(lead_date, DATE(created_at)) AS msg_date,
               notes
          FROM leads
         WHERE source LIKE 'Elementor Form:%'
           AND (archived IS NULL OR archived = 0)
           AND notes IS NOT NULL AND notes <> ''
           AND COALESCE(lead_date, DATE(created_at)) BETWEEN ? AND ?
    ";
    $params = [$from, $to];
    if ($formFilter !== '') {
        $sql .= " AND source = ?";
        $params[] = 'Elementor Form: ' . $formFilter;
    }
    $stmt = $db->prepare($sql . " ORDER BY msg_date DESC, id DESC");
    $stmt->execute($params);
    return $stmt->fetchAll();
}
