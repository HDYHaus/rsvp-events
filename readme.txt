=== RSVP Events ===
Contributors: rsvp-events
Tags: events, calendar, rsvp, registration, recurring
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.3.19
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Create theme-aware event listings and calendars, recurring event series, and RSVP forms on regular WordPress posts.

== Description ==

RSVP Events creates the Events category automatically and assigns posts with event dates to it. It provides reusable block patterns, a grid/list switcher, a month calendar with event summaries, optional per-event RSVP forms and contact fields, recurrence, capacity controls, email confirmations, calendar downloads, and manual RSVP/payment status management.

== Installation ==

1. Upload the `rsvp-events` folder to `/wp-content/plugins/`.
2. Activate RSVP Events from the Plugins page.
3. Create a regular post, add its event details in the Event sidebar, then publish it.
4. Insert an RSVP Events pattern or block, or use `[rsvp_events view="calendar"]`, `[rsvp_events view="grid"]`, or `[rsvp_events view="list"]` in a page.

Recurring events create a separate WordPress post for each occurrence. Occurrences are grouped under their series in the Posts list. A series continues for twelve months by default unless a repeat-until date is set.

== Privacy ==

Only fields enabled for an event are collected. RSVP name, email, telephone, guest count, account ID and RSVP/payment status are stored in the site's WordPress database. Site owners are responsible for explaining their data practices and handling retention requests. RSVP email is sent through the site's configured WordPress mail transport when an address is provided.

== Troubleshooting ==

When both `WP_DEBUG` and `WP_DEBUG_LOG` are enabled, RSVP Events writes handled date conversion, recurring event creation, RSVP database write, and email delivery failures to the WordPress debug log (usually `wp-content/debug.log`). Entries include the event ID and relevant error details, but do not include guest names, email addresses, telephone numbers, or submitted RSVP fields. WordPress also records uncaught PHP errors when debug logging is enabled. Disable debug logging after troubleshooting on a live site.

== Deployment backup and restore ==

Before updating RSVP Events on a live site, create a host-level full backup that includes the complete WordPress database and the `wp-content` files. Verify that the backup job completed and that both the database and files are included. RSVP records are stored in the site's database table named with the WordPress table prefix followed by `rsvpe_rsvps`; include it in any selective database backup.

To restore, use the host's documented restore process to restore the database and files from the same backup point, then verify the site URL and database connection before allowing visitors back in. Confirm RSVP Events is active, open an event with existing RSVPs, and check that event details and RSVP records are present. Submit and update a disposable RSVP on a staging or development copy, confirm expected notification behavior, and download the event calendar file. Rehearse restoration on a disposable staging copy; never run a restore against production as a test.

See `docs/release-readiness.md` for compatibility and end-to-end verification steps.

== Changelog ==

= 0.3.19 =
* Fire `rsvpe_rsvp_created` after a new RSVP row is successfully inserted, exposing only the public event slug and initial status to integrations.

= 0.3.18 =
* Track event post IDs so admin listings and category recovery avoid slow post-meta queries.
* Backfill existing event IDs in bounded batches and keep the registry synchronized as event metadata changes.
* Keep guest RSVPs separate from the logged-in organizer's RSVP and use a 303 confirmation redirect.
* Close RSVP forms when an event ends and reject late submissions.

= 0.3.16 =
* Close RSVP forms after the event ends and reject late submissions.
* Restore existing event posts to the Events category when it is recreated.

= 0.3.15 =
* Scroll and move keyboard focus to the RSVP status message after submission.

= 0.3.14 =
* Improve timezone selector layout and sizing on event detail pages, including small screens.

= 0.3.13 =
* Use the selected timezone when converting event times.

= 0.3.12 =
* Keep the timezone selector visible and let visitors choose any timezone supported by their browser.
* Default event times to the visitor's device timezone while retaining the event timezone as an explicit option.

= 0.3.11 =
* Let visitors switch public event times between the WordPress site timezone and their browser's local timezone.

= 0.3.10 =
* Show the WordPress site timezone and event-date UTC offset beside event times on public listings, event details, calendar summaries, and RSVP confirmation emails.

= 0.3.9 =
* Prevent recursive excerpt generation from appending event details repeatedly on event pages.

= 0.3.8 =
* Update the tested WordPress version to 7.2.
* Add an explicit Plugin Check sanitization note for event email templates.

= 0.3.7 =
* Make RSVP confirmation email subjects and messages editable globally and per event, with placeholders and actual line breaks.
* Use a prefilled Google Calendar template link in confirmation emails.
* Keep event detail date and time text in the theme's normal text color.

= 0.3.6 =
* Add WordPress integration tests and a PHP/WordPress compatibility workflow.
* Document backup, restore, and release verification steps.

= 0.3.5 =
* Open event RSVPs in a focused admin view with a Back to events link that restores the current filters and page.
* Link event titles to the front end, add an edit action, and show the readable post status label.

= 0.3.4 =
* Add opt-in, privacy-safe logging for handled date, database, and email failures.
* Keep required RSVP markers inline and fix calendar modal action-link hover contrast.

= 0.3.3 =
* Fix public event pages after adding Google Calendar details.

= 0.3.2 =
* Add searchable, upcoming/past event filters and pagination to the RSVP admin event list.
* Keep the selected event's RSVP records visible while filtering and paging through event results.
* Add a prefilled Google Calendar event link and retain an ICS download fallback.
* Correct the confirmed RSVP notice so it does not point to a nonexistent calendar link below.

= 0.3.1 =
* Replace recurring event and event archive meta queries with category-scoped metadata filtering.
* Cache custom RSVP table reads and prepare table identifiers with WordPress's identifier placeholder.
* Use WordPress nonce verification for RSVP submission and sanitize event settings before field validation.
* Generate recurring occurrences from the original series master so titles do not accumulate occurrence dates or duplicate-looking entries.
* Keep monthly occurrences anchored to the original day, including at month ends.
* Add RSVP Events as a top-level admin menu, add a Plugins page Settings link, and identify HDY Haus as the linked author.

= 0.3.0 =
* Fix the RSVP admin event selector and status-update redirect so the page loads without a conflicting post type query.
* Move event and RSVP settings into a dedicated Event editor sidebar with advanced RSVP field controls.
* Add reusable event listing, month calendar, and single-event patterns; support theme-aware grid/list displays and calendar summaries.
* Let site owners disable RSVPs per event and configure which contact fields are shown and required.
* Improve recurrence administration and iframe editor styling.
* Add plugin license metadata, translator context, and RFC-aware calendar output annotations.

= 0.2.9 =
* Limit the RSVP enabled default to its integer meta field so saved event metadata continues loading in the editor.

= 0.2.8 =
* Keep RSVPs enabled by default for existing and new events, including in the editor sidebar.

= 0.2.7 =
* Allow site owners to disable RSVPs per event while preserving the event details and calendar link.
* Add site-wide RSVP field defaults and per-event overrides for showing and requiring name, email, and telephone.
* Validate submissions against each event's configured fields and avoid storing values for hidden fields.

= 0.2.6 =
* Prevent automatic event details from duplicating an inserted details and RSVP block.
* Load event display styles inside the block editor content iframe.

= 0.2.5 =
* Load event styles in the block editor iframe for a styled calendar and listing preview.

= 0.2.4 =
* Capitalize the full Grid and List Switcher label in the block editor.

= 0.2.3 =
* Simplify event displays to one theme-aware Cards style and capitalize the Grid and List labels.

= 0.2.2 =
* Prevent recursive save hooks when changes are applied to future series occurrences.

= 0.2.1 =
* Improve iframe editor compatibility and event block controls.

= 0.2.0 =
* Add event editor sidebar, reusable block patterns, and an event details block.
* Add grid/list controls and accessible event summary dialogs in the month calendar.
* Group recurring posts in admin and protect series generation from recursive save hooks.

= 0.1.0 =
* Initial release.
