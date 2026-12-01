<?php
declare(strict_types=1);
namespace Jayalakshmi\Core;

/**
 * Small self-contained QR encoder for printable CBS payment QRs.
 * Byte mode, ECC M, versions 1..40, mask 0. No external web service required.
 */
final class QrSvg {
    private const ECC_PER_BLOCK_M=[1=>10,2=>16,3=>26,4=>18,5=>24,6=>16,7=>18,8=>22,9=>22,10=>26,11=>30,12=>22,13=>22,14=>24,15=>24,16=>28,17=>28,18=>26,19=>26,20=>26,21=>26,22=>28,23=>28,24=>28,25=>28,26=>28,27=>28,28=>28,29=>28,30=>28,31=>28,32=>28,33=>28,34=>28,35=>28,36=>28,37=>28,38=>28,39=>28,40=>28];
    private const BLOCKS_M=[1=>1,2=>1,3=>1,4=>2,5=>2,6=>4,7=>4,8=>4,9=>5,10=>5,11=>5,12=>8,13=>9,14=>9,15=>10,16=>10,17=>11,18=>13,19=>14,20=>16,21=>17,22=>17,23=>18,24=>20,25=>21,26=>23,27=>25,28=>26,29=>28,30=>29,31=>31,32=>33,33=>35,34=>37,35=>38,36=>40,37=>43,38=>45,39=>47,40=>49];

    public static function svg(string $text,int $scale=8,int $border=4): string {
        if($text==='') throw new \InvalidArgumentException('QR payload required');
        $bytes=array_values(unpack('C*',$text));
        $version=self::chooseVersion(count($bytes));
        $data=self::makeDataCodewords($bytes,$version);
        $codewords=self::addEccAndInterleave($data,$version);
        $m=self::draw($codewords,$version);
        $size=count($m);$dim=($size+$border*2)*$scale;
        $path=[];
        for($y=0;$y<$size;$y++) for($x=0;$x<$size;$x++) if($m[$y][$x]) $path[]='M'.(($x+$border)*$scale).' '.(($y+$border)*$scale).'h'.$scale.'v'.$scale.'h-'.$scale.'z';
        $p=implode('',$path);
        return '<?xml version="1.0" encoding="UTF-8"?>'.
            '<svg xmlns="http://www.w3.org/2000/svg" width="'.$dim.'" height="'.$dim.'" viewBox="0 0 '.$dim.' '.$dim.'" shape-rendering="crispEdges">'.
            '<rect width="100%" height="100%" fill="#fff"/><path d="'.$p.'" fill="#000"/></svg>';
    }

    private static function chooseVersion(int $len): int {
        for($v=1;$v<=40;$v++){
            $ccBits=$v<=9?8:16;
            $bits=4+$ccBits+$len*8;
            if($bits<=self::dataCodewords($v)*8) return $v;
        }
        throw new \InvalidArgumentException('QR payload too long for QR version 40 / ECC M');
    }
    private static function dataCodewords(int $v): int {return intdiv(self::rawDataModules($v),8)-self::ECC_PER_BLOCK_M[$v]*self::BLOCKS_M[$v];}
    private static function rawDataModules(int $v): int {
        $r=(16*$v+128)*$v+64;
        if($v>=2){$n=intdiv($v,7)+2;$r-=(25*$n-10)*$n-55;if($v>=7)$r-=36;}
        return $r;
    }
    private static function appendBits(array &$bits,int $val,int $len): void {for($i=$len-1;$i>=0;$i--)$bits[]=($val>>$i)&1;}
    private static function makeDataCodewords(array $bytes,int $v): array {
        $cap=self::dataCodewords($v)*8;$bits=[];self::appendBits($bits,0x4,4);self::appendBits($bits,count($bytes),$v<=9?8:16);
        foreach($bytes as $b)self::appendBits($bits,$b,8);
        $term=min(4,$cap-count($bits));for($i=0;$i<$term;$i++)$bits[]=0;
        while(count($bits)%8)$bits[]=0;
        $out=[];for($i=0;$i<count($bits);$i+=8){$n=0;for($j=0;$j<8;$j++)$n=($n<<1)|$bits[$i+$j];$out[]=$n;}
        for($pad=0;count($out)<self::dataCodewords($v);$pad++)$out[]=($pad%2===0)?0xEC:0x11;
        return $out;
    }
    private static function addEccAndInterleave(array $data,int $v): array {
        $numBlocks=self::BLOCKS_M[$v];$eccLen=self::ECC_PER_BLOCK_M[$v];$raw=intdiv(self::rawDataModules($v),8);
        $numShort=$numBlocks-($raw%$numBlocks);$shortBlockLen=intdiv($raw,$numBlocks);$shortDataLen=$shortBlockLen-$eccLen;
        $div=self::rsDivisor($eccLen);$blocks=[];$k=0;
        for($i=0;$i<$numBlocks;$i++){$len=$shortDataLen+($i<$numShort?0:1);$dat=array_slice($data,$k,$len);$k+=$len;$blocks[]=['data'=>$dat,'ecc'=>self::rsRemainder($dat,$div)];}
        $out=[];
        for($j=0;$j<=$shortDataLen;$j++)for($i=0;$i<$numBlocks;$i++)if($j<count($blocks[$i]['data']))$out[]=$blocks[$i]['data'][$j];
        for($j=0;$j<$eccLen;$j++)for($i=0;$i<$numBlocks;$i++)$out[]=$blocks[$i]['ecc'][$j];
        return $out;
    }
    private static function rsDivisor(int $degree): array {
        $res=array_fill(0,$degree,0);$res[$degree-1]=1;$root=1;
        for($i=0;$i<$degree;$i++){
            for($j=0;$j<$degree;$j++){$res[$j]=self::gfMul($res[$j],$root);if($j+1<$degree)$res[$j]^=$res[$j+1];}
            $root=self::gfMul($root,0x02);
        }
        return $res;
    }
    private static function rsRemainder(array $data,array $div): array {
        $res=array_fill(0,count($div),0);
        foreach($data as $b){$factor=$b^$res[0];array_shift($res);$res[]=0;foreach($res as $i=>$x)$res[$i]=$x^self::gfMul($div[$i],$factor);}
        return $res;
    }
    private static function gfMul(int $x,int $y): int {$z=0;for($i=7;$i>=0;$i--){$z=($z<<1)^((($z>>7)&1)*0x11D);if((($y>>$i)&1)!==0)$z^=$x;}return $z&0xFF;}

    private static function draw(array $codewords,int $v): array {
        $size=$v*4+17;$m=array_fill(0,$size,array_fill(0,$size,false));$f=array_fill(0,$size,array_fill(0,$size,false));
        $set=function(int $x,int $y,bool $black)use(&$m,&$f,$size){if($x>=0&&$y>=0&&$x<$size&&$y<$size){$m[$y][$x]=$black;$f[$y][$x]=true;}};
        // QR function patterns MUST be placed in specification order. Alignment
        // patterns are placed before timing patterns; otherwise version 7+ QRs
        // lose the (6,n)/(n,6) alignment patterns and become unscannable.
        self::finder($set,3,3,$size);self::finder($set,$size-4,3,$size);self::finder($set,3,$size-4,$size);
        $pos=self::alignPositions($v);
        foreach($pos as $y)foreach($pos as $x){if($f[$y][$x])continue;self::align($set,$x,$y);}
        for($i=8;$i<$size-8;$i++){if(!$f[$i][6])$set(6,$i,$i%2===0);if(!$f[6][$i])$set($i,6,$i%2===0);}
        self::format($set,$size,0); if($v>=7) self::versionBits($set,$size,$v);
        $bits=[];foreach($codewords as $b)for($i=7;$i>=0;$i--)$bits[]=($b>>$i)&1;
        $i=0;$up=true;
        for($right=$size-1;$right>=1;$right-=2){if($right===6)$right--;for($vert=0;$vert<$size;$vert++){$y=$up?$size-1-$vert:$vert;for($j=0;$j<2;$j++){$x=$right-$j;if(!$f[$y][$x]){$bit=$i<count($bits)?$bits[$i]:0;$m[$y][$x]=(bool)$bit;$i++;}}}$up=!$up;}
        // Mask 0: (x+y) mod 2 == 0, data modules only.
        for($y=0;$y<$size;$y++)for($x=0;$x<$size;$x++)if(!$f[$y][$x] && (($x+$y)%2===0))$m[$y][$x]=!$m[$y][$x];
        self::format($set,$size,0);
        return $m;
    }
    private static function finder(callable $set,int $cx,int $cy,int $size): void {for($dy=-4;$dy<=4;$dy++)for($dx=-4;$dx<=4;$dx++){ $x=$cx+$dx;$y=$cy+$dy;if($x<0||$y<0||$x>=$size||$y>=$size)continue;$d=max(abs($dx),abs($dy));$set($x,$y,$d!==2&&$d!==4);}}
    private static function align(callable $set,int $cx,int $cy): void {for($dy=-2;$dy<=2;$dy++)for($dx=-2;$dx<=2;$dx++)$set($cx+$dx,$cy+$dy,max(abs($dx),abs($dy))!==1);}
    private static function alignPositions(int $v): array {if($v===1)return[];$n=intdiv($v,7)+2;$step=($v===32)?26:intdiv($v*4+$n*2+1,$n*2-2)*2;$res=array_fill(0,$n,0);$res[0]=6;$pos=$v*4+10;for($i=$n-1;$i>=1;$i--){$res[$i]=$pos;$pos-=$step;}return $res;}
    private static function format(callable $set,int $size,int $mask): void {
        $data=$mask; // ECC M format bits = 00
        $rem=$data<<10;for($i=14;$i>=10;$i--)if((($rem>>$i)&1)!==0)$rem^=0x537<<($i-10);$bits=(($data<<10)|$rem)^0x5412;
        $bit=fn(int $i)=>(($bits>>$i)&1)!==0;
        for($i=0;$i<=5;$i++)$set(8,$i,$bit($i));$set(8,7,$bit(6));$set(8,8,$bit(7));$set(7,8,$bit(8));for($i=9;$i<15;$i++)$set(14-$i,8,$bit($i));
        for($i=0;$i<8;$i++)$set($size-1-$i,8,$bit($i));for($i=8;$i<15;$i++)$set(8,$size-15+$i,$bit($i));$set(8,$size-8,true);
    }
    private static function versionBits(callable $set,int $size,int $v): void {$rem=$v<<12;for($i=17;$i>=12;$i--)if((($rem>>$i)&1)!==0)$rem^=0x1F25<<($i-12);$bits=($v<<12)|$rem;for($i=0;$i<18;$i++){$b=(($bits>>$i)&1)!==0;$a=$size-11+($i%3);$c=intdiv($i,3);$set($a,$c,$b);$set($c,$a,$b);}}
}
