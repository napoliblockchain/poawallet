// Dialogo di conferma dell'invio (views/send/send_js.php): importo in unità minime e saldo dopo l'invio.
// Le funzioni sono quelle della pagina, estratte dal sorgente ed eseguite con la stessa build di ethers.
'use strict';
const { readFileSync } = require('node:fs');
const vm = require('node:vm');

const root = process.env.NAPAY_TEST_APP_ROOT || require('node:path').resolve(__dirname, '../..');
let checks = 0;
function check(condition, label) {
    if (!condition) throw new Error('FAIL: ' + label);
    checks++;
}
const source = readFileSync(`${root}/views/send/send_js.php`, 'utf8');
const pick = (name) => {
    const match = source.match(new RegExp(`\\n    function ${name}\\(amount\\) \\{[\\s\\S]*?\\n    \\}\\n`));
    if (!match) throw new Error('FAIL: function not found in send_js.php: ' + name);
    return match[0];
};
const ctx = { yiiOptions: {}, Intl };
ctx.window = ctx;
vm.createContext(ctx);
vm.runInContext(readFileSync(`${root}/web/src/ethjs/ethers-6.17.0.umd.min.js`, 'utf8'), ctx);
vm.runInContext(pick('amountUnits') + pick('balanceAfter') + 'this.amountUnits = amountUnits; this.balanceAfter = balanceAfter;', ctx);

// caso reale: 999.901 TTS (2 decimali) = 99.990.100 unità; prima veniva mostrato "99.99 M"
ctx.yiiOptions = { poaDecimals: 2, balanceUnits: '99990100', locale: 'en-US' };
check(ctx.amountUnits('999901') === 99990100n && ctx.amountUnits(' 0.01 ') === 1n, 'Amount converted to token units');
check(ctx.amountUnits('999901') <= BigInt(ctx.yiiOptions.balanceUnits) && ctx.amountUnits('999901.01') > BigInt(ctx.yiiOptions.balanceUnits),
    'Whole balance allowed, one unit more is higher than the balance');
check(ctx.balanceAfter('999901') === '0', 'Whole balance sent: 0 left');
check(ctx.balanceAfter('1.5') === '999,899.5' && ctx.balanceAfter('0.01') === '999,900.99', 'Balance after the transfer in TTS, English format');
ctx.yiiOptions.locale = 'it_IT';
check(ctx.balanceAfter('1.5') === '999.899,5', 'Italian number format (locale with underscore)');
ctx.yiiOptions = { poaDecimals: 18, balanceUnits: '1000000000000000000', locale: 'en-US' };
check(ctx.balanceAfter('0.25') === '0.75' && ctx.amountUnits('1') === 1000000000000000000n, 'Token with 18 decimals');

console.log('PASS ' + checks + ' send dialog checks');
