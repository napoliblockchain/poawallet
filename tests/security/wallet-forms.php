<?php
// SIP-045 step A: the wallet creation and restore forms send only the public address, never the seed.
// Real WizardController/RestoreController actions and real views. SQLite in memory, array cache, no network.
define('YII_DEBUG', false);
define('YII_ENABLE_ERROR_HANDLER', false);
error_reporting(E_ALL & ~E_DEPRECATED);
$root = getenv('NAPAY_TEST_APP_ROOT') ?: dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require $root . '/vendor/yiisoft/yii2/Yii.php';

use app\models\MPWallets;
use app\models\WizardWalletForm;

class FormsTestIdentity implements yii\web\IdentityInterface
{
    public $username;
    public function __construct(private int $id) { $this->username = "user$id"; }
    public function getId() { return $this->id; }
    public function getAuthKey() { return 'fixture'; }
    public function validateAuthKey($key) { return $key === 'fixture'; }
    public static function findIdentity($id) { return null; }
    public static function findIdentityByAccessToken($token, $type = null) { return null; }
}
class FormsTestRequest extends yii\web\Request
{
    public $verb = 'POST';
    public function getMethod() { return $this->verb; }
}
/** Page rendering is checked separately: actions only need to show that they did not redirect. */
class FormsTestView extends yii\web\View
{
    public bool $stub = false;
    public function renderFile($viewFile, $params = [], $context = null)
    {
        return $this->stub ? 'rendered:' . basename($viewFile) : parent::renderFile($viewFile, $params, $context);
    }
}

$runtime = sys_get_temp_dir() . '/napay-forms-' . bin2hex(random_bytes(4));
mkdir("$runtime/assets", 0700, true);
register_shutdown_function(static fn() => yii\helpers\FileHelper::removeDirectory($runtime));
new yii\web\Application([
    'id' => 'wallet-forms-test', 'basePath' => $root, 'runtimePath' => $runtime,
    'aliases' => ['@webroot' => $runtime, '@web' => ''],
    'components' => [
        'request' => ['class' => FormsTestRequest::class, 'cookieValidationKey' => 'fixture-only', 'enableCsrfCookie' => false,
            'scriptFile' => $root . '/web/index.php', 'scriptUrl' => '/index.php', 'url' => '/wizard/index'],
        'user' => ['identityClass' => FormsTestIdentity::class, 'enableSession' => false],
        'session' => ['class' => yii\web\Session::class, 'savePath' => $runtime],
        'db' => ['class' => yii\db\Connection::class, 'dsn' => 'sqlite::memory:'],
        'cache' => ['class' => yii\caching\ArrayCache::class],
        'view' => ['class' => FormsTestView::class],
        'assetManager' => ['basePath' => "$runtime/assets", 'baseUrl' => '/assets', 'bundles' => false],
        'urlManager' => ['enablePrettyUrl' => true, 'showScriptName' => false],
    ],
    'params' => ['encryption' => ['secret_key' => 'test-key-only', 'secret_iv' => 'test-iv-only', 'encrypt_method' => 'AES-256-CBC']],
]);
$db = Yii::$app->db;
$db->createCommand('CREATE TABLE mp_users (id INTEGER PRIMARY KEY)')->execute();
$db->createCommand('CREATE TABLE mp_wallets (id INTEGER PRIMARY KEY, id_user INTEGER, wallet_address TEXT, blocknumber TEXT)')->execute();
$db->createCommand()->batchInsert('mp_users', ['id'], [[7], [8]])->execute();
$old = '0x' . str_repeat('a', 40);
$db->createCommand()->insert('mp_wallets', ['id_user' => 7, 'wallet_address' => $old, 'blocknumber' => '0x1'])->execute();
$db->createCommand()->insert('mp_wallets', ['id_user' => 8, 'wallet_address' => $old, 'blocknumber' => '0x1'])->execute();

$checks = 0;
function check($condition, $label) {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    $checks++;
}
function asUser($id) {
    Yii::$app->user->setIdentity(new FormsTestIdentity($id));
}
function submit($controllerClass, $id, $post, $csrf = true) {
    $request = Yii::$app->request;
    $request->verb = 'POST';
    if ($csrf) $post['_csrf'] = $request->getCsrfToken();
    $request->setBodyParams($post);
    $_POST = $post;
    Yii::$app->response->statusCode = 200;
    Yii::$app->response->headers->remove('Location');
    Yii::$app->view->stub = true;
    $controller = new $controllerClass($id, Yii::$app);
    Yii::$app->controller = $controller;
    return $controller->runAction('index');
}
function addressOf($user) {
    return MPWallets::find()->select('wallet_address')->where(['id_user' => $user])->scalar();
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

$canary = 'canary seed words ' . bin2hex(random_bytes(6));
$new = '0x' . str_repeat('B', 20) . str_repeat('c', 20);

// --- form model: only the address, validated server-side ---
$form = new WizardWalletForm();
check($form->attributes() === ['address'], 'form model has only the address attribute');
check($form->load(['WizardWalletForm' => ['seed' => $canary, 'address' => $new]]) && $form->validate() && $form->address === $new, 'valid address accepted');
$bad = ['', '0x123', 'aaaa' . str_repeat('a', 38), '0x' . str_repeat('g', 40), $new . '0', ' ' . $new, $new . "\n", '0X' . str_repeat('a', 40), $canary];
foreach ($bad as $value) {
    $form = new WizardWalletForm(['address' => $value]);
    check(!$form->validate(), 'invalid address rejected: ' . json_encode($value));
}

// --- views: no form field carries the seed ---
asUser(7);
Yii::$app->view->stub = false;
foreach (['wizard' => '@app/views/wizard/index.php', 'restore' => '@app/views/restore/index.php'] as $name => $file) {
    $html = Yii::$app->view->render($file, ['formModel' => new WizardWalletForm()]);
    check(str_contains($html, 'name="WizardWalletForm[address]"'), "$name form posts the address");
    check(preg_match('/name="[^"]*seed[^"]*"/i', $html) === 0, "$name form has no named seed field");
    check(str_contains($html, 'name="_csrf"'), "$name form carries the CSRF token");
    check(!str_contains($html, 'wizardwalletform-seed'), "$name page no longer references the old seed field");
}
$restore = Yii::$app->view->render('@app/views/restore/index.php', ['formModel' => new WizardWalletForm()]);
check(preg_match('/<textarea id="restore-seed"(?![^>]*\sname=)[^>]*>/', $restore) === 1, 'restore seed textarea has no name, so the browser never submits it');
check(str_contains($restore, '<label class="form-label" for="restore-seed">'), 'restore seed textarea keeps its label');

// --- actions: the saved address is the validated one; the seed is ignored ---
foreach (['wizard' => app\controllers\WizardController::class, 'restore' => app\controllers\RestoreController::class] as $id => $class) {
    $db->createCommand()->update('mp_wallets', ['wallet_address' => $old], ['id_user' => 7])->execute();
    $result = submit($class, $id, ['WizardWalletForm' => ['address' => $new, 'seed' => $canary]]);
    check($result instanceof yii\web\Response && Yii::$app->response->statusCode === 302, "$id: valid address redirects to the wallet");
    check(addressOf(7) === $new, "$id: validated address saved");
    check(addressOf(8) === $old, "$id: other user's wallet untouched");

    $db->createCommand()->update('mp_wallets', ['wallet_address' => $old], ['id_user' => 7])->execute();
    foreach (['0x123', '', $canary, '<script>x</script>'] as $value) {
        $result = submit($class, $id, ['WizardWalletForm' => ['address' => $value]]);
        check(is_string($result) && str_starts_with($result, 'rendered:') && addressOf(7) === $old, "$id: invalid address not saved: " . json_encode($value));
    }
    $result = submit($class, $id, ['WizardWalletForm' => ['seed' => $canary]]);
    check(is_string($result) && addressOf(7) === $old, "$id: seed without address saves nothing");

    expectHttp(400, fn() => submit($class, $id, ['WizardWalletForm' => ['address' => $new]], false), "$id: CSRF token required");
    check(addressOf(7) === $old, "$id: request without CSRF token saves nothing");
}

// --- anonymous visitors are sent to login, nothing saved ---
Yii::$app->user->setIdentity(null);
Yii::$app->user->loginUrl = ['site/login'];
$db->createCommand()->update('mp_wallets', ['wallet_address' => $old], ['id_user' => 7])->execute();
foreach (['wizard' => app\controllers\WizardController::class, 'restore' => app\controllers\RestoreController::class] as $id => $class) {
    $result = submit($class, $id, ['WizardWalletForm' => ['address' => $new]]);
    check(Yii::$app->response->statusCode === 302 && str_contains((string) Yii::$app->response->headers->get('Location'), 'login'), "$id: guest redirected to login");
}
check(addressOf(7) === $old && addressOf(8) === $old, 'guest requests save nothing');

// --- SIP-045 steps B and D: the seed never leaves the browser; key and seed go into a keystore (BIP44) ---
foreach (['wizard', 'restore'] as $name) {
    $js = file_get_contents("$root/views/$name/_js.php");
    $crypt = substr($js, strpos($js, 'url: yiiOptions.cryptURL'), 400);
    check(str_contains($crypt, "'pass': password") && !preg_match("/'seed'\\s*:/", $crypt), "$name: wallet/crypt receives only the password");
    check(str_contains($js, 'WalletKeys.fromSeed(seed)') && str_contains($js, 'keystore	: WalletKeys.lock(wallet, password, true)')
        && str_contains($js, "clearAllData('mseed')"), "$name: key and seed stored in a keystore, no separate seed copy");
    check(!str_contains($js, 'cryptedseed') && !str_contains($js, 'seed_local') && !str_contains($js, 'CryptoJS')
        && !str_contains($js, 'lightwallet') && !preg_match('/\blw\./', $js), "$name: old seed storage and lightwallet gone");
    check(str_contains($js, "\$('#wizardwalletform-address').val(wallet.address)"), "$name: only the address goes to the form");
}
check(str_contains(file_get_contents("$root/views/wizard/_js.php"), 'seed = WalletKeys.newSeed()'), 'wizard: new seed from browser entropy');
$restore = file_get_contents("$root/views/restore/_js.php");
check(str_contains($restore, 'WalletKeys.normalizeSeed(') && str_contains($restore, 'WalletKeys.isValidSeed(seed)'), 'restore: seed checked in the browser');
$master = file_get_contents("$root/views/users/manage-masterseed_js.php");
check(str_contains($master, "'prv_pas': wallet.prv_pas") && str_contains($master, 'WalletKeys.open(wallet, data.password)'),
    'master seed page unlocks the password and opens the keystore in the browser');
check(str_contains($master, "writeData('wallet', opened.upgraded)"), 'old key format converted to a keystore on first unlock');
check(str_contains($master, 'if (!mseed.seed_local && mseed.cryptedseed) request.cryptedseed')
    && str_contains($master, 'CryptoJS.AES.decrypt(mseed.seed_local, data.password'),
    'older seed copies still readable until replaced');
foreach (['views/users/view.php', 'views/layouts/wizard.php', 'views/send/index.php'] as $file) {
    check(str_contains(file_get_contents("$root/$file"), 'WalletKeysAsset::register($this);'), "$file loads the wallet key library");
}
check(!is_file("$root/assets/LightWalletAsset.php") && !is_file("$root/assets/AesJsonAsset.php") && !is_file("$root/web/src/ethjs/lightwallet.min.js"),
    'lightwallet library removed');
$asset = file_get_contents("$root/assets/WalletKeysAsset.php");
check(str_contains($asset, 'ethers-6.17.0.umd.min.js') && str_contains($asset, 'bundles/walletkeys/wallet-keys.js'), 'key library bundle: ethers + wallet-keys');

echo 'PASS ' . $checks . " wallet form checks\n";
