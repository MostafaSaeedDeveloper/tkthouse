import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:tkthouse_mobile/src/core/network/api_client.dart';
import 'package:tkthouse_mobile/src/core/network/api_exception.dart';
import 'package:tkthouse_mobile/src/core/storage/token_storage.dart';

import '../support/fake_api.dart';

DioException _http(int status, Object body, {Map<String, List<String>> headers = const {}}) {
  final options = RequestOptions(path: 'x');
  return DioException(
    requestOptions: options,
    type: DioExceptionType.badResponse,
    response: Response(requestOptions: options, statusCode: status, data: body, headers: Headers.fromMap(headers)),
  );
}

void main() {
  group('ApiClient.mapDioError', () {
    test('maps transport failures', () {
      final o = RequestOptions(path: 'x');
      expect(ApiClient.mapDioError(DioException(requestOptions: o, type: DioExceptionType.connectionTimeout)).kind, ApiErrorKind.timeout);
      expect(ApiClient.mapDioError(DioException(requestOptions: o, type: DioExceptionType.connectionError)).kind, ApiErrorKind.network);
    });

    test('maps the API error envelope including field errors', () {
      final e = ApiClient.mapDioError(_http(422, {
        'message': 'The given data was invalid.',
        'code': 'validation_failed',
        'errors': {
          'email': ['The email field is required.'],
        },
      }));
      expect(e.kind, ApiErrorKind.validation);
      expect(e.code, 'validation_failed');
      expect(e.fieldError('email'), 'The email field is required.');
    });

    test('maps status codes', () {
      expect(ApiClient.mapDioError(_http(401, {'code': 'unauthenticated'})).kind, ApiErrorKind.unauthenticated);
      expect(ApiClient.mapDioError(_http(403, {})).kind, ApiErrorKind.forbidden);
      expect(ApiClient.mapDioError(_http(404, {})).kind, ApiErrorKind.notFound);
      expect(ApiClient.mapDioError(_http(500, '<html>')).kind, ApiErrorKind.server);
      final limited = ApiClient.mapDioError(_http(429, {}, headers: {'retry-after': ['30']}));
      expect(limited.kind, ApiErrorKind.rateLimited);
      expect(limited.retryAfterSeconds, 30);
    });
  });

  group('ApiClient requests', () {
    test('sends bearer token and language, and signals 401 on authenticated requests', () async {
      final api = FakeApiAdapter()..on('GET me', {'message': 'Unauthenticated.', 'code': 'unauthenticated'}, status: 401);
      final client = ApiClient(baseUrl: 'http://api.test/api/v1', tokenStorage: MemoryTokenStorage('1|tkt_abc'), languageCode: () => 'ar', dio: Dio()..httpClientAdapter = api);
      var signalled = false;
      client.onUnauthorized.listen((_) => signalled = true);

      await expectLater(client.get('me'), throwsA(isA<ApiException>().having((e) => e.kind, 'kind', ApiErrorKind.unauthenticated)));
      await Future<void>.delayed(Duration.zero);

      expect(api.requests.single.headers['Authorization'], 'Bearer 1|tkt_abc');
      expect(api.requests.single.headers['Accept-Language'], 'ar');
      expect(api.requests.single.headers['Accept'], 'application/json');
      expect(signalled, isTrue);
    });

    test('omits Authorization without a token and drops empty query values', () async {
      final api = FakeApiAdapter()..on('GET events', page([]));
      final client = ApiClient(baseUrl: 'http://api.test/api/v1', tokenStorage: MemoryTokenStorage(), languageCode: () => 'en', dio: Dio()..httpClientAdapter = api);
      await client.get('events', query: {'q': '', 'page': 2, 'location': null});
      expect(api.requests.single.headers.containsKey('Authorization'), isFalse);
      expect(api.requests.single.uri.queryParameters, {'page': '2'});
    });
  });
}
