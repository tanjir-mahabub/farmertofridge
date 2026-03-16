<?php

namespace modules\twofactor;

use Craft;
use craft\elements\User;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\helpers\UrlHelper;
use craft\web\UrlManager;
use modules\twofactor\behaviors\TwoFactorBehavior;
use modules\twofactor\services\TotpService;
use yii\base\Event;
use yii\base\Module as BaseModule;

/**
 * TwoFactor Module
 *
 * Provides TOTP-based Two-Factor Authentication for Craft CMS Control Panel users.
 *
 * @property TotpService $totp
 */
class Module extends BaseModule
{
    /**
     * @var Module
     */
    public static $instance;

    /**
     * @inheritdoc
     */
    public function init()
    {
        parent::init();
        
        Craft::setAlias('@modules/twofactor', __DIR__);
        
        self::$instance = $this;

        // Set the controllerNamespace based on whether this is a console or web request
        if (Craft::$app->request->isConsoleRequest) {
            $this->controllerNamespace = 'modules\\twofactor\\console\\controllers';
        } else {
            $this->controllerNamespace = 'modules\\twofactor\\controllers';
        }



        // Check if required dependencies are installed
        if (!class_exists('PragmaRX\Google2FA\Google2FA')) {
            Craft::warning('TwoFactor module: Google2FA library not found. Run "composer update" to install dependencies.', __METHOD__);
            return;
        }

        // Register services
        $this->setComponents([
            'totp' => TotpService::class,
        ]);

        // Attach 2FA behavior to User elements
        Event::on(
            User::class,
            User::EVENT_INIT,
            function(Event $event) {
                /** @var User $user */
                $user = $event->sender;
                $user->attachBehavior('twoFactor', TwoFactorBehavior::class);
            }
        );

        // Register CP routes for admin panel access
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function (RegisterUrlRulesEvent $event) {
                // User 2FA routes
                $event->rules['two-factor/setup'] = 'twofactor/setup/index';
                $event->rules['two-factor/setup/enable'] = 'twofactor/setup/enable';
                $event->rules['two-factor/setup/verify'] = 'twofactor/setup/verify';
                $event->rules['two-factor/setup/disable'] = 'twofactor/setup/disable';
                $event->rules['two-factor/verify'] = 'twofactor/verify/index';
                $event->rules['two-factor/verify/check'] = 'twofactor/verify/check';
                
                // Email verification routes
                $event->rules['two-factor/verify-email'] = 'twofactor/email-verify/index';
                $event->rules['two-factor/verify-email/check'] = 'twofactor/email-verify/check';
                $event->rules['two-factor/verify-email/resend'] = 'twofactor/email-verify/resend';
                
                // Post-verification redirect  
                $event->rules['login/redirect'] = 'twofactor/redirect/index';
                
                // Admin-only 2FA management routes
                $event->rules['two-factor/admin'] = 'twofactor/admin/index';
                $event->rules['two-factor/admin/save'] = 'twofactor/admin/save';
                $event->rules['two-factor/admin/stats'] = 'twofactor/admin/stats';
                $event->rules['two-factor/admin/test-email'] = 'twofactor/admin/test-email';
            }
        );
        
        // Register module templates for CP
        Event::on(
            \craft\web\View::class,
            \craft\web\View::EVENT_REGISTER_CP_TEMPLATE_ROOTS,
            function (\craft\events\RegisterTemplateRootsEvent $event) {
                $event->roots['twofactor'] = __DIR__ . '/templates';
            }
        );

        // Register utility
        Event::on(
            \craft\services\Utilities::class,
            \craft\services\Utilities::EVENT_REGISTER_UTILITY_TYPES,
            function (\craft\events\RegisterComponentTypesEvent $event) {
                $event->types[] = \modules\twofactor\utilities\TwoFactorUtility::class;
            }
        );

        // Register navigation through template event
        Event::on(
            \craft\web\View::class,
            \craft\web\View::EVENT_END_BODY,
            function() {
                if (Craft::$app->getRequest()->getIsCpRequest()) {
                    $currentUser = Craft::$app->getUser()->getIdentity();
                    if ($currentUser && $currentUser->admin && strpos(Craft::$app->getRequest()->getUrl(), '/admin') === 0) {
                        Craft::$app->getView()->registerJs('
                            $(document).ready(function() {
                                if ($("nav#nav").length) {
                                    var navHtml = \'<li><a href="/admin/two-factor/admin"><span class="icon" data-icon="shield"></span>Two-Factor Auth</a></li>\';
                                    $("nav#nav ul").append(navHtml);
                                }
                            });
                        ');
                    }
                }
            }
        );



        // Only register login events if dependencies are available
        if (class_exists('PragmaRX\Google2FA\Google2FA')) {
            // Hook into the login process using the web User component
            Event::on(
                \craft\web\User::class,
                \craft\web\User::EVENT_AFTER_LOGIN,
                function (\yii\web\UserEvent $event) {
                    // Get the user from the identity
                    $user = $event->identity;
                    if ($user instanceof User) {
                        $this->handleAfterLogin($user);
                    }
                }
            );

            Craft::info('TwoFactor module loaded', __METHOD__);
        }
    }

    /**
     * Handle after login event
     * 
     * @param User $user
     */
    private function handleAfterLogin(User $user): void
    {
        // Check if 2FA is globally enabled
        if (!$this->isTwoFactorGloballyEnabled()) {
            return;
        }

        // Apply 2FA to ALL users (not just CP users)
        // Check if already verified in this session
        if (Craft::$app->getSession()->get('twoFactorVerified_' . $user->id)) {
            return;
        }

        // Log the user out temporarily
        Craft::$app->getUser()->logout(false);

        // Generate and send email verification code
        if ($this->totp->generateAndSendEmailCode($user)) {
            Craft::info("Email verification code sent to {$user->email} for user type: " . ($user->can('accessCp') ? 'CP User' : 'Site User'), __METHOD__);
        } else {
            Craft::error("Failed to send email verification code to {$user->email}", __METHOD__);
        }

        // Store user ID in session for verification
        Craft::$app->getSession()->set('twoFactorUserId', $user->id);
        Craft::$app->getSession()->set('twoFactorRequired', true);

        // All users go to the same admin-style verification page
        $cpTrigger = Craft::$app->getConfig()->getGeneral()->cpTrigger;
        $redirectUrl = '/' . $cpTrigger . '/two-factor/verify-email';

        Craft::$app->getResponse()->redirect($redirectUrl)->send();
        Craft::$app->end();
    }

    /**
     * Check if Two-Factor Authentication is globally enabled
     * 
     * @return bool
     */
    public function isTwoFactorGloballyEnabled(): bool
    {
        return (bool) Craft::$app->getProjectConfig()->get('twoFactor.enabled', false);
    }

    /**
     * Check if Two-Factor Authentication is enforced for all users
     * 
     * @return bool
     */
    public function isTwoFactorEnforcedForAll(): bool
    {
        return (bool) Craft::$app->getProjectConfig()->get('twoFactor.enforceForAll', false);
    }

    /**
     * Check if users are allowed to disable their own 2FA
     * 
     * @return bool
     */
    public function canUsersDisableTwoFactor(): bool
    {
        return (bool) Craft::$app->getProjectConfig()->get('twoFactor.allowUserDisable', true);
    }

    /**
     * Get the TOTP service
     *
     * @return TotpService|null
     */
    public function getTotp(): ?TotpService
    {
        if (!class_exists('PragmaRX\Google2FA\Google2FA')) {
            return null;
        }
        return $this->get('totp');
    }
}

