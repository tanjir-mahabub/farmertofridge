<?php

namespace modules\twofactor\controllers;

use Craft;
use craft\db\Query;
use craft\web\Controller;
use yii\web\Response;
use yii\web\ForbiddenHttpException;

/**
 * Admin Controller for Two-Factor Authentication Settings
 * Only accessible by admin users
 */
class AdminController extends Controller
{
    /**
     * @inheritdoc
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        // Only allow admin users
        $currentUser = Craft::$app->getUser()->getIdentity();
        if (!$currentUser || !$currentUser->admin) {
            throw new ForbiddenHttpException('Admin access required');
        }

        return true;
    }

    /**
     * Show 2FA admin settings page
     */
    public function actionIndex(): Response
    {
        $settings = $this->getTwoFactorSettings();
        
        return $this->renderTemplate('twofactor/admin/index', [
            'settings' => $settings,
            'title' => 'Two-Factor Authentication Settings'
        ]);
    }

    /**
     * Save 2FA settings
     */
    public function actionSave(): Response
    {
        $this->requirePostRequest();
        
        $enabled = (bool) Craft::$app->getRequest()->getBodyParam('twoFactorEnabled', false);
        $enforceForAll = (bool) Craft::$app->getRequest()->getBodyParam('enforceForAll', false);
        $allowUserDisable = (bool) Craft::$app->getRequest()->getBodyParam('allowUserDisable', true);
        
        // Save settings to project config
        Craft::$app->getProjectConfig()->set('twoFactor.enabled', $enabled);
        Craft::$app->getProjectConfig()->set('twoFactor.enforceForAll', $enforceForAll);
        Craft::$app->getProjectConfig()->set('twoFactor.allowUserDisable', $allowUserDisable);
        
        Craft::$app->getSession()->setNotice('Two-Factor Authentication settings saved.');
        
        return $this->redirectToPostedUrl();
    }

    /**
     * Get current 2FA settings
     */
    private function getTwoFactorSettings(): array
    {
        return [
            'enabled' => Craft::$app->getProjectConfig()->get('twoFactor.enabled', false),
            'enforceForAll' => Craft::$app->getProjectConfig()->get('twoFactor.enforceForAll', false),
            'allowUserDisable' => Craft::$app->getProjectConfig()->get('twoFactor.allowUserDisable', true),
        ];
    }

    /**
     * Get 2FA statistics
     */
    public function actionStats(): Response
    {
        $totalUsers = \craft\elements\User::find()->count();
        $adminUsers = \craft\elements\User::find()->admin()->count();
        
        // For email-based 2FA, all users are "enabled" when the system is globally enabled
        $globallyEnabled = \modules\twofactor\Module::getInstance()->isTwoFactorGloballyEnabled();
        $usersWithTwoFactor = $globallyEnabled ? $totalUsers : 0;
        $adminsWith2FA = $globallyEnabled ? $adminUsers : 0;

        return $this->asJson([
            'totalUsers' => (int) $totalUsers,
            'usersWithTwoFactor' => (int) $usersWithTwoFactor,
            'adminUsers' => (int) $adminUsers,
            'adminsWith2FA' => (int) $adminsWith2FA,
            'percentage' => $totalUsers > 0 ? round(($usersWithTwoFactor / $totalUsers) * 100, 1) : 0
        ]);
    }

    /**
     * Test email sending (admin only)
     */
    public function actionTestEmail(): Response
    {
        $this->requirePostRequest();
        
        $currentUser = Craft::$app->getUser()->getIdentity();
        $totpService = \modules\twofactor\Module::getInstance()->totp;
        
        if ($totpService->generateAndSendEmailCode($currentUser)) {
            Craft::$app->getSession()->setNotice("Test email sent to {$currentUser->email}");
        } else {
            Craft::$app->getSession()->setError("Failed to send test email");
        }
        
        return $this->redirectToPostedUrl();
    }
}
