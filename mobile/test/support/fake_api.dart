import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';

/// Routes requests to canned JSON responses, so tests exercise the real ApiClient, repositories and parsing.
class FakeApiAdapter implements HttpClientAdapter {
  final Map<String, ({int status, Object body})> _routes = {};
  final List<RequestOptions> requests = [];

  /// [key] is `METHOD path` (path relative to the API base, without query), e.g. `GET events`.
  void on(String key, Object body, {int status = 200}) => _routes[key] = (status: status, body: body);

  @override
  Future<ResponseBody> fetch(RequestOptions options, Stream<Uint8List>? requestStream, Future<void>? cancelFuture) async {
    requests.add(options);
    final path = options.uri.path.replaceFirst(RegExp(r'^.*/api/v1/'), '');
    final route = _routes['${options.method} $path'];
    if (route == null) {
      return ResponseBody.fromString(jsonEncode({'message': 'Not found.', 'code': 'not_found'}), 404, headers: _json);
    }
    return ResponseBody.fromString(jsonEncode(route.body), route.status, headers: _json);
  }

  static const _json = {
    Headers.contentTypeHeader: ['application/json'],
  };

  @override
  void close({bool force = false}) {}
}

Map<String, Object?> eventJson({int id = 1, String slug = 'synthetic-night', String name = 'Synthetic Night', String status = 'upcoming', bool bookable = true}) => {
      'id': id,
      'slug': slug,
      'name': name,
      'status': status,
      'is_bookable': bookable,
      'is_sold_out': false,
      'starts_on': '2027-01-15',
      'start_time': '21:00',
      'ends_on': null,
      'date_label': null,
      'timezone': 'Africa/Cairo',
      'location': 'Test Venue, Cairo',
      'cover_image_url': null,
      'banner_image_url': null,
      'price_from': {'amount': '750.00', 'currency': 'EGP'},
    };

Map<String, Object?> page(List<Object?> data, {int current = 1, int last = 1}) => {
      'data': data,
      'meta': {'current_page': current, 'last_page': last, 'per_page': 12, 'total': data.length},
      'links': {},
    };

Map<String, Object?> userJson() => {
      'id': 7,
      'name': 'Test Customer',
      'email': 'customer@example.test',
      'phone': '+201000000000',
      'email_verified': true,
      'has_password': true,
      'avatar_url': null,
      'created_at': '2026-01-01T00:00:00Z',
      'stats': {'orders': 1, 'tickets': 2},
    };

Map<String, Object?> ticketJson({String id = 'tkt-uuid-1', String status = 'valid', Map<String, Object?>? qr, List<String> relationship = const ['buyer']}) => {
      'id': id,
      'ticket_type': 'General Admission',
      'holder_name': 'Test Holder',
      'status': status,
      'qr': qr ?? {'state': 'unavailable', 'reason': null},
      'relationship': relationship,
      'order_number': 'TKT-000123',
      'event': {'slug': 'synthetic-night', 'name': 'Synthetic Night', 'location': 'Test Venue, Cairo', 'starts_on': '2027-01-15', 'start_time': '21:00', 'cover_image_url': null, 'status': 'upcoming'},
      'price': {'amount': '750.00', 'currency': 'EGP'},
    };
