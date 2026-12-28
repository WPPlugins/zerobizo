<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Temporary ZIP parts are written to the private library tables before their manifest is published.

function zerobizo_library_make_zip($request) {
    global $wpdb;
    $ids = $request['ids'];
    $label = $request['label'];
    $hours = $request['hours'];
    if (!is_array($ids) || !$ids || count($ids)>20 || !is_string($label) || strlen($label)>480 ||
        !is_int($hours) || $hours<1 || $hours>168) return zerobizo_news_v2_error('zb_library_invalid',400);
    $label = sanitize_text_field($label);
    if (!$label) return zerobizo_news_v2_error('zb_library_invalid',400);
    $sources = array();
    $size = 0;
    foreach (array_unique($ids) as $id) {
        $file = zerobizo_library_file($id);
        if (!zerobizo_library_available($file) || $file['state']!=='ready' || $file['kind']!=='file') return zerobizo_news_v2_error('zb_library_unavailable',409);
        $sources[] = $file;
        $size += (int)$file['bytes']+600;
    }
    if ($size>ZEROBIZO_LIBRARY_LIMIT) return zerobizo_news_v2_error('zb_library_size',400);
    $tmp = realpath(sys_get_temp_dir());
    if (!$tmp) return zerobizo_news_v2_error('zb_library_unavailable',500);
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Server-provided path is canonicalized with realpath before comparison.
    $document_root = wp_unslash($_SERVER['DOCUMENT_ROOT'] ?? ABSPATH);
    foreach (array(ABSPATH,$document_root) as $root) {
        $path = realpath($root);
        if ($path && strpos(strtolower(rtrim(str_replace('\\','/',$tmp),'/').'/'),
            strtolower(rtrim(str_replace('\\','/',$path),'/').'/'))===0) return zerobizo_news_v2_error('zb_library_unavailable',500);
    }
    $stream = fopen('php://temp/maxmemory:524288','w+b');
    if (!$stream) return zerobizo_news_v2_error('zb_library_unavailable',500);
    try {
        $bytes = zerobizo_library_write_zip($stream,$sources);
        if (!$bytes || $bytes>ZEROBIZO_LIBRARY_LIMIT || !rewind($stream)) return zerobizo_news_v2_error('zb_library_unavailable',500);
        $file_id = bin2hex(random_bytes(16));
        $files = zerobizo_library_table('files');
        $parts = zerobizo_library_table('parts');
        $expires = time()+$hours*HOUR_IN_SECONDS;
        $name = sanitize_file_name($label . '.zip') ?: 'download.zip';
        $inserted = $wpdb->insert($files,array('id'=>$file_id,'name'=>$name,'label'=>$label,
            'bytes'=>$bytes,'manifest'=>str_repeat('0',64),'kind'=>'temporary','created'=>time(),'touched'=>time(),'expires'=>$expires));
        if (!$inserted) return zerobizo_news_v2_error('zb2_database',500);
        $manifest = hash_init('sha256');
        $stored = true;
        for ($i=0;$i<(int)ceil($bytes/ZEROBIZO_LIBRARY_PART);$i++) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- WP_Filesystem does not read bounded byte ranges from PHP streams.
            $content = fread($stream,ZEROBIZO_LIBRARY_PART);
            if ($content===false || strlen($content)!==min(ZEROBIZO_LIBRARY_PART,$bytes-$i*ZEROBIZO_LIBRARY_PART)) {
                $stored = false;
                break;
            }
            $digest = hash('sha256',$content);
            hash_update($manifest,$digest);
            if (!$wpdb->insert($parts,array('file_id'=>$file_id,'part'=>$i,'digest'=>$digest,'content'=>base64_encode($content)))) {
                $stored = false;
                break;
            }
        }
        if ($stored && $wpdb->update($files,array('state'=>'ready','access'=>'code','manifest'=>hash_final($manifest)),array('id'=>$file_id))) {
            return array('id'=>$file_id,'expires'=>$expires);
        }
        $wpdb->delete($parts,array('file_id'=>$file_id));
        $wpdb->delete($files,array('id'=>$file_id));
        return zerobizo_news_v2_error('zb2_database',500);
    } finally {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- This closes the private PHP stream resource rather than a WP_Filesystem path.
        fclose($stream);
    }
}

function zerobizo_library_write_zip($stream,$files) {
    // Store the originals as-is and write the CRC when the last part has arrived.
    $central = '';
    $used = array();
    $flags = 0x0808;
    $date = 33; // January 1, 1980, the earliest date the ZIP format supports.
    $write = static function ($data) use ($stream) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- WP_Filesystem does not write bounded byte chunks to PHP streams.
        return fwrite($stream,$data)===strlen($data);
    };
    foreach ($files as $index=>$file) {
        $name = $file['name'];
        while (isset($used[strtolower($name)])) $name = ($index+1) . '_' . $name;
        $used[strtolower($name)] = true;
        $offset = ftell($stream);
        $size = (int)$file['bytes'];
        $length = strlen($name);
        if (!$write(pack('VvvvvvVVVvv',0x04034b50,20,$flags,0,0,$date,0,0,0,$length,0) . $name)) return false;
        $crc = hash_init('crc32b');
        $written = 0;
        if (!zerobizo_library_each_part($file,function ($content) use ($write,$crc,&$written) {
            if (!is_string($content)) return false;
            hash_update($crc,$content);
            $written += strlen($content);
            return $write($content);
        }) || $written!==$size) return false;
        $checksum = (int)hexdec(hash_final($crc));
        if (!$write(pack('VVVV',0x08074b50,$checksum,$size,$size))) return false;
        $central .= pack('VvvvvvvVVVvvvvvVV',0x02014b50,20,20,$flags,0,0,$date,$checksum,$size,$size,
            $length,0,0,0,0,0,$offset) . $name;
    }
    $offset = ftell($stream);
    $entries = count($files);
    if (!$write($central . pack('VvvvvVVv',0x06054b50,0,0,$entries,$entries,strlen($central),$offset,0))) return false;
    return ftell($stream);
}
