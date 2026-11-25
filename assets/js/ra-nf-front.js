/**
 * RadarAddress for Ninja Forms — l'aggancio del widget ai campi di un modulo.
 *
 * Ninja Forms disegna i campi in JavaScript, con id="nf-field-<id>", dopo il caricamento della pagina: il
 * plugin scrive accanto al contenitore un elemento nascosto con la configurazione, e qui si aspetta che
 * la via compaia. La nazione viaggia in un input nascosto con l'ISO2: dal campo del modulo (ISO2 o nome
 * del paese), o fissa per il modulo, o predefinita; il widget legge quello. Alla selezione il record
 * firmato dal proxy va negli `extra` dell'invio: il server lo riusa senza richiamare l'API se i campi
 * coincidono ancora.
 *
 * Il widget (ra-suggerisci.js) è la copia del master di RadarAddress: nessuna regola per paese qui.
 *
 * (c) 2026 RadarWave di Gianluca Sordiglioni - www.radarwave.it
 */
(function () {
    'use strict';
    if (!window.RadaraddressSuggerisci) return;
    var nativeSet = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set;

    /* scrittura che Ninja Forms vede: setter nativo + input + change (il modello del campo si aggiorna al change) */
    function scrivi(el, v) {
        if (!el) return;
        if (el.tagName === 'INPUT' && nativeSet) nativeSet.call(el, v); else el.value = v;
        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
    }
    function campo(id) { return id ? document.getElementById('nf-field-' + id) : null; }
    function sel(id) { return campo(id) ? '#nf-field-' + id : undefined; }

    /* il valore del campo nazione → ISO2: il codice com'è, o il nome del paese cercato fra quelli in servizio */
    function iso2(cfg, valore) {
        var v = String(valore || '').trim();
        if (!v) return '';
        if (/^[A-Za-z]{2}$/.test(v)) return v.toUpperCase();
        var nomi = cfg.nomi || {};
        for (var k in nomi) if (String(nomi[k]).toLowerCase() === v.toLowerCase()) return k;
        return '';
    }

    /* il record firmato negli extra dell'invio (null = si toglie) */
    function salva(fid, res) {
        if (!window.nfRadio) return;
        var c = window.nfRadio.channel('form-' + fid);
        if (res && res.ra_signed) {
            c.request('add:extra', 'radaraddress_sel', String(res.ra_signed));
            c.request('add:extra', 'radaraddress_sig', String(res.ra_signature || ''));
        } else {
            c.request('remove:extra', 'radaraddress_sel');
            c.request('remove:extra', 'radaraddress_sig');
        }
    }

    function aggancia(el) {
        if (el.dataset.raSugg === '1') return;
        var cfg;
        try { cfg = JSON.parse(el.getAttribute('data-radaraddress') || ''); } catch (e) { return; }
        if (!cfg || !cfg.campi) return;
        var c = cfg.campi, fid = el.getAttribute('data-radaraddress-nf'), via = campo(c.indirizzo);
        if (!via) return;   /* il modulo non è ancora disegnato: si riprova quando compare */
        el.dataset.raSugg = '1';

        /* la nazione: un input nascosto con l'ISO2, aggiornato dal campo del modulo con un change nativo
           (il widget lo ascolta per aprire una sessione nuova) */
        var naz = document.createElement('input');
        naz.type = 'hidden'; naz.id = 'ra-nf-nazione-' + fid;
        el.appendChild(naz);
        var campoNaz = campo(c.nazione);
        function sincronizza(notifica) {
            var v = (campoNaz && iso2(cfg, campoNaz.value)) || cfg.nazioneFissa || cfg.paeseDefault || '';
            if (naz.value === v) return;
            naz.value = v;
            if (notifica) naz.dispatchEvent(new Event('change', { bubbles: true }));
        }
        sincronizza(false);
        if (campoNaz) campoNaz.addEventListener('change', function () { sincronizza(true); });

        var opz = {
            url: cfg.url,
            lingua: cfg.lingua,
            correggiAlBlur: !!cfg.correggiAlBlur,
            modulo: cfg.modulo || '',
            campi: { indirizzo: '#nf-field-' + c.indirizzo, nazione_iso2: '#' + naz.id },
            scriviCampo: scrivi,
            onSeleziona: function (res) { salva(fid, res); setTimeout(function () { el.dataset.raScelta = '1'; }, 50); }
        };
        if (sel(c.cap)) opz.campi.cap = sel(c.cap);
        if (sel(c.localita)) opz.campi.localita = sel(c.localita);
        /* il campo State di Ninja Forms è un menu degli Stati americani: la provincia si scrive solo in un campo di testo */
        var prov = campo(c.provincia);
        if (prov && prov.tagName === 'INPUT') opz.campi.provincia = sel(c.provincia);
        RadaraddressSuggerisci.attacca(opz);

        /* la via modificata a mano dopo la selezione: il record non vale più (il server lo confronterebbe comunque) */
        via.addEventListener('input', function () { if (el.dataset.raScelta === '1') { el.dataset.raScelta = ''; salva(fid, null); } });
        /* invio riuscito: il record non vale più */
        if (window.nfRadio) window.nfRadio.channel('forms').on('submit:response', function () { salva(fid, null); });
    }

    function tutti() { document.querySelectorAll('[data-radaraddress-nf]').forEach(aggancia); }
    function avvia() {
        tutti();
        /* i campi compaiono dopo: si aggancia appena la via c'è */
        if (window.MutationObserver) new MutationObserver(function () { tutti(); }).observe(document.body, { childList: true, subtree: true });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', avvia); else avvia();
})();
