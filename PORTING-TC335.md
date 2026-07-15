# PORTING-TC335.md — porting WCPX from AzerothCore to TrinityCore 3.3.5

A concrete, patch-level walkthrough of the delta between the AC
reference implementation and TrinityCore's `3.3.5` branch.

**Shortcut:** a mechanical pre-port lives at
`github.com/wakingdreamwow/wakingdreammodules/tree/main/mod-character-portability-tc335`.
Every diff below is already applied there. Compile-checked in CI against
TC-3.3.5 HEAD, but not runtime-tested. Use it as the starting point.

## API delta map

Everything the AC reference touches vs the equivalent on TC-3.3.5.

| Concern                    | AzerothCore                                | TrinityCore 3.3.5                       |
| -------------------------- | ------------------------------------------ | --------------------------------------- |
| Log macros                 | `LOG_INFO("cat", "fmt {}", x)`             | `TC_LOG_INFO("cat", "fmt {}", x)`       |
| Chat-command namespace     | `using namespace Acore::ChatCommands;`     | `using namespace Trinity::ChatCommands;`|
| Chat-command entry symbol  | `Addmod_<name>Scripts()`                   | `AddSC_mod_<name>Scripts()`             |
| ScriptLoader registration  | build system auto-collects                 | manual entry in `ScriptLoader.cpp`      |
| Character-cache API        | `sCharacterCache->…`                       | `sCharacterCache->…` (present since ~2020)|
| GUID generator             | `sObjectMgr->GetGenerator<HighGuid::Player>().Generate()` | same |
| Config manager             | `sConfigMgr->GetOption<T>(k, def)`         | same on recent TC; older forks may only have `GetIntDefault`/`GetStringDefault` |
| DB session type            | `CharacterDatabase.Query(...)` returns `QueryResult` | same |
| Field extraction           | `row[i].Get<T>()`                          | same |
| `SpellInfo` accessors      | `spellInfo->Effects[i].ApplyAuraName`      | same                                    |
| `SPELL_AURA_MOUNTED` enum  | present, same numeric value                | same                                    |

## Verbatim-portable files (no changes needed)

Copy these files across as-is:

- `src/CharacterPortability.h` (except for one entry-point symbol, see below)
- `src/CharacterPortability_Codec.cpp` (pure C++/OpenSSL/nlohmann)
- `src/CharacterPortability_Crypto.cpp` (only touches OpenSSL + libargon2)

## File-by-file diffs

### `src/mod_character_portability_loader.cpp`

```diff
-void Addmod_character_portabilityScripts()
+void AddSC_mod_character_portabilityScripts()
 {
     WCPX::Config::Instance().Load();
     WCPX::RegisterChatCommands();
     WCPX::StartHttpServer();
-    LOG_INFO("module", "mod-character-portability loaded (WCPX-1.0, server: {})",
+    TC_LOG_INFO("module", "mod-character-portability loaded (WCPX-1.0, server: {})",
              WCPX::Config::Instance().ServerName);
 }
```

Then in TrinityCore's `src/server/scripts/ScriptLoader.cpp`, add:

```cpp
void AddSC_mod_character_portabilityScripts();
// ... inside AddScripts() ...
AddSC_mod_character_portabilityScripts();
```

### `src/CharacterPortability_Commands.cpp`

```diff
-using namespace Acore::ChatCommands;
+using namespace Trinity::ChatCommands;
```

All `LOG_ERROR` → `TC_LOG_ERROR`. Same category string, same fmt syntax.

### `src/CharacterPortability_Config.cpp`

Bulk `LOG_INFO` → `TC_LOG_INFO`.

**Guard for older TC forks:** if `sConfigMgr->GetOption<T>` doesn't
resolve, swap in the pre-template API:

```diff
-cfg.ExportFreePerMonth = sConfigMgr->GetOption<uint32>("CharacterPortability.ExportFreePerMonth", 1);
+cfg.ExportFreePerMonth = sConfigMgr->GetIntDefault("CharacterPortability.ExportFreePerMonth", 1);
```

### `src/CharacterPortability_Export.cpp`

Bulk `LOG_INFO`/`LOG_ERROR` → `TC_` variants.

Update the emitted core-identifier so files exported from a TC server
report their true core:

```diff
-            << "\"core\":\"AzerothCore\","
+            << "\"core\":\"TrinityCore\","
```

### `src/CharacterPortability_Http.cpp`

Bulk log renames plus:

```diff
-          << "\"server_core\":\"AzerothCore\","
+          << "\"server_core\":\"TrinityCore\","
```

### `src/CharacterPortability_Import.cpp`

Bulk log renames. `sObjectMgr->GetGenerator<HighGuid::Player>().Generate()`
and `sCharacterCache->AddCharacterCacheEntry(...)` are supported on both
cores as of 2026 — no change. The `SpellInfo`-based mount detection
(`Effects[i].ApplyAuraName == SPELL_AURA_MOUNTED`) is identical on TC.

## Build integration

TrinityCore doesn't have AC's `modules/` autoloader. Drop the sources
into `src/server/scripts/Custom/mod-character-portability/` and update
the script tree's CMakeLists so `CollectSourceFiles` picks them up.

Add libargon2 as a linker dependency to the worldserver target:

```cmake
# src/server/worldserver/CMakeLists.txt
target_link_libraries(worldserver PRIVATE argon2)
```

Install `libargon2-dev` on the build host
(`apt-get install libargon2-dev` on Debian/Ubuntu).

## Verified vs unverified

**Verified (either via CI header-only compile OR direct read of TC HEAD):**
- `TC_LOG_*` macros
- `Trinity::ChatCommands` namespace
- `sCharacterCache` presence and method names
- `sObjectMgr->GetGenerator<HighGuid::X>().Generate()`
- `SpellInfo::Effects[i].ApplyAuraName` + `SPELL_AURA_MOUNTED`
- `CharacterDatabase.Query()` + `Field::Get<T>()`

**Unverified (couldn't test locally, expect potential minor fixups):**
- Whether TC's `CollectSourceFiles` picks up modules in
  `Custom/<name>/src/` or `Custom/<name>/` (directory structure hint).
- Whether the config-file loader honours module-scoped conf files or
  needs the module to expose its own `sConfigMgr->LoadMore(...)` call.

## Feedback loop

Fixing a real TC-3.3.5 compile issue you encountered? File a PR against:
- `github.com/wakingdreamwow/wakingdreammodules` (the mod itself)
- `github.com/wakingdreamwow/wcpx-spec` (this doc + the porting notes)

Every reported issue reduces adoption friction for the next TC operator.
