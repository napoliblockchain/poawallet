<?php

use yii\helpers\Html;

use app\components\WebApp;

/* @var $this yii\web\View */
?>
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
