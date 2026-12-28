<?php
defined('ABSPATH') || exit;

add_filter('theme_page_templates', function ($templates) {
    if (function_exists('zerobizo_drift_online') && zerobizo_drift_online()) return $templates;
    $templates['zerobizo-varekatalog.php'] = zerobizo_core_text('Zerobizo · Varekatalog', 'Zerobizo · Product catalog');
    $templates['zerobizo-webshop.php'] = zerobizo_core_text('Zerobizo · Webshop', 'Zerobizo · Shop');
    return $templates;
});

function zerobizo_commerce_page_mode() {
    if (function_exists('zerobizo_drift_online') && zerobizo_drift_online()) return '';
    if (!is_singular('page') || is_feed() || is_embed()) return '';
    $page_id = get_queried_object_id();
    if (post_password_required($page_id)) return '';
    $modes = array('zerobizo-varekatalog.php'=>'catalog', 'zerobizo-webshop.php'=>'shop');
    return $modes[get_page_template_slug($page_id)] ?? '';
}

// Respect WooCommerce's Coming soon setting when only store pages are covered.
add_filter('woocommerce_store_pages', function ($pages) {
    $mode = zerobizo_commerce_page_mode();
    if ($mode) $pages['zerobizo-' . $mode] = get_queried_object_id();
    return $pages;
});

add_action('wp_enqueue_scripts', function () {
    if (zerobizo_commerce_page_mode()) {
        wp_enqueue_style('zerobizo-commerce-templates', plugins_url('commerce-templates.css', __FILE__), array(), ZEROBIZO_CORE_VERSION);
    }
});

function zerobizo_commerce_page_content($content, $mode) {
    if (!$mode) return $content;
    if ($mode === 'catalog' && function_exists('zerobizo_desktop_page_visible') && !zerobizo_desktop_page_visible('catalog', (int) get_queried_object_id())) return $content;
    ob_start();
    require __DIR__ . '/templates/commerce.php';
    return (string) ob_get_clean();
}

// Keep the active theme's page template, including its header, footer and layout.
add_filter('the_content', function ($content) {
    if (is_admin() || wp_is_block_theme() || !is_main_query() || !in_the_loop() ||
        get_the_ID() !== get_queried_object_id()) return $content;
    return zerobizo_commerce_page_content($content, zerobizo_commerce_page_mode());
}, 20);

add_filter('render_block_core/post-content', function ($content, $block, $instance) {
    if (is_admin() || !wp_is_block_theme() || (int) ($instance->context['postId'] ?? 0) !== get_queried_object_id()) return $content;
    return zerobizo_commerce_page_content($content, zerobizo_commerce_page_mode());
}, 10, 3);

function zerobizo_commerce_catalog_page() {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only page number.
    $page_number = isset($_GET['zb_catalog_page']) ? absint(sanitize_text_field(wp_unslash($_GET['zb_catalog_page']))) : 1;
    $page_number = max(1, $page_number);
    $query = new WP_Query(array(
        'post_type'=>'product',
        'post_status'=>'publish',
        'has_password'=>false,
        'posts_per_page'=>12,
        'paged'=>$page_number,
        'orderby'=>array('menu_order'=>'ASC', 'title'=>'ASC', 'ID'=>'ASC'),
        'fields'=>'ids',
        'tax_query'=>WC()->query->get_tax_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Keep WooCommerce catalog visibility and stock rules.
    ));

    $products = array();
    foreach ($query->posts as $id) {
        $product = wc_get_product($id);
        if ($product && $product->is_visible() && in_array($product->get_catalog_visibility(), array('visible','catalog'), true)) {
            $products[] = $product;
        }
    }

    $pagination = '';
    if ($query->max_num_pages > 1) {
        $base = add_query_arg('zb_catalog_page', '%#%', get_permalink(get_queried_object_id()));
        $pagination = paginate_links(array(
            'base'=>$base, 'format'=>'', 'current'=>$page_number, 'total'=>$query->max_num_pages, 'type'=>'list',
            'prev_text'=>zerobizo_core_text('Forrige', 'Previous'),
            'next_text'=>zerobizo_core_text('Næste', 'Next'),
        ));
    }

    return array($products, $pagination);
}

function zerobizo_commerce_shop_products() {
    // Apply this only to the listing this template creates.
    $public_only = function ($query, $attributes) {
        if (($attributes['class'] ?? '') === 'zb-commerce-wc-products') {
            $query['post_status'] = 'publish';
            $query['has_password'] = false;
        }
        return $query;
    };
    add_filter('woocommerce_shortcode_products_query', $public_only, 10, 2);
    try {
        return do_shortcode('[products limit="12" columns="3" paginate="true" visibility="visible" class="zb-commerce-wc-products"]');
    } finally {
        remove_filter('woocommerce_shortcode_products_query', $public_only, 10);
    }
}
