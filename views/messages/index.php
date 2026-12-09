<?php

use app\assets\MessagesAsset;
use yii\grid\GridView;
use yii\helpers\Html;
use yii\helpers\Url;

/* @var $this yii\web\View */
/* @var $dataProvider yii\data\ActiveDataProvider */

$this->title = Yii::t('app', 'Messages');
MessagesAsset::register($this);
?>
<div class="card">
    <div class="card-header">
        <h2 class="card-title"><?= Html::encode(Yii::t('app', 'Notifications list')) ?></h2>
        <?php if ($dataProvider->totalCount > 0): ?>
            <div class="card-actions"><?= Html::button('<i class="far fa-trash-alt me-1" aria-hidden="true"></i>' . Html::encode(Yii::t('app', 'Delete')), [
                'class' => 'btn btn-sm btn-outline-danger',
                'data-messages-delete' => Url::to(['/messages/delete']),
                'disabled' => true,
            ]) ?></div>
        <?php endif ?>
    </div>
    <?= GridView::widget([
        'dataProvider' => $dataProvider,
        'id' => 'notifications-form',
        'showHeader' => false,
        'layout' => "{items}\n<div class=\"card-footer d-flex justify-content-center\">{pager}</div>",
        'emptyText' => Yii::t('app', 'No notifications.'),
        'emptyTextOptions' => ['class' => 'text-secondary text-center py-4'],
        'tableOptions' => ['class' => 'table-96 table wallet-tx-table table-vcenter mb-0'],
        'columns' => [
            ['class' => 'yii\grid\CheckboxColumn', 'name' => 'id', 'contentOptions' => ['class' => 'wallet-tx-check'], 'checkboxOptions' => ['class' => 'form-check-input']],
            ['format' => 'raw', 'value' => static fn($data) => app\components\WebApp::showMessagesRow($data)],
        ],
    ]) ?>
</div>

<?php if ($dataProvider->totalCount > 0): ?>
<div class="modal fade" id="messagesDeleteModal" tabindex="-1" aria-labelledby="messagesDeleteModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h3 class="modal-title" id="messagesDeleteModalLabel"><?= Html::encode(Yii::t('app', 'Delete')) ?></h3>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= Html::encode(Yii::t('app', 'Close')) ?>"></button>
            </div>
            <div class="modal-body">
                <p class="mb-0"><?= Html::encode(Yii::t('app', 'Are you sure you want to delete selected items?')) ?></p>
                <p class="text-danger small mt-2 mb-0 d-none" data-messages-delete-error><?= Html::encode(Yii::t('app', 'Notifications not deleted. Please try again.')) ?></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-link link-secondary me-auto" data-bs-dismiss="modal"><?= Html::encode(Yii::t('app', 'Cancel')) ?></button>
                <button type="button" class="btn btn-danger" data-messages-delete-confirm><?= Html::encode(Yii::t('app', 'Delete')) ?></button>
            </div>
        </div>
    </div>
</div>
<?php endif ?>
