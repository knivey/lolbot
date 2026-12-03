<?php

declare(strict_types=1);

namespace lolbot\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds the user_links table (#135): the peer link between two users
 * rows that makes network-tier flags union and user settings cascade
 * across networks. user_a/user_b are stored canonically (min/max id) so
 * one row represents the symmetric pair, held unique by
 * user_links_pair_uniq.
 *
 * Uses the portable schema-comparator technique (mirroring
 * Version20260927120000.php) so the generated CREATE statements work on
 * both SQLite (tests/dev) and Postgres (prod). users already exists
 * (Version20260927120000), so both FKs resolve.
 */
final class Version20261203120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add user_links table';
    }

    public function up(Schema $schema): void
    {
        $sm = $this->connection->createSchemaManager();
        $comp = $sm->createComparator();
        $newSchema = clone $schema;

        $links = $newSchema->createTable("user_links");
        $links->addColumn("id", Types::INTEGER)->setNotnull(true)->setAutoincrement(true);
        $links->setPrimaryKey(["id"]);
        $links->addColumn("user_a", Types::INTEGER)->setNotnull(true);
        $links->addForeignKeyConstraint("users", ["user_a"], ["id"], ["onDelete" => "CASCADE"]);
        $links->addColumn("user_b", Types::INTEGER)->setNotnull(true);
        $links->addForeignKeyConstraint("users", ["user_b"], ["id"], ["onDelete" => "CASCADE"]);
        $links->addColumn("created_by", Types::STRING)->setNotnull(true);
        $links->addColumn("created", Types::DATETIME_IMMUTABLE)->setNotnull(false);
        // One row per pair: the app stores user_a = min(ids),
        // user_b = max(ids), so either call order maps onto this one row.
        $links->addUniqueIndex(["user_a", "user_b"], "user_links_pair_uniq");

        $diff = $comp->compareSchemas($schema, $newSchema);
        foreach ($this->platform->getAlterSchemaSQL($diff) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $sm = $this->connection->createSchemaManager();
        $comp = $sm->createComparator();
        $newSchema = clone $schema;

        $newSchema->dropTable("user_links");

        $diff = $comp->compareSchemas($schema, $newSchema);
        foreach ($this->platform->getAlterSchemaSQL($diff) as $sql) {
            $this->addSql($sql);
        }
    }
}
