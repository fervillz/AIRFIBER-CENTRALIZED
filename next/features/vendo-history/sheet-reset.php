<?php
defined('ABSPATH') || exit;

function afcn_reset_plan($tab) {
    $id = afcn_vendo_sheet_id();
    if (!$id || !preg_match('~^\d{1,2}/\d{1,2}/\d{2}$~D', $tab)) {
        return new WP_Error('tab', 'Connect Vendo 2026 and enter the collection tab (M/D/YY).');
    }
    $rows = afcn_vendo_sheet_values($id, "'$tab'!A1:B1500");
    if (is_wp_error($rows)) return $rows;
    if (trim($rows[0][1] ?? '') !== 'Original') return new WP_Error('header', 'Expected Original in B1.');
    $mac = afcn_vendo_sheet_values($id, "'VENDO MAC'!A1:B1500");
    if (is_wp_error($mac)) return $mac;
    $directory = afcn_vendo_import_owners();
    if (is_wp_error($directory)) return $directory;
    $key = static function($name) { return strtolower(preg_replace('/\s+/u', '', $name)); };
    $local = $map = $devices = $issues = [];
    foreach ($directory as $name => $numbers) {
        foreach ($numbers as $n) $local[$key($name)][$n] = true;
    }
    foreach ($mac as $row) {
        $num = trim((string)($row[1] ?? ''));
        if (preg_match('/^[1-9]\d{0,2}$/D', $num)) $map[$key($row[0] ?? '')][(int)$num] = true;
    }
    // Historical owner labels are evidence of completion only, never new reset authority.
    global $wpdb;
    $prefix = substr(afcn_reset_day_key($tab,0),0,-1);
    $history = [];
    $keys = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s",
        $wpdb->esc_like($prefix).'%'));
    foreach ($keys as $option) {
        $audit = get_option($option);
        if (($audit['status'] ?? '') !== 'verified') continue;
        foreach ($audit['owners'] ?? [] as $owner) $history[$key($owner)] = (int)substr($option,strlen($prefix));
    }
    $entries = [];
    $counts = array_count_values(array_map(static function($row) use ($key) {
        return $key($row[0] ?? '');
    },$rows));
    foreach ($rows as $i => $row) {
        $name = trim((string)($row[0] ?? ''));
        $amount = $row[1] ?? null;
        if ($name && ($amount === null || $amount === '')) {
            $k = $key($name);
            $ids = array_keys($map[$k] ?? $local[$k] ?? []);
            if (count($ids) === 1 && $counts[$k] === 1 && (!isset($local[$k]) || isset($local[$k][$ids[0]]))) {
                $entries[] = ['number'=>$ids[0],'owner'=>$name,'row'=>$i+1];
            }
            continue;
        }
        if (!$i || !$name || !is_numeric($amount) || $amount <= 0 || is_numeric($name)
            || preg_match('/^(total\b|original total|cash$|pacoins$|coins\b|shopee$)/i', $name)) continue;
        $k = $key($name);
        $ids = array_keys($map[$k] ?? $local[$k] ?? []);
        $n = count($ids) === 1 ? $ids[0] : null;
        $prior = $history[$k] ?? null;
        if ($prior) $n = $prior;
        $host = $n ? afcn_juanfi_host($n) : '';
        if (!$host || $host === '10.3.23.251' || (!$prior && isset($local[$k]) && !isset($local[$k][$n]))) {
            $issues[] = $name . ' · ' . (!$ids ? 'No match' : 'Check mapping #' . implode('/', $ids));
            continue;
        }
        if (!isset($devices[$host])) $devices[$host] = ['number'=>$n, 'host'=>$host, 'rows'=>[]];
        $devices[$host]['rows'][] = ['row'=>$i+1, 'owner'=>$name, 'amount'=>$amount,
            'source'=>$prior ? 'Reset history' : (isset($map[$k]) ? 'VENDO MAC' : 'Directory')];
    }
    foreach ($devices as $host => &$item) {
        $item['signature'] = hash_hmac('sha256', wp_json_encode([$id,$tab,$item,get_current_user_id()]), wp_salt());
        $audit = get_option(afcn_reset_day_key($tab,$item['number']), []);
        $item['status'] = !$audit ? 'ready' : (in_array($audit['status'] ?? '', ['verified','complete'],true) ? 'verified' : 'review');
        if (!$audit && in_array('Reset history',array_column($item['rows'],'source'),true)) $item['status']='review';
        if ($audit) $item['before'] = $audit['before'] ?? null;
    }
    $by_number = array_count_values(array_column($entries,'number'));
    $entries = array_values(array_filter($entries,static function($entry) use ($devices,$by_number){
        $n = $entry['number'];
        $host = afcn_juanfi_host($n);
        return $by_number[$n] === 1 && $host && $host !== '10.3.23.251' && !isset($devices[$host]);
    }));
    return ['entries'=>$entries,'tab'=>$tab,'devices'=>$devices, 'issues'=>$issues];
}

function afcn_reset_from_sheet($tab, $item) {
    $n = $item['number'];
    $key = afcn_reset_day_key($tab,$n);
    $a = afcn_juanfi_sales_read($n,true);
    if (is_wp_error($a)) return $a;
    $b = afcn_juanfi_sales_read($n,true);
    if ($a !== $b) return new WP_Error('changed','Reading changed or unavailable. No reset sent.');
    $record = ['status'=>'started','before'=>$a,'user'=>get_current_user_id(),'time'=>current_time('mysql'),
        'sheet'=>afcn_vendo_sheet_id(),'tab'=>$tab,'device'=>$item];
    if (!afcn_claim_reset($key,$record)) return new WP_Error('locked','Already attempted. Refresh preview.');
    foreach (['current'=>'coinCount','total'=>'lifeTimeCount'] as $field=>$type) {
        if (!$b[$field]) continue;
        afcn_vendo_reset_command($item['host'],$type);
        $b = afcn_juanfi_sales_read($n,true);
        if (is_wp_error($b) || $b['current'] || ($b['total'] && $b['total'] !== $a['total'])) break;
    }
    $record['after'] = is_wp_error($b) ? null : $b;
    $record['status'] = is_array($b) && !$b['current'] && !$b['total'] ? 'verified' : 'review';
    update_option($key,$record,false);
    return ['status'=>$record['status'],'before'=>$a,'after'=>$record['after']];
}

function afcn_sheet_reset_ajax() {
    if (!current_user_can('manage_options')) wp_send_json_error(['message'=>'Access denied.'],403);
    check_ajax_referer('afc_vendo_sales','nonce');
    $tab = sanitize_text_field(wp_unslash($_POST['tab'] ?? ''));
    if ($tab === '' && ($_POST['operation'] ?? '') === 'preview') {
        $id = afcn_vendo_sheet_id();
        if (!$id) wp_send_json_error(['message'=>'Connect Vendo 2026 first.'],409);
        $meta = afcn_vendo_sheet_api('GET',$id,'',null,['fields'=>'sheets.properties.title']);
        if (is_wp_error($meta)) wp_send_json_error(['message'=>$meta->get_error_message()],409);
        $tab = afcn_vendo_sheet_tab($meta,wp_date('Y-m-d',null,new DateTimeZone('Asia/Manila')));
        if (is_wp_error($tab)) wp_send_json_error(['message'=>$tab->get_error_message()],409);
    }
    $plan = afcn_reset_plan($tab);
    if (is_wp_error($plan)) wp_send_json_error(['message'=>$plan->get_error_message()],409);
    if (($_POST['operation'] ?? '') === 'preview') wp_send_json_success($plan);
    if (($_POST['operation'] ?? '') === 'reset_both') {
        foreach ($plan['devices'] as $item) {
            if ($item['status'] !== 'ready' || !hash_equals($item['signature'],(string)($_POST['signature'] ?? ''))) continue;
            $result = afcn_reset_from_sheet($tab,$item);
            if (is_wp_error($result)) wp_send_json_error(['message'=>$result->get_error_message()],409);
            wp_send_json_success($result);
        }
    }
    wp_send_json_error(['message'=>'Selection changed or already processed. Refresh preview.'],409);
}
