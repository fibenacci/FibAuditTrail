<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Subscriber;

use Fib\AuditTrail\Core\Content\AuditTrailEntry\AuditTrailEntryDefinition;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Rejects every DAL write of entries on behalf of the Admin API.
 *
 * The write protection of the definition is not enough: core clones an entity in system scope, so the
 * clone action would copy an entry and overwrite any of its fields. The recorder does not use the DAL.
 */
final class EntryWriteProtectionSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [PreWriteValidationEvent::class => 'onWrite'];
    }

    /**
     * @throws AccessDeniedHttpException
     */
    public function onWrite(PreWriteValidationEvent $event): void
    {
        if (!$event->getContext()->getSource() instanceof AdminApiSource) {
            return;
        }

        foreach ($event->getCommands() as $command) {
            if ($command->getEntityName() === AuditTrailEntryDefinition::ENTITY_NAME) {
                throw new AccessDeniedHttpException('Audit trail entries cannot be written through the Admin API.');
            }
        }
    }
}
