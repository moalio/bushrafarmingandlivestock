<?php
declare(strict_types=1);
/**
 * pages/documents.php: Workspace > Documents (permission 14-2).
 * Company documents: add, edit, delete, view, download.
 * Needs the tables documentcategories and documents. Files go to uploads/documents/.
 */

if (!defined('DT_ALLOW_CDN')) { define('DT_ALLOW_CDN', true); }
require_once __DIR__ . '/../db.php';

const BF_DIR      = 'uploads/documents/';
const BF_MAX_SIZE = 5242880; // 5 MB
const BF_TYPES    = [
    'pdf'  => ['application/pdf'],
    'jpg'  => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'png'  => ['image/png'],
    'webp' => ['image/webp'],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
];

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

function bf_log(string $action, int $id, string $text): void
{
    $user = (int)($_SESSION['userid'] ?? $_SESSION['user_id'] ?? 0);
    bf_q('INSERT INTO activitylogs (userid, invoicenumber, action, description, activitydate) VALUES (:u, :r, :a, :d, NOW())',
        ['u' => $user ?: null, 'r' => "DOC-$id", 'a' => $action, 'd' => mb_substr($text, 0, 255)]);
}

function bf_unlink(?string $path): void
{
    if ($path && str_starts_with($path, BF_DIR)) {
        $full = __DIR__ . '/../' . BF_DIR . basename($path);
        if (is_file($full)) { @unlink($full); }
    }
}

/** Save the posted file and return its columns; null when none was chosen. */
function bf_upload(): ?array
{
    $f = $_FILES['documentfile'] ?? null;
    if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) { return null; }
    if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > BF_MAX_SIZE) { throw new BfFail('File upload failed. Maximum size is 5 MB.'); }
    $ext  = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    if (!in_array($mime, BF_TYPES[$ext] ?? [], true)) { throw new BfFail('Only PDF, JPG, PNG, WEBP, DOCX or XLSX files are allowed.'); }
    $dir = __DIR__ . '/../' . BF_DIR;
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) { throw new BfFail('Upload folder cannot be created.'); }
    // Documents are private: block direct URL access.
    if (!is_file($dir . '.htaccess')) { file_put_contents($dir . '.htaccess', "Require all denied\n"); }
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $dir . $name)) { throw new BfFail('File could not be saved.'); }
    return ['documentfile' => BF_DIR . $name, 'originalname' => mb_substr(basename((string)$f['name']), -255), 'filesize' => (int)$f['size']];
}

/** Posted Y-m-d date, or null when left empty. */
function bf_date(string $field): ?string
{
    $v = trim((string)($_POST[$field] ?? ''));
    if ($v === '') { return null; }
    $p = DateTime::createFromFormat('Y-m-d', $v);
    if (!$p || $p->format('Y-m-d') !== $v) { throw new BfFail('Enter a valid date.'); }
    return $v;
}

function bf_row(int $id): array
{
    $row = bf_q('SELECT * FROM documents WHERE documentid = :id FOR UPDATE', ['id' => $id])->fetch(PDO::FETCH_ASSOC);
    if (!$row) { throw new BfFail('Document not found.'); }
    return $row;
}

/** Category helpers: find the typed category, or create it when it does not exist. Returns [id, created]. */
function bf_cat_resolve(): array
{
    $name = trim((string)($_POST['categoryname'] ?? ''));
    if ($name === '') {
        return [max(0, (int)($_POST['documentcategoryid'] ?? 0)), false];
    }
    if (mb_strlen($name) > 100) { throw new BfFail('Category name is too long (maximum 100 characters).'); }
    $id = bf_q('SELECT documentcategoryid FROM documentcategories WHERE LOWER(categoryname) = LOWER(:n) LIMIT 1', ['n' => $name])->fetchColumn();
    if ($id !== false) { return [(int)$id, false]; }
    bf_q('INSERT INTO documentcategories (categoryname) VALUES (:n)', ['n' => $name]);
    return [(int)dt_pdo()->lastInsertId(), true];
}

function bf_cat_log(string $action, int $id, string $text): void
{
    $user = (int)($_SESSION['userid'] ?? $_SESSION['user_id'] ?? 0);
    bf_q('INSERT INTO activitylogs (userid, invoicenumber, action, description, activitydate) VALUES (:u, :r, :a, :d, NOW())',
        ['u' => $user ?: null, 'r' => "CAT-$id", 'a' => $action, 'd' => mb_substr($text, 0, 255)]);
}

/** New save: resolves (or creates) the category, then runs the old save unchanged. */
function bf_save(): array
{
    [$cid, $created] = bf_cat_resolve();
    $_POST['documentcategoryid'] = (string)$cid;
    try {
        $res = bf_save_old();
    } catch (Throwable $e) {
        if ($created) { bf_q('DELETE FROM documentcategories WHERE documentcategoryid = :i', ['i' => $cid]); }
        throw $e;
    }
    if ($created) {
        $nm = (string)bf_q('SELECT categoryname FROM documentcategories WHERE documentcategoryid = :i', ['i' => $cid])->fetchColumn();
        bf_cat_log('Add', $cid, "Document category added: $nm");
    }
    return $res;
}

function bf_cat_list(): array
{
    return ['success' => true, 'data' => bf_q('SELECT c.documentcategoryid, c.categoryname,
        (SELECT COUNT(*) FROM documents d WHERE d.documentcategoryid = c.documentcategoryid) AS used
        FROM documentcategories c ORDER BY c.categoryname')->fetchAll(PDO::FETCH_ASSOC)];
}

function bf_cat_update(): array
{
    $id   = max(0, (int)($_POST['documentcategoryid'] ?? 0));
    $name = trim((string)($_POST['categoryname'] ?? ''));
    if ($name === '' || mb_strlen($name) > 100) { throw new BfFail('Enter a category name of up to 100 characters.'); }
    dt_transaction(static function () use ($id, $name): void {
        $old = bf_q('SELECT categoryname FROM documentcategories WHERE documentcategoryid = :i FOR UPDATE', ['i' => $id])->fetchColumn();
        if ($old === false) { throw new BfFail('Category not found.'); }
        if (bf_q('SELECT 1 FROM documentcategories WHERE LOWER(categoryname) = LOWER(:n) AND documentcategoryid <> :i', ['n' => $name, 'i' => $id])->fetchColumn()) {
            throw new BfFail('A category named "' . $name . '" already exists.');
        }
        bf_q('UPDATE documentcategories SET categoryname = :n WHERE documentcategoryid = :i', ['n' => $name, 'i' => $id]);
        bf_cat_log('Update', $id, "Document category updated: $old to $name");
    });
    return ['success' => true, 'message' => 'Category updated.'];
}

function bf_cat_delete(): array
{
    $id = max(0, (int)($_POST['documentcategoryid'] ?? 0));
    dt_transaction(static function () use ($id): void {
        $name = bf_q('SELECT categoryname FROM documentcategories WHERE documentcategoryid = :i FOR UPDATE', ['i' => $id])->fetchColumn();
        if ($name === false) { throw new BfFail('Category not found.'); }
        $used = (int)bf_q('SELECT COUNT(*) FROM documents WHERE documentcategoryid = :i', ['i' => $id])->fetchColumn();
        if ($used > 0) { throw new BfFail('Cannot delete "' . $name . '": ' . $used . ' document(s) use it.'); }
        bf_q('DELETE FROM documentcategories WHERE documentcategoryid = :i', ['i' => $id]);
        bf_cat_log('Delete', $id, "Document category deleted: $name");
    });
    return ['success' => true, 'message' => 'Category deleted.'];
}

/** Old save (still called by the new bf_save). */
function bf_save_old(): array
{
    $id    = max(0, (int)($_POST['documentid'] ?? 0));
    $title = trim((string)($_POST['title'] ?? ''));
    $ref   = trim((string)($_POST['referencenumber'] ?? ''));
    $note  = trim((string)($_POST['description'] ?? ''));
    $d = ['documentcategoryid' => (int)($_POST['documentcategoryid'] ?? 0), 'title' => $title, 'referencenumber' => $ref ?: null,
        'issuedate' => bf_date('issuedate'), 'expirydate' => bf_date('expirydate'), 'description' => $note ?: null];

    if ($title === '' || mb_strlen($title) > 150) { throw new BfFail('Enter a title of up to 150 characters.'); }
    if (mb_strlen($ref) > 60 || mb_strlen($note) > 255) { throw new BfFail('The reference number or note is too long.'); }
    if ($d['issuedate'] && $d['expirydate'] && $d['expirydate'] < $d['issuedate']) { throw new BfFail('The expiry date cannot be before the issue date.'); }
    if (!bf_q('SELECT 1 FROM documentcategories WHERE documentcategoryid = :c', ['c' => $d['documentcategoryid']])->fetchColumn()) {
        throw new BfFail('Select a category.');
    }

    $new = bf_upload();
    if (!$id && !$new) { throw new BfFail('Choose a file to save.'); }
    $old = null;
    try {
        dt_transaction(static function () use ($id, $d, $new, &$old): void {
            $row  = $id ? bf_row($id) : [];
            $data = $d + ($new ?? []);
            $cols = array_keys($data);
            if ($id) {
                $set = implode(', ', array_map(static fn ($c) => "$c = :$c", $cols));
                bf_q("UPDATE documents SET $set WHERE documentid = :id", $data + ['id' => $id]);
                if ($new) { $old = $row['documentfile']; }
            } else {
                $data['uploadedby'] = (int)($_SESSION['userid'] ?? $_SESSION['user_id'] ?? 0);
                $cols = array_keys($data);
                bf_q('INSERT INTO documents (' . implode(', ', $cols) . ') VALUES (:' . implode(', :', $cols) . ')', $data);
            }
            $doc = $id ?: (int)dt_pdo()->lastInsertId();
            bf_log($id ? 'Update' : 'Add', $doc, 'Document ' . ($id ? 'updated' : 'added') . ": {$d['title']}");
        });
    } catch (Throwable $e) {
        bf_unlink($new['documentfile'] ?? null);
        throw $e;
    }
    bf_unlink($old); // only after commit

    return ['success' => true, 'message' => $id ? 'Document updated.' : 'Document saved.'];
}

function bf_delete(): array
{
    $id   = max(0, (int)($_POST['documentid'] ?? 0));
    $file = null;
    dt_transaction(static function () use ($id, &$file): void {
        $row = bf_row($id);
        bf_q('DELETE FROM documents WHERE documentid = :id', ['id' => $id]);
        bf_log('Delete', $id, "Document deleted: {$row['title']}");
        $file = $row['documentfile'];
    });
    bf_unlink($file);

    return ['success' => true, 'message' => 'Document deleted.'];
}

/** Send one stored file (the path comes from the database, never from the request). */
function bf_send(int $id, bool $download): never
{
    $row  = bf_q('SELECT documentfile, originalname FROM documents WHERE documentid = :id', ['id' => $id])->fetch(PDO::FETCH_ASSOC);
    $full = $row ? __DIR__ . '/../' . BF_DIR . basename($row['documentfile']) : '';
    if ($full === '' || !is_file($full)) { http_response_code(404); exit('File not found.'); }
    $mime   = (string)(new finfo(FILEINFO_MIME_TYPE))->file($full);
    $inline = !$download && ($mime === 'application/pdf' || str_starts_with($mime, 'image/'));
    header_remove('Content-Security-Policy');
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($full));
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode($row['originalname']));
    readfile($full);
    exit;
}

/**
 * Inline SVG icon (same icons as dashboard.php, no icon fonts for the sidebar).
 */
function dt_icon(string $name): string
{
    static $paths = [
        'home'       => '<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>',
        'livestock'  => '<circle cx="5" cy="10" r="2"/><circle cx="9" cy="5" r="2"/><circle cx="15" cy="5" r="2"/><circle cx="19" cy="10" r="2"/><path d="M12 11c-3 0-6 3.5-6 6.5 0 2 1.5 2.5 3 2s2-.7 3-.7 2 .7 3 .7 3-.5 3-2.5c0-3-3-6-6-6z"/>',
        'products'   => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/>',
        'people'     => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'accounting' => '<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/>',
        'reports'    => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>',
        'settings'   => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
        'caret'      => '<polyline points="6 9 12 15 18 9"/>',
        'farms'      => '<circle cx="7" cy="16" r="4"/><circle cx="19" cy="18" r="2"/><path d="M4 13V6h5l2 4h6l3 4v2"/><path d="M10.5 18H17"/><path d="M15 10V4"/>',
        'workspace'  => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
    ];

    return '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . ($paths[$name] ?? '') . '</svg>';
}

/**
 * Keep only the sidebar entries the signed-in user may open (same as dashboard.php).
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

dt_security_headers();
dt_require_login();
dt_require_permission(14, 2);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!dt_csrf_valid($_POST['csrf_token'] ?? null)) { bf_json(['success' => false, 'message' => 'Invalid security token. Refresh the page.'], 403); }
    try {
        bf_json(match ((string)($_POST['action'] ?? '')) {
            'list'   => ['success' => true, 'data' => bf_q('SELECT d.documentid, d.documentcategoryid, d.title, d.referencenumber, d.issuedate,
                    d.expirydate, d.description, d.originalname, d.filesize, c.categoryname, u.name AS uploader
                FROM documents d JOIN documentcategories c ON c.documentcategoryid = d.documentcategoryid
                JOIN users u ON u.userid = d.uploadedby ORDER BY d.documentid DESC')->fetchAll(PDO::FETCH_ASSOC)],
            'save'   => bf_save(),
            'delete' => bf_delete(),
            'catlist'   => bf_cat_list(),
            'catupdate' => bf_cat_update(),
            'catdelete' => bf_cat_delete(),
            default  => throw new BfFail('Unknown action.'),
        });
    } catch (BfFail $e) {
        bf_json(['success' => false, 'message' => $e->getMessage()]);
    } catch (Throwable $e) {
        dt_log_error('[documents] ' . $e->getMessage());
        bf_json(['success' => false, 'message' => 'Server error. Please try again.'], 500);
    }
}

if (isset($_GET['doc'])) { bf_send((int)$_GET['doc'], !empty($_GET['dl'])); }

$csrf       = dt_csrf_token();
$csrfField  = dt_csrf_field();
$userName   = trim((string)($_SESSION['name'] ?? '')) ?: (string)($_SESSION['username'] ?? 'User');
$n          = dt_e(dt_nonce());
$categories = bf_q('SELECT documentcategoryid, categoryname FROM documentcategories ORDER BY categoryname')->fetchAll(PDO::FETCH_KEY_PAIR);

$logo = '';
foreach (['uploads', 'assets', 'images'] as $folder) {
    $found = glob(__DIR__ . "/../$folder/*logo*.{png,jpg,jpeg,webp,svg}", defined('GLOB_BRACE') ? GLOB_BRACE : 0);
    if ($found) { $logo = "../$folder/" . rawurlencode(basename($found[0])); break; }
}

/* Sidebar: identical to dashboard.php (same entries, permission ids, icons and order). */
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
        ['label' => 'Sales Report',       'page' => 'salesreport.php',           'submenu' => 1],
        ['label' => 'Purchase Report',    'page' => 'purchasesreport.php',       'submenu' => 2],
        ['label' => 'Products Report',    'page' => 'productsreport.php',        'submenu' => 23],
        ['label' => 'Livestock',          'page' => 'livestockreport.php',       'submenu' => 3],
        ['label' => 'Customers',          'page' => 'customersreport.php',       'submenu' => 4],
        ['label' => 'Suppliers',          'page' => 'suppliersreport.php',       'submenu' => 5],
        ['label' => 'Employees',          'page' => 'employeesreport.php',       'submenu' => 6],
        ['label' => 'Shareholders',       'page' => 'shareholdersreport.php',    'submenu' => 7],
        ['label' => 'Users',              'page' => 'usersreport.php',           'submenu' => 8],
        ['label' => 'Chart of Accounts',  'page' => 'chartofaccountsreport.php', 'submenu' => 9],
        ['label' => 'Receipts',           'page' => 'receiptsreport.php',        'submenu' => 10],
        ['label' => 'Deposit Report',     'page' => 'depositreport.php',         'submenu' => 21],
        ['label' => 'Payments',           'page' => 'paymentsreport.php',        'submenu' => 11],
        ['label' => 'Cash Report',        'page' => 'cashreport.php',            'submenu' => 12],
        ['label' => 'Expenses',           'page' => 'expensesreport.php',        'submenu' => 13],
        ['label' => 'Account Transfer',   'page' => 'accounttransferreport.php', 'submenu' => 14],
        ['label' => 'Payrolls',           'page' => 'payrollsreport.php',        'submenu' => 15],
        ['label' => 'Assets',             'page' => 'assetsreport.php',          'submenu' => 16],
        ['label' => 'Investments Report', 'page' => 'investmentsreport.php',     'submenu' => 24],
        ['label' => 'Farms Report',       'page' => 'farmsreport.php',           'submenu' => 25],
        ['label' => 'Trial Balance',      'page' => 'trialbalance.php',          'submenu' => 22],
        ['label' => 'Income Statement',   'page' => 'incomestatement.php',       'submenu' => 17],
        ['label' => 'Equity Statement',   'page' => 'equitystatement.php',       'submenu' => 18],
        ['label' => 'Balance Sheet',      'page' => 'balancesheet.php',          'submenu' => 19],
        ['label' => 'Cash Flow',          'page' => 'cashflow.php',              'submenu' => 20],
    ]],
    ['key' => 'settings', 'label' => 'Settings', 'icon' => 'settings', 'menu' => 9, 'submenu' => 1, 'page' => 'settings.php', 'subs' => []],
];
$navigation = dt_filter_navigation($allNavigation);
$can = ['users' => dt_has_permission(10, 1), 'activities' => dt_has_permission(10, 2)];
session_write_close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Documents | Bushra Farming and Livestock</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&amp;display=swap">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap4.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/2.1.4/toastr.min.css">
<style nonce="<?= $n ?>">
:root{--p:#9d1d22;--a:#0f7a37;--line:#e9ecef;--bg:#f6f4f4;--text:#4a4f57;--muted:#6b727b}
body{--side-w:240px;--left-w:240px;font-family:Poppins,system-ui,sans-serif;font-size:15px;background:var(--bg);color:#4a4f57}
body.enlarged{--side-w:70px;--left-w:70px}
.top{position:fixed;inset:0 0 auto;height:70px;background:#fff;display:flex;align-items:center;z-index:100;box-shadow:0 2px 3px -2px rgba(0,0,0,.18)}
.brand{display:flex;align-items:center;justify-content:center;width:var(--left-w);height:70px;border-right:1px solid var(--line);text-align:center;font-weight:600;font-size:14px;color:var(--p);transition:width .2s ease}.brand img{height:46px;max-width:100%}
body.enlarged .brand-text{display:none}
#toggle{border:0;background:none;color:var(--p);font-size:22px;width:60px;height:70px}
main{margin-left:var(--side-w);padding:92px 20px 20px;transition:margin-left .2s ease}
main h1{font-size:24px;color:#2a1213;margin:0}h2{font-size:17px;font-weight:600;color:var(--p);margin:0}
.crumb{color:#6b727b;font-size:14px;margin:0 0 2px}.crumb a{color:var(--p);font-weight:500;text-decoration:none}.crumb a:hover{color:var(--a)}
.card,.btn,.form-control,.modal-content,.modal-header,.page-link{border-radius:0}.card{border:0}
.btn-primary,.page-item.active .page-link{background:var(--p);border-color:var(--p)}.page-link{color:var(--p)}
.btn-success{background:var(--a);border-color:var(--a)}
.modal-header{background:var(--p);color:#fff}.modal-header .close{color:#fff}
#catRows{max-height:200px;overflow-y:auto;background:#fff;border:1px solid var(--line)}
.cat-row{display:flex;align-items:center;gap:8px;padding:6px 10px;border-bottom:1px solid var(--line)}
.cat-row:last-child{border-bottom:0}
.cat-name{flex:1 1 auto;min-width:0;overflow-wrap:anywhere;font-weight:500}
.cat-btns{flex:none;white-space:nowrap}
#catPanel{background:var(--bg);border-left:3px solid var(--a);padding:10px;margin-top:8px}

/* Sidebar (same as dashboard.php) */
.ico{width:18px;height:18px;flex:none;display:inline-block;vertical-align:middle}
.side-menu{position:fixed;top:70px;bottom:0;left:0;width:240px;background:#fff;border-right:1px solid var(--line);overflow-y:auto;overflow-x:hidden;padding:10px 0 30px;z-index:90;transition:width .2s ease,transform .25s ease}
.side-menu ul{list-style:none;margin:0;padding:0}
.side-menu a{display:flex;align-items:center;gap:12px;padding:13px 20px;font-size:15px;color:var(--text);text-decoration:none;border-left:4px solid transparent;transition:color .15s ease,background-color .15s ease}
.side-menu .ico{color:var(--p)}
.side-menu a:hover{color:var(--p);background:var(--bg);text-decoration:none}
.side-menu a:focus-visible{outline:none;background:var(--bg)}
.side-menu a.active{color:var(--p);background:rgba(157,29,34,.08);font-weight:600}
.side-menu a span,.side-menu .nav-btn span{white-space:nowrap}
.side-menu .nav-btn{display:flex;align-items:center;gap:12px;width:100%;padding:13px 20px;font-size:15px;text-align:left;color:var(--text);background:none;border:0;border-left:4px solid transparent;cursor:pointer;transition:color .15s ease,background-color .15s ease}
.side-menu .nav-btn:hover,.side-menu .nav-btn[aria-expanded="true"]{color:var(--p);background:var(--bg)}
.side-menu .nav-btn:focus-visible{outline:none;background:var(--bg)}
.side-menu .nav-btn>.ico:last-child{margin-left:auto;width:14px;height:14px;color:var(--muted);transition:transform .15s ease}
.side-menu .nav-btn[aria-expanded="true"]>.ico:last-child{transform:rotate(180deg)}
.side-menu .sub{display:none;background:var(--bg)}
.side-menu .sub.show{display:block}
.side-menu .sub a{padding:11px 20px 11px 56px;font-size:15px}
.backdrop{display:none}
@media(min-width:769px){
  body.enlarged .side-menu{width:70px}
  body.enlarged .side-menu a span,body.enlarged .side-menu .nav-btn span,body.enlarged .side-menu .nav-btn>.ico:last-child{display:none}
  body.enlarged .side-menu .sub{display:none!important}
  body.enlarged .side-menu a,body.enlarged .side-menu .nav-btn{justify-content:center;padding:15px 0}
  body.enlarged .side-menu .ico{width:20px;height:20px}
}
@media(max-width:768px){
  body{--side-w:0px;--left-w:130px}
  main{padding-left:12px;padding-right:12px}
  .side-menu{transform:translateX(-100%)}
  body.sidebar-open .side-menu{transform:translateX(0);box-shadow:4px 0 24px rgba(0,0,0,.18)}
  body.sidebar-open .backdrop{display:block;position:fixed;top:70px;right:0;bottom:0;left:0;background:rgba(42,18,19,.5);z-index:89}
}
@media(prefers-reduced-motion:reduce){*,*::before,*::after{transition:none!important}}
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
<script nonce="<?= $n ?>">
try { if (window.innerWidth > 768 && localStorage.getItem('dt_sidebar') === 'collapsed') document.body.classList.add('enlarged'); } catch (e) {}
</script>
<header class="top">
  <a class="brand" href="dashboard.php"><?php if ($logo): ?><img src="<?= dt_e($logo) ?>" alt="Bushra Farming and Livestock"><?php else: ?><span class="brand-text">Bushra Farming<br>&amp; Livestock</span><?php endif; ?></a>
  <button type="button" id="toggle" aria-label="Toggle menu" aria-controls="sidebar-menu" aria-expanded="true"><i class="fas fa-bars"></i></button>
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

<nav class="side-menu" id="sidebar-menu" aria-label="Main navigation">
    <ul>
        <?php foreach ($navigation as $item): ?>
            <li>
                <?php if ($item['subs']): ?>
                    <button type="button" class="nav-btn" data-sub title="<?= dt_e($item['label']) ?>" aria-expanded="false" aria-controls="sub-<?= dt_e($item['key']) ?>">
                        <?= dt_icon($item['icon']) ?> <span><?= dt_e($item['label']) ?></span><?= dt_icon('caret') ?>
                    </button>
                    <div class="sub" id="sub-<?= dt_e($item['key']) ?>">
                        <?php foreach ($item['subs'] as $sub): ?>
                            <a href="<?= dt_e($sub['page']) ?>"><span><?= dt_e($sub['label']) ?></span></a>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <a href="<?= dt_e($item['page']) ?>" title="<?= dt_e($item['label']) ?>"<?= $item['key'] === 'workspace' ? ' class="active" aria-current="page"' : '' ?>>
                        <?= dt_icon($item['icon']) ?> <span><?= dt_e($item['label']) ?></span>
                    </a>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
</nav>
<div class="backdrop" id="backdrop"></div>

<main>
  <p class="crumb"><a href="workspace.php">Workspace</a> / Documents</p>
  <h1>Documents</h1>
  <p class="text-muted">Store company licenses, contracts, certificates and other documents.</p>
  <div class="card shadow-sm"><div class="card-body">
    <div class="d-flex justify-content-between mb-3"><h2>Document List</h2>
      <button type="button" class="btn btn-primary btn-sm" id="add"><i class="fas fa-plus"></i> New Document</button></div>
    <div class="table-responsive"><table id="tbl" class="table table-hover table-bordered w-100">
      <thead><tr><th>#</th><th>Title</th><th>Category</th><th>Reference</th><th>Issued</th><th>Expires</th><th>Status</th><th>Note</th><th>Saved By</th><th>File</th><th>Action</th></tr></thead>
    </table></div>
  </div></div>
  <footer class="text-center text-muted pt-4">&copy; <?= date('Y') ?> Bushra Farming and Livestock. All rights reserved.</footer>
</main>

<div class="modal fade" id="modal" tabindex="-1"><div class="modal-dialog modal-lg">
  <form class="modal-content" id="form" autocomplete="off">
    <div class="modal-header"><h5 class="modal-title" id="title_"></h5><button type="button" class="close" data-dismiss="modal">&times;</button></div>
    <div class="modal-body"><div class="form-row">
      <input type="hidden" name="documentid" id="documentid">
      <div class="form-group col-md-6"><label for="title">Title *</label><input class="form-control" id="title" name="title" maxlength="150" required></div>
      <div class="form-group col-md-6"><label for="categoryname">Category *</label>
      <div class="input-group">
        <input class="form-control" id="categoryname" name="categoryname" list="catlist" maxlength="100" placeholder="Type or choose a category" autocomplete="off" required>
        <div class="input-group-append"><button type="button" class="btn btn-secondary" id="btnCatManage" title="Manage categories" aria-label="Manage categories"><i class="fas fa-list"></i></button></div>
      </div>
      <datalist id="catlist"></datalist>
      <small class="text-muted">Type a new name to create it, or pick an existing one.</small>
      <div id="catPanel" hidden>
        <input type="search" class="form-control form-control-sm mb-2" id="catFilter" placeholder="Search categories..." aria-label="Search categories">
        <div id="catRows"></div>
      </div>
        <select class="d-none" id="documentcategoryid_old" disabled><option value="">Select</option>
          <?php foreach ($categories as $id => $name): ?><option value="<?= (int)$id ?>"><?= dt_e($name) ?></option><?php endforeach; ?>
        </select></div>
      <div class="form-group col-md-4"><label for="referencenumber">Reference number</label><input class="form-control" id="referencenumber" name="referencenumber" maxlength="60"></div>
      <div class="form-group col-md-4"><label for="issuedate">Issue date</label><input type="date" class="form-control" id="issuedate" name="issuedate"></div>
      <div class="form-group col-md-4"><label for="expirydate">Expiry date</label><input type="date" class="form-control" id="expirydate" name="expirydate"></div>
      <div class="form-group col-12"><label for="description">Note</label><input class="form-control" id="description" name="description" maxlength="255"></div>
      <div class="form-group col-12"><label for="documentfile">File (PDF, image, Word or Excel, 5 MB)</label>
        <input type="file" class="form-control-file" id="documentfile" name="documentfile" accept=".pdf,.jpg,.jpeg,.png,.webp,.docx,.xlsx">
        <small class="text-muted" id="current"></small></div>
    </div></div>
    <div class="modal-footer"><button class="btn btn-success btn-sm" id="save">Save document</button><button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button></div>
  </form>
</div></div>

<script nonce="<?= $n ?>" src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap4.min.js"></script>
<script nonce="<?= $n ?>" src="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/2.1.4/toastr.min.js"></script>
<script nonce="<?= $n ?>">
$(function () {
  var CSRF = <?= json_encode($csrf, JSON_HEX_TAG) ?>;
  var TODAY = '<?= date('Y-m-d') ?>', SOON = '<?= date('Y-m-d', strtotime('+30 days')) ?>';
  function esc(s) { return $('<div>').text(s == null ? '' : s).html(); }

  var table = $('#tbl').DataTable({
    ajax: { url: 'documents.php', type: 'POST', data: { action: 'list', csrf_token: CSRF },
      error: function (x) { if (x.status === 401) location.href = 'login.php'; else toastr.error('Could not load the list.'); } },
    order: [[0, 'desc']],
    language: { emptyTable: 'No documents yet. Use New Document to save one.' },
    columns: [
      { data: 'documentid' }, { data: 'title', render: esc }, { data: 'categoryname', render: esc }, { data: 'referencenumber', render: esc },
      { data: 'issuedate', render: esc }, { data: 'expirydate', render: esc },
      { data: 'expirydate', render: function (d) {
        if (!d) return '<span class="badge badge-secondary">No expiry</span>';
        if (d < TODAY) return '<span class="badge badge-danger">Expired</span>';
        return d <= SOON ? '<span class="badge badge-warning">Expiring soon</span>' : '<span class="badge badge-success">Valid</span>';
      } },
      { data: 'description', render: esc }, { data: 'uploader', render: esc },
      { data: null, orderable: false, render: function (d, t, r) {
        var url = 'documents.php?doc=' + Number(r.documentid);
        return '<a target="_blank" href="' + url + '">View</a> | <a href="' + url + '&dl=1">Download</a>'
          + '<br><small class="text-muted">' + Math.ceil(r.filesize / 1024) + ' KB</small>'; } },
      { data: null, orderable: false, render: function () {
        return '<button class="btn btn-primary btn-sm edit" aria-label="Edit"><i class="fas fa-edit"></i></button> '
          + '<button class="btn btn-danger btn-sm del" aria-label="Delete"><i class="fas fa-trash"></i></button>'; } }
    ]
  });

  function send(data) {
    data.append('csrf_token', CSRF);
    return $.ajax({ url: 'documents.php', type: 'POST', data: data, processData: false, contentType: false, dataType: 'json' })
      .done(function (r) {
        if (!r.success) { toastr.error(r.message); return; }
        toastr.success(r.message);
        $('#modal').modal('hide');
        table.ajax.reload(null, false);
      })
      .fail(function (x) { if (x.status === 401) location.href = 'login.php'; else toastr.error((x.responseJSON && x.responseJSON.message) || 'Request failed.'); });
  }

  function openModal(row) {
    $('#form')[0].reset();
    $('#documentid').val(row ? row.documentid : 0);
    $('#form .form-control').each(function () { this.value = row && row[this.name] != null ? row[this.name] : ''; });
    $('#documentfile').prop('required', !row);
    $('#current').text(row ? 'Current file: ' + row.originalname + '. Choose a file only to replace it.' : '');
    $('#title_').text(row ? 'Edit Document' : 'Add Document');
    $('#modal').modal('show');
  }
  $('#add').on('click', function () { openModal(null); });
  $('#tbl').on('click', '.edit', function () { openModal(table.row($(this).closest('tr')).data()); });
  $('#tbl').on('click', '.del', function () {
    var row = table.row($(this).closest('tr')).data();
    if (!confirm('Delete "' + row.title + '"? Its file is removed too.')) return;
    var data = new FormData();
    data.append('action', 'delete');
    data.append('documentid', row.documentid);
    send(data);
  });
  $('#form').on('submit', function (e) {
    e.preventDefault();
    var data = new FormData(this);
    data.append('action', 'save');
    $('#save').prop('disabled', true);
    send(data).always(function () { $('#save').prop('disabled', false); });
  });

  /* ===== Category: type to create, search, rename, delete ===== */
  var CATS = [];
  function attr(s) { return esc(s).replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }

  function catDatalist() {
    $('#catlist').html($.map(CATS, function (c) { return '<option value="' + attr(c.categoryname) + '">'; }).join(''));
  }
  function catRender() {
    var q = $.trim($('#catFilter').val()).toLowerCase(), h = '';
    $.each(CATS, function (i, c) {
      if (q && String(c.categoryname).toLowerCase().indexOf(q) < 0) { return; }
      var used = Number(c.used);
      h += '<div class="cat-row" data-id="' + Number(c.documentcategoryid) + '">' +
        '<span class="cat-name">' + esc(c.categoryname) + '</span>' +
        '<span class="badge badge-secondary">' + used + ' in use</span>' +
        '<span class="cat-btns">' +
        '<button type="button" class="btn btn-primary btn-sm cat-edit" title="Rename" aria-label="Rename category"><i class="fas fa-edit"></i></button> ' +
        '<button type="button" class="btn btn-danger btn-sm cat-del"' + (used > 0 ? ' disabled title="In use by ' + used + ' document(s)"' : ' title="Delete"') + ' aria-label="Delete category"><i class="fas fa-trash"></i></button>' +
        '</span></div>';
    });
    $('#catRows').html(h || '<div class="text-muted p-2">No categories found.</div>');
  }
  function catLoad() {
    return $.ajax({ url: 'documents.php', type: 'POST', dataType: 'json', data: { action: 'catlist', csrf_token: CSRF } })
      .done(function (r) { if (r.success) { CATS = r.data; catDatalist(); catRender(); } });
  }
  function catPost(data) {
    data.csrf_token = CSRF;
    return $.ajax({ url: 'documents.php', type: 'POST', dataType: 'json', data: data })
      .done(function (r) {
        if (!r.success) { toastr.error(r.message); return; }
        toastr.success(r.message);
        catLoad();
        table.ajax.reload(null, false);
      })
      .fail(function (x) { toastr.error((x.responseJSON && x.responseJSON.message) || 'Request failed.'); });
  }
  function catById(el) {
    var id = Number($(el).closest('.cat-row').attr('data-id')), f = null;
    $.each(CATS, function (i, c) { if (Number(c.documentcategoryid) === id) { f = c; } });
    return f;
  }

  $('#btnCatManage').on('click', function () {
    var open = $('#catPanel').prop('hidden');
    $('#catPanel').prop('hidden', !open);
    if (open) { $('#catFilter').val(''); catLoad().done(function () { $('#catFilter').trigger('focus'); }); }
  });
  $('#catFilter').on('input', catRender).on('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
  $('#catRows').on('click', '.cat-edit', function () {
    var c = catById(this); if (!c) { return; }
    var n = window.prompt('Rename category:', c.categoryname);
    if (n === null) { return; }
    catPost({ action: 'catupdate', documentcategoryid: c.documentcategoryid, categoryname: $.trim(n) });
  });
  $('#catRows').on('click', '.cat-del', function () {
    var c = catById(this); if (!c) { return; }
    if (!window.confirm('Delete category "' + c.categoryname + '"?')) { return; }
    catPost({ action: 'catdelete', documentcategoryid: c.documentcategoryid });
  });
  $('#modal').on('show.bs.modal', function () { $('#catPanel').prop('hidden', true); catLoad(); });

  /* Sidebar (same behavior as dashboard.php) */
  var body = document.body, toggle = document.getElementById('toggle'), mq = window.matchMedia('(max-width: 768px)'), KEY = 'dt_sidebar';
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
  document.getElementById('backdrop').addEventListener('click', closeMobile);
  var onMq = function () { body.classList.remove('sidebar-open'); if (mq.matches) body.classList.remove('enlarged'); syncAria(); };
  if (mq.addEventListener) { mq.addEventListener('change', onMq); } else if (mq.addListener) { mq.addListener(onMq); }
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeMobile(); });
  syncAria();

  var subBtns = document.querySelectorAll('[data-sub]');
  function setSub(btn, open) {
    var panel = document.getElementById(btn.getAttribute('aria-controls'));
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (panel) { panel.classList.toggle('show', open); }
  }
  Array.prototype.forEach.call(subBtns, function (btn) {
    btn.addEventListener('click', function () {
      if (!mq.matches && body.classList.contains('enlarged')) { body.classList.remove('enlarged'); syncAria(); }
      var open = btn.getAttribute('aria-expanded') !== 'true';
      Array.prototype.forEach.call(subBtns, function (other) { setSub(other, false); });
      setSub(btn, open);
    });
  });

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