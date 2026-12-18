import 'dart:async';
import 'dart:convert';

import 'package:dio/dio.dart';

import '../logging/app_logger.dart';
import '../storage/token_storage.dart';
import 'api_exception.dart';

/// Thin wrapper over Dio for the TKT House API (`/api/v1`).
///
/// - attaches the bearer token from secure storage, the app language and JSON headers
/// - turns every failure into an [ApiException] (never leaks raw Dio errors to the UI)
/// - reports 401s so the auth layer can sign the customer out
/// - logs method/path/status only (never bodies, headers or tokens)
class ApiClient {
  ApiClient({
    required String baseUrl,
    required TokenStorage tokenStorage,
    required String Function() languageCode,
    Dio? dio,
    Duration? timeout,
  })  : _tokenStorage = tokenStorage, // ignore: prefer_initializing_formals
        _dio = dio ?? Dio() {
    _dio.options
      ..baseUrl = baseUrl.endsWith('/') ? baseUrl : '$baseUrl/'
      ..connectTimeout = timeout ?? const Duration(seconds: 15)
      ..receiveTimeout = timeout ?? const Duration(seconds: 20)
      ..sendTimeout = timeout ?? const Duration(seconds: 20)
      ..responseType = ResponseType.json
      ..headers = {'Accept': 'application/json', 'X-Client': 'tkthouse-mobile'};

    _dio.interceptors.add(InterceptorsWrapper(
      onRequest: (options, handler) async {
        final token = await _tokenStorage.read();
        if (token != null && token.isNotEmpty) {
          options.headers['Authorization'] = 'Bearer $token';
        }
        options.headers['Accept-Language'] = languageCode();
        handler.next(options);
      },
      onResponse: (response, handler) {
        AppLogger.debug('${response.requestOptions.method} ${response.requestOptions.path} → ${response.statusCode}');
        handler.next(response);
      },
      onError: (error, handler) {
        AppLogger.debug('${error.requestOptions.method} ${error.requestOptions.path} → ${error.response?.statusCode ?? error.type.name}');
        handler.next(error);
      },
    ));
  }

  final Dio _dio;
  final TokenStorage _tokenStorage;
  final _unauthorized = StreamController<void>.broadcast();

  /// Emits whenever the server answers 401 to a request that carried a token.
  Stream<void> get onUnauthorized => _unauthorized.stream;

  Future<Map<String, dynamic>> get(String path, {Map<String, dynamic>? query}) =>
      _send(() => _dio.get<dynamic>(_clean(path), queryParameters: _compact(query)));

  Future<Map<String, dynamic>> post(String path, {Map<String, dynamic>? body, Map<String, String>? headers}) =>
      _send(() => _dio.post<dynamic>(_clean(path), data: body ?? const <String, dynamic>{}, options: headers == null ? null : Options(headers: headers)));

  Future<Map<String, dynamic>> delete(String path, {Map<String, dynamic>? body}) => _send(() => _dio.delete<dynamic>(_clean(path), data: body));

  Future<Map<String, dynamic>> patch(String path, {Map<String, dynamic>? body}) =>
      _send(() => _dio.patch<dynamic>(_clean(path), data: body ?? const <String, dynamic>{}));

  Future<Map<String, dynamic>> put(String path, {Map<String, dynamic>? body}) =>
      _send(() => _dio.put<dynamic>(_clean(path), data: body ?? const <String, dynamic>{}));

  /// Downloads a file (PDF) behind the customer's token. Errors are mapped like every other call.
  Future<List<int>> getBytes(String path) async {
    try {
      final response = await _dio.get<List<int>>(
        _clean(path),
        options: Options(responseType: ResponseType.bytes, headers: {'Accept': 'application/pdf, application/json'}, receiveTimeout: const Duration(seconds: 60)),
      );
      return response.data ?? const [];
    } on DioException catch (e) {
      // Error bodies arrive as bytes here; decode them so the server's message and code survive.
      final data = e.response?.data;
      if (data is List<int>) {
        try {
          e.response!.data = jsonDecode(utf8.decode(data));
        } catch (_) {}
      }
      final exception = mapDioError(e);
      if (exception.isUnauthenticated) _unauthorized.add(null);
      throw exception;
    }
  }

  Future<Map<String, dynamic>> _send(Future<Response<dynamic>> Function() request) async {
    try {
      final response = await request();
      final data = response.data;
      if (data is Map) return data.cast<String, dynamic>();
      return <String, dynamic>{};
    } on DioException catch (e) {
      final exception = mapDioError(e);
      if (exception.isUnauthenticated && e.requestOptions.headers.containsKey('Authorization')) {
        _unauthorized.add(null);
      }
      throw exception;
    }
  }

  static String _clean(String path) => path.startsWith('/') ? path.substring(1) : path;

  static Map<String, dynamic>? _compact(Map<String, dynamic>? query) {
    if (query == null) return null;
    return Map.fromEntries(query.entries.where((e) => e.value != null && e.value.toString().isNotEmpty));
  }

  /// Maps transport and HTTP failures to [ApiException]. Public for unit tests.
  static ApiException mapDioError(DioException e) {
    switch (e.type) {
      case DioExceptionType.connectionTimeout:
      case DioExceptionType.sendTimeout:
      case DioExceptionType.receiveTimeout:
        return const ApiException(kind: ApiErrorKind.timeout, message: 'The connection timed out.');
      case DioExceptionType.connectionError:
        return const ApiException(kind: ApiErrorKind.network, message: 'No internet connection.');
      case DioExceptionType.cancel:
        return const ApiException(kind: ApiErrorKind.unknown, message: 'Request cancelled.');
      default:
        break;
    }

    final response = e.response;
    if (response == null) {
      return const ApiException(kind: ApiErrorKind.network, message: 'No internet connection.');
    }

    final status = response.statusCode ?? 0;
    final body = response.data is Map ? (response.data as Map).cast<String, dynamic>() : const <String, dynamic>{};
    final message = (body['message'] as String?) ?? 'Something went wrong. Please try again.';
    final code = body['code'] as String?;
    final errors = <String, List<String>>{};
    if (body['errors'] is Map) {
      (body['errors'] as Map).forEach((key, value) {
        if (value is List) errors[key.toString()] = value.map((v) => v.toString()).toList();
      });
    }
    final retryAfter = int.tryParse(response.headers.value('retry-after') ?? '');

    final kind = switch (status) {
      401 => ApiErrorKind.unauthenticated,
      403 => ApiErrorKind.forbidden,
      404 => ApiErrorKind.notFound,
      409 || 410 || 422 => ApiErrorKind.validation,
      429 => ApiErrorKind.rateLimited,
      >= 500 => ApiErrorKind.server,
      _ => ApiErrorKind.unknown,
    };

    return ApiException(
      kind: kind,
      message: message,
      code: code,
      statusCode: status,
      fieldErrors: errors,
      retryAfterSeconds: retryAfter,
    );
  }

  void dispose() => _unauthorized.close();
}
