<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\Datasource\EntityInterface;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

final class CategoriesTable extends Table
{
    /**
     * @param array<string, mixed> $config Table setup.
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('categories');
        $this->setPrimaryKey('id');
        $this->setDisplayField('name');
        $this->addBehavior('Timestamp');

        $this->belongsTo('ParentCategories', [
            'className' => self::class,
            'foreignKey' => 'parent_id',
            'joinType' => 'LEFT',
        ]);
        $this->hasMany('ChildCategories', [
            'className' => self::class,
            'foreignKey' => 'parent_id',
        ]);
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
            ->scalar('name')
            ->maxLength('name', 255)
            ->requirePresence('name', 'create')
            ->notEmptyString('name');

        $validator
            ->integer('parent_id')
            ->greaterThanOrEqual('parent_id', 1)
            ->allowEmptyString('parent_id');

        $validator
            ->integer('sort_order')
            ->greaterThanOrEqual('sort_order', 0);

        $validator
            ->scalar('status')
            ->maxLength('status', 32)
            ->requirePresence('status', 'create')
            ->notEmptyString('status');

        return $validator;
    }

    /**
     * @param \Cake\ORM\RulesChecker $rules Rules checker to configure.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->isUnique(['code']), ['errorField' => 'code']);
        $rules->add($rules->existsIn(['parent_id'], 'ParentCategories'), ['errorField' => 'parent_id']);
        $rules->add(
            static fn(EntityInterface $entity): bool => $entity->get('parent_id') === null
                || (string)$entity->get('parent_id') !== (string)$entity->get('id'),
            'notOwnParent',
            ['errorField' => 'parent_id', 'message' => '自分自身を親カテゴリには設定できません。'],
        );

        return $rules;
    }
}
