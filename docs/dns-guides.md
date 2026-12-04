# DNS Setup Guides

!!! note "Status: planned"
    This page is a placeholder. The DNS setup guides have not been
    written yet; this stub records the intended scope so the
    navigation reflects the planned documentation set.

Planned coverage: the recommended DNS records for each report type —
the `_dmarc` record (rua/ruf, `fo=1`) for aggregate and forensic
reports, the `_smtp._tls` record for TLS-RPT, and MTA-STS — plus
external-domain verification records, and the policy journey from
monitoring (`p=none`) through quarantine to reject, including
alignment (`adkim` / `aspf`) choices.

For now, [Installation, step 11](installation.md#11-add-your-first-domain-and-publish-its-dmarc-record)
covers the basic `_dmarc` record for your first domain, including the
exact-domain matching rule for subdomains.
