<?php

namespace app\assets;

use yii\web\AssetBundle;

/**
 * Chiavi del wallet nel browser (SIP-045): ethers in versione fissata, CryptoJS solo per convertire i wallet salvati
 * nel formato precedente, wallet-keys.js (seed BIP44, chiave in Web3 Secret Storage, firma degli invii).
 */
class WalletKeysAsset extends AssetBundle
{
    public $basePath = '@webroot';
    public $baseUrl = '@web';
    public $js = [
        'src/ethjs/ethers-6.17.0.umd.min.js',
        'src/ethjs/aes.js',
        'src/ethjs/aes-json-format.js',
        'bundles/walletkeys/wallet-keys.js',
    ];
}
