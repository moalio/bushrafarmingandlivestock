<?php

declare(strict_types=1);

/**
 * pages/generaljournal.php
 * ---------------------------------------------------------------
 * Bushra Farming and Livestock: General Journal (sidebar > Accounting > General Journal).
 *
 * One page, no views. Filters are a plain GET form, the journal is rendered by PHP.
 * Three AJAX actions (POST, JSON): get, save, delete.
 * Same shell as pages/chartofaccounts.php.
 *
 * Tables and columns expected (single tenant, no agency id anywhere):
 *   journalentries (journalentryid, entrydate, sourcetype, sourceid, description, totalamount)
 *   journallines   (journallineid, journalentryid, accountid, debit, credit, skipbalance)
 *   accounts       (accountid, parentaccountid, code, accountname, accounttype, status, accountrole)
 *   activitylogs   (userid, invoicenumber, action, description, activitydate)   userid must accept NULL
 *   Read-only, shown as derived entries (a missing table or column is logged and skipped):
 *     receipts, payments, expenses, accounttransfers, equity
 *
 * Two kinds of stored entries:
 *   - SYSTEM entries (sourcetype purchase, sale, salereturn, salerefund) are written by other pages: read only here.
 *   - MANUAL entries are created here with sourcetype 'manual' and sourceid 0. Only these can be edited or deleted.
 *     journalentries.sourcetype is a VARCHAR(20), so the new value 'manual' needs no schema change.
 *
 * Derived entries (receipts, payments, expenses, transfers, equity) never write journal lines. They are built
 * in PHP from their own tables (separate queries, merged and sorted in PHP) with the rules of DT_DERIVED.
 *
 * BALANCE SIDE EFFECT: pages/chartofaccounts.php already reads journallines and ignores skipbalance = 1 lines.
 * Manual lines are saved with skipbalance = 0, so they appear in the Debit, Credit and Balance columns there
 * automatically. chartofaccounts.php is not touched.
 *
 * NO LOGIN for now: this page does not check a session or a permission.
 * When login returns, call the auth helpers of ../db.php right after the
 * "NO LOGIN" marker in the request flow below (and pass the user id to dt_log_journal()).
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

const DT_MAX_DESC    = 255;
const DT_MIN_LINES   = 2;
const DT_MAX_LINES   = 50;
const DT_ENTRY_CAP   = 2000;
const DT_MAX_CENTS   = 99999999999; // 999999999.99

const DT_LOGO_FILE = 'bushrofarmingandlivestocklogo.png'; // preferred logo file name
const DT_LOGO_DIRS = ['uploads', 'assets', 'images'];     // folders next to pages/ searched for the logo (in this order)

/** Account types, in optgroup order. */
const DT_ACC_TYPES = ['Assets', 'Liability', 'Equity', 'Revenue', 'Expense'];

/** Source filter (key => label). Keys after 'manual' are derived entries. */
const DT_SOURCES = [
    'all'        => 'All',
    'purchase'   => 'Purchase',
    'sale'       => 'Sale',
    'salereturn' => 'Sale return',
    'salerefund' => 'Sale refund',
    'manual'     => 'Manual',
    'receipt'    => 'Receipt',
    'payment'    => 'Payment',
    'expense'    => 'Expense',
    'transfer'   => 'Transfer',
    'equity'     => 'Equity',
];

/** Source types stored in journalentries. */
const DT_STORED_TYPES = ['purchase', 'sale', 'salereturn', 'salerefund', 'manual'];

/**
 * DERIVED ENTRY RULES (fixed whitelist, never user input).
 * Per kind: table, id / date / amount / description columns, entry number prefix, label,
 * and which account is debited (dr) and credited (cr):
 *   'col:<column>'  = the account id stored in that column of the row
 *   'role:<role>'   = the account with that accounts.accountrole (the first one, lowest id)
 * 'flip' = [column, value]: when the column has that value, debit and credit are swapped.
 * 'only' = values of that column that produce an entry (others are skipped and logged).
 *
 *   receipt:  Dr receipts.accountid            Cr role receivable
 *   payment:  Dr role payable                  Cr payments.accountid
 *   expense:  Dr expenses.expenseaccountid     Cr expenses.paidfromaccountid
 *   transfer: Dr toaccountid                   Cr fromaccountid
 *   equity:   Capital: Dr equity.accountid, Cr role opening_equity; Drawing: the reverse
 */
const DT_DERIVED = [
    'receipt'  => ['table' => 'receipts', 'id' => 'receiptid', 'date' => 'receiptdate', 'amount' => 'amount', 'desc' => 'note', 'prefix' => 'REC', 'label' => 'Receipt', 'dr' => 'col:accountid', 'cr' => 'role:receivable'],
    'payment'  => ['table' => 'payments', 'id' => 'paymentid', 'date' => 'paymentdate', 'amount' => 'amount', 'desc' => 'note', 'prefix' => 'PAY', 'label' => 'Payment', 'dr' => 'role:payable', 'cr' => 'col:accountid'],
    'expense'  => ['table' => 'expenses', 'id' => 'expenseid', 'date' => 'expensedate', 'amount' => 'amount', 'desc' => 'description', 'prefix' => 'EXP', 'label' => 'Expense', 'dr' => 'col:expenseaccountid', 'cr' => 'col:paidfromaccountid'],
    'transfer' => ['table' => 'accounttransfers', 'id' => 'transferid', 'date' => 'transferdate', 'amount' => 'amount', 'desc' => 'description', 'prefix' => 'TRF', 'label' => 'Transfer', 'dr' => 'col:toaccountid', 'cr' => 'col:fromaccountid'],
    'equity'   => ['table' => 'equity', 'id' => 'equityid', 'date' => 'equitydate', 'amount' => 'amount', 'desc' => 'description', 'prefix' => 'EQ', 'label' => 'Equity', 'dr' => 'col:accountid', 'cr' => 'role:opening_equity', 'flip' => ['equitytype', 'Drawing'], 'only' => ['equitytype', ['Capital', 'Drawing']]],
];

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
 * Format an amount: 2 decimals, thousands separator, never "-0.00".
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
 * Amount in cents for display: empty text for zero (the unused side of a line).
 *
 * @param int $cents Amount in cents.
 *
 * @return string "1,234.50" or an empty string.
 */
function dt_cents_cell(int $cents): string
{
    return $cents === 0 ? '' : dt_money($cents / 100);
}

/**
 * Amount in cents as a plain decimal string for a DECIMAL column: 12345 => "123.45".
 *
 * @param int $cents Amount in cents (not negative).
 *
 * @return string Decimal text.
 */
function dt_cents_str(int $cents): string
{
    return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
}

/**
 * Database decimal text to cents (database values only, never user input).
 *
 * @param mixed $value Decimal value from the database.
 *
 * @return int Cents.
 */
function dt_db_cents(mixed $value): int
{
    return (int)round((float)$value * 100);
}

/**
 * Whether a string is a real date in Y-m-d format.
 *
 * @param string $s Text.
 *
 * @return bool True when valid.
 */
function dt_valid_date(string $s): bool
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);

    return $d !== false && $d->format('Y-m-d') === $s;
}

/**
 * Edit and Delete buttons of a manual entry.
 *
 * @return string Button markup.
 */
function dt_action_buttons(): string
{
    return '<button type="button" class="btn btn-primary act-btn btn-edit" title="Edit" aria-label="Edit journal entry"><i class="fas fa-edit" aria-hidden="true"></i></button> '
        . '<button type="button" class="btn btn-danger act-btn btn-del" title="Delete" aria-label="Delete journal entry"><i class="fas fa-trash" aria-hidden="true"></i></button>';
}

/**
 * Whether a database error means "table or column does not exist" (SQLSTATE 42S02 / 42S22).
 *
 * @param PDOException $e Exception.
 *
 * @return bool True when missing.
 */
function dt_is_missing(PDOException $e): bool
{
    return in_array($e->getCode(), ['42S02', '42S22'], true);
}

/* ================================================================
 * 3. SHARED BUSINESS RULES (input, accounts, locking, log)
 * ============================================================== */

/**
 * Strict amount parse: "12", "12.5", "12.50" (1 to 9 integer digits, 0 to 2 decimals) to cents.
 * Empty (null or "") counts as 0. Floats are never used.
 *
 * @param mixed  $value Posted value.
 * @param int    $index Line index (0 based), for the message.
 * @param string $label "debit" or "credit".
 *
 * @return int Cents.
 *
 * @throws DtFail On a malformed amount.
 */
function dt_parse_amount(mixed $value, int $index, string $label): int
{
    if ($value === null || $value === '') {
        return 0;
    }
    if (is_int($value)) {
        $value = (string)$value;
    }
    if (!is_string($value)) {
        throw new DtFail('Line ' . ($index + 1) . ': invalid ' . $label . ' amount.', false, 'line:' . $index);
    }
    $value = trim($value);
    if ($value === '') {
        return 0;
    }
    if (preg_match('/^\d{1,9}(\.\d{1,2})?$/', $value) !== 1) {
        throw new DtFail('Line ' . ($index + 1) . ': invalid ' . $label . ' amount (maximum 9 digits and 2 decimals).', false, 'line:' . $index);
    }
    $parts = explode('.', $value);

    return (int)$parts[0] * 100 + (int)substr(($parts[1] ?? '') . '00', 0, 2);
}

/**
 * Read and validate the posted entry fields (used by save, before the transaction).
 *
 * @return array{id:int,date:string,desc:string,total:int,lines:list<array{accountid:int,debit:int,credit:int}>} Clean fields.
 *
 * @throws DtFail On invalid input.
 */
function dt_read_entry_input(): array
{
    $id   = max(0, (int)($_POST['journalentryid'] ?? 0));
    $date = trim((string)($_POST['entrydate'] ?? ''));
    $desc = trim((string)($_POST['description'] ?? ''));

    if ($date === '') {
        throw new DtFail('Date is required.', false, 'entrydate');
    }
    if (!dt_valid_date($date)) {
        throw new DtFail('Invalid date.', false, 'entrydate');
    }
    if ($desc === '') {
        throw new DtFail('Description is required.', false, 'description');
    }
    if (mb_strlen($desc) > DT_MAX_DESC) {
        throw new DtFail('The description is too long (maximum ' . DT_MAX_DESC . ' characters).', false, 'description');
    }

    $raw     = $_POST['lines'] ?? '';
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($decoded) || !array_is_list($decoded)) {
        throw new DtFail('Invalid journal lines.', false, 'lines');
    }
    $count = count($decoded);
    if ($count < DT_MIN_LINES || $count > DT_MAX_LINES) {
        throw new DtFail('A journal entry needs between ' . DT_MIN_LINES . ' and ' . DT_MAX_LINES . ' lines.', false, 'lines');
    }

    $lines  = [];
    $debit  = 0;
    $credit = 0;
    foreach ($decoded as $i => $l) {
        if (!is_array($l) || !array_key_exists('accountid', $l) || !array_key_exists('debit', $l) || !array_key_exists('credit', $l)) {
            throw new DtFail('Invalid journal lines.', false, 'lines');
        }
        $acc = $l['accountid'];
        if (!(is_int($acc) || (is_string($acc) && ctype_digit($acc))) || (int)$acc <= 0) {
            throw new DtFail('Line ' . ($i + 1) . ': select an account.', false, 'line:' . $i);
        }
        $d = dt_parse_amount($l['debit'], $i, 'debit');
        $c = dt_parse_amount($l['credit'], $i, 'credit');
        if ($d > 0 && $c > 0) {
            throw new DtFail('Line ' . ($i + 1) . ': fill either debit or credit, not both.', false, 'line:' . $i);
        }
        if ($d === 0 && $c === 0) {
            throw new DtFail('Line ' . ($i + 1) . ': enter a debit or a credit amount.', false, 'line:' . $i);
        }
        $lines[] = ['accountid' => (int)$acc, 'debit' => $d, 'credit' => $c];
        $debit  += $d;
        $credit += $c;
    }

    if ($debit !== $credit) {
        throw new DtFail('Total debit must equal total credit.', false, 'lines');
    }
    if ($debit <= 0) {
        throw new DtFail('The entry total must be greater than zero.', false, 'lines');
    }
    if ($debit > DT_MAX_CENTS) {
        throw new DtFail('The entry total is too large.', false, 'lines');
    }

    return ['id' => $id, 'date' => $date, 'desc' => $desc, 'total' => $debit, 'lines' => $lines];
}

/**
 * Check that every line account exists, is ON and is a leaf (locks the accounts FOR UPDATE). Call inside a transaction.
 *
 * @param PDO                                                    $pdo   Connection.
 * @param list<array{accountid:int,debit:int,credit:int}> $lines Clean lines.
 *
 * @return void
 *
 * @throws DtFail When an account is not allowed.
 */
function dt_check_line_accounts(PDO $pdo, array $lines): void
{
    $ids    = array_values(array_unique(array_column($lines, 'accountid')));
    $ph     = [];
    $ph2    = [];
    $params = [];
    $param2 = [];
    foreach ($ids as $k => $accId) {
        $ph[]            = ':a' . $k;
        $params['a' . $k] = $accId;
        $ph2[]           = ':c' . $k;
        $param2['c' . $k] = $accId;
    }

    $status = [];
    foreach (dt_q($pdo, 'SELECT accountid, status FROM accounts WHERE accountid IN (' . implode(',', $ph) . ') FOR UPDATE', $params)->fetchAll() as $r) {
        $status[(int)$r['accountid']] = (string)$r['status'];
    }
    $groups = [];
    foreach (dt_q($pdo, 'SELECT DISTINCT parentaccountid FROM accounts WHERE parentaccountid IN (' . implode(',', $ph2) . ')', $param2)->fetchAll() as $r) {
        $groups[(int)$r['parentaccountid']] = true;
    }

    foreach ($lines as $i => $l) {
        $accId = $l['accountid'];
        if (!isset($status[$accId])) {
            throw new DtFail('Line ' . ($i + 1) . ': the account does not exist.', false, 'line:' . $i);
        }
        if ($status[$accId] !== 'ON') {
            throw new DtFail('Line ' . ($i + 1) . ': the account is inactive.', false, 'line:' . $i);
        }
        if (isset($groups[$accId])) {
            throw new DtFail('Line ' . ($i + 1) . ': the account is a group; choose one of its sub-accounts.', false, 'line:' . $i);
        }
    }
}

/**
 * Load and lock (FOR UPDATE) a journal entry. Call inside a transaction.
 *
 * @param PDO $pdo     Connection.
 * @param int $entryId Entry id.
 *
 * @return array<string,mixed>|null Entry row or null when it does not exist.
 */
function dt_lock_entry(PDO $pdo, int $entryId): ?array
{
    $row = dt_q(
        $pdo,
        'SELECT journalentryid, entrydate, sourcetype, sourceid, description, totalamount
           FROM journalentries WHERE journalentryid = :id FOR UPDATE',
        ['id' => $entryId]
    )->fetch();

    return is_array($row) ? $row : null;
}

/**
 * Insert the lines of a manual entry (skipbalance = 0 on every line).
 *
 * @param PDO                                                    $pdo     Connection.
 * @param int                                                    $entryId Entry id.
 * @param list<array{accountid:int,debit:int,credit:int}> $lines   Clean lines.
 *
 * @return void
 */
function dt_insert_lines(PDO $pdo, int $entryId, array $lines): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO journallines (journalentryid, accountid, debit, credit, skipbalance)
         VALUES (:e, :a, :d, :c, 0)'
    );
    foreach ($lines as $l) {
        $stmt->execute(['e' => $entryId, 'a' => $l['accountid'], 'd' => dt_cents_str($l['debit']), 'c' => dt_cents_str($l['credit'])]);
    }
}

/**
 * Write a journal activity row (call before commit). Without login the user is unknown: userid is NULL.
 *
 * @param PDO    $pdo           Connection.
 * @param string $action        Add | Update | Delete.
 * @param string $text          Description.
 * @param string $invoiceNumber Entry number (JE-<id>).
 *
 * @return void
 */
function dt_log_journal(PDO $pdo, string $action, string $text, string $invoiceNumber): void
{
    dt_q(
        $pdo,
        'INSERT INTO activitylogs (userid, invoicenumber, action, description, activitydate)
         VALUES (NULL, :n, :a, :d, NOW())',
        ['n' => $invoiceNumber, 'a' => $action, 'd' => mb_substr($text, 0, 255)]
    );
}

/* ================================================================
 * 4. AJAX ACTIONS (one small function per action)
 * ============================================================== */

/**
 * Lines of one manual entry for the edit modal.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When not found or not manual.
 */
function dt_act_get(PDO $pdo): array
{
    $entryId = max(0, (int)($_POST['journalentryid'] ?? 0));
    $entry   = dt_q(
        $pdo,
        'SELECT journalentryid, entrydate, sourcetype, description FROM journalentries WHERE journalentryid = :id',
        ['id' => $entryId]
    )->fetch();
    if (!is_array($entry)) {
        throw new DtFail('Journal entry not found.');
    }
    if ((string)$entry['sourcetype'] !== 'manual') {
        throw new DtFail('System entries cannot be edited here.');
    }

    $out = [];
    $rows = dt_q(
        $pdo,
        'SELECT accountid, debit, credit FROM journallines WHERE journalentryid = :id
          ORDER BY (debit > 0) DESC, journallineid ASC',
        ['id' => $entryId]
    )->fetchAll();
    foreach ($rows as $r) {
        $d     = dt_db_cents($r['debit']);
        $c     = dt_db_cents($r['credit']);
        $out[] = ['accountid' => (int)$r['accountid'], 'debit' => $d > 0 ? dt_cents_str($d) : '', 'credit' => $c > 0 ? dt_cents_str($c) : ''];
    }

    return [
        'success' => true,
        'entry'   => ['id' => (int)$entry['journalentryid'], 'date' => (string)$entry['entrydate'], 'description' => (string)$entry['description']],
        'lines'   => $out,
    ];
}

/**
 * Add (id = 0) or edit a manual entry (one transaction).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On invalid input or a broken rule.
 */
function dt_act_save(PDO $pdo): array
{
    $d = dt_read_entry_input();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        if ($d['id'] > 0) {
            $current = dt_lock_entry($pdo, $d['id']);
            if ($current === null) {
                throw new DtFail('Journal entry not found.');
            }
            if ((string)$current['sourcetype'] !== 'manual') {
                throw new DtFail('System entries cannot be edited here.');
            }
        }

        dt_check_line_accounts($pdo, $d['lines']);
        $total = dt_cents_str($d['total']);

        if ($d['id'] > 0) {
            dt_q(
                $pdo,
                'UPDATE journalentries SET entrydate = :dt, description = :ds, totalamount = :t WHERE journalentryid = :id',
                ['dt' => $d['date'], 'ds' => $d['desc'], 't' => $total, 'id' => $d['id']]
            );
            dt_q($pdo, 'DELETE FROM journallines WHERE journalentryid = :id', ['id' => $d['id']]);
            dt_insert_lines($pdo, $d['id'], $d['lines']);
            dt_log_journal($pdo, 'Update', 'Journal entry updated: JE-' . $d['id'] . ' ' . $d['desc'], 'JE-' . $d['id']);

            return ['success' => true, 'message' => 'Journal entry updated successfully.'];
        }

        dt_q(
            $pdo,
            "INSERT INTO journalentries (entrydate, sourcetype, sourceid, description, totalamount)
             VALUES (:dt, 'manual', 0, :ds, :t)",
            ['dt' => $d['date'], 'ds' => $d['desc'], 't' => $total]
        );
        $newId = (int)$pdo->lastInsertId();
        dt_insert_lines($pdo, $newId, $d['lines']);
        dt_log_journal($pdo, 'Add', 'Journal entry added: JE-' . $newId . ' ' . $d['desc'], 'JE-' . $newId);

        return ['success' => true, 'message' => 'Journal entry added successfully.'];
    });
}

/**
 * Delete a manual entry and its lines (one transaction).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When not found or not manual.
 */
function dt_act_delete(PDO $pdo): array
{
    $entryId = max(0, (int)($_POST['journalentryid'] ?? 0));

    return dt_transaction(static function (PDO $pdo) use ($entryId): array {
        $entry = dt_lock_entry($pdo, $entryId);
        if ($entry === null) {
            throw new DtFail('Journal entry not found.');
        }
        if ((string)$entry['sourcetype'] !== 'manual') {
            throw new DtFail('System entries cannot be deleted here.', true);
        }

        dt_q($pdo, 'DELETE FROM journallines WHERE journalentryid = :id', ['id' => $entryId]);
        dt_q($pdo, 'DELETE FROM journalentries WHERE journalentryid = :id', ['id' => $entryId]);
        dt_log_journal($pdo, 'Delete', 'Journal entry deleted: JE-' . $entryId . ' ' . $entry['description'], 'JE-' . $entryId);

        return ['success' => true, 'message' => 'Journal entry deleted successfully.'];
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

    $handlers = ['get' => 'dt_act_get', 'save' => 'dt_act_save', 'delete' => 'dt_act_delete'];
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
        dt_log_error('[journal ' . $action . '] ' . dt_describe_throwable($e));
        dt_json(dt_fail('Server error. Please try again.'), 500);
    } catch (Throwable $e) {
        dt_log_error('[journal ' . $action . '] ' . dt_describe_throwable($e));
        dt_json(dt_fail('Server error. Please try again.'), 500);
    }
}

/* ================================================================
 * 5. PAGE DATA (accounts, stored entries, derived entries)
 * ============================================================== */

/**
 * All accounts keyed by id (ordered by id).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<int,array<string,mixed>> Accounts.
 */
function dt_load_accounts(PDO $pdo): array
{
    $out = [];
    $rows = dt_q(
        $pdo,
        'SELECT accountid, parentaccountid, code, accountname, accounttype, status, accountrole FROM accounts ORDER BY accountid'
    )->fetchAll();
    foreach ($rows as $r) {
        $out[(int)$r['accountid']] = $r;
    }

    return $out;
}

/**
 * Account tree order with levels (natural code order, any depth).
 *
 * @param array<int,array<string,mixed>> $accounts Accounts keyed by id.
 *
 * @return list<array{account:array<string,mixed>,level:int}> Accounts in tree order.
 */
function dt_account_tree(array $accounts): array
{
    $rows = array_values($accounts);
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));

    $kids = [];
    foreach ($rows as $r) {
        $p = $r['parentaccountid'] === null ? 0 : (int)$r['parentaccountid'];
        if ($p !== 0 && !isset($accounts[$p])) {
            $p = 0; // orphan: shown at the top level
        }
        $kids[$p][] = $r;
    }

    $out  = [];
    $walk = static function (int $parentId, int $level) use (&$walk, &$kids, &$out): void {
        foreach ($kids[$parentId] ?? [] as $r) {
            $out[] = ['account' => $r, 'level' => $level];
            $walk((int)$r['accountid'], $level + 1);
        }
    };
    $walk(0, 0);

    return $out;
}

/**
 * Build one journal line.
 *
 * @param array<int,array<string,mixed>> $accounts Accounts keyed by id.
 * @param int                            $accId    Account id.
 * @param int                            $debit    Debit in cents.
 * @param int                            $credit   Credit in cents.
 * @param bool                           $skip     skipbalance flag.
 * @param int                            $lineId   journallineid (0 for derived lines).
 *
 * @return array<string,mixed> Line.
 */
function dt_make_line(array $accounts, int $accId, int $debit, int $credit, bool $skip, int $lineId): array
{
    $a = $accounts[$accId] ?? null;

    return [
        'lid'    => $lineId,
        'code'   => $a !== null ? (string)$a['code'] : '',
        'name'   => $a !== null ? (string)$a['accountname'] : 'Account #' . $accId,
        'debit'  => $debit,
        'credit' => $credit,
        'skip'   => $skip,
    ];
}

/**
 * Stored entries (journalentries + journallines) in the filter. A missing table or column is logged and counts as none.
 *
 * @param PDO                            $pdo       Connection.
 * @param array<int,array<string,mixed>> $accounts Accounts keyed by id.
 * @param string                         $from      Y-m-d.
 * @param string                         $to        Y-m-d.
 * @param string                         $source    Source filter key.
 * @param int                            $accountId Account filter (0 = all).
 *
 * @return list<array<string,mixed>> Entries (not yet capped).
 *
 * @throws PDOException On a database error other than a missing table or column.
 */
function dt_load_stored(PDO $pdo, array $accounts, string $from, string $to, string $source, int $accountId): array
{
    if ($source !== 'all' && !in_array($source, DT_STORED_TYPES, true)) {
        return [];
    }

    $sql    = 'SELECT e.journalentryid, e.entrydate, e.sourcetype, e.description, e.totalamount
                 FROM journalentries e
                WHERE e.entrydate BETWEEN :f AND :t';
    $params = ['f' => $from, 't' => $to];
    if ($source !== 'all') {
        $sql             .= ' AND e.sourcetype = :s';
        $params['s']      = $source;
    }
    if ($accountId > 0) {
        $sql         .= ' AND EXISTS (SELECT 1 FROM journallines jl WHERE jl.journalentryid = e.journalentryid AND jl.accountid = :a)';
        $params['a']  = $accountId;
    }
    $sql .= ' ORDER BY e.entrydate DESC, e.journalentryid DESC LIMIT ' . (DT_ENTRY_CAP + 1);

    try {
        $rows  = dt_q($pdo, $sql, $params)->fetchAll();
        $lines = [];
        $ids   = array_map(static fn (array $r): int => (int)$r['journalentryid'], $rows);
        foreach (array_chunk($ids, 500) as $chunk) {
            $ph = [];
            $p2 = [];
            foreach ($chunk as $k => $id) {
                $ph[]        = ':e' . $k;
                $p2['e' . $k] = $id;
            }
            $found = dt_q(
                $pdo,
                'SELECT journallineid, journalentryid, accountid, debit, credit, skipbalance
                   FROM journallines WHERE journalentryid IN (' . implode(',', $ph) . ')',
                $p2
            )->fetchAll();
            foreach ($found as $l) {
                $lines[(int)$l['journalentryid']][] = dt_make_line(
                    $accounts,
                    (int)$l['accountid'],
                    dt_db_cents($l['debit']),
                    dt_db_cents($l['credit']),
                    (int)$l['skipbalance'] === 1,
                    (int)$l['journallineid']
                );
            }
        }
    } catch (PDOException $e) {
        if (dt_is_missing($e)) {
            dt_log_error('[journal stored] skipped journalentries/journallines: ' . dt_describe_throwable($e));

            return [];
        }
        throw $e;
    }

    $out = [];
    foreach ($rows as $r) {
        $id = (int)$r['journalentryid'];
        $ls = $lines[$id] ?? [];
        /* debit lines first, then credit lines, then by line id */
        usort($ls, static fn (array $a, array $b): int => [$a['debit'] > 0 ? 0 : 1, $a['lid']] <=> [$b['debit'] > 0 ? 0 : 1, $b['lid']]);
        $type  = (string)$r['sourcetype'];
        $out[] = [
            'key'     => 'je-' . $id,
            'id'      => $id,
            'group'   => 0,
            'date'    => (string)$r['entrydate'],
            'no'      => 'JE-' . $id,
            'src'     => $type,
            'derived' => false,
            'manual'  => $type === 'manual',
            'desc'    => (string)$r['description'],
            'total'   => dt_db_cents($r['totalamount']),
            'lines'   => $ls,
        ];
    }

    return $out;
}

/**
 * Resolve one side (debit or credit) of a derived entry (see DT_DERIVED).
 *
 * @param string              $spec  'col:<column>' or 'role:<role>'.
 * @param array<string,mixed> $row   Source row.
 * @param array<string,int>   $roles Account id per accountrole.
 *
 * @return int|null Account id, or null when it cannot be resolved.
 */
function dt_derived_account(string $spec, array $row, array $roles): ?int
{
    static $logged = [];

    if (str_starts_with($spec, 'col:')) {
        $id = (int)($row[substr($spec, 4)] ?? 0);

        return $id > 0 ? $id : null;
    }
    $role = substr($spec, 5);
    if (!isset($roles[$role])) {
        if (!isset($logged[$role])) {
            $logged[$role] = true;
            dt_log_error('[journal derived] no account with accountrole ' . $role . ': derived entries that need it are skipped');
        }

        return null;
    }

    return $roles[$role];
}

/**
 * Derived entries (receipts, payments, expenses, transfers, equity) in the filter, with the rules of DT_DERIVED.
 * A missing table or column is logged and skipped; an entry whose account cannot be resolved is logged and skipped.
 *
 * @param PDO                            $pdo       Connection.
 * @param array<int,array<string,mixed>> $accounts Accounts keyed by id.
 * @param string                         $from      Y-m-d.
 * @param string                         $to        Y-m-d.
 * @param string                         $source    Source filter key.
 * @param int                            $accountId Account filter (0 = all).
 *
 * @return list<array<string,mixed>> Entries (not yet capped).
 *
 * @throws PDOException On a database error other than a missing table or column.
 */
function dt_load_derived(PDO $pdo, array $accounts, string $from, string $to, string $source, int $accountId): array
{
    $roles = [];
    foreach ($accounts as $a) {
        $role = (string)($a['accountrole'] ?? '');
        if ($role !== '' && !isset($roles[$role])) {
            $roles[$role] = (int)$a['accountid'];
        }
    }

    $out   = [];
    $group = 0;
    foreach (DT_DERIVED as $kind => $rule) {
        $group++;
        if ($source !== 'all' && $source !== $kind) {
            continue;
        }

        $cols = [$rule['id'], $rule['date'], $rule['amount'], $rule['desc']];
        foreach (['dr', 'cr'] as $side) {
            if (str_starts_with($rule[$side], 'col:')) {
                $cols[] = substr($rule[$side], 4);
            }
        }
        if (isset($rule['flip'])) {
            $cols[] = $rule['flip'][0];
        }
        $select = implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', array_values(array_unique($cols))));

        try {
            $rows = dt_q(
                $pdo,
                "SELECT {$select} FROM `{$rule['table']}`
                  WHERE DATE(`{$rule['date']}`) BETWEEN :f AND :t
                  ORDER BY `{$rule['date']}` DESC, `{$rule['id']}` DESC LIMIT " . (DT_ENTRY_CAP + 1),
                ['f' => $from, 't' => $to]
            )->fetchAll();
        } catch (PDOException $e) {
            if (dt_is_missing($e)) {
                dt_log_error('[journal derived] skipped ' . $rule['table'] . ': ' . dt_describe_throwable($e));
                continue;
            }
            throw $e;
        }

        foreach ($rows as $r) {
            $id     = (int)$r[$rule['id']];
            $amount = dt_db_cents($r[$rule['amount']]);
            if ($amount <= 0) {
                continue;
            }
            if (isset($rule['only']) && !in_array((string)($r[$rule['only'][0]] ?? ''), $rule['only'][1], true)) {
                dt_log_error('[journal derived] ' . $rule['table'] . ' #' . $id . ' skipped: unknown ' . $rule['only'][0]);
                continue;
            }
            $dr = dt_derived_account($rule['dr'], $r, $roles);
            $cr = dt_derived_account($rule['cr'], $r, $roles);
            if ($dr === null || $cr === null) {
                dt_log_error('[journal derived] ' . $rule['table'] . ' #' . $id . ' skipped: account missing');
                continue;
            }
            if (isset($rule['flip']) && (string)($r[$rule['flip'][0]] ?? '') === $rule['flip'][1]) {
                [$dr, $cr] = [$cr, $dr];
            }
            if ($accountId > 0 && $dr !== $accountId && $cr !== $accountId) {
                continue;
            }
            $desc  = trim((string)($r[$rule['desc']] ?? ''));
            $out[] = [
                'key'     => $kind . '-' . $id,
                'id'      => $id,
                'group'   => $group,
                'date'    => substr((string)$r[$rule['date']], 0, 10),
                'no'      => $rule['prefix'] . '-' . $id,
                'src'     => $kind,
                'derived' => true,
                'manual'  => false,
                'desc'    => $desc !== '' ? $desc : $rule['label'],
                'total'   => $amount,
                'lines'   => [
                    dt_make_line($accounts, $dr, $amount, 0, false, 0),
                    dt_make_line($accounts, $cr, 0, $amount, false, 0),
                ],
            ];
        }
    }

    return $out;
}

/**
 * Build the journal view: stored and derived entries merged, sorted (date DESC, stored first, id DESC), capped, totalled.
 *
 * @param PDO                            $pdo       Connection.
 * @param array<int,array<string,mixed>> $accounts Accounts keyed by id.
 * @param string                         $from      Y-m-d.
 * @param string                         $to        Y-m-d.
 * @param string                         $source    Source filter key.
 * @param int                            $accountId Account filter (0 = all).
 *
 * @return array{entries:list<array<string,mixed>>,capped:bool,debit:int,credit:int} View data.
 */
function dt_build_journal_view(PDO $pdo, array $accounts, string $from, string $to, string $source, int $accountId): array
{
    $entries = array_merge(
        dt_load_stored($pdo, $accounts, $from, $to, $source, $accountId),
        dt_load_derived($pdo, $accounts, $from, $to, $source, $accountId)
    );
    usort($entries, static fn (array $a, array $b): int => [$b['date'], $a['group'], $b['id']] <=> [$a['date'], $b['group'], $a['id']]);

    $capped = count($entries) > DT_ENTRY_CAP;
    if ($capped) {
        $entries = array_slice($entries, 0, DT_ENTRY_CAP);
    }

    $debit  = 0;
    $credit = 0;
    foreach ($entries as $en) {
        foreach ($en['lines'] as $l) {
            $debit  += $l['debit'];
            $credit += $l['credit'];
        }
    }

    return ['entries' => $entries, 'capped' => $capped, 'debit' => $debit, 'credit' => $credit];
}

/* ================================================================
 * 6. HTML SHELL (same look as chartofaccounts.php): CSS, head, topbar, sidebar, footer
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
.form-control.is-invalid { border-color: var(--danger); background-image: none; padding-right: 10px; }
.form-control.is-invalid:focus { box-shadow: 0 0 0 2px rgba(157, 29, 34, 0.3); }
.invalid-feedback { color: var(--danger); font-size: 13px; font-weight: 500; }
label { color: var(--heading); font-weight: 500; font-size: 14px; }
label .req { color: var(--danger); }

/* ===== Badges ===== */
.badge { display: inline-block; padding: 2px 8px; font-size: 12.5px; font-weight: 600; line-height: 1.5; color: #ffffff; background: var(--muted); border-radius: 0; }
.badge.st-active { background: var(--brand-accent-dark); }
.badge.st-inactive { background: #6c757d; }

/* ===== Modals ===== */
.modal-content { border: 0; border-radius: 0; box-shadow: 0 8px 24px rgba(0, 0, 0, 0.25); }
.modal-header { background: var(--brand-primary); color: #ffffff; border-radius: 0; border-bottom: 0; padding: 10px 20px; }
.modal-header .modal-title { color: #ffffff; font-size: 16px; font-weight: 500; margin: 0; }
.modal-header .close { color: #ffffff; opacity: .9; text-shadow: none; }
.modal-header .close:hover { opacity: 1; color: #ffffff; }
.modal-footer { border-top: 1px solid var(--line); padding: 10px 20px; }

/* ===== General Journal ===== */
.filter-bar { margin-bottom: 16px; }
.filter-bar .form-group { margin-bottom: 10px; }
.sum-strip { display: flex; flex-wrap: wrap; gap: 12px; margin-bottom: 16px; }
.sum-box { flex: 1 1 160px; background: var(--surface); border-left: 4px solid var(--brand-primary); padding: 8px 14px; }
.sum-label { font-size: 13px; color: var(--muted); }
.sum-value { font-size: 18px; font-weight: 600; color: var(--heading); }
.sum-box.sum-ok { border-left-color: var(--brand-accent-dark); }
.sum-box.sum-ok .sum-value { color: var(--brand-accent-dark); }
.sum-box.sum-bad { border-left-color: var(--danger); }
.sum-box.sum-bad .sum-value { color: var(--danger); }
.note { padding: 10px 14px; margin-bottom: 14px; background: rgba(31, 95, 153, 0.08); border-left: 4px solid var(--info); font-size: 14px; }
.note.warn { background: rgba(154, 91, 0, 0.1); border-left-color: var(--warning); }
.je-table { width: 100% !important; font-size: 14px; }
.je-table thead th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); white-space: nowrap; font-weight: 600; }
.je-table td { vertical-align: middle; }
.je-table tr.je-head td { background: var(--surface); font-weight: 600; color: var(--heading); border-top: 2px solid var(--line); }
.je-table tr.je-line td { font-weight: 400; }
.je-table td.acc-cr { padding-left: 36px !important; border-left: 3px solid var(--brand-accent); }
.je-table tfoot td { background: var(--surface); color: var(--brand-primary); font-weight: 600; }
.je-total { font-weight: 400; color: var(--muted); }
.tag-derived, .tag-skip { display: inline-block; margin-left: 6px; font-size: 12px; font-weight: 500; color: var(--muted); }
.tag-derived { padding: 0 6px; border: 1px solid var(--muted); }
.tag-skip { font-style: italic; margin-left: 0; }
.badge.src-purchase { background: var(--info); }
.badge.src-sale { background: var(--brand-accent-dark); }
.badge.src-salereturn { background: var(--warning); }
.badge.src-salerefund { background: var(--brand-primary-dark); }
.badge.src-manual { background: var(--brand-primary); }
.badge.src-receipt, .badge.src-payment, .badge.src-expense, .badge.src-transfer, .badge.src-equity { background: #545b64; }
.je-edit th { font-size: 13px; white-space: nowrap; }
.je-edit td { padding: 4px; vertical-align: middle; }
.je-edit .l-acc { min-width: 220px; }
.je-edit .l-deb, .je-edit .l-cre { min-width: 120px; text-align: right; }
.je-totals { display: flex; flex-wrap: wrap; gap: 8px 24px; justify-content: flex-end; font-weight: 600; margin-top: 10px; }
.je-totals .ok { color: var(--brand-accent-dark); }
.je-totals .bad { color: var(--danger); }
.px150 { width: 150px; }

/* ===== DataTable ===== */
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
.dt-top .dt-len, .dt-top .dt-find { flex: 1 1 0; }
.dt-top .dt-find { text-align: right; }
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
.px36 { width: 36px; } .px60 { width: 60px; } .px110 { width: 110px; } .px120 { width: 120px; } .px140 { width: 140px; }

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
    .dt-top .dt-len { display: none; }
    .dt-top .dt-find { flex: none; }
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

  <!-- CDN: Poppins, Bootstrap 4.6, Font Awesome 5 (content icons), DataTables, Toastr -->
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&amp;display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
  <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap4.min.css">
  <link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.bootstrap4.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/2.1.4/toastr.min.css">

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
        <?php foreach ($p['nav'] as [$key, $label, $icon, $page, $subs]):
            $isAccounting = ($key === 'accounting'); ?>
            <li>
                <?php if ($subs): ?>
                    <button type="button" class="nav-btn" data-sub title="<?= dt_e($label) ?>" aria-expanded="<?= $isAccounting ? 'true' : 'false' ?>" aria-controls="sub-<?= dt_e($key) ?>">
                        <?= dt_icon($icon) ?> <span><?= dt_e($label) ?></span><?= dt_icon('caret') ?>
                    </button>
                    <div class="sub<?= $isAccounting ? ' show' : '' ?>" id="sub-<?= dt_e($key) ?>">
                        <?php foreach ($subs as [$subLabel, $subPage]): ?>
                            <a href="<?= dt_e($subPage) ?>"<?= ($isAccounting && $subPage === $p['activePage']) ? ' class="active" aria-current="page"' : '' ?>><span><?= dt_e($subLabel) ?></span></a>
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
 * 7. PAGE MARKUP
 * ============================================================== */

/**
 * One journal entry: a header row followed by its line rows.
 * The first cell of every row carries data-search text so DataTables search keeps the entry together:
 * a hit on the entry (date, number, source, description) matches all its lines; the header also holds
 * the account names of its lines, so a hit on a line keeps the header row visible.
 *
 * @param array<string,mixed> $en Entry.
 *
 * @return void
 */
function dt_render_entry(array $en): void
{
    $src      = (string)$en['src'];
    $srcLabel = DT_SOURCES[$src] ?? ucfirst($src);
    $accounts = [];
    foreach ($en['lines'] as $l) {
        $accounts[] = trim($l['code'] . ' ' . $l['name']);
    }
    $base       = implode(' ', [$en['date'], $en['no'], $srcLabel, $en['desc']]);
    $headSearch = $base . ' ' . implode(' ', $accounts);
    ?>
                        <tr class="je-head">
                          <td data-search="<?= dt_e($headSearch) ?>"><?= dt_e($en['date']) ?></td>
                          <td><?= dt_e($en['no']) ?></td>
                          <td><span class="badge src-<?= dt_e($src) ?>"><?= dt_e($srcLabel) ?></span><?php if ($en['derived']): ?><span class="tag-derived" title="Not stored in journallines">Derived</span><?php endif; ?></td>
                          <td class="je-total">Entry total: <?= dt_e(dt_money($en['total'] / 100)) ?></td>
                          <td><?= dt_e($en['desc']) ?></td>
                          <td></td>
                          <td></td>
                          <td class="text-center"<?php if ($en['manual']): ?> data-id="<?= (int)$en['id'] ?>" data-no="<?= dt_e($en['no']) ?>" data-desc="<?= dt_e($en['desc']) ?>"<?php endif; ?>><?= $en['manual'] ? dt_action_buttons() : '' ?></td>
                        </tr>
<?php foreach ($en['lines'] as $l): $isCredit = $l['credit'] > 0 && $l['debit'] === 0; ?>
                        <tr class="je-line">
                          <td data-search="<?= dt_e($base) ?>"></td>
                          <td></td>
                          <td></td>
                          <td class="<?= $isCredit ? 'acc-cr' : 'acc-dr' ?>"><?= dt_e(trim($l['code'] . ' ' . $l['name'])) ?></td>
                          <td><?php if ($l['skip']): ?><span class="tag-skip">cash counted elsewhere</span><?php endif; ?></td>
                          <td class="text-right"><?= dt_e(dt_cents_cell($l['debit'])) ?></td>
                          <td class="text-right"><?= dt_e(dt_cents_cell($l['credit'])) ?></td>
                          <td></td>
                        </tr>
<?php endforeach; ?>
<?php
}

/**
 * Filter bar (GET form, no AJAX).
 *
 * @param array<string,string>                              $f        Current filter (from, to, source, account).
 * @param list<array{account:array<string,mixed>,level:int}> $tree     Accounts in tree order.
 *
 * @return void
 */
function dt_view_filters(array $f, array $tree): void
{
    ?>
                <form class="filter-bar" method="get" action="generaljournal.php" aria-label="Journal filters">
                  <div class="form-row align-items-end">
                    <div class="form-group col-6 col-md-2">
                      <label for="fFrom">From date</label>
                      <input type="date" class="form-control" id="fFrom" name="from" value="<?= dt_e($f['from']) ?>">
                    </div>
                    <div class="form-group col-6 col-md-2">
                      <label for="fTo">To date</label>
                      <input type="date" class="form-control" id="fTo" name="to" value="<?= dt_e($f['to']) ?>">
                    </div>
                    <div class="form-group col-6 col-md-2">
                      <label for="fSource">Source</label>
                      <select class="form-control" id="fSource" name="source">
<?php foreach (DT_SOURCES as $key => $label): ?>
                        <option value="<?= dt_e($key) ?>"<?= $f['source'] === $key ? ' selected' : '' ?>><?= dt_e($label) ?></option>
<?php endforeach; ?>
                      </select>
                    </div>
                    <div class="form-group col-6 col-md-3">
                      <label for="fAccount">Account</label>
                      <select class="form-control" id="fAccount" name="account">
                        <option value="0">All accounts</option>
<?php foreach ($tree as $node): $a = $node['account']; ?>
                        <option value="<?= (int)$a['accountid'] ?>"<?= (int)$f['account'] === (int)$a['accountid'] ? ' selected' : '' ?>><?= dt_e(str_repeat("\u{00A0}", $node['level'] * 4) . $a['code'] . ' ' . $a['accountname']) ?></option>
<?php endforeach; ?>
                      </select>
                    </div>
                    <div class="form-group col-12 col-md-3">
                      <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-filter mr-1" aria-hidden="true"></i> Apply</button>
                      <a class="btn btn-secondary btn-sm" href="generaljournal.php"><i class="fas fa-undo mr-1" aria-hidden="true"></i> Reset</a>
                    </div>
                  </div>
                </form>
<?php
}

/**
 * Journal card: header, filters, notes, summary strip and the entries table (or the empty state).
 *
 * @param array<string,mixed>                               $view Output of dt_build_journal_view().
 * @param array<string,string>                              $f    Current filter.
 * @param list<array{account:array<string,mixed>,level:int}> $tree Accounts in tree order.
 *
 * @return void
 */
function dt_view_journal(array $view, array $f, array $tree): void
{
    $diff     = $view['debit'] - $view['credit'];
    $balanced = $diff === 0;
    ?>
        <div class="row">
          <div class="col-12 mb-4">
            <div class="card">
              <div class="card-body">
                <div class="card-head">
                  <h2 class="header-title">Journal Entries</h2>
                  <button type="button" class="btn btn-primary btn-sm" id="btnAdd"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add Journal Entry</button>
                </div>

<?php dt_view_filters($f, $tree); ?>

<?php if ($view['capped']): ?>
                <p class="note warn" role="alert"><i class="fas fa-exclamation-triangle mr-1" aria-hidden="true"></i> Only the first <?= (int)DT_ENTRY_CAP ?> entries are shown. Narrow the dates, source or account to see the rest.</p>
<?php endif; ?>

                <div class="sum-strip" role="group" aria-label="Journal summary">
                  <div class="sum-box"><div class="sum-label">Entries</div><div class="sum-value"><?= (int)count($view['entries']) ?></div></div>
                  <div class="sum-box"><div class="sum-label">Total Debit</div><div class="sum-value"><?= dt_e(dt_money($view['debit'] / 100)) ?></div></div>
                  <div class="sum-box"><div class="sum-label">Total Credit</div><div class="sum-value"><?= dt_e(dt_money($view['credit'] / 100)) ?></div></div>
                  <div class="sum-box <?= $balanced ? 'sum-ok' : 'sum-bad' ?>">
                    <div class="sum-label">Difference</div>
                    <div class="sum-value"><?php if (!$balanced): ?><i class="fas fa-exclamation-triangle mr-1" aria-hidden="true"></i><span class="sr-only">Warning: the journal is not balanced. </span><?php endif; ?><?= dt_e(dt_money($diff / 100)) ?></div>
                  </div>
                </div>

<?php if (!$view['entries']): ?>
                <p class="text-muted mb-0 py-3">No journal entries found for these filters.</p>
<?php else: ?>
                <table id="tblJournal" class="table table-hover table-bordered je-table">
                  <thead>
                    <tr>
                      <th class="px110">Date</th>
                      <th class="px110">Entry #</th>
                      <th class="px140">Source</th>
                      <th>Account</th>
                      <th>Description</th>
                      <th class="text-right px140">Debit</th>
                      <th class="text-right px140">Credit</th>
                      <th class="text-center px120">Action</th>
                    </tr>
                  </thead>
                  <tbody>
<?php foreach ($view['entries'] as $en) { dt_render_entry($en); } ?>
                  </tbody>
                  <tfoot>
                    <tr>
                      <td></td>
                      <td></td>
                      <td></td>
                      <td></td>
                      <td>TOTAL</td>
                      <td class="text-right"><?= dt_e(dt_money($view['debit'] / 100)) ?></td>
                      <td class="text-right"><?= dt_e(dt_money($view['credit'] / 100)) ?></td>
                      <td></td>
                    </tr>
                  </tfoot>
                </table>
<?php endif; ?>
              </div>
            </div>
          </div>
        </div>
<?php
}

/**
 * Error card shown when the journal could not be loaded.
 *
 * @return void
 */
function dt_view_error(): void
{
    ?>
        <div class="row">
          <div class="col-12 mb-4">
            <div class="card">
              <div class="card-body">
                <h2 class="header-title mb-2">Journal Entries</h2>
                <p class="text-danger mb-0">The journal could not be loaded. Please refresh the page.</p>
              </div>
            </div>
          </div>
        </div>
<?php
}

/**
 * Add / edit manual entry modal.
 *
 * @return void
 */
function dt_modal_entry(): void
{
    ?>
  <div class="modal fade" id="entryModal" tabindex="-1" role="dialog" aria-labelledby="entryModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg" role="document">
      <form class="modal-content" id="entryForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="entryModalTitle">Add Journal Entry</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <input type="hidden" id="jId" value="0">
          <div class="form-row">
            <div class="form-group col-md-4">
              <label for="jDate">Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="jDate" required aria-describedby="jDateFb">
              <div class="invalid-feedback" id="jDateFb">Date is required.</div>
            </div>
            <div class="form-group col-md-8">
              <label for="jDesc">Description <span class="req">*</span></label>
              <input type="text" class="form-control" id="jDesc" maxlength="<?= (int)DT_MAX_DESC ?>" required aria-describedby="jDescFb">
              <div class="invalid-feedback" id="jDescFb">Description is required.</div>
            </div>
          </div>

          <div class="table-scroll">
            <table class="table table-bordered je-edit mb-2">
              <thead>
                <tr>
                  <th scope="col">Account</th>
                  <th scope="col" class="text-right px150">Debit</th>
                  <th scope="col" class="text-right px150">Credit</th>
                  <th scope="col" class="text-center px60"><span class="sr-only">Remove</span></th>
                </tr>
              </thead>
              <tbody id="lineBody"></tbody>
            </table>
          </div>
          <button type="button" class="btn btn-secondary btn-sm" id="btnAddLine"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add line</button>

          <div class="je-totals" aria-live="polite">
            <span>Total Debit: <span id="tDebit">0.00</span></span>
            <span>Total Credit: <span id="tCredit">0.00</span></span>
            <span>Difference: <span id="tDiff" class="ok">0.00</span></span>
          </div>
        </div>
        <div class="modal-footer">
          <button type="submit" class="btn btn-success btn-sm" id="btnSaveEntry" disabled><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
<?php
}

/**
 * Delete entry modal.
 *
 * @return void
 */
function dt_modal_delete(): void
{
    ?>
  <div class="modal fade" id="deleteModal" tabindex="-1" role="dialog" aria-labelledby="deleteModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="deleteModalTitle">Delete Journal Entry</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          Delete <b id="delName"></b>? This cannot be undone.
        </div>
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
 * NO LOGIN: nothing is checked here for now (no session, no permission).
 * ============================================================== */

dt_security_headers();

dt_require_login();
dt_require_permission(7, 10);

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
$initial    = mb_strtoupper(mb_substr($userName, 0, 1)) ?: 'A';
$agencyName = 'Bushra Farming and Livestock';
$logoutUrl  = '../index.php';
$logoUrl    = dt_find_logo(DT_LOGO_FILE);
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

/* Filters: dates Y-m-d with from <= to (else the defaults), source from the whitelist, account id. */
$today = date('Y-m-d');
$from  = trim((string)($_GET['from'] ?? ''));
$to    = trim((string)($_GET['to'] ?? ''));
if (!dt_valid_date($from) || !dt_valid_date($to) || $from > $to) {
    $from = date('Y-m-01');
    $to   = $today;
}
$source = (string)($_GET['source'] ?? 'all');
if (!isset(DT_SOURCES[$source])) {
    $source = 'all';
}
$accountFilter = max(0, (int)($_GET['account'] ?? 0));

$view      = ['entries' => [], 'capped' => false, 'debit' => 0, 'credit' => 0];
$tree      = [];
$leafList  = [];
$loadFail  = false;
try {
    $pdo      = dt_pdo();
    $accounts = dt_load_accounts($pdo);
    if (!isset($accounts[$accountFilter])) {
        $accountFilter = 0;
    }
    $tree = dt_account_tree($accounts);
    $view = dt_build_journal_view($pdo, $accounts, $from, $to, $source, $accountFilter);

    /* Active leaf accounts for the manual entry lines, grouped by type in the browser. */
    $hasKids = [];
    foreach ($accounts as $a) {
        if ($a['parentaccountid'] !== null) {
            $hasKids[(int)$a['parentaccountid']] = true;
        }
    }
    $typeOrder = array_flip(DT_ACC_TYPES);
    foreach ($accounts as $a) {
        if ((string)$a['status'] === 'ON' && !isset($hasKids[(int)$a['accountid']]) && isset($typeOrder[(string)$a['accounttype']])) {
            $leafList[] = $a;
        }
    }
    usort($leafList, static fn (array $a, array $b): int => [$typeOrder[(string)$a['accounttype']], 0] <=> [$typeOrder[(string)$b['accounttype']], 0] ?: strnatcmp((string)$a['code'], (string)$b['code']));
} catch (Throwable $e) {
    dt_log_error('[journal view] ' . dt_describe_throwable($e));
    $loadFail = true;
}

$filters = ['from' => $from, 'to' => $to, 'source' => $source, 'account' => (string)$accountFilter];

/**
 * Sidebar: key, label, icon, page, submenu links (label, page). Same menu as pages/chartofaccounts.php,
 * with General Journal under Chart of Accounts. Accounting is open and General Journal is the active link here.
 *
 * @var list<array{0:string,1:string,2:string,3:string,4:list<array{0:string,1:string}>}> $navigation
 */
$navigationOld = [
    ['dashboard',  'Dashboard',  'home',       'dashboard.php',  []],
    ['livestock',  'Livestock',  'livestock',  'livestock.php',  []],
    ['products',   'Products',   'products',   'products.php',   []],
    ['people',     'People',     'people',     'customers.php', [
        ['Customers',    'customers.php'],
        ['Suppliers',    'suppliers.php'],
        ['Shareholders', 'shareholders.php'],
        ['Employees',    'employees.php'],
    ]],
    ['accounting', 'Accounting', 'accounting', 'chartofaccounts.php', [
        ['Chart of Accounts', 'chartofaccounts.php'],
        // ['General Journal',   'generaljournal.php'],
        ['Receipts',          'receipts.php'],
        ['Customer Deposit',  'customerdeposit.php'],
        ['Payments',          'payments.php'],
        ['Expenses',          'expenses.php'],
        ['Account Transfer',  'accounttransfer.php'],
        ["Owner's Equity",    'equity.php'],
        ['Payrolls',          'payrolls.php'],
        ['Assets',            'assets.php'],
        ['General Journal',   'generaljournal.php'],
    ]],
    ['reports',    'Reports',    'reports',    'salesreport.php', [
        ['Sales Report',      'salesreport.php'],
        ['Receipts',          'receiptsreport.php'],
        ['Deposit Report',    'depositreport.php'],
        ['Livestock',         'livestockreport.php'],
        ['Customers',         'customersreport.php'],
        ['Suppliers',         'suppliersreport.php'],
        ['Employees',         'employeesreport.php'],
        ['Shareholders',      'shareholdersreport.php'],
        ['Users',             'usersreport.php'],
        ['Chart of Accounts', 'chartofaccountsreport.php'],
        ['Receipts',          'receiptsreport.php'],
        ['Payments',          'paymentsreport.php'],
        ['Cash Report',       'cashreport.php'],
        ['Expenses',          'expensesreport.php'],
        ['Account Transfer',  'accounttransferreport.php'],
        ['Payrolls',          'payrollsreport.php'],
        ['Assets',            'assetsreport.php'],
        ['Income Statement',  'incomestatement.php'],
        ['Equity Statement',  'equitystatement.php'],
        ['Balance Sheet',     'balancesheet.php'],
        ['Cash Flow',         'cashflow.php'],
    ]],
    ['settings',   'Settings',   'settings',   'settings.php',   []],
];

if (!function_exists('dt_filter_navigation')) {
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

dt_session_start(); // dt_has_permission() needs an active session

/** Same sidebar as pages/dashboard.php (keep both in sync). */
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

// Convert the filtered menu to the tuple format that dt_render_open() already reads.
$navigation = [];
foreach (dt_filter_navigation($allNavigation) as $navItem) {
    $navSubs = [];
    foreach ($navItem['subs'] as $navSub) {
        $navSubs[] = [$navSub['label'], $navSub['page']];
    }
    $navigation[] = [$navItem['key'], $navItem['label'], $navItem['icon'], $navItem['page'], $navSubs];
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

/** @var list<array{0:string,1:string,2:string}> $userMenu label, page, icon (top-right menu) */
dt_session_start(); // dt_has_permission() needs an active session
$userMenu = array_values(array_map(
    static fn (array $m): array => [$m[0], $m[1], $m[2]],
    array_filter(
        [['Users', 'users.php', 'users', 10, 1], ['Activities', 'activities.php', 'activities', 10, 2]],
        static fn (array $m): bool => dt_has_permission($m[3], $m[4])
    )
));
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$page = [
    'nav' => $navigation, 'userMenu' => $userMenu, 'userName' => $userName, 'initial' => $initial,
    'agencyName' => $agencyName, 'logoUrl' => $logoUrl, 'logoutUrl' => $logoutUrl,
    'csrfField' => $csrfField, 'docTitle' => 'General Journal', 'heading' => 'General Journal',
    'sub' => 'Every debit and credit entry of the business, in date order.',
    'activePage' => 'generaljournal.php',
];

/* ---------- Render ---------- */

if ($loadFail) {
    http_response_code(500);
    dt_render_open($page);
    dt_view_error();
    dt_render_close();
    echo "</body>\n</html>";
    exit;
}

dt_render_open($page);
dt_view_journal($view, $filters, $tree);
dt_render_close();
dt_modal_entry();
dt_modal_delete();

$accountOptions = [];
foreach ($leafList as $a) {
    $accountOptions[] = ['id' => (int)$a['accountid'], 'type' => (string)$a['accounttype'], 'label' => $a['code'] . ' ' . $a['accountname']];
}
$cfg = [
    'csrf'     => $csrf,
    'self'     => 'generaljournal.php',
    'today'    => $today,
    'types'    => DT_ACC_TYPES,
    'accounts' => $accountOptions,
    'minLines' => DT_MIN_LINES,
    'maxLines' => DT_MAX_LINES,
    'hasRows'  => count($view['entries']) > 0,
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
    /* ---------- Safe sessionStorage (storage can be blocked) ---------- */
    function ssGet(k) { try { return sessionStorage.getItem(k); } catch (e) { return null; } }
    function ssSet(k, v) { try { sessionStorage.setItem(k, v); } catch (e) {} }
    function ssDel(k) { try { sessionStorage.removeItem(k); } catch (e) {} }

    // Success: remember the message, reload (the filters stay in the address)
    function reloadWith(msg) {
      ssSet('gj_flash', msg);
      window.location.reload();
    }

    var flash = ssGet('gj_flash');
    if (flash) { ssDel('gj_flash'); toastr.success(flash); }

    /* ---------- DataTable (one table, header rows + line rows) ---------- */
    function exportButtons() {
      var title = 'General Journal';
      var base  = { className: 'btn btn-secondary btn-sm', title: title, filename: title, footer: true, exportOptions: { columns: [0, 1, 2, 3, 4, 5, 6] } };
      return [
        $.extend({}, base, { extend: 'copyHtml5',  text: '<i class="fas fa-copy"></i> Copy', title: '' }),
        $.extend({}, base, { extend: 'csvHtml5',   text: '<i class="fas fa-file-csv"></i> CSV' }),
        $.extend({}, base, { extend: 'excelHtml5', text: '<i class="fas fa-file-excel"></i> Excel' }),
        $.extend({}, base, {
          extend: 'pdfHtml5', text: '<i class="fas fa-file-pdf"></i> PDF',
          orientation: 'landscape', pageSize: 'A4',
          customize: function (doc) {
            var tbl = null;
            $.each(doc.content, function (_, c) { if (c.table) { tbl = c.table; } });
            if (!tbl) { return; }
            tbl.widths = [55, 55, 50, '*', '*', 65, 65];
            $.each(tbl.body, function (_, row) {
              $.each([5, 6], function (__, k) { if (row[k]) { row[k].alignment = 'right'; } });
            });
          }
        }),
        $.extend({}, base, { extend: 'print',      text: '<i class="fas fa-print"></i> Print' })
      ];
    }

    if (CFG.hasRows) {
      $('#tblJournal').DataTable({
        paging: false,
        info: false,
        ordering: false,
        lengthChange: false,
        autoWidth: false,
        columnDefs: [{ targets: [7], searchable: false }],
        dom: "<'dt-top'<'dt-len'><'dt-btns'B><'dt-find'f>>" +
             "<'table-scroll'tr>",
        buttons: exportButtons(),
        language: { search: 'Search:', searchPlaceholder: 'Search journal...', zeroRecords: 'No entries found' }
      });
    }

    /* ---------- Lines editor ---------- */
    var $body = $('#lineBody');
    var saving = false;

    function accountOptions() {
      var html = '<option value="">Select account</option>';
      $.each(CFG.types, function (_, t) {
        var items = $.grep(CFG.accounts, function (a) { return a.type === t; });
        if (!items.length) { return; }
        html += '<optgroup label="' + esc(t) + '">';
        $.each(items, function (__, a) { html += '<option value="' + a.id + '">' + esc(a.label) + '</option>'; });
        html += '</optgroup>';
      });
      return html;
    }
    var ACC_OPTS = accountOptions();

    // Strict amount text to cents: null when malformed, 0 when empty
    function cents(s) {
      s = $.trim(s);
      if (s === '') { return 0; }
      if (!/^\d{1,9}(\.\d{1,2})?$/.test(s)) { return null; }
      var p = s.split('.');
      return parseInt(p[0], 10) * 100 + parseInt(((p[1] || '') + '00').substring(0, 2), 10);
    }

    function fmt(c) {
      return (c / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    // Keep digits and one dot, at most 2 decimals
    function cleanAmount(v) {
      v = v.replace(/[^0-9.]/g, '');
      var i = v.indexOf('.');
      if (i >= 0) { v = v.substring(0, i + 1) + v.substring(i + 1).replace(/\./g, '').substring(0, 2); }
      return v;
    }

    function renumber() {
      var count = $body.children().length;
      $body.children().each(function (i) {
        var n = i + 1;
        var $r = $(this);
        $r.find('.l-acc').attr('aria-label', 'Line ' + n + ' account');
        $r.find('.l-deb').attr('aria-label', 'Line ' + n + ' debit');
        $r.find('.l-cre').attr('aria-label', 'Line ' + n + ' credit');
        $r.find('.l-del').attr('aria-label', 'Remove line ' + n).prop('disabled', count <= CFG.minLines);
      });
      $('#btnAddLine').prop('disabled', count >= CFG.maxLines);
    }

    function updateTotals() {
      var deb = 0, cre = 0, bad = false;
      $body.children().each(function () {
        var d = cents($(this).find('.l-deb').val());
        var c = cents($(this).find('.l-cre').val());
        if (d === null || c === null) { bad = true; return; }
        deb += d; cre += c;
      });
      var diff = deb - cre;
      $('#tDebit').text(fmt(deb));
      $('#tCredit').text(fmt(cre));
      $('#tDiff').text(fmt(diff)).toggleClass('ok', diff === 0).toggleClass('bad', diff !== 0);
      $('#btnSaveEntry').prop('disabled', saving || bad || diff !== 0 || deb <= 0);
    }

    function addLine(acc, deb, cre) {
      if ($body.children().length >= CFG.maxLines) { return; }
      var $tr = $('<tr class="je-edit-line">').html(
        '<td><select class="form-control l-acc">' + ACC_OPTS + '</select></td>' +
        '<td><input type="text" class="form-control l-deb" inputmode="decimal" autocomplete="off" maxlength="12"></td>' +
        '<td><input type="text" class="form-control l-cre" inputmode="decimal" autocomplete="off" maxlength="12"></td>' +
        '<td class="text-center"><button type="button" class="btn btn-danger act-btn l-del"><i class="fas fa-times" aria-hidden="true"></i></button></td>'
      );
      $tr.find('.l-acc').val(acc ? String(acc) : '');
      $tr.find('.l-deb').val(deb || '');
      $tr.find('.l-cre').val(cre || '');
      $body.append($tr);
      renumber();
      updateTotals();
      return $tr;
    }

    function resetLines(lines) {
      $body.empty();
      $.each(lines, function (_, l) { addLine(l.accountid, l.debit, l.credit); });
      while ($body.children().length < CFG.minLines) { addLine(0, '', ''); }
    }

    $('#btnAddLine').on('click', function () {
      var $tr = addLine(0, '', '');
      if ($tr) { $tr.find('.l-acc').trigger('focus'); }
    });

    $body.on('click', '.l-del', function () {
      if ($body.children().length <= CFG.minLines) { return; }
      $(this).closest('tr').remove();
      renumber();
      updateTotals();
    });

    // Only one of debit / credit per row
    $body.on('input', '.l-deb, .l-cre', function () {
      var $in = $(this);
      var v = cleanAmount($in.val());
      if (v !== $in.val()) { $in.val(v); }
      $in.removeClass('is-invalid');
      if (v !== '') {
        $in.closest('tr').find($in.hasClass('l-deb') ? '.l-cre' : '.l-deb').val('').removeClass('is-invalid');
      }
      updateTotals();
    });
    $body.on('change', '.l-acc', function () { $(this).removeClass('is-invalid'); });

    /* ---------- Add / Edit modal ---------- */
    var FIELDS = { entrydate: ['#jDate', '#jDateFb'], description: ['#jDesc', '#jDescFb'] };
    var DEFAULTS = {};
    $.each(FIELDS, function (key, pair) { DEFAULTS[key] = $(pair[1]).text(); });

    function clearInvalid() {
      $.each(FIELDS, function (key, pair) {
        $(pair[0]).removeClass('is-invalid');
        $(pair[1]).text(DEFAULTS[key]);
      });
      $body.find('.is-invalid').removeClass('is-invalid');
    }

    function markInvalid(key, message) {
      if (message) { $(FIELDS[key][1]).text(message); }
      $(FIELDS[key][0]).addClass('is-invalid').trigger('focus');
    }

    $('#jDate, #jDesc').on('input change', function () { $(this).removeClass('is-invalid'); });
    $('#entryModal').on('shown.bs.modal', function () { $('#jDate').trigger('focus'); });

    function openEntry(title, id, date, desc, lines) {
      $('#entryForm')[0].reset();
      clearInvalid();
      saving = false;
      $('#jId').val(id);
      $('#jDate').val(date);
      $('#jDesc').val(desc);
      resetLines(lines);
      updateTotals();
      $('#entryModalTitle').text(title);
      $('#entryModal').modal('show');
    }

    $('#btnAdd').on('click', function () {
      openEntry('Add Journal Entry', 0, CFG.today, '', []);
    });

    $(document).on('click', '.je-head .btn-edit', function () {
      var id = $(this).closest('td').attr('data-id');
      api({ action: 'get', journalentryid: id }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        openEntry('Edit Journal Entry', res.entry.id, res.entry.date, res.entry.description, res.lines);
      });
    });

    /* ---------- Save (add / edit) ---------- */
    $('#entryForm').on('submit', function (e) {
      e.preventDefault();
      var date = $.trim($('#jDate').val());
      var desc = $.trim($('#jDesc').val());

      clearInvalid();
      var first = null;
      if (date === '') { $('#jDate').addClass('is-invalid'); first = first || '#jDate'; }
      if (desc === '') { $('#jDesc').addClass('is-invalid'); first = first || '#jDesc'; }

      var lines = [];
      $body.children().each(function () {
        var $r = $(this);
        var acc = $r.find('.l-acc').val();
        var d = $.trim($r.find('.l-deb').val());
        var c = $.trim($r.find('.l-cre').val());
        var dc = cents(d), cc = cents(c);
        if (!acc) { $r.find('.l-acc').addClass('is-invalid'); first = first || $r.find('.l-acc'); }
        if (dc === null || cc === null || (dc > 0) === (cc > 0)) {
          $r.find('.l-deb, .l-cre').addClass('is-invalid');
          first = first || $r.find('.l-deb');
        }
        lines.push({ accountid: acc || 0, debit: d, credit: c });
      });
      if (first) { $(first).trigger('focus'); return; }

      saving = true;
      updateTotals();
      api({
        action: 'save',
        journalentryid: $('#jId').val(),
        entrydate: date,
        description: desc,
        lines: JSON.stringify(lines)
      }).done(function (res) {
        if (res.success) {
          $('#entryModal').modal('hide');
          reloadWith(res.message);
          return;
        }
        if (res.field && FIELDS[res.field]) {
          markInvalid(res.field, res.message);
        } else {
          var m = /^line:(\d+)$/.exec(res.field || '');
          if (m) { $body.children().eq(parseInt(m[1], 10)).find('.l-acc, .l-deb, .l-cre').addClass('is-invalid'); }
        }
        toastr.error(res.message);
      }).always(function () { saving = false; updateTotals(); });
    });

    /* ---------- Delete ---------- */
    var deleteId = 0;

    $(document).on('click', '.je-head .btn-del', function () {
      var $td = $(this).closest('td');
      deleteId = $td.attr('data-id');
      $('#delName').text($td.attr('data-no') + ' ' + $td.attr('data-desc'));
      $('#deleteModal').modal('show');
    });

    $('#btnConfirmDelete').on('click', function () {
      var $btn = $(this).prop('disabled', true);
      api({ action: 'delete', journalentryid: deleteId }).done(function (res) {
        if (res.success) {
          reloadWith(res.message);
        } else if (res.blocked) {
          toastr.warning(res.message);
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