<?php

use yii\helpers\Url;
use yii\web\View;

use app\components\Settings;

$blockchain = Settings::poa();

$options = [

    'baseUrl' => Yii::$app->request->baseUrl,
    'language' => Yii::$app->language,
    // SIP-045: PIN -> password del wallet, transazione preparata dal server, firma nel browser, solo la firma al server
    'unlockURL' => Url::to(['/wallet/unlock']),
    'prepareURL' => Url::to(['/send/prepare']),
    'submitURL' => Url::to(['/send/submit']),
    'tokenAddress' => $blockchain->smartContract->smart_contract_address,
    'chainId' => (string) $blockchain->blockchain->chain_id,
    'signMessages' => [
        'wrongPin' => Yii::t('app', 'PIN is wrong!'),
        'tooManyAttempts' => Yii::t('app', 'Too many wrong PINs: the wallet is locked for 24 hours.'),
        'walletNotFound' => Yii::t('app', 'The wallet keys are not on this device. Restore the wallet from your seed.'),
        'mismatch' => Yii::t('app', 'The prepared transaction does not match your request: nothing was signed.'),
        'failed' => Yii::t('app', 'The transaction was not sent. Please try again.'),
    ],
    'gasLimitUrl' => Url::to(['/send/gas-limit']),
    'poaDecimals' => $blockchain->smartContract->decimals,
    // saldo in unità minime del token (come in tokenBalance): confronti e saldo dopo l'invio senza arrotondamenti
    'balanceUnits' => (string) $balance,
    'locale' => Yii::$app->formatter->locale,
    'invalidAmountError' => Yii::t('app', 'Invalid amount!'),
    'decimalError' => Yii::t('app','Use a maximum of {count} decimal places.',[
        'count' => $blockchain->smartContract->decimals,
    ]),
    'higherError' => Yii::t('app','Amount is higher than Balance.'),
    'nogasError' => Yii::t('app','You have no gas to generate transaction.'),
    'enoughgasError' => Yii::t('app','You have no enough gas to generate transaction.'),
    'recipientError' => Yii::t('app','Recipient address not entered.'),
    'selfSendError' => Yii::t('app', 'You cannot send tokens to your own wallet.'),
    'htmlTransactionBody' => '<div class="alert alert-warning">
                                <p class="generating">'.Yii::t('app','Generating transaction...').'</p>
                                <div class="button-spinner spinner-border text-primary" role="status"><span class="visually-hidden">Loading...</span></div>
                                </div>',
    'zerogas' => $blockchain->blockchain->zerogas,
    //'textClose' => Yii::t('app','Close'),
    // ...
];
$this->registerJs(
    "var yiiOptions = ".\yii\helpers\Json::htmlEncode($options).";",
    View::POS_HEAD,
    'yiiOptions'
);



$wallet_send = <<<JS

    var countDecimals = function(value) {
        if (Math.floor(value) != value)
            return value.toString().split(".")[1].length || 0;
        return 0;
    }

    /*
     * Richiesta di pagamento "indirizzo&amount=X&message=Y" (QR del POS, o testo incollato nel destinatario):
     * compila destinatario, importo e messaggio; importo e messaggio della richiesta non si modificano.
     */
    window.applyPaymentRequest = function (text) {
        var match = /^\s*(0x[0-9a-fA-F]{40})(?:&(.*))?\s*$/.exec(String(text));
        if (!match) return false;
        var params = new URLSearchParams(match[2] || '');
        $('#sendform-to').val(match[1]);
        var amount = params.get('amount') || '';
        var memo = params.get('message') || '';
        $('#sendform-amount').val(amount).prop('readonly', amount !== '');
        $('#sendform-memo').val(memo).prop('readonly', memo !== '');
        return true;
    };
    $('#sendform-to').on('input', function () {
        if (this.value.indexOf('&') !== -1) applyPaymentRequest(this.value);
    });

    var sendForm = document.querySelector('#send-form');
    var stepButton = document.querySelector('#getCheckedButton1');
    var submitButton = document.querySelector('.pay-submit');

    // controlli prima della conferma: messaggio sotto il form oppure finestra di conferma
    stepButton.addEventListener('click', function(event){
        var amount = $('#sendform-amount').val();
        var error = null;
        $('.amount-to-send').text(amount);
        $('#error-summary').hide().text('');

        if ($("#sendform-to").val() == '') error = yiiOptions.recipientError;
        else if ($("#sendform-to").val().trim().toLowerCase() === String($("#sendform-from").val()).toLowerCase()) error = yiiOptions.selfSendError;
        else if (!(Number(amount) > 0)) error = yiiOptions.invalidAmountError;
        else if (countDecimals(amount) > yiiOptions.poaDecimals) error = yiiOptions.decimalError;
        else if (amountUnits(amount) > BigInt(yiiOptions.balanceUnits)) error = yiiOptions.higherError;
        else if (yiiOptions.zerogas != 1 && Number($("#sendform-balance_gas").val()) <= 0) error = yiiOptions.nogasError;

        if (error !== null) {
            $('#error-summary').show().text(error);
            return;
        }
        $('.balance-after-send').text(balanceAfter(amount));
        gasLimit();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('sellOrder')).show();
	});

    // importo scritto dall'utente in unità minime del token (già controllato: numero positivo, decimali ammessi)
    function amountUnits(amount) {
        return ethers.parseUnits(String(amount).trim(), Number(yiiOptions.poaDecimals));
    }

    // saldo dopo l'invio, nel formato dei numeri della lingua dell'app
    function balanceAfter(amount) {
        var decimals = Number(yiiOptions.poaDecimals);
        var after = ethers.formatUnits(BigInt(yiiOptions.balanceUnits) - amountUnits(amount), decimals);
        return new Intl.NumberFormat(yiiOptions.locale.replace('_', '-'), {minimumFractionDigits: 0, maximumFractionDigits: decimals}).format(Number(after));
    }


    gasLimit = function () {
        $.ajax({
            url	: yiiOptions.gasLimitUrl, // gasLimitUrl  url,
            type: "POST",
            data: {
                'to' : $("#sendform-to").val(),
                'from' : $("#sendform-from").val(),
                'amount' : $("#sendform-amount").val(),
            },
            dataType: "json",
            // stima del gas come controllo prima della conferma: il costo non si mostra (rete zerogas, gas ricaricato)
            success:function(data){
                if (data.success){
                    $('.js-confirm-submit').removeClass('disabled');
                } else if (yiiOptions.zerogas != 1) {
                    $('#error-summary').show().text(yiiOptions.enoughgasError);
                    bootstrap.Modal.getOrCreateInstance(document.getElementById('sellOrder')).hide();
                }
            },
            error: function(j){
            }
        });
    }

    var pinModalEl = document.getElementById('sendPinModal');
    var pinConfirm = document.getElementById('sendPinConfirm');
    var sellOrderEl = document.getElementById('sellOrder');

    function signError(message) {
        $('.hide-content').hide();
        $('.transaction-details').show().empty().append($('<div class="alert alert-danger mb-0">').text(message));
        $('.pay-close').show();
        bootstrap.Modal.getOrCreateInstance(sellOrderEl).show();
    }

    // conferma: PIN a ogni invio (decisione SIP-045); senza PIN si rimanda al profilo per impostarlo
    submitButton.addEventListener('click', function(event){
        event.preventDefault();
        event.stopPropagation();
        if ($('.js-confirm-submit').hasClass('disabled')) return false;
        readAllData('pin').then(function (pin) {
            var hasPin = typeof pin[0] !== 'undefined';
            $('.send-pin-ask').prop('hidden', !hasPin);
            $('.send-pin-missing').prop('hidden', hasPin);
            $('#sendPinError').text('');
            dropNumpad(true);
            if (hasPin) $('.pin-send-numpad').append(pin_numpad);
            pinConfirm.disabled = true;
            bootstrap.Modal.getOrCreateInstance(sellOrderEl).hide();
            bootstrap.Modal.getOrCreateInstance(pinModalEl, {backdrop: 'static', keyboard: false}).show();
        });
    });
    $(document).on('wallet:pin-complete', function () { if (pinModalEl.classList.contains('show')) pinConfirm.disabled = false; });
    $(document).on('wallet:pin-incomplete', function () { pinConfirm.disabled = true; });
    pinModalEl.addEventListener('hidden.bs.modal', function () { dropNumpad(true); });

    pinConfirm.addEventListener('click', function () {
        var request = { to: $('#sendform-to').val(), amount: $('#sendform-amount').val(), memo: $('#sendform-memo').val() };
        var pin = $('#pin_password').val();
        pinConfirm.disabled = true;
        $('#sendPinError').text('');
        Promise.all([readAllData('pin'), readAllData('wallet')]).then(function (stores) {
            var storedPin = stores[0][0], wallet = stores[1][0];
            if (typeof storedPin === 'undefined' || typeof wallet === 'undefined') {
                $('#sendPinError').text(yiiOptions.signMessages.walletNotFound);
                return;
            }
            $.ajax({
                url: yiiOptions.unlockURL,
                type: 'POST',
                data: {'crypted_pin': storedPin.pin, 'pin': pin, 'prv_pas': wallet.prv_pas},
                dataType: 'json'
            }).done(function (data) {
                if (!data.success) {
                    $('#sendPinError').text(data.locked ? yiiOptions.signMessages.tooManyAttempts : yiiOptions.signMessages.wrongPin);
                    easy_pin_clear();
                    return;
                }
                if (data.upgraded.crypted_pin) {
                    storedPin.pin = data.upgraded.crypted_pin;
                    writeData('pin', storedPin);
                }
                if (data.upgraded.prv_pas) wallet.prv_pas = data.upgraded.prv_pas;
                var opened;
                try {
                    opened = WalletKeys.open(wallet, data.password);
                } catch (e) {
                    $('#sendPinError').text(yiiOptions.signMessages.walletNotFound);
                    return;
                }
                // wallet salvato nel formato precedente: chiave convertita in Web3 Secret Storage
                if (opened.upgraded) {
                    opened.upgraded.prv_pas = wallet.prv_pas;
                    writeData('wallet', opened.upgraded);
                } else if (data.upgraded.prv_pas) {
                    writeData('wallet', wallet);
                }
                bootstrap.Modal.getOrCreateInstance(pinModalEl).hide();
                $('.hide-content').hide();
                $('.transaction-details').show().html(yiiOptions.htmlTransactionBody);
                bootstrap.Modal.getOrCreateInstance(sellOrderEl).show();
                signAndSend(opened.wallet, wallet.id, request);
            }).fail(function (j) {
                $('#sendPinError').text(j.status === 429 ? yiiOptions.signMessages.tooManyAttempts : yiiOptions.signMessages.wrongPin);
                easy_pin_clear();
            });
        });
    });

    // il server prepara, il browser controlla destinatario, importo, token, rete e valore, firma; al server solo la firma
    function signAndSend(signer, from, request) {
        $.ajax({ url: yiiOptions.prepareURL, type: 'POST', data: request, dataType: 'json' })
        .done(function (prepared) {
            if (!prepared.success) return signError(prepared.error || yiiOptions.signMessages.failed);
            var signature;
            try {
                WalletKeys.checkPrepared(prepared, {
                    from: from, token: yiiOptions.tokenAddress, chainId: yiiOptions.chainId, decimals: yiiOptions.poaDecimals,
                    to: request.to, amount: request.amount, memo: request.memo
                });
                signature = WalletKeys.sign(signer, prepared);
            } catch (e) {
                return signError(yiiOptions.signMessages.mismatch);
            }
            signer = null;
            $.ajax({
                url: yiiOptions.submitURL,
                type: 'POST',
                data: {id: prepared.id, r: signature.r, s: signature.s, v: signature.v},
                dataType: 'json'
            }).done(function (data) {
                if (!data.success) return signError(data.error || yiiOptions.signMessages.failed);
                sent(data);
            }).fail(function (j) {
                signError((j.responseJSON && j.responseJSON.message) || yiiOptions.signMessages.failed);
            });
        }).fail(function (j) {
            signError((j.responseJSON && j.responseJSON.message) || yiiOptions.signMessages.failed);
        });
    }

    // inviata: riga della transazione e verifica della ricevuta dal service worker, come prima
    function sent(data) {
        $('.generating').parent().removeClass('alert alert-warning');
        $('.button-spinner').remove();
        $('.generating').html(data.row);
        $('.pay-close').show();
        if (!('serviceWorker' in navigator)) return;
        navigator.serviceWorker.ready.then(function (sw) {
            writeData('sync-send-erc20', data).then(function () {
                if ('SyncManager' in window) return sw.sync.register('sync-send-erc20');
                erc20.bypassIos('sync-send-erc20');
                return true;
            }).then(function () {
                erc20.isReadySent(data.id);
            });
        });
    }

JS;

$this->registerJs(
    $wallet_send,
    View::POS_READY, //POS_END
    'wallet_send'
);
