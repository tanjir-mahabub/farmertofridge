<?php
namespace modules\brevo;

use Craft;
use yii\base\Module as BaseModule;
use Brevo\Client\Configuration;
use Brevo\Client\Api\TransactionalEmailsApi;
use Brevo\Client\Api\ContactsApi;
use Brevo\Client\Model\SendSmtpEmail;
use Brevo\Client\Model\CreateContact;
use Brevo\Client\Model\UpdateContact;
use craft\helpers\App;
use GuzzleHttp\Client;

class Module extends BaseModule
{
    private const API_KEY_ENV = 'BREVO_API_KEY';
    
    public function init()
    {
        parent::init();
        Craft::setAlias('@modules/brevo', __DIR__);
    }

    /**
     * Get configured Brevo API configuration
     */
    private static function getConfig(): Configuration
    {
        $apiKey = App::env(self::API_KEY_ENV);
        if (!$apiKey) {
            throw new \RuntimeException(self::API_KEY_ENV . ' is not set.');
        }

        return Configuration::getDefaultConfiguration()->setApiKey('api-key', $apiKey);
    }

    /**
     * Send email via Brevo
     */
    public static function sendBrevoEmail(array $params): bool
    {
        try {
            Craft::info('[BREVO] Sending email to: ' . json_encode($params['to'] ?? []) . ' | Subject: ' . ($params['subject'] ?? 'N/A'), __METHOD__);
            
            $apiInstance = new TransactionalEmailsApi(
                new Client(),
                self::getConfig()
            );

            // Prepare email - ensure all required fields are present
            $emailData = [
                'to' => $params['to'] ?? [],
                'sender' => $params['sender'] ?? ['email' => 'nenad.halfacow@gmail.com', 'name' => 'Farmer to Fridge'],
                'subject' => $params['subject'] ?? '',
            ];
            
            // Add content - either HTML or template
            if (!empty($params['templateId'])) {
                $emailData['templateId'] = $params['templateId'];
                if (!empty($params['templateParams'])) {
                    $emailData['params'] = $params['templateParams'];
                }
            } else {
                // Use HTML content and create text version
                $htmlContent = $params['htmlContent'] ?? '';
                $emailData['htmlContent'] = $htmlContent;
                
                // Create plain text version from HTML
                $textContent = strip_tags($htmlContent);
                $textContent = preg_replace('/\s+/', ' ', $textContent);
                $textContent = trim($textContent);
                
                if (!empty($textContent)) {
                    $emailData['textContent'] = $textContent;
                }
            }
            
            // Only add optional fields if they have values
            if (!empty($params['cc'])) {
                $emailData['cc'] = $params['cc'];
            }
            
            $sendSmtpEmail = new SendSmtpEmail($emailData);
            
            Craft::info('[BREVO] Email data prepared: ' . json_encode($emailData), __METHOD__);

            // Send email
            $result = $apiInstance->sendTransacEmail($sendSmtpEmail);
            
            Craft::info('[BREVO] ✅ Email sent successfully: ' . json_encode($result), __METHOD__);
            return true;
            
        } catch (\Exception $e) {
            $errorMessage = '[BREVO] ❌ Email failed: ' . $e->getMessage();
            
            // Try to get more detailed error information
            if (method_exists($e, 'getResponse') && $e->getResponse()) {
                $response = $e->getResponse();
                $errorMessage .= ' | Response: ' . $response->getBody()->getContents();
            }
            
            $errorMessage .= ' | Code: ' . $e->getCode() . ' | File: ' . $e->getFile() . ' | Line: ' . $e->getLine();
            
            Craft::error($errorMessage, __METHOD__);
            
            // Log the email data that failed for debugging
            Craft::error('[BREVO] Failed email data: ' . json_encode($emailData ?? []), __METHOD__);
            
            return false;
        }
    }

    /**
     * Create or update contact in Brevo and add to automation
     * This triggers Brevo automation workflows
     */
    public static function addContactToAutomation(array $contactData): bool
    {
        try {
            Craft::info('[BREVO_CONTACT] Adding/updating contact: ' . $contactData['email'] . ' | Attributes: ' . json_encode($contactData['attributes'] ?? []) . ' | Lists: ' . json_encode($contactData['listIds'] ?? []), __METHOD__);
            
            $apiInstance = new ContactsApi(
                new Client(),
                self::getConfig()
            );

            // Prepare contact data
            $createContactData = [
                'email' => $contactData['email'],
                'attributes' => $contactData['attributes'] ?? [],
                'listIds' => $contactData['listIds'] ?? [], // Add to lists to trigger automation
                'updateEnabled' => true // Update if contact exists
            ];
            
            $createContact = new CreateContact($createContactData);

            try {
                // Try to create contact
                Craft::info('[BREVO_CONTACT] Attempting to create new contact...', __METHOD__);
                $result = $apiInstance->createContact($createContact);
                Craft::info('[BREVO_CONTACT] ✅ Contact created successfully: ' . $contactData['email'] . ' | Result: ' . json_encode($result), __METHOD__);
            } catch (\Exception $e) {
                // If contact exists, update it
                if (strpos($e->getMessage(), 'Contact already exist') !== false || strpos($e->getMessage(), 'already exists') !== false) {
                    Craft::info('[BREVO_CONTACT] Contact exists, updating...', __METHOD__);
                    $updateContact = new UpdateContact([
                        'attributes' => $contactData['attributes'] ?? [],
                        'listIds' => $contactData['listIds'] ?? []
                    ]);
                    // Brevo SDK expects (body, identifier, identifierType)
                    $apiInstance->updateContact($updateContact, $contactData['email']);
                    Craft::info('[BREVO_CONTACT] ✅ Contact updated successfully: ' . $contactData['email'], __METHOD__);
                } else {
                    Craft::error('[BREVO_CONTACT] ❌ Unexpected error: ' . $e->getMessage(), __METHOD__);
                    throw $e;
                }
            }

            return true;
            
        } catch (\Exception $e) {
            Craft::error('[BREVO_CONTACT] ❌ Failed: ' . $e->getMessage() . ' | Code: ' . $e->getCode() . ' | File: ' . $e->getFile() . ' | Line: ' . $e->getLine(), __METHOD__);
            return false;
        }
    }

    /**
     * Track custom event to trigger automation workflows
     * Updated with correct format and fallback to contact update
     */
    public static function trackEvent(string $email, string $eventName, array $eventData = []): bool
    {
        try {
            Craft::info('[BREVO_EVENT] Tracking event: ' . $eventName . ' for ' . $email . ' | Data: ' . json_encode($eventData), __METHOD__);
            
            // Method 1: Try Events API with corrected format
            $eventSuccess = self::trackEventDirect($email, $eventName, $eventData);
            
            if ($eventSuccess) {
                return true;
            }
            
            // Method 2: Fallback to contact update approach
            Craft::info('[BREVO_EVENT] Events API failed, trying contact update approach...', __METHOD__);
            return self::trackEventViaContact($email, $eventName, $eventData);
            
        } catch (\Exception $e) {
            Craft::error('[BREVO_EVENT] ❌ Failed: ' . $e->getMessage() . ' | Code: ' . $e->getCode() . ' | File: ' . $e->getFile() . ' | Line: ' . $e->getLine(), __METHOD__);
            return false;
        }
    }

    /**
     * Direct Events API call with corrected format
     */
    private static function trackEventDirect(string $email, string $eventName, array $eventData = []): bool
    {
        try {
            $client = new Client();
            
            // Corrected format for Brevo Events API
            $data = [
                'event_name' => $eventName,
                'identifiers' => [
                    'email_id' => $email // Use 'email_id' instead of 'email'
                ],
                // contact_properties must be scalar values only
                'contact_properties' => [
                    'EMAIL' => $email,
                    'EVENT_TIMESTAMP' => date('c'),
                ],
                // event_properties can include structured data (arrays/objects)
                'event_properties' => $eventData,
            ];

            Craft::info('[BREVO_EVENT] Sending direct event with corrected format...', __METHOD__);
            
            $apiKey = App::env(self::API_KEY_ENV);
            if (!$apiKey) {
                throw new \RuntimeException(self::API_KEY_ENV . ' is not set.');
            }

            $response = $client->post('https://api.brevo.com/v3/events', [
                'headers' => [
                    'api-key' => $apiKey,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json'
                ],
                'json' => $data
            ]);

            $statusCode = $response->getStatusCode();
            $body = $response->getBody()->getContents();

            Craft::info('[BREVO_EVENT] ✅ Direct event tracked successfully: ' . $eventName . ' for ' . $email . ' | Status: ' . $statusCode . ' | Response: ' . $body, __METHOD__);
            return true;
            
        } catch (\Exception $e) {
            Craft::info('[BREVO_EVENT] Direct event failed: ' . $e->getMessage(), __METHOD__);
            return false;
        }
    }

    /**
     * Track event via contact update (alternative approach)
     */
    private static function trackEventViaContact(string $email, string $eventName, array $eventData = []): bool
    {
        try {
            $apiInstance = new ContactsApi(
                new Client(),
                self::getConfig()
            );

            // Flatten event data for contact attributes
            $attributes = [
                'LAST_EVENT' => $eventName,
                'LAST_EVENT_TIME' => date('Y-m-d H:i:s'),
            ];

            // Add cart-specific attributes for cart_updated event
            if ($eventName === 'cart_updated') {
                $attributes['CART_ABANDONED'] = true;
                $attributes['CART_UPDATED_AT'] = date('Y-m-d H:i:s');
                
                if (isset($eventData['cartId'])) {
                    $attributes['CART_ID'] = (string)$eventData['cartId'];
                }
                if (isset($eventData['total'])) {
                    $attributes['CART_TOTAL'] = (float)$eventData['total'];
                }
                if (isset($eventData['currency'])) {
                    $attributes['CART_CURRENCY'] = (string)$eventData['currency'];
                }
                if (isset($eventData['itemCount'])) {
                    $attributes['CART_ITEM_COUNT'] = (int)$eventData['itemCount'];
                }
                if (isset($eventData['hoursAbandoned'])) {
                    $attributes['CART_HOURS_ABANDONED'] = (float)$eventData['hoursAbandoned'];
                }
            }

            $updateContact = new UpdateContact([
                'attributes' => $attributes
            ]);

            Craft::info('[BREVO_EVENT] Updating contact attributes for automation trigger...', __METHOD__);
            
            // Brevo SDK expects (body, identifier, identifierType)
            $apiInstance->updateContact($updateContact, $email);
            
            Craft::info('[BREVO_EVENT] ✅ Contact updated successfully for ' . $email . ' | Event: ' . $eventName, __METHOD__);
            return true;
            
        } catch (\Exception $e) {
            Craft::error('[BREVO_EVENT] ❌ Contact update failed: ' . $e->getMessage(), __METHOD__);
            return false;
        }
    }

    /**
     * Track event with specific format for Brevo automation
     * Sends data in the exact format: {event_name, identifiers, contact_properties}
     */
    public static function trackEventWithFormat(array $data): bool
    {
        try {
            Craft::info('[BREVO_EVENT_FORMAT] Sending formatted event data: ' . json_encode($data), __METHOD__);
            
            $client = new Client();

            $apiKey = App::env(self::API_KEY_ENV);
            if (!$apiKey) {
                throw new \RuntimeException(self::API_KEY_ENV . ' is not set.');
            }

            // Send event to Brevo with exact format
            $response = $client->post('https://api.brevo.com/v3/events', [
                'headers' => [
                    'api-key' => $apiKey,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json'
                ],
                'json' => $data
            ]);

            $statusCode = $response->getStatusCode();
            $body = $response->getBody()->getContents();
            
            Craft::info('[BREVO_EVENT_FORMAT] ✅ Event sent successfully | Status: ' . $statusCode . ' | Response: ' . $body, __METHOD__);
            return true;
            
        } catch (\Exception $e) {
            Craft::error('[BREVO_EVENT_FORMAT] ❌ Failed: ' . $e->getMessage() . ' | Code: ' . $e->getCode() . ' | File: ' . $e->getFile() . ' | Line: ' . $e->getLine(), __METHOD__);
            return false;
        }
    }
}
