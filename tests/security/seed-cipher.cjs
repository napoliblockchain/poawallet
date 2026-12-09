// SIP-045 step B: seed encrypted in the browser with the wallet password, same CryptoJS JSON format as the private key.
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const root = process.env.NAPAY_TEST_APP_ROOT || path.resolve(__dirname, '../..');
const context = {};
vm.createContext(context);
for (const file of ['web/src/ethjs/aes.js', 'web/src/ethjs/aes-json-format.js']) {
  vm.runInContext(fs.readFileSync(path.join(root, file), 'utf8'), context, { filename: file });
}
let checks = 0;
const check = (ok, label) => { if (!ok) throw new Error('FAIL: ' + label); checks++; };
const run = (code, vars) => vm.runInContext(code, Object.assign(context, vars));

const seed = 'canary ' + require('crypto').randomBytes(8).toString('hex') + ' words of the synthetic seed';
const password = require('crypto').randomBytes(32).toString('hex');
const local = run('CryptoJS.AES.encrypt(seed, password, {format: CryptoJSAesJson}).toString()', { seed, password });
const parsed = JSON.parse(local);
check(typeof parsed.ct === 'string' && /^[0-9a-f]{32}$/.test(parsed.iv) && /^[0-9a-f]{16}$/.test(parsed.s), 'JSON format with ciphertext, IV and salt');
check(!local.includes('canary') && !local.includes(password), 'stored value contains neither seed nor password');
const again = run('CryptoJS.AES.encrypt(seed, password, {format: CryptoJSAesJson}).toString()', { seed, password });
check(again !== local, 'random salt: the same seed encrypts differently each time');
const plain = run('CryptoJS.AES.decrypt(local, password, {format: CryptoJSAesJson}).toString(CryptoJS.enc.Utf8)', { local, password });
check(plain === seed, 'the wallet password decrypts the seed');
let wrong = '';
try {
  wrong = run('CryptoJS.AES.decrypt(local, other, {format: CryptoJSAesJson}).toString(CryptoJS.enc.Utf8)', { local, other: password.replace(/^./, c => (c === 'a' ? 'b' : 'a')) });
} catch (e) {
  wrong = '';
}
check(wrong !== seed, 'a different password does not return the seed');
console.log(`PASS ${checks} seed cipher checks`);
