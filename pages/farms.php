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
 *   Work in Process (prefix wp) SAVES to the database (table `workinprocessbatches`):
 *                               add, edit, delete of the batch header (Batch Name, Start Date, Expected Output, Note).
 *                               Status is always Open for now. Batch No is shown as WIP-<id>, never stored.
 *                               The table also shows Materials Cost, Running Costs and Total Cost of each batch,
 *                               read from the view `workinprocesssummary` (tables `workinprocessmaterials` and
 *                               `workinprocesscosts`). They show 0.00 until the next sections write to those tables.
 *                               A batch that already has materials or costs cannot be deleted.
 *                               NEXT SECTIONS (not here yet): materials used, running costs, transfer, close batch.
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
 * Work in Process batch: header only, so NO journal entry is written (an empty batch has no cost).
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
        'workspace'  => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
    ];

    return '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . ($paths[$name] ?? '') . '</svg>';
}

/* ================================================================
 * 2. TAB DATA (fields). Raw Materials and Work in Process rows come from the database (section 4).
 * Field: [key (= table column), label, type (text|number|qty|money|date|select), options (select only), required, placeholder, max length (text only)]
 * A row is a list of values in the same order as the fields.
 * Type qty = decimal quantity (up to 4 decimals), empty allowed when the field is not required.
 * ============================================================== */

$farmTabs = [
    'rm' => [
        'label' => 'Raw Materials', 'icon' => 'fa-seedling', 'title' => 'Raw Materials List', 'add' => 'Add Raw Material', 'noun' => 'Raw Material',
        'buttons' => [
            ['rmPurchase',    'btn-success',   'fa-shopping-cart', 'Purchase Raw Materials'],
            ['rmPurchases',   'btn-success',   'fa-list',          'Purchases'],
            ['rmMove',        'btn-info',      'fa-exchange-alt',  'Move Items'],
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
            ['batchname',      'Batch Name',      'text', [], true,  'e.g. Galley Batch #1 - Dec 2026'],
            ['startdate',      'Start Date',      'date', [], true],
            ['enddate',        'End Date',        'date', [], false],
            ['expectedoutput', 'Expected Output', 'qty',  [], false],
            ['unit',           'Unit',            'text', [], false, 'e.g. bag, kg', 30],
            ['note',           'Note',            'text', [], false, '', 255],
        ],
        'rows' => [],
        'ids'  => [],
        // Table-only columns: Batch No (WIP-<id>, never stored) after #, then the costs of the batch (view workinprocesssummary)
        // and Status (badge) before Action. The note is only in the form.
        'hideCols'  => ['unit', 'note'],
        'prefixCol' => 'Batch No',
        'extraCols' => ['Materials Cost', 'Running Costs', 'Total Cost', 'Transferred', 'Cost Left', 'Quantity Left', 'Status'],
        'leftCols'  => ['Status'],
        'extras'    => [],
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
            ['fgMove',        'btn-info',      'fa-exchange-alt',        'Move Items'],
            ['fgExpenses',    'btn-secondary', 'fa-receipt',             'Expenses'],
            ['fgAdjustments', 'btn-secondary', 'fa-sliders-h',           'Adjustments'],
        ],
        'fields' => [
            ['name',     'Name',           'text',   [], true],
            ['unit',     'Unit',           'select', ['kg', 'bag', 'litre', 'ton', 'piece', 'tray'], true],
            ['stock',    'Quantity On Hand', 'number', [], true],
            ['cost',     'Cost Each',      'money',  [], true],
            ['price',    'Unit Price',     'money',  [], true],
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
        'qty'    => $v === '' ? '-' : dt_qty($v),
        'date'   => $v === '' ? '-' : $v,
        default  => $v,
    };
}

/** Badge class of a status or stage text. */
function dt_status_cls(string $v): string
{
    return match ($v) {
        'In Stock', 'Available', 'Growing', 'Harvesting', 'Open' => 'st-active',
        'Low Stock', 'Reserved', 'Planting', 'Processing'        => 'st-soon',
        'Out of Stock', 'Sold Out'                               => 'st-expired',
        default                                                  => 'st-inactive',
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
.farm-table th.px-act { width: 120px !important; }
/* Work in Process batch screen */
.wb-sum { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin-bottom: 14px; }
.wb-box { background: var(--surface); border-left: 3px solid var(--brand-accent); padding: 8px 12px; }
.wb-box.warn { border-left-color: var(--warning); }
.wb-box .lbl { font-size: 12px; font-weight: 600; color: var(--muted); text-transform: uppercase; }
.wb-box .val { font-size: 17px; font-weight: 600; color: var(--heading); }
#modal-wb .nav-tabs { margin-bottom: 12px; border-bottom: 2px solid var(--line); }
#modal-wb .nav-tabs .nav-link { color: var(--brand-primary); font-weight: 500; border-radius: 0; border: 0; padding: 8px 18px; }
#modal-wb .nav-tabs .nav-link.active { color: #fff; background: var(--brand-primary); }
.wb-table { font-size: 14px; }
.wb-table thead th { background: var(--surface); color: var(--heading); white-space: nowrap; font-weight: 600; }
.wb-table td { vertical-align: middle; }
#modal-wb .rmp-unit { min-width: 64px; justify-content: center; font-size: 13px; font-weight: 600; background: var(--surface); color: var(--brand-primary); border-radius: 0; }
#modal-wb input[readonly] { background: var(--surface); font-weight: 600; text-align: right; }

/* Purchases list modal (same look as livestock.php) */
#purchasesTable, #pvLinesTable, #adjustmentsTable { width: 100% !important; font-size: 14px; }
#purchasesTable thead th, #pvLinesTable thead th, #adjustmentsTable thead th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); white-space: normal; font-weight: 600; }
#purchasesTable td, #pvLinesTable td, #adjustmentsTable td { vertical-align: middle; padding: .5rem .4rem; }
#purchasesTable td:last-child, #adjustmentsTable td:last-child { white-space: nowrap; font-size: 0; text-align: center; }
#purchasesTable td:last-child .act-btn, #adjustmentsTable td:last-child .act-btn { font-size: 13px; width: 28px; height: 28px; padding: 0; margin: 0 1px; display: inline-flex; align-items: center; justify-content: center; vertical-align: middle; }
#purchasesTable th.px220 { width: 100px !important; }
#adjustmentsTable th.px-adj-act { width: 80px !important; }
#fgpTable { width: 100% !important; font-size: 14px; }
#fgpTable thead th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); white-space: normal; font-weight: 600; }
#fgpTable td { vertical-align: middle; padding: .5rem .4rem; }
#fgpTable td:last-child { white-space: nowrap; font-size: 0; text-align: center; }
#fgpTable td:last-child .act-btn { font-size: 13px; width: 28px; height: 28px; padding: 0; margin: 0 1px; display: inline-flex; align-items: center; justify-content: center; vertical-align: middle; }
#fgpTable th.px-fgp-act { width: 110px !important; }
#fgsTable { width: 100% !important; font-size: 14px; }
#fgsTable thead th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); white-space: normal; font-weight: 600; }
#fgsTable td { vertical-align: middle; padding: .5rem .4rem; }
#fgsTable td:last-child { white-space: nowrap; font-size: 0; text-align: center; }
#fgsTable td:last-child .act-btn { font-size: 13px; width: 28px; height: 28px; padding: 0; margin: 0 1px; display: inline-flex; align-items: center; justify-content: center; vertical-align: middle; }
#fgsTable th.px-fgs-act { width: 110px !important; }
#fgqTable, #fgaTable { width: 100% !important; font-size: 14px; }
#fgqTable thead th, #fgaTable thead th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); white-space: normal; font-weight: 600; }
#fgqTable td, #fgaTable td { vertical-align: middle; padding: .5rem .4rem; }
#fgqTable td:last-child, #fgaTable td:last-child { white-space: nowrap; font-size: 0; text-align: center; }
#fgqTable td:last-child .act-btn, #fgaTable td:last-child .act-btn { font-size: 13px; width: 28px; height: 28px; padding: 0; margin: 0 1px; display: inline-flex; align-items: center; justify-content: center; vertical-align: middle; }
#fgqTable th.px-fgq-act { width: 110px !important; }
#fgaTable th.px-fga-act { width: 80px !important; }
#fga-total, #fga-cost[readonly] { background: var(--surface); font-weight: 600; }
#fga-quantity, #fga-cost, #fga-total { text-align: right; }
#modal-fga .rmp-unit { min-width: 64px; justify-content: center; font-size: 13px; font-weight: 600; background: var(--surface); color: var(--brand-primary); border-radius: 0; }
#fgaInfo { margin: 0 0 1rem; }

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
.select2-container--bootstrap4 .select2-selection { border-radius: 0; min-height: 38px; border-color: var(--line); }
.select2-container--bootstrap4.select2-container--focus .select2-selection, .select2-container--bootstrap4.select2-container--open .select2-selection { border-color: var(--brand-accent); box-shadow: 0 0 0 2px rgba(22,160,74,.35); }
.select2-container--bootstrap4 .select2-dropdown { border-radius: 0; border-color: var(--line); }
.select2-container--bootstrap4 .select2-results__option--highlighted { background: var(--brand-primary); }
.is-invalid + .select2-container--bootstrap4 .select2-selection { border-color: var(--danger); }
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

/* ===== Backend: raw materials, raw material purchases, adjustments, Work in Process batches, quick add supplier, supplier balance ===== */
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
    if ($pdo->inTransaction()) {
        return $fn();
    }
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
 * An Assets account whose dropdownroles lists "wip" (Work in Process) is never a paid-from or inventory account.
 */
function farm_accounts(PDO $pdo): array
{
    // Lookup by accountrole + accounttype. A sub-account without a role uses its parent's role.
    $rows = $pdo->query("SELECT a.accountid, a.accountname, a.accounttype, COALESCE(a.accountrole, p.accountrole) AS role
        FROM accounts a LEFT JOIN accounts p ON p.accountid = a.parentaccountid
        WHERE a.status = 'ON' AND NOT EXISTS (SELECT 1 FROM accounts c WHERE c.parentaccountid = a.accountid) ORDER BY a.code")->fetchAll(PDO::FETCH_ASSOC);
    $map = [
        'Assets'    => ['cash' => 'paidfrom', 'rawmaterialinventory' => 'inventory', 'wip' => 'wip', 'fginventory' => 'fg', 'productinventory' => 'product'],
        'Liability' => ['payable' => 'payable'],
        'Expense'   => ['expense' => 'loss', 'loss' => 'loss', 'cogs' => 'cogs'],
        'Revenue'   => ['gain' => 'gain', 'sales_revenue' => 'revenue'],
    ];
    $out = ['inventory' => [], 'paidfrom' => [], 'payable' => [], 'loss' => [], 'gain' => [], 'wip' => [], 'fg' => [], 'product' => [], 'revenue' => [], 'cogs' => []];
    foreach ($rows as $r) {
        $key = $map[$r['accounttype']][(string)$r['role']] ?? null;
        if ($key !== null) {
            $out[$key][(int)$r['accountid']] = (string)$r['accountname'];
        }
    }

    return $out;
}

function farm_accounts_old(PDO $pdo): array
{
    $rows = $pdo->query("SELECT a.accountid, a.accountname, a.accounttype, a.accountrole, a.dropdownroles FROM accounts a
        WHERE a.status = 'ON' AND a.accounttype IN ('Assets', 'Liability', 'Expense', 'Revenue')
          AND NOT EXISTS (SELECT 1 FROM accounts c WHERE c.parentaccountid = a.accountid) ORDER BY a.code")->fetchAll(PDO::FETCH_ASSOC);
    $out = ['inventory' => [], 'paidfrom' => [], 'payable' => [], 'loss' => [], 'gain' => [], 'wip' => [], 'fg' => [], 'product' => []];
    foreach ($rows as $r) {
        $id    = (int)$r['accountid'];
        $name  = (string)$r['accountname'];
        $roles = array_map('trim', explode(',', strtolower((string)$r['dropdownroles'])));
        if ($r['accounttype'] === 'Assets') {
            if (in_array('fginventory', $roles, true)) {
                $out['fg'][$id] = $name;
                continue;   // Finished Goods Inventory: only used by the transfer form
            }
            if (in_array('wip', $roles, true)) {
                $out['wip'][$id] = $name;
                continue;   // Work in Process account: only used by the Work in Process forms
            }
            if (in_array('productinventory', $roles, true)) {
                $out['product'][$id] = $name;   // Products inventory account (also stays in the inventory list)
            }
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
            $st = $pdo->prepare('SELECT COUNT(*) FROM workinprocessmaterials WHERE rawmaterialid = :i');
            $st->execute(['i' => $id]);
            $inWip = (int)$st->fetchColumn();
            if ($inWip > 0) {
                throw new FarmFail('Cannot delete "' . $name . '": it is used in ' . $inWip . ' Work in Process batch line(s).');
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

/* ---------- Work in Process batches (table workinprocessbatches, header only) ---------- */

/**
 * Add (id = 0) or edit (id > 0) one Work in Process batch. The status is always Open for now.
 * No journal entry: an empty batch has no cost. A Closed batch cannot be edited.
 * The batch name is unique (index uqworkinprocessbatchesbatchname).
 */
function farm_wip_save(PDO $pdo): array
{
    $id       = max(0, (int)($_POST['id'] ?? 0));
    $name     = trim((string)($_POST['name'] ?? ''));
    $start    = trim((string)($_POST['startdate'] ?? ''));
    $end      = trim((string)($_POST['enddate'] ?? ''));
    $expected = trim((string)($_POST['expectedoutput'] ?? ''));
    $unit     = trim((string)($_POST['unit'] ?? ''));
    $note     = trim((string)($_POST['note'] ?? ''));

    if ($name === '' || mb_strlen($name) > 150) {
        throw new FarmFail('Batch name is required (maximum 150 characters).', 'batchname');
    }
    if (!farm_valid_date($start)) {
        throw new FarmFail('A valid start date is required.', 'startdate');
    }
    if ($end !== '' && (!farm_valid_date($end) || $end < $start)) {
        throw new FarmFail('End date must be a valid date, not before the start date.', 'enddate');
    }
    if ($expected !== '' && (!preg_match('/^\d{1,6}(\.\d{1,4})?$/D', $expected) || (float)$expected <= 0)) {
        throw new FarmFail('Expected output must be above 0 (up to 4 decimals), or empty.', 'expectedoutput');
    }
    if (mb_strlen($unit) > 30) {
        throw new FarmFail('Unit is too long (maximum 30 characters).', 'unit');
    }
    if ($expected !== '' && $unit === '') {
        throw new FarmFail('Unit is required when Expected Output is filled.', 'unit');
    }
    if (mb_strlen($note) > 255) {
        throw new FarmFail('Note is too long (maximum 255 characters).', 'note');
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM workinprocessbatches WHERE LOWER(batchname) = LOWER(:n) AND workinprocessbatchid <> :i');
    $st->execute(['n' => $name, 'i' => $id]);
    if ((int)$st->fetchColumn() > 0) {
        throw new FarmFail('A batch named "' . $name . '" already exists.', 'batchname');
    }

    $row = [
        'n' => $name, 's' => $start, 'f' => $end === '' ? null : $end, 'e' => $expected === '' ? null : $expected,
        'u' => $unit === '' ? null : $unit, 't' => $note === '' ? null : $note,
    ];

    try {
        if ($id === 0) {
            // The log line is written after the insert, so it carries the real batch number
            $newId = (int)farm_run($pdo, static function () use ($pdo, $row, $name): int {
                $pdo->prepare('INSERT INTO workinprocessbatches (batchname, startdate, enddate, expectedoutput, unit, note) VALUES (:n, :s, :f, :e, :u, :t)')->execute($row);
                $batchId = (int)$pdo->lastInsertId();
                farm_log($pdo, 'Add', 'Work in Process batch added: WIP-' . $batchId . ' ' . $name);

                return $batchId;
            });

            return ['success' => true, 'message' => 'Work in Process batch WIP-' . $newId . ' added successfully.', 'id' => $newId];
        }

        farm_run($pdo, static function () use ($pdo, $id, $row): void {
            $st = $pdo->prepare('SELECT batchname, status FROM workinprocessbatches WHERE workinprocessbatchid = :i FOR UPDATE');
            $st->execute(['i' => $id]);
            $old = $st->fetch(PDO::FETCH_ASSOC);
            if ($old === false) {
                throw new FarmFail('Batch not found. Refresh the page.', '');
            }
            if ($old['status'] !== 'Open') {
                throw new FarmFail('A closed batch cannot be edited.', '');
            }
            $pdo->prepare('UPDATE workinprocessbatches SET batchname = :n, startdate = :s, enddate = :f, expectedoutput = :e, unit = :u, note = :t WHERE workinprocessbatchid = :i')
                ->execute($row + ['i' => $id]);
            farm_log($pdo, 'Update', 'Work in Process batch updated: WIP-' . $id . ' ' . $old['batchname'] . ' -> ' . $row['n']);
        });
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {   // two people saved the same batch name at the same moment
            throw new FarmFail('A batch named "' . $name . '" already exists.', 'batchname');
        }
        throw $e;
    }

    return ['success' => true, 'message' => 'Work in Process batch WIP-' . $id . ' updated successfully.', 'id' => $id];
}

function farm_wip_save_old(PDO $pdo): array
{
    $id       = max(0, (int)($_POST['id'] ?? 0));
    $name     = trim((string)($_POST['name'] ?? ''));
    $start    = trim((string)($_POST['startdate'] ?? ''));
    $expected = trim((string)($_POST['expectedoutput'] ?? ''));
    $note     = trim((string)($_POST['note'] ?? ''));

    if ($name === '' || mb_strlen($name) > 150) {
        throw new FarmFail('Batch name is required (maximum 150 characters).', 'batchname');
    }
    if (!farm_valid_date($start)) {
        throw new FarmFail('A valid start date is required.', 'startdate');
    }
    if ($expected !== '' && (!preg_match('/^\d{1,6}(\.\d{1,4})?$/D', $expected) || (float)$expected <= 0)) {
        throw new FarmFail('Expected output must be above 0 (up to 4 decimals), or empty.', 'expectedoutput');
    }
    if (mb_strlen($note) > 255) {
        throw new FarmFail('Note is too long (maximum 255 characters).', 'note');
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM workinprocessbatches WHERE LOWER(batchname) = LOWER(:n) AND workinprocessbatchid <> :i');
    $st->execute(['n' => $name, 'i' => $id]);
    if ((int)$st->fetchColumn() > 0) {
        throw new FarmFail('A batch named "' . $name . '" already exists.', 'batchname');
    }

    $row = ['n' => $name, 's' => $start, 'e' => $expected === '' ? null : $expected, 't' => $note === '' ? null : $note];

    try {
        if ($id === 0) {
            // The log line is written after the insert, so it carries the real batch number
            $newId = (int)farm_run($pdo, static function () use ($pdo, $row, $name): int {
                $pdo->prepare('INSERT INTO workinprocessbatches (batchname, startdate, expectedoutput, note) VALUES (:n, :s, :e, :t)')->execute($row);
                $batchId = (int)$pdo->lastInsertId();
                farm_log($pdo, 'Add', 'Work in Process batch added: WIP-' . $batchId . ' ' . $name);

                return $batchId;
            });

            return ['success' => true, 'message' => 'Work in Process batch WIP-' . $newId . ' added successfully.', 'id' => $newId];
        }

        farm_run($pdo, static function () use ($pdo, $id, $row): void {
            $st = $pdo->prepare('SELECT batchname, status FROM workinprocessbatches WHERE workinprocessbatchid = :i FOR UPDATE');
            $st->execute(['i' => $id]);
            $old = $st->fetch(PDO::FETCH_ASSOC);
            if ($old === false) {
                throw new FarmFail('Batch not found. Refresh the page.', '');
            }
            if ($old['status'] !== 'Open') {
                throw new FarmFail('A closed batch cannot be edited.', '');
            }
            $pdo->prepare('UPDATE workinprocessbatches SET batchname = :n, startdate = :s, expectedoutput = :e, note = :t WHERE workinprocessbatchid = :i')
                ->execute($row + ['i' => $id]);
            farm_log($pdo, 'Update', 'Work in Process batch updated: WIP-' . $id . ' ' . $old['batchname'] . ' -> ' . $row['n']);
        });
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {   // two people saved the same batch name at the same moment
            throw new FarmFail('A batch named "' . $name . '" already exists.', 'batchname');
        }
        throw $e;
    }

    return ['success' => true, 'message' => 'Work in Process batch WIP-' . $id . ' updated successfully.', 'id' => $id];
}

/**
 * Delete one Work in Process batch. A closed batch cannot be deleted, and neither can a batch that already has
 * raw materials used (workinprocessmaterials) or running costs (workinprocesscosts): they carry journal entries.
 */
function farm_wip_delete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    try {
        farm_run($pdo, static function () use ($pdo, $id): void {
            $st = $pdo->prepare('SELECT batchname, status FROM workinprocessbatches WHERE workinprocessbatchid = :i FOR UPDATE');
            $st->execute(['i' => $id]);
            $b = $st->fetch(PDO::FETCH_ASSOC);
            if ($b === false) {
                throw new FarmFail('Batch not found. Refresh the page.', '');
            }
            if ($b['status'] !== 'Open') {
                throw new FarmFail('A closed batch cannot be deleted.', '');
            }
            $st = $pdo->prepare('SELECT COUNT(*) FROM workinprocessmaterials WHERE workinprocessbatchid = :i');
            $st->execute(['i' => $id]);
            $materials = (int)$st->fetchColumn();
            if ($materials > 0) {
                throw new FarmFail('Cannot delete WIP-' . $id . ': it has ' . $materials . ' raw material line(s). Remove them first.', '');
            }
            $st = $pdo->prepare('SELECT COUNT(*) FROM workinprocesscosts WHERE workinprocessbatchid = :i');
            $st->execute(['i' => $id]);
            $costs = (int)$st->fetchColumn();
            if ($costs > 0) {
                throw new FarmFail('Cannot delete WIP-' . $id . ': it has ' . $costs . ' running cost line(s). Remove them first.', '');
            }
            $pdo->prepare('DELETE FROM workinprocessbatches WHERE workinprocessbatchid = :i')->execute(['i' => $id]);
            farm_log($pdo, 'Delete', 'Work in Process batch deleted: WIP-' . $id . ' ' . $b['batchname']);
        });
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            throw new FarmFail('This batch is in use and cannot be deleted.', '');
        }
        throw $e;
    }

    return ['success' => true, 'message' => 'Work in Process batch WIP-' . $id . ' deleted successfully.'];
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

        // An edit that lowers or moves a quantity must not leave stock below what later adjustments or batches already used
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
            // The stock it added may already be used by a Decrease adjustment or a batch: then the purchase cannot be deleted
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
            farm_move_guard($pdo, 'RawMaterial', $id);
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
        farm_move_guard($pdo, 'RawMaterial', $id);
        $pdo->prepare('DELETE FROM rawmaterialadjustments WHERE rawmaterialadjustmentid = :i')->execute(['i' => $id]);
        farm_check_stock($pdo, [(int)$a['rawmaterialid']]);
        farm_log($pdo, 'Delete', "Raw material adjustment deleted: #$id {$a['name']} {$a['adjustmenttype']} " . dt_qty($a['quantity']));
    });

    return ['success' => true, 'message' => 'Raw material adjustment #' . $id . ' deleted.'];
}

/* ================================================================
 * Work in Process Part 2: materials used, running costs, transfers to Finished Goods, close batch
 * Journals: wipmaterial (Dr WIP, Cr inventory), wipcost (Dr WIP, Cr paid-from / payable),
 *           wiptransfer (Dr Finished Goods Inventory, Cr WIP). All lines skipbalance = 0.
 * ============================================================== */

/** Lock one batch (FOR UPDATE) and return it. Must be Open unless $mustBeOpen is false. Call inside a transaction. */
function farm_wip_lock(PDO $pdo, int $batchId, bool $mustBeOpen = true): array
{
    $st = $pdo->prepare('SELECT workinprocessbatchid, batchname, startdate, expectedoutput, status FROM workinprocessbatches WHERE workinprocessbatchid = :i FOR UPDATE');
    $st->execute(['i' => $batchId]);
    $b = $st->fetch(PDO::FETCH_ASSOC);
    if ($b === false) {
        throw new FarmFail('Batch not found. Refresh the page.', '');
    }
    if ($mustBeOpen && $b['status'] !== 'Open') {
        throw new FarmFail('A closed batch cannot be changed.', '');
    }

    return $b;
}

/** Cost position of a batch in cents: materials, other costs, already transferred, what is left, and the quantity already transferred. */
function farm_wip_position(PDO $pdo, int $batchId): array
{
    $one = static function (string $sql) use ($pdo, $batchId): array {
        $st = $pdo->prepare($sql);
        $st->execute(['b' => $batchId]);

        return $st->fetch(PDO::FETCH_NUM) ?: [0, 0];
    };
    [$mat]        = $one('SELECT COALESCE(SUM(totalcost), 0), 0 FROM workinprocessmaterials WHERE workinprocessbatchid = :b');
    [$cost]       = $one('SELECT COALESCE(SUM(amount), 0), 0 FROM workinprocesscosts WHERE workinprocessbatchid = :b AND activitytype IS NULL');
    [$act]        = $one('SELECT COALESCE(SUM(amount), 0), 0 FROM workinprocesscosts WHERE workinprocessbatchid = :b AND activitytype IS NOT NULL');
    [$tcost, $tq] = $one('SELECT COALESCE(SUM(totalcost), 0), COALESCE(SUM(quantity), 0) FROM wiptransfers WHERE workinprocessbatchid = :b');
    $m = farm_cents($mat);
    $c = farm_cents($cost);
    $a = farm_cents($act);
    $t = farm_cents($tcost);

    return ['materials' => $m, 'costs' => $c, 'activities' => $a, 'transferred' => $t, 'remaining' => $m + $c + $a - $t, 'qty' => (float)$tq];   // remaining = MATERIAL cost left; running costs stay in WIP
}

/** A change must never leave a batch with more cost transferred than it holds. */
function farm_wip_check_remaining(PDO $pdo, int $batchId): void
{
    if (farm_wip_position($pdo, $batchId)['remaining'] < 0) {
        throw new FarmFail('This change would leave less cost in the batch than was already transferred. Delete the transfer first.', '');
    }
}

/** The Work in Process account to use: the posted one when valid, otherwise the first account with the role wip. */
function farm_wip_account(array $accounts, int $wanted): int
{
    if ($wanted > 0 && isset($accounts['wip'][$wanted])) {
        return $wanted;
    }
    $first = array_key_first($accounts['wip']);
    if ($first === null) {
        throw new FarmFail('No Work in Process account found. Its accountrole must be wip in Chart of Accounts.', '');
    }

    return (int)$first;
}

/** One journal entry. $lines = list of [accountid, debit cents, credit cents]. Nothing is written when the total is 0. */
function farm_wip_journal(PDO $pdo, string $type, int $sourceId, string $date, string $text, int $totalCents, array $lines): void
{
    if ($totalCents <= 0) {
        return;
    }
    $pdo->prepare('INSERT INTO journalentries (entrydate, sourcetype, sourceid, description, totalamount) VALUES (:d, :t, :s, :x, :a)')->execute([
        'd' => $date, 't' => $type, 's' => $sourceId, 'x' => mb_substr($text, 0, 255), 'a' => farm_money($totalCents),
    ]);
    $entry = (int)$pdo->lastInsertId();
    $ins   = $pdo->prepare('INSERT INTO journallines (journalentryid, accountid, debit, credit, skipbalance) VALUES (:j, :a, :dr, :cr, 0)');
    foreach ($lines as [$account, $dr, $cr]) {
        if ($dr > 0 || $cr > 0) {
            $ins->execute(['j' => $entry, 'a' => $account, 'dr' => farm_money($dr), 'cr' => farm_money($cr)]);
        }
    }
}

/** Everything the batch screen needs: header, totals, materials used, other costs, transfers. */
function farm_wip_detail(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    $st = $pdo->prepare('SELECT workinprocessbatchid, batchname, startdate, expectedoutput, status, closeddate, note, enddate, unit FROM workinprocessbatches WHERE workinprocessbatchid = :i');
    $st->execute(['i' => $id]);
    $b = $st->fetch(PDO::FETCH_ASSOC);
    if ($b === false) {
        throw new FarmFail('Batch not found. Refresh the page.', '');
    }
    $list = static function (string $sql) use ($pdo, $id): array {
        $s = $pdo->prepare($sql);
        $s->execute(['b' => $id]);

        return $s->fetchAll(PDO::FETCH_ASSOC);
    };

    $materials = array_map(static fn (array $r): array => [
        'id' => (int)$r['id'], 'date' => (string)$r['usagedate'], 'name' => (string)$r['name'], 'unit' => (string)$r['unit'],
        'quantity' => dt_qty($r['quantity']), 'costeach' => farm_dec($r['costeach']), 'totalcost' => farm_dec($r['totalcost']),
    ], $list('SELECT w.workinprocessmaterialid AS id, w.usagedate, COALESCE(m.rawmaterialname, \'\') AS name, COALESCE(m.unit, \'\') AS unit, w.quantity, w.costeach, w.totalcost
        FROM workinprocessmaterials w LEFT JOIN rawmaterials m ON m.rawmaterialid = w.rawmaterialid
        WHERE w.workinprocessbatchid = :b ORDER BY w.usagedate, w.workinprocessmaterialid'));

    $costs = array_map(static fn (array $r): array => [
        'id' => (int)$r['id'], 'date' => (string)$r['costdate'], 'payee' => (string)$r['payee'], 'description' => (string)$r['description'],
        'amount' => farm_dec($r['amount']), 'paid' => farm_dec($r['paidamount']), 'balance' => farm_dec((float)$r['amount'] - (float)$r['paidamount']),
        'type' => (string)($r['activitytype'] ?? ''), 'paidfrom' => (int)($r['paidfromaccountid'] ?? 0), 'payable' => (int)($r['payableaccountid'] ?? 0), 'note' => (string)($r['note'] ?? ''),
    ], $list('SELECT workinprocesscostid AS id, costdate, payee, description, amount, paidamount, activitytype, paidfromaccountid, payableaccountid, note FROM workinprocesscosts
        WHERE workinprocessbatchid = :b ORDER BY costdate, workinprocesscostid'));

    $transfers = array_map(static fn (array $r): array => [
        'id' => (int)$r['id'], 'date' => (string)$r['transferdate'], 'name' => (string)$r['name'], 'unit' => (string)$r['unit'],
        'quantity' => dt_qty($r['quantity']), 'costeach' => number_format((float)$r['costeach'], 6, '.', ''), 'totalcost' => farm_dec($r['totalcost']), 'final' => (int)$r['isfinal'] === 1,
    ], $list('SELECT t.wiptransferid AS id, t.transferdate, COALESCE(g.finishedgoodname, \'\') AS name, COALESCE(g.unit, \'\') AS unit, t.quantity, t.costeach, t.totalcost, t.isfinal
        FROM wiptransfers t LEFT JOIN finishedgoods g ON g.finishedgoodid = t.finishedgoodid
        WHERE t.workinprocessbatchid = :b ORDER BY t.transferdate, t.wiptransferid'));

    $pos = farm_wip_position($pdo, $id);

    $exM = array_column($list('SELECT workinprocessmaterialid, rawmaterialid, inventoryaccountid, note FROM workinprocessmaterials WHERE workinprocessbatchid = :b'), null, 'workinprocessmaterialid');
    foreach ($materials as &$r) { $r += $exM[$r['id']]; }
    unset($r);
    $exT = array_column($list('SELECT wiptransferid, finishedgoodid, note FROM wiptransfers WHERE workinprocessbatchid = :b'), null, 'wiptransferid');
    foreach ($transfers as &$r) { $r += $exT[$r['id']]; }
    unset($r);

    // Replay the journal in posting order: a transfer takes its share of what existed before it; later costs stay in full
    $cat = [];
    foreach ($costs as $r)     { $cat['wipcost'][$r['id']]     = [$r['type'] !== '' ? 'a' : 'c', farm_cents($r['amount'])]; }
    foreach ($materials as $r) { $cat['wipmaterial'][$r['id']] = ['m', farm_cents($r['totalcost'])]; }
    foreach ($transfers as $r) { $cat['wiptransfer'][$r['id']] = ['t', farm_cents($r['totalcost'])]; }
    $bal = ['a' => 0, 'm' => 0, 'c' => 0];
    $showC = 0;   // running costs shown in the box: reset to 0 by a transfer, later costs added in full
    $ev  = $pdo->query("SELECT sourcetype, sourceid FROM journalentries WHERE sourcetype IN ('wipcost', 'wipmaterial', 'wiptransfer') ORDER BY journalentryid")->fetchAll(PDO::FETCH_NUM);
    foreach ($ev as [$evType, $evId]) {
        if (!isset($cat[$evType][(int)$evId])) {
            continue;   // another batch
        }
        [$k, $c] = $cat[$evType][(int)$evId];
        if ($k !== 't') {
            $bal[$k] += $c;
            if ($k === 'c') { $showC += $c; }
            continue;
        }
        $showC = 0;
        $sum = array_sum($bal);
        if ($sum <= 0) {
            continue;
        }
        $take = min($c, $sum);
        $tc   = min($bal['c'], $take);   // running costs: taken in full by a transfer
        $tm   = ($bal['a'] + $bal['m']) > 0 ? (int)round($bal['m'] * ($take - $tc) / ($bal['a'] + $bal['m'])) : 0;
        $bal['c'] -= $tc;
        $bal['m'] -= $tm;
        $bal['a'] -= $take - $tc - $tm;
    }

    return ['success' => true, 'data' => [
        'batch' => [
            'id' => (int)$b['workinprocessbatchid'], 'no' => 'WIP-' . (int)$b['workinprocessbatchid'], 'name' => (string)$b['batchname'],
            'startdate' => (string)$b['startdate'], 'expected' => $b['expectedoutput'] === null ? '' : farm_qty_plain($b['expectedoutput']),
            'status' => (string)$b['status'], 'closeddate' => (string)($b['closeddate'] ?? ''), 'note' => (string)($b['note'] ?? ''),
            'enddate' => (string)($b['enddate'] ?? ''), 'unit' => (string)($b['unit'] ?? ''),
        ],
        'totals' => [
            'materials' => farm_money($pos['materials']), 'costs' => farm_money($pos['costs']), 'activities' => farm_money($pos['activities']), 'total' => farm_money($pos['materials'] + $pos['costs'] + $pos['activities']),
            'transferred' => farm_money($pos['transferred']), 'remaining' => farm_money($pos['remaining']), 'qty' => dt_qty($pos['qty']),
            'leftact' => farm_money($bal['a']), 'leftmat' => farm_money($bal['m']), 'leftcost' => farm_money($showC),
        ],
        'materials' => $materials, 'costs' => $costs, 'transfers' => $transfers,
    ]];
}

/** Use a raw material in a batch: cost = average cost of the stock (same rule as a Decrease adjustment). Dr WIP, Cr inventory. */
function farm_wip_material_save(PDO $pdo): array
{
    $batchId = max(0, (int)($_POST['batchid'] ?? 0));
    $mat     = max(0, (int)($_POST['rawmaterialid'] ?? 0));
    $qty     = trim((string)($_POST['quantity'] ?? ''));
    $date    = trim((string)($_POST['usagedate'] ?? ''));
    $inv     = (int)($_POST['inventoryaccountid'] ?? 0);
    $note    = trim((string)($_POST['note'] ?? ''));

    if ($mat === 0) {
        throw new FarmFail('Raw material is required.', 'wm-material');
    }
    if (!preg_match('/^\d{1,6}(\.\d{1,4})?$/D', $qty) || (float)$qty <= 0) {
        throw new FarmFail('Quantity must be above 0 (up to 4 decimals).', 'wm-quantity');
    }
    if (!farm_valid_date($date)) {
        throw new FarmFail('A valid usage date is required.', 'wm-date');
    }
    if (mb_strlen($note) > 255) {
        throw new FarmFail('Note is too long (maximum 255 characters).', 'wm-note');
    }
    $accounts = farm_accounts($pdo);
    if (!isset($accounts['inventory'][$inv])) {
        throw new FarmFail('Select the inventory account the raw material is kept in.', 'wm-inventory');
    }
    $wip = farm_wip_account($accounts, (int)($_POST['wipaccountid'] ?? 0));

    $id = (int)farm_run($pdo, static function () use ($pdo, $batchId, $mat, $qty, $date, $inv, $note, $wip): int {
        $b = farm_wip_lock($pdo, $batchId);
        if ($date < (string)$b['startdate']) {
            throw new FarmFail('The usage date cannot be before the batch start date (' . $b['startdate'] . ').', 'wm-date');
        }
        $st = $pdo->prepare('SELECT rawmaterialname FROM rawmaterials WHERE rawmaterialid = :i');
        $st->execute(['i' => $mat]);
        $name = $st->fetchColumn();
        if ($name === false) {
            throw new FarmFail('The selected raw material does not exist.', 'wm-material');
        }

        $qtyF  = (float)$qty;
        $stock = farm_stock($pdo, $mat, 0, true);
        if ($qtyF - $stock['qty'] > 0.00005) {
            throw new FarmFail('Not enough stock: only ' . dt_qty($stock['qty']) . ' ' . $stock['unit'] . ' available.', 'wm-quantity');
        }
        $stockCents = max(0, farm_cents($stock['cost']));
        $totalCents = abs($qtyF - $stock['qty']) < 0.00005
            ? $stockCents
            : ($stock['qty'] > 0 ? (int)round($qtyF * $stockCents / $stock['qty']) : 0);
        $eachCents  = (int)round($totalCents / $qtyF);

        $pdo->prepare('INSERT INTO workinprocessmaterials (workinprocessbatchid, rawmaterialid, quantity, costeach, totalcost, usagedate, inventoryaccountid, wipaccountid, note)
            VALUES (:b, :m, :q, :c, :t, :d, :i, :w, :n)')->execute([
            'b' => $batchId, 'm' => $mat, 'q' => $qty, 'c' => farm_money($eachCents), 't' => farm_money($totalCents),
            'd' => $date, 'i' => $inv, 'w' => $wip, 'n' => $note === '' ? null : $note,
        ]);
        $usageId = (int)$pdo->lastInsertId();

        farm_wip_journal($pdo, 'wipmaterial', $usageId, $date, "WIP-$batchId material #$usageId $name", $totalCents, [[$wip, $totalCents, 0], [$inv, 0, $totalCents]]);
        farm_check_stock($pdo, [$mat]);
        farm_log($pdo, 'Add', "Work in Process material used: WIP-$batchId $name " . dt_qty($qty) . ' ' . $stock['unit']);

        return $usageId;
    });

    return ['success' => true, 'message' => 'Raw material added to WIP-' . $batchId . ' successfully.', 'id' => $id];
}

/** Remove a material line from an open batch: the stock goes back, its journal entry is removed. */
function farm_wip_material_delete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    farm_run($pdo, static function () use ($pdo, $id): void {
        $st = $pdo->prepare('SELECT workinprocessbatchid FROM workinprocessmaterials WHERE workinprocessmaterialid = :i');
        $st->execute(['i' => $id]);
        $batchId = $st->fetchColumn();
        if ($batchId === false) {
            throw new FarmFail('Material line not found. Refresh the page.', '');
        }
        farm_wip_lock($pdo, (int)$batchId);
        $st = $pdo->prepare('SELECT m.rawmaterialname, w.quantity FROM workinprocessmaterials w LEFT JOIN rawmaterials m ON m.rawmaterialid = w.rawmaterialid
            WHERE w.workinprocessmaterialid = :i FOR UPDATE');
        $st->execute(['i' => $id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new FarmFail('Material line not found. Refresh the page.', '');
        }
        farm_journal_delete($pdo, $id, 'wipmaterial');
        $pdo->prepare('DELETE FROM workinprocessmaterials WHERE workinprocessmaterialid = :i')->execute(['i' => $id]);
        farm_wip_check_remaining($pdo, (int)$batchId);
        farm_log($pdo, 'Delete', "Work in Process material removed: WIP-$batchId {$row['rawmaterialname']} " . dt_qty($row['quantity']));
    });

    return ['success' => true, 'message' => 'Material line removed.'];
}

/** Running cost on a batch (labour, transport...): paid now and/or left as payable. Dr WIP, Cr paid-from, Cr payable. */
function farm_wip_cost_save(PDO $pdo): array
{
    $batchId  = max(0, (int)($_POST['batchid'] ?? 0));
    $payee    = trim((string)($_POST['payee'] ?? ''));
    $desc     = trim((string)($_POST['description'] ?? ''));
    $amount   = trim((string)($_POST['amount'] ?? ''));
    $paidRaw  = trim((string)($_POST['paidamount'] ?? ''));
    $paidRaw  = $paidRaw === '' ? '0' : $paidRaw;
    $date     = trim((string)($_POST['costdate'] ?? ''));
    $paidFrom = (int)($_POST['paidfromaccountid'] ?? 0);
    $payable  = (int)($_POST['payableaccountid'] ?? 0);
    $note     = trim((string)($_POST['note'] ?? ''));

    if ($payee === '' || mb_strlen($payee) > 150) {
        throw new FarmFail('Payee is required (maximum 150 characters).', 'wc-payee');
    }
    if ($desc === '' || mb_strlen($desc) > 255) {
        throw new FarmFail('Description is required (maximum 255 characters).', 'wc-description');
    }
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/D', $amount) || (float)$amount <= 0) {
        throw new FarmFail('Amount must be above 0 (up to 2 decimals).', 'wc-amount');
    }
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/D', $paidRaw)) {
        throw new FarmFail('Paid Amount must be 0 or more with up to 2 decimals.', 'wc-paid');
    }
    if (!farm_valid_date($date)) {
        throw new FarmFail('A valid cost date is required.', 'wc-date');
    }
    if (mb_strlen($note) > 255) {
        throw new FarmFail('Note is too long (maximum 255 characters).', 'wc-note');
    }
    $totalCents  = farm_cents($amount);
    $paidCents   = farm_cents($paidRaw);
    if ($paidCents > $totalCents) {
        throw new FarmFail('Paid Amount cannot be above the Amount.', 'wc-paid');
    }
    $unpaidCents = $totalCents - $paidCents;
    $accounts    = farm_accounts($pdo);
    if ($paidCents > 0 && !isset($accounts['paidfrom'][$paidFrom])) {
        throw new FarmFail('Select the account the payment came from.', 'wc-paidfrom');
    }
    if ($unpaidCents > 0 && !isset($accounts['payable'][$payable])) {
        throw new FarmFail('Select the payable account for the unpaid part.', 'wc-payable');
    }
    $wip = farm_wip_account($accounts, (int)($_POST['wipaccountid'] ?? 0));

    $id = (int)farm_run($pdo, static function () use ($pdo, $batchId, $payee, $desc, $amount, $paidRaw, $date, $paidFrom, $payable, $note, $totalCents, $paidCents, $unpaidCents, $wip): int {
        $b = farm_wip_lock($pdo, $batchId);
        if ($date < (string)$b['startdate']) {
            throw new FarmFail('The running cost date cannot be before the batch start date (' . $b['startdate'] . ').', 'wc-date');
        }
        $pdo->prepare('INSERT INTO workinprocesscosts (workinprocessbatchid, payee, description, amount, paidamount, costdate, wipaccountid, paidfromaccountid, payableaccountid, note)
            VALUES (:b, :p, :d, :a, :pa, :cd, :w, :f, :y, :n)')->execute([
            'b' => $batchId, 'p' => $payee, 'd' => $desc, 'a' => farm_money($totalCents), 'pa' => farm_money($paidCents), 'cd' => $date, 'w' => $wip,
            'f' => $paidCents > 0 ? $paidFrom : null, 'y' => $unpaidCents > 0 ? $payable : null, 'n' => $note === '' ? null : $note,
        ]);
        $costId = (int)$pdo->lastInsertId();

        $lines = [[$wip, $totalCents, 0]];
        if ($paidCents > 0) {
            $lines[] = [$paidFrom, 0, $paidCents];
        }
        if ($unpaidCents > 0) {
            $lines[] = [$payable, 0, $unpaidCents];
        }
        farm_wip_journal($pdo, 'wipcost', $costId, $date, "WIP-$batchId running cost #$costId $payee - $desc", $totalCents, $lines);

        if ($paidCents > 0) {
            $pdo->prepare('SELECT accountid FROM accounts WHERE accountid = :a FOR UPDATE')->execute(['a' => $paidFrom]);
            if (farm_balance($pdo, $paidFrom) < 0) {
                throw new FarmFail('Not enough money in the paid-from account.', 'wc-paidfrom');
            }
        }
        farm_log($pdo, 'Add', "Work in Process running cost added: WIP-$batchId $payee " . farm_money($totalCents));

        return $costId;
    });

    return ['success' => true, 'message' => 'Running cost added to WIP-' . $batchId . ' successfully.', 'id' => $id];
}

const FARM_ACTIVITY_TYPES = ['Land Preparation', 'Irrigation', 'Planting', 'Fertilizing', 'Weeding', 'Pest Control', 'Harvesting', 'Other'];

/** Farm activity on an open batch (add id = 0, edit id > 0). Dr WIP, Cr paid-from (paid part), Cr payable (unpaid part). Closed batch = locked. */
function farm_wip_activity_save(PDO $pdo): array
{
    $id       = max(0, (int)($_POST['id'] ?? 0));
    $batchId  = max(0, (int)($_POST['batchid'] ?? 0));
    $type     = trim((string)($_POST['activitytype'] ?? ''));
    $payee    = trim((string)($_POST['payee'] ?? ''));
    $desc     = trim((string)($_POST['description'] ?? ''));
    $amount   = trim((string)($_POST['amount'] ?? ''));
    $paidRaw  = trim((string)($_POST['paidamount'] ?? ''));
    $paidRaw  = $paidRaw === '' ? '0' : $paidRaw;
    $date     = trim((string)($_POST['costdate'] ?? ''));
    $paidFrom = (int)($_POST['paidfromaccountid'] ?? 0);
    $payable  = (int)($_POST['payableaccountid'] ?? 0);
    $note     = trim((string)($_POST['note'] ?? ''));

    if ($type === '' || mb_strlen($type) > 50) {
        throw new FarmFail('Activity type is required (maximum 50 characters).', 'wa-type');
    }
    if ($payee === '' || mb_strlen($payee) > 150) {
        throw new FarmFail('Payee is required (maximum 150 characters).', 'wa-payee');
    }
    if ($desc === '' || mb_strlen($desc) > 255) {
        throw new FarmFail('Description is required (maximum 255 characters).', 'wa-description');
    }
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/D', $amount) || (float)$amount <= 0) {
        throw new FarmFail('Amount must be above 0 (up to 2 decimals).', 'wa-amount');
    }
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/D', $paidRaw)) {
        throw new FarmFail('Paid Amount must be 0 or more with up to 2 decimals.', 'wa-paid');
    }
    if (!farm_valid_date($date)) {
        throw new FarmFail('A valid activity date is required.', 'wa-date');
    }
    if (mb_strlen($note) > 255) {
        throw new FarmFail('Note is too long (maximum 255 characters).', 'wa-note');
    }
    $totalCents = farm_cents($amount);
    $paidCents  = farm_cents($paidRaw);
    if ($paidCents > $totalCents) {
        throw new FarmFail('Paid Amount cannot be above the Amount.', 'wa-paid');
    }
    $unpaidCents = $totalCents - $paidCents;
    $accounts    = farm_accounts($pdo);
    if ($paidCents > 0 && !isset($accounts['paidfrom'][$paidFrom])) {
        throw new FarmFail('Select the account the payment came from.', 'wa-paidfrom');
    }
    if ($unpaidCents > 0 && !isset($accounts['payable'][$payable])) {
        throw new FarmFail('Select the payable account for the unpaid part.', 'wa-payable');
    }
    $wip = farm_wip_account($accounts, (int)($_POST['wipaccountid'] ?? 0));

    $costId = (int)farm_run($pdo, static function () use ($pdo, $id, $batchId, $type, $payee, $desc, $date, $paidFrom, $payable, $note, $totalCents, $paidCents, $unpaidCents, $wip): int {
        $b = farm_wip_lock($pdo, $batchId);   // a Closed batch is refused here
        if ($date < (string)$b['startdate']) {
            throw new FarmFail('The activity date cannot be before the batch start date (' . $b['startdate'] . ').', 'wa-date');
        }
        $vals = [
            't' => $type, 'p' => $payee, 'd' => $desc, 'a' => farm_money($totalCents), 'pa' => farm_money($paidCents), 'cd' => $date, 'w' => $wip,
            'f' => $paidCents > 0 ? $paidFrom : null, 'y' => $unpaidCents > 0 ? $payable : null, 'n' => $note === '' ? null : $note,
        ];
        if ($id > 0) {
            $st = $pdo->prepare('SELECT workinprocesscostid FROM workinprocesscosts WHERE workinprocesscostid = :i AND workinprocessbatchid = :b AND activitytype IS NOT NULL FOR UPDATE');
            $st->execute(['i' => $id, 'b' => $batchId]);
            if ($st->fetchColumn() === false) {
                throw new FarmFail('Farm activity not found. Refresh the page.', '');
            }
            $pdo->prepare('UPDATE workinprocesscosts SET activitytype = :t, payee = :p, description = :d, amount = :a, paidamount = :pa, costdate = :cd,
                wipaccountid = :w, paidfromaccountid = :f, payableaccountid = :y, note = :n WHERE workinprocesscostid = :i')->execute($vals + ['i' => $id]);
            farm_journal_delete($pdo, $id, 'wipcost');
            $cid = $id;
        } else {
            $pdo->prepare('INSERT INTO workinprocesscosts (workinprocessbatchid, activitytype, payee, description, amount, paidamount, costdate, wipaccountid, paidfromaccountid, payableaccountid, note)
                VALUES (:b, :t, :p, :d, :a, :pa, :cd, :w, :f, :y, :n)')->execute($vals + ['b' => $batchId]);
            $cid = (int)$pdo->lastInsertId();
        }

        $lines = [[$wip, $totalCents, 0]];
        if ($paidCents > 0) {
            $lines[] = [$paidFrom, 0, $paidCents];
        }
        if ($unpaidCents > 0) {
            $lines[] = [$payable, 0, $unpaidCents];
        }
        farm_wip_journal($pdo, 'wipcost', $cid, $date, "WIP-$batchId $type #$cid $payee - $desc", $totalCents, $lines);
        farm_wip_check_remaining($pdo, $batchId);

        if ($paidCents > 0) {
            $pdo->prepare('SELECT accountid FROM accounts WHERE accountid = :a FOR UPDATE')->execute(['a' => $paidFrom]);
            if (farm_balance($pdo, $paidFrom) < 0) {
                throw new FarmFail('Not enough money in the paid-from account.', 'wa-paidfrom');
            }
        }
        farm_log($pdo, $id > 0 ? 'Update' : 'Add', ($id > 0 ? 'Work in Process farm activity updated' : 'Work in Process farm activity added') . ": WIP-$batchId $type $payee " . farm_money($totalCents));

        return $cid;
    });

    return ['success' => true, 'message' => 'Farm activity ' . ($id > 0 ? 'updated' : 'added to WIP-' . $batchId) . ' successfully.', 'id' => $costId];
}

/** Remove a cost line from an open batch together with its journal entry. */
function farm_wip_cost_delete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    farm_run($pdo, static function () use ($pdo, $id): void {
        $st = $pdo->prepare('SELECT workinprocessbatchid FROM workinprocesscosts WHERE workinprocesscostid = :i');
        $st->execute(['i' => $id]);
        $batchId = $st->fetchColumn();
        if ($batchId === false) {
            throw new FarmFail('Running cost line not found. Refresh the page.', '');
        }
        farm_wip_lock($pdo, (int)$batchId);
        $st = $pdo->prepare('SELECT payee, amount FROM workinprocesscosts WHERE workinprocesscostid = :i FOR UPDATE');
        $st->execute(['i' => $id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new FarmFail('Running cost line not found. Refresh the page.', '');
        }
        farm_journal_delete($pdo, $id, 'wipcost');
        $pdo->prepare('DELETE FROM workinprocesscosts WHERE workinprocesscostid = :i')->execute(['i' => $id]);
        farm_wip_check_remaining($pdo, (int)$batchId);
        farm_log($pdo, 'Delete', "Work in Process running cost removed: WIP-$batchId {$row['payee']} " . farm_dec($row['amount']));
    });

    return ['success' => true, 'message' => 'Running cost line removed.'];
}

/** Edit a material, running cost or transfer line: remove it, save it again, keep its number. */
function farm_wip_replace(PDO $pdo): array
{
    [$table, $pk, $source, $save] = match ((string)($_POST['type'] ?? '')) {
        'wipmatsave'      => ['workinprocessmaterials', 'workinprocessmaterialid', 'wipmaterial', 'farm_wip_material_save'],
        'wipcostsave'     => ['workinprocesscosts', 'workinprocesscostid', 'wipcost', 'farm_wip_cost_save'],
        'wiptransfersave' => ['wiptransfers', 'wiptransferid', 'wiptransfer', 'farm_wip_transfer_save'],
        default           => throw new FarmFail('Unknown record type.', ''),
    };
    $id      = max(0, (int)($_POST['id'] ?? 0));
    $batchId = max(0, (int)($_POST['batchid'] ?? 0));

    farm_run($pdo, static function () use ($pdo, $table, $pk, $source, $save, $id, $batchId): void {
        farm_wip_lock($pdo, $batchId);
        $st = $pdo->prepare("SELECT * FROM $table WHERE $pk = :i AND workinprocessbatchid = :b FOR UPDATE");
        $st->execute(['i' => $id, 'b' => $batchId]);
        $old = $st->fetch(PDO::FETCH_ASSOC);
        if ($old === false || ($source === 'wipcost' && $old['activitytype'] !== null)) {
            throw new FarmFail('Line not found. Refresh the page.', '');
        }
        if ($source === 'wiptransfer') {
            $st = $pdo->prepare('SELECT MAX(wiptransferid) FROM wiptransfers WHERE workinprocessbatchid = :b');
            $st->execute(['b' => $batchId]);
            if ((int)$st->fetchColumn() !== $id) {
                throw new FarmFail('Only the latest transfer can be edited.', '');
            }
        }
        $st = $pdo->prepare('SELECT journalentryid FROM journalentries WHERE sourcetype = :s AND sourceid = :i');
        $st->execute(['s' => $source, 'i' => $id]);
        $entry = (int)$st->fetchColumn();

        farm_journal_delete($pdo, $id, $source);
        $pdo->prepare("DELETE FROM $table WHERE $pk = :i")->execute(['i' => $id]);
        $new = (int)$save($pdo)['id'];
        $pdo->prepare("UPDATE $table SET $pk = :o WHERE $pk = :n")->execute(['o' => $id, 'n' => $new]);

        // Materials and costs keep their place in the journal order (journal lines follow by cascade)
        $keep = $entry > 0 && $source !== 'wiptransfer' ? "journalentryid = $entry, " : '';
        $pdo->prepare("UPDATE journalentries SET {$keep}sourceid = :o, description = REPLACE(description, :f, :t)
            WHERE sourcetype = :s AND sourceid = :n")->execute(['o' => $id, 'f' => "#$new ", 't' => "#$id ", 's' => $source, 'n' => $new]);

        farm_wip_check_remaining($pdo, $batchId);
        if ($source === 'wipmaterial') {
            farm_check_stock($pdo, [(int)$old['rawmaterialid']]);
        } elseif ($source === 'wiptransfer') {
            farm_fg_check_stock($pdo, [(int)$old['finishedgoodid']]);
        }
        farm_log($pdo, 'Update', "Work in Process line edited: WIP-$batchId $source #$id");
    });

    return ['success' => true, 'message' => 'Line #' . $id . ' updated.', 'id' => $id];
}

/** Reopen a closed batch. */
function farm_wip_reopen(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    farm_run($pdo, static function () use ($pdo, $id): void {
        $b = farm_wip_lock($pdo, $id, false);
        if ($b['status'] !== 'Closed') {
            throw new FarmFail('This batch is not closed.', '');
        }
        $pdo->prepare("UPDATE workinprocessbatches SET status = 'Open', closeddate = NULL WHERE workinprocessbatchid = :i")->execute(['i' => $id]);
        farm_log($pdo, 'Update', 'Work in Process batch reopened: WIP-' . $id . ' ' . $b['batchname']);
    });

    return ['success' => true, 'message' => 'Batch WIP-' . $id . ' reopened.'];
}

/** Quick add of a finished good (name + unit) for the transfer form. */
function farm_fg_quick_save(PDO $pdo): array
{
    $name = trim((string)($_POST['name'] ?? ''));
    $unit = trim((string)($_POST['unit'] ?? ''));
    if ($name === '' || mb_strlen($name) > 150) {
        throw new FarmFail('Finished good name is required (maximum 150 characters).', 'name');
    }
    if ($unit === '' || mb_strlen($unit) > 30) {
        throw new FarmFail('Unit is required (maximum 30 characters), for example bag or kg.', 'unit');
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM finishedgoods WHERE LOWER(finishedgoodname) = LOWER(:n)');
    $st->execute(['n' => $name]);
    if ((int)$st->fetchColumn() > 0) {
        throw new FarmFail('A finished good named "' . $name . '" already exists.', 'name');
    }
    $id = farm_insert($pdo, 'INSERT INTO finishedgoods (finishedgoodname, unit) VALUES (:n, :u)', ['n' => $name, 'u' => $unit], 'Finished good added: ' . $name . ' (' . $unit . ')');

    return ['success' => true, 'message' => 'Finished good added successfully.', 'id' => $id, 'name' => $name, 'unit' => $unit];
}

/**
 * Transfer output of a batch to Finished Goods. Dr Finished Goods Inventory, Cr Work in Process.
 * Partial: cost = cost left x quantity / expected output still to come. Final: takes all the cost left (WIP reaches 0).
 */
function farm_wip_transfer_save(PDO $pdo): array
{
    $batchId = max(0, (int)($_POST['batchid'] ?? 0));
    $good    = max(0, (int)($_POST['finishedgoodid'] ?? 0));
    $qty     = trim((string)($_POST['quantity'] ?? ''));
    $date    = trim((string)($_POST['transferdate'] ?? ''));
    $final   = (string)($_POST['isfinal'] ?? '0') === '1';
    $note    = trim((string)($_POST['note'] ?? ''));

    if ($good === 0) {
        throw new FarmFail('Finished good is required.', 'wt-good');
    }
    if (!preg_match('/^\d{1,6}(\.\d{1,4})?$/D', $qty) || (float)$qty <= 0) {
        throw new FarmFail('Quantity must be above 0 (up to 4 decimals).', 'wt-quantity');
    }
    if (!farm_valid_date($date)) {
        throw new FarmFail('A valid transfer date is required.', 'wt-date');
    }
    if (mb_strlen($note) > 255) {
        throw new FarmFail('Note is too long (maximum 255 characters).', 'wt-note');
    }
    $accounts = farm_accounts($pdo);
    $wip      = farm_wip_account($accounts, (int)($_POST['wipaccountid'] ?? 0));
    $fgAcc    = array_key_first($accounts['fg']);
    if ($fgAcc === null) {
        throw new FarmFail('No Finished Goods Inventory account found. Its accountrole must be fginventory in Chart of Accounts.', '');
    }
    $fgAcc = (int)$fgAcc;

    $id = (int)farm_run($pdo, static function () use ($pdo, $batchId, $good, $qty, $date, $final, $note, $wip, $fgAcc): int {
        $b = farm_wip_lock($pdo, $batchId);
        if ($date < (string)$b['startdate']) {
            throw new FarmFail('The transfer date cannot be before the batch start date (' . $b['startdate'] . ').', 'wt-date');
        }
        $st = $pdo->prepare('SELECT finishedgoodname, unit FROM finishedgoods WHERE finishedgoodid = :i FOR UPDATE');
        $st->execute(['i' => $good]);
        $g = $st->fetch(PDO::FETCH_ASSOC);
        if ($g === false) {
            throw new FarmFail('The selected finished good does not exist.', 'wt-good');
        }

        $qtyF         = (float)$qty;
        $pos          = farm_wip_position($pdo, $batchId);
        $matLeftCents = max(0, $pos['remaining']);   // MATERIAL cost left in the batch (running costs are never transferred)
        if ($final) {
            $totalCents = $matLeftCents;
        } else {
            if ($matLeftCents <= 0) {
                throw new FarmFail('This batch has no material cost left to transfer. Use raw materials first, or tick Final transfer.', 'wt-quantity');
            }
            $expected = (float)($b['expectedoutput'] ?? 0);
            if ($expected <= 0) {
                throw new FarmFail('Set the Expected Output of the batch first (Edit), or tick Final transfer.', 'wt-quantity');
            }
            $remQty = $expected - $pos['qty'];
            if ($remQty <= 0.00005) {
                throw new FarmFail('The expected output was already transferred. Tick Final transfer to move the material cost that is left.', 'wt-quantity');
            }
            $left       = farm_wip_left($pdo, $batchId);
            $share      = min(1.0, $qtyF / $remQty);
            $totalCents = min($matLeftCents, $left['c'] + (int)round($left['a'] * $share) + (int)round($left['m'] * $share));   // running costs 100% + (activities + materials) x quantity / expected quantity left
        }
        $eachCost = farm_unit_cost($totalCents, $qtyF);   // 6 decimals

        $pdo->prepare('INSERT INTO wiptransfers (workinprocessbatchid, finishedgoodid, quantity, costeach, totalcost, transferdate, isfinal, inventoryaccountid, wipaccountid, note)
            VALUES (:b, :g, :q, :c, :t, :d, :f, :i, :w, :n)')->execute([
            'b' => $batchId, 'g' => $good, 'q' => $qty, 'c' => $eachCost, 't' => farm_money($totalCents), 'd' => $date,
            'f' => $final ? 1 : 0, 'i' => $fgAcc, 'w' => $wip, 'n' => $note === '' ? null : $note,
        ]);
        $tid = (int)$pdo->lastInsertId();

        // Dr Finished Goods Inventory, Cr Work in Process: MATERIAL cost only
        farm_wip_journal($pdo, 'wiptransfer', $tid, $date, "WIP-$batchId transfer #$tid to {$g['finishedgoodname']}", $totalCents, [[$fgAcc, $totalCents, 0], [$wip, 0, $totalCents]]);
        farm_log($pdo, 'Add', "Work in Process transfer: WIP-$batchId -> {$g['finishedgoodname']} " . dt_qty($qty) . ' ' . $g['unit']);

        return $tid;
    });

    return ['success' => true, 'message' => 'Transfer #' . $id . ' from WIP-' . $batchId . ' saved successfully.', 'id' => $id];
}

/** What is left in a batch after its transfers, in cents: a = farm activities, m = raw materials, c = running costs.
 *  A transfer takes ALL the running costs (box back to $0.00) plus its share of activities and materials; later costs stay in full. */
function farm_wip_left(PDO $pdo, int $batchId): array
{
    $rows = static function (string $sql) use ($pdo, $batchId): array {
        $st = $pdo->prepare($sql);
        $st->execute(['b' => $batchId]);

        return $st->fetchAll(PDO::FETCH_NUM);
    };
    $cat = [];
    foreach ($rows('SELECT workinprocesscostid, activitytype, amount FROM workinprocesscosts WHERE workinprocessbatchid = :b') as [$i, $type, $amt]) {
        $cat['wipcost'][(int)$i] = [((string)($type ?? '')) !== '' ? 'a' : 'c', farm_cents($amt)];
    }
    foreach ($rows('SELECT workinprocessmaterialid, totalcost FROM workinprocessmaterials WHERE workinprocessbatchid = :b') as [$i, $amt]) {
        $cat['wipmaterial'][(int)$i] = ['m', farm_cents($amt)];
    }
    foreach ($rows('SELECT wiptransferid, totalcost FROM wiptransfers WHERE workinprocessbatchid = :b') as [$i, $amt]) {
        $cat['wiptransfer'][(int)$i] = ['t', farm_cents($amt)];
    }
    $bal = ['a' => 0, 'm' => 0, 'c' => 0];
    $ev  = $pdo->query("SELECT sourcetype, sourceid FROM journalentries WHERE sourcetype IN ('wipcost', 'wipmaterial', 'wiptransfer') ORDER BY journalentryid")->fetchAll(PDO::FETCH_NUM);
    foreach ($ev as [$evType, $evId]) {
        if (!isset($cat[$evType][(int)$evId])) {
            continue;   // another batch
        }
        [$k, $c] = $cat[$evType][(int)$evId];
        if ($k !== 't') {
            $bal[$k] += $c;
            continue;
        }
        $sum = array_sum($bal);
        if ($sum <= 0) {
            continue;
        }
        $take = min($c, $sum);
        $tc   = min($bal['c'], $take);   // running costs: taken in full
        $am   = $bal['a'] + $bal['m'];
        $tm   = $am > 0 ? (int)round($bal['m'] * ($take - $tc) / $am) : 0;
        $bal['c'] -= $tc;
        $bal['m'] -= $tm;
        $bal['a'] -= $take - $tc - $tm;
    }

    return $bal;
}

/** Unit cost with 6 decimals from a total in cents and a quantity (never rounded to 2 decimals). */
function farm_unit_cost(int $totalCents, float $qty): string
{
    $each = $qty > 0 ? ($totalCents / 100) / $qty : 0.0;   // total / quantity, never rounded to cents
if ($each > 99999999.999999) {
    throw new FarmFail('The unit cost is too large for this quantity. Check the quantity.', 'wt-quantity');
}
return number_format($each, 6, '.', '');
}

function farm_wip_transfer_save_old(PDO $pdo): array
{
    $batchId = max(0, (int)($_POST['batchid'] ?? 0));
    $good    = max(0, (int)($_POST['finishedgoodid'] ?? 0));
    $qty     = trim((string)($_POST['quantity'] ?? ''));
    $date    = trim((string)($_POST['transferdate'] ?? ''));
    $final   = (string)($_POST['isfinal'] ?? '0') === '1';
    $note    = trim((string)($_POST['note'] ?? ''));

    if ($good === 0) {
        throw new FarmFail('Finished good is required.', 'wt-good');
    }
    if (!preg_match('/^\d{1,6}(\.\d{1,4})?$/D', $qty) || (float)$qty <= 0) {
        throw new FarmFail('Quantity must be above 0 (up to 4 decimals).', 'wt-quantity');
    }
    if (!farm_valid_date($date)) {
        throw new FarmFail('A valid transfer date is required.', 'wt-date');
    }
    if (mb_strlen($note) > 255) {
        throw new FarmFail('Note is too long (maximum 255 characters).', 'wt-note');
    }
    $accounts = farm_accounts($pdo);
    $wip      = farm_wip_account($accounts, (int)($_POST['wipaccountid'] ?? 0));
    $fgAcc    = array_key_first($accounts['fg']);
    if ($fgAcc === null) {
        throw new FarmFail('No Finished Goods Inventory account found. Its accountrole must be fginventory in Chart of Accounts.', '');
    }
    $fgAcc = (int)$fgAcc;

    $id = (int)farm_run($pdo, static function () use ($pdo, $batchId, $good, $qty, $date, $final, $note, $wip, $fgAcc): int {
        $b = farm_wip_lock($pdo, $batchId);
        if ($date < (string)$b['startdate']) {
            throw new FarmFail('The transfer date cannot be before the batch start date (' . $b['startdate'] . ').', 'wt-date');
        }
        $st = $pdo->prepare('SELECT finishedgoodname, unit FROM finishedgoods WHERE finishedgoodid = :i FOR UPDATE');
        $st->execute(['i' => $good]);
        $g = $st->fetch(PDO::FETCH_ASSOC);
        if ($g === false) {
            throw new FarmFail('The selected finished good does not exist.', 'wt-good');
        }

        $qtyF      = (float)$qty;
        $pos       = farm_wip_position($pdo, $batchId);
        $remaining = $pos['remaining'];
        if ($final) {
            $totalCents = max(0, $remaining);
        } else {
            if ($remaining <= 0) {
                throw new FarmFail('This batch has no cost left to transfer. Add materials or costs first, or tick Final transfer.', 'wt-quantity');
            }
            $expected = (float)($b['expectedoutput'] ?? 0);
            if ($expected <= 0) {
                throw new FarmFail('Set the Expected Output of the batch first (Edit), or tick Final transfer.', 'wt-quantity');
            }
            $remQty = $expected - $pos['qty'];
            if ($remQty <= 0.00005) {
                throw new FarmFail('The expected output was already transferred. Tick Final transfer to move the cost that is left.', 'wt-quantity');
            }
            $totalCents = (int)round($remaining * min(1.0, $qtyF / $remQty));
        }
        $eachCents = (int)round($totalCents / $qtyF);

        $pdo->prepare('INSERT INTO wiptransfers (workinprocessbatchid, finishedgoodid, quantity, costeach, totalcost, transferdate, isfinal, inventoryaccountid, wipaccountid, note)
            VALUES (:b, :g, :q, :c, :t, :d, :f, :i, :w, :n)')->execute([
            'b' => $batchId, 'g' => $good, 'q' => $qty, 'c' => farm_money($eachCents), 't' => farm_money($totalCents), 'd' => $date,
            'f' => $final ? 1 : 0, 'i' => $fgAcc, 'w' => $wip, 'n' => $note === '' ? null : $note,
        ]);
        $tid = (int)$pdo->lastInsertId();

        farm_wip_journal($pdo, 'wiptransfer', $tid, $date, "WIP-$batchId transfer #$tid to {$g['finishedgoodname']}", $totalCents, [[$fgAcc, $totalCents, 0], [$wip, 0, $totalCents]]);
        farm_log($pdo, 'Add', "Work in Process transfer: WIP-$batchId -> {$g['finishedgoodname']} " . dt_qty($qty) . ' ' . $g['unit']);

        return $tid;
    });

    return ['success' => true, 'message' => 'Transfer #' . $id . ' from WIP-' . $batchId . ' saved successfully.', 'id' => $id];
}

/** Delete a transfer (open batch only). Refused when the finished goods it added were already sold (stock would go negative). */
function farm_wip_transfer_delete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    farm_run($pdo, static function () use ($pdo, $id): void {
        $st = $pdo->prepare('SELECT workinprocessbatchid FROM wiptransfers WHERE wiptransferid = :i');
        $st->execute(['i' => $id]);
        $batchId = $st->fetchColumn();
        if ($batchId === false) {
            throw new FarmFail('Transfer not found. Refresh the page.', '');
        }
        farm_wip_lock($pdo, (int)$batchId);
        $st = $pdo->prepare('SELECT t.finishedgoodid, t.quantity, g.finishedgoodname FROM wiptransfers t LEFT JOIN finishedgoods g ON g.finishedgoodid = t.finishedgoodid
            WHERE t.wiptransferid = :i FOR UPDATE');
        $st->execute(['i' => $id]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if ($t === false) {
            throw new FarmFail('Transfer not found. Refresh the page.', '');
        }
        farm_journal_delete($pdo, $id, 'wiptransfer');
        $pdo->prepare('DELETE FROM wiptransfers WHERE wiptransferid = :i')->execute(['i' => $id]);
        $st = $pdo->prepare('SELECT availablequantity FROM finishedgoodstock WHERE finishedgoodid = :g');
        $st->execute(['g' => $t['finishedgoodid']]);
        $left = $st->fetchColumn();
        if ($left !== false && (float)$left < -0.00005) {
            throw new FarmFail('Cannot delete: the finished goods from this transfer were already used or sold.', '');
        }
        farm_log($pdo, 'Delete', "Work in Process transfer deleted: WIP-$batchId #$id {$t['finishedgoodname']} " . dt_qty($t['quantity']));
    });

    return ['success' => true, 'message' => 'Transfer #' . $id . ' deleted.'];
}

/** Close a batch: allowed only when no cost is left in it (the last transfer must be Final). A closed batch is locked. */
function farm_wip_close(PDO $pdo): array
{
    $id   = max(0, (int)($_POST['id'] ?? 0));
    $date = trim((string)($_POST['closeddate'] ?? ''));
    $date = $date === '' ? date('Y-m-d') : $date;
    if (!farm_valid_date($date)) {
        throw new FarmFail('A valid close date is required.', '');
    }
    farm_run($pdo, static function () use ($pdo, $id, $date): void {
        $b = farm_wip_lock($pdo, $id);
        if ($date < (string)$b['startdate']) {
            throw new FarmFail('The close date cannot be before the batch start date (' . $b['startdate'] . ').', '');
        }
        $left = farm_wip_position($pdo, $id)['remaining'];
        if ($left !== 0) {
            throw new FarmFail('Cannot close WIP-' . $id . ': $' . number_format($left / 100, 2) . ' is still in the batch. Make a Final transfer first.', '');
        }
        $pdo->prepare("UPDATE workinprocessbatches SET status = 'Closed', closeddate = :d WHERE workinprocessbatchid = :i")->execute(['d' => $date, 'i' => $id]);
        farm_log($pdo, 'Update', 'Work in Process batch closed: WIP-' . $id . ' ' . $b['batchname']);
    });

    return ['success' => true, 'message' => 'Work in Process batch WIP-' . $id . ' closed.'];
}

/* ---------- Finished Goods list (table finishedgoods; stock comes from the view finishedgoodstock) ---------- */

/** Add (id = 0) or edit (id > 0) one finished good: name, unit and default Price Each. Stock is never typed here. */
function farm_fg_save(PDO $pdo): array
{
    $id    = max(0, (int)($_POST['id'] ?? 0));
    $name  = trim((string)($_POST['name'] ?? ''));
    $unit  = trim((string)($_POST['unit'] ?? ''));
    $price = trim((string)($_POST['priceeach'] ?? ''));
    $price = $price === '' ? '0' : $price;

    if ($name === '' || mb_strlen($name) > 150) {
        throw new FarmFail('Finished good name is required (maximum 150 characters).', 'finishedgoodname');
    }
    if ($unit === '' || mb_strlen($unit) > 30) {
        throw new FarmFail('Unit is required (maximum 30 characters), for example bag or kg.', 'unit');
    }
    if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/D', $price)) {
        throw new FarmFail('Price Each must be 0 or more, with up to 2 decimals.', 'priceeach');
    }
    $price = farm_money(farm_cents($price));

    $st = $pdo->prepare('SELECT COUNT(*) FROM finishedgoods WHERE LOWER(finishedgoodname) = LOWER(:n) AND finishedgoodid <> :i');
    $st->execute(['n' => $name, 'i' => $id]);
    if ((int)$st->fetchColumn() > 0) {
        throw new FarmFail('A finished good named "' . $name . '" already exists.', 'finishedgoodname');
    }

    try {
        if ($id === 0) {
            $newId = farm_insert(
                $pdo,
                'INSERT INTO finishedgoods (finishedgoodname, unit, priceeach) VALUES (:n, :u, :p)',
                ['n' => $name, 'u' => $unit, 'p' => $price],
                'Finished good added: ' . $name . ' (' . $unit . ')'
            );

            return ['success' => true, 'message' => 'Finished good added successfully.', 'id' => $newId];
        }

        farm_run($pdo, static function () use ($pdo, $id, $name, $unit, $price): void {
            $st = $pdo->prepare('SELECT finishedgoodname FROM finishedgoods WHERE finishedgoodid = :i FOR UPDATE');
            $st->execute(['i' => $id]);
            $old = $st->fetchColumn();
            if ($old === false) {
                throw new FarmFail('Finished good not found. Refresh the page.', '');
            }
            $pdo->prepare('UPDATE finishedgoods SET finishedgoodname = :n, unit = :u WHERE finishedgoodid = :i')
                ->execute(['n' => $name, 'u' => $unit, 'i' => $id]);
            farm_log($pdo, 'Update', 'Finished good updated: ' . $old . ' -> ' . $name);
        });
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {   // two people saved the same name at the same moment
            throw new FarmFail('A finished good named "' . $name . '" already exists.', 'finishedgoodname');
        }
        throw $e;
    }

    return ['success' => true, 'message' => 'Finished good updated successfully.', 'id' => $id];
}

/** Delete one finished good unless transfers, purchases, adjustments, sales or quotations already use it. */
function farm_fg_delete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    try {
        farm_run($pdo, static function () use ($pdo, $id): void {
            $st = $pdo->prepare('SELECT finishedgoodname FROM finishedgoods WHERE finishedgoodid = :i FOR UPDATE');
            $st->execute(['i' => $id]);
            $name = $st->fetchColumn();
            if ($name === false) {
                throw new FarmFail('Finished good not found. Refresh the page.', '');
            }
            foreach ([
                ['wiptransfers', 'transfer(s) from Work in Process'], ['fgpurchaseitems', 'purchase line(s)'],
                ['fgMove',        'btn-info',      'fa-exchange-alt',        'Move Items'],
            ['fgAdjustments', 'stock adjustment(s)'], ['fgsaleitems', 'sale line(s)'], ['fgquotationitems', 'quotation line(s)'],
            ] as [$table, $noun]) {
                $st = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE finishedgoodid = :i");
                $st->execute(['i' => $id]);
                $used = (int)$st->fetchColumn();
                if ($used > 0) {
                    throw new FarmFail('Cannot delete "' . $name . '": it is used in ' . $used . ' ' . $noun . '.', '');
                }
            }
            $pdo->prepare('DELETE FROM finishedgoods WHERE finishedgoodid = :i')->execute(['i' => $id]);
            farm_log($pdo, 'Delete', 'Finished good deleted: ' . $name);
        });
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            throw new FarmFail('This finished good is in use and cannot be deleted.', '');
        }
        throw $e;
    }

    return ['success' => true, 'message' => 'Finished good deleted successfully.'];
}

/* ---------- Finished goods purchases (tables fgpurchases, fgpurchaseitems, journal sourcetype 'fgpurchase') ---------- */

/** After a change inside a transaction: none of these finished goods may be left with negative stock. */
function farm_fg_check_stock(PDO $pdo, array $goodIds): void
{
    foreach (array_unique(array_filter(array_map('intval', $goodIds))) as $g) {
        $st = $pdo->prepare('SELECT finishedgoodname, unit, availablequantity FROM finishedgoodstock WHERE finishedgoodid = :i');
        $st->execute(['i' => $g]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row !== false && (float)$row['availablequantity'] < -0.00005) {
            throw new FarmFail('This change would leave "' . $row['finishedgoodname'] . '" with negative stock (' . dt_qty($row['availablequantity']) . ' ' . $row['unit'] . '). Other records already use this stock.', '');
        }
    }
}

function farm_fgp_input(PDO $pdo): array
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
        throw new FarmFail('Supplier is required.', 'fgp-supplier');
    }
    if (!farm_valid_date($date)) {
        throw new FarmFail('A valid purchase date is required.', 'fgp-date');
    }
    if (mb_strlen($reference) > 50) {
        throw new FarmFail('Reference is too long (maximum 50 characters).', 'fgp-reference');
    }
    if (mb_strlen($note) > 255) {
        throw new FarmFail('Note is too long (maximum 255 characters).', 'fgp-note');
    }
    if (!is_array($items) || $items === [] || count($items) > 100) {
        throw new FarmFail('Add at least one item (maximum 100 items).');
    }

    $goodSet  = array_flip(array_map('intval', $pdo->query('SELECT finishedgoodid FROM finishedgoods')->fetchAll(PDO::FETCH_COLUMN)));
    $accounts = farm_accounts($pdo);
    $lines = [];
    $debits = [];
    $totalCents = 0;

    foreach (array_values($items) as $i => $it) {
        $n = $i + 1;
        if (!is_array($it)) {
            throw new FarmFail("Item $n is not valid.");
        }
        $good = (int)($it['finishedgoodid'] ?? 0);
        $qty  = trim((string)($it['quantity'] ?? ''));
        $cost = trim((string)($it['costeach'] ?? ''));
        $acc  = (int)($it['debitaccountid'] ?? 0);

        if (!isset($goodSet[$good])) {
            throw new FarmFail("Item $n: select a finished good.");
        }
        if (!preg_match('/^\d{1,6}(\.\d{1,4})?$/D', $qty) || (float)$qty <= 0) {
            throw new FarmFail("Item $n: quantity must be above 0 (up to 4 decimals).");
        }
        if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/D', $cost)) {
            throw new FarmFail("Item $n: cost each must be 0 or more (up to 2 decimals).");
        }
        if (!isset($accounts['fg'][$acc])) {
            throw new FarmFail("Item $n: select a Finished Goods Inventory account.");
        }
        $lineCents = (int)round(((float)$qty * (float)$cost + 1e-9) * 100);
        if ($lineCents > 99999999999) {
            throw new FarmFail("Item $n: the total cost is too large.");
        }
        $lines[]      = ['good' => $good, 'qty' => $qty, 'cost' => $cost, 'total' => $lineCents, 'acc' => $acc];
        $debits[$acc] = ($debits[$acc] ?? 0) + $lineCents;
        $totalCents  += $lineCents;
    }

    if ($totalCents <= 0) {
        throw new FarmFail('The purchase total must be above 0.');
    }
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/D', $paidRaw)) {
        throw new FarmFail('Paid Amount must be 0 or more with up to 2 decimals.', 'fgp-paid');
    }
    $paidCents = farm_cents($paidRaw);
    if ($paidCents > $totalCents) {
        throw new FarmFail('Paid Amount cannot be above the Total Amount.', 'fgp-paid');
    }
    $unpaidCents = $totalCents - $paidCents;
    if ($paidCents > 0 && !isset($accounts['paidfrom'][$paidFrom])) {
        throw new FarmFail('Select the account the payment came from.', 'fgp-paidfrom');
    }
    if ($unpaidCents > 0 && !isset($accounts['payable'][$payable])) {
        throw new FarmFail('Select the payable account for the unpaid part.', 'fgp-payable');
    }

    return [
        'supplierId' => $supplierId, 'date' => $date, 'reference' => $reference, 'note' => $note,
        'lines' => $lines, 'debits' => $debits,
        'totalCents' => $totalCents, 'paidCents' => $paidCents, 'unpaidCents' => $unpaidCents,
        'paidFromId' => $paidCents > 0 ? $paidFrom : null,
        'payableId'  => $unpaidCents > 0 ? $payable : null,
    ];
}

function farm_fgp_write(PDO $pdo, array $d, int $editId): int
{
    return (int)farm_run($pdo, static function () use ($pdo, $d, $editId): int {
        $st = $pdo->prepare("SELECT name FROM suppliers WHERE supplierid = :s AND LOWER(name) <> 'none' FOR UPDATE");
        $st->execute(['s' => $d['supplierId']]);
        $supplier = $st->fetchColumn();
        if ($supplier === false) {
            throw new FarmFail('The selected supplier does not exist.', 'fgp-supplier');
        }

        $header = [
            's' => $d['supplierId'], 'd' => $d['date'], 'r' => $d['reference'] === '' ? null : $d['reference'], 't' => farm_money($d['totalCents']),
            'p' => farm_money($d['paidCents']), 'f' => $d['paidFromId'], 'y' => $d['payableId'], 'n' => $d['note'] === '' ? null : $d['note'],
        ];

        $oldGoods = [];
        if ($editId > 0) {
            $st = $pdo->prepare('SELECT fgpurchaseid FROM fgpurchases WHERE fgpurchaseid = :i FOR UPDATE');
            $st->execute(['i' => $editId]);
            if ($st->fetchColumn() === false) {
                throw new FarmFail('Purchase not found. Refresh the page.', '');
            }
            $st = $pdo->prepare('SELECT DISTINCT finishedgoodid FROM fgpurchaseitems WHERE fgpurchaseid = :i');
            $st->execute(['i' => $editId]);
            $oldGoods = $st->fetchAll(PDO::FETCH_COLUMN);
            $pdo->prepare('UPDATE fgpurchases SET supplierid = :s, purchasedate = :d, reference = :r, totalamount = :t, paidamount = :p,
                paidfromaccountid = :f, payableaccountid = :y, note = :n WHERE fgpurchaseid = :i')->execute($header + ['i' => $editId]);
            $pdo->prepare('DELETE FROM fgpurchaseitems WHERE fgpurchaseid = :i')->execute(['i' => $editId]);
            farm_journal_delete($pdo, $editId, 'fgpurchase');
            $id = $editId;
        } else {
            $pdo->prepare('INSERT INTO fgpurchases (supplierid, purchasedate, reference, totalamount, paidamount, paidfromaccountid, payableaccountid, note)
                VALUES (:s, :d, :r, :t, :p, :f, :y, :n)')->execute($header);
            $id = (int)$pdo->lastInsertId();
        }

        $item = $pdo->prepare('INSERT INTO fgpurchaseitems (fgpurchaseid, finishedgoodid, quantity, costeach, totalcost, debitaccountid)
            VALUES (:p, :g, :q, :c, :t, :a)');
        foreach ($d['lines'] as $l) {
            $item->execute(['p' => $id, 'g' => $l['good'], 'q' => $l['qty'], 'c' => $l['cost'], 't' => farm_money($l['total']), 'a' => $l['acc']]);
        }

        // Journal: Debit Finished Goods Inventory, Credit paid-from (paid part), Credit payable (unpaid part).
        $lines = [];
        foreach ($d['debits'] as $account => $cents) {
            $lines[] = [(int)$account, $cents, 0];
        }
        if ($d['paidCents'] > 0) {
            $lines[] = [(int)$d['paidFromId'], 0, $d['paidCents']];
        }
        if ($d['unpaidCents'] > 0) {
            $lines[] = [(int)$d['payableId'], 0, $d['unpaidCents']];
        }
        farm_wip_journal($pdo, 'fgpurchase', $id, $d['date'], "Finished goods purchase #$id $supplier", $d['totalCents'], $lines);

        if ($d['paidCents'] > 0) {
            $pdo->prepare('SELECT accountid FROM accounts WHERE accountid = :a FOR UPDATE')->execute(['a' => $d['paidFromId']]);
            if (farm_balance($pdo, (int)$d['paidFromId']) < 0) {
                throw new FarmFail('Not enough money in the paid-from account.', 'fgp-paidfrom');
            }
        }

        farm_fg_check_stock($pdo, array_merge($oldGoods, array_column($d['lines'], 'good')));
        farm_log($pdo, $editId > 0 ? 'Update' : 'Add', ($editId > 0 ? 'Finished goods purchase updated' : 'Finished goods purchase added') . ": #$id from $supplier");

        return $id;
    });
}

function farm_fgp_save(PDO $pdo): array
{
    $id = farm_fgp_write($pdo, farm_fgp_input($pdo), 0);

    return ['success' => true, 'message' => 'Finished goods purchase #' . $id . ' saved successfully.', 'id' => $id];
}

function farm_fgp_update(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    if ($id === 0) {
        throw new FarmFail('Purchase not found. Refresh the page.', '');
    }
    farm_fgp_write($pdo, farm_fgp_input($pdo), $id);

    return ['success' => true, 'message' => 'Finished goods purchase #' . $id . ' updated successfully.', 'id' => $id];
}

function farm_fgp_list(PDO $pdo): array
{
    $rows = $pdo->query('SELECT p.fgpurchaseid AS id, p.purchasedate, COALESCE(s.name, \'\') AS suppliername, COALESCE(p.reference, \'\') AS reference,
            p.totalamount, p.paidamount
        FROM fgpurchases p LEFT JOIN suppliers s ON s.supplierid = p.supplierid
        ORDER BY p.purchasedate DESC, p.fgpurchaseid DESC')->fetchAll(PDO::FETCH_ASSOC);

    $out = [];
    foreach ($rows as $r) {
        $total = farm_cents($r['totalamount']);
        $paid  = farm_cents($r['paidamount']);
        $out[] = [
            'id' => (int)$r['id'], 'purchasedate' => (string)$r['purchasedate'], 'suppliername' => (string)$r['suppliername'],
            'reference' => (string)$r['reference'], 'total' => farm_money($total), 'paid' => farm_money($paid),
            'balance' => farm_money(max(0, $total - $paid)), 'status' => farm_status($total, $paid),
        ];
    }

    return ['success' => true, 'data' => $out];
}

function farm_fgp_get(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    $st = $pdo->prepare('SELECT p.fgpurchaseid AS id, p.purchasedate, p.reference, p.note, p.totalamount, p.paidamount,
            COALESCE(s.name, \'\') AS suppliername, COALESCE(fa.accountname, \'\') AS paidfromname, COALESCE(pa.accountname, \'\') AS payablename
        FROM fgpurchases p
        LEFT JOIN suppliers s ON s.supplierid = p.supplierid
        LEFT JOIN accounts fa ON fa.accountid = p.paidfromaccountid
        LEFT JOIN accounts pa ON pa.accountid = p.payableaccountid
        WHERE p.fgpurchaseid = :i');
    $st->execute(['i' => $id]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if ($p === false) {
        throw new FarmFail('Purchase not found. Refresh the page.', '');
    }

    $st = $pdo->prepare('SELECT i.quantity, i.costeach, i.totalcost, COALESCE(g.finishedgoodname, \'\') AS name, COALESCE(g.unit, \'\') AS unit
        FROM fgpurchaseitems i
        LEFT JOIN finishedgoods g ON g.finishedgoodid = i.finishedgoodid
        WHERE i.fgpurchaseid = :i ORDER BY i.fgpurchaseitemid');
    $st->execute(['i' => $id]);
    $lines = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $lines[] = [
            'name'       => (string)$l['name'],
            'unit'       => (string)$l['unit'],
            'quantity'   => dt_qty($l['quantity']),
            'costeach'   => farm_dec($l['costeach']),
            'totalcost'  => farm_dec($l['totalcost']),
            'expiredate' => '',
        ];
    }

    $total = farm_cents($p['totalamount']);
    $paid  = farm_cents($p['paidamount']);

    return ['success' => true, 'data' => [
        'purchase' => [
            'kind'         => 'fg',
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

function farm_fgp_edit(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    $st = $pdo->prepare('SELECT fgpurchaseid, supplierid, purchasedate, reference, note, paidamount, paidfromaccountid, payableaccountid
        FROM fgpurchases WHERE fgpurchaseid = :i');
    $st->execute(['i' => $id]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if ($p === false) {
        throw new FarmFail('Purchase not found. Refresh the page.', '');
    }
    $st = $pdo->prepare('SELECT finishedgoodid, quantity, costeach, debitaccountid FROM fgpurchaseitems WHERE fgpurchaseid = :i ORDER BY fgpurchaseitemid');
    $st->execute(['i' => $id]);
    $items = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $items[] = [
            'finishedgoodid' => (int)$l['finishedgoodid'], 'quantity' => farm_qty_plain($l['quantity']),
            'costeach' => farm_dec($l['costeach']), 'debitaccountid' => (int)$l['debitaccountid'],
        ];
    }

    return ['success' => true, 'data' => [
        'purchase' => [
            'id' => (int)$p['fgpurchaseid'], 'supplierid' => (int)$p['supplierid'], 'purchasedate' => (string)$p['purchasedate'],
            'reference' => (string)($p['reference'] ?? ''), 'note' => (string)($p['note'] ?? ''), 'paidamount' => farm_dec($p['paidamount']),
            'paidfromaccountid' => (int)($p['paidfromaccountid'] ?? 0), 'payableaccountid' => (int)($p['payableaccountid'] ?? 0),
        ],
        'items' => $items,
    ]];
}

function farm_fgp_delete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    try {
        farm_run($pdo, static function () use ($pdo, $id): void {
            $st = $pdo->prepare('SELECT supplierid FROM fgpurchases WHERE fgpurchaseid = :i FOR UPDATE');
            $st->execute(['i' => $id]);
            $supplierId = $st->fetchColumn();
            if ($supplierId === false) {
                throw new FarmFail('Purchase not found. Refresh the page.', '');
            }
            $st = $pdo->prepare('SELECT name FROM suppliers WHERE supplierid = :s');
            $st->execute(['s' => $supplierId]);
            $name = (string)($st->fetchColumn() ?: '');
            $st = $pdo->prepare('SELECT DISTINCT finishedgoodid FROM fgpurchaseitems WHERE fgpurchaseid = :i');
            $st->execute(['i' => $id]);
            $goods = $st->fetchAll(PDO::FETCH_COLUMN);

            farm_journal_delete($pdo, $id, 'fgpurchase');
            $pdo->prepare('DELETE FROM fgpurchaseitems WHERE fgpurchaseid = :i')->execute(['i' => $id]);
            $pdo->prepare('DELETE FROM fgpurchases WHERE fgpurchaseid = :i')->execute(['i' => $id]);
            farm_fg_check_stock($pdo, $goods);
            farm_log($pdo, 'Delete', "Finished goods purchase deleted: #$id $name");
        });
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            throw new FarmFail('Cannot delete: the purchase is used in other records.', '');
        }
        throw $e;
    }

    return ['success' => true, 'message' => 'Finished goods purchase #' . $id . ' deleted.'];
}

/* ---------- Finished goods sales (tables fgsales, fgsaleitems, journal sourcetype 'fgsale') ---------- */

/** Receivable accounts: Assets, ON, no sub-accounts, with "receivable" in the name. */
function farm_receivable_accounts(PDO $pdo): array
{
    return $pdo->query("SELECT a.accountid, a.accountname FROM accounts a
        WHERE a.status = 'ON' AND a.accounttype = 'Assets' AND COALESCE(a.accountrole, (SELECT p.accountrole FROM accounts p WHERE p.accountid = a.parentaccountid)) = 'receivable'
          AND NOT EXISTS (SELECT 1 FROM accounts c WHERE c.parentaccountid = a.accountid) ORDER BY a.code")->fetchAll(PDO::FETCH_KEY_PAIR);
}

/** Stock of one finished good (view finishedgoodstock). $excludeSale = sale being edited: its own items are added back. */
function farm_fgs_stock(PDO $pdo, int $goodId, int $excludeSale = 0): array
{
    $st = $pdo->prepare('SELECT finishedgoodname, unit, availablequantity, stockcost FROM finishedgoodstock WHERE finishedgoodid = :i');
    $st->execute(['i' => $goodId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        throw new FarmFail('The selected finished good does not exist.', '');
    }
    $qty  = (float)$row['availablequantity'];
    $cost = (float)$row['stockcost'];
    if ($excludeSale > 0) {
        $st = $pdo->prepare('SELECT COALESCE(SUM(quantity), 0), COALESCE(SUM(totalcost), 0) FROM fgsaleitems WHERE fgsaleid = :s AND finishedgoodid = :g');
        $st->execute(['s' => $excludeSale, 'g' => $goodId]);
        [$oq, $oc] = $st->fetch(PDO::FETCH_NUM);
        $qty  += (float)$oq;
        $cost += (float)$oc;
    }

    return ['name' => (string)$row['finishedgoodname'], 'unit' => (string)$row['unit'], 'qty' => round($qty, 4), 'cost' => round($cost, 2)];
}

function farm_fgs_input(PDO $pdo): array
{
    $customerId = max(0, (int)($_POST['customerid'] ?? 0));
    $date       = trim((string)($_POST['saledate'] ?? ''));
    $reference  = trim((string)($_POST['reference'] ?? ''));
    $note       = trim((string)($_POST['note'] ?? ''));
    $recvRaw    = trim((string)($_POST['receivedamount'] ?? ''));
    $recvRaw    = $recvRaw === '' ? '0' : $recvRaw;
    $recvAcc    = (int)($_POST['receivedaccountid'] ?? 0);
    $recvableAcc = (int)($_POST['receivableaccountid'] ?? 0);
    $revAcc     = (int)($_POST['revenueaccountid'] ?? 0);
    $cogsAcc    = (int)($_POST['cogsaccountid'] ?? 0);
    $items      = json_decode((string)($_POST['items'] ?? ''), true);

    if ($customerId === 0) {
        throw new FarmFail('Customer is required.', 'fgs-customer');
    }
    if (!farm_valid_date($date)) {
        throw new FarmFail('A valid sale date is required.', 'fgs-date');
    }
    if (mb_strlen($reference) > 50) {
        throw new FarmFail('Reference is too long (maximum 50 characters).', 'fgs-reference');
    }
    if (mb_strlen($note) > 255) {
        throw new FarmFail('Note is too long (maximum 255 characters).', 'fgs-note');
    }
    if (!is_array($items) || $items === [] || count($items) > 100) {
        throw new FarmFail('Add at least one item (maximum 100 items).');
    }

    $goodSet  = array_flip(array_map('intval', $pdo->query('SELECT finishedgoodid FROM finishedgoods')->fetchAll(PDO::FETCH_COLUMN)));
    $accounts = farm_accounts($pdo);
    $lines = [];
    $totalCents = 0;
    foreach (array_values($items) as $i => $it) {
        $n = $i + 1;
        if (!is_array($it)) {
            throw new FarmFail("Item $n is not valid.");
        }
        $good  = (int)($it['finishedgoodid'] ?? 0);
        $qty   = trim((string)($it['quantity'] ?? ''));
        $price = trim((string)($it['priceeach'] ?? ''));
        if (!isset($goodSet[$good])) {
            throw new FarmFail("Item $n: select a finished good.");
        }
        if (!preg_match('/^\d{1,6}(\.\d{1,4})?$/D', $qty) || (float)$qty <= 0) {
            throw new FarmFail("Item $n: quantity must be above 0 (up to 4 decimals).");
        }
        if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/D', $price)) {
            throw new FarmFail("Item $n: price each must be 0 or more (up to 2 decimals).");
        }
        $lineCents = (int)round(((float)$qty * (float)$price + 1e-9) * 100);
        if ($lineCents > 99999999999) {
            throw new FarmFail("Item $n: the total price is too large.");
        }
        $lines[]     = ['good' => $good, 'qty' => $qty, 'price' => $price, 'total' => $lineCents];
        $totalCents += $lineCents;
    }
    if ($totalCents <= 0) {
        throw new FarmFail('The sale total must be above 0.');
    }
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/D', $recvRaw)) {
        throw new FarmFail('Received Amount must be 0 or more with up to 2 decimals.', 'fgs-received');
    }
    $recvCents = farm_cents($recvRaw);
    if ($recvCents > $totalCents) {
        throw new FarmFail('Received Amount cannot be above the Total Amount.', 'fgs-received');
    }
    $unpaidCents = $totalCents - $recvCents;
    if ($recvCents > 0 && !isset($accounts['paidfrom'][$recvAcc])) {
        throw new FarmFail('Select the account the money was received in.', 'fgs-receivedin');
    }
    if ($unpaidCents > 0 && !isset(farm_receivable_accounts($pdo)[$recvableAcc])) {
        throw new FarmFail('Select the receivable account for the unpaid part.', 'fgs-receivable');
    }
    if (!isset($accounts['revenue'][$revAcc])) {
        throw new FarmFail('Select the sales revenue account.', 'fgs-revenue');
    }
    if (!isset($accounts['cogs'][$cogsAcc])) {
        throw new FarmFail('Select the cost of goods sold account.', 'fgs-cogs');
    }

    return [
        'customerId' => $customerId, 'date' => $date, 'reference' => $reference, 'note' => $note, 'lines' => $lines,
        'totalCents' => $totalCents, 'recvCents' => $recvCents, 'unpaidCents' => $unpaidCents,
        'recvAcc' => $recvCents > 0 ? $recvAcc : null, 'recvableAcc' => $unpaidCents > 0 ? $recvableAcc : (int)(array_key_first(farm_receivable_accounts($pdo)) ?? 0),
        'revAcc' => $revAcc, 'cogsAcc' => $cogsAcc, 'fgAcc' => array_key_first($accounts['fg']),
    ];
}

function farm_fgs_write(PDO $pdo, array $d, int $editId): int
{
    return (int)farm_run($pdo, static function () use ($pdo, $d, $editId): int {
        $st = $pdo->prepare('SELECT name FROM customers WHERE customerid = :c FOR UPDATE');
        $st->execute(['c' => $d['customerId']]);
        $customer = $st->fetchColumn();
        if ($customer === false) {
            throw new FarmFail('The selected customer does not exist.', 'fgs-customer');
        }

        if ($editId > 0) {
            $st = $pdo->prepare('SELECT fgsaleid FROM fgsales WHERE fgsaleid = :i FOR UPDATE');
            $st->execute(['i' => $editId]);
            if ($st->fetchColumn() === false) {
                throw new FarmFail('Sale not found. Refresh the page.', '');
            }
        }

        // Cost of each line = average cost of the stock (the sale being edited is not counted)
        $lines  = $d['lines'];
        $byGood = [];
        foreach ($lines as $k => $l) {
            $byGood[$l['good']][] = $k;
        }
        ksort($byGood);
        $costCents = 0;
        foreach ($byGood as $g => $keys) {
            $pdo->prepare('SELECT finishedgoodid FROM finishedgoods WHERE finishedgoodid = :g FOR UPDATE')->execute(['g' => $g]);
            $s      = farm_fgs_stock($pdo, (int)$g, $editId);
            $qtySum = 0.0;
            foreach ($keys as $k) {
                $qtySum += (float)$lines[$k]['qty'];
            }
            if ($qtySum - $s['qty'] > 0.00005) {
                throw new FarmFail('Not enough stock of "' . $s['name'] . '": only ' . dt_qty($s['qty']) . ' ' . $s['unit'] . ' available.', '');
            }
            $stockCents = max(0, farm_cents($s['cost']));
            $groupCents = abs($qtySum - $s['qty']) < 0.00005 ? $stockCents : ($s['qty'] > 0 ? (int)round($qtySum * $stockCents / $s['qty']) : 0);
            $left       = $groupCents;
            $lastKey    = end($keys);
            foreach ($keys as $k) {
                $c = $k === $lastKey ? $left : (int)round($groupCents * (float)$lines[$k]['qty'] / $qtySum);
                $left -= $c;
                $lines[$k]['costcents'] = max(0, $c);
            }
            $costCents += $groupCents;
        }
        if ($d['fgAcc'] === null) {
            throw new FarmFail('No Finished Goods Inventory account found. Its accountrole must be fginventory in Chart of Accounts.', '');
        }

        $header = [
            'c' => $d['customerId'], 'd' => $d['date'], 'r' => $d['reference'] === '' ? null : $d['reference'], 't' => farm_money($d['totalCents']),
            'p' => farm_money($d['recvCents']), 'f' => $d['recvAcc'], 'y' => $d['recvableAcc'], 'v' => $d['revAcc'], 'g' => $d['cogsAcc'],
            'k' => (int)$d['fgAcc'], 'n' => $d['note'] === '' ? null : $d['note'],
        ];
        if ($editId > 0) {
            $pdo->prepare('UPDATE fgsales SET customerid = :c, saledate = :d, reference = :r, totalamount = :t, paidamount = :p, receivedinaccountid = :f,
                receivableaccountid = :y, revenueaccountid = :v, cogsaccountid = :g, inventoryaccountid = :k, note = :n WHERE fgsaleid = :i')->execute($header + ['i' => $editId]);
            $pdo->prepare('DELETE FROM fgsaleitems WHERE fgsaleid = :i')->execute(['i' => $editId]);
            farm_journal_delete($pdo, $editId, 'fgsale');
            $id = $editId;
        } else {
            $pdo->prepare('INSERT INTO fgsales (customerid, saledate, reference, totalamount, paidamount, receivedinaccountid, receivableaccountid,
                revenueaccountid, cogsaccountid, inventoryaccountid, note) VALUES (:c, :d, :r, :t, :p, :f, :y, :v, :g, :k, :n)')->execute($header);
            $id = (int)$pdo->lastInsertId();
        }

        $item = $pdo->prepare('INSERT INTO fgsaleitems (fgsaleid, finishedgoodid, quantity, priceeach, linetotal, costeach, totalcost)
            VALUES (:s, :g, :q, :p, :t, :ce, :ct)');
        foreach ($lines as $l) {
            $q = (float)$l['qty'];
            $item->execute([
                's' => $id, 'g' => $l['good'], 'q' => $l['qty'], 'p' => $l['price'], 't' => farm_money($l['total']),
                'ce' => farm_money((int)round($l['costcents'] / $q)), 'ct' => farm_money($l['costcents']),
            ]);
        }

        // Journal: Dr received-in, Dr receivable, Cr revenue; Dr cost of goods sold, Cr Finished Goods Inventory.
        $j = [];
        if ($d['recvCents'] > 0) {
            $j[] = [(int)$d['recvAcc'], $d['recvCents'], 0];
        }
        if ($d['unpaidCents'] > 0) {
            $j[] = [(int)$d['recvableAcc'], $d['unpaidCents'], 0];
        }
        $j[] = [(int)$d['revAcc'], 0, $d['totalCents']];
        if ($costCents > 0) {
            $j[] = [(int)$d['cogsAcc'], $costCents, 0];
            $j[] = [(int)$d['fgAcc'], 0, $costCents];
        }
        farm_wip_journal($pdo, 'fgsale', $id, $d['date'], "Finished goods sale #$id $customer", $d['totalCents'] + $costCents, $j);

        farm_fg_check_stock($pdo, array_keys($byGood));
        farm_log($pdo, $editId > 0 ? 'Update' : 'Add', ($editId > 0 ? 'Finished goods sale updated' : 'Finished goods sale added') . ": #$id to $customer");

        return $id;
    });
}

function farm_fgs_save(PDO $pdo): array
{
    $id = farm_fgs_write($pdo, farm_fgs_input($pdo), 0);

    return ['success' => true, 'message' => 'Finished goods sale #' . $id . ' saved successfully.', 'id' => $id];
}

function farm_fgs_update(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    if ($id === 0) {
        throw new FarmFail('Sale not found. Refresh the page.', '');
    }
    farm_fgs_write($pdo, farm_fgs_input($pdo), $id);

    return ['success' => true, 'message' => 'Finished goods sale #' . $id . ' updated successfully.', 'id' => $id];
}

function farm_fgs_list(PDO $pdo): array
{
    $rows = $pdo->query('SELECT s.fgsaleid AS id, s.saledate, COALESCE(c.name, \'\') AS customername, COALESCE(s.reference, \'\') AS reference,
            s.totalamount, s.paidamount AS receivedamount
        FROM fgsales s LEFT JOIN customers c ON c.customerid = s.customerid
        ORDER BY s.saledate DESC, s.fgsaleid DESC')->fetchAll(PDO::FETCH_ASSOC);

    $out = [];
    foreach ($rows as $r) {
        $total = farm_cents($r['totalamount']);
        $paid  = farm_cents($r['receivedamount']);
        $out[] = [
            'id' => (int)$r['id'], 'saledate' => (string)$r['saledate'], 'customername' => (string)$r['customername'],
            'reference' => (string)$r['reference'], 'total' => farm_money($total), 'paid' => farm_money($paid),
            'balance' => farm_money(max(0, $total - $paid)), 'status' => farm_status($total, $paid),
        ];
    }

    return ['success' => true, 'data' => $out];
}

function farm_fgs_get(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    $st = $pdo->prepare('SELECT s.fgsaleid, s.saledate, s.reference, s.note, s.totalamount, s.paidamount,
            COALESCE(c.name, \'\') AS customername, COALESCE(ra.accountname, \'\') AS receivedname, COALESCE(va.accountname, \'\') AS receivablename
        FROM fgsales s
        LEFT JOIN customers c ON c.customerid = s.customerid
        LEFT JOIN accounts ra ON ra.accountid = s.receivedinaccountid
        LEFT JOIN accounts va ON va.accountid = s.receivableaccountid
        WHERE s.fgsaleid = :i');
    $st->execute(['i' => $id]);
    $s = $st->fetch(PDO::FETCH_ASSOC);
    if ($s === false) {
        throw new FarmFail('Sale not found. Refresh the page.', '');
    }

    $st = $pdo->prepare('SELECT i.quantity, i.priceeach, i.linetotal, COALESCE(g.finishedgoodname, \'\') AS name, COALESCE(g.unit, \'\') AS unit
        FROM fgsaleitems i
        LEFT JOIN finishedgoods g ON g.finishedgoodid = i.finishedgoodid
        WHERE i.fgsaleid = :i ORDER BY i.fgsaleitemid');
    $st->execute(['i' => $id]);
    $lines = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $lines[] = [
            'name'       => (string)$l['name'],
            'unit'       => (string)$l['unit'],
            'quantity'   => dt_qty($l['quantity']),
            'costeach'   => farm_dec($l['priceeach']),
            'totalcost'  => farm_dec($l['linetotal']),
            'expiredate' => '',
        ];
    }

    $total = farm_cents($s['totalamount']);
    $paid  = farm_cents($s['paidamount']);

    return ['success' => true, 'data' => [
        'purchase' => [
            'kind'         => 'fgsale',
            'id'           => (int)$s['fgsaleid'],
            'purchasedate' => (string)$s['saledate'],
            'suppliername' => (string)$s['customername'],
            'reference'    => (string)($s['reference'] ?? ''),
            'note'         => (string)($s['note'] ?? ''),
            'paidfrom'     => (string)$s['receivedname'],
            'payable'      => $total > $paid ? (string)$s['receivablename'] : '',
            'total'        => farm_money($total),
            'paid'         => farm_money($paid),
            'balance'      => farm_money(max(0, $total - $paid)),
            'status'       => farm_status($total, $paid),
        ],
        'lines' => $lines,
    ]];
}

function farm_fgs_edit(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    $st = $pdo->prepare('SELECT fgsaleid, customerid, saledate, reference, note, paidamount AS receivedamount, receivedinaccountid AS receivedaccountid, receivableaccountid, revenueaccountid, cogsaccountid
        FROM fgsales WHERE fgsaleid = :i');
    $st->execute(['i' => $id]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if ($p === false) {
        throw new FarmFail('Sale not found. Refresh the page.', '');
    }
    $st = $pdo->prepare('SELECT finishedgoodid, quantity, priceeach FROM fgsaleitems WHERE fgsaleid = :i ORDER BY fgsaleitemid');
    $st->execute(['i' => $id]);
    $items = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $items[] = ['finishedgoodid' => (int)$l['finishedgoodid'], 'quantity' => farm_qty_plain($l['quantity']), 'priceeach' => farm_dec($l['priceeach'])];
    }

    return ['success' => true, 'data' => [
        'sale' => [
            'id' => (int)$p['fgsaleid'], 'customerid' => (int)$p['customerid'], 'saledate' => (string)$p['saledate'],
            'reference' => (string)($p['reference'] ?? ''), 'note' => (string)($p['note'] ?? ''), 'receivedamount' => farm_dec($p['receivedamount']),
            'receivedaccountid' => (int)($p['receivedaccountid'] ?? 0), 'receivableaccountid' => (int)($p['receivableaccountid'] ?? 0),
            'revenueaccountid' => (int)$p['revenueaccountid'], 'cogsaccountid' => (int)$p['cogsaccountid'],
        ],
        'items' => $items,
    ]];
}

function farm_fgs_delete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    try {
        farm_run($pdo, static function () use ($pdo, $id): void {
            $st = $pdo->prepare('SELECT COALESCE(c.name, \'\') FROM fgsales s LEFT JOIN customers c ON c.customerid = s.customerid WHERE s.fgsaleid = :i FOR UPDATE');
            $st->execute(['i' => $id]);
            $name = $st->fetchColumn();
            if ($name === false) {
                throw new FarmFail('Sale not found. Refresh the page.', '');
            }
            farm_journal_delete($pdo, $id, 'fgsale');
            $pdo->prepare('DELETE FROM fgsaleitems WHERE fgsaleid = :i')->execute(['i' => $id]);
            $pdo->prepare('DELETE FROM fgsales WHERE fgsaleid = :i')->execute(['i' => $id]);
            farm_log($pdo, 'Delete', "Finished goods sale deleted: #$id $name");
        });
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            throw new FarmFail('Cannot delete: the sale is used in other records.', '');
        }
        throw $e;
    }

    return ['success' => true, 'message' => 'Finished goods sale #' . $id . ' deleted.'];
}

/* ---------- Finished goods quotations (tables fgquotations, fgquotationitems). No stock change, no journal entry. ---------- */

function farm_fgq_input(PDO $pdo): array
{
    $customerId = max(0, (int)($_POST['customerid'] ?? 0));
    $date       = trim((string)($_POST['quotationdate'] ?? ''));
    $valid      = trim((string)($_POST['validuntil'] ?? ''));
    $reference  = trim((string)($_POST['reference'] ?? ''));
    $note       = trim((string)($_POST['note'] ?? ''));
    $items      = json_decode((string)($_POST['items'] ?? ''), true);

    if ($customerId === 0) {
        throw new FarmFail('Customer is required.', 'fgq-customer');
    }
    if (!farm_valid_date($date)) {
        throw new FarmFail('A valid quotation date is required.', 'fgq-date');
    }
    if ($valid !== '' && (!farm_valid_date($valid) || $valid < $date)) {
        throw new FarmFail('Valid Until must be a valid date, not before the quotation date.', 'fgq-valid');
    }
    if (mb_strlen($reference) > 50) {
        throw new FarmFail('Reference is too long (maximum 50 characters).', 'fgq-reference');
    }
    if (mb_strlen($note) > 255) {
        throw new FarmFail('Note is too long (maximum 255 characters).', 'fgq-note');
    }
    if (!is_array($items) || $items === [] || count($items) > 100) {
        throw new FarmFail('Add at least one item (maximum 100 items).');
    }

    $goodSet = array_flip(array_map('intval', $pdo->query('SELECT finishedgoodid FROM finishedgoods')->fetchAll(PDO::FETCH_COLUMN)));
    $lines = [];
    $totalCents = 0;
    foreach (array_values($items) as $i => $it) {
        $n = $i + 1;
        if (!is_array($it)) {
            throw new FarmFail("Item $n is not valid.");
        }
        $good  = (int)($it['finishedgoodid'] ?? 0);
        $qty   = trim((string)($it['quantity'] ?? ''));
        $price = trim((string)($it['priceeach'] ?? ''));
        if (!isset($goodSet[$good])) {
            throw new FarmFail("Item $n: select a finished good.");
        }
        if (!preg_match('/^\d{1,6}(\.\d{1,4})?$/D', $qty) || (float)$qty <= 0) {
            throw new FarmFail("Item $n: quantity must be above 0 (up to 4 decimals).");
        }
        if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/D', $price)) {
            throw new FarmFail("Item $n: price each must be 0 or more (up to 2 decimals).");
        }
        $lineCents = (int)round(((float)$qty * (float)$price + 1e-9) * 100);
        if ($lineCents > 99999999999) {
            throw new FarmFail("Item $n: the total price is too large.");
        }
        $lines[]     = ['good' => $good, 'qty' => $qty, 'price' => $price, 'total' => $lineCents];
        $totalCents += $lineCents;
    }
    if ($totalCents <= 0) {
        throw new FarmFail('The quotation total must be above 0.');
    }

    return ['customerId' => $customerId, 'date' => $date, 'valid' => $valid === '' ? null : $valid,
        'reference' => $reference, 'note' => $note, 'lines' => $lines, 'totalCents' => $totalCents];
}

function farm_fgq_write(PDO $pdo, array $d, int $editId): int
{
    return (int)farm_run($pdo, static function () use ($pdo, $d, $editId): int {
        $st = $pdo->prepare('SELECT name FROM customers WHERE customerid = :c FOR UPDATE');
        $st->execute(['c' => $d['customerId']]);
        $customer = $st->fetchColumn();
        if ($customer === false) {
            throw new FarmFail('The selected customer does not exist.', 'fgq-customer');
        }
        $header = [
            'c' => $d['customerId'], 'd' => $d['date'], 'v' => $d['valid'], 'r' => $d['reference'] === '' ? null : $d['reference'],
            't' => farm_money($d['totalCents']), 'n' => $d['note'] === '' ? null : $d['note'],
        ];
        if ($editId > 0) {
            $st = $pdo->prepare('SELECT fgquotationid FROM fgquotations WHERE fgquotationid = :i FOR UPDATE');
            $st->execute(['i' => $editId]);
            if ($st->fetchColumn() === false) {
                throw new FarmFail('Quotation not found. Refresh the page.', '');
            }
            $pdo->prepare('UPDATE fgquotations SET customerid = :c, quotationdate = :d, validuntil = :v, reference = :r, totalamount = :t, note = :n
                WHERE fgquotationid = :i')->execute($header + ['i' => $editId]);
            $pdo->prepare('DELETE FROM fgquotationitems WHERE fgquotationid = :i')->execute(['i' => $editId]);
            $id = $editId;
        } else {
            $pdo->prepare('INSERT INTO fgquotations (customerid, quotationdate, validuntil, reference, totalamount, note)
                VALUES (:c, :d, :v, :r, :t, :n)')->execute($header);
            $id = (int)$pdo->lastInsertId();
        }
        $item = $pdo->prepare('INSERT INTO fgquotationitems (fgquotationid, finishedgoodid, quantity, priceeach, linetotal) VALUES (:q, :g, :n, :p, :t)');
        foreach ($d['lines'] as $l) {
            $item->execute(['q' => $id, 'g' => $l['good'], 'n' => $l['qty'], 'p' => $l['price'], 't' => farm_money($l['total'])]);
        }
        farm_log($pdo, $editId > 0 ? 'Update' : 'Add', ($editId > 0 ? 'Finished goods quotation updated' : 'Finished goods quotation added') . ": #$id for $customer");

        return $id;
    });
}

function farm_fgq_save(PDO $pdo): array
{
    $id = farm_fgq_write($pdo, farm_fgq_input($pdo), 0);

    return ['success' => true, 'message' => 'Quotation #' . $id . ' saved successfully.', 'id' => $id];
}

function farm_fgq_update(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    if ($id === 0) {
        throw new FarmFail('Quotation not found. Refresh the page.', '');
    }
    farm_fgq_write($pdo, farm_fgq_input($pdo), $id);

    return ['success' => true, 'message' => 'Quotation #' . $id . ' updated successfully.', 'id' => $id];
}

function farm_fgq_list(PDO $pdo): array
{
    $rows = $pdo->query('SELECT q.fgquotationid AS id, q.quotationdate, q.validuntil, COALESCE(c.name, \'\') AS customername,
            COALESCE(q.reference, \'\') AS reference, q.totalamount
        FROM fgquotations q LEFT JOIN customers c ON c.customerid = q.customerid
        ORDER BY q.quotationdate DESC, q.fgquotationid DESC')->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id' => (int)$r['id'], 'quotationdate' => (string)$r['quotationdate'], 'validuntil' => (string)($r['validuntil'] ?? ''),
            'customername' => (string)$r['customername'], 'reference' => (string)$r['reference'], 'total' => farm_dec($r['totalamount']),
        ];
    }

    return ['success' => true, 'data' => $out];
}

function farm_fgq_get(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    $st = $pdo->prepare('SELECT q.fgquotationid, q.quotationdate, q.validuntil, q.reference, q.note, q.totalamount,
            COALESCE(c.name, \'\') AS customername
        FROM fgquotations q
        LEFT JOIN customers c ON c.customerid = q.customerid
        WHERE q.fgquotationid = :i');
    $st->execute(['i' => $id]);
    $q = $st->fetch(PDO::FETCH_ASSOC);
    if ($q === false) {
        throw new FarmFail('Quotation not found. Refresh the page.', '');
    }

    $st = $pdo->prepare('SELECT i.quantity, i.priceeach, i.linetotal, COALESCE(g.finishedgoodname, \'\') AS name, COALESCE(g.unit, \'\') AS unit
        FROM fgquotationitems i
        LEFT JOIN finishedgoods g ON g.finishedgoodid = i.finishedgoodid
        WHERE i.fgquotationid = :i ORDER BY i.fgquotationitemid');
    $st->execute(['i' => $id]);
    $lines = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $lines[] = [
            'name'       => (string)$l['name'],
            'unit'       => (string)$l['unit'],
            'quantity'   => dt_qty($l['quantity']),
            'costeach'   => farm_dec($l['priceeach']),
            'totalcost'  => farm_dec($l['linetotal']),
            'expiredate' => '',
        ];
    }

    return ['success' => true, 'data' => [
        'purchase' => [
            'kind'         => 'fgquote',
            'id'           => (int)$q['fgquotationid'],
            'purchasedate' => (string)$q['quotationdate'],
            'validuntil'   => (string)($q['validuntil'] ?? ''),
            'suppliername' => (string)$q['customername'],
            'reference'    => (string)($q['reference'] ?? ''),
            'note'         => (string)($q['note'] ?? ''),
            'paidfrom'     => '',
            'payable'      => '',
            'total'        => farm_dec($q['totalamount']),
            'paid'         => '0.00',
            'balance'      => '0.00',
            'status'       => '',
        ],
        'lines' => $lines,
    ]];
}

function farm_fgq_edit(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    $st = $pdo->prepare('SELECT fgquotationid, customerid, quotationdate, validuntil, reference, note FROM fgquotations WHERE fgquotationid = :i');
    $st->execute(['i' => $id]);
    $q = $st->fetch(PDO::FETCH_ASSOC);
    if ($q === false) {
        throw new FarmFail('Quotation not found. Refresh the page.', '');
    }
    $st = $pdo->prepare('SELECT finishedgoodid, quantity, priceeach FROM fgquotationitems WHERE fgquotationid = :i ORDER BY fgquotationitemid');
    $st->execute(['i' => $id]);
    $items = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $items[] = ['finishedgoodid' => (int)$l['finishedgoodid'], 'quantity' => farm_qty_plain($l['quantity']), 'priceeach' => farm_dec($l['priceeach'])];
    }

    return ['success' => true, 'data' => [
        'quotation' => [
            'id' => (int)$q['fgquotationid'], 'customerid' => (int)$q['customerid'], 'quotationdate' => (string)$q['quotationdate'],
            'validuntil' => (string)($q['validuntil'] ?? ''), 'reference' => (string)($q['reference'] ?? ''), 'note' => (string)($q['note'] ?? ''),
        ],
        'items' => $items,
    ]];
}

function farm_fgq_delete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    try {
        farm_run($pdo, static function () use ($pdo, $id): void {
            $st = $pdo->prepare('SELECT COALESCE(c.name, \'\') FROM fgquotations q LEFT JOIN customers c ON c.customerid = q.customerid WHERE q.fgquotationid = :i FOR UPDATE');
            $st->execute(['i' => $id]);
            $name = $st->fetchColumn();
            if ($name === false) {
                throw new FarmFail('Quotation not found. Refresh the page.', '');
            }
            $pdo->prepare('DELETE FROM fgquotationitems WHERE fgquotationid = :i')->execute(['i' => $id]);
            $pdo->prepare('DELETE FROM fgquotations WHERE fgquotationid = :i')->execute(['i' => $id]);
            farm_log($pdo, 'Delete', "Finished goods quotation deleted: #$id $name");
        });
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            throw new FarmFail('Cannot delete: the quotation is used in other records.', '');
        }
        throw $e;
    }

    return ['success' => true, 'message' => 'Quotation #' . $id . ' deleted.'];
}

/* ---------- Finished goods adjustments (table fgadjustments, journal sourcetype 'fgadjust') ---------- */

/** Stock of one finished good (view finishedgoodstock). $excludeAdj = adjustment being edited: its effect is taken out. */
function farm_fga_stock(PDO $pdo, int $goodId, int $excludeAdj = 0, bool $lock = false): array
{
    if ($lock) {
        $st = $pdo->prepare('SELECT finishedgoodid FROM finishedgoods WHERE finishedgoodid = :i FOR UPDATE');
        $st->execute(['i' => $goodId]);
        if ($st->fetchColumn() === false) {
            throw new FarmFail('The selected finished good does not exist.', 'fga-good');
        }
    }
    $st = $pdo->prepare('SELECT unit, availablequantity, stockcost FROM finishedgoodstock WHERE finishedgoodid = :i');
    $st->execute(['i' => $goodId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        throw new FarmFail('The selected finished good does not exist.', 'fga-good');
    }
    $qty  = (float)$row['availablequantity'];
    $cost = (float)$row['stockcost'];
    if ($excludeAdj > 0) {
        $st = $pdo->prepare('SELECT adjustmenttype, quantity, totalcost FROM fgadjustments WHERE fgadjustmentid = :a AND finishedgoodid = :g');
        $st->execute(['a' => $excludeAdj, 'g' => $goodId]);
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

function farm_fga_info(PDO $pdo): array
{
    $g = max(0, (int)($_POST['finishedgoodid'] ?? 0));
    $s = farm_fga_stock($pdo, $g, max(0, (int)($_POST['id'] ?? 0)));

    return ['success' => true, 'data' => [
        'unit' => $s['unit'], 'qty' => number_format($s['qty'], 4, '.', ''), 'qtytext' => dt_qty($s['qty']),
        'cost' => farm_dec($s['cost']), 'avg' => farm_dec($s['avg']),
    ]];
}

function farm_fga_list(PDO $pdo): array
{
    $rows = $pdo->query('SELECT a.fgadjustmentid AS id, a.adjustmentdate, a.adjustmenttype, a.quantity, a.costeach, a.totalcost, a.reason,
            COALESCE(g.finishedgoodname, \'\') AS name, COALESCE(g.unit, \'\') AS unit
        FROM fgadjustments a LEFT JOIN finishedgoods g ON g.finishedgoodid = a.finishedgoodid
        ORDER BY a.adjustmentdate DESC, a.fgadjustmentid DESC')->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id' => (int)$r['id'], 'adjustmentdate' => (string)$r['adjustmentdate'], 'name' => (string)$r['name'],
            'adjustmenttype' => (string)$r['adjustmenttype'], 'quantity' => dt_qty($r['quantity']), 'unit' => (string)$r['unit'],
            'costeach' => farm_dec($r['costeach']), 'totalcost' => farm_dec($r['totalcost']), 'reason' => (string)$r['reason'],
        ];
    }

    return ['success' => true, 'data' => $out];
}

function farm_fga_get(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    $st = $pdo->prepare('SELECT fgadjustmentid, finishedgoodid, adjustmenttype, quantity, costeach, adjustmentdate, reason, inventoryaccountid, counteraccountid, note
        FROM fgadjustments WHERE fgadjustmentid = :i');
    $st->execute(['i' => $id]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if ($a === false) {
        throw new FarmFail('Adjustment not found. Refresh the page.', '');
    }

    return ['success' => true, 'data' => [
        'id' => (int)$a['fgadjustmentid'], 'finishedgoodid' => (int)$a['finishedgoodid'], 'adjustmenttype' => (string)$a['adjustmenttype'],
        'quantity' => farm_qty_plain($a['quantity']), 'costeach' => farm_dec($a['costeach']), 'adjustmentdate' => (string)$a['adjustmentdate'],
        'reason' => (string)$a['reason'], 'inventoryaccountid' => (int)$a['inventoryaccountid'], 'counteraccountid' => (int)$a['counteraccountid'],
        'note' => (string)($a['note'] ?? ''),
    ]];
}

function farm_fga_save(PDO $pdo): array
{
    $id      = max(0, (int)($_POST['id'] ?? 0));
    $good    = max(0, (int)($_POST['finishedgoodid'] ?? 0));
    $type    = trim((string)($_POST['adjustmenttype'] ?? ''));
    $qty     = trim((string)($_POST['quantity'] ?? ''));
    $cost    = trim((string)($_POST['costeach'] ?? ''));
    $date    = trim((string)($_POST['adjustmentdate'] ?? ''));
    $reason  = trim((string)($_POST['reason'] ?? ''));
    $note    = trim((string)($_POST['note'] ?? ''));
    $inv     = (int)($_POST['inventoryaccountid'] ?? 0);
    $counter = (int)($_POST['counteraccountid'] ?? 0);

    if ($good === 0) {
        throw new FarmFail('Finished good is required.', 'fga-good');
    }
    if (!in_array($type, ['Increase', 'Decrease'], true)) {
        throw new FarmFail('Select the adjustment type.', 'fga-type');
    }
    if (!farm_valid_date($date)) {
        throw new FarmFail('A valid adjustment date is required.', 'fga-date');
    }
    if (!preg_match('/^\d{1,6}(\.\d{1,4})?$/D', $qty) || (float)$qty <= 0) {
        throw new FarmFail('Quantity must be above 0 (up to 4 decimals).', 'fga-quantity');
    }
    if ($type === 'Increase') {
        $cost = $cost === '' ? '0' : $cost;
        if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/D', $cost)) {
            throw new FarmFail('Unit Cost must be 0 or more (up to 2 decimals).', 'fga-cost');
        }
    }
    if ($reason === '' || mb_strlen($reason) > 100) {
        throw new FarmFail('Reason is required (maximum 100 characters).', 'fga-reason');
    }
    if (mb_strlen($note) > 255) {
        throw new FarmFail('Note is too long (maximum 255 characters).', 'fga-note');
    }
    $accounts = farm_accounts($pdo);
    if (!isset($accounts['fg'][$inv])) {
        throw new FarmFail('Select a Finished Goods Inventory account.', 'fga-inventory');
    }
    $counterList = $type === 'Increase' ? $accounts['gain'] : $accounts['loss'];
    if (!isset($counterList[$counter])) {
        throw new FarmFail($type === 'Increase' ? 'Select the gain account.' : 'Select the loss account.', 'fga-counter');
    }

    $newId = (int)farm_run($pdo, static function () use ($pdo, $id, $good, $type, $qty, $cost, $date, $reason, $note, $inv, $counter): int {
        $st = $pdo->prepare('SELECT finishedgoodname FROM finishedgoods WHERE finishedgoodid = :i FOR UPDATE');
        $st->execute(['i' => $good]);
        $name = $st->fetchColumn();
        if ($name === false) {
            throw new FarmFail('The selected finished good does not exist.', 'fga-good');
        }
        $oldGood = 0;
        if ($id > 0) {
            $st = $pdo->prepare('SELECT finishedgoodid FROM fgadjustments WHERE fgadjustmentid = :i FOR UPDATE');
            $st->execute(['i' => $id]);
            $oldGood = $st->fetchColumn();
            if ($oldGood === false) {
                throw new FarmFail('Adjustment not found. Refresh the page.', '');
            }
            $oldGood = (int)$oldGood;
            farm_move_guard($pdo, 'FinishedGood', $id);
        }

        $qtyF  = (float)$qty;
        $stock = farm_fga_stock($pdo, $good, $id, true);
        if ($type === 'Decrease') {
            if ($qtyF - $stock['qty'] > 0.00005) {
                throw new FarmFail('Not enough stock: only ' . dt_qty($stock['qty']) . ' ' . $stock['unit'] . ' available.', 'fga-quantity');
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
            throw new FarmFail('The adjustment total is too large.', 'fga-quantity');
        }

        $row = [
            'g' => $good, 't' => $type, 'q' => $qty, 'c' => farm_money($eachCents), 'tc' => farm_money($totalCents), 'd' => $date,
            'r' => $reason, 'i' => $inv, 'k' => $counter, 'n' => $note === '' ? null : $note,
        ];
        if ($id > 0) {
            $pdo->prepare('UPDATE fgadjustments SET finishedgoodid = :g, adjustmenttype = :t, quantity = :q, costeach = :c, totalcost = :tc,
                adjustmentdate = :d, reason = :r, inventoryaccountid = :i, counteraccountid = :k, note = :n WHERE fgadjustmentid = :id')->execute($row + ['id' => $id]);
            farm_journal_delete($pdo, $id, 'fgadjust');
            $adjId = $id;
        } else {
            $pdo->prepare('INSERT INTO fgadjustments (finishedgoodid, adjustmenttype, quantity, costeach, totalcost, adjustmentdate, reason, inventoryaccountid, counteraccountid, note)
                VALUES (:g, :t, :q, :c, :tc, :d, :r, :i, :k, :n)')->execute($row);
            $adjId = (int)$pdo->lastInsertId();
        }

        // Increase: Debit inventory, Credit gain. Decrease: Debit loss, Credit inventory. Nothing is posted when the total is 0.
        $lines = $type === 'Increase'
            ? [[$inv, $totalCents, 0], [$counter, 0, $totalCents]]
            : [[$counter, $totalCents, 0], [$inv, 0, $totalCents]];
        farm_wip_journal($pdo, 'fgadjust', $adjId, $date, "Finished goods adjustment #$adjId $name ($type)", $totalCents, $lines);

        farm_fg_check_stock($pdo, [$good, $oldGood]);
        farm_log($pdo, $id > 0 ? 'Update' : 'Add', ($id > 0 ? 'Finished goods adjustment updated' : 'Finished goods adjustment added')
            . ": #$adjId $name $type " . dt_qty($qty) . ' ' . $stock['unit']);

        return $adjId;
    });

    return ['success' => true, 'message' => 'Finished goods adjustment #' . $newId . ($id > 0 ? ' updated' : ' saved') . ' successfully.', 'id' => $newId];
}

function farm_fga_delete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    farm_run($pdo, static function () use ($pdo, $id): void {
        $st = $pdo->prepare('SELECT a.finishedgoodid, a.adjustmenttype, a.quantity, COALESCE(g.finishedgoodname, \'\') AS name
            FROM fgadjustments a LEFT JOIN finishedgoods g ON g.finishedgoodid = a.finishedgoodid
            WHERE a.fgadjustmentid = :i FOR UPDATE');
        $st->execute(['i' => $id]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        if ($a === false) {
            throw new FarmFail('Adjustment not found. Refresh the page.', '');
        }
        farm_journal_delete($pdo, $id, 'fgadjust');
        farm_move_guard($pdo, 'FinishedGood', $id);
        $pdo->prepare('DELETE FROM fgadjustments WHERE fgadjustmentid = :i')->execute(['i' => $id]);
        farm_fg_check_stock($pdo, [(int)$a['finishedgoodid']]);
        farm_log($pdo, 'Delete', "Finished goods adjustment deleted: #$id {$a['name']} {$a['adjustmenttype']} " . dt_qty($a['quantity']));
    });

    return ['success' => true, 'message' => 'Finished goods adjustment #' . $id . ' deleted.'];
}

/* ---------- Finished goods expenses (table fgexpenses, journal sourcetype 'fgexpense') ---------- */

/** Read and validate the posted expense. Totals are computed here, never trusted from the browser. */
function farm_fge_input(PDO $pdo): array
{
    $date     = trim((string)($_POST['expensedate'] ?? ''));
    $payee    = trim((string)($_POST['payee'] ?? ''));
    $desc     = trim((string)($_POST['description'] ?? ''));
    $amount   = trim((string)($_POST['amount'] ?? ''));
    $paidRaw  = trim((string)($_POST['paidamount'] ?? ''));
    $paidRaw  = $paidRaw === '' ? '0' : $paidRaw;
    $expAcc   = (int)($_POST['expenseaccountid'] ?? 0);
    $paidFrom = (int)($_POST['paidfromaccountid'] ?? 0);
    $payable  = (int)($_POST['payableaccountid'] ?? 0);
    $note     = trim((string)($_POST['note'] ?? ''));

    if (!farm_valid_date($date)) {
        throw new FarmFail('A valid expense date is required.', 'fge-date');
    }
    if ($payee === '' || mb_strlen($payee) > 150) {
        throw new FarmFail('Payee is required (maximum 150 characters).', 'fge-payee');
    }
    if ($desc === '' || mb_strlen($desc) > 255) {
        throw new FarmFail('Description is required (maximum 255 characters).', 'fge-description');
    }
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/D', $amount) || (float)$amount <= 0) {
        throw new FarmFail('Amount must be above 0 (up to 2 decimals).', 'fge-amount');
    }
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/D', $paidRaw)) {
        throw new FarmFail('Paid Amount must be 0 or more with up to 2 decimals.', 'fge-paid');
    }
    if (mb_strlen($note) > 255) {
        throw new FarmFail('Note is too long (maximum 255 characters).', 'fge-note');
    }
    $accounts = farm_accounts($pdo);
    if (!isset($accounts['loss'][$expAcc])) {
        throw new FarmFail('Select the expense account.', 'fge-expense');
    }
    $totalCents = farm_cents($amount);
    $paidCents  = farm_cents($paidRaw);
    if ($paidCents > $totalCents) {
        throw new FarmFail('Paid Amount cannot be above the Amount.', 'fge-paid');
    }
    $unpaidCents = $totalCents - $paidCents;
    if ($paidCents > 0 && !isset($accounts['paidfrom'][$paidFrom])) {
        throw new FarmFail('Select the account the payment came from.', 'fge-paidfrom');
    }
    if ($unpaidCents > 0 && !isset($accounts['payable'][$payable])) {
        throw new FarmFail('Select the payable account for the unpaid part.', 'fge-payable');
    }

    return [
        'date' => $date, 'payee' => $payee, 'desc' => $desc, 'note' => $note, 'expAcc' => $expAcc,
        'totalCents' => $totalCents, 'paidCents' => $paidCents, 'unpaidCents' => $unpaidCents,
        'paidFromId' => $paidCents > 0 ? $paidFrom : null,
        'payableId'  => $unpaidCents > 0 ? $payable : null,
    ];
}

/** Write one expense and its journal entry in one transaction. $editId = 0 creates, $editId > 0 replaces. */
function farm_fge_write(PDO $pdo, array $d, int $editId): int
{
    return (int)farm_run($pdo, static function () use ($pdo, $d, $editId): int {
        $row = [
            'd' => $d['date'], 'p' => $d['payee'], 'x' => $d['desc'], 'a' => farm_money($d['totalCents']), 'pa' => farm_money($d['paidCents']),
            'e' => $d['expAcc'], 'f' => $d['paidFromId'], 'y' => $d['payableId'], 'n' => $d['note'] === '' ? null : $d['note'],
        ];
        if ($editId > 0) {
            $st = $pdo->prepare('SELECT fgexpenseid FROM fgexpenses WHERE fgexpenseid = :i FOR UPDATE');
            $st->execute(['i' => $editId]);
            if ($st->fetchColumn() === false) {
                throw new FarmFail('Expense not found. Refresh the page.', '');
            }
            $pdo->prepare('UPDATE fgexpenses SET expensedate = :d, payee = :p, description = :x, amount = :a, paidamount = :pa,
                expenseaccountid = :e, paidfromaccountid = :f, payableaccountid = :y, note = :n WHERE fgexpenseid = :i')->execute($row + ['i' => $editId]);
            farm_journal_delete($pdo, $editId, 'fgexpense');
            $id = $editId;
        } else {
            $pdo->prepare('INSERT INTO fgexpenses (expensedate, payee, description, amount, paidamount, expenseaccountid, paidfromaccountid, payableaccountid, note)
                VALUES (:d, :p, :x, :a, :pa, :e, :f, :y, :n)')->execute($row);
            $id = (int)$pdo->lastInsertId();
        }

        // Journal: Dr Expense, Cr paid-from (paid part), Cr payable (unpaid part)
        $lines = [[$d['expAcc'], $d['totalCents'], 0]];
        if ($d['paidCents'] > 0) {
            $lines[] = [(int)$d['paidFromId'], 0, $d['paidCents']];
        }
        if ($d['unpaidCents'] > 0) {
            $lines[] = [(int)$d['payableId'], 0, $d['unpaidCents']];
        }
        farm_wip_journal($pdo, 'fgexpense', $id, $d['date'], "Finished goods expense #$id {$d['payee']} - {$d['desc']}", $d['totalCents'], $lines);

        if ($d['paidCents'] > 0) {
            $pdo->prepare('SELECT accountid FROM accounts WHERE accountid = :a FOR UPDATE')->execute(['a' => $d['paidFromId']]);
            if (farm_balance($pdo, (int)$d['paidFromId']) < 0) {
                throw new FarmFail('Not enough money in the paid-from account.', 'fge-paidfrom');
            }
        }
        farm_log($pdo, $editId > 0 ? 'Update' : 'Add', ($editId > 0 ? 'Finished goods expense updated' : 'Finished goods expense added') . ": #$id {$d['payee']} " . farm_money($d['totalCents']));

        return $id;
    });
}

function farm_fge_save(PDO $pdo): array
{
    $id    = max(0, (int)($_POST['id'] ?? 0));
    $newId = farm_fge_write($pdo, farm_fge_input($pdo), $id);

    return ['success' => true, 'message' => 'Finished goods expense #' . $newId . ($id > 0 ? ' updated' : ' saved') . ' successfully.', 'id' => $newId];
}

function farm_fge_list(PDO $pdo): array
{
    $rows = $pdo->query('SELECT e.fgexpenseid AS id, e.expensedate, e.payee, e.description, COALESCE(a.accountname, \'\') AS accountname, e.amount, e.paidamount
        FROM fgexpenses e LEFT JOIN accounts a ON a.accountid = e.expenseaccountid
        ORDER BY e.expensedate DESC, e.fgexpenseid DESC')->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $total = farm_cents($r['amount']);
        $paid  = farm_cents($r['paidamount']);
        $out[] = [
            'id' => (int)$r['id'], 'expensedate' => (string)$r['expensedate'], 'payee' => (string)$r['payee'], 'description' => (string)$r['description'],
            'account' => (string)$r['accountname'], 'total' => farm_money($total), 'paid' => farm_money($paid),
            'balance' => farm_money(max(0, $total - $paid)), 'status' => farm_status($total, $paid),
        ];
    }

    return ['success' => true, 'data' => $out];
}

function farm_fge_get(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    $st = $pdo->prepare('SELECT fgexpenseid, expensedate, payee, description, amount, paidamount, expenseaccountid, paidfromaccountid, payableaccountid, note
        FROM fgexpenses WHERE fgexpenseid = :i');
    $st->execute(['i' => $id]);
    $e = $st->fetch(PDO::FETCH_ASSOC);
    if ($e === false) {
        throw new FarmFail('Expense not found. Refresh the page.', '');
    }

    return ['success' => true, 'data' => [
        'id' => (int)$e['fgexpenseid'], 'expensedate' => (string)$e['expensedate'], 'payee' => (string)$e['payee'], 'description' => (string)$e['description'],
        'amount' => farm_dec($e['amount']), 'paidamount' => farm_dec($e['paidamount']), 'expenseaccountid' => (int)$e['expenseaccountid'],
        'paidfromaccountid' => (int)($e['paidfromaccountid'] ?? 0), 'payableaccountid' => (int)($e['payableaccountid'] ?? 0), 'note' => (string)($e['note'] ?? ''),
    ]];
}

function farm_fge_delete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    farm_run($pdo, static function () use ($pdo, $id): void {
        $st = $pdo->prepare('SELECT payee, amount FROM fgexpenses WHERE fgexpenseid = :i FOR UPDATE');
        $st->execute(['i' => $id]);
        $e = $st->fetch(PDO::FETCH_ASSOC);
        if ($e === false) {
            throw new FarmFail('Expense not found. Refresh the page.', '');
        }
        farm_journal_delete($pdo, $id, 'fgexpense');
        $pdo->prepare('DELETE FROM fgexpenses WHERE fgexpenseid = :i')->execute(['i' => $id]);
        farm_log($pdo, 'Delete', "Finished goods expense deleted: #$id {$e['payee']} " . farm_dec($e['amount']));
    });

    return ['success' => true, 'message' => 'Finished goods expense #' . $id . ' deleted.'];
}

/* ---------- Payment list (Paid From / Receive In): administrator default + user stars, saved in the database ---------- */

function farm_paylist_user(): int
{
    foreach (['userid', 'user_id', 'id'] as $k) {
        if (isset($_SESSION[$k]) && (int)$_SESSION[$k] > 0) {
            return (int)$_SESSION[$k];
        }
    }

    return 0;
}

/** Accounts of the Paid From list with their flags: star (my list) and isdefault (administrator list). */
function farm_paylist_data(PDO $pdo, array $paidfrom): array
{
    $uid      = farm_paylist_user();
    $defaults = [];
    $stars    = [];
    try {
        $defaults = array_map('intval', $pdo->query('SELECT accountid FROM accounts WHERE showinpayment = 1')->fetchAll(PDO::FETCH_COLUMN));
        if ($uid > 0) {
            $st = $pdo->prepare('SELECT accountid FROM useraccountstars WHERE userid = :u');
            $st->execute(['u' => $uid]);
            $stars = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        }
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
            throw $e;
        }
        error_log('[farms payment list] ' . $e->getMessage());
    }
    $out = [];
    foreach ($paidfrom as $id => $name) {
        $out[] = ['id' => (int)$id, 'name' => (string)$name, 'star' => in_array((int)$id, $stars, true) ? 1 : 0, 'balance' => farm_money(farm_balance($pdo, (int)$id)), 'isdefault' => in_array((int)$id, $defaults, true) ? 1 : 0];
    }

    return ['accounts' => $out, 'admin' => dt_has_permission(10, 1) ? 1 : 0];
}

/** scope "me": star / un-star for the signed-in user. scope "default": administrator only, sets accounts.showinpayment. */
function farm_paylist_set(PDO $pdo): array
{
    $scope = (string)($_POST['scope'] ?? '');
    $id    = max(0, (int)($_POST['accountid'] ?? 0));
    $on    = (string)($_POST['on'] ?? '') === '1';
    if (!in_array($scope, ['me', 'default'], true)) {
        throw new FarmFail('Unknown list.', '');
    }
    if (!isset(farm_accounts($pdo)['paidfrom'][$id])) {
        throw new FarmFail('The selected account does not exist.', '');
    }
    if ($scope === 'default') {
        if (!dt_has_permission(10, 1)) {
            throw new FarmFail('Only an administrator can change the default list.', '');
        }
        farm_run($pdo, static function () use ($pdo, $id, $on): void {
            $pdo->prepare('UPDATE accounts SET showinpayment = :v WHERE accountid = :i')->execute(['v' => $on ? 1 : 0, 'i' => $id]);
            farm_log($pdo, 'Update', 'Payment list default ' . ($on ? 'on' : 'off') . ': account #' . $id);
        });

        return ['success' => true, 'message' => 'Default list saved for every user.'];
    }
    $uid = farm_paylist_user();
    if ($uid <= 0) {
        throw new FarmFail('Sign in again to save your list.', '');
    }
    if ($on) {
        $pdo->prepare('INSERT IGNORE INTO useraccountstars (userid, accountid) VALUES (:u, :a)')->execute(['u' => $uid, 'a' => $id]);
    } else {
        $pdo->prepare('DELETE FROM useraccountstars WHERE userid = :u AND accountid = :a')->execute(['u' => $uid, 'a' => $id]);
    }

    return ['success' => true, 'message' => 'Your list was saved.'];
}

/** Removes every star of the signed-in user, so the default list is used again. */
function farm_paylist_reset(PDO $pdo): array
{
    $uid = farm_paylist_user();
    if ($uid <= 0) {
        throw new FarmFail('Sign in again to change your list.', '');
    }
    $pdo->prepare('DELETE FROM useraccountstars WHERE userid = :u')->execute(['u' => $uid]);

    return ['success' => true, 'message' => 'Your list was reset. The default list is used.'];
}

/* ================================================================
 * Move Items: farm item (raw material / finished good) <-> Product
 * Farm side = an adjustment row (Decrease or Increase), so the stock views stay correct.
 * Product side = products.quantity and products.unitcost.
 * Journal (sourcetype itemmove): Dr destination inventory, Cr source inventory.
 * ============================================================== */

/** An adjustment made by Move Items cannot be edited or deleted on the Adjustments screen. */
function farm_move_guard(PDO $pdo, string $kind, int $adjId): void
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM itemmoves WHERE itemtype = :t AND faradjustmentid = :a');
    $st->execute(['t' => $kind, 'a' => $adjId]);
    if ((int)$st->fetchColumn() > 0) {
        throw new FarmFail('This adjustment was made by Move Items. Edit or delete it in Move Items > History.', '');
    }
}

/** Items with stock, products with stock and the inventory accounts for the Move Items form. */
function farm_move_lookups(PDO $pdo): array
{
    $acc  = farm_accounts($pdo);
    $pair = static fn (array $l): array => array_map(
        static fn (int|string $id, string $name): array => ['id' => (int)$id, 'name' => $name],
        array_keys($l),
        array_values($l)
    );
    $stock = static function (string $sql) use ($pdo): array {
        $out = [];
        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = [
                'id' => (int)$r['id'], 'name' => (string)$r['name'], 'unit' => (string)$r['unit'],
                'qty' => number_format((float)$r['qty'], 4, '.', ''), 'cost' => farm_dec($r['cost']),
            ];
        }

        return $out;
    };
    $products = [];
    foreach ($pdo->query('SELECT productid, productname, salesunit, quantity, unitcost FROM products ORDER BY productname')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $products[] = [
            'id' => (int)$r['productid'], 'name' => (string)$r['productname'], 'unit' => (string)$r['salesunit'],
            'qty' => (string)(int)$r['quantity'], 'cost' => farm_dec($r['unitcost']),
        ];
    }

    return ['success' => true, 'data' => [
        'rm' => $stock('SELECT rawmaterialid AS id, rawmaterialname AS name, unit, availablequantity AS qty, purchasecost AS cost FROM rawmaterialstock ORDER BY rawmaterialname'),
        'fg' => $stock('SELECT finishedgoodid AS id, finishedgoodname AS name, unit, availablequantity AS qty, stockcost AS cost FROM finishedgoodstock ORDER BY finishedgoodname'),
        'products' => $products,
        'acc' => [
            'rm'      => $pair($acc['inventory']),
            'fg'      => $pair($acc['fg']),
            'product' => $pair($acc['product']),
        ],
    ]];
}

/** Like farm_run, but joins a transaction that is already open. */
function farm_move_run(PDO $pdo, callable $fn): mixed
{
    return $pdo->inTransaction() ? $fn() : farm_run($pdo, $fn);
}

/** Save several new moves in one transaction: every line is saved, or none. */
function farm_move_save_lines(PDO $pdo): array
{
    $lines = json_decode((string)($_POST['lines'] ?? ''), true);
    if (!is_array($lines) || count($lines) < 1 || count($lines) > 50) {
        throw new FarmFail('Add from 1 to 50 lines.', '');
    }
    $base = $_POST;
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');   // each line must read the latest stock
    farm_run($pdo, static function () use ($pdo, $lines, $base): void {
        foreach (array_values($lines) as $i => $l) {
            $l = is_array($l) ? $l : [];
            $_POST = array_merge($base, [
                'id' => 0,
                'itemid' => (int)($l['itemid'] ?? 0),
                'productid' => (int)($l['productid'] ?? 0),
                'quantity' => (string)($l['quantity'] ?? ''),
            ]);
            try {
                farm_move_save($pdo);
            } catch (FarmFail $e) {
                throw new FarmFail('Line ' . ($i + 1) . ': ' . $e->getMessage(), $e->field);
            }
        }
    });
    $_POST = $base;

    return ['success' => true, 'message' => count($lines) . ' move line(s) saved successfully.'];
}

/** Primary key column of itemmoves, read from the database. */
function farm_move_pk(PDO $pdo): string
{
    $key = $pdo->query("SHOW KEYS FROM itemmoves WHERE Key_name = 'PRIMARY'")->fetch(PDO::FETCH_ASSOC);
    $col = (string)($key['Column_name'] ?? '');
    if (!preg_match('/^\w+$/D', $col)) {
        throw new RuntimeException('Table itemmoves has no primary key.');
    }

    return $col;
}

function farm_move_list(PDO $pdo): array
{
    $pk   = farm_move_pk($pdo);
    $rows = $pdo->query("SELECT m.*, COALESCE(IF(m.itemtype = 'RawMaterial', r.rawmaterialname, g.finishedgoodname), '') AS itemname,
            COALESCE(p.productname, '') AS productname
        FROM itemmoves m
        LEFT JOIN rawmaterials r ON m.itemtype = 'RawMaterial' AND r.rawmaterialid = m.itemid
        LEFT JOIN finishedgoods g ON m.itemtype = 'FinishedGood' AND g.finishedgoodid = m.itemid
        LEFT JOIN products p ON p.productid = m.productid
        ORDER BY m.moveddate DESC, m.`$pk` DESC")->fetchAll(PDO::FETCH_ASSOC);
    $out = array_map(static fn (array $r): array => [
        'id' => (int)$r[$pk], 'moveddate' => (string)$r['moveddate'], 'direction' => (string)$r['direction'],
        'kind' => (string)$r['itemtype'], 'itemid' => (int)$r['itemid'], 'itemname' => (string)$r['itemname'],
        'productid' => (int)$r['productid'], 'productname' => (string)$r['productname'],
        'quantity' => (int)round((float)$r['quantity']), 'costeach' => farm_dec($r['costeach']), 'totalcost' => farm_dec($r['totalcost']),
        'farmaccountid' => (int)$r['farminventoryaccountid'], 'productaccountid' => (int)$r['productinventoryaccountid'],
        'note' => (string)($r['note'] ?? ''),
    ], $rows);

    return ['success' => true, 'data' => $out];
}

/** Undo one move: product stock and cost, adjustment row, journal entry, itemmoves row. Call inside a transaction. */
function farm_move_reverse(PDO $pdo, int $id): array
{
    $pk = farm_move_pk($pdo);
    $st = $pdo->prepare("SELECT * FROM itemmoves WHERE `$pk` = :i FOR UPDATE");
    $st->execute(['i' => $id]);
    $m = $st->fetch(PDO::FETCH_ASSOC);
    if ($m === false) {
        throw new FarmFail('Move not found. Refresh the page.', '');
    }
    $st = $pdo->prepare('SELECT productname, quantity, unitcost FROM products WHERE productid = :i FOR UPDATE');
    $st->execute(['i' => (int)$m['productid']]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if ($p === false) {
        throw new FarmFail('The product of this move no longer exists.', '');
    }
    $qty   = (int)round((float)$m['quantity']);
    $total = farm_cents($m['totalcost']);
    $pQty  = (int)$p['quantity'];
    $pCost = farm_cents($p['unitcost']);

    if ($m['direction'] === 'ToProduct') {
        $newQty = $pQty - $qty;
        if ($newQty < 0) {
            throw new FarmFail('Cannot change this move: only ' . number_format($pQty) . ' of ' . $p['productname'] . ' remain, but ' . number_format($qty) . ' were moved. Make a Move in the opposite direction instead.', '');
        }
        $newCost = $newQty > 0 ? max(0, (int)round(($pQty * $pCost - $total) / $newQty)) : $pCost;
    } else {
        $newQty = $pQty + $qty;
        if ($newQty > 9999999) {
            throw new FarmFail('Cannot change this move: ' . $p['productname'] . ' stock would exceed 9,999,999.', '');
        }
        $newCost = (int)round(($pQty * $pCost + $total) / $newQty);
    }
    $pdo->prepare('UPDATE products SET quantity = :q, unitcost = :c WHERE productid = :i')
        ->execute(['q' => $newQty, 'c' => farm_money($newCost), 'i' => (int)$m['productid']]);
    $pdo->prepare($m['itemtype'] === 'RawMaterial'
        ? 'DELETE FROM rawmaterialadjustments WHERE rawmaterialadjustmentid = :a'
        : 'DELETE FROM fgadjustments WHERE fgadjustmentid = :a')->execute(['a' => (int)$m['faradjustmentid']]);
    farm_journal_delete($pdo, $id, 'itemmove');
    $pdo->prepare("DELETE FROM itemmoves WHERE `$pk` = :i")->execute(['i' => $id]);

    return $m;
}

/** After reversing a move, the old farm item must not be left with negative stock. */
function farm_move_check_old(PDO $pdo, array $m): void
{
    if ($m['itemtype'] === 'RawMaterial') {
        farm_check_stock($pdo, [(int)$m['itemid']]);
    } else {
        farm_fg_check_stock($pdo, [(int)$m['itemid']]);
    }
}

function farm_move_delete(PDO $pdo): array
{
    $id = max(0, (int)($_POST['id'] ?? 0));
    farm_run($pdo, static function () use ($pdo, $id): void {
        farm_move_check_old($pdo, farm_move_reverse($pdo, $id));
        farm_log($pdo, 'Delete', 'Item move deleted: #' . $id);
    });

    return ['success' => true, 'message' => 'Move #' . $id . ' deleted.'];
}

/** Save one move (one transaction): stock on both sides, unit cost, adjustment row, itemmoves row, journal entry. */
function farm_move_save(PDO $pdo): array
{
    $dir     = trim((string)($_POST['direction'] ?? ''));
    $kind    = trim((string)($_POST['kind'] ?? ''));
    $item    = max(0, (int)($_POST['itemid'] ?? 0));
    $prod    = max(0, (int)($_POST['productid'] ?? 0));
    $qty     = trim((string)($_POST['quantity'] ?? ''));
    $date    = trim((string)($_POST['moveddate'] ?? ''));
    $farmAcc = (int)($_POST['farmaccountid'] ?? 0);
    $prodAcc = (int)($_POST['productaccountid'] ?? 0);
    $note    = trim((string)($_POST['note'] ?? ''));

    if (!in_array($dir, ['ToProduct', 'FromProduct'], true)) {
        throw new FarmFail('Select the direction of the move.', 'mv-direction');
    }
    if (!in_array($kind, ['RawMaterial', 'FinishedGood'], true)) {
        throw new FarmFail('Select the farm item type.', 'mv-kind');
    }
    if ($item === 0) {
        throw new FarmFail('Farm item is required.', 'mv-item');
    }
    if ($prod === 0) {
        throw new FarmFail('Product is required.', 'mv-product');
    }
    if (!preg_match('/^\d{1,7}$/D', $qty) || (int)$qty <= 0 || (int)$qty > 9999999) {
        throw new FarmFail('Quantity must be a whole number from 1 to 9,999,999 (products are kept in whole units).', 'mv-quantity');
    }
    if (!farm_valid_date($date)) {
        throw new FarmFail('A valid date is required.', 'mv-date');
    }
    if (mb_strlen($note) > 200) {
        throw new FarmFail('Note is too long (maximum 200 characters).', 'mv-note');
    }
    $accounts = farm_accounts($pdo);
    if (!isset(($kind === 'RawMaterial' ? $accounts['inventory'] : $accounts['fg'])[$farmAcc])) {
        throw new FarmFail('Select the farm inventory account.', 'mv-farmacc');
    }
    if (!isset($accounts['product'][$prodAcc])) {
        throw new FarmFail('Select the product inventory account.', 'mv-prodacc');
    }

    $editId = max(0, (int)($_POST['id'] ?? 0));   // 0 = new move
    $moveId = (int)farm_move_run($pdo, static function () use ($pdo, $dir, $kind, $item, $prod, $qty, $date, $farmAcc, $prodAcc, $note, $editId): int {
        $old = $editId > 0 ? farm_move_reverse($pdo, $editId) : null;   // undo first, then save the new values
        $raw  = $kind === 'RawMaterial';
        $qtyI = (int)$qty;

        // Lock the product, then the farm item (stock is read after the lock)
        $st = $pdo->prepare('SELECT productname, quantity, unitcost FROM products WHERE productid = :i FOR UPDATE');
        $st->execute(['i' => $prod]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if ($p === false) {
            throw new FarmFail('The selected product does not exist.', 'mv-product');
        }
        $pName = (string)$p['productname'];
        $pQty  = (int)$p['quantity'];
        $pCost = farm_cents($p['unitcost']);

        $st = $pdo->prepare($raw ? 'SELECT rawmaterialname FROM rawmaterials WHERE rawmaterialid = :i' : 'SELECT finishedgoodname FROM finishedgoods WHERE finishedgoodid = :i');
        $st->execute(['i' => $item]);
        $name = $st->fetchColumn();
        if ($name === false) {
            throw new FarmFail('The selected farm item does not exist.', 'mv-item');
        }
        $name = (string)$name;
        $s    = $raw ? farm_stock($pdo, $item, 0, true) : farm_fga_stock($pdo, $item, 0, true);

        if ($dir === 'ToProduct') {
            if ($qtyI - $s['qty'] > 0.00005) {
                throw new FarmFail('Not enough stock: only ' . dt_qty($s['qty']) . ' ' . $s['unit'] . ' of ' . $name . ' available.', 'mv-quantity');
            }
            $stockCents = max(0, farm_cents($s['cost']));
            $totalCents = abs($qtyI - $s['qty']) < 0.00005
                ? $stockCents
                : ($s['qty'] > 0 ? (int)round($qtyI * $stockCents / $s['qty']) : 0);
            if ($pQty + $qtyI > 9999999) {
                throw new FarmFail('Cannot move: ' . $pName . ' stock would exceed 9,999,999.', 'mv-quantity');
            }
            $newCost = (int)round(($pQty * $pCost + $totalCents) / ($pQty + $qtyI));   // weighted average, same rule as a purchase
            if ($newCost > 999999999) {
                throw new FarmFail('The unit cost of ' . $pName . ' would be too large.', 'mv-quantity');
            }
            $pdo->prepare('UPDATE products SET quantity = :q, unitcost = :c WHERE productid = :i')
                ->execute(['q' => $pQty + $qtyI, 'c' => farm_money($newCost), 'i' => $prod]);
            $eachCents = (int)round($totalCents / $qtyI);
            $type      = 'Decrease';
        } else {
            if ($qtyI > $pQty) {
                throw new FarmFail('Not enough stock: only ' . number_format($pQty) . ' ' . $pName . ' available in Products.', 'mv-quantity');
            }
            $eachCents  = $pCost;
            $totalCents = $qtyI * $pCost;
            if ($totalCents > 99999999999) {
                throw new FarmFail('The move total is too large.', 'mv-quantity');
            }
            $pdo->prepare('UPDATE products SET quantity = :q WHERE productid = :i')->execute(['q' => $pQty - $qtyI, 'i' => $prod]);
            $type = 'Increase';
        }

        // Farm side: an adjustment row (this is what changes the farm stock and its cost in the views)
        $reason  = $dir === 'ToProduct' ? 'Moved to Products' : 'Moved from Products';
        $adjNote = mb_substr('Move ' . ($dir === 'ToProduct' ? 'to' : 'from') . ' Products: ' . $pName . ($note !== '' ? ' - ' . $note : ''), 0, 255);
        $pdo->prepare($raw
            ? 'INSERT INTO rawmaterialadjustments (rawmaterialid, adjustmenttype, quantity, costeach, totalcost, adjustmentdate, reason, inventoryaccountid, counteraccountid, note)
               VALUES (:m, :t, :q, :c, :tc, :d, :r, :i, :k, :n)'
            : 'INSERT INTO fgadjustments (finishedgoodid, adjustmenttype, quantity, costeach, totalcost, adjustmentdate, reason, inventoryaccountid, counteraccountid, note)
               VALUES (:m, :t, :q, :c, :tc, :d, :r, :i, :k, :n)')->execute([
            'm' => $item, 't' => $type, 'q' => $qty, 'c' => farm_money($eachCents), 'tc' => farm_money($totalCents),
            'd' => $date, 'r' => $reason, 'i' => $farmAcc, 'k' => $prodAcc, 'n' => $adjNote,
        ]);
        $adjId = (int)$pdo->lastInsertId();

        $pdo->prepare('INSERT INTO itemmoves (direction, itemtype, itemid, productid, quantity, costeach, totalcost, moveddate, faradjustmentid, farminventoryaccountid, productinventoryaccountid, note)
            VALUES (:dir, :k, :it, :p, :q, :c, :t, :d, :a, :fa, :pa, :n)')->execute([
            'dir' => $dir, 'k' => $kind, 'it' => $item, 'p' => $prod, 'q' => $qtyI, 'c' => farm_money($eachCents), 't' => farm_money($totalCents),
            'd' => $date, 'a' => $adjId, 'fa' => $farmAcc, 'pa' => $prodAcc, 'n' => $note === '' ? null : $note,
        ]);
        $id = (int)$pdo->lastInsertId();

        if ($old !== null) {
            $pk = farm_move_pk($pdo);
            $pdo->prepare("UPDATE itemmoves SET `$pk` = :o WHERE `$pk` = :n")->execute(['o' => $editId, 'n' => $id]);
            $id = $editId;
            farm_move_check_old($pdo, $old);
        }

        // Journal: Dr destination inventory, Cr source inventory (nothing is posted when the cost is 0)
        $lines = $dir === 'ToProduct'
            ? [[$prodAcc, $totalCents, 0], [$farmAcc, 0, $totalCents]]
            : [[$farmAcc, $totalCents, 0], [$prodAcc, 0, $totalCents]];
        farm_wip_journal($pdo, 'itemmove', $id, $date, 'Move #' . $id . ' ' . $name . ($dir === 'ToProduct' ? ' to ' : ' from ') . 'Product ' . $pName, $totalCents, $lines);

        if ($raw) {
            farm_check_stock($pdo, [$item]);
        } else {
            farm_fg_check_stock($pdo, [$item]);
        }
        farm_log($pdo, $old === null ? 'Add' : 'Update', 'Item move #' . $id . ': ' . $name . ($dir === 'ToProduct' ? ' -> ' : ' <- ') . 'Product ' . $pName . ' ' . $qtyI . ' ' . $s['unit']);

        return $id;
    });

    return ['success' => true, 'message' => 'Move #' . $moveId . ' saved successfully.', 'id' => $moveId];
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
            'wipsave'          => farm_wip_save($pdo),
            'wipdelete'        => farm_wip_delete($pdo),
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
            'wipdetail'        => farm_wip_detail($pdo),
            'paylistset'       => farm_paylist_set($pdo),
            'paylistreset'     => farm_paylist_reset($pdo),
            'wipmatsave'       => farm_wip_material_save($pdo),
            'wipmatdelete'     => farm_wip_material_delete($pdo),
            'wipcostsave'      => farm_wip_cost_save($pdo),
            'wipcostdelete'    => farm_wip_cost_delete($pdo),
            'wipactsave'       => farm_wip_activity_save($pdo),
            'fgsave'           => farm_fg_quick_save($pdo),
            'fgitemsave'       => farm_fg_save($pdo),
            'fgitemdelete'     => farm_fg_delete($pdo),
            'wiptransfersave'  => farm_wip_transfer_save($pdo),
            'wiptransferdelete' => farm_wip_transfer_delete($pdo),
            'wipclose'         => farm_wip_close($pdo),
            'wipreplace'       => farm_wip_replace($pdo),
            'wipreopen'        => farm_wip_reopen($pdo),
            'fgpurchasesave'   => farm_fgp_save($pdo),
            'fgpurchaseupdate' => farm_fgp_update($pdo),
            'fgpurchaseslist'  => farm_fgp_list($pdo),
            'fgpurchaseedit'   => farm_fgp_edit($pdo),
            'fgpurchaseget'    => farm_fgp_get($pdo),
            'fgpurchasedelete' => farm_fgp_delete($pdo),
            'fgsalesave'       => farm_fgs_save($pdo),
            'fgsaleupdate'     => farm_fgs_update($pdo),
            'fgsaleslist'      => farm_fgs_list($pdo),
            'fgsaleedit'       => farm_fgs_edit($pdo),
            'fgsaleget'        => farm_fgs_get($pdo),
            'fgsaledelete'     => farm_fgs_delete($pdo),
            'fgquotesave'      => farm_fgq_save($pdo),
            'fgquoteupdate'    => farm_fgq_update($pdo),
            'fgquoteslist'     => farm_fgq_list($pdo),
            'fgquoteedit'      => farm_fgq_edit($pdo),
            'fgquoteget'       => farm_fgq_get($pdo),
            'fgquotedelete'    => farm_fgq_delete($pdo),
            'fgadjinfo'        => farm_fga_info($pdo),
            'fgadjslist'       => farm_fga_list($pdo),
            'fgadjget'         => farm_fga_get($pdo),
            'fgadjsave'        => farm_fga_save($pdo),
            'fgadjdelete'      => farm_fga_delete($pdo),
            'fgexpensesave'    => farm_fge_save($pdo),
            'fgexpenseslist'   => farm_fge_list($pdo),
            'fgexpenseget'     => farm_fge_get($pdo),
            'fgexpensedelete'  => farm_fge_delete($pdo),
            'itemmovelookups'  => farm_move_lookups($pdo),
            'itemmovesave'     => farm_move_save($pdo),
            'itemmoveslist'    => farm_move_list($pdo),
            'itemmovedelete'   => farm_move_delete($pdo),
            'itemmovesavelines' => farm_move_save_lines($pdo),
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
$payCfg       = farm_paylist_data($pdo, $farmAccounts['paidfrom']);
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

// Finished Goods tab: rows from the view finishedgoodstock (the old fg fields above are replaced here, nothing was deleted)
$fgRows = $pdo->query('SELECT finishedgoodid, finishedgoodname, unit, availablequantity, stockcost, priceeach FROM finishedgoodstock ORDER BY finishedgoodname')->fetchAll(PDO::FETCH_ASSOC);
$farmTabs['fg']['fields'] = [
    ['finishedgoodname', 'Finished Good Name', 'text',  [], true,  'e.g. Galley', 150],
    ['unit',             'Unit',               'text',  [], true,  'e.g. bag, kg', 30],
    
];
$farmTabs['fg']['hideCols']  = ['unit', 'priceeach'];   // unit is typed in the form and shown beside the quantity (20 bag)
$farmTabs['fg']['extraCols'] = ['Available Quantity', 'Unit Cost', 'Total Cost'];
$farmTabs['fg']['rows']      = array_map(static fn (array $r): array => [(string)$r['finishedgoodname'], (string)$r['unit']], $fgRows);
$farmTabs['fg']['ids']       = array_map('intval', array_column($fgRows, 'finishedgoodid'));
$farmTabs['fg']['extras']    = array_map(static function (array $r): array {
    $q = (float)$r['availablequantity'];
    $c = (float)$r['stockcost'];
    $e = $q > 0 ? $c / $q : 0.0;

    return [
        [$q, dt_qty($r['availablequantity']) . ' ' . $r['unit']],
        [$e, '$' . number_format($e, 2)],
        [$c, '$' . number_format($c, 2)],
    ];
}, $fgRows);

// Raw Materials table rows (one value per field) and the id of each row
$farmTabs['rm']['rows'] = array_map(static fn (array $r): array => [$r['rawmaterialname'], $r['unit']], $rmRows);
$farmTabs['rm']['ids']  = array_map('intval', array_column($rmRows, 'rawmaterialid'));
$farmTabs['rm']['extras'] = array_map(static fn (array $r): array => [
    [(float)$r['availablequantity'], dt_qty($r['availablequantity']) . ' ' . $r['unit']],
    [(float)$r['availablequantity'] > 0 ? (float)$r['purchasecost'] / (float)$r['availablequantity'] : 0.0, '$' . number_format((float)$r['availablequantity'] > 0 ? (float)$r['purchasecost'] / (float)$r['availablequantity'] : 0.0, 2)],
    [(float)$r['purchasecost'], '$' . number_format((float)$r['purchasecost'], 2)],
], $rmRows);

// Work in Process table rows (one value per field, same order as the fields), the id of each row, the costs of each batch
// (view workinprocesssummary: materials, other costs, total) and its Status badge
$wipRows = $pdo->query('SELECT b.workinprocessbatchid, b.batchname, b.startdate, b.enddate, b.expectedoutput, b.unit, b.status, b.note,
        COALESCE(s.materialscost, 0) AS materialscost, COALESCE((SELECT SUM(c.amount) FROM workinprocesscosts c WHERE c.workinprocessbatchid = b.workinprocessbatchid AND c.activitytype IS NULL), 0) AS runningcosts, (COALESCE((SELECT SUM(wm.totalcost) FROM workinprocessmaterials wm WHERE wm.workinprocessbatchid = b.workinprocessbatchid), 0) + COALESCE((SELECT SUM(wc.amount) FROM workinprocesscosts wc WHERE wc.workinprocessbatchid = b.workinprocessbatchid), 0)) AS totalcost, COALESCE(w.tcost, 0) AS transferredcost, COALESCE(w.tqty, 0) AS transferredqty
    FROM workinprocessbatches b
    LEFT JOIN workinprocesssummary s ON s.workinprocessbatchid = b.workinprocessbatchid
    LEFT JOIN (SELECT workinprocessbatchid, SUM(totalcost) AS tcost, SUM(quantity) AS tqty
        FROM wiptransfers GROUP BY workinprocessbatchid) w ON w.workinprocessbatchid = b.workinprocessbatchid
    ORDER BY b.workinprocessbatchid DESC')->fetchAll(PDO::FETCH_ASSOC);
$farmTabs['wp']['rows']   = array_map(static fn (array $r): array => [
    (string)$r['batchname'], (string)$r['startdate'], (string)($r['enddate'] ?? ''), $r['expectedoutput'] === null ? '' : farm_qty_plain($r['expectedoutput']), (string)($r['unit'] ?? ''), (string)($r['note'] ?? ''),
], $wipRows);
$farmTabs['wp']['ids']    = array_map('intval', array_column($wipRows, 'workinprocessbatchid'));
$farmTabs['wp']['extras'] = array_map(static fn (array $r): array => [
    [(float)$r['materialscost'], '$' . number_format((float)$r['materialscost'], 2)],
    [(float)$r['runningcosts'],    '$' . number_format((float)$r['runningcosts'], 2)],
    [(float)$r['totalcost'],     '$' . number_format((float)$r['totalcost'], 2)],
    [(float)$r['transferredcost'], '$' . number_format((float)$r['transferredcost'], 2)],
    [(farm_cents($r['totalcost']) - farm_cents($r['transferredcost'])) / 100, '$' . number_format((farm_cents($r['totalcost']) - farm_cents($r['transferredcost'])) / 100, 2)],
    $r['status'] === 'Closed'
        ? [0, trim('0 ' . $r['unit'])]
        : ($r['expectedoutput'] === null
            ? [-1, '-']
            : [$left = max(0.0, round((float)$r['expectedoutput'] - (float)$r['transferredqty'], 4)), trim(dt_qty($left) . ' ' . $r['unit'])]),
    [(string)$r['status'], (string)$r['status'], dt_status_cls((string)$r['status'])],
], $wipRows);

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
    ['workspace', 'Workspace', 'workspace', 14, 'workspace.php', []],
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
    /* REMOVED Tasks menu (same as dashboard.php) */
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
        /* REMOVED Tasks Report (same as dashboard.php) */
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
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@ttskch/select2-bootstrap4-theme@1.5.2/dist/select2-bootstrap4.min.css">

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
                            <?php if (isset($t['prefixCol'])): ?><th><?= dt_e($t['prefixCol']) ?></th><?php endif; ?>
                            <?php foreach ($t['fields'] as $f): if (in_array($f[0], $t['hideCols'] ?? [], true)) { continue; } ?><th><?= dt_e($f[1]) ?></th><?php endforeach; ?>
                            <?php foreach ($t['extraCols'] ?? [] as $c): ?><th<?= in_array($c, $t['leftCols'] ?? [], true) ? '' : ' class="text-right"' ?>><?= dt_e($c) ?></th><?php endforeach; ?>
                            <th class="px-act text-center">Action</th>
                          </tr>
                        </thead>
                        <tbody>
                          <?php foreach ($t['rows'] as $i => $row):
                              $vals = [];
                              foreach ($t['fields'] as $k => $f) { $vals[$f[0]] = $row[$k]; } ?>
                            <tr data-id="<?= (int)($t['ids'][$i] ?? 0) ?>" data-vals="<?= dt_e(json_encode($vals, $jsonFlags)) ?>">
                              <td><?= $i + 1 ?></td>
                              <?php if (isset($t['prefixCol'])): ?><td data-order="<?= (int)($t['ids'][$i] ?? 0) ?>">WIP-<?= (int)($t['ids'][$i] ?? 0) ?></td><?php endif; ?>
                              <?php foreach ($t['fields'] as $k => $f):
                                  if (in_array($f[0], $t['hideCols'] ?? [], true)) { continue; }
                                  $isStatus = in_array($f[0], ['status', 'stage'], true);
                                  $right    = in_array($f[2], ['number', 'money', 'qty'], true); ?>
                                <td<?= $right ? ' class="text-right"' : '' ?>>
                                  <?php if ($isStatus): ?>
                                    <span class="badge <?= dt_status_cls($row[$k]) ?>"><?= dt_e($row[$k]) ?></span>
                                  <?php else: ?>
                                    <?= dt_e(dt_cell($f, $row[$k])) ?><?= $f[0] === 'expectedoutput' && $row[$k] !== '' && ($vals['unit'] ?? '') !== '' ? ' ' . dt_e($vals['unit']) : '' ?>
                                  <?php endif; ?>
                                </td>
                              <?php endforeach; ?>
                              <?php foreach ($t['extras'][$i] ?? [] as $cell):
                                  $badge = (string)($cell[2] ?? ''); ?>
                                <td<?= $badge === '' ? ' class="text-right"' : '' ?> data-order="<?= dt_e($cell[0]) ?>"><?php if ($badge !== ''): ?><span class="badge <?= dt_e($badge) ?>"><?= dt_e($cell[1]) ?></span><?php else: ?><?= dt_e($cell[1]) ?><?php endif; ?></td>
                              <?php endforeach; ?>
                              <td>
                                <?php if ($p === 'wp'): ?><button type="button" class="btn btn-success act-btn btn-manage" title="Materials, costs and transfers" aria-label="Manage <?= dt_e($t['noun']) ?>"><i class="fas fa-cogs" aria-hidden="true"></i></button><?php endif; ?>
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
              <?php elseif ($f[2] === 'qty'): ?>
                <input type="number" class="form-control" id="<?= $id ?>" data-name="<?= dt_e($f[0]) ?>" min="0" max="999999.9999" step="0.0001" inputmode="decimal"<?= $f[4] ? ' required' : '' ?>>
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
                <th class="text-right">Unit Cost <span class="req">*</span></th>
                <th class="text-right">Total Cost</th>
                <th>Expire Date</th>
                <th>Inventory Account <span class="req">*</span> <span class="badge rmp-dr">Debit</span></th>
                <th class="text-center"><span class="sr-only">Remove</span></th>
              </tr>
            </thead>
            <tbody id="rmpLines"></tbody>
          </table>
        </div>
        <button type="button" class="btn btn-secondary btn-sm" id="rmpAddLine"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add Line</button>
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

<?php
$wbGoods    = dt_pdo()->query('SELECT finishedgoodid, finishedgoodname, unit FROM finishedgoods ORDER BY finishedgoodname')->fetchAll(PDO::FETCH_ASSOC);
$wbGoodOpts = '<option value="">Select finished good</option>';
foreach ($wbGoods as $g) {
    $wbGoodOpts .= '<option value="' . (int)$g['finishedgoodid'] . '" data-unit="' . dt_e($g['unit']) . '">' . dt_e($g['finishedgoodname']) . '</option>';
}
?>
<!-- ===================== Work in Process batch modal: materials, running costs, transfers, close ===================== -->
<div class="modal fade" id="modal-wb" tabindex="-1" role="dialog" aria-labelledby="wbTitle" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><span id="wbTitle">Work in Process</span> <span class="badge ml-2" id="wbStatus"></span></h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <p class="design-note mb-2" id="wbInfo"></p>
        <div class="wb-sum">
          <div class="wb-box"><div class="lbl">Farm Activities Costs</div><div class="val" id="wbSumAct">$0.00</div></div>
          <div class="wb-box"><div class="lbl">Raw Materials Cost</div><div class="val" id="wbSumMat">$0.00</div></div>
          <div class="wb-box"><div class="lbl">Running Costs</div><div class="val" id="wbSumCost">$0.00</div></div>
          <div class="wb-box"><div class="lbl">Total Cost</div><div class="val" id="wbSumTotal">$0.00</div></div>
          <div class="wb-box"><div class="lbl">Transferred</div><div class="val" id="wbSumTrf">$0.00</div></div>
          <div class="wb-box warn"><div class="lbl">Cost Left in WIP</div><div class="val" id="wbSumRem">$0.00</div></div>
          <div class="wb-box"><div class="lbl">Output / Expected</div><div class="val" id="wbSumQty">0</div></div>
        </div>

        <ul class="nav nav-tabs" id="wbTabs" role="tablist">
          <li class="nav-item"><a class="nav-link active" data-toggle="tab" href="#wbPaneAct" role="tab" aria-selected="true"><i class="fas fa-tractor mr-1" aria-hidden="true"></i>Farm Activities</a></li>
          <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#wbPaneMat" role="tab" aria-selected="false"><i class="fas fa-seedling mr-1" aria-hidden="true"></i>Materials Used</a></li>
          <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#wbPaneCost" role="tab" aria-selected="false"><i class="fas fa-coins mr-1" aria-hidden="true"></i>Running Costs</a></li>
          <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#wbPaneTrf" role="tab" aria-selected="false"><i class="fas fa-box-open mr-1" aria-hidden="true"></i>Transfers to Finished Goods</a></li>
        </ul>

        <div class="tab-content">
          <!-- ===== Materials ===== -->
          <div class="tab-pane fade" id="wbPaneMat" role="tabpanel">
            <div class="mb-2 wb-open-only"><button type="button" class="btn btn-success btn-sm" id="wbMatAdd"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Use Raw Material</button></div>
            <div class="rmp-panel wb-panel" id="wbMatPanel" hidden>
              <div class="rmp-panel-title">Use a raw material in this batch</div>
              <div class="form-row">
                <div class="form-group col-md-4">
                  <label for="wm-material">Raw Material <span class="req">*</span></label>
                  <select class="form-control" id="wm-material"><?= dt_rmp_mat_opts($rmpMaterials, $rmpUnits, 'Select raw material') ?></select>
                  <div class="invalid-feedback">Raw material is required.</div>
                </div>
                <div class="form-group col-md-3">
                  <label for="wm-quantity">Quantity <span class="req">*</span></label>
                  <div class="input-group">
                    <input type="number" class="form-control" id="wm-quantity" min="0" max="999999.9999" step="0.0001" inputmode="decimal">
                    <div class="input-group-append"><span class="input-group-text rmp-unit" id="wm-unit">unit</span></div>
                  </div>
                  <div class="invalid-feedback">Quantity must be above 0.</div>
                </div>
                <div class="form-group col-md-2"><label for="wm-cost">Unit Cost</label><input type="text" class="form-control" id="wm-cost" value="0.00" readonly tabindex="-1"></div>
                <div class="form-group col-md-3"><label for="wm-total">Total Cost</label><input type="text" class="form-control" id="wm-total" value="0.00" readonly tabindex="-1"></div>
              </div>
              <div class="rmp-balbox mb-2" id="wmInfo" aria-live="polite" hidden></div>
              <div class="form-row">
                <div class="form-group col-md-3">
                  <label for="wm-date">Date <span class="req">*</span></label>
                  <input type="date" class="form-control" id="wm-date">
                  <div class="invalid-feedback">A valid date is required.</div>
                </div>
                <div class="form-group col-md-4">
                  <label for="wm-inventory">Inventory Account <span class="req">*</span> <span class="badge rmp-cr">Credit</span></label>
                  <select class="form-control" id="wm-inventory"><?= dt_rmp_opts($rmpInventory, 'Select account') ?></select>
                  <div class="invalid-feedback">Inventory account is required.</div>
                </div>
                <div class="form-group col-md-5"><label for="wm-note">Note</label><input type="text" class="form-control" id="wm-note" maxlength="255"></div>
              </div>
              <p class="helper-line mb-2">Journal: Debit Work in Process, Credit the inventory account, at the average cost of the stock.</p>
              <button type="button" class="btn btn-success btn-sm wb-save" id="wmSave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
              <button type="button" class="btn btn-secondary btn-sm wb-cancel">Cancel</button>
            </div>
            <div class="table-scroll">
              <table class="table table-bordered table-sm wb-table">
                <thead><tr><th>#</th><th>Date</th><th>Raw Material</th><th class="text-right">Quantity</th><th class="text-right">Unit Cost</th><th class="text-right">Total Cost</th><th class="text-center">Action</th></tr></thead>
                <tbody id="wbMatBody"></tbody>
              </table>
            </div>
          </div>

          <!-- ===== Running costs ===== -->
          <div class="tab-pane fade" id="wbPaneCost" role="tabpanel">
            <div class="mb-2 wb-open-only"><button type="button" class="btn btn-success btn-sm" id="wbCostAdd"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add Running Cost</button></div>
            <div class="rmp-panel wb-panel" id="wbCostPanel" hidden>
              <div class="rmp-panel-title">Add a running cost to this batch (labour, transport, other)</div>
              <div class="form-row">
                <div class="form-group col-md-4">
                  <label for="wc-payee">Payee <span class="req">*</span></label>
                  <input type="text" class="form-control" id="wc-payee" maxlength="150">
                  <div class="invalid-feedback">Payee is required.</div>
                </div>
                <div class="form-group col-md-5">
                  <label for="wc-description">Description <span class="req">*</span></label>
                  <input type="text" class="form-control" id="wc-description" maxlength="255" placeholder="e.g. Labour, Shipping cost">
                  <div class="invalid-feedback">Description is required.</div>
                </div>
                <div class="form-group col-md-3">
                  <label for="wc-date">Date <span class="req">*</span></label>
                  <input type="date" class="form-control" id="wc-date">
                  <div class="invalid-feedback">A valid date is required.</div>
                </div>
              </div>
              <div class="form-row">
                <div class="form-group col-md-3">
                  <label for="wc-amount">Amount <span class="req">*</span></label>
                  <input type="number" class="form-control" id="wc-amount" min="0" step="0.01" inputmode="decimal">
                  <div class="invalid-feedback">Amount must be above 0.</div>
                </div>
                <div class="form-group col-md-3">
                  <label for="wc-paid">Paid Now</label>
                  <input type="number" class="form-control" id="wc-paid" min="0" step="0.01" inputmode="decimal" value="0.00">
                  <div class="invalid-feedback">Paid cannot be below 0 or above the Amount.</div>
                </div>
                <div class="form-group col-md-3">
                  <label for="wc-paidfrom">Paid From Account <span class="badge rmp-cr">Credit</span></label>
                  <select class="form-control" id="wc-paidfrom"><?= dt_rmp_opts($rmpPaidFrom, 'Select account') ?></select>
                  <div class="invalid-feedback">Paid From Account is required when something is paid.</div>
                </div>
                <div class="form-group col-md-3"><label for="wc-balance">Unpaid (Payable)</label><input type="text" class="form-control" id="wc-balance" value="0.00" readonly tabindex="-1"></div>
              </div>
              <div class="form-row">
                <div class="form-group col-md-5">
                  <label for="wc-payable">Payable Account (for the unpaid part) <span class="badge rmp-cr">Credit</span></label>
                  <select class="form-control" id="wc-payable"><?= dt_rmp_opts($rmpPayable, 'Select account') ?></select>
                  <div class="invalid-feedback">Payable Account is required when a balance remains.</div>
                </div>
                <div class="form-group col-md-7"><label for="wc-note">Note</label><input type="text" class="form-control" id="wc-note" maxlength="255"></div>
              </div>
              <p class="helper-line mb-2">Journal: Debit Work in Process, Credit cash or bank (paid part) and/or the payable account (unpaid part).</p>
              <button type="button" class="btn btn-success btn-sm wb-save" id="wcSave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
              <button type="button" class="btn btn-secondary btn-sm wb-cancel">Cancel</button>
            </div>
            <div class="table-scroll">
              <table class="table table-bordered table-sm wb-table">
                <thead><tr><th>#</th><th>Date</th><th>Payee</th><th>Description</th><th class="text-right">Amount</th><th class="text-right">Paid</th><th class="text-right">Unpaid</th><th class="text-center">Action</th></tr></thead>
                <tbody id="wbCostBody"></tbody>
              </table>
            </div>
          </div>

          <!-- ===== Farm Activities ===== -->
          <div class="tab-pane fade show active" id="wbPaneAct" role="tabpanel">
            <div class="mb-2 wb-open-only"><button type="button" class="btn btn-success btn-sm" id="wbActAdd"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add Activity</button></div>
            <div class="rmp-panel wb-panel" id="wbActPanel" hidden>
              <input type="hidden" id="wa-id" value="0">
              <div class="rmp-panel-title" id="wbActTitle">Add a farm activity to this batch</div>
              <div class="form-row">
                <div class="form-group col-md-3">
                  <label for="wa-type">Activity Type <span class="req">*</span></label>
                  <input type="text" class="form-control" id="wa-type" maxlength="50" list="waTypes" placeholder="Type or choose, e.g. Irrigation" autocomplete="off">
                  <datalist id="waTypes">
                    <?php foreach (FARM_ACTIVITY_TYPES as $at): ?><option value="<?= dt_e($at) ?>"></option><?php endforeach; ?>
                  </datalist>
                  <select hidden>
                  </select>
                  <div class="invalid-feedback">Activity type is required.</div>
                </div>
                <div class="form-group col-md-3">
                  <label for="wa-date">Date <span class="req">*</span></label>
                  <input type="date" class="form-control" id="wa-date">
                  <div class="invalid-feedback">A valid date is required.</div>
                </div>
                <div class="form-group col-md-6">
                  <label for="wa-payee">Payee <span class="req">*</span></label>
                  <input type="text" class="form-control" id="wa-payee" maxlength="150">
                  <div class="invalid-feedback">Payee is required.</div>
                </div>
              </div>
              <div class="form-row">
                <div class="form-group col-md-6">
                  <label for="wa-description">Description <span class="req">*</span></label>
                  <input type="text" class="form-control" id="wa-description" maxlength="255" placeholder="e.g. Tractor ploughing 2 hectares">
                  <div class="invalid-feedback">Description is required.</div>
                </div>
                <div class="form-group col-md-3">
                  <label for="wa-amount">Amount <span class="req">*</span></label>
                  <input type="number" class="form-control" id="wa-amount" min="0" step="0.01" inputmode="decimal">
                  <div class="invalid-feedback">Amount must be above 0.</div>
                </div>
                <div class="form-group col-md-3">
                  <label for="wa-paid">Paid Amount</label>
                  <input type="number" class="form-control" id="wa-paid" min="0" step="0.01" inputmode="decimal" value="0.00">
                  <div class="invalid-feedback">Paid cannot be below 0 or above the Amount.</div>
                </div>
              </div>
              <div class="form-row">
                <div class="form-group col-md-4">
                  <label for="wa-paidfrom">Paid From Account <span class="badge rmp-cr">Credit</span></label>
                  <select class="form-control" id="wa-paidfrom"><?= dt_rmp_opts($rmpPaidFrom, 'Select account') ?></select>
                  <div class="invalid-feedback">Paid From Account is required when something is paid.</div>
                </div>
                <div class="form-group col-md-3"><label for="wa-balance">Unpaid (Payable)</label><input type="text" class="form-control" id="wa-balance" value="0.00" readonly tabindex="-1"></div>
                <div class="form-group col-md-5">
                  <label for="wa-payable">Payable Account (for the unpaid part) <span class="badge rmp-cr">Credit</span></label>
                  <select class="form-control" id="wa-payable"><?= dt_rmp_opts($rmpPayable, 'Select account') ?></select>
                  <div class="invalid-feedback">Payable Account is required when a balance remains.</div>
                </div>
              </div>
              <div class="form-group"><label for="wa-note">Note</label><input type="text" class="form-control" id="wa-note" maxlength="255"></div>
              <p class="helper-line mb-2">Journal: Debit Work in Process, Credit Bank/Cash (paid part) and/or Payables (unpaid part).</p>
              <button type="button" class="btn btn-success btn-sm wb-save" id="waSave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
              <button type="button" class="btn btn-secondary btn-sm wb-cancel">Cancel</button>
            </div>
            <div class="table-scroll">
              <table class="table table-bordered table-sm wb-table">
                <thead><tr><th>#</th><th>Date</th><th>Type</th><th>Payee</th><th>Description</th><th class="text-right">Amount</th><th class="text-right">Paid</th><th class="text-right">Unpaid</th><th class="text-center">Action</th></tr></thead>
                <tbody id="wbActBody"></tbody>
              </table>
            </div>
          </div>

          <!-- ===== Transfers ===== -->
          <div class="tab-pane fade" id="wbPaneTrf" role="tabpanel">
            <div class="mb-2 wb-open-only"><button type="button" class="btn btn-success btn-sm" id="wbTrfAdd"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Transfer to Finished Goods</button></div>
            <div class="rmp-panel wb-panel" id="wbTrfPanel" hidden>
              <div class="rmp-panel-title">Move output of this batch to Finished Goods</div>
              <div class="form-row">
                <div class="form-group col-md-4">
                  <label for="wt-good">Finished Good <span class="req">*</span></label>
                  <div class="input-group">
                    <select class="form-control" id="wt-good"><?= $wbGoodOpts ?></select>
                    <div class="input-group-append"><button type="button" class="btn btn-success" id="wtGoodAdd" title="New finished good" aria-label="New finished good"><i class="fas fa-plus" aria-hidden="true"></i></button></div>
                  </div>
                  <div class="invalid-feedback">Finished good is required.</div>
                </div>
                <div class="form-group col-md-3">
                  <label for="wt-quantity">Quantity <span class="req">*</span></label>
                  <div class="input-group">
                    <input type="number" class="form-control" id="wt-quantity" min="0" max="999999.9999" step="0.0001" inputmode="decimal">
                    <div class="input-group-append"><span class="input-group-text rmp-unit" id="wt-unit">unit</span></div>
                  </div>
                  <div class="invalid-feedback">Quantity must be above 0.</div>
                </div>
                <div class="form-group col-md-2">
                  <label for="wt-date">Date <span class="req">*</span></label>
                  <input type="date" class="form-control" id="wt-date">
                  <div class="invalid-feedback">A valid date is required.</div>
                </div>
                <div class="form-group col-md-3"><label for="wt-note">Note</label><input type="text" class="form-control" id="wt-note" maxlength="255"></div>
              </div>
              <div class="custom-control custom-checkbox mb-2">
                <input type="checkbox" class="custom-control-input" id="wt-final">
                <label class="custom-control-label" for="wt-final">Final transfer (takes all the cost left, so the batch can be closed)</label>
              </div>
              <div class="rmp-balbox mb-2" id="wtEst" aria-live="polite">Enter the quantity to see the cost.</div>
              <p class="helper-line mb-2">Journal: Debit Finished Goods Inventory, Credit Work in Process.</p>
              <button type="button" class="btn btn-success btn-sm wb-save" id="wtSave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
              <button type="button" class="btn btn-secondary btn-sm wb-cancel">Cancel</button>
              <div class="rmp-panel wb-panel mt-3" id="wtNewPanel" hidden>
                <div class="rmp-panel-title">New finished good</div>
                <div class="form-row">
                  <div class="form-group col-md-7"><label for="wtgName">Name <span class="req">*</span></label><input type="text" class="form-control" id="wtgName" maxlength="150"><div class="invalid-feedback"></div></div>
                  <div class="form-group col-md-5"><label for="wtgUnit">Unit <span class="req">*</span></label><input type="text" class="form-control" id="wtgUnit" maxlength="30" placeholder="e.g. bag, kg"><div class="invalid-feedback"></div></div>
                </div>
                <button type="button" class="btn btn-success btn-sm wb-save" id="wtgSave"><i class="fas fa-check mr-1" aria-hidden="true"></i> Save</button>
                <button type="button" class="btn btn-secondary btn-sm" id="wtgCancel">Cancel</button>
              </div>
            </div>
            <div class="table-scroll">
              <table class="table table-bordered table-sm wb-table">
                <thead><tr><th>#</th><th>Date</th><th>Finished Good</th><th class="text-right">Quantity</th><th class="text-right">Unit Cost</th><th class="text-right">Total Cost</th><th>Type</th><th class="text-center">Action</th></tr></thead>
                <tbody id="wbTrfBody"></tbody>
              </table>
            </div>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-primary btn-sm mr-auto wb-open-only" id="wbClose"><i class="fas fa-lock mr-1" aria-hidden="true"></i> Close Batch</button>
        <button type="button" class="btn btn-success btn-sm mr-auto" id="wbReopen" hidden><i class="fas fa-lock-open mr-1" aria-hidden="true"></i> Reopen Batch</button>
        <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<?php
$fgsCustomers  = dt_pdo()->query('SELECT customerid, name FROM customers ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
$fgsReceivable = farm_receivable_accounts(dt_pdo());
?>
<!-- ===================== Finished Goods: Quotation modal (new and edit) ===================== -->
<div class="modal fade" id="modal-fgq" tabindex="-1" role="dialog" aria-labelledby="modalTitle-fgq" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable" role="document">
    <form class="modal-content" id="form-fgq" novalidate autocomplete="off">
      <div class="modal-header">
        <h5 class="modal-title" id="modalTitle-fgq">Make Quotation</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <div class="form-row">
          <div class="form-group col-md-4">
            <label for="fgq-customer">Customer <span class="req">*</span></label>
            <select class="form-control" id="fgq-customer" required><?= dt_rmp_opts($fgsCustomers, 'Select customer') ?></select>
            <div class="invalid-feedback">Customer is required.</div>
          </div>
          <div class="form-group col-md-2">
            <label for="fgq-date">Date <span class="req">*</span></label>
            <input type="date" class="form-control" id="fgq-date" required>
            <div class="invalid-feedback">Date is required.</div>
          </div>
          <div class="form-group col-md-2">
            <label for="fgq-valid">Valid Until</label>
            <input type="date" class="form-control" id="fgq-valid">
            <div class="invalid-feedback">Valid Until cannot be before the date.</div>
          </div>
          <div class="form-group col-md-4">
            <label for="fgq-reference">Reference</label>
            <input type="text" class="form-control" id="fgq-reference" maxlength="50">
          </div>
        </div>
        <div class="form-group">
          <label for="fgq-note">Note</label>
          <input type="text" class="form-control" id="fgq-note" maxlength="255">
        </div>

        <h3 class="rmp-section">Quoted Items</h3>
        <div class="table-scroll">
          <table class="table table-bordered table-sm rmp-lines">
            <thead>
              <tr>
                <th>Finished Good <span class="req">*</span></th>
                <th class="text-right">Quantity <span class="req">*</span></th>
                <th class="text-right">Unit Price <span class="req">*</span></th>
                <th class="text-right">Total Price</th>
                <th class="text-center"><span class="sr-only">Remove</span></th>
              </tr>
            </thead>
            <tbody id="fgqLines"></tbody>
          </table>
        </div>
        <button type="button" class="btn btn-secondary btn-sm" id="fgqAddLine"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add Item</button>

        <div class="form-row mt-3">
          <div class="form-group col-md-3 ml-auto">
            <label for="fgq-total">Total Amount</label>
            <input type="text" class="form-control text-right" id="fgq-total" value="0.00" readonly tabindex="-1" style="background:var(--surface);font-weight:600;">
          </div>
        </div>
        <p class="helper-line">A quotation does not change stock and writes no journal entry.</p>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-success btn-sm" id="fgqSubmit"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
        <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
      </div>
    </form>
  </div>
</div>

<template id="fgqLineTpl">
  <tr class="fgq-line">
    <td><select class="form-control rmp-mat fgq-good" aria-label="Finished good"><?= $wbGoodOpts ?></select></td>
    <td><div class="input-group"><input type="number" class="form-control rmp-qty fgq-qty" min="0" max="999999.9999" step="0.0001" inputmode="decimal" aria-label="Quantity"><div class="input-group-append"><span class="input-group-text rmp-unit" aria-label="Unit">unit</span></div></div></td>
    <td><input type="number" class="form-control rmp-cost fgq-price" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0.00" aria-label="Price each"></td>
    <td><input type="text" class="form-control rmp-total fgq-linetotal" value="0.00" readonly tabindex="-1" aria-label="Total price"></td>
    <td class="text-center"><button type="button" class="btn btn-danger act-btn fgq-del" title="Remove item" aria-label="Remove item"><i class="fas fa-times" aria-hidden="true"></i></button></td>
  </tr>
</template>

<!-- ===================== Finished Goods: Quotations list modal ===================== -->
<div class="modal fade" id="fgqListModal" tabindex="-1" role="dialog" aria-labelledby="fgqListTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="fgqListTitle">Finished Goods Quotations</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <table id="fgqTable" class="table table-hover table-bordered">
          <thead>
            <tr>
              <th class="px60">#</th>
              <th class="px120">Date</th>
              <th>Customer</th>
              <th class="px120">Reference</th>
              <th class="px120">Valid Until</th>
              <th class="px120">Total</th>
              <th class="px-fgq-act text-center">Action</th>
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

<!-- ===================== Finished Goods: delete quotation modal ===================== -->
<div class="modal fade" id="fgqDeleteModal" tabindex="-1" role="dialog" aria-labelledby="fgqDeleteTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="fgqDeleteTitle">Delete Quotation</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <p>Delete quotation <b id="fqNo"></b> for <b id="fqCustomer"></b>? This cannot be undone.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-danger btn-sm" id="btnConfirmFgqDelete"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete</button>
        <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
      </div>
    </div>
  </div>
</div>

<!-- ===================== Finished Goods: Adjustments list modal ===================== -->
<div class="modal fade" id="fgaListModal" tabindex="-1" role="dialog" aria-labelledby="fgaListTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="fgaListTitle">Finished Goods Adjustments</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <button type="button" class="btn btn-primary btn-sm" id="fgaNew"><i class="fas fa-plus mr-1" aria-hidden="true"></i> New Adjustment</button>
          <span class="design-note ml-2">Increase adds stock (found or counted extra). Decrease removes stock (damaged, expired, spilled).</span>
        </div>
        <table id="fgaTable" class="table table-hover table-bordered">
          <thead>
            <tr>
              <th class="px60">#</th>
              <th class="px120">Date</th>
              <th>Finished Good</th>
              <th class="px120">Type</th>
              <th class="px120">Quantity</th>
              <th class="px120">Unit Cost</th>
              <th class="px120">Total Cost</th>
              <th>Reason</th>
              <th class="px-fga-act text-center">Action</th>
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

<!-- ===================== Finished Goods: Adjustment modal (new and edit) ===================== -->
<div class="modal fade" id="modal-fga" tabindex="-1" role="dialog" aria-labelledby="modalTitle-fga" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable" role="document">
    <form class="modal-content" id="form-fga" novalidate autocomplete="off">
      <div class="modal-header">
        <h5 class="modal-title" id="modalTitle-fga">New Finished Goods Adjustment</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <div class="form-row">
          <div class="form-group col-md-6">
            <label for="fga-good">Finished Good <span class="req">*</span></label>
            <select class="form-control" id="fga-good" required><?= $wbGoodOpts ?></select>
            <div class="invalid-feedback">Finished Good is required.</div>
          </div>
          <div class="form-group col-md-3">
            <label for="fga-type">Type <span class="req">*</span></label>
            <select class="form-control" id="fga-type" required>
              <option value="">Select type</option>
              <option value="Increase">Increase</option>
              <option value="Decrease">Decrease</option>
            </select>
            <div class="invalid-feedback">Type is required.</div>
          </div>
          <div class="form-group col-md-3">
            <label for="fga-date">Date <span class="req">*</span></label>
            <input type="date" class="form-control" id="fga-date" required>
            <div class="invalid-feedback">Date is required.</div>
          </div>
        </div>

        <div class="rmp-balbox" id="fgaInfo" aria-live="polite" hidden></div>

        <div class="form-row">
          <div class="form-group col-md-4">
            <label for="fga-quantity">Quantity <span class="req">*</span></label>
            <div class="input-group">
              <input type="number" class="form-control" id="fga-quantity" min="0" max="999999.9999" step="0.0001" inputmode="decimal">
              <div class="input-group-append"><span class="input-group-text rmp-unit" id="fga-unit" aria-label="Unit">unit</span></div>
            </div>
            <div class="invalid-feedback">Quantity must be above 0.</div>
          </div>
          <div class="form-group col-md-4">
            <label for="fga-cost">Unit Cost</label>
            <input type="number" class="form-control" id="fga-cost" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0.00">
            <div class="invalid-feedback">Unit Cost must be 0 or more.</div>
          </div>
          <div class="form-group col-md-4">
            <label for="fga-total">Total Cost</label>
            <input type="text" class="form-control" id="fga-total" value="0.00" readonly tabindex="-1">
          </div>
        </div>

        <div class="form-row">
          <div class="form-group col-md-6">
            <label for="fga-reason">Reason <span class="req">*</span></label>
            <input type="text" class="form-control" id="fga-reason" maxlength="100" list="fgaReasons" placeholder="e.g. Damaged, Expired, Spillage, Count correction" required>
            <datalist id="fgaReasons">
              <option value="Damaged"></option>
              <option value="Expired"></option>
              <option value="Spillage"></option>
              <option value="Theft or loss"></option>
              <option value="Count correction"></option>
              <option value="Found stock"></option>
            </datalist>
            <div class="invalid-feedback">Reason is required.</div>
          </div>
          <div class="form-group col-md-6">
            <label for="fga-note">Note</label>
            <input type="text" class="form-control" id="fga-note" maxlength="255">
          </div>
        </div>

        <div class="form-row">
          <div class="form-group col-md-6">
            <label for="fga-inventory">Finished Goods Inventory Account <span class="req">*</span> <span class="badge" id="fga-inv-badge" hidden></span></label>
            <select class="form-control" id="fga-inventory" required><?= dt_rmp_opts($farmAccounts['fg'], 'Select account') ?></select>
            <div class="invalid-feedback">Inventory Account is required.</div>
          </div>
          <div class="form-group col-md-6">
            <label for="fga-counter"><span id="fga-counter-label">Gain / Loss Account</span> <span class="req">*</span> <span class="badge" id="fga-counter-badge" hidden></span></label>
            <select class="form-control" id="fga-counter" required><option value="">Select type first</option></select>
            <div class="invalid-feedback">This account is required.</div>
          </div>
        </div>

        <h3 class="rmp-section">Journal Entry Preview</h3>
        <div class="table-scroll">
          <table class="table table-bordered table-sm rmp-journal">
            <thead><tr><th>Account</th><th class="text-right">Debit</th><th class="text-right">Credit</th></tr></thead>
            <tbody id="fgaJournal"></tbody>
            <tfoot><tr><th>Total</th><th class="text-right" id="fga-dr-total">0.00</th><th class="text-right" id="fga-cr-total">0.00</th></tr></tfoot>
          </table>
        </div>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-success btn-sm" id="fgaSubmit"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
        <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
      </div>
    </form>
  </div>
</div>

<!-- ===================== Finished Goods: delete adjustment modal ===================== -->
<div class="modal fade" id="fgaDeleteModal" tabindex="-1" role="dialog" aria-labelledby="fgaDeleteTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="fgaDeleteTitle">Delete Adjustment</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <p>Delete adjustment <b id="faNo"></b> (<b id="faName"></b>)? This cannot be undone.</p>
        <p class="helper-line mt-2">The stock goes back to what it was before this adjustment. Its journal entry is removed.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-danger btn-sm" id="btnConfirmFgaDelete"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete</button>
        <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
      </div>
    </div>
  </div>
</div>

<!-- ===================== Finished Goods: Sale modal (new and edit) ===================== -->
<div class="modal fade" id="modal-fgs" tabindex="-1" role="dialog" aria-labelledby="modalTitle-fgs" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable" role="document">
    <form class="modal-content" id="form-fgs" novalidate autocomplete="off">
      <div class="modal-header">
        <h5 class="modal-title" id="modalTitle-fgs">Add New Sale</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <div class="form-row">
          <div class="form-group col-md-4">
            <label for="fgs-customer">Customer <span class="req">*</span></label>
            <select class="form-control" id="fgs-customer" required><?= dt_rmp_opts($fgsCustomers, 'Select customer') ?></select>
            <div class="invalid-feedback">Customer is required.</div>
          </div>
          <div class="form-group col-md-3">
            <label for="fgs-date">Sale Date <span class="req">*</span></label>
            <input type="date" class="form-control" id="fgs-date" required>
            <div class="invalid-feedback">Sale Date is required.</div>
          </div>
          <div class="form-group col-md-5">
            <label for="fgs-reference">Reference</label>
            <input type="text" class="form-control" id="fgs-reference" maxlength="50">
          </div>
        </div>
        <div class="form-group">
          <label for="fgs-note">Note</label>
          <input type="text" class="form-control" id="fgs-note" maxlength="255">
        </div>

        <h3 class="rmp-section">Sold Items</h3>
        <div class="table-scroll">
          <table class="table table-bordered table-sm rmp-lines">
            <thead>
              <tr>
                <th>Finished Good <span class="req">*</span></th>
                <th class="text-right">Quantity <span class="req">*</span></th>
                <th class="text-right">Unit Price <span class="req">*</span></th>
                <th class="text-right">Total Price</th>
                <th class="text-center"><span class="sr-only">Remove</span></th>
              </tr>
            </thead>
            <tbody id="fgsLines"></tbody>
          </table>
        </div>
        <button type="button" class="btn btn-secondary btn-sm" id="fgsAddLine"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add Item</button>

        <h3 class="rmp-section mt-4">Payment and Accounts</h3>
        <div class="form-row">
          <div class="form-group col-md-3">
            <label for="fgs-total">Total Amount</label>
            <input type="text" class="form-control" id="fgs-total" value="0.00" readonly tabindex="-1">
          </div>
          <div class="form-group col-md-3">
            <label for="fgs-received">Received Amount</label>
            <input type="number" class="form-control" id="fgs-received" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0.00">
            <div class="invalid-feedback">Received Amount cannot be below 0 or above the Total Amount.</div>
          </div>
          <div class="form-group col-md-3">
            <label for="fgs-receivedin">Received In Account <span class="badge rmp-dr">Debit</span></label>
            <select class="form-control" id="fgs-receivedin"><?= dt_rmp_opts($rmpPaidFrom, 'Select account') ?></select>
            <div class="invalid-feedback">Received In Account is required when the received amount is above 0.</div>
          </div>
          <div class="form-group col-md-3">
            <label for="fgs-balance">Balance (Unpaid)</label>
            <input type="text" class="form-control" id="fgs-balance" value="0.00" readonly tabindex="-1">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group col-md-4">
            <label for="fgs-receivable">Receivable Account (for the unpaid part) <span class="badge rmp-dr">Debit</span></label>
            <select class="form-control" id="fgs-receivable"><?= dt_rmp_opts($fgsReceivable, 'Select account') ?></select>
            <div class="invalid-feedback">Receivable Account is required when a balance remains.</div>
          </div>
          <div class="form-group col-md-4">
            <label for="fgs-revenue">Sales Revenue Account <span class="req">*</span> <span class="badge rmp-cr">Credit</span></label>
            <select class="form-control" id="fgs-revenue" required><?= dt_rmp_opts($farmAccounts['revenue'], 'Select account') ?></select>
            <div class="invalid-feedback">Sales Revenue Account is required.</div>
          </div>
          <div class="form-group col-md-4">
            <label for="fgs-cogs">Cost of Goods Sold Account <span class="req">*</span> <span class="badge rmp-dr">Debit</span></label>
            <select class="form-control" id="fgs-cogs" required><?= dt_rmp_opts($farmAccounts['cogs'], 'Select account') ?></select>
            <div class="invalid-feedback">Cost of Goods Sold Account is required.</div>
          </div>
        </div>

        <h3 class="rmp-section">Journal Entry Preview</h3>
        <div class="table-scroll">
          <table class="table table-bordered table-sm rmp-journal">
            <thead><tr><th>Account</th><th class="text-right">Debit</th><th class="text-right">Credit</th></tr></thead>
            <tbody id="fgsJournal"></tbody>
            <tfoot><tr><th>Total</th><th class="text-right" id="fgs-dr-total">0.00</th><th class="text-right" id="fgs-cr-total">0.00</th></tr></tfoot>
          </table>
        </div>
        <p class="helper-line">When saved, the cost of the goods sold (average cost of the stock) is also posted automatically: Debit Cost of Goods Sold, Credit Finished Goods Inventory.</p>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-success btn-sm" id="fgsSubmit"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
        <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
      </div>
    </form>
  </div>
</div>

<template id="fgsLineTpl">
  <tr class="fgs-line">
    <td><select class="form-control rmp-mat fgs-good" aria-label="Finished good"><?= $wbGoodOpts ?></select></td>
    <td><div class="input-group"><input type="number" class="form-control rmp-qty fgs-qty" min="0" max="999999.9999" step="0.0001" inputmode="decimal" aria-label="Quantity"><div class="input-group-append"><span class="input-group-text rmp-unit" aria-label="Unit">unit</span></div></div></td>
    <td><input type="number" class="form-control rmp-cost fgs-price" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0.00" aria-label="Price each"></td>
    <td><input type="text" class="form-control rmp-total fgs-linetotal" value="0.00" readonly tabindex="-1" aria-label="Total price"></td>
    <td class="text-center"><button type="button" class="btn btn-danger act-btn fgs-del" title="Remove item" aria-label="Remove item"><i class="fas fa-times" aria-hidden="true"></i></button></td>
  </tr>
</template>

<!-- ===================== Finished Goods: Sales list modal ===================== -->
<div class="modal fade" id="fgsListModal" tabindex="-1" role="dialog" aria-labelledby="fgsListTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="fgsListTitle">Finished Goods Sales</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <table id="fgsTable" class="table table-hover table-bordered">
          <thead>
            <tr>
              <th class="px60">#</th>
              <th class="px120">Date</th>
              <th>Customer</th>
              <th class="px120">Reference</th>
              <th class="px120">Total</th>
              <th class="px120">Received</th>
              <th class="px140">Balance due</th>
              <th class="px120">Stage</th>
              <th class="px-fgs-act text-center">Action</th>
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

<!-- ===================== Finished Goods: delete sale modal ===================== -->
<div class="modal fade" id="fgsDeleteModal" tabindex="-1" role="dialog" aria-labelledby="fgsDeleteTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="fgsDeleteTitle">Delete Sale</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <p>Delete sale <b id="fsNo"></b> to <b id="fsCustomer"></b>? This cannot be undone.</p>
        <p class="helper-line mt-2">The finished goods go back into stock. Its journal entry is removed.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-danger btn-sm" id="btnConfirmFgsDelete"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete</button>
        <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
      </div>
    </div>
  </div>
</div>

<!-- ===================== Finished Goods: Purchase modal (new and edit) ===================== -->
<div class="modal fade" id="modal-fgp" tabindex="-1" role="dialog" aria-labelledby="modalTitle-fgp" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable" role="document">
    <form class="modal-content" id="form-fgp" novalidate autocomplete="off">
      <div class="modal-header">
        <h5 class="modal-title" id="modalTitle-fgp">Purchase Finished Goods</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <div class="form-row">
          <div class="form-group col-md-4">
            <label for="fgp-supplier">Supplier <span class="req">*</span></label>
            <select class="form-control" id="fgp-supplier" required><?= dt_rmp_opts($rmpSuppliers, 'Select supplier') ?></select>
            <div class="invalid-feedback">Supplier is required.</div>
          </div>
          <div class="form-group col-md-3">
            <label for="fgp-date">Purchase Date <span class="req">*</span></label>
            <input type="date" class="form-control" id="fgp-date" required>
            <div class="invalid-feedback">Purchase Date is required.</div>
          </div>
          <div class="form-group col-md-5">
            <label for="fgp-reference">Reference (supplier invoice no.)</label>
            <input type="text" class="form-control" id="fgp-reference" maxlength="50">
          </div>
        </div>
        <div class="form-group">
          <label for="fgp-note">Note</label>
          <input type="text" class="form-control" id="fgp-note" maxlength="255">
        </div>

        <h3 class="rmp-section">Purchased Items</h3>
        <div class="table-scroll">
          <table class="table table-bordered table-sm rmp-lines">
            <thead>
              <tr>
                <th>Finished Good <span class="req">*</span></th>
                <th class="text-right">Quantity <span class="req">*</span></th>
                <th class="text-right">Unit Cost <span class="req">*</span></th>
                <th class="text-right">Total Cost</th>
                <th>Finished Goods Inventory Account <span class="req">*</span> <span class="badge rmp-dr">Debit</span></th>
                <th class="text-center"><span class="sr-only">Remove</span></th>
              </tr>
            </thead>
            <tbody id="fgpLines"></tbody>
          </table>
        </div>
        <button type="button" class="btn btn-secondary btn-sm" id="fgpAddLine"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add Item</button>

        <h3 class="rmp-section mt-4">Payment</h3>
        <div class="form-row">
          <div class="form-group col-md-3">
            <label for="fgp-total">Total Amount</label>
            <input type="text" class="form-control" id="fgp-total" value="0.00" readonly tabindex="-1">
          </div>
          <div class="form-group col-md-3">
            <label for="fgp-paid">Paid Amount</label>
            <input type="number" class="form-control" id="fgp-paid" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0.00">
            <div class="invalid-feedback">Paid Amount cannot be below 0 or above the Total Amount.</div>
          </div>
          <div class="form-group col-md-3">
            <label for="fgp-paidfrom">Paid From Account <span class="badge rmp-cr">Credit</span></label>
            <select class="form-control" id="fgp-paidfrom"><?= dt_rmp_opts($rmpPaidFrom, 'Select account') ?></select>
            <div class="invalid-feedback">Paid From Account is required when the paid amount is above 0.</div>
          </div>
          <div class="form-group col-md-3">
            <label for="fgp-balance">Balance (Unpaid)</label>
            <input type="text" class="form-control" id="fgp-balance" value="0.00" readonly tabindex="-1">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group col-md-6">
            <label for="fgp-payable">Payable Account (for the unpaid part) <span class="badge rmp-cr">Credit</span></label>
            <select class="form-control" id="fgp-payable"><?= dt_rmp_opts($rmpPayable, 'Select account') ?></select>
            <div class="invalid-feedback">Payable Account is required when a balance remains.</div>
          </div>
        </div>

        <h3 class="rmp-section">Journal Entry Preview</h3>
        <div class="table-scroll">
          <table class="table table-bordered table-sm rmp-journal">
            <thead><tr><th>Account</th><th class="text-right">Debit</th><th class="text-right">Credit</th></tr></thead>
            <tbody id="fgpJournal"></tbody>
            <tfoot><tr><th>Total</th><th class="text-right" id="fgp-dr-total">0.00</th><th class="text-right" id="fgp-cr-total">0.00</th></tr></tfoot>
          </table>
        </div>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-success btn-sm" id="fgpSubmit"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
        <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
      </div>
    </form>
  </div>
</div>

<template id="fgpLineTpl">
  <tr class="fgp-line">
    <td><select class="form-control rmp-mat fgp-good" aria-label="Finished good"><?= $wbGoodOpts ?></select></td>
    <td><div class="input-group"><input type="number" class="form-control rmp-qty fgp-qty" min="0" max="999999.9999" step="0.0001" inputmode="decimal" aria-label="Quantity"><div class="input-group-append"><span class="input-group-text rmp-unit" aria-label="Unit">unit</span></div></div></td>
    <td><input type="number" class="form-control rmp-cost fgp-cost" min="0" max="9999999.99" step="0.01" inputmode="decimal" value="0.00" aria-label="Cost each"></td>
    <td><input type="text" class="form-control rmp-total fgp-total" value="0.00" readonly tabindex="-1" aria-label="Total cost"></td>
    <td><select class="form-control rmp-acc fgp-acc" aria-label="Finished goods inventory account"><?= dt_rmp_opts($farmAccounts['fg'], 'Select account') ?></select></td>
    <td class="text-center"><button type="button" class="btn btn-danger act-btn fgp-del" title="Remove item" aria-label="Remove item"><i class="fas fa-times" aria-hidden="true"></i></button></td>
  </tr>
</template>

<!-- ===================== Finished Goods: Purchases list modal ===================== -->
<div class="modal fade" id="fgpListModal" tabindex="-1" role="dialog" aria-labelledby="fgpListTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="fgpListTitle">Finished Goods Purchases</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <table id="fgpTable" class="table table-hover table-bordered">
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
              <th class="px-fgp-act text-center">Action</th>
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

<!-- ===================== Finished Goods: delete purchase modal ===================== -->
<div class="modal fade" id="fgpDeleteModal" tabindex="-1" role="dialog" aria-labelledby="fgpDeleteTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="fgpDeleteTitle">Delete Purchase</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <p>Delete purchase <b id="fdNo"></b> from <b id="fdSupplier"></b>? This cannot be undone.</p>
        <p class="helper-line mt-2">The finished goods it added come out of stock. Its journal entry is removed.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-danger btn-sm" id="btnConfirmFgpDelete"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete</button>
        <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
      </div>
    </div>
  </div>
</div>

<!-- ===================== Move Items: history list ===================== -->
<div class="modal fade" id="mvListModal" tabindex="-1" role="dialog" aria-labelledby="mvListTitle" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="mvListTitle">Move History</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <div class="table-responsive">
          <table id="mvTable" class="table table-hover table-bordered table-sm w-100">
            <thead><tr><th>#</th><th>Date</th><th>Direction</th><th>Farm Item</th><th>Product</th><th class="text-right">Quantity</th><th class="text-right">Unit Cost</th><th class="text-right">Total</th><th class="text-center">Action</th></tr></thead>
            <tbody></tbody>
          </table>
        </div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Close</button></div>
    </div>
  </div>
</div>

<!-- ===================== Move Items modal: farm item <-> Product ===================== -->
<div class="modal fade" id="modal-mv" tabindex="-1" role="dialog" aria-labelledby="modalTitle-mv" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable" role="document">
    <form class="modal-content" id="form-mv" novalidate autocomplete="off">
      <div class="modal-header">
        <h5 class="modal-title" id="modalTitle-mv">Move Items</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <div class="form-row">
          <div class="form-group col-md-6">
            <label for="mv-direction">Direction <span class="req">*</span></label>
            <select class="form-control" id="mv-direction" required>
              <option value="ToProduct">Farm Item to Product</option>
              <option value="FromProduct">Product Item to Farm</option>
            </select>
            <div class="invalid-feedback">Direction is required.</div>
          </div>
          <div class="form-group col-md-3">
            <label for="mv-kind">Farm Item Type <span class="req">*</span></label>
            <select class="form-control" id="mv-kind" required>
              <option value="RawMaterial">Raw Material</option>
              <option value="FinishedGood">Finished Good</option>
            </select>
            <div class="invalid-feedback">Item type is required.</div>
          </div>
          <div class="form-group col-md-3">
            <label for="mv-date">Date <span class="req">*</span></label>
            <input type="date" class="form-control" id="mv-date" required>
            <div class="invalid-feedback">A valid date is required.</div>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group col-md-6">
            <label for="mv-item"><span id="mv-item-label">Farm Item</span> <span class="req">*</span></label>
            <select class="form-control" id="mv-item" required></select>
            <div class="invalid-feedback">Farm item is required.</div>
          </div>
          <div class="form-group col-md-6">
            <label for="mv-product">Product Item Type <span class="req">*</span></label>
            <select class="form-control" id="mv-product" required></select>
            <div class="invalid-feedback">Product is required.</div>
          </div>
        </div>
        <div id="mvLinesBox">
          <div class="table-responsive">
            <table class="table table-bordered table-sm mb-2">
              <thead><tr><th style="min-width:170px">Farm Item <span class="req">*</span></th><th style="min-width:170px">Product <span class="req">*</span></th><th style="min-width:130px">Quantity <span class="req">*</span></th><th class="text-right">Unit Cost</th><th class="text-right">Total Cost</th><th></th></tr></thead>
              <tbody id="mvLines"></tbody>
            </table>
          </div>
          <div class="d-flex justify-content-between align-items-center mb-2">
            <button type="button" class="btn btn-secondary btn-sm" id="mvAddLine"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add Line</button>
            <strong>Grand Total: <span id="mvGrand">$0.00</span></strong>
          </div>
          <div class="text-danger small mb-2" id="mvLineError" aria-live="polite"></div>
        </div>
        <div class="rmp-balbox mb-3" id="mvInfo" aria-live="polite" hidden></div>
        <div class="form-row">
          <div class="form-group col-md-4">
            <label for="mv-quantity">Quantity <span class="req">*</span></label>
            <div class="input-group">
              <input type="number" class="form-control" id="mv-quantity" min="1" max="9999999" step="1" inputmode="numeric">
              <div class="input-group-append"><span class="input-group-text rmp-unit" id="mv-unit">unit</span></div>
            </div>
            <div class="invalid-feedback">Quantity must be a whole number above 0.</div>
          </div>
          <div class="form-group col-md-4">
            <label for="mv-cost">Unit Cost</label>
            <input type="text" class="form-control" id="mv-cost" value="0.00" readonly tabindex="-1">
          </div>
          <div class="form-group col-md-4">
            <label for="mv-total">Total Cost</label>
            <input type="text" class="form-control" id="mv-total" value="0.00" readonly tabindex="-1">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group col-md-6">
            <label for="mv-farmacc">Farm Inventory Account <span class="req">*</span> <span class="badge" id="mv-farm-badge"></span></label>
            <select class="form-control" id="mv-farmacc" required></select>
            <div class="invalid-feedback">Farm inventory account is required.</div>
          </div>
          <div class="form-group col-md-6">
            <label for="mv-prodacc">Product Inventory Account <span class="req">*</span> <span class="badge" id="mv-prod-badge"></span></label>
            <select class="form-control" id="mv-prodacc" required></select>
            <div class="invalid-feedback">Product inventory account is required.</div>
          </div>
        </div>
        <div class="form-group">
          <label for="mv-note">Note</label>
          <input type="text" class="form-control" id="mv-note" maxlength="200">
          <div class="invalid-feedback">Note is too long.</div>
        </div>
        <p class="helper-line" id="mvHelp"></p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary btn-sm mr-auto" id="mvHistory"><i class="fas fa-list mr-1" aria-hidden="true"></i> History</button>
        <button type="submit" class="btn btn-success btn-sm" id="mvSubmit"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
        <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
      </div>
    </form>
  </div>
</div>

<style nonce="<?= $n ?>">
#fgeTable { width: 100% !important; font-size: 14px; }
#fgeTable thead th { background: var(--surface); color: var(--heading); border-bottom: 1px solid var(--line); white-space: normal; font-weight: 600; }
#fgeTable td { vertical-align: middle; padding: .5rem .4rem; }
#fgeTable td:last-child { white-space: nowrap; font-size: 0; text-align: center; }
#fgeTable td:last-child .act-btn { font-size: 13px; width: 28px; height: 28px; padding: 0; margin: 0 1px; display: inline-flex; align-items: center; justify-content: center; vertical-align: middle; }
#fgeTable th.px-fge-act { width: 80px !important; }
#fge-balance { background: var(--surface); font-weight: 600; text-align: right; }
#fge-amount, #fge-paid { text-align: right; }
</style>

<!-- ===================== Finished Goods: Expenses list modal ===================== -->
<div class="modal fade" id="fgeListModal" tabindex="-1" role="dialog" aria-labelledby="fgeListTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="fgeListTitle">Finished Goods Expenses</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <button type="button" class="btn btn-primary btn-sm" id="fgeNew"><i class="fas fa-plus mr-1" aria-hidden="true"></i> New Expense</button>
          <span class="design-note ml-2">Journal: Debit the expense account, Credit cash or bank (paid part) and/or the payable account (unpaid part).</span>
        </div>
        <table id="fgeTable" class="table table-hover table-bordered">
          <thead>
            <tr>
              <th class="px60">#</th>
              <th class="px120">Date</th>
              <th>Payee</th>
              <th>Description</th>
              <th>Expense Account</th>
              <th class="px120">Amount</th>
              <th class="px120">Paid</th>
              <th class="px120">Balance due</th>
              <th class="px120">Stage</th>
              <th class="px-fge-act text-center">Action</th>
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

<!-- ===================== Finished Goods: Expense modal (new and edit) ===================== -->
<div class="modal fade" id="modal-fge" tabindex="-1" role="dialog" aria-labelledby="modalTitle-fge" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable" role="document">
    <form class="modal-content" id="form-fge" novalidate autocomplete="off">
      <div class="modal-header">
        <h5 class="modal-title" id="modalTitle-fge">New Finished Goods Expense</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <div class="form-row">
          <div class="form-group col-md-4">
            <label for="fge-date">Date <span class="req">*</span></label>
            <input type="date" class="form-control" id="fge-date" required>
            <div class="invalid-feedback">A valid date is required.</div>
          </div>
          <div class="form-group col-md-8">
            <label for="fge-payee">Payee <span class="req">*</span></label>
            <input type="text" class="form-control" id="fge-payee" maxlength="150" required>
            <div class="invalid-feedback">Payee is required.</div>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group col-md-6">
            <label for="fge-description">Description <span class="req">*</span></label>
            <input type="text" class="form-control" id="fge-description" maxlength="255" placeholder="e.g. Transport, Packaging, Labour" required>
            <div class="invalid-feedback">Description is required.</div>
          </div>
          <div class="form-group col-md-6">
            <label for="fge-expense">Expense Account <span class="req">*</span> <span class="badge rmp-dr">Debit</span></label>
            <select class="form-control" id="fge-expense" required><?= dt_rmp_opts($farmAccounts['loss'], 'Select expense account') ?></select>
            <div class="invalid-feedback">Expense Account is required.</div>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group col-md-3">
            <label for="fge-amount">Amount <span class="req">*</span></label>
            <input type="number" class="form-control" id="fge-amount" min="0" max="999999999.99" step="0.01" inputmode="decimal">
            <div class="invalid-feedback">Amount must be above 0.</div>
          </div>
          <div class="form-group col-md-3">
            <label for="fge-paid">Paid Amount</label>
            <input type="number" class="form-control" id="fge-paid" min="0" max="999999999.99" step="0.01" inputmode="decimal" value="0.00">
            <div class="invalid-feedback">Paid Amount cannot be below 0 or above the Amount.</div>
          </div>
          <div class="form-group col-md-3">
            <label for="fge-paidfrom">Paid From Account <span class="badge rmp-cr">Credit</span></label>
            <select class="form-control" id="fge-paidfrom"><?= dt_rmp_opts($rmpPaidFrom, 'Select account') ?></select>
            <div class="invalid-feedback">Paid From Account is required when the paid amount is above 0.</div>
          </div>
          <div class="form-group col-md-3">
            <label for="fge-balance">Balance (Unpaid)</label>
            <input type="text" class="form-control" id="fge-balance" value="0.00" readonly tabindex="-1">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group col-md-6">
            <label for="fge-payable">Payable Account (for the unpaid part) <span class="badge rmp-cr">Credit</span></label>
            <select class="form-control" id="fge-payable"><?= dt_rmp_opts($rmpPayable, 'Select account') ?></select>
            <div class="invalid-feedback">Payable Account is required when a balance remains.</div>
          </div>
          <div class="form-group col-md-6">
            <label for="fge-note">Note</label>
            <input type="text" class="form-control" id="fge-note" maxlength="255">
          </div>
        </div>

        <h3 class="rmp-section">Journal Entry Preview</h3>
        <div class="table-scroll">
          <table class="table table-bordered table-sm rmp-journal">
            <thead><tr><th>Account</th><th class="text-right">Debit</th><th class="text-right">Credit</th></tr></thead>
            <tbody id="fgeJournal"></tbody>
            <tfoot><tr><th>Total</th><th class="text-right" id="fge-dr-total">0.00</th><th class="text-right" id="fge-cr-total">0.00</th></tr></tfoot>
          </table>
        </div>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-success btn-sm" id="fgeSubmit"><i class="fas fa-check mr-1" aria-hidden="true"></i> Submit</button>
        <button type="button" class="btn btn-danger btn-sm" data-dismiss="modal">Cancel</button>
      </div>
    </form>
  </div>
</div>

<!-- ===================== Finished Goods: delete expense modal ===================== -->
<div class="modal fade" id="fgeDeleteModal" tabindex="-1" role="dialog" aria-labelledby="fgeDeleteTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="fgeDeleteTitle">Delete Expense</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <p>Delete expense <b id="feNo"></b> (<b id="fePayee"></b>)? This cannot be undone.</p>
        <p class="helper-line mt-2">Its journal entry is removed.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-danger btn-sm" id="btnConfirmFgeDelete"><i class="fas fa-trash mr-1" aria-hidden="true"></i> Delete</button>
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
<script nonce="<?= $n ?>" src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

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

<!-- ===================== Page JavaScript: Raw Materials and Work in Process (saved) ===================== -->
<script nonce="<?= $n ?>">
    var TABS = <?= json_encode(array_map(static fn (array $t): array => [
        'title' => $t['title'], 'add' => $t['add'], 'noun' => $t['noun'],
        'keys'  => array_map(static fn (array $f): string => $f[0], $t['fields']),
    ], $farmTabs), $jsonFlags) ?>;
    var CSRF = <?= json_encode($farmCsrf, $jsonFlags) ?>;
    var CFG  = <?= json_encode($cfg, $jsonFlags) ?>;
    var ADJ  = <?= json_encode($adjCfg, $jsonFlags) ?>;
    var PAYCFG = <?= json_encode($payCfg, $jsonFlags) ?>;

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
        var dp = 2, mm = (typeof v === 'string') ? /\.(\d+)$/.exec(v.trim()) : null;
if (mm && mm[1].length > 2) { dp = Math.min(6, Math.max(4, mm[1].replace(/0+$/, '').length)); }   // unit costs: 4 to 6 decimals
return '$' + n.toLocaleString('en-US', { minimumFractionDigits: dp, maximumFractionDigits: dp });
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
        order: [[1, p === 'wp' ? 'desc' : 'asc']],   // Work in Process: newest batch first (Batch No column)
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

    /* ---------- Remember the active tab (stays on it after refresh, save or delete) ---------- */
    $('#farmTabs a[data-toggle="tab"]').on('shown.bs.tab', function (e) {
      try { sessionStorage.setItem('farm_tab', String($(e.target).attr('id')).replace('tab-', '')); } catch (err) {}
    });
    (function () {
      var saved = null;
      try { saved = sessionStorage.getItem('farm_tab'); } catch (err) {}
      if (saved && saved !== 'rm' && $('#tab-' + saved).length) { $('#tab-' + saved).tab('show'); }
    })();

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
      if (p === 'wp' && !vals) { $('#wp-startdate').val(rmpToday()); }   // new batch: start date defaults to today
      $('#modalTitle-' + p).text(vals ? 'Edit ' + TABS[p].noun : TABS[p].add);
      $('#modal-' + p).modal('show');
    }
    function rowId($tr) { return parseInt($tr.attr('data-id'), 10) || 0; }
    function tabOf(el) { return $(el).closest('table').attr('data-p'); }

    /* Raw Materials and Work in Process open their modals; Finished Goods stays closed until its section */
    $('.btn-add[data-p="rm"], .btn-add[data-p="wp"], .btn-add[data-p="fg"]').on('click', function () { openModal($(this).attr('data-p'), null, 0); });
    $('#tbl-rm tbody, #tbl-wp tbody, #tbl-fg tbody').on('click', '.btn-edit', function () {
      var $tr = $(this).closest('tr');
      openModal(tabOf(this), JSON.parse($tr.attr('data-vals')), rowId($tr));
    });
    $('.modal').on('shown.bs.modal', function () { $(this).find('.form-control').first().trigger('focus'); });
    $('.farm-form .form-control').on('input change', function () { $(this).removeClass('is-invalid'); });

    // Show a server message under the field it belongs to
    function markServerError($bad, message) {
      var $fb = $bad.next('.invalid-feedback');
      if ($fb.data('msg') === undefined) { $fb.data('msg', $fb.text()); }
      $fb.text(message);
      $bad.addClass('is-invalid').trigger('focus');
    }

    // Submit: client check of required fields, then Raw Materials and Work in Process are saved on the server
    $('.farm-form').on('submit', function (e) {
      e.preventDefault();
      var p = $(this).attr('data-p'), ok = true;
      clearInvalid(p);
      $(this).find('.form-control[required]').each(function () {
        if ($.trim($(this).val()) === '') { $(this).addClass('is-invalid'); if (ok) { $(this).trigger('focus'); } ok = false; }
      });
      if (!ok) { return; }

      if (p !== 'rm' && p !== 'wp') {
        if (p === 'fg') { fgSave(this); return; }
        toastr.info('Design only: nothing was saved.');
        $('#modal-' + p).modal('hide');
        return;
      }

      var $btn = $(this).find('[type="submit"]');
      $btn.prop('disabled', true);

      if (p === 'wp') {
        farmPost({
          action: 'wipsave', id: $('#wp-id').val(), name: $.trim($('#wp-batchname').val()), startdate: $('#wp-startdate').val(),
          expectedoutput: $.trim($('#wp-expectedoutput').val()), note: $.trim($('#wp-note').val()),
          enddate: $('#wp-enddate').val(), unit: $.trim($('#wp-unit').val())
        }).done(function (res) {
          if (!res.success) {
            var $field = res.field ? $('#wp-' + res.field) : $();
            if ($field.length) { markServerError($field, res.message); }
            toastr.error(res.message);
            return;
          }
          toastr.success(res.message);
          $('#modal-wp').modal('hide');
          farmReload();
        }).always(function () { $btn.prop('disabled', false); });
        return;
      }

      var $name = $('#rm-rawmaterialname');
      farmPost({ action: 'materialsave', id: $('#rm-id').val(), name: $.trim($name.val()), unit: $.trim($('#rm-unit').val()) }).done(function (res) {
        if (!res.success) {
          markServerError(res.field === 'unit' ? $('#rm-unit') : $name, res.message);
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

    /* ---------- Delete modal (Raw Materials and Work in Process) ---------- */
    $('#tbl-rm tbody, #tbl-wp tbody, #tbl-fg tbody').on('click', '.btn-del', function () {
      var p = tabOf(this), $tr = $(this).closest('tr'), vals = JSON.parse($tr.attr('data-vals'));
      $('#del-' + p).data('id', rowId($tr));
      $('#delName-' + p).text(vals[TABS[p].keys[0]]);
      $('#del-' + p).modal('show');
    });
    $('.btn-confirm-del').on('click', function () {
      var p = $(this).attr('data-p'), $btn = $(this);
      if (p !== 'rm' && p !== 'wp') {
        if (p === 'fg') { fgDelete($btn); return; }
        toastr.info('Design only: nothing was deleted.');
        $('#del-' + p).modal('hide');
        return;
      }
      $btn.prop('disabled', true);
      farmPost({ action: p === 'wp' ? 'wipdelete' : 'materialdelete', id: $('#del-' + p).data('id') }).done(function (res) {
        $('#del-' + p).modal('hide');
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
    function pvTitleText() { return (PV.data.purchase.kind === 'fgquote' ? 'Quotation #' : PV.data.purchase.kind === 'fgsale' ? 'Invoice #' : 'Purchase #') + PV.id + ' - ' + CFG.farm; }
    function pvHeaderText() {
      var p = PV.data.purchase;
      if (p.kind === 'fgquote') { return 'Quotation #' + p.id + ' | Customer: ' + p.suppliername + ' | Date: ' + p.purchasedate + (p.validuntil ? ' | Valid Until: ' + p.validuntil : ''); }
      return (p.kind === 'fgsale' ? 'Invoice #' : 'Purchase #') + p.id + (p.kind === 'fgsale' ? ' | Customer: ' : ' | Supplier: ') + p.suppliername + ' | Date: ' + p.purchasedate + (p.reference ? ' | Reference: ' + p.reference : '');
    }
    function pvTotalsText() {
      var p = PV.data.purchase;
      if (p.kind === 'fgquote') { return 'Total ' + fmMoney(p.total); }
      return 'Total ' + fmMoney(p.total) + (p.kind === 'fgsale' ? ' | Received ' : ' | Paid ') + fmMoney(p.paid) + ' | Balance due ' + fmMoney(p.balance) + ' (' + p.status + ')';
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
            filename: function () { return (PV.data.purchase.kind === 'fgquote' ? 'Quotation-' : PV.data.purchase.kind === 'fgsale' ? 'Invoice-' : 'Purchase-') + PV.id; },
            customize: function (csv) { return q(pvTitleText()) + '\n' + q(pvHeaderText()) + '\n' + csv + '\n' + q(pvTotalsText()); } },
          { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', exportOptions: exp,
            filename: function () { return (PV.data.purchase.kind === 'fgquote' ? 'Quotation-' : PV.data.purchase.kind === 'fgsale' ? 'Invoice-' : 'Purchase-') + PV.id; }, title: pvTitleText, messageTop: pvHeaderText, messageBottom: pvTotalsText },
          { extend: 'pdfHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF', exportOptions: exp,
            customize: function (doc) { pdfWatermark(doc); },
            filename: function () { return (PV.data.purchase.kind === 'fgquote' ? 'Quotation-' : PV.data.purchase.kind === 'fgsale' ? 'Invoice-' : 'Purchase-') + PV.id; }, title: pvTitleText, messageTop: pvHeaderText, messageBottom: pvTotalsText },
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
      $('#pvLinesTable thead th').eq(1).text(p.kind ? 'Finished Good' : 'Raw Material');
      pvDT.column(4).visible(!p.kind);
      var sale = p.kind === 'fgsale';
      $('#purchaseViewTitle').text((sale ? 'Sale Invoice #' : 'Purchase #') + p.id);
      $('#purchaseViewModal .inv-title h2')[0].firstChild.nodeValue = sale ? 'INVOICE #' : 'PURCHASE #';
      $('#pvSupplier').prevAll('.lbl').text(sale ? 'Customer' : 'Supplier');
      $('#pvAccount').prevAll('.lbl').text(sale ? 'Received into account' : 'Paid from account');
      $('#pvPayable').prevAll('.lbl').text(sale ? 'Receivable account' : 'Payable account');
      $('#pvPaid').prev().text(sale ? 'Received' : 'Paid');
      $(pvDT.column(3).header()).text(sale ? 'Unit Price' : 'Unit Cost');
      $(pvDT.column(5).header()).text(sale ? 'Total Price' : 'Total Cost');
      var quote = p.kind === 'fgquote';
      $('#pvPaid, #pvBalance').closest('.inv-row').prop('hidden', quote);
      $('#pvPayable').parent().prop('hidden', quote);
      if (quote) {
        $('#purchaseViewTitle').text('Quotation #' + p.id);
        $('#purchaseViewModal .inv-title h2')[0].firstChild.nodeValue = 'QUOTATION #';
        $('#pvSupplier').prevAll('.lbl').text('Customer');
        $('#pvAccount').text(p.validuntil || '-').prevAll('.lbl').text('Valid Until');
        $(pvDT.column(3).header()).text('Unit Price');
        $(pvDT.column(5).header()).text('Total Price');
      }   // finished goods have no expire date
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
    $('#btnPvEdit').on('click', function () {
      if (PV.data && PV.data.purchase.kind === 'fgquote') { window.fgqView.edit(PV.id); return; }
      if (PV.data && PV.data.purchase.kind === 'fgsale') { window.fgsView.edit(PV.id); return; }
      if (PV.data && PV.data.purchase.kind === 'fg') { window.fgpView.edit(PV.id); return; }
      openPurchaseEdit(PV.id, '#purchaseViewModal');
    });
    $('#btnPvDelete').on('click', function () {
      if (PV.data && PV.data.purchase.kind === 'fgquote') { window.fgqView.del(PV.id, PV.data.purchase.suppliername); return; }
      if (PV.data && PV.data.purchase.kind === 'fgsale') { window.fgsView.del(PV.id, PV.data.purchase.suppliername); return; }
      if (PV.data && PV.data.purchase.kind === 'fg') { window.fgpView.del(PV.id, PV.data.purchase.suppliername); return; }
      askPurchaseDelete(PV.id, PV.data ? PV.data.purchase.suppliername : '', '#purchaseViewModal');
    });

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
<!-- ===================== Work in Process batch screen: materials, running costs, transfers, close ===================== -->
<script nonce="<?= $n ?>">
(function () {
    'use strict';
    var WB = { id: 0, data: null, dirty: false, stock: null }, seq = 0;

    function num(v) { return parseFloat(String(v == null ? '' : v).replace(/,/g, '')) || 0; }
    function r2(v) { return Math.round((v + 1e-9) * 100) / 100; }
    function cell(text, cls) { return $('<td>').addClass(cls || '').text(text); }
    function trashBtn(cls, id, label) {
        return $('<button type="button" class="btn btn-danger act-btn">').addClass(cls).attr({ 'data-id': id, title: label, 'aria-label': label })
            .append('<i class="fas fa-trash" aria-hidden="true"></i>');
    }
    function emptyRow($tb, cols, msg) {
        $tb.append($('<tr>').append($('<td class="text-center text-muted">').attr('colspan', cols).text(msg)));
    }

    /* ---------- Load and draw the batch ---------- */
    function render(d) {
        var b = d.batch, t = d.totals, open = b.status === 'Open';
        WB.data = d;
        $('#wbTitle').text(b.no + ' - ' + b.name);
        $('#wbStatus').text(b.status).removeClass('st-active st-inactive').addClass(open ? 'st-active' : 'st-inactive');
        $('#wbInfo').text('Start date: ' + b.startdate + (b.enddate ? ' | End date: ' + b.enddate : '') + (b.expected ? ' | Expected output: ' + b.expected + (b.unit ? ' ' + b.unit : '') : '') + (open ? '' : ' | Closed on ' + b.closeddate));
        $('#wbSumMat').text(fmMoney(t.materials));
        $('#wbSumCost').text(fmMoney(t.costs));
        $('#wbSumTotal').text(fmMoney((Math.round(num(t.transferred) * 100) + Math.round(num(t.remaining) * 100)) / 100));
        $('#wbSumTrf').text(fmMoney(t.transferred));
        $('#wbSumRem').text(fmMoney(t.remaining));
        $('#wbSumQty').text(t.qty + ' / ' + (b.expected || '-') + (b.unit ? ' ' + b.unit : ''));
        $('#modal-wb .wb-open-only').prop('hidden', !open);
        $('#wbReopen').prop('hidden', open);
        $('#wm-date, #wc-date, #wa-date, #wt-date').attr('min', b.startdate);

        var $m = $('#wbMatBody').empty();
        if (!d.materials.length) { emptyRow($m, 7, 'No raw materials used yet'); }
        $.each(d.materials, function (i, r) {
            $m.append($('<tr>').append(cell(i + 1), cell(r.date, 'text-nowrap'), cell(r.name), cell(r.quantity + ' ' + r.unit, 'text-right'),
                cell(fmMoney(r.costeach), 'text-right'), cell(fmMoney(r.totalcost), 'text-right'),
                $('<td class="text-center">').append(open ? trashBtn('wb-del-mat', r.id, 'Remove material line') : '')));
        });

        var costRows = $.grep(d.costs, function (r) { return !r.type; }), actRows = $.grep(d.costs, function (r) { return !!r.type; });
        WB.acts = {};
        var actBal = 0;
        $.each(actRows, function (i, r) { actBal += Math.round(num(r.amount) * 100); });
        var wbQty = num(t.qty), wbExp = num(b.expected);
        var wbOut = (wbQty > 0 && wbExp > 0) ? Math.min(1, wbQty / wbExp) : 0;
        var wbPart = num(t.transferred) > 0 ? (num(t.remaining) <= 0 ? 0 : 1 - wbOut) : 1;
        $('#wbSumAct').text(fmMoney(actBal / 100));
        $('#wbSumMat').text(fmMoney(t.materials));
        $('#wbSumCost').text(fmMoney(t.costs));
        // Each box = what is left after the transfers (cost spread by stored value, rounding goes to activities)
        var tcT = Math.round(num(t.total) * 100), trC = Math.round(num(t.transferred) * 100);
        var mC = Math.round(num(t.materials) * 100), cC = Math.round(num(t.costs) * 100);
        var tC = Math.min(cC, trC), tM = Math.min(mC, trC - tC), tA = trC - tC - tM;   // order: running costs, then materials, then activities
        $('#wbSumAct').text(fmMoney(t.leftact));
        $('#wbSumMat').text(fmMoney(t.leftmat));
        $('#wbSumCost').text(fmMoney(t.leftcost));
        var $a = $('#wbActBody').empty();
        if (!actRows.length) { emptyRow($a, 9, 'No farm activities yet'); }
        $.each(actRows, function (i, r) {
            WB.acts[r.id] = r;
            $a.append($('<tr>').append(cell(i + 1), cell(r.date, 'text-nowrap'), cell(r.type), cell(r.payee), cell(r.description), cell(fmMoney(r.amount), 'text-right'),
                cell(fmMoney(r.paid), 'text-right'), cell(fmMoney(r.balance), 'text-right'),
                $('<td class="text-center text-nowrap">').append(open ? [
                    $('<button type="button" class="btn btn-primary act-btn wb-edit-act mr-1">').attr({ 'data-id': r.id, title: 'Edit activity', 'aria-label': 'Edit activity' }).append('<i class="fas fa-edit" aria-hidden="true"></i>'),
                    trashBtn('wb-del-act', r.id, 'Remove activity')
                ] : '')));
        });
        var $c = $('#wbCostBody').empty();
        if (!costRows.length) { emptyRow($c, 8, 'No running costs yet'); }
        $.each(costRows, function (i, r) {
            $c.append($('<tr>').append(cell(i + 1), cell(r.date, 'text-nowrap'), cell(r.payee), cell(r.description), cell(fmMoney(r.amount), 'text-right'),
                cell(fmMoney(r.paid), 'text-right'), cell(fmMoney(r.balance), 'text-right'),
                $('<td class="text-center">').append(open ? trashBtn('wb-del-cost', r.id, 'Remove cost line') : '')));
        });

        var $t = $('#wbTrfBody').empty();
        if (!d.transfers.length) { emptyRow($t, 8, 'No transfers yet'); }
        $.each(d.transfers, function (i, r) {
            $t.append($('<tr>').append(cell(i + 1), cell(r.date, 'text-nowrap'), cell(r.name), cell(r.quantity + ' ' + r.unit, 'text-right'),
                cell(fmMoney(r.costeach), 'text-right'), cell(fmMoney(r.totalcost), 'text-right'),
                $('<td>').append($('<span class="badge">').addClass(r.final ? 'st-active' : 'st-soon').text(r.final ? 'Final' : 'Partial')),
                $('<td class="text-center">').append(open ? trashBtn('wb-del-trf', r.id, 'Delete transfer') : '')));
        });
        var lastTrf = Math.max.apply(null, [0].concat($.map(d.transfers, function (r) { return r.id; })));
        $.each([['#wbMatBody', 'mat'], ['#wbCostBody', 'cost'], ['#wbTrfBody', 'trf']], function (i, x) {
            $(x[0]).find('.wb-del-' + x[1]).each(function () {
                var id = Number($(this).attr('data-id'));
                if (x[1] === 'trf' && id !== lastTrf) { return; }
                $(this).before($('<button type="button" class="btn btn-primary act-btn wb-edit mr-1" title="Edit" aria-label="Edit">')
                    .attr({ 'data-id': id, 'data-kind': x[1] }).append('<i class="fas fa-edit" aria-hidden="true"></i>'));
            });
        });
        wtEstimate();
    }

    function load() {
        return farmPost({ action: 'wipdetail', id: WB.id }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            render(res.data);
        });
    }

    $('#tbl-wp tbody').on('click', '.btn-manage', function () {
        WB.id = rowId($(this).closest('tr'));
        WB.dirty = false;
        resetPanels();
        load().done(function (res) { if (res && res.success) { $('#modal-wb').modal('show'); } });
    });
    // Costs and stock changed: the page table behind the modal is refreshed when the modal closes
    $('#modal-wb').on('hidden.bs.modal', function () { if (WB.dirty) { farmReload(); } });

    /* ---------- Panels ---------- */
    function resetPanels() {
        $('#wbMatPanel, #wbCostPanel, #wbActPanel, #wbTrfPanel, #wtNewPanel').prop('hidden', true);
        $('#modal-wb .is-invalid').removeClass('is-invalid');
        WB.edit = 0;
        WB.old = null;
    }
    function openPanel(sel, init) {
        resetPanels();
        init();
        $(sel).prop('hidden', false).find('input:not([readonly]):not([type="checkbox"]), select').first().trigger('focus');
    }
    $('#modal-wb').on('click', '.wb-cancel', function () { resetPanels(); });
    $('#modal-wb').on('input change', '.form-control', function () { $(this).removeClass('is-invalid'); });
    // Enter inside a panel saves that panel, never anything else
    $('#modal-wb').on('keydown', '.wb-panel input', function (e) {
        if (e.key !== 'Enter') { return; }
        e.preventDefault();
        $(this).closest('.wb-panel').find('.wb-save').first().trigger('click');
    });

    function save($btn, data, panel) {
        if (WB.edit) { data.type = data.action; data.action = 'wipreplace'; data.id = WB.edit; }
        $btn.prop('disabled', true);
        farmPost(data).done(function (res) {
            if (!res.success) {
                if (res.field && $('#' + res.field).length) { $('#' + res.field).addClass('is-invalid').trigger('focus'); }
                toastr.error(res.message);
                return;
            }
            toastr.success(res.message);
            WB.dirty = true;
            $(panel).prop('hidden', true);
            load();
        }).always(function () { $btn.prop('disabled', false); });
    }
    function checker() {
        var o = { ok: true, first: null };
        o.bad = function ($e) { $e.addClass('is-invalid'); if (!o.first) { o.first = $e; } o.ok = false; };
        return o;
    }

    /* ---------- Materials used ---------- */
    function wmRecalc() {
        var q = num($('#wm-quantity').val()), s = WB.stock, total = 0, each = 0;
        if (s && s.qty > 0 && q > 0) {
            total = Math.abs(q - s.qty) < 0.00005 ? s.cost : q * s.cost / s.qty;   // the last unit takes the whole stock value
            total = r2(Math.max(0, total));
            each = r2(total / q);
        } else if (s) {
            each = s.avg;
        }
        $('#wm-cost').val(each.toFixed(2));
        $('#wm-total').val(total.toFixed(2));
    }
    $('#wbMatAdd').on('click', function () {
        openPanel('#wbMatPanel', function () {
            WB.stock = null; seq++;
            $('#wm-material, #wm-quantity, #wm-note').val('');
            $('#wm-date').val(rmpToday());
            $('#wm-cost, #wm-total').val('0.00');
            $('#wm-unit').text('unit');
            $('#wmInfo').prop('hidden', true).empty();
            var only = $('#wm-inventory option').filter(function () { return this.value; });
            $('#wm-inventory').val(only.length === 1 ? only.val() : '');
        });
    });
    $('#wm-material').on('change', function () {
        var m = $(this).val(), my = ++seq, $box = $('#wmInfo');
        WB.stock = null;
        wmRecalc();
        if (!m) { $box.prop('hidden', true).empty(); $('#wm-unit').text('unit'); return; }
        farmPost({ action: 'adjustmentinfo', rawmaterialid: m, id: 0 }).done(function (res) {
            if (my !== seq) { return; }
            if (!res.success) { $box.prop('hidden', false).text(res.message); return; }
            var d = res.data;
            WB.stock = { qty: num(d.qty), cost: num(d.cost), avg: num(d.avg), unit: d.unit };
            if (WB.old && String(WB.old.rawmaterialid) === String(m)) {
                WB.stock.qty += num(WB.old.quantity);
                WB.stock.cost += num(WB.old.totalcost);
            }
            $('#wm-unit').text(d.unit || 'unit');
            $box.prop('hidden', false).empty().append(
                $('<span class="rmp-balline">').text('Available quantity: ').append($('<strong>').text(d.qtytext + ' ' + d.unit)),
                $('<span class="rmp-balline">').text('Average cost: ').append($('<strong>').text(fmMoney(d.avg) + ' per ' + d.unit))
            );
            wmRecalc();
        });
    });
    $('#wm-quantity').on('input change', wmRecalc);
    $('#wmSave').on('click', function () {
        var c = checker(), q = num($('#wm-quantity').val());
        $('#wbMatPanel .is-invalid').removeClass('is-invalid');
        if (!$('#wm-material').val()) { c.bad($('#wm-material')); }
        if (!(q > 0)) { c.bad($('#wm-quantity')); }
        else if (WB.stock && q - WB.stock.qty > 0.00005) { c.bad($('#wm-quantity')); toastr.warning('Not enough stock: only ' + WB.stock.qty + ' ' + WB.stock.unit + ' available.'); }
        if (!$('#wm-date').val()) { c.bad($('#wm-date')); }
        if (!$('#wm-inventory').val()) { c.bad($('#wm-inventory')); }
        if (!c.ok) { c.first.trigger('focus'); return; }
        save($(this), {
            action: 'wipmatsave', batchid: WB.id, rawmaterialid: $('#wm-material').val(), quantity: $('#wm-quantity').val(),
            usagedate: $('#wm-date').val(), inventoryaccountid: $('#wm-inventory').val(), note: $.trim($('#wm-note').val())
        }, '#wbMatPanel');
    });

    /* ---------- Running costs ---------- */
    function wcRecalc() {
        var a = num($('#wc-amount').val()), p = num($('#wc-paid').val());
        $('#wc-balance').val(r2(a - p).toFixed(2));
    }
    $('#wbCostAdd').on('click', function () {
        openPanel('#wbCostPanel', function () {
            $('#wc-payee, #wc-description, #wc-amount, #wc-note, #wc-paidfrom').val('');
            $('#wc-paid').val('0.00');
            $('#wc-date').val(rmpToday());
            $('#wc-balance').val('0.00');
            var only = $('#wc-payable option').filter(function () { return this.value; });
            $('#wc-payable').val(only.length === 1 ? only.val() : '');
        });
    });
    $('#wc-amount, #wc-paid').on('input change', wcRecalc);
    $('#wcSave').on('click', function () {
        var c = checker(), a = num($('#wc-amount').val()), p = num($('#wc-paid').val());
        $('#wbCostPanel .is-invalid').removeClass('is-invalid');
        if ($.trim($('#wc-payee').val()) === '') { c.bad($('#wc-payee')); }
        if ($.trim($('#wc-description').val()) === '') { c.bad($('#wc-description')); }
        if (!(a > 0)) { c.bad($('#wc-amount')); }
        if (!$('#wc-date').val()) { c.bad($('#wc-date')); }
        if (p < 0 || p > a) { c.bad($('#wc-paid')); }
        else {
            if (p > 0 && !$('#wc-paidfrom').val()) { c.bad($('#wc-paidfrom')); }
            if (a - p > 0 && !$('#wc-payable').val()) { c.bad($('#wc-payable')); }
        }
        if (!c.ok) { c.first.trigger('focus'); return; }
        save($(this), {
            action: 'wipcostsave', batchid: WB.id, payee: $.trim($('#wc-payee').val()), description: $.trim($('#wc-description').val()),
            amount: $('#wc-amount').val(), paidamount: $('#wc-paid').val(), costdate: $('#wc-date').val(),
            paidfromaccountid: $('#wc-paidfrom').val(), payableaccountid: $('#wc-payable').val(), note: $.trim($('#wc-note').val())
        }, '#wbCostPanel');
    });

    /* ---------- Farm Activities ---------- */
    var waTouched = false;
    function waRecalc() {
        var a = num($('#wa-amount').val());
        if (!waTouched) { $('#wa-paid').val(r2(a).toFixed(2)); }   // paid = amount until the user types in Paid
        $('#wa-balance').val(r2(a - num($('#wa-paid').val())).toFixed(2));
    }
    function waSet($s, v) { $s.val(v ? String(v) : ''); if ($s.val() === null) { $s.val(''); } }
    function waOpen(r) {
        openPanel('#wbActPanel', function () {
            $('#wa-id').val(r ? r.id : 0);
            $('#wa-type').val(r ? r.type : '');
            $('#wa-date').val(r ? r.date : rmpToday());
            $('#wa-payee').val(r ? r.payee : '');
            $('#wa-description').val(r ? r.description : '');
            $('#wa-amount').val(r ? r.amount : '');
            $('#wa-paid').val(r ? r.paid : '0.00');
            waSet($('#wa-paidfrom'), r ? r.paidfrom : 0);
            var only = $('#wa-payable option').filter(function () { return this.value; });
            waSet($('#wa-payable'), r ? r.payable : (only.length === 1 ? only.val() : ''));
            $('#wa-note').val(r ? r.note : '');
            waTouched = !!r;
            $('#wbActTitle').text(r ? 'Edit farm activity' : 'Add a farm activity to this batch');
            waRecalc();
        });
    }
    $('#wbActAdd').on('click', function () { waOpen(null); });
    $('#wbActBody').on('click', '.wb-edit-act', function () {
        var r = WB.acts && WB.acts[$(this).attr('data-id')];
        if (r) { waOpen(r); }
    });
    $('#wa-amount').on('input change', waRecalc);
    $('#wa-paid').on('input change', function () { waTouched = true; waRecalc(); });
    $('#waSave').on('click', function () {
        var c = checker(), a = num($('#wa-amount').val()), p = num($('#wa-paid').val());
        $('#wbActPanel .is-invalid').removeClass('is-invalid');
        if (!$('#wa-type').val()) { c.bad($('#wa-type')); }
        if (!$('#wa-date').val()) { c.bad($('#wa-date')); }
        if ($.trim($('#wa-payee').val()) === '') { c.bad($('#wa-payee')); }
        if ($.trim($('#wa-description').val()) === '') { c.bad($('#wa-description')); }
        if (!(a > 0)) { c.bad($('#wa-amount')); }
        if (p < 0 || p > a) { c.bad($('#wa-paid')); }
        else {
            if (p > 0 && !$('#wa-paidfrom').val()) { c.bad($('#wa-paidfrom')); }
            if (a - p > 0 && !$('#wa-payable').val()) { c.bad($('#wa-payable')); }
        }
        if (!c.ok) { c.first.trigger('focus'); return; }
        save($(this), {
            action: 'wipactsave', id: $('#wa-id').val(), batchid: WB.id, activitytype: $('#wa-type').val(), payee: $.trim($('#wa-payee').val()),
            description: $.trim($('#wa-description').val()), amount: $('#wa-amount').val(), paidamount: $('#wa-paid').val(), costdate: $('#wa-date').val(),
            paidfromaccountid: $('#wa-paidfrom').val(), payableaccountid: $('#wa-payable').val(), note: $.trim($('#wa-note').val())
        }, '#wbActPanel');
    });
    $('#wbActBody').on('click', '.wb-del-act', function () { removeLine('wipcostdelete', $(this).attr('data-id'), 'Remove this farm activity? Its journal entry is removed.'); });

    /* ---------- Transfers to Finished Goods ---------- */
    function wtEstimate() {
        var d = WB.data, $e = $('#wtEst');
        if (!d) { return; }
        if (WB.edit) { $e.text('Cost is recalculated when you save.'); return; }
        var rem = num(d.totals.remaining), q = num($('#wt-quantity').val()), fin = $('#wt-final').prop('checked');
        var exp = num(d.batch.expected), done = num(d.totals.qty), cost = null, msg = '';
        if (!(q > 0)) { $e.text('Enter the quantity to see the cost.'); return; }
        if (fin) { cost = Math.max(0, rem); }
        else if (rem <= 0) { msg = 'No cost is left in this batch. Add costs first, or tick Final transfer.'; }
        else if (exp <= 0) { msg = 'Set the Expected Output of the batch first (Edit), or tick Final transfer.'; }
        else if (exp - done <= 0.00005) { msg = 'The expected output was already transferred. Tick Final transfer to move the cost that is left.'; }
        else { var sh = Math.min(1, q / (exp - done)); cost = Math.min(rem, r2(num(d.totals.leftcost) + r2(num(d.totals.leftact) * sh) + r2(num(d.totals.leftmat) * sh))); }
        if (cost === null) { $e.text(msg); return; }
        $e.text('Cost moved out of WIP: ' + fmMoney(cost) + ' ($' + (cost / q).toFixed(4) + ' each). Cost left after this: ' + fmMoney(r2(rem - cost)) + '. Includes materials, running costs and farm activities.');
    }
    $('#wbTrfAdd').on('click', function () {
        openPanel('#wbTrfPanel', function () {
            $('#wt-good, #wt-quantity, #wt-note').val('');
            $('#wt-final').prop('checked', false);
            $('#wt-date').val(rmpToday());
            $('#wt-unit').text('unit');
            $('#wtEst').text('Enter the quantity to see the cost.');
        });
    });
    $('#wt-good').on('change', function () { $('#wt-unit').text($(this).find('option:selected').attr('data-unit') || 'unit'); });
    // List this batch's product and select it (runs after the form is reset)
    $('#wbTrfAdd').on('click', function () {
        var $s = $('#wt-good');
        var name = $.trim(WB.data.batch.name.replace(/\s*batch.*$/i, '')) || WB.data.batch.name;
        $s.find('option[value="new"]').remove();
        var $match = $s.find('option').filter(function () { return this.value && this.text.toLowerCase() === name.toLowerCase(); });
        if (!$match.length) { $match = $('<option value="new">').text(name).appendTo($s); }
        $s.val($match.val()).trigger('change');
    });
    $('#wt-quantity, #wt-final').on('input change', wtEstimate);

    $('#wtGoodAdd').on('click', function () {
        var open = $('#wtNewPanel').prop('hidden');
        $('#wtNewPanel input').val('').removeClass('is-invalid');
        $('#wtNewPanel').prop('hidden', !open);
        if (open) { $('#wtgName').trigger('focus'); }
    });
    $('#wtgCancel').on('click', function () { $('#wtNewPanel').prop('hidden', true); });
    $('#wtgSave').on('click', function () {
        var $btn = $(this), name = $.trim($('#wtgName').val()), unit = $.trim($('#wtgUnit').val());
        $('#wtNewPanel input').removeClass('is-invalid');
        if (!name) { $('#wtgName').addClass('is-invalid').next('.invalid-feedback').text('Name is required.'); $('#wtgName').trigger('focus'); return; }
        if (!unit) { $('#wtgUnit').addClass('is-invalid').next('.invalid-feedback').text('Unit is required.'); $('#wtgUnit').trigger('focus'); return; }
        $btn.prop('disabled', true);
        farmPost({ action: 'fgsave', name: name, unit: unit }).done(function (res) {
            if (!res.success) {
                var $f = res.field === 'unit' ? $('#wtgUnit') : $('#wtgName');
                $f.addClass('is-invalid').next('.invalid-feedback').text(res.message);
                toastr.error(res.message);
                return;
            }
            toastr.success(res.message);
            var o = new Option(res.name, res.id);
            o.setAttribute('data-unit', res.unit || '');
            $('#wt-good').append(o).val(String(res.id)).trigger('change');
            $('#wtNewPanel').prop('hidden', true);
            $('#wt-quantity').trigger('focus');
        }).always(function () { $btn.prop('disabled', false); });
    });

    $('#wtSave').on('click', function () {
        var $o = $('#wt-good option:selected'), $btn = $(this);
        if ($o.val() !== 'new') { return; }
        if (!(num($('#wt-quantity').val()) > 0)) { $('#wt-quantity').addClass('is-invalid').trigger('focus'); return; }
        var unit = $.trim(window.prompt('Unit for ' + $o.text() + ':', '') || '');
        if (!unit) { return; }
        $btn.prop('disabled', true);
        farmPost({ action: 'fgsave', name: $o.text(), unit: unit }).done(function (res) {
            $btn.prop('disabled', false);
            if (!res.success) { toastr.error(res.message); return; }
            $o.val(res.id).attr('data-unit', res.unit);
            $('#wt-good').trigger('change');
            WB.dirty = true;
            $btn.trigger('click');   // now transfer it
        }).fail(function () { $btn.prop('disabled', false); });
    });
    $('#wtSave').on('click', function () {
        if ($('#wt-good').val() === 'new') { return; }
        var c = checker(), q = num($('#wt-quantity').val());
        $('#wbTrfPanel .is-invalid').removeClass('is-invalid');
        if (!$('#wt-good').val()) { c.bad($('#wt-good')); }
        if (!(q > 0)) { c.bad($('#wt-quantity')); }
        if (!$('#wt-date').val()) { c.bad($('#wt-date')); }
        if (!c.ok) { c.first.trigger('focus'); return; }
        save($(this), {
            action: 'wiptransfersave', batchid: WB.id, finishedgoodid: $('#wt-good').val(), quantity: $('#wt-quantity').val(),
            transferdate: $('#wt-date').val(), isfinal: $('#wt-final').prop('checked') ? 1 : 0, note: $.trim($('#wt-note').val())
        }, '#wbTrfPanel');
    });

    /* ---------- Edit lines and reopen ---------- */
    $('#modal-wb').on('click', '.wb-edit', function () {
        var k = $(this).attr('data-kind'), id = Number($(this).attr('data-id'));
        var rows = { mat: WB.data.materials, cost: WB.data.costs, trf: WB.data.transfers }[k];
        var r = $.grep(rows, function (x) { return x.id === id; })[0];
        if (!r) { return; }
        $({ mat: '#wbMatAdd', cost: '#wbCostAdd', trf: '#wbTrfAdd' }[k]).trigger('click');
        WB.edit = id;
        if (k === 'mat') {
            WB.old = r;
            $('#wm-material').val(String(r.rawmaterialid)).trigger('change');
            $('#wm-quantity').val(String(r.quantity).replace(/,/g, ''));
            $('#wm-date').val(r.date);
            $('#wm-inventory').val(String(r.inventoryaccountid));
            $('#wm-note').val(r.note || '');
        } else if (k === 'cost') {
            $('#wc-payee').val(r.payee);
            $('#wc-description').val(r.description);
            $('#wc-date').val(r.date);
            $('#wc-amount').val(r.amount);
            waSet($('#wc-paidfrom'), r.paidfrom);
            waSet($('#wc-payable'), r.payable);
            $('#wc-note').val(r.note);
            $('#wc-paid').val(r.paid).trigger('input');
        } else {
            $('#wt-good').val(String(r.finishedgoodid)).trigger('change');
            $('#wt-quantity').val(String(r.quantity).replace(/,/g, ''));
            $('#wt-date').val(r.date);
            $('#wt-note').val(r.note || '');
            $('#wt-final').prop('checked', r.final);
            wtEstimate();
        }
    });
    $('#wbReopen').on('click', function () {
        if (!window.confirm('Reopen this batch?')) { return; }
        var $btn = $(this).prop('disabled', true);
        farmPost({ action: 'wipreopen', id: WB.id }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            toastr.success(res.message);
            WB.dirty = true;
            resetPanels();
            load();
        }).always(function () { $btn.prop('disabled', false); });
    });

    /* ---------- Remove lines and close the batch ---------- */
    function removeLine(action, id, text) {
        if (!window.confirm(text)) { return; }
        farmPost({ action: action, id: id }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            toastr.success(res.message);
            WB.dirty = true;
            load();
        });
    }
    $('#wbMatBody').on('click', '.wb-del-mat', function () { removeLine('wipmatdelete', $(this).attr('data-id'), 'Remove this raw material line? The stock goes back and its journal entry is removed.'); });
    $('#wbCostBody').on('click', '.wb-del-cost', function () { removeLine('wipcostdelete', $(this).attr('data-id'), 'Remove this running cost line? Its journal entry is removed.'); });
    $('#wbTrfBody').on('click', '.wb-del-trf', function () { removeLine('wiptransferdelete', $(this).attr('data-id'), 'Delete this transfer? The finished goods stock goes back and its journal entry is removed.'); });

    $('#wbClose').on('click', function () {
        var rem = WB.data ? num(WB.data.totals.remaining) : 0;
        if (rem > 0) { toastr.warning('Cannot close: ' + fmMoney(rem) + ' is still in the batch. Make a Final transfer first.'); return; }
        if (!window.confirm('Close this batch? A closed batch is locked and nothing can be added to it.')) { return; }
        var $btn = $(this).prop('disabled', true);
        farmPost({ action: 'wipclose', id: WB.id, closeddate: rmpToday() }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            toastr.success(res.message);
            WB.dirty = true;
            resetPanels();
            load();
        }).always(function () { $btn.prop('disabled', false); });
    });
})();
</script>
<script nonce="<?= $n ?>">
/* ===================== Finished Goods: save and delete ===================== */
function fgSave(form) {
    var $btn = $(form).find('[type="submit"]').prop('disabled', true);
    farmPost({
        action: 'fgitemsave', id: $('#fg-id').val(), name: $.trim($('#fg-finishedgoodname').val()),
        unit: $.trim($('#fg-unit').val())
    }).done(function (res) {
        if (!res.success) {
            var $field = res.field ? $('#fg-' + res.field) : $();
            if ($field.length) { markServerError($field, res.message); }
            toastr.error(res.message);
            return;
        }
        toastr.success(res.message);
        $('#modal-fg').modal('hide');
        farmReload();
    }).always(function () { $btn.prop('disabled', false); });
}

function fgDelete($btn) {
    $btn.prop('disabled', true);
    farmPost({ action: 'fgitemdelete', id: $('#del-fg').data('id') }).done(function (res) {
        $('#del-fg').modal('hide');
        if (!res.success) { toastr.error(res.message); return; }
        toastr.success(res.message);
        farmReload();
    }).always(function () { $btn.prop('disabled', false); });
}
</script>
<script nonce="<?= $n ?>">
/* ===================== Finished Goods: purchases (new, list, edit, delete) ===================== */
(function () {
    'use strict';
    var editId = 0, back = '', opening = false, listDT = null, del = { id: 0, back: '', busy: false };
    var tpl = document.getElementById('fgpLineTpl');

    function cents(v) { return Math.round((parseFloat(v) || 0) * 100); }
    function m2(c) { return (c / 100).toFixed(2); }
    function nm(sel) { return sel.value ? sel.options[sel.selectedIndex].text : 'Account not selected'; }
    function onlyOption($s) {
        var o = $s.find('option').filter(function () { return this.value; });
        if (o.length === 1) { $s.val(o.val()); }
    }

    function addLine() {
        var r = $(tpl.content.firstElementChild.cloneNode(true));
        onlyOption(r.find('.fgp-acc'));
        $('#fgpLines').append(r);
        return r;
    }

    function render() {
        var deb = {}, dr = 0, cr = 0, $b = $('#fgpJournal').empty();
        function row(n, d, c) {
            $b.append($('<tr>').append(
                $('<td>').toggleClass('rmp-credit-name', c > 0).text(n),
                $('<td class="text-right">').text(d > 0 ? m2(d) : ''),
                $('<td class="text-right">').text(c > 0 ? m2(c) : '')
            ));
            dr += d; cr += c;
        }
        $('#fgpLines .fgp-line').each(function () {
            var a = cents($(this).find('.fgp-total').val());
            if (a <= 0) { return; }
            var n = nm($(this).find('.fgp-acc')[0]);
            deb[n] = (deb[n] || 0) + a;
        });
        var debTotal = 0;
        $.each(deb, function (n, a) { debTotal += a; });
        var paid = cents($('#fgp-paid').val()), unpaid = debTotal - paid;
        if (debTotal === 0) {
            $b.append($('<tr>').append($('<td colspan="3">').text('Enter the items to see the entry.')));
        } else if (paid < 0 || unpaid < 0) {
            $b.append($('<tr>').append($('<td colspan="3" class="text-danger">').text('Paid Amount cannot be below 0 or above the Total Amount.')));
        } else {
            $.each(deb, function (n, a) { row(n, a, 0); });
            if (paid > 0) { row(nm($('#fgp-paidfrom')[0]), 0, paid); }
            if (unpaid > 0) { row(nm($('#fgp-payable')[0]), 0, unpaid); }
        }
        $('#fgp-dr-total').text(m2(dr));
        $('#fgp-cr-total').text(m2(cr));
    }

    function recalc() {
        var total = 0;
        $('#fgpLines .fgp-line').each(function () {
            var q = parseFloat($(this).find('.fgp-qty').val()) || 0, c = parseFloat($(this).find('.fgp-cost').val()) || 0;
            var t = Math.round((q * c + 1e-9) * 100) / 100;
            $(this).find('.fgp-total').val(t.toFixed(2));
            total += t;
        });
        total = Math.round(total * 100) / 100;
        var paid = parseFloat($('#fgp-paid').val()) || 0;
        $('#fgp-total').val(total.toFixed(2));
        $('#fgp-balance').val((Math.round((total - paid) * 100) / 100).toFixed(2));
        render();
    }

    function resetForm() {
        $('#form-fgp')[0].reset();
        $('#form-fgp .is-invalid').removeClass('is-invalid');
        $('#fgpLines').empty();
        addLine();
        $('#fgp-date').val(rmpToday());
        recalc();
    }

    $('#fgPurchase').on('click', function () {
        editId = 0; back = '';
        $('#modalTitle-fgp').text('Purchase Finished Goods');
        resetForm();
        $('#modal-fgp').modal('show');
    });

    $('#fgpAddLine').on('click', function () { addLine().find('.fgp-good').trigger('focus'); });
    $('#fgpLines').on('input change', '.fgp-qty, .fgp-cost', recalc);
    $('#fgpLines').on('change', '.fgp-good', function () {
        $(this).closest('tr').find('.rmp-unit').text($(this).find('option:selected').attr('data-unit') || 'unit');
    });
    $('#fgpLines').on('change', '.fgp-acc', render);
    $('#fgpLines').on('click', '.fgp-del', function () {
        if ($('#fgpLines .fgp-line').length === 1) { toastr.warning('A purchase needs at least one item.'); return; }
        $(this).closest('tr').remove();
        recalc();
    });
    $('#fgp-paid').on('input change', recalc);
    $('#fgp-paidfrom, #fgp-payable').on('change', render);
    $('#form-fgp').on('input change', '.form-control', function () { $(this).removeClass('is-invalid'); });

    /* ---------- Save ---------- */
    $('#form-fgp').on('submit', function (e) {
        e.preventDefault();
        var ok = true, first = null;
        function bad($el) { $el.addClass('is-invalid'); if (!first) { first = $el; } ok = false; }
        $(this).find('.is-invalid').removeClass('is-invalid');

        if ($('#fgp-supplier').val() === '') { bad($('#fgp-supplier')); }
        if ($('#fgp-date').val() === '')     { bad($('#fgp-date')); }

        var items = [];
        $('#fgpLines .fgp-line').each(function () {
            var r = $(this), q = parseFloat(r.find('.fgp-qty').val()), c = parseFloat(r.find('.fgp-cost').val());
            if (r.find('.fgp-good').val() === '') { bad(r.find('.fgp-good')); }
            if (!(q > 0))                         { bad(r.find('.fgp-qty')); }
            if (isNaN(c) || c < 0)                { bad(r.find('.fgp-cost')); }
            if (r.find('.fgp-acc').val() === '')  { bad(r.find('.fgp-acc')); }
            items.push({ finishedgoodid: r.find('.fgp-good').val(), quantity: r.find('.fgp-qty').val(), costeach: r.find('.fgp-cost').val(), debitaccountid: r.find('.fgp-acc').val() });
        });

        var total = parseFloat($('#fgp-total').val()) || 0, paid = parseFloat($('#fgp-paid').val());
        if (isNaN(paid) || paid < 0 || paid > total) { bad($('#fgp-paid')); }
        else {
            if (paid > 0 && $('#fgp-paidfrom').val() === '')        { bad($('#fgp-paidfrom')); }
            if (total - paid > 0 && $('#fgp-payable').val() === '') { bad($('#fgp-payable')); }
        }
        if (!ok) { first.trigger('focus'); toastr.warning('Please correct the highlighted fields.'); return; }

        var editing = editId > 0, data = {
            action: editing ? 'fgpurchaseupdate' : 'fgpurchasesave',
            supplierid: $('#fgp-supplier').val(), purchasedate: $('#fgp-date').val(),
            reference: $.trim($('#fgp-reference').val()), note: $.trim($('#fgp-note').val()),
            paidamount: $('#fgp-paid').val(), paidfromaccountid: $('#fgp-paidfrom').val(), payableaccountid: $('#fgp-payable').val(),
            items: JSON.stringify(items)
        };
        if (editing) { data.id = editId; }

        var $btn = $('#fgpSubmit').prop('disabled', true);
        farmPost(data).done(function (res) {
            if (!res.success) {
                if (res.field && $('#' + res.field).length) { $('#' + res.field).addClass('is-invalid').trigger('focus'); }
                toastr.error(res.message);
                return;
            }
            toastr.success(res.message);
            back = '';
            $('#modal-fgp').modal('hide');
            farmReload();
        }).always(function () { $btn.prop('disabled', false); });
    });

    $('#modal-fgp').on('hidden.bs.modal', function () {
        if (navigating) { return; }
        var b = back;
        back = '';
        if (b) { $(b).modal('show'); }
    });

    /* ---------- Edit ---------- */
    function openEdit(id) {
        if (opening) { return; }
        opening = true;
        farmPost({ action: 'fgpurchaseedit', id: id }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            var p = res.data.purchase;
            editId = id; back = '#fgpListModal';
            $('#modalTitle-fgp').text('Edit Finished Goods Purchase #' + id);
            $('#form-fgp')[0].reset();
            $('#form-fgp .is-invalid').removeClass('is-invalid');
            $('#fgpLines').empty();
            rmpSet($('#fgp-supplier'), p.supplierid);
            $('#fgp-date').val(p.purchasedate);
            $('#fgp-reference').val(p.reference);
            $('#fgp-note').val(p.note);
            $.each(res.data.items, function (i, it) {
                var r = addLine();
                rmpSet(r.find('.fgp-good'), it.finishedgoodid);
                r.find('.fgp-good').trigger('change');
                r.find('.fgp-qty').val(it.quantity);
                r.find('.fgp-cost').val(it.costeach);
                rmpSet(r.find('.fgp-acc'), it.debitaccountid);
            });
            $('#fgp-paid').val(p.paidamount);
            rmpSet($('#fgp-paidfrom'), p.paidfromaccountid);
            rmpSet($('#fgp-payable'), p.payableaccountid);
            recalc();
            gotoModal('#modal-fgp');
        }).always(function () { opening = false; });
    }

    /* ---------- List ---------- */
    function actions(row) {
        var n = Number(row.id);
        return '<button type="button" class="btn btn-info act-btn btn-fgp-view" data-id="' + n + '" title="View / Print invoice" aria-label="View invoice #' + n + '"><i class="fas fa-file-invoice" aria-hidden="true"></i></button>' +
               '<button type="button" class="btn btn-secondary act-btn btn-fgp-edit" data-id="' + n + '" title="Edit purchase" aria-label="Edit purchase #' + n + '"><i class="fas fa-edit" aria-hidden="true"></i></button>' +
               '<button type="button" class="btn btn-danger act-btn btn-fgp-del" data-id="' + n + '" title="Delete purchase" aria-label="Delete purchase #' + n + '"><i class="fas fa-trash" aria-hidden="true"></i></button>';
    }

    function initList() {
        var exp = { columns: [0, 1, 2, 3, 4, 5, 6, 7], orthogonal: 'export' };
        listDT = $('#fgpTable').DataTable({
            ajax: {
                url: 'farms.php', type: 'POST',
                data: function (d) { d.action = 'fgpurchaseslist'; d.csrf_token = CSRF; },
                cache: false, dataSrc: 'data',
                error: function (xhr) { toastr.error('The purchases list could not be loaded (HTTP ' + (xhr && xhr.status) + ').'); }
            },
            columns: [
                { data: 'id' },
                { data: 'purchasedate', className: 'text-nowrap' },
                { data: 'suppliername', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
                { data: 'reference', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
                moneyCol('total'), moneyCol('paid'), moneyCol('balance'),
                { data: 'status', render: function (d, type) { return type === 'display' ? '<span class="badge ' + statusCls(d) + '">' + esc(d) + '</span>' : d; } },
                { data: null, orderable: false, searchable: false, className: 'text-center text-nowrap', render: function (d, type, row) { return actions(row); } }
            ],
            order: [[0, 'desc']],
            pageLength: 10,
            lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
            dom: "<'dt-top'<'dt-len'l><'dt-btns'B><'dt-find'f>>" + "<'table-scroll'tr>" + "<'row mt-2'<'col-md-5'i><'col-md-7'p>>",
            buttons: [
                { extend: 'copyHtml5',  className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-copy"></i> Copy',        title: 'Finished Goods Purchases', exportOptions: exp },
                { extend: 'csvHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-csv"></i> CSV',     filename: 'Finished-Goods-Purchases', exportOptions: exp },
                { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', title: 'Finished Goods Purchases', filename: 'Finished-Goods-Purchases', exportOptions: exp },
                { extend: 'pdfHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF',     title: 'Finished Goods Purchases', filename: 'Finished-Goods-Purchases', orientation: 'landscape', exportOptions: exp },
                { extend: 'print',      className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-print"></i> Print',      title: 'Finished Goods Purchases', exportOptions: exp }
            ],
            language: { search: 'Search:', searchPlaceholder: 'Search purchases...', emptyTable: 'No purchases found' }
        });
    }

    $('#fgPurchases').on('click', function () { $('#fgpListModal').modal('show'); });
    $('#fgpListModal').on('shown.bs.modal', function () {
        if (!listDT) { initList(); return; }
        listDT.ajax.reload(null, false);
        listDT.columns.adjust();
    });
    $('#fgpTable tbody').on('click', '.btn-fgp-edit', function () { openEdit(Number($(this).attr('data-id'))); });
    $('#fgpTable tbody').on('click', '.btn-fgp-view', function () {
        if (pvLoading) { return; }
        pvLoading = true;
        farmPost({ action: 'fgpurchaseget', id: Number($(this).attr('data-id')) }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            PVBACK = '#fgpListModal';
            renderPurchaseView(res.data);
            gotoModal('#purchaseViewModal');
        }).always(function () { pvLoading = false; });
    });
    window.fgpView = {
        edit: openEdit,
        del: function (id, supplier) {
            del = { id: id, back: '#fgpListModal', busy: false };
            $('#fdNo').text('#' + id);
            $('#fdSupplier').text(supplier || '');
            gotoModal('#fgpDeleteModal');
        }
    };
    $('#fgpTable tbody').on('click', '.btn-fgp-del', function () {
        var d = listDT.row($(this).closest('tr')).data();
        del = { id: Number(d.id), back: '#fgpListModal', busy: false };
        $('#fdNo').text('#' + d.id);
        $('#fdSupplier').text(d.suppliername || '');
        gotoModal('#fgpDeleteModal');
    });

    /* ---------- Delete ---------- */
    $('#fgpDeleteModal').on('hidden.bs.modal', function () {
        if (navigating) { return; }
        var t = del.back;
        del.id = 0;
        if (t) { $(t).modal('show'); }
    });
    $('#btnConfirmFgpDelete').on('click', function () {
        if (del.busy || !del.id) { return; }
        del.busy = true;
        var $btn = $(this).prop('disabled', true), ok = false;
        farmPost({ action: 'fgpurchasedelete', id: del.id }).done(function (res) {
            if (res.success) { ok = true; toastr.success(res.message); } else { toastr.error(res.message); }
            $('#fgpDeleteModal').modal('hide');
            if (ok) { farmReload(); }
        }).fail(function () {
            $('#fgpDeleteModal').modal('hide');
        }).always(function () { del.busy = false; $btn.prop('disabled', false); });
    });

    render();
})();
</script>
<script nonce="<?= $n ?>">
/* ===================== Finished Goods: sales (new, list, edit, delete) ===================== */
(function () {
    'use strict';
    var editId = 0, back = '', opening = false, listDT = null, del = { id: 0, back: '', busy: false };
    var tpl = document.getElementById('fgsLineTpl');

    function cents(v) { return Math.round((parseFloat(v) || 0) * 100); }
    function m2(c) { return (c / 100).toFixed(2); }
    function nm(sel) { return sel.value ? sel.options[sel.selectedIndex].text : 'Account not selected'; }
    function onlyOption($s) {
        var o = $s.find('option').filter(function () { return this.value; });
        if (o.length === 1) { $s.val(o.val()); }
    }

    function addLine() {
        var r = $(tpl.content.firstElementChild.cloneNode(true));
        $('#fgsLines').append(r);
        return r;
    }

    function render() {
        var $b = $('#fgsJournal').empty(), dr = 0, cr = 0;
        var total = cents($('#fgs-total').val()), paid = cents($('#fgs-received').val()), unpaid = total - paid;
        function row(n, d, c) {
            $b.append($('<tr>').append(
                $('<td>').toggleClass('rmp-credit-name', c > 0).text(n),
                $('<td class="text-right">').text(d > 0 ? m2(d) : ''),
                $('<td class="text-right">').text(c > 0 ? m2(c) : '')
            ));
            dr += d; cr += c;
        }
        if (total <= 0) {
            $b.append($('<tr>').append($('<td colspan="3">').text('Enter the items to see the entry.')));
        } else if (paid < 0 || unpaid < 0) {
            $b.append($('<tr>').append($('<td colspan="3" class="text-danger">').text('Received Amount cannot be below 0 or above the Total Amount.')));
        } else {
            if (paid > 0)   { row(nm($('#fgs-receivedin')[0]), paid, 0); }
            if (unpaid > 0) { row(nm($('#fgs-receivable')[0]), unpaid, 0); }
            row(nm($('#fgs-revenue')[0]), 0, total);
        }
        $('#fgs-dr-total').text(m2(dr));
        $('#fgs-cr-total').text(m2(cr));
    }

    function recalc() {
        var total = 0;
        $('#fgsLines .fgs-line').each(function () {
            var q = parseFloat($(this).find('.fgs-qty').val()) || 0, p = parseFloat($(this).find('.fgs-price').val()) || 0;
            var t = Math.round((q * p + 1e-9) * 100) / 100;
            $(this).find('.fgs-linetotal').val(t.toFixed(2));
            total += t;
        });
        total = Math.round(total * 100) / 100;
        var paid = parseFloat($('#fgs-received').val()) || 0;
        $('#fgs-total').val(total.toFixed(2));
        $('#fgs-balance').val((Math.round((total - paid) * 100) / 100).toFixed(2));
        render();
    }

    function resetForm() {
        $('#form-fgs')[0].reset();
        $('#form-fgs .is-invalid').removeClass('is-invalid');
        $('#fgsLines').empty();
        addLine();
        $('#fgs-date').val(rmpToday());
        onlyOption($('#fgs-receivable')); onlyOption($('#fgs-revenue')); onlyOption($('#fgs-cogs'));
        recalc();
    }

    $('#fgSale').on('click', function () {
        editId = 0; back = '';
        $('#modalTitle-fgs').text('Add New Sale');
        resetForm();
        $('#modal-fgs').modal('show');
    });

    $('#fgsAddLine').on('click', function () { addLine().find('.fgs-good').trigger('focus'); });
    $('#fgsLines').on('input change', '.fgs-qty, .fgs-price', recalc);
    $('#fgsLines').on('change', '.fgs-good', function () {
        $(this).closest('tr').find('.rmp-unit').text($(this).find('option:selected').attr('data-unit') || 'unit');
    });
    $('#fgsLines').on('click', '.fgs-del', function () {
        if ($('#fgsLines .fgs-line').length === 1) { toastr.warning('A sale needs at least one item.'); return; }
        $(this).closest('tr').remove();
        recalc();
    });
    $('#fgs-received').on('input change', recalc);
    $('#fgs-receivedin, #fgs-receivable, #fgs-revenue, #fgs-cogs').on('change', render);
    $('#form-fgs').on('input change', '.form-control', function () { $(this).removeClass('is-invalid'); });

    /* ---------- Save ---------- */
    $('#form-fgs').on('submit', function (e) {
        e.preventDefault();
        var ok = true, first = null;
        function bad($el) { $el.addClass('is-invalid'); if (!first) { first = $el; } ok = false; }
        $(this).find('.is-invalid').removeClass('is-invalid');

        if ($('#fgs-customer').val() === '') { bad($('#fgs-customer')); }
        if ($('#fgs-date').val() === '')     { bad($('#fgs-date')); }

        var items = [];
        $('#fgsLines .fgs-line').each(function () {
            var r = $(this), q = parseFloat(r.find('.fgs-qty').val()), p = parseFloat(r.find('.fgs-price').val());
            if (r.find('.fgs-good').val() === '') { bad(r.find('.fgs-good')); }
            if (!(q > 0))                         { bad(r.find('.fgs-qty')); }
            if (isNaN(p) || p < 0)                { bad(r.find('.fgs-price')); }
            items.push({ finishedgoodid: r.find('.fgs-good').val(), quantity: r.find('.fgs-qty').val(), priceeach: r.find('.fgs-price').val() });
        });

        var total = parseFloat($('#fgs-total').val()) || 0, paid = parseFloat($('#fgs-received').val());
        if (isNaN(paid) || paid < 0 || paid > total) { bad($('#fgs-received')); }
        else {
            if (paid > 0 && $('#fgs-receivedin').val() === '')        { bad($('#fgs-receivedin')); }
            if (total - paid > 0 && $('#fgs-receivable').val() === '') { bad($('#fgs-receivable')); }
        }
        if ($('#fgs-revenue').val() === '') { bad($('#fgs-revenue')); }
        if ($('#fgs-cogs').val() === '')    { bad($('#fgs-cogs')); }
        if (!ok) { first.trigger('focus'); toastr.warning('Please correct the highlighted fields.'); return; }

        var editing = editId > 0, data = {
            action: editing ? 'fgsaleupdate' : 'fgsalesave',
            customerid: $('#fgs-customer').val(), saledate: $('#fgs-date').val(),
            reference: $.trim($('#fgs-reference').val()), note: $.trim($('#fgs-note').val()),
            receivedamount: $('#fgs-received').val(), receivedaccountid: $('#fgs-receivedin').val(), receivableaccountid: $('#fgs-receivable').val(),
            revenueaccountid: $('#fgs-revenue').val(), cogsaccountid: $('#fgs-cogs').val(),
            items: JSON.stringify(items)
        };
        if (editing) { data.id = editId; }

        var $btn = $('#fgsSubmit').prop('disabled', true);
        farmPost(data).done(function (res) {
            if (!res.success) {
                if (res.field && $('#' + res.field).length) { $('#' + res.field).addClass('is-invalid').trigger('focus'); }
                toastr.error(res.message);
                return;
            }
            toastr.success(res.message);
            back = '';
            $('#modal-fgs').modal('hide');
            farmReload();
        }).always(function () { $btn.prop('disabled', false); });
    });

    $('#modal-fgs').on('hidden.bs.modal', function () {
        if (navigating) { return; }
        var b = back;
        back = '';
        if (b) { $(b).modal('show'); }
    });

    /* ---------- Edit ---------- */
    function openEdit(id) {
        if (opening) { return; }
        opening = true;
        farmPost({ action: 'fgsaleedit', id: id }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            var p = res.data.sale;
            editId = id; back = '#fgsListModal';
            $('#modalTitle-fgs').text('Edit Finished Goods Sale #' + id);
            $('#form-fgs')[0].reset();
            $('#form-fgs .is-invalid').removeClass('is-invalid');
            $('#fgsLines').empty();
            rmpSet($('#fgs-customer'), p.customerid);
            $('#fgs-date').val(p.saledate);
            $('#fgs-reference').val(p.reference);
            $('#fgs-note').val(p.note);
            $.each(res.data.items, function (i, it) {
                var r = addLine();
                rmpSet(r.find('.fgs-good'), it.finishedgoodid);
                r.find('.fgs-good').trigger('change');
                r.find('.fgs-qty').val(it.quantity);
                r.find('.fgs-price').val(it.priceeach);
            });
            $('#fgs-received').val(p.receivedamount);
            rmpSet($('#fgs-receivedin'), p.receivedaccountid);
            rmpSet($('#fgs-receivable'), p.receivableaccountid);
            rmpSet($('#fgs-revenue'), p.revenueaccountid);
            rmpSet($('#fgs-cogs'), p.cogsaccountid);
            recalc();
            gotoModal('#modal-fgs');
        }).always(function () { opening = false; });
    }

    /* ---------- List ---------- */
    function actions(row) {
        var n = Number(row.id);
        return '<button type="button" class="btn btn-info act-btn btn-fgs-view" data-id="' + n + '" title="View / Print invoice" aria-label="View invoice #' + n + '"><i class="fas fa-file-invoice" aria-hidden="true"></i></button>' +
               '<button type="button" class="btn btn-secondary act-btn btn-fgs-edit" data-id="' + n + '" title="Edit sale" aria-label="Edit sale #' + n + '"><i class="fas fa-edit" aria-hidden="true"></i></button>' +
               '<button type="button" class="btn btn-danger act-btn btn-fgs-del" data-id="' + n + '" title="Delete sale" aria-label="Delete sale #' + n + '"><i class="fas fa-trash" aria-hidden="true"></i></button>';
    }

    function initList() {
        var exp = { columns: [0, 1, 2, 3, 4, 5, 6, 7], orthogonal: 'export' };
        listDT = $('#fgsTable').DataTable({
            ajax: {
                url: 'farms.php', type: 'POST',
                data: function (d) { d.action = 'fgsaleslist'; d.csrf_token = CSRF; },
                cache: false, dataSrc: 'data',
                error: function (xhr) { toastr.error('The sales list could not be loaded (HTTP ' + (xhr && xhr.status) + ').'); }
            },
            columns: [
                { data: 'id' },
                { data: 'saledate', className: 'text-nowrap' },
                { data: 'customername', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
                { data: 'reference', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
                moneyCol('total'), moneyCol('paid'), moneyCol('balance'),
                { data: 'status', render: function (d, type) { return type === 'display' ? '<span class="badge ' + statusCls(d) + '">' + esc(d) + '</span>' : d; } },
                { data: null, orderable: false, searchable: false, className: 'text-center text-nowrap', render: function (d, type, row) { return actions(row); } }
            ],
            order: [[0, 'desc']],
            pageLength: 10,
            lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
            dom: "<'dt-top'<'dt-len'l><'dt-btns'B><'dt-find'f>>" + "<'table-scroll'tr>" + "<'row mt-2'<'col-md-5'i><'col-md-7'p>>",
            buttons: [
                { extend: 'copyHtml5',  className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-copy"></i> Copy',        title: 'Finished Goods Sales', exportOptions: exp },
                { extend: 'csvHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-csv"></i> CSV',     filename: 'Finished-Goods-Sales', exportOptions: exp },
                { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', title: 'Finished Goods Sales', filename: 'Finished-Goods-Sales', exportOptions: exp },
                { extend: 'pdfHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF',     title: 'Finished Goods Sales', filename: 'Finished-Goods-Sales', orientation: 'landscape', exportOptions: exp },
                { extend: 'print',      className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-print"></i> Print',      title: 'Finished Goods Sales', exportOptions: exp }
            ],
            language: { search: 'Search:', searchPlaceholder: 'Search sales...', emptyTable: 'No sales found' }
        });
    }

    $('#fgSales').on('click', function () { $('#fgsListModal').modal('show'); });
    $('#fgsListModal').on('shown.bs.modal', function () {
        if (!listDT) { initList(); return; }
        listDT.ajax.reload(null, false);
        listDT.columns.adjust();
    });
    $('#fgsTable tbody').on('click', '.btn-fgs-edit', function () { openEdit(Number($(this).attr('data-id'))); });
    $('#fgsTable tbody').on('click', '.btn-fgs-view', function () {
        if (pvLoading) { return; }
        pvLoading = true;
        farmPost({ action: 'fgsaleget', id: Number($(this).attr('data-id')) }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            PVBACK = '#fgsListModal';
            renderPurchaseView(res.data);
            gotoModal('#purchaseViewModal');
        }).always(function () { pvLoading = false; });
    });
    window.fgsView = {
        edit: openEdit,
        del: function (id, customer) {
            del = { id: id, back: '#fgsListModal', busy: false };
            $('#fsNo').text('#' + id);
            $('#fsCustomer').text(customer || '');
            gotoModal('#fgsDeleteModal');
        }
    };
    $('#fgsTable tbody').on('click', '.btn-fgs-del', function () {
        var d = listDT.row($(this).closest('tr')).data();
        del = { id: Number(d.id), back: '#fgsListModal', busy: false };
        $('#fsNo').text('#' + d.id);
        $('#fsCustomer').text(d.customername || '');
        gotoModal('#fgsDeleteModal');
    });

    /* ---------- Delete ---------- */
    $('#fgsDeleteModal').on('hidden.bs.modal', function () {
        if (navigating) { return; }
        var t = del.back;
        del.id = 0;
        if (t) { $(t).modal('show'); }
    });
    $('#btnConfirmFgsDelete').on('click', function () {
        if (del.busy || !del.id) { return; }
        del.busy = true;
        var $btn = $(this).prop('disabled', true), ok = false;
        farmPost({ action: 'fgsaledelete', id: del.id }).done(function (res) {
            if (res.success) { ok = true; toastr.success(res.message); } else { toastr.error(res.message); }
            $('#fgsDeleteModal').modal('hide');
            if (ok) { farmReload(); }
        }).fail(function () {
            $('#fgsDeleteModal').modal('hide');
        }).always(function () { del.busy = false; $btn.prop('disabled', false); });
    });

    render();
})();
</script>
<script nonce="<?= $n ?>">
/* ===================== Finished Goods: quotations (new, list, edit, delete) ===================== */
(function () {
    'use strict';
    var editId = 0, back = '', opening = false, listDT = null, del = { id: 0, back: '', busy: false };
    var tpl = document.getElementById('fgqLineTpl');

    function addLine() {
        var r = $(tpl.content.firstElementChild.cloneNode(true));
        $('#fgqLines').append(r);
        return r;
    }
    function recalc() {
        var total = 0;
        $('#fgqLines .fgq-line').each(function () {
            var q = parseFloat($(this).find('.fgq-qty').val()) || 0, p = parseFloat($(this).find('.fgq-price').val()) || 0;
            var t = Math.round((q * p + 1e-9) * 100) / 100;
            $(this).find('.fgq-linetotal').val(t.toFixed(2));
            total += t;
        });
        $('#fgq-total').val((Math.round(total * 100) / 100).toFixed(2));
    }
    function resetForm() {
        $('#form-fgq')[0].reset();
        $('#form-fgq .is-invalid').removeClass('is-invalid');
        $('#fgqLines').empty();
        addLine();
        $('#fgq-date').val(rmpToday());
        recalc();
    }

    $('#fgQuotation').on('click', function () {
        editId = 0; back = '';
        $('#modalTitle-fgq').text('Make Quotation');
        resetForm();
        $('#modal-fgq').modal('show');
    });
    $('#fgqAddLine').on('click', function () { addLine().find('.fgq-good').trigger('focus'); });
    $('#fgqLines').on('input change', '.fgq-qty, .fgq-price', recalc);
    $('#fgqLines').on('change', '.fgq-good', function () {
        $(this).closest('tr').find('.rmp-unit').text($(this).find('option:selected').attr('data-unit') || 'unit');
    });
    $('#fgqLines').on('click', '.fgq-del', function () {
        if ($('#fgqLines .fgq-line').length === 1) { toastr.warning('A quotation needs at least one item.'); return; }
        $(this).closest('tr').remove();
        recalc();
    });
    $('#form-fgq').on('input change', '.form-control', function () { $(this).removeClass('is-invalid'); });

    $('#form-fgq').on('submit', function (e) {
        e.preventDefault();
        var ok = true, first = null;
        function bad($el) { $el.addClass('is-invalid'); if (!first) { first = $el; } ok = false; }
        $(this).find('.is-invalid').removeClass('is-invalid');

        if ($('#fgq-customer').val() === '') { bad($('#fgq-customer')); }
        if ($('#fgq-date').val() === '')     { bad($('#fgq-date')); }
        if ($('#fgq-valid').val() !== '' && $('#fgq-valid').val() < $('#fgq-date').val()) { bad($('#fgq-valid')); }

        var items = [];
        $('#fgqLines .fgq-line').each(function () {
            var r = $(this), q = parseFloat(r.find('.fgq-qty').val()), p = parseFloat(r.find('.fgq-price').val());
            if (r.find('.fgq-good').val() === '') { bad(r.find('.fgq-good')); }
            if (!(q > 0))                         { bad(r.find('.fgq-qty')); }
            if (isNaN(p) || p < 0)                { bad(r.find('.fgq-price')); }
            items.push({ finishedgoodid: r.find('.fgq-good').val(), quantity: r.find('.fgq-qty').val(), priceeach: r.find('.fgq-price').val() });
        });
        if (!ok) { first.trigger('focus'); toastr.warning('Please correct the highlighted fields.'); return; }

        var editing = editId > 0, data = {
            action: editing ? 'fgquoteupdate' : 'fgquotesave',
            customerid: $('#fgq-customer').val(), quotationdate: $('#fgq-date').val(), validuntil: $('#fgq-valid').val(),
            reference: $.trim($('#fgq-reference').val()), note: $.trim($('#fgq-note').val()), items: JSON.stringify(items)
        };
        if (editing) { data.id = editId; }

        var $btn = $('#fgqSubmit').prop('disabled', true);
        farmPost(data).done(function (res) {
            if (!res.success) {
                if (res.field && $('#' + res.field).length) { $('#' + res.field).addClass('is-invalid').trigger('focus'); }
                toastr.error(res.message);
                return;
            }
            toastr.success(res.message);
            if (editing) {
                $('#modal-fgq').modal('hide');            // the hidden handler returns to the list
                if (listDT) { listDT.ajax.reload(null, false); }
            } else {
                back = '';
                $('#modal-fgq').modal('hide');
            }
        }).always(function () { $btn.prop('disabled', false); });
    });

    $('#modal-fgq').on('hidden.bs.modal', function () {
        if (navigating) { return; }
        var b = back;
        back = '';
        if (b) { $(b).modal('show'); }
    });

    function openEdit(id) {
        if (opening) { return; }
        opening = true;
        farmPost({ action: 'fgquoteedit', id: id }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            var q = res.data.quotation;
            editId = id; back = '#fgqListModal';
            $('#modalTitle-fgq').text('Edit Quotation #' + id);
            $('#form-fgq')[0].reset();
            $('#form-fgq .is-invalid').removeClass('is-invalid');
            $('#fgqLines').empty();
            rmpSet($('#fgq-customer'), q.customerid);
            $('#fgq-date').val(q.quotationdate);
            $('#fgq-valid').val(q.validuntil);
            $('#fgq-reference').val(q.reference);
            $('#fgq-note').val(q.note);
            $.each(res.data.items, function (i, it) {
                var r = addLine();
                rmpSet(r.find('.fgq-good'), it.finishedgoodid);
                r.find('.fgq-good').trigger('change');
                r.find('.fgq-qty').val(it.quantity);
                r.find('.fgq-price').val(it.priceeach);
            });
            recalc();
            gotoModal('#modal-fgq');
        }).always(function () { opening = false; });
    }

    function actions(row) {
        var n = Number(row.id);
        return '<button type="button" class="btn btn-info act-btn btn-fgq-view" data-id="' + n + '" title="View / Print quotation" aria-label="View quotation #' + n + '"><i class="fas fa-file-invoice" aria-hidden="true"></i></button>' +
               '<button type="button" class="btn btn-secondary act-btn btn-fgq-edit" data-id="' + n + '" title="Edit quotation" aria-label="Edit quotation #' + n + '"><i class="fas fa-edit" aria-hidden="true"></i></button>' +
               '<button type="button" class="btn btn-danger act-btn btn-fgq-del" data-id="' + n + '" title="Delete quotation" aria-label="Delete quotation #' + n + '"><i class="fas fa-trash" aria-hidden="true"></i></button>';
    }
    function initList() {
        var exp = { columns: [0, 1, 2, 3, 4, 5], orthogonal: 'export' };
        listDT = $('#fgqTable').DataTable({
            ajax: {
                url: 'farms.php', type: 'POST',
                data: function (d) { d.action = 'fgquoteslist'; d.csrf_token = CSRF; },
                cache: false, dataSrc: 'data',
                error: function (xhr) { toastr.error('The quotations list could not be loaded (HTTP ' + (xhr && xhr.status) + ').'); }
            },
            columns: [
                { data: 'id' },
                { data: 'quotationdate', className: 'text-nowrap' },
                { data: 'customername', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
                { data: 'reference', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
                { data: 'validuntil', className: 'text-nowrap', render: function (d, type) { return d ? d : (type === 'display' ? '-' : ''); } },
                moneyCol('total'),
                { data: null, orderable: false, searchable: false, className: 'text-center text-nowrap', render: function (d, type, row) { return actions(row); } }
            ],
            order: [[0, 'desc']],
            pageLength: 10,
            lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
            dom: "<'dt-top'<'dt-len'l><'dt-btns'B><'dt-find'f>>" + "<'table-scroll'tr>" + "<'row mt-2'<'col-md-5'i><'col-md-7'p>>",
            buttons: [
                { extend: 'copyHtml5',  className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-copy"></i> Copy',        title: 'Finished Goods Quotations', exportOptions: exp },
                { extend: 'csvHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-csv"></i> CSV',     filename: 'Finished-Goods-Quotations', exportOptions: exp },
                { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', title: 'Finished Goods Quotations', filename: 'Finished-Goods-Quotations', exportOptions: exp },
                { extend: 'pdfHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF',     title: 'Finished Goods Quotations', filename: 'Finished-Goods-Quotations', orientation: 'landscape', exportOptions: exp },
                { extend: 'print',      className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-print"></i> Print',      title: 'Finished Goods Quotations', exportOptions: exp }
            ],
            language: { search: 'Search:', searchPlaceholder: 'Search quotations...', emptyTable: 'No quotations found' }
        });
    }

    $('#fgQuotations').on('click', function () { $('#fgqListModal').modal('show'); });
    $('#fgqListModal').on('shown.bs.modal', function () {
        if (!listDT) { initList(); return; }
        listDT.ajax.reload(null, false);
        listDT.columns.adjust();
    });
    $('#fgqTable tbody').on('click', '.btn-fgq-edit', function () { openEdit(Number($(this).attr('data-id'))); });
    $('#fgqTable tbody').on('click', '.btn-fgq-view', function () {
        if (pvLoading) { return; }
        pvLoading = true;
        farmPost({ action: 'fgquoteget', id: Number($(this).attr('data-id')) }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            PVBACK = '#fgqListModal';
            renderPurchaseView(res.data);
            gotoModal('#purchaseViewModal');
        }).always(function () { pvLoading = false; });
    });
    window.fgqView = {
        edit: openEdit,
        del: function (id, customer) {
            del = { id: id, back: '#fgqListModal', busy: false };
            $('#fqNo').text('#' + id);
            $('#fqCustomer').text(customer || '');
            gotoModal('#fgqDeleteModal');
        }
    };
    $('#fgqTable tbody').on('click', '.btn-fgq-del', function () {
        var d = listDT.row($(this).closest('tr')).data();
        del = { id: Number(d.id), back: '#fgqListModal', busy: false };
        $('#fqNo').text('#' + d.id);
        $('#fqCustomer').text(d.customername || '');
        gotoModal('#fgqDeleteModal');
    });
    $('#fgqDeleteModal').on('hidden.bs.modal', function () {
        if (navigating) { return; }
        var t = del.back;
        del.id = 0;
        if (t) { $(t).modal('show'); }
    });
    $('#btnConfirmFgqDelete').on('click', function () {
        if (del.busy || !del.id) { return; }
        del.busy = true;
        var $btn = $(this).prop('disabled', true);
        farmPost({ action: 'fgquotedelete', id: del.id }).done(function (res) {
            if (res.success) { toastr.success(res.message); if (listDT) { listDT.ajax.reload(null, false); } } else { toastr.error(res.message); }
            $('#fgqDeleteModal').modal('hide');
        }).fail(function () {
            $('#fgqDeleteModal').modal('hide');
        }).always(function () { del.busy = false; $btn.prop('disabled', false); });
    });
})();

/* ===================== Finished Goods: adjustments (list, new, edit, delete) ===================== */
(function () {
    'use strict';
    var editId = 0, back = '', opening = false, seq = 0, info = null, listDT = null, del = { id: 0, back: '', busy: false };

    function typeCls(t) { return t === 'Increase' ? 'adj-inc' : 'adj-dec'; }
    function r2(v) { return Math.round((v + 1e-9) * 100) / 100; }

    function actions(row) {
        var n = Number(row.id);
        return '<button type="button" class="btn btn-secondary act-btn btn-fga-edit" data-id="' + n + '" title="Edit adjustment" aria-label="Edit adjustment #' + n + '"><i class="fas fa-edit" aria-hidden="true"></i></button>' +
               '<button type="button" class="btn btn-danger act-btn btn-fga-del" data-id="' + n + '" title="Delete adjustment" aria-label="Delete adjustment #' + n + '"><i class="fas fa-trash" aria-hidden="true"></i></button>';
    }
    function initList() {
        var exp = { columns: [0, 1, 2, 3, 4, 5, 6, 7], orthogonal: 'export' };
        listDT = $('#fgaTable').DataTable({
            ajax: {
                url: 'farms.php', type: 'POST',
                data: function (d) { d.action = 'fgadjslist'; d.csrf_token = CSRF; },
                cache: false, dataSrc: 'data',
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
                { data: null, orderable: false, searchable: false, className: 'text-center text-nowrap', render: function (d, type, row) { return actions(row); } }
            ],
            order: [[0, 'desc']],
            pageLength: 10,
            lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
            dom: "<'dt-top'<'dt-len'l><'dt-btns'B><'dt-find'f>>" + "<'table-scroll'tr>" + "<'row mt-2'<'col-md-5'i><'col-md-7'p>>",
            buttons: [
                { extend: 'copyHtml5',  className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-copy"></i> Copy',        title: 'Finished Goods Adjustments', exportOptions: exp },
                { extend: 'csvHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-csv"></i> CSV',     filename: 'Finished-Goods-Adjustments', exportOptions: exp },
                { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', title: 'Finished Goods Adjustments', filename: 'Finished-Goods-Adjustments', exportOptions: exp },
                { extend: 'pdfHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF',     title: 'Finished Goods Adjustments', filename: 'Finished-Goods-Adjustments', orientation: 'landscape', exportOptions: exp },
                { extend: 'print',      className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-print"></i> Print',      title: 'Finished Goods Adjustments', exportOptions: exp }
            ],
            language: { search: 'Search:', searchPlaceholder: 'Search adjustments...', emptyTable: 'No adjustments found' }
        });
    }

    $('#fgAdjustments').on('click', function () { $('#fgaListModal').modal('show'); });
    $('#fgaListModal').on('shown.bs.modal', function () {
        if (!listDT) { initList(); return; }
        listDT.ajax.reload(null, false);
        listDT.columns.adjust();
    });
    $('#fgaNew').on('click', function () { openNew('#fgaListModal'); });
    $('#fgaTable tbody').on('click', '.btn-fga-edit', function () { openEdit(Number($(this).attr('data-id')), '#fgaListModal'); });
    $('#fgaTable tbody').on('click', '.btn-fga-del', function () {
        var d = listDT.row($(this).closest('tr')).data();
        del = { id: Number(d.id), back: '#fgaListModal', busy: false };
        $('#faNo').text('#' + d.id);
        $('#faName').text(d.name + ' ' + d.adjustmenttype + ' ' + d.quantity + ' ' + d.unit);
        gotoModal('#fgaDeleteModal');
    });

    /* ---------- Form ---------- */
    function setCounter(keep) {
        var t = $('#fga-type').val(), $s = $('#fga-counter'), cur = keep == null ? $s.val() : keep;
        $s.empty().append(new Option(t === 'Decrease' ? 'Select loss account' : (t === 'Increase' ? 'Select gain account' : 'Select type first'), ''));
        $.each(ADJ.accounts[t] || [], function (i, a) { $s.append(new Option(a.name, a.id)); });
        $s.val(cur == null || cur === 0 || cur === '0' ? '' : String(cur));
        if ($s.val() === null) { $s.val(''); }
        $('#fga-counter-label').text(t === 'Decrease' ? 'Loss Account (Expense)' : (t === 'Increase' ? 'Gain Account (Revenue)' : 'Gain / Loss Account'));
        $('#fga-inv-badge').prop('hidden', !t).text(t === 'Increase' ? 'Debit' : 'Credit').toggleClass('rmp-dr', t === 'Increase').toggleClass('rmp-cr', t === 'Decrease');
        $('#fga-counter-badge').prop('hidden', !t).text(t === 'Increase' ? 'Credit' : 'Debit').toggleClass('rmp-cr', t === 'Increase').toggleClass('rmp-dr', t === 'Decrease');
    }

    function recalc() {
        var t = $('#fga-type').val(), q = parseFloat($('#fga-quantity').val()) || 0, total = 0;
        if (t === 'Decrease') {
            if (info && info.qty > 0 && q > 0) {
                total = Math.abs(q - info.qty) < 0.00005 ? info.cost : q * info.cost / info.qty;
                total = r2(Math.max(0, total));
                $('#fga-cost').val(r2(total / q).toFixed(2));
            } else {
                $('#fga-cost').val(info ? info.avg.toFixed(2) : '0.00');
            }
        } else {
            total = r2(q * (parseFloat($('#fga-cost').val()) || 0));
        }
        $('#fga-total').val(total.toFixed(2));
        render();
    }

    function render() {
        var t = $('#fga-type').val(), total = Math.round((parseFloat($('#fga-total').val()) || 0) * 100);
        var inv = $('#fga-inventory')[0], ctr = $('#fga-counter')[0], $b = $('#fgaJournal').empty(), dr = 0, cr = 0;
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
        $('#fga-dr-total').text((dr / 100).toFixed(2));
        $('#fga-cr-total').text((cr / 100).toFixed(2));
    }

    function loadInfo() {
        var g = $('#fga-good').val(), my = ++seq, $box = $('#fgaInfo');
        info = null;
        if (!g) {
            $box.prop('hidden', true).empty();
            $('#fga-unit').text('unit');
            recalc();
            return $.Deferred().resolve().promise();
        }
        return farmPost({ action: 'fgadjinfo', finishedgoodid: g, id: editId }).done(function (res) {
            if (my !== seq) { return; }
            if (!res.success) { $box.prop('hidden', false).text(res.message); return; }
            var d = res.data;
            info = { qty: parseFloat(d.qty) || 0, cost: parseFloat(d.cost) || 0, avg: parseFloat(d.avg) || 0, unit: d.unit };
            $('#fga-unit').text(d.unit || 'unit');
            $box.prop('hidden', false).empty();
            $.each([['Available quantity', d.qtytext + ' ' + d.unit], ['Average cost', fmMoney(d.avg) + ' per ' + d.unit], ['Stock value', fmMoney(d.cost)]], function (i, r) {
                $box.append($('<span class="rmp-balline">').text(r[0] + ': ').append($('<strong>').text(r[1])));
            });
            recalc();
        });
    }

    function syncCost() { $('#fga-cost').prop('readonly', $('#fga-type').val() === 'Decrease'); }

    $('#fga-good').on('change', loadInfo);
    $('#fga-type').on('change', function () {
        if ($(this).val() === 'Increase' && $('#fga-cost').prop('readonly')) { $('#fga-cost').val('0.00'); }
        syncCost();
        setCounter('');
        recalc();
    });
    $('#fga-quantity, #fga-cost').on('input change', recalc);
    $('#fga-inventory, #fga-counter').on('change', render);
    $('#form-fga').on('input change', '.form-control', function () { $(this).removeClass('is-invalid'); });

    function resetForm() {
        seq++;
        info = null;
        $('#form-fga')[0].reset();
        $('#form-fga .is-invalid').removeClass('is-invalid');
        $('#fgaInfo').prop('hidden', true).empty();
        $('#fga-unit').text('unit');
        $('#fga-cost').prop('readonly', false).val('0.00');
        setCounter('');
    }

    function openNew(b) {
        editId = 0; back = b || '';
        resetForm();
        $('#modalTitle-fga').text('New Finished Goods Adjustment');
        $('#fga-date').val(rmpToday());
        var o = $('#fga-inventory option').filter(function () { return this.value; });
        if (o.length === 1) { $('#fga-inventory').val(o.val()); }
        recalc();
        gotoModal('#modal-fga');
    }

    function openEdit(id, b) {
        if (opening) { return; }
        opening = true;
        farmPost({ action: 'fgadjget', id: id }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            var a = res.data;
            editId = id; back = b || '';
            resetForm();
            $('#modalTitle-fga').text('Edit Finished Goods Adjustment #' + id);
            rmpSet($('#fga-good'), a.finishedgoodid);
            $('#fga-type').val(a.adjustmenttype);
            syncCost();
            setCounter(a.counteraccountid);
            $('#fga-date').val(a.adjustmentdate);
            $('#fga-quantity').val(a.quantity);
            $('#fga-cost').val(a.costeach);
            $('#fga-reason').val(a.reason);
            $('#fga-note').val(a.note);
            rmpSet($('#fga-inventory'), a.inventoryaccountid);
            recalc();
            loadInfo();
            gotoModal('#modal-fga');
        }).always(function () { opening = false; });
    }

    $('#modal-fga').on('hidden.bs.modal', function () {
        if (navigating) { return; }
        var b = back;
        back = '';
        if (b) { $(b).modal('show'); }
    });

    /* ---------- Save ---------- */
    $('#form-fga').on('submit', function (e) {
        e.preventDefault();
        var ok = true, first = null, t = $('#fga-type').val();
        function bad($el) { $el.addClass('is-invalid'); if (!first) { first = $el; } ok = false; }
        $(this).find('.is-invalid').removeClass('is-invalid');

        if ($('#fga-good').val() === '')  { bad($('#fga-good')); }
        if (t === '')                     { bad($('#fga-type')); }
        if ($('#fga-date').val() === '')  { bad($('#fga-date')); }
        if (!(parseFloat($('#fga-quantity').val()) > 0)) { bad($('#fga-quantity')); }
        if (t === 'Increase') {
            var c = parseFloat($('#fga-cost').val());
            if (isNaN(c) || c < 0) { bad($('#fga-cost')); }
        }
        if ($.trim($('#fga-reason').val()) === '') { bad($('#fga-reason')); }
        if ($('#fga-inventory').val() === '')      { bad($('#fga-inventory')); }
        if ($('#fga-counter').val() === '')        { bad($('#fga-counter')); }
        if (t === 'Decrease' && info && (parseFloat($('#fga-quantity').val()) || 0) - info.qty > 0.00005) {
            bad($('#fga-quantity'));
            toastr.warning('Not enough stock: only ' + info.qty + ' ' + info.unit + ' available.');
        }
        if (!ok) { first.trigger('focus'); toastr.warning('Please correct the highlighted fields.'); return; }

        var $btn = $('#fgaSubmit').prop('disabled', true);
        farmPost({
            action: 'fgadjsave', id: editId, finishedgoodid: $('#fga-good').val(), adjustmenttype: t,
            quantity: $('#fga-quantity').val(), costeach: $('#fga-cost').val(), adjustmentdate: $('#fga-date').val(),
            reason: $.trim($('#fga-reason').val()), note: $.trim($('#fga-note').val()),
            inventoryaccountid: $('#fga-inventory').val(), counteraccountid: $('#fga-counter').val()
        }).done(function (res) {
            if (!res.success) {
                if (res.field && $('#' + res.field).length) { $('#' + res.field).addClass('is-invalid').trigger('focus'); }
                toastr.error(res.message);
                return;
            }
            toastr.success(res.message);
            back = '';
            $('#modal-fga').modal('hide');
            farmReload();
        }).always(function () { $btn.prop('disabled', false); });
    });

    /* ---------- Delete ---------- */
    $('#fgaDeleteModal').on('hidden.bs.modal', function () {
        if (navigating) { return; }
        var t = del.back;
        del.id = 0;
        if (t) { $(t).modal('show'); }
    });
    $('#btnConfirmFgaDelete').on('click', function () {
        if (del.busy || !del.id) { return; }
        del.busy = true;
        var $btn = $(this).prop('disabled', true), ok = false;
        farmPost({ action: 'fgadjdelete', id: del.id }).done(function (res) {
            if (res.success) { ok = true; toastr.success(res.message); } else { toastr.error(res.message); }
            $('#fgaDeleteModal').modal('hide');
            if (ok) { farmReload(); }
        }).fail(function () {
            $('#fgaDeleteModal').modal('hide');
        }).always(function () { del.busy = false; $btn.prop('disabled', false); });
    });

    render();
})();
</script>
<style nonce="<?= $n ?>">
.pl-tools { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 14px; margin-top: 6px; }
.pl-tools .custom-control-label { font-weight: 400; font-size: 13px; }
.pl-list { max-height: 220px; overflow-y: auto; border: 1px solid var(--line); background: #fff; margin-bottom: 8px; }
.pl-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding: 6px 10px; border-bottom: 1px solid var(--line); }
.pl-row:last-child { border-bottom: 0; }
.pl-name { flex: 1 1 auto; min-width: 0; overflow-wrap: anywhere; font-weight: 500; color: var(--heading); }
.pl-empty { padding: 8px 10px; font-size: 13px; color: var(--muted); }
.pl-star { width: 28px; height: 28px; padding: 0; display: inline-flex; align-items: center; justify-content: center; font-size: 13px; background: #fff; border: 1px solid var(--line); color: var(--muted); }
.pl-star:hover { background: #fff; color: var(--warning); border-color: var(--warning); }
.pl-star.on { color: var(--warning); border-color: var(--warning); }
.pl-def { display: inline-flex; align-items: center; gap: 4px; margin: 0; font-size: 13px; font-weight: 400; white-space: nowrap; }
.pl-ok { margin-top: 4px; font-size: 13px; font-weight: 500; color: var(--brand-accent-dark); }
.pl-ok:empty { margin-top: 0; }
</style>
<script nonce="<?= $n ?>">
/* ===== Payment list: Show all, My list (stars), Default (administrator). Saved in the database. ===== */
(function () {
    'use strict';
    var ACC = PAYCFG.accounts || [], ADMIN = Number(PAYCFG.admin) === 1, showAll = false, busy = false;
    var FORMS = {
        rmp: { sel: '#rmp-paidfrom',   modal: '#modal-rmp' },
        fgp: { sel: '#fgp-paidfrom',   modal: '#modal-fgp' },
        fgs: { sel: '#fgs-receivedin', modal: '#modal-fgs' }
    };

    function on1(v) { return Number(v) === 1; }
    function kindOf(el) {
        var id = $(el).closest('.modal').attr('id');
        return id === 'modal-rmp' ? 'rmp' : (id === 'modal-fgp' ? 'fgp' : 'fgs');
    }
    function find(id) {
        var r = null;
        $.each(ACC, function (i, a) { if (Number(a.id) === id) { r = a; } });
        return r;
    }

    /* Rule: my stars override the default; no stars = the default; nothing set = all accounts */
    function listed() {
        var hasStar = false, hasDef = false;
        $.each(ACC, function (i, a) { if (on1(a.star)) { hasStar = true; } if (on1(a.isdefault)) { hasDef = true; } });
        var key = hasStar ? 'star' : (hasDef ? 'isdefault' : '');
        return $.grep(ACC, function (a) { return !key || on1(a[key]); });
    }
    // keepId = the account selected right now (never removed from under the user)
    function pick(keepId) {
        var ids = {};
        $.each(listed(), function (i, a) { ids[a.id] = true; });
        return $.grep(ACC, function (a) { return showAll || ids[a.id] || (keepId && String(a.id) === String(keepId)); });
    }

    function rebuild(k) {
        var $s = $(FORMS[k].sel), cur = String($s.val() || ''), h = '<option value="">Select account</option>';
        $.each(pick(cur), function (i, a) { h += '<option value="' + Number(a.id) + '">' + esc(a.name) + '</option>'; });
        $s.html(h).val(cur);
        if ($s.val() === null) { $s.val(''); }
    }
    function rebuildAll() { $.each(FORMS, function (k) { rebuild(k); }); }

    function modeText() {
        var s = 0, d = 0;
        $.each(ACC, function (i, a) { if (on1(a.star)) { s++; } if (on1(a.isdefault)) { d++; } });
        var t = s ? 'Using your own list (' + s + ' starred). It overrides the default list.'
                  : (d ? 'Using the default list set by the administrator. Star accounts to make your own list.'
                       : 'No list is set yet, so every account is shown. Star accounts to make your own list.');
        return t + (ADMIN ? ' As administrator, tick Default to set the list for every user.' : '');
    }

    function render(k, msg) {
        var $p = $(FORMS[k].modal).find('.pl-panel'), h = '';
        if (!ACC.length) { h = '<div class="pl-empty">No accounts found.</div>'; }
        $.each(ACC, function (i, a) {
            var id = Number(a.id), on = on1(a.star);
            h += '<div class="pl-row" data-id="' + id + '">' +
                 '<button type="button" class="btn pl-star' + (on ? ' on' : '') + '" aria-pressed="' + (on ? 'true' : 'false') + '" title="' + (on ? 'Remove from my list' : 'Add to my list') + '" ' +
                 'aria-label="' + esc((on ? 'Remove ' : 'Add ') + a.name + (on ? ' from' : ' to') + ' my list') + '"><i class="' + (on ? 'fas' : 'far') + ' fa-star" aria-hidden="true"></i></button>' +
                 '<span class="pl-name">' + esc(a.name) + '</span>' +
                 (ADMIN ? '<label class="pl-def"><input type="checkbox" class="pl-defchk"' + (on1(a.isdefault) ? ' checked' : '') + '> Default</label>' : '') +
                 '</div>';
        });
        $p.find('.pl-list').html(h);
        $p.find('.pl-mode').text(modeText());
        $p.find('.pl-ok').text(msg || '');
    }
    function refresh(k, msg) { render(k, msg); rebuildAll(); }

    /* ---------- Controls under each select ---------- */
    function tools(p) {
        return '<div class="pl-tools">' +
            '<div class="custom-control custom-checkbox"><input type="checkbox" class="custom-control-input pl-all" id="' + p + 'PayAll">' +
            '<label class="custom-control-label" for="' + p + 'PayAll">Show all</label></div>' +
            '<button type="button" class="btn btn-secondary btn-sm pl-manage" aria-expanded="false"><i class="far fa-star mr-1" aria-hidden="true"></i> My list</button>' +
            '</div>' +
            '<div class="rmp-panel pl-panel" role="group" hidden>' +
            '<div class="rmp-panel-title">Payment list</div>' +
            '<div class="helper-line pl-mode" aria-live="polite"></div>' +
            '<div class="pl-list"></div>' +
            '<div class="pl-ok" role="status" aria-live="polite"></div>' +
            '<button type="button" class="btn btn-secondary btn-sm pl-reset">Use default list</button> ' +
            '<button type="button" class="btn btn-secondary btn-sm pl-close">Close</button></div>';
    }
    $.each(FORMS, function (k, f) { $(f.sel).closest('.form-group').append(tools(k)); });

    /* An edited record may use an account that is not in the list: keep it selectable */
    var prevSet = rmpSet;
    rmpSet = function ($el, v) {
        var a = $el.is('#rmp-paidfrom, #fgp-paidfrom, #fgs-receivedin') ? find(Number(v)) : null;
        if (a && !$el.find('option[value="' + Number(a.id) + '"]').length) { $el.append(new Option(a.name, a.id)); }
        return prevSet($el, v);
    };

    /* ---------- Events ---------- */
    $(document).on('change', '.pl-all', function () {
        showAll = this.checked;
        $('.pl-all').prop('checked', showAll);
        rebuildAll();
    });
    $(document).on('click', '.pl-manage', function () {
        var k = kindOf(this), $p = $(FORMS[k].modal).find('.pl-panel'), open = $p.prop('hidden');
        if (open) { render(k); }
        $p.prop('hidden', !open);
        $(this).attr('aria-expanded', open ? 'true' : 'false');
    });
    $(document).on('click', '.pl-close', function () {
        var k = kindOf(this);
        $(FORMS[k].modal).find('.pl-panel').prop('hidden', true);
        $(FORMS[k].modal).find('.pl-manage').attr('aria-expanded', 'false').trigger('focus');
    });
    $(document).on('click', '.pl-star', function () {
        if (busy) { return; }
        var k = kindOf(this), id = Number($(this).closest('.pl-row').attr('data-id')), a = find(id);
        if (!a) { return; }
        var on = !on1(a.star);
        busy = true;
        $(this).prop('disabled', true);
        farmPost({ action: 'paylistset', scope: 'me', accountid: id, on: on ? 1 : 0 }).done(function (res) {
            if (!res.success) { toastr.error(res.message); render(k); return; }
            a.star = on ? 1 : 0;
            refresh(k, a.name + (on ? ' added to' : ' removed from') + ' your list.');
            $(FORMS[k].modal).find('.pl-row[data-id="' + id + '"] .pl-star').trigger('focus');
        }).fail(function () { render(k); }).always(function () { busy = false; });
    });
    $(document).on('change', '.pl-defchk', function () {
        if (busy) { return; }
        var k = kindOf(this), id = Number($(this).closest('.pl-row').attr('data-id')), a = find(id), on = this.checked;
        if (!a) { return; }
        busy = true;
        farmPost({ action: 'paylistset', scope: 'default', accountid: id, on: on ? 1 : 0 }).done(function (res) {
            if (!res.success) { toastr.error(res.message); render(k); return; }
            a.isdefault = on ? 1 : 0;
            refresh(k, 'Default list saved for every user.');
        }).fail(function () { render(k); }).always(function () { busy = false; });
    });
    $(document).on('click', '.pl-reset', function () {
        if (busy) { return; }
        var k = kindOf(this);
        busy = true;
        farmPost({ action: 'paylistreset' }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            $.each(ACC, function (i, a) { a.star = 0; });
            refresh(k, res.message);
        }).always(function () { busy = false; });
    });

    /* Every time one of the three modals opens: panel closed, list applied, current value kept */
    $('#modal-rmp, #modal-fgp, #modal-fgs').on('show.bs.modal', function () {
        var k = kindOf(this);
        $(this).find('.pl-panel').prop('hidden', true);
        $(this).find('.pl-manage').attr('aria-expanded', 'false');
        $(this).find('.pl-all').prop('checked', showAll);
        rebuild(k);
    });

    rebuildAll();
})();
</script>
<style nonce="<?= $n ?>">
.acc-bal { margin-top: 4px; font-size: 13px; color: var(--muted); }
.acc-bal.low { color: var(--danger); font-weight: 600; }
</style>
<script nonce="<?= $n ?>">
/* ===== Available balance under the Paid From selects (information and warning only) ===== */
(function () {
    'use strict';
    var PAIRS = [
        { sel: '#rmp-paidfrom', paid: '#rmp-paid' },
        { sel: '#fgp-paidfrom', paid: '#fgp-paid' },
        { sel: '#wc-paidfrom',  paid: '#wc-paid' }
    ];
    var BAL = {};
    $.each(PAYCFG.accounts || [], function (i, a) { BAL[String(a.id)] = { c: Math.round((parseFloat(a.balance) || 0) * 100), n: a.name }; });

    function usd(c) {
        return (c < 0 ? '-' : '') + '$' + (Math.abs(c) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    $.each(PAIRS, function (i, p) {
        $(p.sel).after('<div class="acc-bal" aria-live="polite"></div>');
    });

    function update() {
        $.each(PAIRS, function (i, p) {
            var $box = $(p.sel).next('.acc-bal'), b = BAL[String($(p.sel).val() || '')];
            if (!b) { $box.text('').removeClass('low'); return; }
            var paid = Math.round((parseFloat($(p.paid).val()) || 0) * 100);
            if (paid > b.c) {
                $box.addClass('low').text('Available balance: ' + usd(b.c) + '. The paid amount (' + usd(paid) + ') is more than the balance.');
            } else {
                $box.removeClass('low').text('Available balance: ' + usd(b.c));
            }
        });
    }
    function later() { setTimeout(update, 0); }

    $.each(PAIRS, function (i, p) {
        $(document).on('change', p.sel, update);
        $(document).on('input change', p.paid, update);
    });
    // After Show all, a star, Default, Use default list, or a form fill / edit
    $(document).on('click change', '.pl-all, .pl-star, .pl-defchk, .pl-reset, #rmpAddLine, #fgpAddLine', later);
    $('#modal-rmp, #modal-fgp, #wbCostPanel').on('show.bs.modal shown.bs.modal', later);
    $('#wbCostAdd').on('click', later);
    $('#form-rmp, #form-fgp').on('input change', later);

    // A value set by code (edit mode) also refreshes the balance
    var prevSet2 = rmpSet;
    rmpSet = function ($el, v) {
        var r = prevSet2($el, v);
        later();
        return r;
    };

    update();
})();
</script>
<script nonce="<?= $n ?>">
/* ===================== Move Items: farm item <-> Product ===================== */
(function () {
    'use strict';
    var MV = null, opening = false, busy = false, editing = null, listDT = null;

    function num(v) { return parseFloat(v) || 0; }
    function r2(v) { return Math.round((v + 1e-9) * 100) / 100; }
    function isFg() { return $('#mv-kind').val() === 'FinishedGood'; }
    function toProduct() { return $('#mv-direction').val() === 'ToProduct'; }
    function list() { return MV ? MV[isFg() ? 'fg' : 'rm'] : []; }
    function find(arr, id) {
        var r = null;
        $.each(arr, function (i, a) { if (String(a.id) === String(id)) { r = a; } });
        return r;
    }
    function opts(arr, ph) {
        var h = '<option value="">' + esc(ph) + '</option>';
        $.each(arr, function (i, a) { h += '<option value="' + Number(a.id) + '">' + esc(a.name) + '</option>'; });
        return h;
    }
    function setOnly($s) {
        var o = $s.find('option').filter(function () { return this.value; });
        $s.val(o.length === 1 ? o.val() : '');
    }

    $('#mv-item, #mv-product').select2({ theme: 'bootstrap4', width: '100%', dropdownParent: $('#modal-mv'), language: { noResults: function () { return 'No results found'; } } });

    function fillLists() {
        var keepItem = $('#mv-item').val(), keepProd = $('#mv-product').val();
        $('#mv-item-label').text(isFg() ? 'Finished Good' : 'Raw Material');
        $('#mv-item').html(opts(list(), isFg() ? 'Select finished good' : 'Select raw material')).val(keepItem);
        if ($('#mv-item').val() === null) { $('#mv-item').val(''); }
        $('#mv-product').html(opts(MV.products, 'Select product')).val(keepProd);
        if ($('#mv-product').val() === null) { $('#mv-product').val(''); }
        var keepF = $('#mv-farmacc').val(), keepP = $('#mv-prodacc').val();
        $('#mv-farmacc').html(opts(MV.acc[isFg() ? 'fg' : 'rm'], 'Select account')).val(keepF);
        $('#mv-prodacc').html(opts(MV.acc.product, 'Select account')).val(keepP);
        if ($('#mv-farmacc').val() === null || $('#mv-farmacc').val() === '') { setOnly($('#mv-farmacc')); }
        if ($('#mv-prodacc').val() === null || $('#mv-prodacc').val() === '') { setOnly($('#mv-prodacc')); }
        $('#mv-item, #mv-product').trigger('change.select2');
    }

    function update() {
        if (!MV) { return; }
        var it = find(list(), $('#mv-item').val()), p = find(MV.products, $('#mv-product').val()), to = toProduct();
        var q = $.trim($('#mv-quantity').val()), qn = /^\d{1,7}$/.test(q) ? parseInt(q, 10) : 0;
        var $box = $('#mvInfo').empty(), cost = 0, total = 0, over = '';

        $('#mv-farm-badge').text(to ? 'Credit' : 'Debit').removeClass('rmp-dr rmp-cr').addClass(to ? 'rmp-cr' : 'rmp-dr');
        $('#mv-prod-badge').text(to ? 'Debit' : 'Credit').removeClass('rmp-dr rmp-cr').addClass(to ? 'rmp-dr' : 'rmp-cr');
        $('#mv-unit').text((to ? (it && it.unit) : (p && p.unit)) || 'unit');

        if (it) {
            var iq = num(it.qty), ic = num(it.cost), avg = iq > 0 ? ic / iq : 0;
            $box.append($('<span class="rmp-balline">').text((isFg() ? 'Finished good' : 'Raw material') + ' on hand: ').append($('<strong>').text(it.qty.replace(/\.?0+$/, '') + ' ' + it.unit + ' (average cost ' + fmMoney(avg) + ')')));
        }
        if (p) {
            $box.append($('<span class="rmp-balline">').text('Product on hand: ').append($('<strong>').text(p.qty + ' ' + p.unit + ' (unit cost ' + fmMoney(p.cost) + ')')));
        }
        $box.prop('hidden', !(it || p));

        if (qn > 0) {
            if (to && it) {
                var iq2 = num(it.qty), ic2 = num(it.cost);
                total = iq2 > 0 ? (Math.abs(qn - iq2) < 0.00005 ? ic2 : qn * ic2 / iq2) : 0;
                total = r2(Math.max(0, total)); cost = r2(total / qn);
                if (qn - iq2 > 0.00005) { over = 'Not enough stock: only ' + it.qty.replace(/\.?0+$/, '') + ' ' + it.unit + ' available.'; }
            } else if (!to && p) {
                cost = num(p.cost); total = r2(qn * cost);
                if (qn > parseInt(p.qty, 10)) { over = 'Not enough stock: only ' + p.qty + ' ' + p.unit + ' available in Products.'; }
            }
        }
        $('#mv-cost').val(cost.toFixed(2));
        $('#mv-total').val(total.toFixed(2));
        $('#mv-quantity').toggleClass('is-invalid', over !== '').siblings('.invalid-feedback, .input-group-append').end().closest('.form-group').find('.invalid-feedback').first().text(over || 'Quantity must be a whole number above 0.');
        $('#mvSubmit').prop('disabled', busy || over !== '');
        $('#mvHelp').text(it && p ? '1 ' + it.unit + ' of the farm item = 1 ' + p.unit + ' of the product. ' + (to ? 'Journal: Debit product inventory, Credit farm inventory' : 'Journal: Debit farm inventory, Credit product inventory') + ' ' + fmMoney(total) + '.' : '');
    }

    function open() {
        if (opening) { return; }
        opening = true;
        farmPost({ action: 'itemmovelookups' }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            MV = res.data;
            $('#form-mv')[0].reset();
            $('#form-mv .is-invalid').removeClass('is-invalid');
            $('#mv-kind').val($('#tab-fg').hasClass('active') ? 'FinishedGood' : 'RawMaterial');
            $('#mv-item, #mv-product, #mv-farmacc, #mv-prodacc').empty();
            fillLists();
            $('#mv-date').val(rmpToday());
            update();
            $('#modalTitle-mv').text(editing ? 'Edit Move #' + editing.id : 'Move Items');
            if (editing && !applyEdit()) { return; }
            setMode();
            gotoModal('#modal-mv');
        }).always(function () { opening = false; });
    }
    $('#rmMove, #fgMove').on('click', function () { editing = null; open(); });

    // While editing, show stock as it was without this move
    function applyEdit() {
        var e = editing, to = e.direction === 'ToProduct', sign = to ? 1 : -1;
        var it = find(MV[e.kind === 'FinishedGood' ? 'fg' : 'rm'], e.itemid), p = find(MV.products, e.productid);
        if (it) {
            it.qty = (num(it.qty) + sign * e.quantity).toFixed(4);
            it.cost = (num(it.cost) + sign * num(e.totalcost)).toFixed(2);
        }
        if (p) {
            var pq = num(p.qty), nq = pq - sign * e.quantity;
            if (nq < 0) { toastr.error('Some of these units are already used. Make a Move in the opposite direction instead.'); return false; }
            if (nq > 0) { p.cost = Math.max(0, (pq * num(p.cost) - sign * num(e.totalcost)) / nq).toFixed(2); }
            p.qty = String(nq);
        }
        $('#mv-direction').val(e.direction);
        $('#mv-kind').val(e.kind);
        $('#mv-item, #mv-product, #mv-farmacc, #mv-prodacc').val('');
        fillLists();
        $('#mv-item').val(e.itemid);
        $('#mv-product').val(e.productid);
        $('#mv-farmacc').val(e.farmaccountid);
        $('#mv-prodacc').val(e.productaccountid);
        $('#mv-item, #mv-product').trigger('change.select2');
        $('#mv-quantity').val(e.quantity);
        $('#mv-date').val(e.moveddate);
        $('#mv-note').val(e.note);
        update();
        return true;
    }

    function txt(d, type) { return type === 'display' ? esc(d) : d; }
    function money(d, type) { return type === 'display' ? fmMoney(d) : d; }
    function initList() {
        listDT = $('#mvTable').DataTable({
            ajax: {
                url: 'farms.php', type: 'POST',
                data: function (d) { d.action = 'itemmoveslist'; d.csrf_token = CSRF; },
                cache: false, dataSrc: 'data',
                error: function (xhr) { toastr.error('The move history could not be loaded (HTTP ' + (xhr && xhr.status) + ').'); }
            },
            columns: [
                { data: 'id' },
                { data: 'moveddate', className: 'text-nowrap' },
                { data: 'direction', render: function (d) { return d === 'ToProduct' ? 'Farm to Product' : 'Product to Farm'; } },
                { data: 'itemname', render: txt },
                { data: 'productname', render: txt },
                { data: 'quantity', className: 'text-right' },
                { data: 'costeach', className: 'text-right', render: money },
                { data: 'totalcost', className: 'text-right', render: money },
                { data: 'id', orderable: false, searchable: false, className: 'text-center text-nowrap', render: function (d) {
                    var n = Number(d);
                    return '<button type="button" class="btn btn-primary act-btn mv-edit" title="Edit" aria-label="Edit move #' + n + '"><i class="fas fa-edit" aria-hidden="true"></i></button> ' +
                           '<button type="button" class="btn btn-danger act-btn mv-del" title="Delete" aria-label="Delete move #' + n + '"><i class="fas fa-trash" aria-hidden="true"></i></button>';
                } }
            ],
            order: [[1, 'desc'], [0, 'desc']],
            pageLength: 10,
            language: { search: 'Search:', emptyTable: 'No moves found' }
        });
    }

    function lineRows() { return $('#mvLines tr'); }
    function select2In($s) {
        $s.select2({ theme: 'bootstrap4', width: '100%', dropdownParent: $('#modal-mv') });
    }
    function fillLine($tr) {
        var $i = $tr.find('.mvl-item'), $p = $tr.find('.mvl-prod'), i = $i.val(), p = $p.val();
        $i.html(opts(list(), isFg() ? 'Select finished good' : 'Select raw material')).val(i || '');
        $p.html(opts(MV.products, 'Select product')).val(p || '');
        $i.add($p).trigger('change.select2');
    }
    function addLine() {
        var $tr = $('<tr>' +
            '<td><select class="form-control mvl-item" aria-label="Farm item"></select></td>' +
            '<td><select class="form-control mvl-prod" aria-label="Product"></select></td>' +
            '<td><div class="input-group"><input type="number" class="form-control mvl-qty" min="1" max="9999999" step="1" inputmode="numeric" aria-label="Quantity"><div class="input-group-append"><span class="input-group-text mvl-unit">unit</span></div></div></td>' +
            '<td class="text-right align-middle mvl-cost">$0.00</td>' +
            '<td class="text-right align-middle mvl-total">$0.00</td>' +
            '<td class="text-center align-middle"><button type="button" class="btn btn-danger btn-sm mvl-del" aria-label="Remove line">&times;</button></td></tr>');
        $('#mvLines').append($tr);
        select2In($tr.find('.mvl-item'));
        select2In($tr.find('.mvl-prod'));
        fillLine($tr);
    }
    function setMode() {
        var single = !!editing;
        $('#mv-item').closest('.form-row').toggle(single);
        $('#mv-quantity').closest('.form-row').toggle(single);
        $('#mvLinesBox').toggle(!single);
        lineRows().find('select').select2('destroy');
        $('#mvLines').empty();
        $('#mvGrand').text('$0.00');
        $('#mvLineError').text('');
        $('#mvSubmit').prop('disabled', false);
        if (!single) { $('#mvInfo').prop('hidden', true); addLine(); }
    }
    // Lines are calculated in order, so a later line sees the stock left by the lines above it
    function calcLines() {
        if (!MV || editing) { return true; }
        var to = toProduct(), items = {}, prods = {}, grand = 0, error = '';
        lineRows().each(function (n) {
            var $tr = $(this), iid = $tr.find('.mvl-item').val(), pid = $tr.find('.mvl-prod').val();
            var src = find(list(), iid), srcP = find(MV.products, pid), $q = $tr.find('.mvl-qty');
            var it = src ? (items[iid] = items[iid] || { q: num(src.qty), c: num(src.cost) }) : null;
            var p = srcP ? (prods[pid] = prods[pid] || { q: num(srcP.qty), c: num(srcP.cost) }) : null;
            var q = /^\d{1,7}$/.test($q.val()) ? parseInt($q.val(), 10) : 0, cost = 0, total = 0, over = false;
            $tr.find('.mvl-unit').text((to ? (src && src.unit) : (srcP && srcP.unit)) || 'unit');
            if (q > 0 && to && it) {
                over = q - it.q > 0.00005;
                total = it.q > 0 ? r2(Math.max(0, Math.abs(q - it.q) < 0.00005 ? it.c : q * it.c / it.q)) : 0;
                cost = r2(total / q);
            } else if (q > 0 && !to && p) {
                over = q > p.q;
                cost = p.c;
                total = r2(q * cost);
            }
            if (over && !error) { error = 'Line ' + (n + 1) + ': not enough stock.'; }
            $q.css('border-color', over ? '#9d1d22' : '');
            if (!over && q > 0 && it && p) {
                var sign = to ? 1 : -1, pq = p.q + sign * q;
                if (to && pq > 0) { p.c = r2((p.q * p.c + total) / pq); }
                p.q = pq;
                it.q -= sign * q;
                it.c -= sign * total;
            }
            $tr.find('.mvl-cost').text(fmMoney(cost));
            $tr.find('.mvl-total').text(fmMoney(total));
            grand += total;
        });
        $('#mvGrand').text(fmMoney(grand));
        $('#mvLineError').text(error);
        $('#mvHelp').text(to ? 'Journal: Debit product inventory, Credit farm inventory.' : 'Journal: Debit farm inventory, Credit product inventory.');
        return !error;
    }
    function submitLines() {
        if (busy) { return; }
        var lines = [], complete = true;
        $('#form-mv .is-invalid').removeClass('is-invalid');
        $.each(['#mv-date', '#mv-farmacc', '#mv-prodacc'], function (i, sel) {
            if (!$(sel).val()) { $(sel).addClass('is-invalid'); complete = false; }
        });
        lineRows().each(function () {
            var l = { itemid: $(this).find('.mvl-item').val(), productid: $(this).find('.mvl-prod').val(), quantity: $.trim($(this).find('.mvl-qty').val()) };
            if (!l.itemid || !l.productid || !/^\d{1,7}$/.test(l.quantity) || parseInt(l.quantity, 10) <= 0) { complete = false; }
            lines.push(l);
        });
        if (!complete) { toastr.warning('Complete the date, accounts and every line.'); return; }
        if (!calcLines()) { toastr.warning($('#mvLineError').text()); return; }
        busy = true;
        var $btn = $('#mvSubmit').prop('disabled', true);
        farmPost({
            action: 'itemmovesavelines', direction: $('#mv-direction').val(), kind: $('#mv-kind').val(), moveddate: $('#mv-date').val(),
            farmaccountid: $('#mv-farmacc').val(), productaccountid: $('#mv-prodacc').val(), note: $.trim($('#mv-note').val()),
            lines: JSON.stringify(lines)
        }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            toastr.success(res.message);
            $('#modal-mv').modal('hide');
            farmReload();
        }).always(function () { busy = false; $btn.prop('disabled', false); });
    }

    $('#mvAddLine').on('click', function () {
        if (lineRows().length >= 50) { toastr.warning('A maximum of 50 lines is allowed.'); return; }
        addLine();
        calcLines();
    });
    $('#mvLines').on('click', '.mvl-del', function () {
        var $tr = $(this).closest('tr');
        if (lineRows().length === 1) { toastr.warning('At least one line is required.'); return; }
        $tr.find('select').select2('destroy');
        $tr.remove();
        calcLines();
    });
    $('#mvLines').on('input change', 'select, input', calcLines);
    $('#mv-direction').on('change', calcLines);
    $('#mv-kind').on('change', function () {
        lineRows().each(function () { $(this).find('.mvl-item').val(''); fillLine($(this)); });
        calcLines();
    });

    $('#mvHistory').on('click', function () { gotoModal('#mvListModal'); });
    $('#mvListModal').on('shown.bs.modal', function () {
        if (!listDT) { initList(); return; }
        listDT.ajax.reload(null, false);
        listDT.columns.adjust();
    });
    $('#mvTable').on('click', '.mv-edit', function () {
        editing = listDT.row($(this).closest('tr')).data();
        open();
    });
    $('#mvTable').on('click', '.mv-del', function () {
        var d = listDT.row($(this).closest('tr')).data(), $btn = $(this);
        if (!window.confirm('Delete Move #' + d.id + '? Stock on both sides and its journal entry are reversed.')) { return; }
        $btn.prop('disabled', true);
        farmPost({ action: 'itemmovedelete', id: d.id }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            toastr.success(res.message);
            farmReload();
        }).always(function () { $btn.prop('disabled', false); });
    });

    $('#mv-kind').on('change', function () { $('#mv-item, #mv-farmacc').val(''); fillLists(); update(); });
    $('#mv-direction, #mv-item, #mv-product, #mv-farmacc, #mv-prodacc').on('change', update);
    $('#mv-quantity').on('input change', update);
    $('#form-mv').on('input change', '.form-control', function () { $(this).removeClass('is-invalid'); });
    $('#modal-mv').on('shown.bs.modal', function () { $('#mv-item').trigger('focus'); });

    $('#form-mv').on('submit', function (e) {
        e.preventDefault();
        if (busy) { return; }
        if (!editing) { submitLines(); return; }
        var ok = true, first = null, q = $.trim($('#mv-quantity').val());
        function bad($el) { $el.addClass('is-invalid'); if (!first) { first = $el; } ok = false; }
        $(this).find('.is-invalid').removeClass('is-invalid');
        if (!$('#mv-item').val())     { bad($('#mv-item')); }
        if (!$('#mv-product').val())  { bad($('#mv-product')); }
        if (!/^\d{1,7}$/.test(q) || parseInt(q, 10) <= 0) { bad($('#mv-quantity')); }
        if (!$('#mv-date').val())     { bad($('#mv-date')); }
        if (!$('#mv-farmacc').val())  { bad($('#mv-farmacc')); }
        if (!$('#mv-prodacc').val())  { bad($('#mv-prodacc')); }
        if (!ok) { first.trigger('focus'); toastr.warning('Please correct the highlighted fields.'); return; }
        update();
        if ($('#mv-quantity').hasClass('is-invalid')) { $('#mv-quantity').trigger('focus'); return; }

        busy = true;
        var $btn = $('#mvSubmit').prop('disabled', true);
        farmPost({
            action: 'itemmovesave', id: editing ? editing.id : 0, direction: $('#mv-direction').val(), kind: $('#mv-kind').val(), itemid: $('#mv-item').val(),
            productid: $('#mv-product').val(), quantity: q, moveddate: $('#mv-date').val(),
            farmaccountid: $('#mv-farmacc').val(), productaccountid: $('#mv-prodacc').val(), note: $.trim($('#mv-note').val())
        }).done(function (res) {
            if (!res.success) {
                if (res.field && /^mv-/.test(res.field) && $('#' + res.field).length) {
                    var $f = $('#' + res.field).addClass('is-invalid').trigger('focus');
                    $f.closest('.form-group').find('.invalid-feedback').first().text(res.message);
                }
                toastr.error(res.message);
                return;
            }
            toastr.success(res.message);
            $('#modal-mv').modal('hide');
            farmReload();
        }).always(function () { busy = false; $btn.prop('disabled', false); });
    });
})();
</script>
<!-- ===================== Auto-fill Paid Amount with the total (editable) ===================== -->
<script nonce="<?= $n ?>">
(function () {
    'use strict';
    var auto = false;
    var CFG2 = [
        { form: '#form-rmp', paid: '#rmp-paid',     total: '#rmp-total',  title: '#modalTitle-rmp', modal: '#modal-rmp', touched: false },
        { form: '#form-fgp', paid: '#fgp-paid',     total: '#fgp-total',  title: '#modalTitle-fgp', modal: '#modal-fgp', touched: false },
        { form: '#form-fgs', paid: '#fgs-received', total: '#fgs-total',  title: '#modalTitle-fgs', modal: '#modal-fgs', touched: false },
        { form: '#wbCostPanel', paid: '#wc-paid',   total: '#wc-amount',  title: null,              modal: null,         touched: false }
    ];

    function fill(c) {
        if (c.touched || $(c.paid).prop('disabled')) { return; }
        if (c.title && /^Edit/.test($(c.title).text())) { return; }
        var t = parseFloat($(c.total).val());
        var v = (isNaN(t) || t < 0 ? 0 : Math.round(t * 100) / 100).toFixed(2);
        if ($(c.paid).val() === v) { return; }
        auto = true;
        $(c.paid).val(v).trigger('input');      // balance, journal preview and available balance refresh
        auto = false;
    }

    $.each(CFG2, function (i, c) {
        // The user typed in the paid field: keep it from now on
        $(c.paid).on('input', function () { if (!auto) { c.touched = true; } });

        // Any change in the form: run after the existing handlers have recalculated the total
        $(c.form).on('input change click', function (e) {
            if (e.target && '#' + e.target.id === c.paid) { return; }
            setTimeout(function () { fill(c); }, 0);
        });

        if (c.modal) { $(c.modal).on('show.bs.modal', function () { c.touched = false; }); }
    });

    // Work in Process cost panel opens without a modal event
    $('#wbCostAdd').on('click', function () { CFG2[3].touched = false; });
})();
</script>
<script nonce="<?= $n ?>">
/* ===================== Finished Goods: expenses (list, new, edit, delete) ===================== */
(function () {
    'use strict';
    var editId = 0, back = '', opening = false, listDT = null, touched = false, auto = false;
    var del = { id: 0, back: '', busy: false };

    function cents(v) { return Math.round((parseFloat(v) || 0) * 100); }
    function m2(c) { return (c / 100).toFixed(2); }
    function nm(sel, ph) { return sel.value ? sel.options[sel.selectedIndex].text : ph; }

    /* ---------- Journal preview and totals ---------- */
    function render() {
        var $b = $('#fgeJournal').empty(), dr = 0, cr = 0;
        var total = cents($('#fge-amount').val()), paid = cents($('#fge-paid').val()), unpaid = total - paid;
        function row(n, d, c) {
            $b.append($('<tr>').append(
                $('<td>').toggleClass('rmp-credit-name', c > 0).text(n),
                $('<td class="text-right">').text(d > 0 ? m2(d) : ''),
                $('<td class="text-right">').text(c > 0 ? m2(c) : '')
            ));
            dr += d; cr += c;
        }
        if (total <= 0) {
            $b.append($('<tr>').append($('<td colspan="3">').text('Enter the amount to see the entry.')));
        } else if (paid < 0 || unpaid < 0) {
            $b.append($('<tr>').append($('<td colspan="3" class="text-danger">').text('Paid Amount cannot be below 0 or above the Amount.')));
        } else {
            row(nm($('#fge-expense')[0], 'Expense account not selected'), total, 0);
            if (paid > 0)   { row(nm($('#fge-paidfrom')[0], 'Account not selected'), 0, paid); }
            if (unpaid > 0) { row(nm($('#fge-payable')[0], 'Account not selected'), 0, unpaid); }
        }
        $('#fge-dr-total').text(m2(dr));
        $('#fge-cr-total').text(m2(cr));
    }
    function recalc() {
        var a = parseFloat($('#fge-amount').val()) || 0;
        if (!touched) { auto = true; $('#fge-paid').val(a.toFixed(2)); auto = false; }   // paid = amount until the user types in Paid
        var p = parseFloat($('#fge-paid').val()) || 0;
        $('#fge-balance').val((Math.round((a - p) * 100) / 100).toFixed(2));
        render();
    }

    $('#fge-amount').on('input change', recalc);
    $('#fge-paid').on('input change', function () { if (!auto) { touched = true; } recalc(); });
    $('#fge-expense, #fge-paidfrom, #fge-payable').on('change', render);
    $('#form-fge').on('input change', '.form-control', function () { $(this).removeClass('is-invalid'); });

    function resetForm() {
        touched = false;
        $('#form-fge')[0].reset();
        $('#form-fge .is-invalid').removeClass('is-invalid');
        $('#fge-paid').val('0.00');
        recalc();
    }

    /* ---------- Open: new and edit ---------- */
    function openNew(b) {
        editId = 0; back = b || '';
        resetForm();
        $('#modalTitle-fge').text('New Finished Goods Expense');
        $('#fge-date').val(rmpToday());
        gotoModal('#modal-fge');
    }
    function openEdit(id, b) {
        if (opening) { return; }
        opening = true;
        farmPost({ action: 'fgexpenseget', id: id }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            var e = res.data;
            editId = id; back = b || '';
            resetForm();
            touched = true;                                   // keep the saved paid amount
            $('#modalTitle-fge').text('Edit Finished Goods Expense #' + id);
            $('#fge-date').val(e.expensedate);
            $('#fge-payee').val(e.payee);
            $('#fge-description').val(e.description);
            rmpSet($('#fge-expense'), e.expenseaccountid);
            $('#fge-amount').val(e.amount);
            $('#fge-paid').val(e.paidamount);
            rmpSet($('#fge-paidfrom'), e.paidfromaccountid);
            rmpSet($('#fge-payable'), e.payableaccountid);
            $('#fge-note').val(e.note);
            recalc();
            gotoModal('#modal-fge');
        }).always(function () { opening = false; });
    }

    // Closed or cancelled: back to the list (moving to another modal is handled by gotoModal)
    $('#modal-fge').on('hidden.bs.modal', function () {
        if (navigating) { return; }
        var b = back;
        back = '';
        if (b) { $(b).modal('show'); }
    });

    /* ---------- Save ---------- */
    $('#form-fge').on('submit', function (e) {
        e.preventDefault();
        var ok = true, first = null;
        function bad($el) { $el.addClass('is-invalid'); if (!first) { first = $el; } ok = false; }
        $(this).find('.is-invalid').removeClass('is-invalid');

        if ($('#fge-date').val() === '')                  { bad($('#fge-date')); }
        if ($.trim($('#fge-payee').val()) === '')         { bad($('#fge-payee')); }
        if ($.trim($('#fge-description').val()) === '')   { bad($('#fge-description')); }
        if ($('#fge-expense').val() === '')               { bad($('#fge-expense')); }
        var a = parseFloat($('#fge-amount').val()), p = parseFloat($('#fge-paid').val());
        if (!(a > 0)) { bad($('#fge-amount')); }
        else if (isNaN(p) || p < 0 || p > a) { bad($('#fge-paid')); }
        else {
            if (p > 0 && $('#fge-paidfrom').val() === '')       { bad($('#fge-paidfrom')); }
            if (a - p > 0 && $('#fge-payable').val() === '')    { bad($('#fge-payable')); }
        }
        if (!ok) { first.trigger('focus'); toastr.warning('Please correct the highlighted fields.'); return; }

        var $btn = $('#fgeSubmit').prop('disabled', true);
        farmPost({
            action: 'fgexpensesave', id: editId, expensedate: $('#fge-date').val(), payee: $.trim($('#fge-payee').val()),
            description: $.trim($('#fge-description').val()), expenseaccountid: $('#fge-expense').val(),
            amount: $('#fge-amount').val(), paidamount: $('#fge-paid').val(),
            paidfromaccountid: $('#fge-paidfrom').val(), payableaccountid: $('#fge-payable').val(), note: $.trim($('#fge-note').val())
        }).done(function (res) {
            if (!res.success) {
                if (res.field && $('#' + res.field).length) { $('#' + res.field).addClass('is-invalid').trigger('focus'); }
                toastr.error(res.message);
                return;
            }
            toastr.success(res.message);
            $('#modal-fge').modal('hide');                    // the hidden handler returns to the list
        }).always(function () { $btn.prop('disabled', false); });
    });

    /* ---------- List ---------- */
    function actions(row) {
        var n = Number(row.id);
        return '<button type="button" class="btn btn-secondary act-btn btn-fge-edit" data-id="' + n + '" title="Edit expense" aria-label="Edit expense #' + n + '"><i class="fas fa-edit" aria-hidden="true"></i></button>' +
               '<button type="button" class="btn btn-danger act-btn btn-fge-del" data-id="' + n + '" title="Delete expense" aria-label="Delete expense #' + n + '"><i class="fas fa-trash" aria-hidden="true"></i></button>';
    }
    function initList() {
        var exp = { columns: [0, 1, 2, 3, 4, 5, 6, 7, 8], orthogonal: 'export' };
        listDT = $('#fgeTable').DataTable({
            ajax: {
                url: 'farms.php', type: 'POST',
                data: function (d) { d.action = 'fgexpenseslist'; d.csrf_token = CSRF; },
                cache: false, dataSrc: 'data',
                error: function (xhr) { toastr.error('The expenses list could not be loaded (HTTP ' + (xhr && xhr.status) + ').'); }
            },
            columns: [
                { data: 'id' },
                { data: 'expensedate', className: 'text-nowrap' },
                { data: 'payee', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
                { data: 'description', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
                { data: 'account', render: function (d, type) { return type === 'display' ? esc(d) : d; } },
                moneyCol('total'), moneyCol('paid'), moneyCol('balance'),
                { data: 'status', render: function (d, type) { return type === 'display' ? '<span class="badge ' + statusCls(d) + '">' + esc(d) + '</span>' : d; } },
                { data: null, orderable: false, searchable: false, className: 'text-center text-nowrap', render: function (d, type, row) { return actions(row); } }
            ],
            order: [[0, 'desc']],
            pageLength: 10,
            lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
            dom: "<'dt-top'<'dt-len'l><'dt-btns'B><'dt-find'f>>" + "<'table-scroll'tr>" + "<'row mt-2'<'col-md-5'i><'col-md-7'p>>",
            buttons: [
                { extend: 'copyHtml5',  className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-copy"></i> Copy',        title: 'Finished Goods Expenses', exportOptions: exp },
                { extend: 'csvHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-csv"></i> CSV',     filename: 'Finished-Goods-Expenses', exportOptions: exp },
                { extend: 'excelHtml5', className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-excel"></i> Excel', title: 'Finished Goods Expenses', filename: 'Finished-Goods-Expenses', exportOptions: exp },
                { extend: 'pdfHtml5',   className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-file-pdf"></i> PDF',     title: 'Finished Goods Expenses', filename: 'Finished-Goods-Expenses', orientation: 'landscape', exportOptions: exp },
                { extend: 'print',      className: 'btn btn-secondary btn-sm', text: '<i class="fas fa-print"></i> Print',      title: 'Finished Goods Expenses', exportOptions: exp }
            ],
            language: { search: 'Search:', searchPlaceholder: 'Search expenses...', emptyTable: 'No expenses found' }
        });
    }

    $('#fgExpenses').on('click', function () { $('#fgeListModal').modal('show'); });
    $('#fgeListModal').on('shown.bs.modal', function () {
        if (!listDT) { initList(); return; }
        listDT.ajax.reload(null, false);
        listDT.columns.adjust();
    });
    $('#fgeNew').on('click', function () { openNew('#fgeListModal'); });
    $('#fgeTable tbody').on('click', '.btn-fge-edit', function () { openEdit(Number($(this).attr('data-id')), '#fgeListModal'); });
    $('#fgeTable tbody').on('click', '.btn-fge-del', function () {
        var d = listDT.row($(this).closest('tr')).data();
        del = { id: Number(d.id), back: '#fgeListModal', busy: false };
        $('#feNo').text('#' + d.id);
        $('#fePayee').text(d.payee + ' - ' + d.description);
        gotoModal('#fgeDeleteModal');
    });

    /* ---------- Delete ---------- */
    $('#fgeDeleteModal').on('hidden.bs.modal', function () {
        if (navigating) { return; }
        var t = del.back;
        del.id = 0;
        if (t) { $(t).modal('show'); }
    });
    $('#btnConfirmFgeDelete').on('click', function () {
        if (del.busy || !del.id) { return; }
        del.busy = true;
        var $btn = $(this).prop('disabled', true);
        farmPost({ action: 'fgexpensedelete', id: del.id }).done(function (res) {
            if (res.success) { toastr.success(res.message); } else { toastr.error(res.message); }
            $('#fgeDeleteModal').modal('hide');               // the hidden handler returns to the list, which reloads
        }).fail(function () {
            $('#fgeDeleteModal').modal('hide');
        }).always(function () { del.busy = false; $btn.prop('disabled', false); });
    });

    render();
})();
</script>
</body>
</html>
<!-- end of pages/farms.php -->