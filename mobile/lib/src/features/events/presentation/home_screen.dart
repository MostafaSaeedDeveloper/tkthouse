import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/router/app_router.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../../../ui/event_card.dart';
import '../../../ui/states.dart';
import '../../../ui/tkt_logo.dart';
import '../../checkout/presentation/pending_payment_banner.dart';
import 'events_providers.dart';

class HomeScreen extends ConsumerWidget {
  const HomeScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final featured = ref.watch(featuredEventsProvider);
    final upcoming = ref.watch(homeUpcomingProvider);

    Future<void> refresh() async {
      ref.invalidate(featuredEventsProvider);
      ref.invalidate(homeUpcomingProvider);
      await Future.wait([ref.read(featuredEventsProvider.future), ref.read(homeUpcomingProvider.future)].map((f) => f.catchError((_) => const <Never>[])));
    }

    return Scaffold(
      body: RefreshIndicator(
        onRefresh: refresh,
        child: CustomScrollView(slivers: [
          SliverAppBar(
            floating: true,
            snap: true,
            title: const TktLogo(height: 26),
            actions: [
              IconButton(
                tooltip: l10n.notifications,
                icon: const Icon(Icons.notifications_none_rounded),
                onPressed: () => context.push(Routes.notifications),
              ),
            ],
          ),
          SliverPadding(
            padding: const EdgeInsets.fromLTRB(TktSpace.page, TktSpace.xs, TktSpace.page, TktSpace.md),
            sliver: SliverToBoxAdapter(child: Text(l10n.homeGreeting, style: theme.textTheme.headlineMedium)),
          ),
          const SliverToBoxAdapter(child: PendingPaymentBanner()),
          SliverToBoxAdapter(
            child: featured.when(
              loading: () => const Padding(
                padding: EdgeInsets.symmetric(horizontal: TktSpace.page),
                child: SizedBox(height: 360, child: SkeletonBox(radius: TktRadius.lg)),
              ),
              error: (e, _) => Padding(
                padding: const EdgeInsets.symmetric(horizontal: TktSpace.page),
                child: ErrorState(error: e, onRetry: () => ref.invalidate(featuredEventsProvider)),
              ),
              data: (events) => events.isEmpty
                  ? EmptyState(icon: Icons.nightlife_rounded, title: l10n.eventsEmptyTitle, message: l10n.eventsEmptyBody)
                  : _FeaturedCarousel(events: events),
            ),
          ),
          SliverPadding(
            padding: const EdgeInsets.fromLTRB(TktSpace.page, TktSpace.xl, TktSpace.page, TktSpace.sm),
            sliver: SliverToBoxAdapter(
              child: Row(children: [
                Expanded(child: Text(l10n.homeUpcoming, style: theme.textTheme.titleLarge)),
                TextButton(onPressed: () => context.go(Routes.events), child: Text(l10n.seeAll)),
              ]),
            ),
          ),
          SliverPadding(
            padding: const EdgeInsets.fromLTRB(TktSpace.page, 0, TktSpace.page, TktSpace.xl),
            sliver: upcoming.when(
              loading: () => const SliverToBoxAdapter(child: EventListSkeleton(count: 2)),
              error: (e, _) => SliverToBoxAdapter(child: ErrorState(error: e, onRetry: () => ref.invalidate(homeUpcomingProvider))),
              data: (events) => SliverList.separated(
                itemCount: events.length,
                separatorBuilder: (_, _) => const SizedBox(height: TktSpace.md),
                itemBuilder: (context, i) => EventCard(event: events[i], onTap: () => context.push(Routes.event(events[i].slug))),
              ),
            ),
          ),
        ]),
      ),
    );
  }
}

class _FeaturedCarousel extends StatelessWidget {
  const _FeaturedCarousel({required this.events});

  final List events;

  @override
  Widget build(BuildContext context) {
    final width = MediaQuery.sizeOf(context).width;
    final cardWidth = (width - TktSpace.page * 2).clamp(240.0, 420.0) * (events.length > 1 ? 0.86 : 1);

    return SizedBox(
      height: cardWidth * 5 / 4,
      child: ListView.separated(
        scrollDirection: Axis.horizontal,
        padding: const EdgeInsets.symmetric(horizontal: TktSpace.page),
        itemCount: events.length,
        separatorBuilder: (_, _) => const SizedBox(width: TktSpace.sm),
        itemBuilder: (context, i) => SizedBox(
          width: cardWidth,
          child: EventCard(event: events[i], size: EventCardSize.hero, onTap: () => context.push(Routes.event(events[i].slug))),
        ),
      ),
    );
  }
}
