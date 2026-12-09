import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import 'src/app.dart';
import 'src/core/config/app_config.dart';
import 'src/core/providers.dart';

/// Run with an environment file, e.g.:
///   flutter run --dart-define-from-file=config/development.json
void main() {
  WidgetsFlutterBinding.ensureInitialized();
  SystemChrome.setSystemUIOverlayStyle(SystemUiOverlayStyle.light);

  final config = AppConfig.fromEnvironment();

  runApp(ProviderScope(
    overrides: [appConfigProvider.overrideWithValue(config)],
    // Failed requests surface an error state with a Retry button instead of silent automatic retries.
    retry: (_, _) => null,
    child: const TktApp(),
  ));
}
