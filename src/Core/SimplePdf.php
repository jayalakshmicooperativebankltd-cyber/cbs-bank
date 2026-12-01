<?php
declare(strict_types=1);
namespace Jayalakshmi\Core;
final class SimplePdf {
    private static function esc(string $s): string { return str_replace(['\\','(',')'],['\\\\','\\(','\\)'],$s); }
    public static function loginList(array $rows): string {
        $heads=['Customer','CIF','Branch','KYC','Account No','Virtual Account No','Login','Mobile','Password'];
        $x=[24,118,230,290,430,520,590,680,818];
        $stream="0.02 0.16 0.35 rg 18 548 806 36 re f\n1 1 1 rg\n";
        $stream.=self::text('JAYALAKSHMI MUTUALLY AIDED CO-OPERATIVE THRIFT AND CREDIT SOCIETY LTD.',28,568,9,'F2');
        $stream.=self::text('CUSTOMER LOGIN LIST',28,554,8);
        $stream.="0 0 0 rg\n".self::text('REG. NO.: AMC/VSP/DCO/2013/3010',28,532,8);
        $y=508;
        $stream.="0.93 0.95 0.97 rg 18 ".($y-4)." 800 16 re f\n0 0 0 rg\n";
        foreach($heads as $i=>$h)$stream.=self::text($h,$x[$i],$y,7,'F2');
        $y-=18;
        if(!$rows){$stream.=self::text('No customers',28,$y,8);return self::render($stream,true);}
        $n=0;
        foreach(array_slice($rows,0,24) as $row){
            if($n%2===0){$stream.="0.97 0.98 0.99 rg 18 ".($y-4)." 800 16 re f\n0 0 0 rg\n";}
            foreach($row as $i=>$cell){
                $text=(string)$cell;
                $max=$i===7?22:($i===0?16:18);
                if(strlen($text)>$max) $text=substr($text,0,$max-1).'.';
                $stream.=self::text($text,$x[$i],$y,7);
            }
            $stream.="0.86 0.89 0.93 RG 0.4 w\n18 ".($y-5)." m 818 ".($y-5)." l S\n0 0 0 rg\n";
            $y-=16;$n++;
        }
        $stream.=self::text('Passwords already created before this list was saved cannot be recovered.',28,28,7);
        return self::render($stream,true);
    }
    public static function fromLines(array $lines,string $title='Report'): string {
        $brand=['JAYALAKSHMI MUTUALLY AIDED CO-OPERATIVE THRIFT AND CREDIT SOCIETY LTD.','REG. NO.: AMC/VSP/DCO/2013/3010'];
        $lines=array_merge($brand,[''],array_values($lines));
        $text="BT /F1 14 Tf 50 800 Td (".self::esc($title).") Tj /F1 9 Tf";
        $y=0; foreach(array_slice($lines,0,75) as $line){$y-=14;$text.=" 0 -14 Td (".self::esc((string)$line).") Tj";} $text.=" ET";
        $objects=[];$objects[]="<< /Type /Catalog /Pages 2 0 R >>";$objects[]="<< /Type /Pages /Kids [3 0 R] /Count 1 >>";$objects[]="<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>";$objects[]="<< /Length ".strlen($text)." >>\nstream\n$text\nendstream";$objects[]="<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>";
        $pdf="%PDF-1.4\n";$offsets=[0];foreach($objects as $i=>$obj){$offsets[]=strlen($pdf);$pdf.=($i+1)." 0 obj\n$obj\nendobj\n";}$xref=strlen($pdf);$pdf.="xref\n0 ".(count($objects)+1)."\n0000000000 65535 f \n";for($i=1;$i<=count($objects);$i++)$pdf.=sprintf("%010d 00000 n \n",$offsets[$i]);$pdf.="trailer << /Size ".(count($objects)+1)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";return $pdf;
    }

    /** Landscape account statement with a ruled table. */
    public static function accountStatement(array $account,array $transactions,string $kind): string {
        $money=static function(int $paise): string {return number_format($paise/100,2);};
        $bal=(int)round(((float)($account['balance']??0))*100);
        $rows=[];
        foreach(array_slice($transactions,0,22) as $t){
            $amt=(int)($t['amount_paise']??0);
            $side=strtoupper((string)($t['side']??''));
            $desc=str_ireplace('savings/current',$kind.' account',(string)($t['description']??''));
            if(strlen($desc)>48) $desc=substr($desc,0,45).'...';
            $rows[]=['date'=>(string)($t['business_date']??''),'particulars'=>$desc,'reference'=>(string)($t['reference']??''),'debit'=>$side==='DR'?$money($amt):'','credit'=>$side==='CR'?$money($amt):'','balance'=>$money($bal)];
            $bal+=$side==='DR'?$amt:-$amt;
        }
        $stream="0.02 0.16 0.35 rg 28 520 786 48 re f\n";
        $stream.="1 1 1 rg\n".self::text('JAYALAKSHMI MUTUALLY AIDED CO-OPERATIVE THRIFT AND CREDIT SOCIETY LTD.',36,548,11,'F2');
        $stream.=self::text('REG. NO.: AMC/VSP/DCO/2013/3010',36,532,8);
        $stream.="0 0 0 rg\n".self::text(strtoupper($kind).' ACCOUNT STATEMENT',36,500,13,'F2');
        $stream.=self::text('Account number',36,476,8,'F2').self::text((string)($account['account_no']??''),130,476,8);
        $stream.=self::text('Account type',280,476,8,'F2').self::text($kind,360,476,8);
        $stream.=self::text('Closing balance',520,476,8,'F2').self::textRight('INR '.$money((int)round(((float)($account['balance']??0))*100)),806,476,8,'F2');
        $stream.=self::text('Unpaid fees',36,460,8,'F2').self::text('INR '.$money((int)round(((float)($account['unpaid_fees']??0))*100)),130,460,8);
        $stream.="0.75 0.8 0.86 RG 0.5 w\n28 448 m 814 448 l S\n";
        $cols=[36,110,360,500,600,700,814];
        $heads=['Date','Particulars','Reference','Debit','Credit','Balance'];
        $stream.="0.93 0.95 0.97 rg 28 424 786 20 re f\n0 0 0 rg\n";
        foreach($heads as $i=>$h){
            if($i>=3) $stream.=self::textRight($h,$cols[$i+1]-6,430,8,'F2');
            else $stream.=self::text($h,$cols[$i]+4,430,8,'F2');
        }
        $y=424;
        if(!$rows){$stream.=self::text('No transactions for this '.$kind.' account',40,404,9);$y=388;}
        foreach($rows as $n=>$row){
            $y-=18;
            if($n%2===1){$stream.="0.97 0.98 0.99 rg 28 $y 786 18 re f\n0 0 0 rg\n";}
            $stream.=self::text($row['date'],$cols[0]+4,$y+5,8);
            $stream.=self::text($row['particulars'],$cols[1]+4,$y+5,8);
            $stream.=self::text($row['reference'],$cols[2]+4,$y+5,7);
            $stream.=self::textRight($row['debit'],$cols[4]-6,$y+5,8);
            $stream.=self::textRight($row['credit'],$cols[5]-6,$y+5,8);
            $stream.=self::textRight($row['balance'],$cols[6]-6,$y+5,8,'F2');
        }
        $bottom=$y;
        $stream.="0.75 0.8 0.86 RG\n";
        $stream.="28 $bottom m 814 $bottom l S\n28 444 m 814 444 l S\n28 424 m 814 424 l S\n";
        foreach($cols as $x){$stream.="$x $bottom m $x 444 l S\n";}
        $stream.=self::text('This statement lists only this '.$kind.' account. Amounts are in INR.',36,36,8);
        $stream.=self::text('Generated '.gmdate('Y-m-d H:i').' UTC',36,22,8);
        return self::render($stream,true);
    }

    private static function text(string $s,float $x,float $y,int $size,string $font='F1'): string {
        return "BT /$font $size Tf 1 0 0 1 ".self::n($x).' '.self::n($y)." Tm (".self::esc($s).") Tj ET\n";
    }
    private static function textRight(string $s,float $right,float $y,int $size,string $font='F1'): string {
        if($s==='') return '';
        $width=strlen($s)*$size*0.5;
        return self::text($s,$right-$width,$y,$size,$font);
    }
    private static function n(float $n): string {return rtrim(rtrim(number_format($n,2,'.',''),'0'),'.');}
    private static function render(string $stream,bool $landscape): string {
        $box=$landscape?'[0 0 842 595]':'[0 0 595 842]';
        $objects=[];
        $objects[]="<< /Type /Catalog /Pages 2 0 R >>";
        $objects[]="<< /Type /Pages /Kids [3 0 R] /Count 1 >>";
        $objects[]="<< /Type /Page /Parent 2 0 R /MediaBox $box /Resources << /Font << /F1 5 0 R /F2 6 0 R >> >> /Contents 4 0 R >>";
        $objects[]="<< /Length ".strlen($stream)." >>\nstream\n$stream\nendstream";
        $objects[]="<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>";
        $objects[]="<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>";
        $pdf="%PDF-1.4\n";$offsets=[0];
        foreach($objects as $i=>$obj){$offsets[]=strlen($pdf);$pdf.=($i+1)." 0 obj\n$obj\nendobj\n";}
        $xref=strlen($pdf);
        $pdf.="xref\n0 ".(count($objects)+1)."\n0000000000 65535 f \n";
        for($i=1;$i<=count($objects);$i++)$pdf.=sprintf("%010d 00000 n \n",$offsets[$i]);
        $pdf.="trailer << /Size ".(count($objects)+1)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
        return $pdf;
    }
}
