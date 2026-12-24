# Friday Spaceship pricing for WHMCS

This fork extends the MIT-licensed 2.2.4 registrar. Its pricing code uses the Spaceship public API directly. The upstream PRO setup guide does not apply to these features.

## Install or update

1. Get the install ZIP from [GitHub Releases](https://github.com/fridaydizital/whmcs-spaceship-registrar/releases). The minimum registration price requires v2.2.7 or later. To package this checkout, run `php /path/to/repo/.github/package.php v2.2.7` from an empty output directory with PHP ZIP enabled. GitHub's automatic source archives use a developer layout.
2. Extract the ZIP at the WHMCS root, the directory containing `init.php`. Merge both top-level folders. The registrar belongs at `modules/registrars/spaceship/spaceship.php` and its companion hook at `includes/hooks/friday_spaceship.php`. Replace matching files only. Review any local customizations before updating an existing module.
3. In **System Settings → Domain Registrars**, activate **Spaceship** if needed, then click **Configure**. Supply your own Spaceship API key and secret. Leave Test Mode off. Spaceship requests are live, even when that checkbox is ticked.
4. For automatic pricing, use a WHMCS store with BDT as its only currency. Enter the manual BDT-per-USD rate and the registration, renewal, transfer and premium markups as percentages without the percent sign. A value of 5 means cost plus 5%. Prices use two decimal places. Use **Excluded TLDs** for extensions to keep manually priced.
5. Review your choices before saving. **Add eligible TLDs** can add new extensions for sale and assign them to Spaceship for automatic registration. Enable promotional registration costs only if you plan to offer promotional prices. Enable daily sync and ensure the standard WHMCS cron runs. Click **Save Changes**. On the first sync the module fetches the catalog from Spaceship.
6. Under **Domain Pricing**, check the published prices and registrar assignments. For premium names, enable premium domains in WHMCS and in the module, and select **Spaceship** as the domain lookup provider. Review the premium markup before selling.
7. Check the last sync status and try a domain search in the client area. A completed paid order can charge the registrar account. The ZIP contains no account credentials, customer data, site-specific price settings or database exports.

The Friday integration was exercised on WHMCS 8.13.1 with PHP 8.1. Use PHP cURL and the PHP extensions required by your WHMCS installation. No Lagom theme files are required. Configure API permissions for domain read, write, billing and transfers, plus contact read and write. Add DNS record read/write permissions if you offer Spaceship DNS management.

## Minimum registration price (BDT)

In **Spaceship → Configure**, enter an optional amount such as **299** and click **Save Changes**. If a promotional registration would sell for 190 BDT after markup, customers see 299 BDT. A registration priced at 450 BDT stays at 450 BDT. Leave the field blank or enter 0 to restore normal pricing. Use at most seven whole digits and two decimal places, without commas or currency symbols.

The minimum applies once to the registration term after markup, including premium registrations priced by the module. Saving recalculates synced prices. Daily sync uses the same rule for existing and newly added extensions. Renewal, transfer, manual import costs and excluded standard TLD prices are unchanged. Separate WHMCS discounts can still affect the checkout total.

## Operations

* DailyCronJob uses the paginated TLD catalog and updates enabled terms for the Spaceship registrar. Existing customer contracts are untouched. Check Utilities → Logs → Activity Log for the outcome. On WHMCS 8.13, saving changed pricing settings immediately recalculates standard prices from the latest USD costs. Premium lookup uses current settings. The daily job refreshes USD costs even without an admin save. A missing or expired cost cache (30 hours) forces a fresh API fetch. Check the last sync and USD timestamps in the registrar configuration. The daily toggle controls scheduled sync only.
* Standard registration can use promotions. Renewal and transfer use regular cost. An expired offer can block fulfillment until the price and order are reviewed. A pending registration must be checked before retrying.
* New extensions use one year except .ai, which uses two. Missing or zero transfer fees leave transfers disabled on new entries. A review list and WHMCS additional fields filter out some restricted extensions. Registry rules can change. Review new extensions periodically.
* WHMCS Import TLD Pricing returns unmarked BDT costs for manual review. Importing those prices manually with separate WHMCS markup rules can change retail pricing. Use daily sync for the configured per-operation rules.
* Keep Spaceship billing and contact permissions active and fund the registrar account. Use real contact information and complete any verification requested by the registry. No public sandbox is used.
* Run the mock tests with `php tests/ModuleTest.php`. No external API calls or domain orders are made by this test suite.

## Order safety in v2.2.6

* Configure the BDT rate between 1 and 10000 before saving Spaceship settings. An invalid rate blocks a new purchase, renewal or transfer. The standard registrar settings form checks the rate before submission. Legacy calls that omit all Friday pricing fields can still use manual pricing.
* WHMCS needs a MySQL or MariaDB connection supporting GET_LOCK and RELEASE_LOCK. The module uses one lock per domain. A pending marker remains in mod_spaceship_cache while a charge is uncertain. Keep this table intact. A retry resumes the pending operation and checks its result. A renewal must also reach the expected new expiry date.
* If no operation ID is returned, verify ownership and timing in Spaceship. The module checks the account before confirming a recent registration. A missing ID on older orders, an expired operation marker or inconclusive evidence requires manual reconciliation. Check the order, registrar history and payment before clearing an unresolved marker. Never submit another order solely because the first attempt timed out.
* A successful transfer request only confirms initiation. Enable WHMCS Domain Sync for TransferSync. Check the Notify Only preference to decide whether WHMCS should update local records or only report changes. A completed inbound transfer requires a registered domain with a valid expiration date in the account.
* Missing lock or expiry data produces an error. For a full deletion of editable DNS records use the Spaceship dashboard. WHMCS rejects incomplete and empty DNS forms to protect existing records.
