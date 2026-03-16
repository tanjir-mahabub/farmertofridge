<?php

namespace modules\twofactor\controllers;

use Craft;
use craft\web\Controller;
use yii\web\Response;

/**
 * Redirect Controller
 *
 * Handles post-verification redirects for 2FA
 */
class RedirectController extends Controller
{
    /**
     * @inheritdoc
     */
    protected array|int|bool $allowAnonymous = false;

    /**
     * Handle login redirect after successful 2FA verification
     */
    public function actionIndex(): Response
    {
        // Ensure user is logged in
        $this->requireLogin();
        
        $user = Craft::$app->getUser()->getIdentity();
        if (!$user) {
            return $this->redirect('login');
        }

        Craft::info("2FA verification complete - redirecting user {$user->email} to dashboard", __METHOD__);

        // Get the configured post-login redirect or default to dashboard
        $postLoginRedirect = Craft::$app->getConfig()->getGeneral()->postLoginRedirect;
        
        if ($postLoginRedirect) {
            // Handle different types of redirect configurations
            if (is_string($postLoginRedirect)) {
                return $this->redirect($postLoginRedirect);
            } elseif (is_array($postLoginRedirect) && isset($postLoginRedirect['*'])) {
                return $this->redirect($postLoginRedirect['*']);
            }
        }

        // Default redirect to dashboard
        return $this->redirect('dashboard');
    }
}
