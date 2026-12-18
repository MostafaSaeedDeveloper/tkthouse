import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:tkthouse_mobile/src/core/router/app_router.dart';
import 'package:tkthouse_mobile/src/features/checkout/data/checkout_draft_store.dart';

import '../checkout/checkout_fakes.dart';
import '../support/fake_api.dart';
import '../support/test_app.dart';

/// Ticket selection lives on the event page. These tests cover what the customer sees there and that the chosen
/// quantities are exactly what checkout continues with.
const slug = 'synthetic-night';

Map<String, Object?> discounted({int id = 3}) => {
      ...ticketTypeJson(id: id, name: 'Early Bird'),
      'label': 'CYBER MONDAY',
      'price': {'amount': '900.00', 'currency': 'EGP'},
      'current_price': {'amount': '750.00', 'currency': 'EGP'},
      'discount': {'type': 'fixed', 'label': null, 'ends_at': '2027-01-01T23:59:00+02:00'},
    };

FakeApiAdapter eventApi({List<Map<String, Object?>>? types, String status = 'upcoming', bool bookable = true}) {
  final details = eventDetailsJson(
    ticketTypes: types ??
        [
          ticketTypeJson(max: 3),
          ticketTypeJson(id: 2, name: 'Couple', price: '1200.00', couple: true),
          ticketTypeJson(id: 9, name: 'Backstage', price: '3000.00', available: false),
        ],
  );
  final data = (details['data'] as Map<String, Object?>)..['status'] = status..['is_bookable'] = bookable;
  final api = FakeApiAdapter()..on('GET events/$slug', {'data': data});
  stubHome(api);
  return api;
}

final pageScroll = find.descendant(of: find.byType(CustomScrollView), matching: find.byType(Scrollable)).first;

Future<void> openEvent(WidgetTester tester, dynamic container) async {
  container.read(routerProvider).go(Routes.event(slug));
  await tester.pumpAndSettle();
}

Future<void> scrollTo(WidgetTester tester, Finder target) async {
  await tester.scrollUntilVisible(target, 200, scrollable: pageScroll);
  await Scrollable.ensureVisible(tester.element(target), alignment: 0.5);
  await tester.pumpAndSettle();
}

Future<void> tapTooltip(WidgetTester tester, String tooltip, {int times = 1}) async {
  for (var i = 0; i < times; i++) {
    await scrollTo(tester, find.byTooltip(tooltip));
    await tester.tap(find.byTooltip(tooltip));
    await tester.pump();
  }
  await tester.pump(const Duration(milliseconds: 400));
  await tester.pumpAndSettle();
}

VoidCallback? continueAction(WidgetTester tester) =>
    tester.widget<FilledButton>(find.descendant(of: find.byKey(const Key('continue-booking')), matching: find.byType(FilledButton))).onPressed;

String? textOf(WidgetTester tester, String key) => tester.widget<Text>(find.byKey(Key(key))).data;

IconButton stepButton(WidgetTester tester, String tooltip) =>
    tester.widget<IconButton>(find.ancestor(of: find.byTooltip(tooltip), matching: find.byType(IconButton)).first);

void main() {
  testWidgets('several categories are chosen on the event page; the bar shows count and the server subtotal', (tester) async {
    final api = eventApi();
    FakeCheckoutServer(api);
    final container = await pumpTktApp(tester, api: api);
    await openEvent(tester, container);

    expect(find.text('Select tickets to continue'), findsOneWidget);
    expect(continueAction(tester), isNull, reason: 'nothing selected: Continue Booking is disabled');

    await tapTooltip(tester, 'Add one General ticket', times: 2);
    await tapTooltip(tester, 'Add one Couple ticket');

    expect(textOf(tester, 'booking-count'), startsWith('4 tickets'));
    // 2 × 750 + 1 × couple (2 × 1200) = 3,900 — the server's subtotal; its 100 service fee is NOT in this figure.
    expect(textOf(tester, 'booking-subtotal'), 'EGP 3,900');
    expect(find.text('Fees and discounts are confirmed at checkout'), findsOneWidget);
    expect(continueAction(tester), isNotNull);
    final quote = api.calls('POST checkout/quote').last.data as Map;
    expect(quote['items'], unorderedEquals([{'ticket_type_id': 1, 'quantity': 2}, {'ticket_type_id': 2, 'quantity': 2}]));
    expect(api.calls('POST checkout/orders'), isEmpty);
  });

  testWidgets('the per-order maximum stops the + button; removing all tickets disables booking again', (tester) async {
    final api = eventApi();
    FakeCheckoutServer(api);
    final container = await pumpTktApp(tester, api: api);
    await openEvent(tester, container);

    await scrollTo(tester, find.byKey(const Key('ticket-1')));
    expect(find.descendant(of: find.byKey(const Key('ticket-1')), matching: find.text('Up to 3 per order')), findsOneWidget);
    await tapTooltip(tester, 'Add one General ticket', times: 3);
    expect(stepButton(tester, 'Add one General ticket').onPressed, isNull, reason: 'max 3 reached');
    expect(textOf(tester, 'booking-count'), startsWith('3 tickets'));

    await tapTooltip(tester, 'Remove one General ticket', times: 3);
    expect(find.text('Select tickets to continue'), findsOneWidget);
    expect(continueAction(tester), isNull);
  });

  testWidgets('sold-out tickets are grouped, clearly marked and cannot be selected', (tester) async {
    final api = eventApi();
    final container = await pumpTktApp(tester, api: api);
    await openEvent(tester, container);

    await scrollTo(tester, find.byKey(const Key('sold-out-toggle')));
    expect(find.text('Sold-out tickets (1)'), findsOneWidget);
    expect(find.byKey(const Key('ticket-9')), findsNothing, reason: 'folded away by default');
    await tester.tap(find.byKey(const Key('sold-out-toggle')));
    await tester.pumpAndSettle();
    final row = find.byKey(const Key('ticket-9'));
    expect(row, findsOneWidget);
    expect(find.descendant(of: row, matching: find.text('Sold out')), findsOneWidget);
    expect(find.descendant(of: row, matching: find.byType(IconButton)), findsNothing, reason: 'no quantity selector');
    expect(find.byTooltip('Add one Backstage ticket'), findsNothing);
  });

  testWidgets('a limited offer shows its label, the original price and when it ends', (tester) async {
    final api = eventApi(types: [discounted()]);
    final container = await pumpTktApp(tester, api: api);
    await openEvent(tester, container);

    final row = find.byKey(const Key('ticket-3'));
    await scrollTo(tester, row);
    expect(find.descendant(of: row, matching: find.text('CYBER MONDAY')), findsOneWidget);
    expect(find.descendant(of: row, matching: find.text('Limited offer')), findsOneWidget);
    expect(find.descendant(of: row, matching: find.text('EGP 750')), findsOneWidget);
    expect(find.descendant(of: row, matching: find.text('EGP 900')), findsOneWidget);
    expect(find.descendant(of: row, matching: find.textContaining('Offer ends')), findsOneWidget);
  });

  testWidgets('an ended event shows "Event Ended" and no booking button or quantity selectors', (tester) async {
    final api = eventApi(status: 'ended', bookable: false, types: [ticketTypeJson(available: false)]);
    final container = await pumpTktApp(tester, api: api);
    await openEvent(tester, container);

    expect(find.byKey(const Key('booking-closed')), findsOneWidget);
    expect(find.descendant(of: find.byKey(const Key('booking-closed')), matching: find.text('Event Ended')), findsOneWidget);
    expect(find.byKey(const Key('continue-booking')), findsNothing);
    expect(find.byTooltip('Add one General ticket'), findsNothing);
    expect(api.calls('POST checkout/quote'), isEmpty);
  });

  testWidgets('Continue Booking opens checkout at the buyer step with the selection kept; back returns to it', (tester) async {
    final api = eventApi();
    FakeCheckoutServer(api);
    final store = MemoryCheckoutDraftStore();
    final container = await pumpTktApp(tester, api: api, draftStore: store);
    await openEvent(tester, container);
    await tapTooltip(tester, 'Add one General ticket', times: 2);

    await tester.tap(find.byKey(const Key('continue-booking')));
    await tester.pumpAndSettle();
    expect(find.text("Who's booking?"), findsOneWidget);
    expect(find.text('Choose your tickets'), findsNothing, reason: 'no second ticket picker');
    expect(store.draft?.quantities, {1: 2});

    await tester.tap(find.byTooltip('Back'));
    await tester.pumpAndSettle();
    expect(find.text("Who's booking?"), findsNothing);
    expect(textOf(tester, 'booking-count'), startsWith('2 tickets'), reason: 'selection preserved on the event page');
    expect(continueAction(tester), isNotNull);
  });

  for (final locale in [const Locale('en'), const Locale('ar')]) {
    testWidgets('320 px wide, ${locale.languageCode}: event page with selection renders without overflow', (tester) async {
      final api = eventApi(types: [discounted(), ...[ticketTypeJson(max: 3), ticketTypeJson(id: 9, name: 'Backstage', available: false)]]);
      FakeCheckoutServer(api);
      final container = await pumpTktApp(tester, api: api, locale: locale, size: const Size(320, 568));
      await openEvent(tester, container);
      final add = locale.languageCode == 'ar' ? 'أضف تذكرة General' : 'Add one General ticket';
      await tapTooltip(tester, add, times: 2);
      await scrollTo(tester, find.byKey(const Key('sold-out-toggle')));
      await tester.tap(find.byKey(const Key('sold-out-toggle')));
      await tester.pumpAndSettle();
      if (locale.languageCode == 'ar') {
        expect(Directionality.of(tester.element(find.byKey(const Key('continue-booking')))), TextDirection.rtl);
        expect(find.text('متابعة الحجز'), findsOneWidget);
      }
      expect(tester.takeException(), isNull);
    });
  }
}
