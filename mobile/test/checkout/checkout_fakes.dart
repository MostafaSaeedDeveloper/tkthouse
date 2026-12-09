import 'package:dio/dio.dart';

import '../support/fake_api.dart';

/// A small stand-in for the Laravel checkout endpoints. It only echoes canned server answers — prices here are fixtures,
/// never something the app computes — so tests can check that the app SHOWS what the server says.
class FakeCheckoutServer {
  FakeCheckoutServer(this.api, {this.slug = 'synthetic-night'}) {
    api.onRequest('POST checkout/quote', _quote);
    api.on('POST checkout/buyer', {
      'data': {'status': 'verification_required', 'challenge_id': 'chal-123', 'email_masked': 'gu***@mail.test', 'expires_in': 600, 'resend_after': 30},
    });
    api.on('POST auth/otp/verify', {
      'data': {'token': '1|tkt_test', 'token_type': 'Bearer', 'expires_at': null, 'user': userJson()},
    });
    api.on('GET me', {'data': userJson()});
    api.onRequest('GET checkout/payment-methods', (_) => (status: 200, body: {'data': {'requires_approval': false, 'methods': methods, 'checkout_token': null}}));
    api.onRequest('POST checkout/orders', _order);
    api.onRequest('POST me/orders/$orderNumber/payment-session', (_) {
      sessions++;
      return (status: 200, body: {'data': {'url': 'http://web.test/app/pay/$orderNumber?nonce=n$sessions&signature=s', 'expires_at': '2030-01-01T00:00:00Z', 'order_number': orderNumber, 'payment_method': 'fake_card'}});
    });
    api.onRequest('GET me/orders/$orderNumber/payment-status', (_) {
      statusChecks++;
      return (status: 200, body: {'data': {'order_number': orderNumber, 'state': paymentState, 'order_status': paymentState == 'paid' ? 'paid' : 'pending_payment', 'tickets_ready': paymentState == 'paid', 'can_pay': paymentState != 'paid', 'payment_deadline_at': '2030-01-01T10:00:00Z', 'poll_after_seconds': paymentState == 'pending' ? 3 : null}});
    });
    api.on('GET me/orders/$orderNumber', {
      'data': {
        'order_number': orderNumber, 'status': 'paid', 'status_label': 'Paid', 'status_variant': 'success',
        'payment_status': {'label': 'Paid', 'variant': 'success'}, 'placed_at': '2026-12-09T10:00:00Z', 'paid_at': '2026-12-09T10:01:00Z',
        'payment_deadline_at': null, 'payment_overdue': false, 'can_pay': false,
        'event': {'slug': slug, 'name': 'Synthetic Night', 'location': 'Test Venue', 'starts_on': '2027-01-15'},
        'tickets_count': 2, 'people_count': 2, 'total': {'amount': '1600.00', 'currency': 'EGP'},
        'pricing': {'subtotal': {'amount': '1500.00', 'currency': 'EGP'}, 'discount': null, 'promo_code': null, 'fees': <Object>[], 'total': {'amount': '1600.00', 'currency': 'EGP'}},
        'payment_method': 'Card', 'items': <Object>[], 'tickets': [ticketJson(id: 'a'), ticketJson(id: 'b')], 'invoice_available': false,
      },
    });
  }

  final FakeApiAdapter api;
  final String slug;
  String orderNumber = '2612090001';
  String paymentState = 'unpaid';
  int sessions = 0;
  int statusChecks = 0;
  List<Map<String, Object?>> methods = [
    {'code': 'fake_card', 'name': 'Card', 'description': 'Visa / Mastercard', 'is_default': true},
    {'code': 'fake_wallet', 'name': 'Wallet', 'description': null, 'is_default': false},
  ];

  /// Valid promo codes and their fixed discount (server-side fixture).
  Map<String, double> promos = {'SAVE100': 100};

  /// Next answers for POST checkout/orders (consumed in order); afterwards: success.
  final List<FakeResponse> orderAnswers = [];
  final List<String> idempotencyKeys = [];

  FakeResponse _quote(RequestOptions r) {
    final body = (r.data as Map).cast<String, dynamic>();
    final items = (body['items'] as List).cast<Map>();
    final promo = (body['promo_code'] as String?)?.toUpperCase();
    if (promo != null && !promos.containsKey(promo)) {
      return (status: 422, body: {'message': 'Promo code is invalid.', 'code': 'validation_failed', 'errors': {'promo_code': ['Promo code is invalid.']}});
    }
    var people = 0;
    var subtotal = 0.0;
    final lines = <Map<String, Object?>>[];
    final holders = <Map<String, Object?>>[];
    for (final item in items) {
      final id = item['ticket_type_id'] as int;
      final qty = item['quantity'] as int;
      final unit = id == 2 ? 1200.0 : 750.0;
      lines.add({'ticket_type_id': id, 'name': id == 2 ? 'Couple' : 'General', 'quantity': qty, 'unit_price': _m(unit), 'total': _m(unit * qty), 'is_couple': id == 2});
      for (var i = 0; i < qty; i++) {
        holders.add({'index': people, 'ticket_type_id': id, 'ticket_name': id == 2 ? 'Couple' : 'General', 'is_couple': id == 2, 'position': i + 1, 'fixed_gender': null});
        people++;
      }
      subtotal += unit * qty;
    }
    final discount = promo == null ? 0.0 : promos[promo]!;
    const fee = 100.0;
    return (
      status: 200,
      body: {
        'data': {
          'event': {'slug': slug, 'name': 'Synthetic Night', 'requires_approval': false},
          'lines': lines, 'holders': holders, 'people': people,
          'subtotal': _m(subtotal), 'discount': discount > 0 ? _m(discount) : null,
          'promo': promo == null ? null : {'code': promo, 'discount': _m(discount)},
          'fees': [{'name': 'Service fee', 'type': 'fixed', 'rate': null, 'amount': _m(fee)}],
          'fees_total': _m(fee), 'total': _m(subtotal - discount + fee), 'currency': 'EGP',
          'quoted_at': '2026-12-09T10:00:00Z', 'price_valid_until': null,
        },
      },
    );
  }

  FakeResponse _order(RequestOptions r) {
    idempotencyKeys.add('${r.headers['Idempotency-Key']}');
    if (orderAnswers.isNotEmpty) return orderAnswers.removeAt(0);
    return (
      status: 201,
      body: {
        'data': {
          'order': {'order_number': orderNumber, 'status': 'pending_payment', 'total': _m(1600)},
          'next_action': 'pay',
          'replayed': false,
        },
      },
    );
  }

  static Map<String, String> _m(double v) => {'amount': v.toStringAsFixed(2), 'currency': 'EGP'};
}
