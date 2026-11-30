<?php
use Cake\Routing\Router;

$url = Router::url($canonical, true);
$this->assign('title', $title);
$this->start('meta');
?>
<meta name="description" content="<?= h($description) ?>">
<link rel="canonical" href="<?= h($url) ?>">
<meta property="og:type" content="website">
<meta property="og:title" content="<?= h($title) ?>">
<meta property="og:description" content="<?= h($description) ?>">
<meta property="og:url" content="<?= h($url) ?>">
<?php if ($noindex) : ?>
<meta name="robots" content="noindex,follow">
<?php endif; ?>
<?php $this->end(); ?>
