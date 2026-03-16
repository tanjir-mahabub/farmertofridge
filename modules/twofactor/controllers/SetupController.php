<?php

namespace modules\twofactor\controllers;

use Craft;
use craft\web\Controller;
use modules\twofactor\Module;
use yii\web\Response;
use yii\web\ForbiddenHttpException;

/**
 * Setup Controller
 *
 * Handles 2FA enrollment and management
 */
class SetupController extends Controller
{
    /**
     * @inheritdoc
     */
    public function beforeAction($action): bool
    {
        // Check if 2FA is globally enabled
        if (!Module::getInstance()->isTwoFactorGloballyEnabled()) {
            throw new ForbiddenHttpException('Two-Factor Authentication is disabled by administrator');
        }

        // Require CP access
        $this->requireLogin();
        $this->requirePermission('accessCp');

        return parent::beforeAction($action);
    }

    /**
     * Display 2FA setup page
     *
     * @return Response
     */
    public function actionIndex(): Response
    {
        $currentUser = Craft::$app->getUser()->getIdentity();
        $totpService = Module::$instance->totp;

        $twoFactorEnabled = $totpService->isTwoFactorEnabled($currentUser);

        return $this->renderTemplate('twofactor/setup/index', [
            'user' => $currentUser,
            'twoFactorEnabled' => $twoFactorEnabled,
        ]);
    }

    /**
     * Enable 2FA directly
     *
     * @return Response
     */
    public function actionEnable(): Response
    {
        $this->requirePostRequest();
        
        $currentUser = Craft::$app->getUser()->getIdentity();
        $totpService = Module::$instance->totp;

        // Enable 2FA directly without verification
        if ($totpService->enableTwoFactorDirect($currentUser)) {
            Craft::$app->getSession()->setNotice('Two-factor authentication has been enabled successfully.');
        } else {
            Craft::$app->getSession()->setError('Failed to enable two-factor authentication.');
        }

        return $this->redirect('two-factor/setup');
    }

    /**
     * Disable 2FA
     *
     * @return Response
     */
    public function actionDisable(): Response
    {
        $this->requirePostRequest();
        
        $currentUser = Craft::$app->getUser()->getIdentity();
        $module = Module::getInstance();
        
        // Check if 2FA is enforced for all users
        if ($module->isTwoFactorEnforcedForAll()) {
            Craft::$app->getSession()->setError('Two-factor authentication is required for all users and cannot be disabled.');
            return $this->redirect('two-factor/setup');
        }
        
        // Check if users are allowed to disable 2FA
        if (!$module->canUsersDisableTwoFactor()) {
            Craft::$app->getSession()->setError('You are not allowed to disable two-factor authentication.');
            return $this->redirect('two-factor/setup');
        }
        
        $totpService = $module->totp;

        if ($totpService->disableTwoFactor($currentUser)) {
            Craft::$app->getSession()->setNotice('Two-factor authentication has been disabled.');
        } else {
            Craft::$app->getSession()->setError('Failed to disable two-factor authentication.');
        }

        return $this->redirect('two-factor/setup');
    }
}
