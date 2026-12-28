<?php
/** Local management of public booking, queue and support pages when WordPress owns the business data. */
defined('ABSPATH') || exit;

function zerobizo_web_require_admin($action) {
    if (!current_user_can('manage_options') || !zerobizo_drift_ready()) {
        wp_die('Access denied.', '', array('response'=>403));
    }
    check_admin_referer($action);
}

function zerobizo_web_redirect($page, $status) {
    wp_safe_redirect(add_query_arg('zb_web_result', $status, zerobizo_core_url($page)), 303);
    exit;
}

function zerobizo_web_notice() {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only feedback, from fixed strings only.
    $status = sanitize_key(wp_unslash($_GET['zb_web_result'] ?? ''));
    $messages = array(
        'saved'=>array('Gemt.', 'Saved.'),
        'invalid'=>array('Kontrollér oplysningerne, og prøv igen.', 'Check your input and try again.'),
        'busy'=>array('Der er sket en ændring. Genindlæs siden, og prøv igen.', 'There was a change. Reload the page and try again.'),
        'mail'=>array('Svaret er gemt i chatten, men mailen kunne ikke sendes.', 'Your reply was saved in the chat but email could not be sent.'),
    );
    if (!isset($messages[$status])) return;
    $style = $status === 'saved' ? 'notice-success' : 'notice-warning';
    echo '<div class="notice ' . esc_attr($style) . '" role="status"><p>' .
        esc_html(zerobizo_core_text(...$messages[$status])) . '</p></div>';
}

function zerobizo_web_booking_update($operation, $id, $label, $minutes) {
    if (!zerobizo_drift_ready() || !current_user_can('manage_options')) return 'invalid';
    $token = zerobizo_booking_lock();
    if (!$token) return 'busy';
    try {
        $config = zerobizo_booking_settings();
        if ($operation === 'add') {
            if ($label === '' || !preg_match('/^.{1,80}$/uD', $label) || $minutes < 10 || $minutes > 240 ||
                count($config['resources']) >= 30 || in_array($label, array_column($config['resources'], 'label'), true)) return 'invalid';
            $id = wp_generate_uuid4();
            $config['resources'][$id] = array('id'=>$id, 'label'=>$label, 'minutes'=>$minutes);
        } elseif ($operation === 'open' && $config['resources']) {
            $config['enabled'] = true;
        } elseif ($operation === 'close') {
            $config['enabled'] = false;
        } elseif ($operation === 'remove' && isset($config['resources'][$id])) {
            unset($config['resources'][$id]);
            if (!$config['resources']) $config['enabled'] = false;
        } else {
            return 'invalid';
        }
        return update_option('zerobizo_web_booking_settings', $config, false) ? 'saved' : 'busy';
    } finally {
        zerobizo_booking_unlock($token);
    }
}

add_action('admin_post_zerobizo_web_booking', static function () {
    zerobizo_web_require_admin('zerobizo_web_booking');
    $operation = sanitize_key(zerobizo_support_post_value('operation'));
    $id = sanitize_key(zerobizo_support_post_value('resource'));
    $label = sanitize_text_field(zerobizo_support_post_value('label'));
    $minutes = filter_var(zerobizo_support_post_value('minutes'), FILTER_VALIDATE_INT);
    zerobizo_web_redirect('zerobizo-reservations', zerobizo_web_booking_update($operation, $id, $label, $minutes));
});

function zerobizo_web_booking_panel($config) {
    zerobizo_web_notice();
    ?>
    <div class="card">
        <h2><?php echo esc_html(zerobizo_core_text('Bookbare ressourcer', 'Bookable resources')); ?></h2>
        <p><?php echo esc_html(zerobizo_core_text('Opret en plads eller ydelse, åbn for booking, og udgiv siden. Eksisterende reservationer bevares, når en ressource fjernes.', 'Add a space or service, open booking and publish the page. Removing a resource keeps existing reservations.')); ?></p>
        <?php foreach ($config['resources'] as $item) : ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('zerobizo_web_booking', '_wpnonce', false); ?>
                <input type="hidden" name="action" value="zerobizo_web_booking">
                <input type="hidden" name="resource" value="<?php echo esc_attr($item['id']); ?>">
                <p><?php echo esc_html($item['label'] . ' · ' . $item['minutes'] . ' min.'); ?>
                    <button class="button" name="operation" value="remove"><?php echo esc_html(zerobizo_core_text('Fjern', 'Remove')); ?></button></p>
            </form>
        <?php endforeach; ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('zerobizo_web_booking'); ?>
            <input type="hidden" name="action" value="zerobizo_web_booking">
            <label><?php echo esc_html(zerobizo_core_text('Navn', 'Name')); ?> <input name="label" maxlength="80" required></label>
            <label>Min. <input name="minutes" type="number" value="30" min="10" max="240" required></label>
            <button class="button" name="operation" value="add"><?php echo esc_html(zerobizo_core_text('Tilføj', 'Add')); ?></button>
        </form>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('zerobizo_web_booking'); ?>
            <input type="hidden" name="action" value="zerobizo_web_booking">
            <p><button class="button button-primary" name="operation" value="<?php echo $config['enabled'] ? 'close' : 'open'; ?>" <?php disabled(empty($config['resources'])); ?>>
                <?php echo esc_html($config['enabled'] ? zerobizo_core_text('Luk booking', 'Close booking') : zerobizo_core_text('Åbn booking', 'Open booking')); ?></button>
            <a class="button" href="<?php echo esc_url(add_query_arg('view','online-modules',zerobizo_core_url()) . '#zerobizo-online-booking'); ?>"><?php echo esc_html(zerobizo_core_text('Opsæt side', 'Set up page')); ?></a></p>
        </form>
    </div>
    <p><a class="button button-primary" href="<?php echo esc_url(zerobizo_online_url('kalender')); ?>"><?php echo esc_html(zerobizo_core_text('Behandl forespørgsler i kalenderen', 'Review requests in the calendar')); ?></a></p>
    <?php
}

function zerobizo_web_queue_update($action, $run, $position) {
    if (!zerobizo_drift_ready() || !current_user_can('manage_options')) return 'invalid';
    $name = 'zerobizo_queue_write_lock';
    $token = zerobizo_booking_lock($name);
    if (!$token) return 'busy';
    try {
        $state = zerobizo_queue_state();
        if ($run !== $state['run'] || $position !== $state['called']) return 'busy';
        if ($action === 'open' && !$state['enabled']) {
            if (!$state['run']) $state['run'] = wp_generate_uuid4();
            $state['enabled'] = true;
            $state['digital'] = true;
        } elseif ($action === 'close' && $state['enabled']) {
            $state['enabled'] = false;
        } elseif ($action === 'restart' && !$state['enabled'] && $state['issued'] === $state['called']) {
            $state['run'] = wp_generate_uuid4();
            $state['called'] = 0;
            $state['issued'] = 0;
            $state['display'] = '';
        } elseif ($action === 'next' && $state['enabled'] && $state['called'] < $state['issued']) {
            ++$state['called'];
            $state['display'] = (string) $state['called'];
        } else {
            return 'invalid';
        }
        return update_option(zerobizo_queue_option(), $state, false) ? 'saved' : 'busy';
    } finally {
        zerobizo_booking_unlock($token, $name);
    }
}

add_action('admin_post_zerobizo_web_queue', static function () {
    zerobizo_web_require_admin('zerobizo_web_queue');
    $action = sanitize_key(zerobizo_support_post_value('operation'));
    $run = sanitize_key(zerobizo_support_post_value('run'));
    $position = filter_var(zerobizo_support_post_value('position'), FILTER_VALIDATE_INT);
    zerobizo_web_redirect('zerobizo-queue', zerobizo_web_queue_update($action, $run, $position));
});

add_action('admin_menu', static function () {
    if (!zerobizo_drift_ready()) return;
    $label = zerobizo_core_text('Nummersystem', 'Queue');
    add_submenu_page('zerobizo', $label, $label, 'manage_options', 'zerobizo-queue', 'zerobizo_web_queue_panel');
}, 25);

function zerobizo_web_queue_panel() {
    if (!current_user_can('manage_options') || !zerobizo_drift_ready()) return;
    $state = zerobizo_queue_state();
    $waiting = $state['issued'] - $state['called'];
    ?>
    <div class="wrap">
        <h1><?php echo esc_html(zerobizo_core_text('Nummersystem', 'Queue')); ?></h1>
        <?php zerobizo_web_notice(); ?>
        <div class="card">
            <h2><?php echo esc_html($state['enabled'] ? zerobizo_core_text('Køen er åben', 'Queue is open') : zerobizo_core_text('Køen er lukket','Queue is closed')); ?></h2>
            <p><?php echo esc_html(zerobizo_core_text('Nu betjenes', 'Now serving') . ' · ' . ($state['display'] ?: '—')); ?></p>
            <p><?php echo esc_html(zerobizo_core_text('Venter', 'Waiting') . ' · ' . $waiting); ?></p>
            <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
                <?php wp_nonce_field('zerobizo_web_queue'); ?>
                <input type="hidden" name="action" value="zerobizo_web_queue">
                <input type="hidden" name="run" value="<?php echo esc_attr($state['run']); ?>">
                <input type="hidden" name="position" value="<?php echo esc_attr($state['called']); ?>">
                <?php if ($state['enabled']) : ?>
                    <button class="button button-primary" name="operation" value="next" <?php disabled($waiting === 0); ?>><?php echo esc_html(zerobizo_core_text('Næste nummer','Next number')); ?></button>
                    <button class="button" name="operation" value="close"><?php echo esc_html(zerobizo_core_text('Luk køen', 'Close queue')); ?></button>
                <?php else : ?>
                    <button class="button button-primary" name="operation" value="open"><?php echo esc_html(zerobizo_core_text('Åbn køen', 'Open queue')); ?></button>
                    <button class="button" name="operation" value="restart" <?php disabled($waiting !== 0 || !$state['issued']); ?>><?php echo esc_html(zerobizo_core_text('Nulstil tom kø', 'Reset empty queue')); ?></button>
                <?php endif; ?>
                <a class="button" href="<?php echo esc_url(zerobizo_core_url('zerobizo-queue')); ?>"><?php echo esc_html(zerobizo_core_text('Opdatér', 'Refresh')); ?></a>
            </form>
        </div>
        <p><?php echo esc_html(zerobizo_core_text('Indsæt disse kortkoder på hver sin offentlige side.', 'Place the shortcodes on separate public pages.')); ?></p>
        <p><?php echo esc_html(zerobizo_core_text('Kønummer til kunden', 'Customer tickets')); ?> <code>[zerobizo_tag_nummer]</code></p>
        <p><?php echo esc_html(zerobizo_core_text('Nummervisning', 'Queue display')); ?> <code>[zerobizo_nummersystem]</code></p>
    </div>
    <?php
}

add_action('admin_post_zerobizo_web_reply', static function () {
    zerobizo_web_require_admin('zerobizo_web_reply');
    $payload = array('caseId'=>sanitize_key(zerobizo_support_post_value('case_id')), 'site'=>zerobizo_support_site(),
        'status'=>sanitize_key(zerobizo_support_post_value('status')), 'id'=>sanitize_key(zerobizo_support_post_value('operation')),
        'message'=>sanitize_textarea_field(zerobizo_support_post_value('message')));
    // Reuse the same lock, deduplication and private-link email as the PC workflow.
    $request = new WP_REST_Request('POST');
    $request->set_header('Content-Type','application/json');
    $request->set_body(wp_json_encode($payload));
    $result = zerobizo_support_reply($request);
    $status = is_wp_error($result) ? 'invalid' : (($result->get_data()['mail'] ?? '') === 'failed' ? 'mail' : 'saved');
    zerobizo_web_redirect('zerobizo-support', $status);
});

function zerobizo_web_support_panel() {
    if (!zerobizo_drift_ready() || !current_user_can('manage_options')) return;
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination of the administrator inbox.
    $page = max(1, absint($_GET['zb_cases_page'] ?? 1));
    $query = new WP_Query(array('post_type'=>'zb_support_case', 'post_status'=>'private', 'orderby'=>'ID', 'order'=>'DESC',
        'paged'=>$page, 'posts_per_page'=>15, 'update_post_term_cache'=>false));
    $statuses = array('new'=>zerobizo_core_text('Ny', 'New'), 'waiting'=>zerobizo_core_text('Afventer kunde', 'Waiting for customer'),
        'closed'=>zerobizo_core_text('Lukket','Closed'));
    zerobizo_web_notice();
    echo '<h2>' . esc_html(zerobizo_core_text('Henvendelser og RMA', 'Conversations and returns')) . '</h2>';
    if (!$query->posts) echo '<p>' . esc_html(zerobizo_core_text('Ingen henvendelser.', 'No enquiries.')) . '</p>';
    foreach ($query->posts as $post) {
        $case = zerobizo_support_case($post);
        if (!$case) continue;
        ?>
        <details class="card">
            <summary><strong><?php echo esc_html($case['title']); ?></strong>
                <?php echo esc_html(' · ' . $case['contact'] . ' · ' . ($statuses[$case['status']] ?? '')); ?></summary>
            <p><?php echo esc_html(implode(' · ', array_filter(array($case['email'], $case['order'], $case['item'])))); ?></p>
            <?php foreach ($case['messages'] as $entry) : ?>
                <p><strong><?php echo esc_html($entry['from'] === 'staff' ? zerobizo_core_text('Butik', 'Shop') : $case['contact']); ?></strong>
                    <small><?php echo esc_html(wp_date('d.m.Y H:i', strtotime($entry['created']))); ?></small><br>
                    <?php echo wp_kses(nl2br(esc_html($entry['text'])), array('br'=>array())); ?></p>
            <?php endforeach; ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('zerobizo_web_reply', '_wpnonce', false); ?>
                <input type="hidden" name="action" value="zerobizo_web_reply">
                <input type="hidden" name="case_id" value="<?php echo esc_attr($case['id']); ?>">
                <input type="hidden" name="operation" value="<?php echo esc_attr(wp_generate_uuid4()); ?>">
                <p><label><?php echo esc_html(zerobizo_core_text('Svar', 'Reply')); ?>
                    <textarea class="large-text" name="message" rows="3" maxlength="3000"></textarea></label></p>
                <label>Status
                    <select name="status">
                        <?php foreach ($statuses as $key=>$label) : ?>
                            <option value="<?php echo esc_attr($key); ?>" <?php selected('waiting', $key); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button class="button button-primary"><?php echo esc_html(zerobizo_core_text('Gem og send eventuelt svar', 'Save and send any reply')); ?></button>
            </form>
        </details>
        <?php
    }
    $url = zerobizo_core_url('zerobizo-support');
    if ($page > 1) echo '<a class="button" href="' . esc_url(add_query_arg('zb_cases_page', $page-1, $url)) . '">' . esc_html(zerobizo_core_text('Forrige', 'Previous')) . '</a>';
    if ($page < $query->max_num_pages) echo '<a class="button" href="' . esc_url(add_query_arg('zb_cases_page', $page+1, $url)) . '">' . esc_html(zerobizo_core_text('Næste', 'Next')) . '</a>';
}
