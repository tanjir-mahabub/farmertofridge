<?php

namespace modules\custommodule\controllers;

use Craft;
use craft\commerce\elements\Order;
use craft\commerce\elements\Product;
use craft\db\Query;
use craft\elements\MatrixBlock;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\web\Controller;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\RequestException;
use modules\custommodule\jobs\TrackingBecool;
use modules\custommodule\jobs\AbandonedCartBrevo;
use yii\db\Expression;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;
use craft\elements\User;
use craft\elements\Address;
use craft\commerce\Plugin as Commerce;
use craft\commerce\models\Transaction as CommerceTransaction;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\helpers\App;
use craft\elements\Entry;
use craft\helpers\UrlHelper;
use GuzzleHttp\Client;
use craft\commerce\elements\Variant;
use yii\db\Transaction;


class ApiController extends Controller
{
    // Allow public access to login/register
    protected array|int|bool $allowAnonymous = ['login', 'register','resend-verification','verify-email','tracking-by-email','handle-delivery-webhook', 'get-unread-notification','mark-notifications-read',  'save-push-token','delivery-receive-issue','get-mobile-app-banners','set-default-address','create-ticket','get-tickets-by-user','send-ticket-message', 'get-ticket-messages','create-becool-webhook','start-tracking-job','start-abandoned-cart-job','farmer-product','group-add-ons','callback','zone-toggle','zone-toggle-bulk','ticket-status','shipping-method','active-order-by-email','pod','received-confirmation','shipping-quote','cart-shipping-quote','mark-order-paid','backfill-order-list'];

    // ✅ Disable CSRF validation
    public $enableCsrfValidation = false;


   public function actionStartTrackingJob()
    {
        $jobId = Craft::$app->queue->push(new TrackingBecool([
            'message' => 'Initial run',
        ]));

        return $this->asJson([
            'ok' => true,
            'jobId' => $jobId,
        ]);
    }

    /**
     * Start Abandoned Cart Brevo Automation Job
     */
    public function actionStartAbandonedCartJob()
    {
        // Get optional hours parameter (default 2 hours)
        $hours = (int) Craft::$app->request->getParam('hours', 2);
        $hours = max(1, min(72, $hours)); // Clamp between 1-72 hours
        
        $jobId = Craft::$app->queue->push(new AbandonedCartBrevo([
            'message' => 'Manual start - Abandoned Cart Automation',
            'hours' => $hours,
        ]));

        return $this->asJson([
            'ok' => true,
            'jobId' => $jobId,
            'message' => "Abandoned cart job started (checking carts older than {$hours} hours)",
            'hours' => $hours,
        ]);
    }
public function actionLogin(): Response
{
   
    $this->requirePostRequest();
    $request = Craft::$app->getRequest();

    $loginName = $request->getBodyParam('loginName');
    $password = $request->getBodyParam('password');

    $user = Craft::$app->getUsers()->getUserByUsernameOrEmail($loginName);
    if (!$user) {
        return $this->asJson([
            'success' => false,
            'error' => 'No account found for this email.',
            'user_not_found' => true,
        ]);
    }

    if ($user->pending) {
        // Auto-resend activation email so they don't have to click resend manually
        try {
            $this->sendStyledActivationEmail($user);
        } catch (\Throwable $e) {
            Craft::warning('Could not resend activation email on login attempt: ' . $e->getMessage(), __METHOD__);
        }

        return $this->asJson([
            'success' => false,
            'error' => 'Your account is not activated yet. We\'ve resent the activation email — please check your inbox.',
            'user_not_verified' => true,
        ]);
    }

    // Check password
    if (!Craft::$app->getSecurity()->validatePassword($password, $user->password)) {
        return $this->asJson([
            'success' => false,
            'error' => 'Password is incorrect.',
            'user_not_found' => false,
        ]);
    }

    // Attempt login
   if (Craft::$app->getUser()->login($user)) {
        // Get profile image URL if exists
        $profileImageUrl = null;
        if ($user->photo) {
            $profileImageUrl = $user->photo->getUrl();
        }

        return $this->asJson([
            'success' => true,
            'userId' => $user->id,
            'email' => $user->email,
            'username' => $user->username,
            'profile_img' => $profileImageUrl
        ]);
    }


    return $this->asJson([
        'success' => false,
        'error' => 'Login failed unexpectedly.',
    ]);
}

public function actionRegister(): Response
{
    $this->requireAcceptsJson();
    $this->requirePostRequest();

    $data = Craft::$app->getRequest()->getBodyParams();

    $fullName = $data['fullName'] ?? null;
    $email = $data['email'] ?? null;
    $password = $data['password'] ?? null;
    $addressData = $data['address'] ?? [];

    // Validate required fields
    if (!$email || !$password) {
        return $this->asJson([
            'success' => false,
            'error' => 'Email and password are required.',
        ]);
    }

    // Check if email already exists
    $existingUser = Craft::$app->users->getUserByUsernameOrEmail($email);
    if ($existingUser) {
        if ($existingUser->pending) {
            return $this->asJson([
                'success' => false,
                'errorType' => 'pending_account',
                'error' => 'This email has an account pending activation.',
            ]);
        }
        return $this->asJson([
            'success' => false,
            'error' => 'Email already registered.',
        ]);
    }

    // Create user (pending until verification)
    $user = new User();
    $user->username = $email;
    $user->email = $email;
    $user->fullName = $fullName;
    $user->newPassword = $password;
    $user->pending = true;

    if (!Craft::$app->elements->saveElement($user)) {
        return $this->asJson([
            'success' => false,
            'error' => 'Failed to create user.',
            'details' => $user->getErrors(),
        ]);
    }

    // Create Address
    $address = new Address();
    $address->title = $addressData['label'] ?? 'Primary';
    $address->addressLine1 = $addressData['address1'] ?? '';
    $address->locality = $addressData['city'] ?? '';
    $address->postalCode = $addressData['zip'] ?? '';
    $address->administrativeArea = $addressData['state'] ?? '';
    $address->countryCode = $addressData['country'] ?? 'AU';
    $address->ownerId = $user->id;
    $address->user_id = $user->id; // Explicitly set user_id for logged-in user

    if (!Craft::$app->elements->saveElement($address)) {
        return $this->asJson([
            'success' => false,
            'error' => 'Failed to save address.',
            'details' => $address->getErrors(),
        ]);
    }

    // Send styled activation email
    try {
        $this->sendStyledActivationEmail($user);

        return $this->asJson([
            'success' => true,
            'message' => 'Activation email sent',
            'userId' => $user->id,
        ]);

    } catch (\Exception $e) {
        Craft::error('Failed to send activation email: ' . $e->getMessage(), __METHOD__);
        return $this->asJson([
            'success' => false,
            'error' => 'Registration completed but failed to send activation email.',
            'details' => $e->getMessage(),
        ]);
    }
}


public function actionResendVerification(): Response
{
    $this->requireAcceptsJson();
    $this->requirePostRequest();

    $email = Craft::$app->getRequest()->getRequiredBodyParam('email');
    $user = Craft::$app->users->getUserByUsernameOrEmail($email);

    if (!$user) {
        return $this->asJson([
            'success' => false,
            'error' => 'No user found with this email address.',
        ]);
    }

    if (!$user->pending) {
        return $this->asJson([
            'success' => false,
            'error' => 'This account is already verified.',
        ]);
    }

    // Resend styled activation email
    try {
        $this->sendStyledActivationEmail($user);

        return $this->asJson([
            'success' => true,
            'message' => 'Activation email resent.',
        ]);

    } catch (\Throwable $e) {
        Craft::error('Resend activation failed: ' . $e->getMessage(), __METHOD__);
        return $this->asJson([
            'success' => false,
            'error' => 'Could not send activation email.',
        ]);
    }
}



public function actionVerifyEmail(): Response
{
    $this->requireAcceptsJson();
    $this->requirePostRequest();

    $code = Craft::$app->getRequest()->getRequiredBodyParam('code');

    // Find by your custom column
    $row = (new Query())
        ->select(['id', 'verificationCodeIssuedDateApp'])
        ->from('{{%users}}')
        ->where(['verificationCodeApp' => $code])
        ->one();

    if (!$row) {
        return $this->asJson(['success' => false, 'error' => 'Invalid verification code.']);
    }

    // 30‑minute expiry
    $issuedAt = new \DateTime($row['verificationCodeIssuedDateApp']);
    if ($issuedAt < new \DateTime('-15 minutes')) {
        return $this->asJson(['success' => false, 'error' => 'Verification code has expired.']);
    }

    $user = Craft::$app->users->getUserById($row['id']);
    if (!$user) {
        return $this->asJson(['success' => false, 'error' => 'User not found.']);
    }
  // Activate the user
    if (!Craft::$app->users->activateUser($user)) {
        return $this->asJson([
            'success' => false,
            'error' => 'Could not activate user.',
            'details' => $user->getErrors(),
        ]);
    }

   
    $groupHandle = 'members';
    $group = Craft::$app->getUserGroups()->getGroupByHandle($groupHandle);
    if (!$group) {
        return $this->asJson([
            'success' => false,
            'error' => "User group '{$groupHandle}' not found.",
        ]);
    }
    Craft::$app->getUsers()->assignUserToGroups($user->id, [$group->id]);

    // Clear verification fields
    Craft::$app->db->createCommand()
        ->update('{{%users}}', [
            'verificationCodeApp' => null,
            'verificationCodeIssuedDateApp' => null,
        ], ['id' => $user->id])
        ->execute();

    // ✅ Proper way to activate
    if (!Craft::$app->users->activateUser($user)) {
        return $this->asJson([
            'success' => false,
            'error' => 'Could not activate user.',
            'details' => $user->getErrors(),
        ]);
    }

    // Clear your custom columns
    Craft::$app->db->createCommand()
        ->update('{{%users}}', [
            'verificationCodeApp' => null,
            'verificationCodeIssuedDateApp' => null,
        ], ['id' => $user->id])
        ->execute();

    return $this->asJson([
        'success' => true,
        'message' => 'Account verified successfully!',
    ]);
}

public function actionDeliveryReceiveIssue(): Response
{
    $this->requirePostRequest();
    $request = Craft::$app->getRequest();

    $orderId = $request->getBodyParam('orderId');
    $userId = $request->getBodyParam('user_id');
    $message = $request->getBodyParam('message');
    $image = \craft\web\UploadedFile::getInstanceByName('image');
    $type = $request->getBodyParam('type');
    
    if (empty($orderId) || empty($userId) || empty($message) || empty($type)) {
        return $this->asJson([
            'success' => false,
            'error' => 'orderId, user_id, and message are required'
        ]);
    }

    try {
        $imagePath = null;

        if ($image) {
            $assetsService = Craft::$app->getAssets();
            $volume = Craft::$app->getVolumes()->getVolumeByHandle('images');

            if (!$volume) {
                throw new \Exception('Asset volume "images" not found');
            }

            $rootFolder = $assetsService->getRootFolderByVolumeId($volume->id);
            $folder = $assetsService->findFolder([
                'name' => 'issue-attachments',
                'parentId' => $rootFolder->id,
                'volumeId' => $volume->id
            ]);

            if (!$folder) {
                $folder = $assetsService->ensureFolderByFullPathAndVolume('issue-attachments', $volume);
                if (!$folder) {
                    throw new \Exception("Could not create folder 'issue-attachments'");
                }
            }

            $asset = new \craft\elements\Asset();
            $asset->tempFilePath = $image->tempName;
            $asset->filename = $image->name;
            $asset->newFolderId = $folder->id;
            $asset->volumeId = $volume->id;
            $asset->avoidFilenameConflicts = true;
            $asset->setScenario(\craft\elements\Asset::SCENARIO_CREATE);

            if (!Craft::$app->getElements()->saveElement($asset)) {
                throw new \Exception('Failed to save image: ' . json_encode($asset->getErrors()));
            }

            $imagePath = $asset->getUrl();
        }

        // Save record
        Craft::$app->db->createCommand()
            ->insert('{{%delivery_issues}}', [
                'order_id' => $orderId,
                'user_id' => $userId,
                'message' => $message,
                'image_path' => $imagePath,
                'date_created' => new \yii\db\Expression('NOW()'),
                'status' => 'pending',
                'type' => $type
            ])
            ->execute();

        // Get user info
        $user = (new \craft\db\Query())
            ->select(['id', 'fullName', 'username', 'email'])
            ->from('{{%users}}')
            ->where(['id' => $userId])
            ->one();

        if (!$user) {
            throw new \Exception("User with ID {$userId} not found");
        }

        // Send email
        $mailer = Craft::$app->getMailer();


        $recipients = [
            'nenad.halfacow@gmail.com' => 'Webmaster',
            'customersupport@farmertofridge.com.au' => 'Customer Support'
        ];

        // Prepare template variables
        $templateVars = [
            'orderId' => $orderId,
            'user' => $user,
            'message' => $message,
            'imagePath' => $imagePath,
            'type' => $type,
            'date' => new \DateTime()
        ];

        try {
            $emailMessage = $mailer->compose()
                ->setTo($recipients)
                ->setSubject("New Delivery Issue Reported - Order #{$orderId}")
                ->setHtmlBody(Craft::$app->getView()->renderTemplate('_email/delivery_issue', $templateVars));
            
            // Send the email
            if (!$emailMessage->send()) {
                Craft::error("Failed to send delivery issue email for order #{$orderId}", __METHOD__);
                // Handle email sending failure (log, notify admin, etc.)
            }
        } catch (\Exception $e) {
            Craft::error("Email sending error for order #{$orderId}: " . $e->getMessage(), __METHOD__);
            // Handle exception appropriately
        }
        if (!$emailMessage->send()) {
            Craft::error('Failed to send delivery issue notification email', __METHOD__);
        }

        return $this->asJson([
            'success' => true,
            'message' => 'Issue reported successfully',
            'imagePath' => $imagePath,
        ]);

    } catch (\Exception $e) {
        Craft::error('Failed to report delivery issue: ' . $e->getMessage(), __METHOD__);
        return $this->asJson([
            'success' => false,
            'error' => 'Failed to report issue',
            'details' => $e->getMessage()
        ]);
    }
}

public function actionHandleDeliveryWebhook(): Response
{
    // dd('hello');
    $request = Craft::$app->getRequest();
    $rawBody = $request->getRawBody();
    $signatureHeader = $request->getHeaders()->get('X-Signature');
    $secret = App::env('BECOOL_WEBHOOK');

    // Log raw payload for auditing
    // Craft::info('Webhook received: ' . $rawBody, __METHOD__);

    // // Validate HMAC signature
    // $expectedSignature = hash_hmac('sha256', $rawBody, $secret);
    // if (!hash_equals($expectedSignature, $signatureHeader)) {
    //     Craft::error('Invalid webhook signature. Expected: ' . $expectedSignature . ' | Got: ' . $signatureHeader, __METHOD__);
    //     return Craft::$app->getResponse()->setStatusCode(403);
    // }


    $data = json_decode($rawBody, true);
    // dd($data);
    // Validate JSON structure
    if (!$data || !isset($data['type'])) {
        Craft::error('Invalid webhook payload: ' . $rawBody, __METHOD__);
        return Craft::$app->getResponse()->setStatusCode(400);
    }

    $userInfo = $this->findTheUserFromWebhook($data);
   
    if (!$userInfo) {
        Craft::error('User not found for tracking: ' . ($data['payload']['tracking'] ?? 'N/A'), __METHOD__);
        return Craft::$app->getResponse()->setStatusCode(400);
    }

    try {
          $this->handleBecoolDataSendNotificationAgainstUser($data, $userInfo['user_id'], $userInfo['order_number']);
      Craft::info('Webhook handled successfully for user ID: ' . $userInfo['user_id'], __METHOD__);
    } catch (\Throwable $e) {
        Craft::error('Error handling webhook: ' . $e->getMessage(), __METHOD__);
        return Craft::$app->getResponse()->setStatusCode(500);
    }

    // Return 204 No Content
    return Craft::$app->getResponse()->setStatusCode(204);
}
private function findTheUserFromWebhook(array $data): ?array
{
    $payload = $data['payload'] ?? [];
    $trackingCode = $payload['tracking'] ?? null;

    if (!$trackingCode) {
        return null;
    }

    // First find the order by tracking code
    $order = (new \craft\db\Query())
        ->select(['o.billing_email', 'o.id', 'o.order_number'])
        ->from('{{%hc_wc_orderlists}} o')
        ->where(['o.tracking_code' => $trackingCode])
        ->one();

    if (!$order || empty($order['billing_email'])) {
        return null;
    }

    // Then find the user by email
    $userId = (new \craft\db\Query())
        ->select(['id'])
        ->from('{{%users}}')
        ->where(['email' => $order['billing_email']])
        ->scalar();

    return $userId ? [
        'user_id' => (int)$userId,
        'order_number' => $order['order_number']
    ] : null;
}
public function handleBecoolDataSendNotificationAgainstUser(array $data, $userId, $orderNumber): Response 
{
    $payload = $data['payload'] ?? [];
    $type = $data['type'] ?? 'unknown';

    // First save the notification to database
    $dbResponse = Craft::$app->db->createCommand()
        ->insert('{{%user_becool_notification}}', [
            'user_id' => $userId,
            'data' => json_encode($payload),
            'is_read' => 0,
            'date_created' => (new \DateTime())->format('Y-m-d H:i:s'),
            'date_updated' => (new \DateTime())->format('Y-m-d H:i:s'),
        ])
        ->execute();

    // Get all device tokens for the user
    $deviceTokens = (new \craft\db\Query())
        ->select(['expoToken', 'platform'])
        ->from('{{%app_device_token}}')
        ->where(['userId' => $userId])
        ->all();

    // Only proceed if user has registered devices
    if (empty($deviceTokens)) {
        return $this->asJson(['success' => true, 'db_insert' => $dbResponse]);
    }

    // Prepare notifications for each device
    $notificationResults = [];
    $client = new \GuzzleHttp\Client();
    
    foreach ($deviceTokens as $device) {
        $notification = $this->prepareNotification($type, $payload, $device['expoToken'], $orderNumber);
        
        if ($notification) {
            try {
                $expoResponse = $client->post('https://exp.host/--/api/v2/push/send', [
                    'headers' => [
                        'Content-Type' => 'application/json',
                        'Accept' => 'application/json',
                        'Accept-Encoding' => 'gzip, deflate',
                    ],
                    'json' => $notification,
                    'timeout' => 10 // Set timeout to 10 seconds
                ]);

                $responseData = json_decode($expoResponse->getBody(), true);
                
                if (isset($responseData['data']['status']) && $responseData['data']['status'] === 'ok') {
                    $notificationResults[] = [
                        'expoToken' => $device['expoToken'],
                        'status' => 'success',
                        'platform' => $device['platform']
                    ];
                    Craft::info("Sent push notification for {$type} to user {$userId} (device: {$device['expoToken']})", __METHOD__);
                } else {
                    $notificationResults[] = [
                        'expoToken' => $device['expoToken'],
                        'status' => 'failed',
                        'error' => $responseData['data']['message'] ?? 'Unknown Expo error',
                        'platform' => $device['platform']
                    ];
                    Craft::error("Push notification failed for user {$userId} (device: {$device['expoToken']}): " . 
                                ($responseData['data']['message'] ?? 'Unknown error'), __METHOD__);
                }
            } catch (\Exception $e) {
                $notificationResults[] = [
                    'expoToken' => $device['expoToken'],
                    'status' => 'failed',
                    'error' => $e->getMessage(),
                    'platform' => $device['platform']
                ];
                Craft::error("Push notification failed for user {$userId} (device: {$device['expoToken']}): " . $e->getMessage(), __METHOD__);
                
                // Optionally: Remove invalid tokens from database
                if (strpos($e->getMessage(), 'DeviceNotRegistered') !== false) {
                    Craft::$app->db->createCommand()
                        ->delete('{{%app_device_token}}', ['expoToken' => $device['expoToken']])
                        ->execute();
                }
            }
        }
    }

    return $this->asJson([
        'success' => true,
        'db_insert' => $dbResponse,
        'notifications_sent' => count(array_filter($notificationResults, fn($r) => $r['status'] === 'success')),
        'notification_results' => $notificationResults
    ]);
}

private function prepareNotification(string $type, array $payload, string $pushToken, string $orderNumber): ?array
{
    // Common fields (safe defaults)
    $tracking = $payload['tracking'] ?? '';
    $invoice  = $payload['invoice']  ?? '';
    $ticket   = $payload['ticket']   ?? '';

    $base = [
        'to'   => $pushToken,
        'data' => [
            'screen'   => $type === 'delivery_completed' ? '/delivery-alert' : '/my-deliveries',
            'type'     => $type,
            'orderId'  => $orderNumber,
            'tracking' => $tracking,
            'invoice'  => $invoice,
            'ticket'   => $ticket,
        ],
        'priority' => "high",
        'sound'=> "moo2.wav",
        'channelId' => "moo_v6"
    ];

    switch ($type) {
        case 'delivery_created': {
            $date  = $payload['date'] ?? '';
            $start = $payload['time_window_start'] ?? '';
            $end   = $payload['time_window_end'] ?? '';
            return array_merge($base, [
                'title' => '📅 Delivery Scheduled',
                'body'  => "We’ll arrive {$date} between {$start}–{$end}.",
                'data'  => array_merge($base['data'], [
                    'date'      => $date,
                    'window'    => "{$start}–{$end}",
                    'region'    => $payload['region_name']  ?? null,
                    'zone'      => $payload['zone_name']    ?? null,
                    'service'   => $payload['service_name'] ?? null,
                ]),
            ]);
        }

        case 'delivery_deleted': {
            return array_merge($base, [
                'title' => '❌ Delivery Cancelled',
                'body'  => 'Your upcoming delivery has been cancelled.',
                'data'  => $base['data'],
            ]);
        }

        case 'delivery_exception': {
            $status = $payload['status'] ?? '';
            $time   = $payload['time']   ?? '';
            $reason = $payload['reason_code'] ?? 'unknown';
            return array_merge($base, [
                'title' => '⚠️ Delivery Issue',
                'body'  => "There was an issue ({$status}) at {$time}.",
                'data'  => array_merge($base['data'], [
                    'status' => $status,
                    'time'   => $time,
                    'reason' => $reason,
                ]),
            ]);
        }

        case 'delivery_scheduled': {
            $date = $payload['date'] ?? '';
            $eta  = $payload['eta']  ?? '';
            return array_merge($base, [
                'title' => '⏳ Delivery Coming Soon',
                'body'  => "Estimated arrival: {$eta}.",
                'data'  => array_merge($base['data'], [
                    'date' => $date,
                    'eta'  => $eta,
                ]),
            ]);
        }

        case 'delivery_rescheduled': {
            $date  = $payload['date'] ?? '';
            $start = $payload['time_window_start'] ?? '';
            $end   = $payload['time_window_end'] ?? '';
            return array_merge($base, [
                'title' => '🔁 New Delivery Time',
                'body'  => "New window on {$date}: {$start}–{$end}.",
                'data'  => array_merge($base['data'], [
                    'date'       => $date,
                    'new_window' => "{$start}–{$end}",
                ]),
            ]);
        }

        case 'delivery_redirected': {
            $street1 = $payload['street1'] ?? '';
            $street2 = $payload['street2'] ?? '';
            $suburb  = $payload['suburb']  ?? '';
            $state   = $payload['state']   ?? '';
            $postcode= $payload['postcode']?? '';
            $address = trim($street1 . ($street2 ? ", {$street2}" : '') . ", {$suburb} {$state} {$postcode}");
            return array_merge($base, [
                'title' => '📍 Delivery Address Updated',
                'body'  => "We’ll deliver to {$address}.",
                'data'  => array_merge($base['data'], [
                    'name'    => $payload['name'] ?? '',
                    'address' => $address,
                    'zone'    => $payload['zone_name'] ?? null,
                ]),
            ]);
        }

        case 'delivery_completed': {
            $time   = $payload['time'] ?? '';
            $signed = $payload['signed_by'] ?? 'recipient';
            return array_merge($base, [
                'title' => '✅ Delivered',
                'body'  => "Delivered at {$time}. Signed by {$signed}.",
                'data'  => array_merge($base['data'], [
                    'time'      => $time,
                    'signed_by' => $signed,
                    'lat'       => $payload['latitude']  ?? null,
                    'lng'       => $payload['longitude'] ?? null,
                ]),
            ]);
        }

        case 'out_for_delivery': {
            $time  = $payload['time'] ?? '';
            return array_merge($base, [
                'title' => '🚚 Out for Delivery',
                'body'  => 'Driver is on the way.',
                'data'  => array_merge($base['data'], [
                    'time'       => $time,
                    'box_serial' => $payload['box_serial'] ?? '',
                    'depot'      => $payload['depot'] ?? '',
                ]),
            ]);
        }

        default:
            Craft::warning("No notification handler for type: {$type}", __METHOD__);
            return null;
    }
}

public function actionSavePushToken(): Response
{
    $this->requirePostRequest();
    $request = Craft::$app->getRequest();

    // Get the raw JSON body
    $jsonPayload = $request->getRawBody();
    $data = json_decode($jsonPayload, true);

    // Check if JSON parsing was successful
    if (json_last_error() !== JSON_ERROR_NONE) {
        return $this->asJson([
            'success' => false,
            'error' => 'Invalid JSON payload'
        ]);
    }

    $userId = $data['user_id'] ?? null;
    $expoToken = $data['expoToken'] ?? null;
    $deviceToken = $data['deviceToken'] ?? null;
    $installationId = $data['installationId'] ?? null;

    // Required fields validation
    $requiredFields = ['user_id', 'expoToken', 'deviceToken', 'installationId', 'platform'];
    $missingFields = [];
    
    foreach ($requiredFields as $field) {
        if (empty($data[$field])) {
            $missingFields[] = $field;
        }
    }

    if (!empty($missingFields)) {
        return $this->asJson([
            'success' => false,
            'error' => 'Missing required fields',
            'missingFields' => $missingFields
        ]);
    }

    try {
        // Verify user exists
        $userExists = (new \craft\db\Query())
            ->from('{{%users}}')
            ->where(['id' => $userId])
            ->exists();

        if (!$userExists) {
            return $this->asJson([
                'success' => false,
                'error' => 'User not found'
            ]);
        }

        // Check if this installation already exists
        $existingToken = (new \craft\db\Query())
            ->from('{{%app_device_token}}')
            ->where(['installationId' => $installationId])
            ->one();

        if ($existingToken) {
            // Update existing record
            $affectedRows = Craft::$app->db->createCommand()
                ->update('{{%app_device_token}}', [
                    'deviceToken' => $deviceToken,
                    'deviceTokenType' => $data['deviceTokenType'] ?? null,
                    'expoToken' => $expoToken,
                    'modelName' => $data['modelName'] ?? null,
                    'osVersion' => $data['osVersion'] ?? null,
                    'platform' => $data['platform'],
                    'dateUpdated' => new \yii\db\Expression('NOW()'),
                ], ['installationId' => $installationId])
                ->execute();
        } else {
            // Insert new record
            $affectedRows = Craft::$app->db->createCommand()
                ->insert('{{%app_device_token}}', [
                    'userId' => $userId,
                    'deviceToken' => $deviceToken,
                    'deviceTokenType' => $data['deviceTokenType'] ?? null,
                    'expoToken' => $expoToken,
                    'installationId' => $installationId,
                    'modelName' => $data['modelName'] ?? null,
                    'osVersion' => $data['osVersion'] ?? null,
                    'platform' => $data['platform'],
                    'dateCreated' => new \yii\db\Expression('NOW()'),
                    'dateUpdated' => new \yii\db\Expression('NOW()'),
                ])
                ->execute();
        }

        return $this->asJson([
            'success' => true,
            'message' => 'Device token saved successfully',
            'action' => $existingToken ? 'updated' : 'created'
        ]);

    } catch (\Exception $e) {
        Craft::error('Device token save failed: ' . $e->getMessage(), __METHOD__);
        return $this->asJson([
            'success' => false,
            'error' => 'Server error while saving device token',
            'details' => $e->getMessage()
        ]);
    }
}
public function actionCreateTicket()
{
    $this->requirePostRequest();
    $request = Craft::$app->getRequest();

    // required fields check
    foreach (['description', 'user_id'] as $field) {
        if (!$request->getParam($field)) {
            return $this->asJson(['success' => false, 'error' => "Missing required field: {$field}"])->setStatusCode(400);
        }
    }

    // Section and EntryType
    $section = Craft::$app->getSections()->getSectionByHandle('ticket');
    if (!$section) {
        return $this->asJson(['success' => false, 'error' => 'Section "tickets" not found'])->setStatusCode(500);
    }
    $entryType = Craft::$app->getSections()->getEntryTypesBySectionId($section->id)[0]; // Or pick by handle

    // Build ticket title
    $first = $request->getParam('firstName');
    $last  = $request->getParam('lastName');
    $order = $request->getParam('orderNumber');
    $title = $request->getParam('title') ?: trim(($order ? "Order #{$order} - " : '') . "{$first} {$last}");

    if (!empty($order)) {
        // Update ticket status for this order
        Craft::$app->db->createCommand()
            ->update('hc_wc_orderlists', ['ticket_status' => 'open'], ['order_number' => $order])
            ->execute();
    }

    // Create ticket entry
    $ticket = new Entry();
    $ticket->sectionId = $section->id;
    $ticket->typeId    = $entryType->id;
    $ticket->siteId    = Craft::$app->getSites()->getPrimarySite()->id;
    $ticket->enabled   = true;
    $ticket->authorId  = (int)$request->getParam('user_id');
    $ticket->title     = $title;

    // Set custom fields including the description
    $description = $request->getParam('description');

    // Handle photo upload and convert it to Base64
    if ($photo = $request->getParam('photo')) {
        // Read the image file
        $filePath = $photo->tempName;
        $fileData = file_get_contents($filePath);

        // Convert image data to Base64
        $base64Image = 'data:' . $photo->type . ';base64,' . base64_encode($fileData);

        // Embed Base64 image into the description
        $description .= "<br><img src='{$base64Image}' alt='Uploaded Photo' />";
    }

    // Set the description with the embedded image
    $ticket->setFieldValues([
        'firstName'         => $first,
        'lastName'          => $last,
        'shortDescription'  => $description,  // Insert description with Base64 image
        'ticketStatus'      => 'open',
        'email'             => $request->getParam('email'),
        'orderNumber'       => $order,
    ]);

    // Save the ticket entry
    if (!Craft::$app->getElements()->saveElement($ticket)) {
        return $this->asJson(['success' => false, 'errors' => $ticket->getErrors()])->setStatusCode(500);
    }

    // Send acknowledgment email with the Base64 image embedded in the description
    $userId = (int)$request->getParam('user_id');
    $user = Craft::$app->getUsers()->getUserById($userId);
    if ($user && $user->email) {
        $mailer = Craft::$app->getMailer()
            ->compose()
            ->setTo($user->email)
            ->setSubject("We’ve received your ticket #{$ticket->id}")
            ->setHtmlBody(Craft::$app->getView()->renderTemplate('_email/ticketAcknowledgment', [
                'ticket' => $ticket,
                'user'   => $user
            ]));

        // Send the email
        $ackSent = $mailer->send();

        if (!$ackSent) {
            Craft::error("Ticket acknowledgment email failed to send to {$user->email}", __METHOD__);
        }
    }

    // Notify recipients (if configured)
    $settingsEntry = Entry::find()->section('ticketSetting')->one();
    $recipients = array_values(array_filter(array_map('trim', preg_split('/[;,]+/', (string)$settingsEntry->ticketEmail))));

    if ($recipients) {
        $sent = Craft::$app->getMailer()
            ->compose()
            ->setTo($recipients)
            ->setSubject("New Ticket #{$ticket->id}: {$ticket->title}")
            ->setHtmlBody(Craft::$app->getView()->renderTemplate('_email/ticketCreated', [
                'ticket' => $ticket,
                'user'   => $user
            ]));

        // Send the email
        $sent = $sent->send();

        if (!$sent) {
            Craft::error('Ticket notification email failed to send.', __METHOD__);
        }
    }

    // Return success response
    return $this->asJson([
        'success'  => true,
        'ticketId' => $ticket->id,
        'message'  => 'Ticket created successfully',
    ]);
}


  public function actionSendTicketMessage(): Response
    {
        $this->requireAcceptsJson();
        $this->requirePostRequest();

        $req      = Craft::$app->getRequest();
        $elements = Craft::$app->getElements();
        $fields   = Craft::$app->getFields();
        $session  = Craft::$app->getUser();     // UserSession
        $identity = $session->getIdentity();    // \craft\elements\User|null

        $ticketId = (int)$req->getBodyParam('ticketId');
        $text     = trim((string)$req->getBodyParam('message'));

        if (!$ticketId || $text === '') {
            return $this->asJson([
                'success' => false,
                'error'   => 'ticketId and message are required',
            ])->setStatusCode(400);
        }

        // Load the ticket
        $ticket = Entry::find()
            ->id($ticketId)
            ->section('ticket')
            ->status(null)
            ->site('*')
            ->one();

        if (!$ticket) {
            return $this->asJson([
                'success' => false,
                'error'   => 'Ticket not found',
            ])->setStatusCode(404);
        }

        // TRUST the client-provided isadmin (Alpine prop)
        $rawIsAdmin  = $req->getBodyParam('isadmin');
        $isAdminFlag = false;
        if (is_bool($rawIsAdmin)) {
            $isAdminFlag = $rawIsAdmin;
        } elseif (is_numeric($rawIsAdmin)) {
            $isAdminFlag = ((int)$rawIsAdmin) === 1;
        } elseif (is_string($rawIsAdmin)) {
            $isAdminFlag = in_array(strtolower($rawIsAdmin), ['1', 'true', 'on', 'yes', 'y'], true);
        }

        // Matrix handles
        $matrixFieldHandle  = 'ticketMessaging';
        $blockTypeHandle    = 'message';
        $textFieldHandle    = 'messageText';
        $userIdFieldHandle  = 'userId';
        $isAdminFieldHandle = 'isadmin';

        $matrixField = $fields->getFieldByHandle($matrixFieldHandle);
        if (!$matrixField) {
            return $this->asJson([
                'success' => false,
                'error'   => 'ticketMessaging field not found',
            ])->setStatusCode(500);
        }

        // Find the "message" block type
        $messageBlockType = null;
        foreach ($matrixField->getBlockTypes() as $bt) {
            if ($bt->handle === $blockTypeHandle) { $messageBlockType = $bt; break; }
        }
        if (!$messageBlockType) {
            return $this->asJson([
                'success' => false,
                'error'   => 'Matrix block type "message" not found',
            ])->setStatusCode(500);
        }

        // Detect whether userId field exists and whether it’s a Users field
        $userIdFieldDef = null;
        foreach ($messageBlockType->getCustomFields() as $cf) {
            if ($cf->handle === $userIdFieldHandle) { $userIdFieldDef = $cf; break; }
        }

        // Create the block
        $block = new MatrixBlock();
        $block->fieldId = (int)$matrixField->id;
        $block->ownerId = (int)$ticket->id;
        $block->siteId  = (int)$ticket->siteId;
        $block->typeId  = (int)$messageBlockType->id;

        // Set message text
        $block->setFieldValue($textFieldHandle, $text);

        // Set userId if the field exists (use current session identity if available)
        if ($userIdFieldDef) {
            $uid = (int)($identity->id ?? 0);

            if ($userIdFieldDef instanceof \craft\fields\Users) {
                // Users field expects an array of element IDs
                $block->setFieldValue($userIdFieldHandle, $uid ? [$uid] : []);
            } else {
                // Plain Number/Text field
                $block->setFieldValue($userIdFieldHandle, $uid);
            }
        }

        // Save isadmin (Lightswitch) from client
        $block->setFieldValue($isAdminFieldHandle, (bool)$isAdminFlag);

        // Persist
        if (!$elements->saveElement($block)) {
            return $this->asJson([
                'success' => false,
                'error'   => 'Could not save message',
                'details' => $block->getErrorSummary(true),
            ])->setStatusCode(422);
        }

        // Build a simple response
        $respUserName  = $identity?->friendlyName ?? $identity?->username ?? null;
        $respUserEmail = $identity?->email ?? null;

        return $this->asJson([
            'success' => true,
            'message' => [
                'id'        => $block->id,
                'ticketId'  => $ticket->id,
                'text'      => (string)$block->getFieldValue($textFieldHandle),
                'created'   => $block->dateCreated?->format('Y-m-d H:i:s'),
                'userId'    => $identity?->id,
                'userName'  => $respUserName,
                'userEmail' => $respUserEmail,
                'isadmin'   => (bool)$block->getFieldValue($isAdminFieldHandle),
            ],
        ]);
    }
  public function actionGetTicketMessages(): Response
    {
        $this->requireAcceptsJson();

        $req      = Craft::$app->getRequest();
        $fields   = Craft::$app->getFields();

        $ticketId = (int)$req->getParam('ticketId');
        if (!$ticketId) {
            return $this->asJson(['success' => false, 'error' => 'ticketId is required'])->setStatusCode(400);
        }

        $ticket = Entry::find()->id($ticketId)->section('ticket')->status(null)->site('*')->one();
        if (!$ticket) {
            return $this->asJson(['success' => false, 'error' => 'Ticket not found'])->setStatusCode(404);
        }

        $matrixField = $fields->getFieldByHandle('ticketMessaging');
        if (!$matrixField) {
            return $this->asJson(['success' => false, 'error' => 'ticketMessaging field not found'])->setStatusCode(500);
        }

        $blocks = MatrixBlock::find()
            ->fieldId($matrixField->id)
            ->ownerId($ticket->id)
            ->siteId($ticket->siteId)
            ->type('message')
            ->orderBy('sortOrder asc')
            ->all();

        $textHandle = 'messageText';
        $userHandle = 'userId';
        $data = array_map(function (MatrixBlock $b) use ($textHandle , $userHandle) {
            return [
                'id'      => $b->id,
                'text'    => (string)$b->getFieldValue($textHandle),
                'userId' => (int) $b->getFieldValue($userHandle),
                'created' => $b->dateCreated?->format('Y-m-d H:i:s'),
            ];
        }, $blocks);

        return $this->asJson(['success' => true, 'messages' => $data]);
    }

public function actionGetTicketsByUser(int $userId)
{
    $this->requireAcceptsJson();

    // Validate user
    $user = Craft::$app->getUsers()->getUserById($userId);
    if (!$user) {
        return $this->asJson(['success' => false, 'error' => 'User not found'])
            ->setStatusCode(404);
    }

    // Fetch tickets authored by the user
    $tickets = \craft\elements\Entry::find()
        ->section('ticket') // section handle
        ->authorId($userId)
        ->status(null)      // include disabled if needed
        ->all();

    // Format for JSON
    $data = array_map(function($ticket) {
        return [
            'id'          => $ticket->id,
            'title'       => $ticket->title,
            'status'      => (string)($ticket->ticketStatus ?? ''), // custom field
            'description' => (string)($ticket->shortDescription ?? ''),
            'dateCreated' => $ticket->dateCreated->format('Y-m-d H:i:s'),
        ];
    }, $tickets);

    return $this->asJson([
        'success' => true,
        'tickets' => $data
    ]);
}
public function actionActiveOrderByEmail(): \yii\web\Response
{
    $this->requireAcceptsJson();

    $email = \Craft::$app->getRequest()->getQueryParam('email');
    if (!$email) {
        return $this->asJson(['success' => false, 'error' => 'Missing email']);
    }

    // 1) Get user
    $user = \Craft::$app->getUsers()->getUserByUsernameOrEmail($email);
    if (!$user) {
        return $this->asJson(['success' => false, 'error' => 'User not found']);
    }

    // 2) Fetch orders with tracking codes
    $trackingRows = (new \craft\db\Query())
        ->select([
            'id',
            'order_number',
            'tracking_code',
            'vendor_id',
            'product_id',
            'item_name',
            'quantity',
            'order_status',
            'ticket_status',
            'order_date',
            'deliveryaddress',
            'metadata',
            'shippingMethodJson',
            'shipping_phone',
        ])
        ->from('{{%hc_wc_orderlists}}')
        ->where(['user_email' => $user->email])
        ->orderBy(['order_date' => SORT_DESC])
        ->all();

    if (empty($trackingRows)) {
        return $this->asJson([
            'success' => true,
            'orders'  => [],
            'message' => 'No orders found for this email.',
        ]);
    }

    // 3) Process orders and group by order number
    $ordersByReference = [];

    foreach ($trackingRows as $row) {
        $ref = $row['order_number'];
        $code = trim((string)($row['tracking_code'] ?? ''));
        $variantId = $row['product_id'] ?? null;

        // Initialize order if not exists
        if (!isset($ordersByReference[$ref])) {
            // Parse JSON fields
            $deliveryAddress = !empty($row['deliveryaddress']) ? 
                json_decode($row['deliveryaddress'], true) : [];
            
            $metadata = !empty($row['metadata']) ? 
                json_decode($row['metadata'], true) : [];
            
            $shippingMethodJson = !empty($row['shippingMethodJson']) ? 
                json_decode($row['shippingMethodJson'], true) : [];

            $ordersByReference[$ref] = [
                'order_number' => $ref,
                'tracking_codes' => [],
                'items' => [],
                'vendor_data' => [],
                'order_status' => $row['order_status'] ?? null,
                'ticket_status' => $row['ticket_status'] ?? null,
                'order_date' => $row['order_date'] ?? null,
                'delivery_address' => $deliveryAddress,
                'metadata' => $metadata,
                'shipping_method' => $shippingMethodJson,
                'shipping_phone' => $row['shipping_phone'] ?? null,
                'raw_delivery_address' => $row['deliveryaddress'] ?? null, // Keep raw for debugging
                'raw_metadata' => $row['metadata'] ?? null, // Keep raw for debugging
                'raw_shipping_method' => $row['shippingMethodJson'] ?? null, // Keep raw for debugging
            ];
        }

        // Add tracking code if not already present
        if ($code !== '' && !in_array($code, $ordersByReference[$ref]['tracking_codes'], true)) {
            $ordersByReference[$ref]['tracking_codes'][] = $code;
        }

        // Process product/variant information
        $title = $row['item_name'] ?? null;
        $qty = isset($row['quantity']) ? (int)$row['quantity'] : null;
        $imageUrl = null;
        $vendorName = null;
        $apiKey = null;
        $farmId = null;

        // Resolve product & image via Variant -> Product
        if ($variantId) {
            /** @var \craft\commerce\elements\Variant|null $variant */
            $variant = \craft\commerce\elements\Variant::find()
                ->id((int)$variantId)
                ->status(null)
                ->one();

            if ($variant) {
                $product = $variant->getProduct();
                if ($product) {
                    // If item_name not provided, fallback to product title
                    if ($title === null || $title === '') {
                        $title = $product->title;
                    }

                    // Image lookup
                    $assets = $product->getFieldValue('image');
                    if ($assets instanceof \craft\elements\db\AssetQuery) {
                        $first = $assets->one();
                        if ($first) {
                            $imageUrl = $first->getUrl();
                        }
                    } elseif (is_array($assets) && !empty($assets)) {
                        $first = $assets[0];
                        if ($first instanceof \craft\elements\Asset) {
                            $imageUrl = $first->getUrl();
                        }
                    } elseif ($assets instanceof \craft\elements\Asset) {
                        $imageUrl = $assets->getUrl();
                    }

                    // Resolve farm/vendor for grouping
                    if ($product->farmId instanceof \craft\elements\db\EntryQuery) {
                        $farmEntry = $product->farmId->status(null)->one();
                        if ($farmEntry) {
                            $farmId = (int)$farmEntry->id;
                            $vendorName = $farmEntry->title ?? 'Unknown Vendor';
                            $apiKey = $farmEntry->becoolApiIntegrationKey ?? null;
                        }
                    } else {
                        $farmId = (int)$product->farmId ?: null;
                        if ($farmId) {
                            $farmEntry = \craft\elements\Entry::find()
                                ->id($farmId)
                                ->status(null)
                                ->one();
                          
                            if ($farmEntry) {
                                $vendorName = $farmEntry->title ?? 'Unknown Vendor';
                                $apiKey = $farmEntry->becoolApiIntegrationKey ?? null;
                            }
                        }
                    }

                    // Store vendor data if we found a vendor
                    if ($farmId && !isset($ordersByReference[$ref]['vendor_data'][$farmId])) {
                        $ordersByReference[$ref]['vendor_data'][$farmId] = [
                            'vendor_name' => $vendorName,
                            // 'api_key' => $apiKey, // commented out as in your original
                            'farm_id' => $farmId
                        ];
                    }
                }
            }
        }

        // Add item to order
        $ordersByReference[$ref]['items'][] = [
            'title' => $title ?? 'Unknown Product',
            'qty' => $qty ?? 0,
            'image_url' => $imageUrl,
            'product_id' => $variantId,
            'farm_id' => $farmId,
            'vendor_name' => $vendorName
        ];
    }

    // 4) Convert to indexed array for response
    $activeOrders = array_values($ordersByReference);

    // 5) Response
    return $this->asJson([
        'success' => true,
        'userId'  => $user->id,
        'orders'  => $activeOrders,
    ]);
}

public function actionReceivedConfirmation(){
    $this->requirePostRequest();
    $request = Craft::$app->getRequest();

    $orderNumber = $request->getBodyParam('order_number');
    if (!$orderNumber) {
        return $this->asJson(['success' => false, 'error' => 'Missing order_number'])->setStatusCode(400);
    }

    try {
        $affectedRows = Craft::$app->db->createCommand()
            ->update('{{%hc_wc_orderlists}}', [
                'recieved_information' => 1,
            
            ], ['order_number' => $orderNumber])
            ->execute();

        if ($affectedRows === 0) {
            return $this->asJson(['success' => false, 'error' => 'Order not found'])->setStatusCode(404);
        }

        return $this->asJson([
            'success' => true,
            'message' => 'Received confirmation updated successfully',
        ]);

    } catch (\Exception $e) {
        Craft::error('Failed to update received confirmation: ' . $e->getMessage(), __METHOD__);
        return $this->asJson([
            'success' => false,
            'error' => 'Server error while updating confirmation',
            'details' => $e->getMessage()
        ])->setStatusCode(500);
    }
}
public function actionTrackingByEmail(): \yii\web\Response
{
    $this->requireAcceptsJson();

    $email = \Craft::$app->getRequest()->getQueryParam('email');
    if (!$email) {
        return $this->asJson(['success' => false, 'error' => 'Missing email']);
    }

    // 1) Find user
    $user = \Craft::$app->getUsers()->getUserByUsernameOrEmail($email);
    if (!$user) {
        return $this->asJson(['success' => false, 'error' => 'User not found']);
    }

    // 2) Fetch rows from hc_wc_orderlists
    //    IMPORTANT: include product_id so we can resolve Variant -> Product -> image
    $trackingRows = (new \craft\db\Query())
        ->select([
            'id',
            'order_number',
            'tracking_code',
            'vendor_id',
            'product_id',   // Variant ID (required for product/image lookup)
            'item_name',    // from your table
            'quantity',     // from your table
            'dtimport',
            'order_status',
            'ticket_status',
            'order_date',
            'recieved_information'
        ])
        ->from('{{%hc_wc_orderlists}}')
        ->where(['user_email' => $user->email])
        ->andWhere(['not', ['tracking_code' => null]])
        ->andWhere(['<>', 'tracking_code', ''])
        ->orderBy(['dtimport' => SORT_DESC])
        ->all();

    if (empty($trackingRows)) {
        return $this->asJson([
            'success' => true,
            'orders'  => [],
            'message' => 'No orders',
        ]);
    }

    $codesByOrder = [];
    $rowsByOrder  = [];

    foreach ($trackingRows as $row) {
        $ref       = $row['order_number'];
        $code      = trim((string)($row['tracking_code'] ?? ''));
        $variantId = $row['product_id'] ?? null;

        if (!isset($codesByOrder[$ref])) {
            $codesByOrder[$ref] = [
                'tracking_codes' => [],
                'vendor_data'    => [],
            ];
        }
        if (!isset($rowsByOrder[$ref])) {
            $rowsByOrder[$ref] = [
                'id'    => $row['id'] ?? null,
                'items' => [],
            ];
        }

        // Defaults for line item rendering
        $title     = $row['item_name'] ?? null;                       // prefer table title if present
        $qty       = isset($row['quantity']) ? (int)$row['quantity'] : null;
        $imageUrl  = null;
        $farmId    = null;
        $vendorName= null;
        $apiKey    = null;
         $recievedInformation = $row['recieved_information'] ?? null;
        // Resolve product & image via Variant -> Product
        if ($variantId) {
            /** @var \craft\commerce\elements\Variant|null $variant */
            $variant = \craft\commerce\elements\Variant::find()
                ->id((int)$variantId)
                ->status(null)
                ->one();

            if ($variant) {
                $product = $variant->getProduct();
                if ($product) {
                    // If item_name not provided, fallback to product title
                    if ($title === null || $title === '') {
                        $title = $product->title;
                    }

                    // --- IMAGE LOOKUP (field handle 'image'; change if yours is different) ---
                    $assets = $product->getFieldValue('image');

                    // robust handling for AssetQuery/array/Asset
                    if ($assets instanceof \craft\elements\db\AssetQuery) {
                        $first = $assets->one();
                        if ($first) {
                            $imageUrl = $first->getUrl();
                        }
                    } elseif (is_array($assets) && !empty($assets)) {
                        $first = $assets[0];
                        if ($first instanceof \craft\elements\Asset) {
                            $imageUrl = $first->getUrl();
                        }
                    } elseif ($assets instanceof \craft\elements\Asset) {
                        $imageUrl = $assets->getUrl();
                    }

                    // Resolve farm/vendor for grouping
                    if ($product->farmId instanceof \craft\elements\db\EntryQuery) {
                        $farmEntry = $product->farmId->status(null)->one();
                        if ($farmEntry) {
                            $farmId     = (int)$farmEntry->id;
                            $vendorName = $farmEntry->title ?? 'Unknown Vendor';
                            $apiKey     = $farmEntry->becoolApiIntegrationKey ?? null;
                        }
                    } else {
                        $farmId = (int)$product->farmId ?: null;
                        if ($farmId) {
                            $farmEntry = \craft\elements\Entry::find()
                                ->id($farmId)
                                ->status(null)
                                ->one();
                          
                            if ($farmEntry) {
                                // dd($farmEntry);
                                $vendorName = $farmEntry->title ?? 'Unknown Vendor';
                                $apiKey     = $farmEntry->becoolApiIntegrationKey ?? null;
                            }
                        }
                    }
                }
            }
        }
     
        // Add to lineItems (include imageUrl)
        $rowsByOrder[$ref]['items'][] = array_filter([
            'title'    => $title ?? 'Unknown Product',
            'qty'      => $qty,
            'imageUrl' => $imageUrl,
            'recieved_information' => $recievedInformation,
        ], static fn($v) => $v !== null);

        // Flat codes (de-dupe)
        if ($code !== '' && !in_array($code, $codesByOrder[$ref]['tracking_codes'], true)) {
            $codesByOrder[$ref]['tracking_codes'][] = $code;
        }

        // Vendor bucket per farmId (de‑dupe)
        if ($farmId) {
            if (!isset($codesByOrder[$ref]['vendor_data'][$farmId])) {
                $codesByOrder[$ref]['vendor_data'][$farmId] = [
                    'farm_id'        => $farmId,
                    'api_key'         => $apiKey,
                    'vendor_name'    => $vendorName ?? 'Unknown Vendor',
                    'tracking_codes' => [],
                ];
            }
            if ($code !== '' && !in_array($code, $codesByOrder[$ref]['vendor_data'][$farmId]['tracking_codes'], true)) {
                $codesByOrder[$ref]['vendor_data'][$farmId]['tracking_codes'][] = $code;
            }
        }
    }

    // 3) Call BeCool per (order -> vendor/farmId -> code)
    $client       = new \GuzzleHttp\Client(['timeout' => 10]);
    $bcoolResults = [];
    $bcoolErrors  = [];
    // dd($codesByOrder);
    foreach ($codesByOrder as $ref => $orderBucket) {
        foreach ($orderBucket['vendor_data'] as $farmId => $vendorData) {
            $apiKey = $vendorData['api_key'] ?? null;
            $vName  = $vendorData['vendor_name'] ?? 'Unknown Vendor';
        
            if (!$apiKey) {
                foreach ($vendorData['tracking_codes'] as $c) {
                    $bcoolErrors[$ref][$farmId][$c] = [
                        'status'      => 0,
                        'error'       => 'Missing vendor API key',
                        'vendor_name' => $vName,
                    ];
                }
                continue;
            }

            foreach ($vendorData['tracking_codes'] as $c) {
                $url = "https://api.becoolcouriers.com.au/deliveries/{$c}";
                try {
                    $res = $client->get($url, [
                        'headers'     => [
                            'Accept'    => 'application/json',
                            'X-Api-Key' => $apiKey,
                        ],
                        'http_errors' => false,
                    ]);
                    $status = $res->getStatusCode();
                    $body   = (string)$res->getBody();

                    if ($status === 404) {
                        $bcoolErrors[$ref][$farmId][$c] = [
                            'status'      => 404,
                            'error'       => 'Not found',
                            'vendor_name' => $vName,
                        ];
                    } elseif ($status >= 200 && $status < 300) {
                        $bcoolResults[$ref][$farmId][$c] = [
                            'data'        => json_decode($body, true),
                            'vendor_name' => $vName,
                        ];
                    } else {
                        $bcoolErrors[$ref][$farmId][$c] = [
                            'status'      => $status,
                            'error'       => $body ?: 'Unknown error',
                            'vendor_name' => $vName,
                        ];
                    }
                } catch (\Throwable $e) {
                    $bcoolErrors[$ref][$farmId][$c] = [
                        'status'      => 0,
                        'error'       => $e->getMessage(),
                        'vendor_name' => $vName,
                    ];
                }
            }
        }
    }

    // 4) Response (names unchanged; reference = order_number)
    $responseOrders = [];
    foreach ($rowsByOrder as $ref => $rowGroup) {
        $responseOrders[] = [
            'id'            => $rowGroup['id'],
            'reference'     => $ref,
            'lineItems'     => $rowGroup['items'],
            'trackingCodes' => $codesByOrder[$ref]   ?? [],
            'bcoolResults'  => $bcoolResults[$ref]   ?? [],
            'bcoolErrors'   => $bcoolErrors[$ref]    ?? [],
        ];
    }

    return $this->asJson([
        'success' => true,
        'userId'  => $user->id,
        'orders'  => $responseOrders,
    ]);
}

public function actionTicketStatus(): \yii\web\Response
{
    $this->requirePostRequest();
    $req = Craft::$app->getRequest();
    $data = $req->getBodyParams();

    $order = trim((string)($data['order_number'] ?? ''));
    $farmId = $data['farm_id'] ?? null;
    $status = trim((string)($data['status'] ?? ''));

    $allowed = [
        'Open','Closed','Resolved','Escalated',
        'Waiting on Customer','Waiting on Farmer',
        'Waiting on Butcher','Waiting on Delivery',
    ];
    if ($order === '' || !in_array($status, $allowed, true)) {
        return $this->asJson(['success' => false, 'error' => 'Invalid payload'])->setStatusCode(400);
    }

    $where = ['order_number' => $order];
    if ($farmId !== null && $farmId !== '') {
        $where['farm_id'] = (int)$farmId;
    }

    $count = Craft::$app->db->createCommand()
        ->update('{{%hc_wc_orderlists}}', ['ticket_status' => $status], $where)
        ->execute();

    return $this->asJson(['success' => true, 'affected' => $count]);
}

public function actionGetUnreadNotification(int $userId): Response
{

  $notifications = (new \craft\db\Query())
        ->select(['id', 'user_id', 'data', 'date_created'])
        ->from('{{%user_becool_notification}}')
        ->where(['user_id' => $userId, 'is_read' => 0])
        ->orderBy(['date_created' => SORT_DESC])
        ->all();

    // Manually build the response to ensure proper JSON handling
    $response = [
        'success' => true,
        'notifications' => []
    ];

    foreach ($notifications as $notification) {
        $item = [
            'id' => $notification['id'],
            'user_id' => $notification['user_id'],
            'date_created' => $notification['date_created'],
            'data' => json_decode(json_decode($notification['data'], true),true) 
        ];
        $response['notifications'][] = $item;
    }

    // Set JSON header and return raw JSON
    Craft::$app->response->format = Response::FORMAT_JSON;
    return $this->asJson($response);
}
public function actionMarkNotificationsRead(): Response
{
    $request = Craft::$app->getRequest();

    if (!$request->getIsPost()) {
        return $this->asJson(['error' => 'Invalid request method'])->setStatusCode(405);
    }

    $notificationId = $request->getBodyParam('notification_id');

    if (!$notificationId) {
        return $this->asJson(['error' => 'Missing user_id'])->setStatusCode(400);
    }

    $updated = Craft::$app->db->createCommand()
        ->update('{{%user_becool_notification}}', [
            'is_read' => 1,
            'date_updated' => (new \DateTime())->format('Y-m-d H:i:s'),
        ], [
            'id' => $notificationId,
            'is_read' => 0,
        ])
        ->execute();

    return $this->asJson([
        'success' => true,
        'updated' => $updated,
    ]);
}
public function actionGetMobileAppBanners(): Response
{
    Craft::$app->response->format = Response::FORMAT_JSON;

    $entries = \craft\elements\Entry::find()
        ->section('mobileApp') // make sure this matches your section handle
        ->status('live')
        ->all();

    $banners = [];

    foreach ($entries as $entry) {
        // Handle image (single asset)
        $image = $entry->bannerImage->one();
        $imageUrl = $image ? $image->getUrl() : null;

        $banners[] = [
            'title' => $entry->title,
            'imageUrl' => $imageUrl,
            'link' => $entry->bannerLink ?? null,
        ];
    }

    return $this->asJson([
        'success' => true,
        'banners' => $banners
    ]);
}

public function actionSetDefaultAddress()
{
    $this->requirePostRequest();

    $user = Craft::$app->getUser()->getIdentity();
    $request = Craft::$app->getRequest();
    $addressId = $request->getRequiredBodyParam('addressId');

      

    // Make sure this address belongs to the user
    $address = Address::find()
        ->id($addressId) 
        ->andWhere(['addresses' . '.user_id' => $user->id]) 
        ->one();

    // dd($address);
    if (!$address) {
        return $this->asJson(['success' => false, 'error' => 'Address not found.']);
    }

    // Set selected one as default
    $address->isDefault = true;
    if (!Craft::$app->getElements()->saveElement($address)) {
        return $this->asJson(['success' => false, 'error' => 'Failed to update address.']);
    }

    return $this->asJson(['success' => true]);
}

/**
 * Delete an address - handles both normal and orphaned records
 */
public function actionDeleteAddress(): Response
{
    $this->requirePostRequest();

    $user = Craft::$app->getUser()->getIdentity();
    if (!$user) {
        return $this->asJson(['success' => false, 'error' => 'User not authenticated.']);
    }

    $request = Craft::$app->getRequest();
    $addressId = (int)$request->getRequiredBodyParam('addressId');
    $db = Craft::$app->getDb();

    // First try to find via Element query (normal case)
    $address = Address::find()
        ->id($addressId)
        ->status(null)
        ->trashed(null)
        ->one();

    if ($address) {
        // Check ownership - address must belong to user
        $addressRecord = $db->createCommand(
            "SELECT user_id, ownerId FROM {{%addresses}} WHERE id = :id",
            [':id' => $addressId]
        )->queryOne();

        if ($addressRecord && (int)($addressRecord['user_id'] ?? 0) !== $user->id && (int)($addressRecord['ownerId'] ?? 0) !== $user->id) {
            return $this->asJson(['success' => false, 'error' => 'Address does not belong to user.']);
        }

        // Delete via Craft's element service (hard delete so addresses table row is removed)
        if (Craft::$app->getElements()->deleteElement($address, true)) {
            // Safety: ensure addresses row is removed for direct DB listings
            $db->createCommand()->delete('{{%addresses}}', ['id' => $addressId])->execute();
            return $this->asJson(['success' => true, 'message' => 'Address deleted.']);
        } else {
            return $this->asJson(['success' => false, 'error' => 'Failed to delete address.']);
        }
    }

    // Fallback: Check if it's an orphaned record (exists in addresses but not elements)
    $orphanedAddress = $db->createCommand(
        "SELECT id, user_id, ownerId FROM {{%addresses}} WHERE id = :id",
        [':id' => $addressId]
    )->queryOne();
      
    if ($orphanedAddress) {
        // Check ownership
        if ((int)($orphanedAddress['user_id'] ?? 0) !== $user->id && (int)($orphanedAddress['ownerId'] ?? 0) !== $user->id) {
            return $this->asJson(['success' => false, 'error' => 'Address does not belong to user.']);
        }

        // Delete orphaned record directly from DB
        $db->createCommand()->delete('{{%addresses}}', ['id' => $addressId])->execute();
        // Also try to delete from elements if it exists
        $db->createCommand()->delete('{{%elements}}', ['id' => $addressId])->execute();

        Craft::info("Deleted orphaned address ID: {$addressId}", __METHOD__);
        return $this->asJson(['success' => true, 'message' => 'Orphaned address deleted.']);
    }

    return $this->asJson(['success' => false, 'error' => 'Address not found.']);
}

/**
 * Save/update an address - handles both normal and orphaned records
 */
public function actionSaveAddress(): Response
{
    $this->requirePostRequest();

    $user = Craft::$app->getUser()->getIdentity();
    if (!$user) {
        return $this->asJson(['success' => false, 'error' => 'User not authenticated.']);
    }

    $request = Craft::$app->getRequest();
    $addressId = $request->getBodyParam('addressId');
    $db = Craft::$app->getDb();

    // Get address data from request
    $addressData = [
        'title'              => $request->getBodyParam('title'),
        'firstName'          => $request->getBodyParam('firstName'),
        'lastName'           => $request->getBodyParam('lastName'),
        'fullName'           => $request->getBodyParam('fullName'),
        'addressLine1'       => $request->getBodyParam('addressLine1'),
        'addressLine2'       => $request->getBodyParam('addressLine2'),
        'locality'           => $request->getBodyParam('locality'),
        'administrativeArea' => $request->getBodyParam('administrativeArea'),
        'postalCode'         => $request->getBodyParam('postalCode'),
        'countryCode'        => $request->getBodyParam('countryCode') ?: 'AU',
        'phone'              => $request->getBodyParam('phone'),
        'isDefault'          => (bool) $request->getBodyParam('isDefault', false),
    ];

    if ($addressId) {
        // UPDATE existing address
        $addressId = (int)$addressId;

        // First try to find via Element query (normal case)
        $address = Address::find()
            ->id($addressId)
            ->status(null)
            ->trashed(null)
            ->one();

        if ($address) {
            // Check ownership
            $addressRecord = $db->createCommand(
                "SELECT user_id, ownerId FROM {{%addresses}} WHERE id = :id",
                [':id' => $addressId]
            )->queryOne();

            if ($addressRecord && (int)($addressRecord['user_id'] ?? 0) !== $user->id && (int)($addressRecord['ownerId'] ?? 0) !== $user->id) {
                return $this->asJson(['success' => false, 'error' => 'Address does not belong to user.']);
            }

            // Update via element
            $address->title = $addressData['title'];
            $address->firstName = $addressData['firstName'];
            $address->lastName = $addressData['lastName'];
            $address->fullName = $addressData['fullName'];
            $address->addressLine1 = $addressData['addressLine1'];
            $address->addressLine2 = $addressData['addressLine2'];
            $address->locality = $addressData['locality'];
            $address->administrativeArea = $addressData['administrativeArea'];
            $address->postalCode = $addressData['postalCode'];
            $address->countryCode = $addressData['countryCode'];

            if (Craft::$app->getElements()->saveElement($address)) {
                // Update phone via DB
                $db->createCommand()->update('{{%addresses}}', [
                    'phone' => $addressData['phone'],
                ], ['id' => $address->id])->execute();

                return $this->asJson(['success' => true, 'addressId' => $address->id]);
            } else {
                return $this->asJson(['success' => false, 'error' => 'Failed to save address.', 'errors' => $address->getErrors()]);
            }
        }

        // Fallback: Check if it's an orphaned record
        $orphanedAddress = $db->createCommand(
            "SELECT * FROM {{%addresses}} WHERE id = :id",
            [':id' => $addressId]
        )->queryOne();

        if ($orphanedAddress) {
            // Check ownership
            if ((int)($orphanedAddress['user_id'] ?? 0) !== $user->id && (int)($orphanedAddress['ownerId'] ?? 0) !== $user->id) {
                return $this->asJson(['success' => false, 'error' => 'Address does not belong to user.']);
            }

            // Update orphaned record directly in DB
            $db->createCommand()->update('{{%addresses}}', [
                'addressLine1'       => $addressData['addressLine1'],
                'addressLine2'       => $addressData['addressLine2'],
                'locality'           => $addressData['locality'],
                'administrativeArea' => $addressData['administrativeArea'],
                'postalCode'         => $addressData['postalCode'],
                'countryCode'        => $addressData['countryCode'],
                'fullName'           => $addressData['fullName'],
                'firstName'          => $addressData['firstName'],
                'lastName'           => $addressData['lastName'],
                'phone'              => $addressData['phone'],
                'dateUpdated'        => Db::prepareDateForDb(new \DateTime()),
            ], ['id' => $addressId])->execute();

            Craft::info("Updated orphaned address ID: {$addressId}", __METHOD__);
            return $this->asJson(['success' => true, 'addressId' => $addressId, 'message' => 'Orphaned address updated.']);
        }

        return $this->asJson(['success' => false, 'error' => 'Address not found.']);

    } else {
        // CREATE new address
        $address = new Address();
        $address->ownerId = $user->id;
        $address->user_id = $user->id; // Set user_id on element before save
        $address->title = $addressData['title'];
        $address->firstName = $addressData['firstName'];
        $address->lastName = $addressData['lastName'];
        $address->fullName = $addressData['fullName'];
        $address->addressLine1 = $addressData['addressLine1'];
        $address->addressLine2 = $addressData['addressLine2'];
        $address->locality = $addressData['locality'];
        $address->administrativeArea = $addressData['administrativeArea'];
        $address->postalCode = $addressData['postalCode'];
        $address->countryCode = $addressData['countryCode'];
        $address->phone = $addressData['phone']; // Set phone on element before save

        // Set as default if requested
        if ($addressData['isDefault']) {
            $address->isDefault = true;
        }

        if (Craft::$app->getElements()->saveElement($address)) {
            return $this->asJson(['success' => true, 'addressId' => $address->id]);
        } else {
            return $this->asJson(['success' => false, 'error' => 'Failed to create address.', 'errors' => $address->getErrors()]);
        }
    }
}

/**
 * Get address data - handles both normal and orphaned records
 */
public function actionGetAddress(): Response
{
    $user = Craft::$app->getUser()->getIdentity();
    if (!$user) {
        return $this->asJson(['success' => false, 'error' => 'User not authenticated.']);
    }

    $request = Craft::$app->getRequest();
    $addressId = (int)$request->getRequiredQueryParam('addressId');
    $db = Craft::$app->getDb();

    // First try element query
    $address = Address::find()
        ->id($addressId)
        ->status(null)
        ->trashed(null)
        ->one();

    if ($address) {
        // Get custom fields from DB
        $record = $db->createCommand(
            "SELECT user_id, phone FROM {{%addresses}} WHERE id = :id",
            [':id' => $addressId]
        )->queryOne();

        // Check ownership
        if ((int)($record['user_id'] ?? 0) !== $user->id && (int)($address->ownerId ?? 0) !== $user->id) {
            return $this->asJson(['success' => false, 'error' => 'Address does not belong to user.']);
        }

        return $this->asJson([
            'success' => true,
            'address' => [
                'id'                 => $address->id,
                'title'              => $address->title,
                'firstName'          => $address->firstName,
                'lastName'           => $address->lastName,
                'fullName'           => $address->fullName,
                'addressLine1'       => $address->addressLine1,
                'addressLine2'       => $address->addressLine2,
                'locality'           => $address->locality,
                'administrativeArea' => $address->administrativeArea,
                'postalCode'         => $address->postalCode,
                'countryCode'        => $address->countryCode,
                'phone'              => $record['phone'] ?? '',
            ]
        ]);
    }

    // Fallback: orphaned record
    $orphanedAddress = $db->createCommand(
        "SELECT * FROM {{%addresses}} WHERE id = :id",
        [':id' => $addressId]
    )->queryOne();

    if ($orphanedAddress) {
        // Check ownership
        if ((int)($orphanedAddress['user_id'] ?? 0) !== $user->id && (int)($orphanedAddress['ownerId'] ?? 0) !== $user->id) {
            return $this->asJson(['success' => false, 'error' => 'Address does not belong to user.']);
        }

        return $this->asJson([
            'success' => true,
            'isOrphaned' => true,
            'address' => [
                'id'                 => $orphanedAddress['id'],
                'title'              => $orphanedAddress['title'] ?? '',
                'firstName'          => $orphanedAddress['firstName'] ?? '',
                'lastName'           => $orphanedAddress['lastName'] ?? '',
                'fullName'           => $orphanedAddress['fullName'] ?? '',
                'addressLine1'       => $orphanedAddress['addressLine1'] ?? '',
                'addressLine2'       => $orphanedAddress['addressLine2'] ?? '',
                'locality'           => $orphanedAddress['locality'] ?? '',
                'administrativeArea' => $orphanedAddress['administrativeArea'] ?? '',
                'postalCode'         => $orphanedAddress['postalCode'] ?? '',
                'countryCode'        => $orphanedAddress['countryCode'] ?? 'AU',
                'phone'              => $orphanedAddress['phone'] ?? '',
            ]
        ]);
    }

    return $this->asJson(['success' => false, 'error' => 'Address not found.']);
}

public function actionCreateBecoolWebhook(): \yii\web\Response
{
    $this->requirePostRequest();
    $req = Craft::$app->getRequest();

    // Prefer the logged-in user; allow overriding via POST userId
    $currentUser = Craft::$app->getUser()->getIdentity();
    $userIdParam = $req->getBodyParam('userId');
    $userId = $userIdParam ?: ($currentUser->id ?? null);

    if (!$userId) {
        return $this->asJson(['success' => false, 'error' => 'No user context. Pass userId or authenticate.']);
    }

    $apiKey   = $req->getRequiredBodyParam('apiKey');
    $url      = $req->getRequiredBodyParam('url');
    $farmerId = (int)$req->getRequiredBodyParam('farmerId');

    $ALL_TYPES = [
        'delivery_completed',
        'delivery_created',
        'delivery_deleted',
        'delivery_exception',
        'delivery_redirected',
        'delivery_rescheduled',
        'delivery_scheduled',
        'out_for_delivery',
    ];
    $types = $req->getBodyParam('types');
    if (!is_array($types) || !$types) {
        $types = $ALL_TYPES;
    }

    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        return $this->asJson(['success' => false, 'error' => 'Invalid webhook URL.']);
    }

    // Make sure you've imported this at the top of the file:
    // use GuzzleHttp\Client;
    $client = new Client([
        'base_uri' => 'https://api.becoolcouriers.com.au',
        'timeout'  => 20,
    ]);

    // DB helpers
    $getLocalRecord = function (int $farmerId): ?array {
        return (new \craft\db\Query())
            ->from('{{%becool_webhooks}}')
            ->where(['farmerId' => $farmerId])
            ->one();
    };

    $upsertLocalRecord = function (int $farmerId, string $webhookId, ?string $webhookKey, bool $enabled = true): void {
        $now = new \DateTime();
        // Insert cols (first arg) are used on INSERT; second arg are the cols to UPDATE on conflict
        \craft\helpers\Db::upsert(
            '{{%becool_webhooks}}',
            [
                'farmerId'    => $farmerId,
                'webhookId'   => $webhookId,
                'webhookKey'  => $webhookKey,
                'enabled'     => $enabled,
                'dateCreated' => \craft\helpers\Db::prepareDateForDb($now),
                'dateUpdated' => \craft\helpers\Db::prepareDateForDb($now),
            ],
            [
                'webhookId'   => $webhookId,
                'webhookKey'  => $webhookKey,
                'enabled'     => $enabled,
                'dateUpdated' => \craft\helpers\Db::prepareDateForDb($now),
            ],
            []
        );
    };

    try {
        // CREATE
        $resp = $client->post('/webhooks', [
            'headers' => ['x-api-key' => $apiKey, 'Accept' => 'application/json'],
            'json'    => ['types' => array_values($types), 'url' => $url, 'enabled' => true],
        ]);

        $raw  = (string)$resp->getBody();
        Craft::info('[BeCool] Create webhook response: ' . $raw, __METHOD__);
        $data = json_decode($raw, true) ?: [];
        $id   = $data['_id'] ?? $data['id'] ?? null;
        $key  = $data['_key'] ?? null;

        if ($id) {
            // ✅ Correct order (farmerId, webhookId, webhookKey, enabled)
            $upsertLocalRecord($farmerId, $id, $key, true);
        }

        $local = $getLocalRecord($farmerId);

        return $this->asJson([
            'success' => true,
            'data' => [
                'becool' => [
                    'id'      => $id,
                    'enabled' => true,
                    'types'   => $types,
                ],
                'user' => ['id' => $userId],
                'record' => $local,
            ],
        ]);

    } catch (\GuzzleHttp\Exception\ClientException $e) {
        $resp = $e->getResponse();
        $status = $resp ? $resp->getStatusCode() : null;
        $body   = $resp ? (string)$resp->getBody() : '';

        // Already exists → PATCH it
        if ($status === 409) {
            $local   = $getLocalRecord($farmerId);
            $savedId = $local['webhookId'] ?? null;

            if (!$savedId) {
                try {
                    $list = $client->get('/webhooks', [
                        'headers' => ['x-api-key' => $apiKey, 'Accept' => 'application/json'],
                    ]);
                    $listed = json_decode((string)$list->getBody(), true);
                    if (is_array($listed)) {
                        foreach ($listed as $wh) {
                            if (($wh['url'] ?? null) === $url) {
                                $savedId = $wh['_id'] ?? $wh['id'] ?? null;
                                break;
                            }
                        }
                    }
                } catch (\Throwable $ignore) {}
            }

            if (!$savedId) {
                return $this->asJson([
                    'success' => false,
                    'error'   => 'Webhook exists but no local id found and lookup by URL failed.',
                ]);
            }

            $patch = $client->patch('/webhooks/' . urlencode($savedId), [
                'headers' => ['x-api-key' => $apiKey, 'Accept' => 'application/json'],
                'json'    => ['types' => array_values($types), 'url' => $url, 'enabled' => true],
            ]);

            $pdata = json_decode((string)$patch->getBody(), true) ?: [];
            $id    = $pdata['_id'] ?? $pdata['id'] ?? $savedId;
            $key   = $pdata['_key'] ?? ($local['webhookKey'] ?? null);

            // ✅ Correct order again
            $upsertLocalRecord($farmerId, $id, $key, true);
            $local = $getLocalRecord($farmerId);

            return $this->asJson([
                'success' => true,
                'data' => [
                    'becool' => [
                        'id'      => $id,
                        'enabled' => true,
                        'types'   => $types,
                    ],
                    'user'   => ['id' => $userId],
                    'record' => $local,
                ],
            ]);
        }

        Craft::error('[BeCool] API error ' . $status . ': ' . $body, __METHOD__);
        return $this->asJson([
            'success' => false,
            'error'   => 'BeCool API error: ' . $e->getMessage(),
            'status'  => $status,
            'body'    => $body,
        ]);

    } catch (\Throwable $t) {
        Craft::error('[BeCool] Unexpected error: ' . $t->getMessage(), __METHOD__);
        return $this->asJson([
            'success' => false,
            'error'   => 'Unexpected error: ' . $t->getMessage(),
        ]);
    }
}

public function actionPod(): Response
    {

    $farmId = (int) Craft::$app->request->getParam('id');

    if (!$farmId) {
       throw new \Exception('No vendor linked to your account.');
    }

    $vendor = Entry::find()
        ->id($farmId)
        ->section('businesses')
        ->status(null)
        ->one();

    if (!$vendor) {
        throw new \Exception('No vendor linked to your account.');
    }

    // Optional: If you want to check vendor ID matches some request param


    // Pull API key from vendor entry if exists
    $apiKey = $vendor->becoolApiIntegrationKey ?? null;

 
    if (empty($apiKey)) {
        throw new \Exception('API key not configured');
    }

        $tracking = Craft::$app->request->getRequiredParam('tracking');

        $client = new Client([
            'base_uri' => 'https://api.becoolcouriers.com.au',
            'timeout'  => 30,
        ]);

        try {
           
            $res = $client->get("/deliveries/{$tracking}/pod", [
                'headers' => [
                    'Accept'    => 'application/pdf',
                    'X-Api-Key' => $apiKey,
                ],
            ]);

            $pdf = $res->getBody()->getContents();
            $filename = "pod-{$tracking}.pdf";

            $response = Craft::$app->getResponse();
            $response->format = Response::FORMAT_RAW;
            $response->headers->set('Content-Type', 'application/pdf');
            $response->headers->set('Content-Disposition', "attachment; filename=\"{$filename}\"");
            $response->content = $pdf;

            return $response;
        } catch (\Throwable $e) {
            return $this->asJson([
                'success' => false,
                'error'   => $e->getMessage(),
            ])->setStatusCode(500);
        }
    }

public function actionFarmerProduct(int $farmId)
{


    if (!$farmId) {
        return $this->asJson([
            'success' => false,
            'error'   => 'Farm id missing'
        ])->setStatusCode(400);
    }

    // Load the farm/vendor entry
    $vendor = Entry::find()
        ->id($farmId)
        ->section('businesses')
        ->status(null)
        ->one();

    if (!$vendor) {
        return $this->asJson([
            'success' => false,
            'error'   => 'Farm not found'
        ])->setStatusCode(404);
    }

    // Query products
    $products = \craft\commerce\elements\Product::find()
        ->relatedTo($vendor) // if you have a relation field linking farm → product
        ->status(null)
        ->all();

    // Map to array for JSON
    $productData = [];
    // dd($products);
    foreach ($products as $product) {
        $productData[] = [
            'id'    => $product->id,
            'title' => $product->title,
            'sku'   => $product->defaultSku,
            'price' => $product->defaultPrice,
            'url'   => $product->getUrl(),
            'type'   => $product->availableAsAddonProduct->label ?? null,
            'subtitle' => $product->type->handle,
        ];
    }
    // dd($productData);
    return $this->asJson([
        'success'  => true,
        'vendorId' => $vendor->id,
        'products' => $productData,
    ]);
}



//   public function actionFindBeCool(): Response
//     {
//     $this->requireAcceptsJson();

//         $startDate = '2025-04-07';
//         $endDate = date('Y-m-d'); // today's date

//         $regionId = 1;
//         $allDeliveries = [];

//         $apiKey = "j68vwob7ADCS'nta8dye2R86m-EdgkG,_Ol4qYm-Umm34a"; // replace with env var if needed

//         try {
//             $client = new Client([
//                 'base_uri' => 'https://api.becoolcouriers.com.au',
//                 'timeout'  => 15,
//             ]);

//             $currentDate = new \DateTime($startDate);
//             $end = new \DateTime($endDate);

//             while ($currentDate <= $end) {
//                 $formattedDate = $currentDate->format('Y-m-d');

//                 $response = $client->request('GET', "/deliveries", [
//                     'query' => [
//                         'region' => $regionId,
//                         'date'   => $formattedDate,
//                     ],
//                     'headers' => [
//                         'Accept'     => 'application/json',
//                         'X-Api-Key'  => $apiKey,
//                     ]
//                 ]);

//                 $data = json_decode($response->getBody(), true);

//                 if (!empty($data)) {
//                     $allDeliveries[$formattedDate] = $data;
//                 }

//                 $currentDate->modify('+1 day');
//             }

//             return $this->asJson([
//                 'success' => true,
//                 'data' => $allDeliveries,
//             ]);

//         } catch (\Throwable $e) {
//             Craft::error($e->getMessage(), __METHOD__);
//             return $this->asJson([
//                 'success' => false,
//                 'error' => $e->getMessage(),
//             ]);
//         }
//     }

public function actionGroupAddOns(int $farmId){

      $request = Craft::$app->getRequest();
        $groupName = trim((string)$request->getBodyParam('group_name', ''));
        $groupMax  = (int)$request->getBodyParam('group_max', 0);
        $productIds = $request->getBodyParam('product_ids', []);
        $addonsMap  = $request->getBodyParam('addons', []); // nested map

        if ($groupName === '' || !is_array($productIds) || count($productIds) === 0) {
            throw new BadRequestHttpException('Group name and at least one product are required.');
        }

        // Optional: enforce sum(units) <= group_max (if > 0)
        if ($groupMax > 0 && is_array($addonsMap)) {
            foreach ($addonsMap as $pid => $addonRows) {
                $sum = 0;
                if (is_array($addonRows)) {
                    foreach ($addonRows as $addonId => $row) {
                        $u = isset($row['units']) ? (int)$row['units'] : 0;
                        $sum += max(0, $u);
                    }
                }
                if ($sum > $groupMax) {
                    throw new BadRequestHttpException("Selected addon units ($sum) exceed group max ($groupMax) for product ID {$pid}.");
                }
            }
        }

        $db = Craft::$app->getDb();
        $transaction = $db->beginTransaction(Transaction::SERIALIZABLE);

        try {
            $created = [];

            foreach ($productIds as $productId) {
                $productId = (int)$productId;
                if ($productId <= 0) {
                    continue;
                }

                // Insert (or upsert) one group_addons row per (farm, product)
                // If you want to replace existing, do an UPSERT. Here we insert new by default.
                $db->createCommand()->insert('{{%group_addons}}', [
                    'group_name'  => $groupName,
                    'farmId'      => $farmId,
                    'productId'   => $productId,
                    'group_unit'  => max(0, $groupMax), // 0 means no limit
                    'active'      => true,
                    'portion_8'   => (bool)$request->getBodyParam('portion_8'),
                    'portion_4'   => (bool)$request->getBodyParam('portion_4'),
                    'portion_2'   => (bool)$request->getBodyParam('portion_2'),
                    'portion_1'   => (bool)$request->getBodyParam('portion_1'),
                    'dateCreated' => new Expression('NOW()'),
                    'dateUpdated' => new Expression('NOW()'),
                    'uid'         => Craft::$app->getSecurity()->generateRandomString(36),
                ])->execute();

                $groupAddonId = (int)$db->getLastInsertID();

                // Attach addons for this product (if provided)
                $addonRows = $addonsMap[$productId] ?? [];
                if (is_array($addonRows) && $groupAddonId) {
                    foreach ($addonRows as $addonProductId => $row) {
                        $addonProductId = (int)$addonProductId;
                        $units = isset($row['units']) ? (int)$row['units'] : 0;
                        $units = max(0, $units);

                        // If you want to skip zero-unit entries:
                        if ($units <= 0) {
                            continue;
                        }

                        // Optional: cap per addon against group max (if >0)
                        if ($groupMax > 0 && $units > $groupMax) {
                            $units = $groupMax;
                        }

                        $db->createCommand()->insert('{{%addons_products_unit}}', [
                            'groupAddonId'   => $groupAddonId,
                            'productAddonId' => $addonProductId, // <-- Commerce Product ID of the addon
                            'unit'           => $units,
                            'dateCreated'    => new Expression('NOW()'),
                            'dateUpdated'    => new Expression('NOW()'),
                            'uid'            => Craft::$app->getSecurity()->generateRandomString(36),
                        ])->execute();
                    }
                }

                $created[] = $groupAddonId;
            }

            $transaction->commit();

            // Redirect back (normal form) or return JSON (XHR)
            if ($request->getAcceptsJson()) {
                return $this->asJson([
                    'success' => true,
                    'created' => $created,
                ]);
            }

            Craft::$app->getSession()->setNotice('Addon group(s) created.');
            return $this->redirect($request->getReferrer() ?: Craft::$app->getUrlManager()->createUrl("v/farms/{$farmId}/group-addons"));

        } catch (\Throwable $e) {
            $transaction->rollBack();

            Craft::error('Failed to create group addons: ' . $e->getMessage(), __METHOD__);

            if ($request->getAcceptsJson()) {
                return $this->asJson([
                    'success' => false,
                    'error'   => $e->getMessage(),
                ])->setStatusCode(400);
            }

            Craft::$app->getSession()->setError('Failed to create addon group(s).');
            // Optionally pass errors to template
            return $this->redirect($request->getReferrer() ?: Craft::$app->getUrlManager()->createUrl("v/farms/{$farmId}/group-addons"));
        }
    
}


public function actionCallback(): Response
{
    // (optional) verify webhook auth header if you set one in paymentNotification
    $auth = Craft::$app->request->getHeaders()->get('Authorization');
    $secret = getenv('AZUPAY_WEBHOOK_SECRET');
    if ($secret && $auth !== $secret) {
        Craft::warning('Azupay webhook auth failed', __METHOD__);
        return $this->asJson(['ok' => false])->setStatusCode(403);
    }

    $raw = Craft::$app->request->getRawBody();
    Craft::info("Azupay callback: {$raw}", __METHOD__);
    $payload = json_decode($raw, true) ?: [];

    // --- pull fields from payload ---
    $status            = $payload['PaymentRequestStatus']['status'] ?? null;          // e.g. COMPLETE
    $paymentRequestId  = $payload['PaymentRequestStatus']['paymentRequestId'] ?? null;
    $clientTxId        = $payload['PaymentRequest']['clientTransactionId'] ?? null;   // you set this to cart/order number
    // Prefer amountReceived; fall back to requested amount if not present
    $amountReceived    = $payload['PaymentRequestStatus']['amountReceived']
                         ?? $payload['PaymentRequest']['paymentAmount']
                         ?? 0;

    if ($status !== 'COMPLETE' || !$clientTxId) {
        // nothing to do (wait for COMPLETE)
        return $this->asJson(['ok' => true]);
    }

    // Extract order ID from clientTransactionId (format: orderId_fingerprint)
    $orderId = explode('_', $clientTxId)[0];

    $order = Order::find()->id($orderId)->one();
    if (!$order) {
        Craft::warning("Azupay: order not found for number={$clientTxId}", __METHOD__);
        return $this->asJson(['ok' => true]);
    }

    $exists = (new Query())
        ->from('{{%commerce_transactions}}')
        ->where(['reference' => $paymentRequestId, 'orderId' => $order->id])
        ->exists();

    if (!$exists) {
            Craft::$app->getDb()->createCommand()->insert('{{%commerce_transactions}}', [
            'orderId'       => $order->id,
            'parentId'      => null,
            'gatewayId'     => $order->gatewayId,
            'hash'          => Craft::$app->getSecurity()->generateRandomString(12),
            'type'          => 'capture',
            'status'        => 'success',
            'amount'        => (float)$amountReceived,
            'paymentAmount' => (float)$amountReceived,
            'currency'      => $order->paymentCurrency ?: $order->currency,
            'reference'     => (string)$paymentRequestId,
            'code'          => 'azupay',
            'message'       => null,
            'response'      => null,
            'userId'        => Craft::$app->getUser()->getId(),
            'dateCreated'   => Db::prepareDateForDb(new \DateTime()),
            'dateUpdated'   => Db::prepareDateForDb(new \DateTime()),
        ])->execute();
    }
         $transactions = Commerce::getInstance()
            ->getTransactions()
            ->getAllTransactionsByOrderId($order->id);
            
        $paidTotal = 0.0;
        foreach ($transactions as $t) {
            if ($t->status === 'success') {
                if ($t->type === 'purchase') {
                    $paidTotal -= (float)$t->amount;
                } else {
                    $paidTotal += (float)$t->amount;
                }
            }
        }

        // Derive paidStatus
        $orderTotal = (float)$order->getTotalPrice();
        if ($paidTotal >= $orderTotal && $orderTotal > 0) {
            $paidStatus = Order::PAID_STATUS_PAID;      
        } elseif ($paidTotal > 0) {
            $paidStatus = Order::PAID_STATUS_PARTIAL;  
        } else {
            $paidStatus = Order::PAID_STATUS_UNPAID;   
        }

        $datePaidDb = null;
        if ($paidStatus === Order::PAID_STATUS_PAID && !$order->datePaid) {
            $datePaidDb = Db::prepareDateForDb(new \DateTime());
        }
    // --- recalc paid status (sets datePaid etc. when >= total) ---
        Craft::$app->getDb()->createCommand()->update(
            '{{%commerce_orders}}',
            array_filter([
                'totalPaid'  => $paidTotal,
                'paidStatus' => $paidStatus,
                'datePaid'   => $datePaidDb, // null keeps the column unchanged if not set
            ], static fn($v) => $v !== null),
            ['id' => $order->id]
        )->execute();


    // --- optionally mark as complete if not yet ---
    if (!$order->isCompleted) {
        $order->markAsComplete();
        Craft::$app->getElements()->saveElement($order);
    }

    Craft::info("Azupay: order {$order->number} marked paid? ".($order->isPaid ? 'yes' : 'no')." (received={$amountReceived})", __METHOD__);

    // always 200 so Azupay stops retrying
    return $this->asJson(['ok' => true]);
}


public function actionZoneToggle(int $id = null): Response
{
    $this->requirePostRequest();
    $request = Craft::$app->getRequest();

    // Vendor (farm) id from URL or ?id
    $farmId = $id ?? (int)$request->getParam('id');
    if (!$farmId) {
        throw new BadRequestHttpException('Missing farm id.');
    }

    // (Optional) auth/ownership check here if needed
    // $currentUser = Craft::$app->getUser()->getIdentity();
    // if (!$currentUser) { throw new ForbiddenHttpException('Login required'); }
    // ... add your own vendor ownership rules ...

    // JSON body
    $data = Json::decode($request->getRawBody(), true) ?? [];
   
    $zoneId = (int)($data['zoneId'] ?? 0);
    $enabled = (bool)($data['enabled'] ?? false);
    $zoneName = trim((string)($data['zoneName'] ?? '')) ?: null;

    if ($zoneId <= 0) {
        throw new BadRequestHttpException('Invalid zoneId.');
    }

    // upsert
    $db = Craft::$app->getDb();
    $now = Db::prepareDateForDb(new \DateTime());
    
    // Default rules configuration
    $defaultRules = [
        'enableDayChoice' => 1,
        'enableTimeSlotChoice' => 1,
        'disabledDays' => [],
        'lineHaulDelayDays' => 0,
        'baseCost' => 0.0,
        'perBoxCost' => 0.0,
    ];

    // Upsert vendor_zone_settings
    $db->createCommand()->upsert('{{%vendor_zone_settings}}',
        [
            'farmId'      => $farmId,
            'zoneId'      => $zoneId,
            'zoneName'    => $zoneName,
            'enabled'     => $enabled ? 1 : 0,
            'dateCreated' => $now,
            'dateUpdated' => $now,
        ],
        [
            'enabled'     => $enabled ? 1 : 0,
            'zoneName'    => $zoneName,
            'dateUpdated' => $now,
        ]
    )->execute();

    // Upsert vendor_zone_rules with default values
    $db->createCommand()->upsert('{{%vendor_zone_rules}}',
        [
            'farmId' => $farmId,
            'zoneId' => $zoneId,
            'enableDayChoice' => $defaultRules['enableDayChoice'],
            'enableTimeSlotChoice' => $defaultRules['enableTimeSlotChoice'],
            'disabledDays' => Json::encode($defaultRules['disabledDays']),
            'lineHaulDelayDays' => $defaultRules['lineHaulDelayDays'],
            'baseCost' => $defaultRules['baseCost'],
            'perBoxCost' => $defaultRules['perBoxCost'],
            'dateCreated' => $now,
            'dateUpdated' => $now,
        ],
        [
            'enableDayChoice' => $defaultRules['enableDayChoice'],
            'enableTimeSlotChoice' => $defaultRules['enableTimeSlotChoice'],
            'disabledDays' => Json::encode($defaultRules['disabledDays']),
            'lineHaulDelayDays' => $defaultRules['lineHaulDelayDays'],
            'baseCost' => $defaultRules['baseCost'],
            'perBoxCost' => $defaultRules['perBoxCost'],
            'dateUpdated' => $now,
        ]
    )->execute();

    return $this->asJson(['success' => true]);
}
    // POST /v/farms/{id}/linehaul/zone-toggle-bulk
    public function actionZoneToggleBulk(int $id = null): Response
    {
        $this->requirePostRequest();
        $request = Craft::$app->getRequest();

        $farmId = $id ?? (int)$request->getParam('id');
        if (!$farmId) {
            throw new BadRequestHttpException('Missing farm id.');
        }

        $data = Json::decode($request->getRawBody(), true) ?? [];
        $zoneIds = (array)($data['zoneIds'] ?? []);
        $enabled = (bool)($data['enabled'] ?? false);
        $zoneName = trim((string)($data['zoneName'] ?? '')) ?: null;
        if (empty($zoneIds)) {
            throw new BadRequestHttpException('zoneIds is required.');
        }

        $db = Craft::$app->getDb();
        $now = Db::prepareDateForDb(new \DateTime());

        foreach ($zoneIds as $zid) {
            $zid = (int)$zid;
            if ($zid <= 0) { continue; }

            $db->createCommand()->upsert('{{%vendor_zone_settings}}',
                [
                    'farmId'      => $farmId,
                    'zoneId'      => $zid,
                    'zoneName'    => $zoneName,
                    'enabled'     => $enabled ? 1 : 0,
                    'dateCreated' => $now,
                    'dateUpdated' => $now,
                ],
                [
                    'enabled'     => $enabled ? 1 : 0,
                    'dateUpdated' => $now,
                ]
            )->execute();
        }

        return $this->asJson(['success' => true, 'count' => count($zoneIds)]);
    }

public function actionShippingMethod(): \yii\web\Response
{
    $this->requirePostRequest();

    $req  = \Craft::$app->getRequest();
    $body = $req->getBodyParams();

    // --- incoming args (with defaults) ---
    $vendorId        = (int)($body['vendorId'] ?? 0);
    $farmId  = (int)($body['farmId'] ?? 0);
    $customerTitle = $body['customerTitle'] ?? 'Refrigerated Door to Door Delivery';
    $instructions  = array_key_exists('instructions', $body) ? $body['instructions'] : null;
    $lock          = isset($body['lock']) ? (bool)$body['lock'] : true;
    $typeHandle    = (string)($body['typeHandle'] ?? null); // e.g. 'deliveryMethod'
    $siteHandle    = (string)($body['site'] ?? null);

    if (!$vendorId) {
        return $this->asJson(['ok' => false, 'error' => 'missing_farmId']);
    }

    // --- sanitize request values to scalars ---
    $customerTitle = is_array($customerTitle) ? (string)reset($customerTitle) : (string)$customerTitle;
    if ($instructions !== null) {
        $instructions = is_array($instructions) ? (string)reset($instructions) : (string)$instructions;
    }

    $elements = \Craft::$app->getElements();
    $sections = \Craft::$app->getSections();
    $sites    = \Craft::$app->getSites();
    $fields   = \Craft::$app->getFields();

    // 1) Vendor (canonical, any site)
    /** @var \craft\elements\Entry|null $vendorCanonical */
    $vendorCanonical = \craft\elements\Entry::find()
        ->id($vendorId)
        ->section('vendors')
        ->status(null)
        ->site('*')
        ->one();

    if (!$vendorCanonical) {
        return $this->asJson(['ok' => false, 'error' => 'vendor_not_found']);
    }
     $farmCanonical = \craft\elements\Entry::find()
        ->id($farmId)
        ->section('businesses')
        ->status(null)
        ->site('*')
        ->one();

    if (!$farmCanonical) {
        return $this->asJson(['ok' => false, 'error' => 'farmId_not_found']);
    }

    // 2) Title/slug (force unique suffix to avoid collisions)
   
    $farmNameCompact = preg_replace('/\s+/', '', (string)$farmCanonical->title);
    $desiredTitleBase  = "Becool Integration {$farmNameCompact}";
    $desiredSlugBase   = \craft\helpers\StringHelper::toKebabCase('becool' . $vendorId);
    $uniqueSuffix      = '-' . strtolower(dechex(time())); // short, URL-safe, per-request
 
    $desiredSlug       = $desiredSlugBase . $uniqueSuffix;

    // 3) Section / entry type
    $section = $sections->getSectionByHandle('shippingMethods');
    if (!$section) {
        return $this->asJson(['ok' => false, 'error' => 'section_shippingMethods_missing']);
    }

    $type = null;
    foreach ($section->getEntryTypes() as $t) {
        if ($typeHandle && $t->handle === $typeHandle) { $type = $t; break; }
    }
    if (!$type) { $type = $section->getEntryTypes()[0] ?? null; }
    if (!$type) {
        return $this->asJson(['ok' => false, 'error' => 'entry_type_missing']);
    }

    // 4) Site
    $siteModel = $siteHandle ? $sites->getSiteByHandle($siteHandle) : $sites->getPrimarySite();
    if (!$siteModel) {
        return $this->asJson(['ok' => false, 'error' => 'invalid_site']);
    }

    // 5) Always create a NEW entry (no lookups, no updates)
    $entry = new \craft\elements\Entry();
    $entry->sectionId = $section->id;
    $entry->typeId    = $type->id;
    $entry->siteId    = $siteModel->id;
    $entry->enabled   = true;
    $entry->postDate  = new \DateTime();
    if (\Craft::$app->user->id) {
        $entry->authorId = \Craft::$app->user->id;
    }

    // 6) Core fields
    $entry->title = $desiredTitleBase;
    $entry->slug  = $desiredSlug;

    // 7) Ensure vendor element is from the SAME SITE as the entry variant
    /** @var \craft\elements\Entry $vendorForSite */
    $vendorForSite = $elements->getElementById($vendorCanonical->id, \craft\elements\Entry::class, $entry->siteId) ?? $vendorCanonical;

    // 8) Verify required field exists on layout
    $fieldLayout = $entry->getFieldLayout();
    $vendorFieldOnLayout = $fieldLayout?->getFieldByHandle('vendorId');
    if (!$vendorFieldOnLayout) {
        return $this->asJson([
            'ok'    => false,
            'error' => 'vendorId_field_missing_from_layout',
            'hint'  => "Add the 'vendorId' field to the '{$type->name}' entry type layout in the 'shippingMethods' section.",
        ]);
    }

    // 9) Assign vendor (relation) by **IDs** to avoid array->string issues down in Db::prepare()
    $vendorIdFieldModel = $fields->getFieldByHandle('vendorId');
    if ($vendorIdFieldModel instanceof \craft\fields\Entries) {
        $entry->setFieldValue('vendorId', [(int)$vendorForSite->id]); // IDs are safest for relation inputs
    } else {
        // Numeric/text fallback
        $entry->setFieldValue('vendorId', (int)$vendorCanonical->id);
    }

    // 10) Optional mirror index: only set when it's a scalar field (PlainText or Number) and on layout
    $vendorIdIndexField = $fields->getFieldByHandle('vendorIdIndex');
    if ($vendorIdIndexField && $fieldLayout->getFieldByHandle('vendorIdIndex')) {
        $isPlainText = $vendorIdIndexField instanceof \craft\fields\PlainText;
        $isNumber    = class_exists(\craft\fields\Number::class) && $vendorIdIndexField instanceof \craft\fields\Number;
        if ($isPlainText || $isNumber) {
            $entry->setFieldValue('vendorIdIndex', (int)$vendorCanonical->id);
        }
    }

    // 11) Other custom fields (force scalars)
    if ($fieldLayout->getFieldByHandle('customerTitle')) {
        $entry->setFieldValue('customerTitle', (string)$customerTitle);
    }
    if ($instructions !== null && $fieldLayout->getFieldByHandle('methodCustomerInstructions')) {
        $entry->setFieldValue('methodCustomerInstructions', (string)$instructions);
    }
    if ($lock && $fieldLayout->getFieldByHandle('isIntegrationLocked')) {
        $entry->setFieldValue('isIntegrationLocked', true);
    }

    // 12) Save (always INSERT a new row)
    if (!$elements->saveElement($entry)) {
        return $this->asJson([
            'ok'     => false,
            'error'  => 'save_failed',
            'errors' => $entry->getErrors(),
            'debug'  => [
                'siteId'                => (int)$entry->siteId,
                'vendorCanonicalId'     => (int)$vendorCanonical->id,
                'vendorForSiteId'       => (int)$vendorForSite->id,
                'vendorForSiteEnabled'  => (bool)$vendorForSite->enabled,
                'vendorFieldClass'      => $vendorIdFieldModel ? get_class($vendorIdFieldModel) : null,
            ],
        ]);
    }

    return $this->asJson([
        'ok'        => true,
        'id'        => (int)$entry->id,
        'title'     => $entry->title,
        'slug'      => $entry->slug,
        'cpEditUrl' => $entry->cpEditUrl,
        'siteId'    => (int)$entry->siteId,
        'hint'      => ($vendorIdFieldModel instanceof \craft\fields\Entries)
            ? "Created new shipping method; vendorId stored as relation (IDs) in the same site."
            : "Created new shipping method; vendorId stored as numeric/text.",
    ]);
}

public function actionShippingQuote(): Response
{
    $this->requirePostRequest();
    $this->response->format = Response::FORMAT_JSON;

    $payload = Craft::$app->getRequest()->getBodyParams();

    $shippingType = $payload['shippingType'] ?? 'delivery';
    if ($shippingType !== 'delivery') {
        return $this->asJson([
            'ok' => true,
            'shippingCost' => 0,
            'breakdown' => [],
        ]);
    }

    $qty     = (int)($payload['qty'] ?? 0);
    $portion = $payload['portion'] ?? null;

    // ✅ Query product by ID
    $productId = (int)($payload['productId'] ?? 0);
    if ($productId <= 0) {
        return $this->asJson([
            'ok' => false,
            'shippingCost' => 0,
            'error' => 'Product ID missing',
        ]);
    }

    if ($qty <= 0) {
        return $this->asJson([
            'ok' => false,
            'shippingCost' => 0,
            'error' => 'Invalid quantity',
        ]);
    }

    // Optional: if multi-site, allow siteId
    $siteId = isset($payload['siteId']) ? (int)$payload['siteId'] : null;

    $productQuery = Product::find()
        ->id($productId)
        ->status(null);

    if ($siteId) {
        $productQuery->siteId($siteId);
    }

    // If productPortionControl is a relation field, eager load helps
    $product = $productQuery->one();

    if (!$product) {
        return $this->asJson([
            'ok' => false,
            'shippingCost' => 0,
            'error' => 'Product not found',
        ]);
    }

    // Process shipping method
    $shippingMethod = $payload['shippingMethod'] ?? null;

    if (is_string($shippingMethod)) {
        $decoded = json_decode($shippingMethod, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            $shippingMethod = $decoded;
        }
    }

    if (!$shippingMethod || !is_array($shippingMethod)) {
        return $this->asJson([
            'ok' => false,
            'shippingCost' => 0,
            'error' => 'Shipping method missing',
        ]);
    }

    $zone  = $shippingMethod['zone'] ?? [];
    $base  = (float)($zone['cost'] ?? ($shippingMethod['price'] ?? 0));
    $extra = (float)($zone['additionalItemCost'] ?? 0);

    // ✅ Use your existing product-based function
    $nPerUnit = $this->boxesForProduct($product, $portion);
    $boxes    = max(1, $nPerUnit * $qty);

    $shippingCost = $base + max(0, $boxes - 1) * $extra;
    $shippingCost = round($shippingCost, 2);

    $breakdown = [[
        'qty'       => $qty,
        'portion'   => $portion,
        'nPerUnit'  => $nPerUnit,
        'boxes'     => $boxes,
        'base'      => $base,
        'extra'     => $extra,
        'lineTotal' => $shippingCost,
    ]];

    return $this->asJson([
        'ok' => true,
        'shippingCost' => $shippingCost,
        'breakdown' => $breakdown,
        'type' => $product->type->handle ?? null,
        'productId' => $productId,
    ]);
}

/**
 * Boxes per ONE unit of product from product data
 */
    private function boxesForProduct($product, $portion): int
    {
        if (!$product) {
            return 1;
        }

        $type = $product->type->handle ?? null;

        if (in_array($type, ['productBox', 'normalProduct'], true)) {
            return (int)($product->numberOfBox ?? 1);
        }

        if ($type === 'wholeAnimal') {
            $block = $product->productPortionControl->one(); // first/only block
            if (!$block) {
                return 1;
            }
            switch ((int)$portion) {
                case 1: return (int)($block->portion1boxes ?? 1);
                case 2: return (int)($block->portion2boxes ?? 1);
                case 4: return (int)($block->portion4boxes ?? 1);
                case 8: return (int)($block->portion8boxes ?? 1);
                default: return 1;
            }
        }

        return 1;
    }

    /**
     * Calculate shipping for cart based on current quantities
     */
    public function actionCartShippingQuote(): Response
    {
        $this->requirePostRequest();
        $this->response->format = Response::FORMAT_JSON;

        $payload = Craft::$app->getRequest()->getBodyParams();
        $cartId = $payload['cartId'] ?? null;
        $lineItems = $payload['lineItems'] ?? [];

        if (!$cartId) {
            return $this->asJson([
                'ok' => false,
                'shippingCost' => 0,
                'error' => 'Cart ID missing',
            ]);
        }

        // Get the cart
        $cart = \craft\commerce\elements\Order::find()
            ->id($cartId)
            ->isCompleted(false)
            ->one();

        if (!$cart) {
            return $this->asJson([
                'ok' => false,
                'shippingCost' => 0,
                'error' => 'Cart not found',
            ]);
        }

        // Group line items by farm and shipping method
        $farmGroups = [];
        $totalShipping = 0;

        foreach ($cart->getLineItems() as $li) {
            $opts = $li->getOptions() ?? [];

            // Debug: Log what's in options
            \Craft::info("Line item {$li->id} ({$li->sku}) options: " . json_encode([
                'hasShippingMethod' => isset($opts['shippingMethod']),
                'hasShippingCost' => isset($opts['shippingCost']),
                'hasShippingBreakdown' => isset($opts['shippingBreakdown']),
                'shippingType' => $opts['shippingType'] ?? 'not set',
            ]), 'cart-shipping');

            // Skip pickup
            if (($opts['shippingType'] ?? 'delivery') === 'pickup') {
                continue;
            }

            // Find updated quantity from payload
            $updatedQty = $li->qty;
            foreach ($lineItems as $item) {
                if ($item['id'] == $li->id) {
                    $updatedQty = max(1, (int)$item['qty']);
                    break;
                }
            }

            // Try to get shipping method from options
            $shippingMethod = $opts['shippingMethod'] ?? null;
            if (is_string($shippingMethod)) {
                $decoded = json_decode($shippingMethod, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $shippingMethod = $decoded;
                }
            }

            // If no shipping method found, check if we have shippingBreakdown from when item was added
            if (!$shippingMethod) {
                // Try to extract from breakdown
                $breakdown = $opts['shippingBreakdown'] ?? null;
                if (is_string($breakdown)) {
                    $decoded = json_decode($breakdown, true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $breakdown = $decoded;
                    }
                }

                // If we have breakdown, extract base and extra costs from first item
                if (is_array($breakdown) && !empty($breakdown)) {
                    $firstBreakdown = $breakdown[0];
                    $shippingMethod = [
                        'zone' => [
                            'cost' => $firstBreakdown['base'] ?? 0,
                            'additionalItemCost' => $firstBreakdown['extra'] ?? 0,
                        ]
                    ];
                }
            }

            if (!$shippingMethod) {
                \Craft::warning("No shipping method found for line item {$li->id} (SKU: {$li->sku})", 'cart-shipping');
                continue;
            }

            // Get farm ID for grouping
            $purchasable = $li->getPurchasable();
            $product = method_exists($purchasable, 'getProduct') ? $purchasable->getProduct() : null;
            $farmId = $product && $product->farmId ? ($product->farmId->one()->id ?? 0) : 0;

            // Group by farm and shipping method
            $groupKey = $farmId . '_' . ($opts['shippingMethodId'] ?? 'default');

            if (!isset($farmGroups[$groupKey])) {
                $farmGroups[$groupKey] = [
                    'farmId' => $farmId,
                    'shippingMethod' => $shippingMethod,
                    'totalBoxes' => 0,
                ];
            }

            $portion = $opts['portion'] ?? null;
            $nPerUnit = $this->boxesForProduct($product, $portion);
            $boxes = max(1, $nPerUnit * $updatedQty);

            $farmGroups[$groupKey]['totalBoxes'] += $boxes;
        }

        // If no farm groups found, return 0
        if (empty($farmGroups)) {
            \Craft::warning("No shipping groups found for cart {$cartId}", 'cart-shipping');
            return $this->asJson([
                'ok' => true,
                'shippingCost' => 0,
                'breakdown' => [],
                'message' => 'No delivery items found in cart',
            ]);
        }

        // Calculate shipping per farm group
        foreach ($farmGroups as $group) {
            $zone = $group['shippingMethod']['zone'] ?? ($group['shippingMethod']['_raw']['zone'] ?? []);
            $base = (float)($zone['cost'] ?? 0);
            $extra = (float)($zone['additionalItemCost'] ?? 0);

            $totalBoxes = $group['totalBoxes'];

            // Calculate shipping based on total boxes for this farm
            $farmShipping = $base + max(0, $totalBoxes - 1) * $extra;
            $totalShipping += $farmShipping;
        }

        \Craft::info("Cart {$cartId} shipping recalculated: \${$totalShipping} for " . count($farmGroups) . " farm groups", 'cart-shipping');

        return $this->asJson([
            'ok' => true,
            'shippingCost' => round($totalShipping, 2),
            'breakdown' => array_values($farmGroups),
        ]);
    }

    public function actionMarkOrderPaid(): Response
    {
        $this->requirePostRequest();
      

        $req = Craft::$app->getRequest();
        $orderId = $req->getBodyParam('orderId');
        $orderNumber = $req->getBodyParam('orderNumber');

        if (!$orderId && !$orderNumber) {
            return $this->asJson(['ok' => false, 'error' => 'Missing orderId or orderNumber'])->setStatusCode(400);
        }

        /** @var Order|null $order */
        $order = $orderId
            ? Order::find()->id((int)$orderId)->status(null)->one()
            : Order::find()->number((string)$orderNumber)->status(null)->one();

        if (!$order) {
            return $this->asJson(['ok' => false, 'error' => 'Order not found'])->setStatusCode(404);
        }

        if ($order->getPaidStatus() === Order::PAID_STATUS_PAID && $order->isCompleted) {
            return $this->asJson([
                'ok' => true,
                'orderId' => $order->id,
                'paidStatus' => $order->getPaidStatus(),
                'completed' => (bool)$order->isCompleted,
            ]);
        }

        if (!$order->gatewayId) {
            $gateways = Commerce::getInstance()->getGateways()->getAllGateways();
            foreach ($gateways as $gateway) {
                if ($gateway->handle === 'manual') {
                    $order->gatewayId = (int)$gateway->id;
                    break;
                }
            }
            if (!$order->gatewayId && !empty($gateways)) {
                $order->gatewayId = (int)$gateways[0]->id;
            }
        }

        $reference = 'manual-' . $order->number;
        $existingTx = (new Query())
            ->from('{{%commerce_transactions}}')
            ->where(['orderId' => $order->id, 'reference' => $reference])
            ->exists();

        if (!$existingTx) {
            $orderTotal = (float)$order->getTotalPrice();
            $orderCurrency = $order->currency;
            $paymentCurrency = $order->paymentCurrency ?: $orderCurrency;

            $tx = new CommerceTransaction();
            $tx->orderId         = (int)$order->id;
            $tx->gatewayId       = (int)($order->gatewayId ?? 0);
            $tx->type            = TransactionRecord::TYPE_PURCHASE;
            $tx->status          = TransactionRecord::STATUS_SUCCESS;
            $tx->amount          = $orderTotal;
            $tx->paymentAmount   = $orderTotal;
            $tx->currency        = $orderCurrency;
            $tx->paymentCurrency = $paymentCurrency;
            $tx->paymentRate     = 1.0;
            $tx->reference       = $reference;
            $tx->message         = 'Manual mark paid';

            if (!Commerce::getInstance()->getTransactions()->saveTransaction($tx)) {
                Craft::error('[ManualPaid] saveTransaction failed: ' . Json::encode($tx->getErrors()), __METHOD__);
                return $this->asJson(['ok' => false, 'error' => 'Failed to save transaction'])->setStatusCode(500);
            }
        }

        $order->setTransactions(null);
        $order->updateOrderPaidInformation();

        if (!$order->isCompleted && $order->getPaidStatus() === Order::PAID_STATUS_PAID) {
            Commerce::getInstance()->getOrders()->completeOrder($order);
        }

        return $this->asJson([
            'ok' => true,
            'orderId' => $order->id,
            'paidStatus' => $order->getPaidStatus(),
            'completed' => (bool)$order->isCompleted,
        ]);
    }

    public function actionBackfillOrderList(): Response
    {
        $this->requirePostRequest();
     
        $req = Craft::$app->getRequest();
        $orderId = $req->getBodyParam('orderId');
        $orderNumber = $req->getBodyParam('orderNumber');
        $limit = max(1, (int)$req->getBodyParam('limit', 50));

        $processed = 0;
        $skipped = 0;

        if ($orderId || $orderNumber) {
            /** @var Order|null $order */
            $order = $orderId
                ? Order::find()->id((int)$orderId)->status(null)->one()
                : Order::find()->number((string)$orderNumber)->status(null)->one();

            if (!$order) {
                return $this->asJson(['ok' => false, 'error' => 'Order not found'])->setStatusCode(404);
            }
            if (!$order->isCompleted) {
                return $this->asJson(['ok' => false, 'error' => 'Order is not completed'])->setStatusCode(400);
            }

            $order->trigger(Order::EVENT_AFTER_COMPLETE_ORDER);
            $processed = 1;
        } else {
            $orderIds = (new Query())
                ->select('co.id')
                ->from('{{%commerce_orders}} co')
                ->leftJoin('{{%hc_wc_orderlists}} hw', 'hw.orderId = co.id')
                ->where(['co.isCompleted' => 1])
                ->andWhere(['hw.orderId' => null])
                ->limit($limit)
                ->column();

            foreach ($orderIds as $id) {
                $order = Order::find()->id((int)$id)->status(null)->one();
                if (!$order || !$order->isCompleted) {
                    $skipped++;
                    continue;
                }
                $order->trigger(Order::EVENT_AFTER_COMPLETE_ORDER);
                $processed++;
            }
        }

        return $this->asJson([
            'ok' => true,
            'processed' => $processed,
            'skipped' => $skipped,
        ]);
    }

    /**
     * Generate a Craft activation URL and send via our styled MJML template.
     */
    private function sendStyledActivationEmail(\craft\elements\User $user): void
    {
        $activationUrl = Craft::$app->getUsers()->getActivationUrl($user);

        $view = Craft::$app->getView();
        $templateMode = $view->getTemplateMode();
        $view->setTemplateMode($view::TEMPLATE_MODE_SITE);

        $html = $view->renderTemplate('_email/activation_email', [
            'user' => $user,
            'link' => $activationUrl,
        ]);

        $view->setTemplateMode($templateMode);

        $result = Craft::$app->getMailer()
            ->compose()
            ->setTo($user->email)
            ->setSubject('Activate your Farmer to Fridge account')
            ->setHtmlBody($html)
            ->send();

        if (!$result) {
            throw new \Exception('Mailer returned false');
        }
    }

}

