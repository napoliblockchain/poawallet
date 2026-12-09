<?php

namespace app\assets;

use yii\web\AssetBundle;

/**
 * Dettaglio transazione: "Verifica stato" per le transazioni in attesa.
 */
class TransactionViewAsset extends AssetBundle
{
    public $basePath = '@webroot/bundles/transactions';
    public $baseUrl = '@web/bundles/transactions';
    public $js = [
        'view.js',
    ];
    public $depends = [
        'yii\web\YiiAsset',
        'yii\web\JqueryAsset',
    ];
}
