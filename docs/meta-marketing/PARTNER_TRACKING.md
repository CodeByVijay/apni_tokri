# Website and Partner Hub Meta tracking

| Portal | Production Pixel and Dataset ID | Browser events | Queued server events |
| --- | --- | --- | --- |
| Website · veggietokri.com | `1681995776719108` | PageView, ViewContent, AddToCart, InitiateCheckout, eligible Purchase | Verified prepaid storefront Purchase |
| Partner Hub · partner.veggietokri.com | `1881998369507184` | PageView on the recruitment landing and registration form, CompleteRegistration after the successful signup redirect | CompleteRegistration, PartnerApproved, PartnerActivated |

## Deployment and configuration

1. Apply [migration 1.81.0](../../database/migrations/1.81.0_partner_meta_tracking.sql) once to the shared database after the Meta tracking foundation and Partner Hub tables are present. It adds columns and indexes to the existing outbox and creator tables. Existing Website rows keep their order references and continue through the verified Purchase path.
2. Deploy both checkouts. The Partner Hub loads the shared event writer from the neighboring `veggie_tokri/includes/meta/partner.php` by default. Set `meta_tracking_library` in Partner Hub's private `config/local.php` if the Website is installed elsewhere. The Partner Hub PHP process needs read access to that file. It uses its existing PDO connection and needs insert access on the outbox columns used by the writer, plus SELECT and UPDATE on the outbox `id` for the duplicate-key no-op. The Partner Hub needs its existing select/update access on `partner_creators` for the added consent columns. Keep the Website settings table and encryption key with the Website account and worker.
3. Keep `meta_tracking.production_dataset_id` in the Website deployment configuration pinned to `1681995776719108`. The Website's existing staging/test dataset pin remains separate and must be distinct from both production IDs. Partner Hub has a fixed production destination and loads tracking on its canonical HTTPS host.
4. Open **Marketing Intelligence → Pixel & Conversions API**. Under each portal, save its own Conversions API token from that dataset's Events Manager settings. Set the tracking mode to **Production** and enable Pixel and CAPI independently as needed. Leave the stored Test Event Code field blank in Production.
5. Use each card's **Send test event** form with that dataset's Meta Test Event Code to send a synthetic `VeggieTokriConnectionTest` without visitor details. Open the corresponding Meta Events Manager **Test Events** tab to verify receipt. Partner Hub's **Test connection only** mode pauses visitor tracking if a connection check is needed before going live. The Website's **Test dataset** mode continues to support sandbox purchases in staging or testing. Synthetic connection checks have their own status and never enter the sales or recruitment outbox.
6. Keep the existing schedule for `php cron/process_meta_capi.php`. The two cards show the worker's last production acceptance separately, along with the most recent delivery error for the displayed destination. Browser receipts are available in Meta Events Manager.

## Consent and event behavior

The Website keeps its existing cookie and account-consent flow. Partner Hub has host-only Cookie Preferences with Essential always on and separate Analytics and Marketing choices. The registration form's marketing-email option is independent. The Partner Hub worker checks the current, unexpired marketing grant again before dispatch. Withdrawing the grant blocks queued events and the worker discards their matching payloads. A fresh grant allows future events.

A successful registration can send `CompleteRegistration` from the browser once on the redirected status page or dashboard. The same event ID goes in the server payload. A duplicate or invalid form cannot create another conversion. First approval and first activation are custom server events because both actions occur in the transition to Active. They are recorded after a normal approval, an approved reconsideration, or configured automatic activation at registration. Restoring access to an already approved account does not create a new recruitment conversion. The portal has no separate lead submission.

The worker uses hashed matching identifiers, the registration URL and browser user agent for the registration event, and `system_generated` as the source for status events. It uses the existing lease and backoff, keeps IDs stable across retries, and records fixed error messages. A transport timeout can leave Meta's receipt ambiguous even with a stable event ID. [Meta event parameters](https://developers.facebook.com/docs/marketing-api/conversions-api/parameters/v25.0/) · [Meta browser/server deduplication](https://developers.facebook.com/documentation/ads-commerce/conversions-api/deduplicate-pixel-and-server-events)

## Verification

Run these commands from the Website checkout with the Partner Hub checkout beside it.

```sh
php scripts/run-in-disposable-db.php scripts/test-meta-capi.php
php scripts/run-in-disposable-db.php scripts/test-meta-partner.php
node scripts/test-meta-browser.mjs
```

The disposable database suites use mocked Meta responses and synthetic records. In Events Manager, check Website browser PageView, ViewContent, AddToCart and InitiateCheckout with a consented browser. Verify Website Purchase using the existing sandbox flow on the isolated Website test dataset. On Partner Hub, test a consented registration through its success redirect, then approve a pending test application and check the server events. Check that the browser and server registration share the same event ID. Test Events can still be processed for ads measurement, so the admin connection check uses a dedicated synthetic event name. [Meta's direct integration playbook](https://storage.googleapis.com/lr-tech-docs-resources/PDFs/Conversions-API-Direct-Integration-Playbook_English.pdf#page=9)

## Modified files

**Website checkout**

- Admin `admin/meta/index.php`, `admin/meta/pages/pixel-capi.php`, `admin/meta/pages/diagnostics.php`
- Settings and delivery `includes/bootstrap.php`, `includes/config.example.php`, `includes/settings/meta_ads.php`, `includes/meta/capi.php`, `includes/meta/partner.php`
- Lifecycle hooks `includes/admin/partner_admin.php`
- Database `database/migrations/1.81.0_partner_meta_tracking.sql`
- Tests `scripts/test-meta-browser.mjs`, `scripts/test-meta-capi.php`, `scripts/test-meta-partner.php`
- Handoff `docs/meta-marketing/PARTNER_TRACKING.md`

**Partner Hub checkout**

- Registration `register.php`, `includes/creator_account.php`
- Consent and browser event delivery `cookie-preferences.php`, `includes/meta_tracking.php`, `includes/cookie_preferences.php`, `assets/js/meta-tracking.js`
- Shared layouts `includes/footer.php`, `includes/portal/footer.php`
- Deployment and privacy copy `config/local.example.php`, `languages/en.php`
