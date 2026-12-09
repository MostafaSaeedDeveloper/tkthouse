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
adb shell pm list packages | grep -q "^package:$pkg$" && echo "INSTALLED $pkg" | tee -a "$out/result.txt"
adb logcat -c
adb shell monkey -p "$pkg" -c android.intent.category.LAUNCHER 1 >/dev/null
sleep 25
adb exec-out screencap -p > "$out/launch.png"
pid="$(adb shell pidof "$pkg" | tr -d '\r' || true)"
adb logcat -d > "$out/logcat.txt" || true
if [ -z "$pid" ]; then echo "NOT RUNNING after launch" | tee -a "$out/result.txt"; exit 1; fi
if grep -E "FATAL EXCEPTION|Force finishing activity $pkg" "$out/logcat.txt" | grep -q .; then
  echo "CRASH in logcat" | tee -a "$out/result.txt"; exit 1
fi
adb shell dumpsys activity activities | grep -m1 -E "topResumedActivity|mResumedActivity" | tee "$out/resumed.txt"
grep -q "$pkg" "$out/resumed.txt" || { echo "NOT in foreground" | tee -a "$out/result.txt"; exit 1; }
echo "LAUNCHED pid=$pid, foreground, no crash" | tee -a "$out/result.txt"
