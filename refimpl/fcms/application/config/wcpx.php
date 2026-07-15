<?php defined('BASEPATH') OR exit('No direct script access allowed');

/*
| -------------------------------------------------------------------------
| WCPX module configuration
| -------------------------------------------------------------------------
| Do NOT commit real Stripe secrets. Use environment variables for anything
| sensitive (see below) and only stash real values in your local overrides.
*/

// -- Worldserver mod endpoint (loopback in production) -------------------
$config['wcpx_mod_endpoint']     = getenv('WCPX_MOD_URL') ?: 'http://127.0.0.1:7879/wcpx/v1';
$config['wcpx_mod_bearer_token'] = getenv('WCPX_MOD_TOKEN') ?: 'CHANGE-ME';
$config['wcpx_mod_timeout_sec']  = 30;

// -- Pricing (EUR) --------------------------------------------------------
$config['wcpx_import_price_eur'] = 25;
$config['wcpx_extra_export_price_eur'] = 5;   // beyond the free monthly export

// -- Stripe --------------------------------------------------------------
$config['wcpx_stripe_public']    = getenv('STRIPE_PUBLIC') ?: '';
$config['wcpx_stripe_secret']    = getenv('STRIPE_SECRET') ?: '';
$config['wcpx_stripe_webhook_secret'] = getenv('STRIPE_WEBHOOK_SECRET') ?: '';
$config['wcpx_stripe_mode']      = getenv('STRIPE_MODE') ?: 'test';   // 'test' | 'live'

// -- Access ----------------------------------------------------------------
// FCMS user role IDs that can access the admin pending-pubkey panel.
$config['wcpx_admin_role_ids']   = [1];   // 1 = super-admin in stock FCMS

// -- At-rest encryption of pending passphrases ----------------------------
// Server-wide secret used to encrypt player passphrases while the intent is
// pending payment. MUST be at least 32 chars. Generate with:
//   openssl rand -hex 32
$config['wcpx_at_rest_secret']   = getenv('WCPX_AT_REST_SECRET') ?: '';
