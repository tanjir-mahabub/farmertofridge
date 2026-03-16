<?php
namespace modules\custommodule\console\controllers;

use Craft;
use craft\elements\User;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\Console;

/**
 * Import users from WordPress CSV export
 */
class ImportController extends Controller
{
    /**
     * Send password reset emails to imported users
     */
    public bool $sendEmails = false;

    /**
     * Send welcome emails to existing users
     */
    public bool $sendWelcome = true;

    /**
     * Send password reset emails to existing users
     */
    public bool $sendReset = true;

    /**
     * Preview import without creating users
     */
    public bool $dryRun = false;

    /**
     * User group handle to assign users to
     */
    public string $userGroup = 'members';

    /**
     * @inheritdoc
     */
    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), [
            'sendEmails',
            'dryRun',
            'userGroup',
            'sendWelcome',
            'sendReset',
        ]);
    }

    /**
     * Import users from WordPress CSV export
     *
     * Usage:
     * php craft custommodule/import/wordpress-users "c:\path\to\rza_users.csv"
     * php craft custommodule/import/wordpress-users "c:\path\to\rza_users.csv" --dry-run
     * php craft custommodule/import/wordpress-users "c:\path\to\rza_users.csv" --send-emails
     * php craft custommodule/import/wordpress-users "c:\path\to\rza_users.csv" --user-group=customers
     *
     * @param string $file Path to the WordPress user CSV export file
     * @return int Exit code
     */
    public function actionWordpressUsers(string $file): int
    {
        $this->stdout("\n");
        $this->stdout("WordPress User Import\n", Console::FG_CYAN, Console::BOLD);
        $this->stdout("=====================\n", Console::FG_CYAN);
        $this->stdout("File: {$file}\n");

        // Validate file exists
        if (!file_exists($file)) {
            $this->stderr("Error: File not found: {$file}\n", Console::FG_RED);
            return ExitCode::DATAERR;
        }

        if (!is_readable($file)) {
            $this->stderr("Error: File is not readable: {$file}\n", Console::FG_RED);
            return ExitCode::DATAERR;
        }

        // Open CSV file
        $handle = fopen($file, 'r');
        if ($handle === false) {
            $this->stderr("Error: Unable to open file: {$file}\n", Console::FG_RED);
            return ExitCode::DATAERR;
        }

        // Read header row
        $headers = fgetcsv($handle);
        if ($headers === false || empty($headers)) {
            fclose($handle);
            $this->stderr("Error: Unable to read CSV headers\n", Console::FG_RED);
            return ExitCode::DATAERR;
        }

        // Map headers to indices
        $emailIdx = array_search('user_email', $headers);
        $displayNameIdx = array_search('display_name', $headers);
        $userLoginIdx = array_search('user_login', $headers);
        $userRegisteredIdx = array_search('user_registered', $headers);

        // Validate required columns exist
        if ($emailIdx === false) {
            fclose($handle);
            $this->stderr("Error: Required column 'user_email' not found in CSV\n", Console::FG_RED);
            $this->stderr("Found columns: " . implode(', ', $headers) . "\n");
            return ExitCode::DATAERR;
        }

        // Count total rows first
        $totalRows = 0;
        while (fgetcsv($handle) !== false) {
            $totalRows++;
        }
        rewind($handle);
        fgetcsv($handle); // Skip header again

        $this->stdout("Rows found: {$totalRows}\n");
        $this->stdout("User group: {$this->userGroup}\n");

        if ($this->dryRun) {
            $this->stdout("\n");
            $this->stdout("[DRY RUN MODE - No users will be created]\n", Console::FG_YELLOW, Console::BOLD);
        }

        // Get user group
        $group = null;
        if ($this->userGroup) {
            $group = Craft::$app->getUserGroups()->getGroupByHandle($this->userGroup);
            if (!$group) {
                $this->stdout("Warning: User group '{$this->userGroup}' not found. Users will not be assigned to a group.\n", Console::FG_YELLOW);
            }
        }

        $this->stdout("\nProcessing...\n");

        // Counters
        $imported = 0;
        $skipped = 0;
        $errors = 0;
        $current = 0;

        // Process each row
        while (($row = fgetcsv($handle)) !== false) {
            $current++;

            // Extract fields
            $email = trim($row[$emailIdx] ?? '');
            $displayName = $displayNameIdx !== false ? trim($row[$displayNameIdx] ?? '') : '';
            $userLogin = $userLoginIdx !== false ? trim($row[$userLoginIdx] ?? '') : '';
            $userRegistered = $userRegisteredIdx !== false ? trim($row[$userRegisteredIdx] ?? '') : '';

            // Skip empty emails
            if (empty($email)) {
                $this->stdout("[{$current}/{$totalRows}] ", Console::FG_GREY);
                $this->stdout("Skipped (empty email)\n", Console::FG_YELLOW);
                $skipped++;
                continue;
            }

            // Validate email format
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->stdout("[{$current}/{$totalRows}] ", Console::FG_GREY);
                $this->stdout("Error: {$email} - Invalid email format\n", Console::FG_RED);
                $errors++;
                continue;
            }

            // Check for existing user
            $existingUser = User::find()->email($email)->one();
            if ($existingUser) {
                $this->stdout("[{$current}/{$totalRows}] ", Console::FG_GREY);
                $this->stdout("Skipped (duplicate): {$email}\n", Console::FG_YELLOW);
                $skipped++;
                continue;
            }

            // Dry run - just report what would happen
            if ($this->dryRun) {
                $this->stdout("[{$current}/{$totalRows}] ", Console::FG_GREY);
                $this->stdout("Would import: {$email}", Console::FG_GREEN);
                if ($displayName) {
                    $this->stdout(" ({$displayName})");
                }
                $this->stdout("\n");
                $imported++;
                continue;
            }

            // Create new user
            $user = new User();
            $user->email = $email;
            $user->username = $email; // Craft uses email as username

            // Set full name if available
            if ($displayName) {
                $user->fullName = $displayName;
            } elseif ($userLogin) {
                // Fall back to user_login if no display name
                $user->fullName = $userLogin;
            }

            // Generate secure random password (user won't need to know it)
            $password = Craft::$app->getSecurity()->generateRandomString(16);
            $user->newPassword = $password;

            // Activate the user
            $user->active = true;
            $user->pending = false;

            // Save the user
            if (!Craft::$app->getElements()->saveElement($user)) {
                $this->stdout("[{$current}/{$totalRows}] ", Console::FG_GREY);
                $this->stdout("Error: {$email} - ", Console::FG_RED);
                $errorMessages = [];
                foreach ($user->getErrors() as $field => $fieldErrors) {
                    foreach ($fieldErrors as $error) {
                        $errorMessages[] = "{$field}: {$error}";
                    }
                }
                $this->stdout(implode(', ', $errorMessages) . "\n", Console::FG_RED);
                $errors++;
                continue;
            }

            // Assign to user group
            if ($group) {
                Craft::$app->getUsers()->assignUserToGroups($user->id, [$group->id]);
            }

            $this->stdout("[{$current}/{$totalRows}] ", Console::FG_GREY);
            $this->stdout("Imported: {$email}\n", Console::FG_GREEN);

            // Send password reset email if enabled
            if ($this->sendEmails) {
                try {
                    Craft::$app->getUsers()->sendPasswordResetEmail($user);
                    $this->stdout("  -> Password reset email sent\n", Console::FG_CYAN);
                } catch (\Throwable $e) {
                    $this->stdout("  -> Failed to send email: " . $e->getMessage() . "\n", Console::FG_YELLOW);
                }
            }

            $imported++;
        }

        fclose($handle);

        // Output summary
        $this->stdout("\n");
        $this->stdout("Summary\n", Console::FG_CYAN, Console::BOLD);
        $this->stdout("-------\n", Console::FG_CYAN);
        $this->stdout("Total rows: {$totalRows}\n");

        if ($this->dryRun) {
            $this->stdout("Would import: {$imported}\n", Console::FG_GREEN);
        } else {
            $this->stdout("Imported: {$imported}\n", Console::FG_GREEN);
        }

        $this->stdout("Skipped (duplicates/empty): {$skipped}\n", Console::FG_YELLOW);
        $this->stdout("Errors: {$errors}\n", $errors > 0 ? Console::FG_RED : Console::FG_GREEN);
        $this->stdout("\n");

        if ($this->dryRun) {
            $this->stdout("Dry run complete! Run without --dry-run to import users.\n", Console::FG_CYAN);
        } else {
            $this->stdout("Import complete!\n", Console::FG_GREEN);
        }

        return ExitCode::OK;
    }

    /**
     * Resend welcome + reset emails to users in a CSV (by user_email)
     *
     * Usage:
     * php craft custommodule/import/resend-welcome "c:\path\to\rza_users.csv"
     * php craft custommodule/import/resend-welcome "c:\path\to\rza_users.csv" --dry-run
     * php craft custommodule/import/resend-welcome "c:\path\to\rza_users.csv" --send-welcome=0 --send-reset=1
     *
     * @param string $file Path to CSV file with user_email column
     * @return int Exit code
     */
    public function actionResendWelcome(string $file): int
    {
        $this->stdout("\n");
        $this->stdout("Resend Welcome + Reset Emails\n", Console::FG_CYAN, Console::BOLD);
        $this->stdout("================================\n", Console::FG_CYAN);
        $this->stdout("File: {$file}\n");

        if (!file_exists($file)) {
            $this->stderr("Error: File not found: {$file}\n", Console::FG_RED);
            return ExitCode::DATAERR;
        }

        if (!is_readable($file)) {
            $this->stderr("Error: File is not readable: {$file}\n", Console::FG_RED);
            return ExitCode::DATAERR;
        }

        $handle = fopen($file, 'r');
        if ($handle === false) {
            $this->stderr("Error: Unable to open file: {$file}\n", Console::FG_RED);
            return ExitCode::DATAERR;
        }

        $headers = fgetcsv($handle);
        if ($headers === false || empty($headers)) {
            fclose($handle);
            $this->stderr("Error: Unable to read CSV headers\n", Console::FG_RED);
            return ExitCode::DATAERR;
        }

        $emailIdx = array_search('user_email', $headers);
        if ($emailIdx === false) {
            fclose($handle);
            $this->stderr("Error: Required column 'user_email' not found in CSV\n", Console::FG_RED);
            $this->stderr("Found columns: " . implode(', ', $headers) . "\n");
            return ExitCode::DATAERR;
        }

        // Count total rows first
        $totalRows = 0;
        while (fgetcsv($handle) !== false) {
            $totalRows++;
        }
        rewind($handle);
        fgetcsv($handle); // Skip header again

        $this->stdout("Rows found: {$totalRows}\n");
        $this->stdout("Send welcome: " . ($this->sendWelcome ? 'yes' : 'no') . "\n");
        $this->stdout("Send reset: " . ($this->sendReset ? 'yes' : 'no') . "\n");

        if ($this->dryRun) {
            $this->stdout("\n");
            $this->stdout("[DRY RUN MODE - No emails will be sent]\n", Console::FG_YELLOW, Console::BOLD);
        }

        $sentWelcome = 0;
        $sentReset = 0;
        $skipped = 0;
        $errors = 0;
        $current = 0;

        $siteName = Craft::$app->getSites()->getCurrentSite()->name ?? 'our platform';
        $supportEmail = Craft::$app->getSystemSettings()->getSetting('email', 'emailAddress');

        while (($row = fgetcsv($handle)) !== false) {
            $current++;
            $email = trim($row[$emailIdx] ?? '');

            if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->stdout("[{$current}/{$totalRows}] ", Console::FG_GREY);
                $this->stdout("Skipped (invalid email)\n", Console::FG_YELLOW);
                $skipped++;
                continue;
            }

            $user = User::find()->email($email)->one();
            if (!$user) {
                $this->stdout("[{$current}/{$totalRows}] ", Console::FG_GREY);
                $this->stdout("Skipped (not found): {$email}\n", Console::FG_YELLOW);
                $skipped++;
                continue;
            }

            if ($this->dryRun) {
                $this->stdout("[{$current}/{$totalRows}] ", Console::FG_GREY);
                $this->stdout("Would send to: {$email}\n", Console::FG_GREEN);
                continue;
            }

            if ($this->sendWelcome) {
                try {
                    $subject = "Welcome to New Farmer to Fridge Platform";
                    $year = date('Y');
                    $loginUrl = rtrim(Craft::$app->getSites()->getCurrentSite()->getBaseUrl(), '/') . '/login';
                    $supportEmailSafe =  'support@farmertofridge.com.au';

                    $bodyText = "Welcome to New Farmer to Fridge Platform!\n\nWeve moved to a new platform so you can shop faster and manage your orders more easily.\n\nA password reset email has just been sent to you. Please use it to set your password and sign in.\n\nDidnt receive the password reset email? Check your spam folder or contact us at {$supportEmailSafe}.\n\nLog in: {$loginUrl}\n\n{$year} Farmer to Fridge. All rights reserved.";

                    $bodyHtml = '<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Welcome to the New Farmer to Fridge Platform</title>
</head>
<body style="margin:0;background:#f5f7f9;font-family:Arial,Helvetica,sans-serif;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f5f7f9;padding:24px 0;">
    <tr>
      <td align="center">
        <table role="presentation" width="600" cellspacing="0" cellpadding="0" style="width:600px;max-width:100%;background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #e5e7eb;">
          <tr>
            <td style="background:#0f2f1c;padding:24px;">
              <img src="https://farmertofridge.com.au/webassets/f2f_logo_horizontal_white.svg" alt="Farmer to Fridge" height="36" style="display:block;border:0;">
            </td>
          </tr>
          <tr>
            <td style="padding:28px 28px 12px;color:#111827;">
              <h1 style="margin:0 0 10px;font-size:24px;line-height:1.3;">Welcome to New Farmer to Fridge Platform!</h1>
              <p style="margin:0 0 16px;color:#4b5563;font-size:15px;line-height:1.6;">
                Weve moved to a new platform so you can shop faster and manage your orders more easily.
              </p>
              <p style="margin:0 0 20px;color:#4b5563;font-size:15px;line-height:1.6;">
                A password reset email has just been sent to you. Please use it to set your password and sign in.
              </p>
              <p style="margin:0;color:#6b7280;font-size:13px;line-height:1.6;">
                Didnt receive the password reset email? Check your spam folder or contact us at support@farmertofridge.com.au.
              </p>
              <div style="margin:24px 0;">
                <a href="' . $loginUrl . '" style="display:inline-block;background:#16a34a;color:#ffffff;text-decoration:none;padding:12px 20px;border-radius:8px;font-weight:600;">
                  Log in to your account
                </a>
              </div>
            </td>
          </tr>
          <tr>
            <td style="padding:16px 28px 28px;color:#9ca3af;font-size:12px;">
              ' . $year . ' Farmer to Fridge. All rights reserved.
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>';

                    Craft::$app->getMailer()
                        ->compose()
                        ->setTo($email)
                        ->setSubject($subject)
                        ->setTextBody($bodyText)
                        ->setHtmlBody($bodyHtml)
                        ->send();
                    $sentWelcome++;
                } catch (\Throwable $e) {
                    $this->stdout("[{$current}/{$totalRows}] ", Console::FG_GREY);
                    $this->stdout("Welcome email failed: {$email} - {$e->getMessage()}\n", Console::FG_YELLOW);
                    $errors++;
                }
            }

            if ($this->sendReset) {
                try {
                    Craft::$app->getUsers()->sendPasswordResetEmail($user);
                    $sentReset++;
                } catch (\Throwable $e) {
                    $this->stdout("[{$current}/{$totalRows}] ", Console::FG_GREY);
                    $this->stdout("Reset email failed: {$email} - {$e->getMessage()}\n", Console::FG_YELLOW);
                    $errors++;
                }
            }
        }

        fclose($handle);

        $this->stdout("\nSummary\n", Console::FG_CYAN, Console::BOLD);
        $this->stdout("-------\n", Console::FG_CYAN);
        $this->stdout("Total rows: {$totalRows}\n");
        $this->stdout("Welcome sent: {$sentWelcome}\n", Console::FG_GREEN);
        $this->stdout("Reset sent: {$sentReset}\n", Console::FG_GREEN);
        $this->stdout("Skipped: {$skipped}\n", Console::FG_YELLOW);
        $this->stdout("Errors: {$errors}\n", $errors > 0 ? Console::FG_RED : Console::FG_GREEN);

        return ExitCode::OK;
    }
}
