<?php
declare(strict_types=1);

use App\Service\Content\Aut017Figure;
use App\Service\Content\ImportPackage;
use App\Service\Content\QuestionContent;
use App\Service\Question\QuestionMarkdown;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$input = stream_get_contents(STDIN, ImportPackage::MAX_JSON + 1);
if ($input === false || strlen($input) > ImportPackage::MAX_JSON) {
    exit(2);
}
if (($argv[1] ?? '') === 'content') {
    ImportPackage::readJson($input);
    exit(0);
}
$question = json_decode($input, true, 64, JSON_THROW_ON_ERROR);
if (($argv[1] ?? '') === 'figure') {
    echo Aut017Figure::render($question);
    exit(0);
}
if (($argv[1] ?? '') === 'shared-material') {
    $assets = array_map(static fn(array $figure): array => $figure['asset']
        + ['content_hash' => hex2bin($figure['bytes']['sha256'])], $question['figures']);
    echo QuestionContent::materialDigest($question['body'], $assets);
    exit(0);
}
$markdown = new QuestionMarkdown();
$fields = [
    $question['body'],
    $question['explanation'],
    ...array_column($question['choices'], 'body'),
    ...array_column($question['choices'], 'explanation'),
];
foreach ($fields as $field) {
    if ($markdown->render($field)['violations']) {
        exit(3);
    }
}
