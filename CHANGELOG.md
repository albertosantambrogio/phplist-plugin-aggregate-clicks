# Changelog

## 1.2.0 — 2026-11-26
- Interface in **English**, with an **Italian translation chosen automatically**
  from the phpList admin language (`lang/it.php`; numbers in the admin
  language's format). More languages: add `lang/<code>.php`.
- The public `/go/` pages follow the visitor's browser language (English or
  Italian).
- New installations create the no-delete triggers with English messages;
  existing triggers are left as they are.
- Tests: paths and database passed through environment variables.

## 1.1.0 — 2026-11-24
- **Aggregate, anonymous open counting**, optional and **off by default**: pixel
  `/go/o/<campaign-token>.gif` identical for every recipient of a campaign,
  counters per campaign and per day only, `/go/o/` kept out of access logs and
  mod_evasive (see README).
- Open statistics on the plugin page, in phpList's campaign detail and in the
  status column of suspended campaigns.
- No-delete triggers on the new tables too.
- 2026-11-26: campaigns sent before open counting was enabled show "n.d."
  instead of "–", to tell them apart from "0 opens".

## 1.0.2 — 2026-11-21
- Link rows are **never deleted**: `…_link_nodelete` trigger refuses `DELETE`.
- An unknown or malformed token redirects to the home page (`fallback_url`)
  instead of showing "link not found", and only date and token are written to
  `missing.log`. Trailing punctuation after the token is tolerated.

## 1.0.1 — 2026-11-20
- `messageStatus` returns nothing for campaigns being sent (it used to hide
  phpList's speed and ETA).

## 1.0.0 — 2026-11-20
- First version.
