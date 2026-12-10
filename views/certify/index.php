<?php

use yii\helpers\Html;
use yii\helpers\Json;

use app\assets\CertifyAsset;

/* @var $this yii\web\View */
/* @var $config object BlockCertConfig::get() (origin, domain, registry) */
/* @var $chainId int */
/* @var $options array opzioni di web/bundles/certify/certify.js */
/* @var $last app\models\Certification|null ultima certificazione inviata dall'utente */
/* @var $count int certificazioni inviate dal wallet */

$this->title = Yii::t('app', 'Certify a document');
// SIP-047: impronta calcolata nel browser, firma nel browser dopo il PIN; script in web/bundles/certify (niente JS inline)
CertifyAsset::register($this);
?>
<div class="certify-page" id="certify-page" data-options="<?= Html::encode(Json::encode($options)) ?>">
    <?php if ($last !== null): ?>
        <?= $this->render('_certification', ['model' => $last, 'config' => $config, 'chainId' => $chainId, 'heading' => Yii::t('app', 'Last certification')]) ?>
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
        <div class="card-footer d-flex flex-wrap gap-3">
            <?php if ($count > 0): ?>
                <?= Html::a('<i class="fas fa-list me-2" aria-hidden="true"></i>' . Html::encode(Yii::t('app', 'My certifications ({n})', ['n' => $count])), ['/certify/list']) ?>
            <?php endif ?>
            <?= Html::a('<i class="fas fa-external-link-alt me-2" aria-hidden="true"></i>' . Html::encode(Yii::t('app', 'Your certifications on BlockCert')),
                $config->origin . '/certifications', ['target' => '_blank', 'rel' => 'noopener noreferrer']) ?>
        </div>
    </div>
</div>

<?= $this->render('_pin-modal') ?>
