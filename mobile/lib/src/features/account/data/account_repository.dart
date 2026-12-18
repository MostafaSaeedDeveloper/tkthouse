import '../../../core/network/api_client.dart';
import '../../../core/network/paginated.dart';
import '../../auth/data/auth_models.dart';
import 'account_models.dart';

enum OrdersFilter { all, paid, pending, failed, canceled, refunded }

enum TicketsWhen { upcoming, past, all }

/// Account data and the customer's own settings. Nothing here creates, pays, cancels or changes orders or tickets.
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

  // ------------------------------------------------------------------ profile (same rules as the website account)

  Future<AppUser> updateProfile({required String name, String? phone}) async {
    final json = await _api.patch('me', body: {'name': name, 'phone': phone});
    return AppUser.fromJson((json['data'] as Map).cast());
  }

  /// Sends a code to the new address; nothing changes until [confirmEmailChange].
  Future<void> requestEmailChange({required String email, String? currentPassword}) =>
      _api.post('me/email', body: {'email': email, 'current_password': ?currentPassword});

  Future<AppUser> confirmEmailChange(String code) async {
    final json = await _api.post('me/email/confirm', body: {'code': code});
    return AppUser.fromJson((json['data'] as Map).cast());
  }

  Future<void> setPassword(String password) => _api.post('me/password', body: {'password': password, 'password_confirmation': password});

  /// Records a deletion REQUEST (staff review it; nothing is deleted immediately). Repeating it returns the open request.
  Future<DeletionRequest> requestDeletion({String? reason, String? platform, String? locale}) async {
    final json = await _api.post('me/deletion-request', body: {
      'confirm': true,
      if (reason != null && reason.trim().isNotEmpty) 'reason': reason.trim(),
      'platform': ?platform,
      'locale': ?locale,
    });
    return DeletionRequest.fromJson(((json['data'] as Map?) ?? const {}).cast());
  }

  /// The latest deletion request of this account, or null if there is none.
  Future<DeletionRequest?> deletionStatus() async {
    final json = await _api.get('me/deletion-request');
    final data = json['data'];
    return data is Map ? DeletionRequest.fromJson(data.cast()) : null;
  }

  // ------------------------------------------------------------------ documents

  Future<List<int>> ticketPdf(String id) => _api.getBytes('me/tickets/${Uri.encodeComponent(id)}/pdf');

  Future<List<int>> invoicePdf(String orderNumber) => _api.getBytes('me/orders/${Uri.encodeComponent(orderNumber)}/invoice');

  // ------------------------------------------------------------------ notifications

  Future<NotificationPrefs> notificationPrefs() async {
    final json = await _api.get('me/notification-preferences');
    return NotificationPrefs.fromJson((json['data'] as Map).cast());
  }

  Future<NotificationPrefs> updateNotificationPrefs({bool? transactional, bool? eventReminders, bool? marketing}) async {
    final json = await _api.put('me/notification-preferences', body: {
      'transactional': ?transactional,
      'event_reminders': ?eventReminders,
      'marketing': ?marketing,
    });
    return NotificationPrefs.fromJson((json['data'] as Map).cast());
  }

  Future<void> registerDevice({required String token, required String platform, String? locale, String? appVersion}) =>
      _api.post('me/devices', body: {'token': token, 'platform': platform, 'locale': ?locale, 'app_version': ?appVersion});
}

/// Status of an account-deletion request, as GET/POST me/deletion-request report it (no staff notes, no personal data).
class DeletionRequest {
  const DeletionRequest({required this.reference, required this.status, required this.open, required this.onHold, this.requestedAt});

  factory DeletionRequest.fromJson(Map<String, dynamic> json) => DeletionRequest(
        reference: '${json['reference'] ?? ''}',
        status: '${json['status'] ?? 'pending'}',
        open: json['open'] != false,
        onHold: json['on_hold'] == true,
        requestedAt: DateTime.tryParse('${json['requested_at'] ?? ''}'),
      );

  final String reference;
  final String status;
  final bool open;
  final bool onHold;
  final DateTime? requestedAt;
}
