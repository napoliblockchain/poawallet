<?php
// SIP-047 passo W1: accesso a BlockCert dal server del wallet. Configurazione, client (credenziale, errori, sessione)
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
class CertTestController extends app\controllers\CertifyController
{
    public static ?MockTransport $transport = null;
    protected function client(object $config): BlockCertClient
    {
        return new BlockCertClient($config, self::$transport);
    }
}
$db = Yii::$app->db;
$db->createCommand('CREATE TABLE logs (id INTEGER PRIMARY KEY, timestamp INTEGER, remote_address TEXT, browser TEXT, description TEXT)')->execute();
$db->createCommand('CREATE TABLE mp_wallets (id INTEGER PRIMARY KEY, id_user INTEGER, wallet_address TEXT, blocknumber TEXT)')->execute();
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

Yii::getLogger()->flush(true);
$logged = implode("\n", CertTestLog::$text);
check(!str_contains($logged, $TOKEN) && !str_contains($logged, $SESSION) && !str_contains($logged, $signature), 'Logs: no credential, session or signature');

echo 'PASS ' . $checks . " BlockCert sign-in checks\n";
