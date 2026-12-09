<?php

use yii\helpers\Url;
use yii\web\View;

$options = [
    'invalidSeedMessage' => Yii::t('app','Invalid seed!'),
    'validSeedMessage' => Yii::t('app','Seed is correct!'),
    'spinner' => '<div class="button-spinner spinner-border text-primary" role="status"><span class="visually-hidden">Loading...</span></div>',
    'baseUrl' => Yii::$app->request->baseUrl,
    'language' => Yii::$app->language,
    'cryptURL' => Url::to(['/wallet/crypt']),
    // ...
];
$this->registerJs(
    "var yiiOptions = ".\yii\helpers\Json::htmlEncode($options).";",
    View::POS_HEAD,
    'yiiOptions'
);



$wallet_restore = <<<JS

	var seed = null;

    var wizardForm = document.querySelector('#wizard-form');
    var submitButton = document.querySelector('.seed-submit');
    var seedField = document.querySelector('#restore-seed');

    // evita di copiare e incollare il seed
    $('.no-copypaste').bind('copy paste cut drag drop', function (e) {
      e.preventDefault();
    });

    // controlla il seed inserito
    seedField.addEventListener('input', function(e) {
        var insertedSeed = WalletKeys.normalizeSeed(e.target.value);
        if (!WalletKeys.isValidSeed(insertedSeed)) {
          $('#seed-error').removeClass('alert-success').addClass('alert-danger');
          $('#seed-error').show().text(yiiOptions.invalidSeedMessage);
          return;
        }
        $('#seed-error').removeClass('alert-danger');
        $('#seed-error').addClass('alert-success');
        $('#seed-error').show().text(yiiOptions.validSeedMessage);
        $('#seed-submit').prop('disabled', false);
        $('#seed-submit').removeClass('disabled');
    });

    submitButton.addEventListener('click', function(event){
  		event.preventDefault();
  		event.stopPropagation();

		seed = WalletKeys.normalizeSeed($('#restore-seed').val());
  		if (!WalletKeys.isValidSeed(seed)) {
  			$('#seed-error').removeClass('alert-success').addClass('alert-danger').show().text(yiiOptions.invalidSeedMessage);
  			return;
  		}
  		$('.seed-submit').html(yiiOptions.spinner);
  		$('#seed-error').hide().text('');

  		// la password viene generata in automatico dal sistema di 32 caratteri
  		var password = generateEntropy(64);

  		initializeVault(password,seed);
  	});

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

JS;

$this->registerJs(
    $wallet_restore,
    View::POS_READY, //POS_END
    'wallet_restore'
);
