<?php
/**
 * Il modulo nel sito. Ninja Forms disegna i campi in JavaScript, dopo il caricamento della pagina: il
 * plugin accoda il widget e il suo aggancio e scrive la configurazione accanto al contenitore del
 * modulo (data-radaraddress); l'aggancio aspetta che i campi compaiano. Il record firmato della selezione
 * viaggia negli `extra` dell'invio, che Ninja Forms passa al server senza farne un campo.
 *
 * Nei moduli con un campo Phone (e il menu acceso) un menu del prefisso internazionale accanto al campo
 * (ra-nf-tel.js, che non ha bisogno del widget): il paese scelto viaggia anche lui negli `extra`
 * (radaraddress_tel) e il server lo mette davanti al numero.
 *
 * (c) 2026 RadarWave di Gianluca Sordiglioni - www.radarwave.it
 */
if (!defined('ABSPATH')) exit;

class Radaraddress_NF_Form {
    public static function init(): void {
        add_action('ninja_forms_before_container', [__CLASS__, 'contenitore'], 20);
    }

    /** Il widget si aggancia solo ai moduli con un indirizzo, con l'autocomplete acceso e il token. */
    public static function attivo(int $form_id): bool {
        return Radaraddress_NF_Mappa::mappato($form_id)
            && Radaraddress_NF_Settings::acceso('radaraddress_nf_autocomplete') && Radaraddress_NF_API::token() !== '';
    }

    /** Prima del contenitore del modulo: la configurazione, in un elemento nascosto, e il widget. */
    public static function contenitore($form_id = 0): void {
        $form_id = (int)$form_id;
        if (!$form_id) return;
        $tel = self::config_telefono($form_id);
        if ($tel) {
            Radaraddress_NF_Telefono::assets();
            echo '<div hidden data-radaraddress-nf-tel="' . esc_attr((string)$form_id) . '" data-radaraddress-tel="' . esc_attr((string)wp_json_encode($tel)) . '"></div>';
        }
        if (!self::attivo($form_id)) return;
        self::assets();
        echo '<div hidden data-radaraddress-nf="' . esc_attr((string)$form_id) . '" data-radaraddress="' . esc_attr((string)wp_json_encode(self::config($form_id))) . '"></div>';
    }

    /** Quello che il JS deve sapere: i campi (id di Ninja Forms), la nazione, il proxy, la lingua, i paesi in servizio coi nomi. */
    public static function config(int $form_id): array {
        $m = Radaraddress_NF_Mappa::di($form_id);
        return [
            'url'            => esc_url_raw(rest_url('radaraddress-nf/v1/suggest')),
            'lingua'         => Radaraddress_NF_API::lingua(),
            'correggiAlBlur' => Radaraddress_NF_Settings::acceso('radaraddress_nf_proponi'),
            'campi'          => ['indirizzo' => $m['indirizzo'], 'cap' => $m['cap'], 'localita' => $m['localita'], 'provincia' => $m['provincia'], 'nazione' => $m['nazione_campo']],
            'nazioneFissa'   => $m['nazione_fissa'],
            'paeseDefault'   => Radaraddress_NF_Settings::paese_default(),
            'paesi'          => Radaraddress_NF_Settings::paesi(),
            // ISO2 → nome nella lingua del sito: per leggere un menu dei paesi scritto coi nomi
            'nomi'           => Radaraddress_NF_API::paesi_in_servizio(),
            // quale modulo e quale campo, nel registro del servizio (X-RadarAddress-Form): come all'invio
            'modulo'         => Radaraddress_NF_Invio::modulo($form_id, (string)$m['indirizzo']),
        ];
    }

    /**
     * Quello che il JS del menu deve sapere per un modulo: i campi Phone (id; non quelli con una maschera, che il numero
     * col prefisso non rispetterebbe), il campo della nazione (o la nazione fissa) da cui preselezionare il paese, il
     * paese di partenza. Vuoto se il menu è spento, senza token, o se il modulo non ha un campo Phone.
     */
    public static function config_telefono(int $form_id): array {
        if (!Radaraddress_NF_Settings::acceso('radaraddress_nf_prefisso') || Radaraddress_NF_API::token() === '') return [];
        $campi = [];
        foreach (Radaraddress_NF_Mappa::campi_telefono($form_id) as $id => $c) if (empty($c['maschera'])) $campi[] = (string)$id;
        if (!$campi) return [];
        $m = Radaraddress_NF_Mappa::di($form_id);
        return [
            'campi'        => $campi,
            'nazione'      => $m['nazione_campo'],
            'nazioneFissa' => $m['nazione_fissa'],
            'paese'        => Radaraddress_NF_Telefono::paese_predefinito(),
            // ISO2 → nome nella lingua del sito: per leggere un menu dei paesi scritto coi nomi
            'nomi'         => Radaraddress_NF_API::paesi_in_servizio(),
        ];
    }

    /** Il widget (la copia del master) e l'aggancio, una volta per pagina; stampati in fondo alla pagina. */
    private static function assets(): void {
        static $fatto = false;
        if ($fatto) return;
        $fatto = true;
        wp_enqueue_style('radaraddress-nf-front', RADARADDRESS_NF_URL . 'assets/css/ra-nf-front.css', [], RADARADDRESS_NF_VERSION);
        wp_enqueue_script('radaraddress-nf-widget', RADARADDRESS_NF_URL . 'assets/js/ra-suggerisci.js', [], RADARADDRESS_NF_VERSION, true);
        wp_enqueue_script('radaraddress-nf-front', RADARADDRESS_NF_URL . 'assets/js/ra-nf-front.js', ['radaraddress-nf-widget'], RADARADDRESS_NF_VERSION, true);
    }
}
