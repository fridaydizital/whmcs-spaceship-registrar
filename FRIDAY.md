# Friday Spaceship pricing for WHMCS

This fork extends the MIT-licensed 2.2.4 registrar. Its pricing code uses the Spaceship public API directly. The upstream PRO setup guide does not apply to these features.

## Install or update

1. Download **whmcs-spaceship-registrar-v2.2.5.zip** from [GitHub Releases](https://github.com/fridaydizital/whmcs-spaceship-registrar/releases/tag/v2.2.5). GitHub's automatic source archives use a developer layout.
2. Extract the ZIP at the WHMCS root, the directory containing `init.php`. Merge both top-level folders. The registrar belongs at `modules/registrars/spaceship/spaceship.php` and its companion hook at `includes/hooks/friday_spaceship.php`. Replace matching files only. Review any local customizations before updating an existing module.
3. In **System Settings → Domain Registrars**, activate **Spaceship** if needed, then click **Configure**. Supply your own Spaceship API key and secret. Leave Test Mode off. Spaceship requests are live, even when that checkbox is ticked.
4. For automatic pricing, use a WHMCS store with BDT as its only currency. Enter the manual BDT-per-USD rate and the registration, renewal, transfer and premium markups as percentages without the percent sign. A value of 5 means cost plus 5%. Prices use two decimal places. Use **Excluded TLDs** for extensions to keep manually priced.
5. Review your choices before saving. **Add eligible TLDs** can add new extensions for sale and assign them to Spaceship for automatic registration. Enable promotional registration costs only if you plan to offer promotional prices. Enable daily sync and ensure the standard WHMCS cron runs. Click **Save Changes**. On the first sync the module fetches the catalog from Spaceship.
6. Under **Domain Pricing**, check the published prices and registrar assignments. For premium names, enable premium domains in WHMCS and in the module, and select **Spaceship** as the domain lookup provider. Review the premium markup before selling.
7. Check the last sync status and try a domain search in the client area. A completed paid order can charge the registrar account. The ZIP contains no account credentials, customer data, site-specific price settings or database exports.

The Friday integration was exercised on WHMCS 8.13.1 with PHP 8.1. Use PHP cURL and the PHP extensions required by your WHMCS installation. No Lagom theme files are required. Configure API permissions for domain read, write, billing and transfers, plus contact read and write. Add DNS record read/write permissions if you offer Spaceship DNS management.

## Operations

* DailyCronJob uses the paginated TLD catalog and updates enabled terms for the Spaceship registrar. Existing customer contracts are untouched. Check Utilities → Logs → Activity Log for the outcome. On WHMCS 8.13, saving changed pricing settings immediately recalculates standard prices from the latest USD costs. Premium lookup uses current settings. The daily job refreshes USD costs even without an admin save. A missing or expired cost cache (30 hours) forces a fresh API fetch. Check the last sync and USD timestamps in the registrar configuration. The daily toggle controls scheduled sync only.
* Standard registration can use promotions. Renewal and transfer use regular cost. An expired offer can block fulfillment until the price and order are reviewed. A pending registration must be checked before retrying.
* New extensions use one year except .ai, which uses two. Missing or zero transfer fees leave transfers disabled on new entries. A review list and WHMCS additional fields filter out some restricted extensions. Registry rules can change. Review new extensions periodically.
* WHMCS Import TLD Pricing returns unmarked BDT costs for manual review. Importing those prices manually with separate WHMCS markup rules can change retail pricing. Use daily sync for the configured per-operation rules.
* Keep Spaceship billing and contact permissions active and fund the registrar account. Use real contact information and complete any verification requested by the registry. No public sandbox is used.
* Run the mock tests with `php tests/ModuleTest.php`. No external API calls or domain orders are made by this test suite.
