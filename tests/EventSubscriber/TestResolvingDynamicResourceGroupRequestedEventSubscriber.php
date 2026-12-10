<?php

declare(strict_types=1);

namespace Dbp\Relay\AuthorizationBundle\Tests\EventSubscriber;

use Dbp\Relay\AuthorizationBundle\Event\GetDynamicResourceGroupMembersRequestedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class TestResolvingDynamicResourceGroupRequestedEventSubscriber implements EventSubscriberInterface
{
    private array $resourceClassesToResourceGroupIdentifiersToMemberResourceIdentifiersMap = [];

    public static function getSubscribedEvents(): array
    {
        return [
            GetDynamicResourceGroupMembersRequestedEvent::class => 'onResolvingDynamicResourceGroupRequestedEvent',
        ];
    }

    public function onResolvingDynamicResourceGroupRequestedEvent(
        GetDynamicResourceGroupMembersRequestedEvent $event
    ): void {
        foreach ($this->resourceClassesToResourceGroupIdentifiersToMemberResourceIdentifiersMap as $resourceClassQueryFilter => $dynamicResourceGroupIdentifierToMemberResourceIdentifiers) {
            if ($event->getResourceClassQueryFilter() !== null && $event->getResourceClassQueryFilter() !== $resourceClassQueryFilter) {
                continue;
            }
            foreach ($dynamicResourceGroupIdentifierToMemberResourceIdentifiers as $dynamicResourceGroupIdentifier => $memberResourceIdentifiers) {
                if ($event->getResourceIdentifierQueryFilter() !== null
                    && false === in_array($event->getResourceIdentifierQueryFilter(), $memberResourceIdentifiers, true)) {
                    $memberResourceIdentifiers = [];
                }
                $event->setDynamicResourceGroupMemberIdentifiers(
                    $resourceClassQueryFilter,
                    $dynamicResourceGroupIdentifier,
                    $memberResourceIdentifiers
                );
            }
        }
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
