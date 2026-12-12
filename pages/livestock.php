<?php

declare(strict_types=1);

/**
 * pages/livestock.php
 * ---------------------------------------------------------------
 * Bushra Farming and Livestock: Livestock list (sidebar > Livestock).
 *
 * Stock approach: stored integer column livestock.currentstock, set by Add / Edit (0 to 9,999,999).
 * A purchase made from this page adds its head count to currentstock (same rule as pages/purchases.php).
 * A sale made from this page takes its head count out of currentstock (never below 0).
 * A return of a sale puts its head count back into currentstock (never above 9,999,999).
 * Deleting an invoice puts back (animals sold minus animals already returned).
 * A quotation never changes stock. A refund never changes stock.
 *
 * Price names (the ONLY three used in the database, the backend and the frontend):
 *   Purchase Cost ($) = purchasecost  total paid for all animals of a purchase (typed in the Purchase form)
 *   Cost Each ($)     = costeach      Purchase Cost / Quantity, rounded half up to 2 decimals. Calculated ONLY by the backend (dt_cost_each() and action purchasecalc); the browser only displays it
 *   Price Each ($) = priceeach  price you sell one animal for (typed)
 *
 * Columns: livestockid, name, type, currentstock, costeach, priceeach, stage.
 *   costeach     = cost of one animal (0.00 to 9,999,999.99); set by Add / Edit and by the latest purchase
 *   priceeach = Price Each of one animal (0.00 to 9,999,999.99); set by Add / Edit and by the purchase form
 *
 * Required schema (already applied; see the SQL of PART 0, the ALTER below is only a reminder):
 *   ALTER TABLE `livestock`
 *     ADD COLUMN `costeach`  DECIMAL(9,2) NOT NULL DEFAULT 0.00 AFTER `currentstock`,
 *     ADD COLUMN `priceeach`DECIMAL(9,2) NOT NULL DEFAULT 0.00 AFTER `costeach`;
 * Required tables for the sale and quotation modals: quotations, quotationitems, receipts
 * (see bushrafarmingandlivestock_quotations_receipts.sql).
 * Required tables for the invoice, return and refund modals: salereturns, salereturnitems, salerefunds
 * (see the SQL that came with this page). All table and column names are lowercase.
 *
 * One page, many AJAX actions (POST, JSON): list, save, delete, purchaselookups, purchasecalc, purchasesave,
 * salelookups, salesave, quotationlookups, quotationsave, saleslist, saleget, returnsave, refundlookups,
 * refundsave, invoicedelete.
 * Same shell as pages/dashboard.php, same architecture as the Dalsan customers page.
 * There is no invoices.php and no quotations.php: the invoice, the sales list, returns, refunds and the
 * invoice delete are modals of this page.
 *
 * PURCHASE LIVESTOCK (livestock only, one line per purchase):
 *   Tables used (single tenant, all names lowercase, same as pages/purchases.php):
 *     purchases     (purchaseid, supplierid, purchasedate, reference, totalamount, paidamount, paidfromaccountid, note)
 *     purchaseitems (purchaseitemid, purchaseid, itemtype, livestockid, productid, quantity, costeach, priceeach, purchasecost, stockadded)
 *     suppliers     (supplierid, name)
 *     accounts      (accountid, parentaccountid, code, accountname, accounttype, status)
 *     payments      (optional, see BF_PAYMENTS): a missing table or column is logged and skipped.
 *     Optional tables for the available balance of the paying account (same formula as pages/chartofaccounts.php):
 *       receipts.accountid, payments.accountid, accounttransfers.fromaccountid / toaccountid, expenses.paidfromaccountid,
 *       salerefunds.accountid
 *       (each needs an amount column; a missing table or column is logged and counts as 0).
 *
 * ADD NEW SALE (livestock only, one line per sale, written as an invoice):
 *     invoices     (invoiceid, customerid, invoicedate, reference, totalamount, paidamount, receivedinaccountid, note)
 *     invoiceitems (invoiceitemid, invoiceid, itemtype, livestockid, productid, quantity, priceeach, costeach, linetotal)
 *     customers    (customerid, name, primarycontact, address)
 *     receipts     (optional, see BF_RECEIPTS): a missing table or column is logged and skipped.
 *   Database triggers keep invoices (receivedinaccountid when paidamount > 0) and invoiceitems (itemtype) valid.
 *
 * INVOICE, SALES LIST, RETURN, REFUND, DELETE INVOICE (all modals of this page):
 *     salereturns     (returnid, invoiceid, customerid, returndate, totalamount, note)
 *     salereturnitems (returnitemid, returnid, invoiceitemid, livestockid, quantity, priceeach, linetotal)
 *     salerefunds     (refundid, invoiceid, returnid, customerid, accountid, amount, refunddate, note)
 *   Net total   = invoice total minus the value of its returns.
 *   Balance due = net total minus (paid minus refunded), never below 0 (an overpaid invoice shows a credit).
 *   invoices.totalamount and invoices.paidamount are never changed: returns and refunds are separate rows.
 *   Delete invoice removes the refunds, returns, return lines, the automatic receipt, the lines and the invoice in one
 *   transaction. It is blocked when the invoice has product lines or receipts entered on the Receipts page, or when
 *   removing its receipt would make the receiving account balance negative.
 *
 * MAKE QUOTATION (livestock only, 1 to 200 lines, no stock change):
 *     quotations     (quotationid, customerid, quotationdate, validuntil, reference, totalamount, status, note)
 *     quotationitems (quotationitemid, quotationid, livestockid, quantity, priceeach, linetotal)
 *
 * NO LOGIN for now: this page does not check a session or a permission.
 * When login returns, call the auth helpers of ../db.php right after the
 * "NO LOGIN" marker in the request flow below (and pass the user id to dt_log_livestock() / dt_log_purchase() /
 * dt_log_sale() / dt_log_quotation() / dt_log_salereturn() / dt_log_salerefund()).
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

const DT_MAX_NAME   = 150;
const DT_MAX_TYPE   = 100;
const DT_MAX_STOCK  = 9999999;
const DT_MAX_STAGE  = 50;
const DT_MAX_MONEY  = '9,999,999.99'; // display text of the largest cost each / Price Each (DECIMAL(9,2))

const DT_MAX_REFERENCE = 50;
const DT_MAX_NOTE      = 255;
const DT_MAX_LINES     = 200;

const DT_QTY_INT_DIGITS   = 6;  // 999,999 animals per purchase, sale or quotation line (same limit as pages/purchases.php)
const DT_QTY_SCALE        = 4;  // purchaseitems.quantity is decimal(10,4)
const DT_PRICE_INT_DIGITS = 7;  // 9,999,999.99
const DT_PRICE_SCALE      = 2;
const DT_TOTAL_INT_DIGITS = 9;  // 999,999,999.99 (decimal 11,2)
const DT_MAX_TOTAL_MINOR  = 99999999999;
const DT_MAX_PRICE_MINOR  = 999999999; // 9,999,999.99 in minor units (largest cost each / Price Each)

/**
 * Cost Each = Purchase Cost / Quantity, rounded half up to 2 decimals. Integer minor units only, no float.
 *
 * @param int $costMinor Purchase cost in minor units (scale 2).
 * @param int $qty       Quantity (head count), greater than 0.
 *
 * @return int Cost each in minor units (scale 2).
 */
function dt_cost_each(int $costMinor, int $qty): int
{
    return intdiv(2 * $costMinor + $qty, 2 * $qty);
}

const DT_QUOTATION_STATUSES = ['Draft', 'Sent', 'Accepted', 'Rejected', 'Expired'];

/** Double entry: codes of the Chart of Accounts rows used by the journal (posted to the group code itself, no leaf needed). */
const DT_ACC_LIVESTOCK   = '1200'; // Livestock inventory
const DT_ACC_RECEIVABLE  = '1100'; // Accounts Receivable
const DT_ACC_PAYABLE     = '2000'; // Accounts Payable
const DT_ACC_REVENUE     = '4000'; // Sales Revenue
const DT_ACC_COGS        = '5000'; // Cost of Goods Sold

/** Account type each journal code must have in the Chart of Accounts. */
const DT_JOURNAL_TYPES = [
    DT_ACC_LIVESTOCK  => 'Assets',
    DT_ACC_RECEIVABLE => 'Assets',
    DT_ACC_PAYABLE    => 'Liability',
    DT_ACC_REVENUE    => 'Revenue',
    DT_ACC_COGS       => 'Expense',
];

/** Journal roles: account types accepted for each role, and the code pre-selected by default (the old hardcoded accounts). */
const DT_JOURNAL_OPENING = 'livestockopening'; // journalentries.sourcetype of the opening stock entry (varchar(20))

const DT_ROLE_INFO = [
    'inventory'  => ['types' => ['Assets'],    'role' => 'livestockinventory'],
    'receivable' => ['types' => ['Assets'],    'role' => 'receivable'],
    'payable'    => ['types' => ['Liability'], 'role' => 'payable'],
    'revenue'    => ['types' => ['Revenue'],   'role' => 'sales_revenue'],
    'cogs'       => ['types' => ['Expense'],   'role' => 'cogs'],
    'equity'     => ['types' => ['Revenue'], 'role' => 'opening_revenue'], // opening stock credit: Opening Balance Revenue (4100) only
];

/** Old version (equity credit accepted only Equity), never used. Delete it when you want. */
const DT_ROLE_INFO_V3 = [
    'inventory'  => ['types' => ['Assets'],    'role' => 'livestockinventory'],
    'receivable' => ['types' => ['Assets'],    'role' => 'receivable'],
    'payable'    => ['types' => ['Liability'], 'role' => 'payable'],
    'revenue'    => ['types' => ['Revenue'],   'role' => 'sales_revenue'],
    'cogs'       => ['types' => ['Expense'],   'role' => 'cogs'],
    'equity'     => ['types' => ['Equity'],    'role' => 'opening_equity'], // opening stock credit: Opening Balance Equity (3000)
];

/** Old version (role 'inventory'), never used. Delete it when you want. */
const DT_ROLE_INFO_PREV = [
    'inventory'  => ['types' => ['Assets'],    'role' => 'inventory'],
    'receivable' => ['types' => ['Assets'],    'role' => 'receivable'],
    'payable'    => ['types' => ['Liability'], 'role' => 'payable'],
    'revenue'    => ['types' => ['Revenue'],   'role' => 'sales_revenue'],
    'cogs'       => ['types' => ['Expense'],   'role' => 'cogs'],
    'equity'     => ['types' => ['Equity'],    'role' => 'opening_equity'], // opening stock credit: Opening Balance Equity (3000)
];

/** Old version (Equity opening credit), never used. */
const DT_ROLE_INFO_V2 = [
    'inventory'  => ['types' => ['Assets'],    'role' => 'inventory'],
    'receivable' => ['types' => ['Assets'],    'role' => 'receivable'],
    'payable'    => ['types' => ['Liability'], 'role' => 'payable'],
    'revenue'    => ['types' => ['Revenue'],   'role' => 'sales_revenue'],
    'cogs'       => ['types' => ['Expense'],   'role' => 'cogs'],
    'equity'     => ['types' => ['Equity'],    'role' => 'opening_equity'],
];

/** Old version (hard-coded default codes), never used (delete it when you want). */
const DT_ROLE_INFO_V1 = [
    'inventory'  => ['types' => ['Assets'],    'default' => DT_ACC_LIVESTOCK],
    'receivable' => ['types' => ['Assets'],    'default' => DT_ACC_RECEIVABLE],
    'payable'    => ['types' => ['Liability'], 'default' => DT_ACC_PAYABLE],
    'revenue'    => ['types' => ['Revenue'],   'default' => DT_ACC_REVENUE],
    'cogs'       => ['types' => ['Expense'],   'default' => DT_ACC_COGS],
    'equity'     => ['types' => ['Equity'],    'default' => '3000'], // change 3000 to your Opening Balance Equity code
];

/** Old version, never used. */
const DT_ROLE_INFO_OLD = [
    'inventory'  => ['types' => ['Assets'],    'default' => DT_ACC_LIVESTOCK],
    'receivable' => ['types' => ['Assets'],    'default' => DT_ACC_RECEIVABLE],
    'payable'    => ['types' => ['Liability'], 'default' => DT_ACC_PAYABLE],
    'revenue'    => ['types' => ['Revenue'],   'default' => DT_ACC_REVENUE],
    'cogs'       => ['types' => ['Expense'],   'default' => DT_ACC_COGS],
];

const BF_WALKIN_NAME = 'Walk-in'; // name of the customers row used for unregistered customers

const DT_DROPDOWN_MAX      = 5;    // maximum accounts shown per dropdown
const DT_DROPDOWN_FALLBACK = true; // true: a role with no ticked account keeps the old full list; false: shows nothing
const DT_MAX_WALKIN  = 100;       // maximum length of the optional walk-in name

const BF_NO_SUPPLIER_NAME = 'None'; // name of the suppliers row used for purchases without a supplier

const DT_LOGO_FILE = 'bushrofarmingandlivestocklogo.png'; // preferred logo file name
const DT_LOGO_DIRS = ['uploads', 'assets', 'images'];     // folders next to pages/ searched for the logo (in this order)

/** Table and column names of the livestock table (fixed values, never user input). Fix a name here if your schema differs. */
const BF_LIVESTOCK = [
    'table'  => 'livestock',
    'id'     => 'livestockid',
    'name'   => 'name',
    'type'   => 'type',
    'stock'  => 'currentstock',
    'cost'   => 'costeach',
    'price'  => 'priceeach',
    'stage'   => 'stage',
];

/** Max lengths of the contact and address of a quick supplier or customer (the name reuses DT_MAX_NAME). */
const DT_MAX_CONTACT = 50;
const DT_MAX_ADDRESS = 255;
const DT_MAX_REP_NAME    = 150;
const DT_MAX_REP_CONTACT = 50;
const DT_CUSTOMER_TYPES  = ['Individual', 'Corporate'];

/** Table and column names of the livestock types lookup table (fixed values, never user input). */
const BF_LIVESTOCKTYPES = [
    'table' => 'livestocktypes',
    'id'    => 'livestocktypeid',
    'name'  => 'name',
];

/** Table and column names of the livestock statuses lookup table (fixed values, never user input). */
const BF_LIVESTOCKSTAGES = [
    'table' => 'livestockstages',
    'id'    => 'livestockstageid',
    'name'  => 'name',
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
    'linetotal'    => 'totalcost', // DB column renamed: Total Cost
    'stockadded'   => 'stockadded',
];

/** Old version (column linetotal), never used. Delete it when you want. */
const BF_PURCHASEITEMS_V5 = [
    'table'        => 'purchaseitems',
    'id'           => 'purchaseitemid',
    'purchaseid'   => 'purchaseid',
    'itemtype'     => 'itemtype',
    'livestockid'  => 'livestockid',
    'productid'    => 'productid',
    'quantity'     => 'quantity',
    'costeach'     => 'costeach',
    'priceeach' => 'priceeach',
    'linetotal'    => 'linetotal',
    'stockadded'   => 'stockadded',
];

/** Old version, never used (delete it when you want). */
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

/** Table and column names of the invoices table (fixed values, never user input). A sale is one invoice. */
const BF_INVOICES = [
    'table'      => 'invoices',
    'id'         => 'invoiceid',
    'customerid' => 'customerid',
    'date'       => 'invoicedate',
    'reference'  => 'reference',
    'total'      => 'totalamount',
    'paid'       => 'paidamount',
    'account'    => 'receivedinaccountid',
    'note'       => 'note',
];

/** Table and column names of the invoice lines table (fixed values, never user input). */
const BF_INVOICEITEMS = [
    'table'        => 'invoiceitems',
    'id'           => 'invoiceitemid',
    'invoiceid'    => 'invoiceid',
    'itemtype'     => 'itemtype',
    'livestockid'  => 'livestockid',
    'productid'    => 'productid',
    'quantity'     => 'quantity',
    'priceeach' => 'priceeach',
    'costeach'     => 'costeach',
    'linetotal'    => 'linetotal',
];

/** Old version, never used (delete it when you want). */
const BF_INVOICEITEMS_OLD = [
    'table'       => 'invoiceitems',
    'id'          => 'invoiceitemid',
    'invoiceid'   => 'invoiceid',
    'itemtype'    => 'itemtype',
    'livestockid' => 'livestockid',
    'productid'   => 'productid',
    'quantity'    => 'quantity',
    'unitprice'   => 'unitprice',
    'unitcost'    => 'unitcost',
    'linetotal'   => 'linetotal',
];

/** Table and column names of the sale returns table (fixed values, never user input). */
const BF_SALERETURNS = [
    'table'      => 'salereturns',
    'id'         => 'returnid',
    'invoiceid'  => 'invoiceid',
    'customerid' => 'customerid',
    'date'       => 'returndate',
    'total'      => 'totalamount',
    'note'       => 'note',
];

/** Table and column names of the sale return lines table (fixed values, never user input). */
const BF_SALERETURNITEMS = [
    'table'         => 'salereturnitems',
    'id'            => 'returnitemid',
    'returnid'      => 'returnid',
    'invoiceitemid' => 'invoiceitemid',
    'livestockid'   => 'livestockid',
    'quantity'      => 'quantity',
    'priceeach'  => 'priceeach',
    'linetotal'     => 'linetotal',
];

/** Old version, never used (delete it when you want). */
const BF_SALERETURNITEMS_OLD = [
    'table'         => 'salereturnitems',
    'id'            => 'returnitemid',
    'returnid'      => 'returnid',
    'invoiceitemid' => 'invoiceitemid',
    'livestockid'   => 'livestockid',
    'quantity'      => 'quantity',
    'unitprice'     => 'unitprice',
    'linetotal'     => 'linetotal',
];

/** Table and column names of the sale refunds table (fixed values, never user input). */
const BF_SALEREFUNDS = [
    'table'      => 'salerefunds',
    'id'         => 'refundid',
    'invoiceid'  => 'invoiceid',
    'returnid'   => 'returnid',
    'customerid' => 'customerid',
    'accountid'  => 'accountid',
    'amount'     => 'amount',
    'date'       => 'refunddate',
    'note'       => 'note',
];

/** Table and column names of the quotations table (fixed values, never user input). */
const BF_QUOTATIONS = [
    'table'      => 'quotations',
    'id'         => 'quotationid',
    'customerid' => 'customerid',
    'date'       => 'quotationdate',
    'validuntil' => 'validuntil',
    'reference'  => 'reference',
    'total'      => 'totalamount',
    'status'     => 'status',
    'note'       => 'note',
];

/** Table and column names of the quotation lines table (fixed values, never user input). */
const BF_QUOTATIONITEMS = [
    'table'        => 'quotationitems',
    'id'           => 'quotationitemid',
    'quotationid'  => 'quotationid',
    'livestockid'  => 'livestockid',
    'quantity'     => 'quantity',
    'priceeach' => 'priceeach',
    'linetotal'    => 'linetotal',
];

/** Old version, never used (delete it when you want). */
const BF_QUOTATIONITEMS_OLD = [
    'table'       => 'quotationitems',
    'id'          => 'quotationitemid',
    'quotationid' => 'quotationid',
    'livestockid' => 'livestockid',
    'quantity'    => 'quantity',
    'unitprice'   => 'unitprice',
    'linetotal'   => 'linetotal',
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
 * Table and column names of the receipts table (fixed values, never user input). Fix a name here if your schema differs.
 * The row written by this page carries BF_RECEIPT_NOTE in the note column so it can be told apart from receipts
 * entered on the Receipts page. If the table or a column does not exist, the receipt row is skipped (logged).
 */
const BF_RECEIPTS = [
    'table'      => 'receipts',
    'customerid' => 'customerid',
    'invoiceid'  => 'invoiceid',
    'accountid'  => 'accountid',
    'amount'     => 'amount',
    'date'       => 'receiptdate',
    'note'       => 'note',
];

/** Exact note text that marks the automatic receipt row of a sale. */
const BF_RECEIPT_NOTE = 'Received with invoice';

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
    ['salerefunds', 'accountid', -1],
    ['salerefunds', 'accountid', -1],
];

/**
 * Tables that reference the livestock id and block a delete: [table, column, noun].
 * Fixed whitelist (never user input). A table or column that does not exist is logged and skipped.
 */
const DT_LIVESTOCK_REFS = [
    ['purchaseitems', 'livestockid', 'purchase line'],
    ['invoiceitems', 'livestockid', 'invoice line'],
    ['quotationitems', 'livestockid', 'quotation line'],
    ['salereturnitems', 'livestockid', 'sale return line'],
    ['livestockadjustments', 'livestockid', 'stock adjustment'],
    ['livestockexpenses', 'livestockid', 'livestock expense'],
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
        'menu'       => '<line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/>',
        'logout'     => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
        'caret'      => '<polyline points="6 9 12 15 18 9"/>',
        'farms'      => '<circle cx="7" cy="16" r="4"/><circle cx="19" cy="18" r="2"/><path d="M4 13V6h5l2 4h6l3 4v2"/><path d="M10.5 18H17"/><path d="M15 10V4"/>',
        'tasks'      => '<path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>',
    ];

    return '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . ($paths[$name] ?? '') . '</svg>';
}

/* ================================================================
 * 3. SHARED BUSINESS RULES (read and validate, load and lock, unique name, count references, log)
 * ============================================================== */

/**
 * Validate a money field (cost each or Price Each): digits with up to 2 decimals, 0 to 9,999,999.99.
 *
 * @param string $raw   Posted text.
 * @param string $label Field label for the message.
 * @param string $field Field key returned to the browser.
 *
 * @return string Normalized amount with exactly 2 decimals (for example "30.00").
 *
 * @throws DtFail When the value is not a valid amount.
 */
function dt_clean_money(string $raw, string $label, string $field): string
{
    $raw = trim($raw);
    if ($raw === '' || preg_match('/^\d{1,7}(\.\d{1,2})?$/', $raw) !== 1) {
        throw new DtFail($label . ' must be 0 or more, with up to 2 decimals.', false, $field);
    }

    return dt_minor_to_decimal(dt_decimal_to_minor($raw, 2), 2);
}

/**
 * Read and validate the posted livestock fields (used by save).
 *
 * @return array{id:int,name:string,type:string,stock:int,cost:string,price:string,stage:string} Clean fields.
 *
 * @throws DtFail On invalid input.
 */
function dt_read_livestock_input(): array
{
    $id       = max(0, (int)($_POST['livestockid'] ?? 0));
    $name     = trim((string)($_POST['name'] ?? ''));
    $type     = trim((string)($_POST['type'] ?? ''));
    $rawStock = trim((string)($_POST['currentstock'] ?? ''));
    $stage    = trim((string)($_POST['stage'] ?? ''));

    if ($name === '') {
        throw new DtFail('Name is required.', false, 'name');
    }
    if (mb_strlen($name) > DT_MAX_NAME) {
        throw new DtFail('Name is too long (maximum ' . DT_MAX_NAME . ' characters).', false, 'name');
    }
    if ($type === '') {
        throw new DtFail('Type is required.', false, 'type');
    }
    if (mb_strlen($type) > DT_MAX_TYPE) {
        throw new DtFail('Type is too long (maximum ' . DT_MAX_TYPE . ' characters).', false, 'type');
    }
    if ($rawStock === '' || !ctype_digit($rawStock) || strlen($rawStock) > 10 || (int)$rawStock > DT_MAX_STOCK) {
        throw new DtFail('Current stock must be a whole number from 0 to ' . number_format(DT_MAX_STOCK) . '.', false, 'currentstock');
    }
    $cost  = dt_clean_money((string)($_POST['costeach'] ?? ''), 'Cost each', 'costeach');
    $price = dt_clean_money((string)($_POST['priceeach'] ?? ''), 'Price Each', 'priceeach');
    if ($stage === '') {
        throw new DtFail('Stage is required.', false, 'stage');
    }
    if (mb_strlen($stage) > DT_MAX_STAGE) {
        throw new DtFail('Stage is too long (maximum ' . DT_MAX_STAGE . ' characters).', false, 'stage');
    }

    return ['id' => $id, 'name' => $name, 'type' => $type, 'stock' => (int)$rawStock, 'cost' => $cost, 'price' => $price, 'stage' => $stage];
}

/** Old version, never called (delete it when you want). */
function dt_read_livestock_input_pre(): array
{
    $id       = max(0, (int)($_POST['livestockid'] ?? 0));
    $name     = trim((string)($_POST['name'] ?? ''));
    $type     = trim((string)($_POST['type'] ?? ''));
    $rawStock = trim((string)($_POST['currentstock'] ?? ''));
    $stage    = trim((string)($_POST['stage'] ?? ''));

    if ($name === '') {
        throw new DtFail('Name is required.', false, 'name');
    }
    if (mb_strlen($name) > DT_MAX_NAME) {
        throw new DtFail('Name is too long (maximum ' . DT_MAX_NAME . ' characters).', false, 'name');
    }
    if ($type === '') {
        throw new DtFail('Type is required.', false, 'type');
    }
    if (mb_strlen($type) > DT_MAX_TYPE) {
        throw new DtFail('Type is too long (maximum ' . DT_MAX_TYPE . ' characters).', false, 'type');
    }
    if ($rawStock === '' || !ctype_digit($rawStock) || strlen($rawStock) > 10 || (int)$rawStock > DT_MAX_STOCK) {
        throw new DtFail('Current stock must be a whole number from 0 to ' . number_format(DT_MAX_STOCK) . '.', false, 'currentstock');
    }
    $cost  = '0.00'; // the purchase sets Cost Each
    $price = '0.00'; // the purchase sets Price Each
    if ($stage === '') {
        throw new DtFail('Stage is required.', false, 'stage');
    }
    if (mb_strlen($stage) > DT_MAX_STAGE) {
        throw new DtFail('Stage is too long (maximum ' . DT_MAX_STAGE . ' characters).', false, 'stage');
    }

    return ['id' => $id, 'name' => $name, 'type' => $type, 'stock' => (int)$rawStock, 'cost' => $cost, 'price' => $price, 'stage' => $stage];
}

/** Old version that read status, no longer called (delete it when you want). */
function dt_read_livestock_input_oldstatus(): array
{
    $id       = max(0, (int)($_POST['livestockid'] ?? 0));
    $name     = trim((string)($_POST['name'] ?? ''));
    $type     = trim((string)($_POST['type'] ?? ''));
    $rawStock = trim((string)($_POST['currentstock'] ?? ''));
    $status   = trim((string)($_POST['status'] ?? ''));

    if ($name === '') {
        throw new DtFail('Name is required.', false, 'name');
    }
    if (mb_strlen($name) > DT_MAX_NAME) {
        throw new DtFail('Name is too long (maximum ' . DT_MAX_NAME . ' characters).', false, 'name');
    }
    if ($type === '') {
        throw new DtFail('Type is required.', false, 'type');
    }
    if (mb_strlen($type) > DT_MAX_TYPE) {
        throw new DtFail('Type is too long (maximum ' . DT_MAX_TYPE . ' characters).', false, 'type');
    }
    if ($rawStock === '' || !ctype_digit($rawStock) || strlen($rawStock) > 10 || (int)$rawStock > DT_MAX_STOCK) {
        throw new DtFail('Current stock must be a whole number from 0 to ' . number_format(DT_MAX_STOCK) . '.', false, 'currentstock');
    }
    $cost  = '0.00'; // the purchase sets Cost Each
    $price = '0.00'; // the purchase sets Price Each
    if ($status === '') {
        throw new DtFail('Stage is required.', false, 'status');
    }
    if (mb_strlen($status) > DT_MAX_STAGE) {
        throw new DtFail('Status is too long (maximum ' . DT_MAX_STAGE . ' characters).', false, 'status');
    }

    return ['id' => $id, 'name' => $name, 'type' => $type, 'stock' => (int)$rawStock, 'cost' => $cost, 'price' => $price, 'status' => $status];
}

/**
 * Load and lock (FOR UPDATE) a livestock row. Call inside a transaction.
 * The row also carries costeach and priceeach (decimal text) for the sale; save, delete and purchasesave ignore them.
 *
 * @param PDO    $pdo   Connection.
 * @param int    $id    Livestock id.
 * @param string $field Field key returned to the browser when the row is not found (empty for none).
 *
 * @return array<string,mixed> Row (id, name, stock, costeach, priceeach).
 *
 * @throws DtFail When not found.
 */
function dt_lock_livestock(PDO $pdo, int $id, string $field = ''): array
{
    $s   = BF_LIVESTOCK;
    $row = dt_q(
        $pdo,
        "SELECT `{$s['id']}` AS id, `{$s['name']}` AS name, `{$s['stock']}` AS stock, `{$s['cost']}` AS costeach, `{$s['price']}` AS priceeach
           FROM `{$s['table']}` WHERE `{$s['id']}` = :id FOR UPDATE",
        ['id' => $id]
    )->fetch();
    if (!is_array($row)) {
        throw new DtFail('Livestock not found.', false, $field);
    }

    return $row;
}

/**
 * Make sure no other livestock row has the same name (case-insensitive).
 *
 * @param PDO    $pdo      Connection.
 * @param string $name     Name to check.
 * @param int    $exceptId Row to ignore (0 when adding).
 *
 * @return void
 *
 * @throws DtFail When the name is already used.
 */
/**
 * Add Livestock always creates a NEW item: the name must not exist at all (any type, any stage).
 *
 * @throws DtFail When a livestock item already has this name (field "name").
 */
function dt_assert_name_not_used(PDO $pdo, string $name): void
{
    $s   = BF_LIVESTOCK;
    $row = dt_q(
        $pdo,
        "SELECT `{$s['type']}` AS type, `{$s['stage']}` AS stage FROM `{$s['table']}` WHERE LOWER(`{$s['name']}`) = LOWER(:n) LIMIT 1",
        ['n' => $name]
    )->fetch();
    if (is_array($row)) {
        throw new DtFail('"' . $name . '" already exists (type ' . $row['type'] . ', stage ' . $row['stage'] . '). Add Livestock only creates new items: use Edit on that row, or Purchase Livestock to add animals.', false, 'name');
    }
}

function dt_assert_unique_name(PDO $pdo, string $name, string $type, string $stage, int $exceptId): void
{
    $s     = BF_LIVESTOCK;
    $count = (int)dt_q(
        $pdo,
        "SELECT COUNT(*) FROM `{$s['table']}`
          WHERE LOWER(`{$s['name']}`) = LOWER(:n) AND LOWER(`{$s['type']}`) = LOWER(:t)
            AND LOWER(`{$s['stage']}`) = LOWER(:s) AND `{$s['id']}` <> :id",
        ['n' => $name, 't' => $type, 's' => $stage, 'id' => $exceptId]
    )->fetchColumn();
    if ($count > 0) {
        throw new DtFail('A livestock item named "' . $name . '" with type "' . $type . '" and stage "' . $stage . '" already exists.', false, 'name');
    }
}

/** Old version (name only), never called. */
function dt_assert_unique_name_old(PDO $pdo, string $name, int $exceptId): void
{
    $s     = BF_LIVESTOCK;
    $count = (int)dt_q(
        $pdo,
        "SELECT COUNT(*) FROM `{$s['table']}` WHERE LOWER(`{$s['name']}`) = LOWER(:n) AND `{$s['id']}` <> :id",
        ['n' => $name, 'id' => $exceptId]
    )->fetchColumn();
    if ($count > 0) {
        throw new DtFail('A livestock item named "' . $name . '" already exists.', false, 'name');
    }
}

/**
 * Count the records that use a livestock item (see DT_LIVESTOCK_REFS).
 * A missing table or column (SQLSTATE 42S02 / 42S22) is logged and skipped; any other database error is rethrown.
 *
 * @param PDO $pdo Connection.
 * @param int $id  Livestock id.
 *
 * @return array<int,string> Texts such as "2 invoice lines", empty when the item is unused.
 *
 * @throws PDOException On a database error other than a missing table or column.
 */
function dt_count_references(PDO $pdo, int $id): array
{
    $used = [];
    foreach (DT_LIVESTOCK_REFS as [$table, $column, $noun]) {
        try {
            $count = (int)dt_q($pdo, "SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` = :id", ['id' => $id])->fetchColumn();
        } catch (PDOException $e) {
            if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
                dt_log_error('[livestock refs] skipped ' . $table . '.' . $column . ': ' . dt_describe_throwable($e));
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
 * Write a livestock activity row (call before commit). Without login the user is unknown: userid is NULL ("System" on the dashboard).
 *
 * @param PDO    $pdo    Connection.
 * @param string $action Add | Update | Delete.
 * @param string $text   Description.
 *
 * @return void
 */
function dt_log_livestock(PDO $pdo, string $action, string $text): void
{
    dt_q(
        $pdo,
        'INSERT INTO activitylogs (userid, action, description, activitydate) VALUES (NULL, :a, :d, NOW())',
        ['a' => $action, 'd' => mb_substr($text, 0, 255)]
    );
}

/* ---------- Lookup rules (types, statuses) and quick add rules (supplier, customer) ---------- */

/**
 * Rows of a lookup table ordered by name.
 *
 * @param PDO                  $pdo Connection.
 * @param array<string,string> $cfg BF_LIVESTOCKTYPES or BF_LIVESTOCKSTAGES.
 *
 * @return list<array<string,mixed>> Rows: the id column (int) and name (string).
 */
function dt_lookup_rows(PDO $pdo, array $cfg): array
{
    $out = [];
    foreach (dt_q($pdo, "SELECT `{$cfg['id']}` AS id, `{$cfg['name']}` AS name FROM `{$cfg['table']}` ORDER BY `{$cfg['name']}` ASC")->fetchAll() as $row) {
        $out[] = [$cfg['id'] => (int)$row['id'], 'name' => (string)$row['name']];
    }

    return $out;
}

/**
 * Saved livestock types.
 *
 * @param PDO $pdo Connection.
 *
 * @return list<array<string,mixed>> Rows (livestocktypeid, name).
 */
function dt_lookup_types(PDO $pdo): array
{
    return dt_lookup_rows($pdo, BF_LIVESTOCKTYPES);
}

/**
 * Saved livestock statuses.
 *
 * @param PDO $pdo Connection.
 *
 * @return list<array<string,mixed>> Rows (livestockstageid, name).
 */
function dt_lookup_stages(PDO $pdo): array
{
    return dt_lookup_rows($pdo, BF_LIVESTOCKSTAGES);
}

/**
 * Validate the name of a lookup row: trimmed, required, not longer than $max.
 *
 * @param string $raw   Posted text.
 * @param int    $max   Maximum length.
 * @param string $label "Type" or "Status".
 *
 * @return string Clean name.
 *
 * @throws DtFail When empty or too long (field "name").
 */
function dt_clean_lookup_name(string $raw, int $max, string $label): string
{
    $name = trim($raw);
    if ($name === '') {
        throw new DtFail($label . ' name is required.', false, 'name');
    }
    if (mb_strlen($name) > $max) {
        throw new DtFail($label . ' name is too long (maximum ' . $max . ' characters).', false, 'name');
    }

    return $name;
}

/**
 * Make sure no lookup row has this name yet (case-insensitive).
 *
 * @param PDO                  $pdo  Connection.
 * @param array<string,string> $cfg  BF_LIVESTOCKTYPES or BF_LIVESTOCKSTAGES.
 * @param string               $name Name to check.
 * @param string               $noun "type" or "status" (for the message).
 *
 * @return void
 *
 * @throws DtFail When the name exists (field "name").
 */
function dt_assert_lookup_free(PDO $pdo, array $cfg, string $name, string $noun): void
{
    $count = (int)dt_q(
        $pdo,
        "SELECT COUNT(*) FROM `{$cfg['table']}` WHERE LOWER(`{$cfg['name']}`) = LOWER(:n)",
        ['n' => $name]
    )->fetchColumn();
    if ($count > 0) {
        throw new DtFail('A ' . $noun . ' named "' . $name . '" already exists.', false, 'name');
    }
}

/**
 * Make sure a lookup row with this name exists (case-insensitive). Call inside the transaction that uses the value.
 *
 * @param PDO                  $pdo     Connection.
 * @param array<string,string> $cfg     BF_LIVESTOCKTYPES or BF_LIVESTOCKSTAGES.
 * @param string               $name    Posted name.
 * @param string               $field   Field key for the browser ("type" or "status").
 * @param string               $message Message when missing.
 *
 * @return string The name as saved in the lookup table.
 *
 * @throws DtFail When the name is not in the lookup table.
 */
function dt_assert_lookup_exists(PDO $pdo, array $cfg, string $name, string $field, string $message): string
{
    $saved = dt_q(
        $pdo,
        "SELECT `{$cfg['name']}` FROM `{$cfg['table']}` WHERE LOWER(`{$cfg['name']}`) = LOWER(:n) LIMIT 1",
        ['n' => $name]
    )->fetchColumn();
    if ($saved === false) {
        throw new DtFail($message, false, $field);
    }

    return (string)$saved;
}

/**
 * Read and validate the posted fields of a quick supplier or customer (name, contact, address).
 * Duplicate names are allowed; only the reserved name is refused.
 *
 * @param string $label    "Supplier" or "Customer".
 * @param string $reserved BF_NO_SUPPLIER_NAME or BF_WALKIN_NAME (compared case-insensitively).
 *
 * @return array{name:string,contact:?string,address:?string} Clean fields.
 *
 * @throws DtFail On invalid input (field "name", "contact" or "address").
 */
function dt_clean_party_input(string $label, string $reserved): array
{
    $name    = trim((string)($_POST['name'] ?? ''));
    $contact = trim((string)($_POST['contact'] ?? ''));
    $address = trim((string)($_POST['address'] ?? ''));

    if ($name === '') {
        throw new DtFail($label . ' name is required.', false, 'name');
    }
    if (mb_strlen($name) > DT_MAX_NAME) {
        throw new DtFail($label . ' name is too long (maximum ' . DT_MAX_NAME . ' characters).', false, 'name');
    }
    if (strcasecmp($name, $reserved) === 0) {
        throw new DtFail('The name "' . $reserved . '" is reserved. Choose another name.', false, 'name');
    }
    if (mb_strlen($contact) > DT_MAX_CONTACT) {
        throw new DtFail('Contact is too long (maximum ' . DT_MAX_CONTACT . ' characters).', false, 'contact');
    }
    if (mb_strlen($address) > DT_MAX_ADDRESS) {
        throw new DtFail('Address is too long (maximum ' . DT_MAX_ADDRESS . ' characters).', false, 'address');
    }

    return [
        'name'    => $name,
        'contact' => $contact === '' ? null : $contact,
        'address' => $address === '' ? null : $address,
    ];
}

/* ---------- Lookup CRUD rules (types, statuses): usage count, lock, rename, delete ---------- */

/**
 * Rows of a lookup table with the number of livestock items that use each name (case-insensitive).
 *
 * @param PDO                  $pdo             Connection.
 * @param array<string,string> $cfg             BF_LIVESTOCKTYPES or BF_LIVESTOCKSTAGES.
 * @param string               $livestockColumn BF_LIVESTOCK['type'] or ['status'] (fixed value, never user input).
 *
 * @return list<array<string,mixed>> Rows: the id column (int), name (string), used (int).
 */
function dt_lookup_usage_rows(PDO $pdo, array $cfg, string $livestockColumn): array
{
    $s   = BF_LIVESTOCK;
    $out = [];
    foreach (dt_q(
        $pdo,
        "SELECT c.`{$cfg['id']}` AS id, c.`{$cfg['name']}` AS name,
                (SELECT COUNT(*) FROM `{$s['table']}` l WHERE LOWER(l.`{$livestockColumn}`) = LOWER(c.`{$cfg['name']}`)) AS used
           FROM `{$cfg['table']}` c ORDER BY c.`{$cfg['name']}` ASC"
    )->fetchAll() as $row) {
        $out[] = [$cfg['id'] => (int)$row['id'], 'name' => (string)$row['name'], 'used' => (int)$row['used']];
    }

    return $out;
}

/**
 * Number of livestock items that use a type or Stage name (case-insensitive).
 *
 * @param PDO    $pdo             Connection.
 * @param string $livestockColumn BF_LIVESTOCK['type'] or ['status'].
 * @param string $name            Lookup name.
 *
 * @return int Count.
 */
function dt_count_lookup_usage(PDO $pdo, string $livestockColumn, string $name): int
{
    $s = BF_LIVESTOCK;

    return (int)dt_q(
        $pdo,
        "SELECT COUNT(*) FROM `{$s['table']}` WHERE LOWER(`{$livestockColumn}`) = LOWER(:n)",
        ['n' => $name]
    )->fetchColumn();
}

/**
 * Load and lock (FOR UPDATE) a lookup row. Call inside a transaction.
 *
 * @param PDO                  $pdo  Connection.
 * @param array<string,string> $cfg  BF_LIVESTOCKTYPES or BF_LIVESTOCKSTAGES.
 * @param int                  $id   Lookup id.
 * @param string               $noun "type" or "status".
 *
 * @return array<string,mixed> Row (id, name).
 *
 * @throws DtFail When not found ("Type not found." / "Status not found.").
 */
function dt_lock_lookup(PDO $pdo, array $cfg, int $id, string $noun): array
{
    $row = dt_q(
        $pdo,
        "SELECT `{$cfg['id']}` AS id, `{$cfg['name']}` AS name FROM `{$cfg['table']}` WHERE `{$cfg['id']}` = :id FOR UPDATE",
        ['id' => $id]
    )->fetch();
    if (!is_array($row)) {
        throw new DtFail(ucfirst($noun) . ' not found.');
    }

    return $row;
}

/**
 * Make sure no OTHER lookup row has this name (case-insensitive). The row itself is excluded,
 * so changing only the capital letters of a name is allowed.
 *
 * @param PDO                  $pdo      Connection.
 * @param array<string,string> $cfg      BF_LIVESTOCKTYPES or BF_LIVESTOCKSTAGES.
 * @param string               $name     New name.
 * @param string               $noun     "type" or "status".
 * @param int                  $exceptId Row to ignore.
 *
 * @return void
 *
 * @throws DtFail When the name is used by another row (field "name").
 */
function dt_assert_lookup_free_except(PDO $pdo, array $cfg, string $name, string $noun, int $exceptId): void
{
    $count = (int)dt_q(
        $pdo,
        "SELECT COUNT(*) FROM `{$cfg['table']}` WHERE LOWER(`{$cfg['name']}`) = LOWER(:n) AND `{$cfg['id']}` <> :id",
        ['n' => $name, 'id' => $exceptId]
    )->fetchColumn();
    if ($count > 0) {
        throw new DtFail('A ' . $noun . ' named "' . $name . '" already exists.', false, 'name');
    }
}

/**
 * Rename a lookup row and the livestock items that use the old name (one transaction).
 * Reads the posted id (under the id column name of $cfg) and the posted name. Never touches currentstock or other columns.
 *
 * @param PDO                  $pdo             Connection.
 * @param array<string,string> $cfg             BF_LIVESTOCKTYPES or BF_LIVESTOCKSTAGES.
 * @param string               $livestockColumn BF_LIVESTOCK['type'] or ['status'].
 * @param string               $noun            "type" or "status".
 * @param string               $label           "Type" or "Status".
 * @param int                  $max             Maximum name length.
 *
 * @return array<string,mixed> Payload with row (id, name, used) and updated (livestock rows changed).
 *
 * @throws DtFail On invalid input, a duplicate name or a missing row.
 */
function dt_lookup_update(PDO $pdo, array $cfg, string $livestockColumn, string $noun, string $label, int $max): array
{
    $id   = max(0, (int)($_POST[$cfg['id']] ?? 0));
    $name = dt_clean_lookup_name((string)($_POST['name'] ?? ''), $max, $label);

    return dt_transaction(static function (PDO $pdo) use ($cfg, $livestockColumn, $noun, $id, $name): array {
        $s = BF_LIVESTOCK;

        $row = dt_lock_lookup($pdo, $cfg, $id, $noun);
        $old = (string)$row['name'];
        dt_assert_lookup_free_except($pdo, $cfg, $name, $noun, $id);

        dt_q(
            $pdo,
            "UPDATE `{$cfg['table']}` SET `{$cfg['name']}` = :n WHERE `{$cfg['id']}` = :id",
            ['n' => $name, 'id' => $id]
        );
        $updated = dt_q(
            $pdo,
            "UPDATE `{$s['table']}` SET `{$livestockColumn}` = :n WHERE LOWER(`{$livestockColumn}`) = LOWER(:o)",
            ['n' => $name, 'o' => $old]
        )->rowCount();
        $used = dt_count_lookup_usage($pdo, $livestockColumn, $name);

        dt_log_livestock($pdo, 'Update', 'Livestock ' . $noun . ' updated: ' . $old . ' to ' . $name);

        return [
            'success' => true,
            'message' => ucfirst($noun) . ' updated successfully.',
            'row'     => [$cfg['id'] => $id, 'name' => $name, 'used' => $used],
            'updated' => (int)$updated,
        ];
    });
}

/**
 * Delete a lookup row unless livestock items use its name (one transaction).
 * Reads the posted id (under the id column name of $cfg).
 *
 * @param PDO                  $pdo             Connection.
 * @param array<string,string> $cfg             BF_LIVESTOCKTYPES or BF_LIVESTOCKSTAGES.
 * @param string               $livestockColumn BF_LIVESTOCK['type'] or ['status'].
 * @param string               $noun            "type" or "status".
 *
 * @return array<string,mixed> Payload with the deleted row (id, name).
 *
 * @throws DtFail When not found or still used (blocked).
 */
function dt_lookup_delete(PDO $pdo, array $cfg, string $livestockColumn, string $noun): array
{
    $id = max(0, (int)($_POST[$cfg['id']] ?? 0));

    return dt_transaction(static function (PDO $pdo) use ($cfg, $livestockColumn, $noun, $id): array {
        $row  = dt_lock_lookup($pdo, $cfg, $id, $noun);
        $name = (string)$row['name'];

        $used = dt_count_lookup_usage($pdo, $livestockColumn, $name);
        if ($used > 0) {
            throw new DtFail('Cannot delete ' . $noun . ' "' . $name . '": ' . $used . ' livestock item(s) use it.', true);
        }

        dt_q($pdo, "DELETE FROM `{$cfg['table']}` WHERE `{$cfg['id']}` = :id", ['id' => $id]);
        dt_log_livestock($pdo, 'Delete', 'Livestock ' . $noun . ' deleted: ' . $name);

        return ['success' => true, 'message' => ucfirst($noun) . ' deleted successfully.', 'row' => [$cfg['id'] => $id, 'name' => $name]];
    });
}

/* ---------- Purchase rules (copied from pages/purchases.php) ---------- */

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
 * @param string $field     Field key for the message.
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
 * Validate a required Y-m-d date.
 *
 * @param string $raw     Trimmed posted text.
 * @param string $message Message when invalid.
 * @param string $field   Field key for the message.
 *
 * @return string Date as Y-m-d.
 *
 * @throws DtFail When not a real date.
 */
function dt_parse_date(string $raw, string $message, string $field): string
{
    $date = DateTime::createFromFormat('!Y-m-d', $raw);
    if (!$date instanceof DateTime || $date->format('Y-m-d') !== $raw) {
        throw new DtFail($message, false, $field);
    }

    return $raw;
}

/**
 * Read and validate the posted purchase fields (used by purchasesave, before the transaction).
 * Totals are never trusted from the browser: the line total and the purchase total are computed here in minor units.
 *
 * @return array{supplierid:int,nosupplier:bool,date:string,reference:?string,note:?string,livestockid:int,qty:int,purchasecost:int,costeach:int,priceeach:int,paid:int,accountid:int} Clean fields.
 *
 * @throws DtFail On invalid input.
 */
function dt_read_purchase_input(): array
{
    $rawSupplier = trim((string)($_POST['supplierid'] ?? ''));
    $none        = strtolower($rawSupplier) === 'none';
    $supplierId  = $none ? 0 : max(0, (int)$rawSupplier);
    $rawDate     = trim((string)($_POST['purchasedate'] ?? ''));
    $reference   = trim((string)($_POST['reference'] ?? ''));
    $note        = trim((string)($_POST['note'] ?? ''));
    $rawPaid     = trim((string)($_POST['paidamount'] ?? ''));
    $accountId   = max(0, (int)($_POST['paidfromaccountid'] ?? 0));

    if (!$none && $supplierId <= 0) {
        throw new DtFail('Supplier is required.', false, 'supplierid');
    }
    $date = dt_parse_date($rawDate, 'Purchase date must be a valid date.', 'purchasedate');
    if (mb_strlen($reference) > DT_MAX_REFERENCE) {
        throw new DtFail('Reference is too long (maximum ' . DT_MAX_REFERENCE . ' characters).', false, 'reference');
    }
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('Note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }

    $lines = dt_read_purchase_lines(false);
    $total = 0;
    foreach ($lines as $l) {
        $total += $l['linetotal'];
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
        throw new DtFail('Paid amount cannot be more than the purchase total.', false, 'paidamount');
    }
    if ($none && $paid !== $total) {
        throw new DtFail('A purchase without a supplier must be paid in full.', false, 'paidamount');
    }
    if ($paid > 0 && $accountId <= 0) {
        throw new DtFail('Select the account the payment came from.', false, 'paidfromaccountid');
    }

    return [
        'supplierid' => $supplierId,
        'nosupplier' => $none,
        'date'       => $date,
        'reference'  => $reference === '' ? null : $reference,
        'note'       => $note === '' ? null : $note,
        'lines'      => $lines,
        'total'      => $total,
        'paid'       => $paid,
        'accountid'  => $paid > 0 ? $accountId : 0,
    ];
}

/**
 * Read and validate the posted purchase lines (JSON in $_POST['lines']). Cost Each is computed here, never read from the browser.
 *
 * @param bool $calcOnly True for purchasecalc: livestock id and Price Each are not required.
 *
 * @return list<array{livestockid:int,qty:int,purchasecost:int,costeach:int,priceeach:int}> Clean lines (money in minor units).
 *
 * @throws DtFail On invalid input (field "lines" or "lines:N:livestock|quantity|purchasecost|priceeach").
 */
function dt_read_purchase_lines(bool $calcOnly): array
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

        $livestockId = 0;
        if (!$calcOnly) {
            $livestockId = max(0, (int)($raw['livestockid'] ?? 0));
            if ($livestockId <= 0) {
                throw new DtFail('Line ' . $n . ': select a livestock item.', false, 'lines:' . $n . ':livestock');
            }
        }

        $rawQty = trim((string)($raw['quantity'] ?? ''));
        if (!preg_match('/^\d{1,' . DT_QTY_INT_DIGITS . '}$/D', $rawQty) || (int)$rawQty <= 0) {
            throw new DtFail('Line ' . $n . ': quantity must be a whole number greater than 0.', false, 'lines:' . $n . ':quantity');
        }
        $qty = (int)$rawQty;

        /* Cost Each is typed. Line Total = Quantity x Cost Each, calculated only here (integer minor units, no float). */
        $each = dt_parse_decimal(
            trim((string)($raw['costeach'] ?? '')),
            DT_PRICE_INT_DIGITS,
            DT_PRICE_SCALE,
            false,
            'Line ' . $n . ': cost each must be 0 or more, with up to 2 decimals.',
            'lines:' . $n . ':costeach'
        );
        $lineTotal = $qty * $each;
        if ($lineTotal > DT_MAX_TOTAL_MINOR) {
            throw new DtFail('Line ' . $n . ': the line total is too large.', false, 'lines:' . $n . ':quantity');
        }

        $priceEach = 0;
        if (!$calcOnly) {
            $priceEach = dt_parse_decimal(
                trim((string)($raw['priceeach'] ?? '')),
                DT_PRICE_INT_DIGITS,
                DT_PRICE_SCALE,
                false,
                'Line ' . $n . ': Price Each must be 0 or more, with up to 2 decimals.',
                'lines:' . $n . ':priceeach'
            );
        }

        $total += $lineTotal;
        if ($total > DT_MAX_TOTAL_MINOR) {
            throw new DtFail('The purchase total is too large.', false, 'lines');
        }
        $lines[] = ['livestockid' => $livestockId, 'qty' => $qty, 'linetotal' => $lineTotal, 'costeach' => $each, 'priceeach' => $priceEach];
    }

    return $lines;
}

/** Old version (typed Purchase Cost), never called. Delete it when you want. */
function dt_read_purchase_lines_oldpc(bool $calcOnly): array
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

        $livestockId = 0;
        if (!$calcOnly) {
            $livestockId = max(0, (int)($raw['livestockid'] ?? 0));
            if ($livestockId <= 0) {
                throw new DtFail('Line ' . $n . ': select a livestock item.', false, 'lines:' . $n . ':livestock');
            }
        }

        $rawQty = trim((string)($raw['quantity'] ?? ''));
        if (!preg_match('/^\d{1,' . DT_QTY_INT_DIGITS . '}$/D', $rawQty) || (int)$rawQty <= 0) {
            throw new DtFail('Line ' . $n . ': quantity must be a whole number greater than 0.', false, 'lines:' . $n . ':quantity');
        }
        $qty = (int)$rawQty;

        $cost = dt_parse_decimal(
            trim((string)($raw['linetotal'] ?? '')),
            DT_TOTAL_INT_DIGITS,
            2,
            false,
            'Line ' . $n . ': purchase cost must be 0 or more, with up to 2 decimals.',
            'lines:' . $n . ':purchasecost'
        );
        $each = dt_cost_each($cost, $qty);
        if ($each > DT_MAX_PRICE_MINOR) {
            throw new DtFail('Line ' . $n . ': cost each is too large (maximum ' . DT_MAX_MONEY . '). Check the purchase cost and the quantity.', false, 'lines:' . $n . ':purchasecost');
        }

        $priceEach = 0;
        if (!$calcOnly) {
            $priceEach = dt_parse_decimal(
                trim((string)($raw['priceeach'] ?? '')),
                DT_PRICE_INT_DIGITS,
                DT_PRICE_SCALE,
                false,
                'Line ' . $n . ': Price Each must be 0 or more, with up to 2 decimals.',
                'lines:' . $n . ':priceeach'
            );
        }

        $total += $cost;
        if ($total > DT_MAX_TOTAL_MINOR) {
            throw new DtFail('The purchase total is too large.', false, 'lines');
        }
        $lines[] = ['livestockid' => $livestockId, 'qty' => $qty, 'linetotal' => $cost, 'costeach' => $each, 'priceeach' => $priceEach];
    }

    return $lines;
}

/** Old one-line version, never called (delete it when you want). */
function dt_read_purchase_input_v1(): array
{
    $rawSupplier = trim((string)($_POST['supplierid'] ?? ''));
    $none        = strtolower($rawSupplier) === 'none';
    $supplierId  = $none ? 0 : max(0, (int)$rawSupplier);
    $rawDate     = trim((string)($_POST['purchasedate'] ?? ''));
    $reference   = trim((string)($_POST['reference'] ?? ''));
    $note        = trim((string)($_POST['note'] ?? ''));
    $livestockId = max(0, (int)($_POST['livestockid'] ?? 0));
    $rawQty      = trim((string)($_POST['quantity'] ?? ''));
    $rawCost     = trim((string)($_POST['linetotal'] ?? ''));
    $rawPriceEach  = trim((string)($_POST['priceeach'] ?? ''));
    $rawPaid     = trim((string)($_POST['paidamount'] ?? ''));
    $accountId   = max(0, (int)($_POST['paidfromaccountid'] ?? 0));

    if (!$none && $supplierId <= 0) {
        throw new DtFail('Supplier is required.', false, 'supplierid');
    }
    $date = dt_parse_date($rawDate, 'Purchase date must be a valid date.', 'purchasedate');
    if (mb_strlen($reference) > DT_MAX_REFERENCE) {
        throw new DtFail('Reference is too long (maximum ' . DT_MAX_REFERENCE . ' characters).', false, 'reference');
    }
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('Note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }
    if ($livestockId <= 0) {
        throw new DtFail('Select a livestock item.', false, 'livestockid');
    }
    if (!preg_match('/^\d{1,' . DT_QTY_INT_DIGITS . '}$/D', $rawQty) || (int)$rawQty <= 0) {
        throw new DtFail('Quantity must be a whole number greater than 0.', false, 'quantity');
    }
    $qty = (int)$rawQty;

    /* Purchase Cost is typed (total of all animals). Cost Each is never read from the browser: it is computed here. */
    $cost = dt_parse_decimal($rawCost, DT_TOTAL_INT_DIGITS, 2, false, 'Purchase cost must be 0 or more, with up to 2 decimals.', 'purchasecost');
    $each = dt_cost_each($cost, $qty);
    if ($each > DT_MAX_PRICE_MINOR) {
        throw new DtFail('Cost each is too large (maximum ' . DT_MAX_MONEY . '). Check the purchase cost and the quantity.', false, 'purchasecost');
    }
    $priceEach = dt_parse_decimal($rawPriceEach, DT_PRICE_INT_DIGITS, DT_PRICE_SCALE, false, 'Price Each must be 0 or more, with up to 2 decimals.', 'priceeach');

    $paid = dt_parse_decimal(
        $rawPaid === '' ? '0' : $rawPaid,
        DT_TOTAL_INT_DIGITS,
        2,
        false,
        'Paid amount must be 0 or more, with up to 2 decimals.',
        'paidamount'
    );
    if ($paid > $cost) {
        throw new DtFail('Paid amount cannot be more than the purchase total.', false, 'paidamount');
    }
    if ($none && $paid !== $cost) {
        throw new DtFail('A purchase without a supplier must be paid in full.', false, 'paidamount');
    }
    if ($paid > 0 && $accountId <= 0) {
        throw new DtFail('Select the account the payment came from.', false, 'paidfromaccountid');
    }

    return [
        'supplierid'   => $supplierId,
        'nosupplier'   => $none,
        'date'         => $date,
        'reference'    => $reference === '' ? null : $reference,
        'note'         => $note === '' ? null : $note,
        'livestockid'  => $livestockId,
        'qty'          => $qty,
        'linetotal' => $cost,
        'total'        => $cost, // header purchases.totalamount = Purchase Cost
        'costeach'     => $each,
        'priceeach' => $priceEach,
        'paid'         => $paid,
        'accountid'    => $paid > 0 ? $accountId : 0,
    ];
}

/** Old version, never called (delete it when you want). */
function dt_read_purchase_input_pre(): array
{
    $rawSupplier = trim((string)($_POST['supplierid'] ?? ''));
    $none        = strtolower($rawSupplier) === 'none';
    $supplierId  = $none ? 0 : max(0, (int)$rawSupplier);
    $rawDate     = trim((string)($_POST['purchasedate'] ?? ''));
    $reference   = trim((string)($_POST['reference'] ?? ''));
    $note        = trim((string)($_POST['note'] ?? ''));
    $livestockId = max(0, (int)($_POST['livestockid'] ?? 0));
    $rawQty      = trim((string)($_POST['quantity'] ?? ''));
    $rawPrice    = trim((string)($_POST['unitprice'] ?? ''));
    $rawPaid     = trim((string)($_POST['paidamount'] ?? ''));
    $accountId   = max(0, (int)($_POST['paidfromaccountid'] ?? 0));

    if (!$none && $supplierId <= 0) {
        throw new DtFail('Supplier is required.', false, 'supplierid');
    }
    $date = dt_parse_date($rawDate, 'Purchase date must be a valid date.', 'purchasedate');
    if (mb_strlen($reference) > DT_MAX_REFERENCE) {
        throw new DtFail('Reference is too long (maximum ' . DT_MAX_REFERENCE . ' characters).', false, 'reference');
    }
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('Note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }
    if ($livestockId <= 0) {
        throw new DtFail('Select a livestock item.', false, 'livestockid');
    }
    if (!preg_match('/^\d{1,' . DT_QTY_INT_DIGITS . '}$/D', $rawQty) || (int)$rawQty <= 0) {
        throw new DtFail('Quantity must be a whole number greater than 0.', false, 'quantity');
    }
    $qty   = (int)$rawQty;
    $price = dt_parse_decimal($rawPrice, DT_PRICE_INT_DIGITS, DT_PRICE_SCALE, false, 'Price per animal must be 0 or more, with up to 2 decimals.', 'unitprice');

    $total = $qty * $price;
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
    if ($none && $paid !== $total) {
        throw new DtFail('A purchase without a supplier must be paid in full.', false, 'paidamount');
    }
    if ($paid > 0 && $accountId <= 0) {
        throw new DtFail('Select the account the payment came from.', false, 'paidfromaccountid');
    }

    return [
        'supplierid'  => $supplierId,
        'nosupplier'  => $none,
        'date'        => $date,
        'reference'   => $reference === '' ? null : $reference,
        'note'        => $note === '' ? null : $note,
        'livestockid' => $livestockId,
        'qty'         => $qty,
        'price'       => $price,
        'total'       => $total,
        'paid'        => $paid,
        'accountid'   => $paid > 0 ? $accountId : 0,
    ];
}

/** Old version without the "none" supplier, no longer called (delete it when you want). */
function dt_read_purchase_input_old(): array
{
    $supplierId  = max(0, (int)($_POST['supplierid'] ?? 0));
    $rawDate     = trim((string)($_POST['purchasedate'] ?? ''));
    $reference   = trim((string)($_POST['reference'] ?? ''));
    $note        = trim((string)($_POST['note'] ?? ''));
    $livestockId = max(0, (int)($_POST['livestockid'] ?? 0));
    $rawQty      = trim((string)($_POST['quantity'] ?? ''));
    $rawPrice    = trim((string)($_POST['unitprice'] ?? ''));
    $rawPaid     = trim((string)($_POST['paidamount'] ?? ''));
    $accountId   = max(0, (int)($_POST['paidfromaccountid'] ?? 0));

    if ($supplierId <= 0) {
        throw new DtFail('Supplier is required.', false, 'supplierid');
    }
    $date = dt_parse_date($rawDate, 'Purchase date must be a valid date.', 'purchasedate');
    if (mb_strlen($reference) > DT_MAX_REFERENCE) {
        throw new DtFail('Reference is too long (maximum ' . DT_MAX_REFERENCE . ' characters).', false, 'reference');
    }
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('Note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }
    if ($livestockId <= 0) {
        throw new DtFail('Select a livestock item.', false, 'livestockid');
    }
    if (!preg_match('/^\d{1,' . DT_QTY_INT_DIGITS . '}$/D', $rawQty) || (int)$rawQty <= 0) {
        throw new DtFail('Quantity must be a whole number greater than 0.', false, 'quantity');
    }
    $qty   = (int)$rawQty;
    $price = dt_parse_decimal($rawPrice, DT_PRICE_INT_DIGITS, DT_PRICE_SCALE, false, 'Price per animal must be 0 or more, with up to 2 decimals.', 'unitprice');

    /* qty <= 999,999 and price <= 999,999,999 minor units: the product cannot overflow a 64-bit integer. */
    $total = $qty * $price;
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
        'supplierid'  => $supplierId,
        'date'        => $date,
        'reference'   => $reference === '' ? null : $reference,
        'note'        => $note === '' ? null : $note,
        'livestockid' => $livestockId,
        'qty'         => $qty,
        'price'       => $price,
        'total'       => $total,
        'paid'        => $paid,
        'accountid'   => $paid > 0 ? $accountId : 0,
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
 * receipts - payments + transfers in - transfers out - expenses paid from the account - sale refunds (see DT_BALANCE_SOURCES).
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
    /* Same sources as before, plus the PAID part of livestock expenses (column paidamount, not amount). */
    $sources  = array_merge(array_unique(DT_BALANCE_SOURCES, SORT_REGULAR), [['livestockexpenses', 'paidfromaccountid', -1, 'paidamount']]);
    $balances = [];
    foreach ($sources as $src) {
        $table  = $src[0];
        $column = $src[1];
        $sign   = $src[2];
        $amt    = $src[3] ?? 'amount';
        $sql    = "SELECT `{$column}` AS accountid, SUM(`{$amt}`) AS total FROM `{$table}` WHERE `{$column}` IS NOT NULL"
            . ($only !== null ? " AND `{$column}` = :id" : '') . " GROUP BY `{$column}`";
        $params = $only !== null ? ['id' => $only] : [];
        try {
            $rows = dt_q($pdo, $sql, $params)->fetchAll();
        } catch (PDOException $e) {
            if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
                dt_log_error('[livestock balances] skipped ' . $table . '.' . $column . ': ' . dt_describe_throwable($e));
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

/** Old version (no livestock expenses), never called. */
function dt_account_balances_old(PDO $pdo, ?int $only = null): array
{
    $balances = [];
    foreach (array_unique(DT_BALANCE_SOURCES, SORT_REGULAR) as [$table, $column, $sign]) {
        $sql    = "SELECT `{$column}` AS accountid, SUM(amount) AS total FROM `{$table}` WHERE `{$column}` IS NOT NULL"
            . ($only !== null ? " AND `{$column}` = :id" : '') . " GROUP BY `{$column}`";
        $params = $only !== null ? ['id' => $only] : [];
        try {
            $rows = dt_q($pdo, $sql, $params)->fetchAll();
        } catch (PDOException $e) {
            if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
                dt_log_error('[livestock balances] skipped ' . $table . '.' . $column . ': ' . dt_describe_throwable($e));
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
            dt_log_error('[livestock payment] skipped ' . $s['table'] . ': ' . dt_describe_throwable($e));

            return;
        }
        throw $e;
    }
}

/**
 * Write a purchase activity row (call before commit). Without login the user is unknown: userid is NULL.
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

/* ---------- Double entry journal (journalentries + journallines) ---------- */

/**
 * Account id of a journal code (see DT_ACC_*). Groups are accepted (the journal posts to the group code itself).
 *
 * @param PDO    $pdo  Connection.
 * @param string $code Account code.
 *
 * @return int Account id.
 *
 * @throws DtFail When the account is missing, OFF or of the wrong type (nothing is saved).
 */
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

/** Old version (by code), never called (delete it when you want). */
function dt_journal_account_old(PDO $pdo, string $code): int
{
    $row = dt_q($pdo, 'SELECT accountid, accounttype, status FROM accounts WHERE code = :c LIMIT 1', ['c' => $code])->fetch();
    if (!is_array($row) || strtoupper((string)$row['status']) !== 'ON') {
        throw new DtFail('Accounting setup error: account code ' . $code . ' is missing or OFF in the Chart of Accounts. Nothing was saved.');
    }
    $want = DT_JOURNAL_TYPES[$code] ?? '';
    if ($want !== '' && (string)$row['accounttype'] !== $want) {
        throw new DtFail('Accounting setup error: account code ' . $code . ' must be of type ' . $want . '. Nothing was saved.');
    }

    return (int)$row['accountid'];
}

/**
 * Post a balanced journal entry. Must run inside the transaction of the source record.
 * Lines: ['account' => id, 'debit' => minor units, 'credit' => minor units, 'skip' => 0|1].
 * skip = 1 marks a line whose cash effect is already counted by receipts, payments or salerefunds (no double counting in balances).
 * Zero lines are dropped; an entry with no amounts is not saved (returns 0).
 *
 * @param PDO                     $pdo        Connection.
 * @param string                  $sourceType purchase | sale | salereturn | salerefund.
 * @param int                     $sourceId   Id of the source record.
 * @param string                  $date       Entry date (Y-m-d).
 * @param string                  $description Text.
 * @param list<array<string,int>> $lines      Lines.
 *
 * @return int Journal entry id (0 when nothing to post).
 *
 * @throws DtFail When debit is not equal to credit or a line is invalid (the caller's transaction rolls back).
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
            AND NOT (p.accounttype = \'Assets\' AND p.accountname LIKE \'%Inventory%\') AND EXISTS (SELECT 1 FROM accounts c WHERE c.parentaccountid = p.accountid)
          ORDER BY p.code ASC LIMIT 1',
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

        $ins = $pdo->prepare('INSERT INTO journallines (journalentryid, accountid, debit, credit, skipbalance) VALUES (:j, :a, :dr, :cr, :sk)');
        foreach ($clean as $l) {
            $ins->execute([
                'j'  => $entryId,
                'a'  => $l['account'],
                'dr' => dt_minor_to_decimal($l['debit'], 2),
                'cr' => dt_minor_to_decimal($l['credit'], 2),
                'sk' => $l['skip'],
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

/**
 * Journal lines of a purchase: Dr Livestock inventory (total); Cr paying account (paid, skip) and Cr Accounts Payable (balance due).
 *
 * @param PDO $pdo          Connection.
 * @param int $total        Purchase total in minor units.
 * @param int $paid         Paid amount in minor units.
 * @param int $payAccountId Paying account (used only when paid > 0).
 *
 * @return list<array<string,int>> Lines.
 *
 * @throws DtFail When an accounting account is missing.
 */
function dt_journal_purchase_lines(array $lines, int $paid, int $payAccountId, int $payableAccountId): array
{
    $total   = 0;
    $byDebit = [];
    foreach ($lines as $l) {
        $total += (int)$l['linetotal'];
        if ((int)($l['debit'] ?? 0) <= 0) {
            throw new DtFail('Accounting setup error: a purchase line has no inventory (debit) account. Nothing was saved.');
        }
        $byDebit[(int)$l['debit']] = ($byDebit[(int)$l['debit']] ?? 0) + (int)$l['linetotal'];
    }
    $due = $total - $paid;
    if ($due < 0) {
        throw new DtFail('Paid amount cannot be more than the purchase total.', false, 'paidamount');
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

/** Validate one chosen journal account (exists, ON, right type for its role). Returns the id, or 0 when not needed and not chosen. */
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

/** Old version (type only), never called (delete it when you want). */
function dt_pick_account_old(PDO $pdo, int $id, string $role, bool $needed, string $label, string $field): int
{
    if ($id <= 0) {
        if ($needed) {
            throw new DtFail($label . ' is required.', false, $field);
        }

        return 0;
    }
    $row = dt_q($pdo, 'SELECT accounttype, status FROM accounts WHERE accountid = :id', ['id' => $id])->fetch();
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

    return $id;
}

/** Add the posted purchase accounts to the clean purchase input: header 'payable' and 'debit' on every line. */
function dt_add_purchase_accounts(array $d): array
{
    $d['payable'] = max(0, (int)($_POST['payableaccountid'] ?? 0));
    $decoded      = json_decode((string)($_POST['lines'] ?? ''), true);
    $raw          = is_array($decoded) ? array_values($decoded) : [];
    foreach ($d['lines'] as $k => $l) {
        $r                       = $raw[$k] ?? null;
        $d['lines'][$k]['debit'] = is_array($r) ? max(0, (int)($r['debitaccountid'] ?? 0)) : 0;
    }

    return $d;
}

/** Validate the accounts of a purchase. Returns the payable account id (0 when paid in full and none chosen). */
function dt_purchase_check_accounts(PDO $pdo, array $d): int
{
    foreach ($d['lines'] as $k => $l) {
        dt_pick_account($pdo, (int)$l['debit'], 'inventory', true, 'Line ' . ($k + 1) . ': inventory (debit) account', 'lines:' . ($k + 1) . ':debit');
    }

    return dt_pick_account($pdo, (int)$d['payable'], 'payable', ($d['total'] - $d['paid']) > 0, 'Accounts Payable (credit) account', 'payableaccountid');
}

/** Add the posted sale accounts to the clean sale input: header 'revenue', 'receivable', 'cogs' and 'inventory' on every line. */
function dt_add_sale_accounts(array $d): array
{
    return dt_read_sale_deposit(dt_add_sale_accounts_base($d));
}

function dt_add_sale_accounts_base(array $d): array
{
    $d['revenue']    = max(0, (int)($_POST['revenueaccountid'] ?? 0));
    $d['receivable'] = max(0, (int)($_POST['receivableaccountid'] ?? 0));
    $d['cogs']       = max(0, (int)($_POST['cogsaccountid'] ?? 0));
    $decoded         = json_decode((string)($_POST['inventoryaccounts'] ?? ''), true);
    $inv             = is_array($decoded) ? array_values($decoded) : [];
    foreach ($d['lines'] as $k => $l) {
        $d['lines'][$k]['inventory'] = max(0, (int)($inv[$k] ?? 0));
    }

    return $d;
}

/**
 * Validate the accounts of a sale. $lineCosts = cost of every line (quantity x cost each, minor units).
 * $checkLines is false when the lines cannot change (invoice with returns or refunds).
 *
 * @return array{revenue:int,receivable:int,cogs:int,lines:array<int,int>} Account ids (0 = none).
 */
function dt_sale_check_accounts(PDO $pdo, array $d, int $total, int $paid, array $lineCosts, bool $checkLines): array
{
    $out = [
        'revenue'    => dt_pick_account($pdo, (int)$d['revenue'], 'revenue', $total > 0, 'Sales Revenue (credit) account', 'revenueaccountid'),
        'receivable' => dt_pick_account($pdo, (int)$d['receivable'], 'receivable', ($total - $paid) > 0, 'Accounts Receivable (debit) account', 'receivableaccountid'),
        'cogs'       => dt_pick_account($pdo, (int)$d['cogs'], 'cogs', array_sum($lineCosts) > 0, 'Cost of Goods Sold (debit) account', 'cogsaccountid'),
        'lines'      => [],
    ];
    if ($checkLines) {
        foreach ($d['lines'] as $k => $l) {
            $out['lines'][$k] = dt_pick_account($pdo, (int)$l['inventory'], 'inventory', ($lineCosts[$k] ?? 0) > 0, 'Line ' . ($k + 1) . ': inventory (credit) account', 'lines:' . ($k + 1) . ':inventory');
        }
    }

    return $out;
}

/** Cost of the animals of an invoice grouped by inventory account (minor units). Old lines without an account use the default code. */
function dt_invoice_cost_by_inventory(PDO $pdo, int $invoiceId): array
{
    $out = [];
    foreach (dt_q(
        $pdo,
        'SELECT COALESCE(inventoryaccountid, 0) AS acc, SUM(quantity * costeach) AS cost FROM invoiceitems
          WHERE invoiceid = :id GROUP BY COALESCE(inventoryaccountid, 0)',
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

/** Active accounts for the journal selects, by type, and the default account id of every role (matched by the old codes). */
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

/** Account ids already used by the purchase or invoice being edited (they stay selectable even if not ticked). */
function dt_dropdown_keep_ids(PDO $pdo): array
{
    $keep = [];
    $pid  = max(0, (int)($_POST['purchaseid'] ?? 0));
    $iid  = max(0, (int)($_POST['invoiceid'] ?? 0));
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
    $res = dt_lookup_journal_accounts_v4($pdo);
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
function dt_lookup_journal_accounts_v4(PDO $pdo): array
{
    $typeKeys = ['Assets' => 'assets', 'Liability' => 'liability', 'Expense' => 'expense'];
    $lists    = [
        'assets' => [], 'liability' => [], 'expense' => [],
        'inventory' => [], 'receivable' => [], 'payable' => [], 'revenue' => [], 'cogs' => [], 'equity' => [],
    ];
    $rows = dt_q(
        $pdo,
        "SELECT a.accountid, a.code, a.accountname, a.accounttype, a.accountrole,
                (SELECT COUNT(*) FROM accounts c WHERE c.parentaccountid = a.accountid) AS kids
           FROM accounts a
          WHERE a.status = 'ON' AND a.accounttype IN ('Assets', 'Liability', 'Equity', 'Revenue', 'Expense')"
    )->fetchAll();
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));
    foreach ($rows as $r) {
        $item = ['accountid' => (int)$r['accountid'], 'code' => (string)$r['code'], 'accountname' => (string)$r['accountname']];
        $type = (string)$r['accounttype'];
        if (isset($typeKeys[$type])) {
            $lists[$typeKeys[$type]][] = $item;
        }
        if ((int)$r['kids'] > 0) {
            continue; // group accounts are never posted to
        }
        foreach (DT_ROLE_INFO as $key => $info) {
            if (in_array($type, $info['types'], true)) {
                $lists[$key][] = $item;
                if ((string)($r['accountrole'] ?? '') === $info['role']) {
                    $pref[$key] ??= (int)$r['accountid'];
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

/** Old version, never called. */
function dt_lookup_journal_accounts_v3(PDO $pdo): array
{
    $typeKeys = ['Assets' => 'assets', 'Liability' => 'liability', 'Expense' => 'expense'];
    $lists    = [
        'assets' => [], 'liability' => [], 'expense' => [],
        'inventory' => [], 'receivable' => [], 'payable' => [], 'revenue' => [], 'cogs' => [], 'equity' => [],
    ];
    $rows = dt_q(
        $pdo,
        "SELECT a.accountid, a.code, a.accountname, a.accounttype, a.accountrole,
                (SELECT COUNT(*) FROM accounts c WHERE c.parentaccountid = a.accountid) AS kids
           FROM accounts a
          WHERE a.status = 'ON' AND a.accounttype IN ('Assets', 'Liability', 'Equity', 'Revenue', 'Expense')"
    )->fetchAll();
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));
    foreach ($rows as $r) {
        $item = ['accountid' => (int)$r['accountid'], 'code' => (string)$r['code'], 'accountname' => (string)$r['accountname']];
        $type = (string)$r['accounttype'];
        if (isset($typeKeys[$type])) {
            $lists[$typeKeys[$type]][] = $item;
        }
        if ((int)$r['kids'] > 0) {
            continue; // group accounts are never posted to
        }
        foreach (DT_ROLE_INFO as $key => $info) {
            if ((string)($r['accountrole'] ?? '') === $info['role'] && in_array($type, $info['types'], true)) {
                $lists[$key][] = $item;
            }
        }
    }
    $defaults = [];
    foreach (DT_ROLE_INFO as $role => $info) {
        $defaults[$role] = (int)($lists[$role][0]['accountid'] ?? 0);
    }

    return ['lists' => $lists, 'defaults' => $defaults];
}

/** Old version (by type and hard-coded codes), never called (delete it when you want). */
function dt_lookup_journal_accounts_v2(PDO $pdo): array
{
    $keys   = ['Assets' => 'assets', 'Liability' => 'liability', 'Equity' => 'equity', 'Revenue' => 'revenue', 'Expense' => 'expense'];
    $lists  = ['assets' => [], 'liability' => [], 'equity' => [], 'revenue' => [], 'expense' => []];
    $byCode = [];
    $rows   = dt_q($pdo, "SELECT accountid, code, accountname, accounttype FROM accounts WHERE status = 'ON' AND accounttype IN ('Assets', 'Liability', 'Equity', 'Revenue', 'Expense')")->fetchAll();
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));
    foreach ($rows as $r) {
        $item                                      = ['accountid' => (int)$r['accountid'], 'code' => (string)$r['code'], 'accountname' => (string)$r['accountname']];
        $lists[$keys[(string)$r['accounttype']]][] = $item;
        $byCode[(string)$r['code']]                = $item['accountid'];
    }
    $defaults = [];
    foreach (DT_ROLE_INFO as $role => $info) {
        $defaults[$role] = $byCode[$info['default']] ?? 0;
    }

    return ['lists' => $lists, 'defaults' => $defaults];
}

/** Old version (no Equity list), never called. */
function dt_lookup_journal_accounts_old(PDO $pdo): array
{
    $keys   = ['Assets' => 'assets', 'Liability' => 'liability', 'Revenue' => 'revenue', 'Expense' => 'expense'];
    $lists  = ['assets' => [], 'liability' => [], 'revenue' => [], 'expense' => []];
    $byCode = [];
    $rows   = dt_q($pdo, "SELECT accountid, code, accountname, accounttype FROM accounts WHERE status = 'ON' AND accounttype IN ('Assets', 'Liability', 'Revenue', 'Expense')")->fetchAll();
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));
    foreach ($rows as $r) {
        $item                                   = ['accountid' => (int)$r['accountid'], 'code' => (string)$r['code'], 'accountname' => (string)$r['accountname']];
        $lists[$keys[(string)$r['accounttype']]][] = $item;
        $byCode[(string)$r['code']]             = $item['accountid'];
    }
    $defaults = [];
    foreach (DT_ROLE_INFO as $role => $info) {
        $defaults[$role] = $byCode[$info['default']] ?? 0;
    }

    return ['lists' => $lists, 'defaults' => $defaults];
}

/** Inventory account of the latest purchase line of every livestock item: [livestockid => accountid]. */
function dt_last_inventory_accounts(PDO $pdo): array
{
    $out = [];
    try {
        foreach (dt_q(
            $pdo,
            'SELECT x.livestockid AS lid, x.debitaccountid AS acc FROM purchaseitems x
              INNER JOIN (SELECT livestockid, MAX(purchaseitemid) AS mid FROM purchaseitems
                           WHERE livestockid IS NOT NULL AND debitaccountid IS NOT NULL GROUP BY livestockid) m ON m.mid = x.purchaseitemid'
        )->fetchAll() as $r) {
            $out[(int)$r['lid']] = (int)$r['acc'];
        }
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
            throw $e;
        }
        dt_log_error('[livestock last inventory] skipped: ' . dt_describe_throwable($e));
    }

    return $out;
}

/** Add the account lists and the default inventory account of every livestock row to a lookups payload. */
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

/** Adds the account lists and the default inventory account of every livestock row, and filters the Paid From / Receipt To list. */
function dt_with_journal_lookups(PDO $pdo, array $data): array
{
    $data = dt_with_journal_lookups_old($pdo, $data);
    if (isset($data['accounts']) && is_array($data['accounts'])) {
        $data['accounts'] = dt_dropdown_paidfrom($pdo, $data['accounts']);
    }

    return $data;
}

/** Old version (no Paid From filter), used as the base of the new one above. */
function dt_with_journal_lookups_old(PDO $pdo, array $data): array
{
    $last = dt_last_inventory_accounts($pdo);
    foreach ($data['livestock'] as $k => $a) {
        $data['livestock'][$k]['invaccount'] = $last[(int)$a['livestockid']] ?? 0;
    }
    $data['jaccounts'] = dt_lookup_journal_accounts($pdo);

    return $data;
}

/** Add the posted opening-stock accounts and the opening value (stock x cost each, minor units) to the clean livestock input. */
function dt_add_opening_accounts(array $d): array
{
    $d             = dt_add_opening_accounts_base($d);
    $d['opendate'] = trim((string)($_POST['openingdate'] ?? ''));

    return $d;
}

/** Base of dt_add_opening_accounts(): accounts and opening value (still used). */
function dt_add_opening_accounts_base(array $d): array
{
    $d['invacc'] = max(0, (int)($_POST['inventoryaccountid'] ?? 0));
    $d['eqacc']  = max(0, (int)($_POST['equityaccountid'] ?? 0));
    $d['value']  = $d['stock'] * dt_decimal_to_minor($d['cost'], 2);
    if ($d['value'] > DT_MAX_TOTAL_MINOR) {
        throw new DtFail('The opening value (cost each x current stock) is too large (maximum 999,999,999.99).', false, 'currentstock');
    }

    return $d;
}

/**
 * Post, replace or remove the opening stock journal entry of a livestock item (call inside the transaction).
 * Dr Inventory / Cr Opening Balance Equity for stock x cost each.
 * Add: both accounts are required when the value is above 0.
 * Edit: an existing entry is replaced (removed when the value is 0). An item that never had an entry
 * (bought through purchases) gets one only when the user chooses the accounts, so nothing is counted twice.
 *
 * @throws DtFail When an account is missing, OFF or of the wrong type.
 */
function dt_sync_opening_journal(PDO $pdo, array $d, int $livestockId, bool $edit): void
{
    $s = BF_LIVESTOCK;
    if ($edit) {
        $row = dt_q($pdo, "SELECT openingdate, openingqty, openingcost FROM `{$s['table']}` WHERE `{$s['id']}` = :id", ['id' => $livestockId])->fetch();
        if (!is_array($row) || $row['openingdate'] === null) {
            return; // no opening entry: nothing is posted from the current stock
        }
        $qty   = (int)$row['openingqty'];
        $cost  = (string)$row['openingcost'];
        $value = $qty * dt_decimal_to_minor($cost, 2);
        $date  = (string)$row['openingdate'];
        if ($d['opendate'] !== '') {
            $date = dt_parse_date($d['opendate'], 'Opening date must be a valid date.', 'openingdate');
        }
    } else {
        if ($d['value'] <= 0) {
            return;
        }
        $qty   = (int)$d['stock'];
        $cost  = (string)$d['cost'];
        $value = $d['value'];
        $date  = dt_parse_date($d['opendate'], 'Opening date must be a valid date.', 'openingdate');
    }
    if ($value <= 0) {
        return;
    }

    $inv = dt_pick_account($pdo, $d['invacc'], 'inventory', true, 'Inventory (debit) account', 'inventoryaccountid');
    $eq  = dt_pick_account($pdo, $d['eqacc'], 'equity', true, 'Opening Balance / Revenue (credit) account', 'equityaccountid');

    if ($edit) {
        dt_journal_delete($pdo, DT_JOURNAL_OPENING, $livestockId);
    }
    dt_journal_post(
        $pdo,
        DT_JOURNAL_OPENING,
        $livestockId,
        $date,
        'Opening stock: ' . $d['name'],
        [
            ['account' => $inv, 'debit' => $value, 'credit' => 0, 'skip' => 0],
            ['account' => $eq, 'debit' => 0, 'credit' => $value, 'skip' => 0],
        ]
    );
    dt_q(
        $pdo,
        "UPDATE `{$s['table']}` SET `openingdate` = :d, `openingqty` = :q, `openingcost` = :c WHERE `{$s['id']}` = :id",
        ['d' => $date, 'q' => $qty, 'c' => $cost, 'id' => $livestockId]
    );
}

/** Old version (Equity label), never called. */
function dt_sync_opening_journal_v1(PDO $pdo, array $d, int $livestockId, bool $edit): void
{
    $s = BF_LIVESTOCK;
    if ($edit) {
        $row = dt_q($pdo, "SELECT openingdate, openingqty, openingcost FROM `{$s['table']}` WHERE `{$s['id']}` = :id", ['id' => $livestockId])->fetch();
        if (!is_array($row) || $row['openingdate'] === null) {
            return; // no opening entry: nothing is posted from the current stock
        }
        $qty   = (int)$row['openingqty'];
        $cost  = (string)$row['openingcost'];
        $value = $qty * dt_decimal_to_minor($cost, 2);
        $date  = (string)$row['openingdate'];
        if ($d['opendate'] !== '') {
            $date = dt_parse_date($d['opendate'], 'Opening date must be a valid date.', 'openingdate');
        }
    } else {
        if ($d['value'] <= 0) {
            return;
        }
        $qty   = (int)$d['stock'];
        $cost  = (string)$d['cost'];
        $value = $d['value'];
        $date  = dt_parse_date($d['opendate'], 'Opening date must be a valid date.', 'openingdate');
    }
    if ($value <= 0) {
        return;
    }

    $inv = dt_pick_account($pdo, $d['invacc'], 'inventory', true, 'Inventory (debit) account', 'inventoryaccountid');
    $eq  = dt_pick_account($pdo, $d['eqacc'], 'equity', true, 'Opening Balance / Equity (credit) account', 'equityaccountid');

    if ($edit) {
        dt_journal_delete($pdo, DT_JOURNAL_OPENING, $livestockId);
    }
    dt_journal_post(
        $pdo,
        DT_JOURNAL_OPENING,
        $livestockId,
        $date,
        'Opening stock: ' . $d['name'],
        [
            ['account' => $inv, 'debit' => $value, 'credit' => 0, 'skip' => 0],
            ['account' => $eq, 'debit' => 0, 'credit' => $value, 'skip' => 0],
        ]
    );
    dt_q(
        $pdo,
        "UPDATE `{$s['table']}` SET `openingdate` = :d, `openingqty` = :q, `openingcost` = :c WHERE `{$s['id']}` = :id",
        ['d' => $date, 'q' => $qty, 'c' => $cost, 'id' => $livestockId]
    );
}

/** Old version (rebuilt the entry from current stock x cost each), never called (delete it when you want). */
function dt_sync_opening_journal_old(PDO $pdo, array $d, int $livestockId, bool $edit): void
{
    $oldDate = false;
    if ($edit) {
        $oldDate = dt_q(
            $pdo,
            'SELECT entrydate FROM journalentries WHERE sourcetype = :t AND sourceid = :s ORDER BY journalentryid ASC LIMIT 1',
            ['t' => DT_JOURNAL_OPENING, 's' => $livestockId]
        )->fetchColumn();
        dt_journal_delete($pdo, DT_JOURNAL_OPENING, $livestockId);
    }
    if ($d['value'] <= 0) {
        return;
    }
    if ($edit && $oldDate === false && $d['invacc'] <= 0 && $d['eqacc'] <= 0) {
        return; // item without an opening entry and no accounts chosen: nothing to post
    }

    $inv = dt_pick_account($pdo, $d['invacc'], 'inventory', true, 'Inventory (debit) account', 'inventoryaccountid');
    $eq  = dt_pick_account($pdo, $d['eqacc'], 'equity', true, 'Opening Balance / Equity (credit) account', 'equityaccountid');

    dt_journal_post(
        $pdo,
        DT_JOURNAL_OPENING,
        $livestockId,
        $oldDate !== false ? (string)$oldDate : date('Y-m-d'),
        'Opening stock: ' . $d['name'],
        [
            ['account' => $inv, 'debit' => $d['value'], 'credit' => 0, 'skip' => 0],
            ['account' => $eq, 'debit' => 0, 'credit' => $d['value'], 'skip' => 0],
        ]
    );
}

/** Opening entry of a livestock item for the Edit modal: whether it exists and its two accounts. */
function dt_act_openingget(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['livestockid'] ?? 0));
    $out = ['has' => false, 'inv' => 0, 'eq' => 0, 'date' => '', 'qty' => 0, 'cost' => '0.00'];
    $lv  = dt_q($pdo, 'SELECT openingdate, openingqty, openingcost FROM livestock WHERE livestockid = :id', ['id' => $id])->fetch();
    if (is_array($lv) && $lv['openingdate'] !== null) {
        $out['date'] = (string)$lv['openingdate'];
        $out['qty']  = (int)$lv['openingqty'];
        $out['cost'] = dt_signed_decimal(dt_sum_to_minor((string)$lv['openingcost']));
    }
    foreach (dt_q(
        $pdo,
        'SELECT l.accountid, l.debit FROM journallines l INNER JOIN journalentries e ON e.journalentryid = l.journalentryid
          WHERE e.sourcetype = :t AND e.sourceid = :s',
        ['t' => DT_JOURNAL_OPENING, 's' => $id]
    )->fetchAll() as $r) {
        $out['has'] = true;
        if ((float)$r['debit'] > 0) {
            $out['inv'] = (int)$r['accountid'];
        } else {
            $out['eq'] = (int)$r['accountid'];
        }
    }

    return ['success' => true, 'data' => $out];
}

function dt_act_purchaselookups_ja(PDO $pdo): array
{
    $r         = dt_act_purchaselookups($pdo);
    $r['data'] = dt_with_journal_lookups($pdo, $r['data']);

    return $r;
}

function dt_act_salelookups_ja(PDO $pdo): array
{
    $r                     = dt_act_salelookups_ja_base($pdo);
    $r['data']['deposits'] = dt_deposit_account_list($pdo);

    return $r;
}

function dt_act_salelookups_ja_base(PDO $pdo): array
{
    $r         = dt_act_salelookups($pdo);
    $r['data'] = dt_with_journal_lookups($pdo, $r['data']);

    return $r;
}

function dt_act_purchaseeditlookups_ja(PDO $pdo): array
{
    $r         = dt_act_purchaseeditlookups($pdo); // throws as before
    $id        = max(0, (int)($_POST['purchaseid'] ?? 0));
    $r['data'] = dt_with_journal_lookups($pdo, $r['data']);
    $r['data']['payableaccountid'] = (int)dt_q($pdo, 'SELECT COALESCE(payableaccountid, 0) FROM purchases WHERE purchaseid = :id', ['id' => $id])->fetchColumn();
    $k = 0;
    foreach (dt_q(
        $pdo,
        "SELECT COALESCE(debitaccountid, 0) AS acc, costeach FROM purchaseitems WHERE purchaseid = :id AND itemtype = 'Livestock' ORDER BY purchaseitemid ASC",
        ['id' => $id]
    )->fetchAll() as $row) {
        if (isset($r['data']['lines'][$k])) {
            $r['data']['lines'][$k]['debitaccountid'] = (int)$row['acc'];
            $r['data']['lines'][$k]['costeach']       = dt_signed_decimal(dt_sum_to_minor((string)$row['costeach']));
        }
        $k++;
    }

    return $r;
}

/** Old version (no Cost Each per line), never called. */
function dt_act_purchaseeditlookups_ja_oldpc(PDO $pdo): array
{
    $r         = dt_act_purchaseeditlookups($pdo); // throws as before
    $id        = max(0, (int)($_POST['purchaseid'] ?? 0));
    $r['data'] = dt_with_journal_lookups($pdo, $r['data']);
    $r['data']['payableaccountid'] = (int)dt_q($pdo, 'SELECT COALESCE(payableaccountid, 0) FROM purchases WHERE purchaseid = :id', ['id' => $id])->fetchColumn();
    $k = 0;
    foreach (dt_q(
        $pdo,
        "SELECT COALESCE(debitaccountid, 0) FROM purchaseitems WHERE purchaseid = :id AND itemtype = 'Livestock' ORDER BY purchaseitemid ASC",
        ['id' => $id]
    )->fetchAll(PDO::FETCH_COLUMN) as $acc) {
        if (isset($r['data']['lines'][$k])) {
            $r['data']['lines'][$k]['debitaccountid'] = (int)$acc;
        }
        $k++;
    }

    return $r;
}

function dt_act_saleeditlookups_ja(PDO $pdo): array
{
    $r                     = dt_act_saleeditlookups_ja_base($pdo);
    $r['data']['deposits'] = dt_deposit_account_list($pdo);

    return $r;
}

function dt_act_saleeditlookups_ja_base(PDO $pdo): array
{
    $r         = dt_act_saleeditlookups($pdo); // throws as before
    $id        = max(0, (int)($_POST['invoiceid'] ?? 0));
    $r['data'] = dt_with_journal_lookups($pdo, $r['data']);
    $h         = dt_q($pdo, 'SELECT COALESCE(revenueaccountid, 0) AS r, COALESCE(receivableaccountid, 0) AS v, COALESCE(cogsaccountid, 0) AS c FROM invoices WHERE invoiceid = :id', ['id' => $id])->fetch();
    $r['data']['revenueaccountid']    = (int)($h['r'] ?? 0);
    $r['data']['receivableaccountid'] = (int)($h['v'] ?? 0);
    $r['data']['cogsaccountid']       = (int)($h['c'] ?? 0);
    $k = 0;
    foreach (dt_q($pdo, 'SELECT COALESCE(inventoryaccountid, 0) FROM invoiceitems WHERE invoiceid = :id ORDER BY invoiceitemid ASC', ['id' => $id])->fetchAll(PDO::FETCH_COLUMN) as $acc) {
        if (isset($r['data']['lines'][$k])) {
            $r['data']['lines'][$k]['inventoryaccountid'] = (int)$acc;
        }
        $k++;
    }

    return $r;
}

/** Old version (hardcoded accounts), never called (delete it when you want). */
function dt_journal_purchase_lines_old(PDO $pdo, int $total, int $paid, int $payAccountId): array
{
    $due = $total - $paid;
    if ($due < 0) {
        throw new DtFail('Paid amount cannot be more than the purchase total.', false, 'paidamount');
    }
    $lines = [];
    if ($total > 0) {
        $lines[] = ['account' => dt_journal_account($pdo, DT_ACC_LIVESTOCK), 'debit' => $total, 'credit' => 0, 'skip' => 0];
    }
    if ($paid > 0) {
        $lines[] = ['account' => $payAccountId, 'debit' => 0, 'credit' => $paid, 'skip' => 1];
    }
    if ($due > 0) {
        $lines[] = ['account' => dt_journal_account($pdo, DT_ACC_PAYABLE), 'debit' => 0, 'credit' => $due, 'skip' => 0];
    }

    return $lines;
}

/**
 * Journal lines of a sale: Dr receiving account (paid, skip), Dr Accounts Receivable (balance due), Dr COGS (cost);
 * Cr Sales Revenue (total), Cr Livestock inventory (cost).
 *
 * @param PDO $pdo         Connection.
 * @param int $total       Invoice total in minor units.
 * @param int $paid        Paid amount in minor units.
 * @param int $recvAccount Receiving account (used only when paid > 0).
 * @param int $cost        Cost of the animals sold in minor units (quantity x cost each).
 *
 * @return list<array<string,int>> Lines.
 *
 * @throws DtFail When an accounting account is missing.
 */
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

/** Old version (hardcoded accounts), never called (delete it when you want). */
function dt_journal_sale_lines_old(PDO $pdo, int $total, int $paid, int $recvAccount, int $cost): array
{
    $due = $total - $paid;
    if ($due < 0) {
        throw new DtFail('Paid amount cannot be more than the total.', false, 'paidamount');
    }
    $lines = [];
    if ($paid > 0) {
        $lines[] = ['account' => $recvAccount, 'debit' => $paid, 'credit' => 0, 'skip' => 1];
    }
    if ($due > 0) {
        $lines[] = ['account' => dt_journal_account($pdo, DT_ACC_RECEIVABLE), 'debit' => $due, 'credit' => 0, 'skip' => 0];
    }
    if ($cost > 0) {
        $lines[] = ['account' => dt_journal_account($pdo, DT_ACC_COGS), 'debit' => $cost, 'credit' => 0, 'skip' => 0];
    }
    if ($total > 0) {
        $lines[] = ['account' => dt_journal_account($pdo, DT_ACC_REVENUE), 'debit' => 0, 'credit' => $total, 'skip' => 0];
    }
    if ($cost > 0) {
        $lines[] = ['account' => dt_journal_account($pdo, DT_ACC_LIVESTOCK), 'debit' => 0, 'credit' => $cost, 'skip' => 0];
    }

    return $lines;
}

/**
 * Remove the journal entry of a source record (purchase, sale ...) with its lines.
 * Call it before posting a new entry on edit, and before deleting the source record. Missing journal tables are skipped.
 *
 * @param PDO    $pdo        Connection.
 * @param string $sourceType purchase | sale | salereturn | salerefund.
 * @param int    $sourceId   Id of the source record.
 *
 * @return void
 *
 * @throws PDOException On a database error other than a missing table or column.
 */
function dt_journal_delete(PDO $pdo, string $sourceType, int $sourceId): void
{
    try {
        dt_q(
            $pdo,
            'DELETE l FROM journallines l INNER JOIN journalentries e ON e.journalentryid = l.journalentryid
              WHERE e.sourcetype = :t AND e.sourceid = :s',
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

/* ---------- Weighted average cost, sale return journal, sale refund journal ---------- */

/**
 * Weighted average cost each in minor units, rounded half up: (stock x cost + added cost) / (stock + added quantity).
 *
 * @param int    $stock        Animals on hand before the purchase.
 * @param string $costEach     Current cost each (decimal text).
 * @param int    $addQty       Animals added.
 * @param int    $addCostMinor Total purchase cost of the added animals (minor units).
 *
 * @return int Cost each in minor units.
 */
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
 * Purchase edit: set the cost each of the LAST line of every animal to the weighted average (the lines already saved keep
 * their own cost each). The old animals of this purchase are taken out at the current cost first.
 *
 * @param array<int,array<string,int>> $lines   Clean purchase lines (by reference, returned unchanged in shape).
 * @param array<int,array<string,mixed>> $animals Locked livestock rows (stock and costeach before the edit).
 * @param array<int,int>                $back    Animals the old lines added, per livestock id.
 *
 * @return array<int,array<string,int>> The lines.
 */
function dt_wavg_lines(array &$lines, array $animals, array $back): array
{
    $sq   = [];
    $sc   = [];
    $last = [];
    foreach ($lines as $k => $l) {
        $lid        = (int)$l['livestockid'];
        $sq[$lid]   = ($sq[$lid] ?? 0) + (int)$l['qty'];
        $sc[$lid]   = ($sc[$lid] ?? 0) + (int)$l['linetotal'];
        $last[$lid] = $k;
    }
    foreach ($sq as $lid => $q) {
        $rem                           = max(0, (int)$animals[$lid]['stock'] - (int)($back[$lid] ?? 0));
        $lines[$last[$lid]]['costeach'] = dt_weighted_cost($rem, (string)$animals[$lid]['costeach'], $q, $sc[$lid]);
    }

    return $lines;
}

/** Saved account id, or the account with the role when none was saved (old rows). */
function dt_role_account_or(PDO $pdo, int $saved, string $role): int
{
    return $saved > 0 ? $saved : dt_journal_account($pdo, $role);
}

/**
 * Journal of a sale return: Dr Sales Revenue / Cr Accounts Receivable (value of the animals),
 * Dr Inventory / Cr Cost of Goods Sold (cost each stored on the invoice line x quantity).
 *
 * @param array<int,array<string,int>> $rows Return rows of dt_act_returnsave() (itemid, qty, total).
 */
function dt_post_return_journal(PDO $pdo, int $invoiceId, int $returnId, string $date, string $customer, array $rows): void
{
    $h = dt_q(
        $pdo,
        'SELECT COALESCE(revenueaccountid, 0) AS r, COALESCE(receivableaccountid, 0) AS v, COALESCE(cogsaccountid, 0) AS c FROM invoices WHERE invoiceid = :id',
        ['id' => $invoiceId]
    )->fetch();
    $h = is_array($h) ? $h : ['r' => 0, 'v' => 0, 'c' => 0];

    $value = 0;
    $cost  = 0;
    $byInv = [];
    foreach ($rows as $row) {
        $line = dt_q(
            $pdo,
            'SELECT costeach, COALESCE(inventoryaccountid, 0) AS inv FROM invoiceitems WHERE invoiceitemid = :id',
            ['id' => (int)$row['itemid']]
        )->fetch();
        $unit        = is_array($line) ? (string)$line['costeach'] : '0';
        $lineCost    = (int)$row['qty'] * dt_decimal_to_minor($unit, 2);
        $inv         = (is_array($line) && (int)$line['inv'] > 0) ? (int)$line['inv'] : dt_journal_account($pdo, 'inventory');
        $byInv[$inv] = ($byInv[$inv] ?? 0) + $lineCost;
        $value      += (int)$row['total'];
        $cost       += $lineCost;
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

/**
 * Journal of a sale refund: Dr Accounts Receivable / Cr paying account (skip = 1: salerefunds already counts the cash).
 */
function dt_post_refund_journal(PDO $pdo, int $invoiceId, int $refundId, string $date, string $customer, int $amount, int $payAccountId): void
{
    $recv = (int)dt_q($pdo, 'SELECT COALESCE(receivableaccountid, 0) FROM invoices WHERE invoiceid = :id', ['id' => $invoiceId])->fetchColumn();
    dt_journal_post(
        $pdo,
        'salerefund',
        $refundId,
        $date,
        'Refund #' . $refundId . ' of sale #' . $invoiceId . ' ' . $customer,
        [
            ['account' => dt_role_account_or($pdo, $recv, 'receivable'), 'debit' => $amount, 'credit' => 0, 'skip' => 0],
            ['account' => $payAccountId, 'debit' => 0, 'credit' => $amount, 'skip' => 1],
        ]
    );
}

/* ---------- None supplier, purchase list rules, quotation list rules, customer position ---------- */

/**
 * Id of the "None" supplier: the suppliers row named BF_NO_SUPPLIER_NAME (case-insensitive), created once when missing.
 * suppliers has only one NOT NULL column besides its id (name); contact and address are nullable, so they get NULL.
 * Call it only inside a transaction (same GET_LOCK pattern as dt_walkin_customer_id).
 *
 * @param PDO $pdo Connection.
 *
 * @return int Supplier id.
 *
 * @throws DtFail When the lock cannot be taken.
 */
function dt_none_supplier_id(PDO $pdo): int
{
    $find = static function (bool $lock) use ($pdo): int {
        $id = dt_q(
            $pdo,
            'SELECT supplierid FROM suppliers WHERE LOWER(name) = LOWER(:n) ORDER BY supplierid ASC LIMIT 1' . ($lock ? ' FOR UPDATE' : ''),
            ['n' => BF_NO_SUPPLIER_NAME]
        )->fetchColumn();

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
            dt_log_error('[livestock none supplier] release lock failed: ' . dt_describe_throwable($e));
        }
    });

    $id = $find(true);
    if ($id === 0) {
        dt_q($pdo, 'INSERT INTO suppliers (name, contact, address) VALUES (:n, NULL, NULL)', ['n' => BF_NO_SUPPLIER_NAME]);
        $id = (int)$pdo->lastInsertId();
    }

    return $id;
}

/**
 * Quantity text of a decimal(10,4) column without useless zeros ("60.0000" gives "60", "2.5000" gives "2.5").
 *
 * @param string $q Decimal text.
 *
 * @return string Short text.
 */
function dt_trim_qty(string $q): string
{
    return str_contains($q, '.') ? rtrim(rtrim($q, '0'), '.') : $q;
}

/**
 * SQL of one purchase row with its supplier name and the number of lines (all lines, livestock lines).
 *
 * @param string $tail SQL appended after the join (WHERE and ORDER BY), fixed text, never user input.
 *
 * @return string SQL with the named placeholder of the tail.
 */
function dt_purchase_sql(string $tail): string
{
    $p = BF_PURCHASES;
    $i = BF_PURCHASEITEMS;

    return "SELECT p.`{$p['id']}` AS purchaseid, p.`{$p['supplierid']}` AS supplierid, s.name AS suppliername,
                   p.`{$p['date']}` AS purchasedate, p.`{$p['reference']}` AS reference, p.`{$p['note']}` AS note,
                   p.`{$p['total']}` AS totalamount, p.`{$p['paid']}` AS paidamount, p.`{$p['account']}` AS accountid,
                   (SELECT COUNT(*) FROM `{$i['table']}` x WHERE x.`{$i['purchaseid']}` = p.`{$p['id']}`) AS linecount,
                   (SELECT COUNT(*) FROM `{$i['table']}` x WHERE x.`{$i['purchaseid']}` = p.`{$p['id']}` AND x.`{$i['itemtype']}` = 'Livestock') AS livestockcount
              FROM `{$p['table']}` p
        LEFT JOIN suppliers s ON s.supplierid = p.`{$p['supplierid']}` " . $tail;
}

/**
 * Turn a row of dt_purchase_sql() into the payload of the purchases list, view and edit (integer minor units, money as text).
 * Edit needs exactly one livestock line; delete needs every line to be a livestock line.
 *
 * @param array<string,mixed> $r Row of dt_purchase_sql().
 *
 * @return array<string,mixed> Payload.
 */
function dt_purchase_row(array $r): array
{
    $total = dt_sum_to_minor((string)$r['totalamount']);
    $paid  = dt_sum_to_minor((string)$r['paidamount']);
    $due   = max(0, $total - $paid);
    $name  = trim((string)($r['suppliername'] ?? ''));
    $none  = $name === '' || strcasecmp($name, BF_NO_SUPPLIER_NAME) === 0;
    $lines = (int)$r['linecount'];
    $stock = (int)$r['livestockcount'];

    return [
        'purchaseid'   => (int)$r['purchaseid'],
        'supplierid'   => (int)$r['supplierid'],
        'suppliername' => $none ? BF_NO_SUPPLIER_NAME : $name,
        'nosupplier'   => $none,
        'purchasedate' => (string)$r['purchasedate'],
        'reference'    => (string)($r['reference'] ?? ''),
        'note'         => (string)($r['note'] ?? ''),
        'total'        => dt_signed_decimal($total),
        'paid'         => dt_signed_decimal($paid),
        'balance'      => dt_minor_to_decimal($due, 2),
        'status'       => $due <= 0 ? 'Paid' : ($paid > 0 ? 'Partial' : 'Unpaid'),
        'accountid'    => (int)($r['accountid'] ?? 0),
        'editable'     => $lines > 0 && $stock === $lines,
        'deletable'    => $lines > 0 && $stock === $lines,
    ];
}

/**
 * Payments of a purchase (see BF_PAYMENTS): the automatic one of this page (amount and account) and whether
 * payments entered on the Payments page exist. A missing table or column is logged and counts as none.
 *
 * @param PDO $pdo        Connection.
 * @param int $purchaseId Purchase id.
 *
 * @return array{auto:int,account:int,manual:bool} Automatic amount (minor units), its account and the manual flag.
 *
 * @throws PDOException On a database error other than a missing table or column.
 */
function dt_purchase_payments(PDO $pdo, int $purchaseId): array
{
    $s   = BF_PAYMENTS;
    $out = ['auto' => 0, 'account' => 0, 'manual' => false];
    try {
        foreach (dt_q(
            $pdo,
            "SELECT `{$s['accountid']}` AS accountid, `{$s['amount']}` AS amount, `{$s['note']}` AS note FROM `{$s['table']}` WHERE `{$s['purchaseid']}` = :id",
            ['id' => $purchaseId]
        )->fetchAll() as $row) {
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
        dt_log_error('[livestock purchase payments] skipped ' . $s['table'] . ': ' . dt_describe_throwable($e));
    }

    return $out;
}

/**
 * Split the note of a Walk-in sale or quotation ("Walk-in: NAME - note") into the walk-in name and the user note.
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
 * SQL of one quotation row with its customer and the displayed status (Draft or Sent past its valid-until date shows Expired).
 *
 * @param string $tail SQL appended after the join (WHERE and ORDER BY), fixed text, never user input.
 *
 * @return string SQL with the named placeholder of the tail.
 */
function dt_quotation_sql(string $tail): string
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

/**
 * Turn a row of dt_quotation_sql() into the payload of the quotations list, view and edit.
 *
 * @param array<string,mixed> $r Row of dt_quotation_sql().
 *
 * @return array<string,mixed> Payload (money as decimal text).
 */
function dt_quotation_row(array $r): array
{
    $w     = dt_parse_walkin_note((string)$r['customername'], (string)($r['note'] ?? ''));
    $label = $w['is'] ? BF_WALKIN_NAME . ($w['name'] !== '' ? ' (' . $w['name'] . ')' : '') : (string)$r['customername'];

    return [
        'quotationid'    => (int)$r['quotationid'],
        'customerid'     => (int)$r['customerid'],
        'customername'   => $label,
        'walkin'         => $w['is'],
        'walkinname'     => $w['name'],
        'primarycontact' => (string)($r['primarycontact'] ?? ''),
        'address'        => (string)($r['address'] ?? ''),
        'quotationdate'  => (string)$r['quotationdate'],
        'validuntil'     => (string)($r['validuntil'] ?? ''),
        'reference'      => (string)($r['reference'] ?? ''),
        'note'           => (string)($r['note'] ?? ''),
        'usernote'       => $w['note'],
        'total'          => dt_signed_decimal(dt_sum_to_minor((string)$r['totalamount'])),
        'status'         => (string)$r['status'],
        'displaystatus'  => (string)$r['displaystatus'],
    ];
}

/**
 * Make sure every livestock item of the posted quotation lines exists.
 *
 * @param PDO                              $pdo   Connection.
 * @param list<array<string,int>>          $lines Clean lines of dt_read_quotation_input().
 *
 * @return void
 *
 * @throws DtFail When a livestock item does not exist (field "lines:N:livestock").
 */
function dt_assert_livestock_exist(PDO $pdo, array $lines): void
{
    $s   = BF_LIVESTOCK;
    $ids = [];
    foreach ($lines as $l) {
        $ids[$l['livestockid']] = true;
    }
    $marks  = [];
    $params = [];
    foreach (array_keys($ids) as $k => $id) {
        $marks[]          = ':i' . $k;
        $params['i' . $k] = $id;
    }
    $found = [];
    foreach (dt_q($pdo, "SELECT `{$s['id']}` FROM `{$s['table']}` WHERE `{$s['id']}` IN (" . implode(', ', $marks) . ')', $params)->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $found[(int)$id] = true;
    }
    foreach ($lines as $k => $l) {
        if (!isset($found[$l['livestockid']])) {
            throw new DtFail('Line ' . ($k + 1) . ': the selected livestock item does not exist.', false, 'lines:' . ($k + 1) . ':livestock');
        }
    }
}

/**
 * Position of a registered customer (information only, nothing is stored or blocked), all in integer minor units.
 *   Receivable = sum over his invoices of the balance due (net total - (paid - refunded), never below 0), from dt_sale_sql().
 *   Credit     = sum over his invoices of the overpaid amount.
 *   Deposit    = receipts of the customer that pay no invoice (receipts.invoiceid NULL or 0). This is the ONLY deposit source in
 *                the database (there is no deposit table or column); the amount is not reduced by anything else.
 *   Payable    = credit + deposit. Net = receivable - payable decides the status.
 * A missing table or column (42S02 / 42S22) is logged and counts as 0.
 *
 * @param PDO $pdo              Connection.
 * @param int $customerId       Customer id.
 * @param int $excludeInvoiceId Invoice not counted (the one being edited), 0 for none.
 *
 * @return array<string,string> Receivable, payable, deposit, amount (absolute net) as decimal text, and the status.
 *
 * @throws PDOException On a database error other than a missing table or column.
 */
function dt_customer_position(PDO $pdo, int $customerId, int $excludeInvoiceId): array
{
    $v          = BF_INVOICES;
    $rc         = BF_RECEIPTS;
    $receivable = 0;
    $credit     = 0;
    $deposit    = 0;

    try {
        $tail   = "WHERE i.`{$v['customerid']}` = :c";
        $params = ['c' => $customerId];
        if ($excludeInvoiceId > 0) {
            $tail      .= " AND i.`{$v['id']}` <> :x";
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
        dt_log_error('[livestock customer position] skipped invoices: ' . dt_describe_throwable($e));
    }

    try {
        $raw     = dt_q(
            $pdo,
            "SELECT COALESCE(SUM(`{$rc['amount']}`), 0) FROM `{$rc['table']}` WHERE `{$rc['customerid']}` = :c AND (`{$rc['invoiceid']}` IS NULL OR `{$rc['invoiceid']}` = 0)",
            ['c' => $customerId]
        )->fetchColumn();
        $deposit = max(0, dt_deposit_balance_minor($pdo, $customerId, $excludeInvoiceId));
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
            throw $e;
        }
        dt_log_error('[livestock customer position] skipped ' . $rc['table'] . ': ' . dt_describe_throwable($e));
    }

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

/* ---------- Supplier position rules ---------- */

/**
 * SQL of the purchases of one supplier with the extra payments of each purchase (the ONLY place of the "extra paid" formula).
 * Extra paid = SUM(payments.amount) of the purchase where the note is empty or is not BF_PAYMENT_NOTE
 * (the automatic payment of this page is already inside purchases.paidamount, so it is never counted twice).
 * Fixed text, never user input. Named placeholders: :s always, :m when $withPayments, :x when $excludeOne.
 *
 * @param bool $withPayments True to include the payments subquery (false when the payments table is missing).
 * @param bool $excludeOne   True to leave one purchase out (the one being edited).
 *
 * @return string SQL.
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

/**
 * Effective paid amount of a row of dt_supplier_purchase_sql(), in minor units (scale 2).
 *
 * @param array<string,mixed> $row Row.
 *
 * @return int Minor units.
 */
function dt_purchase_effective_paid(array $row): int
{
    return dt_sum_to_minor((string)$row['paidamount']) + dt_sum_to_minor((string)$row['extrapaid']);
}

/**
 * Position of a supplier (information only, nothing is stored or blocked), all in integer minor units.
 *   Due        = per purchase max(0, total - effective paid). Credit = per purchase max(0, effective paid - total).
 *   Advance    = payments of the supplier that pay no purchase (purchaseid NULL or 0).
 *   Payable    = sum of Due (we owe the supplier).
 *   Receivable = sum of Credit + Advance (the supplier owes us).
 *   Net = Payable - Receivable decides the status.
 * A missing table or column (42S02 / 42S22) is logged and counts as 0.
 *
 * @param PDO $pdo               Connection.
 * @param int $supplierId        Supplier id.
 * @param int $excludePurchaseId Purchase not counted (the one being edited), 0 for none.
 *
 * @return array<string,string> payable, receivable, advance, amount (absolute net) as decimal text, and status.
 *
 * @throws PDOException On a database error other than a missing table or column.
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
            dt_log_error('[livestock supplier position] skipped ' . ($withPayments ? 'payments' : 'purchases') . ': ' . dt_describe_throwable($e));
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
        dt_log_error('[livestock supplier position] skipped ' . $y['table'] . ': ' . dt_describe_throwable($e));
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

/* ---------- Sale rules ---------- */

/**
 * Read and validate the posted sale fields (used by salesave, before the transaction).
 * Totals are never trusted from the browser: the line total and the invoice total are computed here in minor units.
 *
 * @return array{customerid:int,date:string,reference:?string,note:?string,livestockid:int,qty:int,price:int,total:int,paid:int,accountid:int} Clean fields.
 *
 * @throws DtFail On invalid input.
 */
function dt_read_sale_input(): array
{
    $rawCustomer = trim((string)($_POST['customerid'] ?? ''));
    $walkin      = strtolower($rawCustomer) === 'walkin';
    $customerId  = $walkin ? 0 : max(0, (int)$rawCustomer);
    $walkinName  = $walkin ? trim((string)($_POST['walkinname'] ?? '')) : '';
    $rawDate     = trim((string)($_POST['saledate'] ?? ''));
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
    $date = dt_parse_date($rawDate, 'Sale date must be a valid date.', 'saledate');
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

    $lines = [];
    $total = 0;
    foreach (array_values($decoded) as $k => $raw) {
        $line    = dt_read_quotation_line($raw, $k + 1);
        $total  += $line['total'];
        $lines[] = $line;
        if ($total > DT_MAX_TOTAL_MINOR) {
            throw new DtFail('The sale total is too large.', false, 'lines');
        }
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
        $rateMinor = dt_parse_decimal($rawRate, 3, 2, false, 'Type a VAT from 0 to 100, with up to 2 decimals.', 'vatrate');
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
        'customerid' => $customerId,
        'walkin'     => $walkin,
        'date'       => $date,
        'reference'  => $reference === '' ? null : $reference,
        'note'       => $finalNote,
        'subtotal'   => $subtotal,
        'discount'   => $discount,
        'vatrate'    => dt_minor_to_decimal($rateMinor, 2),
        'vatamount'  => $vat,
        'total'      => $total,
        'paid'       => $paid,
        'accountid'  => $paid > 0 ? $accountId : 0,
        'lines'      => $lines,
    ];
}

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

/** A typed or selected VAT is accepted from 0.00 to 100.00 (minor units: 500 = 5%). */
function dt_assert_vat_rate_v4(int $rateMinor): void
{
    if ($rateMinor < 0 || $rateMinor > 10000) {
        throw new DtFail('Type a VAT from 0 to 100, with up to 2 decimals.', false, 'vatrate');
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

/** Return value of a line scaled to the invoice grand total (a return gives back its share of discount and VAT). */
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

/** Old version (no discount, no VAT), never called. Delete it when you want. */
function dt_read_sale_input_nodiscount(): array
{
    $rawCustomer = trim((string)($_POST['customerid'] ?? ''));
    $walkin      = strtolower($rawCustomer) === 'walkin';
    $customerId  = $walkin ? 0 : max(0, (int)$rawCustomer);
    $walkinName  = $walkin ? trim((string)($_POST['walkinname'] ?? '')) : '';
    $rawDate     = trim((string)($_POST['saledate'] ?? ''));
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
    $date = dt_parse_date($rawDate, 'Sale date must be a valid date.', 'saledate');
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

    $lines = [];
    $total = 0;
    foreach (array_values($decoded) as $k => $raw) {
        $line    = dt_read_quotation_line($raw, $k + 1); // same rules and field keys: lines:N:livestock|quantity|priceeach
        $total  += $line['total'];
        $lines[] = $line;
        if ($total > DT_MAX_TOTAL_MINOR) {
            throw new DtFail('The sale total is too large.', false, 'lines');
        }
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
        'customerid' => $customerId,
        'walkin'     => $walkin,
        'date'       => $date,
        'reference'  => $reference === '' ? null : $reference,
        'note'       => $finalNote,
        'total'      => $total,
        'paid'       => $paid,
        'accountid'  => $paid > 0 ? $accountId : 0,
        'lines'      => $lines,
    ];
}

/** Replaced by the Walk-in version above (not called, delete it when you want). */
function dt_read_sale_input_prev(): array
{
    $customerId = max(0, (int)($_POST['customerid'] ?? 0));
    $rawDate    = trim((string)($_POST['saledate'] ?? ''));
    $reference  = trim((string)($_POST['reference'] ?? ''));
    $note       = trim((string)($_POST['note'] ?? ''));
    $rawPaid    = trim((string)($_POST['paidamount'] ?? ''));
    $accountId  = max(0, (int)($_POST['receivedinaccountid'] ?? 0));

    if ($customerId <= 0) {
        throw new DtFail('Customer is required.', false, 'customerid');
    }
    $date = dt_parse_date($rawDate, 'Sale date must be a valid date.', 'saledate');
    if (mb_strlen($reference) > DT_MAX_REFERENCE) {
        throw new DtFail('Reference is too long (maximum ' . DT_MAX_REFERENCE . ' characters).', false, 'reference');
    }
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('Note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }

    $decoded = json_decode((string)($_POST['lines'] ?? ''), true);
    if (!is_array($decoded) || $decoded === []) {
        throw new DtFail('Add at least one line.', false, 'lines');
    }
    if (count($decoded) > DT_MAX_LINES) {
        throw new DtFail('A sale can have at most ' . DT_MAX_LINES . ' lines.', false, 'lines');
    }

    $lines = [];
    $total = 0;
    foreach (array_values($decoded) as $k => $raw) {
        $line    = dt_read_quotation_line($raw, $k + 1); // same rules and field keys: lines:N:livestock|quantity|priceeach
        $total  += $line['total'];
        $lines[] = $line;
        if ($total > DT_MAX_TOTAL_MINOR) {
            throw new DtFail('The sale total is too large.', false, 'lines');
        }
    }

    $paid = dt_parse_decimal($rawPaid === '' ? '0' : $rawPaid, DT_TOTAL_INT_DIGITS, 2, false, 'Paid amount must be 0 or more, with up to 2 decimals.', 'paidamount');
    if ($paid > $total) {
        throw new DtFail('Paid amount cannot be more than the total.', false, 'paidamount');
    }
    if ($paid > 0 && $accountId <= 0) {
        throw new DtFail('Select the account the money was received into.', false, 'receivedinaccountid');
    }

    return [
        'customerid' => $customerId,
        'date'       => $date,
        'reference'  => $reference === '' ? null : $reference,
        'note'       => $note === '' ? null : $note,
        'total'      => $total,
        'paid'       => $paid,
        'accountid'  => $paid > 0 ? $accountId : 0,
        'lines'      => $lines,
    ];
}

/** Old one-animal version, no longer used (delete it when you want). */
function dt_read_sale_input_old(): array
{
    $customerId  = max(0, (int)($_POST['customerid'] ?? 0));
    $rawDate     = trim((string)($_POST['saledate'] ?? ''));
    $reference   = trim((string)($_POST['reference'] ?? ''));
    $note        = trim((string)($_POST['note'] ?? ''));
    $livestockId = max(0, (int)($_POST['livestockid'] ?? 0));
    $rawQty      = trim((string)($_POST['quantity'] ?? ''));
    $rawPrice    = trim((string)($_POST['unitprice'] ?? ''));
    $rawPaid     = trim((string)($_POST['paidamount'] ?? ''));
    $accountId   = max(0, (int)($_POST['receivedinaccountid'] ?? 0));

    if ($customerId <= 0) {
        throw new DtFail('Customer is required.', false, 'customerid');
    }
    $date = dt_parse_date($rawDate, 'Sale date must be a valid date.', 'saledate');
    if (mb_strlen($reference) > DT_MAX_REFERENCE) {
        throw new DtFail('Reference is too long (maximum ' . DT_MAX_REFERENCE . ' characters).', false, 'reference');
    }
    if ($livestockId <= 0) {
        throw new DtFail('Select a livestock item.', false, 'livestockid');
    }
    if (!preg_match('/^\d{1,' . DT_QTY_INT_DIGITS . '}$/D', $rawQty) || (int)$rawQty <= 0) {
        throw new DtFail('Quantity must be a whole number greater than 0.', false, 'quantity');
    }
    $qty   = (int)$rawQty;
    $price = dt_parse_decimal($rawPrice, DT_PRICE_INT_DIGITS, DT_PRICE_SCALE, false, 'Price Each must be 0 or more, with up to 2 decimals.', 'unitprice');

    /* qty <= 999,999 and price <= 999,999,999 minor units: the product cannot overflow a 64-bit integer. */
    $total = $qty * $price;
    if ($total > DT_MAX_TOTAL_MINOR) {
        throw new DtFail('The sale total is too large.', false, 'quantity');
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
        throw new DtFail('Select the account the money was received into.', false, 'receivedinaccountid');
    }
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('Note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }

    return [
        'customerid'  => $customerId,
        'date'        => $date,
        'reference'   => $reference === '' ? null : $reference,
        'note'        => $note === '' ? null : $note,
        'livestockid' => $livestockId,
        'qty'         => $qty,
        'price'       => $price,
        'total'       => $total,
        'paid'        => $paid,
        'accountid'   => $paid > 0 ? $accountId : 0,
    ];
}

/**
 * Create, update or remove the automatic receipt row of an invoice (see BF_RECEIPTS).
 * A missing table or column (SQLSTATE 42S02 / 42S22) is logged and skipped; any other database error is rethrown.
 *
 * @param PDO    $pdo        Connection.
 * @param int    $invoiceId  Invoice id.
 * @param int    $customerId Customer id.
 * @param int    $accountId  Account the money was received into.
 * @param int    $paidMinor  Paid amount in minor units (0 removes the row).
 * @param string $date       Receipt date (the sale date).
 *
 * @return void
 *
 * @throws PDOException On a database error other than a missing table or column.
 */
function dt_sync_receipt(PDO $pdo, int $invoiceId, int $customerId, int $accountId, int $paidMinor, string $date): void
{
    $s = BF_RECEIPTS;
    try {
        $count = (int)dt_q(
            $pdo,
            "SELECT COUNT(*) FROM `{$s['table']}` WHERE `{$s['invoiceid']}` = :p AND `{$s['note']}` = :m",
            ['p' => $invoiceId, 'm' => BF_RECEIPT_NOTE]
        )->fetchColumn();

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
                "UPDATE `{$s['table']}` SET `{$s['customerid']}` = :c, `{$s['accountid']}` = :a, `{$s['amount']}` = :amt, `{$s['date']}` = :d
                  WHERE `{$s['invoiceid']}` = :p AND `{$s['note']}` = :m",
                ['c' => $customerId, 'a' => $accountId, 'amt' => $amount, 'd' => $date, 'p' => $invoiceId, 'm' => BF_RECEIPT_NOTE]
            );

            return;
        }
        dt_q(
            $pdo,
            "INSERT INTO `{$s['table']}` (`{$s['customerid']}`, `{$s['invoiceid']}`, `{$s['accountid']}`, `{$s['amount']}`, `{$s['date']}`, `{$s['note']}`)
             VALUES (:c, :p, :a, :amt, :d, :m)",
            ['c' => $customerId, 'p' => $invoiceId, 'a' => $accountId, 'amt' => $amount, 'd' => $date, 'm' => BF_RECEIPT_NOTE]
        );
    } catch (PDOException $e) {
        if (in_array($e->getCode(), ['42S02', '42S22'], true)) {
            dt_log_error('[livestock receipt] skipped ' . $s['table'] . ': ' . dt_describe_throwable($e));

            return;
        }
        throw $e;
    }
}

/**
 * Write a sale activity row (call before commit). Without login the user is unknown: userid is NULL.
 *
 * @param PDO    $pdo    Connection.
 * @param string $action Add | Update | Delete.
 * @param string $text   Description.
 *
 * @return void
 */
function dt_log_sale(PDO $pdo, string $action, string $text): void
{
    dt_q(
        $pdo,
        'INSERT INTO activitylogs (userid, action, description, activitydate) VALUES (NULL, :a, :d, NOW())',
        ['a' => $action, 'd' => mb_substr($text, 0, 255)]
    );
}

/** Lock livestock rows FOR UPDATE in ascending id order. $firstLine maps id => first line number (for the field key). */
function dt_lock_livestock_set(PDO $pdo, array $ids, array $firstLine = []): array
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    sort($ids);
    $out = [];
    foreach ($ids as $lid) {
        try {
            $out[$lid] = dt_lock_livestock($pdo, $lid);
        } catch (DtFail $e) {
            $n = $firstLine[$lid] ?? 0;
            if ($n > 0) {
                throw new DtFail('Line ' . $n . ': the selected livestock item does not exist.', false, 'lines:' . $n . ':livestock');
            }
            throw $e;
        }
    }

    return $out;
}

/** Stock rule with the SUM per animal over the lines. Returns animals taken per livestock id. */
function dt_check_sale_stock(array $lines, array $available, array $animals): array
{
    $taken = [];
    foreach ($lines as $k => $l) {
        $lid  = (int)$l['livestockid'];
        $left = (int)$available[$lid] - ($taken[$lid] ?? 0);
        if ((int)$l['qty'] > $left) {
            throw new DtFail('Line ' . ($k + 1) . ': only ' . number_format(max(0, $left)) . ' of ' . $animals[$lid]['name'] . ' available.', false, 'lines:' . ($k + 1) . ':quantity');
        }
        $taken[$lid] = ($taken[$lid] ?? 0) + (int)$l['qty'];
    }

    return $taken;
}

/** Edit flags of an invoice: returns, refunds (minor units), first return/refund date, receipts entered on the Receipts page. */
function dt_invoice_flags(PDO $pdo, int $id): array
{
    $r  = BF_SALERETURNS;
    $f  = BF_SALEREFUNDS;
    $rc = BF_RECEIPTS;

    $returns = (int)dt_q($pdo, "SELECT COUNT(*) FROM `{$r['table']}` WHERE `{$r['invoiceid']}` = :id", ['id' => $id])->fetchColumn();
    $refund  = dt_q($pdo, "SELECT COUNT(*) AS n, COALESCE(SUM(`{$f['amount']}`), 0) AS total FROM `{$f['table']}` WHERE `{$f['invoiceid']}` = :id", ['id' => $id])->fetch();
    $first   = dt_q(
        $pdo,
        "SELECT MIN(x.d) FROM (SELECT `{$r['date']}` AS d FROM `{$r['table']}` WHERE `{$r['invoiceid']}` = :a
                                UNION ALL SELECT `{$f['date']}` AS d FROM `{$f['table']}` WHERE `{$f['invoiceid']}` = :b) x",
        ['a' => $id, 'b' => $id]
    )->fetchColumn();

    $manual = false;
    try {
        $manual = (int)dt_q(
            $pdo,
            "SELECT COUNT(*) FROM `{$rc['table']}` WHERE `{$rc['invoiceid']}` = :id AND (`{$rc['note']}` IS NULL OR `{$rc['note']}` <> :m)",
            ['id' => $id, 'm' => BF_RECEIPT_NOTE]
        )->fetchColumn() > 0;
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
            throw $e;
        }
        dt_log_error('[livestock invoice flags] skipped ' . $rc['table'] . ': ' . dt_describe_throwable($e));
    }

    return [
        'returns'   => $returns,
        'refunds'   => (int)$refund['n'],
        'refunded'  => dt_sum_to_minor((string)$refund['total']),
        'firstdate' => ($first === false || $first === null) ? null : (string)$first,
        'manual'    => $manual,
    ];
}

/* ---------- Quotation rules ---------- */

/**
 * Read and validate one posted quotation line (shape, livestock id, quantity, price, line total). Existence is checked later.
 *
 * @param mixed $l Decoded line.
 * @param int   $n Line number (1 based) for messages and field keys.
 *
 * @return array{livestockid:int,qty:int,price:int,total:int} Clean line (price and total in minor units, scale 2).
 *
 * @throws DtFail On invalid input.
 */
function dt_read_quotation_line(mixed $l, int $n): array
{
    if (!is_array($l)) {
        throw new DtFail('Line ' . $n . ' is not valid.', false, 'lines');
    }
    $livestockId = max(0, (int)($l['livestockid'] ?? 0));
    if ($livestockId <= 0) {
        throw new DtFail('Line ' . $n . ': select a livestock item.', false, 'lines:' . $n . ':livestock');
    }
    $rawQty = trim((string)($l['quantity'] ?? ''));
    if (!preg_match('/^\d{1,' . DT_QTY_INT_DIGITS . '}$/D', $rawQty) || (int)$rawQty <= 0) {
        throw new DtFail('Line ' . $n . ': quantity must be a whole number greater than 0.', false, 'lines:' . $n . ':quantity');
    }
    $qty   = (int)$rawQty;
    $price = dt_parse_decimal(
        trim((string)($l['priceeach'] ?? '')),
        DT_PRICE_INT_DIGITS,
        DT_PRICE_SCALE,
        false,
        'Line ' . $n . ': Price Each must be 0 or more, with up to 2 decimals.',
        'lines:' . $n . ':priceeach'
    );
    $total = $qty * $price;
    if ($total > DT_MAX_TOTAL_MINOR) {
        throw new DtFail('Line ' . $n . ': the line total is too large.', false, 'lines:' . $n . ':quantity');
    }

    return ['livestockid' => $livestockId, 'qty' => $qty, 'price' => $price, 'total' => $total];
}

/**
 * Read and validate the posted quotation fields and lines (used by quotationsave, before the transaction).
 *
 * @return array{customerid:int,date:string,validuntil:?string,reference:?string,status:string,note:?string,total:int,lines:list<array<string,int>>} Clean fields.
 *
 * @throws DtFail On invalid input.
 */
function dt_read_quotation_input(): array
{
    $rawCustomer = trim((string)($_POST['customerid'] ?? ''));
    $walkin      = strtolower($rawCustomer) === 'walkin';
    $customerId  = $walkin ? 0 : max(0, (int)$rawCustomer);
    $walkinName  = $walkin ? trim((string)($_POST['walkinname'] ?? '')) : '';
    $rawDate     = trim((string)($_POST['quotationdate'] ?? ''));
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
    $date       = dt_parse_date($rawDate, 'Quotation date must be a valid date.', 'quotationdate');
    $validUntil = null;
    if ($rawValid !== '') {
        $validUntil = dt_parse_date($rawValid, 'Valid until must be a valid date.', 'validuntil');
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
        $line    = dt_read_quotation_line($raw, $k + 1);
        $total  += $line['total'];
        $lines[] = $line;
        if ($total > DT_MAX_TOTAL_MINOR) {
            throw new DtFail('The quotation total is too large.', false, 'lines');
        }
    }

    return [
        'customerid' => $customerId,
        'walkin'     => $walkin,
        'date'       => $date,
        'validuntil' => $validUntil,
        'reference'  => $reference === '' ? null : $reference,
        'status'     => $status,
        'note'       => $finalNote,
        'total'      => $total,
        'lines'      => $lines,
    ];
}

/** Replaced by the Walk-in version above (not called, delete it when you want). */
function dt_read_quotation_input_prev(): array
{
    $customerId = max(0, (int)($_POST['customerid'] ?? 0));
    $rawDate    = trim((string)($_POST['quotationdate'] ?? ''));
    $rawValid   = trim((string)($_POST['validuntil'] ?? ''));
    $reference  = trim((string)($_POST['reference'] ?? ''));
    $status     = trim((string)($_POST['status'] ?? ''));
    $note       = trim((string)($_POST['note'] ?? ''));

    if ($customerId <= 0) {
        throw new DtFail('Customer is required.', false, 'customerid');
    }
    $date       = dt_parse_date($rawDate, 'Quotation date must be a valid date.', 'quotationdate');
    $validUntil = null;
    if ($rawValid !== '') {
        $validUntil = dt_parse_date($rawValid, 'Valid until must be a valid date.', 'validuntil');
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
        $line    = dt_read_quotation_line($raw, $k + 1);
        $total  += $line['total'];
        $lines[] = $line;
        if ($total > DT_MAX_TOTAL_MINOR) {
            throw new DtFail('The quotation total is too large.', false, 'lines');
        }
    }

    return [
        'customerid' => $customerId,
        'date'       => $date,
        'validuntil' => $validUntil,
        'reference'  => $reference === '' ? null : $reference,
        'status'     => $status,
        'note'       => $note === '' ? null : $note,
        'total'      => $total,
        'lines'      => $lines,
    ];
}

/**
 * Write a quotation activity row (call before commit). Without login the user is unknown: userid is NULL.
 *
 * @param PDO    $pdo    Connection.
 * @param string $action Add | Update | Delete.
 * @param string $text   Description.
 *
 * @return void
 */
function dt_log_quotation(PDO $pdo, string $action, string $text): void
{
    dt_q(
        $pdo,
        'INSERT INTO activitylogs (userid, action, description, activitydate) VALUES (NULL, :a, :d, NOW())',
        ['a' => $action, 'd' => mb_substr($text, 0, 255)]
    );
}

/**
 * Id of the Walk-in customer: the customers row named BF_WALKIN_NAME (case-insensitive), created once when missing.
 * Call it only inside a transaction. A named lock (GET_LOCK) makes two first sales at the same time create only one row.
 * The lock is released at the end of the request (after the commit), so the second request always sees the committed row.
 *
 * @param PDO $pdo Connection.
 *
 * @return int Customer id.
 *
 * @throws DtFail When the lock cannot be taken.
 */
function dt_walkin_customer_id(PDO $pdo): int
{
    $find = static function (bool $latest) use ($pdo): int {
        $id = dt_q(
            $pdo,
            'SELECT customerid FROM customers WHERE LOWER(name) = LOWER(:n) ORDER BY customerid ASC LIMIT 1' . ($latest ? ' FOR UPDATE' : ''),
            ['n' => BF_WALKIN_NAME]
        )->fetchColumn();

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
            dt_log_error('[livestock walkin] release lock failed: ' . dt_describe_throwable($e));
        }
    });

    $id = $find(true); // locking read: sees a row committed by another request after our snapshot started
    if ($id === 0) {
        dt_q($pdo, 'INSERT INTO customers (name, companycontact, address) VALUES (:n, NULL, NULL)', ['n' => BF_WALKIN_NAME]);
        $id = (int)$pdo->lastInsertId();
    }

    return $id;
}

/**
 * Note of a sale or quotation: "Walk-in: NAME - note" (the prefix only for a walk-in with a name).
 *
 * @param bool   $walkin     True for a walk-in customer.
 * @param string $walkinName Optional walk-in name (already trimmed).
 * @param string $note       Note typed by the user (already trimmed).
 *
 * @return string|null Final note, or null when empty.
 *
 * @throws DtFail When the final note is longer than DT_MAX_NOTE (field "note").
 */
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

/**
 * Customers for the sale and quotation modals (every customer except the Walk-in row, which the modals list once on top).
 *
 * @param PDO $pdo Connection.
 *
 * @return list<array{customerid:int,name:string}> Customers ordered by name.
 */
function dt_lookup_customers(PDO $pdo): array
{
    $out = [];
    foreach (dt_q($pdo, 'SELECT customerid, name FROM customers WHERE LOWER(name) <> LOWER(:w) ORDER BY name ASC', ['w' => BF_WALKIN_NAME])->fetchAll() as $row) {
        $out[] = ['customerid' => (int)$row['customerid'], 'name' => (string)$row['name']];
    }

    return $out;
}

/**
 * Livestock for the sale and quotation modals (decimal values stay text, no float).
 *
 * @param PDO  $pdo      Connection.
 * @param bool $withCost True to include costeach (sale only).
 *
 * @return list<array<string,mixed>> Livestock ordered by name.
 */
function dt_lookup_livestock(PDO $pdo, bool $withCost): array
{
    $l   = BF_LIVESTOCK;
    $out = [];
    foreach (dt_q(
        $pdo,
        "SELECT `{$l['id']}` AS livestockid, `{$l['name']}` AS name, `{$l['type']}` AS type, `{$l['stock']}` AS currentstock,
                `{$l['cost']}` AS costeach, `{$l['price']}` AS priceeach, `{$l['stage']}` AS stage
           FROM `{$l['table']}` ORDER BY `{$l['name']}` ASC"
    )->fetchAll() as $row) {
        $item = [
            'livestockid'  => (int)$row['livestockid'],
            'name'         => (string)$row['name'],
            'type'         => (string)$row['type'],
            'currentstock' => (int)$row['currentstock'],
            'priceeach' => (string)$row['priceeach'],
            'stage'        => (string)$row['stage'],
        ];
        if ($withCost) {
            $item['costeach'] = (string)$row['costeach'];
        }
        $out[] = $item;
    }

    return $out;
}

/* ---------- Invoice, return and refund rules ---------- */

/**
 * SQL of one invoice row with its customer and the totals computed in SQL (returns, refunds, animals sold, animals returned).
 * Shared by saleslist, saleget and refundlookups so every screen shows the same numbers.
 *
 * @param string $tail SQL appended after the joins (WHERE and ORDER BY), fixed text, never user input.
 *
 * @return string SQL with the named placeholder of the tail.
 */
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
                   i.`{$v['total']}` AS totalamount, i.`{$v['paid']}` AS paidamount,
                   i.discountamount AS discountamount, i.vatrate AS vatrate, i.vatamount AS vatamount, COALESCE((SELECT SUM(du.amount) FROM customerdepositusages du WHERE du.invoiceid = i.invoiceid), 0) AS depositamount,
                   COALESCE((SELECT SUM(r.`{$r['total']}`) FROM `{$r['table']}` r WHERE r.`{$r['invoiceid']}` = i.`{$v['id']}`), 0) AS returnedamount,
                   COALESCE((SELECT SUM(f.`{$f['amount']}`) FROM `{$f['table']}` f WHERE f.`{$f['invoiceid']}` = i.`{$v['id']}`), 0) AS refundedamount,
                   COALESCE((SELECT SUM(x.`{$it['quantity']}`) FROM `{$it['table']}` x WHERE x.`{$it['invoiceid']}` = i.`{$v['id']}` AND x.`{$it['itemtype']}` = 'Livestock'), 0) AS soldqty,
                   COALESCE((SELECT SUM(q.`{$ri['quantity']}`) FROM `{$ri['table']}` q INNER JOIN `{$r['table']}` r2 ON r2.`{$r['id']}` = q.`{$ri['returnid']}` WHERE r2.`{$r['invoiceid']}` = i.`{$v['id']}`), 0) AS returnedqty
              FROM `{$v['table']}` i
        LEFT JOIN customers c ON c.customerid = i.`{$v['customerid']}` " . $tail;
}

/**
 * Turn an invoice row of dt_sale_sql() into the payload used by the sales list, the invoice, the return and the refund modals.
 * All arithmetic is done in integer minor units: net total = total - returns; balance = net - (paid - refunded), never below 0.
 *
 * @param array<string,mixed> $r Row of dt_sale_sql().
 *
 * @return array<string,mixed> Invoice payload (money as decimal text).
 */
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

    $net     = $total - $returned;
    $netPaid = $paid - $refunded + dt_sum_to_minor((string)($r['depositamount'] ?? '0'));
    $balance = $net - $netPaid;
    $due     = max(0, $balance);
    $credit  = max(0, -$balance);
    $status  = $due <= 0 ? 'Paid' : ($netPaid > 0 ? 'Partial' : 'Unpaid');

    return [
        'invoiceid'      => (int)$r['invoiceid'],
        'customerid'     => (int)$r['customerid'],
        'customername'   => (string)$r['customername'],
        'primarycontact' => (string)($r['primarycontact'] ?? ''),
        'address'        => (string)($r['address'] ?? ''),
        'invoicedate'    => (string)$r['invoicedate'],
        'reference'      => (string)($r['reference'] ?? ''),
        'note'           => (string)($r['note'] ?? ''),
        'total'          => dt_signed_decimal($total),
        'returned'       => dt_signed_decimal($returned),
        'subtotal'       => dt_signed_decimal($total - dt_sum_to_minor((string)($r['vatamount'] ?? '0')) + dt_sum_to_minor((string)($r['discountamount'] ?? '0'))),
        'discount'       => dt_signed_decimal(dt_sum_to_minor((string)($r['discountamount'] ?? '0'))),
        'vatrate'        => dt_signed_decimal(dt_sum_to_minor((string)($r['vatrate'] ?? '0'))),
        'vat'            => dt_signed_decimal(dt_sum_to_minor((string)($r['vatamount'] ?? '0'))),
        'net'            => dt_signed_decimal($net),
        'paid'           => dt_signed_decimal($paid),
        'refunded'       => dt_signed_decimal($refunded),
        'balance'        => dt_minor_to_decimal($due, 2),
        'credit'         => dt_minor_to_decimal($credit, 2),
        'status'         => $status,
        'returnable'     => max(0, (int)$r['soldqty'] - (int)$r['returnedqty']),
        'refundable'     => dt_minor_to_decimal(max(0, $paid - $refunded), 2),
    ];
}

/**
 * Load and lock (FOR UPDATE) an invoice row, with the customer name. Call inside a transaction.
 *
 * @param PDO    $pdo   Connection.
 * @param int    $id    Invoice id.
 * @param string $field Field key returned to the browser when the invoice is not found (empty for none).
 *
 * @return array<string,mixed> Row (invoiceid, customerid, invoicedate, totalamount, paidamount, customername).
 *
 * @throws DtFail When not found.
 */
function dt_lock_invoice(PDO $pdo, int $id, string $field = ''): array
{
    $v   = BF_INVOICES;
    $row = dt_q(
        $pdo,
        "SELECT `{$v['id']}` AS invoiceid, `{$v['customerid']}` AS customerid, `{$v['date']}` AS invoicedate,
                `{$v['total']}` AS totalamount, `{$v['paid']}` AS paidamount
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

/**
 * Read and validate the posted return fields and lines (used by returnsave, before the transaction).
 * The posted lines are the rows of the modal in order (quantity 0 means "not returned"); "Line N" is the row number.
 * Prices and totals are never read from the browser: they come from the invoice lines on the server.
 *
 * @return array{invoiceid:int,date:string,note:?string,lines:list<array{n:int,itemid:int,qty:int}>} Clean fields.
 *
 * @throws DtFail On invalid input.
 */
function dt_read_return_input(): array
{
    $invoiceId = max(0, (int)($_POST['invoiceid'] ?? 0));
    $rawDate   = trim((string)($_POST['returndate'] ?? ''));
    $note      = trim((string)($_POST['note'] ?? ''));

    if ($invoiceId <= 0) {
        throw new DtFail('Invoice is required.', false, 'invoiceid');
    }
    $date = dt_parse_date($rawDate, 'Return date must be a valid date.', 'returndate');
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('Note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }

    $decoded = json_decode((string)($_POST['lines'] ?? ''), true);
    if (!is_array($decoded) || $decoded === []) {
        throw new DtFail('Add at least one line.', false, 'lines');
    }
    if (count($decoded) > DT_MAX_LINES) {
        throw new DtFail('A return can have at most ' . DT_MAX_LINES . ' lines.', false, 'lines');
    }

    $lines = [];
    $seen  = [];
    $any   = false;
    foreach (array_values($decoded) as $k => $raw) {
        $n = $k + 1;
        if (!is_array($raw)) {
            throw new DtFail('Line ' . $n . ' is not valid.', false, 'lines');
        }
        $itemId = max(0, (int)($raw['invoiceitemid'] ?? 0));
        if ($itemId <= 0 || isset($seen[$itemId])) {
            throw new DtFail('Line ' . $n . ' is not valid.', false, 'lines');
        }
        $seen[$itemId] = true;
        $rawQty        = trim((string)($raw['quantity'] ?? ''));
        if (!preg_match('/^\d{1,' . DT_QTY_INT_DIGITS . '}$/D', $rawQty)) {
            throw new DtFail('Line ' . $n . ': quantity must be a whole number, 0 or more.', false, 'lines:' . $n . ':quantity');
        }
        $qty = (int)$rawQty;
        if ($qty > 0) {
            $any = true;
        }
        $lines[] = ['n' => $n, 'itemid' => $itemId, 'qty' => $qty];
    }
    if (!$any) {
        throw new DtFail('Enter a quantity to return on at least one line.', false, 'lines');
    }

    return ['invoiceid' => $invoiceId, 'date' => $date, 'note' => $note === '' ? null : $note, 'lines' => $lines];
}

/**
 * Read and validate the posted refund fields (used by refundsave, before the transaction).
 *
 * @return array{invoiceid:int,date:string,returnid:int,amount:int,accountid:int,note:?string} Clean fields (amount in minor units).
 *
 * @throws DtFail On invalid input.
 */
function dt_read_refund_input(): array
{
    $invoiceId = max(0, (int)($_POST['invoiceid'] ?? 0));
    $rawDate   = trim((string)($_POST['refunddate'] ?? ''));
    $returnId  = max(0, (int)($_POST['returnid'] ?? 0));
    $rawAmount = trim((string)($_POST['amount'] ?? ''));
    $accountId = max(0, (int)($_POST['accountid'] ?? 0));
    $note      = trim((string)($_POST['note'] ?? ''));

    if ($invoiceId <= 0) {
        throw new DtFail('Invoice is required.', false, 'invoiceid');
    }
    $date   = dt_parse_date($rawDate, 'Refund date must be a valid date.', 'refunddate');
    $amount = dt_parse_decimal($rawAmount, DT_TOTAL_INT_DIGITS, 2, true, 'Amount must be greater than 0, with up to 2 decimals.', 'amount');
    if ($accountId <= 0) {
        throw new DtFail('Select the account the refund is paid from.', false, 'accountid');
    }
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('Note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }

    return ['invoiceid' => $invoiceId, 'date' => $date, 'returnid' => $returnId, 'amount' => $amount, 'accountid' => $accountId, 'note' => $note === '' ? null : $note];
}

/**
 * Write a sale return activity row (call before commit). Without login the user is unknown: userid is NULL.
 *
 * @param PDO    $pdo    Connection.
 * @param string $action Add | Update | Delete.
 * @param string $text   Description.
 *
 * @return void
 */
function dt_log_salereturn(PDO $pdo, string $action, string $text): void
{
    dt_q(
        $pdo,
        'INSERT INTO activitylogs (userid, action, description, activitydate) VALUES (NULL, :a, :d, NOW())',
        ['a' => $action, 'd' => mb_substr($text, 0, 255)]
    );
}

/**
 * Write a sale refund activity row (call before commit). Without login the user is unknown: userid is NULL.
 *
 * @param PDO    $pdo    Connection.
 * @param string $action Add | Update | Delete.
 * @param string $text   Description.
 *
 * @return void
 */
function dt_log_salerefund(PDO $pdo, string $action, string $text): void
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
 * List all livestock ordered by name.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 */
function dt_act_list(PDO $pdo): array
{
    $s    = BF_LIVESTOCK;
    $rows = dt_q(
        $pdo,
        "SELECT `{$s['id']}` AS livestockid, `{$s['name']}` AS name, `{$s['type']}` AS type, `{$s['stock']}` AS currentstock,
                `{$s['cost']}` AS costeach, `{$s['price']}` AS priceeach, `{$s['stage']}` AS stage
           FROM `{$s['table']}` ORDER BY `{$s['name']}` ASC"
    )->fetchAll();

    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'livestockid'  => (int)$r['livestockid'],
            'name'         => (string)($r['name'] ?? ''),
            'type'         => (string)($r['type'] ?? ''),
            'currentstock' => (int)($r['currentstock'] ?? 0),
            'costeach'     => dt_signed_decimal(dt_sum_to_minor((string)($r['costeach'] ?? '0'))),
            'priceeach'    => dt_signed_decimal(dt_sum_to_minor((string)($r['priceeach'] ?? '0'))),
            'stage'        => (string)($r['stage'] ?? ''),
        ];
    }

    return ['success' => true, 'data' => $out];
}

function dt_act_list_old1(PDO $pdo): array
{
    $s    = BF_LIVESTOCK;
    $rows = dt_q(
        $pdo,
        "SELECT `{$s['id']}` AS livestockid, `{$s['name']}` AS name, `{$s['type']}` AS type, `{$s['stock']}` AS currentstock,
                `{$s['cost']}` AS costeach, `{$s['price']}` AS priceeach, `{$s['stage']}` AS stage
           FROM `{$s['table']}` ORDER BY `{$s['name']}` ASC"
    )->fetchAll();

    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'livestockid'  => (int)$r['livestockid'],
            'name'         => (string)($r['name'] ?? ''),
            'type'         => (string)($r['type'] ?? ''),
            'currentstock' => (int)($r['currentstock'] ?? 0),
            'costeach'     => round((float)($r['costeach'] ?? 0), 2),
            'priceeach' => round((float)($r['priceeach'] ?? 0), 2),
            'stage'        => (string)($r['stage'] ?? ''),
        ];
    }

    return ['success' => true, 'data' => $out];
}

/** Old version, never called (delete it when you want). */
function dt_act_list_OLD(PDO $pdo): array
{
    $s    = BF_LIVESTOCK;
    $rows = dt_q(
        $pdo,
        "SELECT `{$s['id']}` AS livestockid, `{$s['name']}` AS name, `{$s['type']}` AS type, `{$s['stock']}` AS currentstock,
                `{$s['cost']}` AS unitcost, `{$s['price']}` AS salesprice, `{$s['stage']}` AS stage
           FROM `{$s['table']}` ORDER BY `{$s['name']}` ASC"
    )->fetchAll();

    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'livestockid'  => (int)$r['livestockid'],
            'name'         => (string)($r['name'] ?? ''),
            'type'         => (string)($r['type'] ?? ''),
            'currentstock' => (int)($r['currentstock'] ?? 0),
            'unitcost'     => round((float)($r['unitcost'] ?? 0), 2),
            'salesprice'   => round((float)($r['salesprice'] ?? 0), 2),
            'stage'        => (string)($r['stage'] ?? ''),
        ];
    }

    return ['success' => true, 'data' => $out];
}

/**
 * Add (id = 0) or edit a livestock item (one transaction).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On invalid input, a duplicate name or a missing row.
 */
function dt_act_save(PDO $pdo): array
{
    $d = dt_add_opening_accounts(dt_read_livestock_input());
    $s = BF_LIVESTOCK;

    return dt_transaction(static function (PDO $pdo) use ($d, $s): array {
        if ($d['id'] > 0) {
            dt_lock_livestock($pdo, $d['id']);
            dt_assert_unique_name($pdo, $d['name'], $d['type'], $d['stage'], $d['id']);
            $d['type']  = dt_assert_lookup_exists($pdo, BF_LIVESTOCKTYPES, $d['type'], 'type', 'Select a valid type.');
            $d['stage'] = dt_assert_lookup_exists($pdo, BF_LIVESTOCKSTAGES, $d['stage'], 'stage', 'Select a valid stage.');
            dt_q(
                $pdo,
                "UPDATE `{$s['table']}` SET `{$s['name']}` = :n, `{$s['type']}` = :t, `{$s['stock']}` = :q, `{$s['cost']}` = :c, `{$s['price']}` = :p, `{$s['stage']}` = :st WHERE `{$s['id']}` = :id",
                ['n' => $d['name'], 't' => $d['type'], 'q' => $d['stock'], 'c' => $d['cost'], 'p' => $d['price'], 'st' => $d['stage'], 'id' => $d['id']]
            );
            dt_sync_opening_journal($pdo, $d, $d['id'], true);
            dt_log_livestock($pdo, 'Update', 'Livestock updated: ' . $d['name']);

            return ['success' => true, 'message' => 'Livestock updated successfully.'];
        }

        /* the same name is allowed: only the same name + type + stage is blocked (dt_assert_unique_name below) */
        dt_assert_unique_name($pdo, $d['name'], $d['type'], $d['stage'], 0);
        $d['type']  = dt_assert_lookup_exists($pdo, BF_LIVESTOCKTYPES, $d['type'], 'type', 'Select a valid type.');
        $d['stage'] = dt_assert_lookup_exists($pdo, BF_LIVESTOCKSTAGES, $d['stage'], 'stage', 'Select a valid stage.');
        dt_q(
            $pdo,
            "INSERT INTO `{$s['table']}` (`{$s['name']}`, `{$s['type']}`, `{$s['stock']}`, `{$s['cost']}`, `{$s['price']}`, `{$s['stage']}`) VALUES (:n, :t, :q, :c, :p, :st)",
            ['n' => $d['name'], 't' => $d['type'], 'q' => $d['stock'], 'c' => $d['cost'], 'p' => $d['price'], 'st' => $d['stage']]
        );
        dt_sync_opening_journal($pdo, $d, (int)$pdo->lastInsertId(), false);
        dt_log_livestock($pdo, 'Add', 'Livestock added: ' . $d['name']);

        return ['success' => true, 'message' => 'Livestock added successfully.'];
    });
}

/** Old version, never called. */
function dt_act_save_old2(PDO $pdo): array
{
    $d = dt_read_livestock_input();
    $s = BF_LIVESTOCK;

    return dt_transaction(static function (PDO $pdo) use ($d, $s): array {
        if ($d['id'] > 0) {
            dt_lock_livestock($pdo, $d['id']);
            dt_assert_unique_name($pdo, $d['name'], $d['id']);
            $d['type']   = dt_assert_lookup_exists($pdo, BF_LIVESTOCKTYPES, $d['type'], 'type', 'Select a valid type.');
            $d['stage'] = dt_assert_lookup_exists($pdo, BF_LIVESTOCKSTAGES, $d['stage'], 'stage', 'Select a valid stage.');
            dt_q(
                $pdo,
                "UPDATE `{$s['table']}` SET `{$s['name']}` = :n, `{$s['type']}` = :t, `{$s['stock']}` = :q, `{$s['cost']}` = :c, `{$s['price']}` = :p, `{$s['stage']}` = :st WHERE `{$s['id']}` = :id",
                ['n' => $d['name'], 't' => $d['type'], 'q' => $d['stock'], 'c' => $d['cost'], 'p' => $d['price'], 'st' => $d['stage'], 'id' => $d['id']]
            );
            dt_log_livestock($pdo, 'Update', 'Livestock updated: ' . $d['name']);

            return ['success' => true, 'message' => 'Livestock updated successfully.'];
        }

        dt_assert_unique_name($pdo, $d['name'], 0);
        $d['type']   = dt_assert_lookup_exists($pdo, BF_LIVESTOCKTYPES, $d['type'], 'type', 'Select a valid type.');
        $d['stage'] = dt_assert_lookup_exists($pdo, BF_LIVESTOCKSTAGES, $d['stage'], 'stage', 'Select a valid stage.');
        dt_q(
            $pdo,
            "INSERT INTO `{$s['table']}` (`{$s['name']}`, `{$s['type']}`, `{$s['stock']}`, `{$s['cost']}`, `{$s['price']}`, `{$s['stage']}`) VALUES (:n, :t, :q, :c, :p, :st)",
            ['n' => $d['name'], 't' => $d['type'], 'q' => $d['stock'], 'c' => $d['cost'], 'p' => $d['price'], 'st' => $d['stage']]
        );
        dt_log_livestock($pdo, 'Add', 'Livestock added: ' . $d['name']);

        return ['success' => true, 'message' => 'Livestock added successfully.'];
    });
}

function dt_act_save_old(PDO $pdo): array
{
    $d = dt_read_livestock_input();
    $s = BF_LIVESTOCK;

    return dt_transaction(static function (PDO $pdo) use ($d, $s): array {
        if ($d['id'] > 0) {
            dt_lock_livestock($pdo, $d['id']);
            dt_assert_unique_name($pdo, $d['name'], $d['id']);
            dt_q(
                $pdo,
                "UPDATE `{$s['table']}` SET `{$s['name']}` = :n, `{$s['type']}` = :t, `{$s['stock']}` = :q, `{$s['cost']}` = :c, `{$s['price']}` = :p, `{$s['stage']}` = :st WHERE `{$s['id']}` = :id",
                ['n' => $d['name'], 't' => $d['type'], 'q' => $d['stock'], 'c' => $d['cost'], 'p' => $d['price'], 'st' => $d['stage'], 'id' => $d['id']]
            );
            dt_log_livestock($pdo, 'Update', 'Livestock updated: ' . $d['name']);

            return ['success' => true, 'message' => 'Livestock updated successfully.'];
        }

        dt_assert_unique_name($pdo, $d['name'], 0);
        dt_q(
            $pdo,
            "INSERT INTO `{$s['table']}` (`{$s['name']}`, `{$s['type']}`, `{$s['stock']}`, `{$s['cost']}`, `{$s['price']}`, `{$s['stage']}`) VALUES (:n, :t, :q, :c, :p, :st)",
            ['n' => $d['name'], 't' => $d['type'], 'q' => $d['stock'], 'c' => $d['cost'], 'p' => $d['price'], 'st' => $d['stage']]
        );
        dt_log_livestock($pdo, 'Add', 'Livestock added: ' . $d['name']);

        return ['success' => true, 'message' => 'Livestock added successfully.'];
    });
}

/**
 * Delete a livestock item unless other records use it or its stock is not zero (one transaction).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When not found, still used or the stock is not zero (blocked).
 */
function dt_act_delete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['livestockid'] ?? 0));
    $s  = BF_LIVESTOCK;

    return dt_transaction(static function (PDO $pdo) use ($id, $s): array {
        $row = dt_lock_livestock($pdo, $id);

        $used = dt_count_references($pdo, $id);
        if ($used) {
            throw new DtFail('Cannot delete "' . $row['name'] . '": the livestock item has ' . implode(', ', $used) . '.', true);
        }
        if ((int)$row['stock'] > 0) {
            throw new DtFail('Cannot delete: current stock is not zero.', true);
        }

        dt_q($pdo, "DELETE FROM `{$s['table']}` WHERE `{$s['id']}` = :id", ['id' => $id]);
        dt_journal_delete($pdo, DT_JOURNAL_OPENING, $id);
        dt_log_livestock($pdo, 'Delete', 'Livestock deleted: ' . $row['name']);

        return ['success' => true, 'message' => 'Livestock deleted successfully.'];
    });
}

/**
 * Options for the purchase modal: suppliers, livestock (with current stock) and the Assets sub-accounts that can pay (with their balance).
 * The suppliers table has no status column, so every supplier is listed.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 */
function dt_act_purchaselookups(PDO $pdo): array
{
    $l = BF_LIVESTOCK;

    $suppliers = [];
    foreach (dt_q($pdo, 'SELECT supplierid, name FROM suppliers WHERE LOWER(name) <> LOWER(:n) ORDER BY name ASC', ['n' => BF_NO_SUPPLIER_NAME])->fetchAll() as $row) {
        $suppliers[] = ['supplierid' => (int)$row['supplierid'], 'name' => (string)$row['name']];
    }

    $livestock = [];
    foreach (dt_q(
        $pdo,
        "SELECT `{$l['id']}` AS livestockid, `{$l['name']}` AS name, `{$l['type']}` AS type, `{$l['stock']}` AS currentstock,
                `{$l['cost']}` AS costeach, `{$l['price']}` AS priceeach, `{$l['stage']}` AS stage
           FROM `{$l['table']}` ORDER BY `{$l['name']}` ASC"
    )->fetchAll() as $row) {
        $livestock[] = [
            'livestockid'  => (int)$row['livestockid'],
            'name'         => (string)$row['name'],
            'type'         => (string)$row['type'],
            'currentstock' => (int)$row['currentstock'],
            'stage'        => (string)$row['stage'],
            'costeach'     => dt_signed_decimal(dt_sum_to_minor((string)$row['costeach'])),
            'priceeach'    => dt_signed_decimal(dt_sum_to_minor((string)$row['priceeach'])),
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

    return ['success' => true, 'data' => [
        'suppliers' => $suppliers,
        'livestock' => $livestock,
        'accounts'  => $accounts,
        'types'     => dt_lookup_types($pdo),
        'stages'    => dt_lookup_stages($pdo),
    ]];
}

function dt_act_purchaselookups_old1(PDO $pdo): array
{
    $l = BF_LIVESTOCK;

    $suppliers = [];
    foreach (dt_q($pdo, 'SELECT supplierid, name FROM suppliers WHERE LOWER(name) <> LOWER(:n) ORDER BY name ASC', ['n' => BF_NO_SUPPLIER_NAME])->fetchAll() as $row) {
        $suppliers[] = ['supplierid' => (int)$row['supplierid'], 'name' => (string)$row['name']];
    }

    $livestock = [];
    foreach (dt_q($pdo, "SELECT `{$l['id']}` AS livestockid, `{$l['name']}` AS name, `{$l['type']}` AS type, `{$l['stock']}` AS currentstock FROM `{$l['table']}` ORDER BY `{$l['name']}` ASC")->fetchAll() as $row) {
        $livestock[] = [
            'livestockid'  => (int)$row['livestockid'],
            'name'         => (string)$row['name'],
            'type'         => (string)$row['type'],
            'currentstock' => (int)$row['currentstock'],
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

    return ['success' => true, 'data' => [
        'suppliers' => $suppliers,
        'livestock' => $livestock,
        'accounts'  => $accounts,
        'types'     => dt_lookup_types($pdo),
        'stages'    => dt_lookup_stages($pdo),
    ]];
}

function dt_act_purchaselookups_v1(PDO $pdo): array
{
    $l = BF_LIVESTOCK;

    $suppliers = [];
    foreach (dt_q($pdo, 'SELECT supplierid, name FROM suppliers WHERE LOWER(name) <> LOWER(:n) ORDER BY name ASC', ['n' => BF_NO_SUPPLIER_NAME])->fetchAll() as $row) {
        $suppliers[] = ['supplierid' => (int)$row['supplierid'], 'name' => (string)$row['name']];
    }

    $livestock = [];
    foreach (dt_q($pdo, "SELECT `{$l['id']}` AS livestockid, `{$l['name']}` AS name, `{$l['type']}` AS type, `{$l['stock']}` AS currentstock FROM `{$l['table']}` ORDER BY `{$l['name']}` ASC")->fetchAll() as $row) {
        $livestock[] = [
            'livestockid'  => (int)$row['livestockid'],
            'name'         => (string)$row['name'],
            'type'         => (string)$row['type'],
            'currentstock' => (int)$row['currentstock'],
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

    return ['success' => true, 'data' => ['suppliers' => $suppliers, 'livestock' => $livestock, 'accounts' => $accounts]];
}

/** Old version that also listed the None row, no longer called (delete it when you want). */
function dt_act_purchaselookups_old(PDO $pdo): array
{
    $l = BF_LIVESTOCK;

    $suppliers = [];
    foreach (dt_q($pdo, 'SELECT supplierid, name FROM suppliers ORDER BY name ASC')->fetchAll() as $row) {
        $suppliers[] = ['supplierid' => (int)$row['supplierid'], 'name' => (string)$row['name']];
    }

    $livestock = [];
    foreach (dt_q($pdo, "SELECT `{$l['id']}` AS livestockid, `{$l['name']}` AS name, `{$l['type']}` AS type, `{$l['stock']}` AS currentstock FROM `{$l['table']}` ORDER BY `{$l['name']}` ASC")->fetchAll() as $row) {
        $livestock[] = [
            'livestockid'  => (int)$row['livestockid'],
            'name'         => (string)$row['name'],
            'type'         => (string)$row['type'],
            'currentstock' => (int)$row['currentstock'],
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

    return ['success' => true, 'data' => ['suppliers' => $suppliers, 'livestock' => $livestock, 'accounts' => $accounts]];
}

/**
 * Calculation for the Purchase form (read only): Cost Each, Purchase Cost, Paid and Balance due come from the server.
 * Same rules as dt_read_purchase_input(). No writes, no locks, no activity log.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload (decimal text: costeach, purchasecost, paid, balance).
 *
 * @throws DtFail On invalid input (field "quantity", "purchasecost" or "paidamount").
 */
function dt_act_purchasecalc(PDO $pdo): array
{
    $rawPaid  = trim((string)($_POST['paidamount'] ?? ''));
    $complete = (string)($_POST['complete'] ?? '') === '1';

    $lines = dt_read_purchase_lines(true);
    $total = 0;
    $each  = [];
    foreach ($lines as $l) {
        $total += $l['linetotal'];
        $each[] = dt_minor_to_decimal($l['linetotal'], 2);
    }

    $paid = dt_parse_decimal($rawPaid === '' ? '0' : $rawPaid, DT_TOTAL_INT_DIGITS, 2, false, 'Paid amount must be 0 or more, with up to 2 decimals.', 'paidamount');
    if ($complete && $paid > $total) {
        throw new DtFail('Paid amount cannot be more than the purchase total.', false, 'paidamount');
    }

    return ['success' => true, 'data' => [
        'lines'   => $each,
        'total'   => dt_minor_to_decimal($total, 2),
        'paid'    => dt_minor_to_decimal($paid, 2),
        'balance' => dt_minor_to_decimal(max(0, $total - $paid), 2),
    ]];
}

/** Old version (typed Purchase Cost), never called. */
function dt_act_purchasecalc_oldpc(PDO $pdo): array
{
    $rawPaid  = trim((string)($_POST['paidamount'] ?? ''));
    $complete = (string)($_POST['complete'] ?? '') === '1';

    $lines = dt_read_purchase_lines(true);
    $total = 0;
    $each  = [];
    foreach ($lines as $l) {
        $total += $l['linetotal'];
        $each[] = dt_minor_to_decimal($l['costeach'], 2);
    }

    $paid = dt_parse_decimal($rawPaid === '' ? '0' : $rawPaid, DT_TOTAL_INT_DIGITS, 2, false, 'Paid amount must be 0 or more, with up to 2 decimals.', 'paidamount');
    if ($complete && $paid > $total) {
        throw new DtFail('Paid amount cannot be more than the purchase total.', false, 'paidamount');
    }

    return ['success' => true, 'data' => [
        'lines'        => $each,
        'linetotal' => dt_minor_to_decimal($total, 2),
        'paid'         => dt_minor_to_decimal($paid, 2),
        'balance'      => dt_minor_to_decimal(max(0, $total - $paid), 2),
    ]];
}

/** Old one-line version, never called (delete it when you want). */
function dt_act_purchasecalc_v1(PDO $pdo): array
{
    $rawQty  = trim((string)($_POST['quantity'] ?? ''));
    $rawCost = trim((string)($_POST['linetotal'] ?? ''));
    $rawPaid = trim((string)($_POST['paidamount'] ?? ''));

    if (!preg_match('/^\d{1,' . DT_QTY_INT_DIGITS . '}$/D', $rawQty) || (int)$rawQty <= 0) {
        throw new DtFail('Quantity must be a whole number greater than 0.', false, 'quantity');
    }
    $qty  = (int)$rawQty;
    $cost = dt_parse_decimal($rawCost, DT_TOTAL_INT_DIGITS, 2, false, 'Purchase cost must be 0 or more, with up to 2 decimals.', 'purchasecost');
    $each = dt_cost_each($cost, $qty);
    if ($each > DT_MAX_PRICE_MINOR) {
        throw new DtFail('Cost each is too large (maximum ' . DT_MAX_MONEY . '). Check the purchase cost and the quantity.', false, 'purchasecost');
    }
    $paid = dt_parse_decimal($rawPaid === '' ? '0' : $rawPaid, DT_TOTAL_INT_DIGITS, 2, false, 'Paid amount must be 0 or more, with up to 2 decimals.', 'paidamount');
    if ($paid > $cost) {
        throw new DtFail('Paid amount cannot be more than the purchase total.', false, 'paidamount');
    }

    return ['success' => true, 'data' => [
        'costeach'     => dt_minor_to_decimal($each, 2),
        'linetotal' => dt_minor_to_decimal($cost, 2),
        'paid'         => dt_minor_to_decimal($paid, 2),
        'balance'      => dt_minor_to_decimal(max(0, $cost - $paid), 2),
    ]];
}

/**
 * Create a livestock purchase: header, one line, stock and payment (one transaction).
 * Same rows as a purchase saved in pages/purchases.php, so it can be edited or deleted there.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On invalid input or a broken rule.
 */
function dt_act_purchasesave(PDO $pdo): array
{
    $d = dt_add_purchase_accounts(dt_read_purchase_input()); // NEW: payable + debit account per line

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        $p = BF_PURCHASES;
        $i = BF_PURCHASEITEMS;
        $s = BF_LIVESTOCK;

        if ($d['nosupplier']) {
            $d['supplierid'] = dt_none_supplier_id($pdo);
        }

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

        $payableId = dt_purchase_check_accounts($pdo, $d); // NEW: server validation of the double entry accounts

        /* a. Lock all livestock rows in ascending id order. */
        $first = [];
        foreach ($d['lines'] as $k => $l) {
            $first[$l['livestockid']] ??= $k + 1;
        }
        $animals = dt_lock_livestock_set($pdo, array_keys($first), $first);

        /* b. Stock limit: SUM per animal over the lines. */
        $added = [];
        foreach ($d['lines'] as $k => $l) {
            $lid         = $l['livestockid'];
            $added[$lid] = ($added[$lid] ?? 0) + $l['qty'];
            if ((int)$animals[$lid]['stock'] + $added[$lid] > DT_MAX_STOCK) {
                throw new DtFail('Cannot purchase: ' . $animals[$lid]['name'] . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', false, 'lines:' . ($k + 1) . ':quantity');
            }
        }

        /* c. Balance rule. */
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

        /* d. Purchase header (with the payable account) and one line per posted line (with its debit account). */
        dt_q(
            $pdo,
            "INSERT INTO `{$p['table']}` (`{$p['supplierid']}`, `{$p['date']}`, `{$p['reference']}`, `{$p['total']}`, `{$p['paid']}`, `{$p['account']}`, `payableaccountid`, `{$p['note']}`)
             VALUES (:sup, :dt, :ref, :tot, :pd, :acc, :pay, :nt)",
            [
                'sup' => $d['supplierid'],
                'dt'  => $d['date'],
                'ref' => $d['reference'],
                'tot' => dt_minor_to_decimal($d['total'], 2),
                'pd'  => dt_minor_to_decimal($d['paid'], 2),
                'acc' => $d['paid'] > 0 ? $d['accountid'] : null,
                'pay' => $payableId > 0 ? $payableId : null,
                'nt'  => $d['note'],
            ]
        );
        $purchaseId = (int)$pdo->lastInsertId();

        $ins = $pdo->prepare(
            "INSERT INTO `{$i['table']}` (`{$i['purchaseid']}`, `{$i['itemtype']}`, `{$i['livestockid']}`, `{$i['productid']}`, `{$i['quantity']}`, `{$i['costeach']}`, `{$i['priceeach']}`, `{$i['linetotal']}`, `{$i['stockadded']}`, `debitaccountid`)
             VALUES (:p, 'Livestock', :l, NULL, :q, :u, :sp, :lt, :sa, :da)"
        );
        foreach ($d['lines'] as $l) {
            $ins->execute([
                'p'  => $purchaseId,
                'l'  => $l['livestockid'],
                'q'  => dt_minor_to_decimal($l['qty'] * (10 ** DT_QTY_SCALE), DT_QTY_SCALE),
                'u'  => dt_minor_to_decimal($l['costeach'], 2),
                'sp' => dt_minor_to_decimal($l['priceeach'], 2),
                'lt' => dt_minor_to_decimal($l['linetotal'], 2),
                'sa' => $l['qty'],
                'da' => $l['debit'],
            ]);
        }

        /* e. Stock (ascending id order, same as the locks). */
        ksort($added);
        foreach ($added as $lid => $qty) {
            dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = `{$s['stock']}` + :q WHERE `{$s['id']}` = :id", ['q' => $qty, 'id' => $lid]);
        }

        /* e2. The latest line of each animal decides its Cost Each and Price Each. */
        $latest = [];
        foreach ($d['lines'] as $l) {
            $latest[$l['livestockid']] = $l;
        }
        ksort($latest);
        foreach ($latest as $lid => $l) {
            dt_q(
                $pdo,
                "UPDATE `{$s['table']}` SET `{$s['cost']}` = :c, `{$s['price']}` = :p WHERE `{$s['id']}` = :id",
                ['c' => dt_minor_to_decimal($l['costeach'], 2), 'p' => dt_minor_to_decimal($l['priceeach'], 2), 'id' => $lid]
            );
        }

        /* f. Automatic payment row. */
        if ($d['paid'] > 0) {
            dt_sync_payment($pdo, $purchaseId, $d['supplierid'], $d['accountid'], $d['paid'], $d['date']);
        }

        /* g0. Weighted average cost (server only): (stock before x cost before + purchase cost) / (stock before + quantity). */
        $wq = [];
        $wc = [];
        foreach ($d['lines'] as $l) {
            $wq[$l['livestockid']] = ($wq[$l['livestockid']] ?? 0) + $l['qty'];
            $wc[$l['livestockid']] = ($wc[$l['livestockid']] ?? 0) + $l['linetotal'];
        }
        ksort($wq);
        foreach ($wq as $lid => $qty) {
            $avg = dt_weighted_cost((int)$animals[$lid]['stock'], (string)$animals[$lid]['costeach'], $qty, $wc[$lid]);
            dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['cost']}` = :c WHERE `{$s['id']}` = :id", ['c' => dt_minor_to_decimal($avg, 2), 'id' => $lid]);
        }

        /* g. Double entry: Dr the chosen inventory accounts, Cr paying account, Cr the chosen payable account. */
        dt_journal_post(
            $pdo,
            'purchase',
            $purchaseId,
            $d['date'],
            'Purchase #' . $purchaseId . ' ' . $supplier,
            dt_journal_purchase_lines($d['lines'], $d['paid'], $d['accountid'], $payableId)
        );

        dt_log_purchase($pdo, 'Add', 'Purchase added: #' . $purchaseId . ' ' . $supplier);

        return ['success' => true, 'message' => 'Purchase #' . $purchaseId . ' saved.', 'purchaseid' => $purchaseId];
    });
}

/** Old version, never called (delete it when you want). */
function dt_act_purchasesave_old2(PDO $pdo): array
{
    $d = dt_read_purchase_input();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        $p = BF_PURCHASES;
        $i = BF_PURCHASEITEMS;
        $s = BF_LIVESTOCK;

        if ($d['nosupplier']) {
            $d['supplierid'] = dt_none_supplier_id($pdo);
        }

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

        /* a. Lock all livestock rows in ascending id order. */
        $first = [];
        foreach ($d['lines'] as $k => $l) {
            $first[$l['livestockid']] ??= $k + 1;
        }
        $animals = dt_lock_livestock_set($pdo, array_keys($first), $first);

        /* b. Stock limit: SUM per animal over the lines. */
        $added = [];
        foreach ($d['lines'] as $k => $l) {
            $lid         = $l['livestockid'];
            $added[$lid] = ($added[$lid] ?? 0) + $l['qty'];
            if ((int)$animals[$lid]['stock'] + $added[$lid] > DT_MAX_STOCK) {
                throw new DtFail('Cannot purchase: ' . $animals[$lid]['name'] . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', false, 'lines:' . ($k + 1) . ':quantity');
            }
        }

        /* c. Balance rule. */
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

        /* d. Purchase header and one line per posted line. */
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

        $ins = $pdo->prepare(
            "INSERT INTO `{$i['table']}` (`{$i['purchaseid']}`, `{$i['itemtype']}`, `{$i['livestockid']}`, `{$i['productid']}`, `{$i['quantity']}`, `{$i['costeach']}`, `{$i['priceeach']}`, `{$i['linetotal']}`, `{$i['stockadded']}`)
             VALUES (:p, 'Livestock', :l, NULL, :q, :u, :sp, :lt, :sa)"
        );
        foreach ($d['lines'] as $l) {
            $ins->execute([
                'p'  => $purchaseId,
                'l'  => $l['livestockid'],
                'q'  => dt_minor_to_decimal($l['qty'] * (10 ** DT_QTY_SCALE), DT_QTY_SCALE),
                'u'  => dt_minor_to_decimal($l['costeach'], 2),
                'sp' => dt_minor_to_decimal($l['priceeach'], 2),
                'lt' => dt_minor_to_decimal($l['linetotal'], 2),
                'sa' => $l['qty'],
            ]);
        }

        /* e. Stock (ascending id order, same as the locks). */
        ksort($added);
        foreach ($added as $lid => $qty) {
            dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = `{$s['stock']}` + :q WHERE `{$s['id']}` = :id", ['q' => $qty, 'id' => $lid]);
        }

        /* e2. The latest line of each animal decides its Cost Each and Price Each. */
        $latest = [];
        foreach ($d['lines'] as $l) {
            $latest[$l['livestockid']] = $l;
        }
        ksort($latest);
        foreach ($latest as $lid => $l) {
            dt_q(
                $pdo,
                "UPDATE `{$s['table']}` SET `{$s['cost']}` = :c, `{$s['price']}` = :p WHERE `{$s['id']}` = :id",
                ['c' => dt_minor_to_decimal($l['costeach'], 2), 'p' => dt_minor_to_decimal($l['priceeach'], 2), 'id' => $lid]
            );
        }

        /* f. Automatic payment row. */
        if ($d['paid'] > 0) {
            dt_sync_payment($pdo, $purchaseId, $d['supplierid'], $d['accountid'], $d['paid'], $d['date']);
        }

        /* g. Double entry (same transaction): Dr Livestock inventory, Cr paying account, Cr Accounts Payable. */
        dt_journal_post(
            $pdo,
            'purchase',
            $purchaseId,
            $d['date'],
            'Purchase #' . $purchaseId . ' ' . $supplier,
            dt_journal_purchase_lines($pdo, $d['total'], $d['paid'], $d['accountid'])
        );

        dt_log_purchase($pdo, 'Add', 'Purchase added: #' . $purchaseId . ' ' . $supplier);

        return ['success' => true, 'message' => 'Purchase #' . $purchaseId . ' saved.', 'purchaseid' => $purchaseId];
    });
}

/** Old one-line version, never called (delete it when you want). */
function dt_act_purchasesave_v1(PDO $pdo): array
{
    $d = dt_read_purchase_input();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        $p = BF_PURCHASES;
        $i = BF_PURCHASEITEMS;
        $s = BF_LIVESTOCK;

        if ($d['nosupplier']) {
            $d['supplierid'] = dt_none_supplier_id($pdo);
        }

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

        /* a. Lock the livestock row. */
        $animal = dt_lock_livestock($pdo, $d['livestockid'], 'livestockid');

        /* b. Stock limit. */
        if ((int)$animal['stock'] + $d['qty'] > DT_MAX_STOCK) {
            throw new DtFail('Cannot purchase: ' . $animal['name'] . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', false, 'quantity');
        }

        /* c. Balance rule. */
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

        /* d. Purchase header and its single livestock line. */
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
            "INSERT INTO `{$i['table']}` (`{$i['purchaseid']}`, `{$i['itemtype']}`, `{$i['livestockid']}`, `{$i['productid']}`, `{$i['quantity']}`, `{$i['costeach']}`, `{$i['priceeach']}`, `{$i['linetotal']}`, `{$i['stockadded']}`)
             VALUES (:p, 'Livestock', :l, NULL, :q, :u, :sp, :lt, :sa)",
            [
                'p'  => $purchaseId,
                'l'  => $d['livestockid'],
                'q'  => dt_minor_to_decimal($d['qty'] * (10 ** DT_QTY_SCALE), DT_QTY_SCALE),
                'u'  => dt_minor_to_decimal($d['costeach'], 2),
                'sp' => dt_minor_to_decimal($d['priceeach'], 2),
                'lt' => dt_minor_to_decimal($d['total'], 2),
                'sa' => $d['qty'],
            ]
        );

        /* e. Stock. */
        dt_q(
            $pdo,
            "UPDATE `{$s['table']}` SET `{$s['stock']}` = `{$s['stock']}` + :q WHERE `{$s['id']}` = :id",
            ['q' => $d['qty'], 'id' => $d['livestockid']]
        );

        /* e2. The latest purchase decides Cost Each and Price Each of the livestock item (row already locked). */
        dt_q(
            $pdo,
            "UPDATE `{$s['table']}` SET `{$s['cost']}` = :c, `{$s['price']}` = :p WHERE `{$s['id']}` = :id",
            ['c' => dt_minor_to_decimal($d['costeach'], 2), 'p' => dt_minor_to_decimal($d['priceeach'], 2), 'id' => $d['livestockid']]
        );

        /* f. Automatic payment row. */
        if ($d['paid'] > 0) {
            dt_sync_payment($pdo, $purchaseId, $d['supplierid'], $d['accountid'], $d['paid'], $d['date']);
        }

        /* g. Double entry (same transaction): Dr Livestock inventory, Cr paying account, Cr Accounts Payable. */
        dt_journal_post(
            $pdo,
            'purchase',
            $purchaseId,
            $d['date'],
            'Purchase #' . $purchaseId . ' ' . $supplier,
            dt_journal_purchase_lines($pdo, $d['total'], $d['paid'], $d['accountid'])
        );

        dt_log_purchase($pdo, 'Add', 'Purchase added: #' . $purchaseId . ' ' . $supplier);

        return ['success' => true, 'message' => 'Purchase #' . $purchaseId . ' saved.', 'purchaseid' => $purchaseId];
    });
}

/** Old version without the None supplier, no longer called (delete it when you want). */
function dt_act_purchasesave_old(PDO $pdo): array
{
    $d = dt_read_purchase_input();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        $p = BF_PURCHASES;
        $i = BF_PURCHASEITEMS;
        $s = BF_LIVESTOCK;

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

        /* a. Lock the livestock row (two quick purchases of the same animal queue here: no lost update). */
        $animal = dt_lock_livestock($pdo, $d['livestockid'], 'livestockid');

        /* b. Stock limit. */
        if ((int)$animal['stock'] + $d['qty'] > DT_MAX_STOCK) {
            throw new DtFail('Cannot purchase: ' . $animal['name'] . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', false, 'quantity');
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

        /* d. Purchase header and its single livestock line. */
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
            "INSERT INTO `{$i['table']}` (`{$i['purchaseid']}`, `{$i['itemtype']}`, `{$i['livestockid']}`, `{$i['productid']}`, `{$i['quantity']}`, `{$i['costeach']}`, `{$i['priceeach']}`, `{$i['linetotal']}`, `{$i['stockadded']}`)
             VALUES (:p, 'Livestock', :l, NULL, :q, :u, :sp, :lt, :sa)",
            [
                'p'  => $purchaseId,
                'l'  => $d['livestockid'],
                'q'  => dt_minor_to_decimal($d['qty'] * (10 ** DT_QTY_SCALE), DT_QTY_SCALE),
                'u'  => dt_minor_to_decimal($d['costeach'], 2),
                'sp' => dt_minor_to_decimal($d['priceeach'], 2),
                'lt' => dt_minor_to_decimal($d['total'], 2),
                'sa' => $d['qty'],
            ]
        );

        /* e. Stock. */
        dt_q(
            $pdo,
            "UPDATE `{$s['table']}` SET `{$s['stock']}` = `{$s['stock']}` + :q WHERE `{$s['id']}` = :id",
            ['q' => $d['qty'], 'id' => $d['livestockid']]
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
 * Options for the sale modal: customers, livestock (stock, cost each, Price Each) and the Assets sub-accounts that can receive money.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 */
function dt_act_salelookups(PDO $pdo): array
{
    $rows = dt_q(
        $pdo,
        "SELECT accountid, code, accountname FROM accounts WHERE accounttype = 'Assets' AND status = 'ON' AND parentaccountid IS NOT NULL"
    )->fetchAll();
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));
    $accounts = [];
    foreach ($rows as $row) {
        $accounts[] = ['accountid' => (int)$row['accountid'], 'code' => (string)$row['code'], 'accountname' => (string)$row['accountname']];
    }

    return ['success' => true, 'data' => [
        'customers' => dt_lookup_customers($pdo),
        'livestock' => dt_lookup_livestock($pdo, true),
        'vats'      => dt_vat_rates_v4($pdo),
        'accounts'  => $accounts,
    ]];
}

/**
 * Create a livestock sale: invoice, one invoice line, stock and receipt (one transaction).
 * Lock order: the livestock row first, then the receiving account row.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On invalid input or a broken rule.
 */
function dt_act_salesave(PDO $pdo): array
{
    $d = dt_add_sale_accounts(dt_read_sale_input()); // NEW: revenue, receivable, COGS + inventory account per line

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        $p = BF_INVOICES;
        $i = BF_INVOICEITEMS;
        $s = BF_LIVESTOCK;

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

        /* a. Lock all livestock rows in ascending id order, then the account. */
        $first = [];
        foreach ($d['lines'] as $k => $l) {
            $first[$l['livestockid']] ??= $k + 1;
        }
        $animals = dt_lock_livestock_set($pdo, array_keys($first), $first);
        if ($d['paid'] > 0) {
            dt_lock_accounts($pdo, [$d['accountid']]);
        }

        /* b. Stock rule: SUM per animal. */
        $available = [];
        foreach ($animals as $lid => $a) {
            $available[$lid] = (int)$a['stock'];
        }
        $taken = dt_check_sale_stock($d['lines'], $available, $animals);

        /* b2. NEW: server validation of the double entry accounts (cost of every line = quantity x cost each today). */
        $lineCosts = [];
        foreach ($d['lines'] as $k => $l) {
            $lineCosts[$k] = $l['qty'] * dt_decimal_to_minor((string)$animals[$l['livestockid']]['costeach'], 2);
        }
        $acc = dt_sale_check_accounts($pdo, $d, $d['total'], $d['paid'], $lineCosts, true);

        /* c. Invoice (with revenue, receivable and COGS accounts) and one line per posted line (with its inventory account). */
        dt_q(
            $pdo,
            "INSERT INTO `{$p['table']}` (`{$p['customerid']}`, `{$p['date']}`, `{$p['reference']}`, `{$p['total']}`, `{$p['paid']}`, `{$p['account']}`, `revenueaccountid`, `receivableaccountid`, `cogsaccountid`, `{$p['note']}`)
             VALUES (:cus, :dt, :ref, :tot, :pd, :acc, :rev, :rec, :cg, :nt)",
            [
                'cus' => $d['customerid'],
                'dt'  => $d['date'],
                'ref' => $d['reference'],
                'tot' => dt_minor_to_decimal($d['total'], 2),
                'pd'  => dt_minor_to_decimal($d['paid'], 2),
                'acc' => $d['paid'] > 0 ? $d['accountid'] : null,
                'rev' => $acc['revenue'] > 0 ? $acc['revenue'] : null,
                'rec' => $acc['receivable'] > 0 ? $acc['receivable'] : null,
                'cg'  => $acc['cogs'] > 0 ? $acc['cogs'] : null,
                'nt'  => $d['note'],
            ]
        );
        $invoiceId = (int)$pdo->lastInsertId();

        $ins = $pdo->prepare(
            "INSERT INTO `{$i['table']}` (`{$i['invoiceid']}`, `{$i['itemtype']}`, `{$i['livestockid']}`, `{$i['productid']}`, `{$i['quantity']}`, `{$i['priceeach']}`, `{$i['costeach']}`, `{$i['linetotal']}`, `inventoryaccountid`)
             VALUES (:p, 'Livestock', :l, NULL, :q, :u, :uc, :lt, :ia)"
        );
        foreach ($d['lines'] as $k => $l) {
            $ins->execute([
                'p'  => $invoiceId,
                'l'  => $l['livestockid'],
                'q'  => $l['qty'],
                'u'  => dt_minor_to_decimal($l['price'], 2),
                'uc' => (string)$animals[$l['livestockid']]['costeach'],
                'lt' => dt_minor_to_decimal($l['total'], 2),
                'ia' => $acc['lines'][$k] > 0 ? $acc['lines'][$k] : null,
            ]);
        }

        /* d. Stock (never below 0), ascending id order. */
        ksort($taken);
        foreach ($taken as $lid => $qty) {
            dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q WHERE `{$s['id']}` = :id", ['q' => max(0, $available[$lid] - $qty), 'id' => $lid]);
        }

        /* e. Automatic receipt. */
        if ($d['paid'] > 0) {
            dt_sync_receipt($pdo, $invoiceId, $d['customerid'], $d['accountid'], $d['paid'], $d['date']);
        }

        dt_save_sale_tax_v4($pdo, $invoiceId, $d);

        /* f. Double entry: Dr receipt account / receivable / COGS, Cr revenue / the chosen inventory accounts. */
        dt_journal_post(
            $pdo,
            'sale',
            $invoiceId,
            $d['date'],
            'Sale #' . $invoiceId . ' ' . $customer,
            dt_journal_sale_lines_dep($d['total'], $d['paid'], $d['accountid'], dt_invoice_cost_by_inventory($pdo, $invoiceId), $acc, dt_apply_sale_deposit($pdo, $invoiceId, $d, $customer))
        );

        dt_log_sale($pdo, 'Add', 'Sale added: #' . $invoiceId . ' ' . $customer);

        return ['success' => true, 'message' => 'Sale #' . $invoiceId . ' saved.', 'invoiceid' => $invoiceId];
    });
}

/** Old version, never called (delete it when you want). */
function dt_act_salesave_old2(PDO $pdo): array
{
    $d = dt_read_sale_input();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        $p = BF_INVOICES;
        $i = BF_INVOICEITEMS;
        $s = BF_LIVESTOCK;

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

        /* a. Lock all livestock rows in ascending id order, then the account. */
        $first = [];
        foreach ($d['lines'] as $k => $l) {
            $first[$l['livestockid']] ??= $k + 1;
        }
        $animals = dt_lock_livestock_set($pdo, array_keys($first), $first);
        if ($d['paid'] > 0) {
            dt_lock_accounts($pdo, [$d['accountid']]);
        }

        /* b. Stock rule: SUM per animal. */
        $available = [];
        foreach ($animals as $lid => $a) {
            $available[$lid] = (int)$a['stock'];
        }
        $taken = dt_check_sale_stock($d['lines'], $available, $animals);

        /* c. Invoice and one line per posted line (cost each = the animal's cost today). */
        dt_q(
            $pdo,
            "INSERT INTO `{$p['table']}` (`{$p['customerid']}`, `{$p['date']}`, `{$p['reference']}`, `{$p['total']}`, `{$p['paid']}`, `{$p['account']}`, `{$p['note']}`)
             VALUES (:cus, :dt, :ref, :tot, :pd, :acc, :nt)",
            [
                'cus' => $d['customerid'],
                'dt'  => $d['date'],
                'ref' => $d['reference'],
                'tot' => dt_minor_to_decimal($d['total'], 2),
                'pd'  => dt_minor_to_decimal($d['paid'], 2),
                'acc' => $d['paid'] > 0 ? $d['accountid'] : null,
                'nt'  => $d['note'],
            ]
        );
        $invoiceId = (int)$pdo->lastInsertId();

        $ins = $pdo->prepare(
            "INSERT INTO `{$i['table']}` (`{$i['invoiceid']}`, `{$i['itemtype']}`, `{$i['livestockid']}`, `{$i['productid']}`, `{$i['quantity']}`, `{$i['priceeach']}`, `{$i['costeach']}`, `{$i['linetotal']}`)
             VALUES (:p, 'Livestock', :l, NULL, :q, :u, :uc, :lt)"
        );
        foreach ($d['lines'] as $l) {
            $ins->execute([
                'p'  => $invoiceId,
                'l'  => $l['livestockid'],
                'q'  => $l['qty'],
                'u'  => dt_minor_to_decimal($l['price'], 2),
                'uc' => (string)$animals[$l['livestockid']]['costeach'],
                'lt' => dt_minor_to_decimal($l['total'], 2),
            ]);
        }

        /* d. Stock (never below 0), ascending id order. */
        ksort($taken);
        foreach ($taken as $lid => $qty) {
            dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q WHERE `{$s['id']}` = :id", ['q' => max(0, $available[$lid] - $qty), 'id' => $lid]);
        }

        /* e. Automatic receipt. */
        if ($d['paid'] > 0) {
            dt_sync_receipt($pdo, $invoiceId, $d['customerid'], $d['accountid'], $d['paid'], $d['date']);
        }

        /* f. Double entry (same transaction). Cost = quantity x the cost each already stored on the invoice lines. */
        $costTotal = 0;
        foreach ($d['lines'] as $l) {
            $costTotal += $l['qty'] * dt_decimal_to_minor((string)$animals[$l['livestockid']]['costeach'], 2);
        }
        dt_journal_post(
            $pdo,
            'sale',
            $invoiceId,
            $d['date'],
            'Sale #' . $invoiceId . ' ' . $customer,
            dt_journal_sale_lines($pdo, $d['total'], $d['paid'], $d['accountid'], $costTotal)
        );

        dt_log_sale($pdo, 'Add', 'Sale added: #' . $invoiceId . ' ' . $customer);

        return ['success' => true, 'message' => 'Sale #' . $invoiceId . ' saved.', 'invoiceid' => $invoiceId];
    });
}

/** Replaced by the Walk-in version above (not called, delete it when you want). */
function dt_act_salesave_prev(PDO $pdo): array
{
    $d = dt_read_sale_input();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        $p = BF_INVOICES;
        $i = BF_INVOICEITEMS;
        $s = BF_LIVESTOCK;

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

        /* a. Lock all livestock rows in ascending id order, then the account. */
        $first = [];
        foreach ($d['lines'] as $k => $l) {
            $first[$l['livestockid']] ??= $k + 1;
        }
        $animals = dt_lock_livestock_set($pdo, array_keys($first), $first);
        if ($d['paid'] > 0) {
            dt_lock_accounts($pdo, [$d['accountid']]);
        }

        /* b. Stock rule: SUM per animal. */
        $available = [];
        foreach ($animals as $lid => $a) {
            $available[$lid] = (int)$a['stock'];
        }
        $taken = dt_check_sale_stock($d['lines'], $available, $animals);

        /* c. Invoice and one line per posted line (cost each = the animal's cost today). */
        dt_q(
            $pdo,
            "INSERT INTO `{$p['table']}` (`{$p['customerid']}`, `{$p['date']}`, `{$p['reference']}`, `{$p['total']}`, `{$p['paid']}`, `{$p['account']}`, `{$p['note']}`)
             VALUES (:cus, :dt, :ref, :tot, :pd, :acc, :nt)",
            [
                'cus' => $d['customerid'],
                'dt'  => $d['date'],
                'ref' => $d['reference'],
                'tot' => dt_minor_to_decimal($d['total'], 2),
                'pd'  => dt_minor_to_decimal($d['paid'], 2),
                'acc' => $d['paid'] > 0 ? $d['accountid'] : null,
                'nt'  => $d['note'],
            ]
        );
        $invoiceId = (int)$pdo->lastInsertId();

        $ins = $pdo->prepare(
            "INSERT INTO `{$i['table']}` (`{$i['invoiceid']}`, `{$i['itemtype']}`, `{$i['livestockid']}`, `{$i['productid']}`, `{$i['quantity']}`, `{$i['priceeach']}`, `{$i['costeach']}`, `{$i['linetotal']}`)
             VALUES (:p, 'Livestock', :l, NULL, :q, :u, :uc, :lt)"
        );
        foreach ($d['lines'] as $l) {
            $ins->execute([
                'p'  => $invoiceId,
                'l'  => $l['livestockid'],
                'q'  => $l['qty'],
                'u'  => dt_minor_to_decimal($l['price'], 2),
                'uc' => (string)$animals[$l['livestockid']]['costeach'],
                'lt' => dt_minor_to_decimal($l['total'], 2),
            ]);
        }

        /* d. Stock (never below 0), ascending id order. */
        ksort($taken);
        foreach ($taken as $lid => $qty) {
            dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q WHERE `{$s['id']}` = :id", ['q' => max(0, $available[$lid] - $qty), 'id' => $lid]);
        }

        /* e. Automatic receipt. */
        if ($d['paid'] > 0) {
            dt_sync_receipt($pdo, $invoiceId, $d['customerid'], $d['accountid'], $d['paid'], $d['date']);
        }

        /* f. Double entry (same transaction). Cost = quantity x the cost each already stored on the invoice lines. */
        $costTotal = 0;
        foreach ($d['lines'] as $l) {
            $costTotal += $l['qty'] * dt_decimal_to_minor((string)$animals[$l['livestockid']]['costeach'], 2);
        }
        dt_journal_post(
            $pdo,
            'sale',
            $invoiceId,
            $d['date'],
            'Sale #' . $invoiceId . ' ' . $customer,
            dt_journal_sale_lines($pdo, $d['total'], $d['paid'], $d['accountid'], $costTotal)
        );

        dt_log_sale($pdo, 'Add', 'Sale added: #' . $invoiceId . ' ' . $customer);

        return ['success' => true, 'message' => 'Sale #' . $invoiceId . ' saved.', 'invoiceid' => $invoiceId];
    });
}

/** Old one-animal version, no longer used (delete it when you want). */
function dt_act_salesave_old(PDO $pdo): array
{
    $d = dt_read_sale_input();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        $p = BF_INVOICES;
        $i = BF_INVOICEITEMS;
        $s = BF_LIVESTOCK;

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

        /* a. Lock the livestock row (two quick sales of the same animal queue here: no lost update), then the account. */
        $animal = dt_lock_livestock($pdo, $d['livestockid'], 'livestockid');
        if ($d['paid'] > 0) {
            dt_lock_accounts($pdo, [$d['accountid']]);
        }

        /* b. Stock rule. */
        $stock = (int)$animal['stock'];
        if ($d['qty'] > $stock) {
            throw new DtFail('Only ' . number_format($stock) . ' of ' . $animal['name'] . ' available.', false, 'quantity');
        }

        /* c. Invoice header and its single livestock line (cost each = the animal's cost today, for profit reports). */
        dt_q(
            $pdo,
            "INSERT INTO `{$p['table']}` (`{$p['customerid']}`, `{$p['date']}`, `{$p['reference']}`, `{$p['total']}`, `{$p['paid']}`, `{$p['account']}`, `{$p['note']}`)
             VALUES (:cus, :dt, :ref, :tot, :pd, :acc, :nt)",
            [
                'cus' => $d['customerid'],
                'dt'  => $d['date'],
                'ref' => $d['reference'],
                'tot' => dt_minor_to_decimal($d['total'], 2),
                'pd'  => dt_minor_to_decimal($d['paid'], 2),
                'acc' => $d['paid'] > 0 ? $d['accountid'] : null,
                'nt'  => $d['note'],
            ]
        );
        $invoiceId = (int)$pdo->lastInsertId();

        dt_q(
            $pdo,
            "INSERT INTO `{$i['table']}` (`{$i['invoiceid']}`, `{$i['itemtype']}`, `{$i['livestockid']}`, `{$i['productid']}`, `{$i['quantity']}`, `{$i['priceeach']}`, `{$i['costeach']}`, `{$i['linetotal']}`)
             VALUES (:p, 'Livestock', :l, NULL, :q, :u, :uc, :lt)",
            [
                'p'  => $invoiceId,
                'l'  => $d['livestockid'],
                'q'  => $d['qty'],
                'u'  => dt_minor_to_decimal($d['costeach'], 2),
                'sp' => dt_minor_to_decimal($d['priceeach'], 2),
                'uc' => (string)$animal['unitcost'],
                'lt' => dt_minor_to_decimal($d['total'], 2),
            ]
        );

        /* d. Stock (never below 0). */
        dt_q(
            $pdo,
            "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q WHERE `{$s['id']}` = :id",
            ['q' => max(0, $stock - $d['qty']), 'id' => $d['livestockid']]
        );

        /* e. Automatic receipt row (note marker BF_RECEIPT_NOTE). */
        if ($d['paid'] > 0) {
            dt_sync_receipt($pdo, $invoiceId, $d['customerid'], $d['accountid'], $d['paid'], $d['date']);
        }

        dt_log_sale($pdo, 'Add', 'Sale added: #' . $invoiceId . ' ' . $customer);

        return ['success' => true, 'message' => 'Sale #' . $invoiceId . ' saved.', 'invoiceid' => $invoiceId];
    });
}

/**
 * Options and values for the Edit Sale modal: customers, livestock (stock, cost each, Price Each), accounts, the invoice and its lines.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 */
function dt_act_saleeditlookups(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['invoiceid'] ?? 0));
    $row = dt_q($pdo, dt_sale_sql('WHERE i.invoiceid = :id'), ['id' => $id])->fetch();
    if (!is_array($row)) {
        throw new DtFail('Invoice not found.');
    }
    $v  = BF_INVOICES;
    $it = BF_INVOICEITEMS;

    $account = (int)dt_q($pdo, "SELECT COALESCE(`{$v['account']}`, 0) FROM `{$v['table']}` WHERE `{$v['id']}` = :id", ['id' => $id])->fetchColumn();

    $lines = [];
    $held  = [];
    foreach (dt_q(
        $pdo,
        "SELECT `{$it['itemtype']}` AS itemtype, `{$it['livestockid']}` AS livestockid, `{$it['quantity']}` AS quantity, `{$it['priceeach']}` AS priceeach
           FROM `{$it['table']}` WHERE `{$it['invoiceid']}` = :id ORDER BY `{$it['id']}` ASC",
        ['id' => $id]
    )->fetchAll() as $r) {
        if ((string)$r['itemtype'] !== 'Livestock') {
            throw new DtFail('Cannot edit invoice #' . $id . ': it has product lines.', true);
        }
        $lid        = (int)$r['livestockid'];
        $held[$lid] = ($held[$lid] ?? 0) + (int)$r['quantity'];
        $lines[]    = ['livestockid' => $lid, 'quantity' => (int)$r['quantity'], 'priceeach' => dt_signed_decimal(dt_sum_to_minor((string)$r['priceeach']))];
    }

    $flags  = dt_invoice_flags($pdo, $id);
    $locked = $flags['returns'] > 0 || $flags['refunds'] > 0;

    $data = dt_act_salelookups($pdo)['data'];
    foreach ($data['livestock'] as $k => $a) {
        $data['livestock'][$k]['available'] = (int)$a['currentstock'] + ($locked ? 0 : ($held[(int)$a['livestockid']] ?? 0));
    }

    return ['success' => true, 'data' => [
        'customers'           => $data['customers'],
        'livestock'           => $data['livestock'],
        'accounts'            => $data['accounts'],
        'invoice'             => dt_sale_row($row),
        'receivedinaccountid' => $account,
        'lines'               => $lines,
        'locked'              => $locked,
        'manual'              => $flags['manual'],
    ]];
}

/**
 * Update a sale (one transaction). Lock order: invoice, old lines, livestock rows (old and new, ascending id), accounts (ascending id).
 * With returns or refunds only date, reference, note and paid amount change (paid never below the refunds made).
 */
function dt_act_saleupdate(PDO $pdo): array
{
    $id = max(0, (int)($_POST['invoiceid'] ?? 0));
    $d  = dt_add_sale_accounts(dt_read_sale_input()); // NEW

    return dt_transaction(static function (PDO $pdo) use ($id, $d): array {
        $v  = BF_INVOICES;
        $it = BF_INVOICEITEMS;
        $s  = BF_LIVESTOCK;

        $invoice    = dt_lock_invoice($pdo, $id, 'invoiceid');
        if ($d['walkin']) {
            $d['customerid'] = dt_walkin_customer_id($pdo);
        }
        $oldAccount = (int)dt_q($pdo, "SELECT COALESCE(`{$v['account']}`, 0) FROM `{$v['table']}` WHERE `{$v['id']}` = :id", ['id' => $id])->fetchColumn();
        $oldPaid    = dt_sum_to_minor((string)$invoice['paidamount']);
        $oldTotal   = dt_sum_to_minor((string)$invoice['totalamount']);
        $flags      = dt_invoice_flags($pdo, $id);
        $locked     = $flags['returns'] > 0 || $flags['refunds'] > 0;

        $old = [];
        foreach (dt_q(
            $pdo,
            "SELECT `{$it['itemtype']}` AS itemtype, `{$it['livestockid']}` AS livestockid, `{$it['quantity']}` AS quantity,
                    `{$it['priceeach']}` AS priceeach, `{$it['costeach']}` AS costeach, `{$it['linetotal']}` AS linetotal
               FROM `{$it['table']}` WHERE `{$it['invoiceid']}` = :id ORDER BY `{$it['id']}` ASC FOR UPDATE",
            ['id' => $id]
        )->fetchAll() as $row) {
            if ((string)$row['itemtype'] !== 'Livestock') {
                throw new DtFail('Cannot change invoice #' . $id . ': it has product lines.', true);
            }
            $old[] = [
                'livestockid' => (int)$row['livestockid'],
                'qty'         => (int)$row['quantity'],
                'price'       => dt_decimal_to_minor((string)$row['priceeach'], 2),
                'total'       => dt_decimal_to_minor((string)$row['linetotal'], 2),
                'cost'        => (string)$row['costeach'],
            ];
        }

        $customer = dt_q($pdo, 'SELECT name FROM customers WHERE customerid = :id', ['id' => $d['customerid']])->fetchColumn();
        if ($customer === false) {
            throw new DtFail('The selected customer does not exist.', false, 'customerid');
        }
        $customer = (string)$customer;
        if ($locked) {
            if ($d['customerid'] !== (int)$invoice['customerid']) {
                throw new DtFail('The customer cannot change: this invoice has returns or refunds.', false, 'customerid');
            }
            if ($flags['firstdate'] !== null && $d['date'] > $flags['firstdate']) {
                throw new DtFail('Sale date cannot be after the first return or refund (' . $flags['firstdate'] . ').', false, 'saledate');
            }
        }

        if ($locked) {
            $lines = [];
            foreach ($old as $o) {
                $lines[] = ['livestockid' => $o['livestockid'], 'qty' => $o['qty'], 'price' => $o['price'], 'total' => $o['total']];
            }
            $total = $oldTotal;
        } else {
            $lines = $d['lines'];
            $total = $d['total'];
        }

        $paid = $d['paid'];
        if ($d['walkin'] && $paid !== $total) {
            throw new DtFail('A walk-in sale must be paid in full.', false, 'paidamount');
        }
        if ($paid > $total) {
            throw new DtFail('Paid amount cannot be more than the total.', false, 'paidamount');
        }
        if ($paid < $flags['refunded']) {
            throw new DtFail('Paid amount cannot be less than the refunds already made (' . dt_format_minor($flags['refunded']) . ').', false, 'paidamount');
        }
        if ($flags['manual'] && $paid !== $oldPaid) {
            throw new DtFail('Cannot change the paid amount: this invoice has receipts entered on the Receipts page. Change those receipts instead.', false, 'paidamount');
        }
        $newAccount = $flags['manual'] ? $oldAccount : ($paid > 0 ? $d['accountid'] : 0);
        if (!$flags['manual'] && $paid > 0) {
            $type = dt_q($pdo, 'SELECT accounttype FROM accounts WHERE accountid = :id', ['id' => $newAccount])->fetchColumn();
            if ($type === false) {
                throw new DtFail('The selected account does not exist.', false, 'receivedinaccountid');
            }
            if ((string)$type !== 'Assets') {
                throw new DtFail('The receiving account must be an Assets account.', false, 'receivedinaccountid');
            }
        }

        /* Locks: livestock rows (old and new, ascending), then accounts (ascending). */
        $animals = [];
        if (!$locked) {
            $first = [];
            foreach ($lines as $k => $l) {
                $first[$l['livestockid']] ??= $k + 1;
            }
            $ids = array_keys($first);
            foreach ($old as $o) {
                $ids[] = $o['livestockid'];
            }
            $animals = dt_lock_livestock_set($pdo, $ids, $first);
        }
        dt_lock_accounts($pdo, [$oldAccount, $newAccount]);

        /* Discount and VAT: with returns or refunds they stay as saved; otherwise they come from the form. */
        if ($locked) {
            $oldTax        = dt_q($pdo, 'SELECT discountamount, vatrate, vatamount FROM invoices WHERE invoiceid = :id', ['id' => $id])->fetch();
            $d['discount'] = dt_sum_to_minor((string)($oldTax['discountamount'] ?? '0'));
            $d['vatrate']  = (string)($oldTax['vatrate'] ?? '0.00');
            $d['vatamount'] = dt_sum_to_minor((string)($oldTax['vatamount'] ?? '0'));
        }

        /* NEW: double entry accounts, validated on the server. An item already on the invoice keeps its old cost each. */
        $costOf = [];
        foreach ($old as $o) {
            $costOf[$o['livestockid']] ??= $o['cost'];
        }
        $lineCosts = [];
        foreach ($lines as $k => $l) {
            $unit          = $costOf[$l['livestockid']] ?? (isset($animals[$l['livestockid']]) ? (string)$animals[$l['livestockid']]['costeach'] : '0');
            $lineCosts[$k] = $l['qty'] * dt_decimal_to_minor((string)$unit, 2);
        }
        $acc = dt_sale_check_accounts($pdo, $d, $total, $paid, $lineCosts, !$locked);

        /* Stock: put the old quantities back, then take the new ones out. */
        if (!$locked) {
            $available = [];
            foreach ($animals as $lid => $a) {
                $available[$lid] = (int)$a['stock'];
            }
            $back = [];
            foreach ($old as $o) {
                $back[$o['livestockid']] = ($back[$o['livestockid']] ?? 0) + $o['qty'];
            }
            foreach ($back as $lid => $qty) {
                $available[$lid] += $qty;
                if ($available[$lid] > DT_MAX_STOCK) {
                    throw new DtFail('Cannot change this invoice: ' . $animals[$lid]['name'] . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', false, 'lines');
                }
            }
            $taken = dt_check_sale_stock($lines, $available, $animals);
            ksort($available);
            foreach ($available as $lid => $qty) {
                $new = max(0, $qty - ($taken[$lid] ?? 0));
                if ($new !== (int)$animals[$lid]['stock']) {
                    dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q WHERE `{$s['id']}` = :id", ['q' => $new, 'id' => $lid]);
                }
            }
        }

        /* Header (with the three accounts). */
        dt_q(
            $pdo,
            "UPDATE `{$v['table']}` SET `{$v['customerid']}` = :cus, `{$v['date']}` = :dt, `{$v['reference']}` = :ref, `{$v['total']}` = :tot,
                    `{$v['paid']}` = :pd, `{$v['account']}` = :acc, `revenueaccountid` = :rev, `receivableaccountid` = :rec, `cogsaccountid` = :cg,
                    `{$v['note']}` = :nt WHERE `{$v['id']}` = :id",
            [
                'cus' => $d['customerid'],
                'dt'  => $d['date'],
                'ref' => $d['reference'],
                'tot' => dt_minor_to_decimal($total, 2),
                'pd'  => dt_minor_to_decimal($paid, 2),
                'acc' => $newAccount > 0 ? $newAccount : null,
                'rev' => $acc['revenue'] > 0 ? $acc['revenue'] : null,
                'rec' => $acc['receivable'] > 0 ? $acc['receivable'] : null,
                'cg'  => $acc['cogs'] > 0 ? $acc['cogs'] : null,
                'nt'  => $d['note'],
                'id'  => $id,
            ]
        );

        /* Lines: replaced only without returns/refunds (each with its inventory account). */
        if (!$locked) {
            dt_q($pdo, "DELETE FROM `{$it['table']}` WHERE `{$it['invoiceid']}` = :id", ['id' => $id]);
            $ins = $pdo->prepare(
                "INSERT INTO `{$it['table']}` (`{$it['invoiceid']}`, `{$it['itemtype']}`, `{$it['livestockid']}`, `{$it['productid']}`, `{$it['quantity']}`, `{$it['priceeach']}`, `{$it['costeach']}`, `{$it['linetotal']}`, `inventoryaccountid`)
                 VALUES (:p, 'Livestock', :l, NULL, :q, :u, :uc, :lt, :ia)"
            );
            foreach ($lines as $k => $l) {
                $ins->execute([
                    'p'  => $id,
                    'l'  => $l['livestockid'],
                    'q'  => $l['qty'],
                    'u'  => dt_minor_to_decimal($l['price'], 2),
                    'uc' => $costOf[$l['livestockid']] ?? (string)$animals[$l['livestockid']]['costeach'],
                    'lt' => dt_minor_to_decimal($l['total'], 2),
                    'ia' => $acc['lines'][$k] > 0 ? $acc['lines'][$k] : null,
                ]);
            }
        }

        /* Automatic receipt (skipped when receipts were entered on the Receipts page). */
        if (!$flags['manual']) {
            dt_sync_receipt($pdo, $id, $d['customerid'], $newAccount, $paid, $d['date']);

            /* Balance rule: money taken out of an account must not make it negative. */
            $changes = [];
            if ($oldAccount > 0 && $oldPaid > 0) {
                $changes[$oldAccount] = ($changes[$oldAccount] ?? 0) - $oldPaid;
            }
            if ($newAccount > 0 && $paid > 0) {
                $changes[$newAccount] = ($changes[$newAccount] ?? 0) + $paid;
            }
            ksort($changes);
            foreach ($changes as $aid => $change) {
                if ($change >= 0) {
                    continue;
                }
                $balance = dt_account_balances($pdo, $aid)[$aid] ?? 0;
                if ($balance < 0) {
                    $a2    = dt_q($pdo, 'SELECT code, accountname FROM accounts WHERE accountid = :id', ['id' => $aid])->fetch();
                    $label = is_array($a2) ? (string)$a2['code'] . ' ' . (string)$a2['accountname'] : '#' . $aid;
                    throw new DtFail('Insufficient balance in ' . $label . ': available ' . dt_format_minor($balance - $change) . ', required ' . dt_format_minor(-$change) . '.', false, 'paidamount');
                }
            }
        }

        dt_save_sale_tax_v4($pdo, $id, $d);

        /* Double entry: the old journal entry is replaced by the new one (accounts from the lines and header just saved). */
        dt_journal_delete($pdo, 'sale', $id);
        dt_journal_post(
            $pdo,
            'sale',
            $id,
            $d['date'],
            'Sale #' . $id . ' ' . $customer,
            dt_journal_sale_lines_dep($total, $paid, (int)$newAccount, dt_invoice_cost_by_inventory($pdo, $id), $acc, dt_apply_sale_deposit($pdo, $id, $d, $customer, $locked))
        );

        dt_log_sale($pdo, 'Update', 'Sale updated: #' . $id . ' ' . $customer);

        return ['success' => true, 'message' => 'Invoice #' . $id . ' updated.', 'invoiceid' => $id];
    });
}

/** Old version, never called (delete it when you want). */
function dt_act_saleupdate_old2(PDO $pdo): array
{
    $id = max(0, (int)($_POST['invoiceid'] ?? 0));
    $d  = dt_read_sale_input();

    return dt_transaction(static function (PDO $pdo) use ($id, $d): array {
        $v  = BF_INVOICES;
        $it = BF_INVOICEITEMS;
        $s  = BF_LIVESTOCK;

        $invoice    = dt_lock_invoice($pdo, $id, 'invoiceid');
        if ($d['walkin']) {
            $d['customerid'] = dt_walkin_customer_id($pdo);
        }
        $oldAccount = (int)dt_q($pdo, "SELECT COALESCE(`{$v['account']}`, 0) FROM `{$v['table']}` WHERE `{$v['id']}` = :id", ['id' => $id])->fetchColumn();
        $oldPaid    = dt_sum_to_minor((string)$invoice['paidamount']);
        $oldTotal   = dt_sum_to_minor((string)$invoice['totalamount']);
        $flags      = dt_invoice_flags($pdo, $id);
        $locked     = $flags['returns'] > 0 || $flags['refunds'] > 0;

        $old = [];
        foreach (dt_q(
            $pdo,
            "SELECT `{$it['itemtype']}` AS itemtype, `{$it['livestockid']}` AS livestockid, `{$it['quantity']}` AS quantity,
                    `{$it['priceeach']}` AS priceeach, `{$it['costeach']}` AS costeach, `{$it['linetotal']}` AS linetotal
               FROM `{$it['table']}` WHERE `{$it['invoiceid']}` = :id ORDER BY `{$it['id']}` ASC FOR UPDATE",
            ['id' => $id]
        )->fetchAll() as $row) {
            if ((string)$row['itemtype'] !== 'Livestock') {
                throw new DtFail('Cannot change invoice #' . $id . ': it has product lines.', true);
            }
            $old[] = [
                'livestockid' => (int)$row['livestockid'],
                'qty'         => (int)$row['quantity'],
                'price'       => dt_decimal_to_minor((string)$row['priceeach'], 2),
                'total'       => dt_decimal_to_minor((string)$row['linetotal'], 2),
                'cost'        => (string)$row['costeach'],
            ];
        }

        $customer = dt_q($pdo, 'SELECT name FROM customers WHERE customerid = :id', ['id' => $d['customerid']])->fetchColumn();
        if ($customer === false) {
            throw new DtFail('The selected customer does not exist.', false, 'customerid');
        }
        $customer = (string)$customer;
        if ($locked) {
            if ($d['customerid'] !== (int)$invoice['customerid']) {
                throw new DtFail('The customer cannot change: this invoice has returns or refunds.', false, 'customerid');
            }
            if ($flags['firstdate'] !== null && $d['date'] > $flags['firstdate']) {
                throw new DtFail('Sale date cannot be after the first return or refund (' . $flags['firstdate'] . ').', false, 'saledate');
            }
        }

        if ($locked) {
            $lines = [];
            foreach ($old as $o) {
                $lines[] = ['livestockid' => $o['livestockid'], 'qty' => $o['qty'], 'price' => $o['price'], 'total' => $o['total']];
            }
            $total = $oldTotal;
        } else {
            $lines = $d['lines'];
            $total = $d['total'];
        }

        $paid = $d['paid'];
        if ($d['walkin'] && $paid !== $total) {
            throw new DtFail('A walk-in sale must be paid in full.', false, 'paidamount');
        }
        if ($paid > $total) {
            throw new DtFail('Paid amount cannot be more than the total.', false, 'paidamount');
        }
        if ($paid < $flags['refunded']) {
            throw new DtFail('Paid amount cannot be less than the refunds already made (' . dt_format_minor($flags['refunded']) . ').', false, 'paidamount');
        }
        if ($flags['manual'] && $paid !== $oldPaid) {
            throw new DtFail('Cannot change the paid amount: this invoice has receipts entered on the Receipts page. Change those receipts instead.', false, 'paidamount');
        }
        $newAccount = $flags['manual'] ? $oldAccount : ($paid > 0 ? $d['accountid'] : 0);
        if (!$flags['manual'] && $paid > 0) {
            $type = dt_q($pdo, 'SELECT accounttype FROM accounts WHERE accountid = :id', ['id' => $newAccount])->fetchColumn();
            if ($type === false) {
                throw new DtFail('The selected account does not exist.', false, 'receivedinaccountid');
            }
            if ((string)$type !== 'Assets') {
                throw new DtFail('The receiving account must be an Assets account.', false, 'receivedinaccountid');
            }
        }

        /* Locks: livestock rows (old and new, ascending), then accounts (ascending). */
        $animals = [];
        if (!$locked) {
            $first = [];
            foreach ($lines as $k => $l) {
                $first[$l['livestockid']] ??= $k + 1;
            }
            $ids = array_keys($first);
            foreach ($old as $o) {
                $ids[] = $o['livestockid'];
            }
            $animals = dt_lock_livestock_set($pdo, $ids, $first);
        }
        dt_lock_accounts($pdo, [$oldAccount, $newAccount]);

        /* Stock: put the old quantities back, then take the new ones out. */
        if (!$locked) {
            $available = [];
            foreach ($animals as $lid => $a) {
                $available[$lid] = (int)$a['stock'];
            }
            $back = [];
            foreach ($old as $o) {
                $back[$o['livestockid']] = ($back[$o['livestockid']] ?? 0) + $o['qty'];
            }
            foreach ($back as $lid => $qty) {
                $available[$lid] += $qty;
                if ($available[$lid] > DT_MAX_STOCK) {
                    throw new DtFail('Cannot change this invoice: ' . $animals[$lid]['name'] . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', false, 'lines');
                }
            }
            $taken = dt_check_sale_stock($lines, $available, $animals);
            ksort($available);
            foreach ($available as $lid => $qty) {
                $new = max(0, $qty - ($taken[$lid] ?? 0));
                if ($new !== (int)$animals[$lid]['stock']) {
                    dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q WHERE `{$s['id']}` = :id", ['q' => $new, 'id' => $lid]);
                }
            }
        }

        /* Header. */
        dt_q(
            $pdo,
            "UPDATE `{$v['table']}` SET `{$v['customerid']}` = :cus, `{$v['date']}` = :dt, `{$v['reference']}` = :ref, `{$v['total']}` = :tot,
                    `{$v['paid']}` = :pd, `{$v['account']}` = :acc, `{$v['note']}` = :nt WHERE `{$v['id']}` = :id",
            [
                'cus' => $d['customerid'],
                'dt'  => $d['date'],
                'ref' => $d['reference'],
                'tot' => dt_minor_to_decimal($total, 2),
                'pd'  => dt_minor_to_decimal($paid, 2),
                'acc' => $newAccount > 0 ? $newAccount : null,
                'nt'  => $d['note'],
                'id'  => $id,
            ]
        );

        /* Lines: replaced only without returns/refunds; an item already on the invoice keeps its old cost each. */
        if (!$locked) {
            $costOf = [];
            foreach ($old as $o) {
                $costOf[$o['livestockid']] ??= $o['cost'];
            }
            dt_q($pdo, "DELETE FROM `{$it['table']}` WHERE `{$it['invoiceid']}` = :id", ['id' => $id]);
            $ins = $pdo->prepare(
                "INSERT INTO `{$it['table']}` (`{$it['invoiceid']}`, `{$it['itemtype']}`, `{$it['livestockid']}`, `{$it['productid']}`, `{$it['quantity']}`, `{$it['priceeach']}`, `{$it['costeach']}`, `{$it['linetotal']}`)
                 VALUES (:p, 'Livestock', :l, NULL, :q, :u, :uc, :lt)"
            );
            foreach ($lines as $l) {
                $ins->execute([
                    'p'  => $id,
                    'l'  => $l['livestockid'],
                    'q'  => $l['qty'],
                    'u'  => dt_minor_to_decimal($l['price'], 2),
                    'uc' => $costOf[$l['livestockid']] ?? (string)$animals[$l['livestockid']]['costeach'],
                    'lt' => dt_minor_to_decimal($l['total'], 2),
                ]);
            }
        }

        /* Automatic receipt (skipped when receipts were entered on the Receipts page). */
        if (!$flags['manual']) {
            dt_sync_receipt($pdo, $id, $d['customerid'], $newAccount, $paid, $d['date']);

            /* Balance rule: money taken out of an account must not make it negative. */
            $changes = [];
            if ($oldAccount > 0 && $oldPaid > 0) {
                $changes[$oldAccount] = ($changes[$oldAccount] ?? 0) - $oldPaid;
            }
            if ($newAccount > 0 && $paid > 0) {
                $changes[$newAccount] = ($changes[$newAccount] ?? 0) + $paid;
            }
            ksort($changes);
            foreach ($changes as $aid => $change) {
                if ($change >= 0) {
                    continue;
                }
                $balance = dt_account_balances($pdo, $aid)[$aid] ?? 0;
                if ($balance < 0) {
                    $acc   = dt_q($pdo, 'SELECT code, accountname FROM accounts WHERE accountid = :id', ['id' => $aid])->fetch();
                    $label = is_array($acc) ? (string)$acc['code'] . ' ' . (string)$acc['accountname'] : '#' . $aid;
                    throw new DtFail('Insufficient balance in ' . $label . ': available ' . dt_format_minor($balance - $change) . ', required ' . dt_format_minor(-$change) . '.', false, 'paidamount');
                }
            }
        }

        /* Double entry: the old journal entry is replaced by the new one. Cost = quantity x cost each stored on the invoice lines. */
        $costTotal = dt_sum_to_minor((string)dt_q(
            $pdo,
            "SELECT COALESCE(SUM(`{$it['quantity']}` * `{$it['costeach']}`), 0) FROM `{$it['table']}` WHERE `{$it['invoiceid']}` = :id",
            ['id' => $id]
        )->fetchColumn());
        dt_journal_delete($pdo, 'sale', $id);
        dt_journal_post(
            $pdo,
            'sale',
            $id,
            $d['date'],
            'Sale #' . $id . ' ' . $customer,
            dt_journal_sale_lines($pdo, $total, $paid, (int)$newAccount, $costTotal)
        );

        dt_log_sale($pdo, 'Update', 'Sale updated: #' . $id . ' ' . $customer);

        return ['success' => true, 'message' => 'Invoice #' . $id . ' updated.', 'invoiceid' => $id];
    });
}

function dt_act_quotationlookups(PDO $pdo): array
{
    return ['success' => true, 'data' => [
        'customers' => dt_lookup_customers($pdo),
        'livestock' => dt_lookup_livestock($pdo, false),
    ]];
}

/**
 * Create a quotation with its lines (one transaction). A quotation never changes stock: no stock lock.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On invalid input or a broken rule.
 */
function dt_act_quotationsave(PDO $pdo): array
{
    $d = dt_read_quotation_input();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        $p = BF_QUOTATIONS;
        $i = BF_QUOTATIONITEMS;
        $s = BF_LIVESTOCK;

        if ($d['walkin']) {
            $d['customerid'] = dt_walkin_customer_id($pdo);
        }

        $customer = dt_q($pdo, 'SELECT name FROM customers WHERE customerid = :id', ['id' => $d['customerid']])->fetchColumn();
        if ($customer === false) {
            throw new DtFail('The selected customer does not exist.', false, 'customerid');
        }
        $customer = (string)$customer;

        /* Every quoted livestock item must exist. */
        $ids = [];
        foreach ($d['lines'] as $l) {
            $ids[$l['livestockid']] = true;
        }
        $ids    = array_keys($ids);
        $marks  = [];
        $params = [];
        foreach ($ids as $k => $id) {
            $marks[]          = ':i' . $k;
            $params['i' . $k] = $id;
        }
        $found = [];
        foreach (dt_q($pdo, "SELECT `{$s['id']}` FROM `{$s['table']}` WHERE `{$s['id']}` IN (" . implode(', ', $marks) . ')', $params)->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $found[(int)$id] = true;
        }
        foreach ($d['lines'] as $k => $l) {
            if (!isset($found[$l['livestockid']])) {
                throw new DtFail('Line ' . ($k + 1) . ': the selected livestock item does not exist.', false, 'lines:' . ($k + 1) . ':livestock');
            }
        }

        dt_q(
            $pdo,
            "INSERT INTO `{$p['table']}` (`{$p['customerid']}`, `{$p['date']}`, `{$p['validuntil']}`, `{$p['reference']}`, `{$p['total']}`, `{$p['status']}`, `{$p['note']}`)
             VALUES (:cus, :dt, :vu, :ref, :tot, :st, :nt)",
            [
                'cus' => $d['customerid'],
                'dt'  => $d['date'],
                'vu'  => $d['validuntil'],
                'ref' => $d['reference'],
                'tot' => dt_minor_to_decimal($d['total'], 2),
                'st'  => $d['status'],
                'nt'  => $d['note'],
            ]
        );
        $quotationId = (int)$pdo->lastInsertId();

        $ins = $pdo->prepare(
            "INSERT INTO `{$i['table']}` (`{$i['quotationid']}`, `{$i['livestockid']}`, `{$i['quantity']}`, `{$i['priceeach']}`, `{$i['linetotal']}`)
             VALUES (:q, :l, :n, :u, :lt)"
        );
        foreach ($d['lines'] as $l) {
            $ins->execute([
                'q'  => $quotationId,
                'l'  => $l['livestockid'],
                'n'  => $l['qty'],
                'u'  => dt_minor_to_decimal($l['price'], 2),
                'lt' => dt_minor_to_decimal($l['total'], 2),
            ]);
        }

        dt_log_quotation($pdo, 'Add', 'Quotation added: #' . $quotationId . ' ' . $customer);

        return ['success' => true, 'message' => 'Quotation #' . $quotationId . ' saved.', 'quotationid' => $quotationId];
    });
}

/** Replaced by the Walk-in version above (not called, delete it when you want). */
function dt_act_quotationsave_prev(PDO $pdo): array
{
    $d = dt_read_quotation_input();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        $p = BF_QUOTATIONS;
        $i = BF_QUOTATIONITEMS;
        $s = BF_LIVESTOCK;

        $customer = dt_q($pdo, 'SELECT name FROM customers WHERE customerid = :id', ['id' => $d['customerid']])->fetchColumn();
        if ($customer === false) {
            throw new DtFail('The selected customer does not exist.', false, 'customerid');
        }
        $customer = (string)$customer;

        /* Every quoted livestock item must exist. */
        $ids = [];
        foreach ($d['lines'] as $l) {
            $ids[$l['livestockid']] = true;
        }
        $ids    = array_keys($ids);
        $marks  = [];
        $params = [];
        foreach ($ids as $k => $id) {
            $marks[]          = ':i' . $k;
            $params['i' . $k] = $id;
        }
        $found = [];
        foreach (dt_q($pdo, "SELECT `{$s['id']}` FROM `{$s['table']}` WHERE `{$s['id']}` IN (" . implode(', ', $marks) . ')', $params)->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $found[(int)$id] = true;
        }
        foreach ($d['lines'] as $k => $l) {
            if (!isset($found[$l['livestockid']])) {
                throw new DtFail('Line ' . ($k + 1) . ': the selected livestock item does not exist.', false, 'lines:' . ($k + 1) . ':livestock');
            }
        }

        dt_q(
            $pdo,
            "INSERT INTO `{$p['table']}` (`{$p['customerid']}`, `{$p['date']}`, `{$p['validuntil']}`, `{$p['reference']}`, `{$p['total']}`, `{$p['status']}`, `{$p['note']}`)
             VALUES (:cus, :dt, :vu, :ref, :tot, :st, :nt)",
            [
                'cus' => $d['customerid'],
                'dt'  => $d['date'],
                'vu'  => $d['validuntil'],
                'ref' => $d['reference'],
                'tot' => dt_minor_to_decimal($d['total'], 2),
                'st'  => $d['status'],
                'nt'  => $d['note'],
            ]
        );
        $quotationId = (int)$pdo->lastInsertId();

        $ins = $pdo->prepare(
            "INSERT INTO `{$i['table']}` (`{$i['quotationid']}`, `{$i['livestockid']}`, `{$i['quantity']}`, `{$i['priceeach']}`, `{$i['linetotal']}`)
             VALUES (:q, :l, :n, :u, :lt)"
        );
        foreach ($d['lines'] as $l) {
            $ins->execute([
                'q'  => $quotationId,
                'l'  => $l['livestockid'],
                'n'  => $l['qty'],
                'u'  => dt_minor_to_decimal($l['price'], 2),
                'lt' => dt_minor_to_decimal($l['total'], 2),
            ]);
        }

        dt_log_quotation($pdo, 'Add', 'Quotation added: #' . $quotationId . ' ' . $customer);

        return ['success' => true, 'message' => 'Quotation #' . $quotationId . ' saved.', 'quotationid' => $quotationId];
    });
}

/**
 * Sales list: every invoice (newest first) with its customer name and the totals computed in SQL.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 */
function dt_act_saleslist(PDO $pdo): array
{
    $out = [];
    header('Cache-Control: no-store');
    foreach (dt_q($pdo, dt_sale_sql('ORDER BY i.invoicedate DESC, i.invoiceid DESC'))->fetchAll() as $row) {
        $out[] = dt_sale_row($row);
    }

    return ['success' => true, 'data' => $out];
}

/**
 * One invoice with its lines, returns (with their lines) and refunds.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When the invoice does not exist.
 */
function dt_act_saleget(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['invoiceid'] ?? 0));
    $row = dt_q($pdo, dt_sale_sql('WHERE i.invoiceid = :id'), ['id' => $id])->fetch();
    if (!is_array($row)) {
        throw new DtFail('Invoice not found.');
    }

    $it = BF_INVOICEITEMS;
    $ri = BF_SALERETURNITEMS;
    $l  = BF_LIVESTOCK;
    $rt = BF_SALERETURNS;
    $rf = BF_SALEREFUNDS;

    $lines = [];
    foreach (dt_q(
        $pdo,
        "SELECT x.`{$it['id']}` AS invoiceitemid, x.`{$it['itemtype']}` AS itemtype, x.`{$it['quantity']}` AS quantity,
                x.`{$it['priceeach']}` AS priceeach, x.`{$it['linetotal']}` AS linetotal,
                lv.`{$l['name']}` AS livestockname, lv.`{$l['type']}` AS livestocktype, p.productname AS productname,
                COALESCE((SELECT SUM(q.`{$ri['quantity']}`) FROM `{$ri['table']}` q WHERE q.`{$ri['invoiceitemid']}` = x.`{$it['id']}`), 0) AS returnedqty
           FROM `{$it['table']}` x
      LEFT JOIN `{$l['table']}` lv ON lv.`{$l['id']}` = x.`{$it['livestockid']}`
      LEFT JOIN products p ON p.productid = x.`{$it['productid']}`
          WHERE x.`{$it['invoiceid']}` = :id
          ORDER BY x.`{$it['id']}` ASC",
        ['id' => $id]
    )->fetchAll() as $r) {
        $isLivestock = (string)$r['itemtype'] === 'Livestock';
        $quantity    = (int)$r['quantity'];
        $returnedQty = (int)$r['returnedqty'];
        $lines[]     = [
            'invoiceitemid' => (int)$r['invoiceitemid'],
            'itemtype'      => (string)$r['itemtype'],
            'name'          => $isLivestock ? (string)($r['livestockname'] ?? '') : (string)($r['productname'] ?? ''),
            'type'          => $isLivestock ? (string)($r['livestocktype'] ?? '') : 'Product',
            'quantity'      => $quantity,
            'returnedqty'   => $returnedQty,
            'returnable'    => $isLivestock ? max(0, $quantity - $returnedQty) : 0,
            'priceeach'  => dt_signed_decimal(dt_sum_to_minor((string)$r['priceeach'])),
            'linetotal'     => dt_signed_decimal(dt_sum_to_minor((string)$r['linetotal'])),
        ];
    }

    $returns = [];
    foreach (dt_q(
        $pdo,
        "SELECT `{$rt['id']}` AS returnid, `{$rt['date']}` AS returndate, `{$rt['total']}` AS totalamount, `{$rt['note']}` AS note
           FROM `{$rt['table']}` WHERE `{$rt['invoiceid']}` = :id
          ORDER BY `{$rt['date']}` ASC, `{$rt['id']}` ASC",
        ['id' => $id]
    )->fetchAll() as $r) {
        $returns[(int)$r['returnid']] = [
            'returnid'    => (int)$r['returnid'],
            'returndate'  => (string)$r['returndate'],
            'totalamount' => dt_signed_decimal(dt_sum_to_minor((string)$r['totalamount'])),
            'note'        => (string)($r['note'] ?? ''),
            'items'       => [],
        ];
    }
    foreach (dt_q(
        $pdo,
        "SELECT q.`{$ri['returnid']}` AS returnid, q.`{$ri['quantity']}` AS quantity, lv.`{$l['name']}` AS name
           FROM `{$ri['table']}` q
     INNER JOIN `{$rt['table']}` r ON r.`{$rt['id']}` = q.`{$ri['returnid']}`
      LEFT JOIN `{$l['table']}` lv ON lv.`{$l['id']}` = q.`{$ri['livestockid']}`
          WHERE r.`{$rt['invoiceid']}` = :id
          ORDER BY q.`{$ri['id']}` ASC",
        ['id' => $id]
    )->fetchAll() as $r) {
        $rid = (int)$r['returnid'];
        if (isset($returns[$rid])) {
            $returns[$rid]['items'][] = ['name' => (string)($r['name'] ?? ''), 'quantity' => (int)$r['quantity']];
        }
    }

    $refunds = [];
    foreach (dt_q(
        $pdo,
        "SELECT f.`{$rf['id']}` AS refundid, f.`{$rf['returnid']}` AS returnid, f.`{$rf['date']}` AS refunddate,
                f.`{$rf['amount']}` AS amount, f.`{$rf['note']}` AS note, a.code AS code, a.accountname AS accountname
           FROM `{$rf['table']}` f
      LEFT JOIN accounts a ON a.accountid = f.`{$rf['accountid']}`
          WHERE f.`{$rf['invoiceid']}` = :id
          ORDER BY f.`{$rf['date']}` ASC, f.`{$rf['id']}` ASC",
        ['id' => $id]
    )->fetchAll() as $r) {
        $refunds[] = [
            'refundid'   => (int)$r['refundid'],
            'returnid'   => $r['returnid'] === null ? 0 : (int)$r['returnid'],
            'refunddate' => (string)$r['refunddate'],
            'amount'     => dt_signed_decimal(dt_sum_to_minor((string)$r['amount'])),
            'account'    => trim((string)($r['code'] ?? '') . ' ' . (string)($r['accountname'] ?? '')),
            'note'       => (string)($r['note'] ?? ''),
        ];
    }

    return ['success' => true, 'data' => [
        'invoice' => dt_sale_row($row),
        'lines'   => $lines,
        'returns' => array_values($returns),
        'refunds' => $refunds,
    ]];
}

/**
 * Create a sale return: header and lines, put the animals back into stock (one transaction).
 * Lock order: the invoice, then the livestock rows in ascending id order. A return does not move money.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On invalid input or a broken rule.
 */
function dt_act_returnsave(PDO $pdo): array
{
    $d = dt_read_return_input();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        $r  = BF_SALERETURNS;
        $ri = BF_SALERETURNITEMS;
        $it = BF_INVOICEITEMS;
        $s  = BF_LIVESTOCK;

        /* a. Lock the invoice. */
        $invoice = dt_lock_invoice($pdo, $d['invoiceid'], 'invoiceid');
        if ($d['date'] < (string)$invoice['invoicedate']) {
            throw new DtFail('Return date cannot be before the invoice date.', false, 'returndate');
        }

        /* b. The livestock lines of this invoice (the only lines that can be returned). */
        $invoiceLines = [];
        foreach (dt_q(
            $pdo,
            "SELECT `{$it['id']}` AS invoiceitemid, `{$it['livestockid']}` AS livestockid, `{$it['quantity']}` AS quantity, `{$it['priceeach']}` AS priceeach
               FROM `{$it['table']}` WHERE `{$it['invoiceid']}` = :id AND `{$it['itemtype']}` = 'Livestock'",
            ['id' => $d['invoiceid']]
        )->fetchAll() as $row) {
            $invoiceLines[(int)$row['invoiceitemid']] = $row;
        }

        $lockIds = [];
        foreach ($d['lines'] as $l) {
            if ($l['qty'] <= 0) {
                continue;
            }
            if (!isset($invoiceLines[$l['itemid']])) {
                throw new DtFail('Line ' . $l['n'] . ': the invoice line does not exist.', false, 'lines:' . $l['n'] . ':quantity');
            }
            $lockIds[(int)$invoiceLines[$l['itemid']]['livestockid']] = true;
        }

        /* c. Lock the affected livestock rows in ascending id order. */
        $lockIds = array_keys($lockIds);
        sort($lockIds);
        $animals = [];
        foreach ($lockIds as $lid) {
            $animals[$lid] = dt_lock_livestock($pdo, $lid);
        }

        /* d. Recompute everything on the server in minor units (the price always comes from the invoice line). */
        $total   = 0;
        $running = [];
        $added   = [];
        $rows    = [];
        foreach ($d['lines'] as $l) {
            if ($l['qty'] <= 0) {
                continue;
            }
            $line    = $invoiceLines[$l['itemid']];
            $lid     = (int)$line['livestockid'];
            $already = (int)dt_q(
                $pdo,
                "SELECT COALESCE(SUM(`{$ri['quantity']}`), 0) FROM `{$ri['table']}` WHERE `{$ri['invoiceitemid']}` = :id",
                ['id' => $l['itemid']]
            )->fetchColumn();
            $returnable = (int)$line['quantity'] - $already;
            if ($l['qty'] > $returnable) {
                throw new DtFail('Line ' . $l['n'] . ': only ' . number_format(max(0, $returnable)) . ' can be returned.', false, 'lines:' . $l['n'] . ':quantity');
            }

            $running[$lid] = ($running[$lid] ?? (int)$animals[$lid]['stock']) + $l['qty'];
            if ($running[$lid] > DT_MAX_STOCK) {
                throw new DtFail('Cannot return: ' . $animals[$lid]['name'] . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', false, 'lines:' . $l['n'] . ':quantity');
            }
            $added[$lid] = ($added[$lid] ?? 0) + $l['qty'];

            $price     = dt_decimal_to_minor((string)$line['priceeach'], 2);
            $lineTotal = dt_return_scaled_v4($pdo, $d['invoiceid'], $l['qty'] * $price);
            $total    += $lineTotal;
            if ($total > DT_MAX_TOTAL_MINOR) {
                throw new DtFail('The return total is too large.', false, 'lines');
            }
            $rows[] = ['itemid' => $l['itemid'], 'livestockid' => $lid, 'qty' => $l['qty'], 'price' => $price, 'total' => $lineTotal];
        }

        /* e. Return header and its lines. */
        dt_q(
            $pdo,
            "INSERT INTO `{$r['table']}` (`{$r['invoiceid']}`, `{$r['customerid']}`, `{$r['date']}`, `{$r['total']}`, `{$r['note']}`)
             VALUES (:inv, :cus, :dt, :tot, :nt)",
            [
                'inv' => $d['invoiceid'],
                'cus' => (int)$invoice['customerid'],
                'dt'  => $d['date'],
                'tot' => dt_minor_to_decimal($total, 2),
                'nt'  => $d['note'],
            ]
        );
        $returnId = (int)$pdo->lastInsertId();

        foreach ($rows as $row) {
            dt_q(
                $pdo,
                "INSERT INTO `{$ri['table']}` (`{$ri['returnid']}`, `{$ri['invoiceitemid']}`, `{$ri['livestockid']}`, `{$ri['quantity']}`, `{$ri['priceeach']}`, `{$ri['linetotal']}`)
                 VALUES (:r, :ii, :l, :q, :u, :lt)",
                [
                    'r'  => $returnId,
                    'ii' => $row['itemid'],
                    'l'  => $row['livestockid'],
                    'q'  => $row['qty'],
                    'u'  => dt_minor_to_decimal($row['price'], 2),
                    'lt' => dt_minor_to_decimal($row['total'], 2),
                ]
            );
        }

        /* f. Stock: the animals go back (ascending id order, same order as the locks). */
        ksort($added);
        foreach ($added as $lid => $qty) {
            dt_q(
                $pdo,
                "UPDATE `{$s['table']}` SET `{$s['stock']}` = `{$s['stock']}` + :q WHERE `{$s['id']}` = :id",
                ['q' => $qty, 'id' => $lid]
            );
        }

        dt_post_return_journal($pdo, $d['invoiceid'], $returnId, $d['date'], (string)$invoice['customername'], $rows);

        dt_log_salereturn($pdo, 'Add', 'Return added: #' . $returnId . ' for invoice #' . $d['invoiceid'] . ' ' . (string)$invoice['customername']);

        return ['success' => true, 'message' => 'Return #' . $returnId . ' saved.', 'returnid' => $returnId];
    });
}

/**
 * Options for the refund modal: the invoice summary, its returns and the Assets sub-accounts that can pay (with their balance).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When the invoice does not exist.
 */
function dt_act_refundlookups(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['invoiceid'] ?? 0));
    $row = dt_q($pdo, dt_sale_sql('WHERE i.invoiceid = :id'), ['id' => $id])->fetch();
    if (!is_array($row)) {
        throw new DtFail('Invoice not found.');
    }
    $invoice = dt_sale_row($row);

    $rt      = BF_SALERETURNS;
    $returns = [];
    foreach (dt_q(
        $pdo,
        "SELECT `{$rt['id']}` AS returnid, `{$rt['date']}` AS returndate, `{$rt['total']}` AS totalamount
           FROM `{$rt['table']}` WHERE `{$rt['invoiceid']}` = :id ORDER BY `{$rt['date']}` ASC, `{$rt['id']}` ASC",
        ['id' => $id]
    )->fetchAll() as $r) {
        $returns[] = [
            'returnid'    => (int)$r['returnid'],
            'returndate'  => (string)$r['returndate'],
            'totalamount' => dt_signed_decimal(dt_sum_to_minor((string)$r['totalamount'])),
        ];
    }

    $rows = dt_q(
        $pdo,
        "SELECT accountid, code, accountname FROM accounts WHERE accounttype = 'Assets' AND status = 'ON' AND parentaccountid IS NOT NULL"
    )->fetchAll();
    usort($rows, static fn (array $a, array $b): int => strnatcmp((string)$a['code'], (string)$b['code']));
    $balances = dt_account_balances($pdo);
    $accounts = [];
    foreach ($rows as $r) {
        $accounts[] = [
            'accountid'   => (int)$r['accountid'],
            'code'        => (string)$r['code'],
            'accountname' => (string)$r['accountname'],
            'balance'     => dt_signed_decimal($balances[(int)$r['accountid']] ?? 0),
        ];
    }

    return ['success' => true, 'data' => [
        'invoice'  => [
            'invoiceid'    => $invoice['invoiceid'],
            'invoicedate'  => $invoice['invoicedate'],
            'customername' => $invoice['customername'],
            'paid'         => $invoice['paid'],
            'refunded'     => $invoice['refunded'],
            'refundable'   => $invoice['refundable'],
        ],
        'returns'  => $returns,
        'accounts' => $accounts,
    ]];
}

/**
 * Create a sale refund (one transaction). Lock order: the invoice, then the paying account.
 * The amount cannot pass (paid - refunds already made) or the balance of the account, recomputed inside the transaction.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On invalid input or a broken rule.
 */
function dt_act_refundsave(PDO $pdo): array
{
    $d = dt_read_refund_input();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        $f  = BF_SALEREFUNDS;
        $rt = BF_SALERETURNS;

        /* a. Lock the invoice. */
        $invoice = dt_lock_invoice($pdo, $d['invoiceid'], 'invoiceid');
        if ($d['date'] < (string)$invoice['invoicedate']) {
            throw new DtFail('Refund date cannot be before the invoice date.', false, 'refunddate');
        }

        if ($d['returnid'] > 0) {
            $belongs = (int)dt_q(
                $pdo,
                "SELECT COUNT(*) FROM `{$rt['table']}` WHERE `{$rt['id']}` = :r AND `{$rt['invoiceid']}` = :i",
                ['r' => $d['returnid'], 'i' => $d['invoiceid']]
            )->fetchColumn();
            if ($belongs === 0) {
                throw new DtFail('The selected return does not belong to this invoice.', false, 'returnid');
            }
        }

        $account = dt_q($pdo, 'SELECT accounttype, code, accountname FROM accounts WHERE accountid = :id', ['id' => $d['accountid']])->fetch();
        if (!is_array($account)) {
            throw new DtFail('The selected account does not exist.', false, 'accountid');
        }
        if ((string)$account['accounttype'] !== 'Assets') {
            throw new DtFail('The paying account must be an Assets account.', false, 'accountid');
        }
        $accountLabel = (string)$account['code'] . ' ' . (string)$account['accountname'];

        /* b. Lock the paying account. */
        dt_lock_accounts($pdo, [$d['accountid']]);

        /* c. Paid minus refunds already made. */
        $paid = dt_sum_to_minor((string)$invoice['paidamount']);
        if ($paid <= 0) {
            throw new DtFail('Nothing was paid on this invoice.', false, 'amount');
        }
        $refunded   = dt_sum_to_minor((string)dt_q(
            $pdo,
            "SELECT COALESCE(SUM(`{$f['amount']}`), 0) FROM `{$f['table']}` WHERE `{$f['invoiceid']}` = :id",
            ['id' => $d['invoiceid']]
        )->fetchColumn());
        $refundable = max(0, $paid - $refunded);
        if ($d['amount'] > $refundable) {
            throw new DtFail('Refund cannot be more than ' . dt_format_minor($refundable) . ' (paid minus refunds already made).', false, 'amount');
        }

        /* d. Balance rule: recompute the balance of the account inside this transaction. */
        $available = dt_account_balances($pdo, $d['accountid'])[$d['accountid']] ?? 0;
        if ($d['amount'] > $available) {
            throw new DtFail(
                'Insufficient balance in ' . $accountLabel . ': available ' . dt_format_minor($available) . ', required ' . dt_format_minor($d['amount']) . '.',
                false,
                'amount'
            );
        }

        dt_q(
            $pdo,
            "INSERT INTO `{$f['table']}` (`{$f['invoiceid']}`, `{$f['returnid']}`, `{$f['customerid']}`, `{$f['accountid']}`, `{$f['amount']}`, `{$f['date']}`, `{$f['note']}`)
             VALUES (:inv, :ret, :cus, :acc, :amt, :dt, :nt)",
            [
                'inv' => $d['invoiceid'],
                'ret' => $d['returnid'] > 0 ? $d['returnid'] : null,
                'cus' => (int)$invoice['customerid'],
                'acc' => $d['accountid'],
                'amt' => dt_minor_to_decimal($d['amount'], 2),
                'dt'  => $d['date'],
                'nt'  => $d['note'],
            ]
        );
        $refundId = (int)$pdo->lastInsertId();

        dt_post_refund_journal($pdo, $d['invoiceid'], $refundId, $d['date'], (string)$invoice['customername'], $d['amount'], $d['accountid']);

        dt_log_salerefund($pdo, 'Add', 'Refund added: #' . $refundId . ' for invoice #' . $d['invoiceid'] . ' ' . (string)$invoice['customername']);

        return ['success' => true, 'message' => 'Refund #' . $refundId . ' saved.', 'refundid' => $refundId];
    });
}

/**
 * Delete a wrong invoice and reverse everything it did (one transaction).
 * Lock order: the invoice, the livestock rows (ascending id), then the accounts (ascending id).
 * Stock back = animals sold minus animals already returned (the returns already put theirs back).
 * Removes refunds, returns and their lines, the automatic receipt, the invoice lines and the invoice.
 * Blocked when the invoice has product lines, receipts entered on the Receipts page,
 * or when removing its receipt would make the receiving account balance negative.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When not found or blocked.
 */
function dt_act_invoicedelete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['invoiceid'] ?? 0));

    return dt_transaction(static function (PDO $pdo) use ($id): array {
        $v  = BF_INVOICES;
        $it = BF_INVOICEITEMS;
        $r  = BF_SALERETURNS;
        $ri = BF_SALERETURNITEMS;
        $f  = BF_SALEREFUNDS;
        $rc = BF_RECEIPTS;
        $s  = BF_LIVESTOCK;

        /* a. Lock the invoice. */
        $invoice = dt_lock_invoice($pdo, $id, 'invoiceid');

        /* b. Receipts: only the automatic receipt of this page can be removed with the invoice. */
        $receiptAccounts = [];
        $hasReceipts     = true;
        try {
            foreach (dt_q(
                $pdo,
                "SELECT `{$rc['accountid']}` AS accountid, `{$rc['note']}` AS note FROM `{$rc['table']}` WHERE `{$rc['invoiceid']}` = :id",
                ['id' => $id]
            )->fetchAll() as $row) {
                if ((string)($row['note'] ?? '') !== BF_RECEIPT_NOTE) {
                    throw new DtFail('Cannot delete invoice #' . $id . ': it has receipts entered on the Receipts page. Delete those receipts first.', true);
                }
                $receiptAccounts[(int)$row['accountid']] = true;
            }
        } catch (PDOException $e) {
            if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
                throw $e;
            }
            dt_log_error('[livestock invoicedelete] skipped ' . $rc['table'] . ': ' . dt_describe_throwable($e));
            $hasReceipts = false;
        }

        /* c. Animals sold minus animals already returned, per livestock item. */
        $back = [];
        foreach (dt_q(
            $pdo,
            "SELECT `{$it['itemtype']}` AS itemtype, `{$it['livestockid']}` AS livestockid, `{$it['quantity']}` AS quantity
               FROM `{$it['table']}` WHERE `{$it['invoiceid']}` = :id",
            ['id' => $id]
        )->fetchAll() as $row) {
            if ((string)$row['itemtype'] !== 'Livestock') {
                throw new DtFail('Cannot delete invoice #' . $id . ': it has product lines.', true);
            }
            $lid        = (int)$row['livestockid'];
            $back[$lid] = ($back[$lid] ?? 0) + (int)$row['quantity'];
        }
        foreach (dt_q(
            $pdo,
            "SELECT q.`{$ri['livestockid']}` AS livestockid, SUM(q.`{$ri['quantity']}`) AS qty
               FROM `{$ri['table']}` q INNER JOIN `{$r['table']}` r ON r.`{$r['id']}` = q.`{$ri['returnid']}`
              WHERE r.`{$r['invoiceid']}` = :id GROUP BY q.`{$ri['livestockid']}`",
            ['id' => $id]
        )->fetchAll() as $row) {
            $lid        = (int)$row['livestockid'];
            $back[$lid] = ($back[$lid] ?? 0) - (int)$row['qty'];
        }

        /* d. Lock the livestock rows in ascending id order and put the animals back. */
        ksort($back);
        foreach ($back as $lid => $qty) {
            $animal = dt_lock_livestock($pdo, (int)$lid);
            $qty    = max(0, (int)$qty);
            if ($qty <= 0) {
                continue;
            }
            if ((int)$animal['stock'] + $qty > DT_MAX_STOCK) {
                throw new DtFail('Cannot delete: ' . $animal['name'] . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', true);
            }
            dt_q(
                $pdo,
                "UPDATE `{$s['table']}` SET `{$s['stock']}` = `{$s['stock']}` + :q WHERE `{$s['id']}` = :id",
                ['q' => $qty, 'id' => (int)$lid]
            );
        }

        /* e. Lock the accounts of the receipt and of the refunds, ascending ids. */
        $accountIds = array_keys($receiptAccounts);
        foreach (dt_q(
            $pdo,
            "SELECT DISTINCT `{$f['accountid']}` FROM `{$f['table']}` WHERE `{$f['invoiceid']}` = :id",
            ['id' => $id]
        )->fetchAll(PDO::FETCH_COLUMN) as $aid) {
            $accountIds[] = (int)$aid;
        }
        dt_lock_accounts($pdo, $accountIds);

        /* e2. Journal entries of the returns and refunds of this invoice go first. */
        foreach (dt_q($pdo, "SELECT `{$r['id']}` FROM `{$r['table']}` WHERE `{$r['invoiceid']}` = :id", ['id' => $id])->fetchAll(PDO::FETCH_COLUMN) as $rid) {
            dt_journal_delete($pdo, 'salereturn', (int)$rid);
        }
        foreach (dt_q($pdo, "SELECT `{$f['id']}` FROM `{$f['table']}` WHERE `{$f['invoiceid']}` = :id", ['id' => $id])->fetchAll(PDO::FETCH_COLUMN) as $fid) {
            dt_journal_delete($pdo, 'salerefund', (int)$fid);
        }

        /* f. Delete: refunds, return lines, returns, receipts, invoice lines, invoice. */
        dt_q($pdo, "DELETE FROM `{$f['table']}` WHERE `{$f['invoiceid']}` = :id", ['id' => $id]);
        dt_q(
            $pdo,
            "DELETE FROM `{$ri['table']}` WHERE `{$ri['returnid']}` IN (SELECT `{$r['id']}` FROM `{$r['table']}` WHERE `{$r['invoiceid']}` = :id)",
            ['id' => $id]
        );
        dt_q($pdo, "DELETE FROM `{$r['table']}` WHERE `{$r['invoiceid']}` = :id", ['id' => $id]);
        if ($hasReceipts) {
            dt_q($pdo, "DELETE FROM `{$rc['table']}` WHERE `{$rc['invoiceid']}` = :id", ['id' => $id]);
        }
        dt_q($pdo, "DELETE FROM `{$it['table']}` WHERE `{$it['invoiceid']}` = :id", ['id' => $id]);
        dt_journal_delete($pdo, 'sale', $id);
        dt_q($pdo, 'DELETE FROM customerdepositusages WHERE invoiceid = :id', ['id' => $id]);
        dt_q($pdo, "DELETE FROM `{$v['table']}` WHERE `{$v['id']}` = :id", ['id' => $id]);

        /* g. Balance rule: removing the receipt must not make the receiving account negative. */
        foreach (array_keys($receiptAccounts) as $aid) {
            if ($aid <= 0) {
                continue;
            }
            $balance = dt_account_balances($pdo, $aid)[$aid] ?? 0;
            if ($balance < 0) {
                $acc   = dt_q($pdo, 'SELECT code, accountname FROM accounts WHERE accountid = :id', ['id' => $aid])->fetch();
                $label = is_array($acc) ? (string)$acc['code'] . ' ' . (string)$acc['accountname'] : '#' . $aid;
                throw new DtFail('Cannot delete: the money of this invoice was already spent. The balance of ' . $label . ' would be ' . dt_format_minor($balance) . '.', true);
            }
        }

        dt_log_sale($pdo, 'Delete', 'Sale deleted: #' . $id . ' ' . (string)$invoice['customername']);

        return ['success' => true, 'message' => 'Invoice #' . $id . ' deleted.'];
    });
}

/**
 * Livestock adjustments: journal source type (journalentries.sourcetype, 15 characters).
 */
const DT_JOURNAL_LADJ = 'livestockadjust';

/**
 * Read and validate the posted livestock adjustment (money in minor units).
 *
 * @return array<string,mixed> Clean fields.
 *
 * @throws DtFail On invalid input.
 */
function dt_ladj_read(): array
{
    $id      = max(0, (int)($_POST['adjustmentid'] ?? 0));
    $lid     = max(0, (int)($_POST['livestockid'] ?? 0));
    $type    = trim((string)($_POST['adjustmenttype'] ?? ''));
    $rawQty  = trim((string)($_POST['quantity'] ?? ''));
    $rawDate = trim((string)($_POST['adjustmentdate'] ?? ''));
    $rawCost = trim((string)($_POST['costeach'] ?? ''));
    $reason  = trim((string)($_POST['reason'] ?? ''));
    $note    = trim((string)($_POST['note'] ?? ''));
    $inv     = max(0, (int)($_POST['inventoryaccountid'] ?? 0));
    $ctr     = max(0, (int)($_POST['counteraccountid'] ?? 0));

    if ($lid <= 0) {
        throw new DtFail('Select a livestock item.', false, 'livestockid');
    }
    if (!in_array($type, ['Increase', 'Decrease'], true)) {
        throw new DtFail('Select the adjustment type.', false, 'adjustmenttype');
    }
    $date = dt_parse_date($rawDate, 'Adjustment date must be a valid date.', 'adjustmentdate');
    if (!preg_match('/^\d{1,' . DT_QTY_INT_DIGITS . '}$/D', $rawQty) || (int)$rawQty <= 0) {
        throw new DtFail('Quantity must be a whole number greater than 0.', false, 'quantity');
    }
    $each = 0;
    if ($type === 'Increase') {
        $each = dt_parse_decimal($rawCost === '' ? '0' : $rawCost, DT_PRICE_INT_DIGITS, DT_PRICE_SCALE, false, 'Cost each must be 0 or more, with up to 2 decimals.', 'costeach');
    }
    if ($reason === '' || mb_strlen($reason) > 100) {
        throw new DtFail('Reason is required (maximum 100 characters).', false, 'reason');
    }
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('Note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }

    return [
        'id' => $id, 'livestockid' => $lid, 'type' => $type, 'qty' => (int)$rawQty, 'each' => $each, 'date' => $date,
        'reason' => $reason, 'note' => $note === '' ? null : $note, 'inv' => $inv, 'ctr' => $ctr,
    ];
}

/** Adjustments list: newest first. */
function dt_act_ladjlist(PDO $pdo): array
{
    $s   = BF_LIVESTOCK;
    $out = [];
    header('Cache-Control: no-store');
    foreach (dt_q(
        $pdo,
        "SELECT a.livestockadjustmentid AS id, a.adjustmentdate, a.adjustmenttype, a.quantity, a.costeach, a.totalcost, a.reason,
                COALESCE(l.`{$s['name']}`, '') AS name
           FROM livestockadjustments a LEFT JOIN `{$s['table']}` l ON l.`{$s['id']}` = a.livestockid
          ORDER BY a.adjustmentdate DESC, a.livestockadjustmentid DESC"
    )->fetchAll() as $r) {
        $out[] = [
            'id'             => (int)$r['id'],
            'adjustmentdate' => (string)$r['adjustmentdate'],
            'name'           => (string)$r['name'],
            'adjustmenttype' => (string)$r['adjustmenttype'],
            'quantity'       => (int)$r['quantity'],
            'costeach'       => dt_signed_decimal(dt_sum_to_minor((string)$r['costeach'])),
            'totalcost'      => dt_signed_decimal(dt_sum_to_minor((string)$r['totalcost'])),
            'reason'         => (string)$r['reason'],
        ];
    }

    return ['success' => true, 'data' => $out];
}

/** One adjustment, to fill the form in edit mode. */
function dt_act_ladjget(PDO $pdo): array
{
    $id = max(0, (int)($_POST['adjustmentid'] ?? 0));
    $a  = dt_q($pdo, 'SELECT * FROM livestockadjustments WHERE livestockadjustmentid = :id', ['id' => $id])->fetch();
    if (!is_array($a)) {
        throw new DtFail('Adjustment not found.');
    }

    return ['success' => true, 'data' => [
        'adjustmentid'       => (int)$a['livestockadjustmentid'],
        'livestockid'        => (int)$a['livestockid'],
        'adjustmenttype'     => (string)$a['adjustmenttype'],
        'quantity'           => (int)$a['quantity'],
        'costeach'           => dt_signed_decimal(dt_sum_to_minor((string)$a['costeach'])),
        'adjustmentdate'     => (string)$a['adjustmentdate'],
        'reason'             => (string)$a['reason'],
        'note'               => (string)($a['note'] ?? ''),
        'inventoryaccountid' => (int)$a['inventoryaccountid'],
        'counteraccountid'   => (int)$a['counteraccountid'],
    ]];
}

/**
 * Save one adjustment (adjustmentid 0 = new, above 0 = edit): row, stock, cost each and journal entry in one transaction.
 * Lock order: the adjustment, then the livestock rows (old and new, ascending id).
 */
function dt_act_ladjsave(PDO $pdo): array
{
    $d = dt_ladj_read();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        $s  = BF_LIVESTOCK;
        $id = $d['id'];

        $oldLid = 0;
        $oldType = '';
        $oldQty = 0;
        if ($id > 0) {
            $old = dt_q($pdo, 'SELECT livestockid, adjustmenttype, quantity FROM livestockadjustments WHERE livestockadjustmentid = :id FOR UPDATE', ['id' => $id])->fetch();
            if (!is_array($old)) {
                throw new DtFail('Adjustment not found.', false, 'adjustmentid');
            }
            $oldLid  = (int)$old['livestockid'];
            $oldType = (string)$old['adjustmenttype'];
            $oldQty  = (int)$old['quantity'];
        }

        $ids = [$d['livestockid']];
        if ($oldLid > 0) {
            $ids[] = $oldLid;
        }
        $animals = dt_lock_livestock_set($pdo, $ids);

        $isInc = $d['type'] === 'Increase';
        $inv   = dt_pick_account($pdo, $d['inv'], 'inventory', true, 'Inventory account', 'inventoryaccountid');
        $ctr   = dt_pick_account($pdo, $d['ctr'], $isInc ? 'revenue' : 'cogs', true, $isInc ? 'Gain (Revenue) account' : 'Loss (Expense) account', 'counteraccountid');

        /* Stock: the old effect comes out first, then the new one goes in. */
        $stock = [];
        foreach ($animals as $k => $a) {
            $stock[$k] = (int)$a['stock'];
        }
        if ($oldLid > 0) {
            $stock[$oldLid] += $oldType === 'Increase' ? -$oldQty : $oldQty;
        }

        $lid     = $d['livestockid'];
        $name    = (string)$animals[$lid]['name'];
        $before  = $stock[$lid];
        $newCost = 0;
        if ($isInc) {
            $eachMinor    = $d['each'];
            $stock[$lid] += $d['qty'];
        } else {
            if ($d['qty'] > $before) {
                throw new DtFail('Not enough stock: only ' . number_format(max(0, $before)) . ' of ' . $name . ' available.', false, 'quantity');
            }
            $eachMinor    = dt_decimal_to_minor((string)$animals[$lid]['costeach'], 2);
            $stock[$lid] -= $d['qty'];
        }
        $totalMinor = $d['qty'] * $eachMinor;
        if ($totalMinor > DT_MAX_TOTAL_MINOR) {
            throw new DtFail('The adjustment total is too large.', false, 'quantity');
        }
        if ($isInc) {
            $newCost = dt_weighted_cost(max(0, $before), (string)$animals[$lid]['costeach'], $d['qty'], $totalMinor);
        }
        foreach ($stock as $k => $qty) {
            if ($qty < 0) {
                throw new DtFail('Cannot change: ' . number_format(-$qty) . ' animals of ' . $animals[$k]['name'] . ' were already sold or used.', false, 'quantity');
            }
            if ($qty > DT_MAX_STOCK) {
                throw new DtFail('Cannot save: ' . $animals[$k]['name'] . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', false, 'quantity');
            }
        }

        $row = [
            'l' => $lid, 't' => $d['type'], 'q' => $d['qty'], 'c' => dt_minor_to_decimal($eachMinor, 2), 'tc' => dt_minor_to_decimal($totalMinor, 2),
            'd' => $d['date'], 'r' => $d['reason'], 'i' => $inv, 'k' => $ctr, 'n' => $d['note'],
        ];
        if ($id > 0) {
            dt_q(
                $pdo,
                'UPDATE livestockadjustments SET livestockid = :l, adjustmenttype = :t, quantity = :q, costeach = :c, totalcost = :tc, adjustmentdate = :d,
                        reason = :r, inventoryaccountid = :i, counteraccountid = :k, note = :n WHERE livestockadjustmentid = :id',
                $row + ['id' => $id]
            );
            dt_journal_delete($pdo, DT_JOURNAL_LADJ, $id);
            $adjId = $id;
        } else {
            dt_q(
                $pdo,
                'INSERT INTO livestockadjustments (livestockid, adjustmenttype, quantity, costeach, totalcost, adjustmentdate, reason, inventoryaccountid, counteraccountid, note)
                 VALUES (:l, :t, :q, :c, :tc, :d, :r, :i, :k, :n)',
                $row
            );
            $adjId = (int)$pdo->lastInsertId();
        }

        /* Stock rows (ascending id order, same as the locks). An Increase also sets the weighted average cost each. */
        ksort($stock);
        foreach ($stock as $k => $qty) {
            if ($isInc && $k === $lid) {
                dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q, `{$s['cost']}` = :c WHERE `{$s['id']}` = :id", ['q' => $qty, 'c' => dt_minor_to_decimal($newCost, 2), 'id' => $k]);
            } else {
                dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q WHERE `{$s['id']}` = :id", ['q' => $qty, 'id' => $k]);
            }
        }

        /* Journal. Increase: Dr inventory, Cr gain. Decrease: Dr loss, Cr inventory. Nothing is posted when the total is 0. */
        if ($totalMinor > 0) {
            $lines = $isInc
                ? [['account' => $inv, 'debit' => $totalMinor, 'credit' => 0, 'skip' => 0], ['account' => $ctr, 'debit' => 0, 'credit' => $totalMinor, 'skip' => 0]]
                : [['account' => $ctr, 'debit' => $totalMinor, 'credit' => 0, 'skip' => 0], ['account' => $inv, 'debit' => 0, 'credit' => $totalMinor, 'skip' => 0]];
            dt_journal_post($pdo, DT_JOURNAL_LADJ, $adjId, $d['date'], 'Livestock adjustment #' . $adjId . ' ' . $name . ' (' . $d['type'] . ')', $lines);
        }

        dt_log_livestock($pdo, $id > 0 ? 'Update' : 'Add', ($id > 0 ? 'Livestock adjustment updated' : 'Livestock adjustment added') . ': #' . $adjId . ' ' . $name . ' ' . $d['type'] . ' ' . $d['qty']);

        return ['success' => true, 'message' => 'Adjustment #' . $adjId . ($id > 0 ? ' updated.' : ' saved.'), 'adjustmentid' => $adjId];
    });
}

/** Delete one adjustment: its stock effect is reversed and its journal entry removed. Blocked when the stock would go below 0. */
function dt_act_ladjdelete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['adjustmentid'] ?? 0));

    return dt_transaction(static function (PDO $pdo) use ($id): array {
        $s = BF_LIVESTOCK;
        $a = dt_q($pdo, 'SELECT livestockid, adjustmenttype, quantity FROM livestockadjustments WHERE livestockadjustmentid = :id FOR UPDATE', ['id' => $id])->fetch();
        if (!is_array($a)) {
            throw new DtFail('Adjustment not found.', false, 'adjustmentid');
        }
        $animal = dt_lock_livestock($pdo, (int)$a['livestockid']);
        $qty    = (int)$a['quantity'];
        $new    = (int)$animal['stock'] + ((string)$a['adjustmenttype'] === 'Increase' ? -$qty : $qty);
        if ($new < 0) {
            throw new DtFail('Cannot delete: ' . number_format(-$new) . ' animals of ' . $animal['name'] . ' were already sold or used.', true);
        }
        if ($new > DT_MAX_STOCK) {
            throw new DtFail('Cannot delete: ' . $animal['name'] . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', true);
        }
        dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q WHERE `{$s['id']}` = :id", ['q' => $new, 'id' => (int)$a['livestockid']]);
        dt_journal_delete($pdo, DT_JOURNAL_LADJ, $id);
        dt_q($pdo, 'DELETE FROM livestockadjustments WHERE livestockadjustmentid = :id', ['id' => $id]);
        dt_log_livestock($pdo, 'Delete', 'Livestock adjustment deleted: #' . $id . ' ' . $animal['name'] . ' ' . $a['adjustmenttype'] . ' ' . $qty);

        return ['success' => true, 'message' => 'Adjustment #' . $id . ' deleted.'];
    });
}

/**
 * Livestock expenses: journal source type (journalentries.sourcetype is varchar(20)).
 */
const DT_JOURNAL_LEXP    = 'livestockexpense';
const DT_LEXP_TYPES      = ['Medicine', 'Feed', 'Transport', 'Labour', 'Other'];
const DT_LEXP_TREATMENTS = ['Capitalize', 'Expense'];
const DT_MAX_PAYEE       = 100;  // fix here if livestockexpenses.payee is shorter
const DT_MAX_LEXP_DESC   = 255;  // fix here if livestockexpenses.description is shorter

/**
 * Read and validate the posted livestock expense (money in minor units).
 *
 * @return array<string,mixed> Clean fields.
 *
 * @throws DtFail On invalid input.
 */
function dt_lexp_read(): array
{
    $id        = max(0, (int)($_POST['expenseid'] ?? 0));
    $lid       = max(0, (int)($_POST['livestockid'] ?? 0));
    $rawDate   = trim((string)($_POST['expensedate'] ?? ''));
    $type      = trim((string)($_POST['expensetype'] ?? ''));
    $treatment = trim((string)($_POST['treatment'] ?? ''));
    $payee     = trim((string)($_POST['payee'] ?? ''));
    $desc      = trim((string)($_POST['description'] ?? ''));
    $rawAmount = trim((string)($_POST['amount'] ?? ''));
    $rawPaid   = trim((string)($_POST['paidamount'] ?? ''));
    $note      = trim((string)($_POST['note'] ?? ''));
    $acc       = max(0, (int)($_POST['paidfromaccountid'] ?? 0));
    $payable   = max(0, (int)($_POST['payableaccountid'] ?? 0));
    $debit     = max(0, (int)($_POST['debitaccountid'] ?? 0));

    if ($lid <= 0) {
        throw new DtFail('Select a livestock item.', false, 'livestockid');
    }
    $date = dt_parse_date($rawDate, 'Expense date must be a valid date.', 'expensedate');
    if (!in_array($type, DT_LEXP_TYPES, true)) {
        throw new DtFail('Select the expense type.', false, 'expensetype');
    }
    if (!in_array($treatment, DT_LEXP_TREATMENTS, true)) {
        throw new DtFail('Select the treatment (Capitalize or Expense).', false, 'treatment');
    }
    if (mb_strlen($payee) > DT_MAX_PAYEE) {
        throw new DtFail('Payee is too long (maximum ' . DT_MAX_PAYEE . ' characters).', false, 'payee');
    }
    if (mb_strlen($desc) > DT_MAX_LEXP_DESC) {
        throw new DtFail('Description is too long (maximum ' . DT_MAX_LEXP_DESC . ' characters).', false, 'description');
    }
    if (mb_strlen($note) > DT_MAX_NOTE) {
        throw new DtFail('Note is too long (maximum ' . DT_MAX_NOTE . ' characters).', false, 'note');
    }
    $amount = dt_parse_decimal($rawAmount, DT_TOTAL_INT_DIGITS, 2, true, 'Amount must be greater than 0, with up to 2 decimals.', 'amount');
    $paid   = dt_parse_decimal($rawPaid === '' ? '0' : $rawPaid, DT_TOTAL_INT_DIGITS, 2, false, 'Paid amount must be 0 or more, with up to 2 decimals.', 'paidamount');
    if ($paid > $amount) {
        throw new DtFail('Paid amount cannot be more than the amount.', false, 'paidamount');
    }
    if ($paid > 0 && $acc <= 0) {
        throw new DtFail('Select the account the payment came from.', false, 'paidfromaccountid');
    }

    return [
        'id' => $id, 'livestockid' => $lid, 'date' => $date, 'expensetype' => $type, 'treatment' => $treatment,
        'payee' => $payee, 'description' => $desc, 'note' => $note, 'amount' => $amount, 'paid' => $paid,
        'accountid' => $paid > 0 ? $acc : 0, 'payable' => $payable, 'debit' => $debit,
    ];
}

/**
 * Take a capitalized amount out of a cost each (by value: stock x cost - amount, spread over the animals on hand, half up).
 * Nothing changes when there is no stock left.
 */
function dt_lexp_uncapitalize(int $stock, int $costMinor, int $capMinor): int
{
    if ($stock <= 0 || $capMinor <= 0) {
        return $costMinor;
    }
    $value = max(0, $stock * $costMinor - $capMinor);

    return intdiv(2 * $value + $stock, 2 * $stock);
}

/** Expenses list: newest first. */
function dt_act_lexplist(PDO $pdo): array
{
    $s   = BF_LIVESTOCK;
    $out = [];
    header('Cache-Control: no-store');
    foreach (dt_q(
        $pdo,
        "SELECT e.livestockexpenseid AS id, e.expensedate, e.expensetype, e.treatment, e.payee, e.amount, e.paidamount,
                COALESCE(l.`{$s['name']}`, '') AS name
           FROM livestockexpenses e LEFT JOIN `{$s['table']}` l ON l.`{$s['id']}` = e.livestockid
          ORDER BY e.expensedate DESC, e.livestockexpenseid DESC"
    )->fetchAll() as $r) {
        $amount = dt_sum_to_minor((string)$r['amount']);
        $paid   = dt_sum_to_minor((string)$r['paidamount']);
        $out[]  = [
            'id'          => (int)$r['id'],
            'expensedate' => (string)$r['expensedate'],
            'name'        => (string)$r['name'],
            'expensetype' => (string)$r['expensetype'],
            'treatment'   => (string)$r['treatment'],
            'payee'       => (string)($r['payee'] ?? ''),
            'amount'      => dt_signed_decimal($amount),
            'paid'        => dt_signed_decimal($paid),
            'balance'     => dt_minor_to_decimal(max(0, $amount - $paid), 2),
        ];
    }

    return ['success' => true, 'data' => $out];
}

/**
 * One expense for the form (expenseid 0 = new, blank), with the paying accounts and the journal account lists.
 * In edit mode the balance of the account used by this expense includes its own paid amount (it is given back on save).
 */
function dt_act_lexpget(PDO $pdo): array
{
    $id     = max(0, (int)($_POST['expenseid'] ?? 0));
    $e      = null;
    $payAcc = 0;
    $payAmt = 0;
    if ($id > 0) {
        $a = dt_q($pdo, 'SELECT * FROM livestockexpenses WHERE livestockexpenseid = :id', ['id' => $id])->fetch();
        if (!is_array($a)) {
            throw new DtFail('Expense not found.');
        }
        $payAcc = (int)($a['paidfromaccountid'] ?? 0);
        $payAmt = dt_sum_to_minor((string)$a['paidamount']);
        $e      = [
            'expenseid'         => (int)$a['livestockexpenseid'],
            'livestockid'       => (int)$a['livestockid'],
            'expensedate'       => (string)$a['expensedate'],
            'expensetype'       => (string)$a['expensetype'],
            'treatment'         => (string)$a['treatment'],
            'payee'             => (string)($a['payee'] ?? ''),
            'description'       => (string)($a['description'] ?? ''),
            'amount'            => dt_signed_decimal(dt_sum_to_minor((string)$a['amount'])),
            'paidamount'        => dt_signed_decimal($payAmt),
            'paidfromaccountid' => $payAcc,
            'payableaccountid'  => (int)($a['payableaccountid'] ?? 0),
            'debitaccountid'    => (int)($a['debitaccountid'] ?? 0),
            'note'              => (string)($a['note'] ?? ''),
            'capitalizedamount' => dt_signed_decimal(dt_sum_to_minor((string)($a['capitalizedamount'] ?? '0'))),
        ];
    }

    $rows = dt_q(
        $pdo,
        "SELECT accountid, code, accountname FROM accounts WHERE accounttype = 'Assets' AND status = 'ON' AND parentaccountid IS NOT NULL"
    )->fetchAll();
    usort($rows, static fn (array $x, array $y): int => strnatcmp((string)$x['code'], (string)$y['code']));
    $balances = dt_account_balances($pdo);
    $accounts = [];
    foreach ($rows as $r) {
        $aid        = (int)$r['accountid'];
        $bal        = ($balances[$aid] ?? 0) + ($payAcc > 0 && $aid === $payAcc ? $payAmt : 0);
        $accounts[] = ['accountid' => $aid, 'code' => (string)$r['code'], 'accountname' => (string)$r['accountname'], 'balance' => dt_signed_decimal($bal)];
    }

    return ['success' => true, 'data' => ['expense' => $e, 'accounts' => $accounts, 'jaccounts' => dt_lookup_journal_accounts($pdo)]];
}

/**
 * Save one expense (expenseid 0 = new, above 0 = edit): row, cost each (Capitalize), journal entry, one transaction.
 * Lock order: the expense, the livestock rows (old and new, ascending id), the accounts (ascending id).
 */
function dt_act_lexpsave(PDO $pdo): array
{
    $d = dt_lexp_read();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        $s   = BF_LIVESTOCK;
        $id  = $d['id'];
        $cap = $d['treatment'] === 'Capitalize';

        $oldLid = 0;
        $oldCap = 0;
        $oldPaid = 0;
        $oldAcc = 0;
        if ($id > 0) {
            $old = dt_q(
                $pdo,
                'SELECT livestockid, capitalizedamount, paidamount, paidfromaccountid FROM livestockexpenses WHERE livestockexpenseid = :id FOR UPDATE',
                ['id' => $id]
            )->fetch();
            if (!is_array($old)) {
                throw new DtFail('Expense not found.', false, 'expenseid');
            }
            $oldLid  = (int)$old['livestockid'];
            $oldCap  = dt_sum_to_minor((string)($old['capitalizedamount'] ?? '0'));
            $oldPaid = dt_sum_to_minor((string)$old['paidamount']);
            $oldAcc  = (int)($old['paidfromaccountid'] ?? 0);
        }

        $exists = (int)dt_q($pdo, "SELECT COUNT(*) FROM `{$s['table']}` WHERE `{$s['id']}` = :id", ['id' => $d['livestockid']])->fetchColumn();
        if ($exists === 0) {
            throw new DtFail('The selected livestock item does not exist.', false, 'livestockid');
        }

        /* Accounts (validated on the server). */
        $due     = $d['amount'] - $d['paid'];
        $debit   = dt_pick_account($pdo, $d['debit'], $cap ? 'inventory' : 'cogs', true, $cap ? 'Inventory (debit) account' : 'Expense (debit) account', 'debitaccountid');
        $payable = dt_pick_account($pdo, $d['payable'], 'payable', $due > 0, 'Accounts Payable (credit) account', 'payableaccountid');
        $accountLabel = '';
        if ($d['paid'] > 0) {
            $a = dt_q($pdo, 'SELECT accounttype, status, code, accountname FROM accounts WHERE accountid = :id', ['id' => $d['accountid']])->fetch();
            if (!is_array($a)) {
                throw new DtFail('The selected account does not exist.', false, 'paidfromaccountid');
            }
            if ((string)$a['accounttype'] !== 'Assets') {
                throw new DtFail('The paying account must be an Assets account.', false, 'paidfromaccountid');
            }
            if (strtoupper((string)$a['status']) !== 'ON') {
                throw new DtFail('The selected paying account is OFF in the Chart of Accounts.', false, 'paidfromaccountid');
            }
            $accountLabel = (string)$a['code'] . ' ' . (string)$a['accountname'];
        }

        /* Locks: livestock rows (old and new, ascending), then accounts (ascending). */
        $ids = [$d['livestockid']];
        if ($oldLid > 0) {
            $ids[] = $oldLid;
        }
        $animals = dt_lock_livestock_set($pdo, $ids);
        dt_lock_accounts($pdo, [$oldAcc, $d['accountid']]);

        /* Cost each: the old capitalized amount comes out first, then the new one goes in (weighted average). */
        $cost = [];
        foreach ($animals as $k => $a) {
            $cost[$k] = dt_decimal_to_minor((string)$a['costeach'], 2);
        }
        $before = $cost;
        if ($oldCap > 0 && $oldLid > 0) {
            $cost[$oldLid] = dt_lexp_uncapitalize((int)$animals[$oldLid]['stock'], $cost[$oldLid], $oldCap);
        }
        $lid    = $d['livestockid'];
        $name   = (string)$animals[$lid]['name'];
        $capNow = 0;
        if ($cap) {
            $stock = (int)$animals[$lid]['stock'];
            if ($stock <= 0) {
                throw new DtFail('Cannot capitalize: ' . $name . ' has no animals in stock. Choose Expense instead.', false, 'treatment');
            }
            $cost[$lid] = dt_weighted_cost($stock, dt_minor_to_decimal($cost[$lid], 2), 0, $d['amount']);
            if ($cost[$lid] > DT_MAX_PRICE_MINOR) {
                throw new DtFail('Cannot capitalize: cost each would exceed ' . DT_MAX_MONEY . '.', false, 'amount');
            }
            $capNow = $d['amount'];
        }

        /* Balance rule: the paid amount of this expense (if it used the same account) is given back before the check. */
        if ($d['paid'] > 0) {
            $available = (dt_account_balances($pdo, $d['accountid'])[$d['accountid']] ?? 0) + ($oldAcc === $d['accountid'] ? $oldPaid : 0);
            if ($d['paid'] > $available) {
                throw new DtFail(
                    'Insufficient balance in ' . $accountLabel . ': available ' . dt_format_minor($available) . ', required ' . dt_format_minor($d['paid']) . '.',
                    false,
                    'paidamount'
                );
            }
        }

        /* Row. */
        $row = [
            'l' => $lid, 'd' => $d['date'], 't' => $d['expensetype'], 'tr' => $d['treatment'], 'p' => $d['payee'], 'ds' => $d['description'],
            'a' => dt_minor_to_decimal($d['amount'], 2), 'pd' => dt_minor_to_decimal($d['paid'], 2),
            'acc' => $d['paid'] > 0 ? $d['accountid'] : null, 'pay' => ($due > 0 && $payable > 0) ? $payable : null, 'deb' => $debit,
            'n' => $d['note'], 'cp' => dt_minor_to_decimal($capNow, 2),
        ];
        if ($id > 0) {
            dt_q(
                $pdo,
                'UPDATE livestockexpenses SET livestockid = :l, expensedate = :d, expensetype = :t, treatment = :tr, payee = :p, description = :ds,
                        amount = :a, paidamount = :pd, paidfromaccountid = :acc, payableaccountid = :pay, debitaccountid = :deb, note = :n,
                        capitalizedamount = :cp WHERE livestockexpenseid = :id',
                $row + ['id' => $id]
            );
            dt_journal_delete($pdo, DT_JOURNAL_LEXP, $id);
            $expId = $id;
        } else {
            dt_q(
                $pdo,
                'INSERT INTO livestockexpenses (livestockid, expensedate, expensetype, treatment, payee, description, amount, paidamount,
                        paidfromaccountid, payableaccountid, debitaccountid, note, capitalizedamount)
                 VALUES (:l, :d, :t, :tr, :p, :ds, :a, :pd, :acc, :pay, :deb, :n, :cp)',
                $row
            );
            $expId = (int)$pdo->lastInsertId();
        }

        /* Cost each rows that changed (ascending id order, same as the locks). */
        ksort($cost);
        foreach ($cost as $k => $c) {
            if ($c !== $before[$k]) {
                dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['cost']}` = :c WHERE `{$s['id']}` = :id", ['c' => dt_minor_to_decimal($c, 2), 'id' => $k]);
            }
        }

        /* Journal: Dr debit account; Cr paid-from account (skip = 1, cash is counted by the balance formula); Cr payable (unpaid part). */
        $lines = [['account' => $debit, 'debit' => $d['amount'], 'credit' => 0, 'skip' => 0]];
        if ($d['paid'] > 0) {
            $lines[] = ['account' => $d['accountid'], 'debit' => 0, 'credit' => $d['paid'], 'skip' => 1];
        }
        if ($due > 0) {
            $lines[] = ['account' => $payable, 'debit' => 0, 'credit' => $due, 'skip' => 0];
        }
        dt_journal_post($pdo, DT_JOURNAL_LEXP, $expId, $d['date'], 'Livestock expense #' . $expId . ' ' . $name . ' (' . $d['expensetype'] . ')', $lines);

        dt_log_livestock($pdo, $id > 0 ? 'Update' : 'Add', ($id > 0 ? 'Livestock expense updated' : 'Livestock expense added') . ': #' . $expId . ' ' . $name . ' ' . $d['expensetype'] . ' ' . dt_format_minor($d['amount']));

        return ['success' => true, 'message' => 'Expense #' . $expId . ($id > 0 ? ' updated.' : ' saved.'), 'expenseid' => $expId];
    });
}

/** Delete one expense: its capitalized amount comes out of cost each, its journal entry is removed. */
function dt_act_lexpdelete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['expenseid'] ?? 0));

    return dt_transaction(static function (PDO $pdo) use ($id): array {
        $s = BF_LIVESTOCK;
        $e = dt_q(
            $pdo,
            'SELECT livestockid, expensetype, amount, capitalizedamount FROM livestockexpenses WHERE livestockexpenseid = :id FOR UPDATE',
            ['id' => $id]
        )->fetch();
        if (!is_array($e)) {
            throw new DtFail('Expense not found.', false, 'expenseid');
        }
        $animal = dt_lock_livestock($pdo, (int)$e['livestockid']);
        $cap    = dt_sum_to_minor((string)($e['capitalizedamount'] ?? '0'));
        if ($cap > 0) {
            $cur = dt_decimal_to_minor((string)$animal['costeach'], 2);
            $new = dt_lexp_uncapitalize((int)$animal['stock'], $cur, $cap);
            if ($new !== $cur) {
                dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['cost']}` = :c WHERE `{$s['id']}` = :id", ['c' => dt_minor_to_decimal($new, 2), 'id' => (int)$e['livestockid']]);
            }
        }
        dt_journal_delete($pdo, DT_JOURNAL_LEXP, $id);
        dt_q($pdo, 'DELETE FROM livestockexpenses WHERE livestockexpenseid = :id', ['id' => $id]);
        dt_log_livestock($pdo, 'Delete', 'Livestock expense deleted: #' . $id . ' ' . $animal['name'] . ' ' . $e['expensetype'] . ' ' . dt_format_minor(dt_sum_to_minor((string)$e['amount'])));

        return ['success' => true, 'message' => 'Expense #' . $id . ' deleted.'];
    });
}

/** Livestock expenses modals: list, new / edit form, delete confirmation. */
function dt_modal_lexpenses(): void
{
    ?>
  <div class="modal fade" id="lexpListModal" tabindex="-1" role="dialog" aria-labelledby="lexpListTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="lexpListTitle">Livestock Expenses</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="mb-3">
            <button type="button" class="btn btn-primary btn-sm" id="leNew"><i class="fas fa-plus mr-1" aria-hidden="true"></i> New Expense</button>
            <span class="helper-line ml-2">Capitalize adds the cost to the Cost Each of the animal. Expense is charged to an expense account and does not change Cost Each.</span>
          </div>
          <table id="lexpTable" class="table table-hover table-bordered">
            <thead>
              <tr>
                <th class="px60">#</th><th class="px120">Date</th><th>Livestock</th><th class="px120">Type</th>
                <th class="px120">Treatment</th><th>Payee</th><th class="px120">Amount</th><th class="px120">Paid</th>
                <th class="px120">Balance due</th><th class="px140 text-center">Action</th>
              </tr>
            </thead>
            <tbody></tbody>
          </table>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button></div>
      </div>
    </div>
  </div>

  <div class="modal fade" id="lexpModal" tabindex="-1" role="dialog" aria-labelledby="leTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable" role="document">
      <form class="modal-content" id="leForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="leTitle">New Livestock Expense</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="form-row">
            <div class="form-group col-md-6">
              <label for="leLivestock">Livestock <span class="req">*</span></label>
              <select class="form-control" id="leLivestock"><option value="">Select livestock</option></select>
              <div class="invalid-feedback" data-default="Select a livestock item.">Select a livestock item.</div>
            </div>
            <div class="form-group col-md-3">
              <label for="leDate">Expense Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="leDate">
              <div class="invalid-feedback" data-default="Expense date must be a valid date.">Expense date must be a valid date.</div>
            </div>
            <div class="form-group col-md-3">
              <label for="leType">Type <span class="req">*</span></label>
              <select class="form-control" id="leType">
                <option value="">Select type</option>
<?php foreach (DT_LEXP_TYPES as $t): ?>
                <option value="<?= dt_e($t) ?>"><?= dt_e($t) ?></option>
<?php endforeach; ?>
              </select>
              <div class="invalid-feedback" data-default="Select the expense type.">Select the expense type.</div>
            </div>
          </div>
          <div class="cust-pos mb-3" id="leInfo" aria-live="polite" hidden></div>
          <div class="form-row">
            <div class="form-group col-md-4">
              <label for="leTreatment">Treatment <span class="req">*</span></label>
              <select class="form-control" id="leTreatment" aria-describedby="leTreatmentHelp">
                <option value="">Select treatment</option>
                <option value="Capitalize">Capitalize (adds to Cost Each)</option>
                <option value="Expense">Expense (does not change Cost Each)</option>
              </select>
              <div class="helper-line" id="leTreatmentHelp">Capitalize needs animals in stock.</div>
              <div class="invalid-feedback" data-default="Select the treatment (Capitalize or Expense).">Select the treatment (Capitalize or Expense).</div>
            </div>
            <div class="form-group col-md-4">
              <label for="lePayee">Payee</label>
              <input type="text" class="form-control" id="lePayee" maxlength="<?= DT_MAX_PAYEE ?>">
              <div class="invalid-feedback" data-default="Payee is too long.">Payee is too long.</div>
            </div>
            <div class="form-group col-md-4">
              <label for="leDesc">Description</label>
              <input type="text" class="form-control" id="leDesc" maxlength="<?= DT_MAX_LEXP_DESC ?>">
              <div class="invalid-feedback" data-default="Description is too long.">Description is too long.</div>
            </div>
          </div>
          <div class="form-row">
            <div class="form-group col-md-4">
              <label for="leAmount">Amount ($) <span class="req">*</span></label>
              <input type="number" class="form-control" id="leAmount" min="0.01" max="999999999.99" step="0.01" inputmode="decimal">
              <div class="invalid-feedback" data-default="Amount must be greater than 0, with up to 2 decimals.">Amount must be greater than 0, with up to 2 decimals.</div>
            </div>
            <div class="form-group col-md-4">
              <label for="lePaid">Paid Amount ($)</label>
              <input type="number" class="form-control" id="lePaid" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0">
              <div class="invalid-feedback" data-default="Paid amount must be 0 or more, with up to 2 decimals.">Paid amount must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group col-md-4">
              <label for="leDue">Balance Due ($)</label>
              <input type="text" class="form-control" id="leDue" value="$0.00" readonly tabindex="-1">
            </div>
          </div>
          <div class="form-row">
            <div class="form-group col-md-6">
              <label for="leAccount">Paid From Account <span class="req" id="leAccountReq" hidden>*</span></label>
              <select class="form-control" id="leAccount"><option value="">Select account</option></select>
              <div class="helper-line" id="leAccountHelp" aria-live="polite"></div>
              <div class="invalid-feedback" data-default="Select the account the payment came from.">Select the account the payment came from.</div>
            </div>
            <div class="form-group col-md-6">
              <label for="leDebit"><span id="leDebitLabel">Debit Account</span> <span class="req">*</span></label>
              <select class="form-control" id="leDebit"><option value="">Select treatment first</option></select>
              <div class="invalid-feedback" data-default="Select the debit account.">Select the debit account.</div>
            </div>
          </div>
          <div class="form-row">
            <div class="form-group col-md-6">
              <label for="lePayable">Credit Account for the Unpaid Part (Accounts Payable)</label>
              <select class="form-control" id="lePayable"><option value="">Select account</option></select>
              <div class="invalid-feedback" data-default="Select the Accounts Payable (credit) account for the unpaid part.">Select the Accounts Payable (credit) account for the unpaid part.</div>
            </div>
            <div class="form-group col-md-6">
              <label for="leNote">Note</label>
              <input type="text" class="form-control" id="leNote" maxlength="<?= DT_MAX_NOTE ?>">
              <div class="invalid-feedback" data-default="Note is too long.">Note is too long.</div>
            </div>
          </div>
          <h6 class="lines-title">Journal Entry Preview</h6>
          <div class="table-scroll">
            <table class="table table-bordered table-sm">
              <thead><tr><th>Account</th><th class="text-right">Debit</th><th class="text-right">Credit</th></tr></thead>
              <tbody id="leJournal"></tbody>
              <tfoot><tr><th>Total</th><th class="text-right" id="leDr">0.00</th><th class="text-right" id="leCr">0.00</th></tr></tfoot>
            </table>
          </div>
        </div>
        <div class="modal-footer">
          <button type="submit" class="btn btn-success btn-sm" id="btnSaveLexp"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>

  <div class="modal fade" id="lexpDeleteModal" tabindex="-1" role="dialog" aria-labelledby="lexpDeleteTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="lexpDeleteTitle">Delete Expense</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <p>Delete expense <b id="ledNo"></b> (<b id="ledName"></b>)? This cannot be undone.</p>
          <p class="helper-line mt-2">A capitalized amount comes out of the Cost Each of the animal. Its journal entry is removed and the paid amount goes back to the account.</p>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-danger btn-sm" id="btnConfirmLexpDelete"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete</button>
          <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </div>
    </div>
  </div>
<?php
}

/** Adjustments modals: list, new / edit form, delete confirmation. */
function dt_modal_ladjustments(): void
{
    ?>
  <div class="modal fade" id="ladjListModal" tabindex="-1" role="dialog" aria-labelledby="ladjListTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="ladjListTitle">Livestock Adjustments</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="mb-3">
            <button type="button" class="btn btn-primary btn-sm" id="laNew"><i class="fas fa-plus mr-1" aria-hidden="true"></i> New Adjustment</button>
            <span class="helper-line ml-2">Increase adds animals (found, born, counted extra). Decrease removes animals (dead, lost, damaged).</span>
          </div>
          <table id="ladjTable" class="table table-hover table-bordered">
            <thead>
              <tr>
                <th class="px60">#</th><th class="px120">Date</th><th>Livestock</th><th class="px120">Type</th>
                <th class="px120">Quantity</th><th class="px120">Cost Each</th><th class="px120">Total Cost</th><th>Reason</th>
                <th class="px140 text-center">Action</th>
              </tr>
            </thead>
            <tbody></tbody>
          </table>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button></div>
      </div>
    </div>
  </div>

  <div class="modal fade" id="livestockAdjModal" tabindex="-1" role="dialog" aria-labelledby="laTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable" role="document">
      <form class="modal-content" id="laForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="laTitle">New Livestock Adjustment</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="form-row">
            <div class="form-group col-md-6">
              <label for="laLivestock">Livestock <span class="req">*</span></label>
              <select class="form-control" id="laLivestock"><option value="">Select livestock</option></select>
              <div class="invalid-feedback" data-default="Select a livestock item.">Select a livestock item.</div>
            </div>
            <div class="form-group col-md-3">
              <label for="laType">Type <span class="req">*</span></label>
              <select class="form-control" id="laType"><option value="">Select type</option><option value="Increase">Increase</option><option value="Decrease">Decrease</option></select>
              <div class="invalid-feedback" data-default="Select the adjustment type.">Select the adjustment type.</div>
            </div>
            <div class="form-group col-md-3">
              <label for="laDate">Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="laDate">
              <div class="invalid-feedback" data-default="Adjustment date must be a valid date.">Adjustment date must be a valid date.</div>
            </div>
          </div>
          <div class="cust-pos mb-3" id="laInfo" aria-live="polite" hidden></div>
          <div class="form-row">
            <div class="form-group col-md-4">
              <label for="laQty">Quantity (head count) <span class="req">*</span></label>
              <input type="number" class="form-control" id="laQty" min="1" max="999999" step="1" inputmode="numeric">
              <div class="invalid-feedback" data-default="Quantity must be a whole number greater than 0.">Quantity must be a whole number greater than 0.</div>
            </div>
            <div class="form-group col-md-4">
              <label for="laCost">Cost Each ($)</label>
              <input type="number" class="form-control" id="laCost" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0.00">
              <div class="invalid-feedback" data-default="Cost each must be 0 or more, with up to 2 decimals.">Cost each must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group col-md-4">
              <label for="laTotal">Total Cost ($)</label>
              <input type="text" class="form-control" id="laTotal" value="$0.00" readonly tabindex="-1">
            </div>
          </div>
          <div class="form-row">
            <div class="form-group col-md-6">
              <label for="laReason">Reason <span class="req">*</span></label>
              <input type="text" class="form-control" id="laReason" maxlength="100" list="laReasons" placeholder="e.g. Dead, Lost, Count correction">
              <datalist id="laReasons"><option value="Dead"></option><option value="Lost or stolen"></option><option value="Sick, destroyed"></option><option value="Born on the farm"></option><option value="Count correction"></option><option value="Found animals"></option></datalist>
              <div class="invalid-feedback" data-default="Reason is required.">Reason is required.</div>
            </div>
            <div class="form-group col-md-6">
              <label for="laNote">Note</label>
              <input type="text" class="form-control" id="laNote" maxlength="<?= DT_MAX_NOTE ?>">
              <div class="invalid-feedback" data-default="Note is too long.">Note is too long.</div>
            </div>
          </div>
          <div class="form-row">
            <div class="form-group col-md-6">
              <label for="laInv">Inventory Account <span class="req">*</span> <span class="badge" id="laInvBadge" hidden></span></label>
              <select class="form-control" id="laInv"><option value="">Select account</option></select>
              <div class="invalid-feedback" data-default="Select the inventory account.">Select the inventory account.</div>
            </div>
            <div class="form-group col-md-6">
              <label for="laCtr"><span id="laCtrLabel">Gain / Loss Account</span> <span class="req">*</span> <span class="badge" id="laCtrBadge" hidden></span></label>
              <select class="form-control" id="laCtr"><option value="">Select type first</option></select>
              <div class="invalid-feedback" data-default="Select the gain or loss account.">Select the gain or loss account.</div>
            </div>
          </div>
          <h6 class="lines-title">Journal Entry Preview</h6>
          <div class="table-scroll">
            <table class="table table-bordered table-sm">
              <thead><tr><th>Account</th><th class="text-right">Debit</th><th class="text-right">Credit</th></tr></thead>
              <tbody id="laJournal"></tbody>
              <tfoot><tr><th>Total</th><th class="text-right" id="laDr">0.00</th><th class="text-right" id="laCr">0.00</th></tr></tfoot>
            </table>
          </div>
        </div>
        <div class="modal-footer">
          <button type="submit" class="btn btn-success btn-sm" id="btnSaveLadj"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>

  <div class="modal fade" id="ladjDeleteModal" tabindex="-1" role="dialog" aria-labelledby="ladjDeleteTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="ladjDeleteTitle">Delete Adjustment</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <p>Delete adjustment <b id="ldNo"></b> (<b id="ldName"></b>)? This cannot be undone.</p>
          <p class="helper-line mt-2">The stock goes back to what it was before this adjustment. Its journal entry is removed.</p>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-danger btn-sm" id="btnConfirmLadjDelete"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete</button>
          <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </div>
    </div>
  </div>
<?php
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
        'list'             => 'dt_act_list',
        'save'             => 'dt_act_save',
        'delete'           => 'dt_act_delete',
        'purchaselookups'  => 'dt_act_purchaselookups',
        'purchasesave'     => 'dt_act_purchasesave',
        'salelookups'      => 'dt_act_salelookups',
        'salesave'         => 'dt_act_salesave',
        'quotationlookups' => 'dt_act_quotationlookups',
        'quotationsave'    => 'dt_act_quotationsave',
        'saleslist'        => 'dt_act_saleslist',
        'saleget'          => 'dt_act_saleget',
        'returnsave'       => 'dt_act_returnsave',
        'refundlookups'    => 'dt_act_refundlookups',
        'refundsave'       => 'dt_act_refundsave',
        'invoicedelete'    => 'dt_act_invoicedelete',
        'saleupdate'       => 'dt_act_saleupdate',
        'saleeditlookups'  => 'dt_act_saleeditlookups',
        'quotationslist'       => 'dt_act_quotationslist',
        'quotationget'         => 'dt_act_quotationget',
        'quotationeditlookups' => 'dt_act_quotationeditlookups',
        'quotationupdate'      => 'dt_act_quotationupdate',
        'quotationdelete'      => 'dt_act_quotationdelete',
        'purchaseslist'        => 'dt_act_purchaseslist',
        'purchaseget'          => 'dt_act_purchaseget',
        'purchaseeditlookups'  => 'dt_act_purchaseeditlookups',
        'purchaseupdate'       => 'dt_act_purchaseupdate',
        'purchasedelete'       => 'dt_act_purchasedelete',
        'customerposition'     => 'dt_act_customerposition',
        'livestocklookups'     => 'dt_act_livestocklookups',
        'typesave'             => 'dt_act_typesave',
        'stagesave'           => 'dt_act_stagesave',
        'suppliersave'         => 'dt_act_suppliersave',
        'customersave'         => 'dt_act_customersave',
        'livestockquicksave'   => 'dt_act_livestockquicksave',
        'typeupdate'           => 'dt_act_typeupdate',
        'typedelete'           => 'dt_act_typedelete',
        'stageupdate'         => 'dt_act_stageupdate',
        'stagedelete'         => 'dt_act_stagedelete',
        'supplierposition'     => 'dt_act_supplierposition',
        'openingget'           => 'dt_act_openingget',
        'depositbalance'       => 'dt_act_depositbalance',
        'ladjlist'             => 'dt_act_ladjlist',
        'ladjget'              => 'dt_act_ladjget',
        'ladjsave'             => 'dt_act_ladjsave',
        'ladjdelete'           => 'dt_act_ladjdelete',
        'lexplist'             => 'dt_act_lexplist',
        'lexpget'              => 'dt_act_lexpget',
        'lexpsave'             => 'dt_act_lexpsave',
        'lexpdelete'           => 'dt_act_lexpdelete',
        'purchasecalc'         => 'dt_act_purchasecalc',
        'purchaselookups'      => 'dt_act_purchaselookups_ja',
        'purchaseeditlookups'  => 'dt_act_purchaseeditlookups_ja',
        'salelookups'          => 'dt_act_salelookups_ja',
        'saleeditlookups'      => 'dt_act_saleeditlookups_ja',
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
        dt_log_error('[livestock ' . $action . '] ' . dt_describe_throwable($e));
        if ($e->getCode() === '45000' && in_array($action, ['salesave', 'saleupdate'], true)) { // database trigger safety net: never show the raw message
            dt_json(dt_fail('Cannot save: the sale is not valid. Check the livestock and the receipt account.'));
        }
        if ($e->getCode() === '23000' && in_array($action, ['typesave', 'stagesave'], true)) { // two quick adds at the same time: unique index
            $noun = $action === 'typesave' ? 'type' : 'stage';
            dt_json(['success' => false, 'field' => 'name', 'message' => 'A ' . $noun . ' named "' . trim((string)($_POST['name'] ?? '')) . '" already exists.']);
        }
        if ($e->getCode() === '23000' && in_array($action, ['typeupdate', 'stageupdate'], true)) { // two renames at the same time: unique index
            $noun = $action === 'typeupdate' ? 'type' : 'stage';
            dt_json(['success' => false, 'field' => 'name', 'message' => 'A ' . $noun . ' named "' . trim((string)($_POST['name'] ?? '')) . '" already exists.']);
        }
        if ($e->getCode() === '23000' && in_array($action, ['typedelete', 'stagedelete'], true)) {
            $noun = $action === 'typedelete' ? 'type' : 'stage';
            dt_json(['success' => false, 'blocked' => true, 'message' => 'Cannot delete: the ' . $noun . ' is used in other records.']);
        }
        if (in_array($e->getCode(), ['23000', '45000'], true) && $action === 'lexpsave') {
            dt_json(dt_fail('Cannot save: the livestock item or an account of this expense is missing or in use.'));
        }
        if (in_array($e->getCode(), ['23000', '45000'], true) && $action === 'lexpdelete') {
            dt_json(['success' => false, 'blocked' => true, 'message' => 'Cannot delete: the expense is used in other records.']);
        }
        if ($e->getCode() === '23000' && $action === 'livestockquicksave') {
            dt_json(['success' => false, 'field' => 'name', 'message' => 'A livestock item with this name, type and stage already exists.']);
        }
        if ($e->getCode() === '23000' && $action === 'delete') {
            dt_json(['success' => false, 'blocked' => true, 'message' => 'Cannot delete: the livestock item is used in other records.']);
        }
        if ($e->getCode() === '23000' && $action === 'save') {
            dt_json(['success' => false, 'field' => 'name', 'message' => 'A livestock item with this name, type and stage already exists.']);
        }
        if (in_array($e->getCode(), ['23000', '45000'], true) && in_array($action, ['purchasesave', 'purchaseupdate'], true)) {
            dt_json(dt_fail('Cannot save: a supplier, account or livestock item of this purchase is missing or in use.'));
        }
        if (in_array($e->getCode(), ['23000', '45000'], true) && in_array($action, ['salesave', 'saleupdate'], true)) {
            dt_json(dt_fail('Cannot save: the customer, account or livestock item of this sale is missing or in use.'));
        }
        if ($e->getCode() === '23000' && $action === 'quotationdelete') {
            dt_json(['success' => false, 'blocked' => true, 'message' => 'Cannot delete: the quotation is used in other records.']);
        }
        if (in_array($e->getCode(), ['23000', '45000'], true) && $action === 'purchasedelete') {
            dt_json(['success' => false, 'blocked' => true, 'message' => 'Cannot delete: the purchase is used in other records.']);
        }
        if ($e->getCode() === '23000' && in_array($action, ['quotationsave', 'quotationupdate'], true)) {
            dt_json(dt_fail('Cannot save: the customer or a livestock item of this quotation is missing or in use.'));
        }
        if (in_array($e->getCode(), ['23000', '45000'], true) && $action === 'returnsave') {
            dt_json(dt_fail('Cannot save: the invoice, customer or a livestock item of this return is missing or in use.'));
        }
        if (in_array($e->getCode(), ['23000', '45000'], true) && $action === 'refundsave') {
            dt_json(dt_fail('Cannot save: the invoice, return, customer or account of this refund is missing or in use.'));
        }
        if (in_array($e->getCode(), ['23000', '45000'], true) && $action === 'invoicedelete') {
            dt_json(['success' => false, 'blocked' => true, 'message' => 'Cannot delete: the invoice is used in other records.']);
        }
        dt_json(dt_fail('Server error. Please try again.'), 500);
    } catch (Throwable $e) {
        dt_log_error('[livestock ' . $action . '] ' . dt_describe_throwable($e));
        dt_json(dt_fail('Server error. Please try again.'), 500);
    }
}

function dt_handle_post_old(): never
{
    if (!dt_csrf_valid($_POST['csrf_token'] ?? null)) {
        dt_json(dt_fail('Invalid security token. Refresh the page.'), 403);
    }

    $handlers = [
        'list'             => 'dt_act_list',
        'save'             => 'dt_act_save',
        'delete'           => 'dt_act_delete',
        'purchaselookups'  => 'dt_act_purchaselookups',
        'purchasesave'     => 'dt_act_purchasesave',
        'salelookups'      => 'dt_act_salelookups',
        'salesave'         => 'dt_act_salesave',
        'quotationlookups' => 'dt_act_quotationlookups',
        'quotationsave'    => 'dt_act_quotationsave',
        'saleslist'        => 'dt_act_saleslist',
        'saleget'          => 'dt_act_saleget',
        'returnsave'       => 'dt_act_returnsave',
        'refundlookups'    => 'dt_act_refundlookups',
        'refundsave'       => 'dt_act_refundsave',
        'invoicedelete'    => 'dt_act_invoicedelete',
        'saleupdate'       => 'dt_act_saleupdate',
        'saleeditlookups'  => 'dt_act_saleeditlookups',
        'quotationslist'       => 'dt_act_quotationslist',
        'quotationget'         => 'dt_act_quotationget',
        'quotationeditlookups' => 'dt_act_quotationeditlookups',
        'quotationupdate'      => 'dt_act_quotationupdate',
        'quotationdelete'      => 'dt_act_quotationdelete',
        'purchaseslist'        => 'dt_act_purchaseslist',
        'purchaseget'          => 'dt_act_purchaseget',
        'purchaseeditlookups'  => 'dt_act_purchaseeditlookups',
        'purchaseupdate'       => 'dt_act_purchaseupdate',
        'purchasedelete'       => 'dt_act_purchasedelete',
        'customerposition'     => 'dt_act_customerposition',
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
        dt_log_error('[livestock ' . $action . '] ' . dt_describe_throwable($e));
        if ($e->getCode() === '45000' && in_array($action, ['salesave', 'saleupdate'], true)) { // database trigger safety net: never show the raw message
            dt_json(dt_fail('Cannot save: the sale is not valid. Check the livestock and the receipt account.'));
        }
        if ($e->getCode() === '23000' && $action === 'delete') {
            dt_json(['success' => false, 'blocked' => true, 'message' => 'Cannot delete: the livestock item is used in other records.']);
        }
        if ($e->getCode() === '23000' && $action === 'save') {
            dt_json(['success' => false, 'field' => 'name', 'message' => 'A livestock item with this name, type and stage already exists.']);
        }
        if (in_array($e->getCode(), ['23000', '45000'], true) && in_array($action, ['purchasesave', 'purchaseupdate'], true)) {
            dt_json(dt_fail('Cannot save: a supplier, account or livestock item of this purchase is missing or in use.'));
        }
        if (in_array($e->getCode(), ['23000', '45000'], true) && in_array($action, ['salesave', 'saleupdate'], true)) {
            dt_json(dt_fail('Cannot save: the customer, account or livestock item of this sale is missing or in use.'));
        }
        if ($e->getCode() === '23000' && $action === 'quotationdelete') {
            dt_json(['success' => false, 'blocked' => true, 'message' => 'Cannot delete: the quotation is used in other records.']);
        }
        if (in_array($e->getCode(), ['23000', '45000'], true) && $action === 'purchasedelete') {
            dt_json(['success' => false, 'blocked' => true, 'message' => 'Cannot delete: the purchase is used in other records.']);
        }
        if ($e->getCode() === '23000' && in_array($action, ['quotationsave', 'quotationupdate'], true)) {
            dt_json(dt_fail('Cannot save: the customer or a livestock item of this quotation is missing or in use.'));
        }
        if (in_array($e->getCode(), ['23000', '45000'], true) && $action === 'returnsave') {
            dt_json(dt_fail('Cannot save: the invoice, customer or a livestock item of this return is missing or in use.'));
        }
        if (in_array($e->getCode(), ['23000', '45000'], true) && $action === 'refundsave') {
            dt_json(dt_fail('Cannot save: the invoice, return, customer or account of this refund is missing or in use.'));
        }
        if (in_array($e->getCode(), ['23000', '45000'], true) && $action === 'invoicedelete') {
            dt_json(['success' => false, 'blocked' => true, 'message' => 'Cannot delete: the invoice is used in other records.']);
        }
        dt_json(dt_fail('Server error. Please try again.'), 500);
    } catch (Throwable $e) {
        dt_log_error('[livestock ' . $action . '] ' . dt_describe_throwable($e));
        dt_json(dt_fail('Server error. Please try again.'), 500);
    }
}

/* ================================================================
 * 4b. NEW ACTIONS: quotations list, purchases list, customer position
 * ============================================================== */

/**
 * Quotations list: every quotation, newest first.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 */
function dt_act_quotationslist(PDO $pdo): array
{
    $q   = BF_QUOTATIONS;
    $out = [];
    header('Cache-Control: no-store');
    foreach (dt_q($pdo, dt_quotation_sql("ORDER BY q.`{$q['date']}` DESC, q.`{$q['id']}` DESC"))->fetchAll() as $row) {
        $out[] = dt_quotation_row($row);
    }

    return ['success' => true, 'data' => $out];
}

/**
 * One quotation with its lines.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When the quotation does not exist.
 */
function dt_act_quotationget(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['quotationid'] ?? 0));
    $q   = BF_QUOTATIONS;
    $row = dt_q($pdo, dt_quotation_sql("WHERE q.`{$q['id']}` = :id"), ['id' => $id])->fetch();
    if (!is_array($row)) {
        throw new DtFail('Quotation not found.');
    }

    $i     = BF_QUOTATIONITEMS;
    $l     = BF_LIVESTOCK;
    $lines = [];
    foreach (dt_q(
        $pdo,
        "SELECT lv.`{$l['name']}` AS name, lv.`{$l['type']}` AS type, x.`{$i['quantity']}` AS quantity,
                x.`{$i['priceeach']}` AS priceeach, x.`{$i['linetotal']}` AS linetotal
           FROM `{$i['table']}` x
      LEFT JOIN `{$l['table']}` lv ON lv.`{$l['id']}` = x.`{$i['livestockid']}`
          WHERE x.`{$i['quotationid']}` = :id ORDER BY x.`{$i['id']}` ASC",
        ['id' => $id]
    )->fetchAll() as $r) {
        $lines[] = [
            'name'      => (string)($r['name'] ?? ''),
            'type'      => (string)($r['type'] ?? ''),
            'quantity'  => (string)(int)$r['quantity'],
            'priceeach' => dt_signed_decimal(dt_sum_to_minor((string)$r['priceeach'])),
            'linetotal' => dt_signed_decimal(dt_sum_to_minor((string)$r['linetotal'])),
        ];
    }

    return ['success' => true, 'data' => ['quotation' => dt_quotation_row($row), 'lines' => $lines]];
}

/**
 * Options and values for the Make Quotation modal in edit mode.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When the quotation does not exist.
 */
function dt_act_quotationeditlookups(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['quotationid'] ?? 0));
    $q   = BF_QUOTATIONS;
    $row = dt_q($pdo, dt_quotation_sql("WHERE q.`{$q['id']}` = :id"), ['id' => $id])->fetch();
    if (!is_array($row)) {
        throw new DtFail('Quotation not found.');
    }

    $i     = BF_QUOTATIONITEMS;
    $lines = [];
    foreach (dt_q(
        $pdo,
        "SELECT `{$i['livestockid']}` AS livestockid, `{$i['quantity']}` AS quantity, `{$i['priceeach']}` AS priceeach
           FROM `{$i['table']}` WHERE `{$i['quotationid']}` = :id ORDER BY `{$i['id']}` ASC",
        ['id' => $id]
    )->fetchAll() as $r) {
        $lines[] = [
            'livestockid' => (int)$r['livestockid'],
            'quantity'    => (int)$r['quantity'],
            'priceeach' => dt_signed_decimal(dt_sum_to_minor((string)$r['priceeach'])),
        ];
    }

    return ['success' => true, 'data' => [
        'customers' => dt_lookup_customers($pdo),
        'livestock' => dt_lookup_livestock($pdo, false),
        'quotation' => dt_quotation_row($row),
        'lines'     => $lines,
    ]];
}

/**
 * Update a quotation: header and lines replaced in one transaction. A quotation never changes stock: no stock lock.
 * Every total is recomputed here in minor units.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On invalid input or a broken rule.
 */
function dt_act_quotationupdate(PDO $pdo): array
{
    $id = max(0, (int)($_POST['quotationid'] ?? 0));
    $d  = dt_read_quotation_input();

    return dt_transaction(static function (PDO $pdo) use ($id, $d): array {
        $p = BF_QUOTATIONS;
        $i = BF_QUOTATIONITEMS;

        $exists = dt_q($pdo, "SELECT `{$p['id']}` FROM `{$p['table']}` WHERE `{$p['id']}` = :id FOR UPDATE", ['id' => $id])->fetchColumn();
        if ($exists === false) {
            throw new DtFail('Quotation not found.', false, 'quotationid');
        }

        if ($d['walkin']) {
            $d['customerid'] = dt_walkin_customer_id($pdo);
        }
        $customer = dt_q($pdo, 'SELECT name FROM customers WHERE customerid = :id', ['id' => $d['customerid']])->fetchColumn();
        if ($customer === false) {
            throw new DtFail('The selected customer does not exist.', false, 'customerid');
        }
        $customer = (string)$customer;

        dt_assert_livestock_exist($pdo, $d['lines']);

        dt_q(
            $pdo,
            "UPDATE `{$p['table']}` SET `{$p['customerid']}` = :cus, `{$p['date']}` = :dt, `{$p['validuntil']}` = :vu, `{$p['reference']}` = :ref,
                    `{$p['total']}` = :tot, `{$p['status']}` = :st, `{$p['note']}` = :nt WHERE `{$p['id']}` = :id",
            [
                'cus' => $d['customerid'],
                'dt'  => $d['date'],
                'vu'  => $d['validuntil'],
                'ref' => $d['reference'],
                'tot' => dt_minor_to_decimal($d['total'], 2),
                'st'  => $d['status'],
                'nt'  => $d['note'],
                'id'  => $id,
            ]
        );

        dt_q($pdo, "DELETE FROM `{$i['table']}` WHERE `{$i['quotationid']}` = :id", ['id' => $id]);
        $ins = $pdo->prepare(
            "INSERT INTO `{$i['table']}` (`{$i['quotationid']}`, `{$i['livestockid']}`, `{$i['quantity']}`, `{$i['priceeach']}`, `{$i['linetotal']}`)
             VALUES (:q, :l, :n, :u, :lt)"
        );
        foreach ($d['lines'] as $l) {
            $ins->execute([
                'q'  => $id,
                'l'  => $l['livestockid'],
                'n'  => $l['qty'],
                'u'  => dt_minor_to_decimal($l['price'], 2),
                'lt' => dt_minor_to_decimal($l['total'], 2),
            ]);
        }

        dt_log_quotation($pdo, 'Update', 'Quotation updated: #' . $id . ' ' . $customer);

        return ['success' => true, 'message' => 'Quotation #' . $id . ' updated.', 'quotationid' => $id];
    });
}

/**
 * Delete a quotation: lines first, then the header (one transaction). A quotation never touches stock.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When not found.
 */
function dt_act_quotationdelete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['quotationid'] ?? 0));

    return dt_transaction(static function (PDO $pdo) use ($id): array {
        $p = BF_QUOTATIONS;
        $i = BF_QUOTATIONITEMS;

        $row = dt_q(
            $pdo,
            "SELECT COALESCE(c.name, '(customer deleted)') FROM `{$p['table']}` q LEFT JOIN customers c ON c.customerid = q.`{$p['customerid']}`
              WHERE q.`{$p['id']}` = :id FOR UPDATE",
            ['id' => $id]
        )->fetchColumn();
        if ($row === false) {
            throw new DtFail('Quotation not found.', false, 'quotationid');
        }

        dt_q($pdo, "DELETE FROM `{$i['table']}` WHERE `{$i['quotationid']}` = :id", ['id' => $id]);
        dt_q($pdo, "DELETE FROM `{$p['table']}` WHERE `{$p['id']}` = :id", ['id' => $id]);
        dt_log_quotation($pdo, 'Delete', 'Quotation deleted: #' . $id . ' ' . (string)$row);

        return ['success' => true, 'message' => 'Quotation #' . $id . ' deleted.'];
    });
}

/**
 * Purchases list: EVERY purchase of the database (also the ones made in pages/purchases.php), newest first.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 */
function dt_act_purchaseslist(PDO $pdo): array
{
    $p   = BF_PURCHASES;
    $out = [];
    header('Cache-Control: no-store');
    foreach (dt_q($pdo, dt_purchase_sql("ORDER BY p.`{$p['date']}` DESC, p.`{$p['id']}` DESC"))->fetchAll() as $row) {
        $out[] = dt_purchase_row($row);
    }

    return ['success' => true, 'data' => $out];
}

/**
 * One purchase with its lines (livestock and product lines) and the paying account.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When the purchase does not exist.
 */
function dt_act_purchaseget(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['purchaseid'] ?? 0));
    $row = dt_q($pdo, dt_purchase_sql('WHERE p.`' . BF_PURCHASES['id'] . '` = :id'), ['id' => $id])->fetch();
    if (!is_array($row)) {
        throw new DtFail('Purchase not found.');
    }
    $purchase = dt_purchase_row($row);

    $account = '';
    if ($purchase['accountid'] > 0) {
        $a = dt_q($pdo, 'SELECT code, accountname FROM accounts WHERE accountid = :id', ['id' => $purchase['accountid']])->fetch();
        if (is_array($a)) {
            $account = trim((string)$a['code'] . ' ' . (string)$a['accountname']);
        }
    }
    $purchase['account'] = $account;

    $i     = BF_PURCHASEITEMS;
    $l     = BF_LIVESTOCK;
    $lines = [];
    foreach (dt_q(
        $pdo,
        "SELECT x.`{$i['itemtype']}` AS itemtype, x.`{$i['quantity']}` AS quantity, x.`{$i['costeach']}` AS costeach,
                x.`{$i['priceeach']}` AS priceeach, x.`{$i['linetotal']}` AS linetotal,
                lv.`{$l['name']}` AS livestockname, lv.`{$l['type']}` AS livestocktype, pr.productname AS productname
           FROM `{$i['table']}` x
      LEFT JOIN `{$l['table']}` lv ON lv.`{$l['id']}` = x.`{$i['livestockid']}`
      LEFT JOIN products pr ON pr.productid = x.`{$i['productid']}`
          WHERE x.`{$i['purchaseid']}` = :id ORDER BY x.`{$i['id']}` ASC",
        ['id' => $id]
    )->fetchAll() as $r) {
        $isLivestock = (string)$r['itemtype'] === 'Livestock';
        $lines[]     = [
            'itemtype'     => (string)$r['itemtype'],
            'name'         => $isLivestock ? (string)($r['livestockname'] ?? '') : (string)($r['productname'] ?? ''),
            'type'         => $isLivestock ? (string)($r['livestocktype'] ?? '') : 'Product',
            'quantity'     => dt_trim_qty((string)$r['quantity']),
            'costeach'     => dt_signed_decimal(dt_sum_to_minor((string)$r['costeach'])),
            'priceeach' => dt_signed_decimal(dt_sum_to_minor((string)$r['priceeach'])),
            'linetotal' => dt_signed_decimal(dt_sum_to_minor((string)$r['linetotal'])),
        ];
    }

    return ['success' => true, 'data' => ['purchase' => $purchase, 'lines' => $lines]];
}

/** Old version, never called (delete it when you want). */
function dt_act_purchaseget_v1(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['purchaseid'] ?? 0));
    $row = dt_q($pdo, dt_purchase_sql('WHERE p.`' . BF_PURCHASES['id'] . '` = :id'), ['id' => $id])->fetch();
    if (!is_array($row)) {
        throw new DtFail('Purchase not found.');
    }
    $purchase = dt_purchase_row($row);

    $account = '';
    if ($purchase['accountid'] > 0) {
        $a = dt_q($pdo, 'SELECT code, accountname FROM accounts WHERE accountid = :id', ['id' => $purchase['accountid']])->fetch();
        if (is_array($a)) {
            $account = trim((string)$a['code'] . ' ' . (string)$a['accountname']);
        }
    }
    $purchase['account'] = $account;

    $i     = BF_PURCHASEITEMS;
    $l     = BF_LIVESTOCK;
    $lines = [];
    foreach (dt_q(
        $pdo,
        "SELECT x.`{$i['itemtype']}` AS itemtype, x.`{$i['quantity']}` AS quantity, x.`{$i['priceeach']}` AS priceeach, x.`{$i['linetotal']}` AS linetotal,
                lv.`{$l['name']}` AS livestockname, lv.`{$l['type']}` AS livestocktype, pr.name AS productname
           FROM `{$i['table']}` x
      LEFT JOIN `{$l['table']}` lv ON lv.`{$l['id']}` = x.`{$i['livestockid']}`
      LEFT JOIN products pr ON pr.productid = x.`{$i['productid']}`
          WHERE x.`{$i['purchaseid']}` = :id ORDER BY x.`{$i['id']}` ASC",
        ['id' => $id]
    )->fetchAll() as $r) {
        $isLivestock = (string)$r['itemtype'] === 'Livestock';
        $lines[]     = [
            'itemtype'  => (string)$r['itemtype'],
            'name'      => $isLivestock ? (string)($r['livestockname'] ?? '') : (string)($r['productname'] ?? ''),
            'type'      => $isLivestock ? (string)($r['livestocktype'] ?? '') : 'Product',
            'quantity'  => dt_trim_qty((string)$r['quantity']),
            'priceeach' => dt_signed_decimal(dt_sum_to_minor((string)$r['priceeach'])),
            'linetotal' => dt_signed_decimal(dt_sum_to_minor((string)$r['linetotal'])),
        ];
    }

    return ['success' => true, 'data' => ['purchase' => $purchase, 'lines' => $lines]];
}

/**
 * Options and values for the Purchase Livestock modal in edit mode.
 * The animal of the purchase shows its stock without the animals this purchase added; the paying account shows its balance
 * plus the automatic payment of this purchase (that money is given back when the purchase is saved again).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When the purchase does not exist or cannot be edited here (blocked).
 */
function dt_act_purchaseeditlookups(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['purchaseid'] ?? 0));
    $row = dt_q($pdo, dt_purchase_sql('WHERE p.`' . BF_PURCHASES['id'] . '` = :id'), ['id' => $id])->fetch();
    if (!is_array($row)) {
        throw new DtFail('Purchase not found.');
    }
    $purchase = dt_purchase_row($row);
    if (!$purchase['editable']) {
        throw new DtFail('Edit this purchase in Purchases page.', true);
    }

    $i     = BF_PURCHASEITEMS;
    $lines = [];
    $held  = [];
    foreach (dt_q(
        $pdo,
        "SELECT `{$i['livestockid']}` AS livestockid, `{$i['quantity']}` AS quantity, `{$i['linetotal']}` AS linetotal,
                `{$i['priceeach']}` AS priceeach, `{$i['stockadded']}` AS stockadded
           FROM `{$i['table']}` WHERE `{$i['purchaseid']}` = :id AND `{$i['itemtype']}` = 'Livestock' ORDER BY `{$i['id']}` ASC",
        ['id' => $id]
    )->fetchAll() as $r) {
        $lid        = (int)$r['livestockid'];
        $held[$lid] = ($held[$lid] ?? 0) + (int)$r['stockadded'];
        $lines[]    = [
            'livestockid'  => $lid,
            'quantity'     => (int)explode('.', (string)$r['quantity'])[0],
            'linetotal' => dt_signed_decimal(dt_sum_to_minor((string)$r['linetotal'])),
            'priceeach'    => dt_signed_decimal(dt_sum_to_minor((string)$r['priceeach'])),
        ];
    }
    if ($lines === []) {
        throw new DtFail('Edit this purchase in Purchases page.', true);
    }

    $pay  = dt_purchase_payments($pdo, $id);
    $data = dt_act_purchaselookups($pdo)['data'];
    foreach ($data['livestock'] as $k => $a) {
        $lid = (int)$a['livestockid'];
        if (isset($held[$lid])) {
            $data['livestock'][$k]['currentstock'] = max(0, (int)$a['currentstock'] - $held[$lid]);
        }
    }
    foreach ($data['accounts'] as $k => $a) {
        if ($pay['account'] > 0 && (int)$a['accountid'] === $pay['account']) {
            $data['accounts'][$k]['balance'] = dt_signed_decimal(dt_sum_to_minor((string)$a['balance']) + $pay['auto']);
        }
    }

    return ['success' => true, 'data' => [
        'suppliers' => $data['suppliers'],
        'livestock' => $data['livestock'],
        'accounts'  => $data['accounts'],
        'purchase'  => $purchase,
        'lines'     => $lines,
        'manual'    => $pay['manual'],
    ]];
}

/** Old one-line version, never called (delete it when you want). */
function dt_act_purchaseeditlookups_v1(PDO $pdo): array
{
    $id  = max(0, (int)($_POST['purchaseid'] ?? 0));
    $row = dt_q($pdo, dt_purchase_sql('WHERE p.`' . BF_PURCHASES['id'] . '` = :id'), ['id' => $id])->fetch();
    if (!is_array($row)) {
        throw new DtFail('Purchase not found.');
    }
    $purchase = dt_purchase_row($row);
    if (!$purchase['editable']) {
        throw new DtFail('Edit this purchase in Purchases page.', true);
    }

    $i    = BF_PURCHASEITEMS;
    $line = dt_q(
        $pdo,
        "SELECT `{$i['livestockid']}` AS livestockid, `{$i['quantity']}` AS quantity, `{$i['linetotal']}` AS linetotal, `{$i['priceeach']}` AS priceeach, `{$i['stockadded']}` AS stockadded
           FROM `{$i['table']}` WHERE `{$i['purchaseid']}` = :id AND `{$i['itemtype']}` = 'Livestock'",
        ['id' => $id]
    )->fetch();
    if (!is_array($line)) {
        throw new DtFail('Edit this purchase in Purchases page.', true);
    }

    $pay  = dt_purchase_payments($pdo, $id);
    $data = dt_act_purchaselookups($pdo)['data'];
    foreach ($data['livestock'] as $k => $a) {
        if ((int)$a['livestockid'] === (int)$line['livestockid']) {
            $data['livestock'][$k]['currentstock'] = max(0, (int)$a['currentstock'] - (int)$line['stockadded']);
        }
    }
    foreach ($data['accounts'] as $k => $a) {
        if ($pay['account'] > 0 && (int)$a['accountid'] === $pay['account']) {
            $data['accounts'][$k]['balance'] = dt_signed_decimal(dt_sum_to_minor((string)$a['balance']) + $pay['auto']);
        }
    }

    return ['success' => true, 'data' => [
        'suppliers' => $data['suppliers'],
        'livestock' => $data['livestock'],
        'accounts'  => $data['accounts'],
        'purchase'  => $purchase,
        'line'      => [
            'livestockid' => (int)$line['livestockid'],
            'quantity'    => (int)explode('.', (string)$line['quantity'])[0],
            'linetotal' => dt_signed_decimal(dt_sum_to_minor((string)$line['linetotal'])),
            'priceeach' => dt_signed_decimal(dt_sum_to_minor((string)$line['priceeach'])),
        ],
        'manual'    => $pay['manual'],
    ]];
}

/**
 * Update a purchase with one livestock line (one transaction).
 * Lock order: purchase, old line, livestock rows (old and new, ascending id), accounts (ascending id).
 * Stock: the old stockadded comes out, the new quantity goes in (never below 0, never above DT_MAX_STOCK).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On invalid input or a broken rule.
 */
function dt_act_purchaseupdate(PDO $pdo): array
{
    $id = max(0, (int)($_POST['purchaseid'] ?? 0));
    $d  = dt_add_purchase_accounts(dt_read_purchase_input()); // NEW

    return dt_transaction(static function (PDO $pdo) use ($id, $d): array {
        $p = BF_PURCHASES;
        $i = BF_PURCHASEITEMS;
        $s = BF_LIVESTOCK;

        /* a. Lock the purchase and its lines. */
        $head = dt_q(
            $pdo,
            "SELECT `{$p['paid']}` AS paidamount, `{$p['account']}` AS accountid FROM `{$p['table']}` WHERE `{$p['id']}` = :id FOR UPDATE",
            ['id' => $id]
        )->fetch();
        if (!is_array($head)) {
            throw new DtFail('Purchase not found.', false, 'purchaseid');
        }
        $old = dt_q(
            $pdo,
            "SELECT `{$i['itemtype']}` AS itemtype, `{$i['livestockid']}` AS livestockid, `{$i['stockadded']}` AS stockadded
               FROM `{$i['table']}` WHERE `{$i['purchaseid']}` = :id ORDER BY `{$i['id']}` ASC FOR UPDATE",
            ['id' => $id]
        )->fetchAll();
        if ($old === []) {
            throw new DtFail('Cannot change purchase #' . $id . ': edit this purchase in Purchases page.', true);
        }
        $back = [];
        foreach ($old as $o) {
            if ((string)$o['itemtype'] !== 'Livestock') {
                throw new DtFail('Cannot change purchase #' . $id . ': edit this purchase in Purchases page.', true);
            }
            $lid        = (int)$o['livestockid'];
            $back[$lid] = ($back[$lid] ?? 0) + (int)$o['stockadded'];
        }
        $oldPaid    = dt_sum_to_minor((string)$head['paidamount']);
        $oldAccount = (int)($head['accountid'] ?? 0);
        $pay        = dt_purchase_payments($pdo, $id);

        /* b. Supplier (None is created once when needed). */
        if ($d['nosupplier']) {
            $d['supplierid'] = dt_none_supplier_id($pdo);
        }
        $supplier = dt_q($pdo, 'SELECT name FROM suppliers WHERE supplierid = :id', ['id' => $d['supplierid']])->fetchColumn();
        if ($supplier === false) {
            throw new DtFail('The selected supplier does not exist.', false, 'supplierid');
        }
        $supplier = (string)$supplier;

        /* c. Payments entered on the Payments page: the paid amount cannot change here. */
        if ($pay['manual'] && $d['paid'] !== $oldPaid) {
            throw new DtFail('Cannot change the paid amount: this purchase has payments entered on the Payments page. Change those payments instead.', false, 'paidamount');
        }
        $newAccount   = $pay['manual'] ? $oldAccount : $d['accountid'];
        $accountLabel = '';
        if (!$pay['manual'] && $d['paid'] > 0) {
            $account = dt_q($pdo, 'SELECT accounttype, code, accountname FROM accounts WHERE accountid = :id', ['id' => $d['accountid']])->fetch();
            if (!is_array($account)) {
                throw new DtFail('The selected account does not exist.', false, 'paidfromaccountid');
            }
            if ((string)$account['accounttype'] !== 'Assets') {
                throw new DtFail('The paying account must be an Assets account.', false, 'paidfromaccountid');
            }
            $accountLabel = (string)$account['code'] . ' ' . (string)$account['accountname'];
        }

        $payableId = dt_purchase_check_accounts($pdo, $d); // NEW: server validation of the double entry accounts

        /* d. Locks: livestock rows (old and new, ascending), then accounts (ascending). */
        $first = [];
        foreach ($d['lines'] as $k => $l) {
            $first[$l['livestockid']] ??= $k + 1;
        }
        $ids = array_keys($first);
        foreach (array_keys($back) as $lid) {
            $ids[] = $lid;
        }
        $animals = dt_lock_livestock_set($pdo, $ids, $first);
        dt_lock_accounts($pdo, [$oldAccount, $pay['account'], $newAccount]);

        /* e. Stock: old animals out, new animals in (SUM per animal). */
        $stock = [];
        foreach ($animals as $lid => $a) {
            $stock[$lid] = (int)$a['stock'];
        }
        foreach ($back as $lid => $qty) {
            $stock[$lid] -= $qty;
            if ($stock[$lid] < 0) {
                throw new DtFail('Cannot change: ' . number_format(-$stock[$lid]) . ' animals of ' . $animals[$lid]['name'] . ' were already sold.', false, 'lines');
            }
        }
        foreach ($d['lines'] as $k => $l) {
            $lid          = $l['livestockid'];
            $stock[$lid] += $l['qty'];
            if ($stock[$lid] > DT_MAX_STOCK) {
                throw new DtFail('Cannot purchase: ' . $animals[$lid]['name'] . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', false, 'lines:' . ($k + 1) . ':quantity');
            }
        }

        /* f. Balance rule: the automatic payment of this purchase is given back before the new one is checked. */
        if (!$pay['manual'] && $d['paid'] > 0) {
            $available = (dt_account_balances($pdo, $d['accountid'])[$d['accountid']] ?? 0) + ($pay['account'] === $d['accountid'] ? $pay['auto'] : 0);
            if ($d['paid'] > $available) {
                throw new DtFail(
                    'Insufficient balance in ' . $accountLabel . ': available ' . dt_format_minor($available) . ', required ' . dt_format_minor($d['paid']) . '.',
                    false,
                    'paidamount'
                );
            }
        }

        /* g. Header (with the payable account), then the lines are replaced (each with its debit account). */
        $accountValue = $pay['manual'] ? ($oldAccount > 0 ? $oldAccount : null) : ($d['paid'] > 0 ? $d['accountid'] : null);
        dt_q(
            $pdo,
            "UPDATE `{$p['table']}` SET `{$p['supplierid']}` = :sup, `{$p['date']}` = :dt, `{$p['reference']}` = :ref, `{$p['total']}` = :tot,
                    `{$p['paid']}` = :pd, `{$p['account']}` = :acc, `payableaccountid` = :pay, `{$p['note']}` = :nt WHERE `{$p['id']}` = :id",
            [
                'sup' => $d['supplierid'],
                'dt'  => $d['date'],
                'ref' => $d['reference'],
                'tot' => dt_minor_to_decimal($d['total'], 2),
                'pd'  => dt_minor_to_decimal($d['paid'], 2),
                'acc' => $accountValue,
                'pay' => $payableId > 0 ? $payableId : null,
                'nt'  => $d['note'],
                'id'  => $id,
            ]
        );
        dt_q($pdo, "DELETE FROM `{$i['table']}` WHERE `{$i['purchaseid']}` = :id", ['id' => $id]);
        $ins = $pdo->prepare(
            "INSERT INTO `{$i['table']}` (`{$i['purchaseid']}`, `{$i['itemtype']}`, `{$i['livestockid']}`, `{$i['productid']}`, `{$i['quantity']}`, `{$i['costeach']}`, `{$i['priceeach']}`, `{$i['linetotal']}`, `{$i['stockadded']}`, `debitaccountid`)
             VALUES (:p, 'Livestock', :l, NULL, :q, :u, :sp, :lt, :sa, :da)"
        );
        foreach ($d['lines'] as $l) {
            $ins->execute([
                'p'  => $id,
                'l'  => $l['livestockid'],
                'q'  => dt_minor_to_decimal($l['qty'] * (10 ** DT_QTY_SCALE), DT_QTY_SCALE),
                'u'  => dt_minor_to_decimal($l['costeach'], 2),
                'sp' => dt_minor_to_decimal($l['priceeach'], 2),
                'lt' => dt_minor_to_decimal($l['linetotal'], 2),
                'sa' => $l['qty'],
                'da' => $l['debit'],
            ]);
        }

        /* h. Stock rows (ascending id order, same as the locks). */
        ksort($stock);
        foreach ($stock as $lid => $qty) {
            if ($qty !== (int)$animals[$lid]['stock']) {
                dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q WHERE `{$s['id']}` = :id", ['q' => $qty, 'id' => $lid]);
            }
        }

        /* h1. Double entry: the old journal entry is replaced by the new one (same transaction). */
        dt_journal_delete($pdo, 'purchase', $id);
        dt_journal_post(
            $pdo,
            'purchase',
            $id,
            $d['date'],
            'Purchase #' . $id . ' ' . $supplier,
            dt_journal_purchase_lines(dt_wavg_lines($d['lines'], $animals, $back), $d['paid'], (int)$newAccount, $payableId)
        );

        /* h2. The latest line of each animal decides its Cost Each and Price Each. */
        $latest = [];
        foreach ($d['lines'] as $l) {
            $latest[$l['livestockid']] = $l;
        }
        ksort($latest);
        foreach ($latest as $lid => $l) {
            dt_q(
                $pdo,
                "UPDATE `{$s['table']}` SET `{$s['cost']}` = :c, `{$s['price']}` = :p WHERE `{$s['id']}` = :id",
                ['c' => dt_minor_to_decimal($l['costeach'], 2), 'p' => dt_minor_to_decimal($l['priceeach'], 2), 'id' => $lid]
            );
        }

        /* i. Automatic payment row (skipped when payments were entered on the Payments page). */
        if (!$pay['manual']) {
            dt_sync_payment($pdo, $id, $d['supplierid'], $d['accountid'], $d['paid'], $d['date']);
        }

        dt_log_purchase($pdo, 'Update', 'Purchase updated: #' . $id . ' ' . $supplier);

        return ['success' => true, 'message' => 'Purchase #' . $id . ' updated.', 'purchaseid' => $id];
    });
}

/** Old version, never called (delete it when you want). */
function dt_act_purchaseupdate_old2(PDO $pdo): array
{
    $id = max(0, (int)($_POST['purchaseid'] ?? 0));
    $d  = dt_read_purchase_input();

    return dt_transaction(static function (PDO $pdo) use ($id, $d): array {
        $p = BF_PURCHASES;
        $i = BF_PURCHASEITEMS;
        $s = BF_LIVESTOCK;

        /* a. Lock the purchase and its lines. */
        $head = dt_q(
            $pdo,
            "SELECT `{$p['paid']}` AS paidamount, `{$p['account']}` AS accountid FROM `{$p['table']}` WHERE `{$p['id']}` = :id FOR UPDATE",
            ['id' => $id]
        )->fetch();
        if (!is_array($head)) {
            throw new DtFail('Purchase not found.', false, 'purchaseid');
        }
        $old = dt_q(
            $pdo,
            "SELECT `{$i['itemtype']}` AS itemtype, `{$i['livestockid']}` AS livestockid, `{$i['stockadded']}` AS stockadded
               FROM `{$i['table']}` WHERE `{$i['purchaseid']}` = :id ORDER BY `{$i['id']}` ASC FOR UPDATE",
            ['id' => $id]
        )->fetchAll();
        if ($old === []) {
            throw new DtFail('Cannot change purchase #' . $id . ': edit this purchase in Purchases page.', true);
        }
        $back = [];
        foreach ($old as $o) {
            if ((string)$o['itemtype'] !== 'Livestock') {
                throw new DtFail('Cannot change purchase #' . $id . ': edit this purchase in Purchases page.', true);
            }
            $lid        = (int)$o['livestockid'];
            $back[$lid] = ($back[$lid] ?? 0) + (int)$o['stockadded'];
        }
        $oldPaid    = dt_sum_to_minor((string)$head['paidamount']);
        $oldAccount = (int)($head['accountid'] ?? 0);
        $pay        = dt_purchase_payments($pdo, $id);

        /* b. Supplier (None is created once when needed). */
        if ($d['nosupplier']) {
            $d['supplierid'] = dt_none_supplier_id($pdo);
        }
        $supplier = dt_q($pdo, 'SELECT name FROM suppliers WHERE supplierid = :id', ['id' => $d['supplierid']])->fetchColumn();
        if ($supplier === false) {
            throw new DtFail('The selected supplier does not exist.', false, 'supplierid');
        }
        $supplier = (string)$supplier;

        /* c. Payments entered on the Payments page: the paid amount cannot change here. */
        if ($pay['manual'] && $d['paid'] !== $oldPaid) {
            throw new DtFail('Cannot change the paid amount: this purchase has payments entered on the Payments page. Change those payments instead.', false, 'paidamount');
        }
        $newAccount   = $pay['manual'] ? $oldAccount : $d['accountid'];
        $accountLabel = '';
        if (!$pay['manual'] && $d['paid'] > 0) {
            $account = dt_q($pdo, 'SELECT accounttype, code, accountname FROM accounts WHERE accountid = :id', ['id' => $d['accountid']])->fetch();
            if (!is_array($account)) {
                throw new DtFail('The selected account does not exist.', false, 'paidfromaccountid');
            }
            if ((string)$account['accounttype'] !== 'Assets') {
                throw new DtFail('The paying account must be an Assets account.', false, 'paidfromaccountid');
            }
            $accountLabel = (string)$account['code'] . ' ' . (string)$account['accountname'];
        }

        /* d. Locks: livestock rows (old and new, ascending), then accounts (ascending). */
        $first = [];
        foreach ($d['lines'] as $k => $l) {
            $first[$l['livestockid']] ??= $k + 1;
        }
        $ids = array_keys($first);
        foreach (array_keys($back) as $lid) {
            $ids[] = $lid;
        }
        $animals = dt_lock_livestock_set($pdo, $ids, $first);
        dt_lock_accounts($pdo, [$oldAccount, $pay['account'], $newAccount]);

        /* e. Stock: old animals out, new animals in (SUM per animal). */
        $stock = [];
        foreach ($animals as $lid => $a) {
            $stock[$lid] = (int)$a['stock'];
        }
        foreach ($back as $lid => $qty) {
            $stock[$lid] -= $qty;
            if ($stock[$lid] < 0) {
                throw new DtFail('Cannot change: ' . number_format(-$stock[$lid]) . ' animals of ' . $animals[$lid]['name'] . ' were already sold.', false, 'lines');
            }
        }
        foreach ($d['lines'] as $k => $l) {
            $lid          = $l['livestockid'];
            $stock[$lid] += $l['qty'];
            if ($stock[$lid] > DT_MAX_STOCK) {
                throw new DtFail('Cannot purchase: ' . $animals[$lid]['name'] . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', false, 'lines:' . ($k + 1) . ':quantity');
            }
        }

        /* f. Balance rule: the automatic payment of this purchase is given back before the new one is checked. */
        if (!$pay['manual'] && $d['paid'] > 0) {
            $available = (dt_account_balances($pdo, $d['accountid'])[$d['accountid']] ?? 0) + ($pay['account'] === $d['accountid'] ? $pay['auto'] : 0);
            if ($d['paid'] > $available) {
                throw new DtFail(
                    'Insufficient balance in ' . $accountLabel . ': available ' . dt_format_minor($available) . ', required ' . dt_format_minor($d['paid']) . '.',
                    false,
                    'paidamount'
                );
            }
        }

        /* g. Header, then the lines are replaced. */
        $accountValue = $pay['manual'] ? ($oldAccount > 0 ? $oldAccount : null) : ($d['paid'] > 0 ? $d['accountid'] : null);
        dt_q(
            $pdo,
            "UPDATE `{$p['table']}` SET `{$p['supplierid']}` = :sup, `{$p['date']}` = :dt, `{$p['reference']}` = :ref, `{$p['total']}` = :tot,
                    `{$p['paid']}` = :pd, `{$p['account']}` = :acc, `{$p['note']}` = :nt WHERE `{$p['id']}` = :id",
            [
                'sup' => $d['supplierid'],
                'dt'  => $d['date'],
                'ref' => $d['reference'],
                'tot' => dt_minor_to_decimal($d['total'], 2),
                'pd'  => dt_minor_to_decimal($d['paid'], 2),
                'acc' => $accountValue,
                'nt'  => $d['note'],
                'id'  => $id,
            ]
        );
        dt_q($pdo, "DELETE FROM `{$i['table']}` WHERE `{$i['purchaseid']}` = :id", ['id' => $id]);
        $ins = $pdo->prepare(
            "INSERT INTO `{$i['table']}` (`{$i['purchaseid']}`, `{$i['itemtype']}`, `{$i['livestockid']}`, `{$i['productid']}`, `{$i['quantity']}`, `{$i['costeach']}`, `{$i['priceeach']}`, `{$i['linetotal']}`, `{$i['stockadded']}`)
             VALUES (:p, 'Livestock', :l, NULL, :q, :u, :sp, :lt, :sa)"
        );
        foreach ($d['lines'] as $l) {
            $ins->execute([
                'p'  => $id,
                'l'  => $l['livestockid'],
                'q'  => dt_minor_to_decimal($l['qty'] * (10 ** DT_QTY_SCALE), DT_QTY_SCALE),
                'u'  => dt_minor_to_decimal($l['costeach'], 2),
                'sp' => dt_minor_to_decimal($l['priceeach'], 2),
                'lt' => dt_minor_to_decimal($l['linetotal'], 2),
                'sa' => $l['qty'],
            ]);
        }

        /* h. Stock rows (ascending id order, same as the locks). */
        ksort($stock);
        foreach ($stock as $lid => $qty) {
            if ($qty !== (int)$animals[$lid]['stock']) {
                dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q WHERE `{$s['id']}` = :id", ['q' => $qty, 'id' => $lid]);
            }
        }

        /* h1. Double entry: the old journal entry is replaced by the new one (same transaction). */
        dt_journal_delete($pdo, 'purchase', $id);
        dt_journal_post(
            $pdo,
            'purchase',
            $id,
            $d['date'],
            'Purchase #' . $id . ' ' . $supplier,
            dt_journal_purchase_lines($pdo, $d['total'], $d['paid'], (int)$newAccount)
        );

        /* h2. The latest line of each animal decides its Cost Each and Price Each. */
        $latest = [];
        foreach ($d['lines'] as $l) {
            $latest[$l['livestockid']] = $l;
        }
        ksort($latest);
        foreach ($latest as $lid => $l) {
            dt_q(
                $pdo,
                "UPDATE `{$s['table']}` SET `{$s['cost']}` = :c, `{$s['price']}` = :p WHERE `{$s['id']}` = :id",
                ['c' => dt_minor_to_decimal($l['costeach'], 2), 'p' => dt_minor_to_decimal($l['priceeach'], 2), 'id' => $lid]
            );
        }

        /* i. Automatic payment row (skipped when payments were entered on the Payments page). */
        if (!$pay['manual']) {
            dt_sync_payment($pdo, $id, $d['supplierid'], $d['accountid'], $d['paid'], $d['date']);
        }

        dt_log_purchase($pdo, 'Update', 'Purchase updated: #' . $id . ' ' . $supplier);

        return ['success' => true, 'message' => 'Purchase #' . $id . ' updated.', 'purchaseid' => $id];
    });
}

/** Old one-line version, never called (delete it when you want). */
function dt_act_purchaseupdate_v1(PDO $pdo): array
{
    $id = max(0, (int)($_POST['purchaseid'] ?? 0));
    $d  = dt_read_purchase_input();

    return dt_transaction(static function (PDO $pdo) use ($id, $d): array {
        $p = BF_PURCHASES;
        $i = BF_PURCHASEITEMS;
        $s = BF_LIVESTOCK;

        /* a. Lock the purchase and its lines. */
        $head = dt_q(
            $pdo,
            "SELECT `{$p['paid']}` AS paidamount, `{$p['account']}` AS accountid FROM `{$p['table']}` WHERE `{$p['id']}` = :id FOR UPDATE",
            ['id' => $id]
        )->fetch();
        if (!is_array($head)) {
            throw new DtFail('Purchase not found.', false, 'purchaseid');
        }
        $lines = dt_q(
            $pdo,
            "SELECT `{$i['id']}` AS itemid, `{$i['itemtype']}` AS itemtype, `{$i['livestockid']}` AS livestockid, `{$i['stockadded']}` AS stockadded
               FROM `{$i['table']}` WHERE `{$i['purchaseid']}` = :id ORDER BY `{$i['id']}` ASC FOR UPDATE",
            ['id' => $id]
        )->fetchAll();
        if (count($lines) !== 1 || (string)$lines[0]['itemtype'] !== 'Livestock') {
            throw new DtFail('Cannot change purchase #' . $id . ': edit this purchase in Purchases page.', true);
        }
        $oldItem    = (int)$lines[0]['itemid'];
        $oldLid     = (int)$lines[0]['livestockid'];
        $oldAdded   = (int)$lines[0]['stockadded'];
        $oldPaid    = dt_sum_to_minor((string)$head['paidamount']);
        $oldAccount = (int)($head['accountid'] ?? 0);
        $pay        = dt_purchase_payments($pdo, $id);

        /* b. Supplier (None is created once when needed). */
        if ($d['nosupplier']) {
            $d['supplierid'] = dt_none_supplier_id($pdo);
        }
        $supplier = dt_q($pdo, 'SELECT name FROM suppliers WHERE supplierid = :id', ['id' => $d['supplierid']])->fetchColumn();
        if ($supplier === false) {
            throw new DtFail('The selected supplier does not exist.', false, 'supplierid');
        }
        $supplier = (string)$supplier;

        /* c. Payments entered on the Payments page: the paid amount cannot change here. */
        if ($pay['manual'] && $d['paid'] !== $oldPaid) {
            throw new DtFail('Cannot change the paid amount: this purchase has payments entered on the Payments page. Change those payments instead.', false, 'paidamount');
        }
        $newAccount   = $pay['manual'] ? $oldAccount : $d['accountid'];
        $accountLabel = '';
        if (!$pay['manual'] && $d['paid'] > 0) {
            $account = dt_q($pdo, 'SELECT accounttype, code, accountname FROM accounts WHERE accountid = :id', ['id' => $d['accountid']])->fetch();
            if (!is_array($account)) {
                throw new DtFail('The selected account does not exist.', false, 'paidfromaccountid');
            }
            if ((string)$account['accounttype'] !== 'Assets') {
                throw new DtFail('The paying account must be an Assets account.', false, 'paidfromaccountid');
            }
            $accountLabel = (string)$account['code'] . ' ' . (string)$account['accountname'];
        }

        /* d. Locks: livestock rows (old and new, ascending), then accounts (ascending). */
        $ids = array_values(array_unique([$oldLid, $d['livestockid']]));
        sort($ids);
        $animals = [];
        foreach ($ids as $lid) {
            $animals[$lid] = dt_lock_livestock($pdo, $lid, $lid === $d['livestockid'] ? 'livestockid' : '');
        }
        dt_lock_accounts($pdo, [$oldAccount, $pay['account'], $newAccount]);

        /* e. Stock: old animals out, new animals in. */
        $stock = [];
        foreach ($animals as $lid => $a) {
            $stock[$lid] = (int)$a['stock'];
        }
        $stock[$oldLid] -= $oldAdded;
        if ($stock[$oldLid] < 0) {
            throw new DtFail('Cannot change: ' . number_format(-$stock[$oldLid]) . ' animals of ' . $animals[$oldLid]['name'] . ' were already sold.', false, 'quantity');
        }
        $stock[$d['livestockid']] += $d['qty'];
        if ($stock[$d['livestockid']] > DT_MAX_STOCK) {
            throw new DtFail('Cannot purchase: ' . $animals[$d['livestockid']]['name'] . ' stock would exceed ' . number_format(DT_MAX_STOCK) . '.', false, 'quantity');
        }

        /* f. Balance rule: the automatic payment of this purchase is given back before the new one is checked. */
        if (!$pay['manual'] && $d['paid'] > 0) {
            $available = (dt_account_balances($pdo, $d['accountid'])[$d['accountid']] ?? 0) + ($pay['account'] === $d['accountid'] ? $pay['auto'] : 0);
            if ($d['paid'] > $available) {
                throw new DtFail(
                    'Insufficient balance in ' . $accountLabel . ': available ' . dt_format_minor($available) . ', required ' . dt_format_minor($d['paid']) . '.',
                    false,
                    'paidamount'
                );
            }
        }

        /* g. Header and the single line. */
        $accountValue = $pay['manual'] ? ($oldAccount > 0 ? $oldAccount : null) : ($d['paid'] > 0 ? $d['accountid'] : null);
        dt_q(
            $pdo,
            "UPDATE `{$p['table']}` SET `{$p['supplierid']}` = :sup, `{$p['date']}` = :dt, `{$p['reference']}` = :ref, `{$p['total']}` = :tot,
                    `{$p['paid']}` = :pd, `{$p['account']}` = :acc, `{$p['note']}` = :nt WHERE `{$p['id']}` = :id",
            [
                'sup' => $d['supplierid'],
                'dt'  => $d['date'],
                'ref' => $d['reference'],
                'tot' => dt_minor_to_decimal($d['total'], 2),
                'pd'  => dt_minor_to_decimal($d['paid'], 2),
                'acc' => $accountValue,
                'nt'  => $d['note'],
                'id'  => $id,
            ]
        );
        dt_q(
            $pdo,
            "UPDATE `{$i['table']}` SET `{$i['livestockid']}` = :l, `{$i['quantity']}` = :q, `{$i['costeach']}` = :u, `{$i['priceeach']}` = :sp, `{$i['linetotal']}` = :lt, `{$i['stockadded']}` = :sa
              WHERE `{$i['id']}` = :id",
            [
                'l'  => $d['livestockid'],
                'q'  => dt_minor_to_decimal($d['qty'] * (10 ** DT_QTY_SCALE), DT_QTY_SCALE),
                'u'  => dt_minor_to_decimal($d['costeach'], 2),
                'sp' => dt_minor_to_decimal($d['priceeach'], 2),
                'lt' => dt_minor_to_decimal($d['total'], 2),
                'sa' => $d['qty'],
                'id' => $oldItem,
            ]
        );

        /* h. Stock rows (ascending id order, same as the locks). */
        ksort($stock);
        foreach ($stock as $lid => $qty) {
            if ($qty !== (int)$animals[$lid]['stock']) {
                dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q WHERE `{$s['id']}` = :id", ['q' => $qty, 'id' => $lid]);
            }
        }

        /* h2. The purchase sets Cost Each and Price Each of the livestock item (row already locked). */
        dt_q(
            $pdo,
            "UPDATE `{$s['table']}` SET `{$s['cost']}` = :c, `{$s['price']}` = :p WHERE `{$s['id']}` = :id",
            ['c' => dt_minor_to_decimal($d['costeach'], 2), 'p' => dt_minor_to_decimal($d['priceeach'], 2), 'id' => $d['livestockid']]
        );

        /* i. Automatic payment row (skipped when payments were entered on the Payments page). */
        if (!$pay['manual']) {
            dt_sync_payment($pdo, $id, $d['supplierid'], $d['accountid'], $d['paid'], $d['date']);
        }

        dt_log_purchase($pdo, 'Update', 'Purchase updated: #' . $id . ' ' . $supplier);

        return ['success' => true, 'message' => 'Purchase #' . $id . ' updated.', 'purchaseid' => $id];
    });
}

/**
 * Delete a purchase made only of livestock lines and reverse it (one transaction).
 * Blocked when it has product lines, payments entered on the Payments page, or when the stock would become negative.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When not found or blocked.
 */
function dt_act_purchasedelete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['purchaseid'] ?? 0));

    return dt_transaction(static function (PDO $pdo) use ($id): array {
        $p = BF_PURCHASES;
        $i = BF_PURCHASEITEMS;
        $s = BF_LIVESTOCK;

        $head = dt_q($pdo, "SELECT `{$p['supplierid']}` AS supplierid FROM `{$p['table']}` WHERE `{$p['id']}` = :id FOR UPDATE", ['id' => $id])->fetch();
        if (!is_array($head)) {
            throw new DtFail('Purchase not found.', false, 'purchaseid');
        }
        $name = dt_q($pdo, 'SELECT name FROM suppliers WHERE supplierid = :id', ['id' => (int)$head['supplierid']])->fetchColumn();

        $back = [];
        foreach (dt_q(
            $pdo,
            "SELECT `{$i['itemtype']}` AS itemtype, `{$i['livestockid']}` AS livestockid, `{$i['stockadded']}` AS stockadded
               FROM `{$i['table']}` WHERE `{$i['purchaseid']}` = :id FOR UPDATE",
            ['id' => $id]
        )->fetchAll() as $row) {
            if ((string)$row['itemtype'] !== 'Livestock') {
                throw new DtFail('Cannot delete purchase #' . $id . ': it has product lines. Delete it in Purchases page.', true);
            }
            $lid        = (int)$row['livestockid'];
            $back[$lid] = ($back[$lid] ?? 0) + (int)$row['stockadded'];
        }

        $pay = dt_purchase_payments($pdo, $id);
        if ($pay['manual']) {
            throw new DtFail('Cannot delete purchase #' . $id . ': it has payments entered on the Payments page. Delete those payments first.', true);
        }

        /* Stock goes down by stockadded; never below 0 (ascending id order). */
        ksort($back);
        $new = [];
        foreach ($back as $lid => $qty) {
            $animal = dt_lock_livestock($pdo, (int)$lid);
            if ((int)$animal['stock'] - $qty < 0) {
                throw new DtFail('Cannot delete: ' . number_format($qty - (int)$animal['stock']) . ' animals of ' . $animal['name'] . ' were already sold.', true);
            }
            $new[$lid] = (int)$animal['stock'] - $qty;
        }
        foreach ($new as $lid => $qty) {
            dt_q($pdo, "UPDATE `{$s['table']}` SET `{$s['stock']}` = :q WHERE `{$s['id']}` = :id", ['q' => $qty, 'id' => (int)$lid]);
        }

        dt_sync_payment($pdo, $id, 0, 0, 0, '');
        dt_journal_delete($pdo, 'purchase', $id);
        dt_q($pdo, "DELETE FROM `{$i['table']}` WHERE `{$i['purchaseid']}` = :id", ['id' => $id]);
        dt_q($pdo, "DELETE FROM `{$p['table']}` WHERE `{$p['id']}` = :id", ['id' => $id]);

        dt_log_purchase($pdo, 'Delete', 'Purchase deleted: #' . $id . ' ' . ($name === false ? '' : (string)$name));

        return ['success' => true, 'message' => 'Purchase #' . $id . ' deleted.'];
    });
}

/**
 * Customer position for the sale and quotation modals (information only). See dt_customer_position().
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When the customer does not exist.
 */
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

/* ================================================================
 * 4c. QUICK ADD ACTIONS: livestock lookups, type, status, supplier, customer, quick livestock
 * ============================================================== */

/**
 * Saved types and statuses for the Livestock modal and the quick livestock panel.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 */
function dt_act_livestocklookups(PDO $pdo): array
{
    return ['success' => true, 'data' => [
        'types'     => dt_lookup_usage_rows($pdo, BF_LIVESTOCKTYPES, BF_LIVESTOCK['type']),
        'stages'    => dt_lookup_usage_rows($pdo, BF_LIVESTOCKSTAGES, BF_LIVESTOCK['stage']),
        'jaccounts' => dt_lookup_journal_accounts($pdo),
    ]];
}

/** Old version, never called. */
function dt_act_livestocklookups_old2(PDO $pdo): array
{
    return ['success' => true, 'data' => [
        'types'    => dt_lookup_usage_rows($pdo, BF_LIVESTOCKTYPES, BF_LIVESTOCK['type']),
        'stages'   => dt_lookup_usage_rows($pdo, BF_LIVESTOCKSTAGES, BF_LIVESTOCK['stage']),
    ]];
}

/** Old version without the "used" counts, no longer called (delete it when you want). */
function dt_act_livestocklookups_old(PDO $pdo): array
{
    return ['success' => true, 'data' => ['types' => dt_lookup_types($pdo), 'statuses' => dt_lookup_statuses($pdo)]];
}

/**
 * Register a livestock type (one transaction).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload with the new row.
 *
 * @throws DtFail On invalid input or a duplicate name.
 */
function dt_act_typesave(PDO $pdo): array
{
    $name = dt_clean_lookup_name((string)($_POST['name'] ?? ''), DT_MAX_TYPE, 'Type');

    return dt_transaction(static function (PDO $pdo) use ($name): array {
        $c = BF_LIVESTOCKTYPES;
        dt_assert_lookup_free($pdo, $c, $name, 'type');
        dt_q($pdo, "INSERT INTO `{$c['table']}` (`{$c['name']}`) VALUES (:n)", ['n' => $name]);
        $id = (int)$pdo->lastInsertId();
        dt_log_livestock($pdo, 'Add', 'Livestock type added: ' . $name);

        return ['success' => true, 'message' => 'Type added successfully.', 'row' => ['livestocktypeid' => $id, 'name' => $name]];
    });
}

/**
 * Register a livestock status (one transaction).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload with the new row.
 *
 * @throws DtFail On invalid input or a duplicate name.
 */
function dt_act_stagesave(PDO $pdo): array
{
    $name = dt_clean_lookup_name((string)($_POST['name'] ?? ''), DT_MAX_STAGE, 'Stage');

    return dt_transaction(static function (PDO $pdo) use ($name): array {
        $c = BF_LIVESTOCKSTAGES;
        dt_assert_lookup_free($pdo, $c, $name, 'stage');
        dt_q($pdo, "INSERT INTO `{$c['table']}` (`{$c['name']}`) VALUES (:n)", ['n' => $name]);
        $id = (int)$pdo->lastInsertId();
        dt_log_livestock($pdo, 'Add', 'Livestock stage added: ' . $name);

        return ['success' => true, 'message' => 'Stage added successfully.', 'row' => ['livestockstageid' => $id, 'name' => $name]];
    });
}

/**
 * Quick add of a supplier (one transaction). "None" is reserved, duplicate names are allowed.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload with the new row.
 *
 * @throws DtFail On invalid input.
 */
function dt_act_suppliersave(PDO $pdo): array
{
    $d = dt_clean_party_input('Supplier', BF_NO_SUPPLIER_NAME);

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        dt_q($pdo, 'INSERT INTO suppliers (name, contact, address) VALUES (:n, :c, :a)', ['n' => $d['name'], 'c' => $d['contact'], 'a' => $d['address']]);
        $id = (int)$pdo->lastInsertId();
        dt_log_purchase($pdo, 'Add', 'Supplier added: ' . $d['name']);

        return ['success' => true, 'message' => 'Supplier added successfully.', 'row' => ['supplierid' => $id, 'name' => $d['name']]];
    });
}

/**
 * Quick add of a customer (one transaction). "Walk-in" is reserved, duplicate names are allowed.
 * The posted "contact" is stored in customers.primarycontact.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload with the new row.
 *
 * @throws DtFail On invalid input.
 */
function dt_act_customersave(PDO $pdo): array
{
    $d = dt_clean_customer_input();

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        dt_q(
            $pdo,
            'INSERT INTO customers (name, customertype, companycontact, representativename, representativecontact, address)
             VALUES (:n, :t, :c, :rn, :rc, :a)',
            ['n' => $d['name'], 't' => $d['type'], 'c' => $d['contact'], 'rn' => $d['repname'], 'rc' => $d['repcontact'], 'a' => $d['address']]
        );
        $id = (int)$pdo->lastInsertId();
        dt_log_sale($pdo, 'Add', 'Customer added: ' . $d['name'] . ' (' . $d['type'] . ')');

        return ['success' => true, 'message' => 'Customer added successfully.', 'row' => ['customerid' => $id, 'name' => $d['name'], 'customertype' => $d['type']]];
    });
}

/** Read and validate a NEW customer (same rules as pages/customers.php). Representative only for Corporate. */
function dt_clean_customer_input(): array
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

function dt_act_customersave_old(PDO $pdo): array
{
    $d = dt_clean_party_input('Customer', BF_WALKIN_NAME);

    return dt_transaction(static function (PDO $pdo) use ($d): array {
        dt_q($pdo, 'INSERT INTO customers (name, companycontact, address) VALUES (:n, :c, :a)', ['n' => $d['name'], 'c' => $d['contact'], 'a' => $d['address']]);
        $id = (int)$pdo->lastInsertId();
        dt_log_sale($pdo, 'Add', 'Customer added: ' . $d['name']);

        return ['success' => true, 'message' => 'Customer added successfully.', 'row' => ['customerid' => $id, 'name' => $d['name']]];
    });
}

/**
 * Quick add of a livestock item from the purchase modal (one transaction). Stock is always 0: the purchase adds it.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload with the new row.
 *
 * @throws DtFail On invalid input, a duplicate name, or a type or status that is not in the saved lists.
 */
/**
 * Rename a livestock type and the livestock items that use it.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On invalid input, a duplicate name or a missing row.
 */
function dt_act_typeupdate(PDO $pdo): array
{
    return dt_lookup_update($pdo, BF_LIVESTOCKTYPES, BF_LIVESTOCK['type'], 'type', 'Type', DT_MAX_TYPE);
}

/**
 * Delete a livestock type that no livestock item uses.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When not found or still used (blocked).
 */
function dt_act_typedelete(PDO $pdo): array
{
    return dt_lookup_delete($pdo, BF_LIVESTOCKTYPES, BF_LIVESTOCK['type'], 'type');
}

/**
 * Rename a livestock status and the livestock items that use it.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail On invalid input, a duplicate name or a missing row.
 */
function dt_act_stageupdate(PDO $pdo): array
{
    return dt_lookup_update($pdo, BF_LIVESTOCKSTAGES, BF_LIVESTOCK['stage'], 'stage', 'Stage', DT_MAX_STAGE);
}

/**
 * Delete a livestock status that no livestock item uses.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When not found or still used (blocked).
 */
function dt_act_stagedelete(PDO $pdo): array
{
    return dt_lookup_delete($pdo, BF_LIVESTOCKSTAGES, BF_LIVESTOCK['stage'], 'stage');
}

/**
 * Supplier position for the Purchase modal (information only). See dt_supplier_position().
 * The None supplier has no balance. The optional purchaseid is the purchase being edited (not counted).
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload.
 *
 * @throws DtFail When the supplier does not exist.
 */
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

/**
 * Quick add of a livestock item from the purchase modal (one transaction). Stock is always 0: the purchase adds it.
 *
 * @param PDO $pdo Connection.
 *
 * @return array<string,mixed> Payload with the new row.
 *
 * @throws DtFail On invalid input, a duplicate name, or a type or status that is not in the saved lists.
 */
function dt_act_livestockquicksave(PDO $pdo): array
{
    $name  = trim((string)($_POST['name'] ?? ''));
    $type  = trim((string)($_POST['type'] ?? ''));
    $stage = trim((string)($_POST['stage'] ?? ''));

    if ($name === '') {
        throw new DtFail('Name is required.', false, 'name');
    }
    if (mb_strlen($name) > DT_MAX_NAME) {
        throw new DtFail('Name is too long (maximum ' . DT_MAX_NAME . ' characters).', false, 'name');
    }
    if ($type === '') {
        throw new DtFail('Select a valid type.', false, 'type');
    }
    if ($stage === '') {
        throw new DtFail('Select a valid stage.', false, 'stage');
    }
    $cost  = '0.00'; // the purchase sets Cost Each
    $price = '0.00'; // the purchase sets Price Each

    return dt_transaction(static function (PDO $pdo) use ($name, $type, $stage, $cost, $price): array {
        $s = BF_LIVESTOCK;
        /* the same name is allowed: only the same name + type + stage is blocked (dt_assert_unique_name below) */
        dt_assert_unique_name($pdo, $name, $type, $stage, 0);
        $type  = dt_assert_lookup_exists($pdo, BF_LIVESTOCKTYPES, $type, 'type', 'Select a valid type.');
        $stage = dt_assert_lookup_exists($pdo, BF_LIVESTOCKSTAGES, $stage, 'stage', 'Select a valid stage.');
        dt_q(
            $pdo,
            "INSERT INTO `{$s['table']}` (`{$s['name']}`, `{$s['type']}`, `{$s['stock']}`, `{$s['cost']}`, `{$s['price']}`, `{$s['stage']}`) VALUES (:n, :t, :q, :c, :p, :st)",
            ['n' => $name, 't' => $type, 'q' => 0, 'c' => $cost, 'p' => $price, 'st' => $stage]
        );
        $id = (int)$pdo->lastInsertId();
        dt_log_livestock($pdo, 'Add', 'Livestock added: ' . $name);

        return ['success' => true, 'message' => 'Livestock added successfully.', 'row' => [
            'livestockid'  => $id,
            'name'         => $name,
            'type'         => $type,
            'currentstock' => 0,
            'costeach'     => $cost,
            'priceeach' => $price,
        ]];
    });
}

/** Old version that used status, no longer called (delete it when you want). */
function dt_act_livestockquicksave_oldstatus(PDO $pdo): array
{
    $name   = trim((string)($_POST['name'] ?? ''));
    $type   = trim((string)($_POST['type'] ?? ''));
    $status = trim((string)($_POST['status'] ?? ''));

    if ($name === '') {
        throw new DtFail('Name is required.', false, 'name');
    }
    if (mb_strlen($name) > DT_MAX_NAME) {
        throw new DtFail('Name is too long (maximum ' . DT_MAX_NAME . ' characters).', false, 'name');
    }
    if ($type === '') {
        throw new DtFail('Select a valid type.', false, 'type');
    }
    if ($status === '') {
        throw new DtFail('Select a valid status.', false, 'status');
    }
    $cost  = '0.00'; // the purchase sets Cost Each
    $price = '0.00'; // the purchase sets Price Each

    return dt_transaction(static function (PDO $pdo) use ($name, $type, $status, $cost, $price): array {
        $s = BF_LIVESTOCK;
        /* the same name is allowed: only the same name + type + stage is blocked (dt_assert_unique_name below) */
        dt_assert_unique_name($pdo, $name, $type, $stage, 0);
        $type   = dt_assert_lookup_exists($pdo, BF_LIVESTOCKTYPES, $type, 'type', 'Select a valid type.');
        $status = dt_assert_lookup_exists($pdo, BF_LIVESTOCKSTAGES, $status, 'status', 'Select a valid status.');
        dt_q(
            $pdo,
            "INSERT INTO `{$s['table']}` (`{$s['name']}`, `{$s['type']}`, `{$s['stock']}`, `{$s['cost']}`, `{$s['price']}`, `{$s['stage']}`) VALUES (:n, :t, :q, :c, :p, :st)",
            ['n' => $name, 't' => $type, 'q' => 0, 'c' => $cost, 'p' => $price, 'st' => $status]
        );
        $id = (int)$pdo->lastInsertId();
        dt_log_livestock($pdo, 'Add', 'Livestock added: ' . $name);

        return ['success' => true, 'message' => 'Livestock added successfully.', 'row' => [
            'livestockid'  => $id,
            'name'         => $name,
            'type'         => $type,
            'currentstock' => 0,
            'costeach'     => $cost,
            'priceeach' => $price,
        ]];
    });
}

/* ================================================================
 * 5. HTML SHELL (same look as dashboard.php): CSS, head, topbar, sidebar, footer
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
.btn-secondary:disabled { background: #545b64; border-color: #545b64; color: #ffffff; opacity: .6; }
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
.form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 0 16px; }
.helper-line { margin-top: 4px; font-size: 13px; color: var(--muted); }
.line-warn { margin-top: 4px; font-size: 13px; font-weight: 500; color: var(--warning); }
.totals-box { display: flex; flex-wrap: wrap; justify-content: flex-start; gap: 4px 24px; font-size: 14px; }
.totals-box strong { color: var(--brand-primary); }
.modal-footer .totals-box { margin-right: auto; }

/* ===== Badges ===== */
.badge { display: inline-block; padding: 2px 8px; font-size: 12.5px; font-weight: 600; line-height: 1.5; color: #ffffff; background: var(--muted); border-radius: 0; }
.badge.st-active { background: var(--brand-accent-dark); }
.badge.st-inactive { background: #6c757d; }
.badge.st-soon { background: var(--warning); }
.badge.st-expired { background: var(--danger); }

/* ===== Modals ===== */
.modal-content { border: 0; border-radius: 0; box-shadow: 0 8px 24px rgba(0, 0, 0, 0.25); }
.modal-header { background: var(--brand-primary); color: #ffffff; border-radius: 0; border-bottom: 0; padding: 10px 20px; }
.modal-header .modal-title { color: #ffffff; font-size: 16px; font-weight: 500; margin: 0; }
.modal-header .close { color: #ffffff; opacity: .9; text-shadow: none; }
.modal-header .close:hover { opacity: 1; color: #ffffff; }
.modal-footer { border-top: 1px solid var(--line); padding: 10px 20px; }
.modal-xl { max-width: min(1140px, 96vw); }

/* ===== Quotation, return lines ===== */
.lines-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin: 6px 0 8px; }
.lines-title { font-size: 15px; font-weight: 600; color: var(--brand-primary); }
.lines-table { min-width: 760px; margin-bottom: 0; font-size: 14px; }
.lines-table thead th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); white-space: nowrap; font-weight: 600; padding: 6px 8px; }
.lines-table td { vertical-align: top; padding: 6px 8px; }
.lines-table .form-control { height: 34px; padding: 4px 8px; font-size: 14px; }
.lines-table .w-qty { width: 140px; }
.lines-table .w-price { width: 150px; }
.lines-table .w-total { width: 150px; }
.lines-table .w-rm { width: 56px; }
.lines-table .ln-total-cell { text-align: right; white-space: nowrap; padding-top: 12px; font-weight: 500; }
.lines-table output { color: var(--heading); }
.lines-table.returns-table { min-width: 900px; }
.lines-table.returns-table .num-cell { text-align: right; white-space: nowrap; padding-top: 12px; }

/* ===== DataTable ===== */
#livestockTable, #salesTable, #invLinesTable { width: 100% !important; font-size: 14px; }
#livestockTable thead th, #salesTable thead th, #invLinesTable thead th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); white-space: nowrap; font-weight: 600; }
#livestockTable td, #salesTable td, #invLinesTable td { vertical-align: middle; }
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
#lName {
    padding-left: 34px;
    background-color: #ffffff;
    background-repeat: no-repeat;
    background-position: 10px center;
    background-size: 16px 16px;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%236b727b' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Ccircle cx='11' cy='11' r='8'/%3E%3Cline x1='21' y1='21' x2='16.65' y2='16.65'/%3E%3C/svg%3E");
}
#livestockTable_wrapper .dataTables_filter input {
    padding-left: 34px;
    background-color: #ffffff;
    background-repeat: no-repeat;
    background-position: 10px center;
    background-size: 16px 16px;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%236b727b' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Ccircle cx='11' cy='11' r='8'/%3E%3Cline x1='21' y1='21' x2='16.65' y2='16.65'/%3E%3C/svg%3E");
}
.page-item .page-link { color: var(--brand-primary); border-radius: 0; border-color: var(--line); font-size: 14px; }
.page-item.active .page-link { background: var(--brand-primary); border-color: var(--brand-primary); color: #ffffff; }
.page-item.disabled .page-link { color: var(--muted); }
.page-link:hover { color: var(--brand-accent-dark); background: var(--surface); }
table.dataTable thead .sorting:before, table.dataTable thead .sorting:after { opacity: .3; }

/* ===== Invoice modal (also printed on A4) ===== */
.invoice-sheet { position: relative; overflow: hidden; background: #ffffff; color: var(--text); }
.invoice-sheet > *:not(.inv-watermark) { position: relative; z-index: 1; }
.inv-watermark { position: absolute; z-index: 0; top: 50%; left: 50%; width: 60%; height: auto; transform: translate(-50%, -50%); opacity: .08; pointer-events: none; user-select: none; }
.inv-watermark-text { width: 90%; text-align: center; font-size: 56px; font-weight: 700; line-height: 1.1; color: var(--brand-primary); transform: translate(-50%, -50%) rotate(-30deg); }
.inv-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: flex-start; gap: 12px; border-bottom: 3px solid var(--brand-primary); padding-bottom: 12px; margin-bottom: 14px; }
.inv-brand { display: flex; align-items: center; gap: 12px; }
.inv-brand img { height: 56px; width: auto; max-width: 160px; object-fit: contain; display: block; }
.inv-farm { font-size: 18px; font-weight: 600; color: var(--brand-primary); }
.inv-co { font-size: 13px; color: var(--muted); max-width: 360px; }
.inv-title { text-align: right; }
.inv-title h2 { font-size: 22px; font-weight: 600; color: var(--brand-primary); letter-spacing: .5px; }
.inv-meta { display: grid; grid-template-columns: 1fr 1fr; gap: 10px 24px; margin-bottom: 14px; font-size: 14px; }
.inv-meta .lbl { color: var(--muted); font-size: 13px; }
.inv-lines { margin-bottom: 14px; }
.inv-totals { margin-left: auto; width: 100%; max-width: 380px; font-size: 14px; }
.inv-row { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 4px 0; border-bottom: 1px solid var(--line); }
.inv-row.grand { font-weight: 600; color: var(--brand-primary); border-bottom: 2px solid var(--brand-primary); }
.inv-history { list-style: none; margin: 6px 0 0; padding: 0; font-size: 13.5px; }
.inv-history li { padding: 5px 0; border-bottom: 1px solid var(--line); }
.modal-footer .inv-btns { margin-right: auto; max-width: 100%; }
.inv-btns .dt-buttons { flex-wrap: wrap; }

/* ===== Bulk sale modal, compact action buttons ===== */
.sale-head { grid-template-columns: 1fr 1fr 1fr; }
@media (max-width: 767px) { .sale-head { grid-template-columns: 1fr 1fr; } }
@media (max-width: 575px) { .sale-head { grid-template-columns: 1fr; } }
.sale-lines-scroll { max-height: 42vh; overflow: auto; border: 1px solid var(--line); }
.sale-lines-scroll .lines-table thead th { position: sticky; top: 0; z-index: 2; box-shadow: 0 1px 0 var(--line); }
#livestockTable thead th, #salesTable thead th { white-space: normal; }
#livestockTable td:last-child, #salesTable td:last-child { white-space: nowrap; font-size: 0; text-align: center; }
#livestockTable td:last-child .act-btn, #salesTable td:last-child .act-btn {
    font-size: 13px; width: 28px; height: 28px; padding: 0; margin: 0 1px;
    display: inline-flex; align-items: center; justify-content: center; vertical-align: middle;
}
#livestockTable td, #salesTable td { padding: .5rem .4rem; }
#livestockTable th.px60 { width: 44px !important; }
#livestockTable th.px140 { width: 92px !important; }
#livestockTable th.px120 { width: 86px !important; }
#livestockTable th.px220 { width: 80px !important; }
#salesTable th.px220 { width: 156px !important; }
#livestockTable .badge { white-space: normal; text-align: left; }

/* ===== Quotations and Purchases lists, view modals, customer position ===== */
#quotationsTable, #purchasesTable, #qvLinesTable, #pvLinesTable { width: 100% !important; font-size: 14px; }
#quotationsTable thead th, #purchasesTable thead th, #qvLinesTable thead th, #pvLinesTable thead th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); white-space: normal; font-weight: 600; }
#quotationsTable td, #purchasesTable td, #qvLinesTable td, #pvLinesTable td { vertical-align: middle; padding: .5rem .4rem; }
#quotationsTable td:last-child, #purchasesTable td:last-child { white-space: nowrap; font-size: 0; text-align: center; }
#quotationsTable td:last-child .act-btn, #purchasesTable td:last-child .act-btn {
    font-size: 13px; width: 28px; height: 28px; padding: 0; margin: 0 1px;
    display: inline-flex; align-items: center; justify-content: center; vertical-align: middle;
}
#quotationsTable th.px220, #purchasesTable th.px220 { width: 100px !important; }
.badge.st-sent { background: var(--info); }
.cust-pos { border: 1px solid var(--line); background: var(--surface); padding: 6px 10px; color: var(--text); }
.cust-pos .cp-nums { display: flex; flex-wrap: wrap; gap: 2px 14px; margin-top: 4px; }
.cust-pos .cp-nums strong { color: var(--heading); }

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
.px60 { width: 60px; } .px120 { width: 120px; } .px140 { width: 140px; } .px220 { width: 220px; }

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
@media (max-width: 575px) { .user-name, .chev { display: none; } .form-grid { grid-template-columns: 1fr; } .inv-meta { grid-template-columns: 1fr; } .inv-title { text-align: left; } }
@media (max-width: 419px) { .topbar-left { display: none; } }
@media (prefers-reduced-motion: reduce) { *, *::before, *::after { transition: none !important; } }

/* ===== Print: only the open quotation or purchase (A4), same rules as the invoice ===== */
@media print {
    body.qview-open, body.pview-open { background: #ffffff !important; overflow: visible !important; padding: 0 !important; display: block; }
    body.qview-open > *:not(#quotationViewModal), body.pview-open > *:not(#purchaseViewModal) { display: none !important; }
    body.qview-open #quotationViewModal, body.pview-open #purchaseViewModal { position: static !important; display: block !important; overflow: visible !important; background: #ffffff; opacity: 1 !important; }
    body.qview-open #quotationViewModal .modal-dialog, body.pview-open #purchaseViewModal .modal-dialog { max-width: none !important; width: 100% !important; margin: 0 !important; height: auto !important; max-height: none !important; transform: none !important; }
    body.qview-open #quotationViewModal .modal-content, body.pview-open #purchaseViewModal .modal-content { border: 0; box-shadow: none; height: auto !important; max-height: none !important; overflow: visible !important; }
    body.qview-open #quotationViewModal .modal-body, body.pview-open #purchaseViewModal .modal-body { overflow: visible !important; padding: 0; }
    body.qview-open #quotationViewModal .modal-header, body.qview-open #quotationViewModal .modal-footer, body.qview-open #quotationViewModal .no-print,
    body.pview-open #purchaseViewModal .modal-header, body.pview-open #purchaseViewModal .modal-footer, body.pview-open #purchaseViewModal .no-print { display: none !important; }
    body.qview-open #quotationViewModal .table-scroll, body.pview-open #purchaseViewModal .table-scroll { overflow: visible !important; }
    body.qview-open #quotationViewModal tr, body.pview-open #purchaseViewModal tr { page-break-inside: avoid; }
    body.qview-open #quotationViewModal .invoice-sheet, body.pview-open #purchaseViewModal .invoice-sheet { overflow: visible; }
    body.qview-open #quotationViewModal .inv-watermark, body.pview-open #purchaseViewModal .inv-watermark { position: fixed; }
}

/* ===== Print: only the invoice (A4), without the shell, sidebar, buttons or other modals ===== */
@media print {
    @page { size: A4; margin: 0; }
    * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    body.invoice-open { background: #ffffff !important; overflow: visible !important; padding: 0 !important; display: block; }
    body.invoice-open > *:not(#invoiceModal) { display: none !important; }
    body.invoice-open #invoiceModal { position: static !important; display: block !important; overflow: visible !important; background: #ffffff; opacity: 1 !important; }
    body.invoice-open #invoiceModal .modal-dialog { max-width: none !important; width: 100% !important; margin: 0 !important; height: auto !important; max-height: none !important; transform: none !important; }
    body.invoice-open #invoiceModal .modal-content { border: 0; box-shadow: none; height: auto !important; max-height: none !important; overflow: visible !important; }
    body.invoice-open #invoiceModal .modal-body { overflow: visible !important; padding: 0; }
    body.invoice-open #invoiceModal .modal-header,
    body.invoice-open #invoiceModal .modal-footer,
    body.invoice-open #invoiceModal .no-print { display: none !important; }
    body.invoice-open #invoiceModal .table-scroll { overflow: visible !important; }
    body.invoice-open #invoiceModal tr { page-break-inside: avoid; }
    body.invoice-open #invoiceModal .invoice-sheet { overflow: visible; }
    body.invoice-open #invoiceModal .inv-watermark { position: fixed; }
}
/* ===== Quick add: "+" button and inline panels next to the selects ===== */
.input-group-append .btn { height: 38px; border-radius: 0; }
.btn-quick-add { background: #ffffff; border: 1px solid var(--line); color: var(--brand-accent-dark); padding: 0 12px; }
.btn-quick-add:hover { background: var(--surface); color: var(--brand-accent-dark); border-color: var(--brand-accent); }
.btn-quick-add[aria-expanded="true"] { background: var(--brand-accent-dark); border-color: var(--brand-accent-dark); color: #ffffff; }
.btn-quick-add:disabled { opacity: .6; cursor: not-allowed; }
.btn-quick-add:focus, .btn-quick-add:focus-visible { outline: 3px solid var(--brand-accent); outline-offset: 2px; box-shadow: none; }
.input-group > .invalid-feedback { width: 100%; }
.quick-panel { border-left: 3px solid var(--brand-accent); background: var(--surface); padding: 12px 14px; margin-top: 8px; }
.form-grid > .quick-panel { grid-column: 1 / -1; margin: 0 0 1rem; }
.quick-panel .quick-panel { background: #ffffff; }
.quick-panel .quick-title { font-size: 14px; font-weight: 600; color: var(--brand-primary); margin-bottom: 8px; }
.quick-panel .form-group { margin-bottom: 8px; }
.quick-panel .form-control:focus, .quick-panel .btn:focus-visible { outline-color: var(--brand-accent); }
.quick-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 0 12px; }
.quick-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 4px; }
.quick-ok { margin-top: 4px; font-size: 13px; font-weight: 500; color: var(--brand-accent-dark); }
.quick-ok:empty { margin-top: 0; }
/* ===== Add Livestock: existing names shown while typing ===== */
.lv-suggest { border: 1px solid var(--line); background: #ffffff; margin-top: 2px; max-height: 220px; overflow-y: auto; box-shadow: 0 6px 16px rgba(0, 0, 0, 0.12); }
.lv-suggest-head { padding: 6px 10px; font-size: 13px; font-weight: 600; color: var(--warning); background: var(--surface); border-bottom: 1px solid var(--line); }
.lv-sug-item { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; width: 100%; padding: 7px 10px; border: 0; border-bottom: 1px solid var(--line); background: #ffffff; text-align: left; cursor: pointer; font-size: 14px; color: var(--text); }
.lv-sug-item:last-child { border-bottom: 0; }
.lv-sug-item:hover, .lv-sug-item:focus { background: rgba(22, 160, 74, 0.08); outline: none; }
.lv-sug-item:focus-visible { outline: 3px solid var(--brand-accent); outline-offset: -3px; }
.lv-sug-name { font-weight: 600; color: var(--heading); }
.lv-sug-meta { font-size: 13px; color: var(--muted); }
.lv-sug-more { padding: 6px 10px; font-size: 12.5px; color: var(--muted); }
#lOpeningInfo:empty { display: none; }
@media (max-width: 575px) {
    .quick-panel { padding: 10px; }
    .quick-grid { grid-template-columns: 1fr; }
    .quick-actions .btn { flex: 1 1 auto; }
    .btn-quick-add { padding: 0 10px; }
}
/* ===== Manage types and statuses: list, inline rename, inline delete confirm ===== */
.manage-list { max-height: 220px; overflow-y: auto; border: 1px solid var(--line); background: #ffffff; margin-bottom: 8px; }
.manage-empty { padding: 8px 10px; font-size: 13px; color: var(--muted); }
.manage-row { display: flex; align-items: center; gap: 8px; padding: 6px 10px; border-bottom: 1px solid var(--line); }
.manage-row:last-child { border-bottom: 0; }
.manage-name { flex: 1 1 auto; min-width: 0; overflow-wrap: anywhere; font-weight: 500; color: var(--heading); }
.manage-row .badge { flex: none; }
.manage-btns { flex: none; display: flex; align-items: center; gap: 4px; }
.manage-btns .act-btn {
    width: 28px; height: 28px; padding: 0; font-size: 13px;
    display: inline-flex; align-items: center; justify-content: center;
}
.manage-btns .btn-sm { white-space: nowrap; }
.manage-btns .btn:disabled { opacity: .5; cursor: not-allowed; }
.manage-btns .btn:focus-visible { outline: 3px solid var(--brand-accent); outline-offset: 2px; box-shadow: none; }
.manage-row.is-edit { align-items: flex-start; background: var(--surface); }
.manage-edit { flex: 1 1 auto; min-width: 0; }
.manage-edit .form-control { height: 34px; padding: 4px 8px; font-size: 14px; }
.manage-row.is-confirm { background: var(--surface); border-left: 3px solid var(--danger); }
.manage-q { color: var(--danger); }
@media (max-width: 575px) {
    .manage-row { flex-wrap: wrap; }
    .manage-name, .manage-edit { flex: 1 1 100%; }
    .manage-btns { width: 100%; flex-wrap: wrap; }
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
                    <a href="<?= dt_e($page) ?>" title="<?= dt_e($label) ?>"<?= $key === 'livestock' ? ' class="active" aria-current="page"' : '' ?>>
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
 * Livestock list card.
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
                  <h2 class="header-title">Livestock List</h2>
                  <div class="card-actions">
                    <button type="button" class="btn btn-success btn-sm" id="btnPurchase"><i class="fas fa-shopping-cart mr-1" aria-hidden="true"></i> Purchase Livestock</button>
                    <button type="button" class="btn btn-success btn-sm" id="btnPurchases"><i class="fas fa-list mr-1" aria-hidden="true"></i> Purchases</button>
                    <button type="button" class="btn btn-info btn-sm" id="btnSale"><i class="fas fa-cash-register mr-1" aria-hidden="true"></i> Add New Sale</button>
                    <button type="button" class="btn btn-info btn-sm" id="btnSales"><i class="fas fa-file-invoice-dollar mr-1" aria-hidden="true"></i> Sales</button>
                    <button type="button" class="btn btn-secondary btn-sm" id="btnQuotation"><i class="fas fa-file-alt mr-1" aria-hidden="true"></i> Make Quotation</button>
                    <button type="button" class="btn btn-secondary btn-sm" id="btnQuotations"><i class="fas fa-list-alt mr-1" aria-hidden="true"></i> Quotations</button>
                    <button type="button" class="btn btn-secondary btn-sm" id="btnAdjustments"><i class="fas fa-sliders-h mr-1" aria-hidden="true"></i> Adjustments</button>
                    <button type="button" class="btn btn-secondary btn-sm" id="btnExpenses"><i class="fas fa-receipt mr-1" aria-hidden="true"></i> Expenses</button>
                    <button type="button" class="btn btn-primary btn-sm" id="btnAdd"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add Livestock</button>
                  </div>
                </div>

                <table id="livestockTable" class="table table-hover table-bordered">
                  <thead>
                    <tr>
                      <th class="px60">#</th>
                      <th>Name</th>
                      <th class="px140">Type</th>
                      <th class="px140">Current Stock</th>
                      <th class="px120">Cost Each</th>
                      <th class="px120">Price Each</th>
                      <th class="px120">Stage</th>
                      <th class="px220 text-center">Action</th>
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
 * Add / edit livestock modal.
 *
 * @return void
 */
function dt_modal_livestock(): void
{
    ?>
  <div class="modal fade" id="livestockModal" tabindex="-1" role="dialog" aria-labelledby="livestockModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable" role="document">
      <form class="modal-content" id="livestockForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="livestockModalTitle">Add Livestock</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <input type="hidden" id="lId" value="0">
          <div class="form-group">
            <label for="lName">Name <span class="req">*</span></label>
            <input type="text" class="form-control" id="lName" maxlength="<?= DT_MAX_NAME ?>" required aria-describedby="lNameFb">
            <div class="invalid-feedback" id="lNameFb">Name is required.</div>
          </div>
          <div class="form-group">
            <label for="lType">Type <span class="req">*</span></label>
            <div class="input-group">
              <select class="form-control" id="lType" required aria-describedby="lTypeFb qtyOk">
                <option value="">Select type</option>
              </select>
              <div class="input-group-append">
                <button type="button" class="btn btn-quick-add btn-manage" id="btnMtyOpen" aria-expanded="false" aria-controls="mtyPanel" aria-label="Manage types" title="Manage types"><i class="fas fa-list" aria-hidden="true"></i></button>
                <button type="button" class="btn btn-quick-add" id="btnQtyAdd" aria-expanded="false" aria-controls="qtyPanel" aria-label="Add new type" title="Add new type"><i class="fas fa-plus" aria-hidden="true"></i></button>
              </div>
              <div class="invalid-feedback" id="lTypeFb">Type is required.</div>
            </div>
            <div class="quick-ok" id="qtyOk" role="status" aria-live="polite"></div>
            <div class="quick-panel" id="mtyPanel" role="group" aria-labelledby="mtyTitle" hidden>
              <div class="quick-title" id="mtyTitle">Saved types</div>
              <div class="manage-list" id="mtyList"></div>
              <div class="quick-ok" id="mtyOk" role="status" aria-live="polite"></div>
              <div class="quick-actions">
                <button type="button" class="btn btn-secondary btn-sm" id="btnMtyClose">Close</button>
              </div>
            </div>
            <div class="quick-panel" id="qtyPanel" role="group" aria-labelledby="qtyTitle" hidden>
              <div class="quick-title" id="qtyTitle">New type</div>
              <div class="form-group">
                <label for="qtyName">Type name <span class="req">*</span></label>
                <input type="text" class="form-control" id="qtyName" maxlength="<?= DT_MAX_TYPE ?>" aria-describedby="qtyNameFb">
                <div class="invalid-feedback" id="qtyNameFb" data-default="Type name is required.">Type name is required.</div>
              </div>
              <div class="quick-actions">
                <button type="button" class="btn btn-success btn-sm btn-quick-save" id="btnQtySave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
                <button type="button" class="btn btn-secondary btn-sm" id="btnQtyCancel">Cancel</button>
              </div>
            </div>
          </div>
          <div class="form-group">
            <label for="lStock">Current Stock <span class="req">*</span></label>
            <input type="number" class="form-control" id="lStock" min="0" max="<?= DT_MAX_STOCK ?>" step="1" inputmode="numeric" value="0" required aria-describedby="lStockFb">
            <div class="invalid-feedback" id="lStockFb">Enter a whole number from 0 to <?= number_format(DT_MAX_STOCK) ?>.</div>
          </div>
          <div class="form-row">
            <div class="form-group col-sm-6">
              <label for="lCostEach">Cost Each <span class="req">*</span></label>
              <input type="number" class="form-control" id="lCostEach" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0.00" required aria-describedby="lCostEachFb">
              <div class="invalid-feedback" id="lCostEachFb">Cost each must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group col-sm-6">
              <label for="lpriceeach">Price Each <span class="req">*</span></label>
              <input type="number" class="form-control" id="lpriceeach" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0.00" required aria-describedby="lpriceeachFb">
              <div class="invalid-feedback" id="lpriceeachFb">Price Each must be 0 or more, with up to 2 decimals.</div>
            </div>
          </div>
          <div id="lOpeningWrap" hidden>
            <div class="alert alert-info py-2 mb-3" id="lOpeningInfo" role="status" aria-live="polite"></div>
            <div class="form-row">
              <div class="form-group col-sm-6">
                <label for="lInvAccount">Inventory Account (Debit) <span class="req" id="lInvReq">*</span></label>
                <select class="form-control" id="lInvAccount" aria-describedby="lInvAccountFb"><option value="">Select account</option></select>
                <div class="invalid-feedback" id="lInvAccountFb" data-default="Select the Inventory (debit) account.">Select the Inventory (debit) account.</div>
              </div>
              <div class="form-group col-sm-6">
                <label for="lEquityAccount">Opening Balance / Revenue (Credit) <span class="req" id="lEqReq">*</span></label>
                <select class="form-control" id="lEquityAccount" aria-describedby="lEquityAccountFb"><option value="">Select account</option></select>
                <div class="invalid-feedback" id="lEquityAccountFb" data-default="Select the Opening Balance / Revenue (credit) account.">Select the Opening Balance / Revenue (credit) account.</div>
              </div>
            </div>
          </div>
          <div class="form-group mb-0">
            <label for="lStage">Stage <span class="req">*</span></label>
            <div class="input-group">
              <select class="form-control" id="lStage" required aria-describedby="lStageFb QsgOk">
                <option value="">Select stage</option>
              </select>
              <div class="input-group-append">
                <button type="button" class="btn btn-quick-add btn-manage" id="btnMsgOpen" aria-expanded="false" aria-controls="MsgPanel" aria-label="Manage stages" title="Manage stages"><i class="fas fa-list" aria-hidden="true"></i></button>
                <button type="button" class="btn btn-quick-add" id="btnQsgAdd" aria-expanded="false" aria-controls="QsgPanel" aria-label="Add new stage" title="Add new stage"><i class="fas fa-plus" aria-hidden="true"></i></button>
              </div>
              <div class="invalid-feedback" id="lStageFb">Stage is required.</div>
            </div>
            <div class="quick-ok" id="QsgOk" role="status" aria-live="polite"></div>
            <div class="quick-panel" id="MsgPanel" role="group" aria-labelledby="MsgTitle" hidden>
              <div class="quick-title" id="MsgTitle">Saved stages</div>
              <div class="manage-list" id="MsgList"></div>
              <div class="quick-ok" id="MsgOk" role="status" aria-live="polite"></div>
              <div class="quick-actions">
                <button type="button" class="btn btn-secondary btn-sm" id="btnMsgClose">Close</button>
              </div>
            </div>
            <div class="quick-panel" id="QsgPanel" role="group" aria-labelledby="QsgTitle" hidden>
              <div class="quick-title" id="QsgTitle">New stage</div>
              <div class="form-group">
                <label for="QsgName">Stage name <span class="req">*</span></label>
                <input type="text" class="form-control" id="QsgName" maxlength="<?= DT_MAX_STAGE ?>" aria-describedby="QsgNameFb">
                <div class="invalid-feedback" id="QsgNameFb" data-default="Stage name is required.">Stage name is required.</div>
              </div>
              <div class="quick-actions">
                <button type="button" class="btn btn-success btn-sm btn-quick-save" id="btnQsgSave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
                <button type="button" class="btn btn-secondary btn-sm" id="btnQsgCancel">Cancel</button>
              </div>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="submit" class="btn btn-success btn-sm" id="btnSaveLivestock"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
<?php
}

/** Old version (Equity label), never called. */
function dt_modal_livestock_v1(): void
{
    ?>
  <div class="modal fade" id="livestockModal" tabindex="-1" role="dialog" aria-labelledby="livestockModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable" role="document">
      <form class="modal-content" id="livestockForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="livestockModalTitle">Add Livestock</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <input type="hidden" id="lId" value="0">
          <div class="form-group">
            <label for="lName">Name <span class="req">*</span></label>
            <input type="text" class="form-control" id="lName" maxlength="<?= DT_MAX_NAME ?>" required aria-describedby="lNameFb">
            <div class="invalid-feedback" id="lNameFb">Name is required.</div>
          </div>
          <div class="form-group">
            <label for="lType">Type <span class="req">*</span></label>
            <div class="input-group">
              <select class="form-control" id="lType" required aria-describedby="lTypeFb qtyOk">
                <option value="">Select type</option>
              </select>
              <div class="input-group-append">
                <button type="button" class="btn btn-quick-add btn-manage" id="btnMtyOpen" aria-expanded="false" aria-controls="mtyPanel" aria-label="Manage types" title="Manage types"><i class="fas fa-list" aria-hidden="true"></i></button>
                <button type="button" class="btn btn-quick-add" id="btnQtyAdd" aria-expanded="false" aria-controls="qtyPanel" aria-label="Add new type" title="Add new type"><i class="fas fa-plus" aria-hidden="true"></i></button>
              </div>
              <div class="invalid-feedback" id="lTypeFb">Type is required.</div>
            </div>
            <div class="quick-ok" id="qtyOk" role="status" aria-live="polite"></div>
            <div class="quick-panel" id="mtyPanel" role="group" aria-labelledby="mtyTitle" hidden>
              <div class="quick-title" id="mtyTitle">Saved types</div>
              <div class="manage-list" id="mtyList"></div>
              <div class="quick-ok" id="mtyOk" role="status" aria-live="polite"></div>
              <div class="quick-actions">
                <button type="button" class="btn btn-secondary btn-sm" id="btnMtyClose">Close</button>
              </div>
            </div>
            <div class="quick-panel" id="qtyPanel" role="group" aria-labelledby="qtyTitle" hidden>
              <div class="quick-title" id="qtyTitle">New type</div>
              <div class="form-group">
                <label for="qtyName">Type name <span class="req">*</span></label>
                <input type="text" class="form-control" id="qtyName" maxlength="<?= DT_MAX_TYPE ?>" aria-describedby="qtyNameFb">
                <div class="invalid-feedback" id="qtyNameFb" data-default="Type name is required.">Type name is required.</div>
              </div>
              <div class="quick-actions">
                <button type="button" class="btn btn-success btn-sm btn-quick-save" id="btnQtySave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
                <button type="button" class="btn btn-secondary btn-sm" id="btnQtyCancel">Cancel</button>
              </div>
            </div>
          </div>
          <div class="form-group">
            <label for="lStock">Current Stock <span class="req">*</span></label>
            <input type="number" class="form-control" id="lStock" min="0" max="<?= DT_MAX_STOCK ?>" step="1" inputmode="numeric" value="0" required aria-describedby="lStockFb">
            <div class="invalid-feedback" id="lStockFb">Enter a whole number from 0 to <?= number_format(DT_MAX_STOCK) ?>.</div>
          </div>
          <div class="form-row">
            <div class="form-group col-sm-6">
              <label for="lCostEach">Cost Each <span class="req">*</span></label>
              <input type="number" class="form-control" id="lCostEach" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0.00" required aria-describedby="lCostEachFb">
              <div class="invalid-feedback" id="lCostEachFb">Cost each must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group col-sm-6">
              <label for="lpriceeach">Price Each <span class="req">*</span></label>
              <input type="number" class="form-control" id="lpriceeach" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0.00" required aria-describedby="lpriceeachFb">
              <div class="invalid-feedback" id="lpriceeachFb">Price Each must be 0 or more, with up to 2 decimals.</div>
            </div>
          </div>
          <div id="lOpeningWrap" hidden>
            <div class="alert alert-info py-2 mb-3" id="lOpeningInfo" role="status" aria-live="polite"></div>
            <div class="form-row">
              <div class="form-group col-sm-6">
                <label for="lInvAccount">Inventory Account (Debit) <span class="req" id="lInvReq">*</span></label>
                <select class="form-control" id="lInvAccount" aria-describedby="lInvAccountFb"><option value="">Select account</option></select>
                <div class="invalid-feedback" id="lInvAccountFb" data-default="Select the Inventory (debit) account.">Select the Inventory (debit) account.</div>
              </div>
              <div class="form-group col-sm-6">
                <label for="lEquityAccount">Opening Balance / Equity (Credit) <span class="req" id="lEqReq">*</span></label>
                <select class="form-control" id="lEquityAccount" aria-describedby="lEquityAccountFb"><option value="">Select account</option></select>
                <div class="invalid-feedback" id="lEquityAccountFb" data-default="Select the Opening Balance / Equity (credit) account.">Select the Opening Balance / Equity (credit) account.</div>
              </div>
            </div>
          </div>
          <div class="form-group mb-0">
            <label for="lStage">Stage <span class="req">*</span></label>
            <div class="input-group">
              <select class="form-control" id="lStage" required aria-describedby="lStageFb QsgOk">
                <option value="">Select stage</option>
              </select>
              <div class="input-group-append">
                <button type="button" class="btn btn-quick-add btn-manage" id="btnMsgOpen" aria-expanded="false" aria-controls="MsgPanel" aria-label="Manage stages" title="Manage stages"><i class="fas fa-list" aria-hidden="true"></i></button>
                <button type="button" class="btn btn-quick-add" id="btnQsgAdd" aria-expanded="false" aria-controls="QsgPanel" aria-label="Add new stage" title="Add new stage"><i class="fas fa-plus" aria-hidden="true"></i></button>
              </div>
              <div class="invalid-feedback" id="lStageFb">Stage is required.</div>
            </div>
            <div class="quick-ok" id="QsgOk" role="status" aria-live="polite"></div>
            <div class="quick-panel" id="MsgPanel" role="group" aria-labelledby="MsgTitle" hidden>
              <div class="quick-title" id="MsgTitle">Saved stages</div>
              <div class="manage-list" id="MsgList"></div>
              <div class="quick-ok" id="MsgOk" role="status" aria-live="polite"></div>
              <div class="quick-actions">
                <button type="button" class="btn btn-secondary btn-sm" id="btnMsgClose">Close</button>
              </div>
            </div>
            <div class="quick-panel" id="QsgPanel" role="group" aria-labelledby="QsgTitle" hidden>
              <div class="quick-title" id="QsgTitle">New stage</div>
              <div class="form-group">
                <label for="QsgName">Stage name <span class="req">*</span></label>
                <input type="text" class="form-control" id="QsgName" maxlength="<?= DT_MAX_STAGE ?>" aria-describedby="QsgNameFb">
                <div class="invalid-feedback" id="QsgNameFb" data-default="Stage name is required.">Stage name is required.</div>
              </div>
              <div class="quick-actions">
                <button type="button" class="btn btn-success btn-sm btn-quick-save" id="btnQsgSave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
                <button type="button" class="btn btn-secondary btn-sm" id="btnQsgCancel">Cancel</button>
              </div>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="submit" class="btn btn-success btn-sm" id="btnSaveLivestock"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
<?php
}

function dt_modal_livestock_old(): void
{
    ?>
  <div class="modal fade" id="livestockModal" tabindex="-1" role="dialog" aria-labelledby="livestockModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
      <form class="modal-content" id="livestockForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="livestockModalTitle">Add Livestock</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <input type="hidden" id="lId" value="0">
          <div class="form-group">
            <label for="lName">Name <span class="req">*</span></label>
            <input type="text" class="form-control" id="lName" maxlength="<?= DT_MAX_NAME ?>" required aria-describedby="lNameFb">
            <div class="invalid-feedback" id="lNameFb">Name is required.</div>
          </div>
          <div class="form-group">
            <label for="lType">Type <span class="req">*</span></label>
            <input type="text" class="form-control" id="lType" maxlength="<?= DT_MAX_TYPE ?>" required aria-describedby="lTypeFb">
            <div class="invalid-feedback" id="lTypeFb">Type is required.</div>
          </div>
          <div class="form-group">
            <label for="lStock">Current Stock <span class="req">*</span></label>
            <input type="number" class="form-control" id="lStock" min="0" max="<?= DT_MAX_STOCK ?>" step="1" inputmode="numeric" value="0" required aria-describedby="lStockFb">
            <div class="invalid-feedback" id="lStockFb">Enter a whole number from 0 to <?= number_format(DT_MAX_STOCK) ?>.</div>
          </div>
          <div class="form-row">
            <div class="form-group col-sm-6">
              <label for="lCostEach">Cost Each <span class="req">*</span></label>
              <input type="number" class="form-control" id="lCostEach" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0.00" required aria-describedby="lCostEachFb">
              <div class="invalid-feedback" id="lCostEachFb">Cost each must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group col-sm-6">
              <label for="lpriceeach">Price Each <span class="req">*</span></label>
              <input type="number" class="form-control" id="lpriceeach" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0.00" required aria-describedby="lpriceeachFb">
              <div class="invalid-feedback" id="lpriceeachFb">Price Each must be 0 or more, with up to 2 decimals.</div>
            </div>
          </div>
          <div id="lOpeningWrap" hidden>
            <div class="alert alert-info py-2 mb-3" id="lOpeningInfo" role="status" aria-live="polite"></div>
            <div class="form-row">
              <div class="form-group col-sm-6">
                <label for="lInvAccount">Inventory Account (Debit) <span class="req" id="lInvReq">*</span></label>
                <select class="form-control" id="lInvAccount" aria-describedby="lInvAccountFb"><option value="">Select account</option></select>
                <div class="invalid-feedback" id="lInvAccountFb" data-default="Select the Inventory (debit) account.">Select the Inventory (debit) account.</div>
              </div>
              <div class="form-group col-sm-6">
                <label for="lEquityAccount">Opening Balance / Revenue (Credit) <span class="req" id="lEqReq">*</span></label>
                <select class="form-control" id="lEquityAccount" aria-describedby="lEquityAccountFb"><option value="">Select account</option></select>
                <div class="invalid-feedback" id="lEquityAccountFb" data-default="Select the Opening Balance / Revenue (credit) account.">Select the Opening Balance / Revenue (credit) account.</div>
              </div>
            </div>
          </div>
          <div class="form-group mb-0">
            <label for="lStage">Stage <span class="req">*</span></label>
            <input type="text" class="form-control" id="lStage" maxlength="<?= DT_MAX_STAGE ?>" value="Active" required aria-describedby="lStageFb">
            <div class="invalid-feedback" id="lStageFb">Stage is required.</div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="submit" class="btn btn-success btn-sm" id="btnSaveLivestock"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
<?php
}

/** Old version (Equity label), never called. */
function dt_modal_livestock_old2(): void
{
    ?>
  <div class="modal fade" id="livestockModal" tabindex="-1" role="dialog" aria-labelledby="livestockModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
      <form class="modal-content" id="livestockForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="livestockModalTitle">Add Livestock</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <input type="hidden" id="lId" value="0">
          <div class="form-group">
            <label for="lName">Name <span class="req">*</span></label>
            <input type="text" class="form-control" id="lName" maxlength="<?= DT_MAX_NAME ?>" required aria-describedby="lNameFb">
            <div class="invalid-feedback" id="lNameFb">Name is required.</div>
          </div>
          <div class="form-group">
            <label for="lType">Type <span class="req">*</span></label>
            <input type="text" class="form-control" id="lType" maxlength="<?= DT_MAX_TYPE ?>" required aria-describedby="lTypeFb">
            <div class="invalid-feedback" id="lTypeFb">Type is required.</div>
          </div>
          <div class="form-group">
            <label for="lStock">Current Stock <span class="req">*</span></label>
            <input type="number" class="form-control" id="lStock" min="0" max="<?= DT_MAX_STOCK ?>" step="1" inputmode="numeric" value="0" required aria-describedby="lStockFb">
            <div class="invalid-feedback" id="lStockFb">Enter a whole number from 0 to <?= number_format(DT_MAX_STOCK) ?>.</div>
          </div>
          <div class="form-row">
            <div class="form-group col-sm-6">
              <label for="lCostEach">Cost Each <span class="req">*</span></label>
              <input type="number" class="form-control" id="lCostEach" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0.00" required aria-describedby="lCostEachFb">
              <div class="invalid-feedback" id="lCostEachFb">Cost each must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group col-sm-6">
              <label for="lpriceeach">Price Each <span class="req">*</span></label>
              <input type="number" class="form-control" id="lpriceeach" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0.00" required aria-describedby="lpriceeachFb">
              <div class="invalid-feedback" id="lpriceeachFb">Price Each must be 0 or more, with up to 2 decimals.</div>
            </div>
          </div>
          <div id="lOpeningWrap" hidden>
            <div class="alert alert-info py-2 mb-3" id="lOpeningInfo" role="status" aria-live="polite"></div>
            <div class="form-row">
              <div class="form-group col-sm-6">
                <label for="lInvAccount">Inventory Account (Debit) <span class="req" id="lInvReq">*</span></label>
                <select class="form-control" id="lInvAccount" aria-describedby="lInvAccountFb"><option value="">Select account</option></select>
                <div class="invalid-feedback" id="lInvAccountFb" data-default="Select the Inventory (debit) account.">Select the Inventory (debit) account.</div>
              </div>
              <div class="form-group col-sm-6">
                <label for="lEquityAccount">Opening Balance / Equity (Credit) <span class="req" id="lEqReq">*</span></label>
                <select class="form-control" id="lEquityAccount" aria-describedby="lEquityAccountFb"><option value="">Select account</option></select>
                <div class="invalid-feedback" id="lEquityAccountFb" data-default="Select the Opening Balance / Equity (credit) account.">Select the Opening Balance / Equity (credit) account.</div>
              </div>
            </div>
          </div>
          <div class="form-group mb-0">
            <label for="lStage">Stage <span class="req">*</span></label>
            <input type="text" class="form-control" id="lStage" maxlength="<?= DT_MAX_STAGE ?>" value="Active" required aria-describedby="lStageFb">
            <div class="invalid-feedback" id="lStageFb">Stage is required.</div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="submit" class="btn btn-success btn-sm" id="btnSaveLivestock"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
<?php
}

/**
 * Purchase livestock modal (one livestock item per purchase).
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
          <h5 class="modal-title" id="purchaseModalTitle">Purchase Livestock</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="form-grid sale-head">
            <div class="form-group">
              <label for="puSupplier">Supplier <span class="req">*</span></label>
              <div class="input-group">
                <select class="form-control" id="puSupplier" required aria-describedby="puSupplierHelp puSupplierFb qspOk">
                  <option value="">Select supplier</option>
                </select>
                <div class="input-group-append">
                  <button type="button" class="btn btn-quick-add" id="btnQspAdd" aria-expanded="false" aria-controls="qspPanel" aria-label="Add new supplier" title="Add new supplier"><i class="fas fa-plus" aria-hidden="true"></i></button>
                </div>
                <div class="invalid-feedback" id="puSupplierFb">Supplier is required.</div>
              </div>
              <div class="helper-line" id="puSupplierHelp" aria-live="polite"></div>
              <div class="quick-ok" id="qspOk" role="status" aria-live="polite"></div>
              <div class="helper-line cust-pos" id="puSupPos" aria-live="polite" hidden></div>
            </div>
            <div class="form-group">
              <label for="puDate">Purchase Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="puDate" required aria-describedby="puDateFb">
              <div class="invalid-feedback" id="puDateFb">Purchase date must be a valid date.</div>
            </div>
            <div class="form-group">
              <label for="puRef">Reference</label>
              <input type="text" class="form-control" id="puRef" maxlength="<?= DT_MAX_REFERENCE ?>" aria-describedby="puRefHelp puRefFb">
              <div class="helper-line" id="puRefHelp">Supplier invoice number.</div>
              <div class="invalid-feedback" id="puRefFb">Reference is too long.</div>
            </div>
            <div class="quick-panel" id="qspPanel" role="group" aria-labelledby="qspTitle" hidden>
              <div class="quick-title" id="qspTitle">New supplier</div>
              <div class="quick-grid">
                <div class="form-group">
                  <label for="qspName">Supplier name <span class="req">*</span></label>
                  <input type="text" class="form-control" id="qspName" maxlength="<?= DT_MAX_NAME ?>" aria-describedby="qspNameFb">
                  <div class="invalid-feedback" id="qspNameFb" data-default="Supplier name is required.">Supplier name is required.</div>
                </div>
                <div class="form-group">
                  <label for="qspContact">Contact</label>
                  <input type="text" class="form-control" id="qspContact" maxlength="<?= DT_MAX_CONTACT ?>" aria-describedby="qspContactFb">
                  <div class="invalid-feedback" id="qspContactFb" data-default="Contact is too long (maximum <?= DT_MAX_CONTACT ?> characters).">Contact is too long (maximum <?= DT_MAX_CONTACT ?> characters).</div>
                </div>
              </div>
              <div class="form-group">
                <label for="qspAddress">Address</label>
                <input type="text" class="form-control" id="qspAddress" maxlength="<?= DT_MAX_ADDRESS ?>" aria-describedby="qspAddressFb">
                <div class="invalid-feedback" id="qspAddressFb" data-default="Address is too long (maximum <?= DT_MAX_ADDRESS ?> characters).">Address is too long (maximum <?= DT_MAX_ADDRESS ?> characters).</div>
              </div>
              <div class="quick-actions">
                <button type="button" class="btn btn-success btn-sm btn-quick-save" id="btnQspSave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
                <button type="button" class="btn btn-secondary btn-sm" id="btnQspCancel">Cancel</button>
              </div>
            </div>
            <div class="form-group">
              <label for="puPaid">Paid Amount ($)</label>
              <input type="number" class="form-control" id="puPaid" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0" aria-describedby="puPaidFb">
              <div class="invalid-feedback" id="puPaidFb">Paid amount must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group">
              <label for="puAccount">Paid From Account <span class="req" id="puAccountReq" hidden>*</span></label>
              <select class="form-control" id="puAccount" aria-describedby="puAccountHelp puAccountFb">
                <option value="">Select account</option>
              </select>
              <div class="helper-line" id="puAccountHelp" aria-live="polite"></div>
              <div class="invalid-feedback" id="puAccountFb">Select the account the payment came from.</div>
            </div>
            <div class="form-group">
              <label for="puNote">Note</label>
              <input type="text" class="form-control" id="puNote" maxlength="<?= DT_MAX_NOTE ?>" aria-describedby="puNoteFb">
              <div class="invalid-feedback" id="puNoteFb">Note is too long.</div>
            </div>
          </div>

          <div class="lines-head">
            <h6 class="lines-title" id="puLinesHeading">Lines</h6>
            <div>
              <button type="button" class="btn btn-quick-add btn-sm" id="btnQlvAdd" aria-expanded="false" aria-controls="qlvPanel"><i class="fas fa-plus mr-1" aria-hidden="true"></i> New livestock</button>
              <button type="button" class="btn btn-primary btn-sm" id="btnAddPurchaseLine"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add line</button>
            </div>
          </div>
          <div class="quick-panel" id="qlvPanel" role="group" aria-labelledby="qlvTitle" hidden>
            <div class="quick-title" id="qlvTitle">New livestock (stock starts at 0, this purchase adds it)</div>
            <div class="form-group">
              <label for="qlvName">Livestock name <span class="req">*</span></label>
              <input type="text" class="form-control" id="qlvName" maxlength="<?= DT_MAX_NAME ?>" aria-describedby="qlvNameFb">
              <div class="invalid-feedback" id="qlvNameFb" data-default="Name is required.">Name is required.</div>
            </div>
            <div class="quick-grid">
              <div class="form-group">
                <label for="qlvType">Type <span class="req">*</span></label>
                <div class="input-group">
                  <select class="form-control" id="qlvType" aria-describedby="qlvTypeFb qptOk">
                    <option value="">Select type</option>
                  </select>
                  <div class="input-group-append">
                    <button type="button" class="btn btn-quick-add" id="btnQptAdd" aria-expanded="false" aria-controls="qptPanel" aria-label="Add new type" title="Add new type"><i class="fas fa-plus" aria-hidden="true"></i></button>
                  </div>
                  <div class="invalid-feedback" id="qlvTypeFb" data-default="Select a valid type.">Select a valid type.</div>
                </div>
                <div class="quick-ok" id="qptOk" role="status" aria-live="polite"></div>
                <div class="quick-panel" id="qptPanel" role="group" aria-labelledby="qptTitle" hidden>
                  <div class="quick-title" id="qptTitle">New type</div>
                  <div class="form-group">
                    <label for="qptName">Type name <span class="req">*</span></label>
                    <input type="text" class="form-control" id="qptName" maxlength="<?= DT_MAX_TYPE ?>" aria-describedby="qptNameFb">
                    <div class="invalid-feedback" id="qptNameFb" data-default="Type name is required.">Type name is required.</div>
                  </div>
                  <div class="quick-actions">
                    <button type="button" class="btn btn-success btn-sm btn-quick-save" id="btnQptSave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
                    <button type="button" class="btn btn-secondary btn-sm" id="btnQptCancel">Cancel</button>
                  </div>
                </div>
              </div>
              <div class="form-group">
                <label for="qlvStage">Stage <span class="req">*</span></label>
                <div class="input-group">
                  <select class="form-control" id="qlvStage" aria-describedby="qlvStageFb QpgOk">
                    <option value="">Select stage</option>
                  </select>
                  <div class="input-group-append">
                    <button type="button" class="btn btn-quick-add" id="btnQpgAdd" aria-expanded="false" aria-controls="QpgPanel" aria-label="Add new stage" title="Add new stage"><i class="fas fa-plus" aria-hidden="true"></i></button>
                  </div>
                  <div class="invalid-feedback" id="qlvStageFb" data-default="Select a valid stage.">Select a valid stage.</div>
                </div>
                <div class="quick-ok" id="QpgOk" role="status" aria-live="polite"></div>
                <div class="quick-panel" id="QpgPanel" role="group" aria-labelledby="QpgTitle" hidden>
                  <div class="quick-title" id="QpgTitle">New stage</div>
                  <div class="form-group">
                    <label for="QpgName">Stage name <span class="req">*</span></label>
                    <input type="text" class="form-control" id="QpgName" maxlength="<?= DT_MAX_STAGE ?>" aria-describedby="QpgNameFb">
                    <div class="invalid-feedback" id="QpgNameFb" data-default="Stage name is required.">Stage name is required.</div>
                  </div>
                  <div class="quick-actions">
                    <button type="button" class="btn btn-success btn-sm btn-quick-save" id="btnQpgSave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
                    <button type="button" class="btn btn-secondary btn-sm" id="btnQpgCancel">Cancel</button>
                  </div>
                </div>
              </div>
            </div>
            <div class="quick-actions">
              <button type="button" class="btn btn-success btn-sm btn-quick-save" id="btnQlvSave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
              <button type="button" class="btn btn-secondary btn-sm" id="btnQlvCancel">Cancel</button>
            </div>
          </div>
          <div class="quick-ok" id="qlvOk" role="status" aria-live="polite"></div>

          <div class="table-scroll sale-lines-scroll">
            <table class="table table-bordered lines-table" aria-labelledby="puLinesHeading">
              <thead>
                <tr>
                  <th>Livestock</th>
                  <th class="w-qty">Quantity</th>
                  <th class="w-price">Cost Each ($)</th>
                  <th class="w-price">Total Cost ($)</th>
                  <th class="w-price">Price Each ($)</th>
                  <th class="w-rm text-center"><span class="sr-only">Remove</span></th>
                </tr>
              </thead>
              <tbody id="puLinesBody"></tbody>
            </table>
          </div>
          <div class="invalid-feedback d-block" id="puLinesFb" role="alert" hidden>Add at least one line.</div>
          <div class="form-group mt-3">
            <label for="puPayable">Credit Account for the Unpaid Part (Accounts Payable)</label>
            <select class="form-control" id="puPayable" aria-describedby="puPayableHelp puPayableFb">
              <option value="">Select account</option>
            </select>
            <div class="helper-line" id="puPayableHelp">Credited with the balance due. Required when the purchase is not paid in full. The Paid From account credits the paid part.</div>
            <div class="invalid-feedback" id="puPayableFb">Select the Accounts Payable (credit) account for the unpaid part.</div>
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

/** Old one-line modal, never called (delete it when you want). */
function dt_modal_purchase_v1(): void
{
    ?>
  <div class="modal fade" id="purchaseModal" tabindex="-1" role="dialog" aria-labelledby="purchaseModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable" role="document">
      <form class="modal-content" id="purchaseForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="purchaseModalTitle">Purchase Livestock</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="form-grid">
            <div class="form-group">
              <label for="puSupplier">Supplier <span class="req">*</span></label>
              <div class="input-group">
                <select class="form-control" id="puSupplier" required aria-describedby="puSupplierHelp puSupplierFb qspOk">
                  <option value="">Select supplier</option>
                </select>
                <div class="input-group-append">
                  <button type="button" class="btn btn-quick-add" id="btnQspAdd" aria-expanded="false" aria-controls="qspPanel" aria-label="Add new supplier" title="Add new supplier"><i class="fas fa-plus" aria-hidden="true"></i></button>
                </div>
                <div class="invalid-feedback" id="puSupplierFb">Supplier is required.</div>
              </div>
              <div class="helper-line" id="puSupplierHelp" aria-live="polite"></div>
              <div class="quick-ok" id="qspOk" role="status" aria-live="polite"></div>
              <div class="helper-line cust-pos" id="puSupPos" aria-live="polite" hidden></div>
            </div>
            <div class="form-group">
              <label for="puDate">Purchase Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="puDate" required aria-describedby="puDateFb">
              <div class="invalid-feedback" id="puDateFb">Purchase date must be a valid date.</div>
            </div>
            <div class="quick-panel" id="qspPanel" role="group" aria-labelledby="qspTitle" hidden>
              <div class="quick-title" id="qspTitle">New supplier</div>
              <div class="quick-grid">
                <div class="form-group">
                  <label for="qspName">Supplier name <span class="req">*</span></label>
                  <input type="text" class="form-control" id="qspName" maxlength="<?= DT_MAX_NAME ?>" aria-describedby="qspNameFb">
                  <div class="invalid-feedback" id="qspNameFb" data-default="Supplier name is required.">Supplier name is required.</div>
                </div>
                <div class="form-group">
                  <label for="qspContact">Contact</label>
                  <input type="text" class="form-control" id="qspContact" maxlength="<?= DT_MAX_CONTACT ?>" aria-describedby="qspContactFb">
                  <div class="invalid-feedback" id="qspContactFb" data-default="Contact is too long (maximum <?= DT_MAX_CONTACT ?> characters).">Contact is too long (maximum <?= DT_MAX_CONTACT ?> characters).</div>
                </div>
              </div>
              <div class="form-group">
                <label for="qspAddress">Address</label>
                <input type="text" class="form-control" id="qspAddress" maxlength="<?= DT_MAX_ADDRESS ?>" aria-describedby="qspAddressFb">
                <div class="invalid-feedback" id="qspAddressFb" data-default="Address is too long (maximum <?= DT_MAX_ADDRESS ?> characters).">Address is too long (maximum <?= DT_MAX_ADDRESS ?> characters).</div>
              </div>
              <div class="quick-actions">
                <button type="button" class="btn btn-success btn-sm btn-quick-save" id="btnQspSave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
                <button type="button" class="btn btn-secondary btn-sm" id="btnQspCancel">Cancel</button>
              </div>
            </div>
            <div class="form-group">
              <label for="puRef">Reference</label>
              <input type="text" class="form-control" id="puRef" maxlength="<?= DT_MAX_REFERENCE ?>" aria-describedby="puRefHelp puRefFb">
              <div class="helper-line" id="puRefHelp">Supplier invoice number.</div>
              <div class="invalid-feedback" id="puRefFb">Reference is too long.</div>
            </div>
            <div class="form-group">
              <label for="puLivestock">Livestock <span class="req">*</span></label>
              <div class="input-group">
                <select class="form-control" id="puLivestock" required aria-describedby="puLivestockHelp puLivestockFb qlvOk">
                  <option value="">Select livestock</option>
                </select>
                <div class="input-group-append">
                  <button type="button" class="btn btn-quick-add" id="btnQlvAdd" aria-expanded="false" aria-controls="qlvPanel" aria-label="Add new livestock" title="Add new livestock"><i class="fas fa-plus" aria-hidden="true"></i></button>
                </div>
                <div class="invalid-feedback" id="puLivestockFb">Select a livestock item.</div>
              </div>
              <div class="helper-line" id="puLivestockHelp" aria-live="polite"></div>
              <div class="quick-ok" id="qlvOk" role="status" aria-live="polite"></div>
            </div>
            <div class="quick-panel" id="qlvPanel" role="group" aria-labelledby="qlvTitle" hidden>
              <div class="quick-title" id="qlvTitle">New livestock (stock starts at 0, this purchase adds it)</div>
              <div class="form-group">
                <label for="qlvName">Livestock name <span class="req">*</span></label>
                <input type="text" class="form-control" id="qlvName" maxlength="<?= DT_MAX_NAME ?>" aria-describedby="qlvNameFb">
                <div class="invalid-feedback" id="qlvNameFb" data-default="Name is required.">Name is required.</div>
              </div>
              <div class="quick-grid">
                <div class="form-group">
                  <label for="qlvType">Type <span class="req">*</span></label>
                  <div class="input-group">
                    <select class="form-control" id="qlvType" aria-describedby="qlvTypeFb qptOk">
                      <option value="">Select type</option>
                    </select>
                    <div class="input-group-append">
                      <button type="button" class="btn btn-quick-add" id="btnQptAdd" aria-expanded="false" aria-controls="qptPanel" aria-label="Add new type" title="Add new type"><i class="fas fa-plus" aria-hidden="true"></i></button>
                    </div>
                    <div class="invalid-feedback" id="qlvTypeFb" data-default="Select a valid type.">Select a valid type.</div>
                  </div>
                  <div class="quick-ok" id="qptOk" role="status" aria-live="polite"></div>
                  <div class="quick-panel" id="qptPanel" role="group" aria-labelledby="qptTitle" hidden>
                    <div class="quick-title" id="qptTitle">New type</div>
                    <div class="form-group">
                      <label for="qptName">Type name <span class="req">*</span></label>
                      <input type="text" class="form-control" id="qptName" maxlength="<?= DT_MAX_TYPE ?>" aria-describedby="qptNameFb">
                      <div class="invalid-feedback" id="qptNameFb" data-default="Type name is required.">Type name is required.</div>
                    </div>
                    <div class="quick-actions">
                      <button type="button" class="btn btn-success btn-sm btn-quick-save" id="btnQptSave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
                      <button type="button" class="btn btn-secondary btn-sm" id="btnQptCancel">Cancel</button>
                    </div>
                  </div>
                </div>
                <div class="form-group">
                  <label for="qlvStage">Stage <span class="req">*</span></label>
                  <div class="input-group">
                    <select class="form-control" id="qlvStage" aria-describedby="qlvStageFb QpgOk">
                      <option value="">Select stage</option>
                    </select>
                    <div class="input-group-append">
                      <button type="button" class="btn btn-quick-add" id="btnQpgAdd" aria-expanded="false" aria-controls="QpgPanel" aria-label="Add new stage" title="Add new stage"><i class="fas fa-plus" aria-hidden="true"></i></button>
                    </div>
                    <div class="invalid-feedback" id="qlvStageFb" data-default="Select a valid stage.">Select a valid stage.</div>
                  </div>
                  <div class="quick-ok" id="QpgOk" role="status" aria-live="polite"></div>
                  <div class="quick-panel" id="QpgPanel" role="group" aria-labelledby="QpgTitle" hidden>
                    <div class="quick-title" id="QpgTitle">New stage</div>
                    <div class="form-group">
                      <label for="QpgName">Stage name <span class="req">*</span></label>
                      <input type="text" class="form-control" id="QpgName" maxlength="<?= DT_MAX_STAGE ?>" aria-describedby="QpgNameFb">
                      <div class="invalid-feedback" id="QpgNameFb" data-default="Stage name is required.">Stage name is required.</div>
                    </div>
                    <div class="quick-actions">
                      <button type="button" class="btn btn-success btn-sm btn-quick-save" id="btnQpgSave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
                      <button type="button" class="btn btn-secondary btn-sm" id="btnQpgCancel">Cancel</button>
                    </div>
                  </div>
                </div>
                <div class="form-group">
                  </div><!-- cost each and Price Each are not typed here: the purchase sets them


                </div>
                <div class="form-group">

                </div>
              </div>
              <div class="quick-actions">
                --></div>
              <div class="quick-actions">
                <button type="button" class="btn btn-success btn-sm btn-quick-save" id="btnQlvSave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
                <button type="button" class="btn btn-secondary btn-sm" id="btnQlvCancel">Cancel</button>
              </div>
            </div>
            <div class="form-group">
              <label for="puQty">Quantity (head count) <span class="req">*</span></label>
              <input type="number" class="form-control" id="puQty" min="1" max="999999" step="1" inputmode="numeric" required aria-describedby="puQtyHelp puQtyFb">
              <div class="helper-line" id="puQtyHelp" aria-live="polite"></div>
              <div class="invalid-feedback" id="puQtyFb">Quantity must be a whole number greater than 0.</div>
            </div>
            <div class="form-group">
              <label for="puPurchaseCost">Purchase Cost ($) <span class="req">*</span></label>
              <input type="number" class="form-control" id="puPurchaseCost" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0" required aria-describedby="puPurchaseCostHelp puPurchaseCostFb">
              <div class="helper-line" id="puPurchaseCostHelp">Total cost of all animals in this purchase.</div>
              <div class="invalid-feedback" id="puPurchaseCostFb">Purchase cost must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group">
              <label for="puCostEach">Cost Each ($)</label>
              <input type="text" class="form-control" id="puCostEach" value="" readonly aria-readonly="true" aria-describedby="puCostEachHelp">
              <div class="helper-line" id="puCostEachHelp">Purchase Cost divided by Quantity.</div>
            </div>
            <div class="form-group">
              <label for="pupriceeach">Price Each ($) <span class="req">*</span></label>
              <input type="number" class="form-control" id="pupriceeach" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0" required aria-describedby="pupriceeachHelp pupriceeachFb">
              <div class="helper-line" id="pupriceeachHelp">Price of one animal.</div>
              <div class="invalid-feedback" id="pupriceeachFb">Price Each must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group">
              <label for="puPaid">Paid Amount ($)</label>
              <input type="number" class="form-control" id="puPaid" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0" aria-describedby="puPaidFb">
              <div class="invalid-feedback" id="puPaidFb">Paid amount must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group">
              <label for="puAccount">Paid From Account <span class="req" id="puAccountReq" hidden>*</span></label>
              <select class="form-control" id="puAccount" aria-describedby="puAccountHelp puAccountFb">
                <option value="">Select account</option>
              </select>
              <div class="helper-line" id="puAccountHelp" aria-live="polite"></div>
              <div class="invalid-feedback" id="puAccountFb">Select the account the payment came from.</div>
            </div>
            <div class="form-group">
              <label for="puNote">Note</label>
              <input type="text" class="form-control" id="puNote" maxlength="<?= DT_MAX_NOTE ?>" aria-describedby="puNoteFb">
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

function dt_modal_purchase_old(): void
{
    ?>
  <div class="modal fade" id="purchaseModal" tabindex="-1" role="dialog" aria-labelledby="purchaseModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable" role="document">
      <form class="modal-content" id="purchaseForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="purchaseModalTitle">Purchase Livestock</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="form-grid">
            <div class="form-group">
              <label for="puSupplier">Supplier <span class="req">*</span></label>
              <select class="form-control" id="puSupplier" required aria-describedby="puSupplierHelp puSupplierFb">
                <option value="">Select supplier</option>
              </select>
              <div class="helper-line" id="puSupplierHelp" aria-live="polite"></div>
              <div class="invalid-feedback" id="puSupplierFb">Supplier is required.</div>
            </div>
            <div class="form-group">
              <label for="puDate">Purchase Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="puDate" required aria-describedby="puDateFb">
              <div class="invalid-feedback" id="puDateFb">Purchase date must be a valid date.</div>
            </div>
            <div class="form-group">
              <label for="puRef">Reference</label>
              <input type="text" class="form-control" id="puRef" maxlength="<?= DT_MAX_REFERENCE ?>" aria-describedby="puRefHelp puRefFb">
              <div class="helper-line" id="puRefHelp">Supplier invoice number.</div>
              <div class="invalid-feedback" id="puRefFb">Reference is too long.</div>
            </div>
            <div class="form-group">
              <label for="puLivestock">Livestock <span class="req">*</span></label>
              <select class="form-control" id="puLivestock" required aria-describedby="puLivestockHelp puLivestockFb">
                <option value="">Select livestock</option>
              </select>
              <div class="helper-line" id="puLivestockHelp" aria-live="polite"></div>
              <div class="invalid-feedback" id="puLivestockFb">Select a livestock item.</div>
            </div>
            <div class="form-group">
              <label for="puQty">Quantity (head count) <span class="req">*</span></label>
              <input type="number" class="form-control" id="puQty" min="1" max="999999" step="1" inputmode="numeric" required aria-describedby="puQtyHelp puQtyFb">
              <div class="helper-line" id="puQtyHelp" aria-live="polite"></div>
              <div class="invalid-feedback" id="puQtyFb">Quantity must be a whole number greater than 0.</div>
            </div>
            <div class="form-group">
              <label for="puPurchaseCost">Purchase Cost ($) <span class="req">*</span></label>
              <input type="number" class="form-control" id="puPurchaseCost" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0" required aria-describedby="puPurchaseCostHelp puPurchaseCostFb">
              <div class="helper-line" id="puPurchaseCostHelp">Total cost of all animals in this purchase.</div>
              <div class="invalid-feedback" id="puPurchaseCostFb">Purchase cost must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group">
              <label for="puCostEach">Cost Each ($)</label>
              <input type="text" class="form-control" id="puCostEach" value="" readonly aria-readonly="true" aria-describedby="puCostEachHelp">
              <div class="helper-line" id="puCostEachHelp">Purchase Cost divided by Quantity.</div>
            </div>
            <div class="form-group">
              <label for="pupriceeach">Price Each ($) <span class="req">*</span></label>
              <input type="number" class="form-control" id="pupriceeach" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0" required aria-describedby="pupriceeachHelp pupriceeachFb">
              <div class="helper-line" id="pupriceeachHelp">Price of one animal.</div>
              <div class="invalid-feedback" id="pupriceeachFb">Price Each must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group">
              <label for="puPaid">Paid Amount ($)</label>
              <input type="number" class="form-control" id="puPaid" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0" aria-describedby="puPaidFb">
              <div class="invalid-feedback" id="puPaidFb">Paid amount must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group">
              <label for="puAccount">Paid From Account <span class="req" id="puAccountReq" hidden>*</span></label>
              <select class="form-control" id="puAccount" aria-describedby="puAccountHelp puAccountFb">
                <option value="">Select account</option>
              </select>
              <div class="helper-line" id="puAccountHelp" aria-live="polite"></div>
              <div class="invalid-feedback" id="puAccountFb">Select the account the payment came from.</div>
            </div>
            <div class="form-group">
              <label for="puNote">Note</label>
              <input type="text" class="form-control" id="puNote" maxlength="<?= DT_MAX_NOTE ?>" aria-describedby="puNoteFb">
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
 * Add New Sale modal (customer or walk-in, one or more livestock lines, saved as an invoice).
 *
 * @return void
 */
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
          <div class="alert alert-warning" id="saLockMsg" role="status" hidden></div>
          <div class="form-grid sale-head">
            <div class="form-group">
              <label for="saCustomer">Customer <span class="req">*</span></label>
              <div class="input-group">
                <select class="form-control" id="saCustomer" required aria-describedby="saCustomerFb qcsOk"><option value="">Select customer</option></select>
                <div class="input-group-append">
                  <button type="button" class="btn btn-quick-add" id="btnQcsAdd" aria-expanded="false" aria-controls="qcsPanel" aria-label="Add new customer" title="Add new customer"><i class="fas fa-plus" aria-hidden="true"></i></button>
                </div>
                <div class="invalid-feedback" id="saCustomerFb">Customer is required.</div>
              </div>
              <div class="quick-ok" id="qcsOk" role="status" aria-live="polite"></div>
              <div class="helper-line cust-pos" id="saCustPos" aria-live="polite" hidden></div>
              <div class="mt-2" id="saWalkinWrap" hidden>
                <label for="saWalkinName">Walk-in name (optional)</label>
                <input type="text" class="form-control" id="saWalkinName" maxlength="<?= DT_MAX_WALKIN ?>" aria-describedby="saWalkinNameHelp saWalkinNameFb">
                <div class="helper-line" id="saWalkinNameHelp">A walk-in sale must be paid in full.</div>
                <div class="invalid-feedback" id="saWalkinNameFb">Walk-in name is too long (maximum <?= DT_MAX_WALKIN ?> characters).</div>
              </div>
            </div>
            <div class="form-group">
              <label for="saDate">Sale Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="saDate" required aria-describedby="saDateFb">
              <div class="invalid-feedback" id="saDateFb">Sale date must be a valid date.</div>
            </div>
            <div class="form-group">
              <label for="saRef">Reference</label>
              <input type="text" class="form-control" id="saRef" maxlength="<?= DT_MAX_REFERENCE ?>" aria-describedby="saRefFb">
              <div class="invalid-feedback" id="saRefFb">Reference is too long.</div>
            </div>
            <div class="form-group">
              <label for="saRevenue">Credit Account: Sales Revenue <span class="req">*</span></label>
              <select class="form-control" id="saRevenue" aria-describedby="saRevenueFb"><option value="">Select account</option></select>
              <div class="invalid-feedback" id="saRevenueFb">Select the Sales Revenue (credit) account.</div>
            </div>
            <div class="form-group">
              <label for="saReceivable">Debit Account: Receivable (unpaid part)</label>
              <select class="form-control" id="saReceivable" aria-describedby="saReceivableFb"><option value="">Select account</option></select>
              <div class="invalid-feedback" id="saReceivableFb">Select the Accounts Receivable (debit) account for the unpaid part.</div>
            </div>
            <div class="form-group">
              <label for="saCogs">Debit Account: Cost of Goods Sold</label>
              <select class="form-control" id="saCogs" aria-describedby="saCogsFb"><option value="">Select account</option></select>
              <div class="invalid-feedback" id="saCogsFb">Select the Cost of Goods Sold (debit) account.</div>
            </div>
            <div class="quick-panel" id="qcsPanel" role="group" aria-labelledby="qcsTitle" hidden>
              <div class="quick-title" id="qcsTitle">New customer</div>
              <div class="quick-grid">
                <div class="form-group">
                  <label for="qcsName">Customer name <span class="req">*</span></label>
                  <input type="text" class="form-control" id="qcsName" maxlength="<?= DT_MAX_NAME ?>" aria-describedby="qcsNameFb">
                  <div class="invalid-feedback" id="qcsNameFb" data-default="Customer name is required.">Customer name is required.</div>
                </div>
                <div class="form-group">
                  <label for="qcsContact">Contact</label>
                  <input type="text" class="form-control" id="qcsContact" maxlength="<?= DT_MAX_CONTACT ?>" aria-describedby="qcsContactFb">
                  <div class="invalid-feedback" id="qcsContactFb" data-default="Contact is too long (maximum <?= DT_MAX_CONTACT ?> characters).">Contact is too long (maximum <?= DT_MAX_CONTACT ?> characters).</div>
                </div>
              </div>
              <div class="form-group">
                <label for="qcsAddress">Address</label>
                <input type="text" class="form-control" id="qcsAddress" maxlength="<?= DT_MAX_ADDRESS ?>" aria-describedby="qcsAddressFb">
                <div class="invalid-feedback" id="qcsAddressFb" data-default="Address is too long (maximum <?= DT_MAX_ADDRESS ?> characters).">Address is too long (maximum <?= DT_MAX_ADDRESS ?> characters).</div>
              </div>
              <div class="quick-actions">
                <button type="button" class="btn btn-success btn-sm btn-quick-save" id="btnQcsSave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
                <button type="button" class="btn btn-secondary btn-sm" id="btnQcsCancel">Cancel</button>
              </div>
            </div>
            <div class="form-group">
              <label for="saPaid">Paid Amount ($)</label>
              <input type="number" class="form-control" id="saPaid" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0" aria-describedby="saPaidFb">
              <div class="invalid-feedback" id="saPaidFb">Paid amount must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group">
              <label for="saAccount">Receipt To Account <span class="req" id="saAccountReq" hidden>*</span></label>
              <select class="form-control" id="saAccount" aria-describedby="saAccountFb"><option value="">Select account</option></select>
              <div class="invalid-feedback" id="saAccountFb">Select the account the money was received into.</div>
            </div>
            <div class="form-group">
              <label for="saNote">Note</label>
              <input type="text" class="form-control" id="saNote" maxlength="<?= DT_MAX_NOTE ?>" aria-describedby="saNoteFb">
              <div class="invalid-feedback" id="saNoteFb">Note is too long.</div>
            </div>
          </div>

          <div class="lines-head">
            <h6 class="lines-title" id="saLinesHeading">Lines</h6>
            <button type="button" class="btn btn-primary btn-sm" id="btnAddSaleLine"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add line</button>
          </div>
          <div class="table-scroll sale-lines-scroll">
            <table class="table table-bordered lines-table" aria-labelledby="saLinesHeading">
              <thead>
                <tr>
                  <th>Livestock</th>
                  <th class="w-qty">Quantity</th>
                  <th class="w-price">Price Each ($)</th>
                  <th class="w-total text-right">Line Total</th>
                  <th class="w-rm text-center"><span class="sr-only">Remove</span></th>
                </tr>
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

function dt_modal_sale_v1(): void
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
          <div class="alert alert-warning" id="saLockMsg" role="status" hidden></div>
          <div class="form-grid sale-head">
            <div class="form-group">
              <label for="saCustomer">Customer <span class="req">*</span></label>
              <select class="form-control" id="saCustomer" required aria-describedby="saCustomerFb"><option value="">Select customer</option></select>
              <div class="invalid-feedback" id="saCustomerFb">Customer is required.</div>
              <div class="helper-line cust-pos" id="saCustPos" aria-live="polite" hidden></div>
              <div class="mt-2" id="saWalkinWrap" hidden>
                <label for="saWalkinName">Walk-in name (optional)</label>
                <input type="text" class="form-control" id="saWalkinName" maxlength="<?= DT_MAX_WALKIN ?>" aria-describedby="saWalkinNameHelp saWalkinNameFb">
                <div class="helper-line" id="saWalkinNameHelp">A walk-in sale must be paid in full.</div>
                <div class="invalid-feedback" id="saWalkinNameFb">Walk-in name is too long (maximum <?= DT_MAX_WALKIN ?> characters).</div>
              </div>
            </div>
            <div class="form-group">
              <label for="saDate">Sale Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="saDate" required aria-describedby="saDateFb">
              <div class="invalid-feedback" id="saDateFb">Sale date must be a valid date.</div>
            </div>
            <div class="form-group">
              <label for="saRef">Reference</label>
              <input type="text" class="form-control" id="saRef" maxlength="<?= DT_MAX_REFERENCE ?>" aria-describedby="saRefFb">
              <div class="invalid-feedback" id="saRefFb">Reference is too long.</div>
            </div>
            <div class="form-group">
              <label for="saPaid">Paid Amount ($)</label>
              <input type="number" class="form-control" id="saPaid" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0" aria-describedby="saPaidFb">
              <div class="invalid-feedback" id="saPaidFb">Paid amount must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group">
              <label for="saAccount">Receipt To Account <span class="req" id="saAccountReq" hidden>*</span></label>
              <select class="form-control" id="saAccount" aria-describedby="saAccountFb"><option value="">Select account</option></select>
              <div class="invalid-feedback" id="saAccountFb">Select the account the money was received into.</div>
            </div>
            <div class="form-group">
              <label for="saNote">Note</label>
              <input type="text" class="form-control" id="saNote" maxlength="<?= DT_MAX_NOTE ?>" aria-describedby="saNoteFb">
              <div class="invalid-feedback" id="saNoteFb">Note is too long.</div>
            </div>
          </div>

          <div class="lines-head">
            <h6 class="lines-title" id="saLinesHeading">Lines</h6>
            <button type="button" class="btn btn-primary btn-sm" id="btnAddSaleLine"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add line</button>
          </div>
          <div class="table-scroll sale-lines-scroll">
            <table class="table table-bordered lines-table" aria-labelledby="saLinesHeading">
              <thead>
                <tr>
                  <th>Livestock</th>
                  <th class="w-qty">Quantity</th>
                  <th class="w-price">Price Each ($)</th>
                  <th class="w-total text-right">Line Total</th>
                  <th class="w-rm text-center"><span class="sr-only">Remove</span></th>
                </tr>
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

/** Replaced by the Walk-in version above (not called, delete it when you want). */
function dt_modal_sale_prev(): void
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
          <div class="alert alert-warning" id="saLockMsg" role="status" hidden></div>
          <div class="form-grid sale-head">
            <div class="form-group">
              <label for="saCustomer">Customer <span class="req">*</span></label>
              <select class="form-control" id="saCustomer" required aria-describedby="saCustomerFb"><option value="">Select customer</option></select>
              <div class="invalid-feedback" id="saCustomerFb">Customer is required.</div>
            </div>
            <div class="form-group">
              <label for="saDate">Sale Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="saDate" required aria-describedby="saDateFb">
              <div class="invalid-feedback" id="saDateFb">Sale date must be a valid date.</div>
            </div>
            <div class="form-group">
              <label for="saRef">Reference</label>
              <input type="text" class="form-control" id="saRef" maxlength="<?= DT_MAX_REFERENCE ?>" aria-describedby="saRefFb">
              <div class="invalid-feedback" id="saRefFb">Reference is too long.</div>
            </div>
            <div class="form-group">
              <label for="saPaid">Paid Amount ($)</label>
              <input type="number" class="form-control" id="saPaid" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0" aria-describedby="saPaidFb">
              <div class="invalid-feedback" id="saPaidFb">Paid amount must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group">
              <label for="saAccount">Receipt To Account <span class="req" id="saAccountReq" hidden>*</span></label>
              <select class="form-control" id="saAccount" aria-describedby="saAccountFb"><option value="">Select account</option></select>
              <div class="invalid-feedback" id="saAccountFb">Select the account the money was received into.</div>
            </div>
            <div class="form-group">
              <label for="saNote">Note</label>
              <input type="text" class="form-control" id="saNote" maxlength="<?= DT_MAX_NOTE ?>" aria-describedby="saNoteFb">
              <div class="invalid-feedback" id="saNoteFb">Note is too long.</div>
            </div>
          </div>

          <div class="lines-head">
            <h6 class="lines-title" id="saLinesHeading">Lines</h6>
            <button type="button" class="btn btn-primary btn-sm" id="btnAddSaleLine"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add line</button>
          </div>
          <div class="table-scroll sale-lines-scroll">
            <table class="table table-bordered lines-table" aria-labelledby="saLinesHeading">
              <thead>
                <tr>
                  <th>Livestock</th>
                  <th class="w-qty">Quantity</th>
                  <th class="w-price">Price Each ($)</th>
                  <th class="w-total text-right">Line Total</th>
                  <th class="w-rm text-center"><span class="sr-only">Remove</span></th>
                </tr>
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

/** Old one-animal modal, no longer used (delete it when you want). */
function dt_modal_sale_old(): void
{
    ?>
  <div class="modal fade" id="saleModal" tabindex="-1" role="dialog" aria-labelledby="saleModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable" role="document">
      <form class="modal-content" id="saleForm" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="saleModalTitle">Add New Sale</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="form-grid">
            <div class="form-group">
              <label for="saCustomer">Customer <span class="req">*</span></label>
              <select class="form-control" id="saCustomer" required aria-describedby="saCustomerFb">
                <option value="">Select customer</option>
              </select>
              <div class="invalid-feedback" id="saCustomerFb">Customer is required.</div>
            </div>
            <div class="form-group">
              <label for="saDate">Sale Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="saDate" required aria-describedby="saDateFb">
              <div class="invalid-feedback" id="saDateFb">Sale date must be a valid date.</div>
            </div>
            <div class="form-group">
              <label for="saRef">Reference</label>
              <input type="text" class="form-control" id="saRef" maxlength="<?= DT_MAX_REFERENCE ?>" aria-describedby="saRefHelp saRefFb">
              <div class="helper-line" id="saRefHelp">Customer order or reference number.</div>
              <div class="invalid-feedback" id="saRefFb">Reference is too long.</div>
            </div>
            <div class="form-group">
              <label for="saLivestock">Livestock <span class="req">*</span></label>
              <select class="form-control" id="saLivestock" required aria-describedby="saLivestockHelp saLivestockFb">
                <option value="">Select livestock</option>
              </select>
              <div class="helper-line" id="saLivestockHelp" aria-live="polite"></div>
              <div class="invalid-feedback" id="saLivestockFb">Select a livestock item.</div>
            </div>
            <div class="form-group">
              <label for="saQty">Quantity (head count) <span class="req">*</span></label>
              <input type="number" class="form-control" id="saQty" min="1" max="999999" step="1" inputmode="numeric" required aria-describedby="saQtyHelp saQtyFb">
              <div class="helper-line" id="saQtyHelp" aria-live="polite"></div>
              <div class="invalid-feedback" id="saQtyFb">Quantity must be a whole number greater than 0.</div>
            </div>
            <div class="form-group">
              <label for="saPrice">Price Each ($) <span class="req">*</span></label>
              <input type="number" class="form-control" id="saPrice" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0" required aria-describedby="saPriceHelp saPriceFb">
              <div class="helper-line" id="saPriceHelp" aria-live="polite"></div>
              <div class="invalid-feedback" id="saPriceFb">Price Each must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group">
              <label for="saTotal">Total</label>
              <input type="text" class="form-control" id="saTotal" value="$0.00" readonly aria-readonly="true">
            </div>
            <div class="form-group">
              <label for="saPaid">Paid Amount ($)</label>
              <input type="number" class="form-control" id="saPaid" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0" aria-describedby="saPaidFb">
              <div class="invalid-feedback" id="saPaidFb">Paid amount must be 0 or more, with up to 2 decimals.</div>
            </div>
            <div class="form-group">
              <label for="saAccount">Receipt To Account <span class="req" id="saAccountReq" hidden>*</span></label>
              <select class="form-control" id="saAccount" aria-describedby="saAccountFb">
                <option value="">Select account</option>
              </select>
              <div class="invalid-feedback" id="saAccountFb">Select the account the money was received into.</div>
            </div>
            <div class="form-group">
              <label for="saNote">Note</label>
              <input type="text" class="form-control" id="saNote" maxlength="<?= DT_MAX_NOTE ?>" aria-describedby="saNoteFb">
              <div class="invalid-feedback" id="saNoteFb">Note is too long.</div>
            </div>
          </div>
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

/**
 * Make quotation modal (header fields, livestock lines table, grand total).
 *
 * @return void
 */
function dt_modal_quotation(): void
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
          <div class="form-grid">
            <div class="form-group">
              <label for="quCustomer">Customer <span class="req">*</span></label>
              <div class="input-group">
                <select class="form-control" id="quCustomer" required aria-describedby="quCustomerFb qcqOk">
                  <option value="">Select customer</option>
                </select>
                <div class="input-group-append">
                  <button type="button" class="btn btn-quick-add" id="btnQcqAdd" aria-expanded="false" aria-controls="qcqPanel" aria-label="Add new customer" title="Add new customer"><i class="fas fa-plus" aria-hidden="true"></i></button>
                </div>
                <div class="invalid-feedback" id="quCustomerFb">Customer is required.</div>
              </div>
              <div class="quick-ok" id="qcqOk" role="status" aria-live="polite"></div>
              <div class="helper-line cust-pos" id="quCustPos" aria-live="polite" hidden></div>
              <div class="mt-2" id="quWalkinWrap" hidden>
                <label for="quWalkinName">Walk-in name (optional)</label>
                <input type="text" class="form-control" id="quWalkinName" maxlength="<?= DT_MAX_WALKIN ?>" aria-describedby="quWalkinNameFb">
                <div class="invalid-feedback" id="quWalkinNameFb">Walk-in name is too long (maximum <?= DT_MAX_WALKIN ?> characters).</div>
              </div>
            </div>
            <div class="form-group">
              <label for="quDate">Quotation Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="quDate" required aria-describedby="quDateFb">
              <div class="invalid-feedback" id="quDateFb">Quotation date must be a valid date.</div>
            </div>
            <div class="quick-panel" id="qcqPanel" role="group" aria-labelledby="qcqTitle" hidden>
              <div class="quick-title" id="qcqTitle">New customer</div>
              <div class="quick-grid">
                <div class="form-group">
                  <label for="qcqName">Customer name <span class="req">*</span></label>
                  <input type="text" class="form-control" id="qcqName" maxlength="<?= DT_MAX_NAME ?>" aria-describedby="qcqNameFb">
                  <div class="invalid-feedback" id="qcqNameFb" data-default="Customer name is required.">Customer name is required.</div>
                </div>
                <div class="form-group">
                  <label for="qcqContact">Contact</label>
                  <input type="text" class="form-control" id="qcqContact" maxlength="<?= DT_MAX_CONTACT ?>" aria-describedby="qcqContactFb">
                  <div class="invalid-feedback" id="qcqContactFb" data-default="Contact is too long (maximum <?= DT_MAX_CONTACT ?> characters).">Contact is too long (maximum <?= DT_MAX_CONTACT ?> characters).</div>
                </div>
              </div>
              <div class="form-group">
                <label for="qcqAddress">Address</label>
                <input type="text" class="form-control" id="qcqAddress" maxlength="<?= DT_MAX_ADDRESS ?>" aria-describedby="qcqAddressFb">
                <div class="invalid-feedback" id="qcqAddressFb" data-default="Address is too long (maximum <?= DT_MAX_ADDRESS ?> characters).">Address is too long (maximum <?= DT_MAX_ADDRESS ?> characters).</div>
              </div>
              <div class="quick-actions">
                <button type="button" class="btn btn-success btn-sm btn-quick-save" id="btnQcqSave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
                <button type="button" class="btn btn-secondary btn-sm" id="btnQcqCancel">Cancel</button>
              </div>
            </div>
            <div class="form-group">
              <label for="quValid">Valid Until</label>
              <input type="date" class="form-control" id="quValid" aria-describedby="quValidHelp quValidFb">
              <div class="helper-line" id="quValidHelp">Optional. Not before the quotation date.</div>
              <div class="invalid-feedback" id="quValidFb">Valid until must be a valid date, not before the quotation date.</div>
            </div>
            <div class="form-group">
              <label for="quRef">Reference</label>
              <input type="text" class="form-control" id="quRef" maxlength="<?= DT_MAX_REFERENCE ?>" aria-describedby="quRefHelp quRefFb">
              <div class="helper-line" id="quRefHelp">Customer request or reference number.</div>
              <div class="invalid-feedback" id="quRefFb">Reference is too long.</div>
            </div>
            <div class="form-group">
              <label for="quStatus">Status <span class="req">*</span></label>
              <select class="form-control" id="quStatus" required aria-describedby="quStatusFb">
<?php foreach (DT_QUOTATION_STATUSES as $st): ?>
                <option value="<?= dt_e($st) ?>"><?= dt_e($st) ?></option>
<?php endforeach; ?>
              </select>
              <div class="invalid-feedback" id="quStatusFb">Select a valid status.</div>
            </div>
            <div class="form-group">
              <label for="quNote">Note</label>
              <input type="text" class="form-control" id="quNote" maxlength="<?= DT_MAX_NOTE ?>" aria-describedby="quNoteFb">
              <div class="invalid-feedback" id="quNoteFb">Note is too long.</div>
            </div>
          </div>

          <div class="lines-head">
            <h6 class="lines-title" id="quLinesHeading">Lines</h6>
            <button type="button" class="btn btn-primary btn-sm" id="btnAddQuoteLine"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add line</button>
          </div>
          <div class="table-scroll">
            <table class="table table-bordered lines-table" aria-labelledby="quLinesHeading">
              <thead>
                <tr>
                  <th>Livestock</th>
                  <th class="w-qty">Quantity</th>
                  <th class="w-price">Price Each ($)</th>
                  <th class="w-total text-right">Line Total</th>
                  <th class="w-rm text-center"><span class="sr-only">Remove</span></th>
                </tr>
              </thead>
              <tbody id="quLinesBody"></tbody>
            </table>
          </div>
          <div class="invalid-feedback d-block" id="quLinesFb" role="alert" hidden>Add at least one line.</div>
        </div>
        <div class="modal-footer">
          <div class="totals-box" aria-live="polite">
            <div>Grand total: <strong id="quGrandTotal">$0.00</strong></div>
          </div>
          <button type="submit" class="btn btn-success btn-sm" id="btnSaveQuotation"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
<?php
}

function dt_modal_quotation_old(): void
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
          <div class="form-grid">
            <div class="form-group">
              <label for="quCustomer">Customer <span class="req">*</span></label>
              <select class="form-control" id="quCustomer" required aria-describedby="quCustomerFb">
                <option value="">Select customer</option>
              </select>
              <div class="invalid-feedback" id="quCustomerFb">Customer is required.</div>
              <div class="helper-line cust-pos" id="quCustPos" aria-live="polite" hidden></div>
              <div class="mt-2" id="quWalkinWrap" hidden>
                <label for="quWalkinName">Walk-in name (optional)</label>
                <input type="text" class="form-control" id="quWalkinName" maxlength="<?= DT_MAX_WALKIN ?>" aria-describedby="quWalkinNameFb">
                <div class="invalid-feedback" id="quWalkinNameFb">Walk-in name is too long (maximum <?= DT_MAX_WALKIN ?> characters).</div>
              </div>
            </div>
            <div class="form-group">
              <label for="quDate">Quotation Date <span class="req">*</span></label>
              <input type="date" class="form-control" id="quDate" required aria-describedby="quDateFb">
              <div class="invalid-feedback" id="quDateFb">Quotation date must be a valid date.</div>
            </div>
            <div class="form-group">
              <label for="quValid">Valid Until</label>
              <input type="date" class="form-control" id="quValid" aria-describedby="quValidHelp quValidFb">
              <div class="helper-line" id="quValidHelp">Optional. Not before the quotation date.</div>
              <div class="invalid-feedback" id="quValidFb">Valid until must be a valid date, not before the quotation date.</div>
            </div>
            <div class="form-group">
              <label for="quRef">Reference</label>
              <input type="text" class="form-control" id="quRef" maxlength="<?= DT_MAX_REFERENCE ?>" aria-describedby="quRefHelp quRefFb">
              <div class="helper-line" id="quRefHelp">Customer request or reference number.</div>
              <div class="invalid-feedback" id="quRefFb">Reference is too long.</div>
            </div>
            <div class="form-group">
              <label for="quStatus">Status <span class="req">*</span></label>
              <select class="form-control" id="quStatus" required aria-describedby="quStatusFb">
<?php foreach (DT_QUOTATION_STATUSES as $st): ?>
                <option value="<?= dt_e($st) ?>"><?= dt_e($st) ?></option>
<?php endforeach; ?>
              </select>
              <div class="invalid-feedback" id="quStatusFb">Select a valid status.</div>
            </div>
            <div class="form-group">
              <label for="quNote">Note</label>
              <input type="text" class="form-control" id="quNote" maxlength="<?= DT_MAX_NOTE ?>" aria-describedby="quNoteFb">
              <div class="invalid-feedback" id="quNoteFb">Note is too long.</div>
            </div>
          </div>

          <div class="lines-head">
            <h6 class="lines-title" id="quLinesHeading">Lines</h6>
            <button type="button" class="btn btn-primary btn-sm" id="btnAddQuoteLine"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add line</button>
          </div>
          <div class="table-scroll">
            <table class="table table-bordered lines-table" aria-labelledby="quLinesHeading">
              <thead>
                <tr>
                  <th>Livestock</th>
                  <th class="w-qty">Quantity</th>
                  <th class="w-price">Price Each ($)</th>
                  <th class="w-total text-right">Line Total</th>
                  <th class="w-rm text-center"><span class="sr-only">Remove</span></th>
                </tr>
              </thead>
              <tbody id="quLinesBody"></tbody>
            </table>
          </div>
          <div class="invalid-feedback d-block" id="quLinesFb" role="alert" hidden>Add at least one line.</div>
        </div>
        <div class="modal-footer">
          <div class="totals-box" aria-live="polite">
            <div>Grand total: <strong id="quGrandTotal">$0.00</strong></div>
          </div>
          <button type="submit" class="btn btn-success btn-sm" id="btnSaveQuotation"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
<?php
}

/**
 * Sales list modal: every invoice with returned, refunded, paid and balance; opens the invoice, return and refund modals.
 *
 * @return void
 */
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
            <thead>
              <tr>
                <th class="px60">#</th>
                <th class="px120">Date</th>
                <th>Customer</th>
                <th class="px120">Reference</th>
                <th class="px120">Total</th>
                <th class="px120">Returned</th>
                <th class="px120">Refunded</th>
                <th class="px120">Paid</th>
                <th class="px140">Balance</th>
                <th class="px220 text-center">Action</th>
              </tr>
            </thead>
            <tbody></tbody>
          </table>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button>
        </div>
      </div>
    </div>
  </div>
<?php
}

/**
 * Invoice modal: printable invoice, export buttons, history of returns and refunds, Make Return, Make Refund, Delete Invoice.
 *
 * @return void
 */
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
            <img class="inv-watermark" id="invWatermark" alt="" aria-hidden="true" hidden>
            <div class="inv-watermark inv-watermark-text" id="invWatermarkText" aria-hidden="true" hidden></div>
            <div class="inv-head">
              <div class="inv-brand">
                <img id="invLogo" alt="Bushra Farming and Livestock logo" hidden>
                <div><div class="inv-farm" id="invFarm"></div><div class="inv-co"></div></div>
              </div>
              <div class="inv-title">
                <h2>INVOICE #<span id="invNo"></span></h2>
                <div>Date: <strong id="invDate"></strong></div>
              </div>
            </div>

            <div class="inv-meta">
              <div><span class="lbl">Customer</span><br><strong id="invCustomer"></strong></div>
              <div><span class="lbl">Reference</span><br><span id="invRef"></span></div>
              <div><span class="lbl">Contact</span><br><span id="invContact"></span></div>
              <div><span class="lbl">Address</span><br><span id="invAddress"></span></div>
              <div><span class="lbl">Note</span><br><span id="invNote"></span></div>
            </div>

            <div class="table-scroll">
              <table id="invLinesTable" class="table table-bordered inv-lines" aria-label="Invoice lines">
                <thead>
                  <tr>
                    <th class="px60">#</th>
                    <th>Livestock</th>
                    <th class="px140">Type</th>
                    <th class="px120 text-right">Quantity</th>
                    <th class="px140 text-right">Price Each</th>
                    <th class="px140 text-right">Line total</th>
                  </tr>
                </thead>
                <tbody></tbody>
              </table>
            </div>

            <div class="inv-totals" aria-live="polite">
              <div class="inv-row"><span>Total</span><span id="invTotal"></span></div>
              <div class="inv-row"><span>Returned (value of returns)</span><span id="invReturned"></span></div>
              <div class="inv-row"><span>Net total</span><strong id="invNet"></strong></div>
              <div class="inv-row"><span>Paid</span><span id="invPaid"></span></div>
              <div class="inv-row"><span>Refunded</span><span id="invRefunded"></span></div>
              <div class="inv-row grand"><span id="invBalLabel">Balance due</span><span><strong id="invBalance"></strong> <span class="badge" id="invStatus"></span></span></div>
            </div>

            <h6 class="lines-title mt-3" id="invHistoryHeading">Returns and refunds</h6>
            <ul class="inv-history" id="invHistory" aria-labelledby="invHistoryHeading"></ul>
          </div>
          <p class="helper-line no-print mt-2" id="invActionHelp" aria-live="polite"></p>
        </div>
        <div class="modal-footer">
          <div class="inv-btns" id="invBtns"></div>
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

/**
 * Make return modal (one row per livestock line of the invoice; ids start with "re").
 *
 * @return void
 */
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
              <input type="date" class="form-control" id="reDate" required aria-describedby="reDateHelp reDateFb">
              <div class="helper-line" id="reDateHelp">Not before the invoice date.</div>
              <div class="invalid-feedback" id="reDateFb">Return date must be a valid date, not before the invoice date.</div>
            </div>
            <div class="form-group">
              <label for="reNote">Note</label>
              <input type="text" class="form-control" id="reNote" maxlength="<?= DT_MAX_NOTE ?>" aria-describedby="reNoteFb">
              <div class="invalid-feedback" id="reNoteFb">Note is too long.</div>
            </div>
          </div>

          <div class="lines-head">
            <h6 class="lines-title" id="reLinesHeading">Animals to return</h6>
          </div>
          <div class="table-scroll">
            <table class="table table-bordered lines-table returns-table" aria-labelledby="reLinesHeading">
              <thead>
                <tr>
                  <th>Livestock</th>
                  <th class="text-right">Sold</th>
                  <th class="text-right">Already returned</th>
                  <th class="text-right">Returnable</th>
                  <th class="w-qty">Return quantity</th>
                  <th class="w-price text-right">Price Each</th>
                  <th class="w-total text-right">Line total</th>
                </tr>
              </thead>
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

/**
 * Make refund modal (ids start with "rf").
 *
 * @return void
 */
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
              <input type="date" class="form-control" id="rfDate" required aria-describedby="rfDateHelp rfDateFb">
              <div class="helper-line" id="rfDateHelp">Not before the invoice date.</div>
              <div class="invalid-feedback" id="rfDateFb">Refund date must be a valid date, not before the invoice date.</div>
            </div>
            <div class="form-group">
              <label for="rfReturn">Return</label>
              <select class="form-control" id="rfReturn" aria-describedby="rfReturnFb">
                <option value="0">No return</option>
              </select>
              <div class="invalid-feedback" id="rfReturnFb">The selected return does not belong to this invoice.</div>
            </div>
            <div class="form-group">
              <label for="rfAmount">Amount ($) <span class="req">*</span></label>
              <input type="number" class="form-control" id="rfAmount" min="0.01" max="999999999.99" step="0.01" inputmode="decimal" required aria-describedby="rfAmountHelp rfAmountFb">
              <div class="helper-line" id="rfAmountHelp" aria-live="polite"></div>
              <div class="invalid-feedback" id="rfAmountFb">Amount must be greater than 0, with up to 2 decimals.</div>
            </div>
            <div class="form-group">
              <label for="rfAccount">Paid From Account <span class="req">*</span></label>
              <select class="form-control" id="rfAccount" required aria-describedby="rfAccountHelp rfAccountFb">
                <option value="">Select account</option>
              </select>
              <div class="helper-line" id="rfAccountHelp" aria-live="polite"></div>
              <div class="invalid-feedback" id="rfAccountFb">Select the account the refund is paid from.</div>
            </div>
            <div class="form-group">
              <label for="rfNote">Note</label>
              <input type="text" class="form-control" id="rfNote" maxlength="<?= DT_MAX_NOTE ?>" aria-describedby="rfNoteFb">
              <div class="invalid-feedback" id="rfNoteFb">Note is too long.</div>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <div class="totals-box" aria-live="polite">
            <div>Refund: <strong id="rfFootAmount">$0.00</strong></div>
            <div>Left to refund after this: <strong id="rfFootLeft">$0.00</strong></div>
          </div>
          <button type="submit" class="btn btn-success btn-sm" id="btnSaveRefund"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
<?php
}

/**
 * Delete invoice confirmation modal (ids start with "id").
 *
 * @return void
 */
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
          <p class="helper-line mt-2">The animals go back into stock. Its returns, refunds and automatic receipt are removed.</p>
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

/**
 * Delete livestock modal.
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
          <h5 class="modal-title" id="deleteModalTitle">Delete Livestock</h5>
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
 * 6b. NEW MODALS: quotations list / view / delete, purchases list / view / delete
 * ============================================================== */

/**
 * Quotations list modal (ids start with "quotations").
 *
 * @return void
 */
function dt_modal_quotations(): void
{
    ?>
  <div class="modal fade" id="quotationsModal" tabindex="-1" role="dialog" aria-labelledby="quotationsModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="quotationsModalTitle">Quotations</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <table id="quotationsTable" class="table table-hover table-bordered">
            <thead>
              <tr>
                <th class="px60">#</th>
                <th class="px120">Date</th>
                <th>Customer</th>
                <th class="px120">Reference</th>
                <th class="px120">Valid until</th>
                <th class="px120">Total</th>
                <th class="px120">Stage</th>
                <th class="px220 text-center">Action</th>
              </tr>
            </thead>
            <tbody></tbody>
          </table>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button>
        </div>
      </div>
    </div>
  </div>
<?php
}

/**
 * Quotation view modal: printable on A4 like the invoice (ids start with "qv").
 *
 * @return void
 */
function dt_modal_quotationview(): void
{
    ?>
  <div class="modal fade" id="quotationViewModal" tabindex="-1" role="dialog" aria-labelledby="quotationViewTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="quotationViewTitle">Quotation</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="invoice-sheet" id="qvSheet">
            <img class="inv-watermark" id="qvWatermark" alt="" aria-hidden="true" hidden>
            <div class="inv-watermark inv-watermark-text" id="qvWatermarkText" aria-hidden="true" hidden></div>
            <div class="inv-head">
              <div class="inv-brand">
                <img id="qvLogo" alt="Bushra Farming and Livestock logo" hidden>
                <div><div class="inv-farm" id="qvFarm"></div><div class="inv-co"></div></div>
              </div>
              <div class="inv-title">
                <h2>QUOTATION #<span id="qvNo"></span></h2>
                <div>Date: <strong id="qvDate"></strong></div>
              </div>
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
              <table id="qvLinesTable" class="table table-bordered inv-lines" aria-label="Quotation lines">
                <thead>
                  <tr>
                    <th class="px60">#</th>
                    <th>Livestock</th>
                    <th class="px140">Type</th>
                    <th class="px120 text-right">Quantity</th>
                    <th class="px140 text-right">Price Each</th>
                    <th class="px140 text-right">Line total</th>
                  </tr>
                </thead>
                <tbody></tbody>
              </table>
            </div>

            <div class="inv-totals" aria-live="polite">
              <div class="inv-row grand"><span>Total</span><strong id="qvTotal"></strong></div>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <div class="inv-btns" id="qvBtns"></div>
          <button type="button" class="btn btn-secondary btn-sm" id="btnQvEdit"><i class="fas fa-edit mr-1" aria-hidden="true"></i> Edit</button>
          <button type="button" class="btn btn-danger btn-sm" id="btnQvDelete"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete</button>
          <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button>
        </div>
      </div>
    </div>
  </div>
<?php
}

/**
 * Delete quotation confirmation modal (ids start with "qd").
 *
 * @return void
 */
function dt_modal_quotationdelete(): void
{
    ?>
  <div class="modal fade" id="quotationDeleteModal" tabindex="-1" role="dialog" aria-labelledby="quotationDeleteTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="quotationDeleteTitle">Delete Quotation</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <p>Delete quotation <b id="qdNo"></b> of <b id="qdCustomer"></b>? This cannot be undone.</p>
          <p class="helper-line mt-2">A quotation never changes stock.</p>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-danger btn-sm" id="btnConfirmQDelete"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete</button>
          <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </div>
    </div>
  </div>
<?php
}

/**
 * Purchases list modal (ids start with "purchases").
 *
 * @return void
 */
function dt_modal_purchases(): void
{
    ?>
  <div class="modal fade" id="purchasesModal" tabindex="-1" role="dialog" aria-labelledby="purchasesModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="purchasesModalTitle">Purchases</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <table id="purchasesTable" class="table table-hover table-bordered">
            <thead>
              <tr>
                <th class="px60">#</th>
                <th class="px120">Date</th>
                <th>Supplier</th>
                <th class="px120">Reference</th>
                <th class="px120">Total</th>
                <th class="px120">Paid</th>
                <th class="px140">Balance due</th>
                <th class="px120">Stage</th>
                <th class="px220 text-center">Action</th>
              </tr>
            </thead>
            <tbody></tbody>
          </table>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button>
        </div>
      </div>
    </div>
  </div>
<?php
}

/**
 * Purchase view modal: printable on A4 like the invoice (ids start with "pv").
 *
 * @return void
 */
function dt_modal_purchaseview(): void
{
    ?>
  <div class="modal fade" id="purchaseViewModal" tabindex="-1" role="dialog" aria-labelledby="purchaseViewTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="purchaseViewTitle">Purchase</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="invoice-sheet" id="pvSheet">
            <img class="inv-watermark" id="pvWatermark" alt="" aria-hidden="true" hidden>
            <div class="inv-watermark inv-watermark-text" id="pvWatermarkText" aria-hidden="true" hidden></div>
            <div class="inv-head">
              <div class="inv-brand">
                <img id="pvLogo" alt="Bushra Farming and Livestock logo" hidden>
                <div><div class="inv-farm" id="pvFarm"></div><div class="inv-co"></div></div>
              </div>
              <div class="inv-title">
                <h2>PURCHASE #<span id="pvNo"></span></h2>
                <div>Date: <strong id="pvDate"></strong></div>
              </div>
            </div>

            <div class="inv-meta">
              <div><span class="lbl">Supplier</span><br><strong id="pvSupplier"></strong></div>
              <div><span class="lbl">Reference</span><br><span id="pvRef"></span></div>
              <div><span class="lbl">Paid from account</span><br><span id="pvAccount"></span></div>
              <div><span class="lbl">Note</span><br><span id="pvNote"></span></div>
            </div>

            <div class="table-scroll">
              <table id="pvLinesTable" class="table table-bordered inv-lines" aria-label="Purchase lines">
                <thead>
                  <tr>
                    <th class="px60">#</th>
                    <th>Item</th>
                    <th class="px140">Type</th>
                    <th class="px120 text-right">Quantity</th>
                    <th class="px140 text-right">Cost Each</th>
                    <th class="px140 text-right">Line total</th>
                  </tr>
                </thead>
                <tbody></tbody>
              </table>
            </div>

            <div class="inv-totals" aria-live="polite">
              <div class="inv-row"><span>Total</span><span id="pvTotal"></span></div>
              <div class="inv-row"><span>Paid</span><span id="pvPaid"></span></div>
              <div class="inv-row grand"><span>Balance due</span><span><strong id="pvBalance"></strong> <span class="badge" id="pvStatus"></span></span></div>
            </div>
          </div>
          <p class="helper-line no-print mt-2" id="pvActionHelp" aria-live="polite"></p>
        </div>
        <div class="modal-footer">
          <div class="inv-btns" id="pvBtns"></div>
          <button type="button" class="btn btn-secondary btn-sm" id="btnPvEdit"><i class="fas fa-edit mr-1" aria-hidden="true"></i> Edit</button>
          <button type="button" class="btn btn-danger btn-sm" id="btnPvDelete"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete</button>
          <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button>
        </div>
      </div>
    </div>
  </div>
<?php
}

/**
 * Delete purchase confirmation modal (ids start with "pd").
 *
 * @return void
 */
function dt_modal_purchasedelete(): void
{
    ?>
  <div class="modal fade" id="purchaseDeleteModal" tabindex="-1" role="dialog" aria-labelledby="purchaseDeleteTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="purchaseDeleteTitle">Delete Purchase</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <p>Delete purchase <b id="pdNo"></b> from <b id="pdSupplier"></b>? This cannot be undone.</p>
          <p class="helper-line mt-2">The animals it added come out of stock. Its automatic payment is removed.</p>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-danger btn-sm" id="btnConfirmPDelete"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete</button>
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
 * LOGIN REQUIRED (same as dashboard.php): signed-in user with the Livestock permission (menu 3, submenu 1).
 * ============================================================== */

dt_security_headers();

dt_require_login();         // anonymous: redirect to login.php (POST = JSON 401)
dt_require_permission(3, 1); // no Livestock permission: 403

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

/* Sidebar and user menu, same entries and permission ids as pages/dashboard.php.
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
    ['tasks', 'Tasks', 'tasks', 12, 'tasks.php', []],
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
        ['Tasks Report', 'tasksreport.php', 26],
        ['Trial Balance', 'trialbalance.php', 22],
        ['Income Statement', 'incomestatement.php', 17],
        ['Equity Statement', 'equitystatement.php', 18],
        ['Balance Sheet', 'balancesheet.php', 19],
        ['Cash Flow', 'cashflow.php', 20],
    ]],
    ['settings', 'Settings', 'settings', 9, 'settings.php', []],
];
$bfNavigation = [];
foreach ($bfMenu as [$bfKey, $bfLabel, $bfIcon, $bfMenuId, $bfPage, $bfSubs]) {
    if ($bfSubs === []) {
        if (dt_has_permission($bfMenuId, 1)) {
            $bfNavigation[] = [$bfKey, $bfLabel, $bfIcon, $bfPage, []];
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
        $bfNavigation[] = [$bfKey, $bfLabel, $bfIcon, $bfPage, $bfAllowed];
    }
}
$bfUserMenu = [];
if (dt_has_permission(10, 1)) {
    $bfUserMenu[] = ['Users', 'users.php', 'users'];
}
if (dt_has_permission(10, 2)) {
    $bfUserMenu[] = ['Activities', 'activities.php', 'activities'];
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

/**
 * Sidebar: key, label, icon, page, submenu links (label, page). Same menu as pages/dashboard.php, without the Sales group
 * (sales and quotations are made from the Livestock page).
 * ALL pages live flat in pages/ (no people/, accounting/ or reports/ sub-folders), so every link is just a file name.
 * Single pages (Purchases, Products, Livestock, Settings, Users, Activities) stay directly in pages/.
 *
 * @var list<array{0:string,1:string,2:string,3:string,4:list<array{0:string,1:string}>}> $navigation
 */
$navigation = [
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
        ['Receipts',          'receipts.php'],
        ['Customer Deposit',  'customerdeposit.php'],
        ['Payments',          'payments.php'],
        ['Expenses',          'expenses.php'],
        ['Account Transfer',  'accounttransfer.php'],
        ["Owner's Equity",    'equity.php'],
        ['Payrolls',          'payrolls.php'],
        ['Assets',            'assets.php'],
    ]],
    ['reports',    'Reports',    'reports',    'salesreport.php', [
        ['Sales Report',      'salesreport.php'],
        ['Livestock',         'livestockreport.php'],
        ['Customers',         'customersreport.php'],
        ['Suppliers',         'suppliersreport.php'],
        ['Employees',         'employeesreport.php'],
        ['Shareholders',      'shareholdersreport.php'],
        ['Users',             'usersreport.php'],
        ['Chart of Accounts', 'chartofaccountsreport.php'],
        ['Receipts',          'receiptsreport.php'],
        ['Deposit Report',    'depositreport.php'],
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

/** @var list<array{0:string,1:string,2:string}> $userMenu label, page, icon (top-right menu) */
$userMenu = [
    ['Users',      'users.php',      'users'],
    ['Activities', 'activities.php', 'activities'],
];

$page = [
    'nav' => $bfNavigation, 'userMenu' => $bfUserMenu, 'userName' => $userName, 'initial' => $initial,
    'agencyName' => $agencyName, 'logoUrl' => $logoUrl, 'logoutUrl' => $logoutUrl,
    'csrfField' => $csrfField, 'docTitle' => 'Livestock', 'heading' => 'Livestock',
    'sub' => 'Manage the livestock of the farm.',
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
dt_modal_livestock();
dt_modal_purchase();
dt_modal_sale();
dt_modal_quotation();
dt_modal_sales();
dt_modal_invoice();
dt_modal_return();
dt_modal_refund();
dt_modal_invoicedelete();
dt_modal_delete();
dt_modal_quotations();
dt_modal_quotationview();
dt_modal_quotationdelete();
dt_modal_purchases();
dt_modal_purchaseview();
dt_modal_purchasedelete();
dt_modal_ladjustments();
dt_modal_lexpenses();

$cfg       = ['csrf' => $csrf, 'self' => 'livestock.php', 'maxStock' => DT_MAX_STOCK, 'maxMoney' => 9999999.99, 'maxLines' => DT_MAX_LINES, 'farm' => $co['name'], 'logo' => $co['logo'] !== '' ? $co['logo'] : $logoUrl, 'phone' => $co['phone'], 'email' => $co['email'], 'address' => $co['address']];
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

    // Money display: 1,234.50
    function money(v) {
      return minorMoney(toMinorSigned(String(v))).replace('$', '');
    }

    // Valid money text: up to 7 digits, up to 2 decimals
    var JA = { lists: { assets: [], liability: [], revenue: [], expense: [] }, defaults: {} };
    function jaTake(src) { if (src && src.jaccounts) { JA = src.jaccounts; } }
    function jaOpts(key, placeholder) {
      var h = '<option value="">' + esc(placeholder) + '</option>';
      $.each(JA.lists[key] || [], function (i, r) { h += '<option value="' + Number(r.accountid) + '">' + esc(r.code + ' ' + r.accountname) + '</option>'; });
      return h;
    }
    // select "wanted" (account id), else "fallback", else nothing
    function jaSet(sel, wanted, fallback) {
      var $s = $(sel), v = String(Number(wanted) > 0 ? wanted : (Number(fallback) > 0 ? fallback : ''));
      $s.val(v);
      if ($s.val() === null) { $s.val(''); }
    }
    function jaFill(sel, key, placeholder, wanted, fallback) { $(sel).html(jaOpts(key, placeholder)); jaSet(sel, wanted, fallback); }

    function validMoney(v) {
      return /^\d{1,7}(\.\d{1,2})?$/.test(v);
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
    /* ---------- DataTable ---------- */
    var exportCols = { columns: [0, 1, 2, 3, 4, 5, 6] };

    var table = $('#livestockTable').DataTable({
      ajax: {
        url: URL_SELF,
        type: 'POST',
        data: function (d) { d.action = 'list'; d.csrf_token = CSRF; },
        dataSrc: 'data',
        error: function (xhr) { if (window.console) { console.warn('livestock list request failed (HTTP ' + (xhr && xhr.status) + ')'); } }
      },
      columns: [
        { data: 'livestockid' },
        { data: 'name', render: function (d) { return esc(d); } },
        { data: 'type', render: function (d) { return esc(d); } },
        {
          data: 'currentstock', className: 'text-right',
          render: function (d, type) { return type === 'display' ? Number(d).toLocaleString('en-US') : d; }
        },
        {
          data: 'costeach', className: 'text-right',
          render: function (d, type) { return type === 'display' || type === 'filter' ? money(d) : Number(toMinorSigned(d)); }
        },
        {
          data: 'priceeach', className: 'text-right',
          render: function (d, type) { return type === 'display' || type === 'filter' ? money(d) : Number(toMinorSigned(d)); }
        },
        {
          data: 'stage',
          render: function (d, type) {
            if (type !== 'display') { return d; }
            return '<span class="badge ' + (String(d).toLowerCase() === 'active' ? 'st-active' : 'st-inactive') + '">' + esc(d) + '</span>';
          }
        },
        {
          data: null, orderable: false, searchable: false, className: 'text-center text-nowrap',
          render: function () {
            return '<button type="button" class="btn btn-primary act-btn btn-edit" title="Edit" aria-label="Edit livestock"><i class="fas fa-edit" aria-hidden="true"></i></button> ' +
                   '<button type="button" class="btn btn-danger act-btn btn-del" title="Delete" aria-label="Delete livestock"><i class="fas fa-trash" aria-hidden="true"></i></button>';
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
        { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', title: 'Livestock', exportOptions: exportCols },
        { extend: 'pdfHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF',     title: 'Livestock', exportOptions: exportCols },
        { extend: 'print',      className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-print"></i> Print',      title: 'Livestock', exportOptions: exportCols }
      ],
      language: { search: 'Search:', searchPlaceholder: 'Search livestock...', emptyTable: 'No livestock found' }
    });

    function rowData(el) { return table.row($(el).closest('tr')).data(); }

    /* ---------- Add / Edit modal ---------- */
    var NAME_REQUIRED = 'Name is required.';
    var TYPE_REQUIRED = 'Type is required.';
    var STOCK_INVALID = $('#lStockFb').text();
    var COST_INVALID = $('#lCostEachFb').text();
    var PRICE_INVALID = $('#lpriceeachFb').text();
    var STAGE_REQUIRED = 'Stage is required.';

    function clearInvalid() {
      $('#lName, #lType, #lStock, #lCostEach, #lpriceeach, #lStage').removeClass('is-invalid');
      $('#lNameFb').text(NAME_REQUIRED);
      $('#lTypeFb').text(TYPE_REQUIRED);
      $('#lStockFb').text(STOCK_INVALID);
      $('#lCostEachFb').text(COST_INVALID);
      $('#lpriceeachFb').text(PRICE_INVALID);
      $('#lStageFb').text(STAGE_REQUIRED);
    }

    function openLivestockModal(d) {
      $('#livestockForm')[0].reset();
      clearInvalid();
      $('#lId').val(d ? d.livestockid : 0);
      $('#lName').val(d ? d.name : '');
      $('#lType').val(d ? d.type : '');
      $('#lStock').val(d ? d.currentstock : 0);
      $('#lCostEach').val(d ? d.costeach : '0.00');
      $('#lPriceEach').val(d ? d.priceeach : '0.00');
      $('#lStage').val(d ? d.stage : '');
      $('#livestockModalTitle').text(d ? 'Edit Livestock' : 'Add Livestock');
      $('#livestockModal').modal('show');
    }

    $('#btnAdd').on('click', function () { openLivestockModal(null); });
    $('#livestockTable tbody').on('click', '.btn-edit', function () { openLivestockModal(rowData(this)); });
    $('#livestockModal').on('shown.bs.modal', function () { $('#lName').trigger('focus'); });
    $('#lName, #lType, #lStock, #lCostEach, #lpriceeach, #lStage').on('input', function () { $(this).removeClass('is-invalid'); });

    /* ---------- Save (add / edit) ---------- */
    $('#livestockForm').on('submit', function (e) {
      e.preventDefault();
      clearInvalid();

      var name   = $.trim($('#lName').val());
      var type   = $.trim($('#lType').val());
      var stock  = $.trim($('#lStock').val());
      var cost   = $.trim($('#lCostEach').val());
      var price  = $.trim($('#lpriceeach').val());
      var stage = $.trim($('#lStage').val());
      if (name === '') {
        $('#lName').addClass('is-invalid').trigger('focus');
        return;
      }
      if (type === '') {
        $('#lType').addClass('is-invalid').trigger('focus');
        return;
      }
      if (!/^\d+$/.test(stock) || Number(stock) > CFG.maxStock) {
        $('#lStock').addClass('is-invalid').trigger('focus');
        return;
      }
      if (!validMoney(cost)) {
        $('#lCostEach').addClass('is-invalid').trigger('focus');
        return;
      }
      if (!validMoney(price)) {
        $('#lpriceeach').addClass('is-invalid').trigger('focus');
        return;
      }
      if (stage === '') {
        $('#lStage').addClass('is-invalid').trigger('focus');
        return;
      }

      var $btn = $('#btnSaveLivestock').prop('disabled', true);
      api({
        action: 'save',
        livestockid: $('#lId').val(),
        name: name,
        type: type,
        currentstock: stock,
        costeach: cost,
        priceeach: price,
        stage: stage
      }).done(function (res) {
        if (res.success) {
          toastr.success(res.message);
          $('#livestockModal').modal('hide');
          table.ajax.reload(null, false);
          return;
        }
        if (res.field === 'name') {
          $('#lNameFb').text(res.message);
          $('#lName').addClass('is-invalid').trigger('focus');
        } else if (res.field === 'type') {
          $('#lTypeFb').text(res.message);
          $('#lType').addClass('is-invalid').trigger('focus');
        } else if (res.field === 'currentstock') {
          $('#lStockFb').text(res.message);
          $('#lStock').addClass('is-invalid').trigger('focus');
        } else if (res.field === 'costeach') {
          $('#lCostEachFb').text(res.message);
          $('#lCostEach').addClass('is-invalid').trigger('focus');
        } else if (res.field === 'priceeach') {
          $('#lpriceeachFb').text(res.message);
          $('#lpriceeach').addClass('is-invalid').trigger('focus');
        } else if (res.field === 'stage') {
          $('#lStageFb').text(res.message);
          $('#lStage').addClass('is-invalid').trigger('focus');
        }
        toastr.error(res.message);
      }).always(function () { $btn.prop('disabled', false); });
    });

    /* ---------- Delete ---------- */
    var deleteId = 0;

    $('#livestockTable tbody').on('click', '.btn-del', function () {
      var d = rowData(this);
      deleteId = d.livestockid;
      $('#delName').text(d.name);
      $('#deleteModal').modal('show');
    });

    $('#btnConfirmDelete').on('click', function () {
      var $btn = $(this).prop('disabled', true);
      api({ action: 'delete', livestockid: deleteId }).done(function (res) {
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
     * Purchase Livestock (exact money math with BigInt, no floats)
     * ============================================================== */
    var RE_QTY    = /^\d{1,6}$/;
    var RE_PRICE  = /^\d{1,7}(\.\d{1,2})?$/;
    var RE_PAID   = /^\d{1,9}(\.\d{1,2})?$/;
    var MAX_TOTAL = 99999999999n;

    function pad2(n) { return (n < 10 ? '0' : '') + n; }
    function ymd(date) { return date.getFullYear() + '-' + pad2(date.getMonth() + 1) + '-' + pad2(date.getDate()); }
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

    var PL = { suppliers: [], livestock: [], accounts: [] };
    var PLIVE = {};
    var PACC  = {};
    var puSaving = false;
    var puOpening = false;
    var puBalanceFlagged = false;
    var puBalanceBlocked = false;

    function indexPurchaseLookups() {
      PLIVE = {};
      PACC  = {};
      $.each(PL.livestock || [], function (i, r) { PLIVE[String(r.livestockid)] = r; });
      $.each(PL.accounts || [], function (i, r) {
        PACC[String(r.accountid)] = { balance: toMinorSigned(r.balance), label: r.code + ' ' + r.accountname };
      });
    }

    /* ---------- Field map (server field keys) ---------- */
    var puPriceTouched = false, puCostFlagged = false, puCostBlocked = false;
    var puCalcSeq = 0, puCalcTimer = null, puCalcOk = false, puCalcMsg = '', puCalcFlag = '';
   

    // Cost Each is calculated ONLY by the server (action purchasecalc). The browser shows the text it receives.
   

    // Price Each default of a livestock item: read from the backend lookup (PLIVE), never from the screen table
    function puPriceOf(id) {
      var a = PLIVE[String(id)];
      return a ? a.priceeach : '0';
    }
    function puPriceOf_old(id) {
      var v = '0';
      table.rows().every(function () {
        var d = this.data();
        if (Number(d.livestockid) === Number(id)) { v = Number(d.priceeach).toFixed(2); }
      });
      return v;
    }

    var PU_FIELDS = {
      supplierid:        ['#puSupplier',     '#puSupplierFb'],
      purchasedate:      ['#puDate',         '#puDateFb'],
      reference:         ['#puRef',          '#puRefFb'],
      livestockid:       ['#puLivestock',    '#puLivestockFb'],
      quantity:          ['#puQty',          '#puQtyFb'],
      purchasecost:      ['#puPurchaseCost', '#puPurchaseCostFb'],
      priceeach:      ['#pupriceeach', '#pupriceeachFb'],
      paidamount:        ['#puPaid',         '#puPaidFb'],
      paidfromaccountid: ['#puAccount',      '#puAccountFb'],
      note:              ['#puNote',         '#puNoteFb']
    };
    var PU_FIELDS_OLD = {
      supplierid:        ['#puSupplier',  '#puSupplierFb'],
      purchasedate:      ['#puDate',      '#puDateFb'],
      reference:         ['#puRef',       '#puRefFb'],
      livestockid:       ['#puLivestock', '#puLivestockFb'],
      quantity:          ['#puQty',       '#puQtyFb'],
      unitprice:         ['#puPrice',     '#puPriceFb'],
      paidamount:        ['#puPaid',      '#puPaidFb'],
      paidfromaccountid: ['#puAccount',   '#puAccountFb'],
      note:              ['#puNote',      '#puNoteFb']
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
    function puSaveState() {
      $('#btnSavePurchase').prop('disabled', puSaving || !puCalcOk || puBalanceBlocked);
    }

    function puCalcRequest() {
      var seq = ++puCalcSeq;
      $.ajax({
        url: URL_SELF, type: 'POST', dataType: 'json',
        data: { action: 'purchasecalc', csrf_token: CSRF, quantity: $.trim($('#puQty').val()), purchasecost: $.trim($('#puPurchaseCost').val()), paidamount: $.trim($('#puPaid').val()) || '0' }
      }).done(function (res) {
        if (seq !== puCalcSeq) { return; }
        if (puCalcFlag) { puResetField(puCalcFlag); puCalcFlag = ''; }
        if (res.success) {
          puCalcOk = true; puCalcMsg = '';
          $('#puCostEach').val(moneyS(res.data.costeach));
          $('#puFootTotal').text(moneyS(res.data.purchasecost));
          $('#puFootPaid').text(moneyS(res.data.paid));
          $('#puFootBalance').text(moneyS(res.data.balance));
        } else {
          puCalcOk = false; puCalcMsg = res.message || '';
          $('#puCostEach').val('');
          if (res.field && PU_FIELDS[res.field]) {
            $(PU_FIELDS[res.field][0]).addClass('is-invalid');
            $(PU_FIELDS[res.field][1]).text(res.message);
            puCalcFlag = res.field;
          }
        }
        puSaveState();
      }).fail(function () {
        if (seq !== puCalcSeq) { return; }
        puCalcOk = false; puCalcMsg = 'Cost each could not be calculated. Please try again.';
        puSaveState();
      });
    }

    function puRecalc() {
      var qty     = $.trim($('#puQty').val());
      var cost    = $.trim($('#puPurchaseCost').val());
      var paidRaw = $.trim($('#puPaid').val()) || '0';
      var qOk     = RE_QTY.test(qty) && /[1-9]/.test(qty);
      var a       = PLIVE[String($('#puLivestock').val() || '')];

      $('#puLivestockHelp').text(a ? 'On hand: ' + fmtInt(a.currentstock) + ' animals' : '');
      $('#puQtyHelp').text(a && qOk ? 'Stock after purchase: ' + fmtInt(a.currentstock + Number(qty)) + ' animals' : '');
      var avail = puAvailableMinor();
      $('#puAccountHelp').text(avail === null ? '' : 'Available balance: ' + minorMoney(avail));
      var paidTyped = RE_PAID.test(paidRaw) && /[1-9]/.test(paidRaw);
      $('#puAccountReq').prop('hidden', !paidTyped);
      $('#puAccount').attr('aria-required', paidTyped ? 'true' : 'false');

      var msg = RE_PAID.test(paidRaw) ? puBalanceMessage(toMinor(paidRaw, 2)) : '';
      puBalanceBlocked = msg !== '';
      if (msg) {
        $('#puPaid').addClass('is-invalid');
        $('#puPaidFb').text(msg);
      } else if (puBalanceFlagged) {
        $('#puPaid').removeClass('is-invalid');
        $('#puPaidFb').text(PU_DEFAULTS.paidamount);
      }
      puBalanceFlagged = puBalanceBlocked;

      // Cost Each, Purchase Cost and Balance due: only the server calculates them
      puCalcOk = false;
      $('#puCostEach').val('');
      clearTimeout(puCalcTimer);
      puCalcSeq++;
      if (qty === '' || cost === '') {
        $('#puFootTotal, #puFootPaid, #puFootBalance').text('-');
        puSaveState();
        return;
      }
      puSaveState();
      puCalcTimer = setTimeout(puCalcRequest, 250);
    }

    function puRecalc_old1() {
      var qty   = $.trim($('#puQty').val());
      var cost  = $.trim($('#puPurchaseCost').val());
      var qOk   = RE_QTY.test(qty) && /[1-9]/.test(qty);
      var cOk   = RE_PAID.test(cost);
      var costM = cOk ? toMinor(cost, 2) : 0n;
      var each  = (qOk && cOk) ? costEachMinor(costM, BigInt(qty)) : null;
      puCostBlocked = each !== null && each > MAX_PRICE_MINOR;
      $('#puCostEach').val(each === null || puCostBlocked ? '' : minorMoney(each));

      var paidRaw = $.trim($('#puPaid').val()) || '0';
      var paid    = RE_PAID.test(paidRaw) ? toMinor(paidRaw, 2) : 0n;
      var bal     = costM - paid;

      $('#puFootTotal').text(minorMoney(costM));
      $('#puFootPaid').text(minorMoney(paid));
      $('#puFootBalance').text(minorMoney(bal < 0n ? 0n : bal));
      $('#puAccountReq').prop('hidden', paid <= 0n);
      $('#puAccount').attr('aria-required', paid > 0n ? 'true' : 'false');

      var a = PLIVE[String($('#puLivestock').val() || '')];
      $('#puLivestockHelp').text(a ? 'On hand: ' + fmtInt(a.currentstock) + ' animals' : '');
      $('#puQtyHelp').text(a && qOk ? 'Stock after purchase: ' + fmtInt(a.currentstock + Number(qty)) + ' animals' : '');

      var avail = puAvailableMinor();
      $('#puAccountHelp').text(avail === null ? '' : 'Available balance: ' + minorMoney(avail));

      if (puCostBlocked) {
        puCostFlagged = true;
        $('#puPurchaseCost').addClass('is-invalid');
        $('#puPurchaseCostFb').text('Cost each is too large (maximum 9,999,999.99). Check the purchase cost and the quantity.');
      } else if (puCostFlagged) {
        puCostFlagged = false;
        $('#puPurchaseCost').removeClass('is-invalid');
        $('#puPurchaseCostFb').text(PU_DEFAULTS.purchasecost);
      }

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
      // Save stays disabled while Cost Each cannot be computed
      $('#btnSavePurchase').prop('disabled', puBalanceBlocked || puCostBlocked || each === null || puSaving);
    }

    function puRecalc_OLD() {
      var qty   = $.trim($('#puQty').val());
      var price = $.trim($('#puPrice').val());
      var qOk   = RE_QTY.test(qty) && /[1-9]/.test(qty);
      var pOk   = RE_PRICE.test(price);
      var total = (qOk && pOk) ? BigInt(qty) * toMinor(price, 2) : 0n;

      var paidRaw = $.trim($('#puPaid').val()) || '0';
      var paid    = RE_PAID.test(paidRaw) ? toMinor(paidRaw, 2) : 0n;
      var bal     = total - paid;

      $('#puTotal').val(minorMoney(total));
      $('#puFootTotal').text(minorMoney(total));
      $('#puFootPaid').text(minorMoney(paid));
      $('#puFootBalance').text(minorMoney(bal < 0n ? 0n : bal));
      $('#puAccountReq').prop('hidden', paid <= 0n);
      $('#puAccount').attr('aria-required', paid > 0n ? 'true' : 'false');

      var a = PLIVE[String($('#puLivestock').val() || '')];
      $('#puLivestockHelp').text(a ? 'On hand: ' + fmtInt(a.currentstock) + ' animals' : '');
      $('#puQtyHelp').text(a && qOk ? 'Stock after purchase: ' + fmtInt(a.currentstock + Number(qty)) + ' animals' : '');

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
    $('#puLivestock').on('change', function () {
      puResetField('livestockid'); puResetField('quantity');
      if (!puPriceTouched && !puEditId) { $('#pupriceeach').val($(this).val() ? puPriceOf($(this).val()) : '0'); }
      puRecalc();
    });
    $('#puQty').on('input', function () { puResetField('quantity'); puRecalc(); });
    $('#puPurchaseCost').on('input', function () { puResetField('purchasecost'); puRecalc(); });
    $('#pupriceeach').on('input', function () { puPriceTouched = true; puResetField('priceeach'); });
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

      var l = '<option value="">Select livestock</option>';
      $.each(PL.livestock || [], function (i, r) { l += '<option value="' + Number(r.livestockid) + '">' + esc(r.name + ' (' + r.type + (r.stage ? ', ' + r.stage : '') + ')') + '</option>'; });
      $('#puLivestock').html(l);

      var a = '<option value="">Select account</option>';
      $.each(PL.accounts || [], function (i, r) { a += '<option value="' + Number(r.accountid) + '">' + esc(r.code + ' ' + r.accountname) + '</option>'; });
      $('#puAccount').html(a);

      indexPurchaseLookups();
    }

    function showPurchaseModal(livestockId) {
      $('#purchaseForm')[0].reset();
      puClearInvalid();
      puFillSelects();
      puSaving = false;
      $('#puDate').val(ymd(new Date()));
      $('#puPurchaseCost').val('0'); $('#pupriceeach').val('0'); puPriceTouched = false;
      $('#puPaid').val('0');
      if (livestockId && PLIVE[String(livestockId)]) { $('#puLivestock').val(String(livestockId)); $('#pupriceeach').val(puPriceOf(livestockId)); }
      puRecalc();
      $('#purchaseModal').modal('show');
    }

    // Reload the lookups (fresh account balances and stock) without touching the open form
    function puRefreshLookups() {
      return api({ action: 'purchaselookups' }).done(function (res) {
        if (res.success) { PL = res.data; indexPurchaseLookups(); puRecalc(); }
      });
    }

    function openPurchaseModal(livestockId) {
      if (puOpening) { return; }
      puOpening = true;
      api({ action: 'purchaselookups' }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        PL = res.data;
        showPurchaseModal(livestockId);
      }).always(function () { puOpening = false; });
    }

    $('#btnPurchase').on('click', function () { openPurchaseModal(0); });
    $('#livestockTable tbody').on('click', '.btn-sale', function () { openSaleModal(rowData(this).livestockid); });

    /* ---------- Client validation (the server repeats every rule) ---------- */
    function puValidate() {
      puClearInvalid();

      var sup = String($('#puSupplier').val() || '');
      if (!sup) { puMark('supplierid', null); return false; }

      var date = $.trim($('#puDate').val());
      if (!realDate(date)) { puMark('purchasedate', null); return false; }

      var lid = String($('#puLivestock').val() || '');
      if (!lid) { puMark('livestockid', null); return false; }

      var qty = $.trim($('#puQty').val());
      if (!(RE_QTY.test(qty) && /[1-9]/.test(qty))) { puMark('quantity', 'Quantity must be a whole number greater than 0.'); return false; }
      var a = PLIVE[lid];
      if (a && a.currentstock + Number(qty) > CFG.maxStock) {
        puMark('quantity', 'Cannot purchase: ' + a.name + ' stock would exceed ' + fmtInt(CFG.maxStock) + '.');
        return false;
      }

      var cost = $.trim($('#puPurchaseCost').val());
      if (!RE_PAID.test(cost)) { puMark('purchasecost', null); return false; }
      var costM = toMinor(cost, 2);
      if (!puCalcOk) { puMark('purchasecost', puCalcMsg || 'Cost Each is still being calculated. Please wait.'); return false; } if (false) {
        puCostFlagged = true;
        puMark('purchasecost', 'Cost each is too large (maximum 9,999,999.99). Check the purchase cost and the quantity.');
        return false;
      }

      var priceEach = $.trim($('#pupriceeach').val());
      if (!RE_PRICE.test(priceEach)) { puMark('priceeach', null); return false; }

      var paidRaw = $.trim($('#puPaid').val()) || '0';
      if (!RE_PAID.test(paidRaw)) { puMark('paidamount', null); return false; }
      var paid = toMinor(paidRaw, 2);
      if (paid > costM) { puMark('paidamount', 'Paid amount cannot be more than the purchase total.'); return false; }
      if (sup === 'none' && paid !== costM) { puMark('paidamount', 'A purchase without a supplier must be paid in full.'); return false; }
      if (paid > 0n && !$('#puAccount').val()) { puMark('paidfromaccountid', null); return false; }
      var balMsg = puBalanceMessage(paid);
      if (balMsg) { puBalanceFlagged = true; puMark('paidamount', balMsg); return false; }
      return true;
    }

    function puValidate_OLD() {
      puClearInvalid();

      if (!$('#puSupplier').val()) { puMark('supplierid', null); return false; }

      var date = $.trim($('#puDate').val());
      var real = /^\d{4}-\d{2}-\d{2}$/.test(date) && ymd(new Date(date + 'T00:00:00')) === date;
      if (!real) { puMark('purchasedate', null); return false; }

      var lid = String($('#puLivestock').val() || '');
      if (!lid) { puMark('livestockid', null); return false; }

      var qty = $.trim($('#puQty').val());
      if (!(RE_QTY.test(qty) && /[1-9]/.test(qty))) { puMark('quantity', 'Quantity must be a whole number greater than 0.'); return false; }
      var a = PLIVE[lid];
      if (a && a.currentstock + Number(qty) > CFG.maxStock) {
        puMark('quantity', 'Cannot purchase: ' + a.name + ' stock would exceed ' + fmtInt(CFG.maxStock) + '.');
        return false;
      }

      var price = $.trim($('#puPrice').val());
      if (!RE_PRICE.test(price)) { puMark('priceeach', null); return false; }

      var total = BigInt(qty) * toMinor(price, 2);
      if (total > MAX_TOTAL) { puMark('quantity', 'The purchase total is too large.'); return false; }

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
        livestockid: $('#puLivestock').val(),
        quantity: $.trim($('#puQty').val()),
        purchasecost: $.trim($('#puPurchaseCost').val()),
        priceeach: $.trim($('#pupriceeach').val()),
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

<!-- ===================== Quick add helpers + Livestock Add / Edit (Type and Status selects) ===================== -->
<script nonce="<?= $n ?>">
    /* ---------- Quick add helpers: inline panels shared by the Livestock, Purchase, Sale and Quotation modals ---------- */
    function escAttr(s) { return esc(s).replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }
    function byName(a, b) {
      var x = String(a.name).toLowerCase(), y = String(b.name).toLowerCase();
      return x < y ? -1 : (x > y ? 1 : 0);
    }

    function qpClear(panelSel) {
      var $p = $(panelSel);
      $p.find('.is-invalid').removeClass('is-invalid');
      $p.find('.invalid-feedback').each(function () {
        var d = $(this).attr('data-default');
        if (d) { $(this).text(d); }
      });
    }
    function qpMark(f, message) {
      $(f.fb).text(message);
      $(f.sel).addClass('is-invalid').trigger('focus');
    }
    function qpReset(c) {
      qpClear(c.panel);
      $.each(c.fields, function (i, f) { $(f.sel).val(f.def !== undefined ? f.def : ''); });
    }
    function qpOpen(c) {
      if (c.prepare) { c.prepare(); }
      qpReset(c);
      $(c.ok).text('');
      $(c.panel).prop('hidden', false);
      $(c.btn).attr('aria-expanded', 'true');
      $(c.focus).trigger('focus');
    }
    function qpClose(c) {
      $(c.panel).prop('hidden', true).find('.quick-panel').prop('hidden', true);
      $(c.panel).find('.btn-quick-add').attr('aria-expanded', 'false');
      $(c.btn).attr('aria-expanded', 'false').trigger('focus');
    }
    // Hide every panel of a modal when it opens (called on show.bs.modal)
    function qpResetModal(modalSel) {
      var $m = $(modalSel);
      $m.find('.quick-panel').prop('hidden', true);
      $m.find('.btn-quick-add').attr('aria-expanded', 'false');
      $m.find('.quick-panel input').val('');
      $m.find('.quick-panel .is-invalid').removeClass('is-invalid');
      $m.find('.quick-panel .invalid-feedback').each(function () {
        var d = $(this).attr('data-default');
        if (d) { $(this).text(d); }
      });
      $m.find('.quick-ok').text('');
    }

    function qpSave(c) {
      if (c.busy) { return; }
      qpClear(c.panel);
      var data = { action: c.action }, bad = false;
      $.each(c.fields, function (i, f) {
        var raw = $(f.sel).val();
        var v = $.trim(raw == null ? '' : String(raw));
        var msg = '';
        if (f.req && v === '') { msg = f.req; }
        else if (f.max && v.length > f.max) { msg = f.maxMsg; }
        else if (f.reserved && v.toLowerCase() === String(f.reserved).toLowerCase()) { msg = 'The name "' + f.reserved + '" is reserved. Choose another name.'; }
        else if (f.money && !validMoney(v)) { msg = f.moneyMsg; }
        if (msg) { qpMark(f, msg); bad = true; return false; }
        data[f.key] = v;
      });
      if (bad) { return; }
      c.busy = true;
      $(c.save).prop('disabled', true);
      api(data).done(function (res) {
        if (res.success) { c.done(res.row, res); return; }
        var hit = null;
        $.each(c.fields, function (i, f) { if (f.key === res.field) { hit = f; } });
        if (hit) { qpMark(hit, res.message); }
        toastr.error(res.message);
      }).always(function () {
        c.busy = false;
        $(c.save).prop('disabled', false);
      });
    }

    // c.lookups = true: the saved types and statuses are loaded before the panel opens
    function quickWire(c) {
      $(c.btn).on('click', function () {
        if (!$(c.panel).prop('hidden')) { qpClose(c); return; }
        if (c.lookups) { lslLoad().done(function () { qpOpen(c); }); } else { qpOpen(c); }
      });
      $(c.cancel).on('click', function () { qpClose(c); });
      $(c.save).on('click', function () { qpSave(c); });
    }

    // Enter inside a panel saves the panel (it never submits the form behind it)
    $(document).on('keydown', '.quick-panel input', function (e) {
      if (e.key !== 'Enter') { return; }
      e.preventDefault();
      $(this).closest('.quick-panel').children('.quick-actions').find('.btn-quick-save').trigger('click');
    });
    // Escape closes the innermost open panel first, then (next press) the modal
    document.addEventListener('keydown', function (e) {
      if (e.key !== 'Escape') { return; }
      var $open = $('.modal.show .quick-panel').filter(function () { return !this.hidden; });
      if (!$open.length) { return; }
      e.stopPropagation();
      e.preventDefault();
      $('[aria-controls="' + $open.last().attr('id') + '"]').first().trigger('click');
    }, true);

    /* ---------- Saved types and statuses (shared cache) ---------- */
    var LSL = { types: [], stages: [], loaded: false };

    function lslLoad(force) {
      if (LSL.loaded && !force) { return $.Deferred().resolve().promise(); }
      return api({ action: 'livestocklookups' }).done(function (res) {
        if (res.success) { LSL.types = res.data.types; LSL.stages = res.data.stages; if (res.data.jaccounts) { jaTake(res.data); } LSL.loaded = true; }
        else { toastr.error(res.message); }
      });
    }

    // Rebuild a select from a lookup list and select "wanted" (a legacy value missing from the list is added so nothing is lost)
    function lslFill(sel, list, placeholder, wanted) {
      var h = '<option value="">' + esc(placeholder) + '</option>', found = '';
      $.each(list, function (i, r) {
        h += '<option value="' + escAttr(r.name) + '">' + esc(r.name) + '</option>';
        if (wanted && String(r.name).toLowerCase() === String(wanted).toLowerCase()) { found = r.name; }
      });
      if (wanted && found === '') {
        h += '<option value="' + escAttr(wanted) + '">' + esc(wanted) + '</option>';
        found = wanted;
      }
      $(sel).html(h);
      $(sel).val(found);
    }

    /* ---------- Livestock Add / Edit modal (replaces the old opener and the old submit handler) ---------- */
    var lvOpening = false;
    var LV_NAME_REQ = 'Name is required.', LV_TYPE_REQ = 'Type is required.', LV_STAGE_REQ = 'Stage is required.';
    var LV_STOCK_MSG = $('#lStockFb').text(), LV_COST_MSG = $('#lCostEachFb').text(), LV_PRICE_MSG = $('#lpriceeachFb').text();

    function clearInvalid() {
      $('#lName, #lType, #lStock, #lCostEach, #lpriceeach, #lStage').removeClass('is-invalid');
      $('#lNameFb').text(LV_NAME_REQ);
      $('#lTypeFb').text(LV_TYPE_REQ);
      $('#lStockFb').text(LV_STOCK_MSG);
      $('#lCostEachFb').text(LV_COST_MSG);
      $('#lpriceeachFb').text(LV_PRICE_MSG);
      $('#lStageFb').text(LV_STAGE_REQ);
    }

    function openLivestockModal(d) {
      if (lvOpening) { return; }
      lvOpening = true;
      lslLoad(true).done(function () {
        $('#livestockForm')[0].reset();
        clearInvalid();
        qpResetModal('#livestockModal');
        $('#lId').val(d ? d.livestockid : 0);
        $('#lName').val(d ? d.name : '');
        lslFill('#lType', LSL.types, 'Select type', d ? d.type : '');
        lslFill('#lStage', LSL.stages, 'Select stage', d ? d.stage : '');
        $('#lStock').val(d ? d.currentstock : 0);
        $('#lCostEach').val(d ? d.costeach : '0.00');
        $('#lPriceEach').val(d ? d.priceeach : '0.00');
        $('#livestockModalTitle').text(d ? 'Edit Livestock' : 'Add Livestock');
        $('#livestockModal').modal('show');
      }).always(function () { lvOpening = false; });
    }

    $('#lType, #lStage').on('change', function () { $(this).removeClass('is-invalid'); });

    $('#livestockForm').off('submit').on('submit', function (e) {
      e.preventDefault();
      clearInvalid();

      var name   = $.trim($('#lName').val());
      var type   = $.trim($('#lType').val() || '');
      var stock  = $.trim($('#lStock').val());
      var cost   = $.trim($('#lCostEach').val());
      var price  = $.trim($('#lpriceeach').val());
      var stage = $.trim($('#lStage').val() || '');
      if (name === '') { $('#lName').addClass('is-invalid').trigger('focus'); return; }
      if (type === '') { $('#lType').addClass('is-invalid').trigger('focus'); return; }
      if (!/^\d+$/.test(stock) || Number(stock) > CFG.maxStock) { $('#lStock').addClass('is-invalid').trigger('focus'); return; }
      if (!validMoney(cost)) { $('#lCostEach').addClass('is-invalid').trigger('focus'); return; }
      if (!validMoney(price)) { $('#lpriceeach').addClass('is-invalid').trigger('focus'); return; }
      if (stage === '') { $('#lStage').addClass('is-invalid').trigger('focus'); return; }

      var $btn = $('#btnSaveLivestock').prop('disabled', true);
      api({
        action: 'save',
        livestockid: $('#lId').val(),
        name: name,
        type: type,
        currentstock: stock,
        costeach: cost,
        priceeach: price,
        stage: stage
      }).done(function (res) {
        if (res.success) {
          toastr.success(res.message);
          $('#livestockModal').modal('hide');
          table.ajax.reload(null, false);
          return;
        }
        var map = { name: ['#lName', '#lNameFb'], type: ['#lType', '#lTypeFb'], currentstock: ['#lStock', '#lStockFb'],
                    costeach: ['#lCostEach', '#lCostEachFb'], priceeach: ['#lpriceeach', '#lpriceeachFb'], stage: ['#lStage', '#lStageFb'] };
        if (map[res.field]) {
          $(map[res.field][1]).text(res.message);
          $(map[res.field][0]).addClass('is-invalid').trigger('focus');
        }
        toastr.error(res.message);
      }).always(function () { $btn.prop('disabled', false); });
    });

    /* ---------- Quick type and quick status inside the Livestock modal ---------- */
    var QTY = {
      btn: '#btnQtyAdd', panel: '#qtyPanel', save: '#btnQtySave', cancel: '#btnQtyCancel', ok: '#qtyOk', focus: '#qtyName', action: 'typesave',
      fields: [{ key: 'name', sel: '#qtyName', fb: '#qtyNameFb', req: 'Type name is required.', max: 100, maxMsg: 'Type name is too long (maximum 100 characters).' }],
      done: function (row, res) {
        LSL.types.push(row);
        LSL.types.sort(byName);
        lslFill('#lType', LSL.types, 'Select type', row.name);
        $('#lType').removeClass('is-invalid');
        $('#lTypeFb').text(LV_TYPE_REQ);
        $('#qtyOk').text('Type "' + row.name + '" added and selected.');
        toastr.success(res.message);
        qpClose(QTY);
        table.ajax.reload(null, false);
      }
    };
    quickWire(QTY);

    var Qsg = {
      btn: '#btnQsgAdd', panel: '#QsgPanel', save: '#btnQsgSave', cancel: '#btnQsgCancel', ok: '#QsgOk', focus: '#QsgName', action: 'stagesave',
      fields: [{ key: 'name', sel: '#QsgName', fb: '#QsgNameFb', req: 'Stage name is required.', max: 50, maxMsg: 'Stage name is too long (maximum 50 characters).' }],
      done: function (row, res) {
        LSL.stages.push(row);
        LSL.stages.sort(byName);
        lslFill('#lStage', LSL.stages, 'Select stage', row.name);
        $('#lStage').removeClass('is-invalid');
        $('#lStageFb').text(LV_STAGE_REQ);
        $('#QsgOk').text('Stage "' + row.name + '" added and selected.');
        toastr.success(res.message);
        qpClose(Qsg);
        table.ajax.reload(null, false);
      }
    };
    quickWire(Qsg);
</script>

<!-- ===================== Opening stock accounts: Add / Edit Livestock (overrides the old opener and submit) ===================== -->
<script nonce="<?= $n ?>">
    var lvEditing = false, lvHadOpening = false, lvOpenQty = 0, lvOpenCost = '0.00';
    $('#lOpeningInfo').after('<div class="form-group"><label for="lOpeningDate">Opening Date <span class="req" id="lOpenDateReq">*</span></label>' +
      '<input type="date" class="form-control" id="lOpeningDate" aria-describedby="lOpeningDateFb">' +
      '<div class="invalid-feedback" id="lOpeningDateFb">Opening date must be a valid date.</div></div>');

    // Opening value = stock x cost each, exact (BigInt minor units)
    function lvOpeningValue() {
      if (lvEditing && lvHadOpening) { return BigInt(lvOpenQty) * toMinor(lvOpenCost, 2); }
      return lvOpeningValue_base();
    }
    function lvOpeningValue_base() {
      var stock = $.trim($('#lStock').val()), cost = $.trim($('#lCostEach').val());
      if (!/^\d+$/.test(stock) || !validMoney(cost)) { return 0n; }
      return BigInt(stock) * toMinor(cost, 2);
    }

    function lvOpeningRefresh() {
      var v = lvOpeningValue(), none = lvEditing && !lvHadOpening;
      $('#lOpeningWrap').prop('hidden', none);
      $('#lInvReq, #lEqReq, #lOpenDateReq').prop('hidden', false);
      $('#lOpeningInfo').text(none ? '' : (lvEditing
        ? ''
        : (v > 0n ? 'Opening value (cost each x current stock): ' + minorMoney(v) + '. Posted as Debit Inventory and Credit Opening Balance / Revenue on the opening date.' : '')));
    }
    function lvOpeningRefresh_old() {
      var v = lvOpeningValue(), show = v > 0n;
      var optional = lvEditing && !lvHadOpening;   // item without an opening entry: accounts are optional
      $('#lOpeningWrap').prop('hidden', false);
      $('#lInvReq, #lEqReq').prop('hidden', optional);
      $('#lOpeningInfo').text(show
        ? 'Opening value (cost each x current stock): ' + minorMoney(v) + (optional
            ? '. Optional for this item: leave both accounts empty to post nothing.'
            : '. Posted as Debit Inventory and Credit Opening Balance / Equity.')
        : '');
    }

    function clearInvalid() {
      $('#lName, #lType, #lStock, #lCostEach, #lpriceeach, #lStage, #lInvAccount, #lEquityAccount, #lOpeningDate').removeClass('is-invalid');
      $('#lNameFb').text(LV_NAME_REQ);
      $('#lTypeFb').text(LV_TYPE_REQ);
      $('#lStockFb').text(LV_STOCK_MSG);
      $('#lCostEachFb').text(LV_COST_MSG);
      $('#lpriceeachFb').text(LV_PRICE_MSG);
      $('#lStageFb').text(LV_STAGE_REQ);
      $('#lInvAccountFb').text($('#lInvAccountFb').attr('data-default'));
      $('#lEquityAccountFb').text($('#lEquityAccountFb').attr('data-default'));
    }

    function openLivestockModal(d) {
      if (lvOpening) { return; }
      lvOpening = true;
      lslLoad(true).done(function () {
        var op = d ? api({ action: 'openingget', livestockid: d.livestockid })
                   : $.Deferred().resolve({ success: true, data: { has: false, inv: 0, eq: 0 } }).promise();
        op.done(function (res) {
          if (!res.success) { return; }
          $('#livestockForm')[0].reset();
          clearInvalid();
          qpResetModal('#livestockModal');
          lvEditing = !!d;
          lvHadOpening = !!res.data.has;
          lvOpenQty = Number(res.data.qty || 0);
          lvOpenCost = String(res.data.cost || '0.00');
          $('#lOpeningDate').val(res.data.date || ymd(new Date()));
          $('#lId').val(d ? d.livestockid : 0);
          $('#lName').val(d ? d.name : '');
          lslFill('#lType', LSL.types, 'Select type', d ? d.type : '');
          lslFill('#lStage', LSL.stages, 'Select stage', d ? d.stage : '');
          $('#lStock').val(d ? d.currentstock : 0);
          $('#lCostEach').val(d ? d.costeach : '0.00');
          $('#lpriceeach').val(d ? d.priceeach : '0.00');   // fixed: the old code wrote to #lPriceEach (wrong case), so Edit showed 0.00
          jaFill('#lInvAccount', 'inventory', 'Select account', res.data.inv, d ? 0 : JA.defaults.inventory);
          jaFill('#lEquityAccount', 'equity', 'Select account', res.data.eq, d ? 0 : (JA.defaults.equity));
var lvRevOpt = $('#lEquityAccount option').filter(function () { return /^4100\b/.test($(this).text()); }).first().val();
          lvOpeningRefresh();
          $('#livestockModalTitle').text(d ? 'Edit Livestock' : 'Add Livestock');
          $('#livestockModal').modal('show');
        }).always(function () { lvOpening = false; });
      }).fail(function () { lvOpening = false; });
    }

    $('#lType, #lStage, #lInvAccount, #lEquityAccount').on('change', function () { $(this).removeClass('is-invalid'); });
    $('#lStock, #lCostEach').on('input', lvOpeningRefresh);

    $('#livestockForm').off('submit').on('submit', function (e) {
      e.preventDefault();
      clearInvalid();

      var name  = $.trim($('#lName').val());
      var type  = $.trim($('#lType').val() || '');
      var stock = $.trim($('#lStock').val());
      var cost  = $.trim($('#lCostEach').val());
      var price = $.trim($('#lpriceeach').val());
      var stage = $.trim($('#lStage').val() || '');
      if (name === '') { $('#lName').addClass('is-invalid').trigger('focus'); return; }
      if (type === '') { $('#lType').addClass('is-invalid').trigger('focus'); return; }
      if (!/^\d+$/.test(stock) || Number(stock) > CFG.maxStock) { $('#lStock').addClass('is-invalid').trigger('focus'); return; }
      if (!validMoney(cost)) { $('#lCostEach').addClass('is-invalid').trigger('focus'); return; }
      if (!validMoney(price)) { $('#lpriceeach').addClass('is-invalid').trigger('focus'); return; }
      if (stage === '') { $('#lStage').addClass('is-invalid').trigger('focus'); return; }

      // Opening accounts: required when stock x cost > 0 (optional when editing an item that has no opening entry)
      var inv = '', eq = '';
      if (lvOpeningValue() > 0n) {
        inv = $('#lInvAccount').val() || '';
        eq  = $('#lEquityAccount').val() || '';
        var need = !(lvEditing && !lvHadOpening) || inv !== '' || eq !== '';
        if (need && inv === '') { $('#lInvAccount').addClass('is-invalid').trigger('focus'); return; }
        if (need && eq === '')  { $('#lEquityAccount').addClass('is-invalid').trigger('focus'); return; }
        if (need && !realDate($.trim($('#lOpeningDate').val()))) { $('#lOpeningDate').addClass('is-invalid').trigger('focus'); return; }
      }

      var $btn = $('#btnSaveLivestock').prop('disabled', true);
      api({
        action: 'save',
        livestockid: $('#lId').val(),
        name: name,
        type: type,
        currentstock: stock,
        costeach: cost,
        priceeach: price,
        stage: stage,
        inventoryaccountid: inv || 0,
        openingdate: $.trim($('#lOpeningDate').val()),
        equityaccountid: eq || 0
      }).done(function (res) {
        if (res.success) {
          toastr.success(res.message);
          $('#livestockModal').modal('hide');
          table.ajax.reload(null, false);
          return;
        }
        var map = { name: ['#lName', '#lNameFb'], type: ['#lType', '#lTypeFb'], currentstock: ['#lStock', '#lStockFb'],
                    costeach: ['#lCostEach', '#lCostEachFb'], priceeach: ['#lpriceeach', '#lpriceeachFb'], stage: ['#lStage', '#lStageFb'],
                    inventoryaccountid: ['#lInvAccount', '#lInvAccountFb'], equityaccountid: ['#lEquityAccount', '#lEquityAccountFb'],
                    openingdate: ['#lOpeningDate', '#lOpeningDateFb'] };
        if (map[res.field]) {
          $(map[res.field][1]).text(res.message);
          $(map[res.field][0]).addClass('is-invalid').trigger('focus');
        }
        toastr.error(res.message);
      }).always(function () { $btn.prop('disabled', false); });
    });
</script>

<!-- ===================== Add Livestock = new item only: live name search ===================== -->
<script nonce="<?= $n ?>">
    $('#lName').after('<div class="line-warn" id="lNameExists" role="status" aria-live="polite" hidden></div>' +
                      '<div class="lv-suggest" id="lNameSuggest" role="region" aria-label="Existing livestock with this name" aria-live="polite" hidden></div>');

    // Search the rows already loaded in the livestock table (case-insensitive, exact name)
    function lvFindName(name) {
      var n = String(name).toLowerCase(), hit = null;
      table.rows().every(function () {
        var d = this.data();
        if (String(d.name).toLowerCase() === n) { hit = d; }
      });
      return hit;
    }

    // Add mode only (id = 0): warn and block Submit when the name exists
    function lvFindCombo(name, type, stage) {
      var n = String(name).toLowerCase(), t = String(type).toLowerCase(), s = String(stage).toLowerCase(), hit = null;
      table.rows().every(function () {
        var d = this.data();
        if (String(d.name).toLowerCase() === n && String(d.type).toLowerCase() === t && String(d.stage).toLowerCase() === s) { hit = d; }
      });
      return hit;
    }

    // Add mode: a known name is only a hint. Only the same name + type + stage blocks Submit.
    function lvNameCheck() {
      var $w = $('#lNameExists'), name = $.trim($('#lName').val()), adding = Number($('#lId').val()) === 0;
      var type = $('#lType').val() || '', stage = $('#lStage').val() || '';
      var same = (adding && name !== '' && type !== '' && stage !== '') ? lvFindCombo(name, type, stage) : null;
      var any  = (adding && name !== '') ? lvFindName(name) : null;
      if (same) {
        $w.text('"' + same.name + '" with type ' + same.type + ' and stage ' + same.stage + ' already exists. Choose a different Type or Stage, or use Edit on that row.').prop('hidden', false);
      } else if (any) {
        $w.text('').prop('hidden', true);
      } else {
        $w.text('').prop('hidden', true);
      }
      $('#btnSaveLivestock').prop('disabled', !!same);
      return !!same;
    }

    function lvNameCheck_old() {
      var $w = $('#lNameExists'), name = $.trim($('#lName').val()), adding = Number($('#lId').val()) === 0;
      var hit = (adding && name !== '') ? lvFindName(name) : null;
      if (hit) {
        $w.text('"' + hit.name + '" already exists (type ' + hit.type + ', stage ' + hit.stage + ', stock ' + Number(hit.currentstock).toLocaleString('en-US') +
                '). Add Livestock only creates new items. Close this window and use Edit on that row, or Purchase Livestock.').prop('hidden', false);
      } else {
        $w.text('').prop('hidden', true);
      }
      $('#btnSaveLivestock').prop('disabled', !!hit);
      return !!hit;
    }

    /* Name search: existing names appear while typing (you can still type a new name) */
    $('#lName').removeAttr('list');
    function lvFillNames() {
      var seen = {}, h = '';
      table.rows().every(function () {
        var n = String(this.data().name), k = n.toLowerCase();
        if (!seen[k]) { seen[k] = 1; h += '<option value="' + escAttr(n) + '">'; }
      });
      $('#lNameList').html(h);
    }
    $('#livestockModal').on('show.bs.modal', lvFillNames);
    $('#lName').on('input', lvNameCheck);

    /* Existing livestock whose name CONTAINS the typed text (Add mode only), read from the rows already loaded in the table */
    var LV_SUGGEST_MAX = 8;
    function lvSuggest() {
      var $box = $('#lNameSuggest'), q = $.trim($('#lName').val()).toLowerCase(), adding = Number($('#lId').val()) === 0, hits = [];
      if (adding && q !== '') {
        table.rows().every(function () {
          var d = this.data();
          if (String(d.name).toLowerCase().indexOf(q) !== -1) { hits.push(d); }
        });
      }
      if (!hits.length) { $box.empty().prop('hidden', true); return; }
      hits.sort(function (a, b) {
        var x = String(a.name).toLowerCase(), y = String(b.name).toLowerCase();
        var ex = x === q ? 0 : 1, ey = y === q ? 0 : 1;        // exact name first
        return ex !== ey ? ex - ey : (x < y ? -1 : (x > y ? 1 : 0));
      });
      var total = hits.length, h = '';
      $.each(hits.slice(0, LV_SUGGEST_MAX), function (i, d) {
        h += '<button type="button" class="lv-sug-item" data-id="' + Number(d.livestockid) + '" aria-label="Edit ' + escAttr(d.name) + ', type ' + escAttr(d.type) + ', stage ' + escAttr(d.stage) + '">' +
             '<span class="lv-sug-name">' + esc(d.name) + '</span>' +
             '<span class="lv-sug-meta">Type: ' + esc(d.type) + ' | Stage: ' + esc(d.stage) + ' | Stock: ' + fmtInt(d.currentstock) + '</span>' +
             '</button>';
      });
      if (total > LV_SUGGEST_MAX) { h += '<div class="lv-sug-more">' + fmtInt(total - LV_SUGGEST_MAX) + ' more. Type more letters to narrow the list.</div>'; }
      $box.html(h).prop('hidden', false);
    }
    $('#lName').on('input', lvSuggest);

    /* Click an existing item: close Add, then open Edit for that item */
    /* Select an existing item IN PLACE: the modal stays open, no reload of the form */
    function lvSelectInPlace(row) {
      clearInvalid();
      $('#lId').val(row.livestockid);
      $('#lName').val(row.name);
      lslFill('#lType', LSL.types, 'Select type', row.type);
      lslFill('#lStage', LSL.stages, 'Select stage', row.stage);
      $('#lStock').val(row.currentstock);
      $('#lCostEach').val(row.costeach);
      $('#lpriceeach').val(row.priceeach);
      $('#livestockModalTitle').text('Edit Livestock');
      lvEditing = true; lvHadOpening = false; lvOpenQty = 0; lvOpenCost = '0.00';
      $('#lNameSuggest').empty().prop('hidden', true);
      lvNameCheck();
      lvOpeningRefresh();
      /* silent background read of the opening date and accounts (no message, no refresh) */
      $.ajax({ url: URL_SELF, type: 'POST', dataType: 'json', data: { action: 'openingget', csrf_token: CSRF, livestockid: row.livestockid } })
        .done(function (res) {
          if (!res || !res.success || Number($('#lId').val()) !== Number(row.livestockid)) { return; }
          lvHadOpening = !!res.data.has;
          lvOpenQty = Number(res.data.qty || 0);
          lvOpenCost = String(res.data.cost || '0.00');
          $('#lOpeningDate').val(res.data.date || ymd(new Date()));
          jaFill('#lInvAccount', 'inventory', 'Select account', res.data.inv, 0);
          jaFill('#lEquityAccount', 'equity', 'Select account', res.data.eq, 0);
          lvOpeningRefresh();
        });
      $('#lName').trigger('focus');
    }

    $('#lNameSuggest').on('click', '.lv-sug-item', function () {
      var id = Number($(this).attr('data-id')), row = null;
      table.rows().every(function () { if (Number(this.data().livestockid) === id) { row = this.data(); } });
      if (!row) { return; }
      lvSelectInPlace(row);
    });
    $('#lType, #lStage').on('change', lvNameCheck);
    $('#livestockModal').on('shown.bs.modal', lvNameCheck);
    $('#livestockModal').on('shown.bs.modal', lvSuggest);
</script>

<!-- ===================== Manage types and statuses: list, rename, delete (inline panels) ===================== -->
<script nonce="<?= $n ?>">
    var MG = {
      ty: { key: 'types', idKey: 'livestocktypeid', noun: 'type', label: 'Type', max: 100, pre: 'mty',
            sel: '#lType', ph: 'Select type', list: '#mtyList', panel: '#mtyPanel', btn: '#btnMtyOpen', close: '#btnMtyClose', ok: '#mtyOk',
            plus: '#btnQtyAdd', upd: 'typeupdate', del: 'typedelete', edit: 0, confirm: 0, busy: false },
      sg: { key: 'stages', idKey: 'livestockstageid', noun: 'stage', label: 'Stage', max: 50, pre: 'msg',
            sel: '#lStage', ph: 'Select stage', list: '#MsgList', panel: '#MsgPanel', btn: '#btnMsgOpen', close: '#btnMsgClose', ok: '#MsgOk',
            plus: '#btnQsgAdd', upd: 'stageupdate', del: 'stagedelete', edit: 0, confirm: 0, busy: false }
    };

    function mgItems(c) { return LSL[c.key] || []; }
    function mgFind(c, id) {
      var f = null;
      $.each(mgItems(c), function (i, r) { if (Number(r[c.idKey]) === id) { f = r; } });
      return f;
    }
    function mgRowSel(c, id) { return c.list + ' .manage-row[data-id="' + id + '"]'; }

    function mgRender(c) {
      var items = mgItems(c), h = '';
      if (!items.length) { h = '<div class="manage-empty">No saved ' + c.noun + 's.</div>'; }
      $.each(items, function (i, r) {
        var id = Number(r[c.idKey]), used = Number(r.used || 0), nm = String(r.name), a = escAttr(nm), fb = c.pre + 'Fb' + id;
        if (c.edit === id) {
          h += '<div class="manage-row is-edit" data-id="' + id + '">' +
            '<div class="manage-edit">' +
              '<input type="text" class="form-control mg-input" maxlength="' + c.max + '" value="' + a + '" aria-label="New name for ' + c.noun + ' ' + a + '" aria-describedby="' + fb + '">' +
              '<div class="invalid-feedback" id="' + fb + '">' + esc(c.label) + ' name is required.</div>' +
            '</div>' +
            '<span class="manage-btns">' +
              '<button type="button" class="btn btn-success act-btn mg-save" title="Save" aria-label="Save ' + c.noun + ' ' + a + '"><i class="fas fa-check" aria-hidden="true"></i></button>' +
              '<button type="button" class="btn btn-secondary act-btn mg-cancel" title="Cancel" aria-label="Cancel renaming ' + c.noun + ' ' + a + '"><i class="fas fa-times" aria-hidden="true"></i></button>' +
            '</span></div>';
        } else if (c.confirm === id) {
          h += '<div class="manage-row is-confirm" data-id="' + id + '">' +
            '<span class="manage-name manage-q">Delete "' + esc(nm) + '"?</span>' +
            '<span class="manage-btns">' +
              '<button type="button" class="btn btn-danger btn-sm mg-yes">Yes, delete</button>' +
              '<button type="button" class="btn btn-secondary btn-sm mg-no">No</button>' +
            '</span></div>';
        } else {
          h += '<div class="manage-row" data-id="' + id + '">' +
            '<span class="manage-name">' + esc(nm) + '</span>' +
            '<span class="badge st-inactive">' + fmtInt(used) + ' in use</span>' +
            '<span class="manage-btns">' +
              '<button type="button" class="btn btn-primary act-btn mg-edit" title="Rename" aria-label="Rename ' + c.noun + ' ' + a + '"><i class="fas fa-edit" aria-hidden="true"></i></button>' +
              '<button type="button" class="btn btn-danger act-btn mg-del"' + (used > 0 ? ' disabled title="In use by ' + used + ' livestock item(s)"' : ' title="Delete"') + ' aria-label="Delete ' + c.noun + ' ' + a + '"><i class="fas fa-trash" aria-hidden="true"></i></button>' +
            '</span></div>';
        }
      });
      $(c.list).html(h);
    }

    function mgHide(c) {
      c.edit = 0; c.confirm = 0;
      $(c.panel).prop('hidden', true);
      $(c.btn).attr('aria-expanded', 'false');
    }
    function mgClose(c) { mgHide(c); $(c.btn).trigger('focus'); }

    // Reload the saved list from the server (after an error or a conflict) and redraw
    function mgReload(c) {
      return lslLoad(true).done(function () { c.edit = 0; c.confirm = 0; mgRender(c); });
    }

    function mgSelectionAfter(c, oldName, newName) {
      var cur = $(c.sel).val() || '';
      return cur !== '' && String(cur).toLowerCase() === String(oldName).toLowerCase() ? newName : cur;
    }

    function mgSave(c, $row) {
      if (c.busy) { return; }
      var id = Number($row.attr('data-id')), $in = $row.find('.mg-input'), $fb = $row.find('.invalid-feedback');
      var v = $.trim($in.val()), msg = '';
      $in.removeClass('is-invalid');
      if (v === '') { msg = c.label + ' name is required.'; }
      else if (v.length > c.max) { msg = c.label + ' name is too long (maximum ' + c.max + ' characters).'; }
      else {
        $.each(mgItems(c), function (i, r) {
          if (Number(r[c.idKey]) !== id && String(r.name).toLowerCase() === v.toLowerCase()) { msg = 'A ' + c.noun + ' named "' + v + '" already exists.'; }
        });
      }
      if (msg) { $fb.text(msg); $in.addClass('is-invalid').trigger('focus'); return; }

      var data = { action: c.upd, name: v };
      data[c.idKey] = id;
      c.busy = true;
      $row.find('button').prop('disabled', true);
      api(data).done(function (res) {
        if (res.success) {
          var item = mgFind(c, id), oldName = item ? String(item.name) : '';
          if (item) { item.name = res.row.name; item.used = Number(res.row.used || 0); }
          LSL[c.key].sort(byName);
          c.edit = 0;
          lslFill(c.sel, LSL[c.key], c.ph, mgSelectionAfter(c, oldName, res.row.name));
          mgRender(c);
          $(c.ok).text(c.label + ' "' + oldName + '" renamed to "' + res.row.name + '".' + (Number(res.updated) > 0 ? ' ' + res.updated + ' livestock item(s) updated.' : ''));
          toastr.success(res.message);
          table.ajax.reload(null, false);
          $(mgRowSel(c, id) + ' .mg-edit').trigger('focus');
          return;
        }
        if (res.field === 'name') {
          $fb.text(res.message);
          $in.addClass('is-invalid').trigger('focus');
          toastr.error(res.message);
          return;
        }
        toastr.error(res.message);
        mgReload(c);
      }).always(function () {
        c.busy = false;
        $row.find('button').prop('disabled', false);
      });
    }

    function mgDelete(c, $row) {
      if (c.busy) { return; }
      var id = Number($row.attr('data-id')), data = { action: c.del };
      data[c.idKey] = id;
      c.busy = true;
      $row.find('button').prop('disabled', true);
      api(data).done(function (res) {
        if (res.success) {
          var gone = mgFind(c, id), goneName = gone ? String(gone.name) : '';
          LSL[c.key] = $.grep(LSL[c.key], function (r) { return Number(r[c.idKey]) !== id; });
          c.confirm = 0;
          var cur = $(c.sel).val() || '';
          lslFill(c.sel, LSL[c.key], c.ph, cur !== '' && String(cur).toLowerCase() === goneName.toLowerCase() ? '' : cur);
          mgRender(c);
          $(c.ok).text(c.label + ' "' + goneName + '" deleted.');
          toastr.success(res.message);
          table.ajax.reload(null, false);
          $(c.close).trigger('focus');
          return;
        }
        if (res.blocked) { toastr.warning(res.message); } else { toastr.error(res.message); }
        mgReload(c);
      }).always(function () {
        c.busy = false;
        $row.find('button').prop('disabled', false);
      });
    }

    $.each(MG, function (k, c) {
      // Manage button: toggles its panel exactly like quickWire (the Escape handler clicks it by aria-controls)
      $(c.btn).on('click', function () {
        if (!$(c.panel).prop('hidden')) { mgClose(c); return; }
        $(c.plus).attr('aria-expanded', 'false');
        $(c.panel).prevAll('.quick-panel').first().prop('hidden', true);
        lslLoad(true).done(function () {
          c.edit = 0; c.confirm = 0;
          $(c.ok).text('');
          mgRender(c);
          $(c.panel).prop('hidden', false);
          $(c.btn).attr('aria-expanded', 'true');
          var $first = $(c.list).find('.mg-edit').first();
          if ($first.length) { $first.trigger('focus'); } else { $(c.close).trigger('focus'); }
        });
      });
      // Opening the "+" panel of the same field closes this panel (only one panel per field)
      $(c.plus).on('click', function () { if (!$(c.panel).prop('hidden')) { mgHide(c); } });
      $(c.close).on('click', function () { mgClose(c); });

      // Row actions
      $(c.list).on('click', '.mg-edit', function () {
        c.edit = Number($(this).closest('.manage-row').attr('data-id')); c.confirm = 0;
        mgRender(c);
        $(mgRowSel(c, c.edit) + ' .mg-input').trigger('focus').trigger('select');
      });
      $(c.list).on('click', '.mg-cancel', function () {
        var id = c.edit; c.edit = 0; mgRender(c);
        $(mgRowSel(c, id) + ' .mg-edit').trigger('focus');
      });
      $(c.list).on('click', '.mg-save', function () { mgSave(c, $(this).closest('.manage-row')); });
      $(c.list).on('input', '.mg-input', function () { $(this).removeClass('is-invalid'); });
      $(c.list).on('click', '.mg-del', function () {
        c.confirm = Number($(this).closest('.manage-row').attr('data-id')); c.edit = 0;
        mgRender(c);
        $(mgRowSel(c, c.confirm) + ' .mg-no').trigger('focus');
      });
      $(c.list).on('click', '.mg-no', function () {
        var id = c.confirm; c.confirm = 0; mgRender(c);
        $(mgRowSel(c, id) + ' .mg-del').trigger('focus');
      });
      $(c.list).on('click', '.mg-yes', function () { mgDelete(c, $(this).closest('.manage-row')); });

      // Enter in the row input saves the row and stops here: it never reaches the document handler or the livestock form
      $(c.list).on('keydown', '.mg-input', function (e) {
        if (e.key !== 'Enter') { return; }
        e.preventDefault();
        e.stopPropagation();
        mgSave(c, $(this).closest('.manage-row'));
      });

      // Fresh state every time the Livestock modal opens
      $('#livestockModal').on('show.bs.modal', function () { c.edit = 0; c.confirm = 0; c.busy = false; $(c.list).empty(); $(c.ok).text(''); });
    });

    // Escape: cancel the row edit / row confirm first (window capture runs before the quick add Escape handler),
    // then the quick add handler closes the panel, then the modal closes.
    window.addEventListener('keydown', function (e) {
      if (e.key !== 'Escape') { return; }
      var handled = false;
      $.each(MG, function (k, c) {
        if (handled || !$(e.target).closest(c.list).length || (!c.edit && !c.confirm)) { return; }
        var id = c.edit || c.confirm, wasEdit = !!c.edit;
        c.edit = 0; c.confirm = 0;
        mgRender(c);
        $(mgRowSel(c, id) + (wasEdit ? ' .mg-edit' : ' .mg-del')).trigger('focus');
        handled = true;
      });
      if (handled) { e.stopPropagation(); e.preventDefault(); }
    }, true);
</script>

<!-- ===================== Add New Sale JavaScript (bulk lines, edit mode; BigInt money, no floats) ===================== -->
<script nonce="<?= $n ?>">
    var SL = { customers: [], livestock: [], accounts: [], lines: [], invoice: null, locked: false, manual: false, receivedinaccountid: 0 };
    var SLIVE = {};
    var SACC  = {};
    var saSaving = false, saOpening = false, saSeq = 0, saEditId = 0, saLocked = false, saBack = '', saStockBlocked = false;

    function indexSaleLookups() {
      SLIVE = {};
      SACC  = {};
      $.each(SL.livestock || [], function (i, r) { SLIVE[String(r.livestockid)] = r; });
      $.each(SL.accounts || [], function (i, r) { SACC[String(r.accountid)] = r.code + ' ' + r.accountname; });
    }
    // Animals a line can use: in edit mode "available" already includes what the invoice holds
    function saAvail(a) { return a.available !== undefined ? Number(a.available) : Number(a.currentstock); }

    /* ---------- Invalid state ---------- */
    var SA_FIELDS = {
      customerid:          ['#saCustomer', '#saCustomerFb'],
      saledate:            ['#saDate',     '#saDateFb'],
      reference:           ['#saRef',      '#saRefFb'],
      paidamount:          ['#saPaid',     '#saPaidFb'],
      receivedinaccountid: ['#saAccount',  '#saAccountFb'],
      note:                ['#saNote',     '#saNoteFb']
    };
    var SA_DEFAULTS = {};
    $.each(SA_FIELDS, function (key, pair) { SA_DEFAULTS[key] = $(pair[1]).text(); });
    var SA_LINE_KEYS = { livestock: '.sl-livestock', quantity: '.sl-qty', priceeach: '.sl-price', inventory: '.sl-inv' };
    SA_FIELDS.revenueaccountid    = ['#saRevenue',    '#saRevenueFb'];    SA_DEFAULTS.revenueaccountid    = $('#saRevenueFb').text();
    SA_FIELDS.receivableaccountid = ['#saReceivable', '#saReceivableFb']; SA_DEFAULTS.receivableaccountid = $('#saReceivableFb').text();
    SA_FIELDS.cogsaccountid       = ['#saCogs',       '#saCogsFb'];       SA_DEFAULTS.cogsaccountid       = $('#saCogsFb').text();
    $('#saRevenue, #saReceivable, #saCogs').on('change', function () {
      var id = '#' + this.id;
      $.each(SA_FIELDS, function (key, pair) { if (pair[0] === id) { saResetField(key); } });
    });

    /* ---------- Walk-in customer (sale) ---------- */
    var WALKIN = <?= json_encode(BF_WALKIN_NAME, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    SA_FIELDS.walkinname   = ['#saWalkinName', '#saWalkinNameFb'];
    SA_DEFAULTS.walkinname = $('#saWalkinNameFb').text();

    function saIsWalkin() { return $('#saCustomer').val() === 'walkin'; }

    function saToggleWalkin() {
      var w = saIsWalkin();
      $('#saWalkinWrap').prop('hidden', !w);
      if (!w) { $('#saWalkinName').val(''); }
      saResetField('walkinname');
    }

    // Invoice of the Walk-in customer: name and note are split from the note "Walk-in: NAME - note"
    function saParseWalkin(inv) {
      var r = { is: String(inv.customername).toLowerCase() === String(WALKIN).toLowerCase(), name: '', note: inv.note };
      if (r.is) {
        var prefix = WALKIN + ': ', n = String(inv.note || '');
        if (n.indexOf(prefix) === 0) {
          var rest = n.substring(prefix.length), k = rest.indexOf(' - ');
          r.name = k < 0 ? rest : rest.substring(0, k);
          r.note = k < 0 ? '' : rest.substring(k + 3);
        }
      }
      return r;
    }

    $('#saCustomer').on('change', saToggleWalkin);
    $('#saWalkinName').on('input', function () { saResetField('walkinname'); });

    function saResetField(key) {
      $(SA_FIELDS[key][0]).removeClass('is-invalid');
      $(SA_FIELDS[key][1]).text(SA_DEFAULTS[key]);
    }
    function saResetLine($c) {
      $c.removeClass('is-invalid').data('stockerr', false);
      $c.siblings('.invalid-feedback').each(function () { $(this).text($(this).attr('data-default') || ''); });
    }
    function saClearInvalid() {
      $.each(SA_FIELDS, function (key) { saResetField(key); });
      $('#saLinesBody .form-control').each(function () { saResetLine($(this)); });
      $('#saLinesFb').prop('hidden', true);
    }
    function saMark(key, message) {
      if (message) { $(SA_FIELDS[key][1]).text(message); }
      $(SA_FIELDS[key][0]).addClass('is-invalid').trigger('focus');
    }
    function saMarkLine(n, key, message) {
      var $c = $('#saLinesBody tr.line-row').eq(n - 1).find(SA_LINE_KEYS[key]);
      if (!$c.length) { return false; }
      if (message) { $c.siblings('.invalid-feedback').text(message); }
      $c.addClass('is-invalid').trigger('focus');
      return true;
    }
    function saMarkLinesError(message) { $('#saLinesFb').text(message).prop('hidden', false); }

    /* Server field key: a header field, "lines", or "lines:N:livestock|quantity|priceeach". */
    function saShowServerError(field, message) {
      if (field && SA_FIELDS[field]) { saMark(field, message); return; }
      var m = /^lines:(\d+):(livestock|quantity|priceeach)$/.exec(field || '');
      var mi = /^lines:(\d+):inventory$/.exec(field || '');
      if (mi && saMarkLine(parseInt(mi[1], 10), 'inventory', message)) { return; }
      if (m && saMarkLine(parseInt(m[1], 10), m[2], message)) { return; }
      if (field === 'lines' || m) { saMarkLinesError(message); }
    }

    /* ---------- Lines ---------- */
    function saItemOptions() {
      var h = '<option value="">Select livestock</option>';
      $.each(SL.livestock || [], function (i, r) { h += '<option value="' + Number(r.livestockid) + '">' + esc(r.name + ' (' + r.type + (r.stage ? ', ' + r.stage : '') + ')') + '</option>'; });
      return h;
    }

    function saLineHtml(seq) {
      return '<tr class="line-row" data-seq="' + seq + '">' +
        '<td><label class="small mb-0" for="slLv' + seq + '">Livestock</label><select class="form-control sl-livestock" id="slLv' + seq + '" aria-describedby="slHelp' + seq + ' slFb' + seq + '"></select>' +
          '<div class="helper-line line-help" id="slHelp' + seq + '" aria-live="polite"></div>' +
          '<div class="mt-1"><label class="small mb-0" for="slInv' + seq + '">Inventory Account (Credit)</label><select class="form-control sl-inv" id="slInv' + seq + '"></select>' +
          '<div class="invalid-feedback" data-default="Select the inventory (credit) account.">Select the inventory (credit) account.</div></div>' +
          '<div class="invalid-feedback" id="slFb' + seq + '" data-default="Select a livestock item.">Select a livestock item.</div></td>' +
        '<td class="w-qty"><input type="number" class="form-control sl-qty" min="1" max="999999" step="1" inputmode="numeric" aria-describedby="slQtyFb' + seq + '">' +
          '<div class="invalid-feedback" id="slQtyFb' + seq + '" data-default="Quantity must be a whole number greater than 0.">Quantity must be a whole number greater than 0.</div></td>' +
        '<td class="w-price"><input type="number" class="form-control sl-price" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0" aria-describedby="slpriceeachFb' + seq + '">' +
          '<div class="invalid-feedback" id="slpriceeachFb' + seq + '" data-default="Price Each must be 0 or more, with up to 2 decimals.">Price Each must be 0 or more, with up to 2 decimals.</div></td>' +
        '<td class="w-total ln-total-cell"><output class="sl-total">$0.00</output></td>' +
        '<td class="w-rm text-center"><button type="button" class="btn btn-danger act-btn btn-sl-remove" title="Remove line"><i class="fas fa-times" aria-hidden="true"></i></button></td>' +
        '</tr>';
    }

    function saRenumber() {
      var $rows = $('#saLinesBody tr.line-row');
      $rows.each(function (i) {
        var n = i + 1, $tr = $(this);
        $tr.find('.sl-livestock').attr('aria-label', 'Livestock, line ' + n);
        $tr.find('.sl-qty').attr('aria-label', 'Quantity, line ' + n);
        $tr.find('.sl-price').attr('aria-label', 'Price Each, line ' + n);
        $tr.find('.sl-total').attr('aria-label', 'Line total, line ' + n);
        $tr.find('.btn-sl-remove').attr('aria-label', 'Remove line ' + n).prop('disabled', saLocked || $rows.length === 1);
      });
    }

    function saLineValues($tr) {
      return { item: $tr.find('.sl-livestock').val() || '', inv: $tr.find('.sl-inv').val() || '', qty: $.trim($tr.find('.sl-qty').val()), price: $.trim($tr.find('.sl-price').val()) };
    }
    function saQtyOk(v) { return RE_QTY.test(v.qty) && /[1-9]/.test(v.qty); }
    function saLineTotal(v) {
      if (!saQtyOk(v) || !RE_PRICE.test(v.price)) { return null; }
      return BigInt(v.qty) * toMinor(v.price, 2);
    }

    // Price Each follows the Price Each of the animal until the user types a price on that line
    function saApplyDefaultPrice($tr) {
      if ($tr.data('touched')) { return; }
      var a = SLIVE[String($tr.find('.sl-livestock').val() || '')];
      $tr.find('.sl-price').val(a ? a.priceeach : '0');
    }

    function saUpdateLine($tr) {
      var v = saLineValues($tr), a = SLIVE[String(v.item)];
      $tr.find('.line-help').text(a && !saLocked ? 'Available: ' + fmtInt(saAvail(a)) + ' animals' : '');
      var t = saLineTotal(v);
      $tr.find('.sl-total').text(t === null ? '$0.00' : minorMoney(t));
    }

    // Stock rule on the client: the SUM per animal over the lines (same text as the server)
    function saStockErrors() {
      var errs = [], taken = {};
      if (saLocked) { return errs; }
      $('#saLinesBody tr.line-row').each(function (i) {
        var v = saLineValues($(this)), a = SLIVE[String(v.item)];
        errs[i] = '';
        if (!a || !saQtyOk(v)) { return; }
        var left = saAvail(a) - (taken[v.item] || 0);
        if (Number(v.qty) > left) { errs[i] = 'Line ' + (i + 1) + ': only ' + fmtInt(Math.max(0, left)) + ' of ' + a.name + ' available.'; }
        taken[v.item] = (taken[v.item] || 0) + Number(v.qty);
      });
      return errs;
    }

    function saRecalc() {
      var total = 0n;
      $('#saLinesBody tr.line-row').each(function () {
        var t = saLineTotal(saLineValues($(this)));
        if (t !== null) { total += t; }
      });
      var paidRaw = $.trim($('#saPaid').val()) || '0';
      var paid = RE_PAID.test(paidRaw) ? toMinor(paidRaw, 2) : 0n;
      var bal = total - paid;
      $('#saFootTotal').text(minorMoney(total));
      $('#saFootPaid').text(minorMoney(paid));
      $('#saFootBalance').text(minorMoney(bal < 0n ? 0n : bal));
      $('#saAccountReq').prop('hidden', paid <= 0n);
      $('#saAccount').attr('aria-required', paid > 0n ? 'true' : 'false');

      var errs = saStockErrors();
      saStockBlocked = false;
      $('#saLinesBody tr.line-row').each(function (i) {
        var $q = $(this).find('.sl-qty'), $fb = $q.siblings('.invalid-feedback');
        if (errs[i]) {
          saStockBlocked = true;
          $q.addClass('is-invalid').data('stockerr', true);
          $fb.text(errs[i]);
        } else if ($q.data('stockerr')) {
          $q.removeClass('is-invalid').data('stockerr', false);
          $fb.text($fb.attr('data-default') || '');
        }
      });
      $('#btnSaveSale').prop('disabled', saStockBlocked || saSaving);
    }

    function saInvDefault(id) { var a = SLIVE[String(id)]; return a && Number(a.invaccount) > 0 ? a.invaccount : JA.defaults.inventory; }
    function saApplyDefaultInventory($tr) {
      if ($tr.data('invtouched')) { return; }
      jaSet($tr.find('.sl-inv'), 0, saInvDefault($tr.find('.sl-livestock').val()));
    }
    $('#saLinesBody').on('change', '.sl-inv', function () { $(this).closest('tr').data('invtouched', true); saResetLine($(this)); });

    function saAddLine(livestockId, qty, price, inventory) {
      if ($('#saLinesBody tr.line-row').length >= CFG.maxLines) {
        toastr.warning('A sale can have at most ' + CFG.maxLines + ' lines.');
        return null;
      }
      var $tr = $(saLineHtml(++saSeq)).appendTo('#saLinesBody');
      $tr.find('.sl-livestock').html(saItemOptions());
      if (livestockId && SLIVE[String(livestockId)]) { $tr.find('.sl-livestock').val(String(livestockId)); }
      if (qty !== undefined) { $tr.find('.sl-qty').val(qty); }
      if (price !== undefined) { $tr.find('.sl-price').val(price); $tr.data('touched', true); } else { saApplyDefaultPrice($tr); }
      $tr.find('.sl-inv').html(jaOpts('inventory', 'Select inventory account'));
      jaSet($tr.find('.sl-inv'), inventory, saInvDefault(livestockId));
      if (Number(inventory) > 0) { $tr.data('invtouched', true); }
      if (saLocked) { $tr.find('input, select, button').prop('disabled', true); }
      saRenumber();
      saUpdateLine($tr);
      saRecalc();
      return $tr;
    }

    $('#btnAddSaleLine').on('click', function () {
      $('#saLinesFb').prop('hidden', true);
      var $tr = saAddLine(0);
      if ($tr) { $tr.find('.sl-livestock').trigger('focus'); }
    });
    $('#saLinesBody').on('change', '.sl-livestock', function () {
      var $tr = $(this).closest('tr');
      saResetLine($(this));
      saResetLine($tr.find('.sl-qty'));
      saApplyDefaultPrice($tr);
      saResetLine($tr.find('.sl-price'));
      saApplyDefaultInventory($tr);
      saUpdateLine($tr);
      saRecalc();
    });
    $('#saLinesBody').on('input', '.sl-price', function () { $(this).closest('tr').data('touched', true); });
    $('#saLinesBody').on('input', '.sl-qty, .sl-price', function () {
      saResetLine($(this));
      saUpdateLine($(this).closest('tr'));
      saRecalc();
    });
    $('#saLinesBody').on('click', '.btn-sl-remove', function () {
      $(this).closest('tr').remove();
      if (!$('#saLinesBody tr.line-row').length) { saAddLine(0); }
      saRenumber();
      saRecalc();
    });

    $('#saCustomer, #saDate, #saRef, #saNote').on('input change', function () {
      var id = '#' + this.id;
      $.each(SA_FIELDS, function (key, pair) { if (pair[0] === id) { saResetField(key); } });
    });
    $('#saPaid').on('input', function () { saResetField('paidamount'); saRecalc(); });
    $('#saAccount').on('change', function () { saResetField('receivedinaccountid'); saRecalc(); });
    $('#saleModal').on('shown.bs.modal', function () { $(saLocked ? '#saDate' : '#saCustomer').trigger('focus'); });

    /* ---------- Open: new sale ---------- */
    function saFillSelects() {
      var c = '<option value="">Select customer</option><option value="walkin">Walk-in</option>';
      $.each(SL.customers || [], function (i, r) { c += '<option value="' + Number(r.customerid) + '">' + esc(r.name) + '</option>'; });
      $('#saCustomer').html(c);
      var a = '<option value="">Select account</option>';
      $.each(SL.accounts || [], function (i, r) { a += '<option value="' + Number(r.accountid) + '">' + esc(r.code + ' ' + r.accountname) + '</option>'; });
      $('#saAccount').html(a);
      indexSaleLookups();
    }

    function saResetModal() {
      $('#saleForm')[0].reset();
      saClearInvalid();
      saFillSelects();
      saSaving = false;
      saLocked = false;
      $('#saCustomer, #saDate, #saRef, #saPaid, #saAccount, #saNote, #btnAddSaleLine').prop('disabled', false);
      $('#saLockMsg').prop('hidden', true).text('');
      jaTake(SL);
      jaFill('#saRevenue', 'revenue', 'Select account', 0, JA.defaults.revenue);
      jaFill('#saReceivable', 'receivable', 'Select account', 0, JA.defaults.receivable);
      jaFill('#saCogs', 'cogs', 'Select account', 0, JA.defaults.cogs);
      saToggleWalkin();
      $('#saLinesBody').empty();
    }

    function showSaleModal(livestockId) {
      saResetModal();
      saEditId = 0;
      saBack = '';
      $('#saleModalTitle').text('Add New Sale');
      $('#saDate').val(ymd(new Date()));
      $('#saPaid').val('0');
      saAddLine(livestockId);
      saRecalc();
      $('#saleModal').modal('show');
    }

    function openSaleModal(livestockId) {
      if (saOpening) { return; }
      saOpening = true;
      api({ action: 'salelookups' }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        SL = $.extend({ lines: [], invoice: null, locked: false, manual: false, receivedinaccountid: 0 }, res.data);
        showSaleModal(livestockId);
      }).always(function () { saOpening = false; });
    }

    /* ---------- Open: edit sale ---------- */
    function openSaleEdit(invoiceId, back) {
      if (saOpening) { return; }
      saOpening = true;
      api({ action: 'saleeditlookups', invoiceid: invoiceId }).done(function (res) {
        if (!res.success) { if (res.blocked) { toastr.warning(res.message); } else { toastr.error(res.message); } return; }
        SL = res.data;
        saResetModal();
        saEditId = invoiceId;
        saBack = back || '';
        saLocked = !!SL.locked;
        var inv = SL.invoice;
        $('#saleModalTitle').text('Edit Sale #' + inv.invoiceid);
        var wk = saParseWalkin(inv);
        $('#saCustomer').val(wk.is ? 'walkin' : String(inv.customerid));
        $('#saWalkinName').val(wk.name);
        saToggleWalkin();
        $('#saDate').val(inv.invoicedate);
        $('#saRef').val(inv.reference);
        $('#saNote').val(wk.is ? wk.note : inv.note);
        $('#saPaid').val(inv.paid);
        $('#saAccount').val(SL.receivedinaccountid > 0 && SACC[String(SL.receivedinaccountid)] ? String(SL.receivedinaccountid) : '');
        jaSet('#saRevenue', SL.revenueaccountid, JA.defaults.revenue);
        jaSet('#saReceivable', SL.receivableaccountid, JA.defaults.receivable);
        jaSet('#saCogs', SL.cogsaccountid, JA.defaults.cogs);
        $.each(SL.lines, function (i, l) { saAddLine(l.livestockid, l.quantity, l.priceeach, l.inventoryaccountid); });

        var msgs = [];
        if (saLocked) {
          $('#saCustomer, #btnAddSaleLine').prop('disabled', true);
          msgs.push('This invoice already has returns or refunds, so the customer, lines, quantities and prices cannot change. You can edit the date, reference, note and paid amount (not below the refunds already made: ' + moneyS(inv.refunded) + ').');
        }
        if (SL.manual) {
          $('#saPaid, #saAccount').prop('disabled', true);
          msgs.push('The paid amount and account cannot change here: this invoice has receipts entered on the Receipts page.');
        }
        $('#saLockMsg').text(msgs.join(' ')).prop('hidden', msgs.length === 0);
        saRenumber();
        saRecalc();
        gotoModal('#saleModal');
      }).always(function () { saOpening = false; });
    }

    // Reload the lookups (fresh stock) while the modal is open; a closed modal reloads them when it opens
    function saRefreshLookups() {
      if (!$('#saleModal').hasClass('show')) { return $.Deferred().resolve().promise(); }
      var req = saEditId > 0 ? { action: 'saleeditlookups', invoiceid: saEditId } : { action: 'salelookups' };
      return api(req).done(function (res) {
        if (res.success) { SL.livestock = res.data.livestock; SL.accounts = res.data.accounts; indexSaleLookups(); saRecalc(); }
      });
    }

    $('#btnSale').on('click', function () { openSaleModal(0); });
    $('#livestockTable tbody').on('click', '.btn-sale', function () { openSaleModal(rowData(this).livestockid); });

    // Closed or cancelled: go back to the modal it was opened from (navigation to another modal is handled by gotoModal)
    $('#saleModal').on('hidden.bs.modal', function () {
      if (navigating) { return; }
      var b = saBack;
      saBack = '';
      if (b) { $(b).modal('show'); }
    });

    /* ---------- Client validation (the server repeats every rule) ---------- */
    function saValidate() {
      saClearInvalid();
      if (!$('#saCustomer').val()) { saMark('customerid', null); return false; }
      var date = $.trim($('#saDate').val());
      if (!realDate(date)) { saMark('saledate', null); return false; }

      var rows = $('#saLinesBody tr.line-row');
      if (!rows.length) { saMarkLinesError('Add at least one line.'); return false; }
      if (rows.length > CFG.maxLines) { saMarkLinesError('A sale can have at most ' + CFG.maxLines + ' lines.'); return false; }

      var total = 0n, ok = true;
      rows.each(function (i) {
        var n = i + 1, v = saLineValues($(this));
        if (!v.item || !SLIVE[String(v.item)]) { saMarkLine(n, 'livestock', null); ok = false; return false; }
        if (!saQtyOk(v)) { saMarkLine(n, 'quantity', null); ok = false; return false; }
        if (!RE_PRICE.test(v.price)) { saMarkLine(n, 'priceeach', null); ok = false; return false; }
        var t = saLineTotal(v);
        if (t > MAX_TOTAL) { saMarkLine(n, 'quantity', 'The line total is too large.'); ok = false; return false; }
        total += t;
      });
      if (!ok) { return false; }
      if (total > MAX_TOTAL) { saMarkLinesError('The sale total is too large.'); return false; }
      if (total > 0n && !$('#saRevenue').val()) { saMark('revenueaccountid', null); return false; }

      var errs = saStockErrors();
      for (var k = 0; k < errs.length; k++) {
        if (errs[k]) { saStockBlocked = true; saMarkLine(k + 1, 'quantity', errs[k]); return false; }
      }

      var paidRaw = $.trim($('#saPaid').val()) || '0';
      if (!RE_PAID.test(paidRaw)) { saMark('paidamount', null); return false; }
      var paid = toMinor(paidRaw, 2);
      if (paid > total) { saMark('paidamount', 'Paid amount cannot be more than the total.'); return false; }
      if (saIsWalkin() && paid !== total) { saMark('paidamount', 'A walk-in sale must be paid in full.'); return false; }
      if (paid < total && !$('#saReceivable').val()) { saMark('receivableaccountid', null); return false; }
      if (saEditId && SL.invoice && paid < toMinorSigned(SL.invoice.refunded)) {
        saMark('paidamount', 'Paid amount cannot be less than the refunds already made (' + moneyS(SL.invoice.refunded) + ').');
        return false;
      }
      if (paid > 0n && !SACC[String($('#saAccount').val() || '')]) { saMark('receivedinaccountid', null); return false; }
      return true;
    }

    /* ---------- Save (new) or update (edit): after success the Invoice modal opens ---------- */
    $('#saleForm').on('submit', function (e) {
      e.preventDefault();
      if (saSaving || !saValidate()) { return; }

      var lines = [];
      $('#saLinesBody tr.line-row').each(function () {
        var v = saLineValues($(this));
        lines.push({ livestockid: v.item, quantity: v.qty, priceeach: v.price });
      });

      var data = {
        action: saEditId ? 'saleupdate' : 'salesave',
        customerid: $('#saCustomer').val(),
        walkinname: ($('#saCustomer').val() === 'walkin') ? $.trim($('#saWalkinName').val()) : '',
        saledate: $.trim($('#saDate').val()),
        reference: $.trim($('#saRef').val()),
        paidamount: $.trim($('#saPaid').val()) || '0',
        receivedinaccountid: $('#saAccount').val() || 0,
        note: $.trim($('#saNote').val()),
        lines: JSON.stringify(lines)
      };
      data.revenueaccountid    = $('#saRevenue').val() || 0;
      data.receivableaccountid = $('#saReceivable').val() || 0;
      data.cogsaccountid       = $('#saCogs').val() || 0;
      data.inventoryaccounts   = JSON.stringify($('#saLinesBody tr.line-row').map(function () { return Number($(this).find('.sl-inv').val() || 0); }).get());
      if (saEditId) { data.invoiceid = saEditId; }

      var ok = false;
      saSaving = true;
      $('#btnSaveSale').prop('disabled', true);
      api(data).done(function (res) {
        if (res.success) {
          ok = true; // stays locked: the modal is replaced by the invoice
          toastr.success(res.message);
          var back = saBack;
          saBack = '';
          afterChange();
          openInvoice(res.invoiceid, back === '#invoiceModal' ? INVBACK : back);
          return;
        }
        saShowServerError(res.field, res.message);
        toastr.error(res.message);
        if (res.field && /^lines/.test(res.field)) { saRefreshLookups(); }
      }).always(function () {
        if (!ok) { saSaving = false; saRecalc(); }
      });
    });
</script>

<script type="text/plain" nonce="<?= $n ?>">
/* Old one-animal sale script: disabled by type="text/plain". Delete this block (up to its closing script tag) when you want. */
<script nonce="<?= $n ?>">
    var SL = { customers: [], livestock: [], accounts: [] };
    var SLIVE = {};
    var SACC  = {};
    var saSaving = false;
    var saOpening = false;
    var saStockFlagged = false;
    var saStockBlocked = false;
    var saPriceTouched = false;

    function indexSaleLookups() {
      SLIVE = {};
      SACC  = {};
      $.each(SL.livestock || [], function (i, r) { SLIVE[String(r.livestockid)] = r; });
      $.each(SL.accounts || [], function (i, r) { SACC[String(r.accountid)] = r.code + ' ' + r.accountname; });
    }

    /* ---------- Field map (server field keys) ---------- */
    var SA_FIELDS = {
      customerid:          ['#saCustomer',  '#saCustomerFb'],
      saledate:            ['#saDate',      '#saDateFb'],
      reference:           ['#saRef',       '#saRefFb'],
      livestockid:         ['#saLivestock', '#saLivestockFb'],
      quantity:            ['#saQty',       '#saQtyFb'],
      unitprice:           ['#saPrice',     '#saPriceFb'],
      paidamount:          ['#saPaid',      '#saPaidFb'],
      receivedinaccountid: ['#saAccount',   '#saAccountFb'],
      note:                ['#saNote',      '#saNoteFb']
    };
    var SA_DEFAULTS = {};
    $.each(SA_FIELDS, function (key, pair) { SA_DEFAULTS[key] = $(pair[1]).text(); });

    function saResetField(key) {
      $(SA_FIELDS[key][0]).removeClass('is-invalid');
      $(SA_FIELDS[key][1]).text(SA_DEFAULTS[key]);
    }

    function saClearInvalid() {
      $.each(SA_FIELDS, function (key) { saResetField(key); });
      saStockFlagged = false;
    }

    function saMark(key, message) {
      if (message) { $(SA_FIELDS[key][1]).text(message); }
      $(SA_FIELDS[key][0]).addClass('is-invalid').trigger('focus');
    }

    function saShowServerError(field, message) {
      if (field && SA_FIELDS[field]) { saMark(field, message); }
    }

    /* ---------- Stock rule ---------- */
    function saStockMessage() {
      var a = SLIVE[String($('#saLivestock').val() || '')];
      if (!a) { return ''; }
      if (a.currentstock <= 0) { return 'No stock: ' + a.name + ' has 0 animals on hand.'; }
      var qty = $.trim($('#saQty').val());
      if (RE_QTY.test(qty) && /[1-9]/.test(qty) && Number(qty) > a.currentstock) {
        return 'Only ' + fmtInt(a.currentstock) + ' of ' + a.name + ' available.';
      }
      return '';
    }

    /* ---------- Live recalculation ---------- */
    function saRecalc() {
      var qty   = $.trim($('#saQty').val());
      var price = $.trim($('#saPrice').val());
      var qOk   = RE_QTY.test(qty) && /[1-9]/.test(qty);
      var pOk   = RE_PRICE.test(price);
      var total = (qOk && pOk) ? BigInt(qty) * toMinor(price, 2) : 0n;

      var paidRaw = $.trim($('#saPaid').val()) || '0';
      var paid    = RE_PAID.test(paidRaw) ? toMinor(paidRaw, 2) : 0n;
      var bal     = total - paid;

      $('#saTotal').val(minorMoney(total));
      $('#saFootTotal').text(minorMoney(total));
      $('#saFootPaid').text(minorMoney(paid));
      $('#saFootBalance').text(minorMoney(bal < 0n ? 0n : bal));
      $('#saAccountReq').prop('hidden', paid <= 0n);
      $('#saAccount').attr('aria-required', paid > 0n ? 'true' : 'false');

      var a = SLIVE[String($('#saLivestock').val() || '')];
      $('#saLivestockHelp').text(a ? 'On hand: ' + fmtInt(a.currentstock) + ' animals' : '');
      $('#saQtyHelp').text(a && qOk && Number(qty) <= a.currentstock ? 'Stock after sale: ' + fmtInt(a.currentstock - Number(qty)) + ' animals' : '');

      var hint = '';
      if (a && pOk) {
        var diff = toMinor(price, 2) - toMinor(a.unitcost, 2);
        hint = diff < 0n ? 'Loss per animal: ' + minorMoney(-diff) : 'Profit per animal: ' + minorMoney(diff);
      }
      $('#saPriceHelp').text(hint);

      var msg = saStockMessage();
      saStockBlocked = msg !== '';
      if (msg) {
        $('#saQty').addClass('is-invalid');
        $('#saQtyFb').text(msg);
      } else if (saStockFlagged) {
        $('#saQty').removeClass('is-invalid');
        $('#saQtyFb').text(SA_DEFAULTS.quantity);
      }
      saStockFlagged = saStockBlocked;
      $('#btnSaveSale').prop('disabled', saStockBlocked || saSaving);
    }

    // Price Each follows the Price Each of the animal until the user types a price
    function saApplyDefaultPrice() {
      if (saPriceTouched) { return; }
      var a = SLIVE[String($('#saLivestock').val() || '')];
      $('#saPrice').val(a ? a.priceeach : '0');
    }

    $('#saCustomer, #saDate, #saRef, #saNote').on('input change', function () {
      var id = '#' + this.id;
      $.each(SA_FIELDS, function (key, pair) { if (pair[0] === id) { saResetField(key); } });
    });
    $('#saLivestock').on('change', function () {
      saResetField('livestockid');
      saResetField('quantity');
      saApplyDefaultPrice();
      saResetField('unitprice');
      saRecalc();
    });
    $('#saQty').on('input', function () { saResetField('quantity'); saRecalc(); });
    $('#saPrice').on('input', function () { saPriceTouched = true; saResetField('unitprice'); saRecalc(); });
    $('#saPaid').on('input', function () { saResetField('paidamount'); saRecalc(); });
    $('#saAccount').on('change', function () { saResetField('receivedinaccountid'); saRecalc(); });
    $('#saleModal').on('shown.bs.modal', function () { $('#saCustomer').trigger('focus'); });

    /* ---------- Open the modal ---------- */
    function saFillSelects() {
      var c = '<option value="">Select customer</option><option value="walkin">Walk-in</option>';
      $.each(SL.customers || [], function (i, r) { c += '<option value="' + Number(r.customerid) + '">' + esc(r.name) + '</option>'; });
      $('#saCustomer').html(c);

      var l = '<option value="">Select livestock</option>';
      $.each(SL.livestock || [], function (i, r) { l += '<option value="' + Number(r.livestockid) + '">' + esc(r.name + ' (' + r.type + (r.stage ? ', ' + r.stage : '') + ')') + '</option>'; });
      $('#saLivestock').html(l);

      var a = '<option value="">Select account</option>';
      $.each(SL.accounts || [], function (i, r) { a += '<option value="' + Number(r.accountid) + '">' + esc(r.code + ' ' + r.accountname) + '</option>'; });
      $('#saAccount').html(a);

      indexSaleLookups();
    }

    function showSaleModal(livestockId) {
      $('#saleForm')[0].reset();
      saClearInvalid();
      saFillSelects();
      saSaving = false;
      saPriceTouched = false;
      $('#saDate').val(ymd(new Date()));
      $('#saPrice').val('0');
      $('#saPaid').val('0');
      if (livestockId && SLIVE[String(livestockId)]) {
        $('#saLivestock').val(String(livestockId));
        saApplyDefaultPrice();
      }
      saRecalc();
      $('#saleModal').modal('show');
    }

    // Reload the lookups (fresh stock) without touching the open form
    function saRefreshLookups() {
      return api({ action: 'salelookups' }).done(function (res) {
        if (res.success) { SL = res.data; indexSaleLookups(); saRecalc(); }
      });
    }

    function openSaleModal(livestockId) {
      if (saOpening) { return; }
      saOpening = true;
      api({ action: 'salelookups' }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        SL = res.data;
        showSaleModal(livestockId);
      }).always(function () { saOpening = false; });
    }

    $('#btnSale').on('click', function () { openSaleModal(0); });
    $('#livestockTable tbody').on('click', '.btn-sale', function () { openSaleModal(rowData(this).livestockid); });

    /* ---------- Client validation (the server repeats every rule) ---------- */
    function saValidate() {
      saClearInvalid();

      if (!$('#saCustomer').val()) { saMark('customerid', null); return false; }

      var date = $.trim($('#saDate').val());
      var real = /^\d{4}-\d{2}-\d{2}$/.test(date) && ymd(new Date(date + 'T00:00:00')) === date;
      if (!real) { saMark('saledate', null); return false; }

      var lid = String($('#saLivestock').val() || '');
      if (!lid) { saMark('livestockid', null); return false; }

      var qty = $.trim($('#saQty').val());
      if (!(RE_QTY.test(qty) && /[1-9]/.test(qty))) { saMark('quantity', 'Quantity must be a whole number greater than 0.'); return false; }
      var stockMsg = saStockMessage();
      if (stockMsg) { saStockFlagged = true; saMark('quantity', stockMsg); return false; }

      var price = $.trim($('#saPrice').val());
      if (!RE_PRICE.test(price)) { saMark('priceeach', null); return false; }

      var total = BigInt(qty) * toMinor(price, 2);
      if (total > MAX_TOTAL) { saMark('quantity', 'The sale total is too large.'); return false; }

      var paidRaw = $.trim($('#saPaid').val()) || '0';
      if (!RE_PAID.test(paidRaw)) { saMark('paidamount', null); return false; }
      var paid = toMinor(paidRaw, 2);
      if (paid > total) { saMark('paidamount', 'Paid amount cannot be more than the total.'); return false; }
      if (saIsWalkin() && paid !== total) { saMark('paidamount', 'A walk-in sale must be paid in full.'); return false; }
      if (paid > 0n && !SACC[String($('#saAccount').val() || '')]) { saMark('receivedinaccountid', null); return false; }
      return true;
    }

    /* ---------- Save sale: after a successful save the invoice modal opens ---------- */
    $('#saleForm').on('submit', function (e) {
      e.preventDefault();
      if (saSaving || !saValidate()) { return; }

      saSaving = true;
      $('#btnSaveSale').prop('disabled', true);
      api({
        action: 'salesave',
        customerid: $('#saCustomer').val(),
        walkinname: ($('#saCustomer').val() === 'walkin') ? $.trim($('#saWalkinName').val()) : '',
        saledate: $.trim($('#saDate').val()),
        reference: $.trim($('#saRef').val()),
        livestockid: $('#saLivestock').val(),
        quantity: $.trim($('#saQty').val()),
        unitprice: $.trim($('#saPrice').val()),
        paidamount: $.trim($('#saPaid').val()) || '0',
        receivedinaccountid: $('#saAccount').val() || 0,
        note: $.trim($('#saNote').val())
      }).done(function (res) {
        if (res.success) {
          toastr.success(res.message);
          table.ajax.reload(null, false);
          saRefreshLookups();
          puRefreshLookups();
          openInvoice(res.invoiceid, '');
          return;
        }
        if (res.field === 'quantity' && /^Only /.test(res.message || '')) { saStockFlagged = true; }
        saShowServerError(res.field, res.message);
        toastr.error(res.message);
        if (res.field === 'quantity' || res.field === 'livestockid') { saRefreshLookups(); }
      }).always(function () {
        saSaving = false;
        $('#btnSaveSale').prop('disabled', saStockBlocked);
      });
    });
</script>

<!-- ===================== Make Quotation JavaScript (exact money math with BigInt, no floats, no stock change) ===================== -->
<script nonce="<?= $n ?>">
    var QL = { customers: [], livestock: [] };
    var QLIVE = {};
    var quSaving = false;
    var quOpening = false;
    var quSeq = 0;

    function indexQuotationLookups() {
      QLIVE = {};
      $.each(QL.livestock || [], function (i, r) { QLIVE[String(r.livestockid)] = r; });
    }

    /* ---------- Header fields: invalid state ---------- */
    var QU_FIELDS = {
      customerid:    ['#quCustomer', '#quCustomerFb'],
      quotationdate: ['#quDate',     '#quDateFb'],
      validuntil:    ['#quValid',    '#quValidFb'],
      reference:     ['#quRef',      '#quRefFb'],
      status:        ['#quStatus',   '#quStatusFb'],
      note:          ['#quNote',     '#quNoteFb']
    };
    var QU_DEFAULTS = {};
    $.each(QU_FIELDS, function (key, pair) { QU_DEFAULTS[key] = $(pair[1]).text(); });
    var QU_LINE_KEYS = { livestock: '.ql-livestock', quantity: '.ql-qty', priceeach: '.ql-price' };

    /* ---------- Walk-in customer (quotation) ---------- */
    QU_FIELDS.walkinname   = ['#quWalkinName', '#quWalkinNameFb'];
    QU_DEFAULTS.walkinname = $('#quWalkinNameFb').text();

    function quToggleWalkin() {
      var w = $('#quCustomer').val() === 'walkin';
      $('#quWalkinWrap').prop('hidden', !w);
      if (!w) { $('#quWalkinName').val(''); }
      quResetField('walkinname');
    }
    $('#quCustomer').on('change', quToggleWalkin);
    $('#quWalkinName').on('input', function () { quResetField('walkinname'); });

    function quResetField(key) {
      $(QU_FIELDS[key][0]).removeClass('is-invalid');
      $(QU_FIELDS[key][1]).text(QU_DEFAULTS[key]);
    }

    function quResetLineControl($c) {
      $c.removeClass('is-invalid');
      $c.siblings('.invalid-feedback').each(function () { $(this).text($(this).attr('data-default') || ''); });
    }

    function quClearInvalid() {
      $.each(QU_FIELDS, function (key) { quResetField(key); });
      $('#quLinesBody .form-control').each(function () { quResetLineControl($(this)); });
      $('#quLinesFb').prop('hidden', true);
    }

    function quMark(key, message) {
      if (message) { $(QU_FIELDS[key][1]).text(message); }
      $(QU_FIELDS[key][0]).addClass('is-invalid').trigger('focus');
    }

    function quMarkLine(n, key, message) {
      var $c = $('#quLinesBody tr.line-row').eq(n - 1).find(QU_LINE_KEYS[key]);
      if (!$c.length) { return false; }
      if (message) { $c.siblings('.invalid-feedback').text(message); }
      $c.addClass('is-invalid').trigger('focus');
      return true;
    }

    function quMarkLinesError(message) {
      $('#quLinesFb').text(message).prop('hidden', false);
    }

    /* Server field key: a header field, "lines", or "lines:N:livestock|quantity|priceeach". */
    function quShowServerError(field, message) {
      if (field && QU_FIELDS[field]) { quMark(field, message); return; }
      var m = /^lines:(\d+):(livestock|quantity|priceeach)$/.exec(field || '');
      if (m && quMarkLine(parseInt(m[1], 10), m[2], message)) { return; }
      if (field === 'lines' || m) { quMarkLinesError(message); }
    }

    /* ---------- Lines ---------- */
    function quItemOptions() {
      var h = '<option value="">Select livestock</option>';
      $.each(QL.livestock || [], function (i, r) { h += '<option value="' + Number(r.livestockid) + '">' + esc(r.name + ' (' + r.type + (r.stage ? ', ' + r.stage : '') + ')') + '</option>'; });
      return h;
    }

    function quLineHtml(seq) {
      return '<tr class="line-row" data-seq="' + seq + '">' +
        '<td><select class="form-control ql-livestock" aria-describedby="qlHelp' + seq + ' qlWarn' + seq + ' qlFb' + seq + '"></select>' +
          '<div class="helper-line line-help" id="qlHelp' + seq + '" aria-live="polite"></div>' +
          '<div class="line-warn" id="qlWarn' + seq + '" aria-live="polite"></div>' +
          '<div class="invalid-feedback" id="qlFb' + seq + '" data-default="Select a livestock item.">Select a livestock item.</div></td>' +
        '<td class="w-qty"><input type="number" class="form-control ql-qty" min="1" max="999999" step="1" inputmode="numeric" aria-describedby="qlQtyFb' + seq + '">' +
          '<div class="invalid-feedback" id="qlQtyFb' + seq + '" data-default="Quantity must be a whole number greater than 0.">Quantity must be a whole number greater than 0.</div></td>' +
        '<td class="w-price"><input type="number" class="form-control ql-price" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0" aria-describedby="qlpriceeachFb' + seq + '">' +
          '<div class="invalid-feedback" id="qlpriceeachFb' + seq + '" data-default="Price Each must be 0 or more, with up to 2 decimals.">Price Each must be 0 or more, with up to 2 decimals.</div></td>' +
        '<td class="w-total ln-total-cell"><output class="ql-total">$0.00</output></td>' +
        '<td class="w-rm text-center"><button type="button" class="btn btn-danger act-btn btn-remove" title="Remove line"><i class="fas fa-times" aria-hidden="true"></i></button></td>' +
        '</tr>';
    }

    function quRenumber() {
      var $rows = $('#quLinesBody tr.line-row');
      $rows.each(function (i) {
        var n = i + 1, $tr = $(this);
        $tr.find('.ql-livestock').attr('aria-label', 'Livestock, line ' + n);
        $tr.find('.ql-qty').attr('aria-label', 'Quantity, line ' + n);
        $tr.find('.ql-price').attr('aria-label', 'Price Each, line ' + n);
        $tr.find('.ql-total').attr('aria-label', 'Line total, line ' + n);
        $tr.find('.btn-remove').attr('aria-label', 'Remove line ' + n).prop('disabled', $rows.length === 1);
      });
    }

    function quLineValues($tr) {
      return {
        item:  $tr.find('.ql-livestock').val() || '',
        qty:   $.trim($tr.find('.ql-qty').val()),
        price: $.trim($tr.find('.ql-price').val())
      };
    }

    function quQtyOk(v) { return RE_QTY.test(v.qty) && /[1-9]/.test(v.qty); }

    function quLineTotal(v) {
      if (!quQtyOk(v) || !RE_PRICE.test(v.price)) { return null; }
      return BigInt(v.qty) * toMinor(v.price, 2);
    }

    // Price Each follows the Price Each of the animal until the user types a price on that line
    function quApplyDefaultPrice($tr) {
      if ($tr.data('touched')) { return; }
      var a = QLIVE[String($tr.find('.ql-livestock').val() || '')];
      $tr.find('.ql-price').val(a ? a.priceeach : '0');
    }

    function quUpdateLine($tr) {
      var v = quLineValues($tr);
      var a = QLIVE[String(v.item)];
      $tr.find('.line-help').text(a ? 'Available: ' + fmtInt(a.currentstock) + ' animals' : '');
      // A quantity above the stock is only a warning: a quotation is not a sale.
      var warn = (a && quQtyOk(v) && Number(v.qty) > a.currentstock)
        ? 'More than the stock on hand. This is only a warning: a quotation does not change stock.'
        : '';
      $tr.find('.line-warn').text(warn);
      var t = quLineTotal(v);
      $tr.find('.ql-total').text(t === null ? '$0.00' : minorMoney(t));
    }

    function quRecalc() {
      var total = 0n;
      $('#quLinesBody tr.line-row').each(function () {
        var t = quLineTotal(quLineValues($(this)));
        if (t !== null) { total += t; }
      });
      $('#quGrandTotal').text(minorMoney(total));
    }

    function quAddLine(livestockId) {
      if ($('#quLinesBody tr.line-row').length >= CFG.maxLines) {
        toastr.warning('A quotation can have at most ' + CFG.maxLines + ' lines.');
        return null;
      }
      var seq = ++quSeq;
      var $tr = $(quLineHtml(seq)).appendTo('#quLinesBody');
      $tr.find('.ql-livestock').html(quItemOptions());
      if (livestockId && QLIVE[String(livestockId)]) {
        $tr.find('.ql-livestock').val(String(livestockId));
      }
      quApplyDefaultPrice($tr);
      quRenumber();
      quUpdateLine($tr);
      quRecalc();
      return $tr;
    }

    $('#btnAddQuoteLine').on('click', function () {
      $('#quLinesFb').prop('hidden', true);
      var $tr = quAddLine(0);
      if ($tr) { $tr.find('.ql-livestock').trigger('focus'); }
    });

    $('#quLinesBody').on('change', '.ql-livestock', function () {
      var $tr = $(this).closest('tr');
      quResetLineControl($(this));
      quResetLineControl($tr.find('.ql-qty'));
      quApplyDefaultPrice($tr);
      quResetLineControl($tr.find('.ql-price'));
      quUpdateLine($tr);
      quRecalc();
    });
    $('#quLinesBody').on('input', '.ql-price', function () {
      $(this).closest('tr').data('touched', true);
    });
    $('#quLinesBody').on('input', '.ql-qty, .ql-price', function () {
      quResetLineControl($(this));
      quUpdateLine($(this).closest('tr'));
      quRecalc();
    });
    $('#quLinesBody').on('click', '.btn-remove', function () {
      $(this).closest('tr').remove();
      if (!$('#quLinesBody tr.line-row').length) { quAddLine(0); }
      quRenumber();
      quRecalc();
    });

    $('#quCustomer, #quDate, #quValid, #quRef, #quStatus, #quNote').on('input change', function () {
      var id = '#' + this.id;
      $.each(QU_FIELDS, function (key, pair) { if (pair[0] === id) { quResetField(key); } });
      if (id === '#quDate') { quResetField('validuntil'); }
    });
    $('#quotationModal').on('shown.bs.modal', function () { $('#quCustomer').trigger('focus'); });

    /* ---------- Open the modal ---------- */
    function quFillSelects() {
      var c = '<option value="">Select customer</option><option value="walkin">Walk-in</option>';
      $.each(QL.customers || [], function (i, r) { c += '<option value="' + Number(r.customerid) + '">' + esc(r.name) + '</option>'; });
      $('#quCustomer').html(c);
      indexQuotationLookups();
    }

    function showQuotationModal(livestockId) {
      $('#quotationForm')[0].reset();
      quClearInvalid();
      quFillSelects();
      quSaving = false;
      $('#quLinesBody').empty();
      quToggleWalkin();
      $('#quDate').val(ymd(new Date()));
      $('#quValid').val('');
      $('#quStatus').val('Draft');
      quAddLine(livestockId);
      quRenumber();
      quRecalc();
      $('#btnSaveQuotation').prop('disabled', false);
      $('#quotationModal').modal('show');
    }

    function openQuotationModal(livestockId) {
      if (quOpening) { return; }
      quOpening = true;
      api({ action: 'quotationlookups' }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        QL = res.data;
        indexQuotationLookups();
        showQuotationModal(livestockId);
      }).always(function () { quOpening = false; });
    }

    $('#btnQuotation').on('click', function () { openQuotationModal(0); });
    $('#livestockTable tbody').on('click', '.btn-quote', function () { openQuotationModal(rowData(this).livestockid); });

    /* ---------- Client validation (the server repeats every rule) ---------- */
    function quValidate() {
      quClearInvalid();

      if (!$('#quCustomer').val()) { quMark('customerid', null); return false; }

      var date = $.trim($('#quDate').val());
      var real = /^\d{4}-\d{2}-\d{2}$/.test(date) && ymd(new Date(date + 'T00:00:00')) === date;
      if (!real) { quMark('quotationdate', null); return false; }

      var valid = $.trim($('#quValid').val());
      if (valid !== '') {
        var vReal = /^\d{4}-\d{2}-\d{2}$/.test(valid) && ymd(new Date(valid + 'T00:00:00')) === valid;
        if (!vReal) { quMark('validuntil', 'Valid until must be a valid date.'); return false; }
        if (valid < date) { quMark('validuntil', 'Valid until cannot be before the quotation date.'); return false; }
      }

      var rows = $('#quLinesBody tr.line-row');
      if (!rows.length) { quMarkLinesError('Add at least one line.'); return false; }
      if (rows.length > CFG.maxLines) { quMarkLinesError('A quotation can have at most ' + CFG.maxLines + ' lines.'); return false; }

      var total = 0n, ok = true;
      rows.each(function (i) {
        var n = i + 1, v = quLineValues($(this));
        if (!v.item || !QLIVE[String(v.item)]) { quMarkLine(n, 'livestock', null); ok = false; return false; }
        if (!quQtyOk(v)) { quMarkLine(n, 'quantity', null); ok = false; return false; }
        if (!RE_PRICE.test(v.price)) { quMarkLine(n, 'priceeach', null); ok = false; return false; }
        var t = quLineTotal(v);
        if (t > MAX_TOTAL) { quMarkLine(n, 'quantity', 'The line total is too large.'); ok = false; return false; }
        total += t;
      });
      if (!ok) { return false; }
      if (total > MAX_TOTAL) { quMarkLinesError('The quotation total is too large.'); return false; }
      return true;
    }

    /* ---------- Save quotation ---------- */
    $('#quotationForm').on('submit', function (e) {
      e.preventDefault();
      if (quSaving || !quValidate()) { return; }

      var lines = [];
      $('#quLinesBody tr.line-row').each(function () {
        var v = quLineValues($(this));
        lines.push({ livestockid: v.item, quantity: v.qty, priceeach: v.price });
      });

      quSaving = true;
      $('#btnSaveQuotation').prop('disabled', true);
      api({
        action: 'quotationsave',
        customerid: $('#quCustomer').val(),
        walkinname: ($('#quCustomer').val() === 'walkin') ? $.trim($('#quWalkinName').val()) : '',
        quotationdate: $.trim($('#quDate').val()),
        validuntil: $.trim($('#quValid').val()),
        reference: $.trim($('#quRef').val()),
        status: $('#quStatus').val(),
        note: $.trim($('#quNote').val()),
        lines: JSON.stringify(lines)
      }).done(function (res) {
        if (res.success) {
          toastr.success(res.message);
          $('#quotationModal').modal('hide');
          return;
        }
        quShowServerError(res.field, res.message);
        toastr.error(res.message);
      }).always(function () {
        quSaving = false;
        $('#btnSaveQuotation').prop('disabled', false);
      });
    });
</script>

<!-- ===================== Modal navigation, Sales list and Invoice JavaScript (BigInt money, no floats) ===================== -->
<script nonce="<?= $n ?>">
    /* ---------- Modal navigation: one modal at a time (Bootstrap 4 cannot stack), scroll lock and focus restored ---------- */
    var navigating = false;
    var lastFocus = null;

    // Hide the modal that is open, then show the target (the "hidden" handlers of the hidden modal skip while navigating).
    function gotoModal(toSel) {
      var $cur = $('.modal').filter(function () { var m = $(this).data('bs.modal'); return $(this).hasClass('show') || !!(m && m._isShown); }).not(toSel).first();
      if (!$cur.length) { $(toSel).modal('show'); return; }
      navigating = true;
      $cur.one('hidden.bs.modal', function () {
        $(toSel).modal('show');
        setTimeout(function () { navigating = false; }, 0);
      });
      $cur.modal('hide');
    }

    $(document).on('show.bs.modal', '.modal', function () {
      if (navigating || $('.modal.show').length) { return; }
      var ae = document.activeElement;
      if (ae && ae !== document.body && !$(ae).closest('.modal').length) { lastFocus = ae; }
    });
    $(document).on('hidden.bs.modal', '.modal', function () {
      if ($('.modal-backdrop').length || $('.modal.show').length) { $('body').addClass('modal-open'); return; }
      if (navigating) { return; }
      $('body').removeClass('modal-open').css('padding-right', '');
      if (lastFocus && document.body.contains(lastFocus)) { try { lastFocus.focus(); } catch (e) {} }
    });

    function moneyS(s) { return minorMoney(toMinorSigned(s)); }
    function minorPlain(m) {
      var neg = m < 0n, a = neg ? -m : m;
      return (neg ? '-' : '') + (a / 100n).toString() + '.' + (a % 100n).toString().padStart(2, '0');
    }
    function realDate(s) { return /^\d{4}-\d{2}-\d{2}$/.test(s) && ymd(new Date(s + 'T00:00:00')) === s; }

    // After a sale, return, refund or delete: fresh livestock table and lookups
    function afterChange() {
      table.ajax.reload(null, false);
      if (salesDT) { salesDT.ajax.reload(null, false); }
      if (typeof saRefreshLookups === 'function') { saRefreshLookups(); }
      if (typeof puRefreshLookups === 'function') { puRefreshLookups(); }
    }

    /* ---------- Sales list modal ---------- */
    var salesDT = null;

    function moneyCol(key) {
      return {
        data: key, className: 'text-right text-nowrap',
        render: function (d, type) { return (type === 'sort' || type === 'type') ? Number(d) : moneyS(d); }
      };
    }

    function salesActions(row) {
      var n = Number(row.invoiceid);
      var noRet = Number(row.returnable) <= 0;
      var noRef = toMinorSigned(row.refundable) <= 0n;
      return '<button type="button" class="btn btn-info act-btn btn-sv-view" data-id="' + n + '" title="View / Print invoice" aria-label="View invoice #' + n + '"><i class="fas fa-file-invoice" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-secondary act-btn btn-sv-edit" data-id="' + n + '" title="Edit sale" aria-label="Edit invoice #' + n + '"><i class="fas fa-edit" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-primary act-btn btn-sv-return" data-id="' + n + '"' + (noRet ? ' disabled' : '') + ' title="' + (noRet ? 'Nothing to return' : 'Make return') + '" aria-label="Make return for invoice #' + n + '"><i class="fas fa-undo" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-success act-btn btn-sv-refund" data-id="' + n + '"' + (noRef ? ' disabled' : '') + ' title="' + (noRef ? 'Nothing to refund' : 'Make refund') + '" aria-label="Make refund for invoice #' + n + '"><i class="fas fa-hand-holding-usd" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-danger act-btn btn-sv-del" data-id="' + n + '" title="Delete invoice" aria-label="Delete invoice #' + n + '"><i class="fas fa-trash" aria-hidden="true"></i></button>';
    }
    function salesActionsOld(row) {
      var n = Number(row.invoiceid);
      var noRet = Number(row.returnable) <= 0;
      var noRef = toMinorSigned(row.refundable) <= 0n;
      return '<button type="button" class="btn btn-info act-btn btn-sv-view" data-id="' + n + '" title="View / Print invoice" aria-label="View invoice #' + n + '"><i class="fas fa-file-invoice" aria-hidden="true"></i></button> ' +
             '<button type="button" class="btn btn-primary act-btn btn-sv-return" data-id="' + n + '"' + (noRet ? ' disabled' : '') + ' title="' + (noRet ? 'Nothing to return' : 'Make return') + '" aria-label="Make return for invoice #' + n + '"><i class="fas fa-undo" aria-hidden="true"></i></button> ' +
             '<button type="button" class="btn btn-success act-btn btn-sv-refund" data-id="' + n + '"' + (noRef ? ' disabled' : '') + ' title="' + (noRef ? 'Nothing to refund' : 'Make refund') + '" aria-label="Make refund for invoice #' + n + '"><i class="fas fa-hand-holding-usd" aria-hidden="true"></i></button> ' +
             '<button type="button" class="btn btn-danger act-btn btn-sv-del" data-id="' + n + '" title="Delete invoice" aria-label="Delete invoice #' + n + '"><i class="fas fa-trash" aria-hidden="true"></i></button>';
    }

    function initSalesTable() {
      var exp = { columns: [0, 1, 2, 3, 4, 5, 6, 7, 8], orthogonal: 'export' };
      salesDT = $('#salesTable').DataTable({
        ajax: {
          url: URL_SELF, type: 'POST',
          data: function (d) { d.action = 'saleslist'; d.csrf_token = CSRF; },
          cache: false,
          dataSrc: 'data',
          error: function (xhr) { if (window.console) { console.warn('sales list request failed (HTTP ' + (xhr && xhr.status) + ')'); toastr.error('The sales list could not be loaded (HTTP ' + (xhr && xhr.status) + ').'); } }
        },
        columns: [
          { data: 'invoiceid' },
          { data: 'invoicedate', className: 'text-nowrap' },
          { data: 'customername', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          { data: 'reference', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          moneyCol('total'), moneyCol('returned'), moneyCol('refunded'), moneyCol('paid'),
          {
            data: 'balance', className: 'text-right text-nowrap',
            render: function (d, type, row) {
              var credit = toMinorSigned(row.credit) > 0n;
              var text = credit ? 'Credit ' + moneyS(row.credit) : moneyS(d);
              if (type === 'sort' || type === 'type') { return credit ? -Number(row.credit) : Number(d); }
              if (type !== 'display') { return text + ' (' + row.status + ')'; }
              var cls = row.status === 'Paid' ? 'st-active' : (row.status === 'Partial' ? 'st-soon' : 'st-expired');
              return '<span class="badge ' + cls + '">' + esc(row.status) + '</span> ' + esc(text);
            }
          },
          { data: null, orderable: false, searchable: false, className: 'text-center text-nowrap', render: function (d, type, row) { return salesActions(row); } }
        ],
        order: [[0, 'desc']],
        pageLength: 10,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
        dom: "<'dt-top'<'dt-len'l><'dt-btns'B><'dt-find'f>>" +
             "<'table-scroll'tr>" +
             "<'row mt-2'<'col-md-5'i><'col-md-7'p>>",
        buttons: [
          { extend: 'copyHtml5',  className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-copy"></i> Copy',        title: 'Sales', exportOptions: exp },
          { extend: 'csvHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-csv"></i> CSV',     filename: 'Sales', exportOptions: exp },
          { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', title: 'Sales', filename: 'Sales', exportOptions: exp },
          { extend: 'pdfHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF',     title: 'Sales', filename: 'Sales', orientation: 'landscape', exportOptions: exp },
          { extend: 'print',      className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-print"></i> Print',      title: 'Sales', exportOptions: exp }
        ],
        language: { search: 'Search:', searchPlaceholder: 'Search sales...', emptyTable: 'No sales found' }
      });
    }

    $('#btnSales').on('click', function () { $('#salesModal').modal('show'); });
    $('#salesModal').on('shown.bs.modal', function () {
      if (!salesDT) { initSalesTable(); return; }
      salesDT.ajax.reload(null, false);
      salesDT.columns.adjust();
    });

    function salesRow(el) { return salesDT.row($(el).closest('tr')).data(); }

    $('#salesTable tbody').on('click', '.btn-sv-view', function () { openInvoice(Number($(this).attr('data-id')), '#salesModal'); });
    $('#salesTable tbody').on('click', '.btn-sv-edit', function () { openSaleEdit(Number($(this).attr('data-id')), '#salesModal'); });
    $('#salesTable tbody').on('click', '.btn-sv-return', function () { openReturn(Number($(this).attr('data-id')), '#salesModal'); });
    $('#salesTable tbody').on('click', '.btn-sv-refund', function () { openRefund(Number($(this).attr('data-id')), '#salesModal'); });
    $('#salesTable tbody').on('click', '.btn-sv-del', function () {
      var d = salesRow(this);
      askInvoiceDelete(Number(d.invoiceid), d.customername, '#salesModal');
    });

    /* ---------- Invoice modal ---------- */
    var INV = { id: 0, data: null };
    var INVBACK = '';
    var invLoading = false;
    var invDT = null;

    function invTitleText() {
      var i = INV.data.invoice;
      return 'Invoice #' + i.invoiceid + ' - ' + CFG.farm;
    }
    function invHeaderText() {
      var i = INV.data.invoice;
      return 'Invoice #' + i.invoiceid + ' | Customer: ' + i.customername + ' | Date: ' + i.invoicedate + (i.reference ? ' | Reference: ' + i.reference : '');
    }
    function invTotalsText() {
      var i = INV.data.invoice;
      var bal = toMinorSigned(i.credit) > 0n ? 'Credit ' + moneyS(i.credit) : 'Balance due ' + moneyS(i.balance);
      return 'Total ' + moneyS(i.total) + ' | Returned ' + moneyS(i.returned) + ' | Net total ' + moneyS(i.net) +
             ' | Paid ' + moneyS(i.paid) + ' | Refunded ' + moneyS(i.refunded) + ' | ' + bal + ' (' + i.status + ')';
    }

    function printInvoice() {
      var done = function () {
        $('body').removeClass('invoice-open');
        window.removeEventListener('afterprint', done);
      };
      window.addEventListener('afterprint', done);
      $('body').addClass('invoice-open');
      window.print();
    }

    /* ---------- PDF watermark: logo converted once to a data URL (same origin canvas), text fallback ---------- */
    var WM = { url: '', ratio: 1, started: false };

    function loadWatermark() {
      if (WM.started || !CFG.logo) { return; }
      WM.started = true;
      var img = new Image();
      img.onload = function () {
        try {
          if (!img.naturalWidth || !img.naturalHeight) { return; }
          var c = document.createElement('canvas');
          c.width = img.naturalWidth;
          c.height = img.naturalHeight;
          c.getContext('2d').drawImage(img, 0, 0);
          WM.url = c.toDataURL('image/png');
          WM.ratio = img.naturalHeight / img.naturalWidth;
        } catch (e) { WM.url = ''; }
      };
      img.onerror = function () { WM.url = ''; };
      img.src = CFG.logo;
    }

    function invoicePdfWatermark(doc) {
      doc.background = function (page, size) {
        if (WM.url) {
          var w = size.width * 0.6, h = w * WM.ratio;
          return { image: WM.url, width: w, opacity: 0.08, absolutePosition: { x: (size.width - w) / 2, y: (size.height - h) / 2 } };
        }
        return { text: CFG.farm, alignment: 'center', bold: true, fontSize: 48, color: '#9d1d22', opacity: 0.08, margin: [40, size.height / 2 - 30, 40, 0] };
      };
    }

    function initInvoiceTable() {
      var exp = { columns: ':visible' };
      invDT = $('#invLinesTable').DataTable({
        data: [], paging: false, searching: false, info: false, ordering: false, autoWidth: false,
        dom: 'Bt',
        columns: [
          { data: 'n' },
          { data: 'name', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          { data: 'type', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          { data: 'quantity', className: 'text-right', render: function (d, type) { return type === 'display' ? fmtInt(d) : d; } },
          { data: 'priceeach', className: 'text-right', render: function (d) { return moneyS(d); } },
          { data: 'linetotal', className: 'text-right', render: function (d) { return moneyS(d); } }
        ],
        buttons: [
          { extend: 'copyHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-copy"></i> Copy', exportOptions: exp,
            title: function () { return invTitleText(); },
            messageTop: function () { return invHeaderText(); },
            messageBottom: function () { return invTotalsText(); } },
          { extend: 'csvHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-csv"></i> CSV', exportOptions: exp,
            filename: function () { return 'Invoice-' + INV.id; },
            customize: function (csv) {
              var q = function (t) { return '"' + String(t).replace(/"/g, '""') + '"'; };
              return q(invTitleText()) + '\n' + q(invHeaderText()) + '\n' + csv + '\n' + q(invTotalsText());
            } },
          { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', exportOptions: exp,
            filename: function () { return 'Invoice-' + INV.id; },
            title: function () { return invTitleText(); },
            messageTop: function () { return invHeaderText(); },
            messageBottom: function () { return invTotalsText(); } },
          { extend: 'pdfHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF', exportOptions: exp,
            customize: function (doc) { invoicePdfWatermark(doc); },
            filename: function () { return 'Invoice-' + INV.id; },
            title: function () { return invTitleText(); },
            messageTop: function () { return invHeaderText(); },
            messageBottom: function () { return invTotalsText(); } },
          { text: '<i class="fas fa-print"></i> Print', className: 'btn btn-secondary btn-sm', action: function () { printInvoice(); } }
        ],
        language: { emptyTable: 'No lines' }
      });
      invDT.buttons().container().appendTo('#invBtns');
    }

    function renderInvoice(data) {
      var inv = data.invoice;
      INV.id = inv.invoiceid;
      INV.data = data;

      $('#invoiceModalTitle').text('Invoice #' + inv.invoiceid);
      $('#invFarm').text(CFG.farm);
      if (CFG.logo) {
        $('#invLogo').attr('src', CFG.logo).prop('hidden', false);
        $('#invWatermarkText').prop('hidden', true);
        $('#invWatermark').off('error').on('error', function () {
          $(this).prop('hidden', true);
          $('#invWatermarkText').text(CFG.farm).prop('hidden', false);
        }).attr('src', CFG.logo).prop('hidden', false);
        loadWatermark();
      } else {
        $('#invWatermark').prop('hidden', true);
        $('#invWatermarkText').text(CFG.farm).prop('hidden', false);
      }
      $('#invNo').text(inv.invoiceid);
      $('#invDate').text(inv.invoicedate);
      $('#invCustomer').text(inv.customername);
      $('#invRef').text(inv.reference || '-');
      $('#invContact').text(inv.primarycontact || '-');
      $('#invAddress').text(inv.address || '-');
      $('#invNote').text(inv.note || '-');

      if (!invDT) { initInvoiceTable(); }
      var rows = $.map(data.lines, function (l, i) {
        return { n: i + 1, name: l.name, type: l.type, quantity: l.quantity, priceeach: l.priceeach, linetotal: l.linetotal };
      });
      invDT.clear().rows.add(rows).draw(false);

      var credit = toMinorSigned(inv.credit) > 0n;
      $('#invTotal').text(moneyS(inv.total));
      $('#invReturned').text(moneyS(inv.returned));
      $('#invNet').text(moneyS(inv.net));
      $('#invPaid').text(moneyS(inv.paid));
      $('#invRefunded').text(moneyS(inv.refunded));
      $('#invBalLabel').text(credit ? 'Credit' : 'Balance due');
      $('#invBalance').text(moneyS(credit ? inv.credit : inv.balance));
      $('#invStatus').text(inv.status)
        .removeClass('st-active st-soon st-expired')
        .addClass(inv.status === 'Paid' ? 'st-active' : (inv.status === 'Partial' ? 'st-soon' : 'st-expired'));

      var h = '';
      $.each(data.returns, function (i, r) {
        var items = $.map(r.items, function (x) { return fmtInt(x.quantity) + ' x ' + esc(x.name); }).join(', ');
        h += '<li><strong>Return #' + Number(r.returnid) + '</strong> on ' + esc(r.returndate) + ': ' + items + ' (value ' + esc(moneyS(r.totalamount)) + ')' + (r.note ? ' - ' + esc(r.note) : '') + '</li>';
      });
      $.each(data.refunds, function (i, r) {
        h += '<li><strong>Refund #' + Number(r.refundid) + '</strong> on ' + esc(r.refunddate) + ': ' + esc(moneyS(r.amount)) +
             (r.account ? ' from ' + esc(r.account) : '') + (Number(r.returnid) > 0 ? ' (return #' + Number(r.returnid) + ')' : '') + (r.note ? ' - ' + esc(r.note) : '') + '</li>';
      });
      $('#invHistory').html(h || '<li>No returns or refunds.</li>');

      var noRet = Number(inv.returnable) <= 0;
      var paid = toMinorSigned(inv.paid);
      var noRef = toMinorSigned(inv.refundable) <= 0n;
      $('#btnInvReturn').prop('disabled', noRet);
      $('#btnInvRefund').prop('disabled', noRef);
      var help = [];
      if (noRet) { help.push('Nothing can be returned: every animal of this invoice was already returned.'); }
      if (noRef) { help.push(paid <= 0n ? 'Nothing can be refunded: nothing was paid on this invoice.' : 'Nothing can be refunded: the paid amount was already refunded.'); }
      $('#invActionHelp').text(help.join(' '));
    }

    function openInvoice(id, back) {
      if (invLoading) { return; }
      invLoading = true;
      api({ action: 'saleget', invoiceid: id }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        INVBACK = back || '';
        renderInvoice(res.data);
        gotoModal('#invoiceModal');
      }).always(function () { invLoading = false; });
    }

    $('#invoiceModal').on('hidden.bs.modal', function () {
      if (navigating) { return; }
      $('body').removeClass('invoice-open');
      var b = INVBACK;
      INVBACK = '';
      if (b) { $(b).modal('show'); }
    });
    $('#btnInvEdit').on('click', function () { openSaleEdit(INV.id, '#invoiceModal'); });
    $('#invoiceModal').on('show.bs.modal', function () { $('#btnInvEdit').attr('aria-label', 'Edit invoice #' + INV.id); });
    $('#btnInvReturn').on('click', function () { openReturn(INV.id, '#invoiceModal'); });
    $('#btnInvRefund').on('click', function () { openRefund(INV.id, '#invoiceModal'); });
    $('#btnInvDelete').on('click', function () { askInvoiceDelete(INV.id, INV.data ? INV.data.invoice.customername : '', '#invoiceModal'); });

    /* ---------- Delete invoice ---------- */
    var delInv = { id: 0, back: '', done: false, busy: false };

    function askInvoiceDelete(id, name, back) {
      delInv = { id: id, back: back || '', done: false, busy: false };
      $('#idInvNo').text('#' + id);
      $('#idInvCustomer').text(name || '');
      gotoModal('#invDeleteModal');
    }

    $('#invDeleteModal').on('hidden.bs.modal', function () {
      if (navigating) { return; }
      var t = delInv.back;
      if (delInv.done && t === '#invoiceModal') { t = INVBACK; INVBACK = ''; }
      delInv.id = 0;
      if (t) { $(t).modal('show'); }
    });

    $('#btnConfirmInvDelete').on('click', function () {
      if (delInv.busy || !delInv.id) { return; }
      delInv.busy = true;
      var $btn = $(this).prop('disabled', true);
      api({ action: 'invoicedelete', invoiceid: delInv.id }).done(function (res) {
        if (res.success) {
          delInv.done = true;
          toastr.success(res.message);
          afterChange();
        } else if (res.blocked) {
          toastr.warning(res.message);
        } else {
          toastr.error(res.message);
        }
        $('#invDeleteModal').modal('hide');
      }).fail(function () {
        $('#invDeleteModal').modal('hide');
      }).always(function () {
        delInv.busy = false;
        $btn.prop('disabled', false);
      });
    });
</script>

<!-- ===================== Make Return JavaScript (RL / RINV, BigInt money, no floats) ===================== -->
<script nonce="<?= $n ?>">
    var RL = { lines: [] };   // livestock lines of the invoice
    var RINV = null;          // invoice payload (see dt_sale_row)
    var reBack = '';
    var reSaving = false;
    var reOpening = false;

    var RE_FIELDS = {
      returndate: ['#reDate', '#reDateFb'],
      note:       ['#reNote', '#reNoteFb']
    };
    var RE_DEFAULTS = {};
    $.each(RE_FIELDS, function (key, pair) { RE_DEFAULTS[key] = $(pair[1]).text(); });

    function reResetField(key) {
      $(RE_FIELDS[key][0]).removeClass('is-invalid');
      $(RE_FIELDS[key][1]).text(RE_DEFAULTS[key]);
    }
    function reResetLine($c) {
      $c.removeClass('is-invalid');
      $c.siblings('.invalid-feedback').each(function () { $(this).text($(this).attr('data-default') || ''); });
    }
    function reClearInvalid() {
      $.each(RE_FIELDS, function (key) { reResetField(key); });
      $('#reLinesBody .re-qty').each(function () { reResetLine($(this)); });
      $('#reLinesFb').prop('hidden', true);
    }
    function reMark(key, message) {
      if (message) { $(RE_FIELDS[key][1]).text(message); }
      $(RE_FIELDS[key][0]).addClass('is-invalid').trigger('focus');
    }
    function reMarkLine(n, message) {
      var $c = $('#reLinesBody tr.line-row').eq(n - 1).find('.re-qty');
      if (!$c.length) { return false; }
      if (message) { $c.siblings('.invalid-feedback').text(message); }
      $c.addClass('is-invalid').trigger('focus');
      return true;
    }
    function reShowServerError(field, message) {
      if (field && RE_FIELDS[field]) { reMark(field, message); return; }
      var m = /^lines:(\d+):quantity$/.exec(field || '');
      if (m && reMarkLine(parseInt(m[1], 10), message)) { return; }
      if (field === 'lines' || m) { $('#reLinesFb').text(message).prop('hidden', false); }
    }

    function reLineHtml(l, n) {
      var max = Number(l.returnable);
      return '<tr class="line-row" data-itemid="' + Number(l.invoiceitemid) + '" data-price="' + esc(l.priceeach) + '" data-max="' + max + '">' +
        '<td>' + esc(l.name + ' (' + l.type + ')') + '</td>' +
        '<td class="num-cell">' + fmtInt(l.quantity) + '</td>' +
        '<td class="num-cell">' + fmtInt(l.returnedqty) + '</td>' +
        '<td class="num-cell">' + fmtInt(max) + '</td>' +
        '<td class="w-qty"><input type="number" class="form-control re-qty" min="0" max="' + max + '" step="1" inputmode="numeric" value="0"' + (max <= 0 ? ' disabled' : '') + ' aria-describedby="reQtyFb' + n + '">' +
          '<div class="invalid-feedback" id="reQtyFb' + n + '" data-default="Quantity must be a whole number from 0 to ' + max + '.">Quantity must be a whole number from 0 to ' + max + '.</div></td>' +
        '<td class="w-price num-cell">' + esc(moneyS(l.priceeach)) + '</td>' +
        '<td class="w-total ln-total-cell"><output class="re-total">$0.00</output></td>' +
        '</tr>';
    }

    function reRecalc() {
      var total = 0n;
      $('#reLinesBody tr.line-row').each(function () {
        var $tr = $(this);
        var q = $.trim($tr.find('.re-qty').val());
        var t = 0n;
        if (RE_QTY.test(q)) { t = BigInt(q) * toMinor($tr.attr('data-price'), 2); }
        $tr.find('.re-total').text(minorMoney(t));
        total += t;
      });
      $('#reFootReturn').text(minorMoney(total));
      $('#reFootNet').text(minorMoney(toMinorSigned(RINV.net) - total));
    }

    $('#reLinesBody').on('input', '.re-qty', function () {
      reResetLine($(this));
      $('#reLinesFb').prop('hidden', true);
      reRecalc();
    });
    $('#reDate, #reNote').on('input change', function () {
      var id = '#' + this.id;
      $.each(RE_FIELDS, function (key, pair) { if (pair[0] === id) { reResetField(key); } });
    });

    function openReturn(invoiceId, back) {
      if (reOpening) { return; }
      reOpening = true;
      api({ action: 'saleget', invoiceid: invoiceId }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        var d = res.data;
        if (Number(d.invoice.returnable) <= 0) { toastr.warning('Nothing can be returned: every animal of this invoice was already returned.'); return; }
        RINV = d.invoice;
        RL.lines = $.grep(d.lines, function (l) { return l.itemtype === 'Livestock'; });
        reBack = back || '';
        reSaving = false;

        $('#returnForm')[0].reset();
        reClearInvalid();
        $('#reInfo').text('Invoice #' + RINV.invoiceid + ' of ' + RINV.customername + ' (' + RINV.invoicedate + '). Net total ' + moneyS(RINV.net) + '.');
        var today = ymd(new Date());
        $('#reDate').attr('min', RINV.invoicedate).val(today < RINV.invoicedate ? RINV.invoicedate : today);
        var h = '';
        $.each(RL.lines, function (i, l) { h += reLineHtml(l, i + 1); });
        $('#reLinesBody').html(h);
        $('#btnSaveReturn').prop('disabled', false);
        reRecalc();
        gotoModal('#returnModal');
      }).always(function () { reOpening = false; });
    }

    $('#returnModal').on('shown.bs.modal', function () { $('#reLinesBody .re-qty:enabled').first().trigger('focus'); });
    $('#returnModal').on('hidden.bs.modal', function () {
      if (navigating) { return; }
      var b = reBack;
      reBack = '';
      if (b) { $(b).modal('show'); }
    });

    /* ---------- Client validation (the server repeats every rule) ---------- */
    function reValidate() {
      reClearInvalid();
      var date = $.trim($('#reDate').val());
      if (!realDate(date) || date < RINV.invoicedate) { reMark('returndate', null); return false; }
      var any = false, ok = true;
      $('#reLinesBody tr.line-row').each(function (i) {
        var $tr = $(this), q = $.trim($tr.find('.re-qty').val()), max = Number($tr.attr('data-max'));
        if (!RE_QTY.test(q) || Number(q) > max) { reMarkLine(i + 1, null); ok = false; return false; }
        if (Number(q) > 0) { any = true; }
      });
      if (!ok) { return false; }
      if (!any) { $('#reLinesFb').text('Enter a quantity to return on at least one line.').prop('hidden', false); return false; }
      return true;
    }

    /* ---------- Save return: afterwards go back to the invoice or the sales list, refreshed ---------- */
    $('#returnForm').on('submit', function (e) {
      e.preventDefault();
      if (reSaving || !reValidate()) { return; }
      var lines = [];
      $('#reLinesBody tr.line-row').each(function () {
        lines.push({ invoiceitemid: $(this).attr('data-itemid'), quantity: $.trim($(this).find('.re-qty').val()) });
      });
      var ok = false;
      reSaving = true;
      $('#btnSaveReturn').prop('disabled', true);
      api({
        action: 'returnsave',
        invoiceid: RINV.invoiceid,
        returndate: $.trim($('#reDate').val()),
        note: $.trim($('#reNote').val()),
        lines: JSON.stringify(lines)
      }).done(function (res) {
        if (res.success) {
          ok = true;
          toastr.success(res.message);
          afterChange();
          var b = reBack;
          reBack = '';
          if (b === '#invoiceModal') { openInvoice(RINV.invoiceid, INVBACK); } else if (b) { gotoModal(b); } else { $('#returnModal').modal('hide'); }
          return;
        }
        reShowServerError(res.field, res.message);
        toastr.error(res.message);
      }).always(function () {
        if (!ok) { reSaving = false; $('#btnSaveReturn').prop('disabled', false); }
      });
    });
</script>

<!-- ===================== Make Refund JavaScript (RFD, BigInt money, no floats) ===================== -->
<script nonce="<?= $n ?>">
    var RFD = { invoice: null, returns: [], accounts: [] };
    var RFACC = {};
    var rfBack = '';
    var rfSaving = false;
    var rfOpening = false;
    var rfBlocked = false;
    var rfFlagged = false;

    var RF_FIELDS = {
      refunddate: ['#rfDate',    '#rfDateFb'],
      returnid:   ['#rfReturn',  '#rfReturnFb'],
      amount:     ['#rfAmount',  '#rfAmountFb'],
      accountid:  ['#rfAccount', '#rfAccountFb'],
      note:       ['#rfNote',    '#rfNoteFb']
    };
    var RF_DEFAULTS = {};
    $.each(RF_FIELDS, function (key, pair) { RF_DEFAULTS[key] = $(pair[1]).text(); });

    function rfResetField(key) {
      $(RF_FIELDS[key][0]).removeClass('is-invalid');
      $(RF_FIELDS[key][1]).text(RF_DEFAULTS[key]);
    }
    function rfClearInvalid() {
      $.each(RF_FIELDS, function (key) { rfResetField(key); });
      rfFlagged = false;
    }
    function rfMark(key, message) {
      if (message) { $(RF_FIELDS[key][1]).text(message); }
      $(RF_FIELDS[key][0]).addClass('is-invalid').trigger('focus');
    }
    function rfShowServerError(field, message) {
      if (field && RF_FIELDS[field]) { rfMark(field, message); }
    }

    // Message for an amount that breaks a rule the browser can check (empty text when the amount is fine)
    function rfAmountMessage(amount) {
      if (amount <= 0n) { return ''; }
      var refundable = toMinorSigned(RFD.invoice.refundable);
      if (amount > refundable) { return 'Refund cannot be more than ' + minorMoney(refundable) + ' (paid minus refunds already made).'; }
      var acc = String($('#rfAccount').val() || '');
      if (acc && RFACC[acc] && amount > RFACC[acc].balance) {
        return 'Insufficient balance in ' + RFACC[acc].label + ': available ' + minorMoney(RFACC[acc].balance) + ', required ' + minorMoney(amount) + '.';
      }
      return '';
    }

    function rfRecalc() {
      var raw = $.trim($('#rfAmount').val());
      var amount = RE_PAID.test(raw) ? toMinor(raw, 2) : 0n;
      var refundable = toMinorSigned(RFD.invoice.refundable);
      var left = refundable - amount;
      $('#rfFootAmount').text(minorMoney(amount));
      $('#rfFootLeft').text(minorMoney(left < 0n ? 0n : left));
      $('#rfAmountHelp').text('Left to refund: ' + minorMoney(refundable) + ' (paid minus refunds already made).');

      var acc = String($('#rfAccount').val() || '');
      $('#rfAccountHelp').text(acc && RFACC[acc] ? 'Available balance: ' + minorMoney(RFACC[acc].balance) : '');

      var msg = rfAmountMessage(amount);
      rfBlocked = msg !== '';
      if (msg) {
        $('#rfAmount').addClass('is-invalid');
        $('#rfAmountFb').text(msg);
      } else if (rfFlagged) {
        $('#rfAmount').removeClass('is-invalid');
        $('#rfAmountFb').text(RF_DEFAULTS.amount);
      }
      rfFlagged = rfBlocked;
      $('#btnSaveRefund').prop('disabled', rfBlocked || rfSaving);
    }

    $('#rfDate, #rfNote').on('input change', function () {
      var id = '#' + this.id;
      $.each(RF_FIELDS, function (key, pair) { if (pair[0] === id) { rfResetField(key); } });
    });
    $('#rfReturn').on('change', function () { rfResetField('returnid'); });
    $('#rfAmount').on('input', function () { rfResetField('amount'); rfRecalc(); });
    $('#rfAccount').on('change', function () { rfResetField('accountid'); rfRecalc(); });
    $('#refundModal').on('shown.bs.modal', function () { $('#rfAmount').trigger('focus'); });
    $('#refundModal').on('hidden.bs.modal', function () {
      if (navigating) { return; }
      var b = rfBack;
      rfBack = '';
      if (b) { $(b).modal('show'); }
    });

    /* ---------- Open the modal ---------- */
    function openRefund(invoiceId, back) {
      if (rfOpening) { return; }
      rfOpening = true;
      api({ action: 'refundlookups', invoiceid: invoiceId }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        RFD = res.data;
        if (toMinorSigned(RFD.invoice.refundable) <= 0n) { toastr.warning('Nothing can be refunded on this invoice.'); return; }
        rfBack = back || '';
        rfSaving = false;
        RFACC = {};
        $.each(RFD.accounts, function (i, r) { RFACC[String(r.accountid)] = { balance: toMinorSigned(r.balance), label: r.code + ' ' + r.accountname }; });

        $('#refundForm')[0].reset();
        rfClearInvalid();
        $('#rfInfo').text('Invoice #' + RFD.invoice.invoiceid + ' of ' + RFD.invoice.customername + ' (' + RFD.invoice.invoicedate + '). Paid ' + moneyS(RFD.invoice.paid) + ', refunded ' + moneyS(RFD.invoice.refunded) + '.');
        var today = ymd(new Date());
        $('#rfDate').attr('min', RFD.invoice.invoicedate).val(today < RFD.invoice.invoicedate ? RFD.invoice.invoicedate : today);

        var r = '<option value="0">No return</option>';
        $.each(RFD.returns, function (i, x) { r += '<option value="' + Number(x.returnid) + '">' + esc('Return #' + x.returnid + ' (' + x.returndate + ', ' + moneyS(x.totalamount) + ')') + '</option>'; });
        $('#rfReturn').html(r);
        var a = '<option value="">Select account</option>';
        $.each(RFD.accounts, function (i, x) { a += '<option value="' + Number(x.accountid) + '">' + esc(x.code + ' ' + x.accountname) + '</option>'; });
        $('#rfAccount').html(a);

        rfRecalc();
        gotoModal('#refundModal');
      }).always(function () { rfOpening = false; });
    }

    /* ---------- Client validation (the server repeats every rule) ---------- */
    function rfValidate() {
      rfClearInvalid();
      var date = $.trim($('#rfDate').val());
      if (!realDate(date) || date < RFD.invoice.invoicedate) { rfMark('refunddate', null); return false; }
      var raw = $.trim($('#rfAmount').val());
      if (!RE_PAID.test(raw) || toMinor(raw, 2) <= 0n) { rfMark('amount', null); return false; }
      if (!$('#rfAccount').val()) { rfMark('accountid', null); return false; }
      var msg = rfAmountMessage(toMinor(raw, 2));
      if (msg) { rfFlagged = true; rfMark('amount', msg); return false; }
      return true;
    }

    /* ---------- Save refund: afterwards go back to the invoice or the sales list, refreshed ---------- */
    $('#refundForm').on('submit', function (e) {
      e.preventDefault();
      if (rfSaving || !rfValidate()) { return; }
      var ok = false;
      rfSaving = true;
      $('#btnSaveRefund').prop('disabled', true);
      api({
        action: 'refundsave',
        invoiceid: RFD.invoice.invoiceid,
        refunddate: $.trim($('#rfDate').val()),
        returnid: $('#rfReturn').val() || 0,
        amount: $.trim($('#rfAmount').val()),
        accountid: $('#rfAccount').val() || 0,
        note: $.trim($('#rfNote').val())
      }).done(function (res) {
        if (res.success) {
          ok = true;
          toastr.success(res.message);
          afterChange();
          var b = rfBack;
          rfBack = '';
          if (b === '#invoiceModal') { openInvoice(RFD.invoice.invoiceid, INVBACK); } else if (b) { gotoModal(b); } else { $('#refundModal').modal('hide'); }
          return;
        }
        if (res.field === 'amount' && /^Insufficient/.test(res.message || '')) { rfFlagged = true; }
        rfShowServerError(res.field, res.message);
        toastr.error(res.message);
      }).always(function () {
        if (!ok) { rfSaving = false; rfRecalc(); }
      });
    });
</script>

<!-- ===================== Purchases: None supplier, edit, list, view, delete (BigInt money, no floats) ===================== -->
<script nonce="<?= $n ?>">
    var puEditId = 0, puBack = '', puManual = false, PVBACK = '';
    var NONE_NAME = <?= json_encode(BF_NO_SUPPLIER_NAME, $jsonFlags) ?>;

    /* ---------- Shared helpers for the quotation and purchase view modals ---------- */
    function printDoc(cls) {
      var done = function () {
        $('body').removeClass(cls);
        window.removeEventListener('afterprint', done);
      };
      window.addEventListener('afterprint', done);
      $('body').addClass(cls);
      window.print();
    }

    // Logo, farm name and watermark of a view modal (px = "qv" or "pv"), same behavior as the invoice
    function docBrand(px) {
      $('#' + px + 'Farm').text(CFG.farm);
      if (CFG.logo) {
        $('#' + px + 'Logo').attr('src', CFG.logo).prop('hidden', false);
        $('#' + px + 'WatermarkText').prop('hidden', true);
        $('#' + px + 'Watermark').off('error').on('error', function () {
          $(this).prop('hidden', true);
          $('#' + px + 'WatermarkText').text(CFG.farm).prop('hidden', false);
        }).attr('src', CFG.logo).prop('hidden', false);
        loadWatermark();
      } else {
        $('#' + px + 'Watermark').prop('hidden', true);
        $('#' + px + 'WatermarkText').text(CFG.farm).prop('hidden', false);
      }
    }

    // Lines table with the 5 export buttons; ctx = { title, top, bottom, file, printClass } (functions return text)
    function initDocLines(sel, btns, ctx) {
      var exp = { columns: ':visible' };
      var priceKey = ctx.priceKey || 'priceeach', totalKey = ctx.totalKey || 'linetotal';
      var dt = $(sel).DataTable({
        data: [], paging: false, searching: false, info: false, ordering: false, autoWidth: false,
        dom: 'Bt',
        columns: [
          { data: 'n' },
          { data: 'name', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          { data: 'type', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          { data: 'quantity', className: 'text-right', render: function (d, type) { return type === 'display' ? (/^\d+$/.test(String(d)) ? fmtInt(d) : esc(d)) : d; } },
          { data: priceKey, className: 'text-right', render: function (d) { return moneyS(d); } },
          { data: totalKey, className: 'text-right', render: function (d) { return moneyS(d); } }
        ],
        buttons: [
          { extend: 'copyHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-copy"></i> Copy', exportOptions: exp,
            title: ctx.title, messageTop: ctx.top, messageBottom: ctx.bottom },
          { extend: 'csvHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-csv"></i> CSV', exportOptions: exp,
            filename: ctx.file,
            customize: function (csv) {
              var q = function (t) { return '"' + String(t).replace(/"/g, '""') + '"'; };
              return q(ctx.title()) + '\n' + q(ctx.top()) + '\n' + csv + '\n' + q(ctx.bottom());
            } },
          { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', exportOptions: exp,
            filename: ctx.file, title: ctx.title, messageTop: ctx.top, messageBottom: ctx.bottom },
          { extend: 'pdfHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF', exportOptions: exp,
            customize: function (doc) { invoicePdfWatermark(doc); },
            filename: ctx.file, title: ctx.title, messageTop: ctx.top, messageBottom: ctx.bottom },
          { text: '<i class="fas fa-print"></i> Print', className: 'btn btn-secondary btn-sm', action: function () { printDoc(ctx.printClass); } }
        ],
        language: { emptyTable: 'No lines' }
      });
      dt.buttons().container().appendTo(btns);
      return dt;
    }

    function initDocLines_OLD(sel, btns, ctx) {
      var exp = { columns: ':visible' };
      var dt = $(sel).DataTable({
        data: [], paging: false, searching: false, info: false, ordering: false, autoWidth: false,
        dom: 'Bt',
        columns: [
          { data: 'n' },
          { data: 'name', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          { data: 'type', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          { data: 'quantity', className: 'text-right', render: function (d, type) { return type === 'display' ? (/^\d+$/.test(String(d)) ? fmtInt(d) : esc(d)) : d; } },
          { data: 'priceeach', className: 'text-right', render: function (d) { return moneyS(d); } },
          { data: 'linetotal', className: 'text-right', render: function (d) { return moneyS(d); } }
        ],
        buttons: [
          { extend: 'copyHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-copy"></i> Copy', exportOptions: exp,
            title: ctx.title, messageTop: ctx.top, messageBottom: ctx.bottom },
          { extend: 'csvHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-csv"></i> CSV', exportOptions: exp,
            filename: ctx.file,
            customize: function (csv) {
              var q = function (t) { return '"' + String(t).replace(/"/g, '""') + '"'; };
              return q(ctx.title()) + '\n' + q(ctx.top()) + '\n' + csv + '\n' + q(ctx.bottom());
            } },
          { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', exportOptions: exp,
            filename: ctx.file, title: ctx.title, messageTop: ctx.top, messageBottom: ctx.bottom },
          { extend: 'pdfHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF', exportOptions: exp,
            customize: function (doc) { invoicePdfWatermark(doc); },
            filename: ctx.file, title: ctx.title, messageTop: ctx.top, messageBottom: ctx.bottom },
          { text: '<i class="fas fa-print"></i> Print', className: 'btn btn-secondary btn-sm', action: function () { printDoc(ctx.printClass); } }
        ],
        language: { emptyTable: 'No lines' }
      });
      dt.buttons().container().appendTo(btns);
      return dt;
    }

    function statusCls(s) { return s === 'Paid' ? 'st-active' : (s === 'Partial' ? 'st-soon' : 'st-expired'); }

    /* ---------- afterChange: also reloads the purchases list and the customer position ---------- */
    function afterChange() {
      table.ajax.reload(null, false);
      if (salesDT) { salesDT.ajax.reload(null, false); }
      if (purchasesDT) { purchasesDT.ajax.reload(null, false); }
      if (typeof saRefreshLookups === 'function') { saRefreshLookups(); }
      if (typeof puRefreshLookups === 'function') { puRefreshLookups(); }
      if (typeof cpRefresh === 'function') { cpRefresh(); }
    }

    /* ---------- Purchase modal: None supplier, edit mode ---------- */
    function puFillSelects() {
      var s = '<option value="">Select supplier</option><option value="none">None (no supplier)</option>';
      $.each(PL.suppliers || [], function (i, r) { s += '<option value="' + Number(r.supplierid) + '">' + esc(r.name) + '</option>'; });
      $('#puSupplier').html(s);

      var l = '<option value="">Select livestock</option>';
      $.each(PL.livestock || [], function (i, r) { l += '<option value="' + Number(r.livestockid) + '">' + esc(r.name + ' (' + r.type + (r.stage ? ', ' + r.stage : '') + ')') + '</option>'; });
      $('#puLivestock').html(l);

      var a = '<option value="">Select account</option>';
      $.each(PL.accounts || [], function (i, r) { a += '<option value="' + Number(r.accountid) + '">' + esc(r.code + ' ' + r.accountname) + '</option>'; });
      $('#puAccount').html(a);

      indexPurchaseLookups();
    }

    function puSupplierHelp() {
      $('#puSupplierHelp').text($('#puSupplier').val() === 'none' ? 'A purchase without a supplier must be paid in full.' : '');
    }
    $('#puSupplier').on('change', puSupplierHelp);

    // Payments entered on the Payments page keep their amount: no balance check then
    function puBalanceMessage(paid) {
      if (puManual) { return ''; }
      var acc = String($('#puAccount').val() || '');
      var avail = puAvailableMinor();
      if (paid <= 0n || avail === null || paid <= avail) { return ''; }
      return 'Insufficient balance in ' + PACC[acc].label + ': available ' + minorMoney(avail) + ', required ' + minorMoney(paid) + '.';
    }

    // Fresh stock and balances; in edit mode the edit lookups keep the old payment and the old animals out of the numbers
    function puRefreshLookups() {
      var edit = puEditId > 0 && $('#purchaseModal').hasClass('show');
      var req = edit ? { action: 'purchaseeditlookups', purchaseid: puEditId } : { action: 'purchaselookups' };
      return api(req).done(function (res) {
        if (res.success) {
          PL.suppliers = res.data.suppliers; PL.livestock = res.data.livestock; PL.accounts = res.data.accounts;
          indexPurchaseLookups();
          puRecalc();
        }
      });
    }

    function showPurchaseModal(livestockId) {
      puEditId = 0; puBack = ''; puManual = false;
      $('#purchaseForm')[0].reset();
      puClearInvalid();
      puFillSelects();
      puSaving = false;
      $('#purchaseModalTitle').text('Purchase Livestock');
      $('#puPaid, #puAccount').prop('disabled', false);
      $('#puDate').val(ymd(new Date()));
      $('#puPurchaseCost').val('0'); $('#pupriceeach').val('0'); puPriceTouched = false;
      $('#puPaid').val('0');
      if (livestockId && PLIVE[String(livestockId)]) { $('#puLivestock').val(String(livestockId)); $('#pupriceeach').val(puPriceOf(livestockId)); }
      puSupplierHelp();
      puRecalc();
      $('#purchaseModal').modal('show');
    }

    function puValidate() {
      puClearInvalid();

      var sup = String($('#puSupplier').val() || '');
      if (!sup) { puMark('supplierid', null); return false; }

      var date = $.trim($('#puDate').val());
      if (!realDate(date)) { puMark('purchasedate', null); return false; }

      var lid = String($('#puLivestock').val() || '');
      if (!lid) { puMark('livestockid', null); return false; }

      var qty = $.trim($('#puQty').val());
      if (!(RE_QTY.test(qty) && /[1-9]/.test(qty))) { puMark('quantity', 'Quantity must be a whole number greater than 0.'); return false; }
      var a = PLIVE[lid];
      if (a && a.currentstock + Number(qty) > CFG.maxStock) {
        puMark('quantity', 'Cannot purchase: ' + a.name + ' stock would exceed ' + fmtInt(CFG.maxStock) + '.');
        return false;
      }

      var cost = $.trim($('#puPurchaseCost').val());
      if (!RE_PAID.test(cost)) { puMark('purchasecost', null); return false; }
      var costM = toMinor(cost, 2);
      if (!puCalcOk) { puMark('purchasecost', puCalcMsg || 'Cost Each is still being calculated. Please wait.'); return false; } if (false) {
        puCostFlagged = true;
        puMark('purchasecost', 'Cost each is too large (maximum 9,999,999.99). Check the purchase cost and the quantity.');
        return false;
      }

      var priceEach = $.trim($('#pupriceeach').val());
      if (!RE_PRICE.test(priceEach)) { puMark('priceeach', null); return false; }

      var paidRaw = $.trim($('#puPaid').val()) || '0';
      if (!RE_PAID.test(paidRaw)) { puMark('paidamount', null); return false; }
      var paid = toMinor(paidRaw, 2);
      if (paid > costM) { puMark('paidamount', 'Paid amount cannot be more than the purchase total.'); return false; }
      if (sup === 'none' && paid !== costM) { puMark('paidamount', 'A purchase without a supplier must be paid in full.'); return false; }
      if (paid > 0n && !$('#puAccount').val()) { puMark('paidfromaccountid', null); return false; }
      var balMsg = puBalanceMessage(paid);
      if (balMsg) { puBalanceFlagged = true; puMark('paidamount', balMsg); return false; }
      return true;
    }

    function puValidate_OLD() {
      puClearInvalid();

      var sup = String($('#puSupplier').val() || '');
      if (!sup) { puMark('supplierid', null); return false; }

      var date = $.trim($('#puDate').val());
      if (!realDate(date)) { puMark('purchasedate', null); return false; }

      var lid = String($('#puLivestock').val() || '');
      if (!lid) { puMark('livestockid', null); return false; }

      var qty = $.trim($('#puQty').val());
      if (!(RE_QTY.test(qty) && /[1-9]/.test(qty))) { puMark('quantity', 'Quantity must be a whole number greater than 0.'); return false; }
      var a = PLIVE[lid];
      if (a && a.currentstock + Number(qty) > CFG.maxStock) {
        puMark('quantity', 'Cannot purchase: ' + a.name + ' stock would exceed ' + fmtInt(CFG.maxStock) + '.');
        return false;
      }

      var price = $.trim($('#puPrice').val());
      if (!RE_PRICE.test(price)) { puMark('priceeach', null); return false; }

      var total = BigInt(qty) * toMinor(price, 2);
      if (total > MAX_TOTAL) { puMark('quantity', 'The purchase total is too large.'); return false; }

      var paidRaw = $.trim($('#puPaid').val()) || '0';
      if (!RE_PAID.test(paidRaw)) { puMark('paidamount', null); return false; }
      var paid = toMinor(paidRaw, 2);
      if (paid > total) { puMark('paidamount', 'Paid amount cannot be more than the total.'); return false; }
      if (sup === 'none' && paid !== total) { puMark('paidamount', 'A purchase without a supplier must be paid in full.'); return false; }
      if (paid > 0n && !$('#puAccount').val()) { puMark('paidfromaccountid', null); return false; }
      var balMsg = puBalanceMessage(paid);
      if (balMsg) { puBalanceFlagged = true; puMark('paidamount', balMsg); return false; }
      return true;
    }

    // Replaces the old submit handler: new purchase or edit, then the purchase view opens
    $('#purchaseForm').off('submit').on('submit', function (e) {
      e.preventDefault();
      if (puSaving || !puValidate()) { return; }

      var data = {
        action: puEditId ? 'purchaseupdate' : 'purchasesave',
        supplierid: $('#puSupplier').val(),
        purchasedate: $.trim($('#puDate').val()),
        reference: $.trim($('#puRef').val()),
        livestockid: $('#puLivestock').val(),
        quantity: $.trim($('#puQty').val()),
        purchasecost: $.trim($('#puPurchaseCost').val()),
        priceeach: $.trim($('#pupriceeach').val()),
        paidamount: $.trim($('#puPaid').val()) || '0',
        paidfromaccountid: $('#puAccount').val() || 0,
        note: $.trim($('#puNote').val())
      };
      if (puEditId) { data.purchaseid = puEditId; }

      var ok = false;
      puSaving = true;
      $('#btnSavePurchase').prop('disabled', true);
      api(data).done(function (res) {
        if (res.success) {
          ok = true;
          toastr.success(res.message);
          var back = puBack;
          puBack = '';
          afterChange();
          openPurchaseView(res.purchaseid, back === '#purchaseViewModal' ? PVBACK : back);
          return;
        }
        if (res.field === 'paidamount' && /^Insufficient/.test(res.message || '')) { puBalanceFlagged = true; }
        puShowServerError(res.field, res.message);
        toastr.error(res.message);
        if (res.field === 'paidamount' || res.field === 'quantity') { puRefreshLookups(); }
      }).always(function () {
        puSaving = false;
        if (ok) { $('#btnSavePurchase').prop('disabled', true); } else { puRecalc(); }
      });
    });

    function openPurchaseEdit(id, back) {
      if (puOpening) { return; }
      puOpening = true;
      api({ action: 'purchaseeditlookups', purchaseid: id }).done(function (res) {
        if (!res.success) { if (res.blocked) { toastr.warning(res.message); } else { toastr.error(res.message); } return; }
        var d = res.data, p = d.purchase;
        PL = { suppliers: d.suppliers, livestock: d.livestock, accounts: d.accounts };
        puEditId = id; puBack = back || ''; puManual = !!d.manual; puSaving = false;
        $('#purchaseForm')[0].reset();
        puClearInvalid();
        puFillSelects();
        $('#purchaseModalTitle').text('Edit Purchase #' + p.purchaseid);
        $('#puSupplier').val(p.nosupplier ? 'none' : String(p.supplierid));
        $('#puDate').val(p.purchasedate);
        $('#puRef').val(p.reference);
        $('#puNote').val(p.note);
        $('#puLivestock').val(String(d.line.livestockid));
        $('#puQty').val(d.line.quantity);
        $('#puPurchaseCost').val(d.line.purchasecost); $('#pupriceeach').val(d.line.priceeach); puPriceTouched = true;
        $('#puPaid').val(p.paid);
        $('#puAccount').val(p.accountid > 0 && PACC[String(p.accountid)] ? String(p.accountid) : '');
        $('#puPaid, #puAccount').prop('disabled', puManual);
        puSupplierHelp();
        puRecalc();
        if (puManual) { toastr.info('The paid amount and account cannot change here: this purchase has payments entered on the Payments page.'); }
        gotoModal('#purchaseModal');
      }).always(function () { puOpening = false; });
    }

    // Closed or cancelled: go back to the modal it was opened from
    $('#purchaseModal').on('hidden.bs.modal', function () {
      if (navigating) { return; }
      var b = puBack;
      puBack = '';
      if (b) { $(b).modal('show'); }
    });

    /* ---------- Purchases list modal ---------- */
    var purchasesDT = null;
    var PEDIT_MSG = 'Edit this purchase in Purchases page';

    function purchasesActions(row) {
      var n = Number(row.purchaseid);
      return '<button type="button" class="btn btn-info act-btn btn-pu-view" data-id="' + n + '" title="View / Print purchase" aria-label="View purchase #' + n + '"><i class="fas fa-file-invoice" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-secondary act-btn btn-pu-edit" data-id="' + n + '"' + (row.editable ? '' : ' disabled') + ' title="' + (row.editable ? 'Edit purchase' : PEDIT_MSG) + '" aria-label="Edit purchase #' + n + '"><i class="fas fa-edit" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-danger act-btn btn-pu-del" data-id="' + n + '"' + (row.deletable ? '' : ' disabled') + ' title="' + (row.deletable ? 'Delete purchase' : PEDIT_MSG) + '" aria-label="Delete purchase #' + n + '"><i class="fas fa-trash" aria-hidden="true"></i></button>';
    }

    function initPurchasesTable() {
      var exp = { columns: [0, 1, 2, 3, 4, 5, 6, 7], orthogonal: 'export' };
      purchasesDT = $('#purchasesTable').DataTable({
        ajax: {
          url: URL_SELF, type: 'POST',
          data: function (d) { d.action = 'purchaseslist'; d.csrf_token = CSRF; },
          cache: false,
          dataSrc: 'data',
          error: function (xhr) { if (window.console) { console.warn('purchases list request failed (HTTP ' + (xhr && xhr.status) + ')'); toastr.error('The purchases list could not be loaded (HTTP ' + (xhr && xhr.status) + ').'); } }
        },
        columns: [
          { data: 'purchaseid' },
          { data: 'purchasedate', className: 'text-nowrap' },
          { data: 'suppliername', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          { data: 'reference', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          moneyCol('total'), moneyCol('paid'), moneyCol('balance'),
          {
            data: 'status',
            render: function (d, type) { return type === 'display' ? '<span class="badge ' + statusCls(d) + '">' + esc(d) + '</span>' : d; }
          },
          { data: null, orderable: false, searchable: false, className: 'text-center text-nowrap', render: function (d, type, row) { return purchasesActions(row); } }
        ],
        order: [[0, 'desc']],
        pageLength: 10,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
        dom: "<'dt-top'<'dt-len'l><'dt-btns'B><'dt-find'f>>" +
             "<'table-scroll'tr>" +
             "<'row mt-2'<'col-md-5'i><'col-md-7'p>>",
        buttons: [
          { extend: 'copyHtml5',  className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-copy"></i> Copy',        title: 'Purchases', exportOptions: exp },
          { extend: 'csvHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-csv"></i> CSV',     filename: 'Purchases', exportOptions: exp },
          { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', title: 'Purchases', filename: 'Purchases', exportOptions: exp },
          { extend: 'pdfHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF',     title: 'Purchases', filename: 'Purchases', orientation: 'landscape', exportOptions: exp },
          { extend: 'print',      className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-print"></i> Print',      title: 'Purchases', exportOptions: exp }
        ],
        language: { search: 'Search:', searchPlaceholder: 'Search purchases...', emptyTable: 'No purchases found' }
      });
    }

    $('#btnPurchases').on('click', function () { $('#purchasesModal').modal('show'); });
    $('#purchasesModal').on('shown.bs.modal', function () {
      if (!purchasesDT) { initPurchasesTable(); return; }
      purchasesDT.ajax.reload(null, false);
      purchasesDT.columns.adjust();
    });
    $('#purchasesTable tbody').on('click', '.btn-pu-view', function () { openPurchaseView(Number($(this).attr('data-id')), '#purchasesModal'); });
    $('#purchasesTable tbody').on('click', '.btn-pu-edit', function () { openPurchaseEdit(Number($(this).attr('data-id')), '#purchasesModal'); });
    $('#purchasesTable tbody').on('click', '.btn-pu-del', function () {
      var d = purchasesDT.row($(this).closest('tr')).data();
      askPurchaseDelete(Number(d.purchaseid), d.suppliername, '#purchasesModal');
    });

    /* ---------- Purchase view modal ---------- */
    var PV = { id: 0, data: null };
    var pvLoading = false;
    var pvDT = null;

    function pvTitleText() { return 'Purchase #' + PV.id + ' - ' + CFG.farm; }
    function pvHeaderText() {
      var p = PV.data.purchase;
      return 'Purchase #' + p.purchaseid + ' | Supplier: ' + p.suppliername + ' | Date: ' + p.purchasedate + (p.reference ? ' | Reference: ' + p.reference : '');
    }
    function pvTotalsText() {
      var p = PV.data.purchase;
      return 'Purchase Cost ' + moneyS(p.total) + ' | Paid ' + moneyS(p.paid) + ' | Balance due ' + moneyS(p.balance) + ' (' + p.status + ')';
    }

    function renderPurchaseView(data) {
      var p = data.purchase;
      PV.id = p.purchaseid;
      PV.data = data;
      $('#purchaseViewTitle').text('Purchase #' + p.purchaseid);
      docBrand('pv');
      $('#pvNo').text(p.purchaseid);
      $('#pvDate').text(p.purchasedate);
      $('#pvSupplier').text(p.suppliername);
      $('#pvRef').text(p.reference || '-');
      $('#pvAccount').text(p.account || '-');
      $('#pvNote').text(p.note || '-');

      if (!pvDT) {
        pvDT = initDocLines('#pvLinesTable', '#pvBtns', {
          title: pvTitleText, top: pvHeaderText, bottom: pvTotalsText,
          file: function () { return 'Purchase-' + PV.id; }, printClass: 'pview-open',
          priceKey: 'costeach', totalKey: 'purchasecost'
        });
      }
      var rows = $.map(data.lines, function (l, i) {
        return { n: i + 1, name: l.name, type: l.type, quantity: l.quantity, costeach: l.costeach, purchasecost: l.purchasecost };
      });
      pvDT.clear().rows.add(rows).draw(false);

      $('#pvTotal').text(moneyS(p.total));
      $('#pvPaid').text(moneyS(p.paid));
      $('#pvBalance').text(moneyS(p.balance));
      $('#pvStatus').text(p.status).removeClass('st-active st-soon st-expired').addClass(statusCls(p.status));

      $('#btnPvEdit').prop('disabled', !p.editable).attr('title', p.editable ? 'Edit purchase' : PEDIT_MSG);
      $('#btnPvDelete').prop('disabled', !p.deletable).attr('title', p.deletable ? 'Delete purchase' : PEDIT_MSG);
      $('#pvActionHelp').text(p.editable && p.deletable ? '' : PEDIT_MSG + '.');
    }

    function renderPurchaseView_OLD(data) {
      var p = data.purchase;
      PV.id = p.purchaseid;
      PV.data = data;
      $('#purchaseViewTitle').text('Purchase #' + p.purchaseid);
      docBrand('pv');
      $('#pvNo').text(p.purchaseid);
      $('#pvDate').text(p.purchasedate);
      $('#pvSupplier').text(p.suppliername);
      $('#pvRef').text(p.reference || '-');
      $('#pvAccount').text(p.account || '-');
      $('#pvNote').text(p.note || '-');

      if (!pvDT) {
        pvDT = initDocLines('#pvLinesTable', '#pvBtns', {
          title: pvTitleText, top: pvHeaderText, bottom: pvTotalsText,
          file: function () { return 'Purchase-' + PV.id; }, printClass: 'pview-open'
        });
      }
      var rows = $.map(data.lines, function (l, i) {
        return { n: i + 1, name: l.name, type: l.type, quantity: l.quantity, priceeach: l.priceeach, linetotal: l.linetotal };
      });
      pvDT.clear().rows.add(rows).draw(false);

      $('#pvTotal').text(moneyS(p.total));
      $('#pvPaid').text(moneyS(p.paid));
      $('#pvBalance').text(moneyS(p.balance));
      $('#pvStatus').text(p.status).removeClass('st-active st-soon st-expired').addClass(statusCls(p.status));

      $('#btnPvEdit').prop('disabled', !p.editable).attr('title', p.editable ? 'Edit purchase' : PEDIT_MSG);
      $('#btnPvDelete').prop('disabled', !p.deletable).attr('title', p.deletable ? 'Delete purchase' : PEDIT_MSG);
      $('#pvActionHelp').text(p.editable && p.deletable ? '' : PEDIT_MSG + '.');
    }

    function openPurchaseView(id, back) {
      if (pvLoading) { return; }
      pvLoading = true;
      api({ action: 'purchaseget', purchaseid: id }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        PVBACK = back || '';
        renderPurchaseView(res.data);
        gotoModal('#purchaseViewModal');
      }).always(function () { pvLoading = false; });
    }

    $('#purchaseViewModal').on('hidden.bs.modal', function () {
      if (navigating) { return; }
      $('body').removeClass('pview-open');
      var b = PVBACK;
      PVBACK = '';
      if (b) { $(b).modal('show'); }
    });
    $('#btnPvEdit').on('click', function () { openPurchaseEdit(PV.id, '#purchaseViewModal'); });
    $('#btnPvDelete').on('click', function () { askPurchaseDelete(PV.id, PV.data ? PV.data.purchase.suppliername : '', '#purchaseViewModal'); });

    /* ---------- Delete purchase ---------- */
    var delPur = { id: 0, back: '', done: false, busy: false };

    function askPurchaseDelete(id, name, back) {
      delPur = { id: id, back: back || '', done: false, busy: false };
      $('#pdNo').text('#' + id);
      $('#pdSupplier').text(name || '');
      gotoModal('#purchaseDeleteModal');
    }

    $('#purchaseDeleteModal').on('hidden.bs.modal', function () {
      if (navigating) { return; }
      var t = delPur.back;
      if (delPur.done && t === '#purchaseViewModal') { t = PVBACK; PVBACK = ''; }
      delPur.id = 0;
      if (t) { $(t).modal('show'); }
    });

    $('#btnConfirmPDelete').on('click', function () {
      if (delPur.busy || !delPur.id) { return; }
      delPur.busy = true;
      var $btn = $(this).prop('disabled', true);
      api({ action: 'purchasedelete', purchaseid: delPur.id }).done(function (res) {
        if (res.success) {
          delPur.done = true;
          toastr.success(res.message);
          afterChange();
        } else if (res.blocked) {
          toastr.warning(res.message);
        } else {
          toastr.error(res.message);
        }
        $('#purchaseDeleteModal').modal('hide');
      }).fail(function () {
        $('#purchaseDeleteModal').modal('hide');
      }).always(function () {
        delPur.busy = false;
        $btn.prop('disabled', false);
      });
    });
</script>

<!-- ===================== Purchase with many lines (Add line) + quick add: supplier, livestock ===================== -->
<script nonce="<?= $n ?>">
    /* ---------- Header fields (lines have their own keys) ---------- */
    var PU_FIELDS = {
      supplierid:        ['#puSupplier', '#puSupplierFb'],
      purchasedate:      ['#puDate',     '#puDateFb'],
      reference:         ['#puRef',      '#puRefFb'],
      paidamount:        ['#puPaid',     '#puPaidFb'],
      paidfromaccountid: ['#puAccount',  '#puAccountFb'],
      note:              ['#puNote',     '#puNoteFb']
    };
    var PU_DEFAULTS = {};
    $.each(PU_FIELDS, function (key, pair) { PU_DEFAULTS[key] = $(pair[1]).text(); });
    var PU_LINE_KEYS = { livestock: '.pl-livestock', quantity: '.pl-qty', purchasecost: '.pl-cost', priceeach: '.pl-price', debit: '.pl-debit' };
    PU_FIELDS.payableaccountid   = ['#puPayable', '#puPayableFb'];
    PU_DEFAULTS.payableaccountid = $('#puPayableFb').text();

    var puSeq = 0, puCalcSeq = 0, puCalcTimer = null, puCalcOk = false, puCalcMsg = '', puCalcFlag = null;

    /* ---------- Invalid state ---------- */
    function puResetLine($c) {
      $c.removeClass('is-invalid');
      $c.siblings('.invalid-feedback').each(function () { $(this).text($(this).attr('data-default') || ''); });
    }
    function puClearInvalid() {
      $.each(PU_FIELDS, function (key) { puResetField(key); });
      $('#puLinesBody .form-control').each(function () { puResetLine($(this)); });
      $('#puLinesFb').prop('hidden', true);
      puBalanceFlagged = false;
    }
    function puClearCalcFlag() {
      if (!puCalcFlag) { return; }
      if (puCalcFlag.line) { puResetLine(puCalcFlag.line); } else { puResetField(puCalcFlag.key); }
      puCalcFlag = null;
    }
    function puMarkLine(n, key, message) {
      var $c = $('#puLinesBody tr.line-row').eq(n - 1).find(PU_LINE_KEYS[key]);
      if (!$c.length) { return false; }
      if (message) { $c.siblings('.invalid-feedback').text(message); }
      $c.addClass('is-invalid').trigger('focus');
      return true;
    }
    function puMarkLinesError(message) { $('#puLinesFb').text(message).prop('hidden', false); }

    /* Server field key: a header field, "lines", or "lines:N:livestock|quantity|purchasecost|priceeach". */
    function puShowServerError(field, message) {
      if (field && PU_FIELDS[field]) { puMark(field, message); return; }
      var m = /^lines:(\d+):(livestock|quantity|purchasecost|priceeach|debit)$/.exec(field || '');
      if (m && puMarkLine(parseInt(m[1], 10), m[2], message)) { return; }
      if (field === 'lines' || m) { puMarkLinesError(message); }
    }

    /* ---------- Lines ---------- */
    function puItemOptions() {
      var h = '<option value="">Select livestock</option>';
      $.each(PL.livestock || [], function (i, r) { h += '<option value="' + Number(r.livestockid) + '">' + esc(r.name + ' (' + r.type + (r.stage ? ', ' + r.stage : '') + ')') + '</option>'; });
      return h;
    }

    function puLineHtml(seq) {
      return '<tr class="line-row" data-seq="' + seq + '">' +
        '<td><label class="small mb-0" for="plLv' + seq + '">Livestock</label><select class="form-control pl-livestock" id="plLv' + seq + '" aria-describedby="plHelp' + seq + ' plFb' + seq + '"></select>' +
          '<div class="helper-line line-help" id="plHelp' + seq + '" aria-live="polite"></div>' +
          '<div class="mt-1"><label class="small mb-0" for="plInv' + seq + '">Inventory Account (Debit)</label><select class="form-control pl-debit" id="plInv' + seq + '"></select>' +
          '<div class="invalid-feedback" data-default="Select the inventory (debit) account.">Select the inventory (debit) account.</div></div>' +
          '<div class="invalid-feedback" id="plFb' + seq + '" data-default="Select a livestock item.">Select a livestock item.</div></td>' +
        '<td class="w-qty"><input type="number" class="form-control pl-qty" min="1" max="999999" step="1" inputmode="numeric" aria-describedby="plQtyFb' + seq + '">' +
          '<div class="invalid-feedback" id="plQtyFb' + seq + '" data-default="Quantity must be a whole number greater than 0.">Quantity must be a whole number greater than 0.</div></td>' +
        '<td class="w-price"><input type="number" class="form-control pl-cost" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0" aria-describedby="plCostFb' + seq + '">' +
          '<div class="invalid-feedback" id="plCostFb' + seq + '" data-default="Purchase cost must be 0 or more, with up to 2 decimals.">Purchase cost must be 0 or more, with up to 2 decimals.</div></td>' +
        '<td class="w-price"><input type="text" class="form-control pl-costeach" value="" readonly aria-readonly="true"></td>' +
        '<td class="w-price"><input type="number" class="form-control pl-price" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0" aria-describedby="plPriceFb' + seq + '">' +
          '<div class="invalid-feedback" id="plPriceFb' + seq + '" data-default="Price Each must be 0 or more, with up to 2 decimals.">Price Each must be 0 or more, with up to 2 decimals.</div></td>' +
        '<td class="w-rm text-center"><button type="button" class="btn btn-danger act-btn btn-pl-remove" title="Remove line"><i class="fas fa-times" aria-hidden="true"></i></button></td>' +
        '</tr>';
    }

    function puRenumber() {
      var $rows = $('#puLinesBody tr.line-row');
      $rows.each(function (i) {
        var n = i + 1, $tr = $(this);
        $tr.find('.pl-livestock').attr('aria-label', 'Livestock, line ' + n);
        $tr.find('.pl-qty').attr('aria-label', 'Quantity, line ' + n);
        $tr.find('.pl-cost').attr('aria-label', 'Purchase cost, line ' + n);
        $tr.find('.pl-costeach').attr('aria-label', 'Cost each, line ' + n);
        $tr.find('.pl-price').attr('aria-label', 'Price Each, line ' + n);
        $tr.find('.btn-pl-remove').attr('aria-label', 'Remove line ' + n).prop('disabled', $rows.length === 1);
      });
    }

    function puLineValues($tr) {
      return {
        item:  $tr.find('.pl-livestock').val() || '',
        debit: $tr.find('.pl-debit').val() || '',
        qty:   $.trim($tr.find('.pl-qty').val()),
        cost:  $.trim($tr.find('.pl-cost').val()),
        price: $.trim($tr.find('.pl-price').val())
      };
    }
    function puQtyOk(v) { return RE_QTY.test(v.qty) && /[1-9]/.test(v.qty); }

    // Price Each follows the Price Each of the animal until the user types a price on that line
    function puApplyDefaultPrice($tr) {
      if ($tr.data('touched')) { return; }
      var a = PLIVE[String($tr.find('.pl-livestock').val() || '')];
      $tr.find('.pl-price').val(a ? a.priceeach : '0');
    }

    function puDebitDefault(id) { var a = PLIVE[String(id)]; return a && Number(a.invaccount) > 0 ? a.invaccount : JA.defaults.inventory; }
    function puApplyDefaultDebit($tr) {
      if ($tr.data('debittouched')) { return; }
      jaSet($tr.find('.pl-debit'), 0, puDebitDefault($tr.find('.pl-livestock').val()));
    }
    $('#puLinesBody').on('change', '.pl-debit', function () { $(this).closest('tr').data('debittouched', true); puResetLine($(this)); });

    function puAddLine(livestockId, qty, cost, price, debit) {
      if ($('#puLinesBody tr.line-row').length >= CFG.maxLines) {
        toastr.warning('A purchase can have at most ' + CFG.maxLines + ' lines.');
        return null;
      }
      var $tr = $(puLineHtml(++puSeq)).appendTo('#puLinesBody');
      $tr.find('.pl-livestock').html(puItemOptions());
      if (livestockId && PLIVE[String(livestockId)]) { $tr.find('.pl-livestock').val(String(livestockId)); }
      if (qty !== undefined) { $tr.find('.pl-qty').val(qty); }
      if (cost !== undefined) { $tr.find('.pl-cost').val(cost); }
      if (price !== undefined) { $tr.find('.pl-price').val(price); $tr.data('touched', true); } else { puApplyDefaultPrice($tr); }
      $tr.find('.pl-debit').html(jaOpts('inventory', 'Select inventory account'));
      jaSet($tr.find('.pl-debit'), debit, puDebitDefault(livestockId));
      if (Number(debit) > 0) { $tr.data('debittouched', true); }
      puRenumber();
      puRecalc();
      return $tr;
    }

    /* ---------- Live recalculation: Cost Each, Purchase Cost and Balance due come ONLY from the server ---------- */
    function puCalcRequest(idx, payload, complete, paidRaw) {
      var seq = ++puCalcSeq;
      $.ajax({
        url: URL_SELF, type: 'POST', dataType: 'json',
        data: { action: 'purchasecalc', csrf_token: CSRF, lines: JSON.stringify(payload), complete: complete ? 1 : 0, paidamount: paidRaw }
      }).done(function (res) {
        if (seq !== puCalcSeq) { return; }
        puClearCalcFlag();
        var $rows = $('#puLinesBody tr.line-row');
        if (res.success) {
          puCalcOk = complete; puCalcMsg = '';
          $.each(idx, function (j, r) { $rows.eq(r).find('.pl-costeach').val(moneyS(res.data.lines[j])); });
          if (complete) {
            $('#puFootTotal').text(moneyS(res.data.purchasecost));
            $('#puFootPaid').text(moneyS(res.data.paid));
            $('#puFootBalance').text(moneyS(res.data.balance));
          } else {
            $('#puFootTotal, #puFootPaid, #puFootBalance').text('-');
          }
        } else {
          puCalcOk = false; puCalcMsg = res.message || '';
          var m = /^lines:(\d+):(quantity|purchasecost)$/.exec(res.field || '');
          if (m && idx[parseInt(m[1], 10) - 1] !== undefined) {
            var $c = $rows.eq(idx[parseInt(m[1], 10) - 1]).find(PU_LINE_KEYS[m[2]]);
            $c.addClass('is-invalid').siblings('.invalid-feedback').text(res.message);
            puCalcFlag = { line: $c };
          } else if (res.field && PU_FIELDS[res.field]) {
            $(PU_FIELDS[res.field][0]).addClass('is-invalid');
            $(PU_FIELDS[res.field][1]).text(res.message);
            puCalcFlag = { key: res.field };
          }
        }
        puSaveState();
      }).fail(function () {
        if (seq !== puCalcSeq) { return; }
        puCalcOk = false; puCalcMsg = 'Cost each could not be calculated. Please try again.';
        puSaveState();
      });
    }

    function puRecalc() {
      var paidRaw = $.trim($('#puPaid').val()) || '0';
      var $rows = $('#puLinesBody tr.line-row'), sums = {}, idx = [], payload = [], complete = true;

      $rows.each(function (i) {
        var v = puLineValues($(this)), qOk = puQtyOk(v);
        if (v.item && qOk) { sums[v.item] = (sums[v.item] || 0) + Number(v.qty); }
        if (qOk && RE_PAID.test(v.cost)) { idx.push(i); payload.push({ quantity: v.qty, purchasecost: v.cost }); } else { complete = false; }
      });
      $rows.each(function () {
        var v = puLineValues($(this)), a = PLIVE[String(v.item)], t = '';
        if (a) {
          t = 'On hand: ' + fmtInt(a.currentstock) + ' animals';
          if (puQtyOk(v)) { t += '. Stock after purchase: ' + fmtInt(a.currentstock + sums[v.item]) + ' animals'; }
        }
        $(this).find('.line-help').text(t);
      });

      var avail = puAvailableMinor();
      $('#puAccountHelp').text(avail === null ? '' : 'Available balance: ' + minorMoney(avail));
      var paidTyped = RE_PAID.test(paidRaw) && /[1-9]/.test(paidRaw);
      $('#puAccountReq').prop('hidden', !paidTyped);
      $('#puAccount').attr('aria-required', paidTyped ? 'true' : 'false');

      var msg = RE_PAID.test(paidRaw) ? puBalanceMessage(toMinor(paidRaw, 2)) : '';
      puBalanceBlocked = msg !== '';
      if (msg) {
        $('#puPaid').addClass('is-invalid');
        $('#puPaidFb').text(msg);
      } else if (puBalanceFlagged) {
        $('#puPaid').removeClass('is-invalid');
        $('#puPaidFb').text(PU_DEFAULTS.paidamount);
      }
      puBalanceFlagged = puBalanceBlocked;

      puCalcOk = false;
      $('#puLinesBody .pl-costeach').val('');
      clearTimeout(puCalcTimer);
      puCalcSeq++;
      if (!payload.length) {
        $('#puFootTotal, #puFootPaid, #puFootBalance').text('-');
        puSaveState();
        return;
      }
      puSaveState();
      puCalcTimer = setTimeout(function () { puCalcRequest(idx, payload, complete, paidRaw); }, 250);
    }

    /* ---------- Line events ---------- */
    $('#btnAddPurchaseLine').on('click', function () {
      $('#puLinesFb').prop('hidden', true);
      var $tr = puAddLine(0);
      if ($tr) { $tr.find('.pl-livestock').trigger('focus'); }
    });
    $('#puLinesBody').on('change', '.pl-livestock', function () {
      var $tr = $(this).closest('tr');
      puResetLine($(this));
      puResetLine($tr.find('.pl-qty'));
      puApplyDefaultPrice($tr);
      puResetLine($tr.find('.pl-price'));
      puApplyDefaultDebit($tr);
      $('#puLinesFb').prop('hidden', true);
      puRecalc();
    });
    $('#puLinesBody').on('input', '.pl-price', function () { $(this).closest('tr').data('touched', true); });
    $('#puLinesBody').on('input', '.pl-qty, .pl-cost, .pl-price', function () {
      puResetLine($(this));
      $('#puLinesFb').prop('hidden', true);
      puRecalc();
    });
    $('#puLinesBody').on('click', '.btn-pl-remove', function () {
      $(this).closest('tr').remove();
      if (!$('#puLinesBody tr.line-row').length) { puAddLine(0); }
      puRenumber();
      puRecalc();
    });

    /* ---------- Selects (the line selects keep their value) ---------- */
    function puFillSelects() {
      var s = '<option value="">Select supplier</option><option value="none">None (no supplier)</option>';
      $.each(PL.suppliers || [], function (i, r) { s += '<option value="' + Number(r.supplierid) + '">' + esc(r.name) + '</option>'; });
      $('#puSupplier').html(s);

      var a = '<option value="">Select account</option>';
      $.each(PL.accounts || [], function (i, r) { a += '<option value="' + Number(r.accountid) + '">' + esc(r.code + ' ' + r.accountname) + '</option>'; });
      $('#puAccount').html(a);

      indexPurchaseLookups();
      jaTake(PL);
      jaFill('#puPayable', 'payable', 'Select account', $('#puPayable').val(), JA.defaults.payable);
      $('#puLinesBody .pl-debit').each(function () { var cur = $(this).val(); $(this).html(jaOpts('inventory', 'Select inventory account')); jaSet($(this), cur, ''); });
      $('#puLinesBody .pl-livestock').each(function () {
        var cur = $(this).val();
        $(this).html(puItemOptions());
        $(this).val(cur == null ? '' : cur);
      });
    }

    function puRebuildKeep() {
      var keep = { s: $('#puSupplier').val(), a: $('#puAccount').val() };
      puFillSelects();
      $('#puSupplier').val(keep.s == null ? '' : keep.s);
      $('#puAccount').val(keep.a == null ? '' : keep.a);
    }

    /* ---------- Open: new purchase ---------- */
    function showPurchaseModal(livestockId) {
      puEditId = 0; puBack = ''; puManual = false;
      $('#purchaseForm')[0].reset();
      puClearInvalid();
      $('#puLinesBody').empty();
      puFillSelects();
      puSaving = false; puCalcOk = false;
      $('#purchaseModalTitle').text('Purchase Livestock');
      $('#puPaid, #puAccount').prop('disabled', false);
      $('#puDate').val(ymd(new Date()));
      $('#puPaid').val('0');
      puAddLine(livestockId);
      puSupplierHelp();
      puRecalc();
      $('#purchaseModal').modal('show');
    }

    /* ---------- Open: edit purchase ---------- */
    function openPurchaseEdit(id, back) {
      if (puOpening) { return; }
      puOpening = true;
      api({ action: 'purchaseeditlookups', purchaseid: id }).done(function (res) {
        if (!res.success) { if (res.blocked) { toastr.warning(res.message); } else { toastr.error(res.message); } return; }
        var d = res.data, p = d.purchase;
        PL = { suppliers: d.suppliers, livestock: d.livestock, accounts: d.accounts };
        puEditId = id; puBack = back || ''; puManual = !!d.manual; puSaving = false;
        $('#purchaseForm')[0].reset();
        puClearInvalid();
        $('#puLinesBody').empty();
        puFillSelects();
        $('#purchaseModalTitle').text('Edit Purchase #' + p.purchaseid);
        $('#puSupplier').val(p.nosupplier ? 'none' : String(p.supplierid));
        $('#puDate').val(p.purchasedate);
        $('#puRef').val(p.reference);
        $('#puNote').val(p.note);
        JA = d.jaccounts || JA;
        jaFill('#puPayable', 'payable', 'Select account', d.payableaccountid, JA.defaults.payable);
        $.each(d.lines, function (i, l) { puAddLine(l.livestockid, l.quantity, l.purchasecost, l.priceeach, l.debitaccountid); });
        $('#puPaid').val(p.paid);
        $('#puAccount').val(p.accountid > 0 && PACC[String(p.accountid)] ? String(p.accountid) : '');
        $('#puPaid, #puAccount').prop('disabled', puManual);
        puSupplierHelp();
        puRecalc();
        if (puManual) { toastr.info('The paid amount and account cannot change here: this purchase has payments entered on the Payments page.'); }
        gotoModal('#purchaseModal');
      }).always(function () { puOpening = false; });
    }

    /* ---------- Client validation (the server repeats every rule) ---------- */
    function puValidate() {
      puClearInvalid();

      var sup = String($('#puSupplier').val() || '');
      if (!sup) { puMark('supplierid', null); return false; }

      var date = $.trim($('#puDate').val());
      if (!realDate(date)) { puMark('purchasedate', null); return false; }

      var $rows = $('#puLinesBody tr.line-row');
      if (!$rows.length) { puMarkLinesError('Add at least one line.'); return false; }
      if ($rows.length > CFG.maxLines) { puMarkLinesError('A purchase can have at most ' + CFG.maxLines + ' lines.'); return false; }

      var total = 0n, ok = true, sums = {};
      $rows.each(function (i) {
        var n = i + 1, v = puLineValues($(this));
        if (!v.item || !PLIVE[String(v.item)]) { puMarkLine(n, 'livestock', null); ok = false; return false; }
        if (!v.debit) { puMarkLine(n, 'debit', null); ok = false; return false; }
        if (!puQtyOk(v)) { puMarkLine(n, 'quantity', 'Quantity must be a whole number greater than 0.'); ok = false; return false; }
        sums[v.item] = (sums[v.item] || 0) + Number(v.qty);
        var a = PLIVE[String(v.item)];
        if (a.currentstock + sums[v.item] > CFG.maxStock) {
          puMarkLine(n, 'quantity', 'Cannot purchase: ' + a.name + ' stock would exceed ' + fmtInt(CFG.maxStock) + '.');
          ok = false; return false;
        }
        if (!RE_PAID.test(v.cost)) { puMarkLine(n, 'purchasecost', null); ok = false; return false; }
        if (!RE_PRICE.test(v.price)) { puMarkLine(n, 'priceeach', null); ok = false; return false; }
        total += toMinor(v.cost, 2);
      });
      if (!ok) { return false; }
      if (total > MAX_TOTAL) { puMarkLinesError('The purchase total is too large.'); return false; }
      if (!puCalcOk) { puMarkLinesError(puCalcMsg || 'Cost Each is still being calculated. Please wait.'); return false; }

      var paidRaw = $.trim($('#puPaid').val()) || '0';
      if (!RE_PAID.test(paidRaw)) { puMark('paidamount', null); return false; }
      var paid = toMinor(paidRaw, 2);
      if (paid > total) { puMark('paidamount', 'Paid amount cannot be more than the purchase total.'); return false; }
      if (paid < total && !$('#puPayable').val()) { puMark('payableaccountid', null); return false; }
      if (sup === 'none' && paid !== total) { puMark('paidamount', 'A purchase without a supplier must be paid in full.'); return false; }
      if (paid > 0n && !$('#puAccount').val()) { puMark('paidfromaccountid', null); return false; }
      var balMsg = puBalanceMessage(paid);
      if (balMsg) { puBalanceFlagged = true; puMark('paidamount', balMsg); return false; }
      return true;
    }

    /* ---------- Save (new) or update (edit): afterwards the purchase view opens ---------- */
    $('#purchaseForm').off('submit').on('submit', function (e) {
      e.preventDefault();
      if (puSaving || !puValidate()) { return; }

      var lines = [];
      $('#puLinesBody tr.line-row').each(function () {
        var v = puLineValues($(this));
        lines.push({ livestockid: v.item, quantity: v.qty, purchasecost: v.cost, priceeach: v.price, debitaccountid: v.debit });
      });

      var data = {
        action: puEditId ? 'purchaseupdate' : 'purchasesave',
        supplierid: $('#puSupplier').val(),
        purchasedate: $.trim($('#puDate').val()),
        reference: $.trim($('#puRef').val()),
        paidamount: $.trim($('#puPaid').val()) || '0',
        paidfromaccountid: $('#puAccount').val() || 0,
        payableaccountid: $('#puPayable').val() || 0,
        note: $.trim($('#puNote').val()),
        lines: JSON.stringify(lines)
      };
      if (puEditId) { data.purchaseid = puEditId; }

      var ok = false;
      puSaving = true;
      $('#btnSavePurchase').prop('disabled', true);
      api(data).done(function (res) {
        if (res.success) {
          ok = true;
          toastr.success(res.message);
          var back = puBack;
          puBack = '';
          afterChange();
          openPurchaseView(res.purchaseid, back === '#purchaseViewModal' ? PVBACK : back);
          return;
        }
        if (res.field === 'paidamount' && /^Insufficient/.test(res.message || '')) { puBalanceFlagged = true; }
        puShowServerError(res.field, res.message);
        toastr.error(res.message);
        if (res.field === 'paidamount' || /^lines/.test(res.field || '')) { puRefreshLookups(); }
      }).always(function () {
        puSaving = false;
        if (ok) { $('#btnSavePurchase').prop('disabled', true); } else { puRecalc(); }
      });
    });

    /* ---------- Quick add (same as before): supplier, type, stage, livestock ---------- */
    $('#purchaseModal').on('show.bs.modal', function () {
      qpResetModal('#purchaseModal');
      lslLoad();
    });

    var QSP = {
      btn: '#btnQspAdd', panel: '#qspPanel', save: '#btnQspSave', cancel: '#btnQspCancel', ok: '#qspOk', focus: '#qspName', action: 'suppliersave',
      fields: [
        { key: 'name', sel: '#qspName', fb: '#qspNameFb', req: 'Supplier name is required.', max: 150, maxMsg: 'Supplier name is too long (maximum 150 characters).', reserved: NONE_NAME },
        { key: 'contact', sel: '#qspContact', fb: '#qspContactFb', max: 50, maxMsg: 'Contact is too long (maximum 50 characters).' },
        { key: 'address', sel: '#qspAddress', fb: '#qspAddressFb', max: 255, maxMsg: 'Address is too long (maximum 255 characters).' }
      ],
      done: function (row, res) {
        PL.suppliers = (PL.suppliers || []).concat([{ supplierid: row.supplierid, name: row.name }]).sort(byName);
        puRebuildKeep();
        $('#puSupplier').val(String(row.supplierid)).trigger('change');
        $('#qspOk').text('Supplier "' + row.name + '" added and selected.');
        toastr.success(res.message);
        qpClose(QSP);
      }
    };
    quickWire(QSP);

    var QPT = {
      btn: '#btnQptAdd', panel: '#qptPanel', save: '#btnQptSave', cancel: '#btnQptCancel', ok: '#qptOk', focus: '#qptName', action: 'typesave',
      fields: [{ key: 'name', sel: '#qptName', fb: '#qptNameFb', req: 'Type name is required.', max: 100, maxMsg: 'Type name is too long (maximum 100 characters).' }],
      done: function (row, res) {
        LSL.types.push(row);
        LSL.types.sort(byName);
        lslFill('#qlvType', LSL.types, 'Select type', row.name);
        $('#qlvType').removeClass('is-invalid');
        $('#qlvTypeFb').text('Select a valid type.');
        $('#qptOk').text('Type "' + row.name + '" added and selected.');
        toastr.success(res.message);
        qpClose(QPT);
        table.ajax.reload(null, false);
      }
    };
    quickWire(QPT);

    var Qpg = {
      btn: '#btnQpgAdd', panel: '#QpgPanel', save: '#btnQpgSave', cancel: '#btnQpgCancel', ok: '#QpgOk', focus: '#QpgName', action: 'stagesave',
      fields: [{ key: 'name', sel: '#QpgName', fb: '#QpgNameFb', req: 'Stage name is required.', max: 50, maxMsg: 'Stage name is too long (maximum 50 characters).' }],
      done: function (row, res) {
        LSL.stages.push(row);
        LSL.stages.sort(byName);
        lslFill('#qlvStage', LSL.stages, 'Select stage', row.name);
        $('#qlvStage').removeClass('is-invalid');
        $('#qlvStageFb').text('Select a valid stage.');
        $('#QpgOk').text('Stage "' + row.name + '" added and selected.');
        toastr.success(res.message);
        qpClose(Qpg);
        table.ajax.reload(null, false);
      }
    };
    quickWire(Qpg);

    // New livestock: it is selected in the first empty line (or in a new line when every line is filled)
    var QLV = {
      btn: '#btnQlvAdd', panel: '#qlvPanel', save: '#btnQlvSave', cancel: '#btnQlvCancel', ok: '#qlvOk', focus: '#qlvName', action: 'livestockquicksave',
      lookups: true,
      prepare: function () {
        lslFill('#qlvType', LSL.types, 'Select type', '');
        lslFill('#qlvStage', LSL.stages, 'Select stage', '');
      },
      fields: [
        { key: 'name', sel: '#qlvName', fb: '#qlvNameFb', req: 'Name is required.', max: 150, maxMsg: 'Name is too long (maximum 150 characters).' },
        { key: 'type', sel: '#qlvType', fb: '#qlvTypeFb', req: 'Select a valid type.' },
        { key: 'stage', sel: '#qlvStage', fb: '#qlvStageFb', req: 'Select a valid stage.' }
      ],
      done: function (row, res) {
        PL.livestock = (PL.livestock || []).concat([{ livestockid: row.livestockid, name: row.name, type: row.type, currentstock: 0, costeach: row.costeach, priceeach: row.priceeach, stage: $('#qlvStage').val() }]).sort(byName);
        puRebuildKeep();   // re-indexes PLIVE and refreshes every line select
        var $empty = $('#puLinesBody .pl-livestock').filter(function () { return !$(this).val(); }).first();
        if ($empty.length) {
          var $tr = $empty.closest('tr');
          $empty.val(String(row.livestockid));
          puResetLine($empty);
          puApplyDefaultPrice($tr);
          puRecalc();
        } else {
          puAddLine(row.livestockid);
        }
        $('#qlvOk').text('Livestock "' + row.name + '" added and selected.');
        toastr.success(res.message);
        qpClose(QLV);
        table.ajax.reload(null, false);
      }
    };
    quickWire(QLV);
</script>

<!-- Old purchase quick add script: inert (type="text/plain"). Delete this block (up to its closing script tag) when you want. -->
<script type="text/plain" nonce="<?= $n ?>">
<script nonce="<?= $n ?>">
    // Rebuild the three selects of the purchase modal and keep what is selected (puFillSelects keeps the None option)
    function puRebuildKeep() {
      var keep = { s: $('#puSupplier').val(), l: $('#puLivestock').val(), a: $('#puAccount').val() };
      puFillSelects();
      $('#puSupplier').val(keep.s == null ? '' : keep.s);
      $('#puLivestock').val(keep.l == null ? '' : keep.l);
      $('#puAccount').val(keep.a == null ? '' : keep.a);
    }

    $('#purchaseModal').on('show.bs.modal', function () {
      qpResetModal('#purchaseModal');
      lslLoad();
    });

    /* ---------- Quick supplier ---------- */
    var QSP = {
      btn: '#btnQspAdd', panel: '#qspPanel', save: '#btnQspSave', cancel: '#btnQspCancel', ok: '#qspOk', focus: '#qspName', action: 'suppliersave',
      fields: [
        { key: 'name', sel: '#qspName', fb: '#qspNameFb', req: 'Supplier name is required.', max: 150, maxMsg: 'Supplier name is too long (maximum 150 characters).', reserved: NONE_NAME },
        { key: 'contact', sel: '#qspContact', fb: '#qspContactFb', max: 50, maxMsg: 'Contact is too long (maximum 50 characters).' },
        { key: 'address', sel: '#qspAddress', fb: '#qspAddressFb', max: 255, maxMsg: 'Address is too long (maximum 255 characters).' }
      ],
      done: function (row, res) {
        PL.suppliers = (PL.suppliers || []).concat([{ supplierid: row.supplierid, name: row.name }]).sort(byName);
        puRebuildKeep();
        $('#puSupplier').val(String(row.supplierid)).trigger('change');
        $('#qspOk').text('Supplier "' + row.name + '" added and selected.');
        toastr.success(res.message);
        qpClose(QSP);
      }
    };
    quickWire(QSP);

    /* ---------- Quick type and quick status (inside the quick livestock panel) ---------- */
    var QPT = {
      btn: '#btnQptAdd', panel: '#qptPanel', save: '#btnQptSave', cancel: '#btnQptCancel', ok: '#qptOk', focus: '#qptName', action: 'typesave',
      fields: [{ key: 'name', sel: '#qptName', fb: '#qptNameFb', req: 'Type name is required.', max: 100, maxMsg: 'Type name is too long (maximum 100 characters).' }],
      done: function (row, res) {
        LSL.types.push(row);
        LSL.types.sort(byName);
        lslFill('#qlvType', LSL.types, 'Select type', row.name);
        $('#qlvType').removeClass('is-invalid');
        $('#qlvTypeFb').text('Select a valid type.');
        $('#qptOk').text('Type "' + row.name + '" added and selected.');
        toastr.success(res.message);
        qpClose(QPT);
        table.ajax.reload(null, false);
      }
    };
    quickWire(QPT);

    var Qpg = {
      btn: '#btnQpgAdd', panel: '#QpgPanel', save: '#btnQpgSave', cancel: '#btnQpgCancel', ok: '#QpgOk', focus: '#QpgName', action: 'stagesave',
      fields: [{ key: 'name', sel: '#QpgName', fb: '#QpgNameFb', req: 'Stage name is required.', max: 50, maxMsg: 'Stage name is too long (maximum 50 characters).' }],
      done: function (row, res) {
        LSL.stages.push(row);
        LSL.stages.sort(byName);
        lslFill('#qlvStage', LSL.stages, 'Select stage', row.name);
        $('#qlvStage').removeClass('is-invalid');
        $('#qlvStageFb').text('Select a valid stage.');
        $('#QpgOk').text('Stage "' + row.name + '" added and selected.');
        toastr.success(res.message);
        qpClose(Qpg);
        table.ajax.reload(null, false);
      }
    };
    quickWire(Qpg);

    /* ---------- Quick livestock ---------- */
    var QLV = {
      btn: '#btnQlvAdd', panel: '#qlvPanel', save: '#btnQlvSave', cancel: '#btnQlvCancel', ok: '#qlvOk', focus: '#qlvName', action: 'livestockquicksave',
      lookups: true,
      prepare: function () {
        lslFill('#qlvType', LSL.types, 'Select type', '');
        lslFill('#qlvStage', LSL.stages, 'Select stage', '');
      },
      fields: [
        { key: 'name', sel: '#qlvName', fb: '#qlvNameFb', req: 'Name is required.', max: 150, maxMsg: 'Name is too long (maximum 150 characters).' },
        { key: 'type', sel: '#qlvType', fb: '#qlvTypeFb', req: 'Select a valid type.' },
        { key: 'stage', sel: '#qlvStage', fb: '#qlvStageFb', req: 'Select a valid stage.' },
        /* cost each and Price Each are not typed here: the purchase sets them */
      ],
      done: function (row, res) {
        PL.livestock = (PL.livestock || []).concat([{ livestockid: row.livestockid, name: row.name, type: row.type, currentstock: 0, costeach: row.costeach, priceeach: row.priceeach, stage: $('#qlvStage').val() }]).sort(byName);
        puRebuildKeep();                       // re-indexes PLIVE
        $('#puLivestock').val(String(row.livestockid)).trigger('change');
        puRecalc();                            // helper lines: "On hand: 0 animals"
        $('#qlvOk').text('Livestock "' + row.name + '" added and selected.');
        toastr.success(res.message);
        qpClose(QLV);
        table.ajax.reload(null, false);
      }
    };
    quickWire(QLV);
</script>

<!-- ===================== Supplier position in the Purchase modal (information only) ===================== -->
<script nonce="<?= $n ?>">
    var spSeq = 0;
    var SP_NONE_TEXT = 'No supplier: nothing to track. Paid in full.';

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

    // excludeId = the purchase being edited (0 for a new purchase); an answer that arrives after the supplier changed is ignored
    function spLoad(excludeId) {
      var $box = $('#puSupPos'), v = String($('#puSupplier').val() || ''), seq = ++spSeq;
      if (!v) { $box.prop('hidden', true).empty(); return; }
      if (v === 'none') { $box.prop('hidden', false).text(SP_NONE_TEXT); return; }
      $box.prop('hidden', false).text('Loading supplier position\u2026');
      $.ajax({ url: URL_SELF, type: 'POST', dataType: 'json', data: { action: 'supplierposition', csrf_token: CSRF, supplierid: v, purchaseid: excludeId || 0 } })
        .done(function (res) {
          if (seq !== spSeq) { return; }
          if (!res.success) { $box.text(res.message); return; }
          if (res.data.none) { $box.text(SP_NONE_TEXT); return; }
          spRender($box, res.data);
        })
        .fail(function () { if (seq === spSeq) { $box.text('The supplier position could not be loaded.'); } });
    }

    function spRefresh() { spLoad(typeof puEditId !== 'undefined' ? puEditId : 0); }

    $('#puSupplier').on('change', spRefresh);
    $('#purchaseModal').on('show.bs.modal', function () { spSeq++; $('#puSupPos').prop('hidden', true).empty(); });
    $('#purchaseModal').on('shown.bs.modal', spRefresh);
</script>

<!-- ===================== Quotations: edit mode, list, view, delete (BigInt money, no floats) ===================== -->
<script nonce="<?= $n ?>">
    var quEditId = 0, quBack = '', QVBACK = '';

    function quotationStatusCls(s) {
      return s === 'Accepted' ? 'st-active' : (s === 'Sent' ? 'st-sent' : (s === 'Rejected' ? 'st-expired' : (s === 'Expired' ? 'st-soon' : 'st-inactive')));
    }

    /* ---------- Make Quotation modal: new quotation (replaces the old opener) ---------- */
    function showQuotationModal(livestockId) {
      quEditId = 0; quBack = '';
      $('#quotationForm')[0].reset();
      quClearInvalid();
      quFillSelects();
      quSaving = false;
      $('#quLinesBody').empty();
      quToggleWalkin();
      $('#quotationModalTitle').text('Make Quotation');
      $('#quDate').val(ymd(new Date()));
      $('#quValid').val('');
      $('#quStatus').val('Draft');
      quAddLine(livestockId);
      quRenumber();
      quRecalc();
      $('#btnSaveQuotation').prop('disabled', false);
      $('#quotationModal').modal('show');
    }

    /* ---------- Edit mode ---------- */
    function openQuotationEdit(id, back) {
      if (quOpening) { return; }
      quOpening = true;
      api({ action: 'quotationeditlookups', quotationid: id }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        var d = res.data, q = d.quotation;
        QL = { customers: d.customers, livestock: d.livestock };
        indexQuotationLookups();
        quEditId = id; quBack = back || ''; quSaving = false;
        $('#quotationForm')[0].reset();
        quClearInvalid();
        quFillSelects();
        $('#quotationModalTitle').text('Edit Quotation #' + q.quotationid);
        $('#quCustomer').val(q.walkin ? 'walkin' : String(q.customerid));
        $('#quWalkinName').val(q.walkinname);
        quToggleWalkin();
        $('#quDate').val(q.quotationdate);
        $('#quValid').val(q.validuntil);
        $('#quRef').val(q.reference);
        $('#quStatus').val(q.status);
        $('#quNote').val(q.usernote);
        $('#quLinesBody').empty();
        $.each(d.lines, function (i, l) {
          var $tr = quAddLine(l.livestockid);
          if ($tr) {
            $tr.find('.ql-qty').val(l.quantity);
            $tr.find('.ql-price').val(l.priceeach);
            $tr.data('touched', true);
            quUpdateLine($tr);
          }
        });
        if (!d.lines.length) { quAddLine(0); }
        quRenumber();
        quRecalc();
        $('#btnSaveQuotation').prop('disabled', false);
        gotoModal('#quotationModal');
      }).always(function () { quOpening = false; });
    }

    // Replaces the old submit handler: new quotation or update, then the quotation view opens
    $('#quotationForm').off('submit').on('submit', function (e) {
      e.preventDefault();
      if (quSaving || !quValidate()) { return; }

      var lines = [];
      $('#quLinesBody tr.line-row').each(function () {
        var v = quLineValues($(this));
        lines.push({ livestockid: v.item, quantity: v.qty, priceeach: v.price });
      });

      var data = {
        action: quEditId ? 'quotationupdate' : 'quotationsave',
        customerid: $('#quCustomer').val(),
        walkinname: ($('#quCustomer').val() === 'walkin') ? $.trim($('#quWalkinName').val()) : '',
        quotationdate: $.trim($('#quDate').val()),
        validuntil: $.trim($('#quValid').val()),
        reference: $.trim($('#quRef').val()),
        status: $('#quStatus').val(),
        note: $.trim($('#quNote').val()),
        lines: JSON.stringify(lines)
      };
      if (quEditId) { data.quotationid = quEditId; }

      var ok = false;
      quSaving = true;
      $('#btnSaveQuotation').prop('disabled', true);
      api(data).done(function (res) {
        if (res.success) {
          ok = true;
          toastr.success(res.message);
          var back = quBack;
          quBack = '';
          if (typeof cpRefresh === 'function') { cpRefresh(); }
          openQuotationView(res.quotationid, back === '#quotationViewModal' ? QVBACK : back);
          return;
        }
        quShowServerError(res.field, res.message);
        toastr.error(res.message);
      }).always(function () {
        quSaving = false;
        $('#btnSaveQuotation').prop('disabled', false);
      });
    });

    $('#quotationModal').on('hidden.bs.modal', function () {
      if (navigating) { return; }
      var b = quBack;
      quBack = '';
      if (b) { $(b).modal('show'); }
    });

    /* ---------- Quotations list modal ---------- */
    var quotationsDT = null;

    function quotationsActions(row) {
      var n = Number(row.quotationid);
      return '<button type="button" class="btn btn-info act-btn btn-qt-view" data-id="' + n + '" title="View / Print quotation" aria-label="View quotation #' + n + '"><i class="fas fa-file-invoice" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-secondary act-btn btn-qt-edit" data-id="' + n + '" title="Edit quotation" aria-label="Edit quotation #' + n + '"><i class="fas fa-edit" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-danger act-btn btn-qt-del" data-id="' + n + '" title="Delete quotation" aria-label="Delete quotation #' + n + '"><i class="fas fa-trash" aria-hidden="true"></i></button>';
    }

    function initQuotationsTable() {
      var exp = { columns: [0, 1, 2, 3, 4, 5, 6], orthogonal: 'export' };
      quotationsDT = $('#quotationsTable').DataTable({
        ajax: {
          url: URL_SELF, type: 'POST',
          data: function (d) { d.action = 'quotationslist'; d.csrf_token = CSRF; },
          cache: false,
          dataSrc: 'data',
          error: function (xhr) { if (window.console) { console.warn('quotations list request failed (HTTP ' + (xhr && xhr.status) + ')'); toastr.error('The quotations list could not be loaded (HTTP ' + (xhr && xhr.status) + ').'); } }
        },
        columns: [
          { data: 'quotationid' },
          { data: 'quotationdate', className: 'text-nowrap' },
          { data: 'customername', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          { data: 'reference', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          { data: 'validuntil', className: 'text-nowrap', render: function (d, type) { return d ? d : (type === 'sort' ? '' : '-'); } },
          moneyCol('total'),
          {
            data: 'displaystatus',
            render: function (d, type) { return type === 'display' ? '<span class="badge ' + quotationStatusCls(d) + '">' + esc(d) + '</span>' : d; }
          },
          { data: null, orderable: false, searchable: false, className: 'text-center text-nowrap', render: function (d, type, row) { return quotationsActions(row); } }
        ],
        order: [[0, 'desc']],
        pageLength: 10,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
        dom: "<'dt-top'<'dt-len'l><'dt-btns'B><'dt-find'f>>" +
             "<'table-scroll'tr>" +
             "<'row mt-2'<'col-md-5'i><'col-md-7'p>>",
        buttons: [
          { extend: 'copyHtml5',  className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-copy"></i> Copy',        title: 'Quotations', exportOptions: exp },
          { extend: 'csvHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-csv"></i> CSV',     filename: 'Quotations', exportOptions: exp },
          { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', title: 'Quotations', filename: 'Quotations', exportOptions: exp },
          { extend: 'pdfHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF',     title: 'Quotations', filename: 'Quotations', orientation: 'landscape', exportOptions: exp },
          { extend: 'print',      className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-print"></i> Print',      title: 'Quotations', exportOptions: exp }
        ],
        language: { search: 'Search:', searchPlaceholder: 'Search quotations...', emptyTable: 'No quotations found' }
      });
    }

    $('#btnQuotations').on('click', function () { $('#quotationsModal').modal('show'); });
    $('#quotationsModal').on('shown.bs.modal', function () {
      if (!quotationsDT) { initQuotationsTable(); return; }
      quotationsDT.ajax.reload(null, false);
      quotationsDT.columns.adjust();
    });
    $('#quotationsTable tbody').on('click', '.btn-qt-view', function () { openQuotationView(Number($(this).attr('data-id')), '#quotationsModal'); });
    $('#quotationsTable tbody').on('click', '.btn-qt-edit', function () { openQuotationEdit(Number($(this).attr('data-id')), '#quotationsModal'); });
    $('#quotationsTable tbody').on('click', '.btn-qt-del', function () {
      var d = quotationsDT.row($(this).closest('tr')).data();
      askQuotationDelete(Number(d.quotationid), d.customername, '#quotationsModal');
    });

    /* ---------- Quotation view modal ---------- */
    var QV = { id: 0, data: null };
    var qvLoading = false;
    var qvDT = null;

    function qvTitleText() { return 'Quotation #' + QV.id + ' - ' + CFG.farm; }
    function qvHeaderText() {
      var q = QV.data.quotation;
      return 'Quotation #' + q.quotationid + ' | Customer: ' + q.customername + ' | Date: ' + q.quotationdate +
             (q.reference ? ' | Reference: ' + q.reference : '') + ' | Valid until: ' + (q.validuntil || '-') + ' | Status: ' + q.displaystatus;
    }
    function qvTotalsText() { return 'Total ' + moneyS(QV.data.quotation.total); }

    function renderQuotationView(data) {
      var q = data.quotation;
      QV.id = q.quotationid;
      QV.data = data;
      $('#quotationViewTitle').text('Quotation #' + q.quotationid);
      docBrand('qv');
      $('#qvNo').text(q.quotationid);
      $('#qvDate').text(q.quotationdate);
      $('#qvCustomer').text(q.customername);
      $('#qvRef').text(q.reference || '-');
      $('#qvContact').text(q.primarycontact || '-');
      $('#qvAddress').text(q.address || '-');
      $('#qvValid').text(q.validuntil || '-');
      $('#qvStatus').text(q.displaystatus).removeClass('st-active st-sent st-expired st-soon st-inactive').addClass(quotationStatusCls(q.displaystatus));
      $('#qvNote').text(q.usernote || '-');

      if (!qvDT) {
        qvDT = initDocLines('#qvLinesTable', '#qvBtns', {
          title: qvTitleText, top: qvHeaderText, bottom: qvTotalsText,
          file: function () { return 'Quotation-' + QV.id; }, printClass: 'qview-open'
        });
      }
      var rows = $.map(data.lines, function (l, i) {
        return { n: i + 1, name: l.name, type: l.type, quantity: l.quantity, priceeach: l.priceeach, linetotal: l.linetotal };
      });
      qvDT.clear().rows.add(rows).draw(false);
      $('#qvTotal').text(moneyS(q.total));
    }

    function openQuotationView(id, back) {
      if (qvLoading) { return; }
      qvLoading = true;
      api({ action: 'quotationget', quotationid: id }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        QVBACK = back || '';
        renderQuotationView(res.data);
        gotoModal('#quotationViewModal');
      }).always(function () { qvLoading = false; });
    }

    $('#quotationViewModal').on('hidden.bs.modal', function () {
      if (navigating) { return; }
      $('body').removeClass('qview-open');
      var b = QVBACK;
      QVBACK = '';
      if (b) { $(b).modal('show'); }
    });
    $('#btnQvEdit').on('click', function () { openQuotationEdit(QV.id, '#quotationViewModal'); });
    $('#btnQvDelete').on('click', function () { askQuotationDelete(QV.id, QV.data ? QV.data.quotation.customername : '', '#quotationViewModal'); });

    /* ---------- Delete quotation ---------- */
    var delQuo = { id: 0, back: '', done: false, busy: false };

    function askQuotationDelete(id, name, back) {
      delQuo = { id: id, back: back || '', done: false, busy: false };
      $('#qdNo').text('#' + id);
      $('#qdCustomer').text(name || '');
      gotoModal('#quotationDeleteModal');
    }

    $('#quotationDeleteModal').on('hidden.bs.modal', function () {
      if (navigating) { return; }
      var t = delQuo.back;
      if (delQuo.done && t === '#quotationViewModal') { t = QVBACK; QVBACK = ''; }
      delQuo.id = 0;
      if (t) { $(t).modal('show'); }
    });

    $('#btnConfirmQDelete').on('click', function () {
      if (delQuo.busy || !delQuo.id) { return; }
      delQuo.busy = true;
      var $btn = $(this).prop('disabled', true);
      api({ action: 'quotationdelete', quotationid: delQuo.id }).done(function (res) {
        if (res.success) {
          delQuo.done = true;
          toastr.success(res.message);
          if (quotationsDT) { quotationsDT.ajax.reload(null, false); }
        } else if (res.blocked) {
          toastr.warning(res.message);
        } else {
          toastr.error(res.message);
        }
        $('#quotationDeleteModal').modal('hide');
      }).fail(function () {
        $('#quotationDeleteModal').modal('hide');
      }).always(function () {
        delQuo.busy = false;
        $btn.prop('disabled', false);
      });
    });
</script>

<!-- ===================== Quick customer: Sale and Quotation modals ===================== -->
<script nonce="<?= $n ?>">
    // Rebuild a customer select and keep its value (Walk-in stays on top)
    function qcRebuild(selSel, list) {
      var cur = $(selSel).val();
      var h = '<option value="">Select customer</option><option value="walkin">Walk-in</option>';
      $.each(list || [], function (i, r) { h += '<option value="' + Number(r.customerid) + '">' + esc(r.name) + '</option>'; });
      $(selSel).html(h);
      $(selSel).val(cur == null ? '' : cur);
    }

    // The new customer goes into BOTH lookups and BOTH selects, so it is there next time without reopening
    function qcAdd(row) {
      var item = { customerid: row.customerid, name: row.name };
      SL.customers = (SL.customers || []).concat([item]).sort(byName);
      QL.customers = (QL.customers || []).concat([item]).sort(byName);
      qcRebuild('#saCustomer', SL.customers);
      qcRebuild('#quCustomer', QL.customers);
    }

    // p = id prefix of the panel ("qcs" sale, "qcq" quotation), P = same with a capital (button ids), selSel = the customer select
    function qcApplyType(p) {
      var corp = $('#' + p + 'Type').val() === 'Corporate';
      var msg  = (corp ? 'Company name' : 'Customer name') + ' is required.';
      $('#' + p + 'NameText').text(corp ? 'Company name' : 'Customer name');
      $('#' + p + 'ContactText').text(corp ? 'Company contact' : 'Contact');
      $('#' + p + 'RepBox').prop('hidden', !corp);
      $('#' + p + 'NameFb').attr('data-default', msg);
      if (!$('#' + p + 'Name').hasClass('is-invalid')) { $('#' + p + 'NameFb').text(msg); }
      if (!corp) { $('#' + p + 'RepName, #' + p + 'RepContact').val(''); }
    }

    function qcMake(p, P, selSel) {
      /* inject the type select, the Corporate labels and the Representative block (once per panel) */
      $('#' + p + 'Title').after(
        '<div class="form-group"><label for="' + p + 'Type">Customer type <span class="req">*</span></label>' +
        '<select class="form-control" id="' + p + 'Type"><option value="Individual">Individual</option><option value="Corporate">Corporate</option></select>' +
        '<div class="invalid-feedback" id="' + p + 'TypeFb" data-default="Select a valid customer type.">Select a valid customer type.</div></div>');
      $('label[for="' + p + 'Name"]').html('<span id="' + p + 'NameText">Customer name</span> <span class="req">*</span>');
      $('label[for="' + p + 'Contact"]').attr('id', p + 'ContactText');
      $('#' + p + 'Address').closest('.form-group').after(
        '<div class="mt-2" id="' + p + 'RepBox" hidden>' +
        '<div class="quick-title">Representative</div>' +
        '<div class="quick-grid">' +
        '<div class="form-group"><label for="' + p + 'RepName">Representative name</label>' +
        '<input type="text" class="form-control" id="' + p + 'RepName" maxlength="150">' +
        '<div class="invalid-feedback" id="' + p + 'RepNameFb" data-default="One of the fields is too long.">One of the fields is too long.</div></div>' +
        '<div class="form-group"><label for="' + p + 'RepContact">Representative contact</label>' +
        '<input type="text" class="form-control" id="' + p + 'RepContact" maxlength="50">' +
        '<div class="invalid-feedback" id="' + p + 'RepContactFb" data-default="One of the fields is too long.">One of the fields is too long.</div></div>' +
        '</div></div>');

      var c = {
        btn: '#btn' + P + 'Add', panel: '#' + p + 'Panel', save: '#btn' + P + 'Save', cancel: '#btn' + P + 'Cancel',
        ok: '#' + p + 'Ok', focus: '#' + p + 'Name', action: 'customersave',
        fields: [
          { key: 'customertype', sel: '#' + p + 'Type', fb: '#' + p + 'TypeFb', req: 'Select a valid customer type.', def: 'Individual' },
          { key: 'name', sel: '#' + p + 'Name', fb: '#' + p + 'NameFb',
            get req() { return $('#' + p + 'Type').val() === 'Corporate' ? 'Company name is required.' : 'Customer name is required.'; },
            max: 150, maxMsg: 'One of the fields is too long.', reserved: WALKIN },
          { key: 'contact', sel: '#' + p + 'Contact', fb: '#' + p + 'ContactFb', max: 50, maxMsg: 'One of the fields is too long.' },
          { key: 'representativename', sel: '#' + p + 'RepName', fb: '#' + p + 'RepNameFb', max: 150, maxMsg: 'One of the fields is too long.' },
          { key: 'representativecontact', sel: '#' + p + 'RepContact', fb: '#' + p + 'RepContactFb', max: 50, maxMsg: 'One of the fields is too long.' },
          { key: 'address', sel: '#' + p + 'Address', fb: '#' + p + 'AddressFb', max: 255, maxMsg: 'One of the fields is too long.' }
        ],
        done: function (row, res) {
          qcAdd(row);
          $(selSel).val(String(row.customerid)).trigger('change');
          $('#' + p + 'Ok').text('Customer "' + row.name + '" (' + row.customertype + ') added and selected.');
          toastr.success(res.message);
          qpClose(c);
        }
      };
      quickWire(c);
      $(c.btn).on('click', function () { qcApplyType(p); });                       /* after the panel opens: labels follow the type */
      $('#' + p + 'Type').on('change', function () { $(this).removeClass('is-invalid'); qcApplyType(p); });
      $(selSel).closest('.modal').on('show.bs.modal', function () { $('#' + p + 'Type').val('Individual'); qcApplyType(p); });
      qcApplyType(p);
      return c;
    }

    function qcMake_old(p, P, selSel) {
      var c = {
        btn: '#btn' + P + 'Add', panel: '#' + p + 'Panel', save: '#btn' + P + 'Save', cancel: '#btn' + P + 'Cancel',
        ok: '#' + p + 'Ok', focus: '#' + p + 'Name', action: 'customersave',
        fields: [
          { key: 'name', sel: '#' + p + 'Name', fb: '#' + p + 'NameFb', req: 'Customer name is required.', max: 150, maxMsg: 'Customer name is too long (maximum 150 characters).', reserved: WALKIN },
          { key: 'contact', sel: '#' + p + 'Contact', fb: '#' + p + 'ContactFb', max: 50, maxMsg: 'Contact is too long (maximum 50 characters).' },
          { key: 'address', sel: '#' + p + 'Address', fb: '#' + p + 'AddressFb', max: 255, maxMsg: 'Address is too long (maximum 255 characters).' }
        ],
        done: function (row, res) {
          qcAdd(row);
          $(selSel).val(String(row.customerid)).trigger('change');   // hides Walk-in name, resets errors, refreshes the customer position box
          $('#' + p + 'Ok').text('Customer "' + row.name + '" added and selected.');
          toastr.success(res.message);
          qpClose(c);
        }
      };
      quickWire(c);
      return c;
    }
    qcMake('qcs', 'Qcs', '#saCustomer');
    qcMake('qcq', 'Qcq', '#quCustomer');

    // Panels closed on open; "+" disabled while the customer select is locked (edit sale with returns or refunds)
    $('#saleModal').on('show.bs.modal', function () {
      qpResetModal('#saleModal');
      $('#btnQcsAdd').prop('disabled', $('#saCustomer').prop('disabled'));
    });
    $('#quotationModal').on('show.bs.modal', function () { qpResetModal('#quotationModal'); });
</script>

<!-- ===================== Customer position in the Sale and Quotation modals (information only) ===================== -->
<script nonce="<?= $n ?>">
    var cpSeq = { sa: 0, qu: 0 };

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

    // prefix "sa" or "qu"; an answer that arrives after the customer changed is ignored (sequence counter)
    function cpLoad(prefix, selSel, boxSel, invoiceId) {
      var $box = $(boxSel), v = String($(selSel).val() || '');
      var seq = ++cpSeq[prefix];
      if (!v) { $box.prop('hidden', true).empty(); return; }
      if (v === 'walkin') { $box.prop('hidden', false).text('Walk-in customer: no balance. Paid in full.'); return; }
      $box.prop('hidden', false).text('Loading customer position\u2026');
      $.ajax({ url: URL_SELF, type: 'POST', dataType: 'json', data: { action: 'customerposition', csrf_token: CSRF, customerid: v, invoiceid: invoiceId || 0 } })
        .done(function (res) {
          if (seq !== cpSeq[prefix]) { return; }
          if (!res.success) { $box.text(res.message); return; }
          if (res.data.walkin) { $box.text('Walk-in customer: no balance. Paid in full.'); return; }
          cpRender($box, res.data);
        })
        .fail(function () { if (seq === cpSeq[prefix]) { $box.text('The customer position could not be loaded.'); } });
    }

    function saCustPosRefresh() { cpLoad('sa', '#saCustomer', '#saCustPos', saEditId || 0); }
    function quCustPosRefresh() { cpLoad('qu', '#quCustomer', '#quCustPos', 0); }
    function cpRefresh() {
      if ($('#saleModal').hasClass('show')) { saCustPosRefresh(); }
      if ($('#quotationModal').hasClass('show')) { quCustPosRefresh(); }
    }

    $('#saCustomer').on('change', saCustPosRefresh);
    $('#quCustomer').on('change', quCustPosRefresh);
    $('#saleModal').on('shown.bs.modal', saCustPosRefresh);
    $('#quotationModal').on('shown.bs.modal', quCustPosRefresh);
</script>

<style nonce="<?= $n ?>">
@media print {
    body.invoice-open #invoiceModal .modal-body,
    body.qview-open #quotationViewModal .modal-body,
    body.pview-open #purchaseViewModal .modal-body { padding: 12mm !important; }
}
</style>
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
<!-- ===================== Discount and VAT in Sales (overrides by name; the old code stays) ===================== -->
<script nonce="<?= $n ?>">
(function () {
    var RE_VAT = /^\d{1,3}(\.\d{1,2})?$/;

    /* ---- Fields in the sale modal, totals in its footer, rows in the invoice ---- */
    $('#saNote').closest('.form-group').after(
        '<div class="form-group"><label for="saDiscount">Discount ($)</label>' +
        '<input type="number" class="form-control" id="saDiscount" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0" aria-describedby="saDiscountFb">' +
        '<div class="invalid-feedback" id="saDiscountFb">Discount must be 0 or more, with up to 2 decimals, and not more than the subtotal.</div></div>' +
        '<div class="form-group"><label for="saVatText">VAT (%)</label>' +
        '<div class="input-group">' +
        '<input type="text" class="form-control" id="saVatText" maxlength="6" inputmode="decimal" placeholder="No VAT" aria-describedby="saVatFb">' +
        '<div class="input-group-append">' +
        '<button type="button" class="btn btn-secondary dropdown-toggle" id="saVatBtn" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" aria-label="Choose VAT"></button>' +
        '<div class="dropdown-menu dropdown-menu-right" id="saVatMenu"></div>' +
        '</div>' +
        '<div class="invalid-feedback" id="saVatFb">Type a VAT from 0 to 100, with up to 2 decimals.</div>' +
        '</div></div>');
    $('#saFootTotal').parent().before(
        '<div>Subtotal: <strong id="saFootSub">$0.00</strong></div>' +
        '<div>Discount: <strong id="saFootDisc">$0.00</strong></div>' +
        '<div>VAT: <strong id="saFootVat">$0.00</strong></div>');
    $('#invTotal').closest('.inv-row').before(
        '<div class="inv-row inv-tax" hidden><span>Subtotal</span><span id="invSub"></span></div>' +
        '<div class="inv-row inv-tax" hidden><span>Discount</span><span id="invDisc"></span></div>' +
        '<div class="inv-row inv-tax" hidden><span id="invVatLbl">VAT</span><span id="invVat"></span></div>');

    /* Server field keys -> controls (errors and reset use these maps) */
    SA_FIELDS.discountamount   = ['#saDiscount', '#saDiscountFb'];
    SA_DEFAULTS.discountamount = $('#saDiscountFb').text();
    SA_FIELDS.vatrate          = ['#saVatText', '#saVatFb'];
    SA_DEFAULTS.vatrate        = $('#saVatFb').text();

    function vatText() { return $.trim($('#saVatText').val()); }
    function validRate(v) { return RE_VAT.test(v) && Number(v) <= 100; }
    function shortRate(v) { return String(parseFloat(v)); }
    function saDiscMinor() { var v = $.trim($('#saDiscount').val()) || '0'; return RE_PAID.test(v) ? toMinor(v, 2) : 0n; }
    function saVatRate2() { var v = vatText(); return validRate(v) ? toMinor(v, 2) : 0n; }

    /* subtotal - discount + VAT (VAT on the discounted amount, half up: same as the server) */
    function saTotals() {
        var sub = 0n;
        $('#saLinesBody tr.line-row').each(function () {
            var t = saLineTotal(saLineValues($(this)));
            if (t !== null) { sub += t; }
        });
        var disc = saDiscMinor(), net = sub - disc;
        if (net < 0n) { net = 0n; }
        var vat = (net * saVatRate2() + 5000n) / 10000n, total = net + vat;
        var paidRaw = $.trim($('#saPaid').val()) || '0', paid = RE_PAID.test(paidRaw) ? toMinor(paidRaw, 2) : 0n;
        return { sub: sub, disc: disc, vat: vat, total: total, paid: paid };
    }

    /* ---- Footer: the old saRecalc runs first (stock checks stay), then the totals are replaced ---- */
    var oldSaRecalc = saRecalc;
    saRecalc = function () {
        oldSaRecalc();
        var t = saTotals(), bal = t.total - t.paid;
        $('#saFootSub').text(minorMoney(t.sub));
        $('#saFootDisc').text(minorMoney(t.disc));
        $('#saFootVat').text(minorMoney(t.vat));
        $('#saFootTotal').text(minorMoney(t.total));
        $('#saFootPaid').text(minorMoney(t.paid));
        $('#saFootBalance').text(minorMoney(bal < 0n ? 0n : bal));
        return t;
    };

    /* ---- Validation: same rules as before, but "Paid" is checked against the grand total ---- */
    saValidate = function () {
        saClearInvalid();
        if (!$('#saCustomer').val()) { saMark('customerid', null); return false; }
        var date = $.trim($('#saDate').val());
        if (!realDate(date)) { saMark('saledate', null); return false; }

        var rows = $('#saLinesBody tr.line-row');
        if (!rows.length) { saMarkLinesError('Add at least one line.'); return false; }
        if (rows.length > CFG.maxLines) { saMarkLinesError('A sale can have at most ' + CFG.maxLines + ' lines.'); return false; }

        var sub = 0n, ok = true;
        rows.each(function (i) {
            var n = i + 1, v = saLineValues($(this));
            if (!v.item || !SLIVE[String(v.item)]) { saMarkLine(n, 'livestock', null); ok = false; return false; }
            if (!saQtyOk(v)) { saMarkLine(n, 'quantity', null); ok = false; return false; }
            if (!RE_PRICE.test(v.price)) { saMarkLine(n, 'priceeach', null); ok = false; return false; }
            var t = saLineTotal(v);
            if (t > MAX_TOTAL) { saMarkLine(n, 'quantity', 'The line total is too large.'); ok = false; return false; }
            sub += t;
        });
        if (!ok) { return false; }
        if (sub > MAX_TOTAL) { saMarkLinesError('The sale total is too large.'); return false; }

        var rawD = $.trim($('#saDiscount').val()) || '0';
        if (!RE_PAID.test(rawD)) { saMark('discountamount', null); return false; }
        if (toMinor(rawD, 2) > sub) { saMark('discountamount', 'Discount cannot be more than the sale subtotal.'); return false; }
        var vt = vatText();
        if (vt !== '' && !validRate(vt)) { saMark('vatrate', null); return false; }

        var total = saTotals().total;
        if (total > MAX_TOTAL) { saMarkLinesError('The sale total is too large.'); return false; }
        if (total > 0n && !$('#saRevenue').val()) { saMark('revenueaccountid', null); return false; }

        var errs = saStockErrors();
        for (var k = 0; k < errs.length; k++) {
            if (errs[k]) { saStockBlocked = true; saMarkLine(k + 1, 'quantity', errs[k]); return false; }
        }

        var paidRaw = $.trim($('#saPaid').val()) || '0';
        if (!RE_PAID.test(paidRaw)) { saMark('paidamount', null); return false; }
        var paid = toMinor(paidRaw, 2);
        if (paid > total) { saMark('paidamount', 'Paid amount cannot be more than the total.'); return false; }
        if (saIsWalkin() && paid !== total) { saMark('paidamount', 'A walk-in sale must be paid in full.'); return false; }
        if (paid < total && !$('#saReceivable').val()) { saMark('receivableaccountid', null); return false; }
        if (saEditId && SL.invoice && paid < toMinorSigned(SL.invoice.refunded)) {
            saMark('paidamount', 'Paid amount cannot be less than the refunds already made (' + moneyS(SL.invoice.refunded) + ').');
            return false;
        }
        if (paid > 0n && !SACC[String($('#saAccount').val() || '')]) { saMark('receivedinaccountid', null); return false; }
        return true;
    };

    /* ---- VAT box: type any rate, or pick one from the dropdown ---- */
    function setVat(v) {
        $('#saVatText').val(v).removeClass('is-invalid');
        saResetField('vatrate');
        saRecalc();
    }
    $('#saDiscount').on('input', function () { saResetField('discountamount'); saRecalc(); });
    $('#saVatText').on('input', function () { saResetField('vatrate'); saRecalc(); });
    $('#saVatMenu').on('click', '.dropdown-item', function () { setVat($(this).attr('data-vat')); });

    /* ---- Every time the sale modal opens (new sale or edit): fill VAT list, discount, lock rule ---- */
    $('#saleModal').on('show.bs.modal', function () {
        var rates = (typeof SL !== 'undefined' && SL && SL.vats) ? SL.vats : [], current = '', disc = '0';
        if (saEditId && SL.invoice) {
            current = toMinorSigned(SL.invoice.vatrate) > 0n ? shortRate(SL.invoice.vatrate) : '';
            disc    = SL.invoice.discount;
        } else if (rates.length) {
            current = shortRate(rates[0]);
        }
        var menu = '<button type="button" class="dropdown-item" data-vat="">No VAT</button>';
        $.each(rates, function (i, r) {
            menu += '<button type="button" class="dropdown-item" data-vat="' + esc(shortRate(r)) + '">' + esc(shortRate(r)) + '%</button>';
        });
        $('#saVatMenu').html(menu);
        $('#saDiscount').val(disc).removeClass('is-invalid');
        setVat(current);
        /* An invoice with returns or refunds keeps its saved discount and VAT (the server ignores them too). */
        $('#saDiscount, #saVatText, #saVatBtn').prop('disabled', !!saLocked);
    });

    /* ---- Send discount and VAT with every save / update; fill the invoice rows after saleget ---- */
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
            data.vatrate = vatText();
        }
        var req = oldApi(data);
        if (data && data.action === 'saleget') {
            req.done(function (res) { if (res && res.success) { invTax(res.data.invoice); } });
        }
        return req;
    };

    /* ---- Invoice export text (Copy / CSV / Excel / PDF): add subtotal, discount, VAT ---- */
    invTotalsText = function () {
        var i = INV.data.invoice, d = toMinorSigned(i.discount) > 0n, v = toMinorSigned(i.vat) > 0n;
        var bal = toMinorSigned(i.credit) > 0n ? 'Credit ' + moneyS(i.credit) : 'Balance due ' + moneyS(i.balance);
        var tax = (d || v)
            ? 'Subtotal ' + moneyS(i.subtotal) + (d ? ' | Discount ' + minorMoney(-toMinorSigned(i.discount)) : '') +
              (v ? ' | VAT ' + parseFloat(i.vatrate) + '% ' + moneyS(i.vat) : '') + ' | '
            : '';
        return tax + 'Total ' + moneyS(i.total) + ' | Returned ' + moneyS(i.returned) + ' | Net total ' + moneyS(i.net) +
               ' | Paid ' + moneyS(i.paid) + ' | Refunded ' + moneyS(i.refunded) + ' | ' + bal + ' (' + i.status + ')';
    };

    /* ---- Make Return: show the value scaled to the grand total (same rule as the server) ---- */
    reRecalc = function () {
        var total = 0n, sub = toMinorSigned(RINV.subtotal), grand = toMinorSigned(RINV.total);
        $('#reLinesBody tr.line-row').each(function () {
            var $tr = $(this), q = $.trim($tr.find('.re-qty').val()), t = RE_QTY.test(q) ? BigInt(q) * toMinor($tr.attr('data-price'), 2) : 0n;
            if (sub > 0n && sub !== grand) { t = (2n * t * grand + sub) / (2n * sub); }
            $tr.find('.re-total').text(minorMoney(t)); total += t;
        });
        $('#reFootReturn').text(minorMoney(total));
        $('#reFootNet').text(minorMoney(toMinorSigned(RINV.net) - total));
    };
})();
</script>
<!-- ===================== Discount: choose $ or % (like VAT) ===================== -->
<script nonce="<?= $n ?>">
(function () {
    var mode = 'amount';
    var $hid = $('#saDiscount'), $grp = $hid.closest('.form-group');

    /* The old input stays as a hidden holder of the DOLLAR discount, so the old totals / validation / save code read it as is. */
    $hid[0].type = 'hidden';
    $('#saDiscountFb').remove();
    $grp.children('label').attr('for', 'saDiscText').text('Discount ($)');
    $grp.append(
        '<div class="input-group">' +
        '<input type="number" class="form-control" id="saDiscText" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0" aria-describedby="saDiscFb">' +
        '<div class="input-group-append">' +
        '<button type="button" class="btn btn-secondary dropdown-toggle" id="saDiscBtn" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" aria-label="Choose discount type">$</button>' +
        '<div class="dropdown-menu dropdown-menu-right">' +
        '<button type="button" class="dropdown-item" data-mode="amount">$ Amount</button>' +
        '<button type="button" class="dropdown-item" data-mode="percent">% Percent</button>' +
        '</div></div>' +
        '<div class="invalid-feedback" id="saDiscFb">Discount must be 0 or more, with up to 2 decimals, and not more than the subtotal.</div>' +
        '</div>');

    /* Server errors and resets now point to the visible box */
    SA_FIELDS.discountamount   = ['#saDiscText', '#saDiscFb'];
    SA_DEFAULTS.discountamount = $('#saDiscFb').text();

    function okPct(t) { return /^\d{1,3}(\.\d{1,2})?$/.test(t) && Number(t) <= 100; }

    function subtotal() {
        var s = 0n;
        $('#saLinesBody tr.line-row').each(function () {
            var t = saLineTotal(saLineValues($(this)));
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
        $('#saDiscText').attr('max', m === 'percent' ? '100' : '999999999.99');
        saResetField('discountamount');
        saRecalc();
    }

    $('#saleModal').on('click', '.dropdown-item[data-mode]', function () { setMode($(this).attr('data-mode')); });
    $('#saDiscText').on('input', function () { saResetField('discountamount'); saRecalc(); });

    /* Totals: refresh the dollar value first, then the old footer code runs */
    var prevRecalc = saRecalc;
    saRecalc = function () { syncDisc(); return prevRecalc(); };

    /* Validation: check the typed number first, then the old rules run */
    var prevValidate = saValidate;
    saValidate = function () {
        syncDisc();
        var t = $.trim($('#saDiscText').val());
        if (t !== '' && !(mode === 'percent' ? okPct(t) : RE_PAID.test(t))) {
            saClearInvalid();
            saMark('discountamount', mode === 'percent' ? 'Type a discount % from 0 to 100, with up to 2 decimals.' : 'Discount must be 0 or more, with up to 2 decimals.');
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
        $('#saDiscText').attr('max', '999999999.99').val(disc).removeClass('is-invalid').prop('disabled', !!saLocked);
        $('#saDiscBtn').prop('disabled', !!saLocked);
        saRecalc();
    });
})();
</script>
<!-- ===================== Purchase lines: type Cost Each, Line Total = Quantity x Cost Each (overrides by name; the old code stays) ===================== -->
<script nonce="<?= $n ?>">
    PU_LINE_KEYS = { livestock: '.pl-livestock', quantity: '.pl-qty', costeach: '.pl-costeach', priceeach: '.pl-price', debit: '.pl-debit' };

    function puLineHtml(seq) {
      return '<tr class="line-row" data-seq="' + seq + '">' +
        '<td><label class="small mb-0" for="plLv' + seq + '">Livestock</label><select class="form-control pl-livestock" id="plLv' + seq + '" aria-describedby="plHelp' + seq + ' plFb' + seq + '"></select>' +
          '<div class="helper-line line-help" id="plHelp' + seq + '" aria-live="polite"></div>' +
          '<div class="mt-1"><label class="small mb-0" for="plInv' + seq + '">Inventory Account (Debit)</label><select class="form-control pl-debit" id="plInv' + seq + '"></select>' +
          '<div class="invalid-feedback" data-default="Select the inventory (debit) account.">Select the inventory (debit) account.</div></div>' +
          '<div class="invalid-feedback" id="plFb' + seq + '" data-default="Select a livestock item.">Select a livestock item.</div></td>' +
        '<td class="w-qty"><input type="number" class="form-control pl-qty" min="1" max="999999" step="1" inputmode="numeric" aria-describedby="plQtyFb' + seq + '">' +
          '<div class="invalid-feedback" id="plQtyFb' + seq + '" data-default="Quantity must be a whole number greater than 0.">Quantity must be a whole number greater than 0.</div></td>' +
        '<td class="w-price"><input type="number" class="form-control pl-costeach" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0" aria-describedby="plCostFb' + seq + '">' +
          '<div class="invalid-feedback" id="plCostFb' + seq + '" data-default="Cost each must be 0 or more, with up to 2 decimals.">Cost each must be 0 or more, with up to 2 decimals.</div></td>' +
        '<td class="w-price"><input type="text" class="form-control pl-linetotal" value="" readonly aria-readonly="true"></td>' +
        '<td class="w-price"><input type="number" class="form-control pl-price" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0" aria-describedby="plPriceFb' + seq + '">' +
          '<div class="invalid-feedback" id="plPriceFb' + seq + '" data-default="Price Each must be 0 or more, with up to 2 decimals.">Price Each must be 0 or more, with up to 2 decimals.</div></td>' +
        '<td class="w-rm text-center"><button type="button" class="btn btn-danger act-btn btn-pl-remove" title="Remove line"><i class="fas fa-times" aria-hidden="true"></i></button></td>' +
        '</tr>';
    }

    function puRenumber() {
      var $rows = $('#puLinesBody tr.line-row');
      $rows.each(function (i) {
        var n = i + 1, $tr = $(this);
        $tr.find('.pl-livestock').attr('aria-label', 'Livestock, line ' + n);
        $tr.find('.pl-qty').attr('aria-label', 'Quantity, line ' + n);
        $tr.find('.pl-costeach').attr('aria-label', 'Cost each, line ' + n);
        $tr.find('.pl-linetotal').attr('aria-label', 'Total cost, line ' + n);
        $tr.find('.pl-price').attr('aria-label', 'Price Each, line ' + n);
        $tr.find('.btn-pl-remove').attr('aria-label', 'Remove line ' + n).prop('disabled', $rows.length === 1);
      });
    }

    function puLineValues($tr) {
      return {
        item:  $tr.find('.pl-livestock').val() || '',
        debit: $tr.find('.pl-debit').val() || '',
        qty:   $.trim($tr.find('.pl-qty').val()),
        cost:  $.trim($tr.find('.pl-costeach').val()),   // typed Cost Each
        price: $.trim($tr.find('.pl-price').val())
      };
    }

    function puAddLine(livestockId, qty, costEach, price, debit) {
      if ($('#puLinesBody tr.line-row').length >= CFG.maxLines) {
        toastr.warning('A purchase can have at most ' + CFG.maxLines + ' lines.');
        return null;
      }
      var $tr = $(puLineHtml(++puSeq)).appendTo('#puLinesBody');
      $tr.find('.pl-livestock').html(puItemOptions());
      if (livestockId && PLIVE[String(livestockId)]) { $tr.find('.pl-livestock').val(String(livestockId)); }
      if (qty !== undefined) { $tr.find('.pl-qty').val(qty); }
      if (costEach !== undefined) { $tr.find('.pl-costeach').val(costEach); }
      if (price !== undefined) { $tr.find('.pl-price').val(price); $tr.data('touched', true); } else { puApplyDefaultPrice($tr); }
      $tr.find('.pl-debit').html(jaOpts('inventory', 'Select inventory account'));
      jaSet($tr.find('.pl-debit'), debit, puDebitDefault(livestockId));
      if (Number(debit) > 0) { $tr.data('debittouched', true); }
      puRenumber();
      puRecalc();
      return $tr;
    }

    /* Line Totals, Total and Balance due come ONLY from the server (action purchasecalc) */
    function puCalcRequest(idx, payload, complete, paidRaw) {
      var seq = ++puCalcSeq;
      $.ajax({
        url: URL_SELF, type: 'POST', dataType: 'json',
        data: { action: 'purchasecalc', csrf_token: CSRF, lines: JSON.stringify(payload), complete: complete ? 1 : 0, paidamount: paidRaw }
      }).done(function (res) {
        if (seq !== puCalcSeq) { return; }
        puClearCalcFlag();
        var $rows = $('#puLinesBody tr.line-row');
        if (res.success) {
          puCalcOk = complete; puCalcMsg = '';
          $.each(idx, function (j, r) { $rows.eq(r).find('.pl-linetotal').val(moneyS(res.data.lines[j])); });
          if (complete) {
            $('#puFootTotal').text(moneyS(res.data.total));
            $('#puFootPaid').text(moneyS(res.data.paid));
            $('#puFootBalance').text(moneyS(res.data.balance));
          } else {
            $('#puFootTotal, #puFootPaid, #puFootBalance').text('-');
          }
        } else {
          puCalcOk = false; puCalcMsg = res.message || '';
          var m = /^lines:(\d+):(quantity|costeach)$/.exec(res.field || '');
          if (m && idx[parseInt(m[1], 10) - 1] !== undefined) {
            var $c = $rows.eq(idx[parseInt(m[1], 10) - 1]).find(PU_LINE_KEYS[m[2]]);
            $c.addClass('is-invalid').siblings('.invalid-feedback').text(res.message);
            puCalcFlag = { line: $c };
          } else if (res.field && PU_FIELDS[res.field]) {
            $(PU_FIELDS[res.field][0]).addClass('is-invalid');
            $(PU_FIELDS[res.field][1]).text(res.message);
            puCalcFlag = { key: res.field };
          }
        }
        puSaveState();
      }).fail(function () {
        if (seq !== puCalcSeq) { return; }
        puCalcOk = false; puCalcMsg = 'The line totals could not be calculated. Please try again.';
        puSaveState();
      });
    }

    function puRecalc() {
      var paidRaw = $.trim($('#puPaid').val()) || '0';
      var $rows = $('#puLinesBody tr.line-row'), sums = {}, idx = [], payload = [], complete = true;

      $rows.each(function (i) {
        var v = puLineValues($(this)), qOk = puQtyOk(v);
        if (v.item && qOk) { sums[v.item] = (sums[v.item] || 0) + Number(v.qty); }
        if (qOk && RE_PRICE.test(v.cost)) { idx.push(i); payload.push({ quantity: v.qty, costeach: v.cost }); } else { complete = false; }
      });
      $rows.each(function () {
        var v = puLineValues($(this)), a = PLIVE[String(v.item)], t = '';
        if (a) {
          t = 'On hand: ' + fmtInt(a.currentstock) + ' animals';
          if (puQtyOk(v)) { t += '. Stock after purchase: ' + fmtInt(a.currentstock + sums[v.item]) + ' animals'; }
        }
        $(this).find('.line-help').text(t);
      });

      var avail = puAvailableMinor();
      $('#puAccountHelp').text(avail === null ? '' : 'Available balance: ' + minorMoney(avail));
      var paidTyped = RE_PAID.test(paidRaw) && /[1-9]/.test(paidRaw);
      $('#puAccountReq').prop('hidden', !paidTyped);
      $('#puAccount').attr('aria-required', paidTyped ? 'true' : 'false');

      var msg = RE_PAID.test(paidRaw) ? puBalanceMessage(toMinor(paidRaw, 2)) : '';
      puBalanceBlocked = msg !== '';
      if (msg) {
        $('#puPaid').addClass('is-invalid');
        $('#puPaidFb').text(msg);
      } else if (puBalanceFlagged) {
        $('#puPaid').removeClass('is-invalid');
        $('#puPaidFb').text(PU_DEFAULTS.paidamount);
      }
      puBalanceFlagged = puBalanceBlocked;

      puCalcOk = false;
      $('#puLinesBody .pl-linetotal').val('');
      clearTimeout(puCalcTimer);
      puCalcSeq++;
      if (!payload.length) {
        $('#puFootTotal, #puFootPaid, #puFootBalance').text('-');
        puSaveState();
        return;
      }
      puSaveState();
      puCalcTimer = setTimeout(function () { puCalcRequest(idx, payload, complete, paidRaw); }, 250);
    }

    $('#puLinesBody').on('input', '.pl-costeach', function () {
      puResetLine($(this));
      $('#puLinesFb').prop('hidden', true);
      puRecalc();
    });

    function puShowServerError(field, message) {
      if (field && PU_FIELDS[field]) { puMark(field, message); return; }
      var m = /^lines:(\d+):(livestock|quantity|costeach|priceeach|debit)$/.exec(field || '');
      if (m && puMarkLine(parseInt(m[1], 10), m[2], message)) { return; }
      if (field === 'lines' || m) { puMarkLinesError(message); }
    }

    function puValidate() {
      puClearInvalid();

      var sup = String($('#puSupplier').val() || '');
      if (!sup) { puMark('supplierid', null); return false; }

      var date = $.trim($('#puDate').val());
      if (!realDate(date)) { puMark('purchasedate', null); return false; }

      var $rows = $('#puLinesBody tr.line-row');
      if (!$rows.length) { puMarkLinesError('Add at least one line.'); return false; }
      if ($rows.length > CFG.maxLines) { puMarkLinesError('A purchase can have at most ' + CFG.maxLines + ' lines.'); return false; }

      var total = 0n, ok = true, sums = {};
      $rows.each(function (i) {
        var n = i + 1, v = puLineValues($(this));
        if (!v.item || !PLIVE[String(v.item)]) { puMarkLine(n, 'livestock', null); ok = false; return false; }
        if (!v.debit) { puMarkLine(n, 'debit', null); ok = false; return false; }
        if (!puQtyOk(v)) { puMarkLine(n, 'quantity', 'Quantity must be a whole number greater than 0.'); ok = false; return false; }
        sums[v.item] = (sums[v.item] || 0) + Number(v.qty);
        var a = PLIVE[String(v.item)];
        if (a.currentstock + sums[v.item] > CFG.maxStock) {
          puMarkLine(n, 'quantity', 'Cannot purchase: ' + a.name + ' stock would exceed ' + fmtInt(CFG.maxStock) + '.');
          ok = false; return false;
        }
        if (!RE_PRICE.test(v.cost)) { puMarkLine(n, 'costeach', null); ok = false; return false; }
        if (!RE_PRICE.test(v.price)) { puMarkLine(n, 'priceeach', null); ok = false; return false; }
        total += BigInt(v.qty) * toMinor(v.cost, 2);
      });
      if (!ok) { return false; }
      if (total > MAX_TOTAL) { puMarkLinesError('The purchase total is too large.'); return false; }
      if (!puCalcOk) { puMarkLinesError(puCalcMsg || 'The line totals are still being calculated. Please wait.'); return false; }

      var paidRaw = $.trim($('#puPaid').val()) || '0';
      if (!RE_PAID.test(paidRaw)) { puMark('paidamount', null); return false; }
      var paid = toMinor(paidRaw, 2);
      if (paid > total) { puMark('paidamount', 'Paid amount cannot be more than the purchase total.'); return false; }
      if (paid < total && !$('#puPayable').val()) { puMark('payableaccountid', null); return false; }
      if (sup === 'none' && paid !== total) { puMark('paidamount', 'A purchase without a supplier must be paid in full.'); return false; }
      if (paid > 0n && !$('#puAccount').val()) { puMark('paidfromaccountid', null); return false; }
      var balMsg = puBalanceMessage(paid);
      if (balMsg) { puBalanceFlagged = true; puMark('paidamount', balMsg); return false; }
      return true;
    }

    /* Save (new) or update (edit): sends costeach per line; afterwards the purchase view opens */
    $('#purchaseForm').off('submit').on('submit', function (e) {
      e.preventDefault();
      if (puSaving || !puValidate()) { return; }

      var lines = [];
      $('#puLinesBody tr.line-row').each(function () {
        var v = puLineValues($(this));
        lines.push({ livestockid: v.item, quantity: v.qty, costeach: v.cost, priceeach: v.price, debitaccountid: v.debit });
      });

      var data = {
        action: puEditId ? 'purchaseupdate' : 'purchasesave',
        supplierid: $('#puSupplier').val(),
        purchasedate: $.trim($('#puDate').val()),
        reference: $.trim($('#puRef').val()),
        paidamount: $.trim($('#puPaid').val()) || '0',
        paidfromaccountid: $('#puAccount').val() || 0,
        payableaccountid: $('#puPayable').val() || 0,
        note: $.trim($('#puNote').val()),
        lines: JSON.stringify(lines)
      };
      if (puEditId) { data.purchaseid = puEditId; }

      var ok = false;
      puSaving = true;
      $('#btnSavePurchase').prop('disabled', true);
      api(data).done(function (res) {
        if (res.success) {
          ok = true;
          toastr.success(res.message);
          var back = puBack;
          puBack = '';
          afterChange();
          openPurchaseView(res.purchaseid, back === '#purchaseViewModal' ? PVBACK : back);
          return;
        }
        if (res.field === 'paidamount' && /^Insufficient/.test(res.message || '')) { puBalanceFlagged = true; }
        puShowServerError(res.field, res.message);
        toastr.error(res.message);
        if (res.field === 'paidamount' || /^lines/.test(res.field || '')) { puRefreshLookups(); }
      }).always(function () {
        puSaving = false;
        if (ok) { $('#btnSavePurchase').prop('disabled', true); } else { puRecalc(); }
      });
    });

    /* Edit purchase: each line opens with its saved Cost Each */
    function openPurchaseEdit(id, back) {
      if (puOpening) { return; }
      puOpening = true;
      api({ action: 'purchaseeditlookups', purchaseid: id }).done(function (res) {
        if (!res.success) { if (res.blocked) { toastr.warning(res.message); } else { toastr.error(res.message); } return; }
        var d = res.data, p = d.purchase;
        PL = { suppliers: d.suppliers, livestock: d.livestock, accounts: d.accounts };
        puEditId = id; puBack = back || ''; puManual = !!d.manual; puSaving = false;
        $('#purchaseForm')[0].reset();
        puClearInvalid();
        $('#puLinesBody').empty();
        puFillSelects();
        $('#purchaseModalTitle').text('Edit Purchase #' + p.purchaseid);
        $('#puSupplier').val(p.nosupplier ? 'none' : String(p.supplierid));
        $('#puDate').val(p.purchasedate);
        $('#puRef').val(p.reference);
        $('#puNote').val(p.note);
        JA = d.jaccounts || JA;
        jaFill('#puPayable', 'payable', 'Select account', d.payableaccountid, JA.defaults.payable);
        $.each(d.lines, function (i, l) { puAddLine(l.livestockid, l.quantity, l.costeach, l.priceeach, l.debitaccountid); });
        $('#puPaid').val(p.paid);
        $('#puAccount').val(p.accountid > 0 && PACC[String(p.accountid)] ? String(p.accountid) : '');
        $('#puPaid, #puAccount').prop('disabled', puManual);
        puSupplierHelp();
        puRecalc();
        if (puManual) { toastr.info('The paid amount and account cannot change here: this purchase has payments entered on the Payments page.'); }
        gotoModal('#purchaseModal');
      }).always(function () { puOpening = false; });
    }

    /* Purchase view / print / export: Cost Each and Line total columns, "Total" instead of "Purchase Cost" */
    function pvTotalsText() {
      var p = PV.data.purchase;
      return 'Total ' + moneyS(p.total) + ' | Paid ' + moneyS(p.paid) + ' | Balance due ' + moneyS(p.balance) + ' (' + p.status + ')';
    }

    function renderPurchaseView(data) {
      var p = data.purchase;
      PV.id = p.purchaseid;
      PV.data = data;
      $('#purchaseViewTitle').text('Purchase #' + p.purchaseid);
      docBrand('pv');
      $('#pvNo').text(p.purchaseid);
      $('#pvDate').text(p.purchasedate);
      $('#pvSupplier').text(p.suppliername);
      $('#pvRef').text(p.reference || '-');
      $('#pvAccount').text(p.account || '-');
      $('#pvNote').text(p.note || '-');

      if (!pvDT) {
        pvDT = initDocLines('#pvLinesTable', '#pvBtns', {
          title: pvTitleText, top: pvHeaderText, bottom: pvTotalsText,
          file: function () { return 'Purchase-' + PV.id; }, printClass: 'pview-open',
          priceKey: 'costeach', totalKey: 'linetotal'
        });
      }
      var rows = $.map(data.lines, function (l, i) {
        return { n: i + 1, name: l.name, type: l.type, quantity: l.quantity, costeach: l.costeach, linetotal: l.linetotal };
      });
      pvDT.clear().rows.add(rows).draw(false);

      $('#pvTotal').text(moneyS(p.total));
      $('#pvPaid').text(moneyS(p.paid));
      $('#pvBalance').text(moneyS(p.balance));
      $('#pvStatus').text(p.status).removeClass('st-active st-soon st-expired').addClass(statusCls(p.status));

      $('#btnPvEdit').prop('disabled', !p.editable).attr('title', p.editable ? 'Edit purchase' : PEDIT_MSG);
      $('#btnPvDelete').prop('disabled', !p.deletable).attr('title', p.deletable ? 'Delete purchase' : PEDIT_MSG);
      $('#pvActionHelp').text(p.editable && p.deletable ? '' : PEDIT_MSG + '.');
    }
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
.input-group > .select2-container { flex: 1 1 auto; width: 1% !important; }
.lines-table .select2-container--bootstrap4 .select2-selection { min-height: 34px; }
.lines-table .select2-container--bootstrap4 .select2-selection--single .select2-selection__rendered { line-height: 32px; font-size: 14px; }
.is-invalid + .select2-container--bootstrap4 .select2-selection { border-color: var(--danger) !important; }
</style>
<script nonce="<?= $n ?>">
(function () {
    if (!$.fn.select2) { return; }   // CDN not loaded: the plain selects keep working

    /* Make one or more selects searchable (inside their modal, so the search box can take focus) */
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

    /* When the old code sets a value with .val(), the searchable box shows it too (no other code changes) */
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

    /* Header selects */
    s2('#puSupplier');
    s2('#saCustomer');
    s2('#quCustomer');

    /* Line selects: every new line becomes searchable (wraps the existing functions, logic unchanged) */
    var oldPuAddLine = puAddLine;
    puAddLine = function () {
      var $tr = oldPuAddLine.apply(this, arguments);
      if ($tr) { s2($tr.find('.pl-livestock')); }
      return $tr;
    };
    var oldSaAddLine = saAddLine;
    saAddLine = function () {
      var $tr = oldSaAddLine.apply(this, arguments);
      if ($tr) { s2($tr.find('.sl-livestock')); }
      return $tr;
    };

    /* Quotation lines: every new line becomes searchable (wraps the existing function, logic unchanged) */
    var oldQuAddLine = quAddLine;
    quAddLine = function () {
      var $tr = oldQuAddLine.apply(this, arguments);
      if ($tr) { s2($tr.find('.ql-livestock')); }
      return $tr;
    };

    /* After the modal rebuilds its options, show the real current value */
    $('#purchaseModal, #saleModal, #quotationModal').on('show.bs.modal shown.bs.modal', function () {
      $(this).find('select.select2-hidden-accessible').trigger('change.select2');
    });
})();
</script>
<!-- ===================== Livestock Adjustments: list, new, edit, delete ===================== -->
<script nonce="<?= $n ?>">
(function () {
    'use strict';
    var dt = null, editId = 0, back = '', opening = false, saving = false, del = { id: 0, back: '', busy: false };
    var FIELDS = {
      livestockid: '#laLivestock', adjustmenttype: '#laType', adjustmentdate: '#laDate', quantity: '#laQty', costeach: '#laCost',
      reason: '#laReason', note: '#laNote', inventoryaccountid: '#laInv', counteraccountid: '#laCtr'
    };

    function typeCls(t) { return t === 'Increase' ? 'st-active' : 'st-expired'; }
    function liveById(id) {
      var r = null;
      table.rows().every(function () { if (Number(this.data().livestockid) === Number(id)) { r = this.data(); } });
      return r;
    }
    function clearInvalid() {
      $('#laForm .form-control').removeClass('is-invalid');
      $('#laForm .invalid-feedback').each(function () { var d = $(this).attr('data-default'); if (d) { $(this).text(d); } });
    }
    function mark(sel, msg) {
      var $c = $(sel).addClass('is-invalid');
      if (msg) { $c.siblings('.invalid-feedback').first().text(msg); }
      $c.trigger('focus');
    }

    function fillLivestock(sel) {
      var h = '<option value="">Select livestock</option>';
      table.rows().every(function () {
        var r = this.data();
        h += '<option value="' + Number(r.livestockid) + '">' + esc(r.name + ' (' + r.type + ', ' + r.stage + ')') + '</option>';
      });
      $('#laLivestock').html(h).val(sel ? String(sel) : '');
    }

    // Counter account follows the type: Increase = gain (Revenue), Decrease = loss (Expense)
    function fillCounter(keep) {
      var t = $('#laType').val(), key = t === 'Increase' ? 'revenue' : 'cogs';
      $('#laCtr').html(jaOpts(key, t === 'Increase' ? 'Select gain account' : (t === 'Decrease' ? 'Select loss account' : 'Select type first')));
      if (t) { jaSet('#laCtr', keep, JA.defaults[key]); }
      $('#laCtrLabel').text(t === 'Increase' ? 'Gain Account (Revenue)' : (t === 'Decrease' ? 'Loss Account (Expense)' : 'Gain / Loss Account'));
      $('#laInvBadge').prop('hidden', !t).text(t === 'Increase' ? 'Debit' : 'Credit').toggleClass('rmp-dr', t === 'Increase').toggleClass('rmp-cr', t === 'Decrease');
      $('#laCtrBadge').prop('hidden', !t).text(t === 'Increase' ? 'Credit' : 'Debit').toggleClass('rmp-cr', t === 'Increase').toggleClass('rmp-dr', t === 'Decrease');
      $('#laCost').prop('readonly', t === 'Decrease');
    }

    function recalc() {
      var t = $('#laType').val(), q = $.trim($('#laQty').val()), r = liveById($('#laLivestock').val()), total = 0n;
      var qOk = RE_QTY.test(q) && /[1-9]/.test(q);
      if (t === 'Decrease') { $('#laCost').val(r ? r.costeach : '0.00'); }
      var c = $.trim($('#laCost').val());
      if (qOk && RE_PRICE.test(c)) { total = BigInt(q) * toMinor(c, 2); }
      $('#laTotal').val(minorMoney(total));
      $('#laInfo').prop('hidden', !r).text(r ? 'On hand: ' + fmtInt(r.currentstock) + ' animals | Cost each: ' + moneyS(r.costeach) + (editId ? ' (stock includes this adjustment)' : '') : '');

      var inv = $('#laInv')[0], ctr = $('#laCtr')[0], $b = $('#laJournal').empty(), dr = 0n, cr = 0n;
      function nm(sel, ph) { return sel.value ? sel.options[sel.selectedIndex].text : ph; }
      function row(name, d, c2) {
        $b.append($('<tr>').append(
          $('<td>').css('padding-left', c2 > 0n ? '32px' : '').text(name),
          $('<td class="text-right">').text(d > 0n ? minorPlain(d) : ''),
          $('<td class="text-right">').text(c2 > 0n ? minorPlain(c2) : '')));
        dr += d; cr += c2;
      }
      if (!t || total <= 0n) {
        $b.append($('<tr>').append($('<td colspan="3">').text(!t ? 'Choose the type and enter the quantity to see the entry.' : 'No journal entry is written when the total cost is 0.')));
      } else if (t === 'Increase') {
        row(nm(inv, 'Inventory account not selected'), total, 0n);
        row(nm(ctr, 'Gain account not selected'), 0n, total);
      } else {
        row(nm(ctr, 'Loss account not selected'), total, 0n);
        row(nm(inv, 'Inventory account not selected'), 0n, total);
      }
      $('#laDr').text(minorPlain(dr));
      $('#laCr').text(minorPlain(cr));
    }

    function resetForm() {
      $('#laForm')[0].reset();
      clearInvalid();
      $('#laInv').html(jaOpts('inventory', 'Select account'));
      jaSet('#laInv', 0, JA.defaults.inventory);
      fillCounter('');
    }

    function openNew(b) {
      if (opening) { return; }
      opening = true;
      lslLoad(true).done(function () {
        editId = 0; back = b || '';
        fillLivestock(0);
        resetForm();
        $('#laTitle').text('New Livestock Adjustment');
        $('#laDate').val(ymd(new Date()));
        recalc();
        gotoModal('#livestockAdjModal');
      }).always(function () { opening = false; });
    }

    function openEdit(id, b) {
      if (opening) { return; }
      opening = true;
      lslLoad(true).done(function () {
        api({ action: 'ladjget', adjustmentid: id }).done(function (res) {
          if (!res.success) { toastr.error(res.message); return; }
          var a = res.data;
          editId = id; back = b || '';
          fillLivestock(a.livestockid);
          resetForm();
          $('#laTitle').text('Edit Livestock Adjustment #' + id);
          $('#laType').val(a.adjustmenttype);
          fillCounter(a.counteraccountid);
          jaSet('#laInv', a.inventoryaccountid, 0);
          $('#laDate').val(a.adjustmentdate);
          $('#laQty').val(a.quantity);
          $('#laCost').val(a.costeach);
          $('#laReason').val(a.reason);
          $('#laNote').val(a.note);
          recalc();
          gotoModal('#livestockAdjModal');
        }).always(function () { opening = false; });
      }).fail(function () { opening = false; });
    }

    $('#laType').on('change', function () { fillCounter(''); if ($(this).val() === 'Increase') { $('#laCost').val('0.00'); } recalc(); });
    $('#laLivestock, #laQty, #laCost, #laInv, #laCtr').on('input change', recalc);
    $('#laForm .form-control').on('input change', function () { $(this).removeClass('is-invalid'); });

    /* ---------- Save ---------- */
    $('#laForm').on('submit', function (e) {
      e.preventDefault();
      if (saving) { return; }
      clearInvalid();
      var t = $('#laType').val(), q = $.trim($('#laQty').val()), r = liveById($('#laLivestock').val());
      if (!$('#laLivestock').val()) { mark(FIELDS.livestockid); return; }
      if (!t) { mark(FIELDS.adjustmenttype); return; }
      if (!realDate($.trim($('#laDate').val()))) { mark(FIELDS.adjustmentdate); return; }
      if (!(RE_QTY.test(q) && /[1-9]/.test(q))) { mark(FIELDS.quantity); return; }
      if (t === 'Increase' && !RE_PRICE.test($.trim($('#laCost').val()))) { mark(FIELDS.costeach); return; }
      if (t === 'Decrease' && !editId && r && Number(q) > Number(r.currentstock)) { mark(FIELDS.quantity, 'Not enough stock: only ' + fmtInt(r.currentstock) + ' of ' + r.name + ' available.'); return; }
      if ($.trim($('#laReason').val()) === '') { mark(FIELDS.reason); return; }
      if (!$('#laInv').val()) { mark(FIELDS.inventoryaccountid); return; }
      if (!$('#laCtr').val()) { mark(FIELDS.counteraccountid); return; }

      saving = true;
      var $btn = $('#btnSaveLadj').prop('disabled', true);
      api({
        action: 'ladjsave', adjustmentid: editId, livestockid: $('#laLivestock').val(), adjustmenttype: t, quantity: q,
        costeach: $.trim($('#laCost').val()), adjustmentdate: $.trim($('#laDate').val()), reason: $.trim($('#laReason').val()),
        note: $.trim($('#laNote').val()), inventoryaccountid: $('#laInv').val(), counteraccountid: $('#laCtr').val()
      }).done(function (res) {
        if (res.success) {
          toastr.success(res.message);
          afterChange();
          if (dt) { dt.ajax.reload(null, false); }
          $('#livestockAdjModal').modal('hide');   // the hidden handler returns to the list
          return;
        }
        if (FIELDS[res.field]) { mark(FIELDS[res.field], res.message); }
        toastr.error(res.message);
      }).always(function () { saving = false; $btn.prop('disabled', false); });
    });

    $('#livestockAdjModal').on('hidden.bs.modal', function () {
      if (navigating) { return; }
      var b = back; back = '';
      if (b) { $(b).modal('show'); }
    });

    /* ---------- List ---------- */
    function actions(row) {
      var n = Number(row.id);
      return '<button type="button" class="btn btn-secondary act-btn btn-la-edit" data-id="' + n + '" title="Edit adjustment" aria-label="Edit adjustment #' + n + '"><i class="fas fa-edit" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-danger act-btn btn-la-del" data-id="' + n + '" title="Delete adjustment" aria-label="Delete adjustment #' + n + '"><i class="fas fa-trash" aria-hidden="true"></i></button>';
    }
    function initList() {
      var exp = { columns: [0, 1, 2, 3, 4, 5, 6, 7], orthogonal: 'export' };
      dt = $('#ladjTable').DataTable({
        ajax: {
          url: URL_SELF, type: 'POST',
          data: function (d) { d.action = 'ladjlist'; d.csrf_token = CSRF; },
          cache: false, dataSrc: 'data',
          error: function (xhr) { toastr.error('The adjustments list could not be loaded (HTTP ' + (xhr && xhr.status) + ').'); }
        },
        columns: [
          { data: 'id' },
          { data: 'adjustmentdate', className: 'text-nowrap' },
          { data: 'name', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          { data: 'adjustmenttype', render: function (d, type) { return type === 'display' ? '<span class="badge ' + typeCls(d) + '">' + esc(d) + '</span>' : d; } },
          { data: 'quantity', className: 'text-right', render: function (d, type) { return type === 'display' ? fmtInt(d) : d; } },
          moneyCol('costeach'), moneyCol('totalcost'),
          { data: 'reason', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          { data: null, orderable: false, searchable: false, className: 'text-center text-nowrap', render: function (d, type, row) { return actions(row); } }
        ],
        order: [[0, 'desc']],
        pageLength: 10,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
        dom: "<'dt-top'<'dt-len'l><'dt-btns'B><'dt-find'f>><'table-scroll'tr><'row mt-2'<'col-md-5'i><'col-md-7'p>>",
        buttons: [
          { extend: 'copyHtml5',  className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-copy"></i> Copy',        title: 'Livestock Adjustments', exportOptions: exp },
          { extend: 'csvHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-csv"></i> CSV',     filename: 'Livestock-Adjustments', exportOptions: exp },
          { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', title: 'Livestock Adjustments', filename: 'Livestock-Adjustments', exportOptions: exp },
          { extend: 'pdfHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF',     title: 'Livestock Adjustments', filename: 'Livestock-Adjustments', orientation: 'landscape', exportOptions: exp },
          { extend: 'print',      className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-print"></i> Print',      title: 'Livestock Adjustments', exportOptions: exp }
        ],
        language: { search: 'Search:', searchPlaceholder: 'Search adjustments...', emptyTable: 'No adjustments found' }
      });
    }

    $('#btnAdjustments').on('click', function () { $('#ladjListModal').modal('show'); });
    $('#ladjListModal').on('shown.bs.modal', function () {
      if (!dt) { initList(); return; }
      dt.ajax.reload(null, false);
      dt.columns.adjust();
    });
    $('#laNew').on('click', function () { openNew('#ladjListModal'); });
    $('#ladjTable tbody').on('click', '.btn-la-edit', function () { openEdit(Number($(this).attr('data-id')), '#ladjListModal'); });
    $('#ladjTable tbody').on('click', '.btn-la-del', function () {
      var d = dt.row($(this).closest('tr')).data();
      del = { id: Number(d.id), back: '#ladjListModal', busy: false };
      $('#ldNo').text('#' + d.id);
      $('#ldName').text(d.name + ' ' + d.adjustmenttype + ' ' + d.quantity);
      gotoModal('#ladjDeleteModal');
    });

    /* ---------- Delete ---------- */
    $('#ladjDeleteModal').on('hidden.bs.modal', function () {
      if (navigating) { return; }
      var t = del.back; del.id = 0;
      if (t) { $(t).modal('show'); }
    });
    $('#btnConfirmLadjDelete').on('click', function () {
      if (del.busy || !del.id) { return; }
      del.busy = true;
      var $btn = $(this).prop('disabled', true);
      api({ action: 'ladjdelete', adjustmentid: del.id }).done(function (res) {
        if (res.success) { toastr.success(res.message); afterChange(); if (dt) { dt.ajax.reload(null, false); } }
        else if (res.blocked) { toastr.warning(res.message); }
        else { toastr.error(res.message); }
        $('#ladjDeleteModal').modal('hide');
      }).fail(function () {
        $('#ladjDeleteModal').modal('hide');
      }).always(function () { del.busy = false; $btn.prop('disabled', false); });
    });

    recalc();
})();
</script>
<!-- ===================== Livestock Expenses: list, new, edit, delete ===================== -->
<script nonce="<?= $n ?>">
(function () {
    'use strict';
    var dt = null, editId = 0, back = '', opening = false, saving = false, ACC = {}, editLid = 0, editCap = 0n;
    var del = { id: 0, back: '', busy: false };
    var FIELDS = {
      livestockid: '#leLivestock', expensedate: '#leDate', expensetype: '#leType', treatment: '#leTreatment', payee: '#lePayee',
      description: '#leDesc', amount: '#leAmount', paidamount: '#lePaid', paidfromaccountid: '#leAccount',
      debitaccountid: '#leDebit', payableaccountid: '#lePayable', note: '#leNote'
    };

    function clearInvalid() {
      $('#leForm .form-control').removeClass('is-invalid');
      $('#leForm .invalid-feedback').each(function () { var d = $(this).attr('data-default'); if (d) { $(this).text(d); } });
    }
    function mark(sel, msg) {
      var $c = $(sel).addClass('is-invalid');
      if (msg) { $c.siblings('.invalid-feedback').first().text(msg); }
      $c.trigger('focus');
    }
    function liveById(id) {
      var r = null;
      table.rows().every(function () { if (Number(this.data().livestockid) === Number(id)) { r = this.data(); } });
      return r;
    }
    function fillLivestock(sel) {
      var h = '<option value="">Select livestock</option>';
      table.rows().every(function () {
        var r = this.data();
        h += '<option value="' + Number(r.livestockid) + '">' + esc(r.name + ' (' + r.type + ', ' + r.stage + ')') + '</option>';
      });
      $('#leLivestock').html(h).val(sel ? String(sel) : '');
    }
    function fillAccounts(list) {
      var h = '<option value="">Select account</option>';
      ACC = {};
      $.each(list || [], function (i, r) {
        h += '<option value="' + Number(r.accountid) + '">' + esc(r.code + ' ' + r.accountname) + '</option>';
        ACC[String(r.accountid)] = { balance: toMinorSigned(r.balance), label: r.code + ' ' + r.accountname };
      });
      $('#leAccount').html(h);
    }
    // Debit account follows the treatment: Capitalize = inventory, Expense = expense account
    function fillDebit(keep) {
      var tr = $('#leTreatment').val(), key = tr === 'Capitalize' ? 'inventory' : (tr === 'Expense' ? 'cogs' : '');
      if (!key) { $('#leDebit').html('<option value="">Select treatment first</option>'); }
      else { $('#leDebit').html(jaOpts(key, 'Select account')); jaSet('#leDebit', keep, JA.defaults[key]); }
      $('#leDebitLabel').text(tr === 'Capitalize' ? 'Debit Account: Inventory' : (tr === 'Expense' ? 'Debit Account: Expense' : 'Debit Account'));
    }
    function fillPayable(keep) {
      $('#lePayable').html(jaOpts('payable', 'Select account'));
      jaSet('#lePayable', keep, JA.defaults.payable);
    }

    function recalc() {
      var tr = $('#leTreatment').val(), lid = $('#leLivestock').val(), r = liveById(lid);
      var aRaw = $.trim($('#leAmount').val()), pRaw = $.trim($('#lePaid').val()) || '0';
      var amt = RE_PAID.test(aRaw) ? toMinor(aRaw, 2) : 0n, paid = RE_PAID.test(pRaw) ? toMinor(pRaw, 2) : 0n;
      var due = amt - paid; if (due < 0n) { due = 0n; }
      $('#leDue').val(minorMoney(due));

      var info = '';
      if (r) {
        info = 'On hand: ' + fmtInt(r.currentstock) + ' animals | Cost each: ' + moneyS(r.costeach);
        var stock = BigInt(r.currentstock);
        if (tr === 'Capitalize' && amt > 0n && stock > 0n) {
          var base = stock * toMinor(r.costeach, 2) - (Number(lid) === editLid ? editCap : 0n);
          if (base < 0n) { base = 0n; }
          info += ' | New cost each: ' + minorMoney((2n * (base + amt) + stock) / (2n * stock));
        }
        if (tr === 'Capitalize' && stock <= 0n) { info += ' | Capitalize needs animals in stock.'; }
      }
      $('#leInfo').prop('hidden', !r).text(info);

      var acc = ACC[String($('#leAccount').val() || '')];
      $('#leAccountHelp').text(acc ? 'Available balance: ' + minorMoney(acc.balance) : '');
      $('#leAccountReq').prop('hidden', paid <= 0n);

      var deb = $('#leDebit')[0], pay = $('#lePayable')[0], fr = $('#leAccount')[0], $b = $('#leJournal').empty(), dr = 0n, cr = 0n;
      function nm(sel, ph) { return sel.value ? sel.options[sel.selectedIndex].text : ph; }
      function row(name, d, c2) {
        $b.append($('<tr>').append(
          $('<td>').css('padding-left', c2 > 0n ? '32px' : '').text(name),
          $('<td class="text-right">').text(d > 0n ? minorPlain(d) : ''),
          $('<td class="text-right">').text(c2 > 0n ? minorPlain(c2) : '')));
        dr += d; cr += c2;
      }
      if (!tr || amt <= 0n) {
        $b.append($('<tr>').append($('<td colspan="3">').text('Choose the treatment and enter the amount to see the entry.')));
      } else {
        row(nm(deb, 'Debit account not selected'), amt, 0n);
        if (paid > 0n) { row(nm(fr, 'Paid-from account not selected'), 0n, paid); }
        if (due > 0n) { row(nm(pay, 'Payable account not selected'), 0n, due); }
      }
      $('#leDr').text(minorPlain(dr));
      $('#leCr').text(minorPlain(cr));
    }

    function resetForm() {
      $('#leForm')[0].reset();
      clearInvalid();
      $('#lePaid').val('0');
    }

    function openForm(id, b) {
      if (opening) { return; }
      opening = true;
      api({ action: 'lexpget', expenseid: id }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        var a = res.data, e = a.expense;
        jaTake(a);
        editId = id; back = b || '';
        editLid = e ? Number(e.livestockid) : 0;
        editCap = e ? toMinorSigned(e.capitalizedamount) : 0n;
        fillLivestock(e ? e.livestockid : 0);
        resetForm();
        fillAccounts(a.accounts);
        $('#leTitle').text(e ? 'Edit Livestock Expense #' + id : 'New Livestock Expense');
        if (e) {
          $('#leType').val(e.expensetype);
          $('#leTreatment').val(e.treatment);
          fillDebit(e.debitaccountid);
          fillPayable(e.payableaccountid);
          $('#leDate').val(e.expensedate);
          $('#lePayee').val(e.payee);
          $('#leDesc').val(e.description);
          $('#leAmount').val(e.amount);
          $('#lePaid').val(e.paidamount);
          $('#leAccount').val(e.paidfromaccountid > 0 && ACC[String(e.paidfromaccountid)] ? String(e.paidfromaccountid) : '');
          $('#leNote').val(e.note);
        } else {
          fillDebit('');
          fillPayable('');
          $('#leDate').val(ymd(new Date()));
        }
        recalc();
        gotoModal('#lexpModal');
      }).always(function () { opening = false; });
    }

    $('#leTreatment').on('change', function () { fillDebit(''); recalc(); });
    $('#leLivestock, #leAmount, #lePaid, #leAccount, #leDebit, #lePayable').on('input change', recalc);
    $('#leForm .form-control').on('input change', function () { $(this).removeClass('is-invalid'); });

    /* ---------- Save ---------- */
    $('#leForm').on('submit', function (e) {
      e.preventDefault();
      if (saving) { return; }
      clearInvalid();
      var tr = $('#leTreatment').val(), r = liveById($('#leLivestock').val());
      var aRaw = $.trim($('#leAmount').val()), pRaw = $.trim($('#lePaid').val()) || '0';
      if (!$('#leLivestock').val()) { mark(FIELDS.livestockid); return; }
      if (!realDate($.trim($('#leDate').val()))) { mark(FIELDS.expensedate); return; }
      if (!$('#leType').val()) { mark(FIELDS.expensetype); return; }
      if (!tr) { mark(FIELDS.treatment); return; }
      if (tr === 'Capitalize' && r && Number(r.currentstock) <= 0) { mark(FIELDS.treatment, 'Cannot capitalize: ' + r.name + ' has no animals in stock. Choose Expense instead.'); return; }
      if (!RE_PAID.test(aRaw) || toMinor(aRaw, 2) <= 0n) { mark(FIELDS.amount); return; }
      if (!RE_PAID.test(pRaw)) { mark(FIELDS.paidamount); return; }
      var amt = toMinor(aRaw, 2), paid = toMinor(pRaw, 2);
      if (paid > amt) { mark(FIELDS.paidamount, 'Paid amount cannot be more than the amount.'); return; }
      if (paid > 0n && !$('#leAccount').val()) { mark(FIELDS.paidfromaccountid); return; }
      var acc = ACC[String($('#leAccount').val() || '')];
      if (paid > 0n && acc && paid > acc.balance) {
        mark(FIELDS.paidamount, 'Insufficient balance in ' + acc.label + ': available ' + minorMoney(acc.balance) + ', required ' + minorMoney(paid) + '.');
        return;
      }
      if (!$('#leDebit').val()) { mark(FIELDS.debitaccountid); return; }
      if (paid < amt && !$('#lePayable').val()) { mark(FIELDS.payableaccountid); return; }

      saving = true;
      var $btn = $('#btnSaveLexp').prop('disabled', true);
      api({
        action: 'lexpsave', expenseid: editId, livestockid: $('#leLivestock').val(), expensedate: $.trim($('#leDate').val()),
        expensetype: $('#leType').val(), treatment: tr, payee: $.trim($('#lePayee').val()), description: $.trim($('#leDesc').val()),
        amount: aRaw, paidamount: pRaw, paidfromaccountid: $('#leAccount').val() || 0, payableaccountid: $('#lePayable').val() || 0,
        debitaccountid: $('#leDebit').val() || 0, note: $.trim($('#leNote').val())
      }).done(function (res) {
        if (res.success) {
          toastr.success(res.message);
          afterChange();
          if (dt) { dt.ajax.reload(null, false); }
          $('#lexpModal').modal('hide');   // the hidden handler returns to the list
          return;
        }
        if (FIELDS[res.field]) { mark(FIELDS[res.field], res.message); }
        toastr.error(res.message);
      }).always(function () { saving = false; $btn.prop('disabled', false); });
    });

    $('#lexpModal').on('hidden.bs.modal', function () {
      if (navigating) { return; }
      var b = back; back = '';
      if (b) { $(b).modal('show'); }
    });

    /* ---------- List ---------- */
    function treatCls(t) { return t === 'Capitalize' ? 'st-active' : 'st-soon'; }
    function actions(row) {
      var n = Number(row.id);
      return '<button type="button" class="btn btn-secondary act-btn btn-le-edit" data-id="' + n + '" title="Edit expense" aria-label="Edit expense #' + n + '"><i class="fas fa-edit" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-danger act-btn btn-le-del" data-id="' + n + '" title="Delete expense" aria-label="Delete expense #' + n + '"><i class="fas fa-trash" aria-hidden="true"></i></button>';
    }
    function initList() {
      var exp = { columns: [0, 1, 2, 3, 4, 5, 6, 7, 8], orthogonal: 'export' };
      dt = $('#lexpTable').DataTable({
        ajax: {
          url: URL_SELF, type: 'POST',
          data: function (d) { d.action = 'lexplist'; d.csrf_token = CSRF; },
          cache: false, dataSrc: 'data',
          error: function (xhr) { toastr.error('The expenses list could not be loaded (HTTP ' + (xhr && xhr.status) + ').'); }
        },
        columns: [
          { data: 'id' },
          { data: 'expensedate', className: 'text-nowrap' },
          { data: 'name', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          { data: 'expensetype', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          { data: 'treatment', render: function (d, type) { return type === 'display' ? '<span class="badge ' + treatCls(d) + '">' + esc(d) + '</span>' : d; } },
          { data: 'payee', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          moneyCol('amount'), moneyCol('paid'), moneyCol('balance'),
          { data: null, orderable: false, searchable: false, className: 'text-center text-nowrap', render: function (d, type, row) { return actions(row); } }
        ],
        order: [[0, 'desc']],
        pageLength: 10,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
        dom: "<'dt-top'<'dt-len'l><'dt-btns'B><'dt-find'f>><'table-scroll'tr><'row mt-2'<'col-md-5'i><'col-md-7'p>>",
        buttons: [
          { extend: 'copyHtml5',  className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-copy"></i> Copy',        title: 'Livestock Expenses', exportOptions: exp },
          { extend: 'csvHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-csv"></i> CSV',     filename: 'Livestock-Expenses', exportOptions: exp },
          { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', title: 'Livestock Expenses', filename: 'Livestock-Expenses', exportOptions: exp },
          { extend: 'pdfHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF',     title: 'Livestock Expenses', filename: 'Livestock-Expenses', orientation: 'landscape', exportOptions: exp },
          { extend: 'print',      className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-print"></i> Print',      title: 'Livestock Expenses', exportOptions: exp }
        ],
        language: { search: 'Search:', searchPlaceholder: 'Search expenses...', emptyTable: 'No expenses found' }
      });
    }

    $('#btnExpenses').on('click', function () { $('#lexpListModal').modal('show'); });
    $('#lexpListModal').on('shown.bs.modal', function () {
      if (!dt) { initList(); return; }
      dt.ajax.reload(null, false);
      dt.columns.adjust();
    });
    $('#leNew').on('click', function () { openForm(0, '#lexpListModal'); });
    $('#lexpTable tbody').on('click', '.btn-le-edit', function () { openForm(Number($(this).attr('data-id')), '#lexpListModal'); });
    $('#lexpTable tbody').on('click', '.btn-le-del', function () {
      var d = dt.row($(this).closest('tr')).data();
      del = { id: Number(d.id), back: '#lexpListModal', busy: false };
      $('#ledNo').text('#' + d.id);
      $('#ledName').text(d.name + ' ' + d.expensetype + ' ' + moneyS(d.amount));
      gotoModal('#lexpDeleteModal');
    });

    /* ---------- Delete ---------- */
    $('#lexpDeleteModal').on('hidden.bs.modal', function () {
      if (navigating) { return; }
      var t = del.back; del.id = 0;
      if (t) { $(t).modal('show'); }
    });
    $('#btnConfirmLexpDelete').on('click', function () {
      if (del.busy || !del.id) { return; }
      del.busy = true;
      var $btn = $(this).prop('disabled', true);
      api({ action: 'lexpdelete', expenseid: del.id }).done(function (res) {
        if (res.success) { toastr.success(res.message); afterChange(); if (dt) { dt.ajax.reload(null, false); } }
        else if (res.blocked) { toastr.warning(res.message); }
        else { toastr.error(res.message); }
        $('#lexpDeleteModal').modal('hide');
      }).fail(function () {
        $('#lexpDeleteModal').modal('hide');
      }).always(function () { del.busy = false; $btn.prop('disabled', false); });
    });
})();
</script>
</body>
</html>
<!-- end of pages/livestock.php -->