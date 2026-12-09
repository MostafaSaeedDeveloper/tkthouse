import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:tkthouse_mobile/src/core/router/app_router.dart';

import '../support/fake_api.dart';
import '../support/test_app.dart';

void main() {
  for (final (name, size) in [('small phone 320x568', const Size(320, 568)), ('large phone 430x932', const Size(430, 932))]) {
    for (final locale in [const Locale('en'), const Locale('ar')]) {
      testWidgets('$name renders key screens without overflow (${locale.languageCode})', (tester) async {
        final api = FakeApiAdapter()
          ..on('GET me', {'data': userJson()})
          ..on('GET me/orders', page([
            {
              'order_number': 'TKT-000123',
              'status': 'paid',
              'status_label': 'Paid',
              'status_variant': 'success',
              'payment_status': {'label': 'Paid', 'variant': 'success'},
              'payment_overdue': false,
              'placed_at': '2026-11-01T18:00:00Z',
              'event': ticketJson()['event'],
              'total': {'amount': '1500.00', 'currency': 'EGP'},
              'tickets_count': 2,
            },
          ]))
          ..on('GET me/tickets', {'data': [ticketJson()]});
        stubHome(api);
        final container = await pumpTktApp(tester, api: api, token: '1|tkt_test', locale: locale, size: size);
        final router = container.read(routerProvider);

        for (final path in [Routes.home, Routes.events, Routes.tickets, Routes.account, Routes.orders, Routes.login, Routes.register]) {
          router.go(path);
          await tester.pumpAndSettle();
          expect(tester.takeException(), isNull, reason: 'overflow/exception on $path');
        }
      });
    }
  }

  testWidgets('Arabic switches the app to right-to-left', (tester) async {
    final api = FakeApiAdapter();
    stubHome(api);
    await pumpTktApp(tester, api: api, locale: const Locale('ar'));
    final dir = Directionality.of(tester.element(find.byType(NavigationBar)));
    expect(dir, TextDirection.rtl);
    expect(find.text('الرئيسية'), findsOneWidget);
  });

  testWidgets('English is left-to-right', (tester) async {
    final api = FakeApiAdapter();
    stubHome(api);
    await pumpTktApp(tester, api: api, locale: const Locale('en'));
    expect(Directionality.of(tester.element(find.byType(NavigationBar))), TextDirection.ltr);
  });
}
