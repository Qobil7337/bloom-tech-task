<?php

namespace app\controllers;

use Yii;
use yii\web\Controller;

class SiteController extends Controller
{
    public function actionIndex(): array
    {
        return [
            'app' => Yii::$app->id,
            'endpoints' => ['GET /health', 'POST /payment/webhook'],
        ];
    }

    /**
     * Liveness + DB connectivity check.
     */
    public function actionHealth(): array
    {
        try {
            Yii::$app->db->createCommand('SELECT 1')->queryScalar();
            $dbOk = true;
        } catch (\Throwable $e) {
            Yii::error('Health check: DB unavailable: ' . $e->getMessage(), __METHOD__);
            $dbOk = false;
            Yii::$app->response->statusCode = 503;
        }

        return [
            'ok' => $dbOk,
            'db' => $dbOk,
            'php' => PHP_VERSION,
            'yii' => Yii::getVersion(),
        ];
    }
}
