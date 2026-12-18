import '../../../core/network/api_client.dart';
import '../../../core/storage/token_storage.dart';
import 'auth_models.dart';

/// Talks to /auth/* and /me. The plain token goes straight from the response into secure storage.
class AuthRepository {
  const AuthRepository(this._api, this._storage, {this.deviceName = 'TKT House app'});

  final ApiClient _api;
  final TokenStorage _storage;
  final String deviceName;

  Future<bool> hasToken() async => (await _storage.read())?.isNotEmpty ?? false;

  Future<AppUser> loginWithPassword(String login, String password) async {
    final json = await _api.post('auth/login', body: {'login': login.trim(), 'password': password, 'device_name': deviceName});
    return _storeSession(json);
  }

  Future<CodeChallenge> requestLoginCode(String email) async {
    final json = await _api.post('auth/otp/request', body: {'email': email.trim()});
    final data = (json['data'] as Map).cast<String, dynamic>();
    return CodeChallenge(
      challengeId: data['challenge_id'] as String,
      email: email.trim(),
      resendAfterSeconds: (data['resend_after'] as num?)?.toInt() ?? 30,
    );
  }

  Future<AppUser> verifyLoginCode(CodeChallenge challenge, String code) async {
    final json = await _api.post('auth/otp/verify', body: {
      'email': challenge.email,
      'code': code.trim(),
      'challenge_id': challenge.challengeId,
      'device_name': deviceName,
    });
    return _storeSession(json);
  }

  Future<CodeChallenge> register({required String name, required String email, required String phone, required String password}) async {
    final json = await _api.post('auth/register', body: {
      'name': name.trim(),
      'email': email.trim(),
      'phone': phone.trim(),
      'password': password,
      'password_confirmation': password,
    });
    final data = (json['data'] as Map).cast<String, dynamic>();
    return CodeChallenge(challengeId: data['challenge_id'] as String, email: email.trim(), resendAfterSeconds: 60);
  }

  Future<AppUser> verifyRegistration(CodeChallenge challenge, String code) async {
    final json = await _api.post('auth/register/verify', body: {'challenge_id': challenge.challengeId, 'code': code.trim(), 'device_name': deviceName});
    return _storeSession(json);
  }

  Future<void> requestPasswordReset(String email) => _api.post('auth/password/forgot', body: {'email': email.trim()});

  Future<AppUser> me() async {
    final json = await _api.get('me');
    return AppUser.fromJson((json['data'] as Map).cast());
  }

  /// Revokes the token on the server when possible; the local token is always removed.
  Future<void> logout() async {
    try {
      await _api.post('auth/logout');
    } catch (_) {
      // Offline or already revoked: signing out locally is still correct.
    } finally {
      await _storage.clear();
    }
  }

  Future<void> clearLocalSession() => _storage.clear();

  Future<AppUser> _storeSession(Map<String, dynamic> json) async {
    final data = (json['data'] as Map).cast<String, dynamic>();
    await _storage.write(data['token'] as String);
    return AppUser.fromJson((data['user'] as Map).cast());
  }
}
