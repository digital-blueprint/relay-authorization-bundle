<?php

declare(strict_types=1);

namespace Dbp\Relay\AuthorizationBundle\Entity;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\RequestBody;
use Dbp\Relay\AuthorizationBundle\Authorization\AuthorizationService;
use Dbp\Relay\AuthorizationBundle\Enums\ResourceType;
use Dbp\Relay\AuthorizationBundle\Rest\ResourceActionGrantProcessor;
use Dbp\Relay\AuthorizationBundle\Rest\ResourceActionGrantProvider;
use Dbp\Relay\CoreBundle\Serializer\DateTimeUtcNormalizer;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Uid\Uuid;

#[ApiResource(
    shortName: 'AuthorizationResourceActionGrant',
    operations: [
        new Get(
            uriTemplate: '/authorization/resource-action-grants/{identifier}',
            openapi: new Operation(
                tags: ['Authorization'],
            ),
            provider: ResourceActionGrantProvider::class,
        ),
        new GetCollection(
            uriTemplate: '/authorization/resource-action-grants',
            openapi: new Operation(
                tags: ['Authorization'],
                parameters: [
                    new Parameter(
                        name: 'resourceClass',
                        in: 'query',
                        description: 'The resource class to get grants for',
                        required: false,
                        schema: ['type' => 'string'],
                    ),
                    new Parameter(
                        name: 'resourceIdentifier',
                        in: 'query',
                        description: 'The resource identifier to get grants for',
                        required: false,
                        schema: ['type' => 'string'],
                    ),
                    new Parameter(
                        name: 'resourceType',
                        in: 'query',
                        description: 'The resource type to get grants for: 0 = RESOURCE, 1 = RESOURCE_GROUP, 2 = DYNAMIC_RESOURCE_GROUP (default: 0)',
                        required: false,
                        schema: [
                            'type' => 'integer',
                            'enum' => [
                                ResourceType::RESOURCE->value,
                                ResourceType::RESOURCE_GROUP->value,
                                ResourceType::DYNAMIC_RESOURCE_GROUP->value,
                            ],
                        ],
                    ),
                ],
            ),
            provider: ResourceActionGrantProvider::class,
        ),
        new Post(
            uriTemplate: '/authorization/resource-action-grants',
            openapi: new Operation(
                tags: ['Authorization'],
                requestBody: new RequestBody(
                    content: new \ArrayObject([
                        'application/ld+json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'resourceClass' => [
                                        'type' => 'string',
                                        'description' => 'The resource class to grant the action on (to be used in combination with resourceIdentifier, in case authorizationResource is not set)',
                                        'example' => 'VendorBundleNameResourceName',
                                    ],
                                    'resourceIdentifier' => [
                                        'type' => 'string',
                                        'description' => 'The resource identifier to grant the action on (to be used in combination with resourceClass, in case authorizationResource is not set)',
                                        'example' => '01963da9-548b-7ca1-88e1-032ef6c1d992',
                                    ],
                                    'resourceType' => [
                                        'type' => 'integer',
                                        'enum' => [
                                            ResourceType::RESOURCE->value,
                                            ResourceType::RESOURCE_GROUP->value,
                                            ResourceType::DYNAMIC_RESOURCE_GROUP->value,
                                        ],
                                        'description' => 'The resource type to grant the action on: 0 = RESOURCE, 1 = RESOURCE_GROUP, 2 = DYNAMIC_RESOURCE_GROUP (default: 0)',
                                        'example' => 0,
                                    ],
                                    'action' => [
                                        'type' => 'string',
                                        'description' => 'The action to grant',
                                        'example' => 'read',
                                    ],
                                    'role' => [
                                        'type' => 'string',
                                        'description' => 'The role to grant the action to',
                                        'example' => '/authorization/roles/0193cf2d-89a8-7a9c-b317-2e5201afdd8d',
                                    ],
                                    'userIdentifier' => [
                                        'type' => 'string',
                                        'description' => 'The identifier of the user (person) type grant holder',
                                        'example' => '811EC3ACC0ADCA70',
                                    ],
                                    'userGroup' => [
                                        'type' => 'string',
                                        'description' => 'The identifier of the AuthorizationUserGroup type grant holder',
                                        'example' => '/authorization/groups/0193cf2d-89a8-7a9c-b317-2e5201afdd8d',
                                    ],
                                    'dynamicUserGroupIdentifier' => [
                                        'type' => 'string',
                                        'description' => 'The identifier of the AuthorizationDynamicGroup type grant holder',
                                        'example' => 'everybody',
                                    ],
                                ],
                                'required' => [
                                    'resourceClass',
                                    'resourceIdentifier',
                                ],
                            ],
                            'example' => [
                                'resourceClass' => 'VendorBundleNameResourceName',
                                'resourceIdentifier' => '01963da9-548b-7ca1-88e1-032ef6c1d992',
                                'action' => 'read',
                                'userIdentifier' => '811EC3ACC0ADCA70',
                            ],
                        ],
                    ]),
                ),
            ),
            processor: ResourceActionGrantProcessor::class
        ),
        new Delete(
            uriTemplate: '/authorization/resource-action-grants/{identifier}',
            openapi: new Operation(
                tags: ['Authorization']
            ),
            provider: ResourceActionGrantProvider::class,
            processor: ResourceActionGrantProcessor::class
        ),
    ],
    normalizationContext: [
        'groups' => ['AuthorizationResourceActionGrant:output'],
    ],
    denormalizationContext: [
        'groups' => ['AuthorizationResourceActionGrant:input'],
    ],
)]
#[ORM\Table(name: self::TABLE_NAME)]
#[ORM\Entity]
class ResourceActionGrant
{
    public const TABLE_NAME = 'authorization_resource_action_grants';

    public const IDENTIFIER_COLUMN = 'identifier';
    public const AUTHORIZATION_RESOURCE_IDENTIFIER_COLUMN = 'authorization_resource_identifier';
    public const AVAILABLE_RESOURCE_CLASS_ACTION_IDENTIFIER_COLUMN = 'available_resource_class_action_identifier';
    public const ROLE_IDENTIFIER_COLUMN = 'role_identifier';
    public const USER_IDENTIFIER_COLUMN = 'user_identifier';
    public const USER_GROUP_IDENTIFIER_COLUMN = 'user_group_identifier';
    public const DYNAMIC_USER_GROUP_IDENTIFIER_COLUMN = 'dynamic_user_group_identifier';
    public const DATE_CREATED_COLUMN = 'date_created';
    public const CREATOR_ID_COLUMN = 'creator_id';
    public const SHARE_OF_IDENTIFIER_COLUMN = 'share_of_identifier';

    #[ORM\Id]
    #[ORM\Column(name: self::IDENTIFIER_COLUMN, type: 'relay_authorization_uuid_binary', unique: true)]
    #[Groups(['AuthorizationResourceActionGrant:output'])]
    private ?string $identifier = null;

    #[ORM\JoinColumn(name: self::AUTHORIZATION_RESOURCE_IDENTIFIER_COLUMN, referencedColumnName: 'identifier', onDelete: 'CASCADE')]
    #[ORM\ManyToOne(targetEntity: AuthorizationResource::class, inversedBy: 'resourceActionGrants')]
    private ?AuthorizationResource $authorizationResource = null;

    #[ORM\JoinColumn(name: self::AVAILABLE_RESOURCE_CLASS_ACTION_IDENTIFIER_COLUMN, referencedColumnName: AvailableResourceClassAction::IDENTIFIER_COLUMN, onDelete: 'CASCADE')]
    #[ORM\ManyToOne(targetEntity: AvailableResourceClassAction::class, inversedBy: 'resourceActionGrants')]
    private ?AvailableResourceClassAction $availableResourceClassAction = null;

    #[ApiProperty(
        description: 'AuthorizationRole to grant',
        openapiContext: [
            'example' => '/authorization/roles/'.AuthorizationService::OWNER_ROLE_IDENTIFIER,
        ]
    )]
    #[ORM\JoinColumn(name: self::ROLE_IDENTIFIER_COLUMN, referencedColumnName: Role::IDENTIFIER_COLUMN_NAME, onDelete: 'CASCADE')]
    #[ORM\ManyToOne(targetEntity: Role::class, inversedBy: 'resourceActionGrants')]
    #[Groups(['AuthorizationResourceActionGrant:input', 'AuthorizationResourceActionGrant:output'])]
    private ?Role $role = null;

    /**
     * User type grant holder.
     */
    #[ApiProperty(
        description: 'The user type type grant holder',
        openapiContext: [
            'example' => '0193cf3e-21d5-72cf-9734-14ce2768f49e',
        ]
    )]
    #[ORM\Column(name: self::USER_IDENTIFIER_COLUMN, type: 'string', length: 40, nullable: true)]
    #[Groups(['AuthorizationResourceActionGrant:input', 'AuthorizationResourceActionGrant:output'])]
    private ?string $userIdentifier = null;

    /**
     * Group type grant holder.
     */
    #[ApiProperty(
        description: 'The AuthorizationUserGroup type grant holder',
        openapiContext: [
            'example' => '/authorization/groups/0193cf2d-89a8-7a9c-b317-2e5201afdd8d',
        ]
    )]
    #[ORM\JoinColumn(name: self::USER_GROUP_IDENTIFIER_COLUMN, referencedColumnName: 'identifier', nullable: true, onDelete: 'CASCADE')]
    #[ORM\ManyToOne(targetEntity: UserGroup::class)]
    #[Groups(['AuthorizationResourceActionGrant:input', 'AuthorizationResourceActionGrant:output'])]
    private ?UserGroup $userGroup = null;

    /**
     * Pre-defined group type grant holder.
     */
    #[ApiProperty(
        description: 'AuthorizationDynamicGroup type grant holder',
        openapiContext: [
            'example' => 'students',
        ]
    )]
    #[ORM\Column(name: self::DYNAMIC_USER_GROUP_IDENTIFIER_COLUMN, type: 'string', length: 40, nullable: true)]
    #[Groups(['AuthorizationResourceActionGrant:input', 'AuthorizationResourceActionGrant:output'])]
    private ?string $dynamicUserGroupIdentifier = null;

    #[ORM\Column(name: 'shareable', type: 'boolean', nullable: false, options: ['default' => false])]
    #[Groups(['AuthorizationResourceActionGrant:input', 'AuthorizationResourceActionGrant:output'])]
    private bool $shareable = false;

    /**
     * If set, $this was/is requested to be created as a share of $shareOf.
     */
    #[ORM\JoinColumn(name: self::SHARE_OF_IDENTIFIER_COLUMN, referencedColumnName: 'identifier', nullable: true, onDelete: 'CASCADE')]
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[Groups(['AuthorizationResourceActionGrant:input', 'AuthorizationResourceActionGrant:output'])]
    private ?ResourceActionGrant $shareOf = null;

    #[ORM\Column(name: self::CREATOR_ID_COLUMN, type: 'string', length: 40, nullable: true)]
    #[Groups(['AuthorizationResourceActionGrant:output'])]
    private ?string $creatorId = null;

    #[ORM\Column(name: self::DATE_CREATED_COLUMN, type: 'relay_authorization_datetime_immutable_utc', nullable: true)]
    #[Groups(['AuthorizationResourceActionGrant:output'])]
    #[Context(
        normalizationContext: [
            DateTimeUtcNormalizer::CONTEXT_KEY => true,
        ]
    )]
    private ?\DateTimeInterface $dateCreated = null;

    #[Groups(['AuthorizationResourceActionGrant:input', 'AuthorizationResourceActionGrant:output'])]
    private ?string $resourceClass = null;

    #[Groups(['AuthorizationResourceActionGrant:input', 'AuthorizationResourceActionGrant:output'])]
    private ?string $resourceIdentifier = null;

    #[Groups(['AuthorizationResourceActionGrant:input', 'AuthorizationResourceActionGrant:output'])]
    private ResourceType $resourceType = ResourceType::RESOURCE;

    #[Groups(['AuthorizationResourceActionGrant:input', 'AuthorizationResourceActionGrant:output'])]
    private ?string $action = null;

    #[Groups(['AuthorizationResourceActionGrant:output'])]
    private ?array $grantedActions = null;

    #[Groups(['AuthorizationResourceActionGrant:output'])]
    private ?string $inheritedFromIdentifier = null;

    private ?string $authorizationResourceIdentifier = null;
    private ?bool $isResourceOwnedByCurrentUser = null;

    public static function create(
        ?string $identifier,
        ?string $inheritedFromIdentifier,
        string $resourceClass,
        string $resourceIdentifier,
        ResourceType $resourceType,
        ?string $action = null,
        ?Role $role = null,
        ?string $userIdentifier = null,
        ?UserGroup $userGroup = null,
        ?string $dynamicUserGroupIdentifier = null,
        bool $shareable = false,
        ?ResourceActionGrant $shareOf = null,
        ?string $creatorId = null,
        ?\DateTimeInterface $dateCreated = null,
        ?bool $isResourceOwnedByCurrentUser = null
    ): self {
        $resourceActionGrant = new self();

        if ($inheritedFromIdentifier !== null) {
            $resourceActionGrant->setIdentifier(self::computeInheritedGrantIdentifier($inheritedFromIdentifier, $resourceIdentifier));
            $resourceActionGrant->setInheritedFromIdentifier($inheritedFromIdentifier);
        } elseif ($identifier !== null) {
            $resourceActionGrant->setIdentifier($identifier);
        } else {
            $resourceActionGrant->setIdentifier(Uuid::v4()->toRfc4122());
        }

        $resourceActionGrant->setResourceClass($resourceClass);
        $resourceActionGrant->setResourceIdentifier($resourceIdentifier);
        $resourceActionGrant->setResourceType($resourceType);
        $resourceActionGrant->setAction($action);
        $resourceActionGrant->setRole($role);
        $resourceActionGrant->setUserIdentifier($userIdentifier);
        $resourceActionGrant->setUserGroup($userGroup);
        $resourceActionGrant->setDynamicUserGroupIdentifier($dynamicUserGroupIdentifier);
        $resourceActionGrant->setShareable($shareable);
        $resourceActionGrant->setShareOf($shareOf);
        $resourceActionGrant->setCreatorId($creatorId);
        $resourceActionGrant->setDateCreated($dateCreated);
        $resourceActionGrant->setIsResourceOwnedByCurrentUser($isResourceOwnedByCurrentUser);

        return $resourceActionGrant;
    }

    private static function computeInheritedGrantIdentifier(string $inheritedFromIdentifier, string $resourceIdentifier): string
    {
        return Uuid::v5(
            Uuid::fromString($inheritedFromIdentifier),
            $resourceIdentifier
        )->toRfc4122();
    }

    public function getIdentifier(): ?string
    {
        return $this->identifier;
    }

    public function setIdentifier(?string $identifier): void
    {
        $this->identifier = $identifier;
    }

    /**
     * NOTE: The authorization resource is not set (hydrated) by default, so its presence is not guaranteed.
     * Try to use getResourceClass() and getResourceIdentifier(), or getAuthorizationResourceIdentifier()
     * to identify the resource instead.
     */
    public function getAuthorizationResource(): ?AuthorizationResource
    {
        return $this->authorizationResource;
    }

    public function setAuthorizationResource(?AuthorizationResource $authorizationResource): void
    {
        $this->authorizationResource = $authorizationResource;
    }

    public function setAvailableResourceClassAction(?AvailableResourceClassAction $availableResourceClassAction): void
    {
        $this->availableResourceClassAction = $availableResourceClassAction;
    }

    public function getAvailableResourceClassAction(): ?AvailableResourceClassAction
    {
        return $this->availableResourceClassAction;
    }

    public function setRole(?Role $role): void
    {
        $this->role = $role;
    }

    public function getRole(): ?Role
    {
        return $this->role;
    }

    /**
     * Can be used for cases where authorizationResource is not hydrated automatically, i.e. in custom sql queries.
     */
    public function setAuthorizationResourceIdentifier(?string $authorizationResourceIdentifier): void
    {
        assert($this->authorizationResource === null);
        $this->authorizationResourceIdentifier = $authorizationResourceIdentifier;
    }

    public function getAuthorizationResourceIdentifier(): ?string
    {
        if ($this->authorizationResource !== null) {
            return $this->authorizationResource->getIdentifier();
        }

        return $this->authorizationResourceIdentifier;
    }

    public function getAction(): ?string
    {
        return $this->availableResourceClassAction?->getAction() ?? $this->action;
    }

    public function setAction(?string $action): void
    {
        $this->action = $action;
    }

    public function getUserIdentifier(): ?string
    {
        return $this->userIdentifier;
    }

    public function setUserIdentifier(?string $userIdentifier): void
    {
        $this->userIdentifier = $userIdentifier;
    }

    public function getUserGroup(): ?UserGroup
    {
        return $this->userGroup;
    }

    public function setUserGroup(?UserGroup $userGroup): void
    {
        $this->userGroup = $userGroup;
    }

    public function getDynamicUserGroupIdentifier(): ?string
    {
        return $this->dynamicUserGroupIdentifier;
    }

    public function setDynamicUserGroupIdentifier(?string $dynamicUserGroupIdentifier): void
    {
        $this->dynamicUserGroupIdentifier = $dynamicUserGroupIdentifier;
    }

    public function getResourceClass(): ?string
    {
        return $this->authorizationResource?->getResourceClass() ?? $this->resourceClass;
    }

    public function setResourceClass(?string $resourceClass): void
    {
        $this->resourceClass = $resourceClass;
    }

    public function getResourceIdentifier(): ?string
    {
        return $this->authorizationResource?->getResourceIdentifier() ?? $this->resourceIdentifier;
    }

    public function setResourceIdentifier(?string $resourceIdentifier): void
    {
        $this->resourceIdentifier = $resourceIdentifier;
    }

    public function getResourceType(): ResourceType
    {
        return $this->authorizationResource?->getResourceType() ?? $this->resourceType;
    }

    public function setResourceType(ResourceType $resourceType): void
    {
        $this->resourceType = $resourceType;
    }

    public function getShareable(): bool
    {
        return $this->shareable;
    }

    public function setShareable(bool $shareable): void
    {
        $this->shareable = $shareable;
    }

    public function getShareOf(): ?self
    {
        return $this->shareOf;
    }

    public function setShareOf(?self $shareOf): void
    {
        $this->shareOf = $shareOf;
    }

    public function setGrantedActions(array $grantedActions): void
    {
        $this->grantedActions = $grantedActions;
    }

    public function getGrantedActions(): ?array
    {
        return $this->grantedActions;
    }

    public function getCreatorId(): ?string
    {
        return $this->creatorId;
    }

    public function setCreatorId(?string $creatorId): void
    {
        $this->creatorId = $creatorId;
    }

    public function getDateCreated(): ?\DateTimeInterface
    {
        return $this->dateCreated;
    }

    public function setDateCreated(?\DateTimeInterface $dateCreated): void
    {
        $this->dateCreated = $dateCreated ?
            \DateTimeImmutable::createFromInterface($dateCreated) : null;
    }

    public function getInheritedFromIdentifier(): ?string
    {
        return $this->inheritedFromIdentifier;
    }

    public function setInheritedFromIdentifier(?string $inheritedFromIdentifier): void
    {
        $this->inheritedFromIdentifier = $inheritedFromIdentifier;
    }

    #[Ignore]
    public function isResourceOwnedByCurrentUser(): ?bool
    {
        return $this->isResourceOwnedByCurrentUser;
    }

    public function setIsResourceOwnedByCurrentUser(?bool $isResourceOwnedByCurrentUser): void
    {
        $this->isResourceOwnedByCurrentUser = $isResourceOwnedByCurrentUser;
    }

    public function __toString(): string
    {
        return json_encode([
            'identifier' => $this->getIdentifier(),
            'inheritedFromIdentifier' => $this->getInheritedFromIdentifier(),
            'resourceClass' => $this->getResourceClass(),
            'resourceIdentifier' => $this->getResourceIdentifier(),
            'resourceType' => $this->getResourceType()?->value,
            'action' => $this->getAction(),
            'roleIdentifier' => $this->getRole()?->getIdentifier(),
            'userIdentifier' => $this->getUserIdentifier(),
            'userGroupIdentifier' => $this->getUserGroup()?->getIdentifier(),
            'dynamicUserGroup' => $this->getDynamicUserGroupIdentifier(),
            'grantedActions' => $this->getGrantedActions(),
            'shareable' => $this->getShareable(),
            'shareOfIdentifier' => $this->getShareOf()?->getIdentifier(),
            'creatorId' => $this->getCreatorId(),
        ], JSON_PRETTY_PRINT);
    }
}
