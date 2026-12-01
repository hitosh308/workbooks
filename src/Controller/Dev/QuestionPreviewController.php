<?php
declare(strict_types=1);

namespace App\Controller\Dev;

use App\Controller\AppController;
use App\Service\Question\Question;
use App\Service\Question\QuestionMarkdown;
use Cake\Http\Exception\NotFoundException;
use InvalidArgumentException;
use function Cake\Core\env;

/**
 * Isolated preview with synthetic questions and simulated answer persistence.
 *
 * @phpstan-import-type Grade from \App\Service\Question\Question
 */
final class QuestionPreviewController extends AppController
{
    public const EXAMPLES = [
        'single' => '単一選択',
        'fixed' => '複数選択（指定あり）',
        'multiple' => '複数選択（指定なし）',
        'true-false' => '正誤式',
        'save-failure' => '模擬保存失敗',
        'unsubmitted' => '提出前テスト',
    ];

    /**
     * @param string $example Isolated scenario.
     * @return void
     */
    public function index(string $example): void
    {
        if (!UiPreviewController::enabled() || !isset(self::EXAMPLES[$example])) {
            throw new NotFoundException();
        }
        $this->request->allowMethod(['get', 'head', 'post']);
        $videoEnabled = env('DEV007_VIDEO_ENABLED') === '1';
        $frameSource = $videoEnabled ? 'https://www.youtube-nocookie.com' : "'none'";
        $this->setResponse($this->getResponse()->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex')
            ->withHeader('Content-Security-Policy', "default-src 'self'; object-src 'none'; base-uri 'none';"
                . " frame-ancestors 'none'; form-action 'self'; frame-src $frameSource"));

        $question = $this->question($example);
        $session = $this->request->getSession();
        $key = 'Dev007.' . $example;
        $order = $session->read($key . '.order');
        if ($order === null) {
            $order = $question->newOrder($this->request->getQuery('shuffle') !== 'off');
            $session->write($key . '.order', $order);
        }
        $before = $question->beforeAnswer($order);
        /** @var Grade|null $answer */
        $answer = $session->read($key . '.answer');
        $error = null;
        $notice = null;
        if ($this->request->is('post') && $answer === null) {
            try {
                $selected = $this->formIds($this->request->getData('selected'), $before['type'] === 'MULTIPLE');
                $confidence = $this->request->getData('confidence');
                $answer = $question->grade($selected, $confidence === '' ? null : $confidence);
                if ($example === 'save-failure') {
                    $this->setResponse($this->getResponse()->withStatus(503));
                    $error = '模擬保存に失敗しました。';
                    $answer = null;
                } else {
                    $session->write($key . '.answer', $answer);
                }
            } catch (InvalidArgumentException $exception) {
                $error = $exception->getMessage();
                $this->setResponse($this->getResponse()->withStatus(422));
            }
        }
        if ($example === 'unsubmitted' && $answer !== null) {
            $notice = 'テストの回答を模擬保存しました。提出前です。';
        }

        /** @var Grade|null $visibleAnswer */
        $visibleAnswer = $example === 'unsubmitted' ? null : $session->read($key . '.answer');
        $after = $question->afterAnswer(
            static fn(int $examId, int $inclusionId, int $versionId): ?array => $visibleAnswer,
            $order,
            [['title' => 'PHP マニュアル', 'url' => 'https://www.php.net/manual/ja/', 'reference' => '演習用参照例']],
        );
        $markdown = new QuestionMarkdown([
            'diagram' => ['url' => '/img/questions/dev007-diagram.png', 'alt' => '処理の流れを示す模式図'],
        ]);

        $this->set([
            'example' => $example, 'examples' => self::EXAMPLES, 'question' => $before, 'result' => $after,
            'markdown' => $markdown,
            'explanationMarkdown' => new QuestionMarkdown([
                'pair' => ['url' => '/img/questions/dev007-pair.png', 'alt' => '4個を2個ずつに分けた図'],
            ]),
            'error' => $error, 'notice' => $notice, 'locked' => $answer !== null,
            'videoUrl' => $after === null ? null : $markdown->videoUrl('YOUTUBE', 'aqz-KE-bpKQ', $videoEnabled),
        ]);
        $this->viewBuilder()->setLayout('exercise');
    }

    /**
     * Convert form values to the same integer contract as a typed caller.
     *
     * @param mixed $value Posted value.
     * @param bool $multiple Multiple-choice format.
     * @return list<int>
     */
    private function formIds(mixed $value, bool $multiple): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (!$multiple) {
            $value = [$value];
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException('選択肢が無効です。');
        }

        return array_map(static function (mixed $id): int {
            if (!is_string($id) || !preg_match('/\A[1-9][0-9]*\z/', $id) || (string)(int)$id !== $id) {
                throw new InvalidArgumentException('選択肢が無効です。');
            }

            return (int)$id;
        }, $value);
    }

    /**
     * @param string $example Preview fixture.
     * @return \App\Service\Question\Question
     */
    private function question(string $example): Question
    {
        $multiple = in_array($example, ['fixed', 'multiple'], true);
        $trueFalse = $example === 'true-false';
        $body = match ($example) {
            'fixed', 'multiple' => '偶数を選んでください。',
            'true-false' => '整数4は偶数です。',
            default => <<<'MARKDOWN'
次の表と数式をもとに、**偶数**を1つ選んでください。

| 分類 | 条件 |
| --- | --- |
| 偶数 | 2で割り切れる |

整数 `math: n` が偶数なら、ある整数 `math: k` に対して次の式が成り立ちます。

```math
n = 2k
```

```php
// 余りがゼロなら偶数
$isEven = $number % 2 === 0;
```

![処理の流れ](media:diagram)
MARKDOWN,
        };
        $choices = match ($example) {
            'true-false' => ['正しい', '誤り'],
            'fixed', 'multiple' => ['`4`', '`7`', '`12`', '`15`', '`21`'],
            default => ['`4`', '`7`', '`15`'],
        };
        $version = (int)array_search($example, array_keys(self::EXAMPLES), true) + 1;
        $rows = [];
        foreach ($choices as $index => $label) {
            $correct = $index === 0 || ($multiple && $index === 2);
            $rows[] = [
                'id' => $version * 10 + $index + 1, 'body' => $label, 'is_correct' => $correct,
                'explanation' => $correct ? '2で割り切れます。' : '2で割ると余りが出ます。',
            ];
        }
        if ($trueFalse) {
            $rows[1]['explanation'] = '4は2で割り切れるため、設問の記述は正しいです。';
        }

        return new Question([
            'id' => $version, 'version_id' => $version, 'version_no' => 1,
            'exam_id' => 1, 'inclusion_id' => $version, 'exam' => 'デモ試験版',
            'certification_id' => 1, 'certification' => '検証用資格',
            'code' => $example, 'type' => $multiple ? 'MULTIPLE' : 'SINGLE', 'body' => $body,
            'explanation' => "整数を2で割った余りが **0** のとき、その整数は偶数です。\n\n"
                . '![偶数の例](media:pair)',
            'difficulty' => 'BASIC', 'required' => $multiple ? ($example === 'fixed' ? 2 : null) : 1,
            'shuffle' => !$trueFalse, 'status' => 'PUBLISHED',
        ], $rows);
    }
}
