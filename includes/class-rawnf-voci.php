<?php
/**
 * Le voci: gli esiti salvati (un post meta coi valori stabili), le colonne dell'esportazione, le
 * ultime voci con un esito nella pagina del modulo, e la verifica delle voci già ricevute.
 *
 * L'elenco delle voci di Ninja Forms è una pagina React senza punti di aggancio: la verifica e gli esiti
 * stanno nella pagina del modulo. Con la vista classica (Load Legacy Submissions) le voci sono un elenco
 * di WordPress: due colonne e un riquadro nella voce. La verifica non è mai tutto o niente (quali voci, in
 * che ordine, quante). Il browser manda lotti di LOTTO voci, prima le email, poi gli indirizzi e i telefoni, una
 * chiamata per volta: il freno dell'API è sui lotti e ogni chiamata si può ripetere da sola. Il credito
 * che non basta propone la parte o il pacchetto, mai un piano a rate.
 *
 * L'email NON si corregge nella voce (la voce tiene quello che è stato scritto: l'esito dice `corrected`).
 *
 * (c) 2026 RadarWave di Gianluca Sordiglioni - www.radarwave.it
 */
if (!defined('ABSPATH')) exit;

class Radaraddress_NF_Voci {
    const META = '_radaraddress';
    const LOTTO = 100;
    const CHI = ['nuove', 'tutte'];
    const ORDINI = ['recenti', 'vecchie'];
    /** Le colonne dell'esportazione, nell'ordine: chiave del meta => intestazione (inglese e stabile, come gli esiti). */
    const COLONNE = ['email_outcome' => 'RadarAddress email outcome', 'email_original' => 'RadarAddress email as written', 'email_suggestion' => 'RadarAddress email suggestion',
                     'outcome' => 'RadarAddress address outcome', 'address' => 'RadarAddress verified address', 'reason' => 'RadarAddress reason',
                     'phone_outcome' => 'RadarAddress phone outcome', 'phone_international' => 'RadarAddress phone number (international)'];

    public static function init(): void {
        add_filter('manage_nf_sub_posts_columns', [__CLASS__, 'colonne'], 20);
        add_action('manage_nf_sub_posts_custom_column', [__CLASS__, 'valore_colonna'], 20, 2);
        add_action('add_meta_boxes_nf_sub', [__CLASS__, 'riquadro']);
        add_filter('nf_subs_csv_extra_values', [__CLASS__, 'esporta'], 20, 3);
        add_action('wp_ajax_radaraddress_nf_voci_prepara', [__CLASS__, 'ajax_prepara']);
        add_action('wp_ajax_radaraddress_nf_voci_lotto', [__CLASS__, 'ajax_lotto']);
    }

    /* ── gli esiti della voce ──────────────────────────────────────────────── */

    public static function esiti(int $id): array {
        $x = get_post_meta($id, self::META, true);
        return is_array($x) ? $x : [];
    }

    /** I valori della voce, uniti a quelli che ha già (la fase delle email non cancella l'indirizzo). */
    public static function scrivi(int $id, array $valori): void {
        update_post_meta($id, self::META, array_merge(self::esiti($id), $valori));
    }

    /* ── la vista classica delle voci e l'esportazione ─────────────────────── */

    public static function colonne($colonne) {
        if (!is_array($colonne)) return $colonne;
        $colonne['radaraddress_email'] = 'RadarAddress email';
        $colonne['radaraddress_address'] = 'RadarAddress address';
        $colonne['radaraddress_phone'] = 'RadarAddress phone';
        return $colonne;
    }

    public static function valore_colonna($colonna, $id = 0): void {
        if ($colonna === 'radaraddress_email') echo esc_html((string)(self::esiti((int)$id)['email_outcome'] ?? ''));
        elseif ($colonna === 'radaraddress_address') echo esc_html((string)(self::esiti((int)$id)['outcome'] ?? ''));
        elseif ($colonna === 'radaraddress_phone') echo esc_html((string)(self::esiti((int)$id)['phone_outcome'] ?? ''));
    }

    public static function riquadro(): void {
        add_meta_box('radaraddress', 'RadarAddress', [__CLASS__, 'riquadro_html'], 'nf_sub', 'side');
    }

    public static function riquadro_html($post): void {
        $righe = Radaraddress_NF_Invio::righe_da_valori(self::esiti((int)$post->ID));
        array_shift($righe);
        echo $righe ? '<p>' . implode('<br>', array_map('esc_html', $righe)) . '</p>' : '<p>' . esc_html__('Not verified.', 'radaraddress-for-ninja-forms') . '</p>';
    }

    /** La difesa dalle formule dei fogli di calcolo: l'email l'ha scritta il visitatore. */
    private static function cella(string $v): string {
        return $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) ? "'" . $v : $v;
    }

    /** Le colonne dell'esportazione. Il filtro arriva una volta per le intestazioni e una per ogni gruppo di voci: [0][0] le intestazioni, [1][0] le righe. */
    public static function esporta($csv, $voci = [], $form = null) {
        if (!is_array($csv) || !is_array($csv[0][0] ?? null)) return $csv;
        $csv[0][0] = array_merge($csv[0][0], array_values(self::COLONNE));
        $righe = is_array($csv[1][0] ?? null) ? $csv[1][0] : [];
        $voci = is_array($voci) ? array_values($voci) : [];
        if (!$voci || count($voci) !== count($righe)) return $csv;   // un campo ripetuto fa più righe per voce: si lascia com'è
        $n = 0;
        foreach ($righe as $k => $riga) {
            $v = $voci[$n++];
            $x = is_object($v) ? self::esiti((int)$v->get_id()) : [];
            foreach (array_keys(self::COLONNE) as $c) $riga[] = self::cella((string)($x[$c] ?? ''));
            $righe[$k] = $riga;
        }
        $csv[1][0] = $righe;
        return $csv;
    }

    /* ── quali voci ────────────────────────────────────────────────────────── */

    /** Gli id delle voci del modulo, dalla più recente: quelle pubblicate, non le cestinate. */
    private static function tutte(int $form_id): array {
        return array_map('intval', get_posts(['post_type' => 'nf_sub', 'post_status' => 'publish', 'fields' => 'ids', 'posts_per_page' => -1, 'orderby' => 'ID', 'order' => 'DESC',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- è come Ninja Forms lega le voci al modulo; solo nella pagina dell'amministrazione
            'meta_query' => [['key' => '_form_id', 'value' => $form_id]]]));
    }

    private static function gia_verificate(int $form_id): array {
        $ids = get_posts(['post_type' => 'nf_sub', 'post_status' => 'publish', 'fields' => 'ids', 'posts_per_page' => -1,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- come sopra
            'meta_query' => [['key' => '_form_id', 'value' => $form_id], ['key' => self::META, 'compare' => 'EXISTS']]]);
        return array_fill_keys(array_map('intval', $ids), true);
    }

    /** Quante voci ci sono e quante non hanno ancora un esito: il conteggio sopra il bottone. */
    public static function conteggi(int $form_id): array {
        $tutte = self::tutte($form_id);
        $fatte = self::gia_verificate($form_id);
        return ['tutte' => count($tutte), 'nuove' => count(array_filter($tutte, fn($id) => !isset($fatte[$id])))];
    }

    /** Le voci scelte, nell'ordine scelto; $quanti 0 = tutte. */
    public static function scelte(int $form_id, string $chi, string $ordine, int $quanti): array {
        $ids = self::tutte($form_id);
        if ($chi !== 'tutte') {
            $fatte = self::gia_verificate($form_id);
            $ids = array_values(array_filter($ids, fn($id) => !isset($fatte[$id])));
        }
        if ($ordine === 'vecchie') $ids = array_reverse($ids);
        return $quanti > 0 ? array_slice($ids, 0, $quanti) : $ids;
    }

    /** Le verifiche disponibili: ['leggere' => int|null, 'contatto' => int|null], null se non si sa. */
    private static function disponibili(): array {
        $r = Radaraddress_NF_API::credit();
        $c = $r['ok'] ? ($r['json']['counters'] ?? $r['json']['contatori'] ?? []) : [];
        $n = function (array $chiavi) use ($c): ?int {
            foreach ($chiavi as $k) if (is_array($c[$k] ?? null)) return (int)($c[$k]['available'] ?? $c[$k]['disponibili'] ?? 0);
            return null;
        };
        return ['leggere' => $n(['light', 'leggere']), 'contatto' => $n(['contact', 'contatto'])];
    }

    /** Quante voci coprono le verifiche disponibili; null se non si sa. Email e telefono consumano tutti e due una verifica leggera per voce. */
    public static function copre(array $disponibili, bool $email, bool $indirizzi, bool $telefoni = false): ?int {
        $v = [];
        $leggere = (int)$email + (int)$telefoni;
        if ($leggere && $disponibili['leggere'] !== null) $v[] = intdiv($disponibili['leggere'], $leggere);
        if ($indirizzi && $disponibili['contatto'] !== null) $v[] = $disponibili['contatto'];
        return $v ? min($v) : null;
    }

    /* ── un lotto ──────────────────────────────────────────────────────────── */

    /** Le voci del modulo fra quelle chieste: id => valori dei campi (id del campo => valore). */
    private static function leggi(int $form_id, array $ids): array {
        $campi = array_keys(Radaraddress_NF_Mappa::campi($form_id));
        $out = [];
        foreach ($ids as $id) {
            if ((int)get_post_meta($id, '_form_id', true) !== $form_id) continue;
            $d = [];
            foreach ($campi as $c) {
                $v = get_post_meta($id, '_field_' . $c, true);
                $d[(string)$c] = is_array($v) ? (string)reset($v) : (is_scalar($v) ? trim((string)$v) : '');
            }
            $out[(int)$id] = $d;
        }
        return $out;
    }

    /** Le email di un lotto: il primo campo email non vuoto di ogni voce, una verifica per voce. ['conteggi' => [stato => n], 'errore' => null|errore]. */
    public static function lotto_email(int $form_id, array $ids): array {
        $out = ['conteggi' => [], 'errore' => null];
        if (!Radaraddress_NF_Settings::acceso('radaraddress_nf_email')) return $out;
        $campi = array_keys(Radaraddress_NF_Mappa::campi_di($form_id, ['email']));
        $lotto = [];
        foreach (self::leggi($form_id, $ids) as $id => $d) {
            foreach ($campi as $nome) {
                $v = (string)($d[(string)$nome] ?? '');
                if ($v !== '') { $lotto[(string)$id] = $v; break; }
            }
        }
        if (!$lotto) return $out;
        Radaraddress_NF_API::contesto(admin_url('admin.php?page=ninja-forms'), Radaraddress_NF_Invio::modulo($form_id, 'bulk'));
        $esiti = Radaraddress_NF_Email::verifica_lotto($lotto);
        if (isset($esiti['errore'])) { $out['errore'] = (string)$esiti['errore']; return $out; }
        foreach ($lotto as $id => $scritta) {
            $es = $esiti[(string)$id] ?? (Radaraddress_NF_Email::non_verificata() + ['errore' => 'bad_response']);
            $stato = $es['stato'];
            // la correzione che le impostazioni non applicano e il similar_to restano una proposta: mai applicata
            $proposta = (string)$es['simile'];
            if ($es['corretta'] && !Radaraddress_NF_Settings::acceso('radaraddress_nf_correggi')) { $stato = 'typo'; $proposta = $es['email']; $es['corretta'] = false; }
            elseif ($stato === 'typo' && $proposta === '') $proposta = (string)$es['proposta'];
            self::scrivi((int)$id, ['email_outcome' => $stato, 'email_original' => $es['corretta'] ? $es['originale'] : '', 'email' => $es['corretta'] ? $es['email'] : $scritta, 'email_suggestion' => $proposta]);
            $out['conteggi'][$stato] = (int)($out['conteggi'][$stato] ?? 0) + 1;
            Radaraddress_NF_Invio::conta('email', $stato);
        }
        return $out;
    }

    /** Gli indirizzi di un lotto: un lotto di /contact. ['conteggi' => [stato => n], 'errore' => null|errore]. */
    public static function lotto_indirizzi(int $form_id, array $ids): array {
        $out = ['conteggi' => [], 'errore' => null];
        if (!Radaraddress_NF_Settings::acceso('radaraddress_nf_verifica_indirizzo') || !Radaraddress_NF_Mappa::mappato($form_id)) return $out;
        $m = Radaraddress_NF_Mappa::di($form_id);
        $el = [];
        foreach (self::leggi($form_id, $ids) as $id => $d) {
            [$via, $cap, $citta, $prov, $naz] = Radaraddress_NF_Invio::leggi_indirizzo($form_id, $d);
            if ($via === '') continue;
            [$iso2, $nome] = Radaraddress_NF_Invio::paese($naz, $m['nazione_fissa']);
            if ($iso2 === '' && $nome === '') continue;
            if ($iso2 !== '' && !in_array($iso2, Radaraddress_NF_Settings::paesi(), true)) continue;
            $x = ['id' => (string)$id, 'address' => $via, 'postcode' => $cap, 'city' => $citta, 'precision' => Radaraddress_NF_Settings::precisione()];
            if ($iso2 !== '') $x['country_code'] = $iso2; else $x['country'] = $nome;
            if ($iso2 === 'IT' && $prov !== '') $x['province'] = $prov;
            $el[] = $x;
        }
        if (!$el) return $out;
        Radaraddress_NF_API::contesto(admin_url('admin.php?page=ninja-forms'), Radaraddress_NF_Invio::modulo($form_id, 'bulk'));
        $r = Radaraddress_NF_API::chiama('contatto.php', ['elementi' => $el], 60);
        if (!$r['ok']) {
            if (in_array($r['errore'], ['unauthorized', 'payment_required'], true)) update_option('radaraddress_nf_blocco', $r['errore'], false);
            $out['errore'] = (string)$r['errore'];
            return $out;
        }
        if (get_option('radaraddress_nf_blocco', '') !== '') update_option('radaraddress_nf_blocco', '', false);
        foreach ((array)($r['json']['results'] ?? []) as $i => $riga) {
            $id = (int)($riga['id'] ?? ($el[$i]['id'] ?? 0));
            if (!$id) continue;
            $res = is_array($riga['result'] ?? null) ? $riga['result'] : null;
            $es = Radaraddress_NF_Invio::esito_indirizzo($res, $res ? null : 'bad_response', false);
            self::scrivi($id, ['outcome' => $es['stato'], 'address' => $es['forma'], 'reason' => $es['titolo'] !== '' ? $es['titolo'] : $es['motivo']]);
            $out['conteggi'][$es['stato']] = (int)($out['conteggi'][$es['stato']] ?? 0) + 1;
            Radaraddress_NF_Invio::conta('indirizzo', $es['stato']);
        }
        return $out;
    }

    /** I telefoni di un lotto: il primo campo Phone non vuoto di ogni voce, una verifica leggera per numero. ['conteggi' => [stato => n], 'errore' => null|errore]. */
    public static function lotto_telefoni(int $form_id, array $ids): array {
        $out = ['conteggi' => [], 'errore' => null];
        if (!Radaraddress_NF_Settings::acceso('radaraddress_nf_telefono')) return $out;
        $campi = array_keys(Radaraddress_NF_Mappa::campi_telefono($form_id));
        $el = [];
        foreach (self::leggi($form_id, $ids) as $id => $d) {
            foreach ($campi as $c) {
                $v = (string)($d[(string)$c] ?? '');
                if ($v === '') continue;
                // il numero salvato ha già il prefisso, se chi ha compilato l'ha scelto nel menu; altrimenti vale la nazione della voce
                $iso = Radaraddress_NF_Telefono::paese_per($v, Radaraddress_NF_Invio::paese_telefono($form_id, $d));
                $el[] = ['id' => (string)$id, 'phone' => $v] + ($iso !== '' ? ['country_code' => $iso] : []);
                break;
            }
        }
        if (!$el) return $out;
        Radaraddress_NF_API::contesto(admin_url('admin.php?page=ninja-forms'), Radaraddress_NF_Invio::modulo($form_id, 'bulk'));
        $r = Radaraddress_NF_API::chiama('telefono.php', ['elementi' => $el], 30);
        if (!$r['ok']) {
            if (in_array($r['errore'], ['unauthorized', 'payment_required'], true)) update_option('radaraddress_nf_blocco', $r['errore'], false);
            $out['errore'] = (string)$r['errore'];
            return $out;
        }
        foreach ((array)($r['json']['results'] ?? []) as $i => $riga) {
            $id = (int)($riga['id'] ?? ($el[$i]['id'] ?? 0));
            if (!$id) continue;
            [$stato, $numero] = Radaraddress_NF_Result::telefono(is_array($riga['result'] ?? null) ? $riga['result'] : null);
            self::scrivi($id, ['phone_outcome' => $stato, 'phone_international' => sanitize_text_field($numero)]);
            $out['conteggi'][$stato] = (int)($out['conteggi'][$stato] ?? 0) + 1;
            Radaraddress_NF_Invio::conta('telefono', $stato);
        }
        return $out;
    }

    /* ── le chiamate della scheda ──────────────────────────────────────────── */

    /** Il modulo della richiesta, dopo nonce e permesso; altrimenti la risposta d'errore. */
    private static function richiesta(): int {
        check_ajax_referer('radaraddress_nf_voci', 'nonce');
        if (!current_user_can(Radaraddress_NF_Settings::PERMESSO)) wp_send_json_error(['msg' => __('You are not allowed to change these settings.', 'radaraddress-for-ninja-forms')], 403);
        $id = isset($_POST['form_id']) ? absint(wp_unslash($_POST['form_id'])) : 0;
        if (!$id) wp_send_json_error(['msg' => __('You are not allowed to change these settings.', 'radaraddress-for-ninja-forms')], 404);
        return $id;
    }

    public static function ajax_prepara(): void {
        $form_id = self::richiesta();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- il nonce l'ha controllato richiesta()
        $chi = isset($_POST['chi']) ? sanitize_key(wp_unslash($_POST['chi'])) : 'nuove';
        $ordine = isset($_POST['ordine']) ? sanitize_key(wp_unslash($_POST['ordine'])) : 'recenti';
        $quanti = isset($_POST['quanti']) ? absint(wp_unslash($_POST['quanti'])) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $ids = self::scelte($form_id, in_array($chi, self::CHI, true) ? $chi : 'nuove', in_array($ordine, self::ORDINI, true) ? $ordine : 'recenti', $quanti);
        $email = Radaraddress_NF_Settings::acceso('radaraddress_nf_email') && Radaraddress_NF_Mappa::campi_di($form_id, ['email']);
        $indirizzi = Radaraddress_NF_Settings::acceso('radaraddress_nf_verifica_indirizzo') && Radaraddress_NF_Mappa::mappato($form_id);
        $telefoni = Radaraddress_NF_Settings::acceso('radaraddress_nf_telefono') && Radaraddress_NF_Mappa::campi_telefono($form_id);
        $copre = self::copre(self::disponibili(), (bool)$email, $indirizzi, (bool)$telefoni);
        $out = ['ids' => $ids, 'lotto' => self::LOTTO, 'copre' => $copre];
        if ($copre !== null && $copre < count($ids)) {
            $out['avviso'] = sprintf(
                /* translators: %s: number of entries */
                __('The checks available cover %s entries.', 'radaraddress-for-ninja-forms'), number_format_i18n($copre));
            if (Radaraddress_NF_API::nostro()) $out['pacchetto'] = Radaraddress_NF_API::url_pacchetto_per(count($ids) - $copre);
        }
        wp_send_json_success($out);
    }

    public static function ajax_lotto(): void {
        $form_id = self::richiesta();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- il nonce l'ha controllato richiesta()
        $fase = isset($_POST['fase']) ? sanitize_key(wp_unslash($_POST['fase'])) : '';
        $grezzi = isset($_POST['ids']) ? sanitize_text_field(wp_unslash($_POST['ids'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $ids = array_slice(array_values(array_filter(array_map('absint', explode(',', $grezzi)))), 0, self::LOTTO);
        $r = $fase === 'indirizzi' ? self::lotto_indirizzi($form_id, $ids) : ($fase === 'telefoni' ? self::lotto_telefoni($form_id, $ids) : self::lotto_email($form_id, $ids));
        $etichette = [];
        foreach (array_keys($r['conteggi']) as $stato) $etichette[$stato] = $fase === 'telefoni' ? Radaraddress_NF_Telefono::etichetta((string)$stato) : Radaraddress_NF_Invio::etichetta_stato((string)$stato);
        $r['etichette'] = $etichette;
        if ($r['errore'] !== null) {
            $r['testo'] = Radaraddress_NF_API::testo_errore((string)$r['errore']);
            if ($r['errore'] === 'payment_required' && Radaraddress_NF_API::nostro()) $r['pacchetto'] = Radaraddress_NF_API::url_pacchetto_per(count($ids));
        }
        wp_send_json_success($r);
    }

    /* ── la parte della scheda del modulo ──────────────────────────────────── */

    public static function assets(int $form_id): void {
        wp_enqueue_script('radaraddress-nf-voci', RADARADDRESS_NF_URL . 'assets/js/ra-nf-voci.js', ['jquery'], RADARADDRESS_NF_VERSION, true);
        wp_localize_script('radaraddress-nf-voci', 'radaraddressNfVoci', [
            'ajax'  => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('radaraddress_nf_voci'),
            'form'  => $form_id,
            'testi' => [
                /* translators: 1: entries verified so far, 2: entries chosen */
                'avanzamento' => __('Verified so far: %1$s of %2$s', 'radaraddress-for-ninja-forms'),
                'attesa'      => __('The service limits the pace: going on in a moment.', 'radaraddress-for-ninja-forms'),
                'nessuna'     => __('No entries to verify.', 'radaraddress-for-ninja-forms'),
                'email'       => __('emails', 'radaraddress-for-ninja-forms'),
                'indirizzi'   => __('addresses', 'radaraddress-for-ninja-forms'),
                'telefoni'    => __('phone numbers', 'radaraddress-for-ninja-forms'),
                'pacchetto'   => __('Add a pack', 'radaraddress-for-ninja-forms'),
                /* translators: %s: number of entries */
                'solo_parte'  => __('Verify these %s', 'radaraddress-for-ninja-forms'),
                'errore'      => __('RadarAddress could not be reached.', 'radaraddress-for-ninja-forms'),
            ],
        ]);
    }

    /** Quali voci, in che ordine, quante; il conteggio sopra il bottone; un clic fa quello che il bottone dice. */
    public static function pannello(int $form_id): void {
        if (Radaraddress_NF_API::token() === '') return;
        self::assets($form_id);
        $n = self::conteggi($form_id);
        echo '<div class="ra-nf-voci"><h2>' . esc_html__('Entries already received', 'radaraddress-for-ninja-forms') . '</h2>';
        echo '<p>' . esc_html__('One light check per email and per phone number, one contact check per address. The entry keeps what was written: the outcome is saved with it, listed below and added to the export.', 'radaraddress-for-ninja-forms') . '</p>';
        echo '<table class="form-table" role="presentation"><tbody>';
        echo '<tr><th scope="row"><label for="ra-voci-chi">' . esc_html__('Which entries', 'radaraddress-for-ninja-forms') . '</label></th><td><select id="ra-voci-chi">';
        /* translators: %s: number of entries */
        echo '<option value="nuove">' . esc_html(sprintf(__('Not verified yet: %s', 'radaraddress-for-ninja-forms'), number_format_i18n($n['nuove']))) . '</option>';
        /* translators: %s: number of entries */
        echo '<option value="tutte">' . esc_html(sprintf(__('All: %s', 'radaraddress-for-ninja-forms'), number_format_i18n($n['tutte']))) . '</option>';
        echo '</select></td></tr>';
        echo '<tr><th scope="row"><label for="ra-voci-ordine">' . esc_html__('In which order', 'radaraddress-for-ninja-forms') . '</label></th><td><select id="ra-voci-ordine">';
        echo '<option value="recenti">' . esc_html__('Newest first', 'radaraddress-for-ninja-forms') . '</option><option value="vecchie">' . esc_html__('Oldest first', 'radaraddress-for-ninja-forms') . '</option>';
        echo '</select></td></tr>';
        echo '<tr><th scope="row"><label for="ra-voci-quanti">' . esc_html__('How many', 'radaraddress-for-ninja-forms') . '</label></th><td><input type="number" min="1" step="1" id="ra-voci-quanti" class="small-text">';
        echo '<p class="description">' . esc_html__('Empty: all the entries chosen above.', 'radaraddress-for-ninja-forms') . '</p></td></tr>';
        echo '</tbody></table>';
        echo '<p><button type="button" id="ra-voci-avvia" class="button button-primary">' . esc_html__('Verify with RadarAddress', 'radaraddress-for-ninja-forms') . '</button></p>';
        echo '<p id="ra-voci-stato" aria-live="polite"></p><p id="ra-voci-conti"></p>';
        self::ultime($form_id);
        echo '</div>';
    }

    /** Le ultime voci con un esito: nella pagina React delle voci non c'è posto per loro. */
    private static function ultime(int $form_id): void {
        $ids = array_slice(array_keys(self::gia_verificate($form_id)), 0, 20);
        rsort($ids);
        echo '<h3>' . esc_html__('Latest verified entries', 'radaraddress-for-ninja-forms') . '</h3>';
        if (!$ids) { echo '<p>' . esc_html__('No entries with an outcome yet.', 'radaraddress-for-ninja-forms') . '</p>'; return; }
        echo '<table class="widefat striped"><thead><tr><th>#</th><th>' . esc_html__('Email', 'radaraddress-for-ninja-forms') . '</th><th>' . esc_html__('Street and house number', 'radaraddress-for-ninja-forms') . '</th><th>' . esc_html__('Phone', 'radaraddress-for-ninja-forms') . '</th></tr></thead><tbody>';
        foreach ($ids as $id) {
            $x = self::esiti($id);
            echo '<tr><td>' . esc_html((string)get_post_meta($id, '_seq_num', true)) . '</td><td>' . esc_html(($x['email_outcome'] ?? '') !== '' ? Radaraddress_NF_Email::etichetta((string)$x['email_outcome']) : '') . '</td><td>'
               . esc_html(trim((($x['outcome'] ?? '') !== '' ? Radaraddress_NF_Invio::etichetta_stato((string)$x['outcome']) : '') . ' ' . (string)($x['address'] ?? ''))) . '</td><td>'
               . esc_html(trim((($x['phone_outcome'] ?? '') !== '' ? Radaraddress_NF_Telefono::etichetta((string)$x['phone_outcome']) : '') . ' ' . (string)($x['phone_international'] ?? ''))) . '</td></tr>';
        }
        echo '</tbody></table>';
    }
}
