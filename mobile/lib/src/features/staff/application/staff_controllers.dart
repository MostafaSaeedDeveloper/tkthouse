import 'dart:async';

import 'package:dio/dio.dart' show Dio;
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/logging/app_logger.dart';
import '../../../core/network/api_client.dart';
import '../../../core/network/api_exception.dart';
import '../../../core/providers.dart';
import '../../../core/storage/token_storage.dart';
import '../data/staff_models.dart';
import '../data/staff_repository.dart';

/// The staff token lives in its own keystore slot, never in the customer's.
final staffTokenStorageProvider = Provider<TokenStorage>((ref) => SecureTokenStorage(null, SecureTokenStorage.staffKey));

/// A separate client: a 401 here ends the staff session only, never the customer's. Short timeouts, because a door
/// queue cannot wait 20 seconds — a request with no answer is shown as "no answer, do not admit".
final staffApiClientProvider = Provider<ApiClient>((ref) {
  final adapter = ref.watch(apiAdapterProvider);
  final client = ApiClient(
    dio: adapter == null ? null : (Dio()..httpClientAdapter = adapter),
    baseUrl: ref.watch(appConfigProvider).apiBaseUrl,
    tokenStorage: ref.watch(staffTokenStorageProvider),
    languageCode: () => ref.read(currentLanguageProvider),
    timeout: const Duration(seconds: 8),
  );
  ref.onDispose(client.dispose);
  return client;
});

final staffRepositoryProvider = Provider<StaffRepository>((ref) => StaffRepository(ref.watch(staffApiClientProvider), ref.watch(staffTokenStorageProvider)));

// ---------------------------------------------------------------------------------------------------------- session

sealed class StaffAuthState {
  const StaffAuthState();
}

class StaffUnknown extends StaffAuthState {
  const StaffUnknown();
}

class StaffSignedOut extends StaffAuthState {
  const StaffSignedOut({this.sessionExpired = false, this.offline = false});

  final bool sessionExpired;

  /// The stored token could not be checked because the server was unreachable (it is kept for the next try).
  final bool offline;
}

class StaffSignedIn extends StaffAuthState {
  const StaffSignedIn(this.session);

  final StaffSession session;
}

/// The staff scanner session. Scanner rights are decided by the server on every request (permission `scanner.access`,
/// assigned events); nothing in the app grants them. A 401 from any staff call ends the session.
class StaffSessionController extends Notifier<StaffAuthState> {
  StreamSubscription<void>? _sub;

  @override
  StaffAuthState build() {
    _sub = ref.watch(staffApiClientProvider).onUnauthorized.listen((_) => _expire());
    ref.onDispose(() => _sub?.cancel());
    return const StaffUnknown();
  }

  Future<void> restore() async {
    final repo = ref.read(staffRepositoryProvider);
    if (!await repo.hasToken()) {
      state = const StaffSignedOut();
      return;
    }
    try {
      state = StaffSignedIn(await repo.me());
    } on ApiException catch (e) {
      if (e.isUnauthenticated || e.kind == ApiErrorKind.forbidden) {
        await repo.clearLocalSession();
        state = StaffSignedOut(sessionExpired: e.isUnauthenticated);
      } else {
        AppLogger.warn('Could not restore staff session', e);
        state = const StaffSignedOut(offline: true);
      }
    }
  }

  /// Throws [ApiException] (invalid credentials, not permitted, rate limited, offline) for the form to show.
  Future<void> signIn(String login, String password) async {
    state = StaffSignedIn(await ref.read(staffRepositoryProvider).login(login, password));
  }

  /// Re-reads the permitted events (an administrator may have changed them).
  Future<void> refresh() async {
    try {
      state = StaffSignedIn(await ref.read(staffRepositoryProvider).me());
    } on ApiException catch (e) {
      if (e.kind == ApiErrorKind.forbidden) await _expire();
      rethrow;
    }
  }

  Future<void> signOut() async {
    await ref.read(staffRepositoryProvider).logout();
    ref.read(selectedStaffEventProvider.notifier).select(null);
    state = const StaffSignedOut();
  }

  Future<void> _expire() async {
    if (state is! StaffSignedIn) return;
    await ref.read(staffRepositoryProvider).clearLocalSession();
    ref.read(selectedStaffEventProvider.notifier).select(null);
    state = const StaffSignedOut(sessionExpired: true);
  }
}

final staffSessionProvider = NotifierProvider<StaffSessionController, StaffAuthState>(StaffSessionController.new);

class SelectedStaffEvent extends Notifier<int?> {
  @override
  int? build() => null;

  void select(int? id) => state = id;
}

final selectedStaffEventProvider = NotifierProvider<SelectedStaffEvent, int?>(SelectedStaffEvent.new);

// ---------------------------------------------------------------------------------------------------------- scanning

class ScanState {
  const ScanState({this.busy = false, this.outcome, this.offline = false});

  /// A request is in flight: further frames are ignored until the server answers.
  final bool busy;

  /// The last server answer (or the reason there is none). While set, the camera does not submit anything.
  final ScanOutcome? outcome;

  /// The last request could not reach the server. Cleared by the next request that does.
  final bool offline;

  bool get showingResult => outcome != null;
}

/// One scan at a time, always online, in the same two steps as the website scanner: a scanned or typed code is only
/// looked up (nothing changes), and a valid ticket is checked in when the staff member presses "Check in". The app
/// never records a check-in itself and never shows "admitted" without the server saying so. Duplicate camera frames
/// are dropped: while a request is in flight, while a result is on screen, and for [repeatWindow] after continuing
/// with the same code.
class ScanController extends Notifier<ScanState> {
  ScanController(this.eventId);

  final int eventId;

  static const repeatWindow = Duration(seconds: 3);
  static const maxCodeLength = 1000;

  String? _lastCode;
  DateTime? _resumedAt;
  DateTime Function() now = DateTime.now;

  /// The code behind a [ScanResultKind.ready] answer, kept in memory only until it is checked in or dismissed.
  String? _readyCode;
  bool _readyManual = false;

  @override
  ScanState build() => const ScanState();

  /// Step 1: look the code up. Returns the outcome, or null when the code was dropped (busy, result on screen, same
  /// code repeated).
  Future<ScanOutcome?> submit(String raw, {bool manual = false}) async {
    final code = raw.trim();
    if (code.isEmpty || state.busy || state.showingResult) return null;
    if (!manual && code == _lastCode && _resumedAt != null && now().difference(_resumedAt!) < repeatWindow) return null;
    _lastCode = code;

    if (code.length > maxCodeLength) {
      return _show(ScanOutcome(ScanResultKind.invalid, at: now()), offline: false);
    }

    final outcome = await _call((repo) => repo.lookup(eventId, code, manual: manual));
    if (outcome?.kind == ScanResultKind.ready) {
      _readyCode = code;
      _readyManual = manual;
    }
    return outcome;
  }

  /// Step 2: the staff member pressed "Check in" for the ticket on screen. Only possible while a [ScanResultKind.ready]
  /// answer is shown; a second press while the first is in flight is ignored.
  Future<ScanOutcome?> checkIn() async {
    final code = _readyCode;
    if (code == null || state.busy || state.outcome?.kind != ScanResultKind.ready) return null;
    _readyCode = null;
    return _call((repo) => repo.checkIn(eventId, code, manual: _readyManual), keep: state.outcome);
  }

  Future<ScanOutcome?> _call(Future<ScanOutcome> Function(StaffRepository repo) request, {ScanOutcome? keep}) async {
    state = ScanState(busy: true, outcome: keep, offline: state.offline);
    try {
      return _show(await request(ref.read(staffRepositoryProvider)), offline: false);
    } on ApiException catch (e) {
      final kind = switch (e.kind) {
        ApiErrorKind.network => ScanResultKind.offline,
        ApiErrorKind.timeout => ScanResultKind.timeout,
        ApiErrorKind.unauthenticated => ScanResultKind.sessionExpired,
        ApiErrorKind.forbidden when e.code == 'event_not_permitted' => ScanResultKind.eventNotPermitted,
        ApiErrorKind.forbidden => ScanResultKind.sessionExpired, // scanner permission removed: the token was revoked
        ApiErrorKind.rateLimited => ScanResultKind.rateLimited,
        ApiErrorKind.validation => ScanResultKind.invalid,
        _ when e.code == 'staff_scanner_disabled' => ScanResultKind.scannerDisabled,
        _ => ScanResultKind.error,
      };
      if (kind == ScanResultKind.sessionExpired && e.kind == ApiErrorKind.forbidden && ref.mounted) {
        await ref.read(staffSessionProvider.notifier)._expire();
      }
      return _show(ScanOutcome(kind, at: now(), retryAfterSeconds: e.retryAfterSeconds),
          offline: kind == ScanResultKind.offline || kind == ScanResultKind.timeout);
    }
  }

  ScanOutcome _show(ScanOutcome outcome, {required bool offline}) {
    if (!ref.mounted) return outcome; // the scanner screen was closed while the request was in flight
    state = ScanState(outcome: outcome, offline: offline);
    return outcome;
  }

  /// Back to scanning (button, or the automatic resume after an admission). A "ready" ticket that was not checked in
  /// stays unchanged on the server.
  void resume() {
    _resumedAt = now();
    _readyCode = null;
    state = ScanState(offline: state.offline);
  }
}

final scanControllerProvider = NotifierProvider.autoDispose.family<ScanController, ScanState, int>(ScanController.new);

/// Dashboard data for one event, straight from the server (pages of recent scans are appended).
class StaffSummaryController extends AsyncNotifier<StaffSummary> {
  StaffSummaryController(this.eventId);

  final int eventId;
  final List<RecentScan> _recent = [];

  @override
  Future<StaffSummary> build() async {
    _recent.clear();
    final first = await ref.read(staffRepositoryProvider).summary(eventId);
    _recent.addAll(first.recent);
    return first;
  }

  Future<void> refresh() async {
    state = await AsyncValue.guard(build);
  }

  Future<void> loadMore() async {
    final current = state.value;
    if (current == null || !current.hasMore || state.isLoading) return;
    final next = await ref.read(staffRepositoryProvider).summary(eventId, page: current.page + 1);
    if (!ref.mounted) return;
    final seen = _recent.map((r) => r.id).toSet();
    _recent.addAll(next.recent.where((r) => !seen.contains(r.id)));
    state = AsyncData(StaffSummary(counts: next.counts, recent: List.of(_recent), page: next.page, lastPage: next.lastPage, total: next.total, countedAt: next.countedAt));
  }
}

final staffSummaryProvider = AsyncNotifierProvider.autoDispose.family<StaffSummaryController, StaffSummary, int>(StaffSummaryController.new);
