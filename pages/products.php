<?php

declare(strict_types=1);

/**
 * pages/products.php
 * ---------------------------------------------------------------
 * Bushra Farming and Livestock: Products list (sidebar > Products).
 *
 * LOGIN REQUIRED (same as pages/dashboard.php): an anonymous visitor is redirected to login.php (dt_require_login),
 * and a signed-in user needs the Products permission (menu 4, submenu 1).
 * The sidebar and the user menu only show pages the signed-in user may open
 * (the first administrator sees everything).
 *
 * Stock approach: stored integer column products.currentstock (in SALES units), set by Add / Edit (0 to 9,999,999).
 * A purchase made from this page adds its sales units to currentstock (same rule as pages/purchases.php).
 *
 * Tables and columns expected (single tenant, no agency id anywhere):
 *   products     (productid, name, unitcost, purchaseunit, salesunit, conversionfactor, wholesaleprice, retailprice, currentstock, expiredate)
 *                unitcost = cost of one SALES unit (decimal 9,2, default 0)
 *   activitylogs (userid, action, description, activitydate)   userid must accept NULL
 *
 * One page, five AJAX actions (POST, JSON): list, save, delete, purchaselookups, purchasesave.
 * Same shell as pages/livestock.php, same architecture as the Dalsan customers page.
 *
 * PURCHASE PRODUCT (this page only, products only, one line per purchase):
 *   Tables used (single tenant, all names lowercase, same as pages/purchases.php):
 *     purchases     (purchaseid, supplierid, purchasedate, reference, totalamount, paidamount, paidfromaccountid, note)
 *     purchaseitems (purchaseitemid, purchaseid, itemtype, livestockid, productid, quantity, unitprice, linetotal, stockadded)
 *     suppliers     (supplierid, name)
 *     accounts      (accountid, parentaccountid, code, accountname, accounttype, status)
 *     payments      (optional, see BF_PAYMENTS): a missing table or column is logged and skipped.
 *     Optional tables for the available balance of the paying account (same formula as pages/chartofaccounts.php):
 *       receipts.accountid, payments.accountid, accounttransfers.fromaccountid / toaccountid, expenses.paidfromaccountid
 *       (each needs an amount column; a missing table or column is logged and counts as 0).
 *   A purchase saved here is identical to one saved in pages/purchases.php (same columns, same stockadded rule,
 *   same products.unitcost update, same automatic payment row), so it can be edited or deleted there and the
 *   stock and the payment are reversed correctly.
 *
 * Activity rows are written with userid NULL ("System" on the dashboard). To store the signed-in user id,
 * pass it to dt_log_product() / dt_log_purchase().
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

const DT_MAX_NAME  = 150;
const DT_MAX_UNIT  = 50;
const DT_MAX_STOCK = 9999999;

const DT_MAX_REFERENCE = 50;
const DT_MAX_LINES     = 200;
const DT_MAX_WALKIN    = 100;
const DT_MAX_PRICE_MINOR = 999999999;
const DT_SALE_QTY_DIGITS = 7;

const BF_WALKIN_NAME      = 'Walk-in';
const BF_NO_SUPPLIER_NAME = 'None';
const DT_JOURNAL_OPENING  = 'productopening';

const DT_DROPDOWN_MAX      = 5;    // maximum accounts shown per dropdown
const DT_DROPDOWN_FALLBACK = true; // true: a role with no ticked account keeps the old full list; false: shows nothing

const DT_ROLE_INFO = [
    'inventory'  => ['types' => ['Assets'],    'role' => 'productinventory'],
    'receivable' => ['types' => ['Assets'],    'role' => 'receivable'],
    'payable'    => ['types' => ['Liability'], 'role' => 'payable'],
    'revenue'    => ['types' => ['Revenue'],   'role' => 'sales_revenue'],
    'cogs'       => ['types' => ['Expense'],   'role' => 'cogs'],
    'equity'     => ['types' => ['Revenue'],   'role' => 'opening_revenue'],
];

const BF_INVOICES = [
    'table' => 'invoices', 'id' => 'invoiceid', 'customerid' => 'customerid', 'date' => 'invoicedate',
    'reference' => 'reference', 'total' => 'totalamount', 'paid' => 'paidamount', 'account' => 'receivedinaccountid', 'note' => 'note',
];
const BF_INVOICEITEMS = [
    'table' => 'invoiceitems', 'id' => 'invoiceitemid', 'invoiceid' => 'invoiceid', 'itemtype' => 'itemtype',
    'livestockid' => 'livestockid', 'productid' => 'productid', 'quantity' => 'quantity', 'priceeach' => 'priceeach',
    'costeach' => 'costeach', 'linetotal' => 'linetotal',
];
const BF_SALERETURNS = [
    'table' => 'salereturns', 'id' => 'returnid', 'invoiceid' => 'invoiceid', 'customerid' => 'customerid',
    'date' => 'returndate', 'total' => 'totalamount', 'note' => 'note',
];
const BF_SALERETURNITEMS = [
    'table' => 'salereturnitems', 'id' => 'returnitemid', 'returnid' => 'returnid', 'invoiceitemid' => 'invoiceitemid',
    'livestockid' => 'livestockid', 'productid' => 'productid', 'quantity' => 'quantity', 'priceeach' => 'priceeach', 'linetotal' => 'linetotal',
];
const BF_SALEREFUNDS = [
    'table' => 'salerefunds', 'id' => 'refundid', 'invoiceid' => 'invoiceid', 'returnid' => 'returnid',
    'customerid' => 'customerid', 'accountid' => 'accountid', 'amount' => 'amount', 'date' => 'refunddate', 'note' => 'note',
];
const BF_RECEIPTS = [
    'table' => 'receipts', 'customerid' => 'customerid', 'invoiceid' => 'invoiceid', 'accountid' => 'accountid',
    'amount' => 'amount', 'date' => 'receiptdate', 'note' => 'note',
];
const BF_RECEIPT_NOTE = 'Received with invoice';

/** Account balance sources, each ONCE (livestock.php lists salerefunds twice: that is a bug). */
const DT_BALANCE_SOURCES_V2 = [
    ['receipts', 'accountid', 1],
    ['payments', 'accountid', -1],
    ['accounttransfers', 'toaccountid', 1],
    ['accounttransfers', 'fromaccountid', -1],
    ['expenses', 'paidfromaccountid', -1],
    ['salerefunds', 'accountid', -1],
];

const DT_PRODUCT_REFS_V2 = [
    ['purchaseitems', 'productid', 'purchase line'],
    ['invoiceitems', 'productid', 'invoice line'],
    ['quotationitems', 'productid', 'quotation line'],
    ['salereturnitems', 'productid', 'sale return line'],
    ['productadjustments', 'productid', 'stock adjustment'],
];
const DT_MAX_NOTE      = 255;

const DT_FACTOR_INT_DIGITS = 6;  // 999,999.9999
const DT_FACTOR_SCALE      = 4;
const DT_PRICE_INT_DIGITS  = 7;  // 9,999,999.99
const DT_PRICE_SCALE       = 2;

const DT_QTY_INT_DIGITS   = 6;  // 999,999.9999 (same limit as pages/purchases.php)
const DT_QTY_SCALE        = 4;  // purchaseitems.quantity is decimal(10,4)
const DT_TOTAL_INT_DIGITS = 9;  // 999,999,999.99 (decimal 11,2)
const DT_MAX_TOTAL_MINOR  = 99999999999;
const DT_MAX_COST_MINOR   = 999999999; // products.unitcost decimal(9,2)

const DT_LOGO_FILE = 'bushrofarmingandlivestocklogo.png'; // preferred logo file name
const DT_LOGO_DIRS = ['uploads', 'assets', 'images'];     // folders next to pages/ searched for the logo (in this order)

/** Table and column names of the products table (fixed values, never user input). Fix a name here if your schema differs. */
const BF_PRODUCTS = [
    'table'    => 'products',
    'id'       => 'productid',
    'name'     => 'productname',
    'purchase' => 'purchaseunit',
    'sales'    => 'salesunit',
    'ratio'    => 'UnitRatio',
    'stock'    => 'quantity',
    'cost'     => 'unitcost',
    'price'    => 'unitprice',
    'expire'   => 'expiredate',
];

/** Old version (wholesale / retail), never used. */
const BF_PRODUCTS_OLD = [
    'table'        => 'products',
    'id'           => 'productid',
    'name'         => 'name',
    'unitcost'     => 'unitcost',
    'purchaseunit' => 'purchaseunit',
    'salesunit'    => 'salesunit',
    'factor'       => 'conversionfactor',
    'wholesale'    => 'wholesaleprice',
    'retail'       => 'retailprice',
    'stock'        => 'currentstock',
    'expire'       => 'expiredate',
];

/** Table and column names of the purchases table (fixed values, never user input). */
const BF_PURCHASES = [
    'table'      => 'purchases',
    'id'         => 'purchaseid',
    'supplierid' => 'supplierid',
    'date'       => 'purchasedate',
    'reference'  => 'reference',
    'total'      => 'totalamount',
    'paid'       => 'paidamount',
    'account'    => 'paidfromaccountid',
    'note'       => 'note',
];

/** Table and column names of the purchase lines table (fixed values, never user input). */
const BF_PURCHASEITEMS = [
    'table'        => 'purchaseitems',
    'id'           => 'purchaseitemid',
    'purchaseid'   => 'purchaseid',
    'itemtype'     => 'itemtype',
    'livestockid'  => 'livestockid',
    'productid'    => 'productid',
    'quantity'     => 'quantity',
    'costeach'     => 'costeach',
    'priceeach'    => 'priceeach',
    'purchasecost' => 'totalcost', // DB column renamed: Total Cost
    'stockadded'   => 'stockadded',
];

/** Old version, never used. */
const BF_PURCHASEITEMS_OLD = [
    'table'       => 'purchaseitems',
    'id'          => 'purchaseitemid',
    'purchaseid'  => 'purchaseid',
    'itemtype'    => 'itemtype',
    'livestockid' => 'livestockid',
    'productid'   => 'productid',
    'quantity'    => 'quantity',
    'unitprice'   => 'unitprice',
    'linetotal'   => 'linetotal',
    'stockadded'  => 'stockadded',
];

/**
 * Table and column names of the payments table (fixed values, never user input). Fix a name here if your schema differs.
 * The row written by this page carries BF_PAYMENT_NOTE in the note column so it can be told apart from payments
 * entered on the Payments page (same marker as pages/purchases.php). If the table or a column does not exist,
 * the payment row is skipped (logged).
 */
const BF_PAYMENTS = [
    'table'      => 'payments',
    'supplierid' => 'supplierid',
    'purchaseid' => 'purchaseid',
    'accountid'  => 'accountid',
    'amount'     => 'amount',
    'date'       => 'paymentdate',
    'note'       => 'note',
];

/** Exact note text that marks the automatic payment row of a purchase. */
const BF_PAYMENT_NOTE = 'Paid with purchase';

/**
 * Amount sources of the account balance (same formula as pages/chartofaccounts.php):
 * [table, account column, sign (1 adds, -1 subtracts)].
 * Fixed whitelist (never user input). A table or column that does not exist is logged and skipped.
 */
const DT_BALANCE_SOURCES = [
    ['receipts', 'accountid', 1],
    ['payments', 'accountid', -1],
    ['accounttransfers', 'toaccountid', 1],
    ['accounttransfers', 'fromaccountid', -1],
    ['expenses', 'paidfromaccountid', -1],
];

/** Unit suggestions for the modal datalist (the user can type anything). */
const DT_UNIT_SUGGESTIONS = ['Piece', 'Box', 'Carton', 'Pack', 'Bottle', 'Kg', 'Litre', 'Bag', 'Sack', 'Dozen'];

/**
 * Tables that reference the product id and block a delete: [table, column, noun].
 * Fixed whitelist (never user input). A table or column that does not exist is logged and skipped.
 */
const DT_PRODUCT_REFS = [
    ['purchaseitems', 'productid', 'purchase line'],
    ['saleitems', 'productid', 'sale line'],
    ['quotationitems', 'productid', 'quotation line'],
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

/* ================================================================
 * 3. SHARED BUSINESS RULES (decimals, read and validate, load and lock, unique name, count references, log)
 * ============================================================== */

/**
 * Convert a validated decimal string (digits, optional dot) to an integer of minor units.
 * No float is ever involved: "12.5" with scale 2 gives 1250.
 *
 * @param string $raw   Validated decimal string.
 * @param int    $scale Number of decimals of the minor unit.
 *
 * @return int Minor units.
 */
function dt_decimal_to_minor(string $raw, int $scale): int
{
    $parts = explode('.', $raw, 2);
    $frac  = str_pad($parts[1] ?? '', $scale, '0');

    return (int)$parts[0] * (10 ** $scale) + (int)$frac;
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
 * Format signed minor units (scale 2) for a message: "$1,234.50" (a negative amount gives "-$5.00").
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

/**
 * Strictly parse a posted decimal string.
 *
 * @param string $raw       Trimmed posted text.
 * @param int    $intDigits Maximum digits before the dot.
 * @param int    $scale     Maximum digits after the dot.
 * @param bool   $positive  True when the value must be greater than zero.
 * @param string $message   Message when invalid.
 * @param string $field     Field name for the message.
 *
 * @return int Value in minor units.
 *
 * @throws DtFail When the text is not a valid decimal in range.
 */
function dt_parse_decimal(string $raw, int $intDigits, int $scale, bool $positive, string $message, string $field): int
{
    if (!preg_match('/^\d{1,' . $intDigits . '}(?:\.\d{1,' . $scale . '})?$/D', $raw)) {
        throw new DtFail($message, false, $field);
    }
    $minor = dt_decimal_to_minor($raw, $scale);
    if ($positive && $minor <= 0) {
        throw new DtFail($message, false, $field);
    }

    return $minor;
}

/**
 * Validate an optional Y-m-d date (the expire date of a product).
 *
 * @param string $raw Trimmed posted text (empty means no date).
 *
 * @return ?string Date as Y-m-d, or null when empty.
 *
 * @throws DtFail When not a real date.
 */
function dt_parse_date(string $raw): ?string
{
    if ($raw === '') {
        return null;
    }
    $date = DateTime::createFromFormat('!Y-m-d', $raw);
    if (!$date instanceof DateTime || $date->format('Y-m-d') !== $raw) {
        throw new DtFail('Expire date must be a valid date.', false, 'expiredate');
    }

    return $raw;
}

/**
 * Validate a required Y-m-d date (the purchase date; same rule as dt_parse_date() of pages/purchases.php).
 *
 * @param string $raw     Trimmed posted text.
 * @param string $message Message when invalid.
 * @param string $field   Field key for the message.
 *
 * @return string Date as Y-m-d.
 *
 * @throws DtFail When not a real date.
 */
function dt_parse_required_date(string $raw, string $message, string $field): string
{
    $date = DateTime::createFromFormat('!Y-m-d', $raw);
    if (!$date instanceof DateTime || $date->format('Y-m-d') !== $raw) {
        throw new DtFail($message, false, $field);
    }

    return $raw;
}

/**
 * Read and validate the posted product fields (used by save).
 *
 * @return array{id:int,name:string,unitcost:string,purchaseunit:string,salesunit:string,factor:string,wholesale:string,retail:string,stock:int,expire:?string} Clean fields (decimals as fixed-scale strings).
 *
 * @throws DtFail On invalid input.
 */
function dt_read_product_input(): array
{
    $id           = max(0, (int)($_POST['productid'] ?? 0));
    $name         = trim((string)($_POST['name'] ?? ''));
    $purchaseUnit = trim((string)($_POST['purchaseunit'] ?? ''));
    $salesUnit    = trim((string)($_POST['salesunit'] ?? ''));
    $rawUnitCost  = trim((string)($_POST['unitcost'] ?? ''));
    $rawFactor    = trim((string)($_POST['conversionfactor'] ?? ''));
    $rawWholesale = trim((string)($_POST['wholesaleprice'] ?? ''));
    $rawRetail    = trim((string)($_POST['retailprice'] ?? ''));
    $rawStock     = trim((string)($_POST['currentstock'] ?? ''));
    $rawExpire    = trim((string)($_POST['expiredate'] ?? ''));

    /* Optional numbers: left empty means 0 (only name, purchase unit, sales unit and conversion factor are required). */
    $rawUnitCost  = $rawUnitCost === '' ? '0' : $rawUnitCost;
    $rawWholesale = $rawWholesale === '' ? '0' : $rawWholesale;
    $rawRetail    = $rawRetail === '' ? '0' : $rawRetail;
    $rawStock     = $rawStock === '' ? '0' : $rawStock;

    if ($name === '') {
        throw new DtFail('Name is required.', false, 'name');
    }
    if (mb_strlen($name) > DT_MAX_NAME) {
        throw new DtFail('Name is too long (maximum ' . DT_MAX_NAME . ' characters).', false, 'name');
    }
    if ($purchaseUnit === '') {
        throw new DtFail('Purchase unit is required.', false, 'purchaseunit');
    }
    if (mb_strlen($purchaseUnit) > DT_MAX_UNIT) {
        throw new DtFail('Purchase unit is too long (maximum ' . DT_MAX_UNIT . ' characters).', false, 'purchaseunit');
    }
    if ($salesUnit === '') {
        throw new DtFail('Sales unit is required.', false, 'salesunit');
    }
    if (mb_strlen($salesUnit) > DT_MAX_UNIT) {
        throw new DtFail('Sales unit is too long (maximum ' . DT_MAX_UNIT . ' characters).', false, 'salesunit');
    }

    $factor = dt_parse_decimal(
        $rawFactor,
        DT_FACTOR_INT_DIGITS,
        DT_FACTOR_SCALE,
        true,
        'Conversion factor must be greater than 0, with up to 4 decimals (maximum 999,999.9999).',
        'conversionfactor'
    );
    $priceMessage = ' must be 0 or more, with up to 2 decimals (maximum 9,999,999.99).';
    $wholesale = dt_parse_decimal($rawWholesale, DT_PRICE_INT_DIGITS, DT_PRICE_SCALE, false, 'Wholesale price' . $priceMessage, 'wholesaleprice');
    $retail    = dt_parse_decimal($rawRetail, DT_PRICE_INT_DIGITS, DT_PRICE_SCALE, false, 'Retail price' . $priceMessage, 'retailprice');
    $unitCost  = dt_parse_decimal($rawUnitCost, DT_PRICE_INT_DIGITS, DT_PRICE_SCALE, false, 'Unit cost' . $priceMessage, 'unitcost');
    if ($retail < $wholesale) {
        throw new DtFail('Retail price cannot be lower than the wholesale price.', false, 'retailprice');
    }

    if ($rawStock === '' || !ctype_digit($rawStock) || strlen($rawStock) > 10 || (int)$rawStock > DT_MAX_STOCK) {
        throw new DtFail('Current stock must be a whole number from 0 to ' . number_format(DT_MAX_STOCK) . '.', false, 'currentstock');
    }
    $expire = dt_parse_date($rawExpire);

    return [
        'id'           => $id,
        'name'         => $name,
        'unitcost'     => dt_minor_to_decimal($unitCost, DT_PRICE_SCALE),
        'purchaseunit' => $purchaseUnit,
        'salesunit'    => $salesUnit,
        'factor'       => dt_minor_to_decimal($factor, DT_FACTOR_SCALE),
        'wholesale'    => dt_minor_to_decimal($wholesale, DT_PRICE_SCALE),
        'retail'       => dt_minor_to_decimal($retail, DT_PRICE_SCALE),
        'stock'        => (int)$rawStock,
        'expire'       => $expire,
    ];
}

/**
 * Load and lock (FOR UPDATE) a product row. Call inside a transaction.
 *
 * @param PDO    $pdo   Connection.
 * @param int    $id    Product id.
 * @param string $field Field key returned to the browser when the row is not found (empty for none).
 *
 * @return array<string,mixed> Row (id, name, stock, factor).
 *
 * @throws DtFail When not found.
 */
function dt_lock_product(PDO $pdo, int $id, string $field = ''): array
{
    $s   = BF_PRODUCTS;
    $row = dt_q(
        $pdo,
        "SELECT `{$s['id']}` AS id, `{$s['name']}` AS name, `{$s['stock']}` AS stock, `{$s['factor']}` AS factor FROM `{$s['table']}` WHERE `{$s['id']}` = :id FOR UPDATE",
        ['id' => $id]
    )->fetch();
    if (!is_array($row)) {
        throw new DtFail('Product not found.', false, $field);
    }

    return $row;
}

/**
 * Make sure no other product row has the same name (case-insensitive).
 *
 * @param PDO    $pdo      Connection.
 * @param string $name     Name to check.
 * @param int    $exceptId Row to ignore (0 when adding).
 *
 * @return void
 *
 * @throws DtFail When the name is already used.
 */
function dt_assert_unique_name(PDO $pdo, string $name, int $exceptId): void
{
    $s     = BF_PRODUCTS;
    $count = (int)dt_q(
        $pdo,
        "SELECT COUNT(*) FROM `{$s['table']}` WHERE LOWER(`{$s['name']}`) = LOWER(:n) AND `{$s['id']}` <> :id",
        ['n' => $name, 'id' => $exceptId]
    )->fetchColumn();
    if ($count > 0) {
        throw new DtFail('A product named "' . $name . '" already exists.', false, 'name');
    }
}

/**
 * Count the records that use a product (see DT_PRODUCT_REFS).
 * A missing table or column (SQLSTATE 42S02 / 42S22) is logged and skipped; any other database error is rethrown.
 *
 * @param PDO $pdo Connection.
 * @param int $id  Product id.
 *
 * @return array<int,string> Texts such as "2 sale lines", empty when the product is unused.
 *
 * @throws PDOException On a database error other than a missing table or column.
 */
function dt_count_references(PDO $pdo, int $id): array
{
    $used = [];
    foreach (DT_PRODUCT_REFS as [$table, $column, $noun]) {
        try {
            $count = (int)dt_q($pdo, "SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` = :id", ['id' => $id])->fetchColumn();
        } catch (PDOException $e) {
            if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
                dt_log_error('[products refs] skipped ' . $table . '.' . $column . ': ' . dt_describe_throwable($e));
                continue;
            }
            throw $e;
        }
        if ($count > 0) {
            $used[] = $count . ' ' . $noun . ($count > 1 ? 's' : '');
        }
    }

    return $used;
}

/**
 * Write a product activity row (call before commit). The user id is not stored: userid is NULL ("System" on the dashboard).
 *
 * @param PDO    $pdo    Connection.
 * @param string $action Add | Update | Delete.
 * @param string $text   Description.
 *
 * @return void
 */
function dt_log_product(PDO $pdo, string $action, string $text): void
{
    dt_q(
        $pdo,
        'INSERT INTO activitylogs (userid, action, description, activitydate) VALUES (NULL, :a, :d, NOW())',
        ['a' => $action, 'd' => mb_substr($text, 0, 255)]
    );
}

/* ================================================================
 * v2 RULES: Unit Ratio, one unit price, double entry journal
 * ============================================================== */

function dt_trim_qty(string $q): string
{
    return str_contains($q, '.') ? rtrim(rtrim($q, '0'), '.') : $q;
}

/** Sales units added by a purchase: quantity (scale 4) x unit ratio (scale 4), half up. At least 1. */
function dt_added_units(int $qty4, int $ratio4, string $field = 'quantity'): int
{
    if ($ratio4 <= 0 || $qty4 > intdiv(PHP_INT_MAX - 50000000, $ratio4)) {
        throw new DtFail('The stock to add is too large.', false, $field);
    }
    $added = intdiv($qty4 * $ratio4 + 50000000, 100000000);
    if ($added < 1) {
        throw new DtFail('The quantity is too small: it adds less than 1 sales unit.', false, $field);
    }

    return $added;
}

/** Cost of ONE purchase unit = purchase cost (minor, scale 2) / quantity (scale 4), half up, scale 2. */
function dt_cost_per_unit(int $costMinor, int $qty4): int
{
    return intdiv(2 * $costMinor * 10000 + $qty4, 2 * $qty4);
}

/** Weighted average cost of one sales unit (minor units, half up). */
function dt_weighted_cost(int $stock, string $costEach, int $addQty, int $addCostMinor): int
{
    $den = $stock + $addQty;
    if ($den <= 0) {
        return 0;
    }
    $num = $stock * dt_decimal_to_minor($costEach, 2) + $addCostMinor;

    return intdiv(2 * $num + $den, 2 * $den);
}

/**
 * Read and validate the posted product fields (save). Posted names: productid, productname, purchaseunit, salesunit,
 * unitratio, quantity, unitcost, unitprice, expiredate, inventoryaccountid, equityaccountid, openingdate.
 *
 * @return array<string,mixed>
 */
function dt_read_product_input_v2(): array
{
    $id        = max(0, (int)($_POST['productid'] ?? 0));
    $name      = trim((string)($_POST['productname'] ?? ''));
    $pu        = trim((string)($_POST['purchaseunit'] ?? ''));
    $su        = trim((string)($_POST['salesunit'] ?? ''));
    $rawRatio  = trim((string)($_POST['unitratio'] ?? ''));
    $rawCost   = trim((string)($_POST['unitcost'] ?? ''));
    $rawPrice  = trim((string)($_POST['unitprice'] ?? ''));
    $rawStock  = trim((string)($_POST['quantity'] ?? ''));
    $rawExpire = trim((string)($_POST['expiredate'] ?? ''));
    $rawCost   = $rawCost === '' ? '0' : $rawCost;
    $rawPrice  = $rawPrice === '' ? '0' : $rawPrice;
    $rawStock  = $rawStock === '' ? '0' : $rawStock;

    if ($name === '') {
        throw new DtFail('Product name is required.', false, 'productname');
    }
    if (mb_strlen($name) > DT_MAX_NAME) {
        throw new DtFail('Product name is too long (maximum ' . DT_MAX_NAME . ' characters).', false, 'productname');
    }
    if ($pu === '') {
        throw new DtFail('Purchase unit is required.', false, 'purchaseunit');
    }
    if (mb_strlen($pu) > DT_MAX_UNIT) {
        throw new DtFail('Purchase unit is too long (maximum ' . DT_MAX_UNIT . ' characters).', false, 'purchaseunit');
    }
    if ($su === '') {
        throw new DtFail('Sales unit is required.', false, 'salesunit');
    }
    if (mb_strlen($su) > DT_MAX_UNIT) {
        throw new DtFail('Sales unit is too long (maximum ' . DT_MAX_UNIT . ' characters).', false, 'salesunit');
    }

    $ratio = dt_parse_decimal($rawRatio, DT_FACTOR_INT_DIGITS, DT_FACTOR_SCALE, true, 'Unit ratio must be greater than 0, with up to 4 decimals (maximum 999,999.9999).', 'unitratio');
    $msg   = ' must be 0 or more, with up to 2 decimals (maximum 9,999,999.99).';
    $cost  = dt_parse_decimal($rawCost, DT_PRICE_INT_DIGITS, DT_PRICE_SCALE, false, 'Unit cost' . $msg, 'unitcost');
    $price = dt_parse_decimal($rawPrice, DT_PRICE_INT_DIGITS, DT_PRICE_SCALE, false, 'Unit price' . $msg, 'unitprice');

    if (!ctype_digit($rawStock) || strlen($rawStock) > 10 || (int)$rawStock > DT_MAX_STOCK) {
        throw new DtFail('Quantity must be a whole number from 0 to ' . number_format(DT_MAX_STOCK) . '.', false, 'quantity');
    }

    $d = [
        'id'           => $id,
        'name'         => $name,
        'purchaseunit' => $pu,
        'salesunit'    => $su,
        'ratio'        => dt_minor_to_decimal($ratio, DT_FACTOR_SCALE),
        'unitcost'     => dt_minor_to_decimal($cost, 2),
        'unitprice'    => dt_minor_to_decimal($price, 2),
        'stock'        => (int)$rawStock,
        'expire'       => dt_parse_date($rawExpire),
        'invacc'       => max(0, (int)($_POST['inventoryaccountid'] ?? 0)),
        'eqacc'        => max(0, (int)($_POST['equityaccountid'] ?? 0)),
        'opendate'     => trim((string)($_POST['openingdate'] ?? '')),
    ];
    $d['value'] = $d['stock'] * $cost;
    if ($d['value'] > DT_MAX_TOTAL_MINOR) {
        throw new DtFail('The opening value (unit cost x quantity) is too large (maximum 999,999,999.99).', false, 'quantity');
    }

    return $d;
}

/** Load and lock a product row. Keys: id, name, stock, ratio, cost, price. */
function dt_lock_product_v2(PDO $pdo, int $id, string $field = ''): array
{
    $s   = BF_PRODUCTS;
    $row = dt_q(
        $pdo,
        "SELECT `{$s['id']}` AS id, `{$s['name']}` AS name, `{$s['stock']}` AS stock, `{$s['ratio']}` AS ratio, `{$s['cost']}` AS cost, `{$s['price']}` AS price
           FROM `{$s['table']}` WHERE `{$s['id']}` = :id FOR UPDATE",
        ['id' => $id]
    )->fetch();
    if (!is_array($row)) {
        throw new DtFail('Product not found.', false, $field);
    }

    return $row;
}

/** Lock product rows in ascending id order. $firstLine maps id => first line number (for the field key). */
function dt_lock_product_set_v2(PDO $pdo, array $ids, array $firstLine = []): array
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    sort($ids);
    $out = [];
    foreach ($ids as $pid) {
        try {
            $out[$pid] = dt_lock_product_v2($pdo, $pid);
        } catch (DtFail $e) {
            $n = $firstLine[$pid] ?? 0;
            if ($n > 0) {
                throw new DtFail('Line ' . $n . ': the selected product does not exist.', false, 'lines:' . $n . ':product');
            }
            throw $e;
        }
    }

    return $out;
}

function dt_assert_unique_name_v2(PDO $pdo, string $name, int $exceptId): void
{
    $s = BF_PRODUCTS;
    $c = (int)dt_q(
        $pdo,
        "SELECT COUNT(*) FROM `{$s['table']}` WHERE LOWER(`{$s['name']}`) = LOWER(:n) AND `{$s['id']}` <> :id",
        ['n' => $name, 'id' => $exceptId]
    )->fetchColumn();
    if ($c > 0) {
        throw new DtFail('A product named "' . $name . '" already exists.', false, 'productname');
    }
}

function dt_count_references_v2(PDO $pdo, int $id): array
{
    $used = [];
    foreach (DT_PRODUCT_REFS_V2 as [$table, $column, $noun]) {
        try {
            $count = (int)dt_q($pdo, "SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` = :id", ['id' => $id])->fetchColumn();
        } catch (PDOException $e) {
            if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
                dt_log_error('[products refs] skipped ' . $table . '.' . $column . ': ' . dt_describe_throwable($e));
                continue;
            }
            throw $e;
        }
        if ($count > 0) {
            $used[] = $count . ' ' . $noun . ($count > 1 ? 's' : '');
        }
    }

    return $used;
}

/** Balance of accounts in signed minor units: receipts - payments + transfers in - transfers out - expenses - sale refunds. */
/** Balance of accounts in signed minor units: journal lines (skipbalance = 0) + receipts, deposits, payments, transfers, expenses, refunds (same formula as chartofaccounts.php). */
function dt_account_balances_v2(PDO $pdo, ?int $only = null): array
{
    $balances = dt_account_balances_v2_old($pdo, $only);

    /* Extra sources that the old list did not read: customer deposits (+) and deposit refunds (-). */
    foreach ([['customerdeposits', 'accountid', 1], ['customerdepositrefunds', 'accountid', -1]] as [$table, $column, $sign]) {
        try {
            $sql    = "SELECT `{$column}` AS accountid, SUM(amount) AS total FROM `{$table}` WHERE `{$column}` IS NOT NULL"
                . ($only !== null ? " AND `{$column}` = :id" : '') . " GROUP BY `{$column}`";
            $params = $only !== null ? ['id' => $only] : [];
            foreach (dt_q($pdo, $sql, $params)->fetchAll() as $r) {
                $id            = (int)$r['accountid'];
                $balances[$id] = ($balances[$id] ?? 0) + $sign * dt_sum_to_minor((string)($r['total'] ?? '0'));
            }
        } catch (PDOException $e) {
            if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
                throw $e;
            }
            dt_log_error('[products balances] skipped ' . $table . '.' . $column . ': ' . dt_describe_throwable($e));
        }
    }

    /* Journal lines: debit - credit, only lines that are not already counted by receipts / payments / refunds. */
    try {
        $sql    = 'SELECT accountid, SUM(debit - credit) AS total FROM journallines WHERE skipbalance = 0'
            . ($only !== null ? ' AND accountid = :id' : '') . ' GROUP BY accountid';
        $params = $only !== null ? ['id' => $only] : [];
        foreach (dt_q($pdo, $sql, $params)->fetchAll() as $r) {
            $id            = (int)$r['accountid'];
            $balances[$id] = ($balances[$id] ?? 0) + dt_sum_to_minor((string)($r['total'] ?? '0'));
        }
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
            throw $e;
        }
        dt_log_error('[products balances] skipped journallines: ' . dt_describe_throwable($e));
    }

    return $balances;
}

/** Old version (receipts, payments, transfers, expenses, refunds only), used as the base of the new one above. */
function dt_account_balances_v2_old(PDO $pdo, ?int $only = null): array
{
    $balances = [];
    foreach (DT_BALANCE_SOURCES_V2 as [$table, $column, $sign]) {
        $sql    = "SELECT `{$column}` AS accountid, SUM(amount) AS total FROM `{$table}` WHERE `{$column}` IS NOT NULL"
            . ($only !== null ? " AND `{$column}` = :id" : '') . " GROUP BY `{$column}`";
        $params = $only !== null ? ['id' => $only] : [];
        try {
            $rows = dt_q($pdo, $sql, $params)->fetchAll();
        } catch (PDOException $e) {
            if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
                dt_log_error('[products balances] skipped ' . $table . '.' . $column . ': ' . dt_describe_throwable($e));
                continue;
            }
            throw $e;
        }
        foreach ($rows as $r) {
            $id            = (int)$r['accountid'];
            $balances[$id] = ($balances[$id] ?? 0) + $sign * dt_sum_to_minor((string)($r['total'] ?? '0'));
        }
    }

    return $balances;
}

/** No negative balance: the account (already locked) must hold at least $needMinor. */
function dt_assert_balance(PDO $pdo, int $accountId, int $needMinor, string $field): void
{
    $available = dt_account_balances_v2($pdo, $accountId)[$accountId] ?? 0;
    if ($needMinor > $available) {
        $a     = dt_q($pdo, 'SELECT code, accountname FROM accounts WHERE accountid = :id', ['id' => $accountId])->fetch();
        $label = is_array($a) ? (string)$a['code'] . ' ' . (string)$a['accountname'] : '#' . $accountId;
        throw new DtFail('Insufficient balance in ' . $label . ': available ' . dt_format_minor($available) . ', required ' . dt_format_minor($needMinor) . '.', false, $field);
    }
}

/* ---------- Double entry journal ---------- */

/** Active leaf account with the role of $role (first by code). */
function dt_journal_account(PDO $pdo, string $role): int
{
    $info = DT_ROLE_INFO[$role] ?? null;
    if ($info === null) {
        throw new RuntimeException('Unknown journal role: ' . $role);
    }
    $rows = dt_q(
        $pdo,
        "SELECT a.accountid, a.code, a.accounttype FROM accounts a
          WHERE a.accountrole = :r AND a.status = 'ON'
            AND NOT EXISTS (SELECT 1 FROM accounts c WHERE c.parentaccountid = a.accountid)",
        ['r' => $info['role']]
    )->fetchAll();
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));
    foreach ($rows as $r) {
        if (in_array((string)$r['accounttype'], $info['types'], true)) {
            return (int)$r['accountid'];
        }
    }
    throw new DtFail('Accounting setup error: no active posting account with the role "' . $info['role'] . '" exists in the Chart of Accounts. Nothing was saved.');
}

/** Validate one chosen account (exists, ON, right type, right role, leaf). 0 when not needed and not chosen. */
function dt_pick_account(PDO $pdo, int $id, string $role, bool $needed, string $label, string $field): int
{
    if ($id <= 0) {
        if ($needed) {
            throw new DtFail($label . ' is required.', false, $field);
        }

        return 0;
    }
    $row = dt_q(
        $pdo,
        'SELECT a.accounttype, a.status, a.accountrole,
                (SELECT COUNT(*) FROM accounts c WHERE c.parentaccountid = a.accountid) AS kids
           FROM accounts a WHERE a.accountid = :id',
        ['id' => $id]
    )->fetch();
    if (!is_array($row)) {
        throw new DtFail('The selected ' . $label . ' does not exist.', false, $field);
    }
    if (strtoupper((string)$row['status']) !== 'ON') {
        throw new DtFail('The selected ' . $label . ' is OFF in the Chart of Accounts.', false, $field);
    }
    $types = DT_ROLE_INFO[$role]['types'];
    if (!in_array((string)$row['accounttype'], $types, true)) {
        throw new DtFail('The ' . $label . ' must be of type ' . implode(' or ', $types) . '.', false, $field);
    }
 
    if ((int)$row['kids'] > 0 && $role !== 'inventory') {
        throw new DtFail('The ' . $label . ' is a group account. Select one of its sub-accounts.', false, $field);
    }

    return $id;
}

/** Saved account id, or the account with the role when none was saved (old rows). */
function dt_role_account_or(PDO $pdo, int $saved, string $role): int
{
    return $saved > 0 ? $saved : dt_journal_account($pdo, $role);
}

/**
 * Post a balanced journal entry inside the transaction of the source record.
 * Lines: ['account' => id, 'debit' => minor, 'credit' => minor, 'skip' => 0|1]. skip = 1: cash already counted by
 * receipts / payments / salerefunds. Zero lines are dropped; an entry with no amounts is not saved (returns 0).
 */
function dt_journal_post(PDO $pdo, string $sourceType, int $sourceId, string $date, string $description, array $lines): int
{
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('dt_journal_post must run inside the transaction of the source record.');
    }
    $debit  = 0;
    $credit = 0;
    $clean  = [];
    foreach ($lines as $l) {
        $dr = (int)$l['debit'];
        $cr = (int)$l['credit'];
        if ($dr === 0 && $cr === 0) {
            continue;
        }
        if ($dr < 0 || $cr < 0 || ($dr > 0 && $cr > 0) || (int)$l['account'] <= 0) {
            throw new DtFail('Journal line is not valid. Nothing was saved.');
        }
        $debit  += $dr;
        $credit += $cr;
        $clean[] = ['account' => (int)$l['account'], 'debit' => $dr, 'credit' => $cr, 'skip' => (int)!empty($l['skip'])];
    }
    if ($clean === []) {
        return 0;
    }
    $ids = [];
    foreach ($clean as $l) {
        $ids[$l['account']] = true;
    }
    $marks  = [];
    $params = [];
    foreach (array_keys($ids) as $k => $accId) {
        $marks[]          = ':g' . $k;
        $params['g' . $k] = (int)$accId;
    }
    $group = dt_q(
        $pdo,
        'SELECT p.code, p.accountname FROM accounts p
          WHERE p.accountid IN (' . implode(', ', $marks) . ')
            AND NOT (p.accounttype = \'Assets\' AND p.accountname LIKE \'%Inventory%\') AND EXISTS (SELECT 1 FROM accounts c WHERE c.parentaccountid = p.accountid) ORDER BY p.code ASC LIMIT 1',
        $params
    )->fetch();
    if (is_array($group)) {
        throw new DtFail('Accounting setup error: ' . $group['code'] . ' ' . $group['accountname'] . ' is a group account. Post to one of its sub-accounts. Nothing was saved.');
    }
    if ($debit !== $credit) {
        throw new DtFail('Journal is not balanced (debit ' . dt_format_minor($debit) . ', credit ' . dt_format_minor($credit) . '). Nothing was saved.');
    }

    try {
        dt_q(
            $pdo,
            'INSERT INTO journalentries (entrydate, sourcetype, sourceid, description, totalamount) VALUES (:d, :t, :s, :x, :a)',
            ['d' => $date, 't' => $sourceType, 's' => $sourceId, 'x' => mb_substr($description, 0, 255), 'a' => dt_minor_to_decimal($debit, 2)]
        );
        $entryId = (int)$pdo->lastInsertId();
        $ins     = $pdo->prepare('INSERT INTO journallines (journalentryid, accountid, debit, credit, skipbalance) VALUES (:j, :a, :dr, :cr, :sk)');
        foreach ($clean as $l) {
            $ins->execute([
                'j' => $entryId, 'a' => $l['account'],
                'dr' => dt_minor_to_decimal($l['debit'], 2), 'cr' => dt_minor_to_decimal($l['credit'], 2), 'sk' => $l['skip'],
            ]);
        }
    } catch (PDOException $e) {
        if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
            dt_log_error('[journal] ' . dt_describe_throwable($e));
            throw new DtFail('The journal tables are missing. Run the journal SQL in phpMyAdmin first. Nothing was saved.');
        }
        throw $e;
    }

    return $entryId;
}

/** Remove the journal entry (and lines) of a source record. */
function dt_journal_delete(PDO $pdo, string $sourceType, int $sourceId): void
{
    try {
        dt_q(
            $pdo,
            'DELETE l FROM journallines l INNER JOIN journalentries e ON e.journalentryid = l.journalentryid WHERE e.sourcetype = :t AND e.sourceid = :s',
            ['t' => $sourceType, 's' => $sourceId]
        );
        dt_q($pdo, 'DELETE FROM journalentries WHERE sourcetype = :t AND sourceid = :s', ['t' => $sourceType, 's' => $sourceId]);
    } catch (PDOException $e) {
        if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
            dt_log_error('[journal delete] skipped: ' . dt_describe_throwable($e));

            return;
        }
        throw $e;
    }
}

/** Active accounts for the selects (by type) and the default account id of every role. */
/** Accounts ticked per dropdown role in accounts.dropdownroles (sorted by code, max DT_DROPDOWN_MAX each). null = column does not exist yet. */
function dt_dropdown_choices(PDO $pdo): ?array
{
    try {
        $rows = dt_q($pdo, "SELECT accountid, code, dropdownroles FROM accounts WHERE status = 'ON' AND dropdownroles IS NOT NULL AND dropdownroles <> ''")->fetchAll();
    } catch (PDOException $e) {
        if ($e->getCode() === '42S22') {
            dt_log_error('[dropdown choices] column dropdownroles missing: ' . dt_describe_throwable($e));

            return null;
        }
        throw $e;
    }
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));
    $out = [];
    foreach ($rows as $r) {
        foreach (explode(',', (string)$r['dropdownroles']) as $k) {
            $k = strtolower(trim($k));
            if ($k !== '' && count($out[$k] ?? []) < DT_DROPDOWN_MAX) {
                $out[$k][] = (int)$r['accountid'];
            }
        }
    }

    return $out;
}

/** Account ids already used by the purchase, invoice or product being edited (they stay selectable even if not ticked). */
function dt_dropdown_keep_ids(PDO $pdo): array
{
    $keep = [];
    $pid  = max(0, (int)($_POST['purchaseid'] ?? 0));
    $iid  = max(0, (int)($_POST['invoiceid'] ?? 0));
    $prid = max(0, (int)($_POST['productid'] ?? 0));
    try {
        if ($pid > 0) {
            $keep = array_merge($keep, dt_q(
                $pdo,
                'SELECT paidfromaccountid FROM purchases WHERE purchaseid = :a UNION SELECT payableaccountid FROM purchases WHERE purchaseid = :b
                 UNION SELECT debitaccountid FROM purchaseitems WHERE purchaseid = :c',
                ['a' => $pid, 'b' => $pid, 'c' => $pid]
            )->fetchAll(PDO::FETCH_COLUMN));
        }
        if ($iid > 0) {
            $keep = array_merge($keep, dt_q(
                $pdo,
                'SELECT receivedinaccountid FROM invoices WHERE invoiceid = :a UNION SELECT revenueaccountid FROM invoices WHERE invoiceid = :b
                 UNION SELECT receivableaccountid FROM invoices WHERE invoiceid = :c UNION SELECT cogsaccountid FROM invoices WHERE invoiceid = :d
                 UNION SELECT inventoryaccountid FROM invoiceitems WHERE invoiceid = :e',
                ['a' => $iid, 'b' => $iid, 'c' => $iid, 'd' => $iid, 'e' => $iid]
            )->fetchAll(PDO::FETCH_COLUMN));
        }
        if ($prid > 0) {
            $keep = array_merge($keep, dt_q(
                $pdo,
                'SELECT l.accountid FROM journallines l INNER JOIN journalentries e ON e.journalentryid = l.journalentryid
                  WHERE e.sourcetype = :t AND e.sourceid = :s',
                ['t' => DT_JOURNAL_OPENING, 's' => $prid]
            )->fetchAll(PDO::FETCH_COLUMN));
        }
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
            throw $e;
        }
        dt_log_error('[dropdown keep] skipped: ' . dt_describe_throwable($e));
    }

    return array_values(array_filter(array_map('intval', $keep), static fn (int $i): bool => $i > 0));
}

/** Keep only the items whose accountid is chosen or kept (order unchanged). */
function dt_dropdown_pick(array $items, array $chosen, array $keep): array
{
    $out = [];
    foreach ($items as $it) {
        $id = (int)$it['accountid'];
        if (in_array($id, $chosen, true) || in_array($id, $keep, true)) {
            $out[] = $it;
        }
    }

    return $out;
}

/* ---------- Payment list: Paid From (Purchase) and Receipt To (Sale) accounts, from the database ---------- */

/** Permission that may set the DEFAULT payment list for everyone: same as the Users menu (menu 10, submenu 1). */
const DT_PAYLIST_ADMIN = [10, 1];

/** Id of the signed-in user (0 when unknown). If db.php already has a helper for the user id, return it here instead. */
function dt_paylist_user(): int
{
    foreach (['userid', 'user_id', 'id'] as $k) {
        if (isset($_SESSION[$k]) && (int)$_SESSION[$k] > 0) {
            return (int)$_SESSION[$k];
        }
    }

    return 0;
}

function dt_paylist_is_admin(): bool
{
    return function_exists('dt_has_permission') && (bool)dt_has_permission(DT_PAYLIST_ADMIN[0], DT_PAYLIST_ADMIN[1]);
}

/** @return array{0:list<int>,1:list<int>} [default ids, my star ids]; a missing table or column counts as none. */
function dt_paylist_ids(PDO $pdo): array
{
    $defaults = [];
    $stars    = [];
    $uid      = dt_paylist_user();
    try {
        $defaults = array_map('intval', dt_q($pdo, 'SELECT accountid FROM accounts WHERE showinpayment = 1')->fetchAll(PDO::FETCH_COLUMN));
        if ($uid > 0) {
            $stars = array_map('intval', dt_q($pdo, 'SELECT accountid FROM useraccountstars WHERE userid = :u', ['u' => $uid])->fetchAll(PDO::FETCH_COLUMN));
        }
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
            throw $e;
        }
        dt_log_error('[payment list] skipped: ' . dt_describe_throwable($e));
    }

    return [$defaults, $stars];
}

/** Account the edited purchase or invoice already uses (stays selectable even when not in the list). */
function dt_paylist_keep_ids(PDO $pdo): array
{
    $keep = [];
    $pid  = max(0, (int)($_POST['purchaseid'] ?? 0));
    $iid  = max(0, (int)($_POST['invoiceid'] ?? 0));
    try {
        if ($pid > 0) {
            $p      = BF_PURCHASES;
            $keep[] = (int)dt_q($pdo, "SELECT COALESCE(`{$p['account']}`, 0) FROM `{$p['table']}` WHERE `{$p['id']}` = :i", ['i' => $pid])->fetchColumn();
        }
        if ($iid > 0) {
            $v      = BF_INVOICES;
            $keep[] = (int)dt_q($pdo, "SELECT COALESCE(`{$v['account']}`, 0) FROM `{$v['table']}` WHERE `{$v['id']}` = :i", ['i' => $iid])->fetchColumn();
        }
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
            throw $e;
        }
        dt_log_error('[payment list keep] skipped: ' . dt_describe_throwable($e));
    }

    return array_values(array_filter($keep, static fn (int $i): bool => $i > 0));
}

/**
 * 'accounts' becomes the list the user should see; 'payall' carries every account with its flags (star, isdefault, keep, inlist).
 * Rule: my stars override the default; no stars = the default; nothing set = all accounts.
 */
function dt_paylist_apply(PDO $pdo, array $data): array
{
    if (!isset($data['accounts']) || !is_array($data['accounts'])) {
        return $data;
    }
    $ids                = array_map(static fn (array $a): int => (int)$a['accountid'], $data['accounts']);
    [$defaults, $stars] = dt_paylist_ids($pdo);
    $defaults           = array_values(array_intersect($defaults, $ids));
    $stars              = array_values(array_intersect($stars, $ids));
    $base               = $stars !== [] ? $stars : $defaults;
    $keep               = dt_paylist_keep_ids($pdo);

    $all   = [];
    $shown = [];
    foreach ($data['accounts'] as $a) {
        $id             = (int)$a['accountid'];
        $a['star']      = in_array($id, $stars, true) ? 1 : 0;
        $a['isdefault'] = in_array($id, $defaults, true) ? 1 : 0;
        $a['keep']      = in_array($id, $keep, true) ? 1 : 0;
        $a['inlist']    = ($base === [] || in_array($id, $base, true) || $a['keep'] === 1) ? 1 : 0;
        $all[]          = $a;
        if ($a['inlist'] === 1) {
            $shown[] = $a;
        }
    }
    if ($shown === []) { // never leave the dropdown empty
        foreach ($all as $k => $a) {
            $all[$k]['inlist'] = 1;
        }
        $shown = $all;
    }

    $data['accounts'] = $shown;
    $data['payall']   = $all;
    $data['payadmin'] = dt_paylist_is_admin() ? 1 : 0;

    return $data;
}

/** Action paylistset: scope "me" stars / un-stars an account for the user; scope "default" (administrator only) sets accounts.showinpayment. */
function dt_act_paylistset(PDO $pdo): array
{
    $scope = (string)($_POST['scope'] ?? '');
    $id    = max(0, (int)($_POST['accountid'] ?? 0));
    $on    = (string)($_POST['on'] ?? '') === '1';
    if (!in_array($scope, ['me', 'default'], true)) {
        throw new DtFail('Unknown list.');
    }

    return dt_transaction(static function (PDO $pdo) use ($scope, $id, $on): array {
        $found = dt_q(
            $pdo,
            "SELECT accountid FROM accounts WHERE accountid = :id AND accounttype = 'Assets' AND status = 'ON' AND parentaccountid IS NOT NULL",
            ['id' => $id]
        )->fetchColumn();
        if ($found === false) {
            throw new DtFail('The selected account does not exist.');
        }

        if ($scope === 'default') {
            if (!dt_paylist_is_admin()) {
                throw new DtFail('Only an administrator can change the default list.', true);
            }
            dt_q($pdo, 'UPDATE accounts SET showinpayment = :v WHERE accountid = :id', ['v' => $on ? 1 : 0, 'id' => $id]);
            dt_log_product($pdo, 'Update', 'Payment list default ' . ($on ? 'on' : 'off') . ': account #' . $id);

            return ['success' => true, 'message' => 'Default list saved.'];
        }

        $uid = dt_paylist_user();
        if ($uid <= 0) {
            throw new DtFail('Sign in again to save your list.');
        }
        if ($on) {
            dt_q($pdo, 'INSERT IGNORE INTO useraccountstars (userid, accountid) VALUES (:u, :a)', ['u' => $uid, 'a' => $id]);
        } else {
            dt_q($pdo, 'DELETE FROM useraccountstars WHERE userid = :u AND accountid = :a', ['u' => $uid, 'a' => $id]);
        }

        return ['success' => true, 'message' => 'Your list was saved.'];
    });
}

/** Action paylistreset: removes every star of the signed-in user, so the default list is used again. */
function dt_act_paylistreset(PDO $pdo): array
{
    $uid = dt_paylist_user();
    if ($uid <= 0) {
        throw new DtFail('Sign in again to change your list.');
    }
    dt_q($pdo, 'DELETE FROM useraccountstars WHERE userid = :u', ['u' => $uid]);

    return ['success' => true, 'message' => 'Your list was reset. The default list is used.'];
}

/** Paid From / Receipt To accounts: only the ones ticked as "paidfrom" (max 5), plus the ones the edited record already uses. */
function dt_dropdown_paidfrom(PDO $pdo, array $accounts): array
{
    $ch = dt_dropdown_choices($pdo);
    if ($ch === null) {
        return $accounts;
    }
    $chosen = $ch['paidfrom'] ?? [];
    if ($chosen === [] && DT_DROPDOWN_FALLBACK) {
        return $accounts;
    }

    return dt_dropdown_pick($accounts, $chosen, dt_dropdown_keep_ids($pdo));
}

/** Inventory dropdown: ALL active Assets accounts (group OR leaf) whose own name or any parent name contains "Inventory", plus ids in $keep. */
function dt_inventory_account_list(PDO $pdo, array $keep): array
{
    $rows = dt_q($pdo, 'SELECT accountid, parentaccountid, code, accountname, accounttype, status FROM accounts')->fetchAll();
    $map  = [];
    foreach ($rows as $r) {
        $map[(int)$r['accountid']] = [(int)($r['parentaccountid'] ?? 0), (string)$r['accountname']];
    }
    $ok = static function (int $id) use ($map): bool {
        for ($i = 0; $id > 0 && isset($map[$id]) && $i < 20; $i++) {
            if (stripos($map[$id][1], 'inventory') !== false) {
                return true;
            }
            $id = $map[$id][0];
        }

        return false;
    };
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));
    $out = [];
    foreach ($rows as $r) {
        $id = (int)$r['accountid'];
        if (strtoupper((string)$r['status']) !== 'ON' || (string)$r['accounttype'] !== 'Assets') {
            continue;
        }
        if ($ok($id) || in_array($id, $keep, true)) {
            $out[] = ['accountid' => $id, 'code' => (string)$r['code'], 'accountname' => (string)$r['accountname']];
        }
    }

    return $out;
}

/** Receivable dropdown: ONLY active leaf Assets accounts with accountrole 'receivable' (or ticked 'receivable' in dropdownroles), plus ids in $keep. Never inventory, cash or bank accounts. */
function dt_receivable_account_list(PDO $pdo, array $keep): array
{
    $rows = dt_q(
        $pdo,
        "SELECT a.accountid, a.code, a.accountname, a.accountrole, a.dropdownroles FROM accounts a
          WHERE a.accounttype = 'Assets' AND a.status = 'ON'
            AND NOT EXISTS (SELECT 1 FROM accounts c WHERE c.parentaccountid = a.accountid)"
    )->fetchAll();
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));
    $out = [];
    foreach ($rows as $r) {
        $id     = (int)$r['accountid'];
        $tick   = in_array('receivable', array_map('trim', explode(',', strtolower((string)($r['dropdownroles'] ?? '')))), true);
        $byRole = strtolower(trim((string)($r['accountrole'] ?? ''))) === 'receivable';
        $byName = stripos((string)$r['accountname'], 'receivable') !== false; // NEW: name contains "Receivable"
        if ($byRole || $tick || $byName || in_array($id, $keep, true)) {
            $out[] = ['accountid' => $id, 'code' => (string)$r['code'], 'accountname' => (string)$r['accountname']];
        }
    }

    return $out;
}

/** Old version (role or tick only), never called. Delete it when you want. */
function dt_receivable_account_list_old(PDO $pdo, array $keep): array
{
    $rows = dt_q(
        $pdo,
        "SELECT a.accountid, a.code, a.accountname, a.accountrole, a.dropdownroles FROM accounts a
          WHERE a.accounttype = 'Assets' AND a.status = 'ON'
            AND NOT EXISTS (SELECT 1 FROM accounts c WHERE c.parentaccountid = a.accountid)"
    )->fetchAll();
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));
    $out = [];
    foreach ($rows as $r) {
        $id   = (int)$r['accountid'];
        $tick = in_array('receivable', array_map('trim', explode(',', strtolower((string)($r['dropdownroles'] ?? '')))), true);
        if ((string)($r['accountrole'] ?? '') === 'receivable' || $tick || in_array($id, $keep, true)) {
            $out[] = ['accountid' => $id, 'code' => (string)$r['code'], 'accountname' => (string)$r['accountname']];
        }
    }

    return $out;
}

/** Journal account lists for the dropdowns: only the accounts ticked in Chart of Accounts (max 5 per role). */
/** Payable dropdown: active LEAF Liability accounts with role 'payable', ticked 'payable', or "Payable" in the name, plus ids in $keep. */
function dt_payable_account_list(PDO $pdo, array $keep): array
{
    $rows = dt_q(
        $pdo,
        "SELECT a.accountid, a.code, a.accountname, a.accountrole, a.dropdownroles FROM accounts a
          WHERE a.accounttype = 'Liability' AND a.status = 'ON'
            AND NOT EXISTS (SELECT 1 FROM accounts c WHERE c.parentaccountid = a.accountid)"
    )->fetchAll();
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));
    $out = [];
    foreach ($rows as $r) {
        $id     = (int)$r['accountid'];
        $tick   = in_array('payable', array_map('trim', explode(',', strtolower((string)($r['dropdownroles'] ?? '')))), true);
        $byRole = strtolower(trim((string)($r['accountrole'] ?? ''))) === 'payable';
        $byName = stripos((string)$r['accountname'], 'payable') !== false;
        if ($byRole || $tick || $byName || in_array($id, $keep, true)) {
            $out[] = ['accountid' => $id, 'code' => (string)$r['code'], 'accountname' => (string)$r['accountname']];
        }
    }

    return $out;
}

function dt_lookup_journal_accounts(PDO $pdo): array
{
    $res = dt_lookup_journal_accounts_v2_base($pdo);
    $ch  = dt_dropdown_choices($pdo);
    if ($ch === null) {
        return $res;
    }
    $keep = dt_dropdown_keep_ids($pdo);
    foreach (array_keys(DT_ROLE_INFO) as $role) {
        if ($role === 'inventory') {
            /* inventory dropdown: leaf accounts whose own name OR any parent group name contains "Inventory" (plus the one already saved on the record) */
            $invMap = [];
            foreach (dt_q($pdo, 'SELECT accountid, parentaccountid, accountname FROM accounts')->fetchAll() as $invRow) {
                $invMap[(int)$invRow['accountid']] = [(int)($invRow['parentaccountid'] ?? 0), (string)$invRow['accountname']];
            }
            $invOk = static function (int $id) use ($invMap): bool {
                for ($i = 0; $id > 0 && isset($invMap[$id]) && $i < 20; $i++) {
                    if (stripos($invMap[$id][1], 'inventory') !== false) {
                        return true;
                    }
                    $id = $invMap[$id][0];
                }

                return false;
            };
            $res['lists']['inventory'] = dt_inventory_account_list($pdo, $keep); $invOldUnused = array_values(array_filter(
                $res['lists']['inventory'] ?? [],
                static fn (array $it): bool => $invOk((int)$it['accountid']) || in_array((int)$it['accountid'], $keep, true)
            ));
            $ids = array_column($res['lists']['inventory'], 'accountid');
            if (!in_array((int)($res['defaults']['inventory'] ?? 0), $ids, true)) {
                $res['defaults']['inventory'] = (int)($ids[0] ?? 0);
            }
            continue;
        }
        if (in_array($role, ['equity', 'inventory'], true)) {
            continue; // opening credit: ALL active Revenue sub-accounts, new accounts appear automatically (no dropdownroles filter)
        }
        if ($role === 'payable') {
            $res['lists']['payable'] = dt_payable_account_list($pdo, $keep);
            $ids = array_column($res['lists']['payable'], 'accountid');
            if (!in_array((int)($res['defaults']['payable'] ?? 0), $ids, true)) {
                $res['defaults']['payable'] = (int)($ids[0] ?? 0);
            }
            continue;
        }
        if ($role === 'receivable') {
            $res['lists']['receivable'] = dt_receivable_account_list($pdo, $keep);
            $ids = array_column($res['lists']['receivable'], 'accountid');
            if (!in_array((int)($res['defaults']['receivable'] ?? 0), $ids, true)) {
                $res['defaults']['receivable'] = (int)($ids[0] ?? 0);
            }
            continue; // receivable never falls back to the full Assets list
        }
        $chosen = $ch[$role] ?? [];
        if ($chosen === [] && DT_DROPDOWN_FALLBACK) {
            continue;
        }
        $res['lists'][$role] = dt_dropdown_pick($res['lists'][$role] ?? [], $chosen, $keep);
        $ids = array_column($res['lists'][$role], 'accountid');
        if (!in_array((int)($res['defaults'][$role] ?? 0), $ids, true)) {
            $res['defaults'][$role] = (int)($ids[0] ?? 0);
        }
    }

    return $res;
}

/** Old version (all accounts of the role), used as the base of the new one above. */
function dt_lookup_journal_accounts_v2_base(PDO $pdo): array
{
    $typeKeys = ['Assets' => 'assets', 'Liability' => 'liability', 'Expense' => 'expense'];
    $lists    = ['assets' => [], 'liability' => [], 'expense' => [], 'inventory' => [], 'receivable' => [], 'payable' => [], 'revenue' => [], 'cogs' => [], 'equity' => []];
    $rows     = dt_q(
        $pdo,
        "SELECT a.accountid, a.code, a.accountname, a.accounttype, a.accountrole,
                (SELECT COUNT(*) FROM accounts c WHERE c.parentaccountid = a.accountid) AS kids
           FROM accounts a WHERE a.status = 'ON' AND a.accounttype IN ('Assets', 'Liability', 'Revenue', 'Expense')"
    )->fetchAll();
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));
    foreach ($rows as $r) {
        $item = ['accountid' => (int)$r['accountid'], 'code' => (string)$r['code'], 'accountname' => (string)$r['accountname']];
        $type = (string)$r['accounttype'];
        if (isset($typeKeys[$type])) {
            $lists[$typeKeys[$type]][] = $item;
        }
        if ((int)$r['kids'] > 0) {
            continue;
        }
        foreach (DT_ROLE_INFO as $key => $info) {
            if (in_array($type, $info['types'], true)) {
                $lists[$key][] = $item;
                if ((string)($r['accountrole'] ?? '') === $info['role']) {
                    $pref[$key] ??= (int)$r['accountid']; // role = default only
                }
            }
        }
    }
    $defaults = [];
    foreach (DT_ROLE_INFO as $role => $info) {
        $defaults[$role] = $pref[$role] ?? (int)($lists[$role][0]['accountid'] ?? 0);
    }

    return ['lists' => $lists, 'defaults' => $defaults];
}

/**
 * Opening stock entry: Dr Inventory / Cr Opening Revenue for quantity x unit cost.
 * Add: both accounts and the date are required when the value is above 0.
 * Edit: an existing entry is replaced from the stored opening quantity and cost (changing the current quantity does not change it).
 */
function dt_sync_opening_journal_v2(PDO $pdo, array $d, int $productId, bool $edit): void
{
    $s = BF_PRODUCTS;
    if ($edit) {
        $row = dt_q($pdo, "SELECT openingdate, openingqty, openingcost FROM `{$s['table']}` WHERE `{$s['id']}` = :id", ['id' => $productId])->fetch();
        if (!is_array($row) || $row['openingdate'] === null) {
            return;
        }
        $qty   = (int)$row['openingqty'];
        $cost  = (string)$row['openingcost'];
        $value = $qty * dt_decimal_to_minor($cost, 2);
        $date  = (string)$row['openingdate'];
        if ($d['opendate'] !== '') {
            $date = dt_parse_required_date($d['opendate'], 'Opening date must be a valid date.', 'openingdate');
        }
    } else {
        if ($d['value'] <= 0) {
            return;
        }
        $qty   = (int)$d['stock'];
        $cost  = (string)$d['unitcost'];
        $value = $d['value'];
        $date  = dt_parse_required_date($d['opendate'], 'Opening date must be a valid date.', 'openingdate');
    }
    if ($value <= 0) {
        return;
    }

    $inv = dt_pick_account($pdo, $d['invacc'], 'inventory', true, 'Inventory (debit) account', 'inventoryaccountid');
    $eq  = dt_pick_account($pdo, $d['eqacc'], 'equity', true, 'Opening Balance / Revenue (credit) account', 'equityaccountid');

    if ($edit) {
        dt_journal_delete($pdo, DT_JOURNAL_OPENING, $productId);
    }
    dt_journal_post($pdo, DT_JOURNAL_OPENING, $productId, $date, 'Opening stock: ' . $d['name'], [
        ['account' => $inv, 'debit' => $value, 'credit' => 0, 'skip' => 0],
        ['account' => $eq, 'debit' => 0, 'credit' => $value, 'skip' => 0],
    ]);
    dt_q(
        $pdo,
        "UPDATE `{$s['table']}` SET openingdate = :d, openingqty = :q, openingcost = :c WHERE `{$s['id']}` = :id",
        ['d' => $date, 'q' => $qty, 'c' => $cost, 'id' => $productId]
    );
}

/* ---------- Parties, receipts, purchase journal lines ---------- */

function dt_none_supplier_id(PDO $pdo): int
{
    $find = static function (bool $lock) use ($pdo): int {
        $id = dt_q($pdo, 'SELECT supplierid FROM suppliers WHERE LOWER(name) = LOWER(:n) ORDER BY supplierid ASC LIMIT 1' . ($lock ? ' FOR UPDATE' : ''), ['n' => BF_NO_SUPPLIER_NAME])->fetchColumn();

        return $id === false ? 0 : (int)$id;
    };
    $id = $find(false);
    if ($id > 0) {
        return $id;
    }
    $key = 'bf_none_supplier';
    if ((int)dt_q($pdo, 'SELECT GET_LOCK(:k, 10)', ['k' => $key])->fetchColumn() !== 1) {
        throw new DtFail('Cannot prepare the None supplier. Please try again.');
    }
    register_shutdown_function(static function () use ($pdo, $key): void {
        try {
            dt_q($pdo, 'SELECT RELEASE_LOCK(:k)', ['k' => $key])->fetchColumn();
        } catch (Throwable $e) {
            dt_log_error('[products none supplier] release lock failed: ' . dt_describe_throwable($e));
        }
    });
    $id = $find(true);
    if ($id === 0) {
        dt_q($pdo, 'INSERT INTO suppliers (name, contact, address) VALUES (:n, NULL, NULL)', ['n' => BF_NO_SUPPLIER_NAME]);
        $id = (int)$pdo->lastInsertId();
    }

    return $id;
}

function dt_walkin_customer_id(PDO $pdo): int
{
    $find = static function (bool $lock) use ($pdo): int {
        $id = dt_q($pdo, 'SELECT customerid FROM customers WHERE LOWER(name) = LOWER(:n) ORDER BY customerid ASC LIMIT 1' . ($lock ? ' FOR UPDATE' : ''), ['n' => BF_WALKIN_NAME])->fetchColumn();

        return $id === false ? 0 : (int)$id;
    };
    $id = $find(false);
    if ($id > 0) {
        return $id;
    }
    $key = 'bf_walkin_customer';
    if ((int)dt_q($pdo, 'SELECT GET_LOCK(:k, 10)', ['k' => $key])->fetchColumn() !== 1) {
        throw new DtFail('Cannot prepare the Walk-in customer. Please try again.');
    }
    register_shutdown_function(static function () use ($pdo, $key): void {
        try {
            dt_q($pdo, 'SELECT RELEASE_LOCK(:k)', ['k' => $key])->fetchColumn();
        } catch (Throwable $e) {
            dt_log_error('[products walkin] release lock failed: ' . dt_describe_throwable($e));
        }
    });
    $id = $find(true);
    if ($id === 0) {
        dt_q($pdo, 'INSERT INTO customers (name, companycontact, address) VALUES (:n, NULL, NULL)', ['n' => BF_WALKIN_NAME]);
        $id = (int)$pdo->lastInsertId();
    }

    return $id;
}

/** Note of a sale: "Walk-in: NAME - note" (prefix only for a walk-in with a name). */
function dt_compose_note(bool $walkin, string $walkinName, string $note): ?string
{
    $parts = [];
    if ($walkin && $walkinName !== '') {
        $parts[] = BF_WALKIN_NAME . ': ' . $walkinName;
    }
    if ($note !== '') {
        $parts[] = $note;
    }
    $out = implode(' - ', $parts);
    if (mb_strlen($out) > DT_MAX_NOTE) {
        throw new DtFail('Note is too long (maximum ' . DT_MAX_NOTE . ' characters, including the walk-in name).', false, 'note');
    }

    return $out === '' ? null : $out;
}

/** Create, update or remove the automatic receipt row of an invoice. */
function dt_sync_receipt(PDO $pdo, int $invoiceId, int $customerId, int $accountId, int $paidMinor, string $date): void
{
    $s = BF_RECEIPTS;
    try {
        $count = (int)dt_q($pdo, "SELECT COUNT(*) FROM `{$s['table']}` WHERE `{$s['invoiceid']}` = :p AND `{$s['note']}` = :m", ['p' => $invoiceId, 'm' => BF_RECEIPT_NOTE])->fetchColumn();
        if ($paidMinor <= 0) {
            if ($count > 0) {
                dt_q($pdo, "DELETE FROM `{$s['table']}` WHERE `{$s['invoiceid']}` = :p AND `{$s['note']}` = :m", ['p' => $invoiceId, 'm' => BF_RECEIPT_NOTE]);
            }

            return;
        }
        $amount = dt_minor_to_decimal($paidMinor, 2);
        if ($count > 0) {
            dt_q(
                $pdo,
                "UPDATE `{$s['table']}` SET `{$s['customerid']}` = :c, `{$s['accountid']}` = :a, `{$s['amount']}` = :amt, `{$s['date']}` = :d WHERE `{$s['invoiceid']}` = :p AND `{$s['note']}` = :m",
                ['c' => $customerId, 'a' => $accountId, 'amt' => $amount, 'd' => $date, 'p' => $invoiceId, 'm' => BF_RECEIPT_NOTE]
            );

            return;
        }
        dt_q(
            $pdo,
            "INSERT INTO `{$s['table']}` (`{$s['customerid']}`, `{$s['invoiceid']}`, `{$s['accountid']}`, `{$s['amount']}`, `{$s['date']}`, `{$s['note']}`) VALUES (:c, :p, :a, :amt, :d, :m)",
            ['c' => $customerId, 'p' => $invoiceId, 'a' => $accountId, 'amt' => $amount, 'd' => $date, 'm' => BF_RECEIPT_NOTE]
        );
    } catch (PDOException $e) {
        if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
            dt_log_error('[products receipt] skipped: ' . dt_describe_throwable($e));

            return;
        }
        throw $e;
    }
}

/** Purchase journal: Dr inventory per line; Cr paying account (paid, skip=1); Cr payable (balance due). */
function dt_journal_purchase_lines_v2(array $lines, int $paid, int $payAccountId, int $payableAccountId): array
{
    $total   = 0;
    $byDebit = [];
    foreach ($lines as $l) {
        $total += (int)$l['purchasecost'];
        $byDebit[(int)$l['debit']] = ($byDebit[(int)$l['debit']] ?? 0) + (int)$l['purchasecost'];
    }
    $due = $total - $paid;
    if ($due < 0) {
        throw new DtFail('Paid amount cannot be more than the purchase cost.', false, 'paidamount');
    }
    $out = [];
    ksort($byDebit);
    foreach ($byDebit as $acc => $amount) {
        if ($amount > 0) {
            $out[] = ['account' => $acc, 'debit' => $amount, 'credit' => 0, 'skip' => 0];
        }
    }
    if ($paid > 0) {
        $out[] = ['account' => $payAccountId, 'debit' => 0, 'credit' => $paid, 'skip' => 1];
    }
    if ($due > 0) {
        $out[] = ['account' => $payableAccountId, 'debit' => 0, 'credit' => $due, 'skip' => 0];
    }

    return $out;
}

/** Purchase lines (JSON in $_POST['lines']): productid, quantity (purchase units, 4 dec), purchasecost, priceeach, debitaccountid. */
function dt_read_purchase_lines_v2(bool $calcOnly): array
{
    $decoded = json_decode((string)($_POST['lines'] ?? ''), true);
    if (!is_array($decoded) || $decoded === []) {
        throw new DtFail('Add at least one line.', false, 'lines');
    }
    if (count($decoded) > DT_MAX_LINES) {
        throw new DtFail('A purchase can have at most ' . DT_MAX_LINES . ' lines.', false, 'lines');
    }
    $lines = [];
    $total = 0;
    foreach (array_values($decoded) as $k => $raw) {
        $n = $k + 1;
        if (!is_array($raw)) {
            throw new DtFail('Line ' . $n . ' is not valid.', false, 'lines');
        }
        $pid = 0;
        if (!$calcOnly) {
            $pid = max(0, (int)($raw['productid'] ?? 0));
            if ($pid <= 0) {
                throw new DtFail('Line ' . $n . ': select a product.', false, 'lines:' . $n . ':product');
            }
        }
        $qty4 = dt_parse_decimal(trim((string)($raw['quantity'] ?? '')), DT_QTY_INT_DIGITS, DT_QTY_SCALE, true, 'Line ' . $n . ': quantity must be greater than 0, with up to 4 decimals.', 'lines:' . $n . ':quantity');

        /* Unit Cost is typed (cost of ONE purchase unit). Total Cost = Quantity x Unit Cost, calculated ONLY here (integer minor units, no float, half up). */
        $each = dt_parse_decimal(trim((string)($raw['costeach'] ?? '')), DT_PRICE_INT_DIGITS, DT_PRICE_SCALE, false, 'Line ' . $n . ': unit cost must be 0 or more, with up to 2 decimals.', 'lines:' . $n . ':costeach');
        if ($each > 0 && $qty4 > intdiv(PHP_INT_MAX - 5000, $each)) {
            throw new DtFail('Line ' . $n . ': the total cost is too large.', false, 'lines:' . $n . ':quantity');
        }
        $cost = intdiv($qty4 * $each + 5000, 10000); // scale 4 x scale 2 = scale 6, back to scale 2
        if ($cost > DT_MAX_TOTAL_MINOR) {
            throw new DtFail('Line ' . $n . ': the total cost is too large.', false, 'lines:' . $n . ':quantity');
        }

        $price = 0;
        if (!$calcOnly) {
            $price = dt_parse_decimal(trim((string)($raw['priceeach'] ?? '')), DT_PRICE_INT_DIGITS, DT_PRICE_SCALE, false, 'Line ' . $n . ': unit price must be 0 or more, with up to 2 decimals.', 'lines:' . $n . ':priceeach');
        }
        $total += $cost;
        if ($total > DT_MAX_TOTAL_MINOR) {
            throw new DtFail('The purchase total is too large.', false, 'lines');
        }
        $lines[] = [
            'productid' => $pid, 'qty4' => $qty4, 'purchasecost' => $cost, 'costeach' => $each, 'priceeach' => $price,
            'debit' => max(0, (int)($raw['debitaccountid'] ?? 0)),
        ];
    }

    return $lines;
}

/** Old version (typed Purchase Cost, calculated Cost Each), never called. Delete it when you want. */
function dt_read_purchase_lines_v2_old(bool $calcOnly): array
{
    $decoded = json_decode((string)($_POST['lines'] ?? ''), true);
    if (!is_array($decoded) || $decoded === []) {
        throw new DtFail('Add at least one line.', false, 'lines');
    }
    if (count($decoded) > DT_MAX_LINES) {
        throw new DtFail('A purchase can have at most ' . DT_MAX_LINES . ' lines.', false, 'lines');
    }
    $lines = [];
    $total = 0;
    foreach (array_values($decoded) as $k => $raw) {
        $n = $k + 1;
        if (!is_array($raw)) {
            throw new DtFail('Line ' . $n . ' is not valid.', false, 'lines');
        }
        $pid = 0;
        if (!$calcOnly) {
            $pid = max(0, (int)($raw['productid'] ?? 0));
            if ($pid <= 0) {
                throw new DtFail('Line ' . $n . ': select a product.', false, 'lines:' . $n . ':product');
            }
        }
        $qty4 = dt_parse_decimal(trim((string)($raw['quantity'] ?? '')), DT_QTY_INT_DIGITS, DT_QTY_SCALE, true, 'Line ' . $n . ': quantity must be greater than 0, with up to 4 decimals.', 'lines:' . $n . ':quantity');
        $cost = dt_parse_decimal(trim((string)($raw['purchasecost'] ?? '')), DT_TOTAL_INT_DIGITS, 2, false, 'Line ' . $n . ': purchase cost must be 0 or more, with up to 2 decimals.', 'lines:' . $n . ':purchasecost');
        $each = dt_cost_per_unit($cost, $qty4);
        if ($each > DT_MAX_PRICE_MINOR) {
            throw new DtFail('Line ' . $n . ': cost each is too large (maximum 9,999,999.99). Check the purchase cost and the quantity.', false, 'lines:' . $n . ':purchasecost');
        }
        $price = 0;
        if (!$calcOnly) {
            $price = dt_parse_decimal(trim((string)($raw['priceeach'] ?? '')), DT_PRICE_INT_DIGITS, DT_PRICE_SCALE, false, 'Line ' . $n . ': unit price must be 0 or more, with up to 2 decimals.', 'lines:' . $n . ':priceeach');
        }
        $total += $cost;
        if ($total > DT_MAX_TOTAL_MINOR) {
            throw new DtFail('The purchase total is too large.', false, 'lines');
        }
        $lines[] = [
            'productid' => $pid, 'qty4' => $qty4, 'purchasecost' => $cost, 'costeach' => $each, 'priceeach' => $price,
            'debit' => max(0, (int)($raw['debitaccountid'] ?? 0)),
        ];
    }

    return $lines;
}

/** Purchase header + lines + paid + accounts (payableaccountid, debit per line). */
function dt_read_purchase_input_v2(): array
{
    $rawSupplier = trim((string)($_POST['supplierid'] ?? ''));
    $none        = strtolower($rawSupplier) === 'none';
    $supplierId  = $none ? 0 : max(0, (int)$rawSupplier);
    $date        = dt_parse_required_date(trim((string)($_POST['purchasedate'] ?? '')), 'Purchase date must be a valid date.', 'purchasedate');
    $reference   = trim((string)($_POST['reference'] ?? ''));
    $note        = trim((string)($_POST['note'] ?? ''));
    $rawPaid     = trim((string)($_POST['paidamount'] ?? ''));
    $accountId   = max(0, (int)($_POST['paidfromaccountid'] ?? 0));

    if (!$none && $supplierId <= 0) {
        throw new DtFail('Supplier is required.', false, 'supplierid');
    }
    if (mb_strlen($reference) > DT_MAX_REFERENCE) {
        throw new DtFail('Reference is too long (maximum ' . DT_MAX_REFERENCE . ' characters).', false, 'reference');
    }
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('Note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }
    $lines = dt_read_purchase_lines_v2(false);
    $total = 0;
    foreach ($lines as $l) {
        $total += $l['purchasecost'];
    }
    $paid = dt_parse_decimal($rawPaid === '' ? '0' : $rawPaid, DT_TOTAL_INT_DIGITS, 2, false, 'Paid amount must be 0 or more, with up to 2 decimals.', 'paidamount');
    if ($paid > $total) {
        throw new DtFail('Paid amount cannot be more than the purchase cost.', false, 'paidamount');
    }
    if ($none && $paid !== $total) {
        throw new DtFail('A purchase without a supplier must be paid in full.', false, 'paidamount');
    }
    if ($paid > 0 && $accountId <= 0) {
        throw new DtFail('Select the account the payment came from.', false, 'paidfromaccountid');
    }

    return [
        'supplierid' => $supplierId, 'nosupplier' => $none, 'date' => $date,
        'reference' => $reference === '' ? null : $reference, 'note' => $note === '' ? null : $note,
        'lines' => $lines, 'total' => $total, 'paid' => $paid, 'accountid' => $paid > 0 ? $accountId : 0,
        'payable' => max(0, (int)($_POST['payableaccountid'] ?? 0)),
    ];
}

/** Server validation of the purchase accounts. Returns the payable account id (0 when paid in full and none chosen). */
function dt_purchase_check_accounts_v2(PDO $pdo, array $d): int
{
    foreach ($d['lines'] as $k => $l) {
        dt_pick_account($pdo, (int)$l['debit'], 'inventory', true, 'Line ' . ($k + 1) . ': inventory (debit) account', 'lines:' . ($k + 1) . ':debit');
    }

    return dt_pick_account($pdo, (int)$d['payable'], 'payable', ($d['total'] - $d['paid']) > 0, 'Accounts Payable (credit) account', 'payableaccountid');
}

/* ---------- Purchase rules (copied from pages/purchases.php) ---------- */

/**
 * Read and validate the posted purchase fields (used by purchasesave, before the transaction).
 * Totals are never trusted from the browser: the line total and the purchase total are computed here in minor units
 * with the same rounding as pages/purchases.php (quantity scale 4 x price scale 2, half up to 2 decimals).
 *
 * @return array{supplierid:int,date:string,reference:?string,note:?string,productid:int,qty:int,price:int,total:int,paid:int,accountid:int} Clean fields (qty scale 4, price, total and paid scale 2).
 *
 * @throws DtFail On invalid input.
 */
function dt_read_purchase_input(): array
{
    $supplierId = max(0, (int)($_POST['supplierid'] ?? 0));
    $rawDate    = trim((string)($_POST['purchasedate'] ?? ''));
    $reference  = trim((string)($_POST['reference'] ?? ''));
    $note       = trim((string)($_POST['note'] ?? ''));
    $productId  = max(0, (int)($_POST['productid'] ?? 0));
    $rawQty     = trim((string)($_POST['quantity'] ?? ''));
    $rawPrice   = trim((string)($_POST['unitprice'] ?? ''));
    $rawPaid    = trim((string)($_POST['paidamount'] ?? ''));
    $accountId  = max(0, (int)($_POST['paidfromaccountid'] ?? 0));

    if ($supplierId <= 0) {
        throw new DtFail('Supplier is required.', false, 'supplierid');
    }
    $date = dt_parse_required_date($rawDate, 'Purchase date must be a valid date.', 'purchasedate');
    if (mb_strlen($reference) > DT_MAX_REFERENCE) {
        throw new DtFail('Reference is too long (maximum ' . DT_MAX_REFERENCE . ' characters).', false, 'reference');
    }
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('Note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }
    if ($productId <= 0) {
        throw new DtFail('Select a product.', false, 'productid');
    }

    $qty   = dt_parse_decimal($rawQty, DT_QTY_INT_DIGITS, DT_QTY_SCALE, true, 'Quantity must be greater than 0, with up to 4 decimals.', 'quantity');
    $price = dt_parse_decimal($rawPrice, DT_PRICE_INT_DIGITS, DT_PRICE_SCALE, false, 'Price must be 0 or more, with up to 2 decimals.', 'unitprice');

    /* quantity (scale 4) x price (scale 2) gives scale 6: divide by 10^4 with half-up rounding. Guard the integer range first. */
    if ($price > 0 && $qty > intdiv(PHP_INT_MAX - 5000, $price)) {
        throw new DtFail('The purchase total is too large.', false, 'quantity');
    }
    $total = intdiv($qty * $price + 5000, 10000);
    if ($total > DT_MAX_TOTAL_MINOR) {
        throw new DtFail('The purchase total is too large.', false, 'quantity');
    }

    $paid = dt_parse_decimal(
        $rawPaid === '' ? '0' : $rawPaid,
        DT_TOTAL_INT_DIGITS,
        2,
        false,
        'Paid amount must be 0 or more, with up to 2 decimals.',
        'paidamount'
    );
    if ($paid > $total) {
        throw new DtFail('Paid amount cannot be more than the total.', false, 'paidamount');
    }
    if ($paid > 0 && $accountId <= 0) {
        throw new DtFail('Select the account the payment came from.', false, 'paidfromaccountid');
    }

    return [
        'supplierid' => $supplierId,
        'date'       => $date,
        'reference'  => $reference === '' ? null : $reference,
        'note'       => $note === '' ? null : $note,
        'productid'  => $productId,
        'qty'        => $qty,
        'price'      => $price,
        'total'      => $total,
        'paid'       => $paid,
        'accountid'  => $paid > 0 ? $accountId : 0,
    ];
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
 * Balance of the accounts in signed minor units (scale 2), with the same formula as pages/chartofaccounts.php:
 * receipts - payments + transfers in - transfers out - expenses paid from the account (see DT_BALANCE_SOURCES).
 * A missing table or column (SQLSTATE 42S02 / 42S22) is logged and skipped: its amounts count as 0.
 * Any other database error is rethrown.
 *
 * @param PDO      $pdo  Connection.
 * @param int|null $only Account id to compute, or null for every account that has movements.
 *
 * @return array<int,int> Balance per account id (an account without movements is absent: 0).
 *
 * @throws PDOException On a database error other than a missing table or column.
 */
function dt_account_balances(PDO $pdo, ?int $only = null): array
{
    $balances = [];
    foreach (DT_BALANCE_SOURCES as [$table, $column, $sign]) {
        $sql    = "SELECT `{$column}` AS accountid, SUM(amount) AS total FROM `{$table}` WHERE `{$column}` IS NOT NULL"
            . ($only !== null ? " AND `{$column}` = :id" : '') . " GROUP BY `{$column}`";
        $params = $only !== null ? ['id' => $only] : [];
        try {
            $rows = dt_q($pdo, $sql, $params)->fetchAll();
        } catch (PDOException $e) {
            if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
                dt_log_error('[products balances] skipped ' . $table . '.' . $column . ': ' . dt_describe_throwable($e));
                continue;
            }
            throw $e;
        }
        foreach ($rows as $r) {
            $id            = (int)$r['accountid'];
            $balances[$id] = ($balances[$id] ?? 0) + $sign * dt_sum_to_minor((string)($r['total'] ?? '0'));
        }
    }

    return $balances;
}

/**
 * Create, update or remove the automatic payment row of a purchase (see BF_PAYMENTS).
 * A missing table or column (SQLSTATE 42S02 / 42S22) is logged and skipped; any other database error is rethrown.
 *
 * @param PDO    $pdo        Connection.
 * @param int    $purchaseId Purchase id.
 * @param int    $supplierId Supplier id.
 * @param int    $accountId  Account the money came from.
 * @param int    $paidMinor  Paid amount in minor units (0 removes the row).
 * @param string $date       Payment date (the purchase date).
 *
 * @return void
 *
 * @throws PDOException On a database error other than a missing table or column.
 */
function dt_sync_payment(PDO $pdo, int $purchaseId, int $supplierId, int $accountId, int $paidMinor, string $date): void
{
    $s = BF_PAYMENTS;
    try {
        $count = (int)dt_q(
            $pdo,
            "SELECT COUNT(*) FROM `{$s['table']}` WHERE `{$s['purchaseid']}` = :p AND `{$s['note']}` = :m",
            ['p' => $purchaseId, 'm' => BF_PAYMENT_NOTE]
        )->fetchColumn();

        if ($paidMinor <= 0) {
            if ($count > 0) {
                dt_q($pdo, "DELETE FROM `{$s['table']}` WHERE `{$s['purchaseid']}` = :p AND `{$s['note']}` = :m", ['p' => $purchaseId, 'm' => BF_PAYMENT_NOTE]);
            }

            return;
        }

        $amount = dt_minor_to_decimal($paidMinor, 2);
        if ($count > 0) {
            dt_q(
                $pdo,
                "UPDATE `{$s['table']}` SET `{$s['supplierid']}` = :s, `{$s['accountid']}` = :a, `{$s['amount']}` = :amt, `{$s['date']}` = :d
                  WHERE `{$s['purchaseid']}` = :p AND `{$s['note']}` = :m",
                ['s' => $supplierId, 'a' => $accountId, 'amt' => $amount, 'd' => $date, 'p' => $purchaseId, 'm' => BF_PAYMENT_NOTE]
            );

            return;
        }
        dt_q(
            $pdo,
            "INSERT INTO `{$s['table']}` (`{$s['supplierid']}`, `{$s['purchaseid']}`, `{$s['accountid']}`, `{$s['amount']}`, `{$s['date']}`, `{$s['note']}`)
             VALUES (:s, :p, :a, :amt, :d, :m)",
            ['s' => $supplierId, 'p' => $purchaseId, 'a' => $accountId, 'amt' => $amount, 'd' => $date, 'm' => BF_PAYMENT_NOTE]
        );
    } catch (PDOException $e) {
        if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
            dt_log_error('[products payment] skipped ' . $s['table'] . ': ' . dt_describe_throwable($e));

            return;
        }
        throw $e;
    }
}

/**
 * Write a purchase activity row (call before commit). The user id is not stored: userid is NULL.
 *
 * @param PDO    $pdo    Connection.
 * @param string $action Add | Update | Delete.
 * @param string $text   Description.
 *
 * @return void
 */
function dt_log_purchase(PDO $pdo, string $action, string $text): void
{
    dt_q(
        $pdo,
        'INSERT INTO activitylogs (userid, action, description, activitydate) VALUES (NULL, :a, :d, NOW())',
        ['a' => $action, 'd' => mb_substr($text, 0, 255)]
    );
}

/* ================================================================
 * 4. AJAX ACTIONS (one small function per action)
 * ============================================================== */

/**
  * Old list action, never called (the dispatcher uses dt_act_list_v2).
 */

/**
 * List all products ordered by name (money as decimal text, no float).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 */
function dt_act_list_v2(PDO $pdo): array
{
    $s    = BF_PRODUCTS;
    $rows = dt_q(
        $pdo,
        "SELECT `{$s['id']}` AS productid, `{$s['name']}` AS productname, `{$s['purchase']}` AS purchaseunit, `{$s['sales']}` AS salesunit,
                `{$s['ratio']}` AS unitratio, `{$s['stock']}` AS quantity, `{$s['cost']}` AS unitcost, `{$s['price']}` AS unitprice, `{$s['expire']}` AS expiredate
           FROM `{$s['table']}` ORDER BY `{$s['name']}` ASC"
    )->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $expire = $r['expiredate'] ?? null;
        $out[]  = [
            'productid'    => (int)$r['productid'],
            'productname'  => (string)$r['productname'],
            'purchaseunit' => (string)$r['purchaseunit'],
            'salesunit'    => (string)$r['salesunit'],
            'unitratio'    => dt_trim_qty((string)$r['unitratio']),
            'quantity'     => (int)$r['quantity'],
            'unitcost'     => dt_signed_decimal(dt_sum_to_minor((string)$r['unitcost'])),
            'unitprice'    => dt_signed_decimal(dt_sum_to_minor((string)$r['unitprice'])),
            'expiredate'   => ($expire === null || $expire === '') ? '' : substr((string)$expire, 0, 10),
        ];
    }

    return ['success' => true, 'data' => $out];
}

/** Account lists and defaults for the Add / Edit product modal (opening stock accounts). */
function dt_act_productlookups_v2(PDO $pdo): array
{
    return ['success' => true, 'data' => ['jaccounts' => dt_lookup_journal_accounts($pdo)]];
}

/** Opening entry of a product for the Edit modal: exists, accounts, date, opening quantity and cost. */
function dt_act_openingget_v2(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['productid'] ?? 0));
    $out = ['has' => false, 'inv' => 0, 'eq' => 0, 'date' => '', 'qty' => 0, 'cost' => '0.00'];
    $p   = dt_q($pdo, 'SELECT openingdate, openingqty, openingcost FROM products WHERE productid = :id', ['id' => $id])->fetch();
    if (is_array($p) && $p['openingdate'] !== null) {
        $out['date'] = (string)$p['openingdate'];
        $out['qty']  = (int)$p['openingqty'];
        $out['cost'] = dt_signed_decimal(dt_sum_to_minor((string)$p['openingcost']));
    }
    foreach (dt_q(
        $pdo,
        'SELECT l.accountid, l.debit FROM journallines l INNER JOIN journalentries e ON e.journalentryid = l.journalentryid WHERE e.sourcetype = :t AND e.sourceid = :s',
        ['t' => DT_JOURNAL_OPENING, 's' => $id]
    )->fetchAll() as $r) {
        $out['has'] = true;
        if (dt_sum_to_minor((string)$r['debit']) > 0) {
            $out['inv'] = (int)$r['accountid'];
        } else {
            $out['eq'] = (int)$r['accountid'];
        }
    }

    return ['success' => true, 'data' => $out];
}

/** Add (id = 0) or edit a product (one transaction), with the opening stock journal entry. */
function dt_act_save_v2(PDO $pdo): array
{
    $d = dt_read_product_input_v2();
    $s = BF_PRODUCTS;

    return dt_transaction(static function (PDO $pdo) use ($d, $s): array {
        $params = ['n' => $d['name'], 'pu' => $d['purchaseunit'], 'su' => $d['salesunit'], 'r' => $d['ratio'], 'q' => $d['stock'], 'c' => $d['unitcost'], 'p' => $d['unitprice'], 'e' => $d['expire']];
        if ($d['id'] > 0) {
            dt_lock_product_v2($pdo, $d['id']);
            dt_assert_unique_name_v2($pdo, $d['name'], $d['id']);
            dt_q(
                $pdo,
                "UPDATE `{$s['table']}` SET `{$s['name']}` = :n, `{$s['purchase']}` = :pu, `{$s['sales']}` = :su, `{$s['ratio']}` = :r, `{$s['stock']}` = :q,
                        `{$s['cost']}` = :c, `{$s['price']}` = :p, `{$s['expire']}` = :e WHERE `{$s['id']}` = :id",
                $params + ['id' => $d['id']]
            );
            dt_sync_opening_journal_v2($pdo, $d, $d['id'], true);
            dt_log_product($pdo, 'Update', 'Product updated: ' . $d['name']);

            return ['success' => true, 'message' => 'Product updated successfully.'];
        }
        dt_assert_unique_name_v2($pdo, $d['name'], 0);
        dt_q(
            $pdo,
            "INSERT INTO `{$s['table']}` (`{$s['name']}`, `{$s['purchase']}`, `{$s['sales']}`, `{$s['ratio']}`, `{$s['stock']}`, `{$s['cost']}`, `{$s['price']}`, `{$s['expire']}`)
             VALUES (:n, :pu, :su, :r, :q, :c, :p, :e)",
            $params
        );
        dt_sync_opening_journal_v2($pdo, $d, (int)$pdo->lastInsertId(), false);
        dt_log_product($pdo, 'Add', 'Product added: ' . $d['name']);

        return ['success' => true, 'message' => 'Product added successfully.'];
    });
}

/** Delete a product unless used or stock is not zero; its opening journal entry goes with it. */
function dt_act_delete_v2(PDO $pdo): array
{
    $id = max(0, (int)($_POST['productid'] ?? 0));
    $s  = BF_PRODUCTS;

    return dt_transaction(static function (PDO $pdo) use ($id, $s): array {
        $row  = dt_lock_product_v2($pdo, $id);
        $used = dt_count_references_v2($pdo, $id);
        if ($used) {
            throw new DtFail('Cannot delete "' . $row['name'] . '": the product has ' . implode(', ', $used) . '.', true);
        }
        if ((int)$row['stock'] > 0) {
            throw new DtFail('Cannot delete: quantity on hand is not zero.', true);
        }
        dt_q($pdo, "DELETE FROM `{$s['table']}` WHERE `{$s['id']}` = :id", ['id' => $id]);
        dt_journal_delete($pdo, DT_JOURNAL_OPENING, $id);
        dt_log_product($pdo, 'Delete', 'Product deleted: ' . $row['name']);

        return ['success' => true, 'message' => 'Product deleted successfully.'];
    });
}

/** Options for the purchase modal: suppliers (no None row), products, Assets leaf accounts with balance, journal accounts. */
/** Purchase modal options: same as before, but "Paid From" shows only the ticked "paidfrom" accounts. */
function dt_act_purchaselookups_v2(PDO $pdo): array
{
    $r         = dt_act_purchaselookups_v2_old($pdo); // every Assets account with its balance
    $r['data'] = dt_paylist_apply($pdo, $r['data']);

    return $r;
}

/** Old version (legacy "paidfrom" filter), never called. Delete it when you want. */
function dt_act_purchaselookups_v2_prev(PDO $pdo): array
{
    $r                      = dt_act_purchaselookups_v2_old($pdo);
    $r['data']['accounts'] = dt_dropdown_paidfrom($pdo, $r['data']['accounts']);

    return $r;
}

/** Old version (all Assets accounts), used as the base of the new one above. */
function dt_act_purchaselookups_v2_old(PDO $pdo): array
{
    $s         = BF_PRODUCTS;
    $suppliers = [];
    foreach (dt_q($pdo, 'SELECT supplierid, name FROM suppliers WHERE LOWER(name) <> LOWER(:n) ORDER BY name ASC', ['n' => BF_NO_SUPPLIER_NAME])->fetchAll() as $row) {
        $suppliers[] = ['supplierid' => (int)$row['supplierid'], 'name' => (string)$row['name']];
    }
    $products = [];
    foreach (dt_q(
        $pdo,
        "SELECT `{$s['id']}` AS productid, `{$s['name']}` AS name, `{$s['purchase']}` AS purchaseunit, `{$s['sales']}` AS salesunit, `{$s['ratio']}` AS unitratio,
                `{$s['stock']}` AS quantity, `{$s['cost']}` AS unitcost, `{$s['price']}` AS unitprice
           FROM `{$s['table']}` ORDER BY `{$s['name']}` ASC"
    )->fetchAll() as $row) {
        $products[] = [
            'productid' => (int)$row['productid'], 'name' => (string)$row['name'], 'purchaseunit' => (string)$row['purchaseunit'],
            'salesunit' => (string)$row['salesunit'], 'unitratio' => dt_trim_qty((string)$row['unitratio']), 'quantity' => (int)$row['quantity'],
            'unitcost' => dt_signed_decimal(dt_sum_to_minor((string)$row['unitcost'])), 'unitprice' => dt_signed_decimal(dt_sum_to_minor((string)$row['unitprice'])),
        ];
    }
    $rows = dt_q($pdo, "SELECT accountid, code, accountname FROM accounts WHERE accounttype = 'Assets' AND status = 'ON' AND parentaccountid IS NOT NULL")->fetchAll();
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));
    $balances = dt_account_balances_v2($pdo);
    $accounts = [];
    foreach ($rows as $row) {
        $accounts[] = [
            'accountid' => (int)$row['accountid'], 'code' => (string)$row['code'], 'accountname' => (string)$row['accountname'],
            'balance' => dt_signed_decimal($balances[(int)$row['accountid']] ?? 0),
        ];
    }

    return ['success' => true, 'data' => ['suppliers' => $suppliers, 'products' => $products, 'accounts' => $accounts, 'jaccounts' => dt_lookup_journal_accounts($pdo)]];
}

/** Read-only calculation for the purchase form: Cost Each per line, totals, balance due. All from the server. */
function dt_act_purchasecalc_v2(PDO $pdo): array
{
    $rawPaid  = trim((string)($_POST['paidamount'] ?? ''));
    $complete = (string)($_POST['complete'] ?? '') === '1';
    $lines    = dt_read_purchase_lines_v2(true);
    $total    = 0;
    $each     = [];
    foreach ($lines as $l) {
        $total += $l['purchasecost'];
        $each[] = dt_minor_to_decimal($l['purchasecost'], 2); // Total Cost of the line (Quantity x Unit Cost)
    }
    $paid = dt_parse_decimal($rawPaid === '' ? '0' : $rawPaid, DT_TOTAL_INT_DIGITS, 2, false, 'Paid amount must be 0 or more, with up to 2 decimals.', 'paidamount');
    if ($complete && $paid > $total) {
        throw new DtFail('Paid amount cannot be more than the purchase cost.', false, 'paidamount');
    }

    return ['success' => true, 'data' => [
        'lines' => $each, 'purchasecost' => dt_minor_to_decimal($total, 2), 'paid' => dt_minor_to_decimal($paid, 2),
        'balance' => dt_minor_to_decimal(max(0, $total - $paid), 2),
    ]];
}

/**
 * Save a product purchase (one transaction): header, lines, stock (+ quantity x UnitRatio), weighted average unit cost,
 * unit price, payment row, journal (Dr inventory / Cr paying account skip=1 / Cr payable).
 */
function dt_act_purchasesave_v2(PDO $pdo): array
{
    $d = dt_read_purchase_input_v2();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        $p = BF_PURCHASES;
        $i = BF_PURCHASEITEMS;
        $s = BF_PRODUCTS;

        if ($d['nosupplier']) {
            $d['supplierid'] = dt_none_supplier_id($pdo);
        }
        $supplier = dt_q($pdo, 'SELECT name FROM suppliers WHERE supplierid = :id', ['id' => $d['supplierid']])->fetchColumn();
        if ($supplier === false) {
            throw new DtFail('The selected supplier does not exist.', false, 'supplierid');
        }
        $supplier = (string)$supplier;

        if ($d['paid'] > 0) {
            $type = dt_q($pdo, 'SELECT accounttype FROM accounts WHERE accountid = :id', ['id' => $d['accountid']])->fetchColumn();
            if ($type === false) {
                throw new DtFail('The selected account does not exist.', false, 'paidfromaccountid');
            }
            if ((string)$type !== 'Assets') {
                throw new DtFail('The paying account must be an Assets account.', false, 'paidfromaccountid');
            }
        }
        $payableId = dt_purchase_check_accounts_v2($pdo, $d);

        /* a. Lock products (ascending id), compute the sales units added per line, stock limit per product. */
        $first = [];
        foreach ($d['lines'] as $k => $l) {
            $first[$l['productid']] ??= $k + 1;
        }
        $products = dt_lock_product_set_v2($pdo, array_keys($first), $first);
        $added    = [];
        $units    = [];
        foreach ($d['lines'] as $k => $l) {
            $pid         = $l['productid'];
            $units[$k]   = dt_added_units($l['qty4'], dt_decimal_to_minor((string)$products[$pid]['ratio'], 4), 'lines:' . ($k + 1) . ':quantity');
            $added[$pid] = ($added[$pid] ?? 0) + $units[$k];
            if ((int)$products[$pid]['stock'] + $added[$pid] > DT_MAX_STOCK) {
                throw new DtFail('Cannot purchase: ' . $products[$pid]['name'] . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', false, 'lines:' . ($k + 1) . ':quantity');
            }
        }

        /* b. Balance rule: lock the paying account and check inside this transaction. */
        if ($d['paid'] > 0) {
            dt_lock_accounts($pdo, [$d['accountid']]);
            dt_assert_balance($pdo, $d['accountid'], $d['paid'], 'paidamount');
        }

        /* c. Header and lines. */
        dt_q(
            $pdo,
            "INSERT INTO `{$p['table']}` (`{$p['supplierid']}`, `{$p['date']}`, `{$p['reference']}`, `{$p['total']}`, `{$p['paid']}`, `{$p['account']}`, `payableaccountid`, `{$p['note']}`)
             VALUES (:sup, :dt, :ref, :tot, :pd, :acc, :pay, :nt)",
            [
                'sup' => $d['supplierid'], 'dt' => $d['date'], 'ref' => $d['reference'],
                'tot' => dt_minor_to_decimal($d['total'], 2), 'pd' => dt_minor_to_decimal($d['paid'], 2),
                'acc' => $d['paid'] > 0 ? $d['accountid'] : null, 'pay' => $payableId > 0 ? $payableId : null, 'nt' => $d['note'],
            ]
        );
        $purchaseId = (int)$pdo->lastInsertId();
        $ins        = $pdo->prepare(
            "INSERT INTO `{$i['table']}` (`{$i['purchaseid']}`, `{$i['itemtype']}`, `{$i['livestockid']}`, `{$i['productid']}`, `{$i['quantity']}`, `{$i['costeach']}`, `{$i['priceeach']}`, `{$i['purchasecost']}`, `{$i['stockadded']}`, `debitaccountid`)
             VALUES (:p, 'Product', NULL, :pr, :q, :u, :sp, :lt, :sa, :da)"
        );
        foreach ($d['lines'] as $k => $l) {
            $ins->execute([
                'p' => $purchaseId, 'pr' => $l['productid'], 'q' => dt_minor_to_decimal($l['qty4'], DT_QTY_SCALE),
                'u' => dt_minor_to_decimal($l['costeach'], 2), 'sp' => dt_minor_to_decimal($l['priceeach'], 2),
                'lt' => dt_minor_to_decimal($l['purchasecost'], 2), 'sa' => $units[$k], 'da' => $l['debit'],
            ]);
        }

        /* d. Stock, weighted average unit cost (server only) and unit price of the latest line (ascending id order). */
        $sumCost   = [];
        $lastPrice = [];
        foreach ($d['lines'] as $l) {
            $sumCost[$l['productid']]   = ($sumCost[$l['productid']] ?? 0) + $l['purchasecost'];
            $lastPrice[$l['productid']] = $l['priceeach'];
        }
        ksort($added);
        foreach ($added as $pid => $qty) {
            $avg = dt_weighted_cost((int)$products[$pid]['stock'], (string)$products[$pid]['cost'], $qty, $sumCost[$pid]);
            dt_q(
                $pdo,
                "UPDATE `{$s['table']}` SET `{$s['stock']}` = `{$s['stock']}` + :q, `{$s['cost']}` = :c, `{$s['price']}` = :p WHERE `{$s['id']}` = :id",
                ['q' => $qty, 'c' => dt_minor_to_decimal($avg, 2), 'p' => dt_minor_to_decimal($lastPrice[$pid], 2), 'id' => $pid]
            );
        }

        /* e. Automatic payment row. */
        if ($d['paid'] > 0) {
            dt_sync_payment($pdo, $purchaseId, $d['supplierid'], $d['accountid'], $d['paid'], $d['date']);
        }

        /* f. Double entry. */
        dt_journal_post($pdo, 'purchase', $purchaseId, $d['date'], 'Purchase #' . $purchaseId . ' ' . $supplier, dt_journal_purchase_lines_v2($d['lines'], $d['paid'], $d['accountid'], $payableId));

        dt_log_purchase($pdo, 'Add', 'Purchase added: #' . $purchaseId . ' ' . $supplier);

        return ['success' => true, 'message' => 'Purchase #' . $purchaseId . ' saved.', 'purchaseid' => $purchaseId];
    });
}

/**
 * Old docblock start (kept so the next old function keeps its comment).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 */
function dt_act_list(PDO $pdo): array
{
    $s    = BF_PRODUCTS;
    $rows = dt_q(
        $pdo,
        "SELECT `{$s['id']}` AS productid, `{$s['name']}` AS name, `{$s['unitcost']}` AS unitcost, `{$s['purchaseunit']}` AS purchaseunit, `{$s['salesunit']}` AS salesunit,
                `{$s['factor']}` AS conversionfactor, `{$s['wholesale']}` AS wholesaleprice, `{$s['retail']}` AS retailprice,
                `{$s['stock']}` AS currentstock, `{$s['expire']}` AS expiredate
           FROM `{$s['table']}` ORDER BY `{$s['name']}` ASC"
    )->fetchAll();

    $out = [];
    foreach ($rows as $r) {
        $expire = $r['expiredate'] ?? null;
        $out[] = [
            'productid'        => (int)$r['productid'],
            'name'             => (string)($r['name'] ?? ''),
            'unitcost'         => (float)($r['unitcost'] ?? 0),
            'purchaseunit'     => (string)($r['purchaseunit'] ?? ''),
            'salesunit'        => (string)($r['salesunit'] ?? ''),
            'conversionfactor' => (float)($r['conversionfactor'] ?? 0),
            'wholesaleprice'   => (float)($r['wholesaleprice'] ?? 0),
            'retailprice'      => (float)($r['retailprice'] ?? 0),
            'currentstock'     => (int)($r['currentstock'] ?? 0),
            'expiredate'       => ($expire === null || $expire === '') ? '' : substr((string)$expire, 0, 10),
        ];
    }

    return ['success' => true, 'data' => $out];
}

/**
 * Add (id = 0) or edit a product (one transaction).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On invalid input, a duplicate name or a missing row.
 */
function dt_act_save(PDO $pdo): array
{
    $d = dt_read_product_input();
    $s = BF_PRODUCTS;

    return dt_transaction(static function (PDO $pdo) use ($d, $s): array {
        $params = [
            'n'  => $d['name'],
            'uc' => $d['unitcost'],
            'pu' => $d['purchaseunit'],
            'su' => $d['salesunit'],
            'f'  => $d['factor'],
            'w'  => $d['wholesale'],
            'r'  => $d['retail'],
            'q'  => $d['stock'],
            'e'  => $d['expire'],
        ];

        if ($d['id'] > 0) {
            dt_lock_product($pdo, $d['id']);
            dt_assert_unique_name($pdo, $d['name'], $d['id']);
            dt_q(
                $pdo,
                "UPDATE `{$s['table']}` SET `{$s['name']}` = :n, `{$s['unitcost']}` = :uc, `{$s['purchaseunit']}` = :pu, `{$s['salesunit']}` = :su, `{$s['factor']}` = :f,
                        `{$s['wholesale']}` = :w, `{$s['retail']}` = :r, `{$s['stock']}` = :q, `{$s['expire']}` = :e
                  WHERE `{$s['id']}` = :id",
                $params + ['id' => $d['id']]
            );
            dt_log_product($pdo, 'Update', 'Product updated: ' . $d['name']);

            return ['success' => true, 'message' => 'Product updated successfully.'];
        }

        dt_assert_unique_name($pdo, $d['name'], 0);
        dt_q(
            $pdo,
            "INSERT INTO `{$s['table']}` (`{$s['name']}`, `{$s['unitcost']}`, `{$s['purchaseunit']}`, `{$s['salesunit']}`, `{$s['factor']}`, `{$s['wholesale']}`, `{$s['retail']}`, `{$s['stock']}`, `{$s['expire']}`)
             VALUES (:n, :uc, :pu, :su, :f, :w, :r, :q, :e)",
            $params
        );
        dt_log_product($pdo, 'Add', 'Product added: ' . $d['name']);

        return ['success' => true, 'message' => 'Product added successfully.'];
    });
}

/**
 * Delete a product unless other records use it or its stock is not zero (one transaction).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When not found, still used or the stock is not zero (blocked).
 */
function dt_act_delete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['productid'] ?? 0));
    $s  = BF_PRODUCTS;

    return dt_transaction(static function (PDO $pdo) use ($id, $s): array {
        $row = dt_lock_product($pdo, $id);

        $used = dt_count_references($pdo, $id);
        if ($used) {
            throw new DtFail('Cannot delete "' . $row['name'] . '": the product has ' . implode(', ', $used) . '.', true);
        }
        if ((int)$row['stock'] > 0) {
            throw new DtFail('Cannot delete: current stock is not zero.', true);
        }

        dt_q($pdo, "DELETE FROM `{$s['table']}` WHERE `{$s['id']}` = :id", ['id' => $id]);
        dt_log_product($pdo, 'Delete', 'Product deleted: ' . $row['name']);

        return ['success' => true, 'message' => 'Product deleted successfully.'];
    });
}

/**
 * Options for the purchase modal: suppliers, products (with units, factor, cost and stock) and the Assets sub-accounts
 * that can pay (with their balance). The suppliers table has no status column, so every supplier is listed.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 */
function dt_act_purchaselookups(PDO $pdo): array
{
    $r = BF_PRODUCTS;

    $suppliers = [];
    foreach (dt_q($pdo, 'SELECT supplierid, name FROM suppliers ORDER BY name ASC')->fetchAll() as $row) {
        $suppliers[] = ['supplierid' => (int)$row['supplierid'], 'name' => (string)$row['name']];
    }

    $products = [];
    foreach (dt_q(
        $pdo,
        "SELECT `{$r['id']}` AS productid, `{$r['name']}` AS name, `{$r['purchaseunit']}` AS purchaseunit, `{$r['salesunit']}` AS salesunit,
                `{$r['factor']}` AS conversionfactor, `{$r['unitcost']}` AS unitcost, `{$r['stock']}` AS currentstock
           FROM `{$r['table']}` ORDER BY `{$r['name']}` ASC"
    )->fetchAll() as $row) {
        $products[] = [
            'productid'        => (int)$row['productid'],
            'name'             => (string)$row['name'],
            'purchaseunit'     => (string)$row['purchaseunit'],
            'salesunit'        => (string)$row['salesunit'],
            'conversionfactor' => (string)$row['conversionfactor'],
            'unitcost'         => (string)$row['unitcost'],
            'currentstock'     => (int)$row['currentstock'],
        ];
    }

    $rows = dt_q(
        $pdo,
        "SELECT accountid, code, accountname FROM accounts WHERE accounttype = 'Assets' AND status = 'ON' AND parentaccountid IS NOT NULL"
    )->fetchAll();
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));
    $balances = dt_account_balances($pdo);
    $accounts = [];
    foreach ($rows as $row) {
        $accounts[] = [
            'accountid'   => (int)$row['accountid'],
            'code'        => (string)$row['code'],
            'accountname' => (string)$row['accountname'],
            'balance'     => dt_signed_decimal($balances[(int)$row['accountid']] ?? 0),
        ];
    }

    return ['success' => true, 'data' => ['suppliers' => $suppliers, 'products' => $products, 'accounts' => $accounts]];
}

/**
 * Create a product purchase: header, one line, stock, unit cost and payment (one transaction).
 * Same rows and same rules as a purchase saved in pages/purchases.php, so it can be edited or deleted there.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On invalid input or a broken rule.
 */
function dt_act_purchasesave(PDO $pdo): array
{
    $d = dt_read_purchase_input();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        $p = BF_PURCHASES;
        $i = BF_PURCHASEITEMS;
        $s = BF_PRODUCTS;

        $supplier = dt_q($pdo, 'SELECT name FROM suppliers WHERE supplierid = :id', ['id' => $d['supplierid']])->fetchColumn();
        if ($supplier === false) {
            throw new DtFail('The selected supplier does not exist.', false, 'supplierid');
        }
        $supplier = (string)$supplier;

        $accountLabel = '';
        if ($d['paid'] > 0) {
            $account = dt_q($pdo, 'SELECT accounttype, code, accountname FROM accounts WHERE accountid = :id', ['id' => $d['accountid']])->fetch();
            if (!is_array($account)) {
                throw new DtFail('The selected account does not exist.', false, 'paidfromaccountid');
            }
            if ((string)$account['accounttype'] !== 'Assets') {
                throw new DtFail('The paying account must be an Assets account.', false, 'paidfromaccountid');
            }
            $accountLabel = (string)$account['code'] . ' ' . (string)$account['accountname'];
        }

        /* a. Lock the product row (two quick purchases of the same product queue here: no lost update). */
        $product = dt_lock_product($pdo, $d['productid'], 'productid');

        /* b. Sales units to add: quantity x conversion factor, rounded half up (same as pages/purchases.php), and the stock limit. */
        $factor = dt_decimal_to_minor((string)$product['factor'], 4);
        if ($factor <= 0 || $d['qty'] > intdiv(PHP_INT_MAX - 50000000, $factor)) {
            throw new DtFail('The stock to add is too large.', false, 'quantity');
        }
        $added = intdiv($d['qty'] * $factor + 50000000, 100000000);   // sales units
        $cost  = intdiv($d['price'] * 20000 + $factor, 2 * $factor);  // price / factor, 2 decimals, half up (cost of one sales unit)
        if ($cost > DT_MAX_COST_MINOR) {
            throw new DtFail('The cost of one sales unit is too large.', false, 'unitprice');
        }
        if ($added > DT_MAX_STOCK || (int)$product['stock'] + $added > DT_MAX_STOCK) {
            throw new DtFail('Cannot purchase: ' . $product['name'] . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', false, 'quantity');
        }

        /* c. Balance rule: lock the paying account, recompute its balance inside this transaction. */
        if ($d['paid'] > 0) {
            dt_lock_accounts($pdo, [$d['accountid']]);
            $available = dt_account_balances($pdo, $d['accountid'])[$d['accountid']] ?? 0;
            if ($d['paid'] > $available) {
                throw new DtFail(
                    'Insufficient balance in ' . $accountLabel . ': available ' . dt_format_minor($available) . ', required ' . dt_format_minor($d['paid']) . '.',
                    false,
                    'paidamount'
                );
            }
        }

        /* d. Purchase header and its single product line. */
        dt_q(
            $pdo,
            "INSERT INTO `{$p['table']}` (`{$p['supplierid']}`, `{$p['date']}`, `{$p['reference']}`, `{$p['total']}`, `{$p['paid']}`, `{$p['account']}`, `{$p['note']}`)
             VALUES (:sup, :dt, :ref, :tot, :pd, :acc, :nt)",
            [
                'sup' => $d['supplierid'],
                'dt'  => $d['date'],
                'ref' => $d['reference'],
                'tot' => dt_minor_to_decimal($d['total'], 2),
                'pd'  => dt_minor_to_decimal($d['paid'], 2),
                'acc' => $d['paid'] > 0 ? $d['accountid'] : null,
                'nt'  => $d['note'],
            ]
        );
        $purchaseId = (int)$pdo->lastInsertId();

        dt_q(
            $pdo,
            "INSERT INTO `{$i['table']}` (`{$i['purchaseid']}`, `{$i['itemtype']}`, `{$i['livestockid']}`, `{$i['productid']}`, `{$i['quantity']}`, `{$i['unitprice']}`, `{$i['linetotal']}`, `{$i['stockadded']}`)
             VALUES (:p, 'Product', NULL, :pr, :q, :u, :lt, :sa)",
            [
                'p'  => $purchaseId,
                'pr' => $d['productid'],
                'q'  => dt_minor_to_decimal($d['qty'], DT_QTY_SCALE),
                'u'  => dt_minor_to_decimal($d['price'], 2),
                'lt' => dt_minor_to_decimal($d['total'], 2),
                'sa' => $added,
            ]
        );

        /* e. Stock (sales units) and unit cost of one sales unit (same rule as pages/purchases.php). */
        dt_q(
            $pdo,
            "UPDATE `{$s['table']}` SET `{$s['stock']}` = `{$s['stock']}` + :q, `{$s['unitcost']}` = :c WHERE `{$s['id']}` = :id",
            ['q' => $added, 'c' => dt_minor_to_decimal($cost, 2), 'id' => $d['productid']]
        );

        /* f. Automatic payment row (same helper, table, columns and note marker as pages/purchases.php). */
        if ($d['paid'] > 0) {
            dt_sync_payment($pdo, $purchaseId, $d['supplierid'], $d['accountid'], $d['paid'], $d['date']);
        }

        dt_log_purchase($pdo, 'Add', 'Purchase added: #' . $purchaseId . ' ' . $supplier);

        return ['success' => true, 'message' => 'Purchase #' . $purchaseId . ' saved.', 'purchaseid' => $purchaseId];
    });
}

/**
 * Dispatch a POST (AJAX) request: CSRF check, whitelist, error mapping.
 *
 * @return never
 */
/* ================================================================
 * PRODUCT ADJUSTMENTS (table productadjustments, journal sourcetype 'productadjust')
 * Increase: Dr inventory, Cr gain (Revenue). Decrease: Dr loss (Expense), Cr inventory (at the current unit cost).
 * ============================================================== */
const DT_PADJ_SOURCE = 'productadjust';

/** Inventory, gain (Increase) and loss (Decrease) accounts for the adjustment form. */
function dt_padj_accounts(PDO $pdo): array
{
    $out  = ['inventory' => dt_inventory_account_list($pdo, []), 'Increase' => [], 'Decrease' => []];
    $rows = dt_q(
        $pdo,
        "SELECT a.accountid, a.code, a.accountname, a.accounttype FROM accounts a
          WHERE a.status = 'ON' AND a.accounttype IN ('Revenue', 'Expense')
            AND NOT EXISTS (SELECT 1 FROM accounts c WHERE c.parentaccountid = a.accountid)"
    )->fetchAll();
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));
    foreach ($rows as $r) {
        $item = ['accountid' => (int)$r['accountid'], 'code' => (string)$r['code'], 'accountname' => (string)$r['accountname']];
        if ((string)$r['accounttype'] === 'Revenue') {
            if (stripos((string)$r['accountname'], 'receivable') === false) {
                $out['Increase'][] = $item;
            }
        } else {
            $out['Decrease'][] = $item;
        }
    }

    return $out;
}

/** Products (stock and unit cost) and accounts for the adjustment form. */
function dt_padj_lookups(PDO $pdo): array
{
    $s        = BF_PRODUCTS;
    $products = [];
    foreach (dt_q(
        $pdo,
        "SELECT `{$s['id']}` AS productid, `{$s['name']}` AS name, `{$s['sales']}` AS salesunit, `{$s['stock']}` AS quantity, `{$s['cost']}` AS unitcost
           FROM `{$s['table']}` ORDER BY `{$s['name']}` ASC"
    )->fetchAll() as $r) {
        $products[] = [
            'productid' => (int)$r['productid'], 'name' => (string)$r['name'], 'salesunit' => (string)$r['salesunit'],
            'quantity'  => (int)$r['quantity'], 'unitcost' => dt_signed_decimal(dt_sum_to_minor((string)$r['unitcost'])),
        ];
    }

    return ['products' => $products, 'accounts' => dt_padj_accounts($pdo)];
}

function dt_act_padjlookups(PDO $pdo): array
{
    return ['success' => true, 'data' => dt_padj_lookups($pdo)];
}

function dt_act_padjlist(PDO $pdo): array
{
    header('Cache-Control: no-store');
    $out = [];
    foreach (dt_q(
        $pdo,
        'SELECT a.productadjustmentid AS id, a.adjustmentdate, a.adjustmenttype, a.quantity, a.unitcost, a.totalcost, a.reason,
                COALESCE(p.productname, \'\') AS name, COALESCE(p.salesunit, \'\') AS unit
           FROM productadjustments a LEFT JOIN products p ON p.productid = a.productid
          ORDER BY a.adjustmentdate DESC, a.productadjustmentid DESC'
    )->fetchAll() as $r) {
        $out[] = [
            'id' => (int)$r['id'], 'adjustmentdate' => (string)$r['adjustmentdate'], 'name' => (string)$r['name'],
            'adjustmenttype' => (string)$r['adjustmenttype'], 'quantity' => (int)$r['quantity'], 'unit' => (string)$r['unit'],
            'unitcost' => dt_signed_decimal(dt_sum_to_minor((string)$r['unitcost'])),
            'totalcost' => dt_signed_decimal(dt_sum_to_minor((string)$r['totalcost'])), 'reason' => (string)$r['reason'],
        ];
    }

    return ['success' => true, 'data' => $out];
}

/** One adjustment plus the lookups, to fill the form in edit mode. */
function dt_act_padjget(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    $a  = dt_q(
        $pdo,
        'SELECT productadjustmentid, productid, adjustmenttype, quantity, unitcost, adjustmentdate, reason, note, inventoryaccountid, counteraccountid
           FROM productadjustments WHERE productadjustmentid = :i',
        ['i' => $id]
    )->fetch();
    if (!is_array($a)) {
        throw new DtFail('Adjustment not found.');
    }
    $data        = dt_padj_lookups($pdo);
    $data['adj'] = [
        'id' => (int)$a['productadjustmentid'], 'productid' => (int)$a['productid'], 'adjustmenttype' => (string)$a['adjustmenttype'],
        'quantity' => (int)$a['quantity'], 'unitcost' => dt_signed_decimal(dt_sum_to_minor((string)$a['unitcost'])),
        'adjustmentdate' => (string)$a['adjustmentdate'], 'reason' => (string)$a['reason'], 'note' => (string)($a['note'] ?? ''),
        'inventoryaccountid' => (int)$a['inventoryaccountid'], 'counteraccountid' => (int)$a['counteraccountid'],
    ];

    return ['success' => true, 'data' => $data];
}

/** Add (id = 0) or edit (id > 0) a product adjustment: stock, row and journal entry in one transaction. */
function dt_act_padjsave(PDO $pdo): array
{
    $id      = max(0, (int)($_POST['id'] ?? 0));
    $pid     = max(0, (int)($_POST['productid'] ?? 0));
    $type    = trim((string)($_POST['adjustmenttype'] ?? ''));
    $rawQty  = trim((string)($_POST['quantity'] ?? ''));
    $rawCost = trim((string)($_POST['unitcost'] ?? ''));
    $reason  = trim((string)($_POST['reason'] ?? ''));
    $note    = trim((string)($_POST['note'] ?? ''));
    $inv     = max(0, (int)($_POST['inventoryaccountid'] ?? 0));
    $ctr     = max(0, (int)($_POST['counteraccountid'] ?? 0));

    if ($pid <= 0) {
        throw new DtFail('Product is required.', false, 'productid');
    }
    if (!in_array($type, ['Increase', 'Decrease'], true)) {
        throw new DtFail('Select the adjustment type.', false, 'adjustmenttype');
    }
    $date = dt_parse_required_date(trim((string)($_POST['adjustmentdate'] ?? '')), 'Adjustment date must be a valid date.', 'adjustmentdate');
    if (!ctype_digit($rawQty) || strlen($rawQty) > 7 || (int)$rawQty <= 0 || (int)$rawQty > DT_MAX_STOCK) {
        throw new DtFail('Quantity must be a whole number from 1 to ' . number_format(DT_MAX_STOCK) . '.', false, 'quantity');
    }
    $qty  = (int)$rawQty;
    $cost = 0;
    if ($type === 'Increase') {
        $cost = dt_parse_decimal($rawCost === '' ? '0' : $rawCost, DT_PRICE_INT_DIGITS, DT_PRICE_SCALE, false, 'Unit cost must be 0 or more, with up to 2 decimals.', 'unitcost');
    }
    if ($reason === '' || mb_strlen($reason) > 100) {
        throw new DtFail('Reason is required (maximum 100 characters).', false, 'reason');
    }
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('Note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }

    return dt_transaction(static function (PDO $pdo) use ($id, $pid, $type, $qty, $cost, $date, $reason, $note, $inv, $ctr): array {
        $s       = BF_PRODUCTS;
        $oldPid  = 0;
        $oldQty  = 0;
        $oldType = '';
        if ($id > 0) {
            $old = dt_q($pdo, 'SELECT productid, adjustmenttype, quantity FROM productadjustments WHERE productadjustmentid = :i FOR UPDATE', ['i' => $id])->fetch();
            if (!is_array($old)) {
                throw new DtFail('Adjustment not found.');
            }
            $oldPid  = (int)$old['productid'];
            $oldQty  = (int)$old['quantity'];
            $oldType = (string)$old['adjustmenttype'];
        }
        $products = dt_lock_product_set_v2($pdo, array_values(array_filter([$pid, $oldPid])), []);
        $stock    = [];
        foreach ($products as $k => $p) {
            $stock[(int)$k] = (int)$p['stock'];
        }
        $name = (string)$products[$pid]['name'];

        /* Take the old effect out, then apply the new one. */
        if ($id > 0) {
            $stock[$oldPid] += $oldType === 'Increase' ? -$oldQty : $oldQty;
            if ($stock[$oldPid] < 0) {
                throw new DtFail('Cannot change: units of ' . $products[$oldPid]['name'] . ' from this adjustment were already sold or used.', false, 'quantity');
            }
        }
        if ($type === 'Decrease') {
            if ($qty > $stock[$pid]) {
                throw new DtFail('Only ' . number_format(max(0, $stock[$pid])) . ' of ' . $name . ' available.', false, 'quantity');
            }
            $cost         = dt_decimal_to_minor((string)$products[$pid]['cost'], 2);
            $stock[$pid] -= $qty;
        } else {
            $stock[$pid] += $qty;
            if ($stock[$pid] > DT_MAX_STOCK) {
                throw new DtFail('Cannot adjust: ' . $name . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', false, 'quantity');
            }
        }
        $total = $qty * $cost;
        if ($total > DT_MAX_TOTAL_MINOR) {
            throw new DtFail('The adjustment total is too large.', false, 'quantity');
        }
        $invAcc = dt_pick_account($pdo, $inv, 'inventory', true, 'Inventory account', 'inventoryaccountid');
        $ctrAcc = dt_pick_account($pdo, $ctr, $type === 'Increase' ? 'revenue' : 'cogs', true, $type === 'Increase' ? 'Gain account (credit)' : 'Loss account (debit)', 'counteraccountid');

        $row = [
            'p' => $pid, 'd' => $date, 't' => $type, 'q' => $qty, 'c' => dt_minor_to_decimal($cost, 2), 'tc' => dt_minor_to_decimal($total, 2),
            'r' => $reason, 'n' => $note === '' ? null : $note, 'i' => $invAcc, 'k' => $ctrAcc,
        ];
        if ($id > 0) {
            dt_q(
                $pdo,
                'UPDATE productadjustments SET productid = :p, adjustmentdate = :d, adjustmenttype = :t, quantity = :q, unitcost = :c, totalcost = :tc,
                        reason = :r, note = :n, inventoryaccountid = :i, counteraccountid = :k WHERE productadjustmentid = :id',
                $row + ['id' => $id]
            );
            dt_journal_delete($pdo, DT_PADJ_SOURCE, $id);
            $adjId = $id;
        } else {
            dt_q(
                $pdo,
                'INSERT INTO productadjustments (productid, adjustmentdate, adjustmenttype, quantity, unitcost, totalcost, reason, note, inventoryaccountid, counteraccountid)
                 VALUES (:p, :d, :t, :q, :c, :tc, :r, :n, :i, :k)',
                $row
            );
            $adjId = (int)$pdo->lastInsertId();
        }

        $lines = $type === 'Increase'
            ? [['account' => $invAcc, 'debit' => $total, 'credit' => 0, 'skip' => 0], ['account' => $ctrAcc, 'debit' => 0, 'credit' => $total, 'skip' => 0]]
            : [['account' => $ctrAcc, 'debit' => $total, 'credit' => 0, 'skip' => 0], ['account' => $invAcc, 'debit' => 0, 'credit' => $total, 'skip' => 0]];
        dt_journal_post($pdo, DT_PADJ_SOURCE, $adjId, $date, 'Product adjustment #' . $adjId . ' ' . $name . ' (' . $type . ')', $lines);

        /* Stock; a NEW Increase also updates the weighted average unit cost. */
        $avg = null;
        if ($id === 0 && $type === 'Increase') {
            $avg = dt_weighted_cost((int)$products[$pid]['stock'], (string)$products[$pid]['cost'], $qty, $total);
        }
        ksort($stock);
        foreach ($stock as $k => $q) {
            if ($k === $pid && $avg !== null) {
                dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q, `{$s['cost']}` = :c WHERE `{$s['id']}` = :id", ['q' => $q, 'c' => dt_minor_to_decimal($avg, 2), 'id' => $k]);
            } else {
                dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q WHERE `{$s['id']}` = :id", ['q' => $q, 'id' => $k]);
            }
        }
        dt_log_product($pdo, $id > 0 ? 'Update' : 'Add', 'Product adjustment ' . ($id > 0 ? 'updated' : 'added') . ': #' . $adjId . ' ' . $name . ' ' . $type . ' ' . $qty);

        return ['success' => true, 'message' => 'Adjustment #' . $adjId . ($id > 0 ? ' updated.' : ' saved.'), 'id' => $adjId];
    });
}

/** Delete an adjustment: its stock effect is reversed and its journal entry removed. */
function dt_act_padjdelete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));

    return dt_transaction(static function (PDO $pdo) use ($id): array {
        $s = BF_PRODUCTS;
        $a = dt_q($pdo, 'SELECT productid, adjustmenttype, quantity FROM productadjustments WHERE productadjustmentid = :i FOR UPDATE', ['i' => $id])->fetch();
        if (!is_array($a)) {
            throw new DtFail('Adjustment not found.');
        }
        $pr    = dt_lock_product_v2($pdo, (int)$a['productid']);
        $stock = (int)$pr['stock'] + ((string)$a['adjustmenttype'] === 'Increase' ? -(int)$a['quantity'] : (int)$a['quantity']);
        if ($stock < 0) {
            throw new DtFail('Cannot delete: units of ' . $pr['name'] . ' from this adjustment were already sold or used.', true);
        }
        if ($stock > DT_MAX_STOCK) {
            throw new DtFail('Cannot delete: ' . $pr['name'] . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', true);
        }
        dt_journal_delete($pdo, DT_PADJ_SOURCE, $id);
        dt_q($pdo, 'DELETE FROM productadjustments WHERE productadjustmentid = :i', ['i' => $id]);
        dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q WHERE `{$s['id']}` = :id", ['q' => $stock, 'id' => (int)$a['productid']]);
        dt_log_product($pdo, 'Delete', 'Product adjustment deleted: #' . $id . ' ' . $pr['name'] . ' ' . $a['adjustmenttype'] . ' ' . $a['quantity']);

        return ['success' => true, 'message' => 'Adjustment #' . $id . ' deleted.'];
    });
}

/** Modals: adjustments list and the adjustment form. */
function dt_modal_padj(): void
{
    ?>
  <div class="modal fade" id="padjListModal" tabindex="-1" role="dialog" aria-labelledby="padjListTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="padjListTitle">Product Adjustments</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="mb-3">
            <button type="button" class="btn btn-primary btn-sm" id="btnPadjNew"><i class="fas fa-plus mr-1" aria-hidden="true"></i> New Adjustment</button>
            <span class="helper-line ml-2">Increase adds stock (found or counted extra). Decrease removes stock (damaged, expired, lost).</span>
          </div>
          <table id="padjTable" class="table table-hover table-bordered">
            <thead><tr><th>#</th><th>Date</th><th>Product</th><th>Type</th><th>Quantity</th><th>Unit Cost</th><th>Total Cost</th><th>Reason</th><th class="text-center">Action</th></tr></thead>
            <tbody></tbody>
          </table>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button></div>
      </div>
    </div>
  </div>

  <div class="modal fade" id="padjModal" tabindex="-1" role="dialog" aria-labelledby="padjModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable" role="document">
      <form class="modal-content" id="padjForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="padjModalTitle">New Product Adjustment</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="form-grid">
            <div class="form-group">
              <label for="paProduct">Product <span class="req">*</span></label>
              <select class="form-control" id="paProduct" required><option value="">Select product</option></select>
              <div class="invalid-feedback">Product is required.</div>
              <div class="helper-line" id="paHelp" aria-live="polite"></div>
            </div>
            <div class="form-group">
              <label for="paType">Type <span class="req">*</span></label>
              <select class="form-control" id="paType" required>
                <option value="">Select type</option><option value="Increase">Increase</option><option value="Decrease">Decrease</option>
              </select>
              <div class="invalid-feedback">Select the adjustment type.</div>
            </div>
            <div class="form-group">
              <label for="paDate">Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="paDate" required>
              <div class="invalid-feedback">Adjustment date must be a valid date.</div>
            </div>
            <div class="form-group">
              <label for="paQty">Quantity (sales units) <span class="req">*</span></label>
              <input type="number" class="form-control" id="paQty" min="1" max="<?= DT_MAX_STOCK ?>" step="1" inputmode="numeric">
              <div class="invalid-feedback">Quantity must be a whole number greater than 0.</div>
            </div>
            <div class="form-group">
              <label for="paCost">Unit Cost ($)</label>
              <input type="number" class="form-control" id="paCost" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0.00">
              <div class="invalid-feedback">Unit cost must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group">
              <label for="paTotal">Total Cost</label>
              <input type="text" class="form-control" id="paTotal" value="$0.00" readonly tabindex="-1">
            </div>
            <div class="form-group">
              <label for="paReason">Reason <span class="req">*</span></label>
              <input type="text" class="form-control" id="paReason" maxlength="100" list="paReasons" placeholder="e.g. Damaged, Expired, Count correction">
              <datalist id="paReasons"><option value="Damaged"></option><option value="Expired"></option><option value="Spillage"></option><option value="Theft or loss"></option><option value="Count correction"></option><option value="Found stock"></option></datalist>
              <div class="invalid-feedback">Reason is required.</div>
            </div>
            <div class="form-group">
              <label for="paNote">Note</label>
              <input type="text" class="form-control" id="paNote" maxlength="<?= DT_MAX_NOTE ?>">
              <div class="invalid-feedback">Note is too long.</div>
            </div>
            <div class="form-group">
              <label for="paInv" id="paInvLbl">Inventory Account <span class="req">*</span></label>
              <select class="form-control" id="paInv"><option value="">Select account</option></select>
              <div class="invalid-feedback">Select the inventory account.</div>
            </div>
            <div class="form-group">
              <label for="paCtr" id="paCtrLbl">Gain / Loss Account <span class="req">*</span></label>
              <select class="form-control" id="paCtr"><option value="">Select type first</option></select>
              <div class="invalid-feedback">Select the gain or loss account.</div>
            </div>
          </div>
          <p class="helper-line">Increase: Debit Inventory, Credit Gain. Decrease: Debit Loss, Credit Inventory (at the current unit cost). No entry is written when the total is 0.</p>
        </div>
        <div class="modal-footer">
          <button type="submit" class="btn btn-success btn-sm" id="btnSavePadj"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
<?php
}

/* ---------- Sale rules (products) ---------- */

/** One invoice row with customer and totals computed in SQL. Shared by the list, the invoice, the return and the refund. */
function dt_sale_sql(string $tail): string
{
    $v  = BF_INVOICES;
    $it = BF_INVOICEITEMS;
    $r  = BF_SALERETURNS;
    $ri = BF_SALERETURNITEMS;
    $f  = BF_SALEREFUNDS;

    return "SELECT i.`{$v['id']}` AS invoiceid, i.`{$v['customerid']}` AS customerid, COALESCE(c.name, '(customer deleted)') AS customername,
                   c.companycontact AS primarycontact, c.address AS address,
                   i.`{$v['date']}` AS invoicedate, i.`{$v['reference']}` AS reference, i.`{$v['note']}` AS note,
                   i.`{$v['total']}` AS totalamount, i.`{$v['paid']}` AS paidamount, i.discountamount AS discountamount, i.vatrate AS vatrate, i.vatamount AS vatamount, COALESCE((SELECT SUM(du.amount) FROM customerdepositusages du WHERE du.invoiceid = i.invoiceid), 0) AS depositamount,
                   COALESCE((SELECT SUM(r.`{$r['total']}`) FROM `{$r['table']}` r WHERE r.`{$r['invoiceid']}` = i.`{$v['id']}`), 0) AS returnedamount,
                   COALESCE((SELECT SUM(f.`{$f['amount']}`) FROM `{$f['table']}` f WHERE f.`{$f['invoiceid']}` = i.`{$v['id']}`), 0) AS refundedamount,
                   COALESCE((SELECT SUM(x.`{$it['quantity']}`) FROM `{$it['table']}` x WHERE x.`{$it['invoiceid']}` = i.`{$v['id']}` AND x.`{$it['itemtype']}` = 'Product'), 0) AS soldqty,
                   COALESCE((SELECT SUM(q.`{$ri['quantity']}`) FROM `{$ri['table']}` q INNER JOIN `{$r['table']}` r2 ON r2.`{$r['id']}` = q.`{$ri['returnid']}` WHERE r2.`{$r['invoiceid']}` = i.`{$v['id']}`), 0) AS returnedqty
              FROM `{$v['table']}` i
        LEFT JOIN customers c ON c.customerid = i.`{$v['customerid']}` " . $tail;
}

/** Invoice payload: net = total - returns; balance = net - (paid - refunded), never below 0 (overpaid shows credit). */
/* ===== Customer deposit used in a sale (NEW) ===== */

/** Deposit balance of a customer in minor units: deposits - usages - refunds. The usages of one invoice can be left out (the sale being edited). */
function dt_deposit_balance_minor(PDO $pdo, int $customerId, int $skipInvoiceId = 0): int
{
    try {
        $row = dt_q(
            $pdo,
            'SELECT
                (SELECT COALESCE(SUM(d.amount), 0) FROM customerdeposits d WHERE d.customerid = :c1) AS deposited,
                (SELECT COALESCE(SUM(u.amount), 0) FROM customerdepositusages u WHERE u.customerid = :c2 AND (u.invoiceid IS NULL OR u.invoiceid <> :x)) AS used,
                (SELECT COALESCE(SUM(f.amount), 0) FROM customerdepositrefunds f WHERE f.customerid = :c3) AS refunded',
            ['c1' => $customerId, 'c2' => $customerId, 'c3' => $customerId, 'x' => $skipInvoiceId]
        )->fetch();
    } catch (PDOException $e) {
        if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
            dt_log_error('[sale deposit] skipped: ' . dt_describe_throwable($e));

            return 0;
        }
        throw $e;
    }

    return dt_sum_to_minor((string)($row['deposited'] ?? '0'))
        - dt_sum_to_minor((string)($row['used'] ?? '0'))
        - dt_sum_to_minor((string)($row['refunded'] ?? '0'));
}

/** Active leaf Liability accounts for the "Customer Deposit" select. Default = ticked "deposit" in dropdownroles, or a name containing "deposit". */
function dt_deposit_account_list(PDO $pdo): array
{
    $sql = "SELECT a.accountid, a.code, a.accountname, %s AS dropdownroles FROM accounts a
             WHERE a.status = 'ON' AND a.accounttype = 'Liability'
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
    $out     = [];
    $default = 0;
    foreach ($rows as $r) {
        $out[]  = ['accountid' => (int)$r['accountid'], 'code' => (string)$r['code'], 'accountname' => (string)$r['accountname']];
        $roles  = array_map('trim', explode(',', strtolower((string)($r['dropdownroles'] ?? ''))));
        if ($default === 0 && (in_array('deposit', $roles, true) || stripos((string)$r['accountname'], 'deposit') !== false)) {
            $default = (int)$r['accountid'];
        }
    }

    return ['accounts' => $out, 'default' => $default];
}

/** Customer Deposit account used by the sale journal of an invoice (0 when none). */
function dt_sale_deposit_account(PDO $pdo, int $invoiceId): int
{
    $id = dt_q(
        $pdo,
        "SELECT l.accountid FROM journallines l
           INNER JOIN journalentries e ON e.journalentryid = l.journalentryid
           INNER JOIN accounts a ON a.accountid = l.accountid
          WHERE e.sourcetype = 'sale' AND e.sourceid = :i AND a.accounttype = 'Liability' AND l.debit > 0 LIMIT 1",
        ['i' => $invoiceId]
    )->fetchColumn();

    return $id === false ? 0 : (int)$id;
}

/** Adds the posted deposit (depositamount, depositaccountid) to the clean sale input: keys 'deposit' (minor units) and 'depacc'. */
function dt_read_sale_deposit(array $d): array
{
    $raw = trim((string)($_POST['depositamount'] ?? ''));
    $dep = dt_parse_decimal($raw === '' ? '0' : $raw, DT_TOTAL_INT_DIGITS, 2, false, 'Deposit used must be 0 or more, with up to 2 decimals.', 'depositamount');
    $d['deposit'] = $dep;
    $d['depacc']  = max(0, (int)($_POST['depositaccountid'] ?? 0));
    if ($dep > 0) {
        if (!empty($d['walkin'])) {
            throw new DtFail('A walk-in customer has no deposit.', false, 'depositamount');
        }
        if ($dep + (int)$d['paid'] > (int)$d['total']) {
            throw new DtFail('Paid amount plus deposit used cannot be more than the total.', false, 'depositamount');
        }
        if ($d['depacc'] <= 0) {
            throw new DtFail('Select the Customer Deposit (debit) account.', false, 'depositaccountid');
        }
    }

    return $d;
}

/**
 * Inside the sale transaction: replaces the usage row of the invoice, locks the customer, checks the balance and the account.
 * $keep = true (invoice with returns or refunds): the saved deposit stays as it is.
 * Returns ['amount' => minor units, 'account' => account id] for the journal.
 */
function dt_apply_sale_deposit(PDO $pdo, int $invoiceId, array $d, string $customer, bool $keep = false): array
{
    if ($keep) {
        $amount = dt_sum_to_minor((string)dt_q($pdo, 'SELECT COALESCE(SUM(amount), 0) FROM customerdepositusages WHERE invoiceid = :i', ['i' => $invoiceId])->fetchColumn());
        $acc    = dt_sale_deposit_account($pdo, $invoiceId);

        return ['amount' => $amount, 'account' => $acc > 0 ? $acc : (int)($d['depacc'] ?? 0)];
    }
    dt_q($pdo, 'DELETE FROM customerdepositusages WHERE invoiceid = :i', ['i' => $invoiceId]);
    $dep = (int)($d['deposit'] ?? 0);
    if ($dep <= 0) {
        return ['amount' => 0, 'account' => 0];
    }
    dt_q($pdo, 'SELECT customerid FROM customers WHERE customerid = :c FOR UPDATE', ['c' => (int)$d['customerid']])->fetchAll();
    $available = dt_deposit_balance_minor($pdo, (int)$d['customerid'], $invoiceId);
    if ($dep > $available) {
        throw new DtFail('The deposit used (' . dt_format_minor($dep) . ') is more than the deposit balance of ' . $customer . ' (' . dt_format_minor($available) . ').', false, 'depositamount');
    }
    $acc = (int)$d['depacc'];
    $row = dt_q(
        $pdo,
        'SELECT a.accounttype, a.status, (SELECT COUNT(*) FROM accounts c WHERE c.parentaccountid = a.accountid) AS kids FROM accounts a WHERE a.accountid = :id',
        ['id' => $acc]
    )->fetch();
    if (!is_array($row) || strtoupper((string)$row['status']) !== 'ON' || (string)$row['accounttype'] !== 'Liability' || (int)$row['kids'] > 0) {
        throw new DtFail('Select an active Liability sub-account for the Customer Deposit (debit).', false, 'depositaccountid');
    }
    dt_q(
        $pdo,
        'INSERT INTO customerdepositusages (customerid, invoiceid, amount, usagedate, note) VALUES (:c, :i, :a, :d, :n)',
        ['c' => (int)$d['customerid'], 'i' => $invoiceId, 'a' => dt_minor_to_decimal($dep, 2), 'd' => $d['date'], 'n' => 'Used on invoice']
    );

    return ['amount' => $dep, 'account' => $acc];
}

/** Sale journal with the deposit: Dr cash (paid, skip) + Dr Customer Deposit + Dr receivable (rest) + Dr COGS; Cr revenue + Cr inventory. */
function dt_journal_sale_lines_dep(int $total, int $paid, int $recvAccount, array $costByInv, array $acc, array $dep): array
{
    $depAmount = (int)$dep['amount'];
    $due       = $total - $paid - $depAmount;
    if ($due < 0) {
        throw new DtFail('Paid amount plus deposit used cannot be more than the total.', false, 'paidamount');
    }
    $cost  = array_sum($costByInv);
    $lines = [];
    if ($paid > 0) {
        $lines[] = ['account' => $recvAccount, 'debit' => $paid, 'credit' => 0, 'skip' => 1];
    }
    if ($depAmount > 0) {
        $lines[] = ['account' => (int)$dep['account'], 'debit' => $depAmount, 'credit' => 0, 'skip' => 0];
    }
    if ($due > 0) {
        $lines[] = ['account' => $acc['receivable'], 'debit' => $due, 'credit' => 0, 'skip' => 0];
    }
    if ($cost > 0) {
        $lines[] = ['account' => $acc['cogs'], 'debit' => $cost, 'credit' => 0, 'skip' => 0];
    }
    if ($total > 0) {
        $lines[] = ['account' => $acc['revenue'], 'debit' => 0, 'credit' => $total, 'skip' => 0];
    }
    ksort($costByInv);
    foreach ($costByInv as $inv => $amount) {
        if ($amount > 0) {
            $lines[] = ['account' => (int)$inv, 'debit' => 0, 'credit' => $amount, 'skip' => 0];
        }
    }

    return $lines;
}

/** Action depositbalance: available deposit of a customer (an optional invoiceid is left out: the sale being edited). */
function dt_act_depositbalance(PDO $pdo): array
{
    $id   = max(0, (int)($_POST['customerid'] ?? 0));
    $skip = max(0, (int)($_POST['invoiceid'] ?? 0));
    $name = dt_q($pdo, 'SELECT name FROM customers WHERE customerid = :id', ['id' => $id])->fetchColumn();
    $bal  = ($name === false || strcasecmp((string)$name, BF_WALKIN_NAME) === 0) ? 0 : max(0, dt_deposit_balance_minor($pdo, $id, $skip));

    return ['success' => true, 'data' => ['balance' => dt_minor_to_decimal($bal, 2)]];
}

/* ================================================================
 * Customer position and Supplier position (information only, nothing is stored or blocked)
 * ============================================================== */

/**
 * Position of a registered customer, all in integer minor units.
 * Receivable = sum of the balance due of his invoices. Credit = overpaid amounts.
 * Deposit = customer deposit balance. Payable = credit + deposit. Net = receivable - payable decides the status.
 */
function dt_customer_position(PDO $pdo, int $customerId, int $excludeInvoiceId): array
{
    $v          = BF_INVOICES;
    $receivable = 0;
    $credit     = 0;

    try {
        $tail   = "WHERE i.`{$v['customerid']}` = :c";
        $params = ['c' => $customerId];
        if ($excludeInvoiceId > 0) {
            $tail       .= " AND i.`{$v['id']}` <> :x";
            $params['x'] = $excludeInvoiceId;
        }
        foreach (dt_q($pdo, dt_sale_sql($tail), $params)->fetchAll() as $row) {
            $r           = dt_sale_row($row);
            $receivable += dt_sum_to_minor((string)$r['balance']);
            $credit     += dt_sum_to_minor((string)$r['credit']);
        }
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
            throw $e;
        }
        dt_log_error('[products customer position] skipped invoices: ' . dt_describe_throwable($e));
    }

    $deposit = max(0, dt_deposit_balance_minor($pdo, $customerId, $excludeInvoiceId));
    $payable = $credit + $deposit;
    $net     = $receivable - $payable;

    return [
        'receivable' => dt_minor_to_decimal($receivable, 2),
        'payable'    => dt_minor_to_decimal($payable, 2),
        'deposit'    => dt_minor_to_decimal($deposit, 2),
        'amount'     => dt_minor_to_decimal(abs($net), 2),
        'status'     => $net > 0 ? 'Receivable' : ($net < 0 ? 'Payable' : 'Settled'),
    ];
}

/** Customer position for the Sale modal. */
function dt_act_customerposition(PDO $pdo): array
{
    $id   = max(0, (int)($_POST['customerid'] ?? 0));
    $name = dt_q($pdo, 'SELECT name FROM customers WHERE customerid = :id', ['id' => $id])->fetchColumn();
    if ($name === false) {
        throw new DtFail('The selected customer does not exist.', false, 'customerid');
    }
    if (strcasecmp((string)$name, BF_WALKIN_NAME) === 0) {
        return ['success' => true, 'data' => ['walkin' => true]];
    }

    $data           = dt_customer_position($pdo, $id, max(0, (int)($_POST['invoiceid'] ?? 0)));
    $data['walkin'] = false;

    return ['success' => true, 'data' => $data];
}

/**
 * SQL of the purchases of one supplier with the extra payments of each purchase.
 * Extra paid = payments of the purchase whose note is empty or is not BF_PAYMENT_NOTE
 * (the automatic payment is already inside purchases.paidamount, so it is never counted twice).
 */
function dt_supplier_purchase_sql(bool $withPayments, bool $excludeOne): string
{
    $p     = BF_PURCHASES;
    $y     = BF_PAYMENTS;
    $extra = $withPayments
        ? "COALESCE((SELECT SUM(y.`{$y['amount']}`) FROM `{$y['table']}` y
                      WHERE y.`{$y['purchaseid']}` = p.`{$p['id']}` AND (y.`{$y['note']}` IS NULL OR y.`{$y['note']}` <> :m)), 0)"
        : '0';

    return "SELECT p.`{$p['id']}` AS purchaseid, p.`{$p['total']}` AS totalamount, p.`{$p['paid']}` AS paidamount, {$extra} AS extrapaid
              FROM `{$p['table']}` p
             WHERE p.`{$p['supplierid']}` = :s" . ($excludeOne ? " AND p.`{$p['id']}` <> :x" : '');
}

/** Effective paid amount of a row of dt_supplier_purchase_sql(), in minor units. */
function dt_purchase_effective_paid(array $row): int
{
    return dt_sum_to_minor((string)$row['paidamount']) + dt_sum_to_minor((string)$row['extrapaid']);
}

/**
 * Position of a supplier, all in integer minor units.
 * Payable = sum of what we still owe. Receivable = overpaid amounts + advance payments (payments with no purchase).
 */
function dt_supplier_position(PDO $pdo, int $supplierId, int $excludePurchaseId): array
{
    $y       = BF_PAYMENTS;
    $payable = 0;
    $credit  = 0;
    $advance = 0;
    $rows    = [];

    foreach ([true, false] as $withPayments) {
        try {
            $params = ['s' => $supplierId];
            if ($withPayments) {
                $params['m'] = BF_PAYMENT_NOTE;
            }
            if ($excludePurchaseId > 0) {
                $params['x'] = $excludePurchaseId;
            }
            $rows = dt_q($pdo, dt_supplier_purchase_sql($withPayments, $excludePurchaseId > 0), $params)->fetchAll();
            break;
        } catch (PDOException $e) {
            if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
                throw $e;
            }
            dt_log_error('[products supplier position] skipped ' . ($withPayments ? 'payments' : 'purchases') . ': ' . dt_describe_throwable($e));
            $rows = [];
        }
    }

    foreach ($rows as $row) {
        $total    = dt_sum_to_minor((string)$row['totalamount']);
        $paid     = dt_purchase_effective_paid($row);
        $payable += max(0, $total - $paid);
        $credit  += max(0, $paid - $total);
    }

    try {
        $raw     = dt_q(
            $pdo,
            "SELECT COALESCE(SUM(`{$y['amount']}`), 0) FROM `{$y['table']}`
              WHERE `{$y['supplierid']}` = :s AND (`{$y['purchaseid']}` IS NULL OR `{$y['purchaseid']}` = 0)",
            ['s' => $supplierId]
        )->fetchColumn();
        $advance = dt_sum_to_minor((string)$raw);
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
            throw $e;
        }
        dt_log_error('[products supplier position] skipped ' . $y['table'] . ': ' . dt_describe_throwable($e));
    }

    $receivable = $credit + $advance;
    $net        = $payable - $receivable;

    return [
        'payable'    => dt_minor_to_decimal($payable, 2),
        'receivable' => dt_minor_to_decimal($receivable, 2),
        'advance'    => dt_minor_to_decimal($advance, 2),
        'amount'     => dt_minor_to_decimal(abs($net), 2),
        'status'     => $net > 0 ? 'Payable' : ($net < 0 ? 'Receivable' : 'Settled'),
    ];
}

/** Supplier position for the Purchase modal. The None supplier has no balance. */
function dt_act_supplierposition(PDO $pdo): array
{
    $id   = max(0, (int)($_POST['supplierid'] ?? 0));
    $name = dt_q($pdo, 'SELECT name FROM suppliers WHERE supplierid = :id', ['id' => $id])->fetchColumn();
    if ($name === false) {
        throw new DtFail('The selected supplier does not exist.', false, 'supplierid');
    }
    if (strcasecmp((string)$name, BF_NO_SUPPLIER_NAME) === 0) {
        return ['success' => true, 'data' => ['none' => true]];
    }

    $data         = dt_supplier_position($pdo, $id, max(0, (int)($_POST['purchaseid'] ?? 0)));
    $data['none'] = false;

    return ['success' => true, 'data' => $data];
}

/** Invoice payload: the old function (renamed _base) plus the deposit used and its account. */
function dt_sale_row(array $r): array
{
    $out                     = dt_sale_row_base($r);
    $dep                     = dt_sum_to_minor((string)($r['depositamount'] ?? '0'));
    $out['deposit']          = dt_signed_decimal($dep);
    $out['depositaccountid'] = $dep > 0 ? dt_sale_deposit_account(dt_pdo(), (int)$out['invoiceid']) : 0;

    return $out;
}

function dt_sale_row_base(array $r): array
{
    $total    = dt_sum_to_minor((string)$r['totalamount']);
    $paid     = dt_sum_to_minor((string)$r['paidamount']);
    $returned = dt_sum_to_minor((string)$r['returnedamount']);
    $refunded = dt_sum_to_minor((string)$r['refundedamount']);
    $net      = $total - $returned;
    $netPaid  = $paid - $refunded + dt_sum_to_minor((string)($r['depositamount'] ?? '0'));
    $balance  = $net - $netPaid;
    $due      = max(0, $balance);
    $credit   = max(0, -$balance);

    return [
        'invoiceid' => (int)$r['invoiceid'], 'customerid' => (int)$r['customerid'], 'customername' => (string)$r['customername'],
        'primarycontact' => (string)($r['primarycontact'] ?? ''), 'address' => (string)($r['address'] ?? ''),
        'invoicedate' => (string)$r['invoicedate'], 'reference' => (string)($r['reference'] ?? ''), 'note' => (string)($r['note'] ?? ''),
        'subtotal' => dt_signed_decimal($total - dt_sum_to_minor((string)($r['vatamount'] ?? '0')) + dt_sum_to_minor((string)($r['discountamount'] ?? '0'))), 'discount' => dt_signed_decimal(dt_sum_to_minor((string)($r['discountamount'] ?? '0'))), 'vatrate' => dt_signed_decimal(dt_sum_to_minor((string)($r['vatrate'] ?? '0'))), 'vat' => dt_signed_decimal(dt_sum_to_minor((string)($r['vatamount'] ?? '0'))),
        'total' => dt_signed_decimal($total), 'returned' => dt_signed_decimal($returned), 'net' => dt_signed_decimal($net),
        'paid' => dt_signed_decimal($paid), 'refunded' => dt_signed_decimal($refunded),
        'balance' => dt_minor_to_decimal($due, 2), 'credit' => dt_minor_to_decimal($credit, 2),
        'status' => $due <= 0 ? 'Paid' : ($netPaid > 0 ? 'Partial' : 'Unpaid'),
        'returnable' => max(0, (int)$r['soldqty'] - (int)$r['returnedqty']),
        'refundable' => dt_minor_to_decimal(max(0, $paid - $refunded), 2),
    ];
}

function dt_lock_invoice(PDO $pdo, int $id, string $field = ''): array
{
    $v   = BF_INVOICES;
    $row = dt_q(
        $pdo,
        "SELECT `{$v['id']}` AS invoiceid, `{$v['customerid']}` AS customerid, `{$v['date']}` AS invoicedate, `{$v['total']}` AS totalamount, `{$v['paid']}` AS paidamount
           FROM `{$v['table']}` WHERE `{$v['id']}` = :id FOR UPDATE",
        ['id' => $id]
    )->fetch();
    if (!is_array($row)) {
        throw new DtFail('Invoice not found.', false, $field);
    }
    $name                = dt_q($pdo, 'SELECT name FROM customers WHERE customerid = :id', ['id' => (int)$row['customerid']])->fetchColumn();
    $row['customername'] = $name === false ? '' : (string)$name;

    return $row;
}

/** Cost of the goods of an invoice grouped by inventory account (minor units). Old lines without account use the role default. */
function dt_invoice_cost_by_inventory(PDO $pdo, int $invoiceId): array
{
    $out = [];
    foreach (dt_q(
        $pdo,
        'SELECT COALESCE(inventoryaccountid, 0) AS acc, SUM(quantity * costeach) AS cost FROM invoiceitems WHERE invoiceid = :id GROUP BY COALESCE(inventoryaccountid, 0)',
        ['id' => $invoiceId]
    )->fetchAll() as $r) {
        $cost = dt_sum_to_minor((string)$r['cost']);
        if ($cost <= 0) {
            continue;
        }
        $acc       = (int)$r['acc'] > 0 ? (int)$r['acc'] : dt_journal_account($pdo, 'inventory');
        $out[$acc] = ($out[$acc] ?? 0) + $cost;
    }
    ksort($out);

    return $out;
}

/** Sale journal: Dr receiving account (paid, skip=1) + Dr receivable (due) + Dr COGS (cost); Cr revenue (total) + Cr inventory (cost). */
function dt_journal_sale_lines(int $total, int $paid, int $recvAccount, array $costByInv, array $acc): array
{
    $due = $total - $paid;
    if ($due < 0) {
        throw new DtFail('Paid amount cannot be more than the total.', false, 'paidamount');
    }
    $cost  = array_sum($costByInv);
    $lines = [];
    if ($paid > 0) {
        $lines[] = ['account' => $recvAccount, 'debit' => $paid, 'credit' => 0, 'skip' => 1];
    }
    if ($due > 0) {
        $lines[] = ['account' => $acc['receivable'], 'debit' => $due, 'credit' => 0, 'skip' => 0];
    }
    if ($cost > 0) {
        $lines[] = ['account' => $acc['cogs'], 'debit' => $cost, 'credit' => 0, 'skip' => 0];
    }
    if ($total > 0) {
        $lines[] = ['account' => $acc['revenue'], 'debit' => 0, 'credit' => $total, 'skip' => 0];
    }
    ksort($costByInv);
    foreach ($costByInv as $inv => $amount) {
        if ($amount > 0) {
            $lines[] = ['account' => (int)$inv, 'debit' => 0, 'credit' => $amount, 'skip' => 0];
        }
    }

    return $lines;
}

/** Sale input: header, walk-in, paid, lines (productid, quantity whole sales units, priceeach) and the posted journal accounts. */
/** VAT rates (text, "5.00") from the vat table, smallest first. Empty list when the table is missing. */
function dt_vat_rates_v4(PDO $pdo): array
{
    try {
        return array_map('strval', dt_q($pdo, 'SELECT vatrate FROM vat ORDER BY vatrate ASC')->fetchAll(PDO::FETCH_COLUMN));
    } catch (PDOException $e) {
        if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
            dt_log_error('[sale vat] skipped: ' . dt_describe_throwable($e));

            return [];
        }
        throw $e;
    }
}

/** The posted VAT rate must exist in the vat table (or already be the rate of the invoice being edited). */
/** Typed or selected VAT: any rate from 0.00 to 100.00 is accepted (value in minor units, 500 = 5%). */
function dt_assert_vat_rate_v4(int $rateMinor): void
{
    if ($rateMinor < 0 || $rateMinor > 10000) {
        throw new DtFail('VAT must be from 0 to 100, with up to 2 decimals.', false, 'vatrate');
    }
}

/** Old version (the rate had to exist in the vat table), never called. Delete it when you want. */
function dt_assert_vat_rate_v4_old(int $rateMinor): void
{
    $pdo  = dt_pdo();
    $rate = dt_minor_to_decimal($rateMinor, 2);
    $ok   = (int)dt_q($pdo, 'SELECT COUNT(*) FROM vat WHERE vatrate = :r', ['r' => $rate])->fetchColumn();
    if ($ok === 0) {
        $iid = max(0, (int)($_POST['invoiceid'] ?? 0));
        if ($iid > 0) {
            $ok = (int)dt_q($pdo, 'SELECT COUNT(*) FROM invoices WHERE invoiceid = :i AND vatrate = :r', ['i' => $iid, 'r' => $rate])->fetchColumn();
        }
    }
    if ($ok === 0) {
        throw new DtFail('The selected VAT does not exist.', false, 'vatrate');
    }
}

/** Store discount, VAT rate and VAT amount on the invoice (call inside the sale transaction). */
function dt_save_sale_tax_v4(PDO $pdo, int $invoiceId, array $d): void
{
    dt_q(
        $pdo,
        'UPDATE invoices SET discountamount = :d, vatrate = :r, vatamount = :v WHERE invoiceid = :id',
        ['d' => dt_minor_to_decimal((int)$d['discount'], 2), 'r' => (string)$d['vatrate'], 'v' => dt_minor_to_decimal((int)$d['vatamount'], 2), 'id' => $invoiceId]
    );
}

/** Return value of a line scaled to the invoice grand total (returns give back their share of discount and VAT). */
function dt_return_scaled_v4(PDO $pdo, int $invoiceId, int $gross): int
{
    static $cache = [];
    if (!isset($cache[$invoiceId])) {
        $sub   = dt_sum_to_minor((string)dt_q($pdo, 'SELECT COALESCE(SUM(linetotal), 0) FROM invoiceitems WHERE invoiceid = :i', ['i' => $invoiceId])->fetchColumn());
        $grand = dt_sum_to_minor((string)dt_q($pdo, 'SELECT totalamount FROM invoices WHERE invoiceid = :i', ['i' => $invoiceId])->fetchColumn());
        $cache[$invoiceId] = [$sub, $grand];
    }
    [$sub, $grand] = $cache[$invoiceId];
    if ($sub <= 0 || $sub === $grand) {
        return $gross;
    }
    if ($gross > intdiv(PHP_INT_MAX - $sub, 2 * $grand)) {
        return (int)round($gross * $grand / $sub);
    }

    return intdiv(2 * $gross * $grand + $sub, 2 * $sub);
}

/** Sale input: header, walk-in, lines, DISCOUNT and VAT (total = subtotal - discount + VAT), paid and the posted journal accounts. */
function dt_read_sale_input_v2(): array
{
    return dt_read_sale_deposit(dt_read_sale_input_v2_base());
}

function dt_read_sale_input_v2_base(): array
{
    $rawCustomer = trim((string)($_POST['customerid'] ?? ''));
    $walkin      = strtolower($rawCustomer) === 'walkin';
    $customerId  = $walkin ? 0 : max(0, (int)$rawCustomer);
    $walkinName  = $walkin ? trim((string)($_POST['walkinname'] ?? '')) : '';
    $date        = dt_parse_required_date(trim((string)($_POST['saledate'] ?? '')), 'Sale date must be a valid date.', 'saledate');
    $reference   = trim((string)($_POST['reference'] ?? ''));
    $note        = trim((string)($_POST['note'] ?? ''));
    $rawPaid     = trim((string)($_POST['paidamount'] ?? ''));
    $accountId   = max(0, (int)($_POST['receivedinaccountid'] ?? 0));

    if (!$walkin && $customerId <= 0) {
        throw new DtFail('Customer is required.', false, 'customerid');
    }
    if (mb_strlen($walkinName) > DT_MAX_WALKIN) {
        throw new DtFail('Walk-in name is too long (maximum ' . DT_MAX_WALKIN . ' characters).', false, 'walkinname');
    }
    if (mb_strlen($reference) > DT_MAX_REFERENCE) {
        throw new DtFail('Reference is too long (maximum ' . DT_MAX_REFERENCE . ' characters).', false, 'reference');
    }
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('Note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }
    $finalNote = dt_compose_note($walkin, $walkinName, $note);

    $decoded = json_decode((string)($_POST['lines'] ?? ''), true);
    if (!is_array($decoded) || $decoded === []) {
        throw new DtFail('Add at least one line.', false, 'lines');
    }
    if (count($decoded) > DT_MAX_LINES) {
        throw new DtFail('A sale can have at most ' . DT_MAX_LINES . ' lines.', false, 'lines');
    }
    $inv   = json_decode((string)($_POST['inventoryaccounts'] ?? ''), true);
    $inv   = is_array($inv) ? array_values($inv) : [];
    $lines = [];
    $total = 0;
    foreach (array_values($decoded) as $k => $raw) {
        $n = $k + 1;
        if (!is_array($raw)) {
            throw new DtFail('Line ' . $n . ' is not valid.', false, 'lines');
        }
        $pid = max(0, (int)($raw['productid'] ?? 0));
        if ($pid <= 0) {
            throw new DtFail('Line ' . $n . ': select a product.', false, 'lines:' . $n . ':product');
        }
        $rawQty = trim((string)($raw['quantity'] ?? ''));
        if (!preg_match('/^\d{1,' . DT_SALE_QTY_DIGITS . '}$/D', $rawQty) || (int)$rawQty <= 0) {
            throw new DtFail('Line ' . $n . ': quantity must be a whole number greater than 0.', false, 'lines:' . $n . ':quantity');
        }
        $price     = dt_parse_decimal(trim((string)($raw['priceeach'] ?? '')), DT_PRICE_INT_DIGITS, DT_PRICE_SCALE, false, 'Line ' . $n . ': unit price must be 0 or more, with up to 2 decimals.', 'lines:' . $n . ':priceeach');
        $lineTotal = (int)$rawQty * $price;
        if ($lineTotal > DT_MAX_TOTAL_MINOR) {
            throw new DtFail('Line ' . $n . ': the line total is too large.', false, 'lines:' . $n . ':quantity');
        }
        $total += $lineTotal;
        if ($total > DT_MAX_TOTAL_MINOR) {
            throw new DtFail('The sale total is too large.', false, 'lines');
        }
        $lines[] = ['productid' => $pid, 'qty' => (int)$rawQty, 'price' => $price, 'total' => $lineTotal, 'inventory' => max(0, (int)($inv[$k] ?? 0))];
    }

    /* Discount and VAT: total = subtotal - discount + VAT (VAT on the discounted amount, half up). */
    $subtotal    = $total;
    $rawDiscount = trim((string)($_POST['discountamount'] ?? ''));
    $discount    = dt_parse_decimal($rawDiscount === '' ? '0' : $rawDiscount, DT_TOTAL_INT_DIGITS, 2, false, 'Discount must be 0 or more, with up to 2 decimals.', 'discountamount');
    if ($discount > $subtotal) {
        throw new DtFail('Discount cannot be more than the sale subtotal.', false, 'discountamount');
    }
    $net       = $subtotal - $discount;
    $rateMinor = 0;
    $rawRate   = trim((string)($_POST['vatrate'] ?? ''));
    if ($rawRate !== '') {
        $rateMinor = dt_parse_decimal($rawRate, 3, 2, false, 'Select a valid VAT.', 'vatrate');
        if ($rateMinor > 10000) {
            throw new DtFail('Select a valid VAT.', false, 'vatrate');
        }
        dt_assert_vat_rate_v4($rateMinor);
    }
    $vat   = intdiv($net * $rateMinor + 5000, 10000);
    $total = $net + $vat;
    if ($total > DT_MAX_TOTAL_MINOR) {
        throw new DtFail('The sale total is too large.', false, 'lines');
    }

    $paid = dt_parse_decimal($rawPaid === '' ? '0' : $rawPaid, DT_TOTAL_INT_DIGITS, 2, false, 'Paid amount must be 0 or more, with up to 2 decimals.', 'paidamount');
    if ($paid > $total) {
        throw new DtFail('Paid amount cannot be more than the total.', false, 'paidamount');
    }
    if ($walkin && $paid !== $total) {
        throw new DtFail('A walk-in sale must be paid in full.', false, 'paidamount');
    }
    if ($paid > 0 && $accountId <= 0) {
        throw new DtFail('Select the account the money was received into.', false, 'receivedinaccountid');
    }

    return [
        'customerid' => $customerId, 'walkin' => $walkin, 'date' => $date,
        'reference' => $reference === '' ? null : $reference, 'note' => $finalNote,
        'subtotal' => $subtotal, 'discount' => $discount, 'vatrate' => dt_minor_to_decimal($rateMinor, 2), 'vatamount' => $vat,
        'total' => $total, 'paid' => $paid, 'accountid' => $paid > 0 ? $accountId : 0, 'lines' => $lines,
        'revenue' => max(0, (int)($_POST['revenueaccountid'] ?? 0)),
        'receivable' => max(0, (int)($_POST['receivableaccountid'] ?? 0)),
        'cogs' => max(0, (int)($_POST['cogsaccountid'] ?? 0)),
    ];
}

/** Old version (no discount, no VAT), never called. Delete it when you want. */
function dt_read_sale_input_v2_old(): array
{
    $rawCustomer = trim((string)($_POST['customerid'] ?? ''));
    $walkin      = strtolower($rawCustomer) === 'walkin';
    $customerId  = $walkin ? 0 : max(0, (int)$rawCustomer);
    $walkinName  = $walkin ? trim((string)($_POST['walkinname'] ?? '')) : '';
    $date        = dt_parse_required_date(trim((string)($_POST['saledate'] ?? '')), 'Sale date must be a valid date.', 'saledate');
    $reference   = trim((string)($_POST['reference'] ?? ''));
    $note        = trim((string)($_POST['note'] ?? ''));
    $rawPaid     = trim((string)($_POST['paidamount'] ?? ''));
    $accountId   = max(0, (int)($_POST['receivedinaccountid'] ?? 0));

    if (!$walkin && $customerId <= 0) {
        throw new DtFail('Customer is required.', false, 'customerid');
    }
    if (mb_strlen($walkinName) > DT_MAX_WALKIN) {
        throw new DtFail('Walk-in name is too long (maximum ' . DT_MAX_WALKIN . ' characters).', false, 'walkinname');
    }
    if (mb_strlen($reference) > DT_MAX_REFERENCE) {
        throw new DtFail('Reference is too long (maximum ' . DT_MAX_REFERENCE . ' characters).', false, 'reference');
    }
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('Note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }
    $finalNote = dt_compose_note($walkin, $walkinName, $note);

    $decoded = json_decode((string)($_POST['lines'] ?? ''), true);
    if (!is_array($decoded) || $decoded === []) {
        throw new DtFail('Add at least one line.', false, 'lines');
    }
    if (count($decoded) > DT_MAX_LINES) {
        throw new DtFail('A sale can have at most ' . DT_MAX_LINES . ' lines.', false, 'lines');
    }
    $inv   = json_decode((string)($_POST['inventoryaccounts'] ?? ''), true);
    $inv   = is_array($inv) ? array_values($inv) : [];
    $lines = [];
    $total = 0;
    foreach (array_values($decoded) as $k => $raw) {
        $n = $k + 1;
        if (!is_array($raw)) {
            throw new DtFail('Line ' . $n . ' is not valid.', false, 'lines');
        }
        $pid = max(0, (int)($raw['productid'] ?? 0));
        if ($pid <= 0) {
            throw new DtFail('Line ' . $n . ': select a product.', false, 'lines:' . $n . ':product');
        }
        $rawQty = trim((string)($raw['quantity'] ?? ''));
        if (!preg_match('/^\d{1,' . DT_SALE_QTY_DIGITS . '}$/D', $rawQty) || (int)$rawQty <= 0) {
            throw new DtFail('Line ' . $n . ': quantity must be a whole number greater than 0.', false, 'lines:' . $n . ':quantity');
        }
        $price     = dt_parse_decimal(trim((string)($raw['priceeach'] ?? '')), DT_PRICE_INT_DIGITS, DT_PRICE_SCALE, false, 'Line ' . $n . ': unit price must be 0 or more, with up to 2 decimals.', 'lines:' . $n . ':priceeach');
        $lineTotal = (int)$rawQty * $price;
        if ($lineTotal > DT_MAX_TOTAL_MINOR) {
            throw new DtFail('Line ' . $n . ': the line total is too large.', false, 'lines:' . $n . ':quantity');
        }
        $total += $lineTotal;
        if ($total > DT_MAX_TOTAL_MINOR) {
            throw new DtFail('The sale total is too large.', false, 'lines');
        }
        $lines[] = ['productid' => $pid, 'qty' => (int)$rawQty, 'price' => $price, 'total' => $lineTotal, 'inventory' => max(0, (int)($inv[$k] ?? 0))];
    }

    $paid = dt_parse_decimal($rawPaid === '' ? '0' : $rawPaid, DT_TOTAL_INT_DIGITS, 2, false, 'Paid amount must be 0 or more, with up to 2 decimals.', 'paidamount');
    if ($paid > $total) {
        throw new DtFail('Paid amount cannot be more than the total.', false, 'paidamount');
    }
    if ($walkin && $paid !== $total) {
        throw new DtFail('A walk-in sale must be paid in full.', false, 'paidamount');
    }
    if ($paid > 0 && $accountId <= 0) {
        throw new DtFail('Select the account the money was received into.', false, 'receivedinaccountid');
    }

    return [
        'customerid' => $customerId, 'walkin' => $walkin, 'date' => $date,
        'reference' => $reference === '' ? null : $reference, 'note' => $finalNote,
        'total' => $total, 'paid' => $paid, 'accountid' => $paid > 0 ? $accountId : 0, 'lines' => $lines,
        'revenue' => max(0, (int)($_POST['revenueaccountid'] ?? 0)),
        'receivable' => max(0, (int)($_POST['receivableaccountid'] ?? 0)),
        'cogs' => max(0, (int)($_POST['cogsaccountid'] ?? 0)),
    ];
}

/** Options for the sale modal. */
/** Sale modal options: same as before, but "Receipt To" shows only the ticked "paidfrom" accounts. */
/** Sale modal options + the VAT rates of the VAT page (Settings > VAT). */
function dt_act_salelookups_v2(PDO $pdo): array
{
    $r                     = dt_act_salelookups_v2_old($pdo); // every Assets account
    $r['data']['vats']     = dt_vat_rates_v4($pdo);
    $r['data']['deposits'] = dt_deposit_account_list($pdo);
    $r['data']             = dt_paylist_apply($pdo, $r['data']);

    return $r;
}

/** Old version (legacy "paidfrom" filter), never called. Delete it when you want. */
function dt_act_salelookups_v2_prev(PDO $pdo): array
{
    $r                     = dt_act_salelookups_v2_base($pdo);
    $r['data']['deposits'] = dt_deposit_account_list($pdo);

    return $r;
}

function dt_act_salelookups_v2_base(PDO $pdo): array
{
    $r                 = dt_act_salelookups_v2_old2($pdo);
    $r['data']['vats'] = dt_vat_rates_v4($pdo);

    return $r;
}

/** Old version (no VAT list), never called. Delete it when you want. */
function dt_act_salelookups_v2_old2(PDO $pdo): array
{
    $r                      = dt_act_salelookups_v2_old($pdo);
    $r['data']['accounts'] = dt_dropdown_paidfrom($pdo, $r['data']['accounts']);

    return $r;
}

/** Old version (all Assets accounts), used as the base of the new one above. */
function dt_act_salelookups_v2_old(PDO $pdo): array
{
    $s         = BF_PRODUCTS;
    $customers = [];
    foreach (dt_q($pdo, 'SELECT customerid, name FROM customers WHERE LOWER(name) <> LOWER(:w) ORDER BY name ASC', ['w' => BF_WALKIN_NAME])->fetchAll() as $row) {
        $customers[] = ['customerid' => (int)$row['customerid'], 'name' => (string)$row['name']];
    }
    $products = [];
    foreach (dt_q(
        $pdo,
        "SELECT `{$s['id']}` AS productid, `{$s['name']}` AS name, `{$s['sales']}` AS salesunit, `{$s['stock']}` AS quantity, `{$s['cost']}` AS unitcost, `{$s['price']}` AS unitprice
           FROM `{$s['table']}` ORDER BY `{$s['name']}` ASC"
    )->fetchAll() as $row) {
        $products[] = [
            'productid' => (int)$row['productid'], 'name' => (string)$row['name'], 'salesunit' => (string)$row['salesunit'], 'quantity' => (int)$row['quantity'],
            'unitcost' => dt_signed_decimal(dt_sum_to_minor((string)$row['unitcost'])), 'unitprice' => dt_signed_decimal(dt_sum_to_minor((string)$row['unitprice'])),
        ];
    }
    $rows = dt_q($pdo, "SELECT accountid, code, accountname FROM accounts WHERE accounttype = 'Assets' AND status = 'ON' AND parentaccountid IS NOT NULL")->fetchAll();
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));
    $accounts = [];
    foreach ($rows as $row) {
        $accounts[] = ['accountid' => (int)$row['accountid'], 'code' => (string)$row['code'], 'accountname' => (string)$row['accountname']];
    }

    return ['success' => true, 'data' => ['customers' => $customers, 'products' => $products, 'accounts' => $accounts, 'jaccounts' => dt_lookup_journal_accounts($pdo)]];
}

/** Save a product sale as an invoice (one transaction): stock out, receipt, journal. */
function dt_act_salesave_v2(PDO $pdo): array
{
    $d = dt_read_sale_input_v2();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        $p = BF_INVOICES;
        $i = BF_INVOICEITEMS;
        $s = BF_PRODUCTS;

        if ($d['walkin']) {
            $d['customerid'] = dt_walkin_customer_id($pdo);
        }
        $customer = dt_q($pdo, 'SELECT name FROM customers WHERE customerid = :id', ['id' => $d['customerid']])->fetchColumn();
        if ($customer === false) {
            throw new DtFail('The selected customer does not exist.', false, 'customerid');
        }
        $customer = (string)$customer;
        if ($d['paid'] > 0) {
            $type = dt_q($pdo, 'SELECT accounttype FROM accounts WHERE accountid = :id', ['id' => $d['accountid']])->fetchColumn();
            if ($type === false) {
                throw new DtFail('The selected account does not exist.', false, 'receivedinaccountid');
            }
            if ((string)$type !== 'Assets') {
                throw new DtFail('The receiving account must be an Assets account.', false, 'receivedinaccountid');
            }
        }

        /* a. Lock products (ascending), then the account. */
        $first = [];
        foreach ($d['lines'] as $k => $l) {
            $first[$l['productid']] ??= $k + 1;
        }
        $products = dt_lock_product_set_v2($pdo, array_keys($first), $first);
        if ($d['paid'] > 0) {
            dt_lock_accounts($pdo, [$d['accountid']]);
        }

        /* b. Stock rule: SUM per product over the lines. */
        $taken = [];
        foreach ($d['lines'] as $k => $l) {
            $pid  = $l['productid'];
            $left = (int)$products[$pid]['stock'] - ($taken[$pid] ?? 0);
            if ($l['qty'] > $left) {
                throw new DtFail('Line ' . ($k + 1) . ': only ' . number_format(max(0, $left)) . ' of ' . $products[$pid]['name'] . ' available.', false, 'lines:' . ($k + 1) . ':quantity');
            }
            $taken[$pid] = ($taken[$pid] ?? 0) + $l['qty'];
        }

        /* c. Journal accounts (server validation). Cost of a line = quantity x unit cost of the product today. */
        $costTotal = 0;
        foreach ($d['lines'] as $l) {
            $costTotal += $l['qty'] * dt_decimal_to_minor((string)$products[$l['productid']]['cost'], 2);
        }
        $acc = [
            'revenue'    => dt_pick_account($pdo, $d['revenue'], 'revenue', $d['total'] > 0, 'Sales Revenue (credit) account', 'revenueaccountid'),
            'receivable' => dt_pick_account($pdo, $d['receivable'], 'receivable', ($d['total'] - $d['paid']) > 0, 'Accounts Receivable (debit) account', 'receivableaccountid'),
            'cogs'       => dt_pick_account($pdo, $d['cogs'], 'cogs', $costTotal > 0, 'Cost of Goods Sold (debit) account', 'cogsaccountid'),
            'lines'      => [],
        ];
        foreach ($d['lines'] as $k => $l) {
            $lineCost         = $l['qty'] * dt_decimal_to_minor((string)$products[$l['productid']]['cost'], 2);
            $acc['lines'][$k] = dt_pick_account($pdo, $l['inventory'], 'inventory', $lineCost > 0, 'Line ' . ($k + 1) . ': inventory (credit) account', 'lines:' . ($k + 1) . ':inventory');
        }

        /* d. Invoice and lines (cost each = unit cost today, kept for profit reports and returns). */
        dt_q(
            $pdo,
            "INSERT INTO `{$p['table']}` (`{$p['customerid']}`, `{$p['date']}`, `{$p['reference']}`, `{$p['total']}`, `{$p['paid']}`, `{$p['account']}`, `revenueaccountid`, `receivableaccountid`, `cogsaccountid`, `{$p['note']}`)
             VALUES (:cus, :dt, :ref, :tot, :pd, :acc, :rev, :rec, :cg, :nt)",
            [
                'cus' => $d['customerid'], 'dt' => $d['date'], 'ref' => $d['reference'],
                'tot' => dt_minor_to_decimal($d['total'], 2), 'pd' => dt_minor_to_decimal($d['paid'], 2),
                'acc' => $d['paid'] > 0 ? $d['accountid'] : null,
                'rev' => $acc['revenue'] > 0 ? $acc['revenue'] : null, 'rec' => $acc['receivable'] > 0 ? $acc['receivable'] : null,
                'cg' => $acc['cogs'] > 0 ? $acc['cogs'] : null, 'nt' => $d['note'],
            ]
        );
        $invoiceId = (int)$pdo->lastInsertId();
        $ins       = $pdo->prepare(
            "INSERT INTO `{$i['table']}` (`{$i['invoiceid']}`, `{$i['itemtype']}`, `{$i['livestockid']}`, `{$i['productid']}`, `{$i['quantity']}`, `{$i['priceeach']}`, `{$i['costeach']}`, `{$i['linetotal']}`, `inventoryaccountid`)
             VALUES (:p, 'Product', NULL, :pr, :q, :u, :uc, :lt, :ia)"
        );
        foreach ($d['lines'] as $k => $l) {
            $ins->execute([
                'p' => $invoiceId, 'pr' => $l['productid'], 'q' => $l['qty'], 'u' => dt_minor_to_decimal($l['price'], 2),
                'uc' => (string)$products[$l['productid']]['cost'], 'lt' => dt_minor_to_decimal($l['total'], 2),
                'ia' => $acc['lines'][$k] > 0 ? $acc['lines'][$k] : null,
            ]);
        }

        /* e. Stock out (never below 0), ascending id order. */
        ksort($taken);
        foreach ($taken as $pid => $qty) {
            dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q WHERE `{$s['id']}` = :id", ['q' => max(0, (int)$products[$pid]['stock'] - $qty), 'id' => $pid]);
        }

        /* f. Receipt row and journal. */
        if ($d['paid'] > 0) {
            dt_sync_receipt($pdo, $invoiceId, $d['customerid'], $d['accountid'], $d['paid'], $d['date']);
        }
        dt_journal_post($pdo, 'sale', $invoiceId, $d['date'], 'Sale #' . $invoiceId . ' ' . $customer, dt_journal_sale_lines_dep($d['total'], $d['paid'], $d['accountid'], dt_invoice_cost_by_inventory($pdo, $invoiceId), $acc, dt_apply_sale_deposit($pdo, $invoiceId, $d, $customer)));

        dt_save_sale_tax_v4($pdo, $invoiceId, $d);
        dt_log_purchase($pdo, 'Add', 'Sale added: #' . $invoiceId . ' ' . $customer);

        return ['success' => true, 'message' => 'Sale #' . $invoiceId . ' saved.', 'invoiceid' => $invoiceId];
    });
}

/** Sales list: invoices with at least one product line, newest first. */
function dt_act_saleslist_v2(PDO $pdo): array
{
    header('Cache-Control: no-store');
    $out = [];
    foreach (dt_q($pdo, dt_sale_sql("WHERE EXISTS (SELECT 1 FROM invoiceitems z WHERE z.invoiceid = i.invoiceid AND z.itemtype = 'Product') ORDER BY i.invoicedate DESC, i.invoiceid DESC"))->fetchAll() as $row) {
        $out[] = dt_sale_row($row);
    }

    return ['success' => true, 'data' => $out];
}

/** One invoice with product lines, returns (with lines) and refunds. */
function dt_act_saleget_v2(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['invoiceid'] ?? 0));
    $row = dt_q($pdo, dt_sale_sql('WHERE i.invoiceid = :id'), ['id' => $id])->fetch();
    if (!is_array($row)) {
        throw new DtFail('Invoice not found.');
    }
    $lines = [];
    foreach (dt_q(
        $pdo,
        "SELECT x.invoiceitemid, x.quantity, x.priceeach, x.linetotal, p.productname AS name, p.salesunit AS unit,
                COALESCE((SELECT SUM(q.quantity) FROM salereturnitems q WHERE q.invoiceitemid = x.invoiceitemid), 0) AS returnedqty
           FROM invoiceitems x LEFT JOIN products p ON p.productid = x.productid
          WHERE x.invoiceid = :id AND x.itemtype = 'Product' ORDER BY x.invoiceitemid ASC",
        ['id' => $id]
    )->fetchAll() as $r) {
        $lines[] = [
            'invoiceitemid' => (int)$r['invoiceitemid'], 'name' => (string)($r['name'] ?? ''), 'unit' => (string)($r['unit'] ?? ''),
            'quantity' => (int)$r['quantity'], 'returnedqty' => (int)$r['returnedqty'], 'returnable' => max(0, (int)$r['quantity'] - (int)$r['returnedqty']),
            'priceeach' => dt_signed_decimal(dt_sum_to_minor((string)$r['priceeach'])), 'linetotal' => dt_signed_decimal(dt_sum_to_minor((string)$r['linetotal'])),
        ];
    }
    $returns = [];
    foreach (dt_q($pdo, 'SELECT returnid, returndate, totalamount, note FROM salereturns WHERE invoiceid = :id ORDER BY returndate ASC, returnid ASC', ['id' => $id])->fetchAll() as $r) {
        $returns[] = ['returnid' => (int)$r['returnid'], 'returndate' => (string)$r['returndate'], 'totalamount' => dt_signed_decimal(dt_sum_to_minor((string)$r['totalamount'])), 'note' => (string)($r['note'] ?? '')];
    }
    $refunds = [];
    foreach (dt_q(
        $pdo,
        'SELECT f.refundid, f.returnid, f.refunddate, f.amount, f.note, a.code, a.accountname FROM salerefunds f LEFT JOIN accounts a ON a.accountid = f.accountid WHERE f.invoiceid = :id ORDER BY f.refunddate ASC, f.refundid ASC',
        ['id' => $id]
    )->fetchAll() as $r) {
        $refunds[] = [
            'refundid' => (int)$r['refundid'], 'returnid' => $r['returnid'] === null ? 0 : (int)$r['returnid'], 'refunddate' => (string)$r['refunddate'],
            'amount' => dt_signed_decimal(dt_sum_to_minor((string)$r['amount'])), 'account' => trim((string)($r['code'] ?? '') . ' ' . (string)($r['accountname'] ?? '')), 'note' => (string)($r['note'] ?? ''),
        ];
    }

    return ['success' => true, 'data' => ['invoice' => dt_sale_row($row), 'lines' => $lines, 'returns' => $returns, 'refunds' => $refunds]];
}

/** Return journal: Dr revenue / Cr receivable (value); Dr inventory / Cr COGS (cost each stored on the invoice line x quantity). */
function dt_post_return_journal_v2(PDO $pdo, int $invoiceId, int $returnId, string $date, string $customer, array $rows): void
{
    $h = dt_q($pdo, 'SELECT COALESCE(revenueaccountid, 0) AS r, COALESCE(receivableaccountid, 0) AS v, COALESCE(cogsaccountid, 0) AS c FROM invoices WHERE invoiceid = :id', ['id' => $invoiceId])->fetch();
    $h = is_array($h) ? $h : ['r' => 0, 'v' => 0, 'c' => 0];
    $value = 0;
    $cost  = 0;
    $byInv = [];
    foreach ($rows as $row) {
        $line     = dt_q($pdo, 'SELECT costeach, COALESCE(inventoryaccountid, 0) AS inv FROM invoiceitems WHERE invoiceitemid = :id', ['id' => (int)$row['itemid']])->fetch();
        $lineCost = (int)$row['qty'] * dt_decimal_to_minor(is_array($line) ? (string)$line['costeach'] : '0', 2);
        $inv      = (is_array($line) && (int)$line['inv'] > 0) ? (int)$line['inv'] : dt_journal_account($pdo, 'inventory');
        $byInv[$inv] = ($byInv[$inv] ?? 0) + $lineCost;
        $value += (int)$row['total'];
        $cost  += $lineCost;
    }
    $lines = [];
    if ($value > 0) {
        $lines[] = ['account' => dt_role_account_or($pdo, (int)$h['r'], 'revenue'), 'debit' => $value, 'credit' => 0, 'skip' => 0];
        $lines[] = ['account' => dt_role_account_or($pdo, (int)$h['v'], 'receivable'), 'debit' => 0, 'credit' => $value, 'skip' => 0];
    }
    if ($cost > 0) {
        ksort($byInv);
        foreach ($byInv as $acc => $amount) {
            if ($amount > 0) {
                $lines[] = ['account' => (int)$acc, 'debit' => $amount, 'credit' => 0, 'skip' => 0];
            }
        }
        $lines[] = ['account' => dt_role_account_or($pdo, (int)$h['c'], 'cogs'), 'debit' => 0, 'credit' => $cost, 'skip' => 0];
    }
    dt_journal_post($pdo, 'salereturn', $returnId, $date, 'Return #' . $returnId . ' of sale #' . $invoiceId . ' ' . $customer, $lines);
}

/** Sale return (one transaction): lines by invoiceitemid + quantity, stock back, journal. A return moves no money. */
function dt_act_returnsave_v2(PDO $pdo): array
{
    $invoiceId = max(0, (int)($_POST['invoiceid'] ?? 0));
    $date      = dt_parse_required_date(trim((string)($_POST['returndate'] ?? '')), 'Return date must be a valid date.', 'returndate');
    $note      = trim((string)($_POST['note'] ?? ''));
    if ($invoiceId <= 0) {
        throw new DtFail('Invoice is required.', false, 'invoiceid');
    }
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('Note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }
    $decoded = json_decode((string)($_POST['lines'] ?? ''), true);
    if (!is_array($decoded) || $decoded === [] || count($decoded) > DT_MAX_LINES) {
        throw new DtFail('Add at least one line.', false, 'lines');
    }
    $req  = [];
    $seen = [];
    $any  = false;
    foreach (array_values($decoded) as $k => $raw) {
        $n      = $k + 1;
        $itemId = is_array($raw) ? max(0, (int)($raw['invoiceitemid'] ?? 0)) : 0;
        if ($itemId <= 0 || isset($seen[$itemId])) {
            throw new DtFail('Line ' . $n . ' is not valid.', false, 'lines');
        }
        $seen[$itemId] = true;
        $rawQty        = trim((string)($raw['quantity'] ?? ''));
        if (!preg_match('/^\d{1,' . DT_SALE_QTY_DIGITS . '}$/D', $rawQty)) {
            throw new DtFail('Line ' . $n . ': quantity must be a whole number, 0 or more.', false, 'lines:' . $n . ':quantity');
        }
        $any   = $any || (int)$rawQty > 0;
        $req[] = ['n' => $n, 'itemid' => $itemId, 'qty' => (int)$rawQty];
    }
    if (!$any) {
        throw new DtFail('Enter a quantity to return on at least one line.', false, 'lines');
    }

    return dt_transaction(static function (PDO $pdo) use ($invoiceId, $date, $note, $req): array {
        $r  = BF_SALERETURNS;
        $ri = BF_SALERETURNITEMS;
        $it = BF_INVOICEITEMS;
        $s  = BF_PRODUCTS;

        $invoice = dt_lock_invoice($pdo, $invoiceId, 'invoiceid');
        if ($date < (string)$invoice['invoicedate']) {
            throw new DtFail('Return date cannot be before the invoice date.', false, 'returndate');
        }
        $invoiceLines = [];
        foreach (dt_q(
            $pdo,
            "SELECT `{$it['id']}` AS invoiceitemid, `{$it['productid']}` AS productid, `{$it['quantity']}` AS quantity, `{$it['priceeach']}` AS priceeach
               FROM `{$it['table']}` WHERE `{$it['invoiceid']}` = :id AND `{$it['itemtype']}` = 'Product'",
            ['id' => $invoiceId]
        )->fetchAll() as $row) {
            $invoiceLines[(int)$row['invoiceitemid']] = $row;
        }
        $lock = [];
        foreach ($req as $l) {
            if ($l['qty'] <= 0) {
                continue;
            }
            if (!isset($invoiceLines[$l['itemid']])) {
                throw new DtFail('Line ' . $l['n'] . ': the invoice line does not exist.', false, 'lines:' . $l['n'] . ':quantity');
            }
            $lock[(int)$invoiceLines[$l['itemid']]['productid']] = true;
        }
        $lock = array_keys($lock);
        sort($lock);
        $products = [];
        foreach ($lock as $pid) {
            $products[$pid] = dt_lock_product_v2($pdo, $pid);
        }

        $total   = 0;
        $running = [];
        $added   = [];
        $rows    = [];
        foreach ($req as $l) {
            if ($l['qty'] <= 0) {
                continue;
            }
            $line    = $invoiceLines[$l['itemid']];
            $pid     = (int)$line['productid'];
            $already = (int)dt_q($pdo, "SELECT COALESCE(SUM(`{$ri['quantity']}`), 0) FROM `{$ri['table']}` WHERE `{$ri['invoiceitemid']}` = :id", ['id' => $l['itemid']])->fetchColumn();
            $can     = (int)$line['quantity'] - $already;
            if ($l['qty'] > $can) {
                throw new DtFail('Line ' . $l['n'] . ': only ' . number_format(max(0, $can)) . ' can be returned.', false, 'lines:' . $l['n'] . ':quantity');
            }
            $running[$pid] = ($running[$pid] ?? (int)$products[$pid]['stock']) + $l['qty'];
            if ($running[$pid] > DT_MAX_STOCK) {
                throw new DtFail('Cannot return: ' . $products[$pid]['name'] . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', false, 'lines:' . $l['n'] . ':quantity');
            }
            $added[$pid] = ($added[$pid] ?? 0) + $l['qty'];
            $price       = dt_decimal_to_minor((string)$line['priceeach'], 2);
            $lineTotal   = dt_return_scaled_v4($pdo, $invoiceId, $l['qty'] * $price);
            $total      += $lineTotal;
            if ($total > DT_MAX_TOTAL_MINOR) {
                throw new DtFail('The return total is too large.', false, 'lines');
            }
            $rows[] = ['itemid' => $l['itemid'], 'productid' => $pid, 'qty' => $l['qty'], 'price' => $price, 'total' => $lineTotal];
        }

        dt_q(
            $pdo,
            "INSERT INTO `{$r['table']}` (`{$r['invoiceid']}`, `{$r['customerid']}`, `{$r['date']}`, `{$r['total']}`, `{$r['note']}`) VALUES (:inv, :cus, :dt, :tot, :nt)",
            ['inv' => $invoiceId, 'cus' => (int)$invoice['customerid'], 'dt' => $date, 'tot' => dt_minor_to_decimal($total, 2), 'nt' => $note === '' ? null : $note]
        );
        $returnId = (int)$pdo->lastInsertId();
        foreach ($rows as $row) {
            dt_q(
                $pdo,
                "INSERT INTO `{$ri['table']}` (`{$ri['returnid']}`, `{$ri['invoiceitemid']}`, `{$ri['livestockid']}`, `{$ri['productid']}`, `{$ri['quantity']}`, `{$ri['priceeach']}`, `{$ri['linetotal']}`)
                 VALUES (:r, :ii, NULL, :p, :q, :u, :lt)",
                ['r' => $returnId, 'ii' => $row['itemid'], 'p' => $row['productid'], 'q' => $row['qty'], 'u' => dt_minor_to_decimal($row['price'], 2), 'lt' => dt_minor_to_decimal($row['total'], 2)]
            );
        }
        ksort($added);
        foreach ($added as $pid => $qty) {
            dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = `{$s['stock']}` + :q WHERE `{$s['id']}` = :id", ['q' => $qty, 'id' => $pid]);
        }
        dt_post_return_journal_v2($pdo, $invoiceId, $returnId, $date, (string)$invoice['customername'], $rows);
        dt_log_purchase($pdo, 'Add', 'Return added: #' . $returnId . ' for invoice #' . $invoiceId . ' ' . (string)$invoice['customername']);

        return ['success' => true, 'message' => 'Return #' . $returnId . ' saved.', 'returnid' => $returnId];
    });
}

/** Options for the refund modal: invoice summary, its returns, Assets accounts with balance. */
/** Refund modal options: same as before, but "Paid From" shows only the ticked "paidfrom" accounts. */
function dt_act_refundlookups_v2(PDO $pdo): array
{
    $r                      = dt_act_refundlookups_v2_old($pdo);
    $r['data']['accounts'] = dt_dropdown_paidfrom($pdo, $r['data']['accounts']);

    return $r;
}

/** Old version (all Assets accounts), used as the base of the new one above. */
function dt_act_refundlookups_v2_old(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['invoiceid'] ?? 0));
    $row = dt_q($pdo, dt_sale_sql('WHERE i.invoiceid = :id'), ['id' => $id])->fetch();
    if (!is_array($row)) {
        throw new DtFail('Invoice not found.');
    }
    $inv     = dt_sale_row($row);
    $returns = [];
    foreach (dt_q($pdo, 'SELECT returnid, returndate, totalamount FROM salereturns WHERE invoiceid = :id ORDER BY returndate ASC, returnid ASC', ['id' => $id])->fetchAll() as $r) {
        $returns[] = ['returnid' => (int)$r['returnid'], 'returndate' => (string)$r['returndate'], 'totalamount' => dt_signed_decimal(dt_sum_to_minor((string)$r['totalamount']))];
    }
    $rows = dt_q($pdo, "SELECT accountid, code, accountname FROM accounts WHERE accounttype = 'Assets' AND status = 'ON' AND parentaccountid IS NOT NULL")->fetchAll();
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));
    $balances = dt_account_balances_v2($pdo);
    $accounts = [];
    foreach ($rows as $r) {
        $accounts[] = ['accountid' => (int)$r['accountid'], 'code' => (string)$r['code'], 'accountname' => (string)$r['accountname'], 'balance' => dt_signed_decimal($balances[(int)$r['accountid']] ?? 0)];
    }

    return ['success' => true, 'data' => [
        'invoice' => ['invoiceid' => $inv['invoiceid'], 'invoicedate' => $inv['invoicedate'], 'customername' => $inv['customername'], 'paid' => $inv['paid'], 'refunded' => $inv['refunded'], 'refundable' => $inv['refundable']],
        'returns' => $returns, 'accounts' => $accounts,
    ]];
}

/** Refund (one transaction): amount <= paid - refunded; balance rule on the paying account; journal Dr receivable / Cr account (skip=1). */
function dt_act_refundsave_v2(PDO $pdo): array
{
    $invoiceId = max(0, (int)($_POST['invoiceid'] ?? 0));
    $date      = dt_parse_required_date(trim((string)($_POST['refunddate'] ?? '')), 'Refund date must be a valid date.', 'refunddate');
    $returnId  = max(0, (int)($_POST['returnid'] ?? 0));
    $amount    = dt_parse_decimal(trim((string)($_POST['amount'] ?? '')), DT_TOTAL_INT_DIGITS, 2, true, 'Amount must be greater than 0, with up to 2 decimals.', 'amount');
    $accountId = max(0, (int)($_POST['accountid'] ?? 0));
    $note      = trim((string)($_POST['note'] ?? ''));
    if ($invoiceId <= 0) {
        throw new DtFail('Invoice is required.', false, 'invoiceid');
    }
    if ($accountId <= 0) {
        throw new DtFail('Select the account the refund is paid from.', false, 'accountid');
    }
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('Note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }

    return dt_transaction(static function (PDO $pdo) use ($invoiceId, $date, $returnId, $amount, $accountId, $note): array {
        $f       = BF_SALEREFUNDS;
        $invoice = dt_lock_invoice($pdo, $invoiceId, 'invoiceid');
        if ($date < (string)$invoice['invoicedate']) {
            throw new DtFail('Refund date cannot be before the invoice date.', false, 'refunddate');
        }
        if ($returnId > 0 && (int)dt_q($pdo, 'SELECT COUNT(*) FROM salereturns WHERE returnid = :r AND invoiceid = :i', ['r' => $returnId, 'i' => $invoiceId])->fetchColumn() === 0) {
            throw new DtFail('The selected return does not belong to this invoice.', false, 'returnid');
        }
        $type = dt_q($pdo, 'SELECT accounttype FROM accounts WHERE accountid = :id', ['id' => $accountId])->fetchColumn();
        if ($type === false) {
            throw new DtFail('The selected account does not exist.', false, 'accountid');
        }
        if ((string)$type !== 'Assets') {
            throw new DtFail('The paying account must be an Assets account.', false, 'accountid');
        }
        dt_lock_accounts($pdo, [$accountId]);

        $paid = dt_sum_to_minor((string)$invoice['paidamount']);
        if ($paid <= 0) {
            throw new DtFail('Nothing was paid on this invoice.', false, 'amount');
        }
        $refunded   = dt_sum_to_minor((string)dt_q($pdo, "SELECT COALESCE(SUM(`{$f['amount']}`), 0) FROM `{$f['table']}` WHERE `{$f['invoiceid']}` = :id", ['id' => $invoiceId])->fetchColumn());
        $refundable = max(0, $paid - $refunded);
        if ($amount > $refundable) {
            throw new DtFail('Refund cannot be more than ' . dt_format_minor($refundable) . ' (paid minus refunds already made).', false, 'amount');
        }
        dt_assert_balance($pdo, $accountId, $amount, 'amount');

        dt_q(
            $pdo,
            "INSERT INTO `{$f['table']}` (`{$f['invoiceid']}`, `{$f['returnid']}`, `{$f['customerid']}`, `{$f['accountid']}`, `{$f['amount']}`, `{$f['date']}`, `{$f['note']}`)
             VALUES (:inv, :ret, :cus, :acc, :amt, :dt, :nt)",
            ['inv' => $invoiceId, 'ret' => $returnId > 0 ? $returnId : null, 'cus' => (int)$invoice['customerid'], 'acc' => $accountId, 'amt' => dt_minor_to_decimal($amount, 2), 'dt' => $date, 'nt' => $note === '' ? null : $note]
        );
        $refundId = (int)$pdo->lastInsertId();
        $recv     = (int)dt_q($pdo, 'SELECT COALESCE(receivableaccountid, 0) FROM invoices WHERE invoiceid = :id', ['id' => $invoiceId])->fetchColumn();
        dt_journal_post($pdo, 'salerefund', $refundId, $date, 'Refund #' . $refundId . ' of sale #' . $invoiceId . ' ' . (string)$invoice['customername'], [
            ['account' => dt_role_account_or($pdo, $recv, 'receivable'), 'debit' => $amount, 'credit' => 0, 'skip' => 0],
            ['account' => $accountId, 'debit' => 0, 'credit' => $amount, 'skip' => 1],
        ]);
        dt_log_purchase($pdo, 'Add', 'Refund added: #' . $refundId . ' for invoice #' . $invoiceId . ' ' . (string)$invoice['customername']);

        return ['success' => true, 'message' => 'Refund #' . $refundId . ' saved.', 'refundid' => $refundId];
    });
}

/**
 * Delete an invoice and reverse everything (one transaction): stock back (sold - already returned), journals of the
 * sale, returns and refunds, refunds, returns, automatic receipt, lines. Blocked by product-less invoices, manual receipts,
 * or when removing the receipt would make the receiving account negative.
 */
function dt_act_invoicedelete_v2(PDO $pdo): array
{
    $id = max(0, (int)($_POST['invoiceid'] ?? 0));

    return dt_transaction(static function (PDO $pdo) use ($id): array {
        $s       = BF_PRODUCTS;
        $invoice = dt_lock_invoice($pdo, $id, 'invoiceid');

        $receiptAccounts = [];
        $hasReceipts     = true;
        try {
            foreach (dt_q($pdo, 'SELECT accountid, note FROM receipts WHERE invoiceid = :id', ['id' => $id])->fetchAll() as $row) {
                if ((string)($row['note'] ?? '') !== BF_RECEIPT_NOTE) {
                    throw new DtFail('Cannot delete invoice #' . $id . ': it has receipts entered on the Receipts page. Delete those receipts first.', true);
                }
                $receiptAccounts[(int)$row['accountid']] = true;
            }
        } catch (PDOException $e) {
            if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
                throw $e;
            }
            $hasReceipts = false;
        }

        $back = [];
        foreach (dt_q($pdo, 'SELECT itemtype, productid, quantity FROM invoiceitems WHERE invoiceid = :id', ['id' => $id])->fetchAll() as $row) {
            if ((string)$row['itemtype'] !== 'Product') {
                throw new DtFail('Cannot delete invoice #' . $id . ': it has livestock lines. Delete it in the Livestock page.', true);
            }
            $back[(int)$row['productid']] = ($back[(int)$row['productid']] ?? 0) + (int)$row['quantity'];
        }
        foreach (dt_q(
            $pdo,
            'SELECT q.productid, SUM(q.quantity) AS qty FROM salereturnitems q INNER JOIN salereturns r ON r.returnid = q.returnid WHERE r.invoiceid = :id GROUP BY q.productid',
            ['id' => $id]
        )->fetchAll() as $row) {
            $back[(int)$row['productid']] = ($back[(int)$row['productid']] ?? 0) - (int)$row['qty'];
        }

        ksort($back);
        foreach ($back as $pid => $qty) {
            $product = dt_lock_product_v2($pdo, (int)$pid);
            $qty     = max(0, (int)$qty);
            if ($qty <= 0) {
                continue;
            }
            if ((int)$product['stock'] + $qty > DT_MAX_STOCK) {
                throw new DtFail('Cannot delete: ' . $product['name'] . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', true);
            }
            dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = `{$s['stock']}` + :q WHERE `{$s['id']}` = :id", ['q' => $qty, 'id' => (int)$pid]);
        }

        $accountIds = array_keys($receiptAccounts);
        foreach (dt_q($pdo, 'SELECT DISTINCT accountid FROM salerefunds WHERE invoiceid = :id', ['id' => $id])->fetchAll(PDO::FETCH_COLUMN) as $aid) {
            $accountIds[] = (int)$aid;
        }
        dt_lock_accounts($pdo, $accountIds);

        foreach (dt_q($pdo, 'SELECT returnid FROM salereturns WHERE invoiceid = :id', ['id' => $id])->fetchAll(PDO::FETCH_COLUMN) as $rid) {
            dt_journal_delete($pdo, 'salereturn', (int)$rid);
        }
        foreach (dt_q($pdo, 'SELECT refundid FROM salerefunds WHERE invoiceid = :id', ['id' => $id])->fetchAll(PDO::FETCH_COLUMN) as $fid) {
            dt_journal_delete($pdo, 'salerefund', (int)$fid);
        }
        dt_q($pdo, 'DELETE FROM salerefunds WHERE invoiceid = :id', ['id' => $id]);
        dt_q($pdo, 'DELETE FROM salereturnitems WHERE returnid IN (SELECT returnid FROM salereturns WHERE invoiceid = :id)', ['id' => $id]);
        dt_q($pdo, 'DELETE FROM salereturns WHERE invoiceid = :id', ['id' => $id]);
        if ($hasReceipts) {
            dt_q($pdo, 'DELETE FROM receipts WHERE invoiceid = :id', ['id' => $id]);
        }
        dt_q($pdo, 'DELETE FROM invoiceitems WHERE invoiceid = :id', ['id' => $id]);
        dt_journal_delete($pdo, 'sale', $id);
        dt_q($pdo, 'DELETE FROM customerdepositusages WHERE invoiceid = :id', ['id' => $id]);
        dt_q($pdo, 'DELETE FROM invoices WHERE invoiceid = :id', ['id' => $id]);

        foreach (array_keys($receiptAccounts) as $aid) {
            if ($aid <= 0) {
                continue;
            }
            $balance = dt_account_balances_v2($pdo, $aid)[$aid] ?? 0;
            if ($balance < 0) {
                $a     = dt_q($pdo, 'SELECT code, accountname FROM accounts WHERE accountid = :id', ['id' => $aid])->fetch();
                $label = is_array($a) ? (string)$a['code'] . ' ' . (string)$a['accountname'] : '#' . $aid;
                throw new DtFail('Cannot delete: the money of this invoice was already spent. The balance of ' . $label . ' would be ' . dt_format_minor($balance) . '.', true);
            }
        }
        dt_log_purchase($pdo, 'Delete', 'Sale deleted: #' . $id . ' ' . (string)$invoice['customername']);

        return ['success' => true, 'message' => 'Invoice #' . $id . ' deleted.'];
    });
}

/**
 * Dispatch a POST (AJAX) request: CSRF check, whitelist, error mapping. Maps ONLY the _v2 actions.
 *
 * @return never
 */
function dt_handle_post(): never
{
    if (!dt_csrf_valid($_POST['csrf_token'] ?? null)) {
        dt_json(dt_fail('Invalid security token. Refresh the page.'), 403);
    }
    $handlers = [
        'list'            => 'dt_act_list_v2',
        'quotationlookups'     => 'dt_act_quotationlookups_v3',
        'quotationsave'        => 'dt_act_quotationsave_v3',
        'quotationslist'       => 'dt_act_quotationslist_v3',
        'quotationget'         => 'dt_act_quotationget_v3',
        'quotationeditlookups' => 'dt_act_quotationeditlookups_v3',
        'quotationupdate'      => 'dt_act_quotationupdate_v3',
        'quotationdelete'      => 'dt_act_quotationdelete_v3',
        'purchaseslist'        => 'dt_act_purchaseslist_v3',
        'purchaseget'          => 'dt_act_purchaseget_v3',
        'purchaseeditlookups'  => 'dt_act_purchaseeditlookups_v3',
        'purchaseupdate'       => 'dt_act_purchaseupdate_v3',
        'purchasedelete'       => 'dt_act_purchasedelete_v3',
        'saleeditlookups'      => 'dt_act_saleeditlookups_v3',
        'saleupdate'           => 'dt_act_saleupdate_v3',
        'suppliersave'         => 'dt_act_suppliersave_v3',
        'productquicksave'     => 'dt_act_productquicksave_v3',
        'paylistset'           => 'dt_act_paylistset',
        'paylistreset'         => 'dt_act_paylistreset',
        'customersave'         => 'dt_act_customersave_v5',
        'save'            => 'dt_act_save_v2',
        'delete'          => 'dt_act_delete_v2',
        'openingget'      => 'dt_act_openingget_v2',
        'depositbalance'  => 'dt_act_depositbalance',
        'customerposition' => 'dt_act_customerposition',
        'supplierposition' => 'dt_act_supplierposition',
        'productlookups'  => 'dt_act_productlookups_v2',
        'purchaselookups' => 'dt_act_purchaselookups_v2',
        'purchasecalc'    => 'dt_act_purchasecalc_v2',
        'purchasesave'    => 'dt_act_purchasesave_v2',
        'salelookups'     => 'dt_act_salelookups_v2',
        'salesave'        => 'dt_act_salesave_v2',
        'saleslist'       => 'dt_act_saleslist_v2',
        'saleget'         => 'dt_act_saleget_v2',
        'returnsave'      => 'dt_act_returnsave_v2',
        'refundlookups'   => 'dt_act_refundlookups_v2',
        'refundsave'      => 'dt_act_refundsave_v2',
        'invoicedelete'   => 'dt_act_invoicedelete_v2',
        'padjlookups'     => 'dt_act_padjlookups',
        'padjlist'        => 'dt_act_padjlist',
        'padjget'         => 'dt_act_padjget',
        'padjsave'        => 'dt_act_padjsave',
        'padjdelete'      => 'dt_act_padjdelete',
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
        dt_log_error('[products ' . $action . '] ' . dt_describe_throwable($e));
        $code = (string)$e->getCode();
        if ($code === '23000' && $action === 'productquicksave') {
            dt_json(['success' => false, 'field' => 'productname', 'message' => 'A product with this name already exists.']);
        }
        if (in_array($code, ['23000', '45000'], true) && in_array($action, ['purchaseupdate', 'saleupdate', 'quotationsave', 'quotationupdate'], true)) {
            dt_json(dt_fail('Cannot save: a customer, supplier, account or product of this record is missing or in use.'));
        }
        if (in_array($code, ['23000', '45000'], true) && in_array($action, ['purchasedelete', 'quotationdelete'], true)) {
            dt_json(['success' => false, 'blocked' => true, 'message' => 'Cannot delete: the record is used in other records.']);
        }
        if ($code === '23000' && $action === 'delete') {
            dt_json(['success' => false, 'blocked' => true, 'message' => 'Cannot delete: the product is used in other records.']);
        }
        if ($code === '23000' && $action === 'save') {
            dt_json(['success' => false, 'field' => 'productname', 'message' => 'A product with this name already exists.']);
        }
        if (in_array($code, ['23000', '45000'], true) && in_array($action, ['purchasesave', 'salesave', 'returnsave', 'refundsave'], true)) {
            dt_json(dt_fail('Cannot save: a customer, supplier, account or product of this record is missing or in use.'));
        }
        if (in_array($code, ['23000', '45000'], true) && $action === 'invoicedelete') {
            dt_json(['success' => false, 'blocked' => true, 'message' => 'Cannot delete: the invoice is used in other records.']);
        }
        dt_json(dt_fail('Server error. Please try again.'), 500);
    } catch (Throwable $e) {
        dt_log_error('[products ' . $action . '] ' . dt_describe_throwable($e));
        dt_json(dt_fail('Server error. Please try again.'), 500);
    }
}

/* ================================================================
 * v3 (EDIT 3): constants and QUOTATIONS (product lines only)
 * ============================================================== */
const DT_QUOTATION_STATUSES = ['Draft', 'Sent', 'Accepted', 'Rejected', 'Expired'];
const DT_MAX_CONTACT = 50;
const DT_MAX_ADDRESS = 255;
const DT_MAX_REP_NAME    = 150;
const DT_MAX_REP_CONTACT = 50;
const DT_CUSTOMER_TYPES  = ['Individual', 'Corporate'];
const DT_Q_HAS_PRODUCTS = 'EXISTS (SELECT 1 FROM quotationitems z WHERE z.quotationid = q.quotationid AND z.productid IS NOT NULL)';
const BF_QUOTATIONS = [
    'table' => 'quotations', 'id' => 'quotationid', 'customerid' => 'customerid', 'date' => 'quotationdate', 'validuntil' => 'validuntil',
    'reference' => 'reference', 'total' => 'totalamount', 'status' => 'status', 'note' => 'note',
];
const BF_QUOTATIONITEMS = [
    'table' => 'quotationitems', 'id' => 'quotationitemid', 'quotationid' => 'quotationid', 'productid' => 'productid',
    'quantity' => 'quantity', 'priceeach' => 'priceeach', 'linetotal' => 'linetotal',
];

/** "Walk-in: NAME - note" split into walk-in name and user note. */
function dt_parse_walkin_note_v3(string $customerName, string $note): array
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

function dt_read_quotation_line_v3(mixed $l, int $n): array
{
    if (!is_array($l)) {
        throw new DtFail('Line ' . $n . ' is not valid.', false, 'lines');
    }
    $pid = max(0, (int)($l['productid'] ?? 0));
    if ($pid <= 0) {
        throw new DtFail('Line ' . $n . ': select a product.', false, 'lines:' . $n . ':product');
    }
    $rawQty = trim((string)($l['quantity'] ?? ''));
    if (!preg_match('/^\d{1,' . DT_SALE_QTY_DIGITS . '}$/D', $rawQty) || (int)$rawQty <= 0) {
        throw new DtFail('Line ' . $n . ': quantity must be a whole number greater than 0.', false, 'lines:' . $n . ':quantity');
    }
    $price = dt_parse_decimal(trim((string)($l['priceeach'] ?? '')), DT_PRICE_INT_DIGITS, DT_PRICE_SCALE, false, 'Line ' . $n . ': unit price must be 0 or more, with up to 2 decimals.', 'lines:' . $n . ':priceeach');
    $total = (int)$rawQty * $price;
    if ($total > DT_MAX_TOTAL_MINOR) {
        throw new DtFail('Line ' . $n . ': the line total is too large.', false, 'lines:' . $n . ':quantity');
    }

    return ['productid' => $pid, 'qty' => (int)$rawQty, 'price' => $price, 'total' => $total];
}

function dt_read_quotation_input_v3(): array
{
    $rawCustomer = trim((string)($_POST['customerid'] ?? ''));
    $walkin      = strtolower($rawCustomer) === 'walkin';
    $customerId  = $walkin ? 0 : max(0, (int)$rawCustomer);
    $walkinName  = $walkin ? trim((string)($_POST['walkinname'] ?? '')) : '';
    $rawValid    = trim((string)($_POST['validuntil'] ?? ''));
    $reference   = trim((string)($_POST['reference'] ?? ''));
    $status      = trim((string)($_POST['status'] ?? ''));
    $note        = trim((string)($_POST['note'] ?? ''));

    if (!$walkin && $customerId <= 0) {
        throw new DtFail('Customer is required.', false, 'customerid');
    }
    if (mb_strlen($walkinName) > DT_MAX_WALKIN) {
        throw new DtFail('Walk-in name is too long (maximum ' . DT_MAX_WALKIN . ' characters).', false, 'walkinname');
    }
    $date       = dt_parse_required_date(trim((string)($_POST['quotationdate'] ?? '')), 'Quotation date must be a valid date.', 'quotationdate');
    $validUntil = null;
    if ($rawValid !== '') {
        $validUntil = dt_parse_required_date($rawValid, 'Valid until must be a valid date.', 'validuntil');
        if ($validUntil < $date) {
            throw new DtFail('Valid until cannot be before the quotation date.', false, 'validuntil');
        }
    }
    if (mb_strlen($reference) > DT_MAX_REFERENCE) {
        throw new DtFail('Reference is too long (maximum ' . DT_MAX_REFERENCE . ' characters).', false, 'reference');
    }
    if (!in_array($status, DT_QUOTATION_STATUSES, true)) {
        throw new DtFail('Select a valid status.', false, 'status');
    }
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('Note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }
    $finalNote = dt_compose_note($walkin, $walkinName, $note);

    $decoded = json_decode((string)($_POST['lines'] ?? ''), true);
    if (!is_array($decoded) || $decoded === []) {
        throw new DtFail('Add at least one line.', false, 'lines');
    }
    if (count($decoded) > DT_MAX_LINES) {
        throw new DtFail('A quotation can have at most ' . DT_MAX_LINES . ' lines.', false, 'lines');
    }
    $lines = [];
    $total = 0;
    foreach (array_values($decoded) as $k => $raw) {
        $line    = dt_read_quotation_line_v3($raw, $k + 1);
        $total  += $line['total'];
        $lines[] = $line;
        if ($total > DT_MAX_TOTAL_MINOR) {
            throw new DtFail('The quotation total is too large.', false, 'lines');
        }
    }

    return [
        'customerid' => $customerId, 'walkin' => $walkin, 'date' => $date, 'validuntil' => $validUntil,
        'reference' => $reference === '' ? null : $reference, 'status' => $status, 'note' => $finalNote,
        'total' => $total, 'lines' => $lines,
    ];
}

function dt_quotation_sql_v3(string $tail): string
{
    $q = BF_QUOTATIONS;

    return "SELECT q.`{$q['id']}` AS quotationid, q.`{$q['customerid']}` AS customerid, COALESCE(c.name, '(customer deleted)') AS customername,
                   c.companycontact AS primarycontact, c.address AS address,
                   q.`{$q['date']}` AS quotationdate, q.`{$q['validuntil']}` AS validuntil, q.`{$q['reference']}` AS reference,
                   q.`{$q['note']}` AS note, q.`{$q['total']}` AS totalamount, q.`{$q['status']}` AS status,
                   CASE WHEN q.`{$q['validuntil']}` IS NOT NULL AND q.`{$q['validuntil']}` < CURDATE() AND q.`{$q['status']}` IN ('Draft', 'Sent')
                        THEN 'Expired' ELSE q.`{$q['status']}` END AS displaystatus
              FROM `{$q['table']}` q
         LEFT JOIN customers c ON c.customerid = q.`{$q['customerid']}` " . $tail;
}

function dt_quotation_row_v3(array $r): array
{
    $w     = dt_parse_walkin_note_v3((string)$r['customername'], (string)($r['note'] ?? ''));
    $label = $w['is'] ? BF_WALKIN_NAME . ($w['name'] !== '' ? ' (' . $w['name'] . ')' : '') : (string)$r['customername'];

    return [
        'quotationid' => (int)$r['quotationid'], 'customerid' => (int)$r['customerid'], 'customername' => $label,
        'walkin' => $w['is'], 'walkinname' => $w['name'],
        'primarycontact' => (string)($r['primarycontact'] ?? ''), 'address' => (string)($r['address'] ?? ''),
        'quotationdate' => (string)$r['quotationdate'], 'validuntil' => (string)($r['validuntil'] ?? ''),
        'reference' => (string)($r['reference'] ?? ''), 'note' => (string)($r['note'] ?? ''), 'usernote' => $w['note'],
        'total' => dt_signed_decimal(dt_sum_to_minor((string)$r['totalamount'])),
        'status' => (string)$r['status'], 'displaystatus' => (string)$r['displaystatus'],
    ];
}

function dt_quotation_customer_v3(PDO $pdo, array &$d): string
{
    if ($d['walkin']) {
        $d['customerid'] = dt_walkin_customer_id($pdo);
    }
    $c = dt_q($pdo, 'SELECT name FROM customers WHERE customerid = :id', ['id' => $d['customerid']])->fetchColumn();
    if ($c === false) {
        throw new DtFail('The selected customer does not exist.', false, 'customerid');
    }

    return (string)$c;
}

function dt_assert_products_exist_v3(PDO $pdo, array $lines): void
{
    foreach ($lines as $k => $l) {
        if ((int)dt_q($pdo, 'SELECT COUNT(*) FROM products WHERE productid = :i', ['i' => $l['productid']])->fetchColumn() === 0) {
            throw new DtFail('Line ' . ($k + 1) . ': the selected product does not exist.', false, 'lines:' . ($k + 1) . ':product');
        }
    }
}

function dt_assert_quotation_products_only_v3(PDO $pdo, int $id): void
{
    if ((int)dt_q($pdo, 'SELECT COUNT(*) FROM quotationitems WHERE quotationid = :id AND productid IS NULL', ['id' => $id])->fetchColumn() > 0) {
        throw new DtFail('This quotation has livestock lines. Change it in the Livestock page.', true);
    }
}

function dt_quotation_lines_v3(PDO $pdo, int $qid, array $lines): void
{
    $i   = BF_QUOTATIONITEMS;
    $ins = $pdo->prepare("INSERT INTO `{$i['table']}` (`{$i['quotationid']}`, `livestockid`, `{$i['productid']}`, `{$i['quantity']}`, `{$i['priceeach']}`, `{$i['linetotal']}`) VALUES (:q, NULL, :p, :n, :u, :lt)");
    foreach ($lines as $l) {
        $ins->execute(['q' => $qid, 'p' => $l['productid'], 'n' => $l['qty'], 'u' => dt_minor_to_decimal($l['price'], 2), 'lt' => dt_minor_to_decimal($l['total'], 2)]);
    }
}

function dt_act_quotationlookups_v3(PDO $pdo): array
{
    $r = dt_act_salelookups_v2($pdo)['data'];

    return ['success' => true, 'data' => ['customers' => $r['customers'], 'products' => $r['products']]];
}

function dt_act_quotationsave_v3(PDO $pdo): array
{
    $d = dt_read_quotation_input_v3();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        $p        = BF_QUOTATIONS;
        $customer = dt_quotation_customer_v3($pdo, $d);
        dt_assert_products_exist_v3($pdo, $d['lines']);
        dt_q(
            $pdo,
            "INSERT INTO `{$p['table']}` (`{$p['customerid']}`, `{$p['date']}`, `{$p['validuntil']}`, `{$p['reference']}`, `{$p['total']}`, `{$p['status']}`, `{$p['note']}`)
             VALUES (:cus, :dt, :vu, :ref, :tot, :st, :nt)",
            ['cus' => $d['customerid'], 'dt' => $d['date'], 'vu' => $d['validuntil'], 'ref' => $d['reference'], 'tot' => dt_minor_to_decimal($d['total'], 2), 'st' => $d['status'], 'nt' => $d['note']]
        );
        $qid = (int)$pdo->lastInsertId();
        dt_quotation_lines_v3($pdo, $qid, $d['lines']);
        dt_log_purchase($pdo, 'Add', 'Quotation added: #' . $qid . ' ' . $customer);

        return ['success' => true, 'message' => 'Quotation #' . $qid . ' saved.', 'quotationid' => $qid];
    });
}

function dt_act_quotationupdate_v3(PDO $pdo): array
{
    $id = max(0, (int)($_POST['quotationid'] ?? 0));
    $d  = dt_read_quotation_input_v3();

    return dt_transaction(static function (PDO $pdo) use ($id, $d): array {
        $p  = BF_QUOTATIONS;
        $ex = dt_q($pdo, "SELECT `{$p['id']}` FROM `{$p['table']}` WHERE `{$p['id']}` = :id FOR UPDATE", ['id' => $id])->fetchColumn();
        if ($ex === false) {
            throw new DtFail('Quotation not found.', false, 'quotationid');
        }
        dt_assert_quotation_products_only_v3($pdo, $id);
        $customer = dt_quotation_customer_v3($pdo, $d);
        dt_assert_products_exist_v3($pdo, $d['lines']);
        dt_q(
            $pdo,
            "UPDATE `{$p['table']}` SET `{$p['customerid']}` = :cus, `{$p['date']}` = :dt, `{$p['validuntil']}` = :vu, `{$p['reference']}` = :ref,
                    `{$p['total']}` = :tot, `{$p['status']}` = :st, `{$p['note']}` = :nt WHERE `{$p['id']}` = :id",
            ['cus' => $d['customerid'], 'dt' => $d['date'], 'vu' => $d['validuntil'], 'ref' => $d['reference'], 'tot' => dt_minor_to_decimal($d['total'], 2), 'st' => $d['status'], 'nt' => $d['note'], 'id' => $id]
        );
        dt_q($pdo, 'DELETE FROM quotationitems WHERE quotationid = :id', ['id' => $id]);
        dt_quotation_lines_v3($pdo, $id, $d['lines']);
        dt_log_purchase($pdo, 'Update', 'Quotation updated: #' . $id . ' ' . $customer);

        return ['success' => true, 'message' => 'Quotation #' . $id . ' updated.', 'quotationid' => $id];
    });
}

function dt_act_quotationslist_v3(PDO $pdo): array
{
    header('Cache-Control: no-store');
    $out = [];
    foreach (dt_q($pdo, dt_quotation_sql_v3('WHERE ' . DT_Q_HAS_PRODUCTS . ' ORDER BY q.quotationdate DESC, q.quotationid DESC'))->fetchAll() as $row) {
        $out[] = dt_quotation_row_v3($row);
    }

    return ['success' => true, 'data' => $out];
}

function dt_act_quotationget_v3(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['quotationid'] ?? 0));
    $row = dt_q($pdo, dt_quotation_sql_v3('WHERE q.quotationid = :id'), ['id' => $id])->fetch();
    if (!is_array($row)) {
        throw new DtFail('Quotation not found.');
    }
    $lines = [];
    foreach (dt_q(
        $pdo,
        'SELECT pr.productname AS name, pr.salesunit AS unit, x.quantity, x.priceeach, x.linetotal
           FROM quotationitems x LEFT JOIN products pr ON pr.productid = x.productid
          WHERE x.quotationid = :id AND x.productid IS NOT NULL ORDER BY x.quotationitemid ASC',
        ['id' => $id]
    )->fetchAll() as $r) {
        $lines[] = [
            'name' => (string)($r['name'] ?? ''), 'unit' => (string)($r['unit'] ?? ''), 'quantity' => (int)$r['quantity'],
            'priceeach' => dt_signed_decimal(dt_sum_to_minor((string)$r['priceeach'])), 'linetotal' => dt_signed_decimal(dt_sum_to_minor((string)$r['linetotal'])),
        ];
    }

    return ['success' => true, 'data' => ['quotation' => dt_quotation_row_v3($row), 'lines' => $lines]];
}

function dt_act_quotationeditlookups_v3(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['quotationid'] ?? 0));
    $row = dt_q($pdo, dt_quotation_sql_v3('WHERE q.quotationid = :id'), ['id' => $id])->fetch();
    if (!is_array($row)) {
        throw new DtFail('Quotation not found.');
    }
    dt_assert_quotation_products_only_v3($pdo, $id);
    $lines = [];
    foreach (dt_q($pdo, 'SELECT productid, quantity, priceeach FROM quotationitems WHERE quotationid = :id ORDER BY quotationitemid ASC', ['id' => $id])->fetchAll() as $r) {
        $lines[] = ['productid' => (int)$r['productid'], 'quantity' => (int)$r['quantity'], 'priceeach' => dt_signed_decimal(dt_sum_to_minor((string)$r['priceeach']))];
    }
    $l = dt_act_quotationlookups_v3($pdo)['data'];

    return ['success' => true, 'data' => ['customers' => $l['customers'], 'products' => $l['products'], 'quotation' => dt_quotation_row_v3($row), 'lines' => $lines]];
}

function dt_act_quotationdelete_v3(PDO $pdo): array
{
    $id = max(0, (int)($_POST['quotationid'] ?? 0));

    return dt_transaction(static function (PDO $pdo) use ($id): array {
        $name = dt_q(
            $pdo,
            "SELECT COALESCE(c.name, '(customer deleted)') FROM quotations q LEFT JOIN customers c ON c.customerid = q.customerid WHERE q.quotationid = :id FOR UPDATE",
            ['id' => $id]
        )->fetchColumn();
        if ($name === false) {
            throw new DtFail('Quotation not found.', false, 'quotationid');
        }
        dt_assert_quotation_products_only_v3($pdo, $id);
        dt_q($pdo, 'DELETE FROM quotationitems WHERE quotationid = :id', ['id' => $id]);
        dt_q($pdo, 'DELETE FROM quotations WHERE quotationid = :id', ['id' => $id]);
        dt_log_purchase($pdo, 'Delete', 'Quotation deleted: #' . $id . ' ' . (string)$name);

        return ['success' => true, 'message' => 'Quotation #' . $id . ' deleted.'];
    });
}

/* ================================================================
 * v3 (EDIT 4): PURCHASES list, view, edit, delete (product lines only)
 * ============================================================== */
function dt_purchase_sql_v3(string $tail): string
{
    return "SELECT p.purchaseid AS purchaseid, p.supplierid AS supplierid, s.name AS suppliername, p.purchasedate AS purchasedate,
                   p.reference AS reference, p.note AS note, p.totalamount AS totalamount, p.paidamount AS paidamount, p.paidfromaccountid AS accountid,
                   (SELECT COUNT(*) FROM purchaseitems x WHERE x.purchaseid = p.purchaseid) AS linecount,
                   (SELECT COUNT(*) FROM purchaseitems x WHERE x.purchaseid = p.purchaseid AND x.itemtype = 'Product') AS productcount
              FROM purchases p LEFT JOIN suppliers s ON s.supplierid = p.supplierid " . $tail;
}

function dt_purchase_row_v3(array $r): array
{
    $total = dt_sum_to_minor((string)$r['totalamount']);
    $paid  = dt_sum_to_minor((string)$r['paidamount']);
    $due   = max(0, $total - $paid);
    $name  = trim((string)($r['suppliername'] ?? ''));
    $none  = $name === '' || strcasecmp($name, BF_NO_SUPPLIER_NAME) === 0;
    $ok    = (int)$r['linecount'] > 0 && (int)$r['productcount'] === (int)$r['linecount'];

    return [
        'purchaseid' => (int)$r['purchaseid'], 'supplierid' => (int)$r['supplierid'], 'suppliername' => $none ? BF_NO_SUPPLIER_NAME : $name, 'nosupplier' => $none,
        'purchasedate' => (string)$r['purchasedate'], 'reference' => (string)($r['reference'] ?? ''), 'note' => (string)($r['note'] ?? ''),
        'total' => dt_signed_decimal($total), 'paid' => dt_signed_decimal($paid), 'balance' => dt_minor_to_decimal($due, 2),
        'status' => $due <= 0 ? 'Paid' : ($paid > 0 ? 'Partial' : 'Unpaid'), 'accountid' => (int)($r['accountid'] ?? 0),
        'editable' => $ok, 'deletable' => $ok,
    ];
}

/** Automatic payment (amount, account) of a purchase and whether payments entered on the Payments page exist. */
function dt_purchase_payments_v3(PDO $pdo, int $purchaseId): array
{
    $s   = BF_PAYMENTS;
    $out = ['auto' => 0, 'account' => 0, 'manual' => false];
    try {
        foreach (dt_q($pdo, "SELECT `{$s['accountid']}` AS accountid, `{$s['amount']}` AS amount, `{$s['note']}` AS note FROM `{$s['table']}` WHERE `{$s['purchaseid']}` = :id", ['id' => $purchaseId])->fetchAll() as $row) {
            if ((string)($row['note'] ?? '') === BF_PAYMENT_NOTE) {
                $out['auto']   += dt_sum_to_minor((string)$row['amount']);
                $out['account'] = (int)$row['accountid'];
            } else {
                $out['manual'] = true;
            }
        }
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
            throw $e;
        }
    }

    return $out;
}

function dt_act_purchaseslist_v3(PDO $pdo): array
{
    header('Cache-Control: no-store');
    $out = [];
    foreach (dt_q($pdo, dt_purchase_sql_v3("WHERE EXISTS (SELECT 1 FROM purchaseitems z WHERE z.purchaseid = p.purchaseid AND z.itemtype = 'Product') ORDER BY p.purchasedate DESC, p.purchaseid DESC"))->fetchAll() as $row) {
        $out[] = dt_purchase_row_v3($row);
    }

    return ['success' => true, 'data' => $out];
}

function dt_act_purchaseget_v3(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['purchaseid'] ?? 0));
    $row = dt_q($pdo, dt_purchase_sql_v3('WHERE p.purchaseid = :id'), ['id' => $id])->fetch();
    if (!is_array($row)) {
        throw new DtFail('Purchase not found.');
    }
    $purchase            = dt_purchase_row_v3($row);
    $purchase['account'] = '';
    if ($purchase['accountid'] > 0) {
        $a = dt_q($pdo, 'SELECT code, accountname FROM accounts WHERE accountid = :id', ['id' => $purchase['accountid']])->fetch();
        if (is_array($a)) {
            $purchase['account'] = trim((string)$a['code'] . ' ' . (string)$a['accountname']);
        }
    }
    $lines = [];
    foreach (dt_q(
        $pdo,
        "SELECT x.quantity, x.costeach, x.totalcost AS purchasecost, x.stockadded, pr.productname AS name, pr.purchaseunit AS unit, pr.salesunit AS sunit
           FROM purchaseitems x LEFT JOIN products pr ON pr.productid = x.productid
          WHERE x.purchaseid = :id AND x.itemtype = 'Product' ORDER BY x.purchaseitemid ASC",
        ['id' => $id]
    )->fetchAll() as $r) {
        $lines[] = [
            'name' => (string)($r['name'] ?? ''), 'quantity' => dt_trim_qty((string)$r['quantity']) . ' ' . (string)($r['unit'] ?? ''),
            'added' => number_format((int)$r['stockadded']) . ' ' . (string)($r['sunit'] ?? ''),
            'costeach' => dt_signed_decimal(dt_sum_to_minor((string)$r['costeach'])), 'purchasecost' => dt_signed_decimal(dt_sum_to_minor((string)$r['purchasecost'])),
        ];
    }

    return ['success' => true, 'data' => ['purchase' => $purchase, 'lines' => $lines]];
}

function dt_act_purchaseeditlookups_v3(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['purchaseid'] ?? 0));
    $row = dt_q($pdo, dt_purchase_sql_v3('WHERE p.purchaseid = :id'), ['id' => $id])->fetch();
    if (!is_array($row)) {
        throw new DtFail('Purchase not found.');
    }
    $purchase = dt_purchase_row_v3($row);
    if (!$purchase['editable']) {
        throw new DtFail('This purchase has livestock lines. Change it in the Livestock page.', true);
    }
    $lines = [];
    $held  = [];
    foreach (dt_q(
        $pdo,
        "SELECT productid, quantity, costeach, priceeach, stockadded, COALESCE(debitaccountid, 0) AS debit
           FROM purchaseitems WHERE purchaseid = :id AND itemtype = 'Product' ORDER BY purchaseitemid ASC",
        ['id' => $id]
    )->fetchAll() as $r) {
        $pid        = (int)$r['productid'];
        $held[$pid] = ($held[$pid] ?? 0) + (int)$r['stockadded'];
        $lines[]    = [
            'productid' => $pid, 'quantity' => dt_trim_qty((string)$r['quantity']),
            'costeach' => dt_signed_decimal(dt_sum_to_minor((string)$r['costeach'])), 'priceeach' => dt_signed_decimal(dt_sum_to_minor((string)$r['priceeach'])),
            'debitaccountid' => (int)$r['debit'],
        ];
    }
    $pay  = dt_purchase_payments_v3($pdo, $id);
    $data = dt_act_purchaselookups_v2($pdo)['data'];
    foreach ($data['products'] as $k => $a) {
        if (isset($held[(int)$a['productid']])) {
            $data['products'][$k]['quantity'] = max(0, (int)$a['quantity'] - $held[(int)$a['productid']]);
        }
    }
    foreach ($data['accounts'] as $k => $a) {
        if ($pay['account'] > 0 && (int)$a['accountid'] === $pay['account']) {
            $data['accounts'][$k]['balance'] = dt_signed_decimal(dt_sum_to_minor((string)$a['balance']) + $pay['auto']);
            foreach ($data['payall'] ?? [] as $pk => $pa) {
                if ((int)$pa['accountid'] === (int)$a['accountid']) {
                    $data['payall'][$pk]['balance'] = $data['accounts'][$k]['balance'];
                }
            }
        }
    }
    $payable = (int)dt_q($pdo, 'SELECT COALESCE(payableaccountid, 0) FROM purchases WHERE purchaseid = :id', ['id' => $id])->fetchColumn();

    return ['success' => true, 'data' => [
        'suppliers' => $data['suppliers'], 'products' => $data['products'], 'accounts' => $data['accounts'], 'jaccounts' => $data['jaccounts'], 'payall' => $data['payall'] ?? [], 'payadmin' => $data['payadmin'] ?? 0,
        'purchase' => $purchase, 'lines' => $lines, 'payableaccountid' => $payable, 'manual' => $pay['manual'],
    ]];
}

/** Update a product purchase (one transaction): old stock out, new stock in, weighted cost, payment, journal. */
function dt_act_purchaseupdate_v3(PDO $pdo): array
{
    $id = max(0, (int)($_POST['purchaseid'] ?? 0));
    $d  = dt_read_purchase_input_v2();

    return dt_transaction(static function (PDO $pdo) use ($id, $d): array {
        $p = BF_PURCHASES;
        $i = BF_PURCHASEITEMS;
        $s = BF_PRODUCTS;

        $head = dt_q($pdo, "SELECT `{$p['paid']}` AS paidamount, `{$p['account']}` AS accountid FROM `{$p['table']}` WHERE `{$p['id']}` = :id FOR UPDATE", ['id' => $id])->fetch();
        if (!is_array($head)) {
            throw new DtFail('Purchase not found.', false, 'purchaseid');
        }
        $old = dt_q($pdo, "SELECT `{$i['itemtype']}` AS itemtype, `{$i['productid']}` AS productid, `{$i['stockadded']}` AS stockadded FROM `{$i['table']}` WHERE `{$i['purchaseid']}` = :id FOR UPDATE", ['id' => $id])->fetchAll();
        $back = [];
        foreach ($old as $o) {
            if ((string)$o['itemtype'] !== 'Product') {
                throw new DtFail('Cannot change purchase #' . $id . ': it has livestock lines. Change it in the Livestock page.', true);
            }
            $back[(int)$o['productid']] = ($back[(int)$o['productid']] ?? 0) + (int)$o['stockadded'];
        }
        if ($old === []) {
            throw new DtFail('Cannot change purchase #' . $id . ': it has no product lines.', true);
        }
        $oldPaid    = dt_sum_to_minor((string)$head['paidamount']);
        $oldAccount = (int)($head['accountid'] ?? 0);
        $pay        = dt_purchase_payments_v3($pdo, $id);

        if ($d['nosupplier']) {
            $d['supplierid'] = dt_none_supplier_id($pdo);
        }
        $supplier = dt_q($pdo, 'SELECT name FROM suppliers WHERE supplierid = :id', ['id' => $d['supplierid']])->fetchColumn();
        if ($supplier === false) {
            throw new DtFail('The selected supplier does not exist.', false, 'supplierid');
        }
        $supplier = (string)$supplier;

        if ($pay['manual'] && $d['paid'] !== $oldPaid) {
            throw new DtFail('Cannot change the paid amount: this purchase has payments entered on the Payments page. Change those payments instead.', false, 'paidamount');
        }
        $newAccount   = $pay['manual'] ? $oldAccount : $d['accountid'];
        $accountLabel = '';
        if (!$pay['manual'] && $d['paid'] > 0) {
            $a = dt_q($pdo, 'SELECT accounttype, code, accountname FROM accounts WHERE accountid = :id', ['id' => $d['accountid']])->fetch();
            if (!is_array($a)) {
                throw new DtFail('The selected account does not exist.', false, 'paidfromaccountid');
            }
            if ((string)$a['accounttype'] !== 'Assets') {
                throw new DtFail('The paying account must be an Assets account.', false, 'paidfromaccountid');
            }
            $accountLabel = (string)$a['code'] . ' ' . (string)$a['accountname'];
        }
        $payableId = dt_purchase_check_accounts_v2($pdo, $d);

        /* Locks: products (old and new, ascending), then accounts (ascending). */
        $first = [];
        foreach ($d['lines'] as $k => $l) {
            $first[$l['productid']] ??= $k + 1;
        }
        $products = dt_lock_product_set_v2($pdo, array_merge(array_keys($first), array_keys($back)), $first);
        dt_lock_accounts($pdo, [$oldAccount, $pay['account'], $newAccount]);

        /* Stock: take the old purchase out, then add the new lines. */
        $stock = [];
        foreach ($products as $pid => $pr) {
            $stock[$pid] = (int)$pr['stock'];
        }
        foreach ($back as $pid => $q) {
            $stock[$pid] -= $q;
            if ($stock[$pid] < 0) {
                throw new DtFail('Cannot change: ' . number_format(-$stock[$pid]) . ' units of ' . $products[$pid]['name'] . ' were already sold.', false, 'lines');
            }
        }
        $remaining = $stock;
        $units     = [];
        $added     = [];
        $sumCost   = [];
        $lastPrice = [];
        foreach ($d['lines'] as $k => $l) {
            $pid          = $l['productid'];
            $units[$k]    = dt_added_units($l['qty4'], dt_decimal_to_minor((string)$products[$pid]['ratio'], 4), 'lines:' . ($k + 1) . ':quantity');
            $stock[$pid] += $units[$k];
            if ($stock[$pid] > DT_MAX_STOCK) {
                throw new DtFail('Cannot purchase: ' . $products[$pid]['name'] . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', false, 'lines:' . ($k + 1) . ':quantity');
            }
            $added[$pid]     = ($added[$pid] ?? 0) + $units[$k];
            $sumCost[$pid]   = ($sumCost[$pid] ?? 0) + $l['purchasecost'];
            $lastPrice[$pid] = $l['priceeach'];
        }

        /* Balance rule: the automatic payment of this purchase is given back first. */
        if (!$pay['manual'] && $d['paid'] > 0) {
            $available = (dt_account_balances_v2($pdo, $d['accountid'])[$d['accountid']] ?? 0) + ($pay['account'] === $d['accountid'] ? $pay['auto'] : 0);
            if ($d['paid'] > $available) {
                throw new DtFail('Insufficient balance in ' . $accountLabel . ': available ' . dt_format_minor($available) . ', required ' . dt_format_minor($d['paid']) . '.', false, 'paidamount');
            }
        }

        /* Header, then lines replaced. */
        $accountValue = $pay['manual'] ? ($oldAccount > 0 ? $oldAccount : null) : ($d['paid'] > 0 ? $d['accountid'] : null);
        dt_q(
            $pdo,
            "UPDATE `{$p['table']}` SET `{$p['supplierid']}` = :sup, `{$p['date']}` = :dt, `{$p['reference']}` = :ref, `{$p['total']}` = :tot,
                    `{$p['paid']}` = :pd, `{$p['account']}` = :acc, `payableaccountid` = :pay, `{$p['note']}` = :nt WHERE `{$p['id']}` = :id",
            [
                'sup' => $d['supplierid'], 'dt' => $d['date'], 'ref' => $d['reference'], 'tot' => dt_minor_to_decimal($d['total'], 2),
                'pd' => dt_minor_to_decimal($d['paid'], 2), 'acc' => $accountValue, 'pay' => $payableId > 0 ? $payableId : null, 'nt' => $d['note'], 'id' => $id,
            ]
        );
        dt_q($pdo, "DELETE FROM `{$i['table']}` WHERE `{$i['purchaseid']}` = :id", ['id' => $id]);
        $ins = $pdo->prepare(
            "INSERT INTO `{$i['table']}` (`{$i['purchaseid']}`, `{$i['itemtype']}`, `{$i['livestockid']}`, `{$i['productid']}`, `{$i['quantity']}`, `{$i['costeach']}`, `{$i['priceeach']}`, `{$i['purchasecost']}`, `{$i['stockadded']}`, `debitaccountid`)
             VALUES (:p, 'Product', NULL, :pr, :q, :u, :sp, :lt, :sa, :da)"
        );
        foreach ($d['lines'] as $k => $l) {
            $ins->execute([
                'p' => $id, 'pr' => $l['productid'], 'q' => dt_minor_to_decimal($l['qty4'], DT_QTY_SCALE), 'u' => dt_minor_to_decimal($l['costeach'], 2),
                'sp' => dt_minor_to_decimal($l['priceeach'], 2), 'lt' => dt_minor_to_decimal($l['purchasecost'], 2), 'sa' => $units[$k], 'da' => $l['debit'],
            ]);
        }

        /* Products: stock, weighted average cost and latest unit price (ascending id). */
        ksort($stock);
        foreach ($stock as $pid => $qty) {
            if (isset($added[$pid])) {
                $avg = dt_weighted_cost($remaining[$pid], (string)$products[$pid]['cost'], $added[$pid], $sumCost[$pid]);
                dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q, `{$s['cost']}` = :c, `{$s['price']}` = :pr WHERE `{$s['id']}` = :id", ['q' => $qty, 'c' => dt_minor_to_decimal($avg, 2), 'pr' => dt_minor_to_decimal($lastPrice[$pid], 2), 'id' => $pid]);
            } else {
                dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q WHERE `{$s['id']}` = :id", ['q' => $qty, 'id' => $pid]);
            }
        }

        if (!$pay['manual']) {
            dt_sync_payment($pdo, $id, $d['supplierid'], $d['accountid'], $d['paid'], $d['date']);
        }
        dt_journal_delete($pdo, 'purchase', $id);
        dt_journal_post($pdo, 'purchase', $id, $d['date'], 'Purchase #' . $id . ' ' . $supplier, dt_journal_purchase_lines_v2($d['lines'], $d['paid'], (int)$newAccount, $payableId));
        dt_log_purchase($pdo, 'Update', 'Purchase updated: #' . $id . ' ' . $supplier);

        return ['success' => true, 'message' => 'Purchase #' . $id . ' updated.', 'purchaseid' => $id];
    });
}

function dt_act_purchasedelete_v3(PDO $pdo): array
{
    $id = max(0, (int)($_POST['purchaseid'] ?? 0));

    return dt_transaction(static function (PDO $pdo) use ($id): array {
        $p = BF_PURCHASES;
        $i = BF_PURCHASEITEMS;
        $s = BF_PRODUCTS;

        $head = dt_q($pdo, "SELECT `{$p['supplierid']}` AS supplierid FROM `{$p['table']}` WHERE `{$p['id']}` = :id FOR UPDATE", ['id' => $id])->fetch();
        if (!is_array($head)) {
            throw new DtFail('Purchase not found.', false, 'purchaseid');
        }
        $name = dt_q($pdo, 'SELECT name FROM suppliers WHERE supplierid = :id', ['id' => (int)$head['supplierid']])->fetchColumn();
        $back = [];
        foreach (dt_q($pdo, "SELECT `{$i['itemtype']}` AS itemtype, `{$i['productid']}` AS productid, `{$i['stockadded']}` AS stockadded FROM `{$i['table']}` WHERE `{$i['purchaseid']}` = :id FOR UPDATE", ['id' => $id])->fetchAll() as $row) {
            if ((string)$row['itemtype'] !== 'Product') {
                throw new DtFail('Cannot delete purchase #' . $id . ': it has livestock lines. Delete it in the Livestock page.', true);
            }
            $back[(int)$row['productid']] = ($back[(int)$row['productid']] ?? 0) + (int)$row['stockadded'];
        }
        if (dt_purchase_payments_v3($pdo, $id)['manual']) {
            throw new DtFail('Cannot delete purchase #' . $id . ': it has payments entered on the Payments page. Delete those payments first.', true);
        }
        ksort($back);
        foreach ($back as $pid => $q) {
            $pr = dt_lock_product_v2($pdo, (int)$pid);
            if ((int)$pr['stock'] - $q < 0) {
                throw new DtFail('Cannot delete: ' . number_format($q - (int)$pr['stock']) . ' units of ' . $pr['name'] . ' were already sold.', true);
            }
            dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = `{$s['stock']}` - :q WHERE `{$s['id']}` = :id", ['q' => $q, 'id' => (int)$pid]);
        }
        dt_sync_payment($pdo, $id, 0, 0, 0, '');
        dt_journal_delete($pdo, 'purchase', $id);
        dt_q($pdo, "DELETE FROM `{$i['table']}` WHERE `{$i['purchaseid']}` = :id", ['id' => $id]);
        dt_q($pdo, "DELETE FROM `{$p['table']}` WHERE `{$p['id']}` = :id", ['id' => $id]);
        dt_log_purchase($pdo, 'Delete', 'Purchase deleted: #' . $id . ' ' . ($name === false ? '' : (string)$name));

        return ['success' => true, 'message' => 'Purchase #' . $id . ' deleted.'];
    });
}

/* ================================================================
 * v3 (EDIT 5): SALE EDIT and QUICK ADD (supplier, product)
 * ============================================================== */
function dt_manual_receipts_v3(PDO $pdo, int $id): bool
{
    try {
        return (int)dt_q($pdo, 'SELECT COUNT(*) FROM receipts WHERE invoiceid = :id AND (note IS NULL OR note <> :m)', ['id' => $id, 'm' => BF_RECEIPT_NOTE])->fetchColumn() > 0;
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
            throw $e;
        }

        return false;
    }
}

/** Blocks when the invoice has returns, refunds, Receipts-page receipts or livestock lines. */
function dt_assert_sale_editable_v3(PDO $pdo, int $id): void
{
    if ((int)dt_q($pdo, 'SELECT (SELECT COUNT(*) FROM salereturns WHERE invoiceid = :a) + (SELECT COUNT(*) FROM salerefunds WHERE invoiceid = :b)', ['a' => $id, 'b' => $id])->fetchColumn() > 0) {
        throw new DtFail('Cannot edit invoice #' . $id . ': it has returns or refunds.', true);
    }
    if (dt_manual_receipts_v3($pdo, $id)) {
        throw new DtFail('Cannot edit invoice #' . $id . ': it has receipts entered on the Receipts page.', true);
    }
    if ((int)dt_q($pdo, "SELECT COUNT(*) FROM invoiceitems WHERE invoiceid = :id AND itemtype <> 'Product'", ['id' => $id])->fetchColumn() > 0) {
        throw new DtFail('Cannot edit invoice #' . $id . ': it has livestock lines. Edit it in the Livestock page.', true);
    }
}

function dt_act_saleeditlookups_v3(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['invoiceid'] ?? 0));
    $row = dt_q($pdo, dt_sale_sql('WHERE i.invoiceid = :id'), ['id' => $id])->fetch();
    if (!is_array($row)) {
        throw new DtFail('Invoice not found.');
    }
    dt_assert_sale_editable_v3($pdo, $id);
    $inv   = dt_sale_row($row);
    $lines = [];
    $held  = [];
    foreach (dt_q($pdo, "SELECT productid, quantity, priceeach, costeach, COALESCE(inventoryaccountid, 0) AS inv FROM invoiceitems WHERE invoiceid = :id ORDER BY invoiceitemid ASC", ['id' => $id])->fetchAll() as $r) {
        $pid        = (int)$r['productid'];
        $held[$pid] = ($held[$pid] ?? 0) + (int)$r['quantity'];
        $lines[]    = ['productid' => $pid, 'quantity' => (int)$r['quantity'], 'priceeach' => dt_signed_decimal(dt_sum_to_minor((string)$r['priceeach'])), 'inventoryaccountid' => (int)$r['inv'], 'costeach' => dt_signed_decimal(dt_sum_to_minor((string)$r['costeach']))];
    }
    $data = dt_act_salelookups_v2($pdo)['data'];
    foreach ($data['products'] as $k => $a) {
        $data['products'][$k]['quantity'] = (int)$a['quantity'] + ($held[(int)$a['productid']] ?? 0);
    }
    $h = dt_q($pdo, 'SELECT COALESCE(receivedinaccountid, 0) AS a, COALESCE(revenueaccountid, 0) AS r, COALESCE(receivableaccountid, 0) AS v, COALESCE(cogsaccountid, 0) AS c FROM invoices WHERE invoiceid = :id', ['id' => $id])->fetch();
    $w = dt_parse_walkin_note_v3($inv['customername'], $inv['note']);

    return ['success' => true, 'data' => $data + [
        'invoice' => $inv, 'lines' => $lines, 'receivedinaccountid' => (int)($h['a'] ?? 0), 'revenueaccountid' => (int)($h['r'] ?? 0),
        'receivableaccountid' => (int)($h['v'] ?? 0), 'cogsaccountid' => (int)($h['c'] ?? 0),
        'walkin' => $w['is'], 'walkinname' => $w['name'], 'usernote' => $w['note'],
    ]];
}

function dt_act_saleupdate_v3(PDO $pdo): array
{
    $id = max(0, (int)($_POST['invoiceid'] ?? 0));
    $d  = dt_read_sale_input_v2();

    return dt_transaction(static function (PDO $pdo) use ($id, $d): array {
        $v  = BF_INVOICES;
        $it = BF_INVOICEITEMS;
        $s  = BF_PRODUCTS;

        $invoice = dt_lock_invoice($pdo, $id, 'invoiceid');
        dt_assert_sale_editable_v3($pdo, $id);
        $oldAccount = (int)dt_q($pdo, "SELECT COALESCE(`{$v['account']}`, 0) FROM `{$v['table']}` WHERE `{$v['id']}` = :id", ['id' => $id])->fetchColumn();
        $oldPaid    = dt_sum_to_minor((string)$invoice['paidamount']);

        $back   = [];
        $costOf = [];
        foreach (dt_q($pdo, "SELECT `{$it['productid']}` AS productid, `{$it['quantity']}` AS quantity, `{$it['costeach']}` AS costeach FROM `{$it['table']}` WHERE `{$it['invoiceid']}` = :id FOR UPDATE", ['id' => $id])->fetchAll() as $row) {
            $pid          = (int)$row['productid'];
            $back[$pid]   = ($back[$pid] ?? 0) + (int)$row['quantity'];
            $costOf[$pid] ??= (string)$row['costeach'];
        }

        if ($d['walkin']) {
            $d['customerid'] = dt_walkin_customer_id($pdo);
        }
        $customer = dt_q($pdo, 'SELECT name FROM customers WHERE customerid = :id', ['id' => $d['customerid']])->fetchColumn();
        if ($customer === false) {
            throw new DtFail('The selected customer does not exist.', false, 'customerid');
        }
        $customer = (string)$customer;
        if ($d['paid'] > 0) {
            $type = dt_q($pdo, 'SELECT accounttype FROM accounts WHERE accountid = :id', ['id' => $d['accountid']])->fetchColumn();
            if ($type === false) {
                throw new DtFail('The selected account does not exist.', false, 'receivedinaccountid');
            }
            if ((string)$type !== 'Assets') {
                throw new DtFail('The receiving account must be an Assets account.', false, 'receivedinaccountid');
            }
        }

        $first = [];
        foreach ($d['lines'] as $k => $l) {
            $first[$l['productid']] ??= $k + 1;
        }
        $products = dt_lock_product_set_v2($pdo, array_merge(array_keys($first), array_keys($back)), $first);
        dt_lock_accounts($pdo, [$oldAccount, $d['accountid']]);

        /* Stock: what the invoice holds goes back, then the new lines are checked against it. */
        $stock = [];
        foreach ($products as $pid => $pr) {
            $stock[$pid] = (int)$pr['stock'] + ($back[$pid] ?? 0);
        }
        $taken = [];
        foreach ($d['lines'] as $k => $l) {
            $pid  = $l['productid'];
            $left = $stock[$pid] - ($taken[$pid] ?? 0);
            if ($l['qty'] > $left) {
                throw new DtFail('Line ' . ($k + 1) . ': only ' . number_format(max(0, $left)) . ' of ' . $products[$pid]['name'] . ' available.', false, 'lines:' . ($k + 1) . ':quantity');
            }
            $taken[$pid] = ($taken[$pid] ?? 0) + $l['qty'];
        }

        /* Accounts. A product already on the invoice keeps its old cost each. */
        $unitCost  = static fn (int $pid): string => $costOf[$pid] ?? (string)$products[$pid]['cost'];
        $lineCosts = [];
        foreach ($d['lines'] as $k => $l) {
            $lineCosts[$k] = $l['qty'] * dt_decimal_to_minor($unitCost($l['productid']), 2);
        }
        $acc = [
            'revenue'    => dt_pick_account($pdo, $d['revenue'], 'revenue', $d['total'] > 0, 'Sales Revenue (credit) account', 'revenueaccountid'),
            'receivable' => dt_pick_account($pdo, $d['receivable'], 'receivable', ($d['total'] - $d['paid']) > 0, 'Accounts Receivable (debit) account', 'receivableaccountid'),
            'cogs'       => dt_pick_account($pdo, $d['cogs'], 'cogs', array_sum($lineCosts) > 0, 'Cost of Goods Sold (debit) account', 'cogsaccountid'),
            'lines'      => [],
        ];
        foreach ($d['lines'] as $k => $l) {
            $acc['lines'][$k] = dt_pick_account($pdo, $l['inventory'], 'inventory', $lineCosts[$k] > 0, 'Line ' . ($k + 1) . ': inventory (credit) account', 'lines:' . ($k + 1) . ':inventory');
        }

        dt_q(
            $pdo,
            "UPDATE `{$v['table']}` SET `{$v['customerid']}` = :cus, `{$v['date']}` = :dt, `{$v['reference']}` = :ref, `{$v['total']}` = :tot, `{$v['paid']}` = :pd,
                    `{$v['account']}` = :acc, `revenueaccountid` = :rev, `receivableaccountid` = :rec, `cogsaccountid` = :cg, `{$v['note']}` = :nt WHERE `{$v['id']}` = :id",
            [
                'cus' => $d['customerid'], 'dt' => $d['date'], 'ref' => $d['reference'], 'tot' => dt_minor_to_decimal($d['total'], 2), 'pd' => dt_minor_to_decimal($d['paid'], 2),
                'acc' => $d['paid'] > 0 ? $d['accountid'] : null, 'rev' => $acc['revenue'] > 0 ? $acc['revenue'] : null, 'rec' => $acc['receivable'] > 0 ? $acc['receivable'] : null,
                'cg' => $acc['cogs'] > 0 ? $acc['cogs'] : null, 'nt' => $d['note'], 'id' => $id,
            ]
        );
        dt_q($pdo, "DELETE FROM `{$it['table']}` WHERE `{$it['invoiceid']}` = :id", ['id' => $id]);
        $ins = $pdo->prepare(
            "INSERT INTO `{$it['table']}` (`{$it['invoiceid']}`, `{$it['itemtype']}`, `{$it['livestockid']}`, `{$it['productid']}`, `{$it['quantity']}`, `{$it['priceeach']}`, `{$it['costeach']}`, `{$it['linetotal']}`, `inventoryaccountid`)
             VALUES (:p, 'Product', NULL, :pr, :q, :u, :uc, :lt, :ia)"
        );
        foreach ($d['lines'] as $k => $l) {
            $ins->execute([
                'p' => $id, 'pr' => $l['productid'], 'q' => $l['qty'], 'u' => dt_minor_to_decimal($l['price'], 2), 'uc' => $unitCost($l['productid']),
                'lt' => dt_minor_to_decimal($l['total'], 2), 'ia' => $acc['lines'][$k] > 0 ? $acc['lines'][$k] : null,
            ]);
        }

        ksort($stock);
        foreach ($stock as $pid => $qty) {
            dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q WHERE `{$s['id']}` = :id", ['q' => max(0, $qty - ($taken[$pid] ?? 0)), 'id' => $pid]);
        }

        dt_sync_receipt($pdo, $id, $d['customerid'], $d['accountid'], $d['paid'], $d['date']);

        /* Balance rule: money taken out of the old receiving account must not make it negative. */
        if ($oldAccount > 0 && $oldPaid > 0) {
            $balance = dt_account_balances_v2($pdo, $oldAccount)[$oldAccount] ?? 0;
            if ($balance < 0) {
                $a     = dt_q($pdo, 'SELECT code, accountname FROM accounts WHERE accountid = :id', ['id' => $oldAccount])->fetch();
                $label = is_array($a) ? (string)$a['code'] . ' ' . (string)$a['accountname'] : '#' . $oldAccount;
                throw new DtFail('Insufficient balance in ' . $label . ': the money of this invoice was already spent (balance would be ' . dt_format_minor($balance) . ').', false, 'paidamount');
            }
        }

        dt_journal_delete($pdo, 'sale', $id);
        dt_journal_post($pdo, 'sale', $id, $d['date'], 'Sale #' . $id . ' ' . $customer, dt_journal_sale_lines_dep($d['total'], $d['paid'], $d['accountid'], dt_invoice_cost_by_inventory($pdo, $id), $acc, dt_apply_sale_deposit($pdo, $id, $d, $customer)));
        dt_save_sale_tax_v4($pdo, $id, $d);
        dt_log_purchase($pdo, 'Update', 'Sale updated: #' . $id . ' ' . $customer);

        return ['success' => true, 'message' => 'Invoice #' . $id . ' updated.', 'invoiceid' => $id];
    });
}

/** Read and validate a NEW customer (same rules as pages/customers.php). Representative only for Corporate. */
function dt_read_customer_input_v5(): array
{
    $type       = trim((string)($_POST['customertype'] ?? ''));
    $name       = trim((string)($_POST['name'] ?? ''));
    $contact    = trim((string)($_POST['contact'] ?? ''));
    $repName    = trim((string)($_POST['representativename'] ?? ''));
    $repContact = trim((string)($_POST['representativecontact'] ?? ''));
    $address    = trim((string)($_POST['address'] ?? ''));

    if (!in_array($type, DT_CUSTOMER_TYPES, true)) {
        throw new DtFail('Select a valid customer type.', false, 'customertype');
    }
    if ($name === '') {
        throw new DtFail(($type === 'Corporate' ? 'Company name' : 'Customer name') . ' is required.', false, 'name');
    }
    if (strcasecmp($name, BF_WALKIN_NAME) === 0) {
        throw new DtFail('The name "' . BF_WALKIN_NAME . '" is reserved. Choose another name.', false, 'name');
    }
    if (mb_strlen($name) > DT_MAX_NAME) {
        throw new DtFail('One of the fields is too long.', false, 'name');
    }
    if (mb_strlen($contact) > DT_MAX_CONTACT) {
        throw new DtFail('One of the fields is too long.', false, 'contact');
    }
    if (mb_strlen($repName) > DT_MAX_REP_NAME) {
        throw new DtFail('One of the fields is too long.', false, 'representativename');
    }
    if (mb_strlen($repContact) > DT_MAX_REP_CONTACT) {
        throw new DtFail('One of the fields is too long.', false, 'representativecontact');
    }
    if (mb_strlen($address) > DT_MAX_ADDRESS) {
        throw new DtFail('One of the fields is too long.', false, 'address');
    }

    $isCorp = $type === 'Corporate';

    return [
        'type'       => $type,
        'name'       => $name,
        'contact'    => $contact === '' ? null : $contact,
        'repname'    => ($isCorp && $repName !== '') ? $repName : null,
        'repcontact' => ($isCorp && $repContact !== '') ? $repContact : null,
        'address'    => $address === '' ? null : $address,
    ];
}

/** Quick add of a customer (Individual or Corporate) from the Sale and Quotation modals. Needs People > Customers permission. */
function dt_act_customersave_v5(PDO $pdo): array
{
    if (!dt_has_permission(6, 1)) {
        throw new DtFail('You do not have permission to add customers.');
    }
    $d = dt_read_customer_input_v5();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        dt_q(
            $pdo,
            'INSERT INTO customers (name, customertype, companycontact, representativename, representativecontact, address)
             VALUES (:n, :t, :c, :rn, :rc, :a)',
            ['n' => $d['name'], 't' => $d['type'], 'c' => $d['contact'], 'rn' => $d['repname'], 'rc' => $d['repcontact'], 'a' => $d['address']]
        );
        $id = (int)$pdo->lastInsertId();
        dt_log_purchase($pdo, 'Add', 'Customer added: ' . $d['name'] . ' (' . $d['type'] . ')');

        return ['success' => true, 'message' => 'Customer added successfully.', 'row' => ['customerid' => $id, 'name' => $d['name'], 'customertype' => $d['type']]];
    });
}

/** Quick add of a supplier from the Purchase modal ("None" is reserved, duplicate names allowed). */
function dt_act_suppliersave_v3(PDO $pdo): array
{
    $name    = trim((string)($_POST['name'] ?? ''));
    $contact = trim((string)($_POST['contact'] ?? ''));
    $address = trim((string)($_POST['address'] ?? ''));
    if ($name === '') {
        throw new DtFail('Supplier name is required.', false, 'name');
    }
    if (mb_strlen($name) > DT_MAX_NAME) {
        throw new DtFail('Supplier name is too long (maximum ' . DT_MAX_NAME . ' characters).', false, 'name');
    }
    if (strcasecmp($name, BF_NO_SUPPLIER_NAME) === 0) {
        throw new DtFail('The name "' . BF_NO_SUPPLIER_NAME . '" is reserved. Choose another name.', false, 'name');
    }
    if (mb_strlen($contact) > DT_MAX_CONTACT) {
        throw new DtFail('Contact is too long (maximum ' . DT_MAX_CONTACT . ' characters).', false, 'contact');
    }
    if (mb_strlen($address) > DT_MAX_ADDRESS) {
        throw new DtFail('Address is too long (maximum ' . DT_MAX_ADDRESS . ' characters).', false, 'address');
    }

    return dt_transaction(static function (PDO $pdo) use ($name, $contact, $address): array {
        dt_q($pdo, 'INSERT INTO suppliers (name, contact, address) VALUES (:n, :c, :a)', ['n' => $name, 'c' => $contact === '' ? null : $contact, 'a' => $address === '' ? null : $address]);
        $sid = (int)$pdo->lastInsertId();
        dt_log_purchase($pdo, 'Add', 'Supplier added: ' . $name);

        return ['success' => true, 'message' => 'Supplier added successfully.', 'row' => ['supplierid' => $sid, 'name' => $name]];
    });
}

/** Quick add of a product from the Purchase modal: stock, cost and price start at 0 (the purchase sets them). */
function dt_act_productquicksave_v3(PDO $pdo): array
{
    $name = trim((string)($_POST['name'] ?? ''));
    $pu   = trim((string)($_POST['purchaseunit'] ?? ''));
    $su   = trim((string)($_POST['salesunit'] ?? ''));
    if ($name === '') {
        throw new DtFail('Product name is required.', false, 'name');
    }
    if (mb_strlen($name) > DT_MAX_NAME) {
        throw new DtFail('Product name is too long (maximum ' . DT_MAX_NAME . ' characters).', false, 'name');
    }
    if ($pu === '' || mb_strlen($pu) > DT_MAX_UNIT) {
        throw new DtFail('Purchase unit is required (maximum ' . DT_MAX_UNIT . ' characters).', false, 'purchaseunit');
    }
    if ($su === '' || mb_strlen($su) > DT_MAX_UNIT) {
        throw new DtFail('Sales unit is required (maximum ' . DT_MAX_UNIT . ' characters).', false, 'salesunit');
    }
    $ratio = dt_minor_to_decimal(dt_parse_decimal(trim((string)($_POST['unitratio'] ?? '')), DT_FACTOR_INT_DIGITS, DT_FACTOR_SCALE, true, 'Unit ratio must be greater than 0, with up to 4 decimals.', 'unitratio'), DT_FACTOR_SCALE);

    return dt_transaction(static function (PDO $pdo) use ($name, $pu, $su, $ratio): array {
        $s = BF_PRODUCTS;
        dt_assert_unique_name_v2($pdo, $name, 0);
        dt_q(
            $pdo,
            "INSERT INTO `{$s['table']}` (`{$s['name']}`, `{$s['purchase']}`, `{$s['sales']}`, `{$s['ratio']}`, `{$s['stock']}`, `{$s['cost']}`, `{$s['price']}`, `{$s['expire']}`) VALUES (:n, :pu, :su, :r, 0, 0.00, 0.00, NULL)",
            ['n' => $name, 'pu' => $pu, 'su' => $su, 'r' => $ratio]
        );
        $pid = (int)$pdo->lastInsertId();
        dt_log_product($pdo, 'Add', 'Product added: ' . $name);

        return ['success' => true, 'message' => 'Product added successfully.', 'row' => [
            'productid' => $pid, 'name' => $name, 'purchaseunit' => $pu, 'salesunit' => $su, 'unitratio' => dt_trim_qty($ratio),
            'quantity' => 0, 'unitcost' => '0.00', 'unitprice' => '0.00',
        ]];
    });
}

/* ================================================================
 * v3 (EDIT 6): MODALS (quotation, quotations list, quotation view, purchases list, purchase view, delete)
 * ============================================================== */
function dt_modal_quotation_v3(): void
{
    ?>
  <div class="modal fade" id="quotationModal" tabindex="-1" role="dialog" aria-labelledby="quotationModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
      <form class="modal-content" id="quotationForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="quotationModalTitle">Make Quotation</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="form-grid sale-head">
            <div class="form-group">
              <label for="quCustomer">Customer <span class="req">*</span></label>
              <select class="form-control" id="quCustomer" required><option value="">Select customer</option></select>
              <div class="invalid-feedback">Customer is required.</div>
              <div class="mt-2" id="quWalkinWrap" hidden>
                <label for="quWalkinName">Walk-in name (optional)</label>
                <input type="text" class="form-control" id="quWalkinName" maxlength="<?= DT_MAX_WALKIN ?>">
                <div class="invalid-feedback">Walk-in name is too long.</div>
              </div>
            </div>
            <div class="form-group">
              <label for="quDate">Quotation Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="quDate" required>
              <div class="invalid-feedback">Quotation date must be a valid date.</div>
            </div>
            <div class="form-group">
              <label for="quValid">Valid Until</label>
              <input type="date" class="form-control" id="quValid">
              <div class="invalid-feedback">Valid until must be a valid date, not before the quotation date.</div>
            </div>
            <div class="form-group">
              <label for="quRef">Reference</label>
              <input type="text" class="form-control" id="quRef" maxlength="<?= DT_MAX_REFERENCE ?>">
              <div class="invalid-feedback">Reference is too long.</div>
            </div>
            <div class="form-group">
              <label for="quStatus">Status <span class="req">*</span></label>
              <select class="form-control" id="quStatus" required>
<?php foreach (DT_QUOTATION_STATUSES as $st): ?>
                <option value="<?= dt_e($st) ?>"><?= dt_e($st) ?></option>
<?php endforeach; ?>
              </select>
              <div class="invalid-feedback">Select a valid status.</div>
            </div>
            <div class="form-group">
              <label for="quNote">Note</label>
              <input type="text" class="form-control" id="quNote" maxlength="<?= DT_MAX_NOTE ?>">
              <div class="invalid-feedback">Note is too long.</div>
            </div>
          </div>
          <div class="lines-head">
            <h6 class="lines-title" id="quLinesHeading">Lines</h6>
            <button type="button" class="btn btn-primary btn-sm" id="btnAddQuoteLine"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add line</button>
          </div>
          <div class="table-scroll lines-scroll">
            <table class="table table-bordered lines-table" aria-labelledby="quLinesHeading">
              <thead><tr><th>Product</th><th style="width:140px">Quantity</th><th style="width:150px">Unit Price ($)</th><th style="width:150px" class="text-right">Line Total</th><th style="width:56px" class="text-center"><span class="sr-only">Remove</span></th></tr></thead>
              <tbody id="quLinesBody"></tbody>
            </table>
          </div>
          <div class="invalid-feedback d-block" id="quLinesFb" role="alert" hidden>Add at least one line.</div>
        </div>
        <div class="modal-footer">
          <div class="totals-box" aria-live="polite"><div>Grand total: <strong id="quGrandTotal">$0.00</strong></div></div>
          <button type="submit" class="btn btn-success btn-sm" id="btnSaveQuotation"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>

  <div class="modal fade" id="quotationsModal" tabindex="-1" role="dialog" aria-labelledby="quotationsModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="quotationsModalTitle">Quotations</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <table id="quotationsTable" class="table table-hover table-bordered">
            <thead><tr><th>#</th><th>Date</th><th>Customer</th><th>Reference</th><th>Valid until</th><th>Total</th><th>Status</th><th class="text-center">Action</th></tr></thead>
            <tbody></tbody>
          </table>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button></div>
      </div>
    </div>
  </div>

  <div class="modal fade" id="quotationViewModal" tabindex="-1" role="dialog" aria-labelledby="quotationViewTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="quotationViewTitle">Quotation</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="invoice-sheet">
            <div class="inv-head">
              <div class="inv-brand"><img id="qvLogo" alt="" hidden><div><div class="inv-farm" id="qvFarm"></div><div class="inv-co"></div></div></div>
              <div class="inv-title"><h2>QUOTATION #<span id="qvNo"></span></h2><div>Date: <strong id="qvDate"></strong></div></div>
            </div>
            <div class="inv-meta">
              <div><span class="lbl">Customer</span><br><strong id="qvCustomer"></strong></div>
              <div><span class="lbl">Reference</span><br><span id="qvRef"></span></div>
              <div><span class="lbl">Contact</span><br><span id="qvContact"></span></div>
              <div><span class="lbl">Address</span><br><span id="qvAddress"></span></div>
              <div><span class="lbl">Valid until</span><br><strong id="qvValid"></strong></div>
              <div><span class="lbl">Status</span><br><span class="badge" id="qvStatus"></span></div>
              <div><span class="lbl">Note</span><br><span id="qvNote"></span></div>
            </div>
            <div class="table-scroll">
              <table class="table table-bordered" aria-label="Quotation lines">
                <thead><tr><th>#</th><th>Product</th><th class="text-right">Quantity</th><th class="text-right">Unit Price</th><th class="text-right">Line total</th></tr></thead>
                <tbody id="qvLines"></tbody>
              </table>
            </div>
            <div class="inv-totals"><div class="inv-row grand"><span>Total</span><strong id="qvTotal"></strong></div></div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" id="btnQvPrint"><i class="fas fa-print mr-1" aria-hidden="true"></i> Print</button>
          <button type="button" class="btn btn-primary btn-sm" id="btnQvEdit"><i class="fas fa-edit mr-1" aria-hidden="true"></i> Edit</button>
          <button type="button" class="btn btn-danger btn-sm" id="btnQvDelete"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete</button>
          <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button>
        </div>
      </div>
    </div>
  </div>

  <div class="modal fade" id="purchasesModal" tabindex="-1" role="dialog" aria-labelledby="purchasesModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="purchasesModalTitle">Purchases</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <table id="purchasesTable" class="table table-hover table-bordered">
            <thead><tr><th>#</th><th>Date</th><th>Supplier</th><th>Reference</th><th>Total</th><th>Paid</th><th>Balance due</th><th>Status</th><th class="text-center">Action</th></tr></thead>
            <tbody></tbody>
          </table>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button></div>
      </div>
    </div>
  </div>

  <div class="modal fade" id="purchaseViewModal" tabindex="-1" role="dialog" aria-labelledby="purchaseViewTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="purchaseViewTitle">Purchase</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="invoice-sheet">
            <div class="inv-head">
              <div class="inv-brand"><img id="pvLogo" alt="" hidden><div><div class="inv-farm" id="pvFarm"></div><div class="inv-co"></div></div></div>
              <div class="inv-title"><h2>PURCHASE #<span id="pvNo"></span></h2><div>Date: <strong id="pvDate"></strong></div></div>
            </div>
            <div class="inv-meta">
              <div><span class="lbl">Supplier</span><br><strong id="pvSupplier"></strong></div>
              <div><span class="lbl">Reference</span><br><span id="pvRef"></span></div>
              <div><span class="lbl">Paid from account</span><br><span id="pvAccount"></span></div>
              <div><span class="lbl">Note</span><br><span id="pvNote"></span></div>
            </div>
            <div class="table-scroll">
              <table class="table table-bordered" aria-label="Purchase lines">
                <thead><tr><th>#</th><th>Product</th><th class="text-right">Quantity</th><th class="text-right">Stock added</th><th class="text-right">Unit Cost</th><th class="text-right">Total Cost</th></tr></thead>
                <tbody id="pvLines"></tbody>
              </table>
            </div>
            <div class="inv-totals">
              <div class="inv-row"><span>Total Cost</span><span id="pvTotal"></span></div>
              <div class="inv-row"><span>Paid</span><span id="pvPaid"></span></div>
              <div class="inv-row grand"><span>Balance due</span><span><strong id="pvBalance"></strong> <span class="badge" id="pvStatus"></span></span></div>
            </div>
          </div>
          <p class="helper-line no-print mt-2" id="pvHelp"></p>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" id="btnPvPrint"><i class="fas fa-print mr-1" aria-hidden="true"></i> Print</button>
          <button type="button" class="btn btn-primary btn-sm" id="btnPvEdit"><i class="fas fa-edit mr-1" aria-hidden="true"></i> Edit</button>
          <button type="button" class="btn btn-danger btn-sm" id="btnPvDelete"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete</button>
          <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button>
        </div>
      </div>
    </div>
  </div>

  <div class="modal fade" id="docDeleteModal" tabindex="-1" role="dialog" aria-labelledby="docDeleteTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="docDeleteTitle">Confirm Delete</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body"><p id="ddText"></p><p class="helper-line mt-2" id="ddHelp"></p></div>
        <div class="modal-footer">
          <button type="button" class="btn btn-danger btn-sm" id="btnConfirmDocDelete"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete</button>
          <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </div>
    </div>
  </div>
<?php
}

/** Old dispatcher (old handlers), never called. */
function dt_handle_post_old(): never
{
    if (!dt_csrf_valid($_POST['csrf_token'] ?? null)) {
        dt_json(dt_fail('Invalid security token. Refresh the page.'), 403);
    }

    $handlers = [
        'list'            => 'dt_act_list',
        'save'            => 'dt_act_save',
        'delete'          => 'dt_act_delete',
        'purchaselookups' => 'dt_act_purchaselookups',
        'purchasesave'    => 'dt_act_purchasesave',
    ];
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
        dt_log_error('[products ' . $action . '] ' . dt_describe_throwable($e));
        if ($e->getCode() === '23000' && $action === 'delete') {
            dt_json(['success' => false, 'blocked' => true, 'message' => 'Cannot delete: the product is used in other records.']);
        }
        if ($e->getCode() === '23000' && $action === 'save') {
            dt_json(['success' => false, 'field' => 'name', 'message' => 'A product with this name already exists.']);
        }
        if ($e->getCode() === '23000' && $action === 'purchasesave') {
            dt_json(dt_fail('Cannot save: a supplier, account or product of this purchase is missing or in use.'));
        }
        dt_json(dt_fail('Server error. Please try again.'), 500);
    } catch (Throwable $e) {
        dt_log_error('[products ' . $action . '] ' . dt_describe_throwable($e));
        dt_json(dt_fail('Server error. Please try again.'), 500);
    }
}

/* ================================================================
 * 5. HTML SHELL (same look as livestock.php): CSS, head, topbar, sidebar, footer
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
.table-scroll { overflow-x: auto; scrollbar-width: none; -ms-overflow-style: none; }
.table-scroll::-webkit-scrollbar { display: none; }

/* ===== Cards ===== */
.card {
    background: #ffffff; min-width: 0; border: 0; border-radius: 0;
    box-shadow: 0 -3px 31px 0 rgba(0, 0, 0, 0.04), 0 6px 20px 0 rgba(0, 0, 0, 0.03);
}
.card-body { padding: 20px; }
.card-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 14px; }
.card-actions { display: flex; flex-wrap: wrap; gap: 8px; }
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
.btn-info { background: var(--info); border-color: var(--info); color: #ffffff; }
.btn-info:hover, .btn-info:focus { background: #174a78; border-color: #174a78; color: #ffffff; box-shadow: none; }
.btn-info:disabled { background: var(--info); border-color: var(--info); color: #ffffff; opacity: .6; }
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
.form-control.is-invalid { border-color: var(--danger); background-image: none; padding-right: 10px; }
.form-control.is-invalid:focus { box-shadow: 0 0 0 2px rgba(157, 29, 34, 0.3); }
.invalid-feedback { color: var(--danger); font-size: 13px; font-weight: 500; }
label { color: var(--heading); font-weight: 500; font-size: 14px; }
label .req { color: var(--danger); }

/* ===== Badges ===== */
.badge { display: inline-block; padding: 2px 8px; font-size: 12.5px; font-weight: 600; line-height: 1.5; color: #ffffff; background: var(--muted); border-radius: 0; }
.badge.st-active { background: var(--brand-accent-dark); }
.badge.st-inactive { background: #6c757d; }
.badge.st-expired { background: var(--danger); }
.badge.st-soon { background: var(--warning); }

/* ===== Modals ===== */
.modal-content { border: 0; border-radius: 0; box-shadow: 0 8px 24px rgba(0, 0, 0, 0.25); }
.modal-header { background: var(--brand-primary); color: #ffffff; border-radius: 0; border-bottom: 0; padding: 10px 20px; }
.modal-header .modal-title { color: #ffffff; font-size: 16px; font-weight: 500; margin: 0; }
.modal-header .close { color: #ffffff; opacity: .9; text-shadow: none; }
.modal-header .close:hover { opacity: 1; color: #ffffff; }
.modal-footer { border-top: 1px solid var(--line); padding: 10px 20px; }
.form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 0 16px; }
.helper-line { margin-top: 4px; font-size: 13px; color: var(--muted); }
.totals-box { display: flex; flex-wrap: wrap; justify-content: flex-start; gap: 4px 24px; font-size: 14px; }
.totals-box strong { color: var(--brand-primary); }
.modal-footer .totals-box { margin-right: auto; }

/* ===== DataTable ===== */
#productsTable { width: 100% !important; font-size: 14px; }
#productsTable thead th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); white-space: nowrap; vertical-align: middle; font-weight: 600; padding-left: 5px; padding-right: 16px; }
#productsTable thead th.sorting_disabled { padding-right: 4px; }
#productsTable th.pin-expire, #productsTable td.pin-expire { position: static; }
#productsTable th.pin-action, #productsTable td.pin-action { position: static; white-space: nowrap; width: 80px; }
#productsTable thead th.pin-expire, #productsTable thead th.pin-action { background: var(--surface); z-index: 3; }
#productsTable tbody tr:hover td.pin-expire, #productsTable tbody tr:hover td.pin-action { background: #f1f9f4; }
#productsTable td { vertical-align: middle; white-space: nowrap; padding-left: 5px; padding-right: 5px; }
.table-bordered, .table-bordered td, .table-bordered th { border-color: var(--line); }
#productsTable_wrapper .table-scroll { overflow-x: visible; }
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
table.dataTable thead .sorting:before, table.dataTable thead .sorting:after { opacity: .3; right: 3px; font-size: 10px; }

/* ===== Lines tables, sale, invoice, manage ===== */
.modal-xl { max-width: min(1140px, 96vw); }
.lines-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin: 6px 0 8px; }
.lines-title { font-size: 15px; font-weight: 600; color: var(--brand-primary); }
.lines-table { min-width: 900px; margin-bottom: 0; font-size: 14px; }
.lines-table thead th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); white-space: nowrap; font-weight: 600; padding: 6px 8px; }
.lines-table td { vertical-align: top; padding: 6px 8px; }
.lines-table .form-control { height: 34px; padding: 4px 8px; font-size: 14px; }
.lines-table .num-cell { text-align: right; white-space: nowrap; padding-top: 12px; }
.lines-scroll { max-height: 42vh; overflow: auto; border: 1px solid var(--line); }
.lines-scroll .lines-table thead th { position: sticky; top: 0; z-index: 2; box-shadow: 0 1px 0 var(--line); }
.sale-head { grid-template-columns: 1fr 1fr 1fr; }
@media (max-width: 767px) { .sale-head { grid-template-columns: 1fr 1fr; } }
@media (max-width: 575px) { .sale-head { grid-template-columns: 1fr; } }
.cust-pos { border: 1px solid var(--line); background: var(--surface); padding: 6px 10px; color: var(--text); }
.cust-pos .cp-nums { display: flex; flex-wrap: wrap; gap: 2px 14px; margin-top: 4px; }
.cust-pos .cp-nums strong { color: var(--heading); }
.badge.st-soon { background: var(--warning); }
#salesTable { width: 100% !important; font-size: 14px; }
#salesTable thead th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); font-weight: 600; }
#salesTable td { vertical-align: middle; padding: .5rem .4rem; }
#salesTable td:last-child { white-space: nowrap; font-size: 0; text-align: center; }
#salesTable td:last-child .act-btn { font-size: 13px; width: 28px; height: 28px; padding: 0; margin: 0 1px; display: inline-flex; align-items: center; justify-content: center; }
.invoice-sheet { position: relative; overflow: hidden; background: #ffffff; color: var(--text); }
.invoice-sheet > *:not(.inv-watermark) { position: relative; z-index: 1; }
.inv-watermark { position: absolute; z-index: 0; top: 50%; left: 50%; width: 60%; height: auto; transform: translate(-50%, -50%); opacity: .08; pointer-events: none; user-select: none; }
.inv-watermark-text { width: 90%; text-align: center; font-size: 56px; font-weight: 700; line-height: 1.1; color: var(--brand-primary); transform: translate(-50%, -50%) rotate(-30deg); }
@media print {
    * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .inv-watermark { position: fixed; }
    .invoice-sheet { overflow: visible; }
}
.inv-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: flex-start; gap: 12px; border-bottom: 3px solid var(--brand-primary); padding-bottom: 12px; margin-bottom: 14px; }
.inv-brand { display: flex; align-items: center; gap: 12px; }
.inv-brand img { height: 56px; width: auto; max-width: 160px; object-fit: contain; }
.inv-farm { font-size: 18px; font-weight: 600; color: var(--brand-primary); }
.inv-co { font-size: 13px; color: var(--muted); max-width: 360px; }
.inv-title { text-align: right; }
.inv-title h2 { font-size: 22px; font-weight: 600; color: var(--brand-primary); }
.inv-meta { display: grid; grid-template-columns: 1fr 1fr; gap: 10px 24px; margin-bottom: 14px; font-size: 14px; }
.inv-meta .lbl { color: var(--muted); font-size: 13px; }
.inv-totals { margin-left: auto; width: 100%; max-width: 380px; font-size: 14px; }
.inv-row { display: flex; justify-content: space-between; gap: 12px; padding: 4px 0; border-bottom: 1px solid var(--line); }
.inv-row.grand { font-weight: 600; color: var(--brand-primary); border-bottom: 2px solid var(--brand-primary); }
.inv-history { list-style: none; margin: 6px 0 0; padding: 0; font-size: 13.5px; }
.inv-history li { padding: 5px 0; border-bottom: 1px solid var(--line); }
@media print {
    body.invoice-open > *:not(#invoiceModal) { display: none !important; }
    body.invoice-open #invoiceModal { position: static !important; display: block !important; overflow: visible !important; }
    body.invoice-open #invoiceModal .modal-dialog { max-width: none !important; margin: 0 !important; }
    body.invoice-open #invoiceModal .modal-header, body.invoice-open #invoiceModal .modal-footer, body.invoice-open #invoiceModal .no-print { display: none !important; }
}
@media (max-width: 575px) { .inv-meta { grid-template-columns: 1fr; } .inv-title { text-align: left; } }
@page { size: A4; margin: 0; }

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
@media (max-width: 575px) { .user-name, .chev { display: none; } .form-grid { grid-template-columns: 1fr; } }
@media (max-width: 419px) { .topbar-left { display: none; } }
@media (prefers-reduced-motion: reduce) { *, *::before, *::after { transition: none !important; } }

/* ===== v3: quick add, quotations, purchases ===== */
.btn-quick-add { background: #ffffff; border: 1px solid var(--line); color: var(--brand-accent-dark); }
.btn-quick-add:hover { background: var(--surface); border-color: var(--brand-accent); color: var(--brand-accent-dark); }
.quick-panel { border-left: 3px solid var(--brand-accent); background: var(--surface); padding: 12px 14px; margin: 8px 0; }
.quick-title { font-size: 14px; font-weight: 600; color: var(--brand-primary); margin-bottom: 8px; }
.quick-grid { display: grid; grid-template-columns: 1fr 1fr 1fr 1fr; gap: 0 12px; }
.quick-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 4px; }
.badge.st-sent { background: var(--info); }
.line-warn { margin-top: 4px; font-size: 13px; font-weight: 500; color: var(--warning); }
#quotationsTable, #purchasesTable { width: 100% !important; font-size: 14px; }
#quotationsTable thead th, #purchasesTable thead th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); font-weight: 600; }
#quotationsTable td, #purchasesTable td { vertical-align: middle; padding: .5rem .4rem; }
#quotationsTable td:last-child, #purchasesTable td:last-child { white-space: nowrap; font-size: 0; text-align: center; }
#quotationsTable td:last-child .act-btn, #purchasesTable td:last-child .act-btn { font-size: 13px; width: 28px; height: 28px; padding: 0; margin: 0 1px; display: inline-flex; align-items: center; justify-content: center; }
@media (max-width: 767px) { .quick-grid { grid-template-columns: 1fr 1fr; } }
@media (max-width: 575px) { .quick-grid { grid-template-columns: 1fr; } }
@media print {
    body.qview-open > *:not(#quotationViewModal), body.pview-open > *:not(#purchaseViewModal) { display: none !important; }
    body.qview-open #quotationViewModal, body.pview-open #purchaseViewModal { position: static !important; display: block !important; overflow: visible !important; }
    body.qview-open #quotationViewModal .modal-dialog, body.pview-open #purchaseViewModal .modal-dialog { max-width: none !important; margin: 0 !important; }
    body.qview-open #quotationViewModal .modal-header, body.qview-open #quotationViewModal .modal-footer, body.qview-open #quotationViewModal .no-print,
    body.pview-open #purchaseViewModal .modal-header, body.pview-open #purchaseViewModal .modal-footer, body.pview-open #purchaseViewModal .no-print { display: none !important; }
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

  <!-- CDN: Poppins, Bootstrap 4.6, Font Awesome 5 (content icons), DataTables, Toastr -->
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&amp;display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
  <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap4.min.css">
  <link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.bootstrap4.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/2.1.4/toastr.min.css">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css">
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
        <?php foreach ($p['nav'] as [$key, $label, $icon, $page, $subs]): ?>
            <li>
                <?php if ($subs): ?>
                    <button type="button" class="nav-btn" data-sub title="<?= dt_e($label) ?>" aria-expanded="false" aria-controls="sub-<?= dt_e($key) ?>">
                        <?= dt_icon($icon) ?> <span><?= dt_e($label) ?></span><?= dt_icon('caret') ?>
                    </button>
                    <div class="sub" id="sub-<?= dt_e($key) ?>">
                        <?php foreach ($subs as [$subLabel, $subPage]): ?>
                            <a href="<?= dt_e($subPage) ?>"><span><?= dt_e($subLabel) ?></span></a>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <a href="<?= dt_e($page) ?>" title="<?= dt_e($label) ?>"<?= $key === 'products' ? ' class="active" aria-current="page"' : '' ?>>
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
 * Product list card (one flat header row, 11 plain columns).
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
                  <h2 class="header-title">Product List</h2>
                  <div class="card-actions">
                    <button type="button" class="btn btn-success btn-sm" id="btnPurchase"><i class="fas fa-shopping-cart mr-1" aria-hidden="true"></i> Purchase Product</button>
                    <?php if (dt_has_permission(8, 23)): ?>
                    <a class="btn btn-secondary btn-sm" href="productsreport.php"><i class="fas fa-chart-bar mr-1" aria-hidden="true"></i> Products Report</a>
                    <?php endif; ?>
                    <button type="button" class="btn btn-success btn-sm" id="btnPurchases"><i class="fas fa-list mr-1" aria-hidden="true"></i> Purchases</button>
                    <button type="button" class="btn btn-info btn-sm" id="btnSale"><i class="fas fa-cash-register mr-1" aria-hidden="true"></i> Add New Sale</button>
                    <button type="button" class="btn btn-info btn-sm" id="btnSales"><i class="fas fa-file-invoice-dollar mr-1" aria-hidden="true"></i> Sales</button>
                    <button type="button" class="btn btn-secondary btn-sm" id="btnQuotation"><i class="fas fa-file-alt mr-1" aria-hidden="true"></i> Make Quotation</button>
                    <button type="button" class="btn btn-secondary btn-sm" id="btnQuotations"><i class="fas fa-list-alt mr-1" aria-hidden="true"></i> Quotations</button>
                    <button type="button" class="btn btn-secondary btn-sm" id="btnAdjustments"><i class="fas fa-sliders-h mr-1" aria-hidden="true"></i> Adjustments</button>
                    <button type="button" class="btn btn-primary btn-sm" id="btnAdd"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add Product</button>
                  </div>
                </div>
                <table id="productsTable" class="table table-hover table-bordered">
                  <thead>
                    <tr>
                      <th>#</th>
                      <th>Product Name</th>
                      <th>Unit Cost</th>
                      <th>Unit Price</th>
                      <th>Quantity</th>
                      <th>Purchase Unit</th>
                      <th>Sales Unit</th>
                      <th>Unit Ratio</th>
                      <th class="pin-expire">Expire Date</th>
                      <th class="text-center pin-action">Action</th>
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

/** Old list view (wholesale / retail columns), never called. */
function dt_view_list_old(): void
{
    ?>
        <div class="row">
          <div class="col-12 mb-4">
            <div class="card">
              <div class="card-body">
                <div class="card-head">
                  <h2 class="header-title">Product List</h2>
                  <div class="card-actions">
                    <button type="button" class="btn btn-success btn-sm" id="btnPurchase"><i class="fas fa-shopping-cart mr-1" aria-hidden="true"></i> Purchase Product</button>
                    <button type="button" class="btn btn-primary btn-sm" id="btnAdd"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add Product</button>
                  </div>
                </div>

                <table id="productsTable" class="table table-hover table-bordered">
                  <thead>
                    <tr>
                      <th>#</th>
                      <th>Name</th>
                      <th>Unit Cost</th>
                      <th>Wholesale Price</th>
                      <th>Retail Price</th>
                      <th>Current Stock</th>
                      <th>Purchase Unit</th>
                      <th>Sales Unit</th>
                      <th>Conversion Factor</th>
                      <th class="pin-expire">Expire Date</th>
                      <th class="text-center pin-action">Action</th>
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
 * Add / edit product modal.
 *
 * @return void
 */
function dt_modal_product(): void
{
    ?>
  <div class="modal fade" id="productModal" tabindex="-1" role="dialog" aria-labelledby="productModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable" role="document">
      <form class="modal-content" id="productForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="productModalTitle">Add Product</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <input type="hidden" id="pId" value="0">
          <datalist id="unitList">
            <?php foreach (DT_UNIT_SUGGESTIONS as $unit): ?><option value="<?= dt_e($unit) ?>"></option><?php endforeach; ?>
          </datalist>
          <div class="form-grid">
            <div class="form-group">
              <label for="pName">Product Name <span class="req">*</span></label>
              <input type="text" class="form-control" id="pName" maxlength="<?= DT_MAX_NAME ?>" required>
              <div class="invalid-feedback">Product name is required.</div>
            </div>
            <div class="form-group">
              <label for="pPurchase">Purchase Unit <span class="req">*</span></label>
              <input type="text" class="form-control" id="pPurchase" list="unitList" maxlength="<?= DT_MAX_UNIT ?>" value="Carton" required>
              <div class="invalid-feedback">Purchase unit is required.</div>
            </div>
            <div class="form-group">
              <label for="pSales">Sales Unit <span class="req">*</span></label>
              <input type="text" class="form-control" id="pSales" list="unitList" maxlength="<?= DT_MAX_UNIT ?>" value="Piece" required>
              <div class="invalid-feedback">Sales unit is required.</div>
            </div>
            <div class="form-group">
              <label for="pRatio">Unit Ratio <span class="req">*</span></label>
              <input type="number" class="form-control" id="pRatio" min="0.0001" max="999999.9999" step="0.0001" inputmode="decimal" value="1" required>
              <div class="invalid-feedback">Unit ratio must be greater than 0, with up to 4 decimals (maximum 999,999.9999).</div>
              <div class="helper-line" id="pRatioHelp"></div>
            </div>
            <div class="form-group">
              <label for="pStock">Quantity (sales units)</label>
              <input type="number" class="form-control" id="pStock" min="0" max="<?= DT_MAX_STOCK ?>" step="1" inputmode="numeric" value="0">
              <div class="invalid-feedback">Enter a whole number from 0 to <?= number_format(DT_MAX_STOCK) ?>.</div>
            </div>
            <div class="form-group">
              <label for="pUnitCost">Unit Cost ($)</label>
              <input type="number" class="form-control" id="pUnitCost" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0">
              <div class="invalid-feedback">Unit cost must be 0 or more, with up to 2 decimals (maximum 9,999,999.99).</div>
            </div>
            <div class="form-group">
              <label for="pUnitPrice">Unit Price ($)</label>
              <input type="number" class="form-control" id="pUnitPrice" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0">
              <div class="invalid-feedback">Unit price must be 0 or more, with up to 2 decimals (maximum 9,999,999.99).</div>
            </div>
            <div class="form-group">
              <label for="pExpire">Expire Date</label>
              <input type="date" class="form-control" id="pExpire">
              <div class="invalid-feedback">Expire date must be a valid date.</div>
            </div>
          </div>
          <div id="pOpeningWrap" hidden>
            <div class="alert alert-info py-2 mb-3" id="pOpeningInfo" role="status" aria-live="polite"></div>
            <div class="form-grid">
              <div class="form-group">
                <label for="pOpeningDate">Opening Date <span class="req">*</span></label>
                <input type="date" class="form-control" id="pOpeningDate">
                <div class="invalid-feedback">Opening date must be a valid date.</div>
              </div>
              <div class="form-group">
                <label for="pInvAccount">Inventory Account (Debit) <span class="req">*</span></label>
                <select class="form-control" id="pInvAccount"><option value="">Select account</option></select>
                <div class="invalid-feedback">Select the Inventory (debit) account.</div>
              </div>
              <div class="form-group mb-0">
                <label for="pEquityAccount">Opening Balance / Revenue (Credit) <span class="req">*</span></label>
                <select class="form-control" id="pEquityAccount"><option value="">Select account</option></select>
                <div class="invalid-feedback">Select the Opening Balance / Revenue (credit) account.</div>
              </div>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="submit" class="btn btn-success btn-sm" id="btnSaveProduct"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
<?php
}

/** Old product modal (wholesale / retail), never called. */
function dt_modal_product_old(): void
{
    ?>
  <div class="modal fade" id="productModal" tabindex="-1" role="dialog" aria-labelledby="productModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg" role="document">
      <form class="modal-content" id="productForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="productModalTitle">Add Product</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <input type="hidden" id="pId" value="0">
          <datalist id="unitList">
            <?php foreach (DT_UNIT_SUGGESTIONS as $unit): ?>
              <option value="<?= dt_e($unit) ?>"></option>
            <?php endforeach; ?>
          </datalist>
          <div class="form-grid">
            <div class="form-group">
              <label for="pName">Name <span class="req">*</span></label>
              <input type="text" class="form-control" id="pName" maxlength="<?= DT_MAX_NAME ?>" required aria-describedby="pNameFb">
              <div class="invalid-feedback" id="pNameFb">Name is required.</div>
            </div>
            <div class="form-group">
              <label for="pUnitCost">Unit Cost ($)</label>
              <input type="number" class="form-control" id="pUnitCost" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0" aria-describedby="pUnitCostFb">
              <div class="invalid-feedback" id="pUnitCostFb">Unit cost must be 0 or more, with up to 2 decimals (maximum 9,999,999.99).</div>
            </div>
            <div class="form-group">
              <label for="pPurchase">Purchase Unit <span class="req">*</span></label>
              <input type="text" class="form-control" id="pPurchase" list="unitList" maxlength="<?= DT_MAX_UNIT ?>" value="Carton" required aria-describedby="pPurchaseFb">
              <div class="invalid-feedback" id="pPurchaseFb">Purchase unit is required.</div>
            </div>
            <div class="form-group">
              <label for="pSales">Sales Unit <span class="req">*</span></label>
              <input type="text" class="form-control" id="pSales" list="unitList" maxlength="<?= DT_MAX_UNIT ?>" value="Piece" required aria-describedby="pSalesFb">
              <div class="invalid-feedback" id="pSalesFb">Sales unit is required.</div>
            </div>
            <div class="form-group">
              <label for="pFactor">Conversion Factor <span class="req">*</span></label>
              <input type="number" class="form-control" id="pFactor" min="0.0001" max="999999.9999" step="0.0001" inputmode="decimal" value="1" required aria-describedby="pFactorHelp pFactorFb">
              <div class="helper-line" id="pFactorHelp"></div>
              <div class="invalid-feedback" id="pFactorFb">Conversion factor must be greater than 0, with up to 4 decimals (maximum 999,999.9999).</div>
            </div>
            <div class="form-group">
              <label for="pWholesale">Wholesale Price ($)</label>
              <input type="number" class="form-control" id="pWholesale" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0" aria-describedby="pWholesaleFb">
              <div class="invalid-feedback" id="pWholesaleFb">Wholesale price must be 0 or more, with up to 2 decimals (maximum 9,999,999.99).</div>
            </div>
            <div class="form-group">
              <label for="pRetail">Retail Price ($)</label>
              <input type="number" class="form-control" id="pRetail" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0" aria-describedby="pRetailFb">
              <div class="invalid-feedback" id="pRetailFb">Retail price must be 0 or more, with up to 2 decimals (maximum 9,999,999.99).</div>
            </div>
            <div class="form-group mb-0">
              <label for="pStock">Current Stock</label>
              <input type="number" class="form-control" id="pStock" min="0" max="<?= DT_MAX_STOCK ?>" step="1" inputmode="numeric" value="0" aria-describedby="pStockFb">
              <div class="invalid-feedback" id="pStockFb">Enter a whole number from 0 to <?= number_format(DT_MAX_STOCK) ?>.</div>
            </div>
            <div class="form-group mb-0">
              <label for="pExpire">Expire Date</label>
              <input type="date" class="form-control" id="pExpire" aria-describedby="pExpireFb">
              <div class="invalid-feedback" id="pExpireFb">Expire date must be a valid date.</div>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="submit" class="btn btn-success btn-sm" id="btnSaveProduct"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
<?php
}

/**
 * Purchase product modal (one product per purchase).
 *
 * @return void
 */
function dt_modal_purchase(): void
{
    ?>
  <div class="modal fade" id="purchaseModal" tabindex="-1" role="dialog" aria-labelledby="purchaseModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
      <form class="modal-content" id="purchaseForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="purchaseModalTitle">Purchase Product</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="form-grid sale-head">
            <div class="form-group">
              <label for="puSupplier">Supplier <span class="req">*</span></label>
              <select class="form-control" id="puSupplier" required><option value="">Select supplier</option></select>
              <div class="invalid-feedback">Supplier is required.</div>
              <div class="helper-line" id="puSupplierHelp"></div>
              <div class="helper-line cust-pos" id="puSupPos" aria-live="polite" hidden></div>
              <button type="button" class="btn btn-quick-add btn-sm mt-1" id="btnQspAdd"><i class="fas fa-plus mr-1" aria-hidden="true"></i> New supplier</button>
              <div class="quick-panel" id="qspPanel" hidden>
                <div class="quick-title">New supplier</div>
                <div class="form-group"><label for="qspName">Supplier name <span class="req">*</span></label>
                  <input type="text" class="form-control" id="qspName" maxlength="<?= DT_MAX_NAME ?>"><div class="invalid-feedback">Supplier name is required.</div></div>
                <div class="form-group"><label for="qspContact">Contact</label>
                  <input type="text" class="form-control" id="qspContact" maxlength="<?= DT_MAX_CONTACT ?>"><div class="invalid-feedback">Contact is too long.</div></div>
                <div class="form-group"><label for="qspAddress">Address</label>
                  <input type="text" class="form-control" id="qspAddress" maxlength="<?= DT_MAX_ADDRESS ?>"><div class="invalid-feedback">Address is too long.</div></div>
                <div class="quick-actions">
                  <button type="button" class="btn btn-success btn-sm btn-quick-save" id="btnQspSave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
                  <button type="button" class="btn btn-secondary btn-sm" id="btnQspCancel">Cancel</button>
                </div>
              </div>
            </div>
            <div class="form-group">
              <label for="puDate">Purchase Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="puDate" required>
              <div class="invalid-feedback">Purchase date must be a valid date.</div>
            </div>
            <div class="form-group">
              <label for="puRef">Reference</label>
              <input type="text" class="form-control" id="puRef" maxlength="<?= DT_MAX_REFERENCE ?>">
              <div class="invalid-feedback">Reference is too long.</div>
            </div>
            <div class="form-group">
              <label for="puPaid">Paid Amount ($)</label>
              <input type="number" class="form-control" id="puPaid" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0">
              <div class="invalid-feedback">Paid amount must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group">
              <label for="puAccount">Paid From Account <span class="req" id="puAccountReq" hidden>*</span></label>
              <select class="form-control" id="puAccount"><option value="">Select account</option></select>
              <div class="invalid-feedback">Select the account the payment came from.</div>
              <div class="helper-line" id="puAccountHelp" aria-live="polite"></div>
            </div>
            <div class="form-group">
              <label for="puPayable">Credit Account: Payable (unpaid part)</label>
              <select class="form-control" id="puPayable"><option value="">Select account</option></select>
              <div class="invalid-feedback">Select the Accounts Payable (credit) account for the unpaid part.</div>
            </div>
            <div class="form-group" style="grid-column: 1 / -1;">
              <label for="puNote">Note</label>
              <input type="text" class="form-control" id="puNote" maxlength="<?= DT_MAX_NOTE ?>">
              <div class="invalid-feedback">Note is too long.</div>
            </div>
          </div>
          <div class="lines-head">
            <h6 class="lines-title" id="puLinesHeading">Lines</h6>
            <button type="button" class="btn btn-quick-add btn-sm mr-1" id="btnQpdAdd"><i class="fas fa-plus mr-1" aria-hidden="true"></i> New product</button>
            <button type="button" class="btn btn-primary btn-sm" id="btnAddPurchaseLine"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add line</button>
          </div>
          <div class="table-scroll lines-scroll">
            <table class="table table-bordered lines-table" aria-labelledby="puLinesHeading">
              <thead>
                <tr><th>Product</th><th style="width:150px">Quantity</th><th style="width:150px">Unit Cost ($)</th><th style="width:150px">Total Cost ($)</th><th style="width:140px">Unit Price ($)</th><th style="width:56px" class="text-center"><span class="sr-only">Remove</span></th></tr>
              </thead>
              <tbody id="puLinesBody"></tbody>
            </table>
          </div>
          <div class="invalid-feedback d-block" id="puLinesFb" role="alert" hidden>Add at least one line.</div>
          <div class="quick-panel" id="qpdPanel" hidden>
            <div class="quick-title">New product (quantity, cost and price start at 0, this purchase sets them)</div>
            <div class="quick-grid">
              <div class="form-group"><label for="qpdName">Product name <span class="req">*</span></label>
                <input type="text" class="form-control" id="qpdName" maxlength="<?= DT_MAX_NAME ?>"><div class="invalid-feedback">Product name is required.</div></div>
              <div class="form-group"><label for="qpdPurchase">Purchase unit <span class="req">*</span></label>
                <input type="text" class="form-control" id="qpdPurchase" list="unitList" maxlength="<?= DT_MAX_UNIT ?>" value="Carton"><div class="invalid-feedback">Purchase unit is required.</div></div>
              <div class="form-group"><label for="qpdSales">Sales unit <span class="req">*</span></label>
                <input type="text" class="form-control" id="qpdSales" list="unitList" maxlength="<?= DT_MAX_UNIT ?>" value="Piece"><div class="invalid-feedback">Sales unit is required.</div></div>
              <div class="form-group"><label for="qpdRatio">Unit ratio <span class="req">*</span></label>
                <input type="number" class="form-control" id="qpdRatio" min="0.0001" max="999999.9999" step="0.0001" inputmode="decimal" value="1"><div class="invalid-feedback">Unit ratio must be greater than 0, with up to 4 decimals.</div></div>
            </div>
            <div class="quick-actions">
              <button type="button" class="btn btn-success btn-sm btn-quick-save" id="btnQpdSave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
              <button type="button" class="btn btn-secondary btn-sm" id="btnQpdCancel">Cancel</button>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <div class="totals-box" aria-live="polite">
            <div>Total Cost: <strong id="puFootCost">$0.00</strong></div>
            <div>Paid: <strong id="puFootPaid">$0.00</strong></div>
            <div>Balance due: <strong id="puFootBalance">$0.00</strong></div>
          </div>
          <button type="submit" class="btn btn-success btn-sm" id="btnSavePurchase"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
<?php
}

/** Add New Sale modal: customer or walk-in, product lines, journal accounts. */
function dt_modal_sale(): void
{
    ?>
  <div class="modal fade" id="saleModal" tabindex="-1" role="dialog" aria-labelledby="saleModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
      <form class="modal-content" id="saleForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="saleModalTitle">Add New Sale</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="form-grid sale-head">
            <div class="form-group">
              <label for="saCustomer">Customer <span class="req">*</span></label>
              <select class="form-control" id="saCustomer" required><option value="">Select customer</option></select>
              <div class="invalid-feedback">Customer is required.</div>
              <div class="helper-line cust-pos" id="saCustPos" aria-live="polite" hidden></div>
              <div class="mt-2" id="saWalkinWrap" hidden>
                <label for="saWalkinName">Walk-in name (optional)</label>
                <input type="text" class="form-control" id="saWalkinName" maxlength="<?= DT_MAX_WALKIN ?>">
                <div class="invalid-feedback">Walk-in name is too long.</div>
                <div class="helper-line">A walk-in sale must be paid in full.</div>
              </div>
            </div>
            <div class="form-group">
              <label for="saDate">Sale Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="saDate" required>
              <div class="invalid-feedback">Sale date must be a valid date.</div>
            </div>
            <div class="form-group">
              <label for="saRef">Reference</label>
              <input type="text" class="form-control" id="saRef" maxlength="<?= DT_MAX_REFERENCE ?>">
              <div class="invalid-feedback">Reference is too long.</div>
            </div>
            <div class="form-group">
              <label for="saRevenue">Credit Account: Sales Revenue <span class="req">*</span></label>
              <select class="form-control" id="saRevenue"><option value="">Select account</option></select>
              <div class="invalid-feedback">Select the Sales Revenue (credit) account.</div>
            </div>
            <div class="form-group">
              <label for="saReceivable">Debit Account: Receivable (unpaid part)</label>
              <select class="form-control" id="saReceivable"><option value="">Select account</option></select>
              <div class="invalid-feedback">Select the Accounts Receivable (debit) account.</div>
            </div>
            <div class="form-group">
              <label for="saCogs">Debit Account: Cost of Goods Sold</label>
              <select class="form-control" id="saCogs"><option value="">Select account</option></select>
              <div class="invalid-feedback">Select the Cost of Goods Sold (debit) account.</div>
            </div>
            <div class="form-group">
              <label for="saPaid">Paid Amount ($)</label>
              <input type="number" class="form-control" id="saPaid" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0">
              <div class="invalid-feedback">Paid amount must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group">
              <label for="saAccount">Receipt To Account <span class="req" id="saAccountReq" hidden>*</span></label>
              <select class="form-control" id="saAccount"><option value="">Select account</option></select>
              <div class="invalid-feedback">Select the account the money was received into.</div>
            </div>
            <div class="form-group">
              <label for="saNote">Note</label>
              <input type="text" class="form-control" id="saNote" maxlength="<?= DT_MAX_NOTE ?>">
              <div class="invalid-feedback">Note is too long.</div>
            </div>
          </div>
          <div class="lines-head">
            <h6 class="lines-title" id="saLinesHeading">Lines</h6>
            <button type="button" class="btn btn-primary btn-sm" id="btnAddSaleLine"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add line</button>
          </div>
          <div class="table-scroll lines-scroll">
            <table class="table table-bordered lines-table" aria-labelledby="saLinesHeading">
              <thead>
                <tr><th>Product</th><th style="width:140px">Quantity</th><th style="width:150px">Unit Price ($)</th><th style="width:150px" class="text-right">Line Total</th><th style="width:56px" class="text-center"><span class="sr-only">Remove</span></th></tr>
              </thead>
              <tbody id="saLinesBody"></tbody>
            </table>
          </div>
          <div class="invalid-feedback d-block" id="saLinesFb" role="alert" hidden>Add at least one line.</div>
        </div>
        <div class="modal-footer">
          <div class="totals-box" aria-live="polite">
            <div>Total: <strong id="saFootTotal">$0.00</strong></div>
            <div>Paid: <strong id="saFootPaid">$0.00</strong></div>
            <div>Balance due: <strong id="saFootBalance">$0.00</strong></div>
          </div>
          <button type="submit" class="btn btn-success btn-sm" id="btnSaveSale"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
<?php
}

/** Sales list modal. */
function dt_modal_sales(): void
{
    ?>
  <div class="modal fade" id="salesModal" tabindex="-1" role="dialog" aria-labelledby="salesModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="salesModalTitle">Sales</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <table id="salesTable" class="table table-hover table-bordered">
            <thead><tr><th>#</th><th>Date</th><th>Customer</th><th>Reference</th><th>Total</th><th>Returned</th><th>Refunded</th><th>Paid</th><th>Balance</th><th class="text-center">Action</th></tr></thead>
            <tbody></tbody>
          </table>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button></div>
      </div>
    </div>
  </div>
<?php
}

/** Invoice modal: printable invoice, history of returns and refunds, Make Return, Make Refund, Delete. */
function dt_modal_invoice(): void
{
    ?>
  <div class="modal fade" id="invoiceModal" tabindex="-1" role="dialog" aria-labelledby="invoiceModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="invoiceModalTitle">Invoice</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="invoice-sheet" id="invoiceSheet">
            <div class="inv-head">
              <div class="inv-brand"><img id="invLogo" alt="" hidden><div><div class="inv-farm" id="invFarm"></div><div class="inv-co"></div></div></div>
              <div class="inv-title"><h2>INVOICE #<span id="invNo"></span></h2><div>Date: <strong id="invDate"></strong></div></div>
            </div>
            <div class="inv-meta">
              <div><span class="lbl">Customer</span><br><strong id="invCustomer"></strong></div>
              <div><span class="lbl">Reference</span><br><span id="invRef"></span></div>
              <div><span class="lbl">Contact</span><br><span id="invContact"></span></div>
              <div><span class="lbl">Address</span><br><span id="invAddress"></span></div>
              <div><span class="lbl">Note</span><br><span id="invNote"></span></div>
            </div>
            <div class="table-scroll">
              <table class="table table-bordered" aria-label="Invoice lines">
                <thead><tr><th>#</th><th>Product</th><th class="text-right">Quantity</th><th class="text-right">Unit Price</th><th class="text-right">Line total</th></tr></thead>
                <tbody id="invLines"></tbody>
              </table>
            </div>
            <div class="inv-totals" aria-live="polite">
              <div class="inv-row"><span>Total</span><span id="invTotal"></span></div>
              <div class="inv-row"><span>Returned</span><span id="invReturned"></span></div>
              <div class="inv-row"><span>Net total</span><strong id="invNet"></strong></div>
              <div class="inv-row"><span>Paid</span><span id="invPaid"></span></div>
              <div class="inv-row"><span>Refunded</span><span id="invRefunded"></span></div>
              <div class="inv-row grand"><span id="invBalLabel">Balance due</span><span><strong id="invBalance"></strong> <span class="badge" id="invStatus"></span></span></div>
            </div>
            <h6 class="lines-title mt-3">Returns and refunds</h6>
            <ul class="inv-history" id="invHistory"></ul>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" id="btnInvPrint"><i class="fas fa-print mr-1" aria-hidden="true"></i> Print</button>
          <button type="button" class="btn btn-secondary btn-sm" id="btnInvEdit"><i class="fas fa-edit mr-1" aria-hidden="true"></i> Edit</button>
          <button type="button" class="btn btn-primary btn-sm" id="btnInvReturn"><i class="fas fa-undo mr-1" aria-hidden="true"></i> Make Return</button>
          <button type="button" class="btn btn-success btn-sm" id="btnInvRefund"><i class="fas fa-hand-holding-usd mr-1" aria-hidden="true"></i> Make Refund</button>
          <button type="button" class="btn btn-danger btn-sm" id="btnInvDelete"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete Invoice</button>
          <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button>
        </div>
      </div>
    </div>
  </div>
<?php
}

/** Make return modal. */
function dt_modal_return(): void
{
    ?>
  <div class="modal fade" id="returnModal" tabindex="-1" role="dialog" aria-labelledby="returnModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
      <form class="modal-content" id="returnForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="returnModalTitle">Make Return</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <p class="helper-line mb-3" id="reInfo" aria-live="polite"></p>
          <div class="form-grid">
            <div class="form-group">
              <label for="reDate">Return Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="reDate" required>
              <div class="invalid-feedback">Return date must be a valid date, not before the invoice date.</div>
            </div>
            <div class="form-group">
              <label for="reNote">Note</label>
              <input type="text" class="form-control" id="reNote" maxlength="<?= DT_MAX_NOTE ?>">
              <div class="invalid-feedback">Note is too long.</div>
            </div>
          </div>
          <div class="table-scroll">
            <table class="table table-bordered lines-table" style="min-width:760px">
              <thead><tr><th>Product</th><th class="text-right">Sold</th><th class="text-right">Already returned</th><th class="text-right">Returnable</th><th style="width:150px">Return quantity</th><th class="text-right">Unit Price</th><th class="text-right">Line total</th></tr></thead>
              <tbody id="reLinesBody"></tbody>
            </table>
          </div>
          <div class="invalid-feedback d-block" id="reLinesFb" role="alert" hidden>Enter a quantity to return on at least one line.</div>
        </div>
        <div class="modal-footer">
          <div class="totals-box" aria-live="polite">
            <div>Return total: <strong id="reFootReturn">$0.00</strong></div>
            <div>New net total: <strong id="reFootNet">$0.00</strong></div>
          </div>
          <button type="submit" class="btn btn-success btn-sm" id="btnSaveReturn"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
<?php
}

/** Make refund modal. */
function dt_modal_refund(): void
{
    ?>
  <div class="modal fade" id="refundModal" tabindex="-1" role="dialog" aria-labelledby="refundModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable" role="document">
      <form class="modal-content" id="refundForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="refundModalTitle">Make Refund</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <p class="helper-line mb-3" id="rfInfo" aria-live="polite"></p>
          <div class="form-grid">
            <div class="form-group">
              <label for="rfDate">Refund Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="rfDate" required>
              <div class="invalid-feedback">Refund date must be a valid date, not before the invoice date.</div>
            </div>
            <div class="form-group">
              <label for="rfReturn">Return</label>
              <select class="form-control" id="rfReturn"><option value="0">No return</option></select>
              <div class="invalid-feedback">The selected return does not belong to this invoice.</div>
            </div>
            <div class="form-group">
              <label for="rfAmount">Amount ($) <span class="req">*</span></label>
              <input type="number" class="form-control" id="rfAmount" min="0.01" max="999999999.99" step="0.01" inputmode="decimal" required>
              <div class="invalid-feedback">Amount must be greater than 0, with up to 2 decimals.</div>
              <div class="helper-line" id="rfAmountHelp" aria-live="polite"></div>
            </div>
            <div class="form-group">
              <label for="rfAccount">Paid From Account <span class="req">*</span></label>
              <select class="form-control" id="rfAccount" required><option value="">Select account</option></select>
              <div class="invalid-feedback">Select the account the refund is paid from.</div>
              <div class="helper-line" id="rfAccountHelp" aria-live="polite"></div>
            </div>
            <div class="form-group" style="grid-column: 1 / -1;">
              <label for="rfNote">Note</label>
              <input type="text" class="form-control" id="rfNote" maxlength="<?= DT_MAX_NOTE ?>">
              <div class="invalid-feedback">Note is too long.</div>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="submit" class="btn btn-success btn-sm" id="btnSaveRefund"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
<?php
}

/** Delete invoice confirmation modal. */
function dt_modal_invoicedelete(): void
{
    ?>
  <div class="modal fade" id="invDeleteModal" tabindex="-1" role="dialog" aria-labelledby="invDeleteModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="invDeleteModalTitle">Delete Invoice</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <p>Delete invoice <b id="idInvNo"></b> of <b id="idInvCustomer"></b>? This cannot be undone.</p>
          <p class="helper-line mt-2">The products go back into stock. Its returns, refunds, receipt and journal entries are removed.</p>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-danger btn-sm" id="btnConfirmInvDelete"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete</button>
          <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </div>
    </div>
  </div>
<?php
}

/** Old purchase modal (one line, unitprice), never called. */
function dt_modal_purchase_old(): void
{
    ?>
  <div class="modal fade" id="purchaseModal" tabindex="-1" role="dialog" aria-labelledby="purchaseModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable" role="document">
      <form class="modal-content" id="purchaseForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="purchaseModalTitle">Purchase Product</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="form-grid">
            <div class="form-group">
              <label for="puSupplier">Supplier <span class="req">*</span></label>
              <select class="form-control" id="puSupplier" required aria-label="Supplier" aria-describedby="puSupplierFb">
                <option value="">Select supplier</option>
              </select>
              <div class="invalid-feedback" id="puSupplierFb">Supplier is required.</div>
            </div>
            <div class="form-group">
              <label for="puDate">Purchase Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="puDate" required aria-label="Purchase date" aria-describedby="puDateFb">
              <div class="invalid-feedback" id="puDateFb">Purchase date must be a valid date.</div>
            </div>
            <div class="form-group">
              <label for="puRef">Reference</label>
              <input type="text" class="form-control" id="puRef" maxlength="<?= DT_MAX_REFERENCE ?>" aria-label="Reference" aria-describedby="puRefHelp puRefFb">
              <div class="helper-line" id="puRefHelp">Supplier invoice number.</div>
              <div class="invalid-feedback" id="puRefFb">Reference is too long.</div>
            </div>
            <div class="form-group">
              <label for="puProduct">Product <span class="req">*</span></label>
              <select class="form-control" id="puProduct" required aria-label="Product" aria-describedby="puProductHelp puProductFb">
                <option value="">Select product</option>
              </select>
              <div class="helper-line" id="puProductHelp" aria-live="polite"></div>
              <div class="invalid-feedback" id="puProductFb">Select a product.</div>
            </div>
            <div class="form-group">
              <label for="puQty">Quantity (<span id="puQtyUnit">purchase unit</span>) <span class="req">*</span></label>
              <input type="number" class="form-control" id="puQty" min="0.0001" max="999999.9999" step="0.0001" inputmode="decimal" required aria-label="Quantity in purchase units" aria-describedby="puQtyHelp puQtyFb">
              <div class="helper-line" id="puQtyHelp" aria-live="polite"></div>
              <div class="invalid-feedback" id="puQtyFb">Quantity must be greater than 0, with up to 4 decimals.</div>
            </div>
            <div class="form-group">
              <label for="puPrice">Price per <span id="puPriceUnit">purchase unit</span> ($) <span class="req">*</span></label>
              <input type="number" class="form-control" id="puPrice" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0" required aria-label="Price per purchase unit" aria-describedby="puPriceFb">
              <div class="invalid-feedback" id="puPriceFb">Price must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group">
              <label for="puTotal">Total</label>
              <input type="text" class="form-control" id="puTotal" value="$0.00" readonly aria-readonly="true" aria-label="Total">
            </div>
            <div class="form-group">
              <label for="puPaid">Paid Amount ($)</label>
              <input type="number" class="form-control" id="puPaid" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0" aria-label="Paid amount" aria-describedby="puPaidFb">
              <div class="invalid-feedback" id="puPaidFb">Paid amount must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group">
              <label for="puAccount">Paid From Account <span class="req" id="puAccountReq" hidden>*</span></label>
              <select class="form-control" id="puAccount" aria-label="Paid from account" aria-describedby="puAccountHelp puAccountFb">
                <option value="">Select account</option>
              </select>
              <div class="helper-line" id="puAccountHelp" aria-live="polite"></div>
              <div class="invalid-feedback" id="puAccountFb">Select the account the payment came from.</div>
            </div>
            <div class="form-group">
              <label for="puNote">Note</label>
              <input type="text" class="form-control" id="puNote" maxlength="<?= DT_MAX_NOTE ?>" aria-label="Note" aria-describedby="puNoteFb">
              <div class="invalid-feedback" id="puNoteFb">Note is too long.</div>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <div class="totals-box" aria-live="polite">
            <div>Total: <strong id="puFootTotal">$0.00</strong></div>
            <div>Paid: <strong id="puFootPaid">$0.00</strong></div>
            <div>Balance due: <strong id="puFootBalance">$0.00</strong></div>
          </div>
          <button type="submit" class="btn btn-success btn-sm" id="btnSavePurchase"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
<?php
}

/**
 * Delete product modal.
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
          <h5 class="modal-title" id="deleteModalTitle">Delete Product</h5>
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
 * 7. REQUEST FLOW
 * ============================================================== */

/* ================================================================
 * LOGIN REQUIRED (same as dashboard.php): signed-in user with the Products permission (menu 4, submenu 1).
 * dt_require_login()      -> anonymous = redirect to login.php (POST = JSON 401)
 * dt_require_permission() -> no Products permission = 403 page
 * Both run before anything is read from the database or printed.
 * ============================================================== */

dt_security_headers();

dt_require_login();
dt_require_permission(4, 1);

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

/**
 * Sidebar: same entries, links and permission ids as pages/dashboard.php (menu id + submenu id of every link).
 * Row: key, label, icon, menu id, page, submenu links (label, page, submenu id).
 * The sidebar only shows what the signed-in user may open (the first administrator sees everything).
 * ALL pages live flat in pages/, so every link is just a file name.
 *
 * Reports > Trial Balance (trialbalance.php, 8-22) must also be added to DT_ROUTES of db.php and to the catalog of pages/users.php.
 * Reports > Products Report (productsreport.php, 8-23) must also be in DT_ROUTES of db.php and in the catalog of pages/users.php (same as dashboard.php).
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

// Everything that needs the session has been read: release the session lock before rendering.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$page = [
    'nav' => $navigation, 'userMenu' => $userMenu, 'userName' => $userName, 'initial' => $initial,
    'agencyName' => $agencyName, 'logoUrl' => $logoUrl, 'logoutUrl' => $logoutUrl,
    'csrfField' => $csrfField, 'docTitle' => 'Products', 'heading' => 'Products',
    'sub' => 'Manage the products, units, prices and stock.',
];

/* ---------- Render ---------- */

const DT_CO_LOGO_RE = '#^uploads/company/[0-9a-f]{16}\.(png|jpg|webp)$#';

/** Company profile row for the invoice, quotation and purchase sheets (defaults when the row or table is missing). */
function dt_company_profile(string $defaultName): array
{
    $out = ['name' => $defaultName, 'phone' => '', 'email' => '', 'address' => '', 'logo' => ''];
    try {
        $row = dt_q(dt_pdo(), 'SELECT companyname, phone, email, address, logofile FROM companyprofile WHERE companyprofileid = 1')->fetch();
    } catch (Throwable $e) {
        dt_log_error('[company profile] ' . dt_describe_throwable($e));

        return $out;
    }
    if (!is_array($row)) {
        return $out;
    }
    $out['name']    = trim((string)$row['companyname']) !== '' ? (string)$row['companyname'] : $defaultName;
    $out['phone']   = (string)($row['phone'] ?? '');
    $out['email']   = (string)($row['email'] ?? '');
    $out['address'] = (string)($row['address'] ?? '');
    $rel            = (string)($row['logofile'] ?? '');
    if (preg_match(DT_CO_LOGO_RE, $rel) === 1 && is_file(__DIR__ . '/../' . $rel)) {
        $out['logo'] = '../uploads/company/' . rawurlencode(basename($rel));
    }

    return $out;
}

$co = dt_company_profile($agencyName);
dt_render_open($page);
dt_view_list();
dt_render_close();
dt_modal_product();
dt_modal_purchase();
dt_modal_sale();
dt_modal_sales();
dt_modal_invoice();
dt_modal_return();
dt_modal_refund();
dt_modal_invoicedelete();
dt_modal_delete();
dt_modal_quotation_v3();
dt_modal_padj();

$cfg       = ['csrf' => $csrf, 'self' => 'products.php', 'maxStock' => DT_MAX_STOCK, 'maxLines' => DT_MAX_LINES, 'farm' => $co['name'], 'logo' => $co['logo'] !== '' ? $co['logo'] : $logoUrl, 'phone' => $co['phone'], 'email' => $co['email'], 'address' => $co['address']];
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
<script nonce="<?= $n ?>" src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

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

<!-- ===================== Page JavaScript v2, part A: helpers, products, purchase ===================== -->
<script nonce="<?= $n ?>">
    /* ---------- Helpers (BigInt money, no floats) ---------- */
    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var RE_QTY4 = /^\d{1,6}(\.\d{1,4})?$/, RE_INT = /^\d{1,7}$/, RE_PRICE = /^\d{1,7}(\.\d{1,2})?$/, RE_PAID = /^\d{1,9}(\.\d{1,2})?$/;
    var MAX_TOTAL = 99999999999n;

    function pad2(n) { return (n < 10 ? '0' : '') + n; }
    function ymd(d) { return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate()); }
    function realDate(s) { return /^\d{4}-\d{2}-\d{2}$/.test(s) && ymd(new Date(s + 'T00:00:00')) === s; }
    function fmtInt(n) { return Number(n).toLocaleString('en-US'); }
    function fmtDate(s) { return s.substr(8, 2) + ' ' + MONTHS[parseInt(s.substr(5, 2), 10) - 1] + ' ' + s.substr(0, 4); }
    function toMinor(s, scale) { var p = String(s).split('.'); return BigInt(p[0]) * (10n ** BigInt(scale)) + BigInt((p[1] || '').padEnd(scale, '0')); }
    function toMinorSigned(s) { s = String(s == null ? '0' : s); var neg = s.charAt(0) === '-'; var m = toMinor(neg ? s.substring(1) : s, 2); return neg ? -m : m; }
    function minorMoney(m) {
      var neg = m < 0n, a = neg ? -m : m;
      return (neg ? '-' : '') + '$' + (a / 100n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',') + '.' + (a % 100n).toString().padStart(2, '0');
    }
    function moneyS(s) { return minorMoney(toMinorSigned(s)); }
    function validMoney(v) { return RE_PRICE.test(v); }

    /* Field marking: the feedback div is the sibling after the control */
    function mk($el, msg) {
      var $fb = $el.siblings('.invalid-feedback').first();
      if ($fb.length && msg) { if ($fb.data('d') === undefined) { $fb.data('d', $fb.text()); } $fb.text(msg); }
      $el.addClass('is-invalid').trigger('focus');
    }
    function clr(root) {
      $(root).find('.is-invalid').removeClass('is-invalid');
      $(root).find('.invalid-feedback').each(function () { var d = $(this).data('d'); if (d !== undefined) { $(this).text(d); } });
    }
    // Server error: header field map, or "lines:N:field" (cell class f-field), or "lines"
    function srvErr(map, body, fb, field, msg) {
      if (map[field]) { mk($(map[field]), msg); return; }
      var m = /^lines:(\d+):(\w+)$/.exec(field || '');
      if (m) { $(body + ' tr.line-row').eq(parseInt(m[1], 10) - 1).find('.f-' + m[2]).addClass('is-invalid').trigger('focus'); }
      if (m || field === 'lines') { $(fb).text(msg).prop('hidden', false); }
    }

    /* Journal accounts */
    var JA = { lists: { assets: [], liability: [], revenue: [], expense: [], inventory: [], receivable: [], payable: [], cogs: [], equity: [] }, defaults: {} };
    function jaTake(src) { if (src && src.jaccounts) { JA = src.jaccounts; } }
    function jaOpts(key, ph) {
      var h = '<option value="">' + esc(ph) + '</option>';
      $.each(JA.lists[key] || [], function (i, r) { h += '<option value="' + Number(r.accountid) + '">' + esc(r.code + ' ' + r.accountname) + '</option>'; });
      return h;
    }
    function jaSet(sel, wanted, fallback) {
      var $s = $(sel), v = String(Number(wanted) > 0 ? wanted : (Number(fallback) > 0 ? fallback : ''));
      $s.val(v); if ($s.val() === null) { $s.val(''); }
    }
    function jaFill(sel, key, ph, wanted, fallback) { $(sel).html(jaOpts(key, ph)); jaSet(sel, wanted, fallback); }

    /* One modal at a time (Bootstrap 4 cannot stack) */
    function showOnly(sel) {
      var $cur = $('.modal.show').not(sel);
      if (!$cur.length) { $(sel).modal('show'); return; }
      $cur.one('hidden.bs.modal', function () { $(sel).modal('show'); });
      $cur.modal('hide');
    }

    /* ---------- Products table ---------- */
    var exportCols = { columns: [0, 1, 2, 3, 4, 5, 6, 7, 8] };
    var table = $('#productsTable').DataTable({
      ajax: { url: URL_SELF, type: 'POST', data: function (d) { d.action = 'list'; d.csrf_token = CSRF; }, dataSrc: 'data',
              error: function (xhr) { if (window.console) { console.warn('products list failed (HTTP ' + (xhr && xhr.status) + ')'); } } },
      columns: [
        { data: 'productid' },
        { data: 'productname', render: function (d) { return esc(d); } },
        { data: 'unitcost', className: 'text-right', render: function (d, t) { return t === 'display' || t === 'filter' ? moneyS(d) : Number(toMinorSigned(d)); } },
        { data: 'unitprice', className: 'text-right', render: function (d, t) { return t === 'display' || t === 'filter' ? moneyS(d) : Number(toMinorSigned(d)); } },
        { data: 'quantity', className: 'text-right', render: function (d, t) { return t === 'display' ? fmtInt(d) : d; } },
        { data: 'purchaseunit', render: function (d) { return esc(d); } },
        { data: 'salesunit', render: function (d) { return esc(d); } },
        { data: 'unitratio', className: 'text-right' },
        { data: 'expiredate', className: 'pin-expire', render: function (d, t) {
            if (t === 'sort' || t === 'type') { return d === '' ? '9999-99-99' : d; }
            if (t !== 'display') { return d; }
            if (d === '') { return '\u2014'; }
            var now = new Date(), today = ymd(now), limit = ymd(new Date(now.getFullYear(), now.getMonth(), now.getDate() + 30)), text = esc(fmtDate(d));
            if (d < today) { return text + ' <span class="badge st-expired">Expired</span>'; }
            if (d <= limit) { return text + ' <span class="badge st-soon">Expires soon</span>'; }
            return text;
        } },
        { data: null, orderable: false, searchable: false, className: 'text-center pin-action', render: function () {
            return '' +
                   '<button type="button" class="btn btn-primary act-btn btn-edit" title="Edit" aria-label="Edit product"><i class="fas fa-edit" aria-hidden="true"></i></button> ' +
                   '<button type="button" class="btn btn-danger act-btn btn-del" title="Delete" aria-label="Delete product"><i class="fas fa-trash" aria-hidden="true"></i></button>';
        } }
      ],
      order: [[1, 'asc']], pageLength: 10, lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
      dom: "<'dt-top'<'dt-len'l><'dt-btns'B><'dt-find'f>><'table-scroll'tr><'row mt-2'<'col-md-5'i><'col-md-7'p>>",
      buttons: [
        { extend: 'copyHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-copy"></i> Copy', exportOptions: exportCols },
        { extend: 'csvHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-csv"></i> CSV', exportOptions: exportCols },
        { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', title: 'Products', exportOptions: exportCols },
        { extend: 'pdfHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF', title: 'Products', exportOptions: exportCols },
        { extend: 'print', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-print"></i> Print', title: 'Products', exportOptions: exportCols }
      ],
      language: { search: 'Search:', searchPlaceholder: 'Search product...', emptyTable: 'No products found' }
    });
    function rowData(el) { return table.row($(el).closest('tr')).data(); }

    /* ---------- Add / Edit product (with opening stock accounts) ---------- */
    var pdEditing = false, pdHadOpening = false, pdOpenQty = 0, pdOpenCost = '0.00', pdBusy = false;
    var PD_MAP = { productname: '#pName', purchaseunit: '#pPurchase', salesunit: '#pSales', unitratio: '#pRatio', quantity: '#pStock', unitcost: '#pUnitCost',
                   unitprice: '#pUnitPrice', expiredate: '#pExpire', openingdate: '#pOpeningDate', inventoryaccountid: '#pInvAccount', equityaccountid: '#pEquityAccount' };

    function pdValue() {
      if (pdEditing && pdHadOpening) { return BigInt(pdOpenQty) * toMinor(pdOpenCost, 2); }
      var s = $.trim($('#pStock').val()), c = $.trim($('#pUnitCost').val());
      return (/^\d+$/.test(s) && RE_PRICE.test(c)) ? BigInt(s) * toMinor(c, 2) : 0n;
    }
    function pdRefresh() {
      var v = pdValue(), none = !pdEditing || !pdHadOpening;
      $('#pOpeningWrap').prop('hidden', none);
      $('#pOpeningInfo').prop('hidden', !pdEditing && v <= 0n);
      $('#pOpeningInfo').text(pdEditing
        ? 'Opening entry: ' + minorMoney(v) + '. Changing the quantity does not change it. You can change the date and the accounts.'
        : (v > 0n ? 'Opening value (unit cost x quantity): ' + minorMoney(v) + '. Posted as Debit Inventory and Credit Opening Balance / Revenue on the opening date.' : ''));
      var r = $.trim($('#pRatio').val()) || '?';
      $('#pRatioHelp').text('1 ' + ($.trim($('#pPurchase').val()) || 'purchase unit') + ' = ' + r + ' ' + ($.trim($('#pSales').val()) || 'sales unit'));
    }
    $('#pStock, #pUnitCost, #pRatio, #pPurchase, #pSales').on('input', pdRefresh);
    $('#productForm').on('input change', 'input, select', function () { $(this).removeClass('is-invalid'); });

    function openProductModal(d) {
      if (pdBusy) { return; }
      pdBusy = true;
      api({ action: 'productlookups' }).done(function (lk) {
        if (!lk.success) { toastr.error(lk.message); return; }
        jaTake(lk.data);
        var op = d ? api({ action: 'openingget', productid: d.productid }) : $.Deferred().resolve({ success: true, data: { has: false, inv: 0, eq: 0 } }).promise();
        op.done(function (res) {
          if (!res.success) { return; }
          $('#productForm')[0].reset(); clr('#productForm');
          pdEditing = !!d; pdHadOpening = !!res.data.has; pdOpenQty = Number(res.data.qty || 0); pdOpenCost = String(res.data.cost || '0.00');
          $('#pStock, #pUnitCost, #pUnitPrice, #pExpire').closest('.form-group').prop('hidden', !d);
          $('#pId').val(d ? d.productid : 0);
          $('#pName').val(d ? d.productname : '');
          $('#pPurchase').val(d ? d.purchaseunit : 'Carton');
          $('#pSales').val(d ? d.salesunit : 'Piece');
          $('#pRatio').val(d ? d.unitratio : '1');
          $('#pStock').val(d ? d.quantity : 0);
          $('#pUnitCost').val(d ? d.unitcost : '0.00');
          $('#pUnitPrice').val(d ? d.unitprice : '0.00');
          $('#pExpire').val(d ? d.expiredate : '');
          $('#pOpeningDate').val(res.data.date || ymd(new Date()));
          jaFill('#pInvAccount', 'inventory', 'Select account', res.data.inv, d ? 0 : JA.defaults.inventory);
          jaFill('#pEquityAccount', 'equity', 'Select account', res.data.eq, d ? 0 : JA.defaults.equity);
          $('#productModalTitle').text(d ? 'Edit Product' : 'Add Product');
          pdRefresh();
          $('#productModal').modal('show');
        }).always(function () { pdBusy = false; });
      }).fail(function () { pdBusy = false; });
    }
    $('#btnAdd').on('click', function () { openProductModal(null); });
    $('#productsTable tbody').on('click', '.btn-edit', function () { openProductModal(rowData(this)); });
    $('#productModal').on('shown.bs.modal', function () { $('#pName').trigger('focus'); });

    $('#productForm').on('submit', function (e) {
      e.preventDefault(); clr('#productForm');
      var v = { name: $.trim($('#pName').val()), pu: $.trim($('#pPurchase').val()), su: $.trim($('#pSales').val()), ratio: $.trim($('#pRatio').val()),
                stock: $.trim($('#pStock').val()) || '0', cost: $.trim($('#pUnitCost').val()) || '0', price: $.trim($('#pUnitPrice').val()) || '0' };
      if (v.name === '') { mk($('#pName')); return; }
      if (v.pu === '') { mk($('#pPurchase')); return; }
      if (v.su === '') { mk($('#pSales')); return; }
      if (!RE_QTY4.test(v.ratio) || !/[1-9]/.test(v.ratio)) { mk($('#pRatio')); return; }
      if (!/^\d+$/.test(v.stock) || Number(v.stock) > CFG.maxStock) { mk($('#pStock')); return; }
      if (!validMoney(v.cost)) { mk($('#pUnitCost')); return; }
      if (!validMoney(v.price)) { mk($('#pUnitPrice')); return; }
      var inv = '', eq = '';
      if (pdValue() > 0n) {
        inv = $('#pInvAccount').val() || ''; eq = $('#pEquityAccount').val() || '';
        var need = !(pdEditing && !pdHadOpening) || inv !== '' || eq !== '';
        if (need && !realDate($.trim($('#pOpeningDate').val()))) { mk($('#pOpeningDate')); return; }
        if (need && inv === '') { mk($('#pInvAccount')); return; }
        if (need && eq === '') { mk($('#pEquityAccount')); return; }
      }
      var $btn = $('#btnSaveProduct').prop('disabled', true);
      api({ action: 'save', productid: $('#pId').val(), productname: v.name, purchaseunit: v.pu, salesunit: v.su, unitratio: v.ratio, quantity: v.stock,
            unitcost: v.cost, unitprice: v.price, expiredate: $.trim($('#pExpire').val()), inventoryaccountid: inv || 0, equityaccountid: eq || 0,
            openingdate: $.trim($('#pOpeningDate').val()) }).done(function (res) {
        if (res.success) { toastr.success(res.message); $('#productModal').modal('hide'); table.ajax.reload(null, false); return; }
        if (PD_MAP[res.field]) { mk($(PD_MAP[res.field]), res.message); }
        toastr.error(res.message);
      }).always(function () { $btn.prop('disabled', false); });
    });

    /* ---------- Delete product ---------- */
    var deleteId = 0;
    $('#productsTable tbody').on('click', '.btn-del', function () { var d = rowData(this); deleteId = d.productid; $('#delName').text(d.productname); $('#deleteModal').modal('show'); });
    $('#btnConfirmDelete').on('click', function () {
      var $btn = $(this).prop('disabled', true);
      api({ action: 'delete', productid: deleteId }).done(function (res) {
        $('#deleteModal').modal('hide');
        if (res.success) { toastr.success(res.message); table.ajax.reload(null, false); } else if (res.blocked) { toastr.warning(res.message); } else { toastr.error(res.message); }
      }).fail(function () { $('#deleteModal').modal('hide'); }).always(function () { $btn.prop('disabled', false); });
    });

    /* ================================================================
     * Purchase Product: many lines, Cost Each from the server, journal accounts
     * ============================================================== */
    var PL = { suppliers: [], products: [], accounts: [] }, PPROD = {}, PACC = {};
    var puSaving = false, puOpening = false, puSeq = 0, puCalcSeq = 0, puCalcTimer = null, puCalcOk = false, puCalcMsg = '', puBlocked = false;
    var PU_MAP = { supplierid: '#puSupplier', purchasedate: '#puDate', reference: '#puRef', paidamount: '#puPaid', paidfromaccountid: '#puAccount', payableaccountid: '#puPayable', note: '#puNote' };

    function puIndex() {
      PPROD = {}; PACC = {};
      $.each(PL.products || [], function (i, r) { PPROD[String(r.productid)] = r; });
      $.each(PL.accounts || [], function (i, r) { PACC[String(r.accountid)] = { balance: toMinorSigned(r.balance), label: r.code + ' ' + r.accountname }; });
    }
    function puProdOptions() {
      var h = '<option value="">Select product</option>';
      $.each(PL.products || [], function (i, r) { h += '<option value="' + Number(r.productid) + '">' + esc(r.name) + '</option>'; });
      return h;
    }
    function puLineHtml(seq) {
      return '<tr class="line-row" data-seq="' + seq + '">' +
        '<td><select class="form-control f-product pl-product" aria-label="Product"></select><div class="helper-line pl-help" aria-live="polite"></div>' +
          '<select class="form-control f-debit pl-debit mt-1" aria-label="Inventory account (debit)"></select></td>' +
        '<td><input type="number" class="form-control f-quantity pl-qty" min="0.0001" max="999999.9999" step="0.0001" inputmode="decimal" aria-label="Quantity in purchase units"><div class="helper-line pl-unit"></div></td>' +
        '<td><input type="number" class="form-control f-purchasecost pl-cost" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0" aria-label="Purchase cost"></td>' +
        '<td><input type="text" class="form-control pl-costeach" value="" readonly aria-readonly="true" aria-label="Cost each"></td>' +
        '<td><input type="number" class="form-control f-priceeach pl-price" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0" aria-label="Unit price"></td>' +
        '<td class="text-center"><button type="button" class="btn btn-danger act-btn btn-pl-remove" title="Remove line"><i class="fas fa-times" aria-hidden="true"></i></button></td></tr>';
    }
    function puVals($tr) { return { item: $tr.find('.pl-product').val() || '', debit: $tr.find('.pl-debit').val() || '', qty: $.trim($tr.find('.pl-qty').val()), cost: $.trim($tr.find('.pl-cost').val()), price: $.trim($tr.find('.pl-price').val()) }; }
    function puAddedOf(p, qty) { return (p && RE_QTY4.test(qty) && /[1-9]/.test(qty)) ? (toMinor(qty, 4) * toMinor(p.unitratio, 4) + 50000000n) / 100000000n : null; }

    function puAddLine(pid, qty, cost, price) {
      if ($('#puLinesBody tr.line-row').length >= CFG.maxLines) { toastr.warning('A purchase can have at most ' + CFG.maxLines + ' lines.'); return null; }
      var $tr = $(puLineHtml(++puSeq)).appendTo('#puLinesBody');
      $tr.find('.pl-product').html(puProdOptions());
      $tr.find('.pl-debit').html(jaOpts('inventory', 'Select inventory account'));
      jaSet($tr.find('.pl-debit'), 0, JA.defaults.inventory);
      if (pid && PPROD[String(pid)]) { $tr.find('.pl-product').val(String(pid)); $tr.find('.pl-price').val(PPROD[String(pid)].unitprice); }
      if (qty !== undefined) { $tr.find('.pl-qty').val(qty); }
      if (cost !== undefined) { $tr.find('.pl-cost').val(cost); }
      if (price !== undefined) { $tr.find('.pl-price').val(price); $tr.data('touched', true); }
      puRecalc();
      return $tr;
    }

    function puBalanceMessage(paid) {
      var acc = String($('#puAccount').val() || ''), a = PACC[acc];
      if (paid <= 0n || !a || paid <= a.balance) { return ''; }
      return 'Insufficient balance in ' + a.label + ': available ' + minorMoney(a.balance) + ', required ' + minorMoney(paid) + '.';
    }
    function puSaveState() { $('#btnSavePurchase').prop('disabled', puSaving || !puCalcOk || puBlocked); }

    function puCalcRequest(idx, payload, complete, paidRaw) {
      var seq = ++puCalcSeq;
      $.ajax({ url: URL_SELF, type: 'POST', dataType: 'json', data: { action: 'purchasecalc', csrf_token: CSRF, lines: JSON.stringify(payload), complete: complete ? 1 : 0, paidamount: paidRaw } })
        .done(function (res) {
          if (seq !== puCalcSeq) { return; }
          var $rows = $('#puLinesBody tr.line-row');
          if (res.success) {
            puCalcOk = complete; puCalcMsg = '';
            $.each(idx, function (j, r) { $rows.eq(r).find('.pl-costeach').val(moneyS(res.data.lines[j])); });
            if (complete) { $('#puFootCost').text(moneyS(res.data.purchasecost)); $('#puFootPaid').text(moneyS(res.data.paid)); $('#puFootBalance').text(moneyS(res.data.balance)); }
          } else { puCalcOk = false; puCalcMsg = res.message || ''; }
          puSaveState();
        })
        .fail(function () { if (seq === puCalcSeq) { puCalcOk = false; puCalcMsg = 'Cost each could not be calculated. Please try again.'; puSaveState(); } });
    }
    function puRecalc() {
      var paidRaw = $.trim($('#puPaid').val()) || '0', idx = [], payload = [], complete = true, sums = {};
      $('#puLinesBody tr.line-row').each(function (i) {
        var $tr = $(this), v = puVals($tr), p = PPROD[String(v.item)], added = puAddedOf(p, v.qty);
        $tr.find('.pl-unit').text(p ? '1 ' + p.purchaseunit + ' = ' + p.unitratio + ' ' + p.salesunit : '');
        if (p && added !== null) { sums[v.item] = (sums[v.item] || 0n) + added; }
        $tr.data('added', added);
        if (RE_QTY4.test(v.qty) && /[1-9]/.test(v.qty) && RE_PAID.test(v.cost)) { idx.push(i); payload.push({ quantity: v.qty, purchasecost: v.cost }); } else { complete = false; }
      });
      $('#puLinesBody tr.line-row').each(function () {
        var $tr = $(this), v = puVals($tr), p = PPROD[String(v.item)], a = $tr.data('added');
        $tr.find('.pl-help').text(p ? 'On hand: ' + fmtInt(p.quantity) + ' ' + p.salesunit + (a != null ? '. Adds ' + fmtInt(a) + ' ' + p.salesunit + '. After: ' + fmtInt(BigInt(p.quantity) + sums[v.item]) : '') : '');
      });
      var a = PACC[String($('#puAccount').val() || '')];
      $('#puAccountHelp').text(a ? 'Available balance: ' + minorMoney(a.balance) : '');
      var paidTyped = RE_PAID.test(paidRaw) && /[1-9]/.test(paidRaw);
      $('#puAccountReq').prop('hidden', !paidTyped);
      puBlocked = RE_PAID.test(paidRaw) && puBalanceMessage(toMinor(paidRaw, 2)) !== '';
      if (puBlocked) { $('#puPaid').addClass('is-invalid').siblings('.invalid-feedback').first().text(puBalanceMessage(toMinor(paidRaw, 2))); }
      else { $('#puPaid').removeClass('is-invalid'); }
      puCalcOk = false; $('#puLinesBody .pl-costeach').val(''); clearTimeout(puCalcTimer); puCalcSeq++;
      if (!payload.length) { $('#puFootCost, #puFootPaid, #puFootBalance').text('-'); puSaveState(); return; }
      puSaveState();
      puCalcTimer = setTimeout(function () { puCalcRequest(idx, payload, complete, paidRaw); }, 250);
    }

    $('#btnAddPurchaseLine').on('click', function () { $('#puLinesFb').prop('hidden', true); var $tr = puAddLine(0); if ($tr) { $tr.find('.pl-product').trigger('focus'); } });
    $('#puLinesBody').on('change', '.pl-product', function () {
      var $tr = $(this).closest('tr'), p = PPROD[String($(this).val() || '')];
      $(this).removeClass('is-invalid');
      if (p && !$tr.data('touched')) { $tr.find('.pl-price').val(p.unitprice); }
      puRecalc();
    });
    $('#puLinesBody').on('input', '.pl-price', function () { $(this).closest('tr').data('touched', true); });
    $('#puLinesBody').on('input change', '.pl-qty, .pl-cost, .pl-price, .pl-debit', function () { $(this).removeClass('is-invalid'); $('#puLinesFb').prop('hidden', true); puRecalc(); });
    $('#puLinesBody').on('click', '.btn-pl-remove', function () { $(this).closest('tr').remove(); if (!$('#puLinesBody tr.line-row').length) { puAddLine(0); } puRecalc(); });
    $('#puPaid').on('input', function () { $(this).removeClass('is-invalid'); puRecalc(); });
    $('#puAccount').on('change', function () { $(this).removeClass('is-invalid'); puRecalc(); });
    $('#puSupplier').on('change', function () { $(this).removeClass('is-invalid'); $('#puSupplierHelp').text($(this).val() === 'none' ? 'A purchase without a supplier must be paid in full.' : ''); });
    $('#puDate, #puRef, #puNote, #puPayable').on('input change', function () { $(this).removeClass('is-invalid'); });
    $('#purchaseModal').on('shown.bs.modal', function () { $('#puSupplier').trigger('focus'); });

    function puFill() {
      var s = '<option value="">Select supplier</option><option value="none">None (no supplier)</option>';
      $.each(PL.suppliers || [], function (i, r) { s += '<option value="' + Number(r.supplierid) + '">' + esc(r.name) + '</option>'; });
      $('#puSupplier').html(s);
      var a = '<option value="">Select account</option>';
      $.each(PL.accounts || [], function (i, r) { a += '<option value="' + Number(r.accountid) + '">' + esc(r.code + ' ' + r.accountname) + '</option>'; });
      $('#puAccount').html(a);
      puIndex(); jaTake(PL);
      jaFill('#puPayable', 'payable', 'Select account', 0, JA.defaults.payable);
    }
    function showPurchaseModal(productId) {
      $('#purchaseForm')[0].reset(); clr('#purchaseForm'); $('#puLinesBody').empty(); $('#puLinesFb').prop('hidden', true);
      puFill(); puSaving = false; puCalcOk = false;
      $('#puDate').val(ymd(new Date())); $('#puPaid').val('0'); $('#puSupplierHelp').text('');
      puAddLine(productId);
      $('#purchaseModal').modal('show');
    }
    function openPurchaseModal(productId) {
      if (puOpening) { return; }
      puOpening = true;
      api({ action: 'purchaselookups' }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        PL = res.data; showPurchaseModal(productId);
      }).always(function () { puOpening = false; });
    }
    $('#btnPurchase').on('click', function () { openPurchaseModal(0); });
    $('#productsTable tbody').on('click', '.btn-buy', function () { openPurchaseModal(rowData(this).productid); });

    function puValidate() {
      clr('#purchaseForm'); $('#puLinesFb').prop('hidden', true);
      var sup = String($('#puSupplier').val() || '');
      if (!sup) { mk($('#puSupplier')); return false; }
      if (!realDate($.trim($('#puDate').val()))) { mk($('#puDate')); return false; }
      var $rows = $('#puLinesBody tr.line-row');
      if (!$rows.length) { $('#puLinesFb').text('Add at least one line.').prop('hidden', false); return false; }
      var total = 0n, ok = true, sums = {};
      $rows.each(function () {
        var $tr = $(this), v = puVals($tr), p = PPROD[String(v.item)], bad = function (cls, msg) { $tr.find(cls).addClass('is-invalid').trigger('focus'); $('#puLinesFb').text(msg).prop('hidden', false); ok = false; return false; };
        if (!p) { return bad('.pl-product', 'Select a product on every line.'); }
        if (!v.debit) { return bad('.pl-debit', 'Select the inventory (debit) account on every line.'); }
        if (!RE_QTY4.test(v.qty) || !/[1-9]/.test(v.qty)) { return bad('.pl-qty', 'Quantity must be greater than 0, with up to 4 decimals.'); }
        var added = puAddedOf(p, v.qty);
        if (added < 1n) { return bad('.pl-qty', 'The quantity is too small: it adds less than 1 sales unit.'); }
        sums[v.item] = (sums[v.item] || 0n) + added;
        if (BigInt(p.quantity) + sums[v.item] > BigInt(CFG.maxStock)) { return bad('.pl-qty', 'Cannot purchase: ' + p.name + ' stock would exceed ' + fmtInt(CFG.maxStock) + '.'); }
        if (!RE_PAID.test(v.cost)) { return bad('.pl-cost', 'Purchase cost must be 0 or more, with up to 2 decimals.'); }
        if (!RE_PRICE.test(v.price)) { return bad('.pl-price', 'Unit price must be 0 or more, with up to 2 decimals.'); }
        total += toMinor(v.cost, 2);
      });
      if (!ok) { return false; }
      if (total > MAX_TOTAL) { $('#puLinesFb').text('The purchase total is too large.').prop('hidden', false); return false; }
      if (!puCalcOk) { $('#puLinesFb').text(puCalcMsg || 'Cost Each is still being calculated. Please wait.').prop('hidden', false); return false; }
      var paidRaw = $.trim($('#puPaid').val()) || '0';
      if (!RE_PAID.test(paidRaw)) { mk($('#puPaid')); return false; }
      var paid = toMinor(paidRaw, 2);
      if (paid > total) { mk($('#puPaid'), 'Paid amount cannot be more than the purchase cost.'); return false; }
      if (sup === 'none' && paid !== total) { mk($('#puPaid'), 'A purchase without a supplier must be paid in full.'); return false; }
      if (paid < total && !$('#puPayable').val()) { mk($('#puPayable')); return false; }
      if (paid > 0n && !$('#puAccount').val()) { mk($('#puAccount')); return false; }
      var bm = puBalanceMessage(paid);
      if (bm) { mk($('#puPaid'), bm); return false; }
      return true;
    }

    $('#purchaseForm').on('submit', function (e) {
      e.preventDefault();
      if (puSaving || !puValidate()) { return; }
      var lines = [];
      $('#puLinesBody tr.line-row').each(function () { var v = puVals($(this)); lines.push({ productid: v.item, quantity: v.qty, costeach: v.cost, priceeach: v.price, debitaccountid: v.debit }); });
      puSaving = true; $('#btnSavePurchase').prop('disabled', true);
      api({ action: 'purchasesave', supplierid: $('#puSupplier').val(), purchasedate: $.trim($('#puDate').val()), reference: $.trim($('#puRef').val()),
            paidamount: $.trim($('#puPaid').val()) || '0', paidfromaccountid: $('#puAccount').val() || 0, payableaccountid: $('#puPayable').val() || 0,
            note: $.trim($('#puNote').val()), lines: JSON.stringify(lines) }).done(function (res) {
        if (res.success) { toastr.success(res.message); $('#purchaseModal').modal('hide'); table.ajax.reload(null, false); return; }
        srvErr(PU_MAP, '#puLinesBody', '#puLinesFb', res.field, res.message);
        toastr.error(res.message);
      }).always(function () { puSaving = false; puRecalc(); });
    });
</script>
<!-- ===================== Purchase lines v3: typed Unit Cost, Total Cost = Quantity x Unit Cost (server) ===================== -->
<script nonce="<?= $n ?>">
    function puLineHtml(seq) {
      return '<tr class="line-row" data-seq="' + seq + '">' +
        '<td><select class="form-control f-product pl-product" aria-label="Product"></select><div class="helper-line pl-help" aria-live="polite"></div>' +
          '<select class="form-control f-debit pl-debit mt-1" aria-label="Inventory account (debit)"></select></td>' +
        '<td><input type="number" class="form-control f-quantity pl-qty" min="0.0001" max="999999.9999" step="0.0001" inputmode="decimal" aria-label="Quantity in purchase units"><div class="helper-line pl-unit"></div></td>' +
        '<td><input type="number" class="form-control f-costeach pl-cost" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0" aria-label="Unit cost"></td>' +
        '<td><input type="text" class="form-control pl-linetotal" value="" readonly aria-readonly="true" aria-label="Total cost"></td>' +
        '<td><input type="number" class="form-control f-priceeach pl-price" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0" aria-label="Unit price"></td>' +
        '<td class="text-center"><button type="button" class="btn btn-danger act-btn btn-pl-remove" title="Remove line"><i class="fas fa-times" aria-hidden="true"></i></button></td></tr>';
    }

    /* Total Cost of every line, the footer total and the balance come ONLY from the server (action purchasecalc) */
    function puCalcRequest(idx, payload, complete, paidRaw) {
      var seq = ++puCalcSeq;
      $.ajax({ url: URL_SELF, type: 'POST', dataType: 'json', data: { action: 'purchasecalc', csrf_token: CSRF, lines: JSON.stringify(payload), complete: complete ? 1 : 0, paidamount: paidRaw } })
        .done(function (res) {
          if (seq !== puCalcSeq) { return; }
          var $rows = $('#puLinesBody tr.line-row');
          if (res.success) {
            puCalcOk = complete; puCalcMsg = '';
            $.each(idx, function (j, r) { $rows.eq(r).find('.pl-linetotal').val(moneyS(res.data.lines[j])); });
            if (complete) { $('#puFootCost').text(moneyS(res.data.purchasecost)); $('#puFootPaid').text(moneyS(res.data.paid)); $('#puFootBalance').text(moneyS(res.data.balance)); }
          } else { puCalcOk = false; puCalcMsg = res.message || ''; }
          puSaveState();
        })
        .fail(function () { if (seq === puCalcSeq) { puCalcOk = false; puCalcMsg = 'Total cost could not be calculated. Please try again.'; puSaveState(); } });
    }

    function puRecalc() {
      var paidRaw = $.trim($('#puPaid').val()) || '0', idx = [], payload = [], complete = true, sums = {};
      $('#puLinesBody tr.line-row').each(function (i) {
        var $tr = $(this), v = puVals($tr), p = PPROD[String(v.item)], added = puAddedOf(p, v.qty);
        $tr.find('.pl-unit').text(p ? '1 ' + p.purchaseunit + ' = ' + p.unitratio + ' ' + p.salesunit : '');
        if (p && added !== null) { sums[v.item] = (sums[v.item] || 0n) + added; }
        $tr.data('added', added);
        if (RE_QTY4.test(v.qty) && /[1-9]/.test(v.qty) && RE_PRICE.test(v.cost)) { idx.push(i); payload.push({ quantity: v.qty, costeach: v.cost }); } else { complete = false; }
      });
      $('#puLinesBody tr.line-row').each(function () {
        var $tr = $(this), v = puVals($tr), p = PPROD[String(v.item)], a = $tr.data('added');
        $tr.find('.pl-help').text(p ? 'On hand: ' + fmtInt(p.quantity) + ' ' + p.salesunit + (a != null ? '. Adds ' + fmtInt(a) + ' ' + p.salesunit + '. After: ' + fmtInt(BigInt(p.quantity) + sums[v.item]) : '') : '');
      });
      var a = PACC[String($('#puAccount').val() || '')];
      $('#puAccountHelp').text(a ? 'Available balance: ' + minorMoney(a.balance) : '');
      var paidTyped = RE_PAID.test(paidRaw) && /[1-9]/.test(paidRaw);
      $('#puAccountReq').prop('hidden', !paidTyped);
      puBlocked = RE_PAID.test(paidRaw) && puBalanceMessage(toMinor(paidRaw, 2)) !== '';
      if (puBlocked) { $('#puPaid').addClass('is-invalid').siblings('.invalid-feedback').first().text(puBalanceMessage(toMinor(paidRaw, 2))); }
      else { $('#puPaid').removeClass('is-invalid'); }
      puCalcOk = false; $('#puLinesBody .pl-linetotal').val(''); clearTimeout(puCalcTimer); puCalcSeq++;
      if (!payload.length) { $('#puFootCost, #puFootPaid, #puFootBalance').text('-'); puSaveState(); return; }
      puSaveState();
      puCalcTimer = setTimeout(function () { puCalcRequest(idx, payload, complete, paidRaw); }, 250);
    }

    function puValidate() {
      clr('#purchaseForm'); $('#puLinesFb').prop('hidden', true);
      var sup = String($('#puSupplier').val() || '');
      if (!sup) { mk($('#puSupplier')); return false; }
      if (!realDate($.trim($('#puDate').val()))) { mk($('#puDate')); return false; }
      var $rows = $('#puLinesBody tr.line-row');
      if (!$rows.length) { $('#puLinesFb').text('Add at least one line.').prop('hidden', false); return false; }
      var total = 0n, ok = true, sums = {};
      $rows.each(function () {
        var $tr = $(this), v = puVals($tr), p = PPROD[String(v.item)], bad = function (cls, msg) { $tr.find(cls).addClass('is-invalid').trigger('focus'); $('#puLinesFb').text(msg).prop('hidden', false); ok = false; return false; };
        if (!p) { return bad('.pl-product', 'Select a product on every line.'); }
        if (!v.debit) { return bad('.pl-debit', 'Select the inventory (debit) account on every line.'); }
        if (!RE_QTY4.test(v.qty) || !/[1-9]/.test(v.qty)) { return bad('.pl-qty', 'Quantity must be greater than 0, with up to 4 decimals.'); }
        var added = puAddedOf(p, v.qty);
        if (added < 1n) { return bad('.pl-qty', 'The quantity is too small: it adds less than 1 sales unit.'); }
        sums[v.item] = (sums[v.item] || 0n) + added;
        if (BigInt(p.quantity) + sums[v.item] > BigInt(CFG.maxStock)) { return bad('.pl-qty', 'Cannot purchase: ' + p.name + ' stock would exceed ' + fmtInt(CFG.maxStock) + '.'); }
        if (!RE_PRICE.test(v.cost)) { return bad('.pl-cost', 'Unit cost must be 0 or more, with up to 2 decimals.'); }
        if (!RE_PRICE.test(v.price)) { return bad('.pl-price', 'Unit price must be 0 or more, with up to 2 decimals.'); }
        var lineTotal = (toMinor(v.qty, 4) * toMinor(v.cost, 2) + 5000n) / 10000n;   // Quantity x Unit Cost, half up (same as the server)
        if (lineTotal > MAX_TOTAL) { return bad('.pl-qty', 'The total cost is too large.'); }
        total += lineTotal;
      });
      if (!ok) { return false; }
      if (total > MAX_TOTAL) { $('#puLinesFb').text('The purchase total is too large.').prop('hidden', false); return false; }
      if (!puCalcOk) { $('#puLinesFb').text(puCalcMsg || 'Total Cost is still being calculated. Please wait.').prop('hidden', false); return false; }
      var paidRaw = $.trim($('#puPaid').val()) || '0';
      if (!RE_PAID.test(paidRaw)) { mk($('#puPaid')); return false; }
      var paid = toMinor(paidRaw, 2);
      if (paid > total) { mk($('#puPaid'), 'Paid amount cannot be more than the total cost.'); return false; }
      if (sup === 'none' && paid !== total) { mk($('#puPaid'), 'A purchase without a supplier must be paid in full.'); return false; }
      if (paid < total && !$('#puPayable').val()) { mk($('#puPayable')); return false; }
      if (paid > 0n && !$('#puAccount').val()) { mk($('#puAccount')); return false; }
      var bm = puBalanceMessage(paid);
      if (bm) { mk($('#puPaid'), bm); return false; }
      return true;
    }
</script>
<!-- Old page JavaScript below is inert (type="text/plain"). Delete it when you want. -->
<script type="text/plain" nonce="<?= $n ?>">
<script nonce="<?= $n ?>">
    /* ---------- Formatting helpers ---------- */
    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    function pad2(n) { return (n < 10 ? '0' : '') + n; }
    function ymd(date) { return date.getFullYear() + '-' + pad2(date.getMonth() + 1) + '-' + pad2(date.getDate()); }
    function money(v) { return '$' + Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
    function fmtDate(s) { return s.substr(8, 2) + ' ' + MONTHS[parseInt(s.substr(5, 2), 10) - 1] + ' ' + s.substr(0, 4); }

    /* ---------- DataTable ---------- */
    var exportCols = { columns: [0, 1, 2, 3, 4, 5, 6, 7, 8, 9], orthogonal: 'export' };

    var table = $('#productsTable').DataTable({
      ajax: {
        url: URL_SELF,
        type: 'POST',
        data: function (d) { d.action = 'list'; d.csrf_token = CSRF; },
        dataSrc: 'data',
        error: function (xhr) { if (window.console) { console.warn('products list request failed (HTTP ' + (xhr && xhr.status) + ')'); } }
      },
      columns: [
        { data: 'productid' },
        { data: 'name', render: function (d) { return esc(d); } },
        {
          data: 'unitcost', className: 'text-right',
          render: function (d, type) { return type === 'display' ? money(d) : d; }
        },
        {
          data: 'wholesaleprice', className: 'text-right',
          render: function (d, type) { return type === 'display' ? money(d) : d; }
        },
        {
          data: 'retailprice', className: 'text-right',
          render: function (d, type) { return type === 'display' ? money(d) : d; }
        },
        {
          data: 'currentstock', className: 'text-right',
          render: function (d, type) { return type === 'display' ? Number(d).toLocaleString('en-US') : d; }
        },
        { data: 'purchaseunit', render: function (d) { return esc(d); } },
        { data: 'salesunit',    render: function (d) { return esc(d); } },
        {
          data: 'conversionfactor', className: 'text-right',
          render: function (d, type) { return type === 'display' ? Number(d).toLocaleString('en-US', { maximumFractionDigits: 4 }) : d; }
        },
        {
          data: 'expiredate', className: 'pin-expire',
          render: function (d, type) {
            if (type === 'sort' || type === 'type') { return d === '' ? '9999-99-99' : d; }
            if (type !== 'display') { return d; }
            if (d === '') { return '\u2014'; }
            var now   = new Date();
            var today = ymd(now);
            var limit = ymd(new Date(now.getFullYear(), now.getMonth(), now.getDate() + 30));
            var text  = esc(fmtDate(d));
            if (d < today)  { return text + ' <span class="badge st-expired">Expired</span>'; }
            if (d <= limit) { return text + ' <span class="badge st-soon">Expires soon</span>'; }
            return text;
          }
        },
        {
          data: null, orderable: false, searchable: false, className: 'text-center pin-action',
          render: function () {
            return '<button type="button" class="btn btn-success act-btn btn-buy" title="Purchase" aria-label="Purchase product"><i class="fas fa-shopping-cart" aria-hidden="true"></i></button> ' +
                   '<button type="button" class="btn btn-primary act-btn btn-edit" title="Edit" aria-label="Edit product"><i class="fas fa-edit" aria-hidden="true"></i></button> ' +
                   '<button type="button" class="btn btn-danger act-btn btn-del" title="Delete" aria-label="Delete product"><i class="fas fa-trash" aria-hidden="true"></i></button>';
          }
        }
      ],
      order: [[1, 'asc']],
      pageLength: 10,
      lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
      dom: "<'dt-top'<'dt-len'l><'dt-btns'B><'dt-find'f>>" +
           "<'table-scroll'tr>" +
           "<'row mt-2'<'col-md-5'i><'col-md-7'p>>",
      buttons: [
        { extend: 'copyHtml5',  className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-copy"></i> Copy',        exportOptions: exportCols },
        { extend: 'csvHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-csv"></i> CSV',     exportOptions: exportCols },
        { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', title: 'Products', exportOptions: exportCols },
        { extend: 'pdfHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF',     title: 'Products', exportOptions: exportCols },
        { extend: 'print',      className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-print"></i> Print',      title: 'Products', exportOptions: exportCols }
      ],
      language: { search: 'Search:', searchPlaceholder: 'Search product...', emptyTable: 'No products found' }
    });

    function rowData(el) { return table.row($(el).closest('tr')).data(); }

    /* ---------- Add / Edit modal ---------- */
    var FIELDS = {
      name:             ['#pName',      '#pNameFb'],
      unitcost:         ['#pUnitCost',  '#pUnitCostFb'],
      purchaseunit:     ['#pPurchase',  '#pPurchaseFb'],
      salesunit:        ['#pSales',     '#pSalesFb'],
      conversionfactor: ['#pFactor',    '#pFactorFb'],
      wholesaleprice:   ['#pWholesale', '#pWholesaleFb'],
      retailprice:      ['#pRetail',    '#pRetailFb'],
      currentstock:     ['#pStock',     '#pStockFb'],
      expiredate:       ['#pExpire',    '#pExpireFb']
    };
    var DEFAULTS = {};
    $.each(FIELDS, function (key, pair) { DEFAULTS[key] = $(pair[1]).text(); });

    var RETAIL_LOW = 'Retail price cannot be lower than the wholesale price.';

    function clearInvalid() {
      $.each(FIELDS, function (key, pair) {
        $(pair[0]).removeClass('is-invalid');
        $(pair[1]).text(DEFAULTS[key]);
      });
    }

    function markInvalid(key, message) {
      if (message) { $(FIELDS[key][1]).text(message); }
      $(FIELDS[key][0]).addClass('is-invalid').trigger('focus');
    }

    function updateHelper() {
      var pu = $.trim($('#pPurchase').val()) || 'purchase unit';
      var su = $.trim($('#pSales').val()) || 'sales unit';
      var f  = $.trim($('#pFactor').val()) || '?';
      $('#pFactorHelp').text('1 ' + pu + ' = ' + f + ' ' + su);
    }

    function openProductModal(d) {
      $('#productForm')[0].reset();
      clearInvalid();
      $('#pId').val(d ? d.productid : 0);
      $('#pName').val(d ? d.name : '');
      $('#pUnitCost').val(d ? Number(d.unitcost).toFixed(2) : '0');
      $('#pPurchase').val(d ? d.purchaseunit : 'Carton');
      $('#pSales').val(d ? d.salesunit : 'Piece');
      $('#pFactor').val(d ? String(d.conversionfactor) : '1');
      $('#pWholesale').val(d ? Number(d.wholesaleprice).toFixed(2) : '0');
      $('#pRetail').val(d ? Number(d.retailprice).toFixed(2) : '0');
      $('#pStock').val(d ? d.currentstock : 0);
      $('#pExpire').val(d ? d.expiredate : '');
      $('#productModalTitle').text(d ? 'Edit Product' : 'Add Product');
      updateHelper();
      $('#productModal').modal('show');
    }

    $('#btnAdd').on('click', function () { openProductModal(null); });
    $('#productsTable tbody').on('click', '.btn-edit', function () { openProductModal(rowData(this)); });
    $('#productModal').on('shown.bs.modal', function () { $('#pName').trigger('focus'); });
    $('#productForm input').on('input', function () { $(this).removeClass('is-invalid'); });
    $('#pPurchase, #pSales, #pFactor').on('input', updateHelper);

    /* ---------- Client validation (the server repeats every rule) ---------- */
    function cents(s) {
      var p = s.split('.');
      return parseInt(p[0], 10) * 100 + parseInt((p[1] || '').padEnd(2, '0'), 10);
    }

    function validate(v) {
      if (v.name === '') { return ['name', null]; }
      if (!/^\d{1,7}(\.\d{1,2})?$/.test(v.unitcost)) { return ['unitcost', null]; }
      if (v.purchaseunit === '') { return ['purchaseunit', null]; }
      if (v.salesunit === '') { return ['salesunit', null]; }
      if (!/^\d{1,6}(\.\d{1,4})?$/.test(v.conversionfactor) || !/[1-9]/.test(v.conversionfactor)) { return ['conversionfactor', null]; }
      if (!/^\d{1,7}(\.\d{1,2})?$/.test(v.wholesaleprice)) { return ['wholesaleprice', null]; }
      if (!/^\d{1,7}(\.\d{1,2})?$/.test(v.retailprice)) { return ['retailprice', null]; }
      if (cents(v.retailprice) < cents(v.wholesaleprice)) { return ['retailprice', RETAIL_LOW]; }
      if (!/^\d+$/.test(v.currentstock) || Number(v.currentstock) > CFG.maxStock) { return ['currentstock', null]; }
      return null;
    }

    /* ---------- Save (add / edit) ---------- */
    $('#productForm').on('submit', function (e) {
      e.preventDefault();
      clearInvalid();

      var values = {
        name:             $.trim($('#pName').val()),
        unitcost:         $.trim($('#pUnitCost').val()),
        purchaseunit:     $.trim($('#pPurchase').val()),
        salesunit:        $.trim($('#pSales').val()),
        conversionfactor: $.trim($('#pFactor').val()),
        wholesaleprice:   $.trim($('#pWholesale').val()),
        retailprice:      $.trim($('#pRetail').val()),
        currentstock:     $.trim($('#pStock').val()),
        expiredate:       $.trim($('#pExpire').val())
      };

      $.each(['unitcost', 'wholesaleprice', 'retailprice', 'currentstock'], function (i, k) {
        if (values[k] === '') { values[k] = '0'; }
      });

      var problem = validate(values);
      if (problem) {
        markInvalid(problem[0], problem[1]);
        return;
      }

      var $btn = $('#btnSaveProduct').prop('disabled', true);
      api($.extend({ action: 'save', productid: $('#pId').val() }, values)).done(function (res) {
        if (res.success) {
          toastr.success(res.message);
          $('#productModal').modal('hide');
          table.ajax.reload(null, false);
          return;
        }
        if (res.field && FIELDS[res.field]) {
          markInvalid(res.field, res.message);
        }
        toastr.error(res.message);
      }).always(function () { $btn.prop('disabled', false); });
    });

    /* ---------- Delete ---------- */
    var deleteId = 0;

    $('#productsTable tbody').on('click', '.btn-del', function () {
      var d = rowData(this);
      deleteId = d.productid;
      $('#delName').text(d.name);
      $('#deleteModal').modal('show');
    });

    $('#btnConfirmDelete').on('click', function () {
      var $btn = $(this).prop('disabled', true);
      api({ action: 'delete', productid: deleteId }).done(function (res) {
        $('#deleteModal').modal('hide');
        if (res.success) {
          toastr.success(res.message);
          table.ajax.reload(null, false);
        } else if (res.blocked) {
          toastr.warning(res.message);
        } else {
          toastr.error(res.message);
        }
      }).fail(function () {
        $('#deleteModal').modal('hide');
      }).always(function () { $btn.prop('disabled', false); });
    });

    /* ================================================================
     * Purchase Product (exact money math with BigInt, no floats)
     * ============================================================== */
    var RE_QTY    = /^\d{1,6}(\.\d{1,4})?$/;
    var RE_PRICE  = /^\d{1,7}(\.\d{1,2})?$/;
    var RE_PAID   = /^\d{1,9}(\.\d{1,2})?$/;
    var MAX_TOTAL = 99999999999n;
    var MAX_COST  = 999999999n;

    function fmtInt(n) { return Number(n).toLocaleString('en-US'); }
    function trimZeros(s) { s = String(s); return s.indexOf('.') >= 0 ? s.replace(/0+$/, '').replace(/\.$/, '') : s; }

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

    var PL = { suppliers: [], products: [], accounts: [] };
    var PPROD = {};
    var PACC  = {};
    var puSaving = false;
    var puOpening = false;
    var puBalanceFlagged = false;
    var puBalanceBlocked = false;

    function indexPurchaseLookups() {
      PPROD = {};
      PACC  = {};
      $.each(PL.products || [], function (i, r) { PPROD[String(r.productid)] = r; });
      $.each(PL.accounts || [], function (i, r) {
        PACC[String(r.accountid)] = { balance: toMinorSigned(r.balance), label: r.code + ' ' + r.accountname };
      });
    }

    /* ---------- Field map (server field keys) ---------- */
    var PU_FIELDS = {
      supplierid:        ['#puSupplier', '#puSupplierFb'],
      purchasedate:      ['#puDate',     '#puDateFb'],
      reference:         ['#puRef',      '#puRefFb'],
      productid:         ['#puProduct',  '#puProductFb'],
      quantity:          ['#puQty',      '#puQtyFb'],
      unitprice:         ['#puPrice',    '#puPriceFb'],
      paidamount:        ['#puPaid',     '#puPaidFb'],
      paidfromaccountid: ['#puAccount',  '#puAccountFb'],
      note:              ['#puNote',     '#puNoteFb']
    };
    var PU_DEFAULTS = {};
    $.each(PU_FIELDS, function (key, pair) { PU_DEFAULTS[key] = $(pair[1]).text(); });

    function puResetField(key) {
      $(PU_FIELDS[key][0]).removeClass('is-invalid');
      $(PU_FIELDS[key][1]).text(PU_DEFAULTS[key]);
    }

    function puClearInvalid() {
      $.each(PU_FIELDS, function (key) { puResetField(key); });
      puBalanceFlagged = false;
    }

    function puMark(key, message) {
      if (message) { $(PU_FIELDS[key][1]).text(message); }
      $(PU_FIELDS[key][0]).addClass('is-invalid').trigger('focus');
    }

    function puShowServerError(field, message) {
      if (field && PU_FIELDS[field]) { puMark(field, message); }
    }

    /* ---------- Money and stock math (same rules as the server and pages/purchases.php) ---------- */
    function puQtyOk(qty) { return RE_QTY.test(qty) && /[1-9]/.test(qty); }

    // Line total in minor units (quantity scale 4 x price scale 2, half up to 2 decimals); null when a field is not valid yet
    function puLineTotal(qty, price) {
      if (!puQtyOk(qty) || !RE_PRICE.test(price)) { return null; }
      return (toMinor(qty, 4) * toMinor(price, 2) + 5000n) / 10000n;
    }

    // Sales units added by the quantity (quantity x conversion factor, half up); null when the quantity is not valid yet
    function puAddedUnits(p, qty) {
      if (!p || !puQtyOk(qty)) { return null; }
      return (toMinor(qty, 4) * toMinor(p.conversionfactor, 4) + 50000000n) / 100000000n;
    }

    /* ---------- Available balance of the paying account ---------- */
    function puAvailableMinor() {
      var acc = String($('#puAccount').val() || '');
      if (!acc || !PACC[acc]) { return null; }
      return PACC[acc].balance;
    }

    function puBalanceMessage(paid) {
      var acc = String($('#puAccount').val() || '');
      var avail = puAvailableMinor();
      if (paid <= 0n || avail === null || paid <= avail) { return ''; }
      return 'Insufficient balance in ' + PACC[acc].label + ': available ' + minorMoney(avail) + ', required ' + minorMoney(paid) + '.';
    }

    /* ---------- Live recalculation ---------- */
    function puRecalc() {
      var p     = PPROD[String($('#puProduct').val() || '')];
      var qty   = $.trim($('#puQty').val());
      var price = $.trim($('#puPrice').val());
      var line  = puLineTotal(qty, price);
      var total = line === null ? 0n : line;

      var paidRaw = $.trim($('#puPaid').val()) || '0';
      var paid    = RE_PAID.test(paidRaw) ? toMinor(paidRaw, 2) : 0n;
      var bal     = total - paid;

      $('#puQtyUnit').text(p ? p.purchaseunit : 'purchase unit');
      $('#puPriceUnit').text(p ? p.purchaseunit : 'purchase unit');
      $('#puTotal').val(minorMoney(total));
      $('#puFootTotal').text(minorMoney(total));
      $('#puFootPaid').text(minorMoney(paid));
      $('#puFootBalance').text(minorMoney(bal < 0n ? 0n : bal));
      $('#puAccountReq').prop('hidden', paid <= 0n);
      $('#puAccount').attr('aria-required', paid > 0n ? 'true' : 'false');

      if (p) {
        $('#puProductHelp').text('1 ' + p.purchaseunit + ' = ' + trimZeros(p.conversionfactor) + ' ' + p.salesunit + '. On hand: ' + fmtInt(p.currentstock) + ' ' + p.salesunit + '.');
      } else {
        $('#puProductHelp').text('');
      }
      var added = puAddedUnits(p, qty);
      if (added !== null) {
        $('#puQtyHelp').text('This purchase adds ' + fmtInt(added) + ' ' + p.salesunit + '. Stock after purchase: ' + fmtInt(BigInt(p.currentstock) + added) + ' ' + p.salesunit + '.');
      } else {
        $('#puQtyHelp').text('');
      }

      var avail = puAvailableMinor();
      $('#puAccountHelp').text(avail === null ? '' : 'Available balance: ' + minorMoney(avail));

      var msg = puBalanceMessage(paid);
      puBalanceBlocked = msg !== '';
      if (msg) {
        $('#puPaid').addClass('is-invalid');
        $('#puPaidFb').text(msg);
      } else if (puBalanceFlagged) {
        $('#puPaid').removeClass('is-invalid');
        $('#puPaidFb').text(PU_DEFAULTS.paidamount);
      }
      puBalanceFlagged = puBalanceBlocked;
      $('#btnSavePurchase').prop('disabled', puBalanceBlocked || puSaving);
    }

    $('#puSupplier, #puDate, #puRef, #puNote').on('input change', function () {
      var id = '#' + this.id;
      $.each(PU_FIELDS, function (key, pair) { if (pair[0] === id) { puResetField(key); } });
    });
    $('#puProduct').on('change', function () { puResetField('productid'); puResetField('quantity'); puResetField('unitprice'); puRecalc(); });
    $('#puQty').on('input', function () { puResetField('quantity'); puRecalc(); });
    $('#puPrice').on('input', function () { puResetField('unitprice'); puRecalc(); });
    $('#puPaid').on('input', function () {
      $(this).removeClass('is-invalid');
      $('#puPaidFb').text(PU_DEFAULTS.paidamount);
      puRecalc();
    });
    $('#puAccount').on('change', function () { puResetField('paidfromaccountid'); puRecalc(); });
    $('#purchaseModal').on('shown.bs.modal', function () { $('#puSupplier').trigger('focus'); });

    /* ---------- Open the modal ---------- */
    function puFillSelects() {
      var s = '<option value="">Select supplier</option>';
      $.each(PL.suppliers || [], function (i, r) { s += '<option value="' + Number(r.supplierid) + '">' + esc(r.name) + '</option>'; });
      $('#puSupplier').html(s);

      var l = '<option value="">Select product</option>';
      $.each(PL.products || [], function (i, r) { l += '<option value="' + Number(r.productid) + '">' + esc(r.name) + '</option>'; });
      $('#puProduct').html(l);

      var a = '<option value="">Select account</option>';
      $.each(PL.accounts || [], function (i, r) { a += '<option value="' + Number(r.accountid) + '">' + esc(r.code + ' ' + r.accountname) + '</option>'; });
      $('#puAccount').html(a);

      indexPurchaseLookups();
    }

    function showPurchaseModal(productId) {
      $('#purchaseForm')[0].reset();
      puClearInvalid();
      puFillSelects();
      puSaving = false;
      $('#puDate').val(ymd(new Date()));
      $('#puPrice').val('0');
      $('#puPaid').val('0');
      if (productId && PPROD[String(productId)]) { $('#puProduct').val(String(productId)); }
      puRecalc();
      $('#purchaseModal').modal('show');
    }

    // Reload the lookups (fresh account balances and stock) without touching the open form
    function puRefreshLookups() {
      return api({ action: 'purchaselookups' }).done(function (res) {
        if (res.success) { PL = res.data; indexPurchaseLookups(); puRecalc(); }
      });
    }

    function openPurchaseModal(productId) {
      if (puOpening) { return; }
      puOpening = true;
      api({ action: 'purchaselookups' }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        PL = res.data;
        showPurchaseModal(productId);
      }).always(function () { puOpening = false; });
    }

    $('#btnPurchase').on('click', function () { openPurchaseModal(0); });
    $('#productsTable tbody').on('click', '.btn-buy', function () { openPurchaseModal(rowData(this).productid); });

    /* ---------- Client validation (the server repeats every rule) ---------- */
    function puValidate() {
      puClearInvalid();

      if (!$('#puSupplier').val()) { puMark('supplierid', null); return false; }

      var date = $.trim($('#puDate').val());
      var real = /^\d{4}-\d{2}-\d{2}$/.test(date) && ymd(new Date(date + 'T00:00:00')) === date;
      if (!real) { puMark('purchasedate', null); return false; }

      var pid = String($('#puProduct').val() || '');
      if (!pid) { puMark('productid', null); return false; }
      var p = PPROD[pid];

      var qty = $.trim($('#puQty').val());
      if (!puQtyOk(qty)) { puMark('quantity', 'Quantity must be greater than 0, with up to 4 decimals.'); return false; }

      var price = $.trim($('#puPrice').val());
      if (!RE_PRICE.test(price)) { puMark('unitprice', null); return false; }

      var total = puLineTotal(qty, price);
      if (total > MAX_TOTAL) { puMark('quantity', 'The purchase total is too large.'); return false; }

      if (p) {
        var factor = toMinor(p.conversionfactor, 4);
        if (factor <= 0n) { puMark('quantity', 'The stock to add is too large.'); return false; }
        var cost = (toMinor(price, 2) * 20000n + factor) / (2n * factor);
        if (cost > MAX_COST) { puMark('unitprice', 'The cost of one sales unit is too large.'); return false; }
        var added = puAddedUnits(p, qty);
        if (added > BigInt(CFG.maxStock) || BigInt(p.currentstock) + added > BigInt(CFG.maxStock)) {
          puMark('quantity', 'Cannot purchase: ' + p.name + ' stock would exceed ' + fmtInt(CFG.maxStock) + '.');
          return false;
        }
      }

      var paidRaw = $.trim($('#puPaid').val()) || '0';
      if (!RE_PAID.test(paidRaw)) { puMark('paidamount', null); return false; }
      var paid = toMinor(paidRaw, 2);
      if (paid > total) { puMark('paidamount', 'Paid amount cannot be more than the total.'); return false; }
      if (paid > 0n && !$('#puAccount').val()) { puMark('paidfromaccountid', null); return false; }
      var balMsg = puBalanceMessage(paid);
      if (balMsg) { puBalanceFlagged = true; puMark('paidamount', balMsg); return false; }
      return true;
    }

    /* ---------- Save purchase ---------- */
    $('#purchaseForm').on('submit', function (e) {
      e.preventDefault();
      if (puSaving || !puValidate()) { return; }

      puSaving = true;
      $('#btnSavePurchase').prop('disabled', true);
      api({
        action: 'purchasesave',
        supplierid: $('#puSupplier').val(),
        purchasedate: $.trim($('#puDate').val()),
        reference: $.trim($('#puRef').val()),
        productid: $('#puProduct').val(),
        quantity: $.trim($('#puQty').val()),
        unitprice: $.trim($('#puPrice').val()),
        paidamount: $.trim($('#puPaid').val()) || '0',
        paidfromaccountid: $('#puAccount').val() || 0,
        note: $.trim($('#puNote').val())
      }).done(function (res) {
        if (res.success) {
          toastr.success(res.message);
          $('#purchaseModal').modal('hide');
          table.ajax.reload(null, false);
          puRefreshLookups();
          return;
        }
        if (res.field === 'paidamount' && /^Insufficient/.test(res.message || '')) { puBalanceFlagged = true; }
        puShowServerError(res.field, res.message);
        toastr.error(res.message);
        if (res.field === 'paidamount' || res.field === 'quantity') { puRefreshLookups(); }
      }).always(function () {
        puSaving = false;
        $('#btnSavePurchase').prop('disabled', puBalanceBlocked);
      });
    });
</script>
<!-- ===================== Page JavaScript v2, part B: sale, sales list, invoice, return, refund, delete ===================== -->
<script nonce="<?= $n ?>">
    var WALKIN = <?= json_encode(BF_WALKIN_NAME, $jsonFlags) ?>;

    /* ================================================================
     * Add New Sale: many product lines, journal accounts (BigInt, no floats)
     * ============================================================== */
    var SL = { customers: [], products: [], accounts: [] }, SPROD = {};
    var saSaving = false, saOpening = false, saSeq = 0, saBlocked = false;
    var SA_MAP = { customerid: '#saCustomer', walkinname: '#saWalkinName', saledate: '#saDate', reference: '#saRef', revenueaccountid: '#saRevenue', receivableaccountid: '#saReceivable',
                   cogsaccountid: '#saCogs', paidamount: '#saPaid', receivedinaccountid: '#saAccount', note: '#saNote' };

    function saProdOptions() {
      var h = '<option value="">Select product</option>';
      $.each(SL.products || [], function (i, r) { h += '<option value="' + Number(r.productid) + '">' + esc(r.name) + '</option>'; });
      return h;
    }
    function saLineHtml(seq) {
      return '<tr class="line-row" data-seq="' + seq + '">' +
        '<td><select class="form-control f-product sl-product" aria-label="Product"></select><div class="helper-line sl-help" aria-live="polite"></div>' +
          '<select class="form-control f-inventory sl-inv mt-1" aria-label="Inventory account (credit)"></select></td>' +
        '<td><input type="number" class="form-control f-quantity sl-qty" min="1" max="9999999" step="1" inputmode="numeric" aria-label="Quantity in sales units"></td>' +
        '<td><input type="number" class="form-control f-priceeach sl-price" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0" aria-label="Unit price"></td>' +
        '<td class="num-cell"><output class="sl-total">$0.00</output></td>' +
        '<td class="text-center"><button type="button" class="btn btn-danger act-btn btn-sl-remove" title="Remove line"><i class="fas fa-times" aria-hidden="true"></i></button></td></tr>';
    }
    function saVals($tr) { return { item: $tr.find('.sl-product').val() || '', inv: $tr.find('.sl-inv').val() || '', qty: $.trim($tr.find('.sl-qty').val()), price: $.trim($tr.find('.sl-price').val()) }; }
    function saQtyOk(v) { return RE_INT.test(v.qty) && /[1-9]/.test(v.qty); }
    function saLineTotal(v) { return (saQtyOk(v) && RE_PRICE.test(v.price)) ? BigInt(v.qty) * toMinor(v.price, 2) : null; }

    function saRecalc() {
      var total = 0n, cost = 0n, taken = {};
      saBlocked = false;
      $('#saLinesBody tr.line-row').each(function () {
        var $tr = $(this), v = saVals($tr), p = SPROD[String(v.item)], t = saLineTotal(v);
        $tr.find('.sl-total').text(t === null ? '$0.00' : minorMoney(t));
        if (t !== null) { total += t; }
        if (p) {
          $tr.find('.sl-help').text('Available: ' + fmtInt(p.quantity) + ' ' + p.salesunit);
          if (saQtyOk(v)) {
            var left = BigInt(p.quantity) - (taken[v.item] || 0n);
            if (BigInt(v.qty) > left) { saBlocked = true; $tr.find('.sl-qty').addClass('is-invalid'); $tr.find('.sl-help').text('Only ' + fmtInt(left < 0n ? 0n : left) + ' of ' + p.name + ' available.'); }
            taken[v.item] = (taken[v.item] || 0n) + BigInt(v.qty);
            cost += BigInt(v.qty) * toMinor(p.unitcost, 2);
          }
        } else { $tr.find('.sl-help').text(''); }
      });
      var paidRaw = $.trim($('#saPaid').val()) || '0', paid = RE_PAID.test(paidRaw) ? toMinor(paidRaw, 2) : 0n, bal = total - paid;
      $('#saFootTotal').text(minorMoney(total)); $('#saFootPaid').text(minorMoney(paid)); $('#saFootBalance').text(minorMoney(bal < 0n ? 0n : bal));
      $('#saAccountReq').prop('hidden', paid <= 0n);
      $('#btnSaveSale').prop('disabled', saBlocked || saSaving);
      return { total: total, cost: cost, paid: paid };
    }

    function saAddLine(pid) {
      if ($('#saLinesBody tr.line-row').length >= CFG.maxLines) { toastr.warning('A sale can have at most ' + CFG.maxLines + ' lines.'); return null; }
      var $tr = $(saLineHtml(++saSeq)).appendTo('#saLinesBody');
      $tr.find('.sl-product').html(saProdOptions());
      $tr.find('.sl-inv').html(jaOpts('inventory', 'Select inventory account'));
      jaSet($tr.find('.sl-inv'), 0, JA.defaults.inventory);
      if (pid && SPROD[String(pid)]) { $tr.find('.sl-product').val(String(pid)); $tr.find('.sl-price').val(SPROD[String(pid)].unitprice); }
      saRecalc();
      return $tr;
    }
    $('#btnAddSaleLine').on('click', function () { $('#saLinesFb').prop('hidden', true); var $tr = saAddLine(0); if ($tr) { $tr.find('.sl-product').trigger('focus'); } });
    $('#saLinesBody').on('change', '.sl-product', function () {
      var $tr = $(this).closest('tr'), p = SPROD[String($(this).val() || '')];
      $(this).removeClass('is-invalid'); $tr.find('.sl-qty').removeClass('is-invalid');
      if (p && !$tr.data('touched')) { $tr.find('.sl-price').val(p.unitprice); }
      saRecalc();
    });
    $('#saLinesBody').on('input', '.sl-price', function () { $(this).closest('tr').data('touched', true); });
    $('#saLinesBody').on('input change', '.sl-qty, .sl-price, .sl-inv', function () { $(this).removeClass('is-invalid'); $('#saLinesFb').prop('hidden', true); saRecalc(); });
    $('#saLinesBody').on('click', '.btn-sl-remove', function () { $(this).closest('tr').remove(); if (!$('#saLinesBody tr.line-row').length) { saAddLine(0); } saRecalc(); });
    $('#saPaid').on('input', function () { $(this).removeClass('is-invalid'); saRecalc(); });
    $('#saCustomer').on('change', function () { $(this).removeClass('is-invalid'); var w = $(this).val() === 'walkin'; $('#saWalkinWrap').prop('hidden', !w); if (!w) { $('#saWalkinName').val(''); } });
    $('#saDate, #saRef, #saNote, #saWalkinName, #saRevenue, #saReceivable, #saCogs, #saAccount').on('input change', function () { $(this).removeClass('is-invalid'); });
    $('#saleModal').on('shown.bs.modal', function () { $('#saCustomer').trigger('focus'); });

    function showSaleModal(productId) {
      $('#saleForm')[0].reset(); clr('#saleForm'); $('#saLinesBody').empty(); $('#saLinesFb').prop('hidden', true);
      var c = '<option value="">Select customer</option><option value="walkin">Walk-in</option>';
      $.each(SL.customers || [], function (i, r) { c += '<option value="' + Number(r.customerid) + '">' + esc(r.name) + '</option>'; });
      $('#saCustomer').html(c); $('#saWalkinWrap').prop('hidden', true);
      var a = '<option value="">Select account</option>';
      $.each(SL.accounts || [], function (i, r) { a += '<option value="' + Number(r.accountid) + '">' + esc(r.code + ' ' + r.accountname) + '</option>'; });
      $('#saAccount').html(a);
      SPROD = {}; $.each(SL.products || [], function (i, r) { SPROD[String(r.productid)] = r; });
      jaTake(SL);
      jaFill('#saRevenue', 'revenue', 'Select account', 0, JA.defaults.revenue);
      jaFill('#saReceivable', 'receivable', 'Select account', 0, JA.defaults.receivable);
      jaFill('#saCogs', 'cogs', 'Select account', 0, JA.defaults.cogs);
      saSaving = false; $('#saDate').val(ymd(new Date())); $('#saPaid').val('0');
      saAddLine(productId);
      $('#saleModal').modal('show');
    }
    function openSaleModal(productId) {
      if (saOpening) { return; }
      saOpening = true;
      api({ action: 'salelookups' }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        SL = res.data; showSaleModal(productId);
      }).always(function () { saOpening = false; });
    }
    $('#btnSale').on('click', function () { openSaleModal(0); });
    $('#productsTable tbody').on('click', '.btn-sell', function () { openSaleModal(rowData(this).productid); });

    function saValidate() {
      clr('#saleForm'); $('#saLinesFb').prop('hidden', true);
      if (!$('#saCustomer').val()) { mk($('#saCustomer')); return false; }
      if (!realDate($.trim($('#saDate').val()))) { mk($('#saDate')); return false; }
      var $rows = $('#saLinesBody tr.line-row'), ok = true;
      if (!$rows.length) { $('#saLinesFb').text('Add at least one line.').prop('hidden', false); return false; }
      var taken = {};
      $rows.each(function () {
        var $tr = $(this), v = saVals($tr), p = SPROD[String(v.item)], bad = function (cls, msg) { $tr.find(cls).addClass('is-invalid').trigger('focus'); $('#saLinesFb').text(msg).prop('hidden', false); ok = false; return false; };
        if (!p) { return bad('.sl-product', 'Select a product on every line.'); }
        if (!saQtyOk(v)) { return bad('.sl-qty', 'Quantity must be a whole number greater than 0.'); }
        taken[v.item] = (taken[v.item] || 0n) + BigInt(v.qty);
        if (taken[v.item] > BigInt(p.quantity)) { return bad('.sl-qty', 'Only ' + fmtInt(p.quantity) + ' of ' + p.name + ' available.'); }
        if (!RE_PRICE.test(v.price)) { return bad('.sl-price', 'Unit price must be 0 or more, with up to 2 decimals.'); }
        if (BigInt(v.qty) * toMinor(p.unitcost, 2) > 0n && !v.inv) { return bad('.sl-inv', 'Select the inventory (credit) account on this line.'); }
      });
      if (!ok) { return false; }
      var t = saRecalc();
      if (t.total > MAX_TOTAL) { $('#saLinesFb').text('The sale total is too large.').prop('hidden', false); return false; }
      if (t.total > 0n && !$('#saRevenue').val()) { mk($('#saRevenue')); return false; }
      if (t.paid > t.total) { mk($('#saPaid'), 'Paid amount cannot be more than the total.'); return false; }
      if ($('#saCustomer').val() === 'walkin' && t.paid !== t.total) { mk($('#saPaid'), 'A walk-in sale must be paid in full.'); return false; }
      if (t.paid < t.total && !$('#saReceivable').val()) { mk($('#saReceivable')); return false; }
      if (t.cost > 0n && !$('#saCogs').val()) { mk($('#saCogs')); return false; }
      if (t.paid > 0n && !$('#saAccount').val()) { mk($('#saAccount')); return false; }
      return true;
    }

    $('#saleForm').on('submit', function (e) {
      e.preventDefault();
      if (saSaving || !saValidate()) { return; }
      var lines = [], invs = [];
      $('#saLinesBody tr.line-row').each(function () { var v = saVals($(this)); lines.push({ productid: v.item, quantity: v.qty, priceeach: v.price }); invs.push(Number(v.inv || 0)); });
      saSaving = true; $('#btnSaveSale').prop('disabled', true);
      var ok = false;
      api({ action: 'salesave', customerid: $('#saCustomer').val(), walkinname: $('#saCustomer').val() === 'walkin' ? $.trim($('#saWalkinName').val()) : '',
            saledate: $.trim($('#saDate').val()), reference: $.trim($('#saRef').val()), paidamount: $.trim($('#saPaid').val()) || '0',
            receivedinaccountid: $('#saAccount').val() || 0, revenueaccountid: $('#saRevenue').val() || 0, receivableaccountid: $('#saReceivable').val() || 0,
            cogsaccountid: $('#saCogs').val() || 0, note: $.trim($('#saNote').val()), lines: JSON.stringify(lines), inventoryaccounts: JSON.stringify(invs) }).done(function (res) {
        if (res.success) { ok = true; toastr.success(res.message); table.ajax.reload(null, false); if (salesDT) { salesDT.ajax.reload(null, false); } openInvoice(res.invoiceid); return; }
        srvErr(SA_MAP, '#saLinesBody', '#saLinesFb', res.field, res.message);
        toastr.error(res.message);
      }).always(function () { if (!ok) { saSaving = false; saRecalc(); } });
    });

    /* ---------- Sales list ---------- */
    var salesDT = null;
    function moneyCol(key) { return { data: key, className: 'text-right text-nowrap', render: function (d, t) { return (t === 'sort' || t === 'type') ? Number(d) : moneyS(d); } }; }
    function salesActions(r) {
      var n = Number(r.invoiceid), noRet = Number(r.returnable) <= 0, noRef = toMinorSigned(r.refundable) <= 0n;
      return '<button type="button" class="btn btn-info act-btn btn-sv-view" data-id="' + n + '" title="View / print invoice" aria-label="View invoice #' + n + '"><i class="fas fa-file-invoice" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-primary act-btn btn-sv-return" data-id="' + n + '"' + (noRet ? ' disabled' : '') + ' title="Make return" aria-label="Make return for invoice #' + n + '"><i class="fas fa-undo" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-success act-btn btn-sv-refund" data-id="' + n + '"' + (noRef ? ' disabled' : '') + ' title="Make refund" aria-label="Make refund for invoice #' + n + '"><i class="fas fa-hand-holding-usd" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-danger act-btn btn-sv-del" data-id="' + n + '" title="Delete invoice" aria-label="Delete invoice #' + n + '"><i class="fas fa-trash" aria-hidden="true"></i></button>';
    }
    function initSalesTable() {
      salesDT = $('#salesTable').DataTable({
        ajax: { url: URL_SELF, type: 'POST', data: function (d) { d.action = 'saleslist'; d.csrf_token = CSRF; }, cache: false, dataSrc: 'data',
                error: function (xhr) { toastr.error('The sales list could not be loaded (HTTP ' + (xhr && xhr.status) + ').'); } },
        columns: [
          { data: 'invoiceid' }, { data: 'invoicedate', className: 'text-nowrap' },
          { data: 'customername', render: function (d, t) { return t === 'display' ? esc(d) : d; } },
          { data: 'reference', render: function (d, t) { return t === 'display' ? esc(d) : d; } },
          moneyCol('total'), moneyCol('returned'), moneyCol('refunded'), moneyCol('paid'),
          { data: 'balance', className: 'text-right text-nowrap', render: function (d, t, r) {
              var credit = toMinorSigned(r.credit) > 0n, text = credit ? 'Credit ' + moneyS(r.credit) : moneyS(d);
              if (t === 'sort' || t === 'type') { return credit ? -Number(r.credit) : Number(d); }
              if (t !== 'display') { return text + ' (' + r.status + ')'; }
              return '<span class="badge ' + (r.status === 'Paid' ? 'st-active' : (r.status === 'Partial' ? 'st-soon' : 'st-expired')) + '">' + esc(r.status) + '</span> ' + esc(text);
          } },
          { data: null, orderable: false, searchable: false, className: 'text-center text-nowrap', render: function (d, t, r) { return salesActions(r); } }
        ],
        order: [[0, 'desc']], pageLength: 10, lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
        dom: "<'dt-top'<'dt-len'l><'dt-find'f>><'table-scroll'tr><'row mt-2'<'col-md-5'i><'col-md-7'p>>",
        language: { search: 'Search:', searchPlaceholder: 'Search sales...', emptyTable: 'No sales found' }
      });
    }
    $('#btnSales').on('click', function () { $('#salesModal').modal('show'); });
    $('#salesModal').on('shown.bs.modal', function () { if (!salesDT) { initSalesTable(); return; } salesDT.ajax.reload(null, false); salesDT.columns.adjust(); });
    $('#salesTable tbody').on('click', '.btn-sv-view', function () { openInvoice(Number($(this).attr('data-id'))); });
    $('#salesTable tbody').on('click', '.btn-sv-return', function () { openReturn(Number($(this).attr('data-id'))); });
    $('#salesTable tbody').on('click', '.btn-sv-refund', function () { openRefund(Number($(this).attr('data-id'))); });
    $('#salesTable tbody').on('click', '.btn-sv-del', function () { var d = salesDT.row($(this).closest('tr')).data(); askInvoiceDelete(Number(d.invoiceid), d.customername); });

    function afterChange() { table.ajax.reload(null, false); if (salesDT) { salesDT.ajax.reload(null, false); } }

    /* ---------- Invoice ---------- */
    var INV = { id: 0, data: null }, invLoading = false;
    function openInvoice(id) {
      if (invLoading) { return; }
      invLoading = true;
      api({ action: 'saleget', invoiceid: id }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        var data = res.data, inv = data.invoice;
        INV = { id: inv.invoiceid, data: data };
        $('#invoiceModalTitle').text('Invoice #' + inv.invoiceid);
        $('#invFarm').text(CFG.farm);
        if (CFG.logo) { $('#invLogo').attr('src', CFG.logo).prop('hidden', false); }
        $('#invNo').text(inv.invoiceid); $('#invDate').text(inv.invoicedate); $('#invCustomer').text(inv.customername);
        $('#invRef').text(inv.reference || '-'); $('#invContact').text(inv.primarycontact || '-'); $('#invAddress').text(inv.address || '-'); $('#invNote').text(inv.note || '-');
        var h = '';
        $.each(data.lines, function (i, l) { h += '<tr><td>' + (i + 1) + '</td><td>' + esc(l.name) + '</td><td class="text-right">' + fmtInt(l.quantity) + ' ' + esc(l.unit) + '</td><td class="text-right">' + esc(moneyS(l.priceeach)) + '</td><td class="text-right">' + esc(moneyS(l.linetotal)) + '</td></tr>'; });
        $('#invLines').html(h);
        var credit = toMinorSigned(inv.credit) > 0n;
        $('#invTotal').text(moneyS(inv.total)); $('#invReturned').text(moneyS(inv.returned)); $('#invNet').text(moneyS(inv.net));
        $('#invPaid').text(moneyS(inv.paid)); $('#invRefunded').text(moneyS(inv.refunded));
        $('#invBalLabel').text(credit ? 'Credit' : 'Balance due'); $('#invBalance').text(moneyS(credit ? inv.credit : inv.balance));
        $('#invStatus').text(inv.status).removeClass('st-active st-soon st-expired').addClass(inv.status === 'Paid' ? 'st-active' : (inv.status === 'Partial' ? 'st-soon' : 'st-expired'));
        var hs = '';
        $.each(data.returns, function (i, r) { hs += '<li><strong>Return #' + Number(r.returnid) + '</strong> on ' + esc(r.returndate) + ' (value ' + esc(moneyS(r.totalamount)) + ')' + (r.note ? ' - ' + esc(r.note) : '') + '</li>'; });
        $.each(data.refunds, function (i, r) { hs += '<li><strong>Refund #' + Number(r.refundid) + '</strong> on ' + esc(r.refunddate) + ': ' + esc(moneyS(r.amount)) + (r.account ? ' from ' + esc(r.account) : '') + (r.note ? ' - ' + esc(r.note) : '') + '</li>'; });
        $('#invHistory').html(hs || '<li>No returns or refunds.</li>');
        $('#btnInvReturn').prop('disabled', Number(inv.returnable) <= 0);
        $('#btnInvRefund').prop('disabled', toMinorSigned(inv.refundable) <= 0n);
        showOnly('#invoiceModal');
      }).always(function () { invLoading = false; });
    }
    $('#btnInvPrint').on('click', function () {
      var done = function () { $('body').removeClass('invoice-open'); window.removeEventListener('afterprint', done); };
      window.addEventListener('afterprint', done); $('body').addClass('invoice-open'); window.print();
    });
    $('#invoiceModal').on('hidden.bs.modal', function () { $('body').removeClass('invoice-open'); });
    $('#btnInvReturn').on('click', function () { openReturn(INV.id); });
    $('#btnInvRefund').on('click', function () { openRefund(INV.id); });
    $('#btnInvDelete').on('click', function () { askInvoiceDelete(INV.id, INV.data ? INV.data.invoice.customername : ''); });

    /* ---------- Make Return ---------- */
    var RINV = null, reSaving = false, reOpening = false, RE_MAP = { returndate: '#reDate', note: '#reNote' };
    function reRecalc() {
      var total = 0n;
      $('#reLinesBody tr.line-row').each(function () {
        var $tr = $(this), q = $.trim($tr.find('.re-qty').val()), t = RE_INT.test(q) ? BigInt(q) * toMinor($tr.attr('data-price'), 2) : 0n;
        $tr.find('.re-total').text(minorMoney(t)); total += t;
      });
      $('#reFootReturn').text(minorMoney(total)); $('#reFootNet').text(minorMoney(toMinorSigned(RINV.net) - total));
    }
    $('#reLinesBody').on('input', '.re-qty', function () { $(this).removeClass('is-invalid'); $('#reLinesFb').prop('hidden', true); reRecalc(); });
    $('#reDate, #reNote').on('input change', function () { $(this).removeClass('is-invalid'); });
    function openReturn(invoiceId) {
      if (reOpening) { return; }
      reOpening = true;
      api({ action: 'saleget', invoiceid: invoiceId }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        var d = res.data;
        if (Number(d.invoice.returnable) <= 0) { toastr.warning('Nothing can be returned: every unit of this invoice was already returned.'); return; }
        RINV = d.invoice; reSaving = false;
        $('#returnForm')[0].reset(); clr('#returnForm'); $('#reLinesFb').prop('hidden', true);
        $('#reInfo').text('Invoice #' + RINV.invoiceid + ' of ' + RINV.customername + ' (' + RINV.invoicedate + '). Net total ' + moneyS(RINV.net) + '.');
        var today = ymd(new Date());
        $('#reDate').attr('min', RINV.invoicedate).val(today < RINV.invoicedate ? RINV.invoicedate : today);
        var h = '';
        $.each(d.lines, function (i, l) {
          h += '<tr class="line-row" data-itemid="' + Number(l.invoiceitemid) + '" data-price="' + esc(l.priceeach) + '" data-max="' + Number(l.returnable) + '"><td>' + esc(l.name) + '</td>' +
            '<td class="num-cell">' + fmtInt(l.quantity) + '</td><td class="num-cell">' + fmtInt(l.returnedqty) + '</td><td class="num-cell">' + fmtInt(l.returnable) + '</td>' +
            '<td><input type="number" class="form-control re-qty" min="0" max="' + Number(l.returnable) + '" step="1" inputmode="numeric" value="0"' + (Number(l.returnable) <= 0 ? ' disabled' : '') + ' aria-label="Return quantity"></td>' +
            '<td class="num-cell">' + esc(moneyS(l.priceeach)) + '</td><td class="num-cell"><output class="re-total">$0.00</output></td></tr>';
        });
        $('#reLinesBody').html(h); $('#btnSaveReturn').prop('disabled', false); reRecalc();
        showOnly('#returnModal');
      }).always(function () { reOpening = false; });
    }
    $('#returnModal').on('shown.bs.modal', function () { $('#reLinesBody .re-qty:enabled').first().trigger('focus'); });
    $('#returnForm').on('submit', function (e) {
      e.preventDefault();
      if (reSaving) { return; }
      clr('#returnForm'); $('#reLinesFb').prop('hidden', true);
      var date = $.trim($('#reDate').val());
      if (!realDate(date) || date < RINV.invoicedate) { mk($('#reDate')); return; }
      var lines = [], any = false, ok = true;
      $('#reLinesBody tr.line-row').each(function () {
        var $tr = $(this), q = $.trim($tr.find('.re-qty').val()), max = Number($tr.attr('data-max'));
        if (!RE_INT.test(q) || Number(q) > max) { $tr.find('.re-qty').addClass('is-invalid').trigger('focus'); $('#reLinesFb').text('Quantity must be a whole number from 0 to ' + max + '.').prop('hidden', false); ok = false; return false; }
        if (Number(q) > 0) { any = true; }
        lines.push({ invoiceitemid: $tr.attr('data-itemid'), quantity: q });
      });
      if (!ok) { return; }
      if (!any) { $('#reLinesFb').text('Enter a quantity to return on at least one line.').prop('hidden', false); return; }
      var done = false;
      reSaving = true; $('#btnSaveReturn').prop('disabled', true);
      api({ action: 'returnsave', invoiceid: RINV.invoiceid, returndate: date, note: $.trim($('#reNote').val()), lines: JSON.stringify(lines) }).done(function (res) {
        if (res.success) { done = true; toastr.success(res.message); afterChange(); openInvoice(RINV.invoiceid); return; }
        srvErr(RE_MAP, '#reLinesBody', '#reLinesFb', res.field, res.message);
        toastr.error(res.message);
      }).always(function () { if (!done) { reSaving = false; $('#btnSaveReturn').prop('disabled', false); } });
    });

    /* ---------- Make Refund ---------- */
    var RFD = { invoice: null, returns: [], accounts: [] }, RFACC = {}, rfSaving = false, rfOpening = false, RF_MAP = { refunddate: '#rfDate', returnid: '#rfReturn', amount: '#rfAmount', accountid: '#rfAccount', note: '#rfNote' };
    function rfMessage(amount) {
      if (amount <= 0n) { return ''; }
      var refundable = toMinorSigned(RFD.invoice.refundable);
      if (amount > refundable) { return 'Refund cannot be more than ' + minorMoney(refundable) + ' (paid minus refunds already made).'; }
      var a = RFACC[String($('#rfAccount').val() || '')];
      if (a && amount > a.balance) { return 'Insufficient balance in ' + a.label + ': available ' + minorMoney(a.balance) + ', required ' + minorMoney(amount) + '.'; }
      return '';
    }
    function rfRecalc() {
      var raw = $.trim($('#rfAmount').val()), amount = RE_PAID.test(raw) ? toMinor(raw, 2) : 0n, refundable = toMinorSigned(RFD.invoice.refundable);
      $('#rfAmountHelp').text('Left to refund: ' + minorMoney(refundable) + ' (paid minus refunds already made).');
      var a = RFACC[String($('#rfAccount').val() || '')];
      $('#rfAccountHelp').text(a ? 'Available balance: ' + minorMoney(a.balance) : '');
      var msg = rfMessage(amount);
      if (msg) { $('#rfAmount').addClass('is-invalid').siblings('.invalid-feedback').first().text(msg); } else { $('#rfAmount').removeClass('is-invalid'); }
      $('#btnSaveRefund').prop('disabled', msg !== '' || rfSaving);
    }
    $('#rfDate, #rfNote, #rfReturn').on('input change', function () { $(this).removeClass('is-invalid'); });
    $('#rfAmount').on('input', rfRecalc);
    $('#rfAccount').on('change', function () { $(this).removeClass('is-invalid'); rfRecalc(); });
    $('#refundModal').on('shown.bs.modal', function () { $('#rfAmount').trigger('focus'); });
    function openRefund(invoiceId) {
      if (rfOpening) { return; }
      rfOpening = true;
      api({ action: 'refundlookups', invoiceid: invoiceId }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        RFD = res.data;
        if (toMinorSigned(RFD.invoice.refundable) <= 0n) { toastr.warning('Nothing can be refunded on this invoice.'); return; }
        rfSaving = false; RFACC = {};
        $.each(RFD.accounts, function (i, r) { RFACC[String(r.accountid)] = { balance: toMinorSigned(r.balance), label: r.code + ' ' + r.accountname }; });
        $('#refundForm')[0].reset(); clr('#refundForm');
        $('#rfInfo').text('Invoice #' + RFD.invoice.invoiceid + ' of ' + RFD.invoice.customername + ' (' + RFD.invoice.invoicedate + '). Paid ' + moneyS(RFD.invoice.paid) + ', refunded ' + moneyS(RFD.invoice.refunded) + '.');
        var today = ymd(new Date());
        $('#rfDate').attr('min', RFD.invoice.invoicedate).val(today < RFD.invoice.invoicedate ? RFD.invoice.invoicedate : today);
        var r = '<option value="0">No return</option>';
        $.each(RFD.returns, function (i, x) { r += '<option value="' + Number(x.returnid) + '">' + esc('Return #' + x.returnid + ' (' + x.returndate + ', ' + moneyS(x.totalamount) + ')') + '</option>'; });
        $('#rfReturn').html(r);
        var a = '<option value="">Select account</option>';
        $.each(RFD.accounts, function (i, x) { a += '<option value="' + Number(x.accountid) + '">' + esc(x.code + ' ' + x.accountname) + '</option>'; });
        $('#rfAccount').html(a);
        rfRecalc(); showOnly('#refundModal');
      }).always(function () { rfOpening = false; });
    }
    $('#refundForm').on('submit', function (e) {
      e.preventDefault();
      if (rfSaving) { return; }
      clr('#refundForm');
      var date = $.trim($('#rfDate').val());
      if (!realDate(date) || date < RFD.invoice.invoicedate) { mk($('#rfDate')); return; }
      var raw = $.trim($('#rfAmount').val());
      if (!RE_PAID.test(raw) || toMinor(raw, 2) <= 0n) { mk($('#rfAmount')); return; }
      if (!$('#rfAccount').val()) { mk($('#rfAccount')); return; }
      var msg = rfMessage(toMinor(raw, 2));
      if (msg) { mk($('#rfAmount'), msg); return; }
      var done = false;
      rfSaving = true; $('#btnSaveRefund').prop('disabled', true);
      api({ action: 'refundsave', invoiceid: RFD.invoice.invoiceid, refunddate: date, returnid: $('#rfReturn').val() || 0, amount: raw, accountid: $('#rfAccount').val() || 0, note: $.trim($('#rfNote').val()) }).done(function (res) {
        if (res.success) { done = true; toastr.success(res.message); afterChange(); openInvoice(RFD.invoice.invoiceid); return; }
        srvErr(RF_MAP, '', '', res.field, res.message);
        toastr.error(res.message);
      }).always(function () { if (!done) { rfSaving = false; rfRecalc(); } });
    });

    /* ---------- Delete invoice ---------- */
    var delInv = { id: 0, busy: false };
    function askInvoiceDelete(id, name) { delInv = { id: id, busy: false }; $('#idInvNo').text('#' + id); $('#idInvCustomer').text(name || ''); showOnly('#invDeleteModal'); }
    $('#btnConfirmInvDelete').on('click', function () {
      if (delInv.busy || !delInv.id) { return; }
      delInv.busy = true;
      var $btn = $(this).prop('disabled', true);
      api({ action: 'invoicedelete', invoiceid: delInv.id }).done(function (res) {
        if (res.success) { toastr.success(res.message); afterChange(); } else if (res.blocked) { toastr.warning(res.message); } else { toastr.error(res.message); }
        $('#invDeleteModal').modal('hide');
      }).fail(function () { $('#invDeleteModal').modal('hide'); }).always(function () { delInv.busy = false; $btn.prop('disabled', false); });
    });
</script>
<!-- ===================== Part C: Quotations, Purchases list, Sale edit, Quick add ===================== -->
<script nonce="<?= $n ?>">
    /* ---------- Shared ---------- */
    var purchasesDT = null, quotationsDT = null;
    function stCls(s) { return s === 'Paid' ? 'st-active' : (s === 'Partial' ? 'st-soon' : 'st-expired'); }
    function quStCls(s) { return s === 'Accepted' ? 'st-active' : (s === 'Sent' ? 'st-sent' : (s === 'Rejected' ? 'st-expired' : (s === 'Expired' ? 'st-soon' : 'st-inactive'))); }
    function byNm(a, b) { var x = String(a.name).toLowerCase(), y = String(b.name).toLowerCase(); return x < y ? -1 : (x > y ? 1 : 0); }
    function brand(px) {
      $('#' + px + 'Farm').text(CFG.farm);
      if (CFG.logo) { $('#' + px + 'Logo').attr('src', CFG.logo).prop('hidden', false); } else { $('#' + px + 'Logo').prop('hidden', true); }
    }
    function printDoc(cls) {
      var done = function () { $('body').removeClass(cls); window.removeEventListener('afterprint', done); };
      window.addEventListener('afterprint', done); $('body').addClass(cls); window.print();
    }
    // Replaces the old afterChange: also reloads the new lists
    function afterChange() {
      table.ajax.reload(null, false);
      if (salesDT) { salesDT.ajax.reload(null, false); }
      if (purchasesDT) { purchasesDT.ajax.reload(null, false); }
      if (quotationsDT) { quotationsDT.ajax.reload(null, false); }
    }
    // Enter inside a quick panel saves the panel, never the form behind it
    $(document).on('keydown', '.quick-panel input', function (e) {
      if (e.key === 'Enter') { e.preventDefault(); $(this).closest('.quick-panel').find('.btn-quick-save').trigger('click'); }
    });

    /* ---------- Generic delete confirmation (purchase or quotation) ---------- */
    var dd = { kind: '', id: 0, back: '', busy: false };
    function askDocDelete(kind, id, label, back) {
      dd = { kind: kind, id: id, back: back || '', busy: false };
      $('#ddText').text('Delete ' + label + '? This cannot be undone.');
      $('#ddHelp').text(kind === 'purchase' ? 'The stock it added comes out of stock. Its automatic payment and journal entry are removed.' : 'A quotation never changes stock.');
      showOnly('#docDeleteModal');
    }
    $('#docDeleteModal').on('hidden.bs.modal', function () { var b = dd.back; dd.back = ''; if (b) { $(b).modal('show'); } });
    $('#btnConfirmDocDelete').on('click', function () {
      if (dd.busy || !dd.id) { return; }
      dd.busy = true;
      var $b = $(this).prop('disabled', true);
      var req = dd.kind === 'purchase' ? { action: 'purchasedelete', purchaseid: dd.id } : { action: 'quotationdelete', quotationid: dd.id };
      api(req).done(function (res) {
        if (res.success) { toastr.success(res.message); afterChange(); } else if (res.blocked) { toastr.warning(res.message); } else { toastr.error(res.message); }
        $('#docDeleteModal').modal('hide');
      }).fail(function () { $('#docDeleteModal').modal('hide'); }).always(function () { dd.busy = false; $b.prop('disabled', false); });
    });

    /* ================================================================
     * QUOTATIONS (make, list, view, edit, delete)
     * ============================================================== */
    var QL = { customers: [], products: [] }, QPROD = {}, quSaving = false, quOpening = false, quEditId = 0, QV = { id: 0, data: null };
    var QU_MAP = { customerid: '#quCustomer', walkinname: '#quWalkinName', quotationdate: '#quDate', validuntil: '#quValid', reference: '#quRef', status: '#quStatus', note: '#quNote' };

    function quProdOptions() {
      var h = '<option value="">Select product</option>';
      $.each(QL.products || [], function (i, r) { h += '<option value="' + Number(r.productid) + '">' + esc(r.name) + '</option>'; });
      return h;
    }
    function quLineHtml() {
      return '<tr class="line-row">' +
        '<td><select class="form-control f-product qu-product" aria-label="Product"></select><div class="helper-line qu-help" aria-live="polite"></div><div class="line-warn qu-warn" aria-live="polite"></div></td>' +
        '<td><input type="number" class="form-control f-quantity qu-qty" min="1" max="9999999" step="1" inputmode="numeric" aria-label="Quantity"></td>' +
        '<td><input type="number" class="form-control f-priceeach qu-price" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0" aria-label="Unit price"></td>' +
        '<td class="num-cell"><output class="qu-total">$0.00</output></td>' +
        '<td class="text-center"><button type="button" class="btn btn-danger act-btn btn-qu-remove" title="Remove line"><i class="fas fa-times" aria-hidden="true"></i></button></td></tr>';
    }
    function quVals($tr) { return { item: $tr.find('.qu-product').val() || '', qty: $.trim($tr.find('.qu-qty').val()), price: $.trim($tr.find('.qu-price').val()) }; }
    function quLineTotal(v) { return (RE_INT.test(v.qty) && /[1-9]/.test(v.qty) && RE_PRICE.test(v.price)) ? BigInt(v.qty) * toMinor(v.price, 2) : null; }
    function quRecalc() {
      var total = 0n;
      $('#quLinesBody tr.line-row').each(function () {
        var $tr = $(this), v = quVals($tr), p = QPROD[String(v.item)], t = quLineTotal(v);
        $tr.find('.qu-total').text(t === null ? '$0.00' : minorMoney(t));
        if (t !== null) { total += t; }
        $tr.find('.qu-help').text(p ? 'On hand: ' + fmtInt(p.quantity) + ' ' + p.salesunit : '');
        $tr.find('.qu-warn').text(p && RE_INT.test(v.qty) && Number(v.qty) > Number(p.quantity) ? 'More than the stock on hand (a quotation does not change stock).' : '');
      });
      $('#quGrandTotal').text(minorMoney(total));
    }
    function quAddLine(pid, qty, price) {
      if ($('#quLinesBody tr.line-row').length >= CFG.maxLines) { toastr.warning('A quotation can have at most ' + CFG.maxLines + ' lines.'); return null; }
      var $tr = $(quLineHtml()).appendTo('#quLinesBody');
      $tr.find('.qu-product').html(quProdOptions());
      if (pid && QPROD[String(pid)]) { $tr.find('.qu-product').val(String(pid)); $tr.find('.qu-price').val(QPROD[String(pid)].unitprice); }
      if (qty !== undefined) { $tr.find('.qu-qty').val(qty); }
      if (price !== undefined) { $tr.find('.qu-price').val(price); $tr.data('touched', true); }
      quRecalc();
      return $tr;
    }
    function quReset() {
      $('#quotationForm')[0].reset(); clr('#quotationForm'); $('#quLinesBody').empty(); $('#quLinesFb').prop('hidden', true);
      var c = '<option value="">Select customer</option><option value="walkin">Walk-in</option>';
      $.each(QL.customers || [], function (i, r) { c += '<option value="' + Number(r.customerid) + '">' + esc(r.name) + '</option>'; });
      $('#quCustomer').html(c);
      QPROD = {}; $.each(QL.products || [], function (i, r) { QPROD[String(r.productid)] = r; });
      $('#quWalkinWrap').prop('hidden', true);
      quSaving = false; $('#btnSaveQuotation').prop('disabled', false);
    }
    function openQuotationModal() {
      if (quOpening) { return; }
      quOpening = true;
      api({ action: 'quotationlookups' }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        QL = res.data; quReset(); quEditId = 0;
        $('#quotationModalTitle').text('Make Quotation');
        $('#quDate').val(ymd(new Date())); $('#quStatus').val('Draft');
        quAddLine(0);
        showOnly('#quotationModal');
      }).always(function () { quOpening = false; });
    }
    function openQuotationEdit(id) {
      if (quOpening) { return; }
      quOpening = true;
      api({ action: 'quotationeditlookups', quotationid: id }).done(function (res) {
        if (!res.success) { if (res.blocked) { toastr.warning(res.message); } else { toastr.error(res.message); } return; }
        var d = res.data, q = d.quotation;
        QL = { customers: d.customers, products: d.products }; quReset(); quEditId = id;
        $('#quotationModalTitle').text('Edit Quotation #' + q.quotationid);
        $('#quCustomer').val(q.walkin ? 'walkin' : String(q.customerid)).trigger('change');
        $('#quWalkinName').val(q.walkinname);
        $('#quDate').val(q.quotationdate); $('#quValid').val(q.validuntil); $('#quRef').val(q.reference); $('#quStatus').val(q.status); $('#quNote').val(q.usernote);
        $.each(d.lines, function (i, l) { quAddLine(l.productid, l.quantity, l.priceeach); });
        if (!d.lines.length) { quAddLine(0); }
        showOnly('#quotationModal');
      }).always(function () { quOpening = false; });
    }
    $('#btnQuotation').on('click', openQuotationModal);
    $('#btnAddQuoteLine').on('click', function () { $('#quLinesFb').prop('hidden', true); var $tr = quAddLine(0); if ($tr) { $tr.find('.qu-product').trigger('focus'); } });
    $('#quCustomer').on('change', function () { $(this).removeClass('is-invalid'); var w = $(this).val() === 'walkin'; $('#quWalkinWrap').prop('hidden', !w); if (!w) { $('#quWalkinName').val(''); } });
    $('#quLinesBody').on('change', '.qu-product', function () {
      var $tr = $(this).closest('tr'), p = QPROD[String($(this).val() || '')];
      $(this).removeClass('is-invalid');
      if (p && !$tr.data('touched')) { $tr.find('.qu-price').val(p.unitprice); }
      quRecalc();
    });
    $('#quLinesBody').on('input', '.qu-price', function () { $(this).closest('tr').data('touched', true); });
    $('#quLinesBody').on('input change', '.qu-qty, .qu-price', function () { $(this).removeClass('is-invalid'); $('#quLinesFb').prop('hidden', true); quRecalc(); });
    $('#quLinesBody').on('click', '.btn-qu-remove', function () { $(this).closest('tr').remove(); if (!$('#quLinesBody tr.line-row').length) { quAddLine(0); } quRecalc(); });
    $('#quDate, #quValid, #quRef, #quStatus, #quNote, #quWalkinName').on('input change', function () { $(this).removeClass('is-invalid'); });
    $('#quotationModal').on('shown.bs.modal', function () { $('#quCustomer').trigger('focus'); });

    function quValidate() {
      clr('#quotationForm'); $('#quLinesFb').prop('hidden', true);
      if (!$('#quCustomer').val()) { mk($('#quCustomer')); return false; }
      var date = $.trim($('#quDate').val()), valid = $.trim($('#quValid').val());
      if (!realDate(date)) { mk($('#quDate')); return false; }
      if (valid !== '' && (!realDate(valid) || valid < date)) { mk($('#quValid')); return false; }
      var $rows = $('#quLinesBody tr.line-row'), total = 0n, ok = true;
      if (!$rows.length) { $('#quLinesFb').text('Add at least one line.').prop('hidden', false); return false; }
      $rows.each(function () {
        var $tr = $(this), v = quVals($tr), bad = function (cls, msg) { $tr.find(cls).addClass('is-invalid').trigger('focus'); $('#quLinesFb').text(msg).prop('hidden', false); ok = false; return false; };
        if (!QPROD[String(v.item)]) { return bad('.qu-product', 'Select a product on every line.'); }
        if (!RE_INT.test(v.qty) || !/[1-9]/.test(v.qty)) { return bad('.qu-qty', 'Quantity must be a whole number greater than 0.'); }
        if (!RE_PRICE.test(v.price)) { return bad('.qu-price', 'Unit price must be 0 or more, with up to 2 decimals.'); }
        total += BigInt(v.qty) * toMinor(v.price, 2);
      });
      if (!ok) { return false; }
      if (total > MAX_TOTAL) { $('#quLinesFb').text('The quotation total is too large.').prop('hidden', false); return false; }
      return true;
    }
    $('#quotationForm').on('submit', function (e) {
      e.preventDefault();
      if (quSaving || !quValidate()) { return; }
      var lines = [];
      $('#quLinesBody tr.line-row').each(function () { var v = quVals($(this)); lines.push({ productid: v.item, quantity: v.qty, priceeach: v.price }); });
      var data = { action: quEditId ? 'quotationupdate' : 'quotationsave', customerid: $('#quCustomer').val(),
        walkinname: $('#quCustomer').val() === 'walkin' ? $.trim($('#quWalkinName').val()) : '', quotationdate: $.trim($('#quDate').val()),
        validuntil: $.trim($('#quValid').val()), reference: $.trim($('#quRef').val()), status: $('#quStatus').val(), note: $.trim($('#quNote').val()), lines: JSON.stringify(lines) };
      if (quEditId) { data.quotationid = quEditId; }
      var ok = false;
      quSaving = true; $('#btnSaveQuotation').prop('disabled', true);
      api(data).done(function (res) {
        if (res.success) { ok = true; toastr.success(res.message); afterChange(); openQuotationView(res.quotationid); return; }
        srvErr(QU_MAP, '#quLinesBody', '#quLinesFb', res.field, res.message);
        toastr.error(res.message);
      }).always(function () { quSaving = false; if (!ok) { $('#btnSaveQuotation').prop('disabled', false); } });
    });

    /* ----- Quotations list ----- */
    function quotationsActions(r) {
      var n = Number(r.quotationid);
      return '<button type="button" class="btn btn-info act-btn btn-qt-view" data-id="' + n + '" title="View / Print" aria-label="View quotation #' + n + '"><i class="fas fa-file-invoice" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-secondary act-btn btn-qt-edit" data-id="' + n + '" title="Edit" aria-label="Edit quotation #' + n + '"><i class="fas fa-edit" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-danger act-btn btn-qt-del" data-id="' + n + '" title="Delete" aria-label="Delete quotation #' + n + '"><i class="fas fa-trash" aria-hidden="true"></i></button>';
    }
    function initQuotationsTable() {
      quotationsDT = $('#quotationsTable').DataTable({
        ajax: { url: URL_SELF, type: 'POST', data: function (d) { d.action = 'quotationslist'; d.csrf_token = CSRF; }, cache: false, dataSrc: 'data',
                error: function (xhr) { toastr.error('The quotations list could not be loaded (HTTP ' + (xhr && xhr.status) + ').'); } },
        columns: [
          { data: 'quotationid' }, { data: 'quotationdate', className: 'text-nowrap' },
          { data: 'customername', render: function (d, t) { return t === 'display' ? esc(d) : d; } },
          { data: 'reference', render: function (d, t) { return t === 'display' ? esc(d) : d; } },
          { data: 'validuntil', className: 'text-nowrap', render: function (d, t) { return d ? d : (t === 'sort' ? '' : '-'); } },
          moneyCol('total'),
          { data: 'displaystatus', render: function (d, t) { return t === 'display' ? '<span class="badge ' + quStCls(d) + '">' + esc(d) + '</span>' : d; } },
          { data: null, orderable: false, searchable: false, className: 'text-center text-nowrap', render: function (d, t, r) { return quotationsActions(r); } }
        ],
        order: [[0, 'desc']], pageLength: 10, lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
        dom: "<'dt-top'<'dt-len'l><'dt-find'f>><'table-scroll'tr><'row mt-2'<'col-md-5'i><'col-md-7'p>>",
        language: { search: 'Search:', searchPlaceholder: 'Search quotations...', emptyTable: 'No quotations found' }
      });
    }
    $('#btnQuotations').on('click', function () { showOnly('#quotationsModal'); });
    $('#quotationsModal').on('shown.bs.modal', function () { if (!quotationsDT) { initQuotationsTable(); return; } quotationsDT.ajax.reload(null, false); quotationsDT.columns.adjust(); });
    $('#quotationsTable tbody').on('click', '.btn-qt-view', function () { openQuotationView(Number($(this).attr('data-id'))); });
    $('#quotationsTable tbody').on('click', '.btn-qt-edit', function () { openQuotationEdit(Number($(this).attr('data-id'))); });
    $('#quotationsTable tbody').on('click', '.btn-qt-del', function () {
      var d = quotationsDT.row($(this).closest('tr')).data();
      askDocDelete('quotation', Number(d.quotationid), 'quotation #' + d.quotationid + ' of ' + d.customername, '#quotationsModal');
    });

    /* ----- Quotation view ----- */
    function openQuotationView(id) {
      api({ action: 'quotationget', quotationid: id }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        var q = res.data.quotation;
        QV = { id: q.quotationid, data: res.data };
        $('#quotationViewTitle').text('Quotation #' + q.quotationid);
        brand('qv');
        $('#qvNo').text(q.quotationid); $('#qvDate').text(q.quotationdate); $('#qvCustomer').text(q.customername); $('#qvRef').text(q.reference || '-');
        $('#qvContact').text(q.primarycontact || '-'); $('#qvAddress').text(q.address || '-'); $('#qvValid').text(q.validuntil || '-'); $('#qvNote').text(q.usernote || '-');
        $('#qvStatus').text(q.displaystatus).removeClass('st-active st-sent st-expired st-soon st-inactive').addClass(quStCls(q.displaystatus));
        var h = '';
        $.each(res.data.lines, function (i, l) { h += '<tr><td>' + (i + 1) + '</td><td>' + esc(l.name) + '</td><td class="text-right">' + fmtInt(l.quantity) + ' ' + esc(l.unit) + '</td><td class="text-right">' + esc(moneyS(l.priceeach)) + '</td><td class="text-right">' + esc(moneyS(l.linetotal)) + '</td></tr>'; });
        $('#qvLines').html(h); $('#qvTotal').text(moneyS(q.total));
        showOnly('#quotationViewModal');
      });
    }
    $('#btnQvPrint').on('click', function () { printDoc('qview-open'); });
    $('#quotationViewModal').on('hidden.bs.modal', function () { $('body').removeClass('qview-open'); });
    $('#btnQvEdit').on('click', function () { openQuotationEdit(QV.id); });
    $('#btnQvDelete').on('click', function () { askDocDelete('quotation', QV.id, 'quotation #' + QV.id, ''); });

    /* ================================================================
     * PURCHASES (list, view, edit, delete) on top of the existing purchase modal
     * ============================================================== */
    var puEditId = 0, puManual = false, PV = { id: 0, data: null };

    // Manual payments keep their amount: no balance check then
    var _puBalOrig = puBalanceMessage;
    puBalanceMessage = function (paid) { return puManual ? '' : _puBalOrig(paid); };
    // New purchase: leave edit mode
    var _showPurOrig = showPurchaseModal;
    showPurchaseModal = function (pid) {
      puEditId = 0; puManual = false;
      $('#purchaseModalTitle').text('Purchase Product');
      $('#puPaid, #puAccount').prop('disabled', false);
      _showPurOrig(pid);
    };

    function openPurchaseEdit(id) {
      if (puOpening) { return; }
      puOpening = true;
      api({ action: 'purchaseeditlookups', purchaseid: id }).done(function (res) {
        if (!res.success) { if (res.blocked) { toastr.warning(res.message); } else { toastr.error(res.message); } return; }
        var d = res.data, p = d.purchase;
        PL = { suppliers: d.suppliers, products: d.products, accounts: d.accounts, jaccounts: d.jaccounts };
        $('#purchaseForm')[0].reset(); clr('#purchaseForm'); $('#puLinesBody').empty(); $('#puLinesFb').prop('hidden', true);
        puFill(); puSaving = false; puCalcOk = false; puEditId = id; puManual = !!d.manual;
        $('#purchaseModalTitle').text('Edit Purchase #' + p.purchaseid);
        $('#puSupplier').val(p.nosupplier ? 'none' : String(p.supplierid)).trigger('change');
        $('#puDate').val(p.purchasedate); $('#puRef').val(p.reference); $('#puNote').val(p.note);
        jaSet('#puPayable', d.payableaccountid, JA.defaults.payable);
        $.each(d.lines, function (i, l) {
          var $tr = puAddLine(l.productid, l.quantity, l.costeach, l.priceeach);
          if ($tr && Number(l.debitaccountid) > 0) { jaSet($tr.find('.pl-debit'), l.debitaccountid, 0); }
        });
        $('#puPaid').val(p.paid);
        $('#puAccount').val(p.accountid > 0 && PACC[String(p.accountid)] ? String(p.accountid) : '');
        $('#puPaid, #puAccount').prop('disabled', puManual);
        puRecalc();
        if (puManual) { toastr.info('The paid amount and account cannot change here: this purchase has payments entered on the Payments page.'); }
        showOnly('#purchaseModal');
      }).always(function () { puOpening = false; });
    }

    // Replaces the old submit handler: new purchase or edit, then the purchase view opens
    $('#purchaseForm').off('submit').on('submit', function (e) {
      e.preventDefault();
      if (puSaving || !puValidate()) { return; }
      var lines = [];
      $('#puLinesBody tr.line-row').each(function () { var v = puVals($(this)); lines.push({ productid: v.item, quantity: v.qty, costeach: v.cost, priceeach: v.price, debitaccountid: v.debit }); });
      var data = { action: puEditId ? 'purchaseupdate' : 'purchasesave', supplierid: $('#puSupplier').val(), purchasedate: $.trim($('#puDate').val()), reference: $.trim($('#puRef').val()),
        paidamount: $.trim($('#puPaid').val()) || '0', paidfromaccountid: $('#puAccount').val() || 0, payableaccountid: $('#puPayable').val() || 0, note: $.trim($('#puNote').val()), lines: JSON.stringify(lines) };
      if (puEditId) { data.purchaseid = puEditId; }
      var ok = false;
      puSaving = true; $('#btnSavePurchase').prop('disabled', true);
      api(data).done(function (res) {
        if (res.success) { ok = true; toastr.success(res.message); afterChange(); openPurchaseView(res.purchaseid); return; }
        srvErr(PU_MAP, '#puLinesBody', '#puLinesFb', res.field, res.message);
        toastr.error(res.message);
      }).always(function () { puSaving = false; if (!ok) { puRecalc(); } });
    });

    /* ----- Purchases list ----- */
    function purActions(r) {
      var n = Number(r.purchaseid), msg = 'Change this purchase in the Livestock page';
      return '<button type="button" class="btn btn-info act-btn btn-pu-view" data-id="' + n + '" title="View / Print" aria-label="View purchase #' + n + '"><i class="fas fa-file-invoice" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-secondary act-btn btn-pu-edit" data-id="' + n + '"' + (r.editable ? '' : ' disabled') + ' title="' + (r.editable ? 'Edit' : msg) + '" aria-label="Edit purchase #' + n + '"><i class="fas fa-edit" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-danger act-btn btn-pu-del" data-id="' + n + '"' + (r.deletable ? '' : ' disabled') + ' title="' + (r.deletable ? 'Delete' : msg) + '" aria-label="Delete purchase #' + n + '"><i class="fas fa-trash" aria-hidden="true"></i></button>';
    }
    function initPurchasesTable() {
      purchasesDT = $('#purchasesTable').DataTable({
        ajax: { url: URL_SELF, type: 'POST', data: function (d) { d.action = 'purchaseslist'; d.csrf_token = CSRF; }, cache: false, dataSrc: 'data',
                error: function (xhr) { toastr.error('The purchases list could not be loaded (HTTP ' + (xhr && xhr.status) + ').'); } },
        columns: [
          { data: 'purchaseid' }, { data: 'purchasedate', className: 'text-nowrap' },
          { data: 'suppliername', render: function (d, t) { return t === 'display' ? esc(d) : d; } },
          { data: 'reference', render: function (d, t) { return t === 'display' ? esc(d) : d; } },
          moneyCol('total'), moneyCol('paid'), moneyCol('balance'),
          { data: 'status', render: function (d, t) { return t === 'display' ? '<span class="badge ' + stCls(d) + '">' + esc(d) + '</span>' : d; } },
          { data: null, orderable: false, searchable: false, className: 'text-center text-nowrap', render: function (d, t, r) { return purActions(r); } }
        ],
        order: [[0, 'desc']], pageLength: 10, lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
        dom: "<'dt-top'<'dt-len'l><'dt-find'f>><'table-scroll'tr><'row mt-2'<'col-md-5'i><'col-md-7'p>>",
        language: { search: 'Search:', searchPlaceholder: 'Search purchases...', emptyTable: 'No purchases found' }
      });
    }
    $('#btnPurchases').on('click', function () { showOnly('#purchasesModal'); });
    $('#purchasesModal').on('shown.bs.modal', function () { if (!purchasesDT) { initPurchasesTable(); return; } purchasesDT.ajax.reload(null, false); purchasesDT.columns.adjust(); });
    $('#purchasesTable tbody').on('click', '.btn-pu-view', function () { openPurchaseView(Number($(this).attr('data-id'))); });
    $('#purchasesTable tbody').on('click', '.btn-pu-edit', function () { openPurchaseEdit(Number($(this).attr('data-id'))); });
    $('#purchasesTable tbody').on('click', '.btn-pu-del', function () {
      var d = purchasesDT.row($(this).closest('tr')).data();
      askDocDelete('purchase', Number(d.purchaseid), 'purchase #' + d.purchaseid + ' from ' + d.suppliername, '#purchasesModal');
    });

    /* ----- Purchase view ----- */
    function openPurchaseView(id) {
      api({ action: 'purchaseget', purchaseid: id }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        var p = res.data.purchase;
        PV = { id: p.purchaseid, data: res.data };
        $('#purchaseViewTitle').text('Purchase #' + p.purchaseid);
        brand('pv');
        $('#pvNo').text(p.purchaseid); $('#pvDate').text(p.purchasedate); $('#pvSupplier').text(p.suppliername); $('#pvRef').text(p.reference || '-');
        $('#pvAccount').text(p.account || '-'); $('#pvNote').text(p.note || '-');
        var h = '';
        $.each(res.data.lines, function (i, l) { h += '<tr><td>' + (i + 1) + '</td><td>' + esc(l.name) + '</td><td class="text-right">' + esc(l.quantity) + '</td><td class="text-right">' + esc(l.added) + '</td><td class="text-right">' + esc(moneyS(l.costeach)) + '</td><td class="text-right">' + esc(moneyS(l.purchasecost)) + '</td></tr>'; });
        $('#pvLines').html(h);
        $('#pvTotal').text(moneyS(p.total)); $('#pvPaid').text(moneyS(p.paid)); $('#pvBalance').text(moneyS(p.balance));
        $('#pvStatus').text(p.status).removeClass('st-active st-soon st-expired').addClass(stCls(p.status));
        $('#btnPvEdit').prop('disabled', !p.editable); $('#btnPvDelete').prop('disabled', !p.deletable);
        $('#pvHelp').text(p.editable ? '' : 'This purchase has livestock lines. Change it in the Livestock page.');
        showOnly('#purchaseViewModal');
      });
    }
    $('#btnPvPrint').on('click', function () { printDoc('pview-open'); });
    $('#purchaseViewModal').on('hidden.bs.modal', function () { $('body').removeClass('pview-open'); });
    $('#btnPvEdit').on('click', function () { openPurchaseEdit(PV.id); });
    $('#btnPvDelete').on('click', function () { askDocDelete('purchase', PV.id, 'purchase #' + PV.id + ' from ' + (PV.data ? PV.data.purchase.suppliername : ''), ''); });

    /* ================================================================
     * SALE EDIT on top of the existing sale modal
     * ============================================================== */
    var saEditId = 0;
    var _showSaleOrig = showSaleModal;
    showSaleModal = function (pid) { saEditId = 0; $('#saleModalTitle').text('Add New Sale'); _showSaleOrig(pid); };

    // Replaces the old action buttons: adds Edit
    function salesActions(r) {
      var n = Number(r.invoiceid), noRet = Number(r.returnable) <= 0, noRef = toMinorSigned(r.refundable) <= 0n;
      return '<button type="button" class="btn btn-info act-btn btn-sv-view" data-id="' + n + '" title="View / print invoice" aria-label="View invoice #' + n + '"><i class="fas fa-file-invoice" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-secondary act-btn btn-sv-edit" data-id="' + n + '" title="Edit sale" aria-label="Edit invoice #' + n + '"><i class="fas fa-edit" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-primary act-btn btn-sv-return" data-id="' + n + '"' + (noRet ? ' disabled' : '') + ' title="Make return" aria-label="Make return for invoice #' + n + '"><i class="fas fa-undo" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-success act-btn btn-sv-refund" data-id="' + n + '"' + (noRef ? ' disabled' : '') + ' title="Make refund" aria-label="Make refund for invoice #' + n + '"><i class="fas fa-hand-holding-usd" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-danger act-btn btn-sv-del" data-id="' + n + '" title="Delete invoice" aria-label="Delete invoice #' + n + '"><i class="fas fa-trash" aria-hidden="true"></i></button>';
    }
    $('#salesTable tbody').on('click', '.btn-sv-edit', function () { openSaleEdit(Number($(this).attr('data-id'))); });
    $('#btnInvEdit').on('click', function () { openSaleEdit(INV.id); });

    function openSaleEdit(invoiceId) {
      if (saOpening) { return; }
      saOpening = true;
      api({ action: 'saleeditlookups', invoiceid: invoiceId }).done(function (res) {
        if (!res.success) { if (res.blocked) { toastr.warning(res.message); } else { toastr.error(res.message); } return; }
        var d = res.data, inv = d.invoice;
        SL = d;
        $('#saleForm')[0].reset(); clr('#saleForm'); $('#saLinesBody').empty(); $('#saLinesFb').prop('hidden', true);
        var c = '<option value="">Select customer</option><option value="walkin">Walk-in</option>';
        $.each(SL.customers || [], function (i, r) { c += '<option value="' + Number(r.customerid) + '">' + esc(r.name) + '</option>'; });
        $('#saCustomer').html(c);
        var a = '<option value="">Select account</option>';
        $.each(SL.accounts || [], function (i, r) { a += '<option value="' + Number(r.accountid) + '">' + esc(r.code + ' ' + r.accountname) + '</option>'; });
        $('#saAccount').html(a);
        SPROD = {}; $.each(SL.products || [], function (i, r) { SPROD[String(r.productid)] = r; });
        jaTake(SL);
        jaFill('#saRevenue', 'revenue', 'Select account', d.revenueaccountid, JA.defaults.revenue);
        jaFill('#saReceivable', 'receivable', 'Select account', d.receivableaccountid, JA.defaults.receivable);
        jaFill('#saCogs', 'cogs', 'Select account', d.cogsaccountid, JA.defaults.cogs);
        saSaving = false; saEditId = invoiceId;
        $('#saleModalTitle').text('Edit Sale #' + inv.invoiceid);
        $('#saCustomer').val(d.walkin ? 'walkin' : String(inv.customerid)).trigger('change');
        $('#saWalkinName').val(d.walkinname);
        $('#saDate').val(inv.invoicedate); $('#saRef').val(inv.reference); $('#saNote').val(d.usernote); $('#saPaid').val(inv.paid);
        $('#saAccount').val(d.receivedinaccountid > 0 ? String(d.receivedinaccountid) : '');
        $.each(d.lines, function (i, l) {
          var $tr = saAddLine(l.productid);
          if ($tr) { $tr.find('.sl-qty').val(l.quantity); $tr.find('.sl-price').val(l.priceeach); $tr.data('touched', true); jaSet($tr.find('.sl-inv'), l.inventoryaccountid, JA.defaults.inventory); }
        });
        saRecalc();
        showOnly('#saleModal');
      }).always(function () { saOpening = false; });
    }

    // Replaces the old sale submit handler: new sale or update, then the invoice opens
    $('#saleForm').off('submit').on('submit', function (e) {
      e.preventDefault();
      if (saSaving || !saValidate()) { return; }
      var lines = [], invs = [];
      $('#saLinesBody tr.line-row').each(function () { var v = saVals($(this)); lines.push({ productid: v.item, quantity: v.qty, priceeach: v.price }); invs.push(Number(v.inv || 0)); });
      var data = { action: saEditId ? 'saleupdate' : 'salesave', customerid: $('#saCustomer').val(), walkinname: $('#saCustomer').val() === 'walkin' ? $.trim($('#saWalkinName').val()) : '',
        saledate: $.trim($('#saDate').val()), reference: $.trim($('#saRef').val()), paidamount: $.trim($('#saPaid').val()) || '0', receivedinaccountid: $('#saAccount').val() || 0,
        revenueaccountid: $('#saRevenue').val() || 0, receivableaccountid: $('#saReceivable').val() || 0, cogsaccountid: $('#saCogs').val() || 0,
        note: $.trim($('#saNote').val()), lines: JSON.stringify(lines), inventoryaccounts: JSON.stringify(invs) };
      if (saEditId) { data.invoiceid = saEditId; }
      var ok = false;
      saSaving = true; $('#btnSaveSale').prop('disabled', true);
      api(data).done(function (res) {
        if (res.success) { ok = true; toastr.success(res.message); afterChange(); openInvoice(res.invoiceid); return; }
        srvErr(SA_MAP, '#saLinesBody', '#saLinesFb', res.field, res.message);
        toastr.error(res.message);
      }).always(function () { if (!ok) { saSaving = false; saRecalc(); } });
    });

    /* ================================================================
     * QUICK ADD in the Purchase modal: supplier and product
     * ============================================================== */
    $('#purchaseModal').on('show.bs.modal', function () {
      $('#qspPanel, #qpdPanel').prop('hidden', true);
      $('#qspName, #qspContact, #qspAddress').val(''); $('#qpdName').val(''); $('#qpdPurchase').val('Carton'); $('#qpdSales').val('Piece'); $('#qpdRatio').val('1');
      clr('#qspPanel'); clr('#qpdPanel');
    });
    $('#qspPanel, #qpdPanel').on('input', 'input', function () { $(this).removeClass('is-invalid'); });

    /* ----- Quick supplier ----- */
    $('#btnQspAdd').on('click', function () { var $p = $('#qspPanel'); $p.prop('hidden', !$p.prop('hidden')); if (!$p.prop('hidden')) { $('#qspName').trigger('focus'); } });
    $('#btnQspCancel').on('click', function () { $('#qspPanel').prop('hidden', true); });
    $('#btnQspSave').on('click', function () {
      clr('#qspPanel');
      var name = $.trim($('#qspName').val());
      if (name === '') { mk($('#qspName')); return; }
      if (name.toLowerCase() === 'none') { mk($('#qspName'), 'The name "None" is reserved. Choose another name.'); return; }
      var $b = $(this).prop('disabled', true);
      api({ action: 'suppliersave', name: name, contact: $.trim($('#qspContact').val()), address: $.trim($('#qspAddress').val()) }).done(function (res) {
        if (!res.success) { mk($(res.field === 'contact' ? '#qspContact' : (res.field === 'address' ? '#qspAddress' : '#qspName')), res.message); toastr.error(res.message); return; }
        PL.suppliers = (PL.suppliers || []).concat([res.row]).sort(byNm);
        var s = '<option value="">Select supplier</option><option value="none">None (no supplier)</option>';
        $.each(PL.suppliers, function (i, r) { s += '<option value="' + Number(r.supplierid) + '">' + esc(r.name) + '</option>'; });
        $('#puSupplier').html(s).val(String(res.row.supplierid)).trigger('change');
        $('#qspPanel').prop('hidden', true); $('#qspName, #qspContact, #qspAddress').val('');
        toastr.success(res.message);
      }).always(function () { $b.prop('disabled', false); });
    });

    /* ----- Quick product ----- */
    $('#btnQpdAdd').on('click', function () {
      var $p = $('#qpdPanel'); $p.prop('hidden', !$p.prop('hidden'));
      if (!$p.prop('hidden')) { $p[0].scrollIntoView({ block: 'nearest' }); $('#qpdName').trigger('focus'); }
    });
    $('#btnQpdCancel').on('click', function () { $('#qpdPanel').prop('hidden', true); });
    $('#btnQpdSave').on('click', function () {
      clr('#qpdPanel');
      var v = { name: $.trim($('#qpdName').val()), pu: $.trim($('#qpdPurchase').val()), su: $.trim($('#qpdSales').val()), ratio: $.trim($('#qpdRatio').val()) };
      if (v.name === '') { mk($('#qpdName')); return; }
      if (v.pu === '') { mk($('#qpdPurchase')); return; }
      if (v.su === '') { mk($('#qpdSales')); return; }
      if (!RE_QTY4.test(v.ratio) || !/[1-9]/.test(v.ratio)) { mk($('#qpdRatio')); return; }
      var FMAP = { name: '#qpdName', productname: '#qpdName', purchaseunit: '#qpdPurchase', salesunit: '#qpdSales', unitratio: '#qpdRatio' };
      var $b = $(this).prop('disabled', true);
      api({ action: 'productquicksave', name: v.name, purchaseunit: v.pu, salesunit: v.su, unitratio: v.ratio }).done(function (res) {
        if (!res.success) { mk($(FMAP[res.field] || '#qpdName'), res.message); toastr.error(res.message); return; }
        PL.products = (PL.products || []).concat([res.row]).sort(byNm);
        puIndex();
        $('#puLinesBody .pl-product').each(function () { var cur = $(this).val() || ''; $(this).html(puProdOptions()); $(this).val(cur); });
        var $empty = $('#puLinesBody .pl-product').filter(function () { return !$(this).val(); }).first();
        if ($empty.length) { $empty.val(String(res.row.productid)).trigger('change'); } else { puAddLine(res.row.productid); }
        $('#qpdPanel').prop('hidden', true); $('#qpdName').val(''); $('#qpdPurchase').val('Carton'); $('#qpdSales').val('Piece'); $('#qpdRatio').val('1');
        toastr.success(res.message);
        table.ajax.reload(null, false);
      }).always(function () { $b.prop('disabled', false); });
    });
</script>
<!-- ===================== Discount and VAT in Sales (overrides by name; the old code stays) ===================== -->
<script nonce="<?= $n ?>">
(function () {
    /* ---- Fields in the sale modal, totals in its footer, rows in the invoice ---- */
    $('#saNote').closest('.form-group').after(
        '<div class="form-group"><label for="saDiscount">Discount ($)</label>' +
        '<input type="number" class="form-control" id="saDiscount" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0">' +
        '<div class="invalid-feedback">Discount must be 0 or more, with up to 2 decimals, and not more than the subtotal.</div></div>' +
        '<div class="form-group"><label for="saVat">VAT</label>' +
        '<select class="form-control" id="saVat"><option value="">No VAT</option></select>' +
        '<div class="invalid-feedback">Select a valid VAT.</div></div>');
    $('#saFootTotal').parent().before(
        '<div>Subtotal: <strong id="saFootSub">$0.00</strong></div>' +
        '<div>Discount: <strong id="saFootDisc">$0.00</strong></div>' +
        '<div>VAT: <strong id="saFootVat">$0.00</strong></div>');
    $('#invTotal').closest('.inv-row').before(
        '<div class="inv-row inv-tax" hidden><span>Subtotal</span><span id="invSub"></span></div>' +
        '<div class="inv-row inv-tax" hidden><span>Discount</span><span id="invDisc"></span></div>' +
        '<div class="inv-row inv-tax" hidden><span id="invVatLbl">VAT</span><span id="invVat"></span></div>');

    SA_MAP.discountamount = '#saDiscount';
    SA_MAP.vatrate = '#saVat';

    function saDiscMinor() { var v = $.trim($('#saDiscount').val()) || '0'; return RE_PAID.test(v) ? toMinor(v, 2) : 0n; }
    function saVatRate2() { var v = $('#saVat').val() || ''; return /^\d{1,3}(\.\d{1,2})?$/.test(v) ? toMinor(v, 2) : 0n; }

    /* ---- Recalculation: subtotal - discount + VAT = total (the old validation then uses this total) ---- */
    saRecalc = function () {
        var sub = 0n, cost = 0n, taken = {};
        saBlocked = false;
        $('#saLinesBody tr.line-row').each(function () {
            var $tr = $(this), v = saVals($tr), p = SPROD[String(v.item)], t = saLineTotal(v);
            $tr.find('.sl-total').text(t === null ? '$0.00' : minorMoney(t));
            if (t !== null) { sub += t; }
            if (p) {
                $tr.find('.sl-help').text('Available: ' + fmtInt(p.quantity) + ' ' + p.salesunit);
                if (saQtyOk(v)) {
                    var left = BigInt(p.quantity) - (taken[v.item] || 0n);
                    if (BigInt(v.qty) > left) { saBlocked = true; $tr.find('.sl-qty').addClass('is-invalid'); $tr.find('.sl-help').text('Only ' + fmtInt(left < 0n ? 0n : left) + ' of ' + p.name + ' available.'); }
                    taken[v.item] = (taken[v.item] || 0n) + BigInt(v.qty);
                    cost += BigInt(v.qty) * toMinor(p.unitcost, 2);
                }
            } else { $tr.find('.sl-help').text(''); }
        });
        var disc = saDiscMinor(), net = sub - disc;
        if (net < 0n) { net = 0n; }
        var vat = (net * saVatRate2() + 5000n) / 10000n, total = net + vat;
        var paidRaw = $.trim($('#saPaid').val()) || '0', paid = RE_PAID.test(paidRaw) ? toMinor(paidRaw, 2) : 0n, bal = total - paid;
        $('#saFootSub').text(minorMoney(sub)); $('#saFootDisc').text(minorMoney(disc)); $('#saFootVat').text(minorMoney(vat));
        $('#saFootTotal').text(minorMoney(total)); $('#saFootPaid').text(minorMoney(paid)); $('#saFootBalance').text(minorMoney(bal < 0n ? 0n : bal));
        $('#saAccountReq').prop('hidden', paid <= 0n);
        $('#btnSaveSale').prop('disabled', saBlocked || saSaving);
        return { total: total, cost: cost, paid: paid, subtotal: sub, discount: disc, vat: vat };
    };

    /* ---- Validation: the old rules first (they now use the grand total), then the discount ---- */
    var oldSaValidate = saValidate;
    saValidate = function () {
        if (!oldSaValidate()) { return false; }
        var raw = $.trim($('#saDiscount').val()) || '0';
        if (!RE_PAID.test(raw)) { mk($('#saDiscount')); return false; }
        if (toMinor(raw, 2) > saRecalc().subtotal) { mk($('#saDiscount'), 'Discount cannot be more than the sale subtotal.'); return false; }
        return true;
    };

    $('#saDiscount').on('input', function () { $(this).removeClass('is-invalid'); saRecalc(); });
    $('#saVat').on('change', function () { $(this).removeClass('is-invalid'); saRecalc(); });

    /* ---- Fill VAT list and values every time the sale modal opens (new sale or edit) ---- */
    $('#saleModal').on('show.bs.modal', function () {
        var rates = (typeof SL !== 'undefined' && SL && SL.vats) ? SL.vats : [], cur = '', disc = '0', found = false;
        if (saEditId && SL.invoice) {
            cur  = toMinorSigned(SL.invoice.vatrate) > 0n ? SL.invoice.vatrate : '';
            disc = SL.invoice.discount;
        }
        var h = '<option value="">No VAT</option>';
        $.each(rates, function (i, r) { if (String(r) === cur) { found = true; } h += '<option value="' + esc(r) + '">' + esc(String(parseFloat(r))) + '%</option>'; });
        if (cur !== '' && !found) { h += '<option value="' + esc(cur) + '">' + esc(String(parseFloat(cur))) + '%</option>'; }
        $('#saVat').html(h).val(cur).removeClass('is-invalid');
        $('#saDiscount').val(disc).removeClass('is-invalid');
        saRecalc();
    });

    /* ---- Send discount and VAT with every sale save / update; fill the invoice rows after saleget ---- */
    function invTax(inv) {
        var d = toMinorSigned(inv.discount) > 0n, v = toMinorSigned(inv.vat) > 0n;
        $('.inv-tax').prop('hidden', !(d || v));
        $('#invSub').text(moneyS(inv.subtotal));
        $('#invDisc').text(minorMoney(-toMinorSigned(inv.discount)));
        $('#invVatLbl').text('VAT' + (v ? ' (' + parseFloat(inv.vatrate) + '%)' : ''));
        $('#invVat').text(moneyS(inv.vat));
    }
    var oldApi = api;
    api = function (data) {
        if (data && (data.action === 'salesave' || data.action === 'saleupdate')) {
            data.discountamount = $.trim($('#saDiscount').val()) || '0';
            data.vatrate = $('#saVat').val() || '';
        }
        var req = oldApi(data);
        if (data && data.action === 'saleget') { req.done(function (res) { if (res && res.success) { invTax(res.data.invoice); } }); }
        return req;
    };

    /* ---- Make Return: show the value scaled to the grand total (same rule as the server) ---- */
    reRecalc = function () {
        var total = 0n, sub = toMinorSigned(RINV.subtotal), grand = toMinorSigned(RINV.total);
        $('#reLinesBody tr.line-row').each(function () {
            var $tr = $(this), q = $.trim($tr.find('.re-qty').val()), t = RE_INT.test(q) ? BigInt(q) * toMinor($tr.attr('data-price'), 2) : 0n;
            if (sub > 0n && sub !== grand) { t = (2n * t * grand + sub) / (2n * sub); }
            $tr.find('.re-total').text(minorMoney(t)); total += t;
        });
        $('#reFootReturn').text(minorMoney(total)); $('#reFootNet').text(minorMoney(toMinorSigned(RINV.net) - total));
    };
})();
</script>
<!-- ===================== VAT: editable box with the default VAT ===================== -->
<script nonce="<?= $n ?>">
(function () {
    var RE_VAT = /^\d{1,3}(\.\d{1,2})?$/;
    var $select = $('#saVat');
    var $group = $select.closest('.form-group');

    /* The old select stays hidden and holds the typed value, so the existing totals and save code read it as is. */
    $select.prop('hidden', true);
    $group.children('label').attr('for', 'saVatText').text('VAT (%)');
    $group.append(
        '<div class="input-group">' +
        '<input type="text" class="form-control" id="saVatText" maxlength="6" inputmode="decimal" placeholder="No VAT">' +
        '<div class="input-group-append">' +
        '<button type="button" class="btn btn-secondary dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" aria-label="Choose VAT"></button>' +
        '<div class="dropdown-menu dropdown-menu-right" id="saVatMenu"></div>' +
        '</div>' +
        '<div class="invalid-feedback">Type a VAT from 0 to 100, with up to 2 decimals.</div>' +
        '</div>');

    function vatText() { return $.trim($('#saVatText').val()); }
    function validRate(v) { return RE_VAT.test(v) && Number(v) <= 100; }
    function shortRate(v) { return String(parseFloat(v)); }

    function syncVat() {
        var v = vatText();
        var value = v === '' ? '' : (validRate(v) ? v : 'invalid');
        $select.empty().append($('<option></option>').val(value));
    }
    function setVat(v) {
        $('#saVatText').val(v).removeClass('is-invalid');
        syncVat();
        saRecalc();
    }

    $('#saVatText').on('input', function () {
        $(this).removeClass('is-invalid');
        syncVat();
        saRecalc();
    });
    $('#saVatMenu').on('click', '.dropdown-item', function () {
        setVat($(this).attr('data-vat'));
    });

    /* Runs after the existing handler, every time the sale modal opens. */
    $('#saleModal').on('show.bs.modal', function () {
        var rates = (SL && SL.vats) ? SL.vats : [];
        var current = '';
        if (saEditId && SL.invoice) {
            current = toMinorSigned(SL.invoice.vatrate) > 0n ? shortRate(SL.invoice.vatrate) : '';
        } else if (rates.length) {
            current = shortRate(rates[0]);
        }
        var menu = '<button type="button" class="dropdown-item" data-vat="">No VAT</button>';
        $.each(rates, function (i, r) {
            menu += '<button type="button" class="dropdown-item" data-vat="' + esc(shortRate(r)) + '">' + esc(shortRate(r)) + '%</button>';
        });
        $('#saVatMenu').html(menu);
        SA_MAP.vatrate = '#saVatText';
        setVat(current);
    });

    /* A wrong VAT stops the save. Then the existing rules run. */
    var prevSaValidate = saValidate;
    saValidate = function () {
        var v = vatText();
        if (v !== '' && !validRate(v)) {
            clr('#saleForm');
            mk($('#saVatText'));
            return false;
        }
        return prevSaValidate();
    };
})();
</script>
<!-- Previous VAT script below is inert (type="text/plain"). Delete it when you want. -->
<script type="text/plain">
<script nonce="<?= $n ?>">
(function () {
    var RE_VAT = /^\d{1,3}(\.\d{1,2})?$/;

    $('#saVat').closest('.form-group').append(
        '<div class="mt-2" id="saVatCustomWrap" hidden>' +
        '<label for="saVatCustom">VAT % <span class="req">*</span></label>' +
        '<input type="number" class="form-control" id="saVatCustom" min="0" max="100" step="0.01" inputmode="decimal" placeholder="Example: 7.5">' +
        '<div class="invalid-feedback">Type a VAT from 0 to 100, with up to 2 decimals.</div></div>');

    function isTyped() { return $('#saVat option:selected').is('[data-typed]'); }
    function validRate(v) { return RE_VAT.test(v) && Number(v) <= 100; }

    /* The "Type VAT %" option carries the typed number as its value, so the existing totals and save code read it as is. */
    function syncTyped() {
        var v = $.trim($('#saVatCustom').val());
        $('#saVat option[data-typed]').val(validRate(v) ? v : 'typed');
    }
    function showTyped() {
        var on = isTyped();
        $('#saVatCustomWrap').prop('hidden', !on);
        SA_MAP.vatrate = on ? '#saVatCustom' : '#saVat';
    }

    $('#saVat').on('change', function () {
        showTyped();
        saRecalc();
        if (isTyped()) { $('#saVatCustom').trigger('focus'); }
    });
    $('#saVatCustom').on('input change', function () {
        $(this).removeClass('is-invalid');
        syncTyped();
        saRecalc();
    });

    /* Runs after the existing handler has filled the VAT list (new sale and edit sale). */
    $('#saleModal').on('show.bs.modal', function () {
        var saved = (SL && SL.vats) ? SL.vats.map(String) : [];
        var cur = (saEditId && SL.invoice && toMinorSigned(SL.invoice.vatrate) > 0n) ? String(SL.invoice.vatrate) : '';
        $('#saVat option[data-typed]').remove();
        $('#saVat').append('<option value="typed" data-typed="1">Type VAT %&hellip;</option>');
        $('#saVatCustom').val('').removeClass('is-invalid');
        if (cur !== '' && saved.indexOf(cur) === -1) {
            $('#saVat option[value="' + cur + '"]').remove();
            $('#saVatCustom').val(String(parseFloat(cur)));
            $('#saVat option[data-typed]').prop('selected', true);
            syncTyped();
        }
        showTyped();
        saRecalc();
    });

    /* "Type VAT %" chosen but empty or wrong: stop the save. Then run the existing rules. */
    var prevSaValidate = saValidate;
    saValidate = function () {
        if (isTyped() && !validRate($.trim($('#saVatCustom').val()))) {
            clr('#saleForm');
            mk($('#saVatCustom'));
            return false;
        }
        return prevSaValidate();
    };
})();
</script>
<style nonce="<?= $n ?>">
#padjTable { width: 100% !important; font-size: 14px; }
#padjTable thead th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); font-weight: 600; }
#padjTable td { vertical-align: middle; padding: .5rem .4rem; }
#padjTable td:last-child { white-space: nowrap; font-size: 0; text-align: center; }
#padjTable td:last-child .act-btn { font-size: 13px; width: 28px; height: 28px; padding: 0; margin: 0 1px; display: inline-flex; align-items: center; justify-content: center; }
#paTotal, #paCost[readonly] { background: var(--surface); font-weight: 600; text-align: right; }
</style>
<script nonce="<?= $n ?>">
/* ===================== Product Adjustments: list, new, edit, delete ===================== */
(function () {
    'use strict';
    var PA = { products: [], accounts: { inventory: [], Increase: [], Decrease: [] } }, PPA = {};
    var listDT = null, editId = 0, saving = false, opening = false;
    var PA_MAP = { productid: '#paProduct', adjustmenttype: '#paType', adjustmentdate: '#paDate', quantity: '#paQty', unitcost: '#paCost',
                   reason: '#paReason', note: '#paNote', inventoryaccountid: '#paInv', counteraccountid: '#paCtr' };

    function opts(list, ph) {
      var h = '<option value="">' + esc(ph) + '</option>';
      $.each(list || [], function (i, r) { h += '<option value="' + Number(r.accountid) + '">' + esc(r.code + ' ' + r.accountname) + '</option>'; });
      return h;
    }
    function setSel(sel, v) { $(sel).val(Number(v) > 0 ? String(v) : ''); if ($(sel).val() === null) { $(sel).val(''); } }

    function setCounter(keep) {
      var t = $('#paType').val();
      $('#paCtr').html(opts(PA.accounts[t] || [], t === 'Decrease' ? 'Select loss account' : (t === 'Increase' ? 'Select gain account' : 'Select type first')));
      setSel('#paCtr', keep);
      $('#paCtrLbl').html((t === 'Decrease' ? 'Loss Account (Expense, Debit)' : (t === 'Increase' ? 'Gain Account (Revenue, Credit)' : 'Gain / Loss Account')) + ' <span class="req">*</span>');
      $('#paInvLbl').html('Inventory Account ' + (t === 'Increase' ? '(Debit)' : (t === 'Decrease' ? '(Credit)' : '')) + ' <span class="req">*</span>');
    }

    function fill(d) {
      PA = d; PPA = {};
      var h = '<option value="">Select product</option>';
      $.each(d.products, function (i, r) { PPA[String(r.productid)] = r; h += '<option value="' + Number(r.productid) + '">' + esc(r.name) + '</option>'; });
      $('#paProduct').html(h);
      $('#paInv').html(opts(d.accounts.inventory, 'Select account'));
      setCounter('');
    }

    function recalc() {
      var p = PPA[String($('#paProduct').val() || '')], t = $('#paType').val(), q = $.trim($('#paQty').val()), dec = t === 'Decrease';
      $('#paCost').prop('readonly', dec);
      if (dec) { $('#paCost').val(p ? p.unitcost : '0.00'); }
      var c = $.trim($('#paCost').val());
      var total = (RE_INT.test(q) && RE_PRICE.test(c)) ? BigInt(q) * toMinor(c, 2) : 0n;
      $('#paTotal').val(minorMoney(total));
      $('#paHelp').text(p ? 'On hand: ' + fmtInt(p.quantity) + ' ' + p.salesunit + (dec ? '. Uses the current unit cost.' : '') : '');
    }

    $('#paProduct').on('change', function () { $(this).removeClass('is-invalid'); if ($('#paType').val() === 'Increase' && !editId) { var p = PPA[String($(this).val() || '')]; $('#paCost').val(p ? p.unitcost : '0.00'); } recalc(); });
    $('#paType').on('change', function () {
      $(this).removeClass('is-invalid');
      var p = PPA[String($('#paProduct').val() || '')];
      if ($(this).val() === 'Increase') { $('#paCost').val(p ? p.unitcost : '0.00'); }
      setCounter(''); recalc();
    });
    $('#paQty, #paCost').on('input change', function () { $(this).removeClass('is-invalid'); recalc(); });
    $('#paDate, #paReason, #paNote, #paInv, #paCtr').on('input change', function () { $(this).removeClass('is-invalid'); });
    $('#padjModal').on('shown.bs.modal', function () { $('#paProduct').trigger('focus'); });

    function reset() {
      $('#padjForm')[0].reset(); clr('#padjForm');
      $('#paCost').prop('readonly', false).val('0.00');
      saving = false; $('#btnSavePadj').prop('disabled', false);
    }

    function openNew() {
      if (opening) { return; }
      opening = true;
      api({ action: 'padjlookups' }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        editId = 0; reset(); fill(res.data);
        $('#padjModalTitle').text('New Product Adjustment');
        $('#paDate').val(ymd(new Date()));
        if (PA.accounts.inventory.length === 1) { setSel('#paInv', PA.accounts.inventory[0].accountid); }
        recalc();
        showOnly('#padjModal');
      }).always(function () { opening = false; });
    }

    function openEdit(id) {
      if (opening) { return; }
      opening = true;
      api({ action: 'padjget', id: id }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        var a = res.data.adj;
        editId = id; reset(); fill(res.data);
        $('#padjModalTitle').text('Edit Product Adjustment #' + id);
        $('#paProduct').val(String(a.productid));
        $('#paType').val(a.adjustmenttype);
        setCounter(a.counteraccountid);
        setSel('#paInv', a.inventoryaccountid);
        $('#paDate').val(a.adjustmentdate); $('#paQty').val(a.quantity); $('#paCost').val(a.unitcost);
        $('#paReason').val(a.reason); $('#paNote').val(a.note);
        recalc();
        showOnly('#padjModal');
      }).always(function () { opening = false; });
    }

    $('#padjForm').on('submit', function (e) {
      e.preventDefault();
      if (saving) { return; }
      clr('#padjForm');
      var pid = $('#paProduct').val() || '', t = $('#paType').val() || '', p = PPA[String(pid)], q = $.trim($('#paQty').val()), c = $.trim($('#paCost').val()) || '0';
      if (!pid) { mk($('#paProduct')); return; }
      if (!t) { mk($('#paType')); return; }
      if (!realDate($.trim($('#paDate').val()))) { mk($('#paDate')); return; }
      if (!RE_INT.test(q) || !/[1-9]/.test(q) || Number(q) > CFG.maxStock) { mk($('#paQty'), 'Quantity must be a whole number from 1 to ' + fmtInt(CFG.maxStock) + '.'); return; }
      if (t === 'Decrease' && !editId && p && Number(q) > Number(p.quantity)) { mk($('#paQty'), 'Only ' + fmtInt(p.quantity) + ' of ' + p.name + ' available.'); return; }
      if (t === 'Increase' && !RE_PRICE.test(c)) { mk($('#paCost')); return; }
      if ($.trim($('#paReason').val()) === '') { mk($('#paReason')); return; }
      if (!$('#paInv').val()) { mk($('#paInv')); return; }
      if (!$('#paCtr').val()) { mk($('#paCtr')); return; }
      saving = true; $('#btnSavePadj').prop('disabled', true);
      var ok = false;
      api({ action: 'padjsave', id: editId, productid: pid, adjustmenttype: t, quantity: q, unitcost: c, adjustmentdate: $.trim($('#paDate').val()),
            reason: $.trim($('#paReason').val()), note: $.trim($('#paNote').val()), inventoryaccountid: $('#paInv').val(), counteraccountid: $('#paCtr').val() })
        .done(function (res) {
          if (res.success) { ok = true; toastr.success(res.message); afterChange(); showOnly('#padjListModal'); return; }
          if (PA_MAP[res.field]) { mk($(PA_MAP[res.field]), res.message); }
          toastr.error(res.message);
        }).always(function () { saving = false; if (!ok) { $('#btnSavePadj').prop('disabled', false); } });
    });

    /* ---------- List ---------- */
    function actions(r) {
      var n = Number(r.id);
      return '<button type="button" class="btn btn-secondary act-btn btn-pa-edit" data-id="' + n + '" title="Edit adjustment" aria-label="Edit adjustment #' + n + '"><i class="fas fa-edit" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-danger act-btn btn-pa-del" data-id="' + n + '" title="Delete adjustment" aria-label="Delete adjustment #' + n + '"><i class="fas fa-trash" aria-hidden="true"></i></button>';
    }
    function initList() {
      listDT = $('#padjTable').DataTable({
        ajax: { url: URL_SELF, type: 'POST', data: function (d) { d.action = 'padjlist'; d.csrf_token = CSRF; }, cache: false, dataSrc: 'data',
                error: function (xhr) { toastr.error('The adjustments list could not be loaded (HTTP ' + (xhr && xhr.status) + ').'); } },
        columns: [
          { data: 'id' }, { data: 'adjustmentdate', className: 'text-nowrap' },
          { data: 'name', render: function (d, t) { return t === 'display' ? esc(d) : d; } },
          { data: 'adjustmenttype', render: function (d, t) { return t === 'display' ? '<span class="badge ' + (d === 'Increase' ? 'st-active' : 'st-expired') + '">' + esc(d) + '</span>' : d; } },
          { data: 'quantity', className: 'text-right text-nowrap', render: function (d, t, r) { return t === 'display' ? esc(fmtInt(d) + ' ' + r.unit) : d; } },
          moneyCol('unitcost'), moneyCol('totalcost'),
          { data: 'reason', render: function (d, t) { return t === 'display' ? esc(d) : d; } },
          { data: null, orderable: false, searchable: false, className: 'text-center text-nowrap', render: function (d, t, r) { return actions(r); } }
        ],
        order: [[0, 'desc']], pageLength: 10, lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
        dom: "<'dt-top'<'dt-len'l><'dt-find'f>><'table-scroll'tr><'row mt-2'<'col-md-5'i><'col-md-7'p>>",
        language: { search: 'Search:', searchPlaceholder: 'Search adjustments...', emptyTable: 'No adjustments found' }
      });
    }
    $('#btnAdjustments').on('click', function () { showOnly('#padjListModal'); });
    $('#padjListModal').on('shown.bs.modal', function () {
      if (!listDT) { initList(); return; }
      listDT.ajax.reload(null, false); listDT.columns.adjust();
    });
    $('#btnPadjNew').on('click', openNew);
    $('#padjTable tbody').on('click', '.btn-pa-edit', function () { openEdit(Number($(this).attr('data-id'))); });
    $('#padjTable tbody').on('click', '.btn-pa-del', function () {
      var d = listDT.row($(this).closest('tr')).data();
      if (!window.confirm('Delete adjustment #' + d.id + ' (' + d.name + ' ' + d.adjustmenttype + ' ' + d.quantity + ')? The stock goes back and its journal entry is removed.')) { return; }
      var $b = $(this).prop('disabled', true);
      api({ action: 'padjdelete', id: d.id }).done(function (res) {
        if (res.success) { toastr.success(res.message); afterChange(); listDT.ajax.reload(null, false); }
        else if (res.blocked) { toastr.warning(res.message); } else { toastr.error(res.message); }
      }).always(function () { $b.prop('disabled', false); });
    });
})();
</script>
<!-- end of pages/products.php -->
<style nonce="<?= $n ?>">
@media print {
    body.invoice-open #invoiceModal .modal-body,
    body.qview-open #quotationViewModal .modal-body,
    body.pview-open #purchaseViewModal .modal-body { padding: 12mm !important; }
}
</style>
<script nonce="<?= $n ?>">
    /* Logo watermark inside the invoice, purchase and quotation sheets (logo, or the farm name as text when there is no logo) */
    function addWatermark(modalSel) {
      var $sheet = $(modalSel).find('.invoice-sheet').first();
      if (!$sheet.length || $sheet.children('.inv-watermark').length) { return; }
      var $text = $('<div class="inv-watermark inv-watermark-text" aria-hidden="true"></div>').text(CFG.farm);
      if (CFG.logo) {
        var $img = $('<img class="inv-watermark" alt="" aria-hidden="true">');
        $img.on('error', function () { $img.replaceWith($text); }).attr('src', CFG.logo);
        $sheet.prepend($img);
      } else {
        $sheet.prepend($text);
      }
    }
    $.each(['#invoiceModal', '#quotationViewModal', '#purchaseViewModal'], function (i, sel) {
      addWatermark(sel);
      $(sel).on('show.bs.modal', function () { addWatermark(sel); });
    });
</script>
<script nonce="<?= $n ?>">
    /* Company profile contact line on the invoice, quotation and purchase sheets */
    function coLine() {
      var p = [];
      if (CFG.phone) { p.push('Tel: ' + CFG.phone); }
      if (CFG.email) { p.push(CFG.email); }
      if (CFG.address) { p.push(CFG.address); }
      return p.join(' | ');
    }
    $.each(['#invoiceModal', '#quotationViewModal', '#purchaseViewModal'], function (i, sel) {
      $(sel).on('show.bs.modal', function () { $(sel).find('.inv-co').text(coLine()); });
    });
</script>
<!-- ===================== Discount: choose $ or % (like VAT) ===================== -->
<script nonce="<?= $n ?>">
(function () {
    var mode = 'amount';
    var $hid = $('#saDiscount'), $grp = $hid.closest('.form-group');

    /* The old input stays as a hidden holder of the DOLLAR discount, so the old totals / validation / save code read it as is. */
    $hid[0].type = 'hidden';
    $grp.children('.invalid-feedback').remove();
    $grp.children('label').attr('for', 'saDiscText').text('Discount ($)');
    $grp.append(
        '<div class="input-group">' +
        '<input type="number" class="form-control" id="saDiscText" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0">' +
        '<div class="input-group-append">' +
        '<button type="button" class="btn btn-secondary dropdown-toggle" id="saDiscBtn" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" aria-label="Choose discount type">$</button>' +
        '<div class="dropdown-menu dropdown-menu-right">' +
        '<button type="button" class="dropdown-item" data-mode="amount">$ Amount</button>' +
        '<button type="button" class="dropdown-item" data-mode="percent">% Percent</button>' +
        '</div></div>' +
        '<div class="invalid-feedback">Discount must be 0 or more, with up to 2 decimals, and not more than the subtotal.</div>' +
        '</div>');

    /* Server errors and old checks that mark #saDiscount now show on the visible box */
    SA_MAP.discountamount = '#saDiscText';
    var prevMk = mk;
    mk = function ($el, msg) { return prevMk($el.is('#saDiscount') ? $('#saDiscText') : $el, msg); };

    function okPct(t) { return /^\d{1,3}(\.\d{1,2})?$/.test(t) && Number(t) <= 100; }

    function subtotal() {
        var s = 0n;
        $('#saLinesBody tr.line-row').each(function () {
            var t = saLineTotal(saVals($(this)));
            if (t !== null) { s += t; }
        });
        return s;
    }

    /* Hidden holder = dollars. "%" is converted here (half up, same rounding as VAT). */
    function syncDisc() {
        var t = $.trim($('#saDiscText').val()) || '0', v = t;
        if (mode === 'percent') {
            if (okPct(t)) {
                var d = (subtotal() * toMinor(t, 2) + 5000n) / 10000n;
                v = (d / 100n).toString() + '.' + (d % 100n).toString().padStart(2, '0');
            } else { v = 'x'; }
        }
        $hid.val(v);
    }

    function setMode(m) {
        mode = m;
        $('#saDiscBtn').text(m === 'percent' ? '%' : '$');
        $grp.children('label').text(m === 'percent' ? 'Discount (%)' : 'Discount ($)');
        $('#saDiscText').attr('max', m === 'percent' ? '100' : '999999999.99').removeClass('is-invalid');
        saRecalc();
    }

    $('#saleModal').on('click', '.dropdown-item[data-mode]', function () { setMode($(this).attr('data-mode')); });
    $('#saDiscText').on('input', function () { $(this).removeClass('is-invalid'); saRecalc(); });

    /* Totals: refresh the dollar value first, then the old footer code runs */
    var prevRecalc = saRecalc;
    saRecalc = function () { syncDisc(); return prevRecalc(); };

    /* Validation: check the typed number first, then the old rules run */
    var prevValidate = saValidate;
    saValidate = function () {
        syncDisc();
        var t = $.trim($('#saDiscText').val());
        if (t !== '' && !(mode === 'percent' ? okPct(t) : RE_PAID.test(t))) {
            clr('#saleForm');
            mk($('#saDiscText'), mode === 'percent' ? 'Type a discount % from 0 to 100, with up to 2 decimals.' : 'Discount must be 0 or more, with up to 2 decimals.');
            return false;
        }
        return prevValidate();
    };

    /* Every time the sale modal opens (runs after the old handler): start in $ mode with the saved dollar discount */
    $('#saleModal').on('show.bs.modal', function () {
        var disc = (saEditId && SL && SL.invoice) ? SL.invoice.discount : '0';
        mode = 'amount';
        $('#saDiscBtn').text('$');
        $grp.children('label').text('Discount ($)');
        $('#saDiscText').attr('max', '999999999.99').val(disc).removeClass('is-invalid');
        saRecalc();
    });
})();
</script>
<!-- ===================== New customer (Individual or Corporate): Sale and Quotation modals ===================== -->
<script nonce="<?= $n ?>">
(function () {
    function cap(s) { return s.charAt(0).toUpperCase() + s.slice(1); }

    function group(p, id, label, max) {
        return '<div class="form-group"><label for="' + p + id + '">' + label + '</label>' +
               '<input type="text" class="form-control" id="' + p + id + '" maxlength="' + max + '">' +
               '<div class="invalid-feedback">One of the fields is too long.</div></div>';
    }

    function panelHtml(p) {
        var P = cap(p);
        return '<div class="quick-panel" id="' + p + 'Panel" role="group" aria-labelledby="' + p + 'Title" hidden>' +
          '<div class="quick-title" id="' + p + 'Title">New customer</div>' +
          '<div class="form-group"><label for="' + p + 'Type">Customer type <span class="req">*</span></label>' +
            '<select class="form-control" id="' + p + 'Type"><option value="Individual">Individual</option><option value="Corporate">Corporate</option></select>' +
            '<div class="invalid-feedback">Select a valid customer type.</div></div>' +
          '<div class="form-group"><label for="' + p + 'Name"><span id="' + p + 'NameText">Customer name</span> <span class="req">*</span></label>' +
            '<input type="text" class="form-control" id="' + p + 'Name" maxlength="150">' +
            '<div class="invalid-feedback">Customer name is required.</div></div>' +
          '<div class="form-group"><label for="' + p + 'Contact" id="' + p + 'ContactText">Contact</label>' +
            '<input type="text" class="form-control" id="' + p + 'Contact" maxlength="50">' +
            '<div class="invalid-feedback">One of the fields is too long.</div></div>' +
          '<div id="' + p + 'RepBox" hidden><div class="quick-title">Representative</div>' +
            group(p, 'RepName', 'Representative name', 150) + group(p, 'RepContact', 'Representative contact', 50) + '</div>' +
          group(p, 'Address', 'Address', 255) +
          '<div class="quick-actions">' +
            '<button type="button" class="btn btn-success btn-sm btn-quick-save" id="btn' + P + 'Save"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>' +
            '<button type="button" class="btn btn-secondary btn-sm" id="btn' + P + 'Cancel">Cancel</button>' +
          '</div></div>';
    }

    function applyType(p) {
        var corp = $('#' + p + 'Type').val() === 'Corporate';
        $('#' + p + 'NameText').text(corp ? 'Company name' : 'Customer name');
        $('#' + p + 'ContactText').text(corp ? 'Company contact' : 'Contact');
        $('#' + p + 'RepBox').prop('hidden', !corp);
        $('#' + p + 'Name').siblings('.invalid-feedback').first().removeData('d').text((corp ? 'Company name' : 'Customer name') + ' is required.');
        if (!corp) { $('#' + p + 'RepName, #' + p + 'RepContact').val(''); }
    }

    function resetPanel(p) {
        clr('#' + p + 'Panel');
        $('#' + p + 'Panel input').val('');
        $('#' + p + 'Type').val('Individual');
        applyType(p);
    }

    function closePanel(p) {
        $('#' + p + 'Panel').prop('hidden', true);
        $('#btn' + cap(p) + 'Add').attr('aria-expanded', 'false');
        resetPanel(p);
    }

    // Rebuild a customer select and keep its value (Walk-in stays on top)
    function rebuild(sel, list) {
        var cur = $(sel).val(), h = '<option value="">Select customer</option><option value="walkin">Walk-in</option>';
        $.each(list || [], function (i, r) { h += '<option value="' + Number(r.customerid) + '">' + esc(r.name) + '</option>'; });
        $(sel).html(h);
        $(sel).val(cur == null ? '' : cur);
    }

    var FIELDMAP = { customertype: 'Type', name: 'Name', contact: 'Contact', representativename: 'RepName', representativecontact: 'RepContact', address: 'Address' };

    function save(c) {
        if (c.busy) { return; }
        var p = c.p, P = cap(p), corp = $('#' + p + 'Type').val() === 'Corporate';
        clr('#' + p + 'Panel');
        var v = {
            type: $('#' + p + 'Type').val(), name: $.trim($('#' + p + 'Name').val()), contact: $.trim($('#' + p + 'Contact').val()),
            repname: corp ? $.trim($('#' + p + 'RepName').val()) : '', repcontact: corp ? $.trim($('#' + p + 'RepContact').val()) : '',
            address: $.trim($('#' + p + 'Address').val())
        };
        if (v.type !== 'Individual' && v.type !== 'Corporate') { mk($('#' + p + 'Type')); return; }
        if (v.name === '') { mk($('#' + p + 'Name'), (corp ? 'Company name' : 'Customer name') + ' is required.'); return; }
        if (v.name.toLowerCase() === String(WALKIN).toLowerCase()) { mk($('#' + p + 'Name'), 'The name "' + WALKIN + '" is reserved. Choose another name.'); return; }
        var lens = [['Name', v.name, 150], ['Contact', v.contact, 50], ['RepName', v.repname, 150], ['RepContact', v.repcontact, 50], ['Address', v.address, 255]];
        for (var i = 0; i < lens.length; i++) {
            if (lens[i][1].length > lens[i][2]) { mk($('#' + p + lens[i][0])); return; }
        }
        c.busy = true;
        var $b = $('#btn' + P + 'Save').prop('disabled', true);
        api({ action: 'customersave', customertype: v.type, name: v.name, contact: v.contact, representativename: v.repname, representativecontact: v.repcontact, address: v.address })
          .done(function (res) {
            if (res.success) {
                var item = { customerid: res.row.customerid, name: res.row.name };
                SL.customers = (SL.customers || []).concat([item]).sort(byNm);
                QL.customers = (QL.customers || []).concat([item]).sort(byNm);
                rebuild('#saCustomer', SL.customers);
                rebuild('#quCustomer', QL.customers);
                $(c.sel).val(String(item.customerid)).trigger('change');
                toastr.success(res.message);
                closePanel(p);
                return;
            }
            if (FIELDMAP[res.field]) { mk($('#' + p + FIELDMAP[res.field]), res.message); }
            toastr.error(res.message);
        }).always(function () { c.busy = false; $b.prop('disabled', false); });
    }

    $.each([
        { p: 'qcs', sel: '#saCustomer', walk: '#saWalkinWrap', modal: '#saleModal' },
        { p: 'qcq', sel: '#quCustomer', walk: '#quWalkinWrap', modal: '#quotationModal' }
    ], function (i, c) {
        var p = c.p, P = cap(p);
        c.busy = false;
        $(c.walk).before('<button type="button" class="btn btn-quick-add btn-sm mt-1" id="btn' + P + 'Add" aria-expanded="false" aria-controls="' + p + 'Panel"><i class="fas fa-user-plus mr-1" aria-hidden="true"></i> New customer</button>');
        $(c.walk).after(panelHtml(p));

        $('#btn' + P + 'Add').on('click', function () {
            var open = !$('#' + p + 'Panel').prop('hidden');
            if (open) { closePanel(p); return; }
            resetPanel(p);
            $('#' + p + 'Panel').prop('hidden', false);
            $(this).attr('aria-expanded', 'true');
            $('#' + p + 'Name').trigger('focus');
        });
        $('#btn' + P + 'Cancel').on('click', function () { closePanel(p); });
        $('#btn' + P + 'Save').on('click', function () { save(c); });
        $('#' + p + 'Type').on('change', function () { $(this).removeClass('is-invalid'); applyType(p); });
        $('#' + p + 'Panel').on('input', 'input', function () { $(this).removeClass('is-invalid'); });
        $(document).on('keydown', '#' + p + 'Panel input', function (e) {   // Enter saves the panel, never the sale form behind it
            if (e.key === 'Enter') { e.preventDefault(); $('#btn' + P + 'Save').trigger('click'); }
        });
        $(c.modal).on('show.bs.modal', function () { closePanel(p); });
    });
})();
</script>
<!-- ===================== Use the customer's deposit in Sales (NEW) ===================== -->
<script nonce="<?= $n ?>">
(function () {
    var depAvail = 0n, depSeq = 0, lastT = { total: 0n, paid: 0n };

    /* ---- Fields in the sale modal, footer row, invoice row ---- */
    $('#saPaid').closest('.form-group').after(
        '<div class="form-group sa-dep" hidden><label for="saDeposit">Deposit Used ($)</label>' +
        '<div class="input-group">' +
        '<input type="number" class="form-control" id="saDeposit" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0">' +
        '<div class="input-group-append"><button type="button" class="btn btn-secondary" id="btnSaDepMax" title="Use the most that is possible">Max</button></div>' +
        '<div class="invalid-feedback" id="saDepFb">Deposit used must be 0 or more, with up to 2 decimals.</div></div>' +
        '<div class="helper-line" id="saDepHelp" aria-live="polite"></div></div>' +
        '<div class="form-group sa-dep" hidden><label for="saDepAcc">Debit Account: Customer Deposit</label>' +
        '<select class="form-control" id="saDepAcc"><option value="">Select account</option></select>' +
        '<div class="invalid-feedback" id="saDepAccFb">Select the Customer Deposit (debit) account.</div></div>');
    $('#saFootPaid').parent().after('<div>Deposit used: <strong id="saFootDep">$0.00</strong></div>');
    $('#invPaid').closest('.inv-row').after('<div class="inv-row inv-dep" hidden><span>Deposit used</span><span id="invDep"></span></div>');

    /* Server errors point to the new fields */
    if (typeof SA_FIELDS !== 'undefined') {
        SA_FIELDS.depositamount = ['#saDeposit', '#saDepFb'];       SA_DEFAULTS.depositamount = $('#saDepFb').text();
        SA_FIELDS.depositaccountid = ['#saDepAcc', '#saDepAccFb'];  SA_DEFAULTS.depositaccountid = $('#saDepAccFb').text();
    }
    if (typeof SA_MAP !== 'undefined') { SA_MAP.depositamount = '#saDeposit'; SA_MAP.depositaccountid = '#saDepAcc'; }

    /* ---- Helpers ---- */
    function depMinor() { var v = $.trim($('#saDeposit').val()) || '0'; return RE_PAID.test(v) ? toMinor(v, 2) : 0n; }
    function depPlain(m) { return (m / 100n).toString() + '.' + (m % 100n).toString().padStart(2, '0'); }
    function depMark($el, msg) { $el.addClass('is-invalid').closest('.form-group').find('.invalid-feedback').first().text(msg); $el.trigger('focus'); }
    function depLocked() { return typeof saLocked !== 'undefined' && !!saLocked; }
    function depIsWalkin() { return $('#saCustomer').val() === 'walkin'; }

    // Fields show only for a registered customer who has a deposit (or when the sale already uses one)
    function depRender() {
        var cust = String($('#saCustomer').val() || ''), real = cust !== '' && cust !== 'walkin';
        var show = real && (depAvail > 0n || depMinor() > 0n);
        $('.sa-dep').prop('hidden', !show);
        $('#saDepHelp').text(show ? 'Available deposit: ' + minorMoney(depAvail) : '');
        if (!show) { $('#saDeposit').val('0'); }
    }

    // Available deposit of the chosen customer (late answers are ignored)
    function depLoad() {
        var v = String($('#saCustomer').val() || ''), seq = ++depSeq;
        if (!v || v === 'walkin') { depAvail = 0n; depRender(); saRecalc(); return; }
        $.ajax({ url: URL_SELF, type: 'POST', dataType: 'json',
                 data: { action: 'depositbalance', csrf_token: CSRF, customerid: v, invoiceid: (typeof saEditId !== 'undefined' ? saEditId : 0) || 0 } })
            .done(function (res) {
                if (seq !== depSeq || !res || !res.success) { return; }
                depAvail = toMinorSigned(res.data.balance);
                depRender(); saRecalc();
            });
    }

    /* ---- Footer: the old totals run first, then Balance due = total - paid - deposit ---- */
    var prevRecalc = saRecalc;
    saRecalc = function () {
        var t = prevRecalc();
        if (t && t.total !== undefined) { lastT = t; }
        var dep = depMinor(), bal = lastT.total - lastT.paid - dep;
        $('#saFootDep').text(minorMoney(dep));
        $('#saFootBalance').text(minorMoney(bal < 0n ? 0n : bal));
        return t;
    };

    /* ---- Validation: the deposit rules first, then the old rules run ---- */
    var prevValidate = saValidate;
    saValidate = function () {
        $('#saDeposit, #saDepAcc').removeClass('is-invalid');
        var raw = $.trim($('#saDeposit').val()) || '0';
        if (!RE_PAID.test(raw)) { depMark($('#saDeposit'), 'Deposit used must be 0 or more, with up to 2 decimals.'); return false; }
        var dep = toMinor(raw, 2);
        if (dep > 0n && !depLocked()) {
            if (depIsWalkin()) { depMark($('#saDeposit'), 'A walk-in customer has no deposit.'); return false; }
            if (dep > depAvail) { depMark($('#saDeposit'), 'Deposit used is more than the available deposit (' + minorMoney(depAvail) + ').'); return false; }
            var t = saRecalc();
            if (dep + t.paid > t.total) { depMark($('#saDeposit'), 'Paid amount plus deposit used cannot be more than the total.'); return false; }
            if (!$('#saDepAcc').val()) { depMark($('#saDepAcc'), 'Select the Customer Deposit (debit) account.'); return false; }
        }
        return prevValidate();
    };

    /* ---- Send the deposit with every save / update; show it on the invoice ---- */
    var prevApi = api;
    api = function (data) {
        if (data && (data.action === 'salesave' || data.action === 'saleupdate')) {
            data.depositamount = $.trim($('#saDeposit').val()) || '0';
            data.depositaccountid = $('#saDepAcc').val() || 0;
        }
        var req = prevApi(data);
        if (data && data.action === 'saleget') {
            req.done(function (res) {
                if (!res || !res.success) { return; }
                var dep = toMinorSigned(res.data.invoice.deposit || '0');
                $('.inv-dep').prop('hidden', dep <= 0n);
                $('#invDep').text(minorMoney(dep));
            });
        }
        return req;
    };

    /* ---- Events ---- */
    $('#saDeposit').on('input', function () { $(this).removeClass('is-invalid'); saRecalc(); });
    $('#saDepAcc').on('change', function () { $(this).removeClass('is-invalid'); });
    $('#btnSaDepMax').on('click', function () {
        var room = lastT.total - lastT.paid;
        if (room < 0n) { room = 0n; }
        $('#saDeposit').val(depPlain(depAvail < room ? depAvail : room)).removeClass('is-invalid');
        saRecalc();
    });
    $('#saCustomer').on('change', function () { $('#saDeposit').val('0'); depLoad(); });

    /* ---- Every time the sale modal opens (new sale or edit) ---- */
    $('#saleModal').on('show.bs.modal', function () {
        var inv = (typeof saEditId !== 'undefined' && saEditId && typeof SL !== 'undefined' && SL && SL.invoice) ? SL.invoice : null;
        var dl  = (typeof SL !== 'undefined' && SL && SL.deposits) ? SL.deposits : { accounts: [], 'default': 0 };
        var h = '<option value="">Select account</option>';
        $.each(dl.accounts || [], function (i, r) { h += '<option value="' + Number(r.accountid) + '">' + esc(r.code + ' ' + r.accountname) + '</option>'; });
        $('#saDepAcc').html(h);
        var want = (inv && Number(inv.depositaccountid) > 0) ? inv.depositaccountid : dl['default'];
        $('#saDepAcc').val(want ? String(want) : '');
        if ($('#saDepAcc').val() === null) { $('#saDepAcc').val(''); }
        $('#saDeposit').val(inv && toMinorSigned(inv.deposit || '0') > 0n ? inv.deposit : '0');
        $('#saDeposit, #saDepAcc').removeClass('is-invalid');
        $('#saDeposit, #saDepAcc, #btnSaDepMax').prop('disabled', depLocked());   // invoice with returns or refunds keeps its deposit
        depAvail = 0n;
        depRender();
        depLoad();
        saRecalc();
    });
})();
</script>
<style nonce="<?= $n ?>">
.select2-container--bootstrap4 .select2-selection { border-radius: 0; border-color: var(--line); min-height: 38px; }
.select2-container--bootstrap4.select2-container--focus .select2-selection,
.select2-container--bootstrap4.select2-container--open .select2-selection { border-color: var(--brand-accent); box-shadow: 0 0 0 2px rgba(22, 160, 74, 0.35); }
.select2-container--bootstrap4 .select2-selection--single .select2-selection__rendered { color: var(--text); line-height: 36px; }
.select2-container--bootstrap4 .select2-dropdown { border-radius: 0; border-color: var(--brand-accent); }
.select2-container--bootstrap4 .select2-results__option--highlighted,
.select2-container--bootstrap4 .select2-results__option--highlighted.select2-results__option[aria-selected=true] { background: var(--brand-accent-dark); color: #ffffff; }
.select2-container--bootstrap4 .select2-search__field { border-radius: 0; }
.lines-table .select2-container--bootstrap4 .select2-selection { min-height: 34px; }
.lines-table .select2-container--bootstrap4 .select2-selection--single .select2-selection__rendered { line-height: 32px; font-size: 14px; }
.is-invalid + .select2-container--bootstrap4 .select2-selection { border-color: var(--danger) !important; }
</style>
<script nonce="<?= $n ?>">
(function () {
    if (!$.fn.select2) { return; }   // CDN not loaded: the plain selects keep working

    /* Make selects searchable (dropdown stays inside the modal so the search box can take focus) */
    function s2(el) {
        $(el).each(function () {
            var $s = $(this);
            if ($s.hasClass('select2-hidden-accessible')) { return; }
            $s.select2({
                theme: 'bootstrap4',
                width: '100%',
                dropdownParent: $s.closest('.modal'),
                minimumResultsForSearch: 0,
                language: { noResults: function () { return 'No match found'; } }
            });
        });
    }

    /* When the existing code sets a value with .val(), the searchable box shows it too */
    var origSet = $.valHooks.select.set;
    $.valHooks.select.set = function (elem, value) {
        var r = origSet.call(this, elem, value);
        if ($(elem).hasClass('select2-hidden-accessible')) { $(elem).trigger('change.select2'); }
        return r;
    };

    /* Cursor goes straight into the search box */
    $(document).on('select2:open', function () {
        var f = document.querySelector('.select2-container--open .select2-search__field');
        if (f) { f.focus(); }
    });

    /* Supplier and Customer */
    s2('#puSupplier, #saCustomer, #quCustomer');

    /* Product on every line (wraps the existing functions, logic unchanged) */
    var oldPuAddLine = puAddLine;
    puAddLine = function () {
        var $tr = oldPuAddLine.apply(this, arguments);
        if ($tr) { s2($tr.find('.pl-product')); }
        return $tr;
    };
    var oldSaAddLine = saAddLine;
    saAddLine = function () {
        var $tr = oldSaAddLine.apply(this, arguments);
        if ($tr) { s2($tr.find('.sl-product')); }
        return $tr;
    };
    var oldQuAddLine = quAddLine;
    quAddLine = function () {
        var $tr = oldQuAddLine.apply(this, arguments);
        if ($tr) { s2($tr.find('.qu-product')); }
        return $tr;
    };

    /* After a modal rebuilds its options, show the real current value */
    $('#purchaseModal, #saleModal, #quotationModal').on('show.bs.modal shown.bs.modal', function () {
        $(this).find('select.select2-hidden-accessible').trigger('change.select2');
    });
})();
</script>
<!-- ===================== Customer position (Sale) and Supplier position (Purchase): information only ===================== -->
<script nonce="<?= $n ?>">
(function () {
    var cpSeq = { sa: 0 }, spSeq = 0;
    var WALKIN_TEXT = 'Walk-in customer: no balance. Paid in full.';
    var NONE_TEXT = 'No supplier: nothing to track. Paid in full.';

    /* ---------- Customer position (Add New Sale / Edit Sale) ---------- */
    function cpRender($box, d) {
        var cls = d.status === 'Receivable' ? 'st-expired' : (d.status === 'Payable' ? 'st-soon' : 'st-active');
        var label = d.status === 'Settled' ? 'Settled' : d.status + ' ' + moneyS(d.amount);
        $box.html('<span class="badge ' + cls + '">' + esc(label) + '</span>' +
            '<div class="cp-nums">' +
            '<span>Receivable (owes us): <strong>' + esc(moneyS(d.receivable)) + '</strong></span>' +
            '<span>Payable (we owe): <strong>' + esc(moneyS(d.payable)) + '</strong></span>' +
            '<span>Deposit balance: <strong>' + esc(moneyS(d.deposit)) + '</strong></span>' +
            '</div>');
    }

    // An answer that arrives after the customer changed is ignored (sequence counter)
    function cpLoad() {
        var $box = $('#saCustPos'), v = String($('#saCustomer').val() || ''), seq = ++cpSeq.sa;
        var invoiceId = (typeof saEditId !== 'undefined' ? saEditId : 0) || 0;
        if (!v) { $box.prop('hidden', true).empty(); return; }
        if (v === 'walkin') { $box.prop('hidden', false).text(WALKIN_TEXT); return; }
        $box.prop('hidden', false).text('Loading customer position\u2026');
        $.ajax({ url: URL_SELF, type: 'POST', dataType: 'json', data: { action: 'customerposition', csrf_token: CSRF, customerid: v, invoiceid: invoiceId } })
            .done(function (res) {
                if (seq !== cpSeq.sa) { return; }
                if (!res.success) { $box.text(res.message); return; }
                if (res.data.walkin) { $box.text(WALKIN_TEXT); return; }
                cpRender($box, res.data);
            })
            .fail(function () { if (seq === cpSeq.sa) { $box.text('The customer position could not be loaded.'); } });
    }

    $('#saCustomer').on('change', cpLoad);
    $('#saleModal').on('show.bs.modal', function () { cpSeq.sa++; $('#saCustPos').prop('hidden', true).empty(); });
    $('#saleModal').on('shown.bs.modal', cpLoad);

    /* ---------- Supplier position (Purchase Product / Edit Purchase) ---------- */
    function spRender($box, d) {
        var cls = d.status === 'Payable' ? 'st-expired' : (d.status === 'Receivable' ? 'st-soon' : 'st-active');
        var label = d.status === 'Settled' ? 'Settled' : d.status + ' ' + moneyS(d.amount);
        $box.html('<span class="badge ' + cls + '">' + esc(label) + '</span>' +
            '<div class="cp-nums">' +
            '<span>Payable (we owe): <strong>' + esc(moneyS(d.payable)) + '</strong></span>' +
            '<span>Receivable (supplier owes us): <strong>' + esc(moneyS(d.receivable)) + '</strong></span>' +
            '<span>Advance balance: <strong>' + esc(moneyS(d.advance)) + '</strong></span>' +
            '</div>');
    }

    function spLoad() {
        var $box = $('#puSupPos'), v = String($('#puSupplier').val() || ''), seq = ++spSeq;
        var purchaseId = (typeof puEditId !== 'undefined' ? puEditId : 0) || 0;
        if (!v) { $box.prop('hidden', true).empty(); return; }
        if (v === 'none') { $box.prop('hidden', false).text(NONE_TEXT); return; }
        $box.prop('hidden', false).text('Loading supplier position\u2026');
        $.ajax({ url: URL_SELF, type: 'POST', dataType: 'json', data: { action: 'supplierposition', csrf_token: CSRF, supplierid: v, purchaseid: purchaseId } })
            .done(function (res) {
                if (seq !== spSeq) { return; }
                if (!res.success) { $box.text(res.message); return; }
                if (res.data.none) { $box.text(NONE_TEXT); return; }
                spRender($box, res.data);
            })
            .fail(function () { if (seq === spSeq) { $box.text('The supplier position could not be loaded.'); } });
    }

    $('#puSupplier').on('change', spLoad);
    $('#purchaseModal').on('show.bs.modal', function () { spSeq++; $('#puSupPos').prop('hidden', true).empty(); });
    $('#purchaseModal').on('shown.bs.modal', spLoad);
})();
</script>
<style nonce="<?= $n ?>">
.jp-table { font-size: 14px; margin-bottom: 0; }
.jp-table thead th, .jp-table tfoot th { background: var(--surface); color: var(--heading); font-weight: 600; }
.jp-table .jp-cr { padding-left: 32px; }
.jp-table .jp-amt { text-align: right; white-space: nowrap; }
</style>
<script nonce="<?= $n ?>">
/* ===================== Journal Entry Preview: Purchase and Sale modals ===================== */
(function () {
    'use strict';

    function box(id) {
        return '<div class="mt-3"><h6 class="lines-title">Journal Entry Preview</h6><div class="table-scroll">' +
            '<table class="table table-bordered table-sm jp-table"><thead><tr><th>Account</th><th class="jp-amt">Debit</th><th class="jp-amt">Credit</th></tr></thead>' +
            '<tbody id="' + id + 'Body"></tbody>' +
            '<tfoot><tr><th>Total</th><th class="jp-amt" id="' + id + 'Dr">$0.00</th><th class="jp-amt" id="' + id + 'Cr">$0.00</th></tr></tfoot></table></div></div>';
    }
    $('#puLinesFb').after(box('jpPu'));
    $('#saLinesFb').after(box('jpSa'));

    function lbl(sel, ph) {
        var $s = $(sel);
        return $s.val() ? $.trim($s.find('option:selected').text()) : ph;
    }

    function draw(id, rows, msg) {
        var $b = $('#' + id + 'Body').empty(), dr = 0n, cr = 0n;
        if (msg) {
            $b.append($('<tr>').append($('<td colspan="3" class="text-danger">').text(msg)));
        } else if (!rows.length) {
            $b.append($('<tr>').append($('<td colspan="3">').text('Enter the items to see the entry.')));
        } else {
            $.each(rows, function (i, r) {
                dr += r.d; cr += r.c;
                $b.append($('<tr>').append(
                    $('<td>').toggleClass('jp-cr', r.c > 0n).text(r.n),
                    $('<td class="jp-amt">').text(r.d > 0n ? minorMoney(r.d) : ''),
                    $('<td class="jp-amt">').text(r.c > 0n ? minorMoney(r.c) : '')
                ));
            });
        }
        $('#' + id + 'Dr').text(minorMoney(dr));
        $('#' + id + 'Cr').text(minorMoney(cr));
    }

    /* ---------- Purchase: Dr inventory per line, Cr paid-from (paid), Cr payable (unpaid) ---------- */
    function puPreview() {
        var by = {}, keys = [], total = 0n, rows = [];
        $('#puLinesBody tr.line-row').each(function () {
            var $tr = $(this), v = puVals($tr);
            if (!RE_QTY4.test(v.qty) || !/[1-9]/.test(v.qty) || !RE_PRICE.test(v.cost)) { return; }
            var t = (toMinor(v.qty, 4) * toMinor(v.cost, 2) + 5000n) / 10000n;   // same rule as the server
            if (t <= 0n) { return; }
            var k = v.debit || '0';
            if (!by[k]) { by[k] = { n: v.debit ? lbl($tr.find('.pl-debit')) : 'Inventory account not selected', a: 0n }; keys.push(k); }
            by[k].a += t; total += t;
        });
        if (total <= 0n) { draw('jpPu', [], ''); return; }
        var raw = $.trim($('#puPaid').val()) || '0', paid = RE_PAID.test(raw) ? toMinor(raw, 2) : 0n, due = total - paid;
        if (due < 0n) { draw('jpPu', [], 'Paid amount cannot be more than the total cost.'); return; }
        $.each(keys, function (i, k) { rows.push({ n: by[k].n, d: by[k].a, c: 0n }); });
        if (paid > 0n) { rows.push({ n: lbl('#puAccount', 'Paid-from account not selected'), d: 0n, c: paid }); }
        if (due > 0n)  { rows.push({ n: lbl('#puPayable', 'Payable account not selected'), d: 0n, c: due }); }
        draw('jpPu', rows, '');
    }

    var prevPu = puRecalc;
    puRecalc = function () { var r = prevPu.apply(this, arguments); puPreview(); return r; };
    $('#puPayable').on('change', puPreview);
    $('#purchaseModal').on('shown.bs.modal', puPreview);

    /* ---------- Sale: Dr receiving, Dr deposit, Dr receivable, Dr COGS; Cr revenue, Cr inventory per line ---------- */
    function saPreview(t) {
        if (!t) { return; }
        var by = {}, keys = [], cost = 0n, rows = [];
        $('#saLinesBody tr.line-row').each(function () {
            var $tr = $(this), v = saVals($tr), p = SPROD[String(v.item)];
            if (!p || !saQtyOk(v)) { return; }
            var c = BigInt(v.qty) * toMinor(p.unitcost, 2);
            if (c <= 0n) { return; }
            var k = v.inv || '0';
            if (!by[k]) { by[k] = { n: v.inv ? lbl($tr.find('.sl-inv')) : 'Inventory account not selected', a: 0n }; keys.push(k); }
            by[k].a += c; cost += c;
        });
        if (t.total <= 0n) { draw('jpSa', [], ''); return; }
        var dr = $.trim($('#saDeposit').val()) || '0', dep = RE_PAID.test(dr) ? toMinor(dr, 2) : 0n, due = t.total - t.paid - dep;
        if (due < 0n) { draw('jpSa', [], 'Paid amount plus deposit used cannot be more than the total.'); return; }
        if (t.paid > 0n) { rows.push({ n: lbl('#saAccount', 'Receiving account not selected'), d: t.paid, c: 0n }); }
        if (dep > 0n)    { rows.push({ n: lbl('#saDepAcc', 'Customer Deposit account not selected'), d: dep, c: 0n }); }
        if (due > 0n)    { rows.push({ n: lbl('#saReceivable', 'Receivable account not selected'), d: due, c: 0n }); }
        if (cost > 0n)   { rows.push({ n: lbl('#saCogs', 'Cost of Goods Sold account not selected'), d: cost, c: 0n }); }
        rows.push({ n: lbl('#saRevenue', 'Sales Revenue account not selected'), d: 0n, c: t.total });
        $.each(keys, function (i, k) { rows.push({ n: by[k].n, d: 0n, c: by[k].a }); });
        draw('jpSa', rows, '');
    }

    var prevSa = saRecalc;
    saRecalc = function () { var t = prevSa.apply(this, arguments); saPreview(t); return t; };
    $('#saRevenue, #saReceivable, #saCogs, #saAccount, #saDepAcc').on('change', function () { saRecalc(); });
    $('#saleModal').on('shown.bs.modal', function () { saRecalc(); });

    draw('jpPu', [], '');
    draw('jpSa', [], '');
})();
</script>
<!-- ===================== Payment list: Show all, My list (stars), Default (administrator). Saved in the database. ===================== -->
<style nonce="<?= $n ?>">
.pl-tools { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 14px; margin-top: 6px; }
.pl-tools .custom-control-label { font-weight: 400; font-size: 13px; }
.pl-list { max-height: 220px; overflow-y: auto; border: 1px solid var(--line); background: #ffffff; margin-bottom: 8px; }
.pl-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding: 6px 10px; border-bottom: 1px solid var(--line); }
.pl-row:last-child { border-bottom: 0; }
.pl-name { flex: 1 1 auto; min-width: 0; overflow-wrap: anywhere; font-weight: 500; color: var(--heading); }
.pl-empty { padding: 8px 10px; font-size: 13px; color: var(--muted); }
.pl-star { width: 28px; height: 28px; padding: 0; display: inline-flex; align-items: center; justify-content: center; font-size: 13px; background: #ffffff; border: 1px solid var(--line); color: var(--muted); }
.pl-star:hover { background: #ffffff; color: var(--warning); border-color: var(--warning); }
.pl-star.on { color: var(--warning); border-color: var(--warning); }
.pl-def { display: inline-flex; align-items: center; gap: 4px; margin: 0; font-size: 13px; font-weight: 400; white-space: nowrap; }
.pl-ok { margin-top: 4px; font-size: 13px; font-weight: 500; color: var(--brand-accent-dark); }
.pl-ok:empty { margin-top: 0; }
</style>
<script nonce="<?= $n ?>">
(function () {
    'use strict';
    var PAYALL = [], PAYADMIN = false, showAll = false, busy = false;
    var FORMS = {
      pu: { sel: '#puAccount', modal: '#purchaseModal' },
      sa: { sel: '#saAccount', modal: '#saleModal' }
    };

    function on1(v) { return Number(v) === 1; }
    function kindOf(el) { return $(el).closest('#purchaseModal').length ? 'pu' : 'sa'; }
    function find(id) {
      var r = null;
      $.each(PAYALL, function (i, a) { if (Number(a.accountid) === id) { r = a; } });
      return r;
    }

    /* Same rule as the server: my stars, else the default, else everything (the account already used stays) */
    function recompute() {
      var hasStar = false, hasDef = false, any = false;
      $.each(PAYALL, function (i, a) { if (on1(a.star)) { hasStar = true; } if (on1(a.isdefault)) { hasDef = true; } });
      var key = hasStar ? 'star' : (hasDef ? 'isdefault' : '');
      $.each(PAYALL, function (i, a) {
        a.inlist = (!key || on1(a[key]) || on1(a.keep)) ? 1 : 0;
        if (a.inlist === 1) { any = true; }
      });
      if (!any) { $.each(PAYALL, function (i, a) { a.inlist = 1; }); }
    }

    // keepId = the account selected right now (never removed from under the user)
    function pick(keepId) {
      return $.grep(PAYALL, function (a) {
        return showAll || on1(a.inlist) || (keepId && Number(a.accountid) === Number(keepId));
      });
    }

    function rebuild(k) {
      var f = FORMS[k];
      if (!$(f.modal).hasClass('show')) { return; }       // a closed modal reloads its lookups when it opens
      var cur = String($(f.sel).val() || ''), list = pick(cur), h = '<option value="">Select account</option>';
      $.each(list, function (i, r) { h += '<option value="' + Number(r.accountid) + '">' + esc(r.code + ' ' + r.accountname) + '</option>'; });
      $(f.sel).html(h).val(cur);
      if ($(f.sel).val() === null) { $(f.sel).val(''); }
      if (k === 'pu') { PL.accounts = list; puIndex(); puRecalc(); }
      else { SL.accounts = list; saRecalc(); }
    }

    function modeText() {
      var s = 0, d = 0;
      $.each(PAYALL, function (i, a) { if (on1(a.star)) { s++; } if (on1(a.isdefault)) { d++; } });
      var t = s ? 'Using your own list (' + s + ' starred). It overrides the default list.'
                : (d ? 'Using the default list set by the administrator. Star accounts to make your own list.'
                     : 'No list is set yet, so every account is shown. Star accounts to make your own list.');
      return t + (PAYADMIN ? ' As administrator, tick Default to set the list for every user.' : '');
    }

    function render(k, msg) {
      var $p = $(FORMS[k].modal).find('.pl-panel'), h = '';
      if (!PAYALL.length) { h = '<div class="pl-empty">No accounts found.</div>'; }
      $.each(PAYALL, function (i, a) {
        var id = Number(a.accountid), on = on1(a.star), label = a.code + ' ' + a.accountname;
        h += '<div class="pl-row" data-id="' + id + '">' +
             '<button type="button" class="btn pl-star' + (on ? ' on' : '') + '" aria-pressed="' + (on ? 'true' : 'false') + '" title="' + (on ? 'Remove from my list' : 'Add to my list') + '" ' +
             'aria-label="' + esc((on ? 'Remove ' : 'Add ') + label + (on ? ' from' : ' to') + ' my list') + '"><i class="' + (on ? 'fas' : 'far') + ' fa-star" aria-hidden="true"></i></button>' +
             '<span class="pl-name">' + esc(label) + '</span>' +
             (PAYADMIN ? '<label class="pl-def"><input type="checkbox" class="pl-defchk"' + (on1(a.isdefault) ? ' checked' : '') + '> Default</label>' : '') +
             '</div>';
      });
      $p.find('.pl-list').html(h);
      $p.find('.pl-mode').text(modeText());
      $p.find('.pl-ok').text(msg || '');
    }

    function refresh(k, msg) {
      recompute();
      render(k, msg);
      rebuild('pu');
      rebuild('sa');
    }

    /* ---------- Controls under both selects ---------- */
    function tools(p) {
      return '<div class="pl-tools">' +
        '<div class="custom-control custom-checkbox"><input type="checkbox" class="custom-control-input pl-all" id="' + p + 'PayAll">' +
        '<label class="custom-control-label" for="' + p + 'PayAll">Show all</label></div>' +
        '<button type="button" class="btn btn-secondary btn-sm pl-manage" aria-expanded="false" aria-controls="' + p + 'PayPanel"><i class="far fa-star mr-1" aria-hidden="true"></i> My list</button>' +
        '</div>' +
        '<div class="quick-panel pl-panel" id="' + p + 'PayPanel" role="group" aria-labelledby="' + p + 'PayTitle" hidden>' +
        '<div class="quick-title" id="' + p + 'PayTitle">Payment list</div>' +
        '<div class="helper-line pl-mode" aria-live="polite"></div>' +
        '<div class="pl-list"></div>' +
        '<div class="pl-ok" role="status" aria-live="polite"></div>' +
        '<div class="quick-actions"><button type="button" class="btn btn-secondary btn-sm pl-reset">Use default list</button>' +
        '<button type="button" class="btn btn-secondary btn-sm pl-close">Close</button></div></div>';
    }
    $('#puAccount').closest('.form-group').append(tools('pu'));
    $('#saAccount').closest('.form-group').append(tools('sa'));

    /* ---------- Take the full list from every lookups answer (new or edit, purchase or sale) ---------- */
    var prevApi = api;
    api = function (data) {
      var req = prevApi(data);
      if (data && /^(purchase|sale)(edit)?lookups$/.test(data.action)) {
        req.done(function (res) {
          if (!res || !res.success || !res.data || !res.data.payall || !res.data.payall.length) { return; }
          PAYALL = res.data.payall;
          PAYADMIN = on1(res.data.payadmin);
          if (showAll) { res.data.accounts = pick(0); }   // callers read res.data.accounts after this
        });
      }
      return req;
    };

    /* ---------- Events ---------- */
    $(document).on('change', '.pl-all', function () {
      showAll = this.checked;
      $('.pl-all').prop('checked', showAll);
      rebuild('pu');
      rebuild('sa');
    });

    $(document).on('click', '.pl-manage', function () {
      var k = kindOf(this), $p = $(FORMS[k].modal).find('.pl-panel'), open = $p.prop('hidden');
      if (open) { render(k); }
      $p.prop('hidden', !open);
      $(this).attr('aria-expanded', open ? 'true' : 'false');
    });
    $(document).on('click', '.pl-close', function () {
      var k = kindOf(this);
      $(FORMS[k].modal).find('.pl-panel').prop('hidden', true);
      $(FORMS[k].modal).find('.pl-manage').attr('aria-expanded', 'false').trigger('focus');
    });

    $(document).on('click', '.pl-star', function () {
      if (busy) { return; }
      var k = kindOf(this), id = Number($(this).closest('.pl-row').attr('data-id')), a = find(id);
      if (!a) { return; }
      var on = !on1(a.star);
      busy = true;
      $(this).prop('disabled', true);
      api({ action: 'paylistset', scope: 'me', accountid: id, on: on ? 1 : 0 }).done(function (res) {
        if (!res.success) { toastr.error(res.message); render(k); return; }
        a.star = on ? 1 : 0;
        refresh(k, a.code + ' ' + a.accountname + (on ? ' added to' : ' removed from') + ' your list.');
        $(FORMS[k].modal).find('.pl-row[data-id="' + id + '"] .pl-star').trigger('focus');
      }).fail(function () { render(k); }).always(function () { busy = false; });
    });

    $(document).on('change', '.pl-defchk', function () {
      if (busy) { return; }
      var k = kindOf(this), id = Number($(this).closest('.pl-row').attr('data-id')), a = find(id), on = this.checked;
      if (!a) { return; }
      busy = true;
      api({ action: 'paylistset', scope: 'default', accountid: id, on: on ? 1 : 0 }).done(function (res) {
        if (!res.success) { if (res.blocked) { toastr.warning(res.message); } else { toastr.error(res.message); } render(k); return; }
        a.isdefault = on ? 1 : 0;
        refresh(k, 'Default list saved for every user.');
      }).fail(function () { render(k); }).always(function () { busy = false; });
    });

    $(document).on('click', '.pl-reset', function () {
      if (busy) { return; }
      var k = kindOf(this);
      busy = true;
      api({ action: 'paylistreset' }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        $.each(PAYALL, function (i, a) { a.star = 0; });
        refresh(k, res.message);
      }).always(function () { busy = false; });
    });

    /* Every time a modal opens: panel closed, "Show all" shows the current choice */
    $('#purchaseModal, #saleModal').on('show.bs.modal', function () {
      $(this).find('.pl-panel').prop('hidden', true);
      $(this).find('.pl-manage').attr('aria-expanded', 'false');
      $(this).find('.pl-all').prop('checked', showAll);
    });
})();
</script>
<!-- ===================== Auto-fill Paid Amount with the total (editable) ===================== -->
<script nonce="<?= $n ?>">
(function () {
    'use strict';
    var touched = { pu: false, sa: false };

    function plain(m) { return (m / 100n).toString() + '.' + (m % 100n).toString().padStart(2, '0'); }

    /* The user typed in a Paid field: keep his value from now on.
       Capture phase on document, so this runs BEFORE the old input handlers call the recalculation. */
    document.addEventListener('input', function (e) {
        if (!e.target) { return; }
        if (e.target.id === 'puPaid') { touched.pu = true; }
        if (e.target.id === 'saPaid') { touched.sa = true; }
    }, true);

    /* ---------- Purchase Product: Paid = sum of the line totals (Quantity x Unit Cost, half up, same rule as the server) ---------- */
    function puAutoPaid() {
        if (touched.pu || puEditId > 0 || $('#puPaid').prop('disabled')) { return; }
        var total = 0n;
        $('#puLinesBody tr.line-row').each(function () {
            var v = puVals($(this));
            if (RE_QTY4.test(v.qty) && /[1-9]/.test(v.qty) && RE_PRICE.test(v.cost)) {
                total += (toMinor(v.qty, 4) * toMinor(v.cost, 2) + 5000n) / 10000n;
            }
        });
        var s = plain(total);
        if ($('#puPaid').val() !== s) { $('#puPaid').val(s); }
    }
    var prevPuRecalc = puRecalc;
    puRecalc = function () { puAutoPaid(); return prevPuRecalc.apply(this, arguments); };

    /* ---------- Add New Sale: Paid = grand total (after discount and VAT) minus the deposit used ---------- */
    var prevSaRecalc = saRecalc;
    saRecalc = function () {
        var t = prevSaRecalc.apply(this, arguments);
        if (touched.sa || saEditId > 0 || $('#saPaid').prop('disabled') || !t || t.total === undefined) { return t; }
        var depRaw = $.trim($('#saDeposit').val()) || '0';
        var dep = RE_PAID.test(depRaw) ? toMinor(depRaw, 2) : 0n;
        var want = t.total - dep;
        if (want < 0n) { want = 0n; }
        var s = plain(want);
        if ($('#saPaid').val() !== s) {
            $('#saPaid').val(s);
            t = prevSaRecalc.apply(this, arguments);   // refresh balance, footer and journal preview with the new Paid value
        }
        return t;
    };

    /* ---------- Every time a modal opens: start auto-filling again ---------- */
    $('#purchaseModal').on('show.bs.modal', function () { touched.pu = false; });
    $('#saleModal').on('show.bs.modal', function () { touched.sa = false; });
    $('#purchaseModal').on('shown.bs.modal', function () { touched.pu = false; if (puEditId === 0) { puRecalc(); } });
    $('#saleModal').on('shown.bs.modal', function () { touched.sa = false; if (saEditId === 0) { saRecalc(); } });
})();
</script>
<style nonce="<?= $n ?>">
/* ===== Product search per line (shared) ===== */
.sl-holder, .sl-holder + .select2-container { display: none !important; }
.sl-pick { display: flex; gap: 6px; align-items: flex-start; }
.sl-pick .sl-name { flex: 1 1 auto; min-width: 0; }
.sl-pick .sl-unit { flex: 0 0 84px; width: 84px; background-color: var(--surface); }
.sl-search { background-color: #ffffff; background-image: url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%236b727b' stroke-width='2' stroke-linecap='round'><circle cx='11' cy='11' r='7'/><line x1='21' y1='21' x2='16.65' y2='16.65'/></svg>"); background-repeat: no-repeat; background-position: 9px center; background-size: 14px; padding-left: 30px; }
.sl-res-row > td { padding: 0 !important; border: 0 !important; }
.sl-res { border: 1px solid var(--brand-accent); background: #ffffff; margin: 2px 0 8px; box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08); }
.sl-res-head, .sl-res-item { display: grid; grid-template-columns: minmax(0, 1fr) 110px 130px; gap: 8px; padding: 6px 10px; align-items: center; }
.sl-res-head { background: var(--surface); font-size: 12.5px; font-weight: 600; color: var(--heading); border-bottom: 1px solid var(--line); }
.sl-res-head span:last-child, .sl-res-stock { text-align: right; }
.sl-res-list { max-height: 210px; overflow-y: auto; }
.sl-res-item { cursor: pointer; font-size: 14px; border-bottom: 1px solid var(--line); }
.sl-res-item:last-child { border-bottom: 0; }
.sl-res-item.active, .sl-res-item:hover { background: rgba(22, 160, 74, 0.1); }
.sl-res-item.disabled, .sl-res-item.disabled:hover { opacity: .5; cursor: not-allowed; background: transparent; }
.sl-res-name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 500; color: var(--heading); }
.sl-res-empty { padding: 10px; color: var(--muted); font-size: 14px; }
.sl-costcell .sl-cost { color: var(--muted); }

/* ===== Lines box, sections ===== */
.sale-lines-box { border: 1px solid var(--line); padding: 12px; margin-bottom: 14px; background: #ffffff; }
.sale-lines-box .lines-head { margin-top: 0; }
.sale-lines-box .lines-title, #quotationModal .lines-title { font-size: 18px; font-weight: 400; color: var(--heading); }
.sale-addline { display: flex; justify-content: flex-end; margin-top: 8px; }
.sale-tax { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 0 16px; margin-top: 14px; }
.sale-sec { border: 1px solid var(--line); padding: 12px 14px 2px; margin-top: 14px; }
.sale-sec-title { font-size: 15px; font-weight: 600; color: var(--brand-primary); margin-bottom: 10px; }
.sale-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 0 16px; }

/* ===== Fixed columns, no inner scroll, no horizontal scroll ===== */
#saleModal .lines-table, #purchaseModal .lines-table, #quotationModal .lines-table { table-layout: fixed; width: 100%; min-width: 0; }
#saleModal .lines-table th, #saleModal .lines-table td, #purchaseModal .lines-table th, #purchaseModal .lines-table td,
#quotationModal .lines-table th, #quotationModal .lines-table td { padding: 5px 6px; }
#saleModal .lines-scroll, #purchaseModal .lines-scroll, #quotationModal .lines-scroll { max-height: none; overflow: visible; border: 0; }
#saleModal .lines-scroll .lines-table thead th, #purchaseModal .lines-scroll .lines-table thead th, #quotationModal .lines-scroll .lines-table thead th { position: static; box-shadow: none; }
#saleModal .lines-table th:nth-child(1), #quotationModal .lines-table th:nth-child(1) { width: 38% !important; }
#saleModal .lines-table th:nth-child(2), #quotationModal .lines-table th:nth-child(2) { width: 11% !important; }
#saleModal .lines-table th:nth-child(3), #quotationModal .lines-table th:nth-child(3) { width: 13% !important; }
#saleModal .lines-table th:nth-child(4), #quotationModal .lines-table th:nth-child(4) { width: 14% !important; }
#saleModal .lines-table th:nth-child(5), #quotationModal .lines-table th:nth-child(5) { width: 16% !important; }
#saleModal .lines-table th:nth-child(6), #quotationModal .lines-table th:nth-child(6) { width: 8% !important; }
#purchaseModal .lines-table th:nth-child(1) { width: 36% !important; }
#purchaseModal .lines-table th:nth-child(2) { width: 13% !important; }
#purchaseModal .lines-table th:nth-child(3) { width: 14% !important; }
#purchaseModal .lines-table th:nth-child(4) { width: 14% !important; }
#purchaseModal .lines-table th:nth-child(5) { width: 15% !important; }
#purchaseModal .lines-table th:nth-child(6) { width: 8% !important; }

@media (max-width: 991px) {
  .sale-tax, .sale-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .modal .lines-table.sl-cards, .modal .lines-table.sl-cards tbody { display: block; width: 100%; min-width: 0; }
  .modal .lines-table.sl-cards thead { display: none; }
  .modal .lines-table.sl-cards tr.line-row { display: block; border: 1px solid var(--line); margin: 0 0 10px; padding: 6px 8px; background: #ffffff; }
  .modal .lines-table.sl-cards tr.line-row > td { display: flex; align-items: center; gap: 8px; width: 100% !important; border: 0; padding: 4px 0; }
  .modal .lines-table.sl-cards tr.line-row > td::before { content: attr(data-label); flex: 0 0 38%; font-size: 13px; font-weight: 500; color: var(--muted); }
  .modal .lines-table.sl-cards tr.line-row > td.sl-prod-cell { display: block; }
  .modal .lines-table.sl-cards tr.line-row > td.sl-prod-cell::before { display: none; }
  .modal .lines-table.sl-cards tr.line-row > td .form-control { flex: 1 1 auto; width: auto; }
  .modal .lines-table.sl-cards tr.line-row > td.num-cell { padding-top: 4px; }
  .modal .lines-table.sl-cards tr.line-row > td:last-child { justify-content: flex-end; }
  .modal .lines-table.sl-cards tr.line-row > td:last-child::before { display: none; }
  .modal .lines-table.sl-cards tr.sl-res-row { display: block; }
  .modal .lines-table.sl-cards tr.sl-res-row > td { display: block; width: 100% !important; }
}
@media (max-width: 575px) {
  .sale-tax, .sale-grid { grid-template-columns: 1fr; }
  .sl-res-head, .sl-res-item { grid-template-columns: minmax(0, 1fr) 70px 90px; }
}
</style>
<script nonce="<?= $n ?>">
(function () {
    'use strict';
    var uid = 0;

    function closeAll() { $('.sl-res-row').prop('hidden', true); }
    $(document).on('mousedown.slp', function (e) { if (!$(e.target).closest('.sl-res-row, .sl-pick').length) { closeAll(); } });
    // Removing a line also removes its results row (capture phase: runs before the old remove handlers)
    document.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('.btn-sl-remove, .btn-pl-remove, .btn-qu-remove') : null;
        if (!b) { return; }
        var tr = b.closest('tr'), u = tr ? tr.getAttribute('data-uid') : null;
        if (u) { $('.sl-res-row[data-for="' + u + '"]').remove(); }
    }, true);

    function decorate($tr, c) {
        if ($tr.data('slp')) { return; }
        $tr.data('slp', 1);
        var id = ++uid, $sel = $tr.find(c.sel).first(), $td = $sel.closest('td'), typing = false, useQ = false;
        $tr.attr('data-uid', id);
        $sel.addClass('sl-holder');
        $td.addClass('sl-prod-cell');
        var $pick = $('<div class="sl-pick"><input type="text" class="form-control sl-search sl-name" placeholder="Name" aria-label="Product name" autocomplete="off">' +
                      '<input type="text" class="form-control sl-unit" placeholder="Unit" aria-label="Unit" readonly tabindex="-1"></div>');
        $td.prepend($pick);
        var $name = $pick.find('.sl-name'), $unit = $pick.find('.sl-unit');
        if (c.cost) { $tr.find(c.qty).closest('td').after('<td class="num-cell sl-costcell"><output class="sl-cost">-</output></td>'); }
        $tr.children('td').each(function (i) { $(this).attr('data-label', c.labels[i] || ''); });
        var $res = $('<tr class="sl-res-row" hidden data-for="' + id + '"><td colspan="' + $tr.children('td').length + '"><div class="sl-res" role="listbox">' +
                     '<div class="sl-res-head"><span>Product</span><span>Unit</span><span>Stock</span></div><div class="sl-res-list"></div></div></td></tr>');
        $tr.after($res);
        var $list = $res.find('.sl-res-list');

        function find(v) {
            var r = null;
            $.each(c.src(), function (i, p) { if (String(p.productid) === v) { r = p; return false; } });
            return r;
        }
        function sync() {
            var p = find(String($sel.val() || ''));
            if (p) { $name.val(p.name); $unit.val(p[c.unit] || ''); }
            else { if (!typing) { $name.val(''); } $unit.val(''); }
            if (c.cost) { $tr.find('.sl-cost').text(p ? moneyS(c.costFor ? c.costFor(p) : p.unitcost) : '-'); }
        }
        function render() {
            var q = useQ ? $.trim($name.val()).toLowerCase() : '', list = [], h = '';
            $.each(c.src(), function (i, p) { if (q === '' || String(p.name).toLowerCase().indexOf(q) > -1) { list.push(p); } });
            if (c.zero) {
                var a = [], b = [];
                $.each(list, function (i, p) { (Number(p.quantity) > 0 ? a : b).push(p); });
                list = a.concat(b);
            }
            $.each(list.slice(0, 100), function (i, p) {
                var off = c.zero === 'disable' && Number(p.quantity) <= 0;
                h += '<div class="sl-res-item' + (off ? ' disabled' : '') + '" role="option" aria-disabled="' + (off ? 'true' : 'false') + '" data-id="' + Number(p.productid) + '">' +
                     '<span class="sl-res-name">' + esc(p.name) + '</span><span class="sl-res-unit">' + esc(p[c.unit] || '') + '</span>' +
                     '<span class="sl-res-stock">' + esc(fmtInt(p.quantity)) + ' ' + c.stock + '</span></div>';
            });
            $list.html(h || '<div class="sl-res-empty">No product found</div>');
            $list.find('.sl-res-item:not(.disabled)').first().addClass('active');
        }
        function openRes() { closeAll(); render(); $res.prop('hidden', false); }
        function move(d) {
            var $e = $list.find('.sl-res-item:not(.disabled)');
            if (!$e.length) { return; }
            var i = $e.index($e.filter('.active'));
            i = (i + d + $e.length) % $e.length;
            $list.find('.active').removeClass('active');
            var el = $e.eq(i).addClass('active')[0];
            if (el.scrollIntoView) { el.scrollIntoView({ block: 'nearest' }); }
        }
        function pick(pid) {
            $sel.val(String(pid)).trigger('change');
            closeAll();
            $tr.find(c.qty).trigger('focus');
        }

        $name.on('focus', function () { if ($sel.val()) { useQ = false; this.select(); } });
        $name.on('click', function () { if ($res.prop('hidden')) { openRes(); } });
        $name.on('input', function () {
            $name.removeClass('is-invalid');
            useQ = true; typing = true;
            if ($sel.val()) { $sel.val('').trigger('change'); }
            typing = false;
            openRes();
        });
        $name.on('keydown', function (e) {
            var open = !$res.prop('hidden');
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                if (!open) { openRes(); } else { move(e.key === 'ArrowDown' ? 1 : -1); }
            } else if (e.key === 'Enter') {
                e.preventDefault();                       // never submits the form
                if (open) {
                    var $a = $list.find('.sl-res-item.active');
                    if (!$a.length) { $a = $list.find('.sl-res-item:not(.disabled)').first(); }
                    if ($a.length) { pick(Number($a.attr('data-id'))); }
                }
            } else if (e.key === 'Escape') {
                if (open) { e.preventDefault(); e.stopPropagation(); closeAll(); }   // closes the list only
            } else if (e.key === 'Tab') { closeAll(); }
        });
        $list.on('mousedown', '.sl-res-item', function (e) {
            e.preventDefault();
            if (!$(this).hasClass('disabled')) { pick(Number($(this).attr('data-id'))); }
        });
        $list.on('mouseenter', '.sl-res-item:not(.disabled)', function () { $list.find('.active').removeClass('active'); $(this).addClass('active'); });

        // The hidden select stays the holder: show its saved/selected product, mirror its invalid mark and focus
        $sel.on('change.select2 change.slp', sync);
        $sel.on('focus', function () { $name.trigger('focus'); });
        if (window.MutationObserver) {
            new MutationObserver(function () { $name.toggleClass('is-invalid', $sel.hasClass('is-invalid')); })
                .observe($sel[0], { attributes: true, attributeFilter: ['class'] });
        }
        sync();
    }

    function attach(c) {
        var old = window[c.add];
        window[c.add] = function () {
            var $tr = old.apply(this, arguments);
            if ($tr && $tr.length) { decorate($tr, c); }
            return $tr;
        };
    }
    window.BFPick = { attach: attach };
})();
</script>
<style nonce="<?= $n ?>">
.sl-pick .sl-name.is-invalid { border-color: var(--danger); }
</style>
<script nonce="<?= $n ?>">
(function () {
    'use strict';
    var SAVED = {};

    /* ---- Layout: lines box, preview, discount + VAT, Accounts and payment ---- */
    var $body = $('#saleForm .modal-body');
    var $lh = $body.children('.lines-head'), $ts = $body.children('.table-scroll'), $fb = $('#saLinesFb');
    var $jp = $('#jpSaBody').closest('.mt-3'), $add = $('#btnAddSaleLine');
    var $box = $('<div class="sale-lines-box"></div>');
    $lh.before($box);
    $box.append($lh, $ts, $fb);
    $box.after($jp);
    var $tax = $('<div class="sale-tax"></div>').append($('#saDiscText').closest('.form-group'), $('#saVat').closest('.form-group'));
    $jp.after($tax);
    var $sec = $('<div class="sale-sec"><h6 class="sale-sec-title">Accounts and payment</h6><div class="sale-grid"></div></div>');
    $sec.find('.sale-grid').append(
        $('#saRevenue').closest('.form-group'), $('#saReceivable').closest('.form-group'), $('#saCogs').closest('.form-group'),
        $('#saPaid').closest('.form-group'), $('#saleForm .sa-dep'), $('#saAccount').closest('.form-group'), $('#saNote').closest('.form-group'));
    $tax.after($sec);

    /* ---- Table: Cost Each header, fixed columns, cards on small screens ---- */
    $('#saleModal .lines-table thead th').eq(1).after('<th>Cost Each ($)</th>');
    $('#saleModal .lines-table').addClass('sl-cards');

    /* ---- Saved cost on edit (needs Edits 1 and 2; otherwise the current product cost is shown) ---- */
    var oldApi = api;
    api = function (data) {
        var req = oldApi(data);
        if (data && data.action === 'salelookups') { SAVED = {}; }
        if (data && data.action === 'saleeditlookups') {
            req.done(function (res) {
                SAVED = {};
                if (res && res.success) {
                    $.each(res.data.lines || [], function (i, l) { if (l.costeach !== undefined && SAVED[l.productid] === undefined) { SAVED[l.productid] = l.costeach; } });
                }
            });
        }
        return req;
    };

    BFPick.attach({
        add: 'saAddLine', sel: '.sl-product', qty: '.sl-qty', cost: true, zero: 'disable', unit: 'salesunit', stock: 'in stock',
        labels: ['Product', 'Quantity', 'Cost Each ($)', 'Unit Price ($)', 'Line Total', ''],
        src: function () { return (window.SL && SL.products) || []; },
        costFor: function (p) { return (typeof saEditId !== 'undefined' && saEditId > 0 && SAVED[p.productid] !== undefined) ? SAVED[p.productid] : p.unitcost; }
    });

    /* ---- Preview: hide the COGS row and the inventory credit rows; footer deposit only when not $0.00 ---- */
    function digits(s) { return BigInt(String(s).replace(/[^0-9]/g, '') || '0'); }
    function trimPreview() {
        var cogs = $('#saCogs').val() ? $.trim($('#saCogs option:selected').text()) : 'Cost of Goods Sold account not selected', inv = {};
        $('#saLinesBody .sl-inv').each(function () { inv[$(this).val() ? $.trim($(this).find('option:selected').text()) : 'Inventory account not selected'] = 1; });
        var dr = 0n, cr = 0n;
        $('#jpSaBody tr').each(function () {
            var $td = $(this).children('td');
            if ($td.length !== 3) { return; }
            var l = $.trim($td.eq(0).text()), d = $.trim($td.eq(1).text()), c = $.trim($td.eq(2).text());
            if ((d !== '' && l === cogs) || (c !== '' && inv[l])) { $(this).prop('hidden', true); return; }
            dr += digits(d); cr += digits(c);
        });
        $('#jpSaDr').text(minorMoney(dr));
        $('#jpSaCr').text(minorMoney(cr));
        $('#saFootDep').parent().prop('hidden', $('#saFootDep').text() === '$0.00');
    }
    var prevRecalc = saRecalc;
    saRecalc = function () { var t = prevRecalc.apply(this, arguments); trimPreview(); return t; };
})();
</script>
<script nonce="<?= $n ?>">
(function () {
    'use strict';
    var $body = $('#purchaseForm .modal-body');
    var $lh = $body.children('.lines-head'), $ts = $body.children('.table-scroll'), $fb = $('#puLinesFb');
    var $jp = $('#jpPuBody').closest('.mt-3'), $q = $('#qpdPanel'), $add = $('#btnAddPurchaseLine');
    var $box = $('<div class="sale-lines-box"></div>');
    $lh.before($box);
    $box.append($lh, $ts, $fb, $q);   // "New product" stays in the Lines title row
    var $sec = $('<div class="sale-sec"><h6 class="sale-sec-title">Accounts and payment</h6><div class="sale-grid"></div></div>');
    $sec.find('.sale-grid').append($('#puPaid').closest('.form-group'), $('#puAccount').closest('.form-group'), $('#puPayable').closest('.form-group'), $('#puNote').closest('.form-group'));
    $box.after($sec);
    $sec.after($jp);                                   // Journal Entry Preview stays at the bottom

    $('#purchaseModal .lines-table').addClass('sl-cards');

    BFPick.attach({
        add: 'puAddLine', sel: '.pl-product', qty: '.pl-qty', cost: false, zero: '', unit: 'purchaseunit', stock: 'on hand',
        labels: ['Product', 'Quantity', 'Unit Cost ($)', 'Total Cost ($)', 'Unit Price ($)', ''],
        src: function () { return (window.PL && PL.products) || []; }
    });
})();
</script>
<script nonce="<?= $n ?>">
(function () {
    'use strict';
    $('#quotationModal .lines-table thead th').eq(1).after('<th>Cost Each ($)</th>');
    $('#quotationModal .lines-table').addClass('sl-cards');

    BFPick.attach({
        add: 'quAddLine', sel: '.qu-product', qty: '.qu-qty', cost: true, zero: 'last', unit: 'salesunit', stock: 'in stock',
        labels: ['Product', 'Quantity', 'Cost Each ($)', 'Unit Price ($)', 'Line Total', ''],
        src: function () { return (window.QL && QL.products) || []; }
    });
})();
</script>
<style nonce="<?= $n ?>">
.lines-table .form-control.sl-search,
#saleModal .lines-table .form-control.sl-search,
#purchaseModal .lines-table .form-control.sl-search,
#quotationModal .lines-table .form-control.sl-search {
    padding-left: 30px !important;
    background-position: 9px center !important;
    background-repeat: no-repeat !important;
    background-size: 14px !important;
}
.sl-pick .sl-unit { padding-left: 8px; }
</style>
<style nonce="<?= $n ?>">
/* Per-row inventory selects stay in the DOM (the old logic reads them) but are hidden */
#puLinesBody .pl-debit, #saLinesBody .sl-inv { display: none !important; }
</style>
<script nonce="<?= $n ?>">
/* ===================== One Inventory Account field for Purchase and Sale ===================== */
(function () {
    'use strict';

    function field(id, label) {
        return '<div class="form-group"><label for="' + id + '">' + label + ' <span class="req">*</span></label>' +
               '<select class="form-control" id="' + id + '"><option value="">Select account</option></select>' +
               '<div class="invalid-feedback">Select the inventory account.</div></div>';
    }
    $('#purchaseModal .sale-grid').prepend(field('puInvAll', 'Inventory Account (Debit)'));
    $('#saleModal .sale-grid').prepend(field('saInvAll', 'Inventory Account (Credit)'));

    var CFGS = [
        { all: '#puInvAll', rows: '#puLinesBody .pl-debit', modal: '#purchaseModal', body: '#puLinesBody', sel: '.pl-debit',
          edit: function () { return typeof puEditId !== 'undefined' && puEditId > 0; }, recalc: function () { puRecalc(); } },
        { all: '#saInvAll', rows: '#saLinesBody .sl-inv', modal: '#saleModal', body: '#saLinesBody', sel: '.sl-inv',
          edit: function () { return typeof saEditId !== 'undefined' && saEditId > 0; }, recalc: function () { saRecalc(); } }
    ];

    $.each(CFGS, function (i, c) {
        /* Changing the field sets every line, then the old recalculation and journal preview run once */
        $(c.all).on('change', function () {
            var v = $(this).val() || '';
            $(this).removeClass('is-invalid');
            $(c.rows).val(v);
            c.recalc();
        });

        /* Modal opens: fill the list; new = default account, edit = account of the first line */
        $(c.modal).on('show.bs.modal', function () {
            $(c.all).html(jaOpts('inventory', 'Select account')).removeClass('is-invalid');
            var v;
            if (c.edit()) { v = $(c.body + ' ' + c.sel).first().val() || ''; }
            else { v = String(Number(JA.defaults.inventory) > 0 ? JA.defaults.inventory : ''); $(c.rows).val(v); }
            $(c.all).val(v);
            if ($(c.all).val() === null) { $(c.all).val(''); }
            c.recalc();
        });
    });

    /* New lines take the account of the field (edit code then sets its own saved value after this) */
    var prevPuAdd = puAddLine;
    puAddLine = function () {
        var $tr = prevPuAdd.apply(this, arguments), v = $('#puInvAll').val();
        if ($tr && $tr.length && v) { $tr.find('.pl-debit').val(v); }
        return $tr;
    };
    var prevSaAdd = saAddLine;
    saAddLine = function () {
        var $tr = prevSaAdd.apply(this, arguments), v = $('#saInvAll').val();
        if ($tr && $tr.length && v) { $tr.find('.sl-inv').val(v); }
        return $tr;
    };

    /* Old validation marks the hidden row select: show the error on the visible field instead */
    var prevPuValidate = puValidate;
    puValidate = function () {
        var ok = prevPuValidate.apply(this, arguments);
        if (!ok && $('#puLinesBody .pl-debit.is-invalid').length) {
            $('#puLinesBody .pl-debit').removeClass('is-invalid');
            $('#puInvAll').addClass('is-invalid').trigger('focus');
        }
        return ok;
    };
    var prevSaValidate = saValidate;
    saValidate = function () {
        var ok = prevSaValidate.apply(this, arguments);
        if (!ok && $('#saLinesBody .sl-inv.is-invalid').length) {
            $('#saLinesBody .sl-inv').removeClass('is-invalid');
            $('#saInvAll').addClass('is-invalid').trigger('focus');
        }
        return ok;
    };

    /* Server errors "lines:N:debit" / "lines:N:inventory" also land on the visible field */
    var prevSrvErr = srvErr;
    srvErr = function (map, body, fb, field, msg) {
        if (/^lines:\d+:(debit|inventory)$/.test(field || '')) {
            var $f = body === '#puLinesBody' ? $('#puInvAll') : $('#saInvAll');
            $f.addClass('is-invalid').trigger('focus');
            $(fb).text(msg).prop('hidden', false);
            return;
        }
        return prevSrvErr.apply(this, arguments);
    };
})();
</script>
</body>
</html>