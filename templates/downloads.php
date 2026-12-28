<?php
defined('ABSPATH') || exit;

wp_enqueue_style('zerobizo-download-page', plugins_url('download-page.css', dirname(__DIR__) . '/zerobizo.php'), array(), ZEROBIZO_CORE_VERSION);
zerobizo_download_assets();
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php if (!current_theme_supports('title-tag')) : ?>
        <title>Downloads · Zerobizo</title>
    <?php endif; ?>
    <?php wp_head(); ?>
</head>
<body <?php body_class('zb-front-template'); ?>>
<?php wp_body_open(); ?>
<?php zerobizo_front_downloads(); ?>
<?php wp_footer(); ?>
</body>
</html>
