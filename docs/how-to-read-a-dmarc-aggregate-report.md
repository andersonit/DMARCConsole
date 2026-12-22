---
description: "Learn to read a DMARC aggregate report: sources, authentication results, and dispositions explained - which failures need action and which are noise."
---

# How to read a DMARC aggregate report

A DMARC aggregate report is a receiver's daily summary of the mail it saw claiming to be from your domain: who sent it, whether it authenticated, and what the receiver did with it. The raw report is an XML file, and nobody should have to read XML to protect their domain — DMARCConsole parses it into sources, counts, and pass/fail results for you. This guide explains what each piece of the report means, so the numbers in the panel make sense and you know which failures need action and which ones are just the internet being the internet.

## Where reports come from

When a receiving mail system — Google, Microsoft, Yahoo, and thousands of smaller operators — accepts mail with your domain in the `From:` header, it looks up your DMARC record at `_dmarc.<your-domain>`. That record tells the receiver two things: your policy for mail that fails DMARC (`p=none`, `quarantine`, or `reject`), and where to send reports (the `rua` address). Roughly once a day, each receiver mails an aggregate report covering the previous day's traffic to that address.

Three consequences follow from that design:

- **Reports are per-receiver.** Google's report only covers mail Google received. A quiet report from one receiver says nothing about the others, which is why the useful view is always the combination of every report for a domain over time.
- **Reports are summaries, not message copies.** An aggregate report contains counts grouped by sending source, not subjects, bodies, or recipient addresses. (Per-message failure samples are *forensic* reports, the `ruf` address — valuable when they arrive, but many large receivers no longer send them for privacy reasons.)
- **No report does not mean no mail.** It can also mean no mail reached that receiver that day, the receiver does not send DMARC reports, or your reporting setup has a gap — most commonly a missing external-reporting authorization record when reports go to a different domain. The [DNS Setup Guides](dns-guides.md) cover that record, and the built-in DNS checker tests for it.

## The anatomy of a report

Every aggregate report has the same three sections. DMARCConsole shows you the contents of all three without making you open the XML, but knowing the structure helps when a number looks strange.

### 1. Report metadata — who is reporting, and for when

The metadata names the reporting organization (for example, `google.com`), gives a contact address and a unique report ID, and states the time window the report covers as a begin/end pair. Reports usually cover a UTC day, so a report that arrives on Tuesday morning typically describes Monday's mail. When you are correlating a spike with something you sent, check the window first — a campaign sent late in your local day may land in the next report, or split across two.

### 2. Policy published — what the receiver saw in your DNS

This section echoes the DMARC record the receiver found when it evaluated your mail: your domain, the policy (`p`), the subdomain policy (`sp`), and the alignment modes (`adkim`/`aspf`). It is a snapshot of your DNS *as the receiver saw it*, which makes it a quiet debugging tool. If you changed your policy yesterday and today's reports still show the old value, that is DNS propagation and caching, not a problem with your edit. If reports keep showing a policy you never published, check that you edited the record for the right domain — including whether the mail in question uses a subdomain with its own record.

### 3. Records — the actual traffic, grouped by source

The body of the report is a list of records. Each record describes a group of messages that shared the same sending IP address and the same authentication results, and it carries:

- **Source IP** — the address that connected to the receiver. This is the single most useful field for identifying *who* is sending as you.
- **Count** — how many messages in the window matched this record. Always weigh failures by count: three failing messages and three thousand failing messages are different problems.
- **Policy evaluated** — the receiver's DMARC verdict for the group: whether SPF and DKIM were *aligned* (see below), and the disposition the receiver applied (`none`, `quarantine`, or `reject`).
- **Identifiers** — the `From:` domain the messages claimed, and usually the envelope sender domain used for SPF.
- **Authentication results** — the raw SPF and DKIM outcomes behind the verdict: which domain SPF authenticated, which domain signed the DKIM signature (`d=`), the selector used, and whether each check passed or failed on its own terms.

![Aggregate report — records showing source, volume and authentication results](images/report-detail-records.png)

## The one distinction that matters: authentication vs. alignment

Most confusion about DMARC reports comes from mixing up two different questions:

1. **Did the message authenticate?** SPF checks whether the sending IP is authorized for the envelope sender's domain. DKIM checks whether the message carries a valid cryptographic signature from some domain. Either check can pass on its own.
2. **Was the authentication aligned with the `From:` domain?** DMARC only counts a pass when the domain that authenticated matches the domain in the visible `From:` header — exactly, under strict alignment, or at the organizational-domain level under relaxed alignment (the default, and the right choice for almost everyone).

A message **passes DMARC when either SPF or DKIM passes *and* is aligned**. It does not need both. This produces the four patterns you will see again and again:

| SPF | DKIM | DMARC result | What it usually means |
|---|---|---|---|
| Aligned pass | Aligned pass | **Pass** | Healthy, fully configured sender. This is the goal for your own mail systems. |
| Fail or unaligned | Aligned pass | **Pass** | Very common and fine. Forwarding breaks SPF because the forwarder's IP is not in your record, but the DKIM signature survives the trip. |
| Aligned pass | Fail or unaligned | **Pass** | Also fine, though worth improving: DKIM is the more durable of the two, especially through forwarding. |
| Neither aligned | Neither aligned | **Fail** | The message could not prove it was yours. Either a legitimate sender is misconfigured, or someone is spoofing you. Telling those apart is the real work — see below. |

Note the trap in the middle rows: a report can show SPF *passing* and DMARC still *failing*, because the SPF pass was for a different domain than the `From:` — the classic case is a marketing platform that sends from its own envelope domain and signs with its own DKIM domain. The mail authenticated perfectly, just as *them*, not as you. The fix is never to weaken your DMARC record; it is to have the sender authenticate as your domain, which every reputable platform supports through a custom sending domain and DKIM signing setup.

## Reading a failing source: spoofing or misconfiguration?

A failing record is a question, not a verdict. Work through it in this order:

**1. Do you recognize the source?** Look at the source IP and the domains in the authentication results. Legitimate-but-misconfigured senders usually identify themselves: the DKIM `d=` domain or the envelope domain belongs to a service you use — your CRM, your invoicing system, a newsletter platform, a support desk. Spoofing traffic, by contrast, tends to come from IP addresses with no relationship to you and no authentication for any domain you know.

**2. How much mail is it?** A handful of failing messages from an unknown source is background noise; every domain with a public presence gets some. A large, steady volume from one source is either a real sender you have forgotten or a real spoofing campaign — both deserve attention, but different kinds.

**3. Does the pattern match a known breakage?** A few signatures cover most legitimate failures:

- **Forwarding** — SPF fails, DKIM passes aligned. DMARC passes overall. No action needed.
- **Mailing lists** — the list rewrites the subject or appends a footer, which invalidates the DKIM signature; SPF authenticates the list's domain, not yours. DMARC fails even though the original message was legitimate. This is a known, largely unsolvable edge; volume is usually small.
- **Third-party sender signing as itself** — SPF and DKIM both pass, neither aligned. Fixable, and worth fixing: enable the platform's custom-domain/DKIM options so it authenticates as you.
- **A sender you forgot** — the office printer/scanner, the website contact form, the billing system, a subdomain used by one department. The report is doing its job: it found mail you did not know you were sending.
- **Subdomain mismatch** — mail from `news.example.com` failing against `example.com` expectations, or the reverse. Under relaxed alignment, a DKIM signature from a subdomain aligns with the parent; SPF needs the subdomain's own record to authorize its senders.

**4. What disposition was applied?** The disposition tells you what the receiver actually did, which may differ from your published policy — receivers can override policy based on their own local rules, in both directions. At `p=none`, disposition is `none` and nothing was blocked; you are purely observing. That is the point of the monitoring phase: learn your sending landscape before enforcement touches a single message.

## What "good" looks like, and when to enforce

You are ready to move from monitoring toward enforcement when the reports tell a boring story:

- Every legitimate source is identified, and each one passes DMARC through aligned DKIM (preferred) or aligned SPF.
- Your aligned pass rate is sustained at roughly 98% or better over at least two weeks, with critical senders — the systems that send invoices, password resets, and customer mail — at 99% or better.
- The remaining failures are explained: small-volume forwarding/list breakage, and unknown sources you have concluded are not yours.
- You have watched long enough to see your infrequent senders. Monthly billing runs and quarterly notices only appear in reports when they send; estates with those patterns may need up to 90 days at `p=none` before the picture is complete.

From there, the staged path — `none` → `quarantine` → `reject`, advancing on evidence rather than dates — is covered in the [DNS Setup Guides](dns-guides.md). Parked domains that send no mail at all can skip the journey and publish `p=reject` immediately.

## A short worked example

Suppose a day's combined reports for `example.com` show three sources:

- **Your mail provider** — 412 messages, SPF aligned pass, DKIM aligned pass. Healthy. Nothing to do.
- **A newsletter platform** — 1,850 messages, SPF pass for the platform's domain, DKIM pass for the platform's domain, DMARC fail. This is your biggest sender failing alignment. The fix is in the platform's settings: verify your domain there and publish the DKIM records it gives you, so it signs as `example.com`. Until then, do not advance your policy — enforcement would junk your own newsletter.
- **An unknown IP in another country** — 23 messages, SPF fail, no DKIM. You do not recognize it, the volume is small, and nothing authenticates as anyone you know. This is almost certainly spoofing noise. At `p=reject` it gets refused, which is exactly what enforcement is for.

That is the whole skill: identify every source, fix the legitimate ones until they align, and let enforcement handle the rest.

## Where to go next

- [SPF/DKIM alignment troubleshooting](spf-dkim-alignment-troubleshooting.md) — part 2 of this series: the deep dive on fixing the legitimate-but-failing senders above.
- [DNS Setup Guides](dns-guides.md) — the records themselves, the rollout path, and the authorization records reporting depends on.
- If no reports are arriving at all, start with the DNS checker on the domain — **Domains → (a domain) → DNS Check** — which verifies your DMARC record and reporting authorization against live DNS and shows the recommended record where something is missing.
