import 'package:material_ui/material_ui.dart';

import '../../l10n/generated/app_localizations.dart';
import '../core/format/formatters.dart';
import '../core/theme/tkt_tokens.dart';
import '../features/events/data/event_models.dart';
import 'price_text.dart';
import 'status_badge.dart';

/// One ticket type with its server price and availability. Read-only in Phase 1 (no selection / cart).
class TicketTypeCard extends StatelessWidget {
  const TicketTypeCard({super.key, required this.ticket});

  final TicketType ticket;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final lang = Localizations.localeOf(context).languageCode;
    final dimmed = !ticket.isAvailable;

    return AnimatedOpacity(
      opacity: dimmed ? 0.55 : 1,
      duration: TktDurations.normal,
      child: Container(
        padding: const EdgeInsets.all(TktSpace.md),
        decoration: BoxDecoration(
          color: TktColors.surface,
          borderRadius: BorderRadius.circular(TktRadius.lg),
          border: Border.all(color: ticket.isDiscounted && !dimmed ? TktColors.primary.withValues(alpha: 0.5) : TktColors.line),
        ),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Wrap(spacing: TktSpace.xs, runSpacing: TktSpace.xxs, crossAxisAlignment: WrapCrossAlignment.center, children: [
                Text(ticket.name, style: theme.textTheme.titleMedium),
                if (ticket.discountLabel != null && !dimmed) StatusBadge(label: ticket.discountLabel!, variant: BadgeVariant.accent),
              ]),
              if (ticket.description != null && ticket.description!.trim().isNotEmpty) ...[
                const SizedBox(height: TktSpace.xxs),
                Text(ticket.description!, style: theme.textTheme.bodySmall, maxLines: 3, overflow: TextOverflow.ellipsis),
              ],
              const SizedBox(height: TktSpace.xs),
              Text(
                ticket.isCouple ? l10n.ticketCouple : l10n.ticketMaxPerOrder(ticket.maxQuantity),
                style: theme.textTheme.bodySmall,
              ),
              if (ticket.isDiscounted && ticket.discountEndsAt != null && !dimmed)
                Text(l10n.ticketOfferEnds(Dates.dateTime(ticket.discountEndsAt!, lang)), style: theme.textTheme.bodySmall?.copyWith(color: TktColors.primary)),
            ]),
          ),
          const SizedBox(width: TktSpace.sm),
          Column(crossAxisAlignment: CrossAxisAlignment.end, children: [
            if (ticket.currentPrice != null) PriceText(price: ticket.currentPrice!, original: ticket.price, freeLabel: l10n.free),
            const SizedBox(height: TktSpace.xs),
            ticket.isSoldOut
                ? StatusBadge(label: l10n.soldOut, variant: BadgeVariant.danger)
                : ticket.isAvailable
                    ? StatusBadge(label: l10n.ticketsAvailable, variant: BadgeVariant.success)
                    : StatusBadge(label: l10n.bookingClosed),
          ]),
        ]),
      ),
    );
  }
}
