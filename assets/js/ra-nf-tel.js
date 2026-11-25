/**
 * RadarAddress for Ninja Forms — il menu del prefisso internazionale accanto ai campi Phone.
 *
 * Ninja Forms disegna i campi in JavaScript (id="nf-field-<id>") e li ridisegna quando cambiano (un errore, una
 * condizione): il plugin scrive accanto al contenitore un elemento nascosto con i campi Phone, il campo della
 * nazione (o la nazione fissa) e il paese di partenza, e qui il menu si mette accanto al campo ogni volta che il
 * campo compare senza. La scelta resta per campo: un campo ridisegnato ritrova il paese scelto. Il menu si
 * preseleziona dal paese del modulo, poi dal paese predefinito; chi lo cambia a mano lo tiene. Il campo tiene il
 * numero come lo scrive il visitatore; i paesi scelti viaggiano negli `extra` dell'invio (radaraddress_tel) e il
 * server mette il prefisso davanti al numero (un numero con + o 00 resta com'è). Un campo che ha già un menu dei
 * paesi (intl-tel-input di un altro plugin) resta com'è. I nomi dei paesi li dà il browser nella lingua del sito.
 *
 * (c) 2026 RadarWave di Gianluca Sordiglioni - www.radarwave.it
 */
(function () {
    'use strict';
    var G = window.radaraddressNfTel;
    if (!G || !G.prefissi) return;
    var elenco = null;
    /* per modulo: id del campo => {iso, scelto} (sopravvive al ridisegno del campo) */
    var stato = {};

    function nome(iso) {
        try { return new Intl.DisplayNames([G.lingua || document.documentElement.lang || 'en'], { type: 'region' }).of(iso) || iso; } catch (e) { return iso; }
    }
    function paesi() {
        if (elenco) return elenco;
        elenco = Object.keys(G.prefissi).map(function (iso) { return { i: iso, p: String(G.prefissi[iso]), n: nome(iso) }; });
        elenco.sort(function (a, b) { return a.n.localeCompare(b.n); });
        return elenco;
    }
    function prefisso(iso) { return iso && G.prefissi[iso] ? String(G.prefissi[iso]) : ''; }
    /* il valore del campo nazione → ISO2: il codice com'è, o il nome del paese cercato fra quelli in servizio */
    function iso2(cfg, valore) {
        var v = String(valore || '').trim();
        if (!v) return '';
        if (/^[A-Za-z]{2}$/.test(v)) return v.toUpperCase();
        var nomi = cfg.nomi || {};
        for (var k in nomi) if (String(nomi[k]).toLowerCase() === v.toLowerCase()) return k;
        return '';
    }
    /* un campo che ha già un menu dei paesi: intl-tel-input */
    function haGiaMenu(campo) {
        return !!(campo.closest('.iti, .intl-tel-input') || /\biti__tel-input\b/.test(campo.className) || campo.hasAttribute('data-intl-tel-input-id'));
    }
    /* i paesi scelti negli extra dell'invio: {id del campo: ISO2} */
    function extra(fid) {
        if (!window.nfRadio) return;
        var scelti = {}, s = stato[fid] || {};
        for (var id in s) if (s[id].iso) scelti[id] = s[id].iso;
        window.nfRadio.channel('form-' + fid).request('add:extra', 'radaraddress_tel', scelti);
    }
    function paeseModulo(cfg) {
        var c = cfg.nazione ? document.getElementById('nf-field-' + cfg.nazione) : null;
        return (c ? iso2(cfg, c.value) : '') || cfg.nazioneFissa || '';
    }

    function telefono(fid, cfg, id) {
        var campo = document.getElementById('nf-field-' + id);
        if (!campo || campo.tagName !== 'INPUT' || campo.dataset.raTel === '1' || haGiaMenu(campo)) return;
        campo.dataset.raTel = '1';
        stato[fid] = stato[fid] || {};
        var s = stato[fid][id] = stato[fid][id] || { iso: '', scelto: false };
        var menu = document.createElement('select');
        menu.className = 'radaraddress-tel-prefisso';
        menu.setAttribute('aria-label', G.etichetta || 'Phone prefix');
        var vuota = document.createElement('option');
        vuota.value = ''; vuota.textContent = '+ …';
        menu.appendChild(vuota);
        paesi().forEach(function (p) {
            var o = document.createElement('option');
            o.value = p.i; o.textContent = '+' + p.p + ' ' + p.n;
            menu.appendChild(o);
        });
        var gruppo = document.createElement('span');
        gruppo.className = 'radaraddress-tel';
        campo.parentNode.insertBefore(gruppo, campo);
        gruppo.appendChild(menu);
        gruppo.appendChild(campo);
        /* il menu non è un campo di Ninja Forms: il suo change non deve arrivare alla vista del campo */
        menu.addEventListener('change', function (e) {
            e.stopPropagation();
            s.scelto = menu.value !== ''; s.iso = menu.value;
            extra(fid);
        });
        function predefinito() {
            if (!s.scelto) {
                var iso = paeseModulo(cfg);
                if (!prefisso(iso)) iso = cfg.paese || '';
                s.iso = prefisso(iso) ? iso : '';
            }
            menu.value = s.iso;
            extra(fid);
        }
        s.predefinito = predefinito;
        predefinito();
    }

    function aggancia(el) {
        var cfg;
        try { cfg = JSON.parse(el.getAttribute('data-radaraddress-tel') || ''); } catch (e) { return; }
        if (!cfg || !cfg.campi) return;
        var fid = el.getAttribute('data-radaraddress-nf-tel');
        cfg.campi.forEach(function (id) { telefono(fid, cfg, id); });
        /* la nazione del modulo cambiata: i menu non scelti a mano la seguono */
        if (el.dataset.raTelNaz !== '1' && cfg.nazione) {
            el.dataset.raTelNaz = '1';
            document.addEventListener('change', function (e) {
                if (!e.target || e.target.id !== 'nf-field-' + cfg.nazione) return;
                var s = stato[fid] || {};
                for (var id in s) if (s[id].predefinito) s[id].predefinito();
            });
        }
    }
    function tutti() { document.querySelectorAll('[data-radaraddress-nf-tel]').forEach(aggancia); }
    function avvia() {
        tutti();
        /* i campi compaiono dopo e si ridisegnano: il menu torna accanto al campo ogni volta */
        if (window.MutationObserver) new MutationObserver(function () { tutti(); }).observe(document.body, { childList: true, subtree: true });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', avvia); else avvia();
})();
