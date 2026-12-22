---
description: "Understand DMARC aggregate, forensic, and TLS-RPT reports: what each one tells you, how to read the detail views, and what to do about failures."
---

# Interpreting Reports

DMARCConsole collects three kinds of reports. This guide explains
what each one tells you, how to read the detail views, and — the part
that matters — what to *do* about each kind of failure. The running
example is a real shape of trouble: a marketing platform sending
unaligned mail, plus a spoofing attempt, both in one report.

## Aggregate reports (DMARC)

Aggregate reports are daily XML summaries from each receiver: "here
is every message we saw claiming to be from your domain, grouped by
sending source, with authentication results." They contain counts,
not message content.

### Reading the detail view

![Aggregate report — header and summary](images/report-detail.png)

The header names the **reporting organization** (who sent the
report), the **period** covered, and your **published policy** at the
time. Below it, the report breaks into **records** — one per sending
source:

![Aggregate report — records with diagnoses](images/report-detail-records.png)

Each record shows:

- **Source** — the sending IP, identified by reverse lookup and the
  GeoIP/ASN databases (a platform name like SendGrid or Amazon SES,
  or a network owner). This is who actually sent the mail.
- **Volume** — how many messages.
- **SPF / DKIM results** — authentication for that source: did SPF
  pass, did DKIM pass, and (the column that decides DMARC) did the
  authenticated domain **align** with your `From:` domain.
- **Disposition** — what the receiver did with the failures:
  `none` (delivered anyway, monitoring mode), `quarantine` (junk
  folder), or `reject` (refused).
- **Diagnosis** — a plain-language explanation of each failure and
  what it usually means. This is the field to read first.

Remember the pass rule: a message passes DMARC when **aligned SPF or
aligned DKIM** passes — one of the two is enough. A record where SPF
fails but DKIM aligns is a *pass*, and usually just forwarding.

### The failure gallery: what to do about each

**A service you use, failing alignment.** The classic: your CRM or
newsletter platform sends as your domain but signs DKIM with *its*
domain (or isn't in your SPF). The diagnosis says the sender's
authentication setup needs fixing. **Action:** in that platform's
settings, complete their domain-authentication flow (they publish two
or three CNAMEs — a DKIM delegation and a return-path alignment) so
they sign as your domain. Verify in the next reports: the same source
should show aligned. If the platform can't do it, that is a finding
about the platform, not about your DNS.

**Forwarded mail.** SPF breaks in forwarding (the forwarder's IP
isn't in the original sender's SPF), so forwarded messages often show
SPF fail — but the original DKIM signature survives forwarding, so
they pass on DKIM alignment. **Action:** none. This is normal and is
exactly why DMARC needs only one of the two.

**Mailing lists.** Lists may break DKIM by modifying the body or
subject, and break SPF the same way forwarding does. **Action:**
usually none — most list traffic to your domain is small, and
receivers make their own allowances. If a list you run is the
problem, it needs ARC support or a subdomain of its own.

**A source you don't recognize, failing everything.** No DKIM, SPF
fail, often invoice- or payment-flavored sending patterns in the
forensic samples. That's spoofing — someone sending *as* you without
your infrastructure. **Action:** none available and none needed at
`p=reject` — the disposition column shows receivers refusing it,
which is the system working. At `p=none`, this row is your business
case for advancing the policy (see the
[rollout path](dns-guides.md#the-rollout-none-quarantine-reject)).

**Your own mail server, failing.** Your IPs, your domain, broken
results — a missing DKIM key after a migration, a new outbound relay
not added to SPF. **Action:** fix today; this is legitimate mail your
policy will eventually reject. The DNS checker's DKIM selector probe
helps confirm what receivers can see.

**A subdomain you forgot.** Reports about `billing.example.com` when
you only set up `example.com` — some system sends as a subdomain.
**Action:** add the subdomain as its own monitored domain (exact-match
rule), publish its records, and bring it through the same rollout.

### Watching trends

The Analytics page turns the same data into pass rates and source
rankings over time. Two habits worth building: check it after any
sending change (new platform, new server), and glance at the failing
sources weekly — a *new* failing source is the one event that always
deserves a look, because it is either a colleague's new tool or
someone else's spoofing.

![Analytics](images/analytics.png)

## Forensic reports

Forensic reports are per-message samples sent (by receivers that
still send them) when an individual message fails, if you publish
`ruf` with `fo=1`. Where an aggregate report says "312 messages from
this source failed," a forensic report shows you *one of the
messages*: subject, sending server, authentication detail, and the
original headers.

![Forensic report detail](images/forensic-detail.png)

Use them to answer "what *is* this mail?" — the headers and subject
usually identify a spoofing campaign or a misconfigured internal
system in seconds. Two cautions: receivers redact or omit content to
varying degrees, and many large providers no longer send forensic
reports at all, so an empty forensic page is normal, not a fault.

## TLS-RPT reports

TLS-RPT reports cover a different question — not "was this mail
really from you?" but "could senders deliver to your servers over
encrypted TLS?" Each report names the policy that applied (MTA-STS or
DANE), the successful session count, and any failures with detail:

![TLS report detail](images/tls-detail.png)

The failures worth acting on:

- **Certificate expired / validation failed** — your MX's certificate
  is broken for real senders. Renew or fix the chain; until you do,
  some senders fall back to plaintext or defer.
- **Hostname mismatch** — the certificate doesn't cover the MX
  hostname. Reissue with the right name.
- **No policy found** — the sender couldn't fetch your MTA-STS policy
  (the `mta-sts.` host down, or the file invalid). This is the report
  you watch during an MTA-STS `testing` period: a clean run of these
  reports is your evidence for flipping to `enforce` — see
  [MTA-STS](dns-guides.md#mta-sts-telling-senders-to-require-tls).
- **STARTTLS not offered** — a receiving server (or a middlebox in
  front of it) isn't advertising encryption at all.

A steady background of *successful* sessions with zero failures is
the healthy state; TLS-RPT is quiet when things are fine, which is
what you want from it.
