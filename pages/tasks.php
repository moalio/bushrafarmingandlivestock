<?php
declare(strict_types=1);
/**
 * pages/tasks.php: Workspace > Tasks (permission 14-2).
 * Add, edit, delete, assign and follow up on tasks. Tables: tasks, taskcomments.
 */

if (!defined('DT_ALLOW_CDN')) { define('DT_ALLOW_CDN', true); }
require_once __DIR__ . '/../db.php';

const BF_STATUSES   = ['Pending', 'In Progress', 'Completed', 'Cancelled'];
const BF_PRIORITIES = ['Low', 'Medium', 'High', 'Urgent'];

final class BfFail extends RuntimeException {}

function bf_q(string $sql, array $p = []): PDOStatement
{
    $s = dt_pdo()->prepare($sql);
    $s->execute($p);
    return $s;
}

function bf_json(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function bf_user(): int
{
    return (int)($_SESSION['userid'] ?? $_SESSION['user_id'] ?? 0);
}

function bf_log(string $action, int $id, string $text): void
{
    bf_q('INSERT INTO activitylogs (userid, invoicenumber, action, description, activitydate) VALUES (:u, :r, :a, :d, NOW())',
        ['u' => bf_user() ?: null, 'r' => "TASK-$id", 'a' => $action, 'd' => mb_substr($text, 0, 255)]);
}

function bf_row(int $id): array
{
    $row = bf_q('SELECT * FROM tasks WHERE taskid = :id FOR UPDATE', ['id' => $id])->fetch(PDO::FETCH_ASSOC);
    if (!$row) { throw new BfFail('Task not found.'); }
    return $row;
}

function bf_date(string $field): ?string
{
    $v = trim((string)($_POST[$field] ?? ''));
    if ($v === '') { return null; }
    $p = DateTime::createFromFormat('Y-m-d', $v);
    if (!$p || $p->format('Y-m-d') !== $v) { throw new BfFail('Enter a valid date.'); }
    return $v;
}

function bf_note(int $task, ?string $comment, ?string $old, ?string $new): void
{
    bf_q('INSERT INTO taskcomments (taskid, userid, comment, oldstatus, newstatus) VALUES (:t, :u, :c, :o, :n)',
        ['t' => $task, 'u' => bf_user(), 'c' => $comment, 'o' => $old, 'n' => $new]);
}

function bf_save(): array
{
    $id    = max(0, (int)($_POST['taskid'] ?? 0));
    $title = trim((string)($_POST['title'] ?? ''));
    $text  = trim((string)($_POST['description'] ?? ''));
    $d = ['title' => $title, 'description' => $text !== '' ? $text : null,
        'priority' => (string)($_POST['priority'] ?? ''), 'status' => (string)($_POST['status'] ?? ''),
        'startdate' => bf_date('startdate'), 'duedate' => bf_date('duedate'),
        'assigneduserid' => (int)($_POST['assigneduserid'] ?? 0) ?: null];

    if ($title === '' || mb_strlen($title) > 150) { throw new BfFail('Enter a title of up to 150 characters.'); }
    if (mb_strlen($text) > 5000) { throw new BfFail('The description is too long.'); }
    if (!in_array($d['priority'], BF_PRIORITIES, true) || !in_array($d['status'], BF_STATUSES, true)) { throw new BfFail('Select a priority and status.'); }
    if ($d['startdate'] && $d['duedate'] && $d['duedate'] < $d['startdate']) { throw new BfFail('The due date cannot be before the start date.'); }

    dt_transaction(static function () use ($id, $d): void {
        $row = $id ? bf_row($id) : [];
        // Only active users can be assigned; the current assignee may stay.
        if ($d['assigneduserid'] && !bf_q("SELECT 1 FROM users WHERE userid = :id AND (status = 'ON' OR userid = :cur)",
            ['id' => $d['assigneduserid'], 'cur' => (int)($row['assigneduserid'] ?? 0)])->fetchColumn()) {
            throw new BfFail('The chosen user does not exist or is deactivated.');
        }
        $d['completeddate'] = $d['status'] !== 'Completed' ? null
            : (($row['status'] ?? '') === 'Completed' ? $row['completeddate'] : date('Y-m-d H:i:s'));
        if (!$id) { $d['createdby'] = bf_user(); }
        $cols = array_keys($d);
        if ($id) {
            $set = implode(', ', array_map(static fn ($c) => "$c = :$c", $cols));
            bf_q("UPDATE tasks SET $set WHERE taskid = :id", $d + ['id' => $id]);
            if ($row['status'] !== $d['status']) { bf_note($id, null, $row['status'], $d['status']); }
        } else {
            bf_q('INSERT INTO tasks (' . implode(', ', $cols) . ') VALUES (:' . implode(', :', $cols) . ')', $d);
        }
        $task = $id ?: (int)dt_pdo()->lastInsertId();
        bf_log($id ? 'Update' : 'Add', $task, 'Task ' . ($id ? 'updated' : 'added') . ": {$d['title']}");
    });

    return ['success' => true, 'message' => $id ? 'Task updated.' : 'Task added.'];
}

function bf_comment(): array
{
    $id      = max(0, (int)($_POST['taskid'] ?? 0));
    $comment = trim((string)($_POST['comment'] ?? ''));
    $new     = (string)($_POST['newstatus'] ?? '');
    if (mb_strlen($comment) > 1000) { throw new BfFail('The note can have at most 1,000 characters.'); }
    if ($new !== '' && !in_array($new, BF_STATUSES, true)) { throw new BfFail('Select a valid status.'); }

    dt_transaction(static function () use ($id, $comment, $new): void {
        $row    = bf_row($id);
        $change = $new !== '' && $new !== $row['status'];
        if ($comment === '' && !$change) { throw new BfFail('Write a note or choose a new status.'); }
        if ($change) {
            bf_q('UPDATE tasks SET status = :s, completeddate = :c WHERE taskid = :id',
                ['s' => $new, 'c' => $new === 'Completed' ? date('Y-m-d H:i:s') : null, 'id' => $id]);
        }
        bf_note($id, $comment !== '' ? $comment : null, $change ? $row['status'] : null, $change ? $new : null);
        bf_log('Update', $id, "Follow-up on TASK-$id" . ($change ? ": {$row['status']} to $new" : ''));
    });

    return ['success' => true, 'message' => 'Follow-up saved.'];
}

function bf_delete(): array
{
    $id = max(0, (int)($_POST['taskid'] ?? 0));
    dt_transaction(static function () use ($id): void {
        $row = bf_row($id);
        bf_q('DELETE FROM tasks WHERE taskid = :id', ['id' => $id]); // follow-ups cascade
        bf_log('Delete', $id, "Task deleted: {$row['title']}");
    });

    return ['success' => true, 'message' => 'Task deleted.'];
}

dt_security_headers();
dt_require_login();
dt_require_permission(14, 2);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!dt_csrf_valid($_POST['csrf_token'] ?? null)) { bf_json(['success' => false, 'message' => 'Invalid security token. Refresh the page.'], 403); }
    try {
        bf_json(match ((string)($_POST['action'] ?? '')) {
            'list' => ['success' => true, 'data' => bf_q("SELECT t.*, u.name AS assignee, c.name AS creator,
                    (SELECT COUNT(*) FROM taskcomments n WHERE n.taskid = t.taskid) AS notes
                FROM tasks t LEFT JOIN users u ON u.userid = t.assigneduserid LEFT JOIN users c ON c.userid = t.createdby
                ORDER BY FIELD(t.status, 'In Progress', 'Pending', 'Completed', 'Cancelled'), t.duedate IS NULL, t.duedate,
                    FIELD(t.priority, 'Urgent', 'High', 'Medium', 'Low'), t.taskid DESC")->fetchAll(PDO::FETCH_ASSOC)],
            'history' => ['success' => true, 'data' => bf_q("SELECT n.comment, n.oldstatus, n.newstatus, n.createdat, COALESCE(u.name, 'System') AS username
                FROM taskcomments n LEFT JOIN users u ON u.userid = n.userid
                WHERE n.taskid = :id ORDER BY n.createdat DESC, n.taskcommentid DESC",
                ['id' => (int)($_POST['taskid'] ?? 0)])->fetchAll(PDO::FETCH_ASSOC)],
            'save'    => bf_save(),
            'comment' => bf_comment(),
            'delete'  => bf_delete(),
            default   => throw new BfFail('Unknown action.'),
        });
    } catch (BfFail $e) {
        bf_json(['success' => false, 'message' => $e->getMessage()]);
    } catch (Throwable $e) {
        dt_log_error('[tasks] ' . $e->getMessage());
        bf_json(['success' => false, 'message' => 'Server error. Please try again.'], 500);
    }
}

$csrf      = dt_csrf_token();
$csrfField = dt_csrf_field();
$userName  = trim((string)($_SESSION['name'] ?? '')) ?: (string)($_SESSION['username'] ?? 'User');
$n         = dt_e(dt_nonce());
$me        = bf_user();
$users     = bf_q('SELECT userid, name, status FROM users ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);

$logo = '';
foreach (['uploads', 'assets', 'images'] as $folder) {
    $found = glob(__DIR__ . "/../$folder/*logo*.{png,jpg,jpeg,webp,svg}", defined('GLOB_BRACE') ? GLOB_BRACE : 0);
    if ($found) { $logo = "../$folder/" . rawurlencode(basename($found[0])); break; }
}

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
        'settings'   => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M5 5l2 2M17 17l2 2M19 5l-2 2M7 17l-2 2"/>',
        'caret'      => '<polyline points="6 9 12 15 18 9"/>',
        'menu'       => '<line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/>',
    ];
    return '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$name] ?? '') . '</svg>';
}

/* Sidebar (same order and ids as dashboard.php). */
$nav = [
    ['Dashboard', 'home', 1, 'dashboard'], ['Livestock', 'livestock', 3, 'livestock'], ['Farms', 'farms', 13, 'farms'], ['Products', 'products', 4, 'products'],
    ['People', 'people', 6, [1 => ['customers', 'Customers'], 2 => ['suppliers', 'Suppliers'], 3 => ['shareholders', 'Shareholders'],
        4 => ['employees', 'Employees'], 5 => ['lenders', 'Lenders'], 6 => ['investees', 'Investees']]],
    ['Workspace', 'workspace', 14, 'workspace'],
    ['Accounting', 'accounting', 7, [1 => ['chartofaccounts', 'Chart of Accounts'], 2 => ['receipts', 'Receipts'], 9 => ['customerdeposit', 'Customer Deposit'],
        3 => ['payments', 'Payments'], 4 => ['expenses', 'Expenses'], 5 => ['accounttransfer', 'Account Transfer'], 6 => ['equity', "Owner's Equity"],
        7 => ['payrolls', 'Payrolls'], 8 => ['assets', 'Assets'], 10 => ['generaljournal', 'General Journal'], 11 => ['investments', 'Investments']]],
    ['Reports', 'reports', 8, [1 => ['salesreport', 'Sales Report'], 2 => ['purchasesreport', 'Purchase Report'], 23 => ['productsreport', 'Products Report'],
        3 => ['livestockreport', 'Livestock'], 4 => ['customersreport', 'Customers'], 5 => ['suppliersreport', 'Suppliers'], 6 => ['employeesreport', 'Employees'],
        7 => ['shareholdersreport', 'Shareholders'], 8 => ['usersreport', 'Users'], 9 => ['chartofaccountsreport', 'Chart of Accounts'],
        10 => ['receiptsreport', 'Receipts'], 21 => ['depositreport', 'Deposit Report'], 11 => ['paymentsreport', 'Payments'], 12 => ['cashreport', 'Cash Report'],
        13 => ['expensesreport', 'Expenses'], 14 => ['accounttransferreport', 'Account Transfer'], 15 => ['payrollsreport', 'Payrolls'],
        16 => ['assetsreport', 'Assets'], 24 => ['investmentsreport', 'Investments Report'], 25 => ['farmsreport', 'Farms Report'],
        22 => ['trialbalance', 'Trial Balance'], 17 => ['incomestatement', 'Income Statement'], 18 => ['equitystatement', 'Equity Statement'],
        19 => ['balancesheet', 'Balance Sheet'], 20 => ['cashflow', 'Cash Flow']]],
    ['Settings', 'settings', 9, 'settings'],
];
$sidebar = '';
foreach ($nav as [$label, $icon, $menu, $target]) {
    $head = bf_icon($icon) . ' <span>' . dt_e($label) . '</span>';
    if (is_string($target)) {
        if (dt_has_permission($menu, 1)) {
            $sidebar .= '<a href="' . $target . '.php"' . ($target === 'workspace' ? ' class="active"' : '') . '>' . $head . '</a>';
        }
        continue;
    }
    $links = '';
    foreach ($target as $sub => [$page, $text]) {
        if (dt_has_permission($menu, $sub)) { $links .= '<a href="' . $page . '.php">' . dt_e($text) . '</a>'; }
    }
    if ($links !== '') {
        $sidebar .= '<button type="button" data-toggle="collapse" data-target="#m' . $menu . '">' . $head . bf_icon('caret') . '</button>'
            . '<div class="collapse sub" id="m' . $menu . '" data-parent="#side">' . $links . '</div>';
    }
}
$can = ['users' => dt_has_permission(10, 1), 'activities' => dt_has_permission(10, 2)];
session_write_close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Tasks | Bushra Farming and Livestock</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&amp;display=swap">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap4.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.bootstrap4.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/2.1.4/toastr.min.css">
<style nonce="<?= $n ?>">
:root{--p:#9d1d22;--a:#0f7a37;--line:#e9ecef;--bg:#f6f4f4}
body{font-family:Poppins,system-ui,sans-serif;font-size:15px;background:var(--bg);color:#4a4f57}
.top{position:fixed;inset:0 0 auto;height:70px;background:#fff;display:flex;align-items:center;z-index:100;box-shadow:0 2px 3px -2px rgba(0,0,0,.18)}
.brand{display:flex;align-items:center;justify-content:center;width:240px;height:70px;border-right:1px solid var(--line);text-align:center;font-weight:600;font-size:14px;color:var(--p)}.brand img{height:46px;max-width:100%}
#toggle{border:0;background:none;color:var(--p);height:70px;width:60px}
#side{position:fixed;top:70px;bottom:0;left:0;width:240px;overflow-y:auto;padding:10px 0 30px;background:#fff;border-right:1px solid var(--line);z-index:90}
#side a,#side button{display:flex;align-items:center;gap:12px;width:100%;padding:13px 20px;border:0;border-left:4px solid transparent;background:none;color:#4a4f57;text-align:left;text-decoration:none}
.ico{width:18px;height:18px;flex:none}#side .ico{color:var(--p)}#side button .ico:last-child{margin-left:auto;width:14px;height:14px}
#side a:hover,#side button:hover{color:var(--p);background:var(--bg)}#side a.active{color:var(--p);background:rgba(157,29,34,.08);font-weight:600}
#side .sub{background:var(--bg)}#side .sub a{padding:11px 20px 11px 56px}
main{margin-left:240px;padding:92px 20px 20px}
body.closed #side{display:none}body.closed main{margin-left:0}
@media(max-width:768px){#side{display:none}main{margin-left:0;padding-left:12px;padding-right:12px}.brand{width:130px}body.closed #side{display:block}}
main h1{font-size:24px;color:#2a1213;margin:0}h2{font-size:17px;font-weight:600;color:var(--p);margin:0}
.crumb{font-size:14px;margin:0 0 2px}.crumb a{color:var(--p);font-weight:500}
.card,.btn,.form-control,.modal-content,.modal-header,.page-link{border-radius:0}.card{border:0}
.btn-primary,.page-item.active .page-link{background:var(--p);border-color:var(--p)}.page-link{color:var(--p)}
.btn-success{background:var(--a);border-color:var(--a)}
.dt-buttons .btn{background:#545b64;border-color:#545b64;color:#fff}
.modal-header{background:var(--p);color:#fff}.modal-header .close{color:#fff}
.stat{display:block;width:100%;border:0;border-left:4px solid var(--p);background:#fff;padding:12px 16px;text-align:left}.stat b{display:block;font-size:24px;color:#2a1213}
.pre{white-space:pre-wrap;overflow-wrap:anywhere}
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
  <p class="crumb"><a href="workspace.php">Workspace</a> / Tasks</p>
  <h1>Tasks</h1>
  <p class="text-muted">Create, assign and follow up on company tasks.</p>
  <div class="row">
    <?php foreach (['Pending' => 'Pending', 'In Progress' => 'In progress', 'Completed' => 'Completed', 'overdue' => 'Overdue'] as $key => $label): ?>
      <div class="col-6 col-lg-3 mb-3"><button type="button" class="stat shadow-sm" data-filter="<?= $key ?>"><?= $label ?><b data-count="<?= $key ?>">0</b></button></div>
    <?php endforeach; ?>
  </div>
  <div class="card shadow-sm"><div class="card-body">
    <div class="d-flex flex-wrap justify-content-between mb-3"><h2>Task List</h2>
      <div class="d-flex">
        <select class="form-control form-control-sm mr-2" id="filter" aria-label="Filter tasks">
          <option value="">All tasks</option><option value="mine">My tasks</option>
          <?php foreach (BF_STATUSES as $s): ?><option value="<?= $s ?>"><?= $s ?></option><?php endforeach; ?>
          <option value="overdue">Overdue</option><option value="today">Due today</option><option value="week">Next 7 days</option>
        </select>
        <button type="button" class="btn btn-primary btn-sm text-nowrap" id="add"><i class="fas fa-plus"></i> New Task</button>
      </div></div>
    <div class="table-responsive"><table id="tbl" class="table table-hover table-bordered w-100">
      <thead><tr><th>#</th><th>Task</th><th>Priority</th><th>Status</th><th>Assigned To</th><th>Start</th><th>Due</th><th>Follow-ups</th><th>Action</th></tr></thead>
    </table></div>
  </div></div>
  <footer class="text-center text-muted pt-4">&copy; <?= date('Y') ?> Bushra Farming and Livestock. All rights reserved.</footer>
</main>

<div class="modal fade" id="modal" tabindex="-1"><div class="modal-dialog modal-lg">
  <form class="modal-content" id="form" autocomplete="off">
    <div class="modal-header"><h5 class="modal-title" id="mtitle"></h5><button type="button" class="close" data-dismiss="modal">&times;</button></div>
    <div class="modal-body"><div class="form-row">
      <input type="hidden" name="taskid" id="taskid">
      <div class="form-group col-12"><label for="title">Title *</label><input class="form-control" id="title" name="title" maxlength="150" required></div>
      <div class="form-group col-12"><label for="description">Description</label><textarea class="form-control" id="description" name="description" rows="3" maxlength="5000"></textarea></div>
      <?php foreach (['priority' => BF_PRIORITIES, 'status' => BF_STATUSES] as $name => $options): ?>
        <div class="form-group col-md-6"><label for="<?= $name ?>"><?= ucfirst($name) ?></label><select class="form-control" id="<?= $name ?>" name="<?= $name ?>">
          <?php foreach ($options as $o): ?><option value="<?= $o ?>"><?= $o ?></option><?php endforeach; ?></select></div>
      <?php endforeach; ?>
      <div class="form-group col-md-6"><label for="startdate">Start date</label><input type="date" class="form-control" id="startdate" name="startdate"></div>
      <div class="form-group col-md-6"><label for="duedate">Due date</label><input type="date" class="form-control" id="duedate" name="duedate"></div>
      <div class="form-group col-12"><label for="assigneduserid">Assigned to</label><select class="form-control" id="assigneduserid" name="assigneduserid"><option value="">Not assigned</option>
        <?php foreach ($users as $u): ?><option value="<?= (int)$u['userid'] ?>"><?= dt_e($u['name']) ?><?= $u['status'] !== 'ON' ? ' (deactivated)' : '' ?></option><?php endforeach; ?></select></div>
    </div></div>
    <div class="modal-footer"><button class="btn btn-success btn-sm" id="save">Save task</button><button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button></div>
  </form>
</div></div>

<div class="modal fade" id="vmodal" tabindex="-1"><div class="modal-dialog modal-lg">
  <form class="modal-content" id="vform">
    <div class="modal-header"><h5 class="modal-title" id="vtitle"></h5><button type="button" class="close" data-dismiss="modal">&times;</button></div>
    <div class="modal-body">
      <p class="small text-muted" id="vmeta"></p><p class="pre" id="vdesc"></p>
      <input type="hidden" name="taskid" id="vid">
      <div class="form-group"><label for="comment">Follow-up note</label><textarea class="form-control" id="comment" name="comment" rows="2" maxlength="1000"></textarea></div>
      <div class="form-group"><label for="newstatus">Change status</label><select class="form-control" id="newstatus" name="newstatus"><option value="">Keep current status</option>
        <?php foreach (BF_STATUSES as $s): ?><option value="<?= $s ?>"><?= $s ?></option><?php endforeach; ?></select></div>
      <h2 class="mb-2">History</h2><ul class="list-group list-group-flush" id="history"></ul>
    </div>
    <div class="modal-footer"><button class="btn btn-success btn-sm" id="vsave">Save follow-up</button><button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button></div>
  </form>
</div></div>

<?php foreach (['https://code.jquery.com/jquery-3.5.1.min.js', 'https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js',
    'https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js', 'https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap4.min.js',
    'https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js', 'https://cdn.datatables.net/buttons/2.4.2/js/buttons.bootstrap4.min.js',
    'https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js', 'https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js',
    'https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js', 'https://cdn.datatables.net/buttons/2.4.2/js/buttons.html5.min.js',
    'https://cdn.datatables.net/buttons/2.4.2/js/buttons.print.min.js', 'https://cdnjs.cloudflare.com/ajax/libs/toastr.js/2.1.4/toastr.min.js'] as $src): ?>
<script nonce="<?= $n ?>" src="<?= $src ?>"></script>
<?php endforeach; ?>
<script nonce="<?= $n ?>">
$(function () {
  var CSRF = <?= json_encode($csrf, JSON_HEX_TAG) ?>, ME = <?= $me ?>;
  var TODAY = '<?= date('Y-m-d') ?>', WEEK = '<?= date('Y-m-d', strtotime('+7 days')) ?>';
  var TONE = { 'Pending': 'warning', 'In Progress': 'info', 'Completed': 'success', 'Cancelled': 'secondary',
    'Low': 'secondary', 'Medium': 'info', 'High': 'warning', 'Urgent': 'danger' };
  function esc(s) { return $('<div>').text(s == null ? '' : s).html(); }
  function badge(v) { return '<span class="badge badge-' + (TONE[v] || 'secondary') + '">' + esc(v) + '</span>'; }
  function late(r) { return (r.status === 'Pending' || r.status === 'In Progress') && !!r.duedate && r.duedate < TODAY; }

  $.fn.dataTable.ext.search.push(function (s, cells, i, r) {
    var f = $('#filter').val();
    if (!f) return true;
    if (f === 'mine') return Number(r.assigneduserid) === ME;
    if (f === 'overdue') return late(r);
    if (f === 'today') return r.duedate === TODAY;
    if (f === 'week') return !!r.duedate && r.duedate >= TODAY && r.duedate <= WEEK;
    return r.status === f;
  });

  var table = $('#tbl').DataTable({
    ajax: { url: 'tasks.php', type: 'POST', data: { action: 'list', csrf_token: CSRF },
      error: function (x) { if (x.status === 401) location.href = 'login.php'; else toastr.error('Could not load the list.'); } },
    order: [],
    dom: "<'d-flex flex-wrap justify-content-between mb-2'lBf>rtip",
    buttons: ['copyHtml5', 'csvHtml5', 'excelHtml5', 'pdfHtml5', 'print'].map(function (b) {
      return { extend: b, className: 'btn-sm', orientation: 'landscape', exportOptions: { columns: [0, 1, 2, 3, 4, 5, 6, 7] } };
    }),
    language: { emptyTable: 'No tasks yet. Use New Task to add one.' },
    columns: [
      { data: 'taskid' }, { data: 'title', render: esc }, { data: 'priority', render: badge }, { data: 'status', render: badge },
      { data: 'assignee', defaultContent: 'Not assigned', render: $.fn.dataTable.render.text() },
      { data: 'startdate', defaultContent: '', render: $.fn.dataTable.render.text() },
      { data: 'duedate', render: function (d, t, r) { return esc(d) + (t === 'display' && late(r) ? ' <span class="badge badge-danger">Overdue</span>' : ''); } },
      { data: 'notes' },
      { data: null, orderable: false, className: 'text-nowrap', render: function () {
        return '<button class="btn btn-info btn-sm view" aria-label="Follow up" title="Follow up"><i class="fas fa-comments"></i></button> '
          + '<button class="btn btn-primary btn-sm edit" aria-label="Edit"><i class="fas fa-edit"></i></button> '
          + '<button class="btn btn-danger btn-sm del" aria-label="Delete"><i class="fas fa-trash"></i></button>'; } }
    ]
  });
  table.on('xhr', function (e, s, json) {
    var rows = (json && json.data) || [];
    $('[data-count]').each(function () {
      var k = $(this).data('count');
      $(this).text(rows.filter(function (r) { return k === 'overdue' ? late(r) : r.status === k; }).length);
    });
  });
  $('#filter').on('change', function () { table.draw(); });
  $('[data-filter]').on('click', function () { $('#filter').val($(this).data('filter')); table.draw(); });

  function send(data, done) {
    data.append('csrf_token', CSRF);
    return $.ajax({ url: 'tasks.php', type: 'POST', data: data, processData: false, contentType: false, dataType: 'json' })
      .done(function (r) {
        if (!r.success) { toastr.error(r.message); return; }
        toastr.success(r.message);
        $('.modal').modal('hide');
        table.ajax.reload(null, false);
      })
      .fail(function (x) { if (x.status === 401) location.href = 'login.php'; else toastr.error((x.responseJSON && x.responseJSON.message) || 'Request failed.'); });
  }
  function rowOf(el) { return table.row($(el).closest('tr')).data(); }

  function openModal(row) {
    $('#form')[0].reset();
    $('#taskid').val(row ? row.taskid : 0);
    $('#form .form-control').each(function () { this.value = row && row[this.name] != null ? row[this.name] : ''; });
    if (!row) { $('#priority').val('Medium'); $('#status').val('Pending'); }
    $('#mtitle').text(row ? 'Edit Task' : 'Add Task');
    $('#modal').modal('show');
  }
  $('#add').on('click', function () { openModal(null); });
  $('#tbl').on('click', '.edit', function () { openModal(rowOf(this)); });

  $('#tbl').on('click', '.view', function () {
    var r = rowOf(this);
    $('#vform')[0].reset();
    $('#vid').val(r.taskid);
    $('#vtitle').text('TASK-' + r.taskid + ': ' + r.title);
    $('#vmeta').text('Status: ' + r.status + '. Assigned to: ' + (r.assignee || 'nobody') + '. Created by: ' + (r.creator || 'unknown')
      + (r.completeddate ? '. Completed: ' + r.completeddate : '') + '.');
    $('#vdesc').text(r.description || '');
    $('#history').html('<li class="list-group-item px-0">Loading...</li>');
    $('#vmodal').modal('show');
    $.post('tasks.php', { action: 'history', taskid: r.taskid, csrf_token: CSRF }, function (res) {
      if ($('#vid').val() !== String(r.taskid)) return;
      $('#history').html((res.data || []).map(function (h) {
        return '<li class="list-group-item px-0"><strong>' + esc(h.username) + '</strong> <small class="text-muted">' + esc(h.createdat) + '</small>'
          + (h.newstatus ? '<div>' + badge(h.oldstatus) + ' to ' + badge(h.newstatus) + '</div>' : '')
          + (h.comment ? '<div class="pre">' + esc(h.comment) + '</div>' : '') + '</li>';
      }).join('') || '<li class="list-group-item px-0 text-muted">No follow-ups yet.</li>');
    }).fail(function () { $('#history').html('<li class="list-group-item px-0 text-danger">History could not be loaded.</li>'); });
  });

  $('#tbl').on('click', '.del', function () {
    var r = rowOf(this);
    if (!confirm('Delete TASK-' + r.taskid + ' and its follow-ups? This cannot be undone.')) return;
    var data = new FormData();
    data.append('action', 'delete');
    data.append('taskid', r.taskid);
    send(data);
  });

  [['#form', 'save', '#save'], ['#vform', 'comment', '#vsave']].forEach(function (f) {
    $(f[0]).on('submit', function (e) {
      e.preventDefault();
      var data = new FormData(this);
      data.append('action', f[1]);
      $(f[2]).prop('disabled', true);
      send(data).always(function () { $(f[2]).prop('disabled', false); });
    });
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