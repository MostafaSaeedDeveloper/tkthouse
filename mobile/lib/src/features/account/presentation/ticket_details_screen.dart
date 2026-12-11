import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/providers.dart';
import 'document_button.dart';
import 'package:qr_flutter/qr_flutter.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/format/formatters.dart';
import '../../../core/router/app_router.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../../../demo/demo_notice.dart';
import '../../../ui/buttons.dart';
import '../../../ui/states.dart';
import '../../../ui/status_badge.dart';
import '../data/account_models.dart';
import 'account_providers.dart';
import 'tickets_screen.dart';

/// One digital ticket. The QR is drawn on-device (never via a third-party image service), and only when the server
/// says it is visible and sent a payload. There is deliberately no way to change the ticket holder here.
class TicketDetailsScreen extends ConsumerWidget {
  const TicketDetailsScreen({super.key, required this.ticketId});

  final String ticketId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final provider = ticketDetailsProvider(ticketId);
    return Scaffold(
      appBar: AppBar(title: Text(l10n.ticketType)),
      body: switch (ref.watch(provider)) {
        AsyncData(:final value) => RefreshIndicator(onRefresh: () => ref.refresh(provider.future), child: _TicketBody(ticket: value)),
        AsyncError(:final error) => ErrorState(error: error, onRetry: () => ref.invalidate(provider)),
        _ => const Center(child: CircularProgressIndicator()),
      },
    );
  }
}

class _TicketBody extends StatelessWidget {
  const _TicketBody({required this.ticket});

  final CustomerTicket ticket;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final lang = Localizations.localeOf(context).languageCode;
    final event = ticket.event;

    return ListView(padding: const EdgeInsets.all(TktSpace.page), children: [
      Center(
        child: ConstrainedBox(
          constraints: const BoxConstraints(maxWidth: 420),
          child: Card(
            margin: EdgeInsets.zero,
            child: Padding(
              padding: const EdgeInsets.all(TktSpace.lg),
              child: Column(children: [
                if (event != null) ...[
                  Text(event.name, style: theme.textTheme.titleLarge, textAlign: TextAlign.center),
                  const SizedBox(height: TktSpace.xs),
                  Text(
                    [if (event.startsOn != null) Dates.day(event.startsOn!, lang), if (event.startTime != null) event.startTime!, event.location].where((s) => s.isNotEmpty).join(' · '),
                    style: theme.textTheme.bodyMedium,
                    textAlign: TextAlign.center,
                  ),
                  const SizedBox(height: TktSpace.md),
                ],
                Wrap(alignment: WrapAlignment.center, spacing: TktSpace.xs, runSpacing: 4, children: [
                  StatusBadge(label: ticketStatusLabel(l10n, ticket.status), variant: ticketStatusVariant(ticket.status)),
                  if (ticket.isGiftedHolder) StatusBadge(label: l10n.ticketGiftedToYou, variant: BadgeVariant.accent, icon: Icons.card_giftcard_rounded),
                ]),
                const SizedBox(height: TktSpace.lg),
                TicketQrPanel(ticket: ticket),
                const DemoNotice(DemoNoticeKind.ticket),
                const SizedBox(height: TktSpace.lg),
                const Divider(),
                _Line(l10n.ticketType, ticket.ticketType),
                if (ticket.holderName != null) _Line(l10n.ticketHolder, ticket.holderName!),
                if (ticket.orderNumber != null) Padding(padding: const EdgeInsets.only(top: 6), child: Text(l10n.orderNumber(ticket.orderNumber!), style: theme.textTheme.bodySmall)),
              ]),
            ),
          ),
        ),
      ),
      if (ticket.status != TicketStatus.canceled && ticket.status != TicketStatus.refunded) ...[
        const SizedBox(height: TktSpace.md),
        DocumentButton(
          key: const Key('ticket-pdf'),
          label: l10n.downloadTicketPdf,
          fileName: 'ticket-${ticket.id}.pdf',
          load: (ref) => ref.read(accountRepositoryProvider).ticketPdf(ticket.id),
        ),
      ],
      if (ticket.isBuyer && ticket.orderNumber != null) ...[
        const SizedBox(height: TktSpace.md),
        TktSecondaryButton(label: l10n.ticketViewOrder, icon: Icons.receipt_long_outlined, onPressed: () => context.push(Routes.order(ticket.orderNumber!))),
      ],
    ]);
  }
}

/// QR area. Renders the code only for [TicketQr.canRender]; otherwise explains why it is hidden.
class TicketQrPanel extends StatelessWidget {
  const TicketQrPanel({super.key, required this.ticket});

  final CustomerTicket ticket;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final qr = ticket.qr;

    if (qr.canRender) {
      return Column(children: [
        Container(
          key: const Key('ticket-qr'),
          padding: const EdgeInsets.all(TktSpace.sm),
          decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(TktRadius.md)),
          child: QrImageView(data: qr.payload!, size: 220, backgroundColor: Colors.white, semanticsLabel: l10n.ticketShowAtEntrance),
        ),
        const SizedBox(height: TktSpace.sm),
        Text(l10n.ticketShowAtEntrance, style: theme.textTheme.bodyMedium, textAlign: TextAlign.center),
      ]);
    }

    final (icon, message) = switch ((ticket.status, qr.state)) {
      (TicketStatus.used, _) => (Icons.check_circle_outline_rounded, l10n.ticketQrHiddenUsed),
      (TicketStatus.canceled, _) => (Icons.block_rounded, l10n.ticketQrHiddenCanceled),
      (TicketStatus.refunded, _) => (Icons.undo_rounded, l10n.ticketQrHiddenRefunded),
      (_, QrState.locked || QrState.scheduled) => (Icons.lock_clock_outlined, l10n.ticketQrLocked),
      _ => (Icons.qr_code_2_rounded, l10n.ticketQrLocked),
    };
    return Container(
      key: const Key('ticket-qr-hidden'),
      width: 236,
      height: 236,
      padding: const EdgeInsets.all(TktSpace.md),
      decoration: BoxDecoration(color: TktColors.surfaceRaised, borderRadius: BorderRadius.circular(TktRadius.md), border: Border.all(color: TktColors.line)),
      child: Column(mainAxisAlignment: MainAxisAlignment.center, children: [
        Icon(icon, size: 48, color: TktColors.textMuted),
        const SizedBox(height: TktSpace.sm),
        Text(message, style: theme.textTheme.bodyMedium, textAlign: TextAlign.center),
      ]),
    );
  }
}

class _Line extends StatelessWidget {
  const _Line(this.label, this.value);

  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 6),
      child: Row(children: [
        Text(label, style: theme.textTheme.bodySmall),
        const Spacer(),
        Flexible(child: Text(value, style: theme.textTheme.bodyMedium?.copyWith(color: TktColors.text, fontWeight: FontWeight.w600), textAlign: TextAlign.end)),
      ]),
    );
  }
}
