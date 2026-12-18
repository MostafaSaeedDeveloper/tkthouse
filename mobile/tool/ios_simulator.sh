#!/usr/bin/env bash
# iOS Simulator helpers for CI (macOS only).
#   tool/ios_simulator.sh boot                          → boots the newest available iPhone simulator, prints its UDID
#   tool/ios_simulator.sh smoke <udid> <Runner.app> <out_dir>
#                                                      → installs + launches the app, waits for it to run, then checks it
#                                                        stays up for 15 s, saves a screenshot and the app's log lines.
set -euo pipefail

case "${1:-}" in
  boot)
    UDID=$(xcrun simctl list devices available -j | python3 -c '
import json, re, sys
devices = json.load(sys.stdin)["devices"]
best = None
for runtime, items in devices.items():
    m = re.search(r"iOS-(\d+)-(\d+)", runtime)
    if not m:
        continue
    version = (int(m.group(1)), int(m.group(2)))
    for d in items:
        if d.get("isAvailable") and d["name"].startswith("iPhone") and "SE" not in d["name"]:
            key = (version, d["name"])
            if best is None or key > best[0]:
                best = (key, d["udid"])
if not best:
    sys.exit("no available iPhone simulator")
print(best[1])
')
    xcrun simctl boot "$UDID" >/dev/null 2>&1 || true
    xcrun simctl bootstatus "$UDID" -b >/dev/null
    echo "$UDID"
    ;;
  smoke)
    UDID="$2"; APP="$3"; OUT="$4"
    mkdir -p "$OUT"
    BUNDLE=$(/usr/libexec/PlistBuddy -c 'Print :CFBundleIdentifier' "$APP/Info.plist")
    xcrun simctl install "$UDID" "$APP"
    echo "INSTALLED $BUNDLE" | tee "$OUT/result.txt"
    xcrun simctl spawn "$UDID" log stream --style compact --predicate "process == \"Runner\"" > "$OUT/app.log" 2>&1 &
    LOGPID=$!
    LAUNCH=$(xcrun simctl launch "$UDID" "$BUNDLE")
    echo "LAUNCH $LAUNCH" | tee -a "$OUT/result.txt"
    PID=${LAUNCH##*: }
    # Condition-based (no fixed sleep): the launched process must appear, then stay the same process for a 15 s
    # stability window (a crash removes it; a relaunch changes the pid). `ps -p` reads one pid: no pipe, no SIGPIPE.
    up=""
    for _ in $(seq 1 60); do
      if xcrun simctl spawn "$UDID" launchctl list > "$OUT/launchctl.txt" 2>/dev/null && grep "UIKitApplication:$BUNDLE" "$OUT/launchctl.txt" >/dev/null; then up=yes; break; fi
      sleep 1
    done
    stable=""
    if [ -n "$up" ]; then
      stable=yes
      for _ in $(seq 1 15); do
        if ! ps -p "$PID" >/dev/null 2>&1; then stable=""; break; fi
        sleep 1
      done
    fi
    if [ -n "$stable" ]; then
      echo "RUNNING: same process (pid $PID) alive through a 15 s stability window, no crash" | tee -a "$OUT/result.txt"
    else
      echo "NOT RUNNING (never appeared within 60 s, or exited during the stability window)" | tee -a "$OUT/result.txt"; kill $LOGPID || true; exit 1
    fi
    xcrun simctl io "$UDID" screenshot "$OUT/launch.png"
    xcrun simctl getenv "$UDID" SIMULATOR_RUNTIME_VERSION > "$OUT/runtime.txt" 2>/dev/null || true
    xcrun simctl list devices booted > "$OUT/device.txt"
    kill $LOGPID || true
    ;;
  *)
    echo "usage: $0 boot | smoke <udid> <Runner.app> <out_dir>" >&2; exit 2 ;;
esac
