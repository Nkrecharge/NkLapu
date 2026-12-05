# Lapu Robotic Exchange

## Run the panel and PHP API with XAMPP

1. Start **Apache** and **MySQL** in the XAMPP Control Panel.
2. Open `http://localhost/phpmyadmin`, select **Import**, and import the project `schema.sql` file. It creates the `lapu` database and its tables.
3. Open `http://localhost/lapu/frontend/` and register a user.
4. To grant that user admin access and add wallet funds, select the `lapu` database in phpMyAdmin and run the following SQL, replacing the username:

   ```sql
   UPDATE users SET role = 'admin' WHERE username = 'your_username';
   ```

   Find that account's numeric `id` in the `users` table. Then use the PHP API's admin endpoint to add wallet credit, replacing `<id>` with the account ID:
   `POST http://localhost/lapu/backend/api.php?path=%2Fwallet%2Fadd&user_id=<id>&amount=1000`
   Include `Authorization: Bearer <token>` from browser local storage.

The API connects to MySQL as `root` with an empty password by default. To use different credentials, set the `DB_HOST`, `DB_NAME`, `DB_USER`, and `DB_PASSWORD` environment variables for Apache. Account secrets are encrypted using a key saved in `backend/.lapu-secret`; keep that file safe and persistent.

## Android robot (Pure PHP 8)

The panel, API, and Android robot all run in PHP 8 without Python. To drive an Android emulator or Wi-Fi ADB phone:

1. Install Android Platform-Tools (`adb`) and ensure `adb devices` lists your emulator/device.
2. Generate a device in the panel (`+ Add Lapu` -> `Generate Device`) to get its `code` and `agent_key`.
3. Copy `robot.example.json` to `robot.json` (or pass CLI arguments) and run from `C:\xampp\htdocs\lapu`:

   ```cmd
   C:\xampp\php\php.exe robot.php <adb-serial> <device-code> <agent-key>
   ```

   Or with `robot.json` configured:

   ```cmd
   C:\xampp\php\php.exe robot.php <adb-serial>
   ```

4. Inspect any live app screen (package name, input boxes, buttons, texts) or dry-run a flow in `flows.json` without submitting:

   ```cmd
   C:\xampp\php\php.exe inspect.php <adb-serial>
   C:\xampp\php\php.exe robot.php <adb-serial> --dry airtel login
   ```

Logs and failure screenshots/XML dumps are written to `logs/`.

## API

The PHP API is `backend/api.php`. Requests use JSON bodies for JSON operations and include the route in the `path` query parameter; the browser panel builds these requests automatically. The PHP runtime needs PDO MySQL and OpenSSL enabled (both are included with standard XAMPP PHP installations).
