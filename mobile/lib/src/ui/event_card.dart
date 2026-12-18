import 'package:material_ui/material_ui.dart';

import '../../l10n/generated/app_localizations.dart';
import '../core/format/formatters.dart';
import '../core/theme/tkt_tokens.dart';
import '../features/events/data/event_models.dart';
import 'price_text.dart';
import 'status_badge.dart';
import 'tkt_image.dart';

enum EventCardSize { hero, regular }

/// Event card with strong photography, date chip, venue and "from" price (server value).
class EventCard extends StatelessWidget {
  const EventCard({super.key, required this.event, this.onTap, this.size = EventCardSize.regular});

  final EventSummary event;
  final VoidCallback? onTap;
  final EventCardSize size;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final lang = Localizations.localeOf(context).languageCode;
    final hero = size == EventCardSize.hero;

    return Semantics(
      button: onTap != null,
      label: event.name,
      child: Material(
        color: TktColors.surface,
        borderRadius: BorderRadius.circular(TktRadius.lg),
        clipBehavior: Clip.antiAlias,
        child: InkWell(
          onTap: onTap,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              _CardMedia(
                hero: hero,
                child: Stack(fit: StackFit.expand, children: [
                  TktImage(url: event.coverImageUrl ?? event.bannerImageUrl),
                  const DecoratedBox(
                    decoration: BoxDecoration(
                      gradient: LinearGradient(
                        begin: Alignment.topCenter,
                        end: Alignment.bottomCenter,
                        colors: [Color(0x00000000), Color(0x00000000), Color(0xCC000000)],
                        stops: [0, 0.55, 1],
                      ),
                    ),
                  ),
                  if (event.startsOn != null)
                    PositionedDirectional(top: TktSpace.sm, start: TktSpace.sm, child: _DateChip(date: event.startsOn!, lang: lang)),
                  PositionedDirectional(
                    top: TktSpace.sm,
                    end: TktSpace.sm,
                    child: event.hasEnded
                        ? StatusBadge(label: l10n.ended)
                        : event.isSoldOut
                            ? StatusBadge(label: l10n.soldOut, variant: BadgeVariant.danger)
                            : const SizedBox.shrink(),
                  ),
                  if (hero)
                    PositionedDirectional(
                      start: TktSpace.md,
                      end: TktSpace.md,
                      bottom: TktSpace.md,
                      child: _Info(event: event, large: true),
                    ),
                ]),
              ),
              if (!hero) Padding(padding: const EdgeInsets.all(TktSpace.md), child: _Info(event: event, large: false)),
            ],
          ),
        ),
      ),
    );
  }
}

class _Info extends StatelessWidget {
  const _Info({required this.event, required this.large});

  final EventSummary event;
  final bool large;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final l10n = AppLocalizations.of(context);
    final lang = Localizations.localeOf(context).languageCode;

    return Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisSize: MainAxisSize.min, children: [
      Text(
        event.name,
        maxLines: 2,
        overflow: TextOverflow.ellipsis,
        style: (large ? theme.textTheme.headlineSmall : theme.textTheme.titleLarge)?.copyWith(color: TktColors.text),
      ),
      const SizedBox(height: TktSpace.xxs),
      Row(children: [
        const Icon(Icons.place_outlined, size: 16, color: TktColors.textMuted),
        const SizedBox(width: 4),
        Expanded(
          child: Text(
            [event.location, if (event.startsOn != null) Dates.day(event.startsOn!, lang)].where((s) => s.isNotEmpty).join(' · '),
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: theme.textTheme.bodySmall?.copyWith(color: large ? TktColors.textSoft : TktColors.textMuted),
          ),
        ),
      ]),
      if (event.priceFrom != null && !event.hasEnded) ...[
        const SizedBox(height: TktSpace.xs),
        Text(
          l10n.priceFrom(event.priceFrom!.isFree ? l10n.free : event.priceFrom!.format(lang)),
          style: theme.textTheme.labelLarge?.copyWith(color: TktColors.primary),
        ),
      ],
    ]);
  }
}

class _DateChip extends StatelessWidget {
  const _DateChip({required this.date, required this.lang});

  final DateTime date;
  final String lang;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Container(
      width: 52,
      padding: const EdgeInsets.symmetric(vertical: 6),
      decoration: BoxDecoration(color: TktColors.primary, borderRadius: BorderRadius.circular(TktRadius.md)),
      child: Column(mainAxisSize: MainAxisSize.min, children: [
        Text(Dates.dayNumber(date), style: theme.textTheme.titleLarge?.copyWith(color: TktColors.onPrimary, height: 1, fontWeight: FontWeight.w800)),
        Text(Dates.monthShort(date, lang), style: theme.textTheme.labelSmall?.copyWith(color: TktColors.onPrimary, height: 1.2)),
      ]),
    );
  }
}

/// Price row shown inside an event card in compact lists.
class EventPriceFrom extends StatelessWidget {
  const EventPriceFrom({super.key, required this.price});

  final Money price;

  @override
  Widget build(BuildContext context) => PriceText(price: price);
}

/// Hero cards fill the fixed-height carousel slot; regular cards keep a 16:10 image above their text.
class _CardMedia extends StatelessWidget {
  const _CardMedia({required this.hero, required this.child});

  final bool hero;
  final Widget child;

  @override
  Widget build(BuildContext context) => hero ? Expanded(child: child) : AspectRatio(aspectRatio: 16 / 10, child: child);
}
