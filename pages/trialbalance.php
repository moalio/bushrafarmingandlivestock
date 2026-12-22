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
 * Same source and rules as balancesheet.php, all in integer cents:
 *   1. The ledger is journalentries / journallines only. Each movement is counted exactly once.
 *      The module tables are NEVER added to the ledger, so nothing can be double counted.
 *   2. skipbalance = 1 lines ARE included. The flag marks a cash line that receipts / payments also record.
 *      This report does not add those tables, so the flagged line is the only cash side of its entry.
 *   3. Asset register: asset purchases are moved off the account they were booked to and shown as
 *      "Supplies" / "Equipments and Other Fixed Assets" at register value (amount less adjustments).
 *   4. Nothing is forced to balance. A difference is shown, with a warning naming the likely cause.
 *
 * Every table that moves money is checked (DT_SOURCE_CHECKS): a row with no journal entry is reported as a
 * warning, because neither this page nor the balance sheet counts it.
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

/** Virtual row ids. Negative ids never collide with accounts.accountid. */
const DT_SUPPLIES   = -1;
const DT_EQUIPMENTS = -2;
const DT_UNASSIGNED = -9;

/** Rows that are not accounts of the chart: id => [name, type]. */
const DT_VIRTUAL = [
    DT_SUPPLIES   => ['Supplies (asset register)', 'Assets'],
    DT_EQUIPMENTS => ['Equipments and Other Fixed Assets (asset register)', 'Assets'],
    DT_UNASSIGNED => ['Unassigned (no account on record)', 'Other'],
];

/**
 * Tables that move money or stock value. Each entry:
 * [label, table, id column, date column, extra condition, journalentries.sourcetype patterns (SQL LIKE)].
 * A row with no matching journal entry is only REPORTED, never added to the figures.
 * If a page posts with another source type, add its pattern here.
 */
const DT_SOURCE_CHECKS = [
    ['Livestock purchases', 'purchases', 'purchaseid', 'purchasedate', 't.totalamount > 0', ['purchase']],
    ['Livestock sales', 'invoices', 'invoiceid', 'invoicedate', 't.totalamount > 0', ['sale']],
    ['Sale returns', 'salereturns', 'returnid', 'returndate', 't.totalamount > 0', ['salereturn%']],
    ['Sale refunds', 'salerefunds', 'refundid', 'refunddate', 't.amount > 0', ['salerefund%']],
    ['Receipts', 'receipts', 'receiptid', 'receiptdate', 't.amount > 0', ['receipt']],
    // The automatic "Paid with purchase" row is already inside the purchase entry.
    ['Payments', 'payments', 'paymentid', 'paymentdate', "t.amount > 0 AND (t.note IS NULL OR t.note <> 'Paid with purchase')",
        ['payment%', 'supplierpayment%', 'customerpayment%', 'lenderpayment%', 'loanpayment%']],
    ['Customer deposits', 'customerdeposits', 'depositid', 'depositdate', 't.amount > 0', ['customerdeposit', 'deposit']],
    ['Deposit usages', 'customerdepositusages', 'usageid', 'usagedate', 't.amount > 0',
        ['receiptdeposit', 'depositusage%', 'customerdepositusage%']],
    ['Deposit refunds', 'customerdepositrefunds', 'depositrefundid', 'refunddate', 't.amount > 0',
        ['customerdepositrefund%', 'depositrefund%']],
    ['Expenses', 'expenses', 'expenseid', 'expensedate', 't.amount > 0', ['expense']],
    ['Expense bills', 'expensebills', 'expensebillid', 'billdate', '1 = 1', ['expensebill']],
    ['Expense payments', 'expensepayments', 'expensepaymentid', 'paymentdate', 't.amount > 0', ['expensepayment%']],
    ['Payroll bills', 'payrollbills', 'payrollbillid', 'billdate', '1 = 1', ['payrollbill', 'payroll']],
    ['Payroll payments', 'payrollpayments', 'payrollpaymentid', 'paymentdate', 't.amount > 0', ['payrollpay%', 'salarypay%']],
    ['Account transfers', 'accounttransfers', 'transferid', 'transferdate', 't.amount > 0', ['transfer', 'accounttransfer%']],
    ["Owner's equity", 'equity', 'equityid', 'equitydate', 't.amount > 0',
        ['ownercapital%', 'ownerdraw%', 'equity%', 'capital', 'drawing%']],
    ['Raw material purchases', 'rawmaterialpurchases', 'rawmaterialpurchaseid', 'purchasedate', 't.totalamount > 0', ['rawmaterialpurchase']],
    ['Raw material adjustments', 'rawmaterialadjustments', 'rawmaterialadjustmentid', 'adjustmentdate', 't.totalcost > 0', ['rawmaterialadjust%']],
    ['WIP materials', 'workinprocessmaterials', 'workinprocessmaterialid', 'usagedate', 't.totalcost > 0', ['wipmaterial%']],
    ['WIP costs', 'workinprocesscosts', 'workinprocesscostid', 'costdate', 't.amount > 0', ['wipcost%']],
    ['WIP transfers', 'wiptransfers', 'wiptransferid', 'transferdate', 't.totalcost > 0', ['wiptransfer%']],
    ['Finished goods purchases', 'fgpurchases', 'fgpurchaseid', 'purchasedate', 't.totalamount > 0', ['fgpurchase']],
    ['Finished goods sales', 'fgsales', 'fgsaleid', 'saledate', 't.totalamount > 0', ['fgsale']],
    ['Finished goods expenses', 'fgexpenses', 'fgexpenseid', 'expensedate', 't.amount > 0', ['fgexpense%']],
    ['Finished goods adjustments', 'fgadjustments', 'fgadjustmentid', 'adjustmentdate', 't.totalcost > 0', ['fgadjust%']],
    ['Store purchases', 'livestockstorepurchases', 'purchaseid', 'purchasedate', 't.totalamount > 0', ['storepurchase']],
    ['Store issues', 'livestockstoreissues', 'issueid', 'issuedate', 't.totalcost > 0', ['storeissue%']],
    ['Store transfers', 'livestockstoretransfers', 'transferid', 'transferdate', 't.totalcost > 0',
        ['storetransfer%', 'livestockstoretransfer%']],
    ['Store adjustments', 'livestockstoreadjustments', 'adjustmentid', 'adjustmentdate', 't.totalcost > 0',
        ['storeadjust%', 'livestockstoreadjust%']],
    ['Item moves', 'itemmoves', 'itemmoveid', 'moveddate', 't.totalcost > 0', ['itemmove%', 'productmove%']],
    ['Livestock adjustments', 'livestockadjustments', 'livestockadjustmentid', 'adjustmentdate', 't.totalcost > 0', ['livestockadjust%']],
    ['Livestock expenses', 'livestockexpenses', 'livestockexpenseid', 'expensedate', 't.amount > 0', ['livestockexpense%']],
    ['Product adjustments', 'productadjustments', 'productadjustmentid', 'adjustmentdate', 't.totalcost > 0', ['productadjust%']],
    ['Livestock opening stock', 'livestock', 'livestockid', 'openingdate', 't.openingqty * t.openingcost > 0', ['livestockopening%']],
    ['Product opening stock', 'products', 'productid', 'openingdate', 't.openingqty * t.openingcost > 0',
        ['productopening%', 'productsopening%']],
    ['Investments', 'investments', 'investmentid', 'investmentdate', 't.amount > 0', ['investment']],
    ['Investment drawings', 'investmentdrawings', 'drawingid', 'drawingdate', 't.amount > 0', ['investmentdraw%']],
    ['Investment results', 'investmentresults', 'resultid', 'resultdate', 't.amount > 0',
        ['investmentresult%', 'investmentgain%', 'investmentloss%']],
    ['Profit sharing', 'profitsharings', 'profitsharingid', 'profitsharingdate', 't.totalamount > 0', ['profitshar%']],
    ['Asset purchases', 'assets', 'assetid', 'assetdate', 't.amount > 0', ['assetpurchase']],
    ['Asset adjustments', 'assetadjustments', 'adjustmentid', 'adjustmentdate', 't.amount > 0',
        ['assetadjust%', '%depreciation%', 'supply%']],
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
 * 3. LEDGER (journal, asset register, data checks)
 * ============================================================== */

/**
 * Collect a warning for the report. Pass null to read the list.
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
            dt_note($label . ' was skipped: a table or column it needs is missing (see the error log).');

            return [];
        }
        throw $e;
    }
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
 * Load the chart of accounts.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<int,array{parent:?int,code:string,name:string,type:string}> Accounts by id.
 */
function dt_load_chart(PDO $pdo): array
{
    $rows  = dt_q($pdo, 'SELECT accountid, parentaccountid, code, accountname, accounttype FROM accounts')->fetchAll();
    $chart = [];
    foreach ($rows as $r) {
        $chart[(int)$r['accountid']] = [
            'parent' => $r['parentaccountid'] === null ? null : (int)$r['parentaccountid'],
            'code'   => (string)$r['code'],
            'name'   => (string)$r['accountname'],
            'type'   => (string)$r['accounttype'],
        ];
    }

    return $chart;
}

/**
 * Build the ledger as of a date from the journal, then apply the asset register (same steps as balancesheet.php).
 *
 * @param PDO                              $pdo   Connection.
 * @param string                           $asOf  Date Y-m-d (everything dated on or before it).
 * @param array<int,array<string,mixed>>   $chart Chart of accounts.
 *
 * @return array<int,array{d:int,c:int}> Ledger by account id.
 */
function dt_build_ledger(PDO $pdo, string $asOf, array $chart): array
{
    $L = [];

    // A. Journal: every line, skipbalance = 1 included (see the file header).
    foreach (dt_rows(
        $pdo,
        'SELECT l.accountid AS acc, CAST(ROUND(SUM(l.debit) * 100) AS SIGNED) AS d, CAST(ROUND(SUM(l.credit) * 100) AS SIGNED) AS c
           FROM journallines l
           JOIN journalentries e ON e.journalentryid = l.journalentryid
          WHERE e.entrydate <= ?
          GROUP BY l.accountid',
        $asOf,
        'General journal'
    ) as $r) {
        dt_post($L, (int)$r['acc'], (int)$r['d'], (int)$r['c']);
    }

    // B. Take the asset register's journal lines out of the accounts they were booked to.
    $moved = []; // account id => cents moved off it
    foreach (dt_rows(
        $pdo,
        "SELECT l.accountid AS acc, CAST(ROUND(SUM(l.debit) * 100) AS SIGNED) AS cents
           FROM journallines l
           JOIN journalentries e ON e.journalentryid = l.journalentryid
           JOIN assets a ON a.assetid = e.sourceid
          WHERE e.sourcetype = 'assetpurchase' AND e.entrydate <= ? AND a.assetdate <= ?
          GROUP BY l.accountid",
        $asOf,
        'Asset purchases'
    ) as $r) {
        $id         = (int)$r['acc'];
        $moved[$id] = ($moved[$id] ?? 0) + (int)$r['cents'];
    }
    foreach (dt_rows(
        $pdo,
        "SELECT l.accountid AS acc, CAST(ROUND(SUM(l.credit) * 100) AS SIGNED) AS cents
           FROM journallines l
           JOIN journalentries e ON e.journalentryid = l.journalentryid
          WHERE e.entrydate <= ?
            AND (e.sourcetype LIKE 'asset%' OR e.sourcetype LIKE '%depreciation%' OR e.sourcetype LIKE 'supply%')
            AND e.sourcetype <> 'assetpurchase'
          GROUP BY l.accountid",
        $asOf,
        'Asset adjustment entries'
    ) as $r) {
        $id         = (int)$r['acc'];
        $moved[$id] = ($moved[$id] ?? 0) - (int)$r['cents'];
    }
    foreach ($moved as $id => $cents) {
        if ($cents === 0) {
            continue;
        }
        dt_post($L, $id, $cents < 0 ? -$cents : 0, $cents > 0 ? $cents : 0);
        if (isset($chart[$id]) && $chart[$id]['type'] !== 'Assets') {
            dt_note(dt_money($cents / 100) . ' of asset entries booked to ' . $chart[$id]['code'] . ' ' . $chart[$id]['name']
                . ' is shown under the asset register rows (as on the Balance Sheet).');
        }
    }

    // C. Asset register: remaining value per asset (amount - adjustments up to the date), never below 0.
    $register = 0;
    foreach (dt_rows(
        $pdo,
        'SELECT a.assettype, a.issupply, a.amount, COALESCE(j.s, 0) AS adjusted
           FROM assets a
      LEFT JOIN (SELECT assetid, SUM(amount) AS s FROM assetadjustments WHERE adjustmentdate <= ? GROUP BY assetid) j
             ON j.assetid = a.assetid
          WHERE a.assetdate <= ?',
        $asOf,
        'Asset register'
    ) as $a) {
        $remaining = max(0, (int)round((float)$a['amount'] * 100) - (int)round((float)$a['adjusted'] * 100));
        $isSupply  = (int)$a['issupply'] === 1 || (string)$a['assettype'] === 'Supply';
        dt_post($L, $isSupply ? DT_SUPPLIES : DT_EQUIPMENTS, $remaining, 0);
        $register += $remaining;
    }

    if ($register !== array_sum($moved)) {
        dt_note('Asset register (' . dt_money($register / 100) . ') does not match its journal entries ('
            . dt_money(array_sum($moved) / 100) . ').');
    }

    return $L;
}

/**
 * Data checks: journal entries that do not balance, and source rows that were never journalled.
 *
 * @param PDO    $pdo  Connection.
 * @param string $asOf Date Y-m-d.
 *
 * @return void
 */
function dt_check_sources(PDO $pdo, string $asOf): void
{
    foreach (dt_rows(
        $pdo,
        'SELECT e.journalentryid AS id, e.sourcetype AS stype, e.sourceid AS sid,
                SUM(COALESCE(l.debit, 0)) - SUM(COALESCE(l.credit, 0)) AS diff
           FROM journalentries e
      LEFT JOIN journallines l ON l.journalentryid = e.journalentryid
          WHERE e.entrydate <= ?
          GROUP BY e.journalentryid, e.sourcetype, e.sourceid
         HAVING diff <> 0
          LIMIT 10',
        $asOf,
        'Journal balance check'
    ) as $r) {
        dt_note('Journal entry #' . $r['id'] . ' (' . $r['stype'] . ' #' . $r['sid'] . ') is unbalanced by '
            . dt_money(abs((float)$r['diff'])) . '.');
    }

    foreach (DT_SOURCE_CHECKS as [$label, $table, $idCol, $dateCol, $where, $patterns]) {
        // All identifiers and patterns come from the constant above, never from user input.
        $like = implode(' OR ', array_map(static fn (string $p): string => 'je.sourcetype LIKE ' . $pdo->quote($p), $patterns));
        $rows = dt_rows(
            $pdo,
            "SELECT t.{$idCol} AS id FROM {$table} t
              WHERE t.{$dateCol} <= ? AND {$where}
                AND NOT EXISTS (SELECT 1 FROM journalentries je WHERE je.sourceid = t.{$idCol} AND ({$like}))
              ORDER BY t.{$idCol} LIMIT 6",
            $asOf,
            $label
        );
        if ($rows === []) {
            continue;
        }
        $ids = array_map(static fn (array $r): string => '#' . $r['id'], array_slice($rows, 0, 5));
        dt_note($label . ' with no journal entry (not counted): ' . implode(', ', $ids) . (count($rows) > 5 ? ' and more' : '') . '.');
    }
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
    $ledger = dt_build_ledger($pdo, $asOf, $chart);
    dt_check_sources($pdo, $asOf);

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

    // Rows that are not in the chart (asset register, unassigned, deleted accounts): shown last.
    $extra = array_values(array_filter(array_keys($ledger), static fn (int $id): bool => !isset($chart[$id])));
    usort($extra, static fn (int $x, int $y): int => abs($x) <=> abs($y));
    foreach ($extra as $id) {
        $net = $ledger[$id]['d'] - $ledger[$id]['c'];
        [$name, $type] = DT_VIRTUAL[$id] ?? ['Account #' . $id . ' (not found)', 'Other'];
        if ($id !== DT_SUPPLIES && $id !== DT_EQUIPMENTS) {
            dt_note('Some postings have no valid account. They are shown as "' . $name . '" and the Balance Sheet leaves them out.');
        }
        if ($showZero || $net !== 0) {
            $emit[] = $row($id, '', $name, $type, 0, false, true, $net);
        }
    }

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
        'warnings'        => dt_note(),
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