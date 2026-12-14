import 'dart:async';
import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:tkthouse_mobile/src/core/storage/token_storage.dart';
import 'package:tkthouse_mobile/src/features/staff/application/staff_controllers.dart';
import 'package:tkthouse_mobile/src/features/staff/data/staff_models.dart';

import '../support/fake_api.dart';
import 'staff_fakes.dart';

/// The scanner screen keeps its controllers alive by watching them; tests do the same.
ProviderContainer keepAlive(ProviderContainer c) {
  c.listen(scanControllerProvider(7), (_, _) {});
  c.listen(scanControllerProvider(9), (_, _) {});
  c.listen(staffSummaryProvider(7), (_, _) {});
  return c;
}

/// Answers after [gate] completes, or fails like a timeout — for in-flight and timeout cases.
class _SlowAdapter implements HttpClientAdapter {
  _SlowAdapter(this.gate, {this.timeout = false});

  final Completer<void> gate;
  final bool timeout;
  int calls = 0;

  @override
  Future<ResponseBody> fetch(RequestOptions options, Stream<Uint8List>? requestStream, Future<void>? cancelFuture) async {
    if (options.uri.path.endsWith('/lookup')) calls++;
    await gate.future;
    if (timeout) throw DioException(requestOptions: options, type: DioExceptionType.receiveTimeout);
    return ResponseBody.fromString(jsonEncode(scanBody('ready')), 200, headers: {
      Headers.contentTypeHeader: ['application/json'],
    });
  }

  @override
  void close({bool force = false}) {}
}

void main() {
  late FakeApiAdapter api;

  setUp(() {
    api = FakeApiAdapter();
    stubStaff(api);
  });

  test('reading a code only looks it up; each lookup result maps to its own outcome; codes are sent verbatim', () async {
    final c = keepAlive(staffContainer(api, staffToken: 'staff-token'));
    addTearDown(c.dispose);
    final expected = {
      'ready': ScanResultKind.ready,
      'already_checked_in': ScanResultKind.alreadyCheckedIn,
      'canceled': ScanResultKind.canceled,
      'refunded': ScanResultKind.refunded,
      'wrong_event': ScanResultKind.wrongEvent,
      'not_found': ScanResultKind.invalid,
    };
    final codes = ['00012300401', 'TKH-ABCDEFGHIJKLMNOPQRSTUVWXYZ'];
    var i = 0;
    for (final entry in expected.entries) {
      api.on('POST staff/events/7/lookup', scanBody(entry.key));
      final ctl = c.read(scanControllerProvider(7).notifier);
      final code = codes[i++ % 2];
      final outcome = await ctl.submit(code);
      expect(outcome!.kind, entry.value, reason: entry.key);
      expect(outcome.kind.admits, isFalse, reason: 'a lookup never admits');
      final sent = jsonDecode(jsonEncode(api.calls('POST staff/events/7/lookup').last.data)) as Map;
      expect(sent['code'], code);
      expect(sent['source'], 'camera');
      ctl.resume();
    }
    expect(api.calls('POST staff/events/7/check-in'), isEmpty, reason: 'nothing is checked in without the staff action');
    final last = api.calls('POST staff/events/7/lookup').last;
    expect(last.headers['Authorization'], 'Bearer staff-token', reason: 'staff calls carry the staff token, never the customer token');
  });

  test('"Check in" sends the same code once and only after a "ready" lookup', () async {
    final c = keepAlive(staffContainer(api, staffToken: 'staff-token'));
    addTearDown(c.dispose);
    final ctl = c.read(scanControllerProvider(7).notifier);

    expect(await ctl.checkIn(), isNull, reason: 'nothing on screen to check in');

    api.on('POST staff/events/7/lookup', scanBody('canceled'));
    await ctl.submit('00012300301');
    expect(await ctl.checkIn(), isNull, reason: 'a refused ticket has no check-in');
    ctl.resume();

    api.on('POST staff/events/7/lookup', scanBody('ready'));
    api.on('POST staff/events/7/check-in', scanBody('admitted'));
    await ctl.submit('TKH-ABCDEFGHIJKLMNOPQRSTUVWXYZ', manual: true);
    expect(c.read(scanControllerProvider(7)).outcome!.kind, ScanResultKind.ready);
    final pressed = ctl.checkIn();
    expect(await ctl.checkIn(), isNull, reason: 'a second press while the first is in flight is ignored');
    final outcome = await pressed;
    expect(outcome!.kind, ScanResultKind.admitted);
    expect(outcome.kind.admits, isTrue);
    final sent = api.calls('POST staff/events/7/check-in').single.data as Map;
    expect(sent['code'], 'TKH-ABCDEFGHIJKLMNOPQRSTUVWXYZ');
    expect(sent['source'], 'manual');
    expect(await ctl.checkIn(), isNull, reason: 'after the answer there is nothing left to check in');

    // A "ready" ticket that staff dismiss stays unchanged: no check-in request.
    ctl.resume();
    api.on('POST staff/events/7/lookup', scanBody('ready'));
    await ctl.submit('00099900101');
    ctl.resume();
    expect(await ctl.checkIn(), isNull);
    expect(api.calls('POST staff/events/7/check-in'), hasLength(1));

    // Another device checked it in between lookup and the button: the server says so, the app shows it.
    api.on('POST staff/events/7/check-in', scanBody('already_checked_in'));
    await ctl.submit('00088800101', manual: true);
    expect((await ctl.checkIn())!.kind, ScanResultKind.alreadyCheckedIn);
  });

  test('inconsistent server answers are never shown as valid or ready', () async {
    final c = keepAlive(staffContainer(api, staffToken: 'staff-token'));
    addTearDown(c.dispose);
    final ctl = c.read(scanControllerProvider(7).notifier);
    api.on('POST staff/events/7/lookup', scanBody('ready', canCheckIn: false));
    expect((await ctl.submit('00012300401'))!.kind, ScanResultKind.error);
    ctl.resume();

    api.on('POST staff/events/7/lookup', scanBody('ready'));
    api.on('POST staff/events/7/check-in', scanBody('admitted', admitted: false));
    await ctl.submit('00099900101');
    final outcome = await ctl.checkIn();
    expect(outcome!.kind, ScanResultKind.error);
    expect(outcome.kind.admits, isFalse);
  });

  test('one request at a time: frames during a request or while a result is shown are dropped', () async {
    final gate = Completer<void>();
    final slow = _SlowAdapter(gate);
    final c = keepAlive(staffContainer(slow, staffToken: 'staff-token'));
    addTearDown(c.dispose);
    final ctl = c.read(scanControllerProvider(7).notifier);

    final first = ctl.submit('00012300401');
    expect(c.read(scanControllerProvider(7)).busy, isTrue);
    expect(await ctl.submit('00012300401'), isNull);
    expect(await ctl.submit('00099900101'), isNull);
    gate.complete();
    expect((await first)!.kind, ScanResultKind.ready);
    expect(slow.calls, 1);

    // Result on screen: the camera keeps seeing codes, nothing is sent.
    expect(await ctl.submit('00099900101'), isNull);
    expect(slow.calls, 1);
  });

  test('the same code right after "continue" is ignored for a moment (the QR is still in front of the camera)', () async {
    final c = keepAlive(staffContainer(api, staffToken: 'staff-token'));
    addTearDown(c.dispose);
    api.on('POST staff/events/7/lookup', scanBody('ready'));
    final ctl = c.read(scanControllerProvider(7).notifier);
    var clock = DateTime(2026, 12, 11, 20);
    ctl.now = () => clock;

    await ctl.submit('00012300401');
    ctl.resume();
    expect(await ctl.submit('00012300401'), isNull);
    expect(api.calls('POST staff/events/7/lookup'), hasLength(1));

    // Typed by hand on purpose: always sent.
    api.on('POST staff/events/7/lookup', scanBody('already_checked_in'));
    expect((await ctl.submit('00012300401', manual: true))!.kind, ScanResultKind.alreadyCheckedIn);
    ctl.resume();

    clock = clock.add(const Duration(seconds: 4));
    expect((await ctl.submit('00012300401'))!.kind, ScanResultKind.alreadyCheckedIn);
    expect(api.calls('POST staff/events/7/lookup'), hasLength(3));
    final manual = api.calls('POST staff/events/7/lookup')[1].data as Map;
    expect(manual['source'], 'manual');
  });

  test('offline: no admission, the scanner says offline until a request gets through again', () async {
    final c = keepAlive(staffContainer(api, staffToken: 'staff-token'));
    addTearDown(c.dispose);
    final ctl = c.read(scanControllerProvider(7).notifier);
    api.offline = true;
    final outcome = await ctl.submit('00012300401');
    expect(outcome!.kind, ScanResultKind.offline);
    expect(outcome.kind.admits, isFalse);
    expect(outcome.kind.noServerAnswer, isTrue);
    expect(c.read(scanControllerProvider(7)).offline, isTrue);

    ctl.resume();
    expect(c.read(scanControllerProvider(7)).offline, isTrue, reason: 'the banner stays until the server answers');
    api.offline = false;
    api.on('POST staff/events/7/lookup', scanBody('ready'));
    await ctl.submit('00099900101');
    expect(c.read(scanControllerProvider(7)).offline, isFalse);
  });

  test('timeout: shown as "no answer", never as admitted', () async {
    final gate = Completer<void>()..complete();
    final c = keepAlive(staffContainer(_SlowAdapter(gate, timeout: true), staffToken: 'staff-token'));
    addTearDown(c.dispose);
    final outcome = await c.read(scanControllerProvider(7).notifier).submit('00012300401');
    expect(outcome!.kind, ScanResultKind.timeout);
    expect(outcome.kind.admits, isFalse);
  });

  test('session expiry (401) ends the staff session only; the customer session is untouched', () async {
    final customer = MemoryTokenStorage('customer-token');
    final c = keepAlive(staffContainer(api, staffToken: 'staff-token', customer: customer));
    addTearDown(c.dispose);
    await c.read(staffSessionProvider.notifier).restore();
    expect(c.read(staffSessionProvider), isA<StaffSignedIn>());

    api.on('POST staff/events/7/lookup', {'message': 'Unauthenticated.', 'code': 'unauthenticated'}, status: 401);
    final outcome = await c.read(scanControllerProvider(7).notifier).submit('00012300401');
    expect(outcome!.kind, ScanResultKind.sessionExpired);
    await Future<void>.delayed(Duration.zero);
    final state = c.read(staffSessionProvider);
    expect(state, isA<StaffSignedOut>());
    expect((state as StaffSignedOut).sessionExpired, isTrue);
    expect(await c.read(staffTokenStorageProvider).read(), isNull);
    expect(await customer.read(), 'customer-token');
  });

  test('scanner permission removed (403) signs the staff member out; a forbidden event does not', () async {
    final c = keepAlive(staffContainer(api, staffToken: 'staff-token'));
    addTearDown(c.dispose);
    await c.read(staffSessionProvider.notifier).restore();

    api.on('POST staff/events/9/lookup', {'message': 'You may not scan for this event.', 'code': 'event_not_permitted'}, status: 403);
    expect((await c.read(scanControllerProvider(9).notifier).submit('00012300401'))!.kind, ScanResultKind.eventNotPermitted);
    expect(c.read(staffSessionProvider), isA<StaffSignedIn>());

    api.on('POST staff/events/7/lookup', {'message': 'No scanner access.', 'code': 'scanner_not_permitted'}, status: 403);
    expect((await c.read(scanControllerProvider(7).notifier).submit('00012300401'))!.kind, ScanResultKind.sessionExpired);
    expect(c.read(staffSessionProvider), isA<StaffSignedOut>());
  });

  test('rate limit, scanner switched off and an oversized code are all refusals', () async {
    final c = keepAlive(staffContainer(api, staffToken: 'staff-token'));
    addTearDown(c.dispose);
    final ctl = c.read(scanControllerProvider(7).notifier);

    api.on('POST staff/events/7/lookup', {'message': 'Too many manual lookups.', 'code': 'too_many_attempts'}, status: 429);
    expect((await ctl.submit('00012300401', manual: true))!.kind, ScanResultKind.rateLimited);
    ctl.resume();

    api.on('POST staff/events/7/lookup', {'message': 'Off.', 'code': 'staff_scanner_disabled'}, status: 503);
    expect((await ctl.submit('00099900101'))!.kind, ScanResultKind.scannerDisabled);
    ctl.resume();

    final before = api.requests.length;
    expect((await ctl.submit('X' * 1001))!.kind, ScanResultKind.invalid);
    expect(api.requests.length, before, reason: 'an oversized code is refused without a request');
  });

  test('staff sign-in stores the token in the staff slot only and loads the permitted events', () async {
    final customer = MemoryTokenStorage(null);
    final c = keepAlive(staffContainer(api, customer: customer));
    addTearDown(c.dispose);
    await c.read(staffSessionProvider.notifier).restore();
    expect(c.read(staffSessionProvider), isA<StaffSignedOut>());

    await c.read(staffSessionProvider.notifier).signIn(' door ', 'secret');
    final state = c.read(staffSessionProvider) as StaffSignedIn;
    expect(state.session.events.map((e) => e.id), [7, 8]);
    expect(await c.read(staffTokenStorageProvider).read(), 'staff-token');
    expect(await customer.read(), isNull);
    final login = api.calls('POST staff/auth/login').single.data as Map;
    expect(login['login'], 'door');

    await c.read(staffSessionProvider.notifier).signOut();
    expect(await c.read(staffTokenStorageProvider).read(), isNull);
    expect(api.calls('POST staff/auth/logout'), hasLength(1));
  });

  test('summary pages are appended without duplicates', () async {
    final c = keepAlive(staffContainer(api, staffToken: 'staff-token'));
    addTearDown(c.dispose);
    Map<String, Object?> page(int p, List<int> ids) => {
          'data': {
            'counts': {'checked_in': 5, 'remaining': 10, 'canceled': 1, 'refunded': 1, 'rejected_scans': 2},
            'recent': [for (final id in ids) {'id': id, 'at': '2026-12-11T20:00:00+00:00', 'result': 'admitted', 'ticket_number': '0001230040$id', 'by_me': id.isEven}],
            'recent_meta': {'page': p, 'per_page': 2, 'last_page': 2, 'total': 4},
            'counted_at': '2026-12-11T20:05:00+00:00',
          },
        };
    api.onRequest('GET staff/events/7/summary', (r) => (status: 200, body: r.uri.queryParameters['page'] == '2' ? page(2, [3, 2, 1]) : page(1, [4, 3])));
    final first = await c.read(staffSummaryProvider(7).future);
    expect(first.counts.checkedIn, 5);
    expect(first.hasMore, isTrue);
    await c.read(staffSummaryProvider(7).notifier).loadMore();
    final all = c.read(staffSummaryProvider(7)).value!;
    expect(all.recent.map((r) => r.id), [4, 3, 2, 1]);
    expect(all.hasMore, isFalse);
  });

  test('"admitted" and "ready" only ever come from the server answer', () {
    // ScanResultKind.admitted / ready can only come from ScanResultKind.fromServer.
    expect(ScanResultKind.fromServer('admitted'), ScanResultKind.admitted);
    expect(ScanResultKind.fromServer('ready'), ScanResultKind.ready);
    expect(ScanResultKind.ready.admits, isFalse);
    expect(ScanResultKind.fromServer(null), ScanResultKind.error);
    expect(ScanResultKind.fromServer('updated'), ScanResultKind.error);
  });
}
