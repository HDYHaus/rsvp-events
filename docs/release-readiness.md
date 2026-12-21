# RSVP Events release readiness

## Backup and restore rehearsal

1. On the hosting control panel, create a full backup of the site database and files immediately before deployment. The file backup must include `wp-content/plugins/rsvp-events`; the database backup must include the prefixed `rsvpe_rsvps` table.
2. Confirm the hosting panel reports the backup as complete and record its timestamp and restore point in the release record. Do not proceed if either the database or files are missing.
3. Rehearse restoration on a disposable staging copy using the host's restore workflow. Check the site URL, admin login, RSVP Events activation, an existing event, and existing RSVP rows. Submit and update a disposable RSVP, and verify the event listing and ICS download.
4. Keep the known-good backup available through the rollout and the agreed observation period. If post-deployment checks fail, put the site into maintenance mode, restore the matching database and files backup together, and verify the site before reopening it.

Backup and restore controls are host-specific. Record the control-panel location and verify an actual restore rehearsal for each production host.

## Compatibility coverage

The automated WordPress integration suite covers WordPress 6.3 and latest on PHP 7.4, PHP 8.0 and PHP 8.3; WordPress 6.7 on PHP 8.2; and latest WordPress on PHP 8.4. The release operator must confirm that production WordPress/PHP versions match tested environments before rollout.

Run `composer install`, `bash bin/install-wp-tests.sh wordpress_test root root 127.0.0.1 latest`, then `vendor/bin/phpunit`. GitHub Actions runs this matrix for pull requests and pushes to `main`.

Theme visual compatibility is not established by PHPUnit. On staging with the production theme, inspect calendar, grid, list, event details, RSVP form, and narrow/mobile layouts before rollout.

## RSVP end-to-end checklist

On staging, with email delivery configured and a disposable event:

- Submit a valid RSVP as a visitor and verify the confirmation page, stored row, guest count, and configured email notification.
- Submit again with the same email and verify the existing RSVP updates instead of creating a duplicate.
- Try a missing required field, invalid nonce, guest count over the maximum, and an RSVP that exceeds event capacity; confirm each is rejected without an extra row.
- Verify logged-in-only and visitor-only access restrictions from both account states.
- Change a pending RSVP to confirmed in admin, verify status and capacity counts, and download the `.ics` calendar file.
- Check the listing with no events and with multiple events on one day, in the production theme and at mobile width.

Record WordPress version, PHP version, theme, test account state, and pass/fail result with the release. Use fictitious data only.

## Verification record — 2026-12-01

- **Backup/restore:** ManageWP's monthly backup plus a named on-demand manual backup were both used for `dev.hdyhaus.com`. The manual backup completed December 1, 2026 at 10:22 AM and included 274.58 MB. Restored that exact point onto the internet-facing dev/testing site; ManageWP reported “Website restored successfully.” The WordPress admin and RSVP Events settings page loaded afterward. The prior December 1 snapshot also restored successfully, leaving RSVP Events active at 0.3.6 and the event page working.
- **RSVP flow:** On the restored Kadence dev site (WordPress 7.1.5; ManageWP reported PHP 8.4), submitted a visitor RSVP using `Readiness QA` and `readiness-check@example.test`. The public page showed “Your RSVP is confirmed,” confirmed guests increased to one, and the admin list stored the row as Confirmed / Not required. Marked the synthetic row Cancelled after verification. Email confirmations and admin notifications were temporarily disabled for that test and restored to their original enabled state.
- **Email behavior:** The plugin sends a guest confirmation when the “Send confirmation email when an address is available” setting is enabled and the RSVP has an email address. A visitor submission created both a guest log (`RSVP received: Berat Party`) and an admin notification (`New RSVP: Berat Party`) in WP Mail Logging on November 30, 2026 at 8:21 PM. WP Mail Logging showed 32 successful messages and 0 failed messages; the user confirmed the test emails arrived in their inbox. This verifies the guest confirmation and admin notification paths on dev. WP Mail Logging's successful state records the WordPress mail handoff; inbox arrival is based on the user's confirmation.
- **Plugin Check:** Ran WordPress Plugin Check against RSVP Events 0.3.6 after the restore; it reported “Checks complete. No errors found.”

## 0.3.8 dev verification — 2026-12-09

- **Dev install:** RSVP Events 0.3.8 installed and active on dev.hdyhaus.com (WordPress 7.2).
- **Plugin Check:** Ran all categories for RSVP Events 0.3.8. Result: “Checks complete. No errors found.”
- **Automated compatibility:** All six GitHub Actions jobs passed: PHP 7.4 / WordPress 6.3; PHP 7.4 / latest WordPress; PHP 8.0 / latest WordPress; PHP 8.2 / WordPress 6.7; PHP 8.3 / latest WordPress; and PHP 8.4 / latest WordPress. The dev environment additionally exercised WordPress 7.1.5, PHP 8.4, and Kadence.
- **Still not covered:** RSVP update/deduplication, invalid nonce and validation rejection cases, capacity/access restrictions, other themes, and an immediately-before-deployment backup for any different production host/site.

## 0.3.9 dev verification — 2026-12-09

- **Dev install:** RSVP Events 0.3.9 installed and active on dev.hdyhaus.com (WordPress 7.2).
- **Event page:** The previously failing Monthly Business Forum permalink rendered its event details, calendar links, and RSVP form.
- **Plugin Check:** Ran all categories for the clean 0.3.9 release package. Result: “Checks complete. No errors found.”
- **Package:** ZIP contains only the plugin entry point, readme, license, assets, and includes; tests, CI, and development tooling are excluded.
- **Code checks:** PHP syntax checks and `git diff --check` passed.

## 0.3.17 RSVP identity and visibility verification — 2026-12-21

- **Dev install:** RSVP Events 0.3.17 installed and active from the canonical `rsvp-events` plugin folder on dev.hdyhaus.com (WordPress 7.2).
- **Logged-in guest submission:** Submitted a synthetic guest email while logged in as the site owner. The guest received a separate RSVP row; the owner's pre-existing RSVP remained unchanged.
- **Guest update:** Submitted the same synthetic guest email again with an updated name. The existing guest row updated in place and the owner's RSVP remained unchanged.
- **Admin visibility:** The RSVP admin page now lists posts that have RSVP event metadata even when they have lost the Events category. The inspected dev event was Uncategorized before the fix.
- **Category recovery and past events:** Existing event category assignments are restored on plugin activation or when the Events category is recreated. Past event RSVP forms remain closed.
- **Confirmation response:** The form redirected back to the event and displayed “Your RSVP is confirmed.” The redirect now uses HTTP 303 so the follow-up request is a GET.
- **Cleanup:** The synthetic guest row was marked Cancelled after verification. The pre-existing admin RSVP was not changed.
- **Plugin Check:** Ran all categories against the canonical 0.3.17 install. Result: “Checks complete. 1 warning found.” The warning is `WordPress.DB.SlowDBQuery.slow_db_query_meta_key` for the recovery scan that finds RSVP event posts when restoring the Events category. It runs only during activation or category creation; there were no errors.
- **Blank-page report:** The reported blank first response was not reproduced on dev. A successful RSVP and refresh-safe POST/redirect/GET response were verified; no cause is asserted for the report from sorocircle.com.

## 0.3.18 event registry verification — 2026-12-21

- **Registry migration:** Updated RSVP Events on dev.hdyhaus.com and opened the RSVP admin list. All 22 events remained visible after the existing event IDs were backfilled.
- **Category recovery:** Deleted the `rsvp-event` category on dev. Plugin initialization recreated it, and the RSVP Events registry restored its assignments; WordPress showed 22 posts assigned to the recreated category.
- **Plugin Check:** Ran all categories against the canonical 0.3.18 install. Result: “Checks complete. No errors found.” No warnings were reported.
- **Automated tests:** GitHub Actions passed all 12 integration tests (49 assertions) on six PHP/WordPress combinations. Coverage includes migration across multiple 200-post batches, idempotent repeat activation, metadata removal and event deletion, recurring event registration, REST event updates, category recreation, preservation of an existing RSVP row, guest lookup while logged in as an organizer, RSVP closing at event end, and confirmation notice focus. The test bootstrap no longer exits before loading WordPress.
- **Compatibility matrix:** GitHub Actions run 50792677585 passed all six configured PHP/WordPress combinations: PHP 7.4 with WordPress 6.3 and latest, PHP 8.0 with latest, PHP 8.2 with WordPress 6.7, PHP 8.3 with latest, and PHP 8.4 with latest.
