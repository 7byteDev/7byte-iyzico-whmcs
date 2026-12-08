<?php
/** Version 1.0.0 initial schema. Applied idempotently by sevenbyteiyzico_install_schema(). */
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }
return array(
    'tables' => array(
        'mod_sevenbyteiyzico_attempts',
        'mod_sevenbyteiyzico_transactions',
        'mod_sevenbyteiyzico_reversals',
        'mod_sevenbyteiyzico_settings',
        'mod_sevenbyteiyzico_migrations',
    ),
);
