=== JCORE Siirto ===
Contributors: jcodigital
Tags: jcore
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.8.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Migrate a WordPress site to another installation: themes, plugins, media, files and database, using only administrator accounts.

== Description ==

Move a WordPress site to another installation using only administrator accounts on both sites: no FTP, SSH, hosting panel or database access needed.

Install the plugin on both sites. On the site you are moving from, create a migration key under **Tools → Site migration → Send this site**. On the site you are moving to, paste it under **Receive a site here**, choose what to copy, and confirm.

= Features =

* **Themes, plugins, must-use plugins, media and other wp-content files**, plus static files in the site root such as robots.txt.
* **Composer packages in the site root** (the `vendor` folder), for themes that load Timber or other packages from there. Off by default.
* **The database**, with addresses and server paths rewritten for the new site, including inside serialized and JSON data. Different table prefixes are handled.
* **See what you are copying**: the source is scanned first, and you can untick individual plugins, themes or uploads folders. A progress bar shows how much is left and roughly how long it will take.
* **Fast transfers**: files are read several at a time and sized to the connection, and text files are compressed.
* **Migrate again in minutes**: files this site already has with the same size and modification time, such as those from an earlier migration of the same site, are not downloaded again.
* **Nothing changes until you confirm.** Everything is copied aside first; replacing the site takes a moment.
* **Roll back** until you clean up: replaced files and tables are kept.
* **Works on hosts with short time limits**: the copy runs in small steps and pauses if you close the page.
* **Secure by design**: short-lived, single-use keys that need your password to create; signed and encrypted transfers; HTTPS required; executable files in the media library skipped by default; an activity log and an email when a key is used.
* **Automatic updates** – through the J&Co Digital update service.

Multisite networks are not supported.

= External services =

The plugin checks for updates against `https://update.jcore.fi`, operated by J&Co Digital Oy. It sends the plugin slug and the installed version, and the site URL as the request's origin. No visitor or content data is involved.

The migration itself connects only the two sites you choose: the target site sends signed requests to the source site's address taken from the migration key. No data passes through J&Co Digital or any other third party.

= Source code =

The readable source of the built assets is published at https://github.com/JCO-Digital/jcore-siirto.

== Installation ==

1. Upload the `jcore-siirto` folder to `/wp-content/plugins/`, or install the zip from the Plugins screen.
2. Activate the plugin on both the source and the target site.
3. Go to Tools → Site migration.

== Changelog ==

= 0.8.0 (2026-12-12) =

* Feature: record PHP fatal errors during a step and carry on with less load
* Fix: retry a table whose step was cut off right after creating it
* Fix: free each response's leftovers so steps don't run out of memory

= 0.7.1 (2026-12-11) =

* Fix: keep the selection screen fast with hundreds of thousands of files

= 0.7.0 (2026-12-10) =

* Feature: read files several requests at a time

= 0.6.0 (2026-12-10) =

* Feature: target - reuse files the site already has instead of downloading them again

= 0.5.2 (2026-12-10) =

* Fix: target - finalize sites with many top-level entries without timing out

= 0.5.1 (2026-12-10) =

* Fix: database - page through tables with binary primary keys correctly

= 0.5.0 (2026-12-10) =

* Feature: target - continue a stopped migration with a new key, retry when offline
* Fix: target - repair a half-copied file instead of stopping when resuming

= 0.4.0 (2026-12-10) =

* Feature: transfer - encrypt with AES-256-GCM when sodium is missing, size reads to the connection
* Feature: target - offer the previous migration's choices when repeating a migration
* Fix: plugin-check - declare tested up to WordPress 7.2
* Fix: target - drop server-specific table options when recreating tables

= 0.3.2 (2026-11-16) =

* Fix: target - report progress every few seconds while copying

= v0.3.1 (2026-11-13) =

* Fix: plugin-check - declare Tested up to only in readme.txt
* Fix: target - detect own keys by ID instead of home URL

= v0.3.0 (2026-10-30) =

* Feature: files - scan the source, choose folders, show progress and copy faster
* Feature: files - optionally migrate Composer packages from the site root

= v0.2.1 (2026-10-30) =

* Fix: plugin-check - document reviewed direct-query warnings
* CI: github - update actions to Node 24 versions

= v0.2.0 (2026-10-30) =

* Feature: migrate a site between installations with admin accounts only
* Fix: plugin-check - allow writing staging deny rules in wp-content
* CI: github - remove unused distribution repository configuration
