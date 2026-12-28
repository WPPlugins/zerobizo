<?php
defined('ABSPATH') || exit;

function zerobizo_terms_seen() {
    return (bool) get_option('zerobizo_terms_seen_at', '');
}

function zerobizo_terms_render($show_text = false) {
    if (!$show_text && zerobizo_terms_seen()) {
        return;
    }
    ?>
    <section class="zb-admin-card">
        <h2><?php echo esc_html(zerobizo_core_text('Brug og ansvar', 'Use and responsibility')); ?></h2>
        <p><?php echo esc_html(zerobizo_core_text(
            'Zerobizo stilles gratis til rådighed af Hadsten Computer ApS. Du har ansvar for at kontrollere dine registreringer og tage regelmæssige sikkerhedskopier af dine data.',
            'Zerobizo is provided free of charge by Hadsten Computer ApS. You are responsible for checking your records and regularly backing up your data.'
        )); ?></p>
        <p><?php echo esc_html(zerobizo_core_text(
            'Hadsten Computer ApS fraskriver sig ansvar for tab af data, driftsafbrydelser og andre tab som følge af brugen, i det omfang gældende lovgivning tillader det. Dine ufravigelige rettigheder gælder fortsat.',
            'Hadsten Computer ApS disclaims liability for data loss, downtime and other loss arising from use, to the extent allowed by applicable law. Your mandatory legal rights continue to apply.'
        )); ?></p>
        <p><?php echo esc_html(zerobizo_core_text('WordPress-pluginet er udgivet under GPL-2.0-or-later.', 'The WordPress plugin is published under GPL-2.0-or-later.')); ?></p>
        <?php if (!zerobizo_terms_seen()) : ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="zerobizo_acknowledge_terms">
                <?php wp_nonce_field('zerobizo_acknowledge_terms'); ?>
                <button class="button button-primary" type="submit"><?php echo esc_html(zerobizo_core_text('Jeg har læst oplysningerne', 'I have read this information')); ?></button>
            </form>
        <?php endif; ?>
    </section>
    <?php
}

function zerobizo_terms_acknowledge() {
    if (!current_user_can('manage_options')) {
        wp_die('Access denied.', '', array('response' => 403));
    }
    check_admin_referer('zerobizo_acknowledge_terms');
    add_option('zerobizo_terms_seen_at', gmdate('c'), '', false);
    wp_safe_redirect(zerobizo_core_url());
    exit;
}
add_action('admin_post_zerobizo_acknowledge_terms', 'zerobizo_terms_acknowledge');
