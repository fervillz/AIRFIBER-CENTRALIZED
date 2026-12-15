<?php
/**
 * Import existing Vendo 2026 "Original" amounts into WordPress.
 * This is a sheet-origin collection record, NOT an ESP reset authorization.
 * Never copies router counter values from a later date into historical imports.
 */
defined('ABSPATH') || exit;

function afcn_vendo_import_table() {
    global $wpdb;
    return $wpdb->prefix . 'afcn_vendo_sheet_imports';
}
function afcn_vendo_import_install() {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = afcn_vendo_import_table();
    $charset = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $table (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        spreadsheet_id varchar(128) NOT NULL,
        sheet_tab varchar(80) NOT NULL,
        sheet_row int(10) unsigned NOT NULL,
        vendo_number smallint(5) unsigned NOT NULL,
        owner varchar(250) NOT NULL,
        amount_cents bigint(20) unsigned NOT NULL,
        imported_at datetime NOT NULL,
        imported_by bigint(20) unsigned NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY sheet_source (spreadsheet_id(60),sheet_tab(60),sheet_row),
        KEY vendo_number (vendo_number),
        KEY imported_at (imported_at)
    ) $charset;");
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
        return new WP_Error('afcn_import_install', 'Could not create VENDO Google import table.');
    }
    return true;
}

/** Resolve a unique Vendo number from the local owner directory, case insensitive. */
function afcn_vendo_import_owners() {
    $path = AFC_PATH . 'data/vendo-owners.txt';
    if (!is_readable($path)) return new WP_Error('afcn_owner_dir', 'VENDO owner directory missing.');
    $owners = array();
    foreach ((array) file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $p = explode('|', $line, 3);
        if (count($p) !== 3 || !ctype_digit(trim($p[0]))) continue;
        $owner = trim($p[2]);
        if ('' === $owner || '---' === $owner) continue;
        $key = strtolower(preg_replace('/\s+/u', ' ', $owner));
        if (!isset($owners[$key])) $owners[$key] = array();
        $owners[$key][] = (int) $p[0];
    }
    return $owners;
}
function afcn_vendo_import_rows($tab) {
    $id = afcn_vendo_sheet_id();
    if ('' === $id) return new WP_Error('afcn_import_connection', 'Connect the Vendo 2026 spreadsheet in Quick Entry first.');
    $meta = afcn_vendo_sheet_api('GET', $id, '', null, array('fields'=>'properties.title,sheets.properties.title'));
    if (is_wp_error($meta)) return $meta;
    if (($meta['properties']['title'] ?? '') !== 'Vendo 2026') return new WP_Error('afcn_import_workbook', 'Not the expected Vendo 2026 workbook.');
    $titles = array_map(function($x){return $x['properties']['title'] ?? '';}, $meta['sheets'] ?? array());
    if (!in_array($tab, $titles, true) || !preg_match('~^\d{1,2}/\d{1,2}/\d{2}$~D', $tab)) {
        return new WP_Error('afcn_import_tab', 'Select a valid collection-date tab.');
    }
    $prefix = "'" . str_replace("'", "''", $tab) . "'!";
    $cells = afcn_vendo_sheet_values($id, $prefix . 'A1:B1500');
    if (is_wp_error($cells)) return $cells;
    if (trim((string) ($cells[0][1] ?? '')) !== 'Original') {
        return new WP_Error('afcn_import_header', 'Google column B header must be Original.');
    }
    $mapping = afcn_vendo_import_owners();
    if (is_wp_error($mapping)) return $mapping;
    $items = array(); $skipped = array('blank'=>0,'unmatched'=>0,'ambiguous'=>0,'invalid'=>0);
    $uniqueSheetNames = array();
    foreach ($cells as $index => $values) {
        if ($index === 0) continue;
        $name = trim((string) ($values[0] ?? ''));
        $value = $values[1] ?? null;
        if ($value === null || $value === '') { $skipped['blank']++; continue; }
        if (!is_numeric($value) || (float) $value < 0 || (float) $value > 999999999 ||
            round((float) $value, 2) != (float) $value) {
            $skipped['invalid']++; continue;
        }
        $key = strtolower(preg_replace('/\s+/u',' ', $name));
        if (!isset($mapping[$key])) { $skipped['unmatched']++; continue; }
        if (count($mapping[$key]) !== 1) { $skipped['ambiguous']++; continue; }
        if (!isset($uniqueSheetNames[$key])) $uniqueSheetNames[$key] = 0;
        $uniqueSheetNames[$key]++;
        $items[] = array(
            'sheet_row'=>$index + 1,'vendo_number'=>$mapping[$key][0],
            'owner'=>$name,'owner_key'=>$key,
            'amount_cents'=>(int) round((float) $value * 100)
        );
    }
    $filtered = array();
    foreach ($items as $entry) {
        if ($uniqueSheetNames[$entry['owner_key']] !== 1) { $skipped['ambiguous']++; continue; }
        unset($entry['owner_key']);
        $filtered[] = $entry;
    }
    return array('sheet_id'=>$id,'tab'=>$tab,'items'=>$filtered,'skipped'=>$skipped);
}

/**
 * Sheet-import records preserve their own source and date; they do not create
 * fabricated MikroTik/ESP readings and cannot be used to request an ESP reset.
 */
add_action('wp_ajax_afcn_vendo_sheet_import', function() {
    if (!current_user_can('manage_options')) wp_send_json_error(array('message'=>'Access denied.'),403);
    check_ajax_referer('afc_vendo_sales','nonce');
    $op = isset($_POST['operation']) && is_scalar($_POST['operation'])
        ? sanitize_key(wp_unslash($_POST['operation'])) : 'preview';
    $tab = isset($_POST['tab']) && is_scalar($_POST['tab'])
        ? trim((string)wp_unslash($_POST['tab'])) : '';
    if (!in_array($op,array('preview','import'),true)) wp_send_json_error(array('message'=>'Invalid import operation.'),400);
    $found = afcn_vendo_import_rows($tab);
    if (is_wp_error($found)) wp_send_json_error(array('message'=>$found->get_error_message()),409);
    $setup = afcn_vendo_import_install();
    if (is_wp_error($setup)) wp_send_json_error(array('message'=>$setup->get_error_message()),500);
    global $wpdb;
    $table=afcn_vendo_import_table();
    $new = array(); $same = 0; $conflicts=array();
    foreach ($found['items'] as $item) {
        $old=$wpdb->get_row($wpdb->prepare(
            "SELECT id,vendo_number,amount_cents,owner FROM $table WHERE spreadsheet_id=%s AND sheet_tab=%s AND sheet_row=%d",
            $found['sheet_id'],$tab,$item['sheet_row']),ARRAY_A);
        if ($old) {
            if ((int)$old['vendo_number']===$item['vendo_number'] &&
                (int)$old['amount_cents']===$item['amount_cents']) $same++;
            else $conflicts[]=array('row'=>$item['sheet_row'],'owner'=>$item['owner'],'existing_cents'=>(int)$old['amount_cents'],'sheet_cents'=>$item['amount_cents']);
            continue;
        }
        $new[]=$item;
    }
    if ('preview'===$op) wp_send_json_success(array(
        'tab'=>$tab,'found'=>count($found['items']),'new'=>count($new),
        'already_imported'=>$same,'conflicts'=>$conflicts,'skipped'=>$found['skipped'],
        'examples'=>array_slice($new,0,8)
    ));
    $imported=0;$errors=array();
    foreach ($new as $item) {
        $ok=$wpdb->insert($table,array(
            'spreadsheet_id'=>$found['sheet_id'],'sheet_tab'=>$tab,
            'sheet_row'=>$item['sheet_row'],'vendo_number'=>$item['vendo_number'],
            'owner'=>$item['owner'],'amount_cents'=>$item['amount_cents'],
            'imported_at'=>current_time('mysql'),'imported_by'=>get_current_user_id()
        ),array('%s','%s','%d','%d','%s','%d','%s','%d'));
        if ($ok) $imported++;
        else $errors[]=array('row'=>$item['sheet_row'],'owner'=>$item['owner']);
    }
    wp_send_json_success(array(
        'imported'=>$imported,'already_imported'=>$same,'conflicts'=>$conflicts,
        'errors'=>$errors,'skipped'=>$found['skipped'],
        'note'=>'Imported into the WordPress VENDO Sheet Imports table. ESP counters were not reset.'
    ));
});
