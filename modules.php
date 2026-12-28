<?php
defined('ABSPATH') || exit;

function zerobizo_module_groups() {
    $groups = array(
        'beta' => array('BETA', 'BETA', array(
            'download' => array('Downloads', 'Downloads'),
            'mail' => array('Nyhedsbreve', 'Newsletters'),
        )),
        'soon' => array('Kommer snart', 'Coming soon', array(
            'customers' => array('Kunder', 'Customers'),
            'pos' => array('POS / Kasse', 'POS / Checkout'),
            'stock' => array('Varer og lager', 'Products & inventory'),
        )),
        'online' => array('Klargør til web', 'Set up online', array(
            'shop' => array('Varekatalog & webshop', 'Product catalog & webshop'),
            'calendar' => array('Kalender & reservationer', 'Calendar & reservations'),
            'forum' => array('Forum', 'Forum'),
            'requests' => array('Support og RMA', 'Support and RMA'),
        )),
        'later' => array('Planlagte moduler', 'Planned modules', array(
            'subscription' => array('Abonnementsfakturering', 'Subscription billing'),
            'shield' => array('APV & GDPR', 'Risk assessments & GDPR'),
            'backup' => array('Backup & gendannelse', 'Backup & restore'),
            'club' => array('Bonusklub', 'Loyalty club'),
            'mileage' => array('Kørselsregnskab', 'Mileage log'),
            'workshop' => array('Opgaver & værksted', 'Tasks & workshop'),
            'return' => array('Returret', 'Returns'),
            'rma' => array('RMA', 'RMA'),
            'time' => array('Tid & løn', 'Time & payroll'),
            'invoice' => array('Økonomi & fakturering', 'Finance & invoicing'),
        )),
    );
    if (zerobizo_drift_online()) {
        // Avoid directing Online users to desktop features or labelling active features as planned.
        unset($groups['soon'], $groups['later']);
        if (zerobizo_drift_ready()) {
            $links = array();
            foreach (array('pos'=>array('Kasse', 'Checkout', 'kasse'), 'customers'=>array('Kunder','Customers','kunder'),
                'stock'=>array('Varer og lager','Products and stock','varer'), 'invoice'=>array('Fakturaer','Invoices','fakturaer')) as $icon=>$row) {
                $links[$icon] = array($row[0], $row[1], 'ALFA', zerobizo_online_url($row[2]));
            }
            $groups = array('next'=>array('ALFA', 'ALPHA', $links)) + $groups;
        }
    }
    $danish = zerobizo_core_text(true, false);
    foreach ($groups as &$group) {
        uasort($group[2], function ($left, $right) use ($danish) {
            if (!$danish) return strnatcasecmp($left[1], $right[1]);
            $last = array('Æ'=>'{a','Ø'=>'{o','Å'=>'{z','æ'=>'{a','ø'=>'{o','å'=>'{z');
            return strnatcasecmp(strtr($left[0], $last), strtr($right[0], $last));
        });
    }
    return $groups;
}

function zerobizo_module_label($labels) {
    return zerobizo_core_text($labels[0], $labels[1]);
}
