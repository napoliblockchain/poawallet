/**
 * Chiavi del wallet nel browser (SIP-045): seed BIP44, chiave salvata in Web3 Secret Storage, firma degli invii.
 * Usa ethers (web/src/ethjs, versione fissata) e, solo per convertire i wallet salvati prima, CryptoJS.
 * Chiave e seed non lasciano mai il browser: al server vanno solo indirizzo e firma.
 */
(function (global) {
    "use strict";

    var ethers = global.ethers;
    var PATH = "m/44'/60'/0'/0/0";
    var SCRYPT_N = 1 << 14; // la password del wallet è casuale (64 caratteri): basta uno scrypt leggero e standard
    var TRANSFER = new ethers.Interface(["function transfer(address to, uint256 value)"]);

    function normalizeSeed(phrase) {
        return String(phrase || "").trim().toLowerCase().split(/\s+/).join(" ");
    }

    function isValidSeed(phrase) {
        var words = normalizeSeed(phrase);
        var count = words === "" ? 0 : words.split(" ").length;
        return (count === 12 || count === 24) && ethers.Mnemonic.isValidMnemonic(words);
    }

    function newSeed() {
        return ethers.Mnemonic.fromEntropy(ethers.randomBytes(16)).phrase;
    }

    function fromSeed(phrase) {
        return ethers.HDNodeWallet.fromPhrase(normalizeSeed(phrase), "", PATH);
    }

    // record del wallet salvato in IndexedDB: chiave (e seed, se nato qui) cifrati con la password del wallet
    function lock(wallet, password, withSeed) {
        var account = { address: wallet.address, privateKey: wallet.privateKey };
        if (withSeed && wallet.mnemonic) {
            account.mnemonic = { entropy: wallet.mnemonic.entropy, path: PATH, locale: "en" };
        }
        return ethers.encryptKeystoreJsonSync(account, password, { scrypt: { N: SCRYPT_N } });
    }

    /**
     * Apre il wallet salvato con la password. Formato vecchio (prv_php, CryptoJS): convertito, il record aggiornato
     * va salvato dal chiamante (upgraded). Restituisce { wallet, seed, upgraded }.
     */
    function open(record, password) {
        if (!record || typeof password !== "string" || password === "") throw new Error("wallet_locked");
        if (record.keystore) {
            var account = ethers.decryptKeystoreJsonSync(record.keystore, password);
            var wallet = new ethers.Wallet(account.privateKey);
            if (wallet.address.toLowerCase() !== String(record.id).toLowerCase()) throw new Error("wallet_mismatch");
            var seed = account.mnemonic ? ethers.Mnemonic.fromEntropy(account.mnemonic.entropy).phrase : null;
            return { wallet: wallet, seed: seed, upgraded: null };
        }
        if (!record.prv_php || typeof global.CryptoJS === "undefined") throw new Error("wallet_missing");
        var text = global.CryptoJS.AES.decrypt(record.prv_php, password, { format: global.CryptoJSAesJson })
            .toString(global.CryptoJS.enc.Utf8);
        var hex = String(JSON.parse(text)).replace(/^0x/i, "");
        if (!/^[0-9a-fA-F]{1,64}$/.test(hex)) throw new Error("wallet_missing");
        // chiavi esportate da lightwallet senza gli zeri iniziali: riportate a 32 byte
        var legacy = new ethers.Wallet(ethers.zeroPadValue("0x" + (hex.length % 2 ? "0" + hex : hex), 32));
        if (legacy.address.toLowerCase() !== String(record.id).toLowerCase()) throw new Error("wallet_mismatch");
        var upgraded = { id: record.id, id_user: record.id_user, prv_pas: record.prv_pas, keystore: lock(legacy, password, false) };
        return { wallet: legacy, seed: null, upgraded: upgraded };
    }

    // importo con al massimo `decimals` decimali in unità del token, come stringa intera
    function units(amount, decimals) {
        var text = String(amount).trim();
        if (!new RegExp("^\\d+(\\.\\d{1," + decimals + "})?$").test(text)) throw new Error("invalid_amount");
        return ethers.parseUnits(text, decimals);
    }

    function napayReference(memo) {
        var match = /^napay:([0-9a-f]{32})$/.exec(String(memo || ""));
        return match ? match[1] : null;
    }

    /**
     * Controlla la transazione preparata dal server contro quello che l'utente ha chiesto: mittente, contratto del
     * token, rete, valore zero, destinatario, importo e riferimento napay. Qualsiasi differenza: nessuna firma.
     */
    function checkPrepared(prepared, expected) {
        var amount = units(expected.amount, expected.decimals);
        if (amount <= 0n) throw new Error("invalid_amount");
        var data = TRANSFER.encodeFunctionData("transfer", [ethers.getAddress(expected.to), amount]);
        var reference = napayReference(expected.memo);
        if (reference) data += reference;
        var checks = [
            String(prepared.from).toLowerCase() === String(expected.from).toLowerCase(),
            String(prepared.to).toLowerCase() === String(expected.token).toLowerCase(),
            BigInt(prepared.chainId) === BigInt(expected.chainId),
            BigInt(prepared.value) === 0n,
            String(prepared.data).toLowerCase() === data.toLowerCase(),
        ];
        if (checks.indexOf(false) !== -1) throw new Error("prepared_mismatch");
        return true;
    }

    // SIP-047: certify(impronta) sul registro BlockCert configurato nel wallet, dal wallet dell'utente, senza valore.
    // L'impronta è quella calcolata qui dal file: se il server o BlockCert la cambiano, non si firma.
    function checkCertify(prepared, expected) {
        if (!/^[0-9a-f]{64}$/.test(String(expected.hash))) throw new Error("invalid_hash");
        var checks = [
            String(prepared.from).toLowerCase() === String(expected.from).toLowerCase(),
            String(prepared.to).toLowerCase() === String(expected.registry).toLowerCase(),
            BigInt(prepared.chainId) === BigInt(expected.chainId),
            BigInt(prepared.value) === 0n,
            String(prepared.data).toLowerCase() === "0x24c74c78" + expected.hash,
        ];
        if (checks.indexOf(false) !== -1) throw new Error("prepared_mismatch");
        return true;
    }

    // firma della transazione preparata: al server tornano solo r, s, v
    function sign(wallet, prepared) {
        var tx = ethers.Transaction.from({
            type: 0,
            chainId: BigInt(prepared.chainId),
            nonce: Number(prepared.nonce),
            gasPrice: BigInt(prepared.gasPrice),
            gasLimit: BigInt(prepared.gasLimit),
            to: prepared.to,
            value: 0n,
            data: prepared.data,
        });
        var signature = wallet.signingKey.sign(tx.unsignedHash);
        return { r: signature.r, s: signature.s, v: signature.v };
    }

    // SIP-047: messaggio di accesso a BlockCert (Sign-In with Ethereum, formato EIP-4361 di BlockCert).
    // Firmato solo se è per il dominio BlockCert configurato, l'indirizzo dell'utente e la chain del wallet,
    // con scadenza vicina e nessun campo in più: un messaggio diverso non viene firmato.
    var SIGNIN_FIELDS = ['URI', 'Version', 'Chain ID', 'Nonce', 'Issued At', 'Expiration Time'];
    function checkSignIn(message, expected, nowMs) {
        var fail = function () { throw new Error('signin_mismatch'); };
        var now = nowMs === undefined ? Date.now() : nowMs;
        if (typeof message !== 'string' || message.length > 2000 || /[\r\u0000-\u0009\u000b-\u001f\u007f]/.test(message)) fail();
        var lines = message.split('\n');
        if (lines.length !== 11 || lines[0] !== expected.domain + ' wants you to sign in with your Ethereum account:') fail();
        if (!ethers.isAddress(lines[1]) || lines[1].toLowerCase() !== String(expected.address).toLowerCase()) fail();
        if (lines[2] !== '' || lines[3] === '' || lines[3].length > 300 || lines[4] !== '') fail();
        var fields = {};
        for (var i = 0; i < SIGNIN_FIELDS.length; i++) {
            var prefix = SIGNIN_FIELDS[i] + ': ';
            if (lines[5 + i].indexOf(prefix) !== 0) fail();
            fields[SIGNIN_FIELDS[i]] = lines[5 + i].slice(prefix.length);
        }
        if (fields['URI'] !== expected.uri || fields['Version'] !== '1' || fields['Chain ID'] !== String(expected.chainId)) fail();
        if (!/^[A-Za-z0-9]{8,256}$/.test(fields['Nonce'])) fail();
        var issued = Date.parse(fields['Issued At']);
        var expires = Date.parse(fields['Expiration Time']);
        if (!(issued <= now + 5 * 60000) || !(expires > now) || !(expires <= now + 15 * 60000)) fail();
        return true;
    }

    // firma EIP-191 del messaggio di accesso già controllato
    function signMessage(wallet, message) {
        return wallet.signMessageSync(message);
    }

    global.WalletKeys = {
        PATH: PATH,
        normalizeSeed: normalizeSeed,
        isValidSeed: isValidSeed,
        newSeed: newSeed,
        fromSeed: fromSeed,
        lock: lock,
        open: open,
        checkPrepared: checkPrepared,
        checkCertify: checkCertify,
        sign: sign,
        checkSignIn: checkSignIn,
        signMessage: signMessage,
    };
})(window);
