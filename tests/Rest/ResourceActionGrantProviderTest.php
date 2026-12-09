<?php

declare(strict_types=1);

namespace Dbp\Relay\AuthorizationBundle\Tests\Rest;

use Dbp\Relay\AuthorizationBundle\Authorization\AuthorizationService;
use Dbp\Relay\AuthorizationBundle\Entity\ResourceActionGrant;
use Dbp\Relay\AuthorizationBundle\Enums\ResourceType;
use Dbp\Relay\AuthorizationBundle\Rest\Common;
use Dbp\Relay\AuthorizationBundle\Rest\ResourceActionGrantProvider;
use Dbp\Relay\AuthorizationBundle\Tests\AbstractAuthorizationServiceTestCase;
use Dbp\Relay\AuthorizationBundle\Tests\TestResources;
use Dbp\Relay\CoreBundle\Exception\ApiError;
use Dbp\Relay\CoreBundle\TestUtils\DataProviderTester;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

class ResourceActionGrantProviderTest extends AbstractAuthorizationServiceTestCase
{
    private DataProviderTester $resourceActionGrantProviderTester;

    protected function setUp(): void
    {
        parent::setUp();

        $resourceActionGrantProvider = new ResourceActionGrantProvider($this->authorizationService);
        $this->resourceActionGrantProviderTester = DataProviderTester::create($resourceActionGrantProvider, ResourceActionGrant::class);
    }

    public function testGetResourceActionGrantItem(): void
    {
        $resourceActionGrant = $this->addResourceAndOwnerGrantToTestDB();
        $resourceActionGrantItem = $this->resourceActionGrantProviderTester->getItem(
            $resourceActionGrant->getIdentifier());

        $this->assertEquals($resourceActionGrant->getIdentifier(), $resourceActionGrantItem->getIdentifier());
        $this->assertEquals($resourceActionGrant->getAuthorizationResource()->getIdentifier(), $resourceActionGrantItem->getAuthorizationResource()->getIdentifier());
        $this->assertEquals($resourceActionGrant->getResourceClass(), $resourceActionGrantItem->getResourceClass());
        $this->assertEquals($resourceActionGrant->getResourceIdentifier(), $resourceActionGrantItem->getResourceIdentifier());
        $this->assertEquals($resourceActionGrant->getResourceType(), $resourceActionGrantItem->getResourceType());
        $this->assertEquals($resourceActionGrant->getAction(), $resourceActionGrantItem->getAction());
        $this->assertEquals($resourceActionGrant->getRole(), $resourceActionGrantItem->getRole());
        $this->assertEquals($resourceActionGrant->getUserIdentifier(), $resourceActionGrantItem->getUserIdentifier());
        $this->assertIsPermutationOf(
            $resourceActionGrant->getGrantedActions(),
            ['create_grants', 'delete']
        );
    }

    public function testGetSharedResourceActionGrantItemAsParentGrantHolder(): void
    {
        $resource = $this->addResourceToTestDB(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE);
        $resourceActionGrantUserReadShareable = $this->addResourceActionGrantToTestDB(
            $resource,
            action: TestResources::READ_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER,
            shareable: true);
        $resourceActionGrantShared = $this->addResourceActionGrantToTestDB(
            $resource,
            action: TestResources::READ_ACTION,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER,
            shareOf: $resourceActionGrantUserReadShareable);

        $resourceActionGrantItemShared = $this->resourceActionGrantProviderTester->getItem(
            $resourceActionGrantShared->getIdentifier());

        $this->assertEquals($resourceActionGrantShared->getIdentifier(), $resourceActionGrantItemShared->getIdentifier());
        $this->assertEquals($resourceActionGrantShared->getAuthorizationResource()->getIdentifier(), $resourceActionGrantItemShared->getAuthorizationResource()->getIdentifier());
        $this->assertEquals($resourceActionGrantShared->getResourceClass(), $resourceActionGrantItemShared->getResourceClass());
        $this->assertEquals($resourceActionGrantShared->getResourceIdentifier(), $resourceActionGrantItemShared->getResourceIdentifier());
        $this->assertEquals($resourceActionGrantShared->getResourceType(), $resourceActionGrantItemShared->getResourceType());
        $this->assertEquals($resourceActionGrantShared->getAction(), $resourceActionGrantItemShared->getAction());
        $this->assertEquals($resourceActionGrantShared->getRole(), $resourceActionGrantItemShared->getRole());
        $this->assertEquals($resourceActionGrantShared->getUserIdentifier(), $resourceActionGrantItemShared->getUserIdentifier());
        $this->assertIsPermutationOf(
            $resourceActionGrantItemShared->getGrantedActions(),
            ['delete']
        );
        $this->assertSame(
            $resourceActionGrantUserReadShareable->getIdentifier(),
            $resourceActionGrantItemShared->getShareOf()->getIdentifier()
        );
    }

    public function testGetResourceActionGrantItemOfOtherHolderAsOwner(): void
    {
        $resource = $this->addResourceToTestDB(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE);
        $this->addResourceActionGrantToTestDB(
            $resource,
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER);

        $resourceActionGrant = $this->addResourceActionGrantToTestDB(
            $resource,
            action: TestResources::READ_ACTION,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER);

        $resourceActionGrantItem = $this->resourceActionGrantProviderTester->getItem(
            $resourceActionGrant->getIdentifier());

        $this->assertEquals($resourceActionGrant->getIdentifier(), $resourceActionGrantItem->getIdentifier());
        $this->assertEquals($resourceActionGrant->getAuthorizationResource()->getIdentifier(), $resourceActionGrantItem->getAuthorizationResource()->getIdentifier());
        $this->assertEquals($resourceActionGrant->getResourceClass(), $resourceActionGrantItem->getResourceClass());
        $this->assertEquals($resourceActionGrant->getResourceIdentifier(), $resourceActionGrantItem->getResourceIdentifier());
        $this->assertEquals($resourceActionGrant->getResourceType(), $resourceActionGrantItem->getResourceType());
        $this->assertEquals($resourceActionGrant->getAction(), $resourceActionGrantItem->getAction());
        $this->assertEquals($resourceActionGrant->getRole(), $resourceActionGrantItem->getRole());
        $this->assertEquals($resourceActionGrant->getUserIdentifier(), $resourceActionGrantItem->getUserIdentifier());
        $this->assertIsPermutationOf(
            $resourceActionGrant->getGrantedActions(),
            ['create_grants', 'delete']
        );
    }

    public function testGetResourceActionGrantItemOfOtherHolderAsOwnerWithGroupResource(): void
    {
        $resource = $this->addResourceToTestDB(self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_GROUP_IDENTIFIER, ResourceType::RESOURCE_GROUP);
        $this->addResourceActionGrantToTestDB($resource, action: AuthorizationService::OWN_ACTION, userIdentifier: self::CURRENT_USER_IDENTIFIER);

        $resourceActionGrant = $this->addResourceActionGrantToTestDB($resource, action: TestResources::READ_ACTION, userIdentifier: self::ANOTHER_USER_IDENTIFIER);

        $resourceActionGrantItem = $this->resourceActionGrantProviderTester->getItem(
            $resourceActionGrant->getIdentifier());

        $this->assertEquals($resourceActionGrant->getIdentifier(), $resourceActionGrantItem->getIdentifier());
        $this->assertEquals($resourceActionGrant->getAuthorizationResource()->getIdentifier(), $resourceActionGrantItem->getAuthorizationResource()->getIdentifier());
        $this->assertEquals($resourceActionGrant->getResourceClass(), $resourceActionGrantItem->getResourceClass());
        $this->assertEquals($resourceActionGrant->getResourceIdentifier(), $resourceActionGrantItem->getResourceIdentifier());
        $this->assertEquals($resourceActionGrant->getResourceType(), $resourceActionGrantItem->getResourceType());
        $this->assertEquals($resourceActionGrant->getAction(), $resourceActionGrantItem->getAction());
        $this->assertEquals($resourceActionGrant->getRole(), $resourceActionGrantItem->getRole());
        $this->assertEquals($resourceActionGrant->getUserIdentifier(), $resourceActionGrantItem->getUserIdentifier());
        $this->assertIsPermutationOf(
            $resourceActionGrant->getGrantedActions(),
            ['create_grants', 'delete']
        );
    }

    public function testGetResourceActionGrantItemWithDynamicGroupEverybodyWithManageRights(): void
    {
        $resourceActionGrant = $this->addResourceAndOwnerGrantToTestDB();
        $readGrant = $this->addResourceActionGrantToTestDB($resourceActionGrant->getAuthorizationResource(),
            action: TestResources::READ_ACTION,
            dynamicUserGroupIdentifier: 'everybody'
        );

        $readGrantItem = $this->resourceActionGrantProviderTester->getItem(
            $readGrant->getIdentifier());
        $this->assertEquals($readGrant->getIdentifier(), $readGrantItem->getIdentifier());
        $this->assertEquals($readGrant->getAuthorizationResource()->getIdentifier(), $readGrantItem->getAuthorizationResource()->getIdentifier());
        $this->assertEquals(TestResources::READ_ACTION, $readGrantItem->getAction());
        $this->assertEquals('everybody', $readGrantItem->getDynamicUserGroupIdentifier());
        $this->assertIsPermutationOf(
            $readGrantItem->getGrantedActions(),
            ['create_grants', 'delete']
        );
    }

    public function testGetResourceActionGrantItemWithDynamicGroupEverybodyWithoutManageRights(): void
    {
        $resourceActionGrant = $this->addResourceAndOwnerGrantToTestDB();
        $readGrant = $this->addResourceActionGrantToTestDB($resourceActionGrant->getAuthorizationResource(), TestResources::READ_ACTION, dynamicUserGroupIdentifier: 'everybody');

        $this->login(self::ANOTHER_USER_IDENTIFIER);
        $readGrantItem = $this->resourceActionGrantProviderTester->getItem(
            $readGrant->getIdentifier());
        $this->assertEquals($readGrant->getIdentifier(), $readGrantItem->getIdentifier());
        $this->assertEquals($readGrant->getAuthorizationResource()->getIdentifier(), $readGrantItem->getAuthorizationResource()->getIdentifier());
        $this->assertEquals(TestResources::READ_ACTION, $readGrantItem->getAction());
        $this->assertEquals('everybody', $readGrantItem->getDynamicUserGroupIdentifier());
        $this->assertIsPermutationOf($readGrantItem->getGrantedActions(), []);
    }

    public function testGetResourceActionGrantItemNotFound(): void
    {
        try {
            $this->resourceActionGrantProviderTester->getItem(Uuid::v7()->toRfc4122());
            $this->fail('Expected exception not thrown');
        } catch (ApiError $exception) {
            $this->assertEquals(Response::HTTP_FORBIDDEN, $exception->getStatusCode());
        }
    }

    public function testGetResourceActionGrantItemForbidden(): void
    {
        // user doesn't have any grants for the resource, so they are not allowed to see the grant
        // throws 403 to avoid information disclosure about the existence of the grant
        $resourceActionGrant = $this->addResourceAndOwnerGrantToTestDB(self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER,
            self::CURRENT_USER_IDENTIFIER.'_2');

        try {
            $this->resourceActionGrantProviderTester->getItem($resourceActionGrant->getIdentifier());
            $this->fail('Expected exception not thrown');
        } catch (ApiError $exception) {
            $this->assertEquals(Response::HTTP_FORBIDDEN, $exception->getStatusCode());
        }
    }

    public function testGetResourceActionGrantCollectionErrorRequiredResourceClassMissing(): void
    {
        try {
            $this->resourceActionGrantProviderTester->getCollection();
            $this->fail('Expected exception not thrown');
        } catch (ApiError $exception) {
            $this->assertEquals(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        }
    }

    public function testGetResourceActionGrantCollection(): void
    {
        $resourceActionGrant = $this->addResourceAndOwnerGrantToTestDB();
        $resourceActionGrantCollection = $this->resourceActionGrantProviderTester->getCollection([
            Common::RESOURCE_CLASS_QUERY_PARAMETER => self::TEST_RESOURCE_CLASS,
        ]);

        $this->assertCount(1, $resourceActionGrantCollection);
        $resourceActionGrantItem = $resourceActionGrantCollection[0];
        $this->assertEquals($resourceActionGrant->getIdentifier(), $resourceActionGrantItem->getIdentifier());
        $this->assertEquals($resourceActionGrant->getResourceClass(), $resourceActionGrantItem->getResourceClass());
        $this->assertEquals($resourceActionGrant->getResourceIdentifier(), $resourceActionGrantItem->getResourceIdentifier());
        $this->assertEquals($resourceActionGrant->getAction(), $resourceActionGrantItem->getAction());
        $this->assertEquals($resourceActionGrant->getUserIdentifier(), $resourceActionGrantItem->getUserIdentifier());
        $this->assertIsPermutationOf(
            ['create_grants', 'delete'],
            $resourceActionGrantItem->getGrantedActions()
        );
    }

    public function testGetResourceActionGrantCollection2(): void
    {
        $resourceActionGrant = $this->addResourceAndOwnerGrantToTestDB();
        $this->addResourceAndOwnerGrantToTestDB(self::TEST_RESOURCE_CLASS, 'resourceIdentifier_2',
            'userIdentifier_2');
        $resourceActionGrantCollection = $this->resourceActionGrantProviderTester->getCollection([
            Common::RESOURCE_CLASS_QUERY_PARAMETER => self::TEST_RESOURCE_CLASS,
        ]);

        $this->assertCount(1, $resourceActionGrantCollection);
        $this->assertEquals($resourceActionGrant->getIdentifier(), $resourceActionGrantCollection[0]->getIdentifier());
    }

    public function testGetResourceActionGrantCollection3(): void
    {
        // expecting:
        // * all grants of resources that the current user (self::CURRENT_USER_IDENTIFIER) is manager of and the
        // * grants of the user (self::CURRENT_USER_IDENTIFIER) of other resources
        $resourceActionGrant1 = $this->addResourceAndOwnerGrantToTestDB();
        $resourceActionGrant2 = $this->addResourceAndOwnerGrantToTestDB(self::TEST_RESOURCE_CLASS, 'resourceIdentifier_2',
            'userIdentifier_2');
        $resourceActionGrant3 = $this->addGrant($resourceActionGrant2->getAuthorizationResource(),
            TestResources::READ_ACTION, self::CURRENT_USER_IDENTIFIER);

        $resourceActionGrantCollection = $this->resourceActionGrantProviderTester->getCollection([
            Common::RESOURCE_CLASS_QUERY_PARAMETER => self::TEST_RESOURCE_CLASS,
        ]);

        $this->assertCount(2, $resourceActionGrantCollection);
        $this->assertCount(1, $this->selectWhere($resourceActionGrantCollection,
            function (ResourceActionGrant $resourceActionGrant) use ($resourceActionGrant1) {
                return $resourceActionGrant->getIdentifier() === $resourceActionGrant1->getIdentifier()
                    && $this->isPermutationOf(
                        $resourceActionGrant->getGrantedActions(),
                        ['create_grants', 'delete']
                    );
            }));
        $this->assertCount(1, $this->selectWhere($resourceActionGrantCollection,
            function (ResourceActionGrant $resourceActionGrant) use ($resourceActionGrant3) {
                return $resourceActionGrant->getIdentifier() === $resourceActionGrant3->getIdentifier()
                    && $this->isPermutationOf(
                        $resourceActionGrant->getGrantedActions(),
                        []
                    );
            }));
    }

    public function testGetResourceActionGrantCollection4(): void
    {
        // expecting:
        // * all grants of resources that the current user (self::CURRENT_USER_IDENTIFIER) is manager of and the
        // * grants of the user (self::CURRENT_USER_IDENTIFIER) of other resources
        $resource1Manage = $this->addResourceAndOwnerGrantToTestDB();
        $resource1Read = $this->addGrant($resource1Manage->getAuthorizationResource(),
            TestResources::READ_ACTION, 'userIdentifier_2');
        $resource2Manage = $this->addResourceAndOwnerGrantToTestDB(self::TEST_RESOURCE_CLASS, 'resourceIdentifier_2',
            'userIdentifier_2');
        $resource2Read = $this->addGrant($resource2Manage->getAuthorizationResource(),
            TestResources::READ_ACTION, self::CURRENT_USER_IDENTIFIER);

        $resourceActionGrantCollection = $this->resourceActionGrantProviderTester->getCollection([
            Common::RESOURCE_CLASS_QUERY_PARAMETER => self::TEST_RESOURCE_CLASS,
        ]);

        $this->assertCount(3, $resourceActionGrantCollection);
        $this->assertCount(1, $this->selectWhere($resourceActionGrantCollection,
            function (ResourceActionGrant $resourceActionGrant) use ($resource1Manage) {
                return $resourceActionGrant->getIdentifier() === $resource1Manage->getIdentifier()
                    && $this->isPermutationOf(
                        $resourceActionGrant->getGrantedActions(),
                        ['create_grants', 'delete']
                    );
            }));
        $this->assertCount(1, $this->selectWhere($resourceActionGrantCollection,
            function (ResourceActionGrant $resourceActionGrant) use ($resource1Read) {
                return $resourceActionGrant->getIdentifier() === $resource1Read->getIdentifier()
                    && $this->isPermutationOf(
                        $resourceActionGrant->getGrantedActions(),
                        ['create_grants', 'delete']
                    );
            }));
        $this->assertCount(1, $this->selectWhere($resourceActionGrantCollection,
            function (ResourceActionGrant $resourceActionGrant) use ($resource2Read) {
                return $resourceActionGrant->getIdentifier() === $resource2Read->getIdentifier()
                    && $this->isPermutationOf(
                        $resourceActionGrant->getGrantedActions(),
                        []
                    );
            }));

        // test pagination
        $resourceActionGrantPage1 = $this->resourceActionGrantProviderTester->getCollection([
            Common::RESOURCE_CLASS_QUERY_PARAMETER => self::TEST_RESOURCE_CLASS,
            'page' => 1,
            'perPage' => 2,
        ]);
        $this->assertCount(2, $resourceActionGrantPage1);

        $resourceActionGrantPage2 = $this->resourceActionGrantProviderTester->getCollection([
            Common::RESOURCE_CLASS_QUERY_PARAMETER => self::TEST_RESOURCE_CLASS,
            'page' => 2,
            'perPage' => 2,
        ]);
        $this->assertCount(1, $resourceActionGrantPage2);

        $resourceActionGrantCollection = array_merge($resourceActionGrantPage1, $resourceActionGrantPage2);
        $this->assertCount(3, $resourceActionGrantCollection);
        $this->assertCount(1, $this->selectWhere($resourceActionGrantCollection,
            function (ResourceActionGrant $resourceActionGrant) use ($resource1Manage) {
                return $resourceActionGrant->getIdentifier() === $resource1Manage->getIdentifier()
                    && $this->isPermutationOf(
                        $resourceActionGrant->getGrantedActions(),
                        ['create_grants', 'delete']
                    );
            }));
        $this->assertCount(1, $this->selectWhere($resourceActionGrantCollection,
            function (ResourceActionGrant $resourceActionGrant) use ($resource1Read) {
                return $resourceActionGrant->getIdentifier() === $resource1Read->getIdentifier()
                    && $this->isPermutationOf(
                        $resourceActionGrant->getGrantedActions(), ['create_grants', 'delete']
                    );
            }));
        $this->assertCount(1, $this->selectWhere($resourceActionGrantCollection,
            function (ResourceActionGrant $resourceActionGrant) use ($resource2Read) {
                return $resourceActionGrant->getIdentifier() === $resource2Read->getIdentifier()
                    && $this->isPermutationOf(
                        $resourceActionGrant->getGrantedActions(),
                        []
                    );
            }));
    }

    public function testGetSharedResourceActionGrantCollectionAsParentGrantHolder(): void
    {
        $resource = $this->addResourceToTestDB(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE);
        $resourceActionGrantUserReadShareable = $this->addResourceActionGrantToTestDB(
            $resource,
            action: TestResources::READ_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER,
            shareable: true);
        $resourceActionGrantUserReadShared = $this->addResourceActionGrantToTestDB(
            $resource,
            action: TestResources::READ_ACTION,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER,
            shareOf: $resourceActionGrantUserReadShareable);

        $resourceActionGrantOtherUserRead = $this->addResourceActionGrantToTestDB(
            $resource,
            action: TestResources::READ_ACTION,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER);

        $resourceActionGrantCollection = $this->resourceActionGrantProviderTester->getCollection([
            Common::RESOURCE_CLASS_QUERY_PARAMETER => self::TEST_RESOURCE_CLASS,
        ]);

        $this->assertCount(2, $resourceActionGrantCollection);
        $this->assertContainsResource($resourceActionGrantUserReadShareable, $resourceActionGrantCollection);
        $this->assertContainsResource($resourceActionGrantUserReadShared, $resourceActionGrantCollection);
        $this->assertFalse($this->containsResource($resourceActionGrantCollection, $resourceActionGrantOtherUserRead), 'resource array does contain given resource');

        $matchItemShareable = $this->selectWhere($resourceActionGrantCollection,
            function (ResourceActionGrant $resourceActionGrant) use ($resourceActionGrantUserReadShareable) {
                return $resourceActionGrant->getIdentifier() === $resourceActionGrantUserReadShareable->getIdentifier();
            });
        $this->assertCount(1, $matchItemShareable);
        $resourceActionGrantItemShareable = $matchItemShareable[0];
        $this->assertEquals($resourceActionGrantUserReadShareable->getIdentifier(), $resourceActionGrantItemShareable->getIdentifier());
        $this->assertEquals($resourceActionGrantUserReadShareable->getResourceClass(), $resourceActionGrantItemShareable->getResourceClass());
        $this->assertEquals($resourceActionGrantUserReadShareable->getResourceIdentifier(), $resourceActionGrantItemShareable->getResourceIdentifier());
        $this->assertEquals($resourceActionGrantUserReadShareable->getAction(), $resourceActionGrantItemShareable->getAction());
        $this->assertEquals($resourceActionGrantUserReadShareable->getUserIdentifier(), $resourceActionGrantItemShareable->getUserIdentifier());
        $this->assertIsPermutationOf(
            ['share'],
            $resourceActionGrantItemShareable->getGrantedActions()
        );

        $matchItemShared = $this->selectWhere($resourceActionGrantCollection,
            function (ResourceActionGrant $resourceActionGrant) use ($resourceActionGrantUserReadShared) {
                return $resourceActionGrant->getIdentifier() === $resourceActionGrantUserReadShared->getIdentifier();
            });
        $this->assertCount(1, $matchItemShared);
        $resourceActionGrantItemShared = $matchItemShared[0];
        $this->assertEquals($resourceActionGrantUserReadShared->getIdentifier(), $resourceActionGrantItemShared->getIdentifier());
        $this->assertEquals($resourceActionGrantUserReadShared->getResourceClass(), $resourceActionGrantItemShared->getResourceClass());
        $this->assertEquals($resourceActionGrantUserReadShared->getResourceIdentifier(), $resourceActionGrantItemShared->getResourceIdentifier());
        $this->assertEquals($resourceActionGrantUserReadShared->getAction(), $resourceActionGrantItemShared->getAction());
        $this->assertEquals($resourceActionGrantUserReadShared->getUserIdentifier(), $resourceActionGrantItemShared->getUserIdentifier());
        $this->assertSame(
            $resourceActionGrantUserReadShareable->getIdentifier(),
            $resourceActionGrantItemShared->getShareOf()->getIdentifier()
        );
        $this->assertIsPermutationOf(
            ['delete'],
            $resourceActionGrantItemShared->getGrantedActions()
        );
    }

    public function testGetResourceActionGrantCollectionWithFilters(): void
    {
        $resource1Own = $this->addResourceAndOwnerGrantToTestDB(
            self::TEST_RESOURCE_CLASS,
            'resourceIdentifier',
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );
        $resource1Read = $this->addGrant(
            $resource1Own->getAuthorizationResource(),
            action: TestResources::READ_ACTION,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER);

        $resource2Own = $this->addResourceAndOwnerGrantToTestDB(
            self::TEST_RESOURCE_CLASS_2,
            'resourceIdentifier_2',
            userIdentifier: self::ANOTHER_USER_IDENTIFIER
        );
        $resource2Update = $this->addGrant(
            $resource2Own->getAuthorizationResource(),
            action: TestResources::UPDATE_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER);

        $resourceCollection = $this->addResourceAndOwnerGrantToTestDB(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER
        );
        $resourceCollectionCreate = $this->addGrant($resourceCollection->getAuthorizationResource(),
            TestResources::CREATE_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER);

        $resourceActionGrantCollection = $this->resourceActionGrantProviderTester->getCollection([
            Common::RESOURCE_CLASS_QUERY_PARAMETER => self::TEST_RESOURCE_CLASS,
        ]);

        $this->assertCount(3, $resourceActionGrantCollection);
        $this->assertContainsResource($resource1Own, $resourceActionGrantCollection);
        $this->assertContainsResource($resource1Read, $resourceActionGrantCollection);
        $this->assertContainsResource($resourceCollectionCreate, $resourceActionGrantCollection);

        $resourceActionGrantCollection = $this->resourceActionGrantProviderTester->getCollection([
            Common::RESOURCE_CLASS_QUERY_PARAMETER => self::TEST_RESOURCE_CLASS_2,
        ]);

        $this->assertCount(1, $resourceActionGrantCollection);
        $this->assertContainsResource($resource2Update, $resourceActionGrantCollection);

        // --------------------------------------------------------------------
        // test pagination:
        $resourceActionGrantPage1 = $this->resourceActionGrantProviderTester->getCollection([
            Common::RESOURCE_CLASS_QUERY_PARAMETER => self::TEST_RESOURCE_CLASS,
            'page' => 1,
            'perPage' => 2,
        ]);
        $this->assertCount(2, $resourceActionGrantPage1);

        $resourceActionGrantPage2 = $this->resourceActionGrantProviderTester->getCollection([
            Common::RESOURCE_CLASS_QUERY_PARAMETER => self::TEST_RESOURCE_CLASS,
            'page' => 2,
            'perPage' => 2,
        ]);
        $this->assertCount(1, $resourceActionGrantPage2);

        $resourceActionGrantCollection = array_merge($resourceActionGrantPage1, $resourceActionGrantPage2);
        $this->assertCount(3, $resourceActionGrantCollection);
        $this->assertContainsResource($resource1Own, $resourceActionGrantCollection);
        $this->assertContainsResource($resource1Read, $resourceActionGrantCollection);
        $this->assertContainsResource($resourceCollectionCreate, $resourceActionGrantCollection);
        // --------------------------------------------------------------------

        $resourceActionGrantCollection = $this->resourceActionGrantProviderTester->getCollection([
            Common::RESOURCE_CLASS_QUERY_PARAMETER => self::TEST_RESOURCE_CLASS_2,
        ]);
        $this->assertCount(1, $resourceActionGrantCollection);
        $this->assertContainsResource($resource2Update, $resourceActionGrantCollection);

        $resourceActionGrantCollection = $this->resourceActionGrantProviderTester->getCollection([
            Common::RESOURCE_CLASS_QUERY_PARAMETER => 'resourceClass_foo',
        ]);
        $this->assertCount(0, $resourceActionGrantCollection);

        $resourceActionGrantCollection = $this->resourceActionGrantProviderTester->getCollection([
            Common::RESOURCE_CLASS_QUERY_PARAMETER => self::TEST_RESOURCE_CLASS,
            'resourceIdentifier' => 'resourceIdentifier',
        ]);
        $this->assertCount(2, $resourceActionGrantCollection);
        $this->assertContainsResource($resource1Own, $resourceActionGrantCollection);
        $this->assertContainsResource($resource1Read, $resourceActionGrantCollection);

        // --------------------------------------------------------------------
        // test pagination:
        $resourceActionGrantPage1 = $this->resourceActionGrantProviderTester->getCollection([
            Common::RESOURCE_CLASS_QUERY_PARAMETER => self::TEST_RESOURCE_CLASS,
            'resourceIdentifier' => 'resourceIdentifier',
            'page' => 1,
            'perPage' => 1,
        ]);
        $this->assertCount(1, $resourceActionGrantPage1);

        $resourceActionGrantPage2 = $this->resourceActionGrantProviderTester->getCollection([
            Common::RESOURCE_CLASS_QUERY_PARAMETER => self::TEST_RESOURCE_CLASS,
            'resourceIdentifier' => 'resourceIdentifier',
            'page' => 2,
            'perPage' => 1,
        ]);
        $this->assertCount(1, $resourceActionGrantPage2);

        $resourceActionGrantCollection = array_merge($resourceActionGrantPage1, $resourceActionGrantPage2);
        $this->assertContainsResource($resource1Own, $resourceActionGrantCollection);
        $this->assertContainsResource($resource1Read, $resourceActionGrantCollection);
        // --------------------------------------------------------------------

        $resourceActionGrantCollection = $this->resourceActionGrantProviderTester->getCollection([
            Common::RESOURCE_CLASS_QUERY_PARAMETER => self::TEST_RESOURCE_CLASS,
            'resourceIdentifier' => 'null',
        ]);
        $this->assertCount(1, $resourceActionGrantCollection);
        $this->assertContainsResource($resourceCollectionCreate, $resourceActionGrantCollection);

        $resourceActionGrantCollection = $this->resourceActionGrantProviderTester->getCollection([
            Common::RESOURCE_CLASS_QUERY_PARAMETER => self::TEST_RESOURCE_CLASS,
            'resourceIdentifier' => 'resourceIdentifier_foo',
        ]);
        $this->assertCount(0, $resourceActionGrantCollection);
    }
}
