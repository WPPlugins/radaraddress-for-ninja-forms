<?php
/**
 * La verifica dell'email: la chiamata a /email e la lettura dell'esito nei sette stati del
 * plugin, inglesi e stabili come negli altri plugin RadarAddress (valid, corrected, typo,
 * cannot_receive, disposable, role, not_verified). La logica di lettura è quella di EsitoEmail
 * del plugin Convert Forms: le keyword dell'API nelle due lingue, la correzione come flag a parte
 * dallo stato (una casella generica può anche essere corretta).
 *
 * (c) 2026 RadarWave di Gianluca Sordiglioni - www.radarwave.it
 */
if (!defined('ABSPATH')) exit;

class Radaraddress_NF_Email {
    const STATI = ['valid', 'corrected', 'typo', 'kept_as_written', 'cannot_receive', 'disposable', 'role', 'not_verified'];
    /** «Chi insiste ha ragione»: alla seconda verifica dello stesso indirizzo nello stesso modulo (in un'ora) lo si tiene com'è scritto. */
    const INSISTENZA_SOGLIA = 2;
    const INSISTENZA_FINESTRA = 3600;

    private const KEYWORD = [
        'corrected'      => ['EMAIL_DOMAIN', 'EMAIL_DOMINIO'],
        'typo'           => ['EMAIL_TYPO', 'EMAIL_REFUSO'],
        'cannot_receive' => ['EMAIL_DOMAIN_NOT_FOUND', 'EMAIL_DOMINIO_INESISTENTE', 'EMAIL_INVALID', 'EMAIL_NON_VALIDA'],
        'disposable'     => ['EMAIL_DISPOSABLE', 'EMAIL_USA_E_GETTA'],
        'role'           => ['EMAIL_ROLE_BASED', 'EMAIL_GENERICA'],
        'not_verified'   => ['EMAIL_EMPTY', 'EMAIL_VUOTA'],
    ];

    /**
     * Verifica un'email (una verifica leggera): torna l'esito letto (vedi da_singola) più
     * 'errore' (null, o l'errore tipizzato dell'API: timeout, unauthorized, payment_required…) e
     * 'tenuta' (l'indirizzo è tenuto com'è perché la persona ha insistito).
     * Con $ip e $modulo la verifica conta le insistenze (vedi insistenza): alla seconda la chiamata
     * parte con fix_typos false e l'API non corregge niente, nemmeno d'ufficio.
     */
    public static function verifica(string $email, int $timeout = 3, string $ip = '', string $modulo = ''): array {
        $tiene = $ip !== '' && self::insistenza($ip, $email, $modulo) >= self::INSISTENZA_SOGLIA;
        $body = ['email' => $email, 'precision' => Radaraddress_NF_Settings::refusi()];
        if ($tiene) $body['fix_typos'] = false;
        $r = Radaraddress_NF_API::chiama('email.php', $body, $timeout);
        if (!$r['ok']) {
            if (in_array($r['errore'], ['unauthorized', 'payment_required'], true)) update_option('radaraddress_nf_blocco', $r['errore'], false);
            return self::non_verificata() + ['errore' => (string)$r['errore']];
        }
        if (get_option('radaraddress_nf_blocco', '') !== '') update_option('radaraddress_nf_blocco', '', false);
        $e = self::da_singola($r['json']) + ['errore' => null];
        if ($tiene && self::da_proporre($e) !== '') {
            // c'era una proposta e la persona ha insistito: l'indirizzo resta com'è scritto e l'esito lo dice
            $e['tenuta'] = true;
            if (in_array($e['stato'], ['valid', 'typo'], true)) $e['stato'] = 'kept_as_written';
        }
        return $e;
    }

    /**
     * Quante volte la stessa persona (IP) ha fatto verificare lo stesso indirizzo (minuscolo) nello stesso
     * modulo nell'ultima ora, questa compresa. Un transient per hash(IP | email | modulo); senza IP non si conta.
     */
    public static function insistenza(string $ip, string $email, string $modulo): int {
        if ($ip === '') return 0;
        $k = 'radaraddress_nf_ins_' . md5($ip . '|' . strtolower(trim($email)) . '|' . $modulo);
        $n = (int)get_transient($k) + 1;
        set_transient($k, $n, self::INSISTENZA_FINESTRA);
        return $n;
    }

    /** L'indirizzo che la persona forse intendeva: il simile_a dell'API, o il refuso proposto. '' se non c'è. */
    public static function da_proporre(array $e): string {
        $p = (string)($e['simile'] ?? '');
        if ($p === '') $p = (string)($e['proposta'] ?? '');
        return $p;
    }

    /** Il messaggio sotto il campo: la domanda «Forse intendevi …?». La proposta non si applica mai da sola. */
    public static function messaggio_forse(string $proposta): string {
        /* translators: %s: the email address the visitor probably meant */
        return sprintf(__('Did you mean %s? If the address is right as it is, submit the form again.', 'radaraddress-for-ninja-forms'), $proposta);
    }

    /**
     * Un lotto di email (la verifica delle voci esistenti): [chiave => email] → [chiave => esito],
     * oppure ['errore' => …] se la chiamata non riesce (allora nessuna voce è stata verificata).
     */
    public static function verifica_lotto(array $email, int $timeout = 30): array {
        if (!$email) return [];
        $el = [];
        foreach ($email as $k => $e) $el[] = ['id' => (string)$k, 'email' => (string)$e];
        $r = Radaraddress_NF_API::chiama('email.php', ['elementi' => $el, 'precision' => Radaraddress_NF_Settings::refusi()], $timeout);
        if (!$r['ok']) {
            if (in_array($r['errore'], ['unauthorized', 'payment_required'], true)) update_option('radaraddress_nf_blocco', $r['errore'], false);
            return ['errore' => (string)$r['errore']];
        }
        if (get_option('radaraddress_nf_blocco', '') !== '') update_option('radaraddress_nf_blocco', '', false);
        $out = [];
        foreach ((array)($r['json']['results'] ?? []) as $i => $riga) {
            $k = (string)($riga['id'] ?? $el[$i]['id'] ?? $i);
            $out[$k] = self::da_singola(is_array($riga['result'] ?? null) ? $riga['result'] : null) + ['errore' => null];
        }
        return $out;
    }

    public static function stato_da_esito(string $esito): string {
        $tok = preg_split('/\s+/', strtoupper(trim($esito)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach (['cannot_receive', 'disposable', 'typo', 'not_verified', 'role', 'corrected'] as $stato) {
            foreach (self::KEYWORD[$stato] as $k) if (in_array($k, $tok, true)) return $stato;
        }
        return 'valid';
    }

    public static function ha_correzione(string $esito): bool {
        $tok = preg_split('/\s+/', strtoupper(trim($esito)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return (bool)array_intersect(self::KEYWORD['corrected'], $tok);
    }

    /** Dal JSON della chiamata singola: ['stato', 'corretta', 'email', 'originale', 'proposta', 'simile', 'tenuta']. */
    public static function da_singola(?array $result): array {
        if (!is_array($result)) return self::non_verificata();
        $esito     = (string)($result['outcome'] ?? $result['esito'] ?? '');
        $stato     = self::stato_da_esito($esito);
        $email     = (string)($result['email'] ?? '');
        $originale = (string)($result['corrected_from'] ?? $result['corretta_da'] ?? '');
        $proposta  = (string)($result['suggestion'] ?? $result['suggerimento'] ?? '');
        // similar_to è solo un segnale: l'indirizzo che forse si intendeva, mai una correzione
        $simile    = sanitize_text_field((string)($result['similar_to'] ?? $result['simile_a'] ?? ''));
        $corretta  = self::ha_correzione($esito) && $originale !== '' && $email !== '';
        if ($stato === 'corrected' && !$corretta) $stato = 'valid';
        return ['stato' => $stato, 'corretta' => $corretta, 'email' => $corretta ? $email : '', 'originale' => $corretta ? $originale : '',
                'proposta' => $stato === 'typo' ? sanitize_text_field($proposta) : '', 'simile' => $simile, 'tenuta' => false];
    }

    public static function non_verificata(): array {
        return ['stato' => 'not_verified', 'corretta' => false, 'email' => '', 'originale' => '', 'proposta' => '', 'simile' => '', 'tenuta' => false];
    }

    /** La casella non riceve: dominio morto, sintassi, usa-e-getta. */
    public static function non_riceve(string $stato): bool {
        return in_array($stato, ['cannot_receive', 'disposable'], true);
    }

    /** L'etichetta tradotta di uno stato, per il blocco nell'email e il riquadro dell'uso. */
    public static function etichetta(string $stato): string {
        switch ($stato) {
            case 'valid':          return __('valid', 'radaraddress-for-ninja-forms');
            case 'corrected':      return __('corrected', 'radaraddress-for-ninja-forms');
            case 'typo':           return __('possible typo', 'radaraddress-for-ninja-forms');
            case 'kept_as_written': return __('kept as written', 'radaraddress-for-ninja-forms');
            case 'cannot_receive': return __('cannot receive mail', 'radaraddress-for-ninja-forms');
            case 'disposable':     return __('disposable mailbox', 'radaraddress-for-ninja-forms');
            case 'role':           return __('role address', 'radaraddress-for-ninja-forms');
            default:               return __('not verified', 'radaraddress-for-ninja-forms');
        }
    }
}
