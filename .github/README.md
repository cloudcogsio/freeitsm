<h1 align="center">FreeITSM, with Modern, Backups and Storage</h1>

<p align="center"><strong>This is <a href="https://github.com/edmozley/freeitsm">FreeITSM</a> by Ed Mozley, kept up to date with every release, plus three additions that are not part of FreeITSM itself.</strong></p>

<p align="center">
<a href="#the-modern-look">Modern look</a> &nbsp;·&nbsp;
<a href="#backups">Backups</a> &nbsp;·&nbsp;
<a href="#storage">Storage</a> &nbsp;·&nbsp;
<a href="#branches-and-updates">Branches and updates</a> &nbsp;·&nbsp;
<a href="#questions-and-problems">Questions and problems</a>
</p>

<p align="center"><img src="/docs/modern-look/home-light.jpg" alt="The FreeITSM home page in the Modern look" width="820"></p>

---

Everything FreeITSM does, this does too: the 24 modules, the self-service portal, the REST API and MCP server, installing and upgrading. For all of that, read **[FreeITSM's README](https://github.com/cloudcogsio/freeitsm/blob/upstream-main/README.md)** (also in this branch as [README.md](/README.md)), the [FreeITSM wiki](https://github.com/edmozley/freeitsm/wiki) and [freeitsm.co.uk](https://freeitsm.co.uk).

All three additions are **off until you switch them on**. With them off, this behaves exactly like the FreeITSM release it is built on.

| Addition | Where | What it gives you |
|---|---|---|
| [The Modern look](#the-modern-look) | System → Branding → Interface | One consistent frame for every module, the sign-in pages and the portal, in your logo and brand colour |
| [Backups](#backups) | System → Backups | Encrypted, scheduled backups of the database, every stored file and the encryption key, to a folder or S3-compatible storage, with Verify and Restore |
| [Storage](#storage) | System → Storage | Keep ticket and change attachments, documents, recordings and war-room files in S3, store by store |

## The Modern look

An optional second look: one calm, consistent frame for every module, the sign-in pages and the self-service portal, carrying **your** logo and brand colour. Classic, the standard FreeITSM look, stays the default.

| Classic (the default) | Modern |
|---|---|
| ![Classic home page](/docs/modern-look/classic-home.jpg) | ![Modern home page](/docs/modern-look/home-light.jpg) |

Each module keeps its own colour as its identity (a thin strip, a marker by its name, its launcher tile), while buttons, links and selections use your brand colour. Light or Dark stays each person's own choice.

| | |
|---|---|
| ![Calendar in Modern, light](/docs/modern-look/module-light.jpg) | ![Calendar in Modern, dark](/docs/modern-look/module-dark.jpg) |
| ![Analyst sign-in in Modern](/docs/modern-look/signin-analyst.jpg) | ![Portal in Modern, light](/docs/modern-look/portal-light.jpg) |

**Turn it on** in System → Branding → Interface: choose Modern, pick a brand colour (or one read from your logo), optionally add a logo for dark backgrounds, and save. Choose Classic to go back.

Screenshots of every page, what it changes and what it leaves alone, and how it works: **[MODERN-LOOK.md](/MODERN-LOOK.md)**.

## Backups

System → Backups sends a copy of everything FreeITSM needs to come back (the database, every stored file and the encryption key) to a folder or to S3-compatible storage.

- **Encrypted** with a passphrase you choose (libsodium; every chunk authenticated, nothing readable from the target).
- **Incremental**: a file already in the target is not sent again.
- **Scheduled** daily or weekly, or **Back up now**; keeps the number of backups you choose.
- **Verify** checks a backup end to end without restoring it.
- **Restore** from System → Backups (administrators) puts FreeITSM into maintenance mode, takes a safety backup first and can roll back to it. `php scripts/backup_restore.php` restores from the command line, including onto a new server.
- Covers the stores kept in S3 through [Storage](#storage).
- The people concerned are told when a backup fails or the setup changes. A separate *Storage and backups* permission decides who can set it up.

> [!NOTE]
> FreeITSM itself [chose not to include in-app backups](https://github.com/edmozley/freeitsm/pull/535): it leaves backups to your server's backup tools and lists what they must include with `php scripts/backup_manifest.php`. That is good advice, and it applies here too. Backups is an extra, application-aware copy, made with what FreeITSM knows about its own data; keep using your server's own backups alongside it.

## Storage

FreeITSM's Files module can keep its content in S3. System → Storage does the same for the rest of what FreeITSM stores:

- **Ticket attachments, change attachments, documents, recordings and war-room files**, each with its own switch between its folder and S3.
- **One S3 connection**, tested before it is saved (or taken over from Files' own), with server-side encryption and a warning on plain http.
- **Moving a store** between its folder and S3 copies it in the background and checks every file; the old copies are removed only when you choose Finish.
- Administrators are told when storage changes; the *Storage and backups* permission decides who can change it.

## Branches and updates

| Branch | What it is |
|---|---|
| **`main`** (this one) | FreeITSM plus the three additions. Only ever merged into, never rebased or force-pushed, so a clone or fork can keep pulling. |
| **`upstream-main`** | An exact copy of FreeITSM's own `main`, for comparing and for anyone who wants plain FreeITSM from here. |

Each FreeITSM release is merged into `main` here soon after it comes out. To update, pull `main` and upgrade the way FreeITSM's README describes (with Docker, rebuild; then run System → Database verification). The additions' tables and settings are added by Database verification like FreeITSM's own.

## Questions and problems

- **About the Modern look, Backups or Storage**: open an issue on [this repository](https://github.com/cloudcogsio/freeitsm/issues). For the Modern look, please say whether it also happens with Classic.
- **Anything else**, or anything that also happens without the additions, is a FreeITSM matter: report it on [FreeITSM](https://github.com/edmozley/freeitsm/issues).
- Please don't raise the additions on FreeITSM's own issues or discussions.

## Licence and credit

FreeITSM is © 2026 Ed Mozley, under the [MIT licence](/LICENSE); the additions are under the same licence. Fixes and improvements that suit every FreeITSM install are sent to FreeITSM as pull requests rather than kept here.
