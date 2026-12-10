<?php
declare(strict_types=1);
/** pages/investmentsreport.php: Reports > Investments Report (permission 8-24). Read-only. */

if (!defined('DT_ALLOW_CDN')) { define('DT_ALLOW_CDN', true); }
require_once __DIR__ . '/../db.php';

function bf_q(string $sql, array $p = []): PDOStatement
{
    $s = dt_pdo()->prepare($sql);
    $s->execute($p);
    return $s;
}

function bf_duration(int $m): string
{
    $y = intdiv($m, 12);
    $r = $m % 12;
    return trim(($y ? $y . ($y === 1 ? ' Year ' : ' Years ') : '') . ($r ? $r . ($r === 1 ? ' Month' : ' Months') : ''));
}

function bf_cents(string|int|float|null $v): int
{
    return (int)round((float)$v * 100);
}

function bf_money(int $cents): string
{
    return number_format($cents / 100, 2);
}

dt_security_headers();
dt_require_login();
dt_require_permission(8, 24);

/* Filters (GET). An invalid value is ignored. */
$date = static function (string $key): string {
    $v = (string)($_GET[$key] ?? '');
    $d = DateTime::createFromFormat('Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v ? $v : '';
};
$f = ['from' => $date('from'), 'to' => $date('to'),
    'type' => in_array($_GET['type'] ?? '', ['Individual', 'Corporate'], true) ? $_GET['type'] : '',
    'investee' => max(0, (int)($_GET['investee'] ?? 0)), 'account' => max(0, (int)($_GET['account'] ?? 0)),
    'investmentterm' => in_array($_GET['investmentterm'] ?? '', ['Monthly', 'Yearly'], true) ? $_GET['investmentterm'] : ''];

$where  = [];
$params = [];
foreach (['from' => 'i.investmentdate >= :from', 'to' => 'i.investmentdate <= :to', 'type' => 'p.investeetype = :type',
    'investee' => 'i.investeeid = :investee', 'account' => 'i.accountid = :account',
    'investmentterm' => 'i.investmentterm = :investmentterm'] as $key => $sql) {
    if ($f[$key]) {
        $where[]      = $sql;
        $params[$key] = $f[$key];
    }
}

/* Drawn, gains and losses = records of the investment, up to the "To" date when one is chosen. */
$drawnWhere = '';
$gainWhere  = '';
$lossWhere  = '';
if ($f['to']) {
    $drawnWhere         = ' AND w.drawingdate <= :drawto';
    $gainWhere          = ' AND r.resultdate <= :gainto';
    $lossWhere          = ' AND r.resultdate <= :lossto';
    $params['drawto']   = $f['to'];
    $params['gainto']   = $f['to'];
    $params['lossto']   = $f['to'];
}

$rows      = [];
$investees = [];
$accounts  = [];
$failed    = false;
try {
    $rows = bf_q("SELECT i.investmentid, i.investmentdate, i.investmentterm, i.durationmonths, i.amount, i.note, p.name AS investee, p.investeetype,
            CONCAT(a.code, ' ', a.accountname) AS paidfrom, CONCAT(b.code, ' ', b.accountname) AS investedin,
            COALESCE((SELECT SUM(r.amount) FROM investmentresults r WHERE r.investmentid = i.investmentid AND r.resulttype = 'Gain'$gainWhere), 0) AS gain,
            COALESCE((SELECT SUM(r.amount) FROM investmentresults r WHERE r.investmentid = i.investmentid AND r.resulttype = 'Loss'$lossWhere), 0) AS loss,
            COALESCE((SELECT SUM(w.amount) FROM investmentdrawings w WHERE w.investmentid = i.investmentid$drawnWhere), 0) AS drawn
        FROM investments i JOIN investees p ON p.investeeid = i.investeeid
        JOIN accounts a ON a.accountid = i.accountid JOIN accounts b ON b.accountid = i.debitaccountid"
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY i.investmentdate, i.investmentid', $params)->fetchAll(PDO::FETCH_ASSOC);
    $investees = bf_q('SELECT investeeid, name FROM investees ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
    $accounts  = bf_q("SELECT DISTINCT a.accountid, CONCAT(a.code, ' ', a.accountname) FROM investments i
        JOIN accounts a ON a.accountid = i.accountid ORDER BY 2")->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (Throwable $e) {
    dt_log_error('[investmentsreport] ' . $e->getMessage());
    $failed = true;
}

$cents      = 0;
$gainCents  = 0;
$lossCents  = 0;
$drawnCents = 0;
$people     = [];
foreach ($rows as $r) {
    $cents      += bf_cents($r['amount']);
    $gainCents  += bf_cents($r['gain']);
    $lossCents  += bf_cents($r['loss']);
    $drawnCents += bf_cents($r['drawn']);
    $people[$r['investee']] = true;
}
$total   = bf_money($cents);
$gain    = bf_money($gainCents);
$loss    = bf_money($lossCents);
$drawn   = bf_money($drawnCents);
$balance = bf_money($cents + $gainCents - $lossCents - $drawnCents);
$period  = ($f['from'] || $f['to']) ? 'From ' . ($f['from'] ?: 'the start') . ' to ' . ($f['to'] ?: 'today') : 'All dates';

$csrf      = dt_csrf_token();
$csrfField = dt_csrf_field();
$userName  = trim((string)($_SESSION['name'] ?? '')) ?: (string)($_SESSION['username'] ?? 'User');
$n         = dt_e(dt_nonce());

$logo = '';
foreach (['uploads', 'assets', 'images'] as $folder) {
    $found = glob(__DIR__ . "/../$folder/*logo*.{png,jpg,jpeg,webp,svg}", defined('GLOB_BRACE') ? GLOB_BRACE : 0);
    if ($found) { $logo = "../$folder/" . rawurlencode(basename($found[0])); break; }
}

/* Thin-line icons, the same ones dashboard.php draws (no icon font). */
const BF_ICONS = ['home' => 'home', 'paw' => 'livestock', 'tractor' => 'farms', 'tag' => 'products', 'users' => 'people', 'th-large' => 'workspace',
    'chart-bar' => 'accounting', 'file-alt' => 'reports', 'cog' => 'settings'];
function bf_icon(string $name): string
{
    static $paths = [
        'home'       => '<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>',
        'livestock'  => '<circle cx="5" cy="10" r="2"/><circle cx="9" cy="5" r="2"/><circle cx="15" cy="5" r="2"/><circle cx="19" cy="10" r="2"/><path d="M12 11c-3 0-6 3.5-6 6.5 0 2 1.5 2.5 3 2s2-.7 3-.7 2 .7 3 .7 3-.5 3-2.5c0-3-3-6-6-6z"/>',
        'farms'      => '<circle cx="7" cy="16" r="4"/><circle cx="19" cy="18" r="2"/><path d="M4 13V6h5l2 4h6l3 4v2"/><path d="M10.5 18H17"/><path d="M15 10V4"/>',
        'products'   => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/>',
        'people'     => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'workspace'  => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
        'accounting' => '<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/>',
        'reports'    => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>',
        'settings'   => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
        'caret'      => '<polyline points="6 9 12 15 18 9"/>',
        'menu'       => '<line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/>',
    ];
    return '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . ($paths[$name] ?? '') . '</svg>';
}

/* Sidebar (same order and ids as dashboard.php). Group entries: submenu => [page, label]. */
$nav = [
    ['Dashboard', 'home', 1, 'dashboard.php'],
    ['Livestock', 'paw', 3, 'livestock.php'],
    ['Farms', 'tractor', 13, 'farms.php'],
    ['Products', 'tag', 4, 'products.php'],
    ['People', 'users', 6, [1 => ['customers', 'Customers'], 2 => ['suppliers', 'Suppliers'], 3 => ['shareholders', 'Shareholders'],
        4 => ['employees', 'Employees'], 5 => ['lenders', 'Lenders'], 6 => ['investees', 'Investees']]],
    ['Workspace', 'th-large', 14, 'workspace.php'],
    ['Accounting', 'chart-bar', 7, [1 => ['chartofaccounts', 'Chart of Accounts'], 2 => ['receipts', 'Receipts'], 9 => ['customerdeposit', 'Customer Deposit'],
        3 => ['payments', 'Payments'], 4 => ['expenses', 'Expenses'], 5 => ['accounttransfer', 'Account Transfer'], 6 => ['equity', "Owner's Equity"],
        7 => ['payrolls', 'Payrolls'], 8 => ['assets', 'Assets'], 10 => ['generaljournal', 'General Journal'], 11 => ['investments', 'Investments']]],
    ['Reports', 'file-alt', 8, [1 => ['salesreport', 'Sales Report'], 2 => ['purchasesreport', 'Purchase Report'], 23 => ['productsreport', 'Products Report'],
        3 => ['livestockreport', 'Livestock'], 4 => ['customersreport', 'Customers'], 5 => ['suppliersreport', 'Suppliers'], 6 => ['employeesreport', 'Employees'],
        7 => ['shareholdersreport', 'Shareholders'], 8 => ['usersreport', 'Users'], 9 => ['chartofaccountsreport', 'Chart of Accounts'],
        10 => ['receiptsreport', 'Receipts'], 21 => ['depositreport', 'Deposit Report'], 11 => ['paymentsreport', 'Payments'], 12 => ['cashreport', 'Cash Report'],
        13 => ['expensesreport', 'Expenses'], 14 => ['accounttransferreport', 'Account Transfer'], 15 => ['payrollsreport', 'Payrolls'],
        16 => ['assetsreport', 'Assets'], 24 => ['investmentsreport', 'Investments Report'], 25 => ['farmsreport', 'Farms Report'],
        22 => ['trialbalance', 'Trial Balance'], 17 => ['incomestatement', 'Income Statement'], 18 => ['equitystatement', 'Equity Statement'],
        19 => ['balancesheet', 'Balance Sheet'], 20 => ['cashflow', 'Cash Flow']]],
    ['Settings', 'cog', 9, 'settings.php'],
];
$can = ['users' => dt_has_permission(10, 1), 'activities' => dt_has_permission(10, 2)];
ob_start();
foreach ($nav as [$label, $icon, $menu, $target]) {
    $head = bf_icon(BF_ICONS[$icon] ?? 'home') . ' <span>' . dt_e($label) . '</span>';
    if (is_string($target)) {
        if (dt_has_permission($menu, 1)) { echo '<a href="' . $target . '">' . $head . '</a>'; }
        continue;
    }
    $links = '';
    foreach ($target as $sub => [$page, $text]) {
        if (dt_has_permission($menu, $sub)) {
            $links .= '<a href="' . $page . '.php"' . ($page === 'investmentsreport' ? ' class="active"' : '') . '>' . dt_e($text) . '</a>';
        }
    }
    if ($links !== '') {
        echo '<button type="button" data-toggle="collapse" data-target="#m' . $menu . '">' . $head . bf_icon('caret') . '</button>'
            . '<div class="collapse sub' . ($menu === 8 ? ' show' : '') . '" id="m' . $menu . '" data-parent="#side">' . $links . '</div>';
    }
}
$sidebar = ob_get_clean();
session_write_close();

function bf_options(array $options, int|string $selected): void
{
    echo '<option value="">All</option>';
    foreach ($options as $value => $text) {
        echo '<option value="' . dt_e($value) . '"' . ((string)$value === (string)$selected ? ' selected' : '') . '>' . dt_e($text) . '</option>';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Investments Report | Bushra Farming and Livestock</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&amp;display=swap">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap4.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/2.1.4/toastr.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.bootstrap4.min.css">
<style nonce="<?= $n ?>">
:root{--p:#9d1d22;--a:#0f7a37;--line:#e9ecef;--bg:#f6f4f4}
body{font-family:Poppins,system-ui,-apple-system,'Segoe UI',Roboto,sans-serif;font-size:15px;line-height:1.5;background:var(--bg);color:#4a4f57}
main h1{font-size:24px;line-height:34px;font-weight:500;color:#2a1213;margin:0}
.text-muted{color:#6b727b!important}
.card{box-shadow:0 -3px 31px 0 rgba(0,0,0,.04),0 6px 20px 0 rgba(0,0,0,.03)!important}
.top{position:fixed;inset:0 0 auto;height:70px;background:#fff;display:flex;align-items:center;z-index:100;box-shadow:0 2px 3px -2px rgba(0,0,0,.18)}
.brand{display:flex;align-items:center;justify-content:center;width:240px;height:70px;border-right:1px solid var(--line);text-align:center;font-weight:600;font-size:14px;line-height:1.2;color:var(--p);text-decoration:none}.brand img{height:46px;max-width:100%}
#toggle{border:0;background:none;color:var(--p);font-size:24px;height:70px;width:60px;padding:0}#toggle:hover{background:var(--bg)}
#side{position:fixed;top:70px;bottom:0;left:0;width:240px;overflow-y:auto;padding:10px 0 30px;background:#fff;border-right:1px solid var(--line);z-index:90}
#side a,#side button{display:flex;align-items:center;gap:12px;width:100%;padding:13px 20px;border:0;border-left:4px solid transparent;background:none;color:#4a4f57;font-size:15px;text-align:left;text-decoration:none}
.ico{width:18px;height:18px;flex:none;display:inline-block;vertical-align:middle}#side .ico{color:var(--p)}#side button .ico:last-child{margin-left:auto;width:14px;height:14px;color:#6b727b}#toggle .ico{width:24px;height:24px}#side a:hover,#side button:hover{color:var(--p);background:var(--bg)}#side a.active{color:var(--p);background:rgba(157,29,34,.08);font-weight:600}
#side .sub{background:var(--bg)}#side .sub a{padding:11px 20px 11px 56px}
main{margin-left:240px;padding:92px 20px 20px}
body.closed #side{display:none}body.closed main{margin-left:0}
@media(max-width:768px){#side{display:none}main{margin-left:0;padding-left:12px;padding-right:12px}.brand{width:130px}body.closed #side{display:block}}
.card,.btn,.form-control,.modal-content,.modal-header,.page-link{border-radius:0}.card{border:0}
.btn-primary,.page-item.active .page-link,.nav-pills .nav-link.active{background:var(--p);border-color:var(--p);border-radius:0}
.nav-link,.page-link,h2{color:var(--p)}h2{font-size:17px;font-weight:600;margin:0}
.btn-success{background:var(--a);border-color:var(--a)}
.dt-buttons .btn{background:#545b64;border-color:#545b64;color:#fff;border-radius:0}.dt-buttons .btn:hover{background:#3f454c}
.modal-header{background:var(--p);color:#fff}.modal-header .close{color:#fff}
.t-gain{color:var(--a);font-weight:600}.t-loss{color:#c82333;font-weight:600}
/* User menu (same as dashboard.php) */
.nav-user{position:relative;margin-right:12px}
.nav-user-btn{display:flex;align-items:center;gap:10px;border:1px solid transparent;background:none;padding:4px 8px;cursor:pointer;color:inherit;text-align:left;transition:background-color .15s ease,border-color .15s ease}
.nav-user-btn:hover{background:var(--bg);border-color:var(--line)}
.nav-user-btn:focus-visible,.nav-user .dropdown-item:focus-visible{outline:3px solid #16a04a;outline-offset:2px}
.nav-user .avatar{width:36px;height:36px;background:var(--p);color:#fff;display:grid;place-items:center;font-weight:600;font-size:14px;flex:none}
.nav-user .user-name{max-width:170px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:500;color:#2a1213}
.nav-user .chev{width:14px;height:14px;color:#6b727b;transition:transform .15s ease}
.nav-user-btn[aria-expanded="true"] .chev{transform:rotate(180deg)}
.nav-user .dropdown-menu{left:auto;right:0;top:calc(100% + 10px);float:none;margin:0;min-width:230px;padding:6px 0;font-size:15px;color:#4a4f57;background:#fff;border:1px solid rgba(0,0,0,.08);border-top:3px solid #16a04a;border-radius:0;box-shadow:0 8px 24px rgba(0,0,0,.14)}
.nav-user .dropdown-head{padding:8px 20px 10px;font-weight:500;color:#2a1213}
.nav-user .dropdown-agency{font-size:13.5px;font-weight:400;color:#6b727b}
.nav-user .dropdown-divider{height:1px;margin:6px 0;background:var(--line);border:0}
.nav-user .dropdown-item{display:flex;align-items:center;gap:10px;width:100%;padding:9px 20px;color:#4a4f57;background:none;border:0;text-align:left;cursor:pointer}
.nav-user .dropdown-item:hover,.nav-user .dropdown-item:active{background:var(--bg);color:var(--p)}
.nav-user .dropdown-item.danger{color:var(--p)}
.nav-user .dropdown-item:disabled{opacity:.7;cursor:wait}
.nav-user form{margin:0}
@media(max-width:575px){.nav-user .user-name,.nav-user .chev{display:none}}
</style>
</head>
<body>
<header class="top">
  <a class="brand" href="dashboard.php"><?php if ($logo): ?><img src="<?= dt_e($logo) ?>" alt="Bushra Farming and Livestock"><?php else: ?>Bushra Farming<br>&amp; Livestock<?php endif; ?></a>
  <button type="button" id="toggle" aria-label="Toggle menu"><?= bf_icon('menu') ?></button>
  <div class="nav-user ml-auto">
    <button type="button" class="nav-user-btn" id="userToggle" aria-haspopup="true" aria-expanded="false" aria-controls="userMenu">
      <span class="avatar" aria-hidden="true"><?= dt_e(mb_strtoupper(mb_substr($userName, 0, 1)) ?: 'U') ?></span>
      <span class="user-name"><?= dt_e($userName) ?></span>
      <svg class="chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><polyline points="6 9 12 15 18 9"/></svg>
    </button>
    <div class="dropdown-menu" id="userMenu" role="menu" aria-labelledby="userToggle">
      <div class="dropdown-head"><?= dt_e($userName) ?><div class="dropdown-agency">Bushra Farming and Livestock</div></div>
      <div class="dropdown-divider"></div>
      <?php if ($can['users']): ?>
        <a class="dropdown-item" role="menuitem" href="users.php"><svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/></svg> Users</a>
      <?php endif; ?>
      <?php if ($can['activities']): ?>
        <a class="dropdown-item" role="menuitem" href="activities.php"><svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg> Activities</a>
      <?php endif; ?>
      <?php if (array_filter($can)): ?><div class="dropdown-divider"></div><?php endif; ?>
      <form id="logout" method="post" action="../index.php">
        <?= $csrfField ?>
        <input type="hidden" name="action" value="logout">
        <button type="submit" class="dropdown-item danger" role="menuitem" id="logoutBtn">
          <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
          <span id="logoutLabel">Logout</span>
        </button>
      </form>
    </div>
  </div>
  <?php if (false): /* OLD user menu: never printed */ ?>
  <div class="dropdown ml-auto mr-3">
    <button type="button" class="btn dropdown-toggle" data-toggle="dropdown"><?= dt_e($userName) ?></button>
    <div class="dropdown-menu dropdown-menu-right">
      <?php foreach (array_keys(array_filter($can)) as $page): ?><a class="dropdown-item" href="<?= $page ?>.php"><?= ucfirst($page) ?></a><?php endforeach; ?>
      <form id="logout" method="post" action="../index.php"><?= $csrfField ?><input type="hidden" name="action" value="logout"><button class="dropdown-item">Logout</button></form>
    </div>
  </div>
  <?php endif; ?>
</header>
<nav id="side"><?= $sidebar ?></nav>

<main>
  <h1 class="h4">Investments Report</h1>
  <p class="text-muted"><?= dt_e($period) ?></p>
  <?php if ($failed): ?><div class="alert alert-danger">The report could not be loaded. Refresh the page.</div><?php endif; ?>

  <div class="card shadow-sm mb-3"><div class="card-body">
    <form method="get" action="investmentsreport.php" class="form-row align-items-end">
      <div class="form-group col-lg"><label for="from">From</label><input type="date" class="form-control" id="from" name="from" value="<?= dt_e($f['from']) ?>"></div>
      <div class="form-group col-lg"><label for="to">To</label><input type="date" class="form-control" id="to" name="to" value="<?= dt_e($f['to']) ?>"></div>
      <div class="form-group col-lg"><label for="type">Investee type</label><select class="form-control" id="type" name="type"><?php bf_options(['Individual' => 'Individual', 'Corporate' => 'Corporate'], $f['type']); ?></select></div>
      <div class="form-group col-lg"><label for="investmentterm">Investment term</label><select class="form-control" id="investmentterm" name="investmentterm"><?php bf_options(['Monthly' => 'Monthly', 'Yearly' => 'Yearly'], $f['investmentterm']); ?></select></div>
      <div class="form-group col-lg"><label for="investee">Investee</label><select class="form-control" id="investee" name="investee"><?php bf_options($investees, $f['investee']); ?></select></div>
      <div class="form-group col-lg"><label for="account">Paid from</label><select class="form-control" id="account" name="account"><?php bf_options($accounts, $f['account']); ?></select></div>
      <div class="form-group col-lg-auto"><button class="btn btn-primary">Filter</button> <a class="btn btn-secondary" href="investmentsreport.php">Reset</a></div>
    </form>
  </div></div>

  <div class="row">
    <?php foreach (['Total invested' => '$' . $total, 'Total gain' => '$' . $gain, 'Total loss' => '$' . $loss, 'Total drawn' => '$' . $drawn, 'Balance' => '$' . $balance, 'Investments' => count($rows), 'Investees' => count($people)] as $label => $value): ?>
      <div class="col-md mb-3"><div class="card shadow-sm"><div class="card-body py-3"><div class="text-muted"><?= $label ?></div><div class="h4 mb-0"><?= dt_e($value) ?></div></div></div></div>
    <?php endforeach; ?>
  </div>

  <div class="card shadow-sm"><div class="card-body">
    <div class="table-responsive"><table id="tbl" class="table table-hover table-bordered w-100">
      <thead><tr><th>#</th><th>Date</th><th>Investee</th><th>Investee Type</th><th>Investment Term</th><th>Duration</th><th>Paid From</th><th>Invested In</th><th>Note</th><th class="text-right">Amount</th><th class="text-right">Gain</th><th class="text-right">Loss</th><th class="text-right">Drawn</th><th class="text-right">Balance</th></tr></thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
          <tr><?php foreach (['investmentid', 'investmentdate', 'investee', 'investeetype', 'investmentterm', 'durationmonths', 'paidfrom', 'investedin', 'note'] as $k): ?><td<?= $k === 'durationmonths' ? ' data-order="' . (int)$r[$k] . '"' : '' ?>><?= dt_e($k === 'durationmonths' ? bf_duration((int)$r[$k]) : ($r[$k] ?? '')) ?></td><?php endforeach; ?>
            <td class="text-right"><?= number_format((float)$r['amount'], 2) ?></td>
            <td class="text-right t-gain"><?= number_format((float)$r['gain'], 2) ?></td>
            <td class="text-right t-loss"><?= number_format((float)$r['loss'], 2) ?></td>
            <td class="text-right"><?= number_format((float)$r['drawn'], 2) ?></td>
            <td class="text-right"><?= bf_money(bf_cents($r['amount']) + bf_cents($r['gain']) - bf_cents($r['loss']) - bf_cents($r['drawn'])) ?></td></tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot><tr><th></th><th></th><th></th><th></th><th></th><th></th><th></th><th></th><th>Total</th><th class="text-right"><?= $total ?></th><th class="text-right"><?= $gain ?></th><th class="text-right"><?= $loss ?></th><th class="text-right"><?= $drawn ?></th><th class="text-right"><?= $balance ?></th></tr></tfoot>
    </table></div>
  </div></div>
  <footer class="text-center text-muted pt-4">&copy; <?= date('Y') ?> Bushra Farming and Livestock. All rights reserved.</footer>
</main>

<script nonce="<?= $n ?>" src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js"></script>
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
<script nonce="<?= $n ?>">
$(function () {
  var PERIOD = <?= json_encode($period, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  $('#tbl').DataTable({
    paging: false,
    order: [[1, 'asc']],
    dom: "<'d-flex flex-wrap justify-content-between mb-2'Bf>rt",
    buttons: [['copyHtml5', 'copy', 'Copy'], ['csvHtml5', 'file-csv', 'CSV'], ['excelHtml5', 'file-excel', 'Excel'], ['pdfHtml5', 'file-pdf', 'PDF'], ['print', 'print', 'Print']].map(function (b) {
      return { extend: b[0], text: '<i class="fas fa-' + b[1] + '"></i> ' + b[2], className: 'btn-sm', orientation: 'landscape', pageSize: 'A4',
        title: 'Bushra Farming and Livestock - Investments Report', messageTop: PERIOD, footer: true };
    }),
    language: { emptyTable: 'No investments for these filters' }
  });
  $('#toggle').on('click', function () { $('body').toggleClass('closed'); });
  /* User menu (same behavior as dashboard.php) */
  (function () {
    var userBtn     = document.getElementById('userToggle');
    var userMenu    = document.getElementById('userMenu');
    var logoutBtn   = document.getElementById('logoutBtn');
    var logoutLabel = document.getElementById('logoutLabel');

    function setMenu(open) {
      userMenu.classList.toggle('show', open);
      userBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    userBtn.addEventListener('click', function (e) { e.stopPropagation(); setMenu(!userMenu.classList.contains('show')); });
    document.addEventListener('click', function (e) { if (!userMenu.contains(e.target)) setMenu(false); });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && userMenu.classList.contains('show')) { setMenu(false); userBtn.focus(); }
    });

    document.getElementById('logout').addEventListener('submit', function (e) {
      if (!window.confirm('Are you sure you want to log out?')) { e.preventDefault(); return; }
      logoutBtn.disabled = true;
      logoutLabel.textContent = 'Logging out\u2026';
    });
    window.addEventListener('pageshow', function () {
      logoutBtn.disabled = false;
      logoutLabel.textContent = 'Logout';
    });
  })();
});
</script>
</body>
</html>