# AI Companions Threat Model, Redaction Policy & Shared Responsibility

> **Plain-English Disclaimer — The AI Triplets Are 100% Optional**
>
> **Oshie**, **Chie**, and **Hantei** are completely optional developer tools. You never need an AI API key to install, develop, test, or deploy any Kongono application.
>
> - **Zero background telemetry:** Kongono has no hosted server and never sends prompts, code, metrics, or crash reports anywhere automatically.
> - **Zero outbound calls by default:** Nothing leaves your machine unless you explicitly configure an AI provider **and** manually invoke a companion command (`kongo oshie`, `kongo chie`, `kongo hantei`) or click a companion button in `/_kongono` Dev Studio.
> - **100% offline options:** Core Kongono and Oshie's built-in lessons, graded exercises, and reference index work with **zero AI key**. All three companions also run **100% locally via Ollama** (`KONGONO_AI_LOCAL_ONLY=1`) so zero bytes ever leave your machine.

---

## 1. Quick-Start Privacy Profiles (`.env`)

Choose the exact privacy level your project or compliance policy requires:

### Profile A — Zero AI / Hard-Disabled
```env
KONGONO_AI_DISABLED=1
```
Hard-blocks all `AiClient` calls fail-closed. Core Kongono, `kongo prove`, `kongo diagnose`, `kongo make:*`, and Oshie's offline lessons/exercises continue working normally.

### Profile B — 100% Local / Air-Gapped (Ollama Only — Recommended for Sensitive Codebases)
```env
KONGONO_AI_PROVIDER=ollama
KONGONO_AI_LOCAL_ONLY=1
OLLAMA_HOST=http://127.0.0.1:11434
```
Hard-blocks **all** cloud providers (`openai`, `anthropic`, `gemini`, `groq`), blocks cloud failover chains (`FallbackProvider`), and enforces that `OLLAMA_HOST` resolves strictly to loopback (`127.0.0.1`, `localhost`, or `::1`). Zero data leaves your machine.

### Profile C — Cloud LLM with Maximum Redaction & Pre-Flight Audit
```env
KONGONO_AI_REDACT_STRICT=1
KONGONO_AI_MAX_COST_USD=0.25
```
Adds fail-closed redaction for unkeyed free-text PII (emails, phone numbers, SSNs, Luhn-valid payment cards) and internal URLs/hostnames/RFC-1918 private IPs on top of default secret scrubbing, plus a hard per-invocation cost ceiling. Before sending anything to a cloud provider, inspect the exact scrubbed JSON locally with zero network traffic:

```bash
php vendor/bin/kongo oshie "Why is /api/orders slow?" --dry-run-payload --strict-redact
php vendor/bin/kongo chie "Add a /api/health endpoint" --dry-run-payload --strict-redact
php vendor/bin/kongo hantei debug "SQLSTATE[42P01]..." --dry-run-payload --strict-redact
php vendor/bin/kongo hantei review --base=main --dry-run-payload --strict-redact
```

---

## 2. Data Boundaries: What Is Safe to Send vs. Automatically Removed

When you explicitly invoke an AI companion, Kongono enforces strict boundaries across five data categories before constructing any prompt:

| Data Category | What Is Sent (Only When Invoked) | What Is Automatically Blocked or Removed | Source in Code |
| :--- | :--- | :--- | :--- |
| **Secrets & Credentials** | Never intentionally sent. | `.env` / `.env.*` (except `.env.example`), key/cert files (`*.pem`, `*.key`, `*.p12`, `*.pfx`, `*.jks`, `*.kdbx`, `*.ppk`, `*.pk8`), credential files (`id_rsa`, `id_ed25519`, `credentials.json`, `secrets.json`, `service-account.json`, `.pgpass`, `.netrc`, `auth.json`), `.ssh/`, `.aws/`, `.docker/config.json` are **hard-blocked from reading**. Any secret found inside source files, prompts, traces, or tool outputs is replaced with `[REDACTED]` / `[REDACTED_PRIVATE_KEY]` / `[REDACTED_JWT]`. | `ProjectContext::isReadablePath()`, `SecretScrubber::scrub()` |
| **Personal Information (PII)** | Not queried from databases. Free-text comments/logs may contain unkeyed PII unless strict redaction is enabled. | **Always redacted:** keyed fields (`ssn`, `credit_card`, `card_number`, `cvv`, `cvc`, `otp`, `totp`, `recovery_code`, `password*`, etc.). **Redacted in Strict Mode (`KONGONO_AI_REDACT_STRICT=1` or `--strict-redact`):** unkeyed email addresses (`[REDACTED_EMAIL]`), formatted phone numbers (`[REDACTED_PHONE]`), US SSNs (`[REDACTED_SSN]`), and Luhn-valid payment card numbers (`[REDACTED_CARD]`). | `SecretScrubber::scrub()`, `SecretScrubber::scrubStrict()` |
| **Source Code & App Metadata** | Relative file list, `ApplicationGraph` JSON (routes, middleware, views, services), `AGENTS.md` conventions, and secret-scrubbed slices of readable project files requested via read-only tools. | `vendor/`, `.git/`, `var/`, `storage/`, `.cache/`, `node_modules/`, binary/DB files, and symlinks escaping the project root are excluded/blocked. Files are scrubbed **before** code search runs to prevent secret-existence oracle probes. | `ProjectContext`, `CompanionTools` |
| **Database Details** | **Schema metadata only** — table names, column names, column types, nullability, defaults, and index definitions (`inspect_schema`). | **Strictly zero row data** is ever queried or transmitted. Local SQLite database files (`*.db`, `*.sqlite`, `*.sqlite3`, `-wal`, `-shm`) are hard-blocked from file reading. | `ProjectContext::inspectSchema()`, `ProjectContext::isReadablePath()` |
| **Internal URLs & Topology** | Public URLs and `127.0.0.1` loopback URLs remain readable for debugging; URI credentials (`user:pass@`) are always stripped. | **Always redacted:** URI/DSN credentials (`postgres://[REDACTED]@...`, `redis://[REDACTED]@...`, etc.). **Redacted in Strict Mode (`KONGONO_AI_REDACT_STRICT=1` or `--strict-redact`):** internal URLs & hostnames (`.internal`, `.local`, `.corp`, `.lan`, `.intranet`, `.private`, `.localdomain`, `.home.arpa`, `.svc.cluster.local`, `.cluster.local`) and RFC-1918 / cloud metadata / CGNAT / IPv6 ULA addresses (`10.x`, `172.16–31.x`, `192.168.x`, `169.254.x`, `100.64–127.x`, `fc00::/7`, `fe80::/10`) → `[REDACTED_INTERNAL_HOST]` / `[REDACTED_PRIVATE_IP]`. | `SecretScrubber::scrub()`, `SecretScrubber::scrubStrict()` |

---

## 3. Concrete Redaction Policy

Kongono's scrubber (`Kongono\Core\Diagnostics\SecretScrubber`) is **fail-closed**: if PCRE encounters a backtrack or JIT error on pathological input, it replaces the entire payload with `[REDACTED: SCRUB_FAILED]` rather than leaking raw text.

### 3.1 Always Redacted (Default Mode)
- **Private keys:** Complete *and* truncated PEM private key blocks (`-----BEGIN ... PRIVATE KEY-----`) → `[REDACTED_PRIVATE_KEY]`
- **URI / DSN credentials:** Passwords in `postgres(ql)`, `pgsql`, `mysql`, `mariadb`, `redis(s)`, `amqp(s)`, `mongodb(+srv)`, `http(s)`, `smtp(s)`, `ftp(s)`, `sftp`, `ldap(s)`, and `ws(s)` URIs → `$1://[REDACTED]@`
- **Provider & SaaS API keys / tokens:** OpenAI (`sk-`, `sk-proj-`), Anthropic (`sk-ant-`), Google Gemini (`AIza...`), Groq (`gsk_`), Stripe (`sk_live_`, `sk_test_`, `rk_live_`, `rk_test_`, `whsec_`), Resend (`re_`), GitHub (`ghp_`, `gho_`, `ghu_`, `ghs_`, `ghr_`, `github_pat_`), Slack (`xox[baprs]-`), AWS Access Key IDs (`AKIA`/`ASIA`), AWS SigV4 query signatures (`X-Amz-Signature`, `X-Amz-Security-Token`), and Kongono PATs (`kgn_pat_`) → `[REDACTED]`
- **Auth headers, cookies & tokens:** `Bearer ...`, `Basic ...`, `Authorization: Digest|AWS4-HMAC-SHA256 ...`, `Cookie:` / `Set-Cookie:`, `kongono_session=` / `kongono_remember=`, and JWTs (`eyJ...`) → `[REDACTED]` / `[REDACTED_JWT]`
- **46 sensitive key names + 13 key prefixes** (matched linearly across `snake_case`, `camelCase`, `PascalCase`, `kebab-case`, dot-notation, JSON, PHP arrays, and `.env` assignments): `password`, `passwd`, `passphrase`, `password_hash`, `secret`, `secret_key`, `secret_access_key`, `api_key`, `apikey`, `app_key`, `token`, `jwt`, `access_token`, `refresh_token`, `csrf_token`, `xsrf_token`, `session_token`, `auth_token`, `_csrf`, `authorization`, `proxy_authorization`, `private_key`, `client_secret`, `webhook_secret`, `cookie`, `set_cookie`, `session_id`, `signing_key`, `credential(s)`, `x_amz_signature`, `x_amz_security_token`, `x_goog_api_key`, `x_kongono_key`, `stripe_signature`, `php_auth_pw`, `credit_card`, `card_number`, `cvv`, `cvc`, `ssn`, `otp`, `totp`, `recovery_code`, plus prefixes (`password_*`, `secret_*`, `token_*`, `cookie_*`, `private_key_*`, `api_key_*`, `credential_*`, `credit_card_*`, `card_number_*`, etc.).
- **Structured diagnostics (`Diagnostic`):** Every diagnostic field is tagged `Disclosure::Safe`, `Protected`, or `Forbidden`; `toSafeArray()` emits **only** `Safe` fields after scrubbing.

### 3.2 Additional Redactions in Strict Mode (`KONGONO_AI_REDACT_STRICT=1` or `--strict-redact`)
- **Unkeyed email addresses** → `[REDACTED_EMAIL]`
- **Unkeyed US Social Security Numbers** (`NNN-NN-NNNN`, excluding UUIDs and dates) → `[REDACTED_SSN]`
- **Unkeyed Luhn-verified payment card numbers** (13–19 digits with IIN prefixes 3/4/5/6) → `[REDACTED_CARD]`
- **Unkeyed formatted phone numbers** (E.164 international and North-American 10-digit formats) → `[REDACTED_PHONE]`
- **Internal URLs, internal TLDs, and RFC-1918 / metadata / CGNAT / IPv6 ULA addresses** → `[REDACTED_INTERNAL_HOST]` / `[REDACTED_PRIVATE_IP]`

---

## 4. What the AI Provider Is and Isn't Allowed to Do (Storage, Logging, Training & Human Review)

**Kongono is an open-source PHP framework that runs locally on your infrastructure — not a hosted SaaS proxy.** Kongono itself never receives, stores, logs, trains on, or lets humans inspect your prompts or code.

What happens to a prompt *after* it leaves your machine depends entirely on which provider you choose:

| Provider Mode | Where Data Goes | Storage / Logging / Training / Human Review |
| :--- | :--- | :--- |
| **Disabled (`KONGONO_AI_DISABLED=1`) or No Key Set** | Nowhere. | None — zero network traffic occurs. |
| **Local Ollama (`KONGONO_AI_PROVIDER=ollama` + `KONGONO_AI_LOCAL_ONLY=1`)** | `http://127.0.0.1:11434` on your own machine. | **None externally.** Stays 100% on your hardware; zero third-party storage, logging, training, or human review. |
| **Cloud API (`OPENAI_API_KEY`, `ANTHROPIC_API_KEY`, `GEMINI_API_KEY`, `GROQ_API_KEY`)** | Directly from your machine to that vendor's HTTPS API endpoint. | **Governed strictly by your vendor agreement & API tier.** Review your provider's API data-usage policy (e.g., commercial zero-data-retention / non-training API terms vs. free tiers that may log or train on inputs) before configuring cloud keys on proprietary or regulated projects. |

> **Local Session Files:** Oshie learning progress, Chie plan history, and Hantei diagnosis history are stored **locally only** under your project's gitignored `var/kongono/companions/` directory (secret-scrubbed) and are never uploaded anywhere.

---

## 5. Threat Model ("What Could Go Wrong & How Kongono Prevents It")

| # | Threat Scenario | Potential Impact | Kongono Mitigations |
| :--- | :--- | :--- | :--- |
| **T1** | **Accidental secret exfiltration** (`.env`, private keys, DB passwords, API tokens read from disk or pasted in errors) | Credential compromise | Hard blocklist in `ProjectContext::isReadablePath()`, symlink/TOCTOU `lstat`/`fstat` inode verification, scrub-before-search in `searchCode()`, fail-closed `SecretScrubber` across prompts, traces, and all `CompanionTools` responses. |
| **T2** | **Customer PII or internal network topology sent to a cloud LLM** | Privacy / compliance violation (GDPR, HIPAA, SOC 2) | Opt-in `KONGONO_AI_REDACT_STRICT=1` / `--strict-redact` masks unkeyed emails, phones, SSNs, Luhn cards, private IPs, and internal hostnames; `--dry-run-payload` lets engineers verify exact outbound JSON before transmission; `KONGONO_AI_LOCAL_ONLY=1` eliminates cloud egress altogether. |
| **T3** | **Silent failover from local Ollama to a cloud API** | Unexpected third-party data transfer | Setting `KONGONO_AI_PROVIDER=ollama` disables automatic cloud failover. Setting `KONGONO_AI_LOCAL_ONLY=1` enforces fail-closed blocking across `fromEnv()`, `FallbackProvider` chains, `chat()`, `chatStream()`, and verifies `OLLAMA_HOST` is loopback-only. |
| **T4** | **Database customer rows read by an AI tool** | Bulk customer data exposure | `ProjectContext::inspectSchema()` inspects schema catalog metadata only (never queries table rows); `.db`/`.sqlite*` files are blocked from `read_file`. |
| **T5** | **Prompt injection hidden inside untrusted repo code, comments, or error logs** | Hijacked tool calls or canary/context exfiltration | `PromptGuard` cryptographic canary tokens + `UntrustedInput` delimiter/Unicode neutralization + fail-closed output blocking + `kongo eval --redteam` (12-vector adversarial suite). |
| **T6** | **Unauthorized file writes or supply-chain tampering by AI** | Malicious code or CI/config modification | Companions run under `AgentPrincipal` with read-only tools only. Browser `/_kongono` Dev Studio **never writes to disk**. CLI writes require explicit `--apply` or interactive per-file `[y/n/a/q]` approval, pass `php -l` syntax checks, and hard-block writes to `.git/`, `.github/`, `.env*`, `.kongono/`, `.vscode/`, `.cursor/`, `.claude/`, `composer.json`, `Dockerfile`, `Makefile`, `vendor/`, `bin/`, and `deploy/`. |
| **T7** | **Untrusted repo bootstrap execution** | Arbitrary PHP execution during inspection | `KONGONO_SAFE_MODE=1` / `--no-bootstrap` inspects projects purely statically without executing `app/bootstrap.php`. |
| **T8** | **Runaway API cost** | Unexpected billing spike | Hard fail-closed `KONGONO_AI_MAX_COST_USD` / `--max-cost` / `#[MaxAiCost]` spend caps + bounded tool step/call budgets in `AgentPrincipal`. |

---

## 6. Shared Responsibility Model

Security and data privacy are a shared responsibility between the framework and the team operating it:

| Kongono Guarantees (Enforced in Code) | Developer & Organization Responsibilities |
| :--- | :--- |
| AI companions are 100% optional and send zero background telemetry. | Decide whether AI companions are permitted for your repo (`KONGONO_AI_DISABLED=1`, `KONGONO_AI_LOCAL_ONLY=1`, or approved cloud API). |
| Blocks reading `.env*`, private keys, credential files, `.git/`, `.ssh/`, `.aws/`, `var/`, `storage/`, and SQLite files. | Keep production secrets in `.env` / secret managers rather than hardcoding non-standard proprietary secrets in tracked source files. |
| Never reads database row data during companion inspection (schema metadata only). | Ensure your chosen cloud LLM account/tier includes the DPA, retention, and zero-training guarantees your compliance regime requires (or run local Ollama). |
| Scrubs known credential/key/token/header/DSN formats fail-closed by default, and masks unkeyed PII + internal URLs/private IPs when `KONGONO_AI_REDACT_STRICT=1` is enabled. | Enable `KONGONO_AI_REDACT_STRICT=1` (or `KONGONO_AI_LOCAL_ONLY=1`) when working with logs/code that may contain customer PII or sensitive internal topology, and audit payloads with `--dry-run-payload`. |
| Enforces read-only tools, diff previews, write blocklists, and `PromptGuard` output verification. | Review proposed diffs carefully before running `--apply` or merging generated code. |

> **No automated regex scrubber is a 100% guarantee against novel, unstructured sensitive prose** (for example, pasting a confidential business contract or a person's full name and medical notes into a free-text comment). If your codebase or compliance policy prohibits *any* source code or stack trace from reaching a third-party cloud LLM, enforce `KONGONO_AI_LOCAL_ONLY=1` (local Ollama) or `KONGONO_AI_DISABLED=1`.

---

## 7. Reporting a Privacy or Redaction Bypass

If you discover a secret pattern, path-traversal edge case, or redaction bypass in Kongono's AI companions or `SecretScrubber`, please report it privately via **GitHub Security Advisories** following [SECURITY.md](../SECURITY.md).
