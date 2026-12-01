<?php

declare(strict_types=1);

namespace Dbp\Relay\AuthorizationBundle\Tests\Authorization;

use Dbp\Relay\AuthorizationBundle\API\ResourceActionGrantService;
use Dbp\Relay\AuthorizationBundle\Authorization\AuthorizationService;
use Dbp\Relay\AuthorizationBundle\DependencyInjection\Configuration;
use Dbp\Relay\AuthorizationBundle\Entity\AvailableResourceClassAction;
use Dbp\Relay\AuthorizationBundle\Entity\GrantedActions;
use Dbp\Relay\AuthorizationBundle\Entity\ResourceActionGrant;
use Dbp\Relay\AuthorizationBundle\Entity\Role;
use Dbp\Relay\AuthorizationBundle\Entity\UserGroup;
use Dbp\Relay\AuthorizationBundle\Enums\ResourceType;
use Dbp\Relay\AuthorizationBundle\Service\InternalResourceActionGrantService;
use Dbp\Relay\AuthorizationBundle\Service\UserAttributeProvider;
use Dbp\Relay\AuthorizationBundle\Tests\AbstractAuthorizationServiceTestCase;
use Dbp\Relay\AuthorizationBundle\Tests\TestResources;
use Dbp\Relay\CoreBundle\Exception\ApiError;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

class AuthorizationServiceTest extends AbstractAuthorizationServiceTestCase
{
    protected function setUp(): void
    {
        if ($this->testConfig === null) {
            $this->testConfig = [];
            $this->testConfig[Configuration::RESOURCE_COLLECTION_OWNER_POLICIES] = [
                [
                    Configuration::RESOURCE_CLASS => self::TEST_RESOURCE_CLASS,
                    Configuration::POLICY => 'user.get("IS_TEST_RESOURCE_COLLECTION_OWNER")',
                ],
            ];
            $this->testConfig[Configuration::DYNAMIC_GROUPS] = [
                [
                    Configuration::IDENTIFIER => 'students',
                    Configuration::IS_CURRENT_USER_GROUP_MEMBER_EXPRESSION => 'user.get("IS_STUDENT")',
                ],
                [
                    Configuration::IDENTIFIER => 'employees',
                    Configuration::IS_CURRENT_USER_GROUP_MEMBER_EXPRESSION => 'user.get("IS_EMPLOYEE")',
                ],
            ];
        }

        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->testConfig = null;
    }

    public function testManageResourceCollectionPolicy(): void
    {
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertNull($grantedActions);

        $attributes = $this->getDefaultUserAttributes();
        $attributes['IS_TEST_RESOURCE_COLLECTION_OWNER'] = true;
        $this->login(self::CURRENT_USER_IDENTIFIER, $attributes);

        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf(
            self::getAvailableResourceClassActions(
                self::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER),
            $grantedActions->getActions()
        );

        $resourceActionGrants = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS);
        $this->assertCount(1, $resourceActionGrants);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $resourceActionGrants[0]->getResourceClass());
        $this->assertEquals(
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            $resourceActionGrants[0]->getResourceIdentifier()
        );
        $this->assertEquals(AuthorizationService::OWN_ACTION, $resourceActionGrants[0]->getAction());

        $resourceActionGrants = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER
        );
        $this->assertCount(1, $resourceActionGrants);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $resourceActionGrants[0]->getResourceClass());
        $this->assertEquals(
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            $resourceActionGrants[0]->getResourceIdentifier());
        $this->assertEquals(AuthorizationService::OWN_ACTION, $resourceActionGrants[0]->getAction());
    }

    public function testIsCurrentUserMemberOfDynamicGroup(): void
    {
        $this->assertTrue($this->authorizationService->isCurrentUserMemberOfDynamicGroup('everybody'));
        $this->assertFalse($this->authorizationService->isCurrentUserMemberOfDynamicGroup('students'));
        $this->assertFalse($this->authorizationService->isCurrentUserMemberOfDynamicGroup('employees'));

        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['IS_STUDENT'] = true;
        $this->login(self::CURRENT_USER_IDENTIFIER, $userAttributes);

        $this->assertTrue($this->authorizationService->isCurrentUserMemberOfDynamicGroup('everybody'));
        $this->assertTrue($this->authorizationService->isCurrentUserMemberOfDynamicGroup('students'));
        $this->assertFalse($this->authorizationService->isCurrentUserMemberOfDynamicGroup('employees'));

        $userAttributes['IS_EMPLOYEE'] = true;
        $this->login(self::CURRENT_USER_IDENTIFIER, $userAttributes);

        $this->assertTrue($this->authorizationService->isCurrentUserMemberOfDynamicGroup('everybody'));
        $this->assertTrue($this->authorizationService->isCurrentUserMemberOfDynamicGroup('students'));
        $this->assertTrue($this->authorizationService->isCurrentUserMemberOfDynamicGroup('employees'));

        try {
            $this->authorizationService->isCurrentUserMemberOfDynamicGroup('undefined_group');
            $this->fail('Expected RuntimeException to be thrown');
        } catch (\RuntimeException $runtimeException) {
            $this->assertEquals('Dynamic user group is undefined: undefined_group', $runtimeException->getMessage());
        }

        $this->testConfig = [
            Configuration::DYNAMIC_GROUPS => [
                [
                    Configuration::IDENTIFIER => 'invalid_expression',
                    Configuration::IS_CURRENT_USER_GROUP_MEMBER_EXPRESSION => 'user.oops("IS_STUDENT")',
                ],
            ],
        ];
        $this->setUp();

        try {
            $this->authorizationService->isCurrentUserMemberOfDynamicGroup('invalid_expression');
            $this->fail('Expected RuntimeException to be thrown');
        } catch (\RuntimeException $runtimeException) {
            $this->assertEquals('Error checking if current user is member of dynamic group: invalid_expression', $runtimeException->getMessage());
        }
    }

    public function testGetDynamicGroupsCurrentUserIsMemberOf(): void
    {
        $currentUsersDynamicGroups = $this->authorizationService->getDynamicGroupsCurrentUserIsMemberOf();
        $this->assertEquals(['everybody'], $currentUsersDynamicGroups);

        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['IS_TEST_RESOURCE_COLLECTION_OWNER'] = true;
        $this->login(self::CURRENT_USER_IDENTIFIER, $userAttributes);

        $currentUsersDynamicGroups = $this->authorizationService->getDynamicGroupsCurrentUserIsMemberOf();
        $this->assertIsPermutationOf(['everybody', '@resourceClass'], $currentUsersDynamicGroups);

        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['IS_STUDENT'] = true;
        $this->login(self::CURRENT_USER_IDENTIFIER, $userAttributes);

        $currentUsersDynamicGroups = $this->authorizationService->getDynamicGroupsCurrentUserIsMemberOf();
        $this->assertCount(2, $currentUsersDynamicGroups);
        $this->assertContains('students', $currentUsersDynamicGroups);
        $this->assertContains('everybody', $currentUsersDynamicGroups);

        $userAttributes['IS_EMPLOYEE'] = true;
        $this->login(self::CURRENT_USER_IDENTIFIER, $userAttributes);

        $currentUsersDynamicGroups = $this->authorizationService->getDynamicGroupsCurrentUserIsMemberOf();
        $this->assertCount(3, $currentUsersDynamicGroups);
        $this->assertContains('students', $currentUsersDynamicGroups);
        $this->assertContains('employees', $currentUsersDynamicGroups);
        $this->assertContains('everybody', $currentUsersDynamicGroups);
    }

    public function testAddResourceActionGrantByResourceClassAndIdentifier(): void
    {
        // resource item, user grant
        $resourceActionGrant = $this->authorizationService->addResourceActionGrantByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER,
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER,
        );
        $this->assertTrue(Uuid::isValid($resourceActionGrant->getIdentifier()));
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $resourceActionGrant->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $resourceActionGrant->getResourceIdentifier());
        $this->assertEquals(AuthorizationService::OWN_ACTION, $resourceActionGrant->getAction());
        $this->assertEquals(self::CURRENT_USER_IDENTIFIER, $resourceActionGrant->getUserIdentifier());
        $this->assertEquals(null, $resourceActionGrant->getUserGroup());
        $this->assertEquals(null, $resourceActionGrant->getDynamicUserGroupIdentifier());
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $resourceActionGrant->getAuthorizationResource()->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $resourceActionGrant->getAuthorizationResource()->getResourceIdentifier());
        $this->assertTrue(Uuid::isValid($resourceActionGrant->getAuthorizationResource()->getIdentifier()));

        $resourceActionGrantPersistence = $this->testEntityManager->getResourceActionGrantByIdentifier($resourceActionGrant->getIdentifier());

        $this->assertEquals($resourceActionGrant->getIdentifier(), $resourceActionGrantPersistence->getIdentifier());
        $this->assertEquals($resourceActionGrant->getResourceClass(), $resourceActionGrantPersistence->getResourceClass());
        $this->assertEquals($resourceActionGrant->getResourceIdentifier(), $resourceActionGrantPersistence->getResourceIdentifier());
        $this->assertEquals($resourceActionGrant->getAction(), $resourceActionGrantPersistence->getAction());
        $this->assertEquals($resourceActionGrant->getUserIdentifier(), $resourceActionGrantPersistence->getUserIdentifier());
        $this->assertEquals($resourceActionGrant->getUserGroup(), $resourceActionGrantPersistence->getUserGroup());
        $this->assertEquals($resourceActionGrant->getDynamicUserGroupIdentifier(), $resourceActionGrantPersistence->getDynamicUserGroupIdentifier());
        $this->assertEquals($resourceActionGrant->getAuthorizationResource()->getIdentifier(), $resourceActionGrantPersistence->getAuthorizationResource()->getIdentifier());
        $this->assertEquals($resourceActionGrant->getAuthorizationResource()->getResourceClass(), $resourceActionGrantPersistence->getAuthorizationResource()->getResourceClass());
        $this->assertEquals($resourceActionGrant->getAuthorizationResource()->getResourceIdentifier(), $resourceActionGrantPersistence->getAuthorizationResource()->getResourceIdentifier());

        $authorizationResource = $this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertEquals($authorizationResource->getIdentifier(), $resourceActionGrant->getAuthorizationResource()->getIdentifier());
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $authorizationResource->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $authorizationResource->getResourceIdentifier());

        // resource collection, dynamic group grant
        $resourceActionGrant = $this->authorizationService->addResourceActionGrantByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            action: AuthorizationService::OWN_ACTION,
            dynamicUserGroupIdentifier: 'everybody'
        );

        $this->assertTrue(Uuid::isValid($resourceActionGrant->getIdentifier()));
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $resourceActionGrant->getResourceClass());
        $this->assertEquals(
            InternalResourceActionGrantService::COLLECTION_RESOURCE_IDENTIFIER,
            $resourceActionGrant->getResourceIdentifier()
        );
        $this->assertEquals(AuthorizationService::OWN_ACTION, $resourceActionGrant->getAction());
        $this->assertEquals(null, $resourceActionGrant->getUserIdentifier());
        $this->assertEquals(null, $resourceActionGrant->getUserGroup());
        $this->assertEquals('everybody', $resourceActionGrant->getDynamicUserGroupIdentifier());
        $this->assertEquals(
            self::TEST_RESOURCE_CLASS,
            $resourceActionGrant->getAuthorizationResource()->getResourceClass()
        );
        $this->assertEquals(
            InternalResourceActionGrantService::COLLECTION_RESOURCE_IDENTIFIER,
            $resourceActionGrant->getAuthorizationResource()->getResourceIdentifier()
        );
        $this->assertTrue(Uuid::isValid($resourceActionGrant->getAuthorizationResource()->getIdentifier()));

        $resourceActionGrantPersistence = $this->testEntityManager->getResourceActionGrantByIdentifier($resourceActionGrant->getIdentifier());

        $this->assertEquals($resourceActionGrant->getIdentifier(), $resourceActionGrantPersistence->getIdentifier());
        $this->assertEquals($resourceActionGrant->getResourceClass(), $resourceActionGrantPersistence->getResourceClass());
        $this->assertEquals($resourceActionGrant->getResourceIdentifier(), $resourceActionGrantPersistence->getResourceIdentifier());
        $this->assertEquals($resourceActionGrant->getAction(), $resourceActionGrantPersistence->getAction());
        $this->assertEquals($resourceActionGrant->getUserIdentifier(), $resourceActionGrantPersistence->getUserIdentifier());
        $this->assertEquals($resourceActionGrant->getUserGroup(), $resourceActionGrantPersistence->getUserGroup());
        $this->assertEquals($resourceActionGrant->getDynamicUserGroupIdentifier(), $resourceActionGrantPersistence->getDynamicUserGroupIdentifier());
        $this->assertEquals($resourceActionGrant->getAuthorizationResource()->getIdentifier(), $resourceActionGrantPersistence->getAuthorizationResource()->getIdentifier());
        $this->assertEquals($resourceActionGrant->getAuthorizationResource()->getResourceClass(), $resourceActionGrantPersistence->getAuthorizationResource()->getResourceClass());
        $this->assertEquals($resourceActionGrant->getAuthorizationResource()->getResourceIdentifier(), $resourceActionGrantPersistence->getAuthorizationResource()->getResourceIdentifier());

        $authorizationResource = $this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS,
            InternalResourceActionGrantService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals($authorizationResource->getIdentifier(),
            $resourceActionGrant->getAuthorizationResource()->getIdentifier());
        $this->assertEquals(self::TEST_RESOURCE_CLASS,
            $authorizationResource->getResourceClass());
        $this->assertEquals(InternalResourceActionGrantService::COLLECTION_RESOURCE_IDENTIFIER,
            $authorizationResource->getResourceIdentifier());

        $userGroup = $this->testEntityManager->addUserGroup();
        $resourceActionGrant = $this->authorizationService->addResourceActionGrantByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS_2,
            self::TEST_RESOURCE_IDENTIFIER,
            action: TestResources::UPDATE_ACTION,
            userGroupIdentifier: $userGroup->getIdentifier()
        );

        $this->assertTrue(Uuid::isValid($resourceActionGrant->getIdentifier()));
        $this->assertEquals(self::TEST_RESOURCE_CLASS_2, $resourceActionGrant->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $resourceActionGrant->getResourceIdentifier());
        $this->assertEquals(TestResources::UPDATE_ACTION, $resourceActionGrant->getAction());
        $this->assertEquals(null, $resourceActionGrant->getUserIdentifier());
        $this->assertEquals($userGroup, $resourceActionGrant->getUserGroup());
        $this->assertEquals(null, $resourceActionGrant->getDynamicUserGroupIdentifier());
        $this->assertEquals(self::TEST_RESOURCE_CLASS_2, $resourceActionGrant->getAuthorizationResource()->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $resourceActionGrant->getAuthorizationResource()->getResourceIdentifier());
        $this->assertTrue(Uuid::isValid($resourceActionGrant->getAuthorizationResource()->getIdentifier()));

        $resourceActionGrantPersistence = $this->testEntityManager->getResourceActionGrantByIdentifier($resourceActionGrant->getIdentifier());

        $this->assertEquals($resourceActionGrant->getIdentifier(), $resourceActionGrantPersistence->getIdentifier());
        $this->assertEquals($resourceActionGrant->getResourceClass(), $resourceActionGrantPersistence->getResourceClass());
        $this->assertEquals($resourceActionGrant->getResourceIdentifier(), $resourceActionGrantPersistence->getResourceIdentifier());
        $this->assertEquals($resourceActionGrant->getAction(), $resourceActionGrantPersistence->getAction());
        $this->assertEquals($resourceActionGrant->getUserIdentifier(), $resourceActionGrantPersistence->getUserIdentifier());
        $this->assertEquals($resourceActionGrant->getUserGroup(), $resourceActionGrantPersistence->getUserGroup());
        $this->assertEquals($resourceActionGrant->getDynamicUserGroupIdentifier(), $resourceActionGrantPersistence->getDynamicUserGroupIdentifier());
        $this->assertEquals($resourceActionGrant->getAuthorizationResource()->getIdentifier(), $resourceActionGrantPersistence->getAuthorizationResource()->getIdentifier());
        $this->assertEquals($resourceActionGrant->getAuthorizationResource()->getResourceClass(), $resourceActionGrantPersistence->getAuthorizationResource()->getResourceClass());
        $this->assertEquals($resourceActionGrant->getAuthorizationResource()->getResourceIdentifier(), $resourceActionGrantPersistence->getAuthorizationResource()->getResourceIdentifier());
    }

    public function testAddResourceActionGrantByResourceClassAndIdentifierWithoutGrantHolder(): void
    {
        try {
            $this->authorizationService->addResourceActionGrantByResourceClassAndIdentifier(
                self::TEST_RESOURCE_CLASS,
                self::TEST_RESOURCE_IDENTIFIER,
                action: AuthorizationService::OWN_ACTION
            );
        } catch (ApiError $apiError) {
            $this->assertEquals(Response::HTTP_BAD_REQUEST, $apiError->getStatusCode());
            $this->assertEquals(
                InternalResourceActionGrantService::RESOURCE_ACTION_GRANT_INVALID_ERROR_ID,
                $apiError->getErrorId());
        }
    }

    public function testAddResourceActionGrantByResourceClassAndIdentifierWithTooManyGrantHolders(): void
    {
        try {
            $this->authorizationService->addResourceActionGrantByResourceClassAndIdentifier(
                self::TEST_RESOURCE_CLASS,
                self::TEST_RESOURCE_IDENTIFIER,
                action: AuthorizationService::OWN_ACTION,
                userIdentifier: self::CURRENT_USER_IDENTIFIER,
                dynamicUserGroupIdentifier: 'everybody'
            );
        } catch (ApiError $apiError) {
            $this->assertEquals(Response::HTTP_BAD_REQUEST, $apiError->getStatusCode());
            $this->assertEquals(
                InternalResourceActionGrantService::RESOURCE_ACTION_GRANT_INVALID_ERROR_ID,
                $apiError->getErrorId());
        }
    }

    public function testAddResourceActionGrantByResourceClassAndIdentifierResourceAlreadyExists(): void
    {
        $authorizationResource = $this->testEntityManager->addAuthorizationResource(
            TestResources::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE
        );

        $resourceActionGrant = $this->authorizationService->addResourceActionGrantByResourceClassAndIdentifier(
            TestResources::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE,
            AuthorizationService::OWN_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );
        $this->assertEquals($authorizationResource, $resourceActionGrant->getAuthorizationResource());
    }

    public function testAddResourceActionGrantByResourceClassAndIdentifierResourceClassUndefined(): void
    {
        try {
            $this->authorizationService->addResourceActionGrantByResourceClassAndIdentifier(
                'not there',
                self::TEST_RESOURCE_IDENTIFIER,
                ResourceType::RESOURCE,
                AuthorizationService::OWN_ACTION,
                userIdentifier: self::CURRENT_USER_IDENTIFIER
            );
        } catch (ApiError $apiError) {
            $this->assertEquals(Response::HTTP_BAD_REQUEST, $apiError->getStatusCode());
            $this->assertEquals(
                InternalResourceActionGrantService::ADDING_AUTHORIZATION_RESOURCE_FAILED_ERROR_ID,
                $apiError->getErrorId());
        }
    }

    public function testAddResourceActionGrantByResourceClassAndIdentifierInvalid(): void
    {
        try {
            $this->authorizationService->addResourceActionGrantByResourceClassAndIdentifier(
                'foo'.UserAttributeProvider::SEPARATOR.'bar',
                self::TEST_RESOURCE_IDENTIFIER,
                action: AuthorizationService::OWN_ACTION,
                userIdentifier: self::CURRENT_USER_IDENTIFIER
            );
            $this->fail('Expected ApiError to be thrown');
        } catch (ApiError $apiError) {
            $this->assertEquals(Response::HTTP_BAD_REQUEST, $apiError->getStatusCode());
            $this->assertEquals(
                InternalResourceActionGrantService::ADDING_AUTHORIZATION_RESOURCE_FAILED_ERROR_ID,
                $apiError->getErrorId());
        }

        try {
            $this->authorizationService->addResourceActionGrantByResourceClassAndIdentifier(
                self::TEST_RESOURCE_CLASS,
                'foo'.UserAttributeProvider::SEPARATOR.'bar',
                action: AuthorizationService::OWN_ACTION,
                userIdentifier: self::CURRENT_USER_IDENTIFIER
            );
            $this->fail('Expected ApiError to be thrown');
        } catch (ApiError $apiError) {
            $this->assertEquals(Response::HTTP_BAD_REQUEST, $apiError->getStatusCode());
            $this->assertEquals(
                InternalResourceActionGrantService::ADDING_AUTHORIZATION_RESOURCE_FAILED_ERROR_ID,
                $apiError->getErrorId());
        }

        try {
            // resource group must not be a collection resource
            $this->authorizationService->addResourceActionGrantByResourceClassAndIdentifier(
                self::TEST_RESOURCE_CLASS,
                AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
                resourceType: ResourceType::RESOURCE_GROUP,
                action: AuthorizationService::OWN_ACTION,
                userIdentifier: self::CURRENT_USER_IDENTIFIER
            );
            $this->fail('Expected ApiError to be thrown');
        } catch (ApiError $apiError) {
            $this->assertEquals(Response::HTTP_BAD_REQUEST, $apiError->getStatusCode());
            $this->assertEquals(
                InternalResourceActionGrantService::ADDING_AUTHORIZATION_RESOURCE_FAILED_ERROR_ID,
                $apiError->getErrorId());
        }
    }

    public function testAddResourceActionGrantByResourceClassAndIdentifierUndefinedDynamicUserGroup(): void
    {
        try {
            $this->authorizationService->addResourceActionGrantByResourceClassAndIdentifier(
                self::TEST_RESOURCE_CLASS,
                self::TEST_RESOURCE_IDENTIFIER,
                action: AuthorizationService::OWN_ACTION,
                dynamicUserGroupIdentifier: 'undefined_group'
            );
            $this->fail('Expected ApiError to be thrown');
        } catch (ApiError $apiError) {
            $this->assertEquals(Response::HTTP_BAD_REQUEST, $apiError->getStatusCode());
            $this->assertEquals(
                InternalResourceActionGrantService::RESOURCE_ACTION_GRANT_INVALID_ERROR_ID,
                $apiError->getErrorId());
        }
    }

    public function testGetGrantedResourceActionsForCurrentUser(): void
    {
        // everybody has a TestGetAvailableResourceClassActionsEventSubscriber::READ_ACTION grant
        // self::CURRENT_USER_IDENTIFIER has a 'manage' grant
        // self::CURRENT_USER_IDENTIFIER.'_2' has a TestGetAvailableResourceClassActionsEventSubscriber::READ_ACTION grant
        // self::CURRENT_USER_IDENTIFIER.'_3' has a TestGetAvailableResourceClassActionsEventSubscriber::UPDATE_ACTION grant (as a member of group1)
        // self::CURRENT_USER_IDENTIFIER.'_4' has a TestGetAvailableResourceClassActionsEventSubscriber::DELETE_ACTION grant (as a member of dynamic group 'employees')
        // self::CURRENT_USER_IDENTIFIER.'_5' has a TestGetAvailableResourceClassActionsEventSubscriber::READ_ACTION, TestGetAvailableResourceClassActionsEventSubscriber::DELETE_ACTION grant, a TestGetAvailableResourceClassActionsEventSubscriber::UPDATE_ACTION grant (as a member of group1),
        // and a TestGetAvailableResourceClassActionsEventSubscriber::UPDATE_ACTION grant (as a member of dynamic group 'employees')
        // self::CURRENT_USER_IDENTIFIER.'_6' has a TestGetAvailableResourceClassActionsEventSubscriber::DELETE_ACTION grant, and a TestGetAvailableResourceClassActionsEventSubscriber::DELETE_ACTION grant (as a member of group2)
        // self::CURRENT_USER_IDENTIFIER.'_7' has a TestGetAvailableResourceClassActionsEventSubscriber::READ_ACTION, TestGetAvailableResourceClassActionsEventSubscriber::DELETE_ACTION, a TestGetAvailableResourceClassActionsEventSubscriber::UPDATE_ACTION grant (as a member of group1),
        // a TestGetAvailableResourceClassActionsEventSubscriber::DELETE_ACTION grant (as a member of group2), a TestGetAvailableResourceClassActionsEventSubscriber::UPDATE_ACTION grant (as a member of dynamic group 'employees')

        $resource = $this->testEntityManager->addAuthorizationResource();

        $group1 = $this->testEntityManager->addUserGroup();
        $this->testEntityManager->addUserGroupMember($group1, self::CURRENT_USER_IDENTIFIER.'_3');
        $this->testEntityManager->addUserGroupMember($group1, self::CURRENT_USER_IDENTIFIER.'_5');
        $this->testEntityManager->addUserGroupMember($group1, self::CURRENT_USER_IDENTIFIER.'_7');

        $group2 = $this->testEntityManager->addUserGroup();
        $this->testEntityManager->addUserGroupMember($group2, self::CURRENT_USER_IDENTIFIER.'_6');
        $this->testEntityManager->addUserGroupMember($group2, self::CURRENT_USER_IDENTIFIER.'_7');

        $this->testEntityManager->addResourceActionGrant($resource,
            AuthorizationService::OWN_ACTION, self::CURRENT_USER_IDENTIFIER);
        $this->testEntityManager->addResourceActionGrant($resource, TestResources::READ_ACTION, self::CURRENT_USER_IDENTIFIER.'_2');
        $this->testEntityManager->addResourceActionGrant($resource, TestResources::READ_ACTION, self::CURRENT_USER_IDENTIFIER.'_5');
        $this->testEntityManager->addResourceActionGrant($resource, TestResources::DELETE_ACTION, self::CURRENT_USER_IDENTIFIER.'_5');
        $this->testEntityManager->addResourceActionGrant($resource, TestResources::DELETE_ACTION, self::CURRENT_USER_IDENTIFIER.'_6');
        $this->testEntityManager->addResourceActionGrant($resource, TestResources::READ_ACTION, self::CURRENT_USER_IDENTIFIER.'_7');
        $this->testEntityManager->addResourceActionGrant($resource, TestResources::DELETE_ACTION, self::CURRENT_USER_IDENTIFIER.'_7');

        $this->testEntityManager->addResourceActionGrant($resource, TestResources::UPDATE_ACTION, null, $group1);
        $this->testEntityManager->addResourceActionGrant($resource, TestResources::DELETE_ACTION, null, $group2);
        $this->testEntityManager->addResourceActionGrant($resource, TestResources::UPDATE_ACTION, null, null, 'employees');
        $this->testEntityManager->addResourceActionGrant($resource, TestResources::READ_ACTION, null, null, 'everybody');

        // add some noise:
        $resource2 = $this->testEntityManager->addAuthorizationResource();
        $this->testEntityManager->addResourceActionGrant($resource2,
            AuthorizationService::OWN_ACTION, 'somebody_else');

        // ----------------------------------------------------------------
        // current user:
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf(
            self::getAvailableResourceClassActions(
                self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER),
            $grantedActions->getActions());

        // ----------------------------------------------------------------
        // user 2:
        $this->login(self::CURRENT_USER_IDENTIFIER.'_2');
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf([TestResources::READ_ACTION], $grantedActions->getActions());

        // ----------------------------------------------------------------
        // user 3:
        $this->login(self::CURRENT_USER_IDENTIFIER.'_3');

        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf([
            TestResources::UPDATE_ACTION,
            TestResources::READ_ACTION], $grantedActions->getActions());

        // ----------------------------------------------------------------
        // user 4:
        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['IS_EMPLOYEE'] = true;
        $this->login(self::CURRENT_USER_IDENTIFIER.'_4', $userAttributes);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf([
            TestResources::UPDATE_ACTION,
            TestResources::READ_ACTION], $grantedActions->getActions());

        // ----------------------------------------------------------------
        // user 5:
        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['IS_EMPLOYEE'] = true;
        $this->login(self::CURRENT_USER_IDENTIFIER.'_5', $userAttributes);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf([
            TestResources::READ_ACTION,
            TestResources::DELETE_ACTION,
            TestResources::UPDATE_ACTION], $grantedActions->getActions());

        // ----------------------------------------------------------------
        // user 6:
        $this->login(self::CURRENT_USER_IDENTIFIER.'_6');
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf([
            TestResources::DELETE_ACTION,
            TestResources::READ_ACTION], $grantedActions->getActions());

        // ----------------------------------------------------------------
        // user 7:
        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['IS_EMPLOYEE'] = true;
        $this->login(self::CURRENT_USER_IDENTIFIER.'_7', $userAttributes);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf([
            TestResources::READ_ACTION,
            TestResources::DELETE_ACTION,
            TestResources::UPDATE_ACTION], $grantedActions->getActions());

        // ----------------------------------------------------------------
        // user 8:
        $this->login(self::CURRENT_USER_IDENTIFIER.'_8');
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertEquals([TestResources::READ_ACTION], $grantedActions->getActions());

        $this->login(userIdentifier: null);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertEquals([TestResources::READ_ACTION], $grantedActions->getActions());
    }

    public function testGetGrantedResourceActionsForCurrentUserForCollectionResource(): void
    {
        // user: manage
        // user 2: read
        // user 3: read, write (as member of 'Testgroup')
        // user 4: delete (as member of dynamic group 'employees')
        // user 5: read, delete, write (as member of 'Testgroup'), delete (as member of dynamic group 'employees')
        $testGroup = $this->testEntityManager->addUserGroup();
        $this->testEntityManager->addUserGroupMember($testGroup, self::CURRENT_USER_IDENTIFIER.'_3');
        $this->testEntityManager->addUserGroupMember($testGroup, self::CURRENT_USER_IDENTIFIER.'_5');

        $resourceCollection1 = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $resourceCollection2 = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS_2, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);

        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertNull($grantedActions);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS_2,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertNull($grantedActions);

        $this->testEntityManager->addResourceActionGrant($resourceCollection2,
            AuthorizationService::OWN_ACTION, self::CURRENT_USER_IDENTIFIER);
        $this->testEntityManager->addResourceActionGrant($resourceCollection2,
            TestResources::CREATE_ACTION, self::CURRENT_USER_IDENTIFIER.'_2');
        $this->testEntityManager->addResourceActionGrant($resourceCollection2,
            TestResources::CREATE_ACTION, self::CURRENT_USER_IDENTIFIER.'_3');
        $this->testEntityManager->addResourceActionGrant($resourceCollection2,
            TestResources::CREATE_ACTION, self::CURRENT_USER_IDENTIFIER.'_5');
        $this->testEntityManager->addResourceActionGrant($resourceCollection2,
            TestResources::DELETE_ALL_ACTION, self::CURRENT_USER_IDENTIFIER.'_5');
        $this->testEntityManager->addResourceActionGrant($resourceCollection2,
            TestResources::READ_ACTION, null, $testGroup);
        $this->testEntityManager->addResourceActionGrant($resourceCollection2,
            TestResources::DELETE_ALL_ACTION, null, null, 'employees');

        $this->testEntityManager->addResourceActionGrant($resourceCollection1,
            AuthorizationService::OWN_ACTION, self::CURRENT_USER_IDENTIFIER);

        // ----------------------------------------------------------------
        // current user:
        // manage action:
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf(
            self::getAvailableResourceClassActions(
                self::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER
            ),
            $grantedActions->getActions()
        );

        // any action:
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf(
            self::getAvailableResourceClassActions(
                self::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER
            ),
            $grantedActions->getActions()
        );

        // any action:
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS.'_2',
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS.'_2', $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf(
            self::getAvailableResourceClassActions(
                self::TEST_RESOURCE_CLASS.'_2', AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER
            ),
            $grantedActions->getActions()
        );

        // ----------------------------------------------------------------
        // user 2:
        // manage action:
        $this->login(self::CURRENT_USER_IDENTIFIER.'_2');

        // any action:
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS_2,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS_2, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertEquals([TestResources::CREATE_ACTION], $grantedActions->getActions());

        // ----------------------------------------------------------------
        // user 3:
        // manage action:
        $this->login(self::CURRENT_USER_IDENTIFIER.'_3');

        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS_2,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS_2, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertCount(2, $grantedActions->getActions());
        $this->assertContains(TestResources::CREATE_ACTION, $grantedActions->getActions());
        $this->assertContains(TestResources::READ_ACTION, $grantedActions->getActions());

        // ----------------------------------------------------------------
        // user 4:
        // manage action:
        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['IS_EMPLOYEE'] = true;
        $this->login(self::CURRENT_USER_IDENTIFIER.'_4', $userAttributes);

        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS_2,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS_2, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertEquals([TestResources::DELETE_ALL_ACTION], $grantedActions->getActions());

        // ----------------------------------------------------------------
        // user 5:
        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['IS_EMPLOYEE'] = true;
        $this->login(self::CURRENT_USER_IDENTIFIER.'_5', $userAttributes);

        // delete action: user 5 has one personal grant and one grant via dynamic group 'employees'
        // -> expecting only 1 grant, since only unique resource actions should be returned
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS_2,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS_2, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertContains(TestResources::READ_ACTION, $grantedActions->getActions());
        $this->assertContains(TestResources::CREATE_ACTION, $grantedActions->getActions());
        $this->assertContains(TestResources::DELETE_ALL_ACTION, $grantedActions->getActions());

        // any action:
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS_2,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS_2, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertCount(3, $grantedActions->getActions());
        $this->assertContains(TestResources::READ_ACTION, $grantedActions->getActions());
        $this->assertContains(TestResources::CREATE_ACTION, $grantedActions->getActions());
        $this->assertContains(TestResources::DELETE_ALL_ACTION, $grantedActions->getActions());

        // ----------------------------------------------------------------
        $this->login(null);
        $this->assertNull($this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS_2,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER)
        );
    }

    public function testGetGrantedResourceActionsForCurrentUserWithRoles(): void
    {
        $userGroup = $this->testEntityManager->addUserGroup();
        $this->testEntityManager->addUserGroupMember($userGroup, self::CURRENT_USER_IDENTIFIER);

        $roleEditor = $this->internalResourceActionGrantService->addOrUpdateRole([],
            [
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::READ_ACTION, AvailableResourceClassAction::ITEM_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::WRITE_ACTION, AvailableResourceClassAction::ITEM_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::CREATE_ACTION, AvailableResourceClassAction::COLLECTION_ACTION_TYPE),
                // add some noise:
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS_2, TestResources::UPDATE_ACTION, AvailableResourceClassAction::ITEM_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS_2, TestResources::DELETE_ALL_ACTION, AvailableResourceClassAction::COLLECTION_ACTION_TYPE),
            ]
        );
        $roleItemUpdater = $this->internalResourceActionGrantService->addOrUpdateRole([],
            [
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::UPDATE_ACTION, AvailableResourceClassAction::ITEM_ACTION_TYPE),
            ]
        );
        $roleCollectionUpdater = $this->internalResourceActionGrantService->addOrUpdateRole([],
            [
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::UPDATE_ACTION, AvailableResourceClassAction::COLLECTION_ACTION_TYPE),
            ]
        );

        $resource = $this->testEntityManager->addAuthorizationResource(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER
        );
        $collectionResource = $this->testEntityManager->addAuthorizationResource(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER
        );

        $this->testEntityManager->addResourceActionGrant($resource,
            userIdentifier: self::CURRENT_USER_IDENTIFIER,
            roleIdentifier: $roleEditor->getIdentifier()
        );
        $this->testEntityManager->addResourceActionGrant($resource,
            dynamicUserGroupIdentifier: 'everybody',
            roleIdentifier: $roleItemUpdater->getIdentifier(),
        );
        $this->testEntityManager->addResourceActionGrant($resource,
            action: TestResources::DELETE_ACTION,
            userGroup: $userGroup
        );
        $this->testEntityManager->addResourceActionGrant($collectionResource,
            userIdentifier: self::CURRENT_USER_IDENTIFIER,
            roleIdentifier: $roleEditor->getIdentifier()
        );
        $this->testEntityManager->addResourceActionGrant($collectionResource,
            action: TestResources::READ_ACTION,
            userGroup: $userGroup
        );
        $this->testEntityManager->addResourceActionGrant($collectionResource,
            dynamicUserGroupIdentifier: 'everybody',
            roleIdentifier: $roleCollectionUpdater->getIdentifier()
        );

        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            TestResources::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER
        );
        $this->assertEquals(TestResources::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf(
            [TestResources::READ_ACTION, TestResources::WRITE_ACTION, TestResources::DELETE_ACTION, TestResources::UPDATE_ACTION],
            $grantedActions->getActions()
        );

        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            TestResources::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER
        );
        $this->assertEquals(TestResources::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf(
            [TestResources::CREATE_ACTION, TestResources::READ_ACTION, TestResources::UPDATE_ACTION],
            $grantedActions->getActions());
    }

    public function testGetGrantedResourceActionsForCurrentUserWithGroupResources(): void
    {
        $resource = $this->testEntityManager->addAuthorizationResource(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER
        );
        $resourceGroup = $this->testEntityManager->addAuthorizationResource(
            TestResources::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE_GROUP
        );

        $this->testEntityManager->addResourceToResourceGroup(
            $resourceGroup->getResourceClass(),
            $resourceGroup->getResourceIdentifier(),
            $resource->getResourceIdentifier());

        $roleWriter = $this->internalResourceActionGrantService->addOrUpdateRole([],
            [
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::WRITE_ACTION, AvailableResourceClassAction::ITEM_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::DELETE_ACTION, AvailableResourceClassAction::ITEM_ACTION_TYPE),
                // add some noise:
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::READ_ACTION, AvailableResourceClassAction::COLLECTION_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS_2, TestResources::UPDATE_ACTION, AvailableResourceClassAction::ITEM_ACTION_TYPE),
            ]
        );
        $roleReader = $this->internalResourceActionGrantService->addOrUpdateRole([],
            [
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::READ_ACTION, AvailableResourceClassAction::ITEM_ACTION_TYPE),
                // add some noise:
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::CREATE_ACTION, AvailableResourceClassAction::COLLECTION_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS_2, TestResources::DELETE_ACTION, AvailableResourceClassAction::ITEM_ACTION_TYPE),
            ]
        );

        $group1 = $this->testEntityManager->addUserGroup();
        $group2 = $this->testEntityManager->addUserGroup();
        $this->testEntityManager->addUserGroupMember($group1, self::ANOTHER_USER_IDENTIFIER);
        $this->testEntityManager->addUserGroupMember($group2, self::ANOTHER_USER_IDENTIFIER.'_2');

        $this->testEntityManager->addResourceActionGrant($resource,
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER);
        $this->testEntityManager->addResourceActionGrant($resource,
            action: TestResources::UPDATE_ACTION,
            userGroup: $group1);
        $this->testEntityManager->addResourceActionGrant($resource,
            dynamicUserGroupIdentifier: 'everybody',
            roleIdentifier: $roleReader->getIdentifier()
        );

        $this->testEntityManager->addResourceActionGrant($resourceGroup,
            dynamicUserGroupIdentifier: 'employees',
            roleIdentifier: $roleWriter->getIdentifier()
        );
        $this->testEntityManager->addResourceActionGrant($resourceGroup,
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: 'admin'
        );
        $this->testEntityManager->addResourceActionGrant($resourceGroup,
            action: TestResources::WRITE_ACTION,
            userGroup: $group2
        );

        // add some noise:
        $resource2 = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER_2);
        $this->testEntityManager->addResourceActionGrant($resource2,
            AuthorizationService::OWN_ACTION, 'somebody_else');

        // ----------------------------------------------------------------
        // current user:
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf(
            self::getAvailableResourceClassActions(
                self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER
            ),
            $grantedActions->getActions()
        );
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->assertNull($grantedActions);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->assertNull($grantedActions);

        // ----------------------------------------------------------------
        $this->login(self::ANOTHER_USER_IDENTIFIER);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf([
            TestResources::READ_ACTION,
            TestResources::UPDATE_ACTION,
        ], $grantedActions->getActions());
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->assertNull($grantedActions);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->assertNull($grantedActions);

        // ----------------------------------------------------------------
        $this->login(self::ANOTHER_USER_IDENTIFIER.'_2');
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf([
            TestResources::READ_ACTION,
            TestResources::WRITE_ACTION,
        ], $grantedActions->getActions());
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->assertNull($grantedActions);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_GROUP_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf([
            TestResources::WRITE_ACTION,
        ], $grantedActions->getActions());

        // ----------------------------------------------------------------
        $this->login('admin');
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf(
            self::getAvailableResourceClassActions(
                self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER
            ),
            $grantedActions->getActions()
        );
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_GROUP_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf(
            self::getAvailableResourceClassActions(
                self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_GROUP_IDENTIFIER
            ),
            $grantedActions->getActions()
        );

        // ----------------------------------------------------------------
        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['IS_EMPLOYEE'] = true;
        $this->login('some_employee', $userAttributes);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf([
            TestResources::READ_ACTION,
            TestResources::WRITE_ACTION,
            TestResources::DELETE_ACTION,
        ], $grantedActions->getActions());
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->assertNull($grantedActions);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_GROUP_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf([
            TestResources::WRITE_ACTION,
            TestResources::DELETE_ACTION,
        ], $grantedActions->getActions());

        // ----------------------------------------------------------------
        // user 5:
        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['IS_STUDENT'] = true;
        $this->login('some_student', $userAttributes);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf([
            TestResources::READ_ACTION,
        ], $grantedActions->getActions());
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->assertNull($grantedActions);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->assertNull($grantedActions);

        // ----------------------------------------------------------------
        $this->login('somebody_else');
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf([
            TestResources::READ_ACTION,
        ], $grantedActions->getActions());
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->assertNull($grantedActions);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->assertNull($grantedActions);

        // ----------------------------------------------------------------
        $this->login('everybody_user');
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf([
            TestResources::READ_ACTION,
        ], $grantedActions->getActions());
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->assertNull($grantedActions);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->assertNull($grantedActions);

        // ----------------------------------------------------------------
        $this->login(userIdentifier: null);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf([
            TestResources::READ_ACTION,
        ], $grantedActions->getActions());
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->assertNull($grantedActions);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->assertNull($grantedActions);
    }

    public function testGetGrantedResourceActionsForCurrentUserForCollectionResourceWithGroupResources(): void
    {
        $roleReadAll = $this->internalResourceActionGrantService->addOrUpdateRole([],
            [
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::READ_ACTION, AvailableResourceClassAction::COLLECTION_ACTION_TYPE),
                // add some noise:
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS_2, TestResources::DELETE_ALL_ACTION, AvailableResourceClassAction::COLLECTION_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::WRITE_ACTION, AvailableResourceClassAction::ITEM_ACTION_TYPE),
            ]
        );
        $roleCreator = $this->internalResourceActionGrantService->addOrUpdateRole([],
            [
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::CREATE_ACTION, AvailableResourceClassAction::COLLECTION_ACTION_TYPE),
            ]
        );

        $resourceCollection = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);

        $this->testEntityManager->addResourceActionGrant($resourceCollection,
            dynamicUserGroupIdentifier: 'everybody',
            roleIdentifier: $roleCreator->getIdentifier()
        );

        $resourceGroup = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE_GROUP
        );

        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertEquals([TestResources::CREATE_ACTION], $grantedActions->getActions());
        $this->assertNull($this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE_GROUP
        ));

        $this->testEntityManager->addResourceActionGrant($resourceCollection,
            ResourceActionGrantService::OWN_ACTION, self::CURRENT_USER_IDENTIFIER);

        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf(
            self::getAvailableResourceClassActions(
                self::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER
            ),
            $grantedActions->getActions()
        );
        $this->assertNull($this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE_GROUP
        ));

        $this->login(self::CURRENT_USER_IDENTIFIER.'_2');

        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertEquals([TestResources::CREATE_ACTION], $grantedActions->getActions());
        $this->assertNull($this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE_GROUP
        ));

        $this->testEntityManager->addResourceToResourceGroup(
            $resourceCollection->getResourceClass(), $resourceGroup->getResourceIdentifier(),
            $resourceCollection->getResourceIdentifier());

        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertEquals([TestResources::CREATE_ACTION], $grantedActions->getActions());
        $this->assertNull($this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE_GROUP
        ));

        $this->testEntityManager->addResourceActionGrant($resourceGroup,
            action: TestResources::UPDATE_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER.'_2'
        );

        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf([
            TestResources::CREATE_ACTION,
            TestResources::UPDATE_ACTION,
        ], $grantedActions->getActions());
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf([
            TestResources::UPDATE_ACTION,
        ], $grantedActions->getActions());

        $this->testEntityManager->addResourceActionGrant($resourceGroup,
            userIdentifier: self::CURRENT_USER_IDENTIFIER.'_2',
            roleIdentifier: $roleReadAll->getIdentifier()
        );

        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf([
            TestResources::CREATE_ACTION,
            TestResources::READ_ACTION,
            TestResources::UPDATE_ACTION,
        ], $grantedActions->getActions());
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf([
            TestResources::READ_ACTION,
            TestResources::UPDATE_ACTION,
        ], $grantedActions->getActions());

        $this->login(userIdentifier: null);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertEquals([TestResources::CREATE_ACTION], $grantedActions->getActions());
        $this->assertNull($this->authorizationService->getGrantedActionsForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE_GROUP
        ));
    }

    public function testGetGrantedResourceActionsPageForCurrentUser(): void
    {
        $testGroup = $this->testEntityManager->addUserGroup();
        $this->testEntityManager->addUserGroupMember($testGroup, self::CURRENT_USER_IDENTIFIER.'_3');

        $roleReader = $this->internalResourceActionGrantService->addOrUpdateRole([],
            [
                ResourceActionGrantService::createRoleAction(
                    self::TEST_RESOURCE_CLASS, TestResources::READ_ACTION, AvailableResourceClassAction::ITEM_ACTION_TYPE),
            ],
        );

        // managed by user
        // readable by user 2
        // readable by user 3
        // readable by user 4
        $resource = $this->testEntityManager->addAuthorizationResource();
        $this->testEntityManager->addResourceActionGrant($resource,
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );
        $this->testEntityManager->addResourceActionGrant($resource,
            action: TestResources::READ_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER.'_2'
        );
        $this->testEntityManager->addResourceActionGrant($resource,
            userIdentifier: self::CURRENT_USER_IDENTIFIER.'_3',
            roleIdentifier: $roleReader->getIdentifier()
        );
        $this->testEntityManager->addResourceActionGrant($resource,
            action: TestResources::READ_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER.'_4');

        // managed by user 2
        // readable by user
        // writable by group 'Testgroup'
        $resource_2 = $this->testEntityManager->addAuthorizationResource(self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER.'_2');
        $this->testEntityManager->addResourceActionGrant($resource_2,
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER.'_2'
        );
        $this->testEntityManager->addResourceActionGrant($resource_2,
            userIdentifier: self::CURRENT_USER_IDENTIFIER,
            roleIdentifier: $roleReader->getIdentifier()
        );
        $this->testEntityManager->addResourceActionGrant($resource_2, TestResources::UPDATE_ACTION, null, $testGroup);

        // managed by user 3
        // writable by dynamic group 'employees'
        $resource_3 = $this->testEntityManager->addAuthorizationResource(self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER.'_3');
        $this->testEntityManager->addResourceActionGrant($resource_3,
            AuthorizationService::OWN_ACTION, self::CURRENT_USER_IDENTIFIER.'_3');
        $this->testEntityManager->addResourceActionGrant($resource_3, TestResources::UPDATE_ACTION, null, null, 'employees');

        // managed by group 'Testgroup'
        // readable by user 4
        $resource_4 = $this->testEntityManager->addAuthorizationResource(self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER.'_4');
        $this->testEntityManager->addResourceActionGrant($resource_4,
            AuthorizationService::OWN_ACTION, null, $testGroup);
        $this->testEntityManager->addResourceActionGrant($resource_4,
            TestResources::READ_ACTION, self::CURRENT_USER_IDENTIFIER.'_4');

        // managed by dynamic group 'employees'
        // readable by dynamic group 'students'
        $resource_5 = $this->testEntityManager->addAuthorizationResource(self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER.'_5');
        $this->testEntityManager->addResourceActionGrant($resource_5,
            action: AuthorizationService::OWN_ACTION,
            dynamicUserGroupIdentifier: 'employees'
        );
        $this->testEntityManager->addResourceActionGrant($resource_5,
            dynamicUserGroupIdentifier: 'students',
            roleIdentifier: $roleReader->getIdentifier()
        );

        // add some noise:
        $resource_foo = $this->testEntityManager->addAuthorizationResource(self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER.'_foo');
        $this->testEntityManager->addResourceActionGrant($resource_foo,
            AuthorizationService::OWN_ACTION, 'foo');
        $this->testEntityManager->addResourceActionGrant($resource_foo,
            TestResources::READ_ACTION, null, null, 'bar');

        // ----------------------------------------------------------------
        // user:
        // manage action
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            whereIsGrantedAction: AuthorizationService::OWN_ACTION
        );
        $this->assertCount(1, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) use ($resource) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === $resource->getResourceIdentifier()
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER
                    ),
                    $grantedActions->getActions()
                );
        }));

        // any action
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS);
        $this->assertCount(2, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) use ($resource) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === $resource->getResourceIdentifier()
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER
                    ),
                    $grantedActions->getActions()
                )
            ;
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) use ($resource_2) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === $resource_2->getResourceIdentifier();
        }));

        // unavailable action
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            whereIsGrantedAction: 'foo');
        $this->assertCount(0, $usersResourceActions);

        // ----------------------------------------------------------------
        // user 2:
        // manage action
        $this->login(self::CURRENT_USER_IDENTIFIER.'_2');
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            whereIsGrantedAction: AuthorizationService::OWN_ACTION);
        $this->assertCount(1, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_2'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_2'
                    ),
                    $grantedActions->getActions()
                )
            ;
        }));

        // any action
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS);
        $this->assertCount(2, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_2'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_2'
                    ),
                    $grantedActions->getActions()
                )
            ;
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER;
        }));

        // ----------------------------------------------------------------
        // user 3:
        // manage action
        $this->login(self::CURRENT_USER_IDENTIFIER.'_3');
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            whereIsGrantedAction: AuthorizationService::OWN_ACTION);
        $this->assertCount(2, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_3'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_3'
                    ),
                    $grantedActions->getActions()
                )
            ;
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_4'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_4'
                    ),
                    $grantedActions->getActions()
                )
            ;
        }));

        // any action
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS);
        $this->assertCount(4, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_3'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_3'
                    ),
                    $grantedActions->getActions()
                )
            ;
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_4'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_4'
                    ),
                    $grantedActions->getActions()
                )
            ;
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER;
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::UPDATE_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_2';
        }));

        // test pagination (page size 3):
        $userResourceActionPage1 = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS, firstResultIndex: 0, maxNumResults: 3);
        $this->assertCount(3, $userResourceActionPage1);
        $userResourceActionPage2 = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS, firstResultIndex: 3, maxNumResults: 3);
        $this->assertCount(1, $userResourceActionPage2);

        $usersResourceActions = array_merge($userResourceActionPage1, $userResourceActionPage2);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_3'
                && self::isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_3'
                    ),
                    $grantedActions->getActions()
                )
            ;
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_4'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_4'
                    ),
                    $grantedActions->getActions()
                )
            ;
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
            ;
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_2'
                && $grantedActions->getActions() === [TestResources::UPDATE_ACTION];
        }));

        // ----------------------------------------------------------------
        // user 4:
        // manage action
        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['IS_EMPLOYEE'] = true;
        $this->login(self::CURRENT_USER_IDENTIFIER.'_4', $userAttributes);
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            whereIsGrantedAction: AuthorizationService::OWN_ACTION);
        $this->assertCount(1, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_5'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_5'),
                    $grantedActions->getActions()
                );
        }));

        // any action
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS);
        $this->assertCount(4, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_5'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_5'),
                    $grantedActions->getActions()
                );
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_4';
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER;
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::UPDATE_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_3';
        }));

        // test pagination (page size 2):
        $userResourceActionPage1 = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS, firstResultIndex: 0, maxNumResults: 2);
        $this->assertCount(2, $userResourceActionPage1);
        $userResourceActionPage2 = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS, firstResultIndex: 2, maxNumResults: 2);
        $this->assertCount(2, $userResourceActionPage2);
        $userResourceActionPage3 = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS, firstResultIndex: 4, maxNumResults: 2);
        $this->assertCount(0, $userResourceActionPage3);

        $usersResourceActions = array_merge($userResourceActionPage1, $userResourceActionPage2);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_5'),
                    $grantedActions->getActions()
                )
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_5';
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_4';
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER;
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::UPDATE_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_3';
        }));

        // ----------------------------------------------------------------
        // user 5 (student):
        // manage action
        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['IS_STUDENT'] = true;
        $this->login(self::CURRENT_USER_IDENTIFIER.'_5', $userAttributes);
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            whereIsGrantedAction: AuthorizationService::OWN_ACTION);
        $this->assertCount(0, $usersResourceActions);

        // read action
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            whereIsGrantedAction: TestResources::READ_ACTION);
        $this->assertCount(1, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_5';
        }));

        // test pagination (page size 1):
        $userResourceActionPage1 = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS, firstResultIndex: 0, maxNumResults: 1);
        $this->assertCount(1, $userResourceActionPage1);

        // test pagination (page size 0):
        $userResourceActionPage1 = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS, firstResultIndex: 0, maxNumResults: 0);
        $this->assertCount(0, $userResourceActionPage1);

        // ----------------------------------------------------------------
        // user 6:
        // any action
        $this->login(self::CURRENT_USER_IDENTIFIER.'_6');
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS);
        $this->assertCount(0, $usersResourceActions);

        // ----------------------------------------------------------------
        $this->login(userIdentifier: null);
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS);
        $this->assertCount(0, $usersResourceActions);
    }

    public function testGetGrantedResourceActionsPageForCurrentUserWithGroupResourcesMany(): void
    {
        $resourceGroup = $this->testEntityManager->addAuthorizationResource(
            TestResources::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE_GROUP
        );
        $this->testEntityManager->addResourceActionGrant($resourceGroup,
            TestResources::READ_ACTION, 'controller_user'
        );

        $numResources = 1000;
        for ($i = 0; $i < $numResources; ++$i) {
            $resource = $this->testEntityManager->addAuthorizationResource(
                TestResources::TEST_RESOURCE_CLASS, (string) $i
            );
            $this->testEntityManager->addResourceToResourceGroup(
                $resourceGroup->getResourceClass(), $resourceGroup->getResourceIdentifier(), $resource->getResourceIdentifier());
            $this->testEntityManager->addResourceActionGrant($resource,
                TestResources::READ_ACTION, self::CURRENT_USER_IDENTIFIER);
            $this->testEntityManager->addResourceActionGrant($resource,
                TestResources::UPDATE_ACTION, self::CURRENT_USER_IDENTIFIER);
            $this->testEntityManager->addResourceActionGrant($resource,
                TestResources::DELETE_ACTION, self::CURRENT_USER_IDENTIFIER);
            $this->testEntityManager->getEntityManager()->clear();
        }

        $grantedResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            maxNumResults: 2 * $numResources);

        $this->assertCount($numResources, $grantedResourceActions);
        $identifiersReturned = [];
        foreach ($grantedResourceActions as $grantedActions) {
            $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
            $this->assertNotContains($grantedActions->getResourceIdentifier(), $identifiersReturned);
            $identifiersReturned[] = $grantedActions->getResourceIdentifier();
            $this->assertIsPermutationOf([
                TestResources::READ_ACTION,
                TestResources::UPDATE_ACTION,
                TestResources::DELETE_ACTION,
            ], $grantedActions->getActions());
        }

        // test pagination:
        $maxNumResults = 400;
        $grantedResourceActionsPage1 = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            firstResultIndex: 0,
            maxNumResults: $maxNumResults);
        $this->assertCount($maxNumResults, $grantedResourceActionsPage1);
        $grantedResourceActionsPage2 = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            firstResultIndex: $maxNumResults,
            maxNumResults: $maxNumResults);
        $this->assertCount($maxNumResults, $grantedResourceActionsPage2);
        $grantedResourceActionsPage3 = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            firstResultIndex: 2 * $maxNumResults,
            maxNumResults: $maxNumResults);
        $this->assertCount($numResources - (2 * $maxNumResults), $grantedResourceActionsPage3);

        $grantedResourceActions = array_merge($grantedResourceActionsPage1, $grantedResourceActionsPage2, $grantedResourceActionsPage3);
        $this->assertCount($numResources, $grantedResourceActions);

        $identifiersReturned = [];
        foreach ($grantedResourceActions as $grantedActions) {
            $this->assertEquals(self::TEST_RESOURCE_CLASS, $grantedActions->getResourceClass());
            $this->assertNotContains($grantedActions->getResourceIdentifier(), $identifiersReturned);
            $identifiersReturned[] = $grantedActions->getResourceIdentifier();
            $this->assertIsPermutationOf([
                TestResources::READ_ACTION,
                TestResources::UPDATE_ACTION,
                TestResources::DELETE_ACTION,
            ], $grantedActions->getActions());
        }
    }

    public function testGetGrantedActionsCollectionForCurrentUserWithGroupResources(): void
    {
        $testGroup = $this->testEntityManager->addUserGroup();
        $this->testEntityManager->addUserGroupMember($testGroup, self::CURRENT_USER_IDENTIFIER.'_3');

        $roleReviewer = $this->internalResourceActionGrantService->addOrUpdateRole([],
            [
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::READ_ACTION, ResourceActionGrantService::ITEM_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::UPDATE_ACTION, ResourceActionGrantService::ITEM_ACTION_TYPE),
            ]
        );

        $resourceGroup = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE_GROUP
        );
        $this->testEntityManager->addResourceActionGrant($resourceGroup,
            TestResources::READ_ACTION, 'controller_user'
        );

        // managed by user
        // readable by user 2
        // readable by user 3
        // readable by user 4
        $resource = $this->testEntityManager->addAuthorizationResource(TestResources::TEST_RESOURCE_CLASS);
        $this->testEntityManager->addResourceToResourceGroup(
            $resourceGroup->getResourceClass(), $resourceGroup->getResourceIdentifier(), $resource->getResourceIdentifier());
        $this->testEntityManager->addResourceActionGrant($resource,
            AuthorizationService::OWN_ACTION, self::CURRENT_USER_IDENTIFIER);
        $this->testEntityManager->addResourceActionGrant($resource,
            action: TestResources::READ_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER.'_2');
        $this->testEntityManager->addResourceActionGrant($resource,
            action: TestResources::READ_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER.'_3');
        $this->testEntityManager->addResourceActionGrant($resource,
            action: TestResources::READ_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER.'_4');

        // managed by user 2
        // reviewable (read, update) by user
        // writable by group 'Testgroup'
        $resource_2 = $this->testEntityManager->addAuthorizationResource(self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER.'_2');
        $this->testEntityManager->addResourceToResourceGroup(
            $resourceGroup->getResourceClass(), $resourceGroup->getResourceIdentifier(), $resource_2->getResourceIdentifier());
        $this->testEntityManager->addResourceActionGrant($resource_2,
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER.'_2');
        $this->testEntityManager->addResourceActionGrant($resource_2,
            userIdentifier: self::CURRENT_USER_IDENTIFIER,
            roleIdentifier: $roleReviewer->getIdentifier());
        $this->testEntityManager->addResourceActionGrant($resource_2,
            action: TestResources::UPDATE_ACTION,
            userGroup: $testGroup);

        // managed by user 3
        // writable by dynamic group 'employees'
        $resource_3 = $this->testEntityManager->addAuthorizationResource(self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER.'_3');
        $this->testEntityManager->addResourceToResourceGroup(
            $resourceGroup->getResourceClass(), $resourceGroup->getResourceIdentifier(), $resource_3->getResourceIdentifier());
        $this->testEntityManager->addResourceActionGrant($resource_3,
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER.'_3');
        $this->testEntityManager->addResourceActionGrant($resource_3,
            action: TestResources::UPDATE_ACTION,
            dynamicUserGroupIdentifier: 'employees');

        // managed by group 'Testgroup'
        // readable by user 4
        $resource_4 = $this->testEntityManager->addAuthorizationResource(self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER.'_4');
        $this->testEntityManager->addResourceToResourceGroup(
            $resourceGroup->getResourceClass(), $resourceGroup->getResourceIdentifier(), $resource_4->getResourceIdentifier());
        $this->testEntityManager->addResourceActionGrant($resource_4,
            action: AuthorizationService::OWN_ACTION,
            userGroup: $testGroup);
        $this->testEntityManager->addResourceActionGrant($resource_4,
            action: TestResources::READ_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER.'_4');

        // managed by dynamic group 'employees'
        // reviewable (read, update) and deletable by dynamic group 'students'
        $resource_5 = $this->testEntityManager->addAuthorizationResource(self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER.'_5');
        $this->testEntityManager->addResourceToResourceGroup(
            $resourceGroup->getResourceClass(), $resourceGroup->getResourceIdentifier(), $resource_5->getResourceIdentifier());
        $this->testEntityManager->addResourceActionGrant($resource_5,
            action: AuthorizationService::OWN_ACTION,
            dynamicUserGroupIdentifier: 'employees');
        $this->testEntityManager->addResourceActionGrant($resource_5,
            dynamicUserGroupIdentifier: 'students',
            roleIdentifier: $roleReviewer->getIdentifier()
        );
        $this->testEntityManager->addResourceActionGrant($resource_5,
            action: TestResources::DELETE_ACTION,
            dynamicUserGroupIdentifier: 'students'
        );

        $collectionResource = $this->testEntityManager->addAuthorizationResourceAndActionGrant(TestResources::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );

        // add some noise:
        $resource_foo = $this->testEntityManager->addAuthorizationResource(self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER.'_foo');
        $this->testEntityManager->addResourceActionGrant($resource_foo,
            action: AuthorizationService::OWN_ACTION,
            dynamicUserGroupIdentifier: 'foo');
        $this->testEntityManager->addResourceActionGrant($resource_foo,
            action: TestResources::READ_ACTION,
            dynamicUserGroupIdentifier: 'bar');

        // ----------------------------------------------------------------
        // user:
        // manage action
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            whereIsGrantedAction: AuthorizationService::OWN_ACTION
        );
        $this->assertCount(1, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) use ($resource) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === $resource->getResourceIdentifier()
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, $resource->getResourceIdentifier()
                    ),
                    $grantedActions->getActions()
                );
        }));
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            resourceType: ResourceType::RESOURCE_GROUP);
        $this->assertCount(0, $usersResourceActions);

        // any action
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS);
        $this->assertCount(2, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) use ($resource) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === $resource->getResourceIdentifier()
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, $resource->getResourceIdentifier()
                    ),
                    $grantedActions->getActions()
                );
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) use ($resource_2) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $this->isPermutationOf([TestResources::READ_ACTION, TestResources::UPDATE_ACTION], $grantedActions->getActions())
                && $grantedActions->getResourceIdentifier() === $resource_2->getResourceIdentifier();
        }));
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            resourceType: ResourceType::RESOURCE_GROUP);
        $this->assertCount(0, $usersResourceActions);

        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            excludeCollectionResources: false
        );
        $this->assertCount(3, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions,
            function (GrantedActions $grantedActions) use ($collectionResource) {
                return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                    && $grantedActions->getResourceIdentifier() === $collectionResource->getResourceIdentifier()
                    && $this->isPermutationOf(
                        self::getAvailableResourceClassActions(
                            self::TEST_RESOURCE_CLASS, $collectionResource->getResourceIdentifier()
                        ),
                        $grantedActions->getActions()
                    );
            })
        );
        $this->assertCount(1, $this->selectWhere($usersResourceActions,
            function (GrantedActions $grantedActions) use ($resource) {
                return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                    && $grantedActions->getResourceIdentifier() === $resource->getResourceIdentifier()
                    && $grantedActions->getResourceType() === ResourceType::RESOURCE
                    && $this->isPermutationOf(
                        self::getAvailableResourceClassActions(
                            self::TEST_RESOURCE_CLASS, $resource->getResourceIdentifier()
                        ),
                        $grantedActions->getActions()
                    );
            }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions,
            function (GrantedActions $grantedActions) use ($resource_2) {
                return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                    && $grantedActions->getResourceIdentifier() === $resource_2->getResourceIdentifier()
                    && $grantedActions->getResourceType() === ResourceType::RESOURCE
                    && $this->isPermutationOf(
                        [TestResources::READ_ACTION, TestResources::UPDATE_ACTION],
                        $grantedActions->getActions()
                    );
            }));
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            whereIsGrantedAction: AuthorizationService::OWN_ACTION,
            excludeCollectionResources: false
        );
        $this->assertCount(2, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions,
            function (GrantedActions $grantedActions) use ($collectionResource) {
                return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                    && $grantedActions->getResourceIdentifier() === $collectionResource->getResourceIdentifier()
                    && $grantedActions->getResourceType() === ResourceType::RESOURCE
                    && $this->isPermutationOf(
                        self::getAvailableResourceClassActions(
                            self::TEST_RESOURCE_CLASS, $collectionResource->getResourceIdentifier()
                        ),
                        $grantedActions->getActions()
                    );
            })
        );
        $this->assertCount(1, $this->selectWhere($usersResourceActions,
            function (GrantedActions $grantedActions) use ($resource) {
                return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                    && $grantedActions->getResourceIdentifier() === $resource->getResourceIdentifier()
                    && $grantedActions->getResourceType() === ResourceType::RESOURCE
                    && $this->isPermutationOf(
                        self::getAvailableResourceClassActions(
                            self::TEST_RESOURCE_CLASS, $resource->getResourceIdentifier()
                        ),
                        $grantedActions->getActions()
                    );
            }));

        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            whereIsGrantedAction: TestResources::CREATE_ACTION,
            excludeCollectionResources: false
        );
        $this->assertCount(1, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions,
            function (GrantedActions $grantedActions) use ($collectionResource) {
                return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                    && $grantedActions->getResourceIdentifier() === $collectionResource->getResourceIdentifier()
                    && $grantedActions->getResourceType() === ResourceType::RESOURCE
                    && $this->isPermutationOf(
                        self::getAvailableResourceClassActions(
                            self::TEST_RESOURCE_CLASS, $collectionResource->getResourceIdentifier()
                        ),
                        $grantedActions->getActions()
                    );
            })
        );

        // ----------------------------------------------------------------
        // user 2:
        // manage action
        $this->login(self::CURRENT_USER_IDENTIFIER.'_2');
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            whereIsGrantedAction: AuthorizationService::OWN_ACTION);
        $this->assertCount(1, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceType() === ResourceType::RESOURCE
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_2'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_2'
                    ),
                    $grantedActions->getActions()
                );
        }));
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            resourceType: ResourceType::RESOURCE_GROUP,
            whereIsGrantedAction: AuthorizationService::OWN_ACTION
        );
        $this->assertCount(0, $usersResourceActions);

        // any action
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS);
        $this->assertCount(2, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_2'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_2'
                    ),
                    $grantedActions->getActions()
                );
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER;
        }));
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            resourceType: ResourceType::RESOURCE_GROUP
        );
        $this->assertCount(0, $usersResourceActions);

        // ----------------------------------------------------------------
        // user 3:
        // manage action
        $this->login(self::CURRENT_USER_IDENTIFIER.'_3');
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            whereIsGrantedAction: AuthorizationService::OWN_ACTION);
        $this->assertCount(2, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_3'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_3'
                    ),
                    $grantedActions->getActions()
                );
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_4'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_4'
                    ),
                    $grantedActions->getActions()
                );
        }));
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            resourceType: ResourceType::RESOURCE_GROUP,
            whereIsGrantedAction: AuthorizationService::OWN_ACTION
        );
        $this->assertCount(0, $usersResourceActions);

        // any action
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS);
        $this->assertCount(4, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_3'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_3'
                    ),
                    $grantedActions->getActions()
                );
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_4'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_4'
                    ),
                    $grantedActions->getActions()
                );
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER;
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::UPDATE_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_2';
        }));
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            resourceType: ResourceType::RESOURCE_GROUP,
        );
        $this->assertCount(0, $usersResourceActions);

        // test pagination (page size 3):
        $userResourceActionPage1 = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS, firstResultIndex: 0, maxNumResults: 3);
        $this->assertCount(3, $userResourceActionPage1);
        $userResourceActionPage2 = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS, firstResultIndex: 3, maxNumResults: 3);
        $this->assertCount(1, $userResourceActionPage2);

        $usersResourceActions = array_merge($userResourceActionPage1, $userResourceActionPage2);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_3'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_3'
                    ),
                    $grantedActions->getActions()
                );
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_4'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_4'
                    ),
                    $grantedActions->getActions()
                );
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER;
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::UPDATE_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_2';
        }));

        // ----------------------------------------------------------------
        // user 4:
        // manage action
        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['IS_EMPLOYEE'] = true;
        $this->login(self::CURRENT_USER_IDENTIFIER.'_4', $userAttributes);
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            whereIsGrantedAction: AuthorizationService::OWN_ACTION);
        $this->assertCount(1, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_5'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_5'
                    ),
                    $grantedActions->getActions()
                );
        }));
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            resourceType: ResourceType::RESOURCE_GROUP,
            whereIsGrantedAction: AuthorizationService::OWN_ACTION
        );
        $this->assertCount(0, $usersResourceActions);

        // any action
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS);
        $this->assertCount(4, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_5'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_5'
                    ),
                    $grantedActions->getActions()
                );
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_4';
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER;
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::UPDATE_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_3';
        }));
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            resourceType: ResourceType::RESOURCE_GROUP,
        );
        $this->assertCount(0, $usersResourceActions);

        // test pagination (page size 2):
        $userResourceActionPage1 = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS, firstResultIndex: 0, maxNumResults: 2);
        $this->assertCount(2, $userResourceActionPage1);
        $userResourceActionPage2 = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS, firstResultIndex: 2, maxNumResults: 2);
        $this->assertCount(2, $userResourceActionPage2);
        $userResourceActionPage3 = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS, firstResultIndex: 4, maxNumResults: 2);
        $this->assertCount(0, $userResourceActionPage3);

        $usersResourceActions = array_merge($userResourceActionPage1, $userResourceActionPage2);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_5'
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(
                        self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER.'_5'
                    ),
                    $grantedActions->getActions()
                );
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_4';
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER;
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::UPDATE_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_3';
        }));

        // ----------------------------------------------------------------
        // user 5 (student):
        // manage action
        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['IS_STUDENT'] = true;
        $this->login(self::CURRENT_USER_IDENTIFIER.'_5', $userAttributes);
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            whereIsGrantedAction: AuthorizationService::OWN_ACTION);
        $this->assertCount(0, $usersResourceActions);
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            resourceType: ResourceType::RESOURCE_GROUP,
            whereIsGrantedAction: AuthorizationService::OWN_ACTION
        );
        $this->assertCount(0, $usersResourceActions);

        // read action
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            whereIsGrantedAction: TestResources::READ_ACTION);
        $this->assertCount(1, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $this->isPermutationOf([TestResources::READ_ACTION, TestResources::UPDATE_ACTION, TestResources::DELETE_ACTION], $grantedActions->getActions())
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_5';
        }));
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            resourceType: ResourceType::RESOURCE_GROUP,
            whereIsGrantedAction: TestResources::READ_ACTION
        );
        $this->assertCount(0, $usersResourceActions);

        // test pagination (page size 1):
        $userResourceActionPage1 = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS, firstResultIndex: 0, maxNumResults: 1);
        $this->assertCount(1, $userResourceActionPage1);

        // test pagination (page size 0):
        $userResourceActionPage1 = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS, firstResultIndex: 0, maxNumResults: 0);
        $this->assertCount(0, $userResourceActionPage1);

        // ----------------------------------------------------------------
        // user 6:
        // any action
        $this->login(self::CURRENT_USER_IDENTIFIER.'_6');
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS);
        $this->assertCount(0, $usersResourceActions);
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            resourceType: ResourceType::RESOURCE_GROUP,
        );
        $this->assertCount(0, $usersResourceActions);

        // ----------------------------------------------------------------
        $this->login('controller_user');
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS);
        $this->assertCount(5, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER;
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_2';
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_3';
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_4';
        }));
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_5';
        }));
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            resourceType: ResourceType::RESOURCE_GROUP);
        $this->assertCount(1, $usersResourceActions);
        $this->assertCount(1, $this->selectWhere($usersResourceActions, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getActions() === [TestResources::READ_ACTION]
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_GROUP_IDENTIFIER
                && $grantedActions->getResourceType() === ResourceType::RESOURCE_GROUP;
        }));

        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            whereIsGrantedAction: AuthorizationService::OWN_ACTION
        );
        $this->assertCount(0, $usersResourceActions);
        $usersResourceActions = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
            resourceType: ResourceType::RESOURCE_GROUP,
            whereIsGrantedAction: AuthorizationService::OWN_ACTION
        );
        $this->assertCount(0, $usersResourceActions);

        // ----------------------------------------------------------------
        $this->login(null);
        $this->assertEmpty($this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS));
    }

    public function testGetGrantedActionsCollectionForCurrentUserWithCommonResourceAttributes(): void
    {
        $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER,
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );
        $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS_2,
            self::TEST_RESOURCE_IDENTIFIER,
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );
        $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER,
            resourceType: ResourceType::RESOURCE_GROUP,
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );
        $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS_2,
            self::TEST_RESOURCE_IDENTIFIER_2,
            resourceType: ResourceType::RESOURCE_GROUP,
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );

        $grantedActionsCollection = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            self::TEST_RESOURCE_CLASS,
        );
        $this->assertCount(1, $grantedActionsCollection);
        $this->assertCount(1, $this->selectWhere($grantedActionsCollection, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER),
                    $grantedActions->getActions()
                );
        }));

        $grantedActionsCollection = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            resourceIdentifier: self::TEST_RESOURCE_IDENTIFIER
        );
        $this->assertCount(2, $grantedActionsCollection);
        $this->assertCount(1, $this->selectWhere($grantedActionsCollection, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER),
                    $grantedActions->getActions()
                );
        }));
        $this->assertCount(1, $this->selectWhere($grantedActionsCollection, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS_2
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(self::TEST_RESOURCE_CLASS_2, self::TEST_RESOURCE_IDENTIFIER),
                    $grantedActions->getActions()
                );
        }));

        $grantedActionsCollection = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            resourceIdentifier: self::TEST_RESOURCE_IDENTIFIER,
            resourceType: null
        );
        $this->assertCount(3, $grantedActionsCollection);
        $this->assertCount(1, $this->selectWhere($grantedActionsCollection, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER
                && $grantedActions->getResourceType() === ResourceType::RESOURCE
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER),
                    $grantedActions->getActions()
                );
        }));
        $this->assertCount(1, $this->selectWhere($grantedActionsCollection, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS_2
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER
                && $grantedActions->getResourceType() === ResourceType::RESOURCE
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(self::TEST_RESOURCE_CLASS_2, self::TEST_RESOURCE_IDENTIFIER),
                    $grantedActions->getActions()
                );
        }));
        $this->assertCount(1, $this->selectWhere($grantedActionsCollection, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER
                && $grantedActions->getResourceType() === ResourceType::RESOURCE_GROUP
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER),
                    $grantedActions->getActions()
                );
        }));

        $grantedActionsCollection = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            resourceType: ResourceType::RESOURCE
        );
        $this->assertCount(2, $grantedActionsCollection);
        $this->assertCount(1, $this->selectWhere($grantedActionsCollection, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER
                && $grantedActions->getResourceType() === ResourceType::RESOURCE
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER),
                    $grantedActions->getActions()
                );
        }));
        $this->assertCount(1, $this->selectWhere($grantedActionsCollection, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS_2
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER
                && $grantedActions->getResourceType() === ResourceType::RESOURCE
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(self::TEST_RESOURCE_CLASS_2, self::TEST_RESOURCE_IDENTIFIER),
                    $grantedActions->getActions()
                );
        }));

        $grantedActionsCollection = $this->authorizationService->getGrantedActionsCollectionForCurrentUser(
            resourceType: ResourceType::RESOURCE_GROUP
        );
        $this->assertCount(2, $grantedActionsCollection);
        $this->assertCount(1, $this->selectWhere($grantedActionsCollection, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER
                && $grantedActions->getResourceType() === ResourceType::RESOURCE_GROUP
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER),
                    $grantedActions->getActions()
                );
        }));
        $this->assertCount(1, $this->selectWhere($grantedActionsCollection, function (GrantedActions $grantedActions) {
            return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS_2
                && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER_2
                && $grantedActions->getResourceType() === ResourceType::RESOURCE_GROUP
                && $this->isPermutationOf(
                    self::getAvailableResourceClassActions(self::TEST_RESOURCE_CLASS_2, self::TEST_RESOURCE_IDENTIFIER_2),
                    $grantedActions->getActions()
                );
        }));
    }

    public function testGetGrantedActionsCollectionForCurrentUserOrderByAuthorizationResource(): void
    {
        // add grants unordered by resource to see if the result is ordered by resource (which the granted actions collection logic
        // depends on)
        $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER,
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );
        $rag2 = $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER_2,
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER
        );
        $rag3 = $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER.'_3',
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER
        );
        $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            resourceType: ResourceType::RESOURCE_GROUP,
            action: TestResources::UPDATE_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );

        $this->testEntityManager->addResourceToResourceGroup(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_GROUP_IDENTIFIER,
            self::TEST_RESOURCE_IDENTIFIER_2
        );

        $this->testEntityManager->addResourceActionGrant($rag2->getAuthorizationResource(),
            action: TestResources::READ_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );
        $this->testEntityManager->addResourceActionGrant($rag3->getAuthorizationResource(),
            action: TestResources::WRITE_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );

        $grantedActionsCollection = $this->authorizationService->getGrantedActionsCollectionForCurrentUser();
        $this->assertCount(3, $grantedActionsCollection);

        $this->assertCount(1, $this->selectWhere($grantedActionsCollection,
            function (GrantedActions $grantedActions) {
                return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                    && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER
                    && $this->isPermutationOf(
                        self::getAvailableResourceClassActions(
                            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER
                        ),
                        $grantedActions->getActions()
                    );
            }
        ));
        $this->assertCount(1, $this->selectWhere($grantedActionsCollection,
            function (GrantedActions $grantedActions) {
                return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                    && $this->isPermutationOf([
                        TestResources::READ_ACTION,
                        TestResources::UPDATE_ACTION,
                    ], $grantedActions->getActions())
                    && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER_2;
            }
        ));
        $this->assertCount(1, $this->selectWhere($grantedActionsCollection,
            function (GrantedActions $grantedActions) {
                return $grantedActions->getResourceClass() === self::TEST_RESOURCE_CLASS
                    && $grantedActions->getActions() === [TestResources::WRITE_ACTION]
                    && $grantedActions->getResourceIdentifier() === self::TEST_RESOURCE_IDENTIFIER.'_3';
            }
        ));
    }

    public function testIsCurrentUserGrantedItemActionWithManageGrant(): void
    {
        $resource = $this->testEntityManager->addAuthorizationResource(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);

        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            ResourceActionGrantService::OWN_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            TestResources::READ_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            'foo'));

        $this->testEntityManager->addResourceActionGrant($resource,
            ResourceActionGrantService::OWN_ACTION, self::CURRENT_USER_IDENTIFIER);

        $this->assertTrue($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            ResourceActionGrantService::OWN_ACTION));
        $this->assertTrue($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            ResourceActionGrantService::OWN_ACTION, ResourceType::RESOURCE));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            ResourceActionGrantService::OWN_ACTION, ResourceType::RESOURCE_GROUP));
        $this->assertTrue($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            TestResources::READ_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            'foo'));

        $resourceGroup = $this->testEntityManager->addAuthorizationResource(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->testEntityManager->addResourceActionGrant($resourceGroup,
            ResourceActionGrantService::OWN_ACTION, self::CURRENT_USER_IDENTIFIER);

        $this->assertTrue($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceActionGrantService::OWN_ACTION, ResourceType::RESOURCE_GROUP));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceActionGrantService::OWN_ACTION, ResourceType::RESOURCE));

        $this->login(self::CURRENT_USER_IDENTIFIER.'_2');
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            ResourceActionGrantService::OWN_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            TestResources::READ_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            'foo'));
    }

    public function testIsCurrentUserGrantedItemActionWithReadGrant(): void
    {
        $resource = $this->testEntityManager->addAuthorizationResource(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);

        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            ResourceActionGrantService::OWN_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            TestResources::READ_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            'foo'));

        $this->testEntityManager->addResourceActionGrant($resource,
            TestResources::READ_ACTION,
            self::CURRENT_USER_IDENTIFIER);

        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            ResourceActionGrantService::OWN_ACTION));
        $this->assertTrue($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            TestResources::READ_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            TestResources::READ_ACTION, ResourceType::RESOURCE_GROUP));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            'foo'));

        $resourceGroup = $this->testEntityManager->addAuthorizationResource(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->testEntityManager->addResourceActionGrant($resourceGroup,
            TestResources::READ_ACTION, self::CURRENT_USER_IDENTIFIER);

        $this->assertTrue($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_GROUP_IDENTIFIER,
            TestResources::READ_ACTION, ResourceType::RESOURCE_GROUP));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_GROUP_IDENTIFIER,
            TestResources::READ_ACTION, ResourceType::RESOURCE));

        $this->login(self::CURRENT_USER_IDENTIFIER.'_2');
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            ResourceActionGrantService::OWN_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            TestResources::READ_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            'foo'));
    }

    public function testIsCurrentUserGrantedCollectionActionWithManageGrant(): void
    {
        $resource = $this->testEntityManager->addAuthorizationResource(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);

        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            ResourceActionGrantService::OWN_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            TestResources::CREATE_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            'foo'));

        $this->testEntityManager->addResourceActionGrant($resource,
            ResourceActionGrantService::OWN_ACTION, self::CURRENT_USER_IDENTIFIER);

        $this->assertTrue($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            ResourceActionGrantService::OWN_ACTION));
        $this->assertTrue($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            TestResources::CREATE_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            TestResources::CREATE_ACTION, ResourceType::RESOURCE_GROUP));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            'foo'));

        $collectionResourceGroup = $this->testEntityManager->addAuthorizationResource(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->testEntityManager->addResourceActionGrant($collectionResourceGroup,
            ResourceActionGrantService::OWN_ACTION, self::CURRENT_USER_IDENTIFIER);
        $this->assertTrue($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceActionGrantService::OWN_ACTION, ResourceType::RESOURCE_GROUP));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceActionGrantService::OWN_ACTION, ResourceType::RESOURCE));

        $this->login(self::CURRENT_USER_IDENTIFIER.'_2');
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            ResourceActionGrantService::OWN_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            TestResources::CREATE_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            'foo'));
    }

    public function testIsCurrentUserGrantedCollectionActionWithCreateGrant(): void
    {
        $resource = $this->testEntityManager->addAuthorizationResource(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);

        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            ResourceActionGrantService::OWN_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            TestResources::CREATE_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            TestResources::READ_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            'foo'));

        $this->testEntityManager->addResourceActionGrant($resource,
            TestResources::CREATE_ACTION,
            self::CURRENT_USER_IDENTIFIER);

        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            ResourceActionGrantService::OWN_ACTION));
        $this->assertTrue($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            TestResources::CREATE_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            TestResources::CREATE_ACTION, ResourceType::RESOURCE_GROUP));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            TestResources::READ_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            'foo'));

        $collectionResourceGroup = $this->testEntityManager->addAuthorizationResource(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE_GROUP);
        $this->testEntityManager->addResourceActionGrant($collectionResourceGroup,
            TestResources::CREATE_ACTION, self::CURRENT_USER_IDENTIFIER);

        $this->assertTrue($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            TestResources::CREATE_ACTION, ResourceType::RESOURCE_GROUP));

        $this->login(self::CURRENT_USER_IDENTIFIER.'_2');
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            ResourceActionGrantService::OWN_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            TestResources::READ_ACTION));
        $this->assertFalse($this->authorizationService->isCurrentUserGranted(
            TestResources::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            'foo'));
    }

    public function testGetResourceActionGrantsForResourceClassAndIdentifier(): void
    {
        $userGroup = $this->testEntityManager->addUserGroup();
        $resource = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER);
        $resourceCollection = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);

        $rag_1_manage = $this->testEntityManager->addResourceActionGrant(
            $resource,
            AuthorizationService::OWN_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER);
        $rag_1_read = $this->testEntityManager->addResourceActionGrant(
            $resource,
            TestResources::READ_ACTION,
            userGroup: $userGroup,
        );
        $rag_coll_create = $this->testEntityManager->addResourceActionGrant(
            $resourceCollection,
            TestResources::CREATE_ACTION,
            dynamicUserGroupIdentifier: 'everybody');

        $rags = $this->authorizationService->getResourceActionGrantsForResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertCount(2, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_1_manage);
        $this->assertContainsResourceActionGrant($rags, $rag_1_read);

        $rags = $this->authorizationService->getResourceActionGrantsForResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertCount(2, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_coll_create);
        $this->assertCount(1, $this->selectWhere($rags,
            function (ResourceActionGrant $rag): bool {
                return $rag->getAction() === AuthorizationService::OWN_ACTION
                    && $rag->getResourceClass() === self::TEST_RESOURCE_CLASS
                    && $rag->getResourceIdentifier() === AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER
                    && $rag->getUserIdentifier() === null
                    && $rag->getUserGroup() === null
                    && $rag->getDynamicUserGroupIdentifier() === AuthorizationService::RESOURCE_COLLECTION_OWNER_POLICY_PREFIX.self::TEST_RESOURCE_CLASS;
            }));
    }

    public function testGetResourceActionGrantsForResourceClassAndIdentifierWithRoles(): void
    {
        $userGroup = $this->testEntityManager->addUserGroup();
        $resource = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $resourceCollection = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);

        $roleManager = $this->internalResourceActionGrantService->addOrUpdateRole([],
            [
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, AuthorizationService::OWN_ACTION, ResourceActionGrantService::ITEM_ACTION_TYPE),
                // add some noise:
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS_2, TestResources::UPDATE_ACTION, ResourceActionGrantService::ITEM_ACTION_TYPE),
            ]);
        $roleEditor = $this->internalResourceActionGrantService->addOrUpdateRole([],
            [
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::READ_ACTION, ResourceActionGrantService::ITEM_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::WRITE_ACTION, ResourceActionGrantService::ITEM_ACTION_TYPE),
                // add some noise
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS_2, TestResources::DELETE_ACTION, ResourceActionGrantService::ITEM_ACTION_TYPE),
            ]
        );
        $roleCreator = $this->internalResourceActionGrantService->addOrUpdateRole([],
            [
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::CREATE_ACTION, ResourceActionGrantService::COLLECTION_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::READ_ACTION, ResourceActionGrantService::COLLECTION_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::DELETE_ACTION, ResourceActionGrantService::ITEM_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS_2, TestResources::DELETE_ALL_ACTION, ResourceActionGrantService::COLLECTION_ACTION_TYPE),
            ]
        );

        $rag_1_manager = $this->testEntityManager->addResourceActionGrant($resource,
            userIdentifier: self::CURRENT_USER_IDENTIFIER,
            roleIdentifier: $roleManager->getIdentifier()
        );
        $rag_1_reader = $this->testEntityManager->addResourceActionGrant($resource,
            userGroup: $userGroup,
            roleIdentifier: $roleEditor->getIdentifier()
        );
        $rag_1_write = $this->testEntityManager->addResourceActionGrant($resource,
            action: TestResources::WRITE_ACTION,
            dynamicUserGroupIdentifier: 'everybody'
        );
        $rag_coll_mangage = $this->testEntityManager->addResourceActionGrant($resourceCollection,
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER,
        );
        $rag_coll_creator = $this->testEntityManager->addResourceActionGrant($resourceCollection,
            dynamicUserGroupIdentifier: 'everybody',
            roleIdentifier: $roleCreator->getIdentifier()
        );
        $rag_coll_create = $this->testEntityManager->addResourceActionGrant($resourceCollection,
            action: TestResources::CREATE_ACTION,
            userGroup: $userGroup
        );

        $rags = $this->authorizationService->getResourceActionGrantsForResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertCount(3, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_1_manager);
        $this->assertContainsResourceActionGrant($rags, $rag_1_reader);
        $this->assertContainsResourceActionGrant($rags, $rag_1_write);
        $rags = $this->authorizationService->getResourceActionGrantsForResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);

        $rags = $this->authorizationService->getResourceActionGrantsForResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertCount(4, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_coll_mangage);
        $this->assertContainsResourceActionGrant($rags, $rag_coll_creator);
        $this->assertContainsResourceActionGrant($rags, $rag_coll_create);
        $this->assertCount(1, $this->selectWhere($rags,
            function (ResourceActionGrant $rag): bool {
                return $rag->getAction() === AuthorizationService::OWN_ACTION
                    && $rag->getResourceClass() === self::TEST_RESOURCE_CLASS
                    && $rag->getResourceIdentifier() === AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER
                    && $rag->getUserIdentifier() === null
                    && $rag->getUserGroup() === null
                    && $rag->getDynamicUserGroupIdentifier() === AuthorizationService::RESOURCE_COLLECTION_OWNER_POLICY_PREFIX.self::TEST_RESOURCE_CLASS;
            }));
    }

    public function testGetGrantedResourceActionsForCurrentForGroupItemResource(): void
    {
        $userGroup = $this->testEntityManager->addUserGroup();
        $this->testEntityManager->addUserGroupMember($userGroup, self::ANOTHER_USER_IDENTIFIER);

        $groupItemResource = $this->testEntityManager->addAuthorizationResource(
            AuthorizationService::GROUP_RESOURCE_CLASS, $userGroup->getIdentifier());

        $roleGroupManager = $this->internalResourceActionGrantService->addOrUpdateRole(
            ['en' => 'Group Manager', 'de' => 'Gruppenverwalter'],
            [
                ResourceActionGrantService::createRoleAction(
                    AuthorizationService::GROUP_RESOURCE_CLASS, AuthorizationService::OWN_ACTION, ResourceActionGrantService::ITEM_ACTION_TYPE),
                // add some noise:
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::READ_ACTION, ResourceActionGrantService::ITEM_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    AuthorizationService::GROUP_RESOURCE_CLASS, AuthorizationService::CREATE_GROUPS_ACTION, ResourceActionGrantService::COLLECTION_ACTION_TYPE),
            ]);

        $this->testEntityManager->addResourceActionGrant($groupItemResource,
            userIdentifier: self::CURRENT_USER_IDENTIFIER,
            roleIdentifier: $roleGroupManager->getIdentifier());
        $this->testEntityManager->addResourceActionGrant($groupItemResource,
            action: AuthorizationService::ADD_GROUP_MEMBERS_GROUP_ACTION,
            userGroup: $userGroup);

        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            AuthorizationService::GROUP_RESOURCE_CLASS, $userGroup->getIdentifier());
        $this->assertEquals(AuthorizationService::GROUP_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals($userGroup->getIdentifier(), $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf(
            self::getAvailableResourceClassActions(
                AuthorizationService::GROUP_RESOURCE_CLASS, $userGroup->getIdentifier()),
            $grantedActions->getActions());

        $this->login(self::ANOTHER_USER_IDENTIFIER);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            AuthorizationService::GROUP_RESOURCE_CLASS, $userGroup->getIdentifier());
        $this->assertEquals(AuthorizationService::GROUP_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals($userGroup->getIdentifier(), $grantedActions->getResourceIdentifier());
        $this->assertEquals([AuthorizationService::ADD_GROUP_MEMBERS_GROUP_ACTION], $grantedActions->getActions());
    }

    public function testGetGrantedResourceActionsForCurrentForGroupCollectionResource(): void
    {
        $roleGroupCreator = $this->internalResourceActionGrantService->addOrUpdateRole(
            ['en' => 'Group Creator', 'de' => 'Gruppenersteller'],
            [
                ResourceActionGrantService::createRoleAction(
                    AuthorizationService::GROUP_RESOURCE_CLASS,
                    AuthorizationService::CREATE_GROUPS_ACTION,
                    ResourceActionGrantService::COLLECTION_ACTION_TYPE),
            ]
        );

        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            AuthorizationService::GROUP_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertNull($grantedActions);

        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['MAY_CREATE_GROUPS'] = true;
        $this->login(self::CURRENT_USER_IDENTIFIER, $userAttributes);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            AuthorizationService::GROUP_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals(AuthorizationService::GROUP_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf(
            self::getAvailableResourceClassActions(AuthorizationService::GROUP_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER),
            $grantedActions->getActions()
        );

        $groupCollectionResource = $this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
            AuthorizationService::GROUP_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);

        $this->testEntityManager->addResourceActionGrant($groupCollectionResource,
            action: AuthorizationService::CREATE_GROUPS_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER);
        $this->testEntityManager->addResourceActionGrant($groupCollectionResource,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER,
            roleIdentifier: $roleGroupCreator->getIdentifier());

        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            AuthorizationService::GROUP_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals(AuthorizationService::GROUP_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertIsPermutationOf(
            self::getAvailableResourceClassActions(AuthorizationService::GROUP_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER),
            $grantedActions->getActions()
        );

        // ----------------------------------------------------------------
        // another user:
        $this->login(self::ANOTHER_USER_IDENTIFIER);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            AuthorizationService::GROUP_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertEquals(AuthorizationService::GROUP_RESOURCE_CLASS, $grantedActions->getResourceClass());
        $this->assertEquals(AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER, $grantedActions->getResourceIdentifier());
        $this->assertEquals(
            [AuthorizationService::CREATE_GROUPS_ACTION],
            $grantedActions->getActions()
        );

        // ----------------------------------------------------------------
        // user 3:
        $this->login(self::CURRENT_USER_IDENTIFIER.'_3');
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            AuthorizationService::GROUP_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertNull($grantedActions);

        // ----------------------------------------------------------------
        $this->login(null);
        $grantedActions = $this->authorizationService->getGrantedActionsForCurrentUser(
            AuthorizationService::GROUP_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertNull($grantedActions);
    }

    public function testGetDynamicGroupsCurrentUserIsAuthorizedToRead(): void
    {
        $dynamicGroups = $this->authorizationService->getDynamicGroupsCurrentUserIsAuthorizedToRead();
        $this->assertCount(3, $dynamicGroups);
        $this->assertContains('students', $dynamicGroups);
        $this->assertContains('employees', $dynamicGroups);
        $this->assertContains('everybody', $dynamicGroups);
    }

    public function testGetResourceActionGrantByIdentifierIfGranted(): void
    {
        $ragOwn = $this->addResourceAndOwnerGrantToTestDB(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            self::CURRENT_USER_IDENTIFIER
        );

        $ragOwnPersistence = $this->authorizationService->getResourceActionGrantByIdentifierIfGranted($ragOwn->getIdentifier());
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $ragOwnPersistence->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $ragOwnPersistence->getResourceIdentifier());
        $this->assertEquals(AuthorizationService::OWN_ACTION, $ragOwnPersistence->getAction());
        $this->assertEquals(self::CURRENT_USER_IDENTIFIER, $ragOwnPersistence->getUserIdentifier());
        $this->assertIsPermutationOf(
            ['create_grants', 'delete'],
            $ragOwnPersistence->getGrantedActions()
        );

        $ragRead = $this->addGrant($ragOwn->getAuthorizationResource(),
            action: TestResources::READ_ACTION,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER
        );

        $ragReadPersistence = $this->authorizationService->getResourceActionGrantByIdentifierIfGranted($ragRead->getIdentifier());
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $ragReadPersistence->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $ragReadPersistence->getResourceIdentifier());
        $this->assertEquals(TestResources::READ_ACTION, $ragReadPersistence->getAction());
        $this->assertEquals(self::ANOTHER_USER_IDENTIFIER, $ragReadPersistence->getUserIdentifier());
        $this->assertIsPermutationOf(
            ['create_grants', 'delete'],
            $ragReadPersistence->getGrantedActions()
        );

        $ragReadSharable = $this->addGrant($ragOwn->getAuthorizationResource(),
            action: TestResources::READ_ACTION,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER,
            shareable: true
        );

        $ragReadSharablePersistence = $this->authorizationService->getResourceActionGrantByIdentifierIfGranted($ragReadSharable->getIdentifier());
        $this->assertEquals(self::TEST_RESOURCE_CLASS, $ragReadSharablePersistence->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $ragReadSharablePersistence->getResourceIdentifier());
        $this->assertEquals(TestResources::READ_ACTION, $ragReadSharablePersistence->getAction());
        $this->assertEquals(self::ANOTHER_USER_IDENTIFIER, $ragReadSharablePersistence->getUserIdentifier());
        $this->assertIsPermutationOf(
            ['create_grants', 'delete'],
            $ragReadSharablePersistence->getGrantedActions()
        );

        try {
            $this->authorizationService->getResourceActionGrantByIdentifierIfGranted(Uuid::v7()->toRfc4122());
            $this->fail('Expected exception not thrown');
        } catch (ApiError $apiError) {
            $this->assertEquals(Response::HTTP_FORBIDDEN, $apiError->getStatusCode());
        }

        try {
            $this->authorizationService->getResourceActionGrantByIdentifierIfGranted('non-uuid-identifier');
            $this->fail('Expected exception not thrown');
        } catch (ApiError $apiError) {
            $this->assertEquals(Response::HTTP_FORBIDDEN, $apiError->getStatusCode());
        }

        $this->login(self::ANOTHER_USER_IDENTIFIER);

        try {
            $this->authorizationService->getResourceActionGrantByIdentifierIfGranted($ragOwn->getIdentifier());
            $this->fail('Expected exception not thrown');
        } catch (ApiError $exception) {
            $this->assertEquals(Response::HTTP_FORBIDDEN, $exception->getStatusCode());
        }

        $ragReadPersistence = $this->authorizationService->getResourceActionGrantByIdentifierIfGranted($ragRead->getIdentifier());
        $this->assertIsPermutationOf(
            [],
            $ragReadPersistence->getGrantedActions()
        );

        $ragReadSharablePersistence = $this->authorizationService->getResourceActionGrantByIdentifierIfGranted($ragReadSharable->getIdentifier());
        $this->assertIsPermutationOf(
            ['share'],
            $ragReadSharablePersistence->getGrantedActions()
        );

        try {
            $this->authorizationService->getResourceActionGrantByIdentifierIfGranted(Uuid::v7()->toRfc4122());
            $this->fail('Expected exception not thrown');
        } catch (ApiError $exception) {
            $this->assertEquals(Response::HTTP_FORBIDDEN, $exception->getStatusCode());
        }

        try {
            $this->authorizationService->getResourceActionGrantByIdentifierIfGranted('non-uuid-identifier');
            $this->fail('Expected exception not thrown');
        } catch (ApiError $exception) {
            $this->assertEquals(Response::HTTP_FORBIDDEN, $exception->getStatusCode());
        }
    }

    public function testGetResourceActionsGrantsUserIsAuthorizedToReadWithoutResourceGroups(): void
    {
        $roleEditor = $this->internalResourceActionGrantService->addOrUpdateRole([],
            [
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::READ_ACTION, ResourceActionGrantService::ITEM_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::UPDATE_ACTION, ResourceActionGrantService::ITEM_ACTION_TYPE),
                // add some noise
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS_2, TestResources::UPDATE_ACTION, ResourceActionGrantService::ITEM_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::CREATE_ACTION, ResourceActionGrantService::COLLECTION_ACTION_TYPE),
            ]);

        $roleCreator = $this->internalResourceActionGrantService->addOrUpdateRole([],
            [
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::CREATE_ACTION, ResourceActionGrantService::COLLECTION_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::READ_ACTION, ResourceActionGrantService::ITEM_ACTION_TYPE),
                // add some noise
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS_2, TestResources::DELETE_ALL_ACTION, ResourceActionGrantService::COLLECTION_ACTION_TYPE),
            ]
        );

        $userGroup1 = $this->testEntityManager->addUserGroup();
        $userGroup2 = $this->testEntityManager->addUserGroup();

        $this->testEntityManager->addUserGroupMember($userGroup1, self::CURRENT_USER_IDENTIFIER);
        $this->testEntityManager->addUserGroupMember($userGroup2, self::ANOTHER_USER_IDENTIFIER);
        $this->testEntityManager->addUserGroupMember($userGroup2, self::ANOTHER_USER_IDENTIFIER.'_2');

        $resource1 = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $resource2 = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER_2);
        $resource3 = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS_2, self::TEST_RESOURCE_IDENTIFIER);
        $resource4 = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS_2, self::TEST_RESOURCE_IDENTIFIER.'_3');
        $resourceCollection = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS_2, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);

        $resourceGroup = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE_GROUP
        );

        $this->testEntityManager->addResourceToResourceGroup(
            $resourceGroup->getResourceClass(), $resourceGroup->getResourceIdentifier(),
            $resource1->getResourceIdentifier());

        $r1ManageCU = $this->testEntityManager->addResourceActionGrant($resource1,
            AuthorizationService::OWN_ACTION, self::CURRENT_USER_IDENTIFIER);
        $r1EditAU3 = $this->testEntityManager->addResourceActionGrant($resource1,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER.'_3',
            roleIdentifier: $roleEditor->getIdentifier(),
            shareable: true
        );
        $r2ManageG2 = $this->testEntityManager->addResourceActionGrant($resource2,
            AuthorizationService::OWN_ACTION, null, $userGroup2);
        $r2WriteStudents = $this->testEntityManager->addResourceActionGrant($resource2,
            TestResources::UPDATE_ACTION,
            dynamicUserGroupIdentifier: 'students');
        $r3ManageEmployees = $this->testEntityManager->addResourceActionGrant($resource3,
            AuthorizationService::OWN_ACTION,
            dynamicUserGroupIdentifier: 'employees');
        $r3DeleteG1 = $this->testEntityManager->addResourceActionGrant($resource3,
            TestResources::DELETE_ACTION,
            userGroup: $userGroup1);
        $r4ManageAU = $this->testEntityManager->addResourceActionGrant($resource4,
            AuthorizationService::OWN_ACTION,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER);
        $r4UpdateG2 = $this->testEntityManager->addResourceActionGrant($resource4,
            'update',
            userGroup: $userGroup2);
        $rcManageG1 = $this->testEntityManager->addResourceActionGrant($resourceCollection,
            AuthorizationService::OWN_ACTION,
            userGroup: $userGroup1);
        $rcCreateCU = $this->testEntityManager->addResourceActionGrant($resourceCollection,
            TestResources::CREATE_ACTION, self::CURRENT_USER_IDENTIFIER);
        $rcCreatorStudents = $this->testEntityManager->addResourceActionGrant($resourceCollection,
            dynamicUserGroupIdentifier: 'students',
            roleIdentifier: $roleCreator->getIdentifier(),
            shareable: true
        );

        // -------------------------------------------------------------------------------------------
        $resourceActionsGrants = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead();
        $this->assertCount(6, $resourceActionsGrants);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r1ManageCU, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r1EditAU3, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r3DeleteG1, []);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $rcManageG1, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $rcCreateCU, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $rcCreatorStudents, ['create_grants', 'delete']);

        $resourceActionsGrants = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(self::TEST_RESOURCE_CLASS);
        $this->assertCount(2, $resourceActionsGrants);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r1ManageCU, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r1EditAU3, ['create_grants', 'delete']);

        $resourceActionsGrants = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(self::TEST_RESOURCE_CLASS_2);
        $this->assertCount(4, $resourceActionsGrants);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r3DeleteG1, []);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $rcManageG1, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $rcCreateCU, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $rcCreatorStudents, ['create_grants', 'delete']);

        $resourceActionsGrants = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertCount(2, $resourceActionsGrants);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r1ManageCU, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r1EditAU3, ['create_grants', 'delete']);

        $resourceActionsGrants = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS_2, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertCount(1, $resourceActionsGrants);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r3DeleteG1, []);

        $resourceActionsGrants = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS_2, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertCount(3, $resourceActionsGrants);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $rcManageG1, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $rcCreateCU, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $rcCreatorStudents, ['create_grants', 'delete']);

        $resourceActionsGrants = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER_2);
        $this->assertCount(0, $resourceActionsGrants);

        $resourceActionsGrants = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            'resourceClass_foo');
        $this->assertCount(0, $resourceActionsGrants);

        $resourceActionsGrants = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            resourceType: ResourceType::RESOURCE_GROUP
        );
        $this->assertCount(0, $resourceActionsGrants);

        // -------------------------------------------------------------------------------------------
        $this->login(self::ANOTHER_USER_IDENTIFIER);
        $resourceActionsGrants = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead();
        $this->assertCount(4, $resourceActionsGrants);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r2ManageG2, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r2WriteStudents, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r4ManageAU, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r4UpdateG2, ['create_grants', 'delete']);

        // -------------------------------------------------------------------------------------------
        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['IS_EMPLOYEE'] = true;
        $this->login(self::ANOTHER_USER_IDENTIFIER.'_2', $userAttributes);
        $resourceActionsGrants = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead();
        $this->assertCount(5, $resourceActionsGrants);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r2ManageG2, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r2WriteStudents, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r3ManageEmployees, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r3DeleteG1, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r4UpdateG2, []);

        // -------------------------------------------------------------------------------------------
        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['IS_STUDENT'] = true;
        $this->login(self::ANOTHER_USER_IDENTIFIER.'_3', $userAttributes);
        $resourceActionsGrants = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead();
        $this->assertCount(3, $resourceActionsGrants);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r1EditAU3, ['share']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r2WriteStudents, []);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $rcCreatorStudents, ['share']);

        // -------------------------------------------------------------------------------------------
        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['IS_STUDENT'] = true;
        $userAttributes['IS_EMPLOYEE'] = true;
        $this->login(self::ANOTHER_USER_IDENTIFIER.'_4', $userAttributes);
        $resourceActionsGrants = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead();
        $this->assertCount(4, $resourceActionsGrants);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r2WriteStudents, []);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $rcCreatorStudents, ['share']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r3ManageEmployees, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($resourceActionsGrants, $r3DeleteG1, ['create_grants', 'delete']);

        // -------------------------------------------------------------------------------------------
        $this->login(self::ANOTHER_USER_IDENTIFIER.'_foo');
        $resourceActionsGrants = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead();
        $this->assertCount(0, $resourceActionsGrants);

        // ----------------------------------------------------------------
        $this->login(null);
        $resourceActionsGrants = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead();
        $this->assertCount(0, $resourceActionsGrants);
    }

    public function testGetResourceActionsGrantsUserIsAuthorizedToReadWithResourceGroups(): void
    {
        $group1 = $this->testEntityManager->addUserGroup();
        $this->testEntityManager->addUserGroupMember($group1, self::ANOTHER_USER_IDENTIFIER);

        $resource1 = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $resource2 = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER_2);

        // NOTE: remove the already existing collection resource and manage resource collection grant (automatically created)
        $this->internalResourceActionGrantService->removeAuthorizationResourcesByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $resourceCollection = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $resourceGroup = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE_GROUP
        );
        $resourceGroup2 = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER.'_2',
            ResourceType::RESOURCE_GROUP
        );
        $collectionResourceGroup = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            ResourceType::RESOURCE_GROUP
        );

        // parent -> child (resource item)
        $this->testEntityManager->addResourceToResourceGroup(
            $resourceGroup->getResourceClass(), $resourceGroup->getResourceIdentifier(),
            $resource1->getResourceIdentifier());

        // parent -> child (resource item)
        $this->testEntityManager->addResourceToResourceGroup(
            $resourceGroup->getResourceClass(), $resourceGroup->getResourceIdentifier(),
            $resource2->getResourceIdentifier());

        // parent -> child
        $this->testEntityManager->addResourceToResourceGroup(
            $resourceGroup2->getResourceClass(), $resourceGroup2->getResourceIdentifier(),
            $resource1->getResourceIdentifier());

        // parent -> child (resource collection)
        $this->testEntityManager->addResourceToResourceGroup(
            $collectionResourceGroup->getResourceClass(), $collectionResourceGroup->getResourceIdentifier(),
            $resourceCollection->getResourceIdentifier());

        $rag_1_manage = $this->testEntityManager->addResourceActionGrant($resource1,
            AuthorizationService::OWN_ACTION, self::CURRENT_USER_IDENTIFIER);
        $rag_1_read = $this->testEntityManager->addResourceActionGrant(
            $resource1,
            TestResources::READ_ACTION,
            dynamicUserGroupIdentifier: 'employees',
            shareable: true
        );
        $rag_2_manage = $this->testEntityManager->addResourceActionGrant($resource2,
            AuthorizationService::OWN_ACTION, dynamicUserGroupIdentifier: 'students');
        $rag_coll_manage = $this->testEntityManager->addResourceActionGrant($resourceCollection,
            AuthorizationService::OWN_ACTION,
            userGroup: $group1);

        $rag_res_group_1_manage = $this->testEntityManager->addResourceActionGrant($resourceGroup,
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER.'_2');
        $rag_res_group_2_read = $this->testEntityManager->addResourceActionGrant($resourceGroup2,
            TestResources::READ_ACTION,
            dynamicUserGroupIdentifier: 'students',
            shareable: true
        );
        $rag_coll_res_group_create = $this->testEntityManager->addResourceActionGrant($collectionResourceGroup,
            TestResources::CREATE_ACTION,
            userGroup: $group1
        );

        $this->login(self::CURRENT_USER_IDENTIFIER);
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead();
        $this->assertCount(4, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_1_manage, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($rags, $rag_1_read, ['create_grants', 'delete']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_1_manage, $resource1->getResourceIdentifier(), ['create_grants']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_2_read, $resource1->getResourceIdentifier(), ['create_grants']);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            resourceType: ResourceType::RESOURCE
        );
        $this->assertCount(4, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_1_manage, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($rags, $rag_1_read, ['create_grants', 'delete']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_1_manage, $resource1->getResourceIdentifier(), ['create_grants']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_2_read, $resource1->getResourceIdentifier(), ['create_grants']);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            resourceType: ResourceType::RESOURCE_GROUP
        );
        $this->assertCount(0, $rags);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(self::TEST_RESOURCE_CLASS);
        $this->assertCount(4, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_1_manage, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($rags, $rag_1_read, ['create_grants', 'delete']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_1_manage, $resource1->getResourceIdentifier(), ['create_grants']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_2_read, $resource1->getResourceIdentifier(), ['create_grants']);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertCount(4, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_1_manage, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($rags, $rag_1_read, ['create_grants', 'delete']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_1_manage, $resource1->getResourceIdentifier(), ['create_grants']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_2_read, $resource1->getResourceIdentifier(), ['create_grants']);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            resourceType: ResourceType::RESOURCE
        );
        $this->assertCount(4, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_1_manage, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($rags, $rag_1_read, ['create_grants', 'delete']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_1_manage, $resource1->getResourceIdentifier(), ['create_grants']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_2_read, $resource1->getResourceIdentifier(), ['create_grants']);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            resourceType: ResourceType::RESOURCE_GROUP
        );
        $this->assertCount(0, $rags);

        // -------------------------------------------------------------------------------------------
        $this->login(self::ANOTHER_USER_IDENTIFIER);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead();
        $this->assertCount(3, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_coll_manage, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($rags, $rag_coll_res_group_create, []);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_coll_res_group_create, $resourceCollection->getResourceIdentifier(), ['create_grants']);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            resourceType: ResourceType::RESOURCE
        );
        $this->assertCount(2, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_coll_manage, ['create_grants', 'delete']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_coll_res_group_create, $resourceCollection->getResourceIdentifier(), ['create_grants']);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            resourceType: ResourceType::RESOURCE_GROUP
        );
        $this->assertCount(1, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_coll_res_group_create, []);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(self::TEST_RESOURCE_CLASS);
        $this->assertCount(3, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_coll_manage, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($rags, $rag_coll_res_group_create, []);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_coll_res_group_create, $resourceCollection->getResourceIdentifier(), ['create_grants']);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertCount(3, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_coll_manage, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($rags, $rag_coll_res_group_create, []);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_coll_res_group_create, $resourceCollection->getResourceIdentifier(), ['create_grants']);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            resourceType: ResourceType::RESOURCE
        );
        $this->assertCount(2, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_coll_manage, ['create_grants', 'delete']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_coll_res_group_create, $resourceCollection->getResourceIdentifier(), ['create_grants']);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            resourceType: ResourceType::RESOURCE_GROUP
        );
        $this->assertCount(1, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_coll_res_group_create, []);

        // -------------------------------------------------------------------------------------------
        $this->login(self::ANOTHER_USER_IDENTIFIER.'_2');
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead();
        $this->assertCount(7, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_res_group_1_manage, ['create_grants', 'delete']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_1_manage, $resource1->getResourceIdentifier(), ['create_grants']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_1_manage, $resource2->getResourceIdentifier(), ['create_grants']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_2_read, $resource1->getResourceIdentifier(), ['create_grants']);
        $this->assertContainsResourceActionGrant($rags, $rag_1_manage, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($rags, $rag_1_read, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($rags, $rag_2_manage, ['create_grants', 'delete']);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            resourceType: ResourceType::RESOURCE
        );
        $this->assertCount(6, $rags);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_1_manage, $resource1->getResourceIdentifier(), ['create_grants']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_1_manage, $resource2->getResourceIdentifier(), ['create_grants']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_2_read, $resource1->getResourceIdentifier(), ['create_grants']);
        $this->assertContainsResourceActionGrant($rags, $rag_1_manage, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($rags, $rag_1_read, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($rags, $rag_2_manage, ['create_grants', 'delete']);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            resourceType: ResourceType::RESOURCE_GROUP
        );
        $this->assertCount(1, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_res_group_1_manage, ['create_grants', 'delete']);

        // test pagination:
        $ragPage1 = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            firstResultIndex: 0,
            maxNumResults: 5
        );
        $this->assertCount(5, $ragPage1);
        $ragPage2 = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            firstResultIndex: 5,
            maxNumResults: 5
        );
        $this->assertCount(2, $ragPage2);
        $rags = array_merge($ragPage1, $ragPage2);
        $this->assertCount(7, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_res_group_1_manage, ['create_grants', 'delete']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_1_manage, $resource1->getResourceIdentifier(), ['create_grants']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_1_manage, $resource2->getResourceIdentifier(), ['create_grants']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_2_read, $resource1->getResourceIdentifier(), ['create_grants']);
        $this->assertContainsResourceActionGrant($rags, $rag_1_manage, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($rags, $rag_1_read, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($rags, $rag_2_manage, ['create_grants', 'delete']);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER);
        $this->assertCount(4, $rags);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_1_manage, $resource1->getResourceIdentifier(), ['create_grants']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_2_read, $resource1->getResourceIdentifier(), ['create_grants']);
        $this->assertContainsResourceActionGrant($rags, $rag_1_manage, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($rags, $rag_1_read, ['create_grants', 'delete']);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            resourceType: ResourceType::RESOURCE);
        $this->assertCount(4, $rags);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_1_manage, $resource1->getResourceIdentifier(), ['create_grants']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_2_read, $resource1->getResourceIdentifier(), ['create_grants']);
        $this->assertContainsResourceActionGrant($rags, $rag_1_manage, ['create_grants', 'delete']);
        $this->assertContainsResourceActionGrant($rags, $rag_1_read, ['create_grants', 'delete']);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            resourceType: ResourceType::RESOURCE_GROUP);
        $this->assertCount(0, $rags);

        // -------------------------------------------------------------------------------------------
        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['IS_STUDENT'] = true;
        $this->login('some_student', $userAttributes);
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead();
        $this->assertCount(4, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_res_group_2_read, ['share']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_2_read, $resource1->getResourceIdentifier(), ['share']);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_1_manage, $resource2->getResourceIdentifier(), ['create_grants']);
        $this->assertContainsResourceActionGrant($rags, $rag_2_manage, ['create_grants', 'delete']);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            resourceType: ResourceType::RESOURCE);
        $this->assertCount(1, $rags);
        $this->assertContainsInheritedResourceActionGrant(
            $rags, $rag_res_group_2_read, $resource1->getResourceIdentifier(), ['share']);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS, self::TEST_RESOURCE_IDENTIFIER,
            resourceType: ResourceType::RESOURCE_GROUP);
        $this->assertCount(0, $rags);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            resourceType: ResourceType::RESOURCE_GROUP);
        $this->assertCount(1, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_res_group_2_read, ['share']);

        // -------------------------------------------------------------------------------------------
        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['IS_EMPLOYEE'] = true;
        $this->login('some_employee', $userAttributes);
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead();
        $this->assertCount(1, $rags);
        $this->assertContainsResourceActionGrant($rags, $rag_1_read, ['share']);

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            resourceType: ResourceType::RESOURCE_GROUP);
        $this->assertCount(0, $rags);

        // ----------------------------------------------------------------
        $this->login(null);
        $resourceActionsGrants = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead();
        $this->assertCount(0, $resourceActionsGrants);
    }

    public function testGetResourceActionGrantsUserIsAuthorizedToReadWithDynamicResourceGroups(): void
    {
        $dynamicResourceGroupGrant =
            $this->testEntityManager->addAuthorizationResourceAndActionGrant(
                self::TEST_RESOURCE_CLASS,
                self::TEST_DYNAMIC_RESOURCE_GROUP_IDENTIFIER,
                resourceType: ResourceType::DYNAMIC_RESOURCE_GROUP,
                userIdentifier: self::CURRENT_USER_IDENTIFIER,
                roleIdentifier: AuthorizationService::OWNER_ROLE_IDENTIFIER
            );

        $dynamicResourceIds = [
            '1',
            '2',
            '3',
        ];

        $this->testResolvingDynamicResourceGroupRequestedEventSubscriber->setMemberResourceIdentifiers(
            self::TEST_RESOURCE_CLASS,
            self::TEST_DYNAMIC_RESOURCE_GROUP_IDENTIFIER,
            $dynamicResourceIds
        );

        $assertContainsInheritedGrants =
            function (array $rags, array $resourceIds, ResourceActionGrant $dynamicResourceGroupGrant) {
                foreach ($resourceIds as $resourceId) {
                    $this->assertContainsInheritedResourceActionGrant(
                        $rags, $dynamicResourceGroupGrant, $resourceId
                    );
                }
            };

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: null
        );
        $this->assertCount(count($dynamicResourceIds) + 1, $rags);
        $assertContainsInheritedGrants($rags, $dynamicResourceIds, $dynamicResourceGroupGrant);
        $this->assertContainsResourceWhere($rags,
            function (ResourceActionGrant $resourceActionGrant) use ($dynamicResourceGroupGrant) {
                return $resourceActionGrant->getIdentifier() === $dynamicResourceGroupGrant->getIdentifier()
                    && $resourceActionGrant->getResourceClass() === self::TEST_RESOURCE_CLASS
                    && $resourceActionGrant->getResourceIdentifier() === self::TEST_DYNAMIC_RESOURCE_GROUP_IDENTIFIER
                    && $resourceActionGrant->getResourceType() === ResourceType::DYNAMIC_RESOURCE_GROUP
                    && $resourceActionGrant->getAction() === $dynamicResourceGroupGrant->getAction();
            }
        );

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: ResourceType::RESOURCE
        );
        $this->assertCount(count($dynamicResourceIds), $rags);
        $assertContainsInheritedGrants($rags, $dynamicResourceIds, $dynamicResourceGroupGrant);

        $this->assertEmpty($this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: ResourceType::RESOURCE_GROUP
        ));

        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            self::TEST_DYNAMIC_RESOURCE_GROUP_IDENTIFIER,
            resourceType: ResourceType::DYNAMIC_RESOURCE_GROUP
        );
        $this->assertCount(1, $rags);
        $this->assertContainsResourceWhere($rags,
            function (ResourceActionGrant $resourceActionGrant) use ($dynamicResourceGroupGrant) {
                return $resourceActionGrant->getIdentifier() === $dynamicResourceGroupGrant->getIdentifier()
                    && $resourceActionGrant->getResourceClass() === self::TEST_RESOURCE_CLASS
                    && $resourceActionGrant->getResourceIdentifier() === self::TEST_DYNAMIC_RESOURCE_GROUP_IDENTIFIER
                    && $resourceActionGrant->getResourceType() === ResourceType::DYNAMIC_RESOURCE_GROUP
                    && $resourceActionGrant->getAction() === $dynamicResourceGroupGrant->getAction();
            }
        );
    }

    public function testGetResourceActionGrantsUserIsAuthorizedToReadWithDynamicResourceGroupsMultipleGrantHolders(): void
    {
        $action = array_keys(TestResources::TEST_RESOURCE_ITEM_ACTIONS)[0];
        $roleIdentifier = $this->addRoleReader(self::TEST_RESOURCE_CLASS)->getIdentifier();

        $singleResourceIds = [
            'r0', // single resource, in dynamic group 1, in static group
            'r1', // single resource, in dynamic group 1 + dynamic group 2
            'r2', // in dynamic group 2
            'r3', // single resource, in static group
        ];
        $dynamicResourceGroupIds = [
            'drg0',
            'drg1',
        ];

        $dynamicResourceGroup0Grant =
            $this->testEntityManager->addAuthorizationResourceAndActionGrant(
                self::TEST_RESOURCE_CLASS,
                $dynamicResourceGroupIds[0],
                resourceType: ResourceType::DYNAMIC_RESOURCE_GROUP,
                userIdentifier: self::CURRENT_USER_IDENTIFIER,
                roleIdentifier: AuthorizationService::OWNER_ROLE_IDENTIFIER
            );
        $this->testResolvingDynamicResourceGroupRequestedEventSubscriber->setMemberResourceIdentifiers(
            self::TEST_RESOURCE_CLASS,
            $dynamicResourceGroupIds[0],
            array_slice($singleResourceIds, 0, 2)
        );

        $dynamicResourceGroup1Grant =
            $this->testEntityManager->addAuthorizationResourceAndActionGrant(
                self::TEST_RESOURCE_CLASS,
                $dynamicResourceGroupIds[1],
                resourceType: ResourceType::DYNAMIC_RESOURCE_GROUP,
                userIdentifier: self::ANOTHER_USER_IDENTIFIER,
                roleIdentifier: $roleIdentifier,
                shareable: true
            );
        $this->testResolvingDynamicResourceGroupRequestedEventSubscriber->setMemberResourceIdentifiers(
            self::TEST_RESOURCE_CLASS,
            $dynamicResourceGroupIds[1],
            array_slice($singleResourceIds, 1, 2)
        );

        $singleResource0Grant = $this->addResourceAndOwnerGrantToTestDB(
            self::TEST_RESOURCE_CLASS,
            $singleResourceIds[0],
            self::ANOTHER_USER_IDENTIFIER.'_2'
        );
        $singleResource1Grant = $this->addResourceAndGrant(
            self::TEST_RESOURCE_CLASS,
            $singleResourceIds[1],
            action: $action,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER.'_2'
        );
        $singleResource3Grant = $this->addResourceAndGrant(
            self::TEST_RESOURCE_CLASS,
            $singleResourceIds[3],
            roleIdentifier: $roleIdentifier,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER.'_2'
        );

        $staticResourceGroupGrant = $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            ResourceType::RESOURCE_GROUP,
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER.'_3'
        );
        $this->testEntityManager->addResourceToResourceGroup(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            $singleResourceIds[0]
        );
        $this->testEntityManager->addResourceToResourceGroup(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            $singleResourceIds[3]
        );

        // ------------------------------------------------------------------
        // current user
        $this->clearCaches();
        $this->assertEmpty($this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS_2,
            resourceIdentifier: null,
            resourceType: null
        ));

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: null
        );

        $this->assertCount(7, $rags);
        $this->assertContainsResourceActionGrant(
            $rags,
            $dynamicResourceGroup0Grant,
            ['create_grants', 'delete']
        );
        foreach (array_slice($singleResourceIds, 0, 2) as $singleResourceId) {
            $this->assertContainsInheritedResourceActionGrant(
                $rags,
                $dynamicResourceGroup0Grant,
                $singleResourceId,
                ['create_grants']
            );
        }
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $dynamicResourceGroup1Grant,
            $singleResourceIds[1],
            ['create_grants']
        );
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource0Grant,
            ['create_grants', 'delete']
        );
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource1Grant,
            ['create_grants', 'delete']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $staticResourceGroupGrant,
            $singleResourceIds[0],
            ['create_grants']
        );

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: $singleResourceIds[0],
            resourceType: null
        );
        // dump(array_map(function($r) { return (string) $r; }, $rags));
        $this->assertCount(3, $rags);
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource0Grant,
            ['create_grants', 'delete']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $dynamicResourceGroup0Grant,
            $singleResourceIds[0],
            ['create_grants']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $staticResourceGroupGrant,
            $singleResourceIds[0],
            ['create_grants']
        );

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: $singleResourceIds[1],
            resourceType: null
        );
        $this->assertCount(3, $rags);
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $dynamicResourceGroup1Grant,
            $singleResourceIds[1],
            ['create_grants']
        );
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource1Grant,
            ['create_grants', 'delete']
        );
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource1Grant,
            ['create_grants', 'delete']
        );

        $this->clearCaches();
        $this->assertEmpty($this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: $singleResourceIds[2],
            resourceType: null
        ));

        $this->clearCaches();
        $this->assertEmpty($this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: $singleResourceIds[3],
            resourceType: null
        ));

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: ResourceType::RESOURCE
        );
        $this->assertCount(6, $rags);
        foreach (array_slice($singleResourceIds, 0, 2) as $singleResourceId) {
            $this->assertContainsInheritedResourceActionGrant(
                $rags,
                $dynamicResourceGroup0Grant,
                $singleResourceId,
                ['create_grants']
            );
        }
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $dynamicResourceGroup1Grant,
            $singleResourceIds[1],
            ['create_grants']
        );
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource0Grant,
            ['create_grants', 'delete']
        );
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource1Grant,
            ['create_grants', 'delete']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $staticResourceGroupGrant,
            $singleResourceIds[0],
            ['create_grants']
        );

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: ResourceType::DYNAMIC_RESOURCE_GROUP
        );
        $this->assertCount(1, $rags);
        $this->assertContainsResourceActionGrant(
            $rags,
            $dynamicResourceGroup0Grant,
            ['create_grants', 'delete']
        );

        $this->clearCaches();
        $this->assertEmpty($this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: ResourceType::RESOURCE_GROUP
        ));

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: $singleResourceIds[0],
            resourceType: ResourceType::RESOURCE
        );
        $this->assertCount(3, $rags);
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource0Grant,
            ['create_grants', 'delete']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $dynamicResourceGroup0Grant,
            $singleResourceIds[0],
            ['create_grants']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $staticResourceGroupGrant,
            $singleResourceIds[0],
            ['create_grants']
        );

        // ----------------------------------------------------------------
        // another user
        $this->login(self::ANOTHER_USER_IDENTIFIER);

        $this->clearCaches();
        $this->assertEmpty($this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS_2,
            resourceIdentifier: null,
            resourceType: null
        ));

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: null
        );
        $this->assertCount(3, $rags);
        $this->assertContainsResourceActionGrant(
            $rags,
            $dynamicResourceGroup1Grant,
            ['share']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $dynamicResourceGroup1Grant,
            $singleResourceIds[1],
            ['share']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $dynamicResourceGroup1Grant,
            $singleResourceIds[2],
            ['share']
        );

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: ResourceType::RESOURCE
        );
        $this->assertCount(2, $rags);
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $dynamicResourceGroup1Grant,
            $singleResourceIds[1],
            ['share']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $dynamicResourceGroup1Grant,
            $singleResourceIds[2],
            ['share']
        );

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: ResourceType::DYNAMIC_RESOURCE_GROUP
        );
        $this->assertCount(1, $rags);
        $this->assertContainsResourceActionGrant(
            $rags,
            $dynamicResourceGroup1Grant,
            ['share']
        );

        $this->clearCaches();
        $this->assertEmpty($this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: ResourceType::RESOURCE_GROUP,
        ));

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: $singleResourceIds[1],
            resourceType: null,
        );
        $this->assertCount(1, $rags);
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $dynamicResourceGroup1Grant,
            $singleResourceIds[1],
            ['share']
        );

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: $singleResourceIds[1],
            resourceType: ResourceType::RESOURCE,
        );
        $this->assertCount(1, $rags);
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $dynamicResourceGroup1Grant,
            $singleResourceIds[1],
            ['share']
        );

        $this->clearCaches();
        $this->assertEmpty($this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: $singleResourceIds[1],
            resourceType: ResourceType::DYNAMIC_RESOURCE_GROUP,
        ));

        // ----------------------------------------------------------------
        // another user 2
        $this->login(self::ANOTHER_USER_IDENTIFIER.'_2');

        $this->clearCaches();
        $this->assertEmpty($this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS_2,
            resourceIdentifier: null,
            resourceType: null
        ));

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: null
        );
        $this->assertCount(5, $rags);
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $dynamicResourceGroup0Grant,
            $singleResourceIds[0],
            ['create_grants']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $staticResourceGroupGrant,
            $singleResourceIds[0],
            ['create_grants']
        );
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource0Grant,
            ['create_grants', 'delete']
        );
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource1Grant,
            []
        );
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource3Grant,
            []
        );

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: $singleResourceIds[0],
            resourceType: null
        );
        $this->assertCount(3, $rags);
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $dynamicResourceGroup0Grant,
            $singleResourceIds[0],
            ['create_grants']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $staticResourceGroupGrant,
            $singleResourceIds[0],
            ['create_grants']
        );
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource0Grant,
            ['create_grants', 'delete']
        );

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: $singleResourceIds[1],
            resourceType: null
        );
        $this->assertCount(1, $rags);
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource1Grant,
            []
        );

        $this->clearCaches();
        $this->assertEmpty($this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: $singleResourceIds[2],
            resourceType: null
        ));

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: $singleResourceIds[3],
            resourceType: null
        );
        $this->assertCount(1, $rags);
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource3Grant,
            []
        );

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: ResourceType::RESOURCE
        );
        $this->assertCount(5, $rags);
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $dynamicResourceGroup0Grant,
            $singleResourceIds[0],
            ['create_grants']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $staticResourceGroupGrant,
            $singleResourceIds[0],
            ['create_grants']
        );
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource0Grant,
            ['create_grants', 'delete']
        );
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource1Grant,
            []
        );
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource3Grant,
            []
        );

        $this->clearCaches();
        $this->assertEmpty($this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: ResourceType::RESOURCE_GROUP
        ));

        $this->clearCaches();
        $this->assertEmpty($this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: ResourceType::DYNAMIC_RESOURCE_GROUP
        ));

        // ----------------------------------------------------------------
        // another user 2
        $this->login(self::ANOTHER_USER_IDENTIFIER.'_3');

        $this->clearCaches();
        $this->assertEmpty($this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS_2,
            resourceIdentifier: null,
            resourceType: null
        ));

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: null
        );
        $this->assertCount(6, $rags);
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource0Grant,
            ['create_grants', 'delete']
        );
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource3Grant,
            ['create_grants', 'delete']
        );
        $this->assertContainsResourceActionGrant(
            $rags,
            $staticResourceGroupGrant,
            ['create_grants', 'delete']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $staticResourceGroupGrant,
            $singleResourceIds[0],
            ['create_grants']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $staticResourceGroupGrant,
            $singleResourceIds[3],
            ['create_grants']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $dynamicResourceGroup0Grant,
            $singleResourceIds[0],
            ['create_grants']
        );

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: ResourceType::RESOURCE
        );
        $this->assertCount(5, $rags);
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource0Grant,
            ['create_grants', 'delete']
        );
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource3Grant,
            ['create_grants', 'delete']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $staticResourceGroupGrant,
            $singleResourceIds[0],
            ['create_grants']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $staticResourceGroupGrant,
            $singleResourceIds[3],
            ['create_grants']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $dynamicResourceGroup0Grant,
            $singleResourceIds[0],
            ['create_grants']
        );

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: ResourceType::RESOURCE_GROUP
        );
        $this->assertCount(1, $rags);
        $this->assertContainsResourceActionGrant(
            $rags,
            $staticResourceGroupGrant,
            ['create_grants', 'delete']
        );

        $this->clearCaches();
        $this->assertEmpty($this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: ResourceType::DYNAMIC_RESOURCE_GROUP
        ));

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: $singleResourceIds[0],
            resourceType: null
        );
        $this->assertCount(3, $rags);
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource0Grant,
            ['create_grants', 'delete']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $staticResourceGroupGrant,
            $singleResourceIds[0],
            ['create_grants']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $dynamicResourceGroup0Grant,
            $singleResourceIds[0],
            ['create_grants']
        );

        $this->clearCaches();
        $this->assertEmpty($this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: $singleResourceIds[1],
            resourceType: null,
        ));

        $this->clearCaches();
        $this->assertEmpty($this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: $singleResourceIds[2],
            resourceType: null,
        ));

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: $singleResourceIds[3],
            resourceType: null
        );
        $this->assertCount(2, $rags);
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource3Grant,
            ['create_grants', 'delete']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $staticResourceGroupGrant,
            $singleResourceIds[3],
            ['create_grants']
        );

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: $singleResourceIds[0],
            resourceType: ResourceType::RESOURCE
        );
        $this->assertCount(3, $rags);
        $this->assertContainsResourceActionGrant(
            $rags,
            $singleResource0Grant,
            ['create_grants', 'delete']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $staticResourceGroupGrant,
            $singleResourceIds[0],
            ['create_grants']
        );
        $this->assertContainsInheritedResourceActionGrant(
            $rags,
            $dynamicResourceGroup0Grant,
            $singleResourceIds[0],
            ['create_grants']
        );

        // ----------------------------------------------------------------
        // some user
        $this->login('some_user');

        $this->clearCaches();
        $this->assertEmpty($this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            null,
            resourceIdentifier: null,
            resourceType: null
        ));
    }

    public function testGetResourceActionGrantsUserIsAuthorizedToReadWithDynamicResourceGroupsMixed(): void
    {
        $resourceIds = [
            'r0', // single resource (with direct grant)
            'r1', // single resource + in dynamic group 1
            'r2', // single resource + in dynamic group 1
            'r3', // in dynamic group 1 + dynamic group 2
            'r4', // in dynamic group 2
            'r5', // single resource + in dynamic group 2 + static group
            'r6', // single resource + in static group
            'r7', // in static group
        ];

        $action1 = array_keys(TestResources::TEST_RESOURCE_ITEM_ACTIONS)[0];
        $action2 = array_keys(TestResources::TEST_RESOURCE_ITEM_ACTIONS)[1];
        $action3 = array_keys(TestResources::TEST_RESOURCE_ITEM_ACTIONS)[2];
        $action4 = array_keys(TestResources::TEST_RESOURCE_ITEM_ACTIONS)[3];

        $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS,
            $resourceIds[0],
            resourceType: ResourceType::RESOURCE,
            action: $action1,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );
        $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS,
            $resourceIds[1],
            resourceType: ResourceType::RESOURCE,
            action: $action2,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );
        $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS,
            $resourceIds[2],
            resourceType: ResourceType::RESOURCE,
            action: $action3,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );
        $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS,
            $resourceIds[5],
            resourceType: ResourceType::RESOURCE,
            action: $action4,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );
        $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS,
            $resourceIds[6],
            resourceType: ResourceType::RESOURCE,
            action: $action4,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );
        $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS,
            $resourceIds[7],
            resourceType: ResourceType::RESOURCE,
        );

        $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_GROUP_IDENTIFIER,
            resourceType: ResourceType::RESOURCE_GROUP,
            action: $action1,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );
        foreach (array_slice($resourceIds, 5, 3) as $staticResourceId) {
            $this->testEntityManager->addResourceToResourceGroup(
                self::TEST_RESOURCE_CLASS,
                self::TEST_RESOURCE_GROUP_IDENTIFIER,
                $staticResourceId
            );
        }

        $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS,
            self::TEST_DYNAMIC_RESOURCE_GROUP_IDENTIFIER,
            resourceType: ResourceType::DYNAMIC_RESOURCE_GROUP,
            action: $action2,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );

        $this->testResolvingDynamicResourceGroupRequestedEventSubscriber->setMemberResourceIdentifiers(
            self::TEST_RESOURCE_CLASS,
            self::TEST_DYNAMIC_RESOURCE_GROUP_IDENTIFIER,
            array_slice($resourceIds, 1, 3)
        );

        // dynamic resource group 2 has two granted actions
        $rag = $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS,
            self::TEST_DYNAMIC_RESOURCE_GROUP_IDENTIFIER.'_2',
            resourceType: ResourceType::DYNAMIC_RESOURCE_GROUP,
            action: $action3,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );
        $this->testEntityManager->addResourceActionGrant(
            $rag->getAuthorizationResource(),
            action: $action4,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );
        $this->testResolvingDynamicResourceGroupRequestedEventSubscriber->setMemberResourceIdentifiers(
            self::TEST_RESOURCE_CLASS,
            self::TEST_DYNAMIC_RESOURCE_GROUP_IDENTIFIER.'_2',
            array_slice($resourceIds, 3, 3)
        );

        // add some noise:
        $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS,
            $resourceIds[0],
            resourceType: ResourceType::RESOURCE,
            action: $action2,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER
        );
        $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS,
            $resourceIds[1],
            resourceType: ResourceType::RESOURCE,
            action: $action1,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER
        );
        $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS,
            self::TEST_DYNAMIC_RESOURCE_GROUP_IDENTIFIER.'_3',
            resourceType: ResourceType::DYNAMIC_RESOURCE_GROUP,
            action: $action4,
            userIdentifier: self::ANOTHER_USER_IDENTIFIER
        );
        $this->testResolvingDynamicResourceGroupRequestedEventSubscriber->setMemberResourceIdentifiers(
            self::TEST_RESOURCE_CLASS,
            self::TEST_DYNAMIC_RESOURCE_GROUP_IDENTIFIER.'_3',
            $resourceIds
        );
        // end noise

        $expectedResourceIdsToAttributes = [
            self::TEST_RESOURCE_GROUP_IDENTIFIER => [[$action1], ResourceType::RESOURCE_GROUP],
            self::TEST_DYNAMIC_RESOURCE_GROUP_IDENTIFIER => [[$action2], ResourceType::DYNAMIC_RESOURCE_GROUP],
            self::TEST_DYNAMIC_RESOURCE_GROUP_IDENTIFIER.'_2' => [[$action3, $action4], ResourceType::DYNAMIC_RESOURCE_GROUP],
            $resourceIds[0] => [[$action1], ResourceType::RESOURCE],
            $resourceIds[1] => [[$action2, $action2], ResourceType::RESOURCE],
            $resourceIds[2] => [[$action2, $action3], ResourceType::RESOURCE],
            $resourceIds[3] => [[$action2, $action3, $action4], ResourceType::RESOURCE],
            $resourceIds[4] => [[$action3, $action4], ResourceType::RESOURCE],
            $resourceIds[5] => [[$action1, $action3, $action4, $action4], ResourceType::RESOURCE],
            $resourceIds[6] => [[$action1, $action4], ResourceType::RESOURCE],
            $resourceIds[7] => [[$action1], ResourceType::RESOURCE],
        ];

        $assertContainsGrants =
            function (array $rags, array $resourceIdsToAttributes) {
                foreach ($resourceIdsToAttributes as $resourceId => [$actions, $resourceType]) {
                    foreach (array_count_values($actions) as $action => $count) {
                        $this->assertCount($count, $this->selectWhere($rags,
                            function (ResourceActionGrant $resourceActionGrant) use ($resourceId, $resourceType, $action) {
                                return $resourceActionGrant->getResourceClass() === self::TEST_RESOURCE_CLASS
                                    && $resourceActionGrant->getResourceIdentifier() === $resourceId
                                    && $resourceActionGrant->getResourceType() === $resourceType
                                    && $resourceActionGrant->getAction() === $action;
                            }
                        ), 'Expected resource action grant not found for resourceId: '.$resourceId.', resourceType: '.$resourceType->value.', action: '.$action);
                    }
                }
            };

        $this->clearCaches();
        $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS,
            resourceIdentifier: null,
            resourceType: null
        );

        $this->assertCount(array_reduce(
            $expectedResourceIdsToAttributes,
            function ($carry, $item) {
                return $carry + count($item[0]);
            }, 0), $rags);
        $assertContainsGrants($rags, $expectedResourceIdsToAttributes);

        $this->clearCaches();
        $this->assertEmpty($this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
            self::TEST_RESOURCE_CLASS_2,
            resourceIdentifier: null,
            resourceType: null
        ));

        foreach ($expectedResourceIdsToAttributes as $resourceId => [$actions, $resourceType]) {
            $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
                self::TEST_RESOURCE_CLASS,
                resourceIdentifier: $resourceId,
                resourceType: null,
            );
            $this->assertCount(count($actions), $rags);
            $assertContainsGrants($rags, [$resourceId => [$actions, $resourceType]]);
        }

        foreach ($expectedResourceIdsToAttributes as $resourceId => [$actions, $resourceType]) {
            foreach (ResourceType::cases() as $currentResourceType) {
                $rags = $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
                    self::TEST_RESOURCE_CLASS,
                    resourceIdentifier: $resourceId,
                    resourceType: $currentResourceType,
                );
                if ($resourceType === $currentResourceType) {
                    $this->assertCount(count($actions), $rags);
                    $assertContainsGrants($rags, [$resourceId => [$actions, $resourceType]]);
                } else {
                    $this->assertEmpty($rags);
                }
            }
        }
    }

    public function testGetResourceActionGrantsUserIsAuthorizedToReadWithDynamicResourceGroupsErrorNoSubscriber(): void
    {
        $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS,
            self::TEST_DYNAMIC_RESOURCE_GROUP_IDENTIFIER,
            resourceType: ResourceType::DYNAMIC_RESOURCE_GROUP,
            userIdentifier: self::CURRENT_USER_IDENTIFIER,
            roleIdentifier: AuthorizationService::OWNER_ROLE_IDENTIFIER
        );

        try {
            $this->authorizationService->getResourceActionGrantsCurrentUserIsAuthorizedToRead(
                self::TEST_RESOURCE_CLASS
            );
            $this->fail('exception not thrown as expected');
        } catch (ApiError $apiError) {
            $this->assertEquals(Response::HTTP_INTERNAL_SERVER_ERROR, $apiError->getStatusCode());
        }
    }

    public function testUpdateManageResourceCollectionPolicyGrantsA(): void
    {
        $this->assertNotNull($collectionResource = $this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER
        ));

        $this->assertCount(1, $this->testEntityManager->getResourceActionGrants(
            $collectionResource->getIdentifier(), AuthorizationService::OWN_ACTION));

        // test path (A): resource class was removed from config, no other grants
        $this->testConfig[Configuration::RESOURCE_COLLECTION_OWNER_POLICIES] = [];
        $this->setUp();

        $this->assertNull($this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER
        ));
        $this->assertCount(0, $this->testEntityManager->getResourceActionGrants(
            $collectionResource->getIdentifier(), AuthorizationService::OWN_ACTION));
    }

    public function testUpdateManageResourceCollectionPolicyGrantsB(): void
    {
        // test path (B): resource class was removed from config, other grants exist -> collection resource mustn't be deleted
        $this->assertNotNull($collectionResource = $this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER));

        $resourceActionGrant = $this->testEntityManager->addResourceActionGrant($collectionResource,
            AuthorizationService::OWN_ACTION, self::ANOTHER_USER_IDENTIFIER);

        $this->testConfig[Configuration::RESOURCE_COLLECTION_OWNER_POLICIES] = [];
        $this->setUp();

        $this->assertNotNull($this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER));

        $resourceActionGrants = $this->testEntityManager->getResourceActionGrants(
            $collectionResource->getIdentifier());
        $this->assertCount(1, $resourceActionGrants);
        $this->assertEquals($resourceActionGrant->getIdentifier(), $resourceActionGrants[0]->getIdentifier());
    }

    public function testUpdateManageResourceCollectionPolicyGrantsC(): void
    {
        // test path (C): resource class is still in config -> nothing to do
        $this->assertNotNull($collectionResource = $this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER));

        // add some noise
        $this->testEntityManager->addAuthorizationResourceAndActionGrant(
            self::TEST_RESOURCE_CLASS_2,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER,
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER);

        $resourceActionGrants = $this->testEntityManager->getResourceActionGrants(
            $collectionResource->getIdentifier());
        $this->assertCount(1, $resourceActionGrants);
        $resourceActionGrant = $resourceActionGrants[0];

        $this->setUp();

        $this->assertNotNull($this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER));

        $resourceActionGrants = $this->testEntityManager->getResourceActionGrants(
            $collectionResource->getIdentifier());
        $this->assertCount(1, $resourceActionGrants);
        $this->assertEquals($resourceActionGrant->getIdentifier(), $resourceActionGrants[0]->getIdentifier());
    }

    public function testUpdateManageResourceCollectionPolicyGrantsD(): void
    {
        // test path (D) the manage resource collection policy is present in config,
        // the resource collection resource is present in DB, but the policy grant is missing in DB -> auto-add the policy grant to DB
        $this->assertNull($this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS_2,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER));

        $testResource2CollectionResource = $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS_2,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);
        $this->assertNotNull($this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS_2,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER));

        $this->testEntityManager->addResourceActionGrant($testResource2CollectionResource,
            AuthorizationService::OWN_ACTION, self::ANOTHER_USER_IDENTIFIER);
        $this->assertCount(1,
            $this->testEntityManager->getResourceActionGrants($testResource2CollectionResource->getIdentifier()));

        $this->testConfig[Configuration::RESOURCE_COLLECTION_OWNER_POLICIES][] =
            [
                Configuration::RESOURCE_CLASS => self::TEST_RESOURCE_CLASS_2,
                Configuration::POLICY => 'user.get("IS_TEST_RESOURCE_COLLECTION_OWNER")',
            ];

        $this->setUp();

        $this->assertNotNull($this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS_2,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER));

        $resourceActionGrants = $this->testEntityManager->getResourceActionGrants(
            $testResource2CollectionResource->getIdentifier());
        $this->assertCount(2, $resourceActionGrants);
    }

    public function testUpdateManageResourceCollectionPolicyGrantsX(): void
    {
        // test path (D) the manage resource collection policy is present in config,
        // the resource collection resource is present in DB, but the policy grant is missing in DB -> auto-add the policy grant to DB
        $this->assertNotNull($testResourceCollectionResource =
            $this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
                self::TEST_RESOURCE_CLASS,
                AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER
            ));
        $this->assertNull($this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS_2,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER));

        $this->assertCount(1,
            $this->testEntityManager->getResourceActionGrants($testResourceCollectionResource->getIdentifier()));

        $this->testConfig[Configuration::RESOURCE_COLLECTION_OWNER_POLICIES] = [
            [
                Configuration::RESOURCE_CLASS => self::TEST_RESOURCE_CLASS_2,
                Configuration::POLICY => 'user.get("IS_TEST_RESOURCE_COLLECTION_OWNER")',
            ],
        ];

        $this->setUp();

        $this->assertNull($this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER));
        $this->assertNotNull($testResource2CollectionResource = $this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS_2,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER));

        $resourceActionGrants = $this->testEntityManager->getResourceActionGrants(
            $testResourceCollectionResource->getIdentifier());
        $this->assertCount(0, $resourceActionGrants);
        $resourceActionGrants = $this->testEntityManager->getResourceActionGrants(
            $testResource2CollectionResource->getIdentifier());
        $this->assertCount(1, $resourceActionGrants);
    }

    public function testUpdateManageResourceCollectionPolicyGrantsE(): void
    {
        // test path (E) the resource collection policy was added to config and the collection resource is not yet present in the DB
        // -> auto-add collection resource and manage collection grant
        $this->assertNull($this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS_2,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER));

        $this->testConfig[Configuration::RESOURCE_COLLECTION_OWNER_POLICIES][] =
            [
                Configuration::RESOURCE_CLASS => self::TEST_RESOURCE_CLASS_2,
                Configuration::POLICY => 'user.get("IS_TEST_RESOURCE_COLLECTION_OWNER")',
            ];
        $this->setUp();

        $this->assertNotNull($testResource2CollectionResource = $this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS_2,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER));

        $resourceActionGrants = $this->testEntityManager->getResourceActionGrants(
            $testResource2CollectionResource->getIdentifier());
        $this->assertCount(1, $resourceActionGrants);
        $this->assertEquals($testResource2CollectionResource->getIdentifier(), $resourceActionGrants[0]->getAuthorizationResource()->getIdentifier());
        $this->assertEquals(AuthorizationService::OWN_ACTION, $resourceActionGrants[0]->getAction());
        $this->assertEquals(AuthorizationService::RESOURCE_COLLECTION_OWNER_POLICY_PREFIX.self::TEST_RESOURCE_CLASS_2, $resourceActionGrants[0]->getDynamicUserGroupIdentifier());
    }

    public function testUpdateManageResourceCollectionPolicyGrantsF(): void
    {
        // test path (F) the resource collection policy was added to config and a childless collection resource is present in the DB
        // -> auto-add the manage collection grant only
        $this->assertNull($this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS_2,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER));

        $this->testEntityManager->addAuthorizationResource(
            self::TEST_RESOURCE_CLASS_2, AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER);

        $this->testConfig[Configuration::RESOURCE_COLLECTION_OWNER_POLICIES][] =
            [
                Configuration::RESOURCE_CLASS => self::TEST_RESOURCE_CLASS_2,
                Configuration::POLICY => 'user.get("IS_TEST_RESOURCE_COLLECTION_OWNER")',
            ];
        $this->setUp();

        $this->assertNotNull($testResource2CollectionResource = $this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
            self::TEST_RESOURCE_CLASS_2,
            AuthorizationService::COLLECTION_RESOURCE_IDENTIFIER));

        $resourceActionGrants = $this->testEntityManager->getResourceActionGrants(
            $testResource2CollectionResource->getIdentifier());
        $this->assertCount(1, $resourceActionGrants);
        $this->assertEquals($testResource2CollectionResource->getIdentifier(), $resourceActionGrants[0]->getAuthorizationResource()->getIdentifier());
        $this->assertEquals(AuthorizationService::OWN_ACTION, $resourceActionGrants[0]->getAction());
        $this->assertEquals(AuthorizationService::RESOURCE_COLLECTION_OWNER_POLICY_PREFIX.self::TEST_RESOURCE_CLASS_2,
            $resourceActionGrants[0]->getDynamicUserGroupIdentifier());
    }

    /**
     * @throws \Throwable
     */
    public function testAddUserGroupIfGranted(): void
    {
        $userAttributes = $this->getDefaultUserAttributes();
        $userAttributes['MAY_CREATE_GROUPS'] = true;
        $this->login(self::CURRENT_USER_IDENTIFIER,
            userAttributes: $userAttributes
        );

        $userGroup = new UserGroup();
        $userGroup->setName('Testgroup');

        $userGroup = $this->authorizationService->addUserGroupIfGranted($userGroup);

        $manageGroupGrantPersistence = $this->testEntityManager->getResourceActionGrant(
            AuthorizationService::GROUP_RESOURCE_CLASS,
            $userGroup->getIdentifier(),
            action: AuthorizationService::OWN_ACTION,
            userIdentifier: self::CURRENT_USER_IDENTIFIER
        );
        $this->assertNotNull($manageGroupGrantPersistence);

        $userGroupPersistence = $this->testEntityManager->getUserGroupByIdentifier($userGroup->getIdentifier());
        $this->assertEquals($userGroup->getIdentifier(), $userGroupPersistence->getIdentifier());
        $this->assertEquals('Testgroup', $userGroupPersistence->getName());
    }

    public function testAddUserGroupIfGrantedForbidden(): void
    {
        $userGroup = new UserGroup();
        $userGroup->setName('Testgroup');

        try {
            $this->authorizationService->addUserGroupIfGranted($userGroup);
            $this->fail('Expected exception not thrown');
        } catch (ApiError $e) {
            $this->assertEquals(Response::HTTP_FORBIDDEN, $e->getStatusCode());
        } catch (\Throwable $e) {
        }
    }

    public function testRemoveGroupIfGranted(): void
    {
        [$userGroup, $manageGroupGrant] = $this->addUserGroupAndOwnerGrantForCurrentUser();

        $this->assertNotNull($this->testEntityManager->getAuthorizationResourceByIdentifier(
            $manageGroupGrant->getAuthorizationResource()->getIdentifier()));
        $this->assertNotNull($this->testEntityManager->getResourceActionGrantByIdentifier($manageGroupGrant->getIdentifier()));

        $this->authorizationService->removeUserGroupIfGranted($userGroup);

        $this->assertNull($this->testEntityManager->getAuthorizationResourceByIdentifier(
            $manageGroupGrant->getAuthorizationResource()->getIdentifier()));
        $this->assertNull($this->testEntityManager->getResourceActionGrantByIdentifier($manageGroupGrant->getIdentifier()));
    }

    public function testRemoveGroupIfGrantedNotReadable(): void
    {
        // another user may not even read the user group -> 404
        $userGroup = $this->addUserGroupAndOwnerGrantForCurrentUser()[0];

        $this->login(self::ANOTHER_USER_IDENTIFIER);

        try {
            $this->authorizationService->removeUserGroupIfGranted($userGroup);
            $this->fail('Expected exception not thrown');
        } catch (ApiError $e) {
            $this->assertEquals(Response::HTTP_NOT_FOUND, $e->getStatusCode());
        }
    }

    public function testRemoveGroupIfGrantedForbidden(): void
    {
        // another user may read the user group, but may not remove it -> 403
        [$userGroup, $manageGroupGrant] = $this->addUserGroupAndOwnerGrantForCurrentUser();

        $this->testEntityManager->addResourceActionGrant($manageGroupGrant->getAuthorizationResource(),
            AuthorizationService::READ_GROUP_ACTION, self::ANOTHER_USER_IDENTIFIER);

        $this->login(self::ANOTHER_USER_IDENTIFIER);

        try {
            $this->authorizationService->removeUserGroupIfGranted($userGroup);
            $this->fail('Expected exception not thrown');
        } catch (ApiError $e) {
            $this->assertEquals(Response::HTTP_FORBIDDEN, $e->getStatusCode());
        }
    }

    public function testUpdateUserGroupIfGranted(): void
    {
        [$userGroup, $manageGroupGrant] = $this->addUserGroupAndOwnerGrantForCurrentUser();

        $userGroup->setName('Updated Name');
        $this->authorizationService->updateUserGroupIfGranted($userGroup);

        $userGroupPersistence = $this->testEntityManager->getUserGroupByIdentifier($userGroup->getIdentifier());
        $this->assertEquals('Updated Name', $userGroupPersistence->getName());
    }

    public function testUpdateUserGroupIfGrantedNotReadable(): void
    {
        // another user may not even read the user group -> 404
        $userGroup = $this->addUserGroupAndOwnerGrantForCurrentUser()[0];

        $this->login(self::ANOTHER_USER_IDENTIFIER);

        try {
            $this->authorizationService->updateUserGroupIfGranted($userGroup);
            $this->fail('Expected exception not thrown');
        } catch (ApiError $e) {
            $this->assertEquals(Response::HTTP_NOT_FOUND, $e->getStatusCode());
        }
    }

    public function testUpdateUserGroupIfGrantedForbidden(): void
    {
        // another user may read the user group, but may not update it -> 403
        [$userGroup, $manageGroupGrant] = $this->addUserGroupAndOwnerGrantForCurrentUser();

        $this->testEntityManager->addResourceActionGrant($manageGroupGrant->getAuthorizationResource(),
            AuthorizationService::READ_GROUP_ACTION, self::ANOTHER_USER_IDENTIFIER);

        $this->login(self::ANOTHER_USER_IDENTIFIER);

        try {
            $this->authorizationService->updateUserGroupIfGranted($userGroup);
            $this->fail('Expected exception not thrown');
        } catch (ApiError $e) {
            $this->assertEquals(Response::HTTP_FORBIDDEN, $e->getStatusCode());
        }
    }

    public function testGetUserGroupByIdentifierIfGrantedOwner(): void
    {
        [$userGroup, $manageGroupGrant] = $this->addUserGroupAndOwnerGrantForCurrentUser();

        $userGroupPersistence = $this->authorizationService->getUserGroupByIdentifierIfGranted($userGroup->getIdentifier());
        $this->assertEquals($userGroup->getIdentifier(), $userGroupPersistence->getIdentifier());
        $this->assertEquals($userGroup->getName(), $userGroupPersistence->getName());
    }

    public function testGetUserGroupByIdentifierIfGrantedReader(): void
    {
        [$userGroup, $manageGroupGrant] = $this->addUserGroupAndOwnerGrantForCurrentUser();

        $this->testEntityManager->addResourceActionGrant($manageGroupGrant->getAuthorizationResource(),
            AuthorizationService::READ_GROUP_ACTION, self::ANOTHER_USER_IDENTIFIER);

        $this->login(self::ANOTHER_USER_IDENTIFIER);

        $userGroupPersistence = $this->authorizationService->getUserGroupByIdentifierIfGranted($userGroup->getIdentifier());
        $this->assertEquals($userGroup->getIdentifier(), $userGroupPersistence->getIdentifier());
        $this->assertEquals($userGroup->getName(), $userGroupPersistence->getName());
    }

    public function testGetUserGroupByIdentifierIfGrantedNotReadable(): void
    {
        // another user may not even read the user group -> 404
        $userGroup = $this->addUserGroupAndOwnerGrantForCurrentUser()[0];

        $this->login(self::ANOTHER_USER_IDENTIFIER);

        try {
            $this->authorizationService->getUserGroupByIdentifierIfGranted($userGroup->getIdentifier());
            $this->fail('Expected exception not thrown');
        } catch (ApiError $e) {
            $this->assertEquals(Response::HTTP_NOT_FOUND, $e->getStatusCode());
        }
    }

    public function testGetUserGroupByIdentifierIfGrantedNotFound(): void
    {
        try {
            $this->authorizationService->getUserGroupByIdentifierIfGranted('404');
            $this->fail('Expected exception not thrown');
        } catch (ApiError $e) {
            $this->assertEquals(Response::HTTP_NOT_FOUND, $e->getStatusCode());
        }
    }

    public function testGetUserGroupMemberByIdentifierIfGrantedOwner(): void
    {
        $userGroup = $this->addUserGroupAndOwnerGrantForCurrentUser()[0];

        $userGroupMember = $this->testEntityManager->addUserGroupMember($userGroup, self::ANOTHER_USER_IDENTIFIER);

        $userGroupMemberPersistence = $this->authorizationService->getUserGroupMemberByIdentifierIfGranted($userGroupMember->getIdentifier());
        $this->assertEquals($userGroupMember->getIdentifier(), $userGroupMemberPersistence->getIdentifier());
        $this->assertEquals($userGroupMember->getUserIdentifier(), $userGroupMemberPersistence->getUserIdentifier());
    }

    public function testGetUserGroupMemberByIdentifierIfGrantedReader(): void
    {
        [$userGroup, $manageGroupGrant] = $this->addUserGroupAndOwnerGrantForCurrentUser();

        $userGroupMember = $this->testEntityManager->addUserGroupMember($userGroup, self::ANOTHER_USER_IDENTIFIER);

        $this->testEntityManager->addResourceActionGrant($manageGroupGrant->getAuthorizationResource(),
            AuthorizationService::READ_GROUP_ACTION, self::ANOTHER_USER_IDENTIFIER);

        $this->login(self::ANOTHER_USER_IDENTIFIER);

        $userGroupMemberPersistence = $this->authorizationService->getUserGroupMemberByIdentifierIfGranted($userGroupMember->getIdentifier());
        $this->assertEquals($userGroupMember->getIdentifier(), $userGroupMemberPersistence->getIdentifier());
        $this->assertEquals($userGroupMember->getUserIdentifier(), $userGroupMemberPersistence->getUserIdentifier());
    }

    public function testGetUserGroupMemberByIdentifierIfGrantedNotReadable(): void
    {
        // another user may not even read the user group -> 404
        $userGroup = $this->addUserGroupAndOwnerGrantForCurrentUser()[0];

        $userGroupMember = $this->testEntityManager->addUserGroupMember($userGroup, self::ANOTHER_USER_IDENTIFIER);

        $this->login(self::ANOTHER_USER_IDENTIFIER);

        try {
            $this->authorizationService->getUserGroupMemberByIdentifierIfGranted($userGroupMember->getIdentifier());
            $this->fail('Expected exception not thrown');
        } catch (ApiError $e) {
            $this->assertEquals(Response::HTTP_NOT_FOUND, $e->getStatusCode());
        }
    }

    public function testGetSupersetRolesIncludeEqual(): void
    {
        [$roleRead, $roleReadWrite, $roleReadWriteDup, $roleReadWriteCreate] = $this->createSupersetTestRoles();

        // Superset-or-equal of {READ, WRITE}: all roles containing at least READ and WRITE
        $supersetRoles = $this->internalResourceActionGrantService->getRolesWhereActionsAreASupersetOrEqual(
            $roleReadWrite->getIdentifier());

        $this->assertCount(3, $supersetRoles);
        $this->assertTrue($this->containsResource($supersetRoles, $roleReadWrite));
        $this->assertTrue($this->containsResource($supersetRoles, $roleReadWriteDup));
        $this->assertTrue($this->containsResource($supersetRoles, $roleReadWriteCreate));
        $this->assertFalse($this->containsResource($supersetRoles, $roleRead));
    }

    public function testGetSupersetRolesStrict(): void
    {
        [$roleRead, $roleReadWrite, $roleReadWriteDup, $roleReadWriteCreate] = $this->createSupersetTestRoles();

        // Strict superset of {READ, WRITE}: only roles with more actions than {READ, WRITE}
        $supersetRoles = $this->internalResourceActionGrantService->getRolesWhereActionsAreASupersetOrEqual(
            $roleReadWrite->getIdentifier());

        $this->assertCount(3, $supersetRoles);
        $this->assertTrue($this->containsResource($supersetRoles, $roleReadWriteCreate));
        $this->assertTrue($this->containsResource($supersetRoles, $roleReadWrite));
        $this->assertTrue($this->containsResource($supersetRoles, $roleReadWriteDup));
        $this->assertFalse($this->containsResource($supersetRoles, $roleRead));
    }

    public function testGetSupersetRolesSingleActionRole(): void
    {
        [$roleRead, $roleReadWrite, $roleReadWriteDup, $roleReadWriteCreate] = $this->createSupersetTestRoles();

        // Superset-or-equal of {READ}: all roles containing at least READ
        $supersetRoles = $this->internalResourceActionGrantService->getRolesWhereActionsAreASupersetOrEqual(
            $roleRead->getIdentifier());

        $this->assertCount(4, $supersetRoles);
        $this->assertTrue($this->containsResource($supersetRoles, $roleRead));
        $this->assertTrue($this->containsResource($supersetRoles, $roleReadWrite));
        $this->assertTrue($this->containsResource($supersetRoles, $roleReadWriteDup));
        $this->assertTrue($this->containsResource($supersetRoles, $roleReadWriteCreate));

        // Strict superset of {READ}: excludes the given role itself
        $strictSupersetRoles = $this->internalResourceActionGrantService->getRolesWhereActionsAreASupersetOrEqual(
            $roleRead->getIdentifier());

        $this->assertCount(4, $strictSupersetRoles);
        $this->assertTrue($this->containsResource($strictSupersetRoles, $roleRead));
        $this->assertTrue($this->containsResource($strictSupersetRoles, $roleReadWrite));
        $this->assertTrue($this->containsResource($strictSupersetRoles, $roleReadWriteDup));
        $this->assertTrue($this->containsResource($strictSupersetRoles, $roleReadWriteCreate));
    }

    public function testGetSupersetRolesOfEmptyRoleReturnsAll(): void
    {
        [$roleRead, $roleReadWrite, $roleReadWriteDup, $roleReadWriteCreate] = $this->createSupersetTestRoles();

        // A role with no actions: every role (that has actions) is a superset of the empty set
        $roleEmpty = $this->internalResourceActionGrantService->addOrUpdateRole([], []);

        $supersetRoles = $this->internalResourceActionGrantService->getRolesWhereActionsAreASupersetOrEqual(
            $roleEmpty->getIdentifier());

        $this->assertTrue($this->containsResource($supersetRoles, $roleRead));
        $this->assertTrue($this->containsResource($supersetRoles, $roleReadWrite));
        $this->assertTrue($this->containsResource($supersetRoles, $roleReadWriteDup));
        $this->assertTrue($this->containsResource($supersetRoles, $roleReadWriteCreate));
        $this->assertTrue($this->containsResource($supersetRoles, $roleEmpty));
    }

    public function testGetSupersetRolesNonExistentRoleThrowsNotFound(): void
    {
        try {
            $this->internalResourceActionGrantService->getRolesWhereActionsAreASupersetOrEqual('non-existent-role-identifier');
            $this->fail('Expected ApiError to be thrown');
        } catch (ApiError $apiError) {
            $this->assertEquals(Response::HTTP_NOT_FOUND, $apiError->getStatusCode());
        }
    }

    public function testAddResourceActionGrantIfGrantedForNewlyAddedResource(): void
    {
        $this->testConfig = [
            Configuration::ADD_RESOURCE_POLICIES => [
                [
                    Configuration::RESOURCE_CLASS => TestResources::TEST_RESOURCE_CLASS,
                    Configuration::POLICY => 'true',
                ],
            ],
        ];
        $this->setUp();

        $this->assertNull(
            $this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
                TestResources::TEST_RESOURCE_CLASS,
                self::TEST_RESOURCE_IDENTIFIER)
        );

        $resourceActionGrant = new ResourceActionGrant();
        $resourceActionGrant->setResourceClass(TestResources::TEST_RESOURCE_CLASS);
        $resourceActionGrant->setResourceIdentifier(self::TEST_RESOURCE_IDENTIFIER);
        $resourceActionGrant->setResourceType(ResourceType::RESOURCE);
        $resourceActionGrant->setAction(AuthorizationService::OWN_ACTION);
        $resourceActionGrant->setUserIdentifier(self::CURRENT_USER_IDENTIFIER);

        $resourceActionGrant = $this->authorizationService->addResourceActionGrantIfGranted($resourceActionGrant);
        $this->assertTrue(Uuid::v7()::isValid($resourceActionGrant->getIdentifier()));
        $resourceActionGrantPersistence = $this->testEntityManager->getResourceActionGrantByIdentifier($resourceActionGrant->getIdentifier());
        $this->assertEquals($resourceActionGrant->getIdentifier(), $resourceActionGrantPersistence->getIdentifier());
        $this->assertEquals(TestResources::TEST_RESOURCE_CLASS, $resourceActionGrantPersistence->getAuthorizationResource()->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $resourceActionGrantPersistence->getAuthorizationResource()->getResourceIdentifier());
        $this->assertEquals(ResourceType::RESOURCE, $resourceActionGrantPersistence->getAuthorizationResource()->getResourceType());
        $this->assertEquals(AuthorizationService::OWN_ACTION, $resourceActionGrantPersistence->getAction());
        $this->assertEquals(self::CURRENT_USER_IDENTIFIER, $resourceActionGrantPersistence->getUserIdentifier());

        $this->assertTrue(Uuid::v7()::isValid($resourceActionGrant->getAuthorizationResource()->getIdentifier()));
        $authorizationResource = $this->testEntityManager->getAuthorizationResourceByIdentifier(
            $resourceActionGrant->getAuthorizationResource()->getIdentifier()
        );
        $this->assertEquals(TestResources::TEST_RESOURCE_CLASS, $authorizationResource->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $authorizationResource->getResourceIdentifier());
        $this->assertEquals(ResourceType::RESOURCE, $authorizationResource->getResourceType());
    }

    public function testAddResourceActionGrantIfGrantedForExistingResource(): void
    {
        $this->addResourceAndOwnerGrantToTestDB(
            TestResources::TEST_RESOURCE_CLASS,
            self::TEST_RESOURCE_IDENTIFIER,
            self::CURRENT_USER_IDENTIFIER
        );

        $resourceActionGrant = new ResourceActionGrant();
        $resourceActionGrant->setResourceClass(TestResources::TEST_RESOURCE_CLASS);
        $resourceActionGrant->setResourceIdentifier(self::TEST_RESOURCE_IDENTIFIER);
        $resourceActionGrant->setResourceType(ResourceType::RESOURCE);
        $resourceActionGrant->setAction(AuthorizationService::OWN_ACTION);
        $resourceActionGrant->setUserIdentifier(self::ANOTHER_USER_IDENTIFIER);

        $resourceActionGrant = $this->authorizationService->addResourceActionGrantIfGranted($resourceActionGrant);
        $this->assertTrue(Uuid::v7()::isValid($resourceActionGrant->getIdentifier()));
        $resourceActionGrantPersistence = $this->testEntityManager->getResourceActionGrantByIdentifier($resourceActionGrant->getIdentifier());
        $this->assertEquals($resourceActionGrant->getIdentifier(), $resourceActionGrantPersistence->getIdentifier());
        $this->assertEquals(TestResources::TEST_RESOURCE_CLASS, $resourceActionGrantPersistence->getAuthorizationResource()->getResourceClass());
        $this->assertEquals(self::TEST_RESOURCE_IDENTIFIER, $resourceActionGrantPersistence->getAuthorizationResource()->getResourceIdentifier());
        $this->assertEquals(ResourceType::RESOURCE, $resourceActionGrantPersistence->getAuthorizationResource()->getResourceType());
        $this->assertEquals(AuthorizationService::OWN_ACTION, $resourceActionGrantPersistence->getAction());
        $this->assertEquals(self::ANOTHER_USER_IDENTIFIER, $resourceActionGrantPersistence->getUserIdentifier());
    }

    public function testAddResourceActionGrantIfGrantedGrantedButNoOwnerGrant(): void
    {
        // first grant needs to be an owner grant:
        $this->testConfig = [
            Configuration::ADD_RESOURCE_POLICIES => [
                [
                    Configuration::RESOURCE_CLASS => TestResources::TEST_RESOURCE_CLASS,
                    Configuration::POLICY => 'true',
                ],
            ],
        ];
        $this->setUp();

        $this->assertNull(
            $this->testEntityManager->getAuthorizationResourceByResourceClassAndIdentifier(
                TestResources::TEST_RESOURCE_CLASS,
                self::TEST_RESOURCE_IDENTIFIER)
        );

        $resourceActionGrant = new ResourceActionGrant();
        $resourceActionGrant->setResourceClass(TestResources::TEST_RESOURCE_CLASS);
        $resourceActionGrant->setResourceIdentifier(self::TEST_RESOURCE_IDENTIFIER);
        $resourceActionGrant->setResourceType(ResourceType::RESOURCE);
        $resourceActionGrant->setAction(AuthorizationService::OWN_ACTION);

        try {
            $this->authorizationService->addResourceActionGrantIfGranted($resourceActionGrant);
        } catch (ApiError $apiError) {
            $this->assertEquals(Response::HTTP_BAD_REQUEST, $apiError->getStatusCode());
            $this->assertEquals(
                InternalResourceActionGrantService::RESOURCE_ACTION_GRANT_INVALID_ERROR_ID,
                $apiError->getErrorId());
        }
    }

    public function testAddResourceActionGrantIfGrantedNotGranted(): void
    {
        $this->testConfig = [
            Configuration::ADD_RESOURCE_POLICIES => [
                [
                    Configuration::RESOURCE_CLASS => TestResources::TEST_RESOURCE_CLASS,
                    Configuration::POLICY => 'false',
                ],
            ],
        ];
        $this->setUp();

        $resourceActionGrant = new ResourceActionGrant();
        $resourceActionGrant->setResourceClass(TestResources::TEST_RESOURCE_CLASS);
        $resourceActionGrant->setResourceIdentifier(self::TEST_RESOURCE_IDENTIFIER);
        $resourceActionGrant->setResourceType(ResourceType::RESOURCE);
        $resourceActionGrant->setAction(AuthorizationService::OWN_ACTION);

        try {
            $this->authorizationService->addResourceActionGrantIfGranted($resourceActionGrant);
        } catch (ApiError $apiError) {
            $this->assertEquals(Response::HTTP_FORBIDDEN, $apiError->getStatusCode());
        }
    }

    public function testAddResourceActionGrantIfGrantedAddingResourceNotGranted(): void
    {
        // no policy -> not granted
        $this->testConfig = [
            Configuration::ADD_RESOURCE_POLICIES => [],
        ];
        $this->setUp();

        $resourceActionGrant = new ResourceActionGrant();
        $resourceActionGrant->setResourceClass(TestResources::TEST_RESOURCE_CLASS);
        $resourceActionGrant->setResourceIdentifier(self::TEST_RESOURCE_IDENTIFIER);
        $resourceActionGrant->setResourceType(ResourceType::RESOURCE);
        $resourceActionGrant->setAction(AuthorizationService::OWN_ACTION);

        try {
            $this->authorizationService->addResourceActionGrantIfGranted($resourceActionGrant);
        } catch (ApiError $apiError) {
            $this->assertEquals(Response::HTTP_FORBIDDEN, $apiError->getStatusCode());
        }
    }

    /**
     * Creates a set of roles for the superset tests:
     * - roleRead: {READ (item)}
     * - roleReadWrite: {READ, WRITE (item)}
     * - roleReadWriteDup: {READ, WRITE (item)} (same actions as roleReadWrite, different role)
     * - roleReadWriteCreate: {READ, WRITE (item), CREATE (collection)}.
     *
     * @return Role[]
     */
    private function createSupersetTestRoles(): array
    {
        $roleRead = $this->internalResourceActionGrantService->addOrUpdateRole([],
            [
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::READ_ACTION, AvailableResourceClassAction::ITEM_ACTION_TYPE),
            ]);
        $roleReadWrite = $this->internalResourceActionGrantService->addOrUpdateRole([],
            [
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::READ_ACTION, AvailableResourceClassAction::ITEM_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::WRITE_ACTION, AvailableResourceClassAction::ITEM_ACTION_TYPE),
            ]);
        $roleReadWriteDup = $this->internalResourceActionGrantService->addOrUpdateRole([],
            [
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::READ_ACTION, AvailableResourceClassAction::ITEM_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::WRITE_ACTION, AvailableResourceClassAction::ITEM_ACTION_TYPE),
            ]);
        $roleReadWriteCreate = $this->internalResourceActionGrantService->addOrUpdateRole([],
            [
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::READ_ACTION, AvailableResourceClassAction::ITEM_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::WRITE_ACTION, AvailableResourceClassAction::ITEM_ACTION_TYPE),
                ResourceActionGrantService::createRoleAction(
                    TestResources::TEST_RESOURCE_CLASS, TestResources::CREATE_ACTION, AvailableResourceClassAction::COLLECTION_ACTION_TYPE),
            ]);

        return [$roleRead, $roleReadWrite, $roleReadWriteDup, $roleReadWriteCreate];
    }

    protected function getDefaultUserAttributes(): array
    {
        $defaultUserAttributes = parent::getDefaultUserAttributes();
        $defaultUserAttributes['IS_TEST_RESOURCE_COLLECTION_OWNER'] = false;
        $defaultUserAttributes['IS_STUDENT'] = false;
        $defaultUserAttributes['IS_EMPLOYEE'] = false;

        return $defaultUserAttributes;
    }
}
