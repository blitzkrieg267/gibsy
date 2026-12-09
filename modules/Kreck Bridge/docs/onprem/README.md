# KRECK on two on-premises towers (small / budget deployment)

**Setup:** one tower runs the SMS (Gibbon), another tower in the same room runs the LMS (Moodle). Each runs Docker. Users reach both over the internet; the two systems talk to each other over the school's own network.

This is a sound budget option for a pilot or one small-to-medium school. It is not high availability: each system is one machine on one disk.

## 1. Read this first: "Docker gives public IPs" is not how it works

Containers do not get public IP addresses. What makes a server reachable from the internet is the **internet line + router + DNS + a TLS certificate**:

| | Users (front door) | SMS ↔ LMS (backend) | Backups between towers |
|---|---|---|---|
| Reachable from | the internet, by name (`sms.school.example`, `lms.school.example`) | **the LAN only**, by a private name (`*-internal.school.lan`) and private IP | the LAN only (SFTP on port 2222) |
| How | static public IP + router forwards 80/443, **or** Cloudflare Tunnel | Caddy with its own internal certificate, restricted to the other tower's IP | SFTP container, bound to the LAN IP |

So: give the *users' side* a public name, keep the *backend* off the internet. KRECK's link needs HTTPS (the SMS event sync and export, and the LMS webhook, refuse plain http), which is why the backend gets its own internal certificate rather than plain http.

**Pick how users reach you**
- **Mode A — static public IP** (ask the ISP for a business line with a fixed IP). Forward ports 80 and 443 from the router to the tower. Caddy gets free Let's Encrypt certificates. Best for privacy and control.
- **Mode B — Cloudflare Tunnel** (no static IP, behind CGNAT, or you do not want open ports). Outbound-only. Cloudflare terminates TLS (a cross-border processing point). See `tunnel/README.md`.
- A cheap VPS with a WireGuard tunnel back to the school is a third option (static IP without the ISP); not covered here.

## 2. Hardware and operating system

Your hardware (i5/i7, 32 GB, 1 TB SSD per tower) is more than enough for one school. Rough, **unmeasured** expectations: the SMS is light; Moodle is comfortable at about 100–200 simultaneously active users, and a whole class starting the same quiz at once is the real peak. The school's **upload bandwidth** will limit you before the CPUs do.

Do these regardless of OS:
- A **UPS** on each tower (mandatory: a power cut mid-write is the most common way small servers lose data).
- Disable sleep/hibernate; set BIOS to "power on after power loss".
- One SSD is one point of failure: rely on the backups in section 6, and test a restore.

**Recommended: Ubuntu Server 24.04 LTS on both towers**, Docker Engine + the Compose plugin. Free, boots straight into the containers with no login, no forced reboots.

**If you must use Windows 11** (supported, with care) — see section 8.

## 3. Folder layout on each tower

```
kreck-sms/                      kreck-lms/
  docker-compose.yml              docker-compose.yml
  Dockerfile, nginx.conf …        Dockerfile, nginx.conf …
  .env                            .env
  gibbon/   <- the SMS source     moodle/   <- the LMS source (has public/ inside)
  extra-ca/ <- peer CA (sec. 5)   extra-ca/
  incoming/ <- received backups   incoming/
```
Copy `sms/` to the SMS tower and `lms/` to the LMS tower. Keep the folders on the Linux filesystem (on Windows: inside WSL, never on `C:\`).

## 4. Bring up each tower

**Both towers**
1. `cp .env.example .env`; fill in the names, long random passwords, the *other* tower's LAN IP, and `CADDYFILE` (`Caddyfile.public` for Mode A, `Caddyfile.tunnel` for Mode B).
2. Give each tower a **fixed LAN IP** (DHCP reservation in the router), e.g. SMS `192.168.1.11`, LMS `192.168.1.12`.
3. **DNS.** Public names point to the public IP (Mode A) or the tunnel (Mode B). Make the same names also work *inside* the building by "split DNS": in the router/Pi-hole/Windows DNS, resolve `sms.school.example` and `lms.school.example` to the towers' LAN IPs. The `*-internal.school.lan` names are mapped for you inside the containers (`extra_hosts`); add them to staff PCs' DNS only if an administrator needs them.
4. Router (Mode A only): forward TCP 80 and 443 to the tower. Forward nothing else. Never forward 3306 (database), 2222 (SFTP) or RDP/SSH.

**SMS tower**
1. `git clone` the KRECK SMS source into `gibbon/` (branch with the Kreck Bridge module), then `docker compose build`.
2. `docker compose run --rm app composer install --no-dev` and `sudo chown -R 33:33 gibbon` (www-data).
3. `docker compose up -d`, open `https://sms.school.example` and run the Gibbon installer. Database host is `db`; use `DB_NAME`/`DB_USER`/`DB_PASSWORD` from `.env`.
4. In Gibbon `config.php` add: `$kreckBackupStaging = '/var/kreck-backups';`
5. Install the *Kreck Bridge* module (Admin → Manage Modules).

**LMS tower**
1. `git clone` the KRECK LMS source into `moodle/`, `docker compose build`, `docker compose run --rm app composer install --no-dev`.
2. `cp config.php.example moodle/config.php`, `sudo chown -R 33:33 moodle`.
3. Install Moodle from the command line (**MariaDB 11.4 is what this stack uses — Moodle's current core requires it**):
   `docker compose run --rm app php admin/cli/install_database.php --agree-license --lang=en --adminuser=admin --adminpass='…' --adminemail=… --fullname=… --shortname=…`
4. `docker compose up -d`; open `https://lms.school.example`. The `cron` service runs Moodle cron every minute (needed for scheduled backups and webhook delivery).

## 5. The SMS ↔ LMS link (backend)

Each tower's Caddy serves a private name with its own certificate authority, and only answers the other tower's IP.

1. Start both stacks once. Copy each Caddy root certificate to the *other* tower's `extra-ca/` folder:
   `docker compose cp caddy:/data/caddy/pki/authorities/local/root.crt ./peer-root.crt` → place it as `extra-ca/<name>.crt` on the other tower, then `docker compose restart app cron`. The container trusts it at start-up.
2. In the **LMS**: create the KRECK web-service token as usual. In the **SMS** → *Kreck Settings*: LMS endpoint `https://lms-internal.school.lan`, paste the token.
3. In the **LMS** → KRECK settings: webhook URL `https://sms-internal.school.lan/modules/Kreck%20Bridge/kreck_webhook.php`, same shared secret as the SMS. Set the SMS base URL (for "View in SMS" links, used by people's browsers) to the *public* name `https://sms.school.example`.
4. The LMS `config.php.example` already relaxes Moodle's private-address block for the LAN (`curlsecurityblockedhosts`) — otherwise Moodle refuses to call the SMS at `192.168.x.x`. Check *Site administration → General → Security → HTTP security* afterwards.
5. Use the heartbeat buttons on each side to confirm the link both ways.

The public front doors refuse the backend paths (`/webservice/*`, `/login/token.php` on the LMS; `kreck_webhook.php` on the SMS). If you use the **Moodle mobile app**, remove that rule on the LMS public host (the app needs those paths).

## 6. Backups — use the towers as each other's off-site copy

Use KRECK **Data & Backups** (see `../BACKUPS.md`). Each tower holds a copy of the *other* system, plus one encrypted copy outside the building.

1. On the receiving tower: `docker compose --profile backup-target up -d backup-sftp` (SFTP on `BACKUP_SFTP_LAN_IP:2222`, LAN only). Get its fingerprint:
   `docker compose exec backup-sftp ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub -E sha256`
2. On the sending system → Data & Backups → Destinations → **SFTP**: server = receiving tower's LAN IP, port 2222, user `kreckbackup`, password from `.env`, folder `/incoming`, the fingerprint above, jurisdiction *Botswana*. Press **Test**.
3. Create a nightly job (e.g. 02:00): database + files, encrypted, send to that destination, keep newest 7 + 4 weekly + 6 monthly. Do the same in the other direction.
4. Add a third destination off-site: an S3-compatible bucket, or a rotated USB disk mounted on one tower as a **Folder** destination. This is what protects you from fire, theft or flood.
5. Generate the encryption recovery key in the browser, store it offline (not on either tower), and **do a restore test** into a spare machine each term.
6. The SMS tower's `cron` service runs `kreck_backup.php --due` every five minutes; Moodle's cron runs its backup task.

## 7. Security checklist

- Only 80/443 reach the towers from the internet (Mode A), or nothing at all (Mode B). The database containers publish no ports.
- Keep the OS and containers patched; `docker compose pull && docker compose up -d` monthly for the stock images (`mariadb`, `nginx`, `caddy`, `redis`), `docker compose build --pull` for the app image.
- Long random values in `.env`; keep `.env` out of git and backed up separately and securely.
- Administrator accounts on both systems: strong passwords, and 2FA on Moodle for admins.
- Use the host firewall as a second layer: allow 80/443 from anywhere, 2222 only from the peer, SSH only from the admin PC.
- Do not put the staging folder (the `backups` volume) on a share the web server exposes. It is a Docker volume, outside the web roots, by default.

## 8. If the towers run Windows 11

Works, with these differences (Windows 11 Pro is recommended; Home also runs WSL2):

- **Docker:** install *Docker Desktop* (WSL2 backend), or install Docker Engine inside an Ubuntu WSL2 distribution. Docker Desktop is free for small organisations only — check its current licence terms for your school.
- **Keep the project inside WSL** (`\\wsl$\Ubuntu\home\you\kreck-sms`), not on `C:\`. Bind-mounting Windows folders is slow and breaks file permissions.
- **Resources:** create `%UserProfile%\.wslconfig`:
  ```
  [wsl2]
  memory=24GB
  processors=6
  networkingMode=mirrored
  ```
  `mirrored` networking (Windows 11 22H2+) lets other machines on the LAN reach published ports directly. With mirrored networking you also need to allow inbound connections for the WSL VM in the Hyper-V firewall — see Microsoft's WSL networking documentation for the exact command for your build.
- **Start at boot without anyone logging in:** Docker Desktop normally starts at login. Either enable Windows auto-login plus "Start Docker Desktop when you sign in", or run Docker Engine in WSL with systemd enabled and a *Task Scheduler* task "At startup" that runs `wsl -d Ubuntu --exec true`. All services use `restart: unless-stopped`, so they come back by themselves.
- **Windows Update:** set Active hours and restart notifications; schedule reboots outside school hours. An unplanned update reboot is the main reliability risk on Windows.
- **Windows Defender Firewall:** allow inbound 80/443 (Mode A). Never expose RDP to the internet.
- Disable sleep and hibernation (`powercfg /h off`, Power & battery → Never).
- If anything in this section fights you, install Ubuntu Server instead — the same compose files work unchanged.

## 9. What has and has not been checked

- **Checked here:** both compose files validate (`docker compose config`) with and without the tunnel/backup profiles; the KRECK Data & Backups features this relies on are tested (see `../BACKUPS.md`); the HTTPS requirement of the SMS↔LMS link, the Moodle private-address block, and MariaDB 11.4 as Moodle's minimum were confirmed from the code in this project.
- **Not checked (no Docker daemon or Windows machine was available while writing this):** that the images build and the stacks boot; the nginx rules for Moodle's routing; Caddy's internal-CA flow between the towers; Cloudflare Tunnel; Windows 11 and WSL2 behaviour; real ISP behaviour (static IP versus CGNAT). Expect small fixes on first run — start with the SMS tower alone, then the LMS tower, then the link in section 5, then backups.
