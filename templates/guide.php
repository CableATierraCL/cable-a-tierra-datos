<?php
/**
 * Reading guide. Static: renders only what Methodology\Facts::guide() hands over (plain text,
 * escaped here), with no data access.
 *
 * @var array<string, mixed> $view
 */

defined('ABSPATH') || exit;
?>
<section class="cat-detail cat-detail--guide" id="<?php echo esc_attr((string) $view['id']); ?>" aria-labelledby="<?php echo esc_attr((string) $view['titleId']); ?>">
<h2 class="cat-detail__title" id="<?php echo esc_attr((string) $view['titleId']); ?>"><?php echo esc_html((string) $view['title']); ?></h2>
<dl class="cat-detail__terms">
<?php foreach ($view['terms'] as $term) : ?>
<dt><?php echo esc_html((string) $term['term']); ?></dt>
<dd><?php echo esc_html((string) $term['text']); ?></dd>
<?php endforeach; ?>
</dl>
</section>
