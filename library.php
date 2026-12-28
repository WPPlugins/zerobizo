<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- These API operations use custom library tables and need current access, version and transaction state.

function zerobizo_library_url($slug = '') {
    if (get_option('permalink_structure')) return home_url('/download/' . ($slug ? $slug . '/' : ''));
    return add_query_arg(array('zb_library'=>'1') + ($slug ? array('zb_category'=>$slug) : array()),home_url('/'));
}

function zerobizo_library_asset_url($id, $session = '') {
    return add_query_arg(array('action'=>'zb_library_fetch','id'=>$id) + ($session ? array('access_key'=>$session) : array()),admin_url('admin-post.php'));
}

function zerobizo_library_routes() {
    return array(
        'library-list'=>array('GET','zerobizo_library_list_api'),
        'library-delete'=>array('POST','zerobizo_library_delete'),
        'library-category'=>array('POST','zerobizo_library_save_category'),
        'library-start'=>array('POST','zerobizo_library_upload_start'),
        'library-part'=>array('POST','zerobizo_library_upload_part'),
        'library-finish'=>array('POST','zerobizo_library_finish'),
        'library-replace'=>array('POST','zerobizo_library_replace'),
        'library-versions'=>array('GET','zerobizo_library_versions'),
        'library-metadata'=>array('POST','zerobizo_library_save_file'),
        'library-code'=>array('POST','zerobizo_library_new_code'),
        'library-revoke'=>array('POST','zerobizo_library_revoke'),
        'library-zip'=>array('POST','zerobizo_library_make_zip'),
        'library-entitlement'=>array('POST','zerobizo_library_entitlement'),
        'library-purchase-files'=>array('POST','zerobizo_library_purchase_files'),
    );
}

function zerobizo_library_categories() {
    global $wpdb;
    $table = zerobizo_library_table('categories');
    return $wpdb->get_results($wpdb->prepare('SELECT slug,label,listed FROM %i ORDER BY label',$table),ARRAY_A) ?: array();
}

// Current and older desktop clients can be offered different installers.
function zerobizo_library_protected_releases($rows) {
    global $wpdb;
    $protected = array();
    foreach ($rows as $row) {
        if (!preg_match('/^zerobizo-setup-[0-9.]+\.exe$/D',$row['name'])) continue;
        foreach (array(true,false) as $supports_revision) {
            $latest = zerobizo_windows_latest_release($supports_revision);
            if ($wpdb->last_error) return zerobizo_news_v2_error('zb2_database',500);
            if (!$latest) continue;
            $args = array();
            wp_parse_str((string)wp_parse_url($latest['url'],PHP_URL_QUERY),$args);
            if (($args['action'] ?? '')==='zb_library_fetch' && zerobizo_library_id($args['id'] ?? '')) {
                $protected[$args['id']] = true;
            }
        }
        break;
    }
    return $protected;
}

function zerobizo_library_list_api($request) {
    global $wpdb;
    $files = zerobizo_library_table('files');
    $codes = zerobizo_library_table('codes');
    $categories = zerobizo_library_categories();
    foreach ($categories as &$category) $category['url'] = zerobizo_library_url($category['slug']);
    unset($category);
    $page = max(1,min(1000,absint($request['page'] ?? 1)));
    $query = is_string($request['q']) ? sanitize_text_field($request['q']) : '';
    $category = zerobizo_library_slug_valid($request['category']) ? $request['category'] : '';
    $purchase = $request['purchase']==='1';
    $like = '%' . $wpdb->esc_like(substr($query,0,180)) . '%';
    $rows = $wpdb->get_results($wpdb->prepare("SELECT id,name,label,version,category,bytes,access,state,kind,
        stable_id,replacement_for,downloads,created,touched,expires FROM %i
        WHERE (name LIKE %s OR label LIKE %s) AND (%s='' OR category=%s)
        AND (state IN ('ready','archived') OR (state='uploading' AND replacement_for=''))
        AND (%d=0 OR (access='purchase' AND kind='file' AND state='ready'))
        ORDER BY touched DESC,id DESC LIMIT 51 OFFSET %d",$files,$like,$like,$category,$category,(int)$purchase,($page-1)*50),ARRAY_A) ?: array();
    $keys = $wpdb->get_results($wpdb->prepare("SELECT k.id,k.file_id,k.hint,k.expires,k.max_uses,k.redeemed,k.revoked,
        COALESCE(latest.label,f.label) AS label
        FROM %i k JOIN %i f ON f.id=k.file_id
        LEFT JOIN %i latest ON latest.stable_id=COALESCE(NULLIF(f.stable_id,''),f.id)
            AND latest.state IN ('ready','archived') AND latest.replaced_by=''
        ORDER BY k.expires DESC LIMIT 100",$codes,$files,$files),ARRAY_A) ?: array();
    $limit = count($rows)>50;
    if ($limit) array_pop($rows);
    $protected = zerobizo_library_protected_releases($rows);
    if (is_wp_error($protected)) return $protected;
    foreach ($rows as &$row) {
        if (zerobizo_library_public_file($row)) $row['url'] = zerobizo_library_asset_url(zerobizo_library_stable_id($row));
        $row['release_protected'] = isset($protected[zerobizo_library_stable_id($row)]);
        $row['has_history'] = $row['replacement_for']!=='';
        unset($row['replacement_for']);
    }
    unset($row);
    $response = rest_ensure_response(array('files'=>$rows,'categories'=>$categories,'codes'=>$keys,'more'=>$limit,
        'url'=>zerobizo_library_url(),'page'=>$page,'delete_supported'=>true));
    $response->header('Cache-Control','private, no-store');
    return $response;
}

// Require the listed version, not an alias which now resolves to a different file.
function zerobizo_library_delete($request) {
    global $wpdb;
    $input = json_decode($request->get_body());
    if (!is_object($input) || !isset($input->ids) || !is_array($input->ids) || !$input->ids || count($input->ids)>1000) {
        return zerobizo_news_v2_error('zb_library_invalid',400);
    }
    $ids = $input->ids;
    $check_roots = property_exists($input,'roots');
    if ($check_roots && (!is_array($input->roots) || count($input->roots)!==count($ids))) {
        return zerobizo_news_v2_error('zb_library_invalid',400);
    }
    $selected = array();
    foreach ($ids as $i=>$id) {
        if (!zerobizo_library_id($id) || isset($selected[$id]) || ($check_roots && !zerobizo_library_id($input->roots[$i]))) {
            return zerobizo_news_v2_error('zb_library_invalid',400);
        }
        $selected[$id] = $check_roots ? $input->roots[$i] : '';
    }
    $files = zerobizo_library_table('files');
    $parts = zerobizo_library_table('parts');
    $codes = zerobizo_library_table('codes');
    $sessions = zerobizo_library_table('sessions');
    $orders = zerobizo_library_table('orders');
    // Earlier installations only required transactional files and codes. Never risk a partial deletion.
    foreach (array($files,$parts,$codes,$sessions,$orders) as $table) {
        $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s',$wpdb->esc_like($table)),ARRAY_A);
        if (!$status || strcasecmp($status['Engine'] ?? '','InnoDB')!==0) return zerobizo_news_v2_error('zb2_database',500);
    }
    if ($wpdb->query('START TRANSACTION')===false) return zerobizo_news_v2_error('zb2_database',500);
    $committed = false;
    try {
        $targets = $wpdb->get_results($wpdb->prepare(
            'SELECT id,stable_id,state,kind,name,replacement_for,replaced_by FROM %i
            WHERE id IN (' . implode(',',array_fill(0,count($ids),'%s')) . ') ORDER BY id FOR UPDATE',
            array_merge(array($files),$ids)),ARRAY_A);
        if ($wpdb->last_error || !is_array($targets)) return zerobizo_news_v2_error('zb2_database',500);
        if (count($targets)!==count($ids)) return zerobizo_news_v2_error('zb_library_conflict',409);
        $roots = array();
        foreach ($targets as $row) {
            $root = zerobizo_library_stable_id($row);
            $standalone = $row['state']==='uploading' && $row['kind']==='file' && $row['replacement_for']==='';
            if (!isset($selected[$row['id']]) || !zerobizo_library_id($root) || isset($roots[$root]) ||
                ($check_roots && $selected[$row['id']]!==$root) || $row['replaced_by']!=='' ||
                !in_array($row['kind'],array('file','temporary'),true) ||
                (!$standalone && !in_array($row['state'],array('ready','archived'),true)) ||
                ($row['kind']==='temporary' && $row['replacement_for']!=='')) {
                return zerobizo_news_v2_error('zb_library_conflict',409);
            }
            $roots[$root] = $row['id'];
        }
        $protected = zerobizo_library_protected_releases($targets);
        if (is_wp_error($protected)) return $protected;
        if (array_intersect_key($roots,$protected)) return zerobizo_news_v2_error('zb_library_release',409);
        // Verify a complete unbranched history. A staged replacement or inconsistent link blocks the batch.
        $keys = array_keys($roots);
        $history = $wpdb->get_results($wpdb->prepare(
            'SELECT id,stable_id,replaced_by,replacement_for,state,kind FROM %i
            WHERE id IN (' . implode(',',array_fill(0,count($keys),'%s')) . ')
            OR stable_id IN (' . implode(',',array_fill(0,count($keys),'%s')) . ') ORDER BY id FOR UPDATE',
            array_merge(array($files),$keys,$keys)),ARRAY_A);
        if ($wpdb->last_error || !is_array($history)) return zerobizo_news_v2_error('zb2_database',500);
        $remaining = array_column($history,null,'id');
        $versions = array();
        foreach ($roots as $root=>$id) {
            $next = '';
            while (isset($remaining[$id])) {
                $row = $remaining[$id];
                if (zerobizo_library_stable_id($row)!==$root || $row['replaced_by']!==$next ||
                    ($next!=='' && ($row['state']!=='superseded' || $row['kind']!=='file'))) {
                    return zerobizo_news_v2_error('zb_library_conflict',409);
                }
                unset($remaining[$id]);
                $versions[$id] = true;
                $next = $id;
                $id = $row['replacement_for'];
            }
            if ($id!=='' || $next!==$root) return zerobizo_news_v2_error('zb_library_conflict',409);
        }
        if ($remaining) return zerobizo_news_v2_error('zb_library_conflict',409);
        $all = array_keys($versions);
        $children = $wpdb->get_col($wpdb->prepare(
            'SELECT id FROM %i WHERE replacement_for IN (' . implode(',',array_fill(0,count($all),'%s')) . ') FOR UPDATE',
            array_merge(array($files),$all)));
        if ($wpdb->last_error) return zerobizo_news_v2_error('zb2_database',500);
        if (array_diff($children,$all)) return zerobizo_news_v2_error('zb_library_conflict',409);
        // Purchase grants identify the exact sold version. Access may have changed since that sale.
        $grants = $wpdb->get_col($wpdb->prepare('SELECT files FROM %i WHERE expires>%d FOR UPDATE',$orders,time()));
        if ($wpdb->last_error) return zerobizo_news_v2_error('zb2_database',500);
        foreach ($grants as $grant) {
            $rights = json_decode($grant);
            if (!is_array($rights)) return zerobizo_news_v2_error('zb_library_purchase',409);
            foreach ($rights as $right) {
                if (!is_string($right) || isset($versions[$right])) return zerobizo_news_v2_error('zb_library_purchase',409);
            }
        }
        // Lock code issuance and redemption before removing sessions, even when there are none yet.
        $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE file_id IN (' . implode(',',array_fill(0,count($all),'%s')) . ') FOR UPDATE',
            array_merge(array($codes),$all)));
        if ($wpdb->last_error) return zerobizo_news_v2_error('zb2_database',500);
        // A purchase session can share the same grant_id as a code.
        if ($wpdb->query($wpdb->prepare(
            "DELETE s FROM %i s INNER JOIN %i c ON c.id=s.grant_id WHERE s.kind='code' AND c.file_id IN (" .
            implode(',',array_fill(0,count($all),'%s')) . ')',
            array_merge(array($sessions,$codes),$all)))===false) return zerobizo_news_v2_error('zb2_database',500);
        foreach (array($codes,$parts) as $table) {
            if ($wpdb->query($wpdb->prepare('DELETE FROM %i WHERE file_id IN (' . implode(',',array_fill(0,count($all),'%s')) . ')',
                array_merge(array($table),$all)))===false) {
                return zerobizo_news_v2_error('zb2_database',500);
            }
        }
        $deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE id IN (' . implode(',',array_fill(0,count($all),'%s')) . ')',
            array_merge(array($files),$all)));
        if ($deleted!==count($all) || $wpdb->query('COMMIT')===false) return zerobizo_news_v2_error('zb2_database',500);
        $committed = true;
    } finally {
        if (!$committed) $wpdb->query('ROLLBACK');
    }
    if (function_exists('w3tc_flush_all')) w3tc_flush_all();
    $response = rest_ensure_response(array('ok'=>true,'deleted'=>count($ids),'ids'=>$ids));
    $response->header('Cache-Control','private, no-store');
    return $response;
}

function zerobizo_library_save_category($request) {
    global $wpdb;
    $slug = $request['slug'];
    $label = $request['label'];
    $listed = $request['listed'];
    if (!zerobizo_library_slug_valid($slug) || !is_string($label) || strlen($label)>480 || !is_bool($listed)) return zerobizo_news_v2_error('zb_library_invalid',400);
    $label = sanitize_text_field($label);
    if (!$label) return zerobizo_news_v2_error('zb_library_invalid',400);
    $table = zerobizo_library_table('categories');
    $ok = $wpdb->query($wpdb->prepare('INSERT INTO %i (slug,label,listed) VALUES (%s,%s,%d)
        ON DUPLICATE KEY UPDATE label=VALUES(label),listed=VALUES(listed)',$table,$slug,$label,(int)$listed));
    if ($ok && function_exists('w3tc_flush_all')) w3tc_flush_all();
    return $ok===false ? zerobizo_news_v2_error('zb2_database',500) : array('url'=>zerobizo_library_url($slug));
}

function zerobizo_library_save_file($request) {
    global $wpdb;
    $file = zerobizo_library_file($request['id']);
    $label = $request['label'];
    $version = $request['version'];
    $category = $request['category'];
    $access = $request['access'];
    $state = $request['state'];
    if (!$file || !in_array($file['state'],array('ready','archived'),true) ||
        !is_string($label) || strlen($label)>480 || !is_string($version) || strlen($version)>40 ||
        !is_string($category) || ($category!=='' && (!zerobizo_library_slug_valid($category) || !zerobizo_library_category($category))) ||
        !in_array($access,array('private','public','code','purchase'),true) || !in_array($state,array('ready','archived'),true) ||
        ($file['kind']==='temporary' && !in_array($access,array('private','code'),true))) return zerobizo_news_v2_error('zb_library_invalid',400);
    if ($access==='public' && (!$category || empty(zerobizo_library_category($category)['listed']))) return zerobizo_news_v2_error('zb_library_category',400);
    $label = sanitize_text_field($label);
    if (!$label) return zerobizo_news_v2_error('zb_library_invalid',400);
    $files = zerobizo_library_table('files');
    $codes = zerobizo_library_table('codes');
    if ($wpdb->query('START TRANSACTION')===false) return zerobizo_news_v2_error('zb2_database',500);
    $committed = false;
    try {
        $file = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%s FOR UPDATE',$files,$file['id']),ARRAY_A);
        if (!$file || !in_array($file['state'],array('ready','archived'),true)) return zerobizo_news_v2_error('zb_library_conflict',409);
        $ok = $wpdb->update($files,array('label'=>$label,'version'=>sanitize_text_field($version),
            'category'=>$category,'access'=>$access,'state'=>$state,'touched'=>time()),array('id'=>$file['id']));
        if ($ok===false) return zerobizo_news_v2_error('zb2_database',500);
        if ($ok && $file['access']==='code' && ($access!=='code' || $state==='archived')) {
            $stable = zerobizo_library_stable_id($file);
            $changed = $wpdb->query($wpdb->prepare('UPDATE %i c INNER JOIN %i f ON f.id=c.file_id
                SET c.revoked=1 WHERE f.id=%s OR f.stable_id=%s',$codes,$files,$stable,$stable));
            if ($changed===false) return zerobizo_news_v2_error('zb2_database',500);
        }
        $committed = $wpdb->query('COMMIT')!==false;
        if (!$committed) return zerobizo_news_v2_error('zb2_database',500);
    } finally {
        if (!$committed) $wpdb->query('ROLLBACK');
    }
    if ($ok && ($access==='public' || $file['access']==='public') && function_exists('w3tc_flush_all')) w3tc_flush_all();
    return array('ok'=>true);
}

function zerobizo_library_replace($request) {
    global $wpdb;
    $id = $request['id'];
    $upload_id = $request['upload_id'];
    $version = $request['version'];
    if (!zerobizo_library_id($id) || !zerobizo_library_id($upload_id) || $id===$upload_id ||
        !is_string($version) || strlen($version)>40) return zerobizo_news_v2_error('zb_library_invalid',400);
    $table = zerobizo_library_table('files');
    if ($wpdb->query('START TRANSACTION')===false) return zerobizo_news_v2_error('zb2_database',500);
    $committed = false;
    try {
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE id IN (%s,%s) ORDER BY id FOR UPDATE',$table,$id,$upload_id),OBJECT_K);
        $target = isset($rows[$id]) ? (array)$rows[$id] : null;
        $upload = isset($rows[$upload_id]) ? (array)$rows[$upload_id] : null;
        if (!$target || !$upload || $target['kind']!=='file' || $upload['kind']!=='file' || $upload['replacement_for']!==$id) {
            return zerobizo_news_v2_error('zb_library_invalid',400);
        }
        $stable = zerobizo_library_stable_id($target);
        if ($target['replaced_by']===$upload_id) {
            $current = zerobizo_library_current($id);
            if (!$current) return zerobizo_news_v2_error('zb2_database',500);
            return array('id'=>$current['id'],'previous_id'=>$id,'stable_id'=>$stable,'name'=>$current['name'],'version'=>$current['version']);
        }
        if (!zerobizo_library_available($target) || $target['state']==='superseded') return zerobizo_news_v2_error('zb_library_conflict',409);
        if ($upload['state']!=='staged') return zerobizo_news_v2_error('zb_library_incomplete',409);
        $version = sanitize_text_field($version);
        $label = $target['label'];
        if ($label===wp_html_excerpt($target['name'],150,'')) $label = wp_html_excerpt($upload['name'],150,'');
        $updated = $wpdb->update($table,array('state'=>'superseded','replaced_by'=>$upload_id),array('id'=>$id,'replaced_by'=>''));
        if ($updated!==1) return zerobizo_news_v2_error('zb2_database',500);
        $promoted = $wpdb->update($table,array('label'=>$label,'version'=>$version,'category'=>$target['category'],
            'access'=>$target['access'],'state'=>$target['state'],'stable_id'=>$stable,'touched'=>time()),
            array('id'=>$upload_id,'state'=>'staged'));
        $committed = $promoted===1 && $wpdb->query('COMMIT')!==false;
        if (!$committed) return zerobizo_news_v2_error('zb2_database',500);
    } finally {
        if (!$committed) $wpdb->query('ROLLBACK');
    }
    if ($target['access']==='public' && function_exists('w3tc_flush_all')) w3tc_flush_all();
    return array('id'=>$upload_id,'previous_id'=>$id,'stable_id'=>$stable,'name'=>$upload['name'],'version'=>$version);
}

function zerobizo_library_versions($request) {
    global $wpdb;
    $file = zerobizo_library_current($request['id']);
    if (!$file || $file['kind']!=='file') return zerobizo_news_v2_error('zb_library_unavailable',404);
    $table = zerobizo_library_table('files');
    $stable = zerobizo_library_stable_id($file);
    $rows = $wpdb->get_results($wpdb->prepare("SELECT id,name,version,bytes,created,state,replacement_for FROM %i
        WHERE (id=%s OR stable_id=%s) AND state IN ('superseded','ready','archived')",$table,$stable,$stable),OBJECT_K);
    if ($rows===null) return zerobizo_news_v2_error('zb2_database',500);
    $versions = array();
    $id = $file['id'];
    while (isset($rows[$id])) {
        $row = (array)$rows[$id];
        unset($rows[$id]);
        $id = $row['replacement_for'];
        unset($row['replacement_for']);
        $versions[] = $row;
    }
    $response = rest_ensure_response(array('versions'=>$versions,'current_id'=>$file['id']));
    $response->header('Cache-Control','private, no-store');
    return $response;
}

function zerobizo_library_new_code($request) {
    global $wpdb;
    $file = zerobizo_library_current($request['file_id']);
    $hours = $request['hours'];
    $uses = $request['uses'];
    if (!zerobizo_library_available($file) || $file['state']!=='ready' || $file['access']!=='code' ||
        !is_int($hours) || $hours<1 || $hours>720 || !is_int($uses) || $uses<1 || $uses>500) {
        return zerobizo_news_v2_error('zb_library_invalid',400);
    }
    $code = strtoupper(bin2hex(random_bytes(10)));
    $key = bin2hex(random_bytes(16));
    $expires = time()+$hours*HOUR_IN_SECONDS;
    if ($file['expires']) $expires = min((int)$file['expires'],$expires);
    $files = zerobizo_library_table('files');
    $codes = zerobizo_library_table('codes');
    $inserted = zerobizo_library_locked_write($files,$file['id'],static function ($current) use ($wpdb,$codes,$key,$code,$expires,$uses) {
        if (!zerobizo_library_available($current) || $current['state']!=='ready' || $current['access']!=='code') return 0;
        return $wpdb->insert($codes,array('id'=>$key,'digest'=>zerobizo_library_code_digest($code),'hint'=>substr($code,-4),
            'file_id'=>zerobizo_library_stable_id($current),'expires'=>$expires,'max_uses'=>$uses));
    });
    if ($inserted!==1) return zerobizo_news_v2_error($inserted===false ? 'zb2_database' : 'zb_library_conflict',$inserted===false ? 500 : 409);
    return array('code'=>implode('-',str_split($code,5)),'url'=>zerobizo_library_url(),'expires'=>$expires);
}

function zerobizo_library_revoke($request) {
    global $wpdb;
    if (!zerobizo_library_id($request['id'])) return zerobizo_news_v2_error('zb_library_invalid',400);
    $ok = $wpdb->update(zerobizo_library_table('codes'),array('revoked'=>1),array('id'=>$request['id']));
    return $ok===false ? zerobizo_news_v2_error('zb2_database',500) : array('ok'=>true);
}

function zerobizo_library_code_digest($code) {
    return hash_hmac('sha256','zerobizo-download:' . $code,wp_salt('auth'));
}

function zerobizo_library_new_session($kind,$grant_id,$until) {
    global $wpdb;
    $key = bin2hex(random_bytes(32));
    $sessions = zerobizo_library_table('sessions');
    $new = array('digest'=>hash('sha256',$key),'grant_id'=>$grant_id,
        'kind'=>$kind,'expires'=>min(time()+15*MINUTE_IN_SECONDS,$until));
    if ($kind==='code') {
        $ok = zerobizo_library_locked_write(zerobizo_library_table('codes'),$grant_id,static function ($code) use ($wpdb,$sessions,$new) {
            if ($code['revoked'] || $code['expires']<=time() || $code['redeemed']>=$code['max_uses']) return 0;
            return $wpdb->insert($sessions,$new);
        });
    } else {
        $ok = $wpdb->insert($sessions,$new);
    }
    return $ok ? $key : '';
}

function zerobizo_library_purchase_files($request) {
    $ids = $request['ids'];
    if (!is_array($ids) || count($ids)>100) return zerobizo_news_v2_error('zb_library_invalid',400);
    $rows = array();
    foreach (array_unique($ids) as $id) {
        $file = zerobizo_library_file($id);
        if (!zerobizo_library_available($file) || $file['state']!=='ready' || $file['access']!=='purchase' || $file['kind']!=='file') {
            return zerobizo_news_v2_error('zb_library_purchase',409);
        }
        $rows[] = array('id'=>$file['id'],'name'=>$file['name'],'library'=>true);
    }
    return array('files'=>$rows);
}

function zerobizo_library_entitlement($request) {
    global $wpdb;
    $digest = $request['digest'];
    $recipient = zerobizo_news_v2_email($request['recipient']);
    $title = $request['name'];
    $receipt = $request['receipt'];
    $ids = $request['files'];
    if (!zerobizo_library_digest($digest) || !$recipient || !is_string($title) || strlen($title)>500 || !is_int($receipt) ||
        !is_array($ids) || !$ids || count($ids)>20) return zerobizo_news_v2_error('zb_library_invalid',400);
    // Serialize the sale of a specific version with deletion of that version's entire history.
    $files = zerobizo_library_table('files');
    $locked = array_filter($ids,'zerobizo_library_id');
    sort($locked,SORT_STRING);
    if ($wpdb->query('START TRANSACTION')===false) return zerobizo_news_v2_error('zb2_database',500);
    $committed = false;
    try {
        foreach (array_unique($locked) as $file_id) {
            $found = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id=%s FOR UPDATE',$files,$file_id));
            if ($wpdb->last_error) return zerobizo_news_v2_error('zb2_database',500);
            if ($found!==$file_id) return zerobizo_news_v2_error('zb_library_purchase',409);
        }
        $result = zerobizo_library_store_entitlement($ids,$digest,$recipient,$title,$receipt);
        if (is_wp_error($result)) return $result;
        $committed = $wpdb->query('COMMIT')!==false;
        return $committed ? $result : zerobizo_news_v2_error('zb2_database',500);
    } finally {
        if (!$committed) $wpdb->query('ROLLBACK');
    }
}

function zerobizo_library_store_entitlement($ids,$digest,$recipient,$title,$receipt) {
    global $wpdb;
    $legacy = zerobizo_news_v2_table('digital_files');
    $file_ids = array();
    foreach ($ids as $id) {
        if (zerobizo_library_id($id)) {
            if (!zerobizo_library_order_file($id)) return zerobizo_news_v2_error('zb_library_purchase',409);
        } elseif (!zerobizo_digital_id($id) || !$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id=%s',$legacy,$id))) {
            return zerobizo_news_v2_error('zb_library_purchase',409);
        }
        $file_ids[] = $id;
    }
    $id = bin2hex(random_bytes(16));
    $stored = $wpdb->insert(zerobizo_library_table('orders'),array('id'=>$id,'digest'=>$digest,'recipient'=>$recipient,
        'receipt'=>(string)$receipt,'title'=>sanitize_text_field($title),'files'=>wp_json_encode(array_values(array_unique($file_ids))),
        'expires'=>time()+7*DAY_IN_SECONDS));
    if (!$stored) return zerobizo_news_v2_error('zb2_database',500);
    return array('url'=>admin_url('admin-post.php?action=zb_library_order','https'));
}
