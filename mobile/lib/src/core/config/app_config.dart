/// Build-time configuration, injected with `--dart-define-from-file=config/<env>.json`.
///
/// Only public values live here (environment name, API and website URLs). No secrets, keys or
/// payment credentials are ever compiled into the app: payments are started by the server.
enum AppEnvironment { development, staging, production }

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

  /// Release builds must talk to HTTPS endpoints; plain HTTP is accepted for local development only.
  void validate() {
    final uri = Uri.tryParse(apiBaseUrl);
    if (uri == null || !uri.hasScheme || uri.host.isEmpty) {
      throw StateError('API_BASE_URL is not a valid URL.');
    }
    if (environment != AppEnvironment.development && uri.scheme != 'https') {
      throw StateError('API_BASE_URL must use HTTPS outside development.');
    }
  }
}
