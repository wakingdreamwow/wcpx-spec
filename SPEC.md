# WCPX-1.0 — WoW Character Portability eXchange

**Status:** Draft
**Version:** 1.0.0
**Editor:** Wakingdream Server Team
**License:** MIT (see LICENSE)

## 1. Purpose

WCPX defines an interoperable file format for exporting World of Warcraft
character state from one private server (or emulator core) and importing it
into another. The primary use case is preserving player investment when a
server shuts down.

WCPX is **decentralized by design**: no central registry, no authoritative
service, no single point of failure. Any server implementing this spec can
issue exports; any server implementing this spec can accept imports. Every
implementation decides independently which source servers it trusts and what
price (if any) it charges for the operation.

## 2. Non-Goals

- **Items, gold, bags, bank contents are OUT OF SCOPE.** Portable items would
  destabilize server economies. A character arrives "naked" and re-gears on
  the target server.
- **No cross-realm identity.** WCPX does not assign global IDs. A character
  imported into Server B is a new character with no residual link to Server A.
- **No mandatory infrastructure.** The spec MUST NOT require any online
  service to function. A WCPX file MUST remain importable even if the source
  server is offline forever.

## 3. Scope of Portable Data

An export file carries:

- **Identity:** character name (subject to target-server rename policy), race,
  gender, class, faction
- **Progress:** level, experience within level, played time
- **Talents:** all learned talents (spec + point allocation, active spec index)
- **Spells & abilities:** the full learned-spells set (from which mounts,
  professions-known, and class abilities are derived — see 3.1)
- **Achievements:** completed achievement IDs with completion timestamps
- **Reputation:** faction standings (all factions the character has any
  standing with)
- **Skills:** primary + secondary professions with current/max values, all
  weapon skills, secondary skills (First Aid, Fishing, Cooking, Riding)
- **Titles:** all earned titles
- **Cosmetic:** hair style/color, skin, face, facial hair, tattoos (for
  cross-race safety, only fields valid for the exported race+gender combo)
- **Bindings / metadata:** home location (hearthstone bind), last logout
  location (map/zone/coords for spawn-in convenience; target may override)

3.1 **Mounts.** In 3.3.5a, mounts are learned spells. Exporting the spell set
  automatically carries all mount knowledge. Server-custom mounts (not in the
  target server's spell DB) will be silently dropped by the importer per §7.4.

  **Cross-expansion note:** From Cataclysm 4.0 onwards, Blizzard moved mounts
  out of the `character_spell` table into a dedicated Mount Journal, and from
  Mists of Pandaria 5.0 mounts became account-shared (no per-character
  representation at all). WCPX-1.0 targets 3.3.5a and represents mounts
  exclusively via spells; imports from a Cata+ server whose journal-only
  mounts have no matching spell will silently lose those entries. This gap
  is acknowledged and tracked as a WCPX-1.1 roadmap item — see §14.

## 4. File Format

A WCPX file is a **single-file binary container** with extension `.wcpx`.

```
+------------------------------------------------------------+
| MAGIC        = "WCPX"                    (4 bytes)         |
| VERSION      = 0x0001                    (2 bytes, u16 BE) |
| FLAGS        = 0x00                      (1 byte)          |
| HEADER_LEN   = N                         (2 bytes, u16 BE) |
| HEADER_JSON  = <canonical JSON, N bytes>                   |
| PAYLOAD_LEN  = M                         (4 bytes, u32 BE) |
| PAYLOAD_CT   = AES-256-GCM ciphertext    (M bytes)         |
| PAYLOAD_TAG  = GCM auth tag              (16 bytes)        |
+------------------------------------------------------------+
```

- `MAGIC` identifies the format.
- `VERSION` is the wire-format version (this doc = 1).
- `FLAGS` is reserved for future extension; MUST be 0x00 in v1.
- `HEADER_JSON` is a UTF-8 canonical JSON object (§5).
- `PAYLOAD_CT` is the AES-256-GCM ciphertext of the character-state JSON (§6).
- `PAYLOAD_TAG` is the 16-byte authentication tag.

Total files SHOULD stay under 1 MiB for realistic characters.

## 5. Header

The header is a UTF-8-encoded canonical JSON object with the following fields:

```json
{
  "wcpx": "1.0",
  "file_id": "<UUIDv4 as 36-char hyphenated string>",
  "issued_at": "<ISO-8601 UTC timestamp with Z suffix>",
  "source": {
    "name": "<free-form server name, e.g. \"Wakingdream\">",
    "core": "<AzerothCore | TrinityCore | cMaNGOS | CypherCore | Other>",
    "core_version": "<free-form version, e.g. \"master@2026-07-01\">",
    "expansion": "<vanilla | tbc | wotlk | cata | ...>",
    "pubkey": "<Ed25519 public key, base64 (32 bytes → 44 chars)>",
    "contact": "<optional URL or email for provenance verification>"
  },
  "encryption": {
    "algo": "AES-256-GCM",
    "kdf": "argon2id",
    "kdf_salt": "<base64, 16 bytes>",
    "kdf_time_cost": 3,
    "kdf_memory_cost": 65536,
    "kdf_parallelism": 4,
    "iv": "<base64, 12 bytes GCM IV>"
  },
  "signature": {
    "algo": "Ed25519",
    "value": "<base64, 64 bytes>"
  }
}
```

### 5.1 file_id

A UUIDv4 uniquely identifying this export file. Target servers use this to
enforce single-import per file per server (§7.3). A given source server MUST
NOT reuse a file_id across different exports.

### 5.2 signature

The signature is computed over the concatenation:

```
sig_input = "wcpx-v1\n" || header_without_signature || "\n" || payload_ct || payload_tag
```

where `header_without_signature` is the canonical JSON serialization of the
header object with the `signature` key omitted entirely (not present as null).

Signing algorithm: **Ed25519** over the raw byte string above.

The Ed25519 public key is embedded in the header (`source.pubkey`) so that the
file is fully self-contained: no online lookup is required to verify.

### 5.3 encryption

The payload is encrypted with **AES-256-GCM**. The key is derived from a
user-provided passphrase via **Argon2id** with the parameters in the header
(defaults: t=3, m=64 MiB, p=4). Salt is 16 random bytes per file.

The IV is 12 random bytes per file. IV reuse under the same key is forbidden
(each file uses a fresh random IV; passphrase re-derivation is per-file due
to per-file salt).

**Why encrypted:** A .wcpx file may sit on Discord, forums, or Dropbox for
months between issuance and import. Encryption ensures that only the
passphrase-holder (the player) can extract the character data. This makes
the file safe to share over untrusted channels.

## 6. Payload

The payload (post-decryption) is UTF-8 canonical JSON with the following
top-level fields:

```json
{
  "wcpx_payload": "1.0",
  "character": { ... },
  "talents": [ ... ],
  "spells": [ ... ],
  "achievements": [ ... ],
  "reputation": [ ... ],
  "skills": [ ... ],
  "titles": [ ... ]
}
```

Sub-schemas:

### 6.1 character

```json
{
  "name": "Grumshag",
  "race": 2,
  "class": 1,
  "gender": 0,
  "level": 80,
  "xp": 3421,
  "played_total_seconds": 512345,
  "played_level_seconds": 8210,
  "faction": "horde",
  "cosmetic": {
    "skin": 5,
    "face": 3,
    "hair_style": 1,
    "hair_color": 4,
    "facial_hair": 2
  },
  "bind": {
    "map": 1,
    "zone": 1637,
    "x": 1633.75,
    "y": -4439.11,
    "z": 15.43,
    "o": 3.14
  }
}
```

`race`, `class`, `gender` follow WoW 3.3.5a numeric IDs (see wowdev.wiki). The
importer MUST reject or offer to substitute a character if the source and
target expansion levels are incompatible (e.g., DK class ID 6 into vanilla).

### 6.2 talents

Array of `{ "spell_id": <int>, "spec": <0|1> }`. Server determines active-spec
via a separate `active_spec: <0|1>` sibling field on the payload root.

Note on ranks: in 3.3.5a, each rank of a talent has a distinct spell ID
(e.g. Improved Nature's Grasp rank 1 = 16836, rank 2 = 16972, etc.). The
rank is therefore implicit in `spell_id`. An optional `"current_rank": <int>`
MAY be included for readability but MUST be ignored by importers that
already resolve ranks from spell IDs.

If a talent is learned in **both** specs, emit two entries (one per spec)
with the same `spell_id`.

### 6.3 spells

Array of learned spell IDs: `[ 133, 168, 5504, ... ]`. Mounts, profession
recipes, and class abilities are all here. The importer looks up each ID in
its own spell DB and silently drops unknowns (target server may not have
custom or expansion-mismatched spells).

### 6.4 achievements

Array of `{ "id": <int>, "date": "<ISO-8601 UTC>" }`. Missing dates are
tolerated (some emulators don't store this precisely) — importer defaults
to `issued_at` when absent.

### 6.5 reputation

Array of `{ "faction_id": <int>, "standing": <int>, "flags": <int> }`.

### 6.6 skills

Array of `{ "skill_id": <int>, "value": <int>, "max": <int> }`. Covers
primary + secondary professions, weapon skills, riding, cooking, first aid,
etc.

### 6.7 titles

Array of title IDs (integer, matching CharTitles.dbc).

### 6.8 equipment (OPTIONAL)

Array of `{ "slot": <int>, "item_id": <int> }` for the character's equipped
gear at export time. Slot indices follow WoW 3.3.5a's equipment enum
(0 = head, 1 = neck, ..., 18 = ranged).

**Explicit scope:**
- Only currently-equipped items are portable (slots 0 through 18).
- Bags, bank, void storage, mailed items, and inventory are OUT OF SCOPE.
- **Enchants, gems, random suffixes, random property IDs, socket colors,
  and current durability are NOT included.** The imported character
  arrives wearing base-stat items only.

Rationale: this gives the imported character a recognizable look and
level-appropriate stat baseline without the multiplicative economic
impact that enchants/gems would carry. The target server can disable
acceptance entirely (per config) if it wants a strictly-nude arrival.

Importers MUST silently drop entries where the target server does not
have the referenced item template. Importers MAY reject an entire
import if they enforce a strict no-equipment policy.

The field is OPTIONAL. Files without it remain fully valid WCPX-1.0.

## 7. Trust and Import Semantics

### 7.1 Signature verification (MUST)

An importer MUST verify the Ed25519 signature before decrypting the payload.
Files with an invalid signature MUST be rejected.

### 7.2 Trust modes

Each importer configures its trust policy. Recommended modes (all
implementations SHOULD support at least "whitelist" and "tofu"):

- **whitelist:** Accept only signatures from a pre-configured list of source
  public keys. Safest; requires admin action to add each new source.
- **tofu** (trust on first use): First-seen public keys are queued for admin
  approval. Subsequent files from the same key are auto-accepted.
- **open:** Accept any valid signature. Recommended only for testing.

### 7.3 File-ID replay protection (MUST)

Each importer MUST maintain a local record of `(file_id, source.pubkey)`
tuples that have been successfully imported. A subsequent import of the same
`(file_id, pubkey)` MUST be rejected as a replay.

This ensures one .wcpx file grants one character per target server.
Different servers may each accept the same file independently — this is
intentional; per-server duplicate prevention is the goal, not global
uniqueness.

### 7.4 Data reconciliation

The importer applies the payload data to a newly created character row
(never to an existing character). Cross-expansion or cross-core mismatches
are resolved as follows:

- Unknown spell IDs: silently dropped.
- Unknown achievement IDs: silently dropped.
- Unknown reputation faction IDs: silently dropped.
- Unknown skill IDs: silently dropped.
- Level higher than the target server's cap: clamped to cap, XP zeroed.
- Class not valid on target's expansion: import rejected (importer MAY offer
  a class-migration UI as an extension).
- Cosmetic fields invalid for target race+gender: reset to defaults.

### 7.5 Freshness

There is no expiry. A .wcpx file remains valid forever. Servers MAY choose
to reject files older than a configurable age, but this is not part of the
spec.

## 8. Canonical JSON

For both the header (§5) and the payload (§6), canonical JSON means:

- UTF-8 encoding, no BOM
- Object keys sorted lexicographically (byte-wise) at every nesting level
- No insignificant whitespace (no spaces after `:` or `,`; no leading/trailing
  whitespace)
- Numbers in shortest decimal form (no trailing zeros, no exponent unless
  necessary for representability)
- Strings use `"` quotes with `\"`, `\\`, `\n`, `\t`, `\r` escapes and `\uXXXX`
  for all other C0/C1 controls

This ensures signatures are reproducible across implementations.

## 9. Compliance

An implementation is **WCPX-1.0 compliant** if it:

- Reads and writes files matching the format in §4
- Verifies signatures per §5.2
- Enforces file-ID replay protection per §7.3
- Handles the reconciliation rules in §7.4
- Successfully decrypts a `.wcpx` file produced by the Python reference
  implementation at `refimpl/`, and vice versa (interop check)

Implementations MAY export a superset of §6 fields (e.g., server-custom
data) provided that unknown top-level keys are silently ignored by
compliant importers.

Emulator-specific porting notes are in `PORTING.md`.

## 10. Versioning

Future versions of WCPX will bump `wcpx` in the header (`"2.0"`, etc.). A
v1.0 importer encountering a `wcpx >= 2.0` file MUST reject cleanly with a
message asking the user to upgrade the importer.

## 11. Reference Implementation

The Wakingdream project maintains a reference AzerothCore module at:

  https://github.com/wakingdreamwow/mod-character-portability

A Python reference codec at `refimpl/` in the spec repo serves as an
interoperability check for other implementations.

Contributions for TrinityCore, cMaNGOS, and other emulators are welcome —
see `PORTING.md` for the porting roadmap.

## 12. Integration API (OPTIONAL)

WCPX-1.0 defines an optional HTTP interface that implementations MAY expose
so that frontend CMSes (FusionCMS, NyzulCMS, Ac-Web, TrinityCore-WebCMS,
custom PHP, etc.) can trigger exports and imports over a stable contract.

Implementations MAY choose not to expose HTTP at all, and instead offer
only in-game GM commands + a documented library interface. However,
implementations that DO expose an HTTP interface for CMS integration
SHOULD conform to this contract so that portable CMS modules can work
against them.

### 12.1 Transport

- Bind to loopback (`127.0.0.1`) or the private network only. **Never expose
  this API to the public internet.** The CMS runs on the same host or an
  adjacent host on a trusted network.
- HTTPS is optional on loopback; recommended on any non-loopback bind.
- Port is configurable; the reference AC implementation defaults to `7879`
  (adjacent to the AC SOAP port 7878, easy to remember).

### 12.2 Authentication

All requests MUST carry a shared-secret bearer token:

```
Authorization: Bearer <token>
```

The token is set in the mod configuration and shared with the CMS through
whatever mechanism the operator chooses (env var, config file, etc.).
Requests missing or with an incorrect token MUST return `401 Unauthorized`.

Failed auth attempts SHOULD be rate-limited to disincentivize token brute
force.

### 12.3 URL layout

All endpoints live under the `/wcpx/v1/` prefix. Future major versions
of the API will use `/wcpx/v2/` etc. so that a CMS can support multiple
versions in parallel.

### 12.4 Endpoint: GET /wcpx/v1/status

Health check. Returns implementation metadata.

**Response 200:**

```json
{
  "wcpx": "1.0",
  "server_name": "Wakingdream",
  "server_core": "AzerothCore",
  "core_version": "master@2026-07-01",
  "pubkey": "<base64 Ed25519 pubkey>",
  "features": {
    "export": true,
    "import": true,
    "trust_modes": ["whitelist", "tofu"]
  }
}
```

### 12.5a Endpoint: POST /wcpx/v1/preview

Decrypt and inspect a `.wcpx` file WITHOUT creating a character or
consuming the replay ledger. Used by CMS frontends to show a
"here's what will be imported" summary before charging the player.

**Request:** `multipart/form-data`

- `file` (file, required): the `.wcpx` file bytes.
- `passphrase` (string, required): decryption passphrase.

**Response 200:**

```json
{
  "ok": true,
  "file_id": "<uuid>",
  "issued_at": "<ISO-8601>",
  "source_name": "Wakingdream",
  "source_core": "AzerothCore",
  "source_pubkey": "<base64>",
  "source_trusted": true,
  "already_imported": false,
  "character": {
    "name": "Grumshag",
    "race": 2, "class": 1, "gender": 0, "level": 80,
    "faction": "horde"
  },
  "counts": {
    "spells": 222, "achievements": 17, "talents": 25,
    "reputation": 105, "skills": 14, "titles": 0
  },
  "equipment": [
    { "slot": 0, "item_id": 40672, "item_name": "Sanctified Ymirjar Lord's Helmet" },
    ...
  ],
  "warnings": [
    "Exported level 85 exceeds this server's cap of 80; character will be clamped."
  ]
}
```

**Response 400:** wrong passphrase, malformed file, or bad signature.

Preview does NOT enforce the trust list or replay ledger fatally —
instead it surfaces those as fields (`source_trusted`, `already_imported`)
and `warnings`. The CMS can decide whether to allow proceeding to
payment.

### 12.5 Endpoint: POST /wcpx/v1/export

Produce a `.wcpx` file for the given character.

**Request body (JSON):**

```json
{
  "character_id": 12345,
  "passphrase": "correct horse battery staple",
  "bypass_quota": false
}
```

- `character_id` (int, required): character to export. Must belong to an
  account owned by the calling CMS user (CMS enforces this before calling).
- `passphrase` (string, required): used to derive the AES key.
- `bypass_quota` (bool, optional): if true, skips the free-per-month rate
  limit. Reserved for admin/paid contexts.

**Response 200:** the binary `.wcpx` file.

```
Content-Type: application/x.wcpx
Content-Disposition: attachment; filename="grumshag-<file_id>.wcpx"
```

Body: the raw `.wcpx` bytes per §4.

**Response 402 Payment Required:** quota exceeded and `bypass_quota` false.
Body: `{"error": "quota_exceeded", "next_free": "<ISO-8601>"}`

**Response 404:** character not found.

**Response 500:** internal error. Body: `{"error": "<message>"}`.

### 12.6 Endpoint: POST /wcpx/v1/import

Import a `.wcpx` file into an account on this server as a new character.

**Request:** `multipart/form-data`

- `file` (file, required): the `.wcpx` file bytes.
- `passphrase` (string, required): decryption passphrase.
- `target_account_id` (int, required): account to create the character in.
  CMS enforces that the caller owns this account before calling.
- `paid_token` (string, optional): payment token issued by the CMS's
  payment integration (Stripe, PayPal, etc.). Required unless
  `Import.RequireTokenId` is disabled in the mod config.

**Response 200:**

```json
{
  "ok": true,
  "new_character_id": 5301234,
  "character_name": "Grumshag",
  "warnings": [
    "dropped 3 spells not in this server's spell DB",
    "level clamped from 85 to 80"
  ]
}
```

**Response 400:** malformed file, bad signature, wrong passphrase, or
untrusted source. Body: `{"error": "<message>"}`.

**Response 402:** paid_token missing or invalid.

**Response 409 Conflict:** file already imported on this server (replay).

### 12.7 Endpoint: GET /wcpx/v1/trust/pending (admin)

List pending TOFU pubkeys awaiting admin approval. Requires the token to
be flagged as admin-capable in the mod configuration.

**Response 200:**

```json
{
  "pending": [
    {
      "pubkey": "<base64>",
      "source_name": "SomeOtherServer",
      "source_core": "TrinityCore",
      "source_contact": "https://someserver.example",
      "first_seen": "2026-07-13T22:14:00Z",
      "seen_count": 4
    }
  ]
}
```

### 12.8 Endpoint: POST /wcpx/v1/trust/approve (admin)

Approve a pending TOFU pubkey. Adds it to the runtime whitelist and
returns a config-update instruction (persistence is admin-managed).

**Request body (JSON):** `{"pubkey": "<base64>"}`

**Response 200:** `{"ok": true, "persist_hint": "add this pubkey to CharacterPortability.Trust.Whitelist"}`

### 12.9 Rate limits and errors

- All endpoints SHOULD rate-limit per-source-IP and per-token.
- Errors follow the format `{"error": "<machine-readable-code>", "message": "<human-readable>"}`.
- Error codes are stable identifiers CMSes can localize.

### 12.10 Reference CMS integration

The Wakingdream FCMS integration is intended to serve as a reference for
how to wire a CMS to a WCPX-compliant server. Once published, the source
of the FCMS module will be linked from this document.

## 13. Change Log

- 1.0.0 (Draft, 2026-07-14) — Initial specification.
  - 2026-07-14 (edits): added §12 Integration API (OPTIONAL); made talent
    `current_rank` optional per porting feedback; extended source.core
    enumeration to include CypherCore.
  - 2026-07-15 (post-launch edits after first live roundtrip on Wakingdream):
    - §6.8 optional `equipment` field for equipped gear (no enchants/gems).
    - §12.5a `POST /wcpx/v1/preview` endpoint for CMS UX before payment.
    - §3.1 cross-expansion mount clarification pointing at §14 roadmap.

## 14. Roadmap (non-normative)

Items considered for future minor/major versions. Nothing here is committed
— it exists to signal known gaps so implementers can plan.

### 14.1 Cross-expansion mount portability (WCPX-1.1 candidate)

**Problem.** WCPX-1.0 relies on mounts being learned spells in
`character_spell` (Vanilla → WotLK 3.3.5a). From Cataclysm 4.0.1 onwards
mounts moved to a dedicated Mount Journal; from MoP 5.0 they became
account-shared with no per-character spell entry. Files exported from
those servers lose all mounts that don't have a legacy spell representation.

**Proposed extension.** A new OPTIONAL payload field alongside `spells`:

```json
"mounts": [
  { "mount_id": <int>, "mount_name": "<localized name>" }
]
```

`mount_id` = Blizzard's Mount Journal ID (stable across expansions from Cata
onwards). Importers map `mount_id` to a locally-known spell via a static
Mount-Journal-to-3.3.5a-spell lookup table (community-maintained;
initial version would be published alongside WCPX-1.1).

**Compatibility.** WCPX-1.0 importers ignoring unknown top-level keys per
§9 remain fully compliant; WCPX-1.1 importers on a 3.3.5a server can
merge `mounts[]` with `spells[]` before applying.

**Not committed to.** This depends on demand from Cata+ private-server
operators who actually want to bridge into 3.3.5a. Until at least one
such server is running the reference AC-mod with `mounts[]` populated,
the extension stays in roadmap.

### 14.2 Other candidates

- **Account-wide achievements** (Cata+ style) — currently per-character only.
- **Currencies / Emblems / Justice/Valor Points** — arguably economy;
  excluded per §3 rationale but reconsidered for pure-currency imports.
- **Tabard state / Guild reputation trace** — cosmetic and reputation
  fields; low priority.
- **Voidstorage** — Cata+ concept, not applicable to 3.3.5a but flagged for
  cross-expansion completeness.
