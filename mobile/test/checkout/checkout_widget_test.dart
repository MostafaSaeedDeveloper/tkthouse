import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:tkthouse_mobile/src/core/router/app_router.dart';
import 'package:tkthouse_mobile/src/features/checkout/data/checkout_draft_store.dart';

import '../support/fake_api.dart';
import '../support/test_app.dart';
import 'checkout_fakes.dart';

const slug = 'synthetic-night';

FakeApiAdapter checkoutApi({bool approval = false}) {
  final api = FakeApiAdapter()
    ..on('GET events/$slug', eventDetailsJson(ticketTypes: [ticketTypeJson(), ticketTypeJson(id: 2, name: 'Couple', price: '1200.00', couple: true)], approval: approval));
  stubHome(api);
  return api;
}

/// Tickets are chosen on the event page; "Continue Booking" opens checkout at the buyer step.
Future<void> openCheckout(WidgetTester tester, dynamic container) async {
  container.read(routerProvider).go(Routes.event(slug));
  await tester.pumpAndSettle();
}

final pageScroll = find.descendant(of: find.byType(CustomScrollView), matching: find.byType(Scrollable)).first;

Future<void> scrollTo(WidgetTester tester, Finder target) async {
  await tester.scrollUntilVisible(target, 200, scrollable: pageScroll);
  await Scrollable.ensureVisible(tester.element(target), alignment: 0.5);
  await tester.pumpAndSettle();
}

Future<void> addTicket(WidgetTester tester, String tooltip, {int times = 1}) async {
  for (var i = 0; i < times; i++) {
    await scrollTo(tester, find.byTooltip(tooltip));
    await tester.tap(find.byTooltip(tooltip));
    await tester.pump();
  }
  await tester.pump(const Duration(milliseconds: 400));
  await tester.pumpAndSettle();
}

Future<void> continueBooking(WidgetTester tester) async {
  await tester.tap(find.byKey(const Key('continue-booking')));
  await tester.pumpAndSettle();
}

Finder field(String label) => find.widgetWithText(TextFormField, label);

void main() {
  testWidgets('guest books and pays: tickets → details → code → holders → review → hosted page → confirmation', (tester) async {
    final api = checkoutApi();
    final server = FakeCheckoutServer(api);
    final browser = FakePaymentBrowser();
    final store = MemoryCheckoutDraftStore();
    final container = await pumpTktApp(tester, api: api, browser: browser, draftStore: store, size: const Size(390, 1700));
    await openCheckout(tester, container);

    // 1. Tickets, on the event page: the subtotal shown is the server's quote (fees come later, at review).
    await addTicket(tester, 'Add one General ticket', times: 2);
    expect(tester.widget<Text>(find.byKey(const Key('booking-subtotal'))).data, 'EGP 1,500');
    expect(tester.widget<Text>(find.byKey(const Key('booking-count'))).data, startsWith('2 tickets'));
    await continueBooking(tester);

    // 2. Details (guest, no password).
    expect(find.text("Who's booking?"), findsOneWidget);
    expect(find.textContaining('No account or password needed'), findsOneWidget);
    await tester.enterText(field('Full name'), 'Guest Person');
    await tester.enterText(field('Email'), 'guest@mail.test');
    await tester.enterText(field('Phone number'), '1001234567');
    await tester.tap(find.text('Continue'));
    await tester.pumpAndSettle();
    expect((api.calls('POST checkout/buyer').single.data as Map)['phone'], '+201001234567');

    // 2b. E-mail code.
    expect(find.text('Confirm your email'), findsOneWidget);
    expect(find.textContaining('gu***@mail.test'), findsOneWidget);
    await tester.enterText(field('6-digit code'), '123456');
    await tester.tap(find.text('Verify'));
    await tester.pumpAndSettle();

    // 3. Holders.
    expect(find.text("Who's going?"), findsOneWidget);
    await tester.tap(find.text('Same as buyer').first);
    await tester.pumpAndSettle();
    await tester.enterText(field('Full name').at(1), 'Second Holder');
    await tester.enterText(field('Email').at(1), 'second@mail.test');
    await tester.enterText(field('Phone number').at(1), '1009999999');
    await tester.tap(find.text('Female').at(0));
    await tester.tap(find.text('Male').at(1));
    await tester.enterText(field('Instagram or social profile').at(0), '@guest');
    await tester.enterText(field('Instagram or social profile').at(1), '@second');
    await tester.pumpAndSettle();
    await tester.tap(find.text('Continue'));
    await tester.pumpAndSettle();

    // 4. Review: server breakdown + methods + passive terms text as on the website.
    expect(find.text('Review your booking'), findsOneWidget);
    expect(find.text('Service fee'), findsOneWidget);
    expect(find.text('Card'), findsOneWidget);
    expect(find.text('By continuing you agree to our Terms and Privacy Policy.'), findsOneWidget);
    final pay = find.text('Pay EGP 1,600');
    await tester.ensureVisible(pay);
    await tester.tap(pay);
    await tester.pump();
    await tester.tap(find.byType(FilledButton).last, warnIfMissed: false); // impatient second tap (the button now shows a spinner)
    await tester.pumpAndSettle();

    expect(server.idempotencyKeys, hasLength(1), reason: 'one order for two taps');
    final order = api.calls('POST checkout/orders').single.data as Map;
    expect((order['attendees'] as List)[0]['name'], 'Guest Person');
    expect((order['attendees'] as List)[0]['phone'], '+201001234567');
    expect(order['payment_method'], 'fake_card');

    // 5. Hosted page opened; nothing is concluded locally.
    expect(browser.opened.single.toString(), contains('/app/pay/${server.orderNumber}'));
    expect(find.text('Check payment status'), findsOneWidget);
    expect(find.text("You're going!"), findsNothing);

    // Back from the browser: the server says paid → 6. confirmation.
    server.paymentState = 'paid';
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pumpAndSettle();
    expect(find.text("You're going!"), findsOneWidget);
    expect(find.text('Order #${server.orderNumber}'), findsOneWidget);
    expect(find.text('View my tickets'), findsOneWidget);
    expect(store.draft, isNull, reason: 'a paid order clears the saved draft');
  });

  testWidgets('couple tickets step by two and the maximum is enforced on the stepper', (tester) async {
    final api = checkoutApi();
    FakeCheckoutServer(api);
    final container = await pumpTktApp(tester, api: api);
    await openCheckout(tester, container);

    await addTicket(tester, 'Add one Couple ticket');
    expect(tester.widget<Text>(find.byKey(const Key('booking-count'))).data, startsWith('2 tickets'));
    expect(tester.widget<IconButton>(find.widgetWithIcon(IconButton, Icons.add_rounded).at(1)).onPressed, isNull, reason: 'a couple is exactly 2');
    final quote = api.calls('POST checkout/quote').last.data as Map;
    expect(quote['items'], [{'ticket_type_id': 2, 'quantity': 2}]);
  });

  testWidgets('Arabic, right-to-left, small screen: the booking steps render without overflow', (tester) async {
    final api = checkoutApi();
    FakeCheckoutServer(api);
    final container = await pumpTktApp(tester, api: api, locale: const Locale('ar'), size: const Size(320, 640));
    // A /checkout link with nothing chosen lands on the event page (the only ticket picker).
    container.read(routerProvider).go(Routes.checkout(slug));
    await tester.pumpAndSettle();

    await scrollTo(tester, find.text('اختر التذاكر'));
    expect(find.text('اختر التذاكر'), findsOneWidget);
    expect(Directionality.of(tester.element(find.text('اختر التذاكر'))), TextDirection.rtl);
    expect(tester.widget<FilledButton>(find.descendant(of: find.byKey(const Key('continue-booking')), matching: find.byType(FilledButton))).onPressed, isNull);
    await addTicket(tester, 'أضف تذكرة General');
    expect(find.textContaining('ج.م'), findsWidgets);
    await continueBooking(tester);
    expect(find.text('من يحجز؟'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('when booking in the app is switched off the customer is sent to the website', (tester) async {
    final api = checkoutApi();
    api.on('POST checkout/quote', {'message': 'Booking in the app is not available yet.', 'code': 'checkout_disabled'}, status: 503);
    final container = await pumpTktApp(tester, api: api);
    await openCheckout(tester, container);
    await addTicket(tester, 'Add one General ticket');

    expect(find.text('Book on the website'), findsOneWidget);
    expect(api.calls('POST checkout/orders'), isEmpty);
  });

  testWidgets('validation errors from the server appear on the right field', (tester) async {
    final api = checkoutApi();
    FakeCheckoutServer(api);
    api.on('POST checkout/buyer', {'message': 'Invalid', 'code': 'validation_failed', 'errors': {'email': ['Please use a real email address.']}}, status: 422);
    final container = await pumpTktApp(tester, api: api);
    await openCheckout(tester, container);
    await addTicket(tester, 'Add one General ticket');
    await continueBooking(tester);

    await tester.tap(find.text('Continue'));
    await tester.pumpAndSettle();
    expect(find.text('This field is required.'), findsWidgets, reason: 'client checks run first');
    expect(api.calls('POST checkout/buyer'), isEmpty);

    await tester.enterText(field('Full name'), 'Guest Person');
    await tester.enterText(field('Email'), 'bot@blocked.test');
    await tester.tap(find.text('Continue'));
    await tester.pumpAndSettle();
    expect(find.text('Please use a real email address.'), findsOneWidget);
  });

  testWidgets('payment page states: failed offers retry, closed offers booking again', (tester) async {
    final api = checkoutApi();
    final server = FakeCheckoutServer(api);
    final container = await pumpTktApp(tester, api: api, token: '1|tkt_test');
    api.on('GET me', {'data': userJson()});

    server.paymentState = 'failed';
    container.read(routerProvider).go(Routes.pay(server.orderNumber));
    await tester.pumpAndSettle();
    expect(find.text("Payment didn't go through"), findsOneWidget);
    expect(find.text('Try again'), findsOneWidget);
    expect(find.text('Use another payment method'), findsOneWidget);

    server.paymentState = 'closed';
    await tester.tap(find.text('Try again'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Check payment status'));
    await tester.pumpAndSettle();
    expect(find.text('This order is closed'), findsOneWidget);
    expect(find.text('Book again'), findsOneWidget);
  });

  testWidgets('after a restart the home screen offers to finish an unpaid order', (tester) async {
    final api = checkoutApi();
    FakeCheckoutServer(api);
    api.on('GET me', {'data': userJson()});
    final store = MemoryCheckoutDraftStore(const CheckoutDraft(eventSlug: slug, orderNumber: '2612090001'));
    await pumpTktApp(tester, api: api, token: '1|tkt_test', draftStore: store);

    expect(find.text('Finish paying for order #2612090001'), findsOneWidget);
    await tester.tap(find.text('Finish paying for order #2612090001'));
    await tester.pumpAndSettle();
    expect(find.text('Payment not completed'), findsOneWidget);
    expect(find.text('Pay now'), findsOneWidget);
  });
}
