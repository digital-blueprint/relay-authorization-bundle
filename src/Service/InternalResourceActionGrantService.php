<?php

declare(strict_types=1);

namespace Dbp\Relay\AuthorizationBundle\Service;

use Dbp\Relay\AuthorizationBundle\Authorization\AuthorizationService;
use Dbp\Relay\AuthorizationBundle\DependencyInjection\DbpRelayAuthorizationExtension;
use Dbp\Relay\AuthorizationBundle\Doctrine\RetryFlushEntityManager;
use Dbp\Relay\AuthorizationBundle\Entity\AuthorizationResource;
use Dbp\Relay\AuthorizationBundle\Entity\AvailableResourceClassAction;
use Dbp\Relay\AuthorizationBundle\Entity\AvailableResourceClassActionName;
use Dbp\Relay\AuthorizationBundle\Entity\GrantedActions;
use Dbp\Relay\AuthorizationBundle\Entity\ResourceActionGrant;
use Dbp\Relay\AuthorizationBundle\Entity\ResourceGroupMember;
use Dbp\Relay\AuthorizationBundle\Entity\Role;
use Dbp\Relay\AuthorizationBundle\Entity\RoleAction;
use Dbp\Relay\AuthorizationBundle\Entity\RoleName;
use Dbp\Relay\AuthorizationBundle\Entity\UserGroup;
use Dbp\Relay\AuthorizationBundle\Enums\ResourceType;
use Dbp\Relay\AuthorizationBundle\Event\ResolvingDynamicResourceGroupRequestedEvent;
use Dbp\Relay\AuthorizationBundle\Event\ResourceActionGrantAddedEvent;
use Dbp\Relay\AuthorizationBundle\Helper\AuthorizationUuidBinaryType;
use Dbp\Relay\AuthorizationBundle\Helper\UuidUtils;
use Dbp\Relay\CoreBundle\Exception\ApiError;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @internal
 */
class InternalResourceActionGrantService implements LoggerAwareInterface, ResetInterface
{
    use LoggerAwareTrait;

    public const MAX_NUM_RESULTS_DEFAULT = 1024;

    public const COLLECTION_RESOURCE_IDENTIFIER = 'null';
    public const IS_NOT_NULL = '@@@ __is_not_null__ @@@';
    public const FALSE = '@@@ __false__ @@@';

    public const RESOLVE_DYNAMIC_RESOURCE_GROUPS_OPTION = 'resolve_dynamic_resource_groups';
    public const EXCLUDE_COLLECTION_RESOURCE_OPTION = 'exclude_collection_resource';

    public const RESOURCE_ACTION_GRANT_ALIAS = 'rag';
    public const RESOURCE_ALIAS = 'r';

    private const RESOURCE_GROUP_MEMBER_ALIAS = 'rgm';
    private const AVAILABLE_RESOURCE_CLASS_ACTION_ALIAS = 'arca';
    private const ROLE_ALIAS = 'r';
    private const ROLE_ACTION_ALIAS = 'ra';

    public const GET_GRANTED_ACTIONS = 'granted actions';
    public const GET_RESOURCE_ACTION_GRANTS = 'resource action grants';
    public const GET_RESOURCE_ACTION_GRANTS_CURRENT_USER_IS_AUTHORIZED_TO_READ = 'resource action grants current user is authorized to read';

    public const GETTING_RESOURCE_ACTION_GRANT_COLLECTION_FAILED_ERROR_ID = 'authorization:getting-resource-action-grant-collection-failed';

    public const ADDING_RESOURCE_ACTION_GRANT_FAILED_ERROR_ID = 'authorization:adding-resource-action-grant-failed';
    private const REMOVING_RESOURCE_ACTION_GRANT_FAILED_ERROR_ID = 'authorization:removing-resource-action-grant-failed';
    public const GETTING_RESOURCE_ACTION_GRANT_ITEM_FAILED_ERROR_ID = 'authorization:getting-resource-action-grant-item-failed';
    public const ADDING_AUTHORIZATION_RESOURCE_FAILED_ERROR_ID = 'authorization:adding-resource-failed';
    private const REMOVING_RESOURCE_FAILED_ERROR_ID = 'authorization:removing-resource-failed';
    public const ADDING_RESOURCE_TO_GROUP_RESOURCE_FAILED_ERROR_ID = 'authorization:adding-resource-to-group-resource-failed';
    private const REMOVING_RESOURCE_FROM_GROUP_RESOURCE_FAILED_ERROR_ID = 'authorization:removing-resource-from-group-resource-failed';
    private const GETTING_RESOURCE_ITEM_FAILED_ERROR_ID = 'authorization:getting-resource-item-failed';
    public const RESOURCE_ACTION_GRANT_INVALID_ERROR_ID = 'authorization:resource-action-grant-invalid';
    public const GETTING_ROLE_ITEM_FAILED_ERROR_ID = 'authorization:getting-role-item-failed';
    public const GETTING_ROLE_COLLECTION_FAILED_ERROR_ID = 'authorization:getting-role-collection-failed';
    private const GETTING_AVAILABLE_RESOURCE_CLASS_ACTION_COLLECTION_FAILED_ERROR_ID = 'authorization:getting-available-resource-class-action-collection-failed';

    private EntityManagerInterface $entityManager;

    private array $availableResourceClassActionsRequestCache = [];

    private array $resolvingDynamicResourceGroupsRequestCache = [];
    private bool $debug = false;

    /**
     * @throws \Throwable
     */
    public static function getAvailableResourceClassActionStatic(EntityManagerInterface $entityManager,
        ?string $resourceClass, string $action, int $actionType): ?AvailableResourceClassAction
    {
        try {
            return $entityManager->getRepository(AvailableResourceClassAction::class)
                ->findOneBy([
                    'action' => $action,
                    'resourceClass' => $action === AuthorizationService::OWN_ACTION ? null : $resourceClass,
                    'actionType' => $actionType,
                ]);
        } catch (\Throwable $throwable) {
            throw new \RuntimeException('Failed to get available resource class action: '.$throwable->getMessage(), 0, $throwable);
        }
    }

    /**
     * @throws \Throwable
     */
    public static function addOrUpdateAvailableResourceClassActionsStatic(EntityManagerInterface $entityManager,
        ?string $resourceClass, array $itemActions, array $collectionActions, ?LoggerInterface $logger = null): array
    {
        $itemActionsToRemoveMap = [];
        $collectionActionsToRemoveMap = [];

        foreach ($entityManager->getRepository(AvailableResourceClassAction::class)->findBy([
            'resourceClass' => $resourceClass,
        ]) as $availableResourceClassAction) {
            switch ($availableResourceClassAction->getActionType()) {
                case AvailableResourceClassAction::ITEM_ACTION_TYPE:
                    $itemActionsToRemoveMap[$availableResourceClassAction->getAction()] = $availableResourceClassAction;
                    break;
                case AvailableResourceClassAction::COLLECTION_ACTION_TYPE:
                    $collectionActionsToRemoveMap[$availableResourceClassAction->getAction()] = $availableResourceClassAction;
                    break;
            }
        }

        $availableItemActions = [];
        foreach ($itemActions as $action => $actionNames) {
            $availableItemActions[] = self::addOrUpdateAvailableResourceClassActionStatic(
                $entityManager, $resourceClass, $action,
                AvailableResourceClassAction::ITEM_ACTION_TYPE,
                $actionNames,
                logger: $logger);

            unset($itemActionsToRemoveMap[$action]); // still available
        }

        $availableCollectionActions = [];
        foreach ($collectionActions as $collectionAction => $actionNames) {
            $availableCollectionActions[] = self::addOrUpdateAvailableResourceClassActionStatic(
                $entityManager, $resourceClass, $collectionAction,
                AvailableResourceClassAction::COLLECTION_ACTION_TYPE,
                $actionNames,
                logger: $logger);

            unset($collectionActionsToRemoveMap[$collectionAction]); // still available
        }

        try {
            foreach (array_merge($itemActionsToRemoveMap, $collectionActionsToRemoveMap) as $availableResourceClassActionToRemove) {
                foreach ($availableResourceClassActionToRemove->getNames() as $name) {
                    $entityManager->remove($name);
                }
                $entityManager->remove($availableResourceClassActionToRemove);
            }
            $entityManager->flush();
        } catch (\Throwable $throwable) {
            $logger?->error('Failed to remove available resource class actions: '.$throwable->getMessage(), [
                'exception' => $throwable,
                'resourceClass' => $resourceClass,
            ]);
            throw new \RuntimeException('Failed to remove available resource class actions: '.$throwable->getMessage(), 0, $throwable);
        }

        return [
            AvailableResourceClassAction::ITEM_ACTION_TYPE => $availableItemActions,
            AvailableResourceClassAction::COLLECTION_ACTION_TYPE => $availableCollectionActions,
        ];
    }

    /**
     * @throws \Throwable
     */
    public static function addOrUpdateRoleStatic(EntityManagerInterface $entityManager,
        array $localizedRoleNames, array $roleActions, ?string $identifier = null, ?LoggerInterface $logger = null): Role
    {
        $role = null !== $identifier ?
            $entityManager->getRepository(Role::class)->find($identifier) : null;
        if (null !== $role) {
            $role->getRoleNames()->clear();
            $role->getRoleActions()->clear();
            $entityManager->persist($role);
            $entityManager->flush();
        } else {
            $role = new Role();
            $role->setIdentifier($identifier ?? Uuid::v7()->toRfc4122());
        }

        foreach ($localizedRoleNames as $languageTag => $name) {
            $roleName = new RoleName();
            $roleName->setRole($role);
            $roleName->setLanguageTag($languageTag);
            $roleName->setName($name);
            $role->getRoleNames()->add($roleName);
        }
        foreach ($roleActions as $roleActionData) {
            $roleAction = new RoleAction();
            $roleAction->setRole($role);
            $resourceClass = $roleActionData['resourceClass'] ?? null;
            $action = $roleActionData['action'] ?? null;
            $actionType = $roleActionData['actionType'] ?? null;
            if (null === $action || null === $actionType || ($action !== AuthorizationService::OWN_ACTION && null === $resourceClass)) {
                throw new \RuntimeException('adding role failed: resource action is invalid');
            }

            $availableResourceClassAction = self::getAvailableResourceClassActionStatic(
                $entityManager, $resourceClass, $action, $actionType);
            if (null === $availableResourceClassAction) {
                throw new \RuntimeException(
                    "adding role failed: resource action '$action' (action type: '.$actionType.') is not defined for resource class '$resourceClass'");
            }
            $roleAction->setAvailableResourceClassAction($availableResourceClassAction);
            $role->getRoleActions()->add($roleAction);
        }

        try {
            $entityManager->persist($role);
            $entityManager->flush();
        } catch (\Throwable $throwable) {
            $logger?->error('Failed to add/update role: '.$throwable->getMessage(), [
                'exception' => $throwable,
                'identifier' => $identifier,
            ]);
            throw new \RuntimeException('Role could not be added/updated: '.$throwable->getMessage(), 0, $throwable);
        }

        return $role;
    }

    /**
     * @throws \Throwable
     */
    public static function addOrUpdateAvailableResourceClassActionStatic(
        EntityManagerInterface $entityManager,
        ?string $resourceClass, string $action, int $actionType, array $actionNames,
        ?string $identifier = null, ?LoggerInterface $logger = null): AvailableResourceClassAction
    {
        try {
            $availableResourceClassAction = $identifier !== null ?
                $entityManager->getRepository(AvailableResourceClassAction::class)
                    ->find($identifier) :
                $entityManager->getRepository(AvailableResourceClassAction::class)
                    ->findOneBy([
                        'resourceClass' => $resourceClass,
                        'action' => $action,
                        'actionType' => $actionType,
                    ]);
            if (null === $availableResourceClassAction) {
                if (null !== $resourceClass
                    && str_contains($resourceClass, UserAttributeProvider::SEPARATOR)) {
                    throw new \InvalidArgumentException(
                        sprintf("resource class must not contain the reserved character '%s'",
                            UserAttributeProvider::SEPARATOR));
                }

                $availableResourceClassAction = new AvailableResourceClassAction();
                $availableResourceClassAction->setIdentifier(
                    $identifier ?? Uuid::v7()->toRfc4122());
                $availableResourceClassAction->setResourceClass($resourceClass);
                $availableResourceClassAction->setAction($action);
                $availableResourceClassAction->setActionType($actionType);
                $entityManager->persist($availableResourceClassAction);
            } elseif (null !== $identifier) {
                $availableResourceClassAction->setResourceClass($resourceClass);
                $availableResourceClassAction->setAction($action);
                $availableResourceClassAction->setActionType($actionType);
            }

            $existingByLanguageTag = [];
            foreach ($availableResourceClassAction->getNames() as $existingName) {
                $existingByLanguageTag[$existingName->getLanguageTag()] = $existingName;
            }

            // Update or create names for the provided language tags
            foreach ($actionNames as $languageTag => $name) {
                if (isset($existingByLanguageTag[$languageTag])) {
                    $existingByLanguageTag[$languageTag]->setName($name);
                // no need to persist if it's already managed (it is, because it's attached via the collection)
                } else {
                    $newChild = new AvailableResourceClassActionName();
                    $newChild->setAvailableResourceClassAction($availableResourceClassAction);
                    $newChild->setLanguageTag($languageTag);
                    $newChild->setName($name);

                    $availableResourceClassAction->getNames()->add($newChild);
                    $entityManager->persist($newChild);
                }
            }

            // remove children that are no longer present in $actionNames
            $requestedLanguageTags = array_keys($actionNames);
            foreach ($availableResourceClassAction->getNames() as $existingName) {
                if (false === in_array($existingName->getLanguageTag(), $requestedLanguageTags, true)) {
                    $entityManager->remove($existingName);
                }
            }

            $entityManager->flush();
        } catch (\Throwable $throwable) {
            $logger?->error('Failed to add/update available resource class actions: '.$throwable->getMessage(), [
                'exception' => $throwable,
                'resourceClass' => $resourceClass,
                'actionType' => $actionType,
            ]);
            throw $throwable;
        }

        return $availableResourceClassAction;
    }

    /**
     * Creates an unambiguous compound key for a resource,
     * which can be used for an associative array key.
     */
    private static function toCompoundResourceKey(
        string $resourceClass,
        string $resourceIdentifier,
        ResourceType $resourceType
    ): string {
        return $resourceClass.
            UserAttributeProvider::SEPARATOR.
            $resourceIdentifier.
            UserAttributeProvider::SEPARATOR.
            $resourceType->value;
    }

    public function __construct(
        EntityManagerInterface $entityManager,
        private readonly EventDispatcherInterface $eventDispatcher,
        ?ManagerRegistry $managerRegistry = null)
    {
        $this->entityManager = new RetryFlushEntityManager($entityManager, $managerRegistry,
            DbpRelayAuthorizationExtension::AUTHORIZATION_ENTITY_MANAGER_ID);
    }

    public function getEntityManager(): EntityManagerInterface
    {
        return $this->entityManager;
    }

    public function reset(): void
    {
        $this->availableResourceClassActionsRequestCache = [];
        $this->resolvingDynamicResourceGroupsRequestCache = [];
    }

    public function setDebug(bool $debug): void
    {
        $this->debug = $debug;

        if ($this->debug) { // appease linter
            assert($this->logger !== null);
        }
    }

    /**
     * @throws \Throwable
     */
    public function addOrUpdateAvailableResourceClassActions(string $resourceClass,
        array $itemActions, array $collectionActions): array
    {
        return self::addOrUpdateAvailableResourceClassActionsStatic($this->entityManager,
            $resourceClass, $itemActions, $collectionActions,
            logger: $this->logger);
    }

    /**
     * @throws ApiError
     */
    public function addOrUpdateRole(array $localizedRoleNames, array $roleActions, ?string $identifier = null): Role
    {
        return self::addOrUpdateRoleStatic($this->entityManager, $localizedRoleNames, $roleActions, $identifier,
            logger: $this->logger);
    }

    /**
     * @throws ApiError
     */
    public function getRoleByIdentifier(string $identifier): Role
    {
        try {
            $role = UuidV7::isValid($identifier) ?
                $this->entityManager->getRepository(Role::class)->find($identifier) :
                null;
        } catch (\Throwable $throwable) {
            $this->logger->error('Failed to get role by identifier: '.$throwable->getMessage(), [
                'identifier' => $identifier,
                'exception' => $throwable,
            ]);
            throw ApiError::withDetails(Response::HTTP_INTERNAL_SERVER_ERROR, 'Failed to get role',
                self::GETTING_ROLE_ITEM_FAILED_ERROR_ID);
        }

        if (null === $role) {
            throw ApiError::withDetails(Response::HTTP_NOT_FOUND, 'Role not found', self::GETTING_ROLE_ITEM_FAILED_ERROR_ID);
        }

        return $role;
    }

    /**
     * Returns all roles whose set of actions is a superset of / equal to
     * the actions of the role identified by $roleIdentifier.
     *
     * @return Role[]
     *
     * @throws ApiError
     */
    public function getRolesWhereActionsAreASupersetOrEqual(string $roleIdentifier,
        int $firstItemIndex = 0, int $maxNumItemsPerPage = self::MAX_NUM_RESULTS_DEFAULT): array
    {
        // Validate that the given role exists (throws HTTP_NOT_FOUND if it doesn't)
        $this->getRoleByIdentifier($roleIdentifier);

        $ROLE_ALIAS = self::ROLE_ALIAS;
        $ROLE_ACTION_GIVEN_ALIAS = self::ROLE_ACTION_ALIAS.'_given';
        $ROLE_ACTION_CANIDATE_ALIAS = self::ROLE_ACTION_ALIAS.'_candidate';

        try {
            $queryBuilder = $this->entityManager->createQueryBuilder();

            return $queryBuilder->select($ROLE_ALIAS)
                ->from(Role::class, $ROLE_ALIAS)
                ->where(
                    $queryBuilder->expr()->not(
                        $queryBuilder->expr()->exists(
                            $this->entityManager->createQueryBuilder()
                                ->select('1')
                                ->from(RoleAction::class, $ROLE_ACTION_GIVEN_ALIAS)
                                ->where("$ROLE_ACTION_GIVEN_ALIAS.role = :givenRole")
                                ->andWhere(
                                    $queryBuilder->expr()->not(
                                        $queryBuilder->expr()->exists(
                                            $this->entityManager->createQueryBuilder()
                                                ->select('1')
                                                ->from(RoleAction::class, $ROLE_ACTION_CANIDATE_ALIAS)
                                                ->where("$ROLE_ACTION_CANIDATE_ALIAS.role = $ROLE_ALIAS.identifier")
                                                ->andWhere("$ROLE_ACTION_CANIDATE_ALIAS.availableResourceClassAction = $ROLE_ACTION_GIVEN_ALIAS.availableResourceClassAction")
                                                ->getDQL()
                                        )
                                    )
                                )
                                ->getDQL()
                        )
                    )
                )
                ->setParameter(':givenRole', $roleIdentifier, AuthorizationUuidBinaryType::NAME)
                ->getQuery()
                ->setFirstResult($firstItemIndex)
                ->setMaxResults($maxNumItemsPerPage)
                ->getResult();
        } catch (\Throwable $throwable) {
            $this->logger->error('Failed to get superset roles: '.$throwable->getMessage(), [
                'exception' => $throwable,
                'roleIdentifier' => $roleIdentifier,
            ]);
            throw ApiError::withDetails(Response::HTTP_INTERNAL_SERVER_ERROR, 'Failed to get roles',
                self::GETTING_ROLE_COLLECTION_FAILED_ERROR_ID);
        }
    }

    /**
     * @return Role[]
     *
     * @throws ApiError
     */
    public function getRoles(string $resourceClass, int $actionType,
        ?array $whereActionsAreASubsetOrEqual = null,
        int $firstItemIndex = 0, int $maxNumItemsPerPage = self::MAX_NUM_RESULTS_DEFAULT): array
    {
        $ROLE_ALIAS = self::ROLE_ALIAS;
        $ROLE_ACTION_ALIAS = self::ROLE_ACTION_ALIAS;
        $AVAILABLE_RESOURCE_CLASS_ACTION_ALIAS = self::AVAILABLE_RESOURCE_CLASS_ACTION_ALIAS;

        try {
            $queryBuilder = $this->entityManager->createQueryBuilder();
            $queryBuilder->select($ROLE_ALIAS)
                ->from(Role::class, $ROLE_ALIAS)
                ->innerJoin(RoleAction::class, $ROLE_ACTION_ALIAS,
                    Join::WITH, "$ROLE_ALIAS.identifier = $ROLE_ACTION_ALIAS.role")
                ->innerJoin(AvailableResourceClassAction::class, $AVAILABLE_RESOURCE_CLASS_ACTION_ALIAS,
                    Join::WITH, "
                    $ROLE_ACTION_ALIAS.availableResourceClassAction = $AVAILABLE_RESOURCE_CLASS_ACTION_ALIAS.identifier");

            // NOTE: currently, we don't check if the resource class actually exists and return the manager role
            // even if the resource class doesn't exist
            $or = $queryBuilder->expr()->orX();
            $or->add($queryBuilder->expr()->isNull($AVAILABLE_RESOURCE_CLASS_ACTION_ALIAS.'.resourceClass'));
            $or->add($queryBuilder->expr()->eq($AVAILABLE_RESOURCE_CLASS_ACTION_ALIAS.'.resourceClass', ':resourceClass'));
            $queryBuilder
                ->andWhere($or)
                ->setParameter(':resourceClass', $resourceClass)
                ->andWhere($queryBuilder->expr()->eq($AVAILABLE_RESOURCE_CLASS_ACTION_ALIAS.'.actionType', ':actionType'))
                ->setParameter(':actionType', $actionType);

            if (null !== $whereActionsAreASubsetOrEqual) {
                if ([] === $whereActionsAreASubsetOrEqual) {
                    $queryBuilder->andWhere('0 = 1'); // no roles can have no actions, so return empty result
                } else {
                    $subSubSelectBuilder = $this->entityManager->createQueryBuilder();
                    $subSubSelectBuilder->select('arca_candidate.identifier')
                        ->from(AvailableResourceClassAction::class, 'arca_candidate')
                        ->where('arca_candidate.action IN (:whereActionsAreASubsetOf)');

                    $subSelectBuilder = $this->entityManager->createQueryBuilder();
                    $subSelectBuilder->select('1')
                        ->from(RoleAction::class, 'ra_candidate')
                        ->where("ra_candidate.role = $ROLE_ALIAS.identifier")
                        ->andWhere($subSelectBuilder->expr()->notIn('ra_candidate.availableResourceClassAction',
                            $subSubSelectBuilder->getDQL()));

                    $queryBuilder->andWhere(
                        $queryBuilder->expr()->not(
                            $queryBuilder->expr()->exists($subSelectBuilder->getDQL())
                        )
                    )->setParameter(':whereActionsAreASubsetOf', $whereActionsAreASubsetOrEqual, ArrayParameterType::STRING);
                }
            }

            return $queryBuilder
                ->getQuery()
                ->setFirstResult($firstItemIndex)
                ->setMaxResults($maxNumItemsPerPage)
                ->getResult();
        } catch (\Throwable $throwable) {
            $this->logger->error('Failed to get roles: '.$throwable->getMessage(), [
                'exception' => $throwable,
                'resourceClass' => $resourceClass,
                'actionType' => $actionType,
            ]);
            throw ApiError::withDetails(Response::HTTP_INTERNAL_SERVER_ERROR, 'Failed to get roles',
                self::GETTING_ROLE_COLLECTION_FAILED_ERROR_ID);
        }
    }

    /**
     * Returns all available resource class actions for the given resource class and action type.
     * NOTE: The 'own' action is included if any actions are defined for the given resource class and action type
     * (unless it's filtered out by $whereActionsIn).
     *
     * @param string[]|null $whereActionsIn If provided, only return available resource class actions whose action is in this array
     *
     * @return AvailableResourceClassAction[]
     */
    public function getAvailableResourceClassActions(string $resourceClass, int $actionType,
        ?array $whereActionsIn = null,
        int $firstItemIndex = 0, int $maxNumItemsPerPage = self::MAX_NUM_RESULTS_DEFAULT): array
    {
        if ([] === $whereActionsIn) {
            return [];
        }

        $outerAlias = self::AVAILABLE_RESOURCE_CLASS_ACTION_ALIAS;
        $outerQueryBuilder = $this->entityManager->createQueryBuilder();

        $outerResourceCriteria = $outerQueryBuilder->expr()->andX(
            $outerQueryBuilder->expr()->eq($outerAlias.'.resourceClass', ':resourceClass'),
            $outerQueryBuilder->expr()->eq($outerAlias.'.actionType', ':actionType')
        );
        if (null !== $whereActionsIn) {
            $outerResourceCriteria
                ->add($outerQueryBuilder->expr()->in($outerAlias.'.action', ':whereActionsIn'));
        }

        if (null === $whereActionsIn
            || in_array(AuthorizationService::OWN_ACTION, $whereActionsIn, true)) {
            $innerAlias = 'inner_'.self::AVAILABLE_RESOURCE_CLASS_ACTION_ALIAS;

            $innerQueryBuilder = $this->entityManager->createQueryBuilder();
            $innerResourceCriteria = $innerQueryBuilder->expr()->andX(
                $innerQueryBuilder->expr()->eq($innerAlias.'.resourceClass', ':resourceClass'),
                $innerQueryBuilder->expr()->eq($innerAlias.'.actionType', ':actionType')
            );

            $innerQueryBuilder
                ->select($innerAlias)
                ->from(AvailableResourceClassAction::class, $innerAlias)
                ->where($innerResourceCriteria)
            ;

            $criteria = $outerQueryBuilder->expr()->orX(
                $outerResourceCriteria,
                $outerQueryBuilder->expr()->andX(
                    $outerQueryBuilder->expr()->isNull($outerAlias.'.resourceClass'),
                    $outerQueryBuilder->expr()->eq($outerAlias.'.actionType', ':actionType'),
                    $outerQueryBuilder->expr()->exists($innerQueryBuilder->getDQL())
                )
            );
        } else {
            $criteria = $outerResourceCriteria;
        }

        $outerQueryBuilder
            ->select($outerAlias)
            ->from(AvailableResourceClassAction::class, $outerAlias)
            ->where($criteria)
            ->setParameter(':resourceClass', $resourceClass)
            ->setParameter(':actionType', $actionType)
        ;

        if (null !== $whereActionsIn) {
            $outerQueryBuilder->setParameter(':whereActionsIn', $whereActionsIn);
        }

        try {
            return $outerQueryBuilder
                ->setFirstResult($firstItemIndex)
                ->setMaxResults($maxNumItemsPerPage)
                ->getQuery()
                ->getResult();
        } catch (\Throwable $throwable) {
            $this->logger->error('Failed to get available resource class actions: '.$throwable->getMessage(), ['exception' => $throwable]);
            throw ApiError::withDetails(Response::HTTP_INTERNAL_SERVER_ERROR,
                'Failed to get available resource class actions!',
                self::GETTING_AVAILABLE_RESOURCE_CLASS_ACTION_COLLECTION_FAILED_ERROR_ID);
        }
    }

    public function isAvailableResourceClass(string $resourceClass): bool
    {
        return [] !== $this->getAvailableActionsCached($resourceClass);
    }

    public function isAvailableResourceClassAction(
        string $resourceClass, string $action, string $resourceIdentifier): bool
    {
        return in_array(
            $action,
            $this->getAvailableActionsCached($resourceClass)[
            AvailableResourceClassAction::getActionTypeForResourceIdentifier($resourceIdentifier)] ?? [],
            true);
    }

    /**
     * @throws ApiError
     */
    public function addResourceActionGrant(ResourceActionGrant $resourceActionGrant): ResourceActionGrant
    {
        $this->validateResourceActionGrant($resourceActionGrant);

        $connection = $this->entityManager->getConnection();
        try {
            $connection->beginTransaction();

            if (null === $resourceActionGrant->getAuthorizationResource()) {
                $resourceActionGrant->setAuthorizationResource(
                    $this->getOrCreateAuthorizationResource(
                        $resourceActionGrant->getResourceClass(),
                        $resourceActionGrant->getResourceIdentifier(),
                        $resourceActionGrant->getResourceType()
                    )
                );
            }

            $resourceActionGrant->setIdentifier(Uuid::v7()->toRfc4122());
            $resourceActionGrant->setDateCreated(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

            $this->entityManager->persist($resourceActionGrant);
            $this->entityManager->flush();

            $connection->commit();
        } catch (\Throwable $throwable) {
            $this->logger->error('Failed to add resource action grant: '.$throwable->getMessage(), ['exception' => $throwable]);
            if ($connection->isTransactionActive()) {
                try {
                    $connection->rollBack();
                } catch (\Throwable $rollbackThrowable) {
                    $this->logger->error('Failed to roll back transaction: '.$rollbackThrowable->getMessage(),
                        ['exception' => $rollbackThrowable]);
                }
            }
            if ($throwable instanceof ApiError) {
                throw $throwable;
            }
            throw ApiError::withDetails(Response::HTTP_INTERNAL_SERVER_ERROR, 'Resource action grant could not be added!',
                self::ADDING_RESOURCE_ACTION_GRANT_FAILED_ERROR_ID);
        }

        $this->eventDispatcher->dispatch(new ResourceActionGrantAddedEvent($resourceActionGrant));

        return $resourceActionGrant;
    }

    /**
     * @throws ApiError
     */
    public function removeResourceActionGrant(ResourceActionGrant $resourceActionGrant): void
    {
        try {
            $this->entityManager->remove($resourceActionGrant);
            $this->entityManager->flush();
        } catch (\Exception $e) {
            $apiError = ApiError::withDetails(Response::HTTP_INTERNAL_SERVER_ERROR, 'Resource action grant could not be removed!',
                self::REMOVING_RESOURCE_ACTION_GRANT_FAILED_ERROR_ID, ['message' => $e->getMessage()]);
            throw $apiError;
        }
    }

    public function removeResourceActionGrantByIdentifier(string $identifier): void
    {
        $resourceActionGrant = $this->getResourceActionGrantByIdentifier($identifier);
        if ($resourceActionGrant !== null) {
            $this->removeResourceActionGrant($resourceActionGrant);
        }
    }

    /**
     * @param string|array|null $resourceIdentifier
     *
     * @throws ApiError
     */
    public function removeGrantsByResourceClassAndIdentifier(
        ?string $resourceClass = null,
        mixed $resourceIdentifier = null,
        ?ResourceType $resourceType = ResourceType::RESOURCE
    ): void {
        $this->removeResourcesInternal(true, $resourceClass, $resourceIdentifier, $resourceType);
    }

    /**
     * @param string|array|null $resourceIdentifier
     *
     * @throws ApiError
     */
    public function removeAuthorizationResourcesByResourceClassAndIdentifier(
        ?string $resourceClass = null,
        mixed $resourceIdentifier = null,
        ?ResourceType $resourceType = ResourceType::RESOURCE
    ): void {
        $this->removeResourcesInternal(false, $resourceClass, $resourceIdentifier, $resourceType);
    }

    /**
     * @throws ApiError
     */
    public function addResourceToResourceGroup(string $resourceClass,
        string $resourceGroupResourceIdentifier,
        string $resourceIdentifier
    ): ResourceGroupMember {
        if (self::COLLECTION_RESOURCE_IDENTIFIER === $resourceIdentifier) {
            throw ApiError::withDetails(Response::HTTP_BAD_REQUEST,
                'Grouping collection resources is not supported',
                self::ADDING_RESOURCE_TO_GROUP_RESOURCE_FAILED_ERROR_ID);
        }

        $groupAuthorizationResourceMember = new ResourceGroupMember();
        $groupAuthorizationResourceMember->setIdentifier(Uuid::v7()->toRfc4122());
        $groupAuthorizationResourceMember->setGroupAuthorizationResource(
            $this->getOrCreateAuthorizationResource(
                $resourceClass, $resourceGroupResourceIdentifier, ResourceType::RESOURCE_GROUP)
        );
        $groupAuthorizationResourceMember->setMemberAuthorizationResource(
            $this->getOrCreateAuthorizationResource($resourceClass, $resourceIdentifier, ResourceType::RESOURCE)
        );

        try {
            $this->entityManager->persist($groupAuthorizationResourceMember);
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            throw ApiError::withDetails(Response::HTTP_INTERNAL_SERVER_ERROR,
                'Failed to add resource to group resource!',
                self::ADDING_RESOURCE_TO_GROUP_RESOURCE_FAILED_ERROR_ID,
                ['message' => $e->getMessage()]);
        }

        return $groupAuthorizationResourceMember;
    }

    public function removeResourceFromGroupResource(string $resourceClass, string $resourceGroupResourceIdentifier,
        string $resourceIdentifier): void
    {
        $RESOURCE_GROUP_MEMBER_ALIAS = self::RESOURCE_GROUP_MEMBER_ALIAS;
        $GROUP_AUTHORIZATION_RESOURCE_ALIAS = 'gar';
        $MEMBER_AUTHORIZATION_RESOURCE_ALIAS = 'mar';

        $innerQueryBuilder = $this->entityManager->createQueryBuilder();
        $innerQueryBuilder->select(self::RESOURCE_GROUP_MEMBER_ALIAS.'.identifier')
            ->from(ResourceGroupMember::class, self::RESOURCE_GROUP_MEMBER_ALIAS)
            ->innerJoin(AuthorizationResource::class, $GROUP_AUTHORIZATION_RESOURCE_ALIAS, Join::WITH,
                "$RESOURCE_GROUP_MEMBER_ALIAS.groupAuthorizationResource = $GROUP_AUTHORIZATION_RESOURCE_ALIAS.identifier")
            ->innerJoin(AuthorizationResource::class, $MEMBER_AUTHORIZATION_RESOURCE_ALIAS, Join::WITH,
                "$RESOURCE_GROUP_MEMBER_ALIAS.memberAuthorizationResource = $MEMBER_AUTHORIZATION_RESOURCE_ALIAS.identifier")
            ->where($innerQueryBuilder->expr()->eq($GROUP_AUTHORIZATION_RESOURCE_ALIAS.'.resourceClass', ':resourceClass'))
            ->andWhere($innerQueryBuilder->expr()->eq($MEMBER_AUTHORIZATION_RESOURCE_ALIAS.'.resourceClass', ':resourceClass'))
            ->setParameter(':resourceClass', $resourceClass)
            ->andWhere($innerQueryBuilder->expr()->eq($GROUP_AUTHORIZATION_RESOURCE_ALIAS.'.resourceIdentifier', ':resourceGroupResourceIdentifier'))
            ->setParameter(':resourceGroupResourceIdentifier', $resourceGroupResourceIdentifier)
            ->andWhere($innerQueryBuilder->expr()->eq($MEMBER_AUTHORIZATION_RESOURCE_ALIAS.'.resourceIdentifier', ':resourceIdentifier'))
            ->setParameter(':resourceIdentifier', $resourceIdentifier)
            ->andWhere($innerQueryBuilder->expr()->eq($GROUP_AUTHORIZATION_RESOURCE_ALIAS.'.resourceType', ':groupResourceType'))
            ->setParameter(':groupResourceType', ResourceType::RESOURCE_GROUP)
            ->andWhere($innerQueryBuilder->expr()->eq($MEMBER_AUTHORIZATION_RESOURCE_ALIAS.'.resourceType', ':resourceType'))
            ->setParameter(':resourceType', ResourceType::RESOURCE)
        ;

        $queryBuilder = $this->entityManager->createQueryBuilder();
        $queryBuilder
            ->delete(ResourceGroupMember::class, self::RESOURCE_GROUP_MEMBER_ALIAS.'_2')
            ->where($queryBuilder->expr()->in(self::RESOURCE_GROUP_MEMBER_ALIAS.'_2.identifier', $innerQueryBuilder->getDQL()));

        $queryBuilder->setParameters($innerQueryBuilder->getParameters()); // doctrine forgets the parameters of the inner query builder...

        try {
            $queryBuilder->getQuery()->execute();
        } catch (\Throwable $throwable) {
            $this->logger->error('Failed to remove resource from group resource: '.$throwable->getMessage(), ['exception' => $throwable]);
            throw ApiError::withDetails(Response::HTTP_INTERNAL_SERVER_ERROR, 'Failed to remove resource from group resource!',
                self::REMOVING_RESOURCE_FROM_GROUP_RESOURCE_FAILED_ERROR_ID);
        }
    }

    public function getAuthorizationResourceByResourceClassAndIdentifier(
        string $resourceClass, string $resourceIdentifier, ResourceType $resourceType = ResourceType::RESOURCE): ?AuthorizationResource
    {
        try {
            return $this->entityManager
                ->getRepository(AuthorizationResource::class)
                ->findOneBy([
                    'resourceClass' => $resourceClass,
                    'resourceIdentifier' => $resourceIdentifier,
                    'resourceType' => $resourceType->value,
                ]);
        } catch (\Exception $e) {
            throw ApiError::withDetails(Response::HTTP_INTERNAL_SERVER_ERROR, 'Failed to get resource item!',
                self::GETTING_RESOURCE_ITEM_FAILED_ERROR_ID, ['message' => $e->getMessage()]);
        }
    }

    /**
     * @throws ApiError
     */
    public function getResourceActionGrantByIdentifier(string $identifier): ?ResourceActionGrant
    {
        try {
            return UuidV7::isValid($identifier) ? $this->entityManager
                ->getRepository(ResourceActionGrant::class)
                ->find($identifier) : null;
        } catch (\Exception $e) {
            throw ApiError::withDetails(Response::HTTP_INTERNAL_SERVER_ERROR, 'Failed to get resource action item!',
                self::GETTING_RESOURCE_ACTION_GRANT_ITEM_FAILED_ERROR_ID, ['message' => $e->getMessage()]);
        }
    }

    /**
     * Get all grants
     * * that the user holds (personally or by static/dynamic user group)
     * * from all resources that the user owns.
     *
     * @param string[]|null $groupIdentifiers
     * @param string[]|null $dynamicUserGroupIdentifiers
     *
     * @return ResourceActionGrant[]
     */
    public function getResourceActionGrantsCurrentUserIsAuthorizedToRead(
        ?string $resourceClass = null,
        ?string $resourceIdentifier = null,
        ?ResourceType $resourceType = null,
        ?string $userIdentifier = null,
        ?array $groupIdentifiers = null,
        ?array $dynamicUserGroupIdentifiers = null,
        int $firstResultIndex = 0,
        ?int $maxNumResults = self::MAX_NUM_RESULTS_DEFAULT,
        array $options = []): array
    {
        return $this->getResourceActionGrantsInternal(
            self::GET_RESOURCE_ACTION_GRANTS_CURRENT_USER_IS_AUTHORIZED_TO_READ,
            resourceClass: $resourceClass,
            resourceIdentifier: $resourceIdentifier,
            resourceType: $resourceType,
            userIdentifier: $userIdentifier,
            groupIdentifiers: $groupIdentifiers,
            dynamicUserGroupIdentifiers: $dynamicUserGroupIdentifiers,
            firstResultIndex: $firstResultIndex,
            maxNumResults: $maxNumResults,
            options: $options
        );
    }

    /**
     * Parameters with null values will not be filtered on.
     * NOTE: The grant holder criteria (userIdentifier, groupIdentifiers, dynamicGroupIdentifiers) is logically combined
     * with an OR conjunction.
     *
     * @param string[] $groupIdentifiers
     * @param string[] $dynamicUserGroupIdentifiers
     *
     * @return ResourceActionGrant[]
     *
     * @throws ApiError
     */
    public function getResourceActionGrants(
        ?string $resourceClass = null,
        ?string $resourceIdentifier = null,
        ?ResourceType $resourceType = null,
        ?string $whereGrantingAction = null,
        ?string $userIdentifier = null,
        ?array $groupIdentifiers = null,
        ?array $dynamicUserGroupIdentifiers = null,
        int $firstResultIndex = 0,
        ?int $maxNumResults = self::MAX_NUM_RESULTS_DEFAULT,
        array $options = []
    ): array {
        return $this->getResourceActionGrantsInternal(
            self::GET_RESOURCE_ACTION_GRANTS,
            resourceClass: $resourceClass,
            resourceIdentifier: $resourceIdentifier,
            resourceType: $resourceType,
            whereGrantingAction: $whereGrantingAction,
            userIdentifier: $userIdentifier,
            groupIdentifiers: $groupIdentifiers,
            dynamicUserGroupIdentifiers: $dynamicUserGroupIdentifiers,
            firstResultIndex: $firstResultIndex,
            maxNumResults: $maxNumResults,
            options: $options
        );
    }

    /**
     * @param string[]|null $resourceIdentifiersIn
     * @param string[]|null $groupIdentifiers
     * @param string[]|null $dynamicUserGroupIdentifiers
     *
     * @return ResourceActionGrant[]
     */
    private function getResourceActionGrantsInternal(
        string $get,
        ?string $resourceClass = null,
        ?string $resourceIdentifier = null,
        ?array $resourceIdentifiersIn = null,
        ?ResourceType $resourceType = null,
        ?string $whereGrantingAction = null,
        ?string $userIdentifier = null,
        ?array $groupIdentifiers = null,
        ?array $dynamicUserGroupIdentifiers = null,
        int $firstResultIndex = 0,
        ?int $maxNumResults = null,
        array $options = []
    ): array {
        $whereActionIn = null;
        if (null !== $whereGrantingAction) {
            $whereActionIn = $whereGrantingAction === AuthorizationService::OWN_ACTION ?
                [AuthorizationService::OWN_ACTION] :
                [$whereGrantingAction, AuthorizationService::OWN_ACTION];
        }

        $resourceActionGrants = [];
        /** @var array<string, array<string, array<ResourceActionGrant>>> $grantsForDynamicResourceGroups */
        $grantsForDynamicResourceGroups = [];
        $resolvingDynamicResourceGroupRequestedEvent = new ResolvingDynamicResourceGroupRequestedEvent(
            $this->resolvingDynamicResourceGroupsRequestCache
        );
        $ownedDynamicResourceGroupMemberIdentifiers = [];

        foreach ($this->getInternal(
            $get,
            resourceClass: $resourceClass,
            resourceIdentifier: $resourceIdentifier,
            resourceIdentifiersIn: $resourceIdentifiersIn,
            resourceType: $resourceType,
            whereActionIn: $whereActionIn,
            userIdentifier: $userIdentifier,
            groupIdentifiers: $groupIdentifiers,
            dynamicUserGroupIdentifiers: $dynamicUserGroupIdentifiers,
            firstResultIndex: $firstResultIndex,
            maxNumResults: $maxNumResults,
            options: $options) as $row) {
            $resourceActionGrant = $this->hydrateResourceActionGrant($row);

            if (self::GET_RESOURCE_ACTION_GRANTS_CURRENT_USER_IS_AUTHORIZED_TO_READ === $get
                && (AuthorizationService::OWN_ACTION === $resourceActionGrant->getAction()
                    || AuthorizationService::OWNER_ROLE_IDENTIFIER === $resourceActionGrant->getRole()?->getIdentifier())
                && $resourceActionGrant->getResourceType() === ResourceType::RESOURCE
                && (
                    (null === $resourceIdentifier && null === $resourceIdentifiersIn)
                    || (null !== $resourceIdentifier && $resourceIdentifier === $resourceActionGrant->getResourceIdentifier())
                    || (null !== $resourceIdentifiersIn && in_array($resourceActionGrant->getResourceIdentifier(), $resourceIdentifiersIn, true))
                )
            ) {
                $ownedDynamicResourceGroupMemberIdentifiers[$resourceActionGrant->getResourceClass()][] =
                    $resourceActionGrant->getResourceIdentifier();
            }

            // if single resources are requested
            // and the grant is for a dynamic resource group,
            // we need to resolve the dynamic resource group to its member resources
            if (
                in_array($resourceType, [null, ResourceType::RESOURCE], true)
                && ResourceType::DYNAMIC_RESOURCE_GROUP === $resourceActionGrant->getResourceType()
            ) {
                assert(null === $resourceClass || $resourceClass === $resourceActionGrant->getResourceClass());

                $grantsForDynamicResourceGroups[
                $resourceActionGrant->getResourceClass()][$resourceActionGrant->getResourceIdentifier()][] = $resourceActionGrant;
                $resolvingDynamicResourceGroupRequestedEvent->requestDynamicResourceGroupResolution(
                    $resourceActionGrant->getResourceClass(),
                    $resourceActionGrant->getResourceIdentifier(),
                );

                // if any resource type is welcome,
                // and the resource identifier passes given the filter,
                // we return the dynamic resource group grants as well
                if (null === $resourceType
                    && ((null === $resourceIdentifier && null === $resourceIdentifiersIn)
                        || (null !== $resourceIdentifier && $resourceIdentifier === $resourceActionGrant->getResourceIdentifier())
                        || (null !== $resourceIdentifiersIn && in_array($resourceActionGrant->getResourceIdentifier(), $resourceIdentifiersIn, true))
                    )
                ) {
                    $resourceActionGrants[$resourceActionGrant->getIdentifier()] = $resourceActionGrant;
                }
            } else {
                $resourceActionGrants[$resourceActionGrant->getIdentifier()] = $resourceActionGrant;
            }
        }

        $this->resolveDynamicResourceGroups(
            $resolvingDynamicResourceGroupRequestedEvent,
            $resourceIdentifier,
            $resourceIdentifiersIn,
            function (
                string $resourceClass,
                string $dynamicResourceGroupIdentifier,
                array $resolvedResourceIdentifiersPassingFilter
            ) use ($grantsForDynamicResourceGroups, &$resourceActionGrants, &$ownedDynamicResourceGroupMemberIdentifiers) {
                $grantsForDynamicResourceGroup = $grantsForDynamicResourceGroups[$resourceClass][$dynamicResourceGroupIdentifier] ?? [];
                $isDynamicResourceGroupOwnedByCurrentUser = false === empty(
                    array_filter(
                        $grantsForDynamicResourceGroup,
                        function (ResourceActionGrant $resourceActionGrant): bool {
                            return AuthorizationService::OWN_ACTION === $resourceActionGrant->getAction()
                                || AuthorizationService::OWNER_ROLE_IDENTIFIER === $resourceActionGrant->getRole()?->getIdentifier();
                        }
                    )
                );
                if ($isDynamicResourceGroupOwnedByCurrentUser) {
                    $ownedDynamicResourceGroupMemberIdentifiers[$resourceClass] = array_merge(
                        $ownedDynamicResourceGroupMemberIdentifiers[$resourceClass] ?? [],
                        $resolvedResourceIdentifiersPassingFilter
                    );
                }

                foreach ($grantsForDynamicResourceGroup as $grantForDynamicResourceGroup) {
                    foreach ($resolvedResourceIdentifiersPassingFilter as $resourceIdentifierPassingFilter) {
                        $inheritedGrant = ResourceActionGrant::create(
                            identifier: null,
                            inheritedFromIdentifier: $grantForDynamicResourceGroup->getIdentifier(),
                            resourceClass: $grantForDynamicResourceGroup->getResourceClass(),
                            resourceIdentifier: $resourceIdentifierPassingFilter,
                            resourceType: ResourceType::RESOURCE,
                            action: $grantForDynamicResourceGroup->getAction(),
                            role: $grantForDynamicResourceGroup->getRole(),
                            userIdentifier: $grantForDynamicResourceGroup->getUserIdentifier(),
                            userGroup: $grantForDynamicResourceGroup->getUserGroup(),
                            dynamicUserGroupIdentifier: $grantForDynamicResourceGroup->getDynamicUserGroupIdentifier(),
                            shareable: $grantForDynamicResourceGroup->getShareable(),
                            shareOf: $grantForDynamicResourceGroup->getShareOf(),
                            creatorId: $grantForDynamicResourceGroup->getCreatorId(),
                            dateCreated: $grantForDynamicResourceGroup->getDateCreated(),
                            isResourceOwnedByCurrentUser: $isDynamicResourceGroupOwnedByCurrentUser,
                        );
                        $resourceActionGrants[$inheritedGrant->getIdentifier()] = $inheritedGrant;
                    }
                }
            }
        );

        if (self::GET_RESOURCE_ACTION_GRANTS_CURRENT_USER_IS_AUTHORIZED_TO_READ === $get
            && false === empty($ownedDynamicResourceGroupMemberIdentifiers)) {
            foreach ($ownedDynamicResourceGroupMemberIdentifiers as $resourceClass => $resourceIdentifiers) {
                foreach ($this->getResourceActionGrantsInternal(
                    self::GET_RESOURCE_ACTION_GRANTS,
                    resourceClass: $resourceClass,
                    resourceIdentifiersIn: $resourceIdentifiers,
                    resourceType: ResourceType::RESOURCE,
                ) as $grant) {
                    $grant->setIsResourceOwnedByCurrentUser(true);
                    $resourceActionGrants[$grant->getIdentifier()] = $grant;
                }
            }
        }

        return array_values($resourceActionGrants);
    }

    /**
     * Gets all resource action grants for one resource item page defined by the first result
     * index and the maximum number of result (page) items ordered by resource.
     *
     * Parameters with null values will not be filtered on.
     * NOTE: The grant holder criteria (userIdentifier, groupIdentifiers, dynamicGroupIdentifiers) is logically combined
     * with an OR conjunction.
     *
     * @return GrantedActions[]
     *
     * @throws ApiError
     */
    public function getGrantedActionsCollection(
        ?string $resourceClass = null,
        ?string $resourceIdentifier = null,
        ?ResourceType $resourceType = ResourceType::RESOURCE,
        ?string $whereIsGrantedAction = null,
        ?string $userIdentifier = null,
        ?array $groupIdentifiers = null,
        ?array $dynamicUserGroupIdentifiers = null,
        int $firstResultIndex = 0,
        ?int $maxNumResults = self::MAX_NUM_RESULTS_DEFAULT,
        array $options = []
    ): array {
        $whereActionIn = null;
        if ($whereIsGrantedAction !== null) {
            $whereActionIn = $whereIsGrantedAction === AuthorizationService::OWN_ACTION ?
                [AuthorizationService::OWN_ACTION] :
                [$whereIsGrantedAction, AuthorizationService::OWN_ACTION];
        }

        /** @var GrantedActions[] $grantedActionsCollection */
        $grantedActionsCollection = [];
        $currentGrantedActionsEntity = null;

        $resolveDynamicResourceGroups =
            ($options[self::RESOLVE_DYNAMIC_RESOURCE_GROUPS_OPTION] ?? true)
            && in_array($resourceType, [null, ResourceType::RESOURCE], true);
        $resolvingDynamicResourceGroupRequestedEvent = new ResolvingDynamicResourceGroupRequestedEvent(
            $this->resolvingDynamicResourceGroupsRequestCache
        );
        /** @var GrantedActions[] $grantedActionsCollectionForDynamicResourceGroups */
        $grantedActionsCollectionForDynamicResourceGroups = [];

        foreach ($this->getInternal(
            self::GET_GRANTED_ACTIONS,
            $resourceClass,
            $resourceIdentifier,
            resourceType: $resourceType,
            whereActionIn: $whereActionIn,
            userIdentifier: $userIdentifier,
            groupIdentifiers: $groupIdentifiers,
            dynamicUserGroupIdentifiers: $dynamicUserGroupIdentifiers,
            firstResultIndex: $firstResultIndex,
            maxNumResults: $maxNumResults,
            options: $options) as $row) {
            $currentResourceClass = $row['resource_resource_class'];
            $currentResourceIdentifier = $row['resource_resource_identifier'];
            $currentResourceType = ResourceType::tryFrom((int) $row['resource_resource_type']) ?? ResourceType::RESOURCE;
            $action = $row['action_action'];

            if (null !== $whereIsGrantedAction
                && false === $this->isAvailableResourceClassAction(
                    $currentResourceClass, $whereIsGrantedAction, $currentResourceIdentifier)) {
                // if the action to be granted for the returned resources is not defined for the resource class and type,
                // drop the resource
                continue;
            }

            // NOTE: results are ordered by resource
            if ($currentResourceClass !== $currentGrantedActionsEntity?->getResourceClass()
                || $currentResourceIdentifier !== $currentGrantedActionsEntity?->getResourceIdentifier()
                || $currentResourceType !== $currentGrantedActionsEntity->getResourceType()) {
                $currentGrantedActionsEntity = new GrantedActions();
                $currentGrantedActionsEntity->setResourceClass($currentResourceClass);
                $currentGrantedActionsEntity->setResourceIdentifier($currentResourceIdentifier);
                $currentGrantedActionsEntity->setResourceType($currentResourceType);

                $compoundResourceKey = self::toCompoundResourceKey(
                    $currentResourceClass,
                    $currentResourceIdentifier,
                    $currentResourceType
                );

                if ($resolveDynamicResourceGroups
                    && ResourceType::DYNAMIC_RESOURCE_GROUP === $currentResourceType) {
                    $resolvingDynamicResourceGroupRequestedEvent->requestDynamicResourceGroupResolution(
                        $currentResourceClass,
                        $currentResourceIdentifier
                    );
                    $grantedActionsCollectionForDynamicResourceGroups[$compoundResourceKey] = $currentGrantedActionsEntity;
                } else {
                    $grantedActionsCollection[$compoundResourceKey] = $currentGrantedActionsEntity;
                }
            }

            // DESIGN NOTE: if the own action is granted, we return all available actions for the resource class and type
            if (false === in_array(
                AuthorizationService::OWN_ACTION, $currentGrantedActionsEntity->getActions(), true)) {
                if (AuthorizationService::OWN_ACTION === $action) {
                    $actionType = AvailableResourceClassAction::getActionTypeForResourceIdentifier($currentResourceIdentifier);
                    $currentGrantedActionsEntity->setActions(
                        $this->getAvailableActionsCached($currentResourceClass)[$actionType] ?? []
                    );
                } else {
                    $currentGrantedActionsEntity->addAction($action);
                }
            }
        }

        if ($resolveDynamicResourceGroups) {
            $this->resolveDynamicResourceGroups(
                $resolvingDynamicResourceGroupRequestedEvent,
                $resourceIdentifier,
                null,
                function (
                    string $resourceClass,
                    string $dynamicResourceGroupIdentifier,
                    array $resolvedResourceIdentifiersPassingFilter) use (
                    $resourceType,
                    $resourceIdentifier,
                    &$grantedActionsCollection,
                    $grantedActionsCollectionForDynamicResourceGroups
                ): void {
                    $grantedActionsForDynamicResourceGroup = $grantedActionsCollectionForDynamicResourceGroups[
                        self::toCompoundResourceKey(
                            $resourceClass,
                            $dynamicResourceGroupIdentifier,
                            ResourceType::DYNAMIC_RESOURCE_GROUP
                        )
                    ];

                    foreach ($resolvedResourceIdentifiersPassingFilter as $resolvedResourceIdentifier) {
                        $compoundResolvedResourceKey = self::toCompoundResourceKey(
                            $resourceClass,
                            $resolvedResourceIdentifier,
                            ResourceType::RESOURCE
                        );
                        if ($grantedActionsEntity = $grantedActionsCollection[$compoundResolvedResourceKey] ?? null) {
                            $grantedActionsEntity->setActions(
                                array_values(array_unique(array_merge(
                                    $grantedActionsEntity->getActions(),
                                    $grantedActionsForDynamicResourceGroup->getActions()
                                )))
                            );
                        } else {
                            $inheritedGrantedActions = clone $grantedActionsForDynamicResourceGroup;
                            $inheritedGrantedActions->setResourceIdentifier($resolvedResourceIdentifier);
                            $inheritedGrantedActions->setResourceType(ResourceType::RESOURCE);
                            $grantedActionsCollection[$compoundResolvedResourceKey] = $inheritedGrantedActions;
                        }
                    }

                    // if any resource type is welcome,
                    // and the resource identifier passes given the filter
                    // we also return the granted actions for the dynamic resource group itself
                    if (null === $resourceType
                        && (null === $resourceIdentifier || $dynamicResourceGroupIdentifier === $resourceIdentifier)) {
                        $grantedActionsCollection[$resourceClass.$dynamicResourceGroupIdentifier] =
                            $grantedActionsForDynamicResourceGroup;
                    }
                }
            );
        }

        return array_values($grantedActionsCollection);
    }

    private function getInternal(
        string $get,
        ?string $resourceClass = null,
        ?string $resourceIdentifier = null,
        ?array $resourceIdentifiersIn = null,
        ?ResourceType $resourceType = null,
        ?array $whereActionIn = null,
        ?string $userIdentifier = null,
        ?array $groupIdentifiers = null,
        ?array $dynamicUserGroupIdentifiers = null,
        int $firstResultIndex = 0, ?int $maxNumResults = self::MAX_NUM_RESULTS_DEFAULT, array $options = []): array
    {
        [$sql, $parameterValues, $parameterTypes] = $this->getQueryInternal(
            $get,
            resourceClass: $resourceClass,
            resourceIdentifier: $resourceIdentifier,
            resourceIdentifiersIn: $resourceIdentifiersIn,
            resourceTypes: null === $resourceType ?
                null :
                (ResourceType::RESOURCE === $resourceType ?
                    [ResourceType::RESOURCE, ResourceType::DYNAMIC_RESOURCE_GROUP] : [$resourceType]),
            whereActionIn: $whereActionIn,
            userIdentifier: $userIdentifier,
            groupIdentifiers: $groupIdentifiers,
            dynamicUserGroupIdentifiers: $dynamicUserGroupIdentifiers,
            firstResultIndex: $firstResultIndex,
            maxNumResults: $maxNumResults,
            options: $options);

        try {
            return $this->entityManager->getConnection()->executeQuery(
                $sql, $parameterValues, $parameterTypes)->fetchAllAssociative();
        } catch (\Throwable $throwable) {
            // dump($throwable->getMessage());
            $this->logger->error("Failed to get $get: ".$throwable->getMessage(), ['exception' => $throwable]);
            throw ApiError::withDetails(Response::HTTP_INTERNAL_SERVER_ERROR,
                "Failed to get $get",
                self::GETTING_RESOURCE_ACTION_GRANT_COLLECTION_FAILED_ERROR_ID
            );
        }
    }

    /**
     * @param ResourceType[]|null $resourceTypes
     *
     * @throws ApiError
     */
    private function getQueryInternal(
        string $get,
        ?string $resourceClass = null,
        ?string $resourceIdentifier = null,
        ?array $resourceIdentifiersIn = null,
        ?array $resourceTypes = null,
        ?array $whereActionIn = null,
        ?string $userIdentifier = null,
        ?array $groupIdentifiers = null,
        ?array $dynamicUserGroupIdentifiers = null,
        int $firstResultIndex = 0,
        ?int $maxNumResults = self::MAX_NUM_RESULTS_DEFAULT,
        array $options = []
    ): array {
        $COLLECTION_RESOURCE_IDENTIFIER = self::COLLECTION_RESOURCE_IDENTIFIER;

        $parameterValues = [];
        $parameterTypes = [];

        $authorizationResourceCriteria = $this->getAuthorizationResourceCriteria(
            null,
            $resourceClass,
            $resourceIdentifier,
            $resourceIdentifiersIn,
            $resourceTypes,
            $parameterValues,
            $parameterTypes,
            $options);

        $grantHolderCriteria = $this->getGrantHolderCriteria(
            null,
            $userIdentifier,
            $groupIdentifiers,
            $dynamicUserGroupIdentifiers,
            $parameterValues, $parameterTypes);

        $limitAndOffsetStatement = ($maxNumResults !== null ? "LIMIT $maxNumResults" : '').
            ($firstResultIndex > 0 ? " OFFSET $firstResultIndex" : '');

        switch ($get) {
            case self::GET_GRANTED_ACTIONS:
                $actionCriteria = $this->getActionCriteria('action_action',
                    $whereActionIn, $parameterValues, $parameterTypes);
                // The action's resource class and type must match the resource's resource class and type.
                // NOTE: needed for roles, where we currently allow to combine actions of different resource classes and types
                $actionResourceClassAndTypeCriteria = "
                (
                    arca.resource_class IS NULL
                    OR rwg.resource_class = arca.resource_class
                ) AND (
                    (
                        arca.action_type = 0
                        AND rwg.resource_identifier != '$COLLECTION_RESOURCE_IDENTIFIER'
                    ) OR (
                        arca.action_type = 1
                        AND rwg.resource_identifier = '$COLLECTION_RESOURCE_IDENTIFIER'
                    )
                )";
                $grantCriteria = "$grantHolderCriteria AND $actionResourceClassAndTypeCriteria";
                break;

            case self::GET_RESOURCE_ACTION_GRANTS_CURRENT_USER_IS_AUTHORIZED_TO_READ:
                $actionCriteria = $this->getActionCriteria('arca.action',
                    $whereActionIn, $parameterValues, $parameterTypes);
                $grantCriteria = $actionCriteria;
                break;

            case self::GET_RESOURCE_ACTION_GRANTS:
                $actionCriteria = $this->getActionCriteria('arca.action',
                    $whereActionIn, $parameterValues, $parameterTypes);
                $grantCriteria = "$grantHolderCriteria AND $actionCriteria";
                break;

            default:
                throw new \RuntimeException('Invalid get parameter');
        }

        $sql = "
            -- resources matching criteria
            WITH resources AS (
                SELECT *
                FROM authorization_resources
                WHERE $authorizationResourceCriteria
            ),
            -- resources matching criteria with resource groups they are member of
            resources_with_groups AS (
                SELECT r.*,
                       r.identifier as original_resource_identifier
                FROM resources r

                UNION

                SELECT r.*,
                       rgm.group_authorization_resource_identifier as original_resource_identifier
                FROM resources r
                INNER JOIN authorization_resource_group_members rgm
                ON r.identifier = rgm.member_authorization_resource_identifier
            ),
            -- all grants for those resources
            grants_with_resource_ids as (
                SELECT rag.*,
                       rwg.identifier as resource_identifier,
                       rwg.original_resource_identifier as original_resource_identifier,
                       rwg.resource_class as resource_resource_class,
                       rwg.resource_identifier as resource_resource_identifier,
                       rwg.resource_type as resource_resource_type,
                       arca.identifier as action_identifier,
                       arca.action as action_action,
                       arca.resource_class as action_resource_class,
                       arca.action_type as action_action_type,
                       ra.role_identifier as role_role_identifier
                FROM authorization_resource_action_grants rag
                INNER JOIN resources_with_groups rwg
                    ON rag.authorization_resource_identifier = rwg.original_resource_identifier
                LEFT JOIN authorization_role_actions AS ra
                    ON ra.role_identifier = rag.role_identifier
                INNER JOIN authorization_available_resource_class_actions arca
                    ON arca.identifier = COALESCE(
                        rag.available_resource_class_action_identifier,
                        ra.available_resource_class_action_identifier
                    )
                WHERE $grantCriteria
            )
          ";

        switch ($get) {
            case self::GET_GRANTED_ACTIONS:
                $sql .= ",
                    resource_ids_page as (
                        SELECT resource_identifier,
                               original_resource_identifier
                        FROM grants_with_resource_ids
                        WHERE $actionCriteria
                        GROUP BY resource_identifier
                        ORDER BY resource_identifier
                        $limitAndOffsetStatement
                    )
                    SELECT rag_rid.*
                    FROM grants_with_resource_ids rag_rid
                    JOIN resource_ids_page rid_page
                    ON rag_rid.resource_identifier = rid_page.resource_identifier
                    GROUP BY rag_rid.resource_identifier,
                             action_identifier
                    ORDER BY rag_rid.resource_identifier
                ";
                break;

            case self::GET_RESOURCE_ACTION_GRANTS_CURRENT_USER_IS_AUTHORIZED_TO_READ:
                $sql .= ",
                    grants_where_grant_holder AS (
                        SELECT *
                        FROM grants_with_resource_ids
                        WHERE $grantHolderCriteria
                    ),
                    resource_ids_where_owner AS (
                        SELECT resource_identifier
                        FROM grants_where_grant_holder
                        WHERE action_action = 'own'
                    )
                    SELECT grants_rid.*,
                           rids_owner.resource_identifier AS owned_resource_identifier
                    FROM grants_with_resource_ids grants_rid
                    LEFT JOIN resource_ids_where_owner rids_owner
                    ON grants_rid.resource_identifier = rids_owner.resource_identifier
                    WHERE $grantHolderCriteria
                    OR rids_owner.resource_identifier IS NOT NULL
                    OR EXISTS (
                        SELECT 1
                        FROM grants_where_grant_holder parent_grant
                        WHERE parent_grant.identifier = grants_rid.share_of_identifier
                    )
                    GROUP BY identifier,
                             grants_rid.resource_identifier
                    ORDER BY grants_rid.resource_identifier
                    $limitAndOffsetStatement
                ";
                break;

            case self::GET_RESOURCE_ACTION_GRANTS:
                $sql .= "
                    SELECT *
                    FROM grants_with_resource_ids
                    GROUP BY identifier,
                             resource_identifier
                    ORDER BY resource_identifier
                    $limitAndOffsetStatement
                ";
                break;
        }

        return [$sql, $parameterValues, $parameterTypes];
    }

    /**
     * @throws ApiError
     */
    private function validateResourceActionGrant(ResourceActionGrant $resourceActionGrant): void
    {
        if (null === $resourceActionGrant->getResourceClass()) {
            throw ApiError::withDetails(
                Response::HTTP_BAD_REQUEST,
                'resourceClass must be provided',
                self::RESOURCE_ACTION_GRANT_INVALID_ERROR_ID);
        }

        if (null === $resourceActionGrant->getResourceIdentifier()) {
            throw ApiError::withDetails(
                Response::HTTP_BAD_REQUEST,
                'resourceIdentifier must be provided',
                self::RESOURCE_ACTION_GRANT_INVALID_ERROR_ID);
        }

        $providedGrantHolderIdentifiers = array_filter([
            $resourceActionGrant->getUserIdentifier() !== null,
            $resourceActionGrant->getUserGroup() !== null,
            $resourceActionGrant->getDynamicUserGroupIdentifier() !== null,
        ]);

        if (1 !== count($providedGrantHolderIdentifiers)) {
            throw ApiError::withDetails(
                Response::HTTP_BAD_REQUEST,
                'Exactly one of userIdentifier, userGroup or dynamicUserGroupIdentifier must be provided',
                self::RESOURCE_ACTION_GRANT_INVALID_ERROR_ID);
        }

        $providedAllowedActionsIdentifiers = array_filter([
            $resourceActionGrant->getAction() !== null,
            $resourceActionGrant->getRole() !== null,
        ]);
        if (1 !== count($providedAllowedActionsIdentifiers)) {
            throw ApiError::withDetails(Response::HTTP_BAD_REQUEST,
                'Exactly one of \'action\' or \'role\' must be provided',
                self::RESOURCE_ACTION_GRANT_INVALID_ERROR_ID);
        }

        if ($action = $resourceActionGrant->getAction()) {
            $availableResourceClassAction = $this->getAvailableResourceClassAction(
                $resourceActionGrant->getResourceClass(),
                $action,
                AvailableResourceClassAction::getActionTypeForResourceIdentifier($resourceActionGrant->getResourceIdentifier())
            );

            if (null === $availableResourceClassAction) {
                if (false === $this->isAvailableResourceClass($resourceActionGrant->getResourceClass())) {
                    throw ApiError::withDetails(Response::HTTP_BAD_REQUEST,
                        "resourceClass is invalid: resource class '".$resourceActionGrant->getResourceClass()."' is not defined",
                        self::RESOURCE_ACTION_GRANT_INVALID_ERROR_ID, [
                            $resourceActionGrant->getResourceClass(),
                        ]
                    );
                }
                throw ApiError::withDetails(Response::HTTP_BAD_REQUEST,
                    "action is invalid: action '$action' is not defined for resource class '".
                    $resourceActionGrant->getResourceClass()."'",
                    self::RESOURCE_ACTION_GRANT_INVALID_ERROR_ID, [
                        $action,
                        $resourceActionGrant->getResourceClass(),
                    ]
                );
            }
            $resourceActionGrant->setAvailableResourceClassAction($availableResourceClassAction);
        }
    }

    /**
     * @param string|array|null $resourceIdentifiers
     */
    private function removeResourcesInternal(bool $removeGrantsOnly, ?string $resourceClass, mixed $resourceIdentifiers, ?ResourceType $resourceType): void
    {
        try {
            $RESOURCE_ACTION_GRANT_ALIAS = self::RESOURCE_ACTION_GRANT_ALIAS;
            $RESOURCE_ALIAS_INNER = self::RESOURCE_ALIAS.'2';
            $RESOURCE_ALIAS = self::RESOURCE_ALIAS;

            // NOTE: sqlite doesn't support DELETE with JOIN, so we use a subquery instead
            $resourceQueryBuilder = $this->entityManager->createQueryBuilder()
                ->select("$RESOURCE_ALIAS_INNER.identifier")
                ->from(AuthorizationResource::class, $RESOURCE_ALIAS_INNER);

            if (null !== $resourceClass) {
                $resourceQueryBuilder
                    ->andWhere("$RESOURCE_ALIAS_INNER.resourceClass = :resourceClass")
                    ->setParameter('resourceClass', $resourceClass);
            }
            if (null !== $resourceType) {
                $resourceQueryBuilder
                    ->andWhere("$RESOURCE_ALIAS_INNER.resourceType = :resourceType")
                    ->setParameter('resourceType', $resourceType->value);
            }
            if (null !== $resourceIdentifiers) {
                if (is_array($resourceIdentifiers)) {
                    if ([] === $resourceIdentifiers) {
                        $resourceQueryBuilder->andWhere('1=0');
                    } else {
                        $resourceQueryBuilder
                            ->andWhere("$RESOURCE_ALIAS_INNER.resourceIdentifier IN (:resourceIdentifiers)")
                            ->setParameter('resourceIdentifiers', $resourceIdentifiers);
                    }
                } elseif (is_string($resourceIdentifiers)) {
                    $resourceQueryBuilder
                        ->andWhere("$RESOURCE_ALIAS_INNER.resourceIdentifier = :resourceIdentifier")
                        ->setParameter('resourceIdentifier', $resourceIdentifiers);
                }
            }

            $queryBuilder = $this->entityManager->createQueryBuilder();
            if ($removeGrantsOnly) {
                $queryBuilder
                    ->delete(ResourceActionGrant::class, $RESOURCE_ACTION_GRANT_ALIAS)
                    ->where($queryBuilder->expr()->in(
                        "$RESOURCE_ACTION_GRANT_ALIAS.authorizationResource",
                        $resourceQueryBuilder->getDQL()))
                    ->setParameters($resourceQueryBuilder->getParameters());
            } else {
                $queryBuilder
                    ->delete(AuthorizationResource::class, $RESOURCE_ALIAS)
                    ->where($queryBuilder->expr()->in("$RESOURCE_ALIAS.identifier", $resourceQueryBuilder->getDQL()))
                    ->setParameters($resourceQueryBuilder->getParameters());
            }

            $queryBuilder->getQuery()->execute();
        } catch (\Throwable $throwable) {
            $this->logger->error('Failed to remove resource: '.$throwable->getMessage(), [
                'exception' => $throwable,
                'resourceClass' => $resourceClass,
                'resourceIdentifiers' => $resourceIdentifiers,
                'resourceType' => $resourceType->value,
                'removeGrantsOnly' => $removeGrantsOnly,
            ]);
            throw ApiError::withDetails(Response::HTTP_INTERNAL_SERVER_ERROR,
                'Resource could not be removed!', self::REMOVING_RESOURCE_FAILED_ERROR_ID,
                ['message' => $throwable->getMessage()]);
        }
    }

    /**
     * @throws ApiError
     */
    private function getOrCreateAuthorizationResource(string $resourceClass, string $resourceIdentifier,
        ResourceType $resourceType): AuthorizationResource
    {
        if (null === ($authorizationResource =
                $this->getAuthorizationResourceByResourceClassAndIdentifier($resourceClass, $resourceIdentifier, $resourceType))) {
            $authorizationResource = $this->addAuthorizationResourceInternal(
                $resourceClass,
                $resourceIdentifier,
                $resourceType
            );
        }

        return $authorizationResource;
    }

    /**
     * @param string|null $resourceClass May be null for own action
     */
    private function getAvailableResourceClassAction(
        ?string $resourceClass,
        string $action,
        int $actionType): ?AvailableResourceClassAction
    {
        return self::getAvailableResourceClassActionStatic($this->entityManager,
            $resourceClass, $action, $actionType);
    }

    private function addAuthorizationResourceInternal(
        string $resourceClass,
        string $resourceIdentifier,
        ResourceType $resourceType): AuthorizationResource
    {
        if (false === $this->isAvailableResourceClass($resourceClass)) {
            throw ApiError::withDetails(Response::HTTP_BAD_REQUEST,
                "resource class '".$resourceClass."' is not defined",
                self::ADDING_AUTHORIZATION_RESOURCE_FAILED_ERROR_ID);
        }

        if (str_contains($resourceIdentifier, UserAttributeProvider::SEPARATOR)) {
            throw ApiError::withDetails(Response::HTTP_BAD_REQUEST,
                sprintf("resource identifier must not contain the reserved character '%s'",
                    UserAttributeProvider::SEPARATOR),
                self::ADDING_AUTHORIZATION_RESOURCE_FAILED_ERROR_ID
            );
        }

        if (ResourceType::RESOURCE_GROUP === $resourceType
            && $resourceIdentifier === self::COLLECTION_RESOURCE_IDENTIFIER) {
            throw ApiError::withDetails(Response::HTTP_BAD_REQUEST,
                'resource groups can not be collection resources',
                self::ADDING_AUTHORIZATION_RESOURCE_FAILED_ERROR_ID);
        }

        try {
            $authorizationResource = new AuthorizationResource();
            $authorizationResource->setIdentifier(Uuid::v7()->toRfc4122());
            $authorizationResource->setResourceClass($resourceClass);
            $authorizationResource->setResourceIdentifier($resourceIdentifier);
            $authorizationResource->setResourceType($resourceType);

            $this->entityManager->persist($authorizationResource);
            $this->entityManager->flush();

            return $authorizationResource;
        } catch (\Throwable $throwable) {
            $this->logger->error('Failed to add resource: '.$throwable->getMessage(), ['exception' => $throwable]);
            throw ApiError::withDetails(Response::HTTP_INTERNAL_SERVER_ERROR, 'Resource could not be added!',
                self::ADDING_AUTHORIZATION_RESOURCE_FAILED_ERROR_ID);
        }
    }

    private function getAuthorizationResourceCriteria(
        ?string $authorizationResourceAlias,
        ?string $resourceClass = null,
        ?string $resourceIdentifier = null,
        ?array $resourceIdentifiersIn = null,
        ?array $resourceTypes = null,
        array &$parameterValues = [],
        array &$parameterTypes = [],
        array $options = []
    ): string {
        $COLLECTION_RESOURCE_IDENTIFIER = self::COLLECTION_RESOURCE_IDENTIFIER;

        if (null === $resourceClass) {
            $resourceClassCriteria = 'true';
        } else {
            $resourceClassCriteria = ($authorizationResourceAlias ? $authorizationResourceAlias.'.' : '').
                'resource_class = :resourceClass';
            $parameterValues['resourceClass'] = $resourceClass;
        }

        $resourceIdentifierCriteria = 'true';
        if (null !== $resourceIdentifier || null !== $resourceIdentifiersIn) {
            if (null !== $resourceIdentifier) {
                $resourceIdentifierCriteria = ($authorizationResourceAlias ? $authorizationResourceAlias.'.' : '').
                    'resource_identifier = :resourceIdentifier';
                $parameterValues['resourceIdentifier'] = $resourceIdentifier;
            } elseif (null !== $resourceIdentifiersIn) {
                if ([] === $resourceIdentifiersIn) {
                    $resourceIdentifierCriteria = 'false';
                } else {
                    $resourceIdentifierCriteria = ($authorizationResourceAlias ? $authorizationResourceAlias.'.' : '').
                        'resource_identifier IN (:resourceIdentifier)';
                    $parameterValues['resourceIdentifier'] = $resourceIdentifiersIn;
                    $parameterTypes['resourceIdentifier'] = ArrayParameterType::STRING;
                }
            }
            // even if a resource identifier filter is provided, we still want to include the dynamic resource group type,
            // because the resource may be a member of a dynamic resource group.
            if (null === $resourceTypes || in_array(ResourceType::RESOURCE, $resourceTypes, true)) {
                $resourceIdentifierCriteria =
                    "($resourceIdentifierCriteria OR resource_type = :dynamicResourceGroupType)";
                $parameterValues['dynamicResourceGroupType'] = ResourceType::DYNAMIC_RESOURCE_GROUP->value;
            }
        }

        if (null === $resourceTypes) {
            $resourceTypeCriteria = 'true';
        } elseif ([] !== $resourceTypes) {
            $resourceTypeValues = array_map(function (ResourceType $rt): int {
                return $rt->value;
            }, $resourceTypes);
            $resourceTypeCriteria = ($authorizationResourceAlias ? $authorizationResourceAlias.'.' : '').
                'resource_type IN (:resourceTypes)';
            $parameterValues['resourceTypes'] = $resourceTypeValues;
            $parameterTypes['resourceTypes'] = ArrayParameterType::INTEGER;
        } else {
            $resourceTypeCriteria = 'false';
        }

        $excludeCollectionResourceIdentifierCriteria = 'true';
        if ($options[self::EXCLUDE_COLLECTION_RESOURCE_OPTION] ?? false) {
            $excludeCollectionResourceIdentifierCriteria =
                ($authorizationResourceAlias ? $authorizationResourceAlias.'.' : '').
                "resource_identifier != '$COLLECTION_RESOURCE_IDENTIFIER'";
        }

        return "(
            $resourceClassCriteria
            AND $resourceIdentifierCriteria
            AND $resourceTypeCriteria
            AND $excludeCollectionResourceIdentifierCriteria
        )";
    }

    private function getActionCriteria(string $alias,
        ?array $actions, array &$parameterValues, array &$parameterTypes): string
    {
        $actionCriteria = 'true';
        if (null !== $actions) {
            if ([] === $actions) {
                $actionCriteria = 'false';
            } else {
                $actionCriteria = "$alias IN (:actions)";
                $parameterValues['actions'] = $actions;
                $parameterTypes['actions'] = ArrayParameterType::STRING;
            }
        }

        return $actionCriteria;
    }

    private function getGrantHolderCriteria(?string $resource_action_grant_alias,
        ?string $userIdentifier, mixed $userGroupIdentifiers, mixed $dynamicUserGroupIdentifiers,
        array &$parameterValues, array &$parameterTypes): string
    {
        $userCriteria = null;
        if ($userIdentifier !== null) {
            if ($userIdentifier === self::FALSE) {
                $userCriteria = 'false';
            } else {
                $userCriteria = ($resource_action_grant_alias ? "$resource_action_grant_alias." : '').
                    'user_identifier = :userIdentifier';
                $parameterValues['userIdentifier'] = $userIdentifier;
            }
        }

        $userGroupCriteria = null;
        if ($userGroupIdentifiers !== null) {
            if ($userGroupIdentifiers === self::IS_NOT_NULL) {
                $userGroupCriteria = "$resource_action_grant_alias.user_group_identifier is not null";
            } else {
                assert(is_array($userGroupIdentifiers));
                if ([] === $userGroupIdentifiers) {
                    $userGroupCriteria = 'false';
                } else {
                    $userGroupCriteria = ($resource_action_grant_alias ? "$resource_action_grant_alias." : '').
                        'user_group_identifier IN (:groupIdentifiers)';
                    $parameterValues['groupIdentifiers'] = UuidUtils::toBinaryUuids($userGroupIdentifiers);
                    $parameterTypes['groupIdentifiers'] = ArrayParameterType::BINARY;
                }
            }
        }

        $dynamicUserGroupCriteria = null;
        if ($dynamicUserGroupIdentifiers !== null) {
            if ($dynamicUserGroupIdentifiers === self::IS_NOT_NULL) {
                $dynamicUserGroupCriteria = ($resource_action_grant_alias ? "$resource_action_grant_alias." : '').
                    'dynamic_user_group_identifier is not null';
            } else {
                assert(is_array($dynamicUserGroupIdentifiers));
                if ([] === $dynamicUserGroupIdentifiers) {
                    $dynamicUserGroupCriteria = 'false';
                } else {
                    $dynamicUserGroupCriteria = ($resource_action_grant_alias ? "$resource_action_grant_alias." : '').
                        'dynamic_user_group_identifier IN (:dynamicGroupIdentifiers)';
                    $parameterValues['dynamicGroupIdentifiers'] = $dynamicUserGroupIdentifiers;
                    $parameterTypes['dynamicGroupIdentifiers'] = ArrayParameterType::STRING;
                }
            }
        }

        // NOTE: the grant holder criteria is logically combined with an OR conjunction
        $grantHolderCriteria = null;
        foreach ([$userCriteria, $userGroupCriteria, $dynamicUserGroupCriteria] as $criteria) {
            if ($criteria !== null) {
                $grantHolderCriteria .= ($grantHolderCriteria === null ? '(' : ' OR ').$criteria;
            }
        }
        if ($grantHolderCriteria !== null) {
            $grantHolderCriteria .= ')';
        } else {
            $grantHolderCriteria = 'true';
        }

        return $grantHolderCriteria;
    }

    private function hydrateResourceActionGrant(array $row): ResourceActionGrant
    {
        // inherited means that the grant is not explicitly granted for the effective resource,
        // but for a group resource that the effective resource is a member of, i.e., it's not found
        // in the grant table. That's why we generate a new identifier for it.
        if ($row['resource_identifier'] === $row['original_resource_identifier']) {
            $identifier = UuidUtils::toStringUuid($row['identifier']);
            $inheritedFromIdentifier = null;
        } else {
            $identifier = null;
            $inheritedFromIdentifier = UuidUtils::toStringUuid($row['identifier']);
        }

        if ($roleIdentifier = $row['role_role_identifier']) {
            $action = null;
            $role = $this->entityManager->getRepository(Role::class)->find(UuidUtils::toStringUuid($roleIdentifier));
        } else {
            $action = $row['action_action'];
            $role = null;
        }

        return ResourceActionGrant::create(
            identifier: $identifier,
            inheritedFromIdentifier: $inheritedFromIdentifier,
            resourceClass: $row['resource_resource_class'],
            resourceIdentifier: $row['resource_resource_identifier'],
            resourceType: ResourceType::tryFrom((int) $row['resource_resource_type']) ?? ResourceType::RESOURCE,
            action: $action,
            role: $role,
            userIdentifier: $row['user_identifier'],
            userGroup: null !== ($groupIdentifier = $row['user_group_identifier']) ?
                $this->entityManager->getRepository(UserGroup::class)->find(UuidUtils::toStringUuid($groupIdentifier)) : null,
            dynamicUserGroupIdentifier: $row['dynamic_user_group_identifier'] ?? null,
            shareable: (bool) $row['shareable'],
            shareOf: null !== ($shareOfIdentifier = $row['share_of_identifier']) ?
                $this->entityManager->getRepository(ResourceActionGrant::class)->find(UuidUtils::toStringUuid($shareOfIdentifier)) : null,
            creatorId: $row['creator_id'],
            dateCreated: null !== ($dateCreated = $row['date_created']) ?
                new \DateTimeImmutable($dateCreated, new \DateTimeZone('UTC')) : null,
            isResourceOwnedByCurrentUser: null !== ($row['owned_resource_identifier'] ?? null)
        );
    }

    /**
     * Returns the available actions for a given resource class, caching the result.
     *
     * DESIGN NOTE: A resource class needs to have at least one action (other than own) for the resource class to be considered defined.
     * If there is an action defined for a resource class AND type (item or collection): the own action is added to the list of
     * available actions.
     *
     * @return array<int, array<string>> array index AvailableResourceClassAction::ITEM_ACTION_TYPE contains items actions,
     *                                   array index AvailableResourceClassAction::COLLECTION_ACTION_TYPE contains collection actions
     */
    private function getAvailableActionsCached(string $resourceClass): array
    {
        $criteria = [
            'resourceClass' => $resourceClass,
        ];

        $availableActions = $this->availableResourceClassActionsRequestCache[$resourceClass] ?? null;
        if (null === $availableActions) {
            $availableActions = [];
            $availableResourceClassActions = $this->entityManager->getRepository(AvailableResourceClassAction::class)->findBy($criteria);
            if ([] !== $availableResourceClassActions) {
                $itemActions = array_map(
                    static fn (AvailableResourceClassAction $action) => $action->getAction(),
                    array_filter($availableResourceClassActions,
                        static fn (AvailableResourceClassAction $action) => $action->getActionType() === AvailableResourceClassAction::ITEM_ACTION_TYPE)
                );
                if ([] !== $itemActions) {
                    $itemActions[] = AuthorizationService::OWN_ACTION;
                }
                $availableActions[AvailableResourceClassAction::ITEM_ACTION_TYPE] = array_values($itemActions);

                $collectionActions = array_map(
                    static fn (AvailableResourceClassAction $action) => $action->getAction(),
                    array_filter($availableResourceClassActions,
                        static fn (AvailableResourceClassAction $action) => $action->getActionType() === AvailableResourceClassAction::COLLECTION_ACTION_TYPE)
                );
                if ([] !== $collectionActions) {
                    $collectionActions[] = AuthorizationService::OWN_ACTION;
                }
                $availableActions[AvailableResourceClassAction::COLLECTION_ACTION_TYPE] = array_values($collectionActions);
            }
            $this->availableResourceClassActionsRequestCache[$resourceClass] = $availableActions;
        }

        return $availableActions;
    }

    /**
     * @param callable $processMatchingResolvedResourceIdentifiers (string, string, string[]) $processMatchingResolvedResourceIdentifiers
     */
    private function resolveDynamicResourceGroups(
        ResolvingDynamicResourceGroupRequestedEvent $resolvingDynamicResourceGroupRequestedEvent,
        ?string $resourceIdentifier,
        ?array $authorizationResourceIdentifiers,
        callable $processMatchingResolvedResourceIdentifiers
    ): void {
        if ($resolvingDynamicResourceGroupRequestedEvent->isResolvingDynamicResourceGroupRequested()) {
            $this->eventDispatcher->dispatch($resolvingDynamicResourceGroupRequestedEvent);

            foreach ($resolvingDynamicResourceGroupRequestedEvent
                         ->getResourceClassesToResourceGroupIdentifiersToMemberResourceIdentifiersMap() as $resourceClass => $resourceGroupIdentifiersToMemberResourceIdentifiersMap) {
                foreach ($resourceGroupIdentifiersToMemberResourceIdentifiersMap as $dynamicResourceGroupIdentifier => $resolvedResourceIdentifiers) {
                    if (null === $resolvedResourceIdentifiers) {
                        throw new \LogicException(__FUNCTION__.
                            ": Dynamic resource group (resource class '$resourceClass', resource identifier ".
                            "'$dynamicResourceGroupIdentifier') was not resolved by any event subscriber");
                    }

                    if (null === $resourceIdentifier && null === $authorizationResourceIdentifiers) {
                        $resolvedResourceIdentifiersPassingFilter = $resolvedResourceIdentifiers;
                    } elseif (is_string($resourceIdentifier) && in_array($resourceIdentifier, $resolvedResourceIdentifiers, true)) {
                        $resolvedResourceIdentifiersPassingFilter = [$resourceIdentifier];
                    } elseif (is_array($authorizationResourceIdentifiers)) {
                        $resolvedResourceIdentifiersPassingFilter = array_values(array_intersect($authorizationResourceIdentifiers, $resolvedResourceIdentifiers));
                    } else {
                        $resolvedResourceIdentifiersPassingFilter = [];
                    }

                    $processMatchingResolvedResourceIdentifiers(
                        $resourceClass,
                        $dynamicResourceGroupIdentifier,
                        $resolvedResourceIdentifiersPassingFilter
                    );
                }
            }
            $this->resolvingDynamicResourceGroupsRequestCache =
                $resolvingDynamicResourceGroupRequestedEvent
                    ->getResourceClassesToResourceGroupIdentifiersToMemberResourceIdentifiersMap();
        }
    }
}
