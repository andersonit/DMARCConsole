---
description: "Choose and configure the one report mailbox DMARCConsole reads: point your domains rua, ruf, and TLS-RPT records at it and connect the fetcher."
---

# Report Mailbox Sources

DMARCConsole collects reports from **one** mailbox — the address your
domains' DMARC `rua`/`ruf` and TLS-RPT records point at. Which service
that mailbox lives in is your choice: the report fetcher reads exactly
one **ingestion source**, selected in **Settings → Report Mailbox —
Ingestion Source**.

| Source | Use it when | Authentication |
|---|---|---|
| IMAP | The report mailbox is on a conventional mail server (Dovecot, Postfix, a hosting provider, …) | Host, username, password |
| Microsoft 365 (Graph API) | The report mailbox is in Microsoft 365 / Exchange Online | One-time app registration in your tenant + a delegated sign-in |
| Gmail (Gmail API) | The report mailbox is a Gmail or Google Workspace mailbox | One-time Google Cloud project + OAuth client in your own account + a delegated sign-in |

Whichever source you pick, the behaviour afterwards is the same:
unread messages in the Inbox are classified (aggregate, forensic, and
TLS-RPT reports), stored, and then filed using the **After Successful
Processing** / **After Failed Processing** actions from the Settings
page — by default, moved to a `processed` or `failed` folder.

## IMAP

The original source. Fill in the **IMAP Mailbox** section of the
Report Mailbox card in Settings: host, encryption, username, password,
and the folder to scan
(usually `INBOX`). The fetcher connects on each cron run and processes
unread messages.

## Microsoft 365 (Graph API)

Exchange Online is retiring basic authentication for IMAP, so a
Microsoft 365 report mailbox is read through Microsoft Graph instead.
There is no password to store: you register an application in **your
own** Microsoft tenant once, paste its IDs into Settings, and sign in
with the mailbox account. DMARCConsole stores the resulting OAuth
tokens (never a password) and refreshes them automatically.

The Settings card walks through the same steps in place; the summary:

1. **Register the app.** In the Microsoft Entra admin center
   (entra.microsoft.com): **Identity → Applications → App registrations
   → New registration**. Name it `DMARCConsole`; choose **Accounts in
   this organizational directory only (single tenant)**.
2. **Redirect URI.** Platform **Web**, value:
   `https://<your panel host>/oauth/microsoft_callback.php`
3. **API permissions.** Add **Microsoft Graph → Delegated permissions**:
   `Mail.ReadWrite`, `Mail.ReadWrite.Shared`, and `offline_access`, then
   **Grant admin consent** for the tenant.
4. **Client secret.** Under **Certificates & secrets**, create a secret
   (24 months) and copy its **Value** immediately — it is shown once.
5. **Connect.** In Settings, enter the **Directory (tenant) ID** and
   **Application (client) ID** from the app's Overview page plus the
   secret value, save, then click **Connect Microsoft 365 Mailbox** and
   sign in.

### Shared mailboxes

A report mailbox is often a **shared mailbox** (no licence cost, several
admins can open it). Shared mailboxes cannot sign in themselves, so:

- Grant a licensed user **access** to the shared mailbox (for example
  Full Access, in the Exchange admin center).
- Sign in with **that user** via Connect.
- Enter the shared mailbox's address in **Report Mailbox Address**.

DMARCConsole then reads the shared mailbox through the user's grant —
that is what the `Mail.ReadWrite.Shared` permission is for (the read-only `Mail.Read.Shared` variant is not enough — the fetcher also files messages in the shared mailbox). Leave the field
blank to read the signed-in user's own mailbox instead.

### Filing folders

Processed and failed messages are filed according to the **Filing
actions** in Settings: for each, choose mark as seen, move to trash,
or move to a folder. Move-to files into a subfolder of the mailbox's
Inbox with the name you give (`processed` and `failed` by default) —
the same layout for every source — created automatically on first
use. Move to trash lands the message in the mailbox's Trash /
Deleted Items folder: recoverable if something was mis-filed, never
an immediate permanent delete.

### Cleanup

The nightly cleanup follows the active source. For Microsoft 365 it
permanently deletes messages older than **Mailbox Cleanup**
(`mailbox_retention_days`, default 14 days) from the filing
subfolders and Deleted Items, and from the Inbox itself (read
messages only) when a filing action is Mark as seen; the failed
folder follows the **Failed-Folder Cleanup** mode. One difference
from IMAP: the IMAP cleanup also sweeps read Inbox messages
unconditionally, which suits a dedicated report mailbox, while the
Microsoft cleanup leaves a user's own Inbox alone unless filing
puts mail there. Database report history is governed separately by
`report_retention_days`.

### If the connection breaks

Token problems (a revoked grant, an expired client secret, a password
policy change) surface in the fetcher log as a Microsoft error message.
Fix the cause in Entra, then use **Disconnect** and **Connect** in
Settings to sign in again. Reports that arrived in the meantime are
still sitting unread in the Inbox and are picked up on the next run.

## Gmail (Gmail API)

A Gmail (or Google Workspace) mailbox can serve as the report mailbox
without IMAP or a stored password: DMARCConsole connects through the
Gmail API with OAuth. As with Microsoft 365, you register the app in
your own Google account — a free Google Cloud project — so there is no
central DMARCConsole app and nothing to verify with Google.

### Setup

1. In the **Google Cloud Console** (console.cloud.google.com), sign in
   as the Gmail account that will receive the reports and create a
   project named `DMARCConsole`.
2. Enable the **Gmail API** for the project (APIs & Services → Library).
3. Configure the consent screen in the **Google Auth Platform**: on
   the **Branding** page set the app name to `DMARCConsole` and your
   Gmail address as the support and developer contact email; the
   **Audience** page's user type is **External**.
4. On the **Data Access** page, add the scope
   `https://www.googleapis.com/auth/gmail.modify` — read, label, and
   move to trash. DMARCConsole never requests permanent-delete access.
   **Save the page before continuing** — an unsaved scope is silently
   dropped from the grant at connect time, and the fetcher then fails
   with "insufficient authentication scopes".
   The rest of that page is Google's verification application
   (justification text, a demo video) — optional, and not needed for a
   self-hosted install; leave it blank and save.
5. On the **Clients** page, create an OAuth client (type: Web
   application) and add the redirect URI
   `<your panel URL>/oauth/google_callback.php` — the Settings page
   shows the exact URI for your installation.
6. Paste the client ID and secret into Settings, save, and click
   **Connect**.

While the app is in **Testing** status, Google expires the connection
every 7 days. Publishing the app (Audience → **Publish app**) removes
the expiry — Google first requires an Application home page and a
privacy policy link on the Branding page. As the only user, you click
through Google's "unverified app" warning when connecting.

### Filing labels

Gmail files with labels instead of folders. Processed reports get the
label `DMARCConsole/processed` and leave the Inbox; failures get
`DMARCConsole/failed`. Labels are created on first use, and the names
follow the Filing actions in Settings, exactly as the IMAP and
Microsoft folder names do.

### Cleanup

The nightly cleanup trashes mail older than the mailbox retention
setting from the filing labels (and from the Inbox itself when a
mark-as-seen filing action leaves mail there). The Gmail API scope
DMARCConsole uses does not include permanent deletion, by design:
trashed mail is purged by Google automatically after 30 days.

### If the connection breaks

A revoked grant or a Testing-status expiry surfaces in the fetcher
log as a Google error message. Fix the cause in the Google Cloud
Console, then use **Disconnect** and **Connect** in Settings to sign
in again. Reports that arrived in the meantime are still sitting
unread in the Inbox and are picked up on the next run.
