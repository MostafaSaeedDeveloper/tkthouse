import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:tkthouse_mobile/src/core/router/app_router.dart';

import '../support/fake_api.dart';
import '../support/test_app.dart';

Future<void> _openTicket(WidgetTester tester, FakeApiAdapter api) async {
  api.on('GET me', {'data': userJson()});
  stubHome(api);
  final container = await pumpTktApp(tester, api: api, token: '1|tkt_test');
  container.read(routerProvider).go(Routes.ticket('tkt-uuid-1'));
  await tester.pumpAndSettle();
}

void main() {
  testWidgets('QR is drawn on-device when the server marks it visible', (tester) async {
    final api = FakeApiAdapter()..on('GET me/tickets/tkt-uuid-1', {'data': ticketJson(qr: {'state': 'visible', 'payload': '000123001', 'format': 'qr'})});
    await _openTicket(tester, api);
    expect(find.byKey(const Key('ticket-qr')), findsOneWidget);
    expect(find.byKey(const Key('ticket-qr-hidden')), findsNothing);
  });

  testWidgets('QR is hidden for a used ticket even if a payload were sent', (tester) async {
    final api = FakeApiAdapter()..on('GET me/tickets/tkt-uuid-1', {'data': ticketJson(status: 'used', qr: {'state': 'unavailable', 'reason': 'checked_in'})});
    await _openTicket(tester, api);
    expect(find.byKey(const Key('ticket-qr')), findsNothing);
    expect(find.byKey(const Key('ticket-qr-hidden')), findsOneWidget);
    expect(find.text('Used'), findsOneWidget);
  });

  testWidgets('a ticket that is not yours shows a not-found error', (tester) async {
    final api = FakeApiAdapter(); // unknown ticket → 404 from the fake server
    await _openTicket(tester, api);
    expect(find.byKey(const Key('ticket-qr')), findsNothing);
    expect(find.text('Try again'), findsOneWidget);
  });

  testWidgets('tickets list never shows ticket numbers', (tester) async {
    final api = FakeApiAdapter()
      ..on('GET me', {'data': userJson()})
      ..on('GET me/tickets', {'data': [ticketJson(), ticketJson(id: 'tkt-uuid-2', relationship: ['holder'])]});
    stubHome(api);
    final container = await pumpTktApp(tester, api: api, token: '1|tkt_test');
    container.read(routerProvider).go(Routes.tickets);
    await tester.pumpAndSettle();
    expect(find.text('General Admission'), findsNWidgets(2));
    expect(find.text('Assigned to you'), findsOneWidget);
    expect(find.textContaining('000123'), findsNothing);
  });
}
