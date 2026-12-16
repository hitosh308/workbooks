<?php
use App\Service\RakutenTextLink;

$input = preg_replace('/\.([^.]+)/', '[$1]', $prefix);
$control = fn(string $key, string $label, array $badge = []) =>
    $this->Ui->adminControl($prefix . '.' . $key, ['label' => $label, 'class' => 'form-control', 'requiredBadge' => $badge,
        'value' => $offer[$key] ?? (in_array($key, ['id', 'sort_order'], true) ? '0' : ''),
        'type' => match ($key) {'affiliate_html' => 'textarea', 'checked_at' => 'date', default => 'text'},
        'maxlength' => $key === 'affiliate_html' ? RakutenTextLink::HTML_LIMIT : RakutenTextLink::URL_LIMIT]);
?>
<?= $control('id', '変更する販売先（新規は0）', [$offerWhen + [$input . '[previous_url]' => true]]) ?>
<?= $control('provider', 'ASPコード', [$offerWhen]) ?>
<?= $control('previous_url', '差し替え前のURL', [$offerWhen + [$input . '[id]' => ['not' => '0']]]) ?>
<fieldset>
    <legend class="h6">販売先リンク<?= $this->Ui->requiredBadge([
        $offerWhen + [$input . '[provider]' => false],
        $offerWhen + [$input . '[provider]' => RakutenTextLink::PROVIDER],
    ], group: true) ?></legend>
    <?= $control('affiliate_url', 'アフィリエイトURL', [$offerWhen + [
        $input . '[provider]' => ['not' => RakutenTextLink::PROVIDER],
    ]]) ?>
    <?= $control('affiliate_html', '楽天のASP公式テキストリンクHTML') ?>
</fieldset>
<?= $control('checked_at', 'リンク確認日（JST）') ?>
<?= $control('sort_order', '販売先の表示順') ?>
