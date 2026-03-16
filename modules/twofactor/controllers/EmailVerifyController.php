<?php

namespace modules\twofactor\controllers;

use Craft;
use craft\elements\User;
use craft\web\Controller;
use modules\twofactor\Module;
use yii\web\Response;

/**
 * Email Verify Controller
 *
 * Handles email-based two-factor authentication verification
 */
class EmailVerifyController extends Controller
{
    /**
     * @inheritdoc
     */
    protected array|int|bool $allowAnonymous = true;

    /**
     * Display email verification page (for ALL users)
     */
    public function actionIndex(): Response
    {
        $session = Craft::$app->getSession();
        $userId = $session->get('twoFactorUserId');
        
        if (!$userId || !$session->get('twoFactorRequired')) {
            // Redirect based on context - if accessing via admin URL, go to admin login
            $request = Craft::$app->getRequest();
            if (strpos($request->getUrl(), '/admin/') !== false) {
                return $this->redirect('login');
            }
            return $this->redirect('/');
        }

        $user = User::find()->id($userId)->one();
        if (!$user) {
            $session->remove('twoFactorUserId');
            $session->remove('twoFactorRequired');
            // Redirect based on context
            $request = Craft::$app->getRequest();
            if (strpos($request->getUrl(), '/admin/') !== false) {
                return $this->redirect('login');
            }
            return $this->redirect('/');
        }

        // Check if code has expired
        $codeExpiry = $session->get('twoFactorEmailCodeExpiry_' . $userId);
        $codeExpired = !$codeExpiry || time() > $codeExpiry;

        return $this->renderTemplate('twofactor/email-verify/index', [
            'user' => $user,
            'codeExpired' => $codeExpired,
            'title' => 'Email Verification Required'
        ]);
    }

    /**
     * Verify email code
     */
    public function actionCheck(): Response
    {
        $this->requirePostRequest();
        
        $session = Craft::$app->getSession();
        $userId = $session->get('twoFactorUserId');
        
        if (!$userId || !$session->get('twoFactorRequired')) {
            return $this->asJson(['success' => false, 'error' => 'Invalid session']);
        }

        $user = User::find()->id($userId)->one();
        if (!$user) {
            return $this->asJson(['success' => false, 'error' => 'User not found']);
        }

        $code = Craft::$app->getRequest()->getBodyParam('code');
        if (!$code) {
            return $this->asJson(['success' => false, 'error' => 'Verification code is required']);
        }

        // Validate email code
        if ($this->validateEmailCode($user, $code)) {
            // Mark as verified for this session
            $session->set('twoFactorVerified_' . $userId, true);
            
            // Clean up session variables
            $session->remove('twoFactorUserId');
            $session->remove('twoFactorRequired');
            $session->remove('twoFactorEmailCode_' . $userId);
            $session->remove('twoFactorEmailCodeExpiry_' . $userId);

            // Log the user back in
            Craft::$app->getUser()->login($user, Craft::$app->getConfig()->getGeneral()->userSessionDuration);
            
            Craft::info("Email verification successful for user: {$user->email}", __METHOD__);

            // Determine redirect based on user permissions
            if ($user->can('accessCp')) {
                $redirectUrl = '/admin';
            } else {
                $redirectUrl = '/';  // Non-CP users go to homepage
            }

            return $this->asJson([
                'success' => true,
                'redirect' => $redirectUrl
            ]);
        }

        return $this->asJson(['success' => false, 'error' => 'Invalid or expired verification code']);
    }

    /**
     * Resend verification email
     */
    public function actionResend(): Response
    {
        $this->requirePostRequest();
        
        $session = Craft::$app->getSession();
        $userId = $session->get('twoFactorUserId');
        
        if (!$userId || !$session->get('twoFactorRequired')) {
            return $this->asJson(['success' => false, 'error' => 'Invalid session']);
        }

        $user = User::find()->id($userId)->one();
        if (!$user) {
            return $this->asJson(['success' => false, 'error' => 'User not found']);
        }

        // Generate and send new code
        $totpService = Module::getInstance()->totp;
        if ($totpService->generateAndSendEmailCode($user)) {
            Craft::info("Email verification code resent to {$user->email}", __METHOD__);
            return $this->asJson(['success' => true, 'message' => 'Verification code sent to your email']);
        }

        return $this->asJson(['success' => false, 'error' => 'Failed to send verification email']);
    }

    /**
     * Validate email verification code
     * 
     * @param User $user
     * @param string $code
     * @return bool
     */
    private function validateEmailCode(User $user, string $code): bool
    {
        $session = Craft::$app->getSession();
        
        // Get stored code and expiry
        $storedCode = $session->get('twoFactorEmailCode_' . $user->id);
        $codeExpiry = $session->get('twoFactorEmailCodeExpiry_' . $user->id);
        
        if (!$storedCode || !$codeExpiry) {
            return false;
        }

        // Check if code has expired
        if (time() > $codeExpiry) {
            return false;
        }

        // Validate code (case-insensitive, trim whitespace)
        return strtolower(trim($code)) === strtolower(trim($storedCode));
    }

}
