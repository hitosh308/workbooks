<?php
declare(strict_types=1);

namespace App\Service;

final class CategoryIcons
{
    public const DEFAULT = 'default';

    public const OPTIONS = [
        self::DEFAULT => ['標準', 'M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z'],
        'it' => ['IT', 'M3 4h18v12H3z M8 21h8 M12 16v5 M8 8l-2 2 2 2m8-4 2 2-2 2'],
        'ai' => ['AI', 'M5 7h14v13H5z M12 3v4 M3 11v5m18-5v5 M9 12h.01m6 0h.01 M9 16h6'],
        'finance' => ['金融', 'M4 20h16 M6 17v-4m6 4V9m6 8V5 M4 9l5-4 4 1 5-4'],
        'law' => ['法律', 'M12 3v18 M8 21h8 M4 7h16 M6 7l-3 6a3 3 0 0 0 6 0L6 7m12 0-3 6a3 3 0 0 0 6 0l-3-6'],
        'construction' => ['建築', 'M3 10l9-7 9 7 M5 9v12h14V9 M10 21v-7h4v7'],
        'medical' => ['医療', 'M9 3h6v6h6v6h-6v6H9v-6H3V9h6z'],
        'languages' => ['語学', 'M3 3h18v14H9l-6 4z M6 13l3-6 3 6m-5-2h4 M15 8h3m-3 4h3'],
        'manufacturing' => ['製造', 'M3 21V9l6 4V9l6 4V9l6 4v8z M7 17h1m3 0h1m3 0h1 M17 10V3h3v9'],
        'agriculture' => ['農業', 'M12 21V11m0 5C5 16 3 12 3 8c6 0 9 3 9 8m0-4c0-5 3-8 9-8 0 5-3 8-9 8 M7 21h10'],
        'education' => ['教育', 'M12 6C9 3 5 3 3 4v15c4-1 6 0 9 2 3-2 5-3 9-2V4c-2-1-6-1-9 2zm0 0v15'],
        'environment' => ['環境', 'M20 4C10 4 5 8 5 14a6 6 0 0 0 6 6c6 0 10-5 9-16z M4 21l10-10'],
        'transport' => [
            '運輸',
            'M3 6h12v12H3z M15 10h4l3 4v4h-7 M7 16a2 2 0 1 0 0 4 2 2 0 0 0 0-4m11 0a2 2 0 1 0 0 4 2 2 0 0 0 0-4',
        ],
        'other' => ['その他', 'M4 6h16v14H4z M8 6V4h8v2 M8 13h.01m4 0h.01m4 0h.01'],
    ];
}
