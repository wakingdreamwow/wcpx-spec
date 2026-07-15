# FCMS module: WCPX

FusionCMS 9.5.x module that wires the [mod-character-portability](https://github.com/wakingdreamwow/wakingdreammodules/tree/main/mod-character-portability)
export/import endpoints to a player-facing web UI, and gates the €25
import fee through Stripe.

**Status: skeleton, not yet deployed.** Files here are ready-to-review;
paste into FCMS `application/modules/wcpx/` after review.

## Wire (v2: preview-first import)

**Export** — one round-trip:
```
Player → FCMS /wcpx/export → mod /wcpx/v1/export → .wcpx bytes → Player
```

**Import** — 4 steps (preview before pay):
```
1. Player uploads .wcpx + passphrase → FCMS /wcpx/import/upload
2. FCMS calls mod /wcpx/v1/preview → summary JSON (name, race, class,
   spells, achievements, equipment names, warnings)
   FCMS persists intent (file + encrypted passphrase, 15 min TTL)
   → shows preview page with "Confirm & Pay" button
3. Player confirms → Stripe Checkout (€25)
4. Stripe webhook + redirect → FCMS calls mod /wcpx/v1/import with
   stored file + decrypted passphrase → shows success page
```

**Never** does FCMS charge before preview. The passphrase never leaves
the server post-preview and is wiped on completion.

## Directory layout

```
application/
├── config/
│   └── wcpx.php                 # bearer token, endpoint URL, Stripe keys
├── controllers/
│   └── wcpx.php                 # public routes: /wcpx/export, /wcpx/import,
│                                #                /wcpx/paid-import-webhook
├── libraries/
│   ├── wcpx_client.php          # HTTP client to worldserver mod API
│   └── wcpx_stripe.php          # Stripe checkout + webhook handling
├── models/
│   └── wcpx_model.php           # payment intents, import audit log
├── language/english/
│   └── wcpx_lang.php            # UI strings (DE variants under language/german/)
└── views/
    ├── export/index.php         # player-facing export form
    ├── import/index.php         # player-facing import form + Stripe checkout
    ├── import/success.php       # post-payment confirmation
    └── admin/pending.php        # admin trust-management (pending pubkeys)

install/
├── manifest.php                 # FCMS module descriptor
└── install.sql                  # payment_intents + audit tables
```

## Configuration required (before deploy)

Edit `application/config/wcpx.php`:

- `mod_endpoint`: e.g. `http://127.0.0.1:7879/wcpx/v1` (loopback to
  worldserver mod HTTP API)
- `mod_bearer_token`: matches the token in `character_portability.conf`
- `stripe_public_key`: from Stripe dashboard (test mode first!)
- `stripe_secret_key`: keep private, never commit
- `stripe_webhook_secret`: for verifying webhook signatures
- `import_price_eur`: 25 (Wakingdream default; per SPEC §12 configurable)
- `admin_role_id`: the FCMS role that can see /admin/wcpx/pending

## Testing checklist

1. Configure mod endpoint + bearer token, verify `/wcpx/v1/status` returns 200
2. Test export path with a test account character
3. Test import with Stripe **test mode**: card 4242 4242 4242 4242 →
   Stripe checkout → webhook fires → mod import succeeds
4. Test import failure paths: wrong passphrase, untrusted source,
   already-imported file
5. Test admin pending-pubkey approval flow (TOFU mode on worldserver)

## Not implemented in this skeleton

- Anti-abuse rate limiting (add IP + account rate limits per endpoint)
- Email confirmation on successful import
- Character search / preview before export
- Multi-currency (only EUR for now)
- Refund flow if mod-side import fails post-payment

Prioritize what to fill in based on launch scope.
