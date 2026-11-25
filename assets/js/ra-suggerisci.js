/**
 * RadarAddress — widget autocomplete indirizzi (drop-in, nessuna dipendenza).
 *
 * NB: file SPECCHIATO in RadarQuick (frontend/assets/js/ra-suggerisci.js):
 * il master è questo, nel repo RadarAddress — se lo modifichi, ricopia là.
 *
 * Si aggancia al campo indirizzo di un form e suggerisce mentre l'utente
 * digita, interrogando /api/v1/suggerisci.php ATTRAVERSO UN PROXY dello
 * stesso dominio (il token API non deve mai essere nel browser). Alla
 * selezione distribuisce l'indirizzo normalizzato nei campi.
 *
 * Uso:
 *   RASuggerisci.attacca({
 *     url:   '/api/ra-suggerisci.php',              // proxy stesso-dominio
 *     campi: { indirizzo: '#indirizzo', cap: '#cap',
 *              localita: '#citta', provincia: '#provincia',
 *              nazione_iso2: '#nazione_iso2' },       // paese facoltativo
 *     onSeleziona: function (result) { ... },       // opzionale
 *     scriviCampo: function (el, valore) { ... },   // opzionale: come scrivere in un campo
 *                                                   //   (React vuole il setter nativo: plugin WooCommerce)
 *     correggiAlBlur: true,                         // false = niente selezione (pagata) su un
 *                                                   //   indirizzo scritto a mano al blur/cambio città/CAP
 *     lingua: 'en',                                 // una delle tredici lingue del sito; senza, inglese
 *     modulo: 'checkout/billing'                    // facoltativo: quale modulo e dove; senza, «<id o
 *                                                   //   name del form>/<name del campo>»
 *   });
 *
 * Ogni richiesta al proxy porta anche `pagina` (dominio e percorso della pagina, MAI la query
 * né il frammento: possono avere chiavi d'ordine o email) e `modulo`: il proxy li passa all'API
 * nelle intestazioni X-RadarAddress-Form-Page e X-RadarAddress-Form, e nel registro del
 * servizio ogni verifica si ritrova col modulo da cui è partita.
 *
 * Comportamento (misurato e deciso col modello a sessione):
 *   - debounce 150 ms; finché il testo nuovo ESTENDE il vecchio e il superset
 *     ricevuto non era troncato, filtra in RAM senza chiamare il server
 *     (2-3 query per indirizzo, non una per tasto);
 *   - i campi CAP/località/provincia già compilati viaggiano come contesto;
 *   - fase 'nomi' (niente contesto): nomi deduplicati; scelto il nome, si
 *     passa alle località che hanno quella via;
 *   - la selezione finale chiama azione='seleziona' (1 credito, sessione
 *     chiusa) e riempie i campi col record del motore; l'UUID di sessione
 *     viene rigenerato per l'indirizzo successivo.
 *
 * Nazioni (20/09/2026): con `nazione_iso2` diverso da IT il server lavora sulle
 * tabelle del paese, con lo stesso contratto. Il widget NON contiene regole per
 * paese: dove è il numero civico lo dice il server nel campo `letto` (`parsed`)
 * di ogni risposta, e la riga in fondo al popup scrive l'attribuzione del registro.
 * L'API risponde con le chiavi inglesi fuori dall'italiano: `normalizza()` le
 * riporta a quelle italiane, che sono il contratto interno del widget.
 *
 * @author    RadarWave
 * @copyright (c) 2026 RadarWave di Gianluca Sordiglioni - www.radarwave.it
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */
(function () {
    'use strict';

    var DEBOUNCE_MS = 150;
    var MIN_CHIAVE  = 2;      // lettere del nome via prima di interrogare

    function uuid() {
        if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
            var r = Math.random() * 16 | 0;
            return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16);
        });
    }

    function el(sel) {
        return typeof sel === 'string' ? document.querySelector(sel) : (sel || null);
    }

    function stileBase() {
        if (document.getElementById('ra-sugg-css')) return;
        var css = document.createElement('style');
        css.id = 'ra-sugg-css';
        css.textContent =
            '.ra-sugg-pop{position:absolute;z-index:9999;background:var(--ra-sugg-bg,#fff);' +
            'border:1px solid var(--ra-sugg-bordo,#d1d5db);border-radius:8px;' +
            'box-shadow:0 8px 24px rgba(0,0,0,.12);max-height:320px;overflow-y:auto;' +
            'font-size:.92rem;min-width:260px}' +
            '.ra-sugg-riga{padding:8px 12px;cursor:pointer;display:flex;justify-content:space-between;gap:12px}' +
            '.ra-sugg-riga:hover,.ra-sugg-riga.attiva{background:var(--ra-sugg-hover,#f3f4f6)}' +
            '.ra-sugg-riga .ra-sugg-extra{color:#6b7280;font-size:.82rem;white-space:nowrap}' +
            '.ra-sugg-fonte{padding:4px 12px;color:#9ca3af;font-size:.72rem;text-align:right;' +
            'border-top:1px solid #f3f4f6}' +
            '.ra-sugg-hint{position:absolute;z-index:9999;background:#fef3c7;color:#92400e;' +
            'border:1px solid #fcd34d;border-radius:8px;padding:8px 12px;font-size:.85rem;' +
            'box-shadow:0 4px 12px rgba(0,0,0,.08);pointer-events:none}';   // è SOPRA i campi:
            // i clic devono passargli attraverso
        document.head.appendChild(css);
    }

    function attacca(cfg) {
        var campo = el(cfg.campi && cfg.campi.indirizzo);
        if (!campo || !cfg.url) return null;
        stileBase();

        var st = {
            sessione: uuid(),
            timer: null,
            pop: null,
            attiva: -1,
            righe: [],            // suggerimenti mostrati
            ultimaQ: null,        // q dell'ultima risposta server
            ultimaRisposta: null, // superset per il filtro in RAM
            nome: null,           // {id, testo} dopo la scelta di un nome
            chiusa: false,
            hint: null,           // avviso non bloccante sotto al campo
            selezione: null,      // {id, base} dopo la scelta della via:
                                  // da lì si completa il CIVICO, non si
                                  // ripropone la via (e si valida sul
                                  // civicario ANNCSU)
            civValidato: null,    // ultimo civico ri-selezionato, anti-doppione
            scrivendo: false,     // true mentre il widget scrive i campi
            prevCampo: '',        // valore del campo all'ingresso del focus
            letto: null,          // {q, via, civico, cap}: come il server ha letto l'ultimo testo
            civicoPrima: false,   // il server ha letto il civico DAVANTI alla via (FR, IE…)
            attribution: '',      // l'attribuzione del registro, nel piè del popup
            seq: 0                // progressivo delle richieste: una risposta in ritardo non sovrascrive l'ultima
        };

        /* Le chiavi inglesi dell'API (fuori dall'italiano) → quelle italiane del
           contratto interno del widget: risposta, righe, `letto`, il record. */
        var EN_RISPOSTA = { hints: 'suggerimenti', phase: 'fase', parsed: 'letto', truncated: 'troncato',
                            supported: 'supportato', available: 'disponibile', exists: 'esiste' };
        var EN_RIGA  = { name: 'nome', municipality: 'comune', hamlet: 'frazione', province: 'provincia',
                         street_type: 'dug', n_municipalities: 'n_comuni', house_number: 'civico',
                         suffix: 'esponente', source: 'fonte', type: 'tipo' };
        var EN_TIPO  = { street: 'via', name: 'nome', municipality: 'comune', house_number: 'civico' };
        var EN_FASE  = { streets: 'vie', names: 'nomi', cities: 'localita', municipalities: 'comuni',
                         house_numbers: 'civici', waiting: 'attesa', unsupported: 'non_supportata' };
        var EN_LETTO = { street: 'via', house_number: 'civico', postcode: 'cap' };
        var EN_NORM  = { address: 'indirizzo', postcode: 'cap', city: 'localita', province: 'provincia' };
        function rinomina(o, mappa) {
            if (!o || typeof o !== 'object') return o;
            var out = {};
            for (var k in o) out[mappa[k] || k] = o[k];
            return out;
        }
        function normalizza(d) {
            if (!d || typeof d !== 'object' || !('hints' in d || 'phase' in d || 'parsed' in d || (d.result && d.result.normalized))) return d;
            d = rinomina(d, EN_RISPOSTA);
            if (d.fase && EN_FASE[d.fase]) d.fase = EN_FASE[d.fase];
            if (d.letto) d.letto = rinomina(d.letto, EN_LETTO);
            if (d.suggerimenti) d.suggerimenti = d.suggerimenti.map(function (s) {
                s = rinomina(s, EN_RIGA);
                if (s.tipo && EN_TIPO[s.tipo]) s.tipo = EN_TIPO[s.tipo];
                return s;
            });
            if (d.result) {
                var r = d.result;
                if (r.normalized) { r.normalizzato = rinomina(r.normalized, EN_NORM); }
                if (r.outcome !== undefined && r.esito === undefined) r.esito = r.outcome;
                if (r.notes !== undefined && r.note === undefined) r.note = r.notes;
            }
            return d;
        }

        function valore(nomecampo) {
            var e = el(cfg.campi[nomecampo]);
            return e ? e.value.trim() : '';
        }
        /* OGNI scrittura in un campo passa di qui: chi ci aggancia a un form React
           (il plugin WooCommerce) passa cfg.scriviCampo col setter nativo, altrimenti
           React non vede il valore nuovo */
        function assegna(e, v) {
            if (typeof cfg.scriviCampo === 'function') cfg.scriviCampo(e, v);
            else e.value = v;
        }
        function scriviIndirizzo(v) { assegna(campo, v); }
        function scrivi(nomecampo, v) {
            var e = el(cfg.campi[nomecampo]);
            if (e && v !== undefined && v !== null && v !== '') {
                assegna(e, v);
                e.dispatchEvent(new Event('change', { bubbles: true }));
            }
        }
        // Alla SELEZIONE i campi si sovrascrivono SEMPRE, anche a vuoto: il
        // CAP dell'indirizzo di prima non deve sopravvivere a quello nuovo
        // (successo: selezione a Milano → 20124, poi cambio in Bollate e il
        // 20124 restava lì, accanto a "Bollate").
        function scriviForza(nomecampo, v) {
            var e = el(cfg.campi[nomecampo]);
            if (!e) return;
            st.scrivendo = true;                      // scrittura del widget: i
            assegna(e, (v === undefined || v === null) ? '' : v);   // listener sui
            e.dispatchEvent(new Event('change', { bubbles: true })); // campi non
            st.scrivendo = false;                     // devono reagirci
        }

        /* «KØBENHAVN» → «København»: la forma leggibile di un campo città, non l'etichetta postale */
        function titolo(t) {
            return String(t).toLowerCase().replace(/(^|[\s\-'’(])(\S)/gu, function (m, p, c) { return p + c.toUpperCase(); });
        }

        function chiudiPopup() {
            if (st.pop) { st.pop.remove(); st.pop = null; }
            st.righe = []; st.attiva = -1;
        }

        /* avviso non bloccante sotto al campo (es. civico mancante): sparisce
           al prossimo tasto o dopo qualche secondo */
        function avvisa(msg) {
            if (st.hint) { st.hint.remove(); st.hint = null; }
            if (!msg) return;
            var h = document.createElement('div');
            h.className = 'ra-sugg-hint';
            h.textContent = msg;
            var r = campo.getBoundingClientRect();
            h.style.left = (r.left + window.scrollX) + 'px';
            h.style.top  = (r.bottom + window.scrollY + 2) + 'px';
            h.style.minWidth = r.width + 'px';
            document.body.appendChild(h);
            st.hint = h;
            setTimeout(function () { if (st.hint === h) { h.remove(); st.hint = null; } }, 8000);
        }

        function etichetta(s) {
            if (s.tipo === 'civico') {
                return { t: s.label, x: '' };
            }
            if (s.tipo === 'nome') {
                return { t: (s.dug ? s.dug + ' ' : '') + s.nome,
                         x: MSG_IN_COMUNI.replace('%d', Number(s.n_comuni).toLocaleString(LOCALE)) };
            }
            // la zona che ripete il comune («Calle Mayor — Madrid | Madrid») non dice niente
            var zona = s.frazione || s.area || '';
            var fraz = zona && zona.toLowerCase() !== String(s.comune || '').toLowerCase() ? ' — ' + zona : '';
            // niente CAP nel popup: arriva dal motore alla selezione; la
            // provincia solo se c'è (all'estero non c'è)
            return { t: (s.dug ? s.dug + ' ' : '') + s.nome + fraz,
                     x: (s.comune || '') + (s.provincia ? ' (' + s.provincia + ')' : '') };
        }

        function mostra(suggerimenti) {
            chiudiPopup();
            if (!suggerimenti.length) return;
            var pop = document.createElement('div');
            pop.className = 'ra-sugg-pop';
            pop.setAttribute('role', 'listbox');
            var r = campo.getBoundingClientRect();
            pop.style.left  = (r.left + window.scrollX) + 'px';
            pop.style.top   = (r.bottom + window.scrollY + 2) + 'px';
            // largo quanto il campo: l'attribuzione lunga di un registro (Irlanda, Portogallo) va a
            // capo invece di allargare il popup fino a quasi il doppio del campo
            pop.style.width = Math.max(r.width, 260) + 'px';
            suggerimenti.slice(0, 10).forEach(function (s, i) {
                var e = etichetta(s);
                var d = document.createElement('div');
                d.className = 'ra-sugg-riga';
                d.setAttribute('role', 'option');
                d.innerHTML = '<span></span><span class="ra-sugg-extra"></span>';
                d.firstChild.textContent = e.t;
                d.lastChild.textContent = e.x;
                d.addEventListener('mousedown', function (ev) {
                    ev.preventDefault();          // prima del blur del campo
                    scegli(i);
                });
                pop.appendChild(d);
            });
            var f = document.createElement('div');
            f.className = 'ra-sugg-fonte';
            // l'attribuzione del registro del paese (la licenza la pretende), o il nome
            f.textContent = st.attribution || 'RadarAddress';
            pop.appendChild(f);
            document.body.appendChild(pop);
            st.pop = pop;
            st.righe = suggerimenti.slice(0, 10);
        }

        function evidenzia(i) {
            if (!st.pop) return;
            var righe = st.pop.querySelectorAll('.ra-sugg-riga');
            righe.forEach(function (r, j) { r.classList.toggle('attiva', j === i); });
            st.attiva = i;
            if (i >= 0 && righe[i]) righe[i].scrollIntoView({ block: 'nearest' });
        }

        function moduloDi() {
            if (cfg.modulo) return String(cfg.modulo).slice(0, 120);
            var f = campo.form;
            var nomeForm = f ? (f.getAttribute('id') || f.getAttribute('name') || '') : '';
            return (nomeForm ? nomeForm + '/' : '') + (campo.getAttribute('name') || campo.id || '');
        }

        function chiama(body, cb, ritentata) {
            body.sessione = st.sessione;
            // le risposte arrivano anche fuori ordine (la prima, lenta, dopo la
            // seconda): un suggerimento vale solo se è l'ultimo chiesto
            var mio = body.azione === 'seleziona' ? null : ++st.seq;
            // Il paese è facoltativo: se il form non espone il campo il server
            // applica IT. Il codice ISO2, quando presente, vince sul nome.
            var paeseIso2 = valore('nazione_iso2');
            var paeseNome = valore('nazione');
            if (paeseIso2) body.nazione_iso2 = paeseIso2;
            else if (paeseNome) body.nazione = paeseNome;
            // da dove: la pagina senza query né frammento, e il modulo (vedi in testa)
            body.pagina = location.origin + location.pathname;
            body.modulo = moduloDi();
            var headers = { 'Content-Type': 'application/json' };
            if (cfg.headers) for (var k in cfg.headers) headers[k] = cfg.headers[k];
            fetch(cfg.url, {
                method: 'POST',
                headers: headers,
                credentials: 'same-origin',
                body: JSON.stringify(body)
            }).then(function (r) { return r.json(); })
              .then(function (d) {
                  if (mio !== null && mio !== st.seq) return;
                  d = normalizza(d);
                  // sessione scaduta o esaurita (o di un altro paese): se ne apre
                  // una nuova e si ritenta una volta (nuova sessione = nuovo
                  // episodio, la selezione tornerà a costare 1 credito)
                  var codice = d && d.error && d.error.code;
                  if (!ritentata && (codice === 'session_expired' || codice === 'session_quota' || codice === 'session_country')) {
                      st.sessione = uuid();
                      chiama(body, cb, true);
                      return;
                  }
                  if (d && d.ok) {
                      if (typeof d.attribution === 'string') st.attribution = d.attribution;
                      // come il server ha letto il testo: da qui il widget sa dove
                      // è il civico, senza regole per paese
                      if (d.letto && typeof body.q === 'string') {
                          st.letto = { q: body.q, via: d.letto.via || '', civico: d.letto.civico || '', cap: d.letto.cap || '' };
                          if (st.letto.civico) st.civicoPrima = body.q.indexOf(st.letto.civico) === 0;
                      }
                  }
                  if (d && d.ok && d.supportato === false) {
                      // Paese estero: nessun popup e compilazione manuale
                      // indisturbata. Non trattarlo come errore di rete.
                      st.ultimaQ = null; st.ultimaRisposta = null;
                      chiudiPopup();
                      return;
                  }
                  cb(d);
              })
              .catch(function () { /* autocomplete: mai bloccare il form */ });
        }

        /* il civico è la coda numerica del campo — oppure "snc" (senza numero
           civico), che è un civico legittimo a tutti gli effetti: il motore
           lo gestisce e non va mai contestato */
        function separaCivico(testo) {
            testo = testo.trim();
            // il server ha letto proprio questo testo: vale la sua lettura
            if (st.letto && st.letto.q === testo) return { via: st.letto.via, civico: st.letto.civico };
            // il paese scrive il civico davanti («92 Rue de Rivoli»): l'ha detto il server
            if (st.civicoPrima) {
                var m2 = testo.match(/^((?:\d[\dA-Za-z\/\-]*)|s\.?n\.?c\.?)\s+(.*\S)\s*$/i);
                if (m2) return { via: m2[2].trim(), civico: m2[1] };
            }
            var m = testo.match(/^(.*?)\s+((?:\d[\dA-Za-z\/\-]*)|s\.?n\.?c\.?)\s*$/i);
            return m && m[1].trim() ? { via: m[1].trim(), civico: m[2] } : { via: testo, civico: '' };
        }
        /* dopo la selezione: il testo che ESTENDE la via scelta è il civico,
           in coda («Kalverstraat 92») o in testa dove il paese lo scrive
           davanti («92 Rue de Rivoli»). Torna il resto, o null se la via
           scelta non è più nel testo. */
        function estensione(testo) {
            if (!st.selezione) return null;
            var t = testo.toUpperCase(), b = st.selezione.base.toUpperCase();
            if (t.indexOf(b) === 0) return testo.slice(st.selezione.base.length).trim();
            if (st.civicoPrima && b && t.length >= b.length && t.lastIndexOf(b) === t.length - b.length) {
                return testo.slice(0, testo.length - st.selezione.base.length).trim();
            }
            return null;
        }

        function interroga() {
            if (st.chiusa) { st.sessione = uuid(); st.chiusa = false; }
            var testo = campo.value.trim();

            // via già scelta e il testo la estende: si completa il CIVICO
            // (stessa sessione, query gratuite) invece di riproporre la via
            var resto = estensione(testo);
            if (resto !== null) {
                // lettere dopo la via ("s", "sn", "snc"): non sono un prefisso
                // di civico da cercare, il popup starebbe solo in mezzo
                if (resto !== '' && !/^\d/.test(resto)) { chiudiPopup(); return; }
                chiama({ via_id: st.selezione.id, civico: resto }, function (d) {
                    if (!d || !d.ok || d.disponibile === false) { chiudiPopup(); return; }
                    mostra(d.suggerimenti);
                });
                return;
            }
            st.selezione = null;   // il testo è cambiato: si riparte dalla via

            if (st.nome) {
                // fase località: si filtra sul testo digitato DOPO il nome
                // scelto — ma se il testo non inizia più con quel nome (via
                // cancellata, testo incollato) la scelta è decaduta
                if (testo.toUpperCase().indexOf(st.nome.testo.toUpperCase()) !== 0) {
                    st.nome = null;
                } else {
                    var filtro = testo.slice(st.nome.testo.length).trim();
                    chiama({ q: filtro, nome_id: st.nome.id,
                             provincia: valore('provincia') }, function (d) {
                        if (d && d.ok) { st.ultimaQ = null; mostra(d.suggerimenti); }
                    });
                    return;
                }
            }

            var sc = separaCivico(testo);
            // finché l'ultima parola non ha almeno 2 lettere ("via d") non c'è
            // niente da chiedere: il server risponderebbe comunque a vuoto
            if (!/(^|\s)\S{2,}$/.test(sc.via)) {
                chiudiPopup();
                return;
            }

            // filtro in RAM: il testo nuovo estende il vecchio e il superset era
            // completo. Se il filtro resta a zero NON ci si ferma qui: si
            // riprova dal server, che ha strade in più (es. il token che è un
            // comune: "verdi" → nomi, "verdi bollate" → vie nazionali).
            if (st.ultimaQ !== null && st.ultimaRisposta && !st.ultimaRisposta.troncato &&
                sc.via.toUpperCase().indexOf(st.ultimaQ.toUpperCase()) === 0) {
                var tokens = sc.via.toUpperCase().split(/\s+/).filter(Boolean);
                var filtrate = st.ultimaRisposta.suggerimenti.filter(function (s) {
                    var testoSugg = ((s.dug || '') + ' ' + s.nome + ' ' + (s.comune || '') + ' '
                                   + (s.frazione || '') + ' ' + (s.area || '')).toUpperCase();
                    var parole = testoSugg.split(/\s+/);
                    return tokens.every(function (t) {
                        return parole.some(function (p) { return p.indexOf(t) === 0; });
                    });
                });
                if (filtrate.length) {
                    mostra(filtrate);
                    return;
                }
            }

            chiama({ q: sc.via, cap: valore('cap'), localita: valore('localita'),
                     provincia: valore('provincia') }, function (d) {
                if (!d || !d.ok) return;
                // mai memorizzare una risposta vuota come superset: bloccherebbe
                // il filtro in RAM su "niente" per tutti i tasti successivi
                // (successo già a chi digitava a velocità umana: "via d" → vuoto
                // → mai più una query). Vuoto = si riproverà al prossimo tasto.
                if (d.suggerimenti && d.suggerimenti.length) {
                    st.ultimaQ = sc.via;
                    st.ultimaRisposta = d;
                } else {
                    st.ultimaQ = null;
                    st.ultimaRisposta = null;
                }
                mostra(d.suggerimenti || []);
            });
        }

        function scegli(i) {
            var s = st.righe[i];
            if (!s) return;

            if (s.tipo === 'nome') {
                // stadio uno: il nome completa il campo, si passa alle località
                var testoNome = (s.dug ? s.dug + ' ' : '') + s.nome;
                st.nome = { id: s.id, testo: testoNome };
                scriviIndirizzo(testoNome + ' ');
                campo.focus();
                interroga();
                return;
            }

            if (s.tipo === 'civico') {
                // civico scelto dal civicario: rifinitura gratuita nella
                // stessa sessione (per le zonate risolve anche il CAP esatto)
                if (!st.selezione) return;
                scriviIndirizzo(st.selezione.base + ' ' + s.label);
                st.civValidato = s.label;
                eseguiSeleziona(st.selezione.row, s.label);
                return;
            }

            eseguiSeleziona(s, separaCivico(campo.value.trim()).civico);
        }

        /* la selezione vera: il motore normalizza, i campi si riempiono, la
           sessione viene addebitata UNA volta (le rifiniture sono gratis).
           rifocalizza=false quando arriva dal blur: il focus è già altrove
           e non va rubato al campo dove l'utente è appena andato col Tab */
        function eseguiSeleziona(s, civico, rifocalizza) {
            // il codice postale scritto nel form (o letto nel testo) viaggia con la
            // selezione: fuori dall'Italia il registro lo conferma o lo corregge
            var capSel = valore('cap') || (st.letto && st.letto.cap) || '';
            chiama({ azione: 'seleziona', via_id: s.id, civico: civico, cap: capSel }, function (d) {
                st.nome = null;
                st.ultimaQ = null; st.ultimaRisposta = null;
                var res = d && d.ok && d.result ? d.result : null;
                var n = res && (res.normalizzato || null);
                if (n) {
                    // senza civico si lascia lo spazio pronto: si continua a
                    // scrivere il numero senza doverlo aggiungere a mano
                    scriviIndirizzo((n.indirizzo || campo.value) + (civico ? '' : ' '));
                    scriviForza('cap',       n.cap || '');
                    // forma leggibile del suggerimento ("Bollate"), non quella
                    // postale maiuscola del motore ("BOLLATE"): è un form, non
                    // un'etichetta di spedizione
                    // dove il registro chiama «comune» il distretto (Paris 4e Arrondissement,
                    // København K) il motore mette la città in localita e il distretto in
                    // quartiere: nel campo città va la città, nella forma leggibile
                    var quart = res.quartiere || res.district || '';
                    scriviForza('localita',  quart && n.localita ? titolo(n.localita) : (s.comune || n.localita || ''));
                    // «EE» è il segnaposto della provincia degli esteri: non si scrive
                    if (n.provincia !== 'EE') scriviForza('provincia', n.provincia || s.provincia || '');
                } else {
                    // il motore non ha chiuso: riempi dal suggerimento, l'utente
                    // completa e la verifica al salvataggio rifinisce
                    scriviIndirizzo((s.dug ? s.dug + ' ' : '') + s.nome +
                                    (civico ? ' ' + civico : ' '));
                    scriviForza('localita',  s.comune || '');
                    scriviForza('provincia', s.provincia || '');
                }
                // da qui in poi il testo che ESTENDE la via scelta è il civico:
                // niente ri-proposta della via, si passa al civicario. La base
                // è la via come l'ha letta il server (in Francia il civico è
                // davanti e la coda numerica non basta)
                if (d && d.ok && d.letto && d.letto.civico) st.civicoPrima = String(n ? n.indirizzo : campo.value).indexOf(d.letto.civico) === 0;
                st.selezione = { id: s.id, row: s,
                                 base: (d && d.ok && d.letto && d.letto.via) || separaCivico(campo.value.trim()).via };
                chiudiPopup();
                if (rifocalizza !== false) campo.focus();
                // l'esito del motore non si butta: civico mancante (o altro
                // warning) va DETTO, con le parole del motore stesso
                var esito = res && res.esito ? String(res.esito) : '';
                // in inglese (ogni lingua che non sia l'italiano) il codice è HOUSE_NUMBER_MISSING
                if (esito.indexOf('CIVICO_NULLO') !== -1 || esito.indexOf('HOUSE_NUMBER_MISSING') !== -1 || (!civico && !res)) {
                    avvisa(msgMancaCivico());
                } else if (res && res.note && String(res.note) !== st.attribution) {
                    // (la sola attribuzione del registro non è un avviso: è già nel popup)
                    // la voce del motore: civico fuori range, esponente che
                    // non risulta, "snc" su una via che i civici li ha…
                    avvisa(String(res.note));
                }
                if (cfg.onSeleziona && res) cfg.onSeleziona(res);
            });
        }

        campo.addEventListener('input', function () {
            if (st.hint) { st.hint.remove(); st.hint = null; }
            st.civValidato = null;
            if (campo.value.trim() === '') {
                // campo svuotato: indirizzo nuovo, sessione nuova
                st.sessione = uuid(); st.chiusa = false; st.nome = null;
                st.selezione = null; st.letto = null; st.civicoPrima = false;
                st.ultimaQ = null; st.ultimaRisposta = null;
                chiudiPopup();
                return;
            }
            clearTimeout(st.timer);
            st.timer = setTimeout(interroga, DEBOUNCE_MS);
        });

        campo.addEventListener('keydown', function (ev) {
            if (!st.pop) return;
            if (ev.key === 'ArrowDown')      { ev.preventDefault(); evidenzia(Math.min(st.attiva + 1, st.righe.length - 1)); }
            else if (ev.key === 'ArrowUp')   { ev.preventDefault(); evidenzia(Math.max(st.attiva - 1, 0)); }
            else if (ev.key === 'Enter' && st.attiva >= 0) { ev.preventDefault(); scegli(st.attiva); }
            else if (ev.key === 'Escape')    { chiudiPopup(); }
        });

        /* Il giudizio sul civico (esiste? l'esponente c'è? "snc" è ammesso su
           questa via?) NON vive qui: è una regola del MOTORE (civico_anncsu →
           nota + confidenza), unica per API, file e form. Il widget passa
           dall'azione seleziona e riferisce la nota del motore. */
        function controllaCivico(viaId, resto, row, rifinisci) {
            void viaId; void rifinisci;
            st.civValidato = resto;
            if (row) eseguiSeleziona(row, resto, false);
        }

        // cfg.lingua: le tredici lingue del sito — il solo testo che il widget mostra
        var MSG = {
            it: 'Manca il numero civico: aggiungilo per completare l\'indirizzo.',
            en: 'House number missing: add it to complete the address.',
            de: 'Hausnummer fehlt: ergänzen Sie sie, um die Adresse zu vervollständigen.',
            fr: 'Numéro manquant : ajoutez-le pour compléter l\'adresse.',
            es: 'Falta el número: añádelo para completar la dirección.',
            nl: 'Huisnummer ontbreekt: vul het in om het adres compleet te maken.',
            pt: 'Falta o número da porta: acrescenta-o para completar a morada.',
            sv: 'Gatunummer saknas: lägg till det för att göra adressen komplett.',
            no: 'Husnummer mangler: legg det til for å fullføre adressen.',
            fi: 'Talonumero puuttuu: lisää se, jotta osoite on täydellinen.',
            da: 'Husnummer mangler: tilføj det for at gøre adressen komplet.',
            is: 'Húsnúmer vantar: bættu því við til að fullgera heimilisfangið.',
            el: 'Λείπει ο αριθμός: προσθέστε τον για να ολοκληρώσετε τη διεύθυνση.'
        };
        var MSG_CIVICO = MSG[cfg.lingua] || MSG.en;   // lingua ignota: inglese, non italiano
        // «snc» (senza numero civico) è una sigla italiana: si suggerisce solo per un indirizzo italiano
        var SNC = { it: ' Se la via non ha numeri civici, scrivi "snc".', en: ' If the street has no house numbers, write "snc".' };
        function msgMancaCivico() {
            return MSG_CIVICO + ((valore('nazione_iso2') || 'IT').toUpperCase() === 'IT' ? (SNC[cfg.lingua] || SNC.en) : '');
        }
        // «etichetta: numero», mai il numero nella frase: «in 1 Gemeinden» era sbagliato, e con tredici
        // lingue le regole del plurale non si azzeccano (in islandese anche 21 è singolare)
        var IN_COMUNI = { it: 'Comuni: %d', en: 'Municipalities: %d', de: 'Gemeinden: %d', fr: 'Communes : %d',
                          es: 'Municipios: %d', nl: 'Gemeenten: %d', pt: 'Municípios: %d', sv: 'Kommuner: %d',
                          no: 'Kommuner: %d', fi: 'Kuntia: %d', da: 'Kommuner: %d', is: 'Sveitarfélög: %d', el: 'Δήμοι: %d' };
        var MSG_IN_COMUNI = IN_COMUNI[cfg.lingua] || IN_COMUNI.en;
        var LOCALE = { it: 'it-IT', en: 'en-GB', de: 'de-DE', fr: 'fr-FR', es: 'es-ES', nl: 'nl-NL', pt: 'pt-PT', sv: 'sv-SE',
                       no: 'nb-NO', fi: 'fi-FI', da: 'da-DK', is: 'is-IS', el: 'el-GR' }[cfg.lingua] || 'en-GB';

        campo.addEventListener('focus', function () { st.prevCampo = campo.value.trim(); });

        campo.addEventListener('blur', function () {
            setTimeout(chiudiPopup, 150);
            var testo = campo.value.trim();
            if (testo === '') return;
            // il campo solo ATTRAVERSATO (Tab di passaggio, niente modifiche)
            // non va rilavorato né riempito di avvisi
            var cambiato = testo !== st.prevCampo;

            // via scelta dal widget: quello che la estende è il civico
            var resto = estensione(testo);
            if (resto !== null) {
                if (resto === '') {
                    if (cambiato) avvisa(msgMancaCivico());
                    return;
                }
                if (resto === st.civValidato) return;
                controllaCivico(st.selezione.id, resto, st.selezione.row, true);
                return;
            }

            // indirizzo scritto a mano o già nel form (nessuna selezione in
            // questa pagina): la via si risolve col contesto dei campi — solo
            // se il match è UNO ed esatto si giudica (civico mancante o da
            // controllare); altrimenti fail-open. Con correggiAlBlur=false
            // questo ramo non c'è: nessuna selezione pagata su un testo a mano
            if (cfg.correggiAlBlur === false) return;
            var sc = separaCivico(testo);
            if (!cambiato && !sc.civico) return;
            if (sc.civico && sc.civico === st.civValidato) return;
            chiama({ q: sc.via, cap: valore('cap'), localita: valore('localita'),
                     provincia: valore('provincia') }, function (d) {
                if (!d || !d.ok || d.fase !== 'vie' || !d.suggerimenti) return;
                var target = sc.via.toUpperCase();
                var hit = null, n = 0;
                d.suggerimenti.forEach(function (s) {
                    var t = ((s.dug ? s.dug + ' ' : '') + s.nome).toUpperCase();
                    if (t === target) { hit = s; n++; }
                });
                if (n !== 1) return;              // ambiguo o non trovato: fail-open
                st.selezione = { id: hit.id, row: hit,
                                 base: (hit.dug ? hit.dug + ' ' : '') + hit.nome };
                if (!sc.civico) {
                    avvisa(msgMancaCivico());
                    return;
                }
                controllaCivico(hit.id, sc.civico, hit, false);
            });
        });

        /* VINCE IL CAMPO DOVE SI STA SCRIVENDO: se l'utente cambia la CITTÀ e
           nel form c'è già la via, la via si risolve nel comune nuovo
           (gratis) e il CAP arriva con la selezione al civico; se la via nel
           comune nuovo non c'è o è ambigua, non si inventa niente (il CAP
           l'ha già sistemato la pagina: del comune, o vuoto se zonato). */
        var campoLocalita = el(cfg.campi.localita);
        if (campoLocalita) {
            var timerCitta = null;
            campoLocalita.addEventListener('change', function () {
                if (st.scrivendo) return;             // l'ha scritta il widget
                if (cfg.correggiAlBlur === false) return;
                clearTimeout(timerCitta);
                timerCitta = setTimeout(function () {
                    var cittaVal = campoLocalita.value.trim();
                    var sc = separaCivico(campo.value.trim());
                    if (cittaVal.length < 2 || sc.via === '') return;
                    chiama({ q: sc.via, localita: cittaVal }, function (d) {
                        if (!d || !d.ok || d.fase !== 'vie' || !d.suggerimenti) return;
                        var target = sc.via.toUpperCase();
                        var hit = null, n = 0;
                        d.suggerimenti.forEach(function (s) {
                            var t = ((s.dug ? s.dug + ' ' : '') + s.nome).toUpperCase();
                            if (t === target) { hit = s; n++; }
                        });
                        if (n !== 1) return;          // ambigua o assente: fail-open
                        st.selezione = { id: hit.id, row: hit,
                                         base: (hit.dug ? hit.dug + ' ' : '') + hit.nome };
                        st.civValidato = null;
                        // il CAP non viaggia coi suggerimenti: lo scrive la
                        // selezione (col civico, che nelle zonate è l'unico a
                        // poterlo determinare); qui si sistema la provincia
                        scriviForza('provincia', hit.provincia || '');
                        // il civico eventualmente già presente si ricontrolla
                        // sul civicario del comune nuovo: se esiste, la
                        // rifinitura col motore mette anche il CAP dal civico;
                        // se manca, va DETTO qui — l'utente sta lavorando
                        // sulla città e il campo indirizzo non riceverà blur
                        if (sc.civico) controllaCivico(hit.id, sc.civico, hit, true);
                        else avvisa(msgMancaCivico());
                    });
                }, 350);   // dopo le sistemazioni sincrone della pagina
            });
        }

        /* CAP scritto a mano: anche qui vince il campo attivo. La tabella
           comuni della pagina non conosce i CAP zonali delle grandi città
           (Milano 20125): la risposta ce l'ha il dato delle vie. Con la via
           nel form si passa dal motore (giudizio incluso: CAP corretto,
           civico, note); senza via ci si limita a comune e provincia. */
        var campoCap = el(cfg.campi.cap);
        if (campoCap) {
            var timerCap = null;
            // focus/blur, non change: gli altri script della pagina scrivono
            // il CAP emettendo change, e non sono "l'utente che sta scrivendo"
            campoCap.addEventListener('focus', function () {
                campoCap.dataset.raPrev = campoCap.value.trim();
            });
            campoCap.addEventListener('blur', function () {
                if (cfg.correggiAlBlur === false) return;
                clearTimeout(timerCap);
                timerCap = setTimeout(function () {
                    var capVal = campoCap.value.trim();
                    // in Italia il CAP è di cinque cifre; altrove la forma la giudica
                    // il server («1012 PH», «2100», «101»): qui solo «almeno tre»
                    var paese = (valore('nazione_iso2') || 'IT').toUpperCase();
                    var capOk = paese === 'IT' ? /^\d{5}$/.test(capVal) : capVal.length >= 3;
                    if (!capOk || capVal === campoCap.dataset.raPrev) return;
                    campoCap.dataset.raPrev = capVal;
                    var sc = separaCivico(campo.value.trim());
                    chiama({ q: sc.via, cap: capVal }, function (d) {
                        if (!d || !d.ok || !d.suggerimenti) return;
                        if (d.fase === 'vie') {
                            var target = sc.via.toUpperCase();
                            var hit = null, n = 0;
                            d.suggerimenti.forEach(function (s) {
                                var t = ((s.dug ? s.dug + ' ' : '') + s.nome).toUpperCase();
                                if (t === target) { hit = s; n++; }
                            });
                            if (n !== 1) return;      // ambigua: fail-open
                            st.selezione = { id: hit.id, row: hit,
                                             base: (hit.dug ? hit.dug + ' ' : '') + hit.nome };
                            st.civValidato = null;
                            // il motore chiude il giudizio (città, provincia,
                            // CAP vero della via, civico, note) — gratis o
                            // 1 credito se la sessione non era ancora chiusa
                            eseguiSeleziona(hit, sc.civico, false);
                        } else if (d.fase === 'comuni' && d.suggerimenti.length === 1) {
                            scriviForza('localita',  d.suggerimenti[0].comune || '');
                            scriviForza('provincia', d.suggerimenti[0].provincia || '');
                        }
                        // più comuni per lo stesso CAP: ci pensa il popup
                        // della pagina, che quei CAP li conosce
                    });
                }, 350);
            });
        }

        /* la sessione è di UN paese (il server risponde 409 session_country se
           cambia): al cambio della nazione se ne apre una nuova e si riparte */
        ['nazione_iso2', 'nazione'].forEach(function (k) {
            var campoNaz = el(cfg.campi[k]);
            if (!campoNaz) return;
            campoNaz.addEventListener('change', function () {
                st.sessione = uuid(); st.chiusa = false; st.nome = null; st.selezione = null;
                st.letto = null; st.civicoPrima = false; st.attribution = '';
                st.ultimaQ = null; st.ultimaRisposta = null;
                chiudiPopup();
            });
        });

        return { nuovaSessione: function () { st.sessione = uuid(); st.chiusa = false; } };
    }

    window.RadaraddressSuggerisci = { attacca: attacca };
})();
