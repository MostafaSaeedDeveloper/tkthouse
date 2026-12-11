import 'dart:ui';

import 'package:flutter_riverpod/flutter_riverpod.dart';

/// Selected app language. `null` follows the device language (Arabic or English, else English).
class LocaleController extends Notifier<Locale?> {
  @override
  Locale? build() => null;

  void set(Locale? locale) => state = locale;
}

final localeControllerProvider = NotifierProvider<LocaleController, Locale?>(LocaleController.new);

const supportedLocales = [Locale('en'), Locale('ar')];

Locale resolveLocale(Locale? selected, Locale device) {
  if (selected != null) return selected;
  return device.languageCode == 'ar' ? const Locale('ar') : const Locale('en');
}
