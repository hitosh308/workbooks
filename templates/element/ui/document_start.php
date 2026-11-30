<?php
$serviceName = (string)\Cake\Core\Configure::read('App.serviceName', '資格試験問題集');
$title = trim($this->fetch('title'));
?>
<!doctype html>
<html lang="ja">
<head>
    <?= $this->Html->charset() ?>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($title === '' ? $serviceName : $title . ' | ' . $serviceName) ?></title>
    <?= $this->Html->css(['/vendor/bootstrap-5.3.8/bootstrap.min.css', 'ui']) ?>
    <?= $this->Html->script('ui', ['defer' => true]) ?>
    <?= $this->fetch('meta') ?>
    <?= $this->fetch('css') ?>
</head>
<body class="<?= h($bodyClass ?? '') ?>">
<a class="ui-skip" href="#main-content">本文へ移動</a>
