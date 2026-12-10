<?php

namespace app\controllers;

use Yii;
use yii\data\ActiveDataProvider;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\BadRequestHttpException;
use yii\web\Controller;
use yii\web\ForbiddenHttpException;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use yii\helpers\Url;

use app\components\BlockCertClient;
use app\components\BlockCertConfig;
use app\components\BlockCertException;
use app\components\BlockCertSession;
use app\components\ChainConfig;
use app\components\Erc20;
use app\components\SigningSlot;
use app\models\Certification;
use app\models\Logs;
use app\models\MPWallets;

/**
 * Certificazione dei documenti con BlockCert (SIP-047). Il server del wallet parla con BlockCert; il browser
 * firma, dopo averli controllati, solo il messaggio di accesso e la transazione.
 *
 * Passo W1: accesso a BlockCert.
 *   POST certify/login-message -> messaggio da firmare, emesso da BlockCert per l'indirizzo registrato
 *   POST certify/login         -> messaggio firmato: sessione BlockCert aperta e tenuta sul server
 * Passo W2: certificazione.
 *   GET  certify/index   -> pagina "Certifica un documento" (impronta calcolata nel browser, il file non esce)
 *   POST certify/request -> richiesta in BlockCert, transazione certify controllata qui e preparata da firmare
 *   POST certify/submit  -> solo la firma: transazione ricomposta, firmatario verificato, inviata, hash a BlockCert
 * Passo W3: stato e nuovi tentativi.
 *   POST certify/retry   -> hash non ancora registrato in BlockCert: nuova registrazione
 *   POST certify/check   -> stato della richiesta in BlockCert; confermata o non riuscita resta salvata nel wallet
 * Passo W4: elenco e attestato.
 *   GET  certify/list        -> "Le mie certificazioni", dalla più recente
 *   POST certify/attestation -> dati e testi dell'attestato di una certificazione confermata (PDF fatto nel browser)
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
				'actions' => ['login-message' => ['POST'], 'login' => ['POST'], 'request' => ['POST'], 'submit' => ['POST'],
					'retry' => ['POST'], 'check' => ['POST'], 'attestation' => ['POST'], 'list' => ['GET']],
			],
		];
	}

	/** gas stimato dal nodo più un margine, entro un tetto: una certify costa sempre più o meno lo stesso */
	private const GAS_MARGIN_PERCENT = 25;
	private const GAS_CAP = 500000;

	public function beforeAction($action)
	{
		if (!in_array($action->id, ['index', 'list'], true)) {
			Yii::$app->response->format = Response::FORMAT_JSON;
		}
		return parent::beforeAction($action);
	}

	public function actionIndex()
	{
		[$config, $userId] = $this->context();
		return $this->render('index', [
			'config' => $config,
			'chainId' => (int) ChainConfig::get()->blockchain->chain_id,
			'options' => self::pageOptions($config),
			'last' => self::lastCertification($userId),
			'count' => (int) Certification::find()->where(['id_user' => $userId])->count(),
		]);
	}

	/** certificazioni inviate dal wallet, dalla più recente */
	public function actionList()
	{
		[$config, $userId] = $this->context();
		$dataProvider = new ActiveDataProvider([
			'query' => Certification::find()->where(['id_user' => $userId])->orderBy(['id' => SORT_DESC]),
			'pagination' => ['pageSize' => 10],
			'sort' => false,
		]);
		return $this->render('list', [
			'config' => $config,
			'chainId' => (int) ChainConfig::get()->blockchain->chain_id,
			'options' => self::pageOptions($config),
			'dataProvider' => $dataProvider,
		]);
	}

	/** opzioni per web/bundles/certify/certify.js (indirizzi, BlockCert, testi), uguali nelle due pagine */
	private static function pageOptions(object $config): array
	{
		return [
			'unlockURL' => Url::to(['/wallet/unlock']),
			'loginMessageURL' => Url::to(['/certify/login-message']),
			'loginURL' => Url::to(['/certify/login']),
			'requestURL' => Url::to(['/certify/request']),
			'submitURL' => Url::to(['/certify/submit']),
			'retryURL' => Url::to(['/certify/retry']),
			'checkURL' => Url::to(['/certify/check']),
			'attestationURL' => Url::to(['/certify/attestation']),
			// attestato PDF costruito nel browser: modulo e librerie dal bundle, caricati solo al primo download
			'attestationModule' => Url::to('@web/bundles/certify/attestation-pdf.js'),
			'pdfLibModule' => Url::to('@web/bundles/certify/vendor/pdf-lib.esm.min.js'),
			'qrModule' => Url::to('@web/bundles/certify/vendor/uqr.js'),
			'attestationLogo' => Url::to('@web/bundles/certify/blockcert-icon-96.png'),
			'domain' => $config->domain,
			'origin' => $config->origin,
			'registry' => $config->registry,
			'chainId' => (string) ChainConfig::get()->blockchain->chain_id,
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
				'attestationFailed' => Yii::t('app', 'The attestation cannot be created on this device. Please try again.'),
			],
		];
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

	/**
	 * Richiesta di certificazione in BlockCert e transazione da firmare. BlockCert prepara la certify; qui si controlla
	 * tutta (mittente, registro configurato nel wallet, valore zero, dati = certify dell'impronta, chain) e si
	 * aggiungono nonce e gas. Senza sessione BlockCert risponde `login: true`: il browser accede e riprova.
	 */
	public function actionRequest()
	{
		[$config, $userId, $address] = $this->context();
		$title = Yii::$app->request->post('title');
		$hash = Yii::$app->request->post('hash');
		$title = is_string($title) ? trim($title) : '';
		if ($title === '' || mb_strlen($title) > 255 || preg_match('/^[^\p{C}]+$/uD', $title) !== 1
			|| !is_string($hash) || preg_match('/^[0-9a-f]{64}$/D', $hash) !== 1) {
			throw new BadRequestHttpException(Yii::t('app', 'Invalid request.'));
		}
		$session = BlockCertSession::get($userId, $address);
		if ($session === null) {
			return ['success' => false, 'login' => true];
		}
		$chainId = (int) ChainConfig::get()->blockchain->chain_id;
		$client = $this->client($config);
		try {
			$requestId = $client->createRequest($session, $title, $hash, 'eip155:' . $chainId, Yii::$app->language);
			$tx = $client->prepareTx($session, $requestId, Yii::$app->language);
		} catch (BlockCertException $e) {
			return $this->failure($e, $userId);
		}
		if ($tx === null) {
			// già sulla chain (per esempio una transazione di cui BlockCert non aveva l'hash): collegata, niente da firmare
			return ['success' => true, 'certified' => true];
		}
		$data = Erc20::certifyData($hash);
		if (strtolower($tx['from']) !== $address || strtolower($tx['to']) !== $config->registry
			|| !in_array(strtolower($tx['value']), ['0', '0x0'], true) || strtolower($tx['data']) !== $data
			|| strtolower($tx['chainId']) !== '0x' . dechex($chainId)) {
			Yii::warning('BlockCert certify transaction does not match the request', __METHOD__);
			Yii::$app->response->statusCode = 502;
			return ['success' => false, 'error' => Yii::t('app', 'BlockCert prepared an unexpected transaction: nothing was signed.')];
		}
		$ERC20 = $this->erc20($userId);
		if ((int) ChainConfig::get()->blockchain->zerogas === 1) {
			$ERC20->loadGas($address);
		}
		$estimate = $ERC20->estimateGas($address, $config->registry, $data);
		if ($estimate === null) {
			return ['success' => false, 'error' => Yii::t('app', 'The network cannot certify this document now. Please try again later.')];
		}
		$gas = gmp_strval(gmp_div_q(gmp_mul(gmp_init($estimate), 100 + self::GAS_MARGIN_PERCENT), 100));
		if (gmp_cmp($gas, self::GAS_CAP) > 0) {
			Yii::warning('Certify gas estimate above the cap: ' . $estimate, __METHOD__);
			return ['success' => false, 'error' => Yii::t('app', 'The network cannot certify this document now. Please try again later.')];
		}
		$fields = [
			'nonce' => (string) $ERC20->getNonce($address, 'pending'),
			'gasPrice' => '1000',
			'gas' => $gas,
			'to' => $config->registry,
			'value' => '0',
			'data' => $data,
		];
		// SIP-047, decisione 4: una sola operazione firmata alla volta, un invio preparato prima decade
		$id = SigningSlot::open($userId, 'certify', [
			'from' => $address, 'requestId' => $requestId, 'title' => $title, 'hash' => $hash, 'chainId' => $chainId, 'fields' => $fields,
		]);
		return [
			'success' => true, 'id' => $id, 'from' => $address, 'chainId' => (string) $chainId, 'nonce' => $fields['nonce'],
			'gasPrice' => $fields['gasPrice'], 'gasLimit' => $fields['gas'], 'to' => $fields['to'], 'value' => '0', 'data' => $data,
		];
	}

	/**
	 * Riceve solo la firma (r, s, v) della certify preparata: ricompone la transazione, verifica che il firmatario sia il
	 * wallet dell'utente e la invia. Poi registra l'hash in BlockCert; se BlockCert non risponde l'hash resta nel
	 * wallet (stato "sent") per un nuovo tentativo.
	 */
	public function actionSubmit()
	{
		[$config, $userId, $address] = $this->context();
		$prepared = SigningSlot::take($userId, Yii::$app->request->post('id'), 'certify');
		if ($prepared === null || $prepared['from'] !== $address) {
			throw new BadRequestHttpException(Yii::t('app', 'Transaction expired. Please try again.'));
		}
		$r = Yii::$app->request->post('r');
		$s = Yii::$app->request->post('s');
		$v = filter_var(Yii::$app->request->post('v'), FILTER_VALIDATE_INT);
		if (!Erc20::validSignaturePart($r) || !Erc20::validSignaturePart($s, true) || !in_array($v, [27, 28], true)) {
			throw new BadRequestHttpException(Yii::t('app', 'Invalid request.'));
		}
		$ERC20 = $this->erc20($userId);
		$signer = $ERC20->recoverSigner(Erc20::signingHash($prepared['fields'], $prepared['chainId']), $v, $r, $s);
		if ($signer === null || $signer !== $prepared['from']) {
			throw new ForbiddenHttpException(Yii::t('app', 'The signature does not match your wallet.'));
		}
		$sent = $ERC20->sendRaw(Erc20::serializeSigned($prepared['fields'], $prepared['chainId'], $v, $r, $s));
		$txHash = is_string($sent['tx']) ? strtolower($sent['tx']) : '';
		if ($sent['success'] !== 1 || preg_match('/^0x[0-9a-f]{64}$/D', $txHash) !== 1) {
			Yii::warning('Signed certification not accepted by the node', __METHOD__);
			return ['success' => false, 'error' => Yii::t('app', 'The network did not accept the transaction. Please try again.')];
		}
		$certification = new Certification([
			'id_user' => $userId, 'request_id' => $prepared['requestId'], 'title' => $prepared['title'],
			'document_hash' => $prepared['hash'], 'tx_hash' => $txHash, 'status' => Certification::STATUS_SENT,
		]);
		if (!$certification->save()) {
			Yii::error('Certification not saved: ' . implode(',', array_keys($certification->errors)), __METHOD__);
		}
		Logs::write('BlockCert certification sent: ' . Yii::$app->user->identity->username);
		$registered = false;
		$session = BlockCertSession::get($userId, $address);
		if ($session !== null) {
			try {
				$this->client($config)->submitTx($session, (int) $prepared['requestId'], $txHash);
				$registered = true;
			} catch (BlockCertException $e) {
				if ($e->reason === BlockCertException::SESSION_EXPIRED) {
					BlockCertSession::clear($userId);
				}
			}
		}
		if ($registered && !$certification->isNewRecord) {
			$certification->status = Certification::STATUS_REGISTERED;
			$certification->save(false, ['status', 'updated_at']);
		}
		return ['success' => true, 'txHash' => $txHash, 'registered' => $registered];
	}

	/**
	 * Nuova registrazione in BlockCert dell'hash già inviato (BlockCert non rispondeva). BlockCert accetta di nuovo
	 * lo stesso hash per la stessa richiesta senza duplicati. Senza sessione: `login: true`, come per la richiesta.
	 */
	public function actionRetry()
	{
		[$config, $userId, $address] = $this->context();
		$certification = $this->ownCertification($userId, [Certification::STATUS_SENT]);
		$session = BlockCertSession::get($userId, $address);
		if ($session === null) {
			return ['success' => false, 'login' => true];
		}
		try {
			$this->client($config)->submitTx($session, (int) $certification->request_id, $certification->tx_hash);
		} catch (BlockCertException $e) {
			if ($e->reason === BlockCertException::REJECTED && $e->status === 409) {
				Yii::$app->response->statusCode = 409;
				return ['success' => false, 'error' => Yii::t('app', 'BlockCert has another transaction for this request: see your certifications on BlockCert.')];
			}
			return $this->failure($e, $userId);
		}
		$certification->status = Certification::STATUS_REGISTERED;
		$certification->save(false, ['status', 'updated_at']);
		return ['success' => true];
	}

	/** Stato della richiesta in BlockCert per la certificazione registrata (BlockCert rilegge la ricevuta quando serve). */
	public function actionCheck()
	{
		[$config, $userId, $address] = $this->context();
		$certification = $this->ownCertification($userId, [Certification::STATUS_REGISTERED]);
		$session = BlockCertSession::get($userId, $address);
		if ($session === null) {
			return ['success' => false, 'login' => true];
		}
		try {
			$status = $this->client($config)->check($session, (int) $certification->request_id);
		} catch (BlockCertException $e) {
			return $this->failure($e, $userId);
		}
		// esito definitivo salvato nel wallet: la pagina lo mostra anche dopo, e da confermata si scarica l'attestato
		$final = ['confirmed' => Certification::STATUS_CONFIRMED, 'failed' => Certification::STATUS_FAILED][$status] ?? null;
		if ($final !== null) {
			$certification->status = $final;
			$certification->save(false, ['status', 'updated_at']);
		}
		return ['success' => true, 'status' => $status, 'label' => self::statusLabel($status), 'final' => $final !== null];
	}

	/**
	 * Dati e testi dell'attestato di una certificazione confermata, presi da BlockCert con la sessione dell'utente.
	 * Prima di passarli al browser si confrontano con la certificazione salvata nel wallet: stessa transazione,
	 * stessa impronta, wallet dell'utente, verifica pubblica su BlockCert.
	 */
	public function actionAttestation()
	{
		[$config, $userId, $address] = $this->context();
		$certification = $this->ownCertification($userId, [Certification::STATUS_CONFIRMED]);
		$session = BlockCertSession::get($userId, $address);
		if ($session === null) {
			return ['success' => false, 'login' => true];
		}
		try {
			$attestation = $this->client($config)->attestation($session, (int) $certification->request_id, Yii::$app->language);
		} catch (BlockCertException $e) {
			if ($e->reason === BlockCertException::REJECTED && $e->status === 409) {
				Yii::$app->response->statusCode = 409;
				return ['success' => false, 'error' => Yii::t('app', 'BlockCert cannot confirm this certification on the blockchain now. Please try again later.')];
			}
			return $this->failure($e, $userId);
		}
		$data = $attestation['data'];
		if (strtolower($data['txHash']) !== $certification->tx_hash || $data['documentHash'] !== $certification->document_hash
			|| strtolower($data['walletAddress']) !== $address || strtolower($data['contractAddress']) !== $config->registry
			|| !str_starts_with($data['verifyUrl'], $config->origin . '/verify?')) {
			Yii::warning('BlockCert attestation does not match the certification', __METHOD__);
			Yii::$app->response->statusCode = 502;
			return ['success' => false, 'error' => Yii::t('app', 'BlockCert sent an attestation that does not match this certification.')];
		}
		return ['success' => true] + $attestation;
	}

	/** Testo dello stato di una richiesta BlockCert. */
	public static function statusLabel(string $status): string
	{
		$labels = [
			'awaiting_user_tx' => 'Waiting for the transaction',
			'pending_confirmation' => 'Waiting for confirmation on the blockchain',
			'confirmed' => 'Certified',
			'failed' => 'Not certified: the transaction failed',
		];
		return Yii::t('app', $labels[$status] ?? 'Unknown');
	}

	/** ultima certificazione inviata dall'utente, in evidenza nella pagina "Certifica un documento" */
	private static function lastCertification(int $userId): ?Certification
	{
		return Certification::find()->where(['id_user' => $userId])->orderBy(['id' => SORT_DESC])->limit(1)->one();
	}

	/** una certificazione dell'utente, solo se l'id inviato è suo e la certificazione è in uno degli stati attesi */
	private function ownCertification(int $userId, array $statuses): Certification
	{
		$id = filter_var(Yii::$app->request->post('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		$certification = $id === false ? null : Certification::findOne(['id' => $id, 'id_user' => $userId]);
		if ($certification === null || !in_array($certification->status, $statuses, true)) {
			throw new BadRequestHttpException(Yii::t('app', 'Invalid request.'));
		}
		return $certification;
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

	/** accesso alla chain (i test offline lo sostituiscono) */
	protected function erc20(int $userId): Erc20
	{
		return new Erc20($userId);
	}

	/** client di BlockCert (i test lo sostituiscono con uno su trasporto finto) */
	protected function client(object $config): BlockCertClient
	{
		return new BlockCertClient($config);
	}

	private function failure(BlockCertException $e, ?int $userId = null): array
	{
		if ($e->reason === BlockCertException::SESSION_EXPIRED) {
			// sessione chiusa da BlockCert: nuovo accesso dal browser, poi la stessa richiesta
			if ($userId !== null) {
				BlockCertSession::clear($userId);
			}
			return ['success' => false, 'login' => true];
		}
		if ($e->reason === BlockCertException::REJECTED && $e->status === 409) {
			Yii::$app->response->statusCode = 409;
			return ['success' => false, 'error' => Yii::t('app', 'This document is already certified with your wallet, or waiting for confirmation: see your certifications on BlockCert.')];
		}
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
