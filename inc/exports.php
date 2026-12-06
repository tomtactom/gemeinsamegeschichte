<?php
declare(strict_types=1);
// Self-contained exports: EPUB 3 (stored ZIP) and PDF 1.4 using core fonts.
function export_zip(array $files):string{
    $data='';$directory='';$count=0;
    foreach($files as $name=>$content){
        $offset=strlen($data);$len=strlen($content);$crc=crc32($content);$n=strlen($name);
        $data.=pack('VvvvvvVVVvv',0x04034b50,20,0,0,0,33,$crc,$len,$len,$n,0).$name.$content;
        $directory.=pack('VvvvvvvVVVvvvvvVV',0x02014b50,20,20,0,0,0,33,$crc,$len,$len,$n,0,0,0,0,0,$offset).$name;$count++;
    }
    return $data.$directory.pack('VvvvvVVv',0x06054b50,0,0,$count,$count,strlen($directory),strlen($data),0);
}
function export_xml(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_XML1|ENT_SUBSTITUTE,'UTF-8');}
function export_epub(string $title,array $paragraphs,int $id):string{
    $t=export_xml($title);$hash=hash('sha256',$id.':'.$title.':'.implode(' ',$paragraphs));$uid='urn:uuid:'.substr($hash,0,8).'-'.substr($hash,8,4).'-4'.substr($hash,13,3).'-8'.substr($hash,17,3).'-'.substr($hash,20,12);
    $body=implode('',array_map(fn($p)=>'<p>'.export_xml($p).'</p>',$paragraphs));
    $xhtml='<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml" lang="de"><head><title>'.$t.'</title><link rel="stylesheet" href="style.css"/></head><body><h1>'.$t.'</h1>'.$body.'</body></html>';
    return export_zip([
      'mimetype'=>'application/epub+zip',
      'META-INF/container.xml'=>'<?xml version="1.0"?><container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="EPUB/package.opf" media-type="application/oebps-package+xml"/></rootfiles></container>',
      'EPUB/package.opf'=>'<?xml version="1.0" encoding="UTF-8"?><package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="bookid"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:identifier id="bookid">'.$uid.'</dc:identifier><dc:title>'.$t.'</dc:title><dc:language>de</dc:language><meta property="dcterms:modified">'.gmdate('Y-m-d\TH:i:s\Z').'</meta></metadata><manifest><item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/><item id="story" href="story.xhtml" media-type="application/xhtml+xml"/><item id="style" href="style.css" media-type="text/css"/></manifest><spine><itemref idref="story"/></spine></package>',
      'EPUB/nav.xhtml'=>'<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops" lang="de"><head><title>Inhalt</title></head><body><nav epub:type="toc" id="toc"><h1>Inhalt</h1><ol><li><a href="story.xhtml">'.$t.'</a></li></ol></nav></body></html>',
      'EPUB/story.xhtml'=>$xhtml,
      'EPUB/style.css'=>'body{font-family:serif;line-height:1.65;margin:5%;}h1{font-size:1.8em;}p{margin:0 0 1em;}'
    ]);
}
function pdf_string(string $s):string{
    $s=mb_convert_encoding($s,'Windows-1252','UTF-8');
    return '('.str_replace(["\\","(",")","\r","\n"],["\\\\","\\(","\\)"," "," "],$s).')';
}
function export_pdf(string $title,array $paragraphs):string{
    $lines=[];foreach(array_merge([$title,''],$paragraphs) as $p){$p=preg_replace('/\s+/u',' ',trim($p))??'';$line='';
        foreach(preg_split('/ /u',$p,-1,PREG_SPLIT_NO_EMPTY) as $word){
            while(mb_strlen($word)>65){if($line!==''){$lines[]=$line;$line='';}$lines[]=mb_substr($word,0,65);$word=mb_substr($word,65);}
            if(mb_strlen($line.' '.$word)>65){$lines[]=$line;$line=$word;}else $line=trim($line.' '.$word);
        }if($line!=='')$lines[]=$line;$lines[]='';
    }
    $pages=array_chunk($lines?:[''],37);$objects=[1=>'<< /Type /Catalog /Pages 2 0 R >>',3=>'<< /Type /Font /Subtype /Type1 /BaseFont /Times-Roman /Encoding /WinAnsiEncoding >>',4=>'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>'];$kids=[];
    foreach($pages as $i=>$page){
        $p=5+2*$i;$stream=$p+1;$kids[]=$p.' 0 R';
        $text="0.14 0.24 0.19 rg\nBT /F2 12 Tf 54 785 Td ".pdf_string('GEMEINSAME GESCHICHTE')." Tj ET\n";
        $head=mb_strimwidth($title,0,60,'…','UTF-8');
        $text.="BT /F2 18 Tf 54 750 Td ".pdf_string($head)." Tj ET\n0.7 0.65 0.5 RG 54 735 m 541 735 l S\n0.15 0.18 0.15 rg\nBT /F1 12 Tf 18 TL 54 707 Td ";
        foreach($page as $j=>$line){if($j)$text.="T* ";$text.=pdf_string($line)." Tj\n";}$text.="ET\nBT /F1 10 Tf 54 35 Td ".pdf_string('Seite '.($i+1).' / '.count($pages))." Tj ET\n";
        $objects[$p]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents '.$stream.' 0 R >>';
        $objects[$stream]='<< /Length '.strlen($text)." >>\nstream\n".$text."endstream";
    }
    $objects[2]='<< /Type /Pages /Count '.count($pages).' /Kids ['.implode(' ',$kids).'] >>';ksort($objects);
    $pdf="%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";$offsets=[0];foreach($objects as $n=>$obj){$offsets[$n]=strlen($pdf);$pdf.=$n." 0 obj\n".$obj."\nendobj\n";}
    $xref=strlen($pdf);$pdf.="xref\n0 ".count($offsets)."\n0000000000 65535 f \n";foreach(array_slice($offsets,1) as $offset)$pdf.=sprintf("%010d 00000 n \n",$offset);
    return $pdf."trailer\n<< /Size ".count($offsets)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
}
function export_story(mysqli $db,array $story,string $format):void{
    $id=(int)$story['id'];$rows=story_ordered_rows($db,$id);$paragraphs=[];$part=[];$bytes=0;
    while($row=$rows->fetch_assoc()){
        $bytes+=strlen($row['sentence']);if($bytes>2000000)fail(413,'Die Geschichte ist für diesen Export zu lang.');
        $part[]=$row['sentence'];if(count($part)===5){$paragraphs[]=implode(' ',$part);$part=[];}
    }if($part)$paragraphs[]=implode(' ',$part);
    $data=$format==='pdf'?export_pdf($story['title'],$paragraphs):export_epub($story['title'],$paragraphs,$id);
    header('Content-Type: '.($format==='pdf'?'application/pdf':'application/epub+zip'));
    header('Content-Disposition: attachment; filename="geschichte-'.$id.'.'.$format.'"');header('Content-Length: '.strlen($data));echo $data;
}
