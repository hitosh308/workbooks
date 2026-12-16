<?php
declare(strict_types=1);

namespace App\Test\TestCase\View\Helper;

use App\View\AppView;
use Cake\TestSuite\TestCase;
use Cake\View\Form\ArrayContext;

final class UiHelperTest extends TestCase
{
    public function testAdminControlPreservesEscapingLabelTargetAndError(): void
    {
        $view = new AppView();
        $view->Form->create(new ArrayContext(['required' => ['name' => true], 'errors' => ['name' => ['入力エラー']]]));
        $html = $view->Ui->adminControl('name', [
            'label' => ['text' => '<資格名>', 'class' => 'form-label'],
            'templates' => ['error' => '<div id="{{id}}" class="form-error">{{content}}</div>'],
        ]);

        self::assertStringContainsString('<label class="form-label" for="name">&lt;資格名&gt;</label><span', $html);
        self::assertStringContainsString('aria-hidden="true">必須</span>', $html);
        self::assertStringContainsString('required="required"', $html);
        self::assertStringContainsString('aria-invalid="true"', $html);
        self::assertStringContainsString('aria-describedby="name-error"', $html);
        self::assertStringContainsString('<div id="name-error" class="form-error">入力エラー</div>', $html);
        self::assertSame(1, substr_count($html, 'admin-required-badge'));
        $view->Form->end();
    }

    public function testAdminControlRendersExactlyOneBadgeForDifferentControlTypes(): void
    {
        $view = new AppView();
        foreach (['text', 'number', 'date', 'select', 'radio', 'checkbox', 'file', 'textarea'] as $type) {
            $options = ['label' => '項目名', 'type' => $type];
            if (in_array($type, ['select', 'radio'], true)) {
                $options['options'] = ['a' => '選択肢 A', 'b' => '選択肢 B'];
            }
            $required = $view->Ui->adminControl('field', ['required' => true] + $options);
            self::assertStringContainsString('項目名</label><span', $required, $type);
            self::assertSame(1, substr_count($required, 'admin-required-badge'), $type);
            self::assertStringNotContainsString('（必須）', $required, $type);
            self::assertStringNotContainsString('admin-required-badge', $view->Ui->adminControl('field', $options));
        }
    }

    public function testDisplayOnlyBadgeDoesNotSetNativeConstraint(): void
    {
        $view = new AppView();
        $html = $view->Ui->adminControl('date', ['type' => 'date', 'requiredBadge' => true]);
        self::assertStringContainsString('aria-required="true"', $html);
        self::assertStringNotContainsString(' required="required"', $html);

        $html = $view->Ui->adminControl('date', ['type' => 'date', 'requiredBadge' => [['kind' => '"<FIXED>']]]);
        self::assertStringContainsString('hidden data-required-when="', $html);
        self::assertStringContainsString('&lt;FIXED&gt;', $html);
        self::assertStringNotContainsString('aria-required=', $html);
        self::assertStringNotContainsString(' required="required"', $html);

        foreach (['readonly' => true, 'disabled' => true, 'type' => 'hidden', 'label' => false] as $key => $value) {
            $html = $view->Ui->adminControl('date', [$key => $value, 'required' => true]);
            self::assertStringNotContainsString('admin-required-badge', $html);
        }
        $public = $view->Ui->field('name', '資格名', options: ['required' => true]);
        self::assertStringContainsString('資格名（必須）', $public);
        self::assertStringNotContainsString('admin-required-badge', $public);
        $view->setLayout('admin');
        $admin = $view->Ui->field('name', '資格名', options: ['required' => true]);
        self::assertStringContainsString('admin-required-badge', $admin);
        self::assertStringNotContainsString('（必須）', $admin);
    }
}
