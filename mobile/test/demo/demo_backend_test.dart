import 'dart:convert';
import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:tkthouse_mobile/src/core/config/app_config.dart';
import 'package:tkthouse_mobile/src/core/network/api_exception.dart';
import 'package:tkthouse_mobile/src/core/providers.dart';
import 'package:tkthouse_mobile/src/core/storage/token_storage.dart';
import 'package:tkthouse_mobile/src/demo/demo_backend.dart';
import 'package:tkthouse_mobile/src/features/account/data/account_repository.dart';
import 'package:tkthouse_mobile/src/features/checkout/application/checkout_controller.dart';
import 'package:tkthouse_mobile/src/features/checkout/data/checkout_models.dart';
import 'package:tkthouse_mobile/src/features/events/data/events_repository.dart';

/// The offline demo backend speaks the same contract as the Laravel API: the app's own repositories and models parse
/// every response, and payment only ever settles through the "server" (the simulated gateway), never the client.
const otherLand = 'demo-other-land-a-fracture-festival';
const vip2Days = 910102; // "VIP - 2 Days Pass", EGP 4,000 as listed on the website (demo id)

void main() {
  late ProviderContainer c;
  late DemoBackend backend;

  setUp(() {
    final snapshot = (jsonDecode(File('assets/demo/api_snapshot.json').readAsStringSync()) as Map).cast<String, dynamic>();
    backend = DemoBackend.fromSnapshot(snapshot)..latency = Duration.zero;
    c = ProviderContainer(overrides: [
      appConfigProvider.overrideWithValue(const AppConfig(environment: AppEnvironment.demo, apiBaseUrl: 'https://demo.invalid/api/v1', websiteUrl: 'https://demo.invalid')),
      apiAdapterProvider.overrideWithValue(backend),
      tokenStorageProvider.overrideWithValue(MemoryTokenStorage(null)),
    ], retry: (_, _) => null);
    addTearDown(c.dispose);
  });

  test('the recorded snapshot holds only synthetic data and no server addresses', () {
    final raw = File('assets/demo/api_snapshot.json').readAsStringSync();
    expect(raw, isNot(contains('127.0.0.1')));
    expect(raw, isNot(contains('localhost')));
    expect(raw, isNot(contains('tkthouse.com')));
    final emails = RegExp(r'[\w.+-]+@[\w-]+(\.[\w-]+)+').allMatches(raw).map((m) => m.group(0)!).toSet();
    expect(emails.every((e) => e.endsWith('@example.test')), isTrue, reason: '$emails');
  });

  test('demo events are the public TKT House events, under demo-only identifiers', () async {
    final events = c.read(eventsRepositoryProvider);
    final upcoming = await events.list();
    expect(upcoming.items.map((e) => e.name), ['OTHER LAND — A FRACTURE FESTIVAL']);
    final past = await events.list(when: EventsWhen.previous);
    expect(past.items.map((e) => e.slug), ['demo-fracture-presents-goom-gum', 'demo-fracture-agents-of-time']);
    for (final e in [...upcoming.items, ...past.items]) {
      expect(e.id, greaterThanOrEqualTo(900000));
      expect(e.slug, startsWith('demo-'));
      expect(e.coverImageUrl, startsWith('demo-asset:'));
    }
    for (final e in past.items) {
      expect(e.isBookable, isFalse);
      expect(e.hasEnded, isTrue);
    }

    final festival = await events.details(otherLand);
    final open = festival.ticketTypes.where((t) => t.isAvailable).toList();
    expect(open, hasLength(18));
    expect(festival.ticketTypes.where((t) => t.isSoldOut), hasLength(30));
    expect(festival.ticketTypes.every((t) => t.id >= 910000), isTrue);
    expect(festival.hasFees, isFalse, reason: 'no fees are published on the website, none are invented');
    final vip = festival.ticketTypes.firstWhere((t) => t.id == vip2Days);
    expect((vip.name, vip.currentPrice?.amount, vip.maxQuantity), ('VIP - 2 Days Pass', 4000.0, 10));
    final offer = festival.ticketTypes.firstWhere((t) => t.name == 'CYBER MONDAY - VIP - 2 Days Pass');
    expect((offer.price?.amount, offer.currentPrice?.amount, offer.label), (4000.0, 3500.0, 'CYBER MONDAY'));
  });

  test('ended events and sold-out tickets cannot be priced', () async {
    final checkout = c.read(checkoutRepositoryProvider);
    await expectLater(
      checkout.quote(eventSlug: 'demo-fracture-presents-goom-gum', quantities: {1: 1}),
      throwsA(isA<ApiException>().having((e) => e.code, 'code', 'selection_unavailable')),
    );
    final festival = await c.read(eventsRepositoryProvider).details(otherLand);
    final soldOut = festival.ticketTypes.firstWhere((t) => t.isSoldOut);
    await expectLater(checkout.quote(eventSlug: otherLand, quantities: {soldOut.id: 1}), throwsA(isA<ApiException>()));
  });

  test('events and details parse with the app models', () async {
    final events = c.read(eventsRepositoryProvider);
    final list = await events.list();
    expect(list.items, isNotEmpty);
    final details = await events.details(list.items.first.slug);
    expect(details.summary.slug, list.items.first.slug);
    expect(details.ticketTypes, isNotEmpty);
  });

  test('account endpoints require sign-in', () async {
    await expectLater(c.read(accountRepositoryProvider).orders(), throwsA(isA<ApiException>().having((e) => e.kind, 'kind', ApiErrorKind.unauthenticated)));
  });

  test('full booking: failed payment issues no tickets, a retried paid payment does', () async {
    await c.read(authRepositoryProvider).loginWithPassword('demo.customer@example.test', 'anything');
    final checkout = c.read(checkoutRepositoryProvider);
    final quote = await checkout.quote(eventSlug: otherLand, quantities: {vip2Days: 2}, promoCode: DemoBackend.promoCode);
    expect(quote.discount, isNotNull);
    expect(quote.holders, hasLength(2));

    final ticketsBefore = (await c.read(accountRepositoryProvider).tickets(when: TicketsWhen.all)).length;
    const buyer = BuyerInfo(fullName: 'Demo Customer', email: 'demo.customer@example.test', phone: '+201000000000');
    final attendees = [
      for (var i = 0; i < 2; i++) AttendeeInfo(name: 'Holder $i', email: 'h$i@example.test', phone: '+20100000000$i', gender: 'male'),
    ];
    final placed = await checkout.placeOrder(
      idempotencyKey: '0b6f2b8e-3c1a-4c55-9a8e-1d2f3a4b5c61',
      eventSlug: otherLand,
      quantities: {vip2Days: 2},
      buyer: buyer,
      attendees: attendees,
      expectedTotal: quote.total.amount.toStringAsFixed(2),
      promoCode: DemoBackend.promoCode,
    );
    // Same key → same order (idempotent replay).
    final again = await checkout.placeOrder(
      idempotencyKey: '0b6f2b8e-3c1a-4c55-9a8e-1d2f3a4b5c61',
      eventSlug: otherLand,
      quantities: {vip2Days: 2},
      buyer: buyer,
      attendees: attendees,
      expectedTotal: quote.total.amount.toStringAsFixed(2),
      promoCode: DemoBackend.promoCode,
    );
    expect(again.orderNumber, placed.orderNumber);

    final session = await checkout.paymentSession(placed.orderNumber);
    expect(session.url.host, 'demo.invalid');

    backend.settle(placed.orderNumber, 'failed');
    expect((await checkout.paymentStatus(placed.orderNumber)).state, PaymentState.failed);
    expect((await c.read(accountRepositoryProvider).tickets(when: TicketsWhen.all)).length, ticketsBefore);

    await checkout.paymentSession(placed.orderNumber); // retry
    backend.settle(placed.orderNumber, 'paid');
    final status = await checkout.paymentStatus(placed.orderNumber);
    expect(status.state, PaymentState.paid);
    expect(status.ticketsReady, isTrue);
    expect((await c.read(accountRepositoryProvider).tickets(when: TicketsWhen.all)).length, ticketsBefore + 2);

    await expectLater(checkout.paymentSession(placed.orderNumber), throwsA(isA<ApiException>()));
  });

  test('a stale price is refused', () async {
    await c.read(authRepositoryProvider).loginWithPassword('demo.customer@example.test', 'anything');
    final checkout = c.read(checkoutRepositoryProvider);
    await expectLater(
      checkout.placeOrder(
        idempotencyKey: '0b6f2b8e-3c1a-4c55-9a8e-1d2f3a4b5c62',
        eventSlug: otherLand,
        quantities: {vip2Days: 1},
        buyer: const BuyerInfo(fullName: 'Demo Customer', email: 'demo.customer@example.test', phone: '+201000000000'),
        attendees: const [AttendeeInfo(name: 'Holder', email: 'h@example.test', phone: '+201000000009', gender: 'male')],
        expectedTotal: '1.00',
      ),
      throwsA(isA<ApiException>().having((e) => e.code, 'code', 'price_changed')),
    );
  });
}

