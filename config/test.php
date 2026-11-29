<?php

$params = require __DIR__ . '/params.php';
$db = require __DIR__ . '/test_db.php';

/**
 * Application configuration shared by all test types
 */
return [
    'id' => 'worldcup-journey-frontend-tests',
    'basePath' => dirname(__DIR__),
    'controllerNamespace' => 'frontend\controllers',
    'viewPath' => dirname(__DIR__) . '/frontend/views',
    'layoutPath' => dirname(__DIR__) . '/views/layouts',
    'controllerMap' => [
        'auth' => [
            'class' => \backend\controllers\AuthController::class,
            'viewPath' => dirname(__DIR__) . '/backend/views/auth',
        ],
        'admin-dashboard' => \backend\controllers\AdminDashboardController::class,
    ],
    'bootstrap' => [
        \app\tests\Support\MailerBootstrap::class,
    ],
    'aliases' => [
        '@backend' => dirname(__DIR__) . '/backend',
        '@frontend' => dirname(__DIR__) . '/frontend',
        '@bower' => '@vendor/bower-asset',
        '@npm'   => '@vendor/npm-asset',
    ],
    'language' => 'en-US',
    'components' => [
        'db' => $db,
        'mailer' => [
            'class' => \yii\symfonymailer\Mailer::class,
            'messageClass' => \yii\symfonymailer\Message::class,
            'useFileTransport' => true,
            'viewPath' => '@app/mail',
        ],
        'assetManager' => [
            'basePath' => __DIR__ . '/../web/assets',
        ],
        'urlManager' => [
            'showScriptName' => true,
        ],
        'user' => [
            'identityClass' => \app\models\AdminUser::class,
            'loginUrl' => ['/auth/login'],
        ],
        'request' => [
            'cookieValidationKey' => 'test',
            'enableCsrfValidation' => false,
            // but if you absolutely need it set cookie domain to localhost
            /*
            'csrfCookie' => [
                'domain' => 'localhost',
            ],
            */
        ],
    ],
    'params' => $params,
];
