# eFactor Flutter App — Production Issues (Ordered)

**Audience:** Flutter + backend team  
**Perspective:** End-to-end test of the mobile app (auth → home → IoT → Grid → profile → device UI)  
**Date:** 8 December 2026  
**Goal:** Make the app production-ready by fixing issues in the order below

---

## Flutter journey & schema source files

| Step | Flutter screen | Studio / web | Schema / API files that feed the app |
|---|---|---|---|
| 1 | Welcome / Sign-in / Login | `Controllers/SdAuth.php`, `Views/sd_auth/*`, `Controllers/Signin.php` | Auth tokens (`accesstoken`, `idtoken`, `refreshtoken`), `Libraries/GridWebSso.php` |
| 2 | Home | `Views/app_home_page/*`, `Controllers/AppHomePageController.php` | `Models/AppHomePageModel.php`, `Libraries/AppHomeSchemaBuilder.php` (+ `services/` copy), `assets/js/provision_app_home_schema.cjs`, `assets/js/app_home_schema.js`, `Controllers/AppHomeSchemaApi.php` |
| 3 | Profile (same schema as Home) | Same `app_home_page` files | Same App Home schema; profile page is a page inside that schema |
| 4 | IoT Dashboard | `Views/iot_dashboard/*`, `Controllers/IotDashboard.php` | IoT schema builder/model used by `iot-dashboard/api/*` |
| 5 | Open device | `Views/items/view_page_ui.php`, `Views/items/control_page.php`, `Controllers/Items.php` | `Models/view_page_model.php`, `services/DeviceUiSchemaNormalizer.php`, `services/DeviceUiSchemaGenerator.php`, `Controllers/DeviceUiSchemaApi.php` |
| 6 | Grid | `Views/grid_dashboard/*`, `Controllers/GridDashboard.php` | Grid SDUI builder + Grid APIs / SSO |

---

## How to use this list

1. Fix **P0** before any release.  
2. Then **P1** (broken user journeys).  
3. Then **P2** (device quality / data / UX).  
4. Then **P3** (cleanup / polish).  
5. Each item: **Where**, **Why Flutter breaks**, **How to fix**.

---

## P0 — Blockers / security (fix first)

### 1. Login / SSO tokens can be forged
- **Where:** `Libraries/GridWebSso.php` (weak/predictable secret), `Security_Controller.php`
- **Why Flutter breaks:** Any client that can guess the signing secret can mint sessions and open Grid / webviews as another user.
- **Fix:** Use a strong server-only secret (env / vault). Rotate all sessions. Prefer short-lived signed JWTs with proper key management. Never derive secrets from the site name alone.

### 2. Uploaded files can execute as PHP
- **Where:** NAS / file-manager upload services; `uploads/` without execution deny
- **Why Flutter breaks:** Account takeover / server compromise; production risk even if Flutter UI looks fine.
- **Fix:** Block `.php`, `.phtml`, `.sh`, etc. Store uploads outside web root or deny script execution via Apache/Nginx. Serve files through a download controller.

### 3. Device UI schema APIs have no auth
- **Where:** `Controllers/DeviceUiSchemaApi.php` (extends bare `Controller`), `v8/api_schema.php`, `v8/api_scan.php`
- **Why Flutter breaks:** Anyone can read/overwrite device schemas; one bad write breaks every app user on that model.
- **Fix:** Require access token / session on GET and POST. Scope writes to owner/admin. Never accept a full schema overwrite from untrusted clients without auth + validation.

### 4. Professional Space stuck on blank sign-in (SSO format mismatch)
- **Where:** Flutter sends 3-part JWT as `grid_sso`; server `GridWebSso::verify()` accepts only **2-part** token (`payload.sig`)
- **Why Flutter breaks:** WebView opens `signin?grid_sso=...` and stays blank / never establishes session.
- **Fix:** One contract only. Either Flutter uses `GridWebSso::issue()` tokens, or server verifies Flutter JWTs. Mint fresh SSO on each open (`grid-dashboard/api/mint-sso`).

### 5. Secrets and tokens leak on the device
- **Where:** Flutter debug logs; access token in WebView URLs; debuggable package `com.example.efactor_sdui`
- **Why Flutter breaks:** Tokens stolen from logcat / shared URLs → account abuse.
- **Fix:** Strip tokens from logs in release. Pass auth via headers/cookies, not query strings. Ship non-debuggable release package (`tech.efactor.ioe` or final id) with release signing.

---

## P1 — Broken screens / actions (app feels unfinished)

### 6. Edit Profile does nothing
- **Where:** App Home schema emits host action `open-edit-profile` (`assets/js/app_home_schema.js`); Flutter has no handler
- **Why Flutter breaks:** `Unsupported Home host action "open-edit-profile"`
- **Fix:** Implement handler in Flutter **or** change schema to open a real URL/page (`app-home-page` profile edit / API). Keep action IDs in a shared contract doc.

### 7. Enable / Disable alerts does not persist
- **Where:** Schema action `save-profile-preferences`; Flutter missing handler
- **Why Flutter breaks:** UI says “enabled” but preference never saves.
- **Fix:** Handle host action → call `app-home-page/api/profile-preferences` (or equivalent). Reflect saved state in schema/bindings.

### 8. Home tiles open placeholder detail pages
- **Where:** `app_home_schema.js` builds “Generated detail page for Front/Back/Left/Right”
- **Why Flutter breaks:** Almost every tile opens stub content; product looks fake.
- **Fix:** Map each face/card to a real route (IoT, Grid, news URL, deep link). Studio must require a destination before Save. Remove auto-generated placeholder subtitles from production schemas.

### 9. Home Live Alerts bell / rows do nothing
- **Where:** Home schema actions without Flutter destinations
- **Why Flutter breaks:** Primary notification entry is dead.
- **Fix:** Wire to notifications list API or Circle Connect Activity. If not ready, hide the control in production schema.

### 10. Grid API HTTP 500 → offline fallback data
- **Where:** Flutter `get_grid` / Grid API; studio `Controllers/GridDashboard.php`
- **Why Flutter breaks:** Grid shows “OFFLINE FALLBACK TO ASSET BUNDLE”; live counts wrong; feature looks broken every ~10s.
- **Fix:** Fix server 500 (missing DB / `grid_db` / endpoint). Return proper error body. Flutter should show retry UI, not silent fake data in production builds.

### 11. Grid Search / See all / Find Talent / Join Circles / avatar dead
- **Where:** Schema host actions like `open-grid-search` with “no destination in the schema yet”
- **Why Flutter breaks:** Core Grid CTAs throw developer errors on screen.
- **Fix:** Add destinations in Grid SDUI schema **and** Flutter routers. Hide unfinished actions behind feature flags.

### 12. Push / notification deep links force login
- **Where:** Push payloads without usable SSO/access token; web session TTL ~2h
- **Why Flutter breaks:** Tapping a notification lands on login instead of chat/device.
- **Fix:** Include short-lived auth in deep link or open native route with stored refresh token. Align with item 4.

---

## P2 — IoT dashboard + device page (view_page / schema pipeline)

### 13. Device page 1 schema is huge (~52 MB) and times out
- **Where:** `view_page_model.php` generation + `DeviceUiSchemaNormalizer.php` + API `DeviceUiSchemaApi::show`; missing local `DeviceUiSchemaPageSlicer.php`
- **Why Flutter breaks:** First open times out (~3 min), unhandled exception, restart download. Bad on mobile data.
- **Fix:**  
  1. Deploy / keep `DeviceUiSchemaPageSlicer` and default Flutter to `part` / `page_no` paging.  
  2. Shrink page-1 payload (drop unused controls, motor registers from consumer UI).  
  3. Cap auto-generate cost; never rebuild full schema on every GET.  
  4. Flutter: show progress + cancel + resume; do not treat timeout as crash.

### 14. Schema rebuild / memory spikes on read path
- **Where:** `v8/api_schema.php`, `view_page_model::getDeviceUiSchema` / sync paths
- **Why Flutter breaks:** Slow TTFB, 500s, timeouts under load.
- **Fix:** Serve stored schema only on GET. Sync/rebuild only on Design Studio save, mapping change, or version bump. Add ETag / `updatedAt` so Flutter can skip download.

### 15. Shared schema per model (one node overwrites another)
- **Where:** `device_ui_schemas` uniqueness / `DeviceUiSchemaApi::store` saving full schema by model
- **Why Flutter breaks:** Device A config can wipe or pollute Device B UI for same model.
- **Fix:** Persist and fetch by `(model_no, node_id)`. Never allow anonymous full-schema POST to overwrite global model row.

### 16. Split storage missing parts fail silently
- **Where:** `DeviceUiSchemaGenerator.php` (missing `controls.json` skipped)
- **Why Flutter breaks:** App gets incomplete schema (empty controls) with HTTP 200.
- **Fix:** Fail loudly (404/500 + error code). Health check for part files. Repair job to regenerate missing parts.

### 17. Direction control crashes parser
- **Where:** Generated enum options vs live value (`FormatException: enum value is not in options`)
- **Why Flutter breaks:** Control fails every load; related commands unreliable.
- **Fix:** Normalize API enums in `view_page_model` / Normalizer. Flutter: fall back to raw value instead of throwing.

### 18. Offline devices still look controllable / wrong On-Off
- **Where:** IoT schema + device UI bindings (`online=false` but switches `enabled=true`); stale status
- **Why Flutter breaks:** Users tap switches on offline devices; status flips late or shows On while offline.
- **Fix:** Disable writes when offline. Bind enablement to connectivity. Show last-seen. Don’t paint optimistic On without ack.

### 19. Add Device camera permission UX broken
- **Where:** Flutter scanner; raw `MobileScannerException(permissionDenied)`
- **Why Flutter breaks:** Cannot onboard devices; raw exception shown.
- **Fix:** Request permission with clear copy + settings deep link. Never surface raw exception strings.

### 20. Consumer UI exposes motor tuning / debug labels
- **Where:** Schema from page linking includes Rs/Ld/Lq/Ke etc.; Tap Inspector; labels like `1 UI`, `[00][01]`
- **Why Flutter breaks:** Looks like an engineering tool, not a product; risky writes to hardware.
- **Fix:** Role-based schema (consumer vs developer). Strip debug widgets in Normalizer for production app builds. Hide Tap Inspector in release.

### 21. Wrong titles / names on device pages
- **Where:** Generated schema meta (header “0”, “Gateway Details” on fan, `Page1.Operation`, raw node names)
- **Why Flutter breaks:** Confusing navigation; trust loss.
- **Fix:** Prefer product display name from Items / sticker data in `generateInitialDeviceUiSchema`. Clean page titles in Normalizer.

### 22. Home + IoT + Grid poll full schemas too often
- **Where:** Flutter ~10s Home re-fetch (~421 KB → ~150 MB/hour); Grid retry 10s; device status ~15s
- **Why Flutter breaks:** Battery, data burn, heat; cache rewrite thrash.
- **Fix:** Conditional requests (`If-None-Match` / `updatedAt`). Poll status endpoints only, not full SDUI. Backoff on errors. Cache until schema version changes.

### 23. App Home schema build depends on Node on the server
- **Where:** `Libraries/AppHomeSchemaBuilder.php` / `services/AppHomeSchemaBuilder.php` → `provision_app_home_schema.cjs`
- **Why Flutter breaks:** If Node missing on prod PHP host, Save returns empty schema → Flutter 404 `APP_HOME_SCHEMA_NOT_FOUND`.
- **Fix:** Guarantee Node on servers **or** port builder to pure PHP. Fail Save with clear error (don’t silently store empty). Deduplicate Libraries vs services copies.

### 24. Profile data inconsistent across Home / Circle Connect
- **Where:** `AppHomePageModel::getUserProfile` vs Grid profile APIs
- **Why Flutter breaks:** Name shows as phone on Profile; email “Not set” elsewhere; avatar initials differ.
- **Fix:** Single profile source of truth. Enrich Home schema from users table + Grid profile consistently on every `getSchema`.

### 25. Privacy / notifications copy mismatch
- **Where:** Profile privacy text in App Home defaults; GPS sent at startup; enable+disable both listed
- **Why Flutter breaks:** Compliance / trust issues; unclear notification state.
- **Fix:** Document real data collected. One toggle with bound state. Align legal text with actual SDKs.

---

## P3 — Calls, Circle Connect, UI polish, codebase hygiene

### 26. Calls ring before mic permission; no TURN
- **Fix:** Request mic/camera before dial. Configure TURN for cross-network. Confirm before redial from history bubbles.

### 27. Android Back / Moments navigation wrong
- **Fix:** Explicit back stack per tab; Moments Back closes viewer.

### 28. Mixed light/dark + status bar contrast
- **Fix:** One theme pipeline from App Home appearance bindings; set status bar icon brightness for dark backgrounds.

### 29. Bottom nav highlights Home on Profile sub-pages
- **Fix:** Schema `bottomNav` active state must follow `activePage` (Home vs Profile vs IoT vs Grid).

### 30. Error responses leak server paths
- **Where:** `DeviceUiSchemaApi` 500 details (`file`, `line`)
- **Fix:** Generic client message; log details server-side only.

### 31. CSRF / cookies / plain access tokens in DB
- **Where:** `Config/Filters.php`, `Config/App.php`, `users.access_token`
- **Fix:** Secure cookie flags in production; hash tokens at rest; tighten CSRF exceptions to true public APIs only.

### 32. Duplicate / dated controllers and routes
- **Where:** Many `Items_*.php`, dated Views, duplicate `grid-dashboard` / `welcome` routes, missing `OrderController` etc., Laravel `routes/Api.php` leftover
- **Why Flutter breaks:** Wrong handler may run; hard to know which schema path is live; prod deploys drift.
- **Fix:** Delete or quarantine dated backups. One route map. Disable auto-routing for ambiguous names. Keep only: `Items.php`, `view_page_model.php`, current App Home / IoT / Grid controllers.

### 33. Sensitive dumps in web tree
- **Where:** `factor_db2.sql`, `capture.pcap`, `rawchat.jsonl`, issue reports under web-served folders
- **Fix:** Remove from public paths. Store privately. Block SQL/pcap via server config.

### 34. DB quality (blocks scale)
- **Where:** `mydevices` MyISAM/latin1, weak FKs, one-table-per-model names, email length 25, missing `device_scan` in dumps
- **Fix:** Migrate utf8mb4/InnoDB; real FKs; normalize device tables; import full `factor_db2` / `grid_db` / `grid_chat_db` for every environment.

---

## Suggested production fix order (checklist)

1. [ ] **#1–#5** Security + SSO + token hygiene  
2. [ ] **#6–#12** Host actions + Grid API + Home destinations (app stops feeling broken)  
3. [ ] **#13–#16** Device schema size, paging, auth, storage integrity  
4. [ ] **#17–#21** Device control correctness + consumer-safe UI  
5. [ ] **#22–#25** Polling, App Home Node builder, profile consistency  
6. [ ] **#26–#34** Calls, UX polish, routes/DB/deploy hygiene  
7. [ ] Release build: non-debug package, crash reporting, schema contract tests (Home / IoT / Device / Grid) against staging

---

## Minimal contract tests (Flutter ↔ backend)

Before calling the app production-ready, automate these:

1. **Auth:** login → tokens → refresh → logout  
2. **Home schema:** `GET app-home-schema/{userId}` returns signed non-empty schema; 304/ETag when unchanged  
3. **Profile:** edit + notification prefs persist and reappear after kill-restart  
4. **IoT list:** devices online/offline flags match live API  
5. **Device open:** paged schema (`page_no=1..N`) each &lt; few MB; first paint &lt; 5s on LTE  
6. **Command:** one safe switch toggle with ack  
7. **Grid:** live API 200 (no asset fallback) + SSO webview session  
8. **Negative:** unauthenticated device schema write rejected  

---

## Related docs in this repo

- `Models/eFactor_App_Issues_Report.md` — prior device test evidence (Nov 2026)  
- `PROJECT_OVERVIEW.md` — stack / modules  
- `DEVICE_UI_SCHEMA_SERVER_FIX.md` — split schema storage / writable paths  
- `HANDOFF_FOR_CLAUDE.md` — local AMPPS / DB status  

---

*This file is the ordered production backlog for the Flutter app against the current PHP SDUI backends. Work top-down; do not ship while P0 items remain open.*
