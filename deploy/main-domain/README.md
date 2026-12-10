# Main domain (example.com)

Upload both files in this folder to `public_html/` (the main domain's root):

- `.htaccess`: requests to example.com and www.example.com get a 404 with `noindex`
  headers. Subdomains (watchtower., invoices., ...) are left alone, even though their
  folders sit inside `public_html/`.
- `robots.txt`: tells every crawler there is nothing to read.

Next to these two files, `public_html/` holds only the subdomain folders (`watchtower/`, `invoices/`).
Keep `.env` and backups out of `public_html/` entirely: they go in
`/home/USER/watchtower-private/` (see the main README).
