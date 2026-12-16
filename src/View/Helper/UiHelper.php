<?php
declare(strict_types=1);

namespace App\View\Helper;

use App\View\ExternalLink;
use Cake\View\Helper;
use function Cake\Core\h;

/**
 * @extends \Cake\View\Helper<\App\View\AppView>
 * @property \Cake\View\Helper\FormHelper $Form
 * @property \Cake\View\Helper\HtmlHelper $Html
 */
final class UiHelper extends Helper
{
    /**
     * Forms inherit CakePHP CSRF and request data handling from FormHelper.
     *
     * @var array<string>
     */
    protected array $helpers = ['Form', 'Html'];

    /**
     * @param string $name Form field name.
     * @param string $label Visible label or legend.
     * @param string $type Supported input type.
     * @param array<string, mixed> $options CakePHP FormHelper options.
     * @return string
     */
    public function field(string $name, string $label, string $type = 'text', array $options = []): string
    {
        $admin = $this->getView()->getLayout() === 'admin';
        $required = ($options['required'] ?? false) === true;

        $options = [
            'type' => $type,
            'label' => $label . (!$admin && $required ? '（必須）' : ''),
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
        ] + $options;

        return $admin ? $this->adminControl($name, $options) : $this->Form->control($name, $options);
    }

    /**
     * Render an admin control with a badge beside its CakePHP label.
     *
     * @param string $name Form field name.
     * @param array{requiredBadge?: bool|list<array<string, mixed>>, templates?: array<string, string>,
     *   ...<string, mixed>} $options CakePHP options with optional badge and template overrides.
     * @return string
     */
    public function adminControl(string $name, array $options = []): string
    {
        $override = $options['requiredBadge'] ?? null;
        $required = $options['required'] ?? $this->Form->context()->isRequired($name);
        $badge = $override ?? $required;
        unset($options['requiredBadge']);
        if (
            !$badge || ($options['label'] ?? null) === false || !empty($options['disabled'])
            || !empty($options['readonly']) || in_array($options['type'] ?? null, ['hidden', 'submit'], true)
        ) {
            return $this->Form->control($name, $options);
        }

        $label = $options['label'] ?? null;
        $label = is_array($label) ? $label : ['text' => $label];
        $label['templateVars'] = ['requiredBadge' => $this->requiredBadge(is_array($override) ? $override : [])]
            + ($label['templateVars'] ?? $options['templateVars'] ?? []);
        $options['label'] = $label;
        $options['templates'] ??= [];
        foreach (['label', 'nestingLabel'] as $template) {
            $options['templates'][$template] = str_replace(
                '</label>',
                '</label>{{requiredBadge}}',
                $options['templates'][$template] ?? $this->Form->getTemplate($template),
            );
        }
        if ($badge === true && !$required) {
            $options += ['aria-required' => 'true'];
        }

        return $this->Form->control($name, $options);
    }

    /**
     * Add the badge to a custom label or to the legend of a group.
     *
     * @param list<array<string, mixed>> $when Alternative sets of form field conditions.
     * @param bool $group Include the badge in the accessible name of a group.
     * @return string
     */
    public function requiredBadge(array $when = [], bool $group = false): string
    {
        $attributes = $group ? '' : ' aria-hidden="true"';
        if ($when) {
            $attributes .= ' hidden data-required-when="' . h((string)json_encode($when, JSON_THROW_ON_ERROR)) . '"';
        }

        return '<span class="admin-required-badge"' . $attributes . '>必須</span>';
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

    /**
     * @param string $label Visible link text.
     * @param string $url Destination already accepted by the caller's URL policy.
     * @param string $rel Existing link relationship tokens.
     * @param string $class Additional presentation classes.
     * @return string
     */
    public function externalLink(string $label, string $url, string $rel = '', string $class = ''): string
    {
        $attributes = ExternalLink::attributes($url, $rel);
        if ($class !== '') {
            $attributes['class'] = trim($class . ' ' . ($attributes['class'] ?? ''));
        }

        return $this->Html->link($label, $url, $attributes);
    }
}
