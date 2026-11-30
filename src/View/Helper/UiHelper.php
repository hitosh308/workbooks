<?php
declare(strict_types=1);

namespace App\View\Helper;

use Cake\View\Helper;

/**
 * @extends \Cake\View\Helper<\App\View\AppView>
 * @property \Cake\View\Helper\FormHelper $Form
 */
final class UiHelper extends Helper
{
    /**
     * Forms inherit CakePHP CSRF and request data handling from FormHelper.
     *
     * @var array<string>
     */
    protected array $helpers = ['Form'];

    /**
     * @param string $name Form field name.
     * @param string $label Visible label or legend.
     * @param string $type Supported input type.
     * @param array<string, mixed> $options CakePHP FormHelper options.
     * @return string
     */
    public function field(string $name, string $label, string $type = 'text', array $options = []): string
    {
        $required = ($options['required'] ?? false) === true;

        return $this->Form->control($name, [
            'type' => $type,
            'label' => $label . ($required ? '（必須）' : ''),
            'class' => match ($type) {
                'radio', 'checkbox' => 'form-check-input',
                'select' => 'form-select',
                default => 'form-control',
            },
            'templates' => [
                'inputContainer' => '<div class="ui-field mb-3">{{content}}</div>',
                'inputContainerError' => '<div class="ui-field mb-3">{{content}}{{error}}</div>',
                'error' => '<div id="{{id}}" class="form-error">{{content}}</div>',
            ],
        ] + $options);
    }

    /**
     * @param string $url Candidate external URL.
     * @return bool
     */
    public function isHttpsUrl(string $url): bool
    {
        $parts = parse_url($url);

        return filter_var($url, FILTER_VALIDATE_URL) !== false && ($parts['scheme'] ?? null) === 'https'
            && !isset($parts['user']) && !isset($parts['pass']) && !str_contains($url, '\\');
    }
}
