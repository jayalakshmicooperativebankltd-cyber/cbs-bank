SET NAMES utf8mb4;
INSERT IGNORE INTO branches(code,name,address,active,created_at) VALUES ('HO001','Head Office','Configure production address',1,NOW());

INSERT IGNORE INTO gl_accounts(code,name,category) VALUES
('GL1000','Cash / Vault','ASSET'),
('GL1100','Agent Cash Receivable','ASSET'),
('GL1200','Loan Receivable','ASSET'),
('GL1300','External Clearing','ASSET'),
('GL1400','Inter-Branch Receivable','ASSET'),
('GL2000','Customer Deposits','LIABILITY'),
('GL2100','GST Payable','LIABILITY'),
('GL2200','Suspense Payable','LIABILITY'),
('GL2300','Inter-Branch Payable','LIABILITY'),
('GL4000','Fee Income','INCOME'),
('GL4010','Interest / Finance Income','INCOME'),
('GL5000','Interest Expense','EXPENSE');

INSERT IGNORE INTO role_definitions(code,name,permissions_json,active,created_at) VALUES
('SUPER_ADMIN','Super Administrator','["*"]',1,NOW()),
('ADMIN','Branch Administrator','["branch","customer","account","deposit","loan","collection","cheque","reports","audit"]',1,NOW()),
('STAFF','Branch Staff','["customer","account","deposit","loan","collection","cheque","reports"]',1,NOW()),
('CHECKER','Checker','["approvals","transfers","vouchers","cheques","eod"]',1,NOW()),
('AUDITOR','Auditor','["reports","audit","passbook"]',1,NOW()),
('COLLECTION','Collection Agent','["collection","receipt","customer_search"]',1,NOW()),
('CUSTOMER','Customer','["self_accounts","self_loans","self_receipts","beneficiaries","transfers"]',1,NOW());

INSERT IGNORE INTO connector_registry(code,display_name,connector_type,mode,status,enabled,notes,updated_at) VALUES
('UPI_SANDBOX','Internal UPI Sandbox','UPI','SANDBOX','READY',1,'UAT only. No real-money provider call.',NOW()),
('BANK_H2H','Bank H2H / API Banking','BANK_RAILS','PRODUCTION_LOCKED','PENDING_CREDENTIALS',0,'Enable only after official bank credentials, UAT, webhook/status API and reconciliation approval.',NOW()),
('OTP_EMAIL','Email OTP / Notification','COMMUNICATIONS','CONFIG','PENDING_SMTP',0,'Configure SMTP or approved provider.',NOW()),
('KYC_BUREAU','KYC / Credit Bureau Provider','KYC_BUREAU','PRODUCTION_LOCKED','PENDING_PROVIDER',0,'Provider agreement, consent model and credentials required.',NOW()),
('VIRTUAL_ACCOUNT','Member Virtual Account Provider','BANK_VA','PRODUCTION_LOCKED','PENDING_CREDENTIALS',0,'Member-wise VA mapping adapter slot.',NOW()),
('DYNAMIC_QR','Dynamic QR / UPI Order Provider','BANK_QR','PRODUCTION_LOCKED','PENDING_CREDENTIALS',0,'Dynamic QR/order adapter slot.',NOW());

INSERT IGNORE INTO loan_products(code,name,product_type,default_amount_paise,tenure_days,installment_count,processing_fee_paise,upfront_finance_charge_paise,annual_rate_bps,active) VALUES
('GROUP_5000_6M','Group Loan / JLG','GROUP',500000,180,6,0,0,0,1),
('DAILY_10000_100D','Daily Business / Shopkeeper','DAILY',1000000,100,100,20000,80000,0,1),
('CONSUMER','Consumer Loan','CONSUMER',5000000,365,12,0,0,1800,1),
('GOLD','Gold Loan','GOLD',5000000,180,6,0,0,1500,1);

INSERT IGNORE INTO charge_rules(code,description,account_type,minimum_balance_paise,charge_paise,gst_bps,active) VALUES
('MINBAL_SAV','Savings minimum balance non-maintenance','SAVINGS',500000,10000,1800,1);

INSERT IGNORE INTO master_records(master_type,code,name,branch_id,parent_code,numeric_value,config_json,active,created_at,updated_at) VALUES
('region','REG01','Andhra Pradesh / Telangana',NULL,'',0,'{}',1,NOW(),NOW()),
('zone','ZONE01','Central Zone',NULL,'',0,'{}',1,NOW(),NOW()),
('plan_roi','SAVINGS_STD','Savings Standard ROI (bps)',NULL,'',350,'{}',1,NOW(),NOW()),
('commission','DEFAULT','Default Commission Plan',NULL,'',0,'{}',1,NOW(),NOW()),
('rank','FIELD','Field Advisor',NULL,'',0,'{}',1,NOW(),NOW()),
('bank','INTERNAL','Internal / Cash Clearing',NULL,'',0,'{}',1,NOW(),NOW()),
('deposit','FD_STD','Standard Fixed Deposit',NULL,'',0,'{}',1,NOW(),NOW()),
('deposit','RD_STD','Standard Recurring Deposit',NULL,'',0,'{}',1,NOW(),NOW()),
('admission_fee','DEFAULT','Admission Fee',NULL,'',10000,'{}',1,NOW(),NOW()),
('share_fee','DEFAULT','Share Face Value',NULL,'',10000,'{}',1,NOW(),NOW()),
('fd_charge','PREMATURE','FD Premature Penalty (bps)',NULL,'',100,'{}',1,NOW(),NOW()),
('payment_charge','INTERNAL','Internal Transfer Charge',NULL,'',0,'{}',1,NOW(),NOW());
