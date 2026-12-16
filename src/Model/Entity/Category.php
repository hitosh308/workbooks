<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property int|null $parent_id
 * @property int $sort_order
 * @property string|null $icon_key
 * @property string $status
 * @property \Cake\I18n\DateTime $created
 * @property \Cake\I18n\DateTime $modified
 * @property \App\Model\Entity\Category|null $parent_category
 * @property list<\App\Model\Entity\Category> $child_categories
 */
final class Category extends Entity
{
    /**
     * @var array<string, bool>
     */
    protected array $_accessible = [
        'code' => true,
        'name' => true,
        'parent_id' => true,
        'sort_order' => true,
        'status' => true,
    ];
}
