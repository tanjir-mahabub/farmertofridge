<?php
namespace app\services;
namespace modules\custommodule\services;
 
use Yii;
use yii\base\Component;
use SendinBlue\Client\Configuration;
use SendinBlue\Client\Api\ContactsApi;
use GuzzleHttp\Client;
use craft\helpers\App;
 
class BrevoService extends Component
{
    private $apiInstance;
 
    public function init()
    {
        $apiKey = App::env('BREVO_API_KEY');
        if (!$apiKey) {
            throw new \RuntimeException('BREVO_API_KEY is not set.');
        }

        $config = Configuration::getDefaultConfiguration()->setApiKey('api-key', $apiKey);
        $this->apiInstance = new ContactsApi(
            new Client(),
            $config
        );
    }
 
    public function createContact($email, $attributes)
    {
        $contact = new \SendinBlue\Client\Model\CreateContact([
            'email' => $email,
            'attributes' => $attributes
        ]);
 
        // try {
            $result = $this->apiInstance->createContact($contact);
            return $result;
        // } catch (Exception $e) {
        //     Yii::error('Exception when calling ContactsApi->createContact: ' . $e->getMessage(), __METHOD__);
        //     return null;
        // }
    }
}
