import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/format/formatters.dart';
import '../../../core/router/app_router.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../../../ui/states.dart';
import '../../../ui/status_badge.dart';
import '../../../ui/tkt_image.dart';
import '../../auth/application/auth_controller.dart';
import '../data/account_models.dart';
import '../data/account_repository.dart';
import 'account_providers.dart';
import 'signed_out_prompt.dart';

class TicketsScreen extends ConsumerWidget {
  const TicketsScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final signedIn = ref.watch(authControllerProvider) is AuthSignedIn;
    if (!signedIn) {
      return Scaffold(
        appBar: AppBar(title: Text(l10n.myTickets)),
        body: const SignedOutPrompt(icon: Icons.confirmation_number_outlined, from: Routes.tickets),
      );
    }
    return DefaultTabController(
      length: 2,
      child: Scaffold(
        appBar: AppBar(
          title: Text(l10n.myTickets),
          bottom: TabBar(tabs: [Tab(text: l10n.ticketsUpcoming), Tab(text: l10n.ticketsPast)]),
        ),
        body: const TabBarView(children: [_TicketList(when: TicketsWhen.upcoming), _TicketList(when: TicketsWhen.past)]),
      ),
    );
  }
}

class _TicketList extends ConsumerWidget {
  const _TicketList({required this.when});

  final TicketsWhen when;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final provider = ticketsProvider(when);
    return switch (ref.watch(provider)) {
      AsyncData(:final value) when value.isEmpty => EmptyState(icon: Icons.confirmation_number_outlined, title: l10n.ticketsEmptyTitle, message: l10n.ticketsEmptyBody),
      AsyncData(:final value) => RefreshIndicator(
          onRefresh: () => ref.refresh(provider.future),
          child: ListView.separated(
            padding: const EdgeInsets.all(TktSpace.page),
            itemCount: value.length,
            separatorBuilder: (_, _) => const SizedBox(height: TktSpace.sm),
            itemBuilder: (context, i) => TicketCard(ticket: value[i], onTap: () => context.push(Routes.ticket(value[i].id))),
          ),
        ),
      AsyncError(:final error) => ErrorState(error: error, onRetry: () => ref.invalidate(provider)),
      _ => const RowListSkeleton(),
    };
  }
}

String ticketStatusLabel(AppLocalizations l10n, TicketStatus s) => switch (s) {
      TicketStatus.valid => l10n.ticketStatusValid,
      TicketStatus.used => l10n.ticketStatusUsed,
      TicketStatus.canceled => l10n.ticketStatusCanceled,
      TicketStatus.refunded => l10n.ticketStatusRefunded,
      TicketStatus.eventEnded => l10n.ticketStatusEventEnded,
    };

BadgeVariant ticketStatusVariant(TicketStatus s) => switch (s) {
      TicketStatus.valid => BadgeVariant.success,
      TicketStatus.used => BadgeVariant.neutral,
      TicketStatus.eventEnded => BadgeVariant.neutral,
      TicketStatus.canceled || TicketStatus.refunded => BadgeVariant.danger,
    };

/// A ticket row: event, ticket type, holder and status. Never shows the QR or ticket number.
class TicketCard extends StatelessWidget {
  const TicketCard({super.key, required this.ticket, this.onTap});

  final CustomerTicket ticket;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final lang = Localizations.localeOf(context).languageCode;
    final event = ticket.event;

    return Card(
      margin: EdgeInsets.zero,
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: onTap,
        child: IntrinsicHeight(
          child: Row(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            SizedBox(width: 88, child: TktImage(url: event?.coverImageUrl)),
            Expanded(
              child: Padding(
                padding: const EdgeInsets.all(TktSpace.sm),
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text(event?.name ?? ticket.ticketType, style: theme.textTheme.titleSmall?.copyWith(color: TktColors.text), maxLines: 2, overflow: TextOverflow.ellipsis),
                  if (event?.startsOn != null) Text(Dates.day(event!.startsOn!, lang), style: theme.textTheme.bodySmall),
                  const SizedBox(height: 2),
                  Text(ticket.ticketType, style: theme.textTheme.bodySmall?.copyWith(color: TktColors.primary, fontWeight: FontWeight.w600)),
                  if (ticket.holderName != null) Text('${l10n.ticketHolder}: ${ticket.holderName}', style: theme.textTheme.bodySmall, maxLines: 1, overflow: TextOverflow.ellipsis),
                  const SizedBox(height: TktSpace.xs),
                  Wrap(spacing: TktSpace.xs, runSpacing: 4, children: [
                    StatusBadge(label: ticketStatusLabel(l10n, ticket.status), variant: ticketStatusVariant(ticket.status)),
                    if (ticket.isGiftedHolder) StatusBadge(label: l10n.ticketGiftedToYou, variant: BadgeVariant.accent, icon: Icons.card_giftcard_rounded),
                  ]),
                ]),
              ),
            ),
            const Padding(padding: EdgeInsetsDirectional.only(end: TktSpace.xs), child: Icon(Icons.chevron_right_rounded, color: TktColors.textMuted)),
          ]),
        ),
      ),
    );
  }
}
