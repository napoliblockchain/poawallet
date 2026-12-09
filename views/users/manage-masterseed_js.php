<?php

/* Master seed: PIN sul tastierino a schermo intero, verifica sul server (wallet/reveal-seed) che restituisce la password
   del wallet; le 12 parole si decifrano qui, nel browser (SIP-045). */

$manageSeed = <<<JS

$(function () {
    'use strict';

    var askModal = document.getElementById('masterSeedModal');
    var showModal = document.getElementById('showMasterSeedModal');
    var confirmButton = document.getElementById('showMasterSeed');

    function resetSlider() {
        $('.masterseedSlider').removeClass('checked').attr('aria-checked', 'false');
    }

    // apertura: tastierino nuovo a ogni richiesta, pulsante attivo solo con 5 cifre
    document.querySelector('.masterseedSlider').addEventListener('click', function () {
        dropNumpad(true);
        $('#masterSeedError').text('');
        $('.pin-seed-numpad').append(pin_numpad);
        confirmButton.disabled = true;
        bootstrap.Modal.getOrCreateInstance(askModal, {backdrop: 'static', keyboard: false}).show();
    });
    $(document).on('wallet:pin-complete', function () { if (askModal.classList.contains('show')) confirmButton.disabled = false; });
    $(document).on('wallet:pin-incomplete', function () { confirmButton.disabled = true; });

    askModal.addEventListener('hidden.bs.modal', function () { dropNumpad(true); });
    ['.masterseedSliderBack1', '.masterseedSliderBack2', '.masterseedSliderBack3'].forEach(function (selector) {
        document.querySelector(selector).addEventListener('click', resetSlider);
    });

    // il seed non si copia e non si trascina
    $('.no-copypaste').on('copy paste cut drag drop', function (e) { e.preventDefault(); });

    confirmButton.addEventListener('click', function () {
        var pin = $('#pin_password').val();
        confirmButton.disabled = true;
        $('#masterSeedError').text('');
        Promise.all([readAllData('mseed'), readAllData('pin'), readAllData('wallet')]).then(function (stores) {
            var mseed = stores[0][0], storedPin = stores[1][0], wallet = stores[2][0];
            if (typeof mseed === 'undefined' || typeof storedPin === 'undefined' || typeof wallet === 'undefined'
                || (!mseed.seed_local && !mseed.cryptedseed)) {
                $('#masterSeedError').text(yiiOptions.messages.seedNotFound);
                return;
            }
            var request = {'crypted_pin': storedPin.pin, 'pin': pin, 'prv_pas': wallet.prv_pas};
            // seed saved in the old server format: sent one last time, then converted below
            if (!mseed.seed_local) request.cryptedseed = mseed.cryptedseed;
            $.ajax({
                url: yiiOptions.revealSeedURL,
                type: 'POST',
                data: request,
                dataType: 'json'
            }).done(function (data) {
                if (!data.success) {
                    $('#masterSeedError').text(data.locked ? yiiOptions.messages.tooManyAttempts : yiiOptions.messages.wrongPin);
                    easy_pin_clear();
                    return;
                }
                var seed = '';
                try {
                    seed = mseed.seed_local
                        ? CryptoJS.AES.decrypt(mseed.seed_local, data.password, {format: CryptoJSAesJson}).toString(CryptoJS.enc.Utf8)
                        : String(data.seed || '');
                } catch (e) {
                    seed = '';
                }
                if (seed.trim() === '') {
                    $('#masterSeedError').text(yiiOptions.messages.seedNotFound);
                    return;
                }
                var list = $('#masterSeed').empty();
                seed.trim().split(/\\s+/).forEach(function (word) { $('<li>').text(word).appendTo(list); });
                // old format: the seed is re-encrypted here and the server copy is dropped
                if (!mseed.seed_local) {
                    writeData('mseed', {id: mseed.id, seed_local: CryptoJS.AES.encrypt(seed.trim(), data.password, {format: CryptoJSAesJson}).toString()});
                }
                if (data.upgraded.crypted_pin) {
                    storedPin.pin = data.upgraded.crypted_pin;
                    writeData('pin', storedPin);
                }
                if (data.upgraded.prv_pas) {
                    wallet.prv_pas = data.upgraded.prv_pas;
                    writeData('wallet', wallet);
                }
                bootstrap.Modal.getOrCreateInstance(askModal).hide();
                bootstrap.Modal.getOrCreateInstance(showModal, {backdrop: 'static', keyboard: false}).show();
            }).fail(function (j) {
                $('#masterSeedError').text(j.status === 429 ? yiiOptions.messages.tooManyAttempts : yiiOptions.messages.wrongPin);
                easy_pin_clear();
            });
        });
    });
    // le parole non restano nella pagina dopo la chiusura
    showModal.addEventListener('hidden.bs.modal', function () { $('#masterSeed').empty(); });
});

JS;
$this->registerJs(
    $manageSeed,
    yii\web\View::POS_READY,
    'manageSeed'
);
