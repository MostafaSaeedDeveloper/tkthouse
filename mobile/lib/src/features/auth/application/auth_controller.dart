import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/logging/app_logger.dart';
import '../../../core/network/api_exception.dart';
import '../../../core/providers.dart';
import '../data/auth_models.dart';

sealed class AuthState {
  const AuthState();
}

/// Startup: the stored token has not been checked yet.
class AuthUnknown extends AuthState {
  const AuthUnknown();
}

class AuthSignedOut extends AuthState {
  const AuthSignedOut({this.sessionExpired = false});

  final bool sessionExpired;
}

class AuthSignedIn extends AuthState {
  const AuthSignedIn(this.user);

  final AppUser user;
}

/// Single source of truth for the signed-in customer. A 401 from any endpoint signs the customer out.
class AuthController extends Notifier<AuthState> {
  StreamSubscription<void>? _unauthorizedSub;

  @override
  AuthState build() {
    _unauthorizedSub = ref.watch(apiClientProvider).onUnauthorized.listen((_) => _expire());
    ref.onDispose(() => _unauthorizedSub?.cancel());
    return const AuthUnknown();
  }

  /// Called once by the splash screen: validates a stored token against /me.
  Future<void> restore() async {
    final repo = ref.read(authRepositoryProvider);
    if (!await repo.hasToken()) {
      state = const AuthSignedOut();
      return;
    }
    try {
      state = AuthSignedIn(await repo.me());
    } on ApiException catch (e) {
      if (e.isUnauthenticated || e.kind == ApiErrorKind.forbidden) {
        await repo.clearLocalSession();
        state = const AuthSignedOut();
      } else {
        // Offline / server unavailable at startup: the stored token is kept (not deleted) so the next launch can
        // restore the session; browsing public events still works meanwhile.
        AppLogger.warn('Could not restore session', e);
        state = const AuthSignedOut();
      }
    }
  }

  void signedIn(AppUser user) => state = AuthSignedIn(user);

  Future<void> refreshUser() async {
    if (state is! AuthSignedIn) return;
    try {
      state = AuthSignedIn(await ref.read(authRepositoryProvider).me());
    } on ApiException catch (e) {
      AppLogger.warn('Could not refresh profile', e);
    }
  }

  Future<void> signOut() async {
    await ref.read(authRepositoryProvider).logout();
    state = const AuthSignedOut();
  }

  /// The server already revoked the session (e.g. after an account deletion request): forget it on this device.
  Future<void> endLocalSession() async {
    await ref.read(authRepositoryProvider).clearLocalSession();
    state = const AuthSignedOut();
  }

  Future<void> _expire() async {
    if (state is! AuthSignedIn) return;
    await ref.read(authRepositoryProvider).clearLocalSession();
    state = const AuthSignedOut(sessionExpired: true);
  }
}

final authControllerProvider = NotifierProvider<AuthController, AuthState>(AuthController.new);
