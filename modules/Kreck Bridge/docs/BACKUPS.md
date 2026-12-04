# KRECK Data & Backups

Off-site copies ("snapshots") of the SMS (Gibbon) and the LMS (Moodle), on a schedule, to the places you choose — or downloaded by an administrator right now. Same page, same options, in both systems.

- **SMS:** *Kreck Bridge → Data & Backups* (Administrators only; module 0.5.35)
- **LMS:** *Site administration → Plugins → Local plugins → KRECK Data & Backups* (capability `local/kreck:managebackups`; plugin 2026112208)

## What a snapshot contains

| File | What it is |
|---|---|
| `kreck-<sms\|lms>-<site>-<date>-<time>-jN-db.sql.gz[.kbk]` | Full database dump (tables, views, triggers, routines). |
| `…-files.tar.gz[.kbk]` (or `.zip`) | SMS: the `uploads/` folder. LMS: `moodledata` (excluding cache, sessions, temp, trash, locks). |
| `…-manifest.json` | What was backed up, versions, and the SHA-256 of every part. Never encrypted. |

**Not included:** the application code and `config.php`. Keep your own copy of `config.php` somewhere safe. On the LMS, `moodledata/secret/` (site encryption keys) *is* included — another reason to keep encryption on.

## Options

- **When:** only manually · every N minutes/hours/days · daily · chosen weekdays · monthly (day 1–28 or last day) · advanced cron expression. Times use the school time zone.
- **What:** database + files, database only, or files only. *Dump the database now* on the Overview tab makes a one-off database file you can download.
- **Where (destinations; add as many as you like):**

| Destination | Use it for |
|---|---|
| Folder / mounted NAS or SAN | Any folder the server can write to: an NFS/SMB share, an iSCSI or Fibre Channel LUN mounted by the OS, a USB disk, an Acronis or Synology "drop" folder. Refuses folders inside the website folder and system folders. |
| S3-compatible bucket | Amazon S3, Backblaze B2, Wasabi, DigitalOcean Spaces, Cloudflare R2, MinIO, Ceph, Scaleway, Hetzner, Synology C2 / MinIO on a NAS. Multipart upload for big files. |
| SFTP | Synology/QNAP NAS, any Linux server, many hosting accounts. Needs the server's host-key fingerprint (protects against a fake server). |
| FTP / FTPS | Legacy servers. Prefer FTPS (explicit or implicit TLS); plain FTP is warned against. |
| WebDAV | Nextcloud, ownCloud, Synology WebDAV Server, many NAS boxes. HTTP Basic auth, over HTTPS. |
| Pull endpoint | For tools that fetch instead of being pushed to (see below). |

  *Coming later:* Azure Blob Storage, Google Cloud Storage, rsync, rclone, and an optional command hook that can only be switched on from the server config file.

- **How long to keep:** newest N copies, last N days, one per week for N weeks, one per month for N months. Rules combine; the newest copy is never deleted; files that are not KRECK snapshots are never touched. A destination can be marked "never delete".
- **Where is it held:** tag each destination with where it physically is (Botswana, South Africa, EU, …). The Overview shows whether a recent copy is held inside Botswana — useful for the Data Protection Act 2024 (ss. 74–78) cross-border transfer question.
- **Alerts:** e-mail addresses (Settings tab) are told if a job fails or only partly succeeds.

## Running it on schedule

- **SMS:** add a cron line (the Settings tab shows the exact one for your server):
  `0,5,10,15,20,25,30,35,40,45,50,55 * * * * php "/path/to/gibbon/modules/Kreck Bridge/cli/kreck_backup.php" --due`
  No shell cron? Use the web-cron address on the Settings tab (it uses the System Admin remote CLI key).
- **LMS:** Moodle's own cron runs the scheduled task *Run due KRECK backups* every five minutes. "Run now" starts a background process, or queues an ad-hoc task if the web server may not start processes.
- Staging: snapshots are built in a protected folder **outside the web root**. Default is a sibling of the application folder (`kreck-backups-xxxxxxxx`) or the system temp folder. Set `$kreckBackupStaging = '/path';` in the SMS `config.php`, or `$CFG->local_kreck_backup_staging = '/path';` in the Moodle `config.php`, to choose it. Keep a few GB free; "keep copies on this server" = 0 deletes the local copy after a successful send.

## Encryption — on by default, key shown once

1. Open the **Encryption & restore** tab and press **Generate key in this browser**. Your browser creates an RSA key pair. The **private recovery key is shown once**: download it and store it offline (password manager, safe, printed copy). The page will not let you switch encryption on until you have downloaded it and ticked the confirmation.
2. The server stores **only the public key**. Every file is encrypted before it leaves the server (AES-256 with a fresh key per file, the file key wrapped with your public key, HMAC-SHA-256 integrity check). Nobody without your recovery key — not this server, not your cloud provider, not us — can open the copies.
3. If you lose the recovery key, encrypted copies **cannot be recovered**. If the browser cannot generate keys (very old browser, non-HTTPS page), a server-side option exists; the key is still shown only once, but it passes through the server once.
4. To rotate the key, generate a new one on the same tab. Old copies still need the old key — keep it.

## Download directly (administrators)

*History & downloads* lists every snapshot still on the server with a download button per file, *Download everything (.zip)*, and *Remove from this server*. *Download the Restore Kit* is on the Encryption tab. Downloads need an administrator login and support the whole file; use the pull endpoint for resumable transfers.

## Pull endpoint (for a NAS or backup tool)

Create a token on the *Destinations* tab (optionally restricted to IP addresses/CIDR ranges). It is shown once and stored only as a hash. Revoke it any time.

```bash
# list snapshots held on the server
curl -H "Authorization: Bearer kbk_…" "https://SITE/…/kreck_data_pull.php?get=list"        # SMS
curl -H "Authorization: Bearer kbk_…" "https://SITE/local/kreck/backup_pull.php?get=list"   # LMS
# fetch a file from the latest snapshot (resumable: add -C -)
curl -OJ -C - -H "Authorization: Bearer kbk_…" "https://…?get=FILE_NAME"
```

Responses include `X-Checksum-SHA256`. A wrong token or IP gets 401/403 and is slowed down.

## Recipes

**Synology NAS (push, simplest):** Package Center → install *SFTP* (Control Panel → Terminal & SNMP → *Enable SSH*; File Services → *Enable SFTP*), create a user `kreckbackup` with access to a shared folder `kreck`. In KRECK add an **SFTP** destination: server = NAS address, port 22, user, password or key, folder `/kreck`, fingerprint from `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub -E sha256` run on the NAS. Press **Test**.

**Synology NAS (pull):** create a pull token restricted to the NAS IP. In *Hyper Backup* or a *Task Scheduler* script on the NAS run the `curl` commands above on a schedule; keep your own versioning on the NAS.

**Synology C2 / MinIO / any S3 on the NAS:** choose **S3-compatible**, provider *MinIO / custom*, endpoint `https://nas.local:9000`, tick *path-style*. For a self-signed certificate put the CA file path in *Custom CA certificate* — TLS checking is never switched off.

**NAS or SAN mounted on the server:** mount it with the operating system (`/etc/fstab` NFS/CIFS entry, or the iSCSI/FC LUN formatted and mounted at `/mnt/kreck`), make it writable by the web server user, and add a **Folder** destination with that path.

**Acronis:** point an Acronis file-backup plan (or *Cyber Protect* agent) at the local staging folder or at a NAS share that a **Folder** destination writes into; or have an Acronis agent on the NAS pull via the token endpoint. Acronis then provides its own versioning and off-site replication.

**Cloud bucket:** create a bucket and a key limited to that bucket (list, put, get, delete). Add an **S3-compatible** destination; for Amazon choose a region close to you (af-south-1 is Cape Town).

## Restore runbook

1. **Get the files** from the destination or the *History & downloads* tab (or a pull). You need the `.sql.gz[.kbk]`, the files archive, and `manifest.json`.
2. **Decrypt (if `.kbk`).** Unzip the **Restore Kit** on a trusted computer. Easiest: open `kreck-decrypt.html` in a browser, choose the `.kbk` file and your recovery key, press Decrypt (nothing is uploaded; practical up to ~1 GB). Any size: `php kreck-decrypt.php FILE.kbk recovery-key.pem OUTPUT`. No PHP: the plain-OpenSSL recipe in the kit's `README.txt`.
3. **Verify:** `sha256sum db.sql.gz` equals `plain_sha256` for that part in `manifest.json`.
4. **Restore the database** into an empty database on the same or newer server version:
   `gunzip -c db.sql.gz | mysql -u USER -p DATABASE` (MariaDB/MySQL) or `gunzip -c db.sql.gz | psql -U USER DATABASE` (PostgreSQL, Moodle).
5. **Restore files:** `tar -xzf files.tar.gz -C <parent folder>` (it recreates `uploads/` or `moodledata/`), then fix ownership (`chown -R www-data:www-data …`).
6. **Reinstall the application** at the same version, put your saved `config.php` in place (database name/user, `moodledata` path), then log in. On the LMS run `php admin/cli/purge_caches.php`. After restoring *both* systems from the same time, nothing needs re-linking: the SMS↔LMS link settings are inside the databases.
7. **Test it.** A backup you have never restored is a hope, not a backup. Restore into a spare server once a term.

## Safety notes

- Network rules: HTTPS is required except for private-network addresses; link-local/cloud-metadata addresses are always refused; TLS certificate checking cannot be turned off.
- Secrets (S3 secret keys, passwords, SSH keys) are stored encrypted (SMS: AES-256-GCM keyed from the server `guid` and database credentials; LMS: Moodle's `\core\encryption`) and are never shown again or written to logs.
- Only Administrators can open the page (SMS: the *Data & Backups* action; LMS: `local/kreck:managebackups`). The pull endpoint is separate and token-only.
- Verified by automated tests and live runs: schedule maths (incl. daylight saving), retention, encryption round-trip (PHP, plain OpenSSL, in-browser), database dump native and PHP fallback restored with matching checksums, local, S3 (signature vector + multipart against a test server) and WebDAV delivery, retention at destinations, the SMS and LMS pages end to end. **Not yet verified against real services:** FTP/FTPS/SFTP servers, real cloud buckets, PostgreSQL dumps, and in-browser decryption of files over ~1 GB.
