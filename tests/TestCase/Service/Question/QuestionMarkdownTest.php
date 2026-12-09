<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Question;

use App\Service\Question\QuestionMarkdown;
use Cake\Routing\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuestionMarkdownTest extends TestCase
{
    public function testRichContent(): void
    {
        $renderer = new QuestionMarkdown(['figure' => ['url' => '/img/questions/example.png', 'alt' => '図の説明']]);
        $result = $renderer->render(<<<'MARKDOWN'
## 見出し

**強調** と `<sample>`、`math: x^2`、[外部資料](https://example.org/)

- 箇条書き

1. 番号

> 引用

| 列 |
| --- |
| 内容 |

![図](media:figure)

```php
<sample>日本語</sample>
```

```math
x^2
```
MARKDOWN);
        self::assertSame([], $result['violations']);
        foreach (
            [
            '<h2>', '<strong>', '<ul>', '<ol>', '<blockquote>', '<table>', '<p>', '<pre>',
            '<code>&lt;sample&gt;', 'alt="図の説明"', 'src="/img/questions/example.png"',
            'href="https://example.org/"', 'data-math="inline"', 'language-math', '&lt;sample&gt;日本語',
            ] as $html
        ) {
            self::assertStringContainsString($html, $result['html']);
        }
    }

    public function testExternalLinksOpenInNewTabAndSameOriginLinksStayInPlace(): void
    {
        $base = Router::fullBaseUrl();
        Router::fullBaseUrl('https://workbooks.example');
        try {
            $result = (new QuestionMarkdown())->render(<<<'MARKDOWN'
[**外部資料**](https://example.org/ "参照先")
[サイト内](https://WORKBOOKS.example:443/certifications)
MARKDOWN);
        } finally {
            Router::fullBaseUrl($base);
        }

        self::assertSame([], $result['violations']);
        self::assertStringContainsString('target="_blank"', $result['html']);
        self::assertStringContainsString('rel="noopener"', $result['html']);
        self::assertStringContainsString('aria-description="別タブで開きます"', $result['html']);
        self::assertStringContainsString('title="参照先"><strong>外部資料</strong></a>', $result['html']);
        self::assertStringContainsString('<a href="https://WORKBOOKS.example:443/certifications">サイト内</a>', $result['html']);
    }

    #[DataProvider('rejectedContent')]
    public function testUnsafeConstructIsRejectedAtInputAndRemovedAtOutput(
        string $markdown,
        string $violation,
        string $rejectedHtml,
    ): void {
        $renderer = new QuestionMarkdown([
            'svg' => ['url' => '/img/questions/example.svg', 'alt' => '画像'],
            'no-alt' => ['url' => '/img/questions/example.png', 'alt' => ' '],
        ]);
        $result = $renderer->render($markdown);
        self::assertContains($violation, $result['violations']);
        self::assertStringNotContainsString($rejectedHtml, $result['html']);
    }

    public static function rejectedContent(): array
    {
        return [
            ['<script>/* fixture */</script>', 'html', '<script'],
            ['<iframe title="fixture"></iframe>', 'html', '<iframe'],
            ['**説明** <span onclick="fixture">文字</span>', 'html', 'onclick'],
            ['<svg><title>fixture</title></svg>', 'html', '<svg'],
            ['![svg](media:svg)', 'image', '<img'],
            ['![alt](media:no-alt)', 'image', '<img'],
            ['![外部](https://example.org/figure.png)', 'image', '<img'],
            ['![任意](/img/questions/unregistered.png)', 'image', '<img'],
            ['[fixture](javascript:fixture)', 'link', 'href='],
            ['[fixture](data:text/plain,fixture)', 'link', 'href='],
            ['[fixture](javascript&#58;fixture)', 'link', 'href='],
            ['[fixture](javascript%3Afixture)', 'link', 'href='],
            ['[fixture](//example.org/)', 'link', 'href='],
        ];
    }

    public function testMediaReferencesAreResolvedOnlyFromMarkdownImageNodes(): void
    {
        $renderer = new QuestionMarkdown();
        self::assertSame(['diagram', 'another-diagram'], $renderer->mediaCodes(<<<'MARKDOWN'
![画像](media:diagram) ![同じ画像](media:diagram)

![参照画像][local]
[説明](media:link) `![コード](media:code)`
<img src="media:html">
![不正](media:diagram/path)

[local]: media:another-diagram
MARKDOWN));
    }

    public function testVideoIsDisabledUnlessCandidateAndIdentifierAreAllowed(): void
    {
        $renderer = new QuestionMarkdown();
        self::assertNull($renderer->videoUrl('YOUTUBE', 'aqz-KE-bpKQ'));
        self::assertNull($renderer->videoUrl('arbitrary', 'aqz-KE-bpKQ', true));
        self::assertNull($renderer->videoUrl('YOUTUBE', 'aqz-KE-bpKQ/other', true));
        self::assertSame(
            'https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ',
            $renderer->videoUrl('YOUTUBE', 'aqz-KE-bpKQ', true),
        );
    }
}
