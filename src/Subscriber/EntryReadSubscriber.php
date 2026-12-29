<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Subscriber;

use Fib\AuditTrail\Core\Content\AuditTrailEntry\AuditTrailEntryDefinition;
use Fib\AuditTrail\Core\Content\AuditTrailEntry\AuditTrailEntrySearcher;
use Fib\AuditTrail\Service\AuditAction;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Event\BeforeEntityAggregationEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntitySearchedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Query\ScoreQuery;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Narrows every repository read of entries to what the caller may see, and lets the search term find the
 * entries of a record.
 *
 * The events sit below the Admin API, so search, list, detail, IDs, aggregations and exports all pass
 * them, and the filter is added after the caller's criteria, which therefore cannot undo it. Searches that
 * skip the repository are covered by {@see AuditTrailEntrySearcher}.
 */
final class EntryReadSubscriber implements EventSubscriberInterface
{
    public const VIEWER_PRIVILEGE = 'fib_audit_trail.viewer';

    public function __construct(private readonly DefinitionInstanceRegistry $registry)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            EntitySearchedEvent::class => 'onRead',
            BeforeEntityAggregationEvent::class => 'onRead',
        ];
    }

    /**
     * @throws ApiException when the caller lacks the viewer privilege
     */
    public function onRead(EntitySearchedEvent|BeforeEntityAggregationEvent $event): void
    {
        if ($event->getDefinition()->getEntityName() !== AuditTrailEntryDefinition::ENTITY_NAME) {
            return;
        }

        $this->restrict($event->getCriteria(), $event->getContext());
        $this->searchRootId($event->getCriteria());
    }

    /**
     * Narrows the criteria to the entries the caller may see.
     *
     * @throws ApiException when the caller lacks the viewer privilege
     */
    public function restrict(Criteria $criteria, Context $context): void
    {
        $source = $context->getSource();

        if (!$source instanceof AdminApiSource || $source->isAdmin()) {
            return;
        }

        if (!$source->isAllowed(self::VIEWER_PRIVILEGE)) {
            throw ApiException::missingPrivileges([self::VIEWER_PRIVILEGE]);
        }

        $criteria->addFilter($this->visibleTo($source));
    }

    /**
     * Entries of routes and logins are open to every viewer, those of writes follow the root entity.
     */
    private function visibleTo(AdminApiSource $source): Filter
    {
        $requests = new EqualsAnyFilter('action', [
            AuditAction::Called->value,
            AuditAction::Login->value,
            AuditAction::LoginFailed->value,
        ]);
        $readable = [];

        foreach ($this->registry->getDefinitions() as $definition) {
            if ($source->isAllowed($definition->getEntityName() . ':read')) {
                $readable[] = $definition->getEntityName();
            }
        }

        if ($readable === []) {
            return $requests;
        }

        return new OrFilter([$requests, new EqualsAnyFilter('rootEntityName', $readable)]);
    }

    /**
     * `root_entity_id` is binary, so a search ranking flag on it would fail for any term that is not an ID.
     */
    private function searchRootId(Criteria $criteria): void
    {
        $id = mb_strtolower(trim((string) $criteria->getTerm()));

        if (Uuid::isValid($id)) {
            $criteria->addQuery(new ScoreQuery(new EqualsFilter('rootEntityId', $id), 500));
        }
    }
}
