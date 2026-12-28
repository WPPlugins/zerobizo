<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The public catalog, claims and sessions use custom tables. Access changes, code usage and expiry must be checked against current rows.

add_action('init',function () {
    add_rewrite_rule('^download/?$','index.php?zb_library=1','top');
    add_rewrite_rule('^download/([a-z0-9-]+)/?$','index.php?zb_library=1&zb_category=$matches[1]','top');
    if (get_option('zerobizo_library_rewrite')!=='1') {
        flush_rewrite_rules(false);
        update_option('zerobizo_library_rewrite','1',false);
    }
},20);

add_filter('query_vars',function ($vars) { return array_merge($vars,array('zb_library','zb_category')); });

function zerobizo_library_slug() {
    $value = get_query_var('zb_category','');
    return zerobizo_library_slug_valid($value) ? $value : '';
}

function zerobizo_library_public_file($file) {
    return zerobizo_library_available($file) && $file['state']==='ready' && $file['access']==='public' &&
        !empty(zerobizo_library_category($file['category'])['listed']);
}

function zerobizo_library_code_form() {
    ?>
    <form method="post" class="zb-library-code" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="zb_library_redeem">
        <?php wp_nonce_field('zerobizo_library_redeem','_wpnonce',false); ?>
        <label for="zb-library-access-code">
            <?php echo wp_kses(zerobizo_core_icon('shield'),zerobizo_core_icon_tags()); ?>
            <?php echo esc_html(zerobizo_core_text('Har du en adgangskode?','Do you have an access code?')); ?>
        </label>
        <input id="zb-library-access-code" name="access_code" autocomplete="off" maxlength="28"
            placeholder="<?php echo esc_attr(zerobizo_core_text('Indtast kode','Enter code')); ?>" required>
        <button type="submit"><?php echo esc_html(zerobizo_core_text('Åbn med kode','Open with code')); ?></button>
    </form>
    <?php
}

function zerobizo_library_public_html($slug = '',$directory = false) {
    ob_start();
    zerobizo_library_render_public($slug,$directory);
    return ob_get_clean();
}

function zerobizo_library_render_public($slug = '',$directory = false) {
    global $wpdb;
    $files = zerobizo_library_table('files');
    $categories = zerobizo_library_table('categories');
    $only = $slug && zerobizo_library_slug_valid($slug) ? $slug : '';
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Pagination only reads the public catalog.
    $page = $directory ? max(1,min(1000,absint(wp_unslash($_GET['zbpage'] ?? 1)))) : 1;
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Search only reads the public catalog.
    $search = $directory ? sanitize_text_field(wp_unslash($_GET['zbf'] ?? '')) : '';
    $like = '%' . $wpdb->esc_like(substr($search,0,180)) . '%';
    $rows = $wpdb->get_results($wpdb->prepare("SELECT f.id,f.stable_id,f.name,f.label,f.bytes,f.version,c.label AS category_label
        FROM %i f JOIN %i c ON c.slug=f.category AND c.listed=1
        WHERE f.access='public' AND f.state='ready' AND (f.expires=0 OR f.expires>%d)
        AND (%s='' OR f.category=%s) AND (f.label LIKE %s OR f.name LIKE %s)
        ORDER BY f.touched DESC,f.id DESC LIMIT 51 OFFSET %d",$files,$categories,time(),$only,$only,$like,$like,($page-1)*50),ARRAY_A) ?: array();
    $more = count($rows)>50;
    if ($more) array_pop($rows);
    ?>
    <div class="zb-download-directory <?php echo $directory ? 'zb-download-directory--full' : 'zb-download-directory--embed'; ?>">
        <?php if ($directory) : ?>
            <div class="zb-library-toolbar">
                <nav aria-label="<?php echo esc_attr(zerobizo_core_text('Downloadkategorier','Download categories')); ?>">
                    <a href="<?php echo esc_url(zerobizo_library_url()); ?>" <?php if (!$only) echo 'aria-current="page"'; ?>><?php echo esc_html(zerobizo_core_text('Alle filer','All files')); ?></a>
                    <?php foreach (zerobizo_library_categories() as $cat) : if (!$cat['listed']) continue; ?>
                        <a href="<?php echo esc_url(zerobizo_library_url($cat['slug'])); ?>" <?php if ($only===$cat['slug']) echo 'aria-current="page"'; ?>><?php echo esc_html($cat['label']); ?></a>
                    <?php endforeach; ?>
                </nav>
                <form method="get" class="zb-library-search" role="search" action="<?php echo esc_url(zerobizo_library_url($only)); ?>">
                    <?php if (!get_option('permalink_structure')) : ?>
                        <input type="hidden" name="zb_library" value="1"><input type="hidden" name="zb_category" value="<?php echo esc_attr($only); ?>">
                    <?php endif; ?>
                    <label class="zb-library-visually-hidden" for="zb-library-search"><?php echo esc_html(zerobizo_core_text('Søg filer','Search files')); ?></label>
                    <input id="zb-library-search" name="zbf" type="search" maxlength="180" value="<?php echo esc_attr($search); ?>"
                        placeholder="<?php echo esc_attr(zerobizo_core_text('Søg filer','Search files')); ?>">
                    <button type="submit" aria-label="<?php echo esc_attr(zerobizo_core_text('Søg','Search')); ?>">
                        <span class="zb-library-search-icon" aria-hidden="true"></span>
                    </button>
                </form>
            </div>
        <?php endif; ?>
        <?php if (!$rows) : ?>
            <p class="zb-library-empty"><?php echo esc_html($search ?
                zerobizo_core_text('Ingen filer matcher din søgning.','No files match your search.') :
                zerobizo_core_text('Der er ingen offentlige filer her endnu.','There are no public files here yet.')); ?></p>
        <?php else : ?>
            <ul class="zb-library-files">
            <?php foreach ($rows as $file) : ?>
                <?php
                $url = zerobizo_library_asset_url($file['stable_id'] ?: $file['id']);
                $installer = preg_match('/^zerobizo-setup-(\d+(?:\.\d+){1,2}(?:\.\d{2})?)\.exe$/iD',$file['name'],$installer_match);
                $name = $directory && $installer && $file['label']===$file['name'] ?
                    zerobizo_core_text('Zerobizo til Windows','Zerobizo for Windows') : $file['label'];
                $download_label = $installer ? zerobizo_core_text('Hent til Windows','Download for Windows') :
                    zerobizo_core_text('Hent fil','Download file');
                $version = $file['version'] ?: ($directory && $installer ? $installer_match[1] : '');
                $meta = implode(' · ',array_filter(array(
                    $version ? 'Version ' . $version : '', size_format((int)$file['bytes'],1),
                    !$directory && !$only ? $file['category_label'] : '',
                )));
                ?>
                <?php if ($directory) : ?>
                    <li class="zb-library-file">
                        <span class="zb-library-file-mark"><?php echo wp_kses(zerobizo_core_icon($installer ? 'modules' : 'invoice'),zerobizo_core_icon_tags()); ?></span>
                        <div class="zb-library-file-name">
                            <strong><?php echo esc_html($name); ?></strong>
                            <?php if ($name!==$file['name']) : ?><small><?php echo esc_html($file['name']); ?></small><?php endif; ?>
                            <?php if (!$only) : ?><small><?php echo esc_html($file['category_label']); ?></small><?php endif; ?>
                        </div>
                        <small class="zb-library-file-meta"><?php echo esc_html($meta); ?></small>
                        <a class="zb-library-download-button" href="<?php echo esc_url($url); ?>"
                            aria-label="<?php echo esc_attr($download_label . ' – ' . $name); ?>">
                            <?php echo wp_kses(zerobizo_core_icon('download'),zerobizo_core_icon_tags()); ?>
                            <?php echo esc_html($download_label); ?>
                        </a>
                    </li>
                <?php else : ?>
                    <li><a href="<?php echo esc_url($url); ?>"><?php echo esc_html($name); ?></a>
                        <small><?php echo esc_html($meta); ?></small></li>
                <?php endif; ?>
            <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($directory && ($page>1 || $more)) : ?>
            <div class="zb-library-pages">
                <?php foreach (array('prev'=>$page>1,'next'=>$more) as $direction=>$enabled) : if (!$enabled) continue; ?>
                    <a href="<?php echo esc_url(add_query_arg(array('zbpage'=>$page+($direction==='prev' ? -1 : 1),'zbf'=>$search),zerobizo_library_url($only))); ?>">
                        <?php echo esc_html($direction==='prev' ? zerobizo_core_text('Forrige','Previous') : zerobizo_core_text('Næste','Next')); ?></a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if ($directory) zerobizo_library_code_form(); ?>
    </div>
    <?php
}

add_shortcode('zerobizo_downloads',function ($attributes) {
    $args = shortcode_atts(array('category'=>''),$attributes,'zerobizo_downloads');
    if ($args['category']!=='' && (!zerobizo_library_slug_valid($args['category']) || empty(zerobizo_library_category($args['category'])['listed']))) return '';
    zerobizo_download_assets();
    return zerobizo_library_public_html($args['category']);
});

function zerobizo_library_access_headers() {
    nocache_headers();
    header('Cache-Control: private, no-store, max-age=0');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
}

function zerobizo_library_deny() {
    zerobizo_library_access_headers();
    wp_die(esc_html(zerobizo_core_text('Filen eller adgangen er ikke tilgængelig.','The file or access is unavailable.')),
        '',array('response'=>404));
}

function zerobizo_library_redeem() {
    global $wpdb;
    zerobizo_library_access_headers();
    if (sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD'] ?? ''))!=='post') zerobizo_library_deny();
    if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'] ?? '')),'zerobizo_library_redeem')) {
        wp_die(
            esc_html(zerobizo_core_text('Formularen er udløbet. Åbn downloadsiden igen, og indtast din kode på ny.','The form has expired. Open the downloads page again and re-enter your code.')) .
            ' <a href="' . esc_url(zerobizo_library_url()) . '">' . esc_html(zerobizo_core_text('Åbn downloadsiden','Open the downloads page')) . '</a>',
            '', array('response'=>403)
        );
    }
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict validation below preserves the exact secret format before redemption.
    $raw = wp_unslash($_POST['access_code'] ?? '');
    $code = is_string($raw) ? strtoupper(str_replace(array('-',' '),'',trim($raw))) : '';
    if (!preg_match('/^[A-F0-9]{20}$/D',$code)) zerobizo_library_deny();
    $codes = zerobizo_library_table('codes');
    $digest = zerobizo_library_code_digest($code);
    $grant = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i
        WHERE digest=%s AND revoked=0 AND expires>%d AND redeemed<max_uses',$codes,$digest,time()),ARRAY_A);
    $file = $grant ? zerobizo_library_current($grant['file_id']) : null;
    if (!zerobizo_library_available($file) || $file['state']!=='ready' || $file['access']!=='code') zerobizo_library_deny();
    $session = zerobizo_library_new_session('code',$grant['id'],(int)$grant['expires']);
    if (!$session) zerobizo_library_deny();
    $claimed = $wpdb->query($wpdb->prepare('UPDATE %i SET redeemed=redeemed+1 WHERE id=%s
        AND revoked=0 AND expires>%d AND redeemed<max_uses',$codes,$grant['id'],time()));
    if ($claimed!==1) {
        $wpdb->delete(zerobizo_library_table('sessions'),array('digest'=>hash('sha256',$session)));
        zerobizo_library_deny();
    }
    zerobizo_news_page(zerobizo_core_text('Download klar','Download ready'),zerobizo_core_text('Din adgang gælder i op til 15 minutter.','Your access lasts up to 15 minutes.'),
        '<a href="' . esc_url(zerobizo_library_asset_url(zerobizo_library_stable_id($file),$session)) . '">' . esc_html(zerobizo_core_text('Hent fil','Download file')) . '</a>');
}

function zerobizo_library_order_file($id) {
    $file = zerobizo_library_file($id);
    $current = $file ? zerobizo_library_current($id) : null;
    return zerobizo_library_available($file) && $file['kind']==='file' && zerobizo_library_available($current) &&
        $current['access']==='purchase' ? $file : null;
}

function zerobizo_library_order() {
    global $wpdb;
    zerobizo_library_access_headers();
    $method = sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD'] ?? ''));
    if (!in_array($method,array('get','head','post'),true)) zerobizo_library_deny();
    $post = $method==='post';
    // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the token before using it as part of the order-specific nonce action.
    $token = $post ? wp_unslash($_POST['zb_order'] ?? '') : wp_unslash($_GET['zb_order'] ?? '');
    if (!zerobizo_library_digest($token)) zerobizo_library_deny();
    $nonce_action = 'zerobizo_library_order:' . hash('sha256',$token);
    if ($post && !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'] ?? '')),$nonce_action)) zerobizo_library_deny();
    $orders = zerobizo_library_table('orders');
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE digest=%s AND expires>%d',$orders,hash('sha256',$token),time()),ARRAY_A);
    if (!$row) zerobizo_library_deny();
    $title = zerobizo_core_text('Hent dit køb','Download your purchase');
    $message = zerobizo_core_text('Send en engangskode til e-mailen på ordren, og indtast den her.','Send a one-time code to the order email and enter it here.');
    $action = $post ? sanitize_text_field(wp_unslash($_POST['verify_action'] ?? '')) : '';
    $now = time();
    if ($action==='send') {
        $pin = (string)random_int(10000000,99999999);
        $claimed = $wpdb->query($wpdb->prepare('UPDATE %i SET challenge=%s,challenge_until=%d,attempts=0
            WHERE id=%s AND challenge_until<=%d',$orders,zerobizo_library_code_digest($row['id'] . ':' . $pin),$now+10*MINUTE_IN_SECONDS,$row['id'],$now));
        if ($claimed===1) {
            $sent = wp_mail($row['recipient'],zerobizo_core_text('Kode til dit download','Code for your download'),
                zerobizo_core_text('Din engangskode er','Your one-time code is') . ' ' . $pin . '. ' .
                zerobizo_core_text('Den udløber efter 10 minutter.','It expires in 10 minutes.'));
            if ($sent) $message = zerobizo_core_text('Koden er sendt til e-mailen på ordren.','The code was sent to the order email.');
            else {
                $wpdb->update($orders,array('challenge'=>'','challenge_until'=>0),array('id'=>$row['id'],'challenge_until'=>$now+10*MINUTE_IN_SECONDS));
                $message = zerobizo_core_text('Koden kunne ikke sendes. Prøv igen senere.','The code could not be sent. Try again later.');
            }
        } else $message = zerobizo_core_text('Brug den senest sendte kode, eller vent 10 minutter på en ny.','Use the last code sent, or wait 10 minutes for a new one.');
    }
    if ($action==='verify') {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Require the exact eight-digit code before it can be used.
        $pin = wp_unslash($_POST['pin'] ?? '');
        if (is_string($pin) && preg_match('/^[0-9]{8}$/D',$pin) && $row['challenge_until']>$now) {
            $expected = zerobizo_library_code_digest($row['id'] . ':' . $pin);
            $claimed = $wpdb->query($wpdb->prepare("UPDATE %i SET challenge='' WHERE id=%s
                AND challenge=%s AND challenge_until>%d AND attempts<5",$orders,$row['id'],$expected,$now));
            if ($claimed===1) {
                $session = zerobizo_library_new_session('order',$row['id'],(int)$row['expires']);
                if (!$session) zerobizo_library_deny();
                $html = '<ul>';
                foreach (json_decode($row['files'],true) ?: array() as $id) {
                    if (zerobizo_library_id($id)) {
                        $file = zerobizo_library_order_file($id);
                        $name = $file['name'] ?? '';
                    } else {
                        $legacy = zerobizo_news_v2_table('digital_files');
                        $name = $wpdb->get_var($wpdb->prepare('SELECT name FROM %i WHERE id=%s',$legacy,$id));
                    }
                    if ($name) $html .= '<li><a href="' . esc_url(zerobizo_library_asset_url($id,$session)) . '">' . esc_html($name) . '</a></li>';
                }
                zerobizo_news_page($title,zerobizo_core_text('Du kan hente filerne til dit køb her.','Download the files for your purchase here.'),$html . '</ul>');
            }
            $wpdb->query($wpdb->prepare('UPDATE %i SET attempts=attempts+1 WHERE id=%s AND challenge_until>%d AND attempts<5',$orders,$row['id'],$now));
        }
        $message = zerobizo_core_text('Koden kunne ikke bekræftes. Kontrollér den, eller bed om en ny.','The code could not be verified. Check it or ask for a new one.');
    }
    $form = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) .
        '"><input type="hidden" name="action" value="zb_library_order"><input type="hidden" name="zb_order" value="' . esc_attr($token) .
        '">' . wp_nonce_field($nonce_action,'_wpnonce',false,false) .
        '<button type="submit" name="verify_action" value="send" formnovalidate>' . esc_html(zerobizo_core_text('Send kode','Send code')) .
        '</button><label>' . esc_html(zerobizo_core_text('Engangskode','One-time code')) .
        '<input name="pin" inputmode="numeric" autocomplete="one-time-code" maxlength="8" required></label><button type="submit" name="verify_action" value="verify">' .
        esc_html(zerobizo_core_text('Bekræft og vis filer','Verify and show files')) . '</button></form>';
    zerobizo_news_page($title,$message,$form);
}

function zerobizo_library_fetch() {
    global $wpdb;
    zerobizo_library_access_headers();
    if (sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD'] ?? ''))!=='get') zerobizo_library_deny();
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Download URLs use strict identifiers and are authorized by public visibility or a short-lived access key.
    $id = wp_unslash($_GET['id'] ?? '');
    if (!zerobizo_library_id($id) && !zerobizo_digital_id($id)) zerobizo_library_deny();
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The access key is checked against its strict digest format before use.
    $key = wp_unslash($_GET['access_key'] ?? '');
    if ($key==='') {
        $public = zerobizo_library_current($id);
        if (zerobizo_library_public_file($public)) zerobizo_library_stream($public);
        zerobizo_library_deny();
    }
    if (!zerobizo_library_digest($key)) zerobizo_library_deny();
    $sessions = zerobizo_library_table('sessions');
    $session = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE digest=%s AND expires>%d',$sessions,hash('sha256',$key),time()),ARRAY_A);
    if (!$session) zerobizo_library_deny();
    if ($session['kind']==='code') {
        $file = zerobizo_library_current($id);
        if (!zerobizo_library_available($file) || $file['state']!=='ready' || $file['access']!=='code') zerobizo_library_deny();
        $codes = zerobizo_library_table('codes');
        $grant_id = $wpdb->get_var($wpdb->prepare('SELECT file_id FROM %i WHERE id=%s AND revoked=0 AND expires>%d',
            $codes,$session['grant_id'],time()));
        $grant_file = zerobizo_library_current($grant_id);
        if (!$grant_file || zerobizo_library_stable_id($grant_file)!==zerobizo_library_stable_id($file)) zerobizo_library_deny();
        zerobizo_library_stream($file);
    }
    if ($session['kind']==='order') {
        $orders = zerobizo_library_table('orders');
        $ids = $wpdb->get_var($wpdb->prepare('SELECT files FROM %i WHERE id=%s AND expires>%d',$orders,$session['grant_id'],time()));
        if (!$ids || !in_array($id,json_decode($ids,true) ?: array(),true)) zerobizo_library_deny();
        $file = zerobizo_library_order_file($id);
        if ($file) zerobizo_library_stream($file);
        if (zerobizo_digital_id($id)) {
            $table = zerobizo_news_v2_table('digital_files');
            $legacy = $wpdb->get_row($wpdb->prepare('SELECT name,content FROM %i WHERE id=%s',$table,$id),ARRAY_A);
            if (!$legacy) zerobizo_library_deny();
            $content = base64_decode($legacy['content'],true);
            if ($content===false) zerobizo_library_deny();
            header('Content-Type: application/octet-stream');
            header('X-Content-Type-Options: nosniff');
            header("Content-Disposition: attachment; filename=download; filename*=UTF-8''" . rawurlencode($legacy['name']));
            header('Content-Length: ' . strlen($content));
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- This is an octet-stream attachment. Escaping would change the file bytes.
            echo $content;
            exit;
        }
    }
    zerobizo_library_deny();
}

foreach (array('redeem','order','fetch') as $zerobizo_library_operation) {
    add_action('admin_post_zb_library_' . $zerobizo_library_operation,'zerobizo_library_' . $zerobizo_library_operation);
    add_action('admin_post_nopriv_zb_library_' . $zerobizo_library_operation,'zerobizo_library_' . $zerobizo_library_operation);
}
unset($zerobizo_library_operation);

function zerobizo_library_admin() {
    global $wpdb;
    $table = zerobizo_library_table('files');
    $files = $wpdb->get_results($wpdb->prepare("SELECT label,version,bytes,category,access,downloads FROM %i
        WHERE state IN ('ready','archived') ORDER BY touched DESC LIMIT 100",$table),ARRAY_A);
    echo '<h2>' . esc_html(zerobizo_core_text('Filbibliotek','File library')) . '</h2><p>' .
        esc_html(zerobizo_core_text('Filer, kategorier og adgang administreres i Zerobizo på pc’en.','Manage files, categories and access in Zerobizo on the PC.')) . '</p>';
    if (!$files) return;
    $access = array('private'=>array('Privat','Private'),'public'=>array('Offentlig','Public'),'code'=>array('Adgang med kode','Access code'),
        'purchase'=>array('Kun køber','Purchaser only'));
    echo '<table class="widefat striped"><thead><tr>';
    foreach (array(array('Fil','File'),array('Kategori','Category'),array('Størrelse','Size'),array('Adgang','Access'),array('Hentninger','Downloads')) as $label) {
        echo '<th scope="col">' . esc_html(zerobizo_core_text(...$label)) . '</th>';
    }
    echo '</tr></thead><tbody>';
    foreach ($files as $file) {
        echo '<tr><td>' . esc_html(trim($file['label'] . ' ' . $file['version'])) . '</td><td>' . esc_html($file['category']) . '</td><td>' .
            esc_html(size_format((int)$file['bytes'],1)) . '</td><td>' . esc_html(zerobizo_core_text(...$access[$file['access']])) .
            '</td><td>' . esc_html($file['downloads']) . '</td></tr>';
    }
    echo '</tbody></table>';
}
