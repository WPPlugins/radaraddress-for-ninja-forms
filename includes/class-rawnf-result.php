<?php
/**
 * Il risultato di una verifica: firma del record della selezione (il proxy firma, il server
 * verifica), lettura dell'esito in uno stato del plugin, confronto degli indirizzi.
 *
 * Tutto quello che c'è qui è puro (niente WordPress se non wp_salt): è la parte coperta dai test
 * senza WordPress (test/test_plugin_ninjaforms.php).
 *
 * (c) 2026 RadarWave di Gianluca Sordiglioni - www.radarwave.it
 */
if (!defined('ABSPATH')) exit;

class Radaraddress_NF_Result {

    /** I campi del record che viaggiano firmati con l'ordine. */
    const CAMPI_FIRMATI = ['address', 'postcode', 'city', 'district', 'country_code', 'outcome', 'kind',
                           'titolo', 'motivo', 'house_number_verified', 'geo', 'source', 'ts'];

    /** Il segreto della firma: le chiavi del sito più il token (cambia token → firme vecchie non valide). */
    public static function segreto(string $token): string {
        $sale = function_exists('wp_salt') ? wp_salt('auth') : 'ra';
        return hash('sha256', $sale . '|' . $token);
    }

    /** JSON canonico: chiavi ordinate ricorsivamente, senza escape inutili. Stabile fra proxy e verificatore. */
    public static function canonico(array $dati): string {
        $dati = self::ordina($dati);
        return json_encode($dati, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    private static function ordina(array $a): array {
        foreach ($a as $k => $v) if (is_array($v)) $a[$k] = self::ordina($v);
        ksort($a);
        return $a;
    }

    /**
     * Dal record dell'API (chiavi inglesi) ai campi firmati: il pezzo che vale — indirizzo
     * normalizzato, esito, coordinate — e il momento.
     */
    public static function estrai(array $result): array {
        $n = $result['normalized'] ?? [];
        return [
            'address'               => (string)($n['address'] ?? ''),
            'postcode'              => (string)($n['postcode'] ?? ''),
            'city'                  => (string)($n['city'] ?? ''),
            'district'              => (string)($result['district'] ?? ''),
            'country_code'          => (string)($n['country_code'] ?? ''),
            'outcome'               => (string)($result['outcome'] ?? ''),
            'kind'                  => (string)($result['outcome_label']['kind'] ?? ''),
            'titolo'                => mb_substr((string)($result['outcome_label']['title'] ?? ''), 0, 120),
            'motivo'                => mb_substr((string)($result['reason'] ?? ''), 0, 400),
            'house_number_verified' => $result['house_number_verified'] ?? null,
            'geo'                   => is_array($result['geo'] ?? null) ? ['lat' => $result['geo']['lat'] ?? null, 'lon' => $result['geo']['lon'] ?? null, 'precision' => $result['geo']['precision'] ?? null] : null,
            'source'                => (string)($result['geo']['source'] ?? ''),
            'ts'                    => time(),
        ];
    }

    /** Firma un record estratto: torna [json canonico, firma]. */
    public static function firma(array $estratto, string $token): array {
        $json = self::canonico($estratto);
        return [$json, hash_hmac('sha256', $json, self::segreto($token))];
    }

    /** Verifica firma e forma: torna il record o null. Il record vale al più 24 ore. */
    public static function verifica(string $json, string $firma, string $token): ?array {
        if ($json === '' || $firma === '' || strlen($json) > 4000) return null;
        if (!hash_equals(hash_hmac('sha256', $json, self::segreto($token)), $firma)) return null;
        $d = json_decode($json, true);
        if (!is_array($d) || self::canonico($d) !== $json) return null;
        if ((int)($d['ts'] ?? 0) < time() - 86400) return null;
        return $d;
    }

    /**
     * Lo stesso indirizzo? L'API scrive «MILANO», Ninja Forms «Milano», la gente mette virgole:
     * si confronta la forma piegata (maiuscole, accenti, spazi, punteggiatura) di via+civico,
     * codice postale, città e paese.
     */
    public static function piega(string $s): string {
        $s = mb_strtolower(trim($s), 'UTF-8');
        if (class_exists('Normalizer')) {
            $d = Normalizer::normalize($s, Normalizer::FORM_D);
            if (is_string($d)) $s = preg_replace('/\p{Mn}+/u', '', $d);
        }
        $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s);
        return trim(preg_replace('/\s+/u', ' ', $s));
    }
    public static function stesso_indirizzo(array $firmato, array $ordine): bool {
        foreach (['address', 'postcode', 'city', 'country_code'] as $k) {
            $a = self::piega((string)($firmato[$k] ?? '')); $b = self::piega((string)($ordine[$k] ?? ''));
            if ($k === 'postcode') { $a = str_replace(' ', '', $a); $b = str_replace(' ', '', $b); }   // «1012 PH» = «1012PH»
            if ($a !== $b) return false;
        }
        return true;
    }

    /**
     * Lo stato del plugin dall'esito dell'API: da_controllare (via/città non trovata, dati
     * incompleti, civico non trovato su via verificata), avviso (gli altri warning, civico non
     * verificabile), verificato (ok/modified), non_verificato (API non raggiunta: con il motivo).
     */
    public static function stato(?array $result, ?string $errore = null): array {
        if ($errore !== null) return ['stato' => 'non_verificato', 'motivo' => $errore];
        if (!is_array($result)) return ['stato' => 'non_verificato', 'motivo' => 'empty_response'];
        $outcome = (string)($result['outcome'] ?? '');
        $kind    = (string)($result['outcome_label']['kind'] ?? '');
        $tok     = preg_split('/\s+/', $outcome, -1, PREG_SPLIT_NO_EMPTY);
        if ($kind === 'error') return ['stato' => 'da_controllare', 'motivo' => $outcome];
        if (in_array('HOUSE_NUMBER_NOT_FOUND', $tok, true)) return ['stato' => 'da_controllare', 'motivo' => $outcome];
        if ($kind === 'warning') return ['stato' => 'avviso', 'motivo' => $outcome];
        if (($result['house_number_verified'] ?? null) === false) return ['stato' => 'avviso', 'motivo' => 'house_number_unverified'];
        return ['stato' => 'verificato', 'motivo' => $outcome];
    }

    /**
     * L'esito del telefono (telefono.php) nei valori stabili degli altri plugin: [stato, numero in forma
     * internazionale]. Stati: valid, warning, invalid, not_verified (API muta); `missing` lo decide il plugin
     * senza chiamare l'API. Il numero del cliente non si cambia mai da solo: l'E.164 si mostra accanto.
     */
    public static function telefono(?array $result): array {
        if (!is_array($result)) return ['not_verified', ''];
        $d = is_array($result['detail'][0] ?? null) ? $result['detail'][0] : [];
        $kind = (string)($result['kind'] ?? ($d['kind'] ?? ''));
        $e164 = (string)($d['e164'] ?? '');
        if ($kind === 'error' || (isset($d['valid']) && !$d['valid'])) return ['invalid', ''];
        return [$kind === 'warning' ? 'warning' : 'valid', $e164];
    }

    /** L'ordine dei quattro stati, dal peggiore: per il metadato riassuntivo dell'ordine. */
    public static function peggiore(string $a, string $b): string {
        $rango = ['da_controllare' => 0, 'non_verificato' => 1, 'in_verifica' => 2, 'avviso' => 3, 'verificato' => 4, '' => 5];
        return ($rango[$a] ?? 5) <= ($rango[$b] ?? 5) ? $a : $b;
    }
}
