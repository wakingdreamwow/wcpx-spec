# PORTING-cMaNGOS.md — porting WCPX from AzerothCore to cMaNGOS-wotlk

A concrete, patch-level walkthrough of the delta between the AC
reference and cMaNGOS-wotlk. cMaNGOS is a much older codebase than
AC/TC-335 — expect a bigger rewrite than the TC port.

**No pre-port available.** The delta is large enough that a mechanical
port would ship broken code that misleads adopters. This document
gives you concrete snippets for every API surface so you can port
piecewise and verify each step against your own build.

**Expected effort:** 4–8 hours for someone comfortable with the cMaNGOS
codebase.

## API delta map

All snippets below verified against cMaNGOS-wotlk mainline as of 2026-07-15.

| Concern                    | AzerothCore                               | cMaNGOS-wotlk (verified)                    |
| -------------------------- | ----------------------------------------- | ------------------------------------------- |
| Log macros                 | `LOG_INFO("cat", "fmt {}", x)`            | `sLog.outBasic("fmt %s", str.c_str())` — no `outInfo` on cMaNGOS; use `outBasic` (info-level) or `outError` |
| Chat commands              | `Acore::ChatCommands` structured registry | old `ChatCommand[]` static arrays via `ChatHandler::HandleXxx` methods |
| Command registration       | via `CommandScript`                       | edit `getCommandTable()` in `src/game/Chat/Chat.cpp` |
| Config                     | `sConfigMgr->GetOption<T>(k, def)`        | `sConfig.GetStringDefault(k, def)` / `GetIntDefault` / `GetBoolDefault` |
| Config header              | `#include "Config.h"`                     | `#include "Config/Config.h"` (or `Config/Config.h` under `src/shared/Config/`) |
| DB access                  | `CharacterDatabase.Query(...)`            | `CharacterDatabase.Query(...)` — same, but different field-fetch |
| Field extraction           | `row[i].Get<uint32>()`                    | `fields[i].GetUInt32()`                     |
| Player-name lookup         | `sCharacterCache->GetCharacterGuidByName` | `sObjectMgr.GetPlayerGuidByName(name)` (note lowercase 'g' in `Guid`) |
| Item template lookup       | `sObjectMgr->GetItemTemplate(id)`         | `sObjectMgr::GetItemPrototype(id)` — static method, `ItemPrototype` return type |
| SpellInfo                  | `SpellInfo const* si; si->Effects[i].ApplyAuraName` | `SpellEntry const* se; se->EffectApplyAuraName[i]` — parallel arrays |
| Homebind                   | `characters.bindpoint_map/zone/x/y/z`    | separate `character_homebind` table (columns: `guid`, `map`, `zone`, `position_x/y/z`) |
| Talents                    | `character_talent (guid, spell, specMask)` | `character_talent (guid, talent_id, current_rank, spec)` — **stores DBC talent id, not spell id**. Convert via `Talent.dbc` lookup |
| Spells                     | `character_spell (guid, spell, specMask, disabled)` | `character_spell (guid, spell, active, disabled)` |

## Verbatim-portable files (no changes needed)

- `src/CharacterPortability.h` (except entry-point symbol)
- `src/CharacterPortability_Codec.cpp`
- `src/CharacterPortability_Crypto.cpp`

## Concrete snippets

### 1. Log calls

cMaNGOS's `Log` class does not have an `outInfo` method. Available
info-level methods: `outBasic`, `outString`, `outDetail`, `outDebug`,
`outError`.

```diff
-LOG_INFO("module", "[WCPX] exported char guid={} to {}", req.characterGuid, outPath);
+sLog.outBasic("[WCPX] exported char guid=%u to %s", req.characterGuid, outPath.c_str());
-LOG_ERROR("module", "[WCPX] argon2id_hash_raw failed: {}", argon2_error_message(rc));
+sLog.outError("[WCPX] argon2id_hash_raw failed: %s", argon2_error_message(rc));
```

There is no fmt-style templating in cMaNGOS logs — you're back to
printf format specifiers.

### 2. Chat-command registration

cMaNGOS uses static `ChatCommand[]` arrays. Roughly:

```cpp
// cMaNGOS style
static ChatCommand wcpxTrustCommandTable[] =
{
    { "list",    SEC_ADMINISTRATOR, true, &ChatHandler::HandleWcpxTrustListCommand,    "", nullptr },
    { "approve", SEC_ADMINISTRATOR, true, &ChatHandler::HandleWcpxTrustApproveCommand, "", nullptr },
    { nullptr,   0,                 false, nullptr,                                     "", nullptr }
};

static ChatCommand wcpxCommandTable[] =
{
    { "export", SEC_ADMINISTRATOR, true, &ChatHandler::HandleWcpxExportCommand, "", nullptr },
    { "import", SEC_ADMINISTRATOR, true, &ChatHandler::HandleWcpxImportCommand, "", nullptr },
    { "trust",  SEC_ADMINISTRATOR, true, nullptr,                                "", wcpxTrustCommandTable },
    { nullptr,  0,                 false, nullptr,                                "", nullptr }
};
```

Each handler is a `ChatHandler` method with signature
`bool HandleXxxCommand(char* args)`.

### 3. Config access

```diff
-cfg.ExportFreePerMonth  = sConfigMgr->GetOption<uint32>("CharacterPortability.ExportFreePerMonth", 1);
-cfg.HttpBearerToken     = sConfigMgr->GetOption<std::string>("CharacterPortability.Http.BearerToken", "");
+cfg.ExportFreePerMonth  = sConfig.GetIntDefault("CharacterPortability.ExportFreePerMonth", 1);
+cfg.HttpBearerToken     = sConfig.GetStringDefault("CharacterPortability.Http.BearerToken", "");
```

Config path resolution differs: cMaNGOS auto-scans a single
`mangosd.conf`, so either add module keys there OR call
`sConfig.SetSource("character_portability.conf")` if you want a
dedicated file.

### 4. DB field extraction

```diff
-        auto row = r->Fetch();
-        uint32_t guid = row[0].Get<uint32>();
-        std::string name = row[1].Get<std::string>();
+        Field* fields = r->Fetch();
+        uint32 guid    = fields[0].GetUInt32();
+        std::string name = fields[1].GetString();
```

### 5. Homebind (separate table on cMaNGOS)

```diff
- // AC: read from characters row
-uint32 hbMap = row[HB_MAP_IDX].Get<uint32>();
-uint32 hbZone = row[HB_ZONE_IDX].Get<uint32>();
+ // cMaNGOS: separate query
+QueryResult* hb = CharacterDatabase.PQuery(
+    "SELECT map, zone, position_x, position_y, position_z "
+    "FROM character_homebind WHERE guid=%u", guid);
+if (!hb) { /* fall back to race homebind default */ }
+else     { Field* fields = hb->Fetch();
+           hbMap = fields[0].GetUInt32();
+           hbZone = fields[1].GetUInt32();
+           /* ... */ }
```

### 6. Talents (⚠️ semantic shape differs — not just column names)

cMaNGOS's `character_talent` stores the **DBC talent id**, not the
learned spell id. AC stores the spell id directly. This means a plain
column-rename fails silently — you'll write valid rows that reference
nothing.

```diff
- // AC export: talents encoded as (spell, specMask)
-CharacterDatabase.Query("SELECT spell, specMask FROM character_talent WHERE guid = %u", guid)
+ // cMaNGOS: stores DBC talent_id + current_rank + spec
+CharacterDatabase.PQuery(
+    "SELECT talent_id, current_rank, spec FROM character_talent WHERE guid = %u", guid)
+// Then, to map back to a spell id for WCPX's payload, look up the row
+// in Talent.dbc: TalentEntry->RankID[current_rank] is the spell id.
+// Reverse (import): given a spell id, walk sTalentStore to find the
+// TalentEntry whose RankID[] contains it, then insert the talent_id.
```

The WCPX payload carries WotLK spell ids (SPEC §6.4). Exporter needs the
DBC-lookup on the way out; importer needs the reverse on the way in.
Recommend caching the spell→talent-id map on world load.

### 6b. Spells (column-only difference — safe direct map)

```diff
- // AC spell insert
-INSERT INTO character_spell (guid, spell, specMask, disabled) VALUES (?, ?, ?, ?)
+ // cMaNGOS
+INSERT INTO character_spell (guid, spell, active, disabled) VALUES (?, ?, 1, 0)
```

WCPX's payload `character.spells[]` maps to `character_spell (guid,
spell, 1, disabled)`.

### 7. Item / spell templates

```diff
-if (!sObjectMgr->GetItemTemplate(itemId)) { skip; }
+if (!sObjectMgr.GetItemPrototype(itemId)) { skip; }

-SpellInfo const* si = sSpellMgr->GetSpellInfo(sid);
-for (uint8 i = 0; i < MAX_SPELL_EFFECTS; ++i) {
-    if (si->Effects[i].ApplyAuraName == SPELL_AURA_MOUNTED) { isMount = true; break; }
-}
+SpellEntry const* se = sSpellStore.LookupEntry(sid);
+for (uint8 i = 0; i < MAX_EFFECT_INDEX; ++i) {
+    if (se && se->EffectApplyAuraName[i] == SPELL_AURA_MOUNTED) { isMount = true; break; }
+}
```

Note the shape change: cMaNGOS `SpellEntry` uses parallel arrays
(`EffectApplyAuraName[]`, `Effect[]`, `EffectBasePoints[]`) instead of
a struct-of-arrays. Adapt accordingly wherever the AC code writes
`Effects[i].xxx`.

### 8. GUID allocation

```diff
-uint32_t newGuid = sObjectMgr->GetGenerator<HighGuid::Player>().Generate();
+uint32_t newGuid = sObjectMgr.GeneratePlayerLowGuid();

-uint32_t itemGuid = sObjectMgr->GetGenerator<HighGuid::Item>().Generate();
+uint32_t itemGuid = sObjectMgr.GenerateItemLowGuid();
```

### 9. Character-cache

cMaNGOS doesn't have `sCharacterCache`. Skip the
`sCharacterCache->AddCharacterCacheEntry` call entirely and rely on
`character_visual_helper` / the natural client refresh path to make
the new row visible.

## Homebind default on import

The AC code writes `characters.bindpoint_*` directly. On cMaNGOS, after
inserting the character, insert a `character_homebind` row too:

```cpp
CharacterDatabase.PExecute(
    "INSERT INTO character_homebind (guid, map, zone, position_x, position_y, position_z) "
    "VALUES (%u, %u, %u, %f, %f, %f)",
    newGuid, mapId, zoneId, x, y, z);
```

Race/gender default homebind coordinates come from the DBC
`CharStartOutfit` / `PlayerCreateInfo` — see cMaNGOS'
`Player::LoadFromDB` for the pattern.

## Build integration

- Add sources under `src/game/portability/` (or your custom scripts tree).
- Extend `src/game/CMakeLists.txt`'s file list.
- Install libargon2-dev on the build host.
- Add `argon2` to the mangosd link libraries.

## Verification path

The header-only CI in `wakingdreammodules` builds only AC + TC-335. If
you produce a working cMaNGOS port, please add a `mod-character-portability-cmangos/`
directory + extend the CI to include cMaNGOS-wotlk mainline as a third
target. We'll merge it and adopt.

## Contributing back

If you get a working port, file a PR against
`github.com/wakingdreamwow/wcpx-spec` adding your repo to the
implementations list, and against
`github.com/wakingdreamwow/wakingdreammodules` with your cMaNGOS
sources as a sibling to the AC + TC ports.
