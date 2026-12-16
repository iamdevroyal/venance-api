# Venance Backend API (`api/`)

Laravel modular monolith powering Venance (`VERY` / `NGN` marketplace & financial hub for Nigeria).
Inherits all workspace rules from `../AGENTS.md` and `../.agents/rules/*.md`.

## Domain Layout (`app/Domains/`)
- `IdentityAccess` — phone + OTP + PIN customer auth, staff email + password + TOTP MFA, KYC tiers, policy consents
- `WalletRegistry` — unique read-only VeryChain public wallet registration & cooldowns
- `BlockchainGateway` — `VeryChainRpcClient` (primary JSON-RPC) + `VeryScanClient` (secondary Blockscout helper)
- `BalanceSync` — read-only native VERY polling, caching, stale handling
- `Ledger` — `WeiAmount` (`bcmath`), `KoboAmount`, immutable double-entry postings & reconciliation
- `AdminAudit` — `admin_audit_logs`, `system_settings`, emergency pause

## Verification
Run the full PHPUnit suite before completing any task:
```bash
php artisan test
```
