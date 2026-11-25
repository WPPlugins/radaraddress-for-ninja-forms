<?php
/* (c) 2026 RadarWave di Gianluca Sordiglioni - www.radarwave.it */
/** Il plugin: accende le parti. Le classi sono statiche e senza stato: niente da istanziare davvero. */
if (!defined('ABSPATH')) exit;

class Radaraddress_NF_Plugin {
    private static ?Radaraddress_NF_Plugin $io = null;
    public static function instance(): Radaraddress_NF_Plugin {
        if (self::$io === null) self::$io = new self();
        return self::$io;
    }
    private function __construct() {
        // le traduzioni le carica WordPress da translate.wordpress.org (richiesta della revisione di wordpress.org)
        Radaraddress_NF_Settings::init();
        Radaraddress_NF_Proxy::init();
        Radaraddress_NF_Mappa::init();
        Radaraddress_NF_Form::init();
        Radaraddress_NF_Invio::init();
        Radaraddress_NF_Voci::init();
        // Ninja Forms crea i suoi merge tag a init, priorità 5
        add_action('init', function () {
            require_once RADARADDRESS_NF_DIR . 'includes/class-rawnf-mergetags.php';
            Ninja_Forms()->merge_tags['radaraddress'] = new Radaraddress_NF_MergeTags();
        }, 6);
    }
}
