<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250726_092123_add_verification_fields_to_users migration.
 */
class m250726_092123_add_verification_fields_to_users extends Migration
{
    /**
     * @inheritdoc
     */
       public function safeUp(): bool
    {
        $this->addColumn('{{%users}}', 'verificationCodeApp', $this->string(255)->null()->after('hasDashboard'));
        $this->addColumn('{{%users}}', 'verificationCodeIssuedDateApp', $this->dateTime()->null()->after('verificationCode'));

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropColumn('{{%users}}', 'verificationCodeIssuedDate');
        $this->dropColumn('{{%users}}', 'verificationCode');

        return true;
    }
}
