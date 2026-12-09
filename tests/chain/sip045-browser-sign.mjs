// SIP-045 passo C: una transazione firmata con la libreria del browser (ethers UMD inclusa nel wallet) è accettata
// dalla chain 2118. Eseguito dallo stdin dell'immagine chain-tools (ethers per node solo come client RPC e per il
// detentore dei token di sviluppo); il wallet è caricato dal file del repository come script classico.
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import { JsonRpcProvider, Wallet, Contract, parseUnits } from 'ethers';

const DATA = process.env.CHAIN_DATA_DIR || '/data';
const APP = process.env.NAPAY_TEST_APP_ROOT || '/app';
const tts = JSON.parse(readFileSync(`${DATA}/tts.json`, 'utf8'));
const provider = new JsonRpcProvider(process.env.CHAIN_RPC_URL || 'http://besu:8545', 2118, { staticNetwork: true });
const holder = new Wallet(readFileSync(`${DATA}/key`, 'utf8').trim(), provider);
const erc20 = ['function transfer(address to, uint256 value) returns (bool)', 'function balanceOf(address) view returns (uint256)'];
const token = new Contract(tts.address, erc20, holder);

let checks = 0;
function check(condition, label) {
    if (!condition) throw new Error('FAIL: ' + label);
    checks++;
}

// libreria del browser, come la carica la pagina
const ctx = { console, btoa, atob, crypto: globalThis.crypto, setTimeout, clearTimeout, TextEncoder, TextDecoder };
ctx.window = ctx;
ctx.self = ctx;
vm.createContext(ctx);
vm.runInContext(readFileSync(`${APP}/web/src/ethjs/ethers-6.17.0.umd.min.js`, 'utf8'), ctx);
const browser = ctx.ethers;

// nuovo wallet nel browser (BIP44) con un po' di TTS dal detentore
const user = browser.HDNodeWallet.fromPhrase(browser.Mnemonic.fromEntropy(browser.randomBytes(16)).phrase, '', "m/44'/60'/0'/0/0");
await (await token.transfer(user.address, parseUnits('1.50', 2), { type: 0, gasPrice: 0n })).wait();
check((await token.balanceOf(user.address)) === 150n, 'New BIP44 wallet funded with 1.50 TTS');

// trasferimento firmato nel browser: TTS al detentore con riferimento napay in coda ai dati, valore zero
const reference = Buffer.from(browser.randomBytes(16)).toString('hex');
const sign = async (chainId, amount) => {
    const tx = browser.Transaction.from({
        type: 0, chainId, nonce: await provider.getTransactionCount(user.address, 'pending'), gasPrice: 0n, gasLimit: 200000n, value: 0n,
        to: tts.address,
        data: new browser.Interface(erc20).encodeFunctionData('transfer', [holder.address, amount]) + reference,
    });
    tx.signature = user.signingKey.sign(tx.unsignedHash);
    return tx.serialized;
};
const receipt = await (await provider.broadcastTransaction(await sign(2118, 50n))).wait();
check(receipt.status === 1 && receipt.from === user.address, 'Browser-signed transfer mined with success, sender = wallet address');
check((await token.balanceOf(user.address)) === 100n, 'Token moved: 1.00 TTS left on the wallet');
check((await provider.getTransaction(receipt.hash)).data.endsWith(reference), 'Napay reference kept at the end of the calldata');

// firma per un'altra rete: rifiutata dal nodo, nessun movimento
let rejected = false;
try { await provider.broadcastTransaction(await sign(1, 10n)); } catch (error) { rejected = true; }
check(rejected && (await token.balanceOf(user.address)) === 100n, 'Transaction signed for another chain rejected');

console.log('PASS ' + checks + ' SIP-045 browser signing checks');
