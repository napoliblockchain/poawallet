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

    function selectedKeys() {
        return $("#notifications-form").yiiGridView("getSelectedRows");
    }

    function refreshButton() {
        button.disabled = selectedKeys().length === 0;
    }

    $(document).on("change", "#notifications-form input[type=checkbox]", refreshButton);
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
