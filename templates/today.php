<?php
/**
 * Today's sentence and its date line. No heading: the page decides where it sits.
 *
 * @var array<string, mixed> $view
 */

defined('ABSPATH') || exit;
?>
<div class="cat-detail cat-detail--today">
<p><?php echo esc_html((string) $view['headline']); ?></p>
<?php if ($view['outdated'] !== null) : ?>
<p class="cat-detail__flag" role="status"><?php echo esc_html((string) $view['outdated']); ?></p>
<?php else : ?>
<p class="cat-detail__asof"><?php echo esc_html((string) $view['updated']); ?></p>
<?php endif; ?>
</div>
