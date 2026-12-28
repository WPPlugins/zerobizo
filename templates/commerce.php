<?php
defined('ABSPATH') || exit;
$zerobizo_snapshot = $mode === 'catalog' ? zerobizo_online_catalog_snapshot() : false;
?>
<div class="zb-commerce zb-commerce-<?php echo esc_attr($mode); ?>">
    <?php if (trim($content) !== '') : ?>
        <div class="zb-commerce-content">
            <?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Preserve the page's already filtered WordPress block and shortcode output. ?>
        </div>
    <?php endif; ?>
    <?php if ($zerobizo_snapshot !== false) : ?>
        <?php echo zerobizo_online_catalog_content($zerobizo_snapshot); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered by the escaping catalog snapshot template. ?>
    <?php elseif ($mode === 'catalog' && function_exists('wc_get_product') && function_exists('WC') && WC()->query) : ?>
        <?php list($zerobizo_products, $zerobizo_pagination) = zerobizo_commerce_catalog_page(); ?>
        <section class="zb-commerce-products">
            <h2><?php echo esc_html(zerobizo_core_text('Varer', 'Products')); ?></h2>
            <?php if (!$zerobizo_products) : ?>
                <p><?php echo esc_html(zerobizo_core_text('Der er ingen varer at vise her.', 'There are no products to display here.')); ?></p>
            <?php else : ?>
                <ul class="zb-commerce-grid">
                    <?php foreach ($zerobizo_products as $zerobizo_product) : ?>
                        <?php $zerobizo_price = $zerobizo_product->get_price_html(); ?>
                        <li>
                            <a class="zb-commerce-item" href="<?php echo esc_url($zerobizo_product->get_permalink()); ?>">
                                <?php echo wp_kses_post($zerobizo_product->get_image('woocommerce_thumbnail', array('alt'=>''), false)); ?>
                                <span class="zb-commerce-item-name"><?php echo esc_html($zerobizo_product->get_name()); ?></span>
                                <?php if ($zerobizo_price !== '') : ?>
                                    <span class="zb-commerce-item-price"><?php echo wp_kses_post($zerobizo_price); ?></span>
                                <?php endif; ?>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if ($zerobizo_pagination) : ?>
                <nav class="zb-commerce-pagination" aria-label="<?php echo esc_attr(zerobizo_core_text('Katalogsider', 'Catalog pages')); ?>">
                    <?php echo wp_kses_post($zerobizo_pagination); ?>
                </nav>
            <?php endif; ?>
        </section>
    <?php elseif ($mode === 'shop' && zerobizo_commerce_shop_ready()) : ?>
        <?php
        $zerobizo_cart_page = wc_get_page_id('cart');
        $zerobizo_cart_url = $zerobizo_cart_page > 0 && get_post_status($zerobizo_cart_page) === 'publish' ? wc_get_cart_url() : '';
        ?>
        <section class="zb-commerce-products">
            <div class="zb-commerce-products-heading">
                <h2><?php echo esc_html(zerobizo_core_text('Varer', 'Products')); ?></h2>
                <?php if ($zerobizo_cart_url) : ?>
                    <a class="zb-commerce-cart" href="<?php echo esc_url($zerobizo_cart_url); ?>"><?php echo esc_html(zerobizo_core_text('Se kurven', 'View cart')); ?></a>
                <?php endif; ?>
            </div>
            <?php echo zerobizo_commerce_shop_products(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Native WooCommerce markup and purchase links. ?>
        </section>
    <?php elseif ($mode === 'shop') : ?>
        <p><?php echo esc_html(zerobizo_core_text('Webshoppen er ved at blive sat op.', 'The shop is being set up.')); ?></p>
    <?php endif; ?>
</div>
