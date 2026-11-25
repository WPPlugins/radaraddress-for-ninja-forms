<?php
/**
 * I campi dell'indirizzo, per modulo. Ninja Forms ha un campo per ogni parte (Address, Address 2, City,
 * Zip, State, Country) e il tipo dice cos'è: finché la mappa non è salvata, i primi di ogni tipo si
 * usano da soli. La pagina del modulo (Ninja Forms → RadarAddress → il modulo) sceglie altri campi, per
 * esempio dei campi di testo, o nessun indirizzo.
 *
 * I campi si chiamano col loro id, che è la chiave con cui arrivano nei dati dell'invio. Le mappe stanno
 * in un'opzione del plugin: il builder di Ninja Forms è una pagina Backbone che riscrive i suoi dati.
 *
 * (c) 2026 RadarWave di Gianluca Sordiglioni - www.radarwave.it
 */
if (!defined('ABSPATH')) exit;

class Radaraddress_NF_Mappa {
    const OPZIONE = 'radaraddress_nf_mappe';
    const RUOLI = ['indirizzo', 'cap', 'localita', 'provincia', 'nazione_campo'];
    /** Il tipo che vale da solo per ogni ruolo. */
    const AUTOMATICI = ['indirizzo' => 'address', 'cap' => 'zip', 'localita' => 'city', 'provincia' => 'liststate', 'nazione_campo' => 'listcountry'];
    /** I tipi di campo ammessi per ruolo. */
    const TIPI = ['indirizzo' => ['address', 'textbox'], 'cap' => ['zip', 'textbox'], 'localita' => ['city', 'textbox'], 'provincia' => ['liststate', 'textbox'],
                  'nazione_campo' => ['listcountry', 'listselect', 'listradio', 'textbox', 'hidden']];

    public static function init(): void {
        add_action('admin_post_radaraddress_nf_mappa', [__CLASS__, 'salva']);
    }

    /** Tutti i campi del modulo: id => ['tipo', 'etichetta'], nell'ordine del modulo. */
    public static function campi(int $form_id): array {
        $out = [];
        if (!$form_id || !function_exists('Ninja_Forms')) return $out;
        foreach ((array)Ninja_Forms()->form($form_id)->get_fields() as $f) {
            if (!is_object($f)) continue;
            $lab = trim(wp_strip_all_tags((string)($f->get_setting('admin_label') ?: $f->get_setting('label'))));
            $id = (string)$f->get_id();
            // la maschera d'inserimento del campo («(999) 999-9999», o una sua): il numero col prefisso non la rispetterebbe
            $maschera = (string)$f->get_setting('mask');
            $out[$id] = ['tipo' => (string)$f->get_setting('type'), 'etichetta' => $lab !== '' ? $lab : $id, 'obbligatorio' => (int)$f->get_setting('required') === 1,
                         'maschera' => $maschera !== '' && ($maschera !== 'custom' || trim((string)$f->get_setting('custom_mask')) !== '')];
        }
        return $out;
    }

    /** I campi del modulo di certi tipi: id => etichetta («Etichetta (#3)»). */
    public static function campi_di(int $form_id, array $tipi): array {
        $out = [];
        foreach (self::campi($form_id) as $id => $c) {
            if (in_array($c['tipo'], $tipi, true)) $out[(string)$id] = $c['etichetta'] . ' (#' . $id . ')';
        }
        return $out;
    }

    /** Il primo campo di un tipo, '' se non c'è. */
    private static function primo(int $form_id, string $tipo): string {
        return (string)array_key_first(self::campi_di($form_id, [$tipo]));
    }

    private static function salvata(int $form_id): ?array {
        $m = get_option(self::OPZIONE, []);
        return is_array($m) && is_array($m[$form_id] ?? null) ? $m[$form_id] : null;
    }

    /** La mappa nella forma piena: i cinque ruoli (id del campo o '') e `nazione_fissa` (ISO2 o ''). Solo campi che esistono. */
    public static function di(int $form_id): array {
        $s = self::salvata($form_id);
        if ($s === null) {
            $s = [];
            foreach (self::AUTOMATICI as $r => $t) $s[$r] = self::primo($form_id, $t);
        }
        $out = [];
        foreach (self::RUOLI as $r) {
            $v = isset($s[$r]) ? (string)$s[$r] : '';
            $out[$r] = ($v !== '' && isset(self::campi_di($form_id, self::TIPI[$r])[$v])) ? $v : '';
        }
        $f = strtoupper((string)($s['nazione_fissa'] ?? ''));
        $out['nazione_fissa'] = preg_match('/^[A-Z]{2}$/', $f) && $out['nazione_campo'] === '' ? $f : '';
        // la seconda riga dell'indirizzo segue il campo Address, non si sceglie
        $out['riga2'] = (self::campi($form_id)[$out['indirizzo']]['tipo'] ?? '') === 'address' ? self::primo($form_id, 'address2') : '';
        return $out;
    }

    /** I campi Phone del modulo, da soli come quelli dell'indirizzo: id => ['etichetta', 'maschera'], nell'ordine del modulo. */
    public static function campi_telefono(int $form_id): array {
        $out = [];
        foreach (self::campi($form_id) as $id => $c) {
            if ($c['tipo'] === 'phone') $out[(string)$id] = ['etichetta' => $c['etichetta'], 'maschera' => !empty($c['maschera'])];
        }
        return $out;
    }

    /** Il modulo ha un indirizzo da verificare: almeno il campo della via. */
    public static function mappato(int $form_id): bool {
        return self::di($form_id)['indirizzo'] !== '';
    }

    /* ── le pagine: l'elenco dei moduli e la pagina di un modulo ───────────── */

    /** Il modulo chiesto dalla pagina delle impostazioni, 0 se non ce n'è uno. */
    public static function richiesto(): int {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo quale modulo mostrare, nessuna azione
        return isset($_GET['modulo']) ? absint(wp_unslash($_GET['modulo'])) : 0;
    }

    public static function url(int $form_id): string {
        return admin_url('admin.php?page=' . Radaraddress_NF_Settings::PAGINA . '&modulo=' . $form_id);
    }

    /** L'elenco dei moduli, in fondo alle impostazioni: da lì si arriva ai campi e alle voci di ognuno. */
    public static function elenco(): void {
        if (!function_exists('Ninja_Forms')) return;
        echo '<h2>' . esc_html__('Forms', 'radaraddress-for-ninja-forms') . '</h2>';
        echo '<p>' . esc_html__('Which fields hold the address, and the entries already received, form by form.', 'radaraddress-for-ninja-forms') . '</p><ul>';
        foreach ((array)Ninja_Forms()->form()->get_forms() as $f) {
            if (!is_object($f)) continue;
            echo '<li><a href="' . esc_url(self::url((int)$f->get_id())) . '">' . esc_html((string)$f->get_setting('title')) . '</a></li>';
        }
        echo '</ul>';
    }

    private static function select(string $nome, string $scelto, array $opzioni): string {
        $o = '<select name="' . esc_attr($nome) . '" id="' . esc_attr($nome) . '">';
        foreach ($opzioni as $k => $t) $o .= '<option value="' . esc_attr((string)$k) . '"' . ((string)$k === $scelto ? ' selected' : '') . '>' . esc_html($t) . '</option>';
        return $o . '</select>';
    }

    /** La pagina di un modulo: cinque menu coi campi del modulo, la nazione fissa, i campi email; poi le voci. */
    public static function pannello(int $form_id): void {
        $m = self::di($form_id);
        $titolo = (string)Ninja_Forms()->form($form_id)->get()->get_setting('title');
        $nessuno = ['' => __('— none —', 'radaraddress-for-ninja-forms')];
        $email = self::campi_di($form_id, ['email']);
        $righe = [['indirizzo', __('Street and house number', 'radaraddress-for-ninja-forms')], ['cap', __('Postcode', 'radaraddress-for-ninja-forms')], ['localita', __('City', 'radaraddress-for-ninja-forms')],
                  ['provincia', __('Province', 'radaraddress-for-ninja-forms')], ['nazione_campo', __('Country field', 'radaraddress-for-ninja-forms')]];
        echo '<div class="wrap" id="radaraddress"><h1>RadarAddress — ' . esc_html($titolo) . '</h1>';
        echo '<p><a href="' . esc_url(Radaraddress_NF_Settings::url_impostazioni()) . '">' . esc_html__('← All the settings', 'radaraddress-for-ninja-forms') . '</a></p>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo l'avviso dopo il salvataggio, nessuna azione
        if (isset($_GET['ra_salvata'])) echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Settings saved.', 'radaraddress-for-ninja-forms') . '</p></div>';
        echo '<p>' . esc_html__('Which fields of this form hold the address. With the fields mapped, the address completes while the visitor types and is verified on submission. The email fields need no mapping: every email field of every form is verified.', 'radaraddress-for-ninja-forms') . '</p>';
        echo '<p class="description">' . esc_html__('The Address, City, Zip and Country fields of the form are used on their own: choose other fields here, or «— none —» as the street to leave the addresses of this form alone.', 'radaraddress-for-ninja-forms') . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="radaraddress_nf_mappa"><input type="hidden" name="form_id" value="' . esc_attr((string)$form_id) . '">';
        wp_nonce_field('radaraddress-nf-mappa-' . $form_id);
        echo '<table class="form-table" role="presentation"><tbody>';
        foreach ($righe as [$ruolo, $etichetta]) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- select() scappa ogni valore
            echo '<tr><th scope="row"><label for="' . esc_attr($ruolo) . '">' . esc_html($etichetta) . '</label></th><td>' . self::select($ruolo, $m[$ruolo], $nessuno + self::campi_di($form_id, self::TIPI[$ruolo])) . '</td></tr>';
        }
        $paesi = ['' => __('— the default country of the settings —', 'radaraddress-for-ninja-forms')] + Radaraddress_NF_API::paesi_in_servizio();
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- select() scappa ogni valore
        echo '<tr><th scope="row"><label for="nazione_fissa">' . esc_html__('Fixed country', 'radaraddress-for-ninja-forms') . '</label></th><td>' . self::select('nazione_fissa', $m['nazione_fissa'], $paesi);
        echo '<p class="description">' . esc_html__('When the form has no country field: all the addresses of this form are in this country. The country field can hold the ISO code (IT, DE…) or the name of the country.', 'radaraddress-for-ninja-forms') . '</p></td></tr>';
        echo '</tbody></table>';
        echo '<p class="description">' . esc_html($email
            /* translators: %s: the names of the email fields */
            ? sprintf(__('Email fields verified in this form: %s', 'radaraddress-for-ninja-forms'), implode(', ', $email))
            : __('This form has no email field.', 'radaraddress-for-ninja-forms')) . '</p>';
        echo '<p><button type="submit" class="button button-primary">' . esc_html__('Save changes', 'radaraddress-for-ninja-forms') . '</button></p></form>';
        Radaraddress_NF_Voci::pannello($form_id);
        echo '</div>';
    }

    /** Il salvataggio: solo valori di campi che esistono; poi di nuovo la pagina del modulo. */
    public static function salva(): void {
        $form_id = isset($_POST['form_id']) ? absint(wp_unslash($_POST['form_id'])) : 0;
        check_admin_referer('radaraddress-nf-mappa-' . $form_id);
        if (!current_user_can(Radaraddress_NF_Settings::PERMESSO)) wp_die(esc_html__('You are not allowed to change these settings.', 'radaraddress-for-ninja-forms'));
        $v = [];
        foreach (self::RUOLI as $r) {
            $x = isset($_POST[$r]) ? sanitize_text_field(wp_unslash($_POST[$r])) : '';
            $v[$r] = isset(self::campi_di($form_id, self::TIPI[$r])[$x]) ? $x : '';
        }
        $f = isset($_POST['nazione_fissa']) ? strtoupper(sanitize_text_field(wp_unslash($_POST['nazione_fissa']))) : '';
        $v['nazione_fissa'] = preg_match('/^[A-Z]{2}$/', $f) ? $f : '';
        $m = get_option(self::OPZIONE, []);
        $m = is_array($m) ? $m : [];
        $m[$form_id] = $v;
        update_option(self::OPZIONE, $m, false);
        wp_safe_redirect(self::url($form_id) . '&ra_salvata=1');
        exit;
    }
}
