<?php

namespace app\assets;

use yii\web\AssetBundle;

/** Pagina "Certifica un documento" (SIP-047): impronta, PIN, accesso a BlockCert e firma nel browser. */
class CertifyAsset extends AssetBundle
{
    public $basePath = '@webroot/bundles/certify';
    public $baseUrl = '@web/bundles/certify';
    public $js = [
        'certify.js',
    ];
    public $depends = [
        'yii\web\YiiAsset',
        'yii\web\JqueryAsset',
        WalletKeysAsset::class,
    ];
}
