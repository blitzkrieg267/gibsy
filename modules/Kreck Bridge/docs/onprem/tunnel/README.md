# Cloudflare Tunnel (Mode B) — when you cannot get a static public IP

Use this if the school's line is behind carrier-grade NAT (typical for mobile/LTE and some fibre), or you do not want to open router ports.

1. Put the school's domain on Cloudflare (free plan is enough).
2. Cloudflare dashboard → *Zero Trust* → *Networks* → *Tunnels* → *Create a tunnel* (Cloudflared). Create **one tunnel per tower** (SMS and LMS).
3. Copy the tunnel token into that tower's `.env` as `TUNNEL_TOKEN`, and set `CADDYFILE=Caddyfile.tunnel`.
4. In the tunnel's *Public hostname* tab add: hostname `sms.school.example` (or `lms.…`) → service `http://web:80`.
   - LMS tower: do **not** publish `/webservice/*` or `/login/token.php` (add a path rule or a Cloudflare WAF custom rule that blocks them) unless you use the Moodle mobile app.
   - SMS tower: block `/modules/Kreck%20Bridge/kreck_webhook.php` the same way.
5. Start with `docker compose --profile tunnel up -d`.

What you give up: Cloudflare terminates TLS, so Cloudflare can technically see traffic in transit, and that traffic is processed outside Botswana. Under the Data Protection Act 2024 (ss. 74–78) treat that as a cross-border transfer: record it in your data-protection register and prefer Mode A (static IP, certificates held on your own server) if you can get it. The SMS↔LMS link and the backups never go through Cloudflare; they use the LAN.
