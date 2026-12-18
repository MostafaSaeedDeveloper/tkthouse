import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../l10n/generated/app_localizations.dart';
import '../../core/router/app_router.dart';
import '../auth/application/auth_controller.dart';
import 'push_service.dart';

final scaffoldMessengerKey = GlobalKey<ScaffoldMessengerState>();

/// Connects push notifications to the app: a tap opens its (allow-listed) screen — through the router, so screens
/// that need an account ask the customer to sign in first and then continue there; a notification that arrives while
/// the app is open shows as a banner; this install is registered whenever a customer is signed in.
class PushListener extends ConsumerStatefulWidget {
  const PushListener({super.key, required this.child});

  final Widget child;

  @override
  ConsumerState<PushListener> createState() => _PushListenerState();
}

class _PushListenerState extends ConsumerState<PushListener> {
  final _subs = <StreamSubscription<dynamic>>[];

  @override
  void initState() {
    super.initState();
    final push = ref.read(pushServiceProvider);
    if (!push.available) return;
    _subs
      ..add(push.taps.listen((route) => ref.read(routerProvider).go(route)))
      ..add(push.foreground.listen(_banner));
    unawaited(push.start());
  }

  void _banner(ForegroundPush message) {
    final messenger = scaffoldMessengerKey.currentState;
    final context = scaffoldMessengerKey.currentContext;
    if (messenger == null || context == null) return;
    final route = message.route;
    messenger.showSnackBar(
      SnackBar(
        content: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(message.title, style: const TextStyle(fontWeight: FontWeight.w700)),
            if (message.body.isNotEmpty) Text(message.body),
          ],
        ),
        action: route == null ? null : SnackBarAction(label: AppLocalizations.of(context).open, onPressed: () => ref.read(routerProvider).go(route)),
        duration: const Duration(seconds: 6),
      ),
    );
  }

  @override
  void dispose() {
    for (final s in _subs) {
      s.cancel();
    }
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    ref.listen<AuthState>(authControllerProvider, (previous, next) {
      if (next is AuthSignedIn && previous is! AuthSignedIn) unawaited(ref.read(pushServiceProvider).syncToken());
    });
    return widget.child;
  }
}
