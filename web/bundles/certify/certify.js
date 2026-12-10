/**
 * "Certifica un documento" (SIP-047). Il file non lascia il dispositivo: qui si calcola la sua impronta SHA-256.
 * Dopo il PIN il wallet si apre nel browser; si firmano solo il messaggio di accesso a BlockCert e la transazione
 * certify, ognuno dopo un controllo (WalletKeys.checkSignIn, WalletKeys.checkCertify). Al server vanno solo le firme.
 * Il browser non chiama BlockCert: tutte le richieste passano dal server del wallet.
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
    var documentHash = null;

    function show(kind, message) {
        result.replaceChildren();
        if (message === "") return;
        var alert = document.createElement("div");
        alert.className = "alert alert-" + kind + " mb-0";
        alert.textContent = message;
        result.appendChild(alert);
    }

    function updateButton() {
        submitButton.disabled = documentHash === null || titleInput.value.trim() === "";
    }

    function errorOf(xhr) {
        var body = xhr && xhr.responseJSON;
        return (body && (body.error || body.message)) || options.messages.failed;
    }

    function post(url, data) {
        return $.ajax({ url: url, type: "POST", data: data, dataType: "json" });
    }

    // impronta del file, calcolata qui: solo l'impronta va al server
    fileInput.addEventListener("change", function () {
        documentHash = null;
        hashOutput.textContent = "-";
        show("info", "");
        updateButton();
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
                updateButton();
            })
            .catch(function () {
                hashOutput.textContent = "-";
                show("danger", options.messages.hashFailed);
            });
    });
    titleInput.addEventListener("input", updateButton);

    // PIN a ogni certificazione, come per gli invii; senza PIN si rimanda al profilo per impostarlo
    form.addEventListener("submit", function (event) {
        event.preventDefault();
        if (submitButton.disabled) return;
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
    $(document).on("wallet:pin-complete", function () { if (pinModalEl.classList.contains("show")) pinConfirm.disabled = false; });
    $(document).on("wallet:pin-incomplete", function () { pinConfirm.disabled = true; });
    pinModalEl.addEventListener("hidden.bs.modal", function () { dropNumpad(true); });

    pinConfirm.addEventListener("click", function () {
        var pin = $("#pin_password").val();
        var request = { title: titleInput.value.trim(), hash: documentHash };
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
                bootstrap.Modal.getOrCreateInstance(pinModalEl).hide();
                submitButton.disabled = true;
                show("warning", options.messages.working);
                certify(opened.wallet, wallet.id, request, true);
            }).fail(function (xhr) {
                pinError.textContent = xhr.status === 429 ? options.messages.tooManyAttempts : options.messages.wrongPin;
                easy_pin_clear();
            });
        });
    });

    function failed(message) {
        show("danger", message);
        updateButton();
    }

    // accesso a BlockCert: il messaggio arriva dal server e si firma solo se è per BlockCert, questo wallet e questa chain
    function signIn(signer, from) {
        return post(options.loginMessageURL, {}).then(function (data) {
            if (!data.success) return $.Deferred().reject({ message: data.error || options.messages.failed });
            var signature;
            try {
                WalletKeys.checkSignIn(data.message, { domain: options.domain, uri: options.origin, address: from, chainId: options.chainId });
                signature = WalletKeys.signMessage(signer, data.message);
            } catch (e) {
                return $.Deferred().reject({ message: options.messages.signInMismatch });
            }
            return post(options.loginURL, { message: data.message, signature: signature });
        }, function (xhr) {
            return $.Deferred().reject({ message: errorOf(xhr) });
        }).then(function (data) {
            if (!data.success) return $.Deferred().reject({ message: data.error || options.messages.failed });
            return data;
        }, function (error) {
            return $.Deferred().reject(error && error.message ? error : { message: errorOf(error) });
        });
    }

    // il server chiede a BlockCert la transazione e la prepara; qui si controlla, si firma e si manda solo la firma
    function certify(signer, from, request, canSignIn) {
        post(options.requestURL, request).done(function (prepared) {
            if (prepared.login && canSignIn) {
                signIn(signer, from).done(function () {
                    certify(signer, from, request, false);
                }).fail(function (error) {
                    failed(error.message);
                });
                return;
            }
            if (prepared.certified) {
                show("success", options.messages.alreadyOnChain);
                return;
            }
            if (!prepared.success) return failed(prepared.error || options.messages.failed);
            var signature;
            try {
                WalletKeys.checkCertify(prepared, { from: from, registry: options.registry, chainId: options.chainId, hash: request.hash });
                signature = WalletKeys.sign(signer, prepared);
            } catch (e) {
                return failed(options.messages.mismatch);
            }
            signer = null;
            post(options.submitURL, { id: prepared.id, r: signature.r, s: signature.s, v: signature.v }).done(function (data) {
                if (!data.success) return failed(data.error || options.messages.failed);
                show(data.registered ? "success" : "warning", data.registered ? options.messages.registered : options.messages.sentOnly);
                var tx = document.createElement("div");
                tx.className = "font-monospace text-break small mt-2";
                tx.textContent = data.txHash;
                result.appendChild(tx);
            }).fail(function (xhr) {
                failed(errorOf(xhr));
            });
        }).fail(function (xhr) {
            failed(errorOf(xhr));
        });
    }
});
