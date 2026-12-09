/**
 * Tastierino PIN a tutto schermo: cinque pallini, tasti grandi, barra di esito (.easy-numpad-output).
 * handler: funzione per le cifre (easypin | easypinconfirm); del/clear: argomenti delle funzioni di cancellazione.
 */
function pinPad(handler, delConfirm, clearReset) {
	var dots = '';
	for (var i = 0; i < 5; i++) dots += '<i class="fa fa-circle easy-dot-' + i + '" aria-hidden="true"></i>';
	// azioni con attributi data-* e un solo gestore delegato: nessun onclick inline (Content-Security-Policy, SIP-045)
	var keys = '';
	[1, 2, 3, 4, 5, 6, 7, 8, 9].forEach(function (n) {
		keys += '<button type="button" class="wallet-pin-key" data-pin-handler="' + handler + '" data-pin-digit="' + n + '">' + n + '</button>';
	});
	keys += '<button type="button" class="wallet-pin-key wallet-pin-key-text clear" data-pin-clear="' + (clearReset === 'false' ? 'false' : 'true') + '" aria-label="Clear">C</button>'
		+ '<button type="button" class="wallet-pin-key" data-pin-handler="' + handler + '" data-pin-digit="0">0</button>'
		+ '<button type="button" class="wallet-pin-key wallet-pin-key-text del" data-pin-del="' + delConfirm + '" aria-label="Delete"><i class="fas fa-backspace" aria-hidden="true"></i></button>';
	return '<div class="easy-numpad-frame wallet-pin" id="easy-numpad-frame">'
		+ '<div class="wallet-pin-dots" aria-live="polite">' + dots + '</div>'
		+ '<div class="easy-numpad-output alert-dark" aria-hidden="true"></div>'
		+ '<p class="pin_password_em_ invalid-feedback text-center" role="alert"></p>'
		+ '<div class="wallet-pin-keys">' + keys + '</div>'
		+ '</div>';
}

var pin_numpad = pinPad('easypin', 'false', '');
var pin_confirm_numpad = pinPad('easypinconfirm', 'true', 'false');
var pin_ask_numpad = pinPad('easypinconfirm', 'true', 'false');

var pinHandlers = { easypin: function (n) { easypin(n); }, easypinconfirm: function (n) { easypinconfirm(n); } };
$(document).on('click', '[data-pin-digit]', function (e) {
	e.preventDefault();
	e.stopPropagation();
	var handler = pinHandlers[this.getAttribute('data-pin-handler')];
	if (handler) handler(Number(this.getAttribute('data-pin-digit')));
});
$(document).on('click', '[data-pin-clear]', function (e) {
	e.preventDefault();
	e.stopPropagation();
	easy_pin_clear(this.getAttribute('data-pin-clear') !== 'false');
});
$(document).on('click', '[data-pin-del]', function (e) {
	e.preventDefault();
	e.stopPropagation();
	easy_pin_del(this.getAttribute('data-pin-del') === 'true');
});

navigator.vibrate = navigator.vibrate || navigator.webkitVibrate || navigator.mozVibrate || navigator.msVibrate;

function easypin(num) {
	var pinDigits = 4; //in tutto richiede 5 cifre

  if (navigator.vibrate){
    navigator.vibrate(60);
  }
  var pin = $('#pin_password').val();

	if (pin.length <= pinDigits){
		//$('.easy-numpad-output').append('*');
		$('.easy-dot-'+pin.length).addClass('filled');
		$('#pin_password').val( pin + num );
	}
	if (pin.length == pinDigits){
		// PIN completo: chi lo usa fuori dal profilo (es. master seed) ascolta questo evento
		$(document).trigger('wallet:pin-complete');
		$('#pinNewButton').prop('disabled', false);
		$('#pinNewButton').removeClass('disabled');
		$('.easy-numpad-output').removeClass('alert-dark').addClass('alert-primary');
	}
}

// cancella un singolo carattere del pin
function easy_pin_del(confirm=false) {
		if (navigator.vibrate){
		navigator.vibrate(60);
	}

	$('#pinNewButton').prop('disabled', true);
	$('#pinNewButton').addClass('disabled');
	$(document).trigger('wallet:pin-incomplete');

	$('.invalid-feedback').hide().text('');

	if (confirm){
		var input = 'pin_password_confirm';
	}else{
		var input = 'pin_password';
	}
	var pin_password = $('#'+input).val();
  	var pin_password_deleted = pin_password.slice(0, -1);


	$('.easy-dot-'+pin_password_deleted.length).removeClass('filled');

	$('.easy-numpad-output').removeClass('alert-primary');
	$('.easy-numpad-output').removeClass('alert-danger');
	$('.easy-numpad-output').addClass('alert-dark');

	$('#'+input).val(pin_password_deleted);
}

//svuota il contenuto del pin
function easy_pin_clear(reset=true) {

	if (navigator.vibrate){
    navigator.vibrate(60);
  }
	//$('.easy-numpad-output').text('');
	for (var i = 0; i < 5; i++){
		$('.easy-dot-'+i).removeClass('filled');
	}

	$('.easy-numpad-output').removeClass('alert-primary');
	$('.easy-numpad-output').removeClass('alert-danger');
	$('.easy-numpad-output').addClass('alert-dark');
	$('.invalid-feedback').hide().text('');

	$('.pin_password_em_').text('');
	$('#pin_password_confirm').val('');
	$(document).trigger('wallet:pin-incomplete');

	if (reset){
		$('#pin_password').val('');
	}
}

// elimina il numpad dalla pagina
function dropNumpad(reset=false){
	$('.easy-numpad-frame').remove();
	if (typeof pincode !== 'undefined') {
		pincode.cryptedPin = null;
	}
	if (reset){
		$('.pin_password_em_').text('');
		$('#pin_password').val('');
		$('#pin_password_confirm').val('');
	}
}

function easypinconfirm(num) {
	var pinDigits = 4; //in tutto richiede 5 cifre

  if (navigator.vibrate) {
    navigator.vibrate(60);
  }
  var pin = $('#pin_password_confirm').val();

	if (pin.length <= pinDigits){
		$('.easy-dot-'+pin.length).addClass('filled');
		$('#pin_password_confirm').val( pin + num );
	}
	if (pin.length == pinDigits){
		// richiesta del PIN salvato: verifica sul server
		if (typeof pincode !== 'undefined' && pincode.cryptedPin) {
			pincode.verify($('#pin_password_confirm').val()).then(setPinResult);
			return;
		}
		// impostazione nuovo PIN: confronto tra le due digitazioni dell'utente
		setPinResult($('#pin_password').val() == $('#pin_password_confirm').val());
	}
}

// abilita i pulsanti di conferma se il PIN e corretto, altrimenti mostra l'errore
function setPinResult(valid) {
	var buttons = ['#pinVerifyButton', '#pinRequestButton', '#pinRemoveButton'];
	buttons.forEach(function (id) {
		$(id).prop('disabled', !valid);
		$(id).toggleClass('disabled', !valid);
	});
	if (!valid) {
		$('.pin_password_em_').show();
		$('.pin_password_em_').text(typeof yiiGlobalOptions !== 'undefined' && yiiGlobalOptions.pinWrong ? yiiGlobalOptions.pinWrong : 'PIN is wrong!');
		$('.easy-numpad-output').removeClass('alert-dark').addClass('alert-danger');
		return false;
	}
	$('.easy-numpad-output').removeClass('alert-dark').addClass('alert-primary');
	return true;
}
