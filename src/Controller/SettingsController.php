<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Controller;

use Fib\AuditTrail\Service\Settings\SettingsEditor;
use Fib\AuditTrail\Service\Settings\SettingsOptions;
use Fib\AuditTrail\Subscriber\EntryReadSubscriber;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => ['api']])]
final class SettingsController
{
    private const EDITOR_PRIVILEGE = 'fib_audit_trail.editor';

    public function __construct(
        private readonly SettingsEditor $editor,
        private readonly SettingsOptions $options,
    ) {
    }

    #[Route(
        path: '/api/_action/fib-audit-trail/settings',
        name: 'api.action.fib_audit_trail.settings',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => [EntryReadSubscriber::VIEWER_PRIVILEGE]],
        methods: ['GET'],
    )]
    public function read(): JsonResponse
    {
        return new JsonResponse($this->editor->read());
    }

    /**
     * @throws ConstraintViolationException
     */
    #[Route(
        path: '/api/_action/fib-audit-trail/settings',
        name: 'api.action.fib_audit_trail.settings.save',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => [self::EDITOR_PRIVILEGE]],
        methods: ['POST'],
    )]
    public function save(Request $request): JsonResponse
    {
        $this->editor->save($request->request->all());

        return new JsonResponse($this->editor->read());
    }

    #[Route(
        path: '/api/_action/fib-audit-trail/options',
        name: 'api.action.fib_audit_trail.options',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => [self::EDITOR_PRIVILEGE]],
        methods: ['GET'],
    )]
    public function options(): JsonResponse
    {
        return new JsonResponse([
            'entities' => $this->options->entities(),
            'routes' => $this->options->routes(),
        ]);
    }
}
