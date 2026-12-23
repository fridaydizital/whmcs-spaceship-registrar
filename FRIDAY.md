# Friday Spaceship pricing for WHMCS

This fork extends the MIT-licensed 2.2.4 registrar. Its pricing code uses the Spaceship public API directly. The upstream PRO setup guide does not apply to these features.

## Install

Copy spaceship.php, whmcs.json, logo.png and lib/ into modules/registrars/spaceship/. Copy includes/hooks/friday_spaceship.php to the WHMCS includes/hooks/ directory. Both parts are required. Use a BDT-only store and the standard WHMCS daily cron.

In System Settings → Domain Registrars → Spaceship → Configure, enter a positive BDT-per-USD rate and separate percentage markups above cost for registration, renewal, transfer and premium names. Enter percentages as numbers without the percent sign. No amount is added beyond the markup. Round to two decimal places. Use Excluded TLDs to preserve manually priced extensions. Turn on daily sync, automatic additions and promotional registration pricing as needed.

In Domain Pricing enable premium domains and choose Spaceship as the registrar lookup provider. Premium prices use the premium percentage once, with WHMCS tier markup skipped. Unsupported offers stay unavailable. The module verifies the premium quote again before purchase. Premium .ai and unconfirmed premium transfers require manual review.

## Operations

* DailyCronJob uses the paginated TLD catalog and updates enabled terms for the Spaceship registrar. Existing customer contracts are untouched. Check Utilities → Logs → Activity Log for the outcome. On WHMCS 8.13, saving changed pricing settings immediately recalculates standard prices from the latest USD costs. Premium lookup uses current settings. The daily job refreshes USD costs even without an admin save. A missing or expired cost cache (30 hours) forces a fresh API fetch. Check the last sync and USD timestamps in the registrar configuration. The daily toggle controls scheduled sync only.
* Standard registration can use promotions. Renewal and transfer use regular cost. An expired offer can block fulfillment until the price and order are reviewed. A pending registration must be checked before retrying.
* New extensions use one year except .ai, which uses two. Missing or zero transfer fees leave transfers disabled on new entries. A review list and WHMCS additional fields filter out some restricted extensions. Registry rules can change. Review new extensions periodically.
* WHMCS Import TLD Pricing returns unmarked BDT costs for manual review. Importing those prices manually with separate WHMCS markup rules can change retail pricing. Use daily sync for the configured per-operation rules.
* Keep Spaceship billing and contact permissions active and fund the registrar account. Use real contact information and complete any verification requested by the registry. No public sandbox is used.
* Run the mock tests with `php tests/ModuleTest.php`. No external API calls or domain orders are made by this test suite.
