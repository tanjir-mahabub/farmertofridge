<?php

namespace modules\twofactor\controllers;

use Craft;
use craft\elements\User;
use craft\web\Controller;
use modules\twofactor\Module;
use yii\web\Response;

/**
 * Verify Controller
 *
 * Handles 2FA verification during login
 */
class VerifyController extends Controller
{
    /**
     * @inheritdoc
     */
    protected array|int|bool $allowAnonymous = ['index', 'check', 'resend'];

    /**
     * @inheritdoc
     */
    public function beforeAction($action): bool
    {
        return parent::beforeAction($action);
    }

    /**
     * Display 2FA verification page and send email code
     *
     * @return Response
     */
    public function actionIndex(): Response
    {
        $session = Craft::$app->getSession();
        
        // Check if 2FA is required
        if (!$session->get('twoFactorRequired')) {
            return $this->redirect('login');
        }

        $userId = $session->get('twoFactorUserId');
        if (!$userId) {
            return $this->redirect('login');
        }

        $user = User::find()->id($userId)->one();
        if (!$user) {
            $session->remove('twoFactorRequired');
            $session->remove('twoFactorUserId');
            return $this->redirect('login');
        }

        $totpService = Module::$instance->totp;
        $remainingAttempts = $totpService->getRemainingAttempts($user);

        // Send email verification code (only if not already sent recently)
        $emailSent = false;
        $lastSent = $session->get('twoFactorEmailLastSent_' . $user->id);
        
        // Only send new code if 60 seconds have passed since last send
        if (!$lastSent || (time() - $lastSent) > 60) {
            $emailSent = $totpService->generateAndSendEmailCode($user);
            if ($emailSent) {
                $session->set('twoFactorEmailLastSent_' . $user->id, time());
            }
        } else {
            $emailSent = true; // Code was already sent recently
        }

        return $this->renderTemplate('twofactor/verify/index', [
            'user' => $user,
            'userEmail' => $this->maskEmail($user->email),
            'remainingAttempts' => $remainingAttempts,
            'emailSent' => $emailSent,
        ]);
    }

    /**
     * Mask email for display (e.g., j***@gmail.com)
     *
     * @param string $email
     * @return string
     */
    private function maskEmail(string $email): string
    {
        $parts = explode('@', $email);
        if (count($parts) !== 2) {
            return '***@***.***';
        }
        
        $name = $parts[0];
        $domain = $parts[1];
        
        if (strlen($name) <= 2) {
            $maskedName = $name[0] . '***';
        } else {
            $maskedName = $name[0] . '***' . substr($name, -1);
        }
        
        return $maskedName . '@' . $domain;
    }

    /**
     * Verify the 2FA code
     *
     * @return Response
     */
    public function actionCheck(): Response
    {
        $this->requirePostRequest();
        
        $session = Craft::$app->getSession();
        
        // Check if 2FA is required
        if (!$session->get('twoFactorRequired')) {
            return $this->redirect('login');
        }

        $userId = $session->get('twoFactorUserId');
        if (!$userId) {
            return $this->redirect('login');
        }

        $user = User::find()->id($userId)->one();
        if (!$user) {
            $session->remove('twoFactorRequired');
            $session->remove('twoFactorUserId');
            return $this->redirect('login');
        }

        $code = Craft::$app->getRequest()->getBodyParam('code');
        $totpService = Module::$instance->totp;

        // Check rate limiting
        $remainingAttempts = $totpService->getRemainingAttempts($user);
        if ($remainingAttempts <= 0) {
            $session->setError('Too many failed attempts. Please try again later.');
            $session->remove('twoFactorRequired');
            $session->remove('twoFactorUserId');
            return $this->redirect('login');
        }

        if (!$code) {
            $session->setError('Please enter a verification code.');
            return $this->redirect('two-factor/verify');
        }

        // Validate the email code
        if ($totpService->validateEmailCode($user, $code)) {
            // Mark as verified in session
            $session->set('twoFactorVerified_' . $user->id, true);
            $session->remove('twoFactorRequired');
            $session->remove('twoFactorUserId');

            // Log the user back in
            if (Craft::$app->getUser()->login($user)) {
                $session->setNotice('Successfully verified.');
                return $this->redirect(Craft::$app->getConfig()->getGeneral()->getPostCpLoginRedirect());
            } else {
                $session->setError('Failed to log in. Please try again.');
                return $this->redirect('login');
            }
        } else {
            $remainingAttempts = $totpService->getRemainingAttempts($user);
            
            if ($remainingAttempts > 0) {
                $session->setError("Invalid verification code. You have {$remainingAttempts} attempts remaining.");
            } else {
                $session->setError('Too many failed attempts. Please try again later.');
                $session->remove('twoFactorRequired');
                $session->remove('twoFactorUserId');
                return $this->redirect('login');
            }
            
            return $this->redirect('two-factor/verify');
        }
    }

    /**
     * Resend verification code
     *
     * @return Response
     */
    public function actionResend(): Response
    {
        $this->requirePostRequest();
        
        $session = Craft::$app->getSession();
        
        // Check if 2FA is required
        if (!$session->get('twoFactorRequired')) {
            return $this->redirect('login');
        }

        $userId = $session->get('twoFactorUserId');
        if (!$userId) {
            return $this->redirect('login');
        }

        $user = User::find()->id($userId)->one();
        if (!$user) {
            $session->remove('twoFactorRequired');
            $session->remove('twoFactorUserId');
            return $this->redirect('login');
        }

        $totpService = Module::$instance->totp;
        
        // Check cooldown (60 seconds between sends)
        $lastSent = $session->get('twoFactorEmailLastSent_' . $user->id);
        if ($lastSent && (time() - $lastSent) < 60) {
            $remaining = 60 - (time() - $lastSent);
            $session->setError("Please wait {$remaining} seconds before requesting a new code.");
            return $this->redirect('two-factor/verify');
        }

        // Send new code
        if ($totpService->generateAndSendEmailCode($user)) {
            $session->set('twoFactorEmailLastSent_' . $user->id, time());
            $session->setNotice('A new verification code has been sent to your email.');
        } else {
            $session->setError('Failed to send verification code. Please try again.');
        }

        return $this->redirect('two-factor/verify');
    }
}

