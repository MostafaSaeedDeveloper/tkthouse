import '../../../core/network/api_client.dart';
import '../../../core/network/paginated.dart';
import 'account_models.dart';

enum OrdersFilter { all, paid, pending, failed, canceled, refunded }

enum TicketsWhen { upcoming, past, all }

/// Read-only account data. Nothing here creates, pays, cancels or changes orders or tickets.
class AccountRepository {
  const AccountRepository(this._api);

  final ApiClient _api;

  Future<Paginated<CustomerOrder>> orders({OrdersFilter filter = OrdersFilter.all, int page = 1}) async {
    final json = await _api.get('me/orders', query: {'status': filter.name, 'page': page});
    return Paginated.fromJson(json, CustomerOrder.fromJson);
  }

  Future<CustomerOrder> order(String orderNumber) async {
    final json = await _api.get('me/orders/${Uri.encodeComponent(orderNumber)}');
    return CustomerOrder.fromJson((json['data'] as Map).cast());
  }

  Future<List<CustomerTicket>> tickets({TicketsWhen when = TicketsWhen.upcoming}) async {
    final json = await _api.get('me/tickets', query: {'when': when.name});
    return ((json['data'] as List?) ?? const []).map((e) => CustomerTicket.fromJson((e as Map).cast())).toList();
  }

  Future<CustomerTicket> ticket(String id) async {
    final json = await _api.get('me/tickets/${Uri.encodeComponent(id)}');
    return CustomerTicket.fromJson((json['data'] as Map).cast());
  }
}
