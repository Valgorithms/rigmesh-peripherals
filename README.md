# rigmesh-peripherals

WAN- and LAN-ready remote peripheral sharing for `rigmesh` (mouse, keyboard, virtual gamepad, and opt-in clipboard) with:

- **Split capability scopes** (`input_pointer`, `input_keyboard`, `input_gamepad`, `input_clipboard`) enforced by `SharePolicy` and `TrustStore`.
- **Default-closed security:** TCP LAN requires `networkEnabled`; UDP direct (`wan_direct`) and blind relay (`wan_relayed`) require `wanEnabled`; clipboard sync is disabled by default and capped at 64 KiB; raw clipboard contents are never written to logs or summaries.
- **Anti-stuck-input safety:** `InputStateTracker` tracks held USB HID keys, mouse buttons, and gamepad slots per peer and automatically emits `release_all` on focus switch, lease expiry, peer revocation, disconnect, emergency stop, or panic chord (`Ctrl+Alt+ScrollLock`).
- **Time-boxed leases & co-op gamepads:** `InputLeaseManager` enforces an exclusive keyboard/pointer focus lock while allowing up to 4 concurrent gamepad slots (`0..3`).
- **Cross-OS C11 HID bridge (`native/hid_bridge/`):**
  - Linux: `<linux/uinput.h>` backend (live kernel injection requires `/dev/uinput` permissions — `untested` in unprivileged CI containers; `--dry-run --self-test` is `measured`).
  - Windows: Win32 `SendInput()` mouse/keyboard backend (live desktop injection is `untested` in headless CI; `--dry-run --self-test` is `measured`; live virtual gamepad requires a separate ViGEmBus driver — `untested`).

## Provenance

Offline PHPUnit tests, loopback TCP/UDP/relay tests, and CMake `--dry-run --self-test` checks are `measured`. Live desktop input injection (`/dev/uinput`, Win32 `SendInput()`, ViGEmBus) and real public-Internet NAT traversal are `untested`.
