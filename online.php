<?php
defined('ABSPATH') || exit;

function zerobizo_online_settings() {
    return get_option('zerobizo_online_settings', array()) + array(
        'layout'=>'horizontal','title'=>'','intro'=>'','categories'=>false,'category'=>'nyheder',
        'note'=>false,'compact_logo'=>false,'expiry'=>14,'reminder'=>3,'delete_pending'=>true,
    );
}

function zerobizo_logo_record($role) {
    $variants = get_option('zerobizo_logo_variants', array());
    return in_array($role,array('newsletter','downloads'),true) && is_array($variants[$role] ?? null)
        ? $variants[$role] : get_option('zerobizo_firmalogo');
}

function zerobizo_logo_url($role = 'newsletter') {
    $logo = zerobizo_logo_record($role);
    if (!is_string($logo['data'] ?? null)) return '';
    $query = array('zb_firmalogo'=>substr(hash('sha256',$logo['data']),0,16));
    if (in_array($role,array('newsletter','downloads'),true)) $query['zb_logo_type'] = $role;
    return add_query_arg($query,home_url('/'));
}

function zerobizo_brand_image($class = '', $role = 'newsletter') {
    $url = zerobizo_logo_url($role);
    return $url ? '<img class="' . esc_attr($class) . '" src="' . esc_url($url) . '" alt="' .
        esc_attr(get_bloginfo('name')) . '">' : '';
}

function zerobizo_logo_mime($bytes) {
    $image = $bytes ? @getimagesizefromstring($bytes) : false;
    if (!$image || max($image[0],$image[1]) > 4096 ||
        !in_array($image['mime'],array('image/png','image/jpeg','image/webp'),true)) return '';
    return $image['mime'];
}

add_action('template_redirect',function () {
    if (!isset($_GET['zb_firmalogo'])) return; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public image URL with a cache-busting query argument.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public image representation chosen from fixed types.
    $role = sanitize_key(wp_unslash($_GET['zb_logo_type'] ?? 'standard'));
    $logo = zerobizo_logo_record($role);
    $bytes = is_string($logo['data'] ?? null) ? base64_decode($logo['data'],true) : false;
    $mime = zerobizo_logo_mime($bytes);
    if (!$mime) {
        status_header(404);
        exit;
    }
    status_header(200);
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=3600');
    header('Content-Length: ' . strlen($bytes));
    echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Serve the verified binary image without altering its bytes.
    exit;
},-10);

function zerobizo_online_routes() {
    return array(
        'online-settings'=>array('POST',function ($request) {
            $input = $request->get_json_params();
            $expiry = $input['expiry'] ?? 0;
            $reminder = $input['reminder'] ?? -1;
            if (!in_array($input['layout'] ?? '',array('vertical','horizontal','minimal'),true) ||
                !is_int($expiry) || $expiry < 1 || $expiry > 365 ||
                !is_int($reminder) || $reminder < 0 || $reminder >= $expiry ||
                !zerobizo_news_v2_keys(array($input['category'] ?? ''))) return zerobizo_news_v2_error('zb2_invalid',400);
            $settings = array_intersect_key($input,zerobizo_online_settings());
            foreach (array('title'=>150,'intro'=>500) as $key=>$limit) {
                if (!is_string($settings[$key] ?? null) || strlen($settings[$key]) > $limit * 4) return zerobizo_news_v2_error('zb2_invalid',400);
                $settings[$key] = sanitize_text_field($settings[$key]);
            }
            foreach (array('categories','note','compact_logo','delete_pending') as $key) {
                if (!is_bool($settings[$key] ?? null)) return zerobizo_news_v2_error('zb2_invalid',400);
            }
            update_option('zerobizo_online_settings',$settings,false);
            return array('ok'=>true);
        }),
        'firmalogo'=>array('POST',function ($request) {
            $data = $request['data'];
            if ($data === '') {
                delete_option('zerobizo_firmalogo');
                return array('url'=>'');
            }
            if (!is_string($data) || strlen($data)>1398104) return zerobizo_news_v2_error('zb2_invalid',400);
            $bytes = base64_decode($data,true);
            $mime = zerobizo_logo_mime($bytes);
            if (!$mime) return zerobizo_news_v2_error('zb2_invalid',400);
            update_option('zerobizo_firmalogo',array('mime'=>$mime,'data'=>base64_encode($bytes)),false);
            return array('url'=>zerobizo_logo_url('standard'));
        }),
        'logo-variants'=>array('POST',function ($request) {
            $variants = array();
            foreach (array('newsletter','downloads') as $role) {
                $data = $request[$role];
                if ($data === '') continue;
                if (!is_string($data) || strlen($data)>1398104) return zerobizo_news_v2_error('zb2_invalid',400);
                $bytes = base64_decode($data,true);
                $mime = zerobizo_logo_mime($bytes);
                if (!$mime) return zerobizo_news_v2_error('zb2_invalid',400);
                $variants[$role] = array('mime'=>$mime,'data'=>base64_encode($bytes));
            }
            update_option('zerobizo_logo_variants',$variants,false);
            return array('newsletter'=>isset($variants['newsletter']) ? zerobizo_logo_url('newsletter') : '',
                'downloads'=>isset($variants['downloads']) ? zerobizo_logo_url('downloads') : '');
        }),
        'newsletter-report'=>array('POST',function ($request) {
            $input = $request->get_json_params();
            $rows = $input['recipients'] ?? null;
            $mail = $input['mail'] ?? null;
            $themes = $input['themes'] ?? null;
            if (!is_array($rows) || !is_array($mail) || !is_array($themes) ||
                count($rows)>10000 || count($mail)>100 || count($themes)>50) return zerobizo_news_v2_error('zb2_invalid',400);
            update_option('zerobizo_newsletter_report',array('recipients'=>$rows,'mail'=>$mail,'themes'=>$themes,'updated'=>time()),false);
            return array('ok'=>true);
        }),
    );
}

add_action('rest_api_init',function () {
    foreach (zerobizo_online_routes() + zerobizo_digital_routes() + zerobizo_library_routes() as $path=>$definition) {
        register_rest_route('zerobizo/v2','/' . $path,array(
            'methods'=>$definition[0],'callback'=>$definition[1],'permission_callback'=>'zerobizo_news_v2_permission',
        ));
    }
});

function zerobizo_form_stylesheet() {
    return add_query_arg('ver',ZEROBIZO_CORE_VERSION,plugins_url('newsletter-form.css',__FILE__));
}

function zerobizo_enqueue_form_style() {
    wp_enqueue_style('zerobizo-newsletter-form',plugins_url('newsletter-form.css',__FILE__),array(),ZEROBIZO_CORE_VERSION);
}
add_action('wp_enqueue_scripts','zerobizo_enqueue_form_style');
