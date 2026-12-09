<?php

namespace app\assets;

use yii\web\AssetBundle;

/** CryptoJS AES with the JSON format used for the private key and the seed saved in the browser (SIP-045). */
class AesJsonAsset extends AssetBundle
{
    public $basePath = '@webroot';
    public $baseUrl = '@web';
    public $js = [
        'src/ethjs/aes.js',
        'src/ethjs/aes-json-format.js',
    ];
}
