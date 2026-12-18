import 'dart:convert';
import 'dart:math';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter/services.dart' show rootBundle;

/// OFFLINE DEMO ONLY (`APP_ENV=demo`). A stand-in for the Laravel Mobile API that runs inside the app, so a phone can
/// show the whole app without any server. It never opens a network connection: no request leaves the device, so a demo
/// build cannot reach production, staging or a payment gateway.
///
/// - Read endpoints replay real responses recorded from the Laravel API against a local, synthetic database
///   (`assets/demo/api_snapshot.json`), so screens get the exact production response shapes.
/// - Checkout endpoints imitate the server so the booking flow can be tried end to end. The amounts here are the demo
///   server's, computed the way `CheckoutPricing` does (fees on the undiscounted subtotal, promo capped). In every
///   other build the app still never computes a price: these numbers only exist inside this fake server.
/// - Everything is in memory and resets when the app restarts.
class DemoBackend implements HttpClientAdapter {
  DemoBackend._(this._snapshot);

  static const promoCode = 'DEMO10';
  static const demoPassword = 'any password';

  static Future<DemoBackend> load() async {
    final raw = await rootBundle.loadString('assets/demo/api_snapshot.json');
    return DemoBackend._((jsonDecode(raw) as Map).cast<String, dynamic>());
  }

  /// For tests: build from an in-memory snapshot.
  factory DemoBackend.fromSnapshot(Map<String, dynamic> snapshot) => DemoBackend._(snapshot);

  final Map<String, dynamic> _snapshot;
  final _random = Random();
  final Map<String, _DemoOrder> _orders = {};
  final Map<String, bool> _prefs = {'transactional': true, 'event_reminders': true, 'marketing': false};
  final Map<String, String> _idempotency = {}; // key → order number
  Duration latency = const Duration(milliseconds: 350);

  /// Called by the demo payment sheet: what the simulated gateway reported for [orderNumber].
  void settle(String orderNumber, String outcome) {
    final order = _orders[orderNumber];
    if (order == null || order.status != 'pending_payment') return;
    switch (outcome) {
      case 'paid':
        order
          ..status = 'paid'
          ..attempt = 'paid'
          ..paidAt = DateTime.now();
        order.issueTickets(_random);
      case 'failed':
        order.attempt = 'failed';
      default:
        order.attempt = 'initiated'; // closed or left pending: the attempt stays open
    }
  }

  @override
  void close({bool force = false}) {}

  @override
  Future<ResponseBody> fetch(RequestOptions options, Stream<Uint8List>? requestStream, Future<void>? cancelFuture) async {
    await Future<void>.delayed(latency);
    final path = options.uri.path.replaceFirst(RegExp(r'^.*/api/v1/'), '');
    final q = options.uri.queryParameters;
    final body = options.data is Map ? (options.data as Map).cast<String, dynamic>() : <String, dynamic>{};
    final signedIn = (options.headers['Authorization'] as String?)?.startsWith('Bearer ') ?? false;
    final r = _route(options.method, path, q, body, signedIn, options.headers);
    return ResponseBody.fromString(jsonEncode(r.$2), r.$1, headers: {
      Headers.contentTypeHeader: ['application/json'],
    });
  }

  (int, Object) _route(String method, String path, Map<String, String> q, Map<String, dynamic> body, bool signedIn, Map<String, dynamic> headers) {
    final seg = path.split('/');
    // ------------------------------------------------------------------ public
    if (method == 'GET' && path == 'events') return _events(q);
    if (method == 'GET' && seg.length == 2 && seg[0] == 'events') return _recorded('GET $path');
    if (method == 'POST' && path == 'auth/login') {
      if ((body['password'] as String? ?? '').isEmpty) return _invalid('password', 'Enter your password.');
      return (200, _session());
    }
    if (method == 'POST' && (path == 'auth/otp/request' || path == 'auth/register')) {
      return (200, {'data': {'challenge_id': 'demo-${_random.nextInt(1 << 31)}', 'email_masked': 'demo@example.test', 'expires_in': 600, 'resend_after': 30}});
    }
    if (method == 'POST' && (path == 'auth/otp/verify' || path == 'auth/register/verify')) {
      if (!RegExp(r'^\d{6}$').hasMatch((body['code'] as String? ?? '').trim())) return _invalid('code', 'Enter the 6-digit code.');
      return (200, _session());
    }
    if (method == 'POST' && path == 'auth/password/forgot') return (200, {'message': 'Demo: no e-mail is sent.'});
    if (method == 'POST' && path == 'checkout/quote') return _quote(body);
    if (method == 'POST' && path == 'checkout/buyer') {
      final buyer = {'full_name': body['full_name'], 'email': body['email'], 'phone': body['phone']};
      if ('${body['full_name'] ?? ''}'.trim().isEmpty) return _invalid('full_name', 'Enter your full name.');
      if (!'${body['email'] ?? ''}'.contains('@')) return _invalid('email', 'Enter a valid e-mail address.');
      if (signedIn) return (200, {'data': {'status': 'ready', 'buyer': buyer}});
      return (200, {
        'data': {'status': 'verification_required', 'challenge_id': 'demo-${_random.nextInt(1 << 31)}', 'email_masked': _mask('${body['email']}'), 'expires_in': 600, 'resend_after': 30, 'buyer': buyer},
      });
    }
    // ------------------------------------------------------------------ staff scanner (synthetic)
    if (path.startsWith('staff/')) return _staff(method, path, body, headers);
    // ------------------------------------------------------------------ customer
    if (!signedIn) return (401, {'message': 'Unauthenticated.', 'code': 'unauthenticated'});
    if (method == 'POST' && path == 'auth/logout') return (200, {'message': 'Signed out.'});
    if (method == 'GET' && path == 'me') return _recorded('GET me');
    if (method == 'GET' && path == 'me/orders') return _myOrders(q['status'] ?? 'all');
    if (method == 'GET' && path == 'me/tickets') return _myTickets(q['when'] ?? 'upcoming');
    if (method == 'GET' && seg.length == 3 && seg[0] == 'me' && seg[1] == 'tickets') {
      for (final o in _orders.values) {
        for (final t in o.tickets) {
          if (t['id'] == seg[2]) return (200, {'data': o.ticketDetail(t)});
        }
      }
      return _recorded('GET $path');
    }
    // Account settings: kept in memory for the session; nothing leaves the phone, no e-mail is sent.
    if (method == 'PATCH' && path == 'me') {
      final me = ((_recorded('GET me').$2 as Map)['data'] as Map?)?.cast<String, dynamic>() ?? <String, dynamic>{};
      if ('${body['name'] ?? ''}'.trim().isEmpty) return _invalid('name', 'Enter your name.');
      return (200, {'message': 'Saved (demo).', 'data': {...me, 'name': '${body['name']}'.trim(), 'phone': body['phone']}});
    }
    if (method == 'GET' && path == 'me/notification-preferences') return (200, {'data': {..._prefs, 'push_available': false}});
    if (method == 'PUT' && path == 'me/notification-preferences') {
      for (final k in ['transactional', 'event_reminders', 'marketing']) {
        if (body[k] is bool) _prefs[k] = body[k] as bool;
      }
      return (200, {'data': {..._prefs, 'push_available': false}});
    }
    if (method == 'GET' && path == 'me/deletion-request') return (200, {'data': null});
    if (path == 'me/devices') return (200, {'message': 'Demo: no device is registered.'});
    if (path.startsWith('me/email') || path == 'me/password' || path == 'me/deletion-request' || path.endsWith('/pdf') || path.endsWith('/invoice')) {
      return (409, {'message': 'Not available in the offline demo. Nothing was changed.', 'code': 'demo_unavailable'});
    }
    if (method == 'GET' && path == 'checkout/payment-methods') return (200, {'data': {'requires_approval': false, 'methods': _methods, 'checkout_token': 'demo-routing'}});
    if (method == 'POST' && path == 'checkout/orders') return _place(body, '${headers['Idempotency-Key'] ?? ''}');
    if (seg.length >= 3 && seg[0] == 'me' && seg[1] == 'orders') {
      final order = _orders[seg[2]];
      if (seg.length == 3 && method == 'GET') return order == null ? _recorded('GET $path') : (200, {'data': order.detail()});
      if (order == null) return (404, {'message': 'Not found.', 'code': 'not_found'});
      if (seg.length == 4 && seg[3] == 'payment-methods') return (200, {'data': {'can_pay': order.canPay, 'current': order.method, 'methods': order.canPay ? _methods : []}});
      if (seg.length == 4 && seg[3] == 'payment-status') return (200, {'data': order.status_()});
      if (seg.length == 4 && seg[3] == 'payment-session' && method == 'POST') {
        if (order.status == 'paid') return (409, {'message': 'This order is already paid.', 'code': 'already_paid', 'data': order.status_()});
        if (body['payment_method'] is String) order.method = body['payment_method'] as String;
        order.attempt = 'initiated';
        return (200, {
          'data': {'url': 'https://demo.invalid/pay/${order.number}', 'expires_at': DateTime.now().add(const Duration(minutes: 10)).toIso8601String(), 'order_number': order.number, 'payment_method': order.method},
        });
      }
    }
    return (404, {'message': 'Not found.', 'code': 'not_found'});
  }

  // ---------------------------------------------------------------------- read endpoints

  (int, Object) _recorded(String key) {
    final hit = _snapshot[key];
    return hit == null ? (404, {'message': 'Not found.', 'code': 'not_found'}) : (200, hit);
  }

  (int, Object) _events(Map<String, String> q) {
    final when = q['when'] ?? 'upcoming';
    final page = int.tryParse(q['page'] ?? '1') ?? 1;
    final base = (_snapshot['GET events?when=$when&page=1&per_page=12'] as Map?)?.cast<String, dynamic>();
    var data = ((base?['data'] as List?) ?? const []).cast<Map>().toList();
    final term = (q['q'] ?? '').trim().toLowerCase();
    if (term.isNotEmpty) data = data.where((e) => '${e['name']} ${e['location']}'.toLowerCase().contains(term)).toList();
    if (page > 1) data = [];
    return (200, {'data': data, 'links': <String, Object?>{}, 'meta': {'current_page': page, 'last_page': 1, 'per_page': 12, 'total': data.length}});
  }

  (int, Object) _myOrders(String status) {
    final recorded = (_snapshot['GET me/orders?status=$status&page=1'] as Map?)?.cast<String, dynamic>();
    final mine = _orders.values.toList().reversed.where((o) => status == 'all' || o.filter == status).map((o) => o.summary());
    final data = [...mine, ...((recorded?['data'] as List?) ?? const [])];
    return (200, {'data': data, 'links': <String, Object?>{}, 'meta': {'current_page': 1, 'last_page': 1, 'per_page': 12, 'total': data.length}});
  }

  (int, Object) _myTickets(String when) {
    final recorded = (_snapshot['GET me/tickets?when=$when'] as Map?)?.cast<String, dynamic>();
    final mine = when == 'past' ? const <Map<String, Object?>>[] : _orders.values.expand((o) => o.tickets);
    return (200, {'data': [...mine, ...((recorded?['data'] as List?) ?? const [])]});
  }

  // ---------------------------------------------------------------------- checkout

  Map<String, dynamic>? _event(String slug) => ((_snapshot['GET events/$slug'] as Map?)?['data'] as Map?)?.cast<String, dynamic>();

  /// Returns either an error response or the quote payload.
  (int, Object) _quote(Map<String, dynamic> body) {
    final event = _event('${body['event']}');
    if (event == null || event['is_bookable'] != true) {
      return (409, {'message': 'This event is not available for booking.', 'code': 'selection_unavailable', 'errors': {'event': ['This event is not available for booking.']}});
    }
    final types = {for (final t in (event['ticket_types'] as List).cast<Map>()) t['id'] as int: t.cast<String, dynamic>()};
    final lines = <Map<String, Object?>>[];
    final holders = <Map<String, Object?>>[];
    var subtotal = 0.0;
    for (final item in ((body['items'] as List?) ?? const []).cast<Map>()) {
      final type = types[item['ticket_type_id']];
      final qty = (item['quantity'] as num?)?.toInt() ?? 0;
      if (qty == 0) continue;
      final max = ((type?['quantity'] as Map?)?['max'] as num?)?.toInt() ?? 0;
      if (type == null || type['is_available'] != true || qty > max || (type['is_couple'] == true && qty.isOdd)) {
        return (409, {'message': '${type?['name'] ?? 'This ticket'} is not available in that quantity.', 'code': 'selection_unavailable', 'errors': {'items': ['Not available.']}});
      }
      final unit = double.parse((type['current_price'] as Map)['amount'] as String);
      lines.add({'ticket_type_id': type['id'], 'name': type['name'], 'quantity': qty, 'unit_price': _m(unit), 'total': _m(unit * qty), 'is_couple': type['is_couple']});
      for (var i = 0; i < qty; i++) {
        holders.add({
          'index': holders.length, 'ticket_type_id': type['id'], 'ticket_name': type['name'], 'is_couple': type['is_couple'],
          'position': type['is_couple'] == true ? i % 2 + 1 : i + 1, 'fixed_gender': type['gender'],
        });
      }
      subtotal += unit * qty;
    }
    if (lines.isEmpty) return _invalid('items', 'Choose at least one ticket.');
    final code = (body['promo_code'] as String?)?.trim().toUpperCase();
    if (code != null && code.isNotEmpty && code != promoCode) return _invalid('promo_code', 'This promo code is not valid. (Demo code: $promoCode)');
    final discount = code == promoCode ? min(subtotal, (subtotal * 0.10 * 100).round() / 100) : 0.0;
    final fees = <Map<String, Object?>>[];
    for (final fee in ((event['fees'] as List?) ?? const []).cast<Map>()) {
      final pct = fee['type'] == 'percentage';
      final value = (fee['value'] as num).toDouble();
      final amount = pct ? (subtotal * value).round() / 100 : value;
      fees.add({'name': fee['name'], 'type': pct ? 'percentage' : 'fixed', 'rate': pct ? value : null, 'amount': _m(amount)});
    }
    final feesTotal = fees.fold<double>(0, (s, f) => s + double.parse((f['amount'] as Map)['amount'] as String));
    return (200, {
      'data': {
        'event': {'slug': event['slug'], 'name': event['name'], 'requires_approval': event['requires_booking_approval'] == true},
        'lines': lines, 'holders': holders, 'people': holders.length,
        'subtotal': _m(subtotal), 'discount': discount > 0 ? _m(discount) : null,
        'promo': discount > 0 ? {'code': promoCode, 'discount': _m(discount)} : null,
        'fees': fees, 'fees_total': _m(feesTotal), 'total': _m(subtotal - discount + feesTotal), 'currency': 'EGP',
        'quoted_at': DateTime.now().toIso8601String(), 'price_valid_until': null,
      },
    });
  }

  (int, Object) _place(Map<String, dynamic> body, String key) {
    if (!RegExp(r'^[A-Za-z0-9_\-]{16,100}$').hasMatch(key)) {
      return (400, {'message': 'Send a unique Idempotency-Key header.', 'code': 'idempotency_key_required'});
    }
    final existing = _idempotency[key];
    if (existing != null) return (200, {'data': {'order': _orders[existing]!.detail(), 'next_action': 'pay', 'replayed': true}});
    final quote = _quote(body);
    if (quote.$1 != 200) return quote;
    final data = ((quote.$2 as Map)['data'] as Map).cast<String, dynamic>();
    final total = double.parse((data['total'] as Map)['amount'] as String);
    if ((double.tryParse('${body['expected_total']}') ?? -1) != total) {
      return (409, {'message': 'The price changed. Please review your order.', 'code': 'price_changed'});
    }
    final attendees = ((body['attendees'] as List?) ?? const []).cast<Map>();
    if (attendees.length != (data['people'] as int) || attendees.any((a) => '${a['name'] ?? ''}'.trim().isEmpty)) {
      return _invalid('attendees', 'Please fill attendee data for all selected tickets.');
    }
    final number = '9${(10000000 + _random.nextInt(89999999))}';
    final order = _DemoOrder(
      number: number, event: _event('${body['event']}')!, quote: data,
      buyer: (body['buyer'] as Map).cast<String, dynamic>(), attendees: attendees,
      method: (body['payment_method'] as String?) ?? 'demo_card',
    );
    _orders[number] = order;
    _idempotency[key] = number;
    return (201, {'data': {'order': order.detail(), 'next_action': 'pay', 'replayed': false}});
  }

  // ---------------------------------------------------------------------- helpers

  Map<String, Object?> _session() => {
        'data': {'token': 'demo|${_random.nextInt(1 << 31)}', 'token_type': 'Bearer', 'expires_at': null, 'user': (_snapshot['GET me'] as Map)['data']},
      };

  // ---------------------------------------------------------------- staff scanner demo
  // Synthetic door data only: made-up events and tickets DEMO-0001…DEMO-0040 (event 9001) and DEMO-9001 (event 9002).
  // No request leaves the phone; nothing here is a real admission.
  static const _demoStaffToken = 'demo-staff-token';
  final List<Map<String, dynamic>> _staffLog = [];
  late final Map<String, Map<String, dynamic>> _staffTickets = {
    for (var i = 1; i <= 40; i++)
      'DEMO-${i.toString().padLeft(4, '0')}': {
        'event': 9001,
        'status': i == 3 ? 'canceled' : (i <= 2 ? 'checked_in' : 'not_checked_in'),
        'refunded': i == 4,
        'holder': 'Demo Guest $i',
        'type': i.isEven ? 'Standard' : 'VIP',
        'checked_in_at': i <= 2 ? DateTime.now().subtract(Duration(minutes: 30 - i)) : null,
      },
    'DEMO-9001': {'event': 9002, 'status': 'not_checked_in', 'refunded': false, 'holder': 'Demo Guest X', 'type': 'Standard', 'checked_in_at': null},
  };
  static const _staffEvents = [
    {'id': 9001, 'name': 'DEMO — Synthetic Night', 'date': '2026-12-31', 'time': '21:00', 'location': 'Demo Hall'},
    {'id': 9002, 'name': 'DEMO — Second Stage', 'date': '2027-01-07', 'time': '20:00', 'location': 'Demo Garden'},
  ];

  (int, Object) _staff(String method, String path, Map<String, dynamic> body, Map<String, dynamic> headers) {
    if (method == 'POST' && path == 'staff/auth/login') {
      if ('${body['login'] ?? ''}'.trim().isEmpty || '${body['password'] ?? ''}'.isEmpty) return _invalid('login', 'Enter your staff login.');
      return (200, {'data': {'token': _demoStaffToken, 'token_type': 'Bearer', 'expires_at': DateTime.now().add(const Duration(hours: 12)).toIso8601String(), 'staff': {'name': 'Demo Door Staff'}}});
    }
    if (headers['Authorization'] != 'Bearer $_demoStaffToken') return (401, {'message': 'Unauthenticated.', 'code': 'unauthenticated'});
    final seg = path.split('/');
    if (method == 'POST' && path == 'staff/auth/logout') return (200, {'data': {'signed_out': true}});
    if (method == 'GET' && path == 'staff/me') {
      return (200, {'data': {'name': 'Demo Door Staff', 'events': _staffEvents, 'token_expires_at': DateTime.now().add(const Duration(hours: 12)).toIso8601String()}});
    }
    final eventId = seg.length >= 4 && seg[1] == 'events' ? int.tryParse(seg[2]) : null;
    if (eventId == null || !_staffEvents.any((e) => e['id'] == eventId)) return (403, {'message': 'You may not scan for this event.', 'code': 'event_not_permitted'});
    if (method == 'GET' && seg[3] == 'summary') {
      final mine = _staffTickets.values.where((t) => t['event'] == eventId);
      int count(bool Function(Map<String, dynamic>) f) => mine.where(f).length;
      final log = _staffLog.where((l) => l['event'] == eventId).toList().reversed.toList();
      return (200, {
        'data': {
          'event': _staffEvents.firstWhere((e) => e['id'] == eventId),
          'counts': {
            'checked_in': count((t) => t['status'] == 'checked_in'),
            'remaining': count((t) => t['status'] == 'not_checked_in'),
            'canceled': count((t) => t['status'] == 'canceled' && t['refunded'] != true),
            'refunded': count((t) => t['refunded'] == true),
            'rejected_scans': log.where((l) => l['result'] != 'admitted').length,
          },
          'recent': [
            for (final l in log.take(20)) {'id': l['id'], 'at': (l['at'] as DateTime).toIso8601String(), 'result': l['result'], 'ticket_number': l['ticket_number'], 'by_me': true},
          ],
          'recent_meta': {'page': 1, 'per_page': 20, 'last_page': 1, 'total': log.length},
          'counted_at': DateTime.now().toIso8601String(),
        },
      });
    }
    // Two steps, as on the server: "lookup" changes nothing; "check-in" admits a ticket that is still not checked in.
    if (method == 'POST' && (seg[3] == 'lookup' || seg[3] == 'check-in')) {
      final checkIn = seg[3] == 'check-in';
      final code = '${body['code'] ?? ''}'.trim().toUpperCase();
      final t = _staffTickets[code];
      String result;
      if (t == null) {
        result = 'not_found';
      } else if (t['event'] != eventId) {
        result = 'wrong_event';
      } else if (t['refunded'] == true) {
        result = 'refunded';
      } else if (t['status'] == 'canceled') {
        result = 'canceled';
      } else if (t['status'] == 'checked_in') {
        result = 'already_checked_in';
      } else if (!checkIn) {
        result = 'ready';
      } else {
        t['status'] = 'checked_in';
        t['checked_in_at'] = DateTime.now();
        result = 'admitted';
      }
      if (result != 'not_found' && result != 'ready') {
        _staffLog.add({'id': _staffLog.length + 1, 'event': eventId, 'result': result, 'ticket_number': code, 'at': DateTime.now()});
      }
      final event = t == null ? null : _staffEvents.firstWhere((e) => e['id'] == t['event']);
      return (200, {
        'data': {
          'result': result,
          'admitted': result == 'admitted',
          'can_check_in': result == 'ready',
          'ticket': t == null
              ? null
              : result == 'wrong_event'
                  ? {'ticket_number': code, 'event_name': event!['name']}
                  : {
                      'ticket_number': code,
                      'holder_name': t['holder'],
                      'ticket_type': t['type'],
                      'event_name': event!['name'],
                      'status': t['refunded'] == true ? 'refunded' : t['status'],
                      'checked_in_at': (t['checked_in_at'] as DateTime?)?.toIso8601String(),
                      'refund_note': t['refunded'] == true ? 'Refunded (demo).' : null,
                    },
        },
      });
    }
    return (404, {'message': 'Not found.', 'code': 'not_found'});
  }

  static (int, Object) _invalid(String field, String message) => (422, {'message': message, 'code': 'validation_failed', 'errors': {field: [message]}});

  static String _mask(String email) {
    final at = email.indexOf('@');
    return at < 2 ? email : '${email[0]}${'•' * (at - 1)}${email.substring(at)}';
  }

  static const _methods = [
    {'code': 'demo_card', 'name': 'Card (demo — no real payment)', 'description': 'Simulated in the app', 'is_default': true},
    {'code': 'demo_wallet', 'name': 'Mobile wallet (demo)', 'description': null, 'is_default': false},
  ];
}

Map<String, String> _m(double v) => {'amount': v.toStringAsFixed(2), 'currency': 'EGP'};

class _DemoOrder {
  _DemoOrder({required this.number, required this.event, required this.quote, required this.buyer, required this.attendees, required this.method})
      : placedAt = DateTime.now();

  final String number;
  final Map<String, dynamic> event;
  final Map<String, dynamic> quote;
  final Map<String, dynamic> buyer;
  final List<Map> attendees;
  final DateTime placedAt;
  String method;
  String status = 'pending_payment';
  String? attempt; // null (none), initiated, failed, paid
  DateTime? paidAt;
  final List<Map<String, Object?>> tickets = [];

  DateTime get deadline => placedAt.add(const Duration(minutes: 30));
  bool get canPay => status == 'pending_payment' && deadline.isAfter(DateTime.now());
  String get filter => status == 'paid' ? 'paid' : attempt == 'failed' ? 'failed' : 'pending';

  Map<String, Object?> get _eventRef => {
        for (final k in ['id', 'slug', 'name', 'status', 'starts_on', 'start_time', 'ends_on', 'date_label', 'location', 'cover_image_url']) k: event[k],
      };

  void issueTickets(Random random) {
    final holders = (quote['holders'] as List).cast<Map>();
    for (var i = 0; i < holders.length; i++) {
      final line = (quote['lines'] as List).cast<Map>().firstWhere((l) => l['ticket_type_id'] == holders[i]['ticket_type_id']);
      tickets.add({
        'id': 'demo-${random.nextInt(1 << 31).toRadixString(16)}-$i',
        'ticket_type': holders[i]['ticket_name'], 'holder_name': attendees[i]['name'], 'status': 'valid', 'checked_in_at': null,
        'relationship': ['buyer'], 'order_number': number, 'price': line['unit_price'], 'event': _eventRef,
        'qr': {'state': 'visible', 'reason': null, 'available_at': null}, 'issued_at': DateTime.now().toIso8601String(),
        'holder_email': attendees[i]['email'], 'payload': 'DEMO-$number-$i',
      });
    }
  }

  Map<String, Object?> ticketDetail(Map<String, Object?> t) => {
        ...({...t}..remove('payload')),
        'qr': {'state': 'visible', 'reason': null, 'available_at': null, 'payload': 'DEMO-$number-${tickets.indexOf(t)}', 'format': 'qr_code'},
      };

  String get _state => status == 'paid' ? 'paid' : attempt == 'failed' ? 'failed' : attempt == null ? 'unpaid' : 'pending';

  Map<String, Object?> status_() => {
        'order_number': number, 'state': _state, 'order_status': status, 'tickets_ready': tickets.isNotEmpty,
        'payment_deadline_at': deadline.toIso8601String(), 'can_pay': canPay, 'poll_after_seconds': _state == 'pending' ? 3 : null,
        'checked_at': DateTime.now().toIso8601String(),
      };

  Map<String, Object?> summary() {
    final paid = status == 'paid';
    final failed = attempt == 'failed' && !paid;
    return {
      'order_number': number, 'status': status,
      'status_label': paid ? 'Paid' : failed ? 'Payment failed' : 'Awaiting payment',
      'status_variant': paid ? 'success' : failed ? 'danger' : 'warning',
      'payment_status': {'label': paid ? 'Paid' : failed ? 'Failed' : 'Pending', 'variant': paid ? 'success' : failed ? 'danger' : 'warning'},
      'placed_at': placedAt.toIso8601String(), 'paid_at': paidAt?.toIso8601String(),
      'payment_deadline_at': paid ? null : deadline.toIso8601String(), 'payment_overdue': false, 'can_pay': canPay,
      'event': _eventRef, 'tickets_count': (quote['people'] as int), 'people_count': quote['people'], 'total': quote['total'],
    };
  }

  Map<String, Object?> detail() {
    final holders = (quote['holders'] as List).cast<Map>();
    return {
      ...summary(),
      'pricing': {
        'subtotal': quote['subtotal'], 'discount': quote['discount'], 'promo_code': (quote['promo'] as Map?)?['code'],
        'fees': [for (final f in (quote['fees'] as List).cast<Map>()) {'name': f['name'], 'amount': f['amount'], 'derived': false}],
        'total': quote['total'],
      },
      'payment_method': method == 'demo_wallet' ? 'Mobile wallet (demo)' : 'Card (demo)',
      'items': [
        for (var i = 0; i < holders.length; i++)
          {
            'ticket_type': holders[i]['ticket_name'], 'quantity': 1,
            'unit_price': (quote['lines'] as List).cast<Map>().firstWhere((l) => l['ticket_type_id'] == holders[i]['ticket_type_id'])['unit_price'],
            'line_total': (quote['lines'] as List).cast<Map>().firstWhere((l) => l['ticket_type_id'] == holders[i]['ticket_type_id'])['unit_price'],
            'holder': {'name': attendees[i]['name'], 'email': attendees[i]['email'], 'phone': attendees[i]['phone']},
          },
      ],
      'tickets': [for (final t in tickets) {...t}..remove('payload')],
      'invoice_available': false,
    };
  }
}
