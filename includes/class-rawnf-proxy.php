<?php
/**
 * Il proxy dell'autocomplete: POST /wp-json/radaraddress/v1/suggest, aperto (al checkout ci
 * sono anche gli anonimi, e un nonce stantio dalla cache darebbe 403 al negoziante), difeso da
 * un freno per IP (60 suggerimenti e 10 selezioni al minuto), dal controllo dell'Origin quando
 * c'è, e dai tetti dell'API. Il widget manda le chiavi ITALIANE: si ammettono quelle, la stessa
 * lista del proxy del sito (frontend/api-suggerisci.php). Alla selezione il proxy FIRMA il
 * record (ra_signed, ra_signature dentro result): è l'unico posto in cui il server lo vede.
 * Token assente, API spenta, 429 dell'API → risposta vuota «supported:false»: il widget tace.
 *
 * (c) 2026 RadarWave di Gianluca Sordiglioni - www.radarwave.it
 */
if (!defined('ABSPATH')) exit;

class Radaraddress_NF_Proxy {
    const CAMPI = ['sessione', 'azione', 'q', 'cap', 'localita', 'provincia', 'nazione_iso2', 'nazione'];
    const CAMPI_INT = ['nome_id', 'via_id'];
    const MAX_SUGGERIMENTI_MIN = 60;
    const MAX_SELEZIONI_MIN = 10;

    public static function init(): void {
        add_action('rest_api_init', function () {
            register_rest_route('radaraddress-nf/v1', '/suggest', [
                'methods'             => 'POST',
                'callback'            => [__CLASS__, 'suggest'],
                'permission_callback' => '__return_true',
            ]);
        });
    }

    private static function vuota(): WP_REST_Response {
        return new WP_REST_Response(['ok' => true, 'supported' => false, 'phase' => 'unsupported', 'hints' => [], 'truncated' => false], 200);
    }

    private static function ip(): string {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
    }

    /** Freno per IP e minuto: transient con il conteggio. */
    public static function freno(string $tipo, int $tetto): bool {
        $k = 'radaraddress_nf_freno_' . $tipo . '_' . md5(self::ip()) . '_' . (int)floor(time() / 60);
        $n = (int)get_transient($k);
        if ($n >= $tetto) return true;
        set_transient($k, $n + 1, 90);
        return false;
    }

    /** L'Origin (o il Referer) deve essere il sito, quando c'è: un altro sito non usa il nostro token. */
    private static function origine_ok(WP_REST_Request $r): bool {
        $o = (string)($r->get_header('origin') ?: $r->get_header('referer'));
        if ($o === '') return true;
        $h = wp_parse_url($o, PHP_URL_HOST);
        return $h === null || $h === wp_parse_url(home_url(), PHP_URL_HOST);
    }

    public static function suggest(WP_REST_Request $r) {
        if (!self::origine_ok($r)) return new WP_REST_Response(['ok' => false, 'error' => ['code' => 'origin']], 403);
        if (!Radaraddress_NF_Settings::acceso('radaraddress_nf_autocomplete')) return self::vuota();
        $in = $r->get_json_params();
        if (!is_array($in)) return new WP_REST_Response(['ok' => false, 'error' => ['code' => 'json']], 400);
        $body = [];
        foreach (self::CAMPI as $k) if (isset($in[$k]) && is_string($in[$k])) $body[$k] = mb_substr($in[$k], 0, 120);
        foreach (self::CAMPI_INT as $k) if (!empty($in[$k])) $body[$k] = (int)$in[$k];
        if (isset($in['civico']) && is_string($in['civico'])) $body['civico'] = mb_substr($in['civico'], 0, 20);
        $selezione = ($body['azione'] ?? 'suggerisci') === 'seleziona';
        // il paese: solo quelli che il negoziante ha lasciato accesi
        $paese = strtoupper((string)($body['nazione_iso2'] ?? 'IT'));
        if (!in_array($paese, Radaraddress_NF_Settings::paesi(), true)) return self::vuota();
        if (self::freno($selezione ? 'sel' : 'sug', $selezione ? self::MAX_SELEZIONI_MIN : self::MAX_SUGGERIMENTI_MIN)) {
            return self::vuota();
        }
        $token = Radaraddress_NF_API::token();
        if ($token === '') return self::vuota();
        // la pagina e il modulo che il widget dice (in testa a ra-suggerisci.js): nelle intestazioni, non nel corpo
        Radaraddress_NF_API::contesto(is_string($in['pagina'] ?? null) ? $in['pagina'] : '', is_string($in['modulo'] ?? null) ? $in['modulo'] : '');
        $ris = Radaraddress_NF_API::chiama('suggerisci.php', $body, 3);
        if (!$ris['ok']) {
            // 409 sessione di un altro paese / scaduta e 410: il widget li gestisce da sé (nuovo UUID);
            // tutto il resto (token, crediti, tetti, API spenta) → vuoto, fail-open
            $codice = (string)($ris['json']['error']['code'] ?? '');
            if (in_array($ris['status'], [409, 410], true)) return new WP_REST_Response($ris['json'], $ris['status']);
            if (in_array($ris['errore'], ['unauthorized', 'payment_required'], true)) update_option('radaraddress_nf_blocco', $ris['errore'], false);
            return self::vuota();
        }
        $j = $ris['json'];
        if ($selezione && isset($j['result']) && is_array($j['result'])) {
            [$json, $firma] = Radaraddress_NF_Result::firma(Radaraddress_NF_Result::estrai($j['result']), $token);
            $j['result']['ra_signed'] = $json;
            $j['result']['ra_signature'] = $firma;
            if (get_option('radaraddress_nf_blocco', '') !== '') update_option('radaraddress_nf_blocco', '', false);
        }
        return new WP_REST_Response($j, 200);
    }
}
