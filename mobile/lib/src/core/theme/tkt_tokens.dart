import 'package:material_ui/material_ui.dart';

/// TKT House design tokens. Primary yellow and Inter come from the website (public/css/tkt-v2.css:
/// --tkt-primary #FFD200, --tkt-font Inter); surfaces are the dark nightlife palette of the app.
abstract final class TktColors {
  static const primary = Color(0xFFFFD200);
  static const primaryPressed = Color(0xFFF2C500);
  static const onPrimary = Color(0xFF111111);

  static const background = Color(0xFF0A0A0A);
  static const surface = Color(0xFF141414);
  static const surfaceRaised = Color(0xFF1C1C1C);
  static const surfaceHigh = Color(0xFF262626);
  static const line = Color(0x1FFFFFFF); // 12% white
  static const lineStrong = Color(0x33FFFFFF);

  static const text = Color(0xFFFFFFFF);
  static const textSoft = Color(0xFFD4D4D4);
  static const textMuted = Color(0xFF9A9A9A);

  static const success = Color(0xFF34D399);
  static const warning = Color(0xFFFBBF24);
  static const danger = Color(0xFFF87171);
  static const info = Color(0xFF60A5FA);
}

abstract final class TktSpace {
  static const xxs = 4.0;
  static const xs = 8.0;
  static const sm = 12.0;
  static const md = 16.0;
  static const lg = 24.0;
  static const xl = 32.0;
  static const xxl = 48.0;

  /// Horizontal page padding.
  static const page = 20.0;
}

abstract final class TktRadius {
  static const sm = 8.0;
  static const md = 12.0;
  static const lg = 16.0;
  static const xl = 24.0;
  static const pill = 999.0;
}

abstract final class TktDurations {
  static const fast = Duration(milliseconds: 150);
  static const normal = Duration(milliseconds: 250);
}

/// Minimum touch target (Material + Apple HIG).
const double kTktMinTouch = 48;
