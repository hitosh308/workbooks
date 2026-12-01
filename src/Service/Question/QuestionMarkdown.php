<?php
declare(strict_types=1);

namespace App\Service\Question;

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
     * @param array<string,array{url:string, alt:string}> $images Registered images for this field only.
     */
    public function __construct(private readonly array $images = [])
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
                $image = $this->registeredImage($node->getUrl());
                if ($image === null) {
                    $violations['image'] = 'image';
                    $node->replaceWith(new Text('画像を表示できません。'));
                    continue;
                }
                $node->setUrl($image['url']);
                $node->replaceChildren([new Text($image['alt'])]);
                $node->data->set('attributes/class', 'question-image');
            } elseif ($node instanceof Link && !$this->isAllowedLink($node->getUrl())) {
                $violations['link'] = 'link';
                foreach ($node->children() as $child) {
                    $node->insertBefore($child);
                }
                $node->detach();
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
     * @param string $reference Markdown image destination.
     * @return array{url:string, alt:string}|null
     */
    private function registeredImage(string $reference): ?array
    {
        if (!preg_match('/\Amedia:([A-Za-z0-9][A-Za-z0-9_-]{0,63})\z/', $reference, $matches)) {
            return null;
        }
        $image = $this->images[$matches[1]] ?? null;
        if (
            $image === null || trim($image['alt']) === ''
            || !preg_match('~\A/img/questions/[a-zA-Z0-9_-]+\.(?:png|jpe?g|webp)\z~', $image['url'])
        ) {
            return null;
        }

        return $image;
    }

    /**
     * @param string $url Decoded URL from the Markdown parser.
     * @return bool
     */
    private function isAllowedLink(string $url): bool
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
