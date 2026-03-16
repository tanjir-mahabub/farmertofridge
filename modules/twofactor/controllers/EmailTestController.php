<?php

namespace modules\twofactor\controllers;

use Craft;
use craft\web\Controller;
use modules\twofactor\services\TotpService;
use yii\web\Response;

class EmailTestController extends Controller
{
    protected array|int|bool $allowAnonymous = true;

    /**
     * Test 2FA email configuration
     */
    public function actionTest(): Response
    {
        $email = Craft::$app->getRequest()->getParam('email');
        
        if (!$email) {
            return $this->asJson([
                'success' => false,
                'error' => 'Email parameter required. Usage: /actions/twofactor/email-test/test?email=your@email.com'
            ]);
        }
        
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->asJson([
                'success' => false,
                'error' => 'Invalid email address format'
            ]);
        }
        
        $totpService = new TotpService();
        $result = $totpService->testEmailConfiguration($email);
        
        return $this->asJson($result);
    }
    
    /**
     * Get current email configuration info
     */
    public function actionInfo(): Response
    {
        try {
            $mailer = Craft::$app->getMailer();
            $transport = $mailer->getTransport();
            $fromEmail = Craft::$app->getSystemSettings()->getSetting('email', 'fromEmail');
            
            $info = [
                'transport_class' => get_class($transport),
                'from_email' => $fromEmail,
                'site_name' => Craft::$app->getSystemName(),
                'environment' => Craft::$app->getConfig()->getGeneral()->devMode ? 'development' : 'production',
            ];
            
            // Try to get SMTP details if available
            if (method_exists($transport, 'getHost')) {
                $info['smtp_host'] = $transport->getHost();
                $info['smtp_port'] = $transport->getPort();
                $info['smtp_username'] = $transport->getUsername();
                $info['smtp_encryption'] = $transport->getEncryption();
            }
            
            return $this->asJson([
                'success' => true,
                'info' => $info
            ]);
            
        } catch (\Exception $e) {
            return $this->asJson([
                'success' => false,
                'error' => $e->getMessage()
            ]);
        }
    }
}
