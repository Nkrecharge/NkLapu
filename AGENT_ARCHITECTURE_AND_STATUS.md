# Lapu Robotic Exchange — Agent Status, Blockers & Architecture Pros/Cons

This document summarizes the current implementation, what has been live-verified on Windows + Vivo V40e, observed blockers, and architecture trade-offs for review with another engineering agent.

---

## 1. Current Workspace & Verified Components

- **Web Panel & API:**
  - [frontend/index.html](frontend/index.html) + [backend/api.php](backend/api.php) running on XAMPP Apache + PHP `8.0.25` + MariaDB `10.4.27` (`lapu` database).
  - [schema.sql](schema.sql) matches the live 7-table schema (`users`, `dealers`, `devices`, `lapus`, `recharges`, `ledger`, `plans` with 11 starter rows).
  - Credentials (`app_password_enc`, `pin_enc`) encrypt/decrypt with AES-256-CBC using [backend/.lapu-secret](backend/.lapu-secret).
  - `/agent/result` in [backend/api.php](backend/api.php) now accepts `'verify'` (alongside `'success'`, `'failed'`, `'pending'`, `'otp_needed'`) and locks `'verify'` rows from overwrite so uncertain post-submit recharges neither auto-refund nor get re-queued by `/agent/next`.
- **Automation Runtime (Windows host):**
  - Appium `3.9.1` with `uiautomator2@8.7.3` (`appium driver doctor uiautomator2`: 0 required fixes).
  - Android SDK (`adb 1.0.41`, `build-tools 36.1.0` & `37.0.0`), `ANDROID_HOME`, and `JAVA_HOME` configured.
  - Shared worker [robot.php](robot.php) + [flows.json](flows.json) + [inspect.php](inspect.php) + [robot.json](robot.json).

---

## 2. Operator Automation Status (Tested on Vivo V40e)

### A. Sun Direct (`SUN DIRECT` — `com.sundirect.rbuzz.retailerapp`)
- **UI method:** Appium `UiAutomator2` (`adb shell uiautomator dump` / `inspect.php` does not work cleanly on this app, and `screencap` fails due to `FLAG_SECURE`).
- **Live-verified via standalone CLI scripts:**
  - [sd_screen.php](sd_screen.php) (read-only screen dump)
  - [sd_login_test.php](sd_login_test.php) (typing + `--login` live login)
  - [sd_customer_info.php](sd_customer_info.php) (JSON lookup via `(i)` icon)
  - [sd_recharge.php](sd_recharge.php) (dry-run and live `--confirm` ₹5 top-up succeeded: `TOPUP_SUCCESS`, balance updated `2646.4` → `2641.40`, `txn_id` returned)
- **Web-panel bridge in [robot.php](robot.php):**
  - `executeJob()` routes `SUN DIRECT` live jobs to `runSunDirectAppiumJob()`.
  - Keeps 600s repeat guard + exclusive flock on `logs/sd_recharge.log`, `LAPU_SD_MAX_AMOUNT` default `500`, form read-back check, balance check, single-tap `SUBMIT`, and `'verify'` status on uncertain post-submit results.
  - `php robot.php --test` and `--once` heartbeat/poll passed.
  - **Pending live verification:** `sdIsLoggedOut()` / `sdPerformLogin()` was updated to handle Sun Direct's T-PIN-only Quick-Login screen (`Login as: ...`, `login_tpin`, `change_user`) after tasks `#20`/`#21` failed there; not yet re-tested live from the web panel.

### B. Airtel Mitra (`AIRTEL` / `AIRTEL DTH` — `com.airtel.agilelabs.retailerapp` v7.04(704))
- **UI method:** `adb shell uiautomator dump` (`inspect.php`) works on visible screens.
- **Captured screens documented in [operators/airtel/README.md](operators/airtel/README.md):**
  - Login Step 1 (`etLapuNumber`, `btnSubmit`), Login Step 2 (`etOTPDigit`, `etPassword`, `btnSubmit`), Home (`RetailerLandingActivityV2`), Recharge (`etCustomerNumber`, `etPlan`, `btnRechargeSubmitV2`), Balance (`tvGetBalance` → `tvCurrenBalance`), Browse Plan overlay (`containerPlan`, `tvTOpPopDescription`, `tvValidity`, `tvTopupRs`), and DTH entry (`MitraNewFlowBaseActivity`).
- **Wired into [flows.json](flows.json):**
  - `AIRTEL` `login`, `balance`, and `recharge` (guarded by `guard_post_submit_unverified` before `SUBMIT` because post-`SUBMIT` PIN/result screens are uncaptured). `robot.php --test` and `--dry airtel` checks passed.
- **Observed Blocker (USB Debugging / Developer Options Detection):**
  - Mitra actively refuses to run when Developer options or USB debugging are enabled:
    - Launch dialog (`task #28`): `Usb Debugging Enabled | USB Debugging is enabled. Please disable USB debugging to use the app. | CLOSE APP`
    - Security activity: `SecurityAlertActivity` (`"Developer options are enabled on your device. Please disable developer mode in Settings for enhanced security."`)
  - **Conclusion:** Standard ADB (`robot.php`) and Appium (`UiAutomator2`) both require USB debugging + Developer options ON, so Airtel Mitra cannot be reliably automated via ADB/Appium on stock Android.

### C. Other Operator Apps Installed on Device (Not Yet Inspected)
- Vi Smart-Connect (`com.ideacellular.smartret`)
- JioPOS Lite (`com.jio.poslite`)
- Dish / D2H Trade (`com.dishd2h.trade`)

---

## 3. Architecture Options — Pros & Cons

| Approach | How it works | Pros | Cons / Risks | Best fit |
|---|---|---|---|---|
| **1. Hybrid Split: Cloud Ubuntu Web/DB + Local PC with USB Phone(s)** | Cloud Ubuntu hosts `frontend/`, `backend/api.php`, MySQL. A local Windows/Ubuntu host next to the phones runs Appium + `robot.php` polling `/agent/next` over HTTPS. | - Real physical SIMs, real device IDs, lowest fraud/emulator flags.<br>- Already works today for Sun Direct.<br>- One `robot.php` per USB phone prevents two jobs fighting over one screen. | - Requires keeping a local PC/mini-PC + USB phones powered and online.<br>- Still blocked by apps that detect `USB debugging` / `Developer options` (Airtel Mitra).<br>- Loose USB cables/auto-lock can drop ADB unless stabilized (`Stay awake`, good cables). | Permissive UI-only apps (e.g. Sun Direct) when physical phones are acceptable. |
| **2. Cloud Ubuntu VPS + Headless Android Emulator (`KVM` + AVD / Redroid + Appium)** | Everything runs on one Ubuntu VPS; `robot.php` + Appium connect to local emulator `emulator-5554`. | - No local PC or USB cables needed.<br>- Easy server-side restart/monitoring in one place. | - **Blocked by strict apps** (Airtel Mitra checks `USB debugging`, `Developer options`, and emulators/Play Integrity fail).<br>- **No physical SIM** inside emulator.<br>- Requires a **KVM-enabled** VPS (~4–8 GB RAM per emulator); slower/higher server cost. | Only permissive apps verified to install, log in, and stay stable inside a cloud emulator. |
| **3. On-Device Android Accessibility Agent (Real Phone, Developer Options OFF)** | Install a custom Android app using `AccessibilityService` on a real phone; the app itself polls `/agent/next` over HTTPS, reads screen nodes, and taps/types with **USB debugging & Developer options OFF**. | - Eliminates `USB debugging` / `Developer options` checks (and USB cable drops).<br>- Runs directly on real phone + real SIM. | - Requires building, signing, and maintaining a dedicated Android APK.<br>- Some strict apps also detect/block active `AccessibilityService`s.<br>- Still requires managing physical phones. | Physical-phone automation if an operator blocks `USB debugging` but allows `AccessibilityService`. |
| **4. Official B2B / Aggregator HTTP APIs** | `backend/api.php` (or a server queue worker) calls provider/aggregator REST APIs directly from Ubuntu. | - No phones, no emulators, no USB cables, no UI breakage on app updates.<br>- Fast, scalable, server-native. | - Requires B2B/aggregator onboarding, KYC, API fees/margin differences.<br>- Not available/feasible if the business specifically depends on retail LAPU SIM commissions. | Strict apps like Airtel Mitra / Airtel DTH (and any operator where API margin works). |

---

## 4. Recommended Next Decisions for Review

1. **Operator Routing Strategy:**
   - Use **API integration** (or evaluate an **AccessibilityService** phone agent) for **Airtel Mitra** and any other app that blocks USB debugging.
   - Test **Vi Smart-Connect**, **JioPOS Lite**, and **Dish Trade** via `php inspect.php <serial>` to classify which allow ADB/Appium vs. which block Developer options.
2. **Code Organization Cleanup (if continuing `robot.php`):**
   - Keep **one `robot.php` runner per physical phone** (`<adb-serial>`), move operator-specific drivers into `operators/<name>/` (e.g., `operators/sundirect/`, `operators/airtel/`), and allow `robot.php` / `robot.json` to poll multiple device codes (or allow `+ Add Lapu` in `frontend/index.html` to reuse one phone device across operators) so one phone handles all enabled operators without restarting with different `robot.json` files.
3. **Pending Immediate Tests:**
   - Live-test Sun Direct's `login_tpin` Quick-Login fix via `php robot.php` + web panel.
   - Optionally test Sun Direct inside a KVM Ubuntu Android emulator if cloud-only hosting for Sun Direct is a goal.
