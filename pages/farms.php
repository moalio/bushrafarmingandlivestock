<?php

declare(strict_types=1);

/**
 * pages/farms.php
 * ---------------------------------------------------------------
 * Bushra Farming and Livestock: Farms (sidebar > Farms).
 *
 * DESIGN ONLY: no backend, no database. Static rows, modals open and close,
 * nothing is saved. Same shell as pages/livestock.php (topbar, sidebar, footer, CSS, DataTable).
 *
 * 3 tabs, each with its own card, Add button, static rows, Add/Edit modal and Delete modal:
 *   Raw Materials  (prefix rm)  fields match the `rawmaterials` table:
 *                               rawmaterialname, rawmaterialtype
 *   Work in Process (prefix wp)   tab only, its Add button does not open yet
 *   Finished Goods (prefix fg)    tab only, its Add button does not open yet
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
 * 2. DESIGN DATA: Raw Materials (fields, static rows). No database.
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
            ['rawmaterialtype', 'Raw Material Type', 'text', [], true, ''],
        ],
        'rows' => [],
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
    ],
];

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
.btn-danger { background: var(--danger); border-color: var(--danger); color: #fff; }
.btn-danger:hover, .btn-danger:focus { background: var(--brand-primary-dark); border-color: var(--brand-primary-dark); color: #fff; box-shadow: none; }
.btn-secondary { background: #545b64; border-color: #545b64; color: #fff; }
.btn-secondary:hover, .btn-secondary:focus { background: #3f454c; border-color: #3f454c; color: #fff; box-shadow: none; }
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
@media (max-width: 575px) { .user-name, .chev { display: none; } }
@media (max-width: 419px) { .topbar-left { display: none; } }
@media (prefers-reduced-motion: reduce) { *, *::before, *::after { transition: none !important; } }
CSS;
}

/* ================================================================
 * 4. REQUEST FLOW (login + permission 13-1, same as livestock.php)
 * ============================================================== */

dt_security_headers();

dt_require_login();
dt_require_permission(13, 1);

$userName   = trim((string)($_SESSION['name'] ?? ''));
$userName   = $userName !== '' ? $userName : (string)($_SESSION['username'] ?? 'User');
$initial    = mb_strtoupper(mb_substr($userName, 0, 1)) ?: 'A';
$agencyName = 'Bushra Farming and Livestock';
$logoutUrl  = '../index.php';
$logoUrl    = dt_find_logo(DT_LOGO_FILE);
$csrfField  = dt_csrf_field();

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
                            <?php foreach ($t['fields'] as $f): ?><th><?= dt_e($f[1]) ?></th><?php endforeach; ?>
                            <th class="px-act text-center">Action</th>
                          </tr>
                        </thead>
                        <tbody>
                          <?php foreach ($t['rows'] as $i => $row):
                              $vals = [];
                              foreach ($t['fields'] as $k => $f) { $vals[$f[0]] = $row[$k]; } ?>
                            <tr data-vals="<?= dt_e(json_encode($vals, $jsonFlags)) ?>">
                              <td><?= $i + 1 ?></td>
                              <?php foreach ($t['fields'] as $k => $f):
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
                <input type="text" class="form-control" id="<?= $id ?>" data-name="<?= dt_e($f[0]) ?>" maxlength="<?= $f[0] === 'rawmaterialtype' ? '100' : '150' ?>"<?= $placeholder !== '' ? ' placeholder="' . dt_e($placeholder) . '"' : '' ?><?= $f[4] ? ' required' : '' ?>>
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

<!-- ===================== Page JavaScript (design only: nothing is saved) ===================== -->
<script nonce="<?= $n ?>">
    var TABS = <?= json_encode(array_map(static fn (array $t): array => [
        'title' => $t['title'], 'add' => $t['add'], 'noun' => $t['noun'],
        'keys'  => array_map(static fn (array $f): string => $f[0], $t['fields']),
    ], $farmTabs), $jsonFlags) ?>;

    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 5000 };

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

    /* ---------- Add / Edit modal ---------- */
    function clearInvalid(p) { $('#form-' + p + ' .form-control').removeClass('is-invalid'); }

    function openModal(p, vals) {
      var form = $('#form-' + p)[0];
      form.reset();
      clearInvalid(p);
      $('#' + p + '-id').val(vals ? 1 : 0);
      $.each(TABS[p].keys, function (i, k) { if (vals) { $('#' + p + '-' + k).val(vals[k]); } });
      $('#modalTitle-' + p).text(vals ? 'Edit ' + TABS[p].noun : TABS[p].add);
      $('#modal-' + p).modal('show');
    }

    /* Only Raw Materials opens its modals for now; Work in Process and Finished Goods stay closed until their section */
    $('.btn-add[data-p="rm"]').on('click', function () { openModal('rm', null); });
    $('#tbl-rm tbody').on('click', '.btn-edit', function () {
      var p = $(this).closest('table').attr('data-p');
      openModal(p, JSON.parse($(this).closest('tr').attr('data-vals')));
    });
    $('.modal').on('shown.bs.modal', function () { $(this).find('.form-control').first().trigger('focus'); });
    $('.farm-form .form-control').on('input change', function () { $(this).removeClass('is-invalid'); });

    // Submit: client check of required fields only, then a design message (no request is sent)
    $('.farm-form').on('submit', function (e) {
      e.preventDefault();
      var p = $(this).attr('data-p'), ok = true;
      clearInvalid(p);
      $(this).find('.form-control[required]').each(function () {
        if ($.trim($(this).val()) === '') { $(this).addClass('is-invalid'); if (ok) { $(this).trigger('focus'); } ok = false; }
      });
      if (!ok) { return; }
      toastr.info('Design only: nothing was saved.');
      $('#modal-' + p).modal('hide');
    });

    /* ---------- Delete modal ---------- */
    $('#tbl-rm tbody').on('click', '.btn-del', function () {
      var p = $(this).closest('table').attr('data-p'), vals = JSON.parse($(this).closest('tr').attr('data-vals'));
      $('#delName-' + p).text(vals[TABS[p].keys[0]]);
      $('#del-' + p).modal('show');
    });
    $('.btn-confirm-del').on('click', function () {
      var p = $(this).attr('data-p');
      toastr.info('Design only: nothing was deleted.');
      $('#del-' + p).modal('hide');
    });
</script>
</body>
</html>
<!-- end of pages/farms.php -->