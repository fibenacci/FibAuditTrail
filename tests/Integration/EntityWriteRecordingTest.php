<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Integration;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Fib\AuditTrail\Core\Content\AuditTrailEntry\AuditTrailEntryEntity;
use Fib\AuditTrail\Service\AuditTrailSettings;
use Fib\AuditTrail\Service\ChangeListBuilder;
use Fib\AuditTrail\Service\DefaultSettings;
use Fib\AuditTrail\Service\LabelResolver;
use Fib\AuditTrail\Service\Recording\ActorResolver;
use Fib\AuditTrail\Service\Recording\EntityTree;
use Fib\AuditTrail\Service\Recording\EntryRecorder;
use Fib\AuditTrail\Service\Recording\RootResolver;
use Fib\AuditTrail\Service\Recording\RowCollector;
use Fib\AuditTrail\Subscriber\EntityWriteSubscriber;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Integration\Builder\Customer\CustomerBuilder;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Throwable;

/**
 * Pins which writes leave an entry and what it says. A regression here either loses the trail or floods it.
 */
final class EntityWriteRecordingTest extends IntegrationTestCase
{
    public function testCreateUpdateAndDeleteByAUserAreRecorded(): void
    {
        $this->createUser();
        $this->startAdminRequest();
        $id = Uuid::randomHex();
        // A column that is not translated in any supported Shopware version.
        $rules = $this->repository('rule');

        $rules->create([['id' => $id, 'name' => 'Acme', 'priority' => 1]], $this->userContext());
        $rules->update([['id' => $id, 'description' => 'https://example.com']], $this->userContext());
        $rules->delete([['id' => $id]], $this->userContext());

        $entries = $this->entriesByAction('rule', $id);

        self::assertSame(['created', 'deleted', 'updated'], array_keys($entries));
        self::assertSame($this->userId, $entries['created']->getUserId());
        self::assertSame($this->userName, $entries['created']->getUserName());
        self::assertNull($entries['created']->getIntegrationId());
        self::assertNotNull($entries['created']->getCreatedAt());
        self::assertSame('https://example.com', $this->changes($entries['updated'])['description']['new']);
        self::assertNull($this->changes($entries['updated'])['description']['old']);
        self::assertSame('https://example.com', $this->changes($entries['deleted'])['description']['old']);
        // Empty columns of the removed row are left out.
        self::assertArrayNotHasKey('custom_fields', $this->changes($entries['deleted']));
        self::assertStringContainsString('description', (string) $entries['updated']->getFields());
    }

    public function testDependantsOfARecordedEntityAreRecorded(): void
    {
        $ids = new IdsCollection();
        $productId = $this->createProduct($ids);
        $this->repository('category')->create([['id' => $ids->get('category'), 'name' => 'Audit']], $this->system());
        $this->createUser();
        $this->startAdminRequest();

        $this->repository('product')->update([[
            'id' => $productId,
            'name' => 'Renamed',
            'categories' => [['id' => $ids->get('category')]],
        ]], $this->userContext());

        $byEntity = [];

        foreach ($this->entriesOfUser() as $entry) {
            $byEntity[(string) $entry->getEntityName()] = $entry;
            self::assertSame('product', $entry->getRootEntityName());
            self::assertSame($productId, $entry->getRootEntityId());
        }

        self::assertArrayHasKey('product_translation', $byEntity);
        self::assertArrayHasKey('product_category', $byEntity);
        self::assertSame('Renamed', $this->changes($byEntity['product_translation'])['name']['new']);
        self::assertSame(
            $ids->get('category'),
            $this->changes($byEntity['product_category'])['category_id']['new'],
        );
        self::assertSame(
            $productId . '-' . $ids->get('category'),
            $byEntity['product_category']->getEntityId(),
        );
    }

    public function testEntityNotOnTheListRecordsNothing(): void
    {
        $this->createUser();
        $this->startAdminRequest();

        $this->repository('tag')->create([['name' => 'audit']], $this->userContext());

        self::assertSame([], $this->entriesOfUser());
    }

    public function testAdministrationStateIsNeverRecorded(): void
    {
        $this->setting('recordedEntities', ['user', 'user_config', 'notification']);
        $this->createUser();
        $this->startAdminRequest();

        $this->repository('user_config')->create(
            [['userId' => $this->userId, 'key' => 'grid.columns', 'value' => ['name']]],
            $this->userContext(),
        );
        // Notifications are written in system scope on behalf of the user.
        $this->userContext()->scope(Context::SYSTEM_SCOPE, fn (Context $context) => $this->repository('notification')
            ->create([['status' => 'success', 'message' => 'done', 'requiredPrivileges' => []]], $context));

        self::assertSame([], $this->entriesOfUser());
    }

    public function testIntegrationIsRecordedOnlyWhenSelected(): void
    {
        $integrationId = Uuid::randomHex();
        $source = new AdminApiSource(null, $integrationId);
        $source->setIsAdmin(true);
        $context = Context::createDefaultContext($source);
        $this->startAdminRequest();
        $id = Uuid::randomHex();

        $this->repository('rule')->create([['id' => $id, 'name' => 'Acme', 'priority' => 1]], $context);

        self::assertSame([], $this->entries('entityId', $id));

        $this->setting('integrationIds', [$integrationId]);
        $this->startAdminRequest();
        $this->repository('rule')->update([['id' => $id, 'description' => 'a']], $context);

        $entries = $this->entries('entityId', $id);

        self::assertCount(1, $entries);
        self::assertSame($integrationId, $entries[0]->getIntegrationId());
        self::assertNull($entries[0]->getUserId());
    }

    public function testSystemAndSalesChannelWritesAreNotRecorded(): void
    {
        $id = Uuid::randomHex();
        $manufacturers = $this->repository('product_manufacturer');

        // No request: a command, a task, or a worker.
        $manufacturers->create([['id' => $id, 'name' => 'Acme']], $this->system());

        // A worker processing what an administration user queued.
        $this->createUser();
        $manufacturers->update([['id' => $id, 'link' => 'a']], $this->userContext());

        // The administration's own worker does the same inside an Admin API request.
        $this->startAdminRequest('api.action.message-queue.consume');
        $manufacturers->update([['id' => $id, 'link' => 'b']], $this->userContext());

        $this->startAdminRequest();
        $manufacturers->update([['id' => $id, 'link' => 'c']], $this->system());
        $manufacturers->update([['id' => $id, 'link' => 'd']], Context::createDefaultContext(
            new SalesChannelApiSource(TestDefaults::SALES_CHANNEL),
        ));

        self::assertSame([], $this->entries('entityId', $id));
    }

    public function testChildEntityCarriesItsRoot(): void
    {
        $ids = new IdsCollection();
        $this->repository('cms_page')->create([[
            'id' => $ids->get('page'),
            'type' => 'page',
            'name' => 'Landing',
            'sections' => [[
                'id' => $ids->get('section'),
                'type' => 'default',
                'position' => 0,
                'blocks' => [[
                    'id' => $ids->get('block'),
                    'type' => 'text',
                    'position' => 0,
                    'slots' => [['id' => $ids->get('slot'), 'type' => 'text', 'slot' => 'content']],
                ]],
            ]],
        ]], $this->unindexed($this->system()));
        $this->createUser();
        $this->startAdminRequest();

        // Three parents away from the page, none of them part of the write.
        $this->repository('cms_slot')->update([[
            'id' => $ids->get('slot'),
            'config' => ['content' => ['source' => 'static', 'value' => 'Hello']],
        ]], $this->unindexed($this->userContext()));

        $entries = $this->entriesOfUser();

        self::assertNotSame([], $entries);

        foreach ($entries as $entry) {
            self::assertSame('cms_page', $entry->getRootEntityName());
            self::assertSame($ids->get('page'), $entry->getRootEntityId());
            self::assertSame('Landing', $entry->getLabel());
        }

        $this->startAdminRequest();
        $manufacturerId = Uuid::randomHex();
        $this->repository('product_manufacturer')
            ->create([['id' => $manufacturerId, 'name' => 'Acme']], $this->userContext());
        $root = $this->entriesByAction('product_manufacturer', $manufacturerId)['created'];

        self::assertSame('product_manufacturer', $root->getRootEntityName());
        self::assertSame($manufacturerId, $root->getRootEntityId());
    }

    public function testRejectedWriteRecordsNothing(): void
    {
        $ids = new IdsCollection();
        $this->createProduct($ids);
        /** @var array<string, mixed> $second */
        $second = (new ProductBuilder($ids, 'p2'))->price(10)->build();
        $this->repository('product')->create([$second], $this->system());
        $this->createUser();
        $this->startAdminRequest();
        $rejected = false;

        try {
            // The number is taken: the database refuses the update after its change set was requested.
            $this->repository('product')->update(
                [['id' => $ids->get('p2'), 'productNumber' => 'p1', 'stock' => 99]],
                $this->userContext(),
            );
        } catch (DbalException|ShopwareHttpException) {
            $rejected = true;
        }

        self::assertTrue($rejected);
        self::assertSame([], $this->entriesOfUser());
    }

    public function testUpdateWithoutChangeRecordsNothing(): void
    {
        $ids = new IdsCollection();
        $productId = $this->createProduct($ids);
        $this->createUser();
        $this->startAdminRequest();

        $this->repository('product')->update(
            [['id' => $productId, 'stock' => 5, 'name' => 'p1', 'active' => true]],
            $this->userContext(),
        );

        self::assertSame([], $this->entriesOfUser());
    }

    public function testCustomerNameChangeStoresNoValue(): void
    {
        $ids = new IdsCollection();
        /** @var array<string, mixed> $customer */
        $customer = (new CustomerBuilder($ids, 'c-4711'))->build();
        $this->repository('customer')->create([$customer], $this->system());
        $this->createUser();
        $this->startAdminRequest();

        $this->repository('customer')->update(
            [['id' => $ids->get('c-4711'), 'firstName' => 'Zebedee']],
            $this->userContext(),
        );

        $entries = $this->entriesOfUser();

        self::assertCount(1, $entries);
        self::assertSame([['field' => 'first_name']], $entries[0]->getChanges());
        self::assertSame('c-4711', $entries[0]->getLabel());
    }

    public function testAssignmentOfAnEntityRecordedWithoutValuesCarriesNone(): void
    {
        $ids = new IdsCollection();
        /** @var array<string, mixed> $customer */
        $customer = (new CustomerBuilder($ids, 'c-4711'))->build();
        $this->repository('customer')->create([$customer], $this->system());
        $this->repository('tag')->create([['id' => $ids->get('tag'), 'name' => 'audit']], $this->system());
        $this->setting('recordedEntities', ['tag']);
        $this->createUser();
        $this->startAdminRequest();

        $this->repository('tag')->update(
            [['id' => $ids->get('tag'), 'customers' => [['id' => $ids->get('c-4711')]]]],
            $this->userContext(),
        );

        $entries = $this->entries('entityName', 'customer_tag');

        self::assertCount(1, $entries);
        self::assertSame('tag', $entries[0]->getRootEntityName());
        // The tag's own ID is the root's and therefore not listed.
        self::assertSame(['customer_id' => ['field' => 'customer_id']], $this->changes($entries[0]));
    }

    public function testDeleteRecordsTheTranslationsTheDatabaseRemoves(): void
    {
        $german = $this->repository('language')->searchIds(
            (new Criteria())->addFilter(new EqualsFilter('locale.code', 'de-DE')),
            $this->system(),
        )->firstId();
        self::assertNotNull($german);
        $id = Uuid::randomHex();
        $this->repository('product_manufacturer')->create([[
            'id' => $id,
            'translations' => [
                Defaults::LANGUAGE_SYSTEM => ['name' => 'Acme', 'description' => 'hidden'],
                $german => ['name' => 'Acme DE'],
            ],
        ]], $this->system());
        $this->setting('namesOnlyFields', ['description']);
        $this->createUser();
        $this->startAdminRequest();

        $this->repository('product_manufacturer')->delete([['id' => $id]], $this->userContext());

        $names = [];

        foreach ($this->entries('rootEntityId', $id) as $entry) {
            self::assertSame('deleted', $entry->getAction());

            if ($entry->getEntityName() !== 'product_manufacturer_translation') {
                continue;
            }

            $changes = $this->changes($entry);
            self::assertIsString($changes['language_id']['old']);
            $names[$changes['language_id']['old']] = $changes['name']['old'];

            if ($changes['language_id']['old'] === Defaults::LANGUAGE_SYSTEM) {
                self::assertSame(['field' => 'description'], $changes['description']);
            }
        }

        self::assertEquals([Defaults::LANGUAGE_SYSTEM => 'Acme', $german => 'Acme DE'], $names);
    }

    public function testDeleteRecordsTheSubtreeTheDatabaseRemoves(): void
    {
        $parentId = Uuid::randomHex();
        $childId = Uuid::randomHex();
        $categories = $this->repository('category');
        $categories->create([['id' => $parentId, 'name' => 'Cases']], $this->system());
        $categories->create([['id' => $childId, 'parentId' => $parentId, 'name' => 'Towers']], $this->system());
        $this->createUser();
        $this->startAdminRequest();

        $categories->delete([['id' => $parentId]], $this->userContext());

        self::assertSame('Towers', $this->entriesByAction('category', $childId)['deleted']->getLabel());
        $translations = $this->entries('entityId', $childId . '-' . Defaults::LANGUAGE_SYSTEM);
        self::assertCount(1, $translations);
        self::assertSame('Towers', $this->changes($translations[0])['name']['old']);
    }

    public function testDeleteLeavesOutAssignmentsAndTheSearchIndex(): void
    {
        $ids = new IdsCollection();
        /** @var array<string, mixed> $product */
        $product = (new ProductBuilder($ids, 'p1'))->price(10)->prices('rule', 9)->build();
        $this->repository('product')->create([$product], $this->system());
        $productId = $ids->get('p1');
        $categories = $this->repository('category');
        $categories->create([['id' => $ids->get('category'), 'name' => 'Audit']], $this->system());
        $this->repository('product')->update(
            [['id' => $productId, 'categories' => [['id' => $ids->get('category')]]]],
            $this->system(),
        );
        $this->repository('product_search_keyword')->create([[
            'productId' => $productId,
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'keyword' => 'audit',
            'ranking' => 1,
        ]], $this->system());
        $this->createUser();
        $this->startAdminRequest();

        $this->repository('product')->delete([['id' => $productId]], $this->userContext());

        $entities = array_map(
            static fn (AuditTrailEntryEntity $entry): string => (string) $entry->getEntityName(),
            $this->entriesOfUser(),
        );

        self::assertContains('product', $entities);
        self::assertContains('product_translation', $entities);
        self::assertContains('product_price', $entities);
        self::assertNotContains('product_category', $entities);
        self::assertNotContains('product_search_keyword', $entities);
    }

    public function testPartialJsonUpdateRecordsTheColumn(): void
    {
        $id = Uuid::randomHex();
        $this->repository('product_manufacturer')->create(
            [['id' => $id, 'name' => 'Acme', 'customFields' => ['color' => 'red', 'size' => 1]]],
            $this->system(),
        );
        $this->createUser();
        $this->startAdminRequest();

        $this->repository('product_manufacturer')
            ->update([['id' => $id, 'customFields' => ['color' => 'blue']]], $this->userContext());

        $entries = $this->entriesOfUser();

        self::assertCount(1, $entries);
        self::assertSame('product_manufacturer_translation', $entries[0]->getEntityName());
        $change = $this->changes($entries[0])['custom_fields'];
        self::assertIsString($change['old']);
        self::assertIsString($change['new']);
        self::assertSame(['color' => 'red', 'size' => 1], json_decode($change['old'], true));
        self::assertSame(['color' => 'blue', 'size' => 1], json_decode($change['new'], true));
    }

    public function testDraftVersionsAreRecordedWhenMerged(): void
    {
        $ids = new IdsCollection();
        $productId = $this->createProduct($ids);
        $this->createUser();
        $this->startAdminRequest();
        $products = $this->repository('product');

        $versionId = $products->createVersion($productId, $this->userContext());
        $draft = $this->userContext()->createWithVersionId($versionId);
        $products->update([['id' => $productId, 'stock' => 9]], $draft);

        self::assertSame([], $this->entriesOfUser());

        $this->startAdminRequest();
        $products->merge($versionId, $this->userContext());

        $entries = $this->entriesByAction('product', $productId);

        self::assertSame(['updated'], array_keys($entries));
        self::assertEquals(9, $this->changes($entries['updated'])['stock']['new']);
    }

    public function testIntegrationWithUserCountsAsIntegration(): void
    {
        $this->createUser();
        $integrationId = Uuid::randomHex();
        $source = new AdminApiSource($this->userId, $integrationId);
        $source->setIsAdmin(true);
        $context = Context::createDefaultContext($source);
        $this->startAdminRequest();
        $id = Uuid::randomHex();

        $this->repository('rule')->create([['id' => $id, 'name' => 'Acme', 'priority' => 1]], $context);

        self::assertSame([], $this->entries('entityId', $id));

        $this->setting('integrationIds', [$integrationId]);
        $this->startAdminRequest();
        $this->repository('rule')->update([['id' => $id, 'description' => 'a']], $context);

        $entries = $this->entries('entityId', $id);

        self::assertCount(1, $entries);
        self::assertSame($integrationId, $entries[0]->getIntegrationId());
        self::assertSame($this->userId, $entries[0]->getUserId());
    }

    public function testUnreadableLabelCostsTheLabelNotTheEntries(): void
    {
        $id = Uuid::randomHex();
        $manufacturers = $this->repository('product_manufacturer');
        $manufacturers->create([['id' => $id, 'name' => 'Acme']], $this->system());
        $this->createUser();
        $this->startAdminRequest();

        $container = static::getContainer();
        $real = self::service(DefinitionInstanceRegistry::class);
        $unreadable = $this->createMock(DefinitionInstanceRegistry::class);
        $unreadable->method('getByEntityName')->willReturnCallback($real->getByEntityName(...));
        $unreadable->method('getRepository')->willThrowException(new RuntimeException('no label'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::atLeastOnce())->method('error');

        $settings = new AuditTrailSettings(self::service(SystemConfigService::class));
        $tree = new EntityTree($real);
        $labels = new LabelResolver($unreadable, $settings);
        $connection = self::service(Connection::class);
        $subscriber = new EntityWriteSubscriber(
            new ActorResolver(self::service(RequestStack::class), $settings),
            $settings,
            $tree,
            $labels,
            new RowCollector($tree),
            new EntryRecorder(
                $connection,
                $real,
                $tree,
                $settings,
                new ChangeListBuilder($settings),
                $labels,
                new RootResolver($connection),
                self::service(EntityRepository::class, 'user.repository'),
                $logger,
            ),
        );
        $dispatcher = self::service(EventDispatcherInterface::class, 'event_dispatcher');
        $original = self::service(EntityWriteSubscriber::class);
        $dispatcher->removeSubscriber($original);
        $dispatcher->addSubscriber($subscriber);

        try {
            $manufacturers->delete([['id' => $id]], $this->userContext());
        } finally {
            $dispatcher->removeSubscriber($subscriber);
            $dispatcher->addSubscriber($original);
        }

        $entry = $this->entriesByAction('product_manufacturer', $id)['deleted'] ?? null;

        self::assertNotNull($entry);
        self::assertNull($entry->getLabel());
    }

    public function testRecordingFailureKeepsTheWriteAndLogsAnError(): void
    {
        $id = Uuid::randomHex();
        $rules = $this->repository('rule');
        $rules->create([['id' => $id, 'name' => 'Acme', 'priority' => 1]], $this->system());
        $this->createUser();
        $this->startAdminRequest();

        $failing = $this->createMock(Connection::class);
        $failing->method('transactional')->willReturnCallback(static fn (Closure $work) => $work($failing));
        $failing->method('insert')->willThrowException(new RuntimeException('table is gone'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            self::stringContains($id),
            self::callback(static fn (array $context): bool => $context['entity'] === 'rule'
                && $context['id'] === $id
                && $context['exception'] instanceof Throwable
                && $context['exception']->getMessage() === 'table is gone'),
        );

        $container = static::getContainer();
        $dispatcher = self::service(EventDispatcherInterface::class, 'event_dispatcher');
        $original = self::service(EntityWriteSubscriber::class);
        $dispatcher->removeSubscriber($original);

        $settings = new AuditTrailSettings(self::service(SystemConfigService::class));
        $registry = self::service(DefinitionInstanceRegistry::class);
        $tree = new EntityTree($registry);
        $labels = new LabelResolver($registry, $settings);
        $subscriber = new EntityWriteSubscriber(
            new ActorResolver(self::service(RequestStack::class), $settings),
            $settings,
            $tree,
            $labels,
            new RowCollector($tree),
            new EntryRecorder(
                $failing,
                $registry,
                $tree,
                $settings,
                new ChangeListBuilder($settings),
                $labels,
                new RootResolver($failing),
                self::service(EntityRepository::class, 'user.repository'),
                $logger,
            ),
        );
        $dispatcher->addSubscriber($subscriber);

        try {
            $rules->update([['id' => $id, 'description' => 'kept']], $this->userContext());
        } finally {
            $dispatcher->removeSubscriber($subscriber);
            $dispatcher->addSubscriber($original);
        }

        $stored = $rules->search(new Criteria([$id]), $this->system())->getEntities()->first();

        self::assertSame('kept', $stored?->get('description'));
    }

    public function testSettingsChangeAppliesToTheNextWrite(): void
    {
        $this->createUser();
        $this->startAdminRequest();
        $this->repository('tag')->create([['name' => 'before']], $this->userContext());

        $this->setting('recordedEntities', ['tag']);
        $this->startAdminRequest();
        $id = Uuid::randomHex();
        $this->repository('tag')->create([['id' => $id, 'name' => 'after']], $this->userContext());

        $entries = $this->entries('entityName', 'tag');

        self::assertCount(1, $entries);
        self::assertSame($id, $entries[0]->getEntityId());
    }

    public function testEntryCarriesTheRootLabel(): void
    {
        $ids = new IdsCollection();
        $productId = $this->createProduct($ids);
        $categoryId = Uuid::randomHex();
        $this->repository('category')->create([['id' => $categoryId, 'name' => 'Cases']], $this->system());
        $this->createUser();
        $this->startAdminRequest();

        $this->repository('product')->update([['id' => $productId, 'name' => 'Renamed']], $this->userContext());
        $this->repository('category')->update([['id' => $categoryId, 'active' => false]], $this->userContext());

        $labels = [];

        foreach ($this->entriesOfUser() as $entry) {
            $labels[(string) $entry->getRootEntityName()] = $entry->getLabel();
        }

        ksort($labels);
        self::assertSame(['category' => 'Cases', 'product' => 'p1'], $labels);
    }

    public function testDeleteKeepsTheLabel(): void
    {
        $categoryId = Uuid::randomHex();
        $this->repository('category')->create([['id' => $categoryId, 'name' => 'Cases']], $this->system());
        $this->createUser();
        $this->startAdminRequest();

        // The name lives in the translation, which the database deletes with the category.
        $this->repository('category')->delete([['id' => $categoryId]], $this->userContext());

        $entry = $this->entriesByAction('category', $categoryId)['deleted'];

        self::assertSame('Cases', $entry->getLabel());
    }

    public function testEntriesOfOneRequestShareTheOperationId(): void
    {
        $token = $this->login();
        $first = Uuid::randomHex();
        $second = Uuid::randomHex();

        $synced = $this->send('POST', '/api/_action/sync', [
            'manufacturers' => [
                'entity' => 'product_manufacturer',
                'action' => 'upsert',
                'payload' => [['id' => $first, 'name' => 'One'], ['id' => $second, 'name' => 'Two']],
            ],
        ], $token);
        self::assertSame(200, $synced->getStatusCode(), (string) $synced->getContent());

        $created = [
            ...$this->entries('rootEntityId', $first),
            ...$this->entries('rootEntityId', $second),
        ];

        self::assertCount(4, $created);
        $operationIds = array_unique(array_map(
            static fn (AuditTrailEntryEntity $entry): ?string => $entry->getOperationId(),
            $created,
        ));
        self::assertCount(1, $operationIds);
        self::assertSame(['One', 'One', 'Two', 'Two'], $this->sorted(array_map(
            static fn (AuditTrailEntryEntity $entry): ?string => $entry->getLabel(),
            $created,
        )));
        self::assertNotNull($created[0]->getUserName());

        $patched = $this->send('PATCH', '/api/product-manufacturer/' . $first, ['link' => 'a'], $token);
        self::assertSame(204, $patched->getStatusCode(), (string) $patched->getContent());

        $updated = array_filter(
            $this->entries('rootEntityId', $first),
            static fn (AuditTrailEntryEntity $entry): bool => $entry->getAction() === 'updated',
        );

        self::assertCount(1, $updated);
        self::assertNotContains(array_values($updated)[0]->getOperationId(), $operationIds);
    }

    public function testOwnSettingsChangeIsRecordedWithValues(): void
    {
        $token = $this->login();
        $key = DefaultSettings::PREFIX . 'retentionDays';

        // Neither list may hide the change.
        $this->setting('recordedEntities', []);
        $this->setting('namesOnlyFields', ['configuration_value', 'configuration_key']);

        $saved = $this->send('POST', '/api/_action/system-config', [
            $key => 14,
            'core.basicInformation.shopName' => 'Not recorded',
        ], $token);
        self::assertSame(204, $saved->getStatusCode(), (string) $saved->getContent());

        $entries = $this->entries('entityName', 'system_config');

        self::assertCount(1, $entries);
        self::assertSame('updated', $entries[0]->getAction());
        self::assertNotNull($entries[0]->getUserId());
        self::assertSame(
            [['field' => 'configuration_value', 'old' => 90, 'new' => 14]],
            $entries[0]->getChanges(),
        );
    }

    public function testSettingsSavedThroughTheApiAreRecordedWithoutValues(): void
    {
        $token = $this->login();

        $saved = $this->send('POST', '/api/_action/system-config', [
            'core.basicInformation.shopName' => 'Renamed shop',
        ], $token);
        self::assertSame(204, $saved->getStatusCode(), (string) $saved->getContent());

        $entries = $this->entries('entityName', 'system_config');

        self::assertCount(1, $entries);
        self::assertSame('core.basicInformation.shopName', $entries[0]->getLabel());
        self::assertSame([['field' => 'configuration_value']], $entries[0]->getChanges());
    }

    private function createProduct(IdsCollection $ids): string
    {
        /** @var array<string, mixed> $product */
        $product = (new ProductBuilder($ids, 'p1'))->price(10)->stock(5)->active(true)->build();
        $this->repository('product')->create([$product], $this->system());

        return $ids->get('p1');
    }

    /**
     * The indexers of the media usage play no part here.
     */
    private function unindexed(Context $context): Context
    {
        $context->addState(EntityIndexerRegistry::DISABLE_INDEXING);

        return $context;
    }

    private function system(): Context
    {
        return Context::createDefaultContext();
    }

    /**
     * @return array<string, AuditTrailEntryEntity>
     */
    private function entriesByAction(string $entityName, string $entityId): array
    {
        $entries = [];

        foreach ($this->entries('entityId', $entityId) as $entry) {
            if ($entry->getEntityName() === $entityName) {
                $entries[$entry->getAction()] = $entry;
            }
        }

        ksort($entries);

        return $entries;
    }

    /**
     * @param array<string|null> $values
     *
     * @return array<string|null>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
