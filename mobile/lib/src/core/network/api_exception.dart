/// A failed API call, normalised from the server's error shape:
/// `{ "message": "...", "code": "machine_code", "errors": { "field": ["..."] } }`.
class ApiException implements Exception {
  const ApiException({
    required this.kind,
    required this.message,
    this.code,
    this.statusCode,
    this.fieldErrors = const {},
    this.retryAfterSeconds,
  });

  final ApiErrorKind kind;
  final String message;
  final String? code;
  final int? statusCode;
  final Map<String, List<String>> fieldErrors;
  final int? retryAfterSeconds;

  String? fieldError(String field) {
    final errors = fieldErrors[field];
    return errors == null || errors.isEmpty ? null : errors.first;
  }

  bool get isUnauthenticated => kind == ApiErrorKind.unauthenticated;

  @override
  String toString() => 'ApiException($kind, $statusCode, $code)';
}

enum ApiErrorKind {
  network,
  timeout,
  unauthenticated,
  forbidden,
  notFound,
  validation,
  rateLimited,
  server,
  unknown,
}
