<?php
/*
 * Réglages de la base de données.
 * Remplace les 4 valeurs ci-dessous par celles que IONOS t’affiche quand tu crées la base de données
 * (garde les apostrophes autour de chaque valeur).
 */
return [
    'driver' => 'mysql',
    'host' => 'db5022051816.hosting-data.io',   // ex. : db1234567890.hosting-data.io (surtout pas « localhost » chez IONOS)
    'name' => 'dbs16410862',
    'user' => 'dbu845452',
    'pass' => 'Gu!,t@re27022006',

    // Limites de temps acceptées (en millisecondes) : en dessous / au-dessus, le résultat est refusé.
    'min_ms' => 2000,
    'max_ms' => 3600000,

    // Ne pas toucher (utilisé seulement pour des essais sans MySQL).
    'sqlite_path' => __DIR__ . '/data.sqlite',
];
