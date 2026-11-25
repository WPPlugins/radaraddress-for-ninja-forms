<?php
/**
 * Le impostazioni: una pagina «RadarAddress» nel menu di Ninja Forms (Ninja Forms → RadarAddress), col
 * contenuto nell'ordine di tutti i plugin RadarAddress: il blocco dell'account (Servizio, token
 * mascherato con «Verifica e salva», la riga di stato, la nota con «Ottieni un token gratuito»,
 * «Aggiungi un pacchetto», la versione), poi gli interruttori dell'email, dell'indirizzo e
 * dell'email di notifica, i paesi, l'uso del mese.
 *
 * Il contratto con le classi copiate dal plugin WooCommerce (proxy e API): acceso(), paesi(),
 * precisione(), con le opzioni radaraddress_nf_*.
 *
 * (c) 2026 RadarWave di Gianluca Sordiglioni - www.radarwave.it
 */
if (!defined('ABSPATH')) exit;

class Radaraddress_NF_Settings {
    /** La pagina delle impostazioni (admin.php?page=…) e il permesso per vederla. */
    const PAGINA = 'radaraddress-ninja-forms';
    const PERMESSO = 'manage_options';
    private static string $gancio = '';
    const OPZ = [
        // email: valgono per tutti i moduli
        'radaraddress_nf_email'            => 'yes',   // verifica l'email di ogni invio
        'radaraddress_nf_correggi'         => 'yes',   // il refuso certo corretto d'ufficio
        'radaraddress_nf_refusi'           => '3',     // fin dove correggere il dominio sbagliato: 1-3 (precision di /email)
        'radaraddress_nf_rifiuta'          => 'no',    // rifiuta chi non riceve (dominio morto, usa-e-getta)
        'radaraddress_nf_rifiuta_generica' => 'no',    // rifiuta le caselle generiche (info@, ufficio@…)
        'radaraddress_nf_avvisa'           => 'yes',   // dillo a chi compila quando l'email è stata corretta
        'radaraddress_nf_tutte_email'      => 'no',    // tutti i campi email del modulo, non solo il primo
        'radaraddress_nf_msg_non_riceve'   => '',      // i due messaggi al visitatore ('' = il testo tradotto)
        'radaraddress_nf_msg_generica'     => '',
        // indirizzo: valgono per i moduli con la mappa dei campi
        'radaraddress_nf_autocomplete'       => 'yes',
        'radaraddress_nf_proponi'            => 'yes',
        'radaraddress_nf_verifica_indirizzo' => 'yes',
        'radaraddress_nf_precisione'         => '3',    // 1 rigida … 5 massima; 3 è quello che l'API fa senza precisione
        'radaraddress_nf_paesi'              => [],     // vuoto = tutti quelli in servizio
        'radaraddress_nf_paese_default'      => '',     // vuoto = dalla lingua del sito
        // telefono: i campi Phone dei moduli
        'radaraddress_nf_telefono'           => 'yes',  // verifica il telefono di ogni invio
        'radaraddress_nf_prefisso'           => 'yes',  // il menu del prefisso internazionale accanto al campo
        // l'email di notifica
        'radaraddress_nf_blocco_email'       => 'yes',  // il blocco RadarAddress in fondo all'email 1
    ];
    const INTERRUTTORI = ['radaraddress_nf_email', 'radaraddress_nf_correggi', 'radaraddress_nf_rifiuta', 'radaraddress_nf_rifiuta_generica',
                          'radaraddress_nf_avvisa', 'radaraddress_nf_tutte_email', 'radaraddress_nf_autocomplete', 'radaraddress_nf_proponi',
                          'radaraddress_nf_verifica_indirizzo', 'radaraddress_nf_telefono', 'radaraddress_nf_prefisso', 'radaraddress_nf_blocco_email'];
    const PRECISIONE_DEFAULT = 3;
    const REFUSI_DEFAULT = 3;

    public static function init(): void {
        // la pagina nel menu di Ninja Forms (priorità 20: dopo che Ninja Forms ha creato il suo menu)
        add_action('admin_menu', function () {
            self::$gancio = (string)add_submenu_page('ninja-forms', 'RadarAddress', 'RadarAddress', self::PERMESSO, self::PAGINA, [__CLASS__, 'pagina']);
            if (self::$gancio !== '') add_action('load-' . self::$gancio, [__CLASS__, 'load']);
        }, 20);
        add_action('wp_ajax_radaraddress_nf_verifica_token', [__CLASS__, 'ajax_verifica_token']);
        add_action('admin_notices', [__CLASS__, 'avvisi']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'assets']);
        add_filter('plugin_action_links_' . plugin_basename(RADARADDRESS_NF_FILE), function ($links) {
            array_unshift($links, '<a href="' . esc_url(self::url_impostazioni()) . '">' . esc_html__('Settings', 'radaraddress-for-ninja-forms') . '</a>');
            return $links;
        });
    }

    /* ── le opzioni (il contratto con le classi copiate: acceso, paesi, precisione) ── */

    public static function opzione(string $k) {
        return get_option($k, self::OPZ[$k] ?? null);
    }
    public static function acceso(string $k): bool { return self::opzione($k) === 'yes'; }

    /** La precisione della verifica (1-5): un valore fuori scala torna al predefinito. */
    public static function precisione(): int {
        $n = (int)self::opzione('radaraddress_nf_precisione');
        return $n >= 1 && $n <= 5 ? $n : self::PRECISIONE_DEFAULT;
    }

    /** La correzione dei refusi dell'email (1-3), passata come `precision` alle sole chiamate a /email. */
    public static function refusi(): int {
        $n = (int)self::opzione('radaraddress_nf_refusi');
        return $n >= 1 && $n <= 3 ? $n : self::REFUSI_DEFAULT;
    }

    /** I tre livelli della correzione dei refusi [n => etichetta]; ognuno fa anche quello dei precedenti. */
    public static function livelli_refusi(): array {
        return [
            1 => __('Only domains that do not exist (gmail.cob)', 'radaraddress-for-ninja-forms'),
            2 => __('Also domains with no mail server (libreo.it)', 'radaraddress-for-ninja-forms'),
            3 => __('Also domains that receive mail and misspellings by ear (gemail.com)', 'radaraddress-for-ninja-forms'),
        ];
    }

    /**
     * I cinque livelli [n => [nome, descrizione]]: gli stessi del sito (frontend/includes/precisione.inc.php),
     * ognuno fa anche quello dei precedenti.
     */
    public static function livelli_precisione(): array {
        return [
            1 => [__('Strict', 'radaraddress-for-ninja-forms'), __('The town as written; in the street only the corrections the data confirm beyond doubt.', 'radaraddress-for-ninja-forms')],
            2 => [__('Narrow', 'radaraddress-for-ninja-forms'), __('Also corrects wrong postcodes and provinces and recognises abbreviated town names.', 'radaraddress-for-ninja-forms')],
            3 => [__('Normal', 'radaraddress-for-ninja-forms'), __('Also finds names written in part and moves the address to the municipality where the street actually is.', 'radaraddress-for-ninja-forms')],
            4 => [__('Broad', 'radaraddress-for-ninja-forms'), __('Also accepts names that sound the same and, among streets with the same name, picks the best known. Confidence is never high.', 'radaraddress-for-ninja-forms')],
            5 => [__('Maximum', 'radaraddress-for-ninja-forms'), __('Everything that can be found. Confidence is never high.', 'radaraddress-for-ninja-forms')],
        ];
    }

    /** I paesi in cui il plugin lavora: quelli scelti, altrimenti tutti quelli in servizio. */
    public static function paesi(): array {
        $scelti = (array)self::opzione('radaraddress_nf_paesi');
        $in_servizio = Radaraddress_NF_API::paesi_in_servizio();
        if (!$scelti) return array_keys($in_servizio);
        return array_values(array_intersect($scelti, array_keys($in_servizio) ?: $scelti));
    }

    /** Il paese dalla lingua del sito (la mappa ra_lingua_paese del sito, ricopiata): '' se la lingua non ne ha uno. */
    public static function paese_della_lingua(): string {
        return ['it' => 'IT', 'de' => 'DE', 'fr' => 'FR', 'es' => 'ES', 'nl' => 'NL', 'pt' => 'PT', 'sv' => 'SE',
                'no' => 'NO', 'fi' => 'FI', 'da' => 'DK', 'is' => 'IS', 'el' => 'GR'][Radaraddress_NF_API::lingua()] ?? '';
    }

    /** Il paese predefinito dei moduli senza il campo nazione: scelto, altrimenti dalla lingua del sito (se in servizio). */
    public static function paese_default(): string {
        $p = strtoupper((string)self::opzione('radaraddress_nf_paese_default'));
        if ($p === '') $p = self::paese_della_lingua();
        return in_array($p, self::paesi(), true) ? $p : '';
    }

    /** I due messaggi al visitatore: il testo delle impostazioni, o quello tradotto. */
    public static function messaggio(string $quale): string {
        $k = $quale === 'generica' ? 'radaraddress_nf_msg_generica' : 'radaraddress_nf_msg_non_riceve';
        $t = trim((string)self::opzione($k));
        if ($t !== '') return $t;
        return $quale === 'generica'
            ? __('Please use a personal email address, not a role address (info@, office@…).', 'radaraddress-for-ninja-forms')
            : __('This email address cannot receive mail: please check it.', 'radaraddress-for-ninja-forms');
    }

    /** Il nome con la versione installata: in fondo al blocco dell'account, come negli altri plugin. */
    public static function nome_versione(): string {
        return 'RadarAddress for Ninja Forms ' . RADARADDRESS_NF_VERSION;
    }

    /**
     * La pagina che spiega come si comincia (account gratuito, conferma, token): il passo che sta
     * prima di tutto. `utm_source` dice da quale plugin si arriva, così si misura chi scarica e
     * poi si registra davvero.
     */
    public static function url_inizia(): string {
        return RADARADDRESS_SITE_URL . '/' . Radaraddress_NF_API::lingua() . '/inizia.php?utm_source=plugin-ninjaforms';
    }

    public static function url_impostazioni(): string {
        return admin_url('admin.php?page=' . self::PAGINA);
    }

    /* ── la pagina ─────────────────────────────────────────────────────────── */

    /** Il salvataggio del form (POST sulla pagina stessa, prima che la pagina si disegni). */
    public static function load(): void {
        if (strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? ''))) !== 'POST') return;
        check_admin_referer('radaraddress-nf-setup');
        if (!current_user_can(self::PERMESSO)) wp_die(esc_html__('You are not allowed to change these settings.', 'radaraddress-for-ninja-forms'));
        self::salva_dal_post();
        wp_safe_redirect(self::url_impostazioni() . '&message=success');
        exit;
    }

    /** La pagina: il titolo, cosa fa, lo stato, il form. */
    public static function pagina(): void {
        if (!current_user_can(self::PERMESSO)) return;
        if (Radaraddress_NF_Mappa::richiesto()) { Radaraddress_NF_Mappa::pannello(Radaraddress_NF_Mappa::richiesto()); return; }
        echo '<div class="wrap" id="radaraddress"><h1>RadarAddress</h1>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo la parola «success» del redirect dopo il salvataggio
        if (isset($_GET['message']) && sanitize_key(wp_unslash($_GET['message'])) === 'success') {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Settings saved.', 'radaraddress-for-ninja-forms') . '</p></div>';
        }
        echo '<p>' . esc_html__('Email addresses verified on every submission, with unmistakable typos corrected and mailboxes that cannot receive mail flagged; address autocomplete and verification in the Address field (or in the fields you map in the form settings). Nothing blocks a submission unless you choose to refuse an email.', 'radaraddress-for-ninja-forms') . '</p>';
        if (Radaraddress_NF_API::token() !== '') {
            echo '<p class="dashicons-before dashicons-yes">' . esc_html__('RadarAddress is connected on this site.', 'radaraddress-for-ninja-forms') . '</p>';
        }
        self::form();
        echo '</div>';
    }

    /* ── il form delle impostazioni ────────────────────────────────────────── */

    private static function form(): void {
        $token = Radaraddress_NF_API::token();
        $paesi_servizio = Radaraddress_NF_API::paesi_in_servizio();
        $scelti = (array)self::opzione('radaraddress_nf_paesi');
        $prec = self::precisione(); $livelli = self::livelli_precisione();
        $refusi = self::refusi();
        $interruttore = function (string $k, string $etichetta, string $nota = '') {
            echo '<label><input type="checkbox" name="' . esc_attr($k) . '" value="yes" ' . checked(self::acceso($k), true, false) . '> ' . esc_html($etichetta) . '</label>';
            if ($nota !== '') echo '<p class="description">' . esc_html($nota) . '</p>';
            echo '<br>';
        };
        ?>
        <form method="post" action="<?php echo esc_url(self::url_impostazioni()); ?>">
        <?php wp_nonce_field('radaraddress-nf-setup'); ?>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><label for="radaraddress_nf_servizio"><?php esc_html_e('Service', 'radaraddress-for-ninja-forms'); ?></label></th>
                <td>
                    <select id="radaraddress_nf_servizio" name="radaraddress_nf_servizio">
                    <?php foreach (Radaraddress_NF_API::SERVIZI as $k => [$nome]): ?>
                        <option value="<?php echo esc_attr($k); ?>" <?php selected(Radaraddress_NF_API::servizio(), $k); ?>><?php echo esc_html($nome); ?></option>
                    <?php endforeach; ?>
                    </select>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="radaraddress_nf_token_input"><?php esc_html_e('API token', 'radaraddress-for-ninja-forms'); ?></label></th>
                <td>
                    <?php /* come negli altri plugin: il token salvato non torna mai nella pagina (si vedono le ultime
                       quattro cifre); un campo di testo mascherato dal CSS, non type=password: il browser
                       tratterebbe la pagina come un login e proporrebbe le credenziali salvate */ ?>
                    <input type="text" id="radaraddress_nf_token_input" name="radaraddress_nf_token_input" class="regular-text ra-mascherato" autocomplete="off" spellcheck="false" data-lpignore="true" data-1p-ignore
                        placeholder="<?php /* translators: %s: last four characters of the saved token */ echo esc_attr($token !== '' ? sprintf(__('Token saved (%s): paste a new one to replace it', 'radaraddress-for-ninja-forms'), '••••' . substr($token, -4)) : 'ra_…'); ?>">
                    <button type="button" class="button" id="ra-verifica-token"><?php esc_html_e('Verify and save', 'radaraddress-for-ninja-forms'); ?></button>
                    <p class="description" id="ra-verifica-esito"><?php
                        echo $token === '' ? esc_html__('No token yet: paste the API token of your RadarAddress account and press «Verify and save».', 'radaraddress-for-ninja-forms')
                                           : esc_html__('Press «Verify and save» to see the account and the checks available this month.', 'radaraddress-for-ninja-forms');
                        if ($token !== '' && !Radaraddress_NF_API::token_cifrato()) { echo ' ' . esc_html__('(Stored in clear: AUTH_KEY and SECURE_AUTH_KEY are missing in wp-config.php.)', 'radaraddress-for-ninja-forms'); }
                    ?></p>
                    <?php if (Radaraddress_NF_API::nostro()): /* col servizio di un partner nessun link al nostro sito */ ?>
                    <p class="description"><?php esc_html_e('Create a free account on radaraddress.com, create an API token in your personal area and paste it here. Have a prepaid code? Redeem it in your account under Enter a code.', 'radaraddress-for-ninja-forms'); ?>
                        <a href="<?php echo esc_url(self::url_inizia()); ?>" target="_blank" rel="noopener"><?php esc_html_e('Get a free token', 'radaraddress-for-ninja-forms'); ?></a></p>
                    <p><a class="button" href="<?php echo esc_url(Radaraddress_NF_API::url_pacchetto('leggere')); ?>" target="_blank" rel="noopener"><?php esc_html_e('Add a pack', 'radaraddress-for-ninja-forms'); ?></a></p>
                    <?php endif; ?>
                    <p class="description ra-versione"><?php echo esc_html(self::nome_versione()); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Email', 'radaraddress-for-ninja-forms'); ?></th>
                <td>
                    <p class="description"><?php esc_html_e('Every form, every email field: nothing to configure. One light check per email.', 'radaraddress-for-ninja-forms'); ?></p>
                    <?php
                    $interruttore('radaraddress_nf_email', __('Verify the email address of every submission.', 'radaraddress-for-ninja-forms'));
                    $interruttore('radaraddress_nf_correggi', __('Correct unmistakable typos (gmial.com → gmail.com): the original address is kept in the entry and in the notification email.', 'radaraddress-for-ninja-forms'));
                    $interruttore('radaraddress_nf_rifiuta', __('Refuse email addresses that cannot receive mail (dead domain, disposable mailbox), with a message under the field.', 'radaraddress-for-ninja-forms'));
                    $interruttore('radaraddress_nf_rifiuta_generica', __('Refuse role addresses (info@, office@…), with a message under the field.', 'radaraddress-for-ninja-forms'));
                    ?>
                    <p><label for="radaraddress_nf_refusi"><?php esc_html_e('Typo correction', 'radaraddress-for-ninja-forms'); ?></label><br>
                    <select name="radaraddress_nf_refusi" id="radaraddress_nf_refusi">
                    <?php foreach (self::livelli_refusi() as $n => $nome): ?>
                        <option value="<?php echo (int)$n; ?>" <?php selected($refusi, $n); ?>><?php
                            echo esc_html($n . ' · ' . $nome . ($n === self::REFUSI_DEFAULT ? ' (' . __('default', 'radaraddress-for-ninja-forms') . ')' : '')); ?></option>
                    <?php endforeach; ?>
                    </select></p>
                    <p class="description"><?php esc_html_e('How far RadarAddress goes in correcting a mistyped email domain. Beyond the chosen level the address is never changed: the visitor is asked «Did you mean …?». If the visitor sends the same address again, it is kept as written.', 'radaraddress-for-ninja-forms'); ?></p>
                    <?php
                    $interruttore('radaraddress_nf_avvisa', __('Tell the visitor when the email was corrected («We will reply to …» in the confirmation message).', 'radaraddress-for-ninja-forms'));
                    $interruttore('radaraddress_nf_tutte_email', __('Verify every email field of the form, not only the first one.', 'radaraddress-for-ninja-forms'));
                    ?>
                    <p><label for="radaraddress_nf_msg_non_riceve"><?php esc_html_e('Message when the email address cannot receive mail', 'radaraddress-for-ninja-forms'); ?></label><br>
                       <input type="text" id="radaraddress_nf_msg_non_riceve" name="radaraddress_nf_msg_non_riceve" class="large-text" value="<?php echo esc_attr((string)self::opzione('radaraddress_nf_msg_non_riceve')); ?>" placeholder="<?php echo esc_attr(self::messaggio('non_riceve')); ?>"></p>
                    <p><label for="radaraddress_nf_msg_generica"><?php esc_html_e('Message for a role address', 'radaraddress-for-ninja-forms'); ?></label><br>
                       <input type="text" id="radaraddress_nf_msg_generica" name="radaraddress_nf_msg_generica" class="large-text" value="<?php echo esc_attr((string)self::opzione('radaraddress_nf_msg_generica')); ?>" placeholder="<?php echo esc_attr(self::messaggio('generica')); ?>"></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Address', 'radaraddress-for-ninja-forms'); ?></th>
                <td>
                    <p class="description"><?php esc_html_e('In the forms with an Address field and in those where you have mapped the fields (see Forms, at the bottom of this page). One contact check per submission.', 'radaraddress-for-ninja-forms'); ?></p>
                    <?php
                    $interruttore('radaraddress_nf_autocomplete', __('Address autocomplete while the visitor types.', 'radaraddress-for-ninja-forms'));
                    $interruttore('radaraddress_nf_proponi', __('Correct on the field an address typed by hand (postcode, city, street) when the visitor leaves the field; it can always be changed back.', 'radaraddress-for-ninja-forms'));
                    $interruttore('radaraddress_nf_verifica_indirizzo', __('Verify the address of every submission: outcome and verified form in the entry and in the notification email. The fields are never rewritten and nothing ever blocks the submission.', 'radaraddress-for-ninja-forms'));
                    ?>
                    <p><label for="radaraddress_nf_precisione"><?php esc_html_e('Verification precision', 'radaraddress-for-ninja-forms'); ?></label><br>
                    <select name="radaraddress_nf_precisione" id="radaraddress_nf_precisione">
                    <?php foreach ($livelli as $n => [$nome, $desc]): ?>
                        <option value="<?php echo (int)$n; ?>" data-desc="<?php echo esc_attr($desc); ?>" <?php selected($prec, $n); ?>><?php
                            echo esc_html($n . ' · ' . $nome . ($n === self::PRECISIONE_DEFAULT ? ' (' . __('default', 'radaraddress-for-ninja-forms') . ')' : '')); ?></option>
                    <?php endforeach; ?>
                    </select></p>
                    <p class="description" id="radaraddress_nf_precisione_desc"><?php echo esc_html($livelli[$prec][1]); ?></p>
                    <p class="description"><?php esc_html_e('How far RadarAddress goes to find an address written badly; each level also does what the previous ones do. The suggestions while typing come from the register and do not depend on the precision.', 'radaraddress-for-ninja-forms'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Phone', 'radaraddress-for-ninja-forms'); ?></th>
                <td>
                    <p class="description"><?php esc_html_e('The Phone fields of every form: nothing to configure. One light check per phone number.', 'radaraddress-for-ninja-forms'); ?></p>
                    <?php
                    $interruttore('radaraddress_nf_telefono', __('Verify the phone number of every submission: valid, to check or invalid, and the number in international form in the entry and in the notification email. The number is never rewritten and nothing ever blocks the submission.', 'radaraddress-for-ninja-forms'));
                    $interruttore('radaraddress_nf_prefisso', __('Phone prefix menu next to the phone field, set to the country of the address (or the default country): the form receives the number with the prefix in front.', 'radaraddress-for-ninja-forms'));
                    ?>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Countries', 'radaraddress-for-ninja-forms'); ?></th>
                <td>
                    <?php if (!$paesi_servizio): ?>
                        <p class="description"><?php esc_html_e('The list of countries in service is read from RadarAddress once the token is verified.', 'radaraddress-for-ninja-forms'); ?></p>
                    <?php else: ?>
                    <div class="ra-paesi">
                    <?php foreach ($paesi_servizio as $iso => $nome): ?>
                        <label><input type="checkbox" name="radaraddress_nf_paesi[]" value="<?php echo esc_attr($iso); ?>" <?php checked(!$scelti || in_array($iso, $scelti, true)); ?>> <?php echo esc_html($nome); ?> <span class="ra-iso"><?php echo esc_html($iso); ?></span></label>
                    <?php endforeach; ?>
                    </div>
                    <p class="description"><?php esc_html_e('Where the national address register is in service: autocomplete and house-number verification. Untick a country to leave it out; in any other country the address is put in the postal form only.', 'radaraddress-for-ninja-forms'); ?></p>
                    <p><label for="radaraddress_nf_paese_default"><?php esc_html_e('Default country', 'radaraddress-for-ninja-forms'); ?></label><br>
                    <select name="radaraddress_nf_paese_default" id="radaraddress_nf_paese_default">
                        <option value=""><?php esc_html_e('Based on the site language', 'radaraddress-for-ninja-forms'); ?></option>
                        <?php foreach ($paesi_servizio as $iso => $nome): ?>
                        <option value="<?php echo esc_attr($iso); ?>" <?php selected((string)self::opzione('radaraddress_nf_paese_default'), $iso); ?>><?php echo esc_html($nome); ?></option>
                        <?php endforeach; ?>
                    </select></p>
                    <p class="description"><?php esc_html_e('For the forms whose map has no country field and no fixed country.', 'radaraddress-for-ninja-forms'); ?></p>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Notification email', 'radaraddress-for-ninja-forms'); ?></th>
                <td>
                    <?php $interruttore('radaraddress_nf_blocco_email', __('Add a RadarAddress block at the end of the notification emails (not the ones sent to the visitor): email outcome, address outcome and verified form.', 'radaraddress-for-ninja-forms')); ?>
                    <p class="description"><?php
                        /* translators: %s: the list of merge tags */
                        echo esc_html(sprintf(__('To put the outcomes where you want them, use these merge tags in the notification message: %s', 'radaraddress-for-ninja-forms'), implode(' ', array_map(fn($t) => '{radaraddress:' . substr($t, strlen('radaraddress_')) . '}', Radaraddress_NF_Invio::SEGNAPOSTO)))); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Usage', 'radaraddress-for-ninja-forms'); ?></th>
                <td><?php self::riquadro_uso(); ?></td>
            </tr>
        </table>
        <p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e('Save changes', 'radaraddress-for-ninja-forms'); ?></button></p>
        </form>
        <?php
        Radaraddress_NF_Mappa::elenco();
    }

    /** Le verifiche del mese per esito, dall'opzione dell'uso (mai dati personali). */
    private static function riquadro_uso(): void {
        $uso = Radaraddress_NF_Invio::uso_del_mese();
        if (!$uso['email'] && !$uso['indirizzo'] && !$uso['telefono']) { echo '<p class="description">' . esc_html__('No submission verified this month yet.', 'radaraddress-for-ninja-forms') . '</p>'; return; }
        foreach (['email' => __('Emails', 'radaraddress-for-ninja-forms'), 'indirizzo' => __('Addresses', 'radaraddress-for-ninja-forms'), 'telefono' => __('Phone numbers', 'radaraddress-for-ninja-forms')] as $k => $titolo) {
            if (!$uso[$k]) continue;
            $parti = [];
            foreach ($uso[$k] as $stato => $n) $parti[] = ($k === 'telefono' ? Radaraddress_NF_Telefono::etichetta($stato) : Radaraddress_NF_Invio::etichetta_stato($stato)) . ': ' . number_format_i18n((int)$n);
            echo '<p><strong>' . esc_html($titolo) . '</strong> — ' . esc_html(implode(' · ', $parti)) . '</p>';
        }
    }

    /* ── salvataggio ───────────────────────────────────────────────────────── */

    /** Dal POST del form (nonce e permesso già controllati in load()). */
    public static function salva_dal_post(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- il nonce radaraddress-nf-setup è verificato da load() prima di chiamare qui
        if (isset($_POST['radaraddress_nf_servizio'])) self::salva_servizio(sanitize_key(wp_unslash($_POST['radaraddress_nf_servizio'])));
        if (isset($_POST['radaraddress_nf_token_input'])) {
            $t = sanitize_text_field(wp_unslash($_POST['radaraddress_nf_token_input']));
            // vuoto = lascia quello salvato (il campo non lo mostra mai)
            if ($t !== '' && $t !== Radaraddress_NF_API::token()) Radaraddress_NF_API::salva_token($t);
        }
        foreach (self::INTERRUTTORI as $k) update_option($k, isset($_POST[$k]) ? 'yes' : 'no');
        foreach (['radaraddress_nf_msg_non_riceve', 'radaraddress_nf_msg_generica'] as $k) {
            update_option($k, isset($_POST[$k]) ? mb_substr(sanitize_text_field(wp_unslash($_POST[$k])), 0, 200) : '');
        }
        if (isset($_POST['radaraddress_nf_refusi'])) {
            $p = absint(wp_unslash($_POST['radaraddress_nf_refusi']));
            update_option('radaraddress_nf_refusi', (string)($p >= 1 && $p <= 3 ? $p : self::REFUSI_DEFAULT));
        }
        if (isset($_POST['radaraddress_nf_precisione'])) {
            $p = absint(wp_unslash($_POST['radaraddress_nf_precisione']));
            update_option('radaraddress_nf_precisione', (string)($p >= 1 && $p <= 5 ? $p : self::PRECISIONE_DEFAULT));
        }
        $tutti = array_keys(Radaraddress_NF_API::paesi_in_servizio());
        if ($tutti) {
            $paesi = array_values(array_filter(array_map(fn($p) => strtoupper(sanitize_key((string)$p)), array_map('sanitize_text_field', (array)wp_unslash($_POST['radaraddress_nf_paesi'] ?? [])))));
            // tutti spuntati = «tutti quelli in servizio», anche quelli che arriveranno
            update_option('radaraddress_nf_paesi', !array_diff($tutti, $paesi) ? [] : $paesi);
            $pd = strtoupper(sanitize_key(wp_unslash($_POST['radaraddress_nf_paese_default'] ?? '')));
            update_option('radaraddress_nf_paese_default', in_array($pd, $tutti, true) ? $pd : '');
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }

    /** Il servizio scelto (solo quelli dell'elenco); cambiandolo si rileggono credito e paesi dal nuovo servizio. */
    private static function salva_servizio(string $k): void {
        if (!isset(Radaraddress_NF_API::SERVIZI[$k]) || $k === Radaraddress_NF_API::servizio()) return;
        update_option(Radaraddress_NF_API::OPZIONE_SERVIZIO, $k, false);
        delete_transient('radaraddress_nf_paesi_' . Radaraddress_NF_API::lingua());
    }

    /** «Verifica e salva»: salva servizio e token, /credit → account e disponibili; rinfresca anche i paesi. */
    public static function ajax_verifica_token(): void {
        check_ajax_referer('radaraddress_nf_admin', 'nonce');
        if (!current_user_can(self::PERMESSO)) wp_send_json_error(['msg' => 'forbidden'], 403);
        if (isset($_POST['servizio'])) self::salva_servizio(sanitize_key(wp_unslash($_POST['servizio'])));
        $t = sanitize_text_field(wp_unslash($_POST['token'] ?? ''));
        if ($t !== '' && $t !== Radaraddress_NF_API::token()) Radaraddress_NF_API::salva_token($t);
        $r = Radaraddress_NF_API::credit();
        if (!$r['ok']) wp_send_json_error(['msg' => Radaraddress_NF_API::testo_errore((string)$r['errore'])]);
        $j = $r['json'];
        $contatto = $j['counters']['contact'] ?? [];
        $leggere  = $j['counters']['light'] ?? [];
        if (get_option('radaraddress_nf_blocco', '') !== '') update_option('radaraddress_nf_blocco', '', false);
        $paesi = Radaraddress_NF_API::paesi_in_servizio(true);
        $acc = (string)($j['account']['email'] ?? '');
        wp_send_json_success([
            /* translators: %1$s: account email, %2$s: number of contact checks, %3$s: number of light checks */
            'msg' => sprintf(__('Connected: %1$s — available this month: %2$s contact checks, %3$s light checks.', 'radaraddress-for-ninja-forms'),
                             $acc !== '' ? $acc : __('account', 'radaraddress-for-ninja-forms'),
                             number_format_i18n((int)($contatto['available'] ?? 0)), number_format_i18n((int)($leggere['available'] ?? 0))),
            'paesi' => count($paesi),
        ]);
    }

    /* ── gli asset dell'amministrazione e gli avvisi ───────────────────────── */

    public static function assets(string $hook): void {
        // la pagina delle impostazioni (il gancio che add_submenu_page ha dato)
        if (self::$gancio === '' || $hook !== self::$gancio) return;
        wp_enqueue_style('radaraddress-nf-admin', RADARADDRESS_NF_URL . 'assets/css/ra-nf-admin.css', [], RADARADDRESS_NF_VERSION);
        wp_enqueue_script('radaraddress-nf-admin', RADARADDRESS_NF_URL . 'assets/js/ra-nf-admin.js', ['jquery'], RADARADDRESS_NF_VERSION, true);
        wp_localize_script('radaraddress-nf-admin', 'radaraddressNfAdmin', [
            'ajax'  => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('radaraddress_nf_admin'),
            'testi' => [
                'verifico' => __('Checking…', 'radaraddress-for-ninja-forms'),
                'errore'   => __('RadarAddress could not be reached.', 'radaraddress-for-ninja-forms'),
            ],
        ]);
    }

    /** In cima alle pagine di Ninja Forms: token mancante, token non valido, verifiche esaurite. */
    public static function avvisi(): void {
        if (!current_user_can(self::PERMESSO)) return;
        $scr = get_current_screen();
        if (!$scr || strpos((string)$scr->id, 'ninja') === false) return;   // il builder è a tutto schermo
        $url = self::url_impostazioni();
        if (Radaraddress_NF_API::token() === '') {
            /* translators: %s: link to the settings page */
            echo '<div class="notice notice-info is-dismissible"><p>' . wp_kses(sprintf(__('RadarAddress is installed but not connected yet: <a href="%s">paste your API token</a>.', 'radaraddress-for-ninja-forms'), esc_url($url)), ['a' => ['href' => []]]) . '</p></div>';
            return;
        }
        $blocco = get_option('radaraddress_nf_blocco', '');
        if ($blocco === 'payment_required' && !Radaraddress_NF_API::nostro()) {
            echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html('RadarAddress: ' . Radaraddress_NF_API::testo_errore('payment_required')) . '</p></div>';
        } elseif ($blocco === 'payment_required') {
            /* translators: %s: link to the pricing page */
            echo '<div class="notice notice-warning is-dismissible"><p>' . wp_kses(sprintf(__('RadarAddress: no verifications left this month. <a href="%s" target="_blank" rel="noopener">Add a pack</a>; until then the submissions go through without verification.', 'radaraddress-for-ninja-forms'), esc_url(Radaraddress_NF_API::url_pacchetto('leggere'))), ['a' => ['href' => [], 'target' => [], 'rel' => []]]) . '</p></div>';
        } elseif ($blocco === 'unauthorized') {
            /* translators: %s: link to the settings page */
            echo '<div class="notice notice-error is-dismissible"><p>' . wp_kses(sprintf(__('RadarAddress: the API token is not valid. <a href="%s">Check it in the settings</a>.', 'radaraddress-for-ninja-forms'), esc_url($url)), ['a' => ['href' => []]]) . '</p></div>';
        }
    }
}
