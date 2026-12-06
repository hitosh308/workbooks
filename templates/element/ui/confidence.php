<?= $this->element('ui/choices', [
    'selectedValue' => $selectedValue ?? null,
    'compact' => true,
    'name' => $name ?? 'confidence',
    'legend' => '自信度（任意）',
    'choices' => $confidenceChoices ?? [
        ['id' => 'low', 'label' => '低'],
        ['id' => 'medium', 'label' => '中'],
        ['id' => 'high', 'label' => '高'],
    ],
]) ?>
