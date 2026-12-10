<?php
declare(strict_types=1);
/**
 * pages/investments.php: Accounting > Investments (permission 7-11). Tabs: Investments, Drawings.
 * Investment journal (sourcetype 'investment'): Debit investments account, Credit paid-from account, both skipbalance = 0.
 * Drawing journal (sourcetype 'investmentdrawing'): Debit cash/bank account, Credit the investment's investments account, both skipbalance = 0.
 */

if (!defined('DT_ALLOW_CDN')) { define('DT_ALLOW_CDN', true); }
require_once __DIR__ . '/../db.php';

const BF_MIMES    = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
const BF_DIR      = 'uploads/investments/';
const BF_MAX_SIZE = 5242880; // 5 MB
const BF_TERMS    = ['Monthly', 'Yearly'];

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

function bf_log(string $action, string $text): void
{
    $user = (int)($_SESSION['userid'] ?? $_SESSION['user_id'] ?? 0);
    bf_q('INSERT INTO activitylogs (userid, action, description, activitydate) VALUES (:u, :a, :d, NOW())',
        ['u' => $user ?: null, 'a' => $action, 'd' => mb_substr($text, 0, 255)]);
}

function bf_unlink(?string $path): void
{
    if ($path && str_starts_with($path, BF_DIR)) {
        $full = __DIR__ . '/../' . BF_DIR . basename($path);
        if (is_file($full)) { @unlink($full); }
    }
}

/** Save one posted document; null when none was chosen. */
function bf_upload(string $field): ?string
{
    $f = $_FILES[$field] ?? null;
    if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) { return null; }
    if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > BF_MAX_SIZE) { throw new BfFail('File upload failed. Maximum size is 5 MB.'); }
    $ext = BF_MIMES[(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name'])] ?? null;
    if ($ext === null) { throw new BfFail('Only PDF, JPG, PNG or WEBP files are allowed.'); }
    $dir = __DIR__ . '/../' . BF_DIR;
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) { throw new BfFail('Upload folder cannot be created.'); }
    // Agreements are private: block direct URL access.
    if (!is_file($dir . '.htaccess')) { file_put_contents($dir . '.htaccess', "Require all denied\n"); }
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $dir . $name)) { throw new BfFail('File could not be saved.'); }
    return BF_DIR . $name;
}

function bf_cents(string|int|float|null $v): int
{
    return (int)round((float)$v * 100);
}

/** Account balance in cents, same formula as chartofaccounts.php. */
function bf_balance(int $id): int
{
    $total = (float)bf_q('SELECT COALESCE(SUM(debit - credit), 0) FROM journallines WHERE accountid = :a AND skipbalance = 0', ['a' => $id])->fetchColumn();
    foreach ([['receipts', 'accountid', 1], ['payments', 'accountid', -1], ['accounttransfers', 'toaccountid', 1],
        ['accounttransfers', 'fromaccountid', -1], ['expenses', 'paidfromaccountid', -1], ['salerefunds', 'accountid', -1]] as [$t, $c, $sign]) {
        try {
            $total += $sign * (float)bf_q("SELECT COALESCE(SUM(amount), 0) FROM $t WHERE $c = :a", ['a' => $id])->fetchColumn();
        } catch (PDOException $e) {
            if (!in_array($e->getCode(), ['42S02', '42S22'], true)) { throw $e; }
        }
    }
    return (int)round($total * 100);
}

/** Selectable accounts: Assets, ON, no sub-accounts. 'to' = investment accounts, 'from' = cash and bank. */
function bf_accounts(): array
{
    $rows = bf_q("SELECT a.accountid, a.code, a.accountname, a.accountrole FROM accounts a
        WHERE a.accounttype = 'Assets' AND a.status = 'ON'
          AND NOT EXISTS (SELECT 1 FROM accounts c WHERE c.parentaccountid = a.accountid) ORDER BY a.code")->fetchAll(PDO::FETCH_ASSOC);
    $out = ['from' => [], 'to' => []];
    foreach ($rows as $r) {
        $id    = (int)$r['accountid'];
        $label = $r['code'] . ' ' . $r['accountname'];
        if (stripos($r['accountname'], 'invest') !== false) {
            $out['to'][$id] = $label;
        } elseif (!$r['accountrole'] && !preg_match('/receivable|inventory/i', $r['accountname'])) {
            $out['from'][$id] = $label;
        }
    }
    return $out;
}

/** Send one stored document inline (the path comes from the database, never from the request). */
function bf_view(string|false|null $path): never
{
    $path = (string)$path;
    $full = __DIR__ . '/../' . BF_DIR . basename($path);
    if ($path === '' || !is_file($full)) { http_response_code(404); exit('File not found.'); }
    header('Content-Type: ' . (new finfo(FILEINFO_MIME_TYPE))->file($full));
    header('Content-Disposition: inline; filename="' . basename($full) . '"');
    header_remove('Content-Security-Policy');
    header('X-Content-Type-Options: nosniff');
    readfile($full);
    exit;
}

/* ---------- Investments ---------- */

function bf_row(int $id): array
{
    $row = bf_q('SELECT * FROM investments WHERE investmentid = :id FOR UPDATE', ['id' => $id])->fetch(PDO::FETCH_ASSOC);
    if (!$row) { throw new BfFail('Investment not found.'); }
    return $row;
}

function bf_unpost(int $id): void
{
    bf_q("DELETE l FROM journallines l JOIN journalentries e ON e.journalentryid = l.journalentryid
        WHERE e.sourcetype = 'investment' AND e.sourceid = :id", ['id' => $id]);
    bf_q("DELETE FROM journalentries WHERE sourcetype = 'investment' AND sourceid = :id", ['id' => $id]);
}

function bf_save(): array
{
    $id     = max(0, (int)($_POST['investmentid'] ?? 0));
    $amount = trim((string)($_POST['amount'] ?? ''));
    $date   = trim((string)($_POST['investmentdate'] ?? ''));
    $note   = trim((string)($_POST['note'] ?? ''));
    $d = ['investeeid' => (int)($_POST['investeeid'] ?? 0), 'investmentterm' => (string)($_POST['investmentterm'] ?? ''),
        'accountid' => (int)($_POST['accountid'] ?? 0),
        'debitaccountid' => (int)($_POST['debitaccountid'] ?? 0), 'amount' => $amount, 'investmentdate' => $date, 'note' => $note ?: null];

    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/D', $amount) || (float)$amount <= 0) { throw new BfFail('Enter an amount above 0 with up to 2 decimals.'); }
    $parsed = DateTime::createFromFormat('Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) { throw new BfFail('A valid date is required.'); }
    if (mb_strlen($note) > 255) { throw new BfFail('The note is too long.'); }
    if (!in_array($d['investmentterm'], BF_TERMS, true)) { throw new BfFail('Select the investment term: Monthly or Yearly.'); }
    $years  = trim((string)($_POST['durationyears'] ?? ''));
    $months = trim((string)($_POST['durationmonths'] ?? ''));
    if (!preg_match('/^\d{0,2}$/D', $years) || !preg_match('/^\d{0,2}$/D', $months) || (int)$months > 11) {
        throw new BfFail('Enter years from 0 to 99 and months from 0 to 11.');
    }
    $d['durationmonths'] = (int)$years * 12 + (int)$months;
    if ($d['durationmonths'] === 0) { throw new BfFail('Enter the duration in years, months or both.'); }

    $new = bf_upload('documentfile');
    $old = null;
    try {
        dt_transaction(static function () use ($id, $d, $new, &$old): void {
            $row  = $id ? bf_row($id) : [];
            $name = bf_q('SELECT name FROM investees WHERE investeeid = :id', ['id' => $d['investeeid']])->fetchColumn();
            if ($name === false) { throw new BfFail('Select an investee.'); }
            $accounts = bf_accounts();
            if (!isset($accounts['from'][$d['accountid']])) { throw new BfFail('Select the cash or bank account the money left from.'); }
            if (!isset($accounts['to'][$d['debitaccountid']])) { throw new BfFail('Select an investments account (Assets).'); }

            if ($id) {
                // An investment that already has drawings keeps them consistent.
                $w = bf_q('SELECT COUNT(*) AS n, COALESCE(SUM(amount), 0) AS s, MIN(drawingdate) AS first FROM investmentdrawings WHERE investmentid = :i',
                    ['i' => $id])->fetch(PDO::FETCH_ASSOC);
                if ((int)$w['n'] > 0) {
                    if ((int)$row['debitaccountid'] !== $d['debitaccountid']) { throw new BfFail('The invested-in account cannot change after drawings were made.'); }
                    if (bf_cents($d['amount']) < bf_cents($w['s'])) { throw new BfFail('The amount cannot be below the drawings already made ($' . number_format((float)$w['s'], 2) . ').'); }
                    if ($d['investmentdate'] > $w['first']) { throw new BfFail('The date cannot be after the first drawing (' . $w['first'] . ').'); }
                }
            }

            bf_q('SELECT accountid FROM accounts WHERE accountid IN (:a, :b) ORDER BY accountid FOR UPDATE',
                ['a' => $d['accountid'], 'b' => $d['debitaccountid']])->fetchAll();

            $keep = empty($_POST['remove_documentfile']) ? ($row['documentfile'] ?? null) : null;
            $d['documentfile'] = $new ?? $keep;
            if (($row['documentfile'] ?? null) !== $d['documentfile']) { $old = $row['documentfile'] ?? null; }

            $cols = array_keys($d);
            if ($id) {
                $set = implode(', ', array_map(static fn ($c) => "$c = :$c", $cols));
                bf_q("UPDATE investments SET $set WHERE investmentid = :id", $d + ['id' => $id]);
                bf_unpost($id);
            } else {
                bf_q('INSERT INTO investments (' . implode(', ', $cols) . ') VALUES (:' . implode(', :', $cols) . ')', $d);
            }
            $investment = $id ?: (int)dt_pdo()->lastInsertId();

            bf_q("INSERT INTO journalentries (entrydate, sourcetype, sourceid, description, totalamount) VALUES (:d, 'investment', :s, :x, :a)",
                ['d' => $d['investmentdate'], 's' => $investment, 'x' => mb_substr("Investment #$investment in $name", 0, 255), 'a' => $d['amount']]);
            $entry = (int)dt_pdo()->lastInsertId();
            foreach ([[$d['debitaccountid'], $d['amount'], '0'], [$d['accountid'], '0', $d['amount']]] as [$account, $debit, $credit]) {
                bf_q('INSERT INTO journallines (journalentryid, accountid, debit, credit, skipbalance) VALUES (:j, :a, :dr, :cr, 0)',
                    ['j' => $entry, 'a' => $account, 'dr' => $debit, 'cr' => $credit]);
            }

            // Only a change that takes more money out of an account is checked.
            $takesMore = !$row || (int)$row['accountid'] !== $d['accountid'] || (float)$d['amount'] > (float)$row['amount'];
            if ($takesMore && bf_balance($d['accountid']) < 0) { throw new BfFail('Not enough money in the paid-from account.'); }

            bf_log($id ? 'Update' : 'Add', 'Investment ' . ($id ? 'updated' : 'added') . ": #$investment in $name");
        });
    } catch (Throwable $e) {
        bf_unlink($new);
        throw $e;
    }
    bf_unlink($old); // only after commit

    return ['success' => true, 'message' => $id ? 'Investment updated.' : 'Investment added.'];
}

function bf_delete(): array
{
    $id   = max(0, (int)($_POST['investmentid'] ?? 0));
    $file = null;
    dt_transaction(static function () use ($id, &$file): void {
        $row   = bf_row($id);
        $draws = (int)bf_q('SELECT COUNT(*) FROM investmentdrawings WHERE investmentid = :id', ['id' => $id])->fetchColumn();
        if ($draws) { throw new BfFail("Cannot delete investment #$id: it has $draws drawing(s). Delete them first."); }
        bf_unpost($id);
        bf_q('DELETE FROM investments WHERE investmentid = :id', ['id' => $id]);
        bf_log('Delete', "Investment deleted: #$id");
        $file = $row['documentfile'];
    });
    bf_unlink($file);

    return ['success' => true, 'message' => 'Investment deleted.'];
}

/* ---------- Drawings ---------- */

/** Total drawn from an investment in cents, ignoring one drawing (the one being edited). */
function bf_drawn(int $investment, int $except = 0): int
{
    return bf_cents(bf_q('SELECT COALESCE(SUM(amount), 0) FROM investmentdrawings WHERE investmentid = :i AND drawingid <> :d',
        ['i' => $investment, 'd' => $except])->fetchColumn());
}

function bf_drawing_row(int $id): array
{
    $row = bf_q('SELECT * FROM investmentdrawings WHERE drawingid = :id FOR UPDATE', ['id' => $id])->fetch(PDO::FETCH_ASSOC);
    if (!$row) { throw new BfFail('Drawing not found.'); }
    return $row;
}

function bf_drawing_unpost(int $id): void
{
    bf_q("DELETE l FROM journallines l JOIN journalentries e ON e.journalentryid = l.journalentryid
        WHERE e.sourcetype = 'investmentdrawing' AND e.sourceid = :id", ['id' => $id]);
    bf_q("DELETE FROM journalentries WHERE sourcetype = 'investmentdrawing' AND sourceid = :id", ['id' => $id]);
}

function bf_drawing_save(): array
{
    $id     = max(0, (int)($_POST['drawingid'] ?? 0));
    $amount = trim((string)($_POST['amount'] ?? ''));
    $date   = trim((string)($_POST['drawingdate'] ?? ''));
    $note   = trim((string)($_POST['note'] ?? ''));
    $d = ['investmentid' => (int)($_POST['investmentid'] ?? 0), 'accountid' => (int)($_POST['accountid'] ?? 0),
        'amount' => $amount, 'drawingdate' => $date, 'note' => $note ?: null];

    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/D', $amount) || (float)$amount <= 0) { throw new BfFail('Enter an amount above 0 with up to 2 decimals.'); }
    $parsed = DateTime::createFromFormat('Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) { throw new BfFail('A valid date is required.'); }
    if (mb_strlen($note) > 255) { throw new BfFail('The note is too long.'); }

    $new = bf_upload('documentfile');
    $old = null;
    try {
        dt_transaction(static function () use ($id, $d, $new, &$old): void {
            $row = $id ? bf_drawing_row($id) : [];
            if ($id && (int)$row['investmentid'] !== $d['investmentid']) { throw new BfFail('The investment of a drawing cannot change.'); }
            $inv  = bf_row($d['investmentid']); // locks the investment so two drawings cannot overdraw it together
            $name = bf_q('SELECT name FROM investees WHERE investeeid = :id', ['id' => $inv['investeeid']])->fetchColumn();

            $accounts = bf_accounts();
            if (!isset($accounts['from'][$d['accountid']])) { throw new BfFail('Select the cash or bank account the money goes into.'); }
            if ($d['drawingdate'] < $inv['investmentdate']) { throw new BfFail('The drawing date cannot be before the investment date (' . $inv['investmentdate'] . ').'); }
            $left = bf_cents($inv['amount']) - bf_drawn($d['investmentid'], $id);
            if (bf_cents($d['amount']) > $left) { throw new BfFail('The drawing is more than the remaining invested balance ($' . number_format($left / 100, 2) . ').'); }

            $d['creditaccountid'] = (int)$inv['debitaccountid'];
            bf_q('SELECT accountid FROM accounts WHERE accountid IN (:a, :b) ORDER BY accountid FOR UPDATE',
                ['a' => $d['accountid'], 'b' => $d['creditaccountid']])->fetchAll();

            $keep = empty($_POST['remove_documentfile']) ? ($row['documentfile'] ?? null) : null;
            $d['documentfile'] = $new ?? $keep;
            if (($row['documentfile'] ?? null) !== $d['documentfile']) { $old = $row['documentfile'] ?? null; }

            $cols = array_keys($d);
            if ($id) {
                $set = implode(', ', array_map(static fn ($c) => "$c = :$c", $cols));
                bf_q("UPDATE investmentdrawings SET $set WHERE drawingid = :id", $d + ['id' => $id]);
                bf_drawing_unpost($id);
            } else {
                bf_q('INSERT INTO investmentdrawings (' . implode(', ', $cols) . ') VALUES (:' . implode(', :', $cols) . ')', $d);
            }
            $drawing = $id ?: (int)dt_pdo()->lastInsertId();

            bf_q("INSERT INTO journalentries (entrydate, sourcetype, sourceid, description, totalamount) VALUES (:d, 'investmentdrawing', :s, :x, :a)",
                ['d' => $d['drawingdate'], 's' => $drawing,
                    'x' => mb_substr("Drawing #$drawing from investment #{$d['investmentid']} in $name", 0, 255), 'a' => $d['amount']]);
            $entry = (int)dt_pdo()->lastInsertId();
            foreach ([[$d['accountid'], $d['amount'], '0'], [$d['creditaccountid'], '0', $d['amount']]] as [$account, $debit, $credit]) {
                bf_q('INSERT INTO journallines (journalentryid, accountid, debit, credit, skipbalance) VALUES (:j, :a, :dr, :cr, 0)',
                    ['j' => $entry, 'a' => $account, 'dr' => $debit, 'cr' => $credit]);
            }

            // Editing can take money back out of the account the drawing first went into.
            if ($row && ((int)$row['accountid'] !== $d['accountid'] || (float)$d['amount'] < (float)$row['amount'])
                && bf_balance((int)$row['accountid']) < 0) {
                throw new BfFail('Not enough money in the account the drawing first went into.');
            }

            bf_log($id ? 'Update' : 'Add', 'Drawing ' . ($id ? 'updated' : 'added') . ": #$drawing from investment #{$d['investmentid']} in $name");
        });
    } catch (Throwable $e) {
        bf_unlink($new);
        throw $e;
    }
    bf_unlink($old); // only after commit

    return ['success' => true, 'message' => $id ? 'Drawing updated.' : 'Drawing added.'];
}

function bf_drawing_delete(): array
{
    $id   = max(0, (int)($_POST['drawingid'] ?? 0));
    $file = null;
    dt_transaction(static function () use ($id, &$file): void {
        $row = bf_drawing_row($id);
        bf_row((int)$row['investmentid']); // same lock order as saving
        bf_drawing_unpost($id);
        bf_q('DELETE FROM investmentdrawings WHERE drawingid = :id', ['id' => $id]);
        if (bf_balance((int)$row['accountid']) < 0) { throw new BfFail('Not enough money in the account to undo this drawing.'); }
        bf_log('Delete', "Drawing deleted: #$id from investment #{$row['investmentid']}");
        $file = $row['documentfile'];
    });
    bf_unlink($file);

    return ['success' => true, 'message' => 'Drawing deleted.'];
}

dt_security_headers();
dt_require_login();
dt_require_permission(7, 11);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!dt_csrf_valid($_POST['csrf_token'] ?? null)) { bf_json(['success' => false, 'message' => 'Invalid security token. Refresh the page.'], 403); }
    try {
        bf_json(match ((string)($_POST['action'] ?? '')) {
            'list'          => ['success' => true, 'data' => bf_q("SELECT i.*, p.name AS investee,
                    CONCAT(a.code, ' ', a.accountname) AS paidfrom, CONCAT(b.code, ' ', b.accountname) AS investedin,
                    COALESCE((SELECT SUM(w.amount) FROM investmentdrawings w WHERE w.investmentid = i.investmentid), 0) AS drawn
                FROM investments i JOIN investees p ON p.investeeid = i.investeeid
                JOIN accounts a ON a.accountid = i.accountid JOIN accounts b ON b.accountid = i.debitaccountid
                ORDER BY i.investmentid DESC")->fetchAll(PDO::FETCH_ASSOC)],
            'save'          => bf_save(),
            'delete'        => bf_delete(),
            'drawinglist'   => ['success' => true, 'data' => bf_q("SELECT w.*, p.name AS investee,
                    CONCAT(a.code, ' ', a.accountname) AS paidinto, CONCAT(b.code, ' ', b.accountname) AS investedin
                FROM investmentdrawings w JOIN investments i ON i.investmentid = w.investmentid
                JOIN investees p ON p.investeeid = i.investeeid
                JOIN accounts a ON a.accountid = w.accountid JOIN accounts b ON b.accountid = w.creditaccountid
                ORDER BY w.drawingid DESC")->fetchAll(PDO::FETCH_ASSOC)],
            'drawingsave'   => bf_drawing_save(),
            'drawingdelete' => bf_drawing_delete(),
            default         => throw new BfFail('Unknown action.'),
        });
    } catch (BfFail $e) {
        bf_json(['success' => false, 'message' => $e->getMessage()]);
    } catch (Throwable $e) {
        dt_log_error('[investments] ' . $e->getMessage());
        bf_json(['success' => false, 'message' => 'Server error. Please try again.'], 500);
    }
}

/* Protected document viewers: investments.php?doc=1 (agreement) and investments.php?drawdoc=1 (drawing document) */
if (isset($_GET['doc'])) {
    bf_view(bf_q('SELECT documentfile FROM investments WHERE investmentid = :id', ['id' => (int)$_GET['doc']])->fetchColumn());
}
if (isset($_GET['drawdoc'])) {
    bf_view(bf_q('SELECT documentfile FROM investmentdrawings WHERE drawingid = :id', ['id' => (int)$_GET['drawdoc']])->fetchColumn());
}

$csrf      = dt_csrf_token();
$csrfField = dt_csrf_field();
$userName  = trim((string)($_SESSION['name'] ?? '')) ?: (string)($_SESSION['username'] ?? 'User');
$n         = dt_e(dt_nonce());

$logo = '';
foreach (['uploads', 'assets', 'images'] as $folder) {
    $found = glob(__DIR__ . "/../$folder/*logo*.{png,jpg,jpeg,webp,svg}", defined('GLOB_BRACE') ? GLOB_BRACE : 0);
    if ($found) { $logo = "../$folder/" . rawurlencode(basename($found[0])); break; }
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
    $head = '<i class="fas fa-fw fa-' . $icon . '"></i> <span>' . dt_e($label) . '</span>';
    if (is_string($target)) {
        if (dt_has_permission($menu, 1)) { echo '<a href="' . $target . '">' . $head . '</a>'; }
        continue;
    }
    $links = '';
    foreach ($target as $sub => [$page, $text]) {
        if (dt_has_permission($menu, $sub)) {
            $links .= '<a href="' . $page . '.php"' . ($page === 'investments' ? ' class="active"' : '') . '>' . dt_e($text) . '</a>';
        }
    }
    if ($links !== '') {
        echo '<button type="button" data-toggle="collapse" data-target="#m' . $menu . '">' . $head . ' <i class="fas fa-angle-down ml-auto"></i></button>'
            . '<div class="collapse sub' . ($menu === 7 ? ' show' : '') . '" id="m' . $menu . '" data-parent="#side">' . $links . '</div>';
    }
}
$sidebar = ob_get_clean();
session_write_close();

$accounts  = bf_accounts();
$investees = bf_q('SELECT investeeid, name FROM investees ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
$from      = [];
foreach ($accounts['from'] as $id => $label) { $from[$id] = $label . ' ($' . number_format(bf_balance($id) / 100, 2) . ')'; }

/* Investments a drawing can be taken from, with what is left in each. */
$drawable = [];
foreach (bf_q("SELECT i.investmentid, i.investmentdate, p.name,
        i.amount - COALESCE((SELECT SUM(w.amount) FROM investmentdrawings w WHERE w.investmentid = i.investmentid), 0) AS remaining
    FROM investments i JOIN investees p ON p.investeeid = i.investeeid ORDER BY i.investmentid DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $drawable[(int)$r['investmentid']] = '#' . $r['investmentid'] . ' ' . $r['name'] . ' (' . $r['investmentdate'] . ') - remaining $' . number_format((float)$r['remaining'], 2);
}

function bf_select(string $name, string $label, array $options, string $prefix = ''): void
{
    $id = $prefix . $name;
    echo '<div class="form-group col-md-6"><label for="' . $id . '">' . $label . '</label><select class="form-control" id="' . $id . '" name="' . $name . '" required><option value="">Select</option>';
    foreach ($options as $value => $text) { echo '<option value="' . (int)$value . '">' . dt_e($text) . '</option>'; }
    echo '</select></div>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Investments | Bushra Farming and Livestock</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&amp;display=swap">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap4.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/2.1.4/toastr.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.bootstrap4.min.css">
<style nonce="<?= $n ?>">
:root{--p:#9d1d22;--a:#0f7a37;--line:#e9ecef;--bg:#f6f4f4}
body{font-family:Poppins,system-ui,sans-serif;font-size:14px;background:var(--bg);color:#4a4f57}
.top{position:fixed;inset:0 0 auto;height:70px;background:#fff;display:flex;align-items:center;z-index:100;box-shadow:0 1px 4px rgba(0,0,0,.12)}
.brand{width:240px;text-align:center;font-weight:600;color:var(--p)}.brand img{height:46px;max-width:100%}
#toggle{border:0;background:none;color:var(--p);font-size:20px;padding:0 20px}
#side{position:fixed;top:70px;bottom:0;left:0;width:240px;overflow-y:auto;background:#fff;border-right:1px solid var(--line);z-index:90}
#side a,#side button{display:flex;align-items:center;gap:12px;width:100%;padding:12px 20px;border:0;background:none;color:#4a4f57;text-align:left;text-decoration:none}
#side i{color:var(--p)}#side a:hover,#side button:hover,#side a.active{color:var(--p);background:var(--bg)}#side a.active{font-weight:600}
#side .sub{background:var(--bg)}#side .sub a{padding-left:52px}
main{margin-left:240px;padding:92px 20px 20px}
body.closed #side{display:none}body.closed main{margin-left:0}
@media(max-width:768px){#side{display:none}main{margin-left:0;padding-left:12px;padding-right:12px}.brand{width:130px}body.closed #side{display:block}}
.card,.btn,.form-control,.modal-content,.modal-header,.page-link{border-radius:0}.card{border:0}
.btn-primary,.page-item.active .page-link,.nav-pills .nav-link.active{background:var(--p);border-color:var(--p);border-radius:0}
.nav-link,.page-link,h2{color:var(--p)}h2{font-size:17px;font-weight:600;margin:0}
.btn-success{background:var(--a);border-color:var(--a)}
.dt-buttons .btn{background:#545b64;border-color:#545b64;color:#fff;border-radius:0}.dt-buttons .btn:hover{background:#3f454c}
.modal-header{background:var(--p);color:#fff}.modal-header .close{color:#fff}
</style>
</head>
<body>
<header class="top">
  <a class="brand" href="dashboard.php"><?php if ($logo): ?><img src="<?= dt_e($logo) ?>" alt="Bushra Farming and Livestock"><?php else: ?>Bushra Farming<br>&amp; Livestock<?php endif; ?></a>
  <button type="button" id="toggle" aria-label="Toggle menu"><i class="fas fa-bars"></i></button>
  <div class="dropdown ml-auto mr-3">
    <button type="button" class="btn dropdown-toggle" data-toggle="dropdown"><?= dt_e($userName) ?></button>
    <div class="dropdown-menu dropdown-menu-right">
      <?php foreach (array_keys(array_filter($can)) as $page): ?><a class="dropdown-item" href="<?= $page ?>.php"><?= ucfirst($page) ?></a><?php endforeach; ?>
      <form id="logout" method="post" action="../index.php"><?= $csrfField ?><input type="hidden" name="action" value="logout"><button class="dropdown-item">Logout</button></form>
    </div>
  </div>
</header>
<nav id="side"><?= $sidebar ?></nav>

<main>
  <h1 class="h4">Investments</h1>
  <p class="text-muted">Record the money we invest in investees and the money drawn back.</p>
  <ul class="nav nav-pills mb-3">
    <li class="nav-item"><a class="nav-link py-1 active" data-toggle="pill" data-tab="t-investments" href="#pane-inv">Investments</a></li>
    <li class="nav-item"><a class="nav-link py-1" data-toggle="pill" data-tab="t-drawings" href="#pane-draw">Drawings</a></li>
  </ul>
  <div class="tab-content">
    <div class="tab-pane fade show active" id="pane-inv"><div class="card shadow-sm"><div class="card-body">
      <div class="d-flex justify-content-between mb-3"><h2>Investment List</h2>
        <button type="button" class="btn btn-primary btn-sm" id="add"><i class="fas fa-plus"></i> New Investment</button></div>
      <div class="table-responsive"><table id="tbl" class="table table-hover table-bordered w-100">
        <thead><tr><th>#</th><th>Date</th><th>Investee</th><th>Investment Term</th><th>Duration</th><th>Paid From</th><th>Invested In</th><th>Amount</th><th>Drawn</th><th>Balance</th><th>Note</th><th>Agreement</th><th>Action</th></tr></thead>
      </table></div>
    </div></div></div>
    <div class="tab-pane fade" id="pane-draw"><div class="card shadow-sm"><div class="card-body">
      <div class="d-flex justify-content-between mb-3"><h2>Drawing List</h2>
        <button type="button" class="btn btn-primary btn-sm" id="adddraw"><i class="fas fa-plus"></i> New Drawing</button></div>
      <div class="table-responsive"><table id="dtbl" class="table table-hover table-bordered w-100">
        <thead><tr><th>#</th><th>Date</th><th>Investment</th><th>Paid Into</th><th>Invested In</th><th>Amount</th><th>Note</th><th>Document</th><th>Action</th></tr></thead>
      </table></div>
    </div></div></div>
  </div>
  <footer class="text-center text-muted pt-4">&copy; <?= date('Y') ?> Bushra Farming and Livestock. All rights reserved.</footer>
</main>

<div class="modal fade" id="modal" tabindex="-1"><div class="modal-dialog modal-lg">
  <form class="modal-content" id="form" autocomplete="off">
    <div class="modal-header"><h5 class="modal-title" id="title"></h5><button type="button" class="close" data-dismiss="modal">&times;</button></div>
    <div class="modal-body"><div class="form-row">
      <input type="hidden" name="investmentid" id="investmentid">
      <?php bf_select('investeeid', 'Investee *', $investees); bf_select('accountid', 'Paid from (Credit) *', $from);
      bf_select('debitaccountid', 'Invested in (Debit) *', $accounts['to']); ?>
      <div class="form-group col-md-6"><label for="investmentterm">Investment Term *</label>
        <select class="form-control" id="investmentterm" name="investmentterm" required>
          <option value="">Select</option>
          <?php foreach (BF_TERMS as $t): ?><option value="<?= $t ?>"><?= $t ?></option><?php endforeach; ?>
        </select></div>
      <div class="form-group col-md-3"><label for="durationyears">Years</label><input type="number" min="0" max="99" step="1" class="form-control" id="durationyears" name="durationyears" placeholder="0"></div>
      <div class="form-group col-md-3"><label for="durationmonths">Months</label><input type="number" min="0" max="11" step="1" class="form-control" id="durationmonths" name="durationmonths" placeholder="0"></div>
      <div class="form-group col-md-6"><label for="amount">Amount *</label><input type="number" step="0.01" min="0.01" class="form-control" id="amount" name="amount" required></div>
      <div class="form-group col-md-6"><label for="investmentdate">Date *</label><input type="date" class="form-control" id="investmentdate" name="investmentdate" required></div>
      <div class="form-group col-md-6"><label for="note">Note</label><input class="form-control" id="note" name="note" maxlength="255"></div>
      <div class="form-group col-12"><label for="documentfile">Notarized agreement (PDF or image, 5 MB)</label>
        <input type="file" class="form-control-file" id="documentfile" name="documentfile" accept=".pdf,.jpg,.jpeg,.png,.webp">
        <label class="small d-none" id="rm"><input type="checkbox" name="remove_documentfile" value="1"> Remove current file</label></div>
    </div></div>
    <div class="modal-footer"><button class="btn btn-success btn-sm" id="save">Save investment</button><button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button></div>
  </form>
</div></div>

<div class="modal fade" id="dmodal" tabindex="-1"><div class="modal-dialog modal-lg">
  <form class="modal-content" id="dform" autocomplete="off">
    <div class="modal-header"><h5 class="modal-title" id="dtitle"></h5><button type="button" class="close" data-dismiss="modal">&times;</button></div>
    <div class="modal-body"><div class="form-row">
      <input type="hidden" name="drawingid" id="drawingid">
      <?php bf_select('investmentid', 'Investment *', $drawable, 'd_'); bf_select('accountid', 'Paid into (Debit) *', $from, 'd_'); ?>
      <div class="form-group col-md-6"><label for="d_amount">Amount *</label><input type="number" step="0.01" min="0.01" class="form-control" id="d_amount" name="amount" required></div>
      <div class="form-group col-md-6"><label for="d_drawingdate">Date *</label><input type="date" class="form-control" id="d_drawingdate" name="drawingdate" required></div>
      <div class="form-group col-md-6"><label for="d_note">Note</label><input class="form-control" id="d_note" name="note" maxlength="255"></div>
      <div class="form-group col-md-6"><label for="d_documentfile">Supporting document (PDF or image, 5 MB)</label>
        <input type="file" class="form-control-file" id="d_documentfile" name="documentfile" accept=".pdf,.jpg,.jpeg,.png,.webp">
        <label class="small d-none" id="d_rm"><input type="checkbox" name="remove_documentfile" value="1"> Remove current file</label></div>
    </div></div>
    <div class="modal-footer"><button class="btn btn-success btn-sm" id="dsave">Save drawing</button><button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button></div>
  </form>
</div></div>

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
  var CSRF = <?= json_encode($csrf, JSON_HEX_TAG) ?>, TODAY = '<?= date('Y-m-d') ?>';
  function esc(s) { return $('<div>').text(s == null ? '' : s).html(); }
  function money(d) { return Number(d || 0).toFixed(2); }
  function duration(m, t) {
    m = Number(m);
    if (t === 'sort' || t === 'type') return m;
    var y = Math.floor(m / 12), r = m % 12, out = [];
    if (y) out.push(y + (y === 1 ? ' Year' : ' Years'));
    if (r) out.push(r + (r === 1 ? ' Month' : ' Months'));
    return out.join(' ');
  }
  function buttonsFor(cols) {
    return [['copyHtml5', 'copy', 'Copy'], ['csvHtml5', 'file-csv', 'CSV'], ['excelHtml5', 'file-excel', 'Excel'], ['pdfHtml5', 'file-pdf', 'PDF'], ['print', 'print', 'Print']].map(function (b) {
      var clean = function (d) { return $('<div>').html(String(d == null ? '' : d).replace(/<br>/g, ', ').replace(/(, )?<a [^>]*>.*?<\/a>/g, '')).text(); };
      return { extend: b[0], text: '<i class="fas fa-' + b[1] + '"></i> ' + b[2], className: 'btn-sm', orientation: 'landscape', pageSize: 'A4',
        exportOptions: { columns: cols, format: { body: clean } } };
    });
  }
  function onAjaxError(x) { if (x.status === 401) location.href = 'login.php'; else toastr.error('Could not load the list.'); }
  function viewLink(param, id, has) { return has ? '<a target="_blank" href="investments.php?' + param + '=' + Number(id) + '">View</a>' : ''; }

  /* ----- Investments ----- */
  var table = $('#tbl').DataTable({
    ajax: { url: 'investments.php', type: 'POST', data: { action: 'list', csrf_token: CSRF }, error: onAjaxError },
    order: [[0, 'desc']],
    dom: "<'d-flex flex-wrap justify-content-between mb-2'lBf>rtip",
    buttons: buttonsFor([0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10]),
    language: { emptyTable: 'No investments yet' },
    columns: [
      { data: 'investmentid' }, { data: 'investmentdate', render: esc }, { data: 'investee', render: esc }, { data: 'investmentterm', render: esc },
      { data: 'durationmonths', render: duration }, { data: 'paidfrom', render: esc }, { data: 'investedin', render: esc },
      { data: 'amount', render: money }, { data: 'drawn', render: money },
      { data: null, render: function (d, t, r) { return ((Math.round(r.amount * 100) - Math.round(r.drawn * 100)) / 100).toFixed(2); } },
      { data: 'note', render: esc },
      { data: 'documentfile', orderable: false, render: function (d, t, r) { return viewLink('doc', r.investmentid, d); } },
      { data: null, orderable: false, render: function () {
        return '<button class="btn btn-success btn-sm draw" aria-label="Draw money back" title="Draw money back"><i class="fas fa-hand-holding-usd"></i></button> '
          + '<button class="btn btn-primary btn-sm edit" aria-label="Edit"><i class="fas fa-edit"></i></button> '
          + '<button class="btn btn-danger btn-sm del" aria-label="Delete"><i class="fas fa-trash"></i></button>'; } }
    ]
  });

  /* ----- Drawings ----- */
  var dtable = $('#dtbl').DataTable({
    ajax: { url: 'investments.php', type: 'POST', data: { action: 'drawinglist', csrf_token: CSRF }, error: onAjaxError },
    order: [[0, 'desc']],
    dom: "<'d-flex flex-wrap justify-content-between mb-2'lBf>rtip",
    buttons: buttonsFor([0, 1, 2, 3, 4, 5, 6]),
    language: { emptyTable: 'No drawings yet' },
    columns: [
      { data: 'drawingid' }, { data: 'drawingdate', render: esc },
      { data: null, render: function (d, t, r) { return esc('#' + r.investmentid + ' ' + r.investee); } },
      { data: 'paidinto', render: esc }, { data: 'investedin', render: esc }, { data: 'amount', render: money }, { data: 'note', render: esc },
      { data: 'documentfile', orderable: false, render: function (d, t, r) { return viewLink('drawdoc', r.drawingid, d); } },
      { data: null, orderable: false, render: function () {
        return '<button class="btn btn-primary btn-sm dedit" aria-label="Edit"><i class="fas fa-edit"></i></button> '
          + '<button class="btn btn-danger btn-sm ddel" aria-label="Delete"><i class="fas fa-trash"></i></button>'; } }
    ]
  });

  /* ----- Tabs (the chosen tab survives the page reload after a save) ----- */
  $('[data-toggle="pill"]').on('shown.bs.tab', function () {
    history.replaceState(null, '', '#' + $(this).data('tab'));
    $.fn.dataTable.tables({ visible: true, api: true }).columns.adjust();
  });
  if (location.hash === '#t-drawings') { $('[data-tab="t-drawings"]').tab('show'); }

  function send(data) {
    data.append('csrf_token', CSRF);
    return $.ajax({ url: 'investments.php', type: 'POST', data: data, processData: false, contentType: false, dataType: 'json' })
      .done(function (r) {
        if (!r.success) { toastr.error(r.message); return; }
        toastr.success(r.message);
        setTimeout(function () { location.reload(); }, 800); // refreshes the balances and remaining amounts too
      })
      .fail(function (x) { if (x.status === 401) location.href = 'login.php'; else toastr.error((x.responseJSON && x.responseJSON.message) || 'Request failed.'); });
  }
  function rowOf(tbl, el) { return tbl.row($(el).closest('tr')).data(); }

  /* ----- Investment form ----- */
  function openModal(row) {
    $('#form')[0].reset();
    $('#investmentid').val(row ? row.investmentid : 0);
    $('#form .form-control').each(function () { this.value = row && row[this.name] != null ? row[this.name] : ''; });
    if (!row) $('#investmentdate').val(TODAY);
    $('#durationyears').val(row ? Math.floor(row.durationmonths / 12) : '');
    $('#durationmonths').val(row ? row.durationmonths % 12 : '');
    $('#rm').toggleClass('d-none', !(row && row.documentfile));
    $('#title').text(row ? 'Edit Investment' : 'Add Investment');
    $('#modal').modal('show');
  }
  $('#add').on('click', function () { openModal(null); });
  $('#tbl').on('click', '.edit', function () { openModal(rowOf(table, this)); });
  $('#tbl').on('click', '.del', function () {
    var row = rowOf(table, this);
    if (!confirm('Delete investment #' + row.investmentid + '? Its journal entry is removed too.')) return;
    var data = new FormData();
    data.append('action', 'delete');
    data.append('investmentid', row.investmentid);
    send(data);
  });
  $('#form').on('submit', function (e) {
    e.preventDefault();
    var data = new FormData(this);
    data.append('action', 'save');
    $('#save').prop('disabled', true);
    send(data).always(function () { $('#save').prop('disabled', false); });
  });

  /* ----- Drawing form ----- */
  function openDraw(row, investmentId) {
    $('#dform')[0].reset();
    $('#drawingid').val(row ? row.drawingid : 0);
    $('#dform .form-control').each(function () { this.value = row && row[this.name] != null ? row[this.name] : ''; });
    if (!row) {
      $('#d_drawingdate').val(TODAY);
      if (investmentId) $('#d_investmentid').val(investmentId);
    }
    $('#d_investmentid').prop('disabled', !!row); // the investment of a drawing cannot change
    $('#d_rm').toggleClass('d-none', !(row && row.documentfile));
    $('#dtitle').text(row ? 'Edit Drawing' : 'Add Drawing');
    $('#dmodal').modal('show');
  }
  $('#adddraw').on('click', function () { openDraw(null, 0); });
  $('#tbl').on('click', '.draw', function () {
    var row = rowOf(table, this);
    $('[data-tab="t-drawings"]').tab('show');
    openDraw(null, row.investmentid);
  });
  $('#dtbl').on('click', '.dedit', function () { openDraw(rowOf(dtable, this), 0); });
  $('#dtbl').on('click', '.ddel', function () {
    var row = rowOf(dtable, this);
    if (!confirm('Delete drawing #' + row.drawingid + '? Its journal entry is removed too.')) return;
    var data = new FormData();
    data.append('action', 'drawingdelete');
    data.append('drawingid', row.drawingid);
    send(data);
  });
  $('#dform').on('submit', function (e) {
    e.preventDefault();
    $('#d_investmentid').prop('disabled', false); // a disabled select would not be sent
    var data = new FormData(this);
    data.append('action', 'drawingsave');
    $('#dsave').prop('disabled', true);
    send(data).always(function () { $('#dsave').prop('disabled', false); });
  });

  $('#toggle').on('click', function () { $('body').toggleClass('closed'); });
  $('#logout').on('submit', function () { return confirm('Are you sure you want to log out?'); });
});
</script>
</body>
</html>