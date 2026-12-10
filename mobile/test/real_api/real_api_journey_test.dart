// Real backend integration test: the app's OWN network client and repositories against a running Laravel server.
//
// Runs only when REAL_API_BASE_URL is set, and only against an isolated server with synthetic data and the fake
// payment gateway (mobile/tool/real_api/serve_local_api.sh). It refuses https production hosts. It is NOT a
// gateway (Paymob / Fawaterak) sandbox test: the payment step uses the website's built-in fake gateway page.
@Tags(['real-api'])
library;

import 'dart:convert';
import 'dart:math';

import 'package:flutter_test/flutter_test.dart';
import 'package:tkthouse_mobile/src/core/network/api_client.dart';
import 'package:tkthouse_mobile/src/core/network/api_exception.dart';
import 'package:tkthouse_mobile/src/core/storage/token_storage.dart';
import 'package:tkthouse_mobile/src/features/account/data/account_repository.dart';
import 'package:tkthouse_mobile/src/features/auth/data/auth_repository.dart';
import 'package:tkthouse_mobile/src/features/checkout/data/checkout_models.dart';
import 'package:tkthouse_mobile/src/features/checkout/data/checkout_repository.dart';
import 'package:tkthouse_mobile/src/features/events/data/events_repository.dart';

import '../support/fake_gateway_payer.dart';

const _base = String.fromEnvironment('REAL_API_BASE_URL');
const _qaEmail = 'qa.customer@example.test';
const _qaPassword = 'StagingDemo123!'; // MobileStagingSeeder::PASSWORD (synthetic account)

void main() {
  final enabled = _base.isNotEmpty;
  final uri = Uri.tryParse(_base);
  if (enabled && (uri == null || uri.host.endsWith('tkthouse.com'))) {
    throw StateError('Real-API tests never run against production ($_base).');
  }

  final storage = MemoryTokenStorage(null);
  final api = ApiClient(baseUrl: _base.isEmpty ? 'http://unused.invalid/api/v1' : _base, tokenStorage: storage, languageCode: () => 'en');
  final events = EventsRepository(api);
  final auth = AuthRepository(api, storage);
  final checkout = CheckoutRepository(api);
  final account = AccountRepository(api);

  late String slug;
  late int gaId;
  late int soldOutId;
  late String orderNumber;

  group('real API journey', skip: enabled ? false : 'set REAL_API_BASE_URL to run', () {
    test('catalogue: events, details, ticket types and sold-out state come from the server', () async {
      final list = await events.list();
      final event = list.items.firstWhere((e) => e.name == 'Midnight Frequencies (Staging)');
      slug = event.slug;
      final details = await events.details(slug);
      expect(details.summary.name, event.name);
      final types = details.ticketTypes;
      final ga = types.firstWhere((t) => t.name == 'General Admission');
      final early = types.firstWhere((t) => t.name == 'Early Bird');
      expect(ga.isAvailable, isTrue);
      expect(early.isSoldOut, isTrue);
      gaId = ga.id;
      soldOutId = early.id;
    });

    test('pricing is the server\'s: quote, fees, promo, sold-out and unknown promo are rejected', () async {
      final plain = await checkout.quote(eventSlug: slug, quantities: {gaId: 2});
      expect(plain.subtotal.amount, 1700); // 2 × 850 (seeded)
      expect(plain.feesTotal.amount, closeTo(85, 0.01)); // 5% service fee (seeded)
      final promo = await checkout.quote(eventSlug: slug, quantities: {gaId: 2}, promoCode: 'STAGING10');
      expect(promo.total.amount, lessThan(plain.total.amount));

      await expectLater(checkout.quote(eventSlug: slug, quantities: {soldOutId: 1}), throwsA(isA<ApiException>().having((e) => e.kind, 'kind', ApiErrorKind.validation)));
      await expectLater(
          checkout.quote(eventSlug: slug, quantities: {gaId: 1}, promoCode: 'NOT-A-CODE'), throwsA(isA<ApiException>().having((e) => e.kind, 'kind', ApiErrorKind.validation)));
    });

    test('protected endpoints need a token', () async {
      await expectLater(account.tickets(), throwsA(isA<ApiException>().having((e) => e.isUnauthenticated, 'unauthenticated', isTrue)));
    });

    test('sign in, profile and notification preferences', () async {
      final user = await auth.loginWithPassword(_qaEmail, _qaPassword);
      expect(user.email, _qaEmail);
      final updated = await account.updateProfile(name: 'QA Customer', phone: '+201000000101');
      expect(updated.name, 'QA Customer');
      final prefs = await account.updateNotificationPrefs(marketing: false);
      expect(prefs.transactional, isTrue);
      expect(prefs.pushAvailable, isFalse); // push is off on this server
    });

    test('booking: order is created once (idempotent) and has no tickets before payment', () async {
      final quote = await checkout.quote(eventSlug: slug, quantities: {gaId: 2});
      final methods = await checkout.paymentMethods(eventSlug: slug);
      expect(methods.methods.map((m) => m.code), contains('fake_card'));
      final key = 'e2e-${DateTime.now().microsecondsSinceEpoch}-${Random().nextInt(1 << 31)}'; // 16–100 chars, as the server requires
      Future<PlacedOrder> place() => checkout.placeOrder(
            idempotencyKey: key,
            eventSlug: slug,
            quantities: {gaId: 2},
            buyer: const BuyerInfo(fullName: 'QA Customer', email: _qaEmail, phone: '+201000000101'),
            attendees: const [
              AttendeeInfo(name: 'QA Customer', email: _qaEmail, phone: '+201000000101', gender: 'male', socialProfile: 'https://instagram.com/qa.customer'),
              AttendeeInfo(name: 'QA Friend', email: 'qa.friend@example.test', phone: '+201000000102', gender: 'female', socialProfile: 'https://instagram.com/qa.friend'),
            ],
            expectedTotal: quote.total.amount.toStringAsFixed(2),
            paymentMethod: 'fake_card',
            checkoutToken: methods.checkoutToken,
          );
      late final PlacedOrder first;
      try {
        first = await place();
      } on ApiException catch (e) {
        fail("place order: ${e.message} ${e.fieldErrors}");
      }
      final again = await place(); // double tap / retry with the same key
      expect(again.orderNumber, first.orderNumber);
      expect(again.replayed, isTrue);
      orderNumber = first.orderNumber;

      final order = await account.order(orderNumber);
      expect(order.status, 'pending_payment');
      final status = await checkout.paymentStatus(orderNumber);
      expect(status.ticketsReady, isFalse);
      final tickets = await account.tickets(when: TicketsWhen.all);
      expect(tickets.where((t) => t.orderNumber == orderNumber), isEmpty);
    });

    test('a failed payment leaves the order payable; nothing is issued', () async {
      final session = await checkout.paymentSession(orderNumber, paymentMethod: 'fake_card');
      await payInBrowser(session.url, 'failed');
      final status = await checkout.paymentStatus(orderNumber);
      expect(status.state, isNot(PaymentState.paid));
      expect(status.canPay, isTrue);
      expect(status.ticketsReady, isFalse);
    });

    test('paying again succeeds; the server (not the browser) confirms it and issues the tickets', () async {
      final session = await checkout.paymentSession(orderNumber, paymentMethod: 'fake_card');
      await payInBrowser(session.url, 'paid');
      PaymentStatus status = await checkout.paymentStatus(orderNumber);
      for (var i = 0; i < 10 && !status.ticketsReady; i++) {
        await Future<void>.delayed(const Duration(seconds: 1));
        status = await checkout.paymentStatus(orderNumber);
      }
      expect(status.state, PaymentState.paid);
      expect(status.ticketsReady, isTrue);
      expect(status.canPay, isFalse);

      // No second payment for a paid order.
      await expectLater(checkout.paymentSession(orderNumber), throwsA(isA<ApiException>()));
    });

    test('tickets, QR and PDFs belong to the customer', () async {
      final tickets = (await account.tickets(when: TicketsWhen.all)).where((t) => t.orderNumber == orderNumber).toList();
      expect(tickets, hasLength(2));
      final ticket = await account.ticket(tickets.first.id);
      expect(ticket.qr.canRender, isTrue);
      final pdf = await account.ticketPdf(ticket.id);
      expect(ascii.decode(pdf.take(4).toList()), '%PDF');
      final invoice = await account.invoicePdf(orderNumber);
      expect(ascii.decode(invoice.take(4).toList()), '%PDF');

      await expectLater(account.ticket('00000000-0000-4000-8000-000000000000'), throwsA(isA<ApiException>().having((e) => e.kind, 'kind', ApiErrorKind.notFound)));
      await expectLater(account.order('999999999'), throwsA(isA<ApiException>().having((e) => e.kind, 'kind', ApiErrorKind.notFound)));
    });

    test('sign out revokes the token on the server', () async {
      final token = await storage.read();
      await auth.logout();
      await storage.write(token!); // replay the old token
      await expectLater(auth.me(), throwsA(isA<ApiException>().having((e) => e.isUnauthenticated, 'unauthenticated', isTrue)));
      await storage.clear();
    });
  });
}
