<?php

namespace craft\migrations;

use Craft;
use craft\db\Migration;
use craft\db\pgsql\Schema;
use craft\db\Table;

/**
 * m261209_120000_searchindex_keywords_trigram_index migration.
 */
class m261209_120000_searchindex_keywords_trigram_index extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        // Only PostgreSQL needs this; MySQL and MariaDB are left alone
        if (!$this->db->getIsPgsql()) {
            return true;
        }

        /** @var Schema $schema */
        $schema = $this->db->getSchema();
        $trigramSchema = $schema->ensureTrigramExtension();

        if ($trigramSchema === null) {
            Craft::warning('Skipped the trigram index on searchindex.keywords because the pg_trgm extension isn’t available.', __METHOD__);
            return true;
        }

        if ($this->hasTrigramIndex($schema)) {
            return true;
        }

        $sql = 'CREATE INDEX ' . $this->db->quoteTableName($this->db->getIndexName()) . ' ON ' . Table::SEARCHINDEX . ' USING GIN([[keywords]] ' . $this->db->quoteColumnName("$trigramSchema.gin_trgm_ops") . ')';
        $this->db->createCommand($sql)->execute();

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        echo "m261209_120000_searchindex_keywords_trigram_index cannot be reverted.\n";
        return false;
    }

    /**
     * Returns whether searchindex.keywords is a key column of a valid, full-table trigram GIN index.
     *
     * @param Schema $schema
     * @return bool
     */
    private function hasTrigramIndex(Schema $schema): bool
    {
        return (bool)$this->db->createCommand(
            'SELECT 1 FROM pg_catalog.pg_index i ' .
            'INNER JOIN pg_catalog.pg_class t ON t.oid = i.indrelid ' .
            'INNER JOIN pg_catalog.pg_namespace n ON n.oid = t.relnamespace ' .
            'INNER JOIN pg_catalog.pg_class ix ON ix.oid = i.indexrelid ' .
            'INNER JOIN pg_catalog.pg_am am ON am.oid = ix.relam ' .
            // Check every key column, since a multicolumn GIN index can serve searches on any of its columns
            'INNER JOIN generate_series(0, i.indnkeyatts - 1) k(pos) ON TRUE ' .
            'INNER JOIN pg_catalog.pg_opclass oc ON oc.oid = i.indclass[k.pos] ' .
            'INNER JOIN pg_catalog.pg_attribute a ON a.attrelid = t.oid AND a.attnum = i.indkey[k.pos] ' .
            'WHERE n.nspname = :schema AND t.relname = :table AND a.attname = :column ' .
            "AND am.amname = 'gin' AND oc.opcname = 'gin_trgm_ops' " .
            'AND i.indisvalid AND i.indisready AND i.indpred IS NULL',
            [
                ':schema' => $schema->defaultSchema,
                ':table' => $schema->getRawTableName(Table::SEARCHINDEX),
                ':column' => 'keywords',
            ],
        )->queryScalar();
    }
}
