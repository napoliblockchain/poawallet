<?php

namespace app\controllers;

use Yii;
use yii\filters\AccessControl;
use yii\web\Controller;
use yii\web\Response;
use yii\filters\VerbFilter;

use app\models\Notifications;
use app\models\NotificationsReaders;

use yii\helpers\Html;

use app\components\WebApp;

class BackendController extends Controller
{
	/**
	 * {@inheritdoc}
	 */
	public function behaviors()
    {
        return [
            'access' => [
                'class' => AccessControl::className(),
                'only' => ['notify', 'update-single-news', 'update-all-news'],
                'rules' => [['allow' => true, 'roles' => ['@']]],
                'denyCallback' => function () {
                    throw new \yii\web\ForbiddenHttpException('Authentication required');
                },
            ],
            'verbs' => [
                'class' => VerbFilter::className(),
                'actions' => [
                    'notify' => ['GET'],
                    'update-single-news' => ['POST'],
                    'update-all-news' => ['POST'],
                ],
            ],
        ];
    }

	/**
	 * {@inheritdoc}
	 */
	public function actions()
	{
		return [
			'error' => [
				'class' => 'yii\web\ErrorAction',
			],
			'captcha' => [
				'class' => 'yii\captcha\CaptchaAction',
				'fixedVerifyCode' => YII_ENV_TEST ? 'testme' : null,
			],
		];
	}

	// aggiorna solo la notifica in "letta"
	// update one row
	public function actionUpdateSingleNews(){
        $id = filter_var(Yii::$app->request->post('id_notification'), FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new \yii\web\BadRequestHttpException('Invalid notification id');
        }
        if (!NotificationsReaders::find()->where([
            'id_notification' => $id, 'id_user' => Yii::$app->user->id,
        ])->exists()) {
            throw new \yii\web\NotFoundHttpException('Notification not found');
        }
		$update = NotificationsReaders::updateAll(
			[
				'alreadyread' => NotificationsReaders::STATUS_READ
			],
			[
				'id_notification' => $id,
                'id_user' => Yii::$app->user->id,
			]
		);

		Yii::$app->response->format = Response::FORMAT_JSON;
		return ['success'=>true,'response'=>$update];
	}

	// aggiorna tutte le notifiche in "letta"
	// update all rows
	public function actionUpdateAllNews(){
		// UPDATE `customer` SET `status` = 1 WHERE `email` LIKE `%@example.com%`
		$update = NotificationsReaders::updateAll(
			[
				'alreadyread' => NotificationsReaders::STATUS_READ
			],
			[
				'id_user' => Yii::$app->user->id
			]
		);

		Yii::$app->response->format = Response::FORMAT_JSON;
		return ['success'=>true,'response'=>$update];
	}

	/**
	 * Pannello notifiche: contatori e HTML delle ultime 5 (righe da WebApp::notificationRow).
	 * Nessun gestore inline: azioni via data-notify-* in notifications-MainWorker.js.
	 */
	public function actionNotify()
	{
		$userId = Yii::$app->user->id;
		$news = NotificationsReaders::find()
			->andWhere(['id_user' => $userId])
			->latest()
			->all();

		$response = [
			'userId' => (int) $userId,
			'countedRead' => 0,
			'countedUnread' => 0,
			'htmlTitle' => '',
			'htmlContent' => '',
			'playSound' => false,
			'playAlarm' => false,
		];
		foreach ($news as $item) {
			$item->alreadyread == 0 ? $response['countedUnread']++ : $response['countedRead']++;
		}
		Yii::$app->response->format = Response::FORMAT_JSON;

		if ($news === []) {
			$response['htmlContent'] = '<li class="text-secondary text-center py-4">'
				. Html::encode(Yii::t('app', 'You have no messages to read.')) . '</li>';
			return $response;
		}

		$response['htmlTitle'] = '<li class="d-flex align-items-center justify-content-between gap-2">'
			. '<span class="notify-htmlTitle">' . Html::encode(Yii::t('app',
				'You have {n,plural,=0{read all messages.} =1{one unread message.} other{# unread messages.}}',
				['n' => $response['countedUnread']])) . '</span>'
			. ($response['countedUnread'] > 0
				? '<button type="button" class="btn btn-link btn-sm p-0 text-secondary notify-readAll" data-notify-read-all>'
					. Html::encode(Yii::t('app', 'Mark all as read')) . '</button>'
				: '')
			. '</li>';

		$shown = 0;
		foreach ($news as $item) {
			$notify = Notifications::findOne($item->id_notification);
			if ($notify === null) {
				continue;
			}
			if ($notify->type == 'alarm' && $item->alreadyread == 0) {
				$response['playAlarm'] = true;
			}
			$response['htmlContent'] .= '<li class="notify-row">' . WebApp::notificationRow($notify,
				(int) $item->alreadyread === 0, Yii::$app->formatter->asRelativeTime($notify->timestamp)) . '</li>';
			if (++$shown >= 5) {
				break;
			}
		}
		$response['htmlContent'] .= '<li class="text-center">'
			. Html::a(Html::encode(Yii::t('app', 'Manage notifications')), ['messages/index'], ['class' => 'text-secondary'])
			. '</li>';

		return $response;
	}

}
