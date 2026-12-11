<?php

declare(strict_types=1);

/**
 * pages/farms.php
 * ---------------------------------------------------------------
 * Bushra Farming and Livestock: Farms (sidebar > Farms).
 *
 * Same shell as pages/livestock.php (topbar, sidebar, footer, CSS, DataTable).
 *
 * 3 tabs, each with its own card, Add button, rows, Add/Edit modal and Delete modal:
 *   Raw Materials  (prefix rm)  SAVES to the database (table `rawmaterials`):
 *                               add, edit, delete + Purchase Raw Materials
 *                               (tables `rawmaterialpurchases`, `rawmaterialpurchaseitems`, journal entry)
 *                               + Purchases (list, view / print / export, edit, delete), same as livestock.php Purchases
 *                               + Adjustments (table `rawmaterialadjustments`, journal entry): list, add, edit, delete
 *   Work in Process (prefix wp)   tab only, its Add button does not open yet
 *   Finished Goods (prefix fg)    tab only, its Add button does not open yet
 *
 * Raw material purchase journal (sourcetype 'rawmaterialpurchase'):
 *   Debit  each line's inventory account (grouped), Credit the paid-from account (paid part),
 *   Credit the payable account (unpaid part). All lines skipbalance = 0.
 *   Edit replaces the journal entry, Delete removes it.
 *
 * Raw material adjustment journal (sourcetype 'rawmaterialadjust'):
 *   Increase: Debit the inventory account, Credit the gain account (Revenue).
 *   Decrease: Debit the loss account (Expense), Credit the inventory account.
 *   A Decrease uses the current average cost and can never be above the available quantity.
 *   Edit replaces the journal entry, Delete removes it. No entry is written when the total is 0.
 *
 * LOGIN REQUIRED: signed-in user with the Farms permission (menu 13, submenu 1).
 * ---------------------------------------------------------------
 */

require_once __DIR__ . '/../db.php';

if (!defined('DT_ALLOW_CDN')) {
    define('DT_ALLOW_CDN', true);
}

const DT_LOGO_FILE = 'bushrofarmingandlivestocklogo.png';
const DT_LOGO_DIRS = ['uploads', 'assets', 'images'];
const FARM_CO_LOGO_RE = '#^uploads/company/[0-9a-f]{16}\.(png|jpg|webp)$#';

/* ================================================================
 * 1. HELPERS (same fallbacks as livestock.php)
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

function dt_n(): string
{
    return dt_e(dt_nonce());
}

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

function dt_icon(string $name): string
{
    static $paths = [
        'home'       => '<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>',
        'livestock'  => '<circle cx="5" cy="10" r="2"/><circle cx="9" cy="5" r="2"/><circle cx="15" cy="5" r="2"/><circle cx="19" cy="10" r="2"/><path d="M12 11c-3 0-6 3.5-6 6.5 0 2 1.5 2.5 3 2s2-.7 3-.7 2 .7 3 .7 3-.5 3-2.5c0-3-3-6-6-6z"/>',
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
 * 2. TAB DATA (fields). Raw Materials rows come from the database (section 4).
 * Field: [key (= rawmaterials column), label, type (text|number|money|date|select), options (select only), required, placeholder]
 * A row is a list of values in the same order as the fields.
 * ============================================================== */

$farmTabs = [
    'rm' => [
        'label' => 'Raw Materials', 'icon' => 'fa-seedling', 'title' => 'Raw Materials List', 'add' => 'Add Raw Material', 'noun' => 'Raw Material',
        'buttons' => [
            ['rmPurchase',    'btn-success',   'fa-shopping-cart', 'Purchase Raw Materials'],
            ['rmPurchases',   'btn-success',   'fa-list',          'Purchases'],
            ['rmAdjustments', 'btn-secondary', 'fa-sliders-h',     'Adjustments'],
        ],
        'fields' => [
            ['rawmaterialname', 'Raw Material Name', 'text', [], true, ''],
            ['unit', 'Unit', 'text', [], true, 'e.g. kg, litre, bag', 30],
        ],
        'rows' => [],
        'ids'  => [],
        // Table-only columns (not in the Add/Edit form): stock on hand and its purchase cost, from the view rawmaterialstock
        'hideCols'  => ['unit'],   // typed in the Add/Edit form, shown in the table beside the quantity (20 KG), not as its own column
        'extraCols' => ['Available Quantity', 'Unit Cost', 'Total Cost'],
        'extras'    => [],
    ],
    'wp' => [
        'label' => 'Work in Process', 'icon' => 'fa-tasks', 'title' => 'Work in Process List', 'add' => 'Add Work in Process', 'noun' => 'Work in Process',
        'fields' => [
            ['batch',    'Batch No',       'text',   [], true],
            ['product',  'Product',        'text',   [], true],
            ['started',  'Start Date',     'date',   [], true],
            ['qty',      'Quantity',       'number', [], true],
            ['cost',     'Cost So Far',    'money',  [], true],
            ['stage',    'Stage',          'select', ['Planned', 'Planting', 'Growing', 'Harvesting', 'Processing'], true],
        ],
        'rows' => [],
        'ids'  => [],
    ],
    'fg' => [
        'label' => 'Finished Goods', 'icon' => 'fa-box-open', 'title' => 'Finished Goods List', 'add' => 'Add Finished Good', 'noun' => 'Finished Good',
        'buttons' => [
            ['fgPurchase',    'btn-success',   'fa-shopping-cart',       'Purchase Finished Goods'],
            ['fgPurchases',   'btn-success',   'fa-list',                'Purchases'],
            ['fgSale',        'btn-info',      'fa-cash-register',       'Add New Sale'],
            ['fgSales',       'btn-info',      'fa-file-invoice-dollar', 'Sales'],
            ['fgQuotation',   'btn-secondary', 'fa-file-alt',            'Make Quotation'],
            ['fgQuotations',  'btn-secondary', 'fa-list-alt',            'Quotations'],
            ['fgAdjustments', 'btn-secondary', 'fa-sliders-h',           'Adjustments'],
        ],
        'fields' => [
            ['name',     'Name',           'text',   [], true],
            ['unit',     'Unit',           'select', ['kg', 'bag', 'litre', 'ton', 'piece', 'tray'], true],
            ['stock',    'Quantity On Hand', 'number', [], true],
            ['cost',     'Cost Each',      'money',  [], true],
            ['price',    'Price Each',     'money',  [], true],
            ['status',   'Status',         'select', ['Available', 'Reserved', 'Sold Out'], true],
        ],
        'rows' => [],
        'ids'  => [],
    ],
];

/** <option> list from an id => label array. */
function dt_rmp_opts(array $list, string $placeholder): string
{
    $html = '<option value="">' . dt_e($placeholder) . '</option>';
    foreach ($list as $id => $label) {
        $html .= '<option value="' . (int)$id . '">' . dt_e($label) . '</option>';
    }

    return $html;
}

/** <option> list of raw materials; each option carries its unit in data-unit. */
function dt_rmp_mat_opts(array $materials, array $units, string $placeholder): string
{
    $html = '<option value="">' . dt_e($placeholder) . '</option>';
    foreach ($materials as $id => $label) {
        $html .= '<option value="' . (int)$id . '" data-unit="' . dt_e($units[$id] ?? '') . '">' . dt_e($label) . '</option>';
    }

    return $html;
}

/** Quantity with up to 4 decimals, no trailing zeros: 20, 12.5, 0.25. */
function dt_qty(string|float|int $v): string
{
    $t = rtrim(rtrim(number_format((float)$v, 4, '.', ','), '0'), '.');

    return $t === '' ? '0' : $t;
}

/** Same as dt_qty but without the thousands separator, safe to put in a number input: 1200, 12.5, 0.25. */
function farm_qty_plain(string|float|int $v): string
{
    $t = rtrim(rtrim(number_format((float)$v, 4, '.', ''), '0'), '.');

    return $t === '' ? '0' : $t;
}

/** Display text of a cell by field type. */
function dt_cell(array $f, string $v): string
{
    return match ($f[2]) {
        'money'  => '$' . number_format((float)$v, 2),
        'number' => number_format((float)$v),
        default  => $v,
    };
}

/** Badge class of a status or stage text. */
function dt_status_cls(string $v): string
{
    return match ($v) {
        'In Stock', 'Available', 'Growing', 'Harvesting' => 'st-active',
        'Low Stock', 'Reserved', 'Planting', 'Processing' => 'st-soon',
        'Out of Stock', 'Sold Out'                        => 'st-expired',
        default                                           => 'st-inactive',
    };
}

/* ================================================================
 * 3. CSS (dashboard / livestock tokens and components)
 * ============================================================== */

function dt_app_css(): string
{
    return <<<'CSS'
:root {
    --brand-primary: #9d1d22; --brand-primary-dark: #7a1519; --brand-accent: #16a04a; --brand-accent-dark: #0f7a37;
    --text: #4a4f57; --heading: #2a1213; --muted: #6b727b; --line: #e9ecef; --surface: #f6f4f4;
    --warning: #9a5b00; --info: #1f5f99; --danger: #9d1d22; --topbar-h: 70px;
}
*, *::before, *::after { box-sizing: border-box; }
html { overflow-x: hidden; min-height: 100%; }
body {
    --side-w: 240px; --left-w: 240px; margin: 0; background: var(--surface); color: var(--text);
    font-family: 'Poppins', system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; font-size: 15px; line-height: 1.5;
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
.skip-link { position: fixed; top: 8px; left: 8px; z-index: 2000; padding: 10px 16px; background: var(--brand-accent-dark); color: #fff; font-weight: 500; transform: translateY(-200%); }
.skip-link:focus { transform: translateY(0); color: #fff; }

/* Topbar */
.topbar { position: fixed; top: 0; left: 0; right: 0; height: var(--topbar-h); z-index: 999; display: flex; }
.topbar-left { flex: none; width: var(--left-w); height: var(--topbar-h); background: #fff; border-right: 1px solid var(--line); display: flex; align-items: center; justify-content: center; transition: width .2s ease; }
.topbar-left a { display: flex; align-items: center; justify-content: center; height: 100%; width: 100%; padding: 0 8px; }
.topbar-left img { height: 46px; width: auto; max-width: 100%; object-fit: contain; display: block; }
.brand-text { font-weight: 600; font-size: 14px; line-height: 1.2; color: var(--brand-primary); text-align: center; }
body.enlarged .brand-text { display: none; }
.navbar-custom { flex: 1; min-width: 0; height: var(--topbar-h); display: flex; align-items: center; justify-content: space-between; background: #fff; padding: 0 12px 0 0; box-shadow: 0 2px 3px -2px rgba(0,0,0,.18); }
.menu-btn { border: 0; background: #fff; color: var(--brand-primary); cursor: pointer; height: 100%; width: 60px; display: grid; place-items: center; transition: color .15s ease, background-color .15s ease; }
.menu-btn .ico { width: 24px; height: 24px; }
.menu-btn:hover { color: var(--brand-accent-dark); background: var(--surface); }
.nav-user { position: relative; }
.nav-user-btn { display: flex; align-items: center; gap: 10px; border: 1px solid transparent; background: none; padding: 4px 8px; cursor: pointer; color: inherit; text-align: left; transition: background-color .15s ease, border-color .15s ease; }
.nav-user-btn:hover { background: var(--surface); border-color: var(--line); }
.avatar { width: 36px; height: 36px; background: var(--brand-primary); color: #fff; display: grid; place-items: center; font-weight: 600; font-size: 14px; flex: none; }
.user-name { max-width: 170px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 500; color: var(--heading); }
.chev { width: 14px; height: 14px; color: var(--muted); transition: transform .15s ease; }
.nav-user-btn[aria-expanded="true"] .chev { transform: rotate(180deg); }
.user-dropdown { display: none; position: absolute; right: 0; top: calc(100% + 10px); min-width: 230px; background: #fff; border: 1px solid rgba(0,0,0,.08); border-top: 3px solid var(--brand-accent); box-shadow: 0 8px 24px rgba(0,0,0,.14); padding: 6px 0; z-index: 1000; }
.user-dropdown.show { display: block; }
.user-head { padding: 8px 20px 10px; font-weight: 500; color: var(--heading); }
.dropdown-agency { font-size: 13.5px; font-weight: 400; color: var(--muted); }
.user-sep { height: 1px; background: var(--line); margin: 6px 0; }
.user-item { display: flex; align-items: center; gap: 10px; width: 100%; padding: 9px 20px; color: var(--text); background: none; border: 0; text-align: left; cursor: pointer; font-size: 15px; }
.user-item:hover { background: var(--surface); color: var(--brand-primary); }
.user-item.danger { color: var(--brand-primary); }
.user-item:disabled { opacity: .7; cursor: wait; }
.dropdown-form { margin: 0; }

/* Sidebar */
.side-menu { position: fixed; top: var(--topbar-h); bottom: 0; left: 0; width: 240px; background: #fff; border-right: 1px solid var(--line); overflow-y: auto; overflow-x: hidden; padding: 10px 0 30px; z-index: 10; transition: width .2s ease, transform .25s ease; }
.side-menu ul { list-style: none; margin: 0; padding: 0; }
.side-menu a { display: flex; align-items: center; gap: 12px; padding: 13px 20px; font-size: 15px; color: var(--text); border-left: 4px solid transparent; transition: color .15s ease, background-color .15s ease; }
.side-menu .ico { color: var(--brand-primary); }
.side-menu a:hover { color: var(--brand-primary); background: var(--surface); }
.side-menu a:focus-visible { outline: none; background: var(--surface); }
.side-menu a.active { color: var(--brand-primary); background: rgba(157,29,34,.08); font-weight: 600; }
.side-menu a span, .side-menu .nav-btn span { white-space: nowrap; }
.side-menu .nav-btn { display: flex; align-items: center; gap: 12px; width: 100%; padding: 13px 20px; font-size: 15px; text-align: left; color: var(--text); background: none; border: 0; border-left: 4px solid transparent; cursor: pointer; transition: color .15s ease, background-color .15s ease; }
.side-menu .nav-btn:hover, .side-menu .nav-btn[aria-expanded="true"] { color: var(--brand-primary); background: var(--surface); }
.side-menu .nav-btn:focus-visible { outline: none; background: var(--surface); }
.side-menu .nav-btn > .ico:last-child { margin-left: auto; width: 14px; height: 14px; color: var(--muted); transition: transform .15s ease; }
.side-menu .nav-btn[aria-expanded="true"] > .ico:last-child { transform: rotate(180deg); }
.side-menu .sub { display: none; background: var(--surface); }
.side-menu .sub.show { display: block; }
.side-menu .sub a { padding: 9px 20px 9px 56px; font-size: 14px; }
.backdrop { display: none; }

/* Content */
.content-page { margin-left: var(--side-w); min-height: 100vh; display: flex; flex-direction: column; transition: margin-left .2s ease; }
.content { flex: 1; min-width: 0; padding: var(--topbar-h) 20px 10px; }
.page-title-box { padding: 22px 0 18px; }
.page-title { font-size: 24px; line-height: 34px; }
.page-sub { color: var(--muted); }
.table-scroll { overflow-x: auto; }
.card { background: #fff; min-width: 0; border: 0; border-radius: 0; box-shadow: 0 -3px 31px 0 rgba(0,0,0,.04), 0 6px 20px 0 rgba(0,0,0,.03); }
.card-body { padding: 20px; }
.card-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 14px; }
.card-actions { display: flex; flex-wrap: wrap; gap: 8px; }
.header-title { font-size: 17px; font-weight: 600; color: var(--brand-primary); }

/* Tabs */
.farm-tabs { border-bottom: 2px solid var(--line); margin-bottom: 20px; flex-wrap: nowrap; overflow-x: auto; overflow-y: hidden; }
.farm-tabs .nav-link { border: 0; border-bottom: 3px solid transparent; border-radius: 0; color: var(--text); font-weight: 500; padding: 12px 20px; white-space: nowrap; margin-bottom: -2px; }
.farm-tabs .nav-link:hover { color: var(--brand-primary); background: var(--surface); }
.farm-tabs .nav-link.active { color: var(--brand-primary); background: #fff; border-bottom-color: var(--brand-primary); font-weight: 600; }
.farm-tabs .nav-link i { margin-right: 6px; color: var(--brand-primary); }

/* Buttons */
.btn { border-radius: 0; font-size: 14px; font-weight: 500; }
.btn-sm { font-size: 13px; }
.btn-primary { background: var(--brand-primary); border-color: var(--brand-primary); color: #fff; }
.btn-primary:hover, .btn-primary:focus { background: var(--brand-primary-dark); border-color: var(--brand-primary-dark); color: #fff; box-shadow: none; }
.btn-primary:disabled { background: var(--brand-primary); border-color: var(--brand-primary); color: #fff; opacity: .6; }
.btn-success { background: var(--brand-accent-dark); border-color: var(--brand-accent-dark); color: #fff; }
.btn-success:hover, .btn-success:focus { background: #0a5a28; border-color: #0a5a28; color: #fff; box-shadow: none; }
.btn-info { background: var(--info); border-color: var(--info); color: #fff; }
.btn-info:hover, .btn-info:focus { background: #174a78; border-color: #174a78; color: #fff; box-shadow: none; }
.btn-danger { background: var(--danger); border-color: var(--danger); color: #fff; }
.btn-danger:hover, .btn-danger:focus { background: var(--brand-primary-dark); border-color: var(--brand-primary-dark); color: #fff; box-shadow: none; }
.btn-secondary { background: #545b64; border-color: #545b64; color: #fff; }
.btn-secondary:hover, .btn-secondary:focus { background: #3f454c; border-color: #3f454c; color: #fff; box-shadow: none; }
.btn:disabled { opacity: .6; }
.act-btn { padding: 2px 8px; font-size: 13px; }
.btn:focus-visible { outline: 3px solid var(--brand-accent); outline-offset: 2px; box-shadow: none; }

/* Forms */
.form-control { height: 38px; padding: 6px 10px; font-size: 15px; color: var(--text); background: #fff; border: 1px solid var(--line); border-radius: 0; }
.form-control:focus { border-color: var(--brand-accent); box-shadow: 0 0 0 2px rgba(22,160,74,.35); outline: 0; color: var(--text); }
.form-control.is-invalid { border-color: var(--danger); background-image: none; padding-right: 10px; }
.form-control.is-invalid:focus { box-shadow: 0 0 0 2px rgba(157,29,34,.3); }
.invalid-feedback { color: var(--danger); font-size: 13px; font-weight: 500; }
label { color: var(--heading); font-weight: 500; font-size: 14px; }
label .req { color: var(--danger); }
.design-note { font-size: 13px; color: var(--muted); }
.helper-line { margin-top: 4px; font-size: 13px; color: var(--muted); }

/* Badges */
.badge { display: inline-block; padding: 2px 8px; font-size: 12.5px; font-weight: 600; line-height: 1.5; color: #fff; background: var(--muted); border-radius: 0; }
.badge.st-active { background: var(--brand-accent-dark); }
.badge.st-inactive { background: #6c757d; }
.badge.st-soon { background: var(--warning); }
.badge.st-expired { background: var(--danger); }

/* Modals */
.modal-content { border: 0; border-radius: 0; box-shadow: 0 8px 24px rgba(0,0,0,.25); }
.modal-header { background: var(--brand-primary); color: #fff; border-radius: 0; border-bottom: 0; padding: 10px 20px; }
.modal-header .modal-title { color: #fff; font-size: 16px; font-weight: 500; margin: 0; }
.modal-header .close { color: #fff; opacity: .9; text-shadow: none; }
.modal-header .close:hover { opacity: 1; color: #fff; }
.modal-footer { border-top: 1px solid var(--line); padding: 10px 20px; }
.modal-xl { max-width: min(1140px, 96vw); }

/* DataTable */
.farm-table { width: 100% !important; font-size: 14px; }
.farm-table thead th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); white-space: normal; font-weight: 600; }
.farm-table td { vertical-align: middle; padding: .5rem .4rem; }
.farm-table td:last-child { white-space: nowrap; font-size: 0; text-align: center; }
.farm-table td:last-child .act-btn { font-size: 13px; width: 28px; height: 28px; padding: 0; margin: 0 1px; display: inline-flex; align-items: center; justify-content: center; vertical-align: middle; }
.table-bordered, .table-bordered td, .table-bordered th { border-color: var(--line); }
.table-hover tbody tr:hover { background: rgba(22,160,74,.06); }
.dataTables_wrapper { font-size: 14px; }
.dataTables_wrapper .row { margin-left: 0; margin-right: 0; }
.dataTables_wrapper .row > [class*="col-"] { padding-left: 0; padding-right: 0; }
.dataTables_wrapper .dataTables_filter input, .dataTables_wrapper .dataTables_length select { height: 34px; border: 1px solid var(--line); border-radius: 0; padding: 0 8px; }
.dataTables_wrapper .dataTables_length select { width: auto; display: inline-block; }
.dataTables_wrapper .dataTables_filter input:focus, .dataTables_wrapper .dataTables_length select:focus { border-color: var(--brand-accent); outline: 0; box-shadow: 0 0 0 2px rgba(22,160,74,.35); }
.dataTables_wrapper .dataTables_filter input {
    padding-left: 34px; background-color: #fff; background-repeat: no-repeat; background-position: 10px center; background-size: 16px 16px;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%236b727b' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Ccircle cx='11' cy='11' r='8'/%3E%3Cline x1='21' y1='21' x2='16.65' y2='16.65'/%3E%3C/svg%3E");
}
.dt-top { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 16px; margin-bottom: .5rem; }
.dt-top .dataTables_length, .dt-top .dataTables_filter { margin: 0; }
.dt-btns { max-width: 100%; overflow-x: auto; }
.dt-top .dt-buttons.btn-group { flex-wrap: nowrap !important; }
.dt-buttons .btn { font-size: 13px; padding: 3px 10px; white-space: nowrap; }
.page-item .page-link { color: var(--brand-primary); border-radius: 0; border-color: var(--line); font-size: 14px; }
.page-item.active .page-link { background: var(--brand-primary); border-color: var(--brand-primary); color: #fff; }
.page-item.disabled .page-link { color: var(--muted); }
.page-link:hover { color: var(--brand-accent-dark); background: var(--surface); }
table.dataTable thead .sorting:before, table.dataTable thead .sorting:after { opacity: .3; }
.px60 { width: 60px; } .px120 { width: 120px; } .px140 { width: 140px; } .px220 { width: 220px; }
.farm-table th.px60 { width: 44px !important; }
.farm-table th.px-act { width: 80px !important; }

/* Purchases list modal (same look as livestock.php) */
#purchasesTable, #pvLinesTable, #adjustmentsTable { width: 100% !important; font-size: 14px; }
#purchasesTable thead th, #pvLinesTable thead th, #adjustmentsTable thead th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); white-space: normal; font-weight: 600; }
#purchasesTable td, #pvLinesTable td, #adjustmentsTable td { vertical-align: middle; padding: .5rem .4rem; }
#purchasesTable td:last-child, #adjustmentsTable td:last-child { white-space: nowrap; font-size: 0; text-align: center; }
#purchasesTable td:last-child .act-btn, #adjustmentsTable td:last-child .act-btn { font-size: 13px; width: 28px; height: 28px; padding: 0; margin: 0 1px; display: inline-flex; align-items: center; justify-content: center; vertical-align: middle; }
#purchasesTable th.px220 { width: 100px !important; }
#adjustmentsTable th.px-adj-act { width: 80px !important; }

/* Purchase view modal (also printed on A4) */
.lines-title { font-size: 15px; font-weight: 600; color: var(--brand-primary); }
.invoice-sheet { position: relative; overflow: hidden; background: #fff; color: var(--text); }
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
.inv-totals { margin-left: auto; width: 100%; max-width: 380px; font-size: 14px; }
.inv-row { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 4px 0; border-bottom: 1px solid var(--line); }
.inv-row.grand { font-weight: 600; color: var(--brand-primary); border-bottom: 2px solid var(--brand-primary); }
.modal-footer .inv-btns { margin-right: auto; max-width: 100%; }
.inv-btns .dt-buttons { flex-wrap: wrap; }

/* Toastr */
#toast-container > div { border-radius: 0; opacity: .97; box-shadow: 0 8px 24px rgba(0,0,0,.18); font-family: inherit; font-size: 14px; }
#toast-container > div:hover { box-shadow: 0 8px 24px rgba(0,0,0,.28); opacity: 1; }
.toast-success { background-color: var(--brand-accent-dark); }
.toast-error { background-color: var(--danger); }
.toast-warning { background-color: var(--warning); }
.toast-info { background-color: var(--info); }
.toast-progress { background-color: rgba(255,255,255,.55); opacity: 1; }
.toast-close-button { color: #fff; text-shadow: none; }

/* Footer, scroll to top */
.footer { border-top: 1px solid rgba(112,112,112,.2); text-align: center; padding: 19px 30px 20px; color: var(--muted); }
.scroll-to-top { position: fixed; right: 15px; bottom: 15px; display: none; width: 2.75rem; height: 2.75rem; text-align: center; color: #fff; background: var(--brand-primary); line-height: 2.75rem; z-index: 998; }
.scroll-to-top:hover { background: var(--brand-primary-dark); color: #fff; }

/* Responsive */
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
    body.sidebar-open .side-menu { transform: translateX(0); box-shadow: 4px 0 24px rgba(0,0,0,.18); }
    body.sidebar-open .backdrop { display: block; position: fixed; top: var(--topbar-h); right: 0; bottom: 0; left: 0; background: rgba(42,18,19,.5); z-index: 9; }
}
@media (max-width: 575px) { .user-name, .chev { display: none; } .inv-meta { grid-template-columns: 1fr; } .inv-title { text-align: left; } }
@media (max-width: 419px) { .topbar-left { display: none; } }
/* Purchase Raw Materials modal */
.rmp-section { font-size: 15px; font-weight: 600; color: var(--brand-primary); margin: 6px 0 8px; }
.rmp-lines { min-width: 980px; margin-bottom: 8px; }
.rmp-lines thead th { background: var(--surface); color: var(--heading); font-size: 13px; font-weight: 600; white-space: nowrap; }
.rmp-lines td { padding: .35rem; vertical-align: middle; }
.rmp-lines .rmp-mat, .rmp-lines .rmp-acc { min-width: 170px; }
.rmp-lines .rmp-qty, .rmp-lines .rmp-cost, .rmp-lines .rmp-total { min-width: 100px; text-align: right; }
.rmp-lines .rmp-exp { min-width: 140px; }
.rmp-lines .rmp-unit { min-width: 64px; justify-content: center; font-size: 13px; font-weight: 600; background: var(--surface); color: var(--brand-primary); border-radius: 0; }
.rmp-lines .rmp-qty { min-width: 90px; }
.rmp-lines .rmp-total, #rmp-total, #rmp-balance { background: var(--surface); font-weight: 600; text-align: right; }
.rmp-lines .act-btn { width: 28px; height: 28px; padding: 0; display: inline-flex; align-items: center; justify-content: center; }
#rmp-paid { text-align: right; }
.badge.rmp-dr { background: var(--info); }
.badge.rmp-cr { background: var(--warning); }
.rmp-journal { font-size: 14px; }
.rmp-journal thead th, .rmp-journal tfoot th { background: var(--surface); color: var(--heading); }
.rmp-journal .rmp-credit-name { padding-left: 32px; }
.input-group-append .btn { height: 38px; }
.input-group:has(> .is-invalid) ~ .invalid-feedback { display: block; }
.rmp-panel { background: var(--surface); border-left: 3px solid var(--brand-accent); padding: 12px 14px; margin-bottom: 1rem; }
.rmp-panel .form-group { margin-bottom: 8px; }
.rmp-panel-title { font-size: 14px; font-weight: 600; color: var(--brand-primary); margin-bottom: 8px; }
.rmp-balbox { background: var(--surface); border: 1px solid var(--line); padding: 6px 10px; margin-top: 6px; font-size: 13px; }
.rmp-balbox .rmp-balline { display: block; }

/* Adjustments modal */
.badge.adj-inc { background: var(--brand-accent-dark); }
.badge.adj-dec { background: var(--danger); }
#adj-total, #adj-cost[readonly] { background: var(--surface); font-weight: 600; }
#adj-quantity, #adj-cost, #adj-total { text-align: right; }
#modal-adj .rmp-unit { min-width: 64px; justify-content: center; font-size: 13px; font-weight: 600; background: var(--surface); color: var(--brand-primary); border-radius: 0; }
#adjInfo { margin: 0 0 1rem; }

@media (prefers-reduced-motion: reduce) { *, *::before, *::after { transition: none !important; } }

/* Print: only the open purchase (A4), without the shell, sidebar, buttons or other modals */
@media print {
    @page { size: A4; margin: 0; }
    * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    body.pview-open { background: #fff !important; overflow: visible !important; padding: 0 !important; display: block; }
    body.pview-open > *:not(#purchaseViewModal) { display: none !important; }
    body.pview-open #purchaseViewModal { position: static !important; display: block !important; overflow: visible !important; background: #fff; opacity: 1 !important; }
    body.pview-open #purchaseViewModal .modal-dialog { max-width: none !important; width: 100% !important; margin: 0 !important; height: auto !important; max-height: none !important; transform: none !important; }
    body.pview-open #purchaseViewModal .modal-content { border: 0; box-shadow: none; height: auto !important; max-height: none !important; overflow: visible !important; }
    body.pview-open #purchaseViewModal .modal-body { overflow: visible !important; padding: 12mm !important; }
    body.pview-open #purchaseViewModal .modal-header,
    body.pview-open #purchaseViewModal .modal-footer,
    body.pview-open #purchaseViewModal .no-print { display: none !important; }
    body.pview-open #purchaseViewModal .table-scroll { overflow: visible !important; }
    body.pview-open #purchaseViewModal tr { page-break-inside: avoid; }
    body.pview-open #purchaseViewModal .invoice-sheet { overflow: visible; }
    body.pview-open #purchaseViewModal .inv-watermark { position: fixed; }
}
CSS;
}

/* ================================================================
 * 4. REQUEST FLOW (login + permission 13-1, same as livestock.php)
 * ============================================================== */

dt_security_headers();

dt_require_login();
dt_require_permission(13, 1);

/* ===== Backend: raw materials, raw material purchases, adjustments, quick add supplier, supplier balance ===== */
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
        $expected = $_SESSION['csrf_token'] ?? '';

        return is_string($token) && is_string($expected) && $expected !== '' && hash_equals($expected, $token);
    }
}

/** A problem the user can fix: shown as a message, never a server error. $field = input to highlight. */
final class FarmFail extends RuntimeException
{
    public function __construct(string $message, public readonly string $field = 'name')
    {
        parent::__construct($message);
    }
}

function farm_reply(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Run $fn inside one transaction (rolled back on any error). */
function farm_run(PDO $pdo, callable $fn): mixed
{
    $pdo->beginTransaction();
    try {
        $result = $fn();
        $pdo->commit();

        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function farm_log(PDO $pdo, string $action, string $text): void
{
    $user = (int)($_SESSION['userid'] ?? $_SESSION['user_id'] ?? 0);
    $pdo->prepare('INSERT INTO activitylogs (userid, action, description, activitydate) VALUES (:u, :a, :d, NOW())')
        ->execute(['u' => $user ?: null, 'a' => $action, 'd' => mb_substr($text, 0, 255)]);
}

/** Insert one row and its activity log in one transaction. */
function farm_insert(PDO $pdo, string $sql, array $params, string $log): int
{
    return (int)farm_run($pdo, static function () use ($pdo, $sql, $params, $log): int {
        $pdo->prepare($sql)->execute($params);
        $id = (int)$pdo->lastInsertId();
        farm_log($pdo, 'Add', $log);

        return $id;
    });
}

function farm_cents(string|int|float|null $v): int
{
    return (int)round((float)$v * 100);
}

function farm_money(int $cents): string
{
    return number_format($cents / 100, 2, '.', '');
}

/** Decimal text from the database with exactly 2 decimals and no thousands separator. */
function farm_dec(string|int|float|null $v): string
{
    return number_format((float)$v, 2, '.', '');
}

function farm_valid_date(string $v): bool
{
    $d = DateTime::createFromFormat('Y-m-d', $v);

    return $d !== false && $d->format('Y-m-d') === $v;
}

/** Paid / Partial / Unpaid from the total and paid amounts in cents. */
function farm_status(int $totalCents, int $paidCents): string
{
    $due = max(0, $totalCents - $paidCents);

    return $due <= 0 ? 'Paid' : ($paidCents > 0 ? 'Partial' : 'Unpaid');
}

/** Account balance in cents, same formula as chartofaccounts.php / investments.php. */
function farm_balance(PDO $pdo, int $id): int
{
    $st = $pdo->prepare('SELECT COALESCE(SUM(debit - credit), 0) FROM journallines WHERE accountid = :a AND skipbalance = 0');
    $st->execute(['a' => $id]);
    $total = (float)$st->fetchColumn();
    foreach ([['receipts', 'accountid', 1], ['customerdeposits', 'accountid', 1], ['payments', 'accountid', -1],
        ['accounttransfers', 'toaccountid', 1], ['accounttransfers', 'fromaccountid', -1], ['expenses', 'paidfromaccountid', -1],
        ['salerefunds', 'accountid', -1], ['customerdepositrefunds', 'accountid', -1]] as [$t, $c, $sign]) {
        try {
            $st = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM $t WHERE $c = :a");
            $st->execute(['a' => $id]);
            $total += $sign * (float)$st->fetchColumn();
        } catch (PDOException $e) {
            if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
                throw $e;
            }
        }
    }

    return (int)round($total * 100);
}

/**
 * Accounts the forms can use (ON, no sub-accounts):
 * inventory = Assets with "inventory" in the name, paidfrom = other Assets (cash and bank), payable = Liability accounts,
 * loss = Expense accounts (raw material Decrease adjustment), gain = Revenue accounts except receivables (Increase adjustment).
 * An account whose dropdownroles lists inventory / paidfrom / payable / loss / gain is also accepted.
 */
function farm_accounts(PDO $pdo): array
{
    $rows = $pdo->query("SELECT a.accountid, a.accountname, a.accounttype, a.accountrole, a.dropdownroles FROM accounts a
        WHERE a.status = 'ON' AND a.accounttype IN ('Assets', 'Liability', 'Expense', 'Revenue')
          AND NOT EXISTS (SELECT 1 FROM accounts c WHERE c.parentaccountid = a.accountid) ORDER BY a.code")->fetchAll(PDO::FETCH_ASSOC);
    $out = ['inventory' => [], 'paidfrom' => [], 'payable' => [], 'loss' => [], 'gain' => []];
    foreach ($rows as $r) {
        $id    = (int)$r['accountid'];
        $name  = (string)$r['accountname'];
        $roles = array_map('trim', explode(',', strtolower((string)$r['dropdownroles'])));
        if ($r['accounttype'] === 'Assets') {
            if (in_array('inventory', $roles, true) || preg_match('/inventory/i', $name)) {
                $out['inventory'][$id] = $name;
            } elseif (in_array('paidfrom', $roles, true) || (!$r['accountrole'] && !preg_match('/receivable|invest/i', $name))) {
                $out['paidfrom'][$id] = $name;
            }
        } elseif ($r['accounttype'] === 'Liability') {
            if (in_array('payable', $roles, true) || !preg_match('/deposit/i', $name)) {
                $out['payable'][$id] = $name;
            }
        } elseif ($r['accounttype'] === 'Expense') {
            if (in_array('loss', $roles, true) || !$r['accountrole']) {
                $out['loss'][$id] = $name;
            }
        } else {
            if (in_array('gain', $roles, true) || (!$r['accountrole'] && !preg_match('/receivable/i', $name))) {
                $out['gain'][$id] = $name;
            }
        }
    }

    return $out;
}

/**
 * Supplier balance: same rule as livestock.php, plus raw material purchases.
 * $excludeRawPurchase = raw material purchase being edited (not counted), 0 for none.
 */
function farm_supplier_position(PDO $pdo, int $id, int $excludeRawPurchase = 0): array
{
    $partial = false;
    $read = static function (string $sql, array $extra = []) use ($pdo, $id, &$partial): array {
        try {
            $st = $pdo->prepare($sql);
            $st->execute(['s' => $id] + $extra);

            return $st->fetch(PDO::FETCH_NUM) ?: [0, 0];
        } catch (PDOException $e) {
            if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
                throw $e;
            }
            error_log('[farms supplier balance] ' . $e->getMessage());
            $partial = true;

            return [0, 0];
        }
    };

    $sources = [
        ["SELECT p.totalamount AS total, p.paidamount + COALESCE((SELECT SUM(y.amount) FROM payments y
                 WHERE y.purchaseid = p.purchaseid AND (y.note IS NULL OR y.note <> 'Paid with purchase')), 0) AS paid
           FROM purchases p WHERE p.supplierid = :s", []],
        ['SELECT totalamount AS total, paidamount AS paid FROM rawmaterialpurchases WHERE supplierid = :s AND rawmaterialpurchaseid <> :x', ['x' => $excludeRawPurchase]],
    ];

    $due = 0;
    $credit = 0;
    foreach ($sources as [$source, $extra]) {
        [$d, $c] = $read("SELECT COALESCE(SUM(GREATEST(x.total - x.paid, 0)), 0), COALESCE(SUM(GREATEST(x.paid - x.total, 0)), 0) FROM ({$source}) x", $extra);
        $due    += (int)round((float)$d * 100);
        $credit += (int)round((float)$c * 100);
    }
    [$a] = $read('SELECT COALESCE(SUM(amount), 0), 0 FROM payments WHERE supplierid = :s AND (purchaseid IS NULL OR purchaseid = 0)');
    $advance = (int)round((float)$a * 100);

    $receivable = $credit + $advance;
    $net        = $due - $receivable;
    $money      = static fn (int $cents): string => '$' . number_format($cents / 100, 2);

    return [
        'payable'    => $money($due),
        'receivable' => $money($receivable),
        'advance'    => $money($advance),
        'amount'     => $money(abs($net)),
        'status'     => $net > 0 ? 'Payable' : ($net < 0 ? 'Receivable' : 'Settled'),
        'partial'    => $partial,
    ];
}

function farm_supplier_position_action(PDO $pdo): array
{
    $id = max(0, (int)($_POST['supplierid'] ?? 0));
    $st = $pdo->prepare('SELECT COUNT(*) FROM suppliers WHERE supplierid = :s');
    $st->execute(['s' => $id]);
    if ((int)$st->fetchColumn() === 0) {
        throw new FarmFail('The selected supplier does not exist.', 'supplierid');
    }

    return ['success' => true, 'data' => farm_supplier_position($pdo, $id, max(0, (int)($_POST['purchaseid'] ?? 0)))];
}

function farm_supplier_save(PDO $pdo): array
{
    $name    = trim((string)($_POST['name'] ?? ''));
    $contact = trim((string)($_POST['contact'] ?? ''));
    $address = trim((string)($_POST['address'] ?? ''));
    if ($name === '' || mb_strlen($name) > 150) {
        throw new FarmFail('Supplier name is required (maximum 150 characters).');
    }
    if (strcasecmp($name, 'None') === 0) {
        throw new FarmFail('The name "None" is reserved. Choose another name.');
    }
    if (mb_strlen($contact) > 50) {
        throw new FarmFail('Contact is too long (maximum 50 characters).', 'contact');
    }
    if (mb_strlen($address) > 255) {
        throw new FarmFail('Address is too long (maximum 255 characters).', 'address');
    }
    $id = farm_insert(
        $pdo,
        'INSERT INTO suppliers (name, contact, address) VALUES (:n, :c, :a)',
        ['n' => $name, 'c' => $contact === '' ? null : $contact, 'a' => $address === '' ? null : $address],
        'Supplier added: ' . $name
    );

    return ['success' => true, 'message' => 'Supplier added successfully.', 'id' => $id, 'name' => $name];
}

/** Add (id = 0) or rename (id > 0) one raw material. */
function farm_material_save(PDO $pdo): array
{
    $id   = max(0, (int)($_POST['id'] ?? 0));
    $name = trim((string)($_POST['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 150) {
        throw new FarmFail('Raw material name is required (maximum 150 characters).');
    }
    $unit = trim((string)($_POST['unit'] ?? ''));
    if ($unit === '' || mb_strlen($unit) > 30) {
        throw new FarmFail('Unit is required (maximum 30 characters), for example kg, litre or bag.', 'unit');
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM rawmaterials WHERE LOWER(rawmaterialname) = LOWER(:n) AND rawmaterialid <> :i');
    $st->execute(['n' => $name, 'i' => $id]);
    if ((int)$st->fetchColumn() > 0) {
        throw new FarmFail('A raw material named "' . $name . '" already exists.');
    }

    if ($id === 0) {
        $newId = farm_insert($pdo, 'INSERT INTO rawmaterials (rawmaterialname, unit) VALUES (:n, :u)', ['n' => $name, 'u' => $unit], 'Raw material added: ' . $name . ' (' . $unit . ')');

        return ['success' => true, 'message' => 'Raw material added successfully.', 'id' => $newId, 'name' => $name, 'unit' => $unit];
    }

    farm_run($pdo, static function () use ($pdo, $id, $name, $unit): void {
        $st = $pdo->prepare('SELECT rawmaterialname FROM rawmaterials WHERE rawmaterialid = :i FOR UPDATE');
        $st->execute(['i' => $id]);
        $old = $st->fetchColumn();
        if ($old === false) {
            throw new FarmFail('Raw material not found. Refresh the page.');
        }
        $pdo->prepare('UPDATE rawmaterials SET rawmaterialname = :n, unit = :u WHERE rawmaterialid = :i')->execute(['n' => $name, 'u' => $unit, 'i' => $id]);
        farm_log($pdo, 'Update', 'Raw material updated: ' . $old . ' -> ' . $name);
    });

    return ['success' => true, 'message' => 'Raw material updated successfully.', 'id' => $id, 'name' => $name, 'unit' => $unit];
}

function farm_material_delete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    try {
        farm_run($pdo, static function () use ($pdo, $id): void {
            $st = $pdo->prepare('SELECT rawmaterialname FROM rawmaterials WHERE rawmaterialid = :i FOR UPDATE');
            $st->execute(['i' => $id]);
            $name = $st->fetchColumn();
            if ($name === false) {
                throw new FarmFail('Raw material not found. Refresh the page.');
            }
            $st = $pdo->prepare('SELECT COUNT(*) FROM rawmaterialpurchaseitems WHERE rawmaterialid = :i');
            $st->execute(['i' => $id]);
            $used = (int)$st->fetchColumn();
            if ($used > 0) {
                throw new FarmFail('Cannot delete "' . $name . '": it is used in ' . $used . ' purchase line(s).');
            }
            $st = $pdo->prepare('SELECT COUNT(*) FROM rawmaterialadjustments WHERE rawmaterialid = :i');
            $st->execute(['i' => $id]);
            $adjusted = (int)$st->fetchColumn();
            if ($adjusted > 0) {
                throw new FarmFail('Cannot delete "' . $name . '": it has ' . $adjusted . ' stock adjustment(s).');
            }
            $pdo->prepare('DELETE FROM rawmaterials WHERE rawmaterialid = :i')->execute(['i' => $id]);
            farm_log($pdo, 'Delete', 'Raw material deleted: ' . $name);
        });
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            throw new FarmFail('This raw material is in use and cannot be deleted.');
        }
        throw $e;
    }

    return ['success' => true, 'message' => 'Raw material deleted successfully.'];
}

/**
 * Stock of one raw material from the view rawmaterialstock: unit, available quantity, stock value, average cost.
 * $excludeAdj = adjustment of this raw material that is ignored (the one being edited or deleted), 0 for none.
 * $lock = lock the raw material row first (inside a transaction).
 */
function farm_stock(PDO $pdo, int $materialId, int $excludeAdj = 0, bool $lock = false): array
{
    if ($lock) {
        $st = $pdo->prepare('SELECT rawmaterialid FROM rawmaterials WHERE rawmaterialid = :i FOR UPDATE');
        $st->execute(['i' => $materialId]);
        if ($st->fetchColumn() === false) {
            throw new FarmFail('The selected raw material does not exist.', 'adj-material');
        }
    }
    $st = $pdo->prepare('SELECT unit, availablequantity, purchasecost FROM rawmaterialstock WHERE rawmaterialid = :i');
    $st->execute(['i' => $materialId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        throw new FarmFail('The selected raw material does not exist.', 'adj-material');
    }
    $qty  = (float)$row['availablequantity'];
    $cost = (float)$row['purchasecost'];

    if ($excludeAdj > 0) {
        $st = $pdo->prepare('SELECT adjustmenttype, quantity, totalcost FROM rawmaterialadjustments WHERE rawmaterialadjustmentid = :a AND rawmaterialid = :m');
        $st->execute(['a' => $excludeAdj, 'm' => $materialId]);
        $old = $st->fetch(PDO::FETCH_ASSOC);
        if ($old !== false) {
            $sign  = $old['adjustmenttype'] === 'Increase' ? 1 : -1;
            $qty  -= $sign * (float)$old['quantity'];
            $cost -= $sign * (float)$old['totalcost'];
        }
    }
    $qty  = round($qty, 4);
    $cost = round($cost, 2);

    return ['unit' => (string)$row['unit'], 'qty' => $qty, 'cost' => $cost, 'avg' => $qty > 0 ? round($cost / $qty, 2) : 0.0];
}

/** After a change inside a transaction: none of these raw materials may be left with negative stock (the change is rolled back if so). */
function farm_check_stock(PDO $pdo, array $materialIds): void
{
    foreach (array_unique(array_filter(array_map('intval', $materialIds))) as $m) {
        $st = $pdo->prepare('SELECT rawmaterialname, unit, availablequantity FROM rawmaterialstock WHERE rawmaterialid = :i');
        $st->execute(['i' => $m]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row !== false && (float)$row['availablequantity'] < -0.00005) {
            throw new FarmFail('This change would leave "' . $row['rawmaterialname'] . '" with negative stock (' . dt_qty($row['availablequantity']) . ' ' . $row['unit'] . '). Other records already use this stock.', '');
        }
    }
}

/** Read and validate the posted raw material purchase (new or edit). Totals are computed here, never trusted from the browser. */
function farm_purchase_input(PDO $pdo): array
{
    $supplierId = max(0, (int)($_POST['supplierid'] ?? 0));
    $date       = trim((string)($_POST['purchasedate'] ?? ''));
    $reference  = trim((string)($_POST['reference'] ?? ''));
    $note       = trim((string)($_POST['note'] ?? ''));
    $paidRaw    = trim((string)($_POST['paidamount'] ?? ''));
    $paidRaw    = $paidRaw === '' ? '0' : $paidRaw;
    $paidFrom   = (int)($_POST['paidfromaccountid'] ?? 0);
    $payable    = (int)($_POST['payableaccountid'] ?? 0);
    $items      = json_decode((string)($_POST['items'] ?? ''), true);

    if ($supplierId === 0) {
        throw new FarmFail('Supplier is required.', 'rmp-supplier');
    }
    if (!farm_valid_date($date)) {
        throw new FarmFail('A valid purchase date is required.', 'rmp-date');
    }
    if (mb_strlen($reference) > 50) {
        throw new FarmFail('Reference is too long (maximum 50 characters).', 'rmp-reference');
    }
    if (mb_strlen($note) > 255) {
        throw new FarmFail('Note is too long (maximum 255 characters).', 'rmp-note');
    }
    if (!is_array($items) || $items === [] || count($items) > 100) {
        throw new FarmFail('Add at least one item (maximum 100 items).');
    }

    $materialSet = array_flip(array_map('intval', $pdo->query('SELECT rawmaterialid FROM rawmaterials')->fetchAll(PDO::FETCH_COLUMN)));
    $accounts    = farm_accounts($pdo);
    $lines       = [];
    $debits      = [];
    $totalCents  = 0;

    foreach (array_values($items) as $i => $it) {
        $n = $i + 1;
        if (!is_array($it)) {
            throw new FarmFail("Item $n is not valid.");
        }
        $mat  = (int)($it['rawmaterialid'] ?? 0);
        $qty  = trim((string)($it['quantity'] ?? ''));
        $cost = trim((string)($it['costeach'] ?? ''));
        $exp  = trim((string)($it['expiredate'] ?? ''));
        $acc  = (int)($it['debitaccountid'] ?? 0);

        if (!isset($materialSet[$mat])) {
            throw new FarmFail("Item $n: select a raw material.");
        }
        if (!preg_match('/^\d{1,6}(\.\d{1,4})?$/D', $qty) || (float)$qty <= 0) {
            throw new FarmFail("Item $n: quantity must be above 0 (up to 4 decimals).");
        }
        if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/D', $cost)) {
            throw new FarmFail("Item $n: cost each must be 0 or more (up to 2 decimals).");
        }
        if ($exp !== '' && !farm_valid_date($exp)) {
            throw new FarmFail("Item $n: the expire date is not valid.");
        }
        if (!isset($accounts['inventory'][$acc])) {
            throw new FarmFail("Item $n: select an inventory account.");
        }
        $lineCents = (int)round(((float)$qty * (float)$cost + 1e-9) * 100);
        if ($lineCents > 99999999999) {
            throw new FarmFail("Item $n: the total cost is too large.");
        }
        $lines[]      = ['mat' => $mat, 'qty' => $qty, 'cost' => $cost, 'total' => $lineCents, 'exp' => $exp === '' ? null : $exp, 'acc' => $acc];
        $debits[$acc] = ($debits[$acc] ?? 0) + $lineCents;
        $totalCents  += $lineCents;
    }

    if ($totalCents <= 0) {
        throw new FarmFail('The purchase total must be above 0.');
    }
    if ($totalCents > 99999999999) {
        throw new FarmFail('The purchase total is too large.');
    }
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/D', $paidRaw)) {
        throw new FarmFail('Paid Amount must be 0 or more with up to 2 decimals.', 'rmp-paid');
    }
    $paidCents = farm_cents($paidRaw);
    if ($paidCents > $totalCents) {
        throw new FarmFail('Paid Amount cannot be above the Total Amount.', 'rmp-paid');
    }
    $unpaidCents = $totalCents - $paidCents;
    if ($paidCents > 0 && !isset($accounts['paidfrom'][$paidFrom])) {
        throw new FarmFail('Select the account the payment came from.', 'rmp-paidfrom');
    }
    if ($unpaidCents > 0 && !isset($accounts['payable'][$payable])) {
        throw new FarmFail('Select the payable account for the unpaid part.', 'rmp-payable');
    }

    return [
        'supplierId'  => $supplierId, 'date' => $date, 'reference' => $reference, 'note' => $note,
        'lines'       => $lines, 'debits' => $debits,
        'totalCents'  => $totalCents, 'paidCents' => $paidCents, 'unpaidCents' => $unpaidCents,
        'paidFromId'  => $paidCents > 0 ? $paidFrom : null,
        'payableId'   => $unpaidCents > 0 ? $payable : null,
    ];
}

/** Remove the journal entry (and its lines) of one source record ($type = sourcetype: purchase or adjustment). */
function farm_journal_delete(PDO $pdo, int $sourceId, string $type = 'rawmaterialpurchase'): void
{
    $pdo->prepare('DELETE l FROM journallines l INNER JOIN journalentries e ON e.journalentryid = l.journalentryid
        WHERE e.sourcetype = :t AND e.sourceid = :s')->execute(['t' => $type, 's' => $sourceId]);
    $pdo->prepare('DELETE FROM journalentries WHERE sourcetype = :t AND sourceid = :s')->execute(['t' => $type, 's' => $sourceId]);
}

/**
 * Write one raw material purchase: purchase row, its lines and its journal entry, in one transaction.
 * $editId = 0 creates a new purchase; $editId > 0 replaces the lines and the journal entry of that purchase.
 */
function farm_purchase_write(PDO $pdo, array $d, int $editId): int
{
    return (int)farm_run($pdo, static function () use ($pdo, $d, $editId): int {
        $st = $pdo->prepare("SELECT name FROM suppliers WHERE supplierid = :s AND LOWER(name) <> 'none' FOR UPDATE");
        $st->execute(['s' => $d['supplierId']]);
        $supplier = $st->fetchColumn();
        if ($supplier === false) {
            throw new FarmFail('The selected supplier does not exist.', 'rmp-supplier');
        }

        $header = [
            's' => $d['supplierId'], 'd' => $d['date'], 'r' => $d['reference'] === '' ? null : $d['reference'], 't' => farm_money($d['totalCents']),
            'p' => farm_money($d['paidCents']), 'f' => $d['paidFromId'], 'y' => $d['payableId'], 'n' => $d['note'] === '' ? null : $d['note'],
        ];

        $oldMaterials = [];
        if ($editId > 0) {
            $st = $pdo->prepare('SELECT rawmaterialpurchaseid FROM rawmaterialpurchases WHERE rawmaterialpurchaseid = :i FOR UPDATE');
            $st->execute(['i' => $editId]);
            if ($st->fetchColumn() === false) {
                throw new FarmFail('Purchase not found. Refresh the page.', '');
            }
            $st = $pdo->prepare('SELECT DISTINCT rawmaterialid FROM rawmaterialpurchaseitems WHERE rawmaterialpurchaseid = :i');
            $st->execute(['i' => $editId]);
            $oldMaterials = $st->fetchAll(PDO::FETCH_COLUMN);
            $pdo->prepare('UPDATE rawmaterialpurchases SET supplierid = :s, purchasedate = :d, reference = :r, totalamount = :t, paidamount = :p,
                paidfromaccountid = :f, payableaccountid = :y, note = :n WHERE rawmaterialpurchaseid = :i')->execute($header + ['i' => $editId]);
            $pdo->prepare('DELETE FROM rawmaterialpurchaseitems WHERE rawmaterialpurchaseid = :i')->execute(['i' => $editId]);
            farm_journal_delete($pdo, $editId);
            $id = $editId;
        } else {
            $pdo->prepare('INSERT INTO rawmaterialpurchases (supplierid, purchasedate, reference, totalamount, paidamount, paidfromaccountid, payableaccountid, note)
                VALUES (:s, :d, :r, :t, :p, :f, :y, :n)')->execute($header);
            $id = (int)$pdo->lastInsertId();
        }

        $item = $pdo->prepare('INSERT INTO rawmaterialpurchaseitems (rawmaterialpurchaseid, rawmaterialid, quantity, costeach, totalcost, expiredate, debitaccountid)
            VALUES (:p, :m, :q, :c, :t, :e, :a)');
        foreach ($d['lines'] as $l) {
            $item->execute(['p' => $id, 'm' => $l['mat'], 'q' => $l['qty'], 'c' => $l['cost'], 't' => farm_money($l['total']), 'e' => $l['exp'], 'a' => $l['acc']]);
        }

        // Journal: Debit inventory accounts, Credit paid-from (paid part), Credit payable (unpaid part).
        $pdo->prepare('INSERT INTO journalentries (entrydate, sourcetype, sourceid, description, totalamount) VALUES (:d, :t, :s, :x, :a)')->execute([
            'd' => $d['date'], 't' => 'rawmaterialpurchase', 's' => $id,
            'x' => mb_substr("Raw material purchase #$id $supplier", 0, 255), 'a' => farm_money($d['totalCents']),
        ]);
        $entry = (int)$pdo->lastInsertId();
        $line  = $pdo->prepare('INSERT INTO journallines (journalentryid, accountid, debit, credit, skipbalance) VALUES (:j, :a, :dr, :cr, 0)');
        foreach ($d['debits'] as $account => $cents) {
            $line->execute(['j' => $entry, 'a' => $account, 'dr' => farm_money($cents), 'cr' => '0.00']);
        }
        if ($d['paidCents'] > 0) {
            $line->execute(['j' => $entry, 'a' => $d['paidFromId'], 'dr' => '0.00', 'cr' => farm_money($d['paidCents'])]);
        }
        if ($d['unpaidCents'] > 0) {
            $line->execute(['j' => $entry, 'a' => $d['payableId'], 'dr' => '0.00', 'cr' => farm_money($d['unpaidCents'])]);
        }

        if ($d['paidCents'] > 0) {
            $pdo->prepare('SELECT accountid FROM accounts WHERE accountid = :a FOR UPDATE')->execute(['a' => $d['paidFromId']]);
            if (farm_balance($pdo, (int)$d['paidFromId']) < 0) {
                throw new FarmFail('Not enough money in the paid-from account.', 'rmp-paidfrom');
            }
        }

        // An edit that lowers or moves a quantity must not leave stock below what later adjustments already removed
        farm_check_stock($pdo, array_merge($oldMaterials, array_column($d['lines'], 'mat')));

        farm_log($pdo, $editId > 0 ? 'Update' : 'Add', ($editId > 0 ? 'Raw material purchase updated' : 'Raw material purchase added') . ": #$id from $supplier");

        return $id;
    });
}

/** Save one NEW raw material purchase. */
function farm_purchase_save(PDO $pdo): array
{
    $id = farm_purchase_write($pdo, farm_purchase_input($pdo), 0);

    return ['success' => true, 'message' => 'Raw material purchase #' . $id . ' saved successfully.', 'id' => $id];
}

/** Update one existing raw material purchase (lines and journal entry are replaced). */
function farm_purchase_update(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    if ($id === 0) {
        throw new FarmFail('Purchase not found. Refresh the page.', '');
    }
    farm_purchase_write($pdo, farm_purchase_input($pdo), $id);

    return ['success' => true, 'message' => 'Raw material purchase #' . $id . ' updated successfully.', 'id' => $id];
}

/** Purchases list: every raw material purchase, newest first. */
function farm_purchases_list(PDO $pdo): array
{
    $rows = $pdo->query('SELECT p.rawmaterialpurchaseid AS id, p.purchasedate, COALESCE(s.name, \'\') AS suppliername, COALESCE(p.reference, \'\') AS reference,
            p.totalamount, p.paidamount
        FROM rawmaterialpurchases p LEFT JOIN suppliers s ON s.supplierid = p.supplierid
        ORDER BY p.purchasedate DESC, p.rawmaterialpurchaseid DESC')->fetchAll(PDO::FETCH_ASSOC);

    $out = [];
    foreach ($rows as $r) {
        $total = farm_cents($r['totalamount']);
        $paid  = farm_cents($r['paidamount']);
        $out[] = [
            'id'           => (int)$r['id'],
            'purchasedate' => (string)$r['purchasedate'],
            'suppliername' => (string)$r['suppliername'],
            'reference'    => (string)$r['reference'],
            'total'        => farm_money($total),
            'paid'         => farm_money($paid),
            'balance'      => farm_money(max(0, $total - $paid)),
            'status'       => farm_status($total, $paid),
        ];
    }

    return ['success' => true, 'data' => $out];
}

/** One purchase with its lines, for the view / print modal. */
function farm_purchase_get(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    $st = $pdo->prepare('SELECT p.rawmaterialpurchaseid AS id, p.purchasedate, p.reference, p.note, p.totalamount, p.paidamount,
            COALESCE(s.name, \'\') AS suppliername, COALESCE(fa.accountname, \'\') AS paidfromname, COALESCE(pa.accountname, \'\') AS payablename
        FROM rawmaterialpurchases p
        LEFT JOIN suppliers s ON s.supplierid = p.supplierid
        LEFT JOIN accounts fa ON fa.accountid = p.paidfromaccountid
        LEFT JOIN accounts pa ON pa.accountid = p.payableaccountid
        WHERE p.rawmaterialpurchaseid = :i');
    $st->execute(['i' => $id]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if ($p === false) {
        throw new FarmFail('Purchase not found. Refresh the page.', '');
    }

    $st = $pdo->prepare('SELECT i.quantity, i.costeach, i.totalcost, i.expiredate, COALESCE(m.rawmaterialname, \'\') AS name, COALESCE(m.unit, \'\') AS unit,
            COALESCE(a.accountname, \'\') AS accountname
        FROM rawmaterialpurchaseitems i
        LEFT JOIN rawmaterials m ON m.rawmaterialid = i.rawmaterialid
        LEFT JOIN accounts a ON a.accountid = i.debitaccountid
        WHERE i.rawmaterialpurchaseid = :i ORDER BY i.rawmaterialpurchaseitemid');
    $st->execute(['i' => $id]);
    $lines = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $lines[] = [
            'name'      => (string)$l['name'],
            'unit'      => (string)$l['unit'],
            'quantity'  => dt_qty($l['quantity']),
            'costeach'  => farm_dec($l['costeach']),
            'totalcost' => farm_dec($l['totalcost']),
            'expiredate' => (string)($l['expiredate'] ?? ''),
            'account'   => (string)$l['accountname'],
        ];
    }

    $total = farm_cents($p['totalamount']);
    $paid  = farm_cents($p['paidamount']);

    return ['success' => true, 'data' => [
        'purchase' => [
            'id'           => (int)$p['id'],
            'purchasedate' => (string)$p['purchasedate'],
            'suppliername' => (string)$p['suppliername'],
            'reference'    => (string)($p['reference'] ?? ''),
            'note'         => (string)($p['note'] ?? ''),
            'paidfrom'     => (string)$p['paidfromname'],
            'payable'      => (string)$p['payablename'],
            'total'        => farm_money($total),
            'paid'         => farm_money($paid),
            'balance'      => farm_money(max(0, $total - $paid)),
            'status'       => farm_status($total, $paid),
        ],
        'lines' => $lines,
    ]];
}

/** Values to fill the Purchase Raw Materials modal in edit mode. */
function farm_purchase_edit(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    $st = $pdo->prepare('SELECT rawmaterialpurchaseid, supplierid, purchasedate, reference, note, paidamount, paidfromaccountid, payableaccountid
        FROM rawmaterialpurchases WHERE rawmaterialpurchaseid = :i');
    $st->execute(['i' => $id]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if ($p === false) {
        throw new FarmFail('Purchase not found. Refresh the page.', '');
    }

    $st = $pdo->prepare('SELECT rawmaterialid, quantity, costeach, expiredate, debitaccountid FROM rawmaterialpurchaseitems
        WHERE rawmaterialpurchaseid = :i ORDER BY rawmaterialpurchaseitemid');
    $st->execute(['i' => $id]);
    $items = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $items[] = [
            'rawmaterialid'  => (int)$l['rawmaterialid'],
            'quantity'       => farm_qty_plain($l['quantity']),
            'costeach'       => farm_dec($l['costeach']),
            'expiredate'     => (string)($l['expiredate'] ?? ''),
            'debitaccountid' => (int)$l['debitaccountid'],
        ];
    }

    return ['success' => true, 'data' => [
        'purchase' => [
            'id'                => (int)$p['rawmaterialpurchaseid'],
            'supplierid'        => (int)$p['supplierid'],
            'purchasedate'      => (string)$p['purchasedate'],
            'reference'         => (string)($p['reference'] ?? ''),
            'note'              => (string)($p['note'] ?? ''),
            'paidamount'        => farm_dec($p['paidamount']),
            'paidfromaccountid' => (int)($p['paidfromaccountid'] ?? 0),
            'payableaccountid'  => (int)($p['payableaccountid'] ?? 0),
        ],
        'items' => $items,
    ]];
}

/** Delete one purchase: its lines (cascade) and its journal entry go with it, in one transaction. */
function farm_purchase_delete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    try {
        farm_run($pdo, static function () use ($pdo, $id): void {
            $st = $pdo->prepare('SELECT supplierid FROM rawmaterialpurchases WHERE rawmaterialpurchaseid = :i FOR UPDATE');
            $st->execute(['i' => $id]);
            $supplierId = $st->fetchColumn();
            if ($supplierId === false) {
                throw new FarmFail('Purchase not found. Refresh the page.', '');
            }
            $st = $pdo->prepare('SELECT name FROM suppliers WHERE supplierid = :s');
            $st->execute(['s' => $supplierId]);
            $name = (string)($st->fetchColumn() ?: '');

            $st = $pdo->prepare('SELECT DISTINCT rawmaterialid FROM rawmaterialpurchaseitems WHERE rawmaterialpurchaseid = :i');
            $st->execute(['i' => $id]);
            $materials = $st->fetchAll(PDO::FETCH_COLUMN);

            farm_journal_delete($pdo, $id);
            $pdo->prepare('DELETE FROM rawmaterialpurchaseitems WHERE rawmaterialpurchaseid = :i')->execute(['i' => $id]);
            $pdo->prepare('DELETE FROM rawmaterialpurchases WHERE rawmaterialpurchaseid = :i')->execute(['i' => $id]);
            // The stock it added may already be used by a Decrease adjustment: then the purchase cannot be deleted
            farm_check_stock($pdo, $materials);
            farm_log($pdo, 'Delete', "Raw material purchase deleted: #$id $name");
        });
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            throw new FarmFail('Cannot delete: the purchase is used in other records.', '');
        }
        throw $e;
    }

    return ['success' => true, 'message' => 'Raw material purchase #' . $id . ' deleted.'];
}

/* ---------- Raw material adjustments (sourcetype 'rawmaterialadjust') ---------- */

/** Stock, unit and average cost of one raw material for the adjustment form ($_POST id = adjustment being edited, 0 for new). */
function farm_adjustment_info(PDO $pdo): array
{
    $m = max(0, (int)($_POST['rawmaterialid'] ?? 0));
    $s = farm_stock($pdo, $m, max(0, (int)($_POST['id'] ?? 0)));

    return ['success' => true, 'data' => [
        'unit'    => $s['unit'],
        'qty'     => number_format($s['qty'], 4, '.', ''),
        'qtytext' => dt_qty($s['qty']),
        'cost'    => farm_dec($s['cost']),
        'avg'     => farm_dec($s['avg']),
    ]];
}

/** Adjustments list: every raw material adjustment, newest first. */
function farm_adjustments_list(PDO $pdo): array
{
    $rows = $pdo->query('SELECT a.rawmaterialadjustmentid AS id, a.adjustmentdate, a.adjustmenttype, a.quantity, a.costeach, a.totalcost, a.reason,
            COALESCE(m.rawmaterialname, \'\') AS name, COALESCE(m.unit, \'\') AS unit
        FROM rawmaterialadjustments a LEFT JOIN rawmaterials m ON m.rawmaterialid = a.rawmaterialid
        ORDER BY a.adjustmentdate DESC, a.rawmaterialadjustmentid DESC')->fetchAll(PDO::FETCH_ASSOC);

    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id'             => (int)$r['id'],
            'adjustmentdate' => (string)$r['adjustmentdate'],
            'name'           => (string)$r['name'],
            'adjustmenttype' => (string)$r['adjustmenttype'],
            'quantity'       => dt_qty($r['quantity']),
            'unit'           => (string)$r['unit'],
            'costeach'       => farm_dec($r['costeach']),
            'totalcost'      => farm_dec($r['totalcost']),
            'reason'         => (string)$r['reason'],
        ];
    }

    return ['success' => true, 'data' => $out];
}

/** One adjustment, to fill the adjustment modal in edit mode. */
function farm_adjustment_get(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    $st = $pdo->prepare('SELECT rawmaterialadjustmentid, rawmaterialid, adjustmenttype, quantity, costeach, adjustmentdate, reason, inventoryaccountid, counteraccountid, note
        FROM rawmaterialadjustments WHERE rawmaterialadjustmentid = :i');
    $st->execute(['i' => $id]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if ($a === false) {
        throw new FarmFail('Adjustment not found. Refresh the page.', '');
    }

    return ['success' => true, 'data' => [
        'id'                 => (int)$a['rawmaterialadjustmentid'],
        'rawmaterialid'      => (int)$a['rawmaterialid'],
        'adjustmenttype'     => (string)$a['adjustmenttype'],
        'quantity'           => farm_qty_plain($a['quantity']),
        'costeach'           => farm_dec($a['costeach']),
        'adjustmentdate'     => (string)$a['adjustmentdate'],
        'reason'             => (string)$a['reason'],
        'inventoryaccountid' => (int)$a['inventoryaccountid'],
        'counteraccountid'   => (int)$a['counteraccountid'],
        'note'               => (string)($a['note'] ?? ''),
    ]];
}

/**
 * Save one raw material adjustment (id = 0 new, id > 0 edit) with its journal entry, in one transaction.
 * Increase: cost each typed by the user. Decrease: average cost of the stock, never typed by the user.
 */
function farm_adjustment_save(PDO $pdo): array
{
    $id      = max(0, (int)($_POST['id'] ?? 0));
    $mat     = max(0, (int)($_POST['rawmaterialid'] ?? 0));
    $type    = trim((string)($_POST['adjustmenttype'] ?? ''));
    $qty     = trim((string)($_POST['quantity'] ?? ''));
    $cost    = trim((string)($_POST['costeach'] ?? ''));
    $date    = trim((string)($_POST['adjustmentdate'] ?? ''));
    $reason  = trim((string)($_POST['reason'] ?? ''));
    $note    = trim((string)($_POST['note'] ?? ''));
    $inv     = (int)($_POST['inventoryaccountid'] ?? 0);
    $counter = (int)($_POST['counteraccountid'] ?? 0);

    if ($mat === 0) {
        throw new FarmFail('Raw material is required.', 'adj-material');
    }
    if (!in_array($type, ['Increase', 'Decrease'], true)) {
        throw new FarmFail('Select the adjustment type.', 'adj-type');
    }
    if (!farm_valid_date($date)) {
        throw new FarmFail('A valid adjustment date is required.', 'adj-date');
    }
    if (!preg_match('/^\d{1,6}(\.\d{1,4})?$/D', $qty) || (float)$qty <= 0) {
        throw new FarmFail('Quantity must be above 0 (up to 4 decimals).', 'adj-quantity');
    }
    if ($type === 'Increase') {
        $cost = $cost === '' ? '0' : $cost;
        if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/D', $cost)) {
            throw new FarmFail('Unit Cost must be 0 or more (up to 2 decimals).', 'adj-cost');
        }
    }
    if ($reason === '' || mb_strlen($reason) > 100) {
        throw new FarmFail('Reason is required (maximum 100 characters).', 'adj-reason');
    }
    if (mb_strlen($note) > 255) {
        throw new FarmFail('Note is too long (maximum 255 characters).', 'adj-note');
    }
    $accounts = farm_accounts($pdo);
    if (!isset($accounts['inventory'][$inv])) {
        throw new FarmFail('Select an inventory account.', 'adj-inventory');
    }
    $counterList = $type === 'Increase' ? $accounts['gain'] : $accounts['loss'];
    if (!isset($counterList[$counter])) {
        throw new FarmFail($type === 'Increase' ? 'Select the gain account.' : 'Select the loss account.', 'adj-counter');
    }

    $newId = (int)farm_run($pdo, static function () use ($pdo, $id, $mat, $type, $qty, $cost, $date, $reason, $note, $inv, $counter): int {
        $st = $pdo->prepare('SELECT rawmaterialname FROM rawmaterials WHERE rawmaterialid = :i FOR UPDATE');
        $st->execute(['i' => $mat]);
        $name = $st->fetchColumn();
        if ($name === false) {
            throw new FarmFail('The selected raw material does not exist.', 'adj-material');
        }

        $oldMat = 0;
        if ($id > 0) {
            $st = $pdo->prepare('SELECT rawmaterialid FROM rawmaterialadjustments WHERE rawmaterialadjustmentid = :i FOR UPDATE');
            $st->execute(['i' => $id]);
            $oldMat = $st->fetchColumn();
            if ($oldMat === false) {
                throw new FarmFail('Adjustment not found. Refresh the page.', '');
            }
            $oldMat = (int)$oldMat;
        }

        $qtyF  = (float)$qty;
        $stock = farm_stock($pdo, $mat, $id, true);
        if ($type === 'Decrease') {
            if ($qtyF - $stock['qty'] > 0.00005) {
                throw new FarmFail('Not enough stock: only ' . dt_qty($stock['qty']) . ' ' . $stock['unit'] . ' available.', 'adj-quantity');
            }
            $stockCents = max(0, farm_cents($stock['cost']));
            $totalCents = abs($qtyF - $stock['qty']) < 0.00005
                ? $stockCents
                : ($stock['qty'] > 0 ? (int)round($qtyF * $stockCents / $stock['qty']) : 0);
            $eachCents  = (int)round($totalCents / $qtyF);
        } else {
            $eachCents  = farm_cents($cost);
            $totalCents = (int)round(($qtyF * (float)$cost + 1e-9) * 100);
        }
        if ($totalCents > 99999999999) {
            throw new FarmFail('The adjustment total is too large.', 'adj-quantity');
        }

        $row = [
            'm' => $mat, 't' => $type, 'q' => $qty, 'c' => farm_money($eachCents), 'tc' => farm_money($totalCents), 'd' => $date,
            'r' => $reason, 'i' => $inv, 'k' => $counter, 'n' => $note === '' ? null : $note,
        ];
        if ($id > 0) {
            $pdo->prepare('UPDATE rawmaterialadjustments SET rawmaterialid = :m, adjustmenttype = :t, quantity = :q, costeach = :c, totalcost = :tc,
                adjustmentdate = :d, reason = :r, inventoryaccountid = :i, counteraccountid = :k, note = :n WHERE rawmaterialadjustmentid = :id')->execute($row + ['id' => $id]);
            farm_journal_delete($pdo, $id, 'rawmaterialadjust');
            $adjId = $id;
        } else {
            $pdo->prepare('INSERT INTO rawmaterialadjustments (rawmaterialid, adjustmenttype, quantity, costeach, totalcost, adjustmentdate, reason, inventoryaccountid, counteraccountid, note)
                VALUES (:m, :t, :q, :c, :tc, :d, :r, :i, :k, :n)')->execute($row);
            $adjId = (int)$pdo->lastInsertId();
        }

        // Journal. Increase: Debit inventory, Credit gain. Decrease: Debit loss, Credit inventory. Nothing to post when the total is 0.
        if ($totalCents > 0) {
            $pdo->prepare('INSERT INTO journalentries (entrydate, sourcetype, sourceid, description, totalamount) VALUES (:d, :t, :s, :x, :a)')->execute([
                'd' => $date, 't' => 'rawmaterialadjust', 's' => $adjId,
                'x' => mb_substr("Raw material adjustment #$adjId $name ($type)", 0, 255), 'a' => farm_money($totalCents),
            ]);
            $entry = (int)$pdo->lastInsertId();
            $line  = $pdo->prepare('INSERT INTO journallines (journalentryid, accountid, debit, credit, skipbalance) VALUES (:j, :a, :dr, :cr, 0)');
            $money = farm_money($totalCents);
            if ($type === 'Increase') {
                $line->execute(['j' => $entry, 'a' => $inv, 'dr' => $money, 'cr' => '0.00']);
                $line->execute(['j' => $entry, 'a' => $counter, 'dr' => '0.00', 'cr' => $money]);
            } else {
                $line->execute(['j' => $entry, 'a' => $counter, 'dr' => $money, 'cr' => '0.00']);
                $line->execute(['j' => $entry, 'a' => $inv, 'dr' => '0.00', 'cr' => $money]);
            }
        }

        // Moving or changing an Increase must not leave the old raw material with negative stock
        farm_check_stock($pdo, [$mat, $oldMat]);

        farm_log($pdo, $id > 0 ? 'Update' : 'Add', ($id > 0 ? 'Raw material adjustment updated' : 'Raw material adjustment added')
            . ": #$adjId $name $type " . dt_qty($qty) . ' ' . $stock['unit']);

        return $adjId;
    });

    return ['success' => true, 'message' => 'Raw material adjustment #' . $newId . ($id > 0 ? ' updated' : ' saved') . ' successfully.', 'id' => $newId];
}

/** Delete one adjustment and its journal entry. Refused when removing an Increase would leave negative stock. */
function farm_adjustment_delete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    farm_run($pdo, static function () use ($pdo, $id): void {
        $st = $pdo->prepare('SELECT a.rawmaterialid, a.adjustmenttype, a.quantity, COALESCE(m.rawmaterialname, \'\') AS name
            FROM rawmaterialadjustments a LEFT JOIN rawmaterials m ON m.rawmaterialid = a.rawmaterialid
            WHERE a.rawmaterialadjustmentid = :i FOR UPDATE');
        $st->execute(['i' => $id]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        if ($a === false) {
            throw new FarmFail('Adjustment not found. Refresh the page.', '');
        }
        farm_journal_delete($pdo, $id, 'rawmaterialadjust');
        $pdo->prepare('DELETE FROM rawmaterialadjustments WHERE rawmaterialadjustmentid = :i')->execute(['i' => $id]);
        farm_check_stock($pdo, [(int)$a['rawmaterialid']]);
        farm_log($pdo, 'Delete', "Raw material adjustment deleted: #$id {$a['name']} {$a['adjustmenttype']} " . dt_qty($a['quantity']));
    });

    return ['success' => true, 'message' => 'Raw material adjustment #' . $id . ' deleted.'];
}

function farm_handle_post(): never
{
    if (!dt_csrf_valid($_POST['csrf_token'] ?? null)) {
        farm_reply(['success' => false, 'message' => 'Invalid security token. Refresh the page.'], 403);
    }
    $action = (string)($_POST['action'] ?? '');

    try {
        $pdo = dt_pdo();
        farm_reply(match ($action) {
            'supplierposition' => farm_supplier_position_action($pdo),
            'suppliersave'     => farm_supplier_save($pdo),
            'materialsave'     => farm_material_save($pdo),
            'materialdelete'   => farm_material_delete($pdo),
            'purchasesave'     => farm_purchase_save($pdo),
            'purchaseslist'    => farm_purchases_list($pdo),
            'purchaseget'      => farm_purchase_get($pdo),
            'purchaseedit'     => farm_purchase_edit($pdo),
            'purchaseupdate'   => farm_purchase_update($pdo),
            'purchasedelete'   => farm_purchase_delete($pdo),
            'adjustmentinfo'   => farm_adjustment_info($pdo),
            'adjustmentslist'  => farm_adjustments_list($pdo),
            'adjustmentget'    => farm_adjustment_get($pdo),
            'adjustmentsave'   => farm_adjustment_save($pdo),
            'adjustmentdelete' => farm_adjustment_delete($pdo),
            default            => ['success' => false, 'message' => 'Unknown action.'],
        });
    } catch (FarmFail $e) {
        farm_reply(['success' => false, 'message' => $e->getMessage(), 'field' => $e->field]);
    } catch (Throwable $e) {
        error_log('[farms ' . $action . '] ' . $e->getMessage());
        farm_reply(['success' => false, 'message' => 'Server error. Please try again.'], 500);
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    farm_handle_post();
}

/** Company profile for the purchase sheet (defaults when the row or table is missing). */
function farm_company_profile(PDO $pdo, string $defaultName): array
{
    $out = ['name' => $defaultName, 'phone' => '', 'email' => '', 'address' => '', 'logo' => ''];
    try {
        $row = $pdo->query('SELECT companyname, phone, email, address, logofile FROM companyprofile WHERE companyprofileid = 1')->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('[farms company profile] ' . $e->getMessage());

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
    if (preg_match(FARM_CO_LOGO_RE, $rel) === 1 && is_file(__DIR__ . '/../' . $rel)) {
        $out['logo'] = '../uploads/company/' . rawurlencode(basename($rel));
    }

    return $out;
}

/* Page data: everything below comes from the database. */
$pdo          = dt_pdo();
$rmpSuppliers = $pdo->query("SELECT supplierid, name FROM suppliers WHERE LOWER(name) <> 'none' ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR);
$rmRows       = $pdo->query('SELECT rawmaterialid, rawmaterialname, unit, availablequantity, purchasecost FROM rawmaterialstock ORDER BY rawmaterialname')->fetchAll(PDO::FETCH_ASSOC);
$rmpMaterials = array_column($rmRows, 'rawmaterialname', 'rawmaterialid');
$rmpUnits     = array_column($rmRows, 'unit', 'rawmaterialid');
$farmAccounts = farm_accounts($pdo);
$rmpInventory = $farmAccounts['inventory'];
$rmpPaidFrom  = $farmAccounts['paidfrom'];
$rmpPayable   = $farmAccounts['payable'];
$farmCsrf     = dt_csrf_token();

// Adjustment form: counter accounts by type (arrays, so the browser keeps the order), Increase = gain (Revenue), Decrease = loss (Expense)
$adjPairs = static fn (array $list): array => array_map(
    static fn (int|string $id, string $name): array => ['id' => (int)$id, 'name' => $name],
    array_keys($list),
    array_values($list)
);
$adjCfg = ['accounts' => ['Increase' => $adjPairs($farmAccounts['gain']), 'Decrease' => $adjPairs($farmAccounts['loss'])]];

// Raw Materials table rows (one value per field) and the id of each row
$farmTabs['rm']['rows'] = array_map(static fn (array $r): array => [$r['rawmaterialname'], $r['unit']], $rmRows);
$farmTabs['rm']['ids']  = array_map('intval', array_column($rmRows, 'rawmaterialid'));
$farmTabs['rm']['extras'] = array_map(static fn (array $r): array => [
    [(float)$r['availablequantity'], dt_qty($r['availablequantity']) . ' ' . $r['unit']],
    [(float)$r['availablequantity'] > 0 ? (float)$r['purchasecost'] / (float)$r['availablequantity'] : 0.0, '$' . number_format((float)$r['availablequantity'] > 0 ? (float)$r['purchasecost'] / (float)$r['availablequantity'] : 0.0, 2)],
    [(float)$r['purchasecost'], '$' . number_format((float)$r['purchasecost'], 2)],
], $rmRows);

$userName   = trim((string)($_SESSION['name'] ?? ''));
$userName   = $userName !== '' ? $userName : (string)($_SESSION['username'] ?? 'User');
$initial    = mb_strtoupper(mb_substr($userName, 0, 1)) ?: 'A';
$agencyName = 'Bushra Farming and Livestock';
$logoutUrl  = '../index.php';
$logoUrl    = dt_find_logo(DT_LOGO_FILE);
$csrfField  = dt_csrf_field();
$co         = farm_company_profile($pdo, $agencyName);
$cfg        = ['farm' => $co['name'], 'logo' => $co['logo'] !== '' ? $co['logo'] : $logoUrl, 'phone' => $co['phone'], 'email' => $co['email'], 'address' => $co['address']];

/* Sidebar and user menu: same entries and permission ids as livestock.php. Row: key, label, icon, menu id, page, submenu links (label, page, submenu id). */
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
$navigation = [];
foreach ($bfMenu as [$key, $label, $icon, $menuId, $page, $subs]) {
    if ($subs === []) {
        if (dt_has_permission($menuId, 1)) {
            $navigation[] = [$key, $label, $icon, $page, []];
        }
        continue;
    }
    $allowed = [];
    foreach ($subs as [$subLabel, $subPage, $subId]) {
        if (dt_has_permission($menuId, $subId)) {
            $allowed[] = [$subLabel, $subPage];
        }
    }
    if ($allowed !== []) {
        $navigation[] = [$key, $label, $icon, $page, $allowed];
    }
}
$userMenu = [];
if (dt_has_permission(10, 1)) {
    $userMenu[] = ['Users', 'users.php', 'users'];
}
if (dt_has_permission(10, 2)) {
    $userMenu[] = ['Activities', 'activities.php', 'activities'];
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$n         = dt_n();
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

/* ================================================================
 * 5. HTML SHELL (identical to livestock.php)
 * ============================================================== */
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title>Farms | Bushra Farming and Livestock</title>
  <?php if ($logoUrl !== ''): ?><link rel="shortcut icon" href="<?= dt_e($logoUrl) ?>"><?php endif; ?>

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&amp;display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
  <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap4.min.css">
  <link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.bootstrap4.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/2.1.4/toastr.min.css">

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
        <a href="dashboard.php" aria-label="<?= dt_e($agencyName) ?>: Dashboard">
            <?php if ($logoUrl !== ''): ?>
                <img src="<?= dt_e($logoUrl) ?>" alt="<?= dt_e($agencyName) ?>" id="logo">
            <?php endif; ?>
            <span class="brand-text" id="brandText"<?= $logoUrl !== '' ? ' hidden' : '' ?>>Bushra Farming<br>&amp; Livestock</span>
        </a>
    </div>

    <div class="navbar-custom">
        <button type="button" class="menu-btn" id="menuToggle" aria-label="Toggle navigation menu" aria-controls="sidebar-menu" aria-expanded="true" title="Show or hide the menu">
            <?= dt_icon('menu') ?>
        </button>

        <div class="nav-user">
            <button type="button" class="nav-user-btn" id="userToggle" aria-haspopup="true" aria-expanded="false" aria-controls="userMenu">
                <span class="avatar" aria-hidden="true"><?= dt_e($initial) ?></span>
                <span class="user-name"><?= dt_e($userName) ?></span>
                <svg class="chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><polyline points="6 9 12 15 18 9"/></svg>
            </button>
            <div class="user-dropdown" id="userMenu" role="menu" aria-labelledby="userToggle">
                <div class="user-head"><?= dt_e($userName) ?><div class="dropdown-agency"><?= dt_e($agencyName) ?></div></div>
                <div class="user-sep"></div>
                <?php foreach ($userMenu as [$label, $page, $icon]): ?>
                    <a class="user-item" role="menuitem" href="<?= dt_e($page) ?>"><?= dt_icon($icon) ?> <?= dt_e($label) ?></a>
                <?php endforeach; ?>
                <?php if ($userMenu): ?><div class="user-sep"></div><?php endif; ?>
                <form class="dropdown-form" id="logoutForm" method="post" action="<?= dt_e($logoutUrl) ?>">
                    <?= $csrfField ?>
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
        <?php foreach ($navigation as [$key, $label, $icon, $page, $subs]): ?>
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
                    <a href="<?= dt_e($page) ?>" title="<?= dt_e($label) ?>"<?= $key === 'farms' ? ' class="active" aria-current="page"' : '' ?>>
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
            <h1 class="page-title">Farms</h1>
            <p class="page-sub">Manage raw materials, work in process and finished goods of the farm.</p>
        </div>

        <?php if (count($farmTabs) > 1): ?>
        <!-- ===================== Tabs ===================== -->
        <ul class="nav nav-tabs farm-tabs" id="farmTabs" role="tablist">
            <?php $first = true; foreach ($farmTabs as $p => $t): ?>
                <li class="nav-item" role="presentation">
                    <a class="nav-link<?= $first ? ' active' : '' ?>" id="tab-<?= $p ?>" data-toggle="tab" href="#pane-<?= $p ?>" role="tab" aria-controls="pane-<?= $p ?>" aria-selected="<?= $first ? 'true' : 'false' ?>">
                        <i class="fas <?= dt_e($t['icon']) ?>" aria-hidden="true"></i><?= dt_e($t['label']) ?>
                    </a>
                </li>
            <?php $first = false; endforeach; ?>
        </ul>
        <?php endif; ?>

        <div class="tab-content">
        <?php $first = true; foreach ($farmTabs as $p => $t): ?>
            <div class="tab-pane fade<?= $first ? ' show active' : '' ?>" id="pane-<?= $p ?>" role="tabpanel"<?= count($farmTabs) > 1 ? ' aria-labelledby="tab-' . $p . '"' : '' ?>>
              <div class="row">
                <div class="col-12 mb-4">
                  <div class="card">
                    <div class="card-body">
                      <div class="card-head">
                        <h2 class="header-title"><?= dt_e($t['title']) ?></h2>
                        <div class="card-actions">
<?php foreach ($t['buttons'] ?? [] as [$btnId, $btnClass, $btnIcon, $btnText]): ?>
                            <button type="button" class="btn <?= $btnClass ?> btn-sm" id="<?= $btnId ?>"><i class="fas <?= $btnIcon ?> mr-1" aria-hidden="true"></i> <?= dt_e($btnText) ?></button>
                          <?php endforeach; ?>
                          <button type="button" class="btn btn-primary btn-sm btn-add" data-p="<?= $p ?>"><i class="fas fa-plus mr-1" aria-hidden="true"></i> <?= dt_e($t['add']) ?></button>
                        </div>
                      </div>

                      <table id="tbl-<?= $p ?>" class="table table-hover table-bordered farm-table" data-p="<?= $p ?>">
                        <thead>
                          <tr>
                            <th class="px60">#</th>
                            <?php foreach ($t['fields'] as $f): if (in_array($f[0], $t['hideCols'] ?? [], true)) { continue; } ?><th><?= dt_e($f[1]) ?></th><?php endforeach; ?>
                            <?php foreach ($t['extraCols'] ?? [] as $c): ?><th class="text-right"><?= dt_e($c) ?></th><?php endforeach; ?>
                            <th class="px-act text-center">Action</th>
                          </tr>
                        </thead>
                        <tbody>
                          <?php foreach ($t['rows'] as $i => $row):
                              $vals = [];
                              foreach ($t['fields'] as $k => $f) { $vals[$f[0]] = $row[$k]; } ?>
                            <tr data-id="<?= (int)($t['ids'][$i] ?? 0) ?>" data-vals="<?= dt_e(json_encode($vals, $jsonFlags)) ?>">
                              <td><?= $i + 1 ?></td>
                              <?php foreach ($t['fields'] as $k => $f):
                                  if (in_array($f[0], $t['hideCols'] ?? [], true)) { continue; }
                                  $isStatus = in_array($f[0], ['status', 'stage'], true);
                                  $right    = in_array($f[2], ['number', 'money'], true); ?>
                                <td<?= $right ? ' class="text-right"' : '' ?>>
                                  <?php if ($isStatus): ?>
                                    <span class="badge <?= dt_status_cls($row[$k]) ?>"><?= dt_e($row[$k]) ?></span>
                                  <?php else: ?>
                                    <?= dt_e(dt_cell($f, $row[$k])) ?>
                                  <?php endif; ?>
                                </td>
                              <?php endforeach; ?>
                              <?php foreach ($t['extras'][$i] ?? [] as $cell): ?>
                                <td class="text-right" data-order="<?= dt_e($cell[0]) ?>"><?= dt_e($cell[1]) ?></td>
                              <?php endforeach; ?>
                              <td>
                                <button type="button" class="btn btn-primary act-btn btn-edit" title="Edit" aria-label="Edit <?= dt_e($t['noun']) ?>"><i class="fas fa-edit" aria-hidden="true"></i></button>
                                <button type="button" class="btn btn-danger act-btn btn-del" title="Delete" aria-label="Delete <?= dt_e($t['noun']) ?>"><i class="fas fa-trash" aria-hidden="true"></i></button>
                              </td>
                            </tr>
                          <?php endforeach; ?>
                        </tbody>
                      </table>
                    </div>
                  </div>
                </div>
              </div>
            </div>
        <?php $first = false; endforeach; ?>
        </div>

    </main>

    <footer class="footer">
        &copy; <?= dt_e(date('Y')) ?> Bushra Farming and Livestock. All rights reserved.
    </footer>
</div>

<!-- ===================== Modals: Add/Edit and Delete for each tab ===================== -->
<?php foreach ($farmTabs as $p => $t): ?>
  <div class="modal fade" id="modal-<?= $p ?>" tabindex="-1" role="dialog" aria-labelledby="modalTitle-<?= $p ?>" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable" role="document">
      <form class="modal-content farm-form" id="form-<?= $p ?>" data-p="<?= $p ?>" novalidate autocomplete="off">
        <div class="modal-header">
          <h5 class="modal-title" id="modalTitle-<?= $p ?>"><?= dt_e($t['add']) ?></h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <input type="hidden" id="<?= $p ?>-id" value="0">
          <?php foreach ($t['fields'] as $f):
              $id          = $p . '-' . $f[0];
              $placeholder = (string)($f[5] ?? ''); ?>
            <div class="form-group">
              <label for="<?= $id ?>"><?= dt_e($f[1]) ?><?= $f[4] ? ' <span class="req">*</span>' : '' ?></label>
              <?php if ($f[2] === 'select'): ?>
                <select class="form-control" id="<?= $id ?>" data-name="<?= dt_e($f[0]) ?>"<?= $f[4] ? ' required' : '' ?>>
                  <option value="">Select <?= dt_e(strtolower($f[1])) ?></option>
                  <?php foreach ($f[3] as $o): ?><option value="<?= dt_e($o) ?>"><?= dt_e($o) ?></option><?php endforeach; ?>
                </select>
              <?php elseif ($f[2] === 'money'): ?>
                <input type="number" class="form-control" id="<?= $id ?>" data-name="<?= dt_e($f[0]) ?>" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0.00"<?= $f[4] ? ' required' : '' ?>>
              <?php elseif ($f[2] === 'number'): ?>
                <input type="number" class="form-control" id="<?= $id ?>" data-name="<?= dt_e($f[0]) ?>" min="0" step="1" inputmode="numeric" value="0"<?= $f[4] ? ' required' : '' ?>>
              <?php elseif ($f[2] === 'date'): ?>
                <input type="date" class="form-control" id="<?= $id ?>" data-name="<?= dt_e($f[0]) ?>"<?= $f[4] ? ' required' : '' ?>>
              <?php else: ?>
                <input type="text" class="form-control" id="<?= $id ?>" data-name="<?= dt_e($f[0]) ?>" maxlength="<?= (int)($f[6] ?? 150) ?>"<?= $placeholder !== '' ? ' placeholder="' . dt_e($placeholder) . '"' : '' ?><?= $f[4] ? ' required' : '' ?>>
              <?php endif; ?>
              <div class="invalid-feedback"><?= dt_e($f[1]) ?> is required.</div>
            </div>
          <?php endforeach; ?>
        </div>
        <div class="modal-footer">
          <button type="submit" class="btn btn-success btn-sm"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
          <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>

  <div class="modal fade" id="del-<?= $p ?>" tabindex="-1" role="dialog" aria-labelledby="delTitle-<?= $p ?>" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="delTitle-<?= $p ?>">Delete <?= dt_e($t['noun']) ?></h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          Delete <b id="delName-<?= $p ?>"></b>? This cannot be undone.
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-danger btn-sm btn-confirm-del" data-p="<?= $p ?>"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete</button>
          <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
        </div>
      </div>
    </div>
  </div>
<?php endforeach; ?>

<!-- ===================== Purchase Raw Materials modal (also used to edit a purchase) ===================== -->
<div class="modal fade" id="modal-rmp" tabindex="-1" role="dialog" aria-labelledby="modalTitle-rmp" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable" role="document">
    <form class="modal-content" id="form-rmp" novalidate autocomplete="off">
      <div class="modal-header">
        <h5 class="modal-title" id="modalTitle-rmp">Purchase Raw Materials</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">

        <div class="form-row">
          <div class="col-12 order-last rmp-quick">
            <div class="rmp-panel" id="rmpSupPanel" hidden>
              <div class="rmp-panel-title">New supplier</div>
              <div class="form-row">
                <div class="form-group col-md-4">
                  <label for="rmpSupName">Supplier name <span class="req">*</span></label>
                  <input type="text" class="form-control" id="rmpSupName" data-key="name" maxlength="150">
                  <div class="invalid-feedback"></div>
                </div>
                <div class="form-group col-md-3">
                  <label for="rmpSupContact">Contact</label>
                  <input type="text" class="form-control" id="rmpSupContact" data-key="contact" maxlength="50">
                  <div class="invalid-feedback"></div>
                </div>
                <div class="form-group col-md-5">
                  <label for="rmpSupAddress">Address</label>
                  <input type="text" class="form-control" id="rmpSupAddress" data-key="address" maxlength="255">
                  <div class="invalid-feedback"></div>
                </div>
              </div>
              <button type="button" class="btn btn-success btn-sm rmp-save"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
              <button type="button" class="btn btn-secondary btn-sm rmp-cancel">Cancel</button>
            </div>
          </div>
          <div class="form-group col-md-4">
            <label for="rmp-supplier">Supplier <span class="req">*</span></label>
            <div class="input-group">
              <select class="form-control" id="rmp-supplier" required><?= dt_rmp_opts($rmpSuppliers, 'Select supplier') ?></select>
              <div class="input-group-append">
                <button type="button" class="btn btn-success" id="rmpSupAdd" title="Add new supplier" aria-label="Add new supplier"><i class="fas fa-plus" aria-hidden="true"></i></button>
              </div>
            </div>
            <div class="rmp-balbox" id="rmpSupPos" aria-live="polite" hidden></div>
            <div class="invalid-feedback">Supplier is required.</div>
          </div>
          <div class="form-group col-md-3">
            <label for="rmp-date">Purchase Date <span class="req">*</span></label>
            <input type="date" class="form-control" id="rmp-date" required>
            <div class="invalid-feedback">Purchase Date is required.</div>
          </div>
          <div class="form-group col-md-5">
            <label for="rmp-reference">Reference (supplier invoice no.)</label>
            <input type="text" class="form-control" id="rmp-reference" maxlength="50">
          </div>
        </div>
        <div class="form-group">
          <label for="rmp-note">Note</label>
          <input type="text" class="form-control" id="rmp-note" maxlength="255">
        </div>

        <h3 class="rmp-section">Purchased Items</h3>
        <div class="table-scroll">
          <table class="table table-bordered table-sm rmp-lines">
            <thead>
              <tr>
                <th>Raw Material <span class="req">*</span></th>
                <th class="text-right">Quantity <span class="req">*</span></th>
                <th class="text-right">Cost Each <span class="req">*</span></th>
                <th class="text-right">Total Cost</th>
                <th>Expire Date</th>
                <th>Inventory Account <span class="req">*</span> <span class="badge rmp-dr">Debit</span></th>
                <th class="text-center"><span class="sr-only">Remove</span></th>
              </tr>
            </thead>
            <tbody id="rmpLines"></tbody>
          </table>
        </div>
        <button type="button" class="btn btn-secondary btn-sm" id="rmpAddLine"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add Item</button>
        <button type="button" class="btn btn-success btn-sm" id="rmpMatAdd"><i class="fas fa-seedling mr-1" aria-hidden="true"></i> New Raw Material</button>
        <div class="rmp-quick">
          <div class="rmp-panel mt-2" id="rmpMatPanel" hidden>
            <div class="rmp-panel-title">New raw material</div>
            <div class="form-group">
              <label for="rmpMatName">Raw Material Name <span class="req">*</span></label>
              <input type="text" class="form-control" id="rmpMatName" data-key="name" maxlength="150">
              <div class="invalid-feedback"></div>
            </div>
            <div class="form-group">
              <label for="rmpMatUnit">Unit <span class="req">*</span></label>
              <input type="text" class="form-control" id="rmpMatUnit" data-key="unit" maxlength="30" placeholder="e.g. kg, litre, bag">
              <div class="invalid-feedback"></div>
            </div>
            <button type="button" class="btn btn-success btn-sm rmp-save"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
            <button type="button" class="btn btn-secondary btn-sm rmp-cancel">Cancel</button>
          </div>
        </div>

        <h3 class="rmp-section mt-4">Payment</h3>
        <div class="form-row">
          <div class="form-group col-md-3">
            <label for="rmp-total">Total Amount</label>
            <input type="text" class="form-control" id="rmp-total" value="0.00" readonly tabindex="-1">
          </div>
          <div class="form-group col-md-3">
            <label for="rmp-paid">Paid Amount</label>
            <input type="number" class="form-control" id="rmp-paid" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0.00">
            <div class="invalid-feedback">Paid Amount cannot be below 0 or above the Total Amount.</div>
          </div>
          <div class="form-group col-md-3">
            <label for="rmp-paidfrom">Paid From Account <span class="badge rmp-cr">Credit</span></label>
            <select class="form-control" id="rmp-paidfrom"><?= dt_rmp_opts($rmpPaidFrom, 'Select account') ?></select>
            <div class="invalid-feedback">Paid From Account is required when the paid amount is above 0.</div>
          </div>
          <div class="form-group col-md-3">
            <label for="rmp-balance">Balance (Unpaid)</label>
            <input type="text" class="form-control" id="rmp-balance" value="0.00" readonly tabindex="-1">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group col-md-6">
            <label for="rmp-payable">Payable Account (for the unpaid part) <span class="badge rmp-cr">Credit</span></label>
            <select class="form-control" id="rmp-payable"><?= dt_rmp_opts($rmpPayable, 'Select account') ?></select>
            <div class="invalid-feedback">Payable Account is required when a balance remains.</div>
          </div>
        </div>
        <h3 class="rmp-section">Journal Entry Preview</h3>
        <div class="table-scroll">
          <table class="table table-bordered table-sm rmp-journal">
            <thead>
              <tr><th>Account</th><th class="text-right">Debit</th><th class="text-right">Credit</th></tr>
            </thead>
            <tbody id="rmpJournal"></tbody>
            <tfoot>
              <tr><th>Total</th><th class="text-right" id="rmp-dr-total">0.00</th><th class="text-right" id="rmp-cr-total">0.00</th></tr>
            </tfoot>
          </table>
        </div>

      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-success btn-sm" id="rmpSubmit"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
        <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
      </div>
    </form>
  </div>
</div>

<template id="rmpLineTpl">
  <tr class="rmp-line">
    <td><select class="form-control rmp-mat" aria-label="Raw material"><?= dt_rmp_mat_opts($rmpMaterials, $rmpUnits, 'Select raw material') ?></select></td>
    <td><div class="input-group"><input type="number" class="form-control rmp-qty" min="0" max="999999.9999" step="0.0001" inputmode="decimal" aria-label="Quantity"><div class="input-group-append"><span class="input-group-text rmp-unit" aria-label="Unit">unit</span></div></div></td>
    <td><input type="number" class="form-control rmp-cost" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0.00" aria-label="Cost each"></td>
    <td><input type="text" class="form-control rmp-total" value="0.00" readonly tabindex="-1" aria-label="Total cost"></td>
    <td><input type="date" class="form-control rmp-exp" aria-label="Expire date"></td>
    <td><select class="form-control rmp-acc" aria-label="Inventory account"><?= dt_rmp_opts($rmpInventory, 'Select account') ?></select></td>
    <td class="text-center"><button type="button" class="btn btn-danger act-btn rmp-del" title="Remove item" aria-label="Remove item"><i class="fas fa-times" aria-hidden="true"></i></button></td>
  </tr>
</template>

<!-- ===================== Purchases list modal ===================== -->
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

<!-- ===================== Purchase view modal (printable on A4) ===================== -->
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
            <div><span class="lbl">Payable account</span><br><span id="pvPayable"></span></div>
            <div><span class="lbl">Note</span><br><span id="pvNote"></span></div>
          </div>

          <div class="table-scroll">
            <table id="pvLinesTable" class="table table-bordered inv-lines" aria-label="Purchase lines">
              <thead>
                <tr>
                  <th class="px60">#</th>
                  <th>Raw Material</th>
                  <th class="px140 text-right">Quantity</th>
                  <th class="px140 text-right">Unit Cost</th>
                  <th class="px120">Expire Date</th>
                  <th class="px140 text-right">Total Cost</th>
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

<!-- ===================== Delete purchase confirmation modal ===================== -->
<div class="modal fade" id="purchaseDeleteModal" tabindex="-1" role="dialog" aria-labelledby="purchaseDeleteTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="purchaseDeleteTitle">Delete Purchase</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <p>Delete purchase <b id="pdNo"></b> from <b id="pdSupplier"></b>? This cannot be undone.</p>
        <p class="helper-line mt-2">The raw materials it added come out of stock. Its journal entry is removed.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-danger btn-sm" id="btnConfirmPDelete"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete</button>
        <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
      </div>
    </div>
  </div>
</div>

<!-- ===================== Adjustments list modal ===================== -->
<div class="modal fade" id="adjustmentsModal" tabindex="-1" role="dialog" aria-labelledby="adjustmentsModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="adjustmentsModalTitle">Raw Material Adjustments</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <button type="button" class="btn btn-primary btn-sm" id="adjNew"><i class="fas fa-plus mr-1" aria-hidden="true"></i> New Adjustment</button>
          <span class="design-note ml-2">Increase adds stock (found or counted extra). Decrease removes stock (damaged, expired, spilled).</span>
        </div>
        <table id="adjustmentsTable" class="table table-hover table-bordered">
          <thead>
            <tr>
              <th class="px60">#</th>
              <th class="px120">Date</th>
              <th>Raw Material</th>
              <th class="px120">Type</th>
              <th class="px120">Quantity</th>
              <th class="px120">Unit Cost</th>
              <th class="px120">Total Cost</th>
              <th>Reason</th>
              <th class="px-adj-act text-center">Action</th>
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

<!-- ===================== Adjustment modal (new and edit) ===================== -->
<div class="modal fade" id="modal-adj" tabindex="-1" role="dialog" aria-labelledby="modalTitle-adj" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable" role="document">
    <form class="modal-content" id="form-adj" novalidate autocomplete="off">
      <div class="modal-header">
        <h5 class="modal-title" id="modalTitle-adj">New Raw Material Adjustment</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <div class="form-row">
          <div class="form-group col-md-6">
            <label for="adj-material">Raw Material <span class="req">*</span></label>
            <select class="form-control" id="adj-material" required><?= dt_rmp_mat_opts($rmpMaterials, $rmpUnits, 'Select raw material') ?></select>
            <div class="invalid-feedback">Raw Material is required.</div>
          </div>
          <div class="form-group col-md-3">
            <label for="adj-type">Type <span class="req">*</span></label>
            <select class="form-control" id="adj-type" required>
              <option value="">Select type</option>
              <option value="Increase">Increase</option>
              <option value="Decrease">Decrease</option>
            </select>
            <div class="invalid-feedback">Type is required.</div>
          </div>
          <div class="form-group col-md-3">
            <label for="adj-date">Date <span class="req">*</span></label>
            <input type="date" class="form-control" id="adj-date" required>
            <div class="invalid-feedback">Date is required.</div>
          </div>
        </div>

        <div class="rmp-balbox" id="adjInfo" aria-live="polite" hidden></div>

        <div class="form-row">
          <div class="form-group col-md-4">
            <label for="adj-quantity">Quantity <span class="req">*</span></label>
            <div class="input-group">
              <input type="number" class="form-control" id="adj-quantity" min="0" max="999999.9999" step="0.0001" inputmode="decimal">
              <div class="input-group-append"><span class="input-group-text rmp-unit" id="adj-unit" aria-label="Unit">unit</span></div>
            </div>
            <div class="invalid-feedback">Quantity must be above 0.</div>
          </div>
          <div class="form-group col-md-4">
            <label for="adj-cost">Unit Cost</label>
            <input type="number" class="form-control" id="adj-cost" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0.00">
            <div class="invalid-feedback">Unit Cost must be 0 or more.</div>
          </div>
          <div class="form-group col-md-4">
            <label for="adj-total">Total Cost</label>
            <input type="text" class="form-control" id="adj-total" value="0.00" readonly tabindex="-1">
          </div>
        </div>

        <div class="form-row">
          <div class="form-group col-md-6">
            <label for="adj-reason">Reason <span class="req">*</span></label>
            <input type="text" class="form-control" id="adj-reason" maxlength="100" list="adjReasons" placeholder="e.g. Damaged, Expired, Spillage, Count correction" required>
            <datalist id="adjReasons">
              <option value="Damaged"></option>
              <option value="Expired"></option>
              <option value="Spillage"></option>
              <option value="Theft or loss"></option>
              <option value="Used on the farm"></option>
              <option value="Count correction"></option>
              <option value="Found stock"></option>
            </datalist>
            <div class="invalid-feedback">Reason is required.</div>
          </div>
          <div class="form-group col-md-6">
            <label for="adj-note">Note</label>
            <input type="text" class="form-control" id="adj-note" maxlength="255">
          </div>
        </div>

        <div class="form-row">
          <div class="form-group col-md-6">
            <label for="adj-inventory">Inventory Account <span class="req">*</span> <span class="badge" id="adj-inv-badge" hidden></span></label>
            <select class="form-control" id="adj-inventory" required><?= dt_rmp_opts($rmpInventory, 'Select account') ?></select>
            <div class="invalid-feedback">Inventory Account is required.</div>
          </div>
          <div class="form-group col-md-6">
            <label for="adj-counter"><span id="adj-counter-label">Gain / Loss Account</span> <span class="req">*</span> <span class="badge" id="adj-counter-badge" hidden></span></label>
            <select class="form-control" id="adj-counter" required><option value="">Select type first</option></select>
            <div class="invalid-feedback">This account is required.</div>
          </div>
        </div>

        <h3 class="rmp-section">Journal Entry Preview</h3>
        <div class="table-scroll">
          <table class="table table-bordered table-sm rmp-journal">
            <thead>
              <tr><th>Account</th><th class="text-right">Debit</th><th class="text-right">Credit</th></tr>
            </thead>
            <tbody id="adjJournal"></tbody>
            <tfoot>
              <tr><th>Total</th><th class="text-right" id="adj-dr-total">0.00</th><th class="text-right" id="adj-cr-total">0.00</th></tr>
            </tfoot>
          </table>
        </div>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-success btn-sm" id="adjSubmit"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
        <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
      </div>
    </form>
  </div>
</div>

<!-- ===================== Delete adjustment confirmation modal ===================== -->
<div class="modal fade" id="adjDeleteModal" tabindex="-1" role="dialog" aria-labelledby="adjDeleteTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="adjDeleteTitle">Delete Adjustment</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <p>Delete adjustment <b id="adNo"></b> (<b id="adName"></b>)? This cannot be undone.</p>
        <p class="helper-line mt-2">The stock goes back to what it was before this adjustment. Its journal entry is removed.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-danger btn-sm" id="btnConfirmADelete"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete</button>
        <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
      </div>
    </div>
  </div>
</div>

<a class="scroll-to-top" href="#main" aria-label="Back to top"><i class="fas fa-angle-up" aria-hidden="true"></i></a>

<!-- CDN: jQuery, Bootstrap 4.6 bundle, DataTables + Buttons (export), Toastr -->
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

<!-- ===================== Shell JavaScript (same as livestock.php) ===================== -->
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

    var logo      = document.getElementById('logo');
    var brandText = document.getElementById('brandText');
    if (logo) {
        logo.addEventListener('error', function () {
            logo.hidden = true;
            if (brandText) { brandText.hidden = false; }
        });
    }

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

<!-- ===================== Page JavaScript: Raw Materials (saved) ===================== -->
<script nonce="<?= $n ?>">
    var TABS = <?= json_encode(array_map(static fn (array $t): array => [
        'title' => $t['title'], 'add' => $t['add'], 'noun' => $t['noun'],
        'keys'  => array_map(static fn (array $f): string => $f[0], $t['fields']),
    ], $farmTabs), $jsonFlags) ?>;
    var CSRF = <?= json_encode($farmCsrf, $jsonFlags) ?>;
    var CFG  = <?= json_encode($cfg, $jsonFlags) ?>;
    var ADJ  = <?= json_encode($adjCfg, $jsonFlags) ?>;

    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 5000 };

    /** POST one action to this page; the server answers with JSON { success, message, ... }. */
    function farmPost(data) {
        data.csrf_token = CSRF;
        return $.ajax({ url: 'farms.php', type: 'POST', data: data, dataType: 'json' })
            .fail(function (xhr) {
                toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Request failed. Please try again.');
            });
    }
    function farmReload() { setTimeout(function () { window.location.reload(); }, 700); }

    function esc(s) { return $('<div>').text(s == null ? '' : s).html(); }
    function fmMoney(v) {
        var n = Number(v) || 0;
        return '$' + n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    $(window).on('scroll', function () { $('.scroll-to-top').toggle($(this).scrollTop() > 100); });
    $('.scroll-to-top').on('click', function (e) { e.preventDefault(); $('html, body').animate({ scrollTop: 0 }, 400); });

    /* ---------- One DataTable per tab (same options as livestock.php) ---------- */
    var DT = {};
    $('.farm-table').each(function () {
      var p = $(this).attr('data-p'), last = $(this).find('thead th').length - 1;
      var exp = { columns: ':not(:last-child)' };
      DT[p] = $(this).DataTable({
        columnDefs: [{ targets: last, orderable: false, searchable: false }],
        order: [[1, 'asc']],
        pageLength: 10,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
        dom: "<'dt-top'<'dt-len'l><'dt-btns'B><'dt-find'f>>" +
             "<'table-scroll'tr>" +
             "<'row mt-2'<'col-md-5'i><'col-md-7'p>>",
        buttons: [
          { extend: 'copyHtml5',  className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-copy"></i> Copy',        exportOptions: exp },
          { extend: 'csvHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-csv"></i> CSV',     exportOptions: exp },
          { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', title: TABS[p].title, exportOptions: exp },
          { extend: 'pdfHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF',     title: TABS[p].title, exportOptions: exp },
          { extend: 'print',      className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-print"></i> Print',      title: TABS[p].title, exportOptions: exp }
        ],
        language: { search: 'Search:', searchPlaceholder: 'Search...', emptyTable: 'No data found' }
      });
    });

    // Tables inside hidden tabs need their column widths recalculated when the tab opens
    $('a[data-toggle="tab"]').on('shown.bs.tab', function () { $.each(DT, function (p, t) { t.columns.adjust(); }); });

    /* Refresh the Raw Materials table (available quantity and purchase cost) without reloading the page */
    function farmRefreshStock() {
      $.ajax({ url: 'farms.php', type: 'GET', dataType: 'html', cache: false }).done(function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        if (!doc.getElementById('tbl-rm')) { return; }
        var trs = doc.querySelectorAll('#tbl-rm tbody tr'), nodes = [], i;
        for (i = 0; i < trs.length; i++) { nodes.push(document.importNode(trs[i], true)); }
        DT.rm.clear().rows.add(nodes).draw(false);
      });
    }

    /* ---------- Add / Edit modal ---------- */
    function clearInvalid(p) {
      $('#form-' + p + ' .form-control').removeClass('is-invalid');
      // put back the default "is required" text if a server message replaced it
      $('#form-' + p + ' .invalid-feedback').each(function () {
        var m = $(this).data('msg');
        if (m !== undefined) { $(this).text(m); }
      });
    }

    function openModal(p, vals, id) {
      var form = $('#form-' + p)[0];
      form.reset();
      clearInvalid(p);
      $('#' + p + '-id').val(vals ? (id || 1) : 0);
      $.each(TABS[p].keys, function (i, k) { if (vals) { $('#' + p + '-' + k).val(vals[k]); } });
      $('#modalTitle-' + p).text(vals ? 'Edit ' + TABS[p].noun : TABS[p].add);
      $('#modal-' + p).modal('show');
    }
    function rowId($tr) { return parseInt($tr.attr('data-id'), 10) || 0; }

    /* Only Raw Materials opens its modals for now; Work in Process and Finished Goods stay closed until their section */
    $('.btn-add[data-p="rm"]').on('click', function () { openModal('rm', null, 0); });
    $('#tbl-rm tbody').on('click', '.btn-edit', function () {
      var $tr = $(this).closest('tr');
      openModal('rm', JSON.parse($tr.attr('data-vals')), rowId($tr));
    });
    $('.modal').on('shown.bs.modal', function () { $(this).find('.form-control').first().trigger('focus'); });
    $('.farm-form .form-control').on('input change', function () { $(this).removeClass('is-invalid'); });

    // Submit: client check of required fields, then Raw Materials is saved on the server
    $('.farm-form').on('submit', function (e) {
      e.preventDefault();
      var p = $(this).attr('data-p'), ok = true;
      clearInvalid(p);
      $(this).find('.form-control[required]').each(function () {
        if ($.trim($(this).val()) === '') { $(this).addClass('is-invalid'); if (ok) { $(this).trigger('focus'); } ok = false; }
      });
      if (!ok) { return; }

      if (p !== 'rm') {
        toastr.info('Design only: nothing was saved.');
        $('#modal-' + p).modal('hide');
        return;
      }

      var $btn = $(this).find('[type="submit"]'), $name = $('#rm-rawmaterialname');
      $btn.prop('disabled', true);
      farmPost({ action: 'materialsave', id: $('#rm-id').val(), name: $.trim($name.val()), unit: $.trim($('#rm-unit').val()) }).done(function (res) {
        if (!res.success) {
          var $bad = res.field === 'unit' ? $('#rm-unit') : $name, $fb = $bad.next('.invalid-feedback');
          if ($fb.data('msg') === undefined) { $fb.data('msg', $fb.text()); }
          $fb.text(res.message);
          $bad.addClass('is-invalid').trigger('focus');
          toastr.error(res.message);
          return;
        }
        toastr.success(res.message);
        $('#modal-rm').modal('hide');
        farmReload();
      }).always(function () { $btn.prop('disabled', false); });
    });

    /* ---------- Purchase Raw Materials (new and edit) ---------- */
    var rmpTpl = document.getElementById('rmpLineTpl');
    var rmpEditId = 0, rmpBack = '', rmpOpening = false;

    function rmpToday() {
      var d = new Date();
      return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2);
    }
    function rmpAddLine() {
      var row = $(rmpTpl.content.firstElementChild.cloneNode(true));
      $('#rmpLines').append(row);
      return row;
    }
    function rmpRecalc() {
      var total = 0;
      $('#rmpLines .rmp-line').each(function () {
        var q = parseFloat($(this).find('.rmp-qty').val()) || 0;
        var c = parseFloat($(this).find('.rmp-cost').val()) || 0;
        var t = Math.round((q * c + 1e-9) * 100) / 100;
        $(this).find('.rmp-total').val(t.toFixed(2));
        total += t;
      });
      total = Math.round(total * 100) / 100;
      var paid = parseFloat($('#rmp-paid').val()) || 0;
      $('#rmp-total').val(total.toFixed(2));
      $('#rmp-balance').val((Math.round((total - paid) * 100) / 100).toFixed(2));
    }
    function rmpOpen() {
      rmpEditId = 0; rmpBack = '';
      $('#modalTitle-rmp').text('Purchase Raw Materials');
      $('#form-rmp')[0].reset();
      $('#form-rmp .is-invalid').removeClass('is-invalid');
      $('#rmpLines').empty();
      rmpAddLine();
      $('#rmp-date').val(rmpToday());
      rmpRecalc();
      $('#modal-rmp').modal('show');
    }

    // Select a value; an unknown value (for example an account no longer in the list) leaves the select empty
    function rmpSet($el, v) {
      $el.val(v == null || v === 0 || v === '0' ? '' : String(v));
      if ($el.val() === null) { $el.val(''); }
    }

    function rmpFillLine(it) {
      var r = rmpAddLine();
      rmpSet(r.find('.rmp-mat'), it.rawmaterialid);
      r.find('.rmp-mat').trigger('change');            // shows the unit beside Quantity
      r.find('.rmp-qty').val(it.quantity);
      r.find('.rmp-cost').val(it.costeach);
      r.find('.rmp-exp').val(it.expiredate || '');
      rmpSet(r.find('.rmp-acc'), it.debitaccountid);
    }

    // Edit mode: the same modal, filled with the saved purchase
    function openPurchaseEdit(id, back) {
      if (rmpOpening) { return; }
      rmpOpening = true;
      farmPost({ action: 'purchaseedit', id: id }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        var p = res.data.purchase;
        rmpEditId = id; rmpBack = back || '';
        $('#modalTitle-rmp').text('Edit Raw Material Purchase #' + id);
        $('#form-rmp')[0].reset();
        $('#form-rmp .is-invalid').removeClass('is-invalid');
        $('#rmpLines').empty();
        rmpSet($('#rmp-supplier'), p.supplierid);
        $('#rmp-date').val(p.purchasedate);
        $('#rmp-reference').val(p.reference);
        $('#rmp-note').val(p.note);
        $.each(res.data.items, function (i, it) { rmpFillLine(it); });
        $('#rmp-paid').val(p.paidamount);
        rmpSet($('#rmp-paidfrom'), p.paidfromaccountid);
        rmpSet($('#rmp-payable'), p.payableaccountid);
        rmpRecalc();
        $('#form-rmp').trigger('change');               // refreshes the journal entry preview
        gotoModal('#modal-rmp');
      }).always(function () { rmpOpening = false; });
    }

    $('#rmPurchase').on('click', rmpOpen);
    $('#rmpAddLine').on('click', function () { rmpAddLine().find('.rmp-mat').trigger('focus'); });
    $('#rmpLines').on('input change', '.rmp-qty, .rmp-cost', rmpRecalc);
    $('#rmp-paid').on('input change', rmpRecalc);
    // The unit of the chosen raw material shows beside Quantity
    $('#rmpLines').on('change', '.rmp-mat', function () {
      $(this).closest('tr').find('.rmp-unit').text($(this).find('option:selected').attr('data-unit') || 'unit');
    });
    $('#form-rmp').on('input change', '.form-control', function () { $(this).removeClass('is-invalid'); });
    $('#rmpLines').on('click', '.rmp-del', function () {
      if ($('#rmpLines .rmp-line').length === 1) { toastr.warning('A purchase needs at least one item.'); return; }
      $(this).closest('tr').remove();
      rmpRecalc();
    });

    $('#form-rmp').on('submit', function (e) {
      e.preventDefault();
      var ok = true, first = null;
      function bad($el) { $el.addClass('is-invalid'); if (!first) { first = $el; } ok = false; }
      $(this).find('.is-invalid').removeClass('is-invalid');

      if ($('#rmp-supplier').val() === '') { bad($('#rmp-supplier')); }
      if ($('#rmp-date').val() === '')     { bad($('#rmp-date')); }

      var items = [];
      $('#rmpLines .rmp-line').each(function () {
        var r = $(this), q = parseFloat(r.find('.rmp-qty').val()), c = parseFloat(r.find('.rmp-cost').val());
        if (r.find('.rmp-mat').val() === '') { bad(r.find('.rmp-mat')); }
        if (!(q > 0))                        { bad(r.find('.rmp-qty')); }
        if (isNaN(c) || c < 0)               { bad(r.find('.rmp-cost')); }
        if (r.find('.rmp-acc').val() === '') { bad(r.find('.rmp-acc')); }
        items.push({
          rawmaterialid: r.find('.rmp-mat').val(), quantity: r.find('.rmp-qty').val(), costeach: r.find('.rmp-cost').val(),
          expiredate: r.find('.rmp-exp').val(), debitaccountid: r.find('.rmp-acc').val()
        });
      });

      var total = parseFloat($('#rmp-total').val()) || 0, paid = parseFloat($('#rmp-paid').val());
      if (isNaN(paid) || paid < 0 || paid > total) {
        bad($('#rmp-paid'));
      } else {
        if (paid > 0 && $('#rmp-paidfrom').val() === '')       { bad($('#rmp-paidfrom')); }
        if (total - paid > 0 && $('#rmp-payable').val() === '') { bad($('#rmp-payable')); }
      }

      if (!ok) { first.trigger('focus'); toastr.warning('Please correct the highlighted fields.'); return; }

      var editing = rmpEditId > 0, data = {
        action: editing ? 'purchaseupdate' : 'purchasesave',
        supplierid: $('#rmp-supplier').val(),
        purchasedate: $('#rmp-date').val(),
        reference: $.trim($('#rmp-reference').val()),
        note: $.trim($('#rmp-note').val()),
        paidamount: $('#rmp-paid').val(),
        paidfromaccountid: $('#rmp-paidfrom').val(),
        payableaccountid: $('#rmp-payable').val(),
        items: JSON.stringify(items)
      };
      if (editing) { data.id = rmpEditId; }

      var $btn = $('#rmpSubmit');
      $btn.prop('disabled', true);
      farmPost(data).done(function (res) {
        if (!res.success) {
          if (res.field && $('#' + res.field).length) { $('#' + res.field).addClass('is-invalid').trigger('focus'); }
          toastr.error(res.message);
          return;
        }
        toastr.success(res.message);
        afterChange();
        if (editing) {
          var back = rmpBack;
          rmpBack = '';
          openPurchaseView(res.id, back === '#purchaseViewModal' ? PVBACK : back);   // back to the view or the list, refreshed
        } else {
          $('#modal-rmp').modal('hide');
        }
      }).always(function () { $btn.prop('disabled', false); });
    });

    /* ---------- Delete modal ---------- */
    $('#tbl-rm tbody').on('click', '.btn-del', function () {
      var $tr = $(this).closest('tr'), vals = JSON.parse($tr.attr('data-vals'));
      $('#del-rm').data('id', rowId($tr));
      $('#delName-rm').text(vals[TABS.rm.keys[0]]);
      $('#del-rm').modal('show');
    });
    $('.btn-confirm-del').on('click', function () {
      var p = $(this).attr('data-p'), $btn = $(this);
      if (p !== 'rm') {
        toastr.info('Design only: nothing was deleted.');
        $('#del-' + p).modal('hide');
        return;
      }
      $btn.prop('disabled', true);
      farmPost({ action: 'materialdelete', id: $('#del-rm').data('id') }).done(function (res) {
        $('#del-rm').modal('hide');
        if (!res.success) { toastr.error(res.message); return; }
        toastr.success(res.message);
        farmReload();
      }).always(function () { $btn.prop('disabled', false); });
    });
</script>

<!-- ===================== Quick add (supplier, raw material), supplier balance, modal back navigation ===================== -->
<script nonce="<?= $n ?>">
(function () {
    'use strict';
    var seq = 0;

    function loadBalance() {
        var id = $('#rmp-supplier').val(), $box = $('#rmpSupPos'), my = ++seq;
        if (!id) { $box.prop('hidden', true).empty(); return; }
        $box.prop('hidden', false).text('Loading supplier balance...');
        // In edit mode the purchase being edited is not counted in the balance
        farmPost({ action: 'supplierposition', supplierid: id, purchaseid: rmpEditId || 0 }).done(function (res) {
            if (my !== seq) { return; }
            if (!res.success) { $box.text(res.message); return; }
            var d = res.data;
            var cls = d.status === 'Payable' ? 'st-expired' : (d.status === 'Receivable' ? 'st-soon' : 'st-active');
            $box.empty().append($('<span class="badge">').addClass(cls).text(d.status === 'Settled' ? 'Settled' : d.status + ' ' + d.amount));
            $.each([['Payable (we owe)', d.payable], ['Receivable (supplier owes us)', d.receivable], ['Advance balance', d.advance]], function (i, row) {
                $box.append($('<span class="rmp-balline">').text(row[0] + ': ').append($('<strong>').text(row[1])));
            });
            if (d.partial) {
                $box.append($('<span class="rmp-balline text-danger">').text('Some records could not be read. This balance may be incomplete.'));
            }
        }).fail(function () {
            if (my === seq) { $box.text('The supplier balance could not be loaded.'); }
        });
    }

    function quickAdd(button, panel, action, done) {
        var $panel = $(panel), busy = false;
        $(button).on('click', function () {
            var open = $panel.prop('hidden');
            $panel.find('input').val('').removeClass('is-invalid');
            $panel.prop('hidden', !open);
            if (open) { $panel.find('input').first().trigger('focus'); }
        });
        $panel.on('click', '.rmp-cancel', function () { $panel.prop('hidden', true); });
        $panel.on('click', '.rmp-save', function () {
            if (busy) { return; }
            var $btn = $(this), $name = $panel.find('[data-key="name"]'), data = { action: action };
            $panel.find('input').removeClass('is-invalid').each(function () {
                data[$(this).attr('data-key')] = $.trim($(this).val());
            });
            if (!data.name) {
                $name.addClass('is-invalid').trigger('focus').next('.invalid-feedback').text('Name is required.');
                return;
            }
            busy = true;
            $btn.prop('disabled', true);
            farmPost(data).done(function (res) {
                if (!res.success) {
                    $panel.find('[data-key="' + res.field + '"]').addClass('is-invalid').next('.invalid-feedback').text(res.message);
                    toastr.error(res.message);
                    return;
                }
                $panel.prop('hidden', true);
                toastr.success(res.message);
                done(res);
            }).always(function () { busy = false; $btn.prop('disabled', false); });
        });
    }

    quickAdd('#rmpSupAdd', '#rmpSupPanel', 'suppliersave', function (res) {
        $('#rmp-supplier').append(new Option(res.name, res.id)).val(String(res.id)).trigger('change');
    });

    // A raw material added here is saved already: the Raw Materials table behind refreshes at once
    quickAdd('#rmpMatAdd', '#rmpMatPanel', 'materialsave', function (res) {
        farmRefreshStock();
        // Future lines (template), lines already on screen and the Adjustments form
        function matOption() { var o = new Option(res.name, res.id); o.setAttribute('data-unit', res.unit || ''); return o; }
        document.getElementById('rmpLineTpl').content.querySelector('.rmp-mat').add(matOption());
        $('#rmpLines .rmp-mat').each(function () { this.add(matOption()); });
        document.getElementById('adj-material').add(matOption());
        var $empty = $('#rmpLines .rmp-mat').filter(function () { return !this.value; }).first();
        if (!$empty.length) { $empty = rmpAddLine().find('.rmp-mat'); }
        $empty.val(String(res.id)).trigger('change').trigger('focus');
    });

    $('#rmp-supplier').on('change', loadBalance);

    // Enter inside a panel saves the panel, never the purchase form
    $('#form-rmp').on('keydown', '.rmp-quick input', function (e) {
        if (e.key !== 'Enter') { return; }
        e.preventDefault();
        $(this).closest('.rmp-panel').find('.rmp-save').trigger('click');
    });

    $('#modal-rmp')
        .on('show.bs.modal', function () {
            seq++;
            $('#rmpSupPanel, #rmpMatPanel').prop('hidden', true);
            $('#rmpSupPos').prop('hidden', true).empty();
        })
        .on('shown.bs.modal', function () {
            if (rmpEditId > 0) { loadBalance(); }
            $('#rmp-supplier').trigger('focus');
        })
        // Closed or cancelled: go back to the modal it was opened from (navigation to another modal is handled by gotoModal)
        .on('hidden.bs.modal', function () {
            if (navigating) { return; }
            var b = rmpBack;
            rmpBack = '';
            if (b) { $(b).modal('show'); }
        });
})();
</script>
<script nonce="<?= $n ?>">
(function () {
    'use strict';

    function cents(value) { return Math.round((parseFloat(value) || 0) * 100); }
    function money(c) { return (c / 100).toFixed(2); }
    function accountName(select) {
        return select.value ? select.options[select.selectedIndex].text : 'Account not selected';
    }
    function addRow(name, debit, credit) {
        $('#rmpJournal').append($('<tr>').append(
            $('<td>').toggleClass('rmp-credit-name', credit > 0).text(name),
            $('<td class="text-right">').text(debit > 0 ? money(debit) : ''),
            $('<td class="text-right">').text(credit > 0 ? money(credit) : '')
        ));
    }

    function render() {
        var debits = {}, debitTotal = 0, creditTotal = 0;
        $('#rmpLines .rmp-line').each(function () {
            var amount = cents($(this).find('.rmp-total').val());
            if (amount <= 0) { return; }
            var name = accountName($(this).find('.rmp-acc')[0]);
            debits[name] = (debits[name] || 0) + amount;
        });

        $('#rmpJournal').empty();
        $.each(debits, function (name, amount) {
            addRow(name, amount, 0);
            debitTotal += amount;
        });

        var paid = cents($('#rmp-paid').val());
        var unpaid = debitTotal - paid;
        if (debitTotal === 0) {
            $('#rmpJournal').append($('<tr>').append($('<td colspan="3">').text('Enter the items to see the entry.')));
        } else if (paid < 0 || unpaid < 0) {
            $('#rmpJournal').append($('<tr>').append($('<td colspan="3" class="text-danger">').text('Paid Amount cannot be below 0 or above the Total Amount.')));
        } else {
            if (paid > 0) { addRow(accountName($('#rmp-paidfrom')[0]), 0, paid); creditTotal += paid; }
            if (unpaid > 0) { addRow(accountName($('#rmp-payable')[0]), 0, unpaid); creditTotal += unpaid; }
        }

        $('#rmp-dr-total').text(money(debitTotal));
        $('#rmp-cr-total').text(money(creditTotal));
    }

    // Runs after the existing handlers have recalculated the totals
    $('#form-rmp').on('input change click', render);
    $('#modal-rmp').on('show.bs.modal', render);
})();
</script>

<!-- ===================== Purchases: list, view / print / export, delete (same as livestock.php Purchases) ===================== -->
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

    var PV = { id: 0, data: null };
    var PVBACK = '';
    var pvLoading = false;
    var pvDT = null;
    var purchasesDT = null;
    var adjDT = null;

    function statusCls(s) { return s === 'Paid' ? 'st-active' : (s === 'Partial' ? 'st-soon' : 'st-expired'); }

    // After a purchase or an adjustment is saved, updated or deleted: fresh stock table and fresh lists
    function afterChange() {
      farmRefreshStock();
      if (purchasesDT) { purchasesDT.ajax.reload(null, false); }
      if (adjDT) { adjDT.ajax.reload(null, false); }
    }

    /* ---------- Printing and PDF watermark ---------- */
    function printDoc(cls) {
      var done = function () {
        $('body').removeClass(cls);
        window.removeEventListener('afterprint', done);
      };
      window.addEventListener('afterprint', done);
      $('body').addClass(cls);
      window.print();
    }

    // Logo converted once to a data URL (same origin canvas) for the PDF watermark, text fallback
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
    function pdfWatermark(doc) {
      doc.background = function (page, size) {
        if (WM.url) {
          var w = size.width * 0.6, h = w * WM.ratio;
          return { image: WM.url, width: w, opacity: 0.08, absolutePosition: { x: (size.width - w) / 2, y: (size.height - h) / 2 } };
        }
        return { text: CFG.farm, alignment: 'center', bold: true, fontSize: 48, color: '#9d1d22', opacity: 0.08, margin: [40, size.height / 2 - 30, 40, 0] };
      };
    }

    /* ---------- Purchases list modal ---------- */
    var PEDIT_MSG = 'Edit this purchase';

    function moneyCol(key) {
      return {
        data: key, className: 'text-right text-nowrap',
        render: function (d, type) { return (type === 'sort' || type === 'type') ? Number(d) : fmMoney(d); }
      };
    }

    function purchasesActions(row) {
      var n = Number(row.id);
      return '<button type="button" class="btn btn-info act-btn btn-pu-view" data-id="' + n + '" title="View / Print purchase" aria-label="View purchase #' + n + '"><i class="fas fa-file-invoice" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-secondary act-btn btn-pu-edit" data-id="' + n + '" title="Edit purchase" aria-label="Edit purchase #' + n + '"><i class="fas fa-edit" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-danger act-btn btn-pu-del" data-id="' + n + '" title="Delete purchase" aria-label="Delete purchase #' + n + '"><i class="fas fa-trash" aria-hidden="true"></i></button>';
    }

    function initPurchasesTable() {
      var exp = { columns: [0, 1, 2, 3, 4, 5, 6, 7], orthogonal: 'export' };
      purchasesDT = $('#purchasesTable').DataTable({
        ajax: {
          url: 'farms.php', type: 'POST',
          data: function (d) { d.action = 'purchaseslist'; d.csrf_token = CSRF; },
          cache: false,
          dataSrc: 'data',
          error: function (xhr) { if (window.console) { console.warn('purchases list request failed (HTTP ' + (xhr && xhr.status) + ')'); } toastr.error('The purchases list could not be loaded (HTTP ' + (xhr && xhr.status) + ').'); }
        },
        columns: [
          { data: 'id' },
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

    $('#rmPurchases').on('click', function () { $('#purchasesModal').modal('show'); });
    $('#purchasesModal').on('shown.bs.modal', function () {
      if (!purchasesDT) { initPurchasesTable(); return; }
      purchasesDT.ajax.reload(null, false);
      purchasesDT.columns.adjust();
    });
    $('#purchasesTable tbody').on('click', '.btn-pu-view', function () { openPurchaseView(Number($(this).attr('data-id')), '#purchasesModal'); });
    $('#purchasesTable tbody').on('click', '.btn-pu-edit', function () { openPurchaseEdit(Number($(this).attr('data-id')), '#purchasesModal'); });
    $('#purchasesTable tbody').on('click', '.btn-pu-del', function () {
      var d = purchasesDT.row($(this).closest('tr')).data();
      askPurchaseDelete(Number(d.id), d.suppliername, '#purchasesModal');
    });

    /* ---------- Purchase view modal ---------- */
    function pvTitleText() { return 'Purchase #' + PV.id + ' - ' + CFG.farm; }
    function pvHeaderText() {
      var p = PV.data.purchase;
      return 'Purchase #' + p.id + ' | Supplier: ' + p.suppliername + ' | Date: ' + p.purchasedate + (p.reference ? ' | Reference: ' + p.reference : '');
    }
    function pvTotalsText() {
      var p = PV.data.purchase;
      return 'Total ' + fmMoney(p.total) + ' | Paid ' + fmMoney(p.paid) + ' | Balance due ' + fmMoney(p.balance) + ' (' + p.status + ')';
    }

    function initPurchaseViewTable() {
      var exp = { columns: ':visible' };
      var q = function (t) { return '"' + String(t).replace(/"/g, '""') + '"'; };
      pvDT = $('#pvLinesTable').DataTable({
        data: [], paging: false, searching: false, info: false, ordering: false, autoWidth: false,
        dom: 'Bt',
        columns: [
          { data: 'n' },
          { data: 'name', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          { data: 'quantity', className: 'text-right', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          { data: 'costeach', className: 'text-right', render: function (d) { return fmMoney(d); } },
          { data: 'expiredate', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          { data: 'totalcost', className: 'text-right', render: function (d) { return fmMoney(d); } }
        ],
        buttons: [
          { extend: 'copyHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-copy"></i> Copy', exportOptions: exp,
            title: pvTitleText, messageTop: pvHeaderText, messageBottom: pvTotalsText },
          { extend: 'csvHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-csv"></i> CSV', exportOptions: exp,
            filename: function () { return 'Purchase-' + PV.id; },
            customize: function (csv) { return q(pvTitleText()) + '\n' + q(pvHeaderText()) + '\n' + csv + '\n' + q(pvTotalsText()); } },
          { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', exportOptions: exp,
            filename: function () { return 'Purchase-' + PV.id; }, title: pvTitleText, messageTop: pvHeaderText, messageBottom: pvTotalsText },
          { extend: 'pdfHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF', exportOptions: exp,
            customize: function (doc) { pdfWatermark(doc); },
            filename: function () { return 'Purchase-' + PV.id; }, title: pvTitleText, messageTop: pvHeaderText, messageBottom: pvTotalsText },
          { text: '<i class="fas fa-print"></i> Print', className: 'btn btn-secondary btn-sm', action: function () { printDoc('pview-open'); } }
        ],
        language: { emptyTable: 'No lines' }
      });
      pvDT.buttons().container().appendTo('#pvBtns');
    }

    function coLine() {
      var p = [];
      if (CFG.phone) { p.push('Tel: ' + CFG.phone); }
      if (CFG.email) { p.push(CFG.email); }
      if (CFG.address) { p.push(CFG.address); }
      return p.join(' | ');
    }

    function renderPurchaseView(data) {
      var p = data.purchase;
      PV.id = p.id;
      PV.data = data;
      $('#purchaseViewTitle').text('Purchase #' + p.id);
      $('#pvFarm').text(CFG.farm);
      $('#purchaseViewModal .inv-co').text(coLine());
      if (CFG.logo) {
        $('#pvLogo').attr('src', CFG.logo).prop('hidden', false);
        $('#pvWatermarkText').prop('hidden', true);
        $('#pvWatermark').off('error').on('error', function () {
          $(this).prop('hidden', true);
          $('#pvWatermarkText').text(CFG.farm).prop('hidden', false);
        }).attr('src', CFG.logo).prop('hidden', false);
        loadWatermark();
      } else {
        $('#pvWatermark').prop('hidden', true);
        $('#pvWatermarkText').text(CFG.farm).prop('hidden', false);
      }
      $('#pvNo').text(p.id);
      $('#pvDate').text(p.purchasedate);
      $('#pvSupplier').text(p.suppliername);
      $('#pvRef').text(p.reference || '-');
      $('#pvAccount').text(p.paidfrom || '-');
      $('#pvPayable').text(p.payable || '-');
      $('#pvNote').text(p.note || '-');

      if (!pvDT) { initPurchaseViewTable(); }
      var rows = $.map(data.lines, function (l, i) {
        return { n: i + 1, name: l.name, quantity: l.quantity + ' ' + l.unit, costeach: l.costeach, expiredate: l.expiredate || '-', totalcost: l.totalcost };
      });
      pvDT.clear().rows.add(rows).draw(false);

      $('#pvTotal').text(fmMoney(p.total));
      $('#pvPaid').text(fmMoney(p.paid));
      $('#pvBalance').text(fmMoney(p.balance));
      $('#pvStatus').text(p.status).removeClass('st-active st-soon st-expired').addClass(statusCls(p.status));
    }

    function openPurchaseView(id, back) {
      if (pvLoading) { return; }
      pvLoading = true;
      farmPost({ action: 'purchaseget', id: id }).done(function (res) {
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
      if (delPur.done && t === '#purchaseViewModal') { t = PVBACK; PVBACK = ''; }   // the purchase is gone: skip its view
      delPur.id = 0;
      if (t) { $(t).modal('show'); }
    });

    $('#btnConfirmPDelete').on('click', function () {
      if (delPur.busy || !delPur.id) { return; }
      delPur.busy = true;
      var $btn = $(this).prop('disabled', true);
      farmPost({ action: 'purchasedelete', id: delPur.id }).done(function (res) {
        if (res.success) {
          delPur.done = true;
          toastr.success(res.message);
          afterChange();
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

<!-- ===================== Adjustments: list, new / edit, delete (Raw Materials tab) ===================== -->
<script nonce="<?= $n ?>">
(function () {
    'use strict';

    var adjEditId = 0, adjBack = '', adjOpening = false, adjSeq = 0;
    var adjInfo = null;                       // { qty, cost, avg, unit } of the chosen raw material (the adjustment being edited is not counted)
    var delAdj = { id: 0, back: '', busy: false };

    function typeCls(t) { return t === 'Increase' ? 'adj-inc' : 'adj-dec'; }

    /* ---------- List modal ---------- */
    function adjActions(row) {
      var n = Number(row.id);
      return '<button type="button" class="btn btn-secondary act-btn btn-adj-edit" data-id="' + n + '" title="Edit adjustment" aria-label="Edit adjustment #' + n + '"><i class="fas fa-edit" aria-hidden="true"></i></button>' +
             '<button type="button" class="btn btn-danger act-btn btn-adj-del" data-id="' + n + '" title="Delete adjustment" aria-label="Delete adjustment #' + n + '"><i class="fas fa-trash" aria-hidden="true"></i></button>';
    }

    function initAdjTable() {
      var exp = { columns: [0, 1, 2, 3, 4, 5, 6, 7], orthogonal: 'export' };
      adjDT = $('#adjustmentsTable').DataTable({
        ajax: {
          url: 'farms.php', type: 'POST',
          data: function (d) { d.action = 'adjustmentslist'; d.csrf_token = CSRF; },
          cache: false,
          dataSrc: 'data',
          error: function (xhr) { toastr.error('The adjustments list could not be loaded (HTTP ' + (xhr && xhr.status) + ').'); }
        },
        columns: [
          { data: 'id' },
          { data: 'adjustmentdate', className: 'text-nowrap' },
          { data: 'name', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          { data: 'adjustmenttype', render: function (d, type) { return type === 'display' ? '<span class="badge ' + typeCls(d) + '">' + esc(d) + '</span>' : d; } },
          { data: 'quantity', className: 'text-right text-nowrap', render: function (d, type, row) { return type === 'display' ? esc(d + ' ' + row.unit) : d + ' ' + row.unit; } },
          moneyCol('costeach'), moneyCol('totalcost'),
          { data: 'reason', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
          { data: null, orderable: false, searchable: false, className: 'text-center text-nowrap', render: function (d, type, row) { return adjActions(row); } }
        ],
        order: [[0, 'desc']],
        pageLength: 10,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
        dom: "<'dt-top'<'dt-len'l><'dt-btns'B><'dt-find'f>>" +
             "<'table-scroll'tr>" +
             "<'row mt-2'<'col-md-5'i><'col-md-7'p>>",
        buttons: [
          { extend: 'copyHtml5',  className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-copy"></i> Copy',        title: 'Raw Material Adjustments', exportOptions: exp },
          { extend: 'csvHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-csv"></i> CSV',     filename: 'Raw-Material-Adjustments', exportOptions: exp },
          { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', title: 'Raw Material Adjustments', filename: 'Raw-Material-Adjustments', exportOptions: exp },
          { extend: 'pdfHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF',     title: 'Raw Material Adjustments', filename: 'Raw-Material-Adjustments', orientation: 'landscape', exportOptions: exp },
          { extend: 'print',      className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-print"></i> Print',      title: 'Raw Material Adjustments', exportOptions: exp }
        ],
        language: { search: 'Search:', searchPlaceholder: 'Search adjustments...', emptyTable: 'No adjustments found' }
      });
    }

    $('#rmAdjustments').on('click', function () { $('#adjustmentsModal').modal('show'); });
    $('#adjustmentsModal').on('shown.bs.modal', function () {
      if (!adjDT) { initAdjTable(); return; }
      adjDT.ajax.reload(null, false);
      adjDT.columns.adjust();
    });
    $('#adjNew').on('click', function () { adjOpenNew('#adjustmentsModal'); });
    $('#adjustmentsTable tbody').on('click', '.btn-adj-edit', function () { adjOpenEdit(Number($(this).attr('data-id')), '#adjustmentsModal'); });
    $('#adjustmentsTable tbody').on('click', '.btn-adj-del', function () {
      var d = adjDT.row($(this).closest('tr')).data();
      askAdjDelete(Number(d.id), d.name + ' ' + d.adjustmenttype + ' ' + d.quantity + ' ' + d.unit, '#adjustmentsModal');
    });

    /* ---------- Form: accounts by type, stock info, totals, journal preview ---------- */
    function adjSetCounter(keep) {
      var t = $('#adj-type').val(), $s = $('#adj-counter'), cur = keep == null ? $s.val() : keep;
      $s.empty().append(new Option(t === 'Decrease' ? 'Select loss account' : (t === 'Increase' ? 'Select gain account' : 'Select type first'), ''));
      $.each(ADJ.accounts[t] || [], function (i, a) { $s.append(new Option(a.name, a.id)); });
      $s.val(cur == null || cur === 0 || cur === '0' ? '' : String(cur));
      if ($s.val() === null) { $s.val(''); }

      $('#adj-counter-label').text(t === 'Decrease' ? 'Loss Account (Expense)' : (t === 'Increase' ? 'Gain Account (Revenue)' : 'Gain / Loss Account'));
      // Increase: Debit inventory, Credit gain. Decrease: Debit loss, Credit inventory.
      $('#adj-inv-badge').prop('hidden', !t).text(t === 'Increase' ? 'Debit' : 'Credit').toggleClass('rmp-dr', t === 'Increase').toggleClass('rmp-cr', t === 'Decrease');
      $('#adj-counter-badge').prop('hidden', !t).text(t === 'Increase' ? 'Credit' : 'Debit').toggleClass('rmp-cr', t === 'Increase').toggleClass('rmp-dr', t === 'Decrease');
    }

    function adjRound2(v) { return Math.round((v + 1e-9) * 100) / 100; }

    function adjRecalc() {
      var t = $('#adj-type').val(), q = parseFloat($('#adj-quantity').val()) || 0, total = 0;
      if (t === 'Decrease') {
        if (adjInfo && adjInfo.qty > 0 && q > 0) {
          // The last unit takes the whole remaining stock value, so nothing is left behind
          total = Math.abs(q - adjInfo.qty) < 0.00005 ? adjInfo.cost : q * adjInfo.cost / adjInfo.qty;
          total = adjRound2(Math.max(0, total));
          $('#adj-cost').val(adjRound2(total / q).toFixed(2));
        } else {
          $('#adj-cost').val(adjInfo ? adjInfo.avg.toFixed(2) : '0.00');
        }
      } else {
        total = adjRound2(q * (parseFloat($('#adj-cost').val()) || 0));
      }
      $('#adj-total').val(total.toFixed(2));
      adjRender();
    }

    function adjRender() {
      var t = $('#adj-type').val(), total = Math.round((parseFloat($('#adj-total').val()) || 0) * 100);
      var inv = $('#adj-inventory')[0], ctr = $('#adj-counter')[0], $b = $('#adjJournal').empty(), dr = 0, cr = 0;
      function nm(sel, ph) { return sel.value ? sel.options[sel.selectedIndex].text : ph; }
      function row(name, d, c) {
        $b.append($('<tr>').append(
          $('<td>').toggleClass('rmp-credit-name', c > 0).text(name),
          $('<td class="text-right">').text(d > 0 ? (d / 100).toFixed(2) : ''),
          $('<td class="text-right">').text(c > 0 ? (c / 100).toFixed(2) : '')
        ));
        dr += d; cr += c;
      }
      if (!t || total <= 0) {
        $b.append($('<tr>').append($('<td colspan="3">').text(!t ? 'Choose the type and enter the quantity to see the entry.' : 'No journal entry is written when the total cost is 0.')));
      } else if (t === 'Increase') {
        row(nm(inv, 'Inventory account not selected'), total, 0);
        row(nm(ctr, 'Gain account not selected'), 0, total);
      } else {
        row(nm(ctr, 'Loss account not selected'), total, 0);
        row(nm(inv, 'Inventory account not selected'), 0, total);
      }
      $('#adj-dr-total').text((dr / 100).toFixed(2));
      $('#adj-cr-total').text((cr / 100).toFixed(2));
    }

    // Stock and average cost of the chosen raw material (the adjustment being edited is not counted)
    function adjLoadInfo() {
      var m = $('#adj-material').val(), my = ++adjSeq, $box = $('#adjInfo');
      adjInfo = null;
      if (!m) {
        $box.prop('hidden', true).empty();
        $('#adj-unit').text('unit');
        adjRecalc();
        return $.Deferred().resolve().promise();
      }
      return farmPost({ action: 'adjustmentinfo', rawmaterialid: m, id: adjEditId }).done(function (res) {
        if (my !== adjSeq) { return; }
        if (!res.success) { $box.prop('hidden', false).text(res.message); return; }
        var d = res.data;
        adjInfo = { qty: parseFloat(d.qty) || 0, cost: parseFloat(d.cost) || 0, avg: parseFloat(d.avg) || 0, unit: d.unit };
        $('#adj-unit').text(d.unit || 'unit');
        $box.prop('hidden', false).empty();
        $.each([['Available quantity', d.qtytext + ' ' + d.unit], ['Average cost', fmMoney(d.avg) + ' per ' + d.unit], ['Stock value', fmMoney(d.cost)]], function (i, r) {
          $box.append($('<span class="rmp-balline">').text(r[0] + ': ').append($('<strong>').text(r[1])));
        });
        adjRecalc();
      });
    }

    function adjSyncCost() {
      var dec = $('#adj-type').val() === 'Decrease';
      $('#adj-cost').prop('readonly', dec);
    }

    $('#adj-material').on('change', adjLoadInfo);
    $('#adj-type').on('change', function () {
      var t = $(this).val();
      if (t === 'Increase' && $('#adj-cost').prop('readonly')) { $('#adj-cost').val('0.00'); }   // leaving Decrease: the average cost was only shown
      adjSyncCost();
      adjSetCounter('');
      adjRecalc();
    });
    $('#adj-quantity, #adj-cost').on('input change', adjRecalc);
    $('#adj-inventory, #adj-counter').on('change', adjRender);
    $('#form-adj').on('input change', '.form-control', function () { $(this).removeClass('is-invalid'); });

    /* ---------- Open: new and edit ---------- */
    function adjResetForm() {
      adjSeq++;
      adjInfo = null;
      $('#form-adj')[0].reset();
      $('#form-adj .is-invalid').removeClass('is-invalid');
      $('#adjInfo').prop('hidden', true).empty();
      $('#adj-unit').text('unit');
      $('#adj-cost').prop('readonly', false).val('0.00');
      adjSetCounter('');
    }

    function adjOpenNew(back) {
      adjEditId = 0; adjBack = back || '';
      adjResetForm();
      $('#modalTitle-adj').text('New Raw Material Adjustment');
      $('#adj-date').val(rmpToday());
      adjRecalc();
      gotoModal('#modal-adj');
    }

    function adjOpenEdit(id, back) {
      if (adjOpening) { return; }
      adjOpening = true;
      farmPost({ action: 'adjustmentget', id: id }).done(function (res) {
        if (!res.success) { toastr.error(res.message); return; }
        var a = res.data;
        adjEditId = id; adjBack = back || '';
        adjResetForm();
        $('#modalTitle-adj').text('Edit Raw Material Adjustment #' + id);
        rmpSet($('#adj-material'), a.rawmaterialid);
        $('#adj-type').val(a.adjustmenttype);
        adjSyncCost();
        adjSetCounter(a.counteraccountid);
        $('#adj-date').val(a.adjustmentdate);
        $('#adj-quantity').val(a.quantity);
        $('#adj-cost').val(a.costeach);
        $('#adj-reason').val(a.reason);
        $('#adj-note').val(a.note);
        rmpSet($('#adj-inventory'), a.inventoryaccountid);
        adjRecalc();
        adjLoadInfo();
        gotoModal('#modal-adj');
      }).always(function () { adjOpening = false; });
    }

    // Closed or cancelled: back to the list it was opened from (moving to another modal is handled by gotoModal)
    $('#modal-adj').on('hidden.bs.modal', function () {
      if (navigating) { return; }
      var b = adjBack;
      adjBack = '';
      if (b) { $(b).modal('show'); }
    });

    /* ---------- Save ---------- */
    $('#form-adj').on('submit', function (e) {
      e.preventDefault();
      var ok = true, first = null, t = $('#adj-type').val();
      function bad($el) { $el.addClass('is-invalid'); if (!first) { first = $el; } ok = false; }
      $(this).find('.is-invalid').removeClass('is-invalid');

      if ($('#adj-material').val() === '') { bad($('#adj-material')); }
      if (t === '')                        { bad($('#adj-type')); }
      if ($('#adj-date').val() === '')     { bad($('#adj-date')); }
      if (!(parseFloat($('#adj-quantity').val()) > 0)) { bad($('#adj-quantity')); }
      if (t === 'Increase') {
        var c = parseFloat($('#adj-cost').val());
        if (isNaN(c) || c < 0) { bad($('#adj-cost')); }
      }
      if ($.trim($('#adj-reason').val()) === '') { bad($('#adj-reason')); }
      if ($('#adj-inventory').val() === '')      { bad($('#adj-inventory')); }
      if ($('#adj-counter').val() === '')        { bad($('#adj-counter')); }

      if (t === 'Decrease' && adjInfo && (parseFloat($('#adj-quantity').val()) || 0) - adjInfo.qty > 0.00005) {
        bad($('#adj-quantity'));
        toastr.warning('Not enough stock: only ' + adjInfo.qty + ' ' + adjInfo.unit + ' available.');
      }
      if (!ok) { first.trigger('focus'); toastr.warning('Please correct the highlighted fields.'); return; }

      var $btn = $('#adjSubmit');
      $btn.prop('disabled', true);
      farmPost({
        action: 'adjustmentsave', id: adjEditId,
        rawmaterialid: $('#adj-material').val(), adjustmenttype: t,
        quantity: $('#adj-quantity').val(), costeach: $('#adj-cost').val(),
        adjustmentdate: $('#adj-date').val(), reason: $.trim($('#adj-reason').val()), note: $.trim($('#adj-note').val()),
        inventoryaccountid: $('#adj-inventory').val(), counteraccountid: $('#adj-counter').val()
      }).done(function (res) {
        if (!res.success) {
          if (res.field && $('#' + res.field).length) { $('#' + res.field).addClass('is-invalid').trigger('focus'); }
          toastr.error(res.message);
          return;
        }
        toastr.success(res.message);
        afterChange();
        $('#modal-adj').modal('hide');            // the hidden handler returns to the list
      }).always(function () { $btn.prop('disabled', false); });
    });

    /* ---------- Delete ---------- */
    function askAdjDelete(id, name, back) {
      delAdj = { id: id, back: back || '', busy: false };
      $('#adNo').text('#' + id);
      $('#adName').text(name || '');
      gotoModal('#adjDeleteModal');
    }

    $('#adjDeleteModal').on('hidden.bs.modal', function () {
      if (navigating) { return; }
      var t = delAdj.back;
      delAdj.id = 0;
      if (t) { $(t).modal('show'); }
    });

    $('#btnConfirmADelete').on('click', function () {
      if (delAdj.busy || !delAdj.id) { return; }
      delAdj.busy = true;
      var $btn = $(this).prop('disabled', true);
      farmPost({ action: 'adjustmentdelete', id: delAdj.id }).done(function (res) {
        if (res.success) {
          toastr.success(res.message);
          afterChange();
        } else {
          toastr.error(res.message);
        }
        $('#adjDeleteModal').modal('hide');
      }).fail(function () {
        $('#adjDeleteModal').modal('hide');
      }).always(function () {
        delAdj.busy = false;
        $btn.prop('disabled', false);
      });
    });

    adjRender();
})();
</script>
</body>
</html>
<!-- end of pages/farms.php -->