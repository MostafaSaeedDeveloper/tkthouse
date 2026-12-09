import 'dart:ui' show PlatformDispatcher;

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import 'src/app.dart';
import 'src/core/config/app_config.dart';
import 'src/core/providers.dart';
import 'src/core/router/app_router.dart';
import 'src/demo/demo_backend.dart';
import 'src/demo/demo_payment_browser.dart';
import 'src/features/checkout/application/payment_controller.dart';

/// Run with an environment file, e.g.:
///   flutter run --flavor dev --dart-define-from-file=config/development.json
///   flutter run --flavor demo --dart-define-from-file=config/demo.json      (offline, no server)
/// See docs/mobile/10-native-builds-and-staging.md.
Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();

  // Edge-to-edge (required from Android 15): the app draws behind transparent system bars and pads with SafeArea.
  await SystemChrome.setEnabledSystemUIMode(SystemUiMode.edgeToEdge);
  SystemChrome.setSystemUIOverlayStyle(SystemUiOverlayStyle.light.copyWith(
    statusBarColor: const Color(0x00000000),
    systemNavigationBarColor: const Color(0x00000000),
    systemNavigationBarContrastEnforced: false,
  ));

  // Phones are portrait-only (tickets, QR codes and the booking flow are designed for it); tablets may rotate.
  final views = PlatformDispatcher.instance.views;
  if (views.isNotEmpty) {
    final view = views.first;
    final shortest = view.physicalSize.shortestSide / view.devicePixelRatio;
    if (shortest > 0 && shortest < 600) {
      await SystemChrome.setPreferredOrientations([DeviceOrientation.portraitUp]);
    }
  }

  final AppConfig config;
  try {
    config = AppConfig.fromEnvironment();
  } on StateError catch (e) {
    // A build with a missing or unsafe API address stops here instead of talking to the wrong server.
    runApp(_ConfigErrorApp(message: e.message));
    return;
  }

  final overrides = [appConfigProvider.overrideWithValue(config)];
  if (config.isDemo) {
    final backend = await DemoBackend.load();
    overrides.addAll([
      apiAdapterProvider.overrideWithValue(backend),
      paymentBrowserProvider.overrideWithValue(DemoPaymentBrowser(backend, rootNavigatorKey)),
    ]);
  }

  runApp(ProviderScope(
    overrides: overrides,
    // Failed requests surface an error state with a Retry button instead of silent automatic retries.
    retry: (_, _) => null,
    child: const TktApp(),
  ));
}

class _ConfigErrorApp extends StatelessWidget {
  const _ConfigErrorApp({required this.message});

  final String message;

  @override
  Widget build(BuildContext context) => MaterialApp(
        debugShowCheckedModeBanner: false,
        theme: ThemeData.dark(),
        home: Scaffold(
          body: SafeArea(
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Center(child: Text('This build is not configured.\n\n$message', textAlign: TextAlign.center)),
            ),
          ),
        ),
      );
}
