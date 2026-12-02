# Copy-Share (self-hosted)

A self-hosted shared clipboard: paste text, an image or files, get a link and a QR code, open it on another device. Expiration, password protection and burn-after-reading included. Everything is encrypted at rest (AES-256-GCM), with no database: just drop the files on any PHP host.

## Screenshots

| New share | Share page with link and QR code |
|---|---|
| ![New share](docs/screenshots/nouveau-partage.png) | ![Text share with QR code](docs/screenshots/partage-texte.png) |
| **Share list** | **Password-protected share** |
| ![Share list](docs/screenshots/historique.png) | ![Password gate](docs/screenshots/mot-de-passe.png) |

## Why on Tailscale + Proxmox (or any home server)

- **Private by default**: behind [Tailscale](https://tailscale.com), the app is only reachable from your own devices (phone, laptop, work PC). There are no open ports, nothing exposed to the internet, and no account to create.
- **Phone ↔ PC in two seconds**: paste on the PC, scan the QR code with your phone, done. It also works the other way: take a photo on the phone, then open the link on the PC. No cable, no email to yourself, no messaging app.
- **Your data stays home**: files never pass through a third-party cloud. They are stored encrypted on your disk, and expired shares are purged automatically.
- **Real HTTPS for free**: `tailscale serve` provides a valid certificate (`*.ts.net`), which modern clipboard features need, such as copying an image back into the clipboard.
- **Tiny footprint**: one PHP file and no database. A small Debian LXC container on Proxmox (512 MB RAM, 1 CPU) is plenty. It is easy to snapshot and back up: copy the `data-*` folder.
- **Works anywhere else too**: Raspberry Pi, NAS, VPS, or classic shared hosting over FTP.

## Installation

Requirements: PHP 8.0+ with `openssl`, `mbstring` and `fileinfo`. Optional: `gd` (strips EXIF/GPS from photos) and `zip` ("download all").

```bash
# Debian / Ubuntu (e.g. a Proxmox LXC)
sudo apt install apache2 php php-mbstring php-gd php-zip
sudo git clone https://github.com/the-BOST/copy-share-selfhosted /var/www/html/share
sudo chown -R www-data: /var/www/html/share

# Optional: private HTTPS through Tailscale
curl -fsSL https://tailscale.com/install.sh | sh
sudo tailscale up
sudo tailscale serve --bg 80
```

Open `http://<server>/share/`. On first run, a `data-<random>` folder is created next to `index.php` with the encryption key (`key.php`) and the encrypted shares. **Back it up**: without `key.php`, the shares can't be read.

Behind a reverse proxy (such as `tailscale serve` or Caddy), make PHP see HTTPS so that the generated links use `https://`. With Apache: `SetEnvIf X-Forwarded-Proto https HTTPS=on`. With Nginx, also add `location ~ /data- { deny all; }` (Apache is already covered by the generated `.htaccess`).

To allow 100 MB uploads, add a `.user.ini` next to `index.php`:

```ini
upload_max_filesize = 100M
post_max_size = 110M
max_execution_time = 300
memory_limit = 256M
```

The limits (sizes, quota, rate limits, EXIF stripping, `DEBUG`) are constants at the top of `index.php`. The interface is in French.

## Routes

| Command | Description |
|---|---|
| `/` | New share (text, image or files) |
| `POST /?a=share` | Create a share (JSON reply when `Accept: application/json`) |
| `/?s=<id>` | View a share (password / burn-after-reading gate if set) |
| `/?s=<id>&raw` | Raw text |
| `/?s=<id>&f=<n>` | Download file *n* (`&inline` previews images) |
| `/?s=<id>&zip` | Download all files as a ZIP |
| `/?a=history&q=<search>` | List and search active shares |
| `POST /?a=delete` | Delete a share (only from the browser that created it) |
| `/?a=settings` | Show current limits and PHP upload settings |

## Compatibility

| OS / Device | Version | Supported |
|---|---|---|
| Linux server (Debian, Ubuntu, Proxmox LXC, Raspberry Pi OS) | PHP 8.0+ | ✅ |
| Apache / Nginx / Caddy + PHP-FPM | any recent | ✅ |
| Shared PHP hosting (FTP) | PHP 8.0+ | ✅ |
| Windows / macOS server | PHP 8.0+ | ⚠️ works, but file permissions are not enforced |
| PHP | < 8.0 | ❌ |
| Chrome, Edge, Firefox (desktop and Android) | recent | ✅ |
| Safari (macOS, iOS / iPadOS) | 15+ | ✅ |
| Any browser over plain HTTP | — | ⚠️ text copy works, image copy needs HTTPS |
| Browser with JavaScript disabled | — | ⚠️ forms work, no QR code or copy buttons |

## License

MIT, see [LICENSE](LICENSE). Bundled: `qrcode.js` (MIT, Kazuhiko Arase) and the fonts in `fonts/` (SIL OFL 1.1, see `fonts/LICENSES-OFL.txt`).
