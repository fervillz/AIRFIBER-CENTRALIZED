<?php
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit;
define('ABSPATH',__DIR__);
class WP_Error { public function __construct(...$args){} }
function add_action(...$args){}
function wp_json_encode($data){return json_encode($data);}
require __DIR__.'/../next/features/vendo-history/directory.php';
$rows=[
    ['Owner','Vendo #','Location','Aliases (separate with |)','Notes'],
    ['Alpha',1,'Town','A 1 | First'],
    ['Beta',2,'City','First'],
    ['Missing',''],
    ['Duplicate',3],
    ['Other',3],
    ['Home',0],
    ['','4','Zone','Retired']
];
$d=afcn_directory_parse($rows);
if ($d['map']!==['alpha'=>[1],'a1'=>[1],'first'=>[1,2],'beta'=>[2],'home'=>[0]]) throw new Exception('Mapping or alias mismatch');
if (count(afcn_directory_search_rows($d))!==4) throw new Exception('Unexpected searchable rows');
if (!(afcn_directory_parse([]) instanceof WP_Error)) throw new Exception('Header missing');
$rows[1]=['New Name',15];
$updated=afcn_directory_parse($rows);
if ($updated['version']===$d['version'] || isset($updated['map']['alpha']) || $updated['map']['newname']!==[15]) throw new Exception('Stale entry');
echo "Directory tests passed\n";
