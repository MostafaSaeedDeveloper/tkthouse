#!/usr/bin/env bash
# Installs the RELEASE demo APK on the running emulator/device, launches it and checks it stays up.
# Usage: tool/device_smoke.sh path/to/app-demo-release.apk out_dir
set -euo pipefail
apk="$1"; out="${2:-build/device_smoke}"
pkg=com.tkthouse.app.demo
mkdir -p "$out"
adb wait-for-device
adb shell getprop ro.build.version.release | sed 's/^/Android /' | tee "$out/device.txt"
adb shell getprop ro.product.model | tee -a "$out/device.txt"
adb uninstall "$pkg" >/dev/null 2>&1 || true
adb install -r "$apk" | tee "$out/install.txt"
adb shell pm list packages | grep "^package:$pkg$" >/dev/null && echo "INSTALLED $pkg" | tee -a "$out/result.txt"
adb logcat -c
adb shell monkey -p "$pkg" -c android.intent.category.LAUNCHER 1 >/dev/null

# Condition-based waits (no fixed sleep): first frame drawn ("Displayed <pkg>/..."), up to 90 s on a slow emulator ...
displayed=""
for _ in $(seq 1 90); do
  if adb logcat -d -s ActivityTaskManager:I ActivityManager:I 2>/dev/null | grep -E "Displayed $pkg/" >/dev/null; then displayed=yes; break; fi
  sleep 1
done
[ -n "$displayed" ] || { adb logcat -d > "$out/logcat.txt" || true; echo "NO FIRST FRAME within 90 s" | tee -a "$out/result.txt"; exit 1; }
# ... then a stability window: the same process must stay alive for 15 consecutive checks (a crash restarts or ends it).
pid="$(adb shell pidof "$pkg" | tr -d '\r' || true)"
for _ in $(seq 1 15); do
  now="$(adb shell pidof "$pkg" | tr -d '\r' || true)"
  if [ -z "$now" ] || [ "$now" != "$pid" ]; then pid=""; break; fi
  sleep 1
done
adb exec-out screencap -p > "$out/launch.png"
adb logcat -d > "$out/logcat.txt" || true
if [ -z "$pid" ]; then echo "NOT RUNNING (or restarted) during the 15 s stability window" | tee -a "$out/result.txt"; exit 1; fi
if grep -qE "FATAL EXCEPTION|Force finishing activity $pkg" "$out/logcat.txt"; then
  echo "CRASH in logcat" | tee -a "$out/result.txt"; exit 1
fi
adb shell dumpsys activity activities | grep -m1 -E "topResumedActivity|mResumedActivity" | tee "$out/resumed.txt"
grep -q "$pkg" "$out/resumed.txt" || { echo "NOT in foreground" | tee -a "$out/result.txt"; exit 1; }
echo "LAUNCHED pid=$pid, foreground, no crash" | tee -a "$out/result.txt"
