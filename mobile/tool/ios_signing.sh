#!/usr/bin/env bash
# Signing helpers for the manual TestFlight job. Everything comes from CI secrets (environment variables); nothing is
# written into the repository and the temporary keychain is deleted afterwards.
#   import   — distribution certificate (.p12) + App Store provisioning profile into a temporary keychain, and
#              build/ios_signing/ExportOptions.plist for `flutter build ipa`.
#   upload   — uploads the IPA to App Store Connect (TestFlight) with an App Store Connect API key.
#   cleanup  — deletes the temporary keychain, profile and API key file.
set -euo pipefail
cd "$(dirname "$0")/.."
KEYCHAIN="$RUNNER_TEMP/tkt-signing.keychain-db"
case "${1:-}" in
  import)
    KC_PASS=$(uuidgen)
    echo "$APPLE_CERTIFICATE_P12_BASE64" | base64 --decode > "$RUNNER_TEMP/cert.p12"
    security create-keychain -p "$KC_PASS" "$KEYCHAIN"
    security set-keychain-settings -lut 21600 "$KEYCHAIN"
    security unlock-keychain -p "$KC_PASS" "$KEYCHAIN"
    security import "$RUNNER_TEMP/cert.p12" -P "$APPLE_CERTIFICATE_PASSWORD" -A -t cert -f pkcs12 -k "$KEYCHAIN"
    security set-key-partition-list -S apple-tool:,apple: -k "$KC_PASS" "$KEYCHAIN" >/dev/null
    security list-keychain -d user -s "$KEYCHAIN" $(security list-keychains -d user | tr -d '"')
    rm -f "$RUNNER_TEMP/cert.p12"
    mkdir -p "$HOME/Library/MobileDevice/Provisioning Profiles" build/ios_signing
    PROFILE="$RUNNER_TEMP/profile.mobileprovision"
    echo "$APPLE_PROVISIONING_PROFILE_BASE64" | base64 --decode > "$PROFILE"
    UUID=$(security cms -D -i "$PROFILE" | plutil -extract UUID raw -)
    NAME=$(security cms -D -i "$PROFILE" | plutil -extract Name raw -)
    cp "$PROFILE" "$HOME/Library/MobileDevice/Provisioning Profiles/$UUID.mobileprovision"
    cat > build/ios_signing/ExportOptions.plist <<PLIST
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
  <key>method</key><string>app-store-connect</string>
  <key>teamID</key><string>$APPLE_TEAM_ID</string>
  <key>signingStyle</key><string>manual</string>
  <key>signingCertificate</key><string>Apple Distribution</string>
  <key>provisioningProfiles</key><dict><key>com.tkthouse.app</key><string>$NAME</string></dict>
  <key>uploadSymbols</key><true/>
</dict></plist>
PLIST
    # Release signing settings for this build only (the committed project stays on automatic/no signing).
    export FLUTTER_XCODE_DEVELOPMENT_TEAM="$APPLE_TEAM_ID"
    echo "FLUTTER_XCODE_DEVELOPMENT_TEAM=$APPLE_TEAM_ID" >> "$GITHUB_ENV"
    echo "FLUTTER_XCODE_CODE_SIGN_STYLE=Manual" >> "$GITHUB_ENV"
    echo "FLUTTER_XCODE_PROVISIONING_PROFILE_SPECIFIER=$NAME" >> "$GITHUB_ENV"
    echo "FLUTTER_XCODE_CODE_SIGN_IDENTITY=Apple Distribution" >> "$GITHUB_ENV"
    ;;
  upload)
    IPA="$2"
    mkdir -p "$HOME/.appstoreconnect/private_keys"
    echo "$ASC_PRIVATE_KEY_BASE64" | base64 --decode > "$HOME/.appstoreconnect/private_keys/AuthKey_${ASC_KEY_ID}.p8"
    xcrun altool --upload-app --type ios --file "$IPA" --apiKey "$ASC_KEY_ID" --apiIssuer "$ASC_ISSUER_ID"
    ;;
  cleanup)
    security delete-keychain "$KEYCHAIN" 2>/dev/null || true
    rm -rf "$HOME/.appstoreconnect/private_keys" "$HOME/Library/MobileDevice/Provisioning Profiles"/*.mobileprovision build/ios_signing
    ;;
  *) echo "usage: $0 import|upload <ipa>|cleanup" >&2; exit 2 ;;
esac
