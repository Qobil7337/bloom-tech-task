<?php

$params = require __DIR__ . '/params.php';
$db = require __DIR__ . '/db.php';

return [
    'id' => 'bloom-backend',
    'basePath' => dirname(__DIR__),
    'timeZone' => 'Asia/Tashkent',
    'bootstrap' => ['log'],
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
