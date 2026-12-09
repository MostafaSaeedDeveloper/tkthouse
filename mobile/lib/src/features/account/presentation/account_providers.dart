import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/providers.dart';
import '../data/account_models.dart';
import '../data/account_repository.dart';

class OrdersListState {
  const OrdersListState({required this.items, required this.page, required this.hasMore, this.loadingMore = false});

  final List<CustomerOrder> items;
  final int page;
  final bool hasMore;
  final bool loadingMore;

  OrdersListState copyWith({List<CustomerOrder>? items, int? page, bool? hasMore, bool? loadingMore}) => OrdersListState(
        items: items ?? this.items,
        page: page ?? this.page,
        hasMore: hasMore ?? this.hasMore,
        loadingMore: loadingMore ?? this.loadingMore,
      );
}

/// Paged, read-only list of the signed-in customer's orders for one status filter.
class OrdersListController extends AsyncNotifier<OrdersListState> {
  OrdersListController(this.filter);

  final OrdersFilter filter;

  @override
  Future<OrdersListState> build() async {
    final page = await ref.read(accountRepositoryProvider).orders(filter: filter);
    return OrdersListState(items: page.items, page: page.currentPage, hasMore: page.hasMore);
  }

  Future<void> refresh() async {
    state = await AsyncValue.guard(build);
  }

  Future<void> loadMore() async {
    final current = state.value;
    if (current == null || !current.hasMore || current.loadingMore) return;
    state = AsyncData(current.copyWith(loadingMore: true));
    try {
      final next = await ref.read(accountRepositoryProvider).orders(filter: filter, page: current.page + 1);
      state = AsyncData(current.copyWith(items: [...current.items, ...next.items], page: next.currentPage, hasMore: next.hasMore, loadingMore: false));
    } catch (_) {
      state = AsyncData(current.copyWith(loadingMore: false));
    }
  }
}

final ordersListProvider = AsyncNotifierProvider.autoDispose.family<OrdersListController, OrdersListState, OrdersFilter>(OrdersListController.new);

final orderDetailsProvider = FutureProvider.autoDispose.family<CustomerOrder, String>((ref, number) => ref.watch(accountRepositoryProvider).order(number));

final ticketsProvider = FutureProvider.autoDispose.family<List<CustomerTicket>, TicketsWhen>((ref, when) => ref.watch(accountRepositoryProvider).tickets(when: when));

final ticketDetailsProvider = FutureProvider.autoDispose.family<CustomerTicket, String>((ref, id) => ref.watch(accountRepositoryProvider).ticket(id));
