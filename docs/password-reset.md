---
description: "Recover a DMARCConsole account two ways: the emailed password reset link, or the CLI emergency reset - and how lockouts and MFA interact with each."
---

# Password Reset and Account Recovery

There are two ways back into a DMARCConsole account when a password
is lost:

1. **Emailed reset link** — the *Forgot your password?* link on the
   sign-in page. Works when outbound mail is configured.
2. **Command-line emergency reset** — for whoever operates the
   server, when email reset is unavailable or the mailbox is the
   thing that's lost. Always works with shell (or container) access
   to the installation.

Both change the **password only**. Neither touches multi-factor
authentication: an account with TOTP enabled still has to enter its
authenticator code (or a backup code) at the next sign-in. See
[MFA](configuration.md#mfa) for what happens if the second factor
itself is lost.

## Emailed reset link

On the sign-in page, choose **Forgot your password?**, enter your
username or the email address on your account, and submit. If the
account exists, a reset link is emailed to the address on file.

- The link **expires after one hour**, **works once**, and
  requesting a new link cancels any earlier ones.
- The page answers the same way whether or not the username/email
  matches an account, so it cannot be used to probe which accounts
  exist. Requests are rate-limited (per account identifier and per
  IP address); hitting the limit silently sends no further mail
  until the hour passes.
- The new password must satisfy the same policy as a profile
  password change: at least 12 characters with an uppercase letter,
  a lowercase letter, a digit and a symbol.
- Completing a reset **signs out every other session** for the
  account. If the reset was not you, sign in, change the password
  again from your profile, and check the Activity Log.

### Requirements

Emailed links need outbound mail and the panel's public URL to be
configured with real values (not the `example.com` placeholders a
fresh install starts with):

- `smtp_host`, `smtp_port`, `smtp_encryption`, `smtp_username`,
  `smtp_password` and `smtp_from_email` — under **Settings** in the
  panel (see the [Configuration](configuration.md) reference). An
  unauthenticated local relay (for example Postfix on `localhost`)
  works: leave the username and password empty.
- `app_url` — the public URL of the panel, used to build the link
  in the email.

If those are not configured, the forgot-password page says so
plainly instead of pretending to send mail, and points at the
command-line route below. Once you are back in, configure outbound
mail under Settings so emailed links work next time — the same
settings summary and notification emails already use.

If the login CAPTCHA (Turnstile/reCAPTCHA) is enabled, the
forgot-password form enforces it too, exactly like the sign-in form.

## Command-line emergency reset

Run this on the server, in the DMARCConsole installation directory:

```sh
php backend/reset_admin_password.php <username>
```

It prompts for the new password twice, with echo disabled. The
password is hashed inside PHP and is never echoed, logged, or
passed on a command line. By default the account **must choose its
own password at next sign-in** — the password set in a terminal is
treated as temporary.

Useful options:

| Option | Effect |
| --- | --- |
| `--list` | List the accounts (username, email, role, state) — for when the username itself is forgotten. |
| `--generate` | Generate a strong temporary password and print it once, instead of prompting. |
| `--no-force-change` | Don't force a change at next sign-in. The password must then satisfy the full complexity policy. |
| `--activate` | Also reactivate a deactivated account as part of the reset. |
| `--password-stdin` | Read the password from stdin (automation). The interactive prompt is preferred. |

The username may also be given as the account's email address. The
reset cancels any outstanding emailed reset links and signs out the
account's existing sessions.

**Docker installs** run the same script inside the app container:

```sh
docker compose exec app php backend/reset_admin_password.php <username>
```

A note on lockout: the panel's failed-login lockout is held in the
browser session, not the database, so there is no server-side
lockout to clear — after a command-line reset, sign in from a fresh
browser session (or clear cookies) and you are in.

This script replaces the old manual recovery route (generating a
password hash by hand and updating `admin_users` in SQL). That route
still works in a pinch — see
[Appendix D](installation.md#d-create-the-first-super_admin-account-by-hand)
— but the script is safer: no hash handling in shell history, the
forced-change flag and session invalidation are set for you, and the
reset is written to the Activity Log.

## Which one should I use?

- **You forgot your password and mail is configured:** emailed link.
- **Mail is not configured, the mailbox is gone, or you are the only
  admin and locked out:** command-line reset.
- **Another admin is locked out and you are signed in as
  super_admin:** reset their password under **System → User
  Management**. That also signs out their existing sessions and
  cancels their outstanding reset links.
- **Password fine, authenticator lost:** neither reset helps — that
  is the MFA recovery case in
  [Configuration → MFA](configuration.md#mfa).
