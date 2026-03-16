<?php

namespace modules\hacmod\controllers;

use Craft;
use craft\web\Controller;
use yii\web\Response;
use Brevo\Client\Configuration as BrevoConfig;
use Brevo\Client\Api\TransactionalEmailsApi;
use Brevo\Client\Model\SendSmtpEmail;
use Brevo\Client\ApiException; // <-- lets us read Brevo's API response

class ContactController extends Controller
{
    protected array|int|bool $allowAnonymous = true;

    /**
     * Handle contact form submission
     */
    public function actionSubmit(): Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();

        try {
            // 1) Gather input
            $firstName = trim((string)$request->getBodyParam('first_name'));
            $lastName  = trim((string)$request->getBodyParam('last_name'));
            $email     = trim((string)$request->getBodyParam('email'));
            $phone     = trim((string)$request->getBodyParam('phone'));
            $subject   = (string)$request->getBodyParam('subject');
            $message   = trim((string)$request->getBodyParam('message'));
            $privacy   = (bool)$request->getBodyParam('privacy');

            // 2) Validate
            $errors = [];
            if ($firstName === '') $errors[] = 'First name is required';
            if ($lastName === '')  $errors[] = 'Last name is required';
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Valid email address is required';
            if ($subject === '')   $errors[] = 'Subject is required';
            if ($message === '')   $errors[] = 'Message is required';
            if (!$privacy)         $errors[] = 'You must agree to the privacy policy';

            if (!empty($errors)) {
                return $this->asJson(['success' => false, 'errors' => $errors]);
            }

        $fullName = $firstName . ' ' . $lastName;

        $subjectLabels = [
            'general'  => 'General Inquiry',
            'support'  => 'Customer Support',
            'vendor'   => 'Vendor Inquiry',
            'feedback' => 'Feedback',
            'other'    => 'Other',
        ];
        $subjectLabel = $subjectLabels[$subject] ?? $subject;

            // 3) Send email to site admin
        $craft = Craft::$app->getMailer()
            ->compose()
            ->setTo('customersupport@farmertofridge.com.au')
            ->setReplyTo([$email => $fullName])
            ->setSubject("{$firstName} has a \"{$subjectLabel}\" question")
            ->setHtmlBody(Craft::$app->getView()->renderTemplate(
                '_email/contact',
                [
                    'firstName'    => $firstName,
                    'lastName'     => $lastName,
                    'fullName'     => $fullName,
                    'email'        => $email,
                    'phone'        => $phone,
                    'subject'      => $subjectLabel,
                    'message'      => $message,
                ]
            ))
            ->send();
                
            return $this->asJson(['success' => true]);

        } catch (\Throwable $e) {
            Craft::error('Contact form submission error: ' . $e->getMessage(), __METHOD__);
            return $this->asJson(['success' => false, 'errors' => ['An unexpected error occurred. Please try again later.']]);
        }
    }
    /**
     * Get customer email template (fallback)
     */
    private function getCustomerEmailTemplate($firstName, $subject, $message): string
    {
        return <<<HTML
            <!DOCTYPE html>
            <html>
            <head>
                <meta charset="utf-8">
                <style>
                    body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
                    .container { max-width: 600px; margin: 0 auto; padding: 20px; }
                    .header { background: linear-gradient(to right, #166534, #16a34a); color: white; padding: 30px; text-align: center; border-radius: 8px 8px 0 0; }
                    .content { background: #f9fafb; padding: 30px; border: 1px solid #e5e7eb; border-radius: 0 0 8px 8px; }
                    .footer { background: #f3f4f6; padding: 15px; text-align: center; }
                </style>
            </head>
            <body>
                <div class="container">
                    <div class="header">
                        <h1>Thank You, {$firstName}!</h1>
                        <p>We've received your message and will get back to you as soon as possible.</p>
                    </div>
                    <div class="content">
                        <h2>Your Inquiry:</h2>
                        <p><strong>Subject:</strong> {$subject}</p>
                        <p><strong>Message:</strong></p>
                        <p>{$message}</p>
                    </div>
                    <div class="footer">
                        <p>Farmer to Fridge</p>
                        <p><a href="https://www.farmertofridge.com.au/privacy">Privacy Policy</a></p>
                    </div>
                </div>
            </body>
            </html>
            HTML;
                }
}
