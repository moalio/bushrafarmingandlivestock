<?php

declare(strict_types=1);

/**
 * pages/farmsreport.php
 * Reports > Farms Report (permission 8-25). READ-ONLY: SELECT queries only.
 * Stock tables show today's stock. All other tables follow the From / To dates.
 */

require_once __DIR__ . '/../db.php';

if (!defined('DT_ALLOW_CDN')) {
    define('DT_ALLOW_CDN', true);
}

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
        $n = dt_nonce();
        header("Content-Security-Policy: default-src 'self'; style-src 'self' 'nonce-{$n}' https://fonts.googleapis.com https://cdn.jsdelivr.net https://cdnjs.cloudflare.com; font-src https://fonts.gstatic.com https://cdnjs.cloudflare.com; script-src 'self' 'nonce-{$n}'; img-src 'self' data:; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: same-origin');
    }
}

if (!function_exists('dt_icon')) {
    function dt_icon(string $name): string
    {
        static $p = [
            'home' => 'M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2zM9 22V12h6v10',
            'livestock' => 'M12 11c-3 0-6 3.5-6 6.5 0 4 4 1.3 6 1.3s6 2.700 6-1.3c0-3-3-6.500-6-6.500zM5 9v2M9 4v2M15 4v2M19 9v2',
            'farms' => 'M7 12a4 4 0 1 0 0 8 4 4 0 0 0 0-8zM19 16a2 2 0 1 0 0 4 2 2 0 0 0 0-4zM4 13V6h5l2 4h6l3 4v2M11 18h6',
            'products' => 'M20.6 13.4l-7.2 7.2a2 2 0 0 1-2.8 0L2 12V2h10l8.600 8.600a2 2 0 0 1 0 2.800zM7 7h.01',
            'people' => 'M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2M9 3a4 4 0 1 0 0 8 4 4 0 0 0 0-8zM23 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8',
            'workspace' => 'M3 3h7v9H3zM14 3h7v5h-7zM14 12h7v9h-7zM3 16h7v5H3z',
            'accounting' => 'M18 20V10M12 20V4M6 20v-6',
            'reports' => 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M16 13H8M16 17H8',
            'settings' => 'M12 9a3 3 0 1 0 0 6 3 3 0 0 0 0-6zM12 2v3M12 19v3M2 12h3M19 12h3M4.900 4.900L7 7M17 17l2.100 2.100M19.100 4.900L17 7M7 17l-2.100 2.100',
            'activities' => 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zM12 6v6l4 2',
            'menu' => 'M3 12h18M3 6h18M3 18h18',
            'logout' => 'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9',
            'caret' => 'M6 9l6 6 6-6',
        ];

        return '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . ($p[$name] ?? '') . '"/></svg>';
    }
}

dt_security_headers();
dt_require_login();
dt_require_permission(8, 25);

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
$db = dt_pdo();

/* ---------- Filters ---------- */
$date = static function (string $key, string $default): string {
    $v = is_string($_GET[$key] ?? null) ? $_GET[$key] : '';
    $d = DateTime::createFromFormat('!Y-m-d', $v);

    return $d && $d->format('Y-m-d') === $v ? $v : $default;
};
$from = $date('from', date('Y-m-01'));
$to   = $date('to', date('Y-m-d'));
if ($from > $to) {
    [$from, $to] = [$to, $from];
}

/* ---------- Report definitions: [title, uses dates, columns [label, type], SQL] ; type t=text q=qty m=money ---------- */
$status = static fn (string $a): string => "CASE WHEN $a.paidamount >= $a.totalamount THEN 'Paid' WHEN $a.paidamount > 0 THEN 'Partial' ELSE 'Unpaid' END";

$purchase = static fn (string $table, string $id): array => [
    [['Date', 't'], ['No', 't'], ['Supplier', 't'], ['Reference', 't'], ['Total', 'm'], ['Paid', 'm'], ['Balance', 'm'], ['Status', 't']],
    "SELECT p.purchasedate, p.$id, s.name, p.reference, p.totalamount, p.paidamount, GREATEST(p.totalamount - p.paidamount, 0), {$status('p')}
       FROM $table p LEFT JOIN suppliers s ON s.supplierid = p.supplierid
      WHERE p.purchasedate BETWEEN :f AND :t ORDER BY p.purchasedate, p.$id",
];
$adjust = static fn (string $table, string $item, string $itemId, string $name): array => [
    [['Date', 't'], ['Item', 't'], ['Type', 't'], ['Quantity', 'q'], ['Unit', 't'], ['Increase value', 'm'], ['Decrease value', 'm'], ['Reason', 't']],
    "SELECT a.adjustmentdate, i.$name, a.adjustmenttype, a.quantity, i.unit,
            IF(a.adjustmenttype = 'Increase', a.totalcost, 0), IF(a.adjustmenttype = 'Decrease', a.totalcost, 0), a.reason
       FROM $table a LEFT JOIN $item i ON i.$itemId = a.$itemId
      WHERE a.adjustmentdate BETWEEN :f AND :t ORDER BY a.adjustmentdate",
];
$stock = [['Item', 't'], ['Available', 'q'], ['Unit', 't'], ['Unit cost', 'm'], ['Stock value', 'm']];

$reports = [
    'rmstock' => ['Raw material stock (today)', false, $stock,
        'SELECT rawmaterialname, availablequantity, unit, IF(availablequantity > 0, purchasecost / availablequantity, 0), purchasecost FROM rawmaterialstock ORDER BY rawmaterialname'],
    'rmbuy'   => ['Raw material purchases', true, ...$purchase('rawmaterialpurchases', 'rawmaterialpurchaseid')],
    'rmadj'   => ['Raw material adjustments', true, ...$adjust('rawmaterialadjustments', 'rawmaterials', 'rawmaterialid', 'rawmaterialname')],
    'wip'     => ['Work in process batches (by start date)', true,
        [['Start', 't'], ['Batch no', 't'], ['Batch name', 't'], ['Materials', 'm'], ['Farm activities', 'm'], ['Running costs', 'm'], ['Total cost', 'm'], ['Transferred', 'm'], ['Left in WIP', 'm'], ['Status', 't']],
        "SELECT b.startdate, CONCAT('WIP-', b.workinprocessbatchid), b.batchname, s.materialscost, s.activitiescost, s.runningcosts, s.totalcost,
                COALESCE(x.cost, 0), s.totalcost - COALESCE(x.cost, 0), b.status
           FROM workinprocessbatches b
           JOIN workinprocesssummary s ON s.workinprocessbatchid = b.workinprocessbatchid
      LEFT JOIN (SELECT workinprocessbatchid, SUM(totalcost) AS cost FROM wiptransfers GROUP BY workinprocessbatchid) x ON x.workinprocessbatchid = b.workinprocessbatchid
          WHERE b.startdate BETWEEN :f AND :t ORDER BY b.startdate"],
    'wipmat'  => ['WIP raw materials used', true,
        [['Date', 't'], ['Batch', 't'], ['Batch name', 't'], ['Raw material', 't'], ['Quantity', 'q'], ['Unit', 't'], ['Unit cost', 'm'], ['Total cost', 'm']],
        "SELECT m.usagedate, CONCAT('WIP-', m.workinprocessbatchid), b.batchname, r.rawmaterialname, m.quantity, r.unit, m.costeach, m.totalcost
           FROM workinprocessmaterials m
      LEFT JOIN workinprocessbatches b ON b.workinprocessbatchid = m.workinprocessbatchid
      LEFT JOIN rawmaterials r ON r.rawmaterialid = m.rawmaterialid
          WHERE m.usagedate BETWEEN :f AND :t ORDER BY m.usagedate, m.workinprocessmaterialid"],
    'wipact'  => ['WIP farm activities', true,
        [['Date', 't'], ['Batch', 't'], ['Batch name', 't'], ['Activity', 't'], ['Payee', 't'], ['Description', 't'], ['Amount', 'm'], ['Paid', 'm'], ['Balance', 'm']],
        "SELECT c.costdate, CONCAT('WIP-', c.workinprocessbatchid), b.batchname, c.activitytype, c.payee, c.description,
                c.amount, c.paidamount, GREATEST(c.amount - c.paidamount, 0)
           FROM workinprocesscosts c
      LEFT JOIN workinprocessbatches b ON b.workinprocessbatchid = c.workinprocessbatchid
          WHERE c.activitytype IS NOT NULL AND c.costdate BETWEEN :f AND :t ORDER BY c.costdate, c.workinprocesscostid"],
    'wipcost' => ['WIP running costs', true,
        [['Date', 't'], ['Batch', 't'], ['Batch name', 't'], ['Payee', 't'], ['Description', 't'], ['Amount', 'm'], ['Paid', 'm'], ['Balance', 'm']],
        "SELECT c.costdate, CONCAT('WIP-', c.workinprocessbatchid), b.batchname, c.payee, c.description,
                c.amount, c.paidamount, GREATEST(c.amount - c.paidamount, 0)
           FROM workinprocesscosts c
      LEFT JOIN workinprocessbatches b ON b.workinprocessbatchid = c.workinprocessbatchid
          WHERE c.activitytype IS NULL AND c.costdate BETWEEN :f AND :t ORDER BY c.costdate, c.workinprocesscostid"],
    'trf'     => ['Transfers to finished goods', true,
        [['Date', 't'], ['Batch', 't'], ['Finished good', 't'], ['Quantity', 'q'], ['Unit', 't'], ['Total cost', 'm']],
        "SELECT w.transferdate, CONCAT('WIP-', w.workinprocessbatchid), g.finishedgoodname, w.quantity, g.unit, w.totalcost
           FROM wiptransfers w LEFT JOIN finishedgoods g ON g.finishedgoodid = w.finishedgoodid
          WHERE w.transferdate BETWEEN :f AND :t ORDER BY w.transferdate"],
    'fgstock' => ['Finished goods stock (today)', false, $stock,
        'SELECT finishedgoodname, availablequantity, unit, IF(availablequantity > 0, stockcost / availablequantity, 0), stockcost FROM finishedgoodstock ORDER BY finishedgoodname'],
    'fgbuy'   => ['Finished goods purchases', true, ...$purchase('fgpurchases', 'fgpurchaseid')],
    'sales'   => ['Finished goods sales', true,
        [['Date', 't'], ['No', 't'], ['Customer', 't'], ['Total', 'm'], ['Received', 'm'], ['Balance', 'm'], ['Cost', 'm'], ['Gross profit', 'm'], ['Status', 't']],
        "SELECT s.saledate, s.fgsaleid, c.name, s.totalamount, s.paidamount, GREATEST(s.totalamount - s.paidamount, 0),
                COALESCE(i.cost, 0), s.totalamount - COALESCE(i.cost, 0), {$status('s')}
           FROM fgsales s
      LEFT JOIN customers c ON c.customerid = s.customerid
      LEFT JOIN (SELECT fgsaleid, SUM(totalcost) AS cost FROM fgsaleitems GROUP BY fgsaleid) i ON i.fgsaleid = s.fgsaleid
          WHERE s.saledate BETWEEN :f AND :t ORDER BY s.saledate, s.fgsaleid"],
    'quotes'  => ['Quotations', true,
        [['Date', 't'], ['No', 't'], ['Customer', 't'], ['Reference', 't'], ['Valid until', 't'], ['Total', 'm']],
        'SELECT q.quotationdate, q.fgquotationid, c.name, q.reference, q.validuntil, q.totalamount
           FROM fgquotations q LEFT JOIN customers c ON c.customerid = q.customerid
          WHERE q.quotationdate BETWEEN :f AND :t ORDER BY q.quotationdate'],
    'fgadj'   => ['Finished goods adjustments', true, ...$adjust('fgadjustments', 'finishedgoods', 'finishedgoodid', 'finishedgoodname')],
    'fgexp'   => ['Finished goods expenses', true,
        [['Date', 't'], ['No', 't'], ['Payee', 't'], ['Description', 't'], ['Expense account', 't'], ['Amount', 'm'], ['Paid', 'm'], ['Balance', 'm'], ['Status', 't']],
        "SELECT e.expensedate, e.fgexpenseid, e.payee, e.description, a.accountname, e.amount, e.paidamount, GREATEST(e.amount - e.paidamount, 0),
                CASE WHEN e.paidamount >= e.amount THEN 'Paid' WHEN e.paidamount > 0 THEN 'Partial' ELSE 'Unpaid' END
           FROM fgexpenses e LEFT JOIN accounts a ON a.accountid = e.expenseaccountid
          WHERE e.expensedate BETWEEN :f AND :t ORDER BY e.expensedate, e.fgexpenseid"],
    'moves'   => ['Item moves', true,
        [['Date', 't'], ['No', 't'], ['Direction', 't'], ['Type', 't'], ['Farm item', 't'], ['Product', 't'], ['Quantity', 'q'], ['Unit', 't'], ['To products', 'm'], ['From products', 'm']],
        "SELECT v.moveddate, v.itemmoveid,
                IF(v.direction = 'ToProduct', 'Farm to Products', 'Products to Farm'),
                IF(v.itemtype = 'RawMaterial', 'Raw material', 'Finished good'),
                COALESCE(r.rawmaterialname, g.finishedgoodname), p.productname, v.quantity, COALESCE(r.unit, g.unit),
                IF(v.direction = 'ToProduct', v.totalcost, 0), IF(v.direction = 'FromProduct', v.totalcost, 0)
           FROM itemmoves v
      LEFT JOIN rawmaterials r ON v.itemtype = 'RawMaterial' AND r.rawmaterialid = v.itemid
      LEFT JOIN finishedgoods g ON v.itemtype = 'FinishedGood' AND g.finishedgoodid = v.itemid
      LEFT JOIN products p ON p.productid = v.productid
          WHERE v.moveddate BETWEEN :f AND :t ORDER BY v.moveddate, v.itemmoveid"],
];

$section = is_string($_GET['section'] ?? null) && isset($reports[$_GET['section']]) ? $_GET['section'] : '';

/* ---------- Run (all reports, so the summary is always complete) ---------- */
$data = [];
try {
    foreach ($reports as $key => [$title, $dated, $cols, $sql]) {
        $st = $db->prepare($sql);
        $st->execute($dated ? ['f' => $from, 't' => $to] : []);
        $rows   = $st->fetchAll(PDO::FETCH_NUM);
        $totals = [];
        foreach ($cols as $i => [, $type]) {
            if ($type === 'm' && !str_starts_with($cols[$i][0], 'Unit')) {
                $totals[$i] = array_sum(array_map(static fn (array $r): int => (int)round((float)$r[$i] * 100), $rows)) / 100;
            }
        }
        $data[$key] = [$rows, $totals];
    }
} catch (PDOException $e) {
    error_log('[farmsreport] ' . $e->getMessage());
    http_response_code(500);
    exit('The report could not be loaded. Please try again.');
}

$money = static fn (float|string|null $v): string => ((float)$v < 0 ? '-$' : '$') . number_format(abs((float)$v), 2);
$cell  = static function (mixed $v, string $type) use ($money): string {
    return match ($type) {
        'm'     => $money($v),
        'q'     => rtrim(rtrim(number_format((float)$v, 4), '0'), '.'),
        default => (string)($v ?? '') === '' ? '-' : (string)$v,
    };
};
$summary = [
    'Sales'                  => $data['sales'][1][3],
    'Gross profit'           => $data['sales'][1][7],
    'Owed by customers'      => $data['sales'][1][5],
    'Raw material purchases' => $data['rmbuy'][1][4],
    'Finished goods purchases' => $data['fgbuy'][1][4],
    'Raw material stock'     => $data['rmstock'][1][4],
    'Finished goods stock'   => $data['fgstock'][1][4],
    'WIP materials used'     => $data['wipmat'][1][7],
    'WIP farm activities'    => $data['wipact'][1][6],
    'WIP running costs'      => $data['wipcost'][1][5],
    'Finished goods expenses' => $data['fgexp'][1][5],
    'Moved to products'      => $data['moves'][1][8],
    'Moved from products'    => $data['moves'][1][9],
];

/* ---------- Menu: [label, icon, menu id, page, submenus] ---------- */
$menu = [
    ['Dashboard', 'home', 1, 'dashboard.php', []],
    ['Livestock', 'livestock', 3, 'livestock.php', []],
    ['Farms', 'farms', 13, 'farms.php', []],
    ['Products', 'products', 4, 'products.php', []],
    ['People', 'people', 6, '', ['Customers|customers|1', 'Suppliers|suppliers|2', 'Shareholders|shareholders|3', 'Employees|employees|4', 'Lenders|lenders|5', 'Investees|investees|6']],
    ['Workspace', 'workspace', 14, 'workspace.php', []],
    ['Accounting', 'accounting', 7, '', ['Chart of Accounts|chartofaccounts|1', 'Receipts|receipts|2', 'Customer Deposit|customerdeposit|9', 'Payments|payments|3', 'Expenses|expenses|4', 'Account Transfer|accounttransfer|5', "Owner's Equity|equity|6", 'Payrolls|payrolls|7', 'Assets|assets|8', 'General Journal|generaljournal|10', 'Investments|investments|11']],
    ['Reports', 'reports', 8, '', ['Sales Report|salesreport|1', 'Purchase Report|purchasesreport|2', 'Products Report|productsreport|23', 'Livestock|livestockreport|3', 'Customers|customersreport|4', 'Suppliers|suppliersreport|5', 'Employees|employeesreport|6', 'Shareholders|shareholdersreport|7', 'Users|usersreport|8', 'Chart of Accounts|chartofaccountsreport|9', 'Receipts|receiptsreport|10', 'Deposit Report|depositreport|21', 'Payments|paymentsreport|11', 'Cash Report|cashreport|12', 'Expenses|expensesreport|13', 'Account Transfer|accounttransferreport|14', 'Payrolls|payrollsreport|15', 'Assets|assetsreport|16', 'Investments Report|investmentsreport|24', 'Farms Report|farmsreport|25', 'Trial Balance|trialbalance|22', 'Income Statement|incomestatement|17', 'Equity Statement|equitystatement|18', 'Balance Sheet|balancesheet|19', 'Cash Flow|cashflow|20']],
    ['Settings', 'settings', 9, 'settings.php', []],
];

$user = (string)($_SESSION['name'] ?? $_SESSION['username'] ?? 'User');
$csrf = dt_csrf_field();
$logo = is_file(__DIR__ . '/../uploads/bushrofarmingandlivestocklogo.png') ? '../uploads/bushrofarmingandlivestocklogo.png' : '';
$farm = 'Bushra Farming and Livestock';
$n    = dt_e(dt_nonce());
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Farms Report | <?= dt_e($farm) ?></title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&amp;display=swap">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
<style nonce="<?= $n ?>">
:root{--red:#9d1d22;--green:#0f7a37;--accent:#16a04a;--line:#e9ecef;--bg:#f6f4f4;--head:#2a1213;--muted:#6b727b;--h:70px}
body{--side:240px;margin:0;font-family:Poppins,system-ui,sans-serif;font-size:15px;background:var(--bg);color:#4a4f57}
body.enlarged{--side:70px}
[hidden]{display:none!important}
.ico{width:18px;height:18px;flex:none}
.topbar{position:fixed;top:0;left:0;right:0;height:var(--h);z-index:999;display:flex}
.topbar-left{width:var(--side);background:#fff;border-right:1px solid var(--line);display:flex;align-items:center;justify-content:center}
.topbar-left img{height:46px;max-width:100%;object-fit:contain}
.brand-text{font-weight:600;font-size:14px;color:var(--red);text-align:center}
.navbar-custom{flex:1;display:flex;justify-content:space-between;align-items:center;background:#fff;padding-right:12px;box-shadow:0 2px 3px -2px rgba(0,0,0,.18)}
.menu-btn{border:0;background:#fff;color:var(--red);width:60px;height:100%}
.menu-btn .ico{width:24px;height:24px}
.nav-user{position:relative}
.nav-user-btn{display:flex;align-items:center;gap:10px;border:0;background:none;font-weight:500;color:var(--head)}
.avatar{width:36px;height:36px;background:var(--red);color:#fff;display:grid;place-items:center;font-weight:600}
.user-dropdown{display:none;position:absolute;right:0;top:calc(100% + 10px);min-width:230px;background:#fff;border-top:3px solid var(--accent);box-shadow:0 8px 24px rgba(0,0,0,.14);padding:6px 0}
.user-dropdown.show{display:block}
.user-head{padding:8px 20px;font-weight:500;color:var(--head);border-bottom:1px solid var(--line)}
.user-head small{display:block;color:var(--muted)}
.user-item{display:flex;align-items:center;gap:10px;width:100%;padding:9px 20px;background:none;border:0;color:#4a4f57}
.user-item:hover{background:var(--bg);color:var(--red);text-decoration:none}
.side-menu{position:fixed;top:var(--h);bottom:0;left:0;width:240px;overflow-y:auto;overflow-x:hidden;background:#fff;border-right:1px solid var(--line);padding:10px 0 30px;z-index:10}
.side-menu ul{list-style:none;margin:0;padding:0}
.side-menu a,.nav-btn{display:flex;align-items:center;gap:12px;width:100%;padding:13px 20px;border:0;border-left:4px solid transparent;background:none;color:#4a4f57;text-align:left;white-space:nowrap}
.side-menu .ico{color:var(--red)}
.side-menu a:hover,.nav-btn:hover,.nav-btn[aria-expanded="true"]{color:var(--red);background:var(--bg);text-decoration:none}
.nav-btn .ico:last-child{margin-left:auto;width:14px}
.nav-btn[aria-expanded="true"] .ico:last-child{transform:rotate(180deg)}
.sub{display:none;background:var(--bg)}.sub.show{display:block}
.side-menu .sub a{padding:11px 20px 11px 56px}
.side-menu a.active{color:var(--red);background:rgba(157,29,34,.08);font-weight:600}
.content-page{margin-left:var(--side);min-height:100vh;display:flex;flex-direction:column}
.content{flex:1;min-width:0;padding:var(--h) 20px 10px}
.page-title-box{padding:22px 0 18px}
.page-title-box h1{font-size:24px;font-weight:500;color:var(--head);margin:0}
.page-title-box p{margin:0;color:var(--muted)}
h2{font-size:17px;font-weight:600;color:var(--red);margin:0 0 14px}
.panel{background:#fff;padding:20px;margin-bottom:20px;box-shadow:0 6px 20px rgba(0,0,0,.03)}
.btn,.form-control{border-radius:0;font-size:14px}
.btn-brand{background:var(--red);color:#fff}.btn-brand:hover{color:#fff;background:#7a1519}
.sum{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:20px;margin-bottom:20px}
.sum div{background:#fff;padding:18px 20px;font-size:13px;font-weight:500;text-transform:uppercase;color:var(--muted)}
.sum b{display:block;font-size:26px;font-weight:600;color:var(--head)}
.table{margin:0;font-size:14px}.table th{background:var(--bg);color:var(--head);font-weight:600}
.table td,.table th{border-color:var(--line);padding:6px 8px}
.num{text-align:right;white-space:nowrap}
tfoot td{font-weight:600;background:var(--bg)}
.print-head{display:none}
.footer{border-top:1px solid rgba(112,112,112,.2);text-align:center;padding:19px 30px 20px;color:var(--muted)}
@media(min-width:769px){body.enlarged .side-menu{width:70px}body.enlarged .side-menu span,body.enlarged .nav-btn .ico:last-child,body.enlarged .sub,body.enlarged .brand-text{display:none}body.enlarged .side-menu a,body.enlarged .nav-btn{justify-content:center;padding:15px 0}}
@media(max-width:768px){body{--side:0px}.topbar-left{width:70px}.brand-text,.user-name{display:none}.side-menu{transform:translateX(-100%)}body.sidebar-open .side-menu{transform:none;box-shadow:4px 0 24px rgba(0,0,0,.18)}}
@page{size:A4 landscape;margin:8mm}
@media print{.topbar,.side-menu,.footer,.no-print{display:none!important}body{background:#fff;font-size:10px}.content-page{margin:0;min-height:0}.content{padding:0}.panel{padding:0;box-shadow:none}.print-head{display:block}.sum{grid-template-columns:repeat(5,1fr);gap:6px}.sum div{padding:6px;border:1px solid var(--line)}.sum b{font-size:14px}.table-responsive{overflow:visible}tr{break-inside:avoid}*{-webkit-print-color-adjust:exact;print-color-adjust:exact}}
</style>
</head>
<body>
<header class="topbar">
  <div class="topbar-left">
    <a href="dashboard.php"><?php if ($logo !== ''): ?><img src="<?= $logo ?>" alt="<?= dt_e($farm) ?>"><?php else: ?><span class="brand-text">Bushra Farming<br>&amp; Livestock</span><?php endif; ?></a>
  </div>
  <div class="navbar-custom">
    <button type="button" class="menu-btn" id="menuBtn" aria-label="Show or hide the menu"><?= dt_icon('menu') ?></button>
    <div class="nav-user">
      <button type="button" class="nav-user-btn" id="userBtn" aria-expanded="false">
        <span class="avatar"><?= dt_e(mb_strtoupper(mb_substr($user, 0, 1))) ?></span>
        <span class="user-name"><?= dt_e($user) ?></span>
      </button>
      <div class="user-dropdown" id="userMenu">
        <div class="user-head"><?= dt_e($user) ?><small><?= dt_e($farm) ?></small></div>
        <?php if (dt_has_permission(10, 1)): ?><a class="user-item" href="users.php"><?= dt_icon('people') ?> Users</a><?php endif; ?>
        <?php if (dt_has_permission(10, 2)): ?><a class="user-item" href="activities.php"><?= dt_icon('activities') ?> Activities</a><?php endif; ?>
        <form method="post" action="../index.php" class="m-0" id="logoutForm">
          <?= $csrf ?><input type="hidden" name="action" value="logout">
          <button type="submit" class="user-item"><?= dt_icon('logout') ?> Logout</button>
        </form>
      </div>
    </div>
  </div>
</header>

<nav class="side-menu" aria-label="Main navigation">
<ul>
<?php foreach ($menu as [$label, $icon, $menuId, $page, $subs]):
    if ($subs === []):
        if (dt_has_permission($menuId, 1)): ?>
  <li><a href="<?= $page ?>" title="<?= $label ?>"><?= dt_icon($icon) ?> <span><?= $label ?></span></a></li>
<?php   endif;
        continue;
    endif;
    $allowed = array_filter(array_map(static fn (string $s): array => explode('|', $s), $subs), static fn (array $s): bool => dt_has_permission($menuId, (int)$s[2]));
    if (!$allowed) {
        continue;
    }
    $open = $menuId === 8; ?>
  <li>
    <button type="button" class="nav-btn" data-sub title="<?= $label ?>" aria-expanded="<?= $open ? 'true' : 'false' ?>"><?= dt_icon($icon) ?> <span><?= $label ?></span><?= dt_icon('caret') ?></button>
    <div class="sub<?= $open ? ' show' : '' ?>">
      <?php foreach ($allowed as [$subLabel, $file]): ?><a href="<?= $file ?>.php"<?= $file === 'farmsreport' ? ' class="active" aria-current="page"' : '' ?>><span><?= dt_e($subLabel) ?></span></a><?php endforeach; ?>
    </div>
  </li>
<?php endforeach; ?>
</ul>
</nav>

<div class="content-page">
<main class="content">
  <div class="page-title-box no-print">
    <h1>Farms Report</h1>
    <p>Raw materials, work in process and finished goods of the farm.</p>
  </div>
  <div class="no-print">
    <form class="panel form-row align-items-end mx-0" method="get">
      <div class="col-md-3 mb-2"><label for="from">From</label><input type="date" class="form-control" id="from" name="from" value="<?= $from ?>" required></div>
      <div class="col-md-3 mb-2"><label for="to">To</label><input type="date" class="form-control" id="to" name="to" value="<?= $to ?>" required></div>
      <div class="col-md-3 mb-2"><label for="section">Section</label>
        <select class="form-control" id="section" name="section">
          <option value="">All sections</option>
          <?php foreach ($reports as $key => $r): ?><option value="<?= $key ?>"<?= $key === $section ? ' selected' : '' ?>><?= dt_e($r[0]) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3 mb-2">
        <button type="submit" class="btn btn-brand"><i class="fas fa-search"></i> Find</button>
        <button type="button" class="btn btn-secondary" id="csvBtn"><i class="fas fa-file-csv"></i> CSV</button>
        <button type="button" class="btn btn-secondary" id="printBtn"><i class="fas fa-print"></i> Print</button>
      </div>
    </form>
  </div>

  <div class="print-head"><h1><?= dt_e($farm) ?>: Farms Report</h1><p>From <?= $from ?> to <?= $to ?></p></div>

  <div class="sum">
    <?php foreach ($summary as $label => $value): ?><div><?= $label ?><b><?= $money($value) ?></b></div><?php endforeach; ?>
  </div>

<?php foreach ($reports as $key => [$title, , $cols]):
    if ($section !== '' && $section !== $key) {
        continue;
    }
    [$rows, $totals] = $data[$key]; ?>
  <section class="panel">
    <h2><?= dt_e($title) ?></h2>
    <div class="table-responsive">
      <table class="table table-bordered table-hover" data-title="<?= dt_e($title) ?>">
        <thead><tr><?php foreach ($cols as [$label, $type]): ?><th<?= $type !== 't' ? ' class="num"' : '' ?>><?= $label ?></th><?php endforeach; ?></tr></thead>
        <tbody>
          <?php foreach ($rows as $row): ?>
            <tr><?php foreach ($cols as $i => [, $type]): ?><td<?= $type !== 't' ? ' class="num"' : '' ?>><?= dt_e($cell($row[$i], $type)) ?></td><?php endforeach; ?></tr>
          <?php endforeach; ?>
          <?php if (!$rows): ?><tr><td colspan="<?= count($cols) ?>" class="text-center">No records for this selection.</td></tr><?php endif; ?>
        </tbody>
        <?php if ($rows && $totals): ?>
          <tfoot><tr><?php foreach ($cols as $i => $c): ?><td class="num"><?= isset($totals[$i]) ? $money($totals[$i]) : ($i === 0 ? 'Total' : '') ?></td><?php endforeach; ?></tr></tfoot>
        <?php endif; ?>
      </table>
    </div>
  </section>
<?php endforeach; ?>
</main>
<footer class="footer">&copy; <?= date('Y') ?> <?= dt_e($farm) ?>. All rights reserved.</footer>
</div>

<script nonce="<?= $n ?>">
(function () {
    'use strict';
    var body = document.body;
    var mobile = window.matchMedia('(max-width: 768px)');
    try { if (!mobile.matches && localStorage.getItem('dt_sidebar') === 'collapsed') { body.classList.add('enlarged'); } } catch (e) {}
    document.getElementById('menuBtn').addEventListener('click', function () {
        if (mobile.matches) { body.classList.toggle('sidebar-open'); return; }
        body.classList.toggle('enlarged');
        try { localStorage.setItem('dt_sidebar', body.classList.contains('enlarged') ? 'collapsed' : 'open'); } catch (e) {}
    });

    var subs = document.querySelectorAll('[data-sub]');
    subs.forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (!mobile.matches) { body.classList.remove('enlarged'); }
            var open = btn.getAttribute('aria-expanded') !== 'true';
            subs.forEach(function (other) {
                var on = other === btn && open;
                other.setAttribute('aria-expanded', on ? 'true' : 'false');
                other.nextElementSibling.classList.toggle('show', on);
            });
        });
    });

    var userBtn = document.getElementById('userBtn');
    var userMenu = document.getElementById('userMenu');
    userBtn.addEventListener('click', function (e) {
        e.stopPropagation();
        userBtn.setAttribute('aria-expanded', userMenu.classList.toggle('show') ? 'true' : 'false');
    });
    document.addEventListener('click', function (e) {
        if (!userMenu.contains(e.target)) { userMenu.classList.remove('show'); userBtn.setAttribute('aria-expanded', 'false'); }
    });
    document.getElementById('logoutForm').addEventListener('submit', function (e) {
        if (!window.confirm('Are you sure you want to log out?')) { e.preventDefault(); }
    });
    document.getElementById('printBtn').addEventListener('click', function () { window.print(); });

    function csvCell(text) {
        var v = text.trim();
        if (/^[=+@\t\r]/.test(v) || /^-[^$\d]/.test(v)) { v = "'" + v; }   // stop spreadsheet formulas
        return '"' + v.replace(/"/g, '""') + '"';
    }
    document.getElementById('csvBtn').addEventListener('click', function () {
        var lines = [csvCell('Summary')];
        document.querySelectorAll('.sum div').forEach(function (card) {
            lines.push(csvCell(card.firstChild.textContent) + ',' + csvCell(card.querySelector('b').textContent));
        });
        lines.push('');
        document.querySelectorAll('table[data-title]').forEach(function (table) {
            lines.push(csvCell(table.dataset.title));
            Array.prototype.forEach.call(table.rows, function (row) {
                lines.push(Array.prototype.map.call(row.cells, function (c) { return csvCell(c.textContent); }).join(','));
            });
            lines.push('');
        });
        var a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob(['\ufeff' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' }));
        a.download = 'farms-report-<?= $from ?>-to-<?= $to ?>.csv';
        a.click();
        URL.revokeObjectURL(a.href);
    });
})();
</script>
</body>
</html>