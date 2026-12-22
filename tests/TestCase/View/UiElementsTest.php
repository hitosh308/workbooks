<?php
declare(strict_types=1);

namespace App\Test\TestCase\View;

use App\Service\Content\Aut017Registration;
use App\View\AppView;
use Cake\TestSuite\TestCase;

final class UiElementsTest extends TestCase
{
    public function testCertificationUsesConfiguredAndDefaultCategoryIconsWhenProvided(): void
    {
        $view = new AppView();
        $data = [
            'name' => '架空資格',
            'version' => '2026年度版',
            'questionCount' => 0,
            'categories' => [3 => 'IT', 8 => '基礎'],
            'url' => '/certifications/sample-ai',
        ];

        $card = $view->element('ui/certification', $data + ['categoryIcons' => [3 => 'it', 8 => null]]);
        self::assertMatchesRegularExpression(
            '~data-category-icon="it"[^>]*>\s*<path[^>]*/>\s*</svg>\s*<span>IT</span>~',
            $card,
        );
        self::assertMatchesRegularExpression(
            '~data-category-icon="default"[^>]*>\s*<path[^>]*/>\s*</svg>\s*<span>基礎</span>~',
            $card,
        );
        self::assertStringContainsString('収録 0問（準備中）', $card);
        self::assertStringContainsString('href="/certifications/sample-ai"', $card);

        $plainCard = $view->element('ui/certification', $data);
        self::assertStringNotContainsString('data-category-icon', $plainCard);
        self::assertMatchesRegularExpression('/<li class="catalog-tag">\s*基礎\s*<\/li>/', $plainCard);
    }

    public function testAut017ViewsDisplayAiPassesAndRegistrationHoldsSeparately(): void
    {
        $view = new AppView();
        $view->set('page', 1);
        $result = [
            'aut017' => Aut017Registration::FORMAT,
            'counts' => ['requested' => 50, 'produced' => 50, 'passed' => 50, 'registered' => 47,
                'registration_held' => 3, 'held' => 0, 'failed' => 0, 'unproduced' => 0],
        ];
        $historic = $result;
        unset($historic['counts']['registration_held']);
        $historic['counts']['passed'] = 47;
        $historic['counts']['held'] = 3;
        $historic['errors'] = [48 => 'draft_scope', 49 => 'draft_scope', 50 => 'draft_scope'];
        foreach ([$result, $historic] as $receipt) {
            $encoded = json_encode($receipt, JSON_THROW_ON_ERROR);
            $url = static fn(): string => '/admin/quality';
            $history = $view->element('aut_production/history', [
                'detail' => [
                    'id' => 1, 'scheduled_on' => '2026-12-18', 'cert_name' => '資格', 'exam_name' => '試験',
                    'status' => 'PARTIALLY_COMPLETED', 'question_count' => 50, 'result' => $encoded,
                    'registration_result_id' => 1, 'issued_conditions' => null, 'issued_revision_no' => 1,
                    'result_status' => 'REGISTERED', 'processed_at' => '2026-12-18 00:00:00', 'attempts' => [],
                    'request_uuid' => 'e7f2b7fa-45cf-4833-8062-173bae3116ca', 'retry_source_id' => null, 'retries' => [],
                ],
                'jobs' => [], 'page' => 1, 'owner' => false, 'url' => $url,
                'date' => '2026-12-22', 'issueMessage' => static fn(): ?string => null,
                'label' => static fn(string $status) => $status,
            ]);
            $publication = $view->element('aut_publication', [
                'aut' => [
                    'package' => ['id' => 1, 'status' => 'REGISTERED', 'processed_at' => '2026-12-18 00:00:00',
                        'result' => $encoded],
                    'counts' => ['published' => 0, 'pending' => 47, 'held' => 0],
                    'receipts' => [], 'receipt' => null, 'rows' => [], 'candidates' => [], 'page' => 1, 'pages' => 1,
                    'issue' => null, 'warnings' => [], 'owner' => false,
                ],
                'url' => $url, 'context' => [], 'autError' => null, 'autApproval' => null,
            ]);
            foreach (['AI合格数' => 50, '登録件数' => 47, '登録保留数' => 3] as $label => $total) {
                self::assertMatchesRegularExpression("~>$label</dt>\s*<dd[^>]*>{$total}問</dd>~u", $history);
            }
            foreach (['AI合格' => 50, '登録' => 47, '登録保留' => 3] as $label => $total) {
                self::assertStringContainsString("<dt>$label</dt><dd>{$total}件</dd>", $publication);
            }
        }
    }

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
