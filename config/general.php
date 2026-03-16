<?php
/**
 * General Configuration
 *
 * All of your system's general configuration settings go in here. You can see a
 * list of the available settings in vendor/craftcms/cms/src/config/GeneralConfig.php.
 *
 * @see \craft\config\GeneralConfig
 */

use craft\config\GeneralConfig;
use craft\helpers\App;

return GeneralConfig::create()
    // Set the default week start day for date pickers (0 = Sunday, 1 = Monday, etc.)
    ->defaultWeekStartDay(1)
    // Prevent generated URLs from including "index.php"
    ->omitScriptNameInUrls()
    // Keep URL generation consistent and avoid slash-normalization redirects.
    ->addTrailingSlashesToUrls(false)
    // Enable Dev Mode (see https://craftcms.com/guides/what-dev-mode-does)
    ->devMode(App::env('DEV_MODE') ?? false)
    // Preload Single entries as Twig variables
    ->preloadSingles()

    //    ->runQueueAutomatically(true)
    // Allow administrative changes
    ->allowUpdates(false)
    ->allowAdminChanges(App::env('ALLOW_ADMIN_CHANGES') ?? false)
    // Disallow robots
    ->disallowRobots(App::env('DISALLOW_ROBOTS') ?? false)
    ->useEmailAsUsername(true)
    ->autoLoginAfterAccountActivation(true)
    ->setPasswordPath('login/set-password')
    ->setPasswordSuccessPath('login/set-password-success')
    ->postLoginRedirect('login/redirect')
    ->postLogoutRedirect('login/logout-success')
    ->activateAccountSuccessPath('login')
    ->aliases([
        '@web' => App::env('PRIMARY_SITE_URL'),
        '@webroot' => dirname(__DIR__) . '/web',
        '@uploads' => App::env('PRIMARY_SITE_URL') . '/uploads',
        '@storage' => App::env('CRAFT_STORAGE_PATH') ?: dirname(__DIR__) . '/storage',
    ])
    ->userSessionDuration('P1D')

    
    // Commerce settings
    // ->defaultCookieDomain('')
    // ->rememberedUserSessionDuration('P30D')
    // ->maxUploadFileSize('16M')
    // Commerce email settings
    // ->purgePendingUsersDuration('P1D');
    
;
