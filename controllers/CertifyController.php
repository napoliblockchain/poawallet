<?php

namespace app\controllers;

use Yii;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\BadRequestHttpException;
use yii\web\Controller;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

use app\components\BlockCertClient;
use app\components\BlockCertConfig;
use app\components\BlockCertException;
use app\components\BlockCertSession;
use app\components\ChainConfig;
use app\models\Logs;
use app\models\MPWallets;

/**
 * Certificazione dei documenti con BlockCert (SIP-047). Il server del wallet parla con BlockCert; il browser
 * firma, dopo averli controllati, solo il messaggio di accesso e la transazione.
 *
 * Passo W1: accesso a BlockCert.
 *   POST certify/login-message -> messaggio da firmare, emesso da BlockCert per l'indirizzo registrato
 *   POST certify/login         -> messaggio firmato: sessione BlockCert aperta e tenuta sul server
 */
class CertifyController extends Controller
{
	/** messaggio di accesso in attesa di firma: uno per utente, uso singolo (BlockCert lo accetta per 5 minuti) */
	private const MESSAGE_TTL = 300;

	public function behaviors()
	{
		return [
			'access' => [
				'class' => AccessControl::class,
				'rules' => [['allow' => true, 'roles' => ['@']]],
			],
			'verbs' => [
				'class' => VerbFilter::class,
				'actions' => ['login-message' => ['POST'], 'login' => ['POST']],
			],
		];
	}

	public function beforeAction($action)
	{
		Yii::$app->response->format = Response::FORMAT_JSON;
		return parent::beforeAction($action);
	}

	public function actionLoginMessage()
	{
		[$config, $userId, $address] = $this->context();
		try {
			$message = $this->client($config)->signInMessage($address, (int) ChainConfig::get()->blockchain->chain_id, Yii::$app->language);
		} catch (BlockCertException $e) {
			return $this->failure($e);
		}
		Yii::$app->cache->set(self::messageKey($userId), $message, self::MESSAGE_TTL);
		return ['success' => true, 'message' => $message];
	}

	public function actionLogin()
	{
		[$config, $userId, $address] = $this->context();
		$message = Yii::$app->request->post('message');
		$signature = Yii::$app->request->post('signature');
		// solo il messaggio emesso per questo utente, per un solo tentativo: il browser non può sostituirlo
		$issued = Yii::$app->cache->get(self::messageKey($userId));
		Yii::$app->cache->delete(self::messageKey($userId));
		if (!is_string($message) || !is_string($issued) || !hash_equals($issued, $message)) {
			throw new BadRequestHttpException(Yii::t('app', 'The sign-in request expired. Please try again.'));
		}
		if (!is_string($signature) || preg_match('/^0x[0-9a-fA-F]{130}$/D', $signature) !== 1) {
			throw new BadRequestHttpException(Yii::t('app', 'Invalid request.'));
		}
		try {
			$token = $this->client($config)->signIn($message, $signature);
		} catch (BlockCertException $e) {
			return $this->failure($e);
		}
		BlockCertSession::store($userId, $address, $token);
		Logs::write('BlockCert sign-in: ' . Yii::$app->user->identity->username);
		return ['success' => true];
	}

	/** @return array{0: object, 1: int, 2: string} configurazione, utente, indirizzo registrato */
	private function context(): array
	{
		$config = BlockCertConfig::get();
		if ($config === null) {
			throw new NotFoundHttpException(Yii::t('app', 'Page not found.'));
		}
		$userId = (int) Yii::$app->user->id;
		$address = MPWallets::find()->userAddress($userId);
		if ($address === null) {
			throw new HttpException(409, Yii::t('app', 'Wallet not found.'));
		}
		return [$config, $userId, strtolower($address)];
	}

	/** client di BlockCert (i test lo sostituiscono con uno su trasporto finto) */
	protected function client(object $config): BlockCertClient
	{
		return new BlockCertClient($config);
	}

	private function failure(BlockCertException $e): array
	{
		$codes = [BlockCertException::RATE_LIMITED => 429, BlockCertException::REJECTED => 422, BlockCertException::UNAVAILABLE => 502];
		Yii::$app->response->statusCode = $codes[$e->reason];
		$messages = [
			BlockCertException::RATE_LIMITED => 'Too many attempts. Please wait a minute and try again.',
			BlockCertException::REJECTED => 'BlockCert did not accept the request. Please try again.',
			BlockCertException::UNAVAILABLE => 'BlockCert is not reachable. Please try again later.',
		];
		return ['success' => false, 'error' => Yii::t('app', $messages[$e->reason])];
	}

	private static function messageKey(int $userId): string
	{
		return 'blockcert-siwe:' . $userId;
	}
}
