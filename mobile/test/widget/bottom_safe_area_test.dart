import 'package:material_ui/material_ui.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:tkthouse_mobile/src/ui/bottom_safe_area.dart';

/// Reproduces the iOS CI failure "RenderFlex overflowed by 5.18e+22 pixels" (checkout step column, 420x739 at
/// offset 49): a bogus bottom inset made the bottom bar claim ~5e22 px. The step column is rebuilt here 1:1.
void main() {
  const bogus = 5.180456787109439e22;

  Widget stepColumn({required double bottomInset, required bool fixed}) {
    const bar = SizedBox(height: 100, child: Text('Continue'));
    return MediaQuery(
      data: const MediaQueryData(size: Size(420, 912)).copyWith(padding: EdgeInsets.only(bottom: bottomInset)),
      child: Directionality(
        textDirection: TextDirection.ltr,
        child: Center(
          child: SizedBox(
            width: 420,
            height: 739,
            child: Column(children: [
              Expanded(child: ListView(children: const [SizedBox(height: 2000)])),
              if (fixed) const BottomSafeArea(child: bar) else const SafeArea(top: false, child: bar),
            ]),
          ),
        ),
      ),
    );
  }

  testWidgets('the old SafeArea bar overflows with the inset seen in CI (reproduction)', (tester) async {
    await tester.pumpWidget(stepColumn(bottomInset: bogus, fixed: false));
    final error = tester.takeException();
    expect(error, isA<FlutterError>());
    expect(error.toString(), contains('overflowed by 5.18045678710'));
  });

  testWidgets('BottomSafeArea keeps the same column laid out', (tester) async {
    await tester.pumpWidget(stepColumn(bottomInset: bogus, fixed: true));
    expect(tester.takeException(), isNull);
    expect(tester.getSize(find.byType(BottomSafeArea)).height, 100 + BottomSafeArea.maxInset);
  });

  testWidgets('real insets are kept exactly as SafeArea would', (tester) async {
    await tester.pumpWidget(stepColumn(bottomInset: 34, fixed: true));
    expect(tester.takeException(), isNull);
    expect(tester.getSize(find.byType(BottomSafeArea)).height, 134);
  });

  test('sanitize', () {
    expect(BottomSafeArea.sanitize(34), 34);
    expect(BottomSafeArea.sanitize(0), 0);
    expect(BottomSafeArea.sanitize(-3), 0);
    expect(BottomSafeArea.sanitize(double.nan), 0);
    expect(BottomSafeArea.sanitize(double.infinity), 0);
    expect(BottomSafeArea.sanitize(bogus), BottomSafeArea.maxInset);
  });
}
