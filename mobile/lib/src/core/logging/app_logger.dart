import 'package:flutter/foundation.dart';

/// Minimal logger that never prints secrets. Tokens, passwords, codes and QR payloads are redacted before
/// anything is written, and nothing is logged in release builds.
class AppLogger {
  AppLogger._();

  static final _sensitiveKeys = RegExp(
    r'("?(token|password|password_confirmation|code|otp|challenge_id|authorization|payload|ticket_number)"?\s*[:=]\s*)("[^"]*"|[^,}\s]+)',
    caseSensitive: false,
  );
  static final _bearer = RegExp(r'Bearer\s+[A-Za-z0-9|_\-\.]+', caseSensitive: false);

  static String redact(String message) => message
      .replaceAllMapped(_sensitiveKeys, (m) => '${m.group(1)}"[redacted]"')
      .replaceAll(_bearer, 'Bearer [redacted]');

  static void debug(String message) {
    if (kReleaseMode) return;
    debugPrint('[tkt] ${redact(message)}');
  }

  static void warn(String message, [Object? error]) {
    if (kReleaseMode) return;
    debugPrint('[tkt][warn] ${redact(message)}${error != null ? ' — ${redact(error.toString())}' : ''}');
  }
}
