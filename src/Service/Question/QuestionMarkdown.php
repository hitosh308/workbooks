<?php
declare(strict_types=1);

namespace App\Service\Question;

use App\View\ExternalLink;
use Cake\Routing\Asset;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;

final class QuestionMarkdown
{
    private MarkdownParser $parser;
    private HtmlRenderer $renderer;

    /**
     * @param array<string,array{url:string, alt:string}> $images Registered images for this scope.
     * @param list<string> $videos References rendered by the separately authorized play buttons.
     */
    public function __construct(private readonly array $images = [], private readonly array $videos = [])
    {
        $environment = new Environment([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 24,
            'max_delimiters_per_line' => 300,
            'table' => ['max_autocompleted_cells' => 500],
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new TableExtension());
        $this->parser = new MarkdownParser($environment);
        $this->renderer = new HtmlRenderer($environment);
    }

    /**
     * Render legacy content safely and expose violations for future import validation.
     *
     * @param string $markdown Untrusted Markdown.
     * @return array{html:string, violations:list<string>}
     */
    public function render(string $markdown): array
    {
        $document = $this->parser->parse($markdown);
        $violations = [];
        foreach (iterator_to_array($document->iterator(), false) as $node) {
            if ($node instanceof HtmlBlock || $node instanceof HtmlInline) {
                $violations['html'] = 'html';
            } elseif ($node instanceof Image) {
                if (in_array(self::referenceCode($node->getUrl()), $this->videos, true)) {
                    $node->replaceWith(new Text(''));
                    continue;
                }
                $image = $this->registeredImage($node->getUrl());
                if ($image === null) {
                    $violations['image'] = 'image';
                    $node->replaceWith(new Text('画像を表示できません。'));
                    continue;
                }
                $url = $image['url'];
                $node->setUrl(str_starts_with($url, '/img/questions/') ? Asset::imageUrl($url) : $url);
                $node->replaceChildren([new Text($image['alt'])]);
                $node->data->set('attributes/class', 'question-image');
            } elseif ($node instanceof Link && !self::isAllowedLink($node->getUrl())) {
                $violations['link'] = 'link';
                foreach ($node->children() as $child) {
                    $node->insertBefore($child);
                }
                $node->detach();
            } elseif ($node instanceof Link) {
                foreach (ExternalLink::attributes($node->getUrl()) as $name => $value) {
                    $node->data->set('attributes/' . $name, $value);
                }
            } elseif ($node instanceof Code && str_starts_with($node->getLiteral(), 'math: ')) {
                $node->setLiteral(substr($node->getLiteral(), 6));
                $node->data->set('attributes/data-math', 'inline');
            }
        }

        return [
            'html' => (string)$this->renderer->renderDocument($document),
            'violations' => array_values($violations),
        ];
    }

    /**
     * Find media references in real Markdown image nodes, excluding code and raw HTML.
     *
     * @param string $markdown Untrusted Markdown.
     * @return list<string>
     */
    public function mediaCodes(string $markdown): array
    {
        $codes = [];
        foreach ($this->parser->parse($markdown)->iterator() as $node) {
            if (!$node instanceof Image) {
                continue;
            }
            $code = self::referenceCode($node->getUrl());
            if ($code !== null) {
                $codes[$code] = $code;
            }
        }

        return array_values($codes);
    }

    /** @param string $url Markdown image destination. */
    private static function referenceCode(string $url): ?string
    {
        return preg_match('/\Amedia:([A-Za-z0-9][A-Za-z0-9_-]{0,63})\z/', $url, $match) ? $match[1] : null;
    }

    /**
     * @param string $reference Markdown image destination.
     * @return array{url:string, alt:string}|null
     */
    private function registeredImage(string $reference): ?array
    {
        $code = self::referenceCode($reference);
        if ($code === null) {
            return null;
        }
        $image = $this->images[$code] ?? null;
        if (
            $image === null || trim($image['alt']) === ''
            || !preg_match(
                '~\A(?:/img/questions/[a-zA-Z0-9_-]+\.(?:png|jpe?g|webp)'
                . '|/admin/questions/media/[1-9][0-9]*/[A-Za-z0-9_-]{1,64}'
                . '|/questions/(?:[-A-Za-z0-9_.\x7e]|%[0-9A-F]{2}){1,256}/media/[A-Za-z0-9_-]{1,64}'
                . '|/mypage/history/[a-f0-9-]{36}/media/[1-9][0-9]*/[A-Za-z0-9_-]{1,64}'
                . '|/practice/[a-f0-9-]{36}/media/[1-9][0-9]?/[A-Za-z0-9_-]{1,64})\z~',
                $image['url'],
            )
        ) {
            return null;
        }

        return $image;
    }

    /**
     * @param string $url Decoded URL from the Markdown parser.
     * @return bool
     */
    public static function isAllowedLink(string $url): bool
    {
        return str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false
            && !str_contains($url, '\\') && !preg_match('/[\x00-\x20\x7f]/', rawurldecode($url))
            && parse_url($url, PHP_URL_USER) === null;
    }

    /**
     * Resolve an explanation video from registered metadata. The candidate requires explicit opt-in.
     *
     * @param string $provider Configured provider.
     * @param string $id Registered external identifier.
     * @param bool $enabled Explicit permission to use the candidate provider.
     * @return string|null
     */
    public function videoUrl(string $provider, string $id, bool $enabled = false): ?string
    {
        if (!$enabled || $provider !== 'YOUTUBE' || !preg_match('/\A[A-Za-z0-9_-]{11}\z/', $id)) {
            return null;
        }

        return 'https://www.youtube-nocookie.com/embed/' . $id;
    }
}
