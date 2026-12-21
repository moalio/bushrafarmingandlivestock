<?php

declare(strict_types=1);

/**
 * pages/productsreport.php
 * ---------------------------------------------------------------
 * Bushra Farming and Livestock: Products Report (sidebar > Reports > Products Report).
 *
 * LOGIN REQUIRED (same as pages/dashboard.php and pages/products.php): an anonymous visitor is redirected to
 * login.php (dt_require_login) and a signed-in user needs the Products Report permission (menu 8, submenu 23, key "8-23").
 * The sidebar and the user menu only show pages the signed-in user may open.
 * REMINDER: 8-23 must exist in DT_ROUTES of db.php and in the catalog of pages/users.php.
 *
 * READ-ONLY page: no INSERT, UPDATE or DELETE, no activitylogs row, no table or column is created.
 * One row per product for a date range: bought, sold, returned, adjusted, moved, sales result, stock on hand today, expire date.
 * One AJAX action (POST, JSON): report.
 *
 * Every sum comes from a derived table grouped by productid (purchases, sales, returns, adjustments, moves), joined with
 * LEFT JOIN to products, so a detail row is never multiplied by another join. All money and quantities are integer
 * minor units / integers: no float is used anywhere.
 *   boughtqty  = SUM(purchaseitems.stockadded)            (SALES units, product lines only)
 *   boughtcost = SUM(purchaseitems.totalcost)             (column "totalcost" in the database)
 *   soldqty    = SUM(invoiceitems.quantity)               (sales units, product lines only)
 *   soldamount = SUM(invoiceitems.linetotal)              (quantity x price of the lines, before invoice discount and VAT)
 *   retamount  = SUM(salereturnitems.quantity x priceeach) (same basis as soldamount: price of the original line)
 *   adjinc     = SUM(productadjustments.quantity) where adjustmenttype = 'Increase'   (adjustmentdate in the range)
 *   adjdec     = SUM(productadjustments.quantity) where adjustmenttype = 'Decrease'   (adjustmentdate in the range)
 *   movein     = SUM(itemmoves.quantity) where direction = 'ToProduct'    (farm item moved INTO the product, moveddate in the range)
 *   moveout    = SUM(itemmoves.quantity) where direction = 'FromProduct'  (product moved BACK to the farm, moveddate in the range)
 *   netsales   = sold amount - returned amount
 *   netcost    = sold cost (invoiceitems.costeach snapshot) - cost of returned units (same snapshot)
 *   profit     = netsales - netcost
 *   stockvalue = products.quantity x products.unitcost    (as of today)
 * Stock on hand (products.quantity) is the live balance. Product adjustments and item moves already change
 * products.quantity when they are saved (pages/products.php and pages/farms.php), so they are INCLUDED in the Stock
 * column and are never added a second time. The four new columns only show how much moved in the selected period.
 * Quantities of different products have different units, so the Total row sums money columns only.
 *
 * Single tenant: no agency id in any query.
 * ---------------------------------------------------------------
 */

require_once __DIR__ . '/../db.php';

if (!defined('DT_ALLOW_CDN')) {
    define('DT_ALLOW_CDN', true); // opt-in: allows the vetted CDN hosts in the CSP for this page only
}

/* ================================================================
 * 1. CONSTANTS AND CONFIG
 * ============================================================== */

const DT_MAX_ROWS    = 10000;
const DT_EXPIRE_DAYS = 30; // "expires soon" window (same as pages/products.php and the dashboard)

const DT_LOGO_FILE = 'bushrofarmingandlivestocklogo.png'; // preferred logo file name
const DT_LOGO_DIRS = ['uploads', 'assets', 'images'];     // folders next to pages/ searched for the logo (in this order)

const BF_FARM_NAME = 'Bushra Farming and Livestock';

/** Accepted values of the Expiry filter (key => label). */
const DT_EXPIRY_FILTERS = ['expired' => 'Expired', 'soon' => 'Expires within 30 days', 'none' => 'No expire date'];

/** Accepted values of the Stock filter (key => label). */
const DT_STOCK_FILTERS = ['in' => 'In stock', 'out' => 'Out of stock'];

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
 * Whole part of a quantity text ("60.0000" gives 60, "7" gives 7). No float is involved.
 *
 * @param string $raw Quantity text from the database.
 *
 * @return int Whole quantity.
 */
function dt_qty_int(string $raw): int
{
    $raw = trim($raw);
    if ($raw === '') {
        return 0;
    }
    $neg   = $raw[0] === '-';
    $parts = explode('.', ltrim($raw, '+-'), 2);
    $int   = preg_match('/^\d+$/', $parts[0]) === 1 ? (int)$parts[0] : 0;

    return $neg ? -$int : $int;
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
 * Human date.
 *
 * @param string $date Y-m-d.
 *
 * @return string e.g. "Oct 26, 2026", or "-" when not a date.
 */
function dt_fmt_date(string $date): string
{
    $time = strtotime($date);

    return $time !== false ? date('M d, Y', $time) : '-';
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
 * Keep only the sidebar entries the signed-in user may open (same rule as pages/dashboard.php).
 * Row: key, label, icon, menu id, page, submenu links (label, page, submenu id).
 *
 * @param list<array<int,mixed>> $menu Sidebar definition.
 *
 * @return list<array{0:string,1:string,2:string,3:string,4:list<array{0:string,1:string}>}> Allowed entries for the shell.
 */
function dt_allowed_navigation(array $menu): array
{
    $out = [];
    foreach ($menu as [$key, $label, $icon, $menuId, $page, $subs]) {
        if ($subs === []) {
            if (dt_has_permission((int)$menuId, 1)) {
                $out[] = [$key, $label, $icon, $page, []];
            }
            continue;
        }
        $allowed = [];
        foreach ($subs as [$subLabel, $subPage, $subId]) {
            if (dt_has_permission((int)$menuId, (int)$subId)) {
                $allowed[] = [$subLabel, $subPage];
            }
        }
        if ($allowed !== []) {
            $out[] = [$key, $label, $icon, $page, $allowed];
        }
    }

    return $out;
}

/* ================================================================
 * 3. AJAX ACTION
 * ============================================================== */

/**
 * Products report for a date range: one row per product.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On invalid input or too many rows.
 */
function dt_act_report(PDO $pdo): array
{
    $fromRaw = trim((string)($_POST['From'] ?? ''));
    $toRaw   = trim((string)($_POST['To'] ?? ''));
    $pidRaw  = trim((string)($_POST['productid'] ?? ''));
    $expRaw  = trim((string)($_POST['expiry'] ?? ''));
    $stkRaw  = trim((string)($_POST['stock'] ?? ''));
    $active  = ((string)($_POST['activeonly'] ?? '1')) === '1';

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

    $labelProduct = 'All products';
    $pid          = 0;
    if ($pidRaw !== '') {
        if (!ctype_digit($pidRaw) || strlen($pidRaw) > 10 || (int)$pidRaw <= 0) {
            throw new DtFail('Select a valid product.', false, 'productid');
        }
        $pid = (int)$pidRaw;
        $row = dt_q($pdo, 'SELECT productname, salesunit FROM products WHERE productid = :id', ['id' => $pid])->fetch();
        if (!is_array($row)) {
            throw new DtFail('Select a valid product.', false, 'productid');
        }
        $labelProduct = (string)$row['productname'] . ' (' . (string)$row['salesunit'] . ')';
    }

    $labelExpiry = 'All';
    if ($expRaw !== '') {
        if (!isset(DT_EXPIRY_FILTERS[$expRaw])) {
            throw new DtFail('Select a valid expiry filter.', false, 'expiry');
        }
        $labelExpiry = DT_EXPIRY_FILTERS[$expRaw];
    }

    $labelStock = 'All';
    if ($stkRaw !== '') {
        if (!isset(DT_STOCK_FILTERS[$stkRaw])) {
            throw new DtFail('Select a valid stock filter.', false, 'stock');
        }
        $labelStock = DT_STOCK_FILTERS[$stkRaw];
    }

    $from  = new DateTimeImmutable($fromRaw);
    $to    = new DateTimeImmutable($toRaw);
    $f     = $from->format('Y-m-d');
    $t     = $to->modify('+1 day')->format('Y-m-d'); // column >= From AND column < To + 1 day: the whole To day
    $today = date('Y-m-d');
    $limit = date('Y-m-d', strtotime('+' . DT_EXPIRE_DAYS . ' days'));

    $params = ['f1' => $f, 't1' => $t, 'f2' => $f, 't2' => $t, 'f3' => $f, 't3' => $t, 'f4' => $f, 't4' => $t, 'f5' => $f, 't5' => $t];
    $where  = [];
    if ($pid > 0) {
        $where[]       = 'pr.productid = :pid';
        $params['pid'] = $pid;
    }
    if ($expRaw === 'expired') {
        $where[]       = 'pr.expiredate IS NOT NULL AND pr.expiredate < :xt';
        $params['xt']  = $today;
    } elseif ($expRaw === 'soon') {
        $where[]       = 'pr.expiredate IS NOT NULL AND pr.expiredate >= :xt AND pr.expiredate <= :xl';
        $params['xt']  = $today;
        $params['xl']  = $limit;
    } elseif ($expRaw === 'none') {
        $where[] = 'pr.expiredate IS NULL';
    }
    if ($stkRaw === 'in') {
        $where[] = 'pr.quantity > 0';
    } elseif ($stkRaw === 'out') {
        $where[] = 'pr.quantity = 0';
    }
    if ($active) {
        $where[] = '(p.productid IS NOT NULL OR s.productid IS NOT NULL OR r.productid IS NOT NULL OR a.productid IS NOT NULL OR mv.productid IS NOT NULL)';
    }

    /*
     * Bought cost: purchaseitems.totalcost (the database column; "purchasecost" is only the PHP constant name in products.php).
     * Returned amount: quantity x priceeach of the return line, so it uses the same basis as invoiceitems.linetotal
     * (salereturnitems.linetotal is scaled by the invoice discount and VAT, so it must not be subtracted from the gross line total).
     * Adjustments (derived table a) and item moves (derived table mv) are quantities only, grouped by productid like the others.
     * products.quantity already contains them (they update it when saved), so the Stock column is NOT changed by these sums.
     */
    $list = dt_q(
        $pdo,
        "SELECT pr.productid, pr.productname, pr.salesunit, pr.quantity, pr.unitcost, pr.expiredate,
                COALESCE(p.boughtqty, 0) AS boughtqty, COALESCE(p.boughtcost, 0) AS boughtcost,
                COALESCE(s.soldqty, 0) AS soldqty, COALESCE(s.soldamount, 0) AS soldamount, COALESCE(s.soldcost, 0) AS soldcost,
                COALESCE(r.retqty, 0) AS retqty, COALESCE(r.retamount, 0) AS retamount, COALESCE(r.retcost, 0) AS retcost,
                COALESCE(a.adjinc, 0) AS adjinc, COALESCE(a.adjdec, 0) AS adjdec,
                COALESCE(mv.movein, 0) AS movein, COALESCE(mv.moveout, 0) AS moveout
           FROM products pr
      LEFT JOIN (SELECT x.productid AS productid, SUM(x.stockadded) AS boughtqty, SUM(x.totalcost) AS boughtcost
                   FROM purchaseitems x
             INNER JOIN purchases h ON h.purchaseid = x.purchaseid
                  WHERE x.itemtype = 'Product' AND h.purchasedate >= :f1 AND h.purchasedate < :t1
               GROUP BY x.productid) p ON p.productid = pr.productid
      LEFT JOIN (SELECT x.productid AS productid, SUM(x.quantity) AS soldqty, SUM(x.linetotal) AS soldamount, SUM(x.quantity * x.costeach) AS soldcost
                   FROM invoiceitems x
             INNER JOIN invoices h ON h.invoiceid = x.invoiceid
                  WHERE x.itemtype = 'Product' AND h.invoicedate >= :f2 AND h.invoicedate < :t2
               GROUP BY x.productid) s ON s.productid = pr.productid
      LEFT JOIN (SELECT q.productid AS productid, SUM(q.quantity) AS retqty, SUM(q.quantity * q.priceeach) AS retamount, SUM(q.quantity * x.costeach) AS retcost
                   FROM salereturnitems q
             INNER JOIN salereturns h ON h.returnid = q.returnid
             INNER JOIN invoiceitems x ON x.invoiceitemid = q.invoiceitemid
                  WHERE q.productid IS NOT NULL AND h.returndate >= :f3 AND h.returndate < :t3
               GROUP BY q.productid) r ON r.productid = pr.productid
      LEFT JOIN (SELECT x.productid AS productid,
                        SUM(CASE WHEN x.adjustmenttype = 'Increase' THEN x.quantity ELSE 0 END) AS adjinc,
                        SUM(CASE WHEN x.adjustmenttype = 'Decrease' THEN x.quantity ELSE 0 END) AS adjdec
                   FROM productadjustments x
                  WHERE x.adjustmentdate >= :f4 AND x.adjustmentdate < :t4
               GROUP BY x.productid) a ON a.productid = pr.productid
      LEFT JOIN (SELECT x.productid AS productid,
                        SUM(CASE WHEN x.direction = 'ToProduct' THEN x.quantity ELSE 0 END) AS movein,
                        SUM(CASE WHEN x.direction = 'FromProduct' THEN x.quantity ELSE 0 END) AS moveout
                   FROM itemmoves x
                  WHERE x.moveddate >= :f5 AND x.moveddate < :t5
               GROUP BY x.productid) mv ON mv.productid = pr.productid"
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '') .
        ' ORDER BY pr.productname ASC, pr.productid ASC LIMIT ' . (DT_MAX_ROWS + 1),
        $params
    )->fetchAll();

    if (count($list) > DT_MAX_ROWS) {
        throw new DtFail('Too many rows. Please choose a shorter date range or select a single product.');
    }

    $tot  = ['boughtcost' => 0, 'netsales' => 0, 'netcost' => 0, 'profit' => 0, 'stockvalue' => 0];
    $rows = [];
    foreach ($list as $r) {
        $boughtQty  = dt_qty_int((string)$r['boughtqty']);
        $boughtCost = dt_sum_to_minor((string)$r['boughtcost']);
        $soldQty    = dt_qty_int((string)$r['soldqty']);
        $retQty     = dt_qty_int((string)$r['retqty']);
        $adjInc     = dt_qty_int((string)$r['adjinc']);
        $adjDec     = dt_qty_int((string)$r['adjdec']);
        $moveIn     = dt_qty_int((string)$r['movein']);
        $moveOut    = dt_qty_int((string)$r['moveout']);
        $netSales   = dt_sum_to_minor((string)$r['soldamount']) - dt_sum_to_minor((string)$r['retamount']);
        $netCost    = dt_sum_to_minor((string)$r['soldcost']) - dt_sum_to_minor((string)$r['retcost']);
        $profit     = $netSales - $netCost;
        $stock      = (int)$r['quantity']; // live balance: already includes adjustments and item moves
        $stockValue = $stock * dt_sum_to_minor((string)$r['unitcost']);

        $expire = ($r['expiredate'] === null || $r['expiredate'] === '') ? '' : substr((string)$r['expiredate'], 0, 10);
        $status = '';
        if ($expire !== '') {
            $status = $expire < $today ? 'Expired' : ($expire <= $limit ? 'Expires soon' : '');
        }

        $tot['boughtcost'] += $boughtCost;
        $tot['netsales']   += $netSales;
        $tot['netcost']    += $netCost;
        $tot['profit']     += $profit;
        $tot['stockvalue'] += $stockValue;

        $rows[] = [
            'productid'    => (int)$r['productid'],
            'name'         => (string)($r['productname'] ?? ''),
            'unit'         => (string)($r['salesunit'] ?? ''),
            'boughtqty'    => $boughtQty,
            'boughtcost'   => dt_signed_decimal($boughtCost),
            'soldqty'      => $soldQty,
            'retqty'       => $retQty,
            'adjinc'       => $adjInc,
            'adjdec'       => $adjDec,
            'movein'       => $moveIn,
            'moveout'      => $moveOut,
            'netsales'     => dt_signed_decimal($netSales),
            'netcost'      => dt_signed_decimal($netCost),
            'profit'       => dt_signed_decimal($profit),
            'currentstock' => $stock,
            'stockvalue'   => dt_signed_decimal($stockValue),
            'expire'       => $expire === '' ? '' : dt_fmt_date($expire),
            'expirestatus' => $status,
        ];
    }

    return [
        'success' => true,
        'from'    => $from->format('M d, Y'),
        'to'      => $to->format('M d, Y'),
        'rows'    => $rows,
        'totals'  => [
            'boughtcost' => dt_signed_decimal($tot['boughtcost']),
            'netsales'   => dt_signed_decimal($tot['netsales']),
            'netcost'    => dt_signed_decimal($tot['netcost']),
            'profit'     => dt_signed_decimal($tot['profit']),
            'stockvalue' => dt_signed_decimal($tot['stockvalue']),
        ],
        'filters' => ['product' => $labelProduct, 'expiry' => $labelExpiry, 'stock' => $labelStock],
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
        dt_log_error('[productsreport ' . $action . '] ' . dt_describe_throwable($e));
        dt_json(dt_fail('Server error. Please try again.'), 500);
    } catch (Throwable $e) {
        dt_log_error('[productsreport ' . $action . '] ' . dt_describe_throwable($e));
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
.custom-control-label { font-weight: 400; }
.custom-control-input:checked ~ .custom-control-label::before { background-color: var(--brand-accent-dark); border-color: var(--brand-accent-dark); }
.custom-control-input:focus ~ .custom-control-label::before { box-shadow: 0 0 0 2px rgba(22, 160, 74, 0.35); }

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
/* ===== Products report (scoped to #dprint) ===== */
#dprint { overflow-x: auto; text-align: left; font-size: 13px; line-height: 1.35; color: var(--muted); }
#dprint .rp-wrap { min-width: 1250px; }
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
#dprint table.rp-table th:nth-child(1) { width: 2.5%; }
#dprint table.rp-table th:nth-child(2) { width: 10%; }
#dprint table.rp-table th:nth-child(3) { width: 4.5%; }
#dprint table.rp-table th:nth-child(4) { width: 5.5%; }
#dprint table.rp-table th:nth-child(5) { width: 6.5%; }
#dprint table.rp-table th:nth-child(6) { width: 5%; }
#dprint table.rp-table th:nth-child(7) { width: 5.5%; }
#dprint table.rp-table th:nth-child(8) { width: 5%; }
#dprint table.rp-table th:nth-child(9) { width: 5%; }
#dprint table.rp-table th:nth-child(10) { width: 5%; }
#dprint table.rp-table th:nth-child(11) { width: 5%; }
#dprint table.rp-table th:nth-child(12) { width: 6.5%; }
#dprint table.rp-table th:nth-child(13) { width: 6.5%; }
#dprint table.rp-table th:nth-child(14) { width: 6.5%; }
#dprint table.rp-table th:nth-child(15) { width: 5%; }
#dprint table.rp-table th:nth-child(16) { width: 6.5%; }
#dprint table.rp-table th:nth-child(17) { width: 7%; }
#dprint table.rp-table th:nth-child(n+4):nth-child(-n+16), #dprint table.rp-table td.rp-num { text-align: right; }
#dprint .rp-pos { color: #0f7a37; font-weight: 600; }
#dprint .rp-neg { color: #9d1d22; font-weight: 600; }
#dprint .rp-warn { color: #9a5b00; font-weight: 600; }
#dprint .rp-exp { display: block; font-size: 11px; }

#dprint table.rp-totals {
    width: 30%; min-width: 17em; margin: 8px 0 0 auto; border-collapse: collapse;
    background: transparent; color: inherit; border: 1px solid var(--line);
}
#dprint table.rp-totals th, #dprint table.rp-totals td { padding: 4px 8px; border: 1px solid var(--line); }
#dprint table.rp-totals th { width: 55%; text-align: left; font-weight: 600; color: var(--heading); }
#dprint table.rp-totals td { text-align: right; }
#dprint .rp-note { margin-top: 6px; font-size: 11px; color: var(--muted); }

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
    #dprint { font-size: 8px; overflow: visible; width: 100%; }
    #dprint .rp-wrap { min-width: 0; }
    #dprint thead { display: table-header-group; }
    #dprint tr, #dprint table.rp-totals { break-inside: avoid; page-break-inside: avoid; }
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
                            <a href="<?= dt_e($subPage) ?>"<?= ($isReports && $subPage === 'productsreport.php') ? ' class="active" aria-current="page"' : '' ?>><span><?= dt_e($subLabel) ?></span></a>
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
 * @param string $from  Default From (Y-m-d).
 * @param string $to    Default To (Y-m-d).
 *
 * @return void
 */
function dt_view_report(string $from, string $to): void
{
    ?>
        <div class="row">
          <div class="col-12 mb-4">
            <div class="card" id="filterCard">
              <div class="card-body">
                <div class="card-head">
                  <h2 class="header-title">Products Report</h2>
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
                      <label for="productid">Product</label>
                      <select class="form-control" id="productid" name="productid"></select>
                      <div class="invalid-feedback" id="productidFb">Select a valid product.</div>
                    </div>
                  </div>
                  <div class="form-row">
                    <div class="form-group col-12 col-md-3">
                      <label for="expiry">Expiry</label>
                      <select class="form-control" id="expiry" name="expiry">
                        <option value="">All</option>
<?php foreach (DT_EXPIRY_FILTERS as $k => $lbl): ?>
                        <option value="<?= dt_e($k) ?>"><?= dt_e($lbl) ?></option>
<?php endforeach; ?>
                      </select>
                      <div class="invalid-feedback" id="expiryFb">Select a valid expiry filter.</div>
                    </div>
                    <div class="form-group col-12 col-md-3">
                      <label for="stock">Stock</label>
                      <select class="form-control" id="stock" name="stock">
                        <option value="">All</option>
<?php foreach (DT_STOCK_FILTERS as $k => $lbl): ?>
                        <option value="<?= dt_e($k) ?>"><?= dt_e($lbl) ?></option>
<?php endforeach; ?>
                      </select>
                      <div class="invalid-feedback" id="stockFb">Select a valid stock filter.</div>
                    </div>
                    <div class="form-group col-12 col-md-4 d-flex align-items-end">
                      <div class="custom-control custom-checkbox mb-2">
                        <input type="checkbox" class="custom-control-input" id="activeonly" name="activeonly" value="1" checked>
                        <label class="custom-control-label" for="activeonly">Only products with activity in this period</label>
                      </div>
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
 * ================================================================
 * LOGIN REQUIRED (same as dashboard.php and products.php):
 *   dt_require_login()      -> anonymous = redirect to login.php (POST = JSON 401)
 *   dt_require_permission() -> no Products Report permission (8-23) = 403 page
 * Both run before anything is read from the database or printed, so they also protect the report action.
 * ============================================================== */

dt_security_headers();

dt_require_login();
dt_require_permission(8, 23);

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

try {
    $pdo      = dt_pdo();
    $products = [];
    foreach (dt_q($pdo, 'SELECT productid, productname, salesunit FROM products ORDER BY productname ASC, productid ASC')->fetchAll() as $row) {
        $products[] = ['id' => (int)$row['productid'], 'text' => (string)$row['productname'] . ' (' . (string)$row['salesunit'] . ')'];
    }
} catch (Throwable $e) {
    dt_log_error('[productsreport view] ' . dt_describe_throwable($e));
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Something went wrong</title></head><body><p>Something went wrong. Please try again.</p></body></html>';
    exit;
}

/**
 * Sidebar: same entries, links and permission ids as pages/dashboard.php.
 * Row: key, label, icon, menu id, page, submenu links (label, page, submenu id).
 * The sidebar only shows what the signed-in user may open (the first administrator sees everything).
 */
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
$navigation = dt_allowed_navigation($bfMenu);

/** @var list<array{0:string,1:string,2:string}> $userMenu label, page, icon (top-right menu, only what the user may open) */
$userMenu = [];
if (dt_has_permission(10, 1)) {
    $userMenu[] = ['Users', 'users.php', 'users'];
}
if (dt_has_permission(10, 2)) {
    $userMenu[] = ['Activities', 'activities.php', 'activities'];
}

// Everything that needs the session has been read: release the session lock before rendering.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$today    = date('Y-m-d');
$firstDay = date('Y-m-01');

$page = [
    'nav' => $navigation, 'userMenu' => $userMenu, 'userName' => $userName, 'initial' => $initial,
    'agencyName' => $agencyName, 'logoUrl' => $logoUrl, 'logoutUrl' => $logoutUrl,
    'csrfField' => $csrfField, 'docTitle' => 'Products Report', 'heading' => 'Products Report',
    'sub' => 'Review products bought, sold, returned, adjusted, moved, in stock and their expire dates for a date range.',
];

/* ---------- Render ---------- */

dt_render_open($page);
dt_view_report($firstDay, $today);
dt_render_close();

$cfg = [
    'csrf'     => $csrf,
    'self'     => 'productsreport.php',
    'farm'     => $agencyName,
    'logo'     => $logoUrl,
    'products' => $products,
    'company'  => dt_company_html($agencyName, $logoUrl),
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

    function fmtInt(n) { return Number(n).toLocaleString('en-US'); }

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
      From:      ['#From',      '#FromFb'],
      To:        ['#To',        '#ToFb'],
      productid: ['#productid', '#productidFb'],
      expiry:    ['#expiry',    '#expiryFb'],
      stock:     ['#stock',     '#stockFb']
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
    var $pSel = $('#productid').empty();
    $pSel.append(new Option('All products', '', true, true));
    $.each(CFG.products, function (i, r) { $pSel.append(new Option(r.text, String(r.id), false, false)); });
    $('#productid').select2({ theme: 'bootstrap4', width: '100%' });
    $('#expiry, #stock').select2({ theme: 'bootstrap4', width: '100%', minimumResultsForSearch: Infinity });
    $('#From, #To, #productid, #expiry, #stock').on('input change', function () {
      var id = '#' + this.id;
      $.each(FIELDS, function (key, pair) {
        if (pair[0] === id) { $(pair[0]).removeClass('is-invalid'); $(pair[1]).text(FB_DEFAULTS[key]); }
      });
    });

    /* ---------- Report (printable block) ---------- */
    var COLS = ['#', 'Product', 'Unit', 'Bought Qty', 'Bought Cost', 'Sold Qty', 'Returned Qty', 'Adj. Increase', 'Adj. Decrease', 'Moved In', 'Moved Out', 'Net Sales', 'Cost of Sales', 'Profit', 'Stock', 'Stock Value', 'Expire Date'];
    var NCOLS = COLS.length;

    function numCell(v) { return '<td class="rp-num">' + esc(fmtInt(v)) + '</td>'; }
    function moneyCell(s) { return '<td class="rp-num">' + esc(moneyS(s)) + '</td>'; }
    function profitClass(m) { return m > 0n ? 'rp-pos' : (m < 0n ? 'rp-neg' : ''); }
    function profitCell(s) {
      var m = toMinorSigned(s);
      return '<td class="rp-num ' + profitClass(m) + '">' + esc(minorMoney(m)) + '</td>';
    }
    function expireCell(r) {
      if (!r.expire) { return '<td>-</td>'; }
      var cls = r.expirestatus === 'Expired' ? 'rp-neg' : (r.expirestatus ? 'rp-warn' : '');
      return '<td>' + esc(r.expire) + (r.expirestatus ? '<span class="rp-exp ' + cls + '">' + esc(r.expirestatus) + '</span>' : '') + '</td>';
    }
    function expireText(r) { return r.expire ? r.expire + (r.expirestatus ? ' (' + r.expirestatus + ')' : '') : '-'; }

    function filterLine(res) {
      return 'Product: ' + res.filters.product + ' | Expiry: ' + res.filters.expiry + ' | Stock: ' + res.filters.stock;
    }
    function rangeLine(res) { return 'Print Date: ' + res.from + ' UP ' + res.to; }

    function buildReport(res) {
      var h = '<div class="rp-wrap">';

      h += '<div class="rp-head">' +
             '<div class="rp-left">' + CFG.company + '</div>' +
             '<div class="rp-right">' +
               '<div class="rp-title">Products Report</div>' +
               '<div class="rp-dates"><b>Print Date:</b> ' + esc(res.from) + ' <b>UP</b> ' + esc(res.to) + '</div>' +
               '<div class="rp-filters"><b>Product:</b> ' + esc(res.filters.product) +
                 ' | <b>Expiry:</b> ' + esc(res.filters.expiry) + ' | <b>Stock:</b> ' + esc(res.filters.stock) + '</div>' +
             '</div>' +
           '</div>';

      h += '<table class="rp-table"><thead><tr>';
      for (var c = 0; c < COLS.length; c++) { h += '<th>' + esc(COLS[c]) + '</th>'; }
      h += '</tr></thead><tbody>';

      if (!res.rows.length) {
        h += '<tr><td class="rp-empty" colspan="' + NCOLS + '">No products found for this period.</td></tr>';
      }
      for (var i = 0; i < res.rows.length; i++) {
        var r = res.rows[i];
        h += '<tr>' +
               '<td>' + esc(i + 1) + '</td>' +
               '<td>' + esc(r.name) + '</td>' +
               '<td>' + esc(r.unit) + '</td>' +
               numCell(r.boughtqty) + moneyCell(r.boughtcost) +
               numCell(r.soldqty) + numCell(r.retqty) +
               numCell(r.adjinc) + numCell(r.adjdec) + numCell(r.movein) + numCell(r.moveout) +
               moneyCell(r.netsales) + moneyCell(r.netcost) + profitCell(r.profit) +
               numCell(r.currentstock) + moneyCell(r.stockvalue) +
               expireCell(r) +
             '</tr>';
      }
      var t = res.totals;
      h += '<tr class="rp-total">' +
             '<td colspan="3">Total</td>' +
             '<td></td>' + moneyCell(t.boughtcost) +
             '<td></td><td></td>' +
             '<td></td><td></td><td></td><td></td>' +
             moneyCell(t.netsales) + moneyCell(t.netcost) + profitCell(t.profit) +
             '<td></td>' + moneyCell(t.stockvalue) +
             '<td></td>' +
           '</tr>';
      h += '</tbody></table>';

      var pm = toMinorSigned(t.profit);
      h += '<table class="rp-totals"><tbody>' +
             '<tr><th>Total Bought Cost:</th><td>' + esc(moneyS(t.boughtcost)) + '</td></tr>' +
             '<tr><th>Total Net Sales:</th><td>' + esc(moneyS(t.netsales)) + '</td></tr>' +
             '<tr><th>Total Cost of Sales:</th><td>' + esc(moneyS(t.netcost)) + '</td></tr>' +
             '<tr><th>Total Profit:</th><td class="' + profitClass(pm) + '">' + esc(minorMoney(pm)) + '</td></tr>' +
             '<tr><th>Total Stock Value:</th><td>' + esc(moneyS(t.stockvalue)) + '</td></tr>' +
           '</tbody></table>';

      h += '<div class="rp-note">Stock is the quantity on hand today. It already includes product adjustments and item moves; ' +
           'Adj. Increase / Adj. Decrease and Moved In (farm item to product) / Moved Out (product back to farm) show only what moved in the selected period.</div>';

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
               '<td>' + esc(r.name) + '</td>' +
               '<td>' + esc(r.unit) + '</td>' +
               '<td>' + esc(fmtInt(r.boughtqty)) + '</td>' +
               '<td>' + esc(moneyS(r.boughtcost)) + '</td>' +
               '<td>' + esc(fmtInt(r.soldqty)) + '</td>' +
               '<td>' + esc(fmtInt(r.retqty)) + '</td>' +
               '<td>' + esc(fmtInt(r.adjinc)) + '</td>' +
               '<td>' + esc(fmtInt(r.adjdec)) + '</td>' +
               '<td>' + esc(fmtInt(r.movein)) + '</td>' +
               '<td>' + esc(fmtInt(r.moveout)) + '</td>' +
               '<td>' + esc(moneyS(r.netsales)) + '</td>' +
               '<td>' + esc(moneyS(r.netcost)) + '</td>' +
               '<td>' + esc(moneyS(r.profit)) + '</td>' +
               '<td>' + esc(fmtInt(r.currentstock)) + '</td>' +
               '<td>' + esc(moneyS(r.stockvalue)) + '</td>' +
               '<td>' + esc(expireText(r)) + '</td>' +
             '</tr>';
      }
      t += '</tbody></table>';
      $('#exportHold').html(t);

      var tt = res.totals;
      var title = 'Products Report';
      var fname = 'Products Report ' + fromRaw + ' to ' + toRaw;
      var top = rangeLine(res) + '\n' + filterLine(res);

      // Final Total row appended to the exported body (money columns only)
      var exportOptions = {
        customizeData: function (data) {
          var row = [], q;
          for (q = 0; q < data.header.length; q++) { row.push(''); }
          row[1] = 'Total';
          row[4] = moneyS(tt.boughtcost);
          row[11] = moneyS(tt.netsales);
          row[12] = moneyS(tt.netcost);
          row[13] = moneyS(tt.profit);
          row[15] = moneyS(tt.stockvalue);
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
              doc.defaultStyle.fontSize = 6;
              doc.pageMargins = [14, 20, 14, 20];
              if (doc.styles && doc.styles.tableHeader) { doc.styles.tableHeader.fontSize = 6; }
              var tbl = null;
              $.each(doc.content, function (_, c) { if (c.table) { tbl = c.table; } });
              if (!tbl) { return; }
              tbl.widths = [14, '*', 28, 30, 46, 28, 34, 32, 32, 28, 28, 46, 46, 46, 28, 48, 60];
              $.each(tbl.body, function (ri, row) {
                for (var ci = 3; ci <= 15; ci++) { if (row[ci]) { row[ci].alignment = 'right'; } }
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
        productid: $('#productid').val() || '',
        expiry: $('#expiry').val() || '',
        stock: $('#stock').val() || '',
        activeonly: $('#activeonly').is(':checked') ? 1 : 0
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