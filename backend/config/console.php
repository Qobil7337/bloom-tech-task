<?php

$params = require __DIR__ . '/params.php';
$db = require __DIR__ . '/db.php';

return [
    'id' => 'bloom-console',
    'basePath' => dirname(__DIR__),
    'timeZone' => 'Asia/Tashkent',
    'controllerNamespace' => 'app\commands',
    'bootstrap' => ['log'],
    'aliases' => [
        '@b1' => dirname(__DIR__, 2) . '/b1',
    ],
    'controllerMap' => [
        'migrate' => [
            'class' => yii\console\controllers\MigrateController::class,
            'migrationPath' => ['@app/migrations', '@b1/migrations'],
        ],
    ],
    'components' => [
        'cache' => [
            'class' => yii\caching\FileCache::class,
        ],
        'log' => [
            'targets' => [
                [
                    'class' => yii\log\FileTarget::class,
                    'levels' => ['error', 'warning'],
                    'logVars' => [],
                ],
            ],
        ],
        'db' => $db,
    ],
    'params' => $params,
];
