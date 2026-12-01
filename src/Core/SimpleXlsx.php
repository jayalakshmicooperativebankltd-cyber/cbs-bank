<?php
declare(strict_types=1);
namespace Jayalakshmi\Core;
/** Styled .xlsx workbook without the zip extension. */
final class SimpleXlsx {
    public static function accountStatement(array $account, array $transactions, string $kind): string {
        $rupees=static fn(int $paise): float => round($paise/100, 2);
        $closing=(int)round(((float)($account['balance']??0))*100);
        $fees=(int)round(((float)($account['unpaid_fees']??0))*100);
        $bal=$closing;
        $rows=[];
        foreach($transactions as $t){
            $amt=(int)($t['amount_paise']??0);
            $side=strtoupper((string)($t['side']??''));
            $rows[]=[
                'date'=>(string)($t['business_date']??''),
                'particulars'=>str_ireplace('savings/current',$kind.' account',(string)($t['description']??'')),
                'reference'=>(string)($t['reference']??''),
                'debit'=>$side==='DR'?$rupees($amt):null,
                'credit'=>$side==='CR'?$rupees($amt):null,
                'balance'=>$rupees($bal),
            ];
            $bal+=$side==='DR'?$amt:-$amt;
        }
        $sheet=self::statementSheet($account,$kind,$rupees($closing),$rupees($fees),$rows);
        return self::pack([
            '[Content_Types].xml'=>self::contentTypes(),
            '_rels/.rels'=>self::rootRels(),
            'xl/workbook.xml'=>self::workbook(),
            'xl/_rels/workbook.xml.rels'=>self::workbookRels(),
            'xl/styles.xml'=>self::styles(),
            'xl/worksheets/sheet1.xml'=>$sheet,
        ]);
    }

    private static function statementSheet(array $account, string $kind, float $closing, float $fees, array $rows): string {
        $no=self::x((string)($account['account_no']??''));
        $title=self::x(strtoupper($kind).' ACCOUNT STATEMENT');
        $last=max(9, 9+count($rows));
        $xml='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheetPr><tabColor rgb="FF062D61"/></sheetPr>'
            .'<dimension ref="A1:F'.($last+3).'"/>'
            .'<sheetViews><sheetView workbookViewId="0" showGridLines="0"><pane ySplit="9" topLeftCell="A10" activePane="bottomLeft" state="frozen"/><selection pane="bottomLeft" activeCell="A10" sqref="A10"/></sheetView></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="18"/>'
            .'<cols>'
            .'<col min="1" max="1" width="16" customWidth="1"/>'
            .'<col min="2" max="2" width="46" customWidth="1"/>'
            .'<col min="3" max="3" width="28" customWidth="1"/>'
            .'<col min="4" max="4" width="16" customWidth="1"/>'
            .'<col min="5" max="5" width="16" customWidth="1"/>'
            .'<col min="6" max="6" width="18" customWidth="1"/>'
            .'</cols><sheetData>';
        $xml.=self::row(1,28,[self::inline('A1',1,'JAYALAKSHMI MUTUALLY AIDED CO-OPERATIVE THRIFT AND CREDIT SOCIETY LTD.')]);
        $xml.=self::row(2,18,[self::inline('A2',2,'REG. NO.: AMC/VSP/DCO/2013/3010')]);
        $xml.=self::row(3,8,[]);
        $xml.=self::row(4,24,[self::inline('A4',3,$title,true)]);
        $xml.=self::row(5,8,[]);
        $xml.=self::row(6,20,[
            self::inline('A6',4,'Account number'),
            self::inline('B6',5,$no,true),
            self::inline('C6',4,'Account type'),
            self::inline('D6',5,$kind),
            self::inline('E6',4,'Closing balance'),
            self::number('F6',6,$closing),
        ]);
        $xml.=self::row(7,20,[
            self::inline('A7',4,'Unpaid fees'),
            self::number('B7',6,$fees),
            self::inline('E7',4,'Currency'),
            self::inline('F7',5,'INR'),
        ]);
        $xml.=self::row(8,8,[]);
        $xml.=self::row(9,22,[
            self::inline('A9',7,'Date'),
            self::inline('B9',7,'Particulars'),
            self::inline('C9',7,'Reference'),
            self::inline('D9',8,'Debit'),
            self::inline('E9',8,'Credit'),
            self::inline('F9',8,'Balance'),
        ]);
        if(!$rows){
            $xml.=self::row(10,20,[self::inline('A10',9,'No transactions for this '.$kind.' account')]);
        }
        $r=10;
        foreach($rows as $i=>$row){
            $zebra=$i%2===1;
            $cells=[
                self::inline('A'.$r,$zebra?10:9,(string)$row['date']),
                self::inline('B'.$r,$zebra?10:9,(string)$row['particulars']),
                self::inline('C'.$r,$zebra?10:9,(string)$row['reference']),
            ];
            if($row['debit']!==null) $cells[]=self::number('D'.$r,$zebra?12:11,(float)$row['debit']);
            if($row['credit']!==null) $cells[]=self::number('E'.$r,$zebra?14:13,(float)$row['credit']);
            $cells[]=self::number('F'.$r,$zebra?16:15,(float)$row['balance']);
            $xml.=self::row($r,20,$cells);
            $r++;
        }
        $foot=$r+1;
        $xml.=self::row($foot,18,[self::inline('A'.$foot,17,'This statement lists only this '.$kind.' account. Amounts are in INR.')]);
        $xml.=self::row($foot+1,18,[self::inline('A'.($foot+1),17,'Generated '.gmdate('Y-m-d H:i').' UTC')]);
        $xml.='</sheetData>';
        $xml.='<mergeCells count="3"><mergeCell ref="A1:F1"/><mergeCell ref="A2:F2"/><mergeCell ref="A4:F4"/></mergeCells>';
        $xml.='<autoFilter ref="A9:F'.max(9,$r-1).'"/>';
        $xml.='<pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0" paperSize="9"/>'
            .'<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.2" footer="0.2"/>'
            .'</worksheet>';
        return $xml;
    }

    private static function row(int $n, float $height, array $cells): string {
        return '<row r="'.$n.'" ht="'.$height.'" customHeight="1">'.implode('',$cells).'</row>';
    }
    private static function inline(string $ref, int $style, string $text, bool $raw=false): string {
        $value=$raw?$text:self::x($text);
        return '<c r="'.$ref.'" s="'.$style.'" t="inlineStr"><is><t xml:space="preserve">'.$value.'</t></is></c>';
    }
    private static function number(string $ref, int $style, float $value): string {
        return '<c r="'.$ref.'" s="'.$style.'"><v>'.rtrim(rtrim(number_format($value,2,'.',''),'0'),'.').'</v></c>';
    }
    private static function x(string $s): string {
        return htmlspecialchars($s, ENT_XML1|ENT_QUOTES, 'UTF-8');
    }

    private static function styles(): string {
        $fills=[
            '<fill><patternFill patternType="none"/></fill>',
            '<fill><patternFill patternType="gray125"/></fill>',
            '<fill><patternFill patternType="solid"><fgColor rgb="FF062D61"/></patternFill></fill>',
            '<fill><patternFill patternType="solid"><fgColor rgb="FF0B3A75"/></patternFill></fill>',
            '<fill><patternFill patternType="solid"><fgColor rgb="FFF4F8FC"/></patternFill></fill>',
            '<fill><patternFill patternType="solid"><fgColor rgb="FFFFFFFF"/></patternFill></fill>',
            '<fill><patternFill patternType="solid"><fgColor rgb="FFE8F6F1"/></patternFill></fill>',
        ];
        $fonts=[
            '<font><sz val="11"/><name val="Calibri"/><color rgb="FF10243E"/></font>',
            '<font><b/><sz val="16"/><name val="Calibri"/><color rgb="FFFFFFFF"/></font>',
            '<font><sz val="10"/><name val="Calibri"/><color rgb="FFE4EEF8"/></font>',
            '<font><b/><sz val="14"/><name val="Calibri"/><color rgb="FF062D61"/></font>',
            '<font><b/><sz val="10"/><name val="Calibri"/><color rgb="FF4C6178"/></font>',
            '<font><sz val="11"/><name val="Calibri"/><color rgb="FF10243E"/></font>',
            '<font><b/><sz val="11"/><name val="Calibri"/><color rgb="FF062D61"/></font>',
            '<font><b/><sz val="10"/><name val="Calibri"/><color rgb="FFFFFFFF"/></font>',
            '<font><sz val="10"/><name val="Calibri"/><color rgb="FF10243E"/></font>',
            '<font><b/><sz val="10"/><name val="Calibri"/><color rgb="FFB3261E"/></font>',
            '<font><b/><sz val="10"/><name val="Calibri"/><color rgb="FF087F5B"/></font>',
            '<font><i/><sz val="9"/><name val="Calibri"/><color rgb="FF687A90"/></font>',
        ];
        $border='<border><left style="thin"><color rgb="FFD5E1EE"/></left><right style="thin"><color rgb="FFD5E1EE"/></right><top style="thin"><color rgb="FFD5E1EE"/></top><bottom style="thin"><color rgb="FFD5E1EE"/></bottom></border>';
        $xfs=[
            '<xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>',
            '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>',
            '<xf numFmtId="0" fontId="2" fillId="2" borderId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>',
            '<xf numFmtId="0" fontId="3" fillId="5" borderId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center"/></xf>',
            '<xf numFmtId="0" fontId="4" fillId="5" borderId="0" applyFont="1" applyAlignment="1"><alignment vertical="center"/></xf>',
            '<xf numFmtId="0" fontId="5" fillId="5" borderId="0" applyFont="1" applyAlignment="1"><alignment vertical="center"/></xf>',
            '<xf numFmtId="164" fontId="6" fillId="5" borderId="0" applyNumberFormat="1" applyFont="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>',
            '<xf numFmtId="0" fontId="7" fillId="3" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>',
            '<xf numFmtId="0" fontId="7" fillId="3" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>',
            '<xf numFmtId="0" fontId="8" fillId="5" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>',
            '<xf numFmtId="0" fontId="8" fillId="4" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>',
            '<xf numFmtId="164" fontId="9" fillId="5" borderId="1" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>',
            '<xf numFmtId="164" fontId="9" fillId="4" borderId="1" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>',
            '<xf numFmtId="164" fontId="10" fillId="6" borderId="1" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>',
            '<xf numFmtId="164" fontId="10" fillId="6" borderId="1" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>',
            '<xf numFmtId="164" fontId="6" fillId="5" borderId="1" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>',
            '<xf numFmtId="164" fontId="6" fillId="4" borderId="1" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>',
            '<xf numFmtId="0" fontId="11" fillId="5" borderId="0" applyFont="1" applyAlignment="1"><alignment vertical="center"/></xf>',
        ];
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts>'
            .'<fonts count="'.count($fonts).'">'.implode('',$fonts).'</fonts>'
            .'<fills count="'.count($fills).'">'.implode('',$fills).'</fills>'
            .'<borders count="2"><border/>'.$border.'</borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="'.count($xfs).'">'.implode('',$xfs).'</cellXfs>'
            .'</styleSheet>';
    }

    private static function contentTypes(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'</Types>';
    }
    private static function rootRels(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }
    private static function workbook(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="Account Statement" sheetId="1" r:id="rId1"/></sheets>'
            .'</workbook>';
    }
    private static function workbookRels(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>';
    }

    /** @param array<string,string> $files */
    private static function pack(array $files): string {
        $body='';
        $central='';
        $offset=0;
        foreach($files as $name=>$data){
            $name=str_replace('\\','/',$name);
            $crc=crc32($data);
            if($crc<0) $crc+=4294967296;
            $compressed=gzdeflate($data,6);
            $local=pack('VvvvvvVVVvv',0x04034b50,20,0,8,0,0,$crc,strlen($compressed),strlen($data),strlen($name),0).$name;
            $body.=$local.$compressed;
            $central.=pack('VvvvvvvVVVvvvvvVV',0x02014b50,20,20,0,8,0,0,$crc,strlen($compressed),strlen($data),strlen($name),0,0,0,0,0,$offset).$name;
            $offset+=strlen($local)+strlen($compressed);
        }
        $count=count($files);
        return $body.$central.pack('VvvvvVVv',0x06054b50,0,0,$count,$count,strlen($central),strlen($body),0);
    }
}
