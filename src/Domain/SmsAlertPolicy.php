<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
/**
 * PII-safe formatting. Messages MUST match the DLT-approved templates
 * (download_templates.csv) character-for-character except the {#var#} values,
 * or the gateway/DLT will reject them.
 */
final class SmsAlertPolicy {
    public const CODES=['QR_PENDING','TXN_CREDIT','TXN_DEBIT','SERVICE','LOAN','ACCOUNT','HOLD','PRODUCT','REMINDER','KYC','OTP','HOLD_RELEASE','COMPLAINT_OPENED','COMPLAINT_STATUS','DEBIT_NOTICE','PRODUCT_MATURITY','FD_FUND','ACCOUNT_STATUS','CASH_WITHDRAWAL','FD_MATURED','LOAN_PENALTY','LOAN_WAIVER','MIN_BALANCE_NOTICE','LOAN_DISBURSED','LOAN_CLOSED','LOAN_REJECTED','LOAN_EMI_SUCCESS','LOAN_EMI_FAILED','FD_CREATED','RD_PAID','RD_REMINDER','LOW_BALANCE','TXN_REVERSAL','TXN_FAILED','ACCOUNT_CREATED','ACCOUNT_ACTIVATED','BENEFICIARY_ADDED','BENEFICIARY_REMOVED','PLATFORM_FEE_DEBIT','SERVICE_FEE_DEBIT','RD_DUE','CHEQUE_STATUS','SECURITY_PROFILE_CHANGED','LOAN_RECOVERY','MIN_BALANCE_FEE_DEBIT','SMS_FEE_DEBIT','LOAN_REPAYMENT','KYC_ACTION_REQUIRED','TRANSFER_FINAL_STATUS','LOAN_REVIEW_STATUS','LOAN_APPLICATION_RECEIVED','MIN_BALANCE_DAILY_REMINDER','LOAN_EMI_OVERDUE','FD_OPENED','FD_MATURITY_REMINDER','RD_OPENED'];
    private const SIG='JAYALAKSHMI MUTUALLY AIDED COOPERATIVE THRIFT AND CREDIT SOCIETY';
    private const SIG_SHORT='JAYALAKSHMI MACTCS LTD';
    public static function catalogue(): array {
        $rows=[
            ['Account Credit', 'Cash deposit, VA/UPI credit, incoming transfer, loan disbursement', ['TXN_CREDIT']],
            ['Account Debit', 'Cash withdrawal, outgoing transfer, charges', ['CASH_WITHDRAWAL', 'DEBIT_NOTICE', 'TXN_DEBIT']],
            ['Service Payment', 'Loan repayment, paid fees, completed services', ['SERVICE']],
            ['Loan Approval', 'Loan approved', ['LOAN']],
            ['Account Status', 'Account approved or status changed', ['ACCOUNT', 'ACCOUNT_STATUS']],
            ['Hold / Release', 'Account hold placed or released', ['HOLD']],
            ['FD / RD Transactions', 'Funding and closure or maturity payout', ['FD_FUND', 'PRODUCT', 'FD_MATURED', 'PRODUCT_MATURITY']],
            ['KYC Approval', 'Member KYC approved', ['KYC']],
            ['OTP Verification', 'Customer security verification', ['OTP']],
            ['EMI Reminder', 'Unpaid installment due tomorrow (optional)', ['REMINDER']],
        ];
        return array_map(static fn(array $row): array => [
            'type'=>$row[0], 'trigger'=>$row[1],
            'templates'=>array_map(static fn(string $code): array => [
                'code'=>$code, 'configured'=>SmsGateway::templateId($code)!=='',
            ],$row[2]),
        ],$rows);
    }

    public static function mobile(string $raw): ?string {
        $digits=preg_replace('/\D+/','',$raw)??'';
        if(strlen($digits)===12 && str_starts_with($digits,'91'))$digits=substr($digits,2);
        if(strlen($digits)===11 && str_starts_with($digits,'0'))$digits=substr($digits,1);
        return preg_match('/^[6-9][0-9]{9}$/D',$digits)?'91'.$digits:null;
    }
    public static function masked(string $raw): string {
        $d=preg_replace('/[^A-Za-z0-9]/','',$raw)??'';
        return 'XX'.substr($d,-4);
    }
    /** Trailing digits of an account/reference to fill a template's XXXXX{#var#} slot. */
    public static function tail(string $raw,int $n=4): string {
        $d=preg_replace('/\D/','',$raw)??'';
        return $d===''?substr(preg_replace('/[^A-Za-z0-9]/','',$raw)??'',-$n):substr($d,-$n);
    }
    public static function money(int $paise): string {return number_format($paise/100,2,'.','');}
    public static function date(): string {return date('d-m-Y');}
    public static function ref(string $raw): string {
        return substr(preg_replace('/[^A-Za-z0-9:_-]/','', $raw)??'',0,52);
    }
    /** Short label for a {#var#} slot (DLT variables are limited, so cap length and strip odd chars). */
    private static function label(string $raw,string $default): string {
        $t=trim(preg_replace('/[^A-Za-z0-9 ]+/',' ',$raw)??'');
        $t=trim(preg_replace('/\s+/',' ',$t)??'');
        if($t===''||ctype_digit($t))return $default;
        return substr(ucwords(strtolower($t)),0,30);
    }
    public static function message(string $type,array $data): string {
        $amt=self::money((int)($data['amount_paise']??0));
        $bal=self::money((int)($data['balance_paise']??0));
        $acct=self::tail((string)($data['account']??''),4);
        $date=self::date();
        $ref=self::ref((string)($data['ref']??''));
        // Texts below MUST equal the approved DLT templates in download_templates.csv (IDs come from env SMS_DLT_<CODE>_ID).
        $name=self::label((string)($data['name']??''),'Customer');
        return match($type){
            // Only send after DLT approval and SMS_DLT_QR_PENDING_ID configured.
            'QR_PENDING'=>"Dear Customer, UPI payment of Rs. {$amt} reported for account ending {$acct}. This is NOT credited until bank confirmation. Ref {$ref}. - ".self::SIG_SHORT,
            'TXN_CREDIT'=>"Dear Customer, Rs. {$amt} has been credited to your account ending {$acct} on {$date}. Available balance: Rs. {$bal}. Ref No: {$ref}. - ".self::SIG_SHORT,
            'TXN_DEBIT'=>"Dear Customer, Rs. {$amt} has been debited from your account ending {$acct} on {$date}. Available balance: Rs. {$bal}. Ref No: {$ref}. If not done by you, contact your bank. - ".self::SIG_SHORT,
            'SERVICE'=>"Dear Customer, your payment of Rs. {$amt} towards ".self::label((string)($data['service']??''),'Service')." has been received successfully on {$date}. Transaction ID: {$ref}. Thank you. - ".self::SIG_SHORT,
            'LOAN'=>"Dear Customer, your loan application No. {$ref} has been approved for Rs. {$amt} on {$date}. Our team will contact you regarding the next steps. - ".self::SIG,
            'ACCOUNT'=>"Dear Customer, your account application No. {$ref} has been successfully processed. Your account ending {$acct} is now ".self::label((string)($data['status']??''),'Active').". Thank you for choosing ".self::SIG,
            // Reason is deliberately generic: the documented internal reason must not be sent to the customer.
            'HOLD'=>"Dear Customer, your account ending {$acct} has been placed on hold on {$date} due to ".self::label((string)($data['reason']??''),'Account Review').". For assistance, please contact your bank. - ".self::SIG,
            'HOLD_RELEASE'=>"Dear Customer, the hold on your account ending {$acct} has been released on {$date}. Your account status is now active. For assistance, contact your bank. - ".self::SIG,
            'PRODUCT'=>"Dear Customer, an amount of Rs. {$amt} has been deposited towards your ".self::label((string)($data['service']??''),'Deposit')." account No. {$ref} on {$date}. Receipt No: ".self::ref((string)($data['receipt']??$data['ref']??'')).". - ".self::SIG,
            'KYC'=>"Dear Customer, your KYC verification for customer ID {$ref} has been successfully completed on {$date}. Your account status is ".self::label((string)($data['status']??''),'Active').". Thank you. - ".self::SIG,
            'OTP'=>"Dear Customer, your OTP for ".self::label((string)($data['purpose']??''),'Verification')." is ".preg_replace('/\D/','',(string)($data['otp']??'')).". It is valid for ".(int)($data['minutes']??5)." minutes. Please do not share this OTP with anyone. - ".self::SIG,
            // Complaint alerts: NO approved DLT template yet. Register these exact texts on DLT, then set SMS_DLT_COMPLAINT_OPENED_ID / SMS_DLT_COMPLAINT_STATUS_ID.
            'COMPLAINT_OPENED'=>"Dear Customer, we received complaint ".self::ref((string)($data['ref']??''))." on {$date}. ".self::SIG,
            'COMPLAINT_STATUS'=>"Dear Customer, complaint ".self::ref((string)($data['ref']??''))." is now ".self::ref((string)($data['status']??'')).". {$date}. ".self::SIG,
            'REMINDER'=>"Dear Customer, your loan EMI of Rs. {$amt} for loan account ending {$acct} is due on ".((string)($data['due_date']??$date)).". Kindly make the payment on or before the due date to avoid additional charges. - ".self::SIG,
            'CASH_WITHDRAWAL' => "Your A/c XXXXX{$acct} Debited Rs.{$amt} on {$date}.Withdrawal of Cash at ".((string)($data['branch']??''))." Branch. Avl Bal Rs.{$bal} --JAYALAKSHMI MUTUALLY AIDED COOPERATIVE THRIFT AND CREDIT SOCIETY",
            'DEBIT_NOTICE' => "Dear Customer, Rs.{$amt} was debited from A/c XXXXX{$acct} on {$date}. Reference {$ref}. ".self::SIG,
            'ACCOUNT_STATUS' => "Dear Customer, the status of A/c XXXXX{$acct} changed to ".self::ref((string)($data['status']??''))." on {$date}. ".self::SIG,
            'FD_FUND' => "Dear Customer, your FD deposit of Rs.{$amt} for XXXXX".self::tail((string)($data['ref']??''),4)." was processed on {$date}. ".self::SIG,
            'FD_MATURED' => "Dear {$name}, your Fixed Deposit A/C XXXXX".self::tail((string)($data['ref']??''),4)." of Rs.".self::money((int)$data['principal_paise'])." has been closed on {$date}. Maturity proceeds of Rs.{$amt} have been credited to your account. Thank you for banking with us! -JAYALAKSHMI MUTUALLY AIDED COOPERATIVE THRIFT AND CREDIT SOCIETY LTD",
            'PRODUCT_MATURITY' => "Dear Customer, your ".self::ref((string)($data['service']??''))." deposit XXXXX".self::tail((string)($data['ref']??''),4)." was closed on {$date}. Proceeds of Rs.{$amt} were credited to your account. ".self::SIG,
            'LOAN_PENALTY' => "Dear Customer, overdue charge Rs.{$amt} was assessed on loan {$ref} on {$date}. ".self::SIG,
            // TEMPLATE TEXT NOT YET DLT-APPROVED: confirm wording with the provider before enabling CMS_MINBAL_MODE=live.
            'MIN_BALANCE_NOTICE' => "Dear Customer, the average balance in A/c XXXXX{$acct} is below the required minimum. A service charge applies if it is not restored by ".self::ref((string)($data['grace_date']??'')).". ".self::SIG,
            'LOAN_WAIVER' => "Dear Customer, interest waiver request for loan {$ref}, Rs.{$amt}, was ".self::ref((string)$data['status'])." on {$date}. ".self::SIG,
            // Approved DLT templates from download_templates.csv (text must stay character-for-character identical).
            'LOAN_REJECTED'=>'Your loan application '.$ref.' has been rejected. For details, contact us at +91 8639887269. --JAYALAKSHMI MUTUALLY AIDED COOPERATIVE THRIFT AND CREDIT SOCIETY LTD',
            'LOAN_EMI_SUCCESS'=>'Your EMI of Rs.'.self::money((int)($data['amount_paise']??0)).' for Loan A/c XXXXX'.self::tail((string)($data['loan_account']??''),4).' has been successfully debited on '.$date.'. --JAYALAKSHMI MUTUALLY AIDED COOPERATIVE THRIFT AND CREDIT SOCIETY LTD',
            'LOAN_EMI_FAILED'=>'Your EMI of Rs.'.self::money((int)($data['amount_paise']??0)).' for Loan A/c XXXXX'.self::tail((string)($data['loan_account']??''),4).' failed due to insufficient balance. Please deposit funds. --JAYALAKSHMI MUTUALLY AIDED COOPERATIVE THRIFT AND CREDIT SOCIETY LTD',
            'FD_CREATED'=>'Dear '.$name.', your Fixed Deposit of Rs. '.self::money((int)($data['amount_paise']??0)).' has been successfully created under A/C XXXXX'.self::tail((string)($data['ref']??''),4).' for '.(int)($data['months']??0).' months at '.self::money((int)($data['rate_bps']??0)).'% p.a. Thank you for banking with us! -JAYALAKSHMI MUTUALLY AIDED COOPERATIVE THRIFT AND CREDIT SOCIETY LTD',
            'RD_PAID'=>'Dear Customer, your RD payment of Rs.'.self::money((int)($data['amount_paise']??0)).' for XXXXX'.self::tail((string)($data['ref']??''),4).' has been successfully processed on '.$date.'. --JAYALAKSHMI MUTUALLY AIDED COOPERATIVE THRIFT AND CREDIT SOCIETY LTD',
            'RD_REMINDER'=>'Reminder: Your RD payment of Rs.'.self::money((int)($data['amount_paise']??0)).' for XXXXX'.self::tail((string)($data['ref']??''),4).' is due on '.((string)($data['due_date']??$date)).'.--JAYALAKSHMI MUTUALLY AIDED COOPERATIVE THRIFT AND CREDIT SOCIETY LTD',
            'LOW_BALANCE'=>'Low Balance Alert! Your Current Account XXXXX'.self::tail((string)($data['account']??''),4).' balance is low: Rs.'.self::money((int)($data['balance_paise']??0)).'. Please maintain the required balance to avoid penalties. -JAYALAKSHMI MUTUALLY AIDED COOPERATIVE THRIFT AND CREDIT SOCIETY LTD',
            'TXN_FAILED'=>'Dear Customer, your transaction of Rs.'.self::money((int)($data['amount_paise']??0)).' on '.$date.' has been unsuccessful. The debited amount will be credited to your account within 3-4 business days. We regret the inconvenience. For assistance, call at +91 8639887269. --JAYALAKSHMI MUTUALLY AIDED COOPERATIVE THRIFT AND CREDIT SOCIETY LTD',
            'ACCOUNT_CREATED'=>'Dear '.$name.', thank you for choosing Jayalakshmi Mutually Aided Cooperative Thrift and Credit Society Ltd. Your '.self::label((string)($data['account_type']??''),'Savings').' Account '.self::tail((string)($data['account']??''),4).' is under process and will be activated soon. For any queries, contact +91 8639887269. We appreciate your patience!',
            'ACCOUNT_ACTIVATED'=>'Welcome '.$name.'! Your '.self::label((string)($data['account_type']??''),'Savings').' account ending with XXXX'.self::tail((string)($data['account']??''),4).' is now active. --JAYALAKSHMI MUTUALLY AIDED COOPERATIVE THRIFT AND CREDIT SOCIETY LTD',
            'BENEFICIARY_ADDED'=>'Dear Customer, Beneficiary '.self::label((string)($data['beneficiary']??''),'Beneficiary').' added successfully to your account XXXXX'.self::tail((string)($data['account']??''),4).'. --JAYALAKSHMI MUTUALLY AIDED COOPERATIVE THRIFT AND CREDIT SOCIETY LTD',
            'BENEFICIARY_REMOVED'=>'Dear Customer, Beneficiary '.self::label((string)($data['beneficiary']??''),'Beneficiary').' removed successfully. --JAYALAKSHMI MUTUALLY AIDED COOPERATIVE THRIFT AND CREDIT SOCIETY LTD',
            // DLT-registered 1777-series templates (download_templates.csv). Their registered text starts with the template name.
            'PLATFORM_FEE_DEBIT'=>'PLATFORM_FEE_DEBIT INR '.self::money((int)($data['amount_paise']??0)).' online service charge debited from account ending '.self::tail((string)($data['account']??''),4).'. Transaction ref '.self::ref((string)($data['ref']??'')).'. Jaya Lakshmi Society',
            'SERVICE_FEE_DEBIT'=>'SERVICE_FEE_DEBIT INR '.self::money((int)($data['amount_paise']??0)).' debited for '.self::label((string)($data['service']??''),'Service').' from account ending '.self::tail((string)($data['account']??''),4).'. Ref '.self::ref((string)($data['ref']??'')).'. Jaya Lakshmi Society.',
            'RD_DUE'=>'RD_DUE INR '.self::money((int)($data['amount_paise']??0)).' is due for RD ending '.self::tail((string)($data['ref']??''),4).' on '.((string)($data['due_date']??$date)).'. Jaya Lakshmi Society.',
            'CHEQUE_STATUS'=>'CHEQUE_STATUS Your cheque request '.self::ref((string)($data['ref']??'')).' is '.self::label((string)($data['status']??''),'Updated').'. Contact your branch for details. Jaya Lakshmi Society.',
            'SECURITY_PROFILE_CHANGED'=>'SECURITY_PROFILE_CHANGED Security details on your member profile were updated on '.$date.'. If this was not you, contact your branch. Jaya Lakshmi Society.',
            'LOAN_RECOVERY'=>'LOAN_RECOVERY INR '.self::money((int)($data['amount_paise']??0)).' was recovered from account ending '.self::tail((string)($data['account']??''),4).' for loan ending '.self::tail((string)($data['loan_account']??''),4).'. Ref '.self::ref((string)($data['ref']??'')).'. Jaya Lakshmi Society.',
            'MIN_BALANCE_FEE_DEBIT'=>'MIN_BALANCE_FEE_DEBIT INR '.self::money((int)($data['amount_paise']??0)).' minimum-balance charge for '.((string)($data['billing_month']??'')).' debited from account ending '.self::tail((string)($data['account']??''),4).'. Ref '.self::ref((string)($data['ref']??'')).'. Jaya Lakshmi Society.',
            'SMS_FEE_DEBIT'=>'SMS_FEE_DEBIT INR '.self::money((int)($data['amount_paise']??0)).' SMS service charge for '.((string)($data['billing_month']??'')).' debited from account ending '.self::tail((string)($data['account']??''),4).'. Ref '.self::ref((string)($data['ref']??'')).'. Jaya Lakshmi Society.',
            'LOAN_DISBURSED'=>'LOAN_DISBURSED Loan '.self::ref((string)($data['loan_account']??'')).' disbursed. INR '.self::money((int)($data['amount_paise']??0)).' credited to account ending '.self::tail((string)($data['account']??''),4).'. Total deductions INR '.self::money((int)($data['deductions_paise']??0)).'. Ref '.self::ref((string)($data['ref']??'')).'. Jaya Lakshmi Society.',
            'LOAN_REPAYMENT'=>'LOAN_REPAYMENT We received INR '.self::money((int)($data['amount_paise']??0)).' for loan ending '.self::tail((string)($data['loan_account']??''),4).'. Remaining dues INR '.self::money((int)($data['due_paise']??0)).'. Receipt '.self::ref((string)($data['ref']??'')).'. Jaya Lakshmi Society.',
            'TXN_REVERSAL'=>'TXN_REVERSAL INR '.self::money((int)($data['amount_paise']??0)).' reversed for account ending '.self::tail((string)($data['account']??''),4).'. Original ref '.self::ref((string)($data['original_ref']??'')).'. Reversal ref '.self::ref((string)($data['ref']??'')).'. Jaya Lakshmi Society.',
            'KYC_ACTION_REQUIRED'=>'KYC_ACTION_REQUIRED Please contact your branch regarding KYC request '.self::ref((string)($data['ref']??'')).'. Jaya Lakshmi Society',
            'TRANSFER_FINAL_STATUS'=>'TRANSFER_FINAL_STATUS Your transfer '.self::ref((string)($data['ref']??'')).' was '.self::label((string)($data['status']??''),'Updated').'. Check your account statement for details. Jaya Lakshmi Society.',
            'LOAN_REVIEW_STATUS'=>'LOAN_REVIEW_STATUS Loan application '.self::ref((string)($data['ref']??'')).' is '.self::label((string)($data['status']??''),'Updated').'. Contact your branch for details. Jaya Lakshmi Society.',
            'LOAN_APPLICATION_RECEIVED'=>'LOAN_APPLICATION_RECEIVED We received loan application '.self::ref((string)($data['ref']??'')).' for INR '.self::money((int)($data['amount_paise']??0)).'. Its status is '.self::label((string)($data['status']??''),'Received').'. Jaya Lakshmi Society.',
            'MIN_BALANCE_DAILY_REMINDER'=>'MIN_BALANCE_DAILY_REMINDER Your '.self::label((string)($data['account_type']??''),'Savings').' account ending '.self::tail((string)($data['account']??''),4).' closed at INR '.self::money((int)($data['balance_paise']??0)).' on '.$date.'. Minimum INR '.self::money((int)($data['minimum_paise']??0)).'. Please restore the shortfall of INR '.self::money((int)($data['shortfall_paise']??0)).'. Jaya Lakshmi Society.',
            'LOAN_EMI_OVERDUE'=>'LOAN_EMI_OVERDUE INR '.self::money((int)($data['amount_paise']??0)).' is overdue on loan ending '.self::tail((string)($data['loan_account']??''),4).'. Pay by '.((string)($data['grace_end']??'')).' to avoid applicable penalty. Jaya Lakshmi Society.',
            'LOAN_CLOSED'=>'LOAN_CLOSED Loan ending '.self::tail((string)($data['loan_account']??''),4).' is closed as of '.$date.'. Ref '.self::ref((string)($data['ref']??'')).'. Jaya Lakshmi Society.',
            'FD_OPENED'=>'FD_OPENED Your FD ending '.self::tail((string)($data['ref']??''),4).' was opened on '.$date.'. Funding status '.self::label((string)($data['status']??''),'Pending Funding').'. Ref '.self::ref((string)($data['ref']??'')).'. Jaya Lakshmi Society.',
            'FD_MATURITY_REMINDER'=>'FD_MATURITY_REMINDER Your FD ending '.self::tail((string)($data['ref']??''),4).' matures on '.((string)($data['maturity_date']??'')).'. Contact your branch for instructions. Jaya Lakshmi Society.',
            'RD_OPENED'=>'RD_OPENED Your RD ending '.self::tail((string)($data['ref']??''),4).' was opened on '.$date.'. Ref '.self::ref((string)($data['ref']??'')).'. Jaya Lakshmi Society.',
            default=>throw new \InvalidArgumentException('No approved DLT template for SMS type '.$type),
        };
    }
}
