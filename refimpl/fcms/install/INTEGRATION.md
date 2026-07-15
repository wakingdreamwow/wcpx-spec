# WCPX FCMS module — full integration checklist

The module ships **backend flows** (upload, preview, PayPal, import,
export). Making them discoverable requires a bit of site-level plumbing
that FCMS's `Admin → Modules → Upload` flow normally handles for you.

If you installed via the admin uploader you can skip this file. If you
copied the module directly into `/application/modules/wcpx/` (rsync,
docker cp, git clone in place), work through the four steps below.

## 1. Schema
```bash
mysql <fcms_db> < install/install.sql
```

## 2. UCP + Top-nav menus + ACL bootstrap
```bash
mysql <fcms_db> < install/post_install.sql
```
Then bust the FCMS cache so the new menu rows + permissions load:
```bash
docker exec fusioncms rm -rf /var/www/html/writable/cache/data \
                             /var/www/html/writable/cache/templates
```

## 3. Marketing / info page (recommended)
Create a static page at `/page/portability` from the admin panel. A
starter body is in `INTEGRATION_marketing.html` next to this file.
Include the two CTA buttons that link to `/wcpx/import` and
`/wcpx/export`.

## 4. Theme polish (only if you use the stock `default` theme)
The stock theme's header dropdown uses a translucent glassmorphism
panel that becomes unreadable over bright background images. Add this
to `application/themes/default/assets/css/custom.css`:

```css
.header .navbar .navbar-nav .dropdown .dropdown-menu::before {
    background-color: rgba(6, 12, 22, 0.94);
    -webkit-backdrop-filter: blur(6px);
    backdrop-filter: blur(6px);
}
.header .navbar .navbar-nav .dropdown .dropdown-menu li .dropdown-item {
    color: #e6e6e6;
    text-shadow: 0 1px 2px rgba(0,0,0,0.9);
}
```

## Payment provider
This reference module reuses the PayPal REST credentials configured in
`application/modules/donate/config/paypal.php`
(`paypal_userid`, `paypal_secretpass`, `paypal_mode`). No separate
credentials needed. If your server doesn't have the donate module set
up, either install it or rewrite `Wcpx_paypal.php` to read PayPal creds
from somewhere else (e.g. this module's own `config/wcpx.php`).

## Environment
`config/wcpx.php` reads two required env vars from the FCMS container:
- `WCPX_MOD_URL` — the worldserver mod's HTTP API base
  (e.g. `http://127.0.0.1:7879/wcpx/v1`). Never expose this to the
  public internet.
- `WCPX_MOD_TOKEN` — bearer token that the FCMS container sends to the
  mod. Must match `Http.BearerToken` in the mod's config.
- `WCPX_AT_REST_SECRET` — 32+ char random hex for encrypting pending
  passphrases (`openssl rand -hex 32`).

## Verification
After all four steps and a cache bust:
1. Log in on the site. UCP sidebar should show *Character portability*
   + *Character export (.wcpx)*.
2. Top nav should show *Character portability* linking to
   `/page/portability`.
3. Marketing page's two CTA buttons should load `/wcpx/import` and
   `/wcpx/export` respectively.
4. `/wcpx/export` should list your test account's characters. Filling
   in a passphrase and clicking Download should return a `.wcpx` blob.
