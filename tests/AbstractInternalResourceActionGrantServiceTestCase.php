<?php

declare(strict_types=1);

namespace Dbp\Relay\AuthorizationBundle\Tests;

use Dbp\Relay\AuthorizationBundle\API\ResourceActionGrantService;
use Dbp\Relay\AuthorizationBundle\Authorization\AuthorizationService;
use Dbp\Relay\AuthorizationBundle\Entity\AvailableResourceClassAction;
use Dbp\Relay\AuthorizationBundle\Entity\ResourceActionGrant;
use Dbp\Relay\AuthorizationBundle\Entity\Role;
use Dbp\Relay\AuthorizationBundle\Enums\ResourceType;
use Dbp\Relay\AuthorizationBundle\Service\InternalResourceActionGrantService;
use Dbp\Relay\AuthorizationBundle\Tests\EventSubscriber\TestResolvingDynamicResourceGroupRequestedEventSubscriber;
use Dbp\Relay\AuthorizationBundle\Tests\EventSubscriber\TestResourceActionGrantAddedEventSubscriber;
use Dbp\Relay\AuthorizationBundle\TestUtils\TestEntityManager;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Uid\Uuid;

abstract class AbstractInternalResourceActionGrantServiceTestCase extends KernelTestCase
{
    protected const CURRENT_USER_IDENTIFIER = 'userIdentifier';
    protected const ANOTHER_USER_IDENTIFIER = 'anotherUserIdentifier';

    protected const TEST_RESOURCE_CLASS = TestResources::TEST_RESOURCE_CLASS;
    protected const TEST_RESOURCE_CLASS_2 = TestResources::TEST_RESOURCE_CLASS_2;
    protected const TEST_RESOURCE_CLASS_3 = TestResources::TEST_RESOURCE_CLASS_3;

    protected const TEST_RESOURCE_IDENTIFIER = 'resourceIdentifier';
    protected const TEST_RESOURCE_GROUP_IDENTIFIER = 'resourceGroupIdentifier';
    protected const TEST_DYNAMIC_RESOURCE_GROUP_IDENTIFIER = 'dynamicResourceGroupIdentifier';
    protected const TEST_RESOURCE_IDENTIFIER_2 = 'resourceIdentifier_2';

    protected ?TestEntityManager $testEntityManager = null;
    protected InternalResourceActionGrantService $internalResourceActionGrantService;
    protected EventDispatcher $eventDispatcher;
    protected ?TestResourceActionGrantAddedEventSubscriber $testResourceActionGrantAddedEventSubscriber = null;
    protected ?TestResolvingDynamicResourceGroupRequestedEventSubscriber $testResolvingDynamicResourceGroupRequestedEventSubscriber = null;

    protected static function printResourceActionGrants(array $rags): void
    {
        foreach ($rags as $rag) {
            echo (string) $rag."\n";
        }
    }

    protected static function getAvailableResourceClassActions(string $resourceClass, string $resourceIdentifier): array
    {
        $resourceClassActions = [];
        $isResourceItem = AvailableResourceClassAction::getActionTypeForResourceIdentifier($resourceIdentifier) === AvailableResourceClassAction::ITEM_ACTION_TYPE;

        switch ($resourceClass) {
            case AuthorizationService::GROUP_RESOURCE_CLASS:
                $resourceClassActions = $isResourceItem ?
                    AuthorizationService::GROUP_ITEM_ACTIONS : AuthorizationService::GROUP_COLLECTION_ACTIONS;
                break;
            case TestResources::TEST_RESOURCE_CLASS:
                $resourceClassActions = $isResourceItem ?
                    TestResources::TEST_RESOURCE_ITEM_ACTIONS : TestResources::TEST_RESOURCE_COLLECTION_ACTIONS;
                break;
            case TestResources::TEST_RESOURCE_CLASS_2:
                $resourceClassActions = $isResourceItem ?
                    TestResources::TEST_RESOURCE_2_ITEM_ACTIONS : TestResources::TEST_RESOURCE_2_COLLECTION_ACTIONS;
                break;
            case TestResources::TEST_RESOURCE_CLASS_3:
                $resourceClassActions = $isResourceItem ?
                    TestResources::TEST_RESOURCE_3_ITEM_ACTIONS : TestResources::TEST_RESOURCE_3_COLLECTION_ACTIONS;
                break;
        }

        $resourceClassActions = array_keys($resourceClassActions);
        if ([] !== $resourceClassActions) {
            $resourceClassActions[] = ResourceActionGrantService::OWN_ACTION;
        }

        return $resourceClassActions;
    }

    protected function setUp(): void
    {
        // allow in-memory database data re-use when calling setUp multiple times
        if ($this->testEntityManager === null) {
            $this->testEntityManager = new TestEntityManager(self::bootKernel()->getContainer());
        }

        $this->eventDispatcher = new EventDispatcher();

        $this->testResourceActionGrantAddedEventSubscriber = new TestResourceActionGrantAddedEventSubscriber();
        $this->eventDispatcher->addSubscriber($this->testResourceActionGrantAddedEventSubscriber);

        $this->testResolvingDynamicResourceGroupRequestedEventSubscriber =
            new TestResolvingDynamicResourceGroupRequestedEventSubscriber();
        $this->eventDispatcher->addSubscriber($this->testResolvingDynamicResourceGroupRequestedEventSubscriber);

        $this->internalResourceActionGrantService = new InternalResourceActionGrantService(
            $this->testEntityManager->getEntityManager(), $this->eventDispatcher);
        $this->internalResourceActionGrantService->setLogger(new NullLogger());
    }

    protected function tearDown(): void
    {
        $this->testEntityManager = null;
    }

    protected function clearCaches(): void
    {
        $this->internalResourceActionGrantService->reset();
    }

    protected function addRoleReader(
        string $resourceClass = TestResources::TEST_RESOURCE_CLASS,
    ): Role {
        return $this->internalResourceActionGrantService->addOrUpdateRole(
            ['en' => 'Reader', 'de' => 'Leser'],
            [
                ResourceActionGrantService::createRoleAction(
                    $resourceClass,
                    TestResources::READ_ACTION,
                ),
            ]
        );
    }

    protected function addRoleEditor(
        string $resourceClass = TestResources::TEST_RESOURCE_CLASS,
    ): Role {
        return $this->internalResourceActionGrantService->addOrUpdateRole(
            ['en' => 'Editor', 'de' => 'Editor'],
            [
                ResourceActionGrantService::createRoleAction(
                    $resourceClass,
                    TestResources::READ_ACTION,
                ),
                ResourceActionGrantService::createRoleAction(
                    $resourceClass,
                    TestResources::UPDATE_ACTION,
                ),
            ]
        );
    }

    protected function selectWhere(array $results, callable $where, bool $passInKeyToo = false): array
    {
        return array_values(
            array_filter($results, $where, $passInKeyToo ? ARRAY_FILTER_USE_BOTH : 0)
        );
    }

    protected function containsResource(array $resources, mixed $resource): bool
    {
        foreach ($resources as $res) {
            if ($resource->getIdentifier() === $res->getIdentifier()) {
                return true;
            }
        }

        return false;
    }

    protected function assertContainsResource(mixed $resource, array $resources): void
    {
        $this->assertTrue($this->containsResource($resources, $resource), 'resource array does not contain given resource');
    }

    protected function assertContainsResourceWhere(array $resources, callable $criteria, ?string $message = null): void
    {
        $this->assertCount(
            1,
            $this->selectWhere($resources, $criteria),
            'resource array does not contain resource matching criteria. '.$message
        );
    }

    protected function assertIsPermutationOf(array $array1, array $array2): void
    {
        $isPermutation = $this->isPermutationOf($array1, $array2);
        if (false === $isPermutation) {
            $missing = array_diff($array1, $array2);
            $wronglyPresent = array_diff($array2, $array1);
            $message = 'Arrays are not permutations of each other.';
            if (!empty($missing)) {
                $message .= ' Missing elements: '.implode(', ', $missing).'.';
            }
            if (!empty($wronglyPresent)) {
                $message .= ' Wrongly present elements: '.implode(', ', $wronglyPresent).'.';
            }
            $this->fail($message);
        }
        $this->assertTrue(true);
    }

    protected function isPermutationOf(array $array1, array $array2): bool
    {
        return count($array1) === count($array2)
            && count($array1) === count(array_intersect($array1, $array2));
    }

    protected function assertContainsResourceActionGrant(array $rags, ResourceActionGrant $ragExpected,
        ?array $grantedActionsExpected = null): void
    {
        $this->assertCount(1, $this->selectWhere($rags,
            function (ResourceActionGrant $rag) use ($ragExpected, $grantedActionsExpected) {
                return $rag->getIdentifier() === $ragExpected->getIdentifier()
                    && $rag->getInheritedFromIdentifier() === $ragExpected->getInheritedFromIdentifier()
                    && $rag->getResourceClass() === $ragExpected->getResourceClass()
                    && $rag->getResourceIdentifier() === $ragExpected->getResourceIdentifier()
                    && $rag->getResourceType() === $ragExpected->getResourceType()
                    && $rag->getAction() === $ragExpected->getAction()
                    && $rag->getRole() === $ragExpected->getRole()
                    && $rag->getUserIdentifier() === $ragExpected->getUserIdentifier()
                    && $rag->getUserGroup() === $ragExpected->getUserGroup()
                    && $rag->getDynamicUserGroupIdentifier() === $ragExpected->getDynamicUserGroupIdentifier()
                    && $rag->getCreatorId() === $ragExpected->getCreatorId()
                    && $rag->getShareable() === $ragExpected->getShareable()
                    && ($grantedActionsExpected === null
                        || $this->isPermutationOf($rag->getGrantedActions(), $grantedActionsExpected));
            }), (string) $ragExpected);
    }

    protected function assertContainsInheritedResourceActionGrant(
        array $rags,
        ResourceActionGrant $sourceRag,
        string $resourceIdentifier,
        ?array $grantedActionsExpected = null): void
    {
        $this->assertCount(1, $this->selectWhere($rags,
            function (ResourceActionGrant $rag) use ($sourceRag, $resourceIdentifier, $grantedActionsExpected): bool {
                return Uuid::isValid($rag->getIdentifier())
                    && $rag->getInheritedFromIdentifier() === $sourceRag->getIdentifier()
                    && $rag->getResourceClass() === $sourceRag->getResourceClass()
                    && $rag->getResourceIdentifier() === $resourceIdentifier
                    && $rag->getResourceType() === ResourceType::RESOURCE
                    && $rag->getAction() === $sourceRag->getAction()
                    && $rag->getRole() === $sourceRag->getRole()
                    && $rag->getUserIdentifier() === $sourceRag->getUserIdentifier()
                    && $rag->getUserGroup() === $sourceRag->getUserGroup()
                    && $rag->getDynamicUserGroupIdentifier() === $sourceRag->getDynamicUserGroupIdentifier()
                    && $rag->getCreatorId() === $sourceRag->getCreatorId()
                    && $rag->getShareable() === $sourceRag->getShareable()
                    && ($grantedActionsExpected === null
                        || $this->isPermutationOf($rag->getGrantedActions(), $grantedActionsExpected));
            }), (string) $sourceRag);
    }

    protected function assertIsValidUtcDateTimeString(string $dateTimeString): void
    {
        // we require ISO 8601 with the UTC “Zulu” designator (Z) and milliseconds,
        // e.g., 2026-07-29T08:22:24.000Z
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/',
            $dateTimeString
        );
    }
}
