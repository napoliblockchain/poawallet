/**
 * Elenco notifiche: eliminazione delle righe selezionate, con conferma nel modale #messagesDeleteModal.
 */
$(function () {
    "use strict";

    var modalEl = document.getElementById("messagesDeleteModal");
    var button = document.querySelector("[data-messages-delete]");
    if (!modalEl || !button) {
        return;
    }
    var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    var confirmButton = modalEl.querySelector("[data-messages-delete-confirm]");
    var error = modalEl.querySelector("[data-messages-delete-error]");

    // righe spuntate lette dal DOM (data-key della riga): non dipende dall'avvio di yiiGridView,
    // che con i file a fine pagina parte dopo questo script
    function selectedKeys() {
        return $("#notifications-form input[name='id[]']:checked").map(function () {
            return String($(this).closest("tr").data("key"));
        }).get();
    }

    function refreshButton() {
        button.disabled = selectedKeys().length === 0;
    }

    $(document).on("change", "#notifications-form input[name='id[]']", refreshButton);
    refreshButton();

    button.addEventListener("click", function () {
        if (selectedKeys().length === 0) {
            return;
        }
        error.classList.add("d-none");
        confirmButton.disabled = false;
        modal.show();
    });

    confirmButton.addEventListener("click", function () {
        confirmButton.disabled = true;
        $.ajax({
            url: button.getAttribute("data-messages-delete"),
            type: "POST",
            data: { keys: selectedKeys() },
            dataType: "json",
        }).done(function (response) {
            if (response && response.success) {
                location.reload();
                return;
            }
            error.classList.remove("d-none");
            confirmButton.disabled = false;
        }).fail(function () {
            error.classList.remove("d-none");
            confirmButton.disabled = false;
        });
    });
});
