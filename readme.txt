=== CodingBunny Database Cleaner ===
Contributors: codingbunny
Tags: database, clean, optimize, performance, schedule
Requires at least: 6.2
Requires PHP: 8.2
Tested up to: 7.1
Stable tag: 1.4.6
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Keep your WordPress database fast and clean by removing orphaned data left behind by plugins, themes, and WordPress core.

== Description ==

CodingBunny Database Cleaner is a WordPress plugin that helps you analyze, filter, and safely remove unnecessary data from your database. It can identify orphaned options, leftover post meta, unused comments, transients, and other types of residual data, giving you a clear overview of what is stored in your database and allowing you to clean it when needed.

The plugin attempts to detect the likely origin of database entries — such as plugin, theme, or WordPress core — so you can review data with additional context before performing any deletion.

### Why use CodingBunny Database Cleaner?

* View database contents with detected origin information
* Remove unnecessary data with safety checks in place
* Improve database performance and reduce overhead
* Schedule automated cleanup tasks
* Contribute corrections when origin detection is inaccurate

#### Features

**Tables**
* Optimize, repair, and convert tables to InnoDB
* Delete unused tables
* Detect table sources

**Options**
* Delete unused options
* Manage and optimize autoloaded options

**Posts**
* Delete posts, revisions, auto drafts, and trashed posts
* Scheduled cleanup support

**Post Meta**
* Remove orphaned and unused post meta
* Scheduled cleanup support

**Comments**
* Delete spam, trashed, orphaned comments, pingbacks, and trackbacks
* Scheduled cleanup support

**Comment Meta**
* Remove orphaned and unused comment meta
* Scheduled cleanup support

**User Meta**
* Remove orphaned and unused user meta
* Scheduled cleanup support

**Term Meta**
* Remove orphaned and unused term meta
* Scheduled cleanup support

**Term Relationships**
* Remove unused term relationships
* Scheduled cleanup support

**Post Types**
* Remove unused post types

**Transients**
* Delete expired and unused transients
* Scheduled cleanup support

**Cron Jobs**
* Remove unused scheduled cron jobs
* Scheduled cleanup support

**Action Scheduler**
* Delete completed, failed, and canceled actions
* Scheduled cleanup support

**oEmbed Cache**
* Remove oEmbed caches (all or expired only)
* Scheduled cleanup support

**Full Database Cleanup**
* Run a complete database cleanup in a single operation

**General Tools**
* Multisite support (per-site or network-wide cleanup)
* Filtering, searching, and sorting across all modules
* Paginated results for large datasets
* Safety confirmations and nonce protection for all actions
* Option to contribute detection corrections

== Learn More ==

For additional information about WordPress database optimization and maintenance practices, you can refer to the following resource:

[supporthost.com](https://supporthost.com/it/ottimizzare-database-wordpress/)

== Video Guide ==

A video overview of WordPress database cleanup and optimization techniques is available here:

[youtube https://www.youtube.com/watch?v=ZX-eS5Glchs]


== Installation ==

= 1. Via WordPress dashboard =
* Go to Plugins → Add New
* Search for "codingbunny-database-cleaner"
* Click Install Now and then Activate

= 2. Via upload =
* Download the plugin ZIP file
* Go to Plugins → Add New → Upload Plugin
* Select the ZIP file and install it
* Activate the plugin

= 3. Via FTP =
* Extract the plugin archive
* Upload the folder to /wp-content/plugins/
* Activate it from the Plugins menu

= After activation =
Go to Tools → DB Cleaner in your WordPress dashboard

== Frequently Asked Questions ==

= Is this plugin safe? =
All cleanup actions require administrator permissions and are protected by nonces and confirmation prompts. It is still recommended to back up your database before performing any cleanup.

= Can deleted data be recovered? =
No. Deleted data cannot be automatically restored. Always create a backup before cleanup operations.

= Does it support Multisite? =
Yes. You can clean individual subsites or the entire network.

= How does detection work? =
The plugin matches database entries against known patterns to identify their likely origin (plugin, theme, or core). Users can submit corrections to improve accuracy.

= Is it suitable for large databases? =
Yes. Results are paginated and optimized for performance. For very large databases, incremental cleanup is recommended.

= What are the system requirements? =
PHP 8.2 or later.

== Changelog ==

= 1.4.6 – 12/02/2026 =
* Improved: added recognition for additional plugins

= 1.4.5 – 09/02/2026 =
* Improved: added recognition for additional plugins

= 1.4.4 – 08/31/2026 =
* Improved: added recognition for additional plugins

= 1.4.3 – 08/26/2026 =
* Fix: Corrected the recognition of Crocoblock plugins

= 1.4.2 – 08/19/2026 =
* Improved: added recognition for additional plugins
* Improved: compatibility with WordPress 7.1

= 1.4.1 – 07/29/2026 =
* Improved: added recognition for additional plugins

= 1.4.0 – 07/27/2026 =
* Improved: added recognition for additional plugins
* Improved: improved Prefix Scanner

= 1.3.1 – 07/21/2026 =
* Improvement: The Prefix Finder recognition system has been redesigned and renamed Prefix Scanner. Thanks to a direct connection to the WordPress repository APIs, it is no longer necessary to use artificial intelligence to identify database elements.
* Improvement: Added recognition for additional plugins
* Fix: Corrected the recognition of certain plugins

= 1.3.0 – 07/20/2026 =
* New: added Prefix Finder for local or AI-based recognition of database elements
* Improved: added recognition for additional plugins

= 1.2.4 – 07/17/2026 =
* Improved: added recognition for additional plugins

= 1.2.3 – 07/07/2026 =
* Improved: added recognition for additional plugins

= 1.2.2 – 07/04/2026 =
* Improved: expanded plugin recognition database

= 1.2.1 – 06/28/2026 =
* Improved: updated plugin detection rules
* Fixed: corrected WP Accessibility / WP Armour option mapping
* Fixed: corrected Bricks prefix associations

= 1.2.0 – 06/18/2026 =
* New: added summary messages for improved UX

= 1.1.2 – 06/14/2026 =
* Improved: expanded plugin recognition patterns
* Improved: improved builder pattern detection

= 1.1.1 – 06/11/2026 =
* Improved: added UI indicators for clickable elements
* Improved: improved color contrast for readability
* Improved: enhanced plugin recognition system
* Fixed: corrected Wordfence to 301 Redirects table association

= 1.1.0 – 06/10/2026 =
* New: added Unknown Match form

= 1.0.1 – 06/09/2026 =
* Improved: expanded plugin detection dataset
* Improved: moved WooCommerce-dependent patterns to separate file

= 1.0.0 – 06/07/2026 =
* Initial release