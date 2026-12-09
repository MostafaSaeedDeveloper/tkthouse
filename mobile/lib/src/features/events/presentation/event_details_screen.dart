import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/format/formatters.dart';
import '../../../core/router/app_router.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../../../ui/buttons.dart';
import '../../../ui/states.dart';
import '../../../ui/status_badge.dart';
import '../../../ui/ticket_type_card.dart';
import '../../../ui/tkt_image.dart';
import '../data/event_models.dart';
import 'events_providers.dart';

class EventDetailsScreen extends ConsumerWidget {
  const EventDetailsScreen({super.key, required this.slug});

  final String slug;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final details = ref.watch(eventDetailsProvider(slug));

    return details.when(
      loading: () => Scaffold(appBar: AppBar(), body: const SingleChildScrollView(padding: EdgeInsets.all(TktSpace.page), child: EventListSkeleton(count: 1))),
      error: (e, _) => Scaffold(appBar: AppBar(), body: ErrorState(error: e, onRetry: () => ref.invalidate(eventDetailsProvider(slug)))),
      data: (event) => _EventDetailsView(event: event, onRefresh: () => ref.refresh(eventDetailsProvider(slug).future)),
    );
  }
}

class _EventDetailsView extends StatelessWidget {
  const _EventDetailsView({required this.event, required this.onRefresh});

  final EventDetails event;
  final Future<void> Function() onRefresh;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final lang = Localizations.localeOf(context).languageCode;
    final s = event.summary;
    final heroHeight = (MediaQuery.sizeOf(context).width * 1.0).clamp(280.0, 520.0);

    return Scaffold(
      body: RefreshIndicator(
        onRefresh: onRefresh,
        child: CustomScrollView(slivers: [
          SliverAppBar(
            pinned: true,
            expandedHeight: heroHeight,
            backgroundColor: TktColors.background,
            flexibleSpace: FlexibleSpaceBar(
              background: Stack(fit: StackFit.expand, children: [
                TktImage(url: s.bannerImageUrl ?? s.coverImageUrl),
                const DecoratedBox(
                  decoration: BoxDecoration(
                    gradient: LinearGradient(
                      begin: Alignment.topCenter,
                      end: Alignment.bottomCenter,
                      colors: [Color(0x66000000), Color(0x00000000), TktColors.background],
                      stops: [0, 0.45, 1],
                    ),
                  ),
                ),
              ]),
            ),
          ),
          SliverPadding(
            padding: const EdgeInsets.fromLTRB(TktSpace.page, 0, TktSpace.page, TktSpace.md),
            sliver: SliverList.list(children: [
              Wrap(spacing: TktSpace.xs, children: [
                if (s.hasEnded) StatusBadge(label: l10n.ended),
                if (!s.hasEnded && s.isSoldOut) StatusBadge(label: l10n.soldOut, variant: BadgeVariant.danger),
                if (!s.hasEnded && !s.isSoldOut && s.isBookable) StatusBadge(label: l10n.onSale, variant: BadgeVariant.success),
              ]),
              const SizedBox(height: TktSpace.sm),
              Text(s.name, style: theme.textTheme.headlineMedium),
              const SizedBox(height: TktSpace.md),
              _InfoRow(icon: Icons.calendar_today_rounded, text: [
                if (s.startsOn != null) Dates.day(s.startsOn!, lang),
                if (s.startTime != null) s.startTime!,
              ].join(' · ')),
              if (s.location.isNotEmpty) _InfoRow(icon: Icons.place_outlined, text: s.location),
              if (event.requiresApproval) ...[
                const SizedBox(height: TktSpace.sm),
                _Note(text: l10n.eventApprovalNote),
              ],
              _Section(title: l10n.eventTickets, children: [
                for (final t in event.ticketTypes) Padding(padding: const EdgeInsets.only(bottom: TktSpace.sm), child: TicketTypeCard(ticket: t)),
                if (event.hasFees) Text(l10n.eventFees, style: theme.textTheme.bodySmall),
              ]),
              if (event.descriptionText != null) _Section(title: l10n.eventAbout, children: [Text(event.descriptionText!, style: theme.textTheme.bodyLarge)]),
              if (event.lineup.isNotEmpty) _Section(title: l10n.eventLineup, children: [_Lineup(artists: event.lineup)]),
              if (event.houseRules.isNotEmpty)
                _Section(title: l10n.eventHouseRules, children: [
                  for (final rule in event.houseRules)
                    Padding(
                      padding: const EdgeInsets.only(bottom: TktSpace.xs),
                      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                        const Padding(padding: EdgeInsets.only(top: 7), child: Icon(Icons.circle, size: 6, color: TktColors.primary)),
                        const SizedBox(width: TktSpace.sm),
                        Expanded(child: Text(rule, style: theme.textTheme.bodyMedium)),
                      ]),
                    ),
                ]),
              const SizedBox(height: 96),
            ]),
          ),
        ]),
      ),
      bottomNavigationBar: SafeArea(
        child: Container(
          padding: const EdgeInsets.fromLTRB(TktSpace.page, TktSpace.sm, TktSpace.page, TktSpace.sm),
          decoration: const BoxDecoration(color: TktColors.surface, border: Border(top: BorderSide(color: TktColors.line))),
          child: TktPrimaryButton(
            label: s.isBookable ? l10n.bookTickets : l10n.bookingClosed,
            icon: s.isBookable ? Icons.confirmation_number_outlined : null,
            onPressed: s.isBookable ? () => context.push(Routes.checkout(s.slug)) : null,
          ),
        ),
      ),
    );
  }
}

class _InfoRow extends StatelessWidget {
  const _InfoRow({required this.icon, required this.text});

  final IconData icon;
  final String text;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(bottom: TktSpace.xs),
        child: Row(children: [
          Icon(icon, size: 18, color: TktColors.primary),
          const SizedBox(width: TktSpace.sm),
          Expanded(child: Text(text, style: Theme.of(context).textTheme.bodyLarge?.copyWith(color: TktColors.text))),
        ]),
      );
}

class _Note extends StatelessWidget {
  const _Note({required this.text});

  final String text;

  @override
  Widget build(BuildContext context) => Container(
        padding: const EdgeInsets.all(TktSpace.sm),
        decoration: BoxDecoration(color: TktColors.surfaceRaised, borderRadius: BorderRadius.circular(TktRadius.md)),
        child: Row(children: [
          const Icon(Icons.info_outline_rounded, size: 18, color: TktColors.info),
          const SizedBox(width: TktSpace.sm),
          Expanded(child: Text(text, style: Theme.of(context).textTheme.bodySmall?.copyWith(color: TktColors.textSoft))),
        ]),
      );
}

class _Section extends StatelessWidget {
  const _Section({required this.title, required this.children});

  final String title;
  final List<Widget> children;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(top: TktSpace.xl),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(title, style: Theme.of(context).textTheme.titleLarge),
          const SizedBox(height: TktSpace.sm),
          ...children,
        ]),
      );
}

class _Lineup extends StatelessWidget {
  const _Lineup({required this.artists});

  final List<LineupArtist> artists;

  @override
  Widget build(BuildContext context) => SizedBox(
        height: 132,
        child: ListView.separated(
          scrollDirection: Axis.horizontal,
          itemCount: artists.length,
          separatorBuilder: (_, _) => const SizedBox(width: TktSpace.md),
          itemBuilder: (context, i) => SizedBox(
            width: 88,
            child: Column(children: [
              ClipOval(child: SizedBox.square(dimension: 80, child: TktImage(url: artists[i].imageUrl))),
              const SizedBox(height: TktSpace.xs),
              Text(artists[i].name, maxLines: 2, textAlign: TextAlign.center, overflow: TextOverflow.ellipsis, style: Theme.of(context).textTheme.labelMedium),
            ]),
          ),
        ),
      );
}
