<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m260301_000000_addon_group_multi_portion migration.
 *
 * Replaces the single `portion` column (int, nullable) in `group_addons`
 * with four boolean columns: portion_8, portion_4, portion_2, portion_1.
 * This allows one addon group to apply to multiple portion sizes.
 */
class m260301_000000_addon_group_multi_portion extends Migration
{
    public function safeUp(): bool
    {
        $table = '{{%group_addons}}';

        // 1) Add the four boolean columns
        $this->addColumn($table, 'portion_8', $this->boolean()->notNull()->defaultValue(false)->after('portion'));
        $this->addColumn($table, 'portion_4', $this->boolean()->notNull()->defaultValue(false)->after('portion_8'));
        $this->addColumn($table, 'portion_2', $this->boolean()->notNull()->defaultValue(false)->after('portion_4'));
        $this->addColumn($table, 'portion_1', $this->boolean()->notNull()->defaultValue(false)->after('portion_2'));

        // 2) Migrate existing data: map old `portion` value to new boolean column
        $rows = (new \craft\db\Query())
            ->select(['id', 'portion'])
            ->from($table)
            ->where(['not', ['portion' => null]])
            ->all();

        foreach ($rows as $row) {
            $col = 'portion_' . (int)$row['portion'];
            if (in_array($col, ['portion_8', 'portion_4', 'portion_2', 'portion_1'], true)) {
                $this->update($table, [$col => true], ['id' => $row['id']]);
            }
        }

        // 3) Drop the old `portion` column
        $this->dropColumn($table, 'portion');

        return true;
    }

    public function safeDown(): bool
    {
        $table = '{{%group_addons}}';

        // Re-add the old portion column
        $this->addColumn($table, 'portion', $this->integer()->null()->after('group_name'));

        // Migrate data back: pick the first enabled portion
        $rows = (new \craft\db\Query())
            ->select(['id', 'portion_8', 'portion_4', 'portion_2', 'portion_1'])
            ->from($table)
            ->all();

        foreach ($rows as $row) {
            $portion = null;
            if ($row['portion_8']) $portion = 8;
            elseif ($row['portion_4']) $portion = 4;
            elseif ($row['portion_2']) $portion = 2;
            elseif ($row['portion_1']) $portion = 1;

            if ($portion !== null) {
                $this->update($table, ['portion' => $portion], ['id' => $row['id']]);
            }
        }

        // Drop the boolean columns
        $this->dropColumn($table, 'portion_8');
        $this->dropColumn($table, 'portion_4');
        $this->dropColumn($table, 'portion_2');
        $this->dropColumn($table, 'portion_1');

        return true;
    }
}
