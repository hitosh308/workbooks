<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

final class SourcesTable extends Table
{
    /**
     * @param array<string, mixed> $config Table setup.
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('sources');
        $this->setPrimaryKey('id');
        $this->setDisplayField('title');
        $this->addBehavior('Timestamp');
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator to configure.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->scalar('code')
            ->maxLength('code', 64)
            ->requirePresence('code', 'create')
            ->notEmptyString('code');

        $validator
            ->scalar('title')
            ->maxLength('title', 255)
            ->requirePresence('title', 'create')
            ->notEmptyString('title');

        $validator
            ->scalar('source_type')
            ->maxLength('source_type', 32)
            ->requirePresence('source_type', 'create')
            ->notEmptyString('source_type');

        $validator
            ->scalar('publisher')
            ->maxLength('publisher', 255)
            ->requirePresence('publisher', 'create')
            ->notEmptyString('publisher');

        $validator
            ->scalar('url')
            ->maxLength('url', 2048)
            ->add('url', 'https', [
                'rule' => static fn(mixed $url): bool => is_string($url)
                    && filter_var($url, FILTER_VALIDATE_URL) !== false
                    && strtolower((string)parse_url($url, PHP_URL_SCHEME)) === 'https',
                'message' => 'HTTPSのURLを入力してください。',
            ])
            ->requirePresence('url', 'create')
            ->notEmptyString('url');

        $validator
            ->scalar('edition')
            ->maxLength('edition', 255)
            ->allowEmptyString('edition');

        $validator
            ->date('published_at')
            ->allowEmptyDate('published_at');

        $validator
            ->dateTime('checked_at')
            ->allowEmptyDateTime('checked_at');

        $validator
            ->scalar('status')
            ->maxLength('status', 32)
            ->requirePresence('status', 'create')
            ->notEmptyString('status');

        $validator
            ->scalar('notes')
            ->allowEmptyString('notes');

        return $validator;
    }

    /**
     * @param \Cake\ORM\RulesChecker $rules Rules checker to configure.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->isUnique(['code']), ['errorField' => 'code']);

        return $rules;
    }
}
