<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Storage uses custom tables. Upload state, file bytes and access metadata must reflect committed changes immediately.

const ZEROBIZO_LIBRARY_PART = 524288;
const ZEROBIZO_LIBRARY_LIMIT = 268435456;

function zerobizo_library_table($table) {
    global $wpdb;
    return $wpdb->prefix . 'zb_library_' . $table;
}

function zerobizo_library_install() {
    global $wpdb;
    if (get_option('zerobizo_library_schema') === '2') return;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $files = zerobizo_library_table('files');
    $parts = zerobizo_library_table('parts');
    $categories = zerobizo_library_table('categories');
    $codes = zerobizo_library_table('codes');
    $sessions = zerobizo_library_table('sessions');
    $orders = zerobizo_library_table('orders');
    $collation = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $categories (
        slug varchar(80) NOT NULL,
        label varchar(160) NOT NULL,
        listed tinyint unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY  (slug)
    ) $collation;");
    dbDelta("CREATE TABLE $files (
        id char(32) NOT NULL,
        name varchar(250) NOT NULL,
        label varchar(160) NOT NULL,
        version varchar(40) NOT NULL DEFAULT '',
        category varchar(80) NOT NULL DEFAULT '',
        bytes bigint unsigned NOT NULL,
        manifest char(64) NOT NULL,
        access varchar(12) NOT NULL DEFAULT 'private',
        state varchar(12) NOT NULL DEFAULT 'uploading',
        kind varchar(12) NOT NULL DEFAULT 'file',
        stable_id char(32) NOT NULL DEFAULT '',
        replacement_for char(32) NOT NULL DEFAULT '',
        replaced_by char(32) NOT NULL DEFAULT '',
        downloads bigint unsigned NOT NULL DEFAULT 0,
        created bigint unsigned NOT NULL,
        touched bigint unsigned NOT NULL,
        expires bigint unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY  (id),
        KEY listing (category,state,access),
        KEY state_time (state,touched),
        KEY expires (expires),
        KEY manifest (manifest),
        KEY lineage (stable_id,state),
        KEY replacement_target (replacement_for,manifest)
    ) $collation;");
    dbDelta("CREATE TABLE $parts (
        file_id char(32) NOT NULL,
        part int unsigned NOT NULL,
        digest char(64) NOT NULL,
        content mediumtext NOT NULL,
        PRIMARY KEY  (file_id,part)
    ) $collation;");
    dbDelta("CREATE TABLE $codes (
        id char(32) NOT NULL,
        digest char(64) NOT NULL,
        file_id char(32) NOT NULL,
        hint varchar(12) NOT NULL,
        expires bigint unsigned NOT NULL,
        max_uses int unsigned NOT NULL,
        redeemed int unsigned NOT NULL DEFAULT 0,
        revoked tinyint unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY  (id),
        UNIQUE KEY digest (digest),
        KEY file_id (file_id),
        KEY expires (expires)
    ) $collation;");
    dbDelta("CREATE TABLE $sessions (
        digest char(64) NOT NULL,
        grant_id char(32) NOT NULL,
        kind varchar(10) NOT NULL,
        expires bigint unsigned NOT NULL,
        PRIMARY KEY  (digest),
        KEY expires (expires)
    ) $collation;");
    dbDelta("CREATE TABLE $orders (
        id char(32) NOT NULL,
        digest char(64) NOT NULL,
        receipt varchar(80) NOT NULL,
        recipient varchar(254) NOT NULL,
        title varchar(160) NOT NULL,
        files text NOT NULL,
        expires bigint unsigned NOT NULL,
        challenge char(64) NOT NULL DEFAULT '',
        challenge_until bigint unsigned NOT NULL DEFAULT 0,
        attempts int unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY  (id),
        UNIQUE KEY digest (digest),
        KEY expires (expires)
    ) $collation;");
    foreach (array($files,$parts,$categories,$codes,$sessions,$orders) as $table) {
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table))) !== $table) return;
    }
    $columns = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i',$files));
    if (array_diff(array('stable_id','replacement_for','replaced_by'),$columns)) return;
    foreach (array($files,$codes) as $table) {
        $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s',$wpdb->esc_like($table)),ARRAY_A);
        if (!$status) return;
        if (strcasecmp($status['Engine'] ?? '','InnoDB')===0) continue;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- dbDelta cannot convert the table engine, which is required for atomic file replacement and access updates.
        if ($wpdb->query($wpdb->prepare('ALTER TABLE %i ENGINE=InnoDB',$table))===false) return;
    }
    update_option('zerobizo_library_schema','2',false);
}
add_action('init','zerobizo_library_install',8);

function zerobizo_library_id($value) {
    return is_string($value) && preg_match('/^[a-f0-9]{32}$/D',$value);
}

function zerobizo_library_digest($value) {
    return is_string($value) && preg_match('/^[a-f0-9]{64}$/D',$value);
}

function zerobizo_library_slug_valid($value) {
    return is_string($value) && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D',$value) && strlen($value)<=80;
}

function zerobizo_library_file($id) {
    global $wpdb;
    if (!zerobizo_library_id($id)) return null;
    $files = zerobizo_library_table('files');
    return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%s',$files,$id),ARRAY_A);
}

function zerobizo_library_stable_id($file) {
    return ($file['stable_id'] ?? '') ?: $file['id'];
}

function zerobizo_library_current($id) {
    global $wpdb;
    $file = zerobizo_library_file($id);
    if (!$file) return null;
    if (in_array($file['state'],array('ready','archived'),true)) return $file;
    if ($file['state']!=='superseded') return null;
    $files = zerobizo_library_table('files');
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE stable_id=%s AND replaced_by=''
        AND state IN ('ready','archived') LIMIT 1",$files,zerobizo_library_stable_id($file)),ARRAY_A);
}

function zerobizo_library_available($row) {
    return $row && in_array($row['state'],array('ready','archived','superseded'),true) &&
        (!$row['expires'] || (int)$row['expires']>time());
}

function zerobizo_library_filename_version($name) {
    $base = pathinfo($name,PATHINFO_FILENAME);
    if (!preg_match_all('/(?<![A-Za-z0-9.])v?([0-9]+(?:\.[0-9]+){1,3}(?:-(?:alpha|beta|rc)(?:[.-]?[0-9]+)?)?)(?![A-Za-z0-9.])/i',$base,$matches)) return '';
    $version = end($matches[1]);
    return strlen($version)<=40 ? $version : '';
}

function zerobizo_library_category($slug) {
    global $wpdb;
    $categories = zerobizo_library_table('categories');
    return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE slug=%s',$categories,$slug),ARRAY_A);
}

// Keep the parent locked until a dependent row is committed. A missing or changed
// parent returns 0, a database failure returns false, and a successful write returns 1.
function zerobizo_library_locked_write($table,$id,$write) {
    global $wpdb;
    if ($wpdb->query('START TRANSACTION')===false) return false;
    $committed = false;
    try {
        $parent = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%s FOR UPDATE',$table,$id),ARRAY_A);
        if ($wpdb->last_error) return false;
        if (!$parent) return 0;
        $result = $write($parent);
        if ($result!==1) return $result;
        $committed = $wpdb->query('COMMIT')!==false;
        return $committed ? 1 : false;
    } finally {
        if (!$committed) $wpdb->query('ROLLBACK');
    }
}

function zerobizo_library_upload_start($request) {
    global $wpdb;
    $name = $request['name'];
    $manifest = $request['manifest'];
    $bytes = $request['bytes'];
    $replacement_for = $request['replacement_for'] ?? '';
    $version = $request['version'] ?? null;
    if (!is_int($bytes) || $bytes<1 || $bytes>ZEROBIZO_LIBRARY_LIMIT || !zerobizo_library_digest($manifest) ||
        !is_string($name) || strlen($name)>720 || ($replacement_for!=='' && !zerobizo_library_id($replacement_for)) ||
        ($version!==null && (!is_string($version) || strlen($version)>40))) return zerobizo_news_v2_error('zb_library_invalid',400);
    $name = sanitize_file_name($name);
    $allowed = array('zip','exe','msi','pdf','txt','csv','json','png','jpg','jpeg','webp','mp3','wav','flac','ogg','m4a','mp4','docx','xlsx','pptx','epub');
    if (!$name || !in_array(strtolower(pathinfo($name,PATHINFO_EXTENSION)),$allowed,true)) return zerobizo_news_v2_error('zb_library_type',400);
    if (strlen($name)>240) return zerobizo_news_v2_error('zb_library_invalid',400);
    $files = zerobizo_library_table('files');
    $parts = zerobizo_library_table('parts');
    $row = $wpdb->get_row($wpdb->prepare("SELECT id,state FROM %i WHERE name=%s AND manifest=%s AND bytes=%d
        AND replacement_for=%s AND (state IN ('uploading','ready') OR (%d=1 AND state IN ('staged','archived','superseded')))
        AND kind='file' ORDER BY CASE WHEN state='uploading' THEN 1 ELSE 0 END, created DESC LIMIT 1",
        $files,$name,$manifest,$bytes,$replacement_for,(int)($replacement_for!=='')),ARRAY_A);
    if (!$row) {
        $id = bin2hex(random_bytes(16));
        $new = array('id'=>$id,'name'=>$name,'label'=>wp_html_excerpt($name,150,''),
            'version'=>$version===null ? zerobizo_library_filename_version($name) : sanitize_text_field($version),
            'replacement_for'=>$replacement_for,'bytes'=>$bytes,'manifest'=>$manifest,
            'created'=>time(),'touched'=>time());
        if ($replacement_for) {
            $written = zerobizo_library_locked_write($files,$replacement_for,static function ($target) use ($wpdb,$files,$new) {
                if (!zerobizo_library_available($target) || $target['state']==='superseded' || $target['kind']!=='file') return 0;
                return $wpdb->insert($files,$new);
            });
            if ($written===false) return zerobizo_news_v2_error('zb2_database',500);
            if ($written!==1) return zerobizo_news_v2_error('zb_library_conflict',409);
        } elseif (!$wpdb->insert($files,$new)) return zerobizo_news_v2_error('zb2_database',500);
        $row = array('id'=>$id,'state'=>'uploading');
    }
    $uploaded = $wpdb->get_col($wpdb->prepare('SELECT part FROM %i WHERE file_id=%s ORDER BY part',$parts,$row['id']));
    if ($row['state']==='uploading' || $row['state']==='staged') {
        $wpdb->update($files,array('touched'=>time()),array('id'=>$row['id'],'state'=>$row['state']));
    }
    if ($row['state']!=='uploading') $row['state'] = 'ready';
    return $row + array('uploaded'=>array_map('intval',$uploaded));
}

function zerobizo_library_upload_part($request) {
    global $wpdb;
    $id = $request['id'];
    $part = $request['part'];
    $digest = $request['digest'];
    $data = $request['data'];
    if (!zerobizo_library_id($id) || !is_int($part) || $part<0 || !zerobizo_library_digest($digest) ||
        !is_string($data) || strlen($data)>699052) return zerobizo_news_v2_error('zb_library_invalid',400);
    $file = zerobizo_library_file($id);
    if (!$file || $file['state']!=='uploading' || $file['kind']!=='file') return zerobizo_news_v2_error('zb_library_unavailable',409);
    $length = min(ZEROBIZO_LIBRARY_PART,(int)$file['bytes']-$part*ZEROBIZO_LIBRARY_PART);
    $binary = base64_decode($data,true);
    if ($length<1 || $binary===false || strlen($binary)!==$length ||
        !hash_equals($digest,hash('sha256',$binary))) return zerobizo_news_v2_error('zb_library_invalid',400);
    $parts = zerobizo_library_table('parts');
    $files = zerobizo_library_table('files');
    $written = zerobizo_library_locked_write($files,$id,static function ($parent) use ($wpdb,$files,$parts,$id,$part,$digest,$binary) {
        if ($parent['state']!=='uploading' || $parent['kind']!=='file') return 0;
        $added = $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (file_id,part,digest,content) VALUES (%s,%d,%s,%s)',
            $parts,$id,$part,$digest,base64_encode($binary)));
        if ($added===false) return false;
        if (!$added && $wpdb->get_var($wpdb->prepare('SELECT digest FROM %i WHERE file_id=%s AND part=%d',$parts,$id,$part))!==$digest) {
            return $wpdb->last_error ? false : 0;
        }
        return $wpdb->update($files,array('touched'=>time()),array('id'=>$id,'state'=>'uploading'))===false ? false : 1;
    });
    if ($written===false) return zerobizo_news_v2_error('zb2_database',500);
    if ($written!==1) return zerobizo_news_v2_error('zb_library_unavailable',409);
    return array('ok'=>true);
}

function zerobizo_library_finish($request) {
    global $wpdb;
    $file = zerobizo_library_file($request['id']);
    if (!$file || !in_array($file['state'],array('uploading','ready','staged','archived','superseded'),true) || $file['kind']!=='file') {
        return zerobizo_news_v2_error('zb_library_unavailable',409);
    }
    if ($file['state']!=='uploading') return array('id'=>$file['id']);
    $parts = zerobizo_library_table('parts');
    $rows = $wpdb->get_results($wpdb->prepare('SELECT part,digest FROM %i WHERE file_id=%s ORDER BY part',$parts,$file['id']),ARRAY_A);
    $expected = (int)ceil((int)$file['bytes']/ZEROBIZO_LIBRARY_PART);
    if (count($rows)!==$expected || array_map('intval',array_column($rows,'part'))!==range(0,$expected-1) ||
        !hash_equals($file['manifest'],hash('sha256',implode('',array_column($rows,'digest'))))) {
        return zerobizo_news_v2_error('zb_library_incomplete',409);
    }
    $state = $file['replacement_for'] ? 'staged' : 'ready';
    $updated = $wpdb->update(zerobizo_library_table('files'),array('state'=>$state,'touched'=>time()),array('id'=>$file['id'],'state'=>'uploading'));
    return $updated===false ? zerobizo_news_v2_error('zb2_database',500) : array('id'=>$file['id']);
}

function zerobizo_library_each_part($file, $consumer) {
    global $wpdb;
    $parts = zerobizo_library_table('parts');
    $count = (int)ceil((int)$file['bytes']/ZEROBIZO_LIBRARY_PART);
    for ($i=0;$i<$count;$i++) {
        $data = $wpdb->get_var($wpdb->prepare('SELECT content FROM %i WHERE file_id=%s AND part=%d',$parts,$file['id'],$i));
        if ($data===null) return false;
        $bytes = base64_decode($data,true);
        if ($bytes===false || strlen($bytes)!==min(ZEROBIZO_LIBRARY_PART,(int)$file['bytes']-$i*ZEROBIZO_LIBRARY_PART) ||
            $consumer($bytes)===false) return false;
    }
    return true;
}

function zerobizo_library_stream($file) {
    global $wpdb;
    if (!zerobizo_library_available($file)) return false;
    $files = zerobizo_library_table('files');
    $wpdb->query($wpdb->prepare('UPDATE %i SET downloads=downloads+1 WHERE id=%s',$files,$file['id']));
    zerobizo_library_access_headers();
    status_header(200);
    header('Content-Type: application/octet-stream');
    header("Content-Disposition: attachment; filename=download; filename*=UTF-8''" . rawurlencode($file['name']));
    header('Content-Length: ' . (int)$file['bytes']);
    header('X-Content-Type-Options: nosniff');
    header('X-Accel-Buffering: no');
    zerobizo_library_each_part($file,function ($content) {
        if ($content===false || connection_aborted()) return false;
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- This is an octet-stream attachment. Escaping would change the file bytes.
        echo $content;
    });
    exit;
}

add_action('zerobizo_news_lifecycle',function () {
    global $wpdb;
    $files = zerobizo_library_table('files');
    $parts = zerobizo_library_table('parts');
    foreach (array('sessions','orders','codes') as $type) {
        $table = zerobizo_library_table($type);
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE expires<=%d',$table,time()-($type==='codes' ? 30*DAY_IN_SECONDS : 0)));
    }
    $dead = $wpdb->get_col($wpdb->prepare("SELECT id FROM %i WHERE
        (kind='temporary' AND expires>0 AND expires<=%d) OR
        (state IN ('uploading','staged') AND touched<%d) ORDER BY touched LIMIT 50",$files,time(),time()-2*DAY_IN_SECONDS));
    foreach ($dead as $id) {
        $changed = $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE id=%s AND (
            (kind='temporary' AND expires>0 AND expires<=%d) OR (state IN ('uploading','staged') AND touched<%d))",
            $files,$id,time(),time()-2*DAY_IN_SECONDS));
        if ($changed) $wpdb->delete($parts,array('file_id'=>$id));
    }
    $wpdb->query($wpdb->prepare('DELETE p FROM %i p LEFT JOIN %i f ON f.id=p.file_id WHERE f.id IS NULL',$parts,$files));
});
