<?php

namespace yournamespace\records;

use craft\db\ActiveRecord;

class ArchivedOrder extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%archived_orders}}';
    }
}
