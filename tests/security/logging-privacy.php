<?php
// Real configured file targets, synthetic request/session canaries, no database or network.
ob_start();
define('YII_DEBUG', ($argv[1] ?? '') === 'dev');
define('YII_ENV', ($argv[1] ?? '') === 'dev' ? 'dev' : 'prod');
$root = getenv('NAPAY_TEST_APP_ROOT') ?: dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require $root . '/vendor/yiisoft/yii2/Yii.php';
foreach ([
    'DB_DSN' => 'sqlite::memory:', 'DB_USERNAME' => 'fixture', 'DB_PASSWORD' => 'fixture',
    'COOKIE_VALIDATION_KEY' => 'logging-fixture-only', 'ENCRYPT_SECRET_KEY' => 'fixture-key',
    'ENCRYPT_SECRET_IV' => 'fixture-iv', 'MAIL_ADMIN' => 'admin@example.invalid',
    'MAIL_SUPPORT' => 'support@example.invalid', 'MAIL_FROM_NAME' => 'Fixture',
    'MAIL_USERNAME' => 'sender@example.invalid', 'MAIL_PASSWORD' => 'fixture-mail',
    'MAIL_HOST' => 'mail.example.invalid', 'MAIL_PORT' => '587', 'MAIL_ENCRYPTION' => 'tls',
    'APP_WEBSITE' => 'https://wallet.example.invalid', 'APP_ADMIN_NAME' => 'Fixture',
    'CHAIN_ID' => '2118', 'CHAIN_RPC_URL' => 'http://unavailable.invalid', 'CHAIN_NAME' => 'Fixture',
    'CHAIN_SYMBOL' => 'ETH', 'CHAIN_ZERO_GAS' => '1', 'TTS_TOKEN_ADDRESS' => '0x1111111111111111111111111111111111111111',
    'TTS_TOKEN_SYMBOL' => 'TTS', 'TTS_TOKEN_DECIMALS' => '2', 'REDIS_HOST' => '',
] as $key => $value) putenv("$key=$value");

final class LoggingFixtureIdentity implements yii\web\IdentityInterface
{
    public $id = 7;
    public static function findIdentity($id) { return null; }
    public static function findIdentityByAccessToken($token, $type = null) { return null; }
    public function getId() { return $this->id; }
    public function getAuthKey() { return 'fixture'; }
    public function validateAuthKey($authKey) { return false; }
}
$checks = 0;
function check($condition, $label) {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    ++$checks;
}
$work = sys_get_temp_dir() . '/wallet-log-privacy-' . bin2hex(random_bytes(8));
mkdir($work, 0700);
register_shutdown_function(static function () use ($work) { yii\helpers\FileHelper::removeDirectory($work); });
$canary = 'wallet-private-canary-' . bin2hex(random_bytes(12));
$_GET = ['token' => $canary];
$_POST = ['seed' => $canary, 'password' => $canary, 'cryptedkey' => $canary, 'pin' => $canary];
$_COOKIE = ['auth' => $canary];
$_FILES = ['secret' => ['name' => $canary]];
$_SESSION = ['seed' => $canary];
$_SERVER['RPC_SECRET_CANARY'] = $canary;
$_SERVER['REMOTE_ADDR'] = '127.0.0.55';

foreach (['web', 'console'] as $kind) {
    $config = require "$root/config/$kind.php";
    $config['runtimePath'] = $work;
    $config['components']['log']['targets'][0]['logFile'] = "$work/$kind.log";
    if ($kind === 'web') {
        check(!in_array('debug', $config['bootstrap'], true) && !isset($config['modules']['debug']), 'web debug request capture is disabled');
        $config['components']['request']['scriptFile'] = "$root/web/index.php";
        $config['components']['request']['scriptUrl'] = '/index.php';
        $config['components']['user']['identityClass'] = LoggingFixtureIdentity::class;
        $config['components']['user']['enableSession'] = false;
        $config['components']['session'] = ['class' => yii\web\Session::class, 'savePath' => $work];
        $app = new yii\web\Application($config);
        $app->user->setIdentity(new LoggingFixtureIdentity());
        check(!$app->hasModule('debug') && !isset($app->log->targets['debug']), 'web has no active debug module or collector');
        $app->session->setId('session-canary-' . bin2hex(random_bytes(8)));
        $sessionId = $app->session->getId();
    } else {
        $app = new yii\console\Application($config);
        $sessionId = '';
    }
    $target = $app->log->targets[0];
    check($target instanceof app\components\logging\PrivacyFileTarget, "$kind uses the privacy target");
    check($target->logVars === [], "$kind never selects globals for export");
    $messages = [
        ['Synthetic operation failed.', yii\log\Logger::LEVEL_ERROR, 'fixture.safe', microtime(true)],
        ['Identity rejected: ' . $canary, yii\log\Logger::LEVEL_WARNING, 'yii\\web\\User::renewAuthStatus', microtime(true)],
        ['Identity rejected: ' . $canary, yii\log\Logger::LEVEL_WARNING, 'yii\\web\\User::getIdentityAndDurationFromCookie', microtime(true)],
        ['SMTP transport credential: ' . $canary, yii\log\Logger::LEVEL_WARNING, 'yii\\symfonymailer\\Mailer::sendMessage', microtime(true)],
    ];
    $target->collect($messages, true);
    $raw = file_get_contents("$work/$kind.log");
    check(str_contains($raw, 'Synthetic operation failed.'), "$kind preserves useful error messages");
    check(str_contains($raw, '[error][fixture.safe]'), "$kind preserves severity and category");
    check(str_contains($raw, '[REDACTED]') && str_contains($raw, 'Mail delivery failed.'), "$kind redacts known credential-bearing diagnostics");
    check(!str_contains($raw, $canary), "$kind exports no request, environment, session or credential canary");
    check(!str_contains($raw, '$_POST') && !str_contains($raw, '$_SERVER'), "$kind exports no global dumps");
    check($sessionId === '' || !str_contains($raw, $sessionId), "$kind prefix never contains a session credential");
    check((fileperms("$work/$kind.log") & 0777) === 0600, "$kind creates owner-only log files");
    if ($kind === 'web') {
        check(str_contains($raw, '[127.0.0.55][7]'), 'web retains client and cached identity context');
        $module = new yii\debug\Module('debug-control', $app);
        $panel = new yii\debug\panels\RequestPanel(['module' => $module]);
        check(str_contains(json_encode($panel->save()), $canary), 'control proves Yii debug panel captures synthetic secrets');
        $control = new yii\log\FileTarget(['logFile' => "$work/control.log"]);
        $control->collect([$messages[0]], true);
        check(str_contains(file_get_contents("$work/control.log"), $canary), 'control proves default Yii target leaks the synthetic context');
    }
    Yii::getLogger()->flush(true);
    Yii::$app = null;
    unset($app);
}
echo "PASS $checks wallet logging privacy checks\n";
ob_end_flush();
