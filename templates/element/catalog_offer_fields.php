<?php
use App\Service\RakutenTextLink;

foreach (['id' => '変更する販売先（新規は0）', 'provider' => 'ASPコード', 'previous_url' => '差し替え前のURL',
    'affiliate_url' => 'アフィリエイトURL', 'affiliate_html' => '楽天のASP公式テキストリンクHTML',
    'checked_at' => 'リンク確認日（JST）', 'sort_order' => '販売先の表示順'] as $key => $label) :
    ?>
    <?= $this->Form->control($prefix . '.' . $key, ['label' => $label, 'class' => 'form-control',
        'value' => $offer[$key] ?? (in_array($key, ['id', 'sort_order'], true) ? '0' : ''),
        'type' => match ($key) {'affiliate_html' => 'textarea', 'checked_at' => 'date', default => 'text'},
        'maxlength' => $key === 'affiliate_html' ? RakutenTextLink::HTML_LIMIT : RakutenTextLink::URL_LIMIT]) ?>
<?php endforeach; ?>
