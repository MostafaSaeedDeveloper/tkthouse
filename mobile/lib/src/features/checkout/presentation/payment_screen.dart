import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/format/formatters.dart';
import '../../../core/network/api_exception.dart';
import '../../../core/router/app_router.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../../../ui/buttons.dart';
import '../../../ui/sheets.dart';
import '../../../ui/states.dart';
import '../../account/presentation/account_providers.dart';
import '../../../demo/demo_notice.dart';
import '../application/payment_controller.dart';
import '../data/checkout_models.dart';

/// Payment and confirmation for one order. What it shows is always the server's verified state.
class PaymentScreen extends ConsumerStatefulWidget {
  const PaymentScreen({super.key, required this.orderNumber, this.start = false});

  final String orderNumber;

  /// Open the hosted payment page straight away (coming from "Pay now").
  final bool start;

  @override
  ConsumerState<PaymentScreen> createState() => _PaymentScreenState();
}

class _PaymentScreenState extends ConsumerState<PaymentScreen> {
  late final AppLifecycleListener _lifecycle;

  @override
  void initState() {
    super.initState();
    // Coming back from the payment page (or from another app) triggers a server check — never a local conclusion.
    _lifecycle = AppLifecycleListener(onResume: () => ref.read(paymentControllerProvider(widget.orderNumber).notifier).onResumed());
    WidgetsBinding.instance.addPostFrameCallback((_) {
      final ctrl = ref.read(paymentControllerProvider(widget.orderNumber).notifier);
      widget.start ? ctrl.pay() : ctrl.check();
    });
  }

  @override
  void dispose() {
    _lifecycle.dispose();
    super.dispose();
  }

  Future<void> _chooseMethod() async {
    final l10n = AppLocalizations.of(context);
    final ctrl = ref.read(paymentControllerProvider(widget.orderNumber).notifier);
    await ctrl.loadMethods();
    if (!mounted) return;
    final methods = ref.read(paymentControllerProvider(widget.orderNumber)).methods ?? const [];
    final picked = await showTktSheet<PaymentMethodOption>(
      context: context,
      title: l10n.paymentMethodTitle,
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          if (methods.isEmpty) Padding(padding: const EdgeInsets.all(TktSpace.md), child: Text(l10n.paymentMethodsEmpty)),
          for (final m in methods)
            ListTile(title: Text(m.name), subtitle: m.description == null ? null : Text(m.description!), onTap: () => Navigator.of(context).pop(m)),
        ],
      ),
    );
    if (picked != null) await ctrl.pay(method: picked.code);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final state = ref.watch(paymentControllerProvider(widget.orderNumber));
    final ctrl = ref.read(paymentControllerProvider(widget.orderNumber).notifier);

    final body = switch (state.phase) {
      PaymentPhase.opening => _Progress(text: l10n.paymentOpening),
      PaymentPhase.checking => _Progress(text: l10n.paymentChecking),
      PaymentPhase.inBrowser => _Panel(
        icon: Icons.open_in_browser_rounded,
        title: l10n.paymentTitle,
        body: l10n.paymentInBrowser,
        actions: [
          TktPrimaryButton(label: l10n.paymentCheckNow, onPressed: ctrl.check),
          TktSecondaryButton(label: l10n.paymentReopen, onPressed: () => ctrl.pay()),
        ],
      ),
      PaymentPhase.result => _result(context, state),
    };

    return Scaffold(
      appBar: AppBar(
        title: Text(l10n.paymentTitle),
        leading: IconButton(
          tooltip: MaterialLocalizations.of(context).closeButtonTooltip,
          icon: const Icon(Icons.close_rounded),
          onPressed: () => context.canPop() ? context.pop() : context.go(Routes.home),
        ),
      ),
      body: SafeArea(child: body),
    );
  }

  Widget _result(BuildContext context, PaymentFlowState state) {
    final l10n = AppLocalizations.of(context);
    final ctrl = ref.read(paymentControllerProvider(widget.orderNumber).notifier);
    final status = state.status;
    final lang = Localizations.localeOf(context).languageCode;

    if (status == null) {
      return _Panel(
        icon: Icons.error_outline_rounded,
        title: state.error is ApiException && (state.error as ApiException).message == 'browser'
            ? l10n.browserFailed
            : errorMessage(context, state.error ?? Object()),
        body: '',
        actions: [TktPrimaryButton(label: l10n.retry, onPressed: ctrl.check)],
      );
    }

    final viewOrder = TktSecondaryButton(label: l10n.viewOrder, onPressed: () => context.go(Routes.order(widget.orderNumber)));

    return switch (status.state) {
      PaymentState.paid => _Confirmation(orderNumber: widget.orderNumber, ticketsReady: status.ticketsReady),
      PaymentState.pending => _Panel(
        icon: Icons.hourglass_top_rounded,
        title: l10n.paymentPendingTitle,
        body: state.slowPending ? l10n.paymentPendingSlow : l10n.paymentPendingBody,
        busy: !state.slowPending,
        actions: [
          TktPrimaryButton(label: l10n.paymentCheckNow, onPressed: ctrl.check),
          viewOrder,
        ],
      ),
      PaymentState.failed => _Panel(
        icon: Icons.credit_card_off_rounded,
        tone: TktColors.danger,
        title: l10n.paymentFailedTitle,
        body: l10n.paymentFailedBody,
        actions: [
          if (status.canPay) TktPrimaryButton(label: l10n.retry, onPressed: () => ctrl.pay()),
          if (status.canPay) TktSecondaryButton(label: l10n.payWithAnotherMethod, onPressed: _chooseMethod),
          viewOrder,
        ],
      ),
      PaymentState.unpaid => _Panel(
        icon: Icons.shopping_bag_outlined,
        title: l10n.paymentUnpaidTitle,
        body: status.deadline != null ? l10n.paymentUnpaidBody(Dates.dateTime(status.deadline!, lang)) : l10n.paymentUnpaidBodyNoDeadline,
        actions: [
          if (status.canPay) TktPrimaryButton(label: l10n.payNowShort, icon: Icons.lock_rounded, onPressed: () => ctrl.pay()),
          if (status.canPay) TktSecondaryButton(label: l10n.payWithAnotherMethod, onPressed: _chooseMethod),
          viewOrder,
        ],
      ),
      PaymentState.closed => _Panel(
        icon: Icons.block_rounded,
        title: l10n.paymentClosedTitle,
        body: l10n.paymentClosedBody,
        actions: [
          TktPrimaryButton(label: l10n.bookAgain, onPressed: () => context.go(Routes.events)),
          viewOrder,
        ],
      ),
      PaymentState.review => _Panel(
        icon: Icons.mark_email_read_outlined,
        tone: TktColors.info,
        title: l10n.paymentReviewTitle,
        body: l10n.paymentReviewBody,
        actions: [TktPrimaryButton(label: l10n.viewOrder, onPressed: () => context.go(Routes.order(widget.orderNumber)))],
      ),
      PaymentState.other => _Panel(
        icon: Icons.receipt_long_outlined,
        title: l10n.orderNumber(widget.orderNumber),
        body: l10n.paymentOtherBody,
        actions: [viewOrder],
      ),
    };
  }
}

class _Progress extends StatelessWidget {
  const _Progress({required this.text});

  final String text;

  @override
  Widget build(BuildContext context) => Center(
    child: Semantics(
      liveRegion: true,
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          const CircularProgressIndicator(),
          const SizedBox(height: TktSpace.md),
          Text(text, style: Theme.of(context).textTheme.bodyLarge, textAlign: TextAlign.center),
        ],
      ),
    ),
  );
}

class _Panel extends StatelessWidget {
  const _Panel({required this.icon, required this.title, required this.body, required this.actions, this.tone = TktColors.primary, this.busy = false});

  final IconData icon;
  final String title;
  final String body;
  final List<Widget> actions;
  final Color tone;
  final bool busy;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Center(
      child: SingleChildScrollView(
        padding: const EdgeInsets.all(TktSpace.page),
        child: Semantics(
          liveRegion: true,
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Container(
                width: 80,
                height: 80,
                decoration: BoxDecoration(color: tone.withValues(alpha: 0.14), shape: BoxShape.circle),
                child: busy
                    ? Padding(
                        padding: const EdgeInsets.all(24),
                        child: CircularProgressIndicator(color: tone, strokeWidth: 3),
                      )
                    : Icon(icon, color: tone, size: 38),
              ),
              const SizedBox(height: TktSpace.lg),
              Text(title, style: theme.textTheme.headlineSmall, textAlign: TextAlign.center),
              if (body.isNotEmpty) ...[const SizedBox(height: TktSpace.xs), Text(body, style: theme.textTheme.bodyMedium, textAlign: TextAlign.center)],
              const SizedBox(height: TktSpace.xl),
              for (final a in actions)
                Padding(
                  padding: const EdgeInsets.only(bottom: TktSpace.sm),
                  child: a,
                ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Step 6 — shown only after the server confirmed the payment.
class _Confirmation extends ConsumerWidget {
  const _Confirmation({required this.orderNumber, required this.ticketsReady});

  final String orderNumber;
  final bool ticketsReady;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final lang = Localizations.localeOf(context).languageCode;
    final order = ref.watch(orderDetailsProvider(orderNumber)).asData?.value;

    return Center(
      child: SingleChildScrollView(
        padding: const EdgeInsets.all(TktSpace.page),
        child: Semantics(
          liveRegion: true,
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Container(
                width: 88,
                height: 88,
                decoration: BoxDecoration(color: TktColors.success.withValues(alpha: 0.15), shape: BoxShape.circle),
                child: const Icon(Icons.check_rounded, color: TktColors.success, size: 48),
              ),
              const SizedBox(height: TktSpace.lg),
              Text(l10n.confirmationTitle, style: theme.textTheme.headlineMedium, textAlign: TextAlign.center),
              const SizedBox(height: TktSpace.xs),
              Text(ticketsReady ? l10n.confirmationBody : l10n.confirmationTicketsPending, style: theme.textTheme.bodyMedium, textAlign: TextAlign.center),
              const DemoNotice(DemoNoticeKind.payment),
              const SizedBox(height: TktSpace.lg),
              Container(
                width: double.infinity,
                padding: const EdgeInsets.all(TktSpace.md),
                decoration: BoxDecoration(
                  color: TktColors.surface,
                  borderRadius: BorderRadius.circular(TktRadius.lg),
                  border: Border.all(color: TktColors.line),
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(l10n.orderNumber(orderNumber), style: theme.textTheme.titleMedium),
                    if (order != null) ...[
                      const SizedBox(height: TktSpace.xxs),
                      Text(order.statusLabel, style: theme.textTheme.bodySmall?.copyWith(color: TktColors.success)),
                      if (order.event != null) ...[
                        const SizedBox(height: TktSpace.sm),
                        Text(order.event!.name, style: theme.textTheme.bodyLarge?.copyWith(color: TktColors.text)),
                        if (order.event!.startsOn != null) Text(Dates.day(order.event!.startsOn!, lang), style: theme.textTheme.bodySmall),
                      ],
                      if (order.tickets.isNotEmpty) ...[
                        const SizedBox(height: TktSpace.sm),
                        Text(l10n.ticketsCount(order.tickets.length), style: theme.textTheme.bodyMedium),
                      ],
                      if (order.total != null) ...[
                        const SizedBox(height: TktSpace.xs),
                        Text('${l10n.orderTotal}: ${order.total!.format(lang)}', style: theme.textTheme.bodyMedium),
                      ],
                    ],
                  ],
                ),
              ),
              const SizedBox(height: TktSpace.xl),
              TktPrimaryButton(label: l10n.viewMyTickets, icon: Icons.confirmation_number_outlined, onPressed: () => context.go(Routes.tickets)),
              const SizedBox(height: TktSpace.sm),
              TktSecondaryButton(label: l10n.viewOrder, onPressed: () => context.go(Routes.order(orderNumber))),
            ],
          ),
        ),
      ),
    );
  }
}
