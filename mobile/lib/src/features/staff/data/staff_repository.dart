import '../../../core/network/api_client.dart';
import '../../../core/network/api_exception.dart';
import '../../../core/storage/token_storage.dart';
import 'staff_models.dart';

/// Talks to `/api/v1/staff`. Uses its own [ApiClient] and its own token slot ([SecureTokenStorage.staffKey]), so a
/// staff session never touches the customer session and vice versa. Every admission decision is the server's.
class StaffRepository {
  const StaffRepository(this._api, this._storage, {this.deviceName = 'TKT House staff scanner'});

  final ApiClient _api;
  final TokenStorage _storage;
  final String deviceName;

  Future<bool> hasToken() async => (await _storage.read())?.isNotEmpty ?? false;

  /// Signs in and stores the scanner token. The server refuses accounts without the scanner permission.
  Future<StaffSession> login(String login, String password) async {
    final json = await _api.post('staff/auth/login', body: {'login': login.trim(), 'password': password, 'device_name': deviceName});
    final data = (json['data'] as Map).cast<String, dynamic>();
    await _storage.write(data['token'] as String);
    return me();
  }

  Future<StaffSession> me() async {
    final json = await _api.get('staff/me');
    return StaffSession.fromJson((json['data'] as Map).cast());
  }

  Future<StaffSummary> summary(int eventId, {int page = 1, int perPage = 20}) async {
    final json = await _api.get('staff/events/$eventId/summary', query: {'page': page, 'per_page': perPage});
    return StaffSummary.fromJson((json['data'] as Map).cast());
  }

  /// Sends the scanned (or typed) code. The server finds the ticket, checks it and records the check-in atomically.
  /// The code itself is never logged by the app.
  Future<ScanOutcome> scan(int eventId, String code, {required bool manual}) async {
    final json = await _api.post('staff/events/$eventId/scan', body: {'code': code, 'source': manual ? 'manual' : 'camera'});
    final data = (json['data'] as Map).cast<String, dynamic>();
    final kind = ScanResultKind.fromServer(data['result'] as String?);
    final ticket = data['ticket'] is Map ? ScannedTicket.fromJson((data['ticket'] as Map).cast()) : null;
    // Defence in depth: "admitted" only counts when the server also says admitted: true.
    final admitted = kind == ScanResultKind.admitted && data['admitted'] == true;
    return ScanOutcome(admitted || kind != ScanResultKind.admitted ? kind : ScanResultKind.error, ticket: ticket, at: DateTime.now());
  }

  Future<void> logout() async {
    try {
      await _api.post('staff/auth/logout');
    } on ApiException catch (_) {
      // Offline or already revoked: the local token is removed regardless.
    } finally {
      await _storage.clear();
    }
  }

  Future<void> clearLocalSession() => _storage.clear();
}
