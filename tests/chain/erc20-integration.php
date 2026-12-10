<?php
// Integration test of app\components\Erc20 against the development chain (compose profile "chain").
// Needs: migrated MySQL (DB_* env), chain data volume mounted read-only at CHAIN_DATA_DIR (tts.json, key).
// Every result is cross-checked with independent JSON-RPC calls.
// Run inside the wallet container: php tests/chain/erc20-integration.php
// come in sviluppo (php.ini-development): anche le deprecazioni diventano errori.
// CHAIN_IT_STRICT=0 per eseguirlo come in produzione (deprecazioni ignorate).
if (getenv('CHAIN_IT_STRICT') !== '0') {
    error_reporting(E_ALL);
    set_error_handler(function ($severity, $message, $file, $line) {
        throw new ErrorException($message, 0, $severity, $file, $line);
    });
} else {
    error_reporting(E_ALL & ~E_DEPRECATED);
}
// debug off: error output must never dump environment variables (secrets)
define('YII_DEBUG', false);
define('YII_ENV', 'test');
$root = getenv('NAPAY_TEST_APP_ROOT') ?: dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require $root . '/vendor/yiisoft/yii2/Yii.php';

$chainDir = getenv('CHAIN_DATA_DIR') ?: '/chain';
$tts = json_decode(file_get_contents("$chainDir/tts.json"), true);
$holderKey = preg_replace('/^0x/', '', trim(file_get_contents("$chainDir/key")));
$rpcUrl = getenv('CHAIN_RPC_URL') ?: $tts['rpc'];

$config = require $root . '/config/web.php';
unset($config['bootstrap']);
$config['components']['user']['enableSession'] = false;
$app = new yii\web\Application($config);
$db = $app->db;

$checks = 0;
function check($condition, $label) {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    $checks++;
    echo "  ok  $label\n";
}
function rpc($method, $params = []) {
    global $rpcUrl;
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: application/json',
        'content' => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])]]);
    $res = json_decode(file_get_contents($rpcUrl, false, $ctx), true);
    if (isset($res['error'])) throw new RuntimeException("rpc $method: " . $res['error']['message']);
    return $res['result'];
}
function tokenBalanceRpc($token, $address) {
    $data = '0x70a08231' . str_pad(substr(strtolower($address), 2), 64, '0', STR_PAD_LEFT);
    return gmp_strval(gmp_init(rpc('eth_call', [['to' => $token, 'data' => $data], 'latest']), 16));
}
function waitReceipt($hash, $erc20) {
    for ($i = 0; $i < 30; $i++) {
        $receipt = $erc20->getReceipt($hash);
        if ($receipt !== null) return $receipt;
        sleep(1);
    }
    throw new RuntimeException("receipt not found for $hash");
}

// --- fixture: utente e wallet (rete e token dalle variabili d'ambiente) ---
$holder = $tts['holder'];
$userId = 990001;
$db->createCommand()->delete('mp_wallets', ['id_user' => $userId])->execute();
$db->createCommand()->delete('mp_users', ['id' => $userId])->execute();
$db->createCommand()->insert('mp_users', ['id' => $userId, 'username' => 'chain-it@example.com', 'password' => 'x',
    'oauth_provider' => 'test', 'email' => 'chain-it@example.com', 'status_activation_code' => 1])->execute();
$db->createCommand()->insert('mp_wallets', ['id_user' => $userId, 'wallet_address' => $holder, 'blocknumber' => '0x0'])->execute();
$app->user->setIdentity(app\models\Users::findOne($userId));

$erc20 = new app\components\Erc20($userId);
$recipient = '0x' . bin2hex(random_bytes(20));

echo "Chain {$tts['chainId']} @ $rpcUrl, TTS {$tts['address']}\n";

// --- lettura ---
$block = $erc20->getBlockInfo();
check(hexdec($block->number) > 0 && hexdec($block->number) <= hexdec(rpc('eth_blockNumber')), 'getBlockInfo: latest block');

$nonce = $erc20->getNonce($holder);
check(is_int($nonce) && $nonce === hexdec(rpc('eth_getTransactionCount', [$holder, 'latest'])), 'getNonce matches eth_getTransactionCount');

check((string) $erc20->tokenBalance($holder) === tokenBalanceRpc($tts['address'], $holder), 'tokenBalance matches balanceOf via eth_call');

check($erc20->gasBalance($holder) > 0, 'gasBalance of funded holder > 0');

$gasLimit = $erc20->getGasLimit($recipient, $holder, '12.34');
check(is_numeric($gasLimit) && (int) $gasLimit > 21000, 'getGasLimit: estimateGas for transfer');

// --- invio token firmato lato server ---
$before = tokenBalanceRpc($tts['address'], $holder);
$sent = $erc20->sendToken([
    'nonce' => $erc20->getNonce($holder),
    'from' => $holder,
    'contractAddress' => $tts['address'],
    'toAccount' => $recipient,
    'amount' => '12.34',
    'gas' => '0x200b20',
    'gasPrice' => '1000',
    'value' => '0',
    'chainId' => $tts['chainId'],
    'decryptedSign' => $holderKey,
]);
check(($sent['success'] ?? 0) === 1 && preg_match('/^0x[0-9a-f]{64}$/', (string) $sent['tx']), 'sendToken: raw transaction accepted');
$receipt = waitReceipt($sent['tx'], $erc20);
check($receipt->status === '0x1', 'sendToken: receipt status success');
check(hexdec(rpc('eth_getTransactionByHash', [$sent['tx']])['gasPrice']) === 1000, 'sendToken: gasPrice 1000 wei on chain');
check(tokenBalanceRpc($tts['address'], $recipient) === '1234', 'recipient received 12.34 TTS (1234 units)');
check(app\components\Erc20::transferAmount($receipt, $tts['address'], 2) === 12.34, 'Real receipt: 12.34 TTS read from the token Transfer log');
check(gmp_strval(gmp_sub($before, tokenBalanceRpc($tts['address'], $holder))) === '1234', 'holder balance decreased by 1234 units');
check((string) $erc20->tokenBalance($recipient) === '1234', 'tokenBalance of recipient via Erc20');
check(strlen(rpc('eth_getTransactionByHash', [$sent['tx']])['input']) === 2 + 68 * 2, 'sendToken without reference: plain transfer calldata');

// --- riferimento di pagamento Napay (SIP-021 fase 3) accodato ai dati di transfer ---
$reference = bin2hex(random_bytes(16));
check(app\components\Erc20::napayReference('napay:' . $reference) === $reference, 'napayReference: Napay memo recognized');
foreach (['chain-it', 'napay:' . strtoupper($reference), 'napay:' . $reference . "\n", 'napay:' . substr($reference, 1), null] as $memo) {
    check(app\components\Erc20::napayReference($memo) === null, 'napayReference: ignores ' . json_encode($memo));
}
$withReference = $erc20->sendToken(['nonce' => $erc20->getNonce($holder), 'from' => $holder, 'contractAddress' => $tts['address'], 'toAccount' => $recipient,
    'amount' => '0.50', 'gas' => '0x200b20', 'gasPrice' => '1000', 'value' => '0', 'chainId' => $tts['chainId'], 'decryptedSign' => $holderKey, 'reference' => $reference]);
check(($withReference['success'] ?? 0) === 1 && waitReceipt($withReference['tx'], $erc20)->status === '0x1', 'sendToken with reference: mined with success');
$input = rpc('eth_getTransactionByHash', [$withReference['tx']])['input'];
check(strlen($input) === 2 + 84 * 2 && str_ends_with($input, $reference) && tokenBalanceRpc($tts['address'], $recipient) === '1284', 'sendToken with reference: calldata = transfer + 16-byte reference, amount unchanged');
try {
    $erc20->sendToken(['nonce' => 0, 'from' => $holder, 'contractAddress' => $tts['address'], 'toAccount' => $recipient, 'amount' => '0.01',
        'gas' => '0x200b20', 'gasPrice' => '1000', 'value' => '0', 'chainId' => $tts['chainId'], 'decryptedSign' => $holderKey, 'reference' => 'zz']);
    check(false, 'sendToken rejects a malformed reference before signing');
} catch (InvalidArgumentException $e) {
    check(true, 'sendToken rejects a malformed reference before signing');
}

// --- invio tramite SendController: password legata all'utente, formato precedente, password di altri ---
$password = 'chain-it-password';
$prvKey = Nullix\JsAesPhp\JsAesPhp::encrypt($holderKey, $password);
// chiave come la salva il browser (CryptoJS, procedura guidata e ripristino) e come la cifra js-aes-php
check(app\components\WalletKeyCipher::decrypt(app\components\WalletKeyCipher::encryptCryptoJs($holderKey, $password), $password) === $holderKey
    && app\components\WalletKeyCipher::decrypt($prvKey, $password) === $holderKey, 'Wallet key decrypted in browser (CryptoJS) and js-aes-php formats');
check(app\components\WalletKeyCipher::decrypt(app\components\WalletKeyCipher::encryptCryptoJs($holderKey, $password), 'wrong') === null
    && app\components\WalletKeyCipher::decrypt('{"ct":"x","iv":"zz","s":"00"}', $password) === null && app\components\WalletKeyCipher::decrypt('nonsense', $password) === null,
    'Wrong password or malformed key: null, no exception');
$beforeSend = tokenBalanceRpc($tts['address'], $recipient);
$send = function ($prvPas, $memo = 'chain-it', $key = null) use ($app, $holder, $recipient, $prvKey) {
    $_POST = ['from' => $holder, 'to' => $recipient, 'amount' => '1.00', 'memo' => $memo, 'prv_key' => $key ?? $prvKey, 'prv_pas' => $prvPas];
    $app->request->setBodyParams($_POST);
    $controller = new app\controllers\SendController('send', $app);
    $app->controller = $controller;
    return $controller->runAction('generate-transaction');
};
foreach (['bound' => app\components\WebApp::encryptForUser($password, $userId), 'legacy' => app\components\WebApp::encrypt($password)] as $kind => $prvPas) {
    $res = $send($prvPas);
    check(isset($res['id']) && $res['status'] === 'new', "send/generate-transaction accepted ($kind password)");
    $upgraded = $res['prv_pas_upgraded'];
    check($kind === 'bound' ? $upgraded === null
        : app\components\WebApp::decryptForUser($upgraded, $userId)['value'] === $password, "prv_pas upgrade returned only for legacy ($kind)");
    $saved = app\models\Transactions::findOne(app\components\WebApp::decrypt($res['id']));
    check(waitReceipt($saved->txhash, $erc20)->status === '0x1', "send/generate-transaction mined ($kind)");
}
// invio con la chiave nel formato del browser: era il caso rotto ("Invalid encryptedValue")
$res = $send(app\components\WebApp::encryptForUser($password, $userId), 'chain-it', app\components\WalletKeyCipher::encryptCryptoJs($holderKey, $password));
$saved = app\models\Transactions::findOne(app\components\WebApp::decrypt($res['id']));
check(waitReceipt($saved->txhash, $erc20)->status === '0x1', 'send/generate-transaction mined with the key saved by the browser (CryptoJS)');
check(gmp_strval(gmp_sub(tokenBalanceRpc($tts['address'], $recipient), $beforeSend)) === '300', 'recipient received 3 x 1.00 TTS through the controller');
try {
    $send(app\components\WebApp::encryptForUser($password, $userId + 1));
    check(false, 'password bound to another user must be rejected');
} catch (yii\web\HttpException $e) {
    check($e->statusCode === 403, 'password bound to another user rejected (403)');
}
$controllerReference = bin2hex(random_bytes(16));
$res = $send(app\components\WebApp::encryptForUser($password, $userId), 'napay:' . $controllerReference);
$saved = app\models\Transactions::findOne(app\components\WebApp::decrypt($res['id']));
check(waitReceipt($saved->txhash, $erc20)->status === '0x1' && str_ends_with(rpc('eth_getTransactionByHash', [$saved->txhash])['input'], $controllerReference)
    && $saved->message === 'napay:' . $controllerReference, 'send/generate-transaction: Napay QR memo appended as payment reference');
// --- "Verifica stato" del dettaglio: chiude la transazione ancora aperta e notifica una sola volta ---
// l'invio non crea notifiche; destinatario senza wallet qui: solo il mittente
$sentNotes = static fn() => (int) $db->createCommand("SELECT COUNT(*) FROM mp_notifications_readers r JOIN mp_notifications n ON n.id = r.id_notification
    WHERE r.id_user = :u AND n.description LIKE 'A transaction you sent of %'", [':u' => $userId])->queryScalar();
check($saved->status === 'new' && $sentNotes() === 0, 'send/generate-transaction: no notification at submission');
$check = function (string $hash) use ($app) {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $app->request->enableCsrfValidation = false;
    $app->response->clear();
    try { return $app->runAction('transactions/get-transaction-details', ['txhash' => $hash]); }
    finally { $_SERVER['REQUEST_METHOD'] = 'GET'; $app->request->enableCsrfValidation = true; }
};
check($check($saved->txhash) === ['success' => true, 'status' => 'complete'] && $sentNotes() === 1, 'Status check closes the open transaction and notifies the sender once');
$saved->refresh();
check((float) $saved->token_received === 1.0 && hexdec((string) $saved->blocknumber) > 0, 'Status check: amount and block from the receipt');
check($check($saved->txhash) === ['success' => true, 'status' => 'complete'] && $sentNotes() === 1, 'Status check again: no second notification');
$db->createCommand()->delete('mp_notifications_readers', ['id_user' => $userId])->execute();
$db->createCommand()->delete('transactions', ['id_user' => $userId])->execute();

// --- SIP-045 passo D: il server prepara, il browser firma (qui la stessa firma con la chiave del holder), il server invia ---
$otherUserId = 990003;
$db->createCommand()->delete('mp_users', ['id' => $otherUserId])->execute();
$db->createCommand()->insert('mp_users', ['id' => $otherUserId, 'username' => 'chain-it-2@example.com', 'password' => 'x',
    'oauth_provider' => 'test', 'email' => 'chain-it-2@example.com', 'status_activation_code' => 1])->execute();
$api = function (string $action, array $post, bool $csrfOff = true, string $method = 'POST') use ($app) {
    $_SERVER['REQUEST_METHOD'] = $method;
    $_POST = $post;
    $app->request->setBodyParams($post);
    $app->request->enableCsrfValidation = !$csrfOff;
    $app->response->clear();
    $controller = new app\controllers\SendController('send', $app);
    $app->controller = $controller;
    try { return $controller->runAction($action); }
    finally { $_SERVER['REQUEST_METHOD'] = 'GET'; $app->request->enableCsrfValidation = true; }
};
$httpCode = function (callable $fn) {
    try { $fn(); } catch (yii\web\HttpException $e) { return $e->statusCode; }
    return 200;
};
$signPrepared = function (array $prepared, string $key) {
    $fields = ['nonce' => $prepared['nonce'], 'gasPrice' => $prepared['gasPrice'], 'gas' => $prepared['gasLimit'], 'to' => $prepared['to'],
        'value' => $prepared['value'], 'data' => $prepared['data']];
    $sig = (new kornrunner\Secp256k1())->sign(app\components\Erc20::signingHash($fields, (int) $prepared['chainId']), $key);
    return ['id' => $prepared['id'], 'r' => '0x' . str_pad(gmp_strval($sig->getR(), 16), 64, '0', STR_PAD_LEFT),
        's' => '0x' . str_pad(gmp_strval($sig->getS(), 16), 64, '0', STR_PAD_LEFT), 'v' => 27 + $sig->getRecoveryParam()];
};
$browserReference = bin2hex(random_bytes(16));
$beforeBrowser = tokenBalanceRpc($tts['address'], $recipient);
$prepared = $api('prepare', ['to' => $recipient, 'amount' => '1.25', 'memo' => 'napay:' . $browserReference, 'from' => '0x' . str_repeat('9', 40)]);
check($prepared['success'] === true && strtolower($prepared['from']) === strtolower($holder) && $prepared['to'] === strtolower($tts['address'])
    && $prepared['chainId'] === (string) $tts['chainId'] && $prepared['value'] === '0', 'send/prepare: sender is the registered wallet, never the posted one');
check($prepared['data'] === app\components\Erc20::transferData($recipient, '125', $browserReference)
    && (int) $prepared['nonce'] === hexdec(rpc('eth_getTransactionCount', [$holder, 'pending'])), 'send/prepare: transfer data with reference, pending nonce');
$signature = $signPrepared($prepared, $holderKey);
$submitted = $api('submit', $signature);
check($submitted['success'] === true && $submitted['status'] === 'new' && str_contains($submitted['row'], 'wallet-tx'), 'send/submit: signed transfer accepted');
$browserTx = app\models\Transactions::findOne(app\components\WebApp::decrypt($submitted['id']));
check(waitReceipt($browserTx->txhash, $erc20)->status === '0x1'
    && gmp_strval(gmp_sub(tokenBalanceRpc($tts['address'], $recipient), $beforeBrowser)) === '125', 'send/submit: mined, recipient received 1.25 TTS');
$onChain = rpc('eth_getTransactionByHash', [$browserTx->txhash]);
check(strtolower($onChain['from']) === strtolower($holder) && $onChain['input'] === $prepared['data'] && hexdec($onChain['gasPrice']) === 1000,
    'send/submit: on chain exactly the prepared transfer, signed by the wallet');
check($browserTx->from_address === strtolower($holder) && $browserTx->to_address === $recipient && (float) $browserTx->token_price === 1.25
    && $browserTx->message === 'napay:' . $browserReference && $sentNotes() === 0, 'send/submit: recorded as sent, no notification before completion');
check($httpCode(fn() => $api('submit', $signature)) === 400, 'send/submit: same prepared id cannot be sent twice');
// firma di un'altra chiave: rifiutata e id consumato
$prepared = $api('prepare', ['to' => $recipient, 'amount' => '0.01', 'memo' => '']);
check($httpCode(fn() => $api('submit', $signPrepared($prepared, bin2hex(random_bytes(32))))) === 403, 'send/submit: signature of another key rejected (403)');
check($httpCode(fn() => $api('submit', $signPrepared($prepared, $holderKey))) === 400, 'send/submit: rejected attempt consumes the prepared id');
// firma alterata: r cambiato (altro firmatario) o s alto (EIP-2)
$prepared = $api('prepare', ['to' => $recipient, 'amount' => '0.01', 'memo' => '']);
$good = $signPrepared($prepared, $holderKey);
$bumped = $good;
$bumped['r'] = '0x' . str_pad(gmp_strval(gmp_add(gmp_init(substr($good['r'], 2), 16), 1), 16), 64, '0', STR_PAD_LEFT);
check($httpCode(fn() => $api('submit', $bumped)) === 403, 'send/submit: altered r rejected');
$prepared = $api('prepare', ['to' => $recipient, 'amount' => '0.01', 'memo' => '']);
$good = $signPrepared($prepared, $holderKey);
$highS = ['s' => '0x' . gmp_strval(gmp_sub(gmp_init('fffffffffffffffffffffffffffffffebaaedce6af48a03bbfd25e8cd0364141', 16), gmp_init(substr($good['s'], 2), 16)), 16),
    'v' => $good['v'] === 27 ? 28 : 27] + $good;
check($httpCode(fn() => $api('submit', $highS)) === 400, 'send/submit: high-s twin of a valid signature rejected');
// id di un altro utente, utente senza wallet, verbi, CSRF, importi
$prepared = $api('prepare', ['to' => $recipient, 'amount' => '0.01', 'memo' => '']);
$app->user->setIdentity(app\models\Users::findOne($otherUserId));
check($httpCode(fn() => $api('submit', $signPrepared($prepared, $holderKey))) === 400, "send/submit: another user's prepared id rejected");
check($httpCode(fn() => $api('prepare', ['to' => $recipient, 'amount' => '0.01'])) === 409, 'send/prepare: user without wallet (409)');
$app->user->setIdentity(app\models\Users::findOne($userId));
$ownerSubmit = $api('submit', $signPrepared($prepared, $holderKey));
check($ownerSubmit['success'] === true && waitReceipt(app\models\Transactions::findOne(app\components\WebApp::decrypt($ownerSubmit['id']))->txhash, $erc20)->status === '0x1',
    'send/submit: owner can still use it after the foreign attempt');
check($httpCode(fn() => $api('prepare', [], true, 'GET')) === 405 && $httpCode(fn() => $api('submit', [], true, 'GET')) === 405, 'send/prepare and send/submit: POST only');
check($httpCode(fn() => $api('prepare', ['to' => $recipient, 'amount' => '0.01'], false)) === 400
    && $httpCode(fn() => $api('submit', ['id' => str_repeat('a', 32)], false)) === 400, 'send/prepare and send/submit: CSRF token required');
foreach ([['to' => '0x1234', 'amount' => '1'], ['to' => $recipient, 'amount' => '0'], ['to' => $recipient, 'amount' => '1.001'],
    ['to' => $recipient, 'amount' => '-1'], ['to' => $recipient, 'amount' => '1', 'memo' => str_repeat('m', 501)]] as $bad) {
    check($httpCode(fn() => $api('prepare', $bad)) === 400, 'send/prepare rejects ' . json_encode(array_map(fn($v) => strlen($v) > 50 ? 'long' : $v, $bad)));
}
check($api('prepare', ['to' => $recipient, 'amount' => '999999999'])['success'] === false, 'send/prepare: amount above balance not prepared');
check($api('prepare', ['to' => '0x' . strtoupper(substr($holder, 2)), 'amount' => '0.01']) === ['success' => false, 'error' => 'You cannot send tokens to your own wallet.']
    && $api('prepare', ['to' => strtolower($holder), 'amount' => '0.01'])['success'] === false, 'send/prepare: own wallet as recipient refused (any letter case)');
$db->createCommand()->delete('transactions', ['id_user' => $userId])->execute();
$db->createCommand()->delete('mp_users', ['id' => $otherUserId])->execute();

// --- SIP-047 passo W2: certificazione, BlockCert finto (MockTransport), chain vera ---
// registro = un indirizzo qualsiasi: qui conta il percorso del wallet (preparazione, firma, verifica, invio, mining);
// il contratto BlockCertRegistry si prova nel suo repository.
class ChainCertifyController extends app\controllers\CertifyController
{
    public static ?yii\httpclient\MockTransport $transport = null;
    protected function client(object $config): app\components\BlockCertClient
    {
        return new app\components\BlockCertClient($config, self::$transport);
    }
}
$bcToken = sys_get_temp_dir() . '/chain-blockcert-' . bin2hex(random_bytes(4));
file_put_contents($bcToken, bin2hex(random_bytes(24)));
$registry = '0x' . bin2hex(random_bytes(20));
putenv('BLOCKCERT_URL=https://blockcert.example');
putenv("BLOCKCERT_REGISTRY_ADDRESS=$registry");
putenv("BLOCKCERT_SERVICE_TOKEN_FILE=$bcToken");
$bcReply = function (int $status, array $json) {
    $response = new yii\httpclient\Response(['format' => yii\httpclient\Client::FORMAT_JSON]);
    $response->setHeaders(['http-code' => (string) $status, 'content-type' => 'application/json']);
    $response->setContent(json_encode($json));
    return $response;
};
$certApi = function (string $action, array $post) use ($app) {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = $post;
    $app->request->setBodyParams($post);
    $app->request->enableCsrfValidation = false;
    $app->response->clear();
    $controller = new ChainCertifyController('certify', $app);
    $app->controller = $controller;
    try { return $controller->runAction($action); }
    finally { $_SERVER['REQUEST_METHOD'] = 'GET'; $app->request->enableCsrfValidation = true; }
};
ChainCertifyController::$transport = $bcTransport = new yii\httpclient\MockTransport();
app\components\BlockCertSession::store($userId, $holder, str_repeat('s', 64));
$docHash = hash('sha256', 'chain-it ' . bin2hex(random_bytes(8)));
$bcTx = ['chainId' => '0x' . dechex((int) $tts['chainId']), 'from' => strtolower($holder), 'to' => $registry, 'value' => '0x0', 'data' => '0x24c74c78' . $docHash];
$bcPrepare = function () use ($bcTransport, $bcReply, $bcTx) {
    $bcTransport->appendResponse($bcReply(200, ['ok' => true, 'requestId' => 77, 'deduplicated' => false]));
    $bcTransport->appendResponse($bcReply(200, ['ok' => true, 'chain' => [], 'tx' => $bcTx]));
};
$bcPrepare();
$certPrepared = $certApi('request', ['title' => 'Verbale chain-it', 'hash' => $docHash]);
check($certPrepared['success'] === true && $certPrepared['to'] === $registry && $certPrepared['data'] === '0x24c74c78' . $docHash
    && (int) $certPrepared['nonce'] === hexdec(rpc('eth_getTransactionCount', [$holder, 'pending'])) && (int) $certPrepared['gasLimit'] >= 21000
    && (int) $certPrepared['gasLimit'] <= 500000, 'certify/request: certify prepared with pending nonce and gas estimated by the node');
// una sola operazione alla volta: l'invio preparato prima della certificazione non si può più inviare
$bcTransport->flushRequests();
$staleSend = $api('prepare', ['to' => $recipient, 'amount' => '0.01', 'memo' => '']);
$bcPrepare();
$certPrepared = $certApi('request', ['title' => 'Verbale chain-it', 'hash' => $docHash]);
check($httpCode(fn() => $api('submit', $signPrepared($staleSend, $holderKey))) === 400, 'one signed operation at a time: a send prepared before the certification is gone');
$bcTransport->flushRequests();
$bcTransport->appendResponse($bcReply(200, ['ok' => true]));
$certDone = $certApi('submit', $signPrepared($certPrepared, $holderKey));
check($certDone['success'] === true && $certDone['registered'] === true, 'certify/submit: signed certify sent and registered in BlockCert');
$certReceipt = waitReceipt($certDone['txHash'], $erc20);
$certOnChain = rpc('eth_getTransactionByHash', [$certDone['txHash']]);
check($certReceipt->status === '0x1' && strtolower($certOnChain['from']) === strtolower($holder) && strtolower($certOnChain['to']) === $registry
    && $certOnChain['input'] === '0x24c74c78' . $docHash && hexdec($certOnChain['value']) === 0, 'certify/submit: mined, exactly certify(hash) from the wallet to the registry');
check($bcTransport->flushRequests()[0]->getData() === ['txHash' => $certDone['txHash']], 'certify/submit: BlockCert received the hash of the mined transaction');
$certRow = app\models\Certification::findOne(['tx_hash' => $certDone['txHash']]);
check($certRow !== null && (int) $certRow->id_user === $userId && (int) $certRow->request_id === 77 && $certRow->status === 'registered',
    'certify/submit: working row saved in MySQL (status registered)');
$bcPrepare();
$certPrepared = $certApi('request', ['title' => 'Verbale chain-it', 'hash' => $docHash]);
check($httpCode(fn() => $certApi('submit', $signPrepared($certPrepared, bin2hex(random_bytes(32))))) === 403, 'certify/submit: signature of another key refused by ecrecover');
$db->createCommand()->delete('certification', ['id_user' => $userId])->execute();
unlink($bcToken);
putenv('BLOCKCERT_URL');
putenv('BLOCKCERT_REGISTRY_ADDRESS');
putenv('BLOCKCERT_SERVICE_TOKEN_FILE');

// --- faucet gas (rete zerogas) ---
Yii::$app->params['sealer_account_3'] = $holder;
Yii::$app->params['sealer_prvkey_3'] = $holderKey;
check($erc20->gasBalance($recipient) == 0, 'recipient starts without gas');
$erc20->loadGas($recipient);
for ($i = 0; $i < 30 && $erc20->gasBalance($recipient) < 1; $i++) sleep(1);
check($erc20->gasBalance($recipient) >= 1, 'loadGas: faucet sent 1 ETH to recipient');

// --- cleanup fixture ---
$db->createCommand()->delete('mp_wallets', ['id_user' => $userId])->execute();
$db->createCommand()->delete('mp_users', ['id' => $userId])->execute();

echo 'PASS ' . $checks . " erc20 chain integration checks\n";
