import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_exception.dart';
import '../../auth/application/auth_controller.dart';
import '../data/checkout_models.dart';
import 'checkout_controller.dart';
import 'payment_browser.dart';

final paymentBrowserProvider = Provider<PaymentBrowser>((ref) => const SystemPaymentBrowser());

enum PaymentPhase {
  /// Asking the server for a payment link / opening the browser.
  opening,

  /// The hosted page is open (or was): waiting for the customer to come back.
  inBrowser,

  /// Asking the server for the verified state.
  checking,

  /// A verified state is shown.
  result,
}

class PaymentFlowState {
  const PaymentFlowState({required this.orderNumber, this.phase = PaymentPhase.checking, this.status, this.error, this.polls = 0, this.methods});

  final String orderNumber;
  final PaymentPhase phase;
  final PaymentStatus? status;
  final Object? error;
  final int polls;
  final List<PaymentMethodOption>? methods;

  /// Still pending after the automatic checks: the customer is told it may take a few minutes.
  bool get slowPending => status?.state == PaymentState.pending && polls >= PaymentController.maxPolls;

  PaymentFlowState copyWith({
    PaymentPhase? phase,
    PaymentStatus? status,
    Object? error,
    bool clearError = false,
    int? polls,
    List<PaymentMethodOption>? methods,
  }) => PaymentFlowState(
    orderNumber: orderNumber,
    phase: phase ?? this.phase,
    status: status ?? this.status,
    error: clearError ? null : (error ?? this.error),
    polls: polls ?? this.polls,
    methods: methods ?? this.methods,
  );
}

/// Hosted payment for one order: opens the website's payment page in the in-app browser and then shows ONLY the state
/// the server verified with the gateway (GET payment-status). Returning to the app, closing the browser or a deep link
/// never decides anything by itself — they only trigger a new server check.
class PaymentController extends Notifier<PaymentFlowState> {
  PaymentController(this.orderNumber);

  final String orderNumber;
  Timer? _poll;
  Timer? _watch;
  bool _opening = false;

  static const maxPolls = 10;

  /// While the payment page is open the server is asked quietly at this interval, so a result that settles while the
  /// customer is still in the browser (or after an iOS Safari view was closed without the app being "resumed") is
  /// picked up. Only a final verified state ends the wait; nothing is decided by the browser.
  static Duration browserWatchInterval = const Duration(seconds: 5); // shortened in tests

  /// The quiet checks stop after this long (the order's own payment deadline is enforced by the server).
  static const browserWatchLimit = Duration(minutes: 30);

  @override
  PaymentFlowState build() {
    ref.onDispose(() {
      _poll?.cancel();
      _watch?.cancel();
    });
    return PaymentFlowState(orderNumber: orderNumber);
  }

  /// Opens the hosted payment page (also the retry after a failed or abandoned payment).
  Future<void> pay({String? method}) async {
    if (_opening) return; // double tap
    _opening = true;
    _poll?.cancel();
    _watch?.cancel();
    state = state.copyWith(phase: PaymentPhase.opening, clearError: true, polls: 0);
    try {
      final session = await ref.read(checkoutRepositoryProvider).paymentSession(orderNumber, paymentMethod: method);
      final browser = ref.read(paymentBrowserProvider);
      state = state.copyWith(phase: PaymentPhase.inBrowser);
      final opened = await browser.open(session.url);
      if (!ref.mounted) return;
      if (!opened) {
        state = state.copyWith(
          phase: PaymentPhase.result,
          error: const ApiException(kind: ApiErrorKind.unknown, message: 'browser'),
        );
        return;
      }
      if (browser.returnsWhenClosed) {
        _opening = false;
        await check();
      } else {
        _watchWhileInBrowser();
      }
    } on ApiException catch (e) {
      // Already paid / expired / not payable: the server says why; show its verified state.
      state = state.copyWith(phase: PaymentPhase.result, error: e);
      await check(silent: true);
    } catch (e) {
      state = state.copyWith(phase: PaymentPhase.result, error: e);
    } finally {
      _opening = false;
    }
  }

  void _watchWhileInBrowser() {
    _watch?.cancel();
    final started = DateTime.now();
    _watch = Timer.periodic(browserWatchInterval, (timer) async {
      if (!ref.mounted || state.phase != PaymentPhase.inBrowser || DateTime.now().difference(started) > browserWatchLimit) {
        timer.cancel();
        return;
      }
      try {
        final status = await ref.read(checkoutRepositoryProvider).paymentStatus(orderNumber);
        if (!ref.mounted || state.phase != PaymentPhase.inBrowser) return;
        if (status.state != PaymentState.pending && status.state != PaymentState.unpaid) {
          timer.cancel();
          state = state.copyWith(phase: PaymentPhase.result, status: status, clearError: true);
          await _afterStatus(status);
        }
      } catch (_) {
        // Offline or a server hiccup while the customer is paying: keep waiting; resume/"check again" asks again.
      }
    });
  }

  /// The app came back to the foreground (browser closed, gateway redirect, switch back).
  Future<void> onResumed() async {
    if (state.phase == PaymentPhase.inBrowser || state.status?.state == PaymentState.pending) await check();
  }

  /// Asks the server; while an attempt is still open it polls a few times.
  Future<void> check({bool silent = false}) async {
    _poll?.cancel();
    _watch?.cancel();
    if (!silent) state = state.copyWith(phase: PaymentPhase.checking, clearError: true);
    try {
      final status = await ref.read(checkoutRepositoryProvider).paymentStatus(orderNumber);
      state = state.copyWith(phase: PaymentPhase.result, status: status, clearError: !silent);
      await _afterStatus(status);
    } on ApiException catch (e) {
      state = state.copyWith(phase: PaymentPhase.result, error: e);
    } catch (e) {
      state = state.copyWith(phase: PaymentPhase.result, error: e);
    }
  }

  Future<void> loadMethods() async {
    try {
      state = state.copyWith(methods: await ref.read(checkoutRepositoryProvider).orderPaymentMethods(orderNumber));
    } catch (_) {
      state = state.copyWith(methods: const []);
    }
  }

  Future<void> _afterStatus(PaymentStatus status) async {
    switch (status.state) {
      case PaymentState.pending:
        if (state.polls < maxPolls) {
          _poll = Timer(Duration(seconds: status.pollAfterSeconds ?? 3), () {
            state = state.copyWith(polls: state.polls + 1);
            unawaited(check(silent: true));
          });
        }
      case PaymentState.paid || PaymentState.closed || PaymentState.review:
        await _forgetDraft();
        if (status.state == PaymentState.paid) unawaited(ref.read(authControllerProvider.notifier).refreshUser());
      default:
        break;
    }
  }

  /// The draft that created this order is done with.
  Future<void> _forgetDraft() async {
    final store = ref.read(checkoutDraftStoreProvider);
    final draft = await store.read();
    if (draft?.orderNumber == orderNumber) await store.clear();
    ref.invalidate(savedCheckoutDraftProvider);
  }
}

final paymentControllerProvider = NotifierProvider.autoDispose.family<PaymentController, PaymentFlowState, String>(PaymentController.new);
