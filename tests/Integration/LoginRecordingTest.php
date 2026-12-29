<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Integration;

use Doctrine\DBAL\Connection;
use Shopware\Core\PlatformRequest;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Pins which token requests count as logins. A failed one must not keep what was typed into the form:
 * people type passwords into the user name field.
 */
final class LoginRecordingTest extends IntegrationTestCase
{
    public function testSuccessfulLoginIsRecorded(): void
    {
        $this->login();

        $entries = $this->entries('userId', $this->userId);

        self::assertCount(1, $entries);
        self::assertSame('login', $entries[0]->getAction());
        self::assertSame($this->userName, $entries[0]->getUserName());
        self::assertNotNull($entries[0]->getOperationId());
        self::assertNull($entries[0]->getChanges());
        self::assertNull($entries[0]->getEntityName());

        $this->setting('recordLogins', false);
        $this->login();

        self::assertSame([], $this->entries('userId', $this->userId));
    }

    public function testFailedLoginOmitsTheUserName(): void
    {
        $this->createUser();

        $failed = $this->send('POST', '/api/oauth/token', [
            'grant_type' => 'password',
            'client_id' => 'administration',
            'username' => $this->userName,
            'password' => 'wrong-password',
        ]);

        self::assertGreaterThanOrEqual(400, $failed->getStatusCode());

        /** @var list<array<string, scalar|null>> $rows */
        $rows = self::service(Connection::class)->fetchAllAssociative(
            <<<'SQL'
                SELECT * FROM `fib_audit_trail_entry` WHERE `action` = 'login_failed'
            SQL,
        );

        self::assertCount(1, $rows);
        self::assertNull($rows[0]['user_id']);
        self::assertNull($rows[0]['user_name']);
        self::assertStringNotContainsString($this->userName, implode('|', array_map(strval(...), $rows[0])));

        $token = $this->send('POST', '/api/oauth/token', [
            'grant_type' => 'password',
            'client_id' => 'administration',
            'username' => $this->userName,
            'password' => 'shopware-shopware',
        ]);
        $body = json_decode((string) $token->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        $refreshToken = $body['refresh_token'];
        $before = $this->countEntries();

        $refreshed = $this->send('POST', '/api/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => 'administration',
            'refresh_token' => $refreshToken,
        ]);

        self::assertSame(200, $refreshed->getStatusCode(), (string) $refreshed->getContent());
        self::assertSame($before, $this->countEntries());
    }

    public function testPasswordConfirmationIsMarked(): void
    {
        $this->createUser();

        foreach (['shopware-shopware' => 200, 'wrong-password' => 400] as $password => $status) {
            $response = $this->send('POST', '/api/oauth/token', [
                'grant_type' => 'password',
                'client_id' => 'administration',
                'scope' => 'user-verified',
                'username' => $this->userName,
                'password' => $password,
            ]);

            self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        }

        $succeeded = $this->entries('userId', $this->userId);

        self::assertCount(1, $succeeded);
        self::assertSame('login', $succeeded[0]->getAction());
        self::assertSame(['confirmation' => true], $succeeded[0]->getChanges());

        $failed = $this->entries('action', 'login_failed');

        self::assertCount(1, $failed);
        self::assertNull($failed[0]->getUserId());
        self::assertNull($failed[0]->getUserName());
        self::assertSame(['confirmation' => true], $failed[0]->getChanges());
        self::assertStringNotContainsString($this->userName, json_encode($failed[0], \JSON_THROW_ON_ERROR));
    }

    public function testRateLimitedAttemptRecordsNothing(): void
    {
        $before = $this->countEntries();

        // The limiter keeps its counts outside the test transaction, so its answer is handed to the subscriber.
        $this->respondToTokenRequest(429);
        self::assertSame($before, $this->countEntries());

        $this->respondToTokenRequest(401);
        self::assertSame($before + 1, $this->countEntries());
    }

    private function respondToTokenRequest(int $status): void
    {
        $request = new Request(
            request: ['grant_type' => 'password'],
            attributes: ['_route' => 'api.oauth.token', PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => ['api']],
        );

        self::service(EventDispatcherInterface::class, 'event_dispatcher')->dispatch(
            new ResponseEvent(static::getKernel(), $request, HttpKernelInterface::MAIN_REQUEST, new Response('', $status)),
            KernelEvents::RESPONSE,
        );
    }

    private function countEntries(): int
    {
        $count = self::service(Connection::class)->fetchOne(
            <<<'SQL'
                SELECT COUNT(*) FROM `fib_audit_trail_entry`
            SQL,
        );
        self::assertIsNumeric($count);

        return (int) $count;
    }
}
