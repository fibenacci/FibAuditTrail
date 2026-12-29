<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Core\Content\AuditTrailEntry;

use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;

class AuditTrailEntryEntity extends Entity
{
    use EntityIdTrait;

    protected string $action;

    protected ?string $entityName = null;

    protected ?string $entityId = null;

    protected ?string $rootEntityName = null;

    protected ?string $rootEntityId = null;

    protected ?string $label = null;

    protected ?string $operationId = null;

    protected ?string $routeName = null;

    protected ?string $userId = null;

    protected ?string $userName = null;

    protected ?string $integrationId = null;

    /**
     * @var array<mixed>|null
     */
    protected ?array $changes = null;

    protected ?string $fields = null;

    public function getAction(): string
    {
        return $this->action;
    }

    public function setAction(string $action): static
    {
        $this->action = $action;

        return $this;
    }

    public function getEntityName(): ?string
    {
        return $this->entityName;
    }

    public function setEntityName(?string $entityName): static
    {
        $this->entityName = $entityName;

        return $this;
    }

    public function getEntityId(): ?string
    {
        return $this->entityId;
    }

    public function setEntityId(?string $entityId): static
    {
        $this->entityId = $entityId;

        return $this;
    }

    public function getRootEntityName(): ?string
    {
        return $this->rootEntityName;
    }

    public function setRootEntityName(?string $rootEntityName): static
    {
        $this->rootEntityName = $rootEntityName;

        return $this;
    }

    public function getRootEntityId(): ?string
    {
        return $this->rootEntityId;
    }

    public function setRootEntityId(?string $rootEntityId): static
    {
        $this->rootEntityId = $rootEntityId;

        return $this;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function setLabel(?string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getOperationId(): ?string
    {
        return $this->operationId;
    }

    public function setOperationId(?string $operationId): static
    {
        $this->operationId = $operationId;

        return $this;
    }

    public function getRouteName(): ?string
    {
        return $this->routeName;
    }

    public function setRouteName(?string $routeName): static
    {
        $this->routeName = $routeName;

        return $this;
    }

    public function getUserId(): ?string
    {
        return $this->userId;
    }

    public function setUserId(?string $userId): static
    {
        $this->userId = $userId;

        return $this;
    }

    public function getUserName(): ?string
    {
        return $this->userName;
    }

    public function setUserName(?string $userName): static
    {
        $this->userName = $userName;

        return $this;
    }

    public function getIntegrationId(): ?string
    {
        return $this->integrationId;
    }

    public function setIntegrationId(?string $integrationId): static
    {
        $this->integrationId = $integrationId;

        return $this;
    }

    /**
     * @return array<mixed>|null
     */
    public function getChanges(): ?array
    {
        return $this->changes;
    }

    /**
     * @param array<mixed>|null $changes
     */
    public function setChanges(?array $changes): static
    {
        $this->changes = $changes;

        return $this;
    }

    public function getFields(): ?string
    {
        return $this->fields;
    }

    public function setFields(?string $fields): static
    {
        $this->fields = $fields;

        return $this;
    }
}
