<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250927_060450_add_farmId_ticket_status_to_hc_wc_orderlist migration.
 */
class m250927_060450_add_farmId_ticket_status_to_hc_wc_orderlist extends Migration
{
     private string $table = '{{%hc_wc_orderlists}}';
    private string $idxFarmId = 'hc_wc_orderlists_farm_id_idx';
    private string $idxTicketStatus = 'hc_wc_orderlists_ticket_status_idx';

    public function safeUp(): bool
    {
        // farm_id (int), index
        if (!$this->db->columnExists($this->table, 'farm_id')) {
            $this->addColumn($this->table, 'farm_id', $this->integer()->after('vendor_id'));
            $this->createIndex($this->idxFarmId, $this->table, 'farm_id', false);
        }

        // ticket_status (varchar(32) NULL), index
        if (!$this->db->columnExists($this->table, 'ticket_status')) {
            $this->addColumn(
                $this->table,
                'ticket_status',
                $this->string(32)->null()->defaultValue(null)->after('order_status')
            );
            $this->createIndex($this->idxTicketStatus, $this->table, 'ticket_status', false);
        } else {
            // If exists, ensure it’s nullable with no default
            $this->alterColumn(
                $this->table,
                'ticket_status',
                $this->string(32)->null()->defaultValue(null)
            );
        }

        return true;
    }

    public function safeDown(): bool
    {
        if ($this->db->columnExists($this->table, 'ticket_status')) {
            $this->dropIndex($this->idxTicketStatus, $this->table);
            $this->dropColumn($this->table, 'ticket_status');
        }

        if ($this->db->columnExists($this->table, 'farm_id')) {
            $this->dropIndex($this->idxFarmId, $this->table);
            $this->dropColumn($this->table, 'farm_id');
        }

        return true;
    }
}
