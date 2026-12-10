<?php

declare(strict_types=1);

namespace Dbp\Relay\AuthorizationBundle\Migrations;

use Dbp\Relay\AuthorizationBundle\Entity\AuthorizationResource;
use Doctrine\DBAL\Schema\Schema;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261209095700 extends EntityManagerMigration
{
    public function getDescription(): string
    {
        return 'update owner actions and role names';
    }

    public function up(Schema $schema): void
    {
        $authorizationResourceTableName = AuthorizationResource::TABLE_NAME;
        $resourceTypeColumnName = AuthorizationResource::RESOURCE_TYPE_COLUMN;

        $this->addSql("ALTER TABLE $authorizationResourceTableName MODIFY $resourceTypeColumnName SMALLINT NOT NULL DEFAULT 0");
    }
}
