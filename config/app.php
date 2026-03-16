<?php

/**
 * Yii Application Config
 *
 * Edit this file at your own risk!
 *
 * The array returned by this file will get merged with
 * vendor/craftcms/cms/src/config/app.php and app.[web|console].php, when
 * Craft's bootstrap script is defining the configuration for the entire
 * application.
 *
 * You can define custom modules and system components, and even override the
 * built-in system components.
 *
 * If you want to modify the application config for *only* web requests or
 * *only* console requests, create an app.web.php or app.console.php file in
 * your config/ folder, alongside this one.
 * 
 * Read more about application configuration:
 * https://craftcms.com/docs/4.x/config/app.html
 */

use craft\helpers\App;
use modules\hacmod\Module;

return [
    'id' => App::env('CRAFT_APP_ID') ?: 'CraftCMS',
    'container' => [
        'definitions' => [
            \dwy\FacebookConversion\services\FacebookBusinessApi::class => \modules\hacmod\services\FacebookBusinessApi::class,
        ],
    ],
    'modules' => [
        'hacmod' => [
            'class' => \modules\hacmod\Module::class,
        ],
        'custommodule' => [
            'class' => \modules\custommodule\CustomModule::class,
        ],
        'ordersync' => [
            'class' => \modules\ordersync\Ordersync::class,
        ],
        'brevo' => [
            'class' => \modules\brevo\Module::class,
        ],
        'twofactor' => [
            'class' => \modules\twofactor\Module::class,
        ],
    ],
   'bootstrap' => ['hacmod', 'custommodule', 'brevo', 'twofactor'],
];
