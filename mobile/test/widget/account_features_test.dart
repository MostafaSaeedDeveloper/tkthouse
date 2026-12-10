import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:tkthouse_mobile/src/core/router/app_router.dart';
import 'package:tkthouse_mobile/src/features/notifications/push_service.dart';

import '../support/fake_api.dart';
import '../support/test_app.dart';

Future<void> _signedInAt(WidgetTester tester, FakeApiAdapter api, String location) async {
  api.on('GET me', {'data': userJson()});
  stubHome(api);
  final container = await pumpTktApp(tester, api: api, token: '1|tkt_test');
  container.read(routerProvider).go(location);
  await tester.pumpAndSettle();
}

void main() {
  testWidgets('profile edits send only name and phone and show the saved values', (tester) async {
    final api = FakeApiAdapter()
      ..onRequest('PATCH me', (r) {
        final body = (r.data as Map).cast<String, dynamic>();
        return (status: 200, body: {'data': {...userJson(), 'name': body['name'], 'phone': body['phone']}});
      });
    await _signedInAt(tester, api, Routes.profile);

    await tester.enterText(find.descendant(of: find.byKey(const Key('profile-name')), matching: find.byType(TextFormField)), 'Mona Edited');
    await tester.enterText(find.descendant(of: find.byKey(const Key('profile-phone')), matching: find.byType(TextFormField)), '+201000000999');
    await tester.tap(find.byKey(const Key('profile-save')));
    await tester.pumpAndSettle();

    final sent = (api.calls('PATCH me').single.data as Map).cast<String, dynamic>();
    expect(sent.keys.toSet(), {'name', 'phone'});
    expect(sent['name'], 'Mona Edited');
    expect(find.text('Your details were saved.'), findsOneWidget);
  });

  testWidgets('support offers the refund and cancellation rules next to contact, privacy and terms', (tester) async {
    final api = FakeApiAdapter();
    await _signedInAt(tester, api, Routes.account);
    await tester.scrollUntilVisible(find.text('Refunds & cancellations'), 200, scrollable: find.byType(Scrollable).first);
    expect(find.text('Refunds & cancellations'), findsOneWidget);
    expect(find.text('Terms & conditions'), findsOneWidget);
  });

  testWidgets('a frozen account (open deletion request) shows the server refusal when saving the profile', (tester) async {
    const msg = 'Your account has an open deletion request, so your details cannot be changed. Contact support to cancel the request.';
    final api = FakeApiAdapter()..onRequest('PATCH me', (r) => (status: 409, body: {'message': msg, 'code': 'deletion_pending'}));
    await _signedInAt(tester, api, Routes.profile);
    await tester.tap(find.byKey(const Key('profile-save')));
    await tester.pumpAndSettle();
    expect(find.text(msg), findsOneWidget);
  });

  testWidgets('profile is behind sign-in', (tester) async {
    final api = FakeApiAdapter();
    stubHome(api);
    final container = await pumpTktApp(tester, api: api);
    container.read(routerProvider).go(Routes.profile);
    await tester.pumpAndSettle();
    expect(container.read(routerProvider).routeInformationProvider.value.uri.path, Routes.login);
  });

  testWidgets('email change asks for the password, then a code, and shows the server message on errors', (tester) async {
    final api = FakeApiAdapter()
      ..on('POST me/email', {'message': 'sent'})
      ..on('POST me/email/confirm', {'message': 'That code is not valid or has expired.', 'code': 'invalid_code'}, status: 422);
    await _signedInAt(tester, api, Routes.profile);

    await tester.tap(find.byKey(const Key('change-email')));
    await tester.pumpAndSettle();
    await tester.enterText(find.descendant(of: find.byKey(const Key('new-email')), matching: find.byType(TextFormField)), 'new@example.test');
    await tester.enterText(find.descendant(of: find.byKey(const Key('current-password')), matching: find.byType(TextFormField)), 'secret-pass');
    await tester.tap(find.byKey(const Key('email-step')));
    await tester.pumpAndSettle();

    final sent = (api.calls('POST me/email').single.data as Map).cast<String, dynamic>();
    expect(sent, {'email': 'new@example.test', 'current_password': 'secret-pass'});
    expect(find.byKey(const Key('email-code')), findsOneWidget);

    await tester.enterText(find.descendant(of: find.byKey(const Key('email-code')), matching: find.byType(TextFormField)), '123456');
    await tester.tap(find.byKey(const Key('email-step')));
    await tester.pumpAndSettle();
    expect(find.text('That code is not valid or has expired.'), findsOneWidget);
  });

  testWidgets('account deletion request signs the customer out', (tester) async {
    final api = FakeApiAdapter()
      ..on('GET me/deletion-request', {'data': null})
      ..on('POST me/deletion-request', {'message': 'received', 'data': {'status': 'pending', 'reference': 'DEL-000042', 'open': true}}, status: 202);
    await _signedInAt(tester, api, Routes.profile);

    await tester.ensureVisible(find.byKey(const Key('delete-account')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('delete-account')));
    await tester.pumpAndSettle();
    // An explicit confirmation is needed before anything is sent.
    await tester.tap(find.byKey(const Key('confirm-delete')));
    await tester.pumpAndSettle();
    expect(api.calls('POST me/deletion-request'), isEmpty);
    expect(find.textContaining('is not deleted straight away'), findsOneWidget);
    await tester.tap(find.byKey(const Key('delete-understand')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('confirm-delete')));
    await tester.pumpAndSettle();

    final sent = api.calls('POST me/deletion-request').single.data as Map;
    expect(sent['confirm'], true);
    expect(sent['locale'], 'en');
    expect(find.text("Request DEL-000042 received. Your account is not deleted yet. We'll email you once it is."), findsOneWidget);
    expect(find.byKey(const Key('open-profile')), findsNothing); // signed-out account tab
  });

  testWidgets('an open deletion request is shown instead of the delete button', (tester) async {
    final api = FakeApiAdapter()
      ..on('GET me/deletion-request', {'data': {'reference': 'DEL-000007', 'status': 'in_review', 'open': true, 'on_hold': true, 'requested_at': '2026-12-01T10:00:00Z'}});
    await _signedInAt(tester, api, Routes.profile);

    await tester.ensureVisible(find.byKey(const Key('deletion-status')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('delete-account')), findsNothing);
    expect(find.textContaining("Request DEL-000007: your account can't be deleted yet"), findsOneWidget);
  });

  testWidgets('notification preferences are loaded and saved per switch', (tester) async {
    final api = FakeApiAdapter()
      ..on('GET me/notification-preferences', {'data': {'transactional': true, 'event_reminders': true, 'marketing': false, 'push_available': false}})
      ..onRequest('PUT me/notification-preferences', (r) => (status: 200, body: {'data': {'transactional': true, 'event_reminders': true, 'marketing': (r.data as Map)['marketing'] ?? false, 'push_available': false}}));
    await _signedInAt(tester, api, Routes.notifications);

    expect(find.textContaining('not available in this version'), findsOneWidget); // honest when push is off
    await tester.tap(find.byKey(const Key('pref-marketing')));
    await tester.pumpAndSettle();
    expect(jsonEncode(api.calls('PUT me/notification-preferences').single.data), '{"marketing":true}');
    expect(tester.widget<SwitchListTile>(find.byKey(const Key('pref-marketing'))).value, isTrue);
  });

  testWidgets('invoice download is offered for paid orders only and reports errors', (tester) async {
    final api = FakeApiAdapter()
      ..on('GET me/orders/A100', {'data': orderJson(number: 'A100', status: 'paid')})
      ..on('GET me/orders/A100/invoice', {'message': 'An invoice is available once the order is paid.', 'code': 'invoice_unavailable'}, status: 409);
    await _signedInAt(tester, api, Routes.order('A100'));

    await tester.ensureVisible(find.byKey(const Key('invoice-pdf')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('invoice-pdf')));
    await tester.pumpAndSettle();
    expect(find.text('An invoice is available once the order is paid.'), findsOneWidget);
  });

  test('push taps only open allow-listed in-app screens', () {
    expect(safePushRoute('/tickets'), '/tickets');
    expect(safePushRoute('/account/orders/A-100'), '/account/orders/A-100');
    expect(safePushRoute('/events/new-year_2027'), '/events/new-year_2027');
    for (final bad in ['https://evil.test', '//evil.test/x', '/pay/A1', '/account/orders/A1?token=x', '/tickets/../account', 'javascript:alert(1)', null]) {
      expect(safePushRoute(bad), isNull, reason: '$bad');
    }
  });
}
