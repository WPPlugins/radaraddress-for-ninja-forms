<?php
/**
 * I merge tag {radaraddress:email_outcome} e gli altri: compaiono negli editor di Ninja Forms e li
 * sostituisce la sua classe. Valori inglesi stabili, vuoti se non c'è niente.
 *
 * (c) 2026 RadarWave di Gianluca Sordiglioni - www.radarwave.it
 */
if (!defined('ABSPATH')) exit;

class Radaraddress_NF_MergeTags extends NF_Abstracts_MergeTags {
    protected $id = 'radaraddress';

    public function __construct() {
        parent::__construct();
        $this->title = 'RadarAddress';
        foreach (Radaraddress_NF_Invio::SEGNAPOSTO as $t) {
            $k = substr($t, strlen('radaraddress_'));
            $this->merge_tags[$k] = ['id' => $k, 'tag' => '{radaraddress:' . $k . '}', 'label' => 'RadarAddress: ' . str_replace('_', ' ', $k), 'callback' => $k];
        }
    }

    public function email_outcome() { return Radaraddress_NF_Invio::valore_segnaposto('radaraddress_email_outcome'); }
    public function email_original() { return Radaraddress_NF_Invio::valore_segnaposto('radaraddress_email_original'); }
    public function email_suggestion() { return Radaraddress_NF_Invio::valore_segnaposto('radaraddress_email_suggestion'); }
    public function outcome() { return Radaraddress_NF_Invio::valore_segnaposto('radaraddress_outcome'); }
    public function address() { return Radaraddress_NF_Invio::valore_segnaposto('radaraddress_address'); }
    public function reason() { return Radaraddress_NF_Invio::valore_segnaposto('radaraddress_reason'); }
    public function phone_outcome() { return Radaraddress_NF_Invio::valore_segnaposto('radaraddress_phone_outcome'); }
    public function phone_international() { return Radaraddress_NF_Invio::valore_segnaposto('radaraddress_phone_international'); }
}
