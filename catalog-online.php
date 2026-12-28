<?php
defined('ABSPATH') || exit;

function zerobizo_online_catalog_thumbnail($value) {
    if ($value === '') return '';
    if (!is_string($value) || strlen($value) > 48000 || !preg_match('/^data:image\/(jpeg|png|webp);base64,([A-Za-z0-9+\/]+={0,2})$/D', $value, $match)) return null;
    $bytes = base64_decode($match[2], true);
    if (!$bytes || base64_encode($bytes) !== $match[2]) return null;
    $size = @getimagesizefromstring($bytes);
    if (!$size || ($size['mime'] ?? '') !== 'image/' . $match[1] ||
        $size[0] < 1 || $size[0] > 1600 || $size[1] < 1 || $size[1] > 1600) return null;
    return $value;
}

function zerobizo_online_catalog_publish($request) {
    if (function_exists('zerobizo_drift_pc') && !zerobizo_drift_pc()) return zerobizo_news_v2_error('zb_catalog_offline', 403);
    if (strlen($request->get_body()) > 2600000) return zerobizo_news_v2_error('zb2_invalid', 400);
    $input = $request->get_json_params();
    $groups = $input['groups'] ?? null;
    $items = $input['items'] ?? null;
    $presentation = $input['presentation'] ?? array('showPrice' => true, 'showStock' => false);
    if (!is_bool($presentation['showPrice'] ?? null) || !is_bool($presentation['showStock'] ?? null)) {
        return zerobizo_news_v2_error('zb2_invalid', 400);
    }
    if (!is_array($groups) || count($groups) > 1000 || !is_array($items) || count($items) > 500) {
        return zerobizo_news_v2_error('zb2_invalid', 400);
    }
    $local_groups = array();
    foreach ($groups as $row) {
        $id = $row['id'] ?? null;
        $name = $row['name'] ?? null;
        $parent = $row['parent_id'] ?? null;
        if (!is_int($id) || $id < 1 || isset($local_groups[$id]) || !is_string($name) || strlen($name) > 480 ||
            ($parent !== null && (!is_int($parent) || $parent < 1))) return zerobizo_news_v2_error('zb2_invalid', 400);
        $name = sanitize_text_field($name);
        if ($name === '') return zerobizo_news_v2_error('zb2_invalid', 400);
        $local_groups[$id] = array('id'=>$id, 'name'=>$name, 'parent_id'=>$parent);
    }
    foreach ($local_groups as $id=>$row) {
        $visited = array($id=>true);
        $parent = $row['parent_id'];
        while ($parent !== null) {
            if (isset($visited[$parent]) || !isset($local_groups[$parent])) return zerobizo_news_v2_error('zb2_invalid', 400);
            $visited[$parent] = true;
            $parent = $local_groups[$parent]['parent_id'];
        }
    }
    $local_items = array();
    $image_length = 0;
    foreach ($items as $row) {
        $id = $row['id'] ?? null;
        $group = $row['group'] ?? null;
        $name = $row['name'] ?? null;
        $price = $row['price'] ?? null;
        $sku = $row['sku'] ?? null;
        $available = $row['available'] ?? null;
        if (!is_int($id) || $id < 1 || isset($local_items[$id]) || !is_int($group) || !isset($local_groups[$group]) ||
            !is_string($name) || strlen($name) > 800 || !is_int($price) || $price < 0 || $price > 999999999 ||
            !is_string($sku) || strlen($sku) > 400 || ($available !== null && !is_bool($available))) return zerobizo_news_v2_error('zb2_invalid', 400);
        $name = sanitize_text_field($name);
        $sku = sanitize_text_field($sku);
        $thumbnail = zerobizo_online_catalog_thumbnail($row['thumbnail'] ?? '');
        if ($name === '' || $thumbnail === null) return zerobizo_news_v2_error('zb2_invalid', 400);
        $image_length += strlen($thumbnail);
        if ($image_length > 2200000) return zerobizo_news_v2_error('zb2_invalid', 400);
        $local_items[$id] = array('id'=>$id, 'group'=>$group, 'name'=>$name, 'price'=>$presentation['showPrice'] ? $price : 0,
            'sku'=>$sku, 'thumbnail'=>$thumbnail, 'available'=>$presentation['showStock'] ? $available : null);
    }

    $catalog = array('groups'=>$local_groups, 'items'=>array_values($local_items), 'presentation'=>$presentation);
    if (get_option('zerobizo_online_catalog', false) !== $catalog &&
        !update_option('zerobizo_online_catalog', $catalog, false)) return zerobizo_news_v2_error('zb2_unavailable', 500);
    return array('ok'=>true, 'count'=>count($local_items));
}

add_action('rest_api_init', function () {
    register_rest_route('zerobizo/v2', '/catalog-online', array(
        'methods'=>'POST', 'callback'=>'zerobizo_online_catalog_publish',
        'permission_callback'=>'zerobizo_news_v2_permission',
    ));
});

function zerobizo_online_catalog_snapshot() {
    if (function_exists('zerobizo_drift_pc') && !zerobizo_drift_pc()) {
        // Even an empty online catalogue must never fall back to a desktop snapshot or WooCommerce.
        $catalog = array('groups'=>array(), 'items'=>array(), 'presentation'=>array('showPrice'=>true, 'showStock'=>true));
        foreach (zerobizo_shop_online_items() as $item) {
            $catalog['items'][] = array('id'=>$item['id'], 'name'=>$item['name'], 'price'=>$item['price'],
                'available'=>$item['stock'] > 0, 'sku'=>'', 'thumbnail'=>'', 'group'=>0);
        }
        return $catalog;
    }
    $value = get_option('zerobizo_online_catalog', false);
    return is_array($value) && isset($value['groups'], $value['items']) ? $value : false;
}

function zerobizo_online_catalog_content($snapshot) {
    if (function_exists('zerobizo_desktop_page_visible') && !zerobizo_desktop_page_visible('catalog', (int) get_queried_object_id())) return '';
    $zerobizo_catalog_prices = $snapshot['presentation']['showPrice'] ?? true;
    $zerobizo_catalog_stock = $snapshot['presentation']['showStock'] ?? false;
    $all_groups = $snapshot['groups'];
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only category selection.
    $group = isset($_GET['zb_catalog_group']) && is_scalar($_GET['zb_catalog_group']) ? absint(sanitize_text_field(wp_unslash($_GET['zb_catalog_group']))) : 0;
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only page number.
    $page = isset($_GET['zb_catalog_page']) && is_scalar($_GET['zb_catalog_page']) ? absint(sanitize_text_field(wp_unslash($_GET['zb_catalog_page']))) : 1;
    if (!isset($all_groups[$group])) $group = 0;
    $selected = $group;
    $items = array_filter($snapshot['items'], function ($row) use ($selected, $all_groups) {
        for ($group = $row['group']; $group !== null; $group = $all_groups[$group]['parent_id']) {
            if ($group === $selected || $selected === 0) return true;
        }
        return false;
    });
    $pages = max(1, (int) ceil(count($items) / 12));
    $page = max(1, min($pages, $page));
    $items = array_slice($items, ($page - 1) * 12, 12);
    $base = get_permalink(get_queried_object_id());
    $base = $base ? $base : home_url('/');
    $group_url = $group ? add_query_arg('zb_catalog_group', $group, $base) : $base;
    $pagination = $pages > 1 ? paginate_links(array(
        'base'=>add_query_arg('zb_catalog_page', '%#%', $group_url), 'format'=>'', 'current'=>$page, 'total'=>$pages, 'type'=>'list',
        'prev_text'=>zerobizo_core_text('Forrige', 'Previous'), 'next_text'=>zerobizo_core_text('Næste', 'Next'),
    )) : '';
    $parents = array();
    for ($cursor = $group; $cursor; $cursor = $all_groups[$cursor]['parent_id']) array_unshift($parents, $all_groups[$cursor]);
    $children = array_filter($all_groups, function ($row) use ($group) { return $row['parent_id'] === ($group ?: null); });
    ob_start();
    require __DIR__ . '/templates/catalog-snapshot.php';
    if ($items && function_exists('zerobizo_drift_ready') && zerobizo_drift_ready()) {
        $shop = zerobizo_shop_page();
        if ($shop) {
            echo '<p><a class="zb-commerce-product-link" href="' . esc_url(get_permalink($shop)) . '">' .
                esc_html(zerobizo_core_text('Gå til webshoppen', 'Go to the shop')) . '</a></p>';
        }
    }
    return (string) ob_get_clean();
}

function zerobizo_commerce_shop_ready() {
    if (!function_exists('wc_get_page_id') || !shortcode_exists('products')) return false;
    foreach (array('cart','checkout') as $slug) {
        $page = wc_get_page_id($slug);
        if ($page < 1 || get_post_status($page) !== 'publish' || get_post_field('post_password', $page) !== '') return false;
    }
    return true;
}

function zerobizo_online_catalog_woo_product($sku) {
    if ($sku === '' || !zerobizo_commerce_shop_ready() || !function_exists('wc_get_product_id_by_sku') || !function_exists('wc_get_product')) return null;
    $id = wc_get_product_id_by_sku($sku);
    $product = $id ? wc_get_product($id) : null;
    if (!$product) return null;
    if ($product->is_type('variation')) $product = wc_get_product($product->get_parent_id());
    if (!$product || $product->get_status() !== 'publish' || get_post_field('post_password', $product->get_id()) !== '' ||
        !$product->is_visible() || !in_array($product->get_catalog_visibility(), array('visible','catalog'), true)) return null;
    return $product;
}

add_shortcode('zerobizo_varekatalog', function () {
    wp_enqueue_style('zerobizo-commerce-templates', plugins_url('commerce-templates.css', __FILE__), array(), ZEROBIZO_CORE_VERSION);
    $snapshot = zerobizo_online_catalog_snapshot();
    return '<div class="zb-commerce zb-commerce-catalog">' .
        zerobizo_online_catalog_content($snapshot ?: array('groups'=>array(), 'items'=>array())) . '</div>';
});
