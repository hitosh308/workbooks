<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

/**
 * @property int $id
 * @property string $code
 * @property string $title
 * @property string $source_type
 * @property string $publisher
 * @property string $url
 * @property string|null $public_url
 * @property string|null $link_conditions
 * @property string|null $link_basis
 * @property string|null $edition
 * @property \Cake\I18n\Date|null $published_at
 * @property \Cake\I18n\DateTime|null $checked_at
 * @property string $status
 * @property string|null $notes
 * @property \Cake\I18n\DateTime $created
 * @property \Cake\I18n\DateTime $modified
 */
final class Source extends Entity
{
    /**
     * @var array<string, bool>
     */
    protected array $_accessible = [
        'code' => true,
        'title' => true,
        'source_type' => true,
        'publisher' => true,
        'url' => true,
        'edition' => true,
        'published_at' => true,
        'checked_at' => true,
        'status' => true,
        'notes' => true,
    ];

    /**
     * @var list<string>
     */
    protected array $_hidden = ['url', 'link_conditions', 'link_basis', 'notes'];
}
