import 'dart:io' show Platform;

import 'package:flutter_test/flutter_test.dart';
import 'package:integration_test/integration_test.dart';
import 'package:tkthouse_mobile/src/demo/demo_backend.dart';

import '../test/support/demo_tour.dart';

/// Runs the offline demo tour on a real Android device/emulator and saves a screenshot at every screen.
///   flutter drive --flavor demo --dart-define-from-file=config/demo.json \
///     --driver=test_driver/integration_test.dart --target=integration_test/demo_tour_test.dart
void main() {
  final binding = IntegrationTestWidgetsFlutterBinding.ensureInitialized();

  testWidgets('offline demo tour on device', (tester) async {
    final backend = await DemoBackend.load();
    var surfaceConverted = false;
    await runDemoTour(tester, backend, checkpoint: (name) async {
      if (Platform.isAndroid && !surfaceConverted) {
        await binding.convertFlutterSurfaceToImage();
        surfaceConverted = true;
      }
      await tester.pump(const Duration(milliseconds: 300));
      await binding.takeScreenshot(name);
    });
  });
}
