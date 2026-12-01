-- JAYALAKSHMI CBS PHP V7 - MySQL/MariaDB schema
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS=0;

CREATE TABLE IF NOT EXISTS branches (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	code VARCHAR(16) NOT NULL, 
	name VARCHAR(120) NOT NULL, 
	address VARCHAR(255), 
	active BOOL, 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	UNIQUE (code)
);

CREATE TABLE IF NOT EXISTS customers (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	cif VARCHAR(32), 
	member_id VARCHAR(32), 
	branch_id INTEGER NOT NULL, 
	name VARCHAR(120) NOT NULL, 
	father_name VARCHAR(120), 
	mobile VARCHAR(20), 
	pan VARCHAR(20), 
	aadhaar_masked VARCHAR(20), 
	address VARCHAR(255), 
	nominee VARCHAR(120), 
	kyc_status VARCHAR(20), 
	approval_status VARCHAR(20) NOT NULL DEFAULT 'APPROVED',
	approval_note VARCHAR(255),
	approved_at DATETIME,
	status VARCHAR(24) NOT NULL DEFAULT 'ACTIVE',
	kyc_verified_by INTEGER NULL,
	kyc_verified_at DATETIME NULL,
	kyc_branch_remarks VARCHAR(255) NULL,
	kyc_approved_by INTEGER NULL,
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id)
);

CREATE TABLE IF NOT EXISTS customer_bank_info (
	id INTEGER NOT NULL AUTO_INCREMENT,
	customer_id INTEGER NOT NULL,
	bank_name VARCHAR(120) NOT NULL,
	account_no VARCHAR(64) NOT NULL,
	ifsc VARCHAR(32) NOT NULL,
	bank_cust_id VARCHAR(64),
	account_type VARCHAR(24),
	virtual_account_number VARCHAR(64),
	account_holder_name VARCHAR(120),
	bank_branch VARCHAR(120),
	created_by INTEGER NULL,
	created_at DATETIME,
	PRIMARY KEY (id),
	FOREIGN KEY(customer_id) REFERENCES customers (id)
);

CREATE TABLE IF NOT EXISTS account_opening_requests (
	id INTEGER NOT NULL AUTO_INCREMENT,
	request_ref VARCHAR(64) NOT NULL,
	customer_id INTEGER NOT NULL,
	branch_id INTEGER NOT NULL,
	account_type VARCHAR(24) NOT NULL,
	product_code VARCHAR(32) NOT NULL DEFAULT '',
	minimum_balance_paise BIGINT NOT NULL DEFAULT 0,
	status VARCHAR(24) NOT NULL DEFAULT 'PENDING_APPROVAL',
	created_by INTEGER NOT NULL,
	decided_by INTEGER NULL,
	decision_note VARCHAR(255) NULL,
	account_id INTEGER NULL,
	created_at DATETIME,
	decided_at DATETIME,
	opening_date DATE NULL,
	plan_code VARCHAR(32) NULL,
	account_holder VARCHAR(16) NULL,
	mandate_operation VARCHAR(32) NULL,
	payment_type VARCHAR(24) NULL,
	advisor_code VARCHAR(64) NULL,
	company_name VARCHAR(120) NULL,
	PRIMARY KEY (id),
	UNIQUE KEY uk_account_opening_ref (request_ref)
);

CREATE TABLE IF NOT EXISTS virtual_account_mappings (
	id INTEGER NOT NULL AUTO_INCREMENT,
	customer_id INTEGER NOT NULL,
	account_id INTEGER NOT NULL,
	branch_id INTEGER NOT NULL,
	bank_id INTEGER NOT NULL DEFAULT 0,
	bank_code VARCHAR(48) NOT NULL DEFAULT '',
	master_account_id INTEGER NULL,
	request_reference VARCHAR(100) NOT NULL,
	bank_reference VARCHAR(150) NULL,
	virtual_account_number VARCHAR(100) NULL,
	ifsc VARCHAR(20) NULL,
	status VARCHAR(30) NOT NULL DEFAULT 'ALLOCATION_PENDING',
	requested_by INTEGER NOT NULL,
	approved_by INTEGER NULL,
	created_at DATETIME,
	updated_at DATETIME,
	PRIMARY KEY (id),
	UNIQUE KEY uq_va_request (request_reference)
);

CREATE UNIQUE INDEX ix_customers_cif ON customers (cif);

CREATE INDEX ix_customers_mobile ON customers (mobile);

CREATE UNIQUE INDEX ix_customers_member_id ON customers (member_id);


CREATE TABLE IF NOT EXISTS users (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	username VARCHAR(64) NOT NULL, 
	password_hash VARCHAR(255) NOT NULL, 
	`role` VARCHAR(24) NOT NULL, 
	branch_id INTEGER, 
	customer_id INTEGER, 
	display_name VARCHAR(120), 
	active BOOL, 
	failed_login_count INTEGER NOT NULL DEFAULT 0, 
	locked_until DATETIME, 
	last_login_at DATETIME, 
	password_changed_at DATETIME, 
	mfa_enabled BOOL NOT NULL DEFAULT 0, 
	mfa_secret_enc TEXT, 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	UNIQUE (username), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id)
);

CREATE TABLE IF NOT EXISTS employee_roles (
	id INTEGER NOT NULL AUTO_INCREMENT,
	role_code VARCHAR(32) NOT NULL,
	role_name VARCHAR(96) NOT NULL,
	department VARCHAR(96) NOT NULL,
	designation VARCHAR(96) NOT NULL,
	branch_scope VARCHAR(24) NOT NULL DEFAULT 'OWN_BRANCH',
	status VARCHAR(16) NOT NULL DEFAULT 'ACTIVE',
	created_by INTEGER,
	updated_by INTEGER,
	created_at DATETIME,
	updated_at DATETIME,
	PRIMARY KEY (id),
	UNIQUE KEY uk_employee_roles_code (role_code)
);

CREATE TABLE IF NOT EXISTS employee_role_permissions (
	id INTEGER NOT NULL AUTO_INCREMENT,
	role_id INTEGER NOT NULL,
	module_code VARCHAR(32) NOT NULL,
	can_view TINYINT(1) NOT NULL DEFAULT 0,
	can_create TINYINT(1) NOT NULL DEFAULT 0,
	can_edit TINYINT(1) NOT NULL DEFAULT 0,
	can_approve TINYINT(1) NOT NULL DEFAULT 0,
	can_delete TINYINT(1) NOT NULL DEFAULT 0,
	can_print TINYINT(1) NOT NULL DEFAULT 0,
	can_export TINYINT(1) NOT NULL DEFAULT 0,
	PRIMARY KEY (id),
	UNIQUE KEY uk_employee_role_module (role_id, module_code)
);

CREATE TABLE IF NOT EXISTS accounts (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	account_no VARCHAR(32) NOT NULL, 
	customer_id INTEGER NOT NULL, 
	branch_id INTEGER NOT NULL, 
	account_type VARCHAR(24) NOT NULL, 
	balance_paise BIGINT, 
	minimum_balance_paise BIGINT, 
	status VARCHAR(20), 
	approval_status VARCHAR(20) NOT NULL DEFAULT 'APPROVED',
	approval_note VARCHAR(255),
	approved_at DATETIME,
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id)
);

CREATE TABLE IF NOT EXISTS virtual_accounts (
	id INTEGER NOT NULL AUTO_INCREMENT,
	va_number VARCHAR(32) NOT NULL,
	customer_id INTEGER NOT NULL,
	account_id INTEGER NULL,
	branch_id INTEGER NOT NULL,
	bank_name VARCHAR(96) NOT NULL DEFAULT 'JAYALAKSHMI SOCIETY',
	ifsc VARCHAR(16) NOT NULL DEFAULT 'JLKC0000001',
	status VARCHAR(16) NOT NULL DEFAULT 'ACTIVE',
	created_by INTEGER,
	created_at DATETIME,
	PRIMARY KEY (id),
	UNIQUE KEY uk_virtual_accounts_va (va_number)
);

CREATE UNIQUE INDEX ix_accounts_account_no ON accounts (account_no);

CREATE TABLE IF NOT EXISTS gl_accounts (
	code VARCHAR(32) NOT NULL, 
	name VARCHAR(120) NOT NULL, 
	category VARCHAR(24) NOT NULL, 
	PRIMARY KEY (code)
);

CREATE TABLE IF NOT EXISTS journal_entries (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	reference VARCHAR(64), 
	description VARCHAR(255), 
	branch_id INTEGER, 
	business_date VARCHAR(10), 
	source_module VARCHAR(48), 
	idempotency_key VARCHAR(96), 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id)
);

CREATE UNIQUE INDEX ix_journal_entries_reference ON journal_entries (reference);

CREATE INDEX ix_journal_entries_branch_id ON journal_entries (branch_id);

CREATE INDEX ix_journal_entries_business_date ON journal_entries (business_date);

CREATE UNIQUE INDEX ix_journal_entries_idempotency_key ON journal_entries (idempotency_key);

CREATE TABLE IF NOT EXISTS journal_lines (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	entry_id INTEGER NOT NULL, 
	gl_code VARCHAR(32), 
	side VARCHAR(6) NOT NULL, 
	amount_paise BIGINT NOT NULL, 
	account_id INTEGER, 
	PRIMARY KEY (id), 
	FOREIGN KEY(entry_id) REFERENCES journal_entries (id), 
	FOREIGN KEY(gl_code) REFERENCES gl_accounts (code), 
	FOREIGN KEY(account_id) REFERENCES accounts (id)
);

CREATE TABLE IF NOT EXISTS loan_products (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	code VARCHAR(48) NOT NULL, 
	name VARCHAR(120) NOT NULL, 
	product_type VARCHAR(24) NOT NULL, 
	default_amount_paise BIGINT, 
	tenure_days INTEGER, 
	installment_count INTEGER, 
	processing_fee_paise BIGINT, 
	upfront_finance_charge_paise BIGINT, 
	annual_rate_bps INTEGER, 
	active BOOL, 
	PRIMARY KEY (id), 
	UNIQUE (code)
);

CREATE TABLE IF NOT EXISTS loan_groups (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	group_code VARCHAR(48), 
	branch_id INTEGER, 
	product_id INTEGER, 
	status VARCHAR(24), 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(product_id) REFERENCES loan_products (id)
);

CREATE UNIQUE INDEX ix_loan_groups_group_code ON loan_groups (group_code);

CREATE TABLE IF NOT EXISTS loans (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	loan_account_no VARCHAR(48), 
	customer_id INTEGER NOT NULL, 
	branch_id INTEGER, 
	product_id INTEGER, 
	group_id INTEGER, 
	sanctioned_paise BIGINT, 
	net_disbursed_paise BIGINT, 
	outstanding_paise BIGINT, 
	status VARCHAR(24), 
	approved_by INTEGER, 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(product_id) REFERENCES loan_products (id), 
	FOREIGN KEY(group_id) REFERENCES loan_groups (id), 
	FOREIGN KEY(approved_by) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_loans_loan_account_no ON loans (loan_account_no);

CREATE TABLE IF NOT EXISTS loan_schedules (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	loan_id INTEGER, 
	installment_no INTEGER, 
	due_date VARCHAR(10), 
	due_paise BIGINT, 
	paid_paise BIGINT, 
	status VARCHAR(20), 
	PRIMARY KEY (id), 
	UNIQUE (loan_id, installment_no), 
	FOREIGN KEY(loan_id) REFERENCES loans (id)
);

CREATE TABLE IF NOT EXISTS gold_collateral (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	loan_id INTEGER, 
	packet_no VARCHAR(48), 
	gross_weight FLOAT, 
	net_weight FLOAT, 
	purity FLOAT, 
	valuation_paise BIGINT, 
	ltv_bps INTEGER, 
	vault_location VARCHAR(64), 
	PRIMARY KEY (id), 
	UNIQUE (loan_id), 
	FOREIGN KEY(loan_id) REFERENCES loans (id), 
	UNIQUE (packet_no)
);

CREATE TABLE IF NOT EXISTS collections (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	collection_ref VARCHAR(64), 
	client_request_id VARCHAR(96), 
	loan_id INTEGER, 
	agent_user_id INTEGER, 
	branch_id INTEGER, 
	amount_paise BIGINT, 
	mode VARCHAR(16), 
	state VARCHAR(40), 
	collected_at DATETIME, 
	settled_at DATETIME, 
	PRIMARY KEY (id), 
	UNIQUE (collection_ref), 
	FOREIGN KEY(loan_id) REFERENCES loans (id), 
	FOREIGN KEY(agent_user_id) REFERENCES users (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id)
);

CREATE UNIQUE INDEX ix_collections_client_request_id ON collections (client_request_id);

CREATE TABLE IF NOT EXISTS field_visits (
	id INTEGER NOT NULL AUTO_INCREMENT,
	visit_ref VARCHAR(64) NOT NULL,
	client_request_id VARCHAR(96) NOT NULL,
	agent_user_id INTEGER NOT NULL,
	branch_id INTEGER NOT NULL,
	customer_id INTEGER,
	loan_id INTEGER,
	outcome VARCHAR(32) NOT NULL,
	notes VARCHAR(500),
	visited_at DATETIME NOT NULL,
	created_at DATETIME NOT NULL,
	PRIMARY KEY (id),
	UNIQUE (visit_ref),
	UNIQUE (client_request_id),
	FOREIGN KEY(agent_user_id) REFERENCES users (id),
	FOREIGN KEY(branch_id) REFERENCES branches (id),
	FOREIGN KEY(customer_id) REFERENCES customers (id),
	FOREIGN KEY(loan_id) REFERENCES loans (id)
);

CREATE INDEX ix_field_visits_agent_date ON field_visits (agent_user_id, visited_at);

CREATE TABLE IF NOT EXISTS receipts (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	receipt_no VARCHAR(64), 
	reference VARCHAR(64), 
	customer_id INTEGER, 
	service_type VARCHAR(48), 
	amount_paise BIGINT, 
	charges_paise BIGINT, 
	tax_paise BIGINT, 
	total_paise BIGINT, 
	status VARCHAR(16), 
	channel VARCHAR(24), 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id)
);

CREATE UNIQUE INDEX ix_receipts_receipt_no ON receipts (receipt_no);

CREATE INDEX ix_receipts_reference ON receipts (reference);

CREATE TABLE IF NOT EXISTS notifications (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	customer_id INTEGER, 
	channel VARCHAR(16), 
	message TEXT, 
	status VARCHAR(20), 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id)
);

CREATE TABLE IF NOT EXISTS audit_events (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	actor_user_id INTEGER, 
	action VARCHAR(80), 
	entity_type VARCHAR(40), 
	entity_id VARCHAR(64), 
	details TEXT, 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(actor_user_id) REFERENCES users (id)
);

CREATE TABLE IF NOT EXISTS charge_rules (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	code VARCHAR(48), 
	description VARCHAR(160), 
	account_type VARCHAR(24), 
	minimum_balance_paise BIGINT, 
	charge_paise BIGINT, 
	gst_bps INTEGER, 
	active BOOL, 
	PRIMARY KEY (id), 
	UNIQUE (code)
);

CREATE TABLE IF NOT EXISTS charge_postings (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	account_id INTEGER, 
	charge_rule_id INTEGER, 
	period_key VARCHAR(12), 
	total_paise BIGINT, 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	UNIQUE (account_id, charge_rule_id, period_key), 
	FOREIGN KEY(account_id) REFERENCES accounts (id), 
	FOREIGN KEY(charge_rule_id) REFERENCES charge_rules (id)
);

CREATE TABLE IF NOT EXISTS teller_tills (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	branch_id INTEGER, 
	user_id INTEGER, 
	business_date VARCHAR(10), 
	opening_paise BIGINT, 
	closing_paise BIGINT, 
	status VARCHAR(16), 
	PRIMARY KEY (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(user_id) REFERENCES users (id)
);

CREATE TABLE IF NOT EXISTS mandates (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	customer_id INTEGER, 
	debit_account_id INTEGER, 
	loan_id INTEGER, 
	amount_paise BIGINT, 
	frequency VARCHAR(24), 
	authorized BOOL, 
	status VARCHAR(20), 
	PRIMARY KEY (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id), 
	FOREIGN KEY(debit_account_id) REFERENCES accounts (id), 
	FOREIGN KEY(loan_id) REFERENCES loans (id)
);

CREATE TABLE IF NOT EXISTS migration_batches (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	batch_code VARCHAR(64), 
	branch_id INTEGER, 
	filename VARCHAR(255), 
	file_format VARCHAR(16), 
	status VARCHAR(24), 
	dry_run_summary TEXT, 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	UNIQUE (batch_code), 
	FOREIGN KEY(branch_id) REFERENCES branches (id)
);

CREATE TABLE IF NOT EXISTS migration_rows (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	batch_id INTEGER, 
	row_no INTEGER, 
	payload TEXT, 
	validation_status VARCHAR(20), 
	error TEXT, 
	PRIMARY KEY (id), 
	FOREIGN KEY(batch_id) REFERENCES migration_batches (id)
);

CREATE TABLE IF NOT EXISTS service_work_items (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	service_id VARCHAR(96) NOT NULL, 
	work_ref VARCHAR(64) NOT NULL, 
	branch_id INTEGER, 
	entity_ref VARCHAR(96), 
	payload TEXT, 
	status VARCHAR(24), 
	maker_user_id INTEGER, 
	checker_user_id INTEGER, 
	created_at DATETIME, 
	updated_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(maker_user_id) REFERENCES users (id), 
	FOREIGN KEY(checker_user_id) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_service_work_items_work_ref ON service_work_items (work_ref);

CREATE INDEX ix_service_work_items_service_id ON service_work_items (service_id);

CREATE TABLE IF NOT EXISTS approval_requests (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	request_ref VARCHAR(64) NOT NULL, 
	module VARCHAR(64) NOT NULL, 
	action VARCHAR(64) NOT NULL, 
	entity_type VARCHAR(48) NOT NULL, 
	entity_id VARCHAR(96) NOT NULL, 
	payload TEXT, 
	status VARCHAR(24), 
	maker_user_id INTEGER NOT NULL, 
	checker_user_id INTEGER, 
	maker_at DATETIME, 
	checker_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(maker_user_id) REFERENCES users (id), 
	FOREIGN KEY(checker_user_id) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_approval_requests_request_ref ON approval_requests (request_ref);

CREATE TABLE IF NOT EXISTS interest_rate_versions (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	product_type VARCHAR(32) NOT NULL, 
	annual_rate_bps INTEGER NOT NULL, 
	effective_from VARCHAR(10) NOT NULL, 
	effective_to VARCHAR(10), 
	active BOOL, 
	created_by INTEGER, 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(created_by) REFERENCES users (id)
);

CREATE INDEX ix_interest_rate_versions_product_type ON interest_rate_versions (product_type);

CREATE TABLE IF NOT EXISTS interest_accruals (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	accrual_ref VARCHAR(64) NOT NULL, 
	account_id INTEGER, 
	loan_id INTEGER, 
	business_date VARCHAR(10) NOT NULL, 
	rate_bps INTEGER NOT NULL, 
	amount_paise BIGINT NOT NULL, 
	status VARCHAR(20), 
	posting_reference VARCHAR(64), 
	PRIMARY KEY (id), 
	CONSTRAINT uq_interest_accrual_scope UNIQUE (account_id, loan_id, business_date, status), 
	FOREIGN KEY(account_id) REFERENCES accounts (id), 
	FOREIGN KEY(loan_id) REFERENCES loans (id)
);

CREATE UNIQUE INDEX ix_interest_accruals_accrual_ref ON interest_accruals (accrual_ref);

CREATE INDEX ix_interest_accruals_business_date ON interest_accruals (business_date);

CREATE TABLE IF NOT EXISTS period_close_runs (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	period_type VARCHAR(16) NOT NULL, 
	period_key VARCHAR(16) NOT NULL, 
	branch_id INTEGER, 
	status VARCHAR(24), 
	precheck_json TEXT, 
	closed_by INTEGER, 
	closed_at DATETIME, 
	PRIMARY KEY (id), 
	CONSTRAINT uq_period_close UNIQUE (period_type, period_key, branch_id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(closed_by) REFERENCES users (id)
);

CREATE INDEX ix_period_close_runs_period_key ON period_close_runs (period_key);

CREATE TABLE IF NOT EXISTS customer_change_requests (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	change_ref VARCHAR(64) NOT NULL, 
	customer_id INTEGER NOT NULL, 
	field_name VARCHAR(48) NOT NULL, 
	old_value TEXT, 
	new_value TEXT, 
	status VARCHAR(24), 
	requested_by INTEGER NOT NULL, 
	approved_by INTEGER, 
	created_at DATETIME, 
	approved_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id), 
	FOREIGN KEY(requested_by) REFERENCES users (id), 
	FOREIGN KEY(approved_by) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_customer_change_requests_change_ref ON customer_change_requests (change_ref);

CREATE TABLE IF NOT EXISTS recovery_cases (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	recovery_ref VARCHAR(64) NOT NULL, 
	loan_id INTEGER NOT NULL, 
	dpd_days INTEGER, 
	bucket VARCHAR(32), 
	classification VARCHAR(32), 
	assigned_user_id INTEGER, 
	promise_date VARCHAR(10), 
	promise_amount_paise BIGINT, 
	status VARCHAR(24), 
	created_at DATETIME, 
	updated_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(loan_id) REFERENCES loans (id), 
	FOREIGN KEY(assigned_user_id) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_recovery_cases_recovery_ref ON recovery_cases (recovery_ref);

CREATE TABLE IF NOT EXISTS recovery_actions (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	recovery_case_id INTEGER NOT NULL, 
	action_type VARCHAR(32) NOT NULL, 
	notes TEXT, 
	actor_user_id INTEGER, 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(recovery_case_id) REFERENCES recovery_cases (id), 
	FOREIGN KEY(actor_user_id) REFERENCES users (id)
);

CREATE TABLE IF NOT EXISTS document_records (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	document_ref VARCHAR(64) NOT NULL, 
	owner_type VARCHAR(32) NOT NULL, 
	owner_id VARCHAR(96) NOT NULL, 
	document_type VARCHAR(64) NOT NULL, 
	version_no INTEGER, 
	file_name VARCHAR(255) NOT NULL, 
	storage_path VARCHAR(500) NOT NULL, 
	sha256 VARCHAR(64) NOT NULL, 
	expiry_date VARCHAR(10), 
	status VARCHAR(24), 
	uploaded_by INTEGER, 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(uploaded_by) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_document_records_document_ref ON document_records (document_ref);

CREATE TABLE IF NOT EXISTS cashier_withdrawal_documents (
	id INTEGER NOT NULL AUTO_INCREMENT,
	document_ref VARCHAR(64) NOT NULL,
	customer_id INTEGER NOT NULL,
	account_no VARCHAR(32) NOT NULL,
	document_type VARCHAR(24) NOT NULL,
	file_name VARCHAR(255) NOT NULL,
	storage_path VARCHAR(500) NOT NULL,
	mime_type VARCHAR(80),
	size_bytes INTEGER,
	sha256 VARCHAR(64) NOT NULL,
	uploaded_by INTEGER,
	created_at DATETIME,
	PRIMARY KEY (id),
	UNIQUE KEY ix_cashier_wd_ref (document_ref),
	KEY ix_cashier_wd_account (account_no),
	KEY ix_cashier_wd_customer (customer_id)
);

CREATE TABLE IF NOT EXISTS suspense_items (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	suspense_ref VARCHAR(64) NOT NULL, 
	branch_id INTEGER NOT NULL, 
	external_reference VARCHAR(128), 
	amount_paise BIGINT NOT NULL, 
	description VARCHAR(255), 
	status VARCHAR(24), 
	mapped_account_id INTEGER, 
	created_by INTEGER, 
	resolved_by INTEGER, 
	created_at DATETIME, 
	resolved_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(mapped_account_id) REFERENCES accounts (id), 
	FOREIGN KEY(created_by) REFERENCES users (id), 
	FOREIGN KEY(resolved_by) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_suspense_items_suspense_ref ON suspense_items (suspense_ref);

CREATE INDEX ix_suspense_items_external_reference ON suspense_items (external_reference);

CREATE TABLE IF NOT EXISTS tax_rules (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	code VARCHAR(48) NOT NULL, 
	description VARCHAR(160), 
	rate_bps INTEGER, 
	threshold_paise BIGINT, 
	effective_from VARCHAR(10) NOT NULL, 
	active BOOL, 
	PRIMARY KEY (id)
);

CREATE UNIQUE INDEX ix_tax_rules_code ON tax_rules (code);

CREATE TABLE IF NOT EXISTS tax_postings (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	tax_ref VARCHAR(64) NOT NULL, 
	customer_id INTEGER, 
	account_id INTEGER, 
	tax_rule_id INTEGER, 
	taxable_paise BIGINT, 
	tax_paise BIGINT, 
	period_key VARCHAR(16), 
	posting_reference VARCHAR(64), 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id), 
	FOREIGN KEY(account_id) REFERENCES accounts (id), 
	FOREIGN KEY(tax_rule_id) REFERENCES tax_rules (id)
);

CREATE INDEX ix_tax_postings_period_key ON tax_postings (period_key);

CREATE UNIQUE INDEX ix_tax_postings_tax_ref ON tax_postings (tax_ref);

CREATE TABLE IF NOT EXISTS interbranch_transfers (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	transfer_ref VARCHAR(64) NOT NULL, 
	from_branch_id INTEGER NOT NULL, 
	to_branch_id INTEGER NOT NULL, 
	amount_paise BIGINT NOT NULL, 
	description VARCHAR(255), 
	status VARCHAR(24), 
	maker_user_id INTEGER NOT NULL, 
	checker_user_id INTEGER, 
	created_at DATETIME, 
	settled_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(from_branch_id) REFERENCES branches (id), 
	FOREIGN KEY(to_branch_id) REFERENCES branches (id), 
	FOREIGN KEY(maker_user_id) REFERENCES users (id), 
	FOREIGN KEY(checker_user_id) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_interbranch_transfers_transfer_ref ON interbranch_transfers (transfer_ref);

CREATE TABLE IF NOT EXISTS user_access_reviews (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	review_ref VARCHAR(64) NOT NULL, 
	target_user_id INTEGER NOT NULL, 
	risk_level VARCHAR(24), 
	recommendation VARCHAR(64), 
	status VARCHAR(24), 
	reviewer_user_id INTEGER, 
	notes TEXT, 
	created_at DATETIME, 
	completed_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(target_user_id) REFERENCES users (id), 
	FOREIGN KEY(reviewer_user_id) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_user_access_reviews_review_ref ON user_access_reviews (review_ref);

CREATE TABLE IF NOT EXISTS fraud_rules (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	code VARCHAR(48) NOT NULL, 
	description VARCHAR(160), 
	rule_type VARCHAR(32) NOT NULL, 
	threshold_value BIGINT, 
	action VARCHAR(24), 
	active BOOL, 
	PRIMARY KEY (id)
);

CREATE UNIQUE INDEX ix_fraud_rules_code ON fraud_rules (code);

CREATE TABLE IF NOT EXISTS fraud_alerts (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	alert_ref VARCHAR(64) NOT NULL, 
	rule_code VARCHAR(48) NOT NULL, 
	customer_id INTEGER, 
	account_id INTEGER, 
	transaction_reference VARCHAR(96), 
	risk_score INTEGER, 
	details TEXT, 
	status VARCHAR(24), 
	created_at DATETIME, 
	resolved_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id), 
	FOREIGN KEY(account_id) REFERENCES accounts (id)
);

CREATE UNIQUE INDEX ix_fraud_alerts_alert_ref ON fraud_alerts (alert_ref);

CREATE TABLE IF NOT EXISTS compliance_screenings (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	screening_ref VARCHAR(64) NOT NULL, 
	customer_id INTEGER NOT NULL, 
	screening_type VARCHAR(32) NOT NULL, 
	provider VARCHAR(64), 
	result VARCHAR(32), 
	details TEXT, 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id)
);

CREATE UNIQUE INDEX ix_compliance_screenings_screening_ref ON compliance_screenings (screening_ref);

CREATE TABLE IF NOT EXISTS bureau_consents (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	consent_ref VARCHAR(64) NOT NULL, 
	customer_id INTEGER NOT NULL, 
	consent_text TEXT, 
	consented BOOL, 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id)
);

CREATE UNIQUE INDEX ix_bureau_consents_consent_ref ON bureau_consents (consent_ref);

CREATE TABLE IF NOT EXISTS bureau_reports (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	report_ref VARCHAR(64) NOT NULL, 
	customer_id INTEGER NOT NULL, 
	provider VARCHAR(64), 
	score INTEGER, 
	status VARCHAR(32), 
	raw_summary TEXT, 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id)
);

CREATE UNIQUE INDEX ix_bureau_reports_report_ref ON bureau_reports (report_ref);

CREATE TABLE IF NOT EXISTS card_records (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	card_ref VARCHAR(64) NOT NULL, 
	customer_id INTEGER NOT NULL, 
	account_id INTEGER NOT NULL, 
	masked_pan VARCHAR(32), 
	daily_atm_limit_paise BIGINT, 
	daily_pos_limit_paise BIGINT, 
	status VARCHAR(24), 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id), 
	FOREIGN KEY(account_id) REFERENCES accounts (id)
);

CREATE UNIQUE INDEX ix_card_records_card_ref ON card_records (card_ref);

CREATE TABLE IF NOT EXISTS card_disputes (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	dispute_ref VARCHAR(64) NOT NULL, 
	card_id INTEGER NOT NULL, 
	transaction_reference VARCHAR(96) NOT NULL, 
	amount_paise BIGINT NOT NULL, 
	reason VARCHAR(255), 
	status VARCHAR(24), 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(card_id) REFERENCES card_records (id)
);

CREATE UNIQUE INDEX ix_card_disputes_dispute_ref ON card_disputes (dispute_ref);

CREATE TABLE IF NOT EXISTS deposit_liens (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	lien_ref VARCHAR(64) NOT NULL, 
	account_id INTEGER NOT NULL, 
	amount_paise BIGINT NOT NULL, 
	reason VARCHAR(255), 
	status VARCHAR(24), 
	created_by INTEGER, 
	released_by INTEGER, 
	created_at DATETIME, 
	released_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(account_id) REFERENCES accounts (id), 
	FOREIGN KEY(created_by) REFERENCES users (id), 
	FOREIGN KEY(released_by) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_deposit_liens_lien_ref ON deposit_liens (lien_ref);

CREATE TABLE IF NOT EXISTS gold_auctions (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	auction_ref VARCHAR(64) NOT NULL, 
	loan_id INTEGER NOT NULL, 
	collateral_id INTEGER NOT NULL, 
	notice_date VARCHAR(10), 
	auction_date VARCHAR(10), 
	reserve_price_paise BIGINT, 
	sale_amount_paise BIGINT, 
	status VARCHAR(24), 
	created_by INTEGER, 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(loan_id) REFERENCES loans (id), 
	FOREIGN KEY(collateral_id) REFERENCES gold_collateral (id), 
	FOREIGN KEY(created_by) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_gold_auctions_auction_ref ON gold_auctions (auction_ref);

CREATE TABLE IF NOT EXISTS system_incidents (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	incident_ref VARCHAR(64) NOT NULL, 
	severity VARCHAR(16) NOT NULL, 
	service_name VARCHAR(96) NOT NULL, 
	summary VARCHAR(255) NOT NULL, 
	status VARCHAR(24), 
	opened_by INTEGER, 
	opened_at DATETIME, 
	resolved_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(opened_by) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_system_incidents_incident_ref ON system_incidents (incident_ref);

CREATE TABLE IF NOT EXISTS data_jobs (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	job_ref VARCHAR(64) NOT NULL, 
	job_type VARCHAR(32) NOT NULL, 
	scope VARCHAR(64), 
	output_path VARCHAR(500), 
	status VARCHAR(24), 
	requested_by INTEGER, 
	created_at DATETIME, 
	completed_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(requested_by) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_data_jobs_job_ref ON data_jobs (job_ref);

CREATE TABLE IF NOT EXISTS payment_orders (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	order_ref VARCHAR(64) NOT NULL, 
	idempotency_key VARCHAR(96) NOT NULL, 
	customer_id INTEGER, 
	account_id INTEGER, 
	branch_id INTEGER, 
	rail VARCHAR(24), 
	provider VARCHAR(64), 
	direction VARCHAR(16), 
	amount_paise BIGINT NOT NULL, 
	status VARCHAR(24), 
	external_reference VARCHAR(96), 
	note VARCHAR(255), 
	is_sandbox BOOL, 
	created_by INTEGER, 
	confirmed_by INTEGER, 
	created_at DATETIME, 
	updated_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id), 
	FOREIGN KEY(account_id) REFERENCES accounts (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(created_by) REFERENCES users (id), 
	FOREIGN KEY(confirmed_by) REFERENCES users (id)
);

CREATE INDEX ix_payment_orders_status ON payment_orders (status);

CREATE UNIQUE INDEX ix_payment_orders_order_ref ON payment_orders (order_ref);

CREATE INDEX ix_payment_orders_branch_id ON payment_orders (branch_id);

CREATE UNIQUE INDEX ix_payment_orders_idempotency_key ON payment_orders (idempotency_key);

CREATE TABLE IF NOT EXISTS payment_events (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	order_id INTEGER NOT NULL, 
	event_type VARCHAR(32) NOT NULL, 
	payload TEXT, 
	actor_user_id INTEGER, 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(order_id) REFERENCES payment_orders (id), 
	FOREIGN KEY(actor_user_id) REFERENCES users (id)
);

CREATE INDEX ix_payment_events_order_id ON payment_events (order_id);

CREATE TABLE IF NOT EXISTS reconciliation_items (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	recon_ref VARCHAR(64) NOT NULL, 
	branch_id INTEGER, 
	source VARCHAR(48) NOT NULL, 
	source_reference VARCHAR(96) NOT NULL, 
	amount_paise BIGINT, 
	external_status VARCHAR(32), 
	ledger_status VARCHAR(32), 
	status VARCHAR(32), 
	notes TEXT, 
	created_at DATETIME, 
	resolved_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id)
);

CREATE INDEX ix_reconciliation_items_branch_id ON reconciliation_items (branch_id);

CREATE INDEX ix_reconciliation_items_status ON reconciliation_items (status);

CREATE INDEX ix_reconciliation_items_source_reference ON reconciliation_items (source_reference);

CREATE UNIQUE INDEX ix_reconciliation_items_recon_ref ON reconciliation_items (recon_ref);

CREATE TABLE IF NOT EXISTS branch_day_closes (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	close_ref VARCHAR(64) NOT NULL, 
	branch_id INTEGER NOT NULL, 
	business_date VARCHAR(10) NOT NULL, 
	status VARCHAR(24), 
	report_json TEXT, 
	closed_by INTEGER, 
	closed_at DATETIME, 
	PRIMARY KEY (id), 
	CONSTRAINT uq_branch_business_date_close UNIQUE (branch_id, business_date), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(closed_by) REFERENCES users (id)
);

CREATE INDEX ix_branch_day_closes_business_date ON branch_day_closes (business_date);

CREATE UNIQUE INDEX ix_branch_day_closes_close_ref ON branch_day_closes (close_ref);

CREATE INDEX ix_branch_day_closes_branch_id ON branch_day_closes (branch_id);

CREATE TABLE IF NOT EXISTS connector_registry (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	code VARCHAR(48) NOT NULL, 
	display_name VARCHAR(120) NOT NULL, 
	connector_type VARCHAR(32) NOT NULL, 
	mode VARCHAR(24), 
	status VARCHAR(24), 
	enabled BOOL, 
	notes TEXT, 
	updated_at DATETIME, 
	PRIMARY KEY (id)
);

CREATE UNIQUE INDEX ix_connector_registry_code ON connector_registry (code);

CREATE TABLE IF NOT EXISTS master_records (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	master_type VARCHAR(48) NOT NULL, 
	code VARCHAR(48) NOT NULL, 
	name VARCHAR(160) NOT NULL, 
	branch_id INTEGER, 
	parent_code VARCHAR(48), 
	numeric_value BIGINT, 
	config_json TEXT, 
	active BOOL, 
	created_by INTEGER, 
	created_at DATETIME, 
	updated_at DATETIME, 
	PRIMARY KEY (id), 
	CONSTRAINT uq_master_type_code UNIQUE (master_type, code), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(created_by) REFERENCES users (id)
);

CREATE INDEX ix_master_records_master_type ON master_records (master_type);

CREATE TABLE IF NOT EXISTS role_definitions (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	code VARCHAR(32) NOT NULL, 
	name VARCHAR(96) NOT NULL, 
	permissions_json TEXT, 
	active BOOL, 
	created_at DATETIME, 
	PRIMARY KEY (id)
);

CREATE UNIQUE INDEX ix_role_definitions_code ON role_definitions (code);

CREATE TABLE IF NOT EXISTS term_deposits (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	deposit_no VARCHAR(48) NOT NULL, 
	customer_id INTEGER NOT NULL, 
	branch_id INTEGER NOT NULL, 
	deposit_account_id INTEGER NOT NULL, 
	funding_account_id INTEGER, 
	payout_account_id INTEGER, 
	deposit_kind VARCHAR(16), 
	scheme_code VARCHAR(48), 
	principal_paise BIGINT NOT NULL, 
	roi_bps INTEGER, 
	tenure_days INTEGER, 
	start_date VARCHAR(10) NOT NULL, 
	maturity_date VARCHAR(10) NOT NULL, 
	maturity_amount_paise BIGINT, 
	status VARCHAR(24), 
	renewed_from_id INTEGER, 
	created_by INTEGER, 
	created_at DATETIME, 
	closed_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(deposit_account_id) REFERENCES accounts (id), 
	FOREIGN KEY(funding_account_id) REFERENCES accounts (id), 
	FOREIGN KEY(payout_account_id) REFERENCES accounts (id), 
	FOREIGN KEY(renewed_from_id) REFERENCES term_deposits (id), 
	FOREIGN KEY(created_by) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_term_deposits_deposit_no ON term_deposits (deposit_no);

CREATE TABLE IF NOT EXISTS share_holdings (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	share_ref VARCHAR(48) NOT NULL, 
	customer_id INTEGER NOT NULL, 
	branch_id INTEGER NOT NULL, 
	share_count INTEGER, 
	face_value_paise BIGINT, 
	paid_value_paise BIGINT, 
	certificate_no VARCHAR(64), 
	status VARCHAR(24), 
	created_by INTEGER, 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(created_by) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_share_holdings_share_ref ON share_holdings (share_ref);

CREATE UNIQUE INDEX ix_share_holdings_certificate_no ON share_holdings (certificate_no);

CREATE TABLE IF NOT EXISTS voucher_entries (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	voucher_no VARCHAR(64) NOT NULL, 
	voucher_type VARCHAR(24) NOT NULL, 
	branch_id INTEGER NOT NULL, 
	business_date VARCHAR(10) NOT NULL, 
	narration VARCHAR(255), 
	lines_json TEXT, 
	total_paise BIGINT, 
	status VARCHAR(24), 
	maker_user_id INTEGER NOT NULL, 
	checker_user_id INTEGER, 
	posting_reference VARCHAR(64), 
	created_at DATETIME, 
	approved_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(maker_user_id) REFERENCES users (id), 
	FOREIGN KEY(checker_user_id) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_voucher_entries_voucher_no ON voucher_entries (voucher_no);

CREATE INDEX ix_voucher_entries_business_date ON voucher_entries (business_date);

CREATE TABLE IF NOT EXISTS cheque_approvals (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	cheque_ref VARCHAR(64) NOT NULL, 
	branch_id INTEGER NOT NULL, 
	category VARCHAR(40) NOT NULL, 
	member_name VARCHAR(120), 
	registration_id VARCHAR(64), 
	share_count INTEGER, 
	cheque_no VARCHAR(48) NOT NULL, 
	bank_name VARCHAR(120), 
	cheque_date VARCHAR(10) NOT NULL, 
	amount_paise BIGINT, 
	direction VARCHAR(16), 
	account_no VARCHAR(32), 
	purpose_ref VARCHAR(96), 
	status VARCHAR(24), 
	maker_user_id INTEGER NOT NULL, 
	checker_user_id INTEGER, 
	clearing_reference VARCHAR(64), 
	created_at DATETIME, 
	decided_at DATETIME, 
	cleared_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(maker_user_id) REFERENCES users (id), 
	FOREIGN KEY(checker_user_id) REFERENCES users (id)
);

CREATE INDEX ix_cheque_approvals_category ON cheque_approvals (category);

CREATE INDEX ix_cheque_approvals_cheque_no ON cheque_approvals (cheque_no);

CREATE UNIQUE INDEX ix_cheque_approvals_cheque_ref ON cheque_approvals (cheque_ref);

CREATE TABLE IF NOT EXISTS support_tickets (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	ticket_no VARCHAR(64) NOT NULL, 
	branch_id INTEGER, 
	customer_id INTEGER, 
	raised_by_user_id INTEGER, 
	subject VARCHAR(160) NOT NULL, 
	description TEXT, 
	priority VARCHAR(16), 
	status VARCHAR(24), 
	assigned_user_id INTEGER, 
	resolution TEXT, 
	created_at DATETIME, 
	updated_at DATETIME, 
	closed_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id), 
	FOREIGN KEY(raised_by_user_id) REFERENCES users (id), 
	FOREIGN KEY(assigned_user_id) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_support_tickets_ticket_no ON support_tickets (ticket_no);

CREATE TABLE IF NOT EXISTS business_records (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	business_ref VARCHAR(64) NOT NULL, 
	customer_id INTEGER, 
	branch_id INTEGER NOT NULL, 
	advisor_user_id INTEGER, 
	business_type VARCHAR(64), 
	description VARCHAR(255), 
	amount_paise BIGINT, 
	status VARCHAR(24), 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(advisor_user_id) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_business_records_business_ref ON business_records (business_ref);

CREATE TABLE IF NOT EXISTS advisor_records (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	advisor_code VARCHAR(48) NOT NULL, 
	user_id INTEGER, 
	branch_id INTEGER NOT NULL, 
	rank_code VARCHAR(48), 
	commission_plan_code VARCHAR(48), 
	mobile VARCHAR(20), 
	status VARCHAR(24), 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(user_id) REFERENCES users (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id)
);

CREATE UNIQUE INDEX ix_advisor_records_advisor_code ON advisor_records (advisor_code);

CREATE TABLE IF NOT EXISTS pos_devices (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	device_code VARCHAR(64) NOT NULL, 
	branch_id INTEGER NOT NULL, 
	assigned_user_id INTEGER, 
	serial_no VARCHAR(96), 
	last_sync_at DATETIME, 
	status VARCHAR(24), 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(assigned_user_id) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_pos_devices_device_code ON pos_devices (device_code);

CREATE TABLE IF NOT EXISTS pos_batches (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	batch_ref VARCHAR(64) NOT NULL, 
	device_id INTEGER NOT NULL, 
	direction VARCHAR(12) NOT NULL, 
	record_count INTEGER, 
	payload TEXT, 
	status VARCHAR(24), 
	created_by INTEGER, 
	created_at DATETIME, 
	completed_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(device_id) REFERENCES pos_devices (id), 
	FOREIGN KEY(created_by) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_pos_batches_batch_ref ON pos_batches (batch_ref);

CREATE TABLE IF NOT EXISTS business_days (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	branch_id INTEGER NOT NULL, 
	business_date VARCHAR(10) NOT NULL, 
	status VARCHAR(16), 
	checklist_json TEXT, 
	opened_at DATETIME, 
	closed_by INTEGER, 
	closed_at DATETIME, 
	PRIMARY KEY (id), 
	CONSTRAINT uq_business_day UNIQUE (branch_id, business_date), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(closed_by) REFERENCES users (id)
);

CREATE TABLE IF NOT EXISTS fund_transfers (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	transfer_ref VARCHAR(64) NOT NULL, 
	branch_id INTEGER NOT NULL, 
	from_account_id INTEGER NOT NULL, 
	to_account_id INTEGER NOT NULL, 
	amount_paise BIGINT NOT NULL, 
	narration VARCHAR(255), 
	status VARCHAR(24), 
	maker_user_id INTEGER NOT NULL, 
	checker_user_id INTEGER, 
	posting_reference VARCHAR(64), 
	created_at DATETIME, 
	approved_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(from_account_id) REFERENCES accounts (id), 
	FOREIGN KEY(to_account_id) REFERENCES accounts (id), 
	FOREIGN KEY(maker_user_id) REFERENCES users (id), 
	FOREIGN KEY(checker_user_id) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_fund_transfers_transfer_ref ON fund_transfers (transfer_ref);

CREATE TABLE IF NOT EXISTS bulk_payment_batches (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	batch_ref VARCHAR(64) NOT NULL, 
	branch_id INTEGER NOT NULL, 
	payment_count INTEGER, 
	total_paise BIGINT, 
	payments_json TEXT, 
	status VARCHAR(24), 
	maker_user_id INTEGER NOT NULL, 
	checker_user_id INTEGER, 
	created_at DATETIME, 
	approved_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(maker_user_id) REFERENCES users (id), 
	FOREIGN KEY(checker_user_id) REFERENCES users (id)
);

CREATE UNIQUE INDEX ix_bulk_payment_batches_batch_ref ON bulk_payment_batches (batch_ref);

CREATE TABLE IF NOT EXISTS customer_beneficiaries (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	customer_id INTEGER NOT NULL, 
	nickname VARCHAR(80), 
	beneficiary_name VARCHAR(120) NOT NULL, 
	beneficiary_type VARCHAR(16) NOT NULL, 
	internal_account_no VARCHAR(32), 
	bank_account_no VARCHAR(64), 
	ifsc VARCHAR(16), 
	bank_name VARCHAR(120), 
	active BOOL, 
	verified BOOL, 
	created_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id)
);

CREATE INDEX ix_customer_beneficiaries_customer_id ON customer_beneficiaries (customer_id);

CREATE TABLE IF NOT EXISTS customer_transfer_requests (
	id INTEGER NOT NULL AUTO_INCREMENT, 
	transfer_ref VARCHAR(64) NOT NULL, 
	idempotency_key VARCHAR(96) NOT NULL, 
	customer_id INTEGER NOT NULL, 
	branch_id INTEGER NOT NULL, 
	from_account_id INTEGER NOT NULL, 
	beneficiary_id INTEGER NOT NULL, 
	to_account_id INTEGER, 
	rail VARCHAR(16), 
	amount_paise BIGINT NOT NULL, 
	narration VARCHAR(255), 
	status VARCHAR(32), 
	checker_user_id INTEGER, 
	checker_note VARCHAR(255), 
	posting_reference VARCHAR(64), 
	provider_reference VARCHAR(96), 
	provider_status VARCHAR(32), 
	created_at DATETIME, 
	approved_at DATETIME, 
	completed_at DATETIME, 
	PRIMARY KEY (id), 
	FOREIGN KEY(customer_id) REFERENCES customers (id), 
	FOREIGN KEY(branch_id) REFERENCES branches (id), 
	FOREIGN KEY(from_account_id) REFERENCES accounts (id), 
	FOREIGN KEY(beneficiary_id) REFERENCES customer_beneficiaries (id), 
	FOREIGN KEY(to_account_id) REFERENCES accounts (id), 
	FOREIGN KEY(checker_user_id) REFERENCES users (id)
);

CREATE INDEX ix_customer_transfer_requests_status ON customer_transfer_requests (status);

CREATE INDEX ix_customer_transfer_requests_branch_id ON customer_transfer_requests (branch_id);

CREATE INDEX ix_customer_transfer_requests_customer_id ON customer_transfer_requests (customer_id);

CREATE UNIQUE INDEX ix_customer_transfer_requests_transfer_ref ON customer_transfer_requests (transfer_ref);

CREATE UNIQUE INDEX ix_customer_transfer_requests_idempotency_key ON customer_transfer_requests (idempotency_key);


CREATE TABLE IF NOT EXISTS api_tokens (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  jti VARCHAR(64) NOT NULL UNIQUE,
  user_id INTEGER NOT NULL,
  expires_at DATETIME NOT NULL,
  revoked_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_api_tokens_user (user_id),
  INDEX idx_api_tokens_exp (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rate_limits (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  bucket_key VARCHAR(191) NOT NULL,
  window_start BIGINT NOT NULL,
  hit_count INTEGER NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_rate_limit_bucket (bucket_key, window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS csrf_nonces (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nonce_hash CHAR(64) NOT NULL UNIQUE,
  user_id INTEGER NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS webhook_receipts (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  provider VARCHAR(64) NOT NULL,
  event_id VARCHAR(128) NOT NULL,
  signature_hash CHAR(64) NOT NULL,
  payload_hash CHAR(64) NOT NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'RECEIVED',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_webhook_provider_event (provider,event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS app_settings (
  setting_key VARCHAR(96) NOT NULL PRIMARY KEY,
  setting_value TEXT NULL,
  is_secret BOOLEAN NOT NULL DEFAULT FALSE,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET FOREIGN_KEY_CHECKS=1;

CREATE TABLE IF NOT EXISTS service452_executions (
  id INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY,
  exec_ref VARCHAR(64) NOT NULL UNIQUE,
  service_id VARCHAR(96) NOT NULL,
  service_name VARCHAR(180) NOT NULL,
  mode VARCHAR(40) NOT NULL,
  branch_id INTEGER NULL,
  entity_ref VARCHAR(120) NULL DEFAULT '',
  payload TEXT NULL,
  status VARCHAR(28) NULL DEFAULT 'PENDING_APPROVAL',
  result_json TEXT NULL,
  maker_user_id INTEGER NOT NULL,
  checker_user_id INTEGER NULL,
  created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
  checker_at DATETIME NULL,
  completed_at DATETIME NULL,
  INDEX idx_s452_service (service_id),
  INDEX idx_s452_status (status),
  INDEX idx_s452_branch (branch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mock_api_calls (
  id INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY,
  call_ref VARCHAR(72) NOT NULL UNIQUE,
  service_id VARCHAR(96) NOT NULL,
  service_name VARCHAR(180) NOT NULL,
  scenario VARCHAR(20) NULL DEFAULT 'SUCCESS',
  request_json TEXT NULL,
  response_json TEXT NULL,
  status VARCHAR(24) NULL DEFAULT 'SUCCESS',
  created_by_user_id INTEGER NOT NULL,
  created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_mock_service (service_id),
  INDEX idx_mock_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- V7 FINAL additive customer security, collections, merchant, integration and governance tables.
-- Additive only: no existing table/module is removed or replaced.

CREATE TABLE IF NOT EXISTS customer_security_settings (
  customer_id INTEGER NOT NULL PRIMARY KEY,
  tpin_hash VARCHAR(255) NULL,
  daily_transfer_limit_paise BIGINT NOT NULL DEFAULT 20000000,
  per_transaction_limit_paise BIGINT NOT NULL DEFAULT 10000000,
  alerts_enabled BOOL NOT NULL DEFAULT 1,
  tpin_updated_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(customer_id) REFERENCES customers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS customer_otp_challenges (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  challenge_ref VARCHAR(64) NOT NULL UNIQUE,
  customer_id INTEGER NOT NULL,
  purpose VARCHAR(64) NOT NULL,
  channel VARCHAR(16) NOT NULL,
  code_hash VARCHAR(255) NOT NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'PENDING',
  attempts INTEGER NOT NULL DEFAULT 0,
  expires_at DATETIME NOT NULL,
  verified_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_customer_otp_customer (customer_id,status),
  FOREIGN KEY(customer_id) REFERENCES customers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS customer_notification_reads (
  notification_id INTEGER NOT NULL,
  customer_id INTEGER NOT NULL,
  read_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY(notification_id,customer_id),
  FOREIGN KEY(notification_id) REFERENCES notifications(id),
  FOREIGN KEY(customer_id) REFERENCES customers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS notification_queue (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  customer_id INTEGER NULL,
  channel VARCHAR(16) NOT NULL,
  target VARCHAR(191) NULL,
  message TEXT NOT NULL,
  template_code VARCHAR(64) NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'QUEUED',
  provider_reference VARCHAR(128) NULL,
  attempt_count INTEGER NOT NULL DEFAULT 0,
  last_error VARCHAR(500) NULL,
  next_attempt_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_notification_queue_status (status,next_attempt_at),
  FOREIGN KEY(customer_id) REFERENCES customers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS collection_routes (
  id INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY,
  route_ref VARCHAR(64) NOT NULL UNIQUE,
  branch_id INTEGER NOT NULL,
  agent_user_id INTEGER NOT NULL,
  route_date VARCHAR(10) NOT NULL,
  route_name VARCHAR(120) NOT NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'ASSIGNED',
  created_by INTEGER NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  completed_at DATETIME NULL,
  INDEX idx_collection_route_agent_date (agent_user_id,route_date),
  FOREIGN KEY(branch_id) REFERENCES branches(id),
  FOREIGN KEY(agent_user_id) REFERENCES users(id),
  FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS collection_route_stops (
  id INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY,
  route_id INTEGER NOT NULL,
  stop_no INTEGER NOT NULL,
  customer_id INTEGER NULL,
  loan_id INTEGER NULL,
  planned_amount_paise BIGINT NOT NULL DEFAULT 0,
  status VARCHAR(24) NOT NULL DEFAULT 'PENDING',
  notes VARCHAR(500) NULL,
  completed_at DATETIME NULL,
  UNIQUE KEY uq_collection_route_stop (route_id,stop_no),
  FOREIGN KEY(route_id) REFERENCES collection_routes(id),
  FOREIGN KEY(customer_id) REFERENCES customers(id),
  FOREIGN KEY(loan_id) REFERENCES loans(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS collection_acknowledgements (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  acknowledgement_ref VARCHAR(64) NOT NULL UNIQUE,
  collection_id INTEGER NOT NULL,
  agent_user_id INTEGER NOT NULL,
  customer_id INTEGER NOT NULL,
  acknowledgement_method VARCHAR(24) NOT NULL,
  acknowledgement_value VARCHAR(255) NULL,
  acknowledged_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(collection_id) REFERENCES collections(id),
  FOREIGN KEY(agent_user_id) REFERENCES users(id),
  FOREIGN KEY(customer_id) REFERENCES customers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS collection_agent_eod (
  id INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY,
  eod_ref VARCHAR(64) NOT NULL UNIQUE,
  agent_user_id INTEGER NOT NULL,
  branch_id INTEGER NOT NULL,
  business_date VARCHAR(10) NOT NULL,
  collection_count INTEGER NOT NULL DEFAULT 0,
  collected_paise BIGINT NOT NULL DEFAULT 0,
  unsettled_paise BIGINT NOT NULL DEFAULT 0,
  visit_count INTEGER NOT NULL DEFAULT 0,
  status VARCHAR(24) NOT NULL DEFAULT 'SUBMITTED',
  submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  approved_by INTEGER NULL,
  approved_at DATETIME NULL,
  UNIQUE KEY uq_collection_agent_eod (agent_user_id,business_date),
  FOREIGN KEY(agent_user_id) REFERENCES users(id),
  FOREIGN KEY(branch_id) REFERENCES branches(id),
  FOREIGN KEY(approved_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS member_virtual_accounts (
  id INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY,
  va_ref VARCHAR(64) NOT NULL UNIQUE,
  customer_id INTEGER NOT NULL,
  branch_id INTEGER NOT NULL,
  bank_code VARCHAR(48) NOT NULL,
  virtual_account_no VARCHAR(96) NOT NULL,
  display_name VARCHAR(160) NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'ACTIVE',
  hold_status VARCHAR(24) NOT NULL DEFAULT 'CLEAR',
  hold_reason VARCHAR(500) NULL,
  created_by INTEGER NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_member_va_bank_no (bank_code,virtual_account_no),
  INDEX idx_member_va_customer (customer_id),
  FOREIGN KEY(customer_id) REFERENCES customers(id),
  FOREIGN KEY(branch_id) REFERENCES branches(id),
  FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS merchant_qr_orders (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  qr_ref VARCHAR(64) NOT NULL UNIQUE,
  customer_id INTEGER NULL,
  branch_id INTEGER NULL,
  bank_code VARCHAR(48) NULL,
  virtual_account_id INTEGER NULL,
  amount_paise BIGINT NOT NULL,
  purpose VARCHAR(160) NULL,
  qr_payload TEXT NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'CREATED',
  provider_reference VARCHAR(128) NULL,
  utr_rrn VARCHAR(128) NULL,
  created_by INTEGER NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(customer_id) REFERENCES customers(id),
  FOREIGN KEY(branch_id) REFERENCES branches(id),
  FOREIGN KEY(virtual_account_id) REFERENCES member_virtual_accounts(id),
  FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS transaction_reversal_requests (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  reversal_ref VARCHAR(64) NOT NULL UNIQUE,
  original_reference VARCHAR(96) NOT NULL,
  branch_id INTEGER NULL,
  reason VARCHAR(500) NOT NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'PENDING_CHECKER',
  maker_user_id INTEGER NOT NULL,
  checker_user_id INTEGER NULL,
  reversal_posting_reference VARCHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  decided_at DATETIME NULL,
  FOREIGN KEY(branch_id) REFERENCES branches(id),
  FOREIGN KEY(maker_user_id) REFERENCES users(id),
  FOREIGN KEY(checker_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS integration_events (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_ref VARCHAR(64) NOT NULL UNIQUE,
  connector_code VARCHAR(48) NOT NULL,
  direction VARCHAR(16) NOT NULL,
  event_type VARCHAR(48) NOT NULL,
  correlation_id VARCHAR(128) NULL,
  request_hash CHAR(64) NULL,
  response_status VARCHAR(48) NULL,
  response_reference VARCHAR(128) NULL,
  latency_ms INTEGER NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'RECORDED',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_integration_event_connector (connector_code,created_at),
  INDEX idx_integration_event_correlation (correlation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS certification_cases (
  id INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY,
  case_ref VARCHAR(64) NOT NULL UNIQUE,
  connector_code VARCHAR(48) NOT NULL,
  case_name VARCHAR(160) NOT NULL,
  environment VARCHAR(24) NOT NULL DEFAULT 'UAT',
  expected_result TEXT NULL,
  actual_result TEXT NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'PENDING',
  executed_by INTEGER NULL,
  executed_at DATETIME NULL,
  approved_by INTEGER NULL,
  approved_at DATETIME NULL,
  FOREIGN KEY(executed_by) REFERENCES users(id),
  FOREIGN KEY(approved_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS privacy_consents (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  consent_ref VARCHAR(64) NOT NULL UNIQUE,
  customer_id INTEGER NOT NULL,
  consent_type VARCHAR(64) NOT NULL,
  consent_version VARCHAR(32) NOT NULL,
  granted BOOL NOT NULL,
  channel VARCHAR(32) NULL,
  evidence_hash CHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_at DATETIME NULL,
  INDEX idx_privacy_consent_customer (customer_id,consent_type),
  FOREIGN KEY(customer_id) REFERENCES customers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS legal_policy_documents (
  id INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY,
  policy_ref VARCHAR(64) NOT NULL UNIQUE,
  policy_type VARCHAR(64) NOT NULL,
  version_no VARCHAR(32) NOT NULL,
  title VARCHAR(200) NOT NULL,
  content_hash CHAR(64) NOT NULL,
  effective_from VARCHAR(10) NOT NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'ACTIVE',
  created_by INTEGER NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- V7 integrated internal product subaccounts / FD / RD / Gold loan evidence
-- V7 additive migration. INTERNAL virtual ledgers ONLY: never issue an apparent bank account / IFSC.
CREATE TABLE IF NOT EXISTS product_subaccounts (
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 subaccount_no VARCHAR(64) NOT NULL UNIQUE,
 product_kind VARCHAR(16) NOT NULL,
 entity_id BIGINT NOT NULL,
 customer_id INT NOT NULL,
 branch_id INT NOT NULL,
 plan_code VARCHAR(48) NOT NULL,
 annual_rate_bps INT NOT NULL,
 principal_paise BIGINT NOT NULL DEFAULT 0,
 accrued_interest_paise BIGINT NOT NULL DEFAULT 0,
 interest_carry BIGINT NOT NULL DEFAULT 0,
 accrual_date DATE NULL,
 opened_at DATETIME NOT NULL,
 activated_at DATETIME NULL,
 maturity_date DATE NULL,
 closed_at DATETIME NULL,
 status VARCHAR(24) NOT NULL DEFAULT 'PENDING',
 bank_virtual_account_number VARCHAR(96) NULL,
 bank_allocation_reference VARCHAR(150) NULL,
 UNIQUE KEY uq_product_entity (product_kind,entity_id),
 KEY ix_product_member (customer_id,branch_id),
 KEY ix_product_accrual (status,accrual_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS product_subaccount_events (
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 subaccount_id BIGINT NOT NULL,
 event_key VARCHAR(120) NOT NULL UNIQUE,
 event_type VARCHAR(32) NOT NULL,
 principal_delta_paise BIGINT NOT NULL DEFAULT 0,
 interest_delta_paise BIGINT NOT NULL DEFAULT 0,
 paid_paise BIGINT NOT NULL DEFAULT 0,
 journal_reference VARCHAR(64) NULL,
 memo VARCHAR(255) NOT NULL DEFAULT '',
 created_by INT NULL,
 posted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY ix_subaccount_event (subaccount_id,id),
 CONSTRAINT fk_subaccount_events FOREIGN KEY (subaccount_id) REFERENCES product_subaccounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS product_deposit_plans (
 code VARCHAR(48) PRIMARY KEY,
 name VARCHAR(120) NOT NULL,
 kind VARCHAR(4) NOT NULL,
 annual_rate_bps INT NOT NULL,
 tenure_days INT NOT NULL,
 minimum_contribution_paise BIGINT NOT NULL,
 enabled TINYINT NOT NULL DEFAULT 0,
 updated_by INT NULL,
 updated_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS product_deposits (
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 customer_id INT NOT NULL,
 branch_id INT NOT NULL,
 plan_code VARCHAR(48) NOT NULL,
 source_account_id INT NOT NULL,
 status VARCHAR(24) NOT NULL DEFAULT 'ACTIVE',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 closed_at DATETIME NULL,
 KEY ix_deposit_member (customer_id,branch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO gl_accounts(code,name,category) VALUES
 ('GL1210','Loan interest receivable','ASSET'),
 ('GL2050','FD RD product deposit liability','LIABILITY'),
 ('GL2150','FD RD interest accrued payable','LIABILITY');
INSERT IGNORE INTO product_deposit_plans(code,name,kind,annual_rate_bps,tenure_days,minimum_contribution_paise,enabled)
VALUES ('RD_STD','Recurring deposit','RD',0,365,10000,0),('FD_STD','Fixed deposit','FD',0,365,10000,0);
-- Gold collateral evidence is staff-attested, not a machine valuation.
CREATE TABLE IF NOT EXISTS product_gold_verifications (
 loan_id INT PRIMARY KEY,
 packet_no VARCHAR(48) NOT NULL UNIQUE,
 gross_grams DECIMAL(12,3) NOT NULL,
 net_grams DECIMAL(12,3) NOT NULL,
 purity_bps INT NOT NULL,
 appraised_value_paise BIGINT NOT NULL,
 appraisal_reference VARCHAR(150) NOT NULL,
 vault_reference VARCHAR(120) NOT NULL,
 verified_by INT NOT NULL,
 verified_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (loan_id) REFERENCES loans(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- JAYALAKSHMI CBS V7 QR SERVICE - additive migration only.
-- QR profiles point to existing CBS ledgers. They do not create a bank account by themselves.

CREATE TABLE IF NOT EXISTS qr_service_config (
  id TINYINT NOT NULL PRIMARY KEY,
  service_enabled TINYINT NOT NULL DEFAULT 0,
  default_bank_code VARCHAR(48) NOT NULL DEFAULT 'BANK_QR',
  auto_savings TINYINT NOT NULL DEFAULT 1,
  auto_loans TINYINT NOT NULL DEFAULT 1,
  auto_product_deposits TINYINT NOT NULL DEFAULT 1,
  auto_groups TINYINT NOT NULL DEFAULT 1,
  customer_print_enabled TINYINT NOT NULL DEFAULT 1,
  branch_provision_enabled TINYINT NOT NULL DEFAULT 1,
  auto_bank_request TINYINT NOT NULL DEFAULT 0,
  updated_by INT NULL,
  updated_at DATETIME NULL,
  CONSTRAINT fk_qr_cfg_user FOREIGN KEY(updated_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO qr_service_config(id) VALUES(1);

CREATE TABLE IF NOT EXISTS qr_profiles (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  qr_ref VARCHAR(64) NOT NULL UNIQUE,
  target_type VARCHAR(24) NOT NULL,
  target_id BIGINT NOT NULL,
  customer_id INT NULL,
  branch_id INT NOT NULL,
  account_id INT NULL,
  loan_id INT NULL,
  group_id INT NULL,
  product_subaccount_id BIGINT NULL,
  bank_code VARCHAR(48) NOT NULL,
  bank_virtual_account_number VARCHAR(96) NULL,
  provider_reference VARCHAR(160) NULL,
  qr_payload TEXT NULL,
  display_name VARCHAR(160) NOT NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'PENDING_BANK',
  allow_variable_amount TINYINT NOT NULL DEFAULT 1,
  merchant_print_enabled TINYINT NOT NULL DEFAULT 0,
  bank_evidence_ref VARCHAR(160) NULL,
  created_by INT NULL,
  confirmed_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_qr_target(target_type,target_id),
  KEY ix_qr_customer(customer_id,status),
  KEY ix_qr_branch(branch_id,status),
  KEY ix_qr_provider_ref(provider_reference),
  KEY ix_qr_bank_va(bank_virtual_account_number),
  CONSTRAINT fk_qr_customer FOREIGN KEY(customer_id) REFERENCES customers(id),
  CONSTRAINT fk_qr_branch FOREIGN KEY(branch_id) REFERENCES branches(id),
  CONSTRAINT fk_qr_account FOREIGN KEY(account_id) REFERENCES accounts(id),
  CONSTRAINT fk_qr_loan FOREIGN KEY(loan_id) REFERENCES loans(id),
  CONSTRAINT fk_qr_group FOREIGN KEY(group_id) REFERENCES loan_groups(id),
  CONSTRAINT fk_qr_created_by FOREIGN KEY(created_by) REFERENCES users(id),
  CONSTRAINT fk_qr_confirmed_by FOREIGN KEY(confirmed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS qr_credit_events (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  provider VARCHAR(48) NOT NULL,
  event_id VARCHAR(160) NOT NULL,
  qr_profile_id BIGINT NULL,
  utr_rrn VARCHAR(160) NULL,
  amount_paise BIGINT NOT NULL DEFAULT 0,
  external_status VARCHAR(32) NULL,
  posting_status VARCHAR(32) NOT NULL DEFAULT 'RECEIVED',
  posting_reference VARCHAR(96) NULL,
  exception_reason VARCHAR(255) NULL,
  payload_hash CHAR(64) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  posted_at DATETIME NULL,
  UNIQUE KEY uq_qr_provider_event(provider,event_id),
  KEY ix_qr_credit_profile(qr_profile_id,id),
  KEY ix_qr_credit_utr(utr_rrn),
  CONSTRAINT fk_qr_credit_profile FOREIGN KEY(qr_profile_id) REFERENCES qr_profiles(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS group_qr_ledger (
  group_id INT NOT NULL PRIMARY KEY,
  branch_id INT NOT NULL,
  balance_paise BIGINT NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_group_qr_group FOREIGN KEY(group_id) REFERENCES loan_groups(id),
  CONSTRAINT fk_group_qr_branch FOREIGN KEY(branch_id) REFERENCES branches(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS group_qr_allocations (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  allocation_ref VARCHAR(64) NOT NULL UNIQUE,
  request_key VARCHAR(100) NOT NULL UNIQUE,
  group_id INT NOT NULL,
  loan_id INT NOT NULL,
  amount_paise BIGINT NOT NULL,
  posting_reference VARCHAR(96) NULL,
  created_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_group_qr_loan_ref(group_id,loan_id,allocation_ref),
  CONSTRAINT fk_group_alloc_group FOREIGN KEY(group_id) REFERENCES loan_groups(id),
  CONSTRAINT fk_group_alloc_loan FOREIGN KEY(loan_id) REFERENCES loans(id),
  CONSTRAINT fk_group_alloc_user FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO gl_accounts(code,name,category) VALUES
 ('GL2060','Group QR collections pending loan allocation','LIABILITY'),
 ('GL2200','Suspense / unidentified credits','LIABILITY');
