import 'package:dio/dio.dart' show Dio, HttpClientAdapter;
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../features/account/data/account_repository.dart';
import '../features/auth/data/auth_repository.dart';
import '../features/events/data/events_repository.dart';
import 'config/app_config.dart';
import 'locale/locale_controller.dart';
import 'network/api_client.dart';
import 'storage/token_storage.dart';

/// Overridden in main() and in tests.
final appConfigProvider = Provider<AppConfig>((ref) => AppConfig.fromEnvironment());

final tokenStorageProvider = Provider<TokenStorage>((ref) => SecureTokenStorage());

/// The language the UI currently shows; kept in sync by the app widget.
final currentLanguageProvider = Provider<String>((ref) => ref.watch(localeControllerProvider)?.languageCode ?? 'en');

/// Replaces the network layer. Only the offline demo build sets it (to its in-app recorded backend).
final apiAdapterProvider = Provider<HttpClientAdapter?>((ref) => null);

final apiClientProvider = Provider<ApiClient>((ref) {
  final adapter = ref.watch(apiAdapterProvider);
  final client = ApiClient(
    dio: adapter == null ? null : (Dio()..httpClientAdapter = adapter),
    baseUrl: ref.watch(appConfigProvider).apiBaseUrl,
    tokenStorage: ref.watch(tokenStorageProvider),
    languageCode: () => ref.read(currentLanguageProvider),
  );
  ref.onDispose(client.dispose);
  return client;
});

final authRepositoryProvider = Provider<AuthRepository>((ref) => AuthRepository(ref.watch(apiClientProvider), ref.watch(tokenStorageProvider)));

final eventsRepositoryProvider = Provider<EventsRepository>((ref) => EventsRepository(ref.watch(apiClientProvider)));

final accountRepositoryProvider = Provider<AccountRepository>((ref) => AccountRepository(ref.watch(apiClientProvider)));
