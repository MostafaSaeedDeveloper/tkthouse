import 'package:flutter_secure_storage/flutter_secure_storage.dart';

/// Where the customer's API token lives. The production implementation uses the platform keystore
/// (Keychain on iOS, EncryptedSharedPreferences / Keystore on Android) — never plain preferences.
abstract class TokenStorage {
  Future<String?> read();
  Future<void> write(String token);
  Future<void> clear();
}

class SecureTokenStorage implements TokenStorage {
  /// [key] separates the customer's token from the event-staff scanner token (`tkt.staff_token`): the two never mix.
  SecureTokenStorage([FlutterSecureStorage? storage, this._key = customerKey])
      : _storage = storage ??
            const FlutterSecureStorage(
              iOptions: IOSOptions(accessibility: KeychainAccessibility.first_unlock_this_device),
            );

  static const customerKey = 'tkt.api_token';
  static const staffKey = 'tkt.staff_token';
  final String _key;
  final FlutterSecureStorage _storage;

  @override
  Future<String?> read() => _storage.read(key: _key);

  @override
  Future<void> write(String token) => _storage.write(key: _key, value: token);

  @override
  Future<void> clear() => _storage.delete(key: _key);
}

/// In-memory storage for tests and widget previews.
class MemoryTokenStorage implements TokenStorage {
  MemoryTokenStorage([this._token]);

  String? _token;

  @override
  Future<String?> read() async => _token;

  @override
  Future<void> write(String token) async => _token = token;

  @override
  Future<void> clear() async => _token = null;
}
