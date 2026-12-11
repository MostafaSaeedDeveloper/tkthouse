import 'dart:math' as math;

import 'package:flutter/widgets.dart';

/// `SafeArea(top: false)` for bottom action bars, with the bottom inset kept in a sane range.
///
/// Why: on the iOS simulator (CI, Xcode 26) the system once reported a bottom inset of about 5e22 logical pixels for
/// a frame. The checkout bar then claimed that height and its column threw "RenderFlex overflowed by 5.18e+22
/// pixels". A real bottom inset (home indicator, gesture bar) is never more than a few dozen pixels, so anything that
/// is not finite, negative or above [maxInset] is treated as the nearest sane value instead of breaking layout.
class BottomSafeArea extends StatelessWidget {
  const BottomSafeArea({super.key, required this.child});

  final Widget child;

  /// Above any real device's bottom inset (iPhone home indicator 34, Android gesture bar < 48).
  static const double maxInset = 64;

  static double sanitize(double value) => value.isFinite && value > 0 ? math.min(value, maxInset) : 0;

  @override
  Widget build(BuildContext context) {
    final bottom = sanitize(MediaQuery.paddingOf(context).bottom);

    return SafeArea(
      top: false,
      bottom: false,
      child: Padding(
        padding: EdgeInsets.only(bottom: bottom),
        child: MediaQuery.removePadding(context: context, removeBottom: true, child: child),
      ),
    );
  }
}
