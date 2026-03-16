<?php

namespace modules\twofactor\behaviors;

use craft\elements\User;
use yii\base\Behavior;

/**
 * Two-Factor Authentication Behavior for User elements
 * 
 * Adds 2FA properties to Craft User elements
 */
class TwoFactorBehavior extends Behavior
{
    /**
     * @inheritdoc
     */
    public function __get($name)
    {
        /** @var User $owner */
        $owner = $this->owner;
        
        // Handle the 2FA properties by accessing database attributes directly
        switch ($name) {
            case 'twoFactorSecret':
                return $owner->getAttribute('twoFactorSecret');
            case 'twoFactorEnabled':
                return (bool) $owner->getAttribute('twoFactorEnabled');
            case 'twoFactorVerified':
                return (bool) $owner->getAttribute('twoFactorVerified');
        }

        return parent::__get($name);
    }

    /**
     * @inheritdoc
     */
    public function __set($name, $value)
    {
        /** @var User $owner */
        $owner = $this->owner;
        
        // Handle the 2FA properties by setting database attributes directly
        switch ($name) {
            case 'twoFactorSecret':
                $owner->setAttribute('twoFactorSecret', $value);
                return;
            case 'twoFactorEnabled':
                $owner->setAttribute('twoFactorEnabled', (bool) $value);
                return;
            case 'twoFactorVerified':
                $owner->setAttribute('twoFactorVerified', (bool) $value);
                return;
        }

        parent::__set($name, $value);
    }

    /**
     * @inheritdoc
     */
    public function canGetProperty($name, $checkVars = true): bool
    {
        if (in_array($name, ['twoFactorSecret', 'twoFactorEnabled', 'twoFactorVerified'])) {
            return true;
        }

        return parent::canGetProperty($name, $checkVars);
    }

    /**
     * @inheritdoc
     */
    public function canSetProperty($name, $checkVars = true): bool
    {
        if (in_array($name, ['twoFactorSecret', 'twoFactorEnabled', 'twoFactorVerified'])) {
            return true;
        }

        return parent::canSetProperty($name, $checkVars);
    }
}
