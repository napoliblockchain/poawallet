<?php

namespace app\assets;

use yii\web\AssetBundle;

/**
 * Elenco notifiche (messages/index): eliminazione delle righe selezionate.
 */
class MessagesAsset extends AssetBundle
{
    public $basePath = '@webroot/bundles/messages';
    public $baseUrl = '@web/bundles/messages';
    public $js = [
        'messages.js',
    ];
    public $depends = [
        'yii\web\YiiAsset',
        'yii\web\JqueryAsset',
        'yii\grid\GridViewAsset',
        'yii\bootstrap5\BootstrapPluginAsset',
    ];
}
