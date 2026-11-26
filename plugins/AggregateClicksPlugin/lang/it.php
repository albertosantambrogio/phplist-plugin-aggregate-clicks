<?php
/**
 * Italian translation of AggregateClicksPlugin (English text => Italian text).
 * Used when the phpList admin language is Italian. Keep %s/%d placeholders and their order;
 * in texts with arguments a literal percent sign is written %%.
 * A "|" in a column header becomes a line break.
 */
if (!defined('PHPLISTINIT')) {
    exit;
}

return array(
    // number format
    '__decimal_point' => ',',
    '__thousands_sep' => '.',

    // plugin, menu, settings
    'Aggregate clicks' => 'Clic aggregati',
    'Aggregate click (and, if enabled, open) statistics only: /go/ URLs identical for every recipient, no personal data.' => 'Statistiche dei clic (e, se attivato, delle aperture) solo aggregate: URL /go/ identici per tutti i destinatari, nessun dato personale.',
    'Aggregate clicks: base URL of the redirect links, with the trailing slash (e.g. https://www.example.org/go/). Empty = https://<site>/go/' => 'Clic aggregati: URL base dei link di redirect, con la barra finale (es. https://www.example.org/go/). Vuoto = https://<sito>/go/',
    'Aggregate clicks: directory outside the web root holding a copy of the links, used by /go/ when the database does not answer (empty = no copy)' => 'Clic aggregati: cartella fuori dal webroot con la copia dei link, usata da /go/ se il database non risponde (vuoto = nessuna copia)',
    'Aggregate opens: add the anonymous /go/o/ pixel to HTML e-mails (same URL for every recipient of the campaign, no personal data). Applies to messages sent after the change' => 'Aperture aggregate: aggiungi alle email HTML il pixel anonimo /go/o/ (stesso URL per tutti i destinatari della campagna, nessun dato personale). Vale per i messaggi spediti dopo il cambio',
    'Aggregate opens: IDs of test campaigns that get the pixel even while the general setting is off (comma-separated; empty = none)' => 'Aperture aggregate: ID delle campagne di prova con il pixel attivo anche se l\'impostazione generale è disattivata (separati da virgola; vuoto = nessuna)',

    // event log
    'AggregateClicksPlugin: open pixel not added, campaign %d: %s' => 'AggregateClicksPlugin: pixel di apertura non aggiunto, campagna %d: %s',
    'AggregateClicksPlugin: link rewriting failed, campaign %d sent with direct links: %s' => 'AggregateClicksPlugin: errore nella riscrittura dei link, campagna %d inviata con link diretti: %s',

    // campaign detail and campaign list (phpList pages)
    '%s total clicks, %s excluding bots (%d links)' => '%s clic totali, %s esclusi i bot (%d link)',
    'opens (estimate): %s total, %s excluding automatic ones' => 'aperture (stima): %s totali, %s escluse le automatiche',
    'Aggregate clicks and opens' => 'Clic e aperture aggregati',
    'details' => 'dettaglio',
    'Aggregate clicks: %s' => 'Clic aggregati: %s',
    'Opens (estimate): %s' => 'Aperture (stima): %s',

    // statistics page
    'Aggregate estimate: Apple Mail and other clients open e-mails automatically; the figure does not tell people or repeated opens apart.' => 'Stima aggregata: Apple Mail e altri client aprono automaticamente le e-mail; il dato non distingue persone né aperture ripetute.',
    'Search campaign' => 'Cerca campagna',
    'ID or words of the subject' => 'ID o parole dell\'oggetto',
    'Search' => 'Cerca',
    'All campaigns' => 'Tutte le campagne',
    'sent before open counting was enabled' => 'inviata prima dell\'attivazione del conteggio aperture',
    'n/a' => 'n.d.',
    'Campaign not found.' => 'Campagna non trovata.',
    'aggregate-clicks-campaign' => 'clic-aggregati-campagna',
    'Total clicks, not people.' => 'Clic totali, non persone.',
    'The plugin counts how many times each link was opened. By design it does not record who clicked, so it cannot tell unique people apart: the same recipient clicking three times counts three clicks. "Bot clicks" are HEAD requests and requests from security scanners and previews (Safe Links, Proofpoint, Mimecast, etc.).' => 'Il plugin conta quante volte è stato aperto ciascun link. Per scelta non registra chi ha cliccato, quindi non può distinguere le persone uniche: lo stesso destinatario che clicca tre volte conta tre clic. I «clic dei bot» sono le richieste HEAD e quelle di scanner di sicurezza e anteprime (Safe Links, Proofpoint, Mimecast, ecc.).',
    'Warning: CLICKTRACK is enabled in config.php, so phpList tracks clicks per user again (lt.php), on the /go/ links too.' => 'Attenzione: CLICKTRACK è attivo in config.php, quindi phpList traccia di nuovo i clic per singolo utente (lt.php) anche sui link /go/.',
    'Campaign %d: %s' => 'Campagna %d: %s',
    'Sent' => 'Inviati',
    'total clicks' => 'clic totali',
    'excluding bots' => 'esclusi i bot',
    'clicks/sent (excluding bots)' => 'clic/inviati (esclusi i bot)',
    'Export CSV' => 'Esporta CSV',
    'Opens (aggregate estimate)' => 'Aperture (stima aggregata)',
    'Opens' => 'Aperture',
    'this campaign was sent before open counting was enabled.' => 'questa campagna è stata inviata prima dell\'attivazione del conteggio aperture.',
    'Total opens' => 'Aperture totali',
    '%s of sent' => '%s degli inviati',
    'excluding automatic ones' => 'escluse le automatiche',
    'automatic (proxies, prefetch, scanners, HEAD)' => 'automatiche (proxy, prefetch, scanner, HEAD)',
    'Percentages are opens divided by sent: repeated opens count too, so they can exceed 100%.' => 'Le percentuali sono aperture divise per inviati: contano anche le aperture ripetute, quindi possono superare il 100%.',
    'Day' => 'Giorno',
    'Excluding automatic ones' => 'Escluse le automatiche',
    'Automatic' => 'Automatiche',
    'No opens so far.' => 'Nessuna apertura finora.',
    'Clicks per link' => 'Clic per link',
    'Total' => 'Totali',
    'Excluding bots' => 'Esclusi i bot',
    'Bots' => 'Bot',
    'Clicks per day' => 'Clic per giorno',
    'Link' => 'Link',
    'day total' => 'totale giorno',
    'No clicks so far.' => 'Nessun clic finora.',
    '%s campaigns found for "%s".' => '%s campagne trovate per «%s».',
    'No campaign sent with the plugin active yet.' => 'Nessuna campagna inviata con il plugin attivo.',
    'Percentages are opens divided by sent (they can exceed 100%%). Campaigns sent before open counting was enabled show "%s"; "0" means the pixel was there and nobody opened.' => 'Le percentuali sono aperture divise per inviati (possono superare il 100%%). Le campagne inviate prima dell\'attivazione del conteggio aperture mostrano «%s»; «0» vuol dire pixel presente e nessuna apertura.',
    'Campaign' => 'Campagna',
    'Status / sent' => 'Stato / inviata',
    'Total clicks' => 'Clic totali',
    'Clicks/sent|(excluding bots)' => 'Clic/inviati|(esclusi i bot)',
    'Opens|(estimate, total)' => 'Aperture|(stima, totali)',
    'Opens/sent|(total)' => 'Aperture/inviati|(totali)',
    'Opens excluding|automatic ones' => 'Aperture escluse|le automatiche',
    'Opens/sent|(excluding automatic ones)' => 'Aperture/inviati|(escluse le automatiche)',

    // CSV header
    'campaign' => 'campagna',
    'link_id' => 'link_id',
    'url' => 'url',
    'day' => 'giorno',
    'clicks_excluding_bots' => 'clic_esclusi_bot',
    'bot_clicks' => 'clic_bot',
    'total_clicks' => 'clic_totali',
);
