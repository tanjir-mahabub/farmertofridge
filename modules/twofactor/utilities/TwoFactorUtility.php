<?php

namespace modules\twofactor\utilities;

use Craft;
use craft\base\Utility;

/**
 * Two-Factor Authentication Utility
 * 
 * Provides admin interface for managing 2FA settings
 */
class TwoFactorUtility extends Utility
{
    /**
     * @inheritdoc
     */
    public static function displayName(): string
    {
        return 'Two-Factor Authentication';
    }

    /**
     * @inheritdoc
     */
    public static function id(): string
    {
        return 'two-factor-auth';
    }

    /**
     * @inheritdoc
     */
    public static function iconPath(): ?string
    {
        return null;
    }

    /**
     * @inheritdoc
     */
    public static function contentHtml(): string
    {
        // Only show to admin users
        $currentUser = Craft::$app->getUser()->getIdentity();
        if (!$currentUser || !$currentUser->admin) {
            return '<p>Admin access required to manage Two-Factor Authentication settings.</p>';
        }

        $settings = [
            'enabled' => Craft::$app->getProjectConfig()->get('twoFactor.enabled', false),
            'enforceForAll' => Craft::$app->getProjectConfig()->get('twoFactor.enforceForAll', false),
            'allowUserDisable' => Craft::$app->getProjectConfig()->get('twoFactor.allowUserDisable', true),
        ];

        return Craft::$app->getView()->renderTemplate('twofactor/admin/utility', [
            'settings' => $settings
        ]);
    }
}