<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Unit\Subscriber;

use Doctrine\DBAL\Connection;
use Fib\AuditTrail\Service\AuditTrailSettings;
use Fib\AuditTrail\Service\ChangeListBuilder;
use Fib\AuditTrail\Service\LabelResolver;
use Fib\AuditTrail\Service\Recording\ActorResolver;
use Fib\AuditTrail\Service\Recording\EntityTree;
use Fib\AuditTrail\Service\Recording\EntryRecorder;
use Fib\AuditTrail\Service\Recording\RootResolver;
use Fib\AuditTrail\Subscriber\RequestSubscriber;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Throwable;

/**
 * Pins the cases no core route can produce: credential and long path parameters, a failing insert and an
 * integration that is not selected.
 */
final class RequestSubscriberTest extends TestCase
{
    private const ROUTE = 'api.action.example';

    public function testPathParametersAreMaskedCutAndFreeOfRouteDefaults(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('insert')->with(
            'fib_audit_trail_entry',
            self::callback(static function (array $row): bool {
                self::assertIsString($row['changes']);
                self::assertSame(
                    ['apiToken' => '***', 'name' => str_repeat('a', 255), 'truncated' => true, 'status' => 500],
                    json_decode($row['changes'], true),
                );

                return true;
            }),
        );

        $this->dispatch($connection, $this->createMock(LoggerInterface::class), new AdminApiSource(Uuid::randomHex()), [
            '_acl' => ['system:clear:cache'],
            'auth_required' => true,
            'apiToken' => 'abc',
            'name' => str_repeat('a', 300),
        ]);
    }

    public function testFailingInsertIsLoggedAndLeavesTheResponse(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('insert')->willThrowException(new RuntimeException('table is gone'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            self::stringContains(self::ROUTE),
            self::callback(static fn (array $context): bool => $context['route'] === self::ROUTE
                && $context['exception'] instanceof Throwable
                && $context['exception']->getMessage() === 'table is gone'),
        );

        $response = $this->dispatch($connection, $logger, new AdminApiSource(Uuid::randomHex()), []);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('unchanged', $response->getContent());
    }

    public function testUnselectedIntegrationRecordsNothing(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('insert');

        $source = new AdminApiSource(null, Uuid::randomHex());

        $this->dispatch($connection, $this->createMock(LoggerInterface::class), $source, []);
    }

    /**
     * @param array<string, mixed> $routeParameters
     */
    private function dispatch(
        Connection $connection,
        LoggerInterface $logger,
        AdminApiSource $source,
        array $routeParameters,
    ): Response {
        $systemConfig = $this->createMock(SystemConfigService::class);
        $systemConfig->method('get')->willReturnCallback(
            static fn (string $key): array => str_ends_with($key, 'recordedRoutes') ? [self::ROUTE] : [],
        );

        $request = new Request(attributes: [
            '_route' => self::ROUTE,
            '_route_params' => $routeParameters,
            PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => ['api'],
            PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT => Context::createDefaultContext($source),
        ]);
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $settings = new AuditTrailSettings($systemConfig);
        $registry = $this->createMock(DefinitionInstanceRegistry::class);
        $recorder = new EntryRecorder(
            $connection,
            $registry,
            new EntityTree($registry),
            $settings,
            new ChangeListBuilder($settings),
            new LabelResolver($registry, $settings),
            new RootResolver($connection),
            $this->createMock(EntityRepository::class),
            $logger,
        );
        $response = new Response('unchanged', 500);

        (new RequestSubscriber(new ActorResolver($requestStack, $settings), $settings, $recorder))->onResponse(
            new ResponseEvent(
                $this->createMock(HttpKernelInterface::class),
                $request,
                HttpKernelInterface::MAIN_REQUEST,
                $response,
            ),
        );

        return $response;
    }
}
