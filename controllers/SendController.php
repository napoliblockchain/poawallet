<?php

namespace app\controllers;

use Yii;
use yii\filters\AccessControl;
use yii\web\Controller;
use yii\web\Response;
use yii\web\HttpException;
use yii\filters\VerbFilter;

use app\models\Transactions;
use app\components\WalletKeyCipher;
use app\models\MPWallets;
use app\models\SendForm;

use yii\bootstrap5\ActiveForm;
use yii\helpers\Json;
use yii\helpers\Url;

use app\components\WebApp;

use app\components\Settings;
use app\components\Erc20;
use app\components\NotificationService;

class SendController extends Controller
{
	public function beforeAction($action)
	{
		// SIP-045: CSRF on the browser-signing endpoints; the old send stays as it was until it is removed (step F)
		$this->enableCsrfValidation = in_array($action->id, ['prepare', 'submit'], true);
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
					'prepare' => ['POST'],
					'submit' => ['POST'],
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
	/**
	 * List send page
	 */
	public function actionIndex()
 	{
 		$fromAddress = MPWallets::find()->userAddress(Yii::$app->user->id);
		if (null === $fromAddress){
			$session = Yii::$app->session;
			$string = Yii::$app->security->generateRandomString(32);
			$session->set('token-wizard', $string );
			return $this->redirect(['wizard/index','token' => $string]);
		}

		$formModel = new SendForm; //form di input dei dati

		if (Yii::$app->request->isAjax && $formModel->load(Yii::$app->request->post())) {
		    Yii::$app->response->format = Response::FORMAT_JSON;
		    return ActiveForm::validate($formModel);
		}

		if ($formModel->load(Yii::$app->request->post()) && $formModel->validate()) {
        	return $this->redirect(['/wallet/index']);
    	}

		$node = Settings::poa();

 		return $this->render('index', [
 			'fromAddress' => $fromAddress,
			'sendForm' => $formModel,
			'balance' => Yii::$app->Erc20->tokenBalance($fromAddress),
			'balance_gas' => Yii::$app->Erc20->gasBalance($fromAddress),
			'node' => $node,
 		]);
 	}
	public function actionGasLimit()
	{
		$fromAddress = $_POST['from'];
		$toAddress = $_POST['to'];
		$amount = $_POST['amount'];

		$return = ['success'=>false,'gasLimit'=>0];

		$formModel = new SendForm; //form di input dei dati
		if (!$formModel->validate(Yii::$app->request->post())) {
		    return $response;
		}

		$ERC20 = new Yii::$app->Erc20(Yii::$app->user->id);
		$gasLimit = $ERC20->getGasLimit($toAddress,$fromAddress,$amount);

		if (null !== $gasLimit){
			$return = ['success'=>true,'gasLimit'=>$gasLimit];
		}
		return Json::encode($return);
	}

	/**
	 * List send page
	 */
	public function actionGenerateTransaction()
 	{
		$WebApp = new WebApp;

		$fromAccount = $_POST['from'];
 		$toAccount = $_POST['to'];
 		$amount = $_POST['amount'];
		$memo = $_POST['memo'];
		$encrypted = $_POST['prv_key'];
		// password del wallet: decifrata solo se appartiene all'utente loggato
		$storedPassword = WebApp::decryptForUser($_POST['prv_pas'] ?? null, (int) Yii::$app->user->id);
		if (null === $storedPassword){
			throw new HttpException(403,'Cannot decrypt private key.');
		}
		$passphrase = $storedPassword['value'];
		$decrypted = is_string($encrypted) ? WalletKeyCipher::decrypt($encrypted, $passphrase) : null;
		if (null === $decrypted){
			throw new HttpException(404,'Cannot decrypt private key.');
		}

		$id_user = Yii::$app->user->id;

		$settings = Settings::poa($id_user);
		$ERC20 = new Yii::$app->Erc20($id_user);

		// carico il gas in caso questo sia a 0 MA SOLO
		// se mi trovo sul network POA 2 e 3 inserito di default
		// nel DB
		// zerogas => 1

		if ($settings->blockchain->zerogas == 1){
			$gasBalance = $ERC20->loadGas($fromAccount);
		} else {
			$gasBalance = $ERC20->gasBalance($fromAccount);
		}

		// carico le informazioni relative al blocco attuale
		$block = $ERC20->getBlockInfo();

		// imposto il valore del nonce attuale
		$nonce = $ERC20->getNonce($fromAccount);

		// genero la transazione nell'intervallo del nonce
		$maxNonce = $nonce + 10;
		while ($nonce < $maxNonce)
		{
			$tx = $ERC20->SendToken([
				'nonce' => $nonce,
				'from' => $fromAccount, //indirizzo commerciante
				'contractAddress' => $settings->smartContract->smart_contract_address, //indirizzo contratto
				'toAccount' => $toAccount,
				'amount' => $amount, // $amountForContract,
				'gas' => '0x200b20', // $gas se supera l'importo 0x200b20 va in eerrore gas exceed limit !!!!!!
				'gasPrice' => '1000', // gasPrice giusto?
				'value' => '0',
				'chainId' => $settings->blockchain->chain_id,
				'decryptedSign' => $decrypted,
				'reference' => Erc20::napayReference($memo),
			]);

			if ($tx['success'] == true){
				break;
			} else {
				$nonce++;
			}
		}
		if ($tx['success'] == false){
			throw new HttpException(505,'Error: '.$tx['message']);
		}

		$tokens = $this->recordSent($id_user, $fromAccount, $toAccount, $amount, $memo, $tx['tx'], $block->number);

		// nessuna notifica all'invio: mittente e destinatario la ricevono solo a transazione completata
		// (actionValidateTransaction o indicizzatore wallet-realtime)

		//adesso posso uscire CON IL JSON DA REGISTRARE NEL SW.
		$data = [
			'id' => $WebApp->encrypt($tokens->id), //NECESSARIO PER IL SALVATAGGIO IN  indexedDB quando ritorna al Service Worker
			'status' => $tokens->status,
			'url' => Url::to(['/send/validate-transaction']),
			'row' => $WebApp->showTransactionRow($tokens,$fromAccount,false,'send'),
			'gas' => $gasBalance,
			// password salvata nel formato precedente: il browser la sostituisce con quella legata all'utente
			'prv_pas_upgraded' => $storedPassword['legacy'] ? WebApp::encryptForUser($passphrase, (int) Yii::$app->user->id) : null,
		];

		return $this->json($data);
 	}

	/**
	 * SIP-045 passo D: prepara un invio da firmare nel browser. Mittente = indirizzo registrato per l'utente (mai dal
	 * browser), importo e saldo controllati qui. I campi restano in cache per 5 minuti, una sola volta, per l'utente.
	 */
	public function actionPrepare()
	{
		Yii::$app->response->format = Response::FORMAT_JSON;
		$userId = (int) Yii::$app->user->id;
		$from = MPWallets::find()->userAddress($userId);
		if ($from === null) {
			throw new HttpException(409, 'Wallet not found.');
		}
		$to = Yii::$app->request->post('to');
		$memo = Yii::$app->request->post('memo', '');
		$settings = Settings::poa($userId);
		$units = Erc20::amountUnits(Yii::$app->request->post('amount'), (int) $settings->smartContract->decimals);
		if (!is_string($to) || preg_match('/^0x[0-9a-fA-F]{40}$/D', $to) !== 1 || !is_string($memo) || mb_strlen($memo) > 500
			|| $units === null || $units === '0') {
			throw new \yii\web\BadRequestHttpException(Yii::t('app', 'Invalid request.'));
		}
		// niente invii al proprio wallet: non spostano nulla e consumerebbero gas del faucet
		if (strcasecmp($to, $from) === 0) {
			return ['success' => false, 'error' => Yii::t('app', 'You cannot send tokens to your own wallet.')];
		}
		$ERC20 = new Erc20($userId);
		if (gmp_cmp(gmp_init($units, 10), gmp_init((string) ($ERC20->tokenBalance($from) ?: '0'), 10)) > 0) {
			return ['success' => false, 'error' => Yii::t('app', 'Amount is higher than Balance.')];
		}
		if ($settings->blockchain->zerogas == 1) {
			$ERC20->loadGas($from);
		}
		$fields = [
			'nonce' => (string) $ERC20->getNonce($from, 'pending'),
			'gasPrice' => '1000',
			'gas' => '2100000',
			'to' => strtolower($settings->smartContract->smart_contract_address),
			'value' => '0',
			'data' => Erc20::transferData($to, $units, Erc20::napayReference($memo)),
		];
		$id = bin2hex(random_bytes(16));
		$chainId = (int) $settings->blockchain->chain_id;
		Yii::$app->cache->set(self::preparedKey($id), [
			'user' => $userId, 'from' => strtolower($from), 'to' => $to, 'amount' => (string) Yii::$app->request->post('amount'),
			'memo' => $memo, 'chainId' => $chainId, 'fields' => $fields,
		], 300);

		return [
			'success' => true, 'id' => $id, 'from' => $from, 'chainId' => (string) $chainId, 'nonce' => $fields['nonce'],
			'gasPrice' => $fields['gasPrice'], 'gasLimit' => $fields['gas'], 'to' => $fields['to'], 'value' => '0', 'data' => $fields['data'],
		];
	}

	/**
	 * SIP-045 passo D: riceve solo la firma (r, s, v) della transazione preparata, la ricompone con i campi in cache,
	 * verifica che il firmatario sia il wallet dell'utente (ecrecover della chain) e la invia. Una sola volta per id.
	 */
	public function actionSubmit()
	{
		Yii::$app->response->format = Response::FORMAT_JSON;
		$userId = (int) Yii::$app->user->id;
		$id = Yii::$app->request->post('id');
		$prepared = is_string($id) && preg_match('/^[0-9a-f]{32}$/D', $id) === 1 ? Yii::$app->cache->get(self::preparedKey($id)) : false;
		if (!is_array($prepared) || $prepared['user'] !== $userId) {
			throw new \yii\web\BadRequestHttpException(Yii::t('app', 'Transaction expired. Please try again.'));
		}
		Yii::$app->cache->delete(self::preparedKey($id));
		$r = Yii::$app->request->post('r');
		$s = Yii::$app->request->post('s');
		$v = filter_var(Yii::$app->request->post('v'), FILTER_VALIDATE_INT);
		if (!Erc20::validSignaturePart($r) || !Erc20::validSignaturePart($s, true) || !in_array($v, [27, 28], true)) {
			throw new \yii\web\BadRequestHttpException(Yii::t('app', 'Invalid request.'));
		}
		$ERC20 = new Erc20($userId);
		$signer = $ERC20->recoverSigner(Erc20::signingHash($prepared['fields'], $prepared['chainId']), $v, $r, $s);
		if ($signer === null || $signer !== $prepared['from']) {
			throw new \yii\web\ForbiddenHttpException(Yii::t('app', 'The signature does not match your wallet.'));
		}
		$sent = $ERC20->sendRaw(Erc20::serializeSigned($prepared['fields'], $prepared['chainId'], $v, $r, $s));
		if ($sent['success'] !== 1) {
			Yii::warning('Signed transfer not accepted by the node: ' . $sent['message'], __METHOD__);
			return ['success' => false, 'error' => Yii::t('app', 'The network did not accept the transaction. Please try again.')];
		}
		$tokens = $this->recordSent($userId, $prepared['from'], $prepared['to'], $prepared['amount'], $prepared['memo'], $sent['tx'],
			$ERC20->getBlockInfo()->number);

		return [
			'success' => true,
			'id' => WebApp::encrypt($tokens->id), // chiave del record in IndexedDB per la verifica dal service worker
			'status' => $tokens->status,
			'url' => Url::to(['/send/validate-transaction']),
			'row' => (new WebApp)->showTransactionRow($tokens, $prepared['from'], false, 'send'),
		];
	}

	private static function preparedKey(string $id): string
	{
		return 'send-prepared:' . $id;
	}

	/** invio registrato in archivio, stato "new" fino alla ricevuta (validate-transaction o indicizzatore) */
	private function recordSent(int $userId, string $from, string $to, $amount, $memo, string $txhash, $blockNumber): Transactions
	{
		$timestamp = time();
		$tokens = new Transactions;
		$tokens->id_user = $userId;
		$tokens->status = 'new';
		$tokens->type = 'token';
		$tokens->token_price = $amount;
		$tokens->token_received = 0;
		$tokens->invoice_timestamp = $timestamp;
		$tokens->expiration_timestamp = $timestamp + 15 * 60;
		$tokens->from_address = $from;
		$tokens->to_address = $to;
		$tokens->blocknumber = $blockNumber;
		$tokens->txhash = $txhash;
		$tokens->message = $memo;
		if (!$tokens->save()) {
			Yii::error('Sent transaction not saved: ' . Json::encode(array_keys($tokens->errors)), __METHOD__);
			throw new HttpException(500, Yii::t('app', 'Transaction sent but not saved. It will appear after the next sync.'));
		}
		return $tokens;
	}

	// cerca la ricevuta dal transaction hash
	// funzione invocata dal sw

	// testing::
	// curl -X POST -d 'id=S2hNeTVGQTkzWis0ekN3RDV3RVRmdz09' http://localhost:8080/index.php?r=wallet%2Fvalidate-transaction
	public function actionValidateTransaction()
	{
		set_time_limit(0); //imposto il time limit unlimited
		$WebApp = new WebApp;
		$requests = 1;
		$receipt = null;
		if (isset($_POST['pending']) && $_POST['pending'] == true){
			$maxrequests = 2;
		} else {
			$maxrequests = 30;
		}

		$tokens = Transactions::findOne($WebApp->decrypt($_POST['id'] ?? ''));
		if (null === $tokens || !$tokens->belongsToUser((int) Yii::$app->user->id)){
			throw new HttpException(404,'Transaction not found.');
		}
		$ERC20 = new Yii::$app->Erc20($tokens->id_user);

		while ($requests < $maxrequests)
		{
			$receipt = $ERC20->getReceipt($tokens->txhash);

			if ($receipt !== null){
				// ok, the transaction has mind in a new block
				break;
			}
			$requests ++;
			sleep(1);
		}
		if ($receipt === null){
			$data = [
				'id' => $_POST['id'], //NECESSARIO PER IL SALVATAGGIO IN  indexedDB quando ritorna al Service Worker
				'status' => $tokens->status,
				'success' => false,
			];
		} else {
			// esito dalla ricevuta: una transazione fallita sulla chain non è "complete"
			$succeeded = in_array(strtolower((string) ($receipt->status ?? '')), ['0x1', '1'], true);
			// passaggio atomico allo stato finale: anche l'indicizzatore wallet-realtime lo tenta (riga bloccata);
			// notifica solo chi lo fa davvero, così ogni trasferimento ha una sola coppia di notifiche
			$changed = Transactions::updateAll(
				['status' => $succeeded ? 'complete' : 'failed', 'blocknumber' => $receipt->blockNumber, 'token_received' => $succeeded ? $tokens->token_price : 0],
				['and', ['id' => $tokens->id], ['not in', 'status', ['complete', 'failed']]]
			);
			$tokens->refresh();

			$settings = Settings::poa($tokens->id_user);
		}
		if ($receipt !== null && $changed === 1 && $tokens->status === 'complete') {
			$pushOptions = NotificationService::transferCompleted($tokens, $settings->smartContract->symbol);
		}
		if ($receipt !== null) {
			//adesso posso uscire CON IL JSON DA REGISTRARE NEL SW.
			$balance = $ERC20->tokenBalance($tokens->from_address);
			$data = [
				'id' => $_POST['id'], //NECESSARIO PER IL SALVATAGGIO IN  indexedDB quando ritorna al Service Worker
				'status' => $tokens->status,
				'success' => true,
				'row' => $WebApp->showTransactionRow($tokens,$tokens->from_address,false,'send'),
				'balance' => $balance,
				'pushoptions' => $pushOptions ?? null,
				'formatted_balance' => $WebApp->si_formatter($balance),
			];

		}

		return $this->json($data);

	}

	private static function json ($data)
	{
		Yii::$app->response->format = Response::FORMAT_JSON;
		return $data;
	}

}
