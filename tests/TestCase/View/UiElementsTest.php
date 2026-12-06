<?php
declare(strict_types=1);

namespace App\Test\TestCase\View;

use App\View\AppView;
use Cake\TestSuite\TestCase;

final class UiElementsTest extends TestCase
{
    public function testMaterialRequiresEligibleScreenAndStandardLayout(): void
    {
        $view = new AppView();
        $data = [
            'name' => '<b>教材</b>',
            'certification' => '資格',
            'version' => '2026',
            'description' => '説明',
            'url' => 'javascript:alert(1)',
            'image' => 'img/sample.png',
            'imageAlt' => '教材の表紙',
        ];
        foreach (['S005', 'S006', 'S011', 'S014'] as $screen) {
            $material = $view->element('ui/material', $data + ['screenId' => $screen]);
            self::assertStringContainsString('広告', $material);
            self::assertStringContainsString('&lt;b&gt;教材&lt;/b&gt;', $material);
            self::assertStringContainsString('alt="教材の表紙"', $material);
            self::assertStringNotContainsString('javascript:', $material);
        }
        self::assertSame('', $view->element('ui/material', $data + ['screenId' => 'S009']));
        self::assertSame('', $view->element('ui/material', $data + ['screenId' => 'S005', 'inExercise' => true]));
        $view->setLayout('exercise');
        self::assertSame('', $view->element('ui/material', $data + ['screenId' => 'S005']));
    }

    public function testScoreRingPreservesPrecisionWithoutInlineStyles(): void
    {
        $view = new AppView();
        foreach ([null, 0, 37.5, 100] as $accuracy) {
            $html = $view->element('practice/result_summary', [
                'result' => ['accuracy' => $accuracy],
                'labels' => [],
            ]);
            self::assertStringNotContainsString(' style=', $html);
            self::assertStringContainsString($accuracy === null ? '未測定' : $accuracy . '%', $html);
            if ($accuracy === null) {
                self::assertStringNotContainsString('<svg', $html);
            } else {
                self::assertStringContainsString('stroke-dasharray="' . $accuracy . ' 100"', $html);
            }
        }
    }

    public function testExplanationRequiresExplicitConfirmation(): void
    {
        $view = new AppView();
        $data = [
            'explanation' => 'secret <mark>correct choice</mark>',
            'status' => 'correct',
            'sources' => [['title' => '公式資料', 'reference' => '第1章', 'url' => 'https://example.com/']],
        ];
        self::assertSame('', $view->element('ui/explanation', $data));
        self::assertSame('', $view->element('ui/explanation', $data + ['confirmed' => false]));
        $html = $view->element('ui/explanation', $data + ['confirmed' => true]);
        self::assertStringContainsString('&lt;mark&gt;correct choice', $html);
        self::assertStringContainsString('noopener noreferrer', $html);
    }
}
