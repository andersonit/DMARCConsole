---
description: "The DMARCConsole JSON API for scripts and automation: read report data and statistics, add domains and summary recipients, and authenticate requests."
---

# API Reference

DMARCConsole has a small JSON API for scripts: monitoring dashboards,
alerting, and provisioning. It covers the things automation actually
needs — report data and statistics to read, and adding domains and
summary recipients to write.

## Authentication

Every request carries a bearer token:

```
Authorization: Bearer dmc_0123456789abcdef0123456789abcdef01234567
```

Create tokens in the panel under **Settings → API Tokens**
(super administrators only). A token is shown **once**, at creation —
only its SHA-256 hash is stored — and can be revoked on the same page;
revocation takes effect immediately. Treat tokens like passwords and
serve the panel over HTTPS.

Requests without a valid token get `401`.

## Conventions

- Base URL: `https://<your-panel-host>/api/v1/`
- Success: `{"data": ...}` — list endpoints add a `meta` object with
  the paging values used.
- Failure: `{"error": {"code": "...", "message": "..."}}` with a
  matching HTTP status (`400` bad JSON, `401` bad token, `404` unknown
  id, `405` wrong method, `409` already exists, `422` invalid input).
- A record counts as **failed** when neither SPF nor DKIM passed with
  alignment — the RFC 7489 rule the panel uses everywhere.

## Endpoints

### Domains

```
GET /api/v1/domains.php
GET /api/v1/domains.php?id=3
```

Lists the monitored domains with their latest DNS check: overall
result plus per-type status and record for SPF, DKIM, DMARC, TLS-RPT
and MTA-STS.

```
POST /api/v1/domains.php
{"fqdn": "example.com"}
```

Adds a domain and runs its first DNS check immediately, exactly like
adding it in the panel. Returns `201` with the domain (including the
check results); `409` if the domain is already monitored.

### Reports

```
GET /api/v1/reports.php?domain_id=3&days=30&failures_only=1&limit=50&offset=0
```

Lists aggregate reports, newest first. All parameters are optional:
`days` defaults to 30 (max 365), `limit` to 50 (max 200).

```
GET /api/v1/reports.php?id=262
```

One report in full: the published policy, message totals, and every
source record with its sending service (when identifiable), the
plain-language failure diagnosis, and SPF/DKIM results — the same
information as the panel's report page.

### Statistics

```
GET /api/v1/stats.php?days=30
GET /api/v1/stats.php?domain_id=3&days=7
```

Headline numbers for a monitoring dashboard: report and message
counts, failures, and the pass rate for the window; a per-domain
breakdown when no domain is given; and the top failing source IPs.

### Recipients

```
GET /api/v1/recipients.php
```

Lists summary recipients with their domain subscriptions.

```
POST /api/v1/recipients.php
{"email": "client@example.com", "name": "Client Name",
 "frequency": "weekly", "domain_ids": [3, 5]}
```

Adds a recipient, subscribed to the given domains. `name` and
`domain_ids` are optional; `frequency` is `daily` or `weekly`
(default). As with recipients added in the panel, API-created
recipients are enabled and verified — only create them for people who
have agreed to receive the reports. Returns `201`; `409` if the email
already exists, `422` for an unknown domain id.

## Example

```bash
curl -H "Authorization: Bearer $DMARC_TOKEN" \
  https://admin.example.com/api/v1/stats.php?days=7
```

```json
{
  "data": {
    "days": 7,
    "reports": 54,
    "messages": 255,
    "failures": 11,
    "pass_rate": 95.69,
    "domains": [ ],
    "top_failing_sources": [ {"ip": "203.0.113.44", "failures": 11} ]
  }
}
```
