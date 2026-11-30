# RSVP Events release readiness

## Backup and restore rehearsal

1. On the hosting control panel, create a full backup of the site database and files immediately before deployment. The file backup must include `wp-content/plugins/rsvp-events`; the database backup must include the prefixed `rsvpe_rsvps` table.
2. Confirm the hosting panel reports the backup as complete and record its timestamp and restore point in the release record. Do not proceed if either the database or files are missing.
3. Rehearse restoration on a disposable staging copy using the host's restore workflow. Check the site URL, admin login, RSVP Events activation, an existing event, and existing RSVP rows. Submit and update a disposable RSVP, and verify the event listing and ICS download.
4. Keep the known-good backup available through the rollout and the agreed observation period. If post-deployment checks fail, put the site into maintenance mode, restore the matching database and files backup together, and verify the site before reopening it.

Backup and restore controls are host-specific. Record the control-panel location and verify an actual restore rehearsal for each production host; this document does not claim a backup was created or restored.

## Compatibility coverage

The automated WordPress integration suite runs against WordPress 6.3 and the latest WordPress release on PHP 7.4, plus latest WordPress on PHP 8.4. The release operator must confirm that production WordPress/PHP versions match tested environments before rollout.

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
