// Renders the staff scanner screens to PNG for the docs (real app fonts, EN + AR). Off by default:
//   TKT_SCREENSHOTS=1 flutter test test/staff/staff_screenshots_test.dart
// The camera area is a labelled stand-in (no camera exists in a host test). Results come from the fake API.
import 'dart:io';
import 'dart:ui' as ui;

import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:tkthouse_mobile/src/core/storage/token_storage.dart';

import '../support/fake_api.dart';
import '../support/test_app.dart';
import 'staff_fakes.dart';

class _StandInCamera extends FakeCamera {
  @override
  Widget build(BuildContext context, {required ValueChanged<String> onCode, required ValueChanged<bool> onCameraProblem}) {
    super.build(context, onCode: onCode, onCameraProblem: onCameraProblem);
    return Container(
      key: const Key('fake-camera'),
      decoration: const BoxDecoration(gradient: LinearGradient(colors: [Color(0xFF202020), Color(0xFF3A3A3A)], begin: Alignment.topLeft, end: Alignment.bottomRight)),
      child: Center(
        child: Container(
          width: 240,
          height: 240,
          decoration: BoxDecoration(border: Border.all(color: const Color(0xFFFFD200), width: 4), borderRadius: BorderRadius.circular(16)),
          alignment: Alignment.center,
          child: const Text('camera preview\n(test stand-in)', textAlign: TextAlign.center, textDirection: TextDirection.ltr, style: TextStyle(color: Colors.white54)),
        ),
      ),
    );
  }
}

Future<void> _loadFonts() async {
  Future<void> family(String name, List<String> files) async {
    final loader = FontLoader(name);
    for (final f in files) {
      loader.addFont(Future.value(ByteData.sublistView(File(f).readAsBytesSync())));
    }
    await loader.load();
  }

  await family('Inter', ['Regular', 'Medium', 'SemiBold', 'Bold', 'ExtraBold'].map((w) => 'assets/fonts/Inter-$w.ttf').toList());
  await family('Cairo', ['Regular', 'SemiBold', 'Bold'].map((w) => 'assets/fonts/Cairo-$w.ttf').toList());
  final flutterRoot = Platform.environment['FLUTTER_ROOT'] ?? '/opt/flutter-sdk/flutter';
  await family('MaterialIcons', ['$flutterRoot/bin/cache/artifacts/material_fonts/MaterialIcons-Regular.otf']);
}

void main() {
  final enabled = Platform.environment['TKT_SCREENSHOTS'] == '1';
  final out = Directory('../docs/mobile/screenshots/staff-scanner');

  Future<void> shot(WidgetTester tester, String name) async {
    await tester.pumpAndSettle();
    await tester.runAsync(() async {
      final view = tester.binding.renderViews.first;
      final layer = view.debugLayer! as OffsetLayer;
      // The root layer is in physical pixels (it applies the device pixel ratio to its children).
      final image = await layer.toImage(Offset.zero & (view.size * tester.view.devicePixelRatio));
      final png = await image.toByteData(format: ui.ImageByteFormat.png);
      out.createSync(recursive: true);
      File('${out.path}/$name.png').writeAsBytesSync(png!.buffer.asUint8List());
    });
  }

  for (final lang in ['en', 'ar']) {
    testWidgets('staff scanner screenshots ($lang)', (tester) async {
      await tester.runAsync(_loadFonts);
      final api = FakeApiAdapter();
      stubHome(api);
      stubStaff(api);
      final camera = _StandInCamera();
      final storage = MemoryTokenStorage(null);
      await pumpTktApp(tester, api: api, locale: Locale(lang), extraOverrides: staffOverrides(api, storage, camera));
      await tester.tap(find.byIcon(Icons.person_outline_rounded).last);
      await tester.pumpAndSettle();
      await tester.scrollUntilVisible(find.byKey(const Key('open-staff-scanner')), 200);
      await tester.tap(find.byKey(const Key('open-staff-scanner')));
      await tester.pumpAndSettle();
      await shot(tester, '$lang-01-sign-in');

      await tester.enterText(find.descendant(of: find.byKey(const Key('staff-login')), matching: find.byType(EditableText)), 'door.staff');
      await tester.enterText(find.descendant(of: find.byKey(const Key('staff-password')), matching: find.byType(EditableText)), 'synthetic');
      await tester.tap(find.byKey(const Key('staff-sign-in')));
      await tester.pumpAndSettle();
      await shot(tester, '$lang-02-events');

      await tester.tap(find.byKey(const Key('staff-event-7')));
      await tester.pumpAndSettle();
      await shot(tester, '$lang-03-scanner');

      // Step 1 (lookup) → "ready" card with the Check in button; step 2 → admitted.
      api.on('POST staff/events/7/lookup', scanBody('ready'));
      api.on('POST staff/events/7/check-in', scanBody('admitted'));
      camera.present('00012300400');
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 50));
      await shot(tester, '$lang-04-ready');
      await tester.tap(find.byKey(const Key('scan-check-in')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 50));
      await shot(tester, '$lang-04b-valid');
      await tester.pump(const Duration(seconds: 3));
      await tester.pumpAndSettle();

      final results = {
        'already_checked_in': '05-already-checked-in',
        'canceled': '06-canceled',
        'refunded': '07-refunded',
        'wrong_event': '08-wrong-event',
        'not_found': '09-invalid',
      };
      var n = 1;
      for (final MapEntry(key: result, value: name) in results.entries) {
        api.on('POST staff/events/7/lookup', scanBody(result, ticket: result == 'wrong_event' ? {'ticket_number': '00055500101', 'event_name': 'Second Stage'} : null));
        camera.present('0001230040${n++}');
        await tester.pump();
        await tester.pump(const Duration(milliseconds: 50));
        await shot(tester, '$lang-$name');
        if (find.byKey(const Key('scan-continue')).evaluate().isNotEmpty) {
          await tester.tap(find.byKey(const Key('scan-continue')));
        } else {
          await tester.pump(const Duration(seconds: 3));
        }
        await tester.pumpAndSettle();
      }

      api.offline = true;
      camera.present('00012300499');
      await tester.pumpAndSettle();
      await shot(tester, '$lang-10-offline');
      await tester.tap(find.byKey(const Key('scan-continue')));
      api.offline = false;
      await tester.pumpAndSettle();

      api.on('GET staff/events/7/summary', {
        'data': {
          'counts': {'checked_in': 412, 'remaining': 188, 'canceled': 3, 'refunded': 9, 'rejected_scans': 27},
          'recent': [
            for (var i = 0; i < 6; i++)
              {'id': 60 - i, 'at': '2026-12-11T20:${(40 - i).toString().padLeft(2, '0')}:00+00:00', 'result': ['admitted', 'already_checked_in', 'admitted', 'canceled', 'admitted', 'wrong_event'][i], 'ticket_number': '0001230040$i', 'by_me': i.isEven},
          ],
          'recent_meta': {'page': 1, 'per_page': 20, 'last_page': 3, 'total': 52},
          'counted_at': '2026-12-11T20:41:00+00:00',
        },
      });
      await tester.tap(find.byKey(const Key('scan-open-dashboard')));
      await tester.pumpAndSettle();
      await shot(tester, '$lang-11-dashboard');
    }, skip: !enabled);
  }
}
