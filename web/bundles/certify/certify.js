/**
 * "Certifica un documento" (SIP-047). Il file non lascia il dispositivo: qui si calcola la sua impronta SHA-256.
 * Dopo il PIN il wallet si apre nel browser; si firmano solo il messaggio di accesso a BlockCert e la transazione
 * certify, ognuno dopo un controllo (WalletKeys.checkSignIn, WalletKeys.checkCertify). Al server vanno solo le firme.
 * Il browser non chiama BlockCert: tutte le richieste passano dal server del wallet.
 * Ultima certificazione (W3): nuova registrazione in BlockCert e stato; il PIN serve solo se BlockCert chiede un accesso.
 */
$(function () {
    "use strict";

    var page = document.getElementById("certify-page");
    if (!page) {
        return;
    }
    var options = JSON.parse(page.getAttribute("data-options"));
    var form = document.getElementById("certify-form");
    var fileInput = document.getElementById("certify-file");
    var titleInput = document.getElementById("certify-title");
    var hashOutput = document.getElementById("certify-hash");
    var submitButton = document.getElementById("certify-submit");
    var result = document.getElementById("certify-result");
    var pinModalEl = document.getElementById("certifyPinModal");
    var pinConfirm = document.getElementById("certifyPinConfirm");
    var pinError = document.getElementById("certifyPinError");
    var lastStatus = document.getElementById("certify-last-status");
    var lastError = document.getElementById("certify-last-error");
    var documentHash = null;
    var busy = false;
    // wallet aperto dopo il PIN: chi lo ha chiesto riceve { signer, from }; chiuso senza PIN non riceve nulla
    var pendingUnlock = null;

    function show(kind, message) {
        result.replaceChildren();
        if (message === "") return;
        var alert = document.createElement("div");
        alert.className = "alert alert-" + kind + " mb-0";
        alert.textContent = message;
        result.appendChild(alert);
    }

    function setBusy(value) {
        busy = value;
        submitButton.disabled = busy || documentHash === null || titleInput.value.trim() === "";
        document.querySelectorAll("[data-certify-retry], [data-certify-check]").forEach(function (button) { button.disabled = busy; });
    }

    function errorOf(xhr) {
        var body = xhr && xhr.responseJSON;
        return (body && (body.error || body.message)) || options.messages.failed;
    }

    function post(url, data) {
        return $.ajax({ url: url, type: "POST", data: data, dataType: "json" });
    }

    // risposta del server come promessa: rifiutata con il messaggio da mostrare
    function call(url, data) {
        return new Promise(function (resolve, reject) {
            post(url, data).done(resolve).fail(function (xhr) { reject(new Error(errorOf(xhr))); });
        });
    }

    // impronta del file, calcolata qui: solo l'impronta va al server
    fileInput.addEventListener("change", function () {
        documentHash = null;
        hashOutput.textContent = "-";
        show("info", "");
        setBusy(busy);
        var file = fileInput.files && fileInput.files[0];
        if (!file) return;
        if (titleInput.value.trim() === "") titleInput.value = file.name.slice(0, 255);
        hashOutput.textContent = options.messages.hashing;
        file.arrayBuffer()
            .then(function (buffer) { return crypto.subtle.digest("SHA-256", buffer); })
            .then(function (digest) {
                if (fileInput.files[0] !== file) return;
                documentHash = Array.from(new Uint8Array(digest), function (b) { return b.toString(16).padStart(2, "0"); }).join("");
                hashOutput.textContent = documentHash;
                setBusy(busy);
            })
            .catch(function () {
                hashOutput.textContent = "-";
                show("danger", options.messages.hashFailed);
            });
    });
    titleInput.addEventListener("input", function () { setBusy(busy); });

    // PIN a ogni operazione firmata, come per gli invii; senza PIN si rimanda al profilo per impostarlo
    function unlockWallet() {
        return new Promise(function (resolve) {
            pendingUnlock = resolve;
            readAllData("pin").then(function (pin) {
                var hasPin = typeof pin[0] !== "undefined";
                $(".certify-pin-ask").prop("hidden", !hasPin);
                $(".certify-pin-missing").prop("hidden", hasPin);
                pinError.textContent = "";
                dropNumpad(true);
                if (hasPin) $(".pin-certify-numpad").append(pin_numpad);
                pinConfirm.disabled = true;
                bootstrap.Modal.getOrCreateInstance(pinModalEl, { backdrop: "static", keyboard: false }).show();
            });
        });
    }
    $(document).on("wallet:pin-complete", function () { if (pinModalEl.classList.contains("show")) pinConfirm.disabled = false; });
    $(document).on("wallet:pin-incomplete", function () { pinConfirm.disabled = true; });
    pinModalEl.addEventListener("hidden.bs.modal", function () {
        dropNumpad(true);
        if (pendingUnlock !== null) {
            pendingUnlock = null;
            setBusy(false);
        }
    });

    pinConfirm.addEventListener("click", function () {
        var pin = $("#pin_password").val();
        pinConfirm.disabled = true;
        pinError.textContent = "";
        Promise.all([readAllData("pin"), readAllData("wallet")]).then(function (stores) {
            var storedPin = stores[0][0], wallet = stores[1][0];
            if (typeof storedPin === "undefined" || typeof wallet === "undefined") {
                pinError.textContent = options.messages.walletNotFound;
                return;
            }
            post(options.unlockURL, { crypted_pin: storedPin.pin, pin: pin, prv_pas: wallet.prv_pas }).done(function (data) {
                if (!data.success) {
                    pinError.textContent = data.locked ? options.messages.tooManyAttempts : options.messages.wrongPin;
                    easy_pin_clear();
                    return;
                }
                if (data.upgraded.crypted_pin) {
                    storedPin.pin = data.upgraded.crypted_pin;
                    writeData("pin", storedPin);
                }
                if (data.upgraded.prv_pas) wallet.prv_pas = data.upgraded.prv_pas;
                var opened;
                try {
                    opened = WalletKeys.open(wallet, data.password);
                } catch (e) {
                    pinError.textContent = options.messages.walletNotFound;
                    return;
                }
                // wallet salvato nel formato precedente: chiave convertita in Web3 Secret Storage
                if (opened.upgraded) {
                    opened.upgraded.prv_pas = wallet.prv_pas;
                    writeData("wallet", opened.upgraded);
                } else if (data.upgraded.prv_pas) {
                    writeData("wallet", wallet);
                }
                var resolve = pendingUnlock;
                pendingUnlock = null;
                bootstrap.Modal.getOrCreateInstance(pinModalEl).hide();
                if (resolve) resolve({ signer: opened.wallet, from: wallet.id });
            }).fail(function (xhr) {
                pinError.textContent = xhr.status === 429 ? options.messages.tooManyAttempts : options.messages.wrongPin;
                easy_pin_clear();
            });
        });
    });

    // accesso a BlockCert: il messaggio arriva dal server e si firma solo se è per BlockCert, questo wallet e questa chain
    function signIn(keys) {
        return call(options.loginMessageURL, {}).then(function (data) {
            if (!data.success) throw new Error(data.error || options.messages.failed);
            var signature;
            try {
                WalletKeys.checkSignIn(data.message, { domain: options.domain, uri: options.origin, address: keys.from, chainId: options.chainId });
                signature = WalletKeys.signMessage(keys.signer, data.message);
            } catch (e) {
                throw new Error(options.messages.signInMismatch);
            }
            return call(options.loginURL, { message: data.message, signature: signature });
        }).then(function (data) {
            if (!data.success) throw new Error(data.error || options.messages.failed);
        });
    }

    // azione sul server che può chiedere un accesso a BlockCert: PIN e accesso solo in quel caso, poi una volta ancora
    function withSignIn(url, data, keys) {
        return call(url, data).then(function (answer) {
            if (!answer.login) return { answer: answer, keys: keys };
            var unlocked = keys ? Promise.resolve(keys) : unlockWallet();
            return unlocked.then(function (opened) {
                return signIn(opened).then(function () { return call(url, data); }).then(function (again) {
                    if (again.login) throw new Error(options.messages.failed);
                    return { answer: again, keys: opened };
                });
            });
        });
    }

    // il server chiede a BlockCert la transazione e la prepara; qui si controlla, si firma e si manda solo la firma
    form.addEventListener("submit", function (event) {
        event.preventDefault();
        if (submitButton.disabled) return;
        var request = { title: titleInput.value.trim(), hash: documentHash };
        setBusy(true);
        unlockWallet().then(function (keys) {
            show("warning", options.messages.working);
            return withSignIn(options.requestURL, request, keys);
        }).then(function (step) {
            var prepared = step.answer;
            if (prepared.certified) {
                show("success", options.messages.alreadyOnChain);
                setBusy(false);
                return;
            }
            if (!prepared.success) throw new Error(prepared.error || options.messages.failed);
            var signature;
            try {
                WalletKeys.checkCertify(prepared, { from: step.keys.from, registry: options.registry, chainId: options.chainId, hash: request.hash });
                signature = WalletKeys.sign(step.keys.signer, prepared);
            } catch (e) {
                throw new Error(options.messages.mismatch);
            }
            return call(options.submitURL, { id: prepared.id, r: signature.r, s: signature.s, v: signature.v }).then(function (data) {
                if (!data.success) throw new Error(data.error || options.messages.failed);
                // la scheda "Ultima certificazione" mostra l'esito, con stato e nuovo tentativo
                location.reload();
            });
        }).catch(function (error) {
            show("danger", error.message);
            setBusy(false);
        });
    });

    // ultima certificazione: nuova registrazione in BlockCert, stato della richiesta
    document.querySelectorAll("[data-certify-retry]").forEach(function (button) {
        button.addEventListener("click", function () {
            lastError.textContent = "";
            setBusy(true);
            withSignIn(options.retryURL, { id: button.getAttribute("data-certify-retry") }).then(function (step) {
                if (!step.answer.success) throw new Error(step.answer.error || options.messages.failed);
                location.reload();
            }).catch(function (error) {
                lastError.textContent = error.message;
                setBusy(false);
            });
        });
    });
    document.querySelectorAll("[data-certify-check]").forEach(function (button) {
        button.addEventListener("click", function () {
            lastError.textContent = "";
            setBusy(true);
            withSignIn(options.checkURL, { id: button.getAttribute("data-certify-check") }).then(function (step) {
                if (!step.answer.success) throw new Error(step.answer.error || options.messages.failed);
                lastStatus.textContent = step.answer.label;
                setBusy(false);
            }).catch(function (error) {
                lastError.textContent = error.message;
                setBusy(false);
            });
        });
    });
});
