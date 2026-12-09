<?php
// Wallet secrets: values bound to the user, PIN verified server-side, seed revealed only with the PIN (3 failures lock it for 24 hours).
// Calls the real WalletController actions. SQLite in memory, array cache, test encryption keys only.
define('YII_DEBUG', false);
define('YII_ENABLE_ERROR_HANDLER', false);
error_reporting(E_ALL & ~E_DEPRECATED);
$root = getenv('NAPAY_TEST_APP_ROOT') ?: dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require $root . '/vendor/yiisoft/yii2/Yii.php';

use app\components\WebApp;

class SecretsTestIdentity implements yii\web\IdentityInterface
{
    public $username;
    public function __construct(private int $id) { $this->username = "user$id"; }
    public function getId() { return $this->id; }
    public function getAuthKey() { return 'fixture'; }
    public function validateAuthKey($key) { return $key === 'fixture'; }
    public static function findIdentity($id) { return null; }
    public static function findIdentityByAccessToken($token, $type = null) { return null; }
}
class SecretsTestRequest extends yii\web\Request
{
    public $verb = 'POST';
    public function getMethod() { return $this->verb; }
}

new yii\web\Application([
    'id' => 'wallet-secrets-test', 'basePath' => $root, 'runtimePath' => '/tmp/napay-secrets-runtime',
    'components' => [
        'request' => ['class' => SecretsTestRequest::class, 'cookieValidationKey' => 'fixture-only', 'enableCsrfCookie' => false,
            'scriptFile' => $root . '/web/index.php', 'scriptUrl' => '/index.php'],
        'user' => ['identityClass' => SecretsTestIdentity::class, 'enableSession' => false],
        'session' => ['class' => yii\web\Session::class, 'savePath' => '/tmp'],
        'db' => ['class' => yii\db\Connection::class, 'dsn' => 'sqlite::memory:'],
        'cache' => ['class' => yii\caching\ArrayCache::class],
    ],
    'params' => [
        'encryption' => ['secret_key' => 'test-key-only', 'secret_iv' => 'test-iv-only', 'encrypt_method' => 'AES-256-CBC'],
        'crypto.acceptLegacy' => true,
        'user.rememberMeDuration' => 3600,
    ],
]);
Yii::$app->db->createCommand('CREATE TABLE logs (id INTEGER PRIMARY KEY, timestamp INTEGER, remote_address TEXT, browser TEXT, description TEXT)')->execute();

$checks = 0;
function check($condition, $label) {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    $checks++;
}
function asUser($id) {
    Yii::$app->user->setIdentity(new SecretsTestIdentity($id));
}
function call($action, $post = [], $verb = 'POST', $csrf = true) {
    $request = Yii::$app->request;
    $request->verb = $verb;
    $request->setBodyParams($post);
    $_POST = $post;
    $request->headers->remove('X-CSRF-Token');
    if ($csrf) {
        $request->headers->set('X-CSRF-Token', $request->getCsrfToken());
    }
    Yii::$app->response->statusCode = 200;
    $controller = new app\controllers\WalletController('wallet', Yii::$app);
    Yii::$app->controller = $controller;
    return $controller->runAction($action);
}
function expectHttp($code, $fn, $label) {
    try {
        $fn();
    } catch (yii\web\HttpException $e) {
        check($e->statusCode === $code, "$label (HTTP $code, got {$e->statusCode})");
        return;
    }
    check(false, "$label (expected HTTP $code)");
}

// --- WebApp: formato legato all'utente ---
$bound = WebApp::encryptForUser('1234', 7);
check(str_starts_with($bound, 'v2.'), 'bound value has v2 prefix');
check(WebApp::decryptForUser($bound, 7) === ['value' => '1234', 'legacy' => false], 'owner decrypts bound value');
check(WebApp::decryptForUser($bound, 8) === null, 'other user cannot decrypt bound value');
check(WebApp::decryptForUser('v2.' . substr($bound, 4), 7) === null, 'tampered value rejected');
check(WebApp::decryptForUser('', 7) === null && WebApp::decryptForUser(null, 7) === null, 'empty value rejected');
$legacy = WebApp::encrypt('1234');
check(WebApp::decryptForUser($legacy, 7) === ['value' => '1234', 'legacy' => true], 'legacy value accepted during migration');
Yii::$app->params['crypto.acceptLegacy'] = false;
check(WebApp::decryptForUser($legacy, 7) === null, 'legacy value rejected when migration is closed');
Yii::$app->params['crypto.acceptLegacy'] = true;

// --- decrypt non esiste piu ---
check((new app\controllers\WalletController('wallet', Yii::$app))->createAction('decrypt') === null, 'wallet/decrypt removed');
check((new app\controllers\WizardController('wizard', Yii::$app))->createAction('decrypt') === null, 'wizard/decrypt removed');
check((new app\controllers\WizardController('wizard', Yii::$app))->createAction('crypt') === null, 'wizard/crypt duplicate removed');

// --- crypt: valori legati all'utente loggato ---
asUser(7);
$crypted = call('crypt', ['pass' => 'wallet-password', 'seed' => 'seed words']);
check(WebApp::decryptForUser($crypted['cryptedpass'], 7)['value'] === 'wallet-password', 'crypt binds password to user');
check(WebApp::decryptForUser($crypted['cryptedpass'], 8) === null, 'crypted password not usable by another user');
// SIP-045 step B: the seed is encrypted in the browser; crypt never wraps or echoes it
check(!array_key_exists('cryptedseed', $crypted) && !str_contains(json_encode($crypted), 'seed words'), 'crypt ignores a posted seed');

// --- verify-pin ---
$pin = WebApp::encryptForUser('54321', 7);
$ok = call('verify-pin', ['crypted_pin' => $pin, 'pin' => '54321']);
check($ok['valid'] === true && $ok['upgraded'] === null, 'correct PIN valid, no upgrade needed');
check(!array_key_exists('pin', $ok) && !in_array('54321', $ok, true), 'PIN never returned');
check(call('verify-pin', ['crypted_pin' => $pin, 'pin' => '00000'])['valid'] === false, 'wrong PIN rejected');
asUser(8);
check(call('verify-pin', ['crypted_pin' => $pin, 'pin' => '54321'])['valid'] === false, 'other user PIN ciphertext rejected');
asUser(7);
$upgrade = call('verify-pin', ['crypted_pin' => WebApp::encrypt('54321'), 'pin' => '54321']);
check($upgrade['valid'] === true && WebApp::decryptForUser($upgrade['upgraded'], 7)['value'] === '54321', 'legacy PIN valid and upgraded to bound format');
expectHttp(400, fn() => call('verify-pin', ['crypted_pin' => $pin, 'pin' => '54321'], 'POST', false), 'verify-pin requires CSRF token');
expectHttp(405, fn() => call('verify-pin', [], 'GET'), 'verify-pin requires POST');
asUser(9);
$pin9 = WebApp::encryptForUser('11111', 9);
for ($i = 0; $i < 5; $i++) {
    call('verify-pin', ['crypted_pin' => $pin9, 'pin' => '99999']);
}
$locked = call('verify-pin', ['crypted_pin' => $pin9, 'pin' => '11111']);
check(Yii::$app->response->statusCode === 429 && $locked['valid'] === false, 'PIN locked after 5 failures, even with the right PIN');

// --- reveal-seed: solo con il PIN, 3 errori = blocco; restituisce la password del wallet, non il seed (SIP-045) ---
asUser(7);
$wallet = ['prv_pas' => WebApp::encryptForUser('wallet-password', 7), 'crypted_pin' => WebApp::encryptForUser('54321', 7)];
$seed = call('reveal-seed', $wallet + ['pin' => '54321']);
check($seed['success'] === true && $seed['password'] === 'wallet-password', 'correct PIN unlocks the wallet password');
check(!array_key_exists('seed', $seed), 'seed saved in the browser: the server returns no seed');
check($seed['upgraded'] === ['crypted_pin' => null, 'prv_pas' => null], 'no upgrade for bound values');
check((int) Yii::$app->db->createCommand("SELECT COUNT(*) FROM logs WHERE description LIKE 'Master seed revealed%'")->queryScalar() === 1, 'seed reveal written to audit log');
check(call('reveal-seed', ['prv_pas' => $wallet['prv_pas'], 'pin' => '54321'])['success'] === false, 'no PIN set: seed cannot be revealed');
check(call('reveal-seed', $wallet + ['pin' => '5432'])['success'] === false, 'PIN must have 5 digits');
Yii::$app->cache->delete('wallet-secret-attempts:seed:7');
$noPassword = call('reveal-seed', ['crypted_pin' => $wallet['crypted_pin'], 'pin' => '54321']);
check($noPassword['success'] === false && !isset($noPassword['password']), 'missing wallet password: nothing returned');
$otherPassword = call('reveal-seed', ['prv_pas' => WebApp::encryptForUser('wallet-password', 8)] + $wallet + ['pin' => '54321']);
check($otherPassword['success'] === false && !isset($otherPassword['password']), "another user's wallet password is not unwrapped");
$badSeed = call('reveal-seed', $wallet + ['pin' => '54321', 'cryptedseed' => 'tampered']);
check($badSeed['success'] === false && !isset($badSeed['password']), 'invalid old-format seed: nothing returned');
// anche questi tentativi contano: contatore azzerato per provare la sequenza di blocco da capo
Yii::$app->cache->delete('wallet-secret-attempts:seed:7');
$wrong = call('reveal-seed', $wallet + ['pin' => '00000']);
check($wrong['success'] === false && !isset($wrong['password']) && $wrong['locked'] === false, 'wrong PIN: no password, not yet locked');
check(call('reveal-seed', $wallet + ['pin' => '22222'])['locked'] === false, 'second wrong PIN: still not locked');
$third = call('reveal-seed', $wallet + ['pin' => '11111']);
check($third['success'] === false && $third['locked'] === true, 'third failure locks the seed');
$locked = call('reveal-seed', $wallet + ['pin' => '54321']);
check(Yii::$app->response->statusCode === 429 && $locked['success'] === false && !isset($locked['password']), 'locked: no password even with the right PIN');
check(Yii::$app->cache->get('wallet-secret-attempts:seed:7') !== false, 'seed lock kept in cache (24 hours)');
check(call('verify-pin', ['crypted_pin' => $wallet['crypted_pin'], 'pin' => '54321'])['valid'] === true, 'seed lock does not lock the PIN unlock screen');
Yii::$app->cache->delete('wallet-secret-attempts:seed:7');
asUser(8);
check(call('reveal-seed', $wallet + ['pin' => '54321'])['success'] === false, 'other user cannot reveal seed with stolen ciphertexts');
asUser(7);
// seed still saved in the old server format: returned one last time so the browser converts it
$bound = call('reveal-seed', $wallet + ['pin' => '54321', 'cryptedseed' => WebApp::encryptForUser('seed words', 7)]);
check($bound['success'] === true && $bound['seed'] === 'seed words' && $bound['password'] === 'wallet-password', 'old-format seed returned once with the password for conversion');
$legacy = call('reveal-seed', ['cryptedseed' => WebApp::encrypt('seed words'), 'crypted_pin' => WebApp::encrypt('54321'),
    'prv_pas' => WebApp::encrypt('wallet-password'), 'pin' => '54321']);
check($legacy['success'] === true && $legacy['seed'] === 'seed words'
    && WebApp::decryptForUser($legacy['upgraded']['crypted_pin'], 7)['value'] === '54321'
    && WebApp::decryptForUser($legacy['upgraded']['prv_pas'], 7)['value'] === 'wallet-password', 'legacy seed, PIN and password upgraded');
expectHttp(400, fn() => call('reveal-seed', $wallet + ['pin' => '54321'], 'POST', false), 'reveal-seed requires CSRF token');

// --- unlock (SIP-045 passo D): PIN -> password del wallet per firmare nel browser; stesso blocco del seed ---
Yii::$app->cache->delete('wallet-secret-attempts:seed:7');
$unlock = call('unlock', $wallet + ['pin' => '54321', 'cryptedseed' => WebApp::encryptForUser('seed words', 7)]);
check($unlock['success'] === true && $unlock['password'] === 'wallet-password' && !array_key_exists('seed', $unlock), 'unlock: right PIN returns the wallet password, never a seed');
check((int) Yii::$app->db->createCommand("SELECT COUNT(*) FROM logs WHERE description LIKE 'Wallet unlocked to sign%'")->queryScalar() === 1, 'unlock written to audit log');
$legacyUnlock = call('unlock', ['crypted_pin' => WebApp::encrypt('54321'), 'prv_pas' => WebApp::encrypt('wallet-password'), 'pin' => '54321']);
check($legacyUnlock['success'] === true && WebApp::decryptForUser($legacyUnlock['upgraded']['prv_pas'], 7)['value'] === 'wallet-password',
    'unlock upgrades legacy PIN and password');
check(call('unlock', $wallet + ['pin' => 'abcde'])['success'] === false, 'unlock: PIN must be 5 digits');
check(call('unlock', ['crypted_pin' => $wallet['crypted_pin'], 'pin' => '54321'])['success'] === false, 'unlock: no wallet password, nothing returned');
Yii::$app->cache->delete('wallet-secret-attempts:seed:7');
call('unlock', $wallet + ['pin' => '00000']);
call('unlock', $wallet + ['pin' => '00001']);
check(call('unlock', $wallet + ['pin' => '00002'])['locked'] === true, 'unlock: third wrong PIN locks');
$lockedUnlock = call('unlock', $wallet + ['pin' => '54321']);
check(Yii::$app->response->statusCode === 429 && !isset($lockedUnlock['password']), 'unlock locked: no password even with the right PIN');
check(call('reveal-seed', $wallet + ['pin' => '54321'])['success'] === false, 'unlock lock also blocks the seed page');
Yii::$app->cache->delete('wallet-secret-attempts:seed:7');
asUser(8);
check(call('unlock', $wallet + ['pin' => '54321'])['success'] === false, 'unlock: stolen ciphertexts useless for another user');
asUser(7);
expectHttp(400, fn() => call('unlock', $wallet + ['pin' => '54321'], 'POST', false), 'unlock requires CSRF token');
expectHttp(405, fn() => call('unlock', [], 'GET'), 'unlock requires POST');

echo 'PASS ' . $checks . " wallet secrets checks\n";
