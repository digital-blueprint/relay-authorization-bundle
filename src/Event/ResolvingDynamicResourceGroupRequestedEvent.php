<?php

declare(strict_types=1);

namespace Dbp\Relay\AuthorizationBundle\Event;

use Symfony\Contracts\EventDispatcher\Event;

class ResolvingDynamicResourceGroupRequestedEvent extends Event
{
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

    public function requestDynamicResourceGroupResolution(
        string $resourceClass,
        string $resourceGroupIdentifier
    ): void {
        $this->resourceClassesToResourceGroupIdentifiersToMemberResourceIdentifiersMap[
            $resourceClass][$resourceGroupIdentifier] = null;
    }

    public function isResolvingDynamicResourceGroupRequested(): bool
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

    public function getMemberResourceIdentifiers(string $resourceClass, string $resourceGroupIdentifier): ?array
    {
        return $this->resourceClassesToResourceGroupIdentifiersToMemberResourceIdentifiersMap[
            $resourceClass][$resourceGroupIdentifier] ?? null;
    }

    public function setMemberResourceIdentifiers(
        string $resourceClass,
        string $resourceGroupIdentifier,
        array $memberResourceIdentifiers
    ): void {
        $this->resourceClassesToResourceGroupIdentifiersToMemberResourceIdentifiersMap[
            $resourceClass][$resourceGroupIdentifier] = $memberResourceIdentifiers;
    }
}
