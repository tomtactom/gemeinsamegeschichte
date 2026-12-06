<?php
declare(strict_types=1);
require_once __DIR__.'/inc/bootstrap.php';
if($_SERVER['REQUEST_METHOD']!=='GET'&&$_SERVER['REQUEST_METHOD']!=='HEAD')fail(405,'Nicht verfügbar.');
if(public_url()===null)fail(503,'Öffentliche Basis-URL nicht konfiguriert.');
header('Content-Type: application/xml; charset=UTF-8');
header_remove('X-Robots-Tag');
function sitemap_escape(string $value):string{return htmlspecialchars($value,ENT_XML1|ENT_QUOTES,'UTF-8');}
echo '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
foreach(array_merge(['index.php','create_story.php','how-to.php'],legal_ready()?['impressum.php','datenschutz.php']:[]) as $path)echo '<url><loc>'.sitemap_escape(public_url($path))."</loc></url>\n";
$rows=$conn->query("SELECT id FROM stories WHERE is_private=0 AND status='completed' AND title_pending=0 ORDER BY id DESC LIMIT 49995");
while($row=$rows->fetch_assoc())echo '<url><loc>'.sitemap_escape(public_url(story_url((int)$row['id'])))."</loc></url>\n";
echo '</urlset>';
