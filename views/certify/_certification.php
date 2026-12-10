<?php

use yii\helpers\Html;

use app\models\Certification;

/* @var $this yii\web\View */
/* @var $model app\models\Certification */
/* @var $config object BlockCertConfig::get() */
/* @var $chainId int */
/* @var $heading string|null titolo della scheda (pagina "Certifica un documento"); null: il titolo del documento */

$id = (int) $model->id;
?>
<div class="card mb-3" data-certification="<?= $id ?>">
    <div class="card-header">
        <?php if ($heading !== null): ?>
            <h2 class="card-title"><i class="fas fa-history me-2 text-primary" aria-hidden="true"></i><?= Html::encode($heading) ?></h2>
        <?php else: ?>
            <h2 class="card-title text-break"><i class="fas fa-file-alt me-2 text-primary" aria-hidden="true"></i><?= Html::encode($model->title) ?></h2>
        <?php endif ?>
    </div>
    <div class="card-body">
        <dl class="row mb-0">
            <?php if ($heading !== null): ?>
                <dt class="col-4 text-secondary fw-normal"><?= Html::encode(Yii::t('app', 'Title')) ?></dt><dd class="col-8 text-break"><?= Html::encode($model->title) ?></dd>
            <?php endif ?>
            <dt class="col-4 text-secondary fw-normal"><?= Html::encode(Yii::t('app', 'Date')) ?></dt><dd class="col-8"><?= Html::encode(Yii::$app->formatter->asDatetime($model->created_at)) ?></dd>
            <dt class="col-4 text-secondary fw-normal"><?= Html::encode(Yii::t('app', 'Fingerprint (SHA-256)')) ?></dt><dd class="col-8 font-monospace text-break small"><?= Html::encode($model->document_hash) ?></dd>
            <dt class="col-4 text-secondary fw-normal"><?= Html::encode(Yii::t('app', 'Transaction')) ?></dt><dd class="col-8 font-monospace text-break small"><?= Html::encode($model->tx_hash) ?></dd>
            <dt class="col-4 text-secondary fw-normal"><?= Html::encode(Yii::t('app', 'Status')) ?></dt>
            <dd class="col-8 mb-0" data-certify-status="<?= $id ?>" aria-live="polite"><?= Html::encode($model->statusLabel()) ?></dd>
        </dl>
        <p class="text-danger mt-2 mb-0" data-certify-error="<?= $id ?>" role="alert"></p>
    </div>
    <div class="card-footer d-flex flex-wrap gap-2">
        <?php if ($model->status === Certification::STATUS_SENT): ?>
            <button type="button" class="btn btn-primary" data-certify-retry="<?= $id ?>"><i class="fas fa-redo me-2" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Record in BlockCert')) ?></button>
        <?php elseif ($model->status === Certification::STATUS_REGISTERED): ?>
            <button type="button" class="btn btn-outline-primary" data-certify-check="<?= $id ?>"><i class="fas fa-sync-alt me-2" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Check status')) ?></button>
        <?php elseif ($model->status === Certification::STATUS_CONFIRMED): ?>
            <button type="button" class="btn btn-primary" data-certify-attestation="<?= $id ?>"><i class="fas fa-file-pdf me-2" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Download attestation (PDF)')) ?></button>
        <?php endif ?>
        <?= Html::a('<i class="fas fa-search me-2" aria-hidden="true"></i>' . Html::encode(Yii::t('app', 'Public verification')),
            $config->origin . '/verify?' . http_build_query(['chain' => 'eip155:' . $chainId, 'tx' => $model->tx_hash]),
            ['class' => 'btn btn-outline-secondary', 'target' => '_blank', 'rel' => 'noopener noreferrer']) ?>
    </div>
</div>
