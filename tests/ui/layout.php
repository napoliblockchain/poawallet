<?php
// Struttura dell'app (layout Tabler, menu, URL puliti) e pagina wallet resa da utente autenticato.
// Stack usa-e-getta di tests/chain/run-disposable.sh (MySQL migrato, chain di sviluppo); dopo erc20-integration.php.
// output trattenuto: la sessione web richiede che non siano ancora partiti header
ob_start();
error_reporting(E_ALL);
// avvisi ed errori diventano eccezioni; le deprecazioni delle librerie (es. bacon-qr-code) restano come in produzione
set_error_handler(static function ($severity, $message, $file, $line) {
    if (in_array($severity, [E_DEPRECATED, E_USER_DEPRECATED], true)) return true;
    // avvisi silenziati con @ nelle librerie (es. filemtime di Yii sugli asset): come in produzione
    if ((error_reporting() & $severity) === 0) return false;
    throw new ErrorException($message, 0, $severity, $file, $line);
});
define('YII_DEBUG', false);
define('YII_ENV', 'test');
// senza il gestore di Yii: con YII_ENV=test un'eccezione darebbe una pagina 500 e codice di uscita 0 (test "verde")
define('YII_ENABLE_ERROR_HANDLER', false);
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require $root . '/vendor/yiisoft/yii2/Yii.php';

$chainDir = getenv('CHAIN_DATA_DIR') ?: '/chain';
$tts = json_decode(file_get_contents("$chainDir/tts.json"), true);
$rpcUrl = getenv('CHAIN_RPC_URL') ?: $tts['rpc'];
$config = require $root . '/config/web.php';
unset($config['bootstrap']);
$config['components']['request']['hostInfo'] = 'https://wallet.example.invalid';
$config['components']['request']['scriptUrl'] = '/index.php';
$config['components']['request']['scriptFile'] = $root . '/html/index.php';
$config['components']['request']['url'] = '/wallet/index';
$config['components']['session'] = ['class' => yii\web\Session::class, 'savePath' => sys_get_temp_dir()];
$app = new yii\web\Application($config);
$db = $app->db;

$checks = 0;
function check($condition, string $label): void {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    ++$checks;
    echo "  ok  $label\n";
}

// --- fixture: utente con wallet (indirizzo del detentore dei token di sviluppo); rete e token dalle variabili
$userId = 990002;
foreach (['mp_wallets' => 'id_user', 'mp_users' => 'id'] as $table => $column) {
    $db->createCommand()->delete($table, [$column => $userId])->execute();
}
$db->createCommand()->insert('mp_users', ['id' => $userId, 'username' => 'ui-test@example.com', 'password' => 'x', 'first_name' => '<b>Ui</b>',
    'oauth_provider' => 'mail', 'email' => 'ui-test@example.com', 'status_activation_code' => 1])->execute();
$db->createCommand()->insert('mp_wallets', ['id_user' => $userId, 'wallet_address' => $tts['holder'], 'blocknumber' => '0x0'])->execute();
$app->user->setIdentity(app\models\Users::findOne($userId));

// --- SIP-032: niente più righe per utente di rete/token né il vecchio indicizzatore PHP
$gone = true;
foreach (['nodes', 'smart_contract', 'blockchains', 'contract_type', 'standard_blockchain_values', 'standard_smart_contract_values', 'ethtxs', 'ethtxs_status'] as $table) {
    $gone = $gone && $db->getTableSchema($table, true) === null;
}
check($gone && $db->getTableSchema('transactions', true)->getColumn('id_smart_contract') === null, 'Database: per-user network tables, ethtxs and transactions.id_smart_contract dropped');

// --- URL puliti
check($app->urlManager->createUrl(['/wallet/index']) === '/wallet/index' && $app->urlManager->createUrl(['/site/activate', 'id' => 'a', 'sign' => 'b']) === '/site/activate?id=a&sign=b',
    'Clean URLs without index.php');

// --- pagina wallet completa (saldo token formattato, layout)
$app->requestedRoute = 'wallet/index';
$response = $app->runAction('wallet/index');
$html = is_string($response) ? $response : (string) $app->response->content;
check(str_contains($html, 'id="total-balance"') && preg_match('/id="total-balance">\s*[0-9.,]+\s*</', $html) === 1, 'Wallet page renders the token balance (asDecimal with options)');
check(str_contains($html, '/bundles/tabler/css/tabler.min.css') && str_contains($html, '/bundles/fontawesome/css/all.min.css') && str_contains($html, '/bundles/tabler/js/bootstrap.bundle.min.js'),
    'Local Tabler, icons and Bootstrap 5 JavaScript');
check(!preg_match('~fonts\.googleapis|cdnjs|global\.style\.css|bootstrap4~', $html), 'No CDN, template CSS or Bootstrap 4');
foreach (['/wallet/index', '/send/index', '/receive/index', '/transactions/index'] as $link) {
    check(str_contains($html, 'href="' . $link . '"'), 'Main menu links to ' . $link);
}
check(preg_match('~<a class="nav-link active" href="/wallet/index" aria-current="page">~', $html) === 1, 'Current section marked in the menu');
check(str_contains($html, 'id="wallet-more"') && str_contains($html, 'data-bs-toggle="offcanvas"') && str_contains($html, 'href="/messages/index"')
    && str_contains($html, 'href="/network/index"') && !str_contains($html, '/nodes/update') && !str_contains($html, '/smartcontracts/') && !str_contains($html, '/blockchains/'),
    'More panel with the other sections; only Network info for the chain');
check(substr_count($html, 'data-bs-toggle="offcanvas"') === 1 && !str_contains($html, 'fa-bars'), 'One menu only: no top-right menu button');
check(!str_contains($html, 'href="/logs/index"') && !str_contains($html, 'href="/profiles/index"'), 'Administration links hidden from a normal user');
check(preg_match('~<form action="/site/logout" method="post">\s*<input type="hidden" name="_csrf"~', $html) === 1, 'Logout is a POST with CSRF token');
check(!str_contains($html, '<b>Ui</b>'), 'User name never printed as HTML');
foreach (['id="quantity_circle"', 'id="quantity_notify"', 'id="notification-list"', 'class="pulse-button', 'class="header-message', 'id="snackbar"', 'id="reload"', 'data-search="open"', 'data-search="close"'] as $hook) {
    check(str_contains($html, $hook), 'Script hook kept: ' . $hook);
}
check(str_contains($html, '/js/wallet-sync.js') && !str_contains($html, 'ws-websocket.js') && !str_contains($html, 'wss_server') && !str_contains($html, 'WebSocketServerAddress'),
    'Polling synchronization, no WebSocket client or blocking alert');
check(!str_contains($html, 'ws-latest.js') && !str_contains($html, 'latestWorker'), 'No browser-driven chain scan (indexer only, no duplicate notifications)');
check(!str_contains($html, 'data-toggle=') && !str_contains($html, 'data-dismiss="modal"') && !str_contains($html, 'class="close"'), 'No Bootstrap 4 data attributes in the layout');

$render = static function (string $route, array $params = []) use ($app): string {
    $app->requestedRoute = $route;
    $app->response->clear();
    $result = $app->runAction($route, $params);
    return is_string($result) ? $result : (string) $app->response->content;
};
// SIP-045 passo E: Content-Security-Policy con nonce; ogni script della pagina lo porta, niente codice inline altrove
$csp = static function (string $html, string $page) use ($app): void {
    $policy = (string) $app->response->headers->get('Content-Security-Policy');
    check(preg_match("/(?:^|; )script-src 'self' 'nonce-([0-9a-f]{32})'(?:;|$)/", $policy, $m) === 1 && !str_contains($policy, 'unsafe-eval')
        && str_contains($policy, "object-src 'none'") && str_contains($policy, "frame-ancestors 'none'") && str_contains($policy, "base-uri 'self'"),
        "CSP: scripts only from the site or with the page nonce ($page)");
    preg_match_all('/<script\b[^>]*>/i', $html, $tags);
    $withNonce = array_filter($tags[0], static fn($tag) => str_contains($tag, ' nonce="' . $m[1] . '"'));
    check($tags[0] !== [] && count($withNonce) === count($tags[0]), "CSP: every script tag carries the page nonce ($page, " . count($tags[0]) . ' tags)');
    check(preg_match('/<[a-z][^>]*\son[a-z]+\s*=/i', $html) !== 1 && stripos($html, 'javascript:') === false, "CSP: no inline event handlers or javascript: links ($page)");
};
// --- profilo senza transazioni completate (somme nulle) e pagine di impostazione
$profile = $render('users/view', ['id' => app\components\WebApp::encrypt($userId)]);
$csp($profile, 'users/view');
check(str_contains($profile, 'pincodeslider') && str_contains($profile, 'masterseedSlider') && str_contains($profile, 'js-push-btn-modal') && str_contains($profile, 'id="pinNewModal"'),
    'Profile without transactions renders, switches and PIN dialogs present');
check(!str_contains($profile, 'anonymous.png') && str_contains($profile, 'fa-user'), 'Profile shows the user icon, no picture');
foreach (['network/index' => 'network-block-number', 'messages/index' => 'notifications-form'] as $route => $marker) {
    $page = $render($route);
    $csp($page, $route);
    check(str_contains($page, $marker) && !str_contains($page, 'ref-card'), 'Settings page restyled: ' . $route);
}

// --- collegamenti morti tolti: nessuna rotta verso controller rimossi
// SIP-032: rete e token dalle variabili d'ambiente, niente pagine di gestione
foreach (['spawn/index', 'mailbox/inbox', 'settings/nodes/update', 'settings/blockchains/index', 'settings/tokens/index', 'settings/index', 'nodes/update',
    'smartcontracts/index', 'blockchains/index', 'standard-blockchain-values/index', 'standard-smart-contract-values/index'] as $deadRoute) {
    try { $app->createController($deadRoute) === false ? check(true, 'Removed route: ' . $deadRoute) : check(false, 'Removed route: ' . $deadRoute); }
    catch (yii\base\InvalidRouteException $e) { check(true, 'Removed route: ' . $deadRoute); }
}
check(!method_exists(app\controllers\WalletController::class, 'actionRescan'), 'Removed action: wallet/rescan (blockchain reset)');
$network = $render('network/index');
check(str_contains($network, 'data-token-address') && !str_contains($network, 'http://besu'), 'Network info shows chain id and token contract, never the internal RPC URL');
check(str_contains($profile, 'pin-seed-numpad') && !str_contains($profile, 'masterSeedPassword') && str_contains($profile, "'crypted_pin': storedPin.pin")
    && preg_match('~id="masterSeedModal"[^>]*>\s*<div class="modal-dialog modal-fullscreen">~', $profile) === 1, 'Master seed asks the PIN on the full-screen keypad, no hidden wallet password');
foreach (['pinNewModal', 'pinVerifyModal', 'pinRemoveModal'] as $pinModal) {
    check(preg_match('~id="' . $pinModal . '"[^>]*>\s*<div class="modal-dialog modal-fullscreen">~', $profile) === 1, 'Full-screen PIN dialog: ' . $pinModal);
}
check(str_contains($profile, "getOrCreateInstance(document.getElementById('pinNewModal'), {backdrop: 'static', keyboard: false}).show()"), 'PIN dialog opened with Bootstrap 5 show()');

// --- procedura guidata (layout dedicato, quattro passi senza il vecchio widget Bootstrap 3)
$wizard = $render('wizard/index');
$csp($wizard, 'wizard/index');
check(substr_count($wizard, 'data-wizard-step=') === 4 && str_contains($wizard, 'id="seed-submit"') && str_contains($wizard, 'id="form-logout"')
    && !str_contains($wizard, 'glyphicon') && !str_contains($wizard, 'wizardwidget'), 'Wizard: four steps, new keys and logout, no legacy widget');
check(!str_contains($wizard, '<b>Ui</b>'), 'Wizard greeting encodes the user name');

// --- pagine del wallet: transazione con dati malevoli (memo dalla chain), sempre codificati
$evil = '<img src=x onerror=alert(1)>';
$db->createCommand()->insert('transactions', ['id_user' => $userId, 'type' => 'token', 'status' => 'complete',
    'token_price' => 12.34, 'token_received' => 12.34, 'invoice_timestamp' => time(), 'expiration_timestamp' => time() + 900,
    'from_address' => '0x' . str_repeat('ab', 20), 'to_address' => $tts['holder'], 'blocknumber' => '0x10', 'txhash' => '0x' . str_repeat('cd', 32), 'message' => $evil])->execute();
$txId = (int) $db->getLastInsertID();
// dettagli dalla ricevuta: hash validato, solo transazioni dell'utente, nessun aggiornamento senza Transfer del token
// solo POST: CSRF verificato dal framework, qui spento per chiamare l'azione direttamente
$details = static function (string $hash, string $method = 'POST') use ($app) {
    $app->response->clear();
    $_SERVER['REQUEST_METHOD'] = $method;
    $app->request->enableCsrfValidation = false;
    try { return $app->runAction('transactions/get-transaction-details', ['txhash' => $hash]); } catch (Throwable $e) { return get_class($e); }
    finally { $_SERVER['REQUEST_METHOD'] = 'GET'; $app->request->enableCsrfValidation = true; }
};
check($details('0x' . str_repeat('cd', 32), 'GET') === yii\web\MethodNotAllowedHttpException::class, 'Transaction details: status check is POST only');
check($details('0x' . str_repeat('cd', 32)) === ['success' => false, 'status' => 'complete']
    && $db->createCommand('SELECT status FROM transactions WHERE id=:id', [':id' => $txId])->queryScalar() === 'complete', 'Transaction details: own transaction not on chain, nothing changed');
check($details('0x12') === yii\web\BadRequestHttpException::class && $details('0x' . str_repeat('ef', 32)) === yii\web\NotFoundHttpException::class,
    'Transaction details: malformed hash 400, unknown or foreign transaction 404');
$wallet = $render('wallet/index');
$csp($wallet, 'wallet/index');
check(str_contains($wallet, 'wallet-hero') && str_contains($wallet, 'wallet-actions') && str_contains($wallet, 'class="wallet-tx wallet-tx-in"'), 'Wallet: balance card, quick actions, incoming transaction row');
check(preg_match('~id="pinRequestModal"[^>]*>\s*<div class="modal-dialog modal-fullscreen">~', $wallet) === 1
    && !preg_match('~id="pinRequestModal"[\s\S]*?btn-close[\s\S]*?id="pinRequestButton"~', $wallet), 'PIN lock screen is full screen with no way to close it');
check(!str_contains($wallet, $evil) && str_contains($wallet, htmlspecialchars($evil, ENT_QUOTES)), 'Transaction memo encoded in the row');
check(str_contains($wallet, 'href="/transactions/view?id='), 'Transaction row links to the clean detail URL');
check(!str_contains($wallet, 'From: 0x' . str_repeat('ab', 20)) && str_contains($wallet, 'title="0x' . str_repeat('ab', 20) . '"') && str_contains($wallet, 'From: 0xababababab…ababababab'), 'Counterpart address shortened in the row, full in the title');
$send = $render('send/index');
$csp($send, 'send/index');
check(str_contains($send, 'id="send-form"') && str_contains($send, 'id="activate-camera-btn"') && str_contains($send, 'id="sellOrder"') && str_contains($send, 'class="modal fade" id="cameraPopup"'),
    'Send: form, camera button, confirmation and camera dialogs');
check(str_contains($send, 'import QrScanner from "/js/qrcodescanner/') && !str_contains($send, '"./js/'), 'QR scanner loaded from absolute paths');
check(str_contains($send, 'window.applyPaymentRequest = function') && str_contains($send, 'window.applyPaymentRequest(result)'), 'Scanned or pasted payment request filled by the same parser');
check(preg_match('~id="sendPinModal"[^>]*>\s*<div class="modal-dialog modal-fullscreen">~', $send) === 1 && str_contains($send, 'pin-send-numpad')
    && str_contains($send, 'id="sendPinConfirm"') && str_contains($send, 'class="send-pin-missing'), 'Send: full-screen PIN dialog to sign, with the no-PIN hint');
check(str_contains($send, '/bundles/walletkeys/wallet-keys.js') && str_contains($send, '/src/ethjs/ethers-6.17.0.umd.min.js') && str_contains($send, '"prepareURL":"\/send\/prepare"')
    && str_contains($send, '"submitURL":"\/send\/submit"') && str_contains($send, '"unlockURL":"\/wallet\/unlock"') && !str_contains($send, 'generate-transaction')
    && !str_contains($send, 'lightwallet'), 'Send: signs in the browser (prepare, unlock, submit), old send endpoint not used');
// dialogo di conferma: saldo dopo l'invio dalle unità minime del token, nessun costo in Gwei
$balanceUnits = (string) $app->Erc20->tokenBalance($tts['holder']);
check(str_contains($send, 'Balance after the transfer:') && str_contains($send, 'class="balance-after-send"') && !str_contains($send, 'Gwei')
    && !str_contains($send, 'Transaction fee:') && !str_contains($send, 'Asset:'), 'Send dialog: balance after the transfer, no fee in Gwei');
check(str_contains($send, '"balanceUnits":"' . $balanceUnits . '"') && str_contains($send, 'amountUnits(amount) > BigInt(yiiOptions.balanceUnits)'),
    'Send: balance compared in token units (' . $balanceUnits . ')');
check(str_contains($send, '=== String($("#sendform-from").val()).toLowerCase()) error = yiiOptions.selfSendError'), 'Send: own wallet as recipient stopped before the confirmation');
foreach (['sendform-to', 'sendform-amount', 'sendform-memo', 'sendform-from', 'error-summary'] as $id) {
    check(str_contains($send, 'id="' . $id . '"'), 'Send script hook kept: ' . $id);
}
$receive = $render('receive/index');
$csp($receive, 'receive/index');
check(str_contains($receive, '<svg') && !str_contains($receive, '<desc>') && str_contains($receive, 'id="inputcopyWalletAddress"') && str_contains($receive, 'copyonClickAddress')
    && str_contains($receive, htmlspecialchars($tts['holder'])), 'Receive: QR, address and copy button');
$list = $render('transactions/index');
$csp($list, 'transactions/index');
check(str_contains($list, 'table-96') && str_contains($list, 'wallet-tx') && !str_contains($list, $evil), 'Transactions: list with encoded rows');
$detail = $render('transactions/view', ['id' => app\components\WebApp::encrypt($txId)]);
check(!str_contains($detail, 'data-trans-check') && str_contains($detail, '<span class="badge bg-success-lt">Complete</span>') && str_contains($detail, '12.34')
    && !str_contains($detail, $evil) && str_contains($detail, htmlspecialchars($evil, ENT_QUOTES)) && str_contains($detail, '/bundles/transactions/view.js'),
    'Transaction detail: completed shows a status badge, no check button; amount, encoded memo');
$db->createCommand()->update('transactions', ['status' => 'new'], ['id' => $txId])->execute();
$detail = $render('transactions/view', ['id' => app\components\WebApp::encrypt($txId)]);
check(str_contains($detail, 'data-trans-check="/transactions/get-transaction-details?txhash=0x' . str_repeat('cd', 32) . '"') && str_contains($detail, '>Pending</span>')
    && !str_contains($detail, 'onclick'), 'Transaction detail: pending shows the check button, bound by the bundle');
$csp($detail, 'transactions/view');
$db->createCommand()->delete('transactions', ['id' => $txId])->execute();

// --- SIP-047: "Certifica un documento", solo con BlockCert configurato; script dal bundle, opzioni in un attributo
check(!str_contains($wallet, 'href="/certify/index"'), 'Certify: no menu entry while BlockCert is not configured');
try { $render('certify/index'); check(false, 'Certify: page off without configuration'); } catch (yii\web\NotFoundHttpException $e) { check(true, 'Certify: page off without configuration (404)'); }
$blockcertToken = sys_get_temp_dir() . '/ui-blockcert-' . bin2hex(random_bytes(4));
file_put_contents($blockcertToken, str_repeat('t', 48));
putenv('BLOCKCERT_URL=https://blockcert.example');
putenv('BLOCKCERT_REGISTRY_ADDRESS=0x' . str_repeat('Ab', 20));
putenv('BLOCKCERT_SERVICE_TOKEN_FILE=' . $blockcertToken);
$certify = $render('certify/index');
$csp($certify, 'certify/index');
check(str_contains($certify, 'href="/certify/index"') && str_contains($certify, 'id="certify-file"') && str_contains($certify, 'id="certify-title"')
    && str_contains($certify, 'id="certify-hash"') && str_contains($certify, 'href="https://blockcert.example/certifications"'),
    'Certify: menu entry, file, title, fingerprint, link to the certifications on BlockCert');
check(str_contains($certify, '/bundles/certify/certify.js') && str_contains($certify, '/bundles/walletkeys/wallet-keys.js')
    && preg_match('~id="certifyPinModal"[^>]*>\s*<div class="modal-dialog modal-fullscreen">~', $certify) === 1 && str_contains($certify, 'class="certify-pin-missing'),
    'Certify: bundle script, signing library, full-screen PIN dialog with the no-PIN hint');
preg_match('/data-options="([^"]*)"/', $certify, $options);
$options = json_decode(html_entity_decode($options[1] ?? '', ENT_QUOTES), true);
check(is_array($options) && $options['requestURL'] === '/certify/request' && $options['submitURL'] === '/certify/submit' && $options['loginURL'] === '/certify/login'
    && $options['domain'] === 'blockcert.example' && $options['registry'] === '0x' . str_repeat('ab', 20) && $options['chainId'] === (string) $tts['chainId'],
    'Certify: page options (endpoints, BlockCert domain, registry, chain)');
check(!str_contains($certify, str_repeat('t', 48)), 'Certify: wallet credential never in the page');
check(!str_contains($certify, 'data-certification='), 'Certify: no last-certification card before the first certification');
// SIP-047 passo W3: ultima certificazione con stato, nuovo tentativo o controllo, verifica pubblica
$lastTx = '0x' . str_repeat('9a', 32);
$db->createCommand()->insert('certification', ['id_user' => $userId, 'request_id' => 12, 'title' => '<i>Verbale</i>', 'document_hash' => str_repeat('ef', 32),
    'tx_hash' => $lastTx, 'status' => 'sent', 'created_at' => time(), 'updated_at' => time()])->execute();
$lastId = (int) $db->getLastInsertID();
$certify = $render('certify/index');
$csp($certify, 'certify/index (last certification)');
check(str_contains($certify, 'data-certification="' . $lastId . '"') && str_contains($certify, 'Last certification') && str_contains($certify, 'data-certify-retry="' . $lastId . '"') && !str_contains($certify, 'data-certify-check=')
    && str_contains($certify, 'not yet recorded in BlockCert') && str_contains($certify, $lastTx) && !str_contains($certify, '<i>Verbale</i>')
    && str_contains($certify, '&lt;i&gt;Verbale&lt;/i&gt;'), 'Certify: hash not recorded in BlockCert, retry button, encoded title');
check(str_contains($certify, 'href="https://blockcert.example/verify?chain=eip155%3A' . $tts['chainId'] . '&amp;tx=' . $lastTx . '"'), 'Certify: link to the public verification of the transaction');
$db->createCommand()->update('certification', ['status' => 'registered'], ['id' => $lastId])->execute();
$certify = $render('certify/index');
check(str_contains($certify, 'data-certify-check="' . $lastId . '"') && !str_contains($certify, 'data-certify-retry=') && str_contains($certify, 'Recorded in BlockCert'),
    'Certify: recorded in BlockCert, check-status button');
// SIP-047 passo W4: stato salvato, attestato PDF per le confermate, elenco "Le mie certificazioni"
check(str_contains($certify, 'href="/certify/list"') && str_contains($certify, 'My certifications (1)'), 'Certify: link to all my certifications, with the count');
$db->createCommand()->update('certification', ['status' => 'confirmed'], ['id' => $lastId])->execute();
$certify = $render('certify/index');
check(str_contains($certify, 'data-certify-attestation="' . $lastId . '"') && !str_contains($certify, 'data-certify-check=') && str_contains($certify, '>Certified<'),
    'Certify: confirmed status kept after reload, attestation download');
preg_match('/data-options="([^"]*)"/', $certify, $options);
$options = json_decode(html_entity_decode($options[1] ?? '', ENT_QUOTES), true);
check($options['attestationURL'] === '/certify/attestation' && $options['attestationModule'] === '/bundles/certify/attestation-pdf.js'
    && $options['pdfLibModule'] === '/bundles/certify/vendor/pdf-lib.esm.min.js' && $options['qrModule'] === '/bundles/certify/vendor/uqr.js',
    'Certify: attestation endpoint and same-origin PDF modules');
foreach (['attestation-pdf.js', 'vendor/pdf-lib.esm.min.js', 'vendor/uqr.js', 'blockcert-icon-96.png', 'vendor/pdf-lib.LICENSE.md', 'vendor/uqr.LICENSE'] as $file) {
    check(is_file(Yii::getAlias('@webroot/bundles/certify/' . $file)), 'Certify: bundle file ' . $file);
}
$db->createCommand()->insert('certification', ['id_user' => $userId, 'request_id' => 13, 'title' => 'Secondo <b>documento</b>', 'document_hash' => str_repeat('01', 32),
    'tx_hash' => '0x' . str_repeat('8b', 32), 'status' => 'failed', 'created_at' => time() + 1, 'updated_at' => time() + 1])->execute();
$newerId = (int) $db->getLastInsertID();
$list = $render('certify/list');
$csp($list, 'certify/list');
check(strpos($list, 'data-certification="' . $newerId . '"') < strpos($list, 'data-certification="' . $lastId . '"')
    && str_contains($list, 'Secondo &lt;b&gt;documento&lt;/b&gt;') && !str_contains($list, '<b>documento</b>'), 'Certify list: newest first, encoded titles');
check(str_contains($list, 'Not certified: the transaction failed') && str_contains($list, 'data-certify-attestation="' . $lastId . '"')
    && !str_contains($list, 'data-certify-attestation="' . $newerId . '"') && str_contains($list, '/bundles/certify/certify.js') && str_contains($list, 'id="certifyPinModal"'),
    'Certify list: status of each certification, attestation only when confirmed, same script and PIN dialog');
$db->createCommand()->delete('certification', ['id_user' => $userId])->execute();
$empty = $render('certify/list');
check(str_contains($empty, 'No certifications yet.') && !str_contains($render('certify/index'), 'href="/certify/list"'), 'Certify list: empty list; no link before the first certification');
$db->createCommand()->delete('certification', ['id_user' => $userId])->execute();
unlink($blockcertToken);
putenv('BLOCKCERT_URL');
putenv('BLOCKCERT_REGISTRY_ADDRESS');
putenv('BLOCKCERT_SERVICE_TOKEN_FILE');

// --- pagina di accesso comune alle app Napay: catena animata, marchio, supporter
$app->user->setIdentity(null);
$login = $render('site/login');
$csp($login, 'site/login');
check(str_contains($login, 'class="wallet-auth auth auth--wallet"') && str_contains($login, '<canvas class="auth-chain" aria-hidden="true">')
    && str_contains($login, '/bundles/auth/auth.css') && str_contains($login, '/bundles/auth/auth-chain.js'), 'Login: shared auth layout with animated chain');
check(str_contains($login, 'na<span>pay</span><small>Wallet</small>') && str_contains($login, 'id="login-form"') && str_contains($login, 'class="auth-submit"')
    && str_contains($login, 'napoli-blockchain.png') && str_contains($login, 'parthenope.jpg') && !str_contains($login, 'wallet-brand'), 'Login: wordmark, form, supporters, old header gone');

foreach (['mp_wallets' => 'id_user', 'mp_users' => 'id'] as $table => $column) {
    $db->createCommand()->delete($table, [$column => $userId])->execute();
}
echo "PASS $checks UI layout checks\n";
