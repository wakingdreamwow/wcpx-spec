# PORTING-TC335.md — porting WCPX from AzerothCore to TrinityCore 3.3.5

A concrete, patch-level walkthrough of the delta between the AC
reference implementation and TrinityCore's `3.3.5` branch.

**Shortcut:** a mechanical pre-port lives at
`github.com/wakingdreamwow/wakingdreammodules/tree/main/mod-character-portability-tc335`.
Every diff below is already applied there. Compile-checked in CI against
TC-3.3.5 HEAD, but not runtime-tested. Use it as the starting point.

## API delta map

Everything the AC reference touches vs the equivalent on TC-3.3.5.

All entries below verified against TrinityCore 3.3.5 branch HEAD on
2026-07-15.

| Concern                    | AzerothCore                                | TrinityCore 3.3.5 (verified)                       |
| -------------------------- | ------------------------------------------ | --------------------------------------- |
| Log macros                 | `LOG_INFO("cat", "fmt {}", x)`             | `TC_LOG_INFO("cat", "fmt {}", x)`       |
| Chat-command namespace     | `using namespace Acore::ChatCommands;`     | `using namespace Trinity::ChatCommands;`|
| Chat-command permission    | `SEC_ADMINISTRATOR` (uint32)               | `rbac::RBACPermissions` enum — **NOT compatible with `SEC_ADMINISTRATOR`**. Use `rbac::RBAC_PERM_COMMAND_RELOAD` (607) as a stand-in admin-level permission, or add your own `RBAC_PERM_COMMAND_WCPX_*` values to TC's `RBAC.h`. |
| Chat-command entry symbol  | `Addmod_<name>Scripts()`                   | `AddSC_mod_<name>Scripts()`             |
| ScriptLoader registration  | build system auto-collects                 | manual entry in `src/server/scripts/ScriptLoader.h` / `.cpp.in.cmake` |
| Character-cache API        | `sCharacterCache->GetCharacterGuidByName(name)` returning `ObjectGuid` | identical signature |
| GUID generator             | `sObjectMgr->GetGenerator<HighGuid::Player>().Generate()` | identical (verified in `CharacterHandler.cpp`) |
| Config manager             | `sConfigMgr->GetOption<T>(k, def)` — templated | **NOT PRESENT on TC-3.3.5**. Use concrete `sConfigMgr->GetIntDefault(k, def)` / `GetStringDefault(k, def)` / `GetBoolDefault(k, def)`. TC's `template<class T> GetValueDefault(...)` is a private helper. |
| DB session type            | `CharacterDatabase.Query(...)` returns `QueryResult` | same |
| Field extraction           | `row[i].Get<T>()`                          | same |
| `SpellInfo` effects        | `spellInfo->Effects[i].ApplyAuraName` — direct array access | **different shape**: `spellInfo->GetEffect(SpellEffIndex(i)).ApplyAuraName` OR `for (auto const& eff : spellInfo->GetEffects()) …`. TC hides the `std::array<SpellEffectInfo, MAX_SPELL_EFFECTS> _effects` behind accessors. |
| `SpellInfo::SpellName`     | plain char array                           | `std::array<char const*, 16> SpellName` — index by `LOCALE_enUS` (0..15) |
| `SPELL_AURA_MOUNTED` enum  | present at 78                              | same value (verified in `SpellAuraDefines.h:158`) |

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
+#include "RBAC.h"
-using namespace Acore::ChatCommands;
+using namespace Trinity::ChatCommands;
-        { "list",    HandleTrustList,    SEC_ADMINISTRATOR, Console::Yes },
+        { "list",    HandleTrustList,    rbac::RBAC_PERM_COMMAND_RELOAD, Console::Yes },
```

All entries in the `ChatCommandTable` need the same
`SEC_ADMINISTRATOR` → `rbac::RBAC_PERM_COMMAND_RELOAD` substitution.
All `LOG_ERROR` → `TC_LOG_ERROR`.

### `src/CharacterPortability_Config.cpp`

Bulk `LOG_INFO` → `TC_LOG_INFO`. **Also**: TC-3.3.5 does not expose
`sConfigMgr->GetOption<T>` publicly. Replace every AC-style templated
`GetOption<T>` with the concrete TC method:

```diff
-cfg.ExportFreePerMonth = sConfigMgr->GetOption<uint32>("CharacterPortability.ExportFreePerMonth", 1);
+cfg.ExportFreePerMonth = (uint32) sConfigMgr->GetIntDefault("CharacterPortability.ExportFreePerMonth", 1);
-cfg.HttpBindHost       = sConfigMgr->GetOption<std::string>("CharacterPortability.Http.BindHost", "127.0.0.1");
+cfg.HttpBindHost       = sConfigMgr->GetStringDefault("CharacterPortability.Http.BindHost", "127.0.0.1");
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
cores. **However** the `SpellInfo` effect access is NOT the same:

```diff
-for (uint8 i = 0; i < MAX_SPELL_EFFECTS; ++i)
-{
-    if (si->Effects[i].ApplyAuraName == SPELL_AURA_MOUNTED)
-    { isMount = true; break; }
-}
+// TC-3.3.5: std::array<SpellEffectInfo, MAX_SPELL_EFFECTS> is private,
+// exposed via GetEffects()/GetEffect(). Range-for works cleanly.
+for (SpellEffectInfo const& eff : si->GetEffects())
+{
+    if (eff.ApplyAuraName == SPELL_AURA_MOUNTED)
+    { isMount = true; break; }
+}
```

Also for the localized spell name (TC uses `std::array<char const*, 16>`):

```diff
-m.spellName = si->SpellName[0] ? si->SpellName[0] : "";
+m.spellName = si->SpellName[LOCALE_enUS] ? si->SpellName[LOCALE_enUS] : "";
```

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

**Verified by grep against TC-3.3.5 branch HEAD (2026-07-15):**
- `TC_LOG_INFO` macro at `src/common/Logging/Log.h:159`
- `Trinity::ChatCommands` namespace + `ChatCommandBuilder(name, handler, rbac::RBACPermissions, Console)` constructor at `src/server/game/Chat/ChatCommands/ChatCommand.h:245`
- `sCharacterCache->GetCharacterGuidByName(name)` returning `ObjectGuid` at `src/server/game/Cache/CharacterCache.h:60`
- `sCharacterCache->AddCharacterCacheEntry(guid, accountId, name, gender, race, class, level)` at `src/server/game/Cache/CharacterCache.h:47`
- `sObjectMgr->GetGenerator<HighGuid::Player>().Generate()` used verbatim in `src/server/game/Handlers/CharacterHandler.cpp:562`
- `sObjectMgr->GetItemTemplate(uint32)` at `src/server/game/Globals/ObjectMgr.h:980`
- `sSpellMgr->GetSpellInfo(id)` returning `SpellInfo const*`
- `SpellInfo::GetEffect(SpellEffIndex)` + `GetEffects()` at `src/server/game/Spells/SpellInfo.h:482-483`
- `SpellInfo::SpellName` is `std::array<char const*, 16>` at `src/server/game/Spells/SpellInfo.h:352`
- `sConfigMgr->GetStringDefault`, `GetIntDefault` at `src/common/Configuration/Config.h:46,48`
- `rbac::RBAC_PERM_COMMAND_RELOAD = 607` in `src/server/game/Accounts/RBAC.h:477`
- `SPELL_AURA_MOUNTED = 78` at `src/server/game/Spells/Auras/SpellAuraDefines.h:158`
- `sAccountMgr->GetName(uint32, std::string&)` static method at `src/server/game/Accounts/AccountMgr.h:72` (callable via `sAccountMgr->…` since it's a legal C++ call to static via pointer)

**Header-only compile CI status:**
See `.github/workflows/wcpx-compile-check.yml` in the mod repo. Runs
weekly (Mon 05:00 UTC) and on every push touching mod dirs.

**Still needs a live TC-3.3.5 build to verify:**
- Whether TC's `Player::Create` + `PlayerCreateInfo` path is required
  for characters to appear in the login character list, or if bare
  `INSERT INTO characters` + `sCharacterCache->AddCharacterCacheEntry`
  is sufficient (AC accepts this, TC likely does too but not tested).
- Whether the CMake integration into `src/server/scripts/CMakeLists.txt`
  needs any manual `CollectSourceFiles` invocation.
- Runtime behaviour of the `.wcpx` chat commands (registration works
  headers-only; ChatCommandBuilder does the runtime dispatch).

## Feedback loop

Fixing a real TC-3.3.5 compile issue you encountered? File a PR against:
- `github.com/wakingdreamwow/wakingdreammodules` (the mod itself)
- `github.com/wakingdreamwow/wcpx-spec` (this doc + the porting notes)

Every reported issue reduces adoption friction for the next TC operator.
