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
    "core": "<AzerothCore | TrinityCore | cMaNGOS | Other>",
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

Array of `{ "spell_id": <int>, "current_rank": <int>, "spec": <0|1> }`. Server
determines active-spec via a separate `active_spec: <0|1>` sibling field on
the payload root.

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

Implementations MAY export a superset of §6 fields (e.g., server-custom
data) provided that unknown top-level keys are silently ignored by
compliant importers.

## 10. Versioning

Future versions of WCPX will bump `wcpx` in the header (`"2.0"`, etc.). A
v1.0 importer encountering a `wcpx >= 2.0` file MUST reject cleanly with a
message asking the user to upgrade the importer.

## 11. Reference Implementation

The Wakingdream project maintains a reference AzerothCore module at:

  https://github.com/wakingdreamwow/mod-character-portability

Contributions for TrinityCore, cMaNGOS, and other emulators are welcome.

## 12. Change Log

- 1.0.0 (Draft, 2026-07-14) — Initial specification.
