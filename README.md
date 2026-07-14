# WCPX — WoW Character Portability eXchange

An interoperable file format for moving World of Warcraft characters between
private servers. Cross-core, cross-emulator, decentralized by design.

## Why

Private WoW servers close. Sometimes the closure is announced; often it
isn't. When a server disappears, every player loses years of investment —
levels, achievements, unlocked mounts, reputation grinds, professions —
because no portable export format existed.

WCPX fixes that. A player can request a `.wcpx` file from any server that
implements the export side, and hand it to any server that implements the
import side. The file works forever, offline, without any central service.

## Design principles

- **Decentralized.** No registrar. No online service required. No single
  point of failure. Each participating server acts independently.
- **Cryptographically anchored.** Every file is signed with Ed25519 by the
  source server so importers can verify authenticity without contacting the
  source.
- **Encrypted.** The character payload is AES-256-GCM encrypted with a
  key derived from a player-chosen passphrase (Argon2id), so files can
  travel safely over untrusted channels (Discord, forums, email).
- **Server-sovereign.** Every implementing server decides which sources it
  trusts and what it charges (if anything).
- **Items excluded on purpose.** Only character progression is portable —
  levels, talents, spells/mounts, achievements, reputation, skills, titles.
  Items, gold, and bag contents are OUT OF SCOPE to protect target-server
  economies.

## What's in this repo

- [`SPEC.md`](SPEC.md) — the formal WCPX-1.0 specification
- [`TRUST-MODEL.md`](TRUST-MODEL.md) — the threat model and trust-mode
  guidance for implementers *(WIP)*
- [`LICENSE`](LICENSE) — MIT

## Reference implementation

The reference AzerothCore module lives at:

  https://github.com/wakingdreamwow/mod-character-portability

Implementations for other emulators (TrinityCore, cMaNGOS, CypherCore, etc.)
are welcomed — please open a PR here to link your implementation.

## Status

**Draft.** The wire format is settled; the reference AC-Mod is under
active development. First stable release targeted for Q3 2026.

## Contributing

- Spec issues / clarifications: file an issue in this repo
- Implementation questions: file an issue in the ref-impl repo
- Adding your emulator: PR to this repo linking your implementation

## Trademark note

"World of Warcraft" is a trademark of Blizzard Entertainment. WCPX is an
independent community specification for private-server interoperability and
is not affiliated with, endorsed by, or connected to Blizzard.
