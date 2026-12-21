<?php

declare(strict_types=1);

/**
 * pages/receiptsreport.php
 * ---------------------------------------------------------------
 * Bushra Farming and Livestock: Receipts Report (sidebar > Reports > Receipts).
 *
 * Read-only report of the receipts table: money received from customers, lenders and suppliers,
 * the same rows as pages/receipts.php. Filters: From, To, Received From, Name, Account.
 * "Paid from deposit" entries are NOT included: no money is received when a deposit is used.
 *
 * LOGIN REQUIRED: Reports > Receipts permission (menu 8, submenu 10), for the page and the AJAX action.
 * Single tenant: no agency id in any query.
 * ---------------------------------------------------------------
 */

if (!defined('DT_ALLOW_CDN')) {
    define('DT_ALLOW_CDN', true); // before db.php sends headers
}

require_once __DIR__ . '/../db.php'; // provides dt_e, dt_nonce, dt_pdo, dt_csrf_*, dt_log_error, dt_describe_throwable

/* ================================================================
 * 1. CONSTANTS
 * ============================================================== */

const DT_MAX_ROWS  = 10000;
const DT_AUTO_NOTE = 'Received with invoice';

const DT_LOGO_FILE = 'bushrofarmingandlivestocklogo.png';
const DT_LOGO_DIRS = ['uploads', 'assets', 'images'];

/** Received From type => [table, id column]. Fixed whitelist, never user input. */
const DT_PARTIES = [
    'Customer' => ['customers', 'customerid'],
    'Lender'   => ['lenders', 'lenderid'],
    'Supplier' => ['suppliers', 'supplierid'],
];

/** Business-rule failure: message is shown to the user. */
final class DtFail extends RuntimeException
{
}

/* ================================================================
 * 2. HELPERS
 * ============================================================== */

if (!function_exists('dt_security_headers')) {
    function dt_security_headers(): void
    {
        $n = dt_nonce();
        header("Content-Security-Policy: default-src 'self'; style-src 'self' 'nonce-{$n}' https://fonts.googleapis.com https://cdn.jsdelivr.net https://cdn.datatables.net https://cdnjs.cloudflare.com; font-src https://fonts.gstatic.com https://cdnjs.cloudflare.com; script-src 'self' 'nonce-{$n}' https://code.jquery.com https://cdn.jsdelivr.net https://cdn.datatables.net https://cdnjs.cloudflare.com; img-src 'self' data:; connect-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: same-origin');
    }
}

/** Run a prepared query with named placeholders. */
function dt_q(PDO $pdo, string $sql, array $params = []): PDOStatement
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return $stmt;
}

/** Send a JSON answer and stop. */
function dt_json(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function dt_fail(string $message): array
{
    return ['success' => false, 'message' => $message];
}

function dt_n(): string
{
    return dt_e(dt_nonce());
}

/** Logo URL: the preferred file name first, then any image whose name contains "logo". */
function dt_find_logo(string $preferred): string
{
    foreach (DT_LOGO_DIRS as $folder) {
        $dir = __DIR__ . '/../' . $folder . '/';
        if (!is_dir($dir)) {
            continue;
        }
        if (is_file($dir . $preferred)) {
            return '../' . $folder . '/' . rawurlencode($preferred);
        }
        foreach (scandir($dir) ?: [] as $file) {
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if (stripos($file, 'logo') !== false && in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'svg', 'gif'], true) && is_file($dir . $file)) {
                return '../' . $folder . '/' . rawurlencode($file);
            }
        }
    }

    return '';
}

/** Company name, address, phone and logo from companyprofile (defaults when missing). */
function dt_company(PDO $pdo, string $fallbackLogo): array
{
    $co = ['name' => 'Bushra Farming and Livestock', 'address' => '', 'phone' => '', 'logo' => $fallbackLogo];
    try {
        $r = dt_q($pdo, 'SELECT companyname, phone, address, logofile FROM companyprofile ORDER BY companyprofileid ASC LIMIT 1')->fetch();
    } catch (PDOException $e) {
        dt_log_error('[receiptsreport company] ' . dt_describe_throwable($e));

        return $co;
    }
    if (!is_array($r)) {
        return $co;
    }
    $name          = trim((string)($r['companyname'] ?? ''));
    $co['name']    = $name !== '' ? $name : $co['name'];
    $co['address'] = trim((string)($r['address'] ?? ''));
    $co['phone']   = trim((string)($r['phone'] ?? ''));

    $file = ltrim(trim((string)($r['logofile'] ?? '')), '/\\');
    if ($file !== '' && !str_contains($file, '..') && is_file(__DIR__ . '/../' . $file)) {
        $co['logo'] = '../' . implode('/', array_map('rawurlencode', explode('/', $file)));
    }

    return $co;
}

/** Company block of the report header, every value escaped. */
function dt_company_html(array $co): string
{
    $html = $co['logo'] !== '' ? '<img class="rp-logo" src="' . dt_e($co['logo']) . '" alt="">' : '';
    $html .= '<div class="rp-name">' . dt_e($co['name']) . '</div>';
    if ($co['address'] !== '') {
        $html .= '<div><b>Address :</b> ' . dt_e($co['address']) . '</div>';
    }
    if ($co['phone'] !== '') {
        $html .= '<div><b>Tel :</b> ' . dt_e($co['phone']) . '</div>';
    }

    return $html;
}

/** Inline SVG icon used by the shell. */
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

/** Keep only the sidebar entries the signed-in user may open. */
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
        $item['subs'] = array_values(array_filter(
            $item['subs'],
            static fn (array $s): bool => dt_has_permission((int)$item['menu'], (int)$s[2])
        ));
        if ($item['subs'] !== []) {
            $allowed[] = $item;
        }
    }

    return $allowed;
}

/* ================================================================
 * 3. DATA AND AJAX ACTION
 * ============================================================== */

/** Amount to integer cents, so sums have no float drift. */
function dt_cents(mixed $value): int
{
    return (int)round((float)$value * 100);
}

function dt_valid_date(string $value): bool
{
    $date = DateTime::createFromFormat('Y-m-d', $value);

    return $date !== false && $date->format('Y-m-d') === $value;
}

/** People with at least one receipt, per type, for the Name filter. */
function dt_report_parties(PDO $pdo): array
{
    $out = [];
    foreach (DT_PARTIES as $type => [$table, $col]) {
        $rows = dt_q(
            $pdo,
            "SELECT p.`{$col}` AS id, p.name FROM `{$table}` p
              WHERE EXISTS (SELECT 1 FROM receipts r WHERE r.receivedfrom = :t AND r.`{$col}` = p.`{$col}`)
           ORDER BY p.name ASC, p.`{$col}` ASC",
            ['t' => $type]
        )->fetchAll();
        $out[$type] = array_map(static fn (array $r): array => ['id' => (int)$r['id'], 'name' => (string)$r['name']], $rows);
    }

    return $out;
}

/** Accounts with at least one receipt (OFF accounts included), sorted by code. */
function dt_report_accounts(PDO $pdo): array
{
    $rows = dt_q(
        $pdo,
        'SELECT a.accountid, a.code, a.accountname FROM accounts a
          WHERE EXISTS (SELECT 1 FROM receipts r WHERE r.accountid = a.accountid)'
    )->fetchAll();
    usort($rows, static fn (array $x, array $y): int => strnatcmp((string)$x['code'], (string)$y['code']));

    return $rows;
}

/**
 * Receipts of a date range with optional type, person and account filters.
 *
 * @throws DtFail On invalid input or too many rows.
 */
function dt_act_report(PDO $pdo): array
{
    $from = trim((string)($_POST['DateFrom'] ?? ''));
    $to   = trim((string)($_POST['DateTo'] ?? ''));
    if (!dt_valid_date($from) || !dt_valid_date($to)) {
        throw new DtFail('A valid date range is required.');
    }
    if ($from > $to) {
        throw new DtFail('The start date cannot be after the end date.');
    }

    $type = trim((string)($_POST['ReceivedFrom'] ?? ''));
    if ($type !== '' && !isset(DT_PARTIES[$type])) {
        throw new DtFail('Select a valid "Received From" type.');
    }

    $where  = ['r.receiptdate >= :df', 'r.receiptdate <= :dt'];
    $params = ['df' => $from, 'dt' => $to];

    // Name filter value is "Type:id", so the same id of two types cannot be mixed up.
    $partyRaw   = trim((string)($_POST['Party'] ?? ''));
    $partyLabel = '';
    if ($partyRaw !== '') {
        if (preg_match('/^(Customer|Lender|Supplier):(\d{1,10})$/D', $partyRaw, $m) !== 1 || ($type !== '' && $type !== $m[1])) {
            throw new DtFail('The selected name does not exist.');
        }
        $type          = $m[1];
        [$table, $col] = DT_PARTIES[$type];
        $name          = dt_q($pdo, "SELECT name FROM `{$table}` WHERE `{$col}` = :id", ['id' => (int)$m[2]])->fetchColumn();
        if ($name === false) {
            throw new DtFail('The selected name does not exist.');
        }
        $partyLabel    = (string)$name;
        $where[]       = "r.`{$col}` = :pid";
        $params['pid'] = (int)$m[2];
    }
    if ($type !== '') {
        $where[]         = 'r.receivedfrom = :type';
        $params['type']  = $type;
    }

    $accRaw       = trim((string)($_POST['AccountId'] ?? ''));
    $accountLabel = '';
    if ($accRaw !== '') {
        if (!ctype_digit($accRaw)) {
            throw new DtFail('The selected account does not exist.');
        }
        $acc = dt_q($pdo, 'SELECT code, accountname FROM accounts WHERE accountid = :id', ['id' => (int)$accRaw])->fetch();
        if (!is_array($acc)) {
            throw new DtFail('The selected account does not exist.');
        }
        $accountLabel  = trim($acc['code'] . ' ' . $acc['accountname']);
        $where[]       = 'r.accountid = :aid';
        $params['aid'] = (int)$accRaw;
    }

    $list = dt_q(
        $pdo,
        "SELECT r.receiptid, r.receiptdate, r.receivedfrom, r.invoiceid, r.note, r.amount,
                CASE r.receivedfrom WHEN 'Supplier' THEN s.name WHEN 'Lender' THEN l.name ELSE c.name END AS partyname,
                a.code AS accountcode, a.accountname
           FROM receipts r
      LEFT JOIN customers c ON c.customerid = r.customerid
      LEFT JOIN suppliers s ON s.supplierid = r.supplierid
      LEFT JOIN lenders l ON l.lenderid = r.lenderid
      LEFT JOIN accounts a ON a.accountid = r.accountid
          WHERE " . implode(' AND ', $where) . '
       ORDER BY r.receiptdate ASC, r.receiptid ASC LIMIT ' . (DT_MAX_ROWS + 1),
        $params
    )->fetchAll();

    if (count($list) > DT_MAX_ROWS) {
        throw new DtFail('Too many rows. Please narrow the dates or the filters.');
    }

    $rows   = [];
    $total  = 0;
    $byType = [];
    foreach ($list as $r) {
        $cents   = dt_cents($r['amount']);
        $rowType = (string)$r['receivedfrom'];
        $total  += $cents;
        $byType[$rowType] = ($byType[$rowType] ?? 0) + $cents;
        $withSale = (string)($r['note'] ?? '') === DT_AUTO_NOTE || (int)$r['invoiceid'] > 0;

        $rows[] = [
            'date'    => substr((string)$r['receiptdate'], 0, 10),
            'receipt' => (int)$r['receiptid'],
            'from'    => $rowType,
            'name'    => (string)($r['partyname'] ?? ''),
            'invoice' => $r['invoiceid'] !== null ? (int)$r['invoiceid'] : null,
            'account' => trim((string)($r['accountcode'] ?? '') . ' ' . (string)($r['accountname'] ?? '')),
            'type'    => $withSale ? 'With sale' : 'Manual',
            'amount'  => round($cents / 100, 2),
        ];
    }

    return [
        'success'      => true,
        'date'         => date('M d, Y'),
        'from'         => date('M d, Y', strtotime($from)),
        'to'           => date('M d, Y', strtotime($to)),
        'fromymd'      => $from,
        'toymd'        => $to,
        'receivedfrom' => $type,
        'party'        => $partyLabel,
        'account'      => $accountLabel,
        'rows'         => $rows,
        'subtotals'    => array_map(static fn (int $c): float => round($c / 100, 2), $byType),
        'total'        => round($total / 100, 2),
    ];
}

/** Dispatch the AJAX request: CSRF check, whitelist, error mapping. */
function dt_handle_post(): never
{
    if (!dt_csrf_valid($_POST['csrf_token'] ?? null)) {
        dt_json(dt_fail('Invalid security token. Refresh the page.'), 403);
    }
    if (($_POST['action'] ?? '') !== 'report') {
        dt_json(dt_fail('Unknown action.'), 400);
    }

    try {
        dt_json(dt_act_report(dt_pdo()));
    } catch (DtFail $e) {
        dt_json(dt_fail($e->getMessage()));
    } catch (Throwable $e) {
        dt_log_error('[receiptsreport report] ' . dt_describe_throwable($e));
        dt_json(dt_fail('Server error. Please try again.'), 500);
    }
}

/* ================================================================
 * 4. REQUEST FLOW
 * ============================================================== */

dt_security_headers();
dt_require_login();
dt_require_permission(8, 10);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'POST') {
    dt_handle_post();
}
if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD, POST');
    dt_json(dt_fail('Method not allowed.'), 405);
}

$logoUrl = dt_find_logo(DT_LOGO_FILE);
try {
    $pdo      = dt_pdo();
    $parties  = dt_report_parties($pdo);
    $accounts = dt_report_accounts($pdo);
    $company  = dt_company($pdo, $logoUrl);
} catch (Throwable $e) {
    dt_log_error('[receiptsreport view] ' . dt_describe_throwable($e));
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Server error. Please try again.';
    exit;
}

$csrf       = dt_csrf_token();
$csrfField  = dt_csrf_field();
$userName   = trim((string)($_SESSION['name'] ?? ''));
$userName   = $userName !== '' ? $userName : (string)($_SESSION['username'] ?? 'User');
$initial    = mb_strtoupper(mb_substr($userName, 0, 1)) ?: 'U';
$agencyName = 'Bushra Farming and Livestock';

/* Sidebar: same menu and permission ids as the other pages. Submenus: [label, page, submenu id]. */
$navigation = dt_filter_navigation([
    ['key' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'home', 'menu' => 1, 'submenu' => 1, 'page' => 'dashboard.php', 'subs' => []],
    ['key' => 'livestock', 'label' => 'Livestock', 'icon' => 'livestock', 'menu' => 3, 'submenu' => 1, 'page' => 'livestock.php', 'subs' => []],
    ['key' => 'farms', 'label' => 'Farms', 'icon' => 'farms', 'menu' => 13, 'submenu' => 1, 'page' => 'farms.php', 'subs' => []],
    ['key' => 'products', 'label' => 'Products', 'icon' => 'products', 'menu' => 4, 'submenu' => 1, 'page' => 'products.php', 'subs' => []],
    ['key' => 'people', 'label' => 'People', 'icon' => 'people', 'menu' => 6, 'subs' => [
        ['Customers', 'customers.php', 1], ['Suppliers', 'suppliers.php', 2], ['Shareholders', 'shareholders.php', 3],
        ['Employees', 'employees.php', 4], ['Lenders', 'lenders.php', 5], ['Investees', 'investees.php', 6],
    ]],
    ['key' => 'workspace', 'label' => 'Workspace', 'icon' => 'workspace', 'menu' => 14, 'submenu' => 1, 'page' => 'workspace.php', 'subs' => []],
    ['key' => 'accounting', 'label' => 'Accounting', 'icon' => 'accounting', 'menu' => 7, 'subs' => [
        ['Chart of Accounts', 'chartofaccounts.php', 1], ['Receipts', 'receipts.php', 2], ['Customer Deposit', 'customerdeposit.php', 9],
        ['Payments', 'payments.php', 3], ['Expenses', 'expenses.php', 4], ['Account Transfer', 'accounttransfer.php', 5],
        ["Owner's Equity", 'equity.php', 6], ['Payrolls', 'payrolls.php', 7], ['Assets', 'assets.php', 8],
        ['General Journal', 'generaljournal.php', 10], ['Investments', 'investments.php', 11],
    ]],
    ['key' => 'reports', 'label' => 'Reports', 'icon' => 'reports', 'menu' => 8, 'subs' => [
        ['Sales Report', 'salesreport.php', 1], ['Purchase Report', 'purchasesreport.php', 2], ['Products Report', 'productsreport.php', 23],
        ['Livestock', 'livestockreport.php', 3], ['Customers', 'customersreport.php', 4], ['Suppliers', 'suppliersreport.php', 5],
        ['Employees', 'employeesreport.php', 6], ['Shareholders', 'shareholdersreport.php', 7], ['Users', 'usersreport.php', 8],
        ['Chart of Accounts', 'chartofaccountsreport.php', 9], ['Receipts', 'receiptsreport.php', 10], ['Deposit Report', 'depositreport.php', 21],
        ['Payments', 'paymentsreport.php', 11], ['Cash Report', 'cashreport.php', 12], ['Expenses', 'expensesreport.php', 13],
        ['Account Transfer', 'accounttransferreport.php', 14], ['Payrolls', 'payrollsreport.php', 15], ['Assets', 'assetsreport.php', 16],
        ['Investments Report', 'investmentsreport.php', 24], ['Farms Report', 'farmsreport.php', 25], ['Trial Balance', 'trialbalance.php', 22],
        ['Income Statement', 'incomestatement.php', 17], ['Equity Statement', 'equitystatement.php', 18],
        ['Balance Sheet', 'balancesheet.php', 19], ['Cash Flow', 'cashflow.php', 20],
    ]],
    ['key' => 'settings', 'label' => 'Settings', 'icon' => 'settings', 'menu' => 9, 'submenu' => 1, 'page' => 'settings.php', 'subs' => []],
]);

$userMenu = array_values(array_filter(
    [['Users', 'users.php', 'users', 1], ['Activities', 'activities.php', 'activities', 2]],
    static fn (array $m): bool => dt_has_permission(10, $m[3])
));

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$cfg       = ['csrf' => $csrf, 'self' => 'receiptsreport.php', 'company' => dt_company_html($company), 'companyName' => $company['name'], 'parties' => $parties];
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$n         = dt_n();

/* ================================================================
 * 5. PAGE
 * ============================================================== */
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title>Receipts Report | Bushra Farming and Livestock</title>
  <?php if ($logoUrl !== ''): ?><link rel="shortcut icon" href="<?= dt_e($logoUrl) ?>"><?php endif; ?>
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&amp;display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@ttskch/select2-bootstrap4-theme@1.5.2/dist/select2-bootstrap4.min.css">
  <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap4.min.css">
  <link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.bootstrap4.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/2.1.4/toastr.min.css">
  <style nonce="<?= $n ?>">
:root {
    --brand-primary: #9d1d22; --brand-primary-dark: #7a1519; --brand-accent: #16a04a; --brand-accent-dark: #0f7a37;
    --text: #4a4f57; --heading: #2a1213; --muted: #6b727b; --line: #e9ecef; --surface: #f6f4f4; --topbar-h: 70px;
}
*, *::before, *::after { box-sizing: border-box; }
html { overflow-x: hidden; min-height: 100%; }
body { --side-w: 240px; --left-w: 240px; margin: 0; background: var(--surface); color: var(--text); font-family: 'Poppins', system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; font-size: 15px; line-height: 1.5; }
body.enlarged { --side-w: 70px; --left-w: 70px; }
h1, h2 { margin: 0; font-weight: 500; color: var(--heading); }
p { margin: 0; }
a, a:hover { color: inherit; text-decoration: none; }
[hidden] { display: none !important; }
.ico { width: 18px; height: 18px; flex: none; display: inline-block; vertical-align: middle; }
:focus-visible { outline: 3px solid var(--brand-accent); outline-offset: 2px; }
.skip-link { position: fixed; top: 8px; left: 8px; z-index: 2000; padding: 10px 16px; background: var(--brand-accent-dark); color: #fff; transform: translateY(-200%); }
.skip-link:focus { transform: translateY(0); color: #fff; }

.topbar { position: fixed; top: 0; left: 0; right: 0; height: var(--topbar-h); z-index: 999; display: flex; }
.topbar-left { flex: none; width: var(--left-w); background: #fff; border-right: 1px solid var(--line); display: flex; align-items: center; justify-content: center; }
.topbar-left a { display: flex; align-items: center; justify-content: center; height: 100%; width: 100%; padding: 0 8px; }
.topbar-left img { height: 46px; width: auto; max-width: 100%; object-fit: contain; }
.brand-text { font-weight: 600; font-size: 14px; line-height: 1.2; color: var(--brand-primary); text-align: center; }
body.enlarged .brand-text { display: none; }
.navbar-custom { flex: 1; min-width: 0; display: flex; align-items: center; justify-content: space-between; background: #fff; padding: 0 12px 0 0; box-shadow: 0 2px 3px -2px rgba(0,0,0,.18); }
.menu-btn { border: 0; background: #fff; color: var(--brand-primary); cursor: pointer; height: 100%; width: 60px; display: grid; place-items: center; }
.menu-btn .ico { width: 24px; height: 24px; }
.nav-user { position: relative; }
.nav-user-btn { display: flex; align-items: center; gap: 10px; border: 0; background: none; padding: 4px 8px; cursor: pointer; }
.avatar { width: 36px; height: 36px; background: var(--brand-primary); color: #fff; display: grid; place-items: center; font-weight: 600; font-size: 14px; }
.user-name { max-width: 170px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 500; color: var(--heading); }
.chev { width: 14px; height: 14px; color: var(--muted); }
.user-dropdown { display: none; position: absolute; right: 0; top: calc(100% + 10px); min-width: 230px; background: #fff; border: 1px solid rgba(0,0,0,.08); border-top: 3px solid var(--brand-accent); box-shadow: 0 8px 24px rgba(0,0,0,.14); padding: 6px 0; z-index: 1000; }
.user-dropdown.show { display: block; }
.user-head { padding: 8px 20px 10px; font-weight: 500; color: var(--heading); }
.dropdown-agency { font-size: 13.5px; font-weight: 400; color: var(--muted); }
.user-sep { height: 1px; background: var(--line); margin: 6px 0; }
.user-item { display: flex; align-items: center; gap: 10px; width: 100%; padding: 9px 20px; background: none; border: 0; text-align: left; cursor: pointer; }
.user-item:hover { background: var(--surface); color: var(--brand-primary); }
.user-item.danger { color: var(--brand-primary); }

.side-menu { position: fixed; top: var(--topbar-h); bottom: 0; left: 0; width: 240px; background: #fff; border-right: 1px solid var(--line); overflow-y: auto; overflow-x: hidden; padding: 10px 0 30px; z-index: 10; transition: transform .25s ease; }
.side-menu ul { list-style: none; margin: 0; padding: 0; }
.side-menu a, .side-menu .nav-btn { display: flex; align-items: center; gap: 12px; width: 100%; padding: 13px 20px; color: var(--text); background: none; border: 0; border-left: 4px solid transparent; text-align: left; cursor: pointer; }
.side-menu .ico { color: var(--brand-primary); }
.side-menu a:hover, .side-menu .nav-btn:hover, .side-menu .nav-btn[aria-expanded="true"] { color: var(--brand-primary); background: var(--surface); }
.side-menu a.active { color: var(--brand-primary); background: rgba(157,29,34,.08); font-weight: 600; }
.side-menu a span, .side-menu .nav-btn span { white-space: nowrap; }
.side-menu .nav-btn > .ico:last-child { margin-left: auto; width: 14px; height: 14px; color: var(--muted); }
.side-menu .nav-btn[aria-expanded="true"] > .ico:last-child { transform: rotate(180deg); }
.side-menu .sub { display: none; background: var(--surface); }
.side-menu .sub.show { display: block; }
.side-menu .sub a { padding: 9px 20px 9px 56px; font-size: 14px; }
.backdrop { display: none; }

.content-page { margin-left: var(--side-w); min-height: 100vh; display: flex; flex-direction: column; }
.content { flex: 1; min-width: 0; padding: var(--topbar-h) 20px 10px; }
.page-title-box { padding: 22px 0 18px; }
.page-title { font-size: 24px; line-height: 34px; }
.page-sub { color: var(--muted); }
.card { background: #fff; min-width: 0; border: 0; border-radius: 0; box-shadow: 0 -3px 31px 0 rgba(0,0,0,.04), 0 6px 20px 0 rgba(0,0,0,.03); }
.card-body { padding: 20px; }
.header-title { font-size: 17px; font-weight: 600; color: var(--brand-primary); margin-bottom: 14px; }
.btn { border-radius: 0; font-size: 14px; font-weight: 500; }
.btn-primary, .btn-primary:disabled { background: var(--brand-primary); border-color: var(--brand-primary); color: #fff; }
.btn-primary:hover, .btn-primary:focus { background: var(--brand-primary-dark); border-color: var(--brand-primary-dark); color: #fff; box-shadow: none; }
.btn-secondary, .btn-secondary:hover, .btn-secondary:focus { background: #545b64; border-color: #545b64; color: #fff; }
label { color: var(--heading); font-weight: 500; font-size: 14px; }
.form-control { border: 1px solid var(--line); border-radius: 0; font-size: 15px; }
.form-control:focus { border-color: var(--brand-accent); box-shadow: 0 0 0 2px rgba(22,160,74,.35); }
.dt-buttons .btn { font-size: 13px; padding: 3px 10px; }
.select2-container { width: 100% !important; }
.select2-container--bootstrap4 .select2-selection { border-radius: 0; border-color: var(--line); }
.select2-container--bootstrap4 .select2-selection--single { height: 38px !important; }
.select2-container--bootstrap4 .select2-selection--single .select2-selection__rendered { line-height: 36px; }
.select2-container--bootstrap4 .select2-results__option--highlighted[aria-selected] { background: var(--brand-primary); }
.toast-error { background-color: var(--brand-primary); }
.footer { border-top: 1px solid rgba(112,112,112,.2); text-align: center; padding: 19px 30px 20px; color: var(--muted); }
.scroll-to-top { position: fixed; right: 15px; bottom: 15px; display: none; width: 2.75rem; height: 2.75rem; line-height: 2.75rem; text-align: center; background: var(--brand-primary); z-index: 998; }
.scroll-to-top, .scroll-to-top:hover { color: #fff; }

/* Report */
#dprint { overflow-x: auto; font-size: 13px; line-height: 1.35; color: var(--muted); }
#dprint .rp-wrap { min-width: 780px; }
#dprint .rp-head { display: flex; justify-content: space-between; align-items: flex-end; border: 1px solid var(--line); padding: 6px 10px; }
#dprint .rp-logo { display: block; width: 7.5em; height: auto; margin-bottom: 4px; }
#dprint .rp-name, #dprint b { font-weight: 600; color: var(--heading); }
#dprint .rp-right { text-align: right; }
#dprint .rp-title { font-size: 22px; font-weight: 600; color: var(--heading); }
#dprint table.rp-table { width: 100%; table-layout: fixed; margin-top: 6px; border-collapse: collapse; }
#dprint .rp-table th, #dprint .rp-table td { padding: 4px 5px; border: 1px solid var(--line); vertical-align: middle; text-align: left; overflow-wrap: anywhere; }
#dprint .rp-table thead th { color: var(--heading); font-weight: 600; background: var(--surface); }
#dprint .rp-table th:nth-child(1) { width: 5%; }
#dprint .rp-table th:nth-child(2) { width: 11%; }
#dprint .rp-table th:nth-child(3) { width: 8%; }
#dprint .rp-table th:nth-child(4) { width: 10%; }
#dprint .rp-table th:nth-child(5) { width: 20%; }
#dprint .rp-table th:nth-child(6) { width: 8%; }
#dprint .rp-table th:nth-child(7) { width: 17%; }
#dprint .rp-table th:nth-child(8) { width: 9%; }
#dprint .rp-table th:nth-child(9) { width: 12%; }
#dprint .rp-table th:nth-child(9), #dprint .rp-table td:nth-child(9) { text-align: right; }
#dprint .rp-table td.rp-empty { text-align: center; }
#dprint .rp-table tr.tot td { color: var(--heading); font-weight: 600; }
#exportBar { display: flex; justify-content: center; margin-bottom: 10px; }
#exportBar .dt-buttons { display: flex; flex-wrap: wrap; justify-content: center; }

@media (min-width: 769px) {
    body.enlarged .side-menu { width: 70px; }
    body.enlarged .side-menu a span, body.enlarged .side-menu .nav-btn span, body.enlarged .side-menu .nav-btn > .ico:last-child, body.enlarged .side-menu .sub { display: none !important; }
    body.enlarged .side-menu a, body.enlarged .side-menu .nav-btn { justify-content: center; padding: 15px 0; }
}
@media (max-width: 768px) {
    body { --side-w: 0px; --left-w: 70px; overflow-x: hidden; }
    .brand-text { display: none; }
    .content { padding: var(--topbar-h) 12px 10px; }
    .side-menu { transform: translateX(-100%); }
    body.sidebar-open .side-menu { transform: translateX(0); }
    body.sidebar-open .backdrop { display: block; position: fixed; top: var(--topbar-h); right: 0; bottom: 0; left: 0; background: rgba(42,18,19,.5); z-index: 9; }
}
@media (max-width: 575px) { .user-name, .chev { display: none; } }
@media (max-width: 419px) { .topbar-left { display: none; } }

@page { size: A4 portrait; margin: 8mm; }
@media print {
    * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    html, body { background: #fff !important; min-height: 0; overflow: visible; }
    .topbar, .side-menu, .backdrop, .footer, .skip-link, .page-title-box, #filterRow, #prtWrap,
    #exportBar, #exportHold, .scroll-to-top, #toast-container { display: none !important; }
    .content-page { margin: 0 !important; min-height: 0; display: block; }
    .content { padding: 0 !important; }
    #reportCard { box-shadow: none !important; }
    #reportCard .card-body { padding: 0; }
    #dprint { font-size: 9px; overflow: visible; }
    #dprint .rp-wrap { min-width: 0; }
    #dprint .rp-head, #dprint .rp-table th, #dprint .rp-table td { border: 0; }
    #dprint thead { display: table-header-group; }
    #dprint tr { break-inside: avoid; }
}
  </style>
</head>
<body>
<a class="skip-link" href="#main">Skip to main content</a>
<script nonce="<?= $n ?>">
    try { if (window.innerWidth > 768 && localStorage.getItem('dt_sidebar') === 'collapsed') document.body.classList.add('enlarged'); } catch (e) {}
</script>

<header class="topbar">
    <div class="topbar-left">
        <a href="dashboard.php" aria-label="<?= dt_e($agencyName) ?>: Dashboard">
            <?php if ($logoUrl !== ''): ?><img src="<?= dt_e($logoUrl) ?>" alt="<?= dt_e($agencyName) ?>" id="logo"><?php endif; ?>
            <span class="brand-text" id="brandText"<?= $logoUrl !== '' ? ' hidden' : '' ?>>Bushra Farming<br>&amp; Livestock</span>
        </a>
    </div>
    <div class="navbar-custom">
        <button type="button" class="menu-btn" id="menuToggle" aria-label="Toggle navigation menu" aria-controls="sidebar-menu" aria-expanded="true"><?= dt_icon('menu') ?></button>
        <div class="nav-user">
            <button type="button" class="nav-user-btn" id="userToggle" aria-haspopup="true" aria-expanded="false" aria-controls="userMenu">
                <span class="avatar" aria-hidden="true"><?= dt_e($initial) ?></span>
                <span class="user-name"><?= dt_e($userName) ?></span>
                <span class="chev"><?= dt_icon('caret') ?></span>
            </button>
            <div class="user-dropdown" id="userMenu" role="menu" aria-labelledby="userToggle">
                <div class="user-head"><?= dt_e($userName) ?><div class="dropdown-agency"><?= dt_e($agencyName) ?></div></div>
                <div class="user-sep"></div>
                <?php foreach ($userMenu as [$label, $href, $icon]): ?>
                    <a class="user-item" role="menuitem" href="<?= dt_e($href) ?>"><?= dt_icon($icon) ?> <?= dt_e($label) ?></a>
                <?php endforeach; ?>
                <?php if ($userMenu): ?><div class="user-sep"></div><?php endif; ?>
                <form class="m-0" id="logoutForm" method="post" action="../index.php">
                    <?= $csrfField ?>
                    <input type="hidden" name="action" value="logout">
                    <button type="submit" class="user-item danger" role="menuitem"><?= dt_icon('logout') ?> <span>Logout</span></button>
                </form>
            </div>
        </div>
    </div>
</header>

<nav class="side-menu" id="sidebar-menu" aria-label="Main navigation">
    <ul>
        <?php foreach ($navigation as $item): $isReports = $item['key'] === 'reports'; ?>
            <li>
                <?php if ($item['subs']): ?>
                    <button type="button" class="nav-btn" data-sub title="<?= dt_e($item['label']) ?>" aria-expanded="<?= $isReports ? 'true' : 'false' ?>" aria-controls="sub-<?= dt_e($item['key']) ?>">
                        <?= dt_icon($item['icon']) ?> <span><?= dt_e($item['label']) ?></span><?= dt_icon('caret') ?>
                    </button>
                    <div class="sub<?= $isReports ? ' show' : '' ?>" id="sub-<?= dt_e($item['key']) ?>">
                        <?php foreach ($item['subs'] as [$subLabel, $subPage]): ?>
                            <a href="<?= dt_e($subPage) ?>"<?= $subPage === 'receiptsreport.php' ? ' class="active" aria-current="page"' : '' ?>><span><?= dt_e($subLabel) ?></span></a>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <a href="<?= dt_e($item['page']) ?>" title="<?= dt_e($item['label']) ?>"><?= dt_icon($item['icon']) ?> <span><?= dt_e($item['label']) ?></span></a>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
</nav>
<div class="backdrop" id="backdrop"></div>

<div class="content-page">
    <main class="content" id="main">
        <div class="page-title-box">
            <h1 class="page-title">Receipts Report</h1>
            <p class="page-sub">Review the money received from customers, lenders and suppliers.</p>
        </div>

        <div class="card mb-4" id="filterRow">
          <div class="card-body">
            <h2 class="header-title">Filters</h2>
            <form id="filterForm" novalidate autocomplete="off">
              <div class="form-row align-items-end">
                <div class="form-group col-6 col-lg-2">
                  <label for="DateFrom">From</label>
                  <input type="date" class="form-control" id="DateFrom" value="<?= dt_e(date('Y-m-01')) ?>" required>
                </div>
                <div class="form-group col-6 col-lg-2">
                  <label for="DateTo">To</label>
                  <input type="date" class="form-control" id="DateTo" value="<?= dt_e(date('Y-m-d')) ?>" required>
                </div>
                <div class="form-group col-12 col-md-4 col-lg-2">
                  <label for="ReceivedFrom">Received From</label>
                  <select class="form-control" id="ReceivedFrom">
                    <option value="">All</option>
<?php foreach (array_keys(DT_PARTIES) as $t): ?>
                    <option value="<?= dt_e($t) ?>"><?= dt_e($t) ?></option>
<?php endforeach; ?>
                  </select>
                </div>
                <div class="form-group col-12 col-md-4 col-lg-3">
                  <label for="Party">Name</label>
                  <select class="form-control" id="Party"></select>
                </div>
                <div class="form-group col-12 col-md-4 col-lg-3">
                  <label for="AccountId">Account</label>
                  <select class="form-control" id="AccountId">
                    <option></option>
<?php foreach ($accounts as $acc): ?>
                    <option value="<?= (int)$acc['accountid'] ?>"><?= dt_e($acc['code'] . ' ' . $acc['accountname']) ?></option>
<?php endforeach; ?>
                  </select>
                </div>
                <div class="form-group col-12 text-right mb-0">
                  <button type="submit" class="btn btn-primary px-4" id="btnFind"><i class="fas fa-search mr-1" aria-hidden="true"></i> Find</button>
                </div>
              </div>
            </form>
          </div>
        </div>

        <div class="card mb-4" id="reportCard">
          <div class="card-body">
            <div id="exportBar" class="d-none"></div>
            <div id="dprint"></div>
            <div id="prtWrap" class="text-right mt-2 d-none">
              <button type="button" class="btn btn-primary btn-sm" id="btnPrint"><i class="fas fa-print mr-1" aria-hidden="true"></i> Print</button>
            </div>
            <div id="exportHold" class="d-none"></div>
          </div>
        </div>
    </main>
    <footer class="footer">&copy; <?= dt_e(date('Y')) ?> Bushra Farming and Livestock. All rights reserved.</footer>
</div>

<a class="scroll-to-top" href="#main" aria-label="Back to top"><i class="fas fa-angle-up" aria-hidden="true"></i></a>

<script nonce="<?= $n ?>" src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap4.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.bootstrap4.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.html5.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/2.1.4/toastr.min.js"></script>

<!-- Shell -->
<script nonce="<?= $n ?>">
(function () {
    'use strict';
    var body = document.body, toggle = document.getElementById('menuToggle');
    var mq = window.matchMedia('(max-width: 768px)');

    function syncAria() {
        var open = mq.matches ? body.classList.contains('sidebar-open') : !body.classList.contains('enlarged');
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    toggle.addEventListener('click', function () {
        if (mq.matches) {
            body.classList.toggle('sidebar-open');
        } else {
            body.classList.toggle('enlarged');
            try { localStorage.setItem('dt_sidebar', body.classList.contains('enlarged') ? 'collapsed' : 'open'); } catch (e) {}
        }
        syncAria();
    });
    document.getElementById('backdrop').addEventListener('click', function () { body.classList.remove('sidebar-open'); syncAria(); });
    syncAria();

    var subBtns = document.querySelectorAll('[data-sub]');
    function setSub(btn, open) {
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        document.getElementById(btn.getAttribute('aria-controls')).classList.toggle('show', open);
    }
    Array.prototype.forEach.call(subBtns, function (btn) {
        btn.addEventListener('click', function () {
            if (!mq.matches && body.classList.contains('enlarged')) { body.classList.remove('enlarged'); syncAria(); }
            var open = btn.getAttribute('aria-expanded') !== 'true';
            Array.prototype.forEach.call(subBtns, function (other) { setSub(other, false); });
            setSub(btn, open);
        });
    });

    var userBtn = document.getElementById('userToggle'), userMenu = document.getElementById('userMenu');
    function setMenu(open) {
        userMenu.classList.toggle('show', open);
        userBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    userBtn.addEventListener('click', function (e) { e.stopPropagation(); setMenu(!userMenu.classList.contains('show')); });
    document.addEventListener('click', function (e) { if (!userMenu.contains(e.target)) { setMenu(false); } });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { setMenu(false); body.classList.remove('sidebar-open'); syncAria(); }
    });
    document.getElementById('logoutForm').addEventListener('submit', function (e) {
        if (!window.confirm('Are you sure you want to log out?')) { e.preventDefault(); }
    });
})();
</script>

<!-- Report -->
<script nonce="<?= $n ?>">
    var CFG = <?= json_encode($cfg, $jsonFlags) ?>;
    var reqSeq = 0;
    var HEADS = ['#', 'Date', 'Receipt', 'From', 'Name', 'Invoice', 'Account', 'Type', 'Amount'];

    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 5000 };

    $(window).on('scroll', function () { $('.scroll-to-top').toggle($(this).scrollTop() > 100); });
    $('.scroll-to-top').on('click', function (e) { e.preventDefault(); $('html, body').animate({ scrollTop: 0 }, 400); });

    function esc(s) {
      return $('<div>').text(s == null ? '' : s).html();
    }

    function money(n) {
      n = Number(n) || 0;
      var s = Math.abs(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      return (n < 0 ? '-$' : '$') + s;
    }

    function row(cells) {
      return '<tr>' + $.map(cells, function (c) { return '<td>' + esc(c) + '</td>'; }).join('') + '</tr>';
    }

    function dataCells(r, i) {
      return [i + 1, r.date, '#' + r.receipt, r.from, r.name, r.invoice ? '#' + r.invoice : '-', r.account, r.type, money(r.amount)];
    }

    // Subtotal rows (only when more than one type is listed), then the grand total
    function totalRows(res) {
      var rows = [];
      if (Object.keys(res.subtotals).length > 1) {
        $.each(res.subtotals, function (type, sum) { rows.push(['', '', '', '', 'Total from ' + type.toLowerCase() + 's', '', '', '', money(sum)]); });
      }
      rows.push(['', '', '', '', 'Total', '', '', '', money(res.total)]);
      return rows;
    }

    function headRow() {
      return '<thead><tr>' + $.map(HEADS, function (h) { return '<th>' + h + '</th>'; }).join('') + '</tr></thead>';
    }

    function filterList(res) {
      var out = [];
      if (res.receivedfrom) { out.push(['Received From', res.receivedfrom]); }
      if (res.party) { out.push(['Name', res.party]); }
      if (res.account) { out.push(['Account', res.account]); }
      return out;
    }

    /* ---------- Filters ---------- */
    function fillParties() {
      var type = $('#ReceivedFrom').val(), $p = $('#Party').empty().append('<option></option>');
      $.each(CFG.parties, function (t, list) {
        if ((type && type !== t) || !list.length) { return; }
        var $g = $('<optgroup>').attr('label', t + 's');
        $.each(list, function (i, r) { $g.append($('<option>').val(t + ':' + r.id).text(r.name)); });
        $p.append($g);
      });
      $p.val('').trigger('change.select2');
    }

    $('#Party').select2({ theme: 'bootstrap4', width: '100%', placeholder: 'All names', allowClear: true });
    $('#AccountId').select2({ theme: 'bootstrap4', width: '100%', placeholder: 'All accounts', allowClear: true });
    $('#ReceivedFrom').on('change', fillParties);
    fillParties();

    /* ---------- Printable report ---------- */
    function buildReport(res) {
      var h = '<div class="rp-wrap"><div class="rp-head">' +
              '<div>' + CFG.company + '</div>' + // escaped server side
              '<div class="rp-right"><div class="rp-title">Receipts Report</div>' +
              '<div><b>Print Date:</b> ' + esc(res.date) + '</div>' +
              '<div><b>From:</b> ' + esc(res.from) + ' <b>To:</b> ' + esc(res.to) + '</div>';
      $.each(filterList(res), function (i, f) { h += '<div><b>' + f[0] + ':</b> ' + esc(f[1]) + '</div>'; });
      h += '</div></div><table class="rp-table">' + headRow() + '<tbody>';

      if (!res.rows.length) { h += '<tr><td colspan="9" class="rp-empty">No receipts found.</td></tr>'; }
      $.each(res.rows, function (i, r) { h += row(dataCells(r, i)); });
      $.each(totalRows(res), function (i, cells) { h += row(cells).replace('<tr>', '<tr class="tot">'); });
      $('#dprint').html(h + '</tbody></table></div>');
    }

    /* ---------- Export buttons (all rows and totals) ---------- */
    function buildExport(res) {
      if ($.fn.DataTable.isDataTable('#tblExport')) { $('#tblExport').DataTable().destroy(); }
      $('#exportBar').empty();

      var t = '<table id="tblExport">' + headRow() + '<tbody>';
      $.each(res.rows, function (i, r) { t += row(dataCells(r, i)); });
      var totals = totalRows(res);
      $.each(totals, function (i, cells) { t += row(cells); });
      $('#exportHold').html(t + '</tbody></table>');

      var fname = ('Receipts Report ' + res.fromymd + ' to ' + res.toymd + (res.party ? ' ' + res.party : '')).replace(/[\\\/:*?"<>|]/g, '-');
      var base = { className: 'btn btn-secondary btn-sm', title: 'Receipts Report', filename: fname };
      var info = [CFG.companyName, 'Print Date: ' + res.date, 'From: ' + res.from + ' To: ' + res.to];
      $.each(filterList(res), function (i, f) { info.push(f[0] + ': ' + f[1]); });

      var dt = $('#tblExport').DataTable({
        paging: false, searching: false, ordering: false, info: false, autoWidth: false,
        dom: 'B',
        buttons: [
          $.extend({}, base, { extend: 'copyHtml5',  text: '<i class="fas fa-copy"></i> Copy', title: '' }),
          $.extend({}, base, { extend: 'csvHtml5',   text: '<i class="fas fa-file-csv"></i> CSV' }),
          $.extend({}, base, { extend: 'excelHtml5', text: '<i class="fas fa-file-excel"></i> Excel' }),
          $.extend({}, base, {
            extend: 'pdfHtml5', text: '<i class="fas fa-file-pdf"></i> PDF',
            orientation: 'portrait', pageSize: 'A4',
            messageTop: info.join(' | '),
            customize: function (doc) {
              doc.pageMargins = [30, 30, 30, 30];
              doc.defaultStyle.fontSize = 8;
              doc.styles.tableHeader.fontSize = 8;
              $.each(doc.content, function (_, c) {
                if (!c.table) { return; }
                c.table.widths = [18, 46, 32, 42, '*', 32, 80, 40, 54];
                $.each(c.table.body, function (__, cells) { cells[8].alignment = 'right'; });
              });
            }
          }),
          { className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-print"></i> Print', action: function () { window.print(); } }
        ]
      });
      dt.buttons().container().appendTo('#exportBar');
      $('#exportBar, #prtWrap').removeClass('d-none');
    }

    /* ---------- Find ---------- */
    function loadReport() {
      var from = $('#DateFrom').val(), to = $('#DateTo').val();
      if (!from || !to) { toastr.error('Both From and To dates are required.'); return; }
      if (from > to) { toastr.error('From date cannot be after To date.'); return; }

      var seq = ++reqSeq;
      var $btn = $('#btnFind').prop('disabled', true);

      $.ajax({
        url: CFG.self, type: 'POST', dataType: 'json',
        data: {
          action: 'report', csrf_token: CFG.csrf, DateFrom: from, DateTo: to,
          ReceivedFrom: $('#ReceivedFrom').val(),
          Party: $('#Party').val() || '',
          AccountId: $('#AccountId').val() || ''
        }
      }).done(function (res) {
        if (seq !== reqSeq) { return; }
        if (res.success) { buildReport(res); buildExport(res); }
        else { toastr.error(res.message); }
      }).fail(function (xhr) {
        if (xhr.status === 401) { window.location.href = '../login.php'; return; }
        toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Request failed. Please try again.');
      }).always(function () {
        if (seq === reqSeq) { $btn.prop('disabled', false); }
      });
    }

    $('#filterForm').on('submit', function (e) { e.preventDefault(); loadReport(); });
    $('#btnPrint').on('click', function () { window.print(); });
    $(loadReport);
</script>
</body>
</html>