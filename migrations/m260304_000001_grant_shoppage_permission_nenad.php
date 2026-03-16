<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;
use yii\db\Query;

/**
 * m260304_000001_grant_shoppage_permission_nenad migration.
 *
 * Grants nenad.halfacow@gmail.com permission to edit the Shop Page global set.
 */
class m260304_000001_grant_shoppage_permission_nenad extends Migration
{
    private string $userEmail = 'nenad.halfacow@gmail.com';

    public function safeUp(): bool
    {
        $db = Craft::$app->getDb();

        // 1. Find the user ID
        $userId = (new Query())
            ->select(['u.id'])
            ->from('{{%users}} u')
            ->innerJoin('{{%elements}} e', 'e.id = u.id')
            ->where(['u.email' => $this->userEmail])
            ->andWhere(['e.dateDeleted' => null])
            ->scalar();

        if (!$userId) {
            Craft::warning("User {$this->userEmail} not found — skipping permission grant.", __METHOD__);
            return true;
        }

        // 2. Find the Shop Page global set UID
        $globalSetUid = (new Query())
            ->select(['uid'])
            ->from('{{%globalsets}}')
            ->where(['handle' => 'shopPage'])
            ->scalar();

        if (!$globalSetUid) {
            Craft::warning("shopPage global set not found — run the carousel migration first.", __METHOD__);
            return true;
        }

        $permissionName = 'editGlobalSet:' . $globalSetUid;

        // 3. Get or create the permission row
        $permissionId = (new Query())
            ->select(['id'])
            ->from('{{%userpermissions}}')
            ->where(['name' => $permissionName])
            ->scalar();

        if (!$permissionId) {
            $db->createCommand()->insert('{{%userpermissions}}', [
                'name'        => $permissionName,
                'dateCreated' => date('Y-m-d H:i:s'),
                'dateUpdated' => date('Y-m-d H:i:s'),
                'uid'         => \craft\helpers\StringHelper::UUID(),
            ])->execute();

            $permissionId = $db->getLastInsertID();
        }

        // 4. Link permission to user (if not already linked)
        $alreadyGranted = (new Query())
            ->from('{{%userpermissions_users}}')
            ->where(['permissionId' => $permissionId, 'userId' => $userId])
            ->exists();

        if (!$alreadyGranted) {
            $db->createCommand()->insert('{{%userpermissions_users}}', [
                'permissionId' => $permissionId,
                'userId'       => $userId,
            ])->execute();

            Craft::info("Granted '{$permissionName}' to user {$this->userEmail} (ID: {$userId}).", __METHOD__);
        } else {
            Craft::info("User {$this->userEmail} already has permission '{$permissionName}'.", __METHOD__);
        }

        return true;
    }

    public function safeDown(): bool
    {
        $userId = (new Query())
            ->select(['u.id'])
            ->from('{{%users}} u')
            ->innerJoin('{{%elements}} e', 'e.id = u.id')
            ->where(['u.email' => $this->userEmail])
            ->andWhere(['e.dateDeleted' => null])
            ->scalar();

        $globalSetUid = (new Query())
            ->select(['uid'])
            ->from('{{%globalsets}}')
            ->where(['handle' => 'shopPage'])
            ->scalar();

        if ($userId && $globalSetUid) {
            $permissionName = 'editGlobalSet:' . $globalSetUid;

            $permissionId = (new Query())
                ->select(['id'])
                ->from('{{%userpermissions}}')
                ->where(['name' => $permissionName])
                ->scalar();

            if ($permissionId) {
                Craft::$app->getDb()->createCommand()->delete('{{%userpermissions_users}}', [
                    'permissionId' => $permissionId,
                    'userId'       => $userId,
                ])->execute();
            }
        }

        return true;
    }
}
