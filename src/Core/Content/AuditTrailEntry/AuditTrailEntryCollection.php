<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Core\Content\AuditTrailEntry;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;

/**
 * @extends EntityCollection<AuditTrailEntryEntity>
 */
class AuditTrailEntryCollection extends EntityCollection
{
    public function getApiAlias(): string
    {
        return 'fib_audit_trail_entry_collection';
    }

    protected function getExpectedClass(): string
    {
        return AuditTrailEntryEntity::class;
    }
}
