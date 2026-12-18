import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:tkthouse_mobile/src/app.dart';
import 'package:tkthouse_mobile/src/core/providers.dart';
import 'package:tkthouse_mobile/src/core/storage/token_storage.dart';
import 'package:tkthouse_mobile/src/demo/demo_app.dart';
import 'package:tkthouse_mobile/src/demo/demo_backend.dart';
import 'package:tkthouse_mobile/src/features/checkout/application/checkout_controller.dart';
import 'package:tkthouse_mobile/src/features/checkout/data/checkout_draft_store.dart';

const otherLand = 'OTHER LAND — A FRACTURE FESTIVAL';
const goomGum = 'Fracture Presents: Goom Gum';

/// The whole offline demo, as a customer would use it: home → events → event (tickets chosen on the event page) →
/// an ended event → sign in → book with a promo code → payment fails (no ticket) → retry → payment succeeds →
/// digital ticket. Shared by the widget test (fast, on the
/// host) and the integration test (on an Android emulator in CI). [checkpoint] is called at every screen.
Future<void> runDemoTour(WidgetTester tester, DemoBackend backend, {Future<void> Function(String name)? checkpoint}) async {
  Future<void> at(String name) async => checkpoint?.call(name);

  final container = ProviderContainer(
    overrides: [
      appConfigProvider.overrideWithValue(demoConfig),
      tokenStorageProvider.overrideWithValue(MemoryTokenStorage(null)),
      checkoutDraftStoreProvider.overrideWithValue(MemoryCheckoutDraftStore()),
      ...demoOverrides(backend),
    ],
    retry: (_, _) => null,
  );
  addTearDown(container.dispose);
  await tester.pumpWidget(UncontrolledProviderScope(container: container, child: const TktApp()));

  // Home: the DEMO ribbon is on screen.
  await waitFor(tester, find.text('Tonight starts here'));
  expect(find.byWidgetPredicate((w) => w is Banner && w.message == 'DEMO'), findsOneWidget);
  await at('01-home');

  // Events tab → the current event (authentic public content, frozen demo snapshot of its ticket options).
  await tapAndWait(tester, find.text('Events').last, find.text(otherLand));
  await at('02-events');
  await tapAndWait(tester, find.text(otherLand).first, find.byKey(const Key('continue-booking')));
  expect(find.text('Select tickets to continue'), findsOneWidget);
  await at('03-event');
  await scrollIntoView(tester, find.byKey(const Key('demo-notice-snapshot')));
  await at('04-event-tickets');

  // A past event: "Event Ended", no booking button.
  await tester.pageBack();
  await waitFor(tester, find.byKey(const Key('continue-booking')), gone: true);
  await tapAndWait(tester, find.text('Previous'), find.text(goomGum));
  await tapAndWait(tester, find.text(goomGum).first, find.byKey(const Key('booking-closed')));
  expect(find.byKey(const Key('continue-booking')), findsNothing);
  expect(find.text('Event Ended'), findsWidgets);
  await at('05-event-ended');
  await tester.pageBack();
  await waitFor(tester, find.byKey(const Key('booking-closed')), gone: true);
  await tapAndWait(tester, find.text('Upcoming'), find.text(otherLand));

  // Sign in from the Account tab (any password works in the demo).
  await tapAndWait(tester, find.text('Account').last, find.text('Sign in'));
  await tapAndWait(tester, find.text('Sign in').first, find.text('Password').last);
  await at('06-login');
  await tester.enterText(find.byType(TextFormField).at(0), 'demo.customer@example.test');
  await tester.enterText(find.byType(TextFormField).at(1), 'demo-password');
  await tapAndWait(tester, find.widgetWithText(FilledButton, 'Sign in'), find.text('Demo Customer'));
  await at('07-account');

  // Booking: tickets are chosen right on the event page; the sticky bar shows count and subtotal.
  await tapAndWait(tester, find.text('Events').last, find.text(otherLand));
  await tapAndWait(tester, find.text(otherLand).first, find.byKey(const Key('continue-booking')));
  const add = 'Add one VIP - 2 Days Pass ticket';
  await scrollIntoView(tester, find.byTooltip(add));
  await tapAndWait(tester, find.byTooltip(add), find.byKey(const Key('booking-subtotal')));
  expect(find.text('EGP 4,000'), findsWidgets);
  await at('08-event-selected');
  await tapAndWait(tester, find.byKey(const Key('continue-booking')), find.text("Who's booking?"));
  final phone = find.widgetWithText(TextFormField, 'Phone number');
  if (tester.widget<TextFormField>(phone).controller?.text.isEmpty ?? true) await tester.enterText(phone, '1001234567');
  await at('09-buyer');
  await tapAndWait(tester, find.text('Continue'), find.text("Who's going?"));
  await tapAndWait(tester, find.text('Same as buyer').first, find.text('Female'));
  await tester.tap(find.text('Female').first);
  await tester.enterText(find.widgetWithText(TextFormField, 'Instagram or social profile').first, '@demo.customer');
  await settle(tester);
  await at('10-holders');
  await tapAndWait(tester, find.text('Continue'), find.text('Review your booking'));
  expect(find.byKey(const Key('demo-notice-booking')), findsOneWidget);

  // Promo code DEMO10: the (demo) server applies 10 %.
  final promo = find.widgetWithText(TextField, 'Promo code');
  await scrollIntoView(tester, promo, by: find.text('Review your booking'));
  await tester.enterText(promo, DemoBackend.promoCode);
  await tapAndWait(tester, find.text('Apply'), find.text('${DemoBackend.promoCode} applied'));
  await tester.ensureVisible(find.text('${DemoBackend.promoCode} applied'));
  await settle(tester);
  await at('11-review-promo');

  // Payment 1: simulated failure → no ticket.
  final pay = find.textContaining('Pay EGP');
  await tester.ensureVisible(pay);
  await tapAndWait(tester, pay, find.text('Simulate failed payment'));
  await at('12-demo-gateway');
  await tapAndWait(tester, find.text('Simulate failed payment'), find.text('Try again'));
  await at('13-failed');

  // Payment 2: retry → simulated success → confirmation.
  await tapAndWait(tester, find.text('Try again'), find.text('Simulate successful payment'));
  await tapAndWait(tester, find.text('Simulate successful payment'), find.text("You're going!"));
  expect(find.byKey(const Key('demo-notice-payment')), findsOneWidget);
  await at('14-paid');

  // Digital tickets: the new ticket, marked as a demo ticket.
  await tapAndWait(tester, find.text('View my tickets'), find.text('My tickets'));
  await at('15-my-tickets');
  await tapAndWait(tester, find.textContaining('Demo Customer').first, find.byKey(const Key('demo-notice-ticket')));
  await at('16-ticket');
}

/// Pumps frames (real or fake time) until [finder] matches, without waiting for endless animations to stop.
Future<void> waitFor(WidgetTester tester, Finder finder, {Duration timeout = const Duration(seconds: 20), bool gone = false}) async {
  final end = DateTime.now().add(timeout);
  var fakeElapsed = Duration.zero;
  while (_present(finder) == gone) {
    if (DateTime.now().isAfter(end) || fakeElapsed > timeout) {
      final texts = find.byType(Text).evaluate().map((e) => (e.widget as Text).data).whereType<String>().toSet();
      throw TestFailure('Timed out waiting for $finder\nOn screen: $texts');
    }
    await tester.pump(const Duration(milliseconds: 100));
    fakeElapsed += const Duration(milliseconds: 100);
  }
  await tester.pump(const Duration(milliseconds: 300));
}

Future<void> tapAndWait(WidgetTester tester, Finder target, Finder then) async {
  await waitFor(tester, target);
  await tester.ensureVisible(target.first);
  await tester.pump(const Duration(milliseconds: 200));
  await tester.tap(target.first);
  await waitFor(tester, then);
}

/// Scrolls the event page until [target] is built and on screen (its sections are built lazily).
/// [by] is something visible inside the list to drag (default: the event page's scroll view).
Future<void> scrollIntoView(WidgetTester tester, Finder target, {Finder? by}) async {
  final page = by ?? find.descendant(of: find.byType(CustomScrollView), matching: find.byType(Scrollable)).first;
  if (!_present(target)) await waitFor(tester, page);
  final from = _present(target) ? Offset.zero : tester.getCenter(page.first);
  for (var i = 0; i < 40 && !_present(target); i++) {
    await tester.dragFrom(from, const Offset(0, -200));
    await tester.pump(const Duration(milliseconds: 200));
  }
  await waitFor(tester, target);
  await Scrollable.ensureVisible(tester.element(target.first), alignment: 0.4);
  await settle(tester);
}

Future<void> settle(WidgetTester tester) async {
  for (var i = 0; i < 5; i++) {
    await tester.pump(const Duration(milliseconds: 100));
  }
}

bool _present(Finder finder) {
  try {
    return finder.evaluate().isNotEmpty;
  } on StateError {
    return false; // .first/.last of nothing
  }
}
