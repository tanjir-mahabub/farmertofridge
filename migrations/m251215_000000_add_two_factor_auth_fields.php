<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m251215_000000_add_two_factor_auth_fields migration.
 */
class m251215_000000_add_two_factor_auth_fields extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        // Add 2FA fields to users table
        if (!$this->db->columnExists('{{%users}}', 'twoFactorEnabled')) {
            $this->addColumn(
                '{{%users}}',
                'twoFactorEnabled',
                $this->boolean()->notNull()->defaultValue(false)->after('password')
            );
        }

        if (!$this->db->columnExists('{{%users}}', 'twoFactorSecret')) {
            $this->addColumn(
                '{{%users}}',
                'twoFactorSecret',
                $this->text()->null()->after('twoFactorEnabled')
            );
        }

        if (!$this->db->columnExists('{{%users}}', 'twoFactorVerified')) {
            $this->addColumn(
                '{{%users}}',
                'twoFactorVerified',
                $this->boolean()->notNull()->defaultValue(false)->after('twoFactorSecret')
            );
        }

        // Create table for tracking OTP attempts (rate limiting)
        if (!$this->db->tableExists('{{%twofactor_attempts}}')) {
            $this->createTable('{{%twofactor_attempts}}', [
                'id' => $this->primaryKey(),
                'userId' => $this->integer()->notNull(),
                'attemptedAt' => $this->dateTime()->notNull(),
                'ipAddress' => $this->string(45)->null(),
                'success' => $this->boolean()->notNull()->defaultValue(false),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);

            // Add foreign key
            $this->addForeignKey(
                null,
                '{{%twofactor_attempts}}',
                'userId',
                '{{%users}}',
                'id',
                'CASCADE',
                'CASCADE'
            );

            // Add index for cleanup queries
            $this->createIndex(null, '{{%twofactor_attempts}}', 'attemptedAt');
            $this->createIndex(null, '{{%twofactor_attempts}}', ['userId', 'attemptedAt']);
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        echo "m251215_000000_add_two_factor_auth_fields cannot be reverted.\n";
        
        // Drop the attempts table
        if ($this->db->tableExists('{{%twofactor_attempts}}')) {
            $this->dropTable('{{%twofactor_attempts}}');
        }

        // Remove columns from users table
        if ($this->db->columnExists('{{%users}}', 'twoFactorVerified')) {
            $this->dropColumn('{{%users}}', 'twoFactorVerified');
        }

        if ($this->db->columnExists('{{%users}}', 'twoFactorSecret')) {
            $this->dropColumn('{{%users}}', 'twoFactorSecret');
        }

        if ($this->db->columnExists('{{%users}}', 'twoFactorEnabled')) {
            $this->dropColumn('{{%users}}', 'twoFactorEnabled');
        }

        return true;
    }
}

