<?php
defined('ABSPATH') || exit;

function zerobizo_core_newsletter() {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    $file = 'zerobizo-nyhedsbrev/zerobizo-nyhedsbrev.php';
    $plugins = get_plugins();
    $version = $plugins[$file]['Version'] ?? '';
    $status = zerobizo_core_text('Ikke installeret', 'Not installed');
    $url = '';

    if (defined('ZEROBIZO_BUNDLED_NEWSLETTER')) {
        $status = 'BETA';
        $url = zerobizo_core_newsletter_url();
        $version = ZEROBIZO_BUNDLED_NEWSLETTER;
    } elseif (isset($plugins[$file])) {
        $status = zerobizo_core_text('Installeret', 'Installed');
        if (is_plugin_active($file) && version_compare($version, '0.2.0', '>=')) {
            $status = 'BETA';
            $url = zerobizo_core_newsletter_url();
        }
    }

    return array($status, $url, $version);
}

function zerobizo_core_cards($newsletter) {
    $online = add_query_arg('view', 'online-modules', zerobizo_core_url());
    $setup = zerobizo_core_text('Opret sidekladde', 'Create page draft');
    $cards = array(
        'mail' => array('Nyhedsbreve', 'Newsletters', $newsletter[0], $newsletter[1]),
        'download' => array('Downloads', 'Downloads', 'BETA', zerobizo_release_url()),
        'shop' => array('Varekatalog & webshop', 'Product catalog & webshop', $setup, $online . '#zerobizo-online-catalog'),
        'calendar' => array('Kalender & reservationer', 'Calendar & reservations', $setup, $online . '#zerobizo-online-booking'),
        'forum' => array('Forum', 'Forum', $setup, $online . '#zerobizo-online-forum'),
        'requests' => array('Support og RMA', 'Support and RMA', $setup, $online . '#zerobizo-online-requests'),
    );
    foreach (zerobizo_module_groups() as $group) {
        $cards += $group[2];
    }
    $cards['support'] = array('Support', 'Support', zerobizo_core_text('Zerobizo i WordPress', 'Zerobizo in WordPress'),
        add_query_arg('view', 'support', zerobizo_core_url()));
    $cards['theme'] = array('Tema', 'Theme', zerobizo_core_text('Lys, mørk eller system', 'Light, dark, or system'),
        zerobizo_core_url('zerobizo-indstillinger') . '#zerobizo-theme');
    return $cards;
}

function zerobizo_core_card_list($cards, $badge = '', $color = '') {
    echo '<ul class="zb-grid">';
    foreach ($cards as $icon => $card) {
        $label = zerobizo_core_text($card[0], $card[1]);
        $status = $card[2] ?? zerobizo_core_text('Planlagt til WordPress', 'Planned for WordPress');
        $url = $card[3] ?? '';
        ?>
        <li>
            <?php if ($url) : ?>
                <a class="zb-tile" href="<?php echo esc_url($url); ?>">
            <?php else : ?>
                <div class="zb-tile zb-tile-static">
            <?php endif; ?>
                <span class="zb-tile-icon"><?php echo wp_kses(zerobizo_core_icon($icon),zerobizo_core_icon_tags()); ?></span>
                <strong><?php echo esc_html($label); ?></strong>
                <?php if ($badge) : ?>
                    <span class="zb-badge <?php echo esc_attr('zb-badge-' . $color); ?>"><?php echo esc_html($badge); ?></span>
                <?php endif; ?>
                <?php if ($url && $status !== $badge) : ?>
                    <span class="zb-tile-status"><?php echo esc_html($status); ?></span>
                <?php endif; ?>
            <?php if ($url) : ?></a><?php else : ?></div><?php endif; ?>
        </li>
        <?php
    }
    echo '</ul>';
}

function zerobizo_core_render_cards($cards) {
    $groups = zerobizo_module_groups();
    foreach ($groups as $color => $group) {
        $group_cards = array_intersect_key(array_replace($group[2],$cards),$group[2]);
        if (!$group_cards) continue;
        $badge = zerobizo_core_text($group[0],$group[1]);
        echo '<h2 class="zb-group-title">' . esc_html($badge) . '</h2>';
        zerobizo_core_card_list($group_cards,$badge,$color);
        $cards = array_diff_key($cards,$group_cards);
    }
    if ($cards) {
        echo '<h2 class="zb-group-title">' . esc_html(zerobizo_core_text('Administration','Administration')) . '</h2>';
        zerobizo_core_card_list($cards);
    }
}

function zerobizo_core_brand() {
    ?>
    <a class="zb-brand" href="<?php echo esc_url(zerobizo_core_url()); ?>">
        <img src="<?php echo esc_url(plugins_url('zerobizo-z.png', __FILE__)); ?>" width="40" height="40" alt="">
        <span>Zerobizo</span>
    </a>
    <?php
}

function zerobizo_core_back() {
    echo '<a class="zb-theme-link" href="' . esc_url(zerobizo_core_url()) . '">← ' .
        esc_html(zerobizo_core_text('Tilbage til oversigten','Back to overview')) . '</a>';
}

function zerobizo_core_settings($first_open) {
    $language = get_option('zerobizo_language', '');
    $theme = zerobizo_core_theme();
    $notice = sanitize_key(wp_unslash($_GET['zerobizo_notice'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status message from the settings redirect.
    if ($notice === 'saved' || $notice === 'invalid') {
        $message = $notice === 'saved' ? zerobizo_core_text('Indstillingerne er gemt.', 'Settings saved.') :
            zerobizo_core_text('Vælg et gyldigt sprog og tema.', 'Choose a valid language and theme.');
        echo '<p class="zb-message" role="status">' . esc_html($message) . '</p>';
    }
    ?>
    <form class="zb-settings" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="zerobizo_preferences">
        <?php wp_nonce_field('zerobizo_preferences'); ?>
        <label for="zerobizo-language"><?php echo esc_html($first_open ? 'Vælg sprog / Choose language' : zerobizo_core_text('Sprog', 'Language')); ?></label>
        <select id="zerobizo-language" name="language" required>
            <?php if ($first_open) : ?><option value="">Dansk / English</option><?php endif; ?>
            <option value="da" <?php selected($language, 'da'); ?>>Dansk</option>
            <option value="en" <?php selected($language, 'en'); ?>>English</option>
        </select>
        <?php if (!$first_open) : ?>
            <fieldset id="zerobizo-theme">
                <legend><?php echo esc_html(zerobizo_core_text('Tema', 'Theme')); ?></legend>
                <div class="zb-theme-options">
                    <?php
                    $options = array(
                        'light' => zerobizo_core_text('Lys', 'Light'),
                        'dark' => zerobizo_core_text('Mørk', 'Dark'),
                        'system' => zerobizo_core_text('Følg systemet', 'Follow system'),
                    );
                    foreach ($options as $value => $label) :
                        ?>
                        <label class="zb-theme-option">
                            <input type="radio" name="theme" value="<?php echo esc_attr($value); ?>" <?php checked($theme, $value); ?>>
                            <?php echo esc_html($label); ?>
                        </label>
                    <?php endforeach; ?>
                </div>
                <p><?php echo esc_html(zerobizo_core_text('Temaet gemmes for din bruger og gælder kontrolpanelet.', 'The theme is saved for your user and applies to this panel.')); ?></p>
            </fieldset>
        <?php endif; ?>
        <button class="zb-primary" type="submit"><?php echo esc_html($first_open ? 'Fortsæt / Continue' : zerobizo_core_text('Gem indstillinger', 'Save settings')); ?></button>
    </form>
    <?php
}

function zerobizo_core_support($program, $newsletter) {
    ?>
    <div class="zb-support">
    <?php if ($program && zerobizo_drift_online()) : ?>
        <?php zerobizo_drift_panel(); ?>
        <p><?php echo esc_html(zerobizo_core_text('Onlineudgaven kører på webhotellet. Brug faktura til betaling. Åbn Reservationer for at oprette bookbare tider og Chat for at besvare henvendelser.', 'The online edition runs on your web host. Use invoices for payment, Reservations for bookable resources and Chat to reply to enquiries.')); ?></p>
    <?php elseif ($program) : ?>
        <p><?php echo esc_html(zerobizo_core_text(
            'Vi udvikler Zerobizo på livet løs. Vi åbner for support, når de første fire moduler er udgivet. Indtil da kan du følge udviklingen på bloggen.',
            'We are actively developing Zerobizo. Support will open when the first four modules have been released. Until then, you can follow development on the blog.'
        )); ?></p>
        <h2><?php echo esc_html(zerobizo_core_text('Kom i gang på Windows', 'Get started on Windows')); ?></h2>
        <ol>
            <li><?php echo esc_html(zerobizo_core_text('Kontrollér, at Node.js 24 eller nyere er installeret.', 'Check that Node.js 24 or newer is installed.')); ?></li>
            <li><?php echo esc_html(zerobizo_core_text('Åbn Zerobizo via den blå Z-genvej på skrivebordet eller i Startmenuen.', 'Open Zerobizo from the blue Z shortcut on your desktop or in the Start menu.')); ?></li>
            <li><?php echo esc_html(zerobizo_core_text('Ved fejl kan du aflæse programmets version i menuen og notere den præcise fejlbesked.', 'If something fails, check the program version in its menu and note the exact error message.')); ?></li>
        </ol>
    <?php else : ?>
        <h2><?php echo esc_html(zerobizo_core_text('Zerobizo i WordPress', 'Zerobizo in WordPress')); ?></h2>
        <dl class="zb-diagnostics">
            <dt><?php echo esc_html(zerobizo_core_text('Masterplugin', 'Master plugin')); ?></dt>
            <dd><?php echo esc_html(ZEROBIZO_CORE_VERSION); ?></dd>
            <dt>WordPress</dt><dd><?php echo esc_html(get_bloginfo('version')); ?></dd>
            <dt><?php echo esc_html(zerobizo_core_text('Nyhedsbreve', 'Newsletters')); ?></dt>
            <dd><?php echo esc_html($newsletter[0] . ($newsletter[2] ? ' · ' . $newsletter[2] : '')); ?></dd>
        </dl>
        <p><?php echo esc_html(zerobizo_core_text('Ved problemer med tilmeldinger eller synkronisering kan du kontrollere, at nyhedsbrevsmodulet er installeret og aktivt.', 'If signups or sync fail, check that the newsletter module is installed and active.')); ?></p>
        <a class="zb-primary" href="<?php echo esc_url(zerobizo_core_newsletter_url()); ?>"><?php echo esc_html(zerobizo_core_text('Åbn nyhedsbreve', 'Open newsletters')); ?></a>
    <?php endif; ?>
    </div>
    <?php
}

function zerobizo_core_newsletter_page() {
    $tabs = array(
        'overview'=>array('Oversigt','Overview'),'transfer'=>array('Import og eksport','Import and export'),
        'status'=>array('Tilmeldingsstatus','Subscription status'),'mail'=>array('Udsendelser','Mailings'),
        'themes'=>array('Temaer','Themes'),'forms'=>array('Tilmeldingsformularer','Signup forms'),
    );
    if (zerobizo_drift_online()) unset($tabs['mail'], $tabs['themes']);
    $view = sanitize_key(wp_unslash($_GET['zb_news_view'] ?? 'overview')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only newsletter tab.
    if (!isset($tabs[$view])) $view = 'overview';
    $report = zerobizo_drift_pc() ? get_option('zerobizo_newsletter_report',array()) : array();
    ?>
    <nav class="zb-signup-link" aria-label="<?php echo esc_attr(zerobizo_core_text('Nyhedsbrevsmenu','Newsletter menu')); ?>">
        <?php foreach ($tabs as $key=>$label) : ?>
            <a class="<?php echo $view === $key ? 'zb-primary' : 'zb-theme-link'; ?>" <?php if ($view === $key) echo 'aria-current="page"'; ?>
                href="<?php echo esc_url(add_query_arg('zb_news_view',$key,zerobizo_core_newsletter_url())); ?>"><?php echo esc_html(zerobizo_core_text(...$label)); ?></a>
        <?php endforeach; ?>
    </nav>
    <div class="zb-admin-card">
        <?php if ($view === 'overview') : ?>
            <?php if (function_exists('zerobizo_news_v2_requests_panel')) zerobizo_news_v2_requests_panel(); ?>
        <?php elseif ($view === 'transfer') : ?>
            <a class="zb-theme-link" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=zerobizo_news_export'),'zerobizo_news_export')); ?>">
                <?php echo esc_html(zerobizo_core_text('Eksportér status som CSV','Export status as CSV')); ?></a>
            <?php if (function_exists('zerobizo_news_v2_backup_panel')) zerobizo_news_v2_backup_panel(); ?>
        <?php elseif ($view === 'status') : ?>
            <?php zerobizo_news_status_panel($report); ?>
        <?php elseif ($view === 'mail' || $view === 'themes') : ?>
            <p><?php echo esc_html(zerobizo_core_text('Administreres i Zerobizo på pc’en.','Managed in Zerobizo on the PC.')); ?></p>
            <ul>
                <?php foreach (($report[$view] ?? array()) as $row) : ?>
                    <li><?php if ($view === 'mail') {
                        $states = array('scheduled'=>array('Planlagt','Scheduled'),'running'=>array('Sender','Sending'),'sent'=>array('Sendt','Sent'),
                            'paused'=>array('På pause','Paused'),'cancelled'=>array('Annulleret','Cancelled'),'attention'=>array('Kræver kontrol','Needs review'));
                        $state = $states[$row['state'] ?? ''] ?? array('Ukendt','Unknown');
                        $date = empty($row['scheduled']) ? '' : ' · ' . wp_date('d.m.Y H:i',(int)($row['scheduled']/1000));
                        echo esc_html(($row['subject'] ?? '') . ' · ' . zerobizo_core_text(...$state) . $date);
                    } else {
                        echo esc_html(($row['name'] ?? '') . ' · ' . ($row['color'] ?? ''));
                    } ?></li>
                <?php endforeach; ?>
            </ul>
        <?php else : ?>
        <?php if (zerobizo_drift_pc()) : ?>
            <p><?php echo esc_html(zerobizo_core_text('Udseende, tekst og felter vælges i Zerobizo på pc’en.','Choose the layout, text and fields in Zerobizo on the PC.')); ?></p>
        <?php else : ?>
            <p><?php echo esc_html(zerobizo_core_text('Tilmelding og bekræftelse sker på hjemmesiden. Udsendelse af kampagner er ikke med i alfaen.', 'Registration and confirmation run on the site. Campaign sending is unavailable in this alpha.')); ?></p>
        <?php endif; ?>
        <?php $layouts = array('vertical'=>array('Stående','Vertical'),'horizontal'=>array('Vandret','Horizontal'),'minimal'=>array('Kompakt','Compact')); ?>
        <p><?php echo esc_html(zerobizo_core_text('Aktivt layout', 'Active layout') . ' · ' . zerobizo_core_text(...$layouts[zerobizo_online_settings()['layout']])); ?></p>
        <?php if (shortcode_exists('zerobizo_nyhedsbrev') && function_exists('zerobizo_news_page')) : ?>
            <h2><?php echo esc_html(zerobizo_core_text('Offentlig tilmelding', 'Public signup')); ?></h2>
            <div class="zb-signup-link">
                <code><?php echo esc_html(zerobizo_core_signup_url()); ?></code>
                <button class="zb-theme-link" type="button" data-zb-copy data-copied="<?php echo esc_attr(zerobizo_core_text('Kopieret','Copied')); ?>">
                    <?php echo esc_html(zerobizo_core_text('Kopiér link','Copy link')); ?>
                </button>
                <a class="zb-primary" href="<?php echo esc_url(zerobizo_core_signup_url()); ?>" target="_blank" rel="noopener">
                    <?php echo esc_html(zerobizo_core_text('Åbn tilmeldingsside','Open signup page')); ?>
                </a>
            </div>
        <?php endif; ?>
        <p><?php echo sprintf(esc_html(zerobizo_core_text('Brug kortkoden %s på hjemmesiden.', 'Use the %s shortcode on your website.')), '<code>[zerobizo_nyhedsbrev]</code>'); ?></p>
        <?php endif; ?>
    </div>
    <?php
}

function zerobizo_news_status_rows($report) {
    global $wpdb;
    $rows = array();
    if (!function_exists('zerobizo_news_v2_request_expiry')) return $rows;
    $labels = zerobizo_news_v2_categories();
    foreach (($report['recipients'] ?? array()) as $contact) {
        $email = $contact['email'] ?? '';
        if (!is_string($email)) continue;
        $active = is_array($contact['categories'] ?? null) ? $contact['categories'] : array();
        $unsub = is_array($contact['unsubscribed'] ?? null) ? $contact['unsubscribed'] : array();
        foreach ($labels as $key=>$label) {
            $status = in_array($key,$active,true) ? 'active' : (in_array($key,$unsub,true) || in_array('*',$unsub,true) ? 'unsubscribed' : 'none');
            $rows[$email . '|' . $key] = array($contact['name'] ?? '',$email,$label,$status);
        }
    }
    $members = zerobizo_news_v2_table('members');
    $contacts = zerobizo_news_v2_table('contacts');
    // Read the current memberships for the status report and export after signup or unsubscription.
    $website = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables contain live subscription choices.
        "SELECT m.contact,m.category,m.status,c.email FROM %i m JOIN %i c ON c.id=m.contact ORDER BY (m.category='*') ASC, m.id",
        $members,$contacts
    ),ARRAY_A);
    foreach ($website ?? array() as $row) {
        $category = $row['category'];
        $global = $category === '*' && $row['status'] === 'unsubscribed';
        if (!$global && !isset($labels[$category])) continue;
        $profile = zerobizo_news_v2_profile($row['contact']);
        foreach ($global ? array_keys($labels) : array($category) as $key) {
            $index = $row['email'] . '|' . $key;
            $rows[$index] = array(($profile['name'] ?? '') ?: ($rows[$index][0] ?? ''),$row['email'],$labels[$key],$row['status']);
        }
    }
    $requests = zerobizo_news_v2_table('requests');
    $pending = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirmation and expiry update this custom queue independently.
        "SELECT email,signup_name,categories FROM %i
        WHERE status IN ('queued','sending','sent','uncertain','failed') AND requested>=%d ORDER BY requested LIMIT 1000",
        $requests,zerobizo_news_v2_request_expiry()
    ),ARRAY_A);
    foreach ($pending ?? array() as $row) {
        foreach (json_decode($row['categories'],true) ?: array() as $key) {
            if (!isset($labels[$key])) continue;
            $index = $row['email'] . '|' . $key;
            if (($rows[$index][3] ?? '') !== 'active') $rows[$index] = array($row['signup_name'],$row['email'],$labels[$key],'pending');
        }
    }
    return $rows;
}

function zerobizo_news_status_labels() {
    return array('active'=>zerobizo_core_text('Tilmeldt','Subscribed'),'pending'=>zerobizo_core_text('Afventer bekræftelse','Awaiting confirmation'),
        'unsubscribed'=>zerobizo_core_text('Afmeldt','Unsubscribed'),'none'=>zerobizo_core_text('Ikke tilmeldt','Not subscribed'));
}

function zerobizo_news_status_panel($report) {
    $settings = zerobizo_online_settings();
    $labels = zerobizo_news_status_labels();
    $filter = sanitize_key(wp_unslash($_GET['status'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only subscription filter.
    $rows = array_filter(zerobizo_news_status_rows($report),function ($row) use ($filter) { return !$filter || $row[3] === $filter; });
    $page = max(1,min(max(1,(int)ceil(count($rows)/50)),absint($_GET['zbpage'] ?? 1))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination.
    $url = add_query_arg('zb_news_view','status',zerobizo_core_newsletter_url());
    if (zerobizo_drift_pc()) echo '<p>' . esc_html(zerobizo_core_text('Reglerne styres i Zerobizo på pc’en.','Manage these rules in Zerobizo on the PC.')) . '</p>';
    echo '<ul>';
    echo '<li>' . esc_html(sprintf(zerobizo_core_text('Ubekræftede links udløber efter %d dage.','Unconfirmed links expire after %d days.'),$settings['expiry'])) . '</li>';
    echo '<li>' . esc_html($settings['delete_pending'] ? zerobizo_core_text('Ubekræftede tilmeldinger slettes ved udløb.','Unconfirmed requests are deleted when they expire.') :
        zerobizo_core_text('Ubekræftede tilmeldinger beholdes ved udløb.','Unconfirmed requests remain after expiration.')) . '</li>';
    echo '<li>' . esc_html($settings['reminder'] ? sprintf(zerobizo_core_text('Påmindelse %d dage før udløb.','Reminder %d days before expiration.'),$settings['reminder']) :
        zerobizo_core_text('Påmindelse er slået fra.','Reminders are off.')) . '</li></ul>';
    echo '<nav class="zb-signup-link">';
    foreach (array(''=>zerobizo_core_text('Alle','All')) + $labels as $key=>$name) {
        echo '<a class="zb-theme-link" href="' . esc_url(add_query_arg('status',$key,$url)) . '">' . esc_html($name) . '</a>';
    }
    echo '</nav><table class="widefat striped"><thead><tr>';
    foreach (array(zerobizo_core_text('Navn','Name'),'E-mail',zerobizo_core_text('Nyhedsbrev','Newsletter'),'Status') as $title) {
        echo '<th scope="col">' . esc_html($title) . '</th>';
    }
    echo '</tr></thead><tbody>';
    foreach (array_slice($rows,($page-1)*50,50) as $row) {
        $row[3] = $labels[$row[3]];
        echo '<tr>';
        foreach ($row as $value) echo '<td>' . esc_html($value) . '</td>';
        echo '</tr>';
    }
    echo '</tbody></table>';
    if (!$rows) echo '<p>' . esc_html(zerobizo_core_text('Ingen tilmeldinger i den valgte status.','No subscriptions in the selected status.')) . '</p>';
    if ($page>1) echo '<a href="' . esc_url(add_query_arg(array('status'=>$filter,'zbpage'=>$page-1),$url)) . '">' . esc_html(zerobizo_core_text('Forrige','Previous')) . '</a> ';
    if (count($rows)>$page*50) echo '<a href="' . esc_url(add_query_arg(array('status'=>$filter,'zbpage'=>$page+1),$url)) . '">' . esc_html(zerobizo_core_text('Næste','Next')) . '</a>';
}

add_action('admin_post_zerobizo_news_export',function () {
    if (!current_user_can('manage_options')) wp_die('', '', array('response'=>403));
    check_admin_referer('zerobizo_news_export');
    $labels = zerobizo_news_status_labels();
    $rows = zerobizo_news_status_rows(zerobizo_drift_pc() ? get_option('zerobizo_newsletter_report',array()) : array());
    nocache_headers();
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="zerobizo-nyhedsbrev-status.csv"');
    $output = fopen('php://output','w');
    fputcsv($output,array('Navn','E-mail','Nyhedsbrev','Status'),';','"','');
    foreach ($rows as $row) {
        $row[3] = $labels[$row[3]];
        fputcsv($output,array_map(function ($value) {
            return preg_match('/^[\x00-\x20]*[=+@-]/',$value) ? "'" . $value : $value;
        },$row),';','"','');
    }
    fclose($output); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the HTTP response stream, not a file on disk.
    exit;
});

function zerobizo_core_about() {
    $sections = array(
        array('Gratis software til din butik eller dit værksted', 'Free software for your shop or workshop',
            'Hele din virksomhed i ét gratis system. Zerobizo er danskudviklet af Hadsten Computer ApS. Vælg Windows på egen pc eller prøv Zerobizo Online i WordPress. I onlineudgaven ligger data på dit webhotel.',
            'One free system for your business, developed in Denmark by Hadsten Computer ApS. Use Windows on your own PC or try Zerobizo Online with WordPress. Online data stays with your web host.'),
        array('Bygget ud fra en butiks hverdag', 'Built around everyday shop work',
            'Jeg hedder Stefan Granholm og driver selv butik. Jeg startede Zerobizo, fordi det hurtigt bliver dyrt og besværligt at holde styr på flere programmer for at klare én arbejdsdag. Jeg vil gøre det lettere at gå fra et salg ved kassen til at rette en varepris, følge en reparation eller give en kollega besked.',
            'My name is Stefan Granholm and I run a shop. I started Zerobizo because keeping track of several programs for a single working day quickly gets expensive and complicated. I want to make it easier to go from a sale to updating a price, tracking a repair, or notifying a colleague.'),
        array('Hvad arbejder vi på?', 'What are we working on?',
            'Zerobizo Online er i alfa og bruger fakturabetaling. Afprøv det med testdata. Windows er stadig den anbefalede løsning til butikken.',
            'Zerobizo Online is in alpha and uses invoicing. Try it with test data. Windows is the recommended edition for retail use.'),
        array('Hvorfor er det gratis?', 'Why is it free?',
            'Zerobizo er mit bidrag tilbage til alle dem, der gennem årene har gjort god software frit tilgængelig. Programmet skal være gratis at bruge. Har du brug for hjælp til opsætning, hardware eller service, kan du tilvælge det.',
            'Zerobizo is my way of giving back to everyone who has made good software freely available over the years. The program is intended to be free to use. Setup assistance, hardware and services can be purchased separately.'),
    );
    echo '<div class="zb-admin-card">';
    foreach ($sections as $section) {
        echo '<h2>' . esc_html(zerobizo_core_text($section[0],$section[1])) . '</h2><p>' .
            esc_html(zerobizo_core_text($section[2],$section[3])) . '</p>';
    }
    echo '</div>';
}

function zerobizo_core_render() {
    if (!current_user_can('manage_options')) {
        return;
    }
    $pages = zerobizo_core_pages();
    $page = sanitize_key(wp_unslash($_GET['page'] ?? 'zerobizo')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin page selector.
    $page = isset($pages[$page]) ? $page : 'zerobizo';
    $first_open = !in_array(get_option('zerobizo_language', ''), array('da', 'en'), true);
    $view = sanitize_key(wp_unslash($_GET['view'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only dashboard tab.
    $app_support = $page === 'zerobizo' && $view === 'support';
    $subscriptions = $page === 'zerobizo' && $view === 'subscriptions';
    $newsletters = $page === 'zerobizo' && $view === 'newsletters';
    $online_modules = $page === 'zerobizo' && $view === 'online-modules';
    $title = $page === 'zerobizo' ? zerobizo_core_text('Kontrolpanel', 'Dashboard') : $pages[$page][0];
    if ($app_support) {
        $title = zerobizo_core_text('Support til WordPress-modulet', 'WordPress module support');
    } elseif ($subscriptions) {
        $title = zerobizo_core_text('Abonnementsfakturering', 'Subscription billing');
    } elseif ($newsletters) {
        $title = zerobizo_core_text('Nyhedsbreve', 'Newsletters');
    } elseif ($online_modules) {
        $title = zerobizo_core_text('Klargør til web', 'Set up online');
    }
    $overview = $page === 'zerobizo' && !$app_support && !$subscriptions && !$newsletters && !$online_modules && !$first_open;
    $newsletter = $first_open ? array() : zerobizo_core_newsletter();
    ?>
    <div class="wrap zb-panel" data-theme="<?php echo esc_attr(zerobizo_core_theme()); ?>">
        <div class="zb-content">
            <div class="zb-heading">
                <?php zerobizo_core_brand(); ?>
                <?php if ($overview) : ?>
                    <a class="zb-theme-link" href="<?php echo esc_url(zerobizo_core_url('zerobizo-indstillinger') . '#zerobizo-theme'); ?>">
                        <?php echo wp_kses(zerobizo_core_icon('theme'),zerobizo_core_icon_tags()); ?> <?php echo esc_html(zerobizo_core_text('Tema', 'Theme')); ?>
                    </a>
                <?php endif; ?>
            </div>
            <?php
            if ($overview) {
                echo '<h1 class="screen-reader-text">Zerobizo</h1>';
            } elseif (!$first_open) {
                echo '<h1 class="zb-page-title">' . esc_html($title) . '</h1>';
            }
            if ($first_open || $overview || $page === 'zerobizo-indstillinger') {
                if (zerobizo_drift_mode() === '' || (zerobizo_drift_mode() === 'pc' && !zerobizo_drift_has_connection())) {
                    echo '<section class="zb-admin-card"><h2>' . esc_html(zerobizo_core_text('Zerobizo er endnu ikke forbundet', 'Zerobizo is not connected yet')) . '</h2>';
                    echo '<p>' . esc_html(zerobizo_core_text(
                        'Vi anbefaler Windows (1a, beta). Hent programmet under Downloads på zerobizo.dk. Installér Node.js 24 eller nyere, som beskrevet i installationsprogrammet. Vælg lokal drift, og forbind computeren under Zerobizo → Indstillinger.',
                        'We recommend Windows (1a, beta). Get the program under Downloads on zerobizo.dk. Install Node.js 24 or later as explained in the installer. Choose local operation and pair your computer under Zerobizo → Settings.')) . '</p>';
                    echo '<p>' . esc_html(zerobizo_core_text(
                        'Du kan også afprøve Mac (1c) eller Zerobizo Online i WordPress (1b). Begge er alfaudgaver og endnu ikke klar til daglig drift. Brug fiktive data, og send os gerne feedback. Vi fokuserer først på Windows og sigter efter stabil drift sidst i januar 2027. Derefter prioriterer vi Mac og WordPress Online.',
                        'You can also try Mac (1c) or Zerobizo Online for WordPress (1b). Both are alpha versions and are not ready for production. Use fictitious data and let us know what you think. We are focusing on Windows first and aiming for stable operation by late January 2027. Mac and WordPress Online will follow.')) . '</p></section>';
                }
                zerobizo_drift_panel();
            }
            zerobizo_terms_render($page === 'zerobizo-om');
            if ($first_open || $page === 'zerobizo-indstillinger') {
                if ($first_open) {
                    zerobizo_core_settings(true);
                } else {
                    echo '<div class="zb-settings-grid"><div class="zb-admin-card">';
                    echo '<h2>' . esc_html(zerobizo_core_text('Udseende og sprog', 'Appearance and language')) . '</h2>';
                    zerobizo_core_settings(false);
                    echo '</div>';
                    zerobizo_core_connections();
                    echo '</div>';
                }
            } elseif ($newsletters) {
                zerobizo_core_newsletter_page();
            } elseif ($online_modules) {
                zerobizo_online_pages_render();
            } elseif ($page === 'zerobizo-downloads') {
                zerobizo_release_admin();
            } elseif ($page === 'zerobizo-om') {
                zerobizo_core_about();
            } elseif ($app_support || $page === 'zerobizo-program-support') {
                zerobizo_core_support(!$app_support, $newsletter);
            } elseif ($subscriptions) {
                zerobizo_billing_render();
            } elseif (zerobizo_drift_mode() !== '') {
                zerobizo_core_render_cards(zerobizo_core_cards($newsletter));
            }
            if (!$overview && !$first_open) {
                echo '<p class="zb-back-footer">';
                zerobizo_core_back();
                echo '</p>';
            }
            ?>
        </div>
    </div>
    <?php
}
