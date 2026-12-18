import 'package:flutter_riverpod/misc.dart' show Override;

import '../core/config/app_config.dart';
import '../core/providers.dart';
import '../core/router/app_router.dart';
import '../features/checkout/application/payment_controller.dart';
import 'demo_backend.dart';
import 'demo_payment_browser.dart';

/// The offline demo's configuration (same values as config/demo.json).
const demoConfig = AppConfig(environment: AppEnvironment.demo, apiBaseUrl: 'https://demo.invalid/api/v1', websiteUrl: 'https://demo.invalid');

/// Replaces the network with [backend] and the payment browser with the simulated payment sheet.
List<Override> demoOverrides(DemoBackend backend) => [
      apiAdapterProvider.overrideWithValue(backend),
      paymentBrowserProvider.overrideWithValue(DemoPaymentBrowser(backend, rootNavigatorKey)),
    ];
