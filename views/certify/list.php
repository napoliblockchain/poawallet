<?php

use yii\helpers\Html;
use yii\helpers\Json;
use yii\widgets\ListView;

use app\assets\CertifyAsset;

/* @var $this yii\web\View */
/* @var $config object BlockCertConfig::get() (origin, domain, registry) */
/* @var $chainId int */
/* @var $options array opzioni di web/bundles/certify/certify.js */
/* @var $dataProvider yii\data\ActiveDataProvider certificazioni dell'utente, dalla più recente */

$this->title = Yii::t('app', 'My certifications');
// SIP-047 passo W4: stesse azioni della pagina "Certifica un documento" (stato, nuovo tentativo, attestato PDF)
CertifyAsset::register($this);
?>
<div class="certify-page" id="certify-page" data-options="<?= Html::encode(Json::encode($options)) ?>">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <h1 class="h2 mb-0"><i class="fas fa-list me-2 text-primary" aria-hidden="true"></i><?= Html::encode($this->title) ?></h1>
        <?= Html::a('<i class="fas fa-stamp me-2" aria-hidden="true"></i>' . Html::encode(Yii::t('app', 'Certify a document')), ['/certify/index'], ['class' => 'btn btn-primary']) ?>
    </div>
    <?= ListView::widget([
        'dataProvider' => $dataProvider,
        'itemView' => fn($model) => $this->render('_certification', ['model' => $model, 'config' => $config, 'chainId' => $chainId, 'heading' => null]),
        'layout' => "{items}\n<div class=\"d-flex justify-content-center\">{pager}</div>",
        'options' => ['class' => 'certify-list'],
        'itemOptions' => ['tag' => false],
        'emptyText' => Yii::t('app', 'No certifications yet.'),
        'emptyTextOptions' => ['class' => 'text-secondary text-center py-4'],
    ]) ?>
</div>

<?= $this->render('_pin-modal') ?>
