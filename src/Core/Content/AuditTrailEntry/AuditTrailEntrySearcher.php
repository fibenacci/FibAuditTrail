<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Core\Content\AuditTrailEntry;

use Fib\AuditTrail\Subscriber\EntryReadSubscriber;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearcherInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;

/**
 * Applies the visibility of entries below the repository. Core searches the criteria of a sync delete
 * directly, so no read event covers it.
 */
final class AuditTrailEntrySearcher implements EntitySearcherInterface
{
    public function __construct(
        private readonly EntitySearcherInterface $decorated,
        private readonly EntryReadSubscriber $visibility,
    ) {
    }

    /**
     * @throws ApiException when the caller lacks the viewer privilege
     */
    public function search(EntityDefinition $definition, Criteria $criteria, Context $context): IdSearchResult
    {
        if ($definition->getEntityName() === AuditTrailEntryDefinition::ENTITY_NAME) {
            $this->visibility->restrict($criteria, $context);
        }

        return $this->decorated->search($definition, $criteria, $context);
    }
}
