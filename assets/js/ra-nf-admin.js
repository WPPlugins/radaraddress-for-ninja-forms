/* (c) 2026 RadarWave di Gianluca Sordiglioni - www.radarwave.it */
/* RadarAddress for Ninja Forms — amministrazione: «Verifica e salva» del token nella pagina
   Ninja Forms → RadarAddress e la descrizione della precisione.
   Niente alert/confirm e niente doppio clic: un clic fa quello che il bottone dice. */
(function ($) {
    'use strict';
    if (!window.radaraddressNfAdmin) return;
    var cfg = window.radaraddressNfAdmin, T = cfg.testi || {};

    $(document).on('click', '#ra-verifica-token', function () {
        var b = $(this), esito = $('#ra-verifica-esito'), prima = b.text();
        b.prop('disabled', true).text(T.verifico);
        $.post(cfg.ajax, {
            action: 'radaraddress_nf_verifica_token', nonce: cfg.nonce,
            token: $('#radaraddress_nf_token_input').val(), servizio: $('#radaraddress_nf_servizio').val()
        }).done(function (r) {
            esito.text(r && r.data && r.data.msg ? r.data.msg : (r.success ? 'OK' : 'Error'))
                 .toggleClass('ra-ko', !r.success).toggleClass('ra-ok', !!r.success);
            if (r.success) {
                $('#radaraddress_nf_token_input').val('');   // il token salvato non resta nel campo
                // il primo collegamento: la pagina si ricarica per mostrare i paesi in servizio
                if (r.data && r.data.paesi && !$('.ra-paesi').length) location.reload();
            }
        }).fail(function () { esito.text(T.errore || 'HTTP error').addClass('ra-ko'); })
          .always(function () { b.prop('disabled', false).text(prima); });
    });

    /* la precisione: la descrizione del livello scelto sotto il menu */
    $(document).on('change', '#radaraddress_nf_precisione', function () {
        $('#radaraddress_nf_precisione_desc').text($(this).find('option:selected').data('desc') || '');
    });

})(jQuery);
