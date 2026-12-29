<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Unit\Service\Recording;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Fib\AuditTrail\Service\AuditAction;
use Fib\AuditTrail\Service\AuditTrailSettings;
use Fib\AuditTrail\Service\ChangeListBuilder;
use Fib\AuditTrail\Service\LabelResolver;
use Fib\AuditTrail\Service\Recording\Actor;
use Fib\AuditTrail\Service\Recording\EntityTree;
use Fib\AuditTrail\Service\Recording\EntryRecorder;
use Fib\AuditTrail\Service\Recording\Operation;
use Fib\AuditTrail\Service\Recording\RootResolver;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * A shop whose table is gone must not flood its log.
 */
final class EntryRecorderTest extends TestCase
{
    public function testMissingTableIsLoggedOncePerRequest(): void
    {
        $driverException = new class('table not found') extends AbstractException {
        };
        $connection = $this->createMock(Connection::class);
        $connection->method('insert')->willThrowException(new TableNotFoundException($driverException, null));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('error');
        $recorder = $this->recorder($connection, $logger);
        $actor = new Actor(null, null, true);

        foreach ([new Operation('one'), new Operation('two')] as $operation) {
            $recorder->recordRequest(AuditAction::Login, 'api.oauth.token', null, $actor, $operation);
            $recorder->recordRequest(AuditAction::Login, 'api.oauth.token', null, $actor, $operation);
        }
    }

    private function recorder(Connection $connection, LoggerInterface $logger): EntryRecorder
    {
        $registry = $this->createMock(DefinitionInstanceRegistry::class);
        $settings = new AuditTrailSettings($this->createMock(SystemConfigService::class));

        return new EntryRecorder(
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
    }
}
