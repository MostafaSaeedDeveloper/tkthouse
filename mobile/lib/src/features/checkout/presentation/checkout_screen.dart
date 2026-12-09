import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/format/formatters.dart';
import '../../../core/network/api_exception.dart';
import '../../../core/router/app_router.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../../../ui/buttons.dart';
import '../../../ui/inputs.dart';
import '../../../ui/price_text.dart';
import '../../../ui/quantity_stepper.dart';
import '../../../ui/states.dart';
import '../../../ui/status_badge.dart';
import '../../auth/application/auth_controller.dart';
import '../../events/data/event_models.dart';
import '../../events/presentation/events_providers.dart';
import '../../../demo/demo_notice.dart';
import '../application/checkout_controller.dart';
import '../data/checkout_models.dart';

/// The booking flow: tickets → your details (→ e-mail code for guests) → ticket holders → review & pay.
/// Every price on these screens is the server's quote; the app never adds anything up.
class CheckoutScreen extends ConsumerWidget {
  const CheckoutScreen({super.key, required this.slug});

  final String slug;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final state = ref.watch(checkoutControllerProvider(slug));
    final ctrl = ref.read(checkoutControllerProvider(slug).notifier);
    final event = ref.watch(eventDetailsProvider(slug));

    final disabled = state.quoteError is ApiException && (state.quoteError as ApiException).code == 'checkout_disabled';

    return PopScope(
      canPop: state.step == CheckoutStep.tickets || disabled,
      onPopInvokedWithResult: (didPop, _) {
        if (!didPop) ctrl.back();
      },
      child: Scaffold(
        appBar: AppBar(
          title: Text(l10n.bookTickets),
          leading: IconButton(
            tooltip: MaterialLocalizations.of(context).backButtonTooltip,
            icon: const BackButtonIcon(),
            onPressed: () {
              if (disabled || !ctrl.back()) context.canPop() ? context.pop() : context.go(Routes.event(slug));
            },
          ),
        ),
        body: !state.ready
            ? const Center(child: CircularProgressIndicator())
            : event.when(
                loading: () => const Center(child: CircularProgressIndicator()),
                error: (e, _) => ErrorState(error: e, onRetry: () => ref.invalidate(eventDetailsProvider(slug))),
                data: (details) => disabled
                    ? _CheckoutUnavailable(event: details)
                    : Column(
                        children: [
                          _StepHeader(step: state.step),
                          if (state.orderNumber != null && state.step != CheckoutStep.review) _UnpaidOrderBanner(slug: slug, orderNumber: state.orderNumber!),
                          if (state.notice != null) _NoticeBanner(notice: state.notice!, onClose: ctrl.dismissNotice),
                          Expanded(
                            child: switch (state.step) {
                              CheckoutStep.tickets => _TicketsStep(slug: slug, event: details),
                              CheckoutStep.buyer => _BuyerStep(slug: slug),
                              CheckoutStep.verify => _VerifyStep(slug: slug),
                              CheckoutStep.attendees => _AttendeesStep(slug: slug),
                              CheckoutStep.review => _ReviewStep(slug: slug, event: details),
                            },
                          ),
                        ],
                      ),
              ),
      ),
    );
  }
}

/* =================================================================== shared pieces */

class _StepHeader extends StatelessWidget {
  const _StepHeader({required this.step});

  final CheckoutStep step;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final labels = [l10n.stepTickets, l10n.stepDetails, l10n.stepHolders, l10n.stepReview];
    final current = switch (step) {
      CheckoutStep.tickets => 0,
      CheckoutStep.buyer || CheckoutStep.verify => 1,
      CheckoutStep.attendees => 2,
      CheckoutStep.review => 3,
    };

    return Semantics(
      label: l10n.stepOf(current + 1, labels.length),
      child: Padding(
        padding: const EdgeInsets.fromLTRB(TktSpace.page, TktSpace.xs, TktSpace.page, TktSpace.sm),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                for (var i = 0; i < labels.length; i++) ...[
                  Expanded(
                    child: AnimatedContainer(
                      duration: TktDurations.normal,
                      height: 4,
                      decoration: BoxDecoration(
                        color: i <= current ? TktColors.primary : TktColors.surfaceHigh,
                        borderRadius: BorderRadius.circular(TktRadius.pill),
                      ),
                    ),
                  ),
                  if (i < labels.length - 1) const SizedBox(width: TktSpace.xxs),
                ],
              ],
            ),
            const SizedBox(height: TktSpace.xs),
            ExcludeSemantics(
              child: Text(
                '${l10n.stepOf(current + 1, labels.length)} · ${labels[current]}',
                style: Theme.of(context).textTheme.labelMedium?.copyWith(color: TktColors.textSoft),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _NoticeBanner extends StatelessWidget {
  const _NoticeBanner({required this.notice, required this.onClose});

  final CheckoutNotice notice;
  final VoidCallback onClose;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final text = switch (notice.kind) {
      CheckoutNoticeKind.sessionExpired => l10n.errorSessionExpired,
      CheckoutNoticeKind.orderAlreadyCreated => l10n.noticeOrderAlreadyCreated,
      CheckoutNoticeKind.error when notice.error != null => errorMessage(context, notice.error!),
      _ => notice.message ?? l10n.errorGeneric,
    };
    final warning = notice.kind != CheckoutNoticeKind.error;

    return Padding(
      padding: const EdgeInsets.fromLTRB(TktSpace.page, 0, TktSpace.page, TktSpace.sm),
      child: Semantics(
        liveRegion: true,
        child: Container(
          padding: const EdgeInsetsDirectional.fromSTEB(TktSpace.sm, TktSpace.xs, TktSpace.xxs, TktSpace.xs),
          decoration: BoxDecoration(
            color: (warning ? TktColors.warning : TktColors.danger).withValues(alpha: 0.12),
            borderRadius: BorderRadius.circular(TktRadius.md),
            border: Border.all(color: (warning ? TktColors.warning : TktColors.danger).withValues(alpha: 0.4)),
          ),
          child: Row(
            children: [
              Icon(warning ? Icons.info_outline_rounded : Icons.error_outline_rounded, size: 20, color: warning ? TktColors.warning : TktColors.danger),
              const SizedBox(width: TktSpace.xs),
              Expanded(
                child: Text(text, style: Theme.of(context).textTheme.bodyMedium?.copyWith(color: TktColors.text)),
              ),
              IconButton(tooltip: MaterialLocalizations.of(context).closeButtonTooltip, icon: const Icon(Icons.close_rounded, size: 20), onPressed: onClose),
            ],
          ),
        ),
      ),
    );
  }
}

class _UnpaidOrderBanner extends ConsumerWidget {
  const _UnpaidOrderBanner({required this.slug, required this.orderNumber});

  final String slug;
  final String orderNumber;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    return Padding(
      padding: const EdgeInsets.fromLTRB(TktSpace.page, 0, TktSpace.page, TktSpace.sm),
      child: Container(
        padding: const EdgeInsets.all(TktSpace.sm),
        decoration: BoxDecoration(
          color: TktColors.surfaceRaised,
          borderRadius: BorderRadius.circular(TktRadius.md),
          border: Border.all(color: TktColors.primary.withValues(alpha: 0.4)),
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(l10n.unpaidOrderBanner(orderNumber), style: Theme.of(context).textTheme.bodyMedium?.copyWith(color: TktColors.text)),
            const SizedBox(height: TktSpace.xs),
            Wrap(
              spacing: TktSpace.xs,
              runSpacing: TktSpace.xs,
              children: [
                FilledButton(onPressed: () => context.push(Routes.pay(orderNumber), extra: const StartPayment()), child: Text(l10n.continuePayment)),
                TextButton(onPressed: () => ref.read(checkoutControllerProvider(slug).notifier).reset(), child: Text(l10n.startOver)),
              ],
            ),
          ],
        ),
      ),
    );
  }
}

class _BottomBar extends StatelessWidget {
  const _BottomBar({required this.child, this.summary});

  final Widget child;
  final Widget? summary;

  @override
  Widget build(BuildContext context) => SafeArea(
    top: false,
    child: Container(
      padding: const EdgeInsets.fromLTRB(TktSpace.page, TktSpace.sm, TktSpace.page, TktSpace.sm),
      decoration: const BoxDecoration(
        color: TktColors.surface,
        border: Border(top: BorderSide(color: TktColors.line)),
      ),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          if (summary != null) ...[summary!, const SizedBox(height: TktSpace.sm)],
          child,
        ],
      ),
    ),
  );
}

/// Total from the server quote (or "updating" while a new quote is on its way).
class _QuoteSummary extends StatelessWidget {
  const _QuoteSummary({required this.state});

  final CheckoutState state;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final quote = state.quote;

    return Semantics(
      liveRegion: true,
      child: Row(
        children: [
          Expanded(
            child: Text(state.selectedCount == 0 ? l10n.checkoutSelectTickets : l10n.checkoutPeople(state.selectedCount), style: theme.textTheme.bodyMedium),
          ),
          if (state.quoting)
            Row(
              mainAxisSize: MainAxisSize.min,
              children: [
                const SizedBox.square(dimension: 14, child: CircularProgressIndicator(strokeWidth: 2)),
                const SizedBox(width: TktSpace.xs),
                Text(l10n.checkoutUpdatingPrice, style: theme.textTheme.bodySmall),
              ],
            )
          else if (quote != null && state.selectedCount > 0)
            Text(
              '${l10n.orderTotal}  ${quote.total.format(Localizations.localeOf(context).languageCode)}',
              style: theme.textTheme.titleMedium?.copyWith(color: TktColors.text, fontWeight: FontWeight.w700),
            ),
        ],
      ),
    );
  }
}

/* =================================================================== 1. tickets */

class _TicketsStep extends ConsumerWidget {
  const _TicketsStep({required this.slug, required this.event});

  final String slug;
  final EventDetails event;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final lang = Localizations.localeOf(context).languageCode;
    final state = ref.watch(checkoutControllerProvider(slug));
    final ctrl = ref.read(checkoutControllerProvider(slug).notifier);
    final s = event.summary;

    return Column(
      children: [
        Expanded(
          child: ListView(
            padding: const EdgeInsets.fromLTRB(TktSpace.page, 0, TktSpace.page, TktSpace.lg),
            children: [
              Text(s.name, style: theme.textTheme.titleLarge),
              const SizedBox(height: TktSpace.xxs),
              Text(
                [
                  if (s.startsOn != null) Dates.day(s.startsOn!, lang),
                  if (s.startTime != null) s.startTime!,
                  if (s.location.isNotEmpty) s.location,
                ].join(' · '),
                style: theme.textTheme.bodySmall,
              ),
              if (event.requiresApproval) ...[const SizedBox(height: TktSpace.sm), _InfoNote(text: l10n.eventApprovalNote)],
              const SizedBox(height: TktSpace.md),
              if (event.ticketTypes.where((t) => t.isAvailable).isEmpty)
                EmptyState(icon: Icons.event_busy_rounded, title: l10n.soldOut, message: l10n.checkoutNoTicketsAvailable),
              for (final t in event.ticketTypes) ...[
                _TicketRow(ticket: t, quantity: state.quantities[t.id] ?? 0, onChanged: (q) => ctrl.setQuantity(t.id, q)),
                const SizedBox(height: TktSpace.sm),
              ],
              if (state.quoteError != null && !state.quoting) ...[
                const SizedBox(height: TktSpace.xs),
                Text(errorMessage(context, state.quoteError!), style: theme.textTheme.bodyMedium?.copyWith(color: TktColors.danger)),
                Align(
                  alignment: AlignmentDirectional.centerStart,
                  child: TextButton.icon(onPressed: ctrl.requote, icon: const Icon(Icons.refresh_rounded), label: Text(l10n.retry)),
                ),
              ],
              if (event.hasFees) Text(l10n.eventFees, style: theme.textTheme.bodySmall),
            ],
          ),
        ),
        _BottomBar(
          summary: _QuoteSummary(state: state),
          child: TktPrimaryButton(label: l10n.checkoutContinue, onPressed: state.quoteCurrent ? ctrl.continueFromTickets : null),
        ),
      ],
    );
  }
}

class _TicketRow extends StatelessWidget {
  const _TicketRow({required this.ticket, required this.quantity, required this.onChanged});

  final TicketType ticket;
  final int quantity;
  final ValueChanged<int> onChanged;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final selected = quantity > 0;

    return Opacity(
      opacity: ticket.isAvailable ? 1 : 0.55,
      child: Container(
        padding: const EdgeInsets.all(TktSpace.md),
        decoration: BoxDecoration(
          color: TktColors.surface,
          borderRadius: BorderRadius.circular(TktRadius.lg),
          border: Border.all(color: selected ? TktColors.primary : TktColors.line, width: selected ? 1.5 : 1),
        ),
        child: Row(
          children: [
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Wrap(
                    spacing: TktSpace.xs,
                    runSpacing: TktSpace.xxs,
                    crossAxisAlignment: WrapCrossAlignment.center,
                    children: [
                      Text(ticket.name, style: theme.textTheme.titleMedium),
                      if (ticket.discountLabel != null && ticket.isAvailable) StatusBadge(label: ticket.discountLabel!, variant: BadgeVariant.accent),
                      if (ticket.isSoldOut) StatusBadge(label: l10n.soldOut, variant: BadgeVariant.danger),
                    ],
                  ),
                  const SizedBox(height: TktSpace.xxs),
                  if (ticket.currentPrice != null) PriceText(price: ticket.currentPrice!, original: ticket.price, freeLabel: l10n.free),
                  Text(ticket.isCouple ? l10n.quantityCoupleHint : l10n.ticketMaxPerOrder(ticket.maxQuantity), style: theme.textTheme.bodySmall),
                ],
              ),
            ),
            const SizedBox(width: TktSpace.xs),
            QuantityStepper(
              value: quantity,
              max: ticket.isCouple ? 2 : ticket.maxQuantity,
              step: ticket.isCouple ? 2 : 1,
              enabled: ticket.isAvailable,
              onChanged: onChanged,
              increaseLabel: l10n.quantityIncrease(ticket.name),
              decreaseLabel: l10n.quantityDecrease(ticket.name),
            ),
          ],
        ),
      ),
    );
  }
}

class _InfoNote extends StatelessWidget {
  const _InfoNote({required this.text, this.icon = Icons.info_outline_rounded});

  final String text;
  final IconData icon;

  @override
  Widget build(BuildContext context) => Container(
    padding: const EdgeInsets.all(TktSpace.sm),
    decoration: BoxDecoration(color: TktColors.surfaceRaised, borderRadius: BorderRadius.circular(TktRadius.md)),
    child: Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Icon(icon, size: 18, color: TktColors.info),
        const SizedBox(width: TktSpace.sm),
        Expanded(
          child: Text(text, style: Theme.of(context).textTheme.bodySmall?.copyWith(color: TktColors.textSoft)),
        ),
      ],
    ),
  );
}

/* =================================================================== 2. buyer */

final _nameRule = RegExp(r"^[\p{L}\p{M}\s.'’\-]+$", unicode: true);
final _emailRule = RegExp(r'^[^@\s]+@[^@\s]+\.[^@\s]+$');

String? _vRequired(String? v, AppLocalizations l10n) => (v == null || v.trim().isEmpty) ? l10n.validationRequired : null;
String? _vName(String? v, AppLocalizations l10n) => _vRequired(v, l10n) ?? (_nameRule.hasMatch(v!.trim()) ? null : l10n.validationName);
String? _vEmail(String? v, AppLocalizations l10n) => _vRequired(v, l10n) ?? (_emailRule.hasMatch(v!.trim()) ? null : l10n.validationEmail);

class _BuyerStep extends ConsumerStatefulWidget {
  const _BuyerStep({required this.slug});

  final String slug;

  @override
  ConsumerState<_BuyerStep> createState() => _BuyerStepState();
}

class _BuyerStepState extends ConsumerState<_BuyerStep> {
  final _form = GlobalKey<FormState>();
  late final _name = TextEditingController(text: ref.read(checkoutControllerProvider(widget.slug)).buyer.fullName);
  late final _email = TextEditingController(text: ref.read(checkoutControllerProvider(widget.slug)).buyer.email);
  late String _phone = ref.read(checkoutControllerProvider(widget.slug)).buyer.phone;

  @override
  void dispose() {
    _name.dispose();
    _email.dispose();
    super.dispose();
  }

  BuyerInfo get _buyer => BuyerInfo(fullName: _name.text, email: _email.text, phone: _phone);

  Future<void> _submit() async {
    FocusScope.of(context).unfocus();
    if (!(_form.currentState?.validate() ?? false)) return;
    await ref.read(checkoutControllerProvider(widget.slug).notifier).submitBuyer(_buyer);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final state = ref.watch(checkoutControllerProvider(widget.slug));
    final ctrl = ref.read(checkoutControllerProvider(widget.slug).notifier);
    final auth = ref.watch(authControllerProvider);
    final signedIn = auth is AuthSignedIn;
    if (signedIn && _email.text != auth.user.email) _email.text = auth.user.email;

    return Column(
      children: [
        Expanded(
          child: Form(
            key: _form,
            child: AutofillGroup(
              child: ListView(
                padding: const EdgeInsets.fromLTRB(TktSpace.page, 0, TktSpace.page, TktSpace.lg),
                children: [
                  Text(l10n.buyerTitle, style: theme.textTheme.titleLarge),
                  const SizedBox(height: TktSpace.xs),
                  if (signedIn)
                    Text(l10n.buyerSignedInAs(auth.user.email), style: theme.textTheme.bodyMedium)
                  else ...[
                    _InfoNote(text: l10n.buyerGuestNote, icon: Icons.mark_email_read_outlined),
                    Align(
                      alignment: AlignmentDirectional.centerStart,
                      child: TextButton(
                        onPressed: () => context.push(Uri(path: Routes.login, queryParameters: {'from': Routes.checkout(widget.slug)}).toString()),
                        child: Text('${l10n.buyerHaveAccount} ${l10n.signIn}'),
                      ),
                    ),
                  ],
                  const SizedBox(height: TktSpace.md),
                  TktTextField(
                    label: l10n.fieldFullName,
                    controller: _name,
                    textInputAction: TextInputAction.next,
                    autofillHints: const [AutofillHints.name],
                    prefixIcon: Icons.person_outline_rounded,
                    errorText: state.fieldErrors['full_name'],
                    validator: (v) => _vName(v, l10n),
                    maxLength: 255,
                  ),
                  _Sync(controller: _name, onChanged: (_) => ctrl.updateBuyer(_buyer)),
                  const SizedBox(height: TktSpace.sm),
                  TktTextField(
                    label: l10n.fieldEmail,
                    controller: _email,
                    enabled: !signedIn,
                    keyboardType: TextInputType.emailAddress,
                    textInputAction: TextInputAction.next,
                    autofillHints: const [AutofillHints.email],
                    prefixIcon: Icons.alternate_email_rounded,
                    textDirection: TextDirection.ltr,
                    errorText: state.fieldErrors['email'],
                    validator: (v) => _vEmail(v, l10n),
                    maxLength: 255,
                  ),
                  _Sync(controller: _email, onChanged: (_) => ctrl.updateBuyer(_buyer)),
                  const SizedBox(height: TktSpace.sm),
                  PhoneField(
                    label: l10n.fieldPhone,
                    initialValue: _phone,
                    errorText: state.fieldErrors['phone'],
                    onChanged: (v) {
                      _phone = v;
                      ctrl.updateBuyer(_buyer);
                    },
                  ),
                ],
              ),
            ),
          ),
        ),
        _BottomBar(
          summary: _QuoteSummary(state: state),
          child: TktPrimaryButton(label: l10n.checkoutContinue, loading: state.busy, onPressed: _submit),
        ),
      ],
    );
  }
}

/* =================================================================== 2b. e-mail code (guests) */

class _VerifyStep extends ConsumerStatefulWidget {
  const _VerifyStep({required this.slug});

  final String slug;

  @override
  ConsumerState<_VerifyStep> createState() => _VerifyStepState();
}

class _VerifyStepState extends ConsumerState<_VerifyStep> {
  final _code = TextEditingController();
  int _resendIn = 0;
  Timer? _timer;

  @override
  void initState() {
    super.initState();
    _countdown(ref.read(checkoutControllerProvider(widget.slug)).verification?.resendAfterSeconds ?? 30);
  }

  @override
  void dispose() {
    _timer?.cancel();
    _code.dispose();
    super.dispose();
  }

  void _countdown(int seconds) {
    _timer?.cancel();
    setState(() => _resendIn = seconds);
    _timer = Timer.periodic(const Duration(seconds: 1), (t) {
      if (!mounted) return t.cancel();
      setState(() => _resendIn = (_resendIn - 1).clamp(0, 999));
      if (_resendIn == 0) t.cancel();
    });
  }

  Future<void> _verify() async {
    final code = _code.text.trim();
    if (code.length != 6) return;
    FocusScope.of(context).unfocus();
    await ref.read(checkoutControllerProvider(widget.slug).notifier).verifyCode(code);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final state = ref.watch(checkoutControllerProvider(widget.slug));
    final ctrl = ref.read(checkoutControllerProvider(widget.slug).notifier);
    final masked = state.verification?.emailMasked ?? state.buyer.email;

    return Column(
      children: [
        Expanded(
          child: ListView(
            padding: const EdgeInsets.fromLTRB(TktSpace.page, 0, TktSpace.page, TktSpace.lg),
            children: [
              Text(l10n.verifyCheckoutTitle, style: theme.textTheme.titleLarge),
              const SizedBox(height: TktSpace.xs),
              Text(l10n.verifyCheckoutBody(masked), style: theme.textTheme.bodyMedium),
              const SizedBox(height: TktSpace.lg),
              TktTextField(
                label: l10n.fieldCode,
                controller: _code,
                keyboardType: TextInputType.number,
                textInputAction: TextInputAction.done,
                autofillHints: const [AutofillHints.oneTimeCode],
                inputFormatters: [FilteringTextInputFormatter.digitsOnly, LengthLimitingTextInputFormatter(6)],
                textDirection: TextDirection.ltr,
                prefixIcon: Icons.pin_outlined,
                errorText: state.fieldErrors['code'],
                onSubmitted: (_) => _verify(),
              ),
              const SizedBox(height: TktSpace.sm),
              Wrap(
                spacing: TktSpace.xs,
                children: [
                  TextButton(
                    onPressed: _resendIn > 0 || state.busy
                        ? null
                        : () async {
                            await ctrl.resendCode();
                            if (mounted) _countdown(30);
                          },
                    child: Text(_resendIn > 0 ? l10n.resendIn(_resendIn) : l10n.resendCode),
                  ),
                  TextButton(onPressed: () => ctrl.goTo(CheckoutStep.buyer), child: Text(l10n.changeEmail)),
                ],
              ),
            ],
          ),
        ),
        _BottomBar(
          child: TktPrimaryButton(label: l10n.verify, loading: state.busy, onPressed: _verify),
        ),
      ],
    );
  }
}

/* =================================================================== 3. ticket holders */

class _AttendeesStep extends ConsumerStatefulWidget {
  const _AttendeesStep({required this.slug});

  final String slug;

  @override
  ConsumerState<_AttendeesStep> createState() => _AttendeesStepState();
}

class _AttendeesStepState extends ConsumerState<_AttendeesStep> {
  final _form = GlobalKey<FormState>();

  void _continue() {
    FocusScope.of(context).unfocus();
    if (!(_form.currentState?.validate() ?? false)) return;
    ref.read(checkoutControllerProvider(widget.slug).notifier).continueFromAttendees();
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final state = ref.watch(checkoutControllerProvider(widget.slug));
    final holders = state.quote?.holders ?? const <HolderSlot>[];

    return Column(
      children: [
        Expanded(
          child: Form(
            key: _form,
            child: ListView(
              padding: const EdgeInsets.fromLTRB(TktSpace.page, 0, TktSpace.page, TktSpace.lg),
              children: [
                Text(l10n.holdersTitle, style: theme.textTheme.titleLarge),
                const SizedBox(height: TktSpace.xs),
                Text(l10n.holdersBody, style: theme.textTheme.bodySmall),
                if (state.fieldErrors['attendees'] != null) ...[
                  const SizedBox(height: TktSpace.xs),
                  Text(state.fieldErrors['attendees']!, style: theme.textTheme.bodyMedium?.copyWith(color: TktColors.danger)),
                ],
                const SizedBox(height: TktSpace.md),
                for (var i = 0; i < state.attendees.length && i < holders.length; i++) ...[
                  _HolderCard(slug: widget.slug, index: i, slot: holders[i]),
                  const SizedBox(height: TktSpace.md),
                ],
              ],
            ),
          ),
        ),
        _BottomBar(
          summary: _QuoteSummary(state: state),
          child: TktPrimaryButton(label: l10n.checkoutContinue, onPressed: state.quoteCurrent ? _continue : null),
        ),
      ],
    );
  }
}

class _HolderCard extends ConsumerStatefulWidget {
  const _HolderCard({required this.slug, required this.index, required this.slot});

  final String slug;
  final int index;
  final HolderSlot slot;

  @override
  ConsumerState<_HolderCard> createState() => _HolderCardState();
}

class _HolderCardState extends ConsumerState<_HolderCard> {
  late final AttendeeInfo _initial = ref.read(checkoutControllerProvider(widget.slug)).attendees[widget.index];
  late final _name = TextEditingController(text: _initial.name);
  late final _email = TextEditingController(text: _initial.email);
  late final _social = TextEditingController(text: _initial.socialProfile);
  int _phoneVersion = 0;

  @override
  void dispose() {
    _name.dispose();
    _email.dispose();
    _social.dispose();
    super.dispose();
  }

  AttendeeInfo get _current => ref.read(checkoutControllerProvider(widget.slug)).attendees[widget.index];

  void _save(AttendeeInfo next) => ref.read(checkoutControllerProvider(widget.slug).notifier).updateAttendee(widget.index, next);

  void _sameAsBuyer() {
    ref.read(checkoutControllerProvider(widget.slug).notifier).copyBuyerTo(widget.index);
    final a = _current;
    setState(() {
      _name.text = a.name;
      _email.text = a.email;
      _phoneVersion++; // rebuilds the phone field with the copied number
    });
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final errors = ref.watch(checkoutControllerProvider(widget.slug).select((s) => s.fieldErrors));
    final attendee = ref.watch(checkoutControllerProvider(widget.slug).select((s) => s.attendees[widget.index]));
    String? err(String field) => errors['attendees.${widget.index}.$field'];
    final fixed = widget.slot.fixedGender;

    return Container(
      padding: const EdgeInsets.all(TktSpace.md),
      decoration: BoxDecoration(
        color: TktColors.surface,
        borderRadius: BorderRadius.circular(TktRadius.lg),
        border: Border.all(color: TktColors.line),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(l10n.holderTicket(widget.index + 1, widget.slot.ticketName), style: theme.textTheme.titleMedium),
                    if (widget.slot.isCouple) Text(l10n.holderCouplePerson(widget.slot.position), style: theme.textTheme.bodySmall),
                  ],
                ),
              ),
              TextButton.icon(onPressed: _sameAsBuyer, icon: const Icon(Icons.content_copy_rounded, size: 18), label: Text(l10n.holderSameAsBuyer)),
            ],
          ),
          const SizedBox(height: TktSpace.sm),
          TktTextField(
            label: l10n.fieldFullName,
            controller: _name,
            textInputAction: TextInputAction.next,
            errorText: err('name'),
            validator: (v) => _vName(v, l10n),
            maxLength: 255,
            onSubmitted: (_) {},
          ),
          _Sync(
            controller: _name,
            onChanged: (v) => _save(_current.copyWith(name: v)),
          ),
          const SizedBox(height: TktSpace.sm),
          TktTextField(
            label: l10n.fieldEmail,
            controller: _email,
            keyboardType: TextInputType.emailAddress,
            textInputAction: TextInputAction.next,
            textDirection: TextDirection.ltr,
            errorText: err('email'),
            validator: (v) => _vEmail(v, l10n),
            maxLength: 255,
          ),
          _Sync(
            controller: _email,
            onChanged: (v) => _save(_current.copyWith(email: v)),
          ),
          const SizedBox(height: TktSpace.sm),
          PhoneField(
            key: ValueKey('phone-${widget.index}-$_phoneVersion'),
            label: l10n.fieldPhone,
            initialValue: attendee.phone,
            errorText: err('phone'),
            validator: (_) => _current.phone.trim().isEmpty ? l10n.validationRequired : null,
            onChanged: (v) => _save(_current.copyWith(phone: v)),
          ),
          const SizedBox(height: TktSpace.sm),
          if (fixed != null)
            Row(
              children: [
                Text('${l10n.fieldGender}: ', style: theme.textTheme.bodyMedium),
                StatusBadge(label: l10n.genderOnly(fixed == 'female' ? l10n.genderFemale : l10n.genderMale)),
              ],
            )
          else
            FormField<String>(
              initialValue: attendee.gender,
              validator: (_) => _current.gender.isEmpty ? l10n.validationGender : null,
              builder: (field) => Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(l10n.fieldGender, style: theme.textTheme.bodyMedium),
                  const SizedBox(height: TktSpace.xs),
                  SegmentedButton<String>(
                    emptySelectionAllowed: true,
                    showSelectedIcon: false,
                    segments: [
                      ButtonSegment(value: 'male', label: Text(l10n.genderMale)),
                      ButtonSegment(value: 'female', label: Text(l10n.genderFemale)),
                    ],
                    selected: {if (attendee.gender.isNotEmpty) attendee.gender},
                    onSelectionChanged: (v) {
                      final g = v.isEmpty ? '' : v.first;
                      _save(_current.copyWith(gender: g));
                      field.didChange(g);
                    },
                  ),
                  if (field.errorText != null || err('gender') != null)
                    Padding(
                      padding: const EdgeInsets.only(top: TktSpace.xxs),
                      child: Text(field.errorText ?? err('gender')!, style: theme.textTheme.bodySmall?.copyWith(color: TktColors.danger)),
                    ),
                ],
              ),
            ),
          const SizedBox(height: TktSpace.sm),
          TktTextField(
            label: l10n.fieldSocialProfile,
            controller: _social,
            textDirection: TextDirection.ltr,
            prefixIcon: Icons.alternate_email_rounded,
            errorText: err('social_profile'),
            validator: (v) => _vRequired(v, l10n),
            maxLength: 255,
          ),
          _Sync(
            controller: _social,
            onChanged: (v) => _save(_current.copyWith(socialProfile: v)),
          ),
        ],
      ),
    );
  }
}

/// Forwards text changes of a controller (keeps TktTextField unchanged).
class _Sync extends StatefulWidget {
  const _Sync({required this.controller, required this.onChanged});

  final TextEditingController controller;
  final ValueChanged<String> onChanged;

  @override
  State<_Sync> createState() => _SyncState();
}

class _SyncState extends State<_Sync> {
  late String _last = widget.controller.text;

  @override
  void initState() {
    super.initState();
    widget.controller.addListener(_listener);
  }

  @override
  void dispose() {
    widget.controller.removeListener(_listener);
    super.dispose();
  }

  void _listener() {
    if (widget.controller.text == _last) return;
    _last = widget.controller.text;
    widget.onChanged(_last);
  }

  @override
  Widget build(BuildContext context) => const SizedBox.shrink();
}

/* =================================================================== 4. review & pay */

class _ReviewStep extends ConsumerStatefulWidget {
  const _ReviewStep({required this.slug, required this.event});

  final String slug;
  final EventDetails event;

  @override
  ConsumerState<_ReviewStep> createState() => _ReviewStepState();
}

class _ReviewStepState extends ConsumerState<_ReviewStep> {
  final _promo = TextEditingController();

  @override
  void dispose() {
    _promo.dispose();
    super.dispose();
  }

  Future<void> _pay() async {
    final ctrl = ref.read(checkoutControllerProvider(widget.slug).notifier);
    final existing = ref.read(checkoutControllerProvider(widget.slug)).orderNumber;
    if (existing != null) {
      // The order exists already (e.g. the payment page was closed): continue paying it, never place a second one.
      context.push(Routes.pay(existing), extra: const StartPayment());
      return;
    }
    final result = await ctrl.placeOrder();
    if (!mounted || result is! PlaceOk) return;
    final order = result.order;
    if (order.nextAction != NextAction.pay) await ctrl.reset(); // approval request / nothing to pay: the draft is done
    if (!mounted) return;
    context.pushReplacement(Routes.pay(order.orderNumber), extra: order.nextAction == NextAction.pay ? const StartPayment() : null);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final lang = Localizations.localeOf(context).languageCode;
    final state = ref.watch(checkoutControllerProvider(widget.slug));
    final ctrl = ref.read(checkoutControllerProvider(widget.slug).notifier);
    final quote = state.quote;
    final methods = state.methods;
    final approval = methods?.requiresApproval ?? quote?.requiresApproval ?? widget.event.requiresApproval;
    final canSubmit = state.quoteCurrent && (approval || (state.paymentMethod != null && (methods?.methods.isNotEmpty ?? false)));

    return Column(
      children: [
        Expanded(
          child: ListView(
            padding: const EdgeInsets.fromLTRB(TktSpace.page, 0, TktSpace.page, TktSpace.lg),
            children: [
              Text(l10n.reviewTitle, style: theme.textTheme.titleLarge),
              const DemoNotice(DemoNoticeKind.booking),
              const SizedBox(height: TktSpace.xxs),
              Text(widget.event.summary.name, style: theme.textTheme.bodyMedium),
              const SizedBox(height: TktSpace.md),

              _Section(
                title: l10n.reviewTickets,
                onEdit: () => ctrl.goTo(CheckoutStep.tickets),
                children: [
                  if (quote != null)
                    for (final line in quote.lines) _AmountRow(label: '${line.name} × ${line.quantity}', amount: line.total.format(lang)),
                ],
              ),
              _Section(
                title: l10n.reviewBuyer,
                onEdit: () => ctrl.goTo(CheckoutStep.buyer),
                children: [
                  Text(state.buyer.fullName, style: theme.textTheme.bodyLarge?.copyWith(color: TktColors.text)),
                  Text(state.buyer.email, style: theme.textTheme.bodySmall, textDirection: TextDirection.ltr),
                  if (state.buyer.phone.isNotEmpty) Text(state.buyer.phone, style: theme.textTheme.bodySmall, textDirection: TextDirection.ltr),
                ],
              ),
              _Section(
                title: l10n.orderAttendees,
                onEdit: () => ctrl.goTo(CheckoutStep.attendees),
                children: [
                  for (var i = 0; i < state.attendees.length; i++)
                    Text(
                      '${i + 1}. ${state.attendees[i].name}${quote != null && i < quote.holders.length ? ' · ${quote.holders[i].ticketName}' : ''}',
                      style: theme.textTheme.bodyMedium,
                    ),
                ],
              ),

              _Section(
                title: l10n.promoTitle,
                children: [
                  if (state.promoCode != null)
                    Row(
                      children: [
                        const Icon(Icons.local_offer_outlined, color: TktColors.success, size: 18),
                        const SizedBox(width: TktSpace.xs),
                        Expanded(
                          child: Text(l10n.promoApplied(state.promoCode!), style: theme.textTheme.bodyMedium?.copyWith(color: TktColors.text)),
                        ),
                        TextButton(onPressed: state.busy ? null : ctrl.removePromo, child: Text(l10n.promoRemove)),
                      ],
                    )
                  else
                    Row(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Expanded(
                          child: TktTextField(
                            label: l10n.promoTitle,
                            controller: _promo,
                            textDirection: TextDirection.ltr,
                            errorText: state.promoError,
                            maxLength: 50,
                            onSubmitted: (v) => ctrl.applyPromo(v),
                          ),
                        ),
                        const SizedBox(width: TktSpace.xs),
                        Padding(
                          padding: const EdgeInsets.only(top: 6),
                          child: TktSecondaryButton(
                            label: l10n.promoApply,
                            expand: false,
                            onPressed: state.promoBusy ? null : () => ctrl.applyPromo(_promo.text),
                          ),
                        ),
                      ],
                    ),
                ],
              ),

              _Section(
                title: l10n.orderSummary,
                children: [
                  if (quote == null || state.quoting)
                    const Padding(
                      padding: EdgeInsets.all(TktSpace.sm),
                      child: Center(child: CircularProgressIndicator()),
                    )
                  else ...[
                    _AmountRow(label: l10n.orderSubtotal, amount: quote.subtotal.format(lang)),
                    if (quote.discount != null) _AmountRow(label: l10n.orderDiscount, amount: '− ${quote.discount!.format(lang)}', color: TktColors.success),
                    for (final fee in quote.fees) _AmountRow(label: fee.name, amount: fee.amount.format(lang)),
                    const Divider(height: TktSpace.lg),
                    _AmountRow(label: l10n.orderTotal, amount: quote.total.format(lang), strong: true),
                  ],
                  if (state.quoteError != null)
                    Text(errorMessage(context, state.quoteError!), style: theme.textTheme.bodySmall?.copyWith(color: TktColors.danger)),
                ],
              ),

              if (approval)
                _InfoNote(text: l10n.approvalReviewNote)
              else
                _Section(
                  title: l10n.paymentMethodTitle,
                  children: [
                    if (state.methodsError != null)
                      Row(
                        children: [
                          Expanded(
                            child: Text(errorMessage(context, state.methodsError!), style: theme.textTheme.bodySmall?.copyWith(color: TktColors.danger)),
                          ),
                          TextButton(onPressed: ctrl.loadMethods, child: Text(l10n.retry)),
                        ],
                      )
                    else if (methods == null)
                      const Padding(
                        padding: EdgeInsets.all(TktSpace.sm),
                        child: Center(child: CircularProgressIndicator()),
                      )
                    else if (methods.methods.isEmpty)
                      Text(l10n.paymentMethodsEmpty, style: theme.textTheme.bodyMedium)
                    else
                      RadioGroup<String>(
                        groupValue: state.paymentMethod,
                        onChanged: (v) {
                          if (v != null) ctrl.selectMethod(v);
                        },
                        child: Column(
                          children: [
                            for (final m in methods.methods)
                              RadioListTile<String>(
                                value: m.code,
                                contentPadding: EdgeInsets.zero,
                                title: Text(m.name),
                                subtitle: m.description == null ? null : Text(m.description!),
                              ),
                          ],
                        ),
                      ),
                    const SizedBox(height: TktSpace.xs),
                    _InfoNote(text: l10n.securePaymentNote, icon: Icons.lock_outline_rounded),
                  ],
                ),
              const SizedBox(height: TktSpace.md),
              Text(l10n.termsNote, style: theme.textTheme.bodySmall, textAlign: TextAlign.center),
            ],
          ),
        ),
        _BottomBar(
          child: TktPrimaryButton(
            label: state.orderNumber != null
                ? l10n.continuePayment
                : approval
                ? l10n.submitForApproval
                : (quote == null ? l10n.payNowShort : l10n.payNow(quote.total.format(lang))),
            icon: approval ? Icons.send_rounded : Icons.lock_rounded,
            loading: state.busy,
            onPressed: canSubmit || state.orderNumber != null ? _pay : null,
          ),
        ),
      ],
    );
  }
}

class _Section extends StatelessWidget {
  const _Section({required this.title, required this.children, this.onEdit});

  final String title;
  final List<Widget> children;
  final VoidCallback? onEdit;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(bottom: TktSpace.md),
    // A Material surface (not a decorated box) so list tiles inside keep their ink and selection effects.
    child: Material(
      color: TktColors.surface,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(TktRadius.lg),
        side: const BorderSide(color: TktColors.line),
      ),
      child: Padding(
        padding: const EdgeInsets.all(TktSpace.md),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Expanded(child: Text(title, style: Theme.of(context).textTheme.titleMedium)),
                if (onEdit != null) TextButton(onPressed: onEdit, child: Text(AppLocalizations.of(context).reviewEdit)),
              ],
            ),
            const SizedBox(height: TktSpace.xs),
            ...children,
          ],
        ),
      ),
    ),
  );
}

class _AmountRow extends StatelessWidget {
  const _AmountRow({required this.label, required this.amount, this.strong = false, this.color});

  final String label;
  final String amount;
  final bool strong;
  final Color? color;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final style = (strong ? theme.textTheme.titleMedium : theme.textTheme.bodyMedium)?.copyWith(
      color: color ?? (strong ? TktColors.text : TktColors.textSoft),
      fontWeight: strong ? FontWeight.w700 : null,
    );
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 3),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Expanded(child: Text(label, style: style)),
          const SizedBox(width: TktSpace.sm),
          Text(amount, style: style),
        ],
      ),
    );
  }
}

/* =================================================================== booking not available in the app */

class _CheckoutUnavailable extends StatelessWidget {
  const _CheckoutUnavailable({required this.event});

  final EventDetails event;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final url = event.shareUrl == null ? null : Uri.tryParse(event.shareUrl!);
    return EmptyState(
      icon: Icons.storefront_outlined,
      title: l10n.checkoutComingSoonTitle,
      message: l10n.checkoutComingSoonBody,
      action: url == null || url.scheme != 'https' && url.scheme != 'http'
          ? null
          : TktSecondaryButton(
              label: l10n.bookOnWebsite,
              icon: Icons.open_in_new_rounded,
              expand: false,
              onPressed: () => launchUrl(url, mode: LaunchMode.externalApplication),
            ),
    );
  }
}
