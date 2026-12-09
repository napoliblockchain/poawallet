<?php

namespace app\controllers;

use Yii;
use yii\data\ActiveDataProvider;
use app\models\NotificationsReaders;

use yii\web\Controller;
use yii\web\BadRequestHttpException;
use yii\web\Response;
use yii\filters\VerbFilter;
use yii\filters\AccessControl;

/**
 * Elenco notifiche dell'utente ed eliminazione delle righe selezionate.
 */
class MessagesController extends Controller
{
    /**
     * {@inheritdoc}
     */
    public function behaviors()
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                // all actions require login (fail secure)
                'rules' => [
                    [
                        'allow' => true,
                        'roles' => ['@'],
                    ],
                ],
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'delete' => ['POST'],
                ],
            ],
        ];
    }

    /**
     * Elenco notifiche dell'utente, le più recenti per prime.
     */
    public function actionIndex()
    {
        $query = NotificationsReaders::find()
            ->where(['id_user'=>Yii::$app->user->id]);

        $dataProvider = new ActiveDataProvider([
            'query' => $query,
            'pagination' => [
                'pageSize' => 10,
            ],
            'sort' => [
                'defaultOrder' => [
                    'id' => SORT_DESC,
                ]
            ],
        ]);

        return $this->render('index', [
            'dataProvider' => $dataProvider,
        ]);
    }

    /**
     * Elimina le notifiche selezionate dell'utente (POST keys[] = id di mp_notifications_readers).
     * Solo righe dell'utente collegato; risposta JSON, la pagina si ricarica dal browser.
     */
    public function actionDelete()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $keys = Yii::$app->request->post('keys');
        if (!is_array($keys) || $keys === [] || count($keys) > 100) {
            throw new BadRequestHttpException('Invalid selection');
        }
        $ids = [];
        foreach ($keys as $key) {
            $id = is_scalar($key) ? filter_var($key, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            if ($id === false) {
                throw new BadRequestHttpException('Invalid selection');
            }
            $ids[] = $id;
        }
        $deleted = NotificationsReaders::deleteAll(['id' => array_unique($ids), 'id_user' => Yii::$app->user->id]);

        return ['success' => true, 'deleted' => $deleted];
    }
}
