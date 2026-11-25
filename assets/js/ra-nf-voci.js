/* (c) 2026 RadarWave di Gianluca Sordiglioni - www.radarwave.it */
/* RadarAddress for Ninja Forms — la verifica delle voci già ricevute, nella scheda del modulo: il
   server dice quali voci, il browser manda i lotti, prima le email, poi gli indirizzi e i telefoni, uno per volta (il
   freno dell'API è di 10 lotti al minuto) e segue l'avanzamento finché non finisce. Un lotto fermato dal
   freno si ripete da solo; il credito che finisce ferma tutto e propone il pacchetto.
   Niente alert/confirm e niente doppio clic: un clic fa quello che il bottone dice. */
(function ($) {
    'use strict';
    if (!window.radaraddressNfVoci) return;
    var cfg = window.radaraddressNfVoci, T = cfg.testi || {};
    var PAUSA = 7000, ATTESA_FRENO = 30000, RIPROVE = 4;
    var conti = { email: {}, indirizzi: {}, telefoni: {} }, etichette = { email: {}, indirizzi: {}, telefoni: {} };

    function stato(testo) { $('#ra-voci-stato').text(testo); }
    function pacchetto(url) {
        if (url) $('#ra-voci-stato').append(' ', $('<a target="_blank" rel="noopener">').attr('href', url).text(T.pacchetto));
    }
    function fmt(testo, a, b) { return String(testo).replace('%1$s', a).replace('%2$s', b).replace('%s', a); }
    /* i conteggi come «etichetta: numero» */
    function mostraConti() {
        var righe = [];
        $.each({ email: T.email, indirizzi: T.indirizzi, telefoni: T.telefoni }, function (k, nome) {
            var p = [];
            $.each(conti[k], function (s, n) { p.push((etichette[k][s] || s) + ': ' + n); });
            if (p.length) righe.push(nome + ' — ' + p.join(' · '));
        });
        $('#ra-voci-conti').text(righe.join(' | '));
    }
    function chiama(dati) {
        return $.post(cfg.ajax, $.extend({ nonce: cfg.nonce, form_id: cfg.form }, dati));
    }
    function fine() { $('#ra-voci-avvia').prop('disabled', false); }

    /* un lotto di una fase: il freno lo ripete, ogni altro errore ferma tutto */
    function lotto(ids, fase, riprove, avanti, ferma) {
        chiama({ action: 'radaraddress_nf_voci_lotto', fase: fase, ids: ids.join(',') }).done(function (r) {
            var d = r && r.data ? r.data : {};
            if (d.errore === 'rate_limited' && riprove < RIPROVE) {
                stato(T.attesa);
                setTimeout(function () { lotto(ids, fase, riprove + 1, avanti, ferma); }, ATTESA_FRENO);
                return;
            }
            if (!r || !r.success || d.errore) { ferma(d.testo || T.errore, d.pacchetto); return; }
            $.extend(etichette[fase], d.etichette || {});
            $.each(d.conteggi || {}, function (s, n) { conti[fase][s] = (conti[fase][s] || 0) + n; });
            mostraConti();
            avanti();
        }).fail(function () { ferma(T.errore); });
    }

    function lavora(ids, passo) {
        var fatte = 0;
        function prossimo() {
            if (fatte >= ids.length) { stato(fmt(T.avanzamento, ids.length, ids.length)); fine(); return; }
            var parte = ids.slice(fatte, fatte + passo);
            var ferma = function (testo, url) { stato(fmt(T.avanzamento, fatte, ids.length) + ' — ' + testo); pacchetto(url); fine(); };
            stato(fmt(T.avanzamento, fatte, ids.length));
            lotto(parte, 'email', 0, function () {
                setTimeout(function () {
                    lotto(parte, 'indirizzi', 0, function () {
                        setTimeout(function () {
                            lotto(parte, 'telefoni', 0, function () {
                                fatte += parte.length;
                                stato(fmt(T.avanzamento, fatte, ids.length));
                                if (fatte >= ids.length) { fine(); return; }
                                setTimeout(prossimo, PAUSA);
                            }, ferma);
                        }, ids.length > passo ? PAUSA : 0);
                    }, ferma);
                }, ids.length > passo ? PAUSA : 0);
            }, ferma);
        }
        prossimo();
    }

    $(document).on('click', '#ra-voci-avvia', function () {
        $('#ra-voci-avvia').prop('disabled', true);
        conti = { email: {}, indirizzi: {}, telefoni: {} };
        $('#ra-voci-conti').text(''); stato('');
        chiama({ action: 'radaraddress_nf_voci_prepara', chi: $('#ra-voci-chi').val(), ordine: $('#ra-voci-ordine').val(), quanti: $('#ra-voci-quanti').val() }).done(function (r) {
            var d = r && r.data ? r.data : {};
            var ids = d.ids || [];
            if (!r || !r.success) { stato(d.msg || T.errore); fine(); return; }
            if (!ids.length) { stato(T.nessuna); fine(); return; }
            /* il credito non copre tutto: la parte o il pacchetto, e decide chi gestisce il modulo */
            if (d.avviso) {
                stato(d.avviso); pacchetto(d.pacchetto);
                if (d.copre > 0) {
                    $('#ra-voci-stato').append(' ', $('<button type="button" class="button button-small">').text(fmt(T.solo_parte, d.copre)).on('click', function () {
                        lavora(ids.slice(0, d.copre), d.lotto);
                    }));
                } else { fine(); }
                return;
            }
            lavora(ids, d.lotto);
        }).fail(function () { stato(T.errore); fine(); });
    });
})(jQuery);
