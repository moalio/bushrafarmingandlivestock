<?php

declare(strict_types=1);

/**
 * pages/equity.php
 * ---------------------------------------------------------------
 * Bushra Farming and Livestock: Owner's Equity (sidebar > Accounting > Owner's Equity).
 *
 * Three tabs: Capital (money the shareholders put into the business), Drawing (money they take out)
 * and Profit Sharing (profit moved from Retained Earnings to the investment account of each owner).
 * One page, nine AJAX actions (POST, JSON): list (server-side DataTable), balance, save, delete,
 * listps (server-side DataTable), getps, psbalance, saveps, deleteps.
 * Shareholders and accounts are rendered by PHP on GET.
 *
 * Capital raises the balance of an asset account, Drawing lowers it and can never take more than
 * the balance of that account.
 *
 * DOCUMENT FILE: every Capital or Drawing row may have one supporting document (PDF, JPG, JPEG or PNG, 5 MB maximum)
 * saved in uploads/equity/ and stored in equity.documentfile (relative path). Edit can replace or remove it,
 * Delete removes it from disk after the commit. SQL needed once:
 *     ALTER TABLE `equity` ADD COLUMN `documentfile` VARCHAR(255) DEFAULT NULL AFTER `description`;
 *
 * DOUBLE ENTRY (journalentries + journallines), posted in the same transaction as the row:
 *
 *   Capital (sourcetype 'ownercapital'):  Debit  cash / bank account (Assets)
 *                                         Credit Owner's Capital account (Equity)
 *   Drawing (sourcetype 'ownerdrawing'):  Debit  Owner's Drawing account (Equity)
 *                                         Credit cash / bank account (Assets)
 *   Profit sharing (sourcetype 'profitsharing', sourceid = profitsharingid):
 *                                         Debit  Retained Earnings account (Equity), ONE line for the whole distribution total
 *                                         Credit investment account of each owner (Equity), one line per owner allocation
 *
 * Capital and Drawing lines carry skipbalance = 0: pages/chartofaccounts.php does NOT count the equity table in its
 * DT_BALANCE_SOURCES, so the journal line is what moves the cash account balance there.
 * (If you ever add the equity table to DT_BALANCE_SOURCES, change the cash line to skipbalance = 1.)
 * Profit sharing lines carry skipbalance = 0 and no cash moves.
 * Edit replaces the journal entry, Delete removes it. The equity account of a row is read
 * back from its journal entry (the line whose account is of type Equity).
 *
 * Profit sharing (FIXED MONEY ALLOCATIONS, no percentages are entered):
 *   - The distribution has one total (e.g. 10,000.00). Each participating owner gets a fixed amount.
 *   - The page offers two modes: Equal (total split in whole cents, the extra cents go to the first owners of the list,
 *     so 10,000.00 among five owners = 2,000.00 each) and Manual (the user types every amount).
 *   - The server only trusts the posted amounts: every amount must be at least 0.01 and the amounts must add up
 *     EXACTLY (in cents) to the distribution total.
 *   - The total can never be more than the Retained Earnings balance (credit minus debit of its journal lines).
 *     The Retained Earnings balance comes ONLY from the journal. A company valuation (for example 50,000.00)
 *     is NOT a balance and is never used here: only profit already booked in Retained Earnings can be shared.
 *   - profitsharingdetails.sharepercent is NOT NULL in the schema, so it is kept and filled with the share of the owner
 *     in the total (derived from the amounts, information only). No SQL change is needed.
 *
 * This page writes to equity, profitsharings, profitsharingdetails, journalentries, journallines and activitylogs.
 *
 * LOGIN REQUIRED: dt_require_login() and dt_require_permission(7, 6). Single tenant: no agency id.
 * ---------------------------------------------------------------
 */

if (!defined('DT_ALLOW_CDN')) {
    define('DT_ALLOW_CDN', true); // opt-in: allows the vetted CDN hosts in the CSP for this page only
}

require_once __DIR__ . '/../db.php';

/* ================================================================
 * 1. CONSTANTS AND CONFIG
 * ============================================================== */

const DT_MAX_DESC   = 255;
const DT_MAX_AMOUNT = 1000000000;
const DT_MAX_PAGE   = 1000;
const DT_TYPES      = ['Capital', 'Drawing'];

/** journalentries.sourcetype (varchar(20)) per equity type. */
const DT_SOURCES = ['Capital' => 'ownercapital', 'Drawing' => 'ownerdrawing'];

/** journalentries.sourcetype of a profit sharing distribution. */
const DT_PS_SOURCE = 'profitsharing';

const DT_MAX_FILE_BYTES = 5 * 1024 * 1024;  // document file: 5 MB maximum
const DT_UPLOAD_REL     = 'uploads/equity'; // relative folder stored in the database (next to pages/)

/** Allowed document file types: real MIME type (finfo) => extension saved. */
const DT_FILE_TYPES = [
    'application/pdf' => 'pdf',
    'image/jpeg'      => 'jpg',
    'image/png'       => 'png',
];

const DT_LOGO_FILE = 'bushrofarmingandlivestocklogo.png'; // preferred logo file name
const DT_LOGO_DIRS = ['uploads', 'assets', 'images'];     // folders next to pages/ searched for the logo (in this order)

/** Business-rule failure: message is shown to the user (the transaction is rolled back by the caller). */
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
if (!function_exists('dt_transaction')) {
    /**
     * Run a callback inside a transaction: commit on success, roll back and rethrow on any failure.
     *
     * @param callable $fn Callback receiving the PDO connection.
     *
     * @return mixed Callback result.
     *
     * @throws Throwable Anything the callback throws (after the rollback).
     */
    function dt_transaction(callable $fn): mixed
    {
        $pdo = dt_pdo();
        $pdo->beginTransaction();
        try {
            $result = $fn($pdo);
            $pdo->commit();

            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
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
        'purchases'  => '<circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>',
        'products'   => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/>',
        'people'     => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'users'      => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/>',
        'accounting' => '<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/>',
        'reports'    => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>',
        'settings'   => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
        'activities' => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
        'sales'      => '<polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/>',
        'menu'       => '<line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/>',
        'logout'     => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
        'caret'      => '<polyline points="6 9 12 15 18 9"/>',
        'farms'       => '<circle cx="7" cy="16" r="4"/><circle cx="19" cy="18" r="2"/><path d="M4 13V6h5l2 4h6l3 4v2"/><path d="M10.5 18H17"/><path d="M15 10V4"/>',
        'workspace'   => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
    ];

    return '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . ($paths[$name] ?? '') . '</svg>';
}

/**
 * Keep only the sidebar entries the signed-in user may open.
 * A group is kept when at least one of its submenu links is allowed.
 *
 * @param list<array<string,mixed>> $menu Sidebar definition (see $allNavigation below).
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
 * Format an amount: 2 decimals, thousands separator, never "-0.00", no currency symbol.
 *
 * @param mixed $value Amount.
 *
 * @return string e.g. "1,234.50".
 */
function dt_money(mixed $value): string
{
    $value = round((float)$value, 2);
    if ($value == 0) {
        $value = 0.0;
    }

    return number_format($value, 2, '.', ',');
}

/**
 * Plain 2-decimal string for database writes.
 *
 * @param float $value Amount.
 *
 * @return string e.g. "120.75".
 */
function dt_f2(float $value): string
{
    return number_format($value, 2, '.', '');
}

/**
 * Amount (or percentage) in whole hundredths, so comparisons never use floats.
 *
 * @param mixed $value Amount.
 *
 * @return int Cents (or hundredths of a percent).
 */
function dt_cents(mixed $value): int
{
    return (int)round(((float)$value) * 100);
}

/**
 * Hundredths as a plain 2-decimal string (no thousands separator): 2500 becomes "25.00".
 *
 * @param int $hundredths Hundredths.
 *
 * @return string Text.
 */
function dt_hundredths(int $hundredths): string
{
    return number_format($hundredths / 100, 2, '.', '');
}

/* ================================================================
 * 3. SHARED BUSINESS RULES (read and validate, files, load and lock, balance, journal, log)
 * ============================================================== */

/**
 * Read and validate the posted equity fields (used by save, before the transaction).
 * The uploaded document is handled by dt_save_document_file().
 *
 * @return array{id:int,holder:int,account:int,equityacc:int,type:string,amount:float,date:string,desc:?string,removefile:bool} Clean fields (empty description becomes null).
 *
 * @throws DtFail On invalid input.
 */
function dt_read_equity_input(): array
{
    $id         = max(0, (int)($_POST['equityid'] ?? 0));
    $holder     = (int)($_POST['shareholderid'] ?? 0);
    $account    = (int)($_POST['accountid'] ?? 0);
    $equityAcc  = (int)($_POST['equityaccountid'] ?? 0);
    $type       = trim((string)($_POST['equitytype'] ?? ''));
    $rawAmount  = trim((string)($_POST['amount'] ?? ''));
    $date       = trim((string)($_POST['equitydate'] ?? ''));
    $desc       = trim((string)($_POST['description'] ?? ''));
    $removeFile = ((string)($_POST['removefile'] ?? '0')) === '1';

    if (!in_array($type, DT_TYPES, true)) {
        throw new DtFail('Invalid type.', false, 'equitytype');
    }
    if ($holder <= 0) {
        throw new DtFail('Shareholder is required.', false, 'shareholderid');
    }
    if ($account <= 0) {
        throw new DtFail('Account is required.', false, 'accountid');
    }
    if ($equityAcc <= 0) {
        throw new DtFail('Owner\'s equity account is required.', false, 'equityaccountid');
    }
    if ($equityAcc === $account) {
        throw new DtFail('The equity account must be different from the cash account.', false, 'equityaccountid');
    }
    if ($rawAmount === '' || !is_numeric($rawAmount)) {
        throw new DtFail('Amount is required.', false, 'amount');
    }
    $amount = round((float)$rawAmount, 2);
    if ($amount <= 0) {
        throw new DtFail('Amount must be greater than 0.', false, 'amount');
    }
    if ($amount >= DT_MAX_AMOUNT) {
        throw new DtFail('Amount is too large.', false, 'amount');
    }
    if (!dt_valid_date($date)) {
        throw new DtFail('A valid date is required.', false, 'equitydate');
    }
    if (mb_strlen($desc) > DT_MAX_DESC) {
        throw new DtFail('The description is too long (maximum ' . DT_MAX_DESC . ' characters).', false, 'description');
    }

    return [
        'id' => $id, 'holder' => $holder, 'account' => $account, 'equityacc' => $equityAcc, 'type' => $type,
        'amount' => $amount, 'date' => $date, 'desc' => $desc === '' ? null : $desc, 'removefile' => $removeFile,
    ];
}

/**
 * Make sure uploads/equity/ exists (mode 0755) and holds its .htaccess (no listing, no script execution).
 *
 * @return string Absolute folder path (no trailing slash).
 *
 * @throws DtFail When the folder or the .htaccess cannot be created.
 */
function dt_ensure_upload_dir(): string
{
    $dir = __DIR__ . '/../' . DT_UPLOAD_REL;

    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        dt_log_error('[equity upload] cannot create folder ' . $dir);
        throw new DtFail('The upload folder could not be created.', false, 'documentfile');
    }

    $htaccess = $dir . '/.htaccess';
    if (!is_file($htaccess)) {
        $rules = "Options -Indexes\n"
            . "<FilesMatch \"\\.(php|php[0-9]|phtml|phar|pht|phps|cgi|pl|py|sh|asp|aspx|jsp)$\">\n"
            . "    Require all denied\n"
            . "</FilesMatch>\n";
        if (file_put_contents($htaccess, $rules, LOCK_EX) === false) {
            dt_log_error('[equity upload] cannot write ' . $htaccess);
            throw new DtFail('The upload folder could not be secured.', false, 'documentfile');
        }
    }

    return $dir;
}

/**
 * Validate and save the uploaded document file (field "documentfile").
 * Checks the upload error code, is_uploaded_file, the size and the real MIME type (finfo); the extension comes from the MIME type.
 *
 * @return string|null Relative path (uploads/equity/NAME.ext), or null when no file was uploaded.
 *
 * @throws DtFail On an invalid or unsaved file.
 */
function dt_save_document_file(): ?string
{
    $file = $_FILES['documentfile'] ?? null;
    if (!is_array($file) || !isset($file['error']) || !is_int($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    $tooBig = 'The file is too large (maximum 5 MB).';
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
        throw new DtFail($tooBig, false, 'documentfile');
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new DtFail('The file could not be uploaded. Please try again.', false, 'documentfile');
    }

    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new DtFail('The file could not be uploaded. Please try again.', false, 'documentfile');
    }

    $size = filesize($tmp);
    if ($size === false || $size <= 0) {
        throw new DtFail('The file is empty.', false, 'documentfile');
    }
    if ($size > DT_MAX_FILE_BYTES) {
        throw new DtFail($tooBig, false, 'documentfile');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->file($tmp);
    if (!is_string($mime) || !isset(DT_FILE_TYPES[$mime])) {
        throw new DtFail('Only PDF, JPG, JPEG or PNG files are allowed.', false, 'documentfile');
    }

    $dir    = dt_ensure_upload_dir();
    $name   = bin2hex(random_bytes(16)) . '.' . DT_FILE_TYPES[$mime];
    $target = $dir . '/' . $name;

    if (!move_uploaded_file($tmp, $target)) {
        dt_log_error('[equity upload] move_uploaded_file failed for ' . $target);
        throw new DtFail('The file could not be saved. Please try again.', false, 'documentfile');
    }
    @chmod($target, 0644);

    return DT_UPLOAD_REL . '/' . $name;
}

/**
 * Delete a document file from disk. Only paths made by dt_save_document_file() are accepted. Failures are logged, never thrown.
 *
 * @param string|null $relative Relative path stored in the database (null or empty is ignored).
 *
 * @return void
 */
function dt_delete_document_file(?string $relative): void
{
    if ($relative === null || $relative === '') {
        return;
    }
    if (preg_match('#^' . preg_quote(DT_UPLOAD_REL, '#') . '/[a-f0-9]{32}\.(pdf|jpg|png)$#', $relative) !== 1) {
        dt_log_error('[equity upload] refused to delete unexpected path: ' . $relative);

        return;
    }

    $path = __DIR__ . '/../' . $relative;
    if (is_file($path) && !@unlink($path)) {
        dt_log_error('[equity upload] cannot delete ' . $path);
    }
}

/**
 * Name of a shareholder.
 *
 * @param PDO $pdo Connection.
 * @param int $id  Shareholder id.
 *
 * @return string|null Name, or null when the shareholder does not exist.
 */
function dt_shareholder_name(PDO $pdo, int $id): ?string
{
    $name = dt_q($pdo, 'SELECT name FROM shareholders WHERE shareholderid = :id', ['id' => $id])->fetchColumn();

    return $name === false ? null : (string)$name;
}

/**
 * Load and lock (FOR UPDATE) an equity row. Call inside a transaction.
 *
 * @param PDO $pdo      Connection.
 * @param int $equityId Equity id.
 *
 * @return array<string,mixed> Row (equityid, shareholderid, accountid, equitytype, amount, documentfile).
 *
 * @throws DtFail When not found.
 */
function dt_lock_equity(PDO $pdo, int $equityId): array
{
    $row = dt_q(
        $pdo,
        'SELECT equityid, shareholderid, accountid, equitytype, amount, documentfile FROM equity WHERE equityid = :id FOR UPDATE',
        ['id' => $equityId]
    )->fetch();
    if (!is_array($row)) {
        throw new DtFail('Record not found.');
    }

    return $row;
}

/**
 * Lock account rows FOR UPDATE, always in ascending id order. Call inside a transaction, after the header or equity row is locked.
 *
 * @param PDO       $pdo Connection.
 * @param list<int> $ids Account ids (any order, duplicates and zeros are ignored).
 *
 * @return void
 */
function dt_lock_accounts(PDO $pdo, array $ids): void
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
    sort($ids);
    foreach ($ids as $id) {
        dt_q($pdo, 'SELECT accountid FROM accounts WHERE accountid = :id FOR UPDATE', ['id' => $id])->fetchAll();
    }
}

/**
 * Check that the account is an Assets sub-account that is active, or the account the row being edited already uses.
 *
 * @param PDO $pdo        Connection.
 * @param int $accountId  Account id.
 * @param int $currentId  Account already used by the row being edited (0 for a new row).
 *
 * @return void
 *
 * @throws DtFail When the account is not valid.
 */
function dt_check_account(PDO $pdo, int $accountId, int $currentId): void
{
    $row = dt_q(
        $pdo,
        "SELECT status FROM accounts WHERE accountid = :a AND accounttype = 'Assets' AND parentaccountid IS NOT NULL",
        ['a' => $accountId]
    )->fetch();
    if (!is_array($row) || ((string)$row['status'] !== 'ON' && $accountId !== $currentId)) {
        throw new DtFail('Select a valid active account.', false, 'accountid');
    }
}

/**
 * Check that the owner's equity account exists, is ON, is of type Equity and is a posting (leaf) account.
 *
 * @param PDO $pdo       Connection.
 * @param int $accountId Account id.
 *
 * @return void
 *
 * @throws DtFail When the account is not valid.
 */
function dt_check_equity_account(PDO $pdo, int $accountId): void
{
    $row = dt_q(
        $pdo,
        'SELECT a.accounttype, a.status, (SELECT COUNT(*) FROM accounts c WHERE c.parentaccountid = a.accountid) AS kids
           FROM accounts a WHERE a.accountid = :id',
        ['id' => $accountId]
    )->fetch();
    if (!is_array($row)) {
        throw new DtFail('The selected equity account does not exist.', false, 'equityaccountid');
    }
    if (strtoupper((string)$row['status']) !== 'ON') {
        throw new DtFail('The selected equity account is OFF in the Chart of Accounts.', false, 'equityaccountid');
    }
    if ((string)$row['accounttype'] !== 'Equity') {
        throw new DtFail('The equity account must be an Equity account.', false, 'equityaccountid');
    }
    if ((int)$row['kids'] > 0) {
        throw new DtFail('The equity account is a group account. Select one of its sub-accounts.', false, 'equityaccountid');
    }
}

/**
 * Whether an account is an Assets sub-account (any status).
 *
 * @param PDO $pdo       Connection.
 * @param int $accountId Account id.
 *
 * @return bool True when it is.
 */
function dt_is_asset_account(PDO $pdo, int $accountId): bool
{
    if ($accountId <= 0) {
        return false;
    }

    return dt_q(
        $pdo,
        "SELECT accountid FROM accounts WHERE accountid = :a AND accounttype = 'Assets' AND parentaccountid IS NOT NULL",
        ['a' => $accountId]
    )->fetchColumn() !== false;
}

/**
 * Balance of an account in cents, in ONE statement (a different named placeholder for every occurrence).
 * Counts receipts, customer deposits, transfers in and capital; takes away payments, purchases paid from the account,
 * deposit refunds, sale refunds, expenses, transfers out and drawings. The equity row being edited is left out of both equity sums.
 * The balance may be negative.
 *
 * @param PDO $pdo       Connection.
 * @param int $accountId Account id.
 * @param int $exclude   Equity id left out of the equity sums (0 = none).
 *
 * @return int Balance in cents.
 */
function dt_account_balance_cents(PDO $pdo, int $accountId, int $exclude = 0): int
{
    $sql = "SELECT CAST(ROUND((
                  (SELECT COALESCE(SUM(amount), 0) FROM receipts WHERE accountid = :a1)
                + (SELECT COALESCE(SUM(amount), 0) FROM customerdeposits WHERE accountid = :a2)
                + (SELECT COALESCE(SUM(amount), 0) FROM accounttransfers WHERE toaccountid = :a3)
                + (SELECT COALESCE(SUM(amount), 0) FROM equity WHERE accountid = :a4 AND equitytype = 'Capital' AND equityid <> :x1)
                - (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE accountid = :a5)
                - (SELECT COALESCE(SUM(paidamount), 0) FROM purchases WHERE paidfromaccountid = :a6)
                - (SELECT COALESCE(SUM(amount), 0) FROM customerdepositrefunds WHERE accountid = :a7)
                - (SELECT COALESCE(SUM(amount), 0) FROM salerefunds WHERE accountid = :a8)
                - (SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE paidfromaccountid = :a9)
                - (SELECT COALESCE(SUM(amount), 0) FROM accounttransfers WHERE fromaccountid = :a10)
                - (SELECT COALESCE(SUM(amount), 0) FROM equity WHERE accountid = :a11 AND equitytype = 'Drawing' AND equityid <> :x2)
            ) * 100, 0) AS SIGNED) AS cents";

    $params = ['x1' => $exclude, 'x2' => $exclude];
    for ($i = 1; $i <= 11; $i++) {
        $params['a' . $i] = $accountId;
    }

    return (int)dt_q($pdo, $sql, $params)->fetchColumn();
}

/**
 * Remove the journal entry (and its lines) of an equity row, whatever its type was (a row can change type on edit).
 * A row saved before double entry existed has no entry: nothing is deleted and that is fine.
 * A missing journal table is logged and skipped.
 *
 * @param PDO $pdo      Connection.
 * @param int $equityId Equity id.
 *
 * @return void
 *
 * @throws PDOException On a database error other than a missing table or column.
 */
function dt_journal_delete(PDO $pdo, int $equityId): void
{
    $params = ['t1' => DT_SOURCES['Capital'], 't2' => DT_SOURCES['Drawing'], 's' => $equityId];
    try {
        dt_q(
            $pdo,
            'DELETE l FROM journallines l INNER JOIN journalentries e ON e.journalentryid = l.journalentryid
              WHERE e.sourcetype IN (:t1, :t2) AND e.sourceid = :s',
            $params
        );
        dt_q($pdo, 'DELETE FROM journalentries WHERE sourcetype IN (:t1, :t2) AND sourceid = :s', $params);
    } catch (PDOException $e) {
        if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
            dt_log_error('[equity journal delete] skipped: ' . dt_describe_throwable($e));

            return;
        }
        throw $e;
    }
}

/**
 * Post the balanced double entry of a Capital or Drawing row (inside the same transaction).
 * Capital: Debit cash, Credit equity account. Drawing: Debit equity account, Credit cash.
 * Both lines get skipbalance = 0: the Chart of Accounts does not count the equity table, so the journal moves the cash balance.
 *
 * @param PDO    $pdo         Connection.
 * @param string $type        Capital | Drawing.
 * @param int    $equityId    Equity id.
 * @param string $date        Entry date (Y-m-d).
 * @param string $description Text.
 * @param int    $cash        Cash / bank account id.
 * @param int    $equityAcc   Owner's equity account id.
 * @param string $amount      Amount as a 2-decimal string.
 *
 * @return void
 *
 * @throws DtFail When the journal tables are missing.
 */
function dt_journal_post(PDO $pdo, string $type, int $equityId, string $date, string $description, int $cash, int $equityAcc, string $amount): void
{
    $isCapital = $type === 'Capital';
    $debit     = $isCapital ? $cash : $equityAcc;
    $credit    = $isCapital ? $equityAcc : $cash;
    try {
        dt_q(
            $pdo,
            'INSERT INTO journalentries (entrydate, sourcetype, sourceid, description, totalamount) VALUES (:d, :t, :s, :x, :a)',
            ['d' => $date, 't' => DT_SOURCES[$type], 's' => $equityId, 'x' => mb_substr($description, 0, 255), 'a' => $amount]
        );
        $entryId = (int)$pdo->lastInsertId();
        $ins     = $pdo->prepare('INSERT INTO journallines (journalentryid, accountid, debit, credit, skipbalance) VALUES (:j, :a, :dr, :cr, :sk)');
        $ins->execute(['j' => $entryId, 'a' => $debit, 'dr' => $amount, 'cr' => '0.00', 'sk' => 0]);
        $ins->execute(['j' => $entryId, 'a' => $credit, 'dr' => '0.00', 'cr' => $amount, 'sk' => 0]);
    } catch (PDOException $e) {
        if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
            dt_log_error('[equity journal] ' . dt_describe_throwable($e));
            throw new DtFail('The journal tables are missing. Run the journal SQL in phpMyAdmin first. Nothing was saved.');
        }
        throw $e;
    }
}

/**
 * Activity text of an equity record: "Capital added: 1,200.00 from Ali" / "Drawing deleted: 50.00 by Ali".
 *
 * @param string $type   Capital | Drawing.
 * @param string $verb   added | updated | deleted.
 * @param mixed  $amount Amount.
 * @param string $holder Shareholder name.
 *
 * @return string Description.
 */
function dt_equity_text(string $type, string $verb, mixed $amount, string $holder): string
{
    return $type . ' ' . $verb . ': ' . dt_money($amount) . ($type === 'Capital' ? ' from ' : ' by ') . $holder;
}

/**
 * Write an activity row (call before commit) with the signed-in user (NULL when the session holds none).
 *
 * @param PDO    $pdo    Connection.
 * @param string $action Add | Update | Delete.
 * @param string $text   Description.
 *
 * @return void
 */
function dt_log_equity(PDO $pdo, string $action, string $text): void
{
    $uid = (int)($_SESSION['userid'] ?? $_SESSION['user_id'] ?? 0);
    dt_q(
        $pdo,
        'INSERT INTO activitylogs (userid, action, description, activitydate) VALUES (:u, :a, :d, NOW())',
        ['u' => $uid > 0 ? $uid : null, 'a' => $action, 'd' => mb_substr($text, 0, 255)]
    );
}

/* ---------- Profit sharing (fixed money allocations) ---------- */

/**
 * Read and validate the posted profit sharing fields (used by saveps, before the transaction).
 * Only the participating owners are posted: owners[i][shareholderid], owners[i][amount], owners[i][accountid].
 * Every owner gets a fixed amount (equal or manual is decided in the browser; the server only checks the amounts):
 * each amount is at least 0.01 and the amounts add up EXACTLY (in cents) to the distribution total.
 *
 * @return array{id:int,date:string,amount:float,retained:int,desc:?string,owners:list<array{holder:int,cents:int,account:int}>} Clean fields (cents = allocation in whole cents).
 *
 * @throws DtFail On invalid input.
 */
function dt_read_ps_input(): array
{
    $id        = max(0, (int)($_POST['profitsharingid'] ?? 0));
    $date      = trim((string)($_POST['profitsharingdate'] ?? ''));
    $rawAmount = trim((string)($_POST['totalamount'] ?? ''));
    $retained  = (int)($_POST['retainedaccountid'] ?? 0);
    $desc      = trim((string)($_POST['description'] ?? ''));
    $rawOwners = $_POST['owners'] ?? [];

    if (!dt_valid_date($date)) {
        throw new DtFail('A valid date is required.', false, 'profitsharingdate');
    }
    if ($rawAmount === '' || !is_numeric($rawAmount)) {
        throw new DtFail('Total amount is required.', false, 'totalamount');
    }
    $amount = round((float)$rawAmount, 2);
    if ($amount <= 0) {
        throw new DtFail('Total amount must be greater than 0.', false, 'totalamount');
    }
    if ($amount >= DT_MAX_AMOUNT) {
        throw new DtFail('Total amount is too large.', false, 'totalamount');
    }
    if ($retained <= 0) {
        throw new DtFail('Retained Earnings account is required.', false, 'retainedaccountid');
    }
    if (mb_strlen($desc) > DT_MAX_DESC) {
        throw new DtFail('The description is too long (maximum ' . DT_MAX_DESC . ' characters).', false, 'description');
    }
    if (!is_array($rawOwners) || $rawOwners === []) {
        throw new DtFail('Select at least one owner.', false, 'owners');
    }

    $owners     = [];
    $centsTotal = 0;
    foreach ($rawOwners as $row) {
        if (!is_array($row)) {
            throw new DtFail('Invalid owner row.', false, 'owners');
        }
        $holder = (int)($row['shareholderid'] ?? 0);
        if ($holder <= 0) {
            throw new DtFail('Invalid owner row.', false, 'owners');
        }
        if (isset($owners[$holder])) {
            throw new DtFail('An owner can appear only once in a distribution.', false, 'owners');
        }
        $rawShare = trim((string)($row['amount'] ?? ''));
        $account  = (int)($row['accountid'] ?? 0);
        if ($rawShare === '' || !is_numeric($rawShare)) {
            throw new DtFail('Enter an amount of at least 0.01 for this owner.', false, 'owneramt:' . $holder);
        }
        $cents = dt_cents($rawShare);
        if ($cents < 1 || $cents >= DT_MAX_AMOUNT * 100) {
            throw new DtFail('Enter an amount of at least 0.01 for this owner.', false, 'owneramt:' . $holder);
        }
        if ($account <= 0) {
            throw new DtFail('Select an investment account for this owner.', false, 'owneracc:' . $holder);
        }
        if ($account === $retained) {
            throw new DtFail('The Retained Earnings account must be different from every investment account.', false, 'owneracc:' . $holder);
        }
        $owners[$holder] = ['holder' => $holder, 'cents' => $cents, 'account' => $account];
        $centsTotal     += $cents;
    }
    if ($centsTotal !== dt_cents($amount)) {
        throw new DtFail(
            'The allocations total ' . dt_money($centsTotal / 100) . '. They must equal the distribution total ' . dt_money($amount) . '.',
            false,
            'owners'
        );
    }

    return [
        'id' => $id, 'date' => $date, 'amount' => $amount, 'retained' => $retained,
        'desc' => $desc === '' ? null : $desc, 'owners' => array_values($owners),
    ];
}

/**
 * Share of an owner in the distribution, in hundredths of a percent, rounded half up with integers only
 * (2,000.00 of 10,000.00 = 2000 = 20.00%). Information only: it fills profitsharingdetails.sharepercent (NOT NULL).
 *
 * @param int $cents      Allocation in cents.
 * @param int $totalCents Distribution total in cents (above 0).
 *
 * @return int Hundredths of a percent, from 0 to 10000.
 */
function dt_share_hundredths(int $cents, int $totalCents): int
{
    if ($totalCents <= 0) {
        return 0;
    }

    return max(0, min(10000, intdiv(2 * $cents * 10000 + $totalCents, 2 * $totalCents)));
}

/**
 * Load and lock (FOR UPDATE) a profit sharing header. Call inside a transaction.
 *
 * @param PDO $pdo Connection.
 * @param int $id  Profit sharing id.
 *
 * @return array<string,mixed> Row (profitsharingid, totalamount).
 *
 * @throws DtFail When not found.
 */
function dt_lock_ps(PDO $pdo, int $id): array
{
    $row = dt_q(
        $pdo,
        'SELECT profitsharingid, totalamount FROM profitsharings WHERE profitsharingid = :id FOR UPDATE',
        ['id' => $id]
    )->fetch();
    if (!is_array($row)) {
        throw new DtFail('Record not found.');
    }

    return $row;
}

/**
 * Check that an account used by a profit sharing exists, is ON, is of type Equity and is a posting (leaf) account.
 *
 * @param PDO    $pdo       Connection.
 * @param int    $accountId Account id.
 * @param string $field     Field name returned on failure.
 * @param string $label     Name of the account in the messages.
 *
 * @return void
 *
 * @throws DtFail When the account is not valid.
 */
function dt_check_ps_account(PDO $pdo, int $accountId, string $field, string $label): void
{
    $row = dt_q(
        $pdo,
        'SELECT a.accounttype, a.status, (SELECT COUNT(*) FROM accounts c WHERE c.parentaccountid = a.accountid) AS kids
           FROM accounts a WHERE a.accountid = :id',
        ['id' => $accountId]
    )->fetch();
    if (!is_array($row)) {
        throw new DtFail('The ' . $label . ' does not exist.', false, $field);
    }
    if (strtoupper((string)$row['status']) !== 'ON') {
        throw new DtFail('The ' . $label . ' is OFF in the Chart of Accounts.', false, $field);
    }
    if ((string)$row['accounttype'] !== 'Equity') {
        throw new DtFail('The ' . $label . ' must be an Equity account.', false, $field);
    }
    if ((int)$row['kids'] > 0) {
        throw new DtFail('The ' . $label . ' is a group account. Select one of its sub-accounts.', false, $field);
    }
}

/**
 * Available Retained Earnings in cents: credit minus debit of the account in journallines,
 * leaving out the journal entry of the distribution being edited. The balance may be negative.
 * This is the ONLY source of the available amount: a company valuation is never a Retained Earnings balance.
 *
 * @param PDO $pdo       Connection.
 * @param int $accountId Retained Earnings account id.
 * @param int $exclude   Profit sharing id left out (0 = none).
 *
 * @return int Balance in cents.
 *
 * @throws DtFail When the journal tables are missing.
 */
function dt_retained_balance_cents(PDO $pdo, int $accountId, int $exclude): int
{
    try {
        return (int)dt_q(
            $pdo,
            'SELECT CAST(ROUND(COALESCE(SUM(l.credit - l.debit), 0) * 100, 0) AS SIGNED)
               FROM journallines l
               JOIN journalentries e ON e.journalentryid = l.journalentryid
              WHERE l.accountid = :a AND NOT (e.sourcetype = :t AND e.sourceid = :s)',
            ['a' => $accountId, 't' => DT_PS_SOURCE, 's' => $exclude]
        )->fetchColumn();
    } catch (PDOException $e) {
        if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
            dt_log_error('[profit sharing balance] ' . dt_describe_throwable($e));
            throw new DtFail('The journal tables are missing. Run the journal SQL in phpMyAdmin first.');
        }
        throw $e;
    }
}

/**
 * Remove the journal entry (and its lines) of a profit sharing. A missing journal table is logged and skipped.
 *
 * @param PDO $pdo Connection.
 * @param int $id  Profit sharing id.
 *
 * @return void
 *
 * @throws PDOException On a database error other than a missing table or column.
 */
function dt_ps_journal_delete(PDO $pdo, int $id): void
{
    $params = ['t' => DT_PS_SOURCE, 's' => $id];
    try {
        dt_q(
            $pdo,
            'DELETE l FROM journallines l INNER JOIN journalentries e ON e.journalentryid = l.journalentryid
              WHERE e.sourcetype = :t AND e.sourceid = :s',
            $params
        );
        dt_q($pdo, 'DELETE FROM journalentries WHERE sourcetype = :t AND sourceid = :s', $params);
    } catch (PDOException $e) {
        if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
            dt_log_error('[profit sharing journal delete] skipped: ' . dt_describe_throwable($e));

            return;
        }
        throw $e;
    }
}

/**
 * Post the balanced double entry of a profit sharing (inside the same transaction).
 * ONE debit line of the distribution total on Retained Earnings, then one credit line per owner allocation on the
 * investment account of the owner (10,000.00 among five owners: Debit 10,000.00, Credit 2,000.00 x 5). All lines skipbalance = 0.
 * Total debits must equal total credits and the total of the distribution, otherwise nothing is saved.
 *
 * @param PDO                                      $pdo         Connection.
 * @param int                                      $id          Profit sharing id.
 * @param string                                   $date        Entry date (Y-m-d).
 * @param string                                   $description Text.
 * @param int                                      $retained    Retained Earnings account id.
 * @param list<array{account:int,cents:int}>       $portions    Investment account and allocation in cents of every owner.
 * @param int                                      $totalCents  Total of the distribution in cents.
 *
 * @return void
 *
 * @throws DtFail When the entry is not balanced or the journal tables are missing.
 */
function dt_ps_journal_post(PDO $pdo, int $id, string $date, string $description, int $retained, array $portions, int $totalCents): void
{
    $lines   = [['account' => $retained, 'debit' => $totalCents, 'credit' => 0]];
    $debits  = 0;
    $credits = 0;
    foreach ($portions as $p) {
        $lines[] = ['account' => $p['account'], 'debit' => 0, 'credit' => $p['cents']];
    }
    foreach ($lines as $l) {
        $debits  += $l['debit'];
        $credits += $l['credit'];
    }
    if ($debits !== $credits || $debits !== $totalCents) {
        throw new DtFail('The journal entry is not balanced. Nothing was saved.');
    }

    try {
        dt_q(
            $pdo,
            'INSERT INTO journalentries (entrydate, sourcetype, sourceid, description, totalamount) VALUES (:d, :t, :s, :x, :a)',
            ['d' => $date, 't' => DT_PS_SOURCE, 's' => $id, 'x' => mb_substr($description, 0, 255), 'a' => dt_hundredths($totalCents)]
        );
        $entryId = (int)$pdo->lastInsertId();
        $ins     = $pdo->prepare('INSERT INTO journallines (journalentryid, accountid, debit, credit, skipbalance) VALUES (:j, :a, :dr, :cr, :sk)');
        foreach ($lines as $l) {
            $ins->execute([
                'j' => $entryId, 'a' => $l['account'],
                'dr' => dt_hundredths($l['debit']), 'cr' => dt_hundredths($l['credit']), 'sk' => 0,
            ]);
        }
    } catch (PDOException $e) {
        if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
            dt_log_error('[profit sharing journal] ' . dt_describe_throwable($e));
            throw new DtFail('The journal tables are missing. Run the journal SQL in phpMyAdmin first. Nothing was saved.');
        }
        throw $e;
    }
}

/**
 * Activity text of a profit sharing: "Profit sharing #4 added: 50,000.00 to 5 owners".
 *
 * @param int    $id     Profit sharing id.
 * @param string $verb   added | updated | deleted.
 * @param mixed  $amount Total amount.
 * @param int    $owners Number of owners.
 *
 * @return string Description.
 */
function dt_ps_text(int $id, string $verb, mixed $amount, int $owners): string
{
    return 'Profit sharing #' . $id . ' ' . $verb . ': ' . dt_money($amount) . ' to ' . $owners . ($owners === 1 ? ' owner' : ' owners');
}

/* ================================================================
 * 4. AJAX ACTIONS (one small function per action)
 * ============================================================== */

/**
 * List equity rows of one type (DataTables server-side). The equity account of each row is read from its journal entry.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 */
function dt_act_list(PDO $pdo): array
{
    $type   = ((string)($_POST['type'] ?? '') === 'Drawing') ? 'Drawing' : 'Capital';
    $draw   = (int)($_POST['draw'] ?? 0);
    $start  = max(0, (int)($_POST['start'] ?? 0));
    $length = (int)($_POST['length'] ?? 10);
    if ($length !== -1) {
        $length = max(1, min(DT_MAX_PAGE, $length));
    }
    $search = '';
    if (isset($_POST['search']) && is_array($_POST['search'])) {
        $search = trim((string)($_POST['search']['value'] ?? ''));
    }

    $orderMap = [
        1 => 'e.equityid', 2 => 's.name', 3 => 'a.accountname', 4 => 'ea.accountname',
        5 => 'e.description', 6 => 'e.amount', 7 => 'e.equitydate',
    ];
    $colIdx = 1;
    $dir    = 'DESC';
    if (isset($_POST['order'][0]) && is_array($_POST['order'][0])) {
        $colIdx = (int)($_POST['order'][0]['column'] ?? 1);
        $dir    = ((string)($_POST['order'][0]['dir'] ?? '') === 'asc') ? 'ASC' : 'DESC';
    }
    $orderCol = $orderMap[$colIdx] ?? 'e.equityid';

    $from = "FROM equity e
             JOIN shareholders s ON s.shareholderid = e.shareholderid
             LEFT JOIN accounts a ON a.accountid = e.accountid
             LEFT JOIN journalentries je ON je.sourcetype = :src AND je.sourceid = e.equityid
             LEFT JOIN journallines jl ON jl.journalentryid = je.journalentryid
                  AND jl.accountid IN (SELECT accountid FROM accounts WHERE accounttype = 'Equity')
             LEFT JOIN accounts ea ON ea.accountid = jl.accountid";

    $recordsTotal = (int)dt_q($pdo, 'SELECT COUNT(*) FROM equity WHERE equitytype = :t', ['t' => $type])->fetchColumn();

    $where  = 'WHERE e.equitytype = :type';
    $params = ['type' => $type, 'src' => DT_SOURCES[$type]];
    if ($search !== '') {
        $like    = '%' . addcslashes($search, '\\%_') . '%';
        $likeNum = '%' . addcslashes(str_replace(',', '', $search), '\\%_') . '%';
        $where  .= ' AND (CAST(e.equityid AS CHAR) LIKE :s1
                      OR s.name LIKE :s2
                      OR CONCAT(COALESCE(a.code, \'\'), \' \', COALESCE(a.accountname, \'\')) LIKE :s3
                      OR e.description LIKE :s4
                      OR CAST(ROUND(e.amount, 2) AS CHAR) LIKE :s5
                      OR CAST(e.equitydate AS CHAR) LIKE :s6
                      OR CONCAT(COALESCE(ea.code, \'\'), \' \', COALESCE(ea.accountname, \'\')) LIKE :s7)';
        $params += ['s1' => $like, 's2' => $like, 's3' => $like, 's4' => $like, 's5' => $likeNum, 's6' => $like, 's7' => $like];
    }

    $recordsFiltered = (int)dt_q($pdo, "SELECT COUNT(*) {$from} {$where}", $params)->fetchColumn();

    $limit = $length > 0 ? ' LIMIT ' . $length . ' OFFSET ' . $start : '';
    $rows  = dt_q(
        $pdo,
        "SELECT e.equityid, e.shareholderid, s.name AS shareholdername, e.accountid,
                a.code AS accountcode, a.accountname, e.equitytype, e.description, e.amount, e.equitydate, e.documentfile,
                ea.accountid AS creditaccountid, ea.code AS creditcode, ea.accountname AS creditaccountname
           {$from} {$where}
       ORDER BY {$orderCol} {$dir}, e.equityid DESC" . $limit,
        $params
    )->fetchAll();

    $data = [];
    foreach ($rows as $r) {
        $data[] = [
            'equityid'        => (int)$r['equityid'],
            'shareholderid'   => (int)$r['shareholderid'],
            'shareholdername' => (string)($r['shareholdername'] ?? ''),
            'accountid'       => $r['accountid'] !== null ? (int)$r['accountid'] : null,
            'accountname'     => trim((string)($r['accountcode'] ?? '') . ' ' . (string)($r['accountname'] ?? '')),
            'creditaccountid' => $r['creditaccountid'] !== null ? (int)$r['creditaccountid'] : 0,
            'creditname'      => trim((string)($r['creditcode'] ?? '') . ' ' . (string)($r['creditaccountname'] ?? '')),
            'equitytype'      => (string)$r['equitytype'],
            'description'     => (string)($r['description'] ?? ''),
            'amount'          => round((float)$r['amount'], 2),
            'equitydate'      => substr((string)$r['equitydate'], 0, 10),
            'documentfile'    => (string)($r['documentfile'] ?? ''),
        ];
    }

    return [
        'success' => true, 'draw' => $draw, 'recordsTotal' => $recordsTotal,
        'recordsFiltered' => $recordsFiltered, 'data' => $data,
    ];
}

/**
 * Balance of an account, leaving out the equity row being edited (read-only, no locks).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload: balance is a number, or null when the account is 0 or not an Assets sub-account.
 */
function dt_act_balance(PDO $pdo): array
{
    $accountId = (int)($_POST['accountid'] ?? 0);
    $equityId  = max(0, (int)($_POST['equityid'] ?? 0));

    if (!dt_is_asset_account($pdo, $accountId)) {
        return ['success' => true, 'balance' => null];
    }

    return ['success' => true, 'balance' => dt_account_balance_cents($pdo, $accountId, $equityId) / 100];
}

/**
 * Add (id = 0) or edit an equity row with its double entry (one transaction).
 * Locks, in this order: the equity row being edited, then the account rows (ascending id), then the balance is read.
 * Edit: the old journal entry is deleted and a new one is posted.
 *
 * Document file: a new file is saved before the transaction and removed again when the transaction fails;
 * a replaced or removed old file is deleted only after the commit.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On invalid input, an invalid file or a broken rule.
 */
function dt_act_save(PDO $pdo): array
{
    $d       = dt_read_equity_input();
    $newFile = dt_save_document_file();

    try {
        $result = dt_transaction(static function (PDO $pdo) use ($d, $newFile): array {
            $currentAccount = 0;
            $oldFile        = null;
            if ($d['id'] > 0) {
                $old            = dt_lock_equity($pdo, $d['id']);
                $currentAccount = (int)$old['accountid'];
                $oldFile        = (is_string($old['documentfile'] ?? null) && $old['documentfile'] !== '') ? $old['documentfile'] : null;
            }

            dt_lock_accounts($pdo, [$d['account'], $d['equityacc']]);

            $holderName = dt_shareholder_name($pdo, $d['holder']);
            if ($holderName === null) {
                throw new DtFail('The selected shareholder does not exist.', false, 'shareholderid');
            }
            dt_check_account($pdo, $d['account'], $currentAccount);
            dt_check_equity_account($pdo, $d['equityacc']);

            if ($d['type'] === 'Drawing') {
                $balance = dt_account_balance_cents($pdo, $d['account'], $d['id']);
                if (dt_cents($d['amount']) > $balance) {
                    throw new DtFail('Amount exceeds the account balance (' . dt_money($balance / 100) . ').', false, 'amount');
                }
            }

            $fileValue = $oldFile;
            $cleanup   = null;
            if ($newFile !== null) {
                $fileValue = $newFile;
                $cleanup   = $oldFile;
            } elseif ($d['removefile']) {
                $fileValue = null;
                $cleanup   = $oldFile;
            }

            $values = [
                's' => $d['holder'],
                'a' => $d['account'],
                't' => $d['type'],
                'm' => dt_f2($d['amount']),
                'd' => $d['date'],
                'n' => $d['desc'],
                'f' => $fileValue,
            ];

            if ($d['id'] > 0) {
                dt_q(
                    $pdo,
                    'UPDATE equity
                        SET shareholderid = :s, accountid = :a, equitytype = :t, amount = :m, equitydate = :d, description = :n, documentfile = :f
                      WHERE equityid = :id',
                    $values + ['id' => $d['id']]
                );
                $rowId = $d['id'];
                dt_journal_delete($pdo, $rowId);
            } else {
                dt_q(
                    $pdo,
                    'INSERT INTO equity (shareholderid, accountid, equitytype, amount, equitydate, description, documentfile)
                     VALUES (:s, :a, :t, :m, :d, :n, :f)',
                    $values
                );
                $rowId = (int)$pdo->lastInsertId();
            }

            // Double entry. Capital: Debit cash, Credit equity. Drawing: Debit equity, Credit cash.
            dt_journal_post(
                $pdo,
                $d['type'],
                $rowId,
                $d['date'],
                $d['type'] . ' #' . $rowId . ($d['type'] === 'Capital' ? ' from ' : ' by ') . $holderName,
                $d['account'],
                $d['equityacc'],
                dt_f2($d['amount'])
            );

            if ($d['id'] > 0) {
                dt_log_equity($pdo, 'Update', dt_equity_text($d['type'], 'updated', $d['amount'], $holderName));

                return ['payload' => ['success' => true, 'message' => $d['type'] . ' updated successfully.'], 'cleanup' => $cleanup];
            }
            dt_log_equity($pdo, 'Add', dt_equity_text($d['type'], 'added', $d['amount'], $holderName));

            return ['payload' => ['success' => true, 'message' => $d['type'] . ' added successfully.'], 'cleanup' => $cleanup];
        });
    } catch (Throwable $e) {
        dt_delete_document_file($newFile); // no orphan file after a failed save
        throw $e;
    }

    dt_delete_document_file($result['cleanup']); // old file goes only after the commit

    return $result['payload'];
}

/**
 * Delete an equity row with its journal entry (one transaction). Always allowed. Its document file is deleted after the commit.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When not found.
 */
function dt_act_delete(PDO $pdo): array
{
    $equityId = max(0, (int)($_POST['equityid'] ?? 0));

    $result = dt_transaction(static function (PDO $pdo) use ($equityId): array {
        $r          = dt_lock_equity($pdo, $equityId);
        $type       = (string)$r['equitytype'];
        $holderName = dt_shareholder_name($pdo, (int)$r['shareholderid']) ?? '';
        $file       = (is_string($r['documentfile'] ?? null) && $r['documentfile'] !== '') ? $r['documentfile'] : null;

        dt_journal_delete($pdo, $equityId);
        dt_q($pdo, 'DELETE FROM equity WHERE equityid = :id', ['id' => $equityId]);
        dt_log_equity($pdo, 'Delete', dt_equity_text($type, 'deleted', $r['amount'], $holderName));

        return ['payload' => ['success' => true, 'message' => $type . ' deleted successfully.'], 'cleanup' => $file];
    });

    dt_delete_document_file($result['cleanup']); // file goes only after the commit

    return $result['payload'];
}

/**
 * List profit sharing distributions (DataTables server-side).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 */
function dt_act_listps(PDO $pdo): array
{
    $draw   = (int)($_POST['draw'] ?? 0);
    $start  = max(0, (int)($_POST['start'] ?? 0));
    $length = (int)($_POST['length'] ?? 10);
    if ($length !== -1) {
        $length = max(1, min(DT_MAX_PAGE, $length));
    }
    $search = '';
    if (isset($_POST['search']) && is_array($_POST['search'])) {
        $search = trim((string)($_POST['search']['value'] ?? ''));
    }

    $orderMap = [
        1 => 'p.profitsharingid', 2 => 'p.profitsharingdate', 3 => 'ra.accountname',
        4 => 'p.totalamount', 5 => 'p.description',
    ];
    $colIdx = 1;
    $dir    = 'DESC';
    if (isset($_POST['order'][0]) && is_array($_POST['order'][0])) {
        $colIdx = (int)($_POST['order'][0]['column'] ?? 1);
        $dir    = ((string)($_POST['order'][0]['dir'] ?? '') === 'asc') ? 'ASC' : 'DESC';
    }
    $orderCol = $orderMap[$colIdx] ?? 'p.profitsharingid';

    $from = 'FROM profitsharings p LEFT JOIN accounts ra ON ra.accountid = p.retainedaccountid';

    $recordsTotal = (int)dt_q($pdo, 'SELECT COUNT(*) FROM profitsharings')->fetchColumn();

    $where  = '';
    $params = [];
    if ($search !== '') {
        $like    = '%' . addcslashes($search, '\\%_') . '%';
        $likeNum = '%' . addcslashes(str_replace(',', '', $search), '\\%_') . '%';
        $where   = 'WHERE (CAST(p.profitsharingid AS CHAR) LIKE :s1
                      OR CAST(p.profitsharingdate AS CHAR) LIKE :s2
                      OR CONCAT(COALESCE(ra.code, \'\'), \' \', COALESCE(ra.accountname, \'\')) LIKE :s3
                      OR CAST(ROUND(p.totalamount, 2) AS CHAR) LIKE :s4
                      OR p.description LIKE :s5)';
        $params  = ['s1' => $like, 's2' => $like, 's3' => $like, 's4' => $likeNum, 's5' => $like];
    }

    $recordsFiltered = (int)dt_q($pdo, "SELECT COUNT(*) {$from} {$where}", $params)->fetchColumn();

    $limit = $length > 0 ? ' LIMIT ' . $length . ' OFFSET ' . $start : '';
    $rows  = dt_q(
        $pdo,
        "SELECT p.profitsharingid, p.profitsharingdate, p.totalamount, p.retainedaccountid, p.description,
                ra.code AS retainedcode, ra.accountname AS retainedaccountname
           {$from} {$where}
       ORDER BY {$orderCol} {$dir}, p.profitsharingid DESC" . $limit,
        $params
    )->fetchAll();

    $data = [];
    foreach ($rows as $r) {
        $data[] = [
            'profitsharingid'   => (int)$r['profitsharingid'],
            'profitsharingdate' => substr((string)$r['profitsharingdate'], 0, 10),
            'retainedaccountid' => (int)$r['retainedaccountid'],
            'retainedname'      => trim((string)($r['retainedcode'] ?? '') . ' ' . (string)($r['retainedaccountname'] ?? '')),
            'totalamount'       => round((float)$r['totalamount'], 2),
            'description'       => (string)($r['description'] ?? ''),
        ];
    }

    return [
        'success' => true, 'draw' => $draw, 'recordsTotal' => $recordsTotal,
        'recordsFiltered' => $recordsFiltered, 'data' => $data,
    ];
}

/**
 * One profit sharing with its owner allocations (read-only, used to fill the edit modal).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When not found.
 */
function dt_act_getps(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['profitsharingid'] ?? 0));
    $row = dt_q(
        $pdo,
        'SELECT profitsharingid, profitsharingdate, totalamount, retainedaccountid, description
           FROM profitsharings WHERE profitsharingid = :id',
        ['id' => $id]
    )->fetch();
    if (!is_array($row)) {
        throw new DtFail('Record not found.');
    }

    $details = [];
    $rows    = dt_q(
        $pdo,
        'SELECT shareholderid, amount, investmentaccountid
           FROM profitsharingdetails WHERE profitsharingid = :id ORDER BY profitsharingdetailid',
        ['id' => $id]
    )->fetchAll();
    foreach ($rows as $r) {
        $details[] = [
            'shareholderid'       => (int)$r['shareholderid'],
            'amount'              => round((float)$r['amount'], 2),
            'investmentaccountid' => (int)$r['investmentaccountid'],
        ];
    }

    return [
        'success' => true,
        'data'    => [
            'profitsharingid'   => (int)$row['profitsharingid'],
            'profitsharingdate' => substr((string)$row['profitsharingdate'], 0, 10),
            'totalamount'       => round((float)$row['totalamount'], 2),
            'retainedaccountid' => (int)$row['retainedaccountid'],
            'description'       => (string)($row['description'] ?? ''),
            'details'           => $details,
        ],
    ];
}

/**
 * Available Retained Earnings of an account, leaving out the distribution being edited (read-only, no locks).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload: balance is a number, or null when the account is 0 or not an Equity account.
 */
function dt_act_psbalance(PDO $pdo): array
{
    $accountId = (int)($_POST['retainedaccountid'] ?? 0);
    $psId      = max(0, (int)($_POST['profitsharingid'] ?? 0));

    if ($accountId <= 0) {
        return ['success' => true, 'balance' => null];
    }
    $isEquity = dt_q(
        $pdo,
        "SELECT accountid FROM accounts WHERE accountid = :a AND accounttype = 'Equity'",
        ['a' => $accountId]
    )->fetchColumn() !== false;
    if (!$isEquity) {
        return ['success' => true, 'balance' => null];
    }

    return ['success' => true, 'balance' => dt_retained_balance_cents($pdo, $accountId, $psId) / 100];
}

/**
 * Add (id = 0) or edit a profit sharing with its double entry (one transaction).
 * Locks, in this order: the header being edited, then the account rows (ascending id), then the balance is read.
 * Edit: the details and the journal entry are replaced.
 * The allocations were already checked to add up exactly to the total (dt_read_ps_input); here the total is checked
 * against the available Retained Earnings, so the allocations can never exceed it either.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On invalid input or a broken rule.
 */
function dt_act_saveps(PDO $pdo): array
{
    $d = dt_read_ps_input();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        if ($d['id'] > 0) {
            dt_lock_ps($pdo, $d['id']);
        }

        $accountIds = [$d['retained']];
        foreach ($d['owners'] as $o) {
            $accountIds[] = $o['account'];
        }
        dt_lock_accounts($pdo, $accountIds);

        dt_check_ps_account($pdo, $d['retained'], 'retainedaccountid', 'Retained Earnings account');

        $names = [];
        foreach ($d['owners'] as $o) {
            $name = dt_shareholder_name($pdo, $o['holder']);
            if ($name === null) {
                throw new DtFail('A selected owner no longer exists.', false, 'owners');
            }
            $names[$o['holder']] = $name;
            dt_check_ps_account($pdo, $o['account'], 'owneracc:' . $o['holder'], 'investment account of ' . $name);
        }

        $totalCents = dt_cents($d['amount']);
        $available  = dt_retained_balance_cents($pdo, $d['retained'], $d['id']);
        if ($totalCents > $available) {
            throw new DtFail('Amount exceeds the available Retained Earnings balance (' . dt_money($available / 100) . ').', false, 'totalamount');
        }

        $allocated = 0;
        foreach ($d['owners'] as $o) {
            $allocated += $o['cents'];
        }
        if ($allocated !== $totalCents) {
            throw new DtFail('The allocations must equal the distribution total.', false, 'owners');
        }

        $values = [
            'd' => $d['date'],
            't' => dt_f2($d['amount']),
            'r' => $d['retained'],
            'n' => $d['desc'],
        ];

        if ($d['id'] > 0) {
            dt_q(
                $pdo,
                'UPDATE profitsharings
                    SET profitsharingdate = :d, totalamount = :t, retainedaccountid = :r, description = :n
                  WHERE profitsharingid = :id',
                $values + ['id' => $d['id']]
            );
            $psId = $d['id'];
            dt_q($pdo, 'DELETE FROM profitsharingdetails WHERE profitsharingid = :id', ['id' => $psId]);
            dt_ps_journal_delete($pdo, $psId);
        } else {
            dt_q(
                $pdo,
                'INSERT INTO profitsharings (profitsharingdate, totalamount, retainedaccountid, description)
                 VALUES (:d, :t, :r, :n)',
                $values
            );
            $psId = (int)$pdo->lastInsertId();
        }

        // sharepercent (NOT NULL in the schema) is the share of the owner in the total, derived from the amount (information only).
        $ins      = $pdo->prepare(
            'INSERT INTO profitsharingdetails (profitsharingid, shareholderid, sharepercent, amount, investmentaccountid)
             VALUES (:p, :s, :c, :m, :a)'
        );
        $portions = [];
        foreach ($d['owners'] as $o) {
            $ins->execute([
                'p' => $psId, 's' => $o['holder'], 'c' => dt_hundredths(dt_share_hundredths($o['cents'], $totalCents)),
                'm' => dt_hundredths($o['cents']), 'a' => $o['account'],
            ]);
            $portions[] = ['account' => $o['account'], 'cents' => $o['cents']];
        }

        // Double entry. One Debit of the total on Retained Earnings, one Credit per owner on the investment account of the owner.
        dt_ps_journal_post(
            $pdo,
            $psId,
            $d['date'],
            'Profit sharing #' . $psId . ($d['desc'] !== null ? ' - ' . $d['desc'] : ''),
            $d['retained'],
            $portions,
            $totalCents
        );

        if ($d['id'] > 0) {
            dt_log_equity($pdo, 'Update', dt_ps_text($psId, 'updated', $d['amount'], count($d['owners'])));

            return ['success' => true, 'message' => 'Profit sharing updated successfully.'];
        }
        dt_log_equity($pdo, 'Add', dt_ps_text($psId, 'added', $d['amount'], count($d['owners'])));

        return ['success' => true, 'message' => 'Profit sharing added successfully.'];
    });
}

/**
 * Delete a profit sharing with its details and its journal entry (one transaction). Always allowed.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When not found.
 */
function dt_act_deleteps(PDO $pdo): array
{
    $psId = max(0, (int)($_POST['profitsharingid'] ?? 0));

    return dt_transaction(static function (PDO $pdo) use ($psId): array {
        $r      = dt_lock_ps($pdo, $psId);
        $owners = (int)dt_q(
            $pdo,
            'SELECT COUNT(*) FROM profitsharingdetails WHERE profitsharingid = :id',
            ['id' => $psId]
        )->fetchColumn();

        dt_ps_journal_delete($pdo, $psId);
        dt_q($pdo, 'DELETE FROM profitsharingdetails WHERE profitsharingid = :id', ['id' => $psId]);
        dt_q($pdo, 'DELETE FROM profitsharings WHERE profitsharingid = :id', ['id' => $psId]);
        dt_log_equity($pdo, 'Delete', dt_ps_text($psId, 'deleted', $r['totalamount'], $owners));

        return ['success' => true, 'message' => 'Profit sharing deleted successfully.'];
    });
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

    $handlers = [
        'list' => 'dt_act_list', 'balance' => 'dt_act_balance', 'save' => 'dt_act_save', 'delete' => 'dt_act_delete',
        'listps' => 'dt_act_listps', 'getps' => 'dt_act_getps', 'psbalance' => 'dt_act_psbalance',
        'saveps' => 'dt_act_saveps', 'deleteps' => 'dt_act_deleteps',
    ];
    $action = (string)($_POST['action'] ?? '');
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
        dt_log_error('[equity ' . $action . '] ' . dt_describe_throwable($e));
        if ($e->getCode() === '23000') {
            if ($action === 'save') {
                dt_json(dt_fail('The selected shareholder or account no longer exists.'));
            }
            if ($action === 'saveps') {
                if (str_contains($e->getMessage(), 'uqprofitsharingdetailsprofitsharingidshareholderid')) {
                    $out          = dt_fail('An owner can appear only once in a distribution.');
                    $out['field'] = 'owners';
                    dt_json($out);
                }
                dt_json(dt_fail('The selected owner or account no longer exists.'));
            }
        }
        if ($e->getCode() === '42S22' && $action === 'save') {
            dt_json(dt_fail('The equity table has no documentfile column. Run the ALTER TABLE SQL first.'), 500);
        }
        dt_json(dt_fail('Server error. Please try again.'), 500);
    } catch (Throwable $e) {
        dt_log_error('[equity ' . $action . '] ' . dt_describe_throwable($e));
        dt_json(dt_fail('Server error. Please try again.'), 500);
    }
}

/* ================================================================
 * 5. PAGE DATA (shareholders and accounts)
 * ============================================================== */

/**
 * Shareholders for the selects, ordered by name.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<int,array<string,mixed>> Rows (shareholderid, name).
 */
function dt_load_shareholders(PDO $pdo): array
{
    return dt_q($pdo, 'SELECT shareholderid, name FROM shareholders ORDER BY name ASC')->fetchAll();
}

/**
 * Accounts for the select: active Assets sub-accounts plus inactive ones still used by an equity row, sorted naturally by code.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<int,array<string,mixed>> Rows (accountid, code, accountname, status).
 */
function dt_load_accounts(PDO $pdo): array
{
    $rows = dt_q(
        $pdo,
        "SELECT accountid, code, accountname, status FROM accounts
          WHERE accounttype = 'Assets' AND parentaccountid IS NOT NULL
            AND (status = 'ON' OR accountid IN (SELECT DISTINCT accountid FROM equity))"
    )->fetchAll();
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));

    return $rows;
}

/**
 * Owner's equity accounts: active Equity posting (leaf) accounts, sorted naturally by code.
 * Preselected per type: the first account whose name contains "capital" (Capital) or "drawing" / "withdraw" (Drawing); 0 = none.
 *
 * @param PDO $pdo Connection.
 *
 * @return array{accounts:array<int,array<string,mixed>>,defaults:array{Capital:int,Drawing:int}} Rows (accountid, code, accountname) and the default ids.
 */
function dt_load_equity_accounts(PDO $pdo): array
{
    $rows = dt_q(
        $pdo,
        "SELECT a.accountid, a.code, a.accountname
           FROM accounts a
          WHERE a.status = 'ON' AND a.accounttype = 'Equity'
            AND NOT EXISTS (SELECT 1 FROM accounts c WHERE c.parentaccountid = a.accountid)"
    )->fetchAll();
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));

    $defaults = ['Capital' => 0, 'Drawing' => 0];
    foreach ($rows as $r) {
        $name = (string)$r['accountname'];
        if ($defaults['Capital'] === 0 && stripos($name, 'capital') !== false) {
            $defaults['Capital'] = (int)$r['accountid'];
        }
        if ($defaults['Drawing'] === 0 && (stripos($name, 'drawing') !== false || stripos($name, 'withdraw') !== false)) {
            $defaults['Drawing'] = (int)$r['accountid'];
        }
    }

    return ['accounts' => $rows, 'defaults' => $defaults];
}

/**
 * Default Retained Earnings account: the first Equity account whose name contains "retained"; 0 = none.
 *
 * @param array<int,array<string,mixed>> $equityAccounts Rows of dt_load_equity_accounts().
 *
 * @return int Account id.
 */
function dt_default_retained(array $equityAccounts): int
{
    foreach ($equityAccounts as $r) {
        if (stripos((string)$r['accountname'], 'retained') !== false) {
            return (int)$r['accountid'];
        }
    }

    return 0;
}

/* ================================================================
 * 6. HTML SHELL (same look as payments.php): CSS, head, topbar, sidebar, footer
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
.table-scroll { overflow-x: auto; }

/* ===== Cards ===== */
.card {
    background: #ffffff; min-width: 0; border: 0; border-radius: 0;
    box-shadow: 0 -3px 31px 0 rgba(0, 0, 0, 0.04), 0 6px 20px 0 rgba(0, 0, 0, 0.03);
}
.card-body { padding: 20px; }
.card-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 14px; }
.header-title { font-size: 17px; font-weight: 600; color: var(--brand-primary); }

/* ===== Buttons ===== */
.btn { border-radius: 0; font-size: 14px; font-weight: 500; }
.btn-sm { font-size: 13px; }
.btn-primary { background: var(--brand-primary); border-color: var(--brand-primary); color: #ffffff; }
.btn-primary:hover, .btn-primary:focus { background: var(--brand-primary-dark); border-color: var(--brand-primary-dark); color: #ffffff; box-shadow: none; }
.btn-primary:disabled { background: var(--brand-primary); border-color: var(--brand-primary); color: #ffffff; opacity: .6; }
.btn-primary:not(:disabled):not(.disabled):active { background: var(--brand-primary-dark); border-color: var(--brand-primary-dark); }
.btn-success { background: var(--brand-accent-dark); border-color: var(--brand-accent-dark); color: #ffffff; }
.btn-success:hover, .btn-success:focus { background: #0a5a28; border-color: #0a5a28; color: #ffffff; box-shadow: none; }
.btn-success:disabled { background: var(--brand-accent-dark); border-color: var(--brand-accent-dark); color: #ffffff; opacity: .6; }
.btn-danger { background: var(--danger); border-color: var(--danger); color: #ffffff; }
.btn-danger:hover, .btn-danger:focus { background: var(--brand-primary-dark); border-color: var(--brand-primary-dark); color: #ffffff; box-shadow: none; }
.btn-danger:disabled { background: var(--danger); border-color: var(--danger); color: #ffffff; opacity: .6; }
.btn-secondary { background: #545b64; border-color: #545b64; color: #ffffff; }
.btn-secondary:hover, .btn-secondary:focus { background: #3f454c; border-color: #3f454c; color: #ffffff; box-shadow: none; }
.act-btn { padding: 2px 8px; font-size: 13px; }
.btn:focus-visible { outline: 3px solid var(--brand-accent); outline-offset: 2px; box-shadow: none; }

/* ===== Forms ===== */
.form-control {
    height: 38px; padding: 6px 10px; font-size: 15px; color: var(--text); background: #ffffff;
    border: 1px solid var(--line); border-radius: 0;
}
.form-control:focus { border-color: var(--brand-accent); box-shadow: 0 0 0 2px rgba(22, 160, 74, 0.35); outline: 0; color: var(--text); }
.form-control[readonly] { background: var(--surface); }
.form-control:disabled { background: var(--surface); }
.form-control.is-invalid { border-color: var(--danger); background-image: none; padding-right: 10px; }
.form-control.is-invalid:focus { box-shadow: 0 0 0 2px rgba(157, 29, 34, 0.3); }
.form-control-file { font-size: 14px; max-width: 100%; }
.form-control-file.is-invalid { outline: 2px solid var(--danger); outline-offset: 2px; }
.file-note { font-size: 13px; color: var(--muted); }
.current-file { font-size: 14px; color: var(--text); word-break: break-all; }
.invalid-feedback { color: var(--danger); font-size: 13px; font-weight: 500; }
label { color: var(--heading); font-weight: 500; font-size: 14px; }
label .req { color: var(--danger); }
.text-muted { color: var(--muted) !important; }
.form-text { font-size: 13px; }
.help-line { margin-top: 4px; font-size: 13px; color: var(--muted); }

/* ===== Tabs ===== */
.nav-tabs { border-bottom: 1px solid var(--line); }
.nav-tabs.compact-tabs { margin-top: 8px; }
.nav-tabs.compact-tabs .nav-link {
    padding: 5px 14px; font-size: 13px; font-weight: 600; border-radius: 0; border: 1px solid transparent;
    background: var(--surface); color: var(--brand-primary); margin-right: 2px;
}
.nav-tabs.compact-tabs .nav-link:hover { color: var(--brand-accent-dark); }
.nav-tabs.compact-tabs .nav-link.active { background: var(--brand-primary); color: #ffffff; border-color: var(--brand-primary); }
.tab-content { padding-top: 16px; }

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
.select2-container--bootstrap4 .select2-search--dropdown .select2-search__field:focus { border-color: var(--brand-accent); outline: 0; box-shadow: 0 0 0 2px rgba(22, 160, 74, 0.35); }
.select2-container--bootstrap4.select2-container--disabled .select2-selection { background: var(--surface); }
select.is-invalid + .select2-container--bootstrap4 .select2-selection { border-color: var(--danger); }
.modal .select2-container { z-index: 2000; }

/* ===== Modals ===== */
.modal-content { border: 0; border-radius: 0; box-shadow: 0 8px 24px rgba(0, 0, 0, 0.25); }
.modal-header { background: var(--brand-primary); color: #ffffff; border-radius: 0; border-bottom: 0; padding: 10px 20px; }
.modal-header .modal-title { color: #ffffff; font-size: 16px; font-weight: 500; margin: 0; }
.modal-header .close { color: #ffffff; opacity: .9; text-shadow: none; }
.modal-header .close:hover { opacity: 1; color: #ffffff; }
.modal-footer { border-top: 1px solid var(--line); padding: 10px 20px; }

/* ===== Profit sharing modal ===== */
.ps-table { width: 100%; font-size: 14px; }
.ps-table thead th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); white-space: nowrap; font-weight: 600; }
.ps-table td { vertical-align: middle; }
.ps-table .ps-amt { min-width: 120px; text-align: right; }
.ps-table .select2-container { min-width: 220px; }
.ps-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 8px; }
.ps-mode { display: flex; align-items: center; gap: 8px; }
.ps-mode label { margin: 0; }
.ps-mode .form-control { width: auto; height: 32px; padding: 3px 8px; font-size: 14px; }
.ps-summary { font-weight: 600; color: var(--heading); margin: 8px 0 0; }
.ps-summary.ps-ok { color: var(--brand-accent-dark); }
.ps-summary.ps-bad { color: var(--danger); }
.ps-error { color: var(--danger); font-size: 13px; font-weight: 500; margin-top: 4px; }

/* ===== DataTable ===== */
.eq-table { width: 100% !important; font-size: 14px; }
.eq-table thead th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); white-space: nowrap; font-weight: 600; }
.eq-table td { vertical-align: middle; }
.table-bordered, .table-bordered td, .table-bordered th { border-color: var(--line); }
.table-hover tbody tr:hover { background: rgba(22, 160, 74, 0.06); }
.dataTables_wrapper { font-size: 14px; }
.dataTables_wrapper .row { margin-left: 0; margin-right: 0; }
.dataTables_wrapper .row > [class*="col-"] { padding-left: 0; padding-right: 0; }
.dataTables_wrapper .dataTables_filter input, .dataTables_wrapper .dataTables_length select { height: 34px; border: 1px solid var(--line); border-radius: 0; padding: 0 8px; }
.dataTables_wrapper .dataTables_length select { width: auto; display: inline-block; }
.dataTables_wrapper .dataTables_filter input:focus, .dataTables_wrapper .dataTables_length select:focus { border-color: var(--brand-accent); outline: 0; box-shadow: 0 0 0 2px rgba(22, 160, 74, 0.35); }
.dt-top { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 16px; margin-bottom: .5rem; }
.dt-top .dataTables_length, .dt-top .dataTables_filter { margin: 0; }
.dt-btns { max-width: 100%; overflow-x: auto; }
.dt-top .dt-buttons.btn-group { flex-wrap: nowrap !important; }
.dt-buttons .btn { font-size: 13px; padding: 3px 10px; white-space: nowrap; }
.page-item .page-link { color: var(--brand-primary); border-radius: 0; border-color: var(--line); font-size: 14px; }
.page-item.active .page-link { background: var(--brand-primary); border-color: var(--brand-primary); color: #ffffff; }
.page-item.disabled .page-link { color: var(--muted); }
.page-link:hover { color: var(--brand-accent-dark); background: var(--surface); }
table.dataTable thead .sorting:before, table.dataTable thead .sorting:after { opacity: .3; }

/* ===== Toastr ===== */
#toast-container > div { border-radius: 0; opacity: .97; box-shadow: 0 8px 24px rgba(0, 0, 0, 0.18); font-family: inherit; font-size: 14px; }
#toast-container > div:hover { box-shadow: 0 8px 24px rgba(0, 0, 0, 0.28); opacity: 1; }
.toast-success { background-color: var(--brand-accent-dark); }
.toast-error { background-color: var(--danger); }
.toast-warning { background-color: var(--warning); }
.toast-info { background-color: var(--info); }
.toast-progress { background-color: rgba(255, 255, 255, 0.55); opacity: 1; }
.toast-close-button { color: #ffffff; text-shadow: none; }

/* ===== Widths ===== */
.px60 { width: 60px; } .px90 { width: 90px; } .px120 { width: 120px; }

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

  <!-- CDN: Poppins, Bootstrap 4.6, Font Awesome 5 (content icons), DataTables, Toastr, Select2 -->
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&amp;display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
  <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap4.min.css">
  <link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.bootstrap4.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/2.1.4/toastr.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/select2/4.0.13/css/select2.min.css">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@ttskch/select2-bootstrap4-theme@1.5.2/dist/select2-bootstrap4.min.css">

  <!-- Application CSS: loaded after every library stylesheet so the brand tokens win -->
  <style nonce="<?= $n ?>">
<?= dt_app_css() ?>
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
        <?php foreach ($p['nav'] as $item):
            $isAccounting = ($item['key'] === 'accounting'); ?>
            <li>
                <?php if ($item['subs']): ?>
                    <button type="button" class="nav-btn" data-sub title="<?= dt_e($item['label']) ?>" aria-expanded="<?= $isAccounting ? 'true' : 'false' ?>" aria-controls="sub-<?= dt_e($item['key']) ?>">
                        <?= dt_icon($item['icon']) ?> <span><?= dt_e($item['label']) ?></span><?= dt_icon('caret') ?>
                    </button>
                    <div class="sub<?= $isAccounting ? ' show' : '' ?>" id="sub-<?= dt_e($item['key']) ?>">
                        <?php foreach ($item['subs'] as $sub): ?>
                            <a href="<?= dt_e($sub['page']) ?>"<?= ($isAccounting && $sub['page'] === 'equity.php') ? ' class="active" aria-current="page"' : '' ?>><span><?= dt_e($sub['label']) ?></span></a>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <a href="<?= dt_e($item['page']) ?>" title="<?= dt_e($item['label']) ?>">
                        <?= dt_icon($item['icon']) ?> <span><?= dt_e($item['label']) ?></span>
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
 * 7. PAGE MARKUP
 * ============================================================== */

/**
 * One server-side equity table (capital or drawing pane).
 *
 * @param string $tableId       Table id.
 * @param string $amountHeader  Header of the amount column.
 * @param string $accountHeader Header of the cash account column.
 * @param string $equityHeader  Header of the equity account column.
 *
 * @return void
 */
function dt_render_equity_table(string $tableId, string $amountHeader, string $accountHeader, string $equityHeader): void
{
    ?>
                    <table id="<?= dt_e($tableId) ?>" class="table table-hover table-bordered eq-table">
                      <thead>
                        <tr>
                          <th class="px60">#</th>
                          <th>Equity</th>
                          <th>Shareholder</th>
                          <th><?= dt_e($accountHeader) ?></th>
                          <th><?= dt_e($equityHeader) ?></th>
                          <th>Description</th>
                          <th class="text-right"><?= dt_e($amountHeader) ?></th>
                          <th>Date</th>
                          <th class="px90 text-center">Document</th>
                          <th class="px120 text-center">Action</th>
                        </tr>
                      </thead>
                      <tbody></tbody>
                    </table>
<?php
}

/**
 * The server-side profit sharing table.
 *
 * @return void
 */
function dt_render_ps_table(): void
{
    ?>
                    <table id="tblProfitSharing" class="table table-hover table-bordered eq-table">
                      <thead>
                        <tr>
                          <th class="px60">#</th>
                          <th>Profit Sharing No.</th>
                          <th>Date</th>
                          <th>Retained Earnings Account</th>
                          <th class="text-right">Total Amount</th>
                          <th>Description</th>
                          <th class="px120 text-center">Action</th>
                        </tr>
                      </thead>
                      <tbody></tbody>
                    </table>
<?php
}

/**
 * Owner's equity list card: header, tabs and the three tables.
 *
 * @return void
 */
function dt_view_list(): void
{
    ?>
        <div class="row">
          <div class="col-12 mb-4">
            <div class="card">
              <div class="card-body">
                <div class="card-head">
                  <h2 class="header-title">Owner's Equity List</h2>
                  <button type="button" class="btn btn-primary btn-sm" id="btnAdd"><i class="fas fa-plus mr-1" aria-hidden="true"></i> <span id="btnAddText">Add Capital</span></button>
                </div>

                <ul class="nav nav-tabs compact-tabs" id="eqTabs" role="tablist">
                  <li class="nav-item">
                    <a class="nav-link active" id="tab-capital" data-toggle="tab" href="#capital" role="tab" aria-controls="capital" aria-selected="true">Capital</a>
                  </li>
                  <li class="nav-item">
                    <a class="nav-link" id="tab-drawing" data-toggle="tab" href="#drawing" role="tab" aria-controls="drawing" aria-selected="false">Drawing</a>
                  </li>
                  <li class="nav-item">
                    <a class="nav-link" id="tab-profitsharing" data-toggle="tab" href="#profitsharing" role="tab" aria-controls="profitsharing" aria-selected="false">Profit Sharing</a>
                  </li>
                </ul>

                <div class="tab-content">
                  <div class="tab-pane fade show active" id="capital" role="tabpanel" aria-labelledby="tab-capital">
<?php dt_render_equity_table('tblCapital', 'Added Amount', 'Deposit To (Debit)', 'Capital Account (Credit)'); ?>
                  </div>
                  <div class="tab-pane fade" id="drawing" role="tabpanel" aria-labelledby="tab-drawing">
<?php dt_render_equity_table('tblDrawing', 'Withdrawn Amount', 'Paid From (Credit)', 'Drawing Account (Debit)'); ?>
                  </div>
                  <div class="tab-pane fade" id="profitsharing" role="tabpanel" aria-labelledby="tab-profitsharing">
<?php dt_render_ps_table(); ?>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
<?php
}

/**
 * Add / edit equity modal (Capital or Drawing).
 *
 * @param array<int,array<string,mixed>> $holders    Shareholders.
 * @param array<int,array<string,mixed>> $accounts   Cash accounts.
 * @param array<int,array<string,mixed>> $equityAccs Owner's equity accounts.
 * @param string                         $today      Today (Y-m-d).
 *
 * @return void
 */
function dt_modal_equity(array $holders, array $accounts, array $equityAccs, string $today): void
{
    ?>
  <div class="modal fade" id="equityModal" tabindex="-1" role="dialog" aria-labelledby="equityModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
      <form class="modal-content" id="equityForm" novalidate autocomplete="off" enctype="multipart/form-data">
        <div class="modal-header">
          <h5 class="modal-title" id="equityModalTitle">Add Capital</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <input type="hidden" id="eId" value="0">
          <div class="form-group">
            <label for="eType">Type <span class="req">*</span></label>
            <select class="form-control" id="eType">
              <?php foreach (DT_TYPES as $type): ?>
                <option value="<?= dt_e($type) ?>"><?= dt_e($type) ?></option>
              <?php endforeach; ?>
            </select>
            <div class="invalid-feedback" id="eTypeFb">Invalid type.</div>
          </div>
          <div class="form-group">
            <label for="eHolder">Shareholder <span class="req">*</span></label>
            <select class="form-control" id="eHolder" required>
              <option value="">Select shareholder</option>
              <?php foreach ($holders as $h): ?>
                <option value="<?= (int)$h['shareholderid'] ?>"><?= dt_e($h['name']) ?></option>
              <?php endforeach; ?>
            </select>
            <div class="invalid-feedback" id="eHolderFb">Shareholder is required.</div>
          </div>
          <div class="form-group">
            <label for="eAccount"><span id="eAccountText">Deposit To Account (Debit)</span> <span class="req">*</span></label>
            <select class="form-control" id="eAccount" required>
              <option value="">Select account</option>
              <?php foreach ($accounts as $a):
                  $off = ((string)$a['status'] !== 'ON'); ?>
                <option value="<?= (int)$a['accountid'] ?>"<?= $off ? ' data-off="1" disabled' : '' ?>><?= dt_e($a['code'] . ' ' . $a['accountname'] . ($off ? ' (inactive)' : '')) ?></option>
              <?php endforeach; ?>
            </select>
            <div class="invalid-feedback" id="eAccountFb">Account is required.</div>
          </div>
          <div class="form-group" id="eBalanceGroup" hidden>
            <label for="eBalance">Balance</label>
            <input type="number" class="form-control" id="eBalance" step="0.01" readonly tabindex="-1">
          </div>
          <div class="form-group">
            <label for="eEquityAcc"><span id="eEquityAccText">Owner's Capital Account (Credit)</span> <span class="req">*</span></label>
            <select class="form-control" id="eEquityAcc" required>
              <option value="">Select account</option>
              <?php foreach ($equityAccs as $a): ?>
                <option value="<?= (int)$a['accountid'] ?>"><?= dt_e($a['code'] . ' ' . $a['accountname']) ?></option>
              <?php endforeach; ?>
            </select>
            <div class="help-line">Equity account of the Chart of Accounts that records this capital or drawing.</div>
            <div class="invalid-feedback" id="eEquityAccFb">Owner's equity account is required.</div>
          </div>
          <div class="form-row">
            <div class="form-group col-md-6">
              <label for="eAmount">Amount <span class="req">*</span></label>
              <input type="number" class="form-control" id="eAmount" step="0.01" min="0.01" required>
              <div class="invalid-feedback" id="eAmountFb">Enter an amount greater than 0.</div>
            </div>
            <div class="form-group col-md-6">
              <label for="eDate">Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="eDate" value="<?= dt_e($today) ?>" required>
              <div class="invalid-feedback" id="eDateFb">Date is required.</div>
            </div>
          </div>
          <div class="form-group">
            <label for="eDesc">Description</label>
            <input type="text" class="form-control" id="eDesc" maxlength="<?= DT_MAX_DESC ?>">
            <div class="invalid-feedback" id="eDescFb">The description is too long.</div>
          </div>
          <div class="form-group mb-0">
            <label for="eFile">Document file</label>
            <div id="eCurrent" class="current-file mb-1" hidden>
              Current file: <span id="eCurrentName"></span>
              <div class="custom-control custom-checkbox mt-1">
                <input type="checkbox" class="custom-control-input" id="eRemoveFile">
                <label class="custom-control-label" for="eRemoveFile">Remove file</label>
              </div>
            </div>
            <input type="file" class="form-control-file" id="eFile" accept=".pdf,.jpg,.jpeg,.png" aria-describedby="eFileNote eFileFb">
            <div class="file-note" id="eFileNote">Proof of the investment or drawing. PDF, JPG, JPEG or PNG, maximum 5 MB.</div>
            <div class="invalid-feedback" id="eFileFb">Only PDF, JPG, JPEG or PNG files are allowed.</div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="submit" class="btn btn-success btn-sm" id="btnSaveEquity"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
<?php
}

/**
 * Add / edit profit sharing modal (fixed money allocations: Equal or Manual).
 *
 * @param array<int,array<string,mixed>> $holders    Shareholders (every one is a row of the owners table).
 * @param array<int,array<string,mixed>> $equityAccs Equity posting accounts (Retained Earnings and investment accounts).
 * @param string                         $today      Today (Y-m-d).
 *
 * @return void
 */
function dt_modal_ps(array $holders, array $equityAccs, string $today): void
{
    ?>
  <div class="modal fade" id="psModal" tabindex="-1" role="dialog" aria-labelledby="psModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg" role="document">
      <form class="modal-content" id="psForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="psModalTitle">Add Profit Sharing</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <input type="hidden" id="psId" value="0">
          <div class="form-row">
            <div class="form-group col-md-6">
              <label for="psDate">Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="psDate" value="<?= dt_e($today) ?>" required>
              <div class="invalid-feedback" id="psDateFb">Date is required.</div>
            </div>
            <div class="form-group col-md-6">
              <label for="psTotal">Distribution Total <span class="req">*</span></label>
              <input type="number" class="form-control" id="psTotal" step="0.01" min="0.01" required>
              <div class="help-line">The amount moved out of Retained Earnings. Not the company value.</div>
              <div class="invalid-feedback" id="psTotalFb">Enter an amount greater than 0.</div>
            </div>
          </div>
          <div class="form-row">
            <div class="form-group col-md-6">
              <label for="psRetained">Retained Earnings Account (Debit) <span class="req">*</span></label>
              <select class="form-control" id="psRetained" required>
                <option value="">Select account</option>
                <?php foreach ($equityAccs as $a):
                    if (stripos((string)$a['accountname'] . ' ' . (string)$a['code'], 'retained') === false) { continue; } ?>
                  <option value="<?= (int)$a['accountid'] ?>"><?= dt_e($a['code'] . ' ' . $a['accountname']) ?></option>
                <?php endforeach; ?>
              </select>
              <div class="invalid-feedback" id="psRetainedFb">Retained Earnings account is required.</div>
            </div>
            <div class="form-group col-md-6" id="psBalanceGroup" hidden>
              <label for="psBalance">Available Retained Earnings</label>
              <input type="number" class="form-control" id="psBalance" step="0.01" readonly tabindex="-1">
              <div class="help-line">Only this balance can be distributed.</div>
            </div>
          </div>
          <div class="form-group">
            <label for="psDesc">Description</label>
            <input type="text" class="form-control" id="psDesc" maxlength="<?= DT_MAX_DESC ?>">
            <div class="invalid-feedback" id="psDescFb">The description is too long.</div>
          </div>

          <div class="ps-head">
            <label class="mb-0">Owners <span class="req">*</span></label>
            <div class="ps-mode">
              <label for="psMode">Distribution</label>
              <select class="form-control" id="psMode">
                <option value="equal">Equal</option>
                <option value="manual">Manual</option>
              </select>
            </div>
          </div>
          <div class="table-scroll">
            <table id="psOwners" class="table table-bordered ps-table mb-0">
              <thead>
                <tr>
                  <th class="px60 text-center">Pays</th>
                  <th>Owner</th>
                  <th>Amount</th>
                  <th>Investment Account (Credit)</th>
                </tr>
              </thead>
              <tbody>
<?php foreach ($holders as $h):
    $hid = (int)$h['shareholderid']; ?>
                <tr class="ps-owner" data-holder="<?= $hid ?>">
                  <td class="text-center"><input type="checkbox" class="ps-check" id="psChk<?= $hid ?>" aria-label="Participates: <?= dt_e($h['name']) ?>"></td>
                  <td><label for="psChk<?= $hid ?>" class="mb-0"><?= dt_e($h['name']) ?></label></td>
                  <td>
                    <input type="number" class="form-control ps-amt" step="0.01" min="0.01" disabled aria-label="Amount of <?= dt_e($h['name']) ?>">
                    <div class="invalid-feedback">Enter an amount of at least 0.01 for this owner.</div>
                  </td>
                  <td>
                    <select class="form-control ps-acc" disabled aria-label="Investment account of <?= dt_e($h['name']) ?>">
                      <option value="">Select account</option>
                      <?php foreach ($equityAccs as $a):
                          if (stripos((string)$a['accountname'], 'investment') === false) { continue; } ?>
                        <option value="<?= (int)$a['accountid'] ?>"><?= dt_e($a['code'] . ' ' . $a['accountname']) ?></option>
                      <?php endforeach; ?>
                    </select>
                    <div class="invalid-feedback">Select an investment account for this owner.</div>
                  </td>
                </tr>
<?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <p class="ps-summary" id="psAllocTotal">Allocated: 0.00 of 0.00 | Remaining: 0.00</p>
          <div class="ps-error" id="psOwnersFb" hidden></div>

          <div class="mt-3">
            <label class="mb-1">Preview</label>
            <div class="table-scroll">
              <table id="psPreview" class="table table-sm table-bordered ps-table mb-0">
                <thead>
                  <tr><th>Owner</th><th class="text-right">Amount</th><th class="text-right">Share of total</th></tr>
                </thead>
                <tbody></tbody>
                <tfoot>
                  <tr><th>Total</th><th class="text-right" id="psPrevAmt">-</th><th class="text-right" id="psPrevPct">-</th></tr>
                </tfoot>
              </table>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="submit" class="btn btn-success btn-sm" id="btnSavePs"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
<?php
}

/**
 * Delete modal shared by equity rows and profit sharing rows.
 *
 * @return void
 */
function dt_modal_delete(): void
{
    ?>
  <div class="modal fade" id="deleteModal" tabindex="-1" role="dialog" aria-labelledby="delTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="delTitle">Delete Capital</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body" id="delText"></div>
        <div class="modal-footer">
          <button type="button" class="btn btn-danger btn-sm" id="btnConfirmDelete"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete</button>
          <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </div>
    </div>
  </div>
<?php
}

/* ================================================================
 * 8. REQUEST FLOW
 * ============================================================== */

/* ================================================================
 * LOGIN REQUIRED: anonymous = redirect to login.php (POST = JSON 401);
 * no permission (Accounting > Owner's Equity = menu 7, submenu 6) = 403 page (POST = JSON 403).
 * ============================================================== */

dt_security_headers();

dt_require_login();
dt_require_permission(7, 6);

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
$agencyName = 'Bushra Farming and Livestock';
$logoutUrl  = '../index.php';
$logoUrl    = dt_find_logo(DT_LOGO_FILE);
$today      = date('Y-m-d');

$holders    = [];
$accounts   = [];
$equityData = ['accounts' => [], 'defaults' => ['Capital' => 0, 'Drawing' => 0]];
try {
    $pdo        = dt_pdo();
    $holders    = dt_load_shareholders($pdo);
    $accounts   = dt_load_accounts($pdo);
    $equityData = dt_load_equity_accounts($pdo);
} catch (Throwable $e) {
    dt_log_error('[equity view] ' . dt_describe_throwable($e));
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Server error. Please try again.';
    exit;
}

$hasAccounts = false;
foreach ($accounts as $a) {
    if ((string)$a['status'] === 'ON') {
        $hasAccounts = true;
        break;
    }
}

/**
 * Sidebar (same definition and permission ids as pages/dashboard.php).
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
        ['label' => 'Sales Report',      'page' => 'salesreport.php',           'submenu' => 1],
        ['label' => 'Purchase Report',   'page' => 'purchasesreport.php',       'submenu' => 2],
        ['label' => 'Products Report',   'page' => 'productsreport.php',        'submenu' => 23],
        ['label' => 'Livestock',         'page' => 'livestockreport.php',       'submenu' => 3],
        ['label' => 'Customers',         'page' => 'customersreport.php',       'submenu' => 4],
        ['label' => 'Suppliers',         'page' => 'suppliersreport.php',       'submenu' => 5],
        ['label' => 'Employees',         'page' => 'employeesreport.php',       'submenu' => 6],
        ['label' => 'Shareholders',      'page' => 'shareholdersreport.php',    'submenu' => 7],
        ['label' => 'Users',             'page' => 'usersreport.php',           'submenu' => 8],
        ['label' => 'Chart of Accounts', 'page' => 'chartofaccountsreport.php', 'submenu' => 9],
        ['label' => 'Receipts',          'page' => 'receiptsreport.php',        'submenu' => 10],
        ['label' => 'Deposit Report',    'page' => 'depositreport.php',         'submenu' => 21],
        ['label' => 'Payments',          'page' => 'paymentsreport.php',        'submenu' => 11],
        ['label' => 'Cash Report',       'page' => 'cashreport.php',            'submenu' => 12],
        ['label' => 'Expenses',          'page' => 'expensesreport.php',        'submenu' => 13],
        ['label' => 'Account Transfer',  'page' => 'accounttransferreport.php', 'submenu' => 14],
        ['label' => 'Payrolls',          'page' => 'payrollsreport.php',        'submenu' => 15],
        ['label' => 'Assets',            'page' => 'assetsreport.php',          'submenu' => 16],
        ['label' => 'Investments Report', 'page' => 'investmentsreport.php', 'submenu' => 24],
        ['label' => 'Farms Report',       'page' => 'farmsreport.php',       'submenu' => 25],
        ['label' => 'Trial Balance',     'page' => 'trialbalance.php',          'submenu' => 22],
        ['label' => 'Income Statement',  'page' => 'incomestatement.php',       'submenu' => 17],
        ['label' => 'Equity Statement',  'page' => 'equitystatement.php',       'submenu' => 18],
        ['label' => 'Balance Sheet',     'page' => 'balancesheet.php',          'submenu' => 19],
        ['label' => 'Cash Flow',         'page' => 'cashflow.php',              'submenu' => 20],
    ]],
    ['key' => 'settings', 'label' => 'Settings', 'icon' => 'settings', 'menu' => 9, 'submenu' => 1, 'page' => 'settings.php', 'subs' => []],
];
$navigation = dt_filter_navigation($allNavigation);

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
    'csrfField' => $csrfField, 'docTitle' => "Owner's Equity", 'heading' => "Owner's Equity",
    'sub' => 'Record capital added, drawings taken and the profit shared with the owners.',
];

/* ---------- Render ---------- */

dt_render_open($page);
dt_view_list();
dt_render_close();
dt_modal_equity($holders, $accounts, $equityData['accounts'], $today);
dt_modal_ps($holders, $equityData['accounts'], $today);
dt_modal_delete();

$cfg = [
    'csrf' => $csrf, 'self' => 'equity.php', 'today' => $today, 'hasAccounts' => $hasAccounts,
    'hasEquityAccounts' => count($equityData['accounts']) > 0,
    'hasHolders' => count($holders) > 0,
    'defaultEquity' => $equityData['defaults'],
    'defaultRetained' => dt_default_retained($equityData['accounts']),
    'paneType' => ['capital' => 'Capital', 'drawing' => 'Drawing', 'profitsharing' => 'ProfitSharing'],
    'maxFile' => DT_MAX_FILE_BYTES,
];
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$n         = dt_n();

/* ================================================================
 * 9. JAVASCRIPT
 * ============================================================== */
?>

<a class="scroll-to-top" href="#main" aria-label="Back to top"><i class="fas fa-angle-up" aria-hidden="true"></i></a>

<!-- CDN: jQuery 3.5.1 + Bootstrap 4.6 bundle (includes Popper) -->
<script nonce="<?= $n ?>" src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js"></script>
<!-- CDN: DataTables + Buttons (export) -->
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap4.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.bootstrap4.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.html5.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.print.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/2.1.4/toastr.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/select2/4.0.13/js/select2.min.js"></script>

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
    var TODAY = CFG.today;
    var PANE_TYPE = CFG.paneType;
    var MAX_FILE = CFG.maxFile;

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

    function fmt(v) {
      return Number(v || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    // A 401 means the session ended: go back to the login page (it lives next to index.php, one folder up).
    function apiFail(xhr) {
      if (xhr && xhr.status === 401) {
        window.location.href = '../login.php';
        return;
      }
      var msg = (xhr && xhr.responseJSON && xhr.responseJSON.message) || 'Request failed. Please try again.';
      toastr.error(msg);
    }

    // POST helper: always sends CSRF, expects JSON
    function api(data) {
      data.csrf_token = CSRF;
      return $.ajax({ url: URL_SELF, type: 'POST', data: data, dataType: 'json' }).fail(apiFail);
    }

    // POST helper for multipart/form-data (file upload): the caller passes a FormData; CSRF is added here
    function apiForm(fd) {
      fd.append('csrf_token', CSRF);
      return $.ajax({ url: URL_SELF, type: 'POST', data: fd, processData: false, contentType: false, dataType: 'json' }).fail(apiFail);
    }

    /* ---------- Safe sessionStorage (storage can be blocked) ---------- */
    function ssGet(k) { try { return sessionStorage.getItem(k); } catch (e) { return null; } }
    function ssSet(k, v) { try { sessionStorage.setItem(k, v); } catch (e) {} }
</script>

<!-- ===================== Page JavaScript ===================== -->
<script nonce="<?= $n ?>">
    /* ---------- Export ALL matching rows: page length -> -1, redraw, run the standard export, restore the page ---------- */
    function exportAll(name) {
      return function (e, dt, button, config) {
        var self   = this;
        var oldLen = dt.page.len();
        var run    = $.fn.dataTable.ext.buttons[name].action;

        if (oldLen === -1) { run.call(self, e, dt, button, config); return; }

        var oldStart = dt.settings()[0]._iDisplayStart;
        dt.one('draw', function () {
          run.call(self, e, dt, button, config);
          dt.page.len(oldLen);
          dt.settings()[0]._iDisplayStart = oldStart;
          dt.draw(false);
        });
        dt.page.len(-1).draw(false);
      };
    }

    var DOM = "<'dt-top'<'dt-len'l><'dt-btns'B><'dt-find'f>>" +
              "<'table-scroll'tr>" +
              "<'row mt-2'<'col-md-5'i><'col-md-7'p>>";

    /* ---------- Tables ---------- */
    var tables = {};      // Capital, Drawing and ProfitSharing (all server-side), created lazily

    // Exported columns: 1 equity, 2 shareholder, 3 cash account, 4 equity account, 5 description, 6 amount, 7 date (the document and action columns are not exported)
    function equityButtons(label) {
      var base = {
        className: 'btn btn-secondary btn-sm',
        title: label,
        filename: label,
        exportOptions: { columns: [1, 2, 3, 4, 5, 6, 7] }
      };
      return [
        $.extend({}, base, { extend: 'copyHtml5',  text: '<i class="fas fa-copy"></i> Copy',        title: '', action: exportAll('copyHtml5') }),
        $.extend({}, base, { extend: 'csvHtml5',   text: '<i class="fas fa-file-csv"></i> CSV',     action: exportAll('csvHtml5') }),
        $.extend({}, base, { extend: 'excelHtml5', text: '<i class="fas fa-file-excel"></i> Excel', action: exportAll('excelHtml5') }),
        $.extend({}, base, {
          extend: 'pdfHtml5', text: '<i class="fas fa-file-pdf"></i> PDF',
          orientation: 'landscape', pageSize: 'A4',
          action: exportAll('pdfHtml5'),
          customize: function (doc) {
            var tbl = null;
            $.each(doc.content, function (i, c) { if (c.table) { tbl = c.table; } });
            if (!tbl) { return; }
            tbl.widths = [40, '*', '*', '*', '*', 70, 60];
            $.each(tbl.body, function (i, row) { if (row[5]) { row[5].alignment = 'right'; } });
          }
        }),
        $.extend({}, base, { extend: 'print',      text: '<i class="fas fa-print"></i> Print',      action: exportAll('print') })
      ];
    }

    // Exported columns: 1 number, 2 date, 3 retained earnings account, 4 total, 5 description
    function psButtons() {
      var base = {
        className: 'btn btn-secondary btn-sm',
        title: 'Profit Sharing',
        filename: 'Profit Sharing',
        exportOptions: { columns: [1, 2, 3, 4, 5] }
      };
      return [
        $.extend({}, base, { extend: 'copyHtml5',  text: '<i class="fas fa-copy"></i> Copy',        title: '', action: exportAll('copyHtml5') }),
        $.extend({}, base, { extend: 'csvHtml5',   text: '<i class="fas fa-file-csv"></i> CSV',     action: exportAll('csvHtml5') }),
        $.extend({}, base, { extend: 'excelHtml5', text: '<i class="fas fa-file-excel"></i> Excel', action: exportAll('excelHtml5') }),
        $.extend({}, base, {
          extend: 'pdfHtml5', text: '<i class="fas fa-file-pdf"></i> PDF',
          orientation: 'landscape', pageSize: 'A4',
          action: exportAll('pdfHtml5'),
          customize: function (doc) {
            var tbl = null;
            $.each(doc.content, function (i, c) { if (c.table) { tbl = c.table; } });
            if (!tbl) { return; }
            tbl.widths = [50, 60, '*', 80, '*'];
            $.each(tbl.body, function (i, row) { if (row[3]) { row[3].alignment = 'right'; } });
          }
        }),
        $.extend({}, base, { extend: 'print',      text: '<i class="fas fa-print"></i> Print',      action: exportAll('print') })
      ];
    }

    function initEquityTable(type) {
      var isCap = (type === 'Capital');

      tables[type] = $(isCap ? '#tblCapital' : '#tblDrawing').DataTable({
        serverSide: true,
        autoWidth: false,
        searchDelay: 400,
        ajax: {
          url: URL_SELF,
          type: 'POST',
          data: function (d) { d.action = 'list'; d.type = type; d.csrf_token = CSRF; },
          dataSrc: 'data',
          error: function (xhr) {
            if (xhr && xhr.status === 401) { window.location.href = '../login.php'; return; }
            if (window.console) { console.warn('equity list request failed (HTTP ' + (xhr && xhr.status) + ')'); }
            toastr.error('Could not load records.');
          }
        },
        columns: [
          {
            data: null, orderable: false, searchable: false,
            render: function (d, t, row, meta) { return meta.row + meta.settings._iDisplayStart + 1; }
          },
          { data: 'equityid',        render: function (d) { return esc(d); } },
          { data: 'shareholdername', render: function (d) { return esc(d); } },
          { data: 'accountname',     render: function (d) { return esc(d); } },
          { data: 'creditname',      render: function (d, t) { return t === 'display' ? (d ? esc(d) : '-') : (d || ''); } },
          { data: 'description',     render: function (d) { return esc(d); } },
          { data: 'amount', className: 'text-right', render: function (d) { return esc(fmt(d)); } },
          { data: 'equitydate',      render: function (d) { return esc(d); } },
          {
            data: 'documentfile', orderable: false, searchable: false, className: 'text-center',
            render: function (d) {
              if (!d) { return '<span class="text-muted">No file</span>'; }
              return '<a class="btn btn-secondary act-btn" href="' + encodeURI('../' + d) + '" target="_blank" rel="noopener"><i class="fas fa-file-alt" aria-hidden="true"></i> View</a>';
            }
          },
          {
            data: null, orderable: false, searchable: false, className: 'text-center',
            render: function () {
              return '<button type="button" class="btn btn-primary act-btn btn-edit" title="Edit" aria-label="Edit record"><i class="fas fa-edit" aria-hidden="true"></i></button> ' +
                     '<button type="button" class="btn btn-danger act-btn btn-del" title="Delete" aria-label="Delete record"><i class="fas fa-trash" aria-hidden="true"></i></button>';
            }
          }
        ],
        order: [[1, 'desc']],
        pageLength: 10,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
        dom: DOM,
        buttons: equityButtons(isCap ? 'Owners Capital' : 'Owners Drawing'),
        language: {
          search: 'Search:',
          searchPlaceholder: isCap ? 'Search capital...' : 'Search drawing...',
          emptyTable: isCap ? 'No capital found' : 'No drawings found',
          zeroRecords: isCap ? 'No capital found' : 'No drawings found'
        }
      });
    }

    function initPsTable() {
      tables.ProfitSharing = $('#tblProfitSharing').DataTable({
        serverSide: true,
        autoWidth: false,
        searchDelay: 400,
        ajax: {
          url: URL_SELF,
          type: 'POST',
          data: function (d) { d.action = 'listps'; d.csrf_token = CSRF; },
          dataSrc: 'data',
          error: function (xhr) {
            if (xhr && xhr.status === 401) { window.location.href = '../login.php'; return; }
            if (window.console) { console.warn('profit sharing list request failed (HTTP ' + (xhr && xhr.status) + ')'); }
            toastr.error('Could not load records.');
          }
        },
        columns: [
          {
            data: null, orderable: false, searchable: false,
            render: function (d, t, row, meta) { return meta.row + meta.settings._iDisplayStart + 1; }
          },
          { data: 'profitsharingid',   render: function (d) { return esc(d); } },
          { data: 'profitsharingdate', render: function (d) { return esc(d); } },
          { data: 'retainedname',      render: function (d) { return esc(d); } },
          { data: 'totalamount', className: 'text-right', render: function (d) { return esc(fmt(d)); } },
          { data: 'description',       render: function (d) { return esc(d); } },
          {
            data: null, orderable: false, searchable: false, className: 'text-center',
            render: function () {
              return '<button type="button" class="btn btn-primary act-btn btn-edit" title="Edit" aria-label="Edit profit sharing"><i class="fas fa-edit" aria-hidden="true"></i></button> ' +
                     '<button type="button" class="btn btn-danger act-btn btn-del" title="Delete" aria-label="Delete profit sharing"><i class="fas fa-trash" aria-hidden="true"></i></button>';
            }
          }
        ],
        order: [[1, 'desc']],
        pageLength: 10,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
        dom: DOM,
        buttons: psButtons(),
        language: {
          search: 'Search:',
          searchPlaceholder: 'Search profit sharing...',
          emptyTable: 'No profit sharing found',
          zeroRecords: 'No profit sharing found'
        }
      });
    }

    function initTable(type) {
      if (type === 'ProfitSharing') { initPsTable(); } else { initEquityTable(type); }
    }

    function reloadEquity() {
      $.each(['Capital', 'Drawing'], function (i, type) { if (tables[type]) { tables[type].ajax.reload(null, false); } });
    }

    function reloadPs() {
      if (tables.ProfitSharing) { tables.ProfitSharing.ajax.reload(null, false); }
    }

    function activeType() {
      var pane = String($('#eqTabs .nav-link.active').attr('href') || '#capital').substring(1);
      return PANE_TYPE[pane] || 'Capital';
    }

    function setAddLabel(type) {
      $('#btnAddText').text(type === 'ProfitSharing' ? 'Add Profit Sharing' : 'Add ' + type);
    }

    /* ---------- Tabs: remember the active one, lazy init, fix widths ---------- */
    $('#eqTabs a[data-toggle="tab"]').on('shown.bs.tab', function (e) {
      var pane = String($(e.target).attr('href')).substring(1);
      var type = PANE_TYPE[pane];
      ssSet('eq_tab', pane);
      setAddLabel(type);
      if (!tables[type]) { initTable(type); }
      else { tables[type].columns.adjust(); }
    });

    var savedPane = ssGet('eq_tab');
    if (savedPane === 'drawing' || savedPane === 'profitsharing') {
      setAddLabel(PANE_TYPE[savedPane]);
      $('#eqTabs a[href="#' + savedPane + '"]').tab('show');
    } else {
      initTable('Capital');
    }

    /* ---------- Select2 ---------- */
    $('#eHolder, #eAccount, #eEquityAcc').select2({ theme: 'bootstrap4', width: '100%', dropdownParent: $('#equityModal') });
    $('#psRetained, #psOwners .ps-acc').select2({ theme: 'bootstrap4', width: '100%', dropdownParent: $('#psModal') });

    /* Inactive accounts stay disabled; only the one used by the row being edited is enabled */
    function lockOff($s) { $s.find('option[data-off="1"]').prop('disabled', true); }

    function setSelect($s, value) {
      var v = value ? String(value) : '';
      lockOff($s);
      $s.find('option').filter(function () { return this.value === v; }).prop('disabled', false);
      $s.val(v);
      if ($s.val() === null) { $s.val(''); }
      $s.trigger('change.select2');
    }

    function focusField(sel) {
      if ($(sel).is('select')) { $(sel).select2('open'); } else { $(sel).trigger('focus'); }
    }

    /* ---------- Fields: server field name => input selector (feedback element is selector + "Fb"), one map per modal ---------- */
    var EQ_FIELDS = {
      shareholderid: '#eHolder',
      accountid: '#eAccount',
      equityaccountid: '#eEquityAcc',
      equitytype: '#eType',
      amount: '#eAmount',
      equitydate: '#eDate',
      description: '#eDesc',
      documentfile: '#eFile'
    };
    var PS_FIELDS = {
      profitsharingdate: '#psDate',
      totalamount: '#psTotal',
      retainedaccountid: '#psRetained',
      description: '#psDesc'
    };
    var EQ_FB = {}, PS_FB = {};
    $.each(EQ_FIELDS, function (key, sel) { EQ_FB[key] = $(sel + 'Fb').text(); });
    $.each(PS_FIELDS, function (key, sel) { PS_FB[key] = $(sel + 'Fb').text(); });

    function clearInvalid(fields, defaults) {
      $.each(fields, function (key, sel) {
        $(sel).removeClass('is-invalid');
        $(sel + 'Fb').text(defaults[key]);
      });
    }

    function markInvalid(fields, key, message) {
      var sel = fields[key];
      if (message) { $(sel + 'Fb').text(message); }
      $(sel).addClass('is-invalid');
      return sel;
    }

    $('#eType, #eHolder, #eAccount, #eEquityAcc, #eAmount, #eDate, #eDesc').on('input change', function () { $(this).removeClass('is-invalid'); });
    $('#psDate, #psDesc').on('input change', function () { $(this).removeClass('is-invalid'); });

    /* ================= Equity modal (Capital / Drawing) ================= */

    var FILE_TYPE_MSG = 'Only PDF, JPG, JPEG or PNG files are allowed.';
    var FILE_SIZE_MSG = 'The file is too large (maximum 5 MB).';

    /* Client-side file check (type by extension, size). The server checks the real MIME type again. */
    function fileProblem(file) {
      if (!file) { return ''; }
      if (!/\.(pdf|jpe?g|png)$/i.test(file.name)) { return FILE_TYPE_MSG; }
      if (file.size > MAX_FILE) { return FILE_SIZE_MSG; }
      if (file.size <= 0) { return 'The file is empty.'; }
      return '';
    }

    $('#eFile').on('change', function () {
      $(this).removeClass('is-invalid');
      var problem = fileProblem(this.files[0]);
      if (problem) {
        markInvalid(EQ_FIELDS, 'documentfile', problem);
        this.value = '';
      }
    });

    /* Current document of the row being edited (name and "Remove file" checkbox) */
    function showCurrentFile(path) {
      $('#eRemoveFile').prop('checked', false);
      if (path) {
        $('#eCurrentName').text(String(path).split('/').pop());
        $('#eCurrent').prop('hidden', false);
      } else {
        $('#eCurrentName').text('');
        $('#eCurrent').prop('hidden', true);
      }
    }

    /* Balance of the chosen account (late answers are ignored with a request counter) */
    var balReq = 0;

    function clearBalance() {
      balReq++;
      $('#eBalance').val('');
    }

    function toggleBalance() {
      $('#eBalanceGroup').prop('hidden', $('#eType').val() !== 'Drawing');
    }

    function loadBalance() {
      var account = $('#eAccount').val();
      if ($('#eType').val() !== 'Drawing' || !account) { clearBalance(); return; }
      var req = ++balReq;
      api({ action: 'balance', accountid: account, equityid: $('#eId').val() }).done(function (res) {
        if (req !== balReq || !res.success) { return; }
        $('#eBalance').val(res.balance === null ? '' : Number(res.balance).toFixed(2));
      });
    }

    function setEquityTitle() {
      var verb = (parseInt($('#eId').val(), 10) > 0) ? 'Edit ' : 'Add ';
      $('#equityModalTitle').text(verb + $('#eType').val());
    }

    /* Labels follow the type: Capital debits cash and credits equity, Drawing does the opposite */
    function setEquityLabels() {
      var cap = ($('#eType').val() === 'Capital');
      $('#eAccountText').text(cap ? 'Deposit To Account (Debit)' : 'Paid From Account (Credit)');
      $('#eEquityAccText').text(cap ? "Owner's Capital Account (Credit)" : "Owner's Drawing Account (Debit)");
    }

    $('#eType').on('change', function () {
      setEquityTitle();
      setEquityLabels();
      toggleBalance();
      loadBalance();
      // A new row follows the default equity account of the chosen type
      if (parseInt($('#eId').val(), 10) === 0) { setSelect($('#eEquityAcc'), CFG.defaultEquity[$(this).val()] || ''); }
    });
    $('#eAccount').on('change', loadBalance);

    function openEquityAdd(type) {
      if (!CFG.hasAccounts) {
        toastr.warning('Add an active asset account in Chart of Accounts first.');
        return;
      }
      if (!CFG.hasEquityAccounts) {
        toastr.warning("Add an active Equity account (for example Owner's Capital) in Chart of Accounts first.");
        return;
      }
      $('#equityForm')[0].reset();
      clearInvalid(EQ_FIELDS, EQ_FB);
      clearBalance();
      $('#eId').val(0);
      $('#eType').val(type);
      setSelect($('#eHolder'), '');
      setSelect($('#eAccount'), '');
      setSelect($('#eEquityAcc'), CFG.defaultEquity[type] || '');
      $('#eDate').val(TODAY);
      showCurrentFile('');
      toggleBalance();
      setEquityTitle();
      setEquityLabels();
      $('#equityModal').modal('show');
    }

    function openEquityEdit(d) {
      if (!CFG.hasEquityAccounts) {
        toastr.warning("Add an active Equity account (for example Owner's Capital) in Chart of Accounts first.");
        return;
      }
      $('#equityForm')[0].reset();
      clearInvalid(EQ_FIELDS, EQ_FB);
      clearBalance();
      $('#eId').val(d.equityid);
      $('#eType').val(d.equitytype);
      setSelect($('#eHolder'), d.shareholderid);
      setSelect($('#eAccount'), d.accountid);
      // Rows saved before double entry have no journal entry: fall back to the default equity account
      setSelect($('#eEquityAcc'), d.creditaccountid || CFG.defaultEquity[d.equitytype] || '');
      $('#eAmount').val(Number(d.amount).toFixed(2));
      $('#eDate').val(d.equitydate);
      $('#eDesc').val(d.description || '');
      showCurrentFile(d.documentfile);
      toggleBalance();
      setEquityTitle();
      setEquityLabels();
      loadBalance();
      $('#equityModal').modal('show');
    }

    $('#equityForm').on('submit', function (e) {
      e.preventDefault();
      clearInvalid(EQ_FIELDS, EQ_FB);

      var holder    = $('#eHolder').val();
      var account   = $('#eAccount').val();
      var equityAcc = $('#eEquityAcc').val();
      var amount    = parseFloat($('#eAmount').val());
      var date      = $('#eDate').val();
      var file      = $('#eFile')[0].files[0] || null;

      if (!holder)                      { focusField(markInvalid(EQ_FIELDS, 'shareholderid')); return; }
      if (!account)                     { focusField(markInvalid(EQ_FIELDS, 'accountid')); return; }
      if (!equityAcc)                   { focusField(markInvalid(EQ_FIELDS, 'equityaccountid')); return; }
      if (account === equityAcc)        { focusField(markInvalid(EQ_FIELDS, 'equityaccountid', 'The equity account must be different from the cash account.')); return; }
      if (isNaN(amount) || amount <= 0) { focusField(markInvalid(EQ_FIELDS, 'amount')); return; }
      if (!date)                        { focusField(markInvalid(EQ_FIELDS, 'equitydate')); return; }

      var problem = fileProblem(file);
      if (problem) { focusField(markInvalid(EQ_FIELDS, 'documentfile', problem)); return; }

      var fd = new FormData();
      fd.append('action', 'save');
      fd.append('equityid', $('#eId').val());
      fd.append('equitytype', $('#eType').val());
      fd.append('shareholderid', holder);
      fd.append('accountid', account);
      fd.append('equityaccountid', equityAcc);
      fd.append('amount', $('#eAmount').val());
      fd.append('equitydate', date);
      fd.append('description', $.trim($('#eDesc').val()));
      fd.append('removefile', $('#eRemoveFile').is(':checked') ? '1' : '0');
      if (file) { fd.append('documentfile', file); }

      var $btn = $('#btnSaveEquity').prop('disabled', true);
      apiForm(fd).done(function (res) {
        if (res.success) {
          toastr.success(res.message);
          $('#equityModal').modal('hide');
          reloadEquity();
          return;
        }
        if (res.field && EQ_FIELDS[res.field]) {
          focusField(markInvalid(EQ_FIELDS, res.field, res.message));
        }
        toastr.error(res.message);
      }).always(function () { $btn.prop('disabled', false); });
    });

    /* ================= Profit sharing modal (fixed money allocations) ================= */

    var AMT_FB = 'Enter an amount of at least 0.01 for this owner.';
    var ACC_FB = 'Select an investment account for this owner.';

    function psRows() { return $('#psOwners tbody tr.ps-owner'); }

    function psRow(holderId) { return $('#psOwners tbody tr.ps-owner[data-holder="' + String(holderId).replace(/[^0-9]/g, '') + '"]'); }

    function psParticipating() {
      return psRows().filter(function () { return $(this).find('.ps-check').prop('checked'); });
    }

    // Text to whole cents
    function psCents(v) {
      var n = parseFloat(v);
      return isNaN(n) ? 0 : Math.round(n * 100);
    }

    // Equal split in whole cents: the first owners of the list get the extra 0.01 (10,000.00 among 5 = 2,000.00 each)
    function psSplitEqual(total, n) {
      var out = [], base, rem, i;
      if (n <= 0) { return out; }
      base = Math.floor(total / n);
      rem  = total - base * n;
      for (i = 0; i < n; i++) { out.push(base + (i < rem ? 1 : 0)); }
      return out;
    }

    function psOwnersError(message) {
      if (message) { $('#psOwnersFb').text(message).prop('hidden', false); } else { $('#psOwnersFb').text('').prop('hidden', true); }
    }

    function psClearOwnerInvalid() {
      psOwnersError('');
      psRows().each(function () {
        $(this).find('.ps-amt').removeClass('is-invalid').siblings('.invalid-feedback').text(AMT_FB);
        $(this).find('.ps-acc').removeClass('is-invalid').siblings('.invalid-feedback').text(ACC_FB);
      });
    }

    /* Mode: Equal fills the amounts and locks them, Manual lets the user type every amount */
    function psIsEqual() { return $('#psMode').val() === 'equal'; }

    function psApplyMode() {
      $('#psOwners .ps-amt').prop('readonly', psIsEqual());
    }

    function psApplyEqual() {
      var $rows = psParticipating();
      var total = psCents($('#psTotal').val());
      var parts = (total > 0) ? psSplitEqual(total, $rows.length) : [];
      $rows.each(function (i) {
        $(this).find('.ps-amt').val(parts.length ? (parts[i] / 100).toFixed(2) : '').removeClass('is-invalid');
      });
    }

    /* Live allocation total and preview (owner, amount, share of the total) */
    function psRefresh() {
      var $rows = psParticipating();
      var names = [], amts = [], allocated = 0;
      $rows.each(function () {
        var c = psCents($(this).find('.ps-amt').val());
        names.push($.trim($(this).find('label').text()));
        amts.push(c);
        allocated += c;
      });

      var total     = psCents($('#psTotal').val());
      var remaining = total - allocated;
      var $sum      = $('#psAllocTotal');
      var balanced  = ($rows.length > 0 && total > 0 && remaining === 0);
      $sum.text('Allocated: ' + fmt(allocated / 100) + ' of ' + fmt(total / 100) + ' | Remaining: ' + fmt(remaining / 100));
      $sum.toggleClass('ps-ok', balanced);
      $sum.toggleClass('ps-bad', $rows.length > 0 && !balanced);

      var $body = $('#psPreview tbody').empty();
      var i;
      if ($rows.length === 0) {
        $body.append($('<tr>').append($('<td>', { colspan: 3, 'class': 'text-muted text-center' }).text('No owner selected.')));
      }
      for (i = 0; i < names.length; i++) {
        $body.append(
          $('<tr>')
            .append($('<td>').text(names[i]))
            .append($('<td>', { 'class': 'text-right' }).text(fmt(amts[i] / 100)))
            .append($('<td>', { 'class': 'text-right' }).text(total > 0 ? fmt(Math.round(amts[i] * 10000 / total) / 100) + '%' : '-'))
        );
      }
      $('#psPrevAmt').text($rows.length ? fmt(allocated / 100) : '-');
      $('#psPrevPct').text($rows.length && total > 0 ? fmt(Math.round(allocated * 10000 / total) / 100) + '%' : '-');
    }

    function psSync() {
      if (psIsEqual()) { psApplyEqual(); }
      psRefresh();
    }

    /* Available Retained Earnings of the chosen account (late answers are ignored with a request counter) */
    var psBalReq = 0;

    function psLoadBalance() {
      var account = $('#psRetained').val();
      var req = ++psBalReq;
      if (!account) {
        $('#psBalance').val('');
        $('#psBalanceGroup').prop('hidden', true);
        return;
      }
      api({ action: 'psbalance', retainedaccountid: account, profitsharingid: $('#psId').val() }).done(function (res) {
        if (req !== psBalReq || !res.success) { return; }
        $('#psBalance').val(res.balance === null ? '' : Number(res.balance).toFixed(2));
        $('#psBalanceGroup').prop('hidden', res.balance === null);
      });
    }

    function psSetTitle() {
      $('#psModalTitle').text((parseInt($('#psId').val(), 10) > 0 ? 'Edit' : 'Add') + ' Profit Sharing');
    }

    function psReset() {
      $('#psForm')[0].reset();
      clearInvalid(PS_FIELDS, PS_FB);
      psClearOwnerInvalid();
      psBalReq++;
      $('#psBalance').val('');
      $('#psBalanceGroup').prop('hidden', true);
      $('#psId').val(0);
      $('#psDate').val(TODAY);
      $('#psMode').val('equal');
      psApplyMode();
      setSelect($('#psRetained'), '');
      psRows().each(function () {
        var $tr = $(this);
        $tr.find('.ps-check').prop('checked', false);
        $tr.find('.ps-amt').val('').prop('disabled', true);
        var $a = $tr.find('.ps-acc').prop('disabled', true);
        setSelect($a, '');
      });
    }

    function openPsAdd() {
      if (!CFG.hasEquityAccounts) {
        toastr.warning('Add an active Equity account (for example Retained Earnings) in Chart of Accounts first.');
        return;
      }
      if (!CFG.hasHolders) {
        toastr.warning('Add a shareholder first.');
        return;
      }
      psReset();
      setSelect($('#psRetained'), CFG.defaultRetained || '');
      psSetTitle();
      psLoadBalance();
      psRefresh();
      $('#psModal').modal('show');
    }

    function openPsEdit(id) {
      if (!CFG.hasEquityAccounts) {
        toastr.warning('Add an active Equity account (for example Retained Earnings) in Chart of Accounts first.');
        return;
      }
      api({ action: 'getps', profitsharingid: id }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        var d = res.data;
        psReset();
        $('#psId').val(d.profitsharingid);
        $('#psDate').val(d.profitsharingdate);
        $('#psTotal').val(Number(d.totalamount).toFixed(2));
        setSelect($('#psRetained'), d.retainedaccountid);
        $('#psDesc').val(d.description || '');
        $.each(d.details, function (i, r) {
          var $tr = psRow(r.shareholderid);
          if (!$tr.length) { return; }
          $tr.find('.ps-check').prop('checked', true);
          $tr.find('.ps-amt').prop('disabled', false).val(Number(r.amount).toFixed(2));
          var $a = $tr.find('.ps-acc').prop('disabled', false);
          setSelect($a, r.investmentaccountid);
        });

        // Saved amounts that match an equal split open in Equal mode, any other split opens in Manual mode
        var $rows = psParticipating();
        var parts = psSplitEqual(psCents(d.totalamount), $rows.length);
        var same  = ($rows.length > 0);
        $rows.each(function (i) { if (psCents($(this).find('.ps-amt').val()) !== parts[i]) { same = false; } });
        $('#psMode').val(same ? 'equal' : 'manual');
        psApplyMode();

        psSetTitle();
        psLoadBalance();
        psRefresh();
        $('#psModal').modal('show');
      });
    }

    /* Owner row: the checkbox enables or clears the amount and the investment account */
    $('#psOwners').on('change', '.ps-check', function () {
      var $tr = $(this).closest('tr');
      var on  = this.checked;
      var $p  = $tr.find('.ps-amt').prop('disabled', !on);
      var $a  = $tr.find('.ps-acc').prop('disabled', !on);
      if (!on) {
        $p.val('').removeClass('is-invalid');
        $a.removeClass('is-invalid');
        setSelect($a, '');
      }
      psOwnersError('');
      psSync();
    });

    $('#psOwners').on('input change', '.ps-amt, .ps-acc', function () {
      $(this).removeClass('is-invalid');
      psOwnersError('');
      psRefresh();
    });

    $('#psTotal').on('input change', function () { $(this).removeClass('is-invalid'); psSync(); });

    $('#psMode').on('change', function () {
      psApplyMode();
      psOwnersError('');
      psSync();
    });

    $('#psRetained').on('change', function () {
      $(this).removeClass('is-invalid');
      psLoadBalance();
    });

    /* Server answer for a field: header fields, the owners block or one cell of an owner row */
    function psServerError(res) {
      var f = res.field || '';
      if (PS_FIELDS[f]) {
        focusField(markInvalid(PS_FIELDS, f, res.message));
        return;
      }
      if (f === 'owners') {
        psParticipating().find('.ps-amt').addClass('is-invalid').siblings('.invalid-feedback').text('');
        psOwnersError(res.message);
        return;
      }
      var m = /^owner(amt|acc):(\d+)$/.exec(f);
      if (m) {
        var $in = psRow(m[2]).find(m[1] === 'amt' ? '.ps-amt' : '.ps-acc');
        $in.addClass('is-invalid').siblings('.invalid-feedback').text(res.message);
        focusField($in);
      }
    }

    $('#psForm').on('submit', function (e) {
      e.preventDefault();
      clearInvalid(PS_FIELDS, PS_FB);
      psClearOwnerInvalid();

      var date      = $('#psDate').val();
      var rawTotal  = parseFloat($('#psTotal').val());
      var retained  = $('#psRetained').val();

      if (!date)                           { focusField(markInvalid(PS_FIELDS, 'profitsharingdate')); return; }
      if (isNaN(rawTotal) || rawTotal <= 0) { focusField(markInvalid(PS_FIELDS, 'totalamount')); return; }
      if (!retained)                       { focusField(markInvalid(PS_FIELDS, 'retainedaccountid')); return; }

      var rows = psParticipating().get();
      if (rows.length === 0) { psOwnersError('Select at least one owner.'); return; }

      var totalCents = psCents($('#psTotal').val());
      var owners = [], allocated = 0, i;
      for (i = 0; i < rows.length; i++) {
        var $tr = $(rows[i]);
        var $p  = $tr.find('.ps-amt');
        var $a  = $tr.find('.ps-acc');
        var pc  = psCents($p.val());
        var acc = $a.val();

        if (pc < 1)  { $p.addClass('is-invalid').siblings('.invalid-feedback').text(AMT_FB); focusField($p); return; }
        if (!acc)    { $a.addClass('is-invalid').siblings('.invalid-feedback').text(ACC_FB); focusField($a); return; }
        if (acc === retained) {
          $a.addClass('is-invalid').siblings('.invalid-feedback').text('The Retained Earnings account must be different from every investment account.');
          focusField($a);
          return;
        }
        allocated += pc;
        owners.push({ shareholderid: $tr.attr('data-holder'), amount: $p.val(), accountid: acc });
      }

      if (allocated !== totalCents) {
        psParticipating().find('.ps-amt').addClass('is-invalid').siblings('.invalid-feedback').text('');
        psOwnersError('The allocations total ' + fmt(allocated / 100) + '. They must equal the distribution total ' + fmt(totalCents / 100) + '.');
        return;
      }

      var bal = $('#psBalance').val();
      if (bal !== '' && totalCents > psCents(bal)) {
        focusField(markInvalid(PS_FIELDS, 'totalamount', 'Amount exceeds the available Retained Earnings balance (' + fmt(bal) + ').'));
        return;
      }

      var $btn = $('#btnSavePs').prop('disabled', true);
      api({
        action: 'saveps',
        profitsharingid: $('#psId').val(),
        profitsharingdate: date,
        totalamount: $('#psTotal').val(),
        retainedaccountid: retained,
        description: $.trim($('#psDesc').val()),
        owners: owners
      }).done(function (res) {
        if (res.success) {
          toastr.success(res.message);
          $('#psModal').modal('hide');
          reloadPs();
          return;
        }
        psServerError(res);
        toastr.error(res.message);
      }).always(function () { $btn.prop('disabled', false); });
    });

    /* ================= Add button (follows the active tab) ================= */
    $('#btnAdd').on('click', function () {
      var type = activeType();
      if (type === 'ProfitSharing') { openPsAdd(); } else { openEquityAdd(type); }
    });

    /* ================= Edit ================= */
    $('#capital, #drawing').on('click', '.btn-edit', function () {
      var d = $(this).closest('table').DataTable().row($(this).closest('tr')).data();
      if (d) { openEquityEdit(d); }
    });

    $('#profitsharing').on('click', '.btn-edit', function () {
      var d = tables.ProfitSharing.row($(this).closest('tr')).data();
      if (d) { openPsEdit(d.profitsharingid); }
    });

    /* ================= Delete (one shared modal) ================= */
    var deleteKind = 'equity';
    var deleteId = 0;

    $('#capital, #drawing').on('click', '.btn-del', function () {
      var d = $(this).closest('table').DataTable().row($(this).closest('tr')).data();
      if (!d) { return; }
      deleteKind = 'equity';
      deleteId = d.equityid;
      $('#delTitle').text('Delete ' + d.equitytype);
      $('#delText').empty().append(
        document.createTextNode('Delete ' + String(d.equitytype).toLowerCase() + ' '),
        $('<b>').text('#' + d.equityid),
        document.createTextNode(' (' + fmt(d.amount) + ', ' + (d.shareholdername || '') + ')? This cannot be undone. Its journal entry' + (d.documentfile ? ' and its document file are' : ' is') + ' removed too.')
      );
      $('#deleteModal').modal('show');
    });

    $('#profitsharing').on('click', '.btn-del', function () {
      var d = tables.ProfitSharing.row($(this).closest('tr')).data();
      if (!d) { return; }
      deleteKind = 'ps';
      deleteId = d.profitsharingid;
      $('#delTitle').text('Delete Profit Sharing');
      $('#delText').empty().append(
        document.createTextNode('Delete profit sharing '),
        $('<b>').text('#' + d.profitsharingid),
        document.createTextNode(' (' + fmt(d.totalamount) + ')? This cannot be undone. Its owner allocations and its journal entry are removed too.')
      );
      $('#deleteModal').modal('show');
    });

    $('#btnConfirmDelete').on('click', function () {
      var $btn = $(this).prop('disabled', true);
      var isPs = (deleteKind === 'ps');
      var data = isPs ? { action: 'deleteps', profitsharingid: deleteId } : { action: 'delete', equityid: deleteId };
      api(data).done(function (res) {
        if (res.success) {
          toastr.success(res.message);
          if (isPs) { reloadPs(); } else { reloadEquity(); }
        } else {
          toastr.error(res.message);
        }
      }).always(function () {
        $('#deleteModal').modal('hide');
        $btn.prop('disabled', false);
      });
    });
</script>
</body>
</html>