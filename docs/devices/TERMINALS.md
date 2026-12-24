# Terminals

Devices is the hub for Hikvision terminals. Enroll, block, and terminal users stay. Do not change tokens, throttles, CSRF exceptions, or payload handling.

Door wiring, which scans count, and what must not change on the machines: `docs/devices/IN-OUT-MACHINES.md`. The IN terminal and the OUT terminal are separate devices. `HIKVISION_IN_*` is the in reader. `HIKVISION_OUT_*` is the out reader. Each keeps its own register id, host, and login. Face capture reads each terminal’s `CaptureFaceData` capabilities: some accept `url`, others only `binary`. A person who has punched in is a blocklist user on the OUT terminal until an approved gate pass or the minutes-before-out window, when they become a normal user again. See `docs/attendance/GATE-PASS.md`.

## Code

- `app/Http/Controllers/Operations/DeviceController.php`
- `app/Http/Controllers/Operations/DeviceEventController.php`
- `app/Http/Controllers/Operations/HikvisionEventController.php`
- `app/Services/Devices/DeviceSync.php`
- `app/Services/Devices/EmployeePush.php` (Hikvision ISAPI)
- Public routes: `device-events`, `hikvision-events/{token}`
- Brand: Register ID starting `HIK` = Hikvision ISAPI

## Menu

The authenticated device screens stay behind `devices.manage`. Device Administrator keeps employee view plus devices. Manager and Accounts do not gain this menu. Map: `docs/roles/NAV-PERMISSIONS.md`.

## PWA

The service worker must not intercept `device-events` or `hikvision-events`. See `docs/prompts/HRMS-PWA.md`.

## Visual

The device list and device detail may use liquid-glass chrome. Credential enroll and the local PC start/stop actions stay on solid buttons with the same routes.

Add, view, and edit use the same two sections: Terminal (name, place, machine role) and Connection (register ID, office IP, IP address, port, username, password). Model, serial, and a manual status are not on that form. Status comes from the live check. View, edit, and delete stay on the devices page. Save and delete do not reload the layout.

**Sync between devices** copies users, faces, and fingerprints from one Hikvision terminal to another in batches on the same page. Source and target sit on one row with a swap. Scope and mode sit on the next row. A person counts as synced only after the chosen face or fingerprints were written. A missing face or fingerprint is a failure, and the card shows that person. Dismissed terminal users are not copied. The face is sent as a picture with no model, so the target builds its own model. After the write, the target keeps the current door type with SetUp. A finished run with no failures shows a success message on the card and in the toast. A run with failures shows the copied and failed counts. Do not point a preview at the live door addresses. Door rules stay in `docs/devices/IN-OUT-MACHINES.md`.
