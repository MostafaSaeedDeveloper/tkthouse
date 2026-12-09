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
  });

  factory AppConfig.fromEnvironment() {
    const env = String.fromEnvironment('APP_ENV', defaultValue: 'development');
    const api = String.fromEnvironment('API_BASE_URL', defaultValue: 'http://10.0.2.2:8000/api/v1');
    const web = String.fromEnvironment('WEBSITE_URL', defaultValue: 'http://10.0.2.2:8000');

    final environment = AppEnvironment.values.firstWhere(
      (e) => e.name == env,
      orElse: () => AppEnvironment.development,
    );
    final config = AppConfig(environment: environment, apiBaseUrl: api, websiteUrl: web);
    config.validate();
    return config;
  }

  final AppEnvironment environment;
  final String apiBaseUrl;
  final String websiteUrl;

  bool get isProduction => environment == AppEnvironment.production;

  bool get isDemo => environment == AppEnvironment.demo;

  static const _localHosts = {'localhost', '127.0.0.1', '10.0.2.2', '0.0.0.0', '::1'};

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
    }
  }
}
