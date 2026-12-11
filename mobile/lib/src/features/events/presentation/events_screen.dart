import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/router/app_router.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../../../ui/event_card.dart';
import '../../../ui/states.dart';
import '../data/events_repository.dart';
import 'events_providers.dart';

class EventsScreen extends ConsumerStatefulWidget {
  const EventsScreen({super.key});

  @override
  ConsumerState<EventsScreen> createState() => _EventsScreenState();
}

class _EventsScreenState extends ConsumerState<EventsScreen> {
  EventsWhen _when = EventsWhen.upcoming;
  final _search = TextEditingController();
  Timer? _debounce;

  @override
  void dispose() {
    _debounce?.cancel();
    _search.dispose();
    super.dispose();
  }

  void _onSearch(String value) {
    _debounce?.cancel();
    _debounce = Timer(const Duration(milliseconds: 400), () => ref.read(eventsListProvider(_when).notifier).search(value));
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final list = ref.watch(eventsListProvider(_when));

    return Scaffold(
      appBar: AppBar(title: Text(l10n.eventsTitle)),
      body: Column(children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(TktSpace.page, TktSpace.xs, TktSpace.page, TktSpace.sm),
          child: TextField(
            controller: _search,
            onChanged: _onSearch,
            textInputAction: TextInputAction.search,
            decoration: InputDecoration(hintText: l10n.eventsSearchHint, prefixIcon: const Icon(Icons.search_rounded, color: TktColors.textMuted)),
          ),
        ),
        SingleChildScrollView(
          scrollDirection: Axis.horizontal,
          padding: const EdgeInsets.symmetric(horizontal: TktSpace.page),
          child: Row(children: [
            for (final w in EventsWhen.values) ...[
              ChoiceChip(
                label: Text(w == EventsWhen.upcoming ? l10n.eventsUpcoming : l10n.eventsPrevious),
                selected: _when == w,
                onSelected: (_) {
                  setState(() => _when = w);
                  if (_search.text.trim().isNotEmpty) ref.read(eventsListProvider(w).notifier).search(_search.text);
                },
              ),
              const SizedBox(width: TktSpace.xs),
            ],
          ]),
        ),
        const SizedBox(height: TktSpace.sm),
        Expanded(
          child: list.when(
            loading: () => const SingleChildScrollView(padding: EdgeInsets.all(TktSpace.page), child: EventListSkeleton()),
            error: (e, _) => ErrorState(error: e, onRetry: () => ref.invalidate(eventsListProvider(_when))),
            data: (data) {
              if (data.items.isEmpty) {
                return EmptyState(
                  icon: Icons.search_off_rounded,
                  title: l10n.eventsEmptyTitle,
                  message: data.query.isEmpty ? l10n.eventsEmptyBody : l10n.eventsSearchEmptyBody,
                );
              }
              return RefreshIndicator(
                onRefresh: () => ref.read(eventsListProvider(_when).notifier).refresh(),
                child: NotificationListener<ScrollNotification>(
                  onNotification: (n) {
                    if (n.metrics.extentAfter < 400) ref.read(eventsListProvider(_when).notifier).loadMore();
                    return false;
                  },
                  child: _ResponsiveEventList(
                    data: data,
                    onTap: (slug) => context.push(Routes.event(slug)),
                    onRetryMore: () => ref.read(eventsListProvider(_when).notifier).loadMore(),
                  ),
                ),
              );
            },
          ),
        ),
      ]),
    );
  }
}

/// One column on phones, two on large phones / small tablets.
class _ResponsiveEventList extends StatelessWidget {
  const _ResponsiveEventList({required this.data, required this.onTap, required this.onRetryMore});

  final EventsListState data;
  final ValueChanged<String> onTap;
  final VoidCallback onRetryMore;

  @override
  Widget build(BuildContext context) {
    final columns = MediaQuery.sizeOf(context).width >= 640 ? 2 : 1;
    final footer = data.loadingMore
        ? const Padding(padding: EdgeInsets.all(TktSpace.lg), child: Center(child: CircularProgressIndicator()))
        : data.error != null
            ? TextButton(onPressed: onRetryMore, child: Text(AppLocalizations.of(context).retry))
            : const SizedBox(height: TktSpace.xl);

    return CustomScrollView(physics: const AlwaysScrollableScrollPhysics(), slivers: [
      SliverPadding(
        padding: const EdgeInsets.symmetric(horizontal: TktSpace.page),
        sliver: columns == 1
            // One column: natural card heights, so long names and large text sizes never clip.
            ? SliverList.separated(
                itemCount: data.items.length,
                separatorBuilder: (_, _) => const SizedBox(height: TktSpace.md),
                itemBuilder: (context, i) => EventCard(event: data.items[i], onTap: () => onTap(data.items[i].slug)),
              )
            : SliverGrid.builder(
          gridDelegate: SliverGridDelegateWithFixedCrossAxisCount(
            crossAxisCount: columns,
            mainAxisSpacing: TktSpace.md,
            crossAxisSpacing: TktSpace.md,
            mainAxisExtent: _cardExtent(context, columns),
          ),
          itemCount: data.items.length,
          itemBuilder: (context, i) => EventCard(event: data.items[i], onTap: () => onTap(data.items[i].slug)),
        ),
      ),
      SliverToBoxAdapter(child: footer),
    ]);
  }

  double _cardExtent(BuildContext context, int columns) {
    final width = (MediaQuery.sizeOf(context).width - TktSpace.page * 2 - TktSpace.md * (columns - 1)) / columns;
    final textScale = MediaQuery.textScalerOf(context).scale(1);
    return width * 10 / 16 + 112 * textScale.clamp(1.0, 1.6);
  }
}
