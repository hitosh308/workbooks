<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Release\ProductionGuest;
use RuntimeException;

final class Aut017Skill
{
    /** The deployment receipt is written only after the existing deploy and smoke checks finish. */
    public static function deployed(string $root = ROOT): ?string
    {
        $roots = defined('WORKBOOKS_STAGING_ROOT') ? [WORKBOOKS_STAGING_ROOT, WORKBOOKS_PRODUCTION_ROOT] : [];
        if (!in_array($root, $roots, true)) {
            return null;
        }
        $private = dirname($root) . '/.' . basename($root) . '-private';
        $skill = $root . '/tools/content/skills/shikakumo-preregistration';
        if (!is_file($skill . '/aut017.py') || !is_file($skill . '/references/aut017.md')) {
            return null;
        }
        try {
            return ProductionGuest::deployedCheckoutSha($root, $private);
        } catch (RuntimeException) {
            return null;
        }
    }
}
