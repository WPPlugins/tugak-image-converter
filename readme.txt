=== Tugak Image Converter ===
Contributors: amarantine04
Donate link: https://ko-fi.com/E5E82AYNUK
Tags: webp, image optimization, duplicate images, media library, backup
Requires at least: 6.4
Tested up to: 7.2
Stable tag: 2.8.2
Requires PHP: 8.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Convert JPG and PNG images to WebP and clean up duplicate uploads—with automatic database link updates, full backups, and one-click rollback.

== Description ==

Facing a huge media library that's slowing down your site, and worried about losing files during cleanup? I ran into that exact wall during a site migration a few months ago, so I wrote this plugin to convert images to WebP and merge duplicates with a proper safety net. Hope it saves you some time! — Amarantine

1. **WebP Conversion:** Converts JPG and PNG images to WebP and updates all image links across your database.
2. **Duplicate Cleanup:** Finds identical uploads or TIF/WebP pairs with the same name, keeps one main file, rewrites all links and attachment IDs to point to it, and safely moves the extra copies to a backup folder.

Nothing is permanently deleted until you explicitly confirm it in a separate step. If anything looks off on your site, you can roll back the changes.

**Plugin tabs at a glance**

- **Conversion** – Configure dimensions, quality, and safety options, run **Analyze only**, **Start optimization**, **Finish cleanup**, **Roll everything back**, or **Delete backups**.
- **Duplicates** – Run **Scan for duplicates**, review found groups, **Merge selected**, **Undo merges**, or **Delete backups of merged copies**.
- **Backups** – Generate a ZIP archive of your original JPG/PNG files (split into manageable parts), and **download the database** as a compressed SQL file straight to your computer.
- **Settings** – Choose the interface language, color theme, server load throttling, ZIP part size, and cleanup behavior on uninstall.
- **About** – Plugin info, bug report e-mail, and the support link.

**How WebP conversion works**

- **Complete conversion:** Converts JPG and PNG files from your media library to WebP, including all generated thumbnail sizes, while preserving PNG transparency and photo EXIF orientation.
- **One place for generated files:** WebP files are written to `uploads/tugak-image-converter/webp/`, in the same year and month folders as the originals. Nothing new is written beside your original images.
- **Safe database updates:** Replaces old image URLs in post content, excerpts, custom fields, options, categories, comments, user fields, and the tables of other plugins (except logs, statistics and caches) with the new WebP paths. Serialized data and JSON are updated safely without breaking data structures.
- **Safety first (no broken images):** By default, your original JPG and PNG files stay right where they are after conversion. You can inspect your site first, and only move the originals to a backup folder once you press **Finish cleanup**. Before moving anything, the plugin also scans generated CSS, JS, and JSON files (including Divi and Elementor caches) so no stray links are left behind.
- **Shared files are respected:** If another media library entry uses the same file (translation plugins do this), the original stays in place until that entry is converted too.
- **Deleting an image deletes it completely:** When you permanently delete a converted image from the media library, its original is removed as well, whether it was kept in place or moved to the backup.
- **Full rollback:** Originals are stored safely in a backup folder. You can download them as a ZIP archive or restore everything with one click.
- **Built for real-world hosting:** Runs in small server-side batches while the plugin page is open. Progress is saved on the server: closing the page pauses the job, and you can resume it later. A busy shared server simply slows the pace rather than crashing the process.
- **Dry-run analysis:** "Analyze only" scans your library without changing a single file—showing total image counts, missing files, estimated space savings, and a breakdown of all files in your uploads folder by extension.
- **Clear results:** Displays exact space saved in both MB and percentage once finished.

**How duplicate cleanup works**

- **Read-only scan:** Compares every image in your media library byte by byte (caching file hashes between scans) and builds a report without modifying anything.
- **Three clear categories:**
  - **Identical files** – Exact byte-for-byte matches. Pre-selected for you by default.
  - **TIF + WebP with the same name** – Pairs a TIF (or TIFF) attachment with a WebP file sharing the same base name (ignoring suffixes like `-2` or `-scaled`, provided the aspect ratio matches). Keeps the WebP and rewrites all links from the TIF to it.
  - **Suspected duplicates** – Files with matching names and pixel dimensions but different byte signatures (such as the same photo saved twice at different compression levels). Left unchecked for your manual review.
- **Smart file selection:** For identical files, the plugin keeps the attachment with the lowest ID whose filename lacks `-1` or `-2` suffixes. For TIF + WebP pairs, the WebP is always kept. One copy from every group always remains untouched.
- **Deep link and ID replacement:** Rewrites all URLs (full size, thumbnails, `-scaled`) and attachment IDs across featured images, `wp-image-123` classes, Gutenberg blocks (image, cover, media-text, file, audio, video, gallery), `[gallery ids="…"]` shortcodes, WooCommerce product galleries and category images, the site icon, the logo and image widgets. Extra copies—including unused ones—are moved to the backup folder and removed from the media library.
- **Reversible merges:** **Undo merges** restores backed-up files and media library entries with their original IDs. Post links remain pointed to the kept image so nothing breaks; if you need to revert post content to its exact prior state, restore your database backup.
- **Copies still in use stay:** Before a copy is removed, the plugin looks for its ID in posts, custom fields, term and user fields and options. If something it does not rewrite (a page builder or a custom field, for example) still uses the copy, the copy stays in the media library and the log says where.
- **Built-in guardrails:** The plugin won't let you merge duplicates while a conversion is still running, stops immediately if a target file is missing on disk, and never deletes a copy if a database row couldn't be updated safely. Before you merge, it checks when you last downloaded the database and offers to download it right before proceeding.
- **Note on external caches:** Links cached inside third-party page builders or CDNs aren't modified directly—simply clear your site and CDN caches after merging and check your pages.

**Languages and appearance**

The interface automatically matches your WordPress language (English, Slovak, and Spanish are included, covering all regional Spanish locales such as `es_MX` or `es_EC`). You can also override the language just for this plugin in Settings. Includes three color themes—Light, Rosé, and Dark—plus a "System default" option.

**Free and independent**

Tugak Image Converter is completely free, with no accounts, tracking, or locked features. If it helped tidy up your media library and saved you a few hours of work, you can support its ongoing development with a coffee on Ko-fi.

== Installation ==

1. In your WordPress dashboard, go to **Plugins → Add New**, search for "Tugak Image Converter", and click **Install Now**—or upload the plugin ZIP via **Plugins → Add New → Upload Plugin**.
2. Activate the plugin. **Tugak Image Converter** will appear in your admin menu.
3. Make a site backup first, open the plugin, adjust your width and quality preferences, run **Analyze only** to preview the savings, and click **Start optimization**.

If you previously installed an older copy (in a `tugak_image_converter` folder with underscores), the plugin will display a notice. Simply deactivate and delete the older copy—your settings are stored in the database and will stay intact.

== Frequently Asked Questions ==

= How do I clean up duplicate uploads? =

Head over to the **Duplicates** tab, download the database from the Backups tab, and click **Scan for duplicates**. Identical files are pre-selected for you, and you can review any TIF/WebP pairs or suspected duplicates before hitting **Merge selected**. Once you clear your site cache and check that everything looks good, you can safely delete the backed-up copies.

= I converted my TIF files to WebP by hand and uploaded them to the media library. Can the plugin point my posts to the WebP files? =

Yes. Make sure the WebP files share the same filename as your TIFs, run a scan, and merge the **TIF + WebP with the same name** groups. All links pointing to the TIFs across your posts and pages will be updated to the WebP files, and the heavy TIFs will be moved to the backup folder.

= Which image formats are converted? =

JPG and PNG images in your media library. Files where the resulting WebP wouldn't actually be smaller are skipped automatically (unless you enable the option to convert them anyway). Images wider or taller than 16,383 px are also skipped due to a hard limit of the WebP format itself.

= What does my server need? =

PHP with either the GD or Imagick extension (with WebP support enabled), enough free disk space for the new WebP files next to your originals (a conversion does not start with less than 100 MB free and pauses when space runs out), and an administrator account.

= Can I undo the conversion? =

Yes, anytime—as long as you haven't deleted the backup of your originals. Just click **Roll everything back** in the plugin, and your media library will return to its previous state.

= What happens to my backups if I uninstall the plugin? =

They stay, together with the settings, the records for undoing changes and the redirects of old picture addresses. After installing the plugin again you can still roll back the conversion or undo merges. Only unfinished jobs and unfinished backups are always deleted. If you turn on "Delete the data too when uninstalling" in Settings, all of it is deleted for good. Converted WebP images are part of your media library and are never removed.

ZIP backups made by older versions can contain the whole database, including personal data and encrypted passwords. If you do not need them, delete them before you uninstall the plugin. The redirects of old addresses work only while the plugin is active.

The redirects from old image addresses to the WebP files are made by the plugin, so they end when it is deactivated or removed. Links inside your site already point to the WebP files; only external links and search results with the old addresses would stop working.

= Does the plugin connect to any external server? =

No. Your images and data stay strictly on your own server, and the plugin loads no images, scripts, fonts or styles from other sites. It only contains ordinary links, which open when you click them: Ko-fi (the support link on the About tab and on the Plugins screen) and amarantine.dev (the author's website, on the About tab). With two or more Tugak plugins active, the shared Tugak Suite overview also links to amarantine.dev for the other plugins of the family, and to WordPress.org for those published there. The **Bug reports** link opens your own e-mail program.

= Is a copy of my database stored on the server? =

No. **Download database** sends a compressed SQL file directly to your browser and writes nothing on the server. A ZIP backup holds your images and a small manifest; archives made before 2.7.0 also contain a database dump, and the Backups tab marks those.

= Are the backup folders protected? =

The backup and export folders have random names and an `.htaccess` file that blocks direct access on Apache and LiteSpeed. nginx ignores `.htaccess`; there the files are protected by their random names only, so download backups and delete them from the server. They contain images, never the database.

= Why is the ZIP backup split into parts? =

Many shared hosts time out or block downloads of very large single files. Splitting backups into parts prevents failed downloads. The default part size is 250 MB, and you can adjust it to 100 MB, 250 MB, 500 MB, 1 GB, or 2 GB in Settings.

= Which WordPress and PHP versions have been tested? =

Tested on WordPress 7.2 and PHP 8.2. Requires WordPress 6.4 or newer and PHP 8.1 or newer.

== Disclaimer ==

This plugin is free software distributed under the GPLv2 or later, WITHOUT ANY WARRANTY, without even the implied warranty of merchantability or fitness for a particular purpose. You install and use it entirely at your own risk.

Before installing or updating, make a full backup of your files and database, check that you can restore it and test on a staging site first.

To the maximum extent permitted by law, Amarantine is not liable for any damage, including loss of data, downtime, lost profits, lost revenue or lost search ranking. No SEO, speed, traffic or revenue results are promised or guaranteed. Nothing here excludes liability or rights that the law does not allow to be excluded.

Terms of use: https://amarantine.dev/en/plugins/terms/

== Changelog ==

= 2.8.2 =
- Fix: "Roll everything back" could lose an original when another image had been uploaded under the same file name after the conversion. Both images are now kept and the log names the file.
- Fix: originals moved to the backup by an interrupted step are returned by a rollback.
- Fix: when merging duplicates, a copy used in a field such as country_flag or stock_photo is recognized as used and stays in the library.
- Deleting the merge backups also deletes the backed-up originals of copies that had been converted before.

= 2.8.1 =
- Fix: a database download is never passed off as complete when a table cannot be read. All tables are checked first; if one fails, a message names it and no file is sent. If a table fails during the download, the file does not unpack.
- The database can be downloaded only when the server supports gzip (PHP extension zlib).

= 2.8.0 =
- Deleting the plugin now keeps its settings and redirects of old picture addresses; a new installation finds them. The choice about backups keeps its value and now covers all data of the plugin.
- The Tugak Suite window Uninstall says whether the data stays or goes.

= 2.7.5 =
- Fix: before the originals are deleted, the plugin also finds links written in another way (encoded characters, spaces and brackets in the file name) and keeps such files.
- Fix: deleting a second copy of the plugin no longer deletes the data of the copy that stays.
- Fix: in the Tugak Suite overview, Uninstall is offered for deactivated plugins only. WordPress refused it for an active one.

= 2.7.4 =
- Fix: with the language set to Automatic, the administration follows the language chosen in Tugak Suite.
- The Tugak Suite overview lists Tugak Speed and Tugak Debug Log and keeps the language chosen for the family.

= 2.7.3 =
- Fix: merging duplicates also updates WooCommerce product galleries and category images, the site icon, the logo, image widgets and older gallery blocks.
- Fix: a duplicate that something else still uses by its ID (page builder, custom field, plugin setting) is no longer removed; the log says where it is used.
- Fix: an original file used by another media library entry is no longer moved or deleted.
- Fix: permanently deleting a converted image also removes its original, in the uploads folder and in the backup.
- Fix: links in category descriptions, comments, user fields and tables of other plugins are updated too; links that cannot be updated safely keep the originals in place.
- Fix: links with accented letters in page builder data are recognised.
- Fix: rollback no longer deletes a WebP file that something still links to; the log says where.
- Fix: one unreadable folder no longer stops the check of generated files.
- Fix: numbered photos (`wedding-1`, `wedding-2`) are no longer offered as one group of duplicates.
- Fix: an interrupted merge can be finished or undone without losing a file, and an undo that failed can be repeated.
- Fix: removing the plugin without deleting the backups keeps the records needed to undo merges; removing it with the backups leaves no records behind.
- Fix: when the address of the uploads folder does not allow recognising links, the conversion refuses to start instead of stopping halfway.
- Fix: the texts now say correctly when disk space is freed: not when the originals are moved to the backup, but when you delete the backups.
- Change: the Tugak menu and its overview come from the part shared by all Tugak plugins.
- Readme: corrected what happens when the browser is closed during a job, and listed every link to an outside site.

= 2.7.2 =
- Database download: the dump is read from one consistent snapshot, so a busy site cannot make it skip or duplicate rows.
- Database download: the plugin's own records (settings, backup and export folders, the list of ZIP backups) are part of the dump again, so a restore no longer leaves the plugin unable to find its backups.
- Database download: a row whose primary key is 0 is no longer left out.
- Leftover database dumps of older versions are removed in both folder layouts, and the cleanup is retried when a file cannot be deleted.
- Data migration from versions up to 2.6.1 requires the distinctive keys of a real old installation, so unrelated `tgi_` settings of another plugin are left alone.

= 2.7.1 =
- Tested with WordPress 7.2. No change to the plugin's behaviour.

= 2.7.0 =
- WebP files are now generated in `uploads/tugak-image-converter/webp/`, no longer beside the originals. Images converted earlier stay where they are.
- The database is no longer stored on the server: **Download database** sends it straight to your browser. ZIP backups contain images only; unfinished database exports left by older versions are deleted.
- Data migration from versions up to 2.6.1 touches only this plugin's own entries and only when such an installation is found.
- A second copy of the plugin in another folder no longer causes a fatal error.
- Fix: originals moved to the backup folder are included in the ZIP backup again.

= 2.6.5 =
* Added a Disclaimer section to the readme with a link to the terms of use. No code changes apart from the version number.

= 2.6.4 =
- Fix: the language chosen in the settings is used even when it differs from the WordPress language.

= 2.6.3 =
- Backups and exports are now stored in `uploads/tugak-image-converter/` (existing folders are moved automatically on update).
- Moving a file to a backup never overwrites an existing file; every merged duplicate gets its own backup folder.

= 2.6.2 =
- All names (functions, classes, options, post meta, AJAX actions, script handles) now use the distinctive prefix `tugaimco_`. Existing settings, job state and backup records are renamed automatically on the first load after the update, so rollback keeps working.
- The plugin no longer hides admin notices of other plugins or themes.
- The Ko-fi support button is drawn by the plugin itself; no image is loaded from another server.
- On the plugin's own screen only the admin notices of other plugins and themes are hidden; WordPress notices (updates, security, site health) stay visible.
- The menu icon and the plugin icon no longer carry embedded metadata.
- Old image addresses are redirected (301) to the new WebP files when the originals were moved to the backup or deleted, so existing links, search results and bookmarks keep working. The redirect code is loaded on the public site only after the plugin has removed old files, and it acts only on requests that would otherwise end in a 404.

= 2.6.1 =
- Family menu merge: the plugin now joins the shared "Tugak" parent menu instead of creating its own top-level entry.
- With two or more Tugak plugins active, the top-level item is renamed to "Tugak Suite" and all family plugins sit under it; alone, the entry keeps the plugin's own name and opens the plugin's page directly.
- The family overview screen can be rendered by any Tugak plugin and lists all active family plugins, this one included.

= 2.6.0 =
- New **Duplicates** tab: read-only scan for identical files, TIF + WebP pairs with the same name and suspected duplicates.
- Merge: one image stays, links (file, all sizes) and attachment IDs (featured image, `wp-image-N`, block ids, gallery) are rewritten, the other copies, including unused ones, go to the backup folder and leave the media library.
- **Undo merges** restores the files and library entries; **Delete backups of merged copies** is a separate step.
- New **Create database backup only** button on the Backups tab. The merge window shows the time of the last backup and offers to create one first.
- The **About** button now sits apart on the right side of the menu.

= 2.5.9 =
- The interface language now follows the WordPress language (site or user). The language switch on the Settings tab stays: choose "Automatic" to follow WordPress, or pick Slovak, English or Spanish for this plugin only. Source texts are English with the text domain `tugak-image-converter`; translations are in the `languages` folder (Slovak, Spanish; every Spanish locale such as es_MX or es_EC uses the one Spanish file). A missing translation shows the English original.
- "Analyze" now also counts every file in the media folder by extension (for example 23 webp, 43 jpg, 12 tif, 34 txt) with the total, the files without an extension and how many are thumbnail sizes. It only reads; the plugin's own backup folders and symbolic links are not counted, and a time limit gives a partial result with a notice.

= 2.5.1 =
- The backup confirmation now says what the estimate counts (images in the media library) and that the backup contains more files, because every thumbnail size and any kept originals are included.

= 2.5.0 =
- Safer default: after a conversion the original files stay in place. A new **Finish cleanup** button moves them to the backup once you have checked the site (rollback stays possible). The old behavior is still available as "Move to backup right away".
- Before the originals are moved, generated CSS, JS and JSON files (uploads folder and Divi's et-cache) are checked for links to the old images; if any are found the originals are not moved and the files are named in the log.
- "Delete backups" no longer touches originals that were kept in place.
- The final message and the status box now say clearly that disk space is freed only after **Finish cleanup**.

= 2.4.3 =
- Server load no longer stops a run. On busy shared hosting the plugin only slows down and says so once in the log.
- New "Cancel job" button: an unfinished job can no longer block starting a new one. The old "Cancel" button is now called "Pause", which is what it did.
- Confirmation windows now use the plugin's own design (all color themes, usable with the keyboard) instead of the browser's.

= 2.4.2 =
- The About tab has a "Bug reports" e-mail link with the plugin, WordPress and PHP versions pre-filled.
- The support button is now the official Ko-fi button (blue for Light and Rosé, purple for Dark). Its image is loaded from Ko-fi when the About tab is opened; no scripts are loaded.

= 2.4.1 =
- The support button was restyled for every color theme.

= 2.4.0 =
- The support button is now a plain styled link (no image, no scripts).
- Minimum requirements raised to PHP 8.1 and WordPress 6.4.

= 2.3.9 =
- The menu icon sits lower so it lines up with the other menu items.
- Added the GPL license declaration and the WordPress.org readme.
- Reworded the support text.

= 2.3.8 =
- Added a support card (Ko-fi) to the About tab and a link on the Plugins screen. No third-party scripts are loaded.
- Revised the Slovak, English and Spanish texts.

= 2.3.7 =
- New single-color admin menu icon that follows the admin color scheme.

= 2.3.6 =
- The plugin folder is now `tugak-image-converter`; an update replaces the existing copy.
- Notice when a second copy of the plugin is installed.

= 2.3.5 =
- Fixed "WebP output is invalid" for indexed (palette) PNG images.
- Images over 16,383 px on a side are skipped with an explanation instead of failing.
- "Download all parts" button for split backups.

= 2.0 - 2.3.4 =
- Rewritten engine with server-side steps, verification pass and rollback, ZIP backups in parts, analysis mode, languages and color themes.

== Upgrade Notice ==

= 2.8.2 =
Fix: a rollback could lose an original when another image had been uploaded under the same file name after the conversion.

= 2.8.1 =
Fix: a database download is never passed off as complete when a table cannot be read.

= 2.8.0 =
Deleting the plugin now keeps its settings and redirects of old picture addresses; a new installation finds them. The choice about backups keeps its value and now covers all data of the plugin.

= 2.7.5 =
Fix: before the originals are deleted, the plugin also finds links written in another way (encoded characters, spaces and brackets in the file name) and keeps such files.

= 2.7.4 =
Fix: with the language set to Automatic, the administration follows the language chosen in Tugak Suite.

= 2.7.3 =
Safer merging and rollback: more kinds of links are updated, shared files and copies still in use are kept, and an interrupted merge can be finished or undone.

= 2.7.2 =
Safer database download (one snapshot, own records included) and a stricter check before renaming old data.

= 2.7.0 =
WebP files are now created in the plugin's own uploads folder, and the database is downloaded instead of being stored on the server.
