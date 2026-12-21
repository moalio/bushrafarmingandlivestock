<?php

declare(strict_types=1);

/**
 * pages/paymentsreport.php
 * ---------------------------------------------------------------
 * Bushra Farming and Livestock: Payments Report (sidebar > Reports > Payments).
 *
 * Mirror of pages/payments.php. One page, one AJAX action (POST, JSON): report.
 * Filter card: From, To, Paid To (empty = all: Supplier / Customer / Lender), Name (the person of the chosen
 * type, empty = all), Paid From account (empty = all) and a Find button. The report builds itself on DOM ready
 * with the defaults (first day of the month to today) and again on Find (form submit, Enter works).
 *
 * The report is a company header and one row per payment:
 *   #, Date, Payment, Paid To, Name, Purchase, Paid From (Credit), Debit Account, Amount
 * with a Total row at the end of the table, a DataTables Buttons export bar (all rows plus the Total row)
 * and a Print button. The page is read-only: no INSERT, UPDATE or DELETE and no activity row.
 *
 * Payments = money going OUT after the purchase (rows of the payments table), exactly as in pages/payments.php:
 *   Supplier (purchaseid optional), Customer (older rows; refunds of credit balances) and Lender (loan repayments).
 * The money paid at purchase time (purchases.paidamount) is NOT part of this report; the purchases table is never read.
 * The Debit Account is the saved one (payments.debitaccountid) or, for old payments, the one read back from the
 * journal entry (the journal line with skipbalance = 0), the same rule as pages/payments.php.
 * Joins are many-to-one only, so no row is multiplied; the total is added as integer minor units (no float drift).
 *
 * REQUIRES the schema change of pages/payments.php (columns paidto, customerid, lenderid, debitaccountid).
 * While it is missing, this page tells the user to open Payments and run the shown SQL.
 *
 * LOGIN REQUIRED: dt_require_login() and dt_require_permission(8, 11) (Reports > Payments), also for the report action.
 * Single tenant: no agency id in any query.
 * ---------------------------------------------------------------
 */

if (!defined('DT_ALLOW_CDN')) {
    define('DT_ALLOW_CDN', true); // opt-in: allows the vetted CDN hosts in the CSP for this page only (before db.php sends headers)
}

require_once __DIR__ . '/../db.php';

/* ================================================================
 * 1. CONSTANTS AND CONFIG
 * ============================================================== */

/** Maximum number of payment rows one report may return. */
const DT_MAX_ROWS = 10000;

/** Who a payment can be paid to (same list as the Payments page, Customer kept for older rows). */
const DT_PARTY_TYPES = ['Supplier', 'Customer', 'Lender'];

const DT_LOGO_FILE = 'bushrofarmingandlivestocklogo.png'; // preferred logo file name
const DT_LOGO_DIRS = ['uploads', 'assets', 'images'];     // folders next to pages/ searched for the logo (in this order)

const DT_JOURNAL_SOURCE = 'payment'; // journalentries.sourcetype used by pages/payments.php

/** Company block fallbacks (used when the companyprofile table has no value; empty hides the line). */
const DT_COMPANY_ADDRESS = '';
const DT_COMPANY_PHONE   = '';

/** Business-rule failure: message is shown to the user. */
final class DtFail extends RuntimeException
{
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
        'home'        => '<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>',
        'livestock'   => '<circle cx="5" cy="10" r="2"/><circle cx="9" cy="5" r="2"/><circle cx="15" cy="5" r="2"/><circle cx="19" cy="10" r="2"/><path d="M12 11c-3 0-6 3.5-6 6.5 0 2 1.5 2.5 3 2s2-.7 3-.7 2 .7 3 .7 3-.5 3-2.5c0-3-3-6-6-6z"/>',
        'products'    => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/>',
        'people'      => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'users'       => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/>',
        'accounting'  => '<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/>',
        'reports'     => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>',
        'settings'    => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
        'activities'  => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
        'menu'        => '<line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/>',
        'logout'      => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
        'caret'       => '<polyline points="6 9 12 15 18 9"/>',
        'farms'       => '<circle cx="7" cy="16" r="4"/><circle cx="19" cy="18" r="2"/><path d="M4 13V6h5l2 4h6l3 4v2"/><path d="M10.5 18H17"/><path d="M15 10V4"/>',
        'workspace'   => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
        'investments' => '<path d="M21.21 15.89A10 10 0 1 1 8 2.83"/><path d="M22 12A10 10 0 0 0 12 2v10z"/>',
    ];

    return '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . ($paths[$name] ?? '') . '</svg>';
}

/**
 * Keep only the sidebar entries the signed-in user may open.
 * A group is kept when at least one of its submenu links is allowed.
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

/**
 * Company block of the printed report (logo, name, address, phone), every value escaped.
 * The logo is printed only when a URL is given; the address and phone lines only when not empty.
 *
 * @param string $name    Company name.
 * @param string $address Company address ('' hides the line).
 * @param string $phone   Company phone ('' hides the line).
 * @param string $logoUrl Logo URL ('' hides the image).
 *
 * @return string HTML.
 */
function dt_company_html(string $name, string $address, string $phone, string $logoUrl): string
{
    $html = '';

    if ($logoUrl !== '') {
        $html .= '<img class="rp-logo" src="' . dt_e($logoUrl) . '" alt="">';
    }

    $html .= '<div class="rp-name">' . dt_e($name) . '</div>';

    if ($address !== '') {
        $html .= '<div><b>Address :</b> ' . dt_e($address) . '</div>';
    }
    if ($phone !== '') {
        $html .= '<div><b>Tel :</b> ' . dt_e($phone) . '</div>';
    }

    return $html;
}

/* ================================================================
 * 3. DATA AND AJAX ACTION
 * ============================================================== */

/**
 * Convert a database amount text (optional sign, digits, optional dot) to signed minor units (cents). No float involved.
 *
 * @param string $raw Amount text such as "1234.50" or "-3.1".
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
    $date  = DateTime::createFromFormat('Y-m-d', $value);

    return $date !== false && $date->format('Y-m-d') === $value;
}

/**
 * Table and key column of a party type.
 *
 * @param string $type Supplier | Customer | Lender.
 *
 * @return array{0:string,1:string} [table, id column].
 */
function dt_party_table(string $type): array
{
    return match ($type) {
        'Customer' => ['customers', 'customerid'],
        'Lender'   => ['lenders', 'lenderid'],
        default    => ['suppliers', 'supplierid'],
    };
}

/**
 * Whether the payments table already has the columns of the new Payments page.
 *
 * @param PDO $pdo Connection.
 *
 * @return bool True when ready.
 */
function dt_schema_ready(PDO $pdo): bool
{
    try {
        dt_q($pdo, 'SELECT paidto, customerid, lenderid, debitaccountid FROM payments LIMIT 0');

        return true;
    } catch (PDOException $e) {
        if ($e->getCode() === '42S22') {
            return false;
        }
        throw $e;
    }
}

/**
 * Company profile for the report header: companyprofile first, the constants as fallback.
 * A missing table or column falls back to the defaults.
 *
 * @param PDO $pdo Connection.
 *
 * @return array{name:string,phone:string,address:string} Profile.
 */
function dt_company_profile(PDO $pdo): array
{
    $co = ['name' => 'Bushra Farming and Livestock', 'phone' => DT_COMPANY_PHONE, 'address' => DT_COMPANY_ADDRESS];
    try {
        $r = dt_q($pdo, 'SELECT companyname, phone, address FROM companyprofile ORDER BY companyprofileid ASC LIMIT 1')->fetch();
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
            throw $e;
        }
        dt_log_error('[paymentsreport company] ' . dt_describe_throwable($e));

        return $co;
    }
    if (is_array($r)) {
        foreach (['name' => 'companyname', 'phone' => 'phone', 'address' => 'address'] as $key => $col) {
            $v = trim((string)($r[$col] ?? ''));
            if ($v !== '') {
                $co[$key] = $v;
            }
        }
    }

    return $co;
}

/**
 * People of each type for the filter (preloaded by PHP, no AJAX): only those with at least one payment, ordered by name.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,list<array{id:int,name:string}>> People per type.
 */
function dt_parties(PDO $pdo): array
{
    $out = [];
    foreach (DT_PARTY_TYPES as $type) {
        [$table, $col] = dt_party_table($type);
        $rows = dt_q(
            $pdo,
            "SELECT t.`{$col}` AS id, t.name
               FROM `{$table}` t
              WHERE EXISTS (SELECT 1 FROM payments p WHERE p.paidto = :type AND p.`{$col}` = t.`{$col}`)
           ORDER BY t.name ASC, t.`{$col}` ASC",
            ['type' => $type]
        )->fetchAll();

        $list = [];
        foreach ($rows as $r) {
            $list[] = ['id' => (int)$r['id'], 'name' => (string)$r['name']];
        }
        $out[$type] = $list;
    }

    return $out;
}

/**
 * Paid From accounts for the filter (preloaded by PHP, no AJAX): those with at least one payment, any status
 * (an OFF account still shows its old payments), sorted naturally by code.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<int,array<string,mixed>> Rows with accountid, code and accountname.
 */
function dt_accounts(PDO $pdo): array
{
    $rows = dt_q(
        $pdo,
        'SELECT a.accountid, a.code, a.accountname
           FROM accounts a
          WHERE EXISTS (SELECT 1 FROM payments p WHERE p.accountid = a.accountid)'
    )->fetchAll();
    usort($rows, static fn (array $x, array $y): int => strnatcmp((string)$x['code'], (string)$y['code']));

    return $rows;
}

/**
 * Payments report: the payments of a date range, optionally of one type, one person and one Paid From account, and the total.
 *
 * One query: payments LEFT JOINed to suppliers, customers, lenders and accounts (many-to-one only) and to the debit
 * account (the saved one, or for old payments the journal line with skipbalance = 0), so no row is multiplied and
 * there is no N+1. Optional filters use bound parameters (each name used once). The total is the sum of integer cents.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On invalid input, an unknown person or account, or too many rows.
 */
function dt_act_report(PDO $pdo): array
{
    $fromRaw = trim((string)($_POST['DateFrom'] ?? ''));
    $toRaw   = trim((string)($_POST['DateTo'] ?? ''));
    if (!dt_valid_date($fromRaw) || !dt_valid_date($toRaw)) {
        throw new DtFail('A valid date range is required.');
    }
    if ($fromRaw > $toRaw) {
        throw new DtFail('The start date cannot be after the end date.');
    }

    // Optional filter: who the money was paid to ('' = all types).
    $type = trim((string)($_POST['PaidTo'] ?? ''));
    if ($type !== '' && !in_array($type, DT_PARTY_TYPES, true)) {
        throw new DtFail('Select a valid Paid To value.');
    }

    // Optional filter: one person of that type ('' or '0' = all).
    $partyRaw  = trim((string)($_POST['PartyId'] ?? ''));
    $partyId   = 0;
    $partyName = '';
    if ($partyRaw !== '' && $partyRaw !== '0') {
        if ($type === '') {
            throw new DtFail('Select Paid To before selecting a name.');
        }
        if (!ctype_digit($partyRaw)) {
            throw new DtFail('The selected ' . strtolower($type) . ' does not exist.');
        }
        $partyId       = (int)$partyRaw;
        [$table, $col] = dt_party_table($type);
        $found         = dt_q($pdo, "SELECT name FROM `{$table}` WHERE `{$col}` = :id", ['id' => $partyId])->fetch();
        if (!is_array($found)) {
            throw new DtFail('The selected ' . strtolower($type) . ' does not exist.');
        }
        $partyName = (string)($found['name'] ?? '');
    }

    // Optional filter: one Paid From account ('' or '0' = all accounts).
    $accRaw       = trim((string)($_POST['AccountId'] ?? ''));
    $accountId    = 0;
    $accountLabel = '';
    if ($accRaw !== '' && $accRaw !== '0') {
        if (!ctype_digit($accRaw)) {
            throw new DtFail('The selected account does not exist.');
        }
        $accountId = (int)$accRaw;
        $found     = dt_q($pdo, 'SELECT accountid, code, accountname FROM accounts WHERE accountid = :id', ['id' => $accountId])->fetch();
        if (!is_array($found)) {
            throw new DtFail('The selected account does not exist.');
        }
        $accountLabel = trim((string)($found['code'] ?? '') . ' ' . (string)($found['accountname'] ?? ''));
    }

    $sql = "SELECT p.paymentid, p.paymentdate, p.paidto, p.purchaseid, p.amount,
                   CASE p.paidto WHEN 'Customer' THEN c.name WHEN 'Lender' THEN l.name ELSE s.name END AS partyname,
                   a.code AS accountcode, a.accountname,
                   da.code AS debitcode, da.accountname AS debitaccountname
              FROM payments p
         LEFT JOIN suppliers s ON s.supplierid = p.supplierid
         LEFT JOIN customers c ON c.customerid = p.customerid
         LEFT JOIN lenders l ON l.lenderid = p.lenderid
         LEFT JOIN accounts a ON a.accountid = p.accountid
         LEFT JOIN journalentries je ON je.sourcetype = '" . DT_JOURNAL_SOURCE . "' AND je.sourceid = p.paymentid
         LEFT JOIN journallines jl ON jl.journalentryid = je.journalentryid AND jl.skipbalance = 0
         LEFT JOIN accounts da ON da.accountid = COALESCE(p.debitaccountid, jl.accountid)
             WHERE p.paymentdate >= :df AND p.paymentdate <= :dt";
    $params = ['df' => $fromRaw, 'dt' => $toRaw];
    if ($type !== '') {
        $sql .= ' AND p.paidto = :pt';
        $params['pt'] = $type;
    }
    if ($partyId > 0) {
        [, $col] = dt_party_table($type);
        $sql .= " AND p.`{$col}` = :pid";
        $params['pid'] = $partyId;
    }
    if ($accountId > 0) {
        $sql .= ' AND p.accountid = :aid';
        $params['aid'] = $accountId;
    }
    $sql .= ' ORDER BY p.paymentdate ASC, p.paymentid ASC LIMIT ' . (DT_MAX_ROWS + 1);

    $list = dt_q($pdo, $sql, $params)->fetchAll();

    if (count($list) > DT_MAX_ROWS) {
        throw new DtFail('Too many rows. Please narrow the dates or select a single person.');
    }

    // Each row amount = cents / 100; the total is the sum of the cent values.
    $rows       = [];
    $totalCents = 0;
    foreach ($list as $r) {
        $cents       = dt_sum_to_minor((string)$r['amount']);
        $totalCents += $cents;

        $rows[] = [
            'date'     => substr((string)($r['paymentdate'] ?? ''), 0, 10),
            'payment'  => (int)$r['paymentid'],
            'paidto'   => (string)($r['paidto'] ?? 'Supplier'),
            'name'     => (string)($r['partyname'] ?? ''),
            'purchase' => $r['purchaseid'] !== null ? (int)$r['purchaseid'] : null,
            'account'  => trim((string)($r['accountcode'] ?? '') . ' ' . (string)($r['accountname'] ?? '')),
            'debit'    => trim((string)($r['debitcode'] ?? '') . ' ' . (string)($r['debitaccountname'] ?? '')),
            'amount'   => round($cents / 100, 2),
        ];
    }

    $today = date('Y-m-d');
    $co    = dt_company_profile($pdo);

    return [
        'success'  => true,
        'date'     => date('M d, Y', strtotime($today)),
        'dateymd'  => $today,
        'from'     => date('M d, Y', strtotime($fromRaw)),
        'to'       => date('M d, Y', strtotime($toRaw)),
        'fromymd'  => $fromRaw,
        'toymd'    => $toRaw,
        'company'  => $co['name'],
        'paidto'   => $type,
        'party'    => $partyName,
        'account'  => $accountLabel,
        'rows'     => $rows,
        'total'    => round($totalCents / 100, 2),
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
        dt_json(dt_fail($e->getMessage()));
    } catch (PDOException $e) {
        dt_log_error('[paymentsreport ' . $action . '] ' . dt_describe_throwable($e));
        if ($e->getCode() === '42S22') {
            dt_json(dt_fail('The payments table is missing the new columns. Open Payments and run the shown SQL.'));
        }
        dt_json(dt_fail('Server error. Please try again.'), 500);
    } catch (Throwable $e) {
        dt_log_error('[paymentsreport ' . $action . '] ' . dt_describe_throwable($e));
        dt_json(dt_fail('Server error. Please try again.'), 500);
    }
}

/* ================================================================
 * 4. HTML SHELL (same look as payments.php): CSS, head, topbar, sidebar, footer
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
    --brand-accent-dark: #0f7a37;   /* text on white: AA contrast */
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
    background: #ffffff; padding: 0 12px 0 0;
    box-shadow: 0 2px 3px -2px rgba(0, 0, 0, 0.18);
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
.card-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 14px; }
.header-title { font-size: 17px; font-weight: 600; color: var(--brand-primary); }
.setup-sql { background: var(--surface); border: 1px solid var(--line); padding: 12px; font-size: 13px; white-space: pre-wrap; word-break: break-word; margin: 10px 0 0; }

/* ===== Buttons ===== */
.btn { border-radius: 0; font-size: 14px; font-weight: 500; }
.btn-sm { font-size: 13px; }
.btn-primary { background: var(--brand-primary); border-color: var(--brand-primary); color: #ffffff; }
.btn-primary:hover, .btn-primary:focus { background: var(--brand-primary-dark); border-color: var(--brand-primary-dark); color: #ffffff; box-shadow: none; }
.btn-primary:disabled { background: var(--brand-primary); border-color: var(--brand-primary); color: #ffffff; opacity: .6; }
.btn-primary:not(:disabled):not(.disabled):active { background: var(--brand-primary-dark); border-color: var(--brand-primary-dark); }
.btn-secondary { background: #545b64; border-color: #545b64; color: #ffffff; }
.btn-secondary:hover, .btn-secondary:focus { background: #3f454c; border-color: #3f454c; color: #ffffff; box-shadow: none; }
.btn:focus-visible { outline: 3px solid var(--brand-accent); outline-offset: 2px; box-shadow: none; }

/* ===== Forms ===== */
label { color: var(--heading); font-weight: 500; font-size: 14px; }
.form-control {
    padding: 6px 10px; font-size: 15px; color: var(--text); background: #ffffff;
    border: 1px solid var(--line); border-radius: 0;
}
.form-control:focus { border-color: var(--brand-accent); box-shadow: 0 0 0 2px rgba(22, 160, 74, 0.35); outline: 0; color: var(--text); }
.form-control:disabled { background: var(--surface); }

/* ===== Export buttons (DataTables Buttons) ===== */
.dt-buttons .btn { font-size: 13px; padding: 3px 10px; white-space: nowrap; }

/* ===== Select2 ===== */
.select2-container { width: 100% !important; }
.select2-container--bootstrap4 .select2-selection { border-radius: 0; border: 1px solid var(--line); min-height: 38px; background: #ffffff; }
.select2-container--bootstrap4 .select2-selection--single { height: 38px !important; }
.select2-container--bootstrap4 .select2-selection--single .select2-selection__rendered { line-height: 36px; color: var(--text); font-size: 15px; }
.select2-container--bootstrap4 .select2-selection--single .select2-selection__placeholder { color: var(--muted); }
.select2-container--bootstrap4 .select2-selection--single .select2-selection__arrow { height: 36px; }
.select2-container--bootstrap4 .select2-selection--single .select2-selection__clear { color: var(--muted); }
.select2-container--bootstrap4.select2-container--disabled .select2-selection { background: var(--surface); }
.select2-container--bootstrap4.select2-container--focus .select2-selection,
.select2-container--bootstrap4.select2-container--open .select2-selection { border-color: var(--brand-accent); box-shadow: 0 0 0 2px rgba(22, 160, 74, 0.35); }
.select2-container--bootstrap4 .select2-dropdown { border-radius: 0; border-color: var(--brand-accent); font-size: 14px; }
.select2-container--bootstrap4 .select2-results__option--highlighted[aria-selected] { background: var(--brand-primary); color: #ffffff; }
.select2-container--bootstrap4 .select2-results__option[aria-selected=true] { background: var(--surface); color: var(--heading); }
.select2-container--bootstrap4 .select2-search--dropdown .select2-search__field { border-radius: 0; border-color: var(--line); font-size: 14px; }

/* ===== Toastr ===== */
#toast-container > div { border-radius: 0; opacity: .97; box-shadow: 0 8px 24px rgba(0, 0, 0, 0.18); font-family: inherit; font-size: 14px; }
#toast-container > div:hover { box-shadow: 0 8px 24px rgba(0, 0, 0, 0.28); opacity: 1; }
.toast-error { background-color: var(--danger); }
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
/* ===== Payments report (scoped to #dprint) ===== */
#dprint { overflow-x: auto; text-align: left; font-size: 14px; line-height: 1.35; color: var(--muted); }
#dprint .rp-wrap { min-width: 960px; }

#dprint .rp-head {
    display: flex; justify-content: space-between; align-items: flex-end;
    border: 1px solid var(--line); padding: 6px 10px;
}
#dprint .rp-left { text-align: left; }
#dprint .rp-logo { display: block; width: 7.5em; height: auto; margin: 0 0 4px; border: 0; }
#dprint .rp-name { font-weight: 600; color: var(--heading); }
#dprint .rp-left b { font-weight: 600; color: var(--heading); }
#dprint .rp-right { text-align: right; align-self: flex-end; padding-bottom: 2.2em; }
#dprint .rp-title { font-size: 22px; font-weight: 600; line-height: 1.3; color: var(--heading); margin: 0 0 2px; }
#dprint .rp-dates { font-size: 14px; white-space: nowrap; }
#dprint .rp-dates b { font-weight: 600; color: var(--heading); }

#dprint table.rp-table {
    width: 100%; table-layout: fixed; margin: 6px 0 0; border-collapse: collapse;
    background: transparent; color: inherit; border: 1px solid var(--line);
}
#dprint table.rp-table th,
#dprint table.rp-table td {
    padding: 4px 6px; vertical-align: middle; border: 1px solid var(--line); text-align: left;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
#dprint table.rp-table thead th { color: var(--heading); font-weight: 600; background: var(--surface); }
#dprint table.rp-table th:nth-child(1) { width: 4%; }
#dprint table.rp-table th:nth-child(2) { width: 9%; }
#dprint table.rp-table th:nth-child(3) { width: 7%; }
#dprint table.rp-table th:nth-child(4) { width: 8%; }
#dprint table.rp-table th:nth-child(5) { width: 17%; }
#dprint table.rp-table th:nth-child(6) { width: 7%; }
#dprint table.rp-table th:nth-child(7) { width: 18%; }
#dprint table.rp-table th:nth-child(8) { width: 18%; }
#dprint table.rp-table th:nth-child(9) { width: 12%; }
#dprint table.rp-table th:nth-child(9),
#dprint table.rp-table td:nth-child(9) { text-align: right; }
#dprint table.rp-table td.rp-empty { text-align: center; }
#dprint table.rp-table tr.tot td { color: var(--heading); font-weight: 600; }

/* ===== Export bar ===== */
#exportBar { display: flex; justify-content: center; align-items: center; flex-wrap: wrap; margin-bottom: 10px; }
#exportBar .dt-buttons { display: flex; flex-wrap: wrap; justify-content: center; }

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
    #dprint { font-size: 10px; overflow: visible; width: 100%; }
    #dprint .rp-wrap { min-width: 0; }
    #dprint .rp-head { border: 0; }
    #dprint table.rp-table, #dprint table.rp-table th, #dprint table.rp-table td { border: 0; }
    #dprint table.rp-table thead th { font-weight: 700; background: transparent; }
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
  <title><?= dt_e($p['docTitle']) ?> | Bushra Farming and Livestock</title>
  <?php if ($p['logoUrl'] !== ''): ?><link rel="shortcut icon" href="<?= dt_e($p['logoUrl']) ?>"><?php endif; ?>

  <!-- CDN: Poppins, Bootstrap 4.6, Font Awesome 5 (content icons), Select2, DataTables Buttons (export), Toastr -->
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&amp;display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@ttskch/select2-bootstrap4-theme@1.5.2/dist/select2-bootstrap4.min.css">
  <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap4.min.css">
  <link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.bootstrap4.min.css">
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
                            <a href="<?= dt_e($subPage) ?>"<?= ($isReports && $subPage === 'paymentsreport.php') ? ' class="active" aria-current="page"' : '' ?>><span><?= dt_e($subLabel) ?></span></a>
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
 * Print the close of the page content and the footer (dashboard footer).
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
 * Setup card shown while the payments table still has the old structure.
 *
 * @return void
 */
function dt_view_setup(): void
{
    ?>
        <div class="row">
          <div class="col-12 mb-4">
            <div class="card">
              <div class="card-body">
                <h2 class="header-title mb-2">Database update needed</h2>
                <p class="mb-0">This report reads the new payment columns (<b>paidto</b>, <b>customerid</b>, <b>lenderid</b>, <b>debitaccountid</b>). Open <a href="payments.php"><b>Accounting &gt; Payments</b></a>, run the SQL shown there once in phpMyAdmin, then refresh this page.</p>
              </div>
            </div>
          </div>
        </div>
<?php
}

/**
 * Filter card and report card.
 *
 * @param array<int,array<string,mixed>> $accounts Rows with accountid, code and accountname.
 * @param string                         $dateFrom Default From date (Y-m-d).
 * @param string                         $dateTo   Default To date (Y-m-d).
 *
 * @return void
 */
function dt_view_payments_report(array $accounts, string $dateFrom, string $dateTo): void
{
    ?>
        <div class="row">
          <div class="col-12 mb-4">
            <div class="card" id="filterCard">
              <div class="card-body">
                <div class="card-head">
                  <h2 class="header-title">Payments Report</h2>
                </div>

                <form id="filterForm" novalidate autocomplete="off">
                  <div class="form-row align-items-end">
                    <div class="form-group col-6 col-md-2">
                      <label for="DateFrom">From</label>
                      <input type="date" class="form-control" id="DateFrom" name="DateFrom" value="<?= dt_e($dateFrom) ?>" required>
                    </div>
                    <div class="form-group col-6 col-md-2">
                      <label for="DateTo">To</label>
                      <input type="date" class="form-control" id="DateTo" name="DateTo" value="<?= dt_e($dateTo) ?>" required>
                    </div>
                    <div class="form-group col-12 col-md-2">
                      <label for="PaidTo">Paid To</label>
                      <select class="form-control" id="PaidTo" name="PaidTo">
                        <option value="">All</option>
<?php foreach (DT_PARTY_TYPES as $t): ?>
                        <option value="<?= dt_e($t) ?>"><?= dt_e($t) ?></option>
<?php endforeach; ?>
                      </select>
                    </div>
                    <div class="form-group col-12 col-md-3">
                      <label for="PartyId">Name</label>
                      <select class="form-control" id="PartyId" name="PartyId" disabled>
                        <option></option>
                      </select>
                    </div>
                    <div class="form-group col-12 col-md-3">
                      <label for="AccountId">Paid From Account</label>
                      <select class="form-control" id="AccountId" name="AccountId">
                        <option></option>
<?php foreach ($accounts as $acc): ?>
                        <option value="<?= (int)$acc['accountid'] ?>"><?= dt_e($acc['code'] . ' ' . $acc['accountname']) ?></option>
<?php endforeach; ?>
                      </select>
                    </div>
                  </div>
                  <div class="form-row">
                    <div class="form-group col-12 col-md-2 mb-0">
                      <button type="submit" class="btn btn-primary btn-block" id="btnFind"><i class="fas fa-search mr-1" aria-hidden="true"></i> Find</button>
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
                <div id="dprint"></div>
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
 * LOGIN REQUIRED: anonymous = redirect to login.php (POST = JSON 401);
 * no permission (Reports > Payments = menu 8, submenu 11) = 403 page (POST = JSON 403).
 * It covers the page (including the lists rendered on GET) and the report action.
 * ============================================================== */

dt_security_headers();

dt_require_login();
dt_require_permission(8, 11);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'POST') {
    dt_handle_post(); // never returns
}

if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD, POST');
    dt_json(dt_fail('Method not allowed.'), 405);
}

/* ---------- GET: collect everything the page needs, then release the session ---------- */

$ready    = false;
$parties  = ['Supplier' => [], 'Customer' => [], 'Lender' => []];
$accounts = [];
$company  = ['name' => 'Bushra Farming and Livestock', 'phone' => DT_COMPANY_PHONE, 'address' => DT_COMPANY_ADDRESS];
try {
    $pdo   = dt_pdo();
    $ready = dt_schema_ready($pdo);
    if ($ready) {
        $parties  = dt_parties($pdo);
        $accounts = dt_accounts($pdo);
    }
    $company = dt_company_profile($pdo);
} catch (Throwable $e) {
    dt_log_error('[paymentsreport view] ' . dt_describe_throwable($e));
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Server error. Please try again.';
    exit;
}

$dateFrom = date('Y-m-01'); // default range: first day of the month to today
$dateTo   = date('Y-m-d');

$csrf        = dt_csrf_token();
$csrfField   = dt_csrf_field();
$userName    = trim((string)($_SESSION['name'] ?? ''));
$userName    = $userName !== '' ? $userName : (string)($_SESSION['username'] ?? 'User');
$initial     = mb_strtoupper(mb_substr($userName, 0, 1)) ?: 'U';
$agencyName  = 'Bushra Farming and Livestock';
$logoutUrl   = '../index.php';
$logoUrl     = dt_find_logo(DT_LOGO_FILE);
$companyHtml = dt_company_html($company['name'], $company['address'], $company['phone'], $logoUrl);

/**
 * Sidebar (same definition and permission ids as pages/payments.php).
 * ALL pages live flat in pages/, so every link is just a file name.
 *
 * @var list<array<string,mixed>> $allNavigation
 */
$allNavigation = [
    ['key' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'home',      'menu' => 1, 'submenu' => 1, 'page' => 'dashboard.php', 'subs' => []],
    ['key' => 'livestock', 'label' => 'Livestock', 'icon' => 'livestock', 'menu' => 3, 'submenu' => 1, 'page' => 'livestock.php', 'subs' => []],
    ['key' => 'farms',     'label' => 'Farms',     'icon' => 'farms',     'menu' => 13, 'submenu' => 1, 'page' => 'farms.php',    'subs' => []],
    ['key' => 'products',  'label' => 'Products',  'icon' => 'products',  'menu' => 4, 'submenu' => 1, 'page' => 'products.php',  'subs' => []],
    ['key' => 'people', 'label' => 'People', 'icon' => 'people', 'menu' => 6, 'submenu' => 1, 'page' => 'customers.php', 'subs' => [
        ['label' => 'Customers',    'page' => 'customers.php',    'submenu' => 1],
        ['label' => 'Suppliers',    'page' => 'suppliers.php',    'submenu' => 2],
        ['label' => 'Shareholders', 'page' => 'shareholders.php', 'submenu' => 3],
        ['label' => 'Employees',    'page' => 'employees.php',    'submenu' => 4],
        ['label' => 'Lenders',      'page' => 'lenders.php',      'submenu' => 5],
        ['label' => 'Investees',    'page' => 'investees.php',    'submenu' => 6],
    ]],
    ['key' => 'workspace', 'label' => 'Workspace', 'icon' => 'workspace', 'menu' => 14, 'submenu' => 1, 'page' => 'workspace.php', 'subs' => []],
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

/** @var list<array{0:string,1:string,2:string,3:int,4:int}> $allUserMenu label, page, icon, menu id, submenu id (top-right menu) */
$allUserMenu = [
    ['Users',      'users.php',      'users',      10, 1],
    ['Activities', 'activities.php', 'activities', 10, 2],
];
$userMenu = array_values(array_map(
    static fn (array $m): array => [$m[0], $m[1], $m[2]],
    array_filter(
        $allUserMenu,
        static fn (array $m): bool => dt_has_permission($m[3], $m[4])
    )
));

// Everything that needs the session has been read: release the session lock before rendering.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$page = [
    'nav' => $navigation, 'userMenu' => $userMenu, 'userName' => $userName, 'initial' => $initial,
    'agencyName' => $agencyName, 'logoUrl' => $logoUrl, 'logoutUrl' => $logoutUrl,
    'csrfField' => $csrfField, 'docTitle' => 'Payments Report', 'heading' => 'Payments Report',
    'sub' => 'Review the money paid to suppliers, lenders and customers after the purchase, by date, person and paying account.',
];

/* ---------- Render ---------- */

dt_render_open($page);
if (!$ready) {
    dt_view_setup();
    dt_render_close();
    echo "</body>\n</html>";
    exit;
}
dt_view_payments_report($accounts, $dateFrom, $dateTo);
dt_render_close();

$cfg       = ['csrf' => $csrf, 'self' => 'paymentsreport.php', 'company' => $companyHtml, 'parties' => $parties];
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
<script nonce="<?= $n ?>" src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
<!-- CDN: DataTables + Buttons (export bar; Print uses window.print()) -->
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap4.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.bootstrap4.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.html5.min.js"></script>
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
            // In the narrow (icon only) sidebar, first widen it.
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
    var PARTIES = CFG.parties;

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

    // POST helper: always sends CSRF, expects JSON. A 401 means the session ended: go back to the login page.
    function api(data) {
      data.csrf_token = CSRF;
      return $.ajax({ url: URL_SELF, type: 'POST', data: data, dataType: 'json' })
        .fail(function (xhr) {
          if (xhr && xhr.status === 401) { window.location.href = '../login.php'; return; }
          var msg = (xhr.responseJSON && xhr.responseJSON.message) || 'Request failed. Please try again.';
          toastr.error(msg);
        });
    }
</script>

<!-- ===================== Page JavaScript ===================== -->
<script nonce="<?= $n ?>">
    var reqSeq = 0;
    var COLS = 9;
    var HEADERS = '<th>#</th><th>Date</th><th>Payment</th><th>Paid To</th><th>Name</th><th>Purchase</th><th>Paid From (Credit)</th><th>Debit Account</th><th>Amount</th>';

    /* ---------- Helpers ---------- */
    // "$1,200.00", "-$25.00" (never "-$0.00")
    function money(n) {
      n = Number(n) || 0;
      var s = Math.abs(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      return ((n < 0 && Number(s.replace(/,/g, '')) !== 0) ? '-$' : '$') + s;
    }

    // One data row of the report and of the export table (same 9 columns)
    function rowCells(r, i) {
      return '<td>' + (i + 1) + '</td>' +
             '<td>' + esc(r.date) + '</td>' +
             '<td>' + esc('#' + r.payment) + '</td>' +
             '<td>' + esc(r.paidto) + '</td>' +
             '<td>' + esc(r.name) + '</td>' +
             '<td>' + (r.purchase ? esc('#' + r.purchase) : '-') + '</td>' +
             '<td>' + esc(r.account) + '</td>' +
             '<td>' + (r.debit ? esc(r.debit) : '-') + '</td>' +
             '<td>' + esc(money(r.amount)) + '</td>';
    }

    // Cells of the Total row: "Total" in Name, the total in Amount
    function totalCells(total) {
      return '<td></td><td></td><td></td><td></td>' +
             '<td>Total</td>' +
             '<td></td><td></td><td></td>' +
             '<td>' + esc(money(total)) + '</td>';
    }

    /* ---------- Selects ---------- */
    $('#AccountId').select2({
      theme: 'bootstrap4',
      width: '100%',
      placeholder: 'All accounts',
      allowClear: true,
      minimumResultsForSearch: 0
    });

    $('#PartyId').select2({
      theme: 'bootstrap4',
      width: '100%',
      placeholder: 'Select Paid To first',
      allowClear: true,
      minimumResultsForSearch: 0
    });

    // The Name list follows Paid To (people with at least one payment of that type); "All" disables it.
    function fillParties() {
      var type = $('#PaidTo').val();
      var $p   = $('#PartyId');
      $p.empty().append('<option></option>');
      if (!type) {
        $p.prop('disabled', true).val(null).trigger('change');
        $p.data('select2').selection.$selection.find('.select2-selection__placeholder').text('Select Paid To first');
        return;
      }
      $.each(PARTIES[type] || [], function (i, r) { $p.append($('<option>').val(String(r.id)).text(r.name)); });
      $p.prop('disabled', false).val(null).trigger('change');
      $p.select2('destroy').select2({
        theme: 'bootstrap4', width: '100%', placeholder: 'All ' + type.toLowerCase() + 's', allowClear: true, minimumResultsForSearch: 0
      });
    }

    $('#PaidTo').on('change', function () {
      var type = $(this).val();
      var $p   = $('#PartyId');
      $p.select2('destroy');
      $p.empty().append('<option></option>');
      if (type) {
        $.each(PARTIES[type] || [], function (i, r) { $p.append($('<option>').val(String(r.id)).text(r.name)); });
      }
      $p.prop('disabled', !type).select2({
        theme: 'bootstrap4', width: '100%', allowClear: true, minimumResultsForSearch: 0,
        placeholder: type ? 'All ' + type.toLowerCase() + 's' : 'Select Paid To first'
      });
      $p.val(null).trigger('change');
    });

    /* ---------- Report (printable block) ---------- */
    function buildReport(res) {
      var h = '<div class="rp-wrap">';

      // CFG.company is escaped server side (dt_company_html)
      h += '<div class="rp-head">' +
             '<div class="rp-left">' + CFG.company + '</div>' +
             '<div class="rp-right">' +
               '<div class="rp-title">Payments Report</div>' +
               '<div class="rp-dates"><b>Print Date:</b> ' + esc(res.date) + '</div>' +
               '<div class="rp-dates"><b>From:</b> ' + esc(res.from) + ' <b>To:</b> ' + esc(res.to) + '</div>' +
               (res.paidto ? '<div class="rp-dates"><b>Paid To:</b> ' + esc(res.paidto) + (res.party ? ' - ' + esc(res.party) : '') + '</div>' : '') +
               (res.account ? '<div class="rp-dates"><b>Paid From:</b> ' + esc(res.account) + '</div>' : '') +
             '</div>' +
           '</div>';

      h += '<table class="rp-table"><thead><tr>' + HEADERS + '</tr></thead><tbody>';

      if (res.rows.length === 0) {
        h += '<tr><td colspan="' + COLS + '" class="rp-empty">No payments found.</td></tr>';
      }
      for (var i = 0; i < res.rows.length; i++) {
        h += '<tr>' + rowCells(res.rows[i], i) + '</tr>';
      }
      h += '<tr class="tot">' + totalCells(res.total) + '</tr>';
      h += '</tbody></table></div>';
      $('#dprint').html(h);
    }

    /* ---------- Export bar (hidden #tblExport -> DataTables Buttons, ALL rows + Total row) ---------- */
    function buildExport(res) {
      if ($.fn.DataTable.isDataTable('#tblExport')) { $('#tblExport').DataTable().destroy(); }
      $('#exportBar').empty();

      var t = '<table id="tblExport"><thead><tr>' + HEADERS + '</tr></thead><tbody>';
      for (var i = 0; i < res.rows.length; i++) {
        t += '<tr>' + rowCells(res.rows[i], i) + '</tr>';
      }
      t += '<tr>' + totalCells(res.total) + '</tr>';
      t += '</tbody></table>';
      $('#exportHold').html(t);

      var title = 'Payments Report';
      var fname = ('Payments Report ' + res.fromymd + ' to ' + res.toymd +
                   (res.paidto ? ' ' + res.paidto : '') + (res.party ? ' ' + res.party : '') +
                   (res.account ? ' ' + res.account : '')).replace(/[\\\/:*?"<>|]/g, '-');
      var base  = { className: 'btn btn-secondary btn-sm', title: title, filename: fname, footer: false };

      var dt = $('#tblExport').DataTable({
        paging: false, searching: false, ordering: false, info: false, autoWidth: false,
        dom: 'B',
        buttons: [
          $.extend({}, base, { extend: 'copyHtml5',  text: '<i class="fas fa-copy" aria-hidden="true"></i> Copy', title: '' }),
          $.extend({}, base, { extend: 'csvHtml5',   text: '<i class="fas fa-file-csv" aria-hidden="true"></i> CSV' }),
          $.extend({}, base, { extend: 'excelHtml5', text: '<i class="fas fa-file-excel" aria-hidden="true"></i> Excel' }),
          $.extend({}, base, {
            extend: 'pdfHtml5', text: '<i class="fas fa-file-pdf" aria-hidden="true"></i> PDF',
            orientation: 'landscape', pageSize: 'A4',
            messageTop: res.company + ' | Print Date: ' + res.date + ' | From: ' + res.from + ' To: ' + res.to +
                        (res.paidto ? ' | Paid To: ' + res.paidto + (res.party ? ' - ' + res.party : '') : '') +
                        (res.account ? ' | Paid From: ' + res.account : ''),
            customize: function (doc) {
              doc.defaultStyle.fontSize = 9;
              if (doc.styles && doc.styles.tableHeader) { doc.styles.tableHeader.fontSize = 9; }
              var tbl = null;
              $.each(doc.content, function (_, c) { if (c.table) { tbl = c.table; } });
              if (!tbl) { return; }
              tbl.widths = [22, 52, 44, 50, '*', 44, 110, 110, 62];
              $.each(tbl.body, function (_, row) {
                if (row[8]) { row[8].alignment = 'right'; } // Amount column: header, rows and Total row
              });
            }
          }),
          {
            className: 'btn btn-secondary btn-sm',
            text: '<i class="fas fa-print" aria-hidden="true"></i> Print',
            action: function () { window.print(); }
          }
        ]
      });
      dt.buttons().container().appendTo('#exportBar');
      $('#exportBar').removeClass('d-none');
      $('#prtWrap').removeClass('d-none');
    }

    /* ---------- Find (form submit, also on DOM ready with the defaults) ---------- */
    function loadReport() {
      var from = $('#DateFrom').val();
      var to   = $('#DateTo').val();

      if (!from || !to) {
        toastr.error('Both From and To dates are required.');
        $(from ? '#DateTo' : '#DateFrom').trigger('focus');
        return;
      }
      if (from > to) {
        toastr.error('From date cannot be after To date.');
        $('#DateFrom').trigger('focus');
        return;
      }

      var seq  = ++reqSeq;
      var $btn = $('#btnFind').prop('disabled', true)
        .html('<span class="spinner-border spinner-border-sm mr-1" role="status" aria-hidden="true"></span> Find');

      api({
        action: 'report',
        DateFrom: from,
        DateTo: to,
        PaidTo: $('#PaidTo').val() || '',
        PartyId: $('#PartyId').val() || '',
        AccountId: $('#AccountId').val() || ''
      }).done(function (res) {
        if (seq !== reqSeq) { return; } // a newer request is running
        if (res.success) {
          buildReport(res);
          buildExport(res);
        } else {
          toastr.error(res.message);
        }
      }).always(function () {
        if (seq === reqSeq) {
          $btn.prop('disabled', false).html('<i class="fas fa-search mr-1" aria-hidden="true"></i> Find');
        }
      });
    }

    $('#filterForm').on('submit', function (e) {
      e.preventDefault();
      loadReport();
    });

    $(document).ready(loadReport);

    /* ---------- Print (only #dprint is visible, see @media print) ---------- */
    $('#btnPrint').on('click', function () { window.print(); });
</script>
</body>
</html>