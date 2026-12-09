import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:tkthouse_mobile/src/core/router/app_router.dart';
import 'package:tkthouse_mobile/src/features/auth/application/auth_controller.dart';

import '../support/fake_api.dart';
import '../support/test_app.dart';

void main() {
  testWidgets('home shows events from the API (nothing invented)', (tester) async {
    final api = FakeApiAdapter();
    stubHome(api);
    await pumpTktApp(tester, api: api);

    expect(find.text('Featured Fest'), findsWidgets);
    expect(find.text('Synthetic Night'), findsWidgets);
    expect(api.requests.where((r) => r.headers.containsKey('Authorization')), isEmpty);
  });

  testWidgets('API failure shows an error state and Retry reloads', (tester) async {
    final api = FakeApiAdapter()
      ..on('GET events/featured', {'message': 'Server Error', 'code': 'server_error'}, status: 500)
      ..on('GET events', {'message': 'Server Error', 'code': 'server_error'}, status: 500);
    await pumpTktApp(tester, api: api);
    expect(find.text('Try again'), findsWidgets);

    stubHome(api);
    // Featured and upcoming sections fail and retry independently.
    while (find.text('Try again').evaluate().isNotEmpty) {
      await tester.ensureVisible(find.text('Try again').first);
      await tester.tap(find.text('Try again').first);
      await tester.pumpAndSettle();
    }
    expect(find.text('Try again'), findsNothing);
    expect(find.text('Synthetic Night'), findsWidgets);
  });

  testWidgets('protected routes redirect to login when signed out', (tester) async {
    final api = FakeApiAdapter();
    stubHome(api);
    final container = await pumpTktApp(tester, api: api);

    container.read(routerProvider).go(Routes.orders);
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('login-submit')), findsOneWidget);
    expect(api.requests.where((r) => r.uri.path.contains('me/orders')), isEmpty);
  });

  testWidgets('tickets tab shows a sign-in prompt and no data when signed out', (tester) async {
    final api = FakeApiAdapter();
    stubHome(api);
    await pumpTktApp(tester, api: api);

    await tester.tap(find.text('Tickets').last);
    await tester.pumpAndSettle();
    expect(find.text('Sign in'), findsWidgets);
    expect(api.requests.where((r) => r.uri.path.contains('me/tickets')), isEmpty);
  });

  testWidgets('password sign-in stores the session and returns to the requested page', (tester) async {
    final api = FakeApiAdapter()
      ..on('POST auth/login', {'data': {'token': '1|tkt_test', 'token_type': 'Bearer', 'expires_at': null, 'user': userJson()}})
      ..on('GET me/orders', page([]));
    stubHome(api);
    final container = await pumpTktApp(tester, api: api);

    container.read(routerProvider).go(Routes.orders);
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('login-field')), 'customer@example.test');
    await tester.enterText(find.byKey(const Key('password-field')), 'Password123!');
    await tester.tap(find.byKey(const Key('login-submit')));
    await tester.pumpAndSettle();

    expect(container.read(authControllerProvider), isA<AuthSignedIn>());
    expect(find.text('No orders yet'), findsOneWidget);
    expect(api.requests.last.headers['Authorization'], 'Bearer 1|tkt_test');
  });

  testWidgets('wrong credentials show the server message', (tester) async {
    final api = FakeApiAdapter()..on('POST auth/login', {'message': 'These credentials do not match our records.', 'code': 'invalid_credentials'}, status: 422);
    stubHome(api);
    final container = await pumpTktApp(tester, api: api);

    container.read(routerProvider).go(Routes.login);
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('login-field')), 'x@example.test');
    await tester.enterText(find.byKey(const Key('password-field')), 'nope');
    await tester.tap(find.byKey(const Key('login-submit')));
    await tester.pumpAndSettle();
    expect(find.text('These credentials do not match our records.'), findsOneWidget);
  });

  testWidgets('a stored token is validated on launch and a 401 signs out', (tester) async {
    final api = FakeApiAdapter()..on('GET me', {'message': 'Unauthenticated.', 'code': 'unauthenticated'}, status: 401);
    stubHome(api);
    final container = await pumpTktApp(tester, api: api, token: '1|tkt_expired');
    expect(container.read(authControllerProvider), isA<AuthSignedOut>());
  });

  testWidgets('book button opens the booking flow without creating anything', (tester) async {
    final api = FakeApiAdapter()
      ..on('GET events/synthetic-night', {
        'data': {
          ...eventJson(),
          'description_html': '<p>Synthetic</p>',
          'description_text': 'Synthetic',
          'house_rules': <String>[],
          'gallery': <Object>[],
          'lineup': <Object>[],
          'fees': <Object>[],
          'ticket_types': [
            {'id': 1, 'name': 'General', 'status': 'available', 'is_available': true, 'price': {'amount': '750.00', 'currency': 'EGP'}, 'current_price': {'amount': '750.00', 'currency': 'EGP'}, 'is_couple': false, 'quantity': {'min': 1, 'max': 10, 'step': 1}},
          ],
          'requires_booking_approval': false,
          'share_url': 'http://web.test/events/synthetic-night',
        },
      });
    stubHome(api);
    final container = await pumpTktApp(tester, api: api);

    container.read(routerProvider).go(Routes.event('synthetic-night'));
    await tester.pumpAndSettle();
    expect(find.text('General'), findsOneWidget);
    expect(find.text('EGP 750'), findsWidgets);

    await tester.tap(find.text('Book tickets'));
    await tester.pumpAndSettle();
    expect(find.text('Step 1 of 4 · Tickets'), findsOneWidget);
    expect(find.text('Choose your tickets'), findsOneWidget);
    // Opening the flow prices nothing and creates nothing until a ticket is chosen.
    expect(api.requests.where((r) => r.method == 'POST'), isEmpty);
  });

  testWidgets('sign-in ignores an off-site return location', (tester) async {
    final api = FakeApiAdapter()..on('POST auth/login', {'data': {'token': '1|tkt_test', 'token_type': 'Bearer', 'expires_at': null, 'user': userJson()}});
    stubHome(api);
    final container = await pumpTktApp(tester, api: api);

    container.read(routerProvider).go('/login?from=//evil.test/phish');
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('login-field')), 'customer@example.test');
    await tester.enterText(find.byKey(const Key('password-field')), 'Password123!');
    await tester.tap(find.byKey(const Key('login-submit')));
    await tester.pumpAndSettle();

    expect(container.read(routerProvider).routerDelegate.currentConfiguration.uri.path, Routes.account);
    expect(find.text('Test Customer'), findsOneWidget);
  });
}
