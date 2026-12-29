<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Core\Content\AuditTrailEntry;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityProtection\EntityProtectionCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityProtection\WriteProtection;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CreatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\SearchRanking;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\LongTextField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

class AuditTrailEntryDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'fib_audit_trail_entry';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    public function getEntityClass(): string
    {
        return AuditTrailEntryEntity::class;
    }

    public function getCollectionClass(): string
    {
        return AuditTrailEntryCollection::class;
    }

    /**
     * No associations to user or integration: an entry outlives them.
     */
    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            (new StringField('action', 'action'))->addFlags(new Required()),
            new StringField('entity_name', 'entityName'),
            // Not an IdField: an assignment is identified by a composite key.
            (new StringField('entity_id', 'entityId'))
                ->addFlags(new SearchRanking(SearchRanking::HIGH_SEARCH_RANKING, false)),
            new StringField('root_entity_name', 'rootEntityName'),
            new IdField('root_entity_id', 'rootEntityId'),
            (new StringField('label', 'label'))->addFlags(new SearchRanking(SearchRanking::HIGH_SEARCH_RANKING)),
            new IdField('operation_id', 'operationId'),
            new StringField('route_name', 'routeName'),
            new IdField('user_id', 'userId'),
            (new StringField('user_name', 'userName'))
                ->addFlags(new SearchRanking(SearchRanking::MIDDLE_SEARCH_RANKING)),
            new IdField('integration_id', 'integrationId'),
            new JsonField('changes', 'changes'),
            (new LongTextField('fields', 'fields'))->addFlags(new SearchRanking(SearchRanking::LOW_SEARCH_RANKING)),
        ]);
    }

    /**
     * Entries are never updated, so there is no `updated_at`.
     */
    protected function defaultFields(): array
    {
        return [new CreatedAtField()];
    }

    /**
     * Only system scope writes: the Admin API may read entries, not create, change or delete them.
     */
    protected function defineProtections(): EntityProtectionCollection
    {
        return new EntityProtectionCollection([
            new WriteProtection(Context::SYSTEM_SCOPE),
        ]);
    }
}
