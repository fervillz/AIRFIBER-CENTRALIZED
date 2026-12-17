<?php
defined('ABSPATH') || exit;

// The workbook owns edits. Keep a non-autoloaded snapshot per workbook for local searches.
function afcn_directory_option() {
    return 'afcn_directory_' . md5(afcn_vendo_sheet_id());
}
function afcn_directory_key($text) {
    return strtolower(preg_replace('/\s+/u', '', trim((string)$text)));
}
function afcn_directory_parse($values) {
    if (array_slice($values[0] ?? [],0,3) !== ['Owner','Vendo #','Location']
        || strpos($values[0][3] ?? '', 'Aliases') !== 0 || ($values[0][4] ?? '') !== 'Notes') {
        return new WP_Error('directory_header','Check the VENDO Directory header in A1:E1.');
    }
    $rows = $map = $numbers = [];
    foreach ($values as $i=>$cells) {
        if (!$i) continue;
        $fields = array_map('trim',array_pad(array_slice($cells,0,5),5,''));
        if (implode('',$fields)==='') continue;
        [$owner,$raw,$location,$aliases,$notes] = $fields;
        $n = preg_match('/^(0|[1-9]\d{0,2})$/D',$raw) ? (int)$raw : null;
        $rows[$i+1] = compact('owner','raw','location','aliases','notes');
        $rows[$i+1]['number'] = $n;
        if ($n !== null) $numbers[$n][] = $i+1;
    }
    foreach ($rows as $line=>&$r) {
        $n = $r['number'];
        $r['issue'] = $n===null ? 'Check number' : (count($numbers[$n])>1 ? 'Duplicate number' : ($r['owner']==='' ? 'Owner needed' : ''));
        if ($r['issue']) continue;
        foreach (array_merge([$r['owner']],explode('|',$r['aliases'])) as $label) {
            $key = afcn_directory_key($label);
            if ($key !== '') $map[$key][$n]=$n;
        }
    }
    unset($r);
    foreach ($map as $label=>$ids) {
        $map[$label]=array_values($ids);
        if (count($ids)>1) foreach ($ids as $id) $rows[$numbers[$id][0]]['issue']='Shared name or alias';
    }
    return ['rows'=>$rows,'map'=>$map,'version'=>hash('sha256',wp_json_encode($values)),'next'=>count($values)+1];
}
function afcn_directory_refresh() {
    $id=afcn_vendo_sheet_id();
    if (!$id) return new WP_Error('directory_id','Connect Vendo 2026 first.');
    $values=afcn_vendo_sheet_values($id,"'VENDO Directory'!A:E");
    if (is_wp_error($values)) return $values;
    $data=afcn_directory_parse($values);
    if (is_wp_error($data)) return $data;
    $option=afcn_directory_option();
    if ((get_option($option,[])['version'] ?? '') !== $data['version']) {
        update_option($option,$data,false);
        if ((get_option($option,[])['version'] ?? '') !== $data['version']) return new WP_Error('cache','Directory cache failed. Refresh to check the sheet.');
    }
    if (!wp_next_scheduled('afcn_directory_poll')) wp_schedule_event(time()+300,'afcn_vendo_five_minutes','afcn_directory_poll');
    return $data;
}
function afcn_directory_search_rows($data) {
    $out=[];
    foreach ($data['rows'] as $r) {
        if ($r['number']===null || $r['issue']==='Duplicate number') continue;
        $out[]=array_intersect_key($r,array_flip(['number','owner','location','aliases']));
    }
    return $out;
}
function afcn_directory_save($post) {
    global $wpdb;
    $lock=afcn_directory_option();
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,2)',$lock))) return new WP_Error('busy','Directory busy. Refresh and try again.');
    try {
        $data=afcn_directory_refresh();
        if (is_wp_error($data)) return $data;
        if (($post['version'] ?? '')!==$data['version']) return new WP_Error('changed','Directory changed. Refresh before editing.');
        $line=absint($post['line'] ?? 0);
        if ($line && !isset($data['rows'][$line])) return new WP_Error('line','Invalid directory row.');
        $line=$line ?: $data['next'];
        $fields=[];
        foreach (['owner','raw','location','aliases','notes'] as $key) {
            $v=sanitize_text_field($post[$key] ?? '');
            if (strlen($v)>500) return new WP_Error('length','Field too long.');
            $fields[]=$v;
        }
        if ($fields[0]==='' || !preg_match('/^(0|[1-9]\d{0,2})$/D',$fields[1])) return new WP_Error('missing','Enter an owner and a number from 0 to 999.');
        $fields[1]=(int)$fields[1];
        foreach ($data['rows'] as $i=>$r) {
            if ($i!==$line && $r['number']===$fields[1]) return new WP_Error('duplicate','Number already in use. Edit its existing row or add an alias.');
        }
        $range="'VENDO Directory'!A{$line}:E{$line}";
        $result=afcn_vendo_sheet_api('PUT',afcn_vendo_sheet_id(),$range,
            ['range'=>$range,'majorDimension'=>'ROWS','values'=>[$fields]],['valueInputOption'=>'RAW']);
        if (is_wp_error($result)) return $result;
        $fresh=afcn_directory_refresh();
        if (is_wp_error($fresh)) return $fresh;
        $row=$fresh['rows'][$line] ?? [];
        foreach (['owner','number','location','aliases','notes'] as $i=>$key) {
            if (($row[$key] ?? null)!==$fields[$i]) return new WP_Error('verify','Could not verify the saved row. Refresh before retrying.');
        }
        return $fresh;
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
    }
}
add_action('wp_ajax_afcn_vendo_directory',function(){
    if (!current_user_can('manage_options')) wp_send_json_error(['message'=>'Access denied.'],403);
    check_ajax_referer('afc_vendo_sales','nonce');
    $data=($_POST['operation'] ?? '')==='save' ? afcn_directory_save(wp_unslash($_POST)) : afcn_directory_refresh();
    if (is_wp_error($data)) wp_send_json_error(['message'=>$data->get_error_message()],409);
    wp_send_json_success(['version'=>$data['version'],'rows'=>$data['rows'],'search'=>afcn_directory_search_rows($data)]);
});
add_action('afcn_directory_poll','afcn_directory_refresh');
