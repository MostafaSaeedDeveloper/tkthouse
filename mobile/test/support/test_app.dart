import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_riverpod/misc.dart' show Override;
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:tkthouse_mobile/src/app.dart';
import 'package:tkthouse_mobile/src/core/config/app_config.dart';
import 'package:tkthouse_mobile/src/core/locale/locale_controller.dart';
import 'package:tkthouse_mobile/src/core/network/api_client.dart';
import 'package:tkthouse_mobile/src/core/providers.dart';
import 'package:tkthouse_mobile/src/core/storage/token_storage.dart';
import 'package:tkthouse_mobile/src/features/checkout/application/checkout_controller.dart';
import 'package:tkthouse_mobile/src/features/checkout/application/payment_browser.dart';
import 'package:tkthouse_mobile/src/features/checkout/application/payment_controller.dart';
import 'package:tkthouse_mobile/src/features/checkout/data/checkout_draft_store.dart';

import 'fake_api.dart';

const testConfig = AppConfig(environment: AppEnvironment.development, apiBaseUrl: 'http://api.test/api/v1', websiteUrl: 'http://web.test');

/// Pumps the whole app (router, theme, localization) against a [FakeApiAdapter]. No real network.
Future<ProviderContainer> pumpTktApp(
  WidgetTester tester, {
  required FakeApiAdapter api,
  String? token,
  Locale? locale,
  Size size = const Size(390, 844),
  CheckoutDraftStore? draftStore,
  PaymentBrowser? browser,
  List<Override> extraOverrides = const [],
}) async {
  tester.view.physicalSize = size * 2;
  tester.view.devicePixelRatio = 2;
  addTearDown(tester.view.reset);

  final storage = MemoryTokenStorage(token);
  final container = ProviderContainer(
    overrides: [
      appConfigProvider.overrideWithValue(testConfig),
      tokenStorageProvider.overrideWithValue(storage),
      checkoutDraftStoreProvider.overrideWithValue(draftStore ?? MemoryCheckoutDraftStore()),
      paymentBrowserProvider.overrideWithValue(browser ?? FakePaymentBrowser()),
      ...extraOverrides,
      apiClientProvider.overrideWith((ref) {
        final client = ApiClient(
          baseUrl: testConfig.apiBaseUrl,
          tokenStorage: storage,
          languageCode: () => ref.read(currentLanguageProvider),
          dio: Dio()..httpClientAdapter = api,
        );
        ref.onDispose(client.dispose);
        return client;
      }),
    ],
    retry: (_, _) => null,
  );
  addTearDown(container.dispose);
  if (locale != null) container.read(localeControllerProvider.notifier).set(locale);

  await tester.pumpWidget(UncontrolledProviderScope(container: container, child: const TktApp()));
  await tester.pump(); // splash post-frame restore()
  await tester.pump(const Duration(milliseconds: 700));
  await tester.pumpAndSettle();
  return container;
}

/// Standard public endpoints for the home screen.
void stubHome(FakeApiAdapter api) {
  api.on('GET events/featured', {'data': [eventJson(id: 1, slug: 'featured-fest', name: 'Featured Fest')]});
  api.on('GET events', page([eventJson(id: 2, slug: 'synthetic-night', name: 'Synthetic Night')]));
}

/// Records the payment pages the app opened instead of launching a browser.
class FakePaymentBrowser implements PaymentBrowser {
  final List<Uri> opened = [];
  bool succeed = true;

  @override
  bool returnsWhenClosed = false;

  @override
  Future<bool> open(Uri url) async {
    opened.add(url);
    return succeed;
  }
}
