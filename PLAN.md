# WCPX — PLAN

## Status
Draft spec 1.0.0 written 2026-07-14. Reference AC-Mod scaffold + core code done
same day. Not yet compiled against a live AC tree; not yet tested end-to-end.

## Why this exists
Private WoW servers close without warning. Every close destroys years of player
investment because no portable character export format existed. WCPX is the
missing standard.

## Design commitments (Daniel-locked)
- **Decentralized**, no central registrar, no reliance on Wakingdream infra
  (Daniel 2026-07-14: "wenn wakingdream down geht, dann ist das Modul tot" — we
  explicitly avoided that failure mode).
- **File-ID replay protection is per target server**, not global. Same file
  can be imported on server A AND server B; second import on server A rejected.
- **Wakingdream default pricing**: export gratis 1×/Monat, danach kostenpflichtig;
  import immer €25. Config-driven per server — each admin sets their own.
- **Items excluded** — protects target-server economies. Level/talents/spells/
  mounts/achievements/reputation/skills/titles only.
- **Cross-core / cross-emulator** target: AC ref-impl first; TrinityCore + cMaNGOS
  contributors welcomed via PR against the spec repo.

## Files
- `SPEC.md` — canonical WCPX-1.0 spec (file format, JSON schema, crypto, trust)
- `TRUST-MODEL.md` — threat model + trust-mode implementer guidance
- `README.md` — top-level marketing/onboarding
- `LICENSE` — MIT

## Related
- Reference AC-Mod: `projects/wakingdream-modules/mod-character-portability/`
- Wakingdream FCMS payment/UI integration: TBD (Phase 2)

## Next steps (Phase 2, not started)
1. Publish `wcpx-spec` repo to `github.com/wakingdreamwow/wcpx-spec`
2. Publish `mod-character-portability` repo to
   `github.com/wakingdreamwow/mod-character-portability`
3. Local-integration test: drop mod into AC tree, verify build + roundtrip
   export→import on two dockerized AC instances
4. FCMS UI: `/api/wcpx/export` + `/api/wcpx/import` endpoints + Stripe €25 gate
5. Player-facing docs on wakingdream.cc
