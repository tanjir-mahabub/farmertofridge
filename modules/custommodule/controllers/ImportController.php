<?php

namespace modules\custommodule\controllers;

use Craft;
use craft\elements\User;
use craft\web\Controller;
use craft\web\UploadedFile;
use yii\web\Response;
use yii\web\ForbiddenHttpException;

/**
 * Web controller for importing WordPress users
 */
class ImportController extends Controller
{
     protected array|int|bool $allowAnonymous = ['wordpress-users'];
    public $enableCsrfValidation = false;
    /**
     * Require admin login for all actions
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        if ($action->id === 'wordpress-users') {
            return true;
        }

        // Require admin user
        $currentUser = Craft::$app->getUser()->getIdentity();
        if (!$currentUser || !$currentUser->admin) {
            throw new ForbiddenHttpException('Admin access required');
        }

        return true;
    }

    /**
     * Display the import form
     * URL: /actions/custommodule/import/wordpress-users
     */
    public function actionWordpressUsers(): Response
    {
        if (!Craft::$app->getRequest()->getIsPost()) {
            return $this->asJson([
                'success' => false,
                'error' => 'POST only.',
            ]);
        }

        return $this->processImport();
    }

    /**
     * Process the import
     */
    private function processImport(): Response
    {
        $request = Craft::$app->getRequest();
        $sendEmails = (bool) $request->getBodyParam('sendEmails', false);
        $dryRun = (bool) $request->getBodyParam('dryRun', false);
        $userGroupHandle = $request->getBodyParam('userGroup', 'members');

        // Check for uploaded file
        $uploadedFile = UploadedFile::getInstanceByName('csvFile');
        $filePath = $request->getBodyParam('filePath', '');

        $file = null;
        $tempFile = false;

        if ($uploadedFile && !$uploadedFile->getHasError()) {
            $file = $uploadedFile->tempName;
            $tempFile = true;
        } elseif (!empty($filePath) && file_exists($filePath)) {
            $file = $filePath;
        }

        if (!$file) {
            return $this->asJson([
                'success' => false,
                'error' => 'No file provided. Upload a CSV file or provide a file path.',
            ]);
        }

        // Process the import
        $result = $this->importFromCsv($file, $sendEmails, $dryRun, $userGroupHandle);

        // Return as JSON for AJAX or render HTML
        if ($request->getAcceptsJson()) {
            return $this->asJson($result);
        }

        $html = $this->renderImportForm($result);
        return $this->asRaw($html);
    }

    /**
     * Import users from CSV file
     */
    private function importFromCsv(string $file, bool $sendEmails, bool $dryRun, string $userGroupHandle): array
    {
        $result = [
            'success' => true,
            'dryRun' => $dryRun,
            'totalRows' => 0,
            'imported' => 0,
            'skipped' => 0,
            'errors' => 0,
            'details' => [],
        ];

        // Open CSV file
        $handle = fopen($file, 'r');
        if ($handle === false) {
            return [
                'success' => false,
                'error' => 'Unable to open file',
            ];
        }

        // Read header row
        $headers = fgetcsv($handle);
        if ($headers === false || empty($headers)) {
            fclose($handle);
            return [
                'success' => false,
                'error' => 'Unable to read CSV headers',
            ];
        }

        // Map headers to indices
        $emailIdx = array_search('user_email', $headers);
        $displayNameIdx = array_search('display_name', $headers);
        $userLoginIdx = array_search('user_login', $headers);

        if ($emailIdx === false) {
            fclose($handle);
            return [
                'success' => false,
                'error' => "Required column 'user_email' not found. Found: " . implode(', ', $headers),
            ];
        }

        // Get user group
        $group = null;
        if ($userGroupHandle) {
            $group = Craft::$app->getUserGroups()->getGroupByHandle($userGroupHandle);
        }

        // Count rows first
        $totalRows = 0;
        while (fgetcsv($handle) !== false) {
            $totalRows++;
        }
        rewind($handle);
        fgetcsv($handle); // Skip header

        $result['totalRows'] = $totalRows;

        // Process each row
        while (($row = fgetcsv($handle)) !== false) {
            $email = trim($row[$emailIdx] ?? '');
            $displayName = $displayNameIdx !== false ? trim($row[$displayNameIdx] ?? '') : '';
            $userLogin = $userLoginIdx !== false ? trim($row[$userLoginIdx] ?? '') : '';

            // Skip empty emails
            if (empty($email)) {
                $result['skipped']++;
                $result['details'][] = ['status' => 'skipped', 'email' => '(empty)', 'reason' => 'Empty email'];
                continue;
            }

            // Validate email format
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $result['errors']++;
                $result['details'][] = ['status' => 'error', 'email' => $email, 'reason' => 'Invalid email format'];
                continue;
            }

            // Check for existing user
            $existingUser = User::find()->email($email)->one();
            if ($existingUser) {
                $result['skipped']++;
                $result['details'][] = ['status' => 'skipped', 'email' => $email, 'reason' => 'Already exists'];
                continue;
            }

            // Dry run - just report
            if ($dryRun) {
                $result['imported']++;
                $result['details'][] = ['status' => 'would_import', 'email' => $email, 'name' => $displayName ?: $userLogin];
                continue;
            }

            // Create new user
            $user = new User();
            $user->email = $email;
            $user->username = $email;

            if ($displayName) {
                $user->fullName = $displayName;
            } elseif ($userLogin) {
                $user->fullName = $userLogin;
            }

            // Generate secure password
            $password = Craft::$app->getSecurity()->generateRandomString(16);
            $user->newPassword = $password;
            $user->active = true;
            $user->pending = false;

            // Save user
            if (!Craft::$app->getElements()->saveElement($user)) {
                $result['errors']++;
                $errorMessages = [];
                foreach ($user->getErrors() as $field => $fieldErrors) {
                    foreach ($fieldErrors as $error) {
                        $errorMessages[] = "{$field}: {$error}";
                    }
                }
                $result['details'][] = ['status' => 'error', 'email' => $email, 'reason' => implode(', ', $errorMessages)];
                continue;
            }

            // Assign to user group
            if ($group) {
                Craft::$app->getUsers()->assignUserToGroups($user->id, [$group->id]);
            }

            // Send password reset email
            $emailSent = false;
            if ($sendEmails) {
                try {
                    Craft::$app->getUsers()->sendPasswordResetEmail($user);
                    $emailSent = true;
                } catch (\Throwable $e) {
                    // Log but don't fail the import
                    Craft::warning("Failed to send password reset email to {$email}: " . $e->getMessage(), __METHOD__);
                }
            }

            $result['imported']++;
            $result['details'][] = [
                'status' => 'imported',
                'email' => $email,
                'name' => $user->fullName,
                'emailSent' => $emailSent,
            ];
        }

        fclose($handle);

        return $result;
    }

    /**
     * Render the import form HTML
     */
    private function renderImportForm(?array $result = null): string
    {
        $csrfToken = Craft::$app->getRequest()->getCsrfToken();
        $csrfName = Craft::$app->getConfig()->getGeneral()->csrfTokenName;

        $resultHtml = '';
        if ($result !== null) {
            if (!$result['success']) {
                $resultHtml = '<div style="background:#fee;padding:15px;border-radius:5px;margin-bottom:20px;border:1px solid #c00;">
                    <strong>Error:</strong> ' . htmlspecialchars($result['error'] ?? 'Unknown error') . '
                </div>';
            } else {
                $mode = $result['dryRun'] ? 'Dry Run' : 'Import';
                $resultHtml = '<div style="background:#efe;padding:15px;border-radius:5px;margin-bottom:20px;border:1px solid #0a0;">
                    <h3 style="margin-top:0;">' . $mode . ' Complete</h3>
                    <p><strong>Total Rows:</strong> ' . $result['totalRows'] . '</p>
                    <p style="color:green;"><strong>' . ($result['dryRun'] ? 'Would Import' : 'Imported') . ':</strong> ' . $result['imported'] . '</p>
                    <p style="color:orange;"><strong>Skipped:</strong> ' . $result['skipped'] . '</p>
                    <p style="color:red;"><strong>Errors:</strong> ' . $result['errors'] . '</p>
                </div>';

                if (!empty($result['details'])) {
                    $resultHtml .= '<details style="margin-bottom:20px;">
                        <summary style="cursor:pointer;font-weight:bold;">View Details (' . count($result['details']) . ' rows)</summary>
                        <table style="width:100%;border-collapse:collapse;margin-top:10px;">
                            <tr style="background:#eee;"><th style="padding:8px;text-align:left;border:1px solid #ccc;">Status</th><th style="padding:8px;text-align:left;border:1px solid #ccc;">Email</th><th style="padding:8px;text-align:left;border:1px solid #ccc;">Details</th></tr>';
                    foreach ($result['details'] as $detail) {
                        $statusColor = match($detail['status']) {
                            'imported', 'would_import' => 'green',
                            'skipped' => 'orange',
                            default => 'red',
                        };
                        $info = $detail['reason'] ?? $detail['name'] ?? '';
                        if (isset($detail['emailSent']) && $detail['emailSent']) {
                            $info .= ' (email sent)';
                        }
                        $resultHtml .= '<tr>
                            <td style="padding:8px;border:1px solid #ccc;color:' . $statusColor . ';">' . htmlspecialchars($detail['status']) . '</td>
                            <td style="padding:8px;border:1px solid #ccc;">' . htmlspecialchars($detail['email']) . '</td>
                            <td style="padding:8px;border:1px solid #ccc;">' . htmlspecialchars($info) . '</td>
                        </tr>';
                    }
                    $resultHtml .= '</table></details>';
                }
            }
        }

        return '<!DOCTYPE html>
<html>
<head>
    <title>WordPress User Import</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; max-width: 800px; margin: 50px auto; padding: 20px; }
        h1 { color: #333; }
        form { background: #f9f9f9; padding: 20px; border-radius: 8px; border: 1px solid #ddd; }
        label { display: block; margin-bottom: 15px; }
        label span { display: block; font-weight: bold; margin-bottom: 5px; }
        input[type="file"], input[type="text"], select { width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box; }
        .checkbox-label { display: flex; align-items: center; gap: 10px; }
        .checkbox-label input { width: auto; }
        button { background: #0066cc; color: white; padding: 12px 24px; border: none; border-radius: 4px; cursor: pointer; font-size: 16px; margin-right: 10px; }
        button:hover { background: #0055aa; }
        button.secondary { background: #666; }
        button.secondary:hover { background: #555; }
        .divider { text-align: center; margin: 15px 0; color: #999; }
        .note { background: #fff3cd; padding: 10px; border-radius: 4px; margin-bottom: 15px; font-size: 14px; }
    </style>
</head>
<body>
    <h1>WordPress User Import</h1>

    ' . $resultHtml . '

    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="' . $csrfName . '" value="' . $csrfToken . '">

        <div class="note">
            <strong>CSV Requirements:</strong> Must have <code>user_email</code> column. Optional: <code>display_name</code>, <code>user_login</code>
        </div>

        <label>
            <span>Upload CSV File</span>
            <input type="file" name="csvFile" accept=".csv">
        </label>

        <div class="divider">- OR -</div>

        <label>
            <span>Server File Path</span>
            <input type="text" name="filePath" placeholder="e.g., /var/www/storage/imports/users.csv">
        </label>

        <label>
            <span>User Group</span>
            <select name="userGroup">
                <option value="members">members</option>
                <option value="customers">customers</option>
                <option value="">No group</option>
            </select>
        </label>

        <label class="checkbox-label">
            <input type="checkbox" name="sendEmails" value="1">
            <span>Send password reset emails to imported users</span>
        </label>

        <label class="checkbox-label">
            <input type="checkbox" name="dryRun" value="1" checked>
            <span>Dry run (preview only, no users created)</span>
        </label>

        <div style="margin-top: 20px;">
            <button type="submit">Import Users</button>
        </div>
    </form>
</body>
</html>';
    }
}
