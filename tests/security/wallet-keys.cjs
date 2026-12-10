// SIP-045 passo D: chiavi del wallet nel browser (web/bundles/walletkeys/wallet-keys.js), offline.
// File caricati come nella pagina (WalletKeysAsset): seed BIP44, keystore, conversione del formato vecchio,
// controllo della transazione preparata dal server, firma. Il vettore fisso è verificato anche dal test PHP.
'use strict';
const { readFileSync } = require('node:fs');
const vm = require('node:vm');

const root = process.env.NAPAY_TEST_APP_ROOT || require('node:path').resolve(__dirname, '../..');
let checks = 0;
function check(condition, label) {
    if (!condition) throw new Error('FAIL: ' + label);
    checks++;
}
function throws(fn) {
    try { fn(); } catch (e) { return e.message || true; }
    return false;
}
const ctx = { console, btoa, atob, crypto: globalThis.crypto, setTimeout, clearTimeout, TextEncoder, TextDecoder };
ctx.window = ctx;
ctx.self = ctx;
vm.createContext(ctx);
for (const file of ['web/src/ethjs/ethers-6.17.0.umd.min.js', 'web/src/ethjs/aes.js', 'web/src/ethjs/aes-json-format.js', 'web/bundles/walletkeys/wallet-keys.js']) {
    vm.runInContext(readFileSync(`${root}/${file}`, 'utf8'), ctx, { filename: file });
}
const { ethers, WalletKeys, CryptoJS, CryptoJSAesJson } = ctx;

// --- seed
const vector = 'abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon about';
check(WalletKeys.PATH === "m/44'/60'/0'/0/0", 'BIP44 path, same as MetaMask');
check(WalletKeys.fromSeed('  Abandon abandon ABANDON abandon abandon abandon abandon abandon abandon abandon abandon  about ').address
    === '0x9858EfFD232B4033E47d90003D41EC34EcaEda94', 'Seed normalised (spaces, case) and derived on BIP44');
const fresh = WalletKeys.newSeed();
check(fresh.split(' ').length === 12 && WalletKeys.isValidSeed(fresh) && WalletKeys.newSeed() !== fresh, 'New 12-word seed from browser entropy');
check(WalletKeys.isValidSeed(ethers.Mnemonic.fromEntropy(ethers.randomBytes(32)).phrase), '24-word seed accepted');
for (const bad of [vector.replace(/about$/, 'abandon'), vector.replace(/ about$/, ''), ethers.Mnemonic.fromEntropy(ethers.randomBytes(20)).phrase, '', null]) {
    check(!WalletKeys.isValidSeed(bad), 'Invalid seed rejected: ' + String(bad).split(' ').length + ' words');
}

// --- keystore: chiave e seed cifrati con la password del wallet; nessun segreto in chiaro
const password = 'Zx'.repeat(32);
const wallet = WalletKeys.fromSeed(fresh);
const record = { id: wallet.address, id_user: 'enc-user', prv_pas: 'v2.wrapped', keystore: WalletKeys.lock(wallet, password, true) };
check(!record.keystore.includes(wallet.privateKey.slice(2)) && !record.keystore.includes(fresh.split(' ')[0] + ' '), 'Keystore holds no plaintext key or seed');
const opened = WalletKeys.open(record, password);
check(opened.wallet.address === wallet.address && opened.seed === fresh && opened.upgraded === null, 'Keystore opened: same key, seed recovered, nothing to convert');
check(throws(() => WalletKeys.open(record, password + 'x')), 'Wrong password: keystore stays closed');
check(WalletKeys.open({ ...record, keystore: WalletKeys.lock(wallet, password, false) }, password).seed === null, 'Keystore without seed: key only');
check(throws(() => WalletKeys.open({ ...record, id: '0x' + '11'.repeat(20) }, password)) === 'wallet_mismatch', 'Keystore of another address rejected');
check(throws(() => WalletKeys.open(record, '')) === 'wallet_locked' && throws(() => WalletKeys.open(null, password)) === 'wallet_locked', 'No password or record: locked');

// --- formato vecchio (prv_php CryptoJS da lightwallet): convertito, seed separato non toccato
const legacyKey = wallet.privateKey.slice(2);
const legacy = { id: wallet.address, id_user: 'enc-user', prv_pas: 'v2.wrapped',
    prv_php: CryptoJS.AES.encrypt(JSON.stringify(legacyKey), password, { format: CryptoJSAesJson }).toString() };
const converted = WalletKeys.open(legacy, password);
check(converted.wallet.address === wallet.address && converted.seed === null, 'Old key format opened');
check(converted.upgraded && converted.upgraded.keystore && !('prv_php' in converted.upgraded) && converted.upgraded.prv_pas === 'v2.wrapped'
    && converted.upgraded.id_user === 'enc-user' && WalletKeys.open(converted.upgraded, password).wallet.address === wallet.address,
    'Old key converted to a keystore record, old field dropped, other fields kept');
const short = new ethers.Wallet('0x00' + 'ab'.repeat(31));
const shortRecord = { id: short.address, prv_php: CryptoJS.AES.encrypt(JSON.stringify('ab'.repeat(31)), password, { format: CryptoJSAesJson }).toString() };
check(WalletKeys.open(shortRecord, password).wallet.address === short.address, 'Old key without leading zeros padded to 32 bytes');
check(throws(() => WalletKeys.open({ ...legacy, id: '0x' + '22'.repeat(20) }, password)) === 'wallet_mismatch', 'Old key of another address rejected');

// --- transazione preparata dal server: firmata solo se corrisponde alla richiesta dell'utente
const token = '0x' + 'ab'.repeat(20);
const to = '0x' + 'cd'.repeat(20);
const reference = '0123456789abcdef0123456789abcdef';
const transfer = new ethers.Interface(['function transfer(address to, uint256 value)']);
const prepared = { id: 'x', from: wallet.address, chainId: '2118', nonce: '7', gasPrice: '1000', gasLimit: '2100000', to: token, value: '0',
    data: transfer.encodeFunctionData('transfer', [to, 150n]) + reference };
const expected = { from: wallet.address.toLowerCase(), token: token.toUpperCase().replace('0X', '0x'), chainId: '2118', decimals: 2, to, amount: '1.50', memo: 'napay:' + reference };
check(WalletKeys.checkPrepared(prepared, expected) === true, 'Prepared transfer matching the request accepted');
for (const [label, change] of [
    ['other sender', { from: '0x' + '11'.repeat(20) }],
    ['other contract', { to: '0x' + '12'.repeat(20) }],
    ['other chain', { chainId: '1' }],
    ['ether value', { value: '1' }],
    ['other recipient', { data: transfer.encodeFunctionData('transfer', ['0x' + '13'.repeat(20), 150n]) + reference }],
    ['other amount', { data: transfer.encodeFunctionData('transfer', [to, 151n]) + reference }],
    ['reference missing', { data: transfer.encodeFunctionData('transfer', [to, 150n]) }],
    ['other reference', { data: transfer.encodeFunctionData('transfer', [to, 150n]) + 'f'.repeat(32) }],
]) {
    check(throws(() => WalletKeys.checkPrepared({ ...prepared, ...change }, expected)) === 'prepared_mismatch', 'Not signed: ' + label);
}
check(throws(() => WalletKeys.checkPrepared(prepared, { ...expected, amount: '1.505' })) === 'invalid_amount'
    && throws(() => WalletKeys.checkPrepared(prepared, { ...expected, amount: '0' })) === 'invalid_amount', 'Bad amount: not signed');
check(WalletKeys.checkPrepared({ ...prepared, data: transfer.encodeFunctionData('transfer', [to, 150n]) }, { ...expected, memo: 'ciao' }) === true,
    'Plain memo: no reference expected');

// --- firma: solo r, s, v; il mittente si recupera dai campi preparati
const signature = WalletKeys.sign(opened.wallet, prepared);
const tx = ethers.Transaction.from({ type: 0, chainId: 2118n, nonce: 7, gasPrice: 1000n, gasLimit: 2100000n, to: token, value: 0n, data: prepared.data });
tx.signature = ethers.Signature.from(signature);
check(Object.keys(signature).sort().join() === 'r,s,v' && [27, 28].includes(signature.v) && tx.from === wallet.address, 'Signature recovers the wallet address');

// vettore fisso per il test PHP (Erc20::serializeSigned): stessa transazione firmata, stessa serializzazione
const fixed = new ethers.Wallet('0x' + '4c'.repeat(32));
const fixedPrepared = { ...prepared, data: transfer.encodeFunctionData('transfer', [to, 150n]) + reference };
const fixedSig = WalletKeys.sign(fixed, fixedPrepared);
const fixedTx = ethers.Transaction.from({ type: 0, chainId: 2118n, nonce: 7, gasPrice: 1000n, gasLimit: 2100000n, to: token, value: 0n, data: fixedPrepared.data });
fixedTx.signature = ethers.Signature.from(fixedSig);
const VECTOR = {
    address: '0xdB00079cad3e665853Bf766eFe26F4C38cdbdCDA',
    r: '0x6c2ac59a7a7e054604592ad1014a3d68f69e21b0eac8bc504c9cb97371ab486b',
    s: '0x66641480d5548efed6ff2d8d862c20170fd4315c125c91e0b2b628a0d4b05065',
    v: 28,
};
check(fixed.address === VECTOR.address && fixedSig.r === VECTOR.r && fixedSig.s === VECTOR.s && fixedSig.v === VECTOR.v
    && fixedTx.from === VECTOR.address, 'Fixed vector: deterministic signature, same values checked by the PHP test');

// --- SIP-047: messaggio di accesso a BlockCert, controllato prima della firma
const NOW = Date.parse('2026-12-10T10:01:00Z');
const signInExpected = { domain: 'blockcert.napoliblockchain.it', uri: 'https://blockcert.napoliblockchain.it', address: wallet.address.toLowerCase(), chainId: 2118 };
const signInLines = (over = {}) => {
    const f = { domain: signInExpected.domain, address: wallet.address, statement: 'Accedi a BlockCert. Questa richiesta non invia una transazione e non costa gas.',
        uri: signInExpected.uri, version: '1', chainId: '2118', nonce: 'a1'.repeat(52), issued: '2026-12-10T10:00:00.000Z', expires: '2026-12-10T10:05:00.000Z', ...over };
    return [`${f.domain} wants you to sign in with your Ethereum account:`, f.address, '', f.statement, '', `URI: ${f.uri}`, `Version: ${f.version}`,
        `Chain ID: ${f.chainId}`, `Nonce: ${f.nonce}`, `Issued At: ${f.issued}`, `Expiration Time: ${f.expires}`];
};
const signIn = (over) => signInLines(over).join('\n');
check(WalletKeys.checkSignIn(signIn(), signInExpected, NOW) === true, 'BlockCert sign-in message for this wallet accepted');
for (const [label, message] of [
    ['phishing domain', signIn({ domain: 'blockcert.example' })],
    ['other address', signIn({ address: '0x' + '11'.repeat(20) })],
    ['other URI', signIn({ uri: 'https://evil.example' })],
    ['other chain', signIn({ chainId: '1' })],
    ['other version', signIn({ version: '2' })],
    ['expired', signIn({ expires: '2026-12-10T10:00:30.000Z' })],
    ['expiry too far', signIn({ expires: '2026-12-11T10:00:00.000Z' })],
    ['no expiry', signInLines().slice(0, 10).join('\n')],
    ['issued in the future', signIn({ issued: '2026-12-10T11:00:00.000Z' })],
    ['bad nonce', signIn({ nonce: 'x y' })],
    ['extra resources field', [...signInLines(), 'Resources:', '- https://evil.example/approve'].join('\n')],
    ['statement hiding a second field', signIn({ statement: 'Hi\nURI: https://evil.example' })],
    ['carriage returns', signIn().replace(/\n/g, '\r\n')],
    ['empty statement', signIn({ statement: '' })],
]) {
    check(throws(() => WalletKeys.checkSignIn(message, signInExpected, NOW)) === 'signin_mismatch', 'Sign-in not signed: ' + label);
}
const signInSignature = WalletKeys.signMessage(opened.wallet, signIn());
check(/^0x[0-9a-f]{130}$/.test(signInSignature) && ethers.verifyMessage(signIn(), signInSignature) === wallet.address,
    'Sign-in signature (EIP-191) recovers the wallet address');

// --- SIP-047: certify(impronta) sul registro BlockCert, controllata prima della firma
const registry = '0x' + 'ab'.repeat(20);
const docHash = 'ef'.repeat(32);
const certify = new ethers.Interface(['function certify(bytes32 documentHash)']);
const certPrepared = { id: 'c', from: wallet.address.toLowerCase(), chainId: '2118', nonce: '8', gasPrice: '1000', gasLimit: '100000', to: registry,
    value: '0', data: certify.encodeFunctionData('certify', ['0x' + docHash]) };
const certExpected = { from: wallet.address, registry: registry.toUpperCase().replace('0X', '0x'), chainId: '2118', hash: docHash };
check(WalletKeys.checkCertify(certPrepared, certExpected) === true, 'Certify: transaction matching the selector of the contract ABI accepted');
for (const [label, change] of [
    ['other sender', { from: '0x' + '11'.repeat(20) }],
    ['other registry', { to: '0x' + '12'.repeat(20) }],
    ['other chain', { chainId: '1' }],
    ['ether value', { value: '1' }],
    ['other document', { data: certify.encodeFunctionData('certify', ['0x' + 'aa'.repeat(32)]) }],
    ['other function', { data: transfer.encodeFunctionData('transfer', [to, 150n]) }],
    ['extra data', { data: certPrepared.data + '00' }],
]) {
    check(throws(() => WalletKeys.checkCertify({ ...certPrepared, ...change }, certExpected)) === 'prepared_mismatch', 'Certify not signed: ' + label);
}
check(throws(() => WalletKeys.checkCertify(certPrepared, { ...certExpected, hash: docHash.toUpperCase() })) === 'invalid_hash'
    && throws(() => WalletKeys.checkCertify(certPrepared, { ...certExpected, hash: '' })) === 'invalid_hash', 'Certify: malformed local hash, not signed');
const certSig = WalletKeys.sign(opened.wallet, certPrepared);
const certTx = ethers.Transaction.from({ type: 0, chainId: 2118n, nonce: 8, gasPrice: 1000n, gasLimit: 100000n, to: registry, value: 0n, data: certPrepared.data });
certTx.signature = ethers.Signature.from(certSig);
check(certTx.from === wallet.address, 'Certify signature recovers the wallet address');

console.log('PASS ' + checks + ' wallet keys checks');
