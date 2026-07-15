# WCPX — WoW Character Portability eXchange

An interoperable file format for moving World of Warcraft characters
between private servers. Cross-core, cross-emulator, decentralized by
design.

## Why

Private WoW servers close. Sometimes the closure is announced; often it
isn't. When a server disappears, every player loses years of investment
— levels, achievements, unlocked mounts, reputation grinds, professions
— because no portable export format existed.

WCPX fixes that. A player requests a `.wcpx` file from any server that
implements the export side, and hands it to any server that implements
the import side. The file works forever, offline, without any central
service.

## Status

**Live in production on Wakingdream since 2026-07-15.** First
real-world round-trip (Soggy → export → import to test account)
completed cleanly. Level 80, 222 spells (all mounts), 17 achievements,
25 talents, 105 reputations, 14 skills all portable.

Spec is at v1.0 (draft). Reference AzerothCore module is stable enough
for other server operators to adopt.

## Design principles

- **Decentralized.** No registrar. No online service required. No
  single point of failure. Each participating server acts independently.
- **Cryptographically anchored.** Every file is signed with Ed25519 by
  the source server so importers can verify authenticity without
  contacting the source.
- **Encrypted.** The character payload is AES-256-GCM encrypted with a
  key derived from a player-chosen passphrase (Argon2id), so files can
  travel safely over untrusted channels (Discord, forums, email).
- **Server-sovereign.** Every implementing server decides which sources
  it trusts and what it charges (if anything).
- **Items excluded on purpose.** Only character progression is portable
  — levels, talents, spells/mounts, achievements, reputation, skills,
  titles. Items, gold, and bag contents are OUT OF SCOPE to protect
  target-server economies.

## Compatibility matrix

| Emulator                     | Status         | Effort to port | Notes                                              |
| ---------------------------- | -------------- | -------------- | -------------------------------------------------- |
| **AzerothCore** (3.3.5a)     | ✅ Reference    | -              | Live on Wakingdream. See mod-character-portability |
| **TrinityCore 3.3.5-branch** | 🟡 Preview port | ~1-2 h         | Mechanical pre-port at [`mod-character-portability-tc335`](https://github.com/wakingdreamwow/wakingdreammodules/tree/main/mod-character-portability-tc335); CI compile-checked against TC HEAD. Detail: [PORTING-TC335.md](PORTING-TC335.md) |
| **cMaNGOS-wotlk**            | 🟡 Port ready | ~4-8 h         | Concrete patch-by-patch guide: [PORTING-cMaNGOS.md](PORTING-cMaNGOS.md); no pre-port (delta too big) |
| **CypherCore-wotlk** (C#)    | 🟡 Rewrite    | ~8-16 h        | C#, not C++ — new impl needed, spec is stable      |
| **AC/TC forks**              | ✅ Drop-in     | 0-1 h          | Usually just recompile. Only diff if schema modified |
| **Cross-expansion imports**  | ✅ Auto-clamp  | -              | Cata→WotLK etc. clamps level, drops unknown spells |

## Cross-expansion behavior

- **Level clamping:** if the source char is level 85 (Cata) and target
  is level 80 (WotLK), level clamps to target cap, XP resets to 0.
  Config `Import.RejectOverLevel = 1` overrides to reject instead.
- **Unknown spells:** silently dropped (target doesn't have that DBC
  entry). All mounts that exist on the target come through.
- **Unknown achievements:** silently dropped.
- **Class not on target:** import rejected (e.g., DK on vanilla, Monk
  on WotLK). See SPEC.md §7.4 for full reconciliation rules.

## Contents of this repo

- [`SPEC.md`](SPEC.md) — the formal WCPX-1.0 specification
- [`PORTING.md`](PORTING.md) — porting guide for other emulators
- [`TRUST-MODEL.md`](TRUST-MODEL.md) — threat model + trust-mode guidance
- [`refimpl/`](refimpl/wcpx.py) — Python reference codec (10 unit tests, all pass)
- [`refimpl/fcms/`](refimpl/fcms/) — reference FusionCMS 9.5 integration module
  (upload → preview → Stripe → import flow, live on Wakingdream)
- [`LICENSE`](LICENSE) — MIT

## Adopting on your own server

1. **Read [`SPEC.md`](SPEC.md).** It's ~350 lines; you'll skim it in 15 min.
2. **Read [`PORTING.md`](PORTING.md)** for your emulator's specifics.
3. **Clone the reference implementation:**
   `https://github.com/wakingdreamwow/wakingdreammodules/tree/main/mod-character-portability`
4. **AC users:** drop the mod folder into `modules/`, install
   `libargon2-dev` on your build host, rebuild worldserver. Full
   step-by-step in the mod's README.
5. **Other cores:** use the reference impl as a C++ template, port the
   ~400 LoC of emulator-specific code (~800 LoC of crypto+codec is
   portable verbatim).
6. **Test with the Python roundtrip** in `refimpl/` to prove your
   implementation reads/writes the spec correctly.
7. **Add your server's public key** to the trust list of any server
   you want to accept files from (and ask others to add yours).

## Reference implementation

- **AzerothCore module (C++):** [`wakingdreamwow/wakingdreammodules/mod-character-portability`](https://github.com/wakingdreamwow/wakingdreammodules/tree/main/mod-character-portability)
- **Spec + Python codec:** this repo

## Contributing

- Spec issues / clarifications: file an issue in this repo
- Implementation questions: file an issue against the AC mod
- Adding your emulator implementation: PR to this repo, add a link
  under "Implementations" (below)

## Implementations

*Add your server's WCPX implementation here via PR.*

- **AzerothCore reference** (mainline) — [wakingdreammodules/mod-character-portability](https://github.com/wakingdreamwow/wakingdreammodules/tree/main/mod-character-portability)

## Trademark note

"World of Warcraft" is a trademark of Blizzard Entertainment. WCPX is
an independent community specification for private-server
interoperability and is not affiliated with, endorsed by, or connected
to Blizzard.
