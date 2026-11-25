<?php
/**
 * Disinstallazione: le opzioni del plugin se ne vanno, mappe dei campi comprese. Gli esiti nelle voci
 * restano: sono dati del cliente.
 *
 * (c) 2026 RadarWave di Gianluca Sordiglioni - www.radarwave.it
 */
if (!defined('WP_UNINSTALL_PLUGIN')) exit;
foreach (['radaraddress_nf_token', 'radaraddress_nf_servizio', 'radaraddress_nf_blocco', 'radaraddress_nf_email', 'radaraddress_nf_correggi', 'radaraddress_nf_refusi',
          'radaraddress_nf_rifiuta', 'radaraddress_nf_rifiuta_generica', 'radaraddress_nf_avvisa', 'radaraddress_nf_tutte_email',
          'radaraddress_nf_msg_non_riceve', 'radaraddress_nf_msg_generica', 'radaraddress_nf_autocomplete', 'radaraddress_nf_proponi',
          'radaraddress_nf_verifica_indirizzo', 'radaraddress_nf_precisione', 'radaraddress_nf_paesi', 'radaraddress_nf_paese_default',
          'radaraddress_nf_telefono', 'radaraddress_nf_prefisso', 'radaraddress_nf_blocco_email', 'radaraddress_nf_uso', 'radaraddress_nf_mappe'] as $radaraddress_o) delete_option($radaraddress_o);
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- pulizia dei transient alla disinstallazione, una volta sola
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_radaraddress_nf_%' OR option_name LIKE '_transient_timeout_radaraddress_nf_%'");
