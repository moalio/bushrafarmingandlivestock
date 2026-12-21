<?php

declare(strict_types=1);

/**
 * pages/salesreport.php
 * ---------------------------------------------------------------
 * Bushra Farming and Livestock: Sales Report (sidebar > Reports > Sales Report).
 *
 * READ-ONLY page: no INSERT, UPDATE or DELETE, no activitylogs row, no table or column is created.
 * Reports ALL sales of the system, from three sources, one row per document dated in the chosen range:
 *   1. Livestock sales (pages/livestock.php)  -> `invoices` + `invoiceitems` (itemtype 'Livestock')
 *   2. Product sales   (pages/products.php)   -> `invoices` + `invoiceitems` (itemtype 'Product')
 *      An invoice is classified Livestock, Products or Mixed (both kinds) with EXISTS on invoiceitems.itemtype.
 *   3. Farm Finished Goods sales (pages/farms.php) -> `fgsales` (+ `fgsaleitems`, not needed for the report)
 *      They have no returns, no refunds and no deposit usage (returned = refunded = deposit = 0).
 *
 * Columns: Doc No (INV-n for invoices, FG-n for finished goods sales), Source, Customer, Discount, VAT, Total,
 * Returned, Net Sales, Paid, Refunded, Deposit Used, Balance, Status. A per-source summary block sits above the table.
 *
 * Arithmetic (same as dt_sale_row() of pages/products.php), integer minor units, no float anywhere:
 *   net     = total - returned
 *   netPaid = paid - refunded + deposit
 *   balance = net - netPaid                (SIGNED: negative = the customer overpaid, never clamped here)
 *   status  = Paid when balance <= 0; Partial when balance > 0 and netPaid > 0; otherwise Unpaid.
 * Returns, refunds and deposit usages come from derived tables grouped by invoiceid and joined with LEFT JOIN,
 * so an invoice row is never multiplied by another join. They are all of the invoice up to today (not limited to the range).
 *
 * One AJAX action (POST, JSON): report.
 * LOGIN REQUIRED: anonymous = login.php; needs Reports > Sales Report permission (8-1), also for the report action. Single tenant: no agency id.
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

const BF_FARM_NAME   = 'Bushra Farming and Livestock';
const BF_WALKIN_NAME = 'Walk-in'; // name of the customers row used for unregistered customers

/** Statuses accepted by the Status filter (case-sensitive whitelist). */
const DT_STATUSES = ['Paid', 'Partial', 'Unpaid'];

/** Source filter whitelist (case-sensitive) and the invoiceitems.itemtype literal each invoice source maps to. */
const DT_SRC_LIVESTOCK = 'Livestock';
const DT_SRC_PRODUCTS  = 'Products';
const DT_SRC_FG        = 'Farm Finished Goods';
const DT_SRC_MIXED     = 'Mixed';
const DT_SRC_OTHER     = 'Other'; // invoice without any line (should not exist)
const DT_SOURCES       = [DT_SRC_LIVESTOCK, DT_SRC_PRODUCTS, DT_SRC_FG];
const DT_ITEMTYPES     = [DT_SRC_LIVESTOCK => 'Livestock', DT_SRC_PRODUCTS => 'Product'];

/**
 * TRUE: totalamount already includes discount and VAT (total = subtotal - discount + VAT), as in dt_sale_row().
 * FALSE: totalamount is the plain sum of the lines, so the report derives total = totalamount - discount + VAT.
 */
const DT_TOTAL_INCLUDES_ADJUSTMENTS = true;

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
        'farms'      => '<circle cx="7" cy="16" r="4"/><circle cx="19" cy="18" r="2"/><path d="M4 13V6h5l2 4h6l3 4v2"/><path d="M10.5 18H17"/><path d="M15 10V4"/>',
        'products'   => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/>',
        'people'     => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'workspace'  => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
        'users'      => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/>',
        'accounting' => '<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/>',
        'reports'    => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>',
        'settings'   => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
        'activities' => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
        'menu'       => '<line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/>',
        'logout'     => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
        'caret'      => '<polyline points="6 9 12 15 18 9"/>',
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
 * Split the note of a Walk-in document ("Walk-in: NAME - note") into the walk-in name and the user note
 * (same rule as dt_parse_walkin_note() of pages/livestock.php). Used for invoices and finished goods sales.
 *
 * @param string $customerName Customer name of the row.
 * @param string $note         Stored note.
 *
 * @return array{is:bool,name:string,note:string} Parsed values.
 */
function dt_parse_walkin_note(string $customerName, string $note): array
{
    $is     = strcasecmp($customerName, BF_WALKIN_NAME) === 0;
    $out    = ['is' => $is, 'name' => '', 'note' => $note];
    $prefix = BF_WALKIN_NAME . ': ';
    if ($is && strncmp($note, $prefix, strlen($prefix)) === 0) {
        $rest        = substr($note, strlen($prefix));
        $k           = strpos($rest, ' - ');
        $out['name'] = $k === false ? $rest : substr($rest, 0, $k);
        $out['note'] = $k === false ? '' : substr($rest, $k + 3);
    }

    return $out;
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
 * Label of a customer in the select and in the report header: "Name (contact)" or "Name (#id)".
 *
 * @param string $name    Customer name.
 * @param string $contact Primary contact (may be empty).
 * @param int    $id      Customer id.
 *
 * @return string Label.
 */
function dt_customer_label(string $name, string $contact, int $id): string
{
    return $name . ' (' . (trim($contact) !== '' ? trim($contact) : '#' . $id) . ')';
}

/**
 * Money figures of one sale document, in signed minor units (same math as dt_sale_row() of pages/products.php).
 *
 * @param array<string,string> $raw Database decimal texts: total, discount, vat, paid, returned, refunded, deposit.
 *
 * @return array<string,int|string> total, discount, vat, returned, net, paid, refunded, deposit, balance, status.
 */
function dt_sale_figures(array $raw): array
{
    $discount = dt_sum_to_minor($raw['discount']);
    $vat      = dt_sum_to_minor($raw['vat']);
    $total    = dt_sum_to_minor($raw['total']);
    if (!DT_TOTAL_INCLUDES_ADJUSTMENTS) {
        $total = $total - $discount + $vat;
    }
    $returned = dt_sum_to_minor($raw['returned']);
    $paid     = dt_sum_to_minor($raw['paid']);
    $refunded = dt_sum_to_minor($raw['refunded']);
    $deposit  = dt_sum_to_minor($raw['deposit']);

    $net     = $total - $returned;
    $netPaid = $paid - $refunded + $deposit;
    $balance = $net - $netPaid; // signed: negative = overpaid

    return [
        'total'    => $total,
        'discount' => $discount,
        'vat'      => $vat,
        'returned' => $returned,
        'net'      => $net,
        'paid'     => $paid,
        'refunded' => $refunded,
        'deposit'  => $deposit,
        'balance'  => $balance,
        'status'   => $balance <= 0 ? 'Paid' : ($netPaid > 0 ? 'Partial' : 'Unpaid'),
    ];
}

/* ================================================================
 * 3. AJAX ACTION
 * ============================================================== */

/**
 * Sales report for a date range: one row per invoice or finished goods sale, with totals and a summary per source.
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
    $cidRaw    = trim((string)($_POST['CustomerId'] ?? ''));
    $statusRaw = trim((string)($_POST['Status'] ?? ''));
    $sourceRaw = trim((string)($_POST['Source'] ?? ''));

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

    $cid           = 0;
    $labelCustomer = 'All customers';
    if ($cidRaw !== '' && $cidRaw !== '0') {
        if (!ctype_digit($cidRaw) || strlen($cidRaw) > 10) {
            throw new DtFail('The selected customer does not exist.', false, 'CustomerId');
        }
        $row = dt_q($pdo, 'SELECT customerid, name, companycontact AS primarycontact FROM customers WHERE customerid = :id', ['id' => (int)$cidRaw])->fetch();
        if (!is_array($row)) {
            throw new DtFail('The selected customer does not exist.', false, 'CustomerId');
        }
        $cid           = (int)$row['customerid'];
        $labelCustomer = dt_customer_label((string)$row['name'], (string)($row['primarycontact'] ?? ''), $cid);
    }

    $labelStatus = 'All';
    if ($statusRaw !== '') {
        if (!in_array($statusRaw, DT_STATUSES, true)) {
            throw new DtFail('Select a valid status.', false, 'Status');
        }
        $labelStatus = $statusRaw;
    }

    $labelSource = 'All';
    if ($sourceRaw !== '') {
        if (!in_array($sourceRaw, DT_SOURCES, true)) {
            throw new DtFail('Select a valid source.', false, 'Source');
        }
        $labelSource = $sourceRaw;
    }

    $from = new DateTimeImmutable($fromRaw);
    $to   = new DateTimeImmutable($toRaw);
    $t    = $to->modify('+1 day')->format('Y-m-d'); // date >= From AND date < To + 1 day: the whole To day

    $params = ['f' => $from->format('Y-m-d'), 't' => $t];
    if ($cid > 0) {
        $params['cid'] = $cid;
    }
    $limit = ' LIMIT ' . (DT_MAX_ROWS + 1);

    $docs = []; // unified documents before the status filter

    /* ---------- Sources 1 and 2: invoices (Livestock, Products, Mixed) ---------- */
    if ($sourceRaw !== DT_SRC_FG) {
        $extra = $cid > 0 ? ' AND i.customerid = :cid' : '';
        if ($sourceRaw !== '') {
            // The literal comes from the DT_ITEMTYPES whitelist, never from the request.
            $extra .= " AND EXISTS (SELECT 1 FROM invoiceitems xf WHERE xf.invoiceid = i.invoiceid AND xf.itemtype = '" . DT_ITEMTYPES[$sourceRaw] . "')";
        }

        $invoices = dt_q(
            $pdo,
            "SELECT i.invoiceid, i.invoicedate, i.note, i.totalamount, i.discountamount, i.vatamount, i.paidamount,
                    COALESCE(c.name, '(customer deleted)') AS customername,
                    COALESCE(r.returned, 0) AS returned, COALESCE(f.refunded, 0) AS refunded, COALESCE(d.deposit, 0) AS deposit,
                    EXISTS (SELECT 1 FROM invoiceitems xl WHERE xl.invoiceid = i.invoiceid AND xl.itemtype = 'Livestock') AS haslivestock,
                    EXISTS (SELECT 1 FROM invoiceitems xp WHERE xp.invoiceid = i.invoiceid AND xp.itemtype = 'Product') AS hasproduct
               FROM invoices i
          LEFT JOIN customers c ON c.customerid = i.customerid
          LEFT JOIN (SELECT invoiceid, SUM(totalamount) AS returned FROM salereturns GROUP BY invoiceid) r ON r.invoiceid = i.invoiceid
          LEFT JOIN (SELECT invoiceid, SUM(amount) AS refunded FROM salerefunds GROUP BY invoiceid) f ON f.invoiceid = i.invoiceid
          LEFT JOIN (SELECT invoiceid, SUM(amount) AS deposit FROM customerdepositusages GROUP BY invoiceid) d ON d.invoiceid = i.invoiceid
              WHERE i.invoicedate >= :f AND i.invoicedate < :t" . $extra . '
              ORDER BY i.invoicedate ASC, i.invoiceid ASC' . $limit,
            $params
        )->fetchAll();

        foreach ($invoices as $r) {
            $hasL   = (int)$r['haslivestock'] === 1;
            $hasP   = (int)$r['hasproduct'] === 1;
            $source = $hasL && $hasP ? DT_SRC_MIXED : ($hasL ? DT_SRC_LIVESTOCK : ($hasP ? DT_SRC_PRODUCTS : DT_SRC_OTHER));

            $docs[] = [
                'sort'     => (string)$r['invoicedate'],
                'rank'     => 0,
                'id'       => (int)$r['invoiceid'],
                'docno'    => 'INV-' . (int)$r['invoiceid'],
                'source'   => $source,
                'date'     => (string)$r['invoicedate'],
                'customer' => (string)$r['customername'],
                'note'     => (string)($r['note'] ?? ''),
                'raw'      => [
                    'total'    => (string)$r['totalamount'],
                    'discount' => (string)$r['discountamount'],
                    'vat'      => (string)$r['vatamount'],
                    'paid'     => (string)$r['paidamount'],
                    'returned' => (string)$r['returned'],
                    'refunded' => (string)$r['refunded'],
                    'deposit'  => (string)$r['deposit'],
                ],
            ];
        }
    }

    /* ---------- Source 3: Farm Finished Goods sales (no returns, refunds or deposit usage) ---------- */
    if ($sourceRaw === '' || $sourceRaw === DT_SRC_FG) {
        $extra = $cid > 0 ? ' AND s.customerid = :cid' : '';

        $sales = dt_q(
            $pdo,
            "SELECT s.fgsaleid, s.saledate, s.note, s.totalamount, s.discountamount, s.vatamount, s.paidamount,
                    COALESCE(c.name, '(customer deleted)') AS customername
               FROM fgsales s
          LEFT JOIN customers c ON c.customerid = s.customerid
              WHERE s.saledate >= :f AND s.saledate < :t" . $extra . '
              ORDER BY s.saledate ASC, s.fgsaleid ASC' . $limit,
            $params
        )->fetchAll();

        foreach ($sales as $r) {
            $docs[] = [
                'sort'     => (string)$r['saledate'],
                'rank'     => 1,
                'id'       => (int)$r['fgsaleid'],
                'docno'    => 'FG-' . (int)$r['fgsaleid'],
                'source'   => DT_SRC_FG,
                'date'     => (string)$r['saledate'],
                'customer' => (string)$r['customername'],
                'note'     => (string)($r['note'] ?? ''),
                'raw'      => [
                    'total'    => (string)$r['totalamount'],
                    'discount' => (string)$r['discountamount'],
                    'vat'      => (string)$r['vatamount'],
                    'paid'     => (string)$r['paidamount'],
                    'returned' => '0',
                    'refunded' => '0',
                    'deposit'  => '0',
                ],
            ];
        }
    }

    if (count($docs) > DT_MAX_ROWS) {
        throw new DtFail('Too many rows. Please choose a shorter date range or select a single customer.');
    }

    // Date, then invoices before finished goods sales, then id.
    usort($docs, static fn (array $a, array $b): int => [$a['sort'], $a['rank'], $a['id']] <=> [$b['sort'], $b['rank'], $b['id']]);

    $keys = ['total', 'discount', 'vat', 'returned', 'net', 'paid', 'refunded', 'deposit', 'balance'];
    $tot  = array_fill_keys($keys, 0);
    $sum  = []; // per source: count, total, net, paid, balance
    $rows = [];

    foreach ($docs as $d) {
        $m = dt_sale_figures($d['raw']);

        if ($statusRaw !== '' && $m['status'] !== $statusRaw) {
            continue;
        }

        $customer = $d['customer'];
        $w        = dt_parse_walkin_note($customer, $d['note']);
        if ($w['is']) {
            $customer = BF_WALKIN_NAME . ($w['name'] !== '' ? ' (' . $w['name'] . ')' : '');
        }

        $time = strtotime($d['date']);

        foreach ($keys as $k) {
            $tot[$k] += $m[$k];
        }
        $s = $d['source'];
        $sum[$s] ??= ['count' => 0, 'total' => 0, 'net' => 0, 'paid' => 0, 'balance' => 0];
        $sum[$s]['count']++;
        $sum[$s]['total']   += $m['total'];
        $sum[$s]['net']     += $m['net'];
        $sum[$s]['paid']    += $m['paid'];
        $sum[$s]['balance'] += $m['balance'];

        $rows[] = [
            'docno'    => $d['docno'],
            'source'   => $s,
            'date'     => $time !== false ? date('M d, Y', $time) : '-',
            'customer' => $customer,
            'discount' => dt_signed_decimal($m['discount']),
            'vat'      => dt_signed_decimal($m['vat']),
            'total'    => dt_signed_decimal($m['total']),
            'returned' => dt_signed_decimal($m['returned']),
            'net'      => dt_signed_decimal($m['net']),
            'paid'     => dt_signed_decimal($m['paid']),
            'refunded' => dt_signed_decimal($m['refunded']),
            'deposit'  => dt_signed_decimal($m['deposit']),
            'balance'  => dt_signed_decimal($m['balance']),
            'status'   => $m['status'],
        ];
    }

    // Summary: the three sources always, Mixed and Other only when they have documents.
    $summary = [];
    foreach ([DT_SRC_LIVESTOCK, DT_SRC_PRODUCTS, DT_SRC_MIXED, DT_SRC_OTHER, DT_SRC_FG] as $s) {
        $isMain = in_array($s, DT_SOURCES, true);
        if (!isset($sum[$s]) && !$isMain) {
            continue;
        }
        $x         = $sum[$s] ?? ['count' => 0, 'total' => 0, 'net' => 0, 'paid' => 0, 'balance' => 0];
        $summary[] = [
            'source'  => $s,
            'count'   => $x['count'],
            'total'   => dt_signed_decimal($x['total']),
            'net'     => dt_signed_decimal($x['net']),
            'paid'    => dt_signed_decimal($x['paid']),
            'balance' => dt_signed_decimal($x['balance']),
        ];
    }

    $totals = [];
    foreach ($keys as $k) {
        $totals[$k] = dt_signed_decimal($tot[$k]);
    }

    return [
        'success' => true,
        'from'    => $from->format('M d, Y'),
        'to'      => $to->format('M d, Y'),
        'rows'    => $rows,
        'totals'  => $totals,
        'summary' => $summary,
        'filters' => ['customer' => $labelCustomer, 'status' => $labelStatus, 'source' => $labelSource],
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
        dt_log_error('[salesreport ' . $action . '] ' . dt_describe_throwable($e));
        dt_json(dt_fail('Server error. Please try again.'), 500);
    } catch (Throwable $e) {
        dt_log_error('[salesreport ' . $action . '] ' . dt_describe_throwable($e));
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
 * Stylesheet additions for this page (report block, summary, export bar, print rules).
 *
 * @return string CSS rules.
 */
function dt_report_css(): string
{
    return <<<'CSS'
/* ===== Sales report (scoped to #dprint) ===== */
#dprint { overflow-x: auto; text-align: left; font-size: 13px; line-height: 1.35; color: var(--muted); }
#dprint .rp-wrap { min-width: 1150px; }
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

/* Main table: 15 columns, widths add up to 100% */
#dprint table.rp-main th:nth-child(1)  { width: 2%; }
#dprint table.rp-main th:nth-child(2)  { width: 6%; }
#dprint table.rp-main th:nth-child(3)  { width: 5.5%; }
#dprint table.rp-main th:nth-child(4)  { width: 7%; }
#dprint table.rp-main th:nth-child(5)  { width: 14%; }
#dprint table.rp-main th:nth-child(6)  { width: 5.5%; }
#dprint table.rp-main th:nth-child(7)  { width: 5.5%; }
#dprint table.rp-main th:nth-child(8)  { width: 7.5%; }
#dprint table.rp-main th:nth-child(9)  { width: 6.5%; }
#dprint table.rp-main th:nth-child(10) { width: 7.5%; }
#dprint table.rp-main th:nth-child(11) { width: 7.5%; }
#dprint table.rp-main th:nth-child(12) { width: 6.5%; }
#dprint table.rp-main th:nth-child(13) { width: 6.5%; }
#dprint table.rp-main th:nth-child(14) { width: 7.5%; }
#dprint table.rp-main th:nth-child(15) { width: 5%; }
#dprint table.rp-main th:nth-child(n+6):nth-child(-n+14), #dprint table.rp-main td.rp-num { text-align: right; }

/* Summary per source */
#dprint table.rp-sum { width: 62%; margin-top: 8px; }
#dprint table.rp-sum th:first-child { width: 28%; }
#dprint table.rp-sum th:nth-child(n+2), #dprint table.rp-sum td:nth-child(n+2) { text-align: right; }
#dprint .rp-sumtitle { margin-top: 8px; font-weight: 600; color: var(--heading); }

#dprint .rp-owe { color: var(--danger); font-weight: 600; }
#dprint .rp-credit { color: var(--brand-accent-dark); font-weight: 600; }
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
    #dprint table.rp-table th, #dprint table.rp-table td { padding: 2px 3px; }
    #dprint .rp-title { font-size: 16px; }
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
                            <a href="<?= dt_e($subPage) ?>"<?= ($isReports && $subPage === 'salesreport.php') ? ' class="active" aria-current="page"' : '' ?>><span><?= dt_e($subLabel) ?></span></a>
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
 * @param list<array{id:int,label:string}> $customers Customers that have at least one invoice or finished goods sale.
 *
 * @return void
 */
function dt_view_report(string $from, string $to, array $customers): void
{
    ?>
        <div class="row">
          <div class="col-12 mb-4">
            <div class="card" id="filterCard">
              <div class="card-body">
                <div class="card-head">
                  <h2 class="header-title">Sales Report</h2>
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
                      <label for="CustomerId">Customer</label>
                      <select class="form-control" id="CustomerId" name="CustomerId">
                        <option value=""></option>
<?php foreach ($customers as $c): ?>
                        <option value="<?= (int)$c['id'] ?>"><?= dt_e($c['label']) ?></option>
<?php endforeach; ?>
                      </select>
                      <div class="invalid-feedback" id="CustomerIdFb">The selected customer does not exist.</div>
                    </div>
                  </div>
                  <div class="form-row">
                    <div class="form-group col-12 col-md-3">
                      <label for="Source">Source</label>
                      <select class="form-control" id="Source" name="Source">
                        <option value="">All</option>
<?php foreach (DT_SOURCES as $src): ?>
                        <option value="<?= dt_e($src) ?>"><?= dt_e($src) ?></option>
<?php endforeach; ?>
                      </select>
                      <div class="invalid-feedback" id="SourceFb">Select a valid source.</div>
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

dt_security_headers();

dt_require_login();
dt_require_permission(8, 1); // Reports > Sales Report, for the page and for the report action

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
    $pdo       = dt_pdo();
    $customers = [];
    foreach (dt_q(
        $pdo,
        'SELECT c.customerid, c.name, c.companycontact AS primarycontact FROM customers c
          WHERE EXISTS (SELECT 1 FROM invoices i WHERE i.customerid = c.customerid)
             OR EXISTS (SELECT 1 FROM fgsales s WHERE s.customerid = c.customerid)
          ORDER BY c.name ASC, c.customerid ASC'
    )->fetchAll() as $row) {
        $customers[] = [
            'id'    => (int)$row['customerid'],
            'label' => dt_customer_label((string)$row['name'], (string)($row['primarycontact'] ?? ''), (int)$row['customerid']),
        ];
    }
} catch (Throwable $e) {
    dt_log_error('[salesreport view] ' . dt_describe_throwable($e));
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Something went wrong</title></head><body><p>Something went wrong. Please try again.</p></body></html>';
    exit;
}

/**
 * Sidebar: key, label, icon, page, submenu links (label, page). Same menu as pages/farms.php and pages/products.php.
 */
if (!function_exists('dt_filter_navigation')) {
    /**
     * Keep only the sidebar entries the signed-in user may open (a group stays when one submenu link is allowed).
     *
     * @param list<array<string,mixed>> $menu Sidebar definition.
     *
     * @return list<array<string,mixed>> Allowed entries.
     */
    function dt_filter_navigation(array $menu): array
    {
        $allowed = [];
        foreach ($menu as $item) {
            if ($item['subs'] === []) {
                if (dt_has_permission((int)$item['menu'], (int)$item['submenu'])) {
                    $allowed[] = $item;
                }
                continue;
            }
            $subs = array_values(array_filter(
                $item['subs'],
                static fn (array $sub): bool => dt_has_permission((int)$item['menu'], (int)$sub['submenu'])
            ));
            if ($subs !== []) {
                $item['subs'] = $subs;
                $allowed[]    = $item;
            }
        }

        return $allowed;
    }
}

/** Same menu and permission ids as pages/farms.php and pages/products.php (ids marked CHECK are not in the .sql: confirm them against farms.php). */
$allNavigation = [
    ['key' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'home',      'menu' => 1,  'submenu' => 1, 'page' => 'dashboard.php', 'subs' => []],
    ['key' => 'livestock', 'label' => 'Livestock', 'icon' => 'livestock', 'menu' => 3,  'submenu' => 1, 'page' => 'livestock.php', 'subs' => []],
    ['key' => 'farms',     'label' => 'Farms',     'icon' => 'farms',     'menu' => 13, 'submenu' => 1, 'page' => 'farms.php',     'subs' => []],
    ['key' => 'products',  'label' => 'Products',  'icon' => 'products',  'menu' => 4,  'submenu' => 1, 'page' => 'products.php',  'subs' => []],
    ['key' => 'people', 'label' => 'People', 'icon' => 'people', 'menu' => 6, 'submenu' => 1, 'page' => 'customers.php', 'subs' => [
        ['label' => 'Customers',    'page' => 'customers.php',    'submenu' => 1],
        ['label' => 'Suppliers',    'page' => 'suppliers.php',    'submenu' => 2],
        ['label' => 'Shareholders', 'page' => 'shareholders.php', 'submenu' => 3],
        ['label' => 'Employees',    'page' => 'employees.php',    'submenu' => 4],
        ['label' => 'Lenders',      'page' => 'lenders.php',      'submenu' => 5],
        ['label' => 'Investees',    'page' => 'investees.php',    'submenu' => 6],  // CHECK submenu id
    ]],
    ['key' => 'workspace', 'label' => 'Workspace', 'icon' => 'workspace', 'menu' => 14, 'submenu' => 1, 'page' => 'workspace.php', 'subs' => []],
    /* OLD Workspace submenu (not used)
        ['label' => 'Tasks',     'page' => 'tasks.php',     'submenu' => 1],        // CHECK page names (menu 14 has submenus 1 and 2 in `permissions`)
        ['label' => 'Documents', 'page' => 'documents.php', 'submenu' => 2],
    ]],
    */
    ['key' => 'accounting', 'label' => 'Accounting', 'icon' => 'accounting', 'menu' => 7, 'submenu' => 1, 'page' => 'chartofaccounts.php', 'subs' => [
        ['label' => 'Chart of Accounts', 'page' => 'chartofaccounts.php', 'submenu' => 1],
        ['label' => 'Receipts',          'page' => 'receipts.php',        'submenu' => 2],
        ['label' => 'Customer Deposit',  'page' => 'customerdeposit.php', 'submenu' => 9],
        ['label' => 'Payments',          'page' => 'payments.php',        'submenu' => 3],
        ['label' => 'Expenses',          'page' => 'expenses.php',        'submenu' => 4],
        ['label' => 'Account Transfer',  'page' => 'accounttransfer.php', 'submenu' => 5],
        ['label' => "Owner's Equity",    'page' => 'equity.php',          'submenu' => 6],
        ['label' => 'Payrolls',          'page' => 'payrolls.php',        'submenu' => 7],
        ['label' => 'Assets',            'page' => 'assets.php',          'submenu' => 8],
        // Investments is listed after General Journal
        ['label' => 'General Journal',   'page' => 'generaljournal.php',  'submenu' => 10],
        ['label' => 'Investments',       'page' => 'investments.php',     'submenu' => 11],
    ]],
    ['key' => 'reports', 'label' => 'Reports', 'icon' => 'reports', 'menu' => 8, 'submenu' => 1, 'page' => 'salesreport.php', 'subs' => [
        ['label' => 'Sales Report',       'page' => 'salesreport.php',           'submenu' => 1],
        ['label' => 'Purchase Report',    'page' => 'purchasesreport.php',       'submenu' => 2],
        ['label' => 'Products Report',    'page' => 'productsreport.php',        'submenu' => 23],
        ['label' => 'Livestock',          'page' => 'livestockreport.php',       'submenu' => 3],
        ['label' => 'Customers',          'page' => 'customersreport.php',       'submenu' => 4],
        ['label' => 'Suppliers',          'page' => 'suppliersreport.php',       'submenu' => 5],
        ['label' => 'Employees',          'page' => 'employeesreport.php',       'submenu' => 6],
        ['label' => 'Shareholders',       'page' => 'shareholdersreport.php',    'submenu' => 7],
        ['label' => 'Users',              'page' => 'usersreport.php',           'submenu' => 8],
        ['label' => 'Chart of Accounts',  'page' => 'chartofaccountsreport.php', 'submenu' => 9],
        ['label' => 'Receipts',           'page' => 'receiptsreport.php',        'submenu' => 10],
        ['label' => 'Deposit Report',     'page' => 'depositreport.php',         'submenu' => 21],
        ['label' => 'Payments',           'page' => 'paymentsreport.php',        'submenu' => 11],
        ['label' => 'Cash Report',        'page' => 'cashreport.php',            'submenu' => 12],
        ['label' => 'Expenses',           'page' => 'expensesreport.php',        'submenu' => 13],
        ['label' => 'Account Transfer',   'page' => 'accounttransferreport.php', 'submenu' => 14],
        ['label' => 'Payrolls',           'page' => 'payrollsreport.php',        'submenu' => 15],
        ['label' => 'Assets',             'page' => 'assetsreport.php',          'submenu' => 16],
        ['label' => 'Investments Report', 'page' => 'investmentsreport.php',     'submenu' => 24],
        ['label' => 'Farms Report',       'page' => 'farmsreport.php',           'submenu' => 25],
        ['label' => 'Trial Balance',      'page' => 'trialbalance.php',          'submenu' => 22],
        ['label' => 'Income Statement',   'page' => 'incomestatement.php',       'submenu' => 17],
        ['label' => 'Equity Statement',   'page' => 'equitystatement.php',       'submenu' => 18],
        ['label' => 'Balance Sheet',      'page' => 'balancesheet.php',          'submenu' => 19],
        ['label' => 'Cash Flow',          'page' => 'cashflow.php',              'submenu' => 20],
        // Investments Report is listed above Trial Balance
        // Farms Report is listed above Trial Balance
    ]],
    ['key' => 'settings', 'label' => 'Settings', 'icon' => 'settings', 'menu' => 9, 'submenu' => 1, 'page' => 'settings.php', 'subs' => []],
];

/* Filtered, then converted to the list shape this page's sidebar loop expects: [key, label, icon, page, [[label, page], ...]]. */
$navigation = array_map(
    static fn (array $i): array => [
        $i['key'], $i['label'], $i['icon'], $i['page'],
        array_map(static fn (array $s): array => [$s['label'], $s['page']], $i['subs']),
    ],
    dt_filter_navigation($allNavigation)
);

/** @var list<array{0:string,1:string,2:string}> $userMenu label, page, icon (top-right menu) */
$userMenuAll = [
    ['Users',      'users.php',      'users'],
    ['Activities', 'activities.php', 'activities'],
];

$userMenuIds = ['users.php' => 1, 'activities.php' => 2];
$userMenu    = array_values(array_filter(
    $userMenuAll,
    static fn (array $m): bool => dt_has_permission(10, $userMenuIds[$m[1]] ?? 0)
));

$today    = date('Y-m-d');
$firstDay = date('Y-m-01');

$page = [
    'nav' => $navigation, 'userMenu' => $userMenu, 'userName' => $userName, 'initial' => $initial,
    'agencyName' => $agencyName, 'logoUrl' => $logoUrl, 'logoutUrl' => $logoutUrl,
    'csrfField' => $csrfField, 'docTitle' => 'Sales Report', 'heading' => 'Sales Report',
    'sub' => 'Review all sales of a period (livestock, products and farm finished goods): what was sold, returned, paid, refunded and paid from deposit, and what each customer still owes. Choose a date range and, if you want, one customer, source or status.',
];

/* ---------- Render ---------- */

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

dt_render_open($page);
dt_view_report($firstDay, $today, $customers);
dt_render_close();

$cfg = [
    'csrf'    => $csrf,
    'self'    => 'salesreport.php',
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
      CustomerId: ['#CustomerId', '#CustomerIdFb'],
      Source:     ['#Source',     '#SourceFb'],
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
    $('#CustomerId').select2({ theme: 'bootstrap4', width: '100%', placeholder: 'All customers', allowClear: true });
    $('#Source').select2({ theme: 'bootstrap4', width: '100%', minimumResultsForSearch: Infinity });
    $('#Status').select2({ theme: 'bootstrap4', width: '100%', minimumResultsForSearch: Infinity });
    $('#From, #To, #CustomerId, #Source, #Status').on('input change', function () {
      var id = '#' + this.id;
      $.each(FIELDS, function (key, pair) {
        if (pair[0] === id) { $(pair[0]).removeClass('is-invalid'); $(pair[1]).text(FB_DEFAULTS[key]); }
      });
    });

    /* ---------- Report (printable block) ---------- */
    // 15 columns: the money columns are indexes 5 to 13 (Discount ... Balance); Status is the last one.
    var COLS = ['#', 'Date', 'Doc No', 'Source', 'Customer', 'Discount', 'VAT', 'Total', 'Returned', 'Net Sales', 'Paid', 'Refunded', 'Deposit Used', 'Balance'];
    COLS.push('Status');
    var NCOLS = COLS.length;

    function moneyCell(s) { return '<td class="rp-num">' + esc(moneyS(s)) + '</td>'; }
    function balanceCell(s) {
      var m = toMinorSigned(s);
      var cls = m > 0n ? 'rp-owe' : (m < 0n ? 'rp-credit' : '');
      return '<td class="rp-num ' + cls + '">' + esc(minorMoney(m)) + '</td>';
    }

    function filterLine(res) {
      return 'Customer: ' + res.filters.customer + ' | Source: ' + res.filters.source + ' | Status: ' + res.filters.status;
    }
    function rangeLine(res) { return 'Print Date: ' + res.from + ' UP ' + res.to; }

    function buildReport(res) {
      var h = '<div class="rp-wrap">';

      h += '<div class="rp-head">' +
             '<div class="rp-left">' + CFG.company + '</div>' +
             '<div class="rp-right">' +
               '<div class="rp-title">Sales Report</div>' +
               '<div class="rp-dates"><b>Print Date:</b> ' + esc(res.from) + ' <b>UP</b> ' + esc(res.to) + '</div>' +
               '<div class="rp-filters"><b>Customer:</b> ' + esc(res.filters.customer) +
                 ' | <b>Source:</b> ' + esc(res.filters.source) +
                 ' | <b>Status:</b> ' + esc(res.filters.status) + '</div>' +
             '</div>' +
           '</div>';

      // Summary per source (printed with the report)
      if (res.rows.length) {
        h += '<div class="rp-sumtitle">Summary by source</div>';
        h += '<table class="rp-table rp-sum"><thead><tr><th>Source</th><th>Documents</th><th>Total</th><th>Net Sales</th><th>Paid</th><th>Balance</th></tr></thead><tbody>';
        for (var s = 0; s < res.summary.length; s++) {
          var x = res.summary[s];
          h += '<tr><td>' + esc(x.source) + '</td><td>' + esc(x.count) + '</td>' +
               moneyCell(x.total).replace(' class="rp-num"', '') + moneyCell(x.net).replace(' class="rp-num"', '') +
               moneyCell(x.paid).replace(' class="rp-num"', '') + moneyCell(x.balance).replace(' class="rp-num"', '') + '</tr>';
        }
        h += '</tbody></table>';
      }

      h += '<table class="rp-table rp-main"><thead><tr>';
      for (var c = 0; c < NCOLS; c++) { h += '<th>' + esc(COLS[c]) + '</th>'; }
      h += '</tr></thead><tbody>';

      if (!res.rows.length) {
        h += '<tr><td class="rp-empty" colspan="' + NCOLS + '">No sales found for this period.</td></tr>';
      }
      for (var i = 0; i < res.rows.length; i++) {
        var r = res.rows[i];
        h += '<tr>' +
               '<td>' + esc(i + 1) + '</td>' +
               '<td>' + esc(r.date) + '</td>' +
               '<td>' + esc(r.docno) + '</td>' +
               '<td>' + esc(r.source) + '</td>' +
               '<td>' + esc(r.customer) + '</td>' +
               moneyCell(r.discount) + moneyCell(r.vat) + moneyCell(r.total) + moneyCell(r.returned) + moneyCell(r.net) +
               moneyCell(r.paid) + moneyCell(r.refunded) + moneyCell(r.deposit) +
               balanceCell(r.balance) +
               '<td>' + esc(r.status) + '</td>' +
             '</tr>';
      }
      var t = res.totals;
      h += '<tr class="rp-total">' +
             '<td colspan="5">Total</td>' +
             moneyCell(t.discount) + moneyCell(t.vat) + moneyCell(t.total) + moneyCell(t.returned) + moneyCell(t.net) +
             moneyCell(t.paid) + moneyCell(t.refunded) + moneyCell(t.deposit) +
             balanceCell(t.balance) +
             '<td></td>' +
           '</tr>';
      h += '</tbody></table>';

      h += '<div class="rp-note">Doc No: INV = invoice (livestock and products), FG = farm finished goods sale. ' +
           'Returned, Refunded and Deposit Used are all returns, refunds and deposit usages of these invoices up to today. ' +
           'Finished goods sales have no returns, refunds or deposit usage. Net Sales = Total - Returned. Balance = Net Sales - (Paid - Refunded + Deposit Used).</div>';
      h += '</div>';
      $('#dprint').html(h);
    }

    /* ---------- Export bar (hidden #tblExport -> DataTables Buttons) ---------- */
    function buildExport(res, fromRaw, toRaw) {
      if ($.fn.DataTable.isDataTable('#tblExport')) { $('#tblExport').DataTable().destroy(); }
      $('#exportBar').empty();

      var t = '<table id="tblExport"><thead><tr>';
      for (var c = 0; c < NCOLS; c++) { t += '<th>' + esc(COLS[c]) + '</th>'; }
      t += '</tr></thead><tbody>';
      for (var i = 0; i < res.rows.length; i++) {
        var r = res.rows[i];
        t += '<tr>' +
               '<td>' + esc(i + 1) + '</td>' +
               '<td>' + esc(r.date) + '</td>' +
               '<td>' + esc(r.docno) + '</td>' +
               '<td>' + esc(r.source) + '</td>' +
               '<td>' + esc(r.customer) + '</td>' +
               '<td>' + esc(moneyS(r.discount)) + '</td>' +
               '<td>' + esc(moneyS(r.vat)) + '</td>' +
               '<td>' + esc(moneyS(r.total)) + '</td>' +
               '<td>' + esc(moneyS(r.returned)) + '</td>' +
               '<td>' + esc(moneyS(r.net)) + '</td>' +
               '<td>' + esc(moneyS(r.paid)) + '</td>' +
               '<td>' + esc(moneyS(r.refunded)) + '</td>' +
               '<td>' + esc(moneyS(r.deposit)) + '</td>' +
               '<td>' + esc(moneyS(r.balance)) + '</td>' +
               '<td>' + esc(r.status) + '</td>' +
             '</tr>';
      }
      t += '</tbody></table>';
      $('#exportHold').html(t);

      var tt = res.totals;
      var title = 'Sales Report';
      var safe = function (s) { return String(s).replace(/[\\\/:*?"<>|]/g, '').replace(/\s+/g, ' ').trim(); };
      var fname = 'Sales Report ' + fromRaw + ' to ' + toRaw +
        (res.filters.customer !== 'All customers' ? ' - ' + safe(res.filters.customer) : '') +
        (res.filters.source !== 'All' ? ' - ' + safe(res.filters.source) : '') +
        (res.filters.status !== 'All' ? ' - ' + res.filters.status : '');
      var top = rangeLine(res) + '\n' + filterLine(res);

      // Final Total row appended to the exported body: "Total" in the Customer column, totals in the nine money columns (5 to 13)
      var exportOptions = {
        customizeData: function (data) {
          var row = [], q;
          for (q = 0; q < data.header.length; q++) { row.push(''); }
          row[4]  = 'Total';
          row[5]  = moneyS(tt.discount); row[6]  = moneyS(tt.vat);      row[7]  = moneyS(tt.total);
          row[8]  = moneyS(tt.returned); row[9]  = moneyS(tt.net);      row[10] = moneyS(tt.paid);
          row[11] = moneyS(tt.refunded); row[12] = moneyS(tt.deposit);  row[13] = moneyS(tt.balance);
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
              doc.defaultStyle.fontSize = 6.5;
              doc.pageMargins = [20, 20, 20, 20];
              if (doc.styles && doc.styles.tableHeader) { doc.styles.tableHeader.fontSize = 6.5; }
              var tbl = null;
              $.each(doc.content, function (_, c) { if (c.table) { tbl = c.table; } });
              if (!tbl) { return; }
              //          #   Date Doc  Source Customer Disc VAT  Total Ret  Net  Paid Ref  Dep  Bal  Status
              tbl.widths = [14, 42, 32, 50,    '*',     38,  36,  50,   44,  50,  48,  44,  48,  50,  36];
              $.each(tbl.body, function (ri, row) {
                for (var ci = 5; ci <= 13; ci++) { if (row[ci]) { row[ci].alignment = 'right'; } }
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
        CustomerId: $('#CustomerId').val() || '',
        Source: $('#Source').val() || '',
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