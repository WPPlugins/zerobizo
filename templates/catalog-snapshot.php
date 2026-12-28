<?php
defined('ABSPATH') || exit;
?>
<section class="zb-commerce-products">
    <h2><?php echo esc_html(zerobizo_core_text('Varer', 'Products')); ?></h2>
    <?php if ($all_groups) : ?>
        <nav class="zb-commerce-groups" aria-label="<?php echo esc_attr(zerobizo_core_text('Varegrupper','Product categories')); ?>">
            <a href="<?php echo esc_url($base); ?>"><?php echo esc_html(zerobizo_core_text('Alle varer','All products')); ?></a>
            <?php foreach (array_merge($parents, $children) as $zerobizo_catalog_group) : ?>
                <a href="<?php echo esc_url(add_query_arg('zb_catalog_group', $zerobizo_catalog_group['id'], $base)); ?>"
                    <?php if ($zerobizo_catalog_group['id'] === $group) : ?>aria-current="page"<?php endif; ?>><?php echo esc_html($zerobizo_catalog_group['name']); ?></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
    <?php if (!$items) : ?>
        <p><?php echo esc_html(zerobizo_core_text('Der er ingen varer at vise her.', 'There are no products to display here.')); ?></p>
    <?php else : ?>
        <ul class="zb-commerce-grid">
            <?php foreach ($items as $zerobizo_catalog_item) : ?>
                <?php $zerobizo_catalog_product = zerobizo_online_catalog_woo_product($zerobizo_catalog_item['sku']); ?>
                <li>
                    <article class="zb-commerce-item">
                        <?php if ($zerobizo_catalog_item['thumbnail'] !== '') : ?>
                            <img loading="lazy" decoding="async" src="<?php echo esc_attr($zerobizo_catalog_item['thumbnail']); ?>" alt="">
                        <?php elseif ($zerobizo_catalog_product) : ?>
                            <?php echo wp_kses_post($zerobizo_catalog_product->get_image('woocommerce_thumbnail', array('alt'=>''), false)); ?>
                        <?php endif; ?>
                        <span class="zb-commerce-item-name"><?php echo esc_html($zerobizo_catalog_item['name']); ?></span>
                        <?php if ($zerobizo_catalog_prices) : ?><span class="zb-commerce-item-price">
                            <?php if ($zerobizo_catalog_product && $zerobizo_catalog_product->get_price_html() !== '') : ?>
                                <?php echo wp_kses_post($zerobizo_catalog_product->get_price_html()); ?>
                            <?php else : ?>
                                <?php echo esc_html(number_format_i18n($zerobizo_catalog_item['price'] / 100, 2) . ' DKK'); ?>
                            <?php endif; ?>
                        </span><?php endif; ?>
                        <?php if ($zerobizo_catalog_stock && is_bool($zerobizo_catalog_item['available'] ?? null)) : ?>
                            <span><?php echo esc_html($zerobizo_catalog_item['available'] ? zerobizo_core_text('På lager','In stock') : zerobizo_core_text('Ikke på lager','Out of stock')); ?></span>
                        <?php endif; ?>
                        <?php if ($zerobizo_catalog_product) : ?>
                            <a class="zb-commerce-product-link" href="<?php echo esc_url($zerobizo_catalog_product->get_permalink()); ?>"><?php echo esc_html(zerobizo_core_text('Se i webshoppen','View in shop')); ?></a>
                        <?php endif; ?>
                    </article>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($pagination) : ?>
        <nav class="zb-commerce-pagination" aria-label="<?php echo esc_attr(zerobizo_core_text('Katalogsider','Catalog pages')); ?>">
            <?php echo wp_kses_post($pagination); ?>
        </nav>
    <?php endif; ?>
</section>
