import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../../l10n/generated/app_localizations.dart';
import '../../../core/format/formatters.dart';
import '../../../core/router/app_router.dart';
import '../../../core/theme/tkt_tokens.dart';
import '../../../ui/price_text.dart';
import '../../../ui/states.dart';
import '../../../ui/status_badge.dart';
import '../data/account_models.dart';
import '../data/account_repository.dart';
import 'account_providers.dart';

/// Read-only list of the customer's orders, filtered the same way as the website's My Orders page.
class OrdersScreen extends ConsumerStatefulWidget {
  const OrdersScreen({super.key});

  @override
  ConsumerState<OrdersScreen> createState() => _OrdersScreenState();
}

class _OrdersScreenState extends ConsumerState<OrdersScreen> {
  OrdersFilter _filter = OrdersFilter.all;

  String _label(AppLocalizations l10n, OrdersFilter f) => switch (f) {
        OrdersFilter.all => l10n.ordersFilterAll,
        OrdersFilter.paid => l10n.ordersFilterPaid,
        OrdersFilter.pending => l10n.ordersFilterPending,
        OrdersFilter.failed => l10n.ordersFilterFailed,
        OrdersFilter.canceled => l10n.ordersFilterCanceled,
        OrdersFilter.refunded => l10n.ordersFilterRefunded,
      };

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final provider = ordersListProvider(_filter);
    final state = ref.watch(provider);

    return Scaffold(
      appBar: AppBar(title: Text(l10n.myOrders)),
      body: Column(children: [
        SizedBox(
          height: 56,
          child: ListView(
            scrollDirection: Axis.horizontal,
            padding: const EdgeInsets.symmetric(horizontal: TktSpace.page, vertical: TktSpace.xs),
            children: [
              for (final f in OrdersFilter.values)
                Padding(
                  padding: const EdgeInsetsDirectional.only(end: TktSpace.xs),
                  child: ChoiceChip(label: Text(_label(l10n, f)), selected: f == _filter, onSelected: (_) => setState(() => _filter = f)),
                ),
            ],
          ),
        ),
        Expanded(
          child: switch (state) {
            AsyncData(:final value) when value.items.isEmpty => EmptyState(icon: Icons.receipt_long_outlined, title: l10n.ordersEmptyTitle, message: l10n.ordersEmptyBody),
            AsyncData(:final value) => RefreshIndicator(
                onRefresh: () => ref.read(provider.notifier).refresh(),
                child: NotificationListener<ScrollNotification>(
                  onNotification: (n) {
                    if (n.metrics.extentAfter < 400) ref.read(provider.notifier).loadMore();
                    return false;
                  },
                  child: ListView.separated(
                    padding: const EdgeInsets.fromLTRB(TktSpace.page, TktSpace.xs, TktSpace.page, TktSpace.xl),
                    itemCount: value.items.length + (value.loadingMore ? 1 : 0),
                    separatorBuilder: (_, _) => const SizedBox(height: TktSpace.sm),
                    itemBuilder: (context, i) => i >= value.items.length
                        ? const Center(child: Padding(padding: EdgeInsets.all(TktSpace.md), child: CircularProgressIndicator()))
                        : OrderCard(order: value.items[i]),
                  ),
                ),
              ),
            AsyncError(:final error) => ErrorState(error: error, onRetry: () => ref.invalidate(provider)),
            _ => const RowListSkeleton(),
          },
        ),
      ]),
    );
  }
}

class OrderCard extends StatelessWidget {
  const OrderCard({super.key, required this.order});

  final CustomerOrder order;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final theme = Theme.of(context);
    final lang = Localizations.localeOf(context).languageCode;

    return Card(
      margin: EdgeInsets.zero,
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: () => context.push(Routes.order(order.orderNumber)),
        child: Padding(
          padding: const EdgeInsets.all(TktSpace.md),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              Expanded(child: Text(order.event?.name ?? l10n.orderNumber(order.orderNumber), style: theme.textTheme.titleMedium, maxLines: 2, overflow: TextOverflow.ellipsis)),
              const SizedBox(width: TktSpace.sm),
              StatusBadge.fromVariant(order.statusLabel, order.statusVariant),
            ]),
            const SizedBox(height: TktSpace.xs),
            Text(l10n.orderNumber(order.orderNumber), style: theme.textTheme.bodySmall),
            if (order.placedAt != null) Text(l10n.orderPlacedOn(Dates.dateTime(order.placedAt!, lang)), style: theme.textTheme.bodySmall),
            const SizedBox(height: TktSpace.sm),
            Row(crossAxisAlignment: CrossAxisAlignment.end, children: [
              Expanded(
                child: Wrap(spacing: TktSpace.xs, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
                  if (order.paymentLabel != order.statusLabel) StatusBadge.fromVariant(order.paymentLabel, order.paymentVariant),
                  if (order.ticketsCount != null) Text(l10n.ticketsCount(order.ticketsCount!), style: theme.textTheme.bodySmall),
                ]),
              ),
              const SizedBox(width: TktSpace.xs),
              if (order.total != null) PriceText(price: order.total!),
            ]),
          ]),
        ),
      ),
    );
  }
}
