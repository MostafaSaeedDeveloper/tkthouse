import 'dart:async';
import 'dart:io' show Platform;

import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../core/logging/app_logger.dart';
import '../../core/providers.dart';
import '../auth/application/auth_controller.dart';

/// Where a tapped notification may take the customer. Only in-app paths of known shapes; anything else opens Home.
/// Payloads carry a route and a type only: never tokens, QR codes, e-mail addresses or payment data.
String? safePushRoute(String? route) {
  if (route == null) return null;
  final allowed = [
    RegExp(r'^/tickets$'),
    RegExp(r'^/tickets/[A-Za-z0-9-]{1,64}$'),
    RegExp(r'^/account/orders$'),
    RegExp(r'^/account/orders/[A-Za-z0-9-]{1,64}$'),
    RegExp(r'^/events/[A-Za-z0-9_-]{1,120}$'),
    RegExp(r'^/$'),
  ];
  return allowed.any((r) => r.hasMatch(route)) ? route : null;
}

/// A notification that arrived while the app was open (shown as an in-app banner, not a system notification).
class ForegroundPush {
  const ForegroundPush({required this.title, required this.body, this.route});

  final String title;
  final String body;
  final String? route;
}

/// Firebase Cloud Messaging, only when the build carries Firebase config (FIREBASE_* defines). Without it — the
/// offline demo, CI and any build where push is not set up — every method is a no-op and the app works normally.
class PushService {
  PushService(this._ref);

  final Ref _ref;
  bool _started = false;
  final _taps = StreamController<String>.broadcast();
  final _foreground = StreamController<ForegroundPush>.broadcast();

  /// Routes from tapped notifications (already allow-listed).
  Stream<String> get taps => _taps.stream;

  Stream<ForegroundPush> get foreground => _foreground.stream;

  bool get available => _ref.read(appConfigProvider).firebase != null && !_ref.read(appConfigProvider).isDemo && !kIsWeb;

  Future<void> start() async {
    if (_started || !available) return;
    _started = true;
    try {
      final fb = _ref.read(appConfigProvider).firebase!;
      await Firebase.initializeApp(
        options: FirebaseOptions(
          apiKey: fb.apiKey,
          appId: Platform.isIOS ? fb.iosAppId : fb.androidAppId,
          messagingSenderId: fb.senderId,
          projectId: fb.projectId,
          iosBundleId: Platform.isIOS ? 'com.tkthouse.app' : null,
        ),
      );
      final messaging = FirebaseMessaging.instance;
      await messaging.setForegroundNotificationPresentationOptions(alert: false, badge: true, sound: false);

      FirebaseMessaging.onMessage.listen((m) {
        final n = m.notification;
        if (n == null) return;
        _foreground.add(ForegroundPush(title: n.title ?? '', body: n.body ?? '', route: safePushRoute(m.data['route'] as String?)));
      });
      FirebaseMessaging.onMessageOpenedApp.listen(_handleTap);
      final initial = await messaging.getInitialMessage(); // app was terminated and opened from a notification
      if (initial != null) _handleTap(initial);

      // FCM registration tokens (what the server's HTTP v1 sender addresses). The newer installation-ID API is not
      // used until the server sends to installation IDs too.
      // ignore: deprecated_member_use
      messaging.onTokenRefresh.listen((t) => _register(t));
      await syncToken();
    } catch (e) {
      AppLogger.warn('Push notifications unavailable', e);
    }
  }

  void _handleTap(RemoteMessage m) {
    final route = safePushRoute(m.data['route'] as String?);
    _taps.add(route ?? '/');
  }

  /// Current permission without prompting.
  Future<bool> isPermitted() async {
    if (!_started) return false;
    final s = await FirebaseMessaging.instance.getNotificationSettings();
    return s.authorizationStatus == AuthorizationStatus.authorized || s.authorizationStatus == AuthorizationStatus.provisional;
  }

  /// Asks the OS for permission (iOS prompt; Android 13+ POST_NOTIFICATIONS) — only from an explicit user action.
  Future<bool> requestPermission() async {
    if (!_started) await start();
    if (!_started) return false;
    final s = await FirebaseMessaging.instance.requestPermission(alert: true, badge: true, sound: true);
    final ok = s.authorizationStatus == AuthorizationStatus.authorized || s.authorizationStatus == AuthorizationStatus.provisional;
    if (ok) await syncToken();
    return ok;
  }

  /// Registers this install with the signed-in account. Signing out deletes it on the server (with the app token).
  Future<void> syncToken() async {
    if (!_started || _ref.read(authControllerProvider) is! AuthSignedIn) return;
    if (!await isPermitted()) return;
    try {
      if (Platform.isIOS && await FirebaseMessaging.instance.getAPNSToken() == null) return; // simulator / not yet ready
      // ignore: deprecated_member_use
      final token = await FirebaseMessaging.instance.getToken();
      if (token != null) await _register(token);
    } catch (e) {
      AppLogger.warn('Could not register for push', e);
    }
  }

  Future<void> _register(String token) async {
    if (_ref.read(authControllerProvider) is! AuthSignedIn) return;
    await _ref
        .read(accountRepositoryProvider)
        .registerDevice(token: token, platform: Platform.isIOS ? 'ios' : 'android', locale: _ref.read(currentLanguageProvider));
  }

  void dispose() {
    _taps.close();
    _foreground.close();
  }
}

final pushServiceProvider = Provider<PushService>((ref) {
  final service = PushService(ref);
  ref.onDispose(service.dispose);
  return service;
});
