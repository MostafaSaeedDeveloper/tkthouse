import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/theme/tkt_tokens.dart';
import '../../ui/tkt_logo.dart';
import '../auth/application/auth_controller.dart';

/// Brand splash while the stored session is checked. The router leaves this screen as soon as auth is known.
class SplashScreen extends ConsumerStatefulWidget {
  const SplashScreen({super.key});

  @override
  ConsumerState<SplashScreen> createState() => _SplashScreenState();
}

class _SplashScreenState extends ConsumerState<SplashScreen> {
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => ref.read(authControllerProvider.notifier).restore());
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        backgroundColor: TktColors.background,
        body: Center(
          child: TweenAnimationBuilder<double>(
            tween: Tween(begin: 0.0, end: 1.0),
            duration: const Duration(milliseconds: 600),
            curve: Curves.easeOutCubic,
            builder: (context, t, child) => Opacity(opacity: t, child: Transform.scale(scale: 0.96 + 0.04 * t, child: child)),
            child: const Column(mainAxisSize: MainAxisSize.min, children: [
              TktLogo(height: 44),
              SizedBox(height: TktSpace.xl),
              SizedBox.square(dimension: 22, child: CircularProgressIndicator(strokeWidth: 2.2)),
            ]),
          ),
        ),
      );
}
