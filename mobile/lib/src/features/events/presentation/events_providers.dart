import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/providers.dart';
import '../data/event_models.dart';
import '../data/events_repository.dart';

final featuredEventsProvider = FutureProvider.autoDispose<List<EventSummary>>((ref) => ref.watch(eventsRepositoryProvider).featured());

final homeUpcomingProvider = FutureProvider.autoDispose<List<EventSummary>>((ref) async {
  final page = await ref.watch(eventsRepositoryProvider).list(perPage: 6);
  return page.items;
});

final eventDetailsProvider = FutureProvider.autoDispose.family<EventDetails, String>((ref, slug) => ref.watch(eventsRepositoryProvider).details(slug));

/// Paged, searchable event list (Events tab).
class EventsListState {
  const EventsListState({this.items = const [], this.page = 0, this.hasMore = true, this.loadingMore = false, this.error, this.query = ''});

  final List<EventSummary> items;
  final int page;
  final bool hasMore;
  final bool loadingMore;
  final Object? error;
  final String query;

  EventsListState copyWith({List<EventSummary>? items, int? page, bool? hasMore, bool? loadingMore, Object? error, bool clearError = false, String? query}) =>
      EventsListState(
        items: items ?? this.items,
        page: page ?? this.page,
        hasMore: hasMore ?? this.hasMore,
        loadingMore: loadingMore ?? this.loadingMore,
        error: clearError ? null : (error ?? this.error),
        query: query ?? this.query,
      );
}

class EventsListController extends AsyncNotifier<EventsListState> {
  EventsListController(this.when);

  final EventsWhen when;

  @override
  Future<EventsListState> build() => _fetchFirst('');

  Future<EventsListState> _fetchFirst(String query) async {
    final page = await ref.read(eventsRepositoryProvider).list(when: when, query: query, page: 1);
    return EventsListState(items: page.items, page: 1, hasMore: page.hasMore, query: query);
  }

  Future<void> search(String query) async {
    state = const AsyncLoading();
    state = await AsyncValue.guard(() => _fetchFirst(query.trim()));
  }

  Future<void> refresh() async {
    final query = state.value?.query ?? '';
    state = await AsyncValue.guard(() => _fetchFirst(query));
  }

  Future<void> loadMore() async {
    final current = state.value;
    if (current == null || !current.hasMore || current.loadingMore) return;
    state = AsyncData(current.copyWith(loadingMore: true, clearError: true));
    try {
      final next = await ref.read(eventsRepositoryProvider).list(when: when, query: current.query, page: current.page + 1);
      state = AsyncData(current.copyWith(items: [...current.items, ...next.items], page: next.currentPage, hasMore: next.hasMore, loadingMore: false));
    } catch (e) {
      state = AsyncData(current.copyWith(loadingMore: false, error: e));
    }
  }
}

final eventsListProvider = AsyncNotifierProvider.autoDispose.family<EventsListController, EventsListState, EventsWhen>(EventsListController.new);
