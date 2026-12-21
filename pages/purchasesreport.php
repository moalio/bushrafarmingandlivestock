<?php

declare(strict_types=1);

/**
 * pages/purchasesreport.php
 * ---------------------------------------------------------------
 * Bushra Farming and Livestock: Purchase Report (sidebar > Reports > Purchase Report).
 *
 * LOGIN REQUIRED (same as livestock.php / products.php): dt_require_login() and dt_require_permission(8, 2).
 *
 * READ-ONLY page: no INSERT, UPDATE or DELETE, no activitylogs row, no table or column is created.
 * One row per purchase dated in the chosen range, for ALL FOUR kinds of purchase. Each row has a Type label:
 *
 *   Type               header table              items table (item count)         key
 *   Livestock/Product  purchases                 purchaseitems (purchaseid)       purchaseid             -> P-<id>
 *   Raw Material       rawmaterialpurchases      rawmaterialpurchaseitems         rawmaterialpurchaseid  -> RM-<id>
 *                                                (rawmaterialpurchaseid)
 *   Finished Goods     fgpurchases               fgpurchaseitems (fgpurchaseid)   fgpurchaseid           -> FG-<id>
 *   Livestock Store    livestockstorepurchases   livestockstorepurchaseitems      purchaseid             -> LS-<id>
 *                                                (purchaseid)
 *
 * Columns: date, purchase code, reference, type, supplier, item count, total, paid now, paid later, total paid,
 * balance, status. One AJAX action (POST, JSON): report.
 *
 * ONE query (UNION ALL) with the same columns in every branch: ptype, pid, purchasedate, reference, totalamount,
 * paidamount, supplierid, paidlater, itemcount. Item counts (and the later payments of purchases) come from derived
 * tables grouped by the purchase key and joined with LEFT JOIN, so a purchase row is never multiplied by another join.
 * Suppliers are joined with LEFT JOIN. Rows are ordered by date ascending, then type, then id; DT_MAX_ROWS applies
 * to the combined result. All money is handled in integer minor units (no float anywhere):
 *   paidnow   = paidamount of the header                (paid AT PURCHASE TIME only)
 *   paidlater = Livestock/Product only: SUM(payments.amount) of the purchase, EXCEPT the automatic row written with
 *               the purchase (note = 'Paid with purchase'), because that money is already inside purchases.paidamount.
 *               The other three types have no later-payment link in the schema, so their paidlater is 0.
 *   totalpaid = paidnow + paidlater
 *   balance   = totalamount - totalpaid                 (SIGNED: negative = overpaid to the supplier, never clamped here)
 *   status    = Paid when balance <= 0; Partial when balance > 0 and totalpaid > 0; otherwise Unpaid.
 * Payments with purchaseid NULL (advance payments to a supplier) are NOT in this report.
 * There are no purchase return or refund tables, so the report has no Returned or Refunded columns.
 *
 * Filters: From, To, Supplier (any supplier that has a purchase in any of the four tables), Type, Status.
 * The printed report and the exports show the same 13 columns.
 *
 * Single tenant: no agency id.
 * ---------------------------------------------------------------
 */

require_once __DIR__ . '/../db.php';

if (!defined('DT_ALLOW_CDN')) {
    define('DT_ALLOW_CDN', true); // opt-in: allows the vetted CDN hosts in the CSP for this page only
}

/* ================================================================
 * 1. CONSTANTS AND CONFIG
 * ============================================================== */

const DT_MAX_ROWS = 10000;

const DT_LOGO_FILE = 'bushrofarmingandlivestocklogo.png'; // preferred logo file name
const DT_LOGO_DIRS = ['uploads', 'assets', 'images'];     // folders next to pages/ searched for the logo (in this order)

const BF_FARM_NAME = 'Bushra Farming and Livestock';

/** Exact note text of the automatic payment row written together with a purchase (same marker as livestock.php / products.php). */
const BF_PAYMENT_NOTE = 'Paid with purchase';

/** Statuses accepted by the Status filter (case-sensitive whitelist). */
const DT_STATUSES = ['Paid', 'Partial', 'Unpaid'];

/** Types accepted by the Type filter (case-sensitive whitelist); same order as BF_SOURCES. */
const DT_TYPES = ['Livestock/Product', 'Raw Material', 'Finished Goods', 'Livestock Store'];

/**
 * The four kinds of purchase. Table and column names here are constants of this file (never user input), so they are
 * safe to put into the SQL text.
 *   prefix  = prefix of the code shown in the Purchase column (P-1, RM-1, FG-1, LS-1)
 *   header  = header table, key = its primary key
 *   items   = items table, itemkey = its column that points to the header
 *   later   = true only when payments.purchaseid links to this header (only the purchases table has that link)
 */
const BF_SOURCES = [
    'Livestock/Product' => ['prefix' => 'P',  'header' => 'purchases',               'key' => 'purchaseid',            'items' => 'purchaseitems',               'itemkey' => 'purchaseid',            'later' => true],
    'Raw Material'      => ['prefix' => 'RM', 'header' => 'rawmaterialpurchases',    'key' => 'rawmaterialpurchaseid', 'items' => 'rawmaterialpurchaseitems',    'itemkey' => 'rawmaterialpurchaseid', 'later' => false],
    'Finished Goods'    => ['prefix' => 'FG', 'header' => 'fgpurchases',             'key' => 'fgpurchaseid',          'items' => 'fgpurchaseitems',             'itemkey' => 'fgpurchaseid',          'later' => false],
    'Livestock Store'   => ['prefix' => 'LS', 'header' => 'livestockstorepurchases', 'key' => 'purchaseid',            'items' => 'livestockstorepurchaseitems', 'itemkey' => 'purchaseid',            'later' => false],
];

/** Business-rule failure: message is shown to the user. */
final class DtFail extends RuntimeException
{
    public function __construct(string $message, public readonly bool $blocked = false, public readonly string $field = '')
    {
        parent::__construct($message);
    }
}

/* ================================================================
 * 2. HELPERS
 * ============================================================== */

/* Fallbacks: only defined when ../db.php does not already provide them. */
if (!function_exists('dt_e')) {
    /**
     * Escape a value for HTML output.
     *
     * @param mixed $v Value.
     *
     * @return string Escaped text.
     */
    function dt_e(mixed $v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
if (!function_exists('dt_nonce')) {
    /**
     * CSP nonce of the request.
     *
     * @return string Nonce.
     */
    function dt_nonce(): string
    {
        static $n = null;

        return $n ??= bin2hex(random_bytes(16));
    }
}
if (!function_exists('dt_security_headers')) {
    /**
     * Send the security headers (CSP allows the vetted CDN hosts when DT_ALLOW_CDN is true).
     *
     * @return void
     */
    function dt_security_headers(): void
    {
        $n       = dt_nonce();
        $cdn     = defined('DT_ALLOW_CDN') && DT_ALLOW_CDN === true;
        $scripts = $cdn ? ' https://code.jquery.com https://cdn.jsdelivr.net https://cdn.datatables.net https://cdnjs.cloudflare.com' : '';
        $styles  = $cdn ? ' https://cdn.jsdelivr.net https://cdn.datatables.net https://cdnjs.cloudflare.com' : '';
        $fonts   = $cdn ? ' https://cdnjs.cloudflare.com' : '';
        header("Content-Security-Policy: default-src 'self'; style-src 'self' 'nonce-{$n}' https://fonts.googleapis.com{$styles}; font-src https://fonts.gstatic.com{$fonts}; script-src 'self' 'nonce-{$n}'{$scripts}; img-src 'self' data:; connect-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: same-origin');
    }
}
if (!function_exists('dt_log_error')) {
    /**
     * Write a line to the error log.
     *
     * @param string $m Message.
     *
     * @return void
     */
    function dt_log_error(string $m): void
    {
        error_log($m);
    }
}
if (!function_exists('dt_describe_throwable')) {
    /**
     * Short description of a throwable for the log.
     *
     * @param Throwable $e Throwable.
     *
     * @return string Class and message.
     */
    function dt_describe_throwable(Throwable $e): string
    {
        return get_class($e) . ': ' . $e->getMessage();
    }
}
if (!function_exists('dt_pdo')) {
    /**
     * The PDO connection created by ../db.php.
     *
     * @return PDO Connection.
     *
     * @throws RuntimeException When db.php exposes no PDO.
     */
    function dt_pdo(): PDO
    {
        foreach (['pdo', 'conn', 'db'] as $k) {
            if (isset($GLOBALS[$k]) && $GLOBALS[$k] instanceof PDO) {
                return $GLOBALS[$k];
            }
        }
        throw new RuntimeException('No PDO connection found in db.php');
    }
}
if (!function_exists('dt_csrf_token')) {
    /**
     * The CSRF token of the session (created on first use).
     *
     * @return string Token.
     */
    function dt_csrf_token(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax']);
        }
        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['csrf_token'];
    }
}
if (!function_exists('dt_csrf_valid')) {
    /**
     * Check a posted CSRF token against the session token.
     *
     * @param mixed $token Posted token.
     *
     * @return bool True when valid.
     */
    function dt_csrf_valid(mixed $token): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax']);
        }
        $expected = $_SESSION['csrf_token'] ?? '';

        return is_string($token) && is_string($expected) && $expected !== '' && hash_equals($expected, $token);
    }
}
if (!function_exists('dt_csrf_field')) {
    /**
     * Hidden CSRF input for forms.
     *
     * @return string HTML.
     */
    function dt_csrf_field(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . dt_e(dt_csrf_token()) . '">';
    }
}

/**
 * Run a prepared query. Placeholders are named, each name used once per statement.
 *
 * @param PDO                 $pdo    Connection.
 * @param string              $sql    SQL with named placeholders (each name used once).
 * @param array<string,mixed> $params Bound values.
 *
 * @return PDOStatement Executed statement.
 */
function dt_q(PDO $pdo, string $sql, array $params = []): PDOStatement
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return $stmt;
}

/**
 * Send a JSON answer and stop.
 *
 * @param array<string,mixed> $data Payload.
 * @param int                 $code HTTP status.
 *
 * @return never
 */
function dt_json(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/**
 * Standard failure payload.
 *
 * @param string $message User-facing message.
 *
 * @return array<string,mixed> Payload.
 */
function dt_fail(string $message): array
{
    return ['success' => false, 'message' => $message];
}

/**
 * CSP nonce, already escaped for attributes.
 *
 * @return string Nonce.
 */
function dt_n(): string
{
    return dt_e(dt_nonce());
}

/**
 * Find the logo and return its URL.
 * Searches each folder of DT_LOGO_DIRS: the preferred file name first (exact,
 * then case-insensitive), then any image whose name contains "logo".
 *
 * @param string $preferred Preferred file name.
 *
 * @return string Relative URL, or an empty string when no logo file exists.
 */
function dt_find_logo(string $preferred): string
{
    $extensions = ['png', 'jpg', 'jpeg', 'webp', 'svg', 'gif'];

    foreach (DT_LOGO_DIRS as $folder) {
        $dir = __DIR__ . '/../' . $folder . '/';
        if (!is_dir($dir)) {
            continue;
        }
        if (is_file($dir . $preferred)) {
            return '../' . $folder . '/' . rawurlencode($preferred);
        }

        $files = scandir($dir);
        if ($files === false) {
            continue;
        }
        sort($files);

        $fallback = '';
        foreach ($files as $file) {
            if (!is_file($dir . $file)) {
                continue;
            }
            if (strcasecmp($file, $preferred) === 0) {
                return '../' . $folder . '/' . rawurlencode($file);
            }
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if ($fallback === '' && in_array($ext, $extensions, true) && stripos($file, 'logo') !== false) {
                $fallback = $file;
            }
        }
        if ($fallback !== '') {
            return '../' . $folder . '/' . rawurlencode($fallback);
        }
    }

    return '';
}

/**
 * Inline SVG icon (no icon fonts, CSP safe). Used by the shell.
 *
 * @param string $name Icon key.
 *
 * @return string SVG markup.
 */
function dt_icon(string $name): string
{
    static $paths = [
        'home'       => '<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>',
        'livestock'  => '<circle cx="5" cy="10" r="2"/><circle cx="9" cy="5" r="2"/><circle cx="15" cy="5" r="2"/><circle cx="19" cy="10" r="2"/><path d="M12 11c-3 0-6 3.5-6 6.5 0 2 1.5 2.5 3 2s2-.7 3-.7 2 .7 3 .7 3-.5 3-2.5c0-3-3-6-6-6z"/>',
        'products'   => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/>',
        'people'     => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'users'      => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/>',
        'accounting' => '<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/>',
        'reports'    => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>',
        'settings'   => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
        'activities' => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
        'menu'       => '<line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/>',
        'logout'     => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
        'caret'      => '<polyline points="6 9 12 15 18 9"/>',
        'farms'      => '<circle cx="7" cy="16" r="4"/><circle cx="19" cy="18" r="2"/><path d="M4 13V6h5l2 4h6l3 4v2"/><path d="M10.5 18H17"/><path d="M15 10V4"/>',
        'workspace'  => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
    ];

    return '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . ($paths[$name] ?? '') . '</svg>';
}

/**
 * Convert minor units back to a fixed-scale decimal string ("1250" with scale 2 gives "12.50").
 *
 * @param int $minor Minor units.
 * @param int $scale Number of decimals.
 *
 * @return string Decimal string.
 */
function dt_minor_to_decimal(int $minor, int $scale): string
{
    $factor = 10 ** $scale;

    return intdiv($minor, $factor) . '.' . str_pad((string)($minor % $factor), $scale, '0', STR_PAD_LEFT);
}

/**
 * Convert signed minor units (scale 2) to a decimal string that may start with "-" ("-550" gives "-5.50").
 *
 * @param int $minor Signed minor units.
 *
 * @return string Decimal string.
 */
function dt_signed_decimal(int $minor): string
{
    return ($minor < 0 ? '-' : '') . dt_minor_to_decimal(abs($minor), 2);
}

/**
 * Convert a database SUM text (optional sign, digits, optional dot) to signed minor units of scale 2.
 * No float is involved; extra decimals beyond 2 are cut.
 *
 * @param string $raw SUM text such as "1234.50" or "-3.1".
 *
 * @return int Signed minor units.
 */
function dt_sum_to_minor(string $raw): int
{
    $raw = trim($raw);
    if ($raw === '') {
        return 0;
    }
    $neg   = $raw[0] === '-';
    $raw   = ltrim($raw, '+-');
    $parts = explode('.', $raw, 2);
    $int   = preg_match('/^\d+$/', $parts[0]) === 1 ? (int)$parts[0] : 0;
    $frac  = substr(str_pad(preg_match('/^\d+$/', $parts[1] ?? '') === 1 ? $parts[1] : '', 2, '0'), 0, 2);
    $minor = $int * 100 + (int)$frac;

    return $neg ? -$minor : $minor;
}

/**
 * Whether a string is a real Y-m-d date.
 *
 * @param mixed $value Raw value.
 *
 * @return bool True when valid.
 */
function dt_valid_date(mixed $value): bool
{
    $value = trim((string)$value);
    $date  = DateTime::createFromFormat('!Y-m-d', $value);

    return $date !== false && $date->format('Y-m-d') === $value;
}

/**
 * Printed header block of the report as ready HTML (every value escaped): logo when it exists and the farm name.
 *
 * @param string $name    Farm name.
 * @param string $logoUrl Logo URL from dt_find_logo() ('' omits the image).
 *
 * @return string HTML.
 */
function dt_company_html(string $name, string $logoUrl): string
{
    $html = '';
    if ($logoUrl !== '') {
        $html .= '<img class="rp-logo" src="' . dt_e($logoUrl) . '" alt="">';
    }
    $html .= '<div class="rp-name">' . dt_e($name) . '</div>';

    return $html;
}

/**
 * Label of a supplier in the select and in the report header: "Name (contact)" or "Name (#id)".
 *
 * @param string $name    Supplier name.
 * @param string $contact Contact (may be empty).
 * @param int    $id      Supplier id.
 *
 * @return string Label.
 */
function dt_supplier_label(string $name, string $contact, int $id): string
{
    return $name . ' (' . (trim($contact) !== '' ? trim($contact) : '#' . $id) . ')';
}

/* ================================================================
 * 3. AJAX ACTION
 * ============================================================== */

/**
 * Purchases report for a date range: one row per purchase of any of the four kinds, with totals.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On invalid input or too many rows.
 */
function dt_act_report(PDO $pdo): array
{
    $fromRaw   = trim((string)($_POST['From'] ?? ''));
    $toRaw     = trim((string)($_POST['To'] ?? ''));
    $sidRaw    = trim((string)($_POST['SupplierId'] ?? ''));
    $typeRaw   = trim((string)($_POST['Type'] ?? ''));
    $statusRaw = trim((string)($_POST['Status'] ?? ''));

    if ($fromRaw === '' || $toRaw === '') {
        throw new DtFail('Both From and To dates are required.', false, $fromRaw === '' ? 'From' : 'To');
    }
    if (!dt_valid_date($fromRaw)) {
        throw new DtFail('Please enter valid dates.', false, 'From');
    }
    if (!dt_valid_date($toRaw)) {
        throw new DtFail('Please enter valid dates.', false, 'To');
    }
    if ($fromRaw > $toRaw) {
        throw new DtFail('From date must be before or equal to To date.', false, 'From');
    }

    $sid           = 0;
    $labelSupplier = 'All suppliers';
    if ($sidRaw !== '' && $sidRaw !== '0') {
        if (!ctype_digit($sidRaw) || strlen($sidRaw) > 10) {
            throw new DtFail('The selected supplier does not exist.', false, 'SupplierId');
        }
        $row = dt_q($pdo, 'SELECT supplierid, name, contact FROM suppliers WHERE supplierid = :id', ['id' => (int)$sidRaw])->fetch();
        if (!is_array($row)) {
            throw new DtFail('The selected supplier does not exist.', false, 'SupplierId');
        }
        $sid           = (int)$row['supplierid'];
        $labelSupplier = dt_supplier_label((string)$row['name'], (string)($row['contact'] ?? ''), $sid);
    }

    $labelType = 'All';
    if ($typeRaw !== '') {
        if (!in_array($typeRaw, DT_TYPES, true)) {
            throw new DtFail('Select a valid type.', false, 'Type');
        }
        $labelType = $typeRaw;
    }

    $labelStatus = 'All';
    if ($statusRaw !== '') {
        if (!in_array($statusRaw, DT_STATUSES, true)) {
            throw new DtFail('Select a valid status.', false, 'Status');
        }
        $labelStatus = $statusRaw;
    }

    $from = new DateTimeImmutable($fromRaw);
    $to   = new DateTimeImmutable($toRaw);
    $t    = $to->modify('+1 day')->format('Y-m-d'); // purchasedate >= From AND purchasedate < To + 1 day: the whole To day

    /* One SELECT per chosen type, glued with UNION ALL. Every branch returns the same columns:
     * ptype, pid, purchasedate, reference, totalamount, paidamount, supplierid, paidlater, itemcount.
     * Placeholder names are unique per branch (each name is used once in the statement). */
    $branches = [];
    $params   = [];
    $n        = 0;
    foreach (BF_SOURCES as $label => $src) {
        if ($typeRaw !== '' && $typeRaw !== $label) {
            continue;
        }
        $n++;
        $params['pt' . $n] = $label;
        $params['f' . $n]  = $from->format('Y-m-d');
        $params['t' . $n]  = $t;

        $h   = $src['header'];
        $key = $src['key'];
        $ik  = $src['itemkey'];

        /* paidlater: only purchases can have later payments (payments.purchaseid links to purchases only). Every payment of
         * the purchase EXCEPT the automatic row written with the purchase (already in paidamount). The other three types
         * (Raw Material, Finished Goods, Livestock Store) have no later-payment link in the schema, so their paidlater is 0. */
        if ($src['later'] === true) {
            $params['m'] = BF_PAYMENT_NOTE;
            $laterJoin   = " LEFT JOIN (SELECT purchaseid, SUM(amount) AS paidlater FROM payments
                                         WHERE purchaseid IS NOT NULL AND (note IS NULL OR note <> :m) GROUP BY purchaseid) pl ON pl.purchaseid = h.{$key}";
            $laterExpr   = 'COALESCE(pl.paidlater, 0)';
        } else {
            $laterJoin = '';
            $laterExpr = 'CAST(0 AS DECIMAL(14,2))';
        }

        $where = "h.purchasedate >= :f{$n} AND h.purchasedate < :t{$n}";
        if ($sid > 0) {
            $params['sid' . $n] = $sid;
            $where             .= " AND h.supplierid = :sid{$n}";
        }

        /* reference gets an explicit collation: the four header tables do not share one (general_ci and unicode_ci),
         * and a UNION of columns with different collations can fail with "Illegal mix of collations". */
        $branches[] = "(SELECT :pt{$n} AS ptype, h.{$key} AS pid, h.purchasedate AS purchasedate,
                               h.reference COLLATE utf8mb4_unicode_ci AS reference, h.totalamount AS totalamount,
                               h.paidamount AS paidamount, h.supplierid AS supplierid,
                               {$laterExpr} AS paidlater, COALESCE(it.itemcount, 0) AS itemcount
                          FROM {$h} h
                     LEFT JOIN (SELECT {$ik} AS k, COUNT(*) AS itemcount FROM {$src['items']} GROUP BY {$ik}) it ON it.k = h.{$key}"
                     . $laterJoin . "
                         WHERE {$where})";
    }

    $list = dt_q(
        $pdo,
        'SELECT u.ptype, u.pid, u.purchasedate, u.reference, u.totalamount, u.paidamount, u.paidlater, u.itemcount,
                COALESCE(s.name, \'(supplier deleted)\') AS suppliername
           FROM (' . implode(' UNION ALL ', $branches) . ') u
      LEFT JOIN suppliers s ON s.supplierid = u.supplierid
          ORDER BY u.purchasedate ASC, u.ptype ASC, u.pid ASC LIMIT ' . (DT_MAX_ROWS + 1),
        $params
    )->fetchAll();

    if (count($list) > DT_MAX_ROWS) {
        throw new DtFail('Too many rows. Please choose a shorter date range or select a single supplier.');
    }

    $tot  = ['total' => 0, 'paidnow' => 0, 'paidlater' => 0, 'totalpaid' => 0, 'balance' => 0];
    $rows = [];
    foreach ($list as $r) {
        $total     = dt_sum_to_minor((string)$r['totalamount']);
        $paidNow   = dt_sum_to_minor((string)$r['paidamount']);
        $paidLater = dt_sum_to_minor((string)$r['paidlater']);
        $totalPaid = $paidNow + $paidLater;
        $balance   = $total - $totalPaid; // signed: negative = overpaid to the supplier
        $status    = $balance <= 0 ? 'Paid' : ($totalPaid > 0 ? 'Partial' : 'Unpaid');

        if ($statusRaw !== '' && $status !== $statusRaw) {
            continue;
        }

        $reference = trim((string)($r['reference'] ?? ''));
        $time      = strtotime((string)$r['purchasedate']);
        $ptype     = (string)$r['ptype'];
        $prefix    = BF_SOURCES[$ptype]['prefix'] ?? '?';

        $tot['total']     += $total;
        $tot['paidnow']   += $paidNow;
        $tot['paidlater'] += $paidLater;
        $tot['totalpaid'] += $totalPaid;
        $tot['balance']   += $balance;

        $rows[] = [
            'code'      => $prefix . '-' . (int)$r['pid'],
            'date'      => $time !== false ? date('M d, Y', $time) : '-',
            'reference' => $reference !== '' ? $reference : '-',
            'type'      => $ptype,
            'supplier'  => (string)$r['suppliername'],
            'items'     => (int)$r['itemcount'],
            'total'     => dt_signed_decimal($total),
            'paidnow'   => dt_signed_decimal($paidNow),
            'paidlater' => dt_signed_decimal($paidLater),
            'totalpaid' => dt_signed_decimal($totalPaid),
            'balance'   => dt_signed_decimal($balance),
            'status'    => $status,
        ];
    }

    return [
        'success' => true,
        'from'    => $from->format('M d, Y'),
        'to'      => $to->format('M d, Y'),
        'rows'    => $rows,
        'totals'  => [
            'total'     => dt_signed_decimal($tot['total']),
            'paidnow'   => dt_signed_decimal($tot['paidnow']),
            'paidlater' => dt_signed_decimal($tot['paidlater']),
            'totalpaid' => dt_signed_decimal($tot['totalpaid']),
            'balance'   => dt_signed_decimal($tot['balance']),
        ],
        'filters' => ['supplier' => $labelSupplier, 'type' => $labelType, 'status' => $labelStatus],
    ];
}

/**
 * Dispatch a POST (AJAX) request: CSRF check, whitelist, error mapping.
 *
 * @return never
 */
function dt_handle_post(): never
{
    if (!dt_csrf_valid($_POST['csrf_token'] ?? null)) {
        dt_json(dt_fail('Invalid security token. Refresh the page.'), 403);
    }

    $handlers = ['report' => 'dt_act_report'];
    $action   = (string)($_POST['action'] ?? '');
    if (!isset($handlers[$action])) {
        dt_json(dt_fail('Unknown action.'), 400);
    }

    try {
        dt_json($handlers[$action](dt_pdo()));
    } catch (DtFail $e) {
        $out = dt_fail($e->getMessage());
        if ($e->blocked) {
            $out['blocked'] = true;
        }
        if ($e->field !== '') {
            $out['field'] = $e->field;
        }
        dt_json($out);
    } catch (PDOException $e) {
        dt_log_error('[purchasesreport ' . $action . '] ' . dt_describe_throwable($e));
        dt_json(dt_fail('Server error. Please try again.'), 500);
    } catch (Throwable $e) {
        dt_log_error('[purchasesreport ' . $action . '] ' . dt_describe_throwable($e));
        dt_json(dt_fail('Server error. Please try again.'), 500);
    }
}

/* ================================================================
 * 4. HTML SHELL: CSS, head, topbar, sidebar, footer
 * ============================================================== */

/**
 * Application stylesheet (dashboard tokens and components, loaded after the CDN styles so the brand wins).
 *
 * @return string CSS rules.
 */
function dt_app_css(): string
{
    return <<<'CSS'
/* ===== Tokens ===== */
:root {
    --brand-primary: #9d1d22;
    --brand-primary-dark: #7a1519;
    --brand-accent: #16a04a;
    --brand-accent-dark: #0f7a37;
    --text: #4a4f57;
    --heading: #2a1213;
    --muted: #6b727b;
    --line: #e9ecef;
    --surface: #f6f4f4;
    --warning: #9a5b00;
    --info: #1f5f99;
    --danger: #9d1d22;
    --topbar-h: 70px;
}

/* ===== Base ===== */
*, *::before, *::after { box-sizing: border-box; }
html { overflow-x: hidden; min-height: 100%; }
body {
    --side-w: 240px; --left-w: 240px;
    margin: 0; background: var(--surface); color: var(--text);
    font-family: 'Poppins', system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
    font-size: 15px; line-height: 1.5;
}
body.enlarged { --side-w: 70px; --left-w: 70px; }
h1, h2, h3, h4, h5, h6 { margin: 0; font-weight: 500; color: var(--heading); }
p { margin: 0; }
a { color: inherit; text-decoration: none; }
a:hover { text-decoration: none; }
button, select, input { font-family: inherit; }
[hidden] { display: none !important; }
.ico { width: 18px; height: 18px; flex: none; display: inline-block; vertical-align: middle; }
:focus-visible { outline: 3px solid var(--brand-accent); outline-offset: 2px; }
.skip-link {
    position: fixed; top: 8px; left: 8px; z-index: 2000; padding: 10px 16px;
    background: var(--brand-accent-dark); color: #ffffff; font-weight: 500; transform: translateY(-200%);
}
.skip-link:focus { transform: translateY(0); color: #ffffff; }

/* ===== Topbar ===== */
.topbar { position: fixed; top: 0; left: 0; right: 0; height: var(--topbar-h); z-index: 999; display: flex; }
.topbar-left {
    flex: none; width: var(--left-w); height: var(--topbar-h); background: #ffffff;
    border-right: 1px solid var(--line);
    display: flex; align-items: center; justify-content: center; transition: width .2s ease;
}
.topbar-left a { display: flex; align-items: center; justify-content: center; height: 100%; width: 100%; padding: 0 8px; }
.topbar-left img { height: 46px; width: auto; max-width: 100%; object-fit: contain; display: block; }
.brand-text { font-weight: 600; font-size: 14px; line-height: 1.2; color: var(--brand-primary); text-align: center; }
body.enlarged .brand-text { display: none; }
.navbar-custom {
    flex: 1; min-width: 0; height: var(--topbar-h); display: flex; align-items: center; justify-content: space-between;
    background: #ffffff; padding: 0 12px 0 0; box-shadow: 0 2px 3px -2px rgba(0, 0, 0, 0.18);
}
.menu-btn {
    border: 0; background: #ffffff; color: var(--brand-primary); cursor: pointer; height: 100%; width: 60px;
    display: grid; place-items: center; transition: color .15s ease, background-color .15s ease;
}
.menu-btn .ico { width: 24px; height: 24px; }
.menu-btn:hover { color: var(--brand-accent-dark); background: var(--surface); }

.nav-user { position: relative; }
.nav-user-btn {
    display: flex; align-items: center; gap: 10px; border: 1px solid transparent; background: none;
    padding: 4px 8px; cursor: pointer; color: inherit; text-align: left;
    transition: background-color .15s ease, border-color .15s ease;
}
.nav-user-btn:hover { background: var(--surface); border-color: var(--line); }
.avatar {
    width: 36px; height: 36px; background: var(--brand-primary); color: #ffffff;
    display: grid; place-items: center; font-weight: 600; font-size: 14px; flex: none;
}
.user-name { max-width: 170px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 500; color: var(--heading); }
.chev { width: 14px; height: 14px; color: var(--muted); transition: transform .15s ease; }
.nav-user-btn[aria-expanded="true"] .chev { transform: rotate(180deg); }
.user-dropdown {
    display: none; position: absolute; right: 0; top: calc(100% + 10px); min-width: 230px; background: #ffffff;
    border: 1px solid rgba(0, 0, 0, 0.08); border-top: 3px solid var(--brand-accent);
    box-shadow: 0 8px 24px rgba(0, 0, 0, 0.14); padding: 6px 0; z-index: 1000;
}
.user-dropdown.show { display: block; }
.user-head { padding: 8px 20px 10px; font-weight: 500; color: var(--heading); }
.dropdown-agency { font-size: 13.5px; font-weight: 400; color: var(--muted); }
.user-sep { height: 1px; background: var(--line); margin: 6px 0; }
.user-item {
    display: flex; align-items: center; gap: 10px; width: 100%; padding: 9px 20px; color: var(--text);
    background: none; border: 0; text-align: left; cursor: pointer; font-size: 15px;
}
.user-item:hover { background: var(--surface); color: var(--brand-primary); }
.user-item.danger { color: var(--brand-primary); }
.user-item:disabled { opacity: .7; cursor: wait; }
.dropdown-form { margin: 0; }

/* ===== Sidebar ===== */
.side-menu {
    position: fixed; top: var(--topbar-h); bottom: 0; left: 0; width: 240px; background: #ffffff;
    border-right: 1px solid var(--line);
    overflow-y: auto; overflow-x: hidden; padding: 10px 0 30px; z-index: 10;
    transition: width .2s ease, transform .25s ease;
}
.side-menu ul { list-style: none; margin: 0; padding: 0; }
.side-menu a {
    display: flex; align-items: center; gap: 12px; padding: 13px 20px; font-size: 15px;
    color: var(--text); border-left: 4px solid transparent;
    transition: color .15s ease, background-color .15s ease;
}
.side-menu .ico { color: var(--brand-primary); }
.side-menu a:hover { color: var(--brand-primary); background: var(--surface); }
.side-menu a:focus-visible { outline: none; background: var(--surface); }
.side-menu a.active { color: var(--brand-primary); background: rgba(157, 29, 34, 0.08); font-weight: 600; }
.side-menu a span, .side-menu .nav-btn span { white-space: nowrap; }
.side-menu .nav-btn {
    display: flex; align-items: center; gap: 12px; width: 100%; padding: 13px 20px; font-size: 15px; text-align: left;
    color: var(--text); background: none; border: 0; border-left: 4px solid transparent; cursor: pointer;
    transition: color .15s ease, background-color .15s ease;
}
.side-menu .nav-btn:hover, .side-menu .nav-btn[aria-expanded="true"] { color: var(--brand-primary); background: var(--surface); }
.side-menu .nav-btn:focus-visible { outline: none; background: var(--surface); }
.side-menu .nav-btn > .ico:last-child { margin-left: auto; width: 14px; height: 14px; color: var(--muted); transition: transform .15s ease; }
.side-menu .nav-btn[aria-expanded="true"] > .ico:last-child { transform: rotate(180deg); }
.side-menu .sub { display: none; background: var(--surface); }
.side-menu .sub.show { display: block; }
.side-menu .sub a { padding: 9px 20px 9px 56px; font-size: 14px; }
.backdrop { display: none; }

/* ===== Content ===== */
.content-page { margin-left: var(--side-w); min-height: 100vh; display: flex; flex-direction: column; transition: margin-left .2s ease; }
.content { flex: 1; min-width: 0; padding: var(--topbar-h) 20px 10px; }
.page-title-box { padding: 22px 0 18px; }
.page-title { font-size: 24px; line-height: 34px; }
.page-sub { color: var(--muted); }

/* ===== Cards ===== */
.card {
    background: #ffffff; min-width: 0; border: 0; border-radius: 0;
    box-shadow: 0 -3px 31px 0 rgba(0, 0, 0, 0.04), 0 6px 20px 0 rgba(0, 0, 0, 0.03);
}
.card-body { padding: 20px; }
.card-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 14px; }
.header-title { font-size: 17px; font-weight: 600; color: var(--brand-primary); }

/* ===== Buttons ===== */
.btn { border-radius: 0; font-size: 14px; font-weight: 500; }
.btn-sm { font-size: 13px; }
.btn-primary { background: var(--brand-primary); border-color: var(--brand-primary); color: #ffffff; }
.btn-primary:hover, .btn-primary:focus { background: var(--brand-primary-dark); border-color: var(--brand-primary-dark); color: #ffffff; box-shadow: none; }
.btn-primary:disabled { background: var(--brand-primary); border-color: var(--brand-primary); color: #ffffff; opacity: .6; }
.btn-primary:not(:disabled):not(.disabled):active { background: var(--brand-primary-dark); border-color: var(--brand-primary-dark); }
.btn-secondary { background: #545b64; border-color: #545b64; color: #ffffff; }
.btn-secondary:hover, .btn-secondary:focus { background: #3f454c; border-color: #3f454c; color: #ffffff; box-shadow: none; }
.btn-secondary:disabled { background: #545b64; border-color: #545b64; color: #ffffff; opacity: .6; }
.btn:focus-visible { outline: 3px solid var(--brand-accent); outline-offset: 2px; box-shadow: none; }

/* ===== Forms ===== */
.form-control {
    height: 38px; padding: 6px 10px; font-size: 15px; color: var(--text); background: #ffffff;
    border: 1px solid var(--line); border-radius: 0;
}
.form-control:focus { border-color: var(--brand-accent); box-shadow: 0 0 0 2px rgba(22, 160, 74, 0.35); outline: 0; color: var(--text); }
.form-control.is-invalid { border-color: var(--danger); background-image: none; padding-right: 10px; }
.form-control.is-invalid:focus { box-shadow: 0 0 0 2px rgba(157, 29, 34, 0.3); }
.invalid-feedback { color: var(--danger); font-size: 13px; font-weight: 500; }
.form-control.is-invalid ~ .invalid-feedback { display: block; }
.form-control.is-invalid + .select2-container .select2-selection { border-color: var(--danger); }
label { color: var(--heading); font-weight: 500; font-size: 14px; }
label .req { color: var(--danger); }

/* ===== Select2 ===== */
.select2-container { width: 100% !important; }
.select2-container--bootstrap4 .select2-selection { border-radius: 0; border: 1px solid var(--line); min-height: 38px; background: #ffffff; }
.select2-container--bootstrap4 .select2-selection--single { height: 38px !important; }
.select2-container--bootstrap4 .select2-selection--single .select2-selection__rendered { line-height: 36px; color: var(--text); font-size: 15px; }
.select2-container--bootstrap4 .select2-selection--single .select2-selection__arrow { height: 36px; }
.select2-container--bootstrap4.select2-container--focus .select2-selection,
.select2-container--bootstrap4.select2-container--open .select2-selection { border-color: var(--brand-accent); box-shadow: 0 0 0 2px rgba(22, 160, 74, 0.35); }
.select2-container--bootstrap4 .select2-dropdown { border-radius: 0; border-color: var(--brand-accent); font-size: 14px; }
.select2-container--bootstrap4 .select2-results__option--highlighted[aria-selected] { background: var(--brand-primary); color: #ffffff; }
.select2-container--bootstrap4 .select2-results__option[aria-selected=true] { background: var(--surface); color: var(--heading); }
.select2-container--bootstrap4 .select2-search--dropdown .select2-search__field { border-radius: 0; border-color: var(--line); }

/* ===== Toastr ===== */
#toast-container > div { border-radius: 0; opacity: .97; box-shadow: 0 8px 24px rgba(0, 0, 0, 0.18); font-family: inherit; font-size: 14px; }
#toast-container > div:hover { box-shadow: 0 8px 24px rgba(0, 0, 0, 0.28); opacity: 1; }
.toast-success { background-color: var(--brand-accent-dark); }
.toast-error { background-color: var(--danger); }
.toast-warning { background-color: var(--warning); }
.toast-info { background-color: var(--info); }
.toast-progress { background-color: rgba(255, 255, 255, 0.55); opacity: 1; }
.toast-close-button { color: #ffffff; text-shadow: none; }

/* ===== Footer and scroll-to-top ===== */
.footer { border-top: 1px solid rgba(112, 112, 112, 0.2); text-align: center; padding: 19px 30px 20px; color: var(--muted); }
.scroll-to-top {
    position: fixed; right: 15px; bottom: 15px; display: none; width: 2.75rem; height: 2.75rem;
    text-align: center; color: #ffffff; background: var(--brand-primary); line-height: 2.75rem; z-index: 998;
}
.scroll-to-top:hover { background: var(--brand-primary-dark); color: #ffffff; }

/* ===== Responsive ===== */
@media (min-width: 769px) {
    body.enlarged .side-menu { width: 70px; }
    body.enlarged .side-menu a span, body.enlarged .side-menu .nav-btn span, body.enlarged .side-menu .nav-btn > .ico:last-child { display: none; }
    body.enlarged .side-menu .sub { display: none !important; }
    body.enlarged .side-menu a, body.enlarged .side-menu .nav-btn { justify-content: center; padding: 15px 0; }
    body.enlarged .side-menu .ico { width: 20px; height: 20px; }
}
@media (max-width: 768px) {
    body { --side-w: 0px; --left-w: 70px; overflow-x: hidden; }
    .brand-text { display: none; }
    .content { padding: var(--topbar-h) 12px 10px; }
    .side-menu { transform: translateX(-100%); }
    body.sidebar-open .side-menu { transform: translateX(0); box-shadow: 4px 0 24px rgba(0, 0, 0, 0.18); }
    body.sidebar-open .backdrop {
        display: block; position: fixed; top: var(--topbar-h); right: 0; bottom: 0; left: 0;
        background: rgba(42, 18, 19, 0.5); z-index: 9;
    }
}
@media (max-width: 575px) { .user-name, .chev { display: none; } }
@media (max-width: 419px) { .topbar-left { display: none; } }
@media (prefers-reduced-motion: reduce) { *, *::before, *::after { transition: none !important; } }
CSS;
}

/**
 * Stylesheet additions for this page (report block, export bar, print rules).
 *
 * @return string CSS rules.
 */
function dt_report_css(): string
{
    return <<<'CSS'
/* ===== Purchases report (scoped to #dprint) ===== */
#dprint { overflow-x: auto; text-align: left; font-size: 13px; line-height: 1.35; color: var(--muted); }
#dprint .rp-wrap { min-width: 1080px; }
#dprint .rp-head {
    display: flex; justify-content: space-between; align-items: flex-end; gap: 12px;
    border: 1px solid var(--line); padding: 8px 10px;
}
#dprint .rp-left { text-align: left; }
#dprint .rp-logo { display: block; width: 7.5em; height: auto; margin: 0 0 4px; border: 0; }
#dprint .rp-name { font-weight: 600; color: var(--heading); font-size: 16px; }
#dprint .rp-right { text-align: right; }
#dprint .rp-title { margin: 0 0 4px; font-size: 22px; font-weight: 600; line-height: 1.2; color: var(--heading); }
#dprint .rp-dates b, #dprint .rp-filters b { font-weight: 600; color: var(--heading); }

#dprint table.rp-table {
    width: 100%; table-layout: fixed; margin: 8px 0 0; border-collapse: collapse;
    background: transparent; color: inherit; border: 1px solid var(--line);
}
#dprint table.rp-table th, #dprint table.rp-table td {
    padding: 4px 6px; vertical-align: middle; border: 1px solid var(--line); overflow-wrap: anywhere;
}
#dprint table.rp-table thead th { background: var(--surface); color: var(--heading); font-weight: 600; text-align: left; }
#dprint table.rp-table td.rp-empty { text-align: center; }
#dprint table.rp-table tr.rp-total td { font-weight: 700; color: var(--heading); background: var(--surface); }
/* 13 columns, widths sum to 100% (3+7+5+8+9+14+4+8+8+8+8+8+10) */
#dprint table.rp-table th:nth-child(1) { width: 3%; }
#dprint table.rp-table th:nth-child(2) { width: 7%; }
#dprint table.rp-table th:nth-child(3) { width: 5%; }
#dprint table.rp-table th:nth-child(4) { width: 8%; }
#dprint table.rp-table th:nth-child(5) { width: 9%; }
#dprint table.rp-table th:nth-child(6) { width: 14%; }
#dprint table.rp-table th:nth-child(7) { width: 4%; }
#dprint table.rp-table th:nth-child(8) { width: 8%; }
#dprint table.rp-table th:nth-child(9) { width: 8%; }
#dprint table.rp-table th:nth-child(10) { width: 8%; }
#dprint table.rp-table th:nth-child(11) { width: 8%; }
#dprint table.rp-table th:nth-child(12) { width: 8%; }
#dprint table.rp-table th:nth-child(13) { width: 10%; }
/* Items (7) and the five money columns (8 to 12) are right aligned */
#dprint table.rp-table th:nth-child(n+7):nth-child(-n+12), #dprint table.rp-table td.rp-num { text-align: right; }
#dprint .rp-owe { color: var(--danger); font-weight: 600; }
#dprint .rp-credit { color: var(--brand-accent-dark); font-weight: 600; }

/* ===== Filter card ===== */
.filter-actions { display: flex; align-items: flex-end; }

/* ===== Export bar ===== */
#exportBar { display: flex; justify-content: center; align-items: center; flex-wrap: wrap; margin-bottom: 10px; }
#exportBar .dt-buttons { display: flex; flex-wrap: wrap; justify-content: center; }
.dt-buttons .btn { font-size: 13px; padding: 3px 10px; white-space: nowrap; }

/* ===== Print ===== */
@page { size: A4 landscape; margin: 8mm; }
@media print {
    * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    html, body { background: #ffffff !important; min-height: 0; overflow: visible; }
    .topbar, .side-menu, .backdrop, .footer, .skip-link, .page-title-box, #filterCard, #prtWrap,
    #exportBar, #exportHold, .scroll-to-top, #toast-container { display: none !important; }
    .content-page { margin: 0 !important; min-height: 0 !important; display: block; }
    .content { padding: 0 !important; }
    #reportCard { box-shadow: none !important; background: #ffffff !important; }
    #reportCard .card-body { padding: 0 !important; }
    #dprint { font-size: 9px; overflow: visible; width: 100%; }
    #dprint .rp-wrap { min-width: 0; }
    #dprint thead { display: table-header-group; }
    #dprint tr { break-inside: avoid; page-break-inside: avoid; }
}
CSS;
}

/**
 * Print the open part of the page: head, CSS, topbar, sidebar, content start.
 *
 * @param array<string,mixed> $p Page context.
 *
 * @return void
 */
function dt_render_open(array $p): void
{
    $n = dt_n();
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title><?= dt_e($p['docTitle']) ?> | <?= dt_e($p['agencyName']) ?></title>
  <?php if ($p['logoUrl'] !== ''): ?><link rel="shortcut icon" href="<?= dt_e($p['logoUrl']) ?>"><?php endif; ?>

  <!-- CDN: Poppins, Bootstrap 4.6, Font Awesome 5 (content icons), DataTables, Select2, Toastr -->
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&amp;display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
  <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap4.min.css">
  <link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.bootstrap4.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/select2/4.0.13/css/select2.min.css">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@ttskch/select2-bootstrap4-theme@1.5.2/dist/select2-bootstrap4.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/2.1.4/toastr.min.css">

  <!-- Application CSS: loaded after every library stylesheet so the brand tokens win -->
  <style nonce="<?= $n ?>">
<?= dt_app_css() ?>

<?= dt_report_css() ?>
  </style>
</head>
<body>
<a class="skip-link" href="#main">Skip to main content</a>

<script nonce="<?= $n ?>">
    try { if (window.innerWidth > 768 && localStorage.getItem('dt_sidebar') === 'collapsed') document.body.classList.add('enlarged'); } catch (e) {}
</script>

<header class="topbar">
    <div class="topbar-left">
        <a href="dashboard.php" aria-label="<?= dt_e($p['agencyName']) ?>: Dashboard">
            <?php if ($p['logoUrl'] !== ''): ?>
                <img src="<?= dt_e($p['logoUrl']) ?>" alt="<?= dt_e($p['agencyName']) ?>" id="logo">
            <?php endif; ?>
            <span class="brand-text" id="brandText"<?= $p['logoUrl'] !== '' ? ' hidden' : '' ?>>Bushra Farming<br>&amp; Livestock</span>
        </a>
    </div>

    <div class="navbar-custom">
        <button type="button" class="menu-btn" id="menuToggle" aria-label="Toggle navigation menu" aria-controls="sidebar-menu" aria-expanded="true" title="Show or hide the menu">
            <?= dt_icon('menu') ?>
        </button>

        <div class="nav-user">
            <button type="button" class="nav-user-btn" id="userToggle" aria-haspopup="true" aria-expanded="false" aria-controls="userMenu">
                <span class="avatar" aria-hidden="true"><?= dt_e($p['initial']) ?></span>
                <span class="user-name"><?= dt_e($p['userName']) ?></span>
                <svg class="chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><polyline points="6 9 12 15 18 9"/></svg>
            </button>
            <div class="user-dropdown" id="userMenu" role="menu" aria-labelledby="userToggle">
                <div class="user-head"><?= dt_e($p['userName']) ?><div class="dropdown-agency"><?= dt_e($p['agencyName']) ?></div></div>
                <div class="user-sep"></div>
                <?php foreach ($p['userMenu'] as [$label, $page, $icon]): ?>
                    <a class="user-item" role="menuitem" href="<?= dt_e($page) ?>"><?= dt_icon($icon) ?> <?= dt_e($label) ?></a>
                <?php endforeach; ?>
                <?php if ($p['userMenu']): ?><div class="user-sep"></div><?php endif; ?>
                <form class="dropdown-form" id="logoutForm" method="post" action="<?= dt_e($p['logoutUrl']) ?>">
                    <?= $p['csrfField'] ?>
                    <input type="hidden" name="action" value="logout">
                    <button type="submit" class="user-item danger" role="menuitem" id="logoutBtn">
                        <?= dt_icon('logout') ?> <span id="logoutLabel">Logout</span>
                    </button>
                </form>
            </div>
        </div>
    </div>
</header>

<nav class="side-menu" id="sidebar-menu" aria-label="Main navigation">
    <ul>
        <?php foreach ($p['nav'] as [$key, $label, $icon, $page, $subs]):
            $isReports = ($key === 'reports'); ?>
            <li>
                <?php if ($subs): ?>
                    <button type="button" class="nav-btn" data-sub title="<?= dt_e($label) ?>" aria-expanded="<?= $isReports ? 'true' : 'false' ?>" aria-controls="sub-<?= dt_e($key) ?>">
                        <?= dt_icon($icon) ?> <span><?= dt_e($label) ?></span><?= dt_icon('caret') ?>
                    </button>
                    <div class="sub<?= $isReports ? ' show' : '' ?>" id="sub-<?= dt_e($key) ?>">
                        <?php foreach ($subs as [$subLabel, $subPage]): ?>
                            <a href="<?= dt_e($subPage) ?>"<?= ($isReports && $subPage === 'purchasesreport.php') ? ' class="active" aria-current="page"' : '' ?>><span><?= dt_e($subLabel) ?></span></a>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <a href="<?= dt_e($page) ?>" title="<?= dt_e($label) ?>">
                        <?= dt_icon($icon) ?> <span><?= dt_e($label) ?></span>
                    </a>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
</nav>
<div class="backdrop" id="backdrop"></div>

<div class="content-page">
    <main class="content" id="main">

        <div class="page-title-box">
            <h1 class="page-title"><?= dt_e($p['heading']) ?></h1>
            <?php if ((string)$p['sub'] !== ''): ?><p class="page-sub"><?= dt_e($p['sub']) ?></p><?php endif; ?>
        </div>
<?php
}

/**
 * Print the close of the page content and the footer.
 *
 * @return void
 */
function dt_render_close(): void
{
    ?>
    </main>

    <footer class="footer">
        &copy; <?= dt_e(date('Y')) ?> Bushra Farming and Livestock. All rights reserved.
    </footer>
</div>
<?php
}

/* ================================================================
 * 5. PAGE MARKUP
 * ============================================================== */

/**
 * Filter card and report card.
 *
 * @param string                           $from      Default From (Y-m-d).
 * @param string                           $to        Default To (Y-m-d).
 * @param list<array{id:int,label:string}> $suppliers Suppliers that have at least one purchase of any type.
 *
 * @return void
 */
function dt_view_report(string $from, string $to, array $suppliers): void
{
    ?>
        <div class="row">
          <div class="col-12 mb-4">
            <div class="card" id="filterCard">
              <div class="card-body">
                <div class="card-head">
                  <h2 class="header-title">Purchase Report</h2>
                </div>

                <form id="filterForm" novalidate autocomplete="off">
                  <div class="form-row">
                    <div class="form-group col-12 col-md-3">
                      <label for="From">From <span class="req">*</span></label>
                      <input type="date" class="form-control" id="From" name="From" value="<?= dt_e($from) ?>" required>
                      <div class="invalid-feedback" id="FromFb">Both From and To dates are required.</div>
                    </div>
                    <div class="form-group col-12 col-md-3">
                      <label for="To">To <span class="req">*</span></label>
                      <input type="date" class="form-control" id="To" name="To" value="<?= dt_e($to) ?>" required>
                      <div class="invalid-feedback" id="ToFb">Both From and To dates are required.</div>
                    </div>
                    <div class="form-group col-12 col-md-6">
                      <label for="SupplierId">Supplier</label>
                      <select class="form-control" id="SupplierId" name="SupplierId">
                        <option value=""></option>
<?php foreach ($suppliers as $s): ?>
                        <option value="<?= (int)$s['id'] ?>"><?= dt_e($s['label']) ?></option>
<?php endforeach; ?>
                      </select>
                      <div class="invalid-feedback" id="SupplierIdFb">The selected supplier does not exist.</div>
                    </div>
                  </div>
                  <div class="form-row">
                    <div class="form-group col-12 col-md-4">
                      <label for="Type">Type</label>
                      <select class="form-control" id="Type" name="Type">
                        <option value="">All</option>
<?php foreach (DT_TYPES as $ty): ?>
                        <option value="<?= dt_e($ty) ?>"><?= dt_e($ty) ?></option>
<?php endforeach; ?>
                      </select>
                      <div class="invalid-feedback" id="TypeFb">Select a valid type.</div>
                    </div>
                    <div class="form-group col-12 col-md-3">
                      <label for="Status">Status</label>
                      <select class="form-control" id="Status" name="Status">
                        <option value="">All</option>
<?php foreach (DT_STATUSES as $st): ?>
                        <option value="<?= dt_e($st) ?>"><?= dt_e($st) ?></option>
<?php endforeach; ?>
                      </select>
                      <div class="invalid-feedback" id="StatusFb">Select a valid status.</div>
                    </div>
                    <div class="form-group col-12 col-md-2 filter-actions">
                      <button type="submit" class="btn btn-primary btn-sm" id="btnFind"><i class="fas fa-search mr-1" aria-hidden="true"></i> Find</button>
                    </div>
                  </div>
                </form>
              </div>
            </div>
          </div>
        </div>

        <div class="row">
          <div class="col-12 mb-4">
            <div class="card" id="reportCard">
              <div class="card-body">
                <div id="exportBar" class="d-none"></div>
                <div id="dprint" aria-live="polite"></div>
                <div id="prtWrap" class="text-right mt-2 d-none">
                  <button type="button" class="btn btn-primary btn-sm" id="btnPrint"><i class="fas fa-print mr-1" aria-hidden="true"></i> Print</button>
                </div>
                <div id="exportHold" class="d-none"></div>
              </div>
            </div>
          </div>
        </div>
<?php
}

/* ================================================================
 * 6. REQUEST FLOW
 * ============================================================== */

/* ================================================================
 * LOGIN REQUIRED (same as livestock.php / products.php): signed-in user with the Purchase Report permission
 * (menu 8, submenu 2). Both run before anything is read from the database or printed.
 * ============================================================== */

dt_security_headers();

dt_require_login();          // anonymous: redirect to login.php (POST = JSON 401)
dt_require_permission(8, 2); // no Purchase Report permission: 403

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'POST') {
    dt_handle_post(); // never returns
}

if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD, POST');
    dt_json(dt_fail('Method not allowed.'), 405);
}

/* ---------- GET: collect everything the page needs, then release the session ---------- */

$csrf       = dt_csrf_token();
$csrfField  = dt_csrf_field();
$userName   = trim((string)($_SESSION['name'] ?? ''));
$userName   = $userName !== '' ? $userName : (string)($_SESSION['username'] ?? 'User');
$initial    = mb_strtoupper(mb_substr($userName, 0, 1)) ?: 'U';
$agencyName = BF_FARM_NAME;
$logoutUrl  = '../index.php';
$logoUrl    = dt_find_logo(DT_LOGO_FILE);

/* Sidebar and user menu, same entries and permission ids as pages/livestock.php, pages/products.php and pages/dashboard.php.
 * Row: key, label, icon, menu id, page, submenu links (label, page, submenu id). */
$bfMenu = [
    ['dashboard', 'Dashboard', 'home', 1, 'dashboard.php', []],
    ['livestock', 'Livestock', 'livestock', 3, 'livestock.php', []],
    ['farms', 'Farms', 'farms', 13, 'farms.php', []],
    ['products', 'Products', 'products', 4, 'products.php', []],
    ['people', 'People', 'people', 6, 'customers.php', [
        ['Customers', 'customers.php', 1],
        ['Suppliers', 'suppliers.php', 2],
        ['Shareholders', 'shareholders.php', 3],
        ['Employees', 'employees.php', 4],
        ['Lenders', 'lenders.php', 5],
        ['Investees', 'investees.php', 6],
    ]],
    ['workspace', 'Workspace', 'workspace', 14, 'workspace.php', []],
    ['accounting', 'Accounting', 'accounting', 7, 'chartofaccounts.php', [
        ['Chart of Accounts', 'chartofaccounts.php', 1],
        ['Receipts', 'receipts.php', 2],
        ['Customer Deposit', 'customerdeposit.php', 9],
        ['Payments', 'payments.php', 3],
        ['Expenses', 'expenses.php', 4],
        ['Account Transfer', 'accounttransfer.php', 5],
        ["Owner's Equity", 'equity.php', 6],
        ['Payrolls', 'payrolls.php', 7],
        ['Assets', 'assets.php', 8],
        ['General Journal', 'generaljournal.php', 10],
        ['Investments', 'investments.php', 11],
    ]],
    ['reports', 'Reports', 'reports', 8, 'salesreport.php', [
        ['Sales Report', 'salesreport.php', 1],
        ['Purchase Report', 'purchasesreport.php', 2],
        ['Products Report', 'productsreport.php', 23],
        ['Livestock', 'livestockreport.php', 3],
        ['Customers', 'customersreport.php', 4],
        ['Suppliers', 'suppliersreport.php', 5],
        ['Employees', 'employeesreport.php', 6],
        ['Shareholders', 'shareholdersreport.php', 7],
        ['Users', 'usersreport.php', 8],
        ['Chart of Accounts', 'chartofaccountsreport.php', 9],
        ['Receipts', 'receiptsreport.php', 10],
        ['Deposit Report', 'depositreport.php', 21],
        ['Payments', 'paymentsreport.php', 11],
        ['Cash Report', 'cashreport.php', 12],
        ['Expenses', 'expensesreport.php', 13],
        ['Account Transfer', 'accounttransferreport.php', 14],
        ['Payrolls', 'payrollsreport.php', 15],
        ['Assets', 'assetsreport.php', 16],
        ['Investments Report', 'investmentsreport.php', 24],
        ['Farms Report', 'farmsreport.php', 25],
        ['Trial Balance', 'trialbalance.php', 22],
        ['Income Statement', 'incomestatement.php', 17],
        ['Equity Statement', 'equitystatement.php', 18],
        ['Balance Sheet', 'balancesheet.php', 19],
        ['Cash Flow', 'cashflow.php', 20],
    ]],
    ['settings', 'Settings', 'settings', 9, 'settings.php', []],
];
$navigation = [];
foreach ($bfMenu as [$bfKey, $bfLabel, $bfIcon, $bfMenuId, $bfPage, $bfSubs]) {
    if ($bfSubs === []) {
        if (dt_has_permission($bfMenuId, 1)) {
            $navigation[] = [$bfKey, $bfLabel, $bfIcon, $bfPage, []];
        }
        continue;
    }
    $bfAllowed = [];
    foreach ($bfSubs as [$bfSubLabel, $bfSubPage, $bfSubId]) {
        if (dt_has_permission($bfMenuId, $bfSubId)) {
            $bfAllowed[] = [$bfSubLabel, $bfSubPage];
        }
    }
    if ($bfAllowed !== []) {
        $navigation[] = [$bfKey, $bfLabel, $bfIcon, $bfPage, $bfAllowed];
    }
}

/** @var list<array{0:string,1:string,2:string}> $userMenu label, page, icon (top-right menu, only what the user may open) */
$userMenu = [];
if (dt_has_permission(10, 1)) {
    $userMenu[] = ['Users', 'users.php', 'users'];
}
if (dt_has_permission(10, 2)) {
    $userMenu[] = ['Activities', 'activities.php', 'activities'];
}

try {
    $pdo       = dt_pdo();
    $suppliers = [];
    /* Suppliers that have a purchase in ANY of the four purchase tables. */
    foreach (dt_q(
        $pdo,
        'SELECT s.supplierid, s.name, s.contact FROM suppliers s
          WHERE EXISTS (SELECT 1 FROM purchases pu WHERE pu.supplierid = s.supplierid)
             OR EXISTS (SELECT 1 FROM rawmaterialpurchases rp WHERE rp.supplierid = s.supplierid)
             OR EXISTS (SELECT 1 FROM fgpurchases fp WHERE fp.supplierid = s.supplierid)
             OR EXISTS (SELECT 1 FROM livestockstorepurchases lp WHERE lp.supplierid = s.supplierid)
          ORDER BY s.name ASC, s.supplierid ASC'
    )->fetchAll() as $row) {
        $suppliers[] = [
            'id'    => (int)$row['supplierid'],
            'label' => dt_supplier_label((string)$row['name'], (string)($row['contact'] ?? ''), (int)$row['supplierid']),
        ];
    }
} catch (Throwable $e) {
    dt_log_error('[purchasesreport view] ' . dt_describe_throwable($e));
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Something went wrong</title></head><body><p>Something went wrong. Please try again.</p></body></html>';
    exit;
}

$today    = date('Y-m-d');
$firstDay = date('Y-m-01');

$page = [
    'nav' => $navigation, 'userMenu' => $userMenu, 'userName' => $userName, 'initial' => $initial,
    'agencyName' => $agencyName, 'logoUrl' => $logoUrl, 'logoutUrl' => $logoutUrl,
    'csrfField' => $csrfField, 'docTitle' => 'Purchase Report', 'heading' => 'Purchase Report',
    'sub' => 'Review the purchases of a period (livestock and products, raw materials, finished goods and livestock store): what was bought, paid and what you still owe each supplier. Choose a date range and, if you want, one supplier, type or status.',
];

/* ---------- Render ---------- */

// Everything that needs the session has been read: release the session lock before rendering.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

dt_render_open($page);
dt_view_report($firstDay, $today, $suppliers);
dt_render_close();

$cfg = [
    'csrf'    => $csrf,
    'self'    => 'purchasesreport.php',
    'farm'    => $agencyName,
    'logo'    => $logoUrl,
    'company' => dt_company_html($agencyName, $logoUrl),
];
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$n         = dt_n();

/* ================================================================
 * 7. JAVASCRIPT
 * ============================================================== */
?>

<a class="scroll-to-top" href="#main" aria-label="Back to top"><i class="fas fa-angle-up" aria-hidden="true"></i></a>

<!-- CDN: jQuery 3.5.1 + Bootstrap 4.6 bundle (includes Popper) -->
<script nonce="<?= $n ?>" src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js"></script>
<!-- CDN: DataTables + Buttons (export bar; Print uses window.print()) -->
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap4.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.bootstrap4.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.html5.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/select2/4.0.13/js/select2.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/2.1.4/toastr.min.js"></script>

<!-- ===================== Shell JavaScript (same behavior as dashboard.php) ===================== -->
<script nonce="<?= $n ?>">
(function () {
    'use strict';
    var body     = document.body;
    var toggle   = document.getElementById('menuToggle');
    var backdrop = document.getElementById('backdrop');
    var mq       = window.matchMedia('(max-width: 768px)');
    var KEY      = 'dt_sidebar';

    function syncAria() {
        var open = mq.matches ? body.classList.contains('sidebar-open') : !body.classList.contains('enlarged');
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    function closeMobile() { body.classList.remove('sidebar-open'); syncAria(); }

    toggle.addEventListener('click', function () {
        if (mq.matches) {
            body.classList.toggle('sidebar-open');
        } else {
            body.classList.toggle('enlarged');
            try { localStorage.setItem(KEY, body.classList.contains('enlarged') ? 'collapsed' : 'open'); } catch (e) {}
        }
        syncAria();
    });
    backdrop.addEventListener('click', closeMobile);
    var onMq = function () { body.classList.remove('sidebar-open'); if (mq.matches) body.classList.remove('enlarged'); syncAria(); };
    if (mq.addEventListener) { mq.addEventListener('change', onMq); } else if (mq.addListener) { mq.addListener(onMq); }
    syncAria();

    // Sidebar sub-menus (accordion: one open at a time)
    var subBtns = document.querySelectorAll('[data-sub]');
    function setSub(btn, open) {
        var panel = document.getElementById(btn.getAttribute('aria-controls'));
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (panel) { panel.classList.toggle('show', open); }
    }
    Array.prototype.forEach.call(subBtns, function (btn) {
        btn.addEventListener('click', function () {
            if (!mq.matches && body.classList.contains('enlarged')) { body.classList.remove('enlarged'); syncAria(); }
            var open = btn.getAttribute('aria-expanded') !== 'true';
            Array.prototype.forEach.call(subBtns, function (other) { setSub(other, false); });
            setSub(btn, open);
        });
    });

    // Logo file that fails to load: swap it for the brand name text.
    var logo      = document.getElementById('logo');
    var brandText = document.getElementById('brandText');
    if (logo) {
        logo.addEventListener('error', function () {
            logo.hidden = true;
            if (brandText) { brandText.hidden = false; }
        });
    }

    // User dropdown (own open/close logic, not Bootstrap's)
    var userBtn  = document.getElementById('userToggle');
    var userMenu = document.getElementById('userMenu');
    function setMenu(open) {
        userMenu.classList.toggle('show', open);
        userBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    userBtn.addEventListener('click', function (e) { e.stopPropagation(); setMenu(!userMenu.classList.contains('show')); });
    document.addEventListener('click', function (e) { if (!userMenu.contains(e.target)) setMenu(false); });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            if (userMenu.classList.contains('show')) { setMenu(false); userBtn.focus(); }
            closeMobile();
        }
    });

    // Logout: confirm, then block double submit
    var logoutForm  = document.getElementById('logoutForm');
    var logoutBtn   = document.getElementById('logoutBtn');
    var logoutLabel = document.getElementById('logoutLabel');
    logoutForm.addEventListener('submit', function (e) {
        if (!window.confirm('Are you sure you want to log out?')) { e.preventDefault(); return; }
        logoutBtn.disabled = true;
        logoutLabel.textContent = 'Logging out\u2026';
    });
    window.addEventListener('pageshow', function () {
        logoutBtn.disabled = false;
        logoutLabel.textContent = 'Logout';
    });
})();
</script>

<!-- ===================== Common JavaScript ===================== -->
<script nonce="<?= $n ?>">
    var CFG = <?= json_encode($cfg, $jsonFlags) ?>;
    var CSRF = CFG.csrf;
    var URL_SELF = CFG.self;

    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 5000 };

    /* ---------- Scroll to top ---------- */
    $(window).on('scroll', function () {
      $('.scroll-to-top').toggle($(this).scrollTop() > 100);
    });
    $('.scroll-to-top').on('click', function (e) {
      e.preventDefault();
      $('html, body').animate({ scrollTop: 0 }, 400);
    });

    /* ---------- Helpers ---------- */
    function esc(s) {
      return $('<div>').text(s == null ? '' : s).html();
    }

    function toMinor(s, scale) {
      var p = String(s).split('.');
      return BigInt(p[0]) * (10n ** BigInt(scale)) + BigInt((p[1] || '').padEnd(scale, '0'));
    }
    // Signed decimal text from the server ("-5.50", "1234.50") to BigInt minor units (scale 2)
    function toMinorSigned(s) {
      s = String(s == null ? '0' : s);
      var neg = s.charAt(0) === '-';
      var m = toMinor(neg ? s.substring(1) : s, 2);
      return neg ? -m : m;
    }
    // BigInt minor units (scale 2) to "$1,234.50" (negative: "-$5.00")
    function minorMoney(m) {
      var neg = m < 0n;
      var a = neg ? -m : m;
      var whole = (a / 100n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',');
      return (neg ? '-' : '') + '$' + whole + '.' + (a % 100n).toString().padStart(2, '0');
    }
    function moneyS(s) { return minorMoney(toMinorSigned(s)); }

    // POST helper: always sends CSRF, expects JSON
    function api(data) {
      data.csrf_token = CSRF;
      return $.ajax({ url: URL_SELF, type: 'POST', data: data, dataType: 'json' })
        .fail(function (xhr) {
          var msg = (xhr.responseJSON && xhr.responseJSON.message) || 'Request failed. Please try again.';
          toastr.error(msg);
        });
    }
</script>

<!-- ===================== Page JavaScript ===================== -->
<script nonce="<?= $n ?>">
    var repSeq = 0;
    var searching = false;

    /* ---------- Fields (feedback element id = input id + "Fb") ---------- */
    var FIELDS = {
      From:       ['#From',       '#FromFb'],
      To:         ['#To',         '#ToFb'],
      SupplierId: ['#SupplierId', '#SupplierIdFb'],
      Type:       ['#Type',       '#TypeFb'],
      Status:     ['#Status',     '#StatusFb']
    };
    var FB_DEFAULTS = {};
    $.each(FIELDS, function (key, pair) { FB_DEFAULTS[key] = $(pair[1]).text(); });

    function clearInvalid() {
      $.each(FIELDS, function (key, pair) {
        $(pair[0]).removeClass('is-invalid');
        $(pair[1]).text(FB_DEFAULTS[key]);
      });
    }
    function markInvalid(key, message) {
      if (!FIELDS[key]) { return; }
      if (message) { $(FIELDS[key][1]).text(message); }
      $(FIELDS[key][0]).addClass('is-invalid');
    }
    function focusField(key) {
      if (!FIELDS[key]) { return; }
      var $f = $(FIELDS[key][0]);
      if ($f.hasClass('select2-hidden-accessible')) { $f.select2('open'); } else { $f.trigger('focus'); }
    }

    function realDate(s) {
      if (!/^\d{4}-\d{2}-\d{2}$/.test(s)) { return false; }
      var d = new Date(s + 'T00:00:00');
      return !isNaN(d.getTime()) && d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2) === s;
    }

    /* ---------- Select2 setup ---------- */
    $('#SupplierId').select2({ theme: 'bootstrap4', width: '100%', placeholder: 'All suppliers', allowClear: true });
    $('#Type').select2({ theme: 'bootstrap4', width: '100%', minimumResultsForSearch: Infinity });
    $('#Status').select2({ theme: 'bootstrap4', width: '100%', minimumResultsForSearch: Infinity });
    $('#From, #To, #SupplierId, #Type, #Status').on('input change', function () {
      var id = '#' + this.id;
      $.each(FIELDS, function (key, pair) {
        if (pair[0] === id) { $(pair[0]).removeClass('is-invalid'); $(pair[1]).text(FB_DEFAULTS[key]); }
      });
    });

    /* ---------- Report (printable block): 13 columns, same as the exports ----------
     * Index: 0 #, 1 Date, 2 Purchase, 3 Reference, 4 Type, 5 Supplier, 6 Items,
     *        7 Total, 8 Paid Now, 9 Paid Later, 10 Total Paid, 11 Balance, 12 Status */
    var COLS = ['#', 'Date', 'Purchase', 'Reference', 'Type', 'Supplier', 'Items', 'Total', 'Paid Now', 'Paid Later', 'Total Paid', 'Balance', 'Status'];

    function moneyCell(s) { return '<td class="rp-num">' + esc(moneyS(s)) + '</td>'; }
    function balanceCell(s) {
      var m = toMinorSigned(s);
      var cls = m > 0n ? 'rp-owe' : (m < 0n ? 'rp-credit' : '');
      return '<td class="rp-num ' + cls + '">' + esc(minorMoney(m)) + '</td>';
    }

    function filterLine(res) { return 'Supplier: ' + res.filters.supplier + ' | Type: ' + res.filters.type + ' | Status: ' + res.filters.status; }
    function rangeLine(res) { return 'Print Date: ' + res.from + ' UP ' + res.to; }

    function buildReport(res) {
      var h = '<div class="rp-wrap">';

      h += '<div class="rp-head">' +
             '<div class="rp-left">' + CFG.company + '</div>' +
             '<div class="rp-right">' +
               '<div class="rp-title">Purchase Report</div>' +
               '<div class="rp-dates"><b>Print Date:</b> ' + esc(res.from) + ' <b>UP</b> ' + esc(res.to) + '</div>' +
               '<div class="rp-filters"><b>Supplier:</b> ' + esc(res.filters.supplier) + ' | <b>Type:</b> ' + esc(res.filters.type) + ' | <b>Status:</b> ' + esc(res.filters.status) + '</div>' +
             '</div>' +
           '</div>';

      h += '<table class="rp-table"><thead><tr>';
      for (var c = 0; c < COLS.length; c++) { h += '<th>' + esc(COLS[c]) + '</th>'; }
      h += '</tr></thead><tbody>';

      if (!res.rows.length) {
        h += '<tr><td class="rp-empty" colspan="' + COLS.length + '">No purchases found for this period.</td></tr>';
      }
      for (var i = 0; i < res.rows.length; i++) {
        var r = res.rows[i];
        h += '<tr>' +
               '<td>' + esc(i + 1) + '</td>' +
               '<td>' + esc(r.date) + '</td>' +
               '<td>' + esc(r.code) + '</td>' +
               '<td>' + esc(r.reference) + '</td>' +
               '<td>' + esc(r.type) + '</td>' +
               '<td>' + esc(r.supplier) + '</td>' +
               '<td class="rp-num">' + esc(r.items) + '</td>' +
               moneyCell(r.total) + moneyCell(r.paidnow) + moneyCell(r.paidlater) + moneyCell(r.totalpaid) +
               balanceCell(r.balance) +
               '<td>' + esc(r.status) + '</td>' +
             '</tr>';
      }
      var t = res.totals;
      // Total row: label over columns 1 to 6, empty Items cell, five money cells, empty Status cell (6 + 1 + 5 + 1 = 13)
      h += '<tr class="rp-total">' +
             '<td colspan="6">Total</td>' +
             '<td></td>' +
             moneyCell(t.total) + moneyCell(t.paidnow) + moneyCell(t.paidlater) + moneyCell(t.totalpaid) +
             balanceCell(t.balance) +
             '<td></td>' +
           '</tr>';
      h += '</tbody></table>';
      h += '</div>';
      $('#dprint').html(h);
    }

    /* ---------- Export bar (hidden #tblExport -> DataTables Buttons) ---------- */
    function buildExport(res, fromRaw, toRaw) {
      if ($.fn.DataTable.isDataTable('#tblExport')) { $('#tblExport').DataTable().destroy(); }
      $('#exportBar').empty();

      var t = '<table id="tblExport"><thead><tr>';
      for (var c = 0; c < COLS.length; c++) { t += '<th>' + esc(COLS[c]) + '</th>'; }
      t += '</tr></thead><tbody>';
      for (var i = 0; i < res.rows.length; i++) {
        var r = res.rows[i];
        t += '<tr>' +
               '<td>' + esc(i + 1) + '</td>' +
               '<td>' + esc(r.date) + '</td>' +
               '<td>' + esc(r.code) + '</td>' +
               '<td>' + esc(r.reference) + '</td>' +
               '<td>' + esc(r.type) + '</td>' +
               '<td>' + esc(r.supplier) + '</td>' +
               '<td>' + esc(r.items) + '</td>' +
               '<td>' + esc(moneyS(r.total)) + '</td>' +
               '<td>' + esc(moneyS(r.paidnow)) + '</td>' +
               '<td>' + esc(moneyS(r.paidlater)) + '</td>' +
               '<td>' + esc(moneyS(r.totalpaid)) + '</td>' +
               '<td>' + esc(moneyS(r.balance)) + '</td>' +
               '<td>' + esc(r.status) + '</td>' +
             '</tr>';
      }
      t += '</tbody></table>';
      $('#exportHold').html(t);

      var tt = res.totals;
      var title = 'Purchase Report';
      var safe = function (s) { return String(s).replace(/[\\\/:*?"<>|]/g, '').replace(/\s+/g, ' ').trim(); };
      var fname = 'Purchase Report ' + fromRaw + ' to ' + toRaw +
        (res.filters.supplier !== 'All suppliers' ? ' - ' + safe(res.filters.supplier) : '') +
        (res.filters.type !== 'All' ? ' - ' + safe(res.filters.type) : '') +
        (res.filters.status !== 'All' ? ' - ' + res.filters.status : '');
      var top = rangeLine(res) + '\n' + filterLine(res);

      // Final Total row appended to the exported body: "Total" in the Supplier column (5), totals in the money columns (7 to 11)
      var exportOptions = {
        customizeData: function (data) {
          var row = [], q;
          for (q = 0; q < data.header.length; q++) { row.push(''); }
          row[5] = 'Total';
          row[7] = moneyS(tt.total);     row[8] = moneyS(tt.paidnow);  row[9] = moneyS(tt.paidlater);
          row[10] = moneyS(tt.totalpaid); row[11] = moneyS(tt.balance);
          data.body.push(row);
        }
      };
      var base = { className: 'btn btn-secondary btn-sm', title: title, filename: fname, exportOptions: exportOptions };

      var dt = $('#tblExport').DataTable({
        paging: false, searching: false, ordering: false, info: false, autoWidth: false,
        dom: 'B',
        buttons: [
          $.extend({}, base, { extend: 'copyHtml5',  text: '<i class="fas fa-copy"></i> Copy', title: '' }),
          $.extend({}, base, { extend: 'csvHtml5',   text: '<i class="fas fa-file-csv"></i> CSV', messageTop: top }),
          $.extend({}, base, { extend: 'excelHtml5', text: '<i class="fas fa-file-excel"></i> Excel', messageTop: top }),
          $.extend({}, base, {
            extend: 'pdfHtml5', text: '<i class="fas fa-file-pdf"></i> PDF',
            orientation: 'landscape', pageSize: 'A4',
            messageTop: top,
            customize: function (doc) {
              doc.defaultStyle.fontSize = 7;
              doc.pageMargins = [20, 20, 20, 20];
              if (doc.styles && doc.styles.tableHeader) { doc.styles.tableHeader.fontSize = 7; }
              var tbl = null;
              $.each(doc.content, function (_, c) { if (c.table) { tbl = c.table; } });
              if (!tbl) { return; }
              // 13 columns: #, Date, Purchase, Reference, Type, Supplier (flexible), Items, 5 money columns, Status
              tbl.widths = [16, 46, 34, 52, 56, '*', 28, 50, 50, 50, 50, 50, 40];
              $.each(tbl.body, function (ri, row) {
                // right align Items (6) and the money columns (7 to 11)
                for (var ci = 6; ci <= 11; ci++) { if (row[ci]) { row[ci].alignment = 'right'; } }
                if (ri === tbl.body.length - 1) {
                  $.each(row, function (_, cell) { if (cell) { cell.bold = true; } });
                }
              });
            }
          }),
          {
            className: 'btn btn-secondary btn-sm',
            text: '<i class="fas fa-print"></i> Print',
            action: function () { window.print(); }
          }
        ]
      });
      dt.buttons().container().appendTo('#exportBar');
      $('#exportBar').removeClass('d-none');
      $('#prtWrap').removeClass('d-none');
    }

    /* ---------- Find ---------- */
    $('#filterForm').on('submit', function (e) {
      e.preventDefault();
      if (searching) { return; }
      clearInvalid();

      var fromRaw = $.trim($('#From').val());
      var toRaw   = $.trim($('#To').val());

      if (!fromRaw || !toRaw) {
        var k = !fromRaw ? 'From' : 'To';
        markInvalid(k, 'Both From and To dates are required.');
        focusField(k);
        toastr.error('Both From and To dates are required.');
        return;
      }
      if (!realDate(fromRaw) || !realDate(toRaw)) {
        var k2 = !realDate(fromRaw) ? 'From' : 'To';
        markInvalid(k2, 'Please enter valid dates.');
        focusField(k2);
        toastr.error('Please enter valid dates.');
        return;
      }
      if (fromRaw > toRaw) {
        markInvalid('From', 'From date must be before or equal to To date.');
        focusField('From');
        toastr.error('From date must be before or equal to To date.');
        return;
      }

      searching = true;
      var seq  = ++repSeq;
      var $btn = $('#btnFind').prop('disabled', true)
        .html('<span class="spinner-border spinner-border-sm mr-1" role="status" aria-hidden="true"></span> Find');

      api({
        action: 'report',
        From: fromRaw,
        To: toRaw,
        SupplierId: $('#SupplierId').val() || '',
        Type: $('#Type').val() || '',
        Status: $('#Status').val() || ''
      }).done(function (res) {
        if (seq !== repSeq) { return; }
        if (res.success) {
          buildReport(res);
          buildExport(res, fromRaw, toRaw);
          return;
        }
        if (res.field) { markInvalid(res.field, res.message); focusField(res.field); }
        toastr.error(res.message);
      }).always(function () {
        searching = false;
        $btn.prop('disabled', false).html('<i class="fas fa-search mr-1" aria-hidden="true"></i> Find');
      });
    });

    /* ---------- Print (only #dprint is visible, see @media print) ---------- */
    $('#btnPrint').on('click', function () { window.print(); });

    /* ---------- Build the report with the default filters on DOM ready ---------- */
    $(function () { $('#filterForm').trigger('submit'); });
</script>
</body>
</html>