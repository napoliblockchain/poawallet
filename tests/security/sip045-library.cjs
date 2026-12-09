// SIP-045 passo C: prova della libreria del browser (ethers, build UMD inclusa nel wallet), offline.
// Carica i file esattamente come li carica la pagina (script classici in un contesto tipo browser) e verifica:
// file fissato per hash, derivazione BIP44 su vettori noti, validazione dei seed, nuovo formato della chiave
// (Web3 Secret Storage, scrypt) e lettura del formato vecchio (CryptoJS) per la conversione.
'use strict';
const { createHash } = require('node:crypto');
const { readFileSync } = require('node:fs');
const vm = require('node:vm');

const root = process.env.NAPAY_TEST_APP_ROOT || require('node:path').resolve(__dirname, '../..');
const ETHERS = 'web/src/ethjs/ethers-6.17.0.umd.min.js';
const ETHERS_SHA256 = '532950515fd29ae9f7a21ceb2b68100815024d7944c3d5a92246d5b900bd703b';
const BIP44 = "m/44'/60'/0'/0/0";

let checks = 0;
function check(condition, label) {
    if (!condition) throw new Error('FAIL: ' + label);
    checks++;
}
function browser(files) {
    const ctx = { console, btoa, atob, crypto: globalThis.crypto, setTimeout, clearTimeout, TextEncoder, TextDecoder };
    ctx.window = ctx;
    ctx.self = ctx;
    vm.createContext(ctx);
    for (const file of files) vm.runInContext(readFileSync(`${root}/${file}`, 'utf8'), ctx, { filename: file });
    return ctx;
}

// --- file incluso: versione fissata, stesso contenuto verificato sul registro npm (sha512 del pacchetto)
check(createHash('sha256').update(readFileSync(`${root}/${ETHERS}`)).digest('hex') === ETHERS_SHA256, 'ethers UMD pinned by SHA-256');
const { ethers } = browser([ETHERS]);
check(ethers && ethers.version === '6.17.0', 'ethers 6.17.0 loads as a classic browser script');

// --- derivazione standard BIP44 (come MetaMask): vettori pubblici noti
check(ethers.HDNodeWallet.fromPhrase('abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon about', '', BIP44).address
    === '0x9858EfFD232B4033E47d90003D41EC34EcaEda94', 'BIP44 vector: abandon ... about');
check(ethers.HDNodeWallet.fromPhrase('test test test test test test test test test test test junk', '', BIP44).address
    === '0xf39Fd6e51aad88F6F4ce6aB8827279cffFb92266', 'BIP44 vector: test ... junk');

// --- seed: nuovi da 12 parole con entropia del browser; validazione prima del ripristino
const fresh = ethers.Mnemonic.fromEntropy(ethers.randomBytes(16));
check(fresh.phrase.split(' ').length === 12 && ethers.Mnemonic.isValidMnemonic(fresh.phrase), 'New seed: 12 valid words from 128-bit entropy');
check(ethers.Mnemonic.fromEntropy(ethers.randomBytes(16)).phrase !== fresh.phrase, 'New seeds differ');
const valid24 = ethers.Mnemonic.fromEntropy(ethers.randomBytes(32)).phrase;
check(ethers.Mnemonic.isValidMnemonic(valid24), 'Restore: 24-word seed accepted');
for (const [bad, label] of [
    ['abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon', 'bad checksum'],
    ['abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon about', '11 words'],
    ['abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon notaword', 'unknown word'],
    ['', 'empty'],
]) {
    check(!ethers.Mnemonic.isValidMnemonic(bad), 'Restore: rejected seed (' + label + ')');
}

// --- nuovo formato della chiave salvata: Web3 Secret Storage (scrypt). La password del wallet è casuale
// (64 caratteri, circa 380 bit): il costo dello scrypt non deve proteggere una password debole, solo restare
// standard; N = 2^14 per aprire la chiave in fretta anche sul telefono a ogni invio.
const wallet = ethers.HDNodeWallet.fromPhrase(fresh.phrase, '', BIP44);
const password = 'A'.repeat(32) + 'b'.repeat(32);
const started = Date.now();
const keystore = ethers.encryptKeystoreJsonSync({ address: wallet.address, privateKey: wallet.privateKey }, password,
    { scrypt: { N: 1 << 14 } });
const encryptMs = Date.now() - started;
const parsedJson = JSON.parse(keystore);
const parsed = { version: parsedJson.version, crypto: parsedJson.crypto || parsedJson.Crypto };
check(parsed.version === 3 && parsed.crypto.kdf === 'scrypt' && parsed.crypto.kdfparams.n === 16384 && parsed.crypto.cipher === 'aes-128-ctr',
    'New key format: Web3 Secret Storage v3, scrypt N=16384, aes-128-ctr');
check(!keystore.includes(wallet.privateKey.slice(2)) && !keystore.includes(fresh.phrase.split(' ')[0] + ' '), 'New key format holds no plaintext key or seed');
check(ethers.decryptKeystoreJsonSync(keystore, password).privateKey === wallet.privateKey, 'New key format: opened with the wallet password');
let wrong = false;
try { ethers.decryptKeystoreJsonSync(keystore, password + 'x'); } catch (e) { wrong = true; }
check(wrong, 'New key format: wrong password rejected');
check(encryptMs < 5000, 'New key format: encryption time reasonable (' + encryptMs + ' ms in node)');

// --- formato vecchio (CryptoJS, come lo salvano oggi procedura guidata e ripristino): letto per la conversione.
// La chiave esportata da lightwallet può avere meno di 64 cifre (zeri iniziali persi): va riportata a 32 byte.
const legacy = browser(['web/src/ethjs/aes.js', 'web/src/ethjs/aes-json-format.js']);
const legacySave = (value) => legacy.CryptoJS.AES.encrypt(value, password, { format: legacy.CryptoJSAesJson }).toString();
const legacyOpen = (stored) => legacy.CryptoJS.AES.decrypt(stored, password, { format: legacy.CryptoJSAesJson }).toString(legacy.CryptoJS.enc.Utf8);
const toPrivateKey = (hex) => ethers.zeroPadValue('0x' + hex.replace(/^0x/, ''), 32);
const prvPhp = legacySave(JSON.stringify(wallet.privateKey.slice(2)));
check(new ethers.Wallet(toPrivateKey(JSON.parse(legacyOpen(prvPhp)))).address === wallet.address, 'Old key format (prv_php) opened and converted');
const shortKey = '00ab' + wallet.privateKey.slice(6);
check(toPrivateKey(shortKey.slice(2)) === '0x' + shortKey && new ethers.Wallet(toPrivateKey(shortKey.slice(2))).privateKey === '0x' + shortKey,
    'Old key without leading zeros padded to 32 bytes');
const seedLocal = legacySave(fresh.phrase);
check(ethers.HDNodeWallet.fromPhrase(legacyOpen(seedLocal), '', BIP44).address === wallet.address, 'Old seed format (seed_local) opened and derived on BIP44');

// --- firma: transazione legacy con chain id 2118 (zerogas), mittente recuperato dalla firma
const tx = ethers.Transaction.from({
    type: 0, chainId: 2118, nonce: 0, gasPrice: 0n, gasLimit: 200000n, value: 0n,
    to: '0x' + '11'.repeat(20),
    data: new ethers.Interface(['function transfer(address to, uint256 value)']).encodeFunctionData('transfer', ['0x' + '22'.repeat(20), 150n]),
});
tx.signature = wallet.signingKey.sign(tx.unsignedHash);
const signed = ethers.Transaction.from(tx.serialized);
check(signed.from === wallet.address && signed.chainId === 2118n && signed.value === 0n, 'Signed transfer: sender recovered, chain 2118, no ether value');

console.log('PASS ' + checks + ' SIP-045 browser library checks');
