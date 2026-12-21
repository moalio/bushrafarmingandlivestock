<?php

declare(strict_types=1);

/**
 * pages/shareholdersreport.php
 * Bushra Farming and Livestock: Shareholder Report (sidebar > Reports > Shareholders). Read-only.
 *
 * Columns per shareholder, as of today:
 *   Capital       = equity rows of type Capital
 *   Drawing       = equity rows of type Drawing
 *   Profit Share  = profit distributed to the shareholder (profitsharingdetails)
 *   Balance       = Capital - Drawing + Profit Share
 * Share % = the shareholder's part of the total of all positive balances.
 *
 * Login required. Permission: Reports > Shareholders (menu 8, submenu 7).
 */

if (!defined('DT_ALLOW_CDN')) {
    define('DT_ALLOW_CDN', true); // before db.php sends headers
}

require_once __DIR__ . '/../db.php';

/* ================================================================
 * 1. CONSTANTS
 * ============================================================== */

const DT_MAX_ROWS        = 10000;
const DT_LOGO_FILE       = 'bushrofarmingandlivestocklogo.png';
const DT_LOGO_DIRS       = ['uploads', 'assets', 'images'];
const DT_COMPANY_ADDRESS = ''; // empty hides the line
const DT_COMPANY_PHONE   = ''; // empty hides the line

/** Business-rule failure: message is shown to the user. */
final class DtFail extends RuntimeException
{
}

/* ================================================================
 * 2. HELPERS (fallbacks only when db.php does not provide them)
 * ============================================================== */

if (!function_exists('dt_e')) {
    function dt_e(mixed $v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
if (!function_exists('dt_nonce')) {
    function dt_nonce(): string
    {
        static $n = null;

        return $n ??= bin2hex(random_bytes(16));
    }
}
if (!function_exists('dt_security_headers')) {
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
    function dt_log_error(string $m): void
    {
        error_log($m);
    }
}
if (!function_exists('dt_pdo')) {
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
    function dt_csrf_valid(mixed $token): bool
    {
        $expected = dt_csrf_token();

        return is_string($token) && hash_equals($expected, $token);
    }
}
if (!function_exists('dt_csrf_field')) {
    function dt_csrf_field(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . dt_e(dt_csrf_token()) . '">';
    }
}
if (!function_exists('dt_filter_navigation')) {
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
            $subs = array_values(array_filter(
                $item['subs'],
                static fn (array $s): bool => dt_has_permission((int)$item['menu'], (int)$s['submenu'])
            ));
            if ($subs !== []) {
                $item['subs'] = $subs;
                $allowed[]    = $item;
            }
        }

        return $allowed;
    }
}

function dt_q(PDO $pdo, string $sql, array $params = []): PDOStatement
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return $stmt;
}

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
            if (is_file($dir . $file) && preg_match('/logo.*\.(png|jpe?g|webp|svg|gif)$/i', $file)) {
                return '../' . $folder . '/' . rawurlencode($file);
            }
        }
    }

    return '';
}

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

/* ================================================================
 * 3. DATA AND AJAX ACTION
 * ============================================================== */

function dt_act_report(PDO $pdo): array
{
    $raw = trim((string)($_POST['ShareholderId'] ?? ''));
    if ($raw !== '' && !ctype_digit($raw)) {
        throw new DtFail('The selected shareholder does not exist.');
    }
    $selected = (int)$raw; // 0 = all shareholders
    $today    = date('Y-m-d');

    $list = dt_q(
        $pdo,
        "SELECT s.shareholderid, s.name, s.address, s.contact,
                COALESCE(q.capital, 0) AS capitaltotal,
                COALESCE(q.drawing, 0) AS drawingtotal,
                COALESCE(p.total, 0) AS profittotal
           FROM shareholders s
      LEFT JOIN (SELECT shareholderid,
                        SUM(CASE WHEN equitytype = 'Capital' THEN amount ELSE 0 END) AS capital,
                        SUM(CASE WHEN equitytype = 'Drawing' THEN amount ELSE 0 END) AS drawing
                   FROM equity WHERE equitydate <= :d1 GROUP BY shareholderid) q ON q.shareholderid = s.shareholderid
      LEFT JOIN (SELECT d.shareholderid, SUM(d.amount) AS total
                   FROM profitsharingdetails d
                   JOIN profitsharings h ON h.profitsharingid = d.profitsharingid
                  WHERE h.profitsharingdate <= :d2 GROUP BY d.shareholderid) p ON p.shareholderid = s.shareholderid
          ORDER BY s.shareholderid LIMIT " . (DT_MAX_ROWS + 1),
        ['d1' => $today, 'd2' => $today]
    )->fetchAll();

    if (count($list) > DT_MAX_ROWS) {
        throw new DtFail('Too many shareholders for one report.');
    }

    // All shareholders are read, also when one is selected: Share % needs the total of everybody.
    $amounts  = []; // cents
    $positive = 0;  // cents, positive balances only
    foreach ($list as $r) {
        $cap  = (int)round((float)$r['capitaltotal'] * 100);
        $draw = (int)round((float)$r['drawingtotal'] * 100);
        $prof = (int)round((float)$r['profittotal'] * 100);
        $bal  = $cap - $draw + $prof;
        $amounts[(int)$r['shareholderid']] = ['capital' => $cap, 'drawing' => $draw, 'profit' => $prof, 'balance' => $bal];
        $positive += max(0, $bal);
    }
    if ($selected > 0 && !isset($amounts[$selected])) {
        throw new DtFail('The selected shareholder does not exist.');
    }

    $rows       = [];
    $totals     = ['capital' => 0, 'drawing' => 0, 'profit' => 0, 'balance' => 0];
    $totalShare = 0.0;
    $name       = '';
    foreach ($list as $r) {
        $id = (int)$r['shareholderid'];
        if ($selected > 0 && $id !== $selected) {
            continue;
        }
        if ($selected > 0) {
            $name = (string)$r['name'];
        }
        $a     = $amounts[$id];
        $share = $positive > 0 ? max(0, $a['balance']) * 100 / $positive : 0.0;
        foreach ($totals as $key => $value) {
            $totals[$key] = $value + $a[$key];
        }
        $totalShare += $share;
        $rows[]      = [
            'name'      => (string)$r['name'],
            'address'   => (string)($r['address'] ?? ''),
            'telephone' => (string)($r['contact'] ?? ''),
            'capital'   => $a['capital'] / 100,
            'drawing'   => $a['drawing'] / 100,
            'profit'    => $a['profit'] / 100,
            'share'     => round($share, 2),
            'balance'   => $a['balance'] / 100,
        ];
    }

    return [
        'success' => true, 'date' => date('M d, Y'), 'dateymd' => $today,
        'company' => 'Bushra Farming and Livestock', 'shareholder' => $name,
        'rows' => $rows,
        'totals' => array_map(static fn (int $cents): float => $cents / 100, $totals),
        'totalshare' => round($totalShare, 2),
    ];
}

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
        dt_log_error('[shareholdersreport] ' . get_class($e) . ': ' . $e->getMessage());
        dt_json(dt_fail('Server error. Please try again.'), 500);
    }
}

/* ================================================================
 * 4. REQUEST FLOW
 * ============================================================== */

dt_security_headers();
dt_require_login();
dt_require_permission(8, 7);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'POST') {
    dt_handle_post(); // never returns
}
if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD, POST');
    dt_json(dt_fail('Method not allowed.'), 405);
}

try {
    $shareholders = dt_q(dt_pdo(), 'SELECT shareholderid, name FROM shareholders ORDER BY name')->fetchAll();
} catch (Throwable $e) {
    dt_log_error('[shareholdersreport view] ' . $e->getMessage());
    http_response_code(500);
    exit('Server error. Please try again.');
}

$csrf       = dt_csrf_token();
$csrfField  = dt_csrf_field();
$userName   = trim((string)($_SESSION['name'] ?? ''));
$userName   = $userName !== '' ? $userName : (string)($_SESSION['username'] ?? 'User');
$initial    = mb_strtoupper(mb_substr($userName, 0, 1)) ?: 'U';
$agencyName = 'Bushra Farming and Livestock';
$logoUrl    = dt_find_logo(DT_LOGO_FILE);

/* Report header (every value escaped) */
$companyHtml = ($logoUrl !== '' ? '<img class="rp-logo" src="' . dt_e($logoUrl) . '" alt="">' : '')
    . '<div class="rp-name">' . dt_e($agencyName) . '</div>'
    . (DT_COMPANY_ADDRESS !== '' ? '<div><b>Address :</b> ' . dt_e(DT_COMPANY_ADDRESS) . '</div>' : '')
    . (DT_COMPANY_PHONE !== '' ? '<div><b>Tel :</b> ' . dt_e(DT_COMPANY_PHONE) . '</div>' : '');

/* Sidebar (same definition as expenses.php) */
$sub  = static fn (string $label, string $page, int $id): array => ['label' => $label, 'page' => $page, 'submenu' => $id];
$item = static fn (string $key, string $label, int $menu, string $page, array $subs = []): array =>
    ['key' => $key, 'label' => $label, 'icon' => $key, 'menu' => $menu, 'submenu' => 1, 'page' => $page, 'subs' => $subs];

$navigation = dt_filter_navigation([
    ['icon' => 'home'] + $item('dashboard', 'Dashboard', 1, 'dashboard.php'),
    $item('livestock', 'Livestock', 3, 'livestock.php'),
    $item('farms', 'Farms', 13, 'farms.php'),
    $item('products', 'Products', 4, 'products.php'),
    $item('people', 'People', 6, 'customers.php', [
        $sub('Customers', 'customers.php', 1), $sub('Suppliers', 'suppliers.php', 2),
        $sub('Shareholders', 'shareholders.php', 3), $sub('Employees', 'employees.php', 4),
        $sub('Lenders', 'lenders.php', 5), $sub('Investees', 'investees.php', 6),
    ]),
    $item('workspace', 'Workspace', 14, 'workspace.php'),
    $item('accounting', 'Accounting', 7, 'chartofaccounts.php', [
        $sub('Chart of Accounts', 'chartofaccounts.php', 1), $sub('Receipts', 'receipts.php', 2),
        $sub('Customer Deposit', 'customerdeposit.php', 9), $sub('Payments', 'payments.php', 3),
        $sub('Expenses', 'expenses.php', 4), $sub('Account Transfer', 'accounttransfer.php', 5),
        $sub("Owner's Equity", 'equity.php', 6), $sub('Payrolls', 'payrolls.php', 7),
        $sub('Assets', 'assets.php', 8), $sub('General Journal', 'generaljournal.php', 10),
        $sub('Investments', 'investments.php', 11),
    ]),
    $item('reports', 'Reports', 8, 'salesreport.php', [
        $sub('Sales Report', 'salesreport.php', 1), $sub('Purchase Report', 'purchasesreport.php', 2),
        $sub('Products Report', 'productsreport.php', 23), $sub('Livestock', 'livestockreport.php', 3),
        $sub('Customers', 'customersreport.php', 4), $sub('Suppliers', 'suppliersreport.php', 5),
        $sub('Employees', 'employeesreport.php', 6), $sub('Shareholders', 'shareholdersreport.php', 7),
        $sub('Users', 'usersreport.php', 8), $sub('Chart of Accounts', 'chartofaccountsreport.php', 9),
        $sub('Receipts', 'receiptsreport.php', 10), $sub('Deposit Report', 'depositreport.php', 21),
        $sub('Payments', 'paymentsreport.php', 11), $sub('Cash Report', 'cashreport.php', 12),
        $sub('Expenses', 'expensesreport.php', 13), $sub('Account Transfer', 'accounttransferreport.php', 14),
        $sub('Payrolls', 'payrollsreport.php', 15), $sub('Assets', 'assetsreport.php', 16),
        $sub('Investments Report', 'investmentsreport.php', 24), $sub('Farms Report', 'farmsreport.php', 25),
        $sub('Trial Balance', 'trialbalance.php', 22), $sub('Income Statement', 'incomestatement.php', 17),
        $sub('Equity Statement', 'equitystatement.php', 18), $sub('Balance Sheet', 'balancesheet.php', 19),
        $sub('Cash Flow', 'cashflow.php', 20),
    ]),
    $item('settings', 'Settings', 9, 'settings.php'),
]);

$userMenu = [];
foreach ([['Users', 'users.php', 'users', 1], ['Activities', 'activities.php', 'activities', 2]] as $m) {
    if (dt_has_permission(10, $m[3])) {
        $userMenu[] = $m;
    }
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$n = dt_e(dt_nonce());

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
  <title>Shareholder Report | Bushra Farming and Livestock</title>
  <?php if ($logoUrl !== ''): ?><link rel="shortcut icon" href="<?= dt_e($logoUrl) ?>"><?php endif; ?>
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&amp;display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@ttskch/select2-bootstrap4-theme@1.5.2/dist/select2-bootstrap4.min.css">
  <link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.bootstrap4.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/2.1.4/toastr.min.css">
  <style nonce="<?= $n ?>">
:root { --red:#9d1d22; --red-dark:#7a1519; --green:#16a04a; --text:#4a4f57; --heading:#2a1213; --muted:#6b727b; --line:#e9ecef; --surface:#f6f4f4; --top:70px; }
html { overflow-x:hidden; }
body { --side:240px; margin:0; background:var(--surface); color:var(--text); font-family:'Poppins',system-ui,'Segoe UI',sans-serif; font-size:15px; }
body.enlarged { --side:70px; }
h1,h2 { margin:0; font-weight:500; color:var(--heading); }
[hidden] { display:none !important; }
.ico { width:18px; height:18px; flex:none; vertical-align:middle; }
:focus-visible { outline:3px solid var(--green); outline-offset:2px; }

.topbar { position:fixed; top:0; left:0; right:0; height:var(--top); z-index:999; display:flex; background:#fff; box-shadow:0 2px 3px -2px rgba(0,0,0,.18); }
.topbar-left { flex:none; width:var(--side); border-right:1px solid var(--line); display:flex; align-items:center; justify-content:center; }
.topbar-left img { height:46px; max-width:100%; object-fit:contain; }
.brand-text { font-weight:600; font-size:14px; color:var(--red); text-align:center; }
.navbar-custom { flex:1; display:flex; justify-content:space-between; align-items:center; padding-right:12px; }
.menu-btn { border:0; background:#fff; color:var(--red); height:100%; width:60px; cursor:pointer; }
.menu-btn .ico { width:24px; height:24px; }
.nav-user { position:relative; }
.nav-user-btn { display:flex; align-items:center; gap:10px; border:0; background:none; cursor:pointer; font-weight:500; color:var(--heading); }
.avatar { width:36px; height:36px; background:var(--red); color:#fff; display:grid; place-items:center; font-weight:600; }
.user-dropdown { display:none; position:absolute; right:0; top:calc(100% + 10px); min-width:230px; background:#fff; border-top:3px solid var(--green); box-shadow:0 8px 24px rgba(0,0,0,.14); padding:6px 0; }
.user-dropdown.show { display:block; }
.user-head { padding:8px 20px; font-weight:500; color:var(--heading); border-bottom:1px solid var(--line); }
.user-item { display:flex; align-items:center; gap:10px; width:100%; padding:9px 20px; color:var(--text); background:none; border:0; text-align:left; cursor:pointer; }
.user-item:hover { background:var(--surface); color:var(--red); text-decoration:none; }

.side-menu { position:fixed; top:var(--top); bottom:0; left:0; width:var(--side); background:#fff; border-right:1px solid var(--line); overflow-y:auto; overflow-x:hidden; padding:10px 0 30px; z-index:10; }
.side-menu ul { list-style:none; margin:0; padding:0; }
.side-menu a, .nav-btn { display:flex; align-items:center; gap:12px; width:100%; padding:13px 20px; color:var(--text); background:none; border:0; border-left:4px solid transparent; text-align:left; cursor:pointer; white-space:nowrap; }
.side-menu .ico { color:var(--red); }
.side-menu a:hover, .nav-btn:hover { color:var(--red); background:var(--surface); text-decoration:none; }
.side-menu a.active { color:var(--red); background:rgba(157,29,34,.08); font-weight:600; }
.nav-btn > .ico:last-child { margin-left:auto; width:14px; height:14px; }
.sub { display:none; background:var(--surface); }
.sub.show { display:block; }
.side-menu .sub a { padding:9px 20px 9px 56px; font-size:14px; }

.content-page { margin-left:var(--side); min-height:100vh; display:flex; flex-direction:column; }
.content { flex:1; min-width:0; padding:var(--top) 20px 10px; }
.page-title-box { padding:22px 0 18px; }
.page-title { font-size:24px; }
.card { border:0; border-radius:0; box-shadow:0 6px 20px rgba(0,0,0,.04); }
.header-title { font-size:17px; font-weight:600; color:var(--red); margin-bottom:14px; }
.footer { border-top:1px solid rgba(112,112,112,.2); text-align:center; padding:19px; color:var(--muted); }
.btn { border-radius:0; font-size:13px; font-weight:500; }
.btn-primary, .btn-primary:hover, .btn-primary:focus { background:var(--red); border-color:var(--red); }
.btn-primary:hover { background:var(--red-dark); }
.select2-container { width:100% !important; }
.select2-container--bootstrap4 .select2-selection { border-radius:0; border-color:var(--line); }
.select2-container--bootstrap4 .select2-results__option--highlighted[aria-selected] { background:var(--red); }
#exportBar { display:flex; justify-content:center; margin-bottom:10px; }

#dprint { overflow-x:auto; font-size:14px; color:var(--muted); }
#dprint .rp-wrap { min-width:980px; }
#dprint .rp-head { display:flex; justify-content:space-between; align-items:flex-end; border:1px solid var(--line); padding:6px 10px; }
#dprint .rp-logo { display:block; width:7.5em; margin-bottom:4px; }
#dprint .rp-name, #dprint b { font-weight:600; color:var(--heading); }
#dprint .rp-right { text-align:right; padding-bottom:2.2em; }
#dprint .rp-title { font-size:22px; font-weight:600; color:var(--heading); }
#dprint table { width:100%; table-layout:fixed; margin-top:6px; border-collapse:collapse; }
#dprint th, #dprint td { padding:4px 6px; border:1px solid var(--line); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
#dprint thead th { color:var(--heading); background:var(--surface); }
#dprint th:nth-child(1) { width:4%; }
#dprint th:nth-child(2) { width:21%; }
#dprint th:nth-child(3) { width:13%; }
#dprint th:nth-child(4) { width:11%; }
#dprint th:nth-child(5), #dprint th:nth-child(6), #dprint th:nth-child(7) { width:11%; }
#dprint th:nth-child(8) { width:7%; }
#dprint th:nth-child(9) { width:11%; }
#dprint th:nth-child(n+5), #dprint td:nth-child(n+5) { text-align:right; }
#dprint tr.tot td:nth-child(n+2) { text-align:right; }
#dprint tr.tot td { color:var(--heading); font-weight:600; }

@media (min-width:769px) {
  body.enlarged .side-menu span, body.enlarged .nav-btn > .ico:last-child, body.enlarged .sub, body.enlarged .brand-text { display:none !important; }
}
@media (max-width:768px) {
  body, body.enlarged { --side:0px; }
  .topbar-left { display:none; }
  .side-menu { width:240px; transform:translateX(-100%); }
  body.sidebar-open .side-menu { transform:none; box-shadow:4px 0 24px rgba(0,0,0,.18); }
  .content { padding-left:12px; padding-right:12px; }
}
@page { size:A4 landscape; margin:8mm; }
@media print {
  * { -webkit-print-color-adjust:exact; print-color-adjust:exact; }
  body { background:#fff; }
  .topbar, .side-menu, .footer, .page-title-box, #filterCard, #prtWrap, #exportBar, #exportHold, #toast-container { display:none !important; }
  .content-page { margin:0; min-height:0; display:block; }
  .content { padding:0; }
  .card { box-shadow:none; }
  .card-body { padding:0; }
  #dprint { font-size:10px; overflow:visible; }
  #dprint .rp-wrap { min-width:0; }
  #dprint .rp-head, #dprint th, #dprint td { border:0; }
  #dprint tr { break-inside:avoid; }
}
  </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-left">
        <a href="dashboard.php" aria-label="Dashboard">
            <?php if ($logoUrl !== ''): ?>
                <img src="<?= dt_e($logoUrl) ?>" alt="<?= dt_e($agencyName) ?>">
            <?php else: ?>
                <span class="brand-text">Bushra Farming<br>&amp; Livestock</span>
            <?php endif; ?>
        </a>
    </div>
    <div class="navbar-custom">
        <button type="button" class="menu-btn" id="menuToggle" aria-label="Show or hide the menu"><?= dt_icon('menu') ?></button>
        <div class="nav-user">
            <button type="button" class="nav-user-btn" id="userToggle" aria-expanded="false">
                <span class="avatar"><?= dt_e($initial) ?></span>
                <span><?= dt_e($userName) ?></span>
                <?= dt_icon('caret') ?>
            </button>
            <div class="user-dropdown" id="userMenu">
                <div class="user-head"><?= dt_e($userName) ?><br><small><?= dt_e($agencyName) ?></small></div>
                <?php foreach ($userMenu as [$label, $page, $icon]): ?>
                    <a class="user-item" href="<?= dt_e($page) ?>"><?= dt_icon($icon) ?> <?= dt_e($label) ?></a>
                <?php endforeach; ?>
                <form class="m-0" id="logoutForm" method="post" action="../index.php">
                    <?= $csrfField ?>
                    <input type="hidden" name="action" value="logout">
                    <button type="submit" class="user-item"><?= dt_icon('logout') ?> Logout</button>
                </form>
            </div>
        </div>
    </div>
</header>

<nav class="side-menu" aria-label="Main navigation">
    <ul>
        <?php foreach ($navigation as $nav): $open = $nav['key'] === 'reports'; ?>
            <li>
                <?php if ($nav['subs']): ?>
                    <button type="button" class="nav-btn" data-sub="sub-<?= dt_e($nav['key']) ?>" title="<?= dt_e($nav['label']) ?>">
                        <?= dt_icon($nav['icon']) ?> <span><?= dt_e($nav['label']) ?></span><?= dt_icon('caret') ?>
                    </button>
                    <div class="sub<?= $open ? ' show' : '' ?>" id="sub-<?= dt_e($nav['key']) ?>">
                        <?php foreach ($nav['subs'] as $s): ?>
                            <a href="<?= dt_e($s['page']) ?>"<?= $s['page'] === 'shareholdersreport.php' ? ' class="active" aria-current="page"' : '' ?>><span><?= dt_e($s['label']) ?></span></a>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <a href="<?= dt_e($nav['page']) ?>" title="<?= dt_e($nav['label']) ?>"><?= dt_icon($nav['icon']) ?> <span><?= dt_e($nav['label']) ?></span></a>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
</nav>

<div class="content-page">
    <main class="content">
        <div class="page-title-box">
            <h1 class="page-title">Shareholder Report</h1>
            <p class="m-0">Capital, drawings, profit share and balance of each shareholder as of today.</p>
        </div>

        <div class="card mb-4" id="filterCard">
            <div class="card-body">
                <h2 class="header-title">Shareholder Report</h2>
                <div class="row">
                    <div class="col-12 col-md-4">
                        <label for="ShareholderId">Shareholder</label>
                        <select class="form-control" id="ShareholderId">
                            <option></option>
                            <?php foreach ($shareholders as $sh): ?>
                                <option value="<?= (int)$sh['shareholderid'] ?>"><?= dt_e($sh['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-body">
                <div id="exportBar"></div>
                <div id="dprint"></div>
                <div id="prtWrap" class="text-right mt-2 d-none">
                    <button type="button" class="btn btn-primary btn-sm" id="btnPrint"><i class="fas fa-print mr-1"></i> Print</button>
                </div>
                <div id="exportHold" class="d-none"></div>
            </div>
        </div>
    </main>
    <footer class="footer">&copy; <?= dt_e(date('Y')) ?> Bushra Farming and Livestock. All rights reserved.</footer>
</div>

<script nonce="<?= $n ?>" src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.bootstrap4.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.html5.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/2.1.4/toastr.min.js"></script>

<script nonce="<?= $n ?>">
var CFG = <?= json_encode(['csrf' => $csrf, 'company' => $companyHtml], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
var reqSeq = 0;
var HEAD = '<thead><tr><th>#</th><th>Name</th><th>Address</th><th>Telephone</th><th>Capital</th><th>Drawing</th><th>Profit Share</th><th>Share %</th><th>Balance</th></tr></thead>';

/* ---------- Shell ---------- */
$('#menuToggle').on('click', function () {
  $('body').toggleClass(window.innerWidth > 768 ? 'enlarged' : 'sidebar-open');
});
$('[data-sub]').on('click', function () {
  $('body').removeClass('enlarged');
  var panel = $('#' + $(this).data('sub'));
  $('.sub').not(panel).removeClass('show');
  panel.toggleClass('show');
});
$('#userToggle').on('click', function (e) {
  e.stopPropagation();
  $('#userMenu').toggleClass('show');
});
$(document).on('click', function () { $('#userMenu').removeClass('show'); });
$('#logoutForm').on('submit', function (e) {
  if (!window.confirm('Are you sure you want to log out?')) { e.preventDefault(); }
});

/* ---------- Report ---------- */
function esc(s) { return $('<div>').text(s == null ? '' : s).html(); }

function money(n) {
  n = Number(n) || 0;
  var s = Math.abs(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  return (n < 0 ? '-$' : '$') + s;
}

function pct(n) { return (Number(n) || 0).toFixed(2) + '%'; }

/* The five number cells: Capital, Drawing, Profit Share, Share %, Balance */
function numberCells(r, share) {
  return '<td>' + money(r.capital) + '</td><td>' + money(r.drawing) + '</td><td>' + money(r.profit) +
         '</td><td>' + pct(share) + '</td><td>' + money(r.balance) + '</td>';
}

function bodyRows(rows) {
  return $.map(rows, function (r, i) {
    return '<tr><td>' + (i + 1) + '</td><td>' + esc(r.name) + '</td><td>' + esc(r.address) +
           '</td><td>' + esc(r.telephone) + '</td>' + numberCells(r, r.share) + '</tr>';
  }).join('');
}

function buildReport(res) {
  var body = res.rows.length ? bodyRows(res.rows) : '<tr><td colspan="9" class="text-center">No shareholders found.</td></tr>';
  $('#dprint').html(
    '<div class="rp-wrap"><div class="rp-head"><div>' + CFG.company + '</div>' +
    '<div class="rp-right"><div class="rp-title">Shareholder Report</div><div><b>Print Date:</b> ' + esc(res.date) + '</div></div></div>' +
    '<table>' + HEAD + '<tbody>' + body +
    '<tr class="tot"><td colspan="4">Total</td>' + numberCells(res.totals, res.totalshare) + '</tr></tbody></table></div>'
  );
}

function buildExport(res) {
  if ($.fn.DataTable.isDataTable('#tblExport')) { $('#tblExport').DataTable().destroy(); }
  $('#exportBar').empty();
  $('#exportHold').html('<table id="tblExport">' + HEAD + '<tbody>' + bodyRows(res.rows) +
    '<tr><td></td><td>Total</td><td></td><td></td>' + numberCells(res.totals, res.totalshare) + '</tr></tbody></table>');

  var fname = ('Shareholder Report ' + res.dateymd + (res.shareholder ? ' ' + res.shareholder : '')).replace(/[\\\/:*?"<>|]/g, '-');
  var base  = { className: 'btn btn-secondary btn-sm', title: 'Shareholder Report', filename: fname };

  var dt = $('#tblExport').DataTable({
    paging: false, searching: false, ordering: false, info: false, autoWidth: false, dom: 'B',
    buttons: [
      $.extend({}, base, { extend: 'copyHtml5', text: '<i class="fas fa-copy"></i> Copy', title: '' }),
      $.extend({}, base, { extend: 'csvHtml5', text: '<i class="fas fa-file-csv"></i> CSV' }),
      $.extend({}, base, { extend: 'excelHtml5', text: '<i class="fas fa-file-excel"></i> Excel' }),
      $.extend({}, base, {
        extend: 'pdfHtml5', text: '<i class="fas fa-file-pdf"></i> PDF', pageSize: 'A4', orientation: 'landscape',
        messageTop: res.company + ' | Print Date: ' + res.date + (res.shareholder ? ' | Shareholder: ' + res.shareholder : ''),
        customize: function (doc) {
          doc.defaultStyle.fontSize = 8;
          doc.styles.tableHeader.fontSize = 9;
          $.each(doc.content, function (i, c) {
            if (!c.table) { return; }
            c.table.widths = [18, '*', '*', 62, 62, 62, 62, 40, 62];
            $.each(c.table.body, function (j, row) {
              for (var k = 4; k < row.length; k++) { row[k].alignment = 'right'; }
            });
          });
        }
      }),
      { className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-print"></i> Print', action: function () { window.print(); } }
    ]
  });
  dt.buttons().container().appendTo('#exportBar');
  $('#prtWrap').removeClass('d-none');
}

function loadReport() {
  var seq = ++reqSeq;
  $.ajax({
    url: 'shareholdersreport.php', type: 'POST', dataType: 'json',
    data: { action: 'report', ShareholderId: $('#ShareholderId').val() || '', csrf_token: CFG.csrf }
  }).done(function (res) {
    if (seq !== reqSeq) { return; }
    if (!res.success) { toastr.error(res.message); return; }
    buildReport(res);
    buildExport(res);
  }).fail(function (xhr) {
    if (xhr.status === 401) { window.location.href = '../login.php'; return; }
    toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Request failed. Please try again.');
  });
}

$('#ShareholderId').select2({ theme: 'bootstrap4', width: '100%', placeholder: 'Select Shareholder', allowClear: true })
  .on('change', loadReport);
$('#btnPrint').on('click', function () { window.print(); });
$(loadReport);
</script>
</body>
</html>