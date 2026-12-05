# Lapu Robotic Exchange — Current Status & Pending OTP Checklist

**Workspace:** `C:\xampp\htdocs\lapu`  
**Panel URL:** `http://localhost/lapu/frontend/`  
**PHP API:** `http://localhost/lapu/backend/api.php`

---

## 1. Conversions & Changes Completed

1. **Backend converted from Python to PHP 8 / PDO + MySQL**
   - `backend/api.php` implements auth (`/auth/register`, `/auth/login`, `/me`), wallet (`/wallet/add`), dealers (`/dealers`), devices (`/devices/generate`, `/devices`), Lapu CRUD & toggles (`/lapus`, `/lapus/{id}/toggle`, `/lapus/{id}/pin`), recharge & ledger (`/recharge`, `/recharges`, `/daybook`, `/summary`), OTP & task control (`/lapus/{id}/login`, `/lapus/{id}/balance`, `/task/{id}`, `/otp-pending`, `/recharge/{id}/otp`), plans (`/plans`), and worker polling (`/agent/next`, `/agent/otp`, `/agent/result`).
   - Old Python backend (`backend/main.py`, `backend/requirements.txt`) was removed.
   - `backend/.htaccess` blocks direct HTTP access to `backend/.lapu-secret` (AES-256-CBC key).
2. **Database converted to MySQL (`schema.sql`)**
   - Imported into local XAMPP MySQL database `lapu` with 7 tables: `users`, `dealers`, `devices`, `lapus`, `recharges`, `ledger`, and `plans` (with 11 starter reference plans).
3. **Frontend updated (`frontend/index.html`)**
   - Plain HTML/CSS/JS panel calling `backend/api.php?path=...`.
   - Includes **Lapu**, **Recharge** (with plan selector dropdown + clickable plan cards), **Plans** (CRUD + active toggle), **OP Report**, **Daybook**, and the **Login OTP** modal (`#om`).
4. **Worker updated (`worker/worker.py`)**
   - Updated `SunDirect.login` to use `j["lapu_number"]` + `j["app_password"]` instead of `j["pin"]`, and `SunDirect.recharge` to reserve `j["pin"]` for recharge confirmation (`handle_pin_if_needed`).
   - Added `OperatorAdapter` base class and scaffolded unverified stubs for `AIRTEL`, `AIRTEL DTH`, `VODAFONEIDEA`, `JIO`, `JIO LITE`, `BSNL`, `DISH TV`, and `TATASKY` (`implemented = False`).
   - Note: `lapu-php-full.zip` (`index.php`, `robot.php`, `flows.json`, `public/index.html`, `lapu.db` SQLite) is **not** in `C:\xampp\htdocs\lapu`.

---

## 2. Currently Working & Verified

Verified in this session on local XAMPP (Apache + MySQL + PHP 8.0.25):
- `php -l backend/api.php`: passed with no syntax errors.
- MySQL `lapu` database: all 7 tables present, `plans` has 11 seeded rows.
- `GET http://127.0.0.1/lapu/frontend/`: HTTP `200`, includes the Plans tab and OTP modal.
- Live API checks:
  - Unauthenticated `GET /plans`: `401`.
  - `POST /auth/register`, `GET /plans` (11 rows), operator filter (`SUN DIRECT` -> 2 rows), `POST /plans`, `PUT /plans/{id}`, `PATCH /plans/{id}/toggle`, `PUT` default plan as non-admin (`403`), `DELETE /plans/{id}`: all passed.
  - `POST /devices/generate`, `POST /lapus` (encrypting `app_password` and `pin`), `POST /lapus/{id}/login`, and `GET /agent/next`: returned decrypted `app_password` and `pin` accurately.

---

## 3. How the OTP Flow Works Today

1. **Panel queues login/recharge:** Clicking 🔐 Login in `frontend/index.html` calls `POST /lapus/{id}/login` (`backend/api.php` lines 475-497), inserting a `pending` task into `recharges`.
2. **Worker claims job:** `worker/worker.py` polls `GET /agent/next` (`backend/api.php` lines 689-721), marks it `processing`, and receives `lapu_number`, `app_password`, and `pin`.
3. **Worker detects OTP screen:** `handle_otp_if_needed` (`worker/worker.py` line 113) calls `wait_otp(j["id"])` (`worker/worker.py` line 55), which posts `status = "otp_needed"` to `POST /agent/result` and polls `GET /agent/otp` every 2s (180s timeout).
4. **Panel prompts user:** `poll()` (`frontend/index.html` line 169) checks `GET /otp-pending` every 2.5s and opens the **Login OTP** modal (`#om`).
5. **User submits OTP:** Clicking **Submit OTP** calls `POST /recharge/{id}/otp` (`backend/api.php` lines 507-516), storing `otp` and setting `status = 'processing'`.
6. **Worker finishes:** `GET /agent/otp` (`backend/api.php` lines 722-735) returns the OTP and clears `otp = NULL`; the worker types it into the Android app and reports `success` or `failed` to `POST /agent/result`.

---

## 4. Pending Things to Complete Sending & Handling OTP

### A. Missing Runtime / Hardware Setup on This PC
1. **No Python / `uiautomator2` / `requests` installed:** `py --list` reported `No installed Pythons found!`, so `worker/worker.py` has not been run or syntax-checked yet.
2. **No ADB or Android device/emulator found:** `adb` is not on `PATH` and no emulator or Wi-Fi ADB phone (`adb devices`) is connected yet.
3. **Architecture decision (Python worker vs Pure PHP robot):**
   - Option 1: Install Python 3 + `pip install uiautomator2 requests` + Android SDK Platform-Tools (`adb`) + emulator/phone to run `worker/worker.py`.
   - Option 2: Replace `worker/worker.py` with a pure PHP 8 CLI worker (`robot.php`) calling `adb` + `uiautomator dump` directly so Python is not required at all.

### B. Android App & Operator Flow Gaps
1. **Sun Direct flow is unverified live:** `SunDirect.login` and `SunDirect.recharge` (`worker/worker.py` lines 151-177) have not been tested against the live `com.sundirect.rbuzz.retailerapp` UI.
2. **OTP UI selector fragility (`worker/worker.py` lines 113-118):**
   - `handle_otp_if_needed` only waits 3 seconds for `d(textMatches="(?i)otp")` and writes into `EditText[0]`, then clicks `(?i)(verify|submit|ok|login)`.
   - If the app renders `"OTP"` in a hint/description instead of `text`, takes longer than 3s to load, or shows OTP alongside another field (e.g. MPIN/password on Airtel Mitra), this step will miss or fill the wrong box until verified with live UI dumps.
3. **Other 8 operators not implemented:** `AIRTEL`, `AIRTEL DTH`, `VODAFONEIDEA`, `JIO`, `JIO LITE`, `BSNL`, `DISH TV`, and `TATASKY` are stubs (`implemented = False`) and need screen recordings or `adb shell uiautomator dump` XML from the real operator apps.

### C. Small Code Fixes Recommended in the OTP Path
1. **Device ownership check on `GET /agent/otp`:** `backend/api.php` lines 722-735 verifies the device credentials (`agentDevice`) but does not verify that the `recharge_id` belongs to a Lapu on that `$device['id']` (unlike `/agent/result`, which does check `device_id`).
2. **Frontend OTP modal error handling:** `subOtp()` (`frontend/index.html` line 170) clears `OTP = null` and closes `#om` even if `POST /recharge/{id}/otp` returns an error (e.g. empty OTP or network failure), so a failed submit does not keep the modal open to retry.
3. **No OTP cancel/retry UI:** If the 180s OTP timeout triggers or a login task gets stuck in `otp_needed` / `processing`, there is no Cancel button in the panel yet.

### D. Pairing Steps Needed Once Worker + Emulator Are Ready
1. Register/log in at `http://localhost/lapu/frontend/`.
2. In **+ Add Lapu**, select operator -> click **Generate Device** -> copy the `code` and `agent_key`.
3. Set `CODE`, `KEY`, and `SERIAL` (from `adb devices`) in `worker/worker.py` (or `LAPU_DEVICE_CODE`, `LAPU_AGENT_KEY`, `LAPU_ADB_SERIAL`), and start the worker.
4. Save the Lapu with its real login password and recharge PIN, click 🔐 Login, and enter the SMS OTP when the modal pops up.
