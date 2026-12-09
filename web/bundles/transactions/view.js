/**
 * Dettaglio transazione in attesa: "Verifica stato" rilegge la ricevuta sulla chain e ricarica la pagina.
 */
$(function () {
    "use strict";

    var button = document.querySelector("[data-trans-check]");
    if (!button) {
        return;
    }
    button.addEventListener("click", function () {
        button.disabled = true;
        $.ajax({ url: button.getAttribute("data-trans-check"), type: "POST", dataType: "json" })
            .always(function () {
                location.reload();
            });
    });
});
