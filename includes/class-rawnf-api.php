<?php
/**
 * Il client dell'API di RadarAddress: token (cifrato nelle opzioni), chiamate con wp_remote_*,
 * Accept-Language della lingua del sito, User-Agent che dice chi siamo (è la misura «quanti
 * negozi usano il plugin», letta in api_usage), errori tipizzati.
 *
 * La lingua NON va mai nel corpo (`language`): con `it` l'API risponderebbe con chiavi e codici
 * italiani e il plugin leggerebbe due vocabolari. In Accept-Language i testi seguono la lingua
 * e le chiavi restano inglesi.
 *
 * (c) 2026 RadarWave di Gianluca Sordiglioni - www.radarwave.it
 */
if (!defined('ABSPATH')) exit;

class Radaraddress_NF_API {
    const OPZIONE_TOKEN = 'radaraddress_nf_token';
    const LINGUE = ['it', 'en', 'de', 'fr', 'es', 'nl', 'pt', 'sv', 'no', 'fi', 'da', 'is', 'el'];

    /* ── token ─────────────────────────────────────────────────────────────── */

    /**
     * Cifra con le chiavi di wp-config.php (AES-256-GCM, «enc2:» + IV, tag e testo cifrato). Senza OpenSSL o
     * senza chiavi il token resta in chiaro e le impostazioni lo scrivono accanto al campo.
     */
    public static function cifra(string $t): string {
        if ($t === '' || !function_exists('openssl_encrypt') || !defined('AUTH_KEY') || !defined('SECURE_AUTH_KEY')) return $t;
        $iv = random_bytes(12);
        $tag = '';
        $c = openssl_encrypt($t, 'aes-256-gcm', hash('sha256', AUTH_KEY . SECURE_AUTH_KEY, true), OPENSSL_RAW_DATA, $iv, $tag);
        return ($c === false || strlen((string)$tag) !== 16) ? $t : 'enc2:' . base64_encode($iv . $tag . $c);
    }
    /**
     * Con chiavi diverse (sito spostato) o un valore cambiato il tag del GCM non corrisponde e il token è vuoto.
     * «enc:» è il formato di prima (AES-256-CBC): si legge ancora, e al primo salvataggio diventa «enc2:».
     */
    public static function decifra(string $s): string {
        $gcm = str_starts_with($s, 'enc2:');
        if (!$gcm && !str_starts_with($s, 'enc:')) return $s;
        if (!function_exists('openssl_decrypt') || !defined('AUTH_KEY') || !defined('SECURE_AUTH_KEY')) return '';
        $raw = base64_decode(substr($s, $gcm ? 5 : 4), true);
        $k = hash('sha256', AUTH_KEY . SECURE_AUTH_KEY, true);
        if ($gcm) {
            if ($raw === false || strlen($raw) < 29) return '';
            $t = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $k, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
            return $t === false ? '' : $t;
        }
        if ($raw === false || strlen($raw) < 17) return '';
        $t = openssl_decrypt(substr($raw, 16), 'aes-256-cbc', $k, OPENSSL_RAW_DATA, substr($raw, 0, 16));
        // con chiavi diverse il CBC senza firma «riesce» una volta su 256 e dà byte a
        // caso: un token è fatto di soli caratteri stampabili
        return ($t === false || !preg_match('/^[\x21-\x7e]+$/', $t)) ? '' : $t;
    }
    public static function token(): string {
        return self::decifra((string)get_option(self::OPZIONE_TOKEN, ''));
    }
    public static function salva_token(string $t): void {
        $t = trim($t);
        update_option(self::OPZIONE_TOKEN, $t === '' ? '' : self::cifra($t), false);
    }
    public static function token_cifrato(): bool {
        $s = (string)get_option(self::OPZIONE_TOKEN, '');
        return str_starts_with($s, 'enc2:') || str_starts_with($s, 'enc:');
    }

    /* ── lingua e intestazioni ─────────────────────────────────────────────── */

    /** La lingua del sito WordPress ridotta alle nostre tredici; altrimenti inglese. */
    public static function lingua(): string {
        $l = strtolower(substr((string)(function_exists('determine_locale') ? determine_locale() : get_locale()), 0, 2));
        if ($l === 'nb' || $l === 'nn') $l = 'no';
        return in_array($l, self::LINGUE, true) ? $l : 'en';
    }
    public static function user_agent(): string {
        return 'RadarAddress-NinjaForms/' . RADARADDRESS_NF_VERSION . ' (' . home_url() . ')';
    }
    private static function intestazioni(string $token): array {
        $h = [
            'Authorization'   => 'Bearer ' . $token,
            'Content-Type'    => 'application/json',
            'Accept-Language' => self::lingua(),
        ];
        if (self::$contesto[0] !== '') $h['X-RadarAddress-Form-Page'] = self::$contesto[0];
        if (self::$contesto[1] !== '') $h['X-RadarAddress-Form'] = self::$contesto[1];
        return $h;
    }

    /* ── da dove ───────────────────────────────────────────────────────────── *
     * Dove sta il modulo che fa chiamare l'API: la pagina (schema, dominio e percorso: MAI la query,
     * che può portare chiavi d'ordine o email) e quale modulo e posizione («checkout/billing»,
     * «order/shipping»). Viaggiano nelle intestazioni X-RadarAddress-Form-Page e X-RadarAddress-Form
     * e nel registro del servizio ogni verifica si ritrova col suo modulo. Vale per le chiamate che
     * seguono, finché non si cambia. */

    private static array $contesto = ['', ''];

    public static function contesto(string $pagina, string $modulo): void {
        $p = wp_parse_url(trim($pagina));
        $url = (is_array($p) && !empty($p['host']))
            ? strtolower((string)($p['scheme'] ?? 'https')) . '://' . strtolower((string)$p['host'])
              . (isset($p['port']) ? ':' . (int)$p['port'] : '') . (string)($p['path'] ?? '/')
            : '';
        self::$contesto = [substr($url, 0, 255), substr(sanitize_text_field($modulo), 0, 120)];
    }

    /**
     * Dove si compra un pacchetto: la pagina Crediti del sito col dialogo del contatore già
     * aperto (e la taglia preselezionata, se si sa quanto manca); senza accesso, il login riporta lì.
     * Regola per tutti i plugin: dal plugin comprare deve essere facile.
     */
    /* ── servizio ───────────────────────────────────────────────────────────── *
     * Il token è di RadarAddress o di un partner che rivende il servizio con la sua API (stessi
     * endpoint, un altro indirizzo). L'elenco dei servizi lo decidiamo NOI, nel codice: un indirizzo
     * libero lascerebbe usare il plugin con qualunque API compatibile. Oggi c'è solo RadarAddress;
     * un partner si aggiunge qui col suo indirizzo quando c'è l'accordo. Col servizio di un partner il
     * plugin non mostra MAI link al nostro sito (account, pacchetti, abbonamenti): il cliente è suo. */

    const OPZIONE_SERVIZIO = 'radaraddress_nf_servizio';
    /** chiave => [nome mostrato, indirizzo dell'API (null = RADARADDRESS_API_URL)] */
    const SERVIZI = [
        'radaraddress' => ['RadarAddress', null],
    ];

    public static function servizio(): string {
        $s = (string)get_option(self::OPZIONE_SERVIZIO, 'radaraddress');
        return isset(self::SERVIZI[$s]) ? $s : 'radaraddress';
    }
    public static function url_api(): string {
        $api = self::SERVIZI[self::servizio()][1];
        return rtrim($api ?? RADARADDRESS_API_URL, '/');
    }
    /** Vero se il servizio è RadarAddress: solo allora i link al nostro sito. */
    public static function nostro(): bool {
        return self::servizio() === 'radaraddress';
    }

    public static function url_pacchetto(string $contatore = 'contatto', int $taglia = 0): string {
        if (!self::nostro()) return '';
        return RADARADDRESS_SITE_URL . '/' . self::lingua() . '/crediti.php?compra=' . rawurlencode($contatore) . ($taglia > 0 ? '&taglia=' . $taglia : '');
    }

    /** Le taglie del listino «contatto»: solo le taglie, mai i prezzi (il listino sta sul sito). */
    const TAGLIE_CONTATTO = [1000, 5000, 10000, 25000, 50000, 100000, 250000];

    /** Il pacchetto che copre quante verifiche mancano: la taglia più piccola che basta (la più grande, oltre). */
    public static function url_pacchetto_per(int $mancano): string {
        if (!self::nostro()) return '';
        if ($mancano < 1) return self::url_pacchetto('contatto');
        foreach (self::TAGLIE_CONTATTO as $t) if ($t >= $mancano) return self::url_pacchetto('contatto', $t);
        return self::url_pacchetto('contatto', self::TAGLIE_CONTATTO[count(self::TAGLIE_CONTATTO) - 1]);
    }

    /** Dove si attiva l'abbonamento al contatore: la pagina Crediti col dialogo dell'abbonamento già aperto. */
    public static function url_abbonamento(string $contatore = 'contatto'): string {
        if (!self::nostro()) return '';
        return RADARADDRESS_SITE_URL . '/' . self::lingua() . '/crediti.php?apri=abbonamento&compra=' . rawurlencode($contatore);
    }

    /* ── chiamate ──────────────────────────────────────────────────────────── */

    /**
     * Una chiamata all'API. Torna ['ok' => bool, 'status' => int, 'json' => array|null,
     * 'errore' => string|null] con l'errore tipizzato: 'no_token', 'timeout', 'unreachable',
     * 'unauthorized' (401), 'payment_required' (402), 'rate_limited' (429), 'server_error' (5xx),
     * 'bad_response'.
     */
    public static function chiama(string $endpoint, ?array $body, int $timeout = 5, string $metodo = 'POST'): array {
        $token = self::token();
        if ($token === '') return ['ok' => false, 'status' => 0, 'json' => null, 'errore' => 'no_token'];
        $url = self::url_api() . '/' . ltrim($endpoint, '/');
        $args = [
            'method'     => $metodo,
            'timeout'    => $timeout,
            'headers'    => self::intestazioni($token),
            'user-agent' => self::user_agent(),
        ];
        if ($body !== null) $args['body'] = wp_json_encode($body);
        $r = wp_remote_request($url, $args);
        if (is_wp_error($r)) {
            $msg = $r->get_error_message();
            return ['ok' => false, 'status' => 0, 'json' => null, 'errore' => (stripos($msg, 'timed out') !== false || stripos($msg, 'timeout') !== false) ? 'timeout' : 'unreachable'];
        }
        $status = (int)wp_remote_retrieve_response_code($r);
        $json = json_decode((string)wp_remote_retrieve_body($r), true);
        $err = null;
        if ($status === 401) $err = 'unauthorized';
        elseif ($status === 402) $err = 'payment_required';
        elseif ($status === 429) $err = 'rate_limited';
        elseif ($status >= 500) $err = 'server_error';
        elseif (!is_array($json)) $err = 'bad_response';
        elseif ($status >= 400) $err = (string)($json['error']['code'] ?? 'error');
        return ['ok' => $err === null && !empty($json['ok']), 'status' => $status, 'json' => is_array($json) ? $json : null, 'errore' => $err];
    }

    /** Il testo leggibile di un errore tipizzato, per le impostazioni e le note d'ordine. */
    public static function testo_errore(string $e): string {
        switch ($e) {
            case 'no_token':         return __('No API token: paste it in Ninja Forms → RadarAddress.', 'radaraddress-for-ninja-forms');
            case 'timeout':          return __('RadarAddress did not answer in time.', 'radaraddress-for-ninja-forms');
            case 'unreachable':      return __('RadarAddress could not be reached.', 'radaraddress-for-ninja-forms');
            case 'unauthorized':     return __('The API token is not valid or has expired.', 'radaraddress-for-ninja-forms');
            case 'payment_required': return self::nostro() ? __('No verifications left this month: add a pack on radaraddress.com.', 'radaraddress-for-ninja-forms')
                                                           : __('No verifications left this month: add credit with the provider of your token.', 'radaraddress-for-ninja-forms');
            case 'rate_limited':     return __('Too many requests: try again in a minute.', 'radaraddress-for-ninja-forms');
            case 'server_error':     return __('RadarAddress returned an error.', 'radaraddress-for-ninja-forms');
            /* translators: %s: error code */
            default:                 return sprintf(__('RadarAddress error: %s', 'radaraddress-for-ninja-forms'), $e);
        }
    }

    /* ── endpoint usati ────────────────────────────────────────────────────── *
     * I nomi dei FILE (contatto.php, credito.php…), non gli alias inglesi del .htaccess:
     * rispondono con le chiavi inglesi lo stesso (la lingua sta in Accept-Language) e
     * funzionano anche sul server incorporato di PHP, dove il .htaccess non c'è. */

    public static function credit(): array {
        return self::chiama('credito.php', null, 8, 'GET');
    }

    /** /credit letto una volta per richiesta: conteggio, avvio e piano lo chiedono insieme. */
    private static ?array $credito = null;
    public static function dimentica_credito(): void { self::$credito = null; }

    /** Il contatore «contatto» di /credit (chiavi inglesi; le italiane per sicurezza), null se l'API non risponde. */
    private static function contatore_contatto(): ?array {
        if (self::$credito === null) self::$credito = self::credit();
        if (!self::$credito['ok']) return null;
        $c = self::$credito['json']['counters']['contact'] ?? self::$credito['json']['contatori']['contatto'] ?? null;
        return is_array($c) ? $c : null;
    }

    /** Le verifiche contatto disponibili adesso (null se non si sa). */
    public static function disponibili(): ?int {
        $c = self::contatore_contatto();
        return $c === null ? null : (int)($c['available'] ?? $c['disponibili'] ?? 0);
    }

    /**
     * L'abbonamento al contatore «contatto»: null = l'API non risponde (non si sa), [] = nessun
     * abbonamento, altrimenti ['taglia' => int, 'si_rinnova_il' => string].
     */
    public static function abbonamento(): ?array {
        $c = self::contatore_contatto();
        if ($c === null) return null;
        $a = $c['subscription'] ?? $c['abbonamento'] ?? null;
        if (!is_array($a)) return [];
        $taglia = (int)($a['size'] ?? $a['taglia'] ?? 0);
        return $taglia > 0 ? ['taglia' => $taglia, 'si_rinnova_il' => (string)($a['renews_on'] ?? $a['si_rinnova_il'] ?? '')] : [];
    }

    /** I paesi in servizio: ISO2 → nome nella lingua del sito (cache un giorno). */
    public static function paesi_in_servizio(bool $rinfresca = false): array {
        $chiave = 'radaraddress_nf_paesi_' . self::lingua();
        $c = get_transient($chiave);
        if (is_array($c) && !$rinfresca) return $c;
        $r = self::chiama('nazioni.php?in_service=1', null, 8, 'GET');
        $out = [];
        foreach ((array)($r['json']['countries'] ?? []) as $p) {
            if (!empty($p['in_service']) && !empty($p['iso2'])) $out[strtoupper((string)$p['iso2'])] = (string)($p['name'] ?? $p['iso2']);
        }
        if ($out) { asort($out); set_transient($chiave, $out, DAY_IN_SECONDS); }
        elseif (is_array($c)) return $c;
        return $out;
    }

    /**
     * Verifica un indirizzo (una verifica contatto). $ind = ['address','postcode','city','country_code','state'].
     * Ogni verifica passa da qui (ordine nuovo, ordini esistenti, riprova, azione in blocco, «Verifica di
     * nuovo»): la precisione scelta nelle impostazioni vale per tutte.
     */
    public static function contact(array $ind, array $recapiti = []): array {
        // $recapiti: email e telefono dell'ordine, che la verifica del contatto comprende
        $body = $recapiti + [
            'address'      => (string)($ind['address'] ?? ''),
            'postcode'     => (string)($ind['postcode'] ?? ''),
            'city'         => (string)($ind['city'] ?? ''),
            'country_code' => (string)($ind['country_code'] ?? ''),
            // quanto il motore si spinge per ritrovare un indirizzo scritto male (1-5, 3 = quello di sempre)
            'precision'    => Radaraddress_NF_Settings::precisione(),
        ];
        if (($body['country_code'] === 'IT' || $body['country_code'] === '') && !empty($ind['state'])) $body['province'] = (string)$ind['state'];
        return self::chiama('contatto.php', $body, 5);
    }
}
