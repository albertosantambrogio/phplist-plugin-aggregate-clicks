<?php
/*
 * Configurazione dell'endpoint /go/ di AggregateClicksPlugin.
 * Copiare FUORI dal webroot in <home>/aggregateclicks/config.php (permessi 600),
 * oppure indicare il percorso con la variabile d'ambiente AGGREGATECLICKS_CONFIG.
 */
return array(
    // Opzione A (consigliata): credenziali DB lette dal config.php di phpList
    'phplist_config' => '/home/UTENTE/public_html/lists/config/config.php',

    // Opzione B: credenziali dedicate (se presenti, hanno la precedenza su phplist_config)
    // 'db' => array('host' => 'localhost', 'user' => '', 'password' => '', 'name' => '', 'port' => null, 'socket' => null),
    // 'table_prefix' => 'phplist_',

    // Copia di riserva token -> URL, usata se il DB non risponde (stessa cartella dell'impostazione
    // "aggregateclicks_cache_dir" del plugin). Vuoto = nessuna copia.
    'cache_dir' => '/home/UTENTE/aggregateclicks/cache',

    // Dove mandare chi apre un link inesistente o malformato (302). Vuoto = "/" dello stesso sito.
    'fallback_url' => 'https://www.SITO.it/',

    // Registro dei link non trovati: solo "data<TAB>token", nessun dato del visitatore.
    // Vuoto = missing.log nella stessa cartella di questo file. Si ferma a 5 MB.
    // 'missing_log' => '/home/UTENTE/aggregateclicks/missing.log',
);
