import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart' show Size;
import 'package:tkthouse_mobile/src/demo/demo_backend.dart';

import '../support/demo_tour.dart';

void main() {
  testWidgets('offline demo: home → events → sign in → promo → failed payment → paid → ticket', (tester) async {
    tester.view.physicalSize = const Size(390 * 3, 844 * 3);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);
    final snapshot = (jsonDecode(File('assets/demo/api_snapshot.json').readAsStringSync()) as Map).cast<String, dynamic>();
    final backend = DemoBackend.fromSnapshot(snapshot)..latency = const Duration(milliseconds: 50);
    await runDemoTour(tester, backend);
  });
}
