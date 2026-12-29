<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Integration;

use Composer\Autoload\ClassLoader;
use Fib\AuditTrail\Core\Content\AuditTrailEntry\AuditTrailEntryCollection;
use Fib\AuditTrail\Core\Content\AuditTrailEntry\AuditTrailEntryEntity;
use Fib\AuditTrail\Service\DefaultSettings;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\TestBootstrapper;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

/**
 * Boots the surrounding Shopware project on first use, so the unit suite stays free of kernel and database.
 * Runs in a test database with this plugin installed, each test in a transaction that is rolled back.
 */
abstract class IntegrationTestCase extends TestCase
{
    use IntegrationTestBehaviour;
    use TypedServices;

    protected string $userId;

    protected string $userName;

    private static bool $booted = false;

    public static function setUpBeforeClass(): void
    {
        if (self::$booted) {
            return;
        }

        /** @var ClassLoader $loader */
        $loader = require __DIR__ . '/../../../../../vendor/autoload.php';

        (new TestBootstrapper())
            ->setProjectDir(dirname(__DIR__, 5))
            ->setClassLoader($loader)
            ->setPlatformEmbedded(false)
            ->setForceInstallPlugins(true)
            ->addActivePlugins('FibAuditTrail')
            ->bootstrap();

        self::$booted = true;
    }

    /**
     * An administrator, so that permissions play no part in what is written.
     */
    protected function userContext(): Context
    {
        $source = new AdminApiSource($this->userId);
        $source->setIsAdmin(true);

        return Context::createDefaultContext($source);
    }

    /**
     * @param list<string>|null $privileges null for an administrator, otherwise those of the user's only role
     */
    protected function createUser(?array $privileges = null): void
    {
        $this->userId = Uuid::randomHex();
        $this->userName = 'audit-' . $this->userId;

        $this->repository('user')->create([[
            'id' => $this->userId,
            'username' => $this->userName,
            'firstName' => 'Audit',
            'lastName' => 'Tester',
            'email' => $this->userId . '@example.com',
            'password' => 'shopware-shopware',
            'admin' => $privileges === null,
            'aclRoles' => $privileges === null ? [] : [['name' => $this->userName, 'privileges' => $privileges]],
            'localeId' => $this->repository('locale')->searchIds(
                (new Criteria())->addFilter(new EqualsFilter('code', 'en-GB')),
                Context::createDefaultContext(),
            )->firstId(),
        ]], Context::createDefaultContext());
    }

    /**
     * Stands for the arrival of an Admin API request; repository writes are made on its behalf.
     */
    protected function startAdminRequest(string $route = 'api.action.sync'): void
    {
        $stack = self::service(RequestStack::class);

        while ($stack->pop() !== null) {
        }

        $stack->push(new Request(attributes: [
            '_route' => $route,
            PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => ['api'],
        ]));
    }

    /**
     * Signs a new user in and returns the access token.
     *
     * @param list<string>|null $privileges null for an administrator
     */
    protected function login(?array $privileges = null): string
    {
        $this->createUser($privileges);

        $token = $this->send('POST', '/api/oauth/token', [
            'grant_type' => 'password',
            'client_id' => 'administration',
            'username' => $this->userName,
            'password' => 'shopware-shopware',
        ]);

        self::assertSame(200, $token->getStatusCode(), (string) $token->getContent());

        $body = json_decode((string) $token->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsString($body['access_token']);

        return $body['access_token'];
    }

    /**
     * A real Admin API request through the kernel, which needs no test browser package.
     *
     * @param array<mixed> $body
     */
    protected function send(string $method, string $path, array $body, ?string $token = null): Response
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }

        $stack = self::service(RequestStack::class);

        while ($stack->pop() !== null) {
        }

        return static::getKernel()->handle(Request::create(
            'http://localhost' . $path,
            $method,
            server: $server,
            content: json_encode($body, \JSON_THROW_ON_ERROR),
        ));
    }

    /**
     * @param array<mixed>|bool|float|int|string|null $value
     */
    protected function setting(string $name, array|bool|float|int|string|null $value): void
    {
        self::service(SystemConfigService::class)->set(DefaultSettings::PREFIX . $name, $value);
    }

    /**
     * @return list<AuditTrailEntryEntity> oldest first
     */
    protected function entries(string $field, string $value): array
    {
        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter($field, $value))
            ->addSorting(new FieldSorting('createdAt'), new FieldSorting('entityName'));

        /** @var AuditTrailEntryCollection $entries */
        $entries = $this->repository('fib_audit_trail_entry')
            ->search($criteria, Context::createDefaultContext())
            ->getEntities();

        return array_values($entries->getElements());
    }

    /**
     * @return list<AuditTrailEntryEntity>
     */
    protected function entriesOfUser(): array
    {
        return $this->entries('userId', $this->userId);
    }

    /**
     * @return array<string, array<string, mixed>> the changes of an entry by field name
     */
    protected function changes(AuditTrailEntryEntity $entry): array
    {
        /** @var array<string, array<string, mixed>> $changes */
        $changes = array_column($entry->getChanges() ?? [], null, 'field');

        return $changes;
    }

    /**
     * @return EntityRepository<EntityCollection<Entity>>
     */
    protected function repository(string $entityName): EntityRepository
    {
        return self::service(EntityRepository::class, $entityName . '.repository');
    }
}
