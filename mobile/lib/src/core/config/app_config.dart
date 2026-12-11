/// Build-time configuration, injected with `--dart-define-from-file=config/<env>.json`.
///
/// Only public values live here (environment name, API and website URLs). No secrets, keys or
/// payment credentials are ever compiled into the app: payments are started by the server.
///
/// * development — a local Laravel server (plain http allowed; emulator 10.0.2.2 or a LAN address).
/// * demo — OFFLINE: no server at all. Recorded synthetic data and a simulated payment, for installing on a phone
///   to try the app. Nothing it does reaches TKT House.
/// * staging — an isolated staging API (HTTPS). The URL must be supplied; it is never guessed.
/// * production — https://tkthouse.com.
enum AppEnvironment { development, demo, staging, production }

class AppConfig {
  const AppConfig({
    required this.environment,
    required this.apiBaseUrl,
    required this.websiteUrl,
    this.firebase,
  });

  factory AppConfig.fromEnvironment() {
    const env = String.fromEnvironment('APP_ENV', defaultValue: 'development');
    const api = String.fromEnvironment('API_BASE_URL', defaultValue: 'http://10.0.2.2:8000/api/v1');
    const web = String.fromEnvironment('WEBSITE_URL', defaultValue: 'http://10.0.2.2:8000');

    final environment = AppEnvironment.values.firstWhere(
      (e) => e.name == env,
      orElse: () => AppEnvironment.development,
    );
    final config = AppConfig(environment: environment, apiBaseUrl: api, websiteUrl: web, firebase: FirebaseClientConfig.fromEnvironment());
    config.validate();
    return config;
  }

  final AppEnvironment environment;
  final String apiBaseUrl;
  final String websiteUrl;

  /// Public Firebase client identifiers (not secrets). Null = push notifications are off in this build.
  final FirebaseClientConfig? firebase;

  /// A page of the website (contact, privacy policy, terms), opened in the browser.
  Uri websitePage(String path) => Uri.parse('${websiteUrl.endsWith('/') ? websiteUrl.substring(0, websiteUrl.length - 1) : websiteUrl}$path');

  bool get isProduction => environment == AppEnvironment.production;

  bool get isDemo => environment == AppEnvironment.demo;

  static const _localHosts = {'localhost', '127.0.0.1', '10.0.2.2', '0.0.0.0', '::1'};

  /// A staging build must never fall back to (or be pointed at) the live site.
  static bool isProductionHost(String host) {
    final h = host.toLowerCase();
    return h == 'tkthouse.com' || (h.endsWith('.tkthouse.com') && !h.contains('staging'));
  }

  /// Release builds must talk to HTTPS endpoints; plain HTTP is accepted for local development only. A build meant
  /// for a real phone never points at localhost, and the demo build never points at a real server.
  void validate() {
    final uri = Uri.tryParse(apiBaseUrl);
    if (apiBaseUrl.trim().isEmpty) {
      throw StateError('API_BASE_URL is not set for "${environment.name}". Put the URL in config/${environment.name}.json.');
    }
    if (uri == null || !uri.hasScheme || uri.host.isEmpty) {
      throw StateError('API_BASE_URL is not a valid URL.');
    }
    switch (environment) {
      case AppEnvironment.development:
        return;
      case AppEnvironment.demo:
        if (uri.host != 'demo.invalid') throw StateError('The offline demo must not point at a server (use https://demo.invalid).');
      case AppEnvironment.staging || AppEnvironment.production:
        if (uri.scheme != 'https') throw StateError('API_BASE_URL must use HTTPS outside development.');
        if (_localHosts.contains(uri.host) || uri.host.endsWith('.invalid')) {
          throw StateError('API_BASE_URL for "${environment.name}" must be a real public host, not ${uri.host}.');
        }
        if (environment == AppEnvironment.staging) {
          final web = Uri.tryParse(websiteUrl);
          if (isProductionHost(uri.host) || (web != null && isProductionHost(web.host))) {
            throw StateError('A staging build must not use the production site (${uri.host}).');
          }
        }
    }
  }
}

/// Firebase client configuration for push, from `--dart-define` (FIREBASE_*). These identify the app to Firebase and are
/// public by design (they are inside every shipped app); the server's sending credentials never reach the app.
class FirebaseClientConfig {
  const FirebaseClientConfig({required this.projectId, required this.senderId, required this.apiKey, required this.androidAppId, required this.iosAppId});

  static FirebaseClientConfig? fromEnvironment() {
    const projectId = String.fromEnvironment('FIREBASE_PROJECT_ID');
    const senderId = String.fromEnvironment('FIREBASE_SENDER_ID');
    const apiKey = String.fromEnvironment('FIREBASE_API_KEY');
    const androidAppId = String.fromEnvironment('FIREBASE_ANDROID_APP_ID');
    const iosAppId = String.fromEnvironment('FIREBASE_IOS_APP_ID');
    if (projectId.isEmpty || senderId.isEmpty || apiKey.isEmpty || (androidAppId.isEmpty && iosAppId.isEmpty)) return null;
    return const FirebaseClientConfig(projectId: projectId, senderId: senderId, apiKey: apiKey, androidAppId: androidAppId, iosAppId: iosAppId);
  }

  final String projectId;
  final String senderId;
  final String apiKey;
  final String androidAppId;
  final String iosAppId;
}
