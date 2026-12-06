=== CD Creative Form to Sheets ===
Contributors: cdcreative
Donate link: https://cdcreative.net
Tags: gravity-forms, google-sheets, forms, registration, sync
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send Gravity Forms entries to Google Sheets. Per-form workbooks or one shared sheet with a tab per form. Optional dedupe, status light, push button.

== Description ==

CD Creative Form to Sheets connects Gravity Forms to Google Sheets using a Google Cloud service account (no Zapier, no per-row fee).

= Features =

* Live write on form submit
* Optional 5 or 10 minute backup sync (plus a real server cron on quiet sites)
* One spreadsheet per form, or all forms into one workbook with a tab per form
* Optional Name + Email dedupe (latest wins). Entry IDs are never written twice
* Green / red / idle status indicator and a Push now button
* Email the WordPress admin (or a custom address) when a sync fails
* Admin notice popup after a failure
* First-time “add missing rows” and “clear tab + resync”
* Plugin-owned tab only; other tabs are left alone

= Requirements =

* WordPress 6.0+
* PHP 7.4+
* Gravity Forms (not included)
* A Google account / Workspace and a service account JSON key
* openssl PHP extension (standard on most hosts)

= Author =

CD Creative, CD Creative — https://cdcreative.net
Development assistance: Grok (xAI)

= Disclaimer =

Provided AS IS. No warranty. Use at your own risk. You must follow applicable law for any personal data you collect. See DISCLAIMER.txt in the plugin folder.

== Installation ==

1. Upload the `cdc-form-to-sheets` folder to `/wp-content/plugins/`.
2. Activate the plugin.
3. Follow SETUP-GOOGLE.md (also summarized on the settings page).
4. WP Admin → Form to Sheets → paste the JSON key → map forms → Push now.

== Frequently Asked Questions ==

= Does this include Gravity Forms? =

No. Buy Gravity Forms from rocketgenius.

= Why is there no Sign in with Google button? =

This version uses a service account so it can run from cron without a person staying logged in. You share each sheet with the robot email as Editor.

= Will it mix two events on one tab? =

Only if you point two forms at the same spreadsheet AND the same tab. Use per-form mode, or shared mode with different tab names.

= Can I sell or modify this? =

Yes under GPL-2.0-or-later. Recipients keep the same license. No warranty travels with the copy.

== Changelog ==

= 1.0.0 =
* First public CD Creative build
* Optional dedupe checkbox
* Shared workbook / per-form destination modes
* Status indicator and Push now
* Failure email + admin notice
* Generic branding (not client-specific)
