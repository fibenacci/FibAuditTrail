<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Integration;

use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Pins what a call of a recorded route leaves behind. A regression would store request data or lose the call.
 */
final class RouteRecordingTest extends IntegrationTestCase
{
    private const PREVIEW_ROUTE = 'api.action.number-range.preview-pattern';

    private const TRANSITION_ROUTE = 'api.action.order.state_machine.order.transition_state';

    public function testRecordedRouteIsStoredWithoutBody(): void
    {
        $this->setting('recordedRoutes', [self::PREVIEW_ROUTE, self::TRANSITION_ROUTE]);
        $token = $this->login();
        $orderId = Uuid::randomHex();

        $preview = $this->send(
            'GET',
            '/api/_action/number-range/preview-pattern/product?pattern=from-the-query',
            ['note' => 'from-the-body'],
            $token,
        );
        // The order does not exist: nothing is written, and a failed call is recorded too.
        $transition = $this->send(
            'POST',
            '/api/_action/order/' . $orderId . '/state/cancel',
            ['documentIds' => ['from-the-body']],
            $token,
        );

        self::assertSame(200, $preview->getStatusCode(), (string) $preview->getContent());
        self::assertGreaterThanOrEqual(400, $transition->getStatusCode());

        $previewEntries = $this->entries('routeName', self::PREVIEW_ROUTE);
        $transitionEntries = $this->entries('routeName', self::TRANSITION_ROUTE);

        self::assertCount(1, $previewEntries);
        self::assertCount(1, $transitionEntries);
        self::assertSame('called', $previewEntries[0]->getAction());
        self::assertEquals(['type' => 'product', 'status' => 200], $previewEntries[0]->getChanges());
        self::assertEquals(
            ['orderId' => $orderId, 'transition' => 'cancel', 'status' => $transition->getStatusCode()],
            $transitionEntries[0]->getChanges(),
        );
        self::assertSame($this->userId, $previewEntries[0]->getUserId());
        self::assertSame($this->userName, $previewEntries[0]->getUserName());
        self::assertNotNull($previewEntries[0]->getOperationId());
        self::assertNotSame($previewEntries[0]->getOperationId(), $transitionEntries[0]->getOperationId());
        self::assertNull($previewEntries[0]->getEntityName());
        self::assertNull($previewEntries[0]->getEntityId());
        self::assertNull($previewEntries[0]->getRootEntityName());
        self::assertNull($previewEntries[0]->getRootEntityId());
        self::assertNull($previewEntries[0]->getLabel());
    }

    public function testCallRejectedBeforeAuthenticationRecordsNothing(): void
    {
        $this->setting('recordedRoutes', [self::PREVIEW_ROUTE]);
        $path = '/api/_action/number-range/preview-pattern/product';

        $anonymous = $this->send('GET', $path, []);
        $forged = $this->send('GET', $path, [], 'not-a-token');

        self::assertSame(401, $anonymous->getStatusCode());
        self::assertSame(401, $forged->getStatusCode());
        self::assertSame([], $this->entries('action', 'called'));
    }

    public function testOtherRouteRecordsNothing(): void
    {
        $this->setting('recordedRoutes', [self::TRANSITION_ROUTE]);
        $token = $this->login();

        $preview = $this->send('GET', '/api/_action/number-range/preview-pattern/product', [], $token);

        self::assertSame(200, $preview->getStatusCode(), (string) $preview->getContent());
        self::assertSame([], $this->entries('action', 'called'));
    }
}
