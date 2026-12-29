<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Integration;

use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Throwable;

/**
 * A write inside the caller's own transaction, without savepoints as in production. Not wrapped in a test
 * transaction, which would switch them on, so the test cleans up itself.
 */
final class NestedTransactionTest extends TestCase
{
    use KernelTestBehaviour;
    use TypedServices;

    public static function setUpBeforeClass(): void
    {
        IntegrationTestCase::setUpBeforeClass();
    }

    public function testFailedRecordingLeavesTheOuterTransactionUsable(): void
    {
        $connection = self::service(Connection::class);
        $rules = self::service(EntityRepository::class, 'rule.repository');
        $system = Context::createDefaultContext();
        $id = Uuid::randomHex();
        $rules->create([['id' => $id, 'name' => 'Acme', 'priority' => 1]], $system);

        $source = new AdminApiSource(Uuid::randomHex());
        $source->setIsAdmin(true);
        $stack = self::service(RequestStack::class);

        while ($stack->pop() !== null) {
        }

        $stack->push(new Request(attributes: [
            '_route' => 'api.action.sync',
            PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => ['api'],
        ]));

        $logger = self::service(Logger::class, 'logger');
        $log = new TestHandler();
        $logger->pushHandler($log);
        $savepoints = $connection->getNestTransactionsWithSavepoints();

        try {
            $connection->setNestTransactionsWithSavepoints(false);
        } catch (Throwable) {
            // DBAL 4 always nests with savepoints.
        }

        $connection->executeStatement('RENAME TABLE `fib_audit_trail_entry` TO `fib_audit_trail_entry_away`');

        try {
            $connection->transactional(static function () use ($rules, $id, $source): void {
                $rules->update([['id' => $id, 'description' => 'kept']], Context::createDefaultContext($source));
            });

            $stored = $rules->search(new Criteria([$id]), $system)->getEntities()->first();
            self::assertSame('kept', $stored?->get('description'));

            $errors = array_filter(
                $log->getRecords(),
                static fn (LogRecord $record): bool => $record->level === Level::Error
                    && str_starts_with($record->message, 'Audit trail entry'),
            );
            self::assertCount(1, $errors);
        } finally {
            $connection->executeStatement('RENAME TABLE `fib_audit_trail_entry_away` TO `fib_audit_trail_entry`');

            if ($savepoints) {
                $connection->setNestTransactionsWithSavepoints(true);
            }

            $logger->popHandler();

            while ($stack->pop() !== null) {
            }

            $rules->delete([['id' => $id]], $system);
        }
    }
}
