-- V7 Joint Holders + Directors / Authorized Signatories + individual KYC
-- Safe additive migration: does not change existing Saving/Current account number generation.

ALTER TABLE account_opening_requests
    ADD COLUMN account_title VARCHAR(250) NULL,
    ADD COLUMN entity_type VARCHAR(40) NULL,
    ADD COLUMN entity_pan VARCHAR(20) NULL,
    ADD COLUMN entity_registration_no VARCHAR(80) NULL,
    ADD COLUMN gstin VARCHAR(20) NULL,
    ADD COLUMN registered_address VARCHAR(255) NULL,
    ADD COLUMN entity_kyc_status VARCHAR(24) NOT NULL DEFAULT 'NOT_REQUIRED';

ALTER TABLE accounts
    ADD COLUMN account_title VARCHAR(250) NULL,
    ADD COLUMN mandate_operation VARCHAR(32) NULL,
    ADD COLUMN entity_type VARCHAR(40) NULL;

CREATE TABLE IF NOT EXISTS account_parties (
    id BIGINT NOT NULL AUTO_INCREMENT,
    request_id BIGINT NOT NULL,
    account_id BIGINT NULL,
    branch_id BIGINT NOT NULL,
    linked_customer_id BIGINT NULL,
    party_role VARCHAR(32) NOT NULL,
    holder_order INT NOT NULL DEFAULT 1,
    full_name VARCHAR(150) NOT NULL,
    father_name VARCHAR(150) NULL,
    dob DATE NULL,
    mobile VARCHAR(20) NULL,
    email VARCHAR(120) NULL,
    pan VARCHAR(20) NULL,
    aadhaar_masked VARCHAR(20) NULL,
    address VARCHAR(255) NULL,
    designation VARCHAR(80) NULL,
    is_signatory TINYINT(1) NOT NULL DEFAULT 1,
    kyc_status VARCHAR(24) NOT NULL DEFAULT 'PENDING',
    branch_verified_by BIGINT NULL,
    branch_verified_at DATETIME NULL,
    approved_by BIGINT NULL,
    approved_at DATETIME NULL,
    approval_note VARCHAR(255) NULL,
    created_by BIGINT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY ix_account_parties_request (request_id),
    KEY ix_account_parties_account (account_id),
    KEY ix_account_parties_branch (branch_id),
    KEY ix_account_parties_kyc (kyc_status)
);

-- party_role: PRIMARY_HOLDER | JOINT_HOLDER | DIRECTOR | AUTHORIZED_SIGNATORY | PARTNER | PROPRIETOR
-- KYC docs use existing document_records with owner_type='ACCOUNT_PARTY' and owner_id=account_parties.id
