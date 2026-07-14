# WCPX Trust Model

This document describes the threat model behind WCPX-1.0 and gives
implementation guidance for the three trust modes defined in `SPEC.md §7.2`.

## Adversaries

WCPX defends against three classes of adversary:

1. **The forger.** A player (or a hostile server) crafts a fake .wcpx file
   claiming to be a level-80 character with full mount collection from a
   defunct server. Defense: **Ed25519 signature** from a source key the
   target trusts. Without a trusted signature, the file is rejected before
   its payload is even decrypted.

2. **The replayer.** A player who legitimately imported into Server A tries
   to also import the same file into Server B (or import the same file
   twice into Server A). Defense: **`(file_id, source.pubkey)` consumed-set**
   per target server. Same file → same server = rejected; same file → new
   server = accepted (this is intentional; see below).

3. **The eavesdropper.** A .wcpx file leaks through Discord, a forum, or
   a compromised inbox. Defense: **AES-256-GCM payload encryption** with
   Argon2id passphrase derivation. Without the player's passphrase, the
   file is opaque even if intercepted.

## What WCPX does NOT defend against

- **Global character uniqueness.** By design, the same player can import
  their character to multiple servers. This is a feature: the point is
  portability, not exclusivity. If a target wants unique-import semantics,
  they must trade with a peer target out of band.

- **Malicious source-server operators.** A server that has your character
  data in its DB has full control over what it exports. Nothing in WCPX
  prevents a source admin from doctoring a payload before signing it. Trust
  the source server, or don't accept the file.

- **Passphrase theft.** If the player's passphrase is compromised (keylogger,
  screen-share, phishing), the file can be decrypted by others. Standard
  best-practice: use a unique, strong passphrase per file; treat the .wcpx
  and the passphrase as separately-transported secrets when possible.

- **Legal / ToS issues.** Whether a given character transfer is permitted
  by the source or target server's ToS is out of scope for the spec.

## Trust modes for importers

The spec defines three modes; implementers SHOULD support at least
`whitelist` and `tofu`.

### whitelist

The admin configures a fixed list of trusted source public keys. Only files
signed by keys in that list are accepted.

- **Strongest.** Zero automation risk.
- **Highest ops cost.** Admin must manually add each new source.
- **Recommended default** for public/production servers where import is a
  paid service (staff already reviews payments; adding a pubkey is a
  parallel small task).

### tofu (trust on first use)

A file signed by a not-yet-seen public key is queued for admin approval.
Once approved, subsequent files from the same key are auto-accepted.

- **Good ergonomics + auditability.** Admin sees each new source once,
  can accept or reject with full context (source server name, contact URL
  from the file header).
- **Assumes admin does actual due diligence** on first-time approvals.
- **Recommended default** for smaller or private-community servers.

### open

Any valid signature is accepted regardless of source. Effectively bypasses
trust-set enforcement.

- **NOT for production.**
- Useful for CI, testing, and closed dev environments.
- Explicit config flag required to enable (e.g., `Trust.Mode = open`).

## Passphrase guidance for players

Players should be told, at export time:

- Choose a passphrase you'll remember or store safely (password manager).
- The passphrase is required to import the file **anywhere**, including
  back on the source server.
- If you lose the passphrase, the file is unrecoverable — even the source
  server admin cannot decrypt it (the key never leaves the player's hands).

## Passphrase guidance for admins

Server-issued .wcpx files SHOULD NOT contain admin-known passphrases.
Design the export flow so that the passphrase is entered by the player and
never persisted or logged by the server. This ensures the source-server
admin cannot decrypt files they issued (except for their own characters,
if the admin is also a player).

## Key management

Source servers hold an Ed25519 keypair. Rotation guidance:

- Generate the keypair once, store the private key with the same care as
  DB credentials.
- **Rotation is a breaking event for downstream targets.** If you rotate,
  existing files signed by the old key remain valid (targets still trust
  the old pubkey unless removed), but new files use the new pubkey and
  must be trust-approved separately at each target.
- Compromise response: revoke by asking downstream targets to remove the
  key from their trust lists. There is no online revocation registry (by
  design). Communicate out of band.

## Cost model considerations

The spec is silent on pricing. In practice:

- Source servers commonly gate export behind rate limits (e.g., one free
  export per account per 30 days, additional exports paid) to disincentivize
  bulk data extraction.
- Target servers commonly charge for import to cover verification effort
  and disincentivize casual duplicate imports. Realistic price points
  observed at launch time (2026): €5–€50 per import.
- Neither is required by the spec. A charity-model server can offer both
  operations free.
