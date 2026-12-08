=== M2Labs BrokenLinks ===
Contributors: mrwicket
Tags: broken links, redirects, 404, internal links, multisite
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.4.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Scan internal content links, review HTTP results, manage redirects and monitor 404 requests in WordPress.

== Description ==

M2Labs BrokenLinks scans internal links found in post and page content and provides reports, replacement actions and a redirect/404 toolkit for WordPress and multisite.

* Link extraction from stored post_content, including Gutenberg/PageLayer markup.
* HTTP classification for reachable, redirected, broken and failed checks.
* Redirect destination reporting and suggested replacements.
* Administrator-controlled link replacement; scans do not automatically edit content.
* CSV and Excel-compatible report exports.
* Manual 301, 302 and 307 redirect management with enable/disable controls.
* Redirect hit counts, origin and last-hit information.
* 404 monitoring with hit counts, referrer and user-agent information.
* Optional automatic redirection and globally limited email alerts per site.
* Spreadsheet-formula neutralization in every CSV and Excel-compatible export.
* Validated request paths and IP addresses; bounded 404 logging and notification state.
* Detection/export of supported legacy redirect records and import as disabled copies.

Scans do not constitute a full browser crawl: dynamically generated links outside stored post/page content may be missed. Suggestions and automatic destinations require review. HTTP errors may reflect temporary network, authentication, firewall or rate-limit conditions.

Developed by M2Labs: https://ranklens.si/


= Flood protection =

404 logging accepts at most 120 writes per minute and 1000 writes per hour per site. Storage is limited to 5000 URL records per site; old records are pruned after 30 days as new URLs are logged. Recorded hit counts are therefore sampled during high traffic and may not include every request.

When email alerts are enabled, messages are attempted at least five minutes apart, at most 10 times per rolling 24-hour window per site, and at most once for the same path within that period. Failed delivery attempts consume the budget too. These limits apply across all paths and visitors, rather than one counter per URL. Quotas use bounded database-backed state; random URLs do not create a transient per path.

= Upgrading a privately distributed release =

The upgrade renames the legacy mbl_links, mbl_redirects and mbl_404_logs tables to the m2labs_brokenlinks_ prefix using one atomic database rename. The installation's WordPress base prefix is prepended to these names because scan and redirect records are shared across the multisite network and identified by blog_id. Record IDs, enabled state, redirect destinations and hit counts are preserved.

Each site's mbl_redirect_settings option is copied to m2labs_brokenlinks_redirect_settings on first access. The legacy option is retained for recovery; later changes use the new option. Existing per-URL alert transients are no longer read or created and expire normally. Old integrations using the short AJAX/action prefix must be updated to the new m2labs_brokenlinks_ names.

If both old and new tables already exist, migration stops with an administrator notice instead of overwriting either dataset. Back up and reconcile those tables before retrying. Back up the database before any upgrade.

= Server requirements =

Link scanning requires the PHP DOM extension. A scan reports an explanatory error if that extension is unavailable. A missing extension does not cause activation to fail. No external server is contacted automatically during activation.

== Installation ==

1. Back up your database before making content or redirect changes.
2. Upload and activate BrokenLinks; on multisite, network activate it.
3. Open Tools > BrokenLinks on a single site, or the BrokenLinks network menu.
4. Run a scan and review reported links and HTTP results.
5. Confirm a suggested destination before applying a replacement.
6. Add explicit redirects where the intended new URL is known and test each redirect.
7. Review 404 logs and configure optional alerts. Automatic 404 redirection is off by default.

== Privacy and Data ==

The database stores scan results, source/content URLs, managed redirects, redirect hit counts and 404 request records. 404 records include request path, referrer, user agent and a salted HMAC of the requesting IP address rather than the raw IP in that field. Hashed identifiers can still be privacy-relevant.

Exports contain recorded link or request information and should be handled appropriately. Optional alert emails include details of new 404 requests. Use Clear 404 logs when removal is required. 404 records are pruned after 30 days when new URLs are recorded, and stored URLs are capped at 5000 per site. This is traffic-triggered cleanup, not scheduled erasure. Scan results, redirect records and backups must be managed separately. Uninstall does not automatically remove stored plugin data.

== External Services ==

Link checks issue HTTP HEAD requests and, where needed, limited GET requests to checked URLs using your server's WordPress HTTP client. Redirect checks may contact destination hosts outside your site. Those hosts can receive the requested URL, your server's network address and the M2Labs BrokenLinks user-agent. Requests occur when link checks run; they are not sent to a centralized M2Labs scanner.

Optional 404 email alerts use WordPress mail delivery and the configured recipient. There is no required external subscription. The brand link opens https://ranklens.si/ when clicked.

== Frequently Asked Questions ==

= Will a scan change my content? =

No. Content replacement is a separate administrator action. Keep a database backup before applying changes.

= Are automatic 404 redirects enabled initially? =

No. Review destinations and prefer explicit redirects where possible.

= Does this scan every visible link on every page? =

No. It analyzes supported links in stored post/page content. Navigation, widgets, JavaScript and other dynamically generated output may be outside its scope.

= Does Excel export create an XLSX workbook? =

No. The Excel-compatible export uses an HTML table delivered with an .xls filename. CSV is also available.

= Does importing legacy redirects modify the old plugin? =

The supported import creates disabled copies for review. It does not edit the legacy plugin's records.

== Source Code ==

The original, human-readable JavaScript and CSS source files are included in this plugin at assets/admin.js and assets/admin.css. These files are loaded directly by WordPress. No compilation, bundling, minification or build tools are required to run or modify them. JavaScript uses the jQuery library supplied by WordPress.

== Screenshots ==

1. Broken Links dashboard with scan statistics, status filters and export options.
2. Redirect Manager for creating and managing URL redirects.
3. 404 Monitor with request statistics, referrers and user agents.
4. Redirect and 404 settings with automatic redirection and email notifications.

== Changelog ==

= 1.4.3 =
* Fixed 404 Monitor table overflow with responsive column widths and local horizontal scrolling on narrow screens.
* Improved wrapping of long URLs, referrers and user agents; added full user agent tooltip and an empty-state message.

= 1.4.2 =
* Fixed site switching calls on single-site WordPress in the scanner, redirects and legacy migration screens.


= 1.4.1 =
* Distributed readable, formatted JavaScript and CSS source files.
* Documented the included source files and build requirements.


= 1.4.0 =
* Correct dbDelta table/index formatting and verify schema installation before saving its version.
* Migrate legacy tables and per-site options to unique M2Labs BrokenLinks prefixes without discarding existing records.
* Validate and sanitize request paths and client IP addresses before logging or notifications.
* Neutralize spreadsheet-formula cells in all CSV and Excel-compatible exports.
* Add atomic per-site alert quotas and bounded recent-path state, plus 404 write quotas and storage controls.
* Centralize nonce/capability validation on all 17 sensitive handlers; enforce record ownership and current-network scope.
* Explain missing PHP DOM support and escape suggestion attributes in the admin interface.


= 1.3.9 =
* Restricted Multisite scan, link replacement, redirect management and exports to authorized sites.
* Used WordPress safe HTTP requests for link checks and redirects.

= 1.3.8 =
* Added Tested up to 7.1 from the site owner's latest-stable test environment confirmation.
* Aligned Text Domain with the M2Labs directory slug.

= 1.3.7 =
* Added complete directory-format documentation: description, installation, FAQ, privacy and external-service details.
* Aligned license, minimum platform requirements and release metadata.
* Preserved existing data identifiers, functionality and transparent M2Labs branding.

= 1.3.6 =
* Previous privately distributed M2Labs release.

== Upgrade Notice ==

= 1.4.0 =
Security and activation fixes for directory review. Back up before upgrading; legacy records and settings are migrated to the new prefix. Review the new 404 logging and notification limits.


= 1.3.7 =
Documentation and metadata update. Existing settings and data identifiers are retained. Verify functionality on staging before production use.
