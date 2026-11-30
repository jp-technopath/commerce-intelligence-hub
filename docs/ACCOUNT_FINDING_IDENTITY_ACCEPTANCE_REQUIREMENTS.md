# Permanent Regression Acceptance Requirements: Account-Level Commercial Findings

All account-level commercial findings (findings linked to a customer account via `account_identity_hash` and/or `canonical_account_id`, including Winback, B2B Reactivation, Replenishment Cadence, and Account Contraction) must permanently satisfy the following acceptance gates before deployment, automated refresh, or candidate publication:

## 1. Customer Identification Display Completeness
- Every active account-level finding displayed to an authorized user must resolve source-backed identification (`company_name`, `customer_name`, `email` / `guest_email`, and registered `customer_id` where available) dynamically from canonical identity mappings, reconciled purchase facts, and valid source orders via `CanonicalCustomerIdentityDisplayService`.
- Unresolved anonymous hash placeholders (such as `Registered Account #<hash>`, `Wholesale Account #<hash>`, or `Account #<hash>`) are **rejected** as primary titles/names unless the tenant's reconciled source records genuinely contain no recorded company, customer name, or email, in which case `missing_fields` must explicitly explain what attributes are absent in the source system.
- Legacy-hash findings (pre-HMAC or consolidated hashes linked via `commerce_customer_identity_mappings`) must resolve to the exact same canonical display record as newly published findings.

## 2. Recorded Email & Guest Identity Visibility
- Full recorded customer emails (registered buyer emails and guest purchasing emails) must remain accessible in authorized production UI views (Initiatives drill-down cards, modals, Jira issue prefill, Findings table search, and Finding detail traceability), including contacts flagged `Contact Requiring Review` or multi-contact accounts (`Conflicting Contacts — Review Required`).
- Automated `refreshExistingFinding()` executions must preserve `canonical_account_id` and must not duplicate PII into `findings.metadata_json` or `findings.evidence_json`.

## 3. Direct Source Traceability & Auditability
- Every account-level finding must expose verifiable source references to authorized users:
  - Reconciled `commerce_customer_purchase_facts.id` (`Fact #...`) and canonical account key (`canonical_account_id`).
  - Registered Magento/platform `customer_id` (`CID #...`) or `Guest Account` indicator.
  - Qualifying source order references (`Order #increment_id`, order date, order status, and grand total) plus multi-contact order provenance when historical contacts differ across orders.

## 4. Strict Tenant & Role Authorization
- Identity resolution, dashboard widgets (`BusinessInitiativesOverviewWidget`, `BusinessDashboard`, `RecentFindingsWidget`, `StatsOverviewWidget`, `ManagerActionCenterWidget`), `FindingResource` table search, and direct `ViewFinding` routes must enforce strict tenant scoping and fail closed for unauthorized or cross-tenant actors.
- Financial figures must clearly distinguish **Historical Relationship Value (Prior Spend)** (cumulative historical net purchases) from modeled opportunity or spending-decline metrics (`Historical Purchasing-Episode Benchmark`, `Observed Spending Decline`, etc.).

## 5. Automated Enforcement Gates
- `AccountFindingIdentityAcceptanceValidator` programmatically verifies these requirements during:
  - Controlled candidate publication (`php artisan forge:publish-reviewed-opportunities --apply`).
  - Production worker verification (`App\Jobs\Security\VerifyIntegrationOwnershipJob`).
  - Automated CI regression suite (`tests/Feature/Intelligence/CustomerIdentityDisplayRegressionTest.php`).
