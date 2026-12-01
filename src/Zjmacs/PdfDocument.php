<?php
declare(strict_types=1);
namespace Jayalakshmi\Zjmacs;

/** mPDF mandatory for direct server PDF download, install in central server via Composer.
 * Passbook browser printing can use StatementRenderer::html(..., true).
 * Configure custom Telugu TTF in private storage if Telugu holder names are used. */
final class PdfDocument
{
    public static function bytes(array $statement,bool $passbook=false): string
    {
        if (!class_exists(\Mpdf\Mpdf::class)) {
            throw new \RuntimeException('mPDF missing: composer require mpdf/mpdf. Do not serve HTML as PDF.');
        }
        $opts=['mode'=>'utf-8','format'=>$passbook?'A5':'A4','margin_left'=>12,'margin_right'=>12,
               'margin_top'=>12,'margin_bottom'=>12,'tempDir'=>sys_get_temp_dir(),
               'autoScriptToLang'=>true,'autoLangToFont'=>true];
        $fontPath=getenv('ZJMACS_TELUGU_FONT_FILE') ?: '';
        if ($fontPath!=='' && is_file($fontPath)) {
            $config=new \Mpdf\Config\ConfigVariables();
            $fonts=new \Mpdf\Config\FontVariables();
            $opts['fontDir']=array_merge($config->getDefaults()['fontDir'],[dirname($fontPath)]);
            $opts['fontdata']=$fonts->getDefaults()['fontdata']+['zjmacstelugu'=>['R'=>basename($fontPath)]];
            $opts['default_font']='zjmacstelugu';
        }
        $pdf=new \Mpdf\Mpdf($opts);
        $pdf->SetTitle($passbook?'CBS Passbook':'CBS Account Statement');
        $pdf->SetAuthor('Jayalakshmi CBS');
        $pdf->WriteHTML(StatementRenderer::html($statement,$passbook));
        return $pdf->Output('',\Mpdf\Output\Destination::STRING_RETURN);
    }

    public static function sendDownload(array $statement,bool $passbook=false): never
    {
        $body=self::bytes($statement,$passbook);
        $name=($passbook?'Passbook_':'Statement_').preg_replace('/[^a-zA-Z0-9_-]/','_', (string)$statement['account_id'])
              .'_'.gmdate('Ymd_His').'.pdf';
        header('Content-Type: application/pdf');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store, max-age=0');
        header('Content-Disposition: attachment; filename="'.$name.'"');
        header('Content-Length: '.strlen($body));
        echo $body;
        exit;
    }
}
