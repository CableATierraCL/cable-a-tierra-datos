<?php
/**
 * Row of tabs, one per data project. They are links to other pages, so they have no tab roles.
 *
 * @var array{projects: list<array{name: string, topic: string, url: string, current: bool, note: string}>} $view
 */

defined('ABSPATH') || exit;
?>
<nav class="cat-projects" aria-label="Proyectos de datos">
<ul class="cat-projects__list">
<?php foreach ($view['projects'] as $project) : ?>
<li class="cat-projects__item"><a class="cat-projects__tab" href="<?php echo esc_url($project['url']); ?>"<?php echo $project['current'] ? ' aria-current="true"' : ''; ?>>
<span class="cat-projects__name"><?php echo esc_html($project['name']); ?></span>
<?php if ($project['note'] !== '') : ?>
<span class="cat-projects__note"><?php echo esc_html($project['note']); ?></span>
<?php endif; ?>
<?php if ($project['topic'] !== '') : ?>
<span class="cat-projects__topic"><?php echo esc_html($project['topic']); ?></span>
<?php endif; ?>
</a></li>
<?php endforeach; ?>
</ul>
</nav>
