<?php
declare(strict_types=1);
require_once __DIR__.'/inc/functions.php';
require_once __DIR__.'/inc/db_connect.php';
header('Content-Type: text/plain; charset=UTF-8');
header('Cache-Control: public, max-age=300');
echo "User-agent: *\nAllow: /\n";
if(($url=public_url('sitemap.xml'))!==null)echo 'Sitemap: '.$url."\n";
