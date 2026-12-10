import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';

typedef FakeResponse = ({int status, Object body});

/// Routes requests to canned JSON responses, so tests exercise the real ApiClient, repositories and parsing.
class FakeApiAdapter implements HttpClientAdapter {
  final Map<String, ({int status, Object body})> _routes = {};
  final Map<String, FakeResponse Function(RequestOptions request)> _handlers = {};
  final List<RequestOptions> requests = [];

  /// When set, every request fails like a dropped connection (network-loss tests).
  bool offline = false;

  /// [key] is `METHOD path` (path relative to the API base, without query), e.g. `GET events`.
  void on(String key, Object body, {int status = 200}) {
    _handlers.remove(key);
    _routes[key] = (status: status, body: body);
  }

  /// A response computed from the request (body, headers, call count…).
  void onRequest(String key, FakeResponse Function(RequestOptions request) handler) => _handlers[key] = handler;

  List<RequestOptions> calls(String key) => requests.where((r) => '${r.method} ${r.uri.path.replaceFirst(RegExp(r'^.*/api/v1/'), '')}' == key).toList();

  @override
  Future<ResponseBody> fetch(RequestOptions options, Stream<Uint8List>? requestStream, Future<void>? cancelFuture) async {
    requests.add(options);
    if (offline) {
      throw DioException.connectionError(requestOptions: options, reason: 'offline (test)');
    }
    final path = options.uri.path.replaceFirst(RegExp(r'^.*/api/v1/'), '');
    final handler = _handlers['${options.method} $path'];
    if (handler != null) {
      final r = handler(options);
      return ResponseBody.fromString(jsonEncode(r.body), r.status, headers: _json);
    }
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

Map<String, Object?> ticketTypeJson({int id = 1, String name = 'General', String price = '750.00', bool couple = false, int max = 10, bool available = true, String? gender}) => {
      'id': id,
      'name': name,
      'status': available ? 'available' : 'sold_out',
      'is_available': available,
      'price': {'amount': price, 'currency': 'EGP'},
      'current_price': {'amount': price, 'currency': 'EGP'},
      'is_couple': couple,
      'gender': gender,
      'quantity': {'min': couple ? 2 : 1, 'max': couple ? 2 : max, 'step': couple ? 2 : 1},
    };

Map<String, Object?> eventDetailsJson({String slug = 'synthetic-night', List<Map<String, Object?>>? ticketTypes, bool approval = false}) => {
      'data': {
        ...eventJson(slug: slug),
        'description_html': '<p>Synthetic</p>',
        'description_text': 'Synthetic',
        'house_rules': <String>[],
        'gallery': <Object>[],
        'lineup': <Object>[],
        'fees': <Object>[],
        'ticket_types': ticketTypes ?? [ticketTypeJson()],
        'requires_booking_approval': approval,
        'share_url': 'http://web.test/events/$slug',
      },
    };

Map<String, Object?> orderJson({String number = 'A100', String status = 'paid'}) => {
      'order_number': number, 'status': status, 'status_label': status == 'paid' ? 'Paid' : 'Pending payment', 'status_variant': status == 'paid' ? 'success' : 'warning',
      'payment_status': {'label': 'Paid', 'variant': 'success'}, 'placed_at': '2026-12-09T10:00:00Z', 'paid_at': '2026-12-09T10:01:00Z',
      'payment_deadline_at': null, 'payment_overdue': false, 'can_pay': false,
      'event': {'slug': 'synthetic-night', 'name': 'Synthetic Night', 'location': 'Test Venue', 'starts_on': '2027-01-15'},
      'tickets_count': 1, 'people_count': 1, 'total': {'amount': '800.00', 'currency': 'EGP'},
      'pricing': {'subtotal': {'amount': '800.00', 'currency': 'EGP'}, 'discount': null, 'promo_code': null, 'fees': <Object>[], 'total': {'amount': '800.00', 'currency': 'EGP'}},
      'payment_method': 'Card', 'items': <Object>[], 'tickets': [ticketJson(id: 'a')], 'invoice_available': status == 'paid',
    };
