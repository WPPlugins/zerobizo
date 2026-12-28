<?php
defined('ABSPATH') || exit;

function zerobizo_core_icon_tags() {
    return array(
        'svg'=>array('aria-hidden'=>true,'focusable'=>true,'width'=>true,'height'=>true,'viewbox'=>true,
            'fill'=>true,'stroke'=>true,'stroke-width'=>true,'stroke-linecap'=>true,'stroke-linejoin'=>true),
        'path'=>array('d'=>true,'fill'=>true),
        'rect'=>array('x'=>true,'y'=>true,'width'=>true,'height'=>true,'rx'=>true),
        'circle'=>array('cx'=>true,'cy'=>true,'r'=>true,'fill'=>true),
        'ellipse'=>array('cx'=>true,'cy'=>true,'rx'=>true,'ry'=>true),
    );
}

function zerobizo_core_icon($name) {
    // The paths are fixed artwork. No request or database content enters the SVG.
    static $icons = array(
        'home' => '<path d="m3 10 9-7 9 7v10H3z M9 20v-7h6v7"/>',
        'modules' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
        'settings' => '<path d="M4 6h16M4 12h16M4 18h16"/><circle cx="8" cy="6" r="2" fill="var(--zb-icon-bg)"/><circle cx="16" cy="12" r="2" fill="var(--zb-icon-bg)"/><circle cx="10" cy="18" r="2" fill="var(--zb-icon-bg)"/>',
        'mail' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
        'download' => '<path d="M12 3v12m-5-5 5 5 5-5M4 16v4h16v-4"/>',
        'pos' => '<path d="M3 16h18v5H3z M5 16l2-7h10l2 7M12 9V3h7v3h-7m-3 7h1m4 0h1m-4 5.5h2"/>',
        'shop' => '<path d="M5 8h14l2 13H3z M8 10V7a4 4 0 0 1 8 0v3"/>',
        'stock' => '<rect x="8" y="3" width="8" height="8" rx="1"/><rect x="3" y="13" width="8" height="8" rx="1"/><rect x="13" y="13" width="8" height="8" rx="1"/><path d="M12 3v3m-5 7v3m10-3v3"/>',
        'club' => '<circle cx="9" cy="7" r="3"/><path d="M3 20v-2a6 6 0 0 1 9-5m5 0 1.3 2.7 3 .4-2.2 2.1.5 3-2.6-1.4-2.6 1.4.5-3-2.2-2.1 3-.4z"/>',
        'invoice' => '<path d="M5 3h10l4 4v14H5z M14 3v5h5M8 12h8m-8 4h6"/>',
        'subscription' => '<path d="M13 21H4V3h9l4 4v3M12 3v5h5M7 11h4m-4 4h3m12 0h-3v-3m-7 6h3v3m-2.5-6a4.5 4.5 0 0 1 7.8-.5m.2 4a4.5 4.5 0 0 1-7.8.5"/>',
        'workshop' => '<path d="m4 4 4 1 2 3-2 2-3-2z M9 9l10 10-2 2L8 12m6-4 4-4 2 2-4 4M10 15l-5 5-2-2 5-5"/>',
        'time' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18m-14 4h2m3 0h2m3 0h1m-11 3h2m3 0h2"/>',
        'mileage' => '<circle cx="5" cy="5" r="2"/><circle cx="19" cy="19" r="2"/><path d="M7 5h9a4 4 0 0 1 0 8H8a3 3 0 0 0 0 6h9"/>',
        'shield' => '<path d="m12 3 8 3v5c0 5-4 8-8 10-4-2-8-5-8-10V6z m-3 9 2 2 4-4"/>',
        'backup' => '<ellipse cx="10" cy="6" rx="7" ry="3"/><path d="M3 6v11c0 2 3 3 7 3m-7-8c0 2 3 3 7 3m7-9v4m-3 3h-2v4h4m-3.5-.5a4.5 4.5 0 1 1 4.5 5"/>',
        'return' => '<path d="m3 7 8-4 8 4-8 4-8-4v9l8 5m0-10v10m8-14v4m-2 7-3-3 3-3m-3 3h4a3 3 0 0 1 0 6"/>',
        'rma' => '<path d="M8 5H5v16h8m3-16h3v7M8 3h8v4H8z M8 11h7m-7 4h4"/><circle cx="17.5" cy="16.5" r="3.5"/><path d="m16 16.5 1 1 2-2"/>',
        'customers' => '<circle cx="10" cy="7" r="3"/><path d="M3 21v-2a7 7 0 0 1 14 0v2m1-17a3 3 0 0 1 0 6m1 4a5 5 0 0 1 2 5v2"/>',
        'support' => '<path d="M4 13v-2a8 8 0 0 1 16 0v2m0 4c0 2-2 4-5 4h-3"/><rect x="3" y="11" width="4" height="7" rx="1"/><rect x="17" y="11" width="4" height="7" rx="1"/>',
        'theme' => '<circle cx="12" cy="12" r="6"/><path d="M12 6a6 6 0 0 1 0 12z" fill="currentColor"/><path d="M12 2v1m0 18v1M2 12h1m18 0h1M5 5l1 1m12 12 1 1M5 19l1-1M18 6l1-1"/>',
        'online' => '<circle cx="12" cy="12" r="9"/><ellipse cx="12" cy="12" rx="4" ry="9"/><path d="M3 12h18"/>',
        'forum' => '<path d="M14 13a7 5 0 1 0-5 2l-4 3 1-4m8-5a6 5 0 1 1 3 9l2 3-4-2a6 5 0 0 1-4-3"/>',
    );
    return '<svg aria-hidden="true" focusable="false" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">'
        . ($icons[$name] ?? $icons['modules']) . '</svg>';
}
