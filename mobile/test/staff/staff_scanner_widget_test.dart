import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:tkthouse_mobile/src/core/storage/token_storage.dart';
import 'package:tkthouse_mobile/src/features/staff/presentation/staff_scanner_screen.dart';

import '../support/fake_api.dart';
import '../support/test_app.dart';
import 'staff_fakes.dart';

void main() {
  late FakeApiAdapter api;
  late FakeCamera camera;
  late MemoryTokenStorage staffStorage;

  setUp(() {
    api = FakeApiAdapter();
    stubHome(api);
    stubStaff(api);
    camera = FakeCamera();
    staffStorage = MemoryTokenStorage(null);
  });

  Future<void> openStaff(WidgetTester tester, {Locale? locale}) async {
    await pumpTktApp(tester, api: api, locale: locale, extraOverrides: staffOverrides(api, staffStorage, camera));
    await tester.tap(find.byIcon(Icons.person_outline_rounded).last);
    await tester.pumpAndSettle();
    await tester.scrollUntilVisible(find.byKey(const Key('open-staff-scanner')), 200);
    await tester.tap(find.byKey(const Key('open-staff-scanner')));
    await tester.pumpAndSettle();
  }

  Future<void> signIn(WidgetTester tester) async {
    await tester.enterText(find.descendant(of: find.byKey(const Key('staff-login')), matching: find.byType(EditableText)), 'door');
    await tester.enterText(find.descendant(of: find.byKey(const Key('staff-password')), matching: find.byType(EditableText)), 'secret');
    await tester.tap(find.byKey(const Key('staff-sign-in')));
    await tester.pumpAndSettle();
  }

  testWidgets('staff sign-in → event list → native scanner → valid → auto-resume → duplicate → continue', (tester) async {
    await openStaff(tester);
    expect(find.text('Staff scanner sign-in'), findsOneWidget);
    await signIn(tester);

    expect(find.text('Choose an event'), findsOneWidget);
    expect(find.byKey(const Key('staff-event-7')), findsOneWidget);
    expect(find.byKey(const Key('staff-event-8')), findsOneWidget);
    expect(await staffStorage.read(), 'staff-token');

    await tester.tap(find.byKey(const Key('staff-event-7')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('fake-camera')), findsOneWidget);

    // Step 1: reading the QR only looks the ticket up.
    api.on('POST staff/events/7/lookup', scanBody('ready'));
    api.on('POST staff/events/7/check-in', scanBody('admitted'));
    camera.present('00012300401');
    await tester.pump();
    expect(find.byKey(const Key('scan-checking')), findsOneWidget);
    await tester.pump(const Duration(milliseconds: 50));
    await tester.pump();
    expect(find.byKey(const Key('scan-result-ready')), findsOneWidget);
    expect(find.text('Valid ticket — not checked in yet'), findsOneWidget);
    expect(find.text('Synthetic Guest'), findsOneWidget);
    expect(find.text('VIP'), findsOneWidget);
    expect(api.calls('POST staff/events/7/check-in'), isEmpty);
    // A "ready" card waits for staff: it never turns into an admission on its own.
    await tester.pump(const Duration(seconds: 5));
    expect(find.byKey(const Key('scan-result-ready')), findsOneWidget);
    expect(api.calls('POST staff/events/7/check-in'), isEmpty);

    // Step 2: staff press "Check in".
    await tester.tap(find.byKey(const Key('scan-check-in')));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 50));
    await tester.pump();
    expect(find.byKey(const Key('scan-result-admitted')), findsOneWidget);
    expect(find.text('Valid — admit'), findsOneWidget);
    expect(api.calls('POST staff/events/7/check-in'), hasLength(1));
    expect((api.calls('POST staff/events/7/check-in').single.data as Map)['code'], '00012300401');

    // Admissions resume on their own.
    await tester.pump(StaffScannerScreen.autoResumeAfter + const Duration(milliseconds: 100));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('scan-result-admitted')), findsNothing);
    expect(find.byKey(const Key('scan-manual')), findsOneWidget);

    // The same QR still in front of the camera right after resuming is ignored (no second request)…
    camera.present('00012300401');
    await tester.pumpAndSettle();
    expect(api.calls('POST staff/events/7/lookup'), hasLength(1));

    // …another ticket the server reports as already used must be dismissed by hand.
    api.on('POST staff/events/7/lookup', scanBody('already_checked_in'));
    camera.present('TKH-ABCDEFGHIJKLMNOPQRSTUVWXYZ');
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('scan-result-alreadyCheckedIn')), findsOneWidget);
    expect(find.textContaining('Checked in at'), findsOneWidget);
    await tester.pump(const Duration(seconds: 5));
    expect(find.byKey(const Key('scan-result-alreadyCheckedIn')), findsOneWidget, reason: 'rejections never disappear by themselves');
    await tester.tap(find.byKey(const Key('scan-continue')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('scan-result-alreadyCheckedIn')), findsNothing);
  });

  testWidgets('each rejection has its own result card; none of them is green', (tester) async {
    await openStaff(tester);
    await signIn(tester);
    await tester.tap(find.byKey(const Key('staff-event-7')));
    await tester.pumpAndSettle();

    final cases = {
      'canceled': ('scan-result-canceled', 'Canceled — do not admit'),
      'refunded': ('scan-result-refunded', 'Refunded — do not admit'),
      'wrong_event': ('scan-result-wrongEvent', 'Wrong event — do not admit'),
      'not_found': ('scan-result-invalid', 'Invalid QR — no ticket found'),
    };
    var n = 0;
    for (final MapEntry(key: result, value: (key, title)) in cases.entries) {
      api.on('POST staff/events/7/lookup', scanBody(result, ticket: result == 'wrong_event' ? {'ticket_number': '00055500101', 'event_name': 'Other Night'} : null));
      camera.present('0001230040${n++}');
      await tester.pumpAndSettle();
      expect(find.byKey(Key(key)), findsOneWidget, reason: result);
      expect(find.text(title), findsOneWidget);
      if (result == 'wrong_event') expect(find.text('This ticket is for: Other Night'), findsOneWidget);
      if (result == 'refunded') expect(find.text('Refunded on 10 Dec.'), findsOneWidget);
      await tester.tap(find.byKey(const Key('scan-continue')));
      await tester.pumpAndSettle();
    }
  });

  testWidgets('offline: red banner, "do not admit", nothing admitted', (tester) async {
    await openStaff(tester);
    await signIn(tester);
    await tester.tap(find.byKey(const Key('staff-event-7')));
    await tester.pumpAndSettle();

    api.offline = true;
    camera.present('00012300401');
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('scan-offline-banner')), findsOneWidget);
    expect(find.byKey(const Key('scan-result-offline')), findsOneWidget);
    expect(find.byKey(const Key('scan-result-admitted')), findsNothing);
  });

  testWidgets('camera permission denied: message, and manual entry still works (sent as "manual")', (tester) async {
    camera.denied = true;
    await openStaff(tester);
    await signIn(tester);
    await tester.tap(find.byKey(const Key('staff-event-7')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('fake-camera-denied')), findsOneWidget);
    expect(find.widgetWithText(FilledButton, 'Enter ticket number'), findsOneWidget, reason: 'manual entry becomes the main action');

    api.on('POST staff/events/7/lookup', scanBody('ready'));
    api.on('POST staff/events/7/check-in', scanBody('admitted'));
    await tester.tap(find.byKey(const Key('scan-manual')));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('scan-manual-field')), '00012300401');
    await tester.tap(find.byKey(const Key('scan-manual-submit')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('scan-result-ready')), findsOneWidget);
    expect((api.calls('POST staff/events/7/lookup').single.data as Map)['source'], 'manual');
    await tester.tap(find.byKey(const Key('scan-check-in')));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 50));
    await tester.pump();
    expect(find.byKey(const Key('scan-result-admitted')), findsOneWidget);
    final body = api.calls('POST staff/events/7/check-in').single.data as Map;
    expect(body['source'], 'manual');
    await tester.pump(const Duration(seconds: 3));
  });

  testWidgets('session expiry during scanning returns to sign-in with a notice', (tester) async {
    await openStaff(tester);
    await signIn(tester);
    await tester.tap(find.byKey(const Key('staff-event-7')));
    await tester.pumpAndSettle();

    api.on('POST staff/events/7/lookup', {'message': 'Unauthenticated.', 'code': 'unauthenticated'}, status: 401);
    camera.present('00012300401');
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('staff-session-expired')), findsOneWidget);
    expect(find.byKey(const Key('fake-camera')), findsNothing);
    expect(await staffStorage.read(), isNull);
  });

  testWidgets('only one permitted event: the scanner opens straight away', (tester) async {
    stubStaff(api, events: [staffEvent(7, 'Synthetic Night')]);
    await openStaff(tester);
    await signIn(tester);
    expect(find.byKey(const Key('fake-camera')), findsOneWidget);
    expect(find.text('Synthetic Night'), findsOneWidget);
  });

  testWidgets('wrong password and accounts without scanner access are refused at sign-in', (tester) async {
    await openStaff(tester);
    api.on('POST staff/auth/login', {'message': 'No scanner access.', 'code': 'scanner_not_permitted'}, status: 403);
    await signIn(tester);
    expect(find.text('This account does not have scanner access. Ask an administrator.'), findsOneWidget);
    expect(await staffStorage.read(), isNull);
    expect(find.text('Choose an event'), findsNothing);
  });

  testWidgets('dashboard: server counts, recent scans, load more, last result', (tester) async {
    api.onRequest('GET staff/events/7/summary', (r) {
      final p2 = r.uri.queryParameters['page'] == '2';
      return (
        status: 200,
        body: {
          'data': {
            'counts': {'checked_in': 120, 'remaining': 380, 'canceled': 4, 'refunded': 6, 'rejected_scans': 17},
            'recent': [
              if (!p2) {'id': 2, 'at': '2026-12-11T20:01:00+00:00', 'result': 'already_checked_in', 'ticket_number': '00012300401', 'by_me': true},
              if (!p2) {'id': 1, 'at': '2026-12-11T20:00:00+00:00', 'result': 'admitted', 'ticket_number': '00012300401', 'by_me': false},
              if (p2) {'id': 0, 'at': '2026-12-11T19:59:00+00:00', 'result': 'canceled', 'ticket_number': '00012300301', 'by_me': false},
            ],
            'recent_meta': {'page': p2 ? 2 : 1, 'per_page': 2, 'last_page': 2, 'total': 3},
            'counted_at': '2026-12-11T20:05:00+00:00',
          },
        },
      );
    });
    await openStaff(tester);
    await signIn(tester);
    await tester.tap(find.byKey(const Key('staff-event-7')));
    await tester.pumpAndSettle();
    api.on('POST staff/events/7/lookup', scanBody('refunded'));
    camera.present('00012300401');
    await tester.pumpAndSettle();

    await tester.tap(find.byKey(const Key('scan-open-dashboard')));
    await tester.pumpAndSettle();
    expect(find.text('120'), findsOneWidget);
    expect(find.text('380'), findsOneWidget);
    expect(find.text('17'), findsOneWidget);
    expect(find.byKey(const Key('dash-recent-2')), findsOneWidget);
    expect(find.byKey(const Key('dash-recent-0')), findsNothing);
    await tester.scrollUntilVisible(find.byKey(const Key('dash-load-more')), 200);
    await tester.tap(find.byKey(const Key('dash-load-more')));
    await tester.pumpAndSettle();
    await tester.scrollUntilVisible(find.byKey(const Key('dash-recent-0')), 200);
    expect(find.byKey(const Key('dash-recent-0')), findsOneWidget);
    expect(find.byKey(const Key('dash-load-more')), findsNothing);
    await tester.scrollUntilVisible(find.byKey(const Key('scan-result-refunded')), 200);
    expect(find.byKey(const Key('scan-result-refunded')), findsOneWidget);

    // Back to the same scanner (not a second camera).
    await tester.scrollUntilVisible(find.byKey(const Key('dash-open-scanner')), -200);
    await tester.tap(find.byKey(const Key('dash-open-scanner')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('fake-camera')), findsOneWidget);
  });

  testWidgets('Arabic: right-to-left, Arabic result text', (tester) async {
    await openStaff(tester, locale: const Locale('ar'));
    await signIn(tester);
    await tester.tap(find.byKey(const Key('staff-event-7')));
    await tester.pumpAndSettle();
    expect(Directionality.of(tester.element(find.byKey(const Key('fake-camera')))), TextDirection.rtl);

    api.on('POST staff/events/7/lookup', scanBody('canceled'));
    camera.present('TKH-ABCDEFGHIJKLMNOPQRSTUVWXYZ');
    await tester.pumpAndSettle();
    expect(find.text('ملغاة — لا تسمح بالدخول'), findsOneWidget);
    expect(find.text('متابعة المسح'), findsOneWidget);
  });

  testWidgets('a "ready" ticket can be dismissed without checking it in', (tester) async {
    await openStaff(tester);
    await signIn(tester);
    await tester.tap(find.byKey(const Key('staff-event-7')));
    await tester.pumpAndSettle();

    api.on('POST staff/events/7/lookup', scanBody('ready'));
    camera.present('00012300401');
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('scan-result-ready')), findsOneWidget);
    expect(find.text("Don't check in — scan next"), findsOneWidget);
    await tester.tap(find.byKey(const Key('scan-continue')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('scan-result-ready')), findsNothing);
    expect(api.calls('POST staff/events/7/check-in'), isEmpty);
  });
}
