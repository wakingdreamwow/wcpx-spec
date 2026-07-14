# PORTING.md — WCPX to other private-server emulators

This document is a practical map for porting the WCPX reference
implementation (currently AzerothCore) to other 3.3.5a-era emulators:
**TrinityCore 335**, **cMaNGOS-wotlk**, **CypherCore-wotlk**, and any fork
thereof.

## Why porting is (mostly) easy

WCPX is deliberately data-centric. The payload JSON (SPEC §6) maps to
**client-level identifiers**: spell IDs, achievement IDs, faction IDs,
skill IDs, title bit indices, race/class/gender enums. All of these come
from Blizzard's shared 3.3.5a DBC files. Every WotLK emulator uses the same
DBC values.

What differs between emulators is the **database schema** — how those
values are stored in each core's `characters` DB. Porting WCPX means
writing SQL that reads/writes the target emulator's schema; the WCPX
format itself does not change.

The crypto layer, canonical JSON layer, and file format are 100% portable
— no emulator dependencies at all.

## The AC reference implementation as template

Everything in the reference AC mod
(`github.com/wakingdreamwow/wakingdreammodules/tree/main/mod-character-portability`)
divides cleanly into two layers:

- **Portable layer** (~800 LoC, no changes needed):
  - `CharacterPortability_Crypto.cpp` (OpenSSL + libargon2)
  - `CharacterPortability_Codec.cpp` (canonical JSON + binary container)
  - `CharacterPortability.h` (interfaces)
- **Emulator-specific layer** (~400 LoC, this is what a porter rewrites):
  - `CharacterPortability_Config.cpp` (uses sConfigMgr — AC style)
  - `CharacterPortability_Export.cpp` (SQL queries to build payload)
  - `CharacterPortability_Import.cpp` (SQL inserts + Player::Create hook)
  - `CharacterPortability_Commands.cpp` (chat-command registration)

A porter clones the AC repo, keeps the portable files verbatim, and
rewrites the four emulator-specific files against the target emulator's
API and schema.

## Emulator-by-emulator notes

### TrinityCore 335 branch

TrinityCore 335 (the WotLK-branch, not modern retail TC) is the ancestor
of AzerothCore. The port is trivial — often no changes needed beyond the
build system.

**DB schema:** Identical to AC in nearly every field this mod touches
(`characters`, `character_spell`, `character_talent`, `character_achievement`,
`character_reputation`, `character_skills`).

**API surface:** Same `Chat.h`, `ChatCommand.h`, `sObjectMgr`, `sConfigMgr`
namespaces. `DatabaseEnv.h` header exists.

**Build:** Uses CMake `AddCXXSourceFile`; drop-in a `CMakeLists.txt` in
the mod folder.

**Expected porting effort:** 1–2 hours, mostly copy-paste-verify.

### cMaNGOS-wotlk

Older codebase; a bit more work.

**DB schema differences worth watching:**

| WCPX payload | AzerothCore column | cMaNGOS-wotlk column |
| ------------ | ------------------ | -------------------- |
| character.name | `characters.name` | `characters.name` |
| character.race | `characters.race` | `characters.race` |
| character.class | `characters.class` | `characters.class` |
| character.level | `characters.level` | `characters.level` |
| character.xp | `characters.xp` | `characters.xp` |
| played total | `characters.totaltime` | `characters.totaltime` |
| played level | `characters.leveltime` | `characters.leveltime` |
| bind location | `characters.bindpoint_map/zone/x/y/z` | `character_homebind.map/zone/x/y/z` (separate table) |
| titles | `characters.knownTitles` (space-separated words) | `characters.knownTitles` (same format) |
| talents | `character_talent (guid, spell, specMask)` | `character_talent (guid, spell, current_rank, spec)` |
| spells | `character_spell (guid, spell, specMask, disabled)` | `character_spell (guid, spell, active, disabled)` |
| achievements | `character_achievement (guid, achievement, date)` | `character_achievement (guid, achievement, date)` |
| reputation | `character_reputation (guid, faction, standing, flags)` | `character_reputation (guid, faction, standing, flags)` |
| skills | `character_skills (guid, skill, value, max)` | `character_skills (guid, skill, value, max)` |

Key deltas for cMaNGOS:
- **Homebind is a separate table** (`character_homebind`), not columns on
  `characters`. Exporter reads that; importer writes that.
- **Talents store `current_rank` and `spec` explicitly** rather than a
  bit-mask. Map WCPX `talents[].spec` (0 or 1) directly. WCPX
  `current_rank` maps to the column of the same name.
- **`character_spell` uses `active`** instead of `specMask`. Set `active=1`
  for imports.

**API surface:** cMaNGOS namespaces are different (`WorldSession`,
`PlayerbotAI` etc.). Chat-command registration uses a different macro
(look at existing cMaNGOS mods).

**Config file loading:** cMaNGOS has its own config manager; may need
`sConfig.GetStringDefault(...)` style calls instead of `sConfigMgr`.

**Expected porting effort:** 4–8 hours.

### CypherCore-wotlk (C# port)

This is the odd one out. CypherCore is a C# rewrite that shares client-DBC
data but is on the .NET runtime. A port here is a **language port**, not
just a schema port.

**Approach:** Write a new C# implementation from scratch that reads/writes
the same WCPX file format. All the crypto is available in .NET's
`System.Security.Cryptography` namespace (Ed25519 requires .NET 6+; use
BouncyCastle for older). JSON canonicalization via System.Text.Json with a
custom key-sorting resolver.

**Expected porting effort:** 8–16 hours (from scratch, not translation).

### Other forks

**AC forks (Sunwell, TrinityCore rev X, etc.):** if it's a fork of
AC/TC-335, treat it as AC. Only schema deviations matter.

**Vanilla / TBC cMaNGOS branches:** WCPX-1.0 is defined for WotLK (level cap
80, TalentGroup=2). If you're porting to a 1.12 or 2.4.3 server, either:
  - (a) reject imports where `character.class == 6` (DK) or level > cap.
      Level clamps automatically per SPEC §7.4.
  - (b) fork the spec as WCPX-VANILLA-1.0 with expansion tag `vanilla` to
      signal that only TBC-and-earlier-safe fields are meaningful.

## Non-DB things to reproduce

**Chat command registration.** Each emulator has its own command macro.
See the target's existing mods for the pattern.

**Config loader.** AC uses `sConfigMgr->GetOption<T>(...)`. TC-335 identical.
cMaNGOS uses `sConfig.GetStringDefault(...)`.

**Logging.** AC uses `LOG_INFO(cat, "fmt {}", ...)`. cMaNGOS uses
`sLog.outInfo("fmt %s", ...)`. Adjust the crypto/codec `LOG_ERROR` calls
accordingly (or provide a shim as the reference impl's `test/stubs/Log.h`
does).

**Player creation pipeline.** The reference impl's `ApplyPayload` writes
a bare `characters` row for brevity — production-quality integration
should route through the target emulator's canonical player-create path
(`Player::Create` + `PlayerCreateInfo` on AC/TC; equivalent on cMaNGOS).
This ensures derived fields (starting money, action buttons, starting
zone, initial glyph slots, etc.) match what a fresh character would have.

## Test plan for a new port

After writing the emulator-specific layer, run these checks:

1. **Compile** with the target emulator's build system. Confirm the crypto
   layer links against the emulator's OpenSSL and against libargon2.
2. **Argon2id compile.** Add `libargon2-dev` (or platform equivalent) to
   the emulator's build deps.
3. **Roundtrip on the same server.** Export a char, delete it, import from
   the file. Verify level, spells, achievements, reputation, skills, titles
   all restored.
4. **Cross-server test.** Export from Wakingdream's dev instance, import
   into your instance. Verify signature verification succeeds (add
   Wakingdream's public key to your trust list first).
5. **Adversarial tests.** Corrupt a byte in the ciphertext, verify import
   is rejected. Change a byte in the header, verify signature check fails.
6. **Interop test.** Read a `.wcpx` file that Python's refimpl produced
   (`projects/wcpx-spec/refimpl/`), verify + decrypt it. If both your C++
   port AND the Python impl can read each other's files, the wire format
   is proven right.

## Contributing your port back

When you have a working port, we'd love to add a link from the spec repo:

- Open a PR against `github.com/wakingdreamwow/wcpx-spec` adding a link
  to your repo in `README.md` under "Implementations".
- Include: emulator name, branch/version tested against, contact for
  questions.
- Nice-to-have: a summary of any spec ambiguities you encountered so we
  can clarify the spec.

Contributors do not need to sign a CLA or transfer copyright — the WCPX
spec is MIT-licensed and open. We just want the ecosystem to know your
implementation exists.
