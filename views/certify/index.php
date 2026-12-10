<?php

use yii\helpers\Html;
use yii\helpers\Json;
use yii\helpers\Url;

use app\assets\CertifyAsset;
use app\components\WebApp;
use app\models\Certification;

/* @var $this yii\web\View */
/* @var $config object BlockCertConfig::get() (origin, domain, registry) */
/* @var $chainId int */
/* @var $last app\models\Certification|null ultima certificazione inviata dall'utente (solo stato di lavoro) */

$this->title = Yii::t('app', 'Certify a document');
// SIP-047: impronta calcolata nel browser, firma nel browser dopo il PIN; script in web/bundles/certify (niente JS inline)
CertifyAsset::register($this);

$options = [
    'unlockURL' => Url::to(['/wallet/unlock']),
    'loginMessageURL' => Url::to(['/certify/login-message']),
    'loginURL' => Url::to(['/certify/login']),
    'requestURL' => Url::to(['/certify/request']),
    'submitURL' => Url::to(['/certify/submit']),
    'retryURL' => Url::to(['/certify/retry']),
    'checkURL' => Url::to(['/certify/check']),
    'domain' => $config->domain,
    'origin' => $config->origin,
    'registry' => $config->registry,
    'chainId' => (string) $chainId,
    'messages' => [
        'wrongPin' => Yii::t('app', 'PIN is wrong!'),
        'tooManyAttempts' => Yii::t('app', 'Too many wrong PINs: the wallet is locked for 24 hours.'),
        'walletNotFound' => Yii::t('app', 'The wallet keys are not on this device. Restore the wallet from your seed.'),
        'signInMismatch' => Yii::t('app', 'The BlockCert sign-in request does not match this wallet: nothing was signed.'),
        'mismatch' => Yii::t('app', 'The prepared transaction does not match your document: nothing was signed.'),
        'failed' => Yii::t('app', 'The certification was not sent. Please try again.'),
        'hashing' => Yii::t('app', 'Calculating the fingerprint...'),
        'hashFailed' => Yii::t('app', 'The file cannot be read on this device.'),
        'working' => Yii::t('app', 'Certifying the document...'),
        'alreadyOnChain' => Yii::t('app', 'This document was already certified on the blockchain with your wallet: BlockCert has linked it.'),
    ],
];
?>
<div class="certify-page" id="certify-page" data-options="<?= Html::encode(Json::encode($options)) ?>">
    <?php if ($last !== null): ?>
    <?php $registered = $last->status === Certification::STATUS_REGISTERED ?>
    <div class="card mb-3" id="certify-last">
        <div class="card-header"><h2 class="card-title"><i class="fas fa-history me-2 text-primary" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Last certification')) ?></h2></div>
        <div class="card-body">
            <dl class="row mb-0">
                <dt class="col-4 text-secondary fw-normal"><?= Html::encode(Yii::t('app', 'Title')) ?></dt><dd class="col-8 text-break"><?= Html::encode($last->title) ?></dd>
                <dt class="col-4 text-secondary fw-normal"><?= Html::encode(Yii::t('app', 'Date')) ?></dt><dd class="col-8"><?= Html::encode(Yii::$app->formatter->asDatetime($last->created_at)) ?></dd>
                <dt class="col-4 text-secondary fw-normal"><?= Html::encode(Yii::t('app', 'Fingerprint (SHA-256)')) ?></dt><dd class="col-8 font-monospace text-break small"><?= Html::encode($last->document_hash) ?></dd>
                <dt class="col-4 text-secondary fw-normal"><?= Html::encode(Yii::t('app', 'Transaction')) ?></dt><dd class="col-8 font-monospace text-break small"><?= Html::encode($last->tx_hash) ?></dd>
                <dt class="col-4 text-secondary fw-normal"><?= Html::encode(Yii::t('app', 'Status')) ?></dt>
                <dd class="col-8 mb-0" id="certify-last-status" aria-live="polite"><?= Html::encode($registered
                    ? Yii::t('app', 'Recorded in BlockCert')
                    : Yii::t('app', 'Sent to the blockchain, not yet recorded in BlockCert')) ?></dd>
            </dl>
            <p class="text-danger mt-2 mb-0" id="certify-last-error" role="alert"></p>
        </div>
        <div class="card-footer d-flex flex-wrap gap-2">
            <?php if ($registered): ?>
                <button type="button" class="btn btn-outline-primary" data-certify-check="<?= (int) $last->id ?>"><i class="fas fa-sync-alt me-2" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Check status')) ?></button>
            <?php else: ?>
                <button type="button" class="btn btn-primary" data-certify-retry="<?= (int) $last->id ?>"><i class="fas fa-redo me-2" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Record in BlockCert')) ?></button>
            <?php endif ?>
            <?= Html::a('<i class="fas fa-search me-2" aria-hidden="true"></i>' . Html::encode(Yii::t('app', 'Public verification')),
                $config->origin . '/verify?' . http_build_query(['chain' => 'eip155:' . $chainId, 'tx' => $last->tx_hash]),
                ['class' => 'btn btn-outline-secondary', 'target' => '_blank', 'rel' => 'noopener noreferrer']) ?>
        </div>
    </div>
    <?php endif ?>
    <div class="card mb-3">
        <div class="card-header"><h2 class="card-title"><i class="fas fa-stamp me-2 text-primary" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Certify a document')) ?></h2></div>
        <div class="card-body">
            <p class="text-secondary"><?= Html::encode(Yii::t('app', 'The file stays on this device: only its fingerprint (SHA-256) is certified on the blockchain, signed with your wallet.')) ?></p>
            <form id="certify-form" novalidate>
                <div class="mb-3">
                    <label class="form-label" for="certify-file"><?= Html::encode(Yii::t('app', 'Document')) ?></label>
                    <input class="form-control" type="file" id="certify-file" required>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="certify-title"><?= Html::encode(Yii::t('app', 'Title')) ?></label>
                    <input class="form-control" type="text" id="certify-title" maxlength="255" autocomplete="off" required>
                    <div class="form-hint"><?= Html::encode(Yii::t('app', 'The title is saved in BlockCert with the fingerprint, not on the blockchain.')) ?></div>
                </div>
                <div class="mb-3">
                    <span class="form-label"><?= Html::encode(Yii::t('app', 'Fingerprint (SHA-256)')) ?></span>
                    <div class="font-monospace text-break small" id="certify-hash" aria-live="polite">-</div>
                </div>
                <button type="submit" class="btn btn-primary w-100" id="certify-submit" disabled>
                    <i class="fas fa-signature me-2" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Certify')) ?>
                </button>
            </form>
            <div class="mt-3" id="certify-result" role="status" aria-live="polite"></div>
        </div>
        <div class="card-footer">
            <?= Html::a('<i class="fas fa-external-link-alt me-2" aria-hidden="true"></i>' . Html::encode(Yii::t('app', 'Your certifications on BlockCert')),
                $config->origin . '/certifications', ['target' => '_blank', 'rel' => 'noopener noreferrer']) ?>
        </div>
    </div>
</div>

<!-- PIN per firmare nel browser (SIP-047, web/bundles/certify/certify.js): tastierino a schermo intero a ogni certificazione -->
<div class="modal fade wallet-pin-modal" id="certifyPinModal" tabindex="-1" aria-labelledby="certifyPinModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-fullscreen">
        <div class="modal-content">
            <div class="modal-body">
                <div class="wallet-pin-head">
                    <i class="fas fa-signature" aria-hidden="true"></i>
                    <h2 class="modal-title" id="certifyPinModalLabel"><?= Html::encode(Yii::t('app', 'Sign the certification')) ?></h2>
                    <p class="text-secondary mb-0 certify-pin-ask"><?= Html::encode(Yii::t('app', 'Enter your PIN: after 3 wrong attempts the wallet is locked for 24 hours.')) ?></p>
                </div>
                <div class="certify-pin-ask pin-certify-numpad w-100 d-flex justify-content-center"></div>
                <div class="certify-pin-missing text-center" hidden>
                    <p class="lead"><?= Html::encode(Yii::t('app', 'To certify documents you need a secure PIN. Set it in your profile, then come back here.')) ?></p>
                    <?= Html::a(Html::encode(Yii::t('app', 'Set the PIN')), ['/users/view', 'id' => WebApp::encrypt(Yii::$app->user->id)], ['class' => 'btn btn-primary btn-lg']) ?>
                </div>
                <p class="text-danger fw-bold text-center mb-0" id="certifyPinError" role="alert"></p>
                <div class="wallet-pin-actions">
                    <button type="button" class="btn btn-outline-secondary btn-lg" data-bs-dismiss="modal"><i class="fa fa-arrow-left me-2" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Back')) ?></button>
                    <button type="button" class="btn btn-primary btn-lg certify-pin-ask" id="certifyPinConfirm" disabled><i class="fas fa-signature me-2" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Sign and certify')) ?></button>
                </div>
            </div>
        </div>
    </div>
</div>
