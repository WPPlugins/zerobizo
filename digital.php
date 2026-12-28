<?php
defined('ABSPATH') || exit;

// Purchase delivery and expiry use custom tables. Access checks must read the current grant and file state.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

add_action('init',function () {
    global $wpdb;
    if (get_option('zerobizo_digital_schema') === '1') return;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $files = zerobizo_news_v2_table('digital_files');
    $links = zerobizo_news_v2_table('digital_links');
    $orders = zerobizo_news_v2_table('digital_orders');
    $collation = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $files (
        id char(36) NOT NULL,
        name varchar(250) NOT NULL,
        content mediumtext NOT NULL,
        touched bigint unsigned NOT NULL,
        PRIMARY KEY  (id),
        KEY touched (touched)
    ) $collation;");
    dbDelta("CREATE TABLE $links (
        digest char(64) NOT NULL,
        file_ids text NOT NULL,
        title varchar(250) NOT NULL,
        expires bigint unsigned NOT NULL,
        PRIMARY KEY  (digest),
        KEY expires (expires)
    ) $collation;");
    dbDelta("CREATE TABLE $orders (
        id char(36) NOT NULL,
        receipt bigint unsigned NOT NULL,
        name varchar(250) NOT NULL,
        state varchar(16) NOT NULL,
        changed varchar(30) NOT NULL,
        PRIMARY KEY  (id),
        KEY changed (changed)
    ) $collation;");
    foreach (array($files,$links,$orders) as $table) {
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table))) !== $table) return;
    }
    update_option('zerobizo_digital_schema','1',false);
},7);

function zerobizo_digital_id($id) {
    return is_string($id) && preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$id);
}

function zerobizo_digital_routes() {
    return array(
        'digital-file'=>array('POST',function ($request) {
            global $wpdb;
            $id = $request['id'];
            $name = $request['name'];
            $data = $request['content'];
            if (!zerobizo_digital_id($id) || !is_string($name) || !is_string($data) || strlen($data)>6990508 ||
                !($decoded = base64_decode($data,true)) || strlen($decoded)>5*1024*1024) return zerobizo_news_v2_error('zb2_invalid',400);
            $name = sanitize_file_name($name);
            if (!$name) $name = 'download';
            $table = zerobizo_news_v2_table('digital_files');
            $result = $wpdb->query($wpdb->prepare('INSERT INTO %i (id,name,content,touched) VALUES (%s,%s,%s,%d)
              ON DUPLICATE KEY UPDATE touched=VALUES(touched)',$table,$id,$name,base64_encode($decoded),time()));
            return $result === false ? zerobizo_news_v2_error('zb2_database',500) : array('ok'=>true);
        }),
        'digital-link'=>array('POST',function ($request) {
            global $wpdb;
            $digest = $request['digest'];
            $files = $request['files'];
            $title = $request['name'];
            if (!is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D',$digest) ||
                !is_array($files) || !$files || count($files)>20 || !is_string($title)) return zerobizo_news_v2_error('zb2_invalid',400);
            $table = zerobizo_news_v2_table('digital_files');
            foreach ($files as $id) {
                if (!zerobizo_digital_id($id) || !$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id=%s',$table,$id))) {
                    return zerobizo_news_v2_error('zb2_invalid',400);
                }
            }
            $ok = $wpdb->insert(zerobizo_news_v2_table('digital_links'),array('digest'=>$digest,'file_ids'=>wp_json_encode($files),
                'title'=>sanitize_text_field($title),'expires'=>time()+7*DAY_IN_SECONDS));
            return $ok ? array('url'=>home_url('/','https')) : zerobizo_news_v2_error('zb2_database',500);
        }),
        'digital-status'=>array('POST',function ($request) {
            global $wpdb;
            $rows = $request['rows'];
            if (!is_array($rows) || count($rows)>30) return zerobizo_news_v2_error('zb2_invalid',400);
            foreach ($rows as $row) {
                if (!zerobizo_digital_id($row['id'] ?? null) || !is_int($row['receipt'] ?? null) ||
                    !is_string($row['name'] ?? null) || !is_string($row['updated'] ?? null) ||
                    !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/D',$row['updated']) ||
                    !in_array($row['status'] ?? '',array('queued','approval','sending','sent','failed','uncertain'),true)) {
                    return zerobizo_news_v2_error('zb2_invalid',400);
                }
            }
            foreach ($rows as $row) {
                if ($wpdb->replace(zerobizo_news_v2_table('digital_orders'),array('id'=>$row['id'],'receipt'=>$row['receipt'],
                    'name'=>sanitize_text_field($row['name']),'state'=>$row['status'],'changed'=>$row['updated'])) === false) {
                    return zerobizo_news_v2_error('zb2_database',500);
                }
            }
            return array('ok'=>true);
        }),
    );
}

add_action('template_redirect',function () {
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only purchase links authenticate with an expiring grant.
    if (!isset($_GET['zb_digital'])) return;
    nocache_headers();
    header('Cache-Control: private, no-store, max-age=0');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    $method = sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD'] ?? ''));
    if (!in_array($method,array('get','head'),true)) {
        header('Allow: GET, HEAD');
        wp_die(esc_html(zerobizo_core_text('Åbn downloadlinket i din browser.','Open the download link in your browser.')), '', array('response'=>405));
    }
    global $wpdb;
    $token = wp_unslash($_GET['zb_digital']); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the complete token below without changing it.
    $table = zerobizo_news_v2_table('digital_links');
    $link = is_string($token) && preg_match('/^[a-f0-9]{64}$/D',$token) ?
        $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE digest=%s AND expires>%d',$table,hash('sha256',$token),time())) : null;
    if (!$link) wp_die(esc_html(zerobizo_core_text('Dit downloadlink er ugyldigt eller udløbet.','Your download link is invalid or expired.')), '', array('response'=>404));
    $ids = json_decode($link->file_ids,true) ?: array();
    $file = isset($_GET['file']) ? wp_unslash($_GET['file']) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare against the authenticated list of entitled file IDs.
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    $files = zerobizo_news_v2_table('digital_files');
    if ($file !== null) {
        $row = is_string($file) && in_array($file,$ids,true) ?
            $wpdb->get_row($wpdb->prepare('SELECT name,content FROM %i WHERE id=%s',$files,$file)) : null;
        $bytes = $row ? base64_decode($row->content,true) : false;
        if ($bytes===false) wp_die(esc_html(zerobizo_core_text('Filen blev ikke fundet.','File not found.')), '', array('response'=>404));
        status_header(200);
        header('Content-Type: application/octet-stream');
        header('X-Content-Type-Options: nosniff');
        header("Content-Disposition: attachment; filename=download; filename*=UTF-8''" . rawurlencode($row->name));
        header('Content-Length: ' . strlen($bytes));
        echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attachment bytes must remain intact.
        exit;
    }
    $html = '<ul>';
    foreach ($ids as $id) {
        $name = $wpdb->get_var($wpdb->prepare('SELECT name FROM %i WHERE id=%s',$files,$id));
        if ($name !== null) {
            $url = add_query_arg(array('zb_digital'=>$token,'file'=>$id),home_url('/','https'));
            $html .= '<li><a href="' . esc_url($url) . '">' . esc_html($name) . '</a></li>';
        }
    }
    zerobizo_news_page($link->title,zerobizo_core_text('Hent filerne fra dit køb.','Download the files from your purchase.'),$html . '</ul>');
},-10);

add_action('zerobizo_news_lifecycle',function () {
    global $wpdb;
    $links = zerobizo_news_v2_table('digital_links');
    $files = zerobizo_news_v2_table('digital_files');
    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE expires<=%d',$links,time()));
    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE touched<%d',$files,time()-14*DAY_IN_SECONDS));
});

function zerobizo_digital_panel() {
    global $wpdb;
    $table = zerobizo_news_v2_table('digital_orders');
    $rows = $wpdb->get_results($wpdb->prepare('SELECT receipt,name,state,changed FROM %i ORDER BY changed DESC LIMIT 100',$table),ARRAY_A);
    $states = array('queued'=>array('I kø','Queued'),'approval'=>array('Afventer godkendelse','Awaiting approval'),
        'sending'=>array('Sender','Sending'),'sent'=>array('Sendt','Sent'),'failed'=>array('Afsendelse fejlet','Delivery failed'),
        'uncertain'=>array('Kræver kontrol','Needs review'));
    echo '<h2>' . esc_html(zerobizo_core_text('Digitale køb','Digital purchases')) . '</h2><ul>';
    foreach ($rows ?? array() as $row) {
        echo '<li>' . esc_html('#' . $row['receipt'] . ' · ' . $row['name'] . ' · ' . zerobizo_core_text(...$states[$row['state']])) . '</li>';
    }
    echo '</ul>';
    if (!$rows) echo '<p>' . esc_html(zerobizo_core_text('Der er endnu ingen digitale køb.','There are no digital purchases yet.')) . '</p>';
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
