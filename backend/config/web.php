<?php

$params = require __DIR__ . '/params.php';
$db = require __DIR__ . '/db.php';

return [
    'id' => 'bloom-backend',
    'basePath' => dirname(__DIR__),
    'timeZone' => 'Asia/Tashkent',
    'bootstrap' => ['log'],
    'aliases' => [
        // Task deliverables live outside the app folder (b1/ in the repo root).
        '@b1' => dirname(__DIR__, 2) . '/b1',
    ],
    'controllerMap' => [
        'payment' => b1\controllers\PaymentController::class,
    ],
    'components' => [
        'request' => [
            // JSON API without cookie sessions: no CSRF / cookie validation needed.
            'enableCsrfValidation' => false,
            'enableCookieValidation' => false,
            'parsers' => [
                'application/json' => yii\web\JsonParser::class,
            ],
        ],
        'response' => [
            'format' => yii\web\Response::FORMAT_JSON,
        ],
        'urlManager' => [
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            'rules' => [
                'GET /' => 'site/index',
                'GET health' => 'site/health',
                'POST payment/webhook' => 'payment/webhook',
            ],
        ],
        'cache' => [
            'class' => yii\caching\FileCache::class,
        ],
        'log' => [
            'traceLevel' => YII_DEBUG ? 3 : 0,
            // logVars => []: never dump $_POST/$_SERVER etc. into logs, they may hold personal data and secrets.
            'targets' => [
                [
                    'class' => yii\log\FileTarget::class,
                    'levels' => ['error', 'warning'],
                    'logVars' => [],
                ],
                [
                    // Business events from our own code only (framework info logs are too noisy).
                    'class' => yii\log\FileTarget::class,
                    'levels' => ['info'],
                    'categories' => ['application', 'app\*', 'payment*'],
                    'logVars' => [],
                ],
            ],
        ],
        'db' => $db,
    ],
    'params' => $params,
];
