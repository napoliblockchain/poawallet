<?php
// SIP-045 passo D, offline: il server prepara i dati di transfer e ricompone la transazione firmata nel browser.
// Vettore fisso firmato con ethers nel test tests/security/wallet-keys.cjs: la serializzazione deve coincidere.
error_reporting(E_ALL);
set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});
$root = getenv('NAPAY_TEST_APP_ROOT') ?: dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require $root . '/vendor/yiisoft/yii2/Yii.php';
Yii::setAlias('@app', $root);

use app\components\Erc20;

$checks = 0;
function check($condition, $label) {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    $checks++;
}
function rejects(callable $fn): bool {
    try { $fn(); } catch (InvalidArgumentException $e) { return true; }
    return false;
}

// --- importo in unità del token ---
foreach ([['1.50', 2, '150'], ['1.5', 2, '150'], ['0.01', 2, '1'], ['12', 2, '1200'], ['007.10', 2, '710'], ['0', 2, '0'], ['0.00', 2, '0'],
    ['5', 0, '5'], ['123456789012345678901234567890', 18, '123456789012345678901234567890' . str_repeat('0', 18)], [' 2.5 ', 2, '250']] as [$in, $dec, $out]) {
    check(Erc20::amountUnits($in, $dec) === $out, "amountUnits($in, $dec) = $out");
}
foreach (['1.505', '-1', '1e3', '0x10', '1,5', '.5', '5.', '', 'abc', '1.5.1', str_repeat('9', 31)] as $bad) {
    check(Erc20::amountUnits($bad, 2) === null, 'amountUnits rejects ' . json_encode($bad));
}
check(Erc20::amountUnits(150, 2) === null && Erc20::amountUnits(['1'], 2) === null && Erc20::amountUnits('1.5', 0) === null
    && Erc20::amountUnits('1', -1) === null, 'amountUnits: only strings, decimals in range');

// --- dati di transfer: come ethers encodeFunctionData('transfer') + riferimento napay ---
$token = '0x' . str_repeat('ab', 20);
$to = '0x' . str_repeat('cd', 20);
$reference = '0123456789abcdef0123456789abcdef';
$plain = '0xa9059cbb' . str_repeat('0', 24) . str_repeat('cd', 20) . str_pad('96', 64, '0', STR_PAD_LEFT);
check(Erc20::transferData($to, '150', null) === $plain, 'transferData: transfer(to, 150)');
check(Erc20::transferData('0x' . strtoupper(substr($to, 2)), '150', $reference) === $plain . $reference,
    'transferData: checksum case ignored, napay reference appended');
check(rejects(fn() => Erc20::transferData('0x1234', '1', null)) && rejects(fn() => Erc20::transferData($to, '-1', null))
    && rejects(fn() => Erc20::transferData($to, '1.5', null)) && rejects(fn() => Erc20::transferData($to, '1', 'zz')), 'transferData: bad input rejected');

// --- firma del browser: v 27/28, r e s a 32 byte, s nella metà bassa ---
$halfN = '0x7fffffffffffffffffffffffffffffff5d576e7357a4501ddfe92f46681b20a0';
$overHalf = '0x7fffffffffffffffffffffffffffffff5d576e7357a4501ddfe92f46681b20a1';
check(Erc20::validSignaturePart($halfN, true) && !Erc20::validSignaturePart($overHalf, true) && Erc20::validSignaturePart($overHalf),
    'Signature s above half the curve order rejected (EIP-2), r accepted');
foreach (['0x' . str_repeat('0', 64), '0x' . str_repeat('1', 63), str_repeat('1', 64), '0x' . str_repeat('g', 64), null, 12] as $bad) {
    check(!Erc20::validSignaturePart($bad), 'Signature part rejected: ' . json_encode($bad));
}

// --- vettore fisso: stessi campi preparati, stessa firma, stessa transazione serializzata di ethers ---
$fields = ['nonce' => '7', 'gasPrice' => '1000', 'gas' => '2100000', 'to' => $token, 'value' => '0', 'data' => $plain . $reference];
$r = '0x6c2ac59a7a7e054604592ad1014a3d68f69e21b0eac8bc504c9cb97371ab486b';
$s = '0x66641480d5548efed6ff2d8d862c20170fd4315c125c91e0b2b628a0d4b05065';
$raw = 'f8b9078203e883200b2094abababababababababababababababababababab80b854a9059cbb000000000000000000000000cdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcd00000000000000000000000000000000000000000000000000000000000000960123456789abcdef0123456789abcdef8210b0a06c2ac59a7a7e054604592ad1014a3d68f69e21b0eac8bc504c9cb97371ab486ba066641480d5548efed6ff2d8d862c20170fd4315c125c91e0b2b628a0d4b05065';
check(Erc20::serializeSigned($fields, 2118, 28, $r, $s) === $raw, 'serializeSigned equals the transaction signed by ethers in the browser');
// la stessa transazione firmata sul server con la chiave del vettore: stesso hash da firmare e stessi byte
$signedHere = (new kornrunner\Ethereum\Transaction('07', '03e8', '200b20', substr($token, 2), '', substr($fields['data'], 2)))
    ->getRaw(str_repeat('4c', 32), 2118);
check($signedHere === $raw, 'Same bytes as the server-side signer (kornrunner)');
$hash = Erc20::signingHash($fields, 2118);
check(preg_match('/^[0-9a-f]{64}$/', $hash) === 1 && $hash !== Erc20::signingHash($fields, 2119)
    && $hash !== Erc20::signingHash(['nonce' => '8'] + $fields, 2118), 'signingHash: EIP-155, bound to chain and nonce');
check(Erc20::serializeSigned($fields, 2118, 27, $r, $s) !== $raw, 'v changes the serialized transaction');
check(rejects(fn() => Erc20::serializeSigned($fields, 2118, 29, $r, $s)) && rejects(fn() => Erc20::serializeSigned($fields, 2118, 28, $r, $overHalf))
    && rejects(fn() => Erc20::serializeSigned($fields, 0, 28, $r, $s)), 'serializeSigned: bad v, high s or chain rejected');

echo 'PASS ' . $checks . " SIP-045 signing checks\n";
