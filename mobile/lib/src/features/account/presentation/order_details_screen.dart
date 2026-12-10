import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/providers.dart';
import 'document_button.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/format/formatters.dart';
import '../../../core/router/app_router.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../../../ui/buttons.dart';
import '../../../ui/states.dart';
import '../../../ui/status_badge.dart';
import '../data/account_models.dart';
import 'account_providers.dart';
import 'tickets_screen.dart';

/// Read-only order detail. There are no pay, cancel, refund or edit actions in the app.
class OrderDetailsScreen extends ConsumerWidget {
  const OrderDetailsScreen({super.key, required this.orderNumber});

  final String orderNumber;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final state = ref.watch(orderDetailsProvider(orderNumber));
    return Scaffold(
      appBar: AppBar(title: Text(l10n.orderNumber(orderNumber))),
      body: switch (state) {
        AsyncData(:final value) => RefreshIndicator(onRefresh: () => ref.refresh(orderDetailsProvider(orderNumber).future), child: _OrderBody(order: value)),
        AsyncError(:final error) => ErrorState(error: error, onRetry: () => ref.invalidate(orderDetailsProvider(orderNumber))),
        _ => const RowListSkeleton(),
      },
    );
  }
}

class _OrderBody extends StatelessWidget {
  const _OrderBody({required this.order});

  final CustomerOrder order;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final lang = Localizations.localeOf(context).languageCode;
    String money(Money? m) => m?.format(lang) ?? '—';

    return ListView(padding: const EdgeInsets.all(TktSpace.page), children: [
      if (order.event != null) ...[
        Text(order.event!.name, style: theme.textTheme.headlineSmall),
        const SizedBox(height: TktSpace.xs),
        Text([if (order.event!.startsOn != null) Dates.day(order.event!.startsOn!, lang), order.event!.location].where((s) => s.isNotEmpty).join(' · '), style: theme.textTheme.bodyMedium),
        const SizedBox(height: TktSpace.md),
      ],
      Wrap(spacing: TktSpace.xs, runSpacing: TktSpace.xs, children: [
        StatusBadge.fromVariant(order.statusLabel, order.statusVariant),
        if (order.paymentLabel != order.statusLabel) StatusBadge.fromVariant(order.paymentLabel, order.paymentVariant),
      ]),
      if (order.placedAt != null) ...[
        const SizedBox(height: TktSpace.xs),
        Text(l10n.orderPlacedOn(Dates.dateTime(order.placedAt!, lang)), style: theme.textTheme.bodySmall),
      ],
      if (order.canPay) ...[
        const SizedBox(height: TktSpace.md),
        Card(
          margin: EdgeInsets.zero,
          color: TktColors.primary.withValues(alpha: 0.10),
          child: Padding(
            padding: const EdgeInsets.all(TktSpace.md),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(l10n.orderCanPayNote, style: theme.textTheme.bodyMedium?.copyWith(color: TktColors.text)),
              const SizedBox(height: TktSpace.sm),
              TktPrimaryButton(label: l10n.payNowShort, icon: Icons.lock_rounded, onPressed: () => context.push(Routes.pay(order.orderNumber), extra: const StartPayment())),
            ]),
          ),
        ),
      ],
      if (order.status == 'paid' || order.status == 'partially_refunded') ...[
        const SizedBox(height: TktSpace.md),
        DocumentButton(
          key: const Key('invoice-pdf'),
          label: l10n.downloadInvoice,
          fileName: 'invoice-${order.orderNumber}.pdf',
          load: (ref) => ref.read(accountRepositoryProvider).invoicePdf(order.orderNumber),
        ),
      ],
      if (order.paymentOverdue) ...[
        const SizedBox(height: TktSpace.md),
        Card(
          margin: EdgeInsets.zero,
          color: TktColors.warning.withValues(alpha: 0.12),
          child: Padding(
            padding: const EdgeInsets.all(TktSpace.md),
            child: Text('${l10n.orderPaymentOverdue} ${l10n.orderPayOnWebsite}', style: theme.textTheme.bodyMedium?.copyWith(color: TktColors.text)),
          ),
        ),
      ],
      const SizedBox(height: TktSpace.lg),
      Text(l10n.orderSummary, style: theme.textTheme.titleMedium),
      const SizedBox(height: TktSpace.sm),
      Card(
        margin: EdgeInsets.zero,
        child: Padding(
          padding: const EdgeInsets.all(TktSpace.md),
          child: Column(children: [
            for (final line in order.lines) _Row('${line.quantity} × ${line.ticketType}', money(line.lineTotal)),
            if (order.lines.isNotEmpty) const Divider(height: TktSpace.lg),
            if (order.subtotal != null) _Row(l10n.orderSubtotal, money(order.subtotal)),
            if (order.discount != null && order.discount!.amount > 0) _Row(order.promoCode == null ? l10n.orderDiscount : '${l10n.orderDiscount} (${order.promoCode})', '− ${money(order.discount)}'),
            for (final fee in order.fees) _Row(fee.name, money(fee.amount)),
            _Row(l10n.orderTotal, money(order.total), bold: true),
            if (order.paymentMethod != null) _Row(l10n.orderPaymentMethod, order.paymentMethod!),
          ]),
        ),
      ),
      if (order.tickets.isNotEmpty) ...[
        const SizedBox(height: TktSpace.lg),
        Text(l10n.myTickets, style: theme.textTheme.titleMedium),
        const SizedBox(height: TktSpace.sm),
        for (final t in order.tickets) ...[
          TicketCard(ticket: t, onTap: () => context.push(Routes.ticket(t.id))),
          const SizedBox(height: TktSpace.sm),
        ],
      ] else if (order.lines.any((l) => l.holderName != null)) ...[
        const SizedBox(height: TktSpace.lg),
        Text(l10n.orderAttendees, style: theme.textTheme.titleMedium),
        const SizedBox(height: TktSpace.sm),
        for (final l in order.lines.where((l) => l.holderName != null)) _Row(l.holderName!, l.ticketType),
      ],
    ]);
  }
}

class _Row extends StatelessWidget {
  const _Row(this.label, this.value, {this.bold = false});

  final String label;
  final String value;
  final bool bold;

  @override
  Widget build(BuildContext context) {
    final style = Theme.of(context).textTheme.bodyMedium?.copyWith(color: bold ? TktColors.text : null, fontWeight: bold ? FontWeight.w700 : null);
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 4),
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Expanded(child: Text(label, style: style)),
        const SizedBox(width: TktSpace.sm),
        Text(value, style: style),
      ]),
    );
  }
}
