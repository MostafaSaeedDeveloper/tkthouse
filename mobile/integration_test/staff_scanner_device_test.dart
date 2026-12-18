import 'dart:io' show Platform;

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:integration_test/integration_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:tkthouse_mobile/src/app.dart';
import 'package:tkthouse_mobile/src/core/providers.dart';
import 'package:tkthouse_mobile/src/core/storage/token_storage.dart';
import 'package:tkthouse_mobile/src/demo/demo_app.dart';
import 'package:tkthouse_mobile/src/demo/demo_backend.dart';
import 'package:tkthouse_mobile/src/features/staff/application/staff_controllers.dart';

import '../test/support/demo_tour.dart';

/// The staff scanner on a device/simulator with the REAL native camera widget (mobile_scanner), against the offline
/// demo backend (synthetic tickets; nothing leaves the device). Proves the native plugin loads and the camera view
/// either starts or reports why it cannot (no camera on the iOS simulator; permission prompt on Android), and that the
/// whole door flow works through manual entry. It does NOT prove decoding a printed QR with a physical camera.
///   flutter drive --flavor demo --dart-define-from-file=config/demo.json \
///     --driver=test_driver/integration_test.dart --target=integration_test/staff_scanner_device_test.dart
void main() {
  final binding = IntegrationTestWidgetsFlutterBinding.ensureInitialized();

  testWidgets('staff scanner on device (demo data)', (tester) async {
    var converted = false;
    Future<void> shot(String name) async {
      if (Platform.isAndroid && !converted) {
        await binding.convertFlutterSurfaceToImage();
        converted = true;
      }
      await tester.pump(const Duration(milliseconds: 300));
      await binding.takeScreenshot('staff-$name');
    }

    final backend = await DemoBackend.load();
    final container = ProviderContainer(
      overrides: [
        appConfigProvider.overrideWithValue(demoConfig),
        tokenStorageProvider.overrideWithValue(MemoryTokenStorage(null)),
        staffTokenStorageProvider.overrideWithValue(MemoryTokenStorage(null)),
        ...demoOverrides(backend),
      ],
      retry: (_, _) => null,
    );
    addTearDown(container.dispose);
    await tester.pumpWidget(UncontrolledProviderScope(container: container, child: const TktApp()));
    await waitFor(tester, find.text('Tonight starts here'));

    await tapAndWait(tester, find.text('Account').last, find.byType(ListView));
    await scrollIntoView(tester, find.byKey(const Key('open-staff-scanner')), by: find.byType(Scrollable).first);
    await tapAndWait(tester, find.byKey(const Key('open-staff-scanner')), find.byKey(const Key('staff-sign-in')));
    expect(find.byKey(const Key('demo-notice-scanner')), findsOneWidget);
    await tester.enterText(find.descendant(of: find.byKey(const Key('staff-login')), matching: find.byType(EditableText)), 'demo');
    await tester.enterText(find.descendant(of: find.byKey(const Key('staff-password')), matching: find.byType(EditableText)), 'any password');
    await shot('01-sign-in');
    await tapAndWait(tester, find.byKey(const Key('staff-sign-in')), find.byKey(const Key('staff-event-9001')));
    await shot('02-events');

    await tapAndWait(tester, find.byKey(const Key('staff-event-9001')), find.byKey(const Key('scan-manual')));
    // Native camera: running preview (Texture) or an explained problem — never a crash or a blank wait.
    final cameraRunning = find.byType(Texture);
    final cameraProblem = find.byKey(const Key('scan-camera-problem'));
    final end = DateTime.now().add(const Duration(seconds: 12));
    while (cameraRunning.evaluate().isEmpty && cameraProblem.evaluate().isEmpty && DateTime.now().isBefore(end)) {
      await tester.pump(const Duration(milliseconds: 250));
    }
    final state = cameraRunning.evaluate().isNotEmpty ? 'preview running' : (cameraProblem.evaluate().isNotEmpty ? 'camera problem shown' : 'waiting for permission');
    // ignore: avoid_print
    print('STAFF-SCANNER camera state on ${Platform.operatingSystem}: $state');
    await shot('03-scanner-camera');

    Future<void> manual(String code, String resultKey) async {
      await tapAndWait(tester, find.byKey(const Key('scan-manual')), find.byKey(const Key('scan-manual-field')));
      await tester.enterText(find.byKey(const Key('scan-manual-field')), code);
      await tapAndWait(tester, find.byKey(const Key('scan-manual-submit')), find.byKey(Key(resultKey)));
    }

    // Two steps, as on the website scanner: the lookup shows the ticket; "Check in" admits it.
    await manual('DEMO-0005', 'scan-result-ready');
    await shot('04-ready');
    await tapAndWait(tester, find.byKey(const Key('scan-check-in')), find.byKey(const Key('scan-result-admitted')));
    await shot('04b-valid');
    await waitFor(tester, find.byKey(const Key('scan-result-admitted')), gone: true); // auto-resume
    await manual('DEMO-0005', 'scan-result-alreadyCheckedIn');
    await shot('05-already');
    await tapAndWait(tester, find.byKey(const Key('scan-continue')), find.byKey(const Key('scan-manual')));
    await manual('DEMO-0003', 'scan-result-canceled');
    await shot('06-canceled');
    await tapAndWait(tester, find.byKey(const Key('scan-continue')), find.byKey(const Key('scan-manual')));
    await manual('DEMO-9001', 'scan-result-wrongEvent');
    await shot('07-wrong-event');

    await tapAndWait(tester, find.byKey(const Key('scan-open-dashboard')), find.byKey(const Key('dash-checked-in')));
    await shot('08-dashboard');
  });
}
