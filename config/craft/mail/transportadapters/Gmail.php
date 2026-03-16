<?php

use craft\helpers\App;

return [
    'transport' => 'smtp',
    'host' => 'smtp.gmail.com',
    'port' => 587,
    'username' => App::env('MAIL_SMTP_USERNAME'),
    'password' => App::env('MAIL_SMTP_PASSWORD'),
    'encryption' => 'tls',
    'timeout' => 10,
];
