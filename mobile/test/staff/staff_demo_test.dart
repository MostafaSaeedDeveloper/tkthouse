import 'dart:convert';
import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:tkthouse_mobile/src/core/config/app_config.dart';
import 'package:tkthouse_mobile/src/core/providers.dart';
import 'package:tkthouse_mobile/src/core/storage/token_storage.dart';
import 'package:tkthouse_mobile/src/demo/demo_backend.dart';
import 'package:tkthouse_mobile/src/features/staff/application/staff_controllers.dart';
import 'package:tkthouse_mobile/src/features/staff/data/staff_models.dart';

/// The offline demo's scanner: synthetic events and tickets inside the app, no network, never a real admission.
void main() {
  test('demo staff flow uses only synthetic data and the same contract as the server', () async {
    final snapshot = (jsonDecode(File('assets/demo/api_snapshot.json').readAsStringSync()) as Map).cast<String, dynamic>();
    final backend = DemoBackend.fromSnapshot(snapshot)..latency = Duration.zero;
    final c = ProviderContainer(overrides: [
      appConfigProvider.overrideWithValue(const AppConfig(environment: AppEnvironment.demo, apiBaseUrl: 'https://demo.invalid/api/v1', websiteUrl: 'https://demo.invalid')),
      apiAdapterProvider.overrideWithValue(backend),
      tokenStorageProvider.overrideWithValue(MemoryTokenStorage(null)),
      staffTokenStorageProvider.overrideWithValue(MemoryTokenStorage(null)),
    ], retry: (_, _) => null);
    addTearDown(c.dispose);
    c.listen(scanControllerProvider(9001), (_, _) {});

    expect(c.read(appConfigProvider).apiBaseUrl, contains('demo.invalid'));
    await c.read(staffSessionProvider.notifier).signIn('demo', 'any password');
    final session = (c.read(staffSessionProvider) as StaffSignedIn).session;
    expect(session.events.map((e) => e.name), everyElement(startsWith('DEMO')));

    final scan = c.read(scanControllerProvider(9001).notifier);
    Future<ScanResultKind> s(String code) async {
      final o = await scan.submit(code, manual: true);
      scan.resume();
      return o!.kind;
    }

    // Two steps, as on the server: lookup changes nothing; "Check in" admits.
    expect(await scan.submit('DEMO-0005', manual: true).then((o) => o!.kind), ScanResultKind.ready);
    expect((await scan.checkIn())!.kind, ScanResultKind.admitted);
    scan.resume();
    expect(await s('DEMO-0005'), ScanResultKind.alreadyCheckedIn);
    expect(await s('DEMO-0003'), ScanResultKind.canceled);
    expect(await s('DEMO-0004'), ScanResultKind.refunded);
    expect(await s('DEMO-9001'), ScanResultKind.wrongEvent);
    expect(await s('00012300401'), ScanResultKind.invalid, reason: 'a real ticket number means nothing to the demo');

    c.listen(staffSummaryProvider(9001), (_, _) {});
    final summary = await c.read(staffSummaryProvider(9001).future);
    expect(summary.counts.checkedIn, 3);
    expect(summary.counts.rejectedScans, 4);
  });
}
