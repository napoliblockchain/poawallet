<?php
// Record-level authorization (IDOR): a logged user can load only their own records through findModel().
// SQLite in memory, two users; calls the real controllers' findModel().
define('YII_DEBUG', false);
define('YII_ENABLE_ERROR_HANDLER', false);
error_reporting(E_ALL & ~E_DEPRECATED);
$root = getenv('NAPAY_TEST_APP_ROOT') ?: dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require $root . '/vendor/yiisoft/yii2/Yii.php';

class OwnershipTestIdentity implements yii\web\IdentityInterface
{
    public function __construct(private int $id) {}
    public function getId() { return $this->id; }
    public function getAuthKey() { return 'fixture'; }
    public function validateAuthKey($key) { return $key === 'fixture'; }
    public static function findIdentity($id) { return null; }
    public static function findIdentityByAccessToken($token, $type = null) { return null; }
}

new yii\web\Application([
    'id' => 'ownership-test', 'basePath' => $root, 'runtimePath' => '/tmp/napay-ownership-runtime',
    'components' => [
        'request' => ['cookieValidationKey' => 'fixture-only', 'scriptFile' => $root . '/web/index.php', 'scriptUrl' => '/index.php'],
        'user' => ['identityClass' => OwnershipTestIdentity::class, 'enableSession' => false],
        'db' => ['class' => yii\db\Connection::class, 'dsn' => 'sqlite::memory:'],
    ],
    'params' => ['encryption' => ['secret_key' => 'fixture-only', 'secret_iv' => 'fixture-only', 'encrypt_method' => 'AES-256-CBC']],
]);
$db = Yii::$app->db;
foreach ([
    'CREATE TABLE mp_users (id INTEGER PRIMARY KEY, username TEXT)',
    'CREATE TABLE mp_wallets (id INTEGER PRIMARY KEY, id_user INTEGER, wallet_address TEXT, blocknumber TEXT)',
    'CREATE TABLE transactions (id INTEGER PRIMARY KEY, id_user INTEGER, type TEXT, status TEXT, token_price REAL, token_received REAL, invoice_timestamp INTEGER, expiration_timestamp INTEGER, from_address TEXT, to_address TEXT, blocknumber TEXT, txhash TEXT, message TEXT)',
    'CREATE TABLE mp_notifications_readers (id INTEGER PRIMARY KEY, id_user INTEGER, id_notification INTEGER, alreadyread INTEGER)',
] as $sql) {
    $db->createCommand($sql)->execute();
}
// user 1 = Alice (0xaaa...), user 2 = Bob (0xbbb...), user 3 = Carol without wallet
$alice = '0x' . str_repeat('a', 40);
$bob = '0x' . str_repeat('b', 40);
$db->createCommand()->batchInsert('mp_users', ['id', 'username'], [[1, 'alice'], [2, 'bob'], [3, 'carol']])->execute();
$db->createCommand()->batchInsert('mp_wallets', ['id_user', 'wallet_address', 'blocknumber'], [[1, $alice, '0x0'], [2, strtoupper($bob), '0x0']])->execute();
$db->createCommand()->batchInsert('transactions', ['id', 'id_user', 'type', 'status', 'token_price', 'invoice_timestamp', 'from_address', 'to_address', 'message'], [
    [10, 1, 'token', 'complete', 5, 1800000000, $alice, $bob, ''],                        // Alice -> Bob, registered by Alice
    [11, 2, 'token', 'complete', 2, 1800000000, $bob, '0x' . str_repeat('c', 40), ''],    // Bob -> third party
])->execute();
$db->createCommand()->batchInsert('mp_notifications_readers', ['id', 'id_user', 'id_notification', 'alreadyread'], [[20, 1, 1, 0], [21, 2, 1, 0]])->execute();

$checks = 0;
function check($condition, $label) {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    $checks++;
}
function load($controllerClass, $id, $userId) {
    Yii::$app->user->setIdentity(new OwnershipTestIdentity($userId));
    $controller = new $controllerClass('test', Yii::$app);
    $method = new ReflectionMethod($controller, 'findModel');
    try {
        return $method->invoke($controller, $id);
    } catch (yii\web\NotFoundHttpException $e) {
        return null;
    }
}
$tx = app\controllers\TransactionsController::class;
check(load($tx, 10, 1) !== null, 'transaction: author sees it');
check(load($tx, 10, 2) !== null, 'transaction: recipient sees it (address match, case-insensitive)');
check(load($tx, 10, 3) === null, 'transaction: unrelated user without wallet denied');
check(load($tx, 11, 1) === null, 'transaction: other user transaction denied');

$users = app\controllers\UsersController::class;
check(load($users, 1, 1) !== null, 'user: own profile');
check(load($users, 2, 1) === null, 'user: other profile denied');

// notifiche: l'eliminazione tocca solo le righe dell'utente collegato, anche se la selezione contiene id altrui
Yii::$app->user->setIdentity(new OwnershipTestIdentity(1));
Yii::$app->request->setBodyParams(['keys' => ['20', '21']]);
$deleted = (new app\controllers\MessagesController('messages', Yii::$app))->actionDelete();
check($deleted === ['success' => true, 'deleted' => 1], 'message: delete reports only own rows');
check((int) $db->createCommand('SELECT COUNT(*) FROM mp_notifications_readers WHERE id = 20')->queryScalar() === 0, 'message: own notification deleted');
check((int) $db->createCommand('SELECT COUNT(*) FROM mp_notifications_readers WHERE id = 21')->queryScalar() === 1, 'message: other user notification kept');
Yii::$app->set('response', new yii\web\Response());

// controller doppioni /settings/* rimossi: reti e token solo da BlockchainsController e SmartcontractsController
check(!class_exists('app\\controllers\\settings\\BlockchainsController') && !class_exists('app\\controllers\\settings\\TokensController'), 'duplicate settings controllers removed');

// SIP-032: reti e token non sono più dati per utente (variabili d'ambiente), niente pagine da proteggere
check(!class_exists('app\\controllers\\BlockchainsController') && !class_exists('app\\controllers\\SmartcontractsController'), 'network and token management controllers removed');

// riga per il flusso in tempo reale (evento "tx"): solo transazioni proprie, direzione anche con indirizzi in maiuscolo diverso
function row($id, $userId) {
    Yii::$app->user->setIdentity(new OwnershipTestIdentity($userId));
    Yii::$app->set('response', new yii\web\Response());
    try {
        return (new app\controllers\TransactionsController('transactions', Yii::$app))->actionRow($id);
    } catch (yii\web\NotFoundHttpException $e) {
        return null;
    }
}
$out = row('11', 2);
check($out !== null && $out['id'] === 11 && str_contains($out['row'], 'wallet-tx-out') && $out['balance'] === null, 'row: own outgoing transfer even if the wallet address case differs, no balance without node');
check(str_contains(row('10', 2)['row'] ?? '', 'wallet-tx-in'), 'row: incoming transfer for the recipient');
check(row('11', 1) === null, 'row: other user transaction denied');
check(row('11', 3) === null, 'row: user without wallet denied');
check(row('x', 1) === null, 'row: malformed id denied');

echo 'PASS ' . $checks . " ownership checks\n";
