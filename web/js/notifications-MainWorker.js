/**
 * Elenco notifiche: letto all'apertura della pagina e a ogni evento "notify" del flusso in tempo reale
 * (wallet-sync.js, che senza flusso lo richiama ogni 30 secondi).
 */

var notify;

$(function () {
    "use strict";

    function playSound() {
        if (!yiiGlobalOptions || !yiiGlobalOptions.urlSoundNotification) {
            return;
        }
        var audio = new Audio(yiiGlobalOptions.urlSoundNotification);
        audio.play().catch(function () {
            return null;
        });
    }

    function playAlarm() {
        if (navigator.vibrate) {
            navigator.vibrate(60);
        }
        playSound();
    }

    notify = {
        handleResponse: function (response) {
            if (response.playAlarm === true) {
                playAlarm();
            } else if (response.playSound === true) {
                playSound();
            }

            $("#quantity_notify").html(response.countedUnread || 0);
            $(".notification-list").html(response.htmlTitle || "");
            $(".notification-list").append(response.htmlContent || "");

            if ((response.countedUnread || 0) > 0) {
                $("#quantity_circle").fadeIn(300).show();
            } else {
                $("#quantity_circle").hide();
            }
        },
        openAllEnvelopes: async function () {
            try {
                var response = await $.ajax({
                    url: "/backend/update-all-news",
                    type: "POST",
                    dataType: "json",
                    beforeSend: function () {
                        $("[data-notify-read-all]").prop("disabled", true).html(yiiGlobalOptions.spinner);
                    },
                });
                if (response && response.success) {
                    $("#quantity_circle").hide();
                    notify.refresh();
                    $(".wallet-notify-unread").removeClass("wallet-notify-unread")
                        .find(".fw-bold").removeClass("fw-bold").end().find(".badge-empty").remove();
                }
            } catch (e) {
                console.log("[notify] update-all-news error", e);
            }
        },
        // segna letta la notifica e poi apre il suo link (anche se la chiamata fallisce: il link resta valido)
        openEnvelope: async function (idNotification, url) {
            try {
                await $.ajax({
                    url: "/backend/update-single-news",
                    type: "POST",
                    data: { id_notification: idNotification },
                    dataType: "json",
                });
            } catch (e) {
                console.log("[notify] update-single-news error", e);
            }
            if (url && url !== "#") {
                location.href = url;
            } else {
                notify.refresh();
            }
        },
    };

    notify.refresh = function () {
        $.ajax({ url: "/backend/notify", type: "GET", dataType: "json" })
            .done(notify.handleResponse)
            .fail(function () { return null; });
    };
    // pannello ed elenco messaggi: righe e "segna tutti" senza gestori inline
    $(document).on("click", "[data-notify-id]", function (e) {
        e.preventDefault();
        notify.openEnvelope(parseInt(this.getAttribute("data-notify-id"), 10), this.getAttribute("href"));
    });
    $(document).on("click", "[data-notify-read-all]", function (e) {
        e.preventDefault();
        notify.openAllEnvelopes();
    });
    notify.refresh();
});
