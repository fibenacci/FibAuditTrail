<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Integration;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the read side of the trail on the real Admin API. A regression here lets entries be forged, or shows
 * changes of records to users the shop keeps away from them.
 */
final class EntryApiTest extends IntegrationTestCase
{
    private const PATH = 'fib-audit-trail-entry';

    private const VIEWER = ['fib_audit_trail.viewer', 'fib_audit_trail_entry:read'];

    public function testEntriesAreReadOnly(): void
    {
        $token = $this->login();
        $id = $this->entry(['entityName' => 'product', 'rootEntityName' => 'product', 'label' => 'untouched']);
        $new = ['id' => Uuid::randomHex(), 'action' => 'created'];
        $operation = static fn (string $action, array $payload): array => [[
            'action' => $action,
            'entity' => 'fib_audit_trail_entry',
            'payload' => [$payload],
        ]];

        $attempts = [
            $this->send('POST', '/api/' . self::PATH, $new, $token),
            $this->send('PATCH', '/api/' . self::PATH . '/' . $id, ['label' => 'forged'], $token),
            $this->send('DELETE', '/api/' . self::PATH . '/' . $id, [], $token),
            $this->send('POST', '/api/_action/sync', $operation('upsert', $new), $token),
            $this->send('POST', '/api/_action/sync', $operation('upsert', ['id' => $id, 'label' => 'forged']), $token),
            $this->send('POST', '/api/_action/sync', $operation('delete', ['id' => $id]), $token),
            $this->send(
                'POST',
                '/api/_action/clone/' . self::PATH . '/' . $id,
                ['overwrites' => ['label' => 'forged']],
                $token,
            ),
        ];

        foreach ($attempts as $response) {
            self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        }

        $entries = $this->entries('rootEntityName', 'product');

        self::assertCount(1, $entries);
        self::assertSame('untouched', $entries[0]->getLabel());
        self::assertSame([], $this->entries('id', $new['id']));
    }

    public function testListingNeedsTheViewerPrivilege(): void
    {
        $id = $this->entry(['action' => 'login']);

        foreach ([['fib_audit_trail_entry:read'], ['fib_audit_trail.viewer']] as $privileges) {
            $token = $this->login($privileges);

            foreach ($this->reads($id, $token) as $path => $response) {
                self::assertSame(403, $response->getStatusCode(), $path . ': ' . $response->getContent());
            }
        }

        $token = $this->login(self::VIEWER);

        foreach ($this->reads($id, $token) as $path => $response) {
            self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());
        }
    }

    public function testEntryNeedsReadPrivilegeForItsRootEntity(): void
    {
        $orderId = $this->entry(['entityName' => 'order', 'rootEntityName' => 'order', 'label' => 'secret-order']);
        $lineItemId = $this->entry([
            'entityName' => 'order_line_item',
            'rootEntityName' => 'order',
            'label' => 'secret-order',
        ]);
        $productId = $this->entry(['entityName' => 'product', 'rootEntityName' => 'product', 'label' => 'open']);
        $token = $this->login([...self::VIEWER, 'product:read']);

        foreach (['/api/search/', '/api/search-ids/'] as $route) {
            $body = $this->json($this->send('POST', $route . self::PATH, [
                // Criteria of the caller that ask for exactly what is hidden.
                'filter' => [['type' => 'equalsAny', 'field' => 'rootEntityName', 'value' => ['order', 'product']]],
                'total-count-mode' => 1,
            ], $token));

            self::assertSame([$productId], $this->ids($body), $route);
        }

        self::assertSame([$productId], $this->ids($this->json($this->send('GET', '/api/' . self::PATH, [], $token))));

        foreach ([$orderId, $lineItemId] as $hidden) {
            self::assertSame(404, $this->send('GET', '/api/' . self::PATH . '/' . $hidden, [], $token)->getStatusCode());

            foreach ([['ids' => [$hidden]], ['term' => 'secret-order']] as $criteria) {
                $body = $this->json($this->send('POST', '/api/search/' . self::PATH, $criteria, $token));

                self::assertSame([], $this->ids($body));
            }
        }

        $aggregations = [
            ['name' => 'labels', 'type' => 'terms', 'field' => 'label'],
            ['name' => 'count', 'type' => 'count', 'field' => 'id'],
        ];

        foreach (['/api/aggregate/', '/api/search/'] as $route) {
            $response = $this->send('POST', $route . self::PATH, ['aggregations' => $aggregations], $token);
            /** @var array{labels: array{buckets: list<array{key: string|null}>}, count: array{count: int}} $result */
            $result = $this->json($response)['aggregations'];

            // Besides the product, the viewer's own login is visible, which has no label.
            $labels = array_values(array_filter(array_column($result['labels']['buckets'], 'key')));
            self::assertSame(['open'], $labels, $route);
            self::assertSame(2, $result['count']['count'], $route);
        }

        $global = $this->send('POST', '/api/_admin/search', ['fib_audit_trail_entry' => ['limit' => 25]], $token);

        self::assertStringContainsString($productId, (string) $global->getContent());
        self::assertStringNotContainsString('secret-order', (string) $global->getContent());

        // Loading the orders behind the entries is core's to refuse.
        $orders = ['name' => 'orders', 'type' => 'entity', 'field' => 'rootEntityId', 'definition' => 'order'];
        $response = $this->send('POST', '/api/search/' . self::PATH, ['aggregations' => [$orders]], $token);

        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());

        $admin = $this->login();
        $body = $this->json($this->send('POST', '/api/search/' . self::PATH, [
            'filter' => [['type' => 'equalsAny', 'field' => 'id', 'value' => [$orderId, $lineItemId, $productId]]],
        ], $admin));

        self::assertCount(3, $this->ids($body));
    }

    public function testRouteAndLoginEntriesNeedTheViewerPrivilegeOnly(): void
    {
        $expected = [
            $this->entry(['action' => 'called', 'routeName' => 'api.action.cache.delete']),
            $this->entry(['action' => 'login']),
            $this->entry(['action' => 'login_failed']),
        ];
        $write = $this->entry(['entityName' => 'order', 'rootEntityName' => 'order']);
        $token = $this->login(self::VIEWER);

        $body = $this->json($this->send('POST', '/api/search/' . self::PATH, [], $token));

        // The viewer's own login is one of them.
        self::assertSame([], array_diff($expected, $this->ids($body)));
        self::assertNotContains($write, $this->ids($body));
        /** @var list<array{action: string}> $rows */
        $rows = $body['data'];
        $actions = array_column($rows, 'action');

        self::assertNotEmpty($actions);
        self::assertSame([], array_diff($actions, ['called', 'login', 'login_failed']));
    }

    /**
     * Core searches the criteria of a sync delete without any read event and answers differently when
     * something matched.
     */
    public function testSyncDeleteByCriteriaDoesNotRevealHiddenEntries(): void
    {
        $hidden = $this->entry([
            'entityName' => 'order',
            'rootEntityName' => 'order',
            'label' => 'ORD-777',
            'changes' => [['field' => 'x', 'new' => 'hiddenvalue42']],
        ]);
        $probes = [['label', 'ORD-7', 'ORD-9'], ['changes', 'hiddenvalue4', 'hiddenvalue9']];
        $users = [
            200 => [...self::VIEWER, 'product:read'],
            403 => ['fib_audit_trail_entry:read'],
        ];

        foreach ($users as $status => $privileges) {
            $token = $this->login($privileges);

            foreach ($probes as [$field, $matching, $other]) {
                [$found, $missed] = array_map(fn (string $value): Response => $this->send('POST', '/api/_action/sync', [[
                    'action' => 'delete',
                    'entity' => 'fib_audit_trail_entry',
                    'criteria' => [['type' => 'contains', 'field' => $field, 'value' => $value]],
                ]], $token), [$matching, $other]);

                self::assertSame($status, $missed->getStatusCode(), (string) $missed->getContent());
                self::assertSame($status, $found->getStatusCode(), (string) $found->getContent());
                self::assertSame($missed->getContent(), $found->getContent(), $field);
            }
        }

        self::assertCount(1, $this->entries('id', $hidden));
    }

    public function testSearchFindsByLabelIdUserAndField(): void
    {
        $token = $this->login();
        $entityId = Uuid::randomHex();
        $rootId = Uuid::randomHex();
        $id = $this->entry([
            'entityName' => 'product_price',
            'entityId' => $entityId,
            'rootEntityName' => 'product',
            'rootEntityId' => $rootId,
            'label' => 'SW-10042',
            'userName' => 'margarethe',
            'fields' => 'price quantity_start',
            'changes' => [['field' => 'price', 'new' => 'unsearchable-value']],
        ]);

        foreach (['SW-10042', $entityId, $rootId, strtoupper($rootId), 'margarethe', 'quantity_start'] as $term) {
            $response = $this->send('POST', '/api/search/' . self::PATH, ['term' => $term], $token);

            self::assertSame([$id], $this->ids($this->json($response)), $term);
        }

        $response = $this->send('POST', '/api/search/' . self::PATH, ['term' => 'unsearchable-value'], $token);

        self::assertSame([], $this->ids($this->json($response)));
    }

    public function testEntriesAreFilteredAndPagedByOperationAndRoot(): void
    {
        $token = $this->login();
        [$first, $second] = [Uuid::randomHex(), Uuid::randomHex()];
        [$product, $other] = [Uuid::randomHex(), Uuid::randomHex()];
        $write = fn (string $operation, string $root, string $action, string $time): string => $this->entry([
            'action' => $action,
            'entityName' => 'product',
            'rootEntityName' => 'product',
            'rootEntityId' => $root,
            'operationId' => $operation,
            'userId' => $this->userId,
            'createdAt' => $time,
        ]);
        $write($first, $product, 'updated', '2001-01-01T10:00:00.000+00:00');
        $write($first, $product, 'created', '2001-01-01T10:00:00.001+00:00');
        $write($first, $other, 'updated', '2001-01-01T10:00:00.002+00:00');
        $write($second, $product, 'deleted', '2001-01-02T10:00:00.000+00:00');

        $filter = [
            ['type' => 'equals', 'field' => 'entityName', 'value' => 'product'],
            ['type' => 'equals', 'field' => 'rootEntityName', 'value' => 'product'],
            ['type' => 'equals', 'field' => 'userId', 'value' => $this->userId],
            ['type' => 'range', 'field' => 'createdAt', 'parameters' => ['gte' => '2001-01-01', 'lt' => '2001-01-03']],
        ];
        $groups = [];

        foreach ([1, 2, 3] as $page) {
            $body = $this->json($this->send('POST', '/api/search/' . self::PATH, [
                'filter' => $filter,
                'grouping' => ['operationId', 'rootEntityName', 'rootEntityId'],
                'sort' => [['field' => 'createdAt', 'order' => 'DESC']],
                'page' => $page,
                'limit' => 1,
                'total-count-mode' => 1,
            ], $token));

            self::assertSame(3, $body['total']);
            self::assertCount(1, $body['data']);
            /** @var list<array{operationId: string, rootEntityId: string}> $rows */
            $rows = $body['data'];
            $groups[] = [$rows[0]['operationId'], $rows[0]['rootEntityId']];
        }

        // Newest group first.
        self::assertSame([[$second, $product], [$first, $other], [$first, $product]], $groups);

        $body = $this->json($this->send('POST', '/api/search/' . self::PATH, [
            'filter' => [...$filter, ['type' => 'equalsAny', 'field' => 'operationId', 'value' => [$first]]],
            'aggregations' => [[
                'name' => 'operations',
                'type' => 'terms',
                'field' => 'operationId',
                'aggregation' => [
                    'name' => 'roots',
                    'type' => 'terms',
                    'field' => 'rootEntityId',
                    'aggregation' => ['name' => 'actions', 'type' => 'terms', 'field' => 'action'],
                ],
            ]],
        ], $token));
        $counts = [];

        /** @var array{buckets: list<array{roots: array{buckets: list<array{key: string, actions: array{buckets: list<array{key: string, count: int}>}}>}}>} $operations */
        $operations = $body['aggregations']['operations'];

        foreach ($operations['buckets'][0]['roots']['buckets'] as $root) {
            foreach ($root['actions']['buckets'] as $action) {
                $counts[$root['key']][$action['key']] = $action['count'];
            }
        }

        self::assertEquals([$product => ['created' => 1, 'updated' => 1], $other => ['updated' => 1]], $counts);
    }

    /**
     * The mode the administration lists with: core looks a few pages ahead instead of counting every group.
     */
    public function testNextPagesModeCountsOnlyAFewPagesAhead(): void
    {
        $limit = 2;
        $lookAhead = $limit * 6 + 1;
        $groups = [];

        // One group more than the first page looks ahead, newest first, and two hidden ones on top.
        foreach (range(0, $lookAhead) as $age) {
            $group = ['rootEntityName' => 'product', 'rootEntityId' => Uuid::randomHex()];
            $group['operationId'] = Uuid::randomHex();
            $group['createdAt'] = sprintf('2001-01-01T10:%02d:00.000+00:00', 59 - $age);
            $this->entry($group);
            $this->entry($group);
            $groups[] = $group['operationId'];
        }

        foreach ([1, 2] as $minute) {
            $this->entry([
                'rootEntityName' => 'order',
                'rootEntityId' => Uuid::randomHex(),
                'operationId' => Uuid::randomHex(),
                'createdAt' => sprintf('2001-01-01T11:0%d:00.000+00:00', $minute),
            ]);
        }

        $token = $this->login([...self::VIEWER, 'product:read']);
        $page = fn (int $number): array => $this->json($this->send('POST', '/api/search/' . self::PATH, [
            'filter' => [['type' => 'range', 'field' => 'createdAt', 'parameters' => ['lt' => '2001-01-02']]],
            'grouping' => ['operationId', 'rootEntityName', 'rootEntityId'],
            'sort' => [['field' => 'createdAt', 'order' => 'DESC']],
            'page' => $number,
            'limit' => $limit,
            'total-count-mode' => 2,
        ], $token));
        $operations = static function (array $body): array {
            /** @var list<array{operationId: string}> $rows */
            $rows = $body['data'];

            return array_column($rows, 'operationId');
        };

        $first = $page(1);

        self::assertSame(array_slice($groups, 0, $limit), $operations($first));
        // Capped: the number of groups from this page on, as far as core looked.
        self::assertSame($lookAhead, $first['total']);

        $last = $page((int) ceil(count($groups) / $limit));

        self::assertSame(array_slice($groups, -2), $operations($last));
        // No more than a page: nothing follows.
        self::assertSame($limit, $last['total']);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function entry(array $data): string
    {
        $id = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $context->scope(Context::SYSTEM_SCOPE, fn (Context $system) => $this->repository('fib_audit_trail_entry')
            ->create([['id' => $id, 'action' => 'updated', ...$data]], $system));

        return $id;
    }

    /**
     * @return array<string, Response> every way the Admin API reads entries
     */
    private function reads(string $id, string $token): array
    {
        $count = [['name' => 'count', 'type' => 'count', 'field' => 'id']];

        return [
            'search' => $this->send('POST', '/api/search/' . self::PATH, [], $token),
            'search by id' => $this->send('POST', '/api/search/' . self::PATH, ['ids' => [$id]], $token),
            'search-ids' => $this->send('POST', '/api/search-ids/' . self::PATH, [], $token),
            'aggregate' => $this->send('POST', '/api/aggregate/' . self::PATH, ['aggregations' => $count], $token),
            'list' => $this->send('GET', '/api/' . self::PATH, [], $token),
            'detail' => $this->send('GET', '/api/' . self::PATH . '/' . $id, [], $token),
        ];
    }

    /**
     * @return array{data: list<mixed>, total: int, aggregations: array<string, mixed>} of a search
     */
    private function json(Response $response): array
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        /** @var array{data: list<mixed>, total: int, aggregations: array<string, mixed>} $body */
        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return $body;
    }

    /**
     * @param array<string, mixed> $body of a search, which holds entities, or of an ID search, which holds IDs
     *
     * @return list<string> without the logins of the test users themselves
     */
    private function ids(array $body): array
    {
        /** @var list<array{id: string}|string> $rows */
        $rows = $body['data'];
        $ids = array_map(static fn (array|string $row): string => is_array($row) ? $row['id'] : $row, $rows);
        // Real logins carry a route name, the seeded ones do not.
        $ownLogins = array_filter(
            $this->entries('action', 'login'),
            static fn ($entry): bool => $entry->getRouteName() === 'api.oauth.token',
        );

        return array_values(array_diff($ids, array_map(static fn ($entry): string => $entry->getId(), $ownLogins)));
    }
}
