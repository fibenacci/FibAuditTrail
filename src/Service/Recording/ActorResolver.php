<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Service\Recording;

use Fib\AuditTrail\Service\AuditTrailSettings;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Decides whether a write is admin activity. A context alone does not tell: workers process messages
 * with the context of the user who queued them, so there has to be an Admin API request too.
 */
final class ActorResolver
{
    private const OPERATION_ATTRIBUTE = '_fib_audit_trail_operation';

    /**
     * The administration's own worker runs message handlers inside an Admin API request.
     */
    private const WORKER_ROUTE = 'api.action.message-queue.consume';

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly AuditTrailSettings $settings,
    ) {
    }

    public function resolve(Context $context): ?Actor
    {
        $source = $context->getSource();

        if (!$source instanceof AdminApiSource || $this->adminRequest() === null) {
            return null;
        }

        $integrationId = $source->getIntegrationId();

        // An integration stays one, also when it acts in the name of a user.
        if ($integrationId !== null) {
            $selected = in_array($integrationId, $this->settings->getIntegrationIds(), true);

            return new Actor($source->getUserId(), $integrationId, $selected);
        }

        if ($source->getUserId() === null) {
            return null;
        }

        return new Actor($source->getUserId(), null, true);
    }

    /**
     * The context of the running request, for writes that are announced without one.
     */
    public function requestContext(): ?Context
    {
        $context = $this->adminRequest()?->attributes->get(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT);

        return $context instanceof Context ? $context : null;
    }

    public function operation(): Operation
    {
        $request = $this->adminRequest();
        $operation = $request?->attributes->get(self::OPERATION_ATTRIBUTE);

        if (!$operation instanceof Operation) {
            $operation = new Operation(Uuid::randomBytes());
            $request?->attributes->set(self::OPERATION_ATTRIBUTE, $operation);
        }

        return $operation;
    }

    private function adminRequest(): ?Request
    {
        $request = $this->requestStack->getMainRequest();

        if ($request === null || $request->attributes->get('_route') === self::WORKER_ROUTE) {
            return null;
        }

        $scopes = (array) $request->attributes->get(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, []);

        return in_array('api', $scopes, true) ? $request : null;
    }
}
