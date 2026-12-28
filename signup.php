<?php
defined('ABSPATH') || exit;

function zerobizo_core_signup_url() {
    return add_query_arg('zerobizo_tilmeld', '1', home_url('/'));
}

add_action('template_redirect', function () {
    $signup_route = sanitize_text_field(wp_unslash($_GET['zerobizo_tilmeld'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- GET only displays the form.
    if ($signup_route !== '1' || !shortcode_exists('zerobizo_nyhedsbrev') ||
        !function_exists('zerobizo_news_page')) {
        return;
    }

    zerobizo_news_page(
        zerobizo_core_text('Tilmeld dig nyhedsbrevet', 'Subscribe to the newsletter'),
        zerobizo_core_text(
            'Vælg, hvad du vil høre om. Du får en mail med et link, hvor du bekræfter din tilmelding.',
            'Choose what you would like to hear about. We will email you a link to confirm your subscription.'
        ),
        do_shortcode('[zerobizo_nyhedsbrev]')
    );
}, 0);
