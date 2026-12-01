<?php
declare(strict_types=1);
namespace Jayalakshmi\Zjmacs;

final class StatementRenderer
{
    private static function h(mixed $s): string
    { return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }

    public static function html(array $statement,bool $passbook=false): string
    {
        $title=$passbook?'ACCOUNT PASSBOOK':'ACCOUNT STATEMENT';
        $rows='';
        foreach ($statement['entries'] as $entry) {
            $rows.='<tr><td>'.self::h($entry['date']).'</td><td>'.self::h($entry['details']).'</td><td>'.self::h($entry['reference']).'</td>'
                .'<td class="num">'.self::h($entry['debit']).'</td><td class="num">'.self::h($entry['credit']).'</td>'
                .'<td class="num">'.self::h($entry['balance']).'</td></tr>';
        }
        if (!$rows) $rows='<tr><td colspan="6" class="empty">No posted transactions for the selected period</td></tr>';
        $legal=$statement['legal'] ?? null;
        $notice=$legal?'<div class="legal">AUTHORIZED LEGAL RESPONSE · Case: '.self::h($legal['case_reference']).
           ' · Request: '.self::h($legal['request_reference']).' · Authority: '.self::h($legal['issuing_authority']).'</div>':'';
        $style='<style>
@page{margin:12mm;size:'.($passbook?'A5':'A4').'}
*{box-sizing:border-box}body{font-family:dejavusans,sans-serif;color:#152234;font-size:10px;margin:0}
.header{border-bottom:3px solid #164777;padding-bottom:12px;margin-bottom:12px}
.brand{font-weight:700;color:#164777;font-size:17px;line-height:1.3}
.label{font-size:9px;color:#536477;font-weight:bold}h1{margin:14px 0 5px;font-size:15px}
.meta{width:100%;border-collapse:collapse;margin:10px 0} .meta td{padding:5px 4px;border-bottom:1px solid #e2e8ef}
.data{border-collapse:collapse;width:100%;margin-top:10px;font-size:9px}.data thead th{color:white;background:#164777;text-align:left;padding:7px 5px}
.data td{border-bottom:1px solid #dce3eb;padding:6px 5px;vertical-align:top}.data tr:nth-child(even){background:#f4f7fb}
.num{text-align:right;white-space:nowrap}.muted{color:#68798a;font-size:9px}.footer{border-top:1px solid #dce3eb;margin-top:16px;padding-top:7px}
.legal{border:1px solid #999;padding:9px;margin:10px 0;font-weight:bold}.empty{text-align:center;color:#888;padding:18px}
@media print{.noprint{display:none!important}}
</style>';
        return '<!doctype html><html><head><meta charset="UTF-8">'.$style.'</head><body>'
          .'<div class="header"><div class="brand">'.self::h($statement['society']).'</div>'
          .'<div class="muted">Account-wise CBS document • Not a bank-issued statement</div></div>'
          .'<h1>'.self::h($title).'</h1>'.$notice
          .'<table class="meta"><tr><td><span class="label">ACCOUNT HOLDER</span><div>'.self::h($statement['holder_name']).'</div></td>'
          .'<td><span class="label">CUSTOMER ID</span><div>'.self::h($statement['customer_id']).'</div></td></tr>'
          .'<tr><td><span class="label">CBS ACCOUNT</span><div>'.self::h($statement['account_id']).'</div></td>'
          .'<td><span class="label">VIRTUAL ACCOUNT</span><div>'.self::h($statement['virtual_account']).'</div></td></tr>'
          .'<tr><td><span class="label">PERIOD</span><div>'.self::h($statement['from']).' to '.self::h($statement['to']).'</div></td>'
          .'<td><span class="label">OPENING BALANCE</span><div>INR '.self::h($statement['opening_balance']).'</div></td></tr></table>'
          .'<table class="data"><thead><tr><th>Date</th><th>Particulars</th><th>Reference / UTR</th><th>Debit (INR)</th><th>Credit (INR)</th><th>Balance</th></tr></thead>'
          .'<tbody>'.$rows.'</tbody></table><div class="footer muted">Generated from CBS posted ledger: '.self::h($statement['generated_at']).
          ' | Electronically generated, subject to reconciliation. | Check official record for legal evidence.</div></body></html>';
    }
}
