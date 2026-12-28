<?php
defined('ABSPATH') || exit;

function zerobizo_front_download_url() {
    return zerobizo_library_url();
}

function zerobizo_front_is_download() {
    global $wp;
    $method = sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($method, array('get', 'head'), true) || is_feed() || is_embed()) return false;

    // Test the rewrite selected by WordPress or the documented query-string route.
    $matched = in_array($wp->matched_rule ?? '', array('^download/?$', '^download/([a-z0-9-]+)/?$'), true);
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the complete legacy flag by strict equality. The directory is read-only.
    $legacy = wp_unslash($_GET['zerobizo_downloads'] ?? '') === '1';
    if (!$matched && !$legacy && get_query_var('zb_library') !== '1') return false;

    $request_path = wp_parse_url(wp_unslash($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare the parsed path to the exact home path without changing URL escapes.
    $home_path = wp_parse_url(home_url('/'), PHP_URL_PATH);
    if (!is_string($request_path) || !is_string($home_path)) return false;
    $home_path = untrailingslashit($home_path);
    if ($request_path !== $home_path && strpos($request_path, $home_path . '/') !== 0) return false;
    if ($matched) return true;

    // Query-style links are served at the site home, including on plain permalinks.
    if (!is_home() && !is_front_page()) return false;
    return in_array($request_path, array($home_path, $home_path . '/', $home_path . '/index.php'), true);
}

add_action('template_redirect', function () {
    if (!zerobizo_front_is_download()) return;
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard page-cache signal recognized by caching plugins.
    // Older WordPress versions need explicit private/no-store directives for logged-out visitors.
    // The site theme can render this route first and calls nocache_headers() too.
    add_filter('nocache_headers', function ($headers) {
        $headers['Cache-Control'] = 'private, no-store, no-cache, must-revalidate, max-age=0';
        return $headers;
    });
}, -2);

add_action('template_redirect', function () {
    if (!zerobizo_front_is_download()) return;
    nocache_headers();
    $slug = zerobizo_library_slug();
    if ($slug && empty(zerobizo_library_category($slug)['listed'])) zerobizo_library_deny();
    status_header(200);
    require __DIR__ . '/templates/downloads.php';
    exit;
}, 0);

function zerobizo_front_downloads() {
    $blog = (int)get_option('page_for_posts');
    $download_logo = zerobizo_brand_image('zb-download-brand-mark','downloads');
    ?>
    <div class="zb-front zb-front-downloads">
        <header class="zb-front-header">
            <a class="zb-front-brand" href="<?php echo esc_url(home_url('/')); ?>">
                <?php if ($download_logo) : ?>
                    <?php echo wp_kses_post($download_logo); ?>
                <?php else : ?>
                    <img src="<?php echo esc_url(plugins_url('zerobizo-z.png', __FILE__)); ?>" width="40" height="40" alt="">
                <?php endif; ?>
                <strong>Zerobizo</strong>
            </a>
            <nav aria-label="<?php echo esc_attr(zerobizo_core_text('Hovedmenu', 'Main menu')); ?>">
                <a href="<?php echo esc_url(home_url('/')); ?>"><?php echo esc_html(zerobizo_core_text('Forside', 'Home')); ?></a>
                <?php if ($blog && get_post_status($blog) === 'publish') : ?>
                    <a href="<?php echo esc_url(get_permalink($blog)); ?>">Blog</a>
                <?php endif; ?>
                <?php if (shortcode_exists('zerobizo_nyhedsbrev')) : ?>
                    <a href="<?php echo esc_url(zerobizo_core_signup_url()); ?>"><?php echo esc_html(zerobizo_core_text('Nyhedsbreve', 'Newsletters')); ?></a>
                <?php endif; ?>
                <a href="<?php echo esc_url(zerobizo_front_download_url()); ?>" aria-current="page">Downloads</a>
            </nav>
        </header>
        <div class="zb-front-body">
            <main class="zb-front-main">
                <h1 class="zb-download-heading">Downloads</h1>
                <section id="zb-downloads" aria-label="<?php echo esc_attr(zerobizo_core_text('Hent Zerobizo', 'Download Zerobizo')); ?>">
                    <?php zerobizo_library_render_public(zerobizo_library_slug(), true); ?>
                    <?php if (!zerobizo_library_slug() && zerobizo_release_get()['published']) echo do_shortcode('[zerobizo_download layout="page"]'); ?>
                </section>
            </main>
        </div>
    </div>
    <?php
}
