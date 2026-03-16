<?php

namespace craft\contentmigrations;

use craft\db\Migration;

/**
 * Adds the missing sub-field columns to matrixcontent_shopcarouselsections.
 *
 * These columns were not created automatically because the sub-fields were
 * saved after the Matrix field (and its content table) was already created.
 */
class m260304_000003_add_matrixcontent_columns extends Migration
{
    private string $table = 'matrixcontent_shopcarouselsections';

    public function safeUp(): bool
    {
        // Column names come directly from the SQL error — format is:
        // field_{blockTypeHandle}_{fieldHandle}_{first8ofFieldUid}
        $columns = [
            'field_carouselSection_carouselTitle_qjxvtueh'       => $this->text()->null(),
            'field_carouselSection_carouselEmoji_zkvmrkff'        => $this->string(32)->null(),
            'field_carouselSection_carouselTagline_xpwfvljs'      => $this->text()->null(),
            'field_carouselSection_carouselFilterType_aohxefuc'   => $this->string(255)->null(),
            'field_carouselSection_carouselFilterValue_rteokbri'  => $this->text()->null(),
            'field_carouselSection_carouselItemLimit_hnbxgott'    => $this->double()->null(),
            'field_carouselSection_carouselAccentText_avhiovtr'   => $this->string(100)->null(),
            'field_carouselSection_carouselEnabled_jrjncfdw'      => $this->tinyInteger(1)->defaultValue(1)->null(),
        ];

        foreach ($columns as $column => $type) {
            if (!$this->db->columnExists($this->table, $column)) {
                $this->addColumn($this->table, $column, $type);
                echo "  Added column: {$column}\n";
            } else {
                echo "  Skipped (exists): {$column}\n";
            }
        }

        return true;
    }

    public function safeDown(): bool
    {
        foreach (array_keys($this->getColumns()) as $column) {
            if ($this->db->columnExists($this->table, $column)) {
                $this->dropColumn($this->table, $column);
            }
        }
        return true;
    }
}
