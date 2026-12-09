<?php
use yii\helpers\Url;
use yii\web\View;


$options = [
    'spinner' => '<div class="button-spinner spinner-border text-primary" role="status"><span class="visually-hidden">Loading...</span></div>',
    'baseUrl' => Yii::$app->request->baseUrl,
    'language' => Yii::$app->language,
    'cryptURL' => Url::to(['/wallet/crypt']),
];
$this->registerJs(
    "var yiiOptions = ".\yii\helpers\Json::htmlEncode($options).";",
    View::POS_HEAD,
    'yiiOptions'
);


$wallet_spawn = <<<JS

$(function () {
    'use strict';

    var seed = null;

    var wizardForm = document.querySelector('#wizard-form');
    var submitButton = document.querySelector('.seed-submit');

    // nuove chiavi: mostra le 12 parole e ne fa riscrivere 3 a caso; il wallet si crea solo dopo la verifica
    var panels = {
        choice: document.querySelector('[data-seed-choice]'),
        backup: document.querySelector('[data-seed-backup]'),
        check: document.querySelector('[data-seed-check]'),
    };
    var asked = [];
    function showPanel(name) {
        Object.keys(panels).forEach(function (key) { panels[key].hidden = key !== name; });
    }
    function pickWords(count, total) {
        var picked = [];
        var random = new Uint32Array(1);
        while (picked.length < count) {
            window.crypto.getRandomValues(random);
            var index = random[0] % total;
            if (picked.indexOf(index) === -1) picked.push(index);
        }
        return picked.sort(function (a, b) { return a - b; });
    }

    submitButton.addEventListener('click', function(event){
        event.preventDefault();
        event.stopPropagation();
        if (submitButton.disabled) return;
        submitButton.disabled = true;

        newWallet().then(function (generated) {
            var list = document.querySelector('[data-seed-words]');
            list.textContent = '';
            generated.split(' ').forEach(function (word) {
                var item = document.createElement('li');
                item.textContent = word;
                list.appendChild(item);
            });
            showPanel('backup');
        });
    });

    document.querySelector('[data-seed-written]').addEventListener('click', function () {
        var words = seed.split(' ');
        asked = pickWords(3, words.length);
        var fields = document.querySelector('[data-seed-check-fields]');
        var label = document.querySelector('[data-seed-field-label]').innerHTML;
        fields.textContent = '';
        asked.forEach(function (index) {
            var id = 'seed-check-' + index;
            var group = document.createElement('div');
            group.className = 'mb-3';
            var caption = document.createElement('label');
            caption.className = 'form-label';
            caption.htmlFor = id;
            caption.textContent = $('<div>').html(label).text().replace('__N__', String(index + 1));
            var input = document.createElement('input');
            input.type = 'text';
            input.id = id;
            input.className = 'form-control no-copypaste';
            input.autocomplete = 'off';
            input.spellcheck = false;
            input.setAttribute('autocapitalize', 'none');
            input.dataset.seedIndex = String(index);
            group.appendChild(caption);
            group.appendChild(input);
            fields.appendChild(group);
        });
        document.querySelector('[data-seed-check-error]').hidden = true;
        showPanel('check');
        fields.querySelector('input').focus();
    });

    document.querySelector('[data-seed-show]').addEventListener('click', function () { showPanel('backup'); });

    document.querySelector('[data-seed-confirm]').addEventListener('click', function (event) {
        var button = event.currentTarget;
        var words = seed.split(' ');
        var ok = Array.prototype.every.call(document.querySelectorAll('[data-seed-index]'), function (input) {
            return input.value.trim().toLowerCase() === words[Number(input.dataset.seedIndex)];
        });
        if (!ok) {
            document.querySelector('[data-seed-check-error]').hidden = false;
            return;
        }
        if (button.disabled) return;
        button.disabled = true;
        button.innerHTML = yiiOptions.spinner;
        // password per criptare il seed
        var password = generateEntropy(64);
        initializeVault(password, seed);
    });


    /*
     * questa funzione genera il nuovo seed del wallet
     */
    var newWallet = async function() {
        seed = WalletKeys.newSeed();
        return seed;
    }

    // SIP-045: chiave e seed cifrati qui con la password casuale del wallet (Web3 Secret Storage, BIP44);
    // al server vanno solo la password, che torna cifrata e legata all'utente, e poi l'indirizzo
    function initializeVault(password, seed) {
    	$.ajax({
    		url: yiiOptions.cryptURL,
    		type: "POST",
    		data: {
				'pass': password
    		},
    		dataType: "json",
    		success:function(data){
                var wallet = WalletKeys.fromSeed(seed);
                var walletPost = {
                    id			: wallet.address, // id of indexedDB
                    id_user		: data.cryptediduser,
                    prv_pas		: data.cryptedpass,
                    keystore	: WalletKeys.lock(wallet, password, true),
                };
                clearAllData('wallet')
                .then(function () { return writeData('wallet', walletPost); })
                // il seed è dentro il keystore: nessuna copia a parte
                .then(function () { return clearAllData('mseed'); })
                .then(function () {
                    $('#wizardwalletform-address').val(wallet.address);
                    saveOnDesktop();
                    setTimeout(function(){
                        wizardForm.submit();
                    }, 50);
                });
    		},
    		error: function(j){
    		}
    	});
    }

    // chiede di salvare l'applicazione sulla home
    function saveOnDesktop() {
    	if (deferredPrompt) {
    		deferredPrompt.prompt();
    		deferredPrompt.userChoice.then(function(choiceResult) {
    			if (choiceResult.outcome === 'dismissed') {
    			} else {
    			}
    		});
    		deferredPrompt = null;
    	}
    }

});

JS;

$this->registerJs(
    $wallet_spawn,
    View::POS_READY, //POS_END
    'wallet_spawn'
);
