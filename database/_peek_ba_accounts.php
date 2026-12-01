<?php
$t=file_get_contents(__DIR__.'/../public/branch-admin/index.php');
$i=strpos($t,'data-panel="accounts"');
echo substr($t,$i,4500);
