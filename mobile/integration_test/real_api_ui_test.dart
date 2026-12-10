import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:integration_test/integration_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:tkthouse_mobile/src/app.dart';
import 'package:tkthouse_mobile/src/core/config/app_config.dart';
import 'package:tkthouse_mobile/src/core/providers.dart';
import 'package:tkthouse_mobile/src/core/storage/token_storage.dart';
import 'package:tkthouse_mobile/src/features/checkout/application/payment_browser.dart';
import 'package:tkthouse_mobile/src/features/checkout/application/checkout_controller.dart' show checkoutDraftStoreProvider;
import 'package:tkthouse_mobile/src/features/checkout/application/payment_controller.dart' show paymentBrowserProvider;
import 'package:tkthouse_mobile/src/features/checkout/data/checkout_draft_store.dart';

import '../test/support/demo_tour.dart' show scrollIntoView, settle, tapAndWait, waitFor;
import '../test/support/fake_gateway_payer.dart';

/// The customer journey through the REAL UI against a REAL Laravel server (isolated, synthetic data, fake gateway):
///   sign in → event → choose tickets → buyer → holder → review + promo → pay → confirmation → ticket.
/// Run on an emulator with the dev flavor and the local server (tool/real_api/serve_local_api.sh, APP_URL reachable
/// from the emulator):
///   flutter drive --flavor dev --dart-define-from-file=config/development.json \
///     --driver=test_driver/integration_test.dart --target=integration_test/real_api_ui_test.dart
///
/// The payment page is completed by [_FakeGatewayCustomer] (HTTP, like a customer tapping "Pay" on the website's
/// fake gateway page). The app itself is unchanged: it only learns the result from the server's payment status.
void main() {
  final binding = IntegrationTestWidgetsFlutterBinding.ensureInitialized();

  testWidgets('real API booking journey on device', (tester) async {
    final config = AppConfig.fromEnvironment();
    expect(config.environment, AppEnvironment.development, reason: 'real-API UI runs only against a local/isolated server');
    var shots = 0;
    Future<void> at(String name) async {
      if (shots++ == 0) await binding.convertFlutterSurfaceToImage();
      await tester.pump(const Duration(milliseconds: 300));
      await binding.takeScreenshot('real-$name');
    }

    final container = ProviderContainer(
      overrides: [
        appConfigProvider.overrideWithValue(config),
        tokenStorageProvider.overrideWithValue(MemoryTokenStorage(null)),
        checkoutDraftStoreProvider.overrideWithValue(MemoryCheckoutDraftStore()),
        paymentBrowserProvider.overrideWithValue(_FakeGatewayCustomer()),
      ],
      retry: (_, _) => null,
    );
    addTearDown(container.dispose);
    await tester.pumpWidget(UncontrolledProviderScope(container: container, child: const TktApp()));
    await waitFor(tester, find.text('Midnight Frequencies (Staging)'), timeout: const Duration(seconds: 40));
    await at('01-home');

    await tapAndWait(tester, find.text('Account').last, find.text('Sign in'));
    await tapAndWait(tester, find.text('Sign in').first, find.text('Password').last);
    await tester.enterText(find.byType(TextFormField).at(0), 'qa.customer@example.test');
    await tester.enterText(find.byType(TextFormField).at(1), 'StagingDemo123!');
    await tapAndWait(tester, find.widgetWithText(FilledButton, 'Sign in'), find.text('QA Customer'));
    await at('02-account');

    await tapAndWait(tester, find.text('Events').last, find.text('Midnight Frequencies (Staging)'));
    await tapAndWait(tester, find.text('Midnight Frequencies (Staging)').first, find.byKey(const Key('continue-booking')));
    const add = 'Add one General Admission ticket';
    await scrollIntoView(tester, find.byTooltip(add));
    await tapAndWait(tester, find.byTooltip(add), find.byKey(const Key('booking-subtotal')));
    expect(find.text('EGP 850'), findsWidgets); // the server's price
    await at('03-event-selected');

    await tapAndWait(tester, find.byKey(const Key('continue-booking')), find.text("Who's booking?"));
    await at('04-buyer');
    await tapAndWait(tester, find.text('Continue'), find.text("Who's going?"));
    await tapAndWait(tester, find.text('Same as buyer').first, find.text('Male'));
    await tester.tap(find.text('Male').first);
    await tester.enterText(find.widgetWithText(TextFormField, 'Instagram or social profile').first, 'https://instagram.com/qa.customer');
    await settle(tester);
    await at('05-holder');
    await tapAndWait(tester, find.text('Continue'), find.text('Review your booking'));

    final promo = find.widgetWithText(TextField, 'Promo code');
    await scrollIntoView(tester, promo, by: find.text('Review your booking'));
    await tester.enterText(promo, 'STAGING10');
    await tapAndWait(tester, find.text('Apply'), find.text('STAGING10 applied'));
    await at('06-review');

    final pay = find.textContaining('Pay EGP');
    await tester.ensureVisible(pay);
    await tapAndWait(tester, pay, find.text("You're going!"));
    await at('07-paid');

    await tapAndWait(tester, find.text('View my tickets'), find.text('My tickets'));
    await waitFor(tester, find.textContaining('QA Customer'));
    await at('08-my-tickets');
    await tapAndWait(tester, find.textContaining('QA Customer').first, find.byKey(const Key('ticket-qr')));
    expect(find.byKey(const Key('ticket-pdf')), findsOneWidget);
    await at('09-ticket');
  });
}

/// Stands in for the browser: completes the website's FAKE gateway page with "paid". Never a real gateway.
class _FakeGatewayCustomer implements PaymentBrowser {
  @override
  bool get returnsWhenClosed => true;

  @override
  Future<bool> open(Uri url) async {
    try {
      await payInBrowser(url, 'paid');
    } catch (e, st) {
      // The app shows any browser error generically; print the real cause into the device log for CI.
      debugPrint('FAKE-GATEWAY-CUSTOMER failed for $url: $e\n$st');
      rethrow;
    }
    return true;
  }
}
