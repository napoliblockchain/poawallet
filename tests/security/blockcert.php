<?php
// SIP-047 passi W1-W4: accesso a BlockCert, certificazione, stato e nuovi tentativi, attestato dal server del wallet. Configurazione, client (credenziale, errori, sessione)
// e azioni reali di CertifyController con un BlockCert finto (MockTransport). SQLite in memoria, cache array.
define('YII_DEBUG', false);
define('YII_ENABLE_ERROR_HANDLER', false);
error_reporting(E_ALL & ~E_DEPRECATED);
$root = getenv('NAPAY_TEST_APP_ROOT') ?: dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require $root . '/vendor/yiisoft/yii2/Yii.php';

use app\components\BlockCertClient;
use app\components\BlockCertConfig;
use app\components\BlockCertException;
use app\components\BlockCertSession;
use app\components\Erc20;
use app\components\SigningSlot;
use app\models\Certification;
use yii\httpclient\MockTransport;
use yii\httpclient\Response;

class CertTestIdentity implements yii\web\IdentityInterface
{
    public $username;
    public function __construct(private int $id) { $this->username = "user$id"; }
    public function getId() { return $this->id; }
    public function getAuthKey() { return 'fixture'; }
    public function validateAuthKey($key) { return $key === 'fixture'; }
    public static function findIdentity($id) { return null; }
    public static function findIdentityByAccessToken($token, $type = null) { return null; }
}
class CertTestRequest extends yii\web\Request
{
    public $verb = 'POST';
    public function getMethod() { return $this->verb; }
}
/** registro degli avvisi: credenziale e sessione non devono mai comparire */
class CertTestLog extends yii\log\Target
{
    public static array $text = [];
    public function export() { foreach ($this->messages as $m) self::$text[] = is_string($m[0]) ? $m[0] : json_encode($m[0]); }
}

$runtime = sys_get_temp_dir() . '/napay-blockcert-' . bin2hex(random_bytes(4));
mkdir($runtime, 0700, true);
register_shutdown_function(static fn() => yii\helpers\FileHelper::removeDirectory($runtime));
$TOKEN = str_repeat('t', 48);
file_put_contents("$runtime/token", $TOKEN . "\n");
$REGISTRY = '0x' . str_repeat('Ab', 20);
function setEnv(array $values): void {
    foreach (['BLOCKCERT_URL', 'BLOCKCERT_REGISTRY_ADDRESS', 'BLOCKCERT_SERVICE_TOKEN_FILE'] as $name) {
        putenv(array_key_exists($name, $values) ? "$name={$values[$name]}" : $name);
    }
}
$validEnv = ['BLOCKCERT_URL' => 'https://blockcert.example', 'BLOCKCERT_REGISTRY_ADDRESS' => $REGISTRY, 'BLOCKCERT_SERVICE_TOKEN_FILE' => "$runtime/token"];
putenv('CHAIN_RPC_URL=http://chain.invalid:8545');
putenv('CHAIN_ID=2118');
putenv('TTS_TOKEN_ADDRESS=0x' . str_repeat('cd', 20));
putenv('CHAIN_EXPLORER_URL');

new yii\web\Application([
    'id' => 'wallet-blockcert-test', 'basePath' => $root, 'runtimePath' => $runtime, 'language' => 'it-IT',
    'components' => [
        'request' => ['class' => CertTestRequest::class, 'cookieValidationKey' => 'fixture-only', 'enableCsrfCookie' => false,
            'scriptFile' => $root . '/web/index.php', 'scriptUrl' => '/index.php'],
        'user' => ['identityClass' => CertTestIdentity::class, 'enableSession' => false],
        'session' => ['class' => yii\web\Session::class, 'savePath' => $runtime],
        'db' => ['class' => yii\db\Connection::class, 'dsn' => 'sqlite::memory:'],
        'cache' => ['class' => yii\caching\ArrayCache::class],
        'log' => ['flushInterval' => 1, 'targets' => [['class' => CertTestLog::class, 'levels' => ['error', 'warning', 'info'], 'exportInterval' => 1, 'logVars' => []]]],
    ],
    'params' => ['encryption' => ['secret_key' => 'test-key-only', 'secret_iv' => 'test-iv-only', 'encrypt_method' => 'AES-256-CBC']],
]);
// dopo l'applicazione: l'alias @app serve a caricare la classe padre
/** controller reale con il client su trasporto finto */
/** chain finta (passo W2): stima, nonce, firmatario e invio decisi dal test, chiamate registrate */
class CertTestErc20 extends app\components\Erc20
{
    public static array $calls = [];
    public static ?string $estimate = '80000';
    public static ?string $signer = null;
    public static array $sent = ['success' => 1, 'message' => '', 'tx' => null];
    public function loadGas($address) { self::$calls[] = ['loadGas', $address]; }
    public function estimateGas(string $from, string $to, string $data): ?string { self::$calls[] = ['estimateGas', $from, $to, $data]; return self::$estimate; }
    public function getNonce($address, string $block = 'latest') { self::$calls[] = ['getNonce', $address, $block]; return 5; }
    public function recoverSigner(string $hash, int $v, string $r, string $s): ?string { self::$calls[] = ['recoverSigner', $hash]; return self::$signer; }
    public function sendRaw(string $signed): array { self::$calls[] = ['sendRaw', $signed]; return self::$sent; }
}
class CertTestController extends app\controllers\CertifyController
{
    public static ?MockTransport $transport = null;
    protected function client(object $config): BlockCertClient
    {
        return new BlockCertClient($config, self::$transport);
    }
    protected function erc20(int $userId): app\components\Erc20
    {
        return new CertTestErc20($userId);
    }
}
$db = Yii::$app->db;
$db->createCommand('CREATE TABLE logs (id INTEGER PRIMARY KEY, timestamp INTEGER, remote_address TEXT, browser TEXT, description TEXT)')->execute();
$db->createCommand('CREATE TABLE mp_wallets (id INTEGER PRIMARY KEY, id_user INTEGER, wallet_address TEXT, blocknumber TEXT)')->execute();
$db->createCommand('CREATE TABLE certification (id INTEGER PRIMARY KEY, id_user INTEGER NOT NULL, request_id INTEGER NOT NULL, title TEXT NOT NULL,
    document_hash TEXT NOT NULL, tx_hash TEXT NOT NULL UNIQUE, status TEXT NOT NULL, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL)')->execute();
$ADDRESS = '0xdB00079cad3e665853Bf766eFe26F4C38cdbdCDA';
$db->createCommand()->insert('mp_wallets', ['id_user' => 7, 'wallet_address' => $ADDRESS, 'blocknumber' => '0x1'])->execute();

$checks = 0;
function check($condition, $label) {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    $checks++;
}
function configError(): ?string {
    try { BlockCertConfig::get(); return null; } catch (yii\base\InvalidConfigException $e) { return $e->getMessage(); }
}
function fake(int $status, ?array $json, array $cookies = []): Response {
    $headers = ['http-code' => (string) $status, 'content-type' => 'application/json'];
    $response = new Response(['format' => yii\httpclient\Client::FORMAT_JSON]);
    $response->setHeaders($headers);
    foreach ($cookies as $cookie) $response->getHeaders()->add('set-cookie', $cookie);
    $response->setContent($json === null ? 'not json' : json_encode($json));
    return $response;
}
function call(string $action, array $post = [], string $verb = 'POST', bool $csrf = true) {
    $request = Yii::$app->request;
    $request->verb = $verb;
    $request->setBodyParams($post);
    $_POST = $post;
    $request->headers->remove('X-CSRF-Token');
    if ($csrf) $request->headers->set('X-CSRF-Token', $request->getCsrfToken());
    Yii::$app->response->statusCode = 200;
    $controller = new CertTestController('certify', Yii::$app);
    Yii::$app->controller = $controller;
    return $controller->runAction($action);
}
function expectHttp(int $code, callable $fn, string $label) {
    try { $fn(); } catch (yii\web\HttpException $e) { check($e->statusCode === $code, "$label (HTTP $code, got {$e->statusCode})"); return; }
    check(false, "$label (expected HTTP $code)");
}
function asUser(int $id) { Yii::$app->user->setIdentity(new CertTestIdentity($id)); }

// --- configurazione: spenta, completa, incompleta o non valida (mai a metà) ---
setEnv([]);
check(BlockCertConfig::get() === null, 'Config: no BLOCKCERT_URL, certification off');
setEnv($validEnv);
$config = BlockCertConfig::get();
check($config->origin === 'https://blockcert.example' && $config->domain === 'blockcert.example' && $config->registry === strtolower($REGISTRY)
    && $config->token === $TOKEN, 'Config: origin, domain, registry (lower case) and token from the private file');
setEnv(['BLOCKCERT_URL' => 'https://blockcert.local:8443/'] + $validEnv);
check(BlockCertConfig::get()->domain === 'blockcert.local:8443', 'Config: port kept in the sign-in domain');
foreach (['http://blockcert.example', 'https://blockcert.example/app', 'https://u:p@blockcert.example', 'https://blockcert.example?x=1', 'blockcert.example'] as $bad) {
    setEnv(['BLOCKCERT_URL' => $bad] + $validEnv);
    check(configError() !== null, 'Config: invalid URL rejected ' . $bad);
}
setEnv(['BLOCKCERT_REGISTRY_ADDRESS' => '0x1234'] + $validEnv);
check(str_contains((string) configError(), 'REGISTRY'), 'Config: invalid registry address rejected');
file_put_contents("$runtime/short", 'short');
foreach (["$runtime/missing", "$runtime/short", ''] as $file) {
    setEnv(['BLOCKCERT_SERVICE_TOKEN_FILE' => $file] + $validEnv);
    check(str_contains((string) configError(), 'TOKEN_FILE') && !str_contains((string) configError(), $TOKEN), 'Config: missing or short credential rejected, value never in the error');
}
setEnv($validEnv);

// --- client: credenziale Bearer, JSON, lingua, sessione dal cookie, errori senza dettagli ---
$transport = new MockTransport();
$client = new BlockCertClient(BlockCertConfig::get(), $transport);
$MESSAGE = "blockcert.example wants you to sign in with your Ethereum account:\n$ADDRESS\n\nAccedi.\n\nURI: https://blockcert.example\nVersion: 1\nChain ID: 2118\nNonce: " . str_repeat('ab', 52) . "\nIssued At: 2026-12-10T10:00:00.000Z\nExpiration Time: 2026-12-10T10:05:00.000Z";
$transport->appendResponse(fake(200, ['ok' => true, 'message' => $MESSAGE]));
check($client->signInMessage(strtolower($ADDRESS), 2118, 'it-IT') === $MESSAGE, 'Client: sign-in message returned');
$sent = $transport->flushRequests()[0];
check($sent->getMethod() === 'POST' && str_ends_with($sent->getFullUrl(), 'https://blockcert.example/auth/nonce')
    && $sent->getHeaders()->get('authorization') === 'Bearer ' . $TOKEN && $sent->getHeaders()->get('accept-language') === 'it'
    && $sent->getData() === ['address' => strtolower($ADDRESS), 'chainId' => 2118] && !$sent->getHeaders()->has('origin'),
    'Client: POST /auth/nonce with the wallet credential, user language, no Origin');
$SESSION = str_repeat('s', 64);
$transport->appendResponse(fake(200, ['ok' => true, 'redirect' => '/certifications'], ["__Host-bc_session=$SESSION; Path=/; Secure; HttpOnly; SameSite=Lax"]));
check($client->signIn($MESSAGE, '0x' . str_repeat('1', 130)) === $SESSION, 'Client: session token read from the BlockCert cookie');
check($transport->flushRequests()[0]->getData() === ['message' => $MESSAGE, 'signature' => '0x' . str_repeat('1', 130)], 'Client: verify posts message and signature');
$reason = static function (callable $fn): ?string {
    try { $fn(); return null; } catch (BlockCertException $e) { return $e->reason; }
};
foreach ([[429, BlockCertException::RATE_LIMITED], [401, BlockCertException::REJECTED], [409, BlockCertException::REJECTED], [500, BlockCertException::UNAVAILABLE],
    [302, BlockCertException::UNAVAILABLE]] as [$status, $expected]) {
    $transport->appendResponse(fake($status, ['ok' => false, 'error' => 'x']));
    check($reason(fn() => $client->signInMessage($ADDRESS, 2118, 'en-US')) === $expected, "Client: HTTP $status -> $expected");
}
$transport->appendResponse(fake(200, null));
check($reason(fn() => $client->signInMessage($ADDRESS, 2118, 'en-US')) === BlockCertException::UNAVAILABLE, 'Client: non-JSON answer -> unavailable');
$transport->appendResponse(fake(200, ['ok' => true]));
check($reason(fn() => $client->signInMessage($ADDRESS, 2118, 'en-US')) === BlockCertException::UNAVAILABLE, 'Client: answer without message -> unavailable');
$transport->appendResponse(fake(200, ['ok' => true, 'redirect' => '/x']));
check($reason(fn() => $client->signIn($MESSAGE, '0x' . str_repeat('1', 130))) === BlockCertException::UNAVAILABLE, 'Client: sign-in without session cookie -> unavailable');
check($reason(fn() => $client->signInMessage($ADDRESS, 2118, 'en-US')) === BlockCertException::UNAVAILABLE, 'Client: network failure (no answer) -> unavailable');

// --- sessione lato server: cifrata, legata a utente e indirizzo ---
BlockCertSession::store(7, $ADDRESS, $SESSION);
check(BlockCertSession::get(7, strtolower($ADDRESS)) === $SESSION, 'Session: stored for the user and address');
$raw = Yii::$app->cache->get('blockcert-session:7');
check(is_string($raw) && !str_contains($raw, $SESSION), 'Session: encrypted in the cache');
check(BlockCertSession::get(7, '0x' . str_repeat('11', 20)) === null, 'Session: another address of the same user gets nothing');
Yii::$app->cache->set('blockcert-session:8', $raw);
check(BlockCertSession::get(8, $ADDRESS) === null, "Session: another user's copy cannot be decrypted");
BlockCertSession::clear(7);
check(BlockCertSession::get(7, $ADDRESS) === null, 'Session: cleared');

// --- azioni del controller ---
CertTestController::$transport = $transport = new MockTransport();
asUser(7);
$transport->appendResponse(fake(200, ['ok' => true, 'message' => $MESSAGE]));
$issued = call('login-message', ['address' => '0x' . str_repeat('9', 40)]);
check($issued === ['success' => true, 'message' => $MESSAGE], 'login-message: message from BlockCert returned to the browser');
check($transport->flushRequests()[0]->getData()['address'] === strtolower($ADDRESS), 'login-message: always the registered address, never a posted one');
$signature = '0x' . str_repeat('ab', 65);
$transport->appendResponse(fake(200, ['ok' => true], ["__Host-bc_session=$SESSION; Path=/; Secure; HttpOnly"]));
$login = call('login', ['message' => $MESSAGE, 'signature' => $signature]);
check($login === ['success' => true] && BlockCertSession::get(7, $ADDRESS) === $SESSION, 'login: session opened and kept on the server, nothing returned');
check((int) $db->createCommand("SELECT COUNT(*) FROM logs WHERE description = 'BlockCert sign-in: user7'")->queryScalar() === 1, 'login: written to the activity log');
expectHttp(400, fn() => call('login', ['message' => $MESSAGE, 'signature' => $signature]), 'login: the same message cannot be used twice');
$transport->appendResponse(fake(200, ['ok' => true, 'message' => $MESSAGE]));
call('login-message');
expectHttp(400, fn() => call('login', ['message' => str_replace('Accedi.', 'Altro.', $MESSAGE), 'signature' => $signature]), 'login: a message other than the issued one is refused');
expectHttp(400, fn() => call('login', ['message' => $MESSAGE, 'signature' => $signature]), 'login: refused attempt consumes the issued message');
$transport->appendResponse(fake(200, ['ok' => true, 'message' => $MESSAGE]));
call('login-message');
expectHttp(400, fn() => call('login', ['message' => $MESSAGE, 'signature' => '0x1234']), 'login: malformed signature refused');
$transport->appendResponse(fake(200, ['ok' => true, 'message' => $MESSAGE]));
call('login-message');
asUser(8);
expectHttp(409, fn() => call('login', ['message' => $MESSAGE, 'signature' => $signature]), 'login: user without wallet (409)');
$db->createCommand()->insert('mp_wallets', ['id_user' => 8, 'wallet_address' => '0x' . str_repeat('22', 20), 'blocknumber' => '0x1'])->execute();
expectHttp(400, fn() => call('login', ['message' => $MESSAGE, 'signature' => $signature]), "login: another user's issued message refused");
asUser(7);
$transport->appendResponse(fake(401, ['ok' => false, 'error' => 'Signature verification failed.']));
$rejected = call('login', ['message' => $MESSAGE, 'signature' => $signature]);
check($rejected['success'] === false && Yii::$app->response->statusCode === 422 && $rejected['error'] === 'BlockCert non ha accettato la richiesta. Riprova.',
    'login: rejected by BlockCert, translated message, no session');
$transport->appendResponse(fake(429, ['ok' => false]));
$limited = call('login-message');
check($limited['success'] === false && Yii::$app->response->statusCode === 429, 'login-message: BlockCert limit reported as 429');
$transport->appendResponse(fake(503, null));
check(call('login-message')['success'] === false && Yii::$app->response->statusCode === 502, 'login-message: BlockCert down reported as 502');
expectHttp(405, fn() => call('login-message', [], 'GET'), 'login-message: POST only');
expectHttp(405, fn() => call('login', [], 'GET'), 'login: POST only');
expectHttp(400, fn() => call('login-message', [], 'POST', false), 'login-message: CSRF token required');
expectHttp(400, fn() => call('login', ['message' => $MESSAGE, 'signature' => $signature], 'POST', false), 'login: CSRF token required');
setEnv([]);
expectHttp(404, fn() => call('login-message'), 'Certification not configured: 404');
setEnv($validEnv);
Yii::$app->user->setIdentity(null);
Yii::$app->user->loginUrl = null;
expectHttp(403, fn() => call('login-message'), 'Guest: refused');

// === passo W2: certificazione ===
// --- operazione firmata unica per utente (decisione 4) ---
$first = SigningSlot::open(7, 'send', ['n' => 1]);
$second = SigningSlot::open(7, 'certify', ['n' => 2]);
check(SigningSlot::take(7, $first, 'send') === null, 'SigningSlot: a new operation replaces the previous one (send prepared before is gone)');
check(SigningSlot::take(7, $second, 'send') === null, 'SigningSlot: id of another kind refused');
check(SigningSlot::take(8, $second, 'certify') === null, "SigningSlot: another user's id refused");
check(SigningSlot::take(7, $second, 'certify') === ['n' => 2] && SigningSlot::take(7, $second, 'certify') === null, 'SigningSlot: taken once, then closed');
check(SigningSlot::take(7, strtoupper($second), 'certify') === null && SigningSlot::take(7, ['x'], 'certify') === null, 'SigningSlot: malformed id refused');

// --- dati della certify ---
$HASH = hash('sha256', 'documento di prova');
check(Erc20::certifyData(strtoupper($HASH)) === '0x24c74c78' . $HASH, 'certifyData: selector of certify(bytes32) + hash in lower case');
check((function () { try { Erc20::certifyData('00'); return false; } catch (InvalidArgumentException $e) { return true; } })(), 'certifyData: invalid hash refused');

// --- client: richiesta, transazione, registrazione ---
$session = str_repeat('s', 64);
$transport = new MockTransport();
$client = new BlockCertClient(BlockCertConfig::get(), $transport);
$transport->appendResponse(fake(200, ['ok' => true, 'requestId' => 41, 'deduplicated' => false]));
check($client->createRequest($session, 'Verbale', $HASH, 'eip155:2118', 'it-IT') === 41, 'Client: certification request id');
$sent = $transport->flushRequests()[0];
check(str_ends_with($sent->getFullUrl(), '/certifications') && $sent->getData() === ['title' => 'Verbale', 'documentTypeId' => 1, 'documentHash' => $HASH, 'chainId' => 'eip155:2118']
    && $sent->getCookies()->get('__Host-bc_session')->value === $session && $sent->getHeaders()->get('authorization') === 'Bearer ' . $TOKEN,
    'Client: POST /certifications with type Generic, CAIP-2 chain, user session and wallet credential');
$transport->appendResponse(fake(401, ['ok' => false, 'error' => 'Authentication required.']));
check($reason(fn() => $client->createRequest($session, 'Verbale', $HASH, 'eip155:2118', 'it-IT')) === BlockCertException::SESSION_EXPIRED, 'Client: 401 with a session -> session expired');
$transport->appendResponse(fake(409, ['ok' => false, 'existingRequestId' => 3]));
check((function () use ($client, $session, $HASH) { try { $client->createRequest($session, 'V', $HASH, 'eip155:2118', 'it'); } catch (BlockCertException $e) { return $e->reason === BlockCertException::REJECTED && $e->status === 409; } })(),
    'Client: already certified or pending -> rejected 409');
$transport->appendResponse(fake(200, ['ok' => true, 'requestId' => '41']));
check($reason(fn() => $client->createRequest($session, 'V', $HASH, 'eip155:2118', 'it')) === BlockCertException::UNAVAILABLE, 'Client: request id not an integer -> unavailable');
$BCTX = ['chainId' => '0x846', 'from' => strtolower($ADDRESS), 'to' => strtolower($REGISTRY), 'value' => '0x0', 'data' => '0x24c74c78' . $HASH, 'type' => 'legacy'];
$transport->flushRequests();
$transport->appendResponse(fake(200, ['ok' => true, 'chain' => [], 'tx' => $BCTX]));
check($client->prepareTx($session, 41, 'it') === array_diff_key($BCTX, ['type' => 1]) && str_ends_with($transport->flushRequests()[0]->getFullUrl(), '/certifications/41/tx'),
    'Client: POST /certifications/41/tx, only the known fields');
$transport->appendResponse(fake(200, ['ok' => true, 'recovered' => true]));
check($client->prepareTx($session, 41, 'it') === null, 'Client: certification already on chain (recovered) -> nothing to sign');
$transport->appendResponse(fake(200, ['ok' => true, 'tx' => ['to' => 'x']]));
check($reason(fn() => $client->prepareTx($session, 41, 'it')) === BlockCertException::UNAVAILABLE, 'Client: incomplete transaction -> unavailable');
$TXHASH = '0x' . str_repeat('ef', 32);
$transport->flushRequests();
$transport->appendResponse(fake(200, ['ok' => true]));
$client->submitTx($session, 41, $TXHASH);
$sent = $transport->flushRequests()[0];
check(str_ends_with($sent->getFullUrl(), '/certifications/41/submit') && $sent->getData() === ['txHash' => $TXHASH], 'Client: POST /certifications/41/submit with the tx hash');

// --- azioni request e submit ---
CertTestController::$transport = $transport = new MockTransport();
asUser(7);
BlockCertSession::clear(7);
check(call('request', ['title' => 'Verbale', 'hash' => $HASH]) === ['success' => false, 'login' => true] && $transport->flushRequests() === [],
    'request: without a BlockCert session the browser is asked to sign in, BlockCert not called');
BlockCertSession::store(7, $ADDRESS, $session);
foreach ([['title' => '', 'hash' => $HASH], ['title' => str_repeat('a', 256), 'hash' => $HASH], ['title' => "a\u{0007}b", 'hash' => $HASH],
    ['title' => 'V', 'hash' => strtoupper($HASH)], ['title' => 'V', 'hash' => substr($HASH, 1)], ['title' => ['V'], 'hash' => $HASH]] as $bad) {
    expectHttp(400, fn() => call('request', $bad), 'request: refused ' . json_encode(array_map(fn($v) => is_string($v) && strlen($v) > 20 ? 'long' : $v, $bad)));
}
$prepare = function (array $tx) use ($transport) {
    $transport->appendResponse(fake(200, ['ok' => true, 'requestId' => 41, 'deduplicated' => false]));
    $transport->appendResponse(fake(200, ['ok' => true, 'chain' => [], 'tx' => $tx]));
};
CertTestErc20::$calls = [];
$prepare($BCTX);
$prepared = call('request', ['title' => '  Verbale assemblea  ', 'hash' => $HASH, 'from' => '0x' . str_repeat('9', 40)]);
check($prepared['success'] === true && $prepared['from'] === strtolower($ADDRESS) && $prepared['to'] === strtolower($REGISTRY) && $prepared['value'] === '0'
    && $prepared['data'] === '0x24c74c78' . $HASH && $prepared['chainId'] === '2118' && $prepared['nonce'] === '5' && $prepared['gasPrice'] === '1000'
    && $prepared['gasLimit'] === '100000', 'request: certify prepared from the registered wallet to the configured registry, gas = estimate + 25%');
check($transport->flushRequests()[0]->getData()['title'] === 'Verbale assemblea', 'request: title trimmed before BlockCert');
check(array_column(CertTestErc20::$calls, 0) === ['loadGas', 'estimateGas', 'getNonce'] && CertTestErc20::$calls[1] === ['estimateGas', strtolower($ADDRESS), strtolower($REGISTRY), '0x24c74c78' . $HASH]
    && CertTestErc20::$calls[2][2] === 'pending', 'request: gas topped up (zerogas), estimate of the same call, pending nonce');
// transazione di BlockCert diversa da quella attesa: niente da firmare
foreach (['to' => '0x' . str_repeat('66', 20), 'from' => '0x' . str_repeat('22', 20), 'value' => '0x1', 'data' => '0x24c74c78' . hash('sha256', 'altro'),
    'chainId' => '0x1'] as $field => $value) {
    $prepare([$field => $value] + $BCTX);
    $wrong = call('request', ['title' => 'V', 'hash' => $HASH]);
    check($wrong['success'] === false && Yii::$app->response->statusCode === 502 && !isset($wrong['id']), "request: BlockCert transaction with another $field refused");
}
$transport->flushRequests();
$transport->appendResponse(fake(200, ['ok' => true, 'requestId' => 41, 'deduplicated' => true]));
$transport->appendResponse(fake(200, ['ok' => true, 'recovered' => true]));
check(call('request', ['title' => 'V', 'hash' => $HASH]) === ['success' => true, 'certified' => true], 'request: already on chain and linked by BlockCert, nothing to sign');
$transport->appendResponse(fake(409, ['ok' => false, 'existingRequestId' => 3]));
$dup = call('request', ['title' => 'V', 'hash' => $HASH]);
check($dup['success'] === false && Yii::$app->response->statusCode === 409 && str_contains($dup['error'], 'già certificato'), 'request: already certified or pending, translated message');
$transport->appendResponse(fake(401, ['ok' => false]));
check(call('request', ['title' => 'V', 'hash' => $HASH]) === ['success' => false, 'login' => true] && BlockCertSession::get(7, $ADDRESS) === null,
    'request: BlockCert session expired -> cleared, browser asked to sign in again');
BlockCertSession::store(7, $ADDRESS, $session);
CertTestErc20::$estimate = null;
$prepare($BCTX);
check(call('request', ['title' => 'V', 'hash' => $HASH])['success'] === false, 'request: node refuses the estimate (revert), nothing prepared');
CertTestErc20::$estimate = '450000';
$prepare($BCTX);
check(call('request', ['title' => 'V', 'hash' => $HASH])['success'] === false, 'request: gas above the cap, nothing prepared');
CertTestErc20::$estimate = '80000';

// submit: firma del wallet, transazione inviata, hash registrato in BlockCert
$prepare($BCTX);
$prepared = call('request', ['title' => 'Verbale', 'hash' => $HASH]);
$R = '0x' . str_repeat('1a', 32);
$S = '0x' . str_repeat('2b', 32);
CertTestErc20::$signer = strtolower($ADDRESS);
CertTestErc20::$sent = ['success' => 1, 'message' => '', 'tx' => $TXHASH];
CertTestErc20::$calls = [];
$transport->flushRequests();
$transport->appendResponse(fake(200, ['ok' => true]));
$done = call('submit', ['id' => $prepared['id'], 'r' => $R, 's' => $S, 'v' => 27]);
$fields = ['nonce' => '5', 'gasPrice' => '1000', 'gas' => '100000', 'to' => strtolower($REGISTRY), 'value' => '0', 'data' => '0x24c74c78' . $HASH];
check($done === ['success' => true, 'txHash' => $TXHASH, 'registered' => true], 'submit: sent and registered in BlockCert');
check(CertTestErc20::$calls[0] === ['recoverSigner', Erc20::signingHash($fields, 2118)] && CertTestErc20::$calls[1] === ['sendRaw', Erc20::serializeSigned($fields, 2118, 27, $R, $S)],
    'submit: signer recovered from the prepared fields, exactly that transaction sent');
$sent = $transport->flushRequests()[0];
check(str_ends_with($sent->getFullUrl(), '/certifications/41/submit') && $sent->getData() === ['txHash' => $TXHASH], 'submit: tx hash registered in the BlockCert request');
$row = Certification::findOne(['tx_hash' => $TXHASH]);
check($row !== null && (int) $row->id_user === 7 && (int) $row->request_id === 41 && $row->document_hash === $HASH && $row->title === 'Verbale'
    && $row->status === Certification::STATUS_REGISTERED, 'submit: working row saved, status registered');
check((int) $db->createCommand("SELECT COUNT(*) FROM logs WHERE description = 'BlockCert certification sent: user7'")->queryScalar() === 1, 'submit: written to the activity log');
expectHttp(400, fn() => call('submit', ['id' => $prepared['id'], 'r' => $R, 's' => $S, 'v' => 27]), 'submit: the same id cannot be sent twice');
// BlockCert non risponde dopo l'invio: hash tenuto per un nuovo tentativo
$prepare($BCTX);
$prepared = call('request', ['title' => 'Verbale', 'hash' => $HASH]);
$TXHASH2 = '0x' . str_repeat('cd', 32);
CertTestErc20::$sent = ['success' => 1, 'message' => '', 'tx' => $TXHASH2];
$transport->appendResponse(fake(503, null));
check(call('submit', ['id' => $prepared['id'], 'r' => $R, 's' => $S, 'v' => 27]) === ['success' => true, 'txHash' => $TXHASH2, 'registered' => false]
    && Certification::findOne(['tx_hash' => $TXHASH2])->status === Certification::STATUS_SENT, 'submit: BlockCert down after sending, hash kept as sent');
// firma di un'altra chiave, firma malformata, id scaduto o di un altro utente, invio rifiutato dal nodo
$prepare($BCTX);
$prepared = call('request', ['title' => 'V', 'hash' => $HASH]);
CertTestErc20::$signer = '0x' . str_repeat('33', 20);
CertTestErc20::$calls = [];
expectHttp(403, fn() => call('submit', ['id' => $prepared['id'], 'r' => $R, 's' => $S, 'v' => 27]), 'submit: signature of another key refused');
check(!in_array('sendRaw', array_column(CertTestErc20::$calls, 0), true), 'submit: nothing sent with a foreign signature');
expectHttp(400, fn() => call('submit', ['id' => $prepared['id'], 'r' => $R, 's' => $S, 'v' => 27]), 'submit: refused attempt consumes the id');
CertTestErc20::$signer = strtolower($ADDRESS);
$prepare($BCTX);
$prepared = call('request', ['title' => 'V', 'hash' => $HASH]);
$highS = '0x' . str_repeat('f', 64);
expectHttp(400, fn() => call('submit', ['id' => $prepared['id'], 'r' => $R, 's' => $highS, 'v' => 27]), 'submit: high-s signature refused');
$prepare($BCTX);
$prepared = call('request', ['title' => 'V', 'hash' => $HASH]);
asUser(8);
expectHttp(400, fn() => call('submit', ['id' => $prepared['id'], 'r' => $R, 's' => $S, 'v' => 27]), "submit: another user's id refused");
asUser(7);
$sendId = SigningSlot::open(7, 'send', ['x' => 1]);
expectHttp(400, fn() => call('submit', ['id' => $prepared['id'], 'r' => $R, 's' => $S, 'v' => 27]), 'submit: certification replaced by a send prepared later');
expectHttp(400, fn() => call('submit', ['id' => $sendId, 'r' => $R, 's' => $S, 'v' => 27]), 'submit: a send id cannot be used as a certification');
$prepare($BCTX);
$prepared = call('request', ['title' => 'V', 'hash' => $HASH]);
CertTestErc20::$sent = ['success' => 0, 'message' => 'nonce too low', 'tx' => null];
$refused = call('submit', ['id' => $prepared['id'], 'r' => $R, 's' => $S, 'v' => 27]);
check($refused['success'] === false && !str_contains(json_encode($refused), 'nonce'), 'submit: node refusal reported without node details');
expectHttp(405, fn() => call('request', [], 'GET'), 'request: POST only');
expectHttp(405, fn() => call('submit', [], 'GET'), 'submit: POST only');
expectHttp(400, fn() => call('request', ['title' => 'V', 'hash' => $HASH], 'POST', false), 'request: CSRF token required');
expectHttp(400, fn() => call('submit', ['id' => str_repeat('a', 32)], 'POST', false), 'submit: CSRF token required');
// === passo W3: stato e nuovi tentativi sull'ultima certificazione ===
$client = new BlockCertClient(BlockCertConfig::get(), $transport);
$transport->flushRequests();
$transport->appendResponse(fake(200, ['ok' => true, 'status' => 'pending_confirmation']));
check($client->check($session, 41) === 'pending_confirmation', 'Client: request status from BlockCert');
$transport->appendResponse(fake(200, ['ok' => true, 'status' => 'hacked']));
check($reason(fn() => $client->check($session, 41)) === BlockCertException::UNAVAILABLE, 'Client: unknown status -> unavailable');
check(str_ends_with($transport->flushRequests()[0]->getFullUrl(), '/certifications/41/check'), 'Client: POST /certifications/41/check');
$last = Certification::find()->where(['id_user' => 7])->orderBy(['id' => SORT_DESC])->one();
check($last->tx_hash === $TXHASH2 && $last->status === Certification::STATUS_SENT, 'W3 fixture: last certification of the user is the one BlockCert missed');
$older = Certification::findOne(['tx_hash' => $TXHASH]);
expectHttp(400, fn() => call('retry', ['id' => $older->id]), 'retry: only a certification not yet recorded in BlockCert');
expectHttp(400, fn() => call('check', ['id' => $last->id]), 'check: refused while the hash is not recorded in BlockCert');
foreach (['0', '-1', 'x', ''] as $bad) {
    expectHttp(400, fn() => call('retry', ['id' => $bad]), 'retry: refused id ' . json_encode($bad));
}
asUser(8);
expectHttp(400, fn() => call('retry', ['id' => $last->id]), "retry: another user's certification refused");
asUser(7);
BlockCertSession::clear(7);
check(call('retry', ['id' => $last->id]) === ['success' => false, 'login' => true] && $transport->flushRequests() === [], 'retry: without a BlockCert session the browser is asked to sign in');
BlockCertSession::store(7, $ADDRESS, $session);
$transport->appendResponse(fake(409, ['ok' => false, 'error' => 'x']));
$conflict = call('retry', ['id' => $last->id]);
check($conflict['success'] === false && Yii::$app->response->statusCode === 409 && str_contains($conflict['error'], "un'altra transazione")
    && Certification::findOne($last->id)->status === Certification::STATUS_SENT, 'retry: BlockCert holds another transaction, reported, row unchanged');
$transport->flushRequests();
$transport->appendResponse(fake(200, ['ok' => true]));
check(call('retry', ['id' => $last->id]) === ['success' => true] && Certification::findOne($last->id)->status === Certification::STATUS_REGISTERED,
    'retry: same hash recorded again in BlockCert, row registered');
$sent = $transport->flushRequests()[0];
check(str_ends_with($sent->getFullUrl(), '/certifications/41/submit') && $sent->getData() === ['txHash' => $TXHASH2], 'retry: the saved tx hash, for the saved request');
expectHttp(400, fn() => call('retry', ['id' => $last->id]), 'retry: nothing left to record once registered');
$transport->appendResponse(fake(200, ['ok' => true, 'status' => 'pending_confirmation']));
$pending = call('check', ['id' => $last->id]);
check($pending['success'] === true && $pending['final'] === false && Certification::findOne($last->id)->status === Certification::STATUS_REGISTERED,
    'check: still waiting on the blockchain, row unchanged');
$transport->appendResponse(fake(401, ['ok' => false]));
check(call('check', ['id' => $last->id]) === ['success' => false, 'login' => true] && BlockCertSession::get(7, $ADDRESS) === null, 'check: BlockCert session expired, sign in again');
BlockCertSession::store(7, $ADDRESS, $session);
$transport->appendResponse(fake(200, ['ok' => true, 'status' => 'hacked']));
check(call('check', ['id' => $last->id])['success'] === false && Yii::$app->response->statusCode === 502, 'check: unknown status not shown (502)');
// W4: esito definitivo salvato nel wallet (prima si perdeva ricaricando la pagina)
$transport->appendResponse(fake(200, ['ok' => true, 'status' => 'failed']));
check(call('check', ['id' => $last->id]) === ['success' => true, 'status' => 'failed', 'label' => 'Non certificato: la transazione non è riuscita', 'final' => true]
    && Certification::findOne($last->id)->status === Certification::STATUS_FAILED, 'check: failed saved in the wallet, translated label');
expectHttp(400, fn() => call('check', ['id' => $last->id]), 'check: nothing left to check once final');
$transport->appendResponse(fake(200, ['ok' => true, 'status' => 'confirmed']));
check(call('check', ['id' => $older->id]) === ['success' => true, 'status' => 'confirmed', 'label' => 'Certificato', 'final' => true]
    && Certification::findOne($older->id)->status === Certification::STATUS_CONFIRMED, 'check: any own certification, confirmed saved in the wallet');
check(Certification::findOne($older->id)->statusLabel() === 'Certificato' && Certification::findOne($last->id)->statusLabel() === 'Non certificato: la transazione non è riuscita',
    'Model: saved status shown with the same labels');

// === passo W4: attestato PDF (dati e testi da BlockCert, controllati) ===
$older = Certification::findOne($older->id);
$LABELS = array_fill_keys(BlockCertClient::ATTESTATION_LABELS, 'Testo');
$attestation = static fn(array $data = [], array $labels = []) => fake(200, ['ok' => true, 'locale' => 'it', 'labels' => $labels + $LABELS, 'data' => $data + [
    'requestId' => (int) $older->request_id, 'title' => $older->title, 'documentType' => 'Generico', 'documentTypeIsSystem' => true,
    'documentHash' => $older->document_hash, 'walletAddress' => $ADDRESS, 'chainId' => 'eip155:2118', 'chainName' => 'Napoli Blockchain',
    'numericChainId' => 2118, 'contractAddress' => $REGISTRY, 'txHash' => $older->tx_hash, 'blockNumber' => 99, 'certifiedAt' => 1765360000,
    'certificationId' => '5', 'verifyUrl' => 'https://blockcert.example/verify?chain=eip155%3A2118&tx=' . $older->tx_hash, 'explorerUrl' => null,
]]);
$transport->flushRequests();
$transport->appendResponse($attestation());
$got = $client->attestation($session, (int) $older->request_id, 'it-IT');
$sent = $transport->flushRequests()[0];
check($sent->getMethod() === 'GET' && str_ends_with($sent->getFullUrl(), '/certifications/' . $older->request_id . '/attestation')
    && $sent->getHeaders()->get('authorization') === 'Bearer ' . $TOKEN && $sent->getHeaders()->get('accept-language') === 'it'
    && $sent->getCookies()->get(BlockCertClient::SESSION_COOKIE)->value === $session, 'Client: GET attestation with credential, session and language');
check($got['locale'] === 'it' && $got['data']['certificationId'] === '5' && !array_key_exists('documentTypeIsSystem', $got['data'])
    && count($got['labels']) === count(BlockCertClient::ATTESTATION_LABELS), 'Client: only the expected fields and labels');
foreach ([
    'transaction hash' => [['txHash' => '0x12'], []], 'verify link not https' => [['verifyUrl' => 'javascript:alert(1)'], []],
    'request id' => [['requestId' => 999], []], 'control character' => [['title' => "a\x07b"], []], 'missing label' => [[], ['noteText' => null]],
] as $what => [$data, $labels]) {
    $transport->appendResponse($attestation($data, $labels));
    check($reason(fn() => $client->attestation($session, (int) $older->request_id, 'it-IT')) === BlockCertException::UNAVAILABLE, 'Client: attestation refused, ' . $what);
}
$transport->flushRequests();
expectHttp(400, fn() => call('attestation', ['id' => $last->id]), 'attestation: only for a confirmed certification');
asUser(8);
expectHttp(400, fn() => call('attestation', ['id' => $older->id]), "attestation: another user's certification refused");
asUser(7);
BlockCertSession::clear(7);
check(call('attestation', ['id' => $older->id]) === ['success' => false, 'login' => true] && $transport->flushRequests() === [], 'attestation: without a BlockCert session the browser is asked to sign in');
BlockCertSession::store(7, $ADDRESS, $session);
$transport->appendResponse($attestation());
$answer = call('attestation', ['id' => $older->id]);
check($answer['success'] === true && $answer['data']['txHash'] === $older->tx_hash && $answer['data']['verifyUrl'] === 'https://blockcert.example/verify?chain=eip155%3A2118&tx=' . $older->tx_hash
    && $answer['labels']['title'] === 'Testo' && $answer['locale'] === 'it', 'attestation: data and labels for the browser');
foreach ([
    'another transaction' => ['txHash' => '0x' . str_repeat('77', 32)], 'another document' => ['documentHash' => str_repeat('77', 32)],
    'another wallet' => ['walletAddress' => '0x' . str_repeat('77', 20)], 'another registry' => ['contractAddress' => '0x' . str_repeat('77', 20)],
    'verification elsewhere' => ['verifyUrl' => 'https://evil.example/verify?tx=1'],
] as $what => $data) {
    $transport->appendResponse($attestation($data));
    $bad = call('attestation', ['id' => $older->id]);
    check($bad['success'] === false && Yii::$app->response->statusCode === 502 && !isset($bad['data']), 'attestation: refused, ' . $what);
}
$transport->appendResponse(fake(409, ['ok' => false, 'error' => 'x']));
check(call('attestation', ['id' => $older->id])['success'] === false && Yii::$app->response->statusCode === 409, 'attestation: BlockCert cannot confirm it on the chain now (409)');
$transport->appendResponse(fake(401, ['ok' => false]));
check(call('attestation', ['id' => $older->id]) === ['success' => false, 'login' => true] && BlockCertSession::get(7, $ADDRESS) === null, 'attestation: BlockCert session expired, sign in again');
BlockCertSession::store(7, $ADDRESS, $session);
expectHttp(405, fn() => call('attestation', [], 'GET'), 'attestation: POST only');
expectHttp(400, fn() => call('attestation', ['id' => $older->id], 'POST', false), 'attestation: CSRF token required');
expectHttp(405, fn() => call('retry', [], 'GET'), 'retry: POST only');
expectHttp(405, fn() => call('check', [], 'GET'), 'check: POST only');
expectHttp(400, fn() => call('retry', ['id' => $last->id], 'POST', false), 'retry: CSRF token required');
expectHttp(400, fn() => call('check', ['id' => $last->id], 'POST', false), 'check: CSRF token required');

setEnv([]);
expectHttp(404, fn() => call('request', ['title' => 'V', 'hash' => $HASH]), 'request: certification not configured (404)');
setEnv($validEnv);

Yii::getLogger()->flush(true);
$logged = implode("\n", CertTestLog::$text);
check(!str_contains($logged, $TOKEN) && !str_contains($logged, $SESSION) && !str_contains($logged, $signature) && !str_contains($logged, $session)
    && !str_contains($logged, $R), 'Logs: no credential, session or signature');

echo 'PASS ' . $checks . " BlockCert sign-in and certification checks\n";
