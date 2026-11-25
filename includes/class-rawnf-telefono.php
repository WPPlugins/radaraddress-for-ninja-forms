<?php
/**
 * Il telefono: la verifica all'invio (telefono.php, una verifica leggera per numero), il prefisso scelto nel menu
 * accanto al campo e le etichette degli esiti. La tabella dei prefissi (Radaraddress_NF_Prefissi) e l'esito nei
 * valori stabili (Radaraddress_NF_Result::telefono) sono copie del master WooCommerce.
 *
 * Il numero del visitatore non si cambia mai da solo: l'esito e la forma internazionale stanno accanto, nella voce e
 * nelle notifiche. Il prefisso lo sceglie chi compila, col menu: il campo visibile tiene il numero com'è scritto, il
 * paese scelto viaggia negli `extra` dell'invio (radaraddress_tel: id del campo => ISO2, come il record firmato) e il
 * server lo mette davanti al numero nei dati dell'invio, prima che Ninja Forms li salvi. Un numero scritto già con +
 * o 00 resta com'è; lo 0 iniziale si toglie, tranne in Italia, San Marino e Vaticano, dove fa parte del numero.
 *
 * (c) 2026 RadarWave di Gianluca Sordiglioni - www.radarwave.it
 */
if (!defined('ABSPATH')) exit;

class Radaraddress_NF_Telefono {
    /** La chiave degli `extra` col paese scelto nel menu, per campo: radaraddress_tel = {id del campo: ISO2}. */
    const NASCOSTO = 'radaraddress_tel';
    /** Il freno per IP della verifica (come quello dell'email: la verifica parte prima che il modulo sia accettato). */
    const FRENO_MAX = 5;
    const FRENO_FINESTRA = 600;
    /** Dove lo 0 iniziale fa parte del numero. */
    const CON_ZERO = ['IT', 'SM', 'VA'];

    /** Il numero col prefisso del paese davanti: com'è se è vuoto, se ha già + o 00, se non ha cifre o se il paese non ha un prefisso. */
    public static function componi(string $numero, string $iso): string {
        $v = trim($numero);
        $iso = strtoupper(trim($iso));
        $cc = Radaraddress_NF_Prefissi::TABELLA[$iso] ?? '';
        if ($v === '' || $cc === '' || !preg_match('/\d/', $v) || preg_match('/^(\+|00)/', $v)) return $v;
        $resto = in_array($iso, self::CON_ZERO, true) ? $v : ltrim($v, '0');
        return $resto === '' ? $v : '+' . $cc . ' ' . $resto;
    }

    /** Il paese che usa davvero un prefisso condiviso da più paesi, per un numero scritto col +. */
    const PRINCIPALE = ['1' => 'US', '7' => 'RU', '39' => 'IT', '262' => 'RE', '358' => 'FI'];

    /**
     * Il paese da mandare con il numero: per un numero scritto col + o 00 quello del suo prefisso (il servizio
     * confronta il prefisso col paese: +31 con l'Italia sarebbe «numero estero» da controllare), preferendo $iso se il
     * prefisso è il suo; altrimenti $iso.
     */
    public static function paese_per(string $numero, string $iso): string {
        $iso = self::iso_valido($iso);
        if (!preg_match('/^(?:\+|00)\s*(\d{1,3})/', trim($numero), $m)) return $iso;
        $cifre = preg_replace('/\D/', '', substr(trim($numero), str_starts_with(trim($numero), '+') ? 1 : 2));
        for ($n = 3; $n >= 1; $n--) {
            $cc = substr((string)$cifre, 0, $n);
            if ($iso !== '' && (Radaraddress_NF_Prefissi::TABELLA[$iso] ?? '') === $cc) return $iso;
            if (isset(self::PRINCIPALE[$cc])) return self::PRINCIPALE[$cc];
            $trovati = array_keys(Radaraddress_NF_Prefissi::TABELLA, $cc, true);
            if ($trovati) return $trovati[0];
        }
        return $iso;
    }

    /** Un paese della tabella dei prefissi, o ''. */
    public static function iso_valido(string $iso): string {
        $iso = strtoupper(trim($iso));
        return isset(Radaraddress_NF_Prefissi::TABELLA[$iso]) ? $iso : '';
    }

    /**
     * Il paese di partenza del menu e dei numeri senza prefisso, quando il modulo non ne dice uno: quello predefinito
     * delle impostazioni (o della lingua, se in servizio), poi la regione della lingua del sito (en_GB → GB), poi il
     * paese della lingua. Come negli altri plugin.
     */
    public static function paese_predefinito(): string {
        $p = Radaraddress_NF_Settings::paese_default();
        if ($p === '') $p = strtoupper((string)Radaraddress_NF_Settings::opzione('radaraddress_nf_paese_default'));
        if (isset(Radaraddress_NF_Prefissi::TABELLA[$p])) return $p;
        $loc = function_exists('determine_locale') ? (string)determine_locale() : (string)get_locale();
        $r = strtoupper((string)substr((string)strrchr($loc, '_'), 1));
        if (isset(Radaraddress_NF_Prefissi::TABELLA[$r])) return $r;
        return Radaraddress_NF_Settings::paese_della_lingua();
    }

    /**
     * Verifica un numero (una verifica leggera): ['stato' (valid, warning, invalid, not_verified), 'numero' (forma
     * internazionale, '' se non c'è), 'scritto', 'errore' (null o l'errore tipizzato dell'API)]. Mai un'eccezione.
     */
    public static function verifica(string $numero, string $iso, string $ip, int $timeout = 3): array {
        $numero = trim($numero);
        if (self::freno($ip)) return ['stato' => 'not_verified', 'numero' => '', 'scritto' => $numero, 'errore' => 'rate_limited'];
        $body = ['phone' => $numero];
        $iso = self::paese_per($numero, $iso);
        if ($iso !== '') $body['country_code'] = $iso;
        $r = Radaraddress_NF_API::chiama('telefono.php', $body, $timeout);
        if (!$r['ok']) {
            if (in_array($r['errore'], ['unauthorized', 'payment_required'], true)) update_option('radaraddress_nf_blocco', $r['errore'], false);
            return ['stato' => 'not_verified', 'numero' => '', 'scritto' => $numero, 'errore' => (string)$r['errore']];
        }
        if (get_option('radaraddress_nf_blocco', '') !== '') update_option('radaraddress_nf_blocco', '', false);
        [$stato, $e164] = Radaraddress_NF_Result::telefono(is_array($r['json']) ? $r['json'] : null);
        return ['stato' => $stato, 'numero' => sanitize_text_field($e164), 'scritto' => $numero, 'errore' => null];
    }

    /** L'esito arrivato con la verifica del contatto (`phone_outcome`, uguale a telefono.php), o null se non c'è. */
    public static function da_contatto($esito, string $numero): ?array {
        if (!is_array($esito) || !is_array($esito['detail'][0] ?? null)) return null;
        [$stato, $e164] = Radaraddress_NF_Result::telefono($esito);
        return ['stato' => $stato, 'numero' => sanitize_text_field($e164), 'scritto' => $numero, 'errore' => null];
    }

    /** Freno per IP: al più FRENO_MAX verifiche del telefono ogni FRENO_FINESTRA secondi dallo stesso indirizzo. */
    public static function freno(string $ip): bool {
        if ($ip === '') return false;
        $k = 'radaraddress_nf_freno_tel_' . md5($ip) . '_' . (int)floor(time() / self::FRENO_FINESTRA);
        $n = (int)get_transient($k);
        if ($n >= self::FRENO_MAX) return true;
        set_transient($k, $n + 1, self::FRENO_FINESTRA + 60);
        return false;
    }

    /** L'etichetta tradotta di uno stato del telefono (col nome: «valido» e «non verificato» hanno un genere). */
    public static function etichetta(string $stato): string {
        switch ($stato) {
            case 'valid':   return __('valid number', 'radaraddress-for-ninja-forms');
            case 'warning': return __('number to check', 'radaraddress-for-ninja-forms');
            case 'invalid': return __('invalid number', 'radaraddress-for-ninja-forms');
            default:        return __('number not verified', 'radaraddress-for-ninja-forms');
        }
    }

    /** L'esito in una riga: «valid number — +393331234567», «invalid number», «number not verified (…)». */
    public static function testo(array $t): string {
        $s = self::etichetta((string)$t['stato']);
        if ($t['stato'] === 'not_verified') return $s . (!empty($t['errore']) ? ' (' . Radaraddress_NF_API::testo_errore((string)$t['errore']) . ')' : '');
        return $s . ((string)$t['numero'] !== '' ? ' — ' . $t['numero'] : '');
    }

    /** Lo script del menu e la tabella dei prefissi, una volta per pagina (stampati in fondo alla pagina). */
    public static function assets(): void {
        static $fatto = false;
        if ($fatto) return;
        $fatto = true;
        wp_enqueue_style('radaraddress-nf-front', RADARADDRESS_NF_URL . 'assets/css/ra-nf-front.css', [], RADARADDRESS_NF_VERSION);
        wp_enqueue_script('radaraddress-nf-tel', RADARADDRESS_NF_URL . 'assets/js/ra-nf-tel.js', [], RADARADDRESS_NF_VERSION, true);
        $loc = function_exists('determine_locale') ? (string)determine_locale() : (string)get_locale();
        wp_localize_script('radaraddress-nf-tel', 'radaraddressNfTel', [
            'prefissi'  => Radaraddress_NF_Prefissi::TABELLA,
            // i nomi dei paesi nel menu li dà il browser nella lingua del sito (Intl.DisplayNames)
            'lingua'    => str_replace('_', '-', $loc),
            'etichetta' => __('Phone prefix', 'radaraddress-for-ninja-forms'),
        ]);
    }
}
