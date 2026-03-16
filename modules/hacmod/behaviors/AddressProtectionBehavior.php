<?php

namespace modules\hacmod\behaviors;

use yii\base\Behavior;

/**
 * Adds custom DB columns (user_id, phone, isDefault) as valid properties
 * on craft\elements\Address. These columns exist in the {{%addresses}} table
 * via migrations but are not native Craft Address model properties.
 * Without this behavior, accessing them triggers "Setting/Calling unknown property/method" errors.
 */
class AddressProtectionBehavior extends Behavior
{
    public ?int $user_id = null;
    public ?string $phone = null;
    public bool $isDefault = false;
}
