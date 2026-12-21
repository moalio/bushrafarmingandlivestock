<?php

declare(strict_types=1);

/**
 * pages/trialbalance.php
 * ---------------------------------------------------------------
 * Bushra Farming and Livestock: Trial Balance (sidebar > Reports > Trial Balance).
 *
 * One list of every account with its debit or credit balance as of a date.
 * One AJAX action (POST, JSON): report. Read only: this page never writes to the database.
 *
 * The ledger is built from the source tables and the journal, all in integer cents:
 *   purchases + purchaseitems      Dr inventory (line account)          Cr paid-from account / Accounts Payable
 *   payments (not the automatic    Dr debit account / Accounts Payable  Cr paid-from account
 *     "Paid with purchase" row: the purchase already credits the paid part)
 *   invoices                       Dr Accounts Receivable               Cr Sales Revenue
 *   invoiceitems (cost snapshot)   Dr Cost of Goods Sold                Cr inventory
 *   receipts                       Dr received-in account               Cr credit account / Accounts Receivable
 *   customerdepositusages          Dr Customer Deposits                 Cr Accounts Receivable
 *   salereturns (+ items)          Dr Sales Revenue + Dr inventory      Cr Accounts Receivable + Cr COGS
 *   salerefunds                    Dr Accounts Receivable               Cr paid-from account
 *   customerdeposits / refunds     Dr account / Dr Customer Deposits    Cr Customer Deposits / Cr account
 *   expenses, accounttransfers, equity, payrollbills, payrollpayments, opening stock (livestock, products)
 *   journalentries                 every entry whose source is NOT purchase, sale, salereturn or salerefund
 *
 * No double counting: a source row (deposit, payroll bill, opening stock, ...) that already has a journal entry
 * (see DT_JOURNAL_SOURCES) is read from the journal only, because the journal holds the accounts the user chose.
 * Source rows without a journal entry are rebuilt from their table.
 * The page balances by construction: every posting has a debit and a credit of the same amount.
 *
 * Accounts are found by account role first, then by name and type (the chart may have no roles set).
 * Accounts that the chart does not have (customer deposits, salaries, owner's capital and drawings, opening balance)
 * are shown as "not in Chart of Accounts" when missing, so the report still balances.
 * A source whose table or column is missing is skipped and reported in the warnings box (logged in the error log).
 *
 * LOGIN REQUIRED: anonymous = login.php; needs Reports > Trial Balance permission (8-22), also for the report action.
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

const DT_LOGO_FILE = 'bushrofarmingandlivestocklogo.png'; // preferred logo file name
const DT_LOGO_DIRS = ['uploads', 'assets', 'images'];     // folders next to pages/ searched for the logo (in this order)

/** Code of the Products inventory account (used when no role or name match exists). */
const DT_PRODUCTS_CODE = '1800';

/** Journal sources always rebuilt from the source tables: their journal lines are NOT read (no double counting). */
const DT_JOURNAL_DERIVED = ['purchase', 'sale', 'salereturn', 'salerefund'];

/**
 * Journal source types per source table. A row of the table that has a journal entry with one of these source types
 * (journalentries.sourceid = row id) is NOT rebuilt: the journal entry is used instead.
 * If another page posts with a different source type, add it here.
 */
const DT_JOURNAL_SOURCES = [
    'payrollbills'           => ['payrollbill', 'payroll'],
    'payrollpayments'        => ['payrollpayment', 'payrollpay', 'salarypayment'],
    'customerdeposits'       => ['customerdeposit', 'deposit'],
    'customerdepositrefunds' => ['customerdepositrefund', 'depositrefund'],
    'customerdepositusages'  => ['customerdepositusage', 'depositusage', 'receiptdeposit'],
    'receipts'               => ['receipt'],
    'payments'               => ['payment'],
    'expenses'               => ['expense'],
    'accounttransfers'       => ['accounttransfer', 'transfer'],
    'equity'                 => ['equity', 'capital', 'drawing', 'ownercapital', 'ownerdrawing', 'ownerdrawings'],
    'livestock'              => ['livestockopening'],
    'products'               => ['productopening', 'productsopening'],
];

/** Note of the automatic payment row written with a purchase (the purchase already credits the paid part). */
const DT_PAYMENT_AUTO_NOTE = 'Paid with purchase';

/** Account id used for postings that have no account at all. */
const DT_UNASSIGNED = -9;

/** Accounts missing from the chart: id => [name, type]. Negative ids never collide with accounts.accountid. */
const DT_VIRTUAL = [
    -1 => ['Customer Deposits', 'Liability'],
    -2 => ['Salaries Expense', 'Expense'],
    -3 => ['Salaries Payable', 'Liability'],
    -4 => ["Owner's Capital", 'Equity'],
    -5 => ["Owner's Drawings", 'Equity'],
    -6 => ['Opening Balance Equity', 'Equity'],
    -9 => ['Unassigned (no account on record)', 'Other'],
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
if (!function_exists('dt_valid_date')) {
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
}
if (!function_exists('dt_money')) {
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
}

/**
 * Run a prepared query. Placeholders are named (each name once per statement) or positional (never mixed).
 *
 * @param PDO                     $pdo    Connection.
 * @param string                  $sql    SQL.
 * @param array<int|string,mixed> $params Bound values.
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
        'farms'       => '<circle cx="7" cy="16" r="4"/><circle cx="19" cy="18" r="2"/><path d="M4 13V6h5l2 4h6l3 4v2"/><path d="M10.5 18H17"/><path d="M15 10V4"/>',
        'workspace'   => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
    ];

    return '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . ($paths[$name] ?? '') . '</svg>';
}

/* ================================================================
 * 3. LEDGER (accounts, posting helpers, one query per source)
 * ============================================================== */

/**
 * Collect a warning for the report (missing tables or columns). Pass null to read the list.
 *
 * @param string|null $add Warning to add, or null.
 *
 * @return list<string> Warnings collected so far.
 */
function dt_note(?string $add = null): array
{
    static $notes = [];
    if ($add !== null) {
        $notes[$add] = true;
    }

    return array_keys($notes);
}

/**
 * Run a report query: every "?" is bound to the as-of date.
 * A missing table or column (SQLSTATE 42S02 / 42S22) skips this source with a warning; other errors are rethrown.
 *
 * @param PDO    $pdo   Connection.
 * @param string $sql   SQL with positional placeholders only.
 * @param string $asOf  Date Y-m-d.
 * @param string $label Source name for the warning.
 *
 * @return list<array<string,mixed>> Rows.
 *
 * @throws PDOException On a database error other than a missing table or column.
 */
function dt_rows(PDO $pdo, string $sql, string $asOf, string $label = 'A source'): array
{
    try {
        return dt_q($pdo, $sql, array_fill(0, substr_count($sql, '?'), $asOf))->fetchAll();
    } catch (PDOException $e) {
        if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
            dt_log_error('[trialbalance] skipped ' . $label . ': ' . dt_describe_throwable($e));
            dt_note($label . ' was skipped: a table or column it needs is missing (see the error log). The totals may be out of balance.');

            return [];
        }
        throw $e;
    }
}

/**
 * SQL condition: the row has NO journal entry of its source types (see DT_JOURNAL_SOURCES), so it is rebuilt here.
 *
 * @param PDO    $pdo    Connection (used only to quote fixed strings).
 * @param string $source Key of DT_JOURNAL_SOURCES.
 * @param string $idExpr SQL expression of the row id (fixed text, never user input).
 *
 * @return string SQL condition.
 */
function dt_no_journal(PDO $pdo, string $source, string $idExpr): string
{
    $types = DT_JOURNAL_SOURCES[$source] ?? [];
    if ($types === []) {
        return '1 = 1';
    }
    $in = implode(', ', array_map(static fn (string $t): string => $pdo->quote($t), $types));

    return "NOT EXISTS (SELECT 1 FROM journalentries je WHERE je.sourceid = {$idExpr} AND je.sourcetype IN ({$in}))";
}

/**
 * The account id of a row, or the fallback when the row has none.
 *
 * @param mixed $value    Raw account id (NULL, 0 or an id).
 * @param int   $fallback Account id used when the value is empty.
 *
 * @return int Account id.
 */
function dt_pick(mixed $value, int $fallback): int
{
    $id = (int)$value;

    return $id > 0 ? $id : $fallback;
}

/**
 * Add a posting (cents) to the ledger. Zero postings are ignored.
 *
 * @param array<int,array{d:int,c:int}> $ledger Ledger by account id.
 * @param int                           $acc    Account id.
 * @param int                           $debit  Debit cents.
 * @param int                           $credit Credit cents.
 *
 * @return void
 */
function dt_post(array &$ledger, int $acc, int $debit, int $credit): void
{
    if ($debit === 0 && $credit === 0) {
        return;
    }
    if ($acc === 0) {
        $acc = DT_UNASSIGNED;
    }
    $ledger[$acc] ??= ['d' => 0, 'c' => 0];
    $ledger[$acc]['d'] += $debit;
    $ledger[$acc]['c'] += $credit;
}

/**
 * Debit an account (a negative amount becomes a credit).
 *
 * @param array<int,array{d:int,c:int}> $ledger Ledger by account id.
 * @param int                           $acc    Account id.
 * @param int                           $cents  Amount in cents.
 *
 * @return void
 */
function dt_dr(array &$ledger, int $acc, int $cents): void
{
    $cents >= 0 ? dt_post($ledger, $acc, $cents, 0) : dt_post($ledger, $acc, 0, -$cents);
}

/**
 * Credit an account (a negative amount becomes a debit).
 *
 * @param array<int,array{d:int,c:int}> $ledger Ledger by account id.
 * @param int                           $acc    Account id.
 * @param int                           $cents  Amount in cents.
 *
 * @return void
 */
function dt_cr(array &$ledger, int $acc, int $cents): void
{
    $cents >= 0 ? dt_post($ledger, $acc, 0, $cents) : dt_post($ledger, $acc, -$cents, 0);
}

/**
 * Load the chart of accounts.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<int,array{parent:?int,code:string,name:string,type:string,role:?string}> Accounts by id.
 */
function dt_load_chart(PDO $pdo): array
{
    $rows  = dt_q($pdo, 'SELECT accountid, parentaccountid, code, accountname, accounttype, accountrole FROM accounts')->fetchAll();
    $chart = [];
    foreach ($rows as $r) {
        $chart[(int)$r['accountid']] = [
            'parent' => $r['parentaccountid'] === null ? null : (int)$r['parentaccountid'],
            'code'   => (string)$r['code'],
            'name'   => (string)$r['accountname'],
            'type'   => (string)$r['accounttype'],
            'role'   => $r['accountrole'] === null || $r['accountrole'] === '' ? null : (string)$r['accountrole'],
        ];
    }

    return $chart;
}

/**
 * Decide which account each kind of posting goes to: by account role first, then by name and type,
 * then by the products code; an account that does not exist becomes a negative virtual id.
 *
 * @param array<int,array{parent:?int,code:string,name:string,type:string,role:?string}> $chart Chart of accounts.
 *
 * @return array<string,int> Account id per posting kind.
 */
function dt_resolve_accounts(array $chart): array
{
    $role    = [];
    $byCode  = [];
    $hasKids = [];
    foreach ($chart as $id => $a) {
        if ($a['role'] !== null && !isset($role[$a['role']])) {
            $role[$a['role']] = $id;
        }
        $byCode[$a['code']] ??= $id;
        if ($a['parent'] !== null) {
            $hasKids[$a['parent']] = true;
        }
    }

    $ids = array_keys($chart);
    usort($ids, static fn (int $x, int $y): int => strnatcmp($chart[$x]['code'], $chart[$y]['code']) ?: $x <=> $y);

    /* First account of a type whose name contains one of the words (posting accounts before groups); 0 when none. */
    $find = static function (string $type, array $words) use ($chart, $ids, $hasKids): int {
        $first = 0;
        foreach ($ids as $id) {
            $a = $chart[$id];
            if ($a['type'] !== $type || $a['role'] !== null) {
                continue;
            }
            foreach ($words as $w) {
                if (stripos($a['name'], $w) !== false) {
                    if (!isset($hasKids[$id])) {
                        return $id;
                    }
                    $first = $first ?: $id;
                    break;
                }
            }
        }

        return $first;
    };

    /* First non-zero id of the list; DT_UNASSIGNED when every one is 0. */
    $first = static function (int ...$candidates): int {
        foreach ($candidates as $c) {
            if ($c !== 0) {
                return $c;
            }
        }

        return DT_UNASSIGNED;
    };
    $r = static fn (string $k): int => $role[$k] ?? 0;

    $inventory = $first($r('livestockinventory'), $r('inventory'), $find('Assets', ['livestock']), $find('Assets', ['inventory']));

    return [
        'receivable'  => $first($r('receivable'), $find('Assets', ['receivable'])),
        'payable'     => $first($r('payable'), $find('Liability', ['account payable', 'accounts payable']), $find('Liability', ['payable'])),
        'revenue'     => $first($r('sales_revenue'), $find('Revenue', ['sales', 'revenue']), $find('Revenue', [''])),
        'cogs'        => $first($r('cogs'), $find('Expense', ['cost of goods', 'cogs', 'cost of sales'])),
        'inventory'   => $inventory,
        'openequity'  => $first($r('opening_equity'), $r('opening_revenue'), $find('Equity', ['opening']), $find('Revenue', ['opening']), -6),
        'products'    => $first($r('productinventory'), $byCode[DT_PRODUCTS_CODE] ?? 0, $find('Assets', ['product']), $inventory),
        'deposits'    => $find('Liability', ['deposit']) ?: -1,
        'salaryexp'   => $find('Expense', ['salar', 'payroll', 'wage']) ?: -2,
        'salarypay'   => $find('Liability', ['salar', 'payroll', 'wage']) ?: -3,
        'capital'     => $find('Equity', ['capital']) ?: -4,
        'drawings'    => $find('Equity', ['draw']) ?: -5,
    ];
}

/**
 * Build the ledger as of a date: net postings per account in cents.
 *
 * @param PDO               $pdo  Connection.
 * @param string            $asOf Date Y-m-d (everything dated on or before it).
 * @param array<string,int> $A    Account ids of dt_resolve_accounts().
 *
 * @return array<int,array{d:int,c:int}> Ledger by account id.
 */
function dt_build_ledger(PDO $pdo, string $asOf, array $A): array
{
    $L = [];
    $U = DT_UNASSIGNED;

    /* ----- Purchases: inventory debited by each line (column totalcost) ----- */
    foreach (dt_rows(
        $pdo,
        'SELECT COALESCE(pi.debitaccountid, 0) AS acc, pi.itemtype AS itype, CAST(ROUND(SUM(pi.totalcost) * 100) AS SIGNED) AS cents
           FROM purchaseitems pi JOIN purchases p ON p.purchaseid = pi.purchaseid
          WHERE p.purchasedate <= ? GROUP BY COALESCE(pi.debitaccountid, 0), pi.itemtype',
        $asOf,
        'Purchase lines'
    ) as $r) {
        dt_dr($L, dt_pick($r['acc'], $r['itype'] === 'Product' ? $A['products'] : $A['inventory']), (int)$r['cents']);
    }

    /* ----- Purchases: paid part from the asset account, the rest to payable ----- */
    foreach (dt_rows(
        $pdo,
        'SELECT COALESCE(p.paidfromaccountid, 0) AS paidacc, COALESCE(p.payableaccountid, 0) AS payacc,
                CAST(ROUND(SUM(p.paidamount) * 100) AS SIGNED) AS paid,
                CAST(ROUND(SUM(COALESCE(l.total, 0)) * 100) AS SIGNED) AS total
           FROM purchases p
      LEFT JOIN (SELECT purchaseid, SUM(totalcost) AS total FROM purchaseitems GROUP BY purchaseid) l ON l.purchaseid = p.purchaseid
          WHERE p.purchasedate <= ?
       GROUP BY COALESCE(p.paidfromaccountid, 0), COALESCE(p.payableaccountid, 0)',
        $asOf,
        'Purchases'
    ) as $r) {
        $paid = (int)$r['paid'];
        dt_cr($L, dt_pick($r['paidacc'], $U), $paid);
        dt_cr($L, dt_pick($r['payacc'], $A['payable']), (int)$r['total'] - $paid);
    }

    /* ----- Payments (the automatic "Paid with purchase" row is already in the purchase) ----- */
    $autoNote = $pdo->quote(DT_PAYMENT_AUTO_NOTE);
    foreach (dt_rows(
        $pdo,
        'SELECT p.accountid AS acc, COALESCE(p.debitaccountid, 0) AS debacc, COALESCE(pu.payableaccountid, 0) AS payacc,
                CAST(ROUND(SUM(p.amount) * 100) AS SIGNED) AS cents
           FROM payments p LEFT JOIN purchases pu ON pu.purchaseid = p.purchaseid
          WHERE p.paymentdate <= ? AND (p.note IS NULL OR p.note <> ' . $autoNote . ')
            AND ' . dt_no_journal($pdo, 'payments', 'p.paymentid') . '
       GROUP BY p.accountid, COALESCE(p.debitaccountid, 0), COALESCE(pu.payableaccountid, 0)',
        $asOf,
        'Payments'
    ) as $r) {
        dt_dr($L, dt_pick($r['debacc'], dt_pick($r['payacc'], $A['payable'])), (int)$r['cents']);
        dt_cr($L, dt_pick($r['acc'], $U), (int)$r['cents']);
    }

    /* ----- Sales: receivable debited, revenue credited (full invoice total) ----- */
    foreach (dt_rows(
        $pdo,
        'SELECT COALESCE(revenueaccountid, 0) AS revacc, COALESCE(receivableaccountid, 0) AS recacc,
                CAST(ROUND(SUM(totalamount) * 100) AS SIGNED) AS cents
           FROM invoices WHERE invoicedate <= ? GROUP BY COALESCE(revenueaccountid, 0), COALESCE(receivableaccountid, 0)',
        $asOf,
        'Invoices'
    ) as $r) {
        dt_dr($L, dt_pick($r['recacc'], $A['receivable']), (int)$r['cents']);
        dt_cr($L, dt_pick($r['revacc'], $A['revenue']), (int)$r['cents']);
    }

    /* ----- Cost of goods sold (cost snapshot of every invoice line) ----- */
    foreach (dt_rows(
        $pdo,
        'SELECT COALESCE(ii.inventoryaccountid, 0) AS invacc, ii.itemtype AS itype, COALESCE(i.cogsaccountid, 0) AS cogsacc,
                CAST(ROUND(SUM(ii.quantity * ii.costeach) * 100) AS SIGNED) AS cents
           FROM invoiceitems ii JOIN invoices i ON i.invoiceid = ii.invoiceid
          WHERE i.invoicedate <= ?
       GROUP BY COALESCE(ii.inventoryaccountid, 0), ii.itemtype, COALESCE(i.cogsaccountid, 0)',
        $asOf,
        'Invoice lines (cost)'
    ) as $r) {
        dt_dr($L, dt_pick($r['cogsacc'], $A['cogs']), (int)$r['cents']);
        dt_cr($L, dt_pick($r['invacc'], $r['itype'] === 'Product' ? $A['products'] : $A['inventory']), (int)$r['cents']);
    }

    /* ----- Receipts: money in, credit account (or receivable) down ----- */
    foreach (dt_rows(
        $pdo,
        'SELECT r.accountid AS acc, COALESCE(r.creditaccountid, 0) AS credacc, COALESCE(i.receivableaccountid, 0) AS recacc,
                CAST(ROUND(SUM(r.amount) * 100) AS SIGNED) AS cents
           FROM receipts r LEFT JOIN invoices i ON i.invoiceid = r.invoiceid
          WHERE r.receiptdate <= ? AND ' . dt_no_journal($pdo, 'receipts', 'r.receiptid') . '
       GROUP BY r.accountid, COALESCE(r.creditaccountid, 0), COALESCE(i.receivableaccountid, 0)',
        $asOf,
        'Receipts'
    ) as $r) {
        dt_dr($L, dt_pick($r['acc'], $U), (int)$r['cents']);
        dt_cr($L, dt_pick($r['credacc'], dt_pick($r['recacc'], $A['receivable'])), (int)$r['cents']);
    }

    /* ----- Customer deposit used on an invoice: deposits liability down, receivable down ----- */
    foreach (dt_rows(
        $pdo,
        'SELECT COALESCE(i.receivableaccountid, 0) AS recacc, CAST(ROUND(SUM(u.amount) * 100) AS SIGNED) AS cents
           FROM customerdepositusages u JOIN invoices i ON i.invoiceid = u.invoiceid
          WHERE u.usagedate <= ? AND ' . dt_no_journal($pdo, 'customerdepositusages', 'u.usageid') . '
       GROUP BY COALESCE(i.receivableaccountid, 0)',
        $asOf,
        'Deposit usages'
    ) as $r) {
        dt_dr($L, $A['deposits'], (int)$r['cents']);
        dt_cr($L, dt_pick($r['recacc'], $A['receivable']), (int)$r['cents']);
    }

    /* ----- Sale returns: revenue and receivable reversed, then the cost back into stock ----- */
    foreach (dt_rows(
        $pdo,
        'SELECT COALESCE(i.revenueaccountid, 0) AS revacc, COALESCE(i.receivableaccountid, 0) AS recacc,
                CAST(ROUND(SUM(ri.linetotal) * 100) AS SIGNED) AS cents
           FROM salereturnitems ri JOIN salereturns r ON r.returnid = ri.returnid JOIN invoices i ON i.invoiceid = r.invoiceid
          WHERE r.returndate <= ? GROUP BY COALESCE(i.revenueaccountid, 0), COALESCE(i.receivableaccountid, 0)',
        $asOf,
        'Sale returns'
    ) as $r) {
        dt_dr($L, dt_pick($r['revacc'], $A['revenue']), (int)$r['cents']);
        dt_cr($L, dt_pick($r['recacc'], $A['receivable']), (int)$r['cents']);
    }
    foreach (dt_rows(
        $pdo,
        'SELECT COALESCE(ii.inventoryaccountid, 0) AS invacc, ii.itemtype AS itype, COALESCE(i.cogsaccountid, 0) AS cogsacc,
                CAST(ROUND(SUM(ri.quantity * ii.costeach) * 100) AS SIGNED) AS cents
           FROM salereturnitems ri
           JOIN salereturns r ON r.returnid = ri.returnid
           JOIN invoiceitems ii ON ii.invoiceitemid = ri.invoiceitemid
           JOIN invoices i ON i.invoiceid = r.invoiceid
          WHERE r.returndate <= ?
       GROUP BY COALESCE(ii.inventoryaccountid, 0), ii.itemtype, COALESCE(i.cogsaccountid, 0)',
        $asOf,
        'Sale returns (cost)'
    ) as $r) {
        dt_dr($L, dt_pick($r['invacc'], $r['itype'] === 'Product' ? $A['products'] : $A['inventory']), (int)$r['cents']);
        dt_cr($L, dt_pick($r['cogsacc'], $A['cogs']), (int)$r['cents']);
    }

    /* ----- Sale refunds: receivable up, money out ----- */
    foreach (dt_rows(
        $pdo,
        'SELECT f.accountid AS acc, COALESCE(i.receivableaccountid, 0) AS recacc, CAST(ROUND(SUM(f.amount) * 100) AS SIGNED) AS cents
           FROM salerefunds f JOIN invoices i ON i.invoiceid = f.invoiceid
          WHERE f.refunddate <= ? GROUP BY f.accountid, COALESCE(i.receivableaccountid, 0)',
        $asOf,
        'Sale refunds'
    ) as $r) {
        dt_dr($L, dt_pick($r['recacc'], $A['receivable']), (int)$r['cents']);
        dt_cr($L, dt_pick($r['acc'], $U), (int)$r['cents']);
    }

    /* ----- Customer deposits and their refunds (rows without a journal entry) ----- */
    foreach (dt_rows(
        $pdo,
        'SELECT d.accountid AS acc, CAST(ROUND(SUM(d.amount) * 100) AS SIGNED) AS cents
           FROM customerdeposits d WHERE d.depositdate <= ? AND ' . dt_no_journal($pdo, 'customerdeposits', 'd.depositid') . '
       GROUP BY d.accountid',
        $asOf,
        'Customer deposits'
    ) as $r) {
        dt_dr($L, dt_pick($r['acc'], $U), (int)$r['cents']);
        dt_cr($L, $A['deposits'], (int)$r['cents']);
    }
    foreach (dt_rows(
        $pdo,
        'SELECT f.accountid AS acc, CAST(ROUND(SUM(f.amount) * 100) AS SIGNED) AS cents
           FROM customerdepositrefunds f WHERE f.refunddate <= ? AND ' . dt_no_journal($pdo, 'customerdepositrefunds', 'f.depositrefundid') . '
       GROUP BY f.accountid',
        $asOf,
        'Deposit refunds'
    ) as $r) {
        dt_dr($L, $A['deposits'], (int)$r['cents']);
        dt_cr($L, dt_pick($r['acc'], $U), (int)$r['cents']);
    }

    /* ----- Expenses ----- */
    foreach (dt_rows(
        $pdo,
        'SELECT x.expenseaccountid AS expacc, x.paidfromaccountid AS acc, CAST(ROUND(SUM(x.amount) * 100) AS SIGNED) AS cents
           FROM expenses x WHERE x.expensedate <= ? AND ' . dt_no_journal($pdo, 'expenses', 'x.expenseid') . '
       GROUP BY x.expenseaccountid, x.paidfromaccountid',
        $asOf,
        'Expenses'
    ) as $r) {
        dt_dr($L, dt_pick($r['expacc'], $U), (int)$r['cents']);
        dt_cr($L, dt_pick($r['acc'], $U), (int)$r['cents']);
    }

    /* ----- Account transfers ----- */
    foreach (dt_rows(
        $pdo,
        'SELECT t.fromaccountid AS fromacc, t.toaccountid AS toacc, CAST(ROUND(SUM(t.amount) * 100) AS SIGNED) AS cents
           FROM accounttransfers t WHERE t.transferdate <= ? AND ' . dt_no_journal($pdo, 'accounttransfers', 't.transferid') . '
       GROUP BY t.fromaccountid, t.toaccountid',
        $asOf,
        'Account transfers'
    ) as $r) {
        dt_dr($L, dt_pick($r['toacc'], $U), (int)$r['cents']);
        dt_cr($L, dt_pick($r['fromacc'], $U), (int)$r['cents']);
    }

    /* ----- Owner's equity: capital in, drawings out ----- */
    foreach (dt_rows(
        $pdo,
        'SELECT q.accountid AS acc, q.equitytype AS etype, CAST(ROUND(SUM(q.amount) * 100) AS SIGNED) AS cents
           FROM equity q WHERE q.equitydate <= ? AND ' . dt_no_journal($pdo, 'equity', 'q.equityid') . '
       GROUP BY q.accountid, q.equitytype',
        $asOf,
        "Owner's equity"
    ) as $r) {
        if ($r['etype'] === 'Capital') {
            dt_dr($L, dt_pick($r['acc'], $U), (int)$r['cents']);
            dt_cr($L, $A['capital'], (int)$r['cents']);
        } else {
            dt_dr($L, $A['drawings'], (int)$r['cents']);
            dt_cr($L, dt_pick($r['acc'], $U), (int)$r['cents']);
        }
    }

    /* ----- Payroll: bills without a journal entry, then payments ----- */
    foreach (dt_rows(
        $pdo,
        'SELECT CAST(ROUND(COALESCE(SUM(i.amount), 0) * 100) AS SIGNED) AS cents
           FROM payrollbillitems i JOIN payrollbills b ON b.payrollbillid = i.payrollbillid
          WHERE b.billdate <= ? AND ' . dt_no_journal($pdo, 'payrollbills', 'b.payrollbillid'),
        $asOf,
        'Payroll bills'
    ) as $r) {
        dt_dr($L, $A['salaryexp'], (int)$r['cents']);
        dt_cr($L, $A['salarypay'], (int)$r['cents']);
    }

    /* Liability credited by the journal entry of each payroll bill: the payment of that bill debits the same account. */
    $billLiab = [];
    $billIn   = implode(', ', array_map(static fn (string $t): string => $pdo->quote($t), DT_JOURNAL_SOURCES['payrollbills']));
    foreach (dt_rows(
        $pdo,
        "SELECT e.sourceid AS bid, l.accountid AS acc
           FROM journallines l JOIN journalentries e ON e.journalentryid = l.journalentryid
          WHERE e.sourcetype IN ({$billIn}) AND l.credit > 0 ORDER BY l.journallineid ASC",
        $asOf,
        'Payroll journal'
    ) as $r) {
        $billLiab[(int)$r['bid']] ??= (int)$r['acc'];
    }
    foreach (dt_rows(
        $pdo,
        'SELECT pp.accountid AS acc, bi.payrollbillid AS bid, CAST(ROUND(SUM(pp.amount) * 100) AS SIGNED) AS cents
           FROM payrollpayments pp JOIN payrollbillitems bi ON bi.payrollbillitemid = pp.payrollbillitemid
          WHERE pp.paymentdate <= ? AND ' . dt_no_journal($pdo, 'payrollpayments', 'pp.payrollpaymentid') . '
       GROUP BY pp.accountid, bi.payrollbillid',
        $asOf,
        'Payroll payments'
    ) as $r) {
        dt_dr($L, $billLiab[(int)$r['bid']] ?? $A['salarypay'], (int)$r['cents']);
        dt_cr($L, dt_pick($r['acc'], $U), (int)$r['cents']);
    }

    /* ----- Opening stock without a journal entry (livestock and products) against Opening Balance ----- */
    foreach (dt_rows(
        $pdo,
        'SELECT CAST(ROUND(COALESCE(SUM(v.openingqty * v.openingcost), 0) * 100) AS SIGNED) AS cents
           FROM livestock v WHERE v.openingdate IS NOT NULL AND v.openingdate <= ?
            AND ' . dt_no_journal($pdo, 'livestock', 'v.livestockid'),
        $asOf,
        'Livestock opening stock'
    ) as $r) {
        dt_dr($L, $A['inventory'], (int)$r['cents']);
        dt_cr($L, $A['openequity'], (int)$r['cents']);
    }
    foreach (dt_rows(
        $pdo,
        'SELECT CAST(ROUND(COALESCE(SUM(v.openingqty * v.openingcost), 0) * 100) AS SIGNED) AS cents
           FROM products v WHERE v.openingdate IS NOT NULL AND v.openingdate <= ?
            AND ' . dt_no_journal($pdo, 'products', 'v.productid'),
        $asOf,
        'Product opening stock'
    ) as $r) {
        dt_dr($L, $A['products'], (int)$r['cents']);
        dt_cr($L, $A['openequity'], (int)$r['cents']);
    }

    /* ----- Journal entries (all except the sources rebuilt above: purchase, sale, salereturn, salerefund) ----- */
    $derived = implode(', ', array_map(static fn (string $t): string => $pdo->quote($t), DT_JOURNAL_DERIVED));
    foreach (dt_rows(
        $pdo,
        "SELECT l.accountid AS acc, CAST(ROUND(SUM(l.debit) * 100) AS SIGNED) AS d, CAST(ROUND(SUM(l.credit) * 100) AS SIGNED) AS c
           FROM journallines l JOIN journalentries e ON e.journalentryid = l.journalentryid
          WHERE e.entrydate <= ? AND e.sourcetype NOT IN ({$derived})
       GROUP BY l.accountid",
        $asOf,
        'General journal'
    ) as $r) {
        dt_post($L, (int)$r['acc'], (int)$r['d'], (int)$r['c']);
    }

    return $L;
}

/* ================================================================
 * 4. AJAX ACTION
 * ============================================================== */

/**
 * Trial balance as of a date: accounts in chart order (parents before children), debit and credit columns, totals.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On an invalid date.
 */
function dt_act_report(PDO $pdo): array
{
    $asOf = trim((string)($_POST['asof'] ?? ''));
    if (!dt_valid_date($asOf)) {
        throw new DtFail('A valid date is required.', false, 'asof');
    }
    $showZero = ((string)($_POST['showzero'] ?? '0')) === '1';

    $chart  = dt_load_chart($pdo);
    $ledger = dt_build_ledger($pdo, $asOf, dt_resolve_accounts($chart));

    // Tree: children of each parent, siblings in natural code order.
    $byParent = [];
    foreach ($chart as $id => $a) {
        $pid = $a['parent'];
        if ($pid === null || $pid === $id || !isset($chart[$pid])) {
            $pid = 0;
        }
        $byParent[$pid][] = $id;
    }
    foreach ($byParent as &$list) {
        usort($list, static fn (int $x, int $y): int => strnatcmp($chart[$x]['code'], $chart[$y]['code']) ?: $x <=> $y);
    }
    unset($list);

    $row = static function (int $id, string $code, string $name, string $type, int $level, bool $group, bool $virtual, int $net): array {
        return [
            'id' => $id, 'code' => $code, 'name' => $name, 'type' => $type, 'level' => $level,
            'group' => $group, 'virtual' => $virtual,
            'debit' => $net > 0 ? round($net / 100, 2) : 0.0,
            'credit' => $net < 0 ? round(-$net / 100, 2) : 0.0,
        ];
    };

    $emit = [];
    $seen = [];
    $walk = function (int $pid, int $level) use (&$walk, &$emit, &$seen, $byParent, $chart, $ledger, $showZero, $row): bool {
        $any = false;
        foreach ($byParent[$pid] ?? [] as $id) {
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $pos        = count($emit);
            $emit[$pos] = null;                       // keeps the parent before its children
            $childShown = $walk($id, $level + 1);
            $net        = ($ledger[$id]['d'] ?? 0) - ($ledger[$id]['c'] ?? 0);
            if ($showZero || $net !== 0 || $childShown) {
                $a          = $chart[$id];
                $emit[$pos] = $row($id, $a['code'], $a['name'], $a['type'], $level, !empty($byParent[$id]), false, $net);
                $any        = true;
            }
        }

        return $any;
    };
    $walk(0, 0);

    // Accounts in a parent loop that the walk never reached.
    foreach (array_keys($chart) as $id) {
        if (!isset($seen[$id])) {
            $seen[$id] = true;
            $net       = ($ledger[$id]['d'] ?? 0) - ($ledger[$id]['c'] ?? 0);
            if ($showZero || $net !== 0) {
                $a      = $chart[$id];
                $emit[] = $row($id, $a['code'], $a['name'], $a['type'], 0, false, false, $net);
            }
        }
    }

    // Postings on accounts that are not in the chart (virtual or deleted): shown last, with a warning.
    $warnings = [];
    $extra    = array_values(array_filter(array_keys($ledger), static fn (int $id): bool => !isset($chart[$id])));
    usort($extra, static fn (int $x, int $y): int => abs($x) <=> abs($y));
    foreach ($extra as $id) {
        $net = $ledger[$id]['d'] - $ledger[$id]['c'];
        [$name, $type] = DT_VIRTUAL[$id] ?? ['Account #' . $id . ' (not found)', 'Other'];
        if ($id === DT_UNASSIGNED) {
            $warnings[] = 'Some postings have no account recorded. They are shown as "' . $name . '".';
        } else {
            $warnings[] = '"' . $name . '" has postings but no matching account in the Chart of Accounts. Add it there to give it a code.';
        }
        if ($showZero || $net !== 0) {
            $emit[] = $row($id, '', $name, $type, 0, false, true, $net);
        }
    }
    $warnings = array_merge($warnings, dt_note());

    $totalDebit  = 0;
    $totalCredit = 0;
    foreach ($ledger as $l) {
        $net = $l['d'] - $l['c'];
        if ($net > 0) {
            $totalDebit += $net;
        } else {
            $totalCredit += -$net;
        }
    }
    $diff = $totalDebit - $totalCredit;

    return [
        'success'         => true,
        'asof'            => $asOf,
        'data'            => array_values(array_filter($emit, static fn (?array $r): bool => $r !== null)),
        'totaldebittext'  => dt_money($totalDebit / 100),
        'totalcredittext' => dt_money($totalCredit / 100),
        'balanced'        => $diff === 0,
        'difftext'        => dt_money(abs($diff) / 100),
        'warnings'        => $warnings,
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
        if ($e->field !== '') {
            $out['field'] = $e->field;
        }
        dt_json($out);
    } catch (Throwable $e) {
        dt_log_error('[trialbalance ' . $action . '] ' . dt_describe_throwable($e));
        dt_json(dt_fail('Server error while building the trial balance. Please try again.'), 500);
    }
}

/* ================================================================
 * 5. HTML SHELL (same look as chartofaccounts.php): CSS, head, topbar, sidebar, footer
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
input[type="checkbox"] { accent-color: var(--brand-primary); width: 16px; height: 16px; cursor: pointer; vertical-align: middle; }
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
.side-menu .sub a { padding: 11px 20px 11px 56px; font-size: 15px; }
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
.btn-secondary { background: #545b64; border-color: #545b64; color: #ffffff; }
.btn-secondary:hover, .btn-secondary:focus { background: #3f454c; border-color: #3f454c; color: #ffffff; box-shadow: none; }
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
.text-muted { color: var(--muted) !important; }
.chk-line { display: flex; align-items: center; gap: 8px; height: 38px; }
.chk-line label { margin: 0; cursor: pointer; }

/* ===== Summary, status and warnings ===== */
.summary-line { margin-bottom: 12px; font-size: 14px; color: var(--text); }
.summary-line strong { color: var(--brand-primary); }
.badge { display: inline-block; padding: 2px 8px; font-size: 12px; font-weight: 600; line-height: 1.5; color: #ffffff; border-radius: 0; }
.badge-ok { background: #3aaa55; }
.badge-bad { background: #CC0000; }
.warn-box { background: #fff8e6; border-left: 4px solid var(--warning); padding: 10px 14px; margin-bottom: 12px; font-size: 14px; color: var(--heading); }
.warn-box ul { margin: 0; padding-left: 18px; }

/* ===== Trial balance table ===== */
#tbTable { width: 100% !important; font-size: 14px; }
#tbTable thead th, #tbTable tfoot th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); white-space: nowrap; font-weight: 600; }
#tbTable tfoot th { border-top: 2px solid var(--line); }
#tbTable td { vertical-align: middle; }
.grp-row td { font-weight: 600; background: #fbfafa; }
.lv { display: inline-block; }
.lv0 { padding-left: 0; } .lv1 { padding-left: 18px; } .lv2 { padding-left: 36px; } .lv3 { padding-left: 54px; } .lv4 { padding-left: 72px; }
.px60 { width: 60px; }
.table-bordered, .table-bordered td, .table-bordered th { border-color: var(--line); }
.table-hover tbody tr:hover { background: rgba(22, 160, 74, 0.06); }
.dataTables_wrapper { font-size: 14px; }
.dataTables_wrapper .row { margin-left: 0; margin-right: 0; }
.dataTables_wrapper .dataTables_filter input { height: 34px; border: 1px solid var(--line); border-radius: 0; padding: 0 8px; }
.dataTables_wrapper .dataTables_filter input:focus { border-color: var(--brand-accent); outline: 0; box-shadow: 0 0 0 2px rgba(22, 160, 74, 0.35); }
.dt-top { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 16px; margin-bottom: .5rem; }
.dt-top .dataTables_filter { margin: 0; }
.dt-btns { max-width: 100%; overflow-x: auto; }
.dt-top .dt-buttons.btn-group { flex-wrap: nowrap !important; }
.dt-buttons .btn { font-size: 13px; padding: 3px 10px; white-space: nowrap; }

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
            $isOpen = ($key === $p['activeGroup']); ?>
            <li>
                <?php if ($subs): ?>
                    <button type="button" class="nav-btn" data-sub title="<?= dt_e($label) ?>" aria-expanded="<?= $isOpen ? 'true' : 'false' ?>" aria-controls="sub-<?= dt_e($key) ?>">
                        <?= dt_icon($icon) ?> <span><?= dt_e($label) ?></span><?= dt_icon('caret') ?>
                    </button>
                    <div class="sub<?= $isOpen ? ' show' : '' ?>" id="sub-<?= dt_e($key) ?>">
                        <?php foreach ($subs as [$subLabel, $subPage]): ?>
                            <a href="<?= dt_e($subPage) ?>"<?= ($isOpen && $subPage === $p['activePage']) ? ' class="active" aria-current="page"' : '' ?>><span><?= dt_e($subLabel) ?></span></a>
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
 * 6. PAGE MARKUP
 * ============================================================== */

/**
 * Filter card and trial balance card.
 *
 * @param string $today Today (Y-m-d).
 *
 * @return void
 */
function dt_view_report(string $today): void
{
    ?>
        <div class="row">
          <div class="col-12 mb-3">
            <div class="card">
              <div class="card-body">
                <form id="filterForm" class="form-row align-items-end" novalidate autocomplete="off">
                  <div class="form-group col-md-3 mb-md-0">
                    <label for="fAsOf">As of date <span class="req">*</span></label>
                    <input type="date" class="form-control" id="fAsOf" value="<?= dt_e($today) ?>" required aria-describedby="fAsOfFb">
                    <div class="invalid-feedback" id="fAsOfFb">A valid date is required.</div>
                  </div>
                  <div class="form-group col-md-3 mb-md-0">
                    <div class="chk-line">
                      <input type="checkbox" id="fZero">
                      <label for="fZero">Show zero balances</label>
                    </div>
                  </div>
                  <div class="form-group col-md-3 mb-0">
                    <button type="submit" class="btn btn-primary btn-sm" id="btnApply"><i class="fas fa-sync-alt mr-1" aria-hidden="true"></i> Generate</button>
                  </div>
                </form>
              </div>
            </div>
          </div>

          <div class="col-12 mb-4">
            <div class="card">
              <div class="card-body">
                <div class="card-head">
                  <h2 class="header-title">Trial Balance</h2>
                </div>

                <p class="summary-line">
                  As of <strong id="sAsOf"><?= dt_e($today) ?></strong>:
                  debit <strong id="sDebit">0.00</strong>, credit <strong id="sCredit">0.00</strong>
                  <span class="badge badge-ok" id="sStatus" hidden>Balanced</span>
                </p>

                <div class="warn-box" id="tbWarnings" role="status" aria-live="polite" hidden></div>

                <table id="tbTable" class="table table-hover table-bordered">
                  <thead>
                    <tr>
                      <th class="px60">#</th>
                      <th>Code</th>
                      <th>Account</th>
                      <th>Type</th>
                      <th class="text-right">Debit</th>
                      <th class="text-right">Credit</th>
                    </tr>
                  </thead>
                  <tbody></tbody>
                  <tfoot>
                    <tr>
                      <th colspan="4" class="text-right">Total</th>
                      <th class="text-right" id="fDebit">0.00</th>
                      <th class="text-right" id="fCredit">0.00</th>
                    </tr>
                  </tfoot>
                </table>
              </div>
            </div>
          </div>
        </div>
<?php
}

/* ================================================================
 * 7. REQUEST FLOW
 * ============================================================== */

/* ================================================================
 * LOGIN REQUIRED: dt_require_login() and dt_require_permission(8, 22) run right below.
 * ============================================================== */

dt_security_headers();

dt_require_login();
dt_require_permission(8, 22);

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

/** Same menu and permission ids as pages/dashboard.php. All pages live flat in pages/. */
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

/* Filtered, then converted to the list shape this page's sidebar loop expects: [key, label, icon, page, [[label, page], ...]]. */
$navigation = array_map(
    static fn (array $i): array => [
        $i['key'], $i['label'], $i['icon'], $i['page'],
        array_map(static fn (array $s): array => [$s['label'], $s['page']], $i['subs']),
    ],
    dt_filter_navigation($allNavigation)
);

/** @var list<array{0:string,1:string,2:string}> $userMenuAll label, page, icon (top-right menu) */
$userMenuAll = [
    ['Users',      'users.php',      'users'],
    ['Activities', 'activities.php', 'activities'],
];

$userMenuIds = ['users.php' => 1, 'activities.php' => 2];
$userMenu    = array_values(array_filter(
    $userMenuAll,
    static fn (array $m): bool => dt_has_permission(10, $userMenuIds[$m[1]] ?? 0)
));

$page = [
    'nav' => $navigation, 'userMenu' => $userMenu, 'userName' => $userName, 'initial' => $initial,
    'agencyName' => $agencyName, 'logoUrl' => $logoUrl, 'logoutUrl' => $logoutUrl,
    'csrfField' => $csrfField, 'docTitle' => 'Trial Balance', 'heading' => 'Trial Balance',
    'sub' => 'Debit and credit balance of every account as of a date.',
    'activeGroup' => 'reports', 'activePage' => 'trialbalance.php',
];

/* ---------- Render ---------- */

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

dt_render_open($page);
dt_view_report($today);
dt_render_close();

$cfg       = ['csrf' => $csrf, 'self' => 'trialbalance.php', 'today' => $today];
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$n         = dt_n();

/* ================================================================
 * 8. JAVASCRIPT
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

    function fmt(v) {
      return Number(v || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
</script>

<!-- ===================== Page JavaScript ===================== -->
<script nonce="<?= $n ?>">
    var asOfShown = CFG.today;

    function amountCol(key) {
      return {
        data: key, className: 'text-right',
        render: function (d, type) {
          if (type === 'display' || type === 'filter') { return Number(d) === 0 ? '' : fmt(d); }
          return d;
        }
      };
    }

    // Warnings box above the table (empty list hides it)
    function showWarnings(list) {
      var $w = $('#tbWarnings');
      if (!list || !list.length) { $w.empty().prop('hidden', true); return; }
      $w.html('<ul>' + $.map(list, function (m) { return '<li>' + esc(m) + '</li>'; }).join('') + '</ul>').prop('hidden', false);
    }

    // PDF (A4): the exported columns are Code, Account, Type, Debit, Credit
    function pdfCustomize(doc) {
      var tbl = null;
      $.each(doc.content, function (i, c) { if (c.table) { tbl = c.table; } });
      if (!tbl) { return; }
      tbl.widths = [55, '*', 60, 80, 80];
      $.each(tbl.body, function (i, row) {
        $.each([3, 4], function (j, k) { if (row[k]) { row[k].alignment = 'right'; } });
      });
    }

    function exportBase() {
      return {
        className: 'btn btn-secondary btn-sm',
        title: function () { return 'Trial Balance as of ' + asOfShown; },
        filename: 'Trial Balance',
        footer: true,
        exportOptions: { columns: [1, 2, 3, 4, 5] }
      };
    }

    var table = $('#tbTable').DataTable({
      autoWidth: false,
      paging: false,
      ordering: false,
      info: false,
      ajax: {
        url: URL_SELF,
        type: 'POST',
        data: function (d) {
          d.action = 'report';
          d.asof = $('#fAsOf').val();
          d.showzero = $('#fZero').is(':checked') ? 1 : 0;
          d.csrf_token = CSRF;
        },
        dataSrc: function (json) {
          $('#btnApply').prop('disabled', false);
          if (!json || !json.success) {
            if (json && json.field === 'asof') { $('#fAsOf').addClass('is-invalid').trigger('focus'); }
            toastr.error((json && json.message) || 'Could not load the trial balance.');
            return [];
          }
          asOfShown = json.asof;
          $('#sAsOf').text(json.asof);
          $('#sDebit, #fDebit').text(json.totaldebittext);
          $('#sCredit, #fCredit').text(json.totalcredittext);
          $('#sStatus')
            .removeClass('badge-ok badge-bad')
            .addClass(json.balanced ? 'badge-ok' : 'badge-bad')
            .text(json.balanced ? 'Balanced' : 'Out of balance by ' + json.difftext)
            .prop('hidden', false);
          showWarnings(json.warnings);

          return json.data;
        },
        error: function (xhr) {
          $('#btnApply').prop('disabled', false);
          if (window.console) { console.warn('Trial balance request failed (HTTP ' + (xhr && xhr.status) + ')'); }
          var msg = (xhr && xhr.responseJSON && xhr.responseJSON.message) || 'Could not load the trial balance.';
          toastr.error(msg);
        }
      },
      columns: [
        { data: null, orderable: false, searchable: false, defaultContent: '' },
        { data: 'code', render: function (d, type) { return type === 'display' ? (d ? esc(d) : '&mdash;') : d; } },
        {
          data: 'name',
          render: function (d, type, row) {
            if (type !== 'display') { return d; }
            var lv = Math.min(Number(row.level) || 0, 4);
            var h = '<span class="lv lv' + lv + '">' + esc(d) + '</span>';
            if (row.virtual) { h += ' <span class="text-muted">(not in Chart of Accounts)</span>'; }
            return h;
          }
        },
        { data: 'type', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
        amountCol('debit'),
        amountCol('credit')
      ],
      createdRow: function (row, data) {
        if (data.group) { $(row).addClass('grp-row'); }
      },
      drawCallback: function () {
        var api = this.api();
        api.column(0, { page: 'current' }).nodes().each(function (cell, i) { cell.textContent = i + 1; });
      },
      dom: "<'dt-top'<'dt-btns'B><'dt-find'f>>" +
           "<'table-scroll'tr>",
      buttons: [
        $.extend({}, exportBase(), { extend: 'copyHtml5',  text: '<i class="fas fa-copy"></i> Copy' }),
        $.extend({}, exportBase(), { extend: 'csvHtml5',   text: '<i class="fas fa-file-csv"></i> CSV' }),
        $.extend({}, exportBase(), { extend: 'excelHtml5', text: '<i class="fas fa-file-excel"></i> Excel' }),
        $.extend({}, exportBase(), { extend: 'pdfHtml5',   text: '<i class="fas fa-file-pdf"></i> PDF', orientation: 'portrait', pageSize: 'A4', customize: pdfCustomize }),
        $.extend({}, exportBase(), { extend: 'print',      text: '<i class="fas fa-print"></i> Print' })
      ],
      language: { search: 'Search:', searchPlaceholder: 'Search account...', emptyTable: 'No balances found for this date', zeroRecords: 'No accounts match your search' }
    });

    /* ---------- Generate ---------- */
    $('#fAsOf').on('input change', function () { $(this).removeClass('is-invalid'); });

    $('#filterForm').on('submit', function (e) {
      e.preventDefault();
      $('#fAsOf').removeClass('is-invalid');
      if (!/^\d{4}-\d{2}-\d{2}$/.test($('#fAsOf').val())) {
        $('#fAsOf').addClass('is-invalid').trigger('focus');
        return;
      }
      $('#btnApply').prop('disabled', true);
      table.ajax.reload(null, false);
    });
</script>
</body>
</html>