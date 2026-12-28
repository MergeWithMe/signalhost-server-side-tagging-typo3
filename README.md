# SignalHost Server-Side Tagging for Google Tag Manager (TYPO3 extension)

[SignalHost](https://signalhost.io) hosts **server-side Google Tag Manager (sGTM)** for your TYPO3 sites. Your pages send their analytics and conversion data to your own tagging server first, and from there to Google Analytics 4, Google Ads, Meta (Facebook) Conversions API and TikTok Events API. SignalHost operates the tagging server in Germany. Paid plans support custom domains and ad destinations. Consent and destination settings affect reporting.

This extension connects a TYPO3 site to SignalHost with one click and keeps the tracking loader on every page of it, up to date. There is no code to paste.

- Extension key: `signalhost_server_side_tagging`
- Composer: `composer require signalhost/server-side-tagging`
- TYPO3 13.4 LTS and 14.3 LTS, PHP 8.2 or newer
- Setup guide: <https://signalhost.io/typo3/signalhost-server-side-tagging.html>

## Setup

1. Install the extension. Composer mode: run `composer require signalhost/server-side-tagging` in your project's folder. Classic mode, without Composer: open **Admin Tools › Extensions** (**System › Extensions** on TYPO3 14), choose **Get Extensions**, press **Update now**, search for `signalhost_server_side_tagging` and press **Import and Install**.
2. In the TYPO3 backend, open **Sites › SignalHost** (TYPO3 13: **Site Management › SignalHost**). Administrators only.
3. Press **Connect with SignalHost** in the row of the site you want to track, sign in at [signalhost.io](https://signalhost.io) (or create a free account) and pick a container, or create one in a few minutes. It is built in your own Google account, so it stays yours.
4. You come back to TYPO3, and the loader is on every page of that site. The site's row shows whether your home page carries it.

Each site of a multi-site installation is connected on its own. SignalHost sends you back to the site's own address after connecting, so a site is connected from the backend opened under that site's domain; its row links there when you are somewhere else.

## Features

- Server-side tagging with your own tagging address (`yourname.signalhost.io`, or your own domain such as `metrics.example.com`, which the extension switches to by itself when it goes live).
- Google Analytics 4, Google Ads conversions, Meta Conversions API and TikTok Events API, configured on signalhost.io — no further TYPO3 extensions.
- The loader encodes request paths. Browser extensions can still block requests.
- Follows your cookie banner through Google Consent Mode.
- The loader is added to the response after TYPO3's page cache, so pages cached before you connected carry it too, and no cache ever needs flushing.
- Sites that enforce TYPO3's Content Security Policy get the nonce on the loader and the tagging address in the policy.
- A built-in check that fetches the home page and tells you whether the code is there, missing, duplicated, or an old copy pasted by hand.

## Privacy and security

- The extension builds the loader itself from two validated values; nothing the service sends is ever printed as script.
- The hourly check-in runs after the response has gone out and sends only the extension, TYPO3 and PHP versions, the site address and whether the code was found. No visitor data, no content, no user accounts.
- Everything it stores lives in the TYPO3 Registry (`sys_registry`), never in the site configuration, so nothing travels with `config/sites/` to another environment. The site token is sealed with a key derived from the installation's `encryptionKey`.
- A copy of the site under another address (staging) keeps its code but never prints or reports as the live site.
- Deactivating the extension in the Extension Manager revokes the tokens at SignalHost and removes everything it stored.

## Requirements

TYPO3 13.4 or 14.3, PHP 8.2 or newer with the sodium extension, and a SignalHost account. SignalHost has a free plan; [paid plans](https://signalhost.io/en/pricing) add more requests.

## Development

A local SignalHost can be named in `config/system/additional.php`:

```php
$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['signalhost_server_side_tagging']['apiBase'] = 'http://localhost:3000';
```

## Licence

GPL-2.0-or-later. The bundled font in `Resources/Public/Fonts/` (Geist) is under the SIL Open Font License 1.1; its licence, `OFL-geist.txt`, is beside it. Made by the Algorithmo Server-Side Tag Manager Team, Algorithmo GmbH — [signalhost.io](https://signalhost.io), hello@signalhost.io.
