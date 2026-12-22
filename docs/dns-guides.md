---
description: "Publish the DNS records DMARC reporting needs: DMARC rua/ruf, SPF, DKIM, MTA-STS, and TLS-RPT - what each record does and how to reach enforcement."
---

# DNS Setup Guides

DMARC reporting is a DNS exercise: you publish records that tell
receiving mail servers where to send reports and what to do with mail
that fails authentication, and DMARCConsole collects and explains what
comes back. This guide covers every record involved — DMARC itself,
the authorization records for cross-domain reporting, TLS-RPT, and
MTA-STS — and the safe order to roll them out.

## How reporting works, in one paragraph

A receiver that gets mail claiming to be from your domain looks up
your DMARC record, checks SPF and DKIM *alignment*, applies your
published policy to failures, and — usually once a day — mails an XML
aggregate report to the address in your record's `rua` tag. Your
DMARCConsole mailbox receives those reports; the fetcher files them
into the panel. Nothing about your own outbound mail changes: the
records below only affect how *receivers* treat and report on mail
that uses your domain.

!!! warning "Exact-match rule"
    Reports are accepted per exact domain. A report about
    `lists.example.com` is only stored if `lists.example.com` is a
    monitored domain in the panel — the parent domain's entry does not
    cover it. Add every subdomain that sends mail as its own domain,
    and publish a DMARC record for it (or rely on the parent's `sp=`
    tag for policy, but you still need the panel entry to *see* its
    reports).

## The DMARC record

Published as a TXT record at `_dmarc.<your-domain>`:

```dns
v=DMARC1; p=none; rua=mailto:dmarc@yourdomain.example; ruf=mailto:dmarc@yourdomain.example; fo=1; adkim=r; aspf=r
```

Point `rua`/`ruf` at the mailbox your DMARCConsole fetcher reads (the
address configured as the report address in Settings).

| Tag | Meaning | Guidance |
| --- | --- | --- |
| `v` | Version | Always `DMARC1`. Required. |
| `p` | Policy for failures | Start at `none`, advance through `quarantine` to `reject` — see the rollout below. |
| `sp` | Policy for subdomains | Defaults to `p`. Set explicitly once you enforce, so subdomain behavior is deliberate. |
| `rua` | Aggregate report address | Your report mailbox. This is what fills DMARCConsole. |
| `ruf` | Forensic report address | Same mailbox if you want per-message failure samples. Many large receivers no longer send forensic reports for privacy reasons; those that do are valuable. |
| `fo` | Forensic trigger | `fo=1` sends a forensic sample when *either* SPF or DKIM fails — the useful setting. (`fo=0` requires both to fail.) |
| `adkim` / `aspf` | Alignment mode | `r` (relaxed: organizational domain may match) is right for almost everyone. `s` (strict: exact domain match) only if you control every sender and understand the subdomain consequences. |
| `ri` | Report interval (seconds) | Receivers treat it as a hint; the default 86400 (daily) is fine. |

## The rollout: none → quarantine → reject

The policy tag is a dial, not a switch. Advance on **evidence**, not
just on dates:

1. **`p=none` — monitoring (typically 2–4 weeks).** You get reports
   and change nothing about delivery. Stay until every legitimate
   sender is identified and aligned. One week can be enough for
   simple domains; estates with monthly or quarterly senders (billing
   systems, annual-review mailers) may need up to 90 days to see
   everything at least once.
2. **Advance when the data is clean:** aligned pass rate at or above
   ~98% sustained for 14 consecutive days, every critical sender at
   ~99%+, and no *unknown* failing sources left — every failure is
   either explained or is traffic you don't recognize because it
   isn't yours.
3. **`p=quarantine` — spam-folder enforcement (at least 2 weeks).**
   Failures now land in junk. Watch that the aligned pass rate holds
   above ~99% and no legitimate stream degrades.
4. **`p=reject` — full enforcement.** Receivers refuse failing mail
   outright. This is the goal: at reject, spoofing your domain
   becomes unreliable for attackers.

Two shortcuts and one modernization:

- **Parked and non-sending domains skip the journey.** If a domain
  sends no mail at all, publish `v=DMARC1; p=reject; rua=…` (and a
  null SPF record, `v=spf1 -all`) immediately — there is no
  legitimate traffic to protect, and reject stops abuse from day one.
- **Test on a low-volume subdomain first** when you're unsure — its
  reports land in the same panel.
- **`pct=` is legacy.** Older guides ramp enforcement with
  `pct=25/50/100`; receivers implemented it inconsistently, and
  DMARCbis (RFC 9989) removed it in favor of the `t=y` test flag.
  The staged `p=` path above is the reliable mechanism today.

## Alignment, briefly

A message passes DMARC when **either** SPF or DKIM passes *and* the
domain it authenticated matches the `From:` domain. SPF authenticates
the envelope sender's domain; DKIM's `d=` tag names the signing
domain. Under relaxed alignment the match is at the organizational
domain (a DKIM signature from `mail.example.com` aligns for
`example.com`); under strict, it must be exact. Most "DMARC failures"
are really alignment failures — the sender authenticated fine, just
for *their* domain (a marketing platform signing as itself), which is
why the fix is always "make the sender sign/send as your domain,"
never "turn off the check."

## Reporting to a different domain: authorization records

If your `rua`/`ruf` points at an address in a *different* domain —
the normal case when DMARCConsole's mailbox lives on its own domain —
receivers first verify that the receiving domain consents. For every
monitored domain, publish at the **report domain**:

```dns
<monitored-domain>._report._dmarc.<report-domain>  TXT  v=DMARC1;
```

For example, if `example.com` reports to `dmarc@reports.example.net`,
the record `example.com._report._dmarc.reports.example.net` must
exist. Without it, many receivers silently send nothing — the single
most common reason a new domain shows "no reports yet." The built-in
DNS checker (below) tests for these records.

## TLS-RPT: reports about encrypted delivery

TLS-RPT tells senders where to report problems delivering mail to
your servers over TLS — expired certificates, name mismatches,
missing encryption. Publish a TXT record at `_smtp._tls.<domain>`:

```dns
v=TLSRPTv1; rua=mailto:dmarc@yourdomain.example
```

Use the same report mailbox; DMARCConsole separates TLS-RPT reports
from DMARC reports automatically and shows them under
**Reports → TLS Reports**.

## MTA-STS: telling senders to require TLS

MTA-STS lets your domain publish a policy that says "always deliver
to me over TLS, to these MX hosts." Two pieces:

1. A TXT record at `_mta-sts.<domain>` — the `id` is a version stamp
   you change whenever the policy changes:

   ```dns
   v=STSv1; id=2026010101
   ```

2. A policy file served over HTTPS at
   `https://mta-sts.<domain>/.well-known/mta-sts.txt`:

   ```text
   version: STSv1
   mode: testing
   mx: mail.example.com
   max_age: 86400
   ```

Start in `mode: testing` (senders report problems via TLS-RPT but
still deliver), watch the TLS reports for a clean period, then flip
to `mode: enforce` with a fresh `id` and a longer `max_age` (a week
or more). The panel's DNS checker verifies both the TXT record and
that the policy file is reachable and valid.

## Verifying with the built-in checker

**Domains → (a domain) → DNS Check** compares every record above
against live DNS — SPF, DKIM selectors, DMARC (including the
reporting-address checklist and the authorization records), TLS-RPT,
and MTA-STS:

![DNS check for a domain](images/dns-check.png)

Where a record is missing or wrong, the checker shows the record it
recommends, ready to copy into your DNS provider:

![DNS check — the DMARC card with the recommended record](images/dns-check-dmarc.png)

Run it after every DNS change (allow for propagation — the checker
queries public resolvers, so it sees what receivers see), and any
time a domain's reports stop arriving. The per-type status also shows
on the Domains list, and a fresh check runs automatically whenever a
domain is added.

![Domains list with per-type DNS status](images/domains.png)
