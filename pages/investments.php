<?php
declare(strict_types=1);
/**
 * pages/investments.php: Accounting > Investments (permission 7-11). Tabs: Investments, Drawings, Gains & Losses.
 * Investment journal (sourcetype 'investment'): Debit investments account, Credit paid-from account, both skipbalance = 0.
 * Drawing journal (sourcetype 'investmentdrawing'): Debit cash/bank account, Credit the investment's investments account, both skipbalance = 0.
 * Gain journal (sourcetype 'investmentresult'): Debit the investment's investments account, Credit the Revenue gain account (4200 Investment gain).
 * Loss journal (sourcetype 'investmentresult'): Debit the Expense loss account (5300 Investment loss), Credit the investment's investments account.
 * Remaining invested balance = amount + gains - losses - drawings.
 * Needs the table investmentresults (see investmentresults.sql).
 */

if (!defined('DT_ALLOW_CDN')) { define('DT_ALLOW_CDN', true); }
require_once __DIR__ . '/../db.php';

const BF_MIMES    = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
const BF_DIR      = 'uploads/investments/';
const BF_MAX_SIZE = 5242880; // 5 MB
const BF_TERMS    = ['Monthly', 'Yearly'];
const BF_RESULTS  = ['Gain', 'Loss'];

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

/** Selectable gain accounts (Revenue) and loss accounts (Expense): ON, no sub-accounts. */
function bf_result_accounts(): array
{
    $rows = bf_q("SELECT a.accountid, a.code, a.accountname, a.accounttype FROM accounts a
        WHERE a.accounttype IN ('Revenue', 'Expense') AND a.status = 'ON'
          AND NOT EXISTS (SELECT 1 FROM accounts c WHERE c.parentaccountid = a.accountid) ORDER BY a.code")->fetchAll(PDO::FETCH_ASSOC);
    $out = ['Gain' => [], 'Loss' => []];
    foreach ($rows as $r) {
        $out[$r['accounttype'] === 'Revenue' ? 'Gain' : 'Loss'][(int)$r['accountid']] = $r['code'] . ' ' . $r['accountname'];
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

/** Remove the journal entry of one source record (investment, investmentdrawing or investmentresult). */
function bf_unpost_src(string $type, int $id): void
{
    bf_q('DELETE l FROM journallines l JOIN journalentries e ON e.journalentryid = l.journalentryid
        WHERE e.sourcetype = :t AND e.sourceid = :id', ['t' => $type, 'id' => $id]);
    bf_q('DELETE FROM journalentries WHERE sourcetype = :t AND sourceid = :id', ['t' => $type, 'id' => $id]);
}

/** Write one balanced journal entry; $lines = [[accountid, debit, credit], ...]. */
function bf_post(string $date, string $type, int $source, string $text, string $total, array $lines): void
{
    bf_q('INSERT INTO journalentries (entrydate, sourcetype, sourceid, description, totalamount) VALUES (:d, :t, :s, :x, :a)',
        ['d' => $date, 't' => $type, 's' => $source, 'x' => mb_substr($text, 0, 255), 'a' => $total]);
    $entry = (int)dt_pdo()->lastInsertId();
    foreach ($lines as [$account, $debit, $credit]) {
        bf_q('INSERT INTO journallines (journalentryid, accountid, debit, credit, skipbalance) VALUES (:j, :a, :dr, :cr, 0)',
            ['j' => $entry, 'a' => $account, 'dr' => $debit, 'cr' => $credit]);
    }
}

/** Gains, losses and drawings of an investment in cents, ignoring one drawing and one gain/loss (the ones being edited). */
function bf_totals(int $investment, int $exceptDraw = 0, int $exceptResult = 0): array
{
    $r = bf_q("SELECT
            COALESCE(SUM(CASE WHEN resulttype = 'Gain' THEN amount END), 0) AS g,
            COALESCE(SUM(CASE WHEN resulttype = 'Loss' THEN amount END), 0) AS l
        FROM investmentresults WHERE investmentid = :i AND resultid <> :x", ['i' => $investment, 'x' => $exceptResult])->fetch(PDO::FETCH_ASSOC);
    $drawn = bf_q('SELECT COALESCE(SUM(amount), 0) FROM investmentdrawings WHERE investmentid = :i AND drawingid <> :d',
        ['i' => $investment, 'd' => $exceptDraw])->fetchColumn();
    return ['gain' => bf_cents($r['g']), 'loss' => bf_cents($r['l']), 'drawn' => bf_cents($drawn)];
}

/* ---------- Investments ---------- */

function bf_row(int $id): array
{
    $row = bf_q('SELECT * FROM investments WHERE investmentid = :id FOR UPDATE', ['id' => $id])->fetch(PDO::FETCH_ASSOC);
    if (!$row) { throw new BfFail('Investment not found.'); }
    return $row;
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
                // An investment that already has drawings, gains or losses keeps them consistent.
                $w = bf_q('SELECT COUNT(*) AS n, MIN(drawingdate) AS first FROM investmentdrawings WHERE investmentid = :i', ['i' => $id])->fetch(PDO::FETCH_ASSOC);
                $g = bf_q('SELECT COUNT(*) AS n, MIN(resultdate) AS first FROM investmentresults WHERE investmentid = :i', ['i' => $id])->fetch(PDO::FETCH_ASSOC);
                if ((int)$w['n'] + (int)$g['n'] > 0) {
                    if ((int)$row['debitaccountid'] !== $d['debitaccountid']) { throw new BfFail('The invested-in account cannot change after drawings, gains or losses were recorded.'); }
                    $t = bf_totals($id);
                    if (bf_cents($d['amount']) + $t['gain'] - $t['loss'] < $t['drawn']) {
                        throw new BfFail('The amount is too low: the drawings already made ($' . number_format($t['drawn'] / 100, 2) . ') would be more than the amount plus gains minus losses.');
                    }
                    foreach ([$w['first'], $g['first']] as $first) {
                        if ($first !== null && $d['investmentdate'] > $first) { throw new BfFail('The date cannot be after the first drawing, gain or loss (' . $first . ').'); }
                    }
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
                bf_unpost_src('investment', $id);
            } else {
                bf_q('INSERT INTO investments (' . implode(', ', $cols) . ') VALUES (:' . implode(', :', $cols) . ')', $d);
            }
            $investment = $id ?: (int)dt_pdo()->lastInsertId();

            bf_post($d['investmentdate'], 'investment', $investment, "Investment #$investment in $name", $d['amount'],
                [[$d['debitaccountid'], $d['amount'], '0'], [$d['accountid'], '0', $d['amount']]]);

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
        $res = (int)bf_q('SELECT COUNT(*) FROM investmentresults WHERE investmentid = :id', ['id' => $id])->fetchColumn();
        if ($res) { throw new BfFail("Cannot delete investment #$id: it has $res gain/loss record(s). Delete them first."); }
        bf_unpost_src('investment', $id);
        bf_q('DELETE FROM investments WHERE investmentid = :id', ['id' => $id]);
        bf_log('Delete', "Investment deleted: #$id");
        $file = $row['documentfile'];
    });
    bf_unlink($file);

    return ['success' => true, 'message' => 'Investment deleted.'];
}

/* ---------- Drawings ---------- */

function bf_drawing_row(int $id): array
{
    $row = bf_q('SELECT * FROM investmentdrawings WHERE drawingid = :id FOR UPDATE', ['id' => $id])->fetch(PDO::FETCH_ASSOC);
    if (!$row) { throw new BfFail('Drawing not found.'); }
    return $row;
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
            $t    = bf_totals($d['investmentid'], $id);
            $left = bf_cents($inv['amount']) + $t['gain'] - $t['loss'] - $t['drawn'];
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
                bf_unpost_src('investmentdrawing', $id);
            } else {
                bf_q('INSERT INTO investmentdrawings (' . implode(', ', $cols) . ') VALUES (:' . implode(', :', $cols) . ')', $d);
            }
            $drawing = $id ?: (int)dt_pdo()->lastInsertId();

            bf_post($d['drawingdate'], 'investmentdrawing', $drawing, "Drawing #$drawing from investment #{$d['investmentid']} in $name", $d['amount'],
                [[$d['accountid'], $d['amount'], '0'], [$d['creditaccountid'], '0', $d['amount']]]);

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
        bf_unpost_src('investmentdrawing', $id);
        bf_q('DELETE FROM investmentdrawings WHERE drawingid = :id', ['id' => $id]);
        if (bf_balance((int)$row['accountid']) < 0) { throw new BfFail('Not enough money in the account to undo this drawing.'); }
        bf_log('Delete', "Drawing deleted: #$id from investment #{$row['investmentid']}");
        $file = $row['documentfile'];
    });
    bf_unlink($file);

    return ['success' => true, 'message' => 'Drawing deleted.'];
}

/* ---------- Gains and losses ---------- */

function bf_result_row(int $id): array
{
    $row = bf_q('SELECT * FROM investmentresults WHERE resultid = :id FOR UPDATE', ['id' => $id])->fetch(PDO::FETCH_ASSOC);
    if (!$row) { throw new BfFail('Gain/loss record not found.'); }
    return $row;
}

function bf_result_save(): array
{
    $id     = max(0, (int)($_POST['resultid'] ?? 0));
    $amount = trim((string)($_POST['amount'] ?? ''));
    $date   = trim((string)($_POST['resultdate'] ?? ''));
    $note   = trim((string)($_POST['note'] ?? ''));
    $d = ['investmentid' => (int)($_POST['investmentid'] ?? 0), 'resulttype' => (string)($_POST['resulttype'] ?? ''),
        'accountid' => (int)($_POST['accountid'] ?? 0), 'amount' => $amount, 'resultdate' => $date, 'note' => $note ?: null];

    if (!in_array($d['resulttype'], BF_RESULTS, true)) { throw new BfFail('Select the type: Gain or Loss.'); }
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/D', $amount) || (float)$amount <= 0) { throw new BfFail('Enter an amount above 0 with up to 2 decimals.'); }
    $parsed = DateTime::createFromFormat('Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) { throw new BfFail('A valid date is required.'); }
    if (mb_strlen($note) > 255) { throw new BfFail('The note is too long.'); }

    $new = bf_upload('documentfile');
    $old = null;
    try {
        dt_transaction(static function () use ($id, $d, $new, &$old): void {
            $row = $id ? bf_result_row($id) : [];
            if ($id && (int)$row['investmentid'] !== $d['investmentid']) { throw new BfFail('The investment of a gain/loss record cannot change.'); }
            $inv  = bf_row($d['investmentid']); // locks the investment: same lock order as drawings
            $name = bf_q('SELECT name FROM investees WHERE investeeid = :id', ['id' => $inv['investeeid']])->fetchColumn();

            $isGain   = $d['resulttype'] === 'Gain';
            $accounts = bf_result_accounts();
            if (!isset($accounts[$d['resulttype']][$d['accountid']])) {
                throw new BfFail($isGain ? 'Select a gain account (Revenue).' : 'Select a loss account (Expense).');
            }
            if ($d['resultdate'] < $inv['investmentdate']) { throw new BfFail('The date cannot be before the investment date (' . $inv['investmentdate'] . ').'); }

            // The remaining invested balance must never go below 0 after this change.
            $t     = bf_totals($d['investmentid'], 0, $id);
            $cents = bf_cents($d['amount']);
            $left  = bf_cents($inv['amount']) + $t['gain'] + ($isGain ? $cents : 0) - $t['loss'] - ($isGain ? 0 : $cents) - $t['drawn'];
            if ($left < 0) {
                throw new BfFail($isGain
                    ? 'This change would leave the investment with less than the drawings already made.'
                    : 'The loss is more than the remaining invested balance ($' . number_format(($left + $cents) / 100, 2) . ').');
            }

            $investAccount = (int)$inv['debitaccountid'];
            bf_q('SELECT accountid FROM accounts WHERE accountid IN (:a, :b) ORDER BY accountid FOR UPDATE',
                ['a' => $d['accountid'], 'b' => $investAccount])->fetchAll();

            $keep = empty($_POST['remove_documentfile']) ? ($row['documentfile'] ?? null) : null;
            $d['documentfile'] = $new ?? $keep;
            if (($row['documentfile'] ?? null) !== $d['documentfile']) { $old = $row['documentfile'] ?? null; }

            $cols = array_keys($d);
            if ($id) {
                $set = implode(', ', array_map(static fn ($c) => "$c = :$c", $cols));
                bf_q("UPDATE investmentresults SET $set WHERE resultid = :id", $d + ['id' => $id]);
                bf_unpost_src('investmentresult', $id);
            } else {
                bf_q('INSERT INTO investmentresults (' . implode(', ', $cols) . ') VALUES (:' . implode(', :', $cols) . ')', $d);
            }
            $result = $id ?: (int)dt_pdo()->lastInsertId();

            // Gain: Debit investments account, Credit gain account. Loss: Debit loss account, Credit investments account.
            $lines = $isGain
                ? [[$investAccount, $d['amount'], '0'], [$d['accountid'], '0', $d['amount']]]
                : [[$d['accountid'], $d['amount'], '0'], [$investAccount, '0', $d['amount']]];
            bf_post($d['resultdate'], 'investmentresult', $result,
                "{$d['resulttype']} #$result on investment #{$d['investmentid']} in $name", $d['amount'], $lines);

            bf_log($id ? 'Update' : 'Add', "Investment {$d['resulttype']} " . ($id ? 'updated' : 'added') . ": #$result on investment #{$d['investmentid']} in $name");
        });
    } catch (Throwable $e) {
        bf_unlink($new);
        throw $e;
    }
    bf_unlink($old); // only after commit

    return ['success' => true, 'message' => $id ? 'Gain/loss updated.' : 'Gain/loss added.'];
}

function bf_result_delete(): array
{
    $id   = max(0, (int)($_POST['resultid'] ?? 0));
    $file = null;
    dt_transaction(static function () use ($id, &$file): void {
        $row = bf_result_row($id);
        $inv = bf_row((int)$row['investmentid']); // same lock order as saving
        if ($row['resulttype'] === 'Gain') {
            // Removing a gain lowers the investment: it must still cover the drawings.
            $t = bf_totals((int)$row['investmentid'], 0, $id);
            if (bf_cents($inv['amount']) + $t['gain'] - $t['loss'] - $t['drawn'] < 0) {
                throw new BfFail('Cannot delete this gain: the drawings already made would be more than what is left in the investment.');
            }
        }
        bf_unpost_src('investmentresult', $id);
        bf_q('DELETE FROM investmentresults WHERE resultid = :id', ['id' => $id]);
        bf_log('Delete', "Investment {$row['resulttype']} deleted: #$id from investment #{$row['investmentid']}");
        $file = $row['documentfile'];
    });
    bf_unlink($file);

    return ['success' => true, 'message' => 'Gain/loss deleted.'];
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
                    COALESCE((SELECT SUM(r.amount) FROM investmentresults r WHERE r.investmentid = i.investmentid AND r.resulttype = 'Gain'), 0) AS gain,
                    COALESCE((SELECT SUM(r.amount) FROM investmentresults r WHERE r.investmentid = i.investmentid AND r.resulttype = 'Loss'), 0) AS loss,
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
            'resultlist'    => ['success' => true, 'data' => bf_q("SELECT r.*, p.name AS investee,
                    CONCAT(c.code, ' ', c.accountname) AS resultaccount, CONCAT(b.code, ' ', b.accountname) AS investedin
                FROM investmentresults r JOIN investments i ON i.investmentid = r.investmentid
                JOIN investees p ON p.investeeid = i.investeeid
                JOIN accounts c ON c.accountid = r.accountid JOIN accounts b ON b.accountid = i.debitaccountid
                ORDER BY r.resultid DESC")->fetchAll(PDO::FETCH_ASSOC)],
            'resultsave'    => bf_result_save(),
            'resultdelete'  => bf_result_delete(),
            default         => throw new BfFail('Unknown action.'),
        });
    } catch (BfFail $e) {
        bf_json(['success' => false, 'message' => $e->getMessage()]);
    } catch (Throwable $e) {
        dt_log_error('[investments] ' . $e->getMessage());
        bf_json(['success' => false, 'message' => 'Server error. Please try again.'], 500);
    }
}

/* Protected document viewers: ?doc= (agreement), ?drawdoc= (drawing document), ?resdoc= (gain/loss document) */
if (isset($_GET['doc'])) {
    bf_view(bf_q('SELECT documentfile FROM investments WHERE investmentid = :id', ['id' => (int)$_GET['doc']])->fetchColumn());
}
if (isset($_GET['drawdoc'])) {
    bf_view(bf_q('SELECT documentfile FROM investmentdrawings WHERE drawingid = :id', ['id' => (int)$_GET['drawdoc']])->fetchColumn());
}
if (isset($_GET['resdoc'])) {
    bf_view(bf_q('SELECT documentfile FROM investmentresults WHERE resultid = :id', ['id' => (int)$_GET['resdoc']])->fetchColumn());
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
            $links .= '<a href="' . $page . '.php"' . ($page === 'investments' ? ' class="active"' : '') . '>' . dt_e($text) . '</a>';
        }
    }
    if ($links !== '') {
        echo '<button type="button" data-toggle="collapse" data-target="#m' . $menu . '">' . $head . bf_icon('caret') . '</button>'
            . '<div class="collapse sub' . ($menu === 7 ? ' show' : '') . '" id="m' . $menu . '" data-parent="#side">' . $links . '</div>';
    }
}
$sidebar = ob_get_clean();
session_write_close();

$accounts   = bf_accounts();
$resultAccs = bf_result_accounts();
$investees  = bf_q('SELECT investeeid, name FROM investees ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
$from       = [];
foreach ($accounts['from'] as $id => $label) { $from[$id] = $label . ' ($' . number_format(bf_balance($id) / 100, 2) . ')'; }

/* Default gain/loss accounts: the first one whose name mentions "invest" (4200 Investment gain, 5300 Investment loss). */
$defaultResult = ['Gain' => 0, 'Loss' => 0];
foreach ($resultAccs as $type => $list) {
    foreach ($list as $id => $label) { if (stripos($label, 'invest') !== false) { $defaultResult[$type] = $id; break; } }
}

/* Investments a drawing or a gain/loss can be recorded on, with what is left in each, and the account each one is invested in. */
$drawable = [];
$creditOf = [];
foreach (bf_q("SELECT i.investmentid, i.investmentdate, p.name, CONCAT(b.code, ' ', b.accountname) AS investedin,
        i.amount
          + COALESCE((SELECT SUM(r.amount) FROM investmentresults r WHERE r.investmentid = i.investmentid AND r.resulttype = 'Gain'), 0)
          - COALESCE((SELECT SUM(r.amount) FROM investmentresults r WHERE r.investmentid = i.investmentid AND r.resulttype = 'Loss'), 0)
          - COALESCE((SELECT SUM(w.amount) FROM investmentdrawings w WHERE w.investmentid = i.investmentid), 0) AS remaining
    FROM investments i JOIN investees p ON p.investeeid = i.investeeid JOIN accounts b ON b.accountid = i.debitaccountid
    ORDER BY i.investmentid DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $drawable[(int)$r['investmentid']] = '#' . $r['investmentid'] . ' ' . $r['name'] . ' (' . $r['investmentdate'] . ') - remaining $' . number_format((float)$r['remaining'], 2);
    $creditOf[(int)$r['investmentid']] = $r['investedin'];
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
  <h1 class="h4">Investments</h1>
  <p class="text-muted">Record the money we invest in investees, the gains and losses on it, and the money drawn back.</p>
  <ul class="nav nav-pills mb-3">
    <li class="nav-item"><a class="nav-link py-1 active" data-toggle="pill" data-tab="t-investments" href="#pane-inv">Investments</a></li>
    <li class="nav-item"><a class="nav-link py-1" data-toggle="pill" data-tab="t-results" href="#pane-res">Gains &amp; Losses</a></li>
    <li class="nav-item"><a class="nav-link py-1" data-toggle="pill" data-tab="t-drawings" href="#pane-draw">Drawings</a></li>
  </ul>
  <div class="tab-content">
    <div class="tab-pane fade show active" id="pane-inv"><div class="card shadow-sm"><div class="card-body">
      <div class="d-flex justify-content-between mb-3"><h2>Investment List</h2>
        <button type="button" class="btn btn-primary btn-sm" id="add"><i class="fas fa-plus"></i> New Investment</button></div>
      <div class="table-responsive"><table id="tbl" class="table table-hover table-bordered w-100">
        <thead><tr><th>#</th><th>Date</th><th>Investee</th><th>Investment Term</th><th>Duration</th><th>Paid From (Credit)</th><th>Invested In (Debit)</th><th>Amount</th><th>Gain</th><th>Loss</th><th>Drawn</th><th>Balance</th><th>Note</th><th>Agreement</th><th>Action</th></tr></thead>
      </table></div>
    </div></div></div>
    <div class="tab-pane fade" id="pane-res"><div class="card shadow-sm"><div class="card-body">
      <div class="d-flex justify-content-between mb-3"><h2>Gain &amp; Loss List</h2>
        <button type="button" class="btn btn-primary btn-sm" id="addres"><i class="fas fa-plus"></i> New Gain / Loss</button></div>
      <div class="table-responsive"><table id="rtbl" class="table table-hover table-bordered w-100">
        <thead><tr><th>#</th><th>Date</th><th>Investment</th><th>Type</th><th>Gain / Loss Account</th><th>Invested In</th><th>Amount</th><th>Note</th><th>Document</th><th>Action</th></tr></thead>
      </table></div>
    </div></div></div>
    <div class="tab-pane fade" id="pane-draw"><div class="card shadow-sm"><div class="card-body">
      <div class="d-flex justify-content-between mb-3"><h2>Drawing List</h2>
        <button type="button" class="btn btn-primary btn-sm" id="adddraw"><i class="fas fa-plus"></i> New Drawing</button></div>
      <div class="table-responsive"><table id="dtbl" class="table table-hover table-bordered w-100">
        <thead><tr><th>#</th><th>Date</th><th>Investment</th><th>Paid Into (Debit)</th><th>Invested In (Credit)</th><th>Amount</th><th>Note</th><th>Document</th><th>Action</th></tr></thead>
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

<div class="modal fade" id="rmodal" tabindex="-1"><div class="modal-dialog modal-lg">
  <form class="modal-content" id="rform" autocomplete="off">
    <div class="modal-header"><h5 class="modal-title" id="rtitle"></h5><button type="button" class="close" data-dismiss="modal">&times;</button></div>
    <div class="modal-body"><div class="form-row">
      <input type="hidden" name="resultid" id="resultid">
      <?php bf_select('investmentid', 'Investment *', $drawable, 'r_'); ?>
      <div class="form-group col-md-6"><label for="r_resulttype">Type *</label>
        <select class="form-control" id="r_resulttype" name="resulttype" required>
          <option value="">Select</option>
          <?php foreach (BF_RESULTS as $t): ?><option value="<?= $t ?>"><?= $t ?></option><?php endforeach; ?>
        </select></div>
      <div class="form-group col-md-6"><label for="r_accountid">Gain / Loss account *</label>
        <select class="form-control" id="r_accountid" name="accountid" required><option value="">Select the type first</option></select></div>
      <div class="form-group col-md-6"><label for="r_credit">Invested in (investment account)</label>
        <input class="form-control" id="r_credit" readonly tabindex="-1" placeholder="Filled in when you select an investment"></div>
      <div class="form-group col-md-6"><label for="r_amount">Amount *</label><input type="number" step="0.01" min="0.01" class="form-control" id="r_amount" name="amount" required></div>
      <div class="form-group col-md-6"><label for="r_resultdate">Date *</label><input type="date" class="form-control" id="r_resultdate" name="resultdate" required></div>
      <div class="form-group col-md-6"><label for="r_note">Note</label><input class="form-control" id="r_note" name="note" maxlength="255"></div>
      <div class="form-group col-md-6"><label for="r_documentfile">Proof of Gain or Loss (PDF or image, 5 MB)</label>
        <input type="file" class="form-control-file" id="r_documentfile" name="documentfile" accept=".pdf,.jpg,.jpeg,.png,.webp">
        <label class="small d-none" id="r_rm"><input type="checkbox" name="remove_documentfile" value="1"> Remove current file</label></div>
    </div></div>
    <div class="modal-footer"><button class="btn btn-success btn-sm" id="rsave">Save gain / loss</button><button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button></div>
  </form>
</div></div>

<div class="modal fade" id="dmodal" tabindex="-1"><div class="modal-dialog modal-lg">
  <form class="modal-content" id="dform" autocomplete="off">
    <div class="modal-header"><h5 class="modal-title" id="dtitle"></h5><button type="button" class="close" data-dismiss="modal">&times;</button></div>
    <div class="modal-body"><div class="form-row">
      <input type="hidden" name="drawingid" id="drawingid">
      <?php bf_select('investmentid', 'Investment *', $drawable, 'd_'); bf_select('accountid', 'Paid into (Debit) *', $from, 'd_'); ?>
      <div class="form-group col-md-6"><label for="d_credit">Invested in (Credit)</label>
        <input class="form-control" id="d_credit" readonly tabindex="-1" placeholder="Filled in when you select an investment"></div>
      <div class="form-group col-md-6"><label for="d_amount">Amount *</label><input type="number" step="0.01" min="0.01" class="form-control" id="d_amount" name="amount" required></div>
      <div class="form-group col-md-6"><label for="d_drawingdate">Date *</label><input type="date" class="form-control" id="d_drawingdate" name="drawingdate" required></div>
      <div class="form-group col-md-6"><label for="d_note">Note</label><input class="form-control" id="d_note" name="note" maxlength="255"></div>
      <div class="form-group col-md-6"><label for="d_documentfile">Proof of Drawings (PDF or image, 5 MB)</label>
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
  var CREDIT = <?= json_encode($creditOf, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>; // investment id => account it is invested in
  var RACCS = <?= json_encode($resultAccs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>; // Gain / Loss => {account id: label}
  var RDEFAULT = <?= json_encode($defaultResult, JSON_HEX_TAG) ?>; // Gain / Loss => default account id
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
    buttons: buttonsFor([0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12]),
    language: { emptyTable: 'No investments yet' },
    columns: [
      { data: 'investmentid' }, { data: 'investmentdate', render: esc }, { data: 'investee', render: esc }, { data: 'investmentterm', render: esc },
      { data: 'durationmonths', render: duration }, { data: 'paidfrom', render: esc }, { data: 'investedin', render: esc },
      { data: 'amount', render: money },
      { data: 'gain', render: function (d) { return '<span class="t-gain">' + money(d) + '</span>'; } },
      { data: 'loss', render: function (d) { return '<span class="t-loss">' + money(d) + '</span>'; } },
      { data: 'drawn', render: money },
      { data: null, render: function (d, t, r) {
        return ((Math.round(r.amount * 100) + Math.round(r.gain * 100) - Math.round(r.loss * 100) - Math.round(r.drawn * 100)) / 100).toFixed(2); } },
      { data: 'note', render: esc },
      { data: 'documentfile', orderable: false, render: function (d, t, r) { return viewLink('doc', r.investmentid, d); } },
      { data: null, orderable: false, render: function () {
        return '<button class="btn btn-info btn-sm res" aria-label="Record gain or loss" title="Record gain or loss"><i class="fas fa-chart-line"></i></button> '
          + '<button class="btn btn-success btn-sm draw" aria-label="Draw money back" title="Draw money back"><i class="fas fa-hand-holding-usd"></i></button> '
          + '<button class="btn btn-primary btn-sm edit" aria-label="Edit"><i class="fas fa-edit"></i></button> '
          + '<button class="btn btn-danger btn-sm del" aria-label="Delete"><i class="fas fa-trash"></i></button>'; } }
    ]
  });

  /* ----- Gains and losses ----- */
  var rtable = $('#rtbl').DataTable({
    ajax: { url: 'investments.php', type: 'POST', data: { action: 'resultlist', csrf_token: CSRF }, error: onAjaxError },
    order: [[0, 'desc']],
    dom: "<'d-flex flex-wrap justify-content-between mb-2'lBf>rtip",
    buttons: buttonsFor([0, 1, 2, 3, 4, 5, 6, 7]),
    language: { emptyTable: 'No gains or losses yet' },
    columns: [
      { data: 'resultid' }, { data: 'resultdate', render: esc },
      { data: null, render: function (d, t, r) { return esc('#' + r.investmentid + ' ' + r.investee); } },
      { data: 'resulttype', render: function (d) { return '<span class="' + (d === 'Gain' ? 't-gain' : 't-loss') + '">' + esc(d) + '</span>'; } },
      { data: 'resultaccount', render: esc }, { data: 'investedin', render: esc }, { data: 'amount', render: money }, { data: 'note', render: esc },
      { data: 'documentfile', orderable: false, render: function (d, t, r) { return viewLink('resdoc', r.resultid, d); } },
      { data: null, orderable: false, render: function () {
        return '<button class="btn btn-primary btn-sm redit" aria-label="Edit"><i class="fas fa-edit"></i></button> '
          + '<button class="btn btn-danger btn-sm rdel" aria-label="Delete"><i class="fas fa-trash"></i></button>'; } }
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
  if (location.hash === '#t-results') { $('[data-tab="t-results"]').tab('show'); }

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

  /* ----- Gain / loss form ----- */
  // The account list depends on the type: Gain = Revenue accounts, Loss = Expense accounts.
  function fillResultAccounts(type, selected) {
    var $s = $('#r_accountid').empty(), list = RACCS[type];
    if (!list) { $s.append($('<option>').val('').text('Select the type first')); return; }
    $s.append($('<option>').val('').text('Select'));
    $.each(list, function (id, label) { $s.append($('<option>').val(id).text(label)); });
    var pick = selected || RDEFAULT[type];
    if (pick && list[pick]) $s.val(String(pick));
  }
  function syncResultCredit() { $('#r_credit').val(CREDIT[$('#r_investmentid').val()] || ''); }
  $('#r_investmentid').on('change', syncResultCredit);
  $('#r_resulttype').on('change', function () { fillResultAccounts(this.value, 0); });

  function openResult(row, investmentId) {
    $('#rform')[0].reset();
    $('#resultid').val(row ? row.resultid : 0);
    fillResultAccounts(row ? row.resulttype : '', row ? row.accountid : 0);
    $('#rform .form-control').each(function () {
      if (this.name === 'accountid') return; // already filled above
      this.value = row && row[this.name] != null ? row[this.name] : '';
    });
    if (row) { $('#r_accountid').val(String(row.accountid)); }
    if (!row) {
      $('#r_resultdate').val(TODAY);
      if (investmentId) $('#r_investmentid').val(investmentId);
    }
    $('#r_investmentid').prop('disabled', !!row); // the investment of a record cannot change
    syncResultCredit();
    if (row && row.investedin) { $('#r_credit').val(row.investedin); }
    $('#r_rm').toggleClass('d-none', !(row && row.documentfile));
    $('#rtitle').text(row ? 'Edit Gain / Loss' : 'Add Gain / Loss');
    $('#rmodal').modal('show');
  }
  $('#addres').on('click', function () { openResult(null, 0); });
  $('#tbl').on('click', '.res', function () {
    var row = rowOf(table, this);
    $('[data-tab="t-results"]').tab('show');
    openResult(null, row.investmentid);
  });
  $('#rtbl').on('click', '.redit', function () { openResult(rowOf(rtable, this), 0); });
  $('#rtbl').on('click', '.rdel', function () {
    var row = rowOf(rtable, this);
    if (!confirm('Delete ' + row.resulttype.toLowerCase() + ' #' + row.resultid + '? Its journal entry is removed too.')) return;
    var data = new FormData();
    data.append('action', 'resultdelete');
    data.append('resultid', row.resultid);
    send(data);
  });
  $('#rform').on('submit', function (e) {
    e.preventDefault();
    $('#r_investmentid').prop('disabled', false); // a disabled select would not be sent
    var data = new FormData(this);
    data.append('action', 'resultsave');
    $('#rsave').prop('disabled', true);
    send(data).always(function () { $('#rsave').prop('disabled', false); });
  });

  /* ----- Drawing form ----- */
  // The Credit side of a drawing is the account the chosen investment is invested in (read-only, set by the investment).
  function syncCredit() { $('#d_credit').val(CREDIT[$('#d_investmentid').val()] || ''); }
  $('#d_investmentid').on('change', syncCredit);

  function openDraw(row, investmentId) {
    $('#dform')[0].reset();
    $('#drawingid').val(row ? row.drawingid : 0);
    $('#dform .form-control').each(function () { this.value = row && row[this.name] != null ? row[this.name] : ''; });
    if (!row) {
      $('#d_drawingdate').val(TODAY);
      if (investmentId) $('#d_investmentid').val(investmentId);
    }
    $('#d_investmentid').prop('disabled', !!row); // the investment of a drawing cannot change
    syncCredit();
    if (row && row.investedin) { $('#d_credit').val(row.investedin); } // an edited drawing keeps the account it was posted to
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