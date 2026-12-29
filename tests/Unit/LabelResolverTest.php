<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Unit;

use Fib\AuditTrail\Service\AuditTrailSettings;
use Fib\AuditTrail\Service\DefaultSettings;
use Fib\AuditTrail\Service\LabelResolver;
use Fib\AuditTrail\Service\Recording\Operation;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * A label is stored in the clear, so a hidden field must never become one.
 */
final class LabelResolverTest extends TestCase
{
    private const ID = '0189a1b2c3d47e8f9a0b1c2d3e4f5061';

    public function testMaskedFieldIsNeverTheLabel(): void
    {
        $requested = null;
        $resolver = $this->resolver(['product_number'], $requested);

        $labels = $resolver->resolve(new Operation('one'), 'thing', [self::ID]);

        self::assertSame([self::ID => 'Visible name'], $labels);
        self::assertSame(['name'], $requested);
    }

    public function testMaskedFieldIsNeverTheLabelWhateverItsSpelling(): void
    {
        $requested = null;
        $resolver = $this->resolver([' ProductNumber '], $requested);

        $labels = $resolver->resolve(new Operation('one'), 'thing', [self::ID]);

        self::assertSame([self::ID => 'Visible name'], $labels);
        self::assertSame(['name'], $requested);
    }

    public function testNoLabelWhenEveryCandidateIsMasked(): void
    {
        $requested = null;
        $resolver = $this->resolver(['product_number', 'name'], $requested);

        self::assertSame([self::ID => null], $resolver->resolve(new Operation('one'), 'thing', [self::ID]));
        self::assertNull($requested, 'Nothing is read when nothing may be shown.');
    }

    public function testEachRecordIsReadOncePerOperation(): void
    {
        $requested = null;
        $reads = 0;
        $resolver = $this->resolver([], $requested, $reads);
        $operation = new Operation('one');

        $resolver->resolve($operation, 'thing', [self::ID]);
        $labels = $resolver->resolve($operation, 'thing', [self::ID]);

        self::assertSame([self::ID => 'P-1'], $labels);
        self::assertSame(1, $reads);
    }

    /**
     * @param list<string> $namesOnlyFields
     * @param list<string>|null $requested receives the properties that were read
     */
    private function resolver(array $namesOnlyFields, ?array &$requested, int &$reads = 0): LabelResolver
    {
        $systemConfig = $this->createMock(SystemConfigService::class);
        $systemConfig->method('get')->willReturnCallback(
            static fn (string $key): ?array => $key === DefaultSettings::PREFIX . 'namesOnlyFields'
                ? $namesOnlyFields
                : null,
        );

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            static function (Criteria $criteria, Context $context) use (&$requested, &$reads): EntitySearchResult {
                $requested = $criteria->getFields();
                ++$reads;
                $entity = new PartialEntity();
                $entity->setUniqueIdentifier(self::ID);
                $entity->assign(array_intersect_key(
                    ['productNumber' => 'P-1', 'name' => 'Visible name'],
                    array_flip($requested),
                ));

                // From 6.7 on the result checks its name against the alias of its entities.
                return new EntitySearchResult($entity->getApiAlias(), 1, new EntityCollection([$entity]), null, $criteria, $context);
            },
        );

        $registry = $this->createMock(DefinitionInstanceRegistry::class);
        $registry->method('getByEntityName')->willReturn($this->definition($registry));
        $registry->method('getRepository')->willReturn($repository);

        return new LabelResolver($registry, new AuditTrailSettings($systemConfig));
    }

    private function definition(DefinitionInstanceRegistry $registry): EntityDefinition
    {
        $definition = new class extends EntityDefinition {
            public function getEntityName(): string
            {
                return 'thing';
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection([
                    new StringField('product_number', 'productNumber'),
                    new StringField('name', 'name'),
                ]);
            }
        };
        $definition->compile($registry);

        return $definition;
    }
}
