<?php

declare(strict_types=1);

namespace Dbp\Relay\AuthorizationBundle\Event;

use Dbp\Relay\AuthorizationBundle\Enums\ResourceType;
use Symfony\Contracts\EventDispatcher\Event;

class GetDynamicResourceGroupMembersRequestedEvent extends Event
{
    private ?string $resourceClassQueryFilter = null;
    private ?string $resourceIdentifierQueryFilter = null;
    private ?ResourceType $resourceTypeQueryFilter = null;

    /**
     * @param array<string, array<string, ?array<int, string>>> $resourceClassesToResourceGroupIdentifiersToMemberResourceIdentifiersMap
     */
    public function __construct(
        private array $resourceClassesToResourceGroupIdentifiersToMemberResourceIdentifiersMap = []
    ) {
        $this->resourceClassesToResourceGroupIdentifiersToMemberResourceIdentifiersMap = [];
    }

    public function getResourceClassesToResourceGroupIdentifiersToMemberResourceIdentifiersMap(): array
    {
        return $this->resourceClassesToResourceGroupIdentifiersToMemberResourceIdentifiersMap;
    }

    /**
     * May help subscribers to reduce the number of dynamic resource group members that are even relevant for the query
     * and need to be provided.
     */
    public function setCurrentQueryFilters(
        ?string $resourceClass,
        ?string $resourceIdentifier,
        ?ResourceType $resourceType
    ): void {
        $this->resourceClassQueryFilter = $resourceClass;
        $this->resourceIdentifierQueryFilter = $resourceIdentifier;
        $this->resourceTypeQueryFilter = $resourceType;
    }

    public function getResourceClassQueryFilter(): ?string
    {
        return $this->resourceClassQueryFilter;
    }

    public function getResourceIdentifierQueryFilter(): ?string
    {
        return $this->resourceIdentifierQueryFilter;
    }

    public function getResourceTypeQueryFilter(): ?ResourceType
    {
        return $this->resourceTypeQueryFilter;
    }

    public function requestGetDynamicResourceGroupMembers(
        string $resourceClass,
        string $resourceGroupIdentifier
    ): void {
        if (false ===
            isset($this->resourceClassesToResourceGroupIdentifiersToMemberResourceIdentifiersMap[$resourceClass])) {
            $this->resourceClassesToResourceGroupIdentifiersToMemberResourceIdentifiersMap[
                $resourceClass][$resourceGroupIdentifier] = null;
        }
    }

    public function isGetDynamicResourceGroupMembersRequested(): bool
    {
        return false === empty($this->resourceClassesToResourceGroupIdentifiersToMemberResourceIdentifiersMap);
    }

    /**
     * @return string[]
     */
    public function getRequestedResourceClasses(): array
    {
        return array_keys($this->resourceClassesToResourceGroupIdentifiersToMemberResourceIdentifiersMap);
    }

    public function getRequestedDynamicResourceGroupIdentifiers(string $resourceClass): array
    {
        return array_keys(
            array_filter(
                $this->resourceClassesToResourceGroupIdentifiersToMemberResourceIdentifiersMap[$resourceClass] ?? [],
                fn ($value) => null === $value
            )
        );
    }

    /**
     * NOTE: The request for getting the members of a dynamic resource group must at least be acknowledged
     * by setting an empty array of member resource identifiers, otherwise an exception will be thrown ('no subscriber').
     */
    public function setDynamicResourceGroupMemberIdentifiers(
        string $resourceClass,
        string $dynamicResourceGroupIdentifier,
        array $memberResourceIdentifiers
    ): void {
        $this->resourceClassesToResourceGroupIdentifiersToMemberResourceIdentifiersMap[
            $resourceClass][$dynamicResourceGroupIdentifier] = $memberResourceIdentifiers;
    }
}
