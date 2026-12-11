import '../../../core/network/api_client.dart';
import 'checkout_models.dart';

/// `/checkout/*` and `/me/orders/{n}/payment-*`. The repository never computes money and never stores payment data.
class CheckoutRepository {
  const CheckoutRepository(this._api);

  final ApiClient _api;

  static List<Map<String, dynamic>> items(Map<int, int> quantities) => [
    for (final e in quantities.entries)
      if (e.value > 0) {'ticket_type_id': e.key, 'quantity': e.value},
  ];

  Future<Quote> quote({required String eventSlug, required Map<int, int> quantities, String? promoCode}) async {
    final json = await _api.post(
      'checkout/quote',
      body: {'event': eventSlug, 'items': items(quantities), if (promoCode != null && promoCode.trim().isNotEmpty) 'promo_code': promoCode.trim()},
    );
    return Quote.fromJson((json['data'] as Map).cast());
  }

  Future<BuyerCheck> checkBuyer(BuyerInfo buyer) async => BuyerCheck.fromJson(await _api.post('checkout/buyer', body: buyer.toJson()));

  Future<PaymentMethods> paymentMethods({required String eventSlug, String? checkoutToken}) async =>
      PaymentMethods.fromJson(await _api.get('checkout/payment-methods', query: {'event': eventSlug, 'checkout_token': checkoutToken}));

  Future<PlacedOrder> placeOrder({
    required String idempotencyKey,
    required String eventSlug,
    required Map<int, int> quantities,
    required BuyerInfo buyer,
    required List<AttendeeInfo> attendees,
    required String expectedTotal,
    String? promoCode,
    String? paymentMethod,
    String? checkoutToken,
  }) async {
    final json = await _api.post(
      'checkout/orders',
      body: {
        'event': eventSlug,
        'items': items(quantities),
        if (promoCode != null && promoCode.isNotEmpty) 'promo_code': promoCode,
        'buyer': buyer.toJson(),
        'attendees': attendees.map((a) => a.toJson()).toList(),
        'payment_method': ?paymentMethod,
        'expected_total': expectedTotal,
        'checkout_token': ?checkoutToken,
      },
      headers: {'Idempotency-Key': idempotencyKey},
    );
    return PlacedOrder.fromJson(json);
  }

  Future<List<PaymentMethodOption>> orderPaymentMethods(String orderNumber) async {
    final json = await _api.get('me/orders/${Uri.encodeComponent(orderNumber)}/payment-methods');
    final data = (json['data'] as Map).cast<String, dynamic>();
    return ((data['methods'] as List?) ?? const []).map((e) => PaymentMethodOption.fromJson((e as Map).cast())).toList();
  }

  Future<PaymentSession> paymentSession(String orderNumber, {String? paymentMethod}) async =>
      PaymentSession.fromJson(await _api.post('me/orders/${Uri.encodeComponent(orderNumber)}/payment-session', body: {'payment_method': ?paymentMethod}));

  Future<PaymentStatus> paymentStatus(String orderNumber) async =>
      PaymentStatus.fromJson(await _api.get('me/orders/${Uri.encodeComponent(orderNumber)}/payment-status'));
}
