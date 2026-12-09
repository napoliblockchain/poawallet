<?php

namespace app\controllers;

use Yii;
use yii\filters\AccessControl;
use yii\web\Controller;
use yii\web\Response;
use yii\filters\VerbFilter;

use app\models\search\TransactionsSearch;
use app\models\MPWallets;
use app\models\Users;
use app\models\Logs;

use app\components\WebApp;
use app\components\Settings;

class WalletController extends Controller
{
	public function beforeAction($action)
	{
		Yii::$app->user->authTimeout = Yii::$app->params['user.rememberMeDuration'];
		// CSRF only on the secret endpoints (pages using them send the token through yii.js)
    	$this->enableCsrfValidation = in_array($action->id, ['verify-pin', 'reveal-seed', 'unlock'], true);
    	return parent::beforeAction($action);
	}

	/**
	 * {@inheritdoc}
	 */
	public function behaviors()
	{
		return [
			'access' => [
				'class' => AccessControl::className(),
				// all actions require login (fail secure): no 'only' list to keep in sync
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
					'crypt' => ['POST'],
					'verify-pin' => ['POST'],
					'reveal-seed' => ['POST'],
					'unlock' => ['POST'],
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
				'layout' => 'auth',
			],
			'captcha' => [
				'class' => 'yii\captcha\CaptchaAction',
				'fixedVerifyCode' => YII_ENV_TEST ? 'testme' : null,
			],
		];
	}

	// public function actionError(){
	private function loadSocialUser()
	{
		$user = Users::find()
 	     		->andWhere(['id'=>Yii::$app->user->id])
 	    		->one();

		return $user;
	}

	/**
	 * Lists wallet dashboard page
	 */
	public function actionIndex()
	{
		$fromAddress = MPWallets::find()->userAddress(Yii::$app->user->id);
		$node = Settings::poa();

		if (NULL === $fromAddress){
			$session = Yii::$app->session;
			$string = Yii::$app->security->generateRandomString(32);
			$session->set('token-wizard', $string );

			return $this->redirect(['wizard/index','token' => $string]);
		}

		$searchModel = new TransactionsSearch();
		$dataProvider = $searchModel->search(Yii::$app->request->queryParams);
		$dataProvider->setPagination(['pageSize' => 5]);
		$dataProvider->sort->defaultOrder = ['invoice_timestamp' => SORT_DESC];
		$dataProvider->query
					->orwhere(['=','to_address', $fromAddress])
					->orwhere(['=','from_address', $fromAddress]);

		return $this->render('index', [
				'searchModel' => $searchModel,
				'dataProvider' => $dataProvider,
				'fromAddress' => $fromAddress,
				'balance' => Yii::$app->Erc20->tokenBalance($fromAddress),
				'userImage' => $this->loadSocialUser()->picture,
				'balance_gas' => Yii::$app->Erc20->gasBalance($fromAddress),
				'node' => $node,
		]);
	}

	private static function json ($data)
	{
		Yii::$app->response->format = Response::FORMAT_JSON;
		return $data;
	}

	/**
	 * cifra password e PIN legandoli all'utente loggato (vedi WebApp::encryptForUser); il seed resta nel browser (SIP-045)
	 */
	public function actionCrypt()
	{
		$userId = (int) Yii::$app->user->id;
		$data = [
			'cryptedpass' => isset($_POST['pass']) ? WebApp::encryptForUser($_POST['pass'], $userId) : '',
			'cryptediduser' => WebApp::encrypt($userId),
		];

		return $this->json($data);
	}

	/**
	 * verifica il PIN digitato contro quello cifrato salvato nel browser: il PIN in chiaro non torna al client
	 */
	public function actionVerifyPin()
	{
		if (self::tooManyAttempts('pin')) {
			Yii::$app->response->statusCode = 429;
			return $this->json(['valid' => false, 'locked' => true]);
		}
		$userId = (int) Yii::$app->user->id;
		$stored = WebApp::decryptForUser(Yii::$app->request->post('crypted_pin'), $userId);
		$pin = (string) Yii::$app->request->post('pin', '');
		if ($stored === null || $pin === '' || !hash_equals($stored['value'], $pin)) {
			self::registerFailure('pin');
			return $this->json(['valid' => false]);
		}
		Yii::$app->cache->delete(self::attemptsKey('pin'));

		return $this->json([
			'valid' => true,
			// PIN salvato nel formato precedente: il browser lo sostituisce con quello legato all'utente
			'upgraded' => $stored['legacy'] ? WebApp::encryptForUser($pin, $userId) : null,
		]);
	}

	/**
	 * Sblocca il seed solo con il PIN del wallet, verificato qui come per lo sblocco: restituisce la password del wallet,
	 * il browser decifra il seed salvato sul dispositivo (SIP-045).
	 * Senza PIN impostato il seed non si legge. Contatore proprio e severo: 3 errori bloccano per 24 ore.
	 */
	public function actionRevealSeed()
	{
		// SIP-045 step B: the seed is encrypted in the browser with the wallet password; after the PIN the server only
		// unwraps that password. A seed still saved in the old server format is returned one last time for conversion.
		$legacy = Yii::$app->request->post('cryptedseed');
		$seed = $legacy === null ? null : WebApp::decryptForUser($legacy, (int) Yii::$app->user->id);
		if ($legacy !== null && $seed === null) {
			return $this->json(['success' => false, 'locked' => false]);
		}
		$data = $this->unlockWithPin('Master seed revealed');
		if ($data['success'] && $seed !== null) $data['seed'] = $seed['value'];
		return $data;
	}

	/**
	 * Sblocco per firmare un invio nel browser (SIP-045 passo D): stesso PIN, stesso contatore e stesso blocco del
	 * master seed (la chiave dà il controllo totale dei fondi). Restituisce la password del wallet, mai la chiave.
	 */
	public function actionUnlock()
	{
		return $this->unlockWithPin('Wallet unlocked to sign');
	}

	/**
	 * PIN verificato contro quello cifrato salvato nel browser e legato all'utente; 3 errori bloccano per 24 ore.
	 * Con il PIN corretto: password del wallet (prv_pas) e valori da aggiornare nel formato legato all'utente.
	 */
	private function unlockWithPin(string $event): array
	{
		if (self::tooManyAttempts('seed')) {
			Yii::$app->response->statusCode = 429;
			return $this->json(['success' => false, 'locked' => true]);
		}
		$userId = (int) Yii::$app->user->id;
		$pin = (string) Yii::$app->request->post('pin', '');
		$storedPin = WebApp::decryptForUser(Yii::$app->request->post('crypted_pin'), $userId);
		if ($storedPin === null || preg_match('/^[0-9]{5}$/D', $pin) !== 1 || !hash_equals($storedPin['value'], $pin)) {
			self::registerFailure('seed');
			$locked = self::tooManyAttempts('seed');
			if ($locked) Logs::write('Wallet secrets locked after wrong PINs: ' . Yii::$app->user->identity->username);
			return $this->json(['success' => false, 'locked' => $locked]);
		}
		$password = WebApp::decryptForUser(Yii::$app->request->post('prv_pas'), $userId);
		if ($password === null) {
			return $this->json(['success' => false, 'locked' => false]);
		}
		Yii::$app->cache->delete(self::attemptsKey('seed'));
		Logs::write($event . ': ' . Yii::$app->user->identity->username);

		return $this->json([
			'success' => true,
			'password' => $password['value'],
			'upgraded' => [
				'crypted_pin' => $storedPin['legacy'] ? WebApp::encryptForUser($pin, $userId) : null,
				'prv_pas' => $password['legacy'] ? WebApp::encryptForUser($password['value'], $userId) : null,
			],
		]);
	}

	/** tentativi e durata del blocco (secondi) per tipo di segreto: il seed dà il controllo totale dei fondi */
	private const SECRET_ATTEMPTS = ['pin' => [5, 900], 'seed' => [3, 86400]];

	private static function attemptsKey(string $kind): string
	{
		return 'wallet-secret-attempts:' . $kind . ':' . Yii::$app->user->id;
	}

	private static function tooManyAttempts(string $kind): bool
	{
		return (int) Yii::$app->cache->get(self::attemptsKey($kind)) >= self::SECRET_ATTEMPTS[$kind][0];
	}

	private static function registerFailure(string $kind): void
	{
		$key = self::attemptsKey($kind);
		Yii::$app->cache->set($key, (int) Yii::$app->cache->get($key) + 1, self::SECRET_ATTEMPTS[$kind][1]);
	}

}
