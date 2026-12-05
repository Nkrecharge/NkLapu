# Airtel Mitra (`AIRTEL` / `AIRTEL DTH`)

- **Package:** `com.airtel.agilelabs.retailerapp`
- **App Version Observed:** `v7.04(704)`
- **UI Dump Method:** `adb shell uiautomator dump` (`inspect.php`) works.
- **Status:** `AIRTEL` `login`, `balance`, and pre-SUBMIT-guarded `recharge` wired in `flows.json`; blocked on device when `SecurityAlertActivity` triggers. DTH flows pending.

## Captured Screens

### 1. Login — LAPU Number (`login.SplashActivity`)
- LAPU input: `android.widget.AutoCompleteTextView` · `id=com.airtel.agilelabs.retailerapp:id/etLapuNumber` · `hint="LAPU Number"`
- Agent checkbox: `android.widget.CheckBox` · `id=com.airtel.agilelabs.retailerapp:id/cbAreYouAgent` (`Are you an Agent?`)
- Submit: `android.widget.Button` · `id=com.airtel.agilelabs.retailerapp:id/btnSubmit` · `text="SUBMIT"`

### 2. Login — OTP & 4-digit Password (`login.SplashActivity`)
- OTP input: `android.widget.EditText` · `id=com.airtel.agilelabs.retailerapp:id/etOTPDigit` · `text="OTP*(6 digits)"`
- Password input: `android.widget.EditText` · `id=com.airtel.agilelabs.retailerapp:id/etPassword` · `text="password*(only 4 numeric digit)"`
- Submit: `android.widget.Button` · `id=com.airtel.agilelabs.retailerapp:id/btnSubmit` · `text="SUBMIT"`

### 3. Home (`home.RetailerLandingActivityV2`)
- Recharge row: `id=com.airtel.agilelabs.retailerapp:id/title_text` · `text="RECHARGE"`
- Transactions / Income rows: `text="MY TRANSACTIONS"`, `text="MY INCOME"`
- Bottom tabs (`id=com.airtel.agilelabs.retailerapp:id/title`): `Prepaid`, `DTH`, `Banking`

### 4. Recharge (`RECHARGE` screen)
- Header: `id=com.airtel.agilelabs.retailerapp:id/tvHeader` · `text="RECHARGE"`
- Get Balance (before tap): `id=com.airtel.agilelabs.retailerapp:id/tvGetBalance` · `text="Get Balance"` · center `(970,178)`
- Balance (after tap): `id=com.airtel.agilelabs.retailerapp:id/tvCurrenBalance` · `text="₹ 131.98"` (with `id=com.airtel.agilelabs.retailerapp:id/tvBalanceText` · `"Balance"`)
- Customer mobile: `android.widget.EditText` · `id=com.airtel.agilelabs.retailerapp:id/etCustomerNumber` · `text="Customer mobile number (Airtel Only)"`
- Amount: `android.widget.EditText` · `id=com.airtel.agilelabs.retailerapp:id/etPlan` · `text="₹ "` · center `(540,2105)`
- Browse Plan: `id=com.airtel.agilelabs.retailerapp:id/tvBrowsePlanV2` · `text="Browse Plan +"`
- Submit: `android.widget.Button` · `id=com.airtel.agilelabs.retailerapp:id/btnRechargeSubmitV2` · `text="SUBMIT"` · center `(860,2076)`

### 5. Airtel DTH — Recharge & Customer Information (`MitraNewFlowBaseActivity`)
- Toolbar title: `id=com.airtel.agilelabs.retailerapp:id/tv_toolbar_title` · `text="Recharge & Customer Information"`
- DTH balance (before tap): `id=com.airtel.agilelabs.retailerapp:id/tv_balance` (`"DTH LAPU balance: XXXX"`)
- View balance button: `id=com.airtel.agilelabs.retailerapp:id/tv_view_bal` · `text="View"`
- Mode tabs (`id=com.airtel.agilelabs.retailerapp:id/customer_login_mode`): `Mobile no.`, `Account ID`, `STB ID`, `VC ID`
- Input box: `android.widget.EditText` · `id=com.airtel.agilelabs.retailerapp:id/et_accountNumber`
- Lookup button: `android.widget.Button` · `id=com.airtel.agilelabs.retailerapp:id/b_submit` · `text="Submit"`

### 6. Browse Plan (`Browse Plan +` overlay)
- Header: `id=com.airtel.agilelabs.retailerapp:id/tvHeader` · `text="Browse Plan"`
- Circle spinner / label: `id=com.airtel.agilelabs.retailerapp:id/spinner_nav` / `tvCategory` (`"TAMIL NADU"`)
- Search menu: `id=com.airtel.agilelabs.retailerapp:id/search_menu` · `desc="Search"`
- Category tabs: `"TRAI Mandated packs"`, `"Truly Unlimited"`, `"Data"`, `"Talktime (top up voucher)"`
- Plan card: `id=com.airtel.agilelabs.retailerapp:id/containerPlan`
  - Description: `id=com.airtel.agilelabs.retailerapp:id/tvTOpPopDescription`
  - Validity: `id=com.airtel.agilelabs.retailerapp:id/tvValidity`
  - Amount: `id=com.airtel.agilelabs.retailerapp:id/tvTopupRs` (e.g. `₹ 429`, `₹ 355`, `₹ 1849`)

### 7. Blocker — Developer Options & USB Debugging Checks (`SecurityAlertActivity` + Launch Dialog)
- Launch dialog (observed in task `#28`): `"Usb Debugging Enabled"` — `"USB Debugging is enabled.\n\nPlease disable USB debugging to use the app."` → `"CLOSE APP"`
- Security activity: `com.airtel.agilelabs.retailerapp.security.SecurityAlertActivity`
  - Alert title: `id=com.airtel.agilelabs.retailerapp:id/alertTitle` · `text="Security Notice"`
  - Message: `"Developer options are enabled on your device. Please disable developer mode in Settings for enhanced security.\n\nFor your protection, the app will now close."`
  - Button: `id=android:id/button1` · `text="CLOSE"`
- **Impact:** Both ADB (`robot.php`/`inspect.php`) and Appium require Developer options + USB debugging enabled, whereas Mitra `v7.04(704)` blocks execution on both launch (`Usb Debugging Enabled`) and resume (`SecurityAlertActivity`). Use an API integration for Airtel instead of ADB/Appium UI automation.

## Pending Captures
- [x] Recharge screen (customer mobile, amount, Get Balance, Submit)
- [x] Balance display after tapping `Get Balance` (`tvGetBalance` → `tvCurrenBalance`)
- [x] DTH entry screen (`MitraNewFlowBaseActivity`: `tv_view_bal`, `customer_login_mode`, `et_accountNumber`, `b_submit`)
- [x] Browse Plan screen (`tvHeader="Browse Plan"`, `containerPlan`, `tvTOpPopDescription`, `tvValidity`, `tvTopupRs`)
- [ ] Blocked at `SecurityAlertActivity`: DTH balance (`View`), DTH amount screen, and Prepaid post-`SUBMIT` flow
