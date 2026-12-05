<?php
declare(strict_types=1);

namespace App\Test\TestCase\View;

use App\View\AppView;
use Cake\TestSuite\TestCase;

final class WithdrawalResultTest extends TestCase
{
    public function testUnfinishedResultsDirectMembersToOperatorSupport(): void
    {
        $headings = [
            'processing' => '退会が確定しました',
            'unknown' => '退会の確定状態を確認できません',
        ];
        foreach ($headings as $result => $heading) {
            $view = new AppView();
            $view->disableAutoLayout();
            $view->set('result', $result);
            $html = $view->render('/MemberAccess/withdrawal_result');

            self::assertStringContainsString($heading, $html);
            self::assertStringContainsString('運営窓口へお問い合わせください', $html);
            self::assertStringNotContainsString('退会が完了しました', $html);
            self::assertStringNotContainsString('/account/withdrawal', $html);
            if ($result === 'unknown') {
                self::assertStringContainsString('退会手続きを再送せず', $html);
            }
        }
    }
}
