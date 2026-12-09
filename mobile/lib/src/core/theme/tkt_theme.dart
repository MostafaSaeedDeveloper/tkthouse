import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import 'tkt_tokens.dart';

/// Material 3 theme adapted to the TKT House brand. Dark only: the brand is black/charcoal with yellow accents.
class TktTheme {
  TktTheme._();

  static ThemeData dark({required bool arabic}) {
    final family = arabic ? 'Cairo' : 'Inter';
    const fallback = ['Inter', 'Cairo'];

    final scheme = const ColorScheme.dark(
      primary: TktColors.primary,
      onPrimary: TktColors.onPrimary,
      secondary: TktColors.primary,
      onSecondary: TktColors.onPrimary,
      surface: TktColors.surface,
      onSurface: TktColors.text,
      surfaceContainerLowest: TktColors.background,
      surfaceContainerLow: TktColors.surface,
      surfaceContainer: TktColors.surfaceRaised,
      surfaceContainerHigh: TktColors.surfaceHigh,
      onSurfaceVariant: TktColors.textMuted,
      outline: TktColors.lineStrong,
      outlineVariant: TktColors.line,
      error: TktColors.danger,
      onError: TktColors.onPrimary,
    );

    final base = ThemeData(useMaterial3: true, colorScheme: scheme, brightness: Brightness.dark, fontFamily: family, fontFamilyFallback: fallback);
    final text = _textTheme(base.textTheme, family);

    return base.copyWith(
      scaffoldBackgroundColor: TktColors.background,
      textTheme: text,
      appBarTheme: AppBarTheme(
        backgroundColor: TktColors.background,
        foregroundColor: TktColors.text,
        surfaceTintColor: Colors.transparent,
        elevation: 0,
        scrolledUnderElevation: 0,
        centerTitle: false,
        systemOverlayStyle: SystemUiOverlayStyle.light,
        titleTextStyle: text.titleLarge,
      ),
      cardTheme: CardThemeData(
        color: TktColors.surface,
        surfaceTintColor: Colors.transparent,
        elevation: 0,
        margin: EdgeInsets.zero,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(TktRadius.lg),
          side: const BorderSide(color: TktColors.line),
        ),
      ),
      dividerTheme: const DividerThemeData(color: TktColors.line, thickness: 1, space: 1),
      inputDecorationTheme: InputDecorationTheme(
        filled: true,
        fillColor: TktColors.surfaceRaised,
        contentPadding: const EdgeInsets.symmetric(horizontal: TktSpace.md, vertical: 16),
        hintStyle: text.bodyLarge?.copyWith(color: TktColors.textMuted),
        labelStyle: text.bodyMedium?.copyWith(color: TktColors.textMuted),
        floatingLabelStyle: text.bodyMedium?.copyWith(color: TktColors.primary),
        errorStyle: text.bodySmall?.copyWith(color: TktColors.danger),
        border: _inputBorder(TktColors.line),
        enabledBorder: _inputBorder(TktColors.line),
        focusedBorder: _inputBorder(TktColors.primary, width: 1.5),
        errorBorder: _inputBorder(TktColors.danger),
        focusedErrorBorder: _inputBorder(TktColors.danger, width: 1.5),
      ),
      filledButtonTheme: FilledButtonThemeData(
        style: FilledButton.styleFrom(
          backgroundColor: TktColors.primary,
          foregroundColor: TktColors.onPrimary,
          disabledBackgroundColor: TktColors.surfaceHigh,
          disabledForegroundColor: TktColors.textMuted,
          minimumSize: const Size(kTktMinTouch, 52),
          textStyle: text.labelLarge,
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(TktRadius.md)),
        ),
      ),
      outlinedButtonTheme: OutlinedButtonThemeData(
        style: OutlinedButton.styleFrom(
          foregroundColor: TktColors.text,
          minimumSize: const Size(kTktMinTouch, 52),
          side: const BorderSide(color: TktColors.lineStrong),
          textStyle: text.labelLarge,
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(TktRadius.md)),
        ),
      ),
      textButtonTheme: TextButtonThemeData(
        style: TextButton.styleFrom(
          foregroundColor: TktColors.primary,
          minimumSize: const Size(kTktMinTouch, kTktMinTouch),
          textStyle: text.labelLarge,
        ),
      ),
      chipTheme: ChipThemeData(
        backgroundColor: TktColors.surfaceRaised,
        selectedColor: TktColors.primary,
        labelStyle: text.labelMedium?.copyWith(color: TktColors.text),
        secondaryLabelStyle: text.labelMedium?.copyWith(color: TktColors.onPrimary),
        side: const BorderSide(color: TktColors.line),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(TktRadius.pill)),
        showCheckmark: false,
        padding: const EdgeInsets.symmetric(horizontal: TktSpace.sm, vertical: TktSpace.xs),
      ),
      navigationBarTheme: NavigationBarThemeData(
        backgroundColor: TktColors.surface,
        surfaceTintColor: Colors.transparent,
        indicatorColor: TktColors.primary.withValues(alpha: 0.16),
        height: 68,
        labelTextStyle: WidgetStateProperty.resolveWith((states) => text.labelSmall?.copyWith(
              color: states.contains(WidgetState.selected) ? TktColors.primary : TktColors.textMuted,
              fontWeight: states.contains(WidgetState.selected) ? FontWeight.w700 : FontWeight.w500,
            )),
        iconTheme: WidgetStateProperty.resolveWith((states) => IconThemeData(
              color: states.contains(WidgetState.selected) ? TktColors.primary : TktColors.textMuted,
            )),
      ),
      bottomSheetTheme: const BottomSheetThemeData(
        backgroundColor: TktColors.surface,
        surfaceTintColor: Colors.transparent,
        showDragHandle: true,
        dragHandleColor: TktColors.lineStrong,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(TktRadius.xl))),
      ),
      snackBarTheme: SnackBarThemeData(
        backgroundColor: TktColors.surfaceHigh,
        contentTextStyle: text.bodyMedium,
        behavior: SnackBarBehavior.floating,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(TktRadius.md)),
      ),
      progressIndicatorTheme: const ProgressIndicatorThemeData(color: TktColors.primary),
    );
  }

  static OutlineInputBorder _inputBorder(Color color, {double width = 1}) => OutlineInputBorder(
        borderRadius: BorderRadius.circular(TktRadius.md),
        borderSide: BorderSide(color: color, width: width),
      );

  static TextTheme _textTheme(TextTheme base, String family) {
    TextStyle? s(TextStyle? t, double size, FontWeight w, {double? height, double spacing = 0, Color color = TktColors.text}) =>
        t?.copyWith(fontFamily: family, fontSize: size, fontWeight: w, height: height, letterSpacing: spacing, color: color);

    return base.copyWith(
      displaySmall: s(base.displaySmall, 34, FontWeight.w800, height: 1.1, spacing: -0.8),
      headlineMedium: s(base.headlineMedium, 28, FontWeight.w800, height: 1.15, spacing: -0.6),
      headlineSmall: s(base.headlineSmall, 22, FontWeight.w700, height: 1.2, spacing: -0.3),
      titleLarge: s(base.titleLarge, 19, FontWeight.w700, height: 1.25, spacing: -0.2),
      titleMedium: s(base.titleMedium, 16, FontWeight.w600, height: 1.3),
      titleSmall: s(base.titleSmall, 14, FontWeight.w600, height: 1.3),
      bodyLarge: s(base.bodyLarge, 16, FontWeight.w400, height: 1.5, color: TktColors.textSoft),
      bodyMedium: s(base.bodyMedium, 14, FontWeight.w400, height: 1.45, color: TktColors.textSoft),
      bodySmall: s(base.bodySmall, 12, FontWeight.w400, height: 1.4, color: TktColors.textMuted),
      labelLarge: s(base.labelLarge, 15, FontWeight.w700, spacing: 0.1),
      labelMedium: s(base.labelMedium, 13, FontWeight.w600),
      labelSmall: s(base.labelSmall, 11, FontWeight.w600, spacing: 0.4),
    );
  }
}
