<?php

namespace modules\twofactor\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use PragmaRX\Google2FA\Google2FA;

/**
 * TOTP Service
 *
 * Handles TOTP generation, validation, and QR code creation
 */
class TotpService extends Component
{
    /**
     * Maximum failed attempts allowed within the time window
     */
    const MAX_ATTEMPTS = 5;

    /**
     * Time window for rate limiting (in seconds)
     */
    const ATTEMPT_WINDOW = 300; // 5 minutes

    /**
     * Time window tolerance for TOTP validation (±1 step = 30 seconds each side)
     */
    const TIME_WINDOW = 1;

    /**
     * Check if 2FA is enabled for a user
     *
     * @param User $user
     * @return bool
     */
    public function isTwoFactorEnabled(User $user): bool
    {
        $result = (new Query())
            ->select(['twoFactorEnabled', 'twoFactorVerified'])
            ->from('{{%users}}')
            ->where(['id' => $user->id])
            ->one();

        return $result && $result['twoFactorEnabled'] && $result['twoFactorVerified'];
    }

    /**
     * Generate a new TOTP secret for a user
     *
     * @param User $user
     * @return string The secret key
     */
    public function generateSecret(User $user): string
    {
        // Generate a secret using Google2FA
        $google2fa = new Google2FA();
        $secret = $google2fa->generateSecretKey();

        // Store the secret (encrypted)
        $encryptedSecret = Craft::$app->getSecurity()->encryptByKey($secret);

        Craft::$app->db->createCommand()
            ->update(
                '{{%users}}',
                [
                    'twoFactorSecret' => $encryptedSecret,
                    'twoFactorEnabled' => false,
                    'twoFactorVerified' => false,
                ],
                ['id' => $user->id]
            )
            ->execute();

        return $secret;
    }

    /**
     * Get the TOTP secret for a user
     *
     * @param User $user
     * @return string|null
     */
    public function getSecret(User $user): ?string
    {
        $result = (new Query())
            ->select(['twoFactorSecret'])
            ->from('{{%users}}')
            ->where(['id' => $user->id])
            ->scalar();

        if (!$result) {
            return null;
        }

        // Decrypt the secret
        try {
            return Craft::$app->getSecurity()->decryptByKey($result);
        } catch (\Exception $e) {
            Craft::error('Failed to decrypt 2FA secret: ' . $e->getMessage(), __METHOD__);
            return null;
        }
    }

    /**
     * Get Google2FA instance
     *
     * @return Google2FA
     */
    private function getGoogle2FA(): Google2FA
    {
        return new Google2FA();
    }

    /**
     * Generate a QR code URI for authenticator apps
     *
     * @param User $user
     * @param string $secret
     * @return string
     */
    public function getQrCodeUri(User $user, string $secret): string
    {
        $google2fa = $this->getGoogle2FA();
        $siteName = Craft::$app->getSystemName();
        
        return $google2fa->getQRCodeUrl(
            $siteName,
            $user->email,
            $secret
        );
    }

    /**
     * Validate a TOTP code
     *
     * @param User $user
     * @param string $code
     * @return bool
     */
    public function validateCode(User $user, string $code): bool
    {
        // Check rate limiting
        if (!$this->checkRateLimit($user)) {
            return false;
        }

        $secret = $this->getSecret($user);
        if (!$secret) {
            $this->recordAttempt($user, false);
            return false;
        }

        $google2fa = $this->getGoogle2FA();
        
        // Validate with time window tolerance
        $isValid = $google2fa->verifyKey($secret, $code, self::TIME_WINDOW);

        // Record the attempt
        $this->recordAttempt($user, $isValid);

        return $isValid;
    }

    /**
     * Enable 2FA for a user after verification
     *
     * @param User $user
     * @param string $code
     * @return bool
     */
    public function enableTwoFactor(User $user, string $code): bool
    {
        // Validate the code first
        $secret = $this->getSecret($user);
        if (!$secret) {
            return false;
        }

        $google2fa = $this->getGoogle2FA();
        if (!$google2fa->verifyKey($secret, $code, self::TIME_WINDOW)) {
            return false;
        }

        // Enable 2FA
        Craft::$app->db->createCommand()
            ->update(
                '{{%users}}',
                [
                    'twoFactorEnabled' => true,
                    'twoFactorVerified' => true,
                ],
                ['id' => $user->id]
            )
            ->execute();

        return true;
    }

    /**
     * Enable 2FA directly without code verification (simple toggle)
     *
     * @param User $user
     * @return bool
     */
    public function enableTwoFactorDirect(User $user): bool
    {
        // Enable 2FA directly
        Craft::$app->db->createCommand()
            ->update(
                '{{%users}}',
                [
                    'twoFactorEnabled' => true,
                    'twoFactorVerified' => true,
                ],
                ['id' => $user->id]
            )
            ->execute();

        return true;
    }

    /**
     * Disable 2FA for a user
     *
     * @param User $user
     * @return bool
     */
    public function disableTwoFactor(User $user): bool
    {
        Craft::$app->db->createCommand()
            ->update(
                '{{%users}}',
                [
                    'twoFactorEnabled' => false,
                    'twoFactorVerified' => false,
                    'twoFactorSecret' => null,
                ],
                ['id' => $user->id]
            )
            ->execute();

        return true;
    }

    /**
     * Check if user has exceeded rate limit
     *
     * @param User $user
     * @return bool
     */
    private function checkRateLimit(User $user): bool
    {
        $cutoffTime = DateTimeHelper::currentUTCDateTime();
        $cutoffTime->modify('-' . self::ATTEMPT_WINDOW . ' seconds');

        $attemptCount = (new Query())
            ->from('{{%twofactor_attempts}}')
            ->where(['userId' => $user->id])
            ->andWhere(['>=', 'attemptedAt', $cutoffTime->format('Y-m-d H:i:s')])
            ->andWhere(['success' => false])
            ->count();

        return $attemptCount < self::MAX_ATTEMPTS;
    }

    /**
     * Record a verification attempt
     *
     * @param User $user
     * @param bool $success
     */
    private function recordAttempt(User $user, bool $success): void
    {
        $now = DateTimeHelper::currentUTCDateTime();
        $ipAddress = Craft::$app->getRequest()->getUserIP();

        Craft::$app->db->createCommand()
            ->insert('{{%twofactor_attempts}}', [
                'userId' => $user->id,
                'attemptedAt' => $now->format('Y-m-d H:i:s'),
                'ipAddress' => $ipAddress,
                'success' => $success,
                'dateCreated' => $now->format('Y-m-d H:i:s'),
                'dateUpdated' => $now->format('Y-m-d H:i:s'),
                'uid' => \craft\helpers\StringHelper::UUID(),
            ])
            ->execute();
    }

    /**
     * Clean up old attempt records (call this periodically)
     *
     * @param int $days Number of days to keep records
     */
    public function cleanupOldAttempts(int $days = 30): void
    {
        $cutoffDate = DateTimeHelper::currentUTCDateTime();
        $cutoffDate->modify('-' . $days . ' days');

        Craft::$app->db->createCommand()
            ->delete(
                '{{%twofactor_attempts}}',
                ['<', 'attemptedAt', $cutoffDate->format('Y-m-d H:i:s')]
            )
            ->execute();
    }

    /**
     * Get remaining attempts for a user
     *
     * @param User $user
     * @return int
     */
    public function getRemainingAttempts(User $user): int
    {
        $cutoffTime = DateTimeHelper::currentUTCDateTime();
        $cutoffTime->modify('-' . self::ATTEMPT_WINDOW . ' seconds');

        $attemptCount = (new Query())
            ->from('{{%twofactor_attempts}}')
            ->where(['userId' => $user->id])
            ->andWhere(['>=', 'attemptedAt', $cutoffTime->format('Y-m-d H:i:s')])
            ->andWhere(['success' => false])
            ->count();

        return max(0, self::MAX_ATTEMPTS - $attemptCount);
    }

    /**
     * Generate and send email verification code
     *
     * @param User $user
     * @return bool
     */
    public function generateAndSendEmailCode(User $user): bool
    {
        // Generate a 6-digit code
        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        
        // Store code in session with expiration (10 minutes)
        $session = Craft::$app->getSession();
        $session->set('twoFactorEmailCode_' . $user->id, $code);
        $session->set('twoFactorEmailCodeExpiry_' . $user->id, time() + 600); // 10 minutes

        // Send email
        return $this->sendVerificationEmail($user, $code);
    }

    /**
     * Send verification code email via Brevo
     *
     * @param User $user
     * @param string $code
     * @return bool
     */
    private function sendVerificationEmail(User $user, string $code): bool
    {
        try {
            $siteName = Craft::$app->getSystemName();
            
            // Use Brevo to send email
            $result = \modules\brevo\Module::sendBrevoEmail([
                'to' => [['email' => $user->email, 'name' => $user->friendlyName]],
                'subject' => "Your verification code for {$siteName}",
                'htmlContent' => $this->getEmailHtml($user, $code, $siteName),
            ]);

            if ($result) {
                Craft::info("2FA verification code sent to {$user->email}", __METHOD__);
            } else {
                Craft::error("Failed to send 2FA email to {$user->email}", __METHOD__);
            }

            return $result;
        } catch (\Exception $e) {
            Craft::error('Failed to send 2FA email: ' . $e->getMessage(), __METHOD__);
            return false;
        }
    }

    /**
     * Get HTML email body
     *
     * @param User $user
     * @param string $code
     * @param string $siteName
     * @return string
     */
    private function getEmailHtml(User $user, string $code, string $siteName): string
    {
        return <<<HTML
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background-color: #f5f5f5; margin: 0; padding: 20px;">
    <div style="max-width: 500px; margin: 0 auto; background: white; border-radius: 12px; padding: 40px; box-shadow: 0 4px 20px rgba(0,0,0,0.1);">
        <div style="text-align: center; margin-bottom: 30px;">
            <div style="width: 60px; height: 60px; background: #e12d39; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center;">
                <span style="color: white; font-size: 28px;">🔐</span>
            </div>
        </div>
        
        <h1 style="text-align: center; color: #1a1a2e; font-size: 24px; margin-bottom: 10px;">Verification Code</h1>
        <p style="text-align: center; color: #6b7280; font-size: 16px; margin-bottom: 30px;">
            Hi {$user->friendlyName}, use the code below to verify your login:
        </p>
        
        <div style="background: #f8f9fa; border: 2px dashed #e5e7eb; border-radius: 12px; padding: 25px; text-align: center; margin-bottom: 30px;">
            <span style="font-family: monospace; font-size: 36px; letter-spacing: 8px; color: #1a1a2e; font-weight: bold;">{$code}</span>
        </div>
        
        <p style="text-align: center; color: #9ca3af; font-size: 14px; margin-bottom: 20px;">
            This code will expire in <strong>10 minutes</strong>.
        </p>
        
        <hr style="border: none; border-top: 1px solid #e5e7eb; margin: 30px 0;">
        
        <p style="text-align: center; color: #9ca3af; font-size: 12px;">
            If you didn't request this code, please ignore this email.<br>
            This email was sent by {$siteName}.
        </p>
    </div>
</body>
</html>
HTML;
    }

    /**
     * Get plain text email body
     *
     * @param User $user
     * @param string $code
     * @param string $siteName
     * @return string
     */
    private function getEmailText(User $user, string $code, string $siteName): string
    {
        return <<<TEXT
Verification Code

Hi {$user->friendlyName},

Your verification code is: {$code}

This code will expire in 10 minutes.

If you didn't request this code, please ignore this email.

- {$siteName}
TEXT;
    }

    /**
     * Validate email verification code
     *
     * @param User $user
     * @param string $code
     * @return bool
     */
    public function validateEmailCode(User $user, string $code): bool
    {
        // Check rate limiting
        if (!$this->checkRateLimit($user)) {
            return false;
        }

        $session = Craft::$app->getSession();
        $storedCode = $session->get('twoFactorEmailCode_' . $user->id);
        $expiry = $session->get('twoFactorEmailCodeExpiry_' . $user->id);

        // Check if code exists and hasn't expired
        if (!$storedCode || !$expiry || time() > $expiry) {
            $this->recordAttempt($user, false);
            return false;
        }

        // Validate code
        $isValid = hash_equals($storedCode, $code);
        
        // Record the attempt
        $this->recordAttempt($user, $isValid);

        // Clear code on successful validation
        if ($isValid) {
            $session->remove('twoFactorEmailCode_' . $user->id);
            $session->remove('twoFactorEmailCodeExpiry_' . $user->id);
        }

        return $isValid;
    }
}

