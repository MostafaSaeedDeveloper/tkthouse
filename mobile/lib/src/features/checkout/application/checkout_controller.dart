import 'dart:async';
import 'dart:math';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/logging/app_logger.dart';
import '../../../core/network/api_exception.dart';
import '../../../core/providers.dart';
import '../../auth/application/auth_controller.dart';
import '../../auth/data/auth_models.dart';
import '../data/checkout_draft_store.dart';
import '../data/checkout_models.dart';
import '../data/checkout_repository.dart';

final checkoutRepositoryProvider = Provider<CheckoutRepository>((ref) => CheckoutRepository(ref.watch(apiClientProvider)));

final checkoutDraftStoreProvider = Provider<CheckoutDraftStore>((ref) => SecureCheckoutDraftStore());

/// The saved draft (if any) — used to offer "finish your payment" after an app restart.
final savedCheckoutDraftProvider = FutureProvider.autoDispose<CheckoutDraft?>((ref) => ref.watch(checkoutDraftStoreProvider).read());

enum CheckoutStep { tickets, buyer, verify, attendees, review }

class CheckoutState {
  const CheckoutState({
    required this.slug,
    this.ready = false,
    this.step = CheckoutStep.tickets,
    this.quantities = const {},
    this.quote,
    this.quoting = false,
    this.quoteError,
    this.promoCode,
    this.promoError,
    this.promoBusy = false,
    this.buyer = const BuyerInfo(),
    this.fieldErrors = const {},
    this.verification,
    this.attendees = const [],
    this.methods,
    this.methodsError,
    this.paymentMethod,
    this.idempotencyKey,
    this.orderNumber,
    this.busy = false,
    this.notice,
  });

  final String slug;
  final bool ready;
  final CheckoutStep step;
  final Map<int, int> quantities;
  final Quote? quote;
  final bool quoting;
  final Object? quoteError;
  final String? promoCode;
  final String? promoError;
  final bool promoBusy;
  final BuyerInfo buyer;

  /// Server field errors, keyed as the API reports them (full_name, email, attendees.0.name, payment_method, code …).
  final Map<String, String> fieldErrors;
  final BuyerCheck? verification;
  final List<AttendeeInfo> attendees;
  final PaymentMethods? methods;
  final Object? methodsError;
  final String? paymentMethod;
  final String? idempotencyKey;
  final String? orderNumber;
  final bool busy;

  /// A one-off message for the current step (price changed, selection unavailable, network …).
  final CheckoutNotice? notice;

  int get selectedCount => quantities.values.fold(0, (a, b) => a + b);

  /// The quote matches the selection on screen (no request in flight, no error).
  bool get quoteCurrent => quote != null && !quoting && quoteError == null && selectedCount > 0;

  CheckoutState copyWith({
    bool? ready,
    CheckoutStep? step,
    Map<int, int>? quantities,
    Quote? quote,
    bool clearQuote = false,
    bool? quoting,
    Object? quoteError,
    bool clearQuoteError = false,
    String? promoCode,
    bool clearPromo = false,
    String? promoError,
    bool clearPromoError = false,
    bool? promoBusy,
    BuyerInfo? buyer,
    Map<String, String>? fieldErrors,
    BuyerCheck? verification,
    bool clearVerification = false,
    List<AttendeeInfo>? attendees,
    PaymentMethods? methods,
    bool clearMethods = false,
    Object? methodsError,
    bool clearMethodsError = false,
    String? paymentMethod,
    String? idempotencyKey,
    bool clearIdempotencyKey = false,
    String? orderNumber,
    bool clearOrder = false,
    bool? busy,
    CheckoutNotice? notice,
    bool clearNotice = false,
  }) => CheckoutState(
    slug: slug,
    ready: ready ?? this.ready,
    step: step ?? this.step,
    quantities: quantities ?? this.quantities,
    quote: clearQuote ? null : (quote ?? this.quote),
    quoting: quoting ?? this.quoting,
    quoteError: clearQuoteError ? null : (quoteError ?? this.quoteError),
    promoCode: clearPromo ? null : (promoCode ?? this.promoCode),
    promoError: clearPromoError ? null : (promoError ?? this.promoError),
    promoBusy: promoBusy ?? this.promoBusy,
    buyer: buyer ?? this.buyer,
    fieldErrors: fieldErrors ?? this.fieldErrors,
    verification: clearVerification ? null : (verification ?? this.verification),
    attendees: attendees ?? this.attendees,
    methods: clearMethods ? null : (methods ?? this.methods),
    methodsError: clearMethodsError ? null : (methodsError ?? this.methodsError),
    paymentMethod: paymentMethod ?? this.paymentMethod,
    idempotencyKey: clearIdempotencyKey ? null : (idempotencyKey ?? this.idempotencyKey),
    orderNumber: clearOrder ? null : (orderNumber ?? this.orderNumber),
    busy: busy ?? this.busy,
    notice: clearNotice ? null : (notice ?? this.notice),
  );
}

enum CheckoutNoticeKind { priceChanged, selectionUnavailable, paymentOptionsChanged, sessionExpired, orderAlreadyCreated, error }

class CheckoutNotice {
  const CheckoutNotice(this.kind, {this.message, this.error});

  final CheckoutNoticeKind kind;
  final String? message;
  final Object? error;
}

/// Outcome of "Pay now" for the screen to act on.
sealed class PlaceResult {
  const PlaceResult();
}

class PlaceOk extends PlaceResult {
  const PlaceOk(this.order);

  final PlacedOrder order;
}

class PlaceFailed extends PlaceResult {
  const PlaceFailed();
}

/// The booking flow for one event. Laravel decides every price, limit and rule; this controller only keeps what the
/// customer entered (persisted, see [CheckoutDraft]) and walks the steps.
class CheckoutController extends Notifier<CheckoutState> {
  CheckoutController(this.slug);

  final String slug;
  int _quoteSeq = 0;
  Timer? _debounce;

  static const quoteDebounce = Duration(milliseconds: 350);

  CheckoutRepository get _repo => ref.read(checkoutRepositoryProvider);
  CheckoutDraftStore get _store => ref.read(checkoutDraftStoreProvider);

  @override
  CheckoutState build() {
    ref.onDispose(() => _debounce?.cancel());
    // A sign-in or sign-out while booking: the buyer step must be shown again (account e-mail / guest flow).
    ref.listen<AuthState>(authControllerProvider, (prev, next) {
      if (prev is AuthSignedIn && next is AuthSignedOut && state.step.index > CheckoutStep.buyer.index) {
        state = state.copyWith(step: CheckoutStep.buyer, clearVerification: true, notice: const CheckoutNotice(CheckoutNoticeKind.sessionExpired));
      }
    });
    Future.microtask(_restore);
    return CheckoutState(slug: slug);
  }

  AppUser? get _user => switch (ref.read(authControllerProvider)) {
    AuthSignedIn(:final user) => user,
    _ => null,
  };

  Future<void> _restore() async {
    CheckoutDraft? draft;
    try {
      draft = await _store.read();
    } catch (_) {}
    if (draft != null && draft.eventSlug != slug) draft = null;

    final user = _user;
    var buyer = draft?.buyer ?? const BuyerInfo();
    if (user != null) {
      buyer = buyer.copyWith(fullName: buyer.fullName.isEmpty ? user.name : null, email: user.email, phone: buyer.phone.isEmpty ? (user.phone ?? '') : null);
    }

    var step = draft == null ? CheckoutStep.tickets : CheckoutStep.values[draft.step.clamp(0, CheckoutStep.values.length - 1)];
    // A code challenge is never persisted; a restarted guest goes back to the details step.
    if (step == CheckoutStep.verify || (step.index > CheckoutStep.buyer.index && user == null)) step = CheckoutStep.buyer;

    state = state.copyWith(
      ready: true,
      quantities: draft?.quantities ?? const {},
      promoCode: draft?.promoCode,
      buyer: buyer,
      attendees: draft?.attendees ?? const [],
      paymentMethod: draft?.paymentMethod,
      idempotencyKey: draft?.idempotencyKey,
      orderNumber: draft?.orderNumber,
      step: step,
    );
    if (state.selectedCount > 0) {
      await requote();
      if (state.quote == null && state.step != CheckoutStep.tickets) state = state.copyWith(step: CheckoutStep.tickets);
    }
    if (state.step == CheckoutStep.review) unawaited(loadMethods());
  }

  void _persist() {
    if (!state.ready) return;
    final s = state;
    unawaited(
      _store
          .write(
            CheckoutDraft(
              eventSlug: slug,
              quantities: s.quantities,
              promoCode: s.promoCode,
              buyer: s.buyer,
              attendees: s.attendees,
              paymentMethod: s.paymentMethod,
              idempotencyKey: s.idempotencyKey,
              orderNumber: s.orderNumber,
              step: s.step == CheckoutStep.verify ? CheckoutStep.buyer.index : s.step.index,
              savedAt: DateTime.now(),
            ),
          )
          .catchError((Object e) => AppLogger.warn('Could not save checkout draft', e)),
    );
  }

  /* ------------------------------------------------------------------ tickets & quote */

  void setQuantity(int ticketTypeId, int quantity) {
    final next = Map<int, int>.of(state.quantities);
    if (quantity <= 0) {
      next.remove(ticketTypeId);
    } else {
      next[ticketTypeId] = quantity;
    }
    state = state.copyWith(quantities: next, quoting: next.isNotEmpty, clearQuoteError: true, clearNotice: true, clearQuote: next.isEmpty);
    _invalidateOrderKey();
    _persist();
    _debounce?.cancel();
    if (next.isEmpty) {
      _quoteSeq++;
      state = state.copyWith(quoting: false);
      return;
    }
    _debounce = Timer(quoteDebounce, () => unawaited(requote()));
  }

  /// Asks the server for the current price. Only the newest answer is used (quantities can change faster than replies).
  Future<void> requote() async {
    if (state.selectedCount == 0) return;
    final seq = ++_quoteSeq;
    state = state.copyWith(quoting: true, clearQuoteError: true);
    try {
      final quote = await _repo.quote(eventSlug: slug, quantities: state.quantities, promoCode: state.promoCode);
      if (seq != _quoteSeq) return;
      state = state.copyWith(quote: quote, quoting: false);
      _syncAttendees(quote.people);
    } on ApiException catch (e) {
      if (seq != _quoteSeq) return;
      if (e.fieldError('promo_code') != null) {
        // The promo stopped being valid (expired, used up): drop it, tell the customer and price without it.
        state = state.copyWith(clearPromo: true, promoError: e.fieldError('promo_code'), quoting: false);
        _persist();
        return requote();
      }
      state = state.copyWith(quoting: false, quoteError: e, clearQuote: true);
    } catch (e) {
      if (seq != _quoteSeq) return;
      state = state.copyWith(quoting: false, quoteError: e, clearQuote: true);
    }
  }

  Future<bool> applyPromo(String code) async {
    final trimmed = code.trim();
    if (trimmed.isEmpty || state.selectedCount == 0) return false;
    state = state.copyWith(promoBusy: true, clearPromoError: true);
    final seq = ++_quoteSeq;
    try {
      final quote = await _repo.quote(eventSlug: slug, quantities: state.quantities, promoCode: trimmed);
      if (seq != _quoteSeq) return false;
      state = state.copyWith(quote: quote, promoCode: quote.promoCode, promoBusy: false, quoting: false);
      _invalidateOrderKey();
      _persist();
      return true;
    } on ApiException catch (e) {
      state = state.copyWith(promoBusy: false, promoError: e.fieldError('promo_code') ?? e.message);
      return false;
    } catch (e) {
      state = state.copyWith(promoBusy: false, promoError: '$e');
      return false;
    }
  }

  Future<void> removePromo() async {
    state = state.copyWith(clearPromo: true, clearPromoError: true);
    _invalidateOrderKey();
    _persist();
    await requote();
  }

  void _syncAttendees(int people) {
    final list = List<AttendeeInfo>.of(state.attendees);
    if (list.length > people) list.removeRange(people, list.length);
    while (list.length < people) {
      list.add(const AttendeeInfo());
    }
    state = state.copyWith(attendees: list);
  }

  bool continueFromTickets() {
    if (!state.quoteCurrent) return false;
    _go(CheckoutStep.buyer);
    return true;
  }

  /* ------------------------------------------------------------------ buyer & e-mail code */

  void updateBuyer(BuyerInfo buyer) {
    state = state.copyWith(buyer: buyer);
    _persist();
  }

  Future<bool> submitBuyer(BuyerInfo buyer) async {
    if (state.busy) return false;
    state = state.copyWith(buyer: buyer, busy: true, fieldErrors: const {}, clearNotice: true);
    try {
      final check = await _repo.checkBuyer(buyer);
      if (check.ready) {
        state = state.copyWith(busy: false, buyer: check.buyer ?? buyer, clearVerification: true);
        _go(CheckoutStep.attendees);
      } else {
        state = state.copyWith(busy: false, verification: check);
        _go(CheckoutStep.verify);
      }
      return true;
    } on ApiException catch (e) {
      state = state.copyWith(
        busy: false,
        fieldErrors: _flatErrors(e),
        notice: e.fieldErrors.isEmpty ? CheckoutNotice(CheckoutNoticeKind.error, error: e) : null,
      );
      return false;
    }
  }

  Future<bool> verifyCode(String code) async {
    final challenge = state.verification;
    if (challenge?.challengeId == null || state.busy) return false;
    state = state.copyWith(busy: true, fieldErrors: const {}, clearNotice: true);
    try {
      final user = await ref
          .read(authRepositoryProvider)
          .verifyLoginCode(CodeChallenge(challengeId: challenge!.challengeId!, email: state.buyer.email.trim()), code);
      ref.read(authControllerProvider.notifier).signedIn(user);
      state = state.copyWith(busy: false, clearVerification: true, buyer: state.buyer.copyWith(email: user.email));
      _go(CheckoutStep.attendees);
      return true;
    } on ApiException catch (e) {
      state = state.copyWith(busy: false, fieldErrors: {'code': e.fieldError('code') ?? e.message});
      return false;
    }
  }

  Future<void> resendCode() => submitBuyer(state.buyer);

  /* ------------------------------------------------------------------ ticket holders */

  void updateAttendee(int index, AttendeeInfo attendee) {
    if (index < 0 || index >= state.attendees.length) return;
    final list = List<AttendeeInfo>.of(state.attendees)..[index] = attendee;
    final errors = Map<String, String>.of(state.fieldErrors)..removeWhere((k, _) => k.startsWith('attendees.$index.'));
    state = state.copyWith(attendees: list, fieldErrors: errors);
    _invalidateOrderKey();
    _persist();
  }

  /// "Same as buyer": copies the buyer's contact details into this ticket (gender and profile stay as entered).
  void copyBuyerTo(int index) {
    if (index < 0 || index >= state.attendees.length) return;
    final b = state.buyer;
    updateAttendee(index, state.attendees[index].copyWith(name: b.fullName, email: b.email, phone: b.phone));
  }

  void continueFromAttendees() {
    _go(CheckoutStep.review);
    unawaited(requote());
    unawaited(loadMethods());
  }

  /* ------------------------------------------------------------------ review & payment */

  Future<void> loadMethods() async {
    state = state.copyWith(clearMethodsError: true);
    try {
      final methods = await _repo.paymentMethods(eventSlug: slug, checkoutToken: state.methods?.checkoutToken);
      final codes = methods.methods.map((m) => m.code).toList();
      final selected = codes.contains(state.paymentMethod)
          ? state.paymentMethod
          : (methods.methods.where((m) => m.isDefault).firstOrNull ?? methods.methods.firstOrNull)?.code;
      state = state.copyWith(methods: methods, paymentMethod: selected);
      _persist();
    } on ApiException catch (e) {
      state = state.copyWith(methodsError: e);
    }
  }

  void selectMethod(String code) {
    state = state.copyWith(paymentMethod: code);
    _invalidateOrderKey();
    _persist();
  }

  /// Places the order once. The Idempotency-Key is created and SAVED before the first request, so a double tap, a lost
  /// response or an app restart replays the same order instead of creating another one.
  Future<PlaceResult> placeOrder() async {
    final quote = state.quote;
    final methods = state.methods;
    if (state.busy || quote == null || !state.quoteCurrent) return const PlaceFailed();
    final requiresApproval = methods?.requiresApproval ?? quote.requiresApproval;
    if (!requiresApproval && state.paymentMethod == null) return const PlaceFailed();

    final key = state.idempotencyKey ?? _newKey();
    state = state.copyWith(busy: true, idempotencyKey: key, fieldErrors: const {}, clearNotice: true);
    _persist();

    try {
      final order = await _repo.placeOrder(
        idempotencyKey: key,
        eventSlug: slug,
        quantities: state.quantities,
        buyer: state.buyer,
        attendees: state.attendees,
        expectedTotal: quote.total.amount.toStringAsFixed(2),
        promoCode: state.promoCode,
        paymentMethod: requiresApproval ? null : state.paymentMethod,
        checkoutToken: methods?.checkoutToken,
      );
      state = state.copyWith(busy: false, orderNumber: order.orderNumber);
      _persist();
      return PlaceOk(order);
    } on ApiException catch (e) {
      state = state.copyWith(busy: false);
      await _handlePlaceError(e);
      return const PlaceFailed();
    } catch (e) {
      state = state.copyWith(busy: false, notice: CheckoutNotice(CheckoutNoticeKind.error, error: e));
      return const PlaceFailed();
    }
  }

  Future<void> _handlePlaceError(ApiException e) async {
    // A lost connection may still have created the order: keep the key so "Try again" replays it.
    final keepKey = e.kind == ApiErrorKind.network || e.kind == ApiErrorKind.timeout || e.kind == ApiErrorKind.server || e.code == 'checkout_in_progress';
    if (!keepKey) state = state.copyWith(clearIdempotencyKey: true);

    switch (e.code) {
      case 'price_changed':
        state = state.copyWith(notice: CheckoutNotice(CheckoutNoticeKind.priceChanged, message: e.message));
        await requote();
      case 'selection_unavailable':
        state = state.copyWith(
          step: CheckoutStep.tickets,
          notice: CheckoutNotice(CheckoutNoticeKind.selectionUnavailable, message: e.message),
        );
        await requote();
      case 'payment_options_changed':
        state = state.copyWith(clearMethods: true, notice: CheckoutNotice(CheckoutNoticeKind.paymentOptionsChanged, message: e.message));
        await loadMethods();
      case 'idempotency_key_reused':
        state = state.copyWith(notice: const CheckoutNotice(CheckoutNoticeKind.orderAlreadyCreated));
      default:
        if (e.isUnauthenticated) {
          state = state.copyWith(step: CheckoutStep.buyer, notice: const CheckoutNotice(CheckoutNoticeKind.sessionExpired));
        } else if (e.fieldErrors.isNotEmpty) {
          final errors = _flatErrors(e);
          final step = errors.keys.any((k) => k.startsWith('buyer.'))
              ? CheckoutStep.buyer
              : errors.keys.any((k) => k.startsWith('attendees'))
              ? CheckoutStep.attendees
              : null;
          state = state.copyWith(
            fieldErrors: errors.map((k, v) => MapEntry(k.startsWith('buyer.') ? k.substring(6) : k, v)),
            step: step,
            notice: CheckoutNotice(CheckoutNoticeKind.error, message: e.message),
          );
          if (e.fieldError('promo_code') != null) {
            state = state.copyWith(clearPromo: true, promoError: e.fieldError('promo_code'));
            await requote();
          }
        } else {
          state = state.copyWith(notice: CheckoutNotice(CheckoutNoticeKind.error, error: e));
        }
    }
    _persist();
  }

  /// After the order is paid or closed, or when the customer starts over.
  Future<void> reset() async {
    _quoteSeq++;
    await _store.clear();
    state = CheckoutState(
      slug: slug,
      ready: true,
      buyer: _user == null ? const BuyerInfo() : BuyerInfo(fullName: _user!.name, email: _user!.email, phone: _user!.phone ?? ''),
    );
  }

  /* ------------------------------------------------------------------ navigation */

  void goTo(CheckoutStep step) => _go(step);

  /// Back inside the flow. Returns false when already on the first step (the screen then closes).
  bool back() {
    final target = switch (state.step) {
      CheckoutStep.tickets => null,
      CheckoutStep.buyer => CheckoutStep.tickets,
      CheckoutStep.verify => CheckoutStep.buyer,
      CheckoutStep.attendees => CheckoutStep.buyer,
      CheckoutStep.review => CheckoutStep.attendees,
    };
    if (target == null) return false;
    _go(target);
    return true;
  }

  void dismissNotice() => state = state.copyWith(clearNotice: true);

  void _go(CheckoutStep step) {
    state = state.copyWith(step: step);
    _persist();
  }

  /// Anything that changes the order body gets a fresh key (an unchanged retry keeps it). Editing after an order was
  /// created starts a NEW order: the earlier unpaid one stays in My Orders and expires unpaid by the server's own rule.
  void _invalidateOrderKey() {
    if (state.idempotencyKey != null || state.orderNumber != null) state = state.copyWith(clearIdempotencyKey: true, clearOrder: true);
  }

  static Map<String, String> _flatErrors(ApiException e) => e.fieldErrors.map((k, v) => MapEntry(k, v.isEmpty ? '' : v.first));

  static String _newKey() {
    final r = Random.secure();
    const chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    return 'app-${List.generate(40, (_) => chars[r.nextInt(chars.length)]).join()}';
  }
}

final checkoutControllerProvider = NotifierProvider.autoDispose.family<CheckoutController, CheckoutState, String>(CheckoutController.new);
