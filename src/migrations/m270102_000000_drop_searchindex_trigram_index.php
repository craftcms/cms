<?php

namespace craft\migrations;

use craft\db\Migration;
use craft\db\Table;

/**
 * m270102_000000_drop_searchindex_trigram_index migration.
 *
 * Drops the trigram index that Craft 5.13 development builds added to `searchindex.keywords` on PostgreSQL
 * before #21609 was reverted. The index made backups depend on the `pg_trgm` extension, which schema-only
 * backups leave out, so they failed to restore into databases without it.
 *
 * Craft gave the index a random name, so it’s found by its definition: a full-table, single-column trigram
 * GIN index on `keywords`, named like the indexes Craft creates. Trigram indexes that sites named themselves
 * stay, and so does the extension, which other objects may use.
 */
class m270102_000000_drop_searchindex_trigram_index extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->getIsPgsql()) {
            return true;
        }

        $indexNames = $this->db->createCommand(
            'SELECT ix.relname FROM pg_catalog.pg_index i ' .
            'INNER JOIN pg_catalog.pg_class ix ON ix.oid = i.indexrelid ' .
            'INNER JOIN pg_catalog.pg_am am ON am.oid = ix.relam ' .
            'INNER JOIN pg_catalog.pg_opclass oc ON oc.oid = i.indclass[0] ' .
            'INNER JOIN pg_catalog.pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = i.indkey[0] ' .
            'WHERE i.indrelid = to_regclass(:table) AND i.indnatts = 1 AND i.indpred IS NULL AND i.indexprs IS NULL ' .
            "AND a.attname = 'keywords' AND am.amname = 'gin' AND oc.opcname = 'gin_trgm_ops' " .
            'AND ix.relname ~ :name',
            [
                ':table' => $this->db->quoteTableName($this->db->getSchema()->getRawTableName(Table::SEARCHINDEX)),
                ':name' => '^' . preg_quote($this->db->tablePrefix) . 'idx_[a-z]{36}$',
            ],
        )->queryColumn();

        foreach ($indexNames as $indexName) {
            $this->execute('DROP INDEX ' . $this->db->quoteTableName($indexName));
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m270102_000000_drop_searchindex_trigram_index cannot be reverted.\n";
        return false;
    }
}
