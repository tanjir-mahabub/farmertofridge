<?php

namespace modules\twofactor\console\controllers;

use Craft;
use craft\console\Controller;
use craft\elements\User;
use craft\helpers\Console;
use modules\twofactor\Module;
use yii\console\ExitCode;

/**
 * Two-Factor Authentication console commands
 *
 * Usage:
 *   php craft twofactor/disable user@example.com
 *   php craft twofactor/status
 *   php craft twofactor/cleanup
 */
class TwoFactorController extends Controller
{
    /**
     * Disable 2FA for a specific user
     *
     * @param string $email User email address
     * @return int
     */
    public function actionDisable(string $email): int
    {
        $user = User::find()->email($email)->one();
        
        if (!$user) {
            $this->stderr("Error: User not found: {$email}\n", Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $totpService = Module::$instance->totp;
        
        if (!$totpService->isTwoFactorEnabled($user)) {
            $this->stdout("2FA is not enabled for {$email}\n", Console::FG_YELLOW);
            return ExitCode::OK;
        }

        if ($totpService->disableTwoFactor($user)) {
            $this->stdout("✓ Successfully disabled 2FA for {$email}\n", Console::FG_GREEN);
            return ExitCode::OK;
        } else {
            $this->stderr("Error: Failed to disable 2FA for {$email}\n", Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }
    }

    /**
     * Show 2FA status for all users
     *
     * @return int
     */
    public function actionStatus(): int
    {
        $users = User::find()
            ->can('accessCp')
            ->orderBy(['email' => SORT_ASC])
            ->all();

        if (empty($users)) {
            $this->stdout("No Control Panel users found.\n", Console::FG_YELLOW);
            return ExitCode::OK;
        }

        $totpService = Module::$instance->totp;

        $this->stdout("\nTwo-Factor Authentication Status\n", Console::FG_CYAN);
        $this->stdout(str_repeat('=', 60) . "\n");
        
        $enabledCount = 0;
        
        foreach ($users as $user) {
            $enabled = $totpService->isTwoFactorEnabled($user);
            
            if ($enabled) {
                $enabledCount++;
                $status = '✓ Enabled';
                $color = Console::FG_GREEN;
            } else {
                $status = '✗ Disabled';
                $color = Console::FG_GREY;
            }
            
            $this->stdout(sprintf("%-40s %s\n", $user->email, $status), $color);
        }

        $this->stdout(str_repeat('=', 60) . "\n");
        $this->stdout(sprintf("\nTotal CP Users: %d | 2FA Enabled: %d\n\n", 
            count($users), 
            $enabledCount
        ), Console::FG_CYAN);

        return ExitCode::OK;
    }

    /**
     * Clean up old verification attempts
     *
     * @param int $days Number of days to keep (default: 30)
     * @return int
     */
    public function actionCleanup(int $days = 30): int
    {
        $this->stdout("Cleaning up verification attempts older than {$days} days...\n");

        $totpService = Module::$instance->totp;
        
        try {
            $totpService->cleanupOldAttempts($days);
            $this->stdout("✓ Cleanup completed successfully\n", Console::FG_GREEN);
            return ExitCode::OK;
        } catch (\Exception $e) {
            $this->stderr("Error: " . $e->getMessage() . "\n", Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }
    }

    /**
     * Clear failed attempts for a user
     *
     * @param string $email User email address
     * @return int
     */
    public function actionClearAttempts(string $email): int
    {
        $user = User::find()->email($email)->one();
        
        if (!$user) {
            $this->stderr("Error: User not found: {$email}\n", Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $deleted = Craft::$app->db->createCommand()
            ->delete('{{%twofactor_attempts}}', ['userId' => $user->id])
            ->execute();

        $this->stdout("✓ Cleared {$deleted} attempt(s) for {$email}\n", Console::FG_GREEN);
        return ExitCode::OK;
    }

    /**
     * Show recent failed attempts
     *
     * @param int $hours Number of hours to look back (default: 24)
     * @return int
     */
    public function actionFailedAttempts(int $hours = 24): int
    {
        $cutoffTime = new \DateTime();
        $cutoffTime->modify("-{$hours} hours");

        $attempts = (new \craft\db\Query())
            ->select(['u.email', 'ta.attemptedAt', 'ta.ipAddress'])
            ->from('{{%twofactor_attempts}} ta')
            ->innerJoin('{{%users}} u', 'u.id = ta.userId')
            ->where(['ta.success' => false])
            ->andWhere(['>=', 'ta.attemptedAt', $cutoffTime->format('Y-m-d H:i:s')])
            ->orderBy(['ta.attemptedAt' => SORT_DESC])
            ->all();

        if (empty($attempts)) {
            $this->stdout("No failed attempts in the last {$hours} hours.\n", Console::FG_GREEN);
            return ExitCode::OK;
        }

        $this->stdout("\nFailed 2FA Attempts (Last {$hours} Hours)\n", Console::FG_CYAN);
        $this->stdout(str_repeat('=', 80) . "\n");
        $this->stdout(sprintf("%-30s %-20s %-20s\n", "Email", "Time", "IP Address"));
        $this->stdout(str_repeat('-', 80) . "\n");

        foreach ($attempts as $attempt) {
            $this->stdout(sprintf(
                "%-30s %-20s %-20s\n",
                $attempt['email'],
                $attempt['attemptedAt'],
                $attempt['ipAddress'] ?? 'N/A'
            ), Console::FG_RED);
        }

        $this->stdout(str_repeat('=', 80) . "\n");
        $this->stdout(sprintf("\nTotal Failed Attempts: %d\n\n", count($attempts)), Console::FG_CYAN);

        return ExitCode::OK;
    }
}

