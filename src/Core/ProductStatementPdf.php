<?php
declare(strict_types=1);
namespace Jayalakshmi\Core;
/** Minimal multipage, read-only financial statement PDF; ASCII-only to avoid font mis-rendering. */
final class ProductStatementPdf {
    private static function clean(string $line): string {
        $line=preg_replace('/[^\x20-\x7E]/','?', $line)??'';
        return substr($line,0,120);
    }
    private static function esc(string $s): string {return str_replace(['\\','(',')'],['\\\\','\\(','\\)'],$s);}
    public static function fromLines(array $lines,string $title='PRODUCT STATEMENT'): string {
        $pages=array_chunk(array_merge(['JAYALAKSHMI MUTUALLY AIDED CO-OPERATIVE THRIFT AND CREDIT SOCIETY LTD.','REG. NO.: AMC/VSP/DCO/2013/3010',''], $lines),42);
        if(!$pages)$pages=[[]];
        $count=count($pages);$kids=[];$objects=[];
        $objects[1]='<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3]='<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>';
        foreach($pages as $n=>$rows){
            $pageId=4+$n*2;$contentId=$pageId+1;$kids[]=$pageId.' 0 R';
            $text='BT /F1 8 Tf 40 804 Td ('.self::esc(self::clean($title.' - PAGE '.($n+1).'/'.$count)).') Tj';
            foreach($rows as $line)$text.=' 0 -16 Td ('.self::esc(self::clean((string)$line)).') Tj';
            $text.=' ET';
            $objects[$pageId]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents '.$contentId.' 0 R >>';
            $objects[$contentId]='<< /Length '.strlen($text).' >>' ."\nstream\n".$text."\nendstream";
        }
        $objects[2]='<< /Type /Pages /Kids ['.implode(' ',$kids).'] /Count '.$count.' >>';
        ksort($objects);$pdf="%PDF-1.4\n";$offsets=[];
        foreach($objects as $id=>$body){$offsets[$id]=strlen($pdf);$pdf.=$id." 0 obj\n".$body."\nendobj\n";}
        $xref=strlen($pdf);$total=max(array_keys($objects))+1;
        $pdf.="xref\n0 ".$total."\n0000000000 65535 f \n";
        for($i=1;$i<$total;$i++)$pdf.=isset($offsets[$i])?sprintf('%010d 00000 n ', $offsets[$i])."\n":"0000000000 00000 f \n";
        return $pdf."trailer << /Size ".$total." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF";
    }
}
