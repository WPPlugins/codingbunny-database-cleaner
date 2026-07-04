=== CodingBunny Database Cleaner ===
Contributors: codingbunny
Tags: database, clean, optimize, performance, schedule
Requires at least: 6.2
Requires PHP: 8.2
Tested up to: 7.0
Stable tag: 1.2.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Keep your WordPress database fast and lean by finding and removing orphaned data left behind by plugins, themes, and WordPress itself.

== Description ==

CodingBunny Database Cleaner is a straightforward yet powerful WordPress plugin that helps you analyze, filter, and safely remove unnecessary data from your database. Whether it's orphaned options, leftover post meta, unused comments, transients, or more, the plugin gives you a clear picture of what's in your database and lets you clean it up with confidence.

The plugin automatically detects the likely origin of each database entry — plugin, theme, or WordPress core — so you always know what you're dealing with before you delete anything.

### Why use CodingBunny Database Cleaner?

* See what's really in your database: get a clear overview of all entries, with auto-detected source.
* Clean safely: every action is protected by nonces, role checks, and confirmation prompts. No accidental deletions.
* Improve performance: a leaner database means faster queries, smaller backups, and a snappier site.
* Automate cleaning: schedule automatic cleanups for greater peace of mind.
* Help the community: if the plugin misidentifies the owner of a database entry, you can contribute a correction to help everyone.

#### Features

**Tables**
* Optimize, repair, and convert tables to InnoDB
* Delete unused tables
* Table source detection

**Options**
* Delete unused options
* Manage and optimize autoloaded options

**Posts**
* Delete posts, revisions, auto drafts, trash
* Set up scheduled automatic cleanup

**Post Meta**
* Delete unused and orphaned post meta entries
* Set up scheduled auto clean

**Comments**
* Delete spam, trashed, and orphaned comments, pingbacks and trackbacks
* Set up scheduled auto clean

**Comment Meta**
* Delete unused and orphaned comment meta
* Set up scheduled auto clean

**User Meta**
* Delete unused and orphaned user meta
* Set up scheduled auto clean

**Term Meta**
* Delete unused and orphaned term meta
* Set up scheduled auto clean

**Term Relationship**
* Delete unused and orphaned term relationships
* Set up scheduled auto clean

**Post Types**
* Delete unused post types

**Transients**
* Delete unused and expired transients
* Set up scheduled auto clean

**Cron Jobs**
* Delete unused cron jobs
* Set up scheduled auto clean

**Action Scheduler**
* Delete completed, failed, and canceled actions
* Set up scheduled auto clean

**oEmbed Caches**
* Delete all oEmbed caches or only expired ones
* Set up scheduled auto clean

**Full Database Cleanup**
* Clean your entire database in a single action

**General Tools**
* Multisite support: clean individual subsites or the entire network
* Detailed filtering, searching, and sorting in every module
* Paginated results for efficient handling of large databases
* Safety confirmations and nonce verification on every action
* Contribute ownership corrections to help the community

== Installation ==

= 1. Via WordPress dashboard =
* Go to **Plugins → Add New**.
* Search for "codingbunny-database-cleaner".
* Click **Install Now**, then **Activate**.

= 2. Via upload =
* Download the plugin ZIP from the WordPress plugin directory.
* Go to **Plugins → Add New → Upload Plugin**.
* Select the ZIP file and click **Install Now**, then **Activate**.

= 3. Via FTP =
* Download and unzip the plugin.
* Upload the `codingbunny-database-cleaner` folder to `/wp-content/plugins/`.
* Activate it from the **Plugins** screen in your WordPress dashboard.

= Where is the plugin? =
After activation, go to **Tools → DB Cleaner** in your WordPress dashboard.

== Frequently Asked Questions ==

= Is this plugin safe to use? =
Yes. All cleanup actions require administrator privileges and are protected by nonces and confirmation prompts. That said, always back up your database before running any cleanup — this is essential, not optional.

= Can I undo a deletion? =
No. Once data is deleted, it cannot be automatically restored. Please take a full database backup before performing any cleanup operations.

= Does it work with Multisite? =
Yes. The plugin is fully compatible with WordPress Multisite. You can choose to clean individual subsites rather than the entire network.

= How does origin detection work? =
The plugin checks table names, option names, and meta keys against a built-in detection database to identify which plugin or theme likely created each entry. If it gets something wrong, you can submit a correction to help improve detection for everyone.

= Does it work on large databases? =
Yes. Results are paginated and queries are optimized for performance. On very large databases, we recommend running cleanups in smaller batches.

= What PHP version is required? =
PHP 8.2 or later.

== Changelog ==

= 1.2.2 – 07/04/2026 =
* Improved: new recognizable plugins have been added.

= 1.2.1 – 06/28/2026 =
* Improved: new recognizable plugins have been added.
* Fix: the association of a plugin options from WP Accessibility to WP Armour has been corrected.
* Fix: the association of Bricks prefixes has been corrected.

= 1.2.0 – 06/18/2026 =
* New: added summary messages for a better user experience.

= 1.1.2 – 06/14/2026 =
* Improved: new recognizable plugins have been added.
* Improved: builders pattern have been added.

= 1.1.1 – 06/11/2026 =
* Improved: added an icon to make clickable elements easily recognizable.
* Improved: some colors have been adjusted to improve data readability.
* Improved: the overall plugin recognition system has been improved.
* Fix: the association of a plugin table from Wordfence to 301 Redirects has been corrected.

= 1.1.0 – 06/10/2026 =
* New: added Unknown Match form.

= 1.0.1 – 06/09/2026 =
* Improved: new recognizable plugins have been added.
* Improved: moved the plugins that require WooCommerce to the woocommerce.php patterns file.

= 1.0.0 – 06/07/2026 =
* New: Initial Release