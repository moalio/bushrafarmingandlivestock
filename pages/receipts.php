<?php

declare(strict_types=1);

/**
 * pages/receipts.php
 * ---------------------------------------------------------------
 * Bushra Farming and Livestock: Receipts (sidebar > Accounting > Receipts).
 *
 * Money received from a CUSTOMER, a SUPPLIER (refund / advance returned) or a LENDER (loan received).
 * No invoice and no invoice-based balance: a receipt is a plain money movement with its double entry.
 *
 * DOUBLE ENTRY (journalentries + journallines, sourcetype 'receipt'), posted in the same transaction:
 *   Debit  Receipt To account (Assets, cash / bank)           -> skipbalance = 1 (receipts already counts the cash)
 *   Credit Credit account:
 *            Customer -> Accounts Receivable (Assets)
 *            Supplier -> Accounts Payable (Liability)
 *            Lender   -> Loan / Liability account (Liability)
 * Edit replaces the entry, Delete removes it. An edit or delete that would make the Receipt To account
 * negative is refused (balance rule, same formula as pages/chartofaccounts.php).
 *
 * Receipts written by the Sales page (note "Received with invoice") or linked to an invoice are shown
 * in the list but are read-only here (page and server): change them from the sale.
 *
 * REQUIRED SCHEMA CHANGE (run once in phpMyAdmin; the page shows this SQL when it is missing):
 *
 *   ALTER TABLE `receipts`
 *     MODIFY `customerid` int(10) UNSIGNED NULL,
 *     ADD COLUMN `receivedfrom` enum('Customer','Supplier','Lender') NOT NULL DEFAULT 'Customer' AFTER `receiptid`,
 *     ADD COLUMN `supplierid` int(10) UNSIGNED NULL AFTER `customerid`,
 *     ADD COLUMN `lenderid` int(10) UNSIGNED NULL AFTER `supplierid`,
 *     ADD COLUMN `creditaccountid` int(10) UNSIGNED NULL AFTER `accountid`,
 *     ADD KEY `idxreceiptssupplierid` (`supplierid`),
 *     ADD KEY `idxreceiptslenderid` (`lenderid`),
 *     ADD KEY `idxreceiptscreditaccountid` (`creditaccountid`),
 *     ADD CONSTRAINT `fkreceiptssupplierid` FOREIGN KEY (`supplierid`) REFERENCES `suppliers` (`supplierid`) ON UPDATE CASCADE,
 *     ADD CONSTRAINT `fkreceiptslenderid` FOREIGN KEY (`lenderid`) REFERENCES `lenders` (`lenderid`) ON UPDATE CASCADE,
 *     ADD CONSTRAINT `fkreceiptscreditaccountid` FOREIGN KEY (`creditaccountid`) REFERENCES `accounts` (`accountid`) ON UPDATE CASCADE;
 *
 * PAY FROM DEPOSIT (same Add Receipt form): when the customer has a deposit, "Receipt To Account" also offers the
 * Customer Deposit account. No money moves, so it is saved in customerdepositusages (oldest unpaid invoice first),
 * posted Debit Customer Deposit / Credit Accounts Receivable (sourcetype 'receiptdeposit'), and listed with the
 * receipts as "From deposit" (number D-1, D-2 ...). It can be deleted, not edited.
 *
 * Also used: customerdeposits, customerdepositusages, customerdepositrefunds, invoices.
 * Tables used: receipts, customers, suppliers, lenders, accounts, journalentries, journallines, activitylogs.
 * One page, four AJAX actions (POST, JSON): list (server-side DataTable), save, delete.
 * LOGIN REQUIRED: dt_require_login() and dt_require_permission(7, 2). Single tenant: no agency id.
 * ---------------------------------------------------------------
 */

if (!defined('DT_ALLOW_CDN')) {
    define('DT_ALLOW_CDN', true); // opt-in: allows the vetted CDN hosts in the CSP for this page only (before db.php sends headers)
}

require_once __DIR__ . '/../db.php';

/* ================================================================
 * 1. CONSTANTS AND CONFIG
 * ============================================================== */

const DT_MAX_NOTE   = 255;
const DT_MAX_PAGE   = 1000;
const DT_PARTY_TYPES = ['Customer', 'Lender'];

/** Note written by the Sales page with an invoice: such receipts are read-only here. */
const DT_AUTO_NOTE = 'Received with invoice';

const DT_JOURNAL_SOURCE = 'receipt'; // journalentries.sourcetype (varchar(20))

/** Receipt paid from the deposit: journalentries.sourcetype (sourceid = customerdepositusages.usageid) and default note. */
const DT_USAGE_SOURCE = 'receiptdeposit';
const DT_USAGE_NOTE   = 'Paid from deposit';

const BF_WALKIN_NAME      = 'Walk-in';
const BF_NO_SUPPLIER_NAME = 'None';

/** Balance of a person in minor units (Customer: owes us, Supplier: holds our money, Lender: total received). */
function dt_party_balance(PDO $pdo, string $type, int $id, int $skipReceipt = 0): int
{
    $sum = static fn (string $sql, array $p): int => dt_sum_to_minor((string)dt_q($pdo, $sql, $p)->fetchColumn());
    $col = match ($type) {
        'Supplier' => 'supplierid',
        'Lender'   => 'lenderid',
        default    => 'customerid',
    };
    $received = $sum(
        "SELECT COALESCE(SUM(amount), 0) FROM receipts WHERE receivedfrom = :t AND `{$col}` = :id AND receiptid <> :skip",
        ['t' => $type, 'id' => $id, 'skip' => $skipReceipt]
    );
    if ($type === 'Lender') {
        // Loan given out: money paid to the lender (payments page) minus money already received back
        return dt_sum_to_minor((string)dt_q($pdo, "SELECT COALESCE(SUM(amount), 0) FROM payments WHERE paidto = 'Lender' AND lenderid = :id", ['id' => $id])->fetchColumn()) - $received;
    }
    if ($type === 'Supplier') {
        return $sum('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE supplierid = :id', ['id' => $id])
            - $sum('SELECT COALESCE(SUM(totalamount), 0) FROM purchases WHERE supplierid = :id', ['id' => $id])
            - $received;
    }

    return $sum('SELECT COALESCE(SUM(totalamount), 0) FROM invoices WHERE customerid = :id', ['id' => $id])
        - $received
        - $sum('SELECT COALESCE(SUM(totalamount), 0) FROM salereturns WHERE customerid = :id', ['id' => $id])
        + $sum('SELECT COALESCE(SUM(amount), 0) FROM salerefunds WHERE customerid = :id', ['id' => $id])
        - $sum('SELECT COALESCE(SUM(amount), 0) FROM customerdepositusages WHERE customerid = :id', ['id' => $id]);
}

/** AJAX: balance of the selected person (the receipt being edited is left out). */
function dt_act_balance(PDO $pdo): array
{
    $type  = (string)($_POST['receivedfrom'] ?? '');
    $party = (int)($_POST['partyid'] ?? 0);
    if (!in_array($type, DT_PARTY_TYPES, true) || $party <= 0) {
        return dt_fail('Select a person first.');
    }
    $minor = dt_party_balance($pdo, $type, $party, max(0, (int)($_POST['receiptid'] ?? 0)));

    $deposit = $type === 'Customer' ? dt_deposit_balance($pdo, $party) : 0;

    return [
        'success' => true, 'balance' => dt_format_minor($minor),
        'deposit' => $deposit > 0 ? dt_format_minor($deposit) : '',
    ];
}

const DT_LOGO_FILE = 'bushrofarmingandlivestocklogo.png'; // preferred logo file name
const DT_LOGO_DIRS = ['uploads', 'assets', 'images'];     // folders next to pages/ searched for the logo (in this order)

/**
 * Amount sources of the account balance (same formula as pages/chartofaccounts.php):
 * [table, account column, sign (1 adds, -1 subtracts)]. A missing table or column is logged and skipped.
 */
const DT_BALANCE_SOURCES = [
    ['receipts', 'accountid', 1],
    ['payments', 'accountid', -1],
    ['accounttransfers', 'toaccountid', 1],
    ['accounttransfers', 'fromaccountid', -1],
    ['expenses', 'paidfromaccountid', -1],
    ['salerefunds', 'accountid', -1],
];

/** SQL shown when the receipts table still has the old structure. */
const DT_SETUP_SQL = "ALTER TABLE `receipts`
  MODIFY `customerid` int(10) UNSIGNED NULL,
  ADD COLUMN `receivedfrom` enum('Customer','Supplier','Lender') NOT NULL DEFAULT 'Customer' AFTER `receiptid`,
  ADD COLUMN `supplierid` int(10) UNSIGNED NULL AFTER `customerid`,
  ADD COLUMN `lenderid` int(10) UNSIGNED NULL AFTER `supplierid`,
  ADD COLUMN `creditaccountid` int(10) UNSIGNED NULL AFTER `accountid`,
  ADD KEY `idxreceiptssupplierid` (`supplierid`),
  ADD KEY `idxreceiptslenderid` (`lenderid`),
  ADD KEY `idxreceiptscreditaccountid` (`creditaccountid`),
  ADD CONSTRAINT `fkreceiptssupplierid` FOREIGN KEY (`supplierid`) REFERENCES `suppliers` (`supplierid`) ON UPDATE CASCADE,
  ADD CONSTRAINT `fkreceiptslenderid` FOREIGN KEY (`lenderid`) REFERENCES `lenders` (`lenderid`) ON UPDATE CASCADE,
  ADD CONSTRAINT `fkreceiptscreditaccountid` FOREIGN KEY (`creditaccountid`) REFERENCES `accounts` (`accountid`) ON UPDATE CASCADE;";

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
if (!function_exists('dt_current_user_id')) {
    /**
     * Signed-in user id for the activity log (null when unknown).
     *
     * @return int|null User id.
     */
    function dt_current_user_id(): ?int
    {
        $id = $_SESSION['user_id'] ?? null;

        return is_int($id) && $id > 0 ? $id : null;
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
 * Keep only the sidebar entries the signed-in user may open.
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
 * Convert a validated decimal string (digits, optional dot) to integer minor units (scale 2). No float involved.
 *
 * @param string $raw Validated decimal string.
 *
 * @return int Minor units.
 */
function dt_decimal_to_minor(string $raw): int
{
    $parts = explode('.', $raw, 2);
    $frac  = str_pad($parts[1] ?? '', 2, '0');

    return (int)$parts[0] * 100 + (int)substr($frac, 0, 2);
}

/**
 * Convert minor units back to a 2-decimal string ("1250" gives "12.50").
 *
 * @param int $minor Minor units.
 *
 * @return string Decimal string.
 */
function dt_minor_to_decimal(int $minor): string
{
    return intdiv($minor, 100) . '.' . str_pad((string)($minor % 100), 2, '0', STR_PAD_LEFT);
}

/**
 * Convert a database SUM text (optional sign, digits, optional dot) to signed minor units.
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
 * Format signed minor units for a message: "$1,234.50" (a negative amount gives "-$5.00").
 *
 * @param int $minor Signed minor units.
 *
 * @return string Formatted amount.
 */
function dt_format_minor(int $minor): string
{
    $abs = abs($minor);

    return ($minor < 0 ? '-' : '') . '$' . number_format(intdiv($abs, 100)) . '.' . str_pad((string)($abs % 100), 2, '0', STR_PAD_LEFT);
}

/* ================================================================
 * 3. SHARED BUSINESS RULES (read and validate, load and lock, balance, journal, log)
 * ============================================================== */

/**
 * Read and validate the posted receipt fields (used by save, before the transaction).
 *
 * @return array{id:int,from:string,party:int,account:int,credit:int,amount:int,date:string,note:?string} Clean fields (amount in minor units).
 *
 * @throws DtFail On invalid input.
 */
function dt_read_receipt_input(): array
{
    $id        = max(0, (int)($_POST['receiptid'] ?? 0));
    $from      = trim((string)($_POST['receivedfrom'] ?? ''));
    $party     = (int)($_POST['partyid'] ?? 0);
    $account   = (int)($_POST['accountid'] ?? 0);
    $credit    = (int)($_POST['creditaccountid'] ?? 0);
    $rawAmount = trim((string)($_POST['amount'] ?? ''));
    $date      = trim((string)($_POST['receiptdate'] ?? ''));
    $note      = trim((string)($_POST['note'] ?? ''));

    if (!in_array($from, DT_PARTY_TYPES, true)) {
        throw new DtFail('Select who the money was received from.', false, 'receivedfrom');
    }
    if ($party <= 0) {
        throw new DtFail($from . ' is required.', false, 'partyid');
    }
    if ($account <= 0) {
        throw new DtFail('Receipt To account is required.', false, 'accountid');
    }
    if ($credit <= 0) {
        throw new DtFail('Credit account is required.', false, 'creditaccountid');
    }
    if ($account === $credit) {
        throw new DtFail('The credit account must be different from the Receipt To account.', false, 'creditaccountid');
    }
    if (preg_match('/^\d{1,9}(\.\d{1,2})?$/D', $rawAmount) !== 1 || dt_decimal_to_minor($rawAmount) <= 0) {
        throw new DtFail('Amount must be greater than 0, with up to 2 decimals (maximum 999,999,999.99).', false, 'amount');
    }
    if (!dt_valid_date($date)) {
        throw new DtFail('A valid date is required.', false, 'receiptdate');
    }
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('The note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }
    if ($note !== '' && mb_strtolower($note) === mb_strtolower(DT_AUTO_NOTE)) {
        throw new DtFail('This note is reserved.', false, 'note');
    }

    return [
        'id' => $id, 'from' => $from, 'party' => $party, 'account' => $account, 'credit' => $credit,
        'amount' => dt_decimal_to_minor($rawAmount), 'date' => $date, 'note' => $note === '' ? null : $note,
    ];
}

/**
 * Name of the customer, supplier or lender of a receipt.
 *
 * @param PDO    $pdo  Connection.
 * @param string $type Customer | Supplier | Lender.
 * @param int    $id   Party id.
 *
 * @return string Name.
 *
 * @throws DtFail When the party does not exist.
 */
function dt_party_name(PDO $pdo, string $type, int $id): string
{
    [$table, $col] = match ($type) {
        'Supplier' => ['suppliers', 'supplierid'],
        'Lender'   => ['lenders', 'lenderid'],
        default    => ['customers', 'customerid'],
    };
    $name = dt_q($pdo, "SELECT name FROM `{$table}` WHERE `{$col}` = :id", ['id' => $id])->fetchColumn();
    if ($name === false) {
        throw new DtFail('The selected ' . strtolower($type) . ' does not exist.', false, 'partyid');
    }

    return (string)$name;
}

/**
 * Check that an account exists, is ON, is a posting (leaf) account of the wanted type.
 *
 * @param PDO    $pdo   Connection.
 * @param int    $id    Account id.
 * @param string $type  Assets | Liability.
 * @param string $label Label for the message.
 * @param string $field Field key for the browser.
 *
 * @return void
 *
 * @throws DtFail When the account is not valid.
 */
function dt_check_posting_account(PDO $pdo, int $id, string $type, string $label, string $field): void
{
    $row = dt_q(
        $pdo,
        'SELECT a.accounttype, a.status, (SELECT COUNT(*) FROM accounts c WHERE c.parentaccountid = a.accountid) AS kids
           FROM accounts a WHERE a.accountid = :id',
        ['id' => $id]
    )->fetch();
    if (!is_array($row)) {
        throw new DtFail('The selected ' . $label . ' does not exist.', false, $field);
    }
    if (strtoupper((string)$row['status']) !== 'ON') {
        throw new DtFail('The selected ' . $label . ' is OFF in the Chart of Accounts.', false, $field);
    }
    if ((string)$row['accounttype'] !== $type) {
        throw new DtFail('The ' . $label . ' must be an ' . ($type === 'Assets' ? 'Assets' : 'Liability') . ' account.', false, $field);
    }
    if ((int)$row['kids'] > 0) {
        throw new DtFail('The ' . $label . ' is a group account. Select one of its sub-accounts.', false, $field);
    }
}

/**
 * Lock account rows FOR UPDATE, always in ascending id order. Call inside a transaction.
 *
 * @param PDO       $pdo Connection.
 * @param list<int> $ids Account ids (any order, duplicates allowed).
 *
 * @return void
 */
function dt_lock_accounts(PDO $pdo, array $ids): void
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
    if ($ids === []) {
        return;
    }
    sort($ids);
    $marks  = [];
    $params = [];
    foreach ($ids as $k => $id) {
        $marks[]          = ':a' . $k;
        $params['a' . $k] = $id;
    }
    dt_q($pdo, 'SELECT accountid FROM accounts WHERE accountid IN (' . implode(', ', $marks) . ') ORDER BY accountid ASC FOR UPDATE', $params)->fetchAll();
}

/**
 * Balance of one account in signed minor units, same formula as pages/chartofaccounts.php (see DT_BALANCE_SOURCES).
 * A missing table or column (SQLSTATE 42S02 / 42S22) is logged and skipped.
 *
 * @param PDO $pdo       Connection.
 * @param int $accountId Account id.
 *
 * @return int Balance in minor units.
 *
 * @throws PDOException On a database error other than a missing table or column.
 */
function dt_account_balance(PDO $pdo, int $accountId): int
{
    $balance = 0;
    foreach (DT_BALANCE_SOURCES as [$table, $column, $sign]) {
        try {
            $raw = dt_q($pdo, "SELECT COALESCE(SUM(amount), 0) FROM `{$table}` WHERE `{$column}` = :id", ['id' => $accountId])->fetchColumn();
        } catch (PDOException $e) {
            if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
                dt_log_error('[receipts balances] skipped ' . $table . '.' . $column . ': ' . dt_describe_throwable($e));
                continue;
            }
            throw $e;
        }
        $balance += $sign * dt_sum_to_minor((string)$raw);
    }

    return $balance;
}

/**
 * Refuse a change that would leave the Receipt To account with a negative balance (call after the change, inside the transaction).
 *
 * @param PDO    $pdo       Connection.
 * @param int    $accountId Account id.
 * @param string $verb      "change" | "delete" (for the message).
 *
 * @return void
 *
 * @throws DtFail When the balance would be negative.
 */
function dt_assert_balance_ok(PDO $pdo, int $accountId, string $verb): void
{
    if ($accountId <= 0) {
        return;
    }
    $balance = dt_account_balance($pdo, $accountId);
    if ($balance >= 0) {
        return;
    }
    $a     = dt_q($pdo, 'SELECT code, accountname FROM accounts WHERE accountid = :id', ['id' => $accountId])->fetch();
    $label = is_array($a) ? (string)$a['code'] . ' ' . (string)$a['accountname'] : '#' . $accountId;
    throw new DtFail('Cannot ' . $verb . ': the money of this receipt was already spent. The balance of ' . $label . ' would be ' . dt_format_minor($balance) . '.', false, 'accountid');
}

/**
 * Load and lock (FOR UPDATE) a receipt. Call inside a transaction.
 *
 * @param PDO $pdo       Connection.
 * @param int $receiptId Receipt id.
 *
 * @return array<string,mixed> Receipt row.
 *
 * @throws DtFail When not found.
 */
function dt_lock_receipt(PDO $pdo, int $receiptId): array
{
    $row = dt_q(
        $pdo,
        'SELECT receiptid, receivedfrom, customerid, supplierid, lenderid, accountid, creditaccountid, invoiceid, amount, note
           FROM receipts WHERE receiptid = :id FOR UPDATE',
        ['id' => $receiptId]
    )->fetch();
    if (!is_array($row)) {
        throw new DtFail('Receipt not found.');
    }

    return $row;
}

/**
 * Whether a receipt belongs to a sale (automatic note or linked to an invoice): it is read-only here.
 *
 * @param array<string,mixed> $row Receipt row with note and invoiceid.
 *
 * @return bool True for a read-only receipt.
 */
function dt_is_locked(array $row): bool
{
    return (string)($row['note'] ?? '') === DT_AUTO_NOTE || (!empty($row['invoiceid']) && (int)$row['invoiceid'] > 0);
}

/**
 * Refuse a change to a read-only receipt.
 *
 * @param array<string,mixed> $row Locked receipt row.
 *
 * @return void
 *
 * @throws DtFail When the receipt is read-only.
 */
function dt_assert_manual(array $row): void
{
    if (dt_is_locked($row)) {
        throw new DtFail('This receipt belongs to a sale. Change it from the sale.');
    }
}

/**
 * Remove the journal entry (and its lines) of a receipt. A missing journal table is logged and skipped.
 *
 * @param PDO $pdo       Connection.
 * @param int $receiptId Receipt id.
 *
 * @return void
 *
 * @throws PDOException On a database error other than a missing table or column.
 */
function dt_journal_delete(PDO $pdo, int $receiptId): void
{
    try {
        dt_q(
            $pdo,
            'DELETE l FROM journallines l INNER JOIN journalentries e ON e.journalentryid = l.journalentryid
              WHERE e.sourcetype = :t AND e.sourceid = :s',
            ['t' => DT_JOURNAL_SOURCE, 's' => $receiptId]
        );
        dt_q($pdo, 'DELETE FROM journalentries WHERE sourcetype = :t AND sourceid = :s', ['t' => DT_JOURNAL_SOURCE, 's' => $receiptId]);
    } catch (PDOException $e) {
        if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
            dt_log_error('[receipts journal delete] skipped: ' . dt_describe_throwable($e));

            return;
        }
        throw $e;
    }
}

/**
 * Post the balanced double entry of a receipt (inside the receipt transaction):
 * Debit the Receipt To account (skipbalance = 1, the receipts table already counts the cash), Credit the credit account.
 *
 * @param PDO    $pdo         Connection.
 * @param int    $receiptId   Receipt id.
 * @param string $date        Entry date (Y-m-d).
 * @param string $description Text.
 * @param int    $debit       Receipt To account id.
 * @param int    $credit      Credit account id.
 * @param int    $minor       Amount in minor units.
 *
 * @return void
 *
 * @throws DtFail When the journal tables are missing.
 */
function dt_journal_post(PDO $pdo, int $receiptId, string $date, string $description, int $debit, int $credit, int $minor): void
{
    try {
        dt_q(
            $pdo,
            'INSERT INTO journalentries (entrydate, sourcetype, sourceid, description, totalamount) VALUES (:d, :t, :s, :x, :a)',
            ['d' => $date, 't' => DT_JOURNAL_SOURCE, 's' => $receiptId, 'x' => mb_substr($description, 0, 255), 'a' => dt_minor_to_decimal($minor)]
        );
        $entryId = (int)$pdo->lastInsertId();
        $ins     = $pdo->prepare('INSERT INTO journallines (journalentryid, accountid, debit, credit, skipbalance) VALUES (:j, :a, :dr, :cr, :sk)');
        $ins->execute(['j' => $entryId, 'a' => $debit, 'dr' => dt_minor_to_decimal($minor), 'cr' => '0.00', 'sk' => 1]);
        $ins->execute(['j' => $entryId, 'a' => $credit, 'dr' => '0.00', 'cr' => dt_minor_to_decimal($minor), 'sk' => 0]);
    } catch (PDOException $e) {
        if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
            dt_log_error('[receipts journal] ' . dt_describe_throwable($e));
            throw new DtFail('The journal tables are missing. Run the journal SQL in phpMyAdmin first. Nothing was saved.');
        }
        throw $e;
    }
}

/**
 * Activity text of a receipt.
 *
 * @param string $verb      added | updated | deleted.
 * @param int    $receiptId Receipt id.
 * @param string $from      Customer | Supplier | Lender.
 * @param string $party     Party name.
 *
 * @return string Description.
 */
function dt_receipt_text(string $verb, int $receiptId, string $from, string $party): string
{
    return 'Receipt ' . $verb . ': #' . $receiptId . ' from ' . strtolower($from) . ' ' . $party;
}

/**
 * Write a receipt activity row (call before commit) with the signed-in user.
 *
 * @param PDO    $pdo    Connection.
 * @param string $action Add | Update | Delete.
 * @param string $text   Description.
 *
 * @return void
 */
function dt_log_receipt(PDO $pdo, string $action, string $text): void
{
    dt_q(
        $pdo,
        'INSERT INTO activitylogs (userid, action, description, activitydate) VALUES (:u, :a, :d, NOW())',
        ['u' => dt_current_user_id(), 'a' => $action, 'd' => mb_substr($text, 0, 255)]
    );
}

/* ================================================================
 * 4. AJAX ACTIONS (one small function per action)
 * ============================================================== */

/**
 * List receipts (DataTables server-side).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 */
function dt_act_list(PDO $pdo): array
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

    $party = "CASE r.receivedfrom WHEN 'Supplier' THEN s.name WHEN 'Lender' THEN l.name ELSE c.name END";

    $orderMap = [
        1 => 'r.receiptid', 2 => 'r.receivedfrom', 3 => $party, 4 => 'a.accountname',
        5 => 'ca.accountname', 6 => 'r.amount', 7 => 'r.receiptdate',
    ];
    $colIdx = 1;
    $dir    = 'DESC';
    if (isset($_POST['order'][0]) && is_array($_POST['order'][0])) {
        $colIdx = (int)($_POST['order'][0]['column'] ?? 1);
        $dir    = ((string)($_POST['order'][0]['dir'] ?? '') === 'asc') ? 'ASC' : 'DESC';
    }
    $orderCol = $orderMap[$colIdx] ?? 'r.receiptid';

    $source = "(SELECT receiptid, receivedfrom, customerid, supplierid, lenderid, accountid, creditaccountid,
                       invoiceid, amount, receiptdate, note, 0 AS fromdeposit
                  FROM receipts
                UNION ALL
                SELECT u.usageid, 'Customer', u.customerid, NULL, NULL, dl.accountid, cl.accountid,
                       NULL, u.amount, u.usagedate, u.note COLLATE utf8mb4_unicode_ci, 1
                  FROM customerdepositusages u
                 INNER JOIN journalentries e ON e.sourcetype = '" . DT_USAGE_SOURCE . "' AND e.sourceid = u.usageid
                 INNER JOIN journallines dl ON dl.journalentryid = e.journalentryid AND dl.debit > 0
                 INNER JOIN journallines cl ON cl.journalentryid = e.journalentryid AND cl.credit > 0)";

    $from = 'FROM ' . $source . ' r
             LEFT JOIN customers c ON c.customerid = r.customerid
             LEFT JOIN suppliers s ON s.supplierid = r.supplierid
             LEFT JOIN lenders l ON l.lenderid = r.lenderid
             LEFT JOIN accounts a ON a.accountid = r.accountid
             LEFT JOIN accounts ca ON ca.accountid = r.creditaccountid';

    $recordsTotal = (int)dt_q($pdo, "SELECT COUNT(*) FROM {$source} r")->fetchColumn();

    $where  = '';
    $params = [];
    if ($search !== '') {
        $like    = '%' . addcslashes($search, '\\%_') . '%';
        $likeNum = '%' . addcslashes(str_replace(',', '', $search), '\\%_') . '%';
        $where   = "WHERE (CAST(r.receiptid AS CHAR) LIKE :s1
                      OR r.receivedfrom LIKE :s2
                      OR {$party} LIKE :s3
                      OR CONCAT(COALESCE(a.code, ''), ' ', COALESCE(a.accountname, '')) LIKE :s4
                      OR CONCAT(COALESCE(ca.code, ''), ' ', COALESCE(ca.accountname, '')) LIKE :s5
                      OR CAST(ROUND(r.amount, 2) AS CHAR) LIKE :s6
                      OR CAST(r.receiptdate AS CHAR) LIKE :s7
                      OR r.note LIKE :s8)";
        $params  = ['s1' => $like, 's2' => $like, 's3' => $like, 's4' => $like, 's5' => $like, 's6' => $likeNum, 's7' => $like, 's8' => $like];
    }

    $recordsFiltered = (int)dt_q($pdo, "SELECT COUNT(*) {$from} {$where}", $params)->fetchColumn();

    $limit = $length > 0 ? ' LIMIT ' . $length . ' OFFSET ' . $start : '';
    $rows  = dt_q(
        $pdo,
        "SELECT r.receiptid, r.receivedfrom, r.customerid, r.supplierid, r.lenderid, {$party} AS partyname,
                r.accountid, a.code AS accountcode, a.accountname,
                r.creditaccountid, ca.code AS creditcode, ca.accountname AS creditaccountname,
                r.invoiceid, r.amount, r.receiptdate, r.note, r.fromdeposit
           {$from} {$where}
       ORDER BY {$orderCol} {$dir}, r.receiptid DESC" . $limit,
        $params
    )->fetchAll();

    $data = [];
    foreach ($rows as $r) {
        $type   = (string)$r['receivedfrom'];
        $partyId = $type === 'Supplier' ? $r['supplierid'] : ($type === 'Lender' ? $r['lenderid'] : $r['customerid']);
        $data[] = [
            'receiptid'       => (int)$r['receiptid'],
            'receivedfrom'    => $type,
            'partyid'         => $partyId !== null ? (int)$partyId : 0,
            'partyname'       => (string)($r['partyname'] ?? ''),
            'accountid'       => $r['accountid'] !== null ? (int)$r['accountid'] : 0,
            'accountname'     => trim((string)($r['accountcode'] ?? '') . ' ' . (string)($r['accountname'] ?? '')),
            'creditaccountid' => $r['creditaccountid'] !== null ? (int)$r['creditaccountid'] : 0,
            'creditname'      => trim((string)($r['creditcode'] ?? '') . ' ' . (string)($r['creditaccountname'] ?? '')),
            'amount'          => dt_minor_to_decimal(dt_sum_to_minor((string)$r['amount'])),
            'receiptdate'     => substr((string)$r['receiptdate'], 0, 10),
            'note'            => (string)($r['note'] ?? ''),
            'locked'          => dt_is_locked($r),
            'fromdeposit'     => (int)$r['fromdeposit'] === 1,
        ];
    }

    return [
        'success' => true, 'draw' => $draw, 'recordsTotal' => $recordsTotal,
        'recordsFiltered' => $recordsFiltered, 'data' => $data,
    ];
}

/**
 * Add (id = 0) or edit a manual receipt with its double entry (one transaction).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On invalid input or a broken rule.
 */
function dt_act_save(PDO $pdo): array
{
    if (!empty($_POST['fromdeposit'])) {
        return dt_save_from_deposit($pdo);
    }
    $d = dt_read_receipt_input();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        $old = null;
        if ($d['id'] > 0) {
            $old = dt_lock_receipt($pdo, $d['id']);
            dt_assert_manual($old);
        }

        /* Lock the person first, so two receipts cannot use the same balance. */
        [$pTable, $pCol] = match ($d['from']) {
            'Supplier' => ['suppliers', 'supplierid'],
            'Lender'   => ['lenders', 'lenderid'],
            default    => ['customers', 'customerid'],
        };
        dt_q($pdo, "SELECT `{$pCol}` FROM `{$pTable}` WHERE `{$pCol}` = :id FOR UPDATE", ['id' => $d['party']])->fetchAll();
        $partyName = dt_party_name($pdo, $d['from'], $d['party']);

        /* An edit that keeps the same person and does not raise the amount is always allowed. */
        $notRaised = $old !== null
            && (string)$old['receivedfrom'] === $d['from']
            && (int)$old[$pCol] === $d['party']
            && $d['amount'] <= dt_decimal_to_minor((string)$old['amount']);
        if ($d['from'] !== 'Lender' && !$notRaised) {
            $due = dt_party_balance($pdo, $d['from'], $d['party'], $d['id']);
            if ($d['amount'] > $due) {
                throw new DtFail('Amount is higher than the balance of ' . $partyName . ' (' . dt_format_minor($due) . ').', false, 'amount');
            }
        }
        dt_check_posting_account($pdo, $d['account'], 'Assets', 'Receipt To account', 'accountid');
        dt_check_posting_account($pdo, $d['credit'], $d['from'] === 'Supplier' ? 'Liability' : 'Assets', 'credit account', 'creditaccountid');

        $oldAccount = $old !== null ? (int)($old['accountid'] ?? 0) : 0;
        $oldMinor   = $old !== null ? dt_decimal_to_minor((string)$old['amount']) : 0;
        dt_lock_accounts($pdo, [$oldAccount, $d['account'], $d['credit']]);

        $values = [
            'f'  => $d['from'],
            'c'  => $d['from'] === 'Customer' ? $d['party'] : null,
            's'  => $d['from'] === 'Supplier' ? $d['party'] : null,
            'l'  => $d['from'] === 'Lender' ? $d['party'] : null,
            'a'  => $d['account'],
            'ca' => $d['credit'],
            'm'  => dt_minor_to_decimal($d['amount']),
            'd'  => $d['date'],
            'n'  => $d['note'],
        ];

        if ($d['id'] > 0) {
            dt_q(
                $pdo,
                'UPDATE receipts
                    SET receivedfrom = :f, customerid = :c, supplierid = :s, lenderid = :l, accountid = :a,
                        creditaccountid = :ca, amount = :m, receiptdate = :d, note = :n
                  WHERE receiptid = :id',
                $values + ['id' => $d['id']]
            );
            $receiptId = $d['id'];
            dt_journal_delete($pdo, $receiptId);
        } else {
            dt_q(
                $pdo,
                'INSERT INTO receipts (receivedfrom, customerid, supplierid, lenderid, accountid, creditaccountid, amount, receiptdate, note)
                 VALUES (:f, :c, :s, :l, :a, :ca, :m, :d, :n)',
                $values
            );
            $receiptId = (int)$pdo->lastInsertId();
        }

        dt_journal_post(
            $pdo,
            $receiptId,
            $d['date'],
            'Receipt #' . $receiptId . ' from ' . strtolower($d['from']) . ' ' . $partyName,
            $d['account'],
            $d['credit'],
            $d['amount']
        );

        /* Balance rule: money taken out of the old Receipt To account must not make it negative. */
        if ($old !== null && $oldAccount > 0 && ($oldAccount !== $d['account'] || $d['amount'] < $oldMinor)) {
            dt_assert_balance_ok($pdo, $oldAccount, 'change');
        }

        if ($d['id'] > 0) {
            dt_log_receipt($pdo, 'Update', dt_receipt_text('updated', $receiptId, $d['from'], $partyName));

            return ['success' => true, 'message' => 'Receipt updated successfully.', 'receiptid' => $receiptId];
        }
        dt_log_receipt($pdo, 'Add', dt_receipt_text('added', $receiptId, $d['from'], $partyName));

        return ['success' => true, 'message' => 'Receipt added successfully.', 'receiptid' => $receiptId];
    });
}

/**
 * Delete a manual receipt and its journal entry (one transaction).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When not found, read-only or the money was already spent.
 */
function dt_act_delete(PDO $pdo): array
{
    if (!empty($_POST['fromdeposit'])) {
        return dt_delete_from_deposit($pdo);
    }
    $receiptId = max(0, (int)($_POST['receiptid'] ?? 0));

    return dt_transaction(static function (PDO $pdo) use ($receiptId): array {
        $r = dt_lock_receipt($pdo, $receiptId);
        dt_assert_manual($r);

        $type      = (string)($r['receivedfrom'] ?? 'Customer');
        $partyId   = (int)($type === 'Supplier' ? $r['supplierid'] : ($type === 'Lender' ? $r['lenderid'] : $r['customerid']));
        $partyName = '';
        try {
            $partyName = $partyId > 0 ? dt_party_name($pdo, $type, $partyId) : '';
        } catch (DtFail $e) {
            $partyName = '';
        }
        $account = (int)($r['accountid'] ?? 0);
        dt_lock_accounts($pdo, [$account, (int)($r['creditaccountid'] ?? 0)]);

        dt_journal_delete($pdo, $receiptId);
        dt_q($pdo, 'DELETE FROM receipts WHERE receiptid = :id', ['id' => $receiptId]);

        dt_assert_balance_ok($pdo, $account, 'delete');

        dt_log_receipt($pdo, 'Delete', dt_receipt_text('deleted', $receiptId, $type, $partyName));

        return ['success' => true, 'message' => 'Receipt deleted successfully.'];
    });
}

/**
 * AJAX: data of one saved receipt for the Send Receipt box (email, WhatsApp, print).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 */
function dt_act_receipt(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['receiptid'] ?? 0));
    $row = dt_q(
        $pdo,
        'SELECT r.receiptid, r.receivedfrom, r.customerid, r.supplierid, r.lenderid, r.amount, r.receiptdate, r.note,
                a.code AS accountcode, a.accountname, ca.code AS creditcode, ca.accountname AS creditaccountname
           FROM receipts r
           LEFT JOIN accounts a ON a.accountid = r.accountid
           LEFT JOIN accounts ca ON ca.accountid = r.creditaccountid
          WHERE r.receiptid = :id',
        ['id' => $id]
    )->fetch();
    if (!is_array($row)) {
        return dt_fail('Receipt not found.');
    }

    $type    = (string)$row['receivedfrom'];
    $partyId = (int)($type === 'Supplier' ? $row['supplierid'] : ($type === 'Lender' ? $row['lenderid'] : $row['customerid']));
    $sql     = match ($type) {
        'Supplier' => "SELECT name, COALESCE(contact, '') AS phone FROM suppliers WHERE supplierid = :id",
        'Lender'   => "SELECT name, COALESCE(contact, '') AS phone FROM lenders WHERE lenderid = :id",
        default    => "SELECT name, COALESCE(NULLIF(companycontact, ''), NULLIF(representativecontact, ''), '') AS phone FROM customers WHERE customerid = :id",
    };
    $party = dt_q($pdo, $sql, ['id' => $partyId])->fetch();
    $co    = dt_company_profile($pdo);

    return [
        'success' => true,
        'receipt' => [
            'company'   => $co['name'],
            'cophone'   => $co['phone'],
            'coemail'   => $co['email'],
            'coaddress' => $co['address'],
            'cologo'    => $co['logo'],
            'no'      => (int)$row['receiptid'],
            'from'    => $type,
            'party'   => is_array($party) ? (string)$party['name'] : '',
            'phone'   => is_array($party) ? (string)$party['phone'] : '',
            'amount'  => dt_minor_to_decimal(dt_sum_to_minor((string)$row['amount'])),
            'date'    => substr((string)$row['receiptdate'], 0, 10),
            'method'  => trim((string)($row['accountname'] ?? '')),
            'balance' => (($type === 'Customer' || $type === 'Lender') && $partyId > 0)
                ? dt_minor_to_decimal(max(0, dt_party_balance($pdo, $type, $partyId)))
                : null,
            'note'    => (string)($row['note'] ?? ''),
        ],
    ];
}

/**
 * Company profile (name, phone, email, address) and logo as a PNG/JPEG data URI for the receipt PDF.
 * Same source as the invoices: companyprofile. A missing table or column falls back to the defaults.
 *
 * @param PDO $pdo Connection.
 *
 * @return array{name:string,phone:string,email:string,address:string,logo:string} Profile.
 */
function dt_company_profile(PDO $pdo): array
{
    $co   = ['name' => 'Bushra Farming and Livestock', 'phone' => '', 'email' => '', 'address' => '', 'logo' => ''];
    $file = '';
    $r    = false;
    try {
        $r = dt_q($pdo, 'SELECT companyname, phone, email, address, logofile FROM companyprofile ORDER BY companyprofileid ASC LIMIT 1')->fetch();
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
            throw $e;
        }
        dt_log_error('[receipts company] ' . dt_describe_throwable($e));
    }
    if (is_array($r)) {
        $name       = trim((string)($r['companyname'] ?? ''));
        $co['name'] = $name !== '' ? $name : $co['name'];
        foreach (['phone', 'email', 'address'] as $k) {
            $co[$k] = trim((string)($r[$k] ?? ''));
        }
        $file = trim((string)($r['logofile'] ?? ''));
    }

    $path = '';
    $root = realpath(__DIR__ . '/..');
    if ($file !== '' && $root !== false) {
        $p = realpath($root . '/' . ltrim($file, '/\\'));
        if ($p !== false && str_starts_with($p, $root . DIRECTORY_SEPARATOR) && is_file($p)) {
            $path = $p;
        }
    }
    if ($path === '') {
        $url = dt_find_logo(DT_LOGO_FILE);
        if ($url !== '') {
            $p = realpath(__DIR__ . '/' . rawurldecode($url));
            if ($p !== false && is_file($p)) {
                $path = $p;
            }
        }
    }
    if ($path !== '' && filesize($path) <= 1048576) {
        $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg'][strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? '';
        $bin  = $mime !== '' ? file_get_contents($path) : false;
        if ($bin !== false) {
            $co['logo'] = 'data:' . $mime . ';base64,' . base64_encode($bin);
        }
    }

    return $co;
}

/**
 * AJAX: email the receipt PDF (built in the browser) as an attachment.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 */
function dt_act_email(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['receiptid'] ?? 0));
    $to  = trim((string)($_POST['email'] ?? ''));
    $b64 = (string)($_POST['pdf'] ?? '');

    if (filter_var($to, FILTER_VALIDATE_EMAIL) === false || strlen($to) > 150) {
        return dt_fail('Enter a valid email address.');
    }
    if ($b64 === '' || strlen($b64) > 3000000) {
        return dt_fail('The receipt PDF is missing or too large.');
    }
    $pdf = base64_decode($b64, true);
    if ($pdf === false || !str_starts_with($pdf, '%PDF-')) {
        return dt_fail('The receipt PDF is not valid. Try again.');
    }
    $rec = dt_q($pdo, 'SELECT amount, receivedfrom, customerid, lenderid FROM receipts WHERE receiptid = :id', ['id' => $id])->fetch();
    if (!is_array($rec)) {
        return dt_fail('Receipt not found.');
    }
    $amt  = dt_format_minor(dt_sum_to_minor((string)$rec['amount']));
    $left = '';
    $type = (string)$rec['receivedfrom'];
    $pid  = (int)($type === 'Lender' ? $rec['lenderid'] : $rec['customerid']);
    if (($type === 'Customer' || $type === 'Lender') && $pid > 0) {
        $left = 'Remaining balance: ' . dt_format_minor(max(0, dt_party_balance($pdo, $type, $pid))) . "\r\n";
    }

    $co   = dt_company_profile($pdo);
    $name = trim((string)preg_replace('/[\r\n"]+/', ' ', $co['name']));
    $from = filter_var($co['email'], FILTER_VALIDATE_EMAIL) !== false ? $co['email'] : '';
    $bnd  = 'rcpt_' . bin2hex(random_bytes(8));

    $headers = ['MIME-Version: 1.0', 'Content-Type: multipart/mixed; boundary="' . $bnd . '"'];
    if ($from !== '') {
        $headers[] = 'From: =?UTF-8?B?' . base64_encode($name) . '?= <' . $from . '>';
        $headers[] = 'Reply-To: ' . $from;
    }
    $subject = '=?UTF-8?B?' . base64_encode('Receipt #' . $id . ' - ' . $name) . '?=';
    $text    = "Hello,\r\n\r\nThank you.\r\nAmount received: " . $amt . "\r\n" . $left . "Your receipt #{$id} is attached as a PDF.\r\n\r\n" . $name . "\r\n";
    $msg     = "--{$bnd}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text))
             . "--{$bnd}\r\nContent-Type: application/pdf; name=\"Receipt-{$id}.pdf\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"Receipt-{$id}.pdf\"\r\n\r\n"
             . chunk_split(base64_encode($pdf)) . "--{$bnd}--\r\n";

    if (!mail($to, $subject, $msg, implode("\r\n", $headers))) {
        dt_log_error('[receipts email] mail() failed for receipt #' . $id);

        return dt_fail('The email could not be sent. Check the mail settings of the server.');
    }

    return ['success' => true, 'message' => 'Receipt emailed to ' . $to . '.'];
}

/* ---------- Pay a customer's due balance from his deposit ---------- */

/** Deposit still available for a customer (deposits - usages - refunds), in minor units. */
function dt_deposit_balance(PDO $pdo, int $customerId): int
{
    $sum = static fn (string $table): int => dt_sum_to_minor((string)dt_q(
        $pdo,
        "SELECT COALESCE(SUM(amount), 0) FROM `{$table}` WHERE customerid = :id",
        ['id' => $customerId]
    )->fetchColumn());

    return $sum('customerdeposits') - $sum('customerdepositusages') - $sum('customerdepositrefunds');
}

/**
 * Unpaid invoices of a customer, oldest first. Receipts without an invoice (made on this page) pay the oldest ones.
 *
 * @return list<array{id:int,date:string,open:int}> Open amount in minor units.
 */
function dt_open_invoices(PDO $pdo, int $customerId): array
{
    $rows = dt_q(
        $pdo,
        'SELECT i.invoiceid, i.invoicedate, i.totalamount,
                (SELECT COALESCE(SUM(r.amount), 0) FROM receipts r WHERE r.invoiceid = i.invoiceid) AS received,
                (SELECT COALESCE(SUM(u.amount), 0) FROM customerdepositusages u WHERE u.invoiceid = i.invoiceid) AS used,
                (SELECT COALESCE(SUM(t.totalamount), 0) FROM salereturns t WHERE t.invoiceid = i.invoiceid) AS returned,
                (SELECT COALESCE(SUM(f.amount), 0) FROM salerefunds f WHERE f.invoiceid = i.invoiceid) AS refunded
           FROM invoices i WHERE i.customerid = :id ORDER BY i.invoicedate ASC, i.invoiceid ASC',
        ['id' => $customerId]
    )->fetchAll();

    $pool = dt_sum_to_minor((string)dt_q(
        $pdo,
        "SELECT COALESCE(SUM(amount), 0) FROM receipts WHERE receivedfrom = 'Customer' AND customerid = :id AND invoiceid IS NULL",
        ['id' => $customerId]
    )->fetchColumn());

    $list = [];
    foreach ($rows as $r) {
        $open = dt_sum_to_minor((string)$r['totalamount']) - dt_sum_to_minor((string)$r['received'])
            - dt_sum_to_minor((string)$r['used']) - dt_sum_to_minor((string)$r['returned'])
            + dt_sum_to_minor((string)$r['refunded']);
        if ($open < 0) {
            $pool -= $open; // over-paid invoice: the extra pays other invoices
            continue;
        }
        $list[] = ['id' => (int)$r['invoiceid'], 'date' => substr((string)$r['invoicedate'], 0, 10), 'open' => $open];
    }

    $out = [];
    foreach ($list as $inv) {
        $take = max(0, min($pool, $inv['open']));
        $pool -= $take;
        $inv['open'] -= $take;
        if ($inv['open'] > 0) {
            $out[] = $inv;
        }
    }

    return $out;
}

/** Customer Deposit accounts: Liability posting accounts named / ticked "deposit", or already used by a deposit. */
function dt_load_deposit_accounts(PDO $pdo): array
{
    $used = array_map('intval', array_column(dt_q(
        $pdo,
        "SELECT DISTINCT l.accountid FROM journalentries e
           INNER JOIN journallines l ON l.journalentryid = e.journalentryid AND l.skipbalance = 0
          WHERE e.sourcetype = 'customerdeposit'"
    )->fetchAll(), 'accountid'));

    $items = [];
    foreach (dt_load_leaf_accounts($pdo) as $r) {
        $roles = array_map('trim', explode(',', strtolower((string)($r['dropdownroles'] ?? ''))));
        if ((string)$r['accounttype'] === 'Liability'
            && (in_array((int)$r['accountid'], $used, true) || in_array('deposit', $roles, true) || stripos((string)$r['accountname'], 'deposit') !== false)) {
            $items[] = ['id' => (int)$r['accountid'], 'label' => trim((string)$r['code'] . ' ' . (string)$r['accountname'])];
        }
    }

    return $items;
}

/** Add Receipt paid from the deposit (called by dt_act_save, one transaction). */
function dt_save_from_deposit(PDO $pdo): array
{
    $customer   = (int)($_POST['partyid'] ?? 0);
    $depositAcc = (int)($_POST['accountid'] ?? 0);
    $receivable = (int)($_POST['creditaccountid'] ?? 0);
    $rawAmount  = trim((string)($_POST['amount'] ?? ''));
    $date       = trim((string)($_POST['receiptdate'] ?? ''));
    $note       = trim((string)($_POST['note'] ?? ''));

    if ((int)($_POST['receiptid'] ?? 0) > 0) {
        throw new DtFail('To pay from the deposit, add a new receipt.', false, 'accountid');
    }
    if ((string)($_POST['receivedfrom'] ?? '') !== 'Customer') {
        throw new DtFail('Only a customer can pay from a deposit.', false, 'receivedfrom');
    }
    if ($customer <= 0) {
        throw new DtFail('Customer is required.', false, 'partyid');
    }
    if ($receivable <= 0) {
        throw new DtFail('Credit account is required.', false, 'creditaccountid');
    }
    if ($depositAcc <= 0) {
        throw new DtFail('Customer Deposit account is required.', false, 'accountid');
    }
    if (preg_match('/^\d{1,9}(\.\d{1,2})?$/D', $rawAmount) !== 1 || dt_decimal_to_minor($rawAmount) <= 0) {
        throw new DtFail('Amount must be greater than 0, with up to 2 decimals.', false, 'amount');
    }
    if (!dt_valid_date($date)) {
        throw new DtFail('A valid date is required.', false, 'receiptdate');
    }
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('The note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }
    $amount = dt_decimal_to_minor($rawAmount);
    $note   = $note !== '' ? $note : DT_USAGE_NOTE;

    return dt_transaction(static function (PDO $pdo) use ($customer, $depositAcc, $receivable, $amount, $date, $note): array {
        /* Lock the customer first, so the same deposit or due cannot be used twice. */
        dt_q($pdo, 'SELECT customerid FROM customers WHERE customerid = :id FOR UPDATE', ['id' => $customer])->fetchAll();
        $name = dt_party_name($pdo, 'Customer', $customer);

        if (!in_array($receivable, array_column(dt_load_account_choices($pdo)['credits']['Customer'], 'id'), true)) {
            throw new DtFail('Select an Accounts Receivable account.', false, 'creditaccountid');
        }
        dt_check_posting_account($pdo, $receivable, 'Assets', 'credit account', 'creditaccountid');
        dt_check_posting_account($pdo, $depositAcc, 'Liability', 'Customer Deposit account', 'accountid');
        if (!in_array($depositAcc, array_column(dt_load_deposit_accounts($pdo), 'id'), true)) {
            throw new DtFail('Select a Customer Deposit account.', false, 'accountid');
        }
        dt_lock_accounts($pdo, [$depositAcc, $receivable]);

        $deposit = dt_deposit_balance($pdo, $customer);
        if ($amount > $deposit) {
            throw new DtFail('Amount is higher than the deposit of ' . $name . ' (' . dt_format_minor($deposit) . ').', false, 'amount');
        }
        $due = dt_party_balance($pdo, 'Customer', $customer);
        if ($amount > $due) {
            throw new DtFail('Amount is higher than the balance of ' . $name . ' (' . dt_format_minor($due) . ').', false, 'amount');
        }

        $left = $amount;
        foreach (dt_open_invoices($pdo, $customer) as $inv) {
            if ($left <= 0) {
                break;
            }
            if ($inv['date'] > $date) {
                continue; // deposit cannot pay an invoice dated after the usage date
            }
            $part  = min($left, $inv['open']);
            $left -= $part;
            $money = dt_minor_to_decimal($part);

            dt_q(
                $pdo,
                'INSERT INTO customerdepositusages (customerid, invoiceid, amount, usagedate, note) VALUES (:c, :i, :a, :d, :n)',
                ['c' => $customer, 'i' => $inv['id'], 'a' => $money, 'd' => $date, 'n' => $note]
            );
            $usageId = (int)$pdo->lastInsertId();

            dt_q(
                $pdo,
                'INSERT INTO journalentries (entrydate, sourcetype, sourceid, description, totalamount) VALUES (:d, :t, :s, :x, :a)',
                ['d' => $date, 't' => DT_USAGE_SOURCE, 's' => $usageId, 'a' => $money,
                 'x' => mb_substr('Deposit used #' . $usageId . ' by ' . $name . ' for invoice #' . $inv['id'], 0, 255)]
            );
            $entryId = (int)$pdo->lastInsertId();
            /* No cash moves, so both lines count in the account balances (skipbalance = 0). */
            $line = $pdo->prepare('INSERT INTO journallines (journalentryid, accountid, debit, credit, skipbalance) VALUES (:j, :a, :dr, :cr, 0)');
            $line->execute(['j' => $entryId, 'a' => $depositAcc, 'dr' => $money, 'cr' => '0.00']);
            $line->execute(['j' => $entryId, 'a' => $receivable, 'dr' => '0.00', 'cr' => $money]);
        }
        if ($left > 0) {
            throw new DtFail('The date is before the invoice date of part of this balance. Choose a later date.', false, 'receiptdate');
        }

        dt_log_receipt($pdo, 'Add', 'Deposit used: ' . dt_format_minor($amount) . ' of customer ' . $name . ' against the due balance');

        return ['success' => true, 'message' => 'Receipt paid from the deposit successfully.'];
    });
}

/** Delete a receipt paid from the deposit (the deposit and the due balance come back). */
function dt_delete_from_deposit(PDO $pdo): array
{
    $usageId = max(0, (int)($_POST['receiptid'] ?? 0));

    return dt_transaction(static function (PDO $pdo) use ($usageId): array {
        $customer = (int)dt_q($pdo, 'SELECT customerid FROM customerdepositusages WHERE usageid = :id', ['id' => $usageId])->fetchColumn();
        dt_q($pdo, 'SELECT customerid FROM customers WHERE customerid = :id FOR UPDATE', ['id' => $customer])->fetchAll();

        $entryId = (int)dt_q(
            $pdo,
            'SELECT e.journalentryid FROM journalentries e
               INNER JOIN customerdepositusages u ON u.usageid = e.sourceid
              WHERE e.sourcetype = :t AND u.usageid = :id FOR UPDATE',
            ['t' => DT_USAGE_SOURCE, 'id' => $usageId]
        )->fetchColumn();
        if ($entryId <= 0) {
            throw new DtFail('Receipt not found.');
        }

        dt_q($pdo, 'DELETE FROM journallines WHERE journalentryid = :j', ['j' => $entryId]);
        dt_q($pdo, 'DELETE FROM journalentries WHERE journalentryid = :j', ['j' => $entryId]);
        dt_q($pdo, 'DELETE FROM customerdepositusages WHERE usageid = :id', ['id' => $usageId]);

        dt_log_receipt($pdo, 'Delete', 'Deposit usage deleted: #' . $usageId . ' of customer ' . dt_party_name($pdo, 'Customer', $customer));

        return ['success' => true, 'message' => 'Receipt deleted successfully.'];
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

    $handlers = ['list' => 'dt_act_list', 'save' => 'dt_act_save', 'delete' => 'dt_act_delete', 'balance' => 'dt_act_balance', 'receipt' => 'dt_act_receipt', 'email' => 'dt_act_email'];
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
        dt_log_error('[receipts ' . $action . '] ' . dt_describe_throwable($e));
        if ($action === 'save' && $e->getCode() === '23000') {
            dt_json(dt_fail('The selected party or account no longer exists.'));
        }
        if ($action === 'save' && $e->getCode() === '42S22') {
            dt_json(dt_fail('The receipts table is missing the new columns. Reload the page and run the shown SQL.'));
        }
        dt_json(dt_fail('Server error. Please try again.'), 500);
    } catch (Throwable $e) {
        dt_log_error('[receipts ' . $action . '] ' . dt_describe_throwable($e));
        dt_json(dt_fail('Server error. Please try again.'), 500);
    }
}

/* ================================================================
 * 5. PAGE DATA (schema check, parties, accounts)
 * ============================================================== */

/**
 * Whether the receipts table already has the columns of this page.
 *
 * @param PDO $pdo Connection.
 *
 * @return bool True when ready.
 */
function dt_schema_ready(PDO $pdo): bool
{
    try {
        dt_q($pdo, 'SELECT receivedfrom, supplierid, lenderid, creditaccountid FROM receipts LIMIT 0');

        return true;
    } catch (PDOException $e) {
        if ($e->getCode() === '42S22') {
            return false;
        }
        throw $e;
    }
}

/**
 * Customers, suppliers and lenders for the party select (Walk-in and None excluded), ordered by name.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,list<array{id:int,name:string}>> Parties per type.
 */
function dt_load_parties(PDO $pdo): array
{
    $map = static function (array $rows): array {
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['id' => (int)$r['id'], 'name' => (string)$r['name']];
        }

        return $out;
    };

    return [
        'Customer' => $map(dt_q($pdo, 'SELECT customerid AS id, name FROM customers WHERE LOWER(name) <> LOWER(:w) ORDER BY name ASC', ['w' => BF_WALKIN_NAME])->fetchAll()),
        'Supplier' => $map(dt_q($pdo, 'SELECT supplierid AS id, name FROM suppliers WHERE LOWER(name) <> LOWER(:n) ORDER BY name ASC', ['n' => BF_NO_SUPPLIER_NAME])->fetchAll()),
        'Lender'   => $map(dt_q($pdo, 'SELECT lenderid AS id, name FROM lenders ORDER BY name ASC')->fetchAll()),
    ];
}

/**
 * Active posting (leaf) accounts of the Chart of Accounts, sorted naturally by code.
 * dropdownroles is optional: when the column does not exist it counts as empty.
 *
 * @param PDO $pdo Connection.
 *
 * @return list<array<string,mixed>> Rows (accountid, code, accountname, accounttype, accountrole, dropdownroles).
 */
function dt_load_leaf_accounts(PDO $pdo): array
{
    $sql = "SELECT a.accountid, a.code, a.accountname, a.accounttype, a.accountrole, %s AS dropdownroles
              FROM accounts a
             WHERE a.status = 'ON' AND a.accounttype IN ('Assets', 'Liability')
               AND NOT EXISTS (SELECT 1 FROM accounts c WHERE c.parentaccountid = a.accountid)";
    try {
        $rows = dt_q($pdo, sprintf($sql, 'a.dropdownroles'))->fetchAll();
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S22') {
            throw $e;
        }
        $rows = dt_q($pdo, sprintf($sql, 'NULL'))->fetchAll();
    }
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));

    return $rows;
}

/**
 * Account choices for the modal.
 *   accounts (Receipt To, debit): Assets posting accounts; only the ones ticked "paidfrom" when any is ticked,
 *                                 otherwise every Assets posting account that is not inventory or receivable.
 *   credits  (credit):  Customer = receivable accounts (Assets); Supplier = payable accounts (Liability);
 *                       Lender = every Liability posting account (loan accounts).
 *
 * @param PDO $pdo Connection.
 *
 * @return array{accounts:list<array{id:int,label:string}>,credits:array<string,list<array{id:int,label:string}>>} Choices.
 */
function dt_load_account_choices(PDO $pdo): array
{
    $tick = static fn (array $r, string $key): bool => in_array($key, array_map('trim', explode(',', strtolower((string)($r['dropdownroles'] ?? '')))), true);
    $has  = static fn (array $r, string $word): bool => stripos((string)$r['accountname'], $word) !== false;
    $item = static fn (array $r): array => ['id' => (int)$r['accountid'], 'label' => trim((string)$r['code'] . ' ' . (string)$r['accountname'])];

    $rows     = dt_load_leaf_accounts($pdo);
    $assets   = [];
    $paidFrom = [];
    $credits  = ['Customer' => [], 'Supplier' => [], 'Lender' => []];
    foreach ($rows as $r) {
        if ((string)$r['accounttype'] === 'Assets') {
            $assets[] = $r;
            $isLoanAsset = in_array(strtolower(trim((string)($r['accountrole'] ?? ''))), ['loan', 'loanreceivable'], true) || $tick($r, 'loan') || $has($r, 'loan');
            if ($isLoanAsset) {
                array_push($credits['Lender'], $item($r));
            }
            if ($tick($r, 'paidfrom')) {
                $paidFrom[] = $r;
            }
            if (!$isLoanAsset && (strtolower(trim((string)($r['accountrole'] ?? ''))) === 'receivable' || $tick($r, 'receivable') || $has($r, 'receivable'))) {
                $credits['Customer'][] = $item($r);
            }
            continue;
        }
        // old: every Liability account was offered for Lender; Lender now uses Assets loan accounts (see above)
        if (strtolower(trim((string)($r['accountrole'] ?? ''))) === 'payable' || $tick($r, 'payable') || $has($r, 'payable')) {
            $credits['Supplier'][] = $item($r);
        }
    }

    if ($credits['Lender'] === []) {
        $credits['Lender'] = $credits['Customer'];
    }
    if ($paidFrom !== []) {
        $debit = $paidFrom;
    } else {
        $debit = array_values(array_filter(
            $assets,
            static fn (array $r): bool => !$has($r, 'inventory') && !$has($r, 'receivable') && !$has($r, 'loan')
        ));
    }

    return ['accounts' => array_map($item, $debit), 'credits' => $credits];
}

/* ================================================================
 * 6. HTML SHELL (same look as lenders.php): CSS, head, topbar, sidebar, footer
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
.text-muted { color: var(--muted) !important; }
.helper-line { margin-top: 4px; font-size: 13px; color: var(--muted); }
.journal-hint { border-left: 3px solid var(--brand-accent); background: var(--surface); padding: 8px 12px; font-size: 13px; color: var(--text); }
.journal-hint strong { color: var(--brand-primary); }
.setup-sql { background: var(--surface); border: 1px solid var(--line); padding: 12px; font-size: 13px; white-space: pre-wrap; word-break: break-word; margin: 10px 0 0; }

/* ===== Badges and lock note ===== */
.badge { display: inline-block; padding: 2px 8px; font-size: 12px; font-weight: 600; line-height: 1.5; color: #ffffff; border-radius: 0; }
.badge-auto { background: #6c757d; }
.badge-manual { background: var(--brand-accent-dark); }
.badge-customer { background: var(--info); }
.badge-supplier { background: var(--warning); }
.badge-lender { background: var(--brand-primary); }
.lock-note { color: var(--muted); font-size: 13px; white-space: nowrap; }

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
select.is-invalid + .select2-container--bootstrap4 .select2-selection { border-color: var(--danger); }
.modal .select2-container { z-index: 2000; }

/* ===== Modals ===== */
.modal-content { border: 0; border-radius: 0; box-shadow: 0 8px 24px rgba(0, 0, 0, 0.25); }
.modal-header { background: var(--brand-primary); color: #ffffff; border-radius: 0; border-bottom: 0; padding: 10px 20px; }
.modal-header .modal-title { color: #ffffff; font-size: 16px; font-weight: 500; margin: 0; }
.modal-header .close { color: #ffffff; opacity: .9; text-shadow: none; }
.modal-header .close:hover { opacity: 1; color: #ffffff; }
.modal-footer { border-top: 1px solid var(--line); padding: 10px 20px; }

/* ===== DataTable ===== */
#receiptsTable { width: 100% !important; font-size: 14px; }
#receiptsTable thead th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); white-space: nowrap; font-weight: 600; }
#receiptsTable td { vertical-align: middle; }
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
.px60 { width: 60px; } .px120 { width: 150px; }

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
                            <a href="<?= dt_e($sub['page']) ?>"<?= ($isAccounting && $sub['page'] === 'receipts.php') ? ' class="active" aria-current="page"' : '' ?>><span><?= dt_e($sub['label']) ?></span></a>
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
 * Receipt list card.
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
                  <h2 class="header-title">Receipt List</h2>
                  <button type="button" class="btn btn-primary btn-sm" id="btnAdd"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add Receipt</button>
                </div>

                <table id="receiptsTable" class="table table-hover table-bordered">
                  <thead>
                    <tr>
                      <th class="px60">#</th>
                      <th>Receipt</th>
                      <th>Received From</th>
                      <th>Name</th>
                      <th>Receipt To (Debit)</th>
                      <th>Credit Account</th>
                      <th class="text-right">Amount</th>
                      <th>Date</th>
                      <th>Type</th>
                      <th class="px120 text-center">Action</th>
                    </tr>
                  </thead>
                  <tbody></tbody>
                </table>
              </div>
            </div>
          </div>
        </div>
<?php
}

/**
 * Setup card shown while the receipts table still has the old structure.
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
                <p class="mb-0">Receipts now support customers, suppliers and lenders with double entry. Run this SQL once in phpMyAdmin (database <b>bushrafarmingandlivestock</b>), then refresh this page.</p>
                <pre class="setup-sql"><?= dt_e(DT_SETUP_SQL) ?></pre>
              </div>
            </div>
          </div>
        </div>
<?php
}

/**
 * Add / edit receipt modal.
 *
 * @param array<int,array{id:int,label:string}> $accounts Receipt To accounts.
 * @param string                                $today    Today (Y-m-d).
 *
 * @return void
 */
function dt_modal_receipt(array $accounts, string $today): void
{
    ?>
  <div class="modal fade" id="receiptModal" tabindex="-1" role="dialog" aria-labelledby="receiptModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
      <form class="modal-content" id="receiptForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="receiptModalTitle">Add Receipt</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <input type="hidden" id="rId" value="0">
          <div class="form-row">
            <div class="form-group col-md-6">
              <label for="rFrom">Received From <span class="req">*</span></label>
              <select class="form-control" id="rFrom" required>
                <?php foreach (DT_PARTY_TYPES as $t): ?>
                  <option value="<?= dt_e($t) ?>"><?= dt_e($t) ?></option>
                <?php endforeach; ?>
              </select>
              <div class="invalid-feedback" id="rFromFb">Select who the money was received from.</div>
            </div>
            <div class="form-group col-md-6">
              <label for="rParty"><span id="rPartyName">Customer</span> <span class="req">*</span></label>
              <select class="form-control" id="rParty" required>
                <option value="">Select customer</option>
              </select>
              <div class="invalid-feedback" id="rPartyFb">Customer is required.</div>
              <div class="helper-line" id="rBalance" aria-live="polite"></div>
            </div>
          </div>
          <div class="form-row">
            <div class="form-group col-md-6">
              <label for="rCredit">Credit Account <span class="req">*</span></label>
              <select class="form-control" id="rCredit" required>
                <option value="">Select account</option>
              </select>
              <div class="helper-line" id="rCreditHelp"></div>
              <div class="invalid-feedback" id="rCreditFb">Credit account is required.</div>
            </div>
            <div class="form-group col-md-6">
              <label for="rAccount">Receipt To Account (Debit) <span class="req">*</span></label>
              <select class="form-control" id="rAccount" required>
                <option value="">Select account</option>
                <?php foreach ($accounts as $a): ?>
                  <option value="<?= (int)$a['id'] ?>"><?= dt_e($a['label']) ?></option>
                <?php endforeach; ?>
              </select>
              <div class="invalid-feedback" id="rAccountFb">Receipt To account is required.</div>
            </div>
          </div>
          <div class="form-row">
            <div class="form-group col-md-6">
              <label for="rAmount">Amount <span class="req">*</span></label>
              <input type="number" class="form-control" id="rAmount" step="0.01" min="0.01" max="999999999.99" inputmode="decimal" required>
              <div class="invalid-feedback" id="rAmountFb">Enter an amount greater than 0, with up to 2 decimals.</div>
            </div>
            <div class="form-group col-md-6">
              <label for="rDate">Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="rDate" value="<?= dt_e($today) ?>" required>
              <div class="invalid-feedback" id="rDateFb">Date is required.</div>
            </div>
          </div>
          <div class="form-group">
            <label for="rNote">Note</label>
            <input type="text" class="form-control" id="rNote" maxlength="<?= DT_MAX_NOTE ?>">
            <div class="invalid-feedback" id="rNoteFb">The note is too long.</div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="submit" class="btn btn-success btn-sm" id="btnSaveReceipt"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
<?php
}

/**
 * Send receipt modal (email, WhatsApp, print), shown after a receipt is saved.
 *
 * @return void
 */
function dt_modal_send(): void
{
    ?>
  <style nonce="<?= dt_n() ?>">
    #printArea { display: none; }
    @media print {
      body > *:not(#printArea) { display: none !important; }
      #printArea { display: block !important; padding: 24px; color: #000; font-family: Arial, sans-serif; }
      #printArea h2, #printArea h3 { text-align: center; margin: 0 0 8px; color: #000; }
      .print-table { width: 100%; border-collapse: collapse; margin-top: 16px; }
      .print-table th, .print-table td { border: 1px solid #999; padding: 8px 10px; text-align: left; font-size: 14px; }
      .print-table th { width: 35%; background: #eee; }
      .print-thanks { margin-top: 24px; text-align: center; }
    }
  </style>
  <div id="printArea" aria-hidden="true"></div>

  <div class="modal fade" id="sendModal" tabindex="-1" role="dialog" aria-labelledby="sendModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="sendModalTitle">Send Receipt</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <p class="mb-3" id="sendSummary"></p>
          <div class="form-group">
            <label for="sEmail">Email address</label>
            <input type="email" class="form-control" id="sEmail" maxlength="150" placeholder="name@example.com" autocomplete="off">
            <div class="invalid-feedback">Enter a valid email address.</div>
          </div>
          <div class="form-group mb-0">
            <label for="sPhone">WhatsApp number</label>
            <input type="text" class="form-control" id="sPhone" maxlength="30" inputmode="tel" placeholder="e.g. 252615902020" autocomplete="off">
            <div class="invalid-feedback">Enter a valid phone number.</div>
            <div class="helper-line">A number without a country code gets the default one added.</div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-primary btn-sm" id="btnSendEmail"><i class="fas fa-envelope mr-1" aria-hidden="true"></i> Email</button>
          <button type="button" class="btn btn-success btn-sm" id="btnSendWa"><i class="fab fa-whatsapp mr-1" aria-hidden="true"></i> WhatsApp</button>
          <button type="button" class="btn btn-secondary btn-sm" id="btnSendPrint"><i class="fas fa-print mr-1" aria-hidden="true"></i> Print</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Close</button>
        </div>
      </div>
    </div>
  </div>
<?php
}

/**
 * Delete receipt modal.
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
          <h5 class="modal-title" id="deleteModalTitle">Delete Receipt</h5>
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
 * no permission (Accounting > Receipts = menu 7, submenu 2) = 403 page (POST = JSON 403).
 * ============================================================== */

dt_security_headers();

dt_require_login();
dt_require_permission(7, 2);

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

$ready    = false;
$deposits = [];
$parties = [];
$choices = ['accounts' => [], 'credits' => ['Customer' => [], 'Supplier' => [], 'Lender' => []]];
try {
    $pdo   = dt_pdo();
    $ready = dt_schema_ready($pdo);
    if ($ready) {
        $parties = dt_load_parties($pdo);
        $choices = dt_load_account_choices($pdo);
        $deposits = dt_load_deposit_accounts($pdo);
    }
} catch (Throwable $e) {
    dt_log_error('[receipts view] ' . dt_describe_throwable($e));
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Server error. Please try again.';
    exit;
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
$userMenu = array_values(array_filter(
    $allUserMenu,
    static fn (array $m): bool => dt_has_permission($m[3], $m[4])
));

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$page = [
    'nav' => $navigation, 'userMenu' => $userMenu, 'userName' => $userName, 'initial' => $initial,
    'agencyName' => $agencyName, 'logoUrl' => $logoUrl, 'logoutUrl' => $logoutUrl,
    'csrfField' => $csrfField, 'docTitle' => 'Receipts', 'heading' => 'Receipts',
    'sub' => 'Record money received from customers and lenders.',
];

/* ---------- Render ---------- */

dt_render_open($page);
if (!$ready) {
    dt_view_setup();
    dt_render_close();
    echo "</body>\n</html>";
    exit;
}
dt_view_list();
dt_render_close();
dt_modal_receipt($choices['accounts'], $today);
dt_modal_delete();
dt_modal_send();

$cfg = [
    'csrf' => $csrf, 'self' => 'receipts.php', 'today' => $today,
    'hasAccounts' => count($choices['accounts']) > 0,
    'cc' => '252', // default country code added to WhatsApp numbers that have none (252 = Somalia)
    'parties' => $parties, 'credits' => $choices['credits'], 'deposits' => $deposits,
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
    var PARTIES = CFG.parties;
    var CREDITS = CFG.credits;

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

    // A 401 means the session ended: go back to the login page.
    function apiFail(xhr) {
      if (xhr && xhr.status === 401) {
        window.location.href = '../login.php';
        return;
      }
      var msg = (xhr.responseJSON && xhr.responseJSON.message) || 'Request failed. Please try again.';
      toastr.error(msg);
    }

    // POST helper: always sends CSRF, expects JSON
    function api(data) {
      data.csrf_token = CSRF;
      return $.ajax({ url: URL_SELF, type: 'POST', data: data, dataType: 'json' }).fail(apiFail);
    }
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

    var exportBase = {
      className: 'btn btn-secondary btn-sm',
      title: 'Receipts',
      filename: 'Receipts',
      exportOptions: { columns: [1, 2, 3, 4, 5, 6, 7] }
    };

    function fromBadge(t) {
      return '<span class="badge badge-' + esc(String(t).toLowerCase()) + '">' + esc(t) + '</span>';
    }

    /* ---------- DataTable (server-side) ---------- */
    var table = $('#receiptsTable').DataTable({
      serverSide: true,
      autoWidth: false,
      searchDelay: 400,
      ajax: {
        url: URL_SELF,
        type: 'POST',
        data: function (d) { d.action = 'list'; d.csrf_token = CSRF; },
        dataSrc: 'data',
        error: function (xhr) {
          if (xhr && xhr.status === 401) { window.location.href = '../login.php'; return; }
          if (window.console) { console.warn('receipts list request failed (HTTP ' + (xhr && xhr.status) + ')'); }
          toastr.error('Could not load receipts.');
        }
      },
      columns: [
        {
          data: null, orderable: false, searchable: false,
          render: function (d, type, row, meta) { return meta.row + meta.settings._iDisplayStart + 1; }
        },
        { data: 'receiptid',   render: function (d, type, row) { return (row.fromdeposit ? 'D-' : '') + esc(d); } },
        { data: 'receivedfrom', render: function (d, type) { return type === 'display' ? fromBadge(d) : d; } },
        { data: 'partyname',   render: function (d) { return esc(d); } },
        { data: 'accountname', render: function (d) { return esc(d); } },
        { data: 'creditname',  render: function (d, type) { return d ? esc(d) : (type === 'display' ? '-' : ''); } },
        { data: 'amount',      className: 'text-right', render: function (d) { return esc(fmt(d)); } },
        { data: 'receiptdate', render: function (d) { return esc(d); } },
        {
          data: 'locked', orderable: false, searchable: false,
          render: function (d, type, row) {
            if (row.fromdeposit) { return '<span class="badge badge-auto">From deposit</span>'; }
            return d ? '<span class="badge badge-auto">With sale</span>' : '<span class="badge badge-manual">Manual</span>';
          }
        },
        {
          data: null, orderable: false, searchable: false, className: 'text-center',
          render: function (d, type, row) {
            var send = row.fromdeposit ? '' : '<button type="button" class="btn btn-success act-btn btn-send" title="Send receipt" aria-label="Send receipt"><i class="fas fa-paper-plane" aria-hidden="true"></i></button> ';
            if (row.locked) {
              return send + '<span class="lock-note"><i class="fas fa-lock" aria-hidden="true"></i> Change it in Sales</span>';
            }
            var edit = (row.fromdeposit || row.receivedfrom === 'Supplier') ? '' : '<button type="button" class="btn btn-primary act-btn btn-edit" title="Edit" aria-label="Edit receipt"><i class="fas fa-edit" aria-hidden="true"></i></button> ';
            return send + edit +
                   '<button type="button" class="btn btn-danger act-btn btn-del" title="Delete" aria-label="Delete receipt"><i class="fas fa-trash" aria-hidden="true"></i></button>';
          }
        }
      ],
      order: [[7, 'desc']],
      pageLength: 10,
      lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
      dom: "<'dt-top'<'dt-len'l><'dt-btns'B><'dt-find'f>>" +
           "<'table-scroll'tr>" +
           "<'row mt-2'<'col-md-5'i><'col-md-7'p>>",
      buttons: [
        $.extend({}, exportBase, { extend: 'copyHtml5',  text: '<i class="fas fa-copy"></i> Copy',        title: '', action: exportAll('copyHtml5') }),
        $.extend({}, exportBase, { extend: 'csvHtml5',   text: '<i class="fas fa-file-csv"></i> CSV',     action: exportAll('csvHtml5') }),
        $.extend({}, exportBase, { extend: 'excelHtml5', text: '<i class="fas fa-file-excel"></i> Excel', action: exportAll('excelHtml5') }),
        $.extend({}, exportBase, {
          extend: 'pdfHtml5', text: '<i class="fas fa-file-pdf"></i> PDF',
          orientation: 'landscape', pageSize: 'A4',
          action: exportAll('pdfHtml5'),
          customize: function (doc) {
            var tbl = null;
            $.each(doc.content, function (i, c) { if (c.table) { tbl = c.table; } });
            if (!tbl) { return; }
            tbl.widths = [42, 62, '*', '*', '*', 70, 62];
            $.each(tbl.body, function (i, row) { if (row[5]) { row[5].alignment = 'right'; } });
          }
        }),
        $.extend({}, exportBase, { extend: 'print',      text: '<i class="fas fa-print"></i> Print',      action: exportAll('print') })
      ],
      language: { search: 'Search:', searchPlaceholder: 'Search receipt...', emptyTable: 'No receipts found', zeroRecords: 'No receipts found' }
    });

    function rowData(el) { return table.row($(el).closest('tr')).data(); }

    // Send an existing receipt (email, WhatsApp, print) without editing it
    $('#receiptsTable tbody').on('click', '.btn-send', function () {
      var d = rowData(this);
      if (d && !d.fromdeposit) { openSend(d.receiptid); }
    });

    /* ---------- Select2 ---------- */
    $('#rParty, #rAccount, #rCredit').select2({ theme: 'bootstrap4', width: '100%', dropdownParent: $('#receiptModal') });

    /* ---------- Fields: server field name => input selector (feedback element is selector + "Fb") ---------- */
    var FIELDS = {
      receivedfrom: '#rFrom',
      partyid: '#rParty',
      accountid: '#rAccount',
      creditaccountid: '#rCredit',
      amount: '#rAmount',
      receiptdate: '#rDate',
      note: '#rNote'
    };
    var DEFAULT_FB = {};
    $.each(FIELDS, function (key, sel) { DEFAULT_FB[key] = $(sel + 'Fb').text(); });

    function clearInvalid() {
      $.each(FIELDS, function (key, sel) {
        $(sel).removeClass('is-invalid');
        $(sel + 'Fb').text(DEFAULT_FB[key]);
      });
    }

    function markInvalid(key, message) {
      var sel = FIELDS[key];
      if (message) { $(sel + 'Fb').text(message); }
      $(sel).addClass('is-invalid');
      return sel;
    }

    function focusField(sel) {
      if ($(sel).is('select') && $(sel).data('select2')) { $(sel).select2('open'); } else { $(sel).trigger('focus'); }
    }

    $('#rFrom, #rParty, #rAccount, #rCredit, #rAmount, #rDate, #rNote').on('input change', function () { $(this).removeClass('is-invalid'); });

    /* ---------- Party and credit account lists follow "Received From" ---------- */
    function fromType() { return $('#rFrom').val() || 'Customer'; }

    // Add an option when the saved value is not in the list any more (inactive account, deleted-from-list party)
    function ensureOption($sel, id, label) {
      if (id && $sel.find('option[value="' + id + '"]').length === 0) {
        $sel.append($('<option>').val(String(id)).text(label || ('#' + id)));
      }
    }

    function fillParty(type, selected, selectedName) {
      var $p = $('#rParty');
      $p.empty().append($('<option>').val('').text('Select ' + type.toLowerCase()));
      $.each(PARTIES[type] || [], function (i, r) { $p.append($('<option>').val(String(r.id)).text(r.name)); });
      ensureOption($p, selected, selectedName);
      $p.val(selected ? String(selected) : '');
      if ($p.val() === null) { $p.val(''); }
      $p.trigger('change.select2');
      $('#rPartyName').text(type);
      $('#rPartyFb').text(type + ' is required.');
      DEFAULT_FB.partyid = type + ' is required.';
    }

    function fillCredit(type, selected, selectedName) {
      var $c = $('#rCredit'), list = CREDITS[type] || [];
      $c.empty().append($('<option>').val('').text('Select account'));
      $.each(list, function (i, r) { $c.append($('<option>').val(String(r.id)).text(r.label)); });
      ensureOption($c, selected, selectedName);
      if (selected) { $c.val(String(selected)); } else if (list.length) { $c.val(String(list[0].id)); } else { $c.val(''); }
      if ($c.val() === null) { $c.val(''); }
      $c.trigger('change.select2');
      var help = { Customer: 'Accounts Receivable: the customer owes less after this receipt.',
                   Supplier: 'Accounts Payable: money returned by the supplier.',
                   Lender: 'Assets account: the lender repays part of the loan we gave.' };
      $('#rCreditHelp').text(list.length ? help[type] : 'No ' + (type === 'Customer' ? 'receivable' : (type === 'Supplier' ? 'payable' : 'assets')) + ' account found in the Chart of Accounts.');
    }

    function selText(sel) {
      return $(sel).val() ? $.trim($(sel + ' option:selected').text()) : '';
    }

    function updateJournal() {
      var d = selText('#rAccount'), c = selText('#rCredit'), $j = $('#rJournal');
      if (!d && !c) { $j.prop('hidden', true).empty(); return; }
      $j.empty().append(
        document.createTextNode('Journal: '),
        $('<strong>').text('Debit'), document.createTextNode(' ' + (d || '...') + '  \u2022  '),
        $('<strong>').text('Credit'), document.createTextNode(' ' + (c || '...'))
      ).prop('hidden', false);
    }

    $('#rFrom').on('change', function () {
      var type = fromType();
      fillParty(type, 0);
      fillCredit(type, 0);
      updateJournal();
    });
    $('#rAccount, #rCredit').on('change', updateJournal);

    /* ---------- Add ---------- */
    $('#btnAdd').on('click', function () {
      if (!CFG.hasAccounts) {
        toastr.warning('Add an active asset account in Chart of Accounts first.');
        return;
      }
      $('#receiptForm')[0].reset();
      clearInvalid();
      $('#rId').val(0);
      $('#rDate').val(TODAY);
      $('#rFrom').val('Customer');
      fillParty('Customer', 0);
      fillCredit('Customer', 0);
      $('#rAccount').val('').trigger('change.select2');
      updateJournal();
      $('#receiptModalTitle').text('Add Receipt');
      $('#receiptModal').modal('show');
    });

    /* ---------- Edit (manual receipts only) ---------- */
    $('#receiptsTable tbody').on('click', '.btn-edit', function () {
      var d = rowData(this);
      if (!d || d.locked) { return; }

      $('#receiptForm')[0].reset();
      clearInvalid();
      $('#rId').val(d.receiptid);
      $('#rFrom').val(d.receivedfrom);
      fillParty(d.receivedfrom, d.partyid, d.partyname);
      fillCredit(d.receivedfrom, d.creditaccountid, d.creditname);
      ensureOption($('#rAccount'), d.accountid, d.accountname);
      $('#rAccount').val(d.accountid ? String(d.accountid) : '');
      if ($('#rAccount').val() === null) { $('#rAccount').val(''); }
      $('#rAccount').trigger('change.select2');
      $('#rAmount').val(Number(d.amount).toFixed(2));
      $('#rDate').val(d.receiptdate);
      $('#rNote').val(d.note || '');
      updateJournal();

      $('#receiptModalTitle').text('Edit Receipt');
      $('#receiptModal').modal('show');
    });

    /* ---------- Save (add / edit) ---------- */
    $('#receiptForm').on('submit', function (e) {
      e.preventDefault();
      clearInvalid();

      var from    = fromType();
      var party   = $('#rParty').val();
      var account = $('#rAccount').val();
      var credit  = $('#rCredit').val();
      var amount  = $.trim($('#rAmount').val());
      var date    = $('#rDate').val();

      if (!party)   { focusField(markInvalid('partyid')); return; }
      if (!credit)  { focusField(markInvalid('creditaccountid')); return; }
      if (!account) { focusField(markInvalid('accountid')); return; }
      if (account === credit) { focusField(markInvalid('creditaccountid', 'The credit account must be different from the Receipt To account.')); return; }
      if (!/^\d{1,9}(\.\d{1,2})?$/.test(amount) || !/[1-9]/.test(amount)) { focusField(markInvalid('amount')); return; }
      if (!date) { focusField(markInvalid('receiptdate')); return; }

      var fromDeposit = String(account).indexOf('dep:') === 0;

      var $btn = $('#btnSaveReceipt').prop('disabled', true);
      api({
        action: 'save',
        receiptid: $('#rId').val(),
        receivedfrom: from,
        partyid: party,
        accountid: fromDeposit ? account.substring(4) : account,
        fromdeposit: fromDeposit ? 1 : 0,
        creditaccountid: credit,
        amount: amount,
        receiptdate: date,
        note: $.trim($('#rNote').val())
      }).done(function (res) {
        if (res.success) {
          toastr.success(res.message);
          var newId = res.receiptid || 0;
          if (newId) { $('#receiptModal').one('hidden.bs.modal', function () { openSend(newId); }); }
          $('#receiptModal').modal('hide');
          table.ajax.reload(null, false);
          return;
        }
        if (res.field && FIELDS[res.field]) {
          focusField(markInvalid(res.field, res.message));
        }
        toastr.error(res.message);
      }).always(function () { $btn.prop('disabled', false); });
    });

    /* ---------- Delete (manual receipts only) ---------- */
    /* ---------- Balance of the selected person ---------- */
    var balanceSeq = 0;

    // "Receipt To Account" also offers the Customer Deposit account while the selected customer has a deposit
    function setDepositOptions(show) {
      var $a = $('#rAccount');
      $a.find('optgroup').remove();
      if (show && CFG.deposits.length) {
        var $g = $('<optgroup>').attr('label', 'Pay from customer deposit');
        $.each(CFG.deposits, function (i, r) { $g.append($('<option>').val('dep:' + r.id).text(r.label)); });
        $a.append($g);
      }
      if ($a.val() === null) { $a.val(''); }
      $a.trigger('change.select2');
      updateJournal();
    }
    function showBalance() {
      var seq = ++balanceSeq, type = fromType(), party = $('#rParty').val();
      $('#rBalance').text('');
      setDepositOptions(false);
      if (!party) { return; }
      api({ action: 'balance', receivedfrom: type, partyid: party, receiptid: $('#rId').val() }).done(function (res) {
        if (seq !== balanceSeq || !res.success) { return; }
        var label = { Customer: 'Customer owes: ', Supplier: 'Supplier holds: ', Lender: 'Lender owes us: ' };
        $('#rBalance').text(label[type] + res.balance + (res.deposit ? '  \u2022  Deposit available: ' + res.deposit : ''));
        setDepositOptions(Boolean(res.deposit) && String($('#rId').val()) === '0');
      });
    }
    $('#rFrom, #rParty').on('change', showBalance);
    $('#receiptModal').on('show.bs.modal', showBalance);

    /* ---------- Send receipt (email, WhatsApp, print) after saving ---------- */
    var sendData = null;

    function sendText(r) {
      var lines = [r.company, 'RECEIPT #' + r.no, 'Date: ' + r.date, 'Received from: ' + r.from + ' - ' + r.party, 'Amount: $' + fmt(r.amount)];
      if (r.to) { lines.push('Received into: ' + r.to); }
      if (r.credit) { lines.push('Credit account: ' + r.credit); }
      if (r.note) { lines.push('Note: ' + r.note); }
      lines.push('', 'Thank you.');
      return lines.join('\n');
    }

    // Digits only, with country code: 0xxxxxxxx and local 9-digit numbers get the default code, 00xx loses the 00.
    function waNumber(raw) {
      var d = String(raw || '').replace(/\D/g, '');
      if (d.indexOf('00') === 0) { d = d.substring(2); }
      else if (d.indexOf('0') === 0) { d = CFG.cc + d.substring(1); }
      else if (d.length > 0 && d.length <= 9) { d = CFG.cc + d; }
      return d;
    }

    // Receipt PDF: same header as the invoices (logo, name, phone, email, address), same layout and brand colours.
    function receiptDoc(r) {
      var doc = receiptDocBase(r), RED = '#9d1d22', rows = [];
      doc.content[2].table.body.length = 3; // keep Name, Phone, Payment Method

      function row(label, value, color, line) {
        var l = { text: label, bold: true, fontSize: 12, color: color };
        var v = { text: '$' + fmt(value), bold: true, fontSize: 12, color: color, alignment: 'right' };
        if (line) { v.border = [false, true, false, false]; }
        rows.push([l, v]);
      }

      var hasBalance = r.balance != null;
      if (hasBalance) {
        row(r.from === 'Lender' ? 'Amount Given' : 'Amount Due', Number(r.balance) + Number(r.amount), '#111111');
      }
      row('Amount Received', r.amount, RED);
      if (hasBalance) { row('Outstanding Balance', r.balance, '#111111', true); }

      doc.content.splice(3, 0, {
        columns: [
          { width: '*', text: '' },
          {
            width: 'auto',
            table: { widths: [160, 100], body: rows },
            layout: {
              defaultBorder: false,
              hLineWidth: function () { return 2.5; },
              vLineWidth: function () { return 0; },
              hLineColor: function () { return '#111111'; }
            }
          }
        ],
        margin: [0, 18, 0, 0]
      });
      return doc;
    }

    function receiptDocBase(r) {
      var RED = '#9d1d22', GREEN = '#0f7a37', GREY = '#6b727b', LINE = '#e9ecef';
      var brand = [{ text: r.company, bold: true, fontSize: 13, color: RED }];
      if (r.cophone)   { brand.push({ text: 'Phone: ' + r.cophone, fontSize: 9, color: GREY }); }
      if (r.coemail)   { brand.push({ text: 'Email: ' + r.coemail, fontSize: 9, color: GREY }); }
      if (r.coaddress) { brand.push({ text: r.coaddress, fontSize: 9, color: GREY }); }

      var head = [];
      if (r.cologo) { head.push({ image: r.cologo, fit: [90, 56], width: 90 }); }
      head.push({ width: '*', stack: brand, margin: [r.cologo ? 8 : 0, 2, 0, 0] });
      head.push({
        width: 'auto', alignment: 'right',
        stack: [
          { text: 'RECEIPT #' + r.no, bold: true, fontSize: 18, color: RED },
          { text: [{ text: 'Date: ', color: GREY }, { text: r.date, bold: true }], fontSize: 10 }
        ]
      });

      function field(label, value) {
        return { stack: [{ text: label, fontSize: 9, color: GREY }, { text: value || '-', bold: true, fontSize: 11 }], margin: [0, 0, 0, 8] };
      }
      var th = function (t, right) { return { text: t, bold: true, fontSize: 10, alignment: right ? 'right' : 'left' }; };
      var grid = { hLineColor: function () { return LINE; }, vLineColor: function () { return LINE; },
                   hLineWidth: function () { return 1; }, vLineWidth: function () { return 1; },
                   paddingTop: function () { return 6; }, paddingBottom: function () { return 6; } };

      return {
        pageSize: 'A4',
        pageMargins: [36, 36, 36, 36],
        background: function () {
          if (!r.cologo) { return null; }
          return { image: r.cologo, fit: [340, 200], opacity: 0.1, alignment: 'center', margin: [0, 300, 0, 0] };
        },
        defaultStyle: { fontSize: 10, color: '#4a4f57' },
        content: [
          { columns: head, columnGap: 8 },
          { canvas: [{ type: 'line', x1: 0, y1: 6, x2: 523, y2: 6, lineWidth: 2, lineColor: RED }], margin: [0, 0, 0, 12] },
          {
            table: {
              widths: [160, '*'],
              body: [
                [{ text: r.from + ' Name', color: GREY }, { text: r.party || '-', bold: true }],
                [{ text: 'Phone', color: GREY }, { text: r.phone || '-', bold: true }],
                [{ text: 'Payment Method', color: GREY }, { text: r.method || '-', bold: true }],
                [{ text: 'Amount Received', bold: true, color: RED, fontSize: 12 }, { text: '$' + fmt(r.amount), bold: true, color: RED, fontSize: 12 }]
              ].concat(r.balance == null ? [] : [[
                { text: 'Outstanding Balance', bold: true, fontSize: 12 },
                { text: '$' + fmt(r.balance), bold: true, fontSize: 12 }
              ]])
            },
            layout: grid
          },
          { text: 'Thank you.', alignment: 'center', color: GREEN, bold: true, margin: [0, 28, 0, 0] }
        ]
      };
    }

    function fillPrint(r) {
      var $a = $('#printArea').empty();
      var $t = $('<table>').addClass('print-table');
      $.each([['Date', r.date], ['Received from', r.from + ': ' + r.party], ['Amount', '$' + fmt(r.amount)],
              ['Received into', r.to], ['Credit account', r.credit], ['Note', r.note]], function (i, p) {
        if (p[1]) { $t.append($('<tr>').append($('<th>').text(p[0]), $('<td>').text(p[1]))); }
      });
      $a.append($('<h2>').text(r.company), $('<h3>').text('Receipt #' + r.no), $t, $('<p>').addClass('print-thanks').text('Thank you.'));
    }

    function openSend(id) {
      api({ action: 'receipt', receiptid: id }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        sendData = res.receipt;
        (function (v) {
          if (!v.cologo) { return; }
          var img = new Image();
          img.onload = function () {
            var s = 300 / Math.max(img.width, img.height);
            if (s >= 1) { return; }
            var c = document.createElement('canvas');
            c.width = Math.max(1, Math.round(img.width * s));
            c.height = Math.max(1, Math.round(img.height * s));
            c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
            v.cologo = c.toDataURL('image/png');
          };
          img.src = v.cologo;
        }(sendData));
        $('#sEmail').val('').removeClass('is-invalid');
        $('#sPhone').val(sendData.phone || '').removeClass('is-invalid');
        $('#sendSummary').empty().append(
          document.createTextNode('Receipt '),
          $('<b>').text('#' + sendData.no),
          document.createTextNode(' saved: $' + fmt(sendData.amount) + ' from ' + sendData.party + '. How do you want to send it?')
        );
        $('#sendModal').modal('show');
      });
    }

    $('#sEmail, #sPhone').on('input', function () { $(this).removeClass('is-invalid'); });

    $('#btnSendEmail').on('click', function () {
      if (!sendData) { return; }
      var email = $.trim($('#sEmail').val());
      if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { $('#sEmail').addClass('is-invalid').trigger('focus'); return; }
      var $btn = $('#btnSendEmail').prop('disabled', true);
      pdfMake.createPdf(receiptDoc(sendData)).getBase64(function (b64) {
        api({ action: 'email', receiptid: sendData.no, email: email, pdf: b64 }).done(function (res) {
          if (res.success) { toastr.success(res.message); } else { toastr.error(res.message); }
        }).always(function () { $btn.prop('disabled', false); });
      });
    });

    $('#btnSendWa').on('click', function () {
      if (!sendData) { return; }
      var num = waNumber($('#sPhone').val());
      if (num.length < 8 || num.length > 15) { $('#sPhone').addClass('is-invalid').trigger('focus'); return; }
      var r = sendData, caption = 'Receipt #' + r.no + ' from ' + r.company + '. Amount received: $' + fmt(r.amount) +
        (r.balance == null ? '' : '. Remaining balance: $' + fmt(r.balance)) + '. Thank you.';
      pdfMake.createPdf(receiptDoc(r)).getBlob(function (blob) {
        var file = new File([blob], 'Receipt-' + r.no + '.pdf', { type: 'application/pdf' });
        if (navigator.canShare && navigator.canShare({ files: [file] })) {
          navigator.share({ files: [file], title: caption, text: caption }).catch(function () {});
          return;
        }
        var a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = file.name;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        setTimeout(function () { URL.revokeObjectURL(a.href); }, 10000);
        window.open('https://wa.me/' + num + '?text=' + encodeURIComponent(caption), '_blank', 'noopener');
        toastr.info('The PDF was downloaded. Attach it in the WhatsApp chat.');
      });
    });

    $('#btnSendPrint').on('click', function () {
      if (!sendData) { return; }
      var w = window.open('', '_blank');
      if (!w) { toastr.warning('Allow pop-ups to open the receipt PDF, then print it from there.'); return; }
      pdfMake.createPdf(receiptDoc(sendData)).getBlob(function (blob) {
        w.location.href = URL.createObjectURL(blob);
        if (!w) { toastr.warning('Allow pop-ups to open the receipt PDF, then print it from there.'); }
      });
    });

    var deleteId = 0, deleteDeposit = 0;

    $('#receiptsTable tbody').on('click', '.btn-del', function () {
      var d = rowData(this);
      if (!d || d.locked) { return; }
      deleteId = d.receiptid;
      deleteDeposit = d.fromdeposit ? 1 : 0;
      $('#delText').empty().append(
        document.createTextNode('Delete receipt '),
        $('<b>').text((d.fromdeposit ? 'D-' : '#') + d.receiptid),
        document.createTextNode(' (' + fmt(d.amount) + ', ' + (d.partyname || '') + ')? This cannot be undone. Its journal entry is removed too.')
      );
      $('#deleteModal').modal('show');
    });

    $('#btnConfirmDelete').on('click', function () {
      var $btn = $(this).prop('disabled', true);
      api({ action: 'delete', receiptid: deleteId, fromdeposit: deleteDeposit }).done(function (res) {
        if (res.success) {
          toastr.success(res.message);
          table.ajax.reload(null, false);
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