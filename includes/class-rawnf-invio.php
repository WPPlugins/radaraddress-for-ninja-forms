<?php
/**
 * L'invio: la verifica dell'email, dell'indirizzo e del primo telefono nel filtro ninja_forms_submit_data, l'unico punto in
 * cui si può rifiutare un campo: arriva prima delle convalide di Ninja Forms, quindi con un campo
 * obbligatorio vuoto non si verifica niente (un modulo da rifare non consuma). Gli esiti restano in
 * memoria per la richiesta, e poi si vedono dove Ninja Forms li fa vedere: nella voce, nel blocco in
 * fondo alle email di notifica (non a quelle per il visitatore), nei merge tag {radaraddress:*}, nel
 * messaggio di conferma.
 *
 * Il refuso certo dell'email si corregge dove l'email viene USATA (i destinatari delle azioni email e il
 * Reply-To), non nei dati inviati: la voce e la notifica tengono quello che è stato scritto.
 * L'indirizzo non blocca mai l'invio e i campi del visitatore non si riscrivono mai: chi gestisce
 * il modulo riceve quello che è stato scritto e, accanto, la forma verificata con l'esito. Lo stesso per
 * il telefono: una verifica leggera per numero, l'esito e il numero in forma internazionale accanto, mai
 * un blocco. Il prefisso scelto nel menu accanto al campo (negli `extra`, come il record firmato) va
 * davanti al numero nei dati dell'invio: è una scelta di chi compila, non una correzione nostra.
 *
 * (c) 2026 RadarWave di Gianluca Sordiglioni - www.radarwave.it
 */
if (!defined('ABSPATH')) exit;

class Radaraddress_NF_Invio {
    /** I valori dei merge tag {radaraddress:email_outcome} e degli altri. */
    const SEGNAPOSTO = ['radaraddress_email_outcome', 'radaraddress_email_original', 'radaraddress_email_suggestion', 'radaraddress_outcome', 'radaraddress_address', 'radaraddress_reason',
                        'radaraddress_phone_outcome', 'radaraddress_phone_international'];
    /** Gli stati dell'indirizzo del record firmato (Radaraddress_NF_Result::stato) → le chiavi inglesi stabili degli altri plugin. */
    const STATI_INDIRIZZO = ['verificato' => 'verified', 'avviso' => 'warning', 'da_controllare' => 'to_review', 'non_verificato' => 'not_verified'];
    /** Il freno per IP della verifica dell'email (la verifica parte prima che il modulo sia accettato, come in Contact Form 7). */
    const FRENO_EMAIL_MAX = 5;
    const FRENO_EMAIL_FINESTRA = 600;

    /** @var array id del campo => esito dell'email (vedi Radaraddress_NF_Email::da_singola, più 'errore') */
    private static array $email = [];
    /** @var array id del campo => [originale, corretta], solo con «correggi i refusi» acceso */
    private static array $corrette = [];
    /** @var array|null ['stato' (chiave inglese), 'forma', 'titolo', 'motivo', 'errore', 'riusato'] */
    private static ?array $indirizzo = null;
    /** @var array|null ['stato' (valid, warning, invalid, not_verified), 'numero' (forma internazionale), 'scritto', 'campo', 'errore'] */
    private static ?array $telefono = null;
    /** La prima riga del blocco, nelle email e nella nota. */
    const TESTATA = '— RadarAddress —';

    public static function init(): void {
        add_filter('ninja_forms_submit_data', [__CLASS__, 'valida'], 20);
        // dopo i merge tag (priorità 10): i destinatari sono già indirizzi
        add_filter('ninja_forms_run_action_settings', [__CLASS__, 'azione'], 100);
        add_filter('ninja_forms_action_email_message', [__CLASS__, 'email_blocco'], 20, 3);
        add_action('ninja_forms_after_submission', [__CLASS__, 'salva_voce'], 20);
    }

    public static function azzera(): void { self::$email = []; self::$corrette = []; self::$indirizzo = null; self::$telefono = null; }
    public static function esiti(): array { return ['email' => self::$email, 'corrette' => self::$corrette, 'indirizzo' => self::$indirizzo, 'telefono' => self::$telefono]; }

    /* ── la convalida ──────────────────────────────────────────────────────── */

    /**
     * I dati dell'invio: con un campo obbligatorio vuoto non si verifica niente; un'email rifiutata diventa
     * un errore sotto il campo, e allora l'indirizzo aspetta il nuovo invio (non si consuma due volte).
     */
    public static function valida($dati) {
        self::azzera();
        if (!is_array($dati)) return $dati;
        [$json, $sig] = self::selezione($dati);
        $scelti = self::prefissi_scelti($dati);
        // i valori del plugin non sono dati del cliente: nella voce non ci vanno
        unset($dati['extra']['radaraddress_sel'], $dati['extra']['radaraddress_sig'], $dati['extra'][Radaraddress_NF_Telefono::NASCOSTO]);
        $form_id = is_numeric($dati['id'] ?? null) ? (int)$dati['id'] : 0;   // l'anteprima ha un id «tmp-…»
        if (!$form_id) return $dati;
        // i valori come li ha scritti il visitatore: la verifica del telefono manda il numero scritto col paese scelto
        $valori = [];
        foreach ((array)($dati['fields'] ?? []) as $id => $f) {
            if (!is_array($f)) continue;
            $v = $f['value'] ?? '';
            $valori[(string)$id] = is_array($v) ? (string)reset($v) : (is_scalar($v) ? trim((string)$v) : '');
        }
        $dati = self::prefissi($dati, $form_id, $scelti);
        if (Radaraddress_NF_API::token() === '') return $dati;
        foreach (Radaraddress_NF_Mappa::campi($form_id) as $id => $c) {
            if ($c['obbligatorio'] && ($valori[(string)$id] ?? '') === '') return $dati;
        }
        $pagina = self::pagina();
        $errori = self::verifica_email($form_id, $valori, $pagina);
        if ($errori) { $dati['errors']['fields'] = $errori + (array)($dati['errors']['fields'] ?? []); return $dati; }
        // prima l'indirizzo: il primo numero viaggia con lui, e la verifica del contatto lo comprende
        self::verifica_indirizzo($form_id, $valori, $json, $sig, $pagina, $scelti);
        self::verifica_telefono($form_id, $valori, $scelti, $pagina);
        return $dati;
    }

    /** I paesi scelti nei menu del prefisso, dagli `extra` dell'invio: id del campo => ISO2 (solo paesi della tabella). */
    public static function prefissi_scelti(array $dati): array {
        $x = $dati['extra'][Radaraddress_NF_Telefono::NASCOSTO] ?? null;
        if (is_string($x)) $x = json_decode($x, true);
        $out = [];
        foreach (is_array($x) ? $x : [] as $id => $iso) {
            $iso = is_string($iso) ? Radaraddress_NF_Telefono::iso_valido(sanitize_text_field($iso)) : '';
            if ($iso !== '' && preg_match('/^\d+$/', (string)$id)) $out[(string)$id] = $iso;
        }
        return $out;
    }

    /**
     * Il prefisso scelto nel menu davanti al numero, nei dati dell'invio che Ninja Forms salva (e che le azioni
     * leggono): solo i campi Phone senza maschera, mai un numero già scritto con + o 00.
     */
    public static function prefissi(array $dati, int $form_id, array $scelti): array {
        if (!$scelti || !Radaraddress_NF_Settings::acceso('radaraddress_nf_prefisso')) return $dati;
        foreach (Radaraddress_NF_Mappa::campi_telefono($form_id) as $id => $c) {
            if (!empty($c['maschera']) || !isset($scelti[$id]) || !is_string($dati['fields'][$id]['value'] ?? null)) continue;
            $dati['fields'][$id]['value'] = Radaraddress_NF_Telefono::componi($dati['fields'][$id]['value'], $scelti[$id]);
        }
        return $dati;
    }

    /** Il paese del telefono: quello scelto nel menu, poi la nazione dell'indirizzo del modulo, poi quella predefinita. */
    public static function paese_telefono(int $form_id, array $valori, string $scelto = ''): string {
        $scelto = Radaraddress_NF_Telefono::iso_valido($scelto);
        if ($scelto !== '') return $scelto;
        [$iso2] = self::paese(self::leggi_indirizzo($form_id, $valori)[4], Radaraddress_NF_Mappa::di($form_id)['nazione_fissa']);
        return Radaraddress_NF_Telefono::iso_valido($iso2) ?: Radaraddress_NF_Telefono::paese_predefinito();
    }

    /** Il primo telefono non vuoto del modulo, con telefono.php in linea (timeout 3 s). Mai un errore: l'invio passa sempre. */
    private static function verifica_telefono(int $form_id, array $valori, array $scelti, string $pagina): void {
        if (!Radaraddress_NF_Settings::acceso('radaraddress_nf_telefono')) return;
        if (self::$telefono !== null) return;   // già verificato con l'indirizzo
        foreach (Radaraddress_NF_Mappa::campi_telefono($form_id) as $id => $c) {
            $v = (string)($valori[(string)$id] ?? '');
            if ($v === '') continue;
            $iso = self::paese_telefono($form_id, $valori, (string)($scelti[(string)$id] ?? ''));
            Radaraddress_NF_API::contesto($pagina, self::modulo($form_id, (string)$id));
            self::$telefono = Radaraddress_NF_Telefono::verifica($v, $iso, self::ip()) + ['campo' => (string)$id];
            self::conta('telefono', self::$telefono['stato']);
            return;
        }
    }

    /**
     * Il primo campo telefono non vuoto, se il telefono si verifica e il suo paese è quello dell'indirizzo
     * (il menu del prefisso o il +prefisso del numero ne indicano un altro: telefono.php, col suo paese): [id del campo, numero], altrimenti due vuoti.
     */
    private static function primo_telefono(int $form_id, array $valori, array $scelti, string $iso2): array {
        if (!Radaraddress_NF_Settings::acceso('radaraddress_nf_telefono')) return ['', ''];
        foreach (Radaraddress_NF_Mappa::campi_telefono($form_id) as $id => $c) {
            $v = (string)($valori[(string)$id] ?? '');
            if ($v === '') continue;
            return Radaraddress_NF_Telefono::paese_per($v, self::paese_telefono($form_id, $valori, (string)($scelti[(string)$id] ?? ''))) === $iso2 ? [(string)$id, $v] : ['', ''];
        }
        return ['', ''];
    }

    /** La pagina dove sta il modulo, per il registro del servizio (l'invio è AJAX: la pagina è il referer). Query e frammento li toglie Radaraddress_NF_API::contesto. */
    public static function pagina(): string {
        return isset($_SERVER['HTTP_REFERER']) ? (string)esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER'])) : '';
    }

    /** Quale modulo e quale campo, stabile e in inglese (intestazione X-RadarAddress-Form): «ninjaforms:<id>/<campo>». */
    public static function modulo(int $form_id, string $campo): string {
        return 'ninjaforms:' . $form_id . '/' . $campo;
    }

    /** L'IP di chi invia, per il freno. */
    private static function ip(): string {
        return isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
    }

    /** Il primo campo email non vuoto (tutti, con l'opzione): una verifica leggera ciascuno. Restituisce gli errori per campo. */
    private static function verifica_email(int $form_id, array $valori, string $pagina): array {
        $errori = [];
        if (!Radaraddress_NF_Settings::acceso('radaraddress_nf_email')) return $errori;
        $tutte = Radaraddress_NF_Settings::acceso('radaraddress_nf_tutte_email');
        $errore = fn(string $msg) => ['slug' => 'radaraddress', 'message' => $msg];
        foreach (Radaraddress_NF_Mappa::campi($form_id) as $id => $c) {
            if ($c['tipo'] !== 'email') continue;
            $id = (string)$id;
            $v = $valori[$id] ?? '';
            if ($v === '') continue;
            if (self::freno_email(self::ip())) {
                $e = Radaraddress_NF_Email::non_verificata() + ['errore' => 'rate_limited'];
            } else {
                Radaraddress_NF_API::contesto($pagina, self::modulo($form_id, $id));
                $e = Radaraddress_NF_Email::verifica($v, 3, self::ip(), self::modulo($form_id, $id));
            }
            if ($e['corretta']) {
                if (Radaraddress_NF_Settings::acceso('radaraddress_nf_correggi')) {
                    self::$corrette[$id] = [$v, $e['email']];
                } else {
                    // la correzione resta una proposta: l'email non si tocca
                    $e['stato'] = 'typo'; $e['proposta'] = $e['email']; $e['corretta'] = false; $e['email'] = ''; $e['originale'] = '';
                }
            }
            self::$email[$id] = $e + ['etichetta' => $c['etichetta'], 'scritta' => $v];
            // «Forse intendevi …?»: con una proposta (e finché la persona non ha insistito) il campo si rifiuta;
            // la proposta non si applica mai da sola
            $forse = empty($e['tenuta']) ? Radaraddress_NF_Email::da_proporre($e) : '';
            if ($forse !== '') {
                $errori[$id] = $errore(Radaraddress_NF_Email::messaggio_forse($forse));
            } elseif (Radaraddress_NF_Email::non_riceve($e['stato']) && Radaraddress_NF_Settings::acceso('radaraddress_nf_rifiuta')) {
                $errori[$id] = $errore(Radaraddress_NF_Settings::messaggio('non_riceve'));
            } elseif ($e['stato'] === 'role' && Radaraddress_NF_Settings::acceso('radaraddress_nf_rifiuta_generica')) {
                $errori[$id] = $errore(Radaraddress_NF_Settings::messaggio('generica'));
            }
            self::conta('email', $e['stato']);
            if (!$tutte) break;
        }
        return $errori;
    }

    /** Freno per IP: al più FRENO_EMAIL_MAX verifiche dell'email ogni FRENO_EMAIL_FINESTRA secondi dallo stesso indirizzo. */
    public static function freno_email(string $ip): bool {
        if ($ip === '') return false;
        $k = 'radaraddress_nf_freno_mail_' . md5($ip) . '_' . (int)floor(time() / self::FRENO_EMAIL_FINESTRA);
        $n = (int)get_transient($k);
        if ($n >= self::FRENO_EMAIL_MAX) return true;
        set_transient($k, $n + 1, self::FRENO_EMAIL_FINESTRA + 60);
        return false;
    }

    /** La nazione scritta nel campo (ISO2 o nome), o quella fissa del modulo, o quella predefinita: [ISO2, nome]. */
    public static function paese(string $scritto, string $fissa): array {
        $scritto = trim($scritto);
        if ($scritto !== '') {
            if (preg_match('/^[A-Za-z]{2}$/', $scritto)) return [strtoupper($scritto), ''];
            foreach (Radaraddress_NF_API::paesi_in_servizio() as $iso => $nome) {
                if (strcasecmp($nome, $scritto) === 0) return [$iso, ''];
            }
            return ['', $scritto];
        }
        if ($fissa !== '') return [strtoupper($fissa), ''];
        return [Radaraddress_NF_Settings::paese_default(), ''];
    }

    /** L'indirizzo letto dai campi: [via, cap, città, provincia, nazione scritta]; la seconda riga del campo Address si aggiunge alla via. */
    public static function leggi_indirizzo(int $form_id, array $valori): array {
        $m = Radaraddress_NF_Mappa::di($form_id);
        $val = fn(string $id): string => $id === '' ? '' : trim((string)($valori[$id] ?? ''));
        return [trim($val($m['indirizzo']) . ' ' . $val($m['riga2'])), $val($m['cap']), $val($m['localita']), $val($m['provincia']), $val($m['nazione_campo'])];
    }

    /** Il record firmato della selezione, negli extra dell'invio: [json, firma]. Il record è un JSON firmato con HMAC e si verifica prima dell'uso. */
    private static function selezione(array $dati): array {
        $x = is_array($dati['extra'] ?? null) ? $dati['extra'] : [];
        return [is_string($x['radaraddress_sel'] ?? null) ? sanitize_textarea_field($x['radaraddress_sel']) : '', is_string($x['radaraddress_sig'] ?? null) ? sanitize_text_field($x['radaraddress_sig']) : ''];
    }

    /** L'indirizzo dei campi: il record firmato se coincide, altrimenti /contact in linea (timeout 4 s). Mai un errore. */
    private static function verifica_indirizzo(int $form_id, array $valori, string $json, string $sig, string $pagina, array $scelti = []): void {
        if (!Radaraddress_NF_Settings::acceso('radaraddress_nf_verifica_indirizzo') || !Radaraddress_NF_Mappa::mappato($form_id)) return;
        $m = Radaraddress_NF_Mappa::di($form_id);
        [$via, $cap, $citta, $prov, $naz] = self::leggi_indirizzo($form_id, $valori);
        if ($via === '') return;   // niente indirizzo scritto: niente da verificare
        [$iso2, $nome_paese] = self::paese($naz, $m['nazione_fissa']);
        if ($iso2 === '' && $nome_paese === '') return;   // nessuna nazione: un indirizzo senza paese non si giudica
        $token = Radaraddress_NF_API::token();

        $rec = ($json !== '' && $sig !== '' && strlen($json) <= 4000) ? Radaraddress_NF_Result::verifica($json, $sig, $token) : null;
        $scritto = ['address' => $via, 'postcode' => $cap, 'city' => $citta, 'country_code' => $iso2 !== '' ? $iso2 : (string)($rec['country_code'] ?? '')];
        if ($rec && Radaraddress_NF_Result::stesso_indirizzo($rec, $scritto)) {
            self::$indirizzo = self::esito_indirizzo([
                'outcome' => $rec['outcome'], 'outcome_label' => ['kind' => $rec['kind'], 'title' => $rec['titolo']], 'reason' => $rec['motivo'],
                'house_number_verified' => $rec['house_number_verified'],
                'normalized' => ['address' => $rec['address'], 'postcode' => $rec['postcode'], 'city' => $rec['city'], 'country_code' => $rec['country_code']],
                'district' => $rec['district'],
            ], null, true);
            self::conta('indirizzo', self::$indirizzo['stato']);
            return;
        }
        if ($iso2 !== '' && !in_array($iso2, Radaraddress_NF_Settings::paesi(), true)) return;   // paese lasciato fuori dalle impostazioni
        $body = ['address' => $via, 'postcode' => $cap, 'city' => $citta, 'precision' => Radaraddress_NF_Settings::precisione()];
        if ($iso2 !== '') $body['country_code'] = $iso2; else $body['country'] = $nome_paese;
        if ($iso2 === 'IT' && $prov !== '') $body['province'] = $prov;
        [$tel_campo, $tel] = $iso2 !== '' ? self::primo_telefono($form_id, $valori, $scelti, $iso2) : ['', ''];
        if ($tel !== '') $body['phone'] = $tel;
        Radaraddress_NF_API::contesto($pagina, self::modulo($form_id, (string)$m['indirizzo']));
        $r = Radaraddress_NF_API::chiama('contatto.php', $body, 4);
        if (!$r['ok']) {
            if (in_array($r['errore'], ['unauthorized', 'payment_required'], true)) update_option('radaraddress_nf_blocco', $r['errore'], false);
            self::$indirizzo = self::esito_indirizzo(null, (string)$r['errore'], false);
        } else {
            if (get_option('radaraddress_nf_blocco', '') !== '') update_option('radaraddress_nf_blocco', '', false);
            $res = $r['json']['result'] ?? null;
            self::$indirizzo = self::esito_indirizzo(is_array($res) ? $res : null, is_array($res) ? null : 'bad_response', false);
            $t = $tel !== '' ? Radaraddress_NF_Telefono::da_contatto($res['phone_outcome'] ?? null, $tel) : null;
            if ($t !== null) { self::$telefono = $t + ['campo' => $tel_campo]; self::conta('telefono', $t['stato']); }
        }
        self::conta('indirizzo', self::$indirizzo['stato']);
    }

    /** Dall'esito dell'API (o dal record firmato) allo stato inglese, la forma verificata su una riga, titolo e motivo. */
    public static function esito_indirizzo(?array $result, ?string $errore, bool $riusato): array {
        $s = Radaraddress_NF_Result::stato($result, $errore);
        $n = is_array($result['normalized'] ?? null) ? $result['normalized'] : [];
        $forma = '';
        if ($n) {
            $forma = trim((string)($n['address'] ?? ''));
            // codice postale, città e provincia (la sigla, dove il paese la scrive sulla busta); il quartiere no
            $prov = strtoupper(trim((string)($n['province'] ?? '')));
            $riga2 = trim(trim((string)($n['postcode'] ?? '')) . ' ' . trim((string)($n['city'] ?? '')) . ($prov !== '' && $prov !== 'EE' ? ' ' . $prov : ''));
            if ($riga2 !== '') $forma .= ($forma !== '' ? ', ' : '') . $riga2;
            if (!empty($n['country_code'])) $forma .= ($forma !== '' ? ', ' : '') . strtoupper((string)$n['country_code']);
        }
        return [
            'stato'   => self::STATI_INDIRIZZO[$s['stato']] ?? 'not_verified',
            'forma'   => $forma,
            'titolo'  => mb_substr((string)($result['outcome_label']['title'] ?? ''), 0, 120),
            'motivo'  => mb_substr((string)($result['reason'] ?? ''), 0, 400),
            'errore'  => $errore,
            'riusato' => $riusato,
        ];
    }

    /* ── gli esiti dove si vedono ──────────────────────────────────────────── */

    /** Gli esiti nella voce appena salvata (l'azione Store Submission la crea; senza quell'azione voce non ce n'è). */
    public static function salva_voce($dati = []): void {
        if (!self::$email && self::$indirizzo === null && self::$telefono === null) return;
        $id = is_array($dati) ? (int)($dati['actions']['save']['sub_id'] ?? 0) : 0;
        if (!$id) return;
        $valori = [];
        foreach (self::SEGNAPOSTO as $t) $valori[substr($t, strlen('radaraddress_'))] = self::valore_segnaposto($t);
        $prima = self::$email ? reset(self::$email) : null;
        if ($prima && $prima['corretta']) $valori['email'] = (string)$prima['email'];
        Radaraddress_NF_Voci::scrivi($id, $valori);
    }

    /** Le righe del blocco dai valori salvati nella voce: la nota delle voci verificate dopo l'invio. */
    public static function righe_da_valori(array $v): array {
        $r = [];
        $stato = (string)($v['email_outcome'] ?? '');
        if ($stato !== '') {
            $t = Radaraddress_NF_Email::etichetta($stato);
            if (($v['email_original'] ?? '') !== '') $t .= ' (' . $v['email_original'] . ' → ' . ($v['email'] ?? '') . ')';
            elseif (($v['email_suggestion'] ?? '') !== '') $t .= ' (' . $v['email_suggestion'] . '?)';
            /* translators: %s: the outcome of the email check */
            $r[] = sprintf(__('Email: %s', 'radaraddress-for-ninja-forms'), $t);
        }
        $stato = (string)($v['outcome'] ?? '');
        if ($stato !== '') {
            $t = self::etichetta_stato($stato);
            if (($v['address'] ?? '') !== '') $t .= ' — ' . $v['address'];
            if ($stato !== 'verified' && ($v['reason'] ?? '') !== '') $t .= ' — ' . $v['reason'];
            /* translators: %s: the outcome of the address check */
            $r[] = sprintf(__('Address: %s', 'radaraddress-for-ninja-forms'), $t);
        }
        $stato = (string)($v['phone_outcome'] ?? '');
        if ($stato !== '') {
            $t = Radaraddress_NF_Telefono::etichetta($stato) . (($v['phone_international'] ?? '') !== '' ? ' — ' . $v['phone_international'] : '');
            /* translators: %s: the outcome of the phone check */
            $r[] = sprintf(__('Phone: %s', 'radaraddress-for-ninja-forms'), $t);
        }
        if ($r) array_unshift($r, self::TESTATA);
        return $r;
    }

    /** Il visitatore fra i destinatari: la sua email (scritta o corretta). */
    private static function e_del_visitatore(string $indirizzo): bool {
        $indirizzo = strtolower(trim($indirizzo));
        if ($indirizzo === '') return false;
        foreach (self::$email as $e) {
            foreach ([$e['scritta'] ?? '', $e['originale'] ?? '', $e['email'] ?? ''] as $x) if ($x !== '' && strtolower($x) === $indirizzo) return true;
        }
        return false;
    }

    /** Un elenco di indirizzi con le virgole, con l'email corretta al posto di quella scritta. */
    private static function correggi_indirizzi(string $elenco): string {
        $parti = array_map(function (string $a): string {
            foreach (self::$corrette as [$o, $c]) if (strcasecmp(trim($a), $o) === 0) return $c;
            return $a;
        }, explode(',', $elenco));
        return implode(',', $parti);
    }

    /** Le azioni prima di partire: destinatari e Reply-To delle email con l'email corretta, «Ti risponderemo a …» nel messaggio di conferma. */
    public static function azione($impostazioni) {
        if (!is_array($impostazioni) || !self::$corrette) return $impostazioni;
        $tipo = (string)($impostazioni['type'] ?? '');
        if ($tipo === 'email') {
            foreach (['to', 'reply_to'] as $k) if (is_string($impostazioni[$k] ?? null)) $impostazioni[$k] = self::correggi_indirizzi($impostazioni[$k]);
        } elseif ($tipo === 'successmessage' && Radaraddress_NF_Settings::acceso('radaraddress_nf_avvisa')) {
            $corr = reset(self::$corrette)[1];
            /* translators: %s: the corrected email address */
            $impostazioni['success_msg'] = rtrim((string)($impostazioni['success_msg'] ?? '')) . '<p>' . esc_html(sprintf(__('We will reply to %s', 'radaraddress-for-ninja-forms'), $corr)) . '</p>';
        }
        return $impostazioni;
    }

    /** La notifica va al visitatore: uno dei destinatari è il suo indirizzo. */
    private static function al_visitatore($impostazioni): bool {
        foreach (explode(',', (string)($impostazioni['to'] ?? '')) as $a) if (self::e_del_visitatore($a)) return true;
        return false;
    }

    /** Il blocco in fondo al messaggio della notifica, solo a chi gestisce il modulo: HTML o testo, come l'azione. */
    public static function email_blocco($messaggio, $dati = [], $impostazioni = []) {
        if (!is_string($messaggio) || self::al_visitatore($impostazioni) || !Radaraddress_NF_Settings::acceso('radaraddress_nf_blocco_email')) return $messaggio;
        $righe = self::righe();
        if (!$righe) return $messaggio;
        if ((string)($impostazioni['email_format'] ?? 'html') === 'html') return $messaggio . '<p>' . implode('<br>', array_map('esc_html', $righe)) . '</p>';
        return rtrim($messaggio) . "\n\n" . implode("\n", $righe);
    }

    /** Le righe del blocco: una per email verificata, una per l'indirizzo. */
    public static function righe(): array {
        $r = [];
        $piu = count(self::$email) > 1;
        foreach (self::$email as $id => $e) {
            /* translators: %s: the outcome of the email check */
            $riga = sprintf(__('Email: %s', 'radaraddress-for-ninja-forms'), self::testo_email($e));
            $r[] = $piu && ($e['etichetta'] ?? '') !== '' ? $e['etichetta'] . ' — ' . $riga : $riga;
        }
        /* translators: %s: the outcome of the address check */
        if (self::$indirizzo !== null) $r[] = sprintf(__('Address: %s', 'radaraddress-for-ninja-forms'), self::testo_indirizzo());
        /* translators: %s: the outcome of the phone check */
        if (self::$telefono !== null) $r[] = sprintf(__('Phone: %s', 'radaraddress-for-ninja-forms'), Radaraddress_NF_Telefono::testo(self::$telefono));
        if ($r) array_unshift($r, self::TESTATA);
        return $r;
    }

    private static function testo_email(array $e): string {
        $t = Radaraddress_NF_Email::etichetta($e['stato']);
        if ($e['corretta'] && $e['originale'] !== '') $t .= ' (' . $e['originale'] . ' → ' . $e['email'] . ')';
        elseif ($e['stato'] === 'typo' && $e['proposta'] !== '') $t .= ' (' . $e['proposta'] . '?)';
        /* translators: %s: the email address the visitor may have meant */
        elseif (($e['simile'] ?? '') !== '') $t .= ' (' . sprintf(__('maybe %s?', 'radaraddress-for-ninja-forms'), $e['simile']) . ')';
        elseif ($e['stato'] === 'not_verified' && !empty($e['errore'])) $t .= ' (' . Radaraddress_NF_API::testo_errore((string)$e['errore']) . ')';
        return $t;
    }

    private static function testo_indirizzo(): string {
        $i = self::$indirizzo;
        $t = self::etichetta_stato($i['stato']);
        if ($i['stato'] === 'not_verified') return $t . ($i['errore'] ? ' (' . Radaraddress_NF_API::testo_errore((string)$i['errore']) . ')' : '');
        if ($i['forma'] !== '') $t .= ' — ' . $i['forma'];
        if ($i['stato'] !== 'verified' && ($i['titolo'] !== '' || $i['motivo'] !== '')) $t .= ' — ' . ($i['titolo'] !== '' ? $i['titolo'] : $i['motivo']);
        return $t;
    }

    /** L'etichetta tradotta di uno stato, dell'indirizzo o dell'email. */
    public static function etichetta_stato(string $stato): string {
        switch ($stato) {
            case 'verified':  return __('verified', 'radaraddress-for-ninja-forms');
            case 'warning':   return __('warning', 'radaraddress-for-ninja-forms');
            case 'to_review': return __('to review', 'radaraddress-for-ninja-forms');
            case 'not_verified': return __('unverified', 'radaraddress-for-ninja-forms');   // «Address: unverified»: l'etichetta dell'email è di un'email
            default:          return Radaraddress_NF_Email::etichetta($stato);
        }
    }

    public static function valore_segnaposto(string $name): string {
        $prima = self::$email ? reset(self::$email) : null;
        switch ($name) {
            case 'radaraddress_email_outcome':  return $prima ? (string)$prima['stato'] : '';
            case 'radaraddress_email_original': return $prima && $prima['corretta'] ? (string)$prima['originale'] : '';
            case 'radaraddress_email_suggestion': return $prima ? Radaraddress_NF_Email::da_proporre($prima) : '';
            case 'radaraddress_outcome':        return self::$indirizzo['stato'] ?? '';
            case 'radaraddress_address':        return self::$indirizzo['forma'] ?? '';
            case 'radaraddress_reason':
                if (self::$indirizzo === null) return '';
                return self::$indirizzo['titolo'] !== '' ? self::$indirizzo['titolo'] : (string)self::$indirizzo['motivo'];
            case 'radaraddress_phone_outcome':       return self::$telefono['stato'] ?? '';
            case 'radaraddress_phone_international': return self::$telefono['numero'] ?? '';
        }
        return '';
    }

    /* ── l'uso del mese (nessun dato personale) ─────────────────────────────── */

    public static function conta(string $tipo, string $stato): void {
        $uso = get_option('radaraddress_nf_uso', []);
        if (!is_array($uso)) $uso = [];
        $mese = wp_date('Y-m');
        $uso[$mese][$tipo][$stato] = (int)($uso[$mese][$tipo][$stato] ?? 0) + 1;
        krsort($uso);
        $uso = array_slice($uso, 0, 3, true);   // gli ultimi tre mesi
        update_option('radaraddress_nf_uso', $uso, false);
    }

    public static function uso_del_mese(): array {
        $uso = get_option('radaraddress_nf_uso', []);
        $m = is_array($uso) ? ($uso[wp_date('Y-m')] ?? []) : [];
        return ['email' => is_array($m['email'] ?? null) ? $m['email'] : [], 'indirizzo' => is_array($m['indirizzo'] ?? null) ? $m['indirizzo'] : [],
                'telefono' => is_array($m['telefono'] ?? null) ? $m['telefono'] : []];
    }
}
