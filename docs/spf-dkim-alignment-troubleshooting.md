---
description: "Why legitimate mail fails DMARC: SPF and DKIM alignment explained, the failure patterns behind almost every case, and a diagnosis flow for any source."
---

# SPF/DKIM alignment troubleshooting: why legitimate mail fails DMARC

[Part 1 of this series](how-to-read-a-dmarc-aggregate-report.md) covered how to read an aggregate report. This part covers what to do about the most common problem those reports reveal: mail that is genuinely yours, sent by a system you pay for, failing DMARC — not because it failed authentication, but because it authenticated as the wrong domain. That is an alignment failure, and it is the number one reason legitimate mail gets junked or rejected when a domain moves to enforcement.

The short version: SPF and DKIM each answer "did this message authenticate, and for which domain?" DMARC then asks a second question — "is that domain the one in the `From:` header?" A sender can pass the first question perfectly and fail the second. This guide explains how to tell the two apart in a report, walks through the failure patterns that cause almost every case, and gives a diagnosis flow you can run on any failing source.

## What alignment means

Alignment is the comparison between the domain that authenticated and the domain your recipients see in the `From:` header (the *header From* domain). Two different domains are involved in every message:

- **SPF authenticates the envelope sender** — the return-path domain used for bounces. This is often *not* your domain: sending platforms route bounces through their own infrastructure, so the envelope sender is something like `em.vendor-mail.net` even when the visible `From:` is `you@example.com`.
- **DKIM authenticates the signing domain** — the `d=` value in the DKIM signature. A platform can sign with its own domain, or with yours if you have set up signing for your domain in its control panel.

DMARC passes when **either** mechanism both passes *and* aligns. How strict the comparison is comes from your own DMARC record:

- **Relaxed alignment** (the default: `aspf=r`, `adkim=r`) — the authenticated domain must share the same *organizational domain* as the header From. `notifications.example.com` aligns with `example.com`; `example.com` aligns with `news.example.com`. This is the right setting for almost every domain.
- **Strict alignment** (`aspf=s`, `adkim=s`) — the domains must match exactly. `notifications.example.com` does **not** align with `example.com`. Strict alignment breaks most multi-sender setups and buys very little; unless you have a specific reason and a fully inventoried sender list, leave both modes relaxed.

Two consequences worth internalizing:

- **A subdomain sending as itself usually aligns for free.** Under relaxed alignment, mail from `news.example.com` with SPF and DKIM both authenticating `news.example.com` passes against the `example.com` policy — this is exactly the first record in the worked example in part 1's companion reports, and it needed no special handling. What a subdomain does *not* inherit is its parent's SPF record: `news.example.com` needs its own SPF record authorizing its senders, because SPF is looked up on the envelope domain, not the parent.
- **Subdomains get their own policy lever.** The `sp=` tag in your DMARC record sets the policy for subdomains that do not publish their own record. Mail from a subdomain that fails DMARC is judged against `sp=`, not `p=` — in the example policy used throughout this series (`p=quarantine`, `sp=reject`), a failing subdomain message is rejected even while the parent domain is only at quarantine.

## The two answers in every report — and which one DMARC believes

Every record in an aggregate report carries the raw material for both questions, in two different places:

- **`auth_results`** — the raw authentication outcomes. For SPF: the envelope domain that was checked and whether it passed. For DKIM: the signing domain (`d=`), the selector, and whether the signature verified. This section answers "did it authenticate, and as whom?"
- **`policy_evaluated`** — the receiver's DMARC verdict. Its `spf` and `dkim` fields do **not** mean "did the check pass." They mean "did it pass *and align*." This section answers "did DMARC count it?"

Confusing those two sections is the single most common misreading of a report. Consider this real pattern, from a Microsoft report for `example.com` (89 messages, source `198.51.100.23`):

- `auth_results` SPF: domain `em.vendor-mail.net`, result **pass**
- `auth_results` DKIM: domain `example.com`, selector `vendork1`, result **pass**
- `policy_evaluated`: `dkim` **pass**, `spf` **fail**, disposition `none`

Read only the first line and you would say "SPF passed." Read the verdict and SPF "failed." Both are true — about different questions. SPF authenticated the message successfully *as `em.vendor-mail.net`*, the sending vendor's bounce domain. That domain shares nothing with `example.com`, so even relaxed alignment fails, and the receiver correctly recorded SPF as an alignment failure. What saved the message is the second line: the vendor also signed DKIM with `d=example.com`, which passed and aligned, so DMARC passed overall and the disposition was `none`.

DMARCConsole keeps these as separate facts in the report detail view (Reports → DMARC Reports → View on the report). Each record row leads with the overall DMARC verdict, then a DKIM column and an SPF column. Each mechanism column shows the result DMARC acted on — the *alignment* result — with the raw authentication result and the domain it belongs to underneath it (for example, "em.vendor-mail.net: pass"), plus the DKIM selector where there is one. When a source looks contradictory — passing and failing at the same time — you are almost always looking at an authentication pass paired with an alignment failure.

![Report detail for the Microsoft report discussed below — the record’s SPF column shows Fail (the alignment result) with “em.vendor-mail.net: pass” (the authentication result) underneath it](images/report-detail-alignment.png)

## The common failure patterns

Nearly every legitimate-but-failing source is one of these five. Each is stated as: what the report shows, why it happens, and the fix.

### 1. A third-party sender authenticating as itself

**Report shows:** SPF pass and/or DKIM pass in `auth_results`, but for the platform's domains — its envelope domain, its signing domain — while `policy_evaluated` shows both as fail. DMARC fails on mail you recognize as yours.

**Why:** the platform's defaults are set up to authenticate *itself*, because that works fine until a customer enforces DMARC. This is the pattern from the example above with one piece missing: the vendor signed as itself instead of as `example.com`, so neither mechanism aligned.

**Fix:** in the platform's settings, configure sending for *your* domain — every reputable platform supports this. Typically that means verifying the domain, publishing the DKIM public keys it gives you (as CNAMEs or TXT records under selectors it names), and, if it sends from a dedicated envelope subdomain, publishing an SPF record for that subdomain that includes the platform. Aim to get **DKIM signing as your domain** above all: it is the durable half of the pair (see pattern 3). Do not "fix" this by loosening your DMARC record — relaxed alignment is already the loose setting; the sender is the problem, not the policy.

### 2. SPF aligned to the wrong domain — the bounce-domain trap

**Report shows:** SPF authentication pass, SPF alignment fail, DKIM aligned pass (or no DKIM). DMARC passes if DKIM is aligned; the SPF column looks broken on an otherwise healthy sender.

**Why:** SPF can only ever align when the *envelope* domain aligns, and platforms deliberately use their own envelope domains for bounce handling, click tracking, and reputation isolation. Your own SPF record is irrelevant here — the check ran against *their* domain and passed against *their* record.

**Fix:** usually, none required, provided DKIM is aligned — SPF alignment failure on a platform sender is a normal, permanent condition, and chasing it wastes effort. If the platform offers a custom return-path / envelope domain on a subdomain of yours (for example `bounce.example.com`), taking it makes SPF align too, which is nice belt-and-braces. Otherwise, accept SPF as the supporting mechanism and make sure DKIM carries the alignment.

### 3. Forwarding breaks SPF (and DKIM usually survives it)

**Report shows:** a source you do not recognize — often a university, an ISP, or a company mail server — with SPF fail, DKIM aligned pass, DMARC pass. Counts are usually small and scattered.

**Why:** a recipient (or an intermediate system) forwarded the message. The forwarding server's IP is not in the envelope domain's SPF record, so SPF fails — correctly, from the receiver's chair. The DKIM signature, being cryptographic and attached to the message itself, survives forwarding untouched as long as the forwarder does not modify the signed content.

**Fix:** none, and none is needed — DMARC passes. This pattern is the strongest practical argument for ensuring every sender signs DKIM as your domain: SPF alignment is fragile by design, DKIM alignment is not. (Receivers increasingly apply ARC (Authenticated Received Chain) to vouch for forwarded mail, which helps their local decisions, but it does not change what your reports show or what you should configure.)

### 4. Mailing lists and modifying gateways break both

**Report shows:** SPF fail or unaligned, DKIM fail, DMARC fail — on mail that was legitimate when it left your server.

**Why:** the list or gateway changed the message after signing: a subject tag, an unsubscribe footer appended to the body, a rewritten `From:`. Any change to a signed header or the body invalidates the DKIM signature, and the list's server is not in your SPF record either. Both mechanisms fail for a message that was genuinely yours.

**Fix:** mostly, accept it. This is a known edge of DMARC with no clean sender-side remedy; volumes are typically tiny, and list operators mitigate on their side (including rewriting the `From:` to the list's own domain, which makes the mail *the list's* for DMARC purposes). Do not hold back your enforcement timeline over list traffic, and do not chase individual list sources in your reports — weigh them by count, note them as explained, and move on.

### 5. DKIM present but not aligned — or not verifying at all

**Report shows one of two different problems, which the report lets you separate:**

- **Authentication pass, alignment fail:** `auth_results` shows a DKIM pass, but `d=` is the vendor's domain, a legacy domain, or a subdomain that does not align under your mode. Same family as pattern 1 — the fix is signing-domain configuration at the sender.
- **Authentication fail:** `d=` *is* your domain, but the result is fail. The signature did not verify. Causes: the public key record was changed or deleted (key rotation done in the platform but not in DNS, or the reverse), the wrong selector is being published, or an intermediary is modifying signed content (pattern 4). Check the selector named in `auth_results` against the TXT record at `<selector>._domainkey.<domain>` — that record is what receivers check, and a mismatch or missing record fails every signature using it.

**Fix:** for the first, reconfigure signing at the platform. For the second, compare the selector and key in DNS against what the sending platform currently shows in its settings; key mismatches after a platform-side rotation are the classic cause.

## A step-by-step diagnosis flow

Run any failing (or confusing) source through these steps in order. The whole pass takes a couple of minutes per source.

**1. Start from the verdict, not the raw results.** Open the record and read `policy_evaluated` first: which of SPF/DKIM counted, and what disposition was applied? If at least one shows pass, DMARC passed — you are looking at a cosmetic issue (usually pattern 2), not a delivery problem.

**2. Read `auth_results` and write down four things:** the SPF domain and result, and the DKIM `d=` domain and result. You now know, for each mechanism, whether it authenticated at all and *as which domain*.

**3. Compare each authenticated domain to the header From domain**, using the alignment modes from `policy_published` (`adkim`/`aspf`). Under relaxed, compare organizational domains; under strict, compare exact domains. This tells you which mechanism *should* have counted — and whether the receiver's verdict makes sense. (It almost always does; receivers are good at this arithmetic.)

**4. Classify the failure.** No authentication pass at all → the sender is not set up for your domain yet, or is not yours (check whether you recognize the source at all — [part 1](how-to-read-a-dmarc-aggregate-report.md) covers telling spoofing from misconfiguration). Authentication pass for a foreign domain → pattern 1 or 2. SPF-only failure with DKIM aligned → pattern 3, no action. Both failing on mail you sent → pattern 4 or 5.

**5. Decide which mechanism will carry this sender.** Default answer: **DKIM.** Configure the sender to sign as your domain; treat aligned SPF as a bonus where a custom envelope domain is available. A sender aligned on DKIM alone survives forwarding; a sender aligned on SPF alone does not.

**6. Make the change at the sender, not in your DMARC record.** Publish the DKIM records the platform gives you, verify the domain in its console, set the custom envelope domain if offered. Nothing in your `_dmarc` record needs to change to fix an alignment problem, and weakening it (or dropping back to `p=none` "until it's fixed") only blinds you.

**7. Verify in the next reports, then wait a cycle.** Alignment fixes show up in reports within a day or two of the first sends after the change. Confirm the source now shows an aligned pass at its usual volume before you count it done — and before you advance policy on the strength of it. Low-volume senders may need a full send cycle (a month, for monthly billing) to prove themselves.

## Worked example: the vendor that authenticated as itself

Return to the Microsoft report above: 89 messages from `198.51.100.23`, header From `example.com`, published policy `p=quarantine`, `adkim=r`, `aspf=r`.

- **Step 1 — verdict:** `dkim` pass, `spf` fail, disposition `none`. DMARC passed. Not a delivery problem.
- **Step 2 — raw results:** SPF passed as `em.vendor-mail.net`; DKIM passed as `example.com` (selector `vendork1`).
- **Step 3 — compare:** `vendor-mail.net` shares no organizational domain with `example.com` → SPF cannot align, even relaxed. `example.com` aligns with itself → DKIM counts. The receiver's verdict is exactly right.
- **Step 4 — classify:** pattern 2 (bounce-domain trap) with healthy DKIM. The vendor routes bounces through its own domain — normal platform behavior — and signs as the customer.
- **Steps 5–7:** DKIM already carries this sender. No change needed; note it as explained and move on.

Now remove one fact: suppose the vendor had *not* been set up to sign as `example.com`, and its DKIM `d=` was `vendor-mail.net` too. Authentication results would look identical at a glance — two passes — but both alignment checks would fail, DMARC would fail, and at `p=quarantine` those 89 messages a day would be going to junk; at `p=reject`, refused. Same platform, same mail, one settings page of difference. That is why the fix is always at the sender's signing configuration, and why you find these sources during the monitoring phase rather than after enforcement.

## When the answer is "nothing is broken"

A healthy domain at enforcement still shows alignment failures in its reports every day: forwarded mail with SPF failures (pattern 3), list traffic (pattern 4), platform senders whose SPF will never align (pattern 2), and outright spoofing attempts that fail everything — which is the system working as designed. The goal was never a report with zero failures. The goal is that **every legitimate source aligns on at least one mechanism, and the failures that remain are explained.** If you can say that about your domain, your alignment work is done, whatever the raw failure count says.

## Where to go next

- [How to read a DMARC aggregate report](how-to-read-a-dmarc-aggregate-report.md) — part 1: report anatomy, and telling spoofing from misconfiguration.
- [DNS Setup Guides](dns-guides.md) — the DMARC record itself, `adkim`/`aspf` and `sp=` tags, and the staged rollout from monitoring to enforcement.
- In the panel, open Reports → DMARC Reports and click View on any report: the record rows show the authentication and alignment results side by side — the fastest way to run the diagnosis flow above on a real source.
