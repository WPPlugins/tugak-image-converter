<?php
/**
 * Tugak Image Converter – language handling.
 *
 * Source strings in the code are English (text domain "tugak-image-converter"). The language is decided by the
 * WordPress locale (site/user); the "Language" select on the Settings tab can override it for this plugin only.
 * Translations live in /languages (Spanish: "usted", neutral Latin American; Slovak: vykanie).
 * A missing translation falls back to the English original.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Explicit choices of the switch (endonyms, so everyone can find their language). "auto" = the family choice, then the WordPress locale. */
function tugaimco_languages() {
    return [ 'sk' => 'Slovenčina', 'en' => 'English', 'es' => 'Español' ];
}

/** Locale files of the explicit choices. */
function tugaimco_lang_locale( $lang ) {
    $m = [ 'sk' => 'sk_SK', 'en' => 'en_US', 'es' => 'es_ES' ];
    return isset( $m[ $lang ] ) ? $m[ $lang ] : '';
}

/**
 * WordPress has no fallback between es_* variants (es_MX, es_EC, es_CO, …): every es_* uses the one Spanish file,
 * and sk_* uses the Slovak one. Applies to this plugin's text domain only.
 */
function tugaimco_mofile_map( $mofile, $domain ) {
    if ( 'tugak-image-converter' === $domain ) {
        $mofile = preg_replace( '~-es_[A-Za-z0-9]+\.mo$~', '-es_ES.mo', $mofile );
        $mofile = preg_replace( '~-sk_[A-Za-z0-9]+\.mo$~', '-sk_SK.mo', $mofile );
    }
    return $mofile;
}
add_filter( 'load_textdomain_mofile', 'tugaimco_mofile_map', 10, 2 );

/** Locale of this plugin's texts: its own choice, then the language chosen for the Tugak family, then WordPress. */
function tugaimco_locale() {
    $lang = tugaimco_settings()['lang'];
    if ( 'auto' !== $lang ) {
        return tugaimco_lang_locale( $lang );
    }
    $family = get_option( 'tugak_suite_locale', 'auto' );
    return in_array( $family, [ 'sk_SK', 'en_US', 'es_ES' ], true ) ? $family : (string) determine_locale();
}

/**
 * Keeps the file of the chosen language, also when WordPress loads this text domain by itself.
 * The embedded Suite has its own files and is left alone.
 */
function tugaimco_chosen_mofile( $mofile, $domain ) {
    if ( 'tugak-image-converter' !== $domain || false !== strpos( $mofile, '/Suite/' ) ) {
        return $mofile;
    }
    $locale = tugaimco_locale();
    $chosen = tugaimco_mofile_map( dirname( __DIR__ ) . '/languages/' . $domain . '-' . $locale . '.mo', $domain );
    // There is deliberately no file for English: the source strings stay.
    return 'en_US' === $locale || is_readable( $chosen ) ? $chosen : $mofile;
}
add_filter( 'load_textdomain_mofile', 'tugaimco_chosen_mofile', 20, 2 );

/** Loads the translations for the current setting. Cheap to call repeatedly: it reloads only when the locale changed. */
function tugaimco_load_textdomain() {
    $domain = 'tugak-image-converter';
    $locale = tugaimco_locale();
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core WordPress filter, applied the same way load_plugin_textdomain() does.
    $locale = (string) apply_filters( 'plugin_locale', $locale, $domain );
    if ( isset( $GLOBALS['tugaimco_loaded_locale'] ) && $GLOBALS['tugaimco_loaded_locale'] === $locale ) {
        return true;
    }
    $GLOBALS['tugaimco_loaded_locale'] = $locale;
    $GLOBALS['tugaimco_ui_cache']      = null;
    unload_textdomain( $domain );
    if ( '' === $locale || 'en_US' === $locale ) {
        return false; // English is the source language
    }
    return load_textdomain( $domain, dirname( __DIR__ ) . '/languages/' . $domain . '-' . $locale . '.mo' );
}
add_action( 'init', 'tugaimco_load_textdomain', 1 );

/** Interface strings in the current language. Placeholders: {n}, {a}, {b}, {c} (filled in by the script). */
function tugaimco_ui_strings() {
    tugaimco_load_textdomain(); // no-op unless the language setting or the locale changed
    if ( ! empty( $GLOBALS['tugaimco_ui_cache'] ) ) {
        return $GLOBALS['tugaimco_ui_cache'];
    }
    $GLOBALS['tugaimco_ui_cache'] = [
        'tagline' => __( 'Safe JPG/PNG to WebP conversion, database link replacement, backup and rollback.', 'tugak-image-converter' ),
        'tab_convert' => __( 'Conversion', 'tugak-image-converter' ),
        'tab_backup' => __( 'Backups', 'tugak-image-converter' ),
        'tab_settings' => __( 'Settings', 'tugak-image-converter' ),
        'tab_about' => __( 'About', 'tugak-image-converter' ),
        'tab_dups' => __( 'Duplicates', 'tugak-image-converter' ),
        'dup_title' => __( 'Find and merge duplicate images', 'tugak-image-converter' ),
        'dup_desc' => __( 'The scan compares the files in the media library byte by byte and lists identical copies, TIF files that have a WebP with the same name, and suspected duplicates. Merging keeps one image, points all links and featured images to it, and moves the other copies to the backup folder. Nothing is deleted permanently until you delete the backups.', 'tugak-image-converter' ),
        'dup_warn' => __( 'Before merging, make a full database backup (for example with your hosting or a backup plugin). Merging rewrites links in posts and pages. Undo restores the files and library entries of the removed copies, but links in posts stay on the kept image.', 'tugak-image-converter' ),
        'dup_btn_scan' => __( 'Scan for duplicates', 'tugak-image-converter' ),
        'dup_btn_merge' => __( 'Merge selected', 'tugak-image-converter' ),
        'dup_btn_undo' => __( 'Undo merges', 'tugak-image-converter' ),
        'dup_btn_purge' => __( 'Delete backups of merged copies', 'tugak-image-converter' ),
        'dup_list' => __( 'Found duplicates', 'tugak-image-converter' ),
        'dup_empty' => __( 'No scan yet. Click “Scan for duplicates”.', 'tugak-image-converter' ),
        'dup_none' => __( 'No duplicates found.', 'tugak-image-converter' ),
        'dup_k_exact' => __( 'Identical files', 'tugak-image-converter' ),
        'dup_k_exact_d' => __( 'The files are exactly the same. Selected by default.', 'tugak-image-converter' ),
        'dup_k_pair' => __( 'TIF + WebP with the same name', 'tugak-image-converter' ),
        'dup_k_pair_d' => __( 'A TIF and a WebP with the same file name. Links to the TIF are rewritten to the WebP. Check and select them yourself.', 'tugak-image-converter' ),
        'dup_k_similar' => __( 'Suspected duplicates', 'tugak-image-converter' ),
        'dup_k_similar_d' => __( 'Same name and same size in pixels, but the files differ. Check them before merging.', 'tugak-image-converter' ),
        'dup_keep' => __( 'kept', 'tugak-image-converter' ),
        'dup_remove' => __( 'to be removed', 'tugak-image-converter' ),
        'dup_frees' => __( 'Frees {s} when you delete the backups', 'tugak-image-converter' ),
        'dup_last' => __( 'Last scan: {t} ({n} images checked).', 'tugak-image-converter' ),
        'dup_merged' => __( 'Merged copies in backup: {n}.', 'tugak-image-converter' ),
        'dup_nosel' => __( 'Select at least one group.', 'tugak-image-converter' ),
        't_dmerge' => __( 'Merge duplicates', 'tugak-image-converter' ),
        'c_dmerge' => __( 'Merge the selected groups? One image of each group stays, links and featured images are pointed to it, and the other copies are moved to the backup folder. Make sure you have a database backup.', 'tugak-image-converter' ),
        't_dundo' => __( 'Undo merges', 'tugak-image-converter' ),
        'c_dundo' => __( 'Restore the files and library entries of all merged copies from the backup? Links in posts stay on the kept images.', 'tugak-image-converter' ),
        't_dpurge' => __( 'Delete backups of merged copies', 'tugak-image-converter' ),
        'c_dpurge' => __( 'Permanently delete the backed-up copies of the merged duplicates? Undoing the merges will no longer be possible.', 'tugak-image-converter' ),
        'ph_dscan' => __( 'Scanning images', 'tugak-image-converter' ),
        'ph_dplan' => __( 'Planning the merge', 'tugak-image-converter' ),
        'ph_dids' => __( 'Updating image IDs in content', 'tugak-image-converter' ),
        'ph_drefs' => __( 'Checking where image IDs are used', 'tugak-image-converter' ),
        'ph_dfiles' => __( 'Moving duplicates to the backup', 'tugak-image-converter' ),
        'ph_dundo' => __( 'Restoring merged copies', 'tugak-image-converter' ),
        'ph_dpurge' => __( 'Deleting backups of merged copies', 'tugak-image-converter' ),
        'warn_backup' => __( 'Before your first run, back up the database and original images (Backups tab). The plugin won\'t delete anything until everything is verified, but a backup is always a good safety net.', 'tugak-image-converter' ),
        'loading' => __( 'Loading status…', 'tugak-image-converter' ),
        'st_pending' => __( 'Waiting for conversion', 'tugak-image-converter' ),
        'st_free' => __( 'Free space', 'tugak-image-converter' ),
        'st_images' => __( 'images', 'tugak-image-converter' ),
        'st_nowebp' => __( 'The server does not support WebP (GD or Imagick with WebP is required). Conversion is not possible.', 'tugak-image-converter' ),
        'st_inprogress' => __( 'In progress: {n} (finish or restore from backup).', 'tugak-image-converter' ),
        'st_cleaned' => __( 'Converted and cleaned up (rollback possible): {n}.', 'tugak-image-converter' ),
        'st_kept' => __( 'Converted, originals kept in place (rollback possible): {n}.', 'tugak-image-converter' ),
        'st_kept_note' => __( 'The originals were kept in place so the site does not break. Check the site (after clearing caches), then press “Finish cleanup”. Disk space is freed only when you delete the backups.', 'tugak-image-converter' ),
        'st_legacy' => __( 'Backups from an older plugin version were found ({n}). The current rollback cannot process them, so please leave them untouched.', 'tugak-image-converter' ),
        'st_job' => __( 'An unfinished job exists ({a}, phase: {b}, {c} s ago).', 'tugak-image-converter' ),
        'card_settings' => __( 'Conversion settings', 'tugak-image-converter' ),
        'f_width' => __( 'Maximum width (px)', 'tugak-image-converter' ),
        'f_width_d' => __( '0 = do not resize.', 'tugak-image-converter' ),
        'f_height' => __( 'Maximum height (px)', 'tugak-image-converter' ),
        'f_height_d' => __( '0 = unlimited (keeps the aspect ratio).', 'tugak-image-converter' ),
        'f_quality' => __( 'WebP quality (10–100)', 'tugak-image-converter' ),
        'f_scope' => __( 'Scope', 'tugak-image-converter' ),
        'f_scope_l' => __( 'Only images attached to posts and pages', 'tugak-image-converter' ),
        'f_scope_d' => __( 'By default, the entire media library is processed, including images from themes and page builders.', 'tugak-image-converter' ),
        'f_force' => __( 'If WebP is not smaller', 'tugak-image-converter' ),
        'f_force_l' => __( 'Convert even when the WebP is not smaller than the original', 'tugak-image-converter' ),
        'f_force_d' => __( 'By default, these images are skipped and left as they are. Tick this if you want everything on your site to be WebP.', 'tugak-image-converter' ),
        'l_analyzing' => __( 'Analyzing the media library…', 'tugak-image-converter' ),
        'f_orig' => __( 'Original files', 'tugak-image-converter' ),
        'm_backup' => __( 'Move to backup right away – rollback is possible', 'tugak-image-converter' ),
        'm_keep' => __( 'Keep on disk until you confirm the cleanup – recommended; rollback is possible, space is freed only when you delete the backups', 'tugak-image-converter' ),
        'm_delete' => __( 'Delete permanently – rollback will no longer be possible', 'tugak-image-converter' ),
        'where_backup' => __( 'Where the originals backup lives', 'tugak-image-converter' ),
        'where_backup_d' => __( 'Original images are moved here when “Move to backup right away” is selected, or after “Finish cleanup”. The folder is protected (.htaccess and index.php).', 'tugak-image-converter' ),
        'where_none' => __( 'The folder will be created on the first move in:', 'tugak-image-converter' ),
        'btn_analyze' => __( 'Analyze only', 'tugak-image-converter' ),
        'btn_start' => __( 'Start optimization', 'tugak-image-converter' ),
        'btn_resume' => __( 'Resume interrupted run', 'tugak-image-converter' ),
        'btn_cancel' => __( 'Pause', 'tugak-image-converter' ),
        'btn_cancel_job' => __( 'Cancel job', 'tugak-image-converter' ),
        'm_ok' => __( 'Confirm', 'tugak-image-converter' ),
        'm_back' => __( 'Back', 'tugak-image-converter' ),
        't_start' => __( 'Start conversion', 'tugak-image-converter' ),
        't_delete' => __( 'Permanent deletion of originals', 'tugak-image-converter' ),
        't_rollback' => __( 'Roll back', 'tugak-image-converter' ),
        't_purge' => __( 'Delete backups', 'tugak-image-converter' ),
        't_finalize' => __( 'Finish cleanup', 'tugak-image-converter' ),
        't_bk' => __( 'Create backup', 'tugak-image-converter' ),
        't_bk_delete' => __( 'Delete backup', 'tugak-image-converter' ),
        't_bk_name' => __( 'Backup folder name', 'tugak-image-converter' ),
        't_job' => __( 'Unfinished job', 'tugak-image-converter' ),
        't_cancel_job' => __( 'Cancel job', 'tugak-image-converter' ),
        'c_cancel_job' => __( 'Cancel the unfinished job? Images that were already converted stay and can be rolled back. You can then start the conversion again.', 'tugak-image-converter' ),
        'c_job_exists' => __( 'An unfinished job exists. You can resume it, or cancel it and start a new one.', 'tugak-image-converter' ),
        'btn_job_resume' => __( 'Resume it', 'tugak-image-converter' ),
        'btn_job_restart' => __( 'Cancel it and start a new one', 'tugak-image-converter' ),
        'l_job_cancelled' => __( 'The job was cancelled.', 'tugak-image-converter' ),
        'btn_rollback' => __( 'Roll everything back', 'tugak-image-converter' ),
        'btn_purge' => __( 'Confirm and delete backups', 'tugak-image-converter' ),
        'btn_finalize' => __( 'Finish cleanup (move originals to backup)', 'tugak-image-converter' ),
        'preparing' => __( 'Preparing…', 'tugak-image-converter' ),
        'starting' => __( 'Starting…', 'tugak-image-converter' ),
        'card_progress' => __( 'Progress', 'tugak-image-converter' ),
        'prog_stats' => __( 'done {a}, skipped {b}, errors {c}', 'tugak-image-converter' ),
        'ph_heal' => __( 'Checking unfinished images', 'tugak-image-converter' ),
        'ph_convert' => __( 'Converting to WebP', 'tugak-image-converter' ),
        'ph_fmap' => __( 'Preparing the link map', 'tugak-image-converter' ),
        'ph_replace' => __( 'Replacing links in the database', 'tugak-image-converter' ),
        'ph_files' => __( 'Checking generated files (CSS, JS)', 'tugak-image-converter' ),
        'ph_cleanup' => __( 'Tidying original files', 'tugak-image-converter' ),
        'ph_restore' => __( 'Restoring original files', 'tugak-image-converter' ),
        'ph_cleanup_new' => __( 'Removing WebP files after rollback', 'tugak-image-converter' ),
        'ph_purge' => __( 'Deleting backups', 'tugak-image-converter' ),
        'ph_done' => __( 'Done', 'tugak-image-converter' ),
        'c_start' => __( 'Start the conversion? Original files will not be deleted until everything is verified. Have you already created a backup of your site?', 'tugak-image-converter' ),
        'c_delete' => __( 'You chose PERMANENT deletion of originals with no rollback. Type DELETE to confirm:', 'tugak-image-converter' ),
        'c_delete_word' => __( 'DELETE', 'tugak-image-converter' ),
        'c_rollback' => __( 'Restore all converted images to their original state (files and database links)?', 'tugak-image-converter' ),
        'c_purge' => __( 'Permanently delete the backups of the original images? Rollback will no longer be possible.', 'tugak-image-converter' ),
        'c_finalize' => __( 'The originals will be moved to the backup. Rollback stays possible; disk space is freed only when you delete the backups. Before that, check the site and clear caches (Divi, cache plugin, CDN). Continue?', 'tugak-image-converter' ),
        'l_analysis' => __( 'Analysis finished (nothing was changed).', 'tugak-image-converter' ),
        'l_job_started' => __( 'Job started ({a}), items: {b}.', 'tugak-image-converter' ),
        'l_resume' => __( 'Resuming the unfinished job…', 'tugak-image-converter' ),
        'l_stopping' => __( 'Stopping after the current step finishes…', 'tugak-image-converter' ),
        'l_paused' => __( 'Paused. Nothing was lost, you can resume.', 'tugak-image-converter' ),
        'l_retry' => __( 'Connection to the server failed, retrying ({a}/{b})…', 'tugak-image-converter' ),
        'l_noserver' => __( 'The server isn\'t responding right now. Progress is saved on the server—click “Resume” once things settle down.', 'tugak-image-converter' ),
        'l_startfail' => __( 'Could not start the job (server error).', 'tugak-image-converter' ),
        'unknown_err' => __( 'unknown error', 'tugak-image-converter' ),
        'unknown' => __( 'unknown', 'tugak-image-converter' ),
        'leave_warn' => __( 'Processing is currently running. Progress is saved on the server and can be resumed, though it\'s better to wait a moment.', 'tugak-image-converter' ),
        'bk_title' => __( 'Backup of original images and database', 'tugak-image-converter' ),
        'bk_desc' => __( 'The ZIP holds all original JPG/PNG images (including thumbnails). The database is never stored on the server: download it to your computer with “Download database”. Neither action changes or deletes any data.', 'tugak-image-converter' ),
        'bk_where' => __( 'Where the ZIP is stored', 'tugak-image-converter' ),
        'bk_where_d' => __( 'Files are stored in a protected folder on the server with a random name. Once you download the backup, I recommend deleting it from the server.', 'tugak-image-converter' ),
        'bk_warn' => __( 'The database file contains sensitive data (e.g. password hashes). Keep it in a safe place and do not upload it to a public folder.', 'tugak-image-converter' ),
        'bk_btn' => __( 'Create backup', 'tugak-image-converter' ),
        'bk_confirm' => __( 'Create a ZIP of the original JPG/PNG images? Estimate: ~{a} images in the media library. The backup will contain more files, because every thumbnail size and any kept originals are backed up too. The database is not included, download it separately. This may take a while.', 'tugak-image-converter' ),
        'bk_list' => __( 'Created backups', 'tugak-image-converter' ),
        'bk_empty' => __( 'No backups yet.', 'tugak-image-converter' ),
        'bk_download' => __( 'Download', 'tugak-image-converter' ),
        'bk_dl_all' => __( 'Download all parts', 'tugak-image-converter' ),
        /* translators: %s is the text value after "folder". */
        'dup_notice' => __( 'The plugin is also installed as another copy (folder: %s). Deactivate and delete the older copy so that two versions do not run at once.', 'tugak-image-converter' ),
        'bk_delete' => __( 'Delete from server', 'tugak-image-converter' ),
        'bk_delete_c' => __( 'Delete this backup from the server? The file cannot be recovered.', 'tugak-image-converter' ),
        'bk_col_date' => __( 'Date', 'tugak-image-converter' ),
        'bk_col_size' => __( 'Size', 'tugak-image-converter' ),
        'bk_col_content' => __( 'Content', 'tugak-image-converter' ),
        'bk_content' => __( '{n} images', 'tugak-image-converter' ),
        'bk_db_btn' => __( 'Download database', 'tugak-image-converter' ),
        't_bk_db' => __( 'Database backup', 'tugak-image-converter' ),
        'bk_db_confirm' => __( 'The database is sent straight to your browser as a compressed SQL file (.sql.gz); nothing is stored on the server. Keep this page open until the download finishes. If your hosting cuts off a very large download or a table stops being readable on the way, the file will not unpack: use your hosting backup in that case.', 'tugak-image-converter' ),
        'bk_content_db' => __( 'Database only', 'tugak-image-converter' ),
        'bk_hasdb' => __( 'Includes a database dump (made by an older version): download it, then delete it from the server.', 'tugak-image-converter' ),
        'dup_bk_last' => __( 'Last database backup: {t}.', 'tugak-image-converter' ),
        'dup_bk_none' => __( 'The plugin has not made any database backup yet.', 'tugak-image-converter' ),
        'dup_merge_anyway' => __( 'Merge anyway', 'tugak-image-converter' ),
        'dup_bk_first' => __( 'Download database first', 'tugak-image-converter' ),
        'bk_running' => __( 'Backup in progress…', 'tugak-image-converter' ),
        'bk_ph_list' => __( 'Finding files', 'tugak-image-converter' ),
        'bk_ph_files' => __( 'Packing images into the ZIP', 'tugak-image-converter' ),
        'bk_ph_finish' => __( 'Finalizing the ZIP', 'tugak-image-converter' ),
        'bk_done' => __( 'The backup is ready. You can download it.', 'tugak-image-converter' ),
        'bk_cancel' => __( 'Cancel backup', 'tugak-image-converter' ),
        'bk_dir_path' => __( 'Folder', 'tugak-image-converter' ),
        's_title' => __( 'Plugin settings', 'tugak-image-converter' ),
        's_lang' => __( 'Language', 'tugak-image-converter' ),
        's_theme' => __( 'Appearance', 'tugak-image-converter' ),
        's_theme_light' => __( 'Light', 'tugak-image-converter' ),
        's_theme_dark' => __( 'Dark', 'tugak-image-converter' ),
        's_theme_rose' => __( 'Rosé', 'tugak-image-converter' ),
        's_part' => __( 'Backup part size', 'tugak-image-converter' ),
        's_part_d' => __( 'The backup is split into separate ZIP files of this size. Smaller parts are easier to download if the server or firewall blocks large files.', 'tugak-image-converter' ),
        's_theme_auto' => __( 'System default', 'tugak-image-converter' ),
        's_save' => __( 'Save settings', 'tugak-image-converter' ),
        's_saved' => __( 'Saved.', 'tugak-image-converter' ),
        'log_save' => __( 'Save LOG', 'tugak-image-converter' ),
        's_int' => __( 'Work intensity', 'tugak-image-converter' ),
        's_int_gentle' => __( 'Slow', 'tugak-image-converter' ),
        's_int_standard' => __( 'Standard', 'tugak-image-converter' ),
        's_int_fast' => __( 'Fast', 'tugak-image-converter' ),
        's_int_d' => __( 'Slow: shorter steps and longer pauses, easier on the server and the site. Fast: longer steps and short pauses, finishes sooner but loads the server more.', 'tugak-image-converter' ),
        's_data' => __( 'Plugin data', 'tugak-image-converter' ),
        's_purge' => __( 'Delete the data too when uninstalling', 'tugak-image-converter' ),
        's_purge_d' => __( 'Off by default: the data stays on the server and a new installation finds it. When on, these are deleted for good: settings, backups of the original pictures, ZIP backups, the records for undoing changes and the redirects of old picture addresses.', 'tugak-image-converter' ),
        's_data_stays' => __( 'Posts, pages, media, tags, categories and users always stay.', 'tugak-image-converter' ),
        's_data_absent' => __( 'While the plugin is not active, the old addresses of pictures do not redirect.', 'tugak-image-converter' ),
        's_data_personal' => __( 'ZIP backups made by older versions can contain the whole database, including personal data and encrypted passwords. If you do not need them, delete them before you uninstall the plugin.', 'tugak-image-converter' ),
        'bk_name_change' => __( 'Change', 'tugak-image-converter' ),
        'bk_name_prompt' => __( 'Backup folder name (a-z, 0-9, hyphen; 3–24 characters). A random suffix is always appended. Empty = random default.', 'tugak-image-converter' ),
        'bk_name_locked' => __( 'The name can only be changed when no backup exists and nothing is running.', 'tugak-image-converter' ),
        'bk_name_bad' => __( 'Invalid name.', 'tugak-image-converter' ),
        's_reload' => __( 'The language will change after a page reload (a task is running now).', 'tugak-image-converter' ),
        's_err' => __( 'Settings could not be saved.', 'tugak-image-converter' ),
        'a_title' => __( 'About the plugin', 'tugak-image-converter' ),
        'a_author' => __( 'Author', 'tugak-image-converter' ),
        'a_web' => __( 'Website', 'tugak-image-converter' ),
        'a_version' => __( 'Version', 'tugak-image-converter' ),
        'a_bug' => __( 'Bug reports', 'tugak-image-converter' ),
        'bug_subject' => __( 'Bug report', 'tugak-image-converter' ),
        'bug_body_intro' => __( 'Please describe what happened and what you expected:', 'tugak-image-converter' ),
        'bug_body_env' => __( 'Environment (please keep):', 'tugak-image-converter' ),
        'kofi_title' => __( 'Support development', 'tugak-image-converter' ),
        'kofi_text' => __( 'This plugin is free. If it saved you time and you would like to support its further development, you can do so through Ko-fi. Thank you.', 'tugak-image-converter' ),
        'kofi_link' => __( 'Support the development', 'tugak-image-converter' ),
        'kofi_btn' => __( 'Support me on Ko-fi', 'tugak-image-converter' ),
        'kofi_note' => __( 'The link opens Ko-fi in a new tab. The plugin itself loads nothing from Ko-fi and sends nothing.', 'tugak-image-converter' ),
        'a_desc' => __( 'Tugak Image Converter safely converts images on your site to WebP with adjustable output quality and updates links in the database. If anything doesn\'t go as planned, the built-in rollback can undo the changes. Thank you for using the plugin. Amarantine', 'tugak-image-converter' ),
        'lang_auto' => __( 'Automatic (WordPress language)', 'tugak-image-converter' ),
    ];
    return $GLOBALS['tugaimco_ui_cache'];
}


/* ---- settings ---- */

function tugaimco_settings() {
    $s = get_option( 'tugaimco_settings', [] );
    $s = is_array( $s ) ? $s : [];
    $lang = isset( $s['lang'] ) && ( 'auto' === $s['lang'] || isset( tugaimco_languages()[ $s['lang'] ] ) ) ? $s['lang'] : 'auto';
    if ( isset( $s['theme'] ) && 'latte' === $s['theme'] ) {
        $s['theme'] = 'rose';
    }
    $theme = isset( $s['theme'] ) && in_array( $s['theme'], [ 'light', 'rose', 'dark', 'auto' ], true ) ? $s['theme'] : 'light';
    $int   = isset( $s['intensity'] ) && in_array( $s['intensity'], [ 'gentle', 'standard', 'fast' ], true ) ? $s['intensity'] : 'standard';
    $pm    = isset( $s['part_mb'] ) ? (int) $s['part_mb'] : 250;
    $pm    = in_array( $pm, [ 100, 250, 500, 1000, 2000 ], true ) ? $pm : 250;
    return [ 'lang' => $lang, 'theme' => $theme, 'intensity' => $int, 'purge' => ! empty( $s['purge'] ) ? 1 : 0, 'part_mb' => $pm ];
}

/** Intenzita práce: dĺžka kroku (s), bajty ZIP na krok, súbory na krok, pauza medzi krokmi (min. ms a násobok trvania kroku). */
function tugaimco_intensity() {
    $m = [
        'gentle'   => [ 'budget' => 1.0, 'bytes' => 16777216, 'files' => 100, 'min_ms' => 1500, 'factor' => 2.0 ],
        'standard' => [ 'budget' => 3.0, 'bytes' => 50331648, 'files' => 400, 'min_ms' => 250,  'factor' => 1.0 ],
        'fast'     => [ 'budget' => 6.0, 'bytes' => 100663296, 'files' => 800, 'min_ms' => 100, 'factor' => 0.3 ],
    ];
    $k = tugaimco_settings()['intensity'];
    return $m[ $k ];
}
