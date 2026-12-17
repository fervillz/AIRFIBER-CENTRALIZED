<?php
// CLI only. No WordPress, network, or real devices.
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit;
define('ABSPATH', __DIR__);
class WP_Error { public function __construct(...$args) {} }
function is_wp_error($x) {return $x instanceof WP_Error;}
function get_current_user_id(){return 1;}
function current_time($type){return 'test';}
function afcn_vendo_sheet_id(){return 'test';}
function afcn_reset_day_key($date,$n){return $date.'_'.$n;}
function afcn_claim_reset($key,$record){return $GLOBALS['claim'];}
function update_option($key,$record,$autoload){$GLOBALS['saved']=$record;}
function afcn_juanfi_sales_read($n,$fresh){return array_shift($GLOBALS['reads']);}
function afcn_vendo_reset_command($host,$type){$GLOBALS['sent'][]=$type;}
require __DIR__.'/../next/features/vendo-history/sheet-reset.php';
$a=['current'=>10,'total'=>50];
$b=['current'=>0,'total'=>50];
$z=['current'=>0,'total'=>0];
foreach ([
    [[$a,$a,$b,$z],true,['coinCount','lifeTimeCount'],'verified'],
    [[$b,$b,$z],true,['lifeTimeCount'],'verified'],
    [[$a,$a,$z],true,['coinCount'],'verified'],
    [[$a,$b],true,[],'blocked'],
    [[$a,$a],false,[],'blocked'],
    [[$a,$a,new WP_Error()],true,['coinCount'],'review'],
    [[$a,$a,['current'=>0,'total'=>51]],true,['coinCount'],'review'],
    [[$a,$a,$b,$b],true,['coinCount','lifeTimeCount'],'review']
] as $index=>[$reads,$claim,$expected,$status]) {
    $sent=[]; $saved=null;
    $result=afcn_reset_from_sheet('1/15/26',['number'=>1,'host'=>'test']);
    $actual=is_wp_error($result)?'blocked':$result['status'];
    if ($sent!==$expected || $actual!==$status || ($saved && $saved['status']!==$status)) {
        throw new Exception("Failed case $index");
    }
}
echo "8 simulated reset cases passed\n";
