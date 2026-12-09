import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:tkthouse_mobile/src/core/network/api_client.dart';
import 'package:tkthouse_mobile/src/core/providers.dart';
import 'package:tkthouse_mobile/src/core/storage/token_storage.dart';
import 'package:tkthouse_mobile/src/features/auth/application/auth_controller.dart';
import 'package:tkthouse_mobile/src/features/auth/data/auth_models.dart';
import 'package:tkthouse_mobile/src/features/checkout/application/checkout_controller.dart';
import 'package:tkthouse_mobile/src/features/checkout/application/payment_controller.dart';
import 'package:tkthouse_mobile/src/features/checkout/data/checkout_draft_store.dart';
import 'package:tkthouse_mobile/src/features/checkout/data/checkout_models.dart';

import '../support/fake_api.dart';
import '../support/test_app.dart';
import 'checkout_fakes.dart';

const slug = 'synthetic-night';

({ProviderContainer container, FakeApiAdapter api, FakeCheckoutServer server, MemoryCheckoutDraftStore store, FakePaymentBrowser browser}) setUpCheckout({
  String? token = '1|tkt_test',
  MemoryCheckoutDraftStore? store,
  FakeApiAdapter? api,
}) {
  final fakeApi = api ?? FakeApiAdapter();
  final server = FakeCheckoutServer(fakeApi);
  final draftStore = store ?? MemoryCheckoutDraftStore();
  final browser = FakePaymentBrowser();
  final storage = MemoryTokenStorage(token);
  final container = ProviderContainer(overrides: [
    tokenStorageProvider.overrideWithValue(storage),
    checkoutDraftStoreProvider.overrideWithValue(draftStore),
    paymentBrowserProvider.overrideWithValue(browser),
    apiClientProvider.overrideWith((ref) => ApiClient(baseUrl: testConfig.apiBaseUrl, tokenStorage: storage, languageCode: () => 'en', dio: Dio()..httpClientAdapter = fakeApi)),
  ], retry: (_, _) => null);
  addTearDown(container.dispose);
  return (container: container, api: fakeApi, server: server, store: draftStore, browser: browser);
}

Future<CheckoutController> ready(ProviderContainer c) async {
  c.listen(checkoutControllerProvider(slug), (_, _) {});
  for (var i = 0; i < 20 && !c.read(checkoutControllerProvider(slug)).ready; i++) {
    await Future<void>.delayed(Duration.zero);
  }
  return c.read(checkoutControllerProvider(slug).notifier);
}

// Debounce (300 ms) + fake server round trip, with headroom for slow CI runners.
Future<void> settle() => Future<void>.delayed(const Duration(milliseconds: 900));

void signIn(ProviderContainer c) => c.read(authControllerProvider.notifier).signedIn(AppUser.fromJson(userJson()));

const holder = AttendeeInfo(name: 'Holder One', email: 'h1@mail.test', phone: '+201000000001', gender: 'female', socialProfile: '@h1');

Future<CheckoutController> toReview(ProviderContainer c) async {
  signIn(c);
  final ctrl = await ready(c);
  ctrl.setQuantity(1, 2);
  await settle();
  ctrl.continueFromTickets();
  await ctrl.submitBuyer(const BuyerInfo(fullName: 'Test Customer', email: 'customer@example.test', phone: '+201000000000'));
  ctrl.updateAttendee(0, holder);
  ctrl.updateAttendee(1, holder.copyWith(name: 'Holder Two'));
  ctrl.continueFromAttendees();
  await settle();
  return ctrl;
}

void main() {
  test('quantities are priced by the server and only the newest quote is kept', () async {
    final t = setUpCheckout();
    final ctrl = await ready(t.container);

    ctrl.setQuantity(1, 1);
    ctrl.setQuantity(1, 2);
    ctrl.setQuantity(1, 3);
    await settle();
    // Slow CI machines: wait for the (single, debounced) quote instead of trusting a fixed delay.
    for (var i = 0; i < 50 && t.container.read(checkoutControllerProvider(slug)).quote == null; i++) {
      await Future<void>.delayed(const Duration(milliseconds: 100));
    }

    final state = t.container.read(checkoutControllerProvider(slug));
    expect(t.api.calls('POST checkout/quote'), hasLength(1), reason: 'rapid taps are debounced into one quote');
    expect(state.quote!.total.amount, 2350); // 3 × 750 + 100 fee, as the fake server says
    expect(state.attendees, hasLength(3), reason: 'one holder per ticket from the server quote');
    expect(state.quoteCurrent, isTrue);

    ctrl.setQuantity(1, 0);
    expect(t.container.read(checkoutControllerProvider(slug)).quote, isNull);
  });

  test('promo codes are checked by the server; invalid ones show its message', () async {
    final t = setUpCheckout();
    final ctrl = await ready(t.container);
    ctrl.setQuantity(1, 2);
    await settle();

    expect(await ctrl.applyPromo('nope'), isFalse);
    expect(t.container.read(checkoutControllerProvider(slug)).promoError, 'Promo code is invalid.');

    expect(await ctrl.applyPromo('save100'), isTrue);
    var s = t.container.read(checkoutControllerProvider(slug));
    expect(s.promoCode, 'SAVE100');
    expect(s.quote!.discount!.amount, 100);
    expect(s.quote!.total.amount, 1500);

    await ctrl.removePromo();
    s = t.container.read(checkoutControllerProvider(slug));
    expect(s.promoCode, isNull);
    expect(s.quote!.total.amount, 1600);
  });

  test('a guest confirms the email with a code before any order exists', () async {
    final t = setUpCheckout(token: null);
    final ctrl = await ready(t.container);
    ctrl.setQuantity(1, 1);
    await settle();
    ctrl.continueFromTickets();

    await ctrl.submitBuyer(const BuyerInfo(fullName: 'Guest Person', email: 'guest@mail.test', phone: '+201111111111'));
    var s = t.container.read(checkoutControllerProvider(slug));
    expect(s.step, CheckoutStep.verify);
    expect(s.verification!.emailMasked, 'gu***@mail.test');

    expect(await ctrl.verifyCode('123456'), isTrue);
    s = t.container.read(checkoutControllerProvider(slug));
    expect(s.step, CheckoutStep.attendees);
    expect(t.container.read(authControllerProvider), isA<AuthSignedIn>());
    final verify = t.api.calls('POST auth/otp/verify').single.data as Map;
    expect(verify['challenge_id'], 'chal-123');
    expect(t.api.calls('POST checkout/orders'), isEmpty);
  });

  test('wrong code is shown on the code field', () async {
    final t = setUpCheckout(token: null);
    t.api.on('POST auth/otp/verify', {'message': 'That code is not valid', 'code': 'invalid_code', 'errors': {'code': ['That code is not valid or has expired.']}}, status: 422);
    final ctrl = await ready(t.container);
    ctrl.setQuantity(1, 1);
    await settle();
    ctrl.continueFromTickets();
    await ctrl.submitBuyer(const BuyerInfo(fullName: 'Guest Person', email: 'guest@mail.test'));

    expect(await ctrl.verifyCode('000000'), isFalse);
    expect(t.container.read(checkoutControllerProvider(slug)).fieldErrors['code'], 'That code is not valid or has expired.');
  });

  test('double tap on Pay places one order; a lost response is retried with the same key', () async {
    final t = setUpCheckout();
    final ctrl = await toReview(t.container);
    t.server.orderAnswers.add((status: 503, body: {'message': 'Down', 'code': 'service_unavailable'}));

    final first = ctrl.placeOrder();
    final second = ctrl.placeOrder(); // double tap while the first is running
    expect(await second, isA<PlaceFailed>());
    expect(await first, isA<PlaceFailed>());
    expect(t.server.idempotencyKeys, hasLength(1));

    final retry = await ctrl.placeOrder();
    expect(retry, isA<PlaceOk>());
    expect(t.server.idempotencyKeys, hasLength(2));
    expect(t.server.idempotencyKeys[0], t.server.idempotencyKeys[1], reason: 'the retry replays the same request');
    expect(t.store.draft!.orderNumber, t.server.orderNumber, reason: 'the order number is saved for a restart');
    final body = t.api.calls('POST checkout/orders').last.data as Map;
    expect(body['expected_total'], '1600.00');
    expect((body['attendees'] as List).first['name'], 'Holder One');
  });

  test('editing after a failed attempt uses a new key; the key is saved before sending', () async {
    final t = setUpCheckout();
    final ctrl = await toReview(t.container);
    t.server.orderAnswers.add((status: 422, body: {'message': 'Fix', 'code': 'validation_failed', 'errors': {'attendees.1.email': ['Valid email is required.']}}));

    await ctrl.placeOrder();
    final s = t.container.read(checkoutControllerProvider(slug));
    expect(s.step, CheckoutStep.attendees, reason: 'holder errors take the customer to the holders step');
    expect(s.fieldErrors['attendees.1.email'], 'Valid email is required.');

    ctrl.updateAttendee(1, holder.copyWith(name: 'Holder Two', email: 'h2@mail.test'));
    ctrl.continueFromAttendees();
    await settle();
    await ctrl.placeOrder();
    expect(t.server.idempotencyKeys.toSet(), hasLength(2));
  });

  test('price changed: the customer sees the new server total before paying', () async {
    final t = setUpCheckout();
    final ctrl = await toReview(t.container);
    t.server.orderAnswers.add((status: 409, body: {'message': 'The price changed. Please review your order.', 'code': 'price_changed'}));

    expect(await ctrl.placeOrder(), isA<PlaceFailed>());
    final s = t.container.read(checkoutControllerProvider(slug));
    expect(s.notice!.kind, CheckoutNoticeKind.priceChanged);
    expect(s.step, CheckoutStep.review);
    expect(t.api.calls('POST checkout/quote').length, greaterThanOrEqualTo(3));
  });

  test('a sold-out selection sends the customer back to tickets', () async {
    final t = setUpCheckout();
    final ctrl = await toReview(t.container);
    t.server.orderAnswers.add((status: 409, body: {'message': 'One of the selected tickets is no longer available.', 'code': 'selection_unavailable'}));

    await ctrl.placeOrder();
    final s = t.container.read(checkoutControllerProvider(slug));
    expect(s.step, CheckoutStep.tickets);
    expect(s.notice!.message, 'One of the selected tickets is no longer available.');
  });

  test('network loss while pricing is reported and recoverable', () async {
    final t = setUpCheckout();
    final ctrl = await ready(t.container);
    t.api.offline = true;
    ctrl.setQuantity(1, 1);
    await settle();
    expect(t.container.read(checkoutControllerProvider(slug)).quoteError, isNotNull);
    expect(t.container.read(checkoutControllerProvider(slug)).quoteCurrent, isFalse);

    t.api.offline = false;
    await ctrl.requote();
    expect(t.container.read(checkoutControllerProvider(slug)).quoteCurrent, isTrue);
  });

  test('everything entered survives an app restart', () async {
    final store = MemoryCheckoutDraftStore();
    final first = setUpCheckout(store: store);
    final ctrl = await toReview(first.container);
    expect(ctrl, isNotNull);
    first.container.dispose();

    final second = setUpCheckout(store: store);
    signIn(second.container);
    await ready(second.container);
    await settle();
    final s = second.container.read(checkoutControllerProvider(slug));
    expect(s.quantities, {1: 2});
    expect(s.step, CheckoutStep.review);
    expect(s.attendees.map((a) => a.name), ['Holder One', 'Holder Two']);
    expect(s.quote, isNotNull, reason: 'prices are fetched again, never restored from disk');
  });

  test('a restarted guest goes back to the details step (codes are never stored)', () async {
    final store = MemoryCheckoutDraftStore(const CheckoutDraft(eventSlug: slug, quantities: {1: 1}, step: 3));
    final t = setUpCheckout(token: null, store: store);
    await ready(t.container);
    await settle();
    expect(t.container.read(checkoutControllerProvider(slug)).step, CheckoutStep.buyer);
  });

  test('payment: browser opened, server decides; failed then paid', () async {
    final t = setUpCheckout();
    final number = t.server.orderNumber;
    t.container.listen(paymentControllerProvider(number), (_, _) {});
    final pay = t.container.read(paymentControllerProvider(number).notifier);

    await pay.pay();
    expect(t.browser.opened.single.path, '/app/pay/$number');
    expect(t.container.read(paymentControllerProvider(number)).phase, PaymentPhase.inBrowser);

    t.server.paymentState = 'failed';
    await pay.onResumed();
    expect(t.container.read(paymentControllerProvider(number)).status!.state, PaymentState.failed);

    await pay.pay(); // retry
    expect(t.browser.opened, hasLength(2));
    t.server.paymentState = 'paid';
    await pay.onResumed();
    expect(t.container.read(paymentControllerProvider(number)).status!.state, PaymentState.paid);
  });

  test('pending payment is polled, then confirmed', () async {
    final t = setUpCheckout();
    final number = t.server.orderNumber;
    t.container.listen(paymentControllerProvider(number), (_, _) {});
    t.server.paymentState = 'pending';
    await t.container.read(paymentControllerProvider(number).notifier).check();
    expect(t.container.read(paymentControllerProvider(number)).status!.state, PaymentState.pending);
    final checks = t.server.statusChecks;

    t.server.paymentState = 'paid';
    await Future<void>.delayed(const Duration(seconds: 3, milliseconds: 200));
    expect(t.server.statusChecks, greaterThan(checks));
    expect(t.container.read(paymentControllerProvider(number)).status!.state, PaymentState.paid);
  });

  test('a paid order clears the saved draft', () async {
    final store = MemoryCheckoutDraftStore(const CheckoutDraft(eventSlug: slug, orderNumber: '2612090001'));
    final t = setUpCheckout(store: store);
    t.server.paymentState = 'paid';
    t.container.listen(paymentControllerProvider('2612090001'), (_, _) {});
    await t.container.read(paymentControllerProvider('2612090001').notifier).check();
    expect(store.draft, isNull);
  });

  test('double tap on Pay now opens one payment page', () async {
    final t = setUpCheckout();
    final number = t.server.orderNumber;
    t.container.listen(paymentControllerProvider(number), (_, _) {});
    final pay = t.container.read(paymentControllerProvider(number).notifier);
    await Future.wait([pay.pay(), pay.pay()]);
    expect(t.server.sessions, 1);
    expect(t.browser.opened, hasLength(1));
  });

  group('native payment browser cases', () {
    setUp(() => PaymentController.browserWatchInterval = const Duration(milliseconds: 200));
    tearDown(() => PaymentController.browserWatchInterval = const Duration(seconds: 5));

    test('paid while the customer is still on the payment page: picked up without a resume', () async {
      final t = setUpCheckout();
      final number = t.server.orderNumber;
      t.container.listen(paymentControllerProvider(number), (_, _) {});
      await t.container.read(paymentControllerProvider(number).notifier).pay();
      t.server.paymentState = 'pending';
      await Future<void>.delayed(const Duration(milliseconds: 500));
      // Pending/unpaid does not end the wait: the page is still open.
      expect(t.container.read(paymentControllerProvider(number)).phase, PaymentPhase.inBrowser);
      t.server.paymentState = 'paid';
      await Future<void>.delayed(const Duration(milliseconds: 500));
      final s = t.container.read(paymentControllerProvider(number));
      expect(s.phase, PaymentPhase.result);
      expect(s.status!.state, PaymentState.paid);
    });

    test('network drop while in the browser keeps waiting; the server answer is used once back', () async {
      final t = setUpCheckout();
      final number = t.server.orderNumber;
      t.container.listen(paymentControllerProvider(number), (_, _) {});
      await t.container.read(paymentControllerProvider(number).notifier).pay();
      t.api.offline = true;
      t.server.paymentState = 'failed';
      await Future<void>.delayed(const Duration(milliseconds: 500));
      expect(t.container.read(paymentControllerProvider(number)).phase, PaymentPhase.inBrowser);
      t.api.offline = false;
      await Future<void>.delayed(const Duration(milliseconds: 500));
      expect(t.container.read(paymentControllerProvider(number)).status!.state, PaymentState.failed);
    });

    test('a browser that returns when closed is followed by a server check (no resume needed)', () async {
      final t = setUpCheckout();
      final number = t.server.orderNumber;
      t.browser.returnsWhenClosed = true;
      t.server.paymentState = 'failed';
      t.container.listen(paymentControllerProvider(number), (_, _) {});
      await t.container.read(paymentControllerProvider(number).notifier).pay();
      expect(t.container.read(paymentControllerProvider(number)).status!.state, PaymentState.failed);
    });

    test('closing the browser without paying leaves the order payable, nothing is marked paid', () async {
      final t = setUpCheckout();
      final number = t.server.orderNumber;
      t.container.listen(paymentControllerProvider(number), (_, _) {});
      final pay = t.container.read(paymentControllerProvider(number).notifier);
      await pay.pay();
      await pay.onResumed(); // customer closed the tab: server still says unpaid
      final s = t.container.read(paymentControllerProvider(number));
      expect(s.status!.state, PaymentState.unpaid);
      expect(s.status!.ticketsReady, isFalse);
    });
  });
}
