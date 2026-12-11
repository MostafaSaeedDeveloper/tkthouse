import '../../../core/format/formatters.dart';

/// Server quote from `POST /checkout/quote`. Every amount is computed by Laravel; the app only displays it.
class Quote {
  const Quote({
    required this.eventSlug,
    required this.eventName,
    required this.requiresApproval,
    required this.lines,
    required this.holders,
    required this.people,
    required this.subtotal,
    required this.fees,
    required this.feesTotal,
    required this.total,
    this.discount,
    this.promoCode,
    this.priceValidUntil,
  });

  factory Quote.fromJson(Map<String, dynamic> json) {
    final event = (json['event'] as Map).cast<String, dynamic>();
    final promo = json['promo'] as Map?;
    return Quote(
      eventSlug: event['slug'] as String,
      eventName: event['name'] as String? ?? '',
      requiresApproval: event['requires_approval'] as bool? ?? false,
      lines: ((json['lines'] as List?) ?? const []).map((e) => QuoteLine.fromJson((e as Map).cast())).toList(),
      holders: ((json['holders'] as List?) ?? const []).map((e) => HolderSlot.fromJson((e as Map).cast())).toList(),
      people: (json['people'] as num?)?.toInt() ?? 0,
      subtotal: Money.fromJson(json['subtotal'])!,
      discount: Money.fromJson(json['discount']),
      promoCode: promo?['code'] as String?,
      fees: ((json['fees'] as List?) ?? const []).map((e) => FeeLine.fromJson((e as Map).cast())).toList(),
      feesTotal: Money.fromJson(json['fees_total'])!,
      total: Money.fromJson(json['total'])!,
      priceValidUntil: DateTime.tryParse('${json['price_valid_until']}'),
    );
  }

  final String eventSlug;
  final String eventName;
  final bool requiresApproval;
  final List<QuoteLine> lines;
  final List<HolderSlot> holders;
  final int people;
  final Money subtotal;
  final Money? discount;
  final String? promoCode;
  final List<FeeLine> fees;
  final Money feesTotal;
  final Money total;
  final DateTime? priceValidUntil;
}

class QuoteLine {
  const QuoteLine({
    required this.ticketTypeId,
    required this.name,
    required this.quantity,
    required this.unitPrice,
    required this.total,
    required this.isCouple,
  });

  factory QuoteLine.fromJson(Map<String, dynamic> json) => QuoteLine(
    ticketTypeId: (json['ticket_type_id'] as num).toInt(),
    name: json['name'] as String? ?? '',
    quantity: (json['quantity'] as num?)?.toInt() ?? 0,
    unitPrice: Money.fromJson(json['unit_price'])!,
    total: Money.fromJson(json['total'])!,
    isCouple: json['is_couple'] as bool? ?? false,
  );

  final int ticketTypeId;
  final String name;
  final int quantity;
  final Money unitPrice;
  final Money total;
  final bool isCouple;
}

/// One ticket that needs a holder, in the order the server expects the attendees.
class HolderSlot {
  const HolderSlot({
    required this.index,
    required this.ticketTypeId,
    required this.ticketName,
    required this.isCouple,
    required this.position,
    this.fixedGender,
  });

  factory HolderSlot.fromJson(Map<String, dynamic> json) => HolderSlot(
    index: (json['index'] as num).toInt(),
    ticketTypeId: (json['ticket_type_id'] as num).toInt(),
    ticketName: json['ticket_name'] as String? ?? '',
    isCouple: json['is_couple'] as bool? ?? false,
    position: (json['position'] as num?)?.toInt() ?? 1,
    fixedGender: json['fixed_gender'] as String?,
  );

  final int index;
  final int ticketTypeId;
  final String ticketName;
  final bool isCouple;
  final int position;
  final String? fixedGender;
}

class FeeLine {
  const FeeLine({required this.name, required this.amount, this.rate});

  factory FeeLine.fromJson(Map<String, dynamic> json) =>
      FeeLine(name: json['name'] as String? ?? '', amount: Money.fromJson(json['amount'])!, rate: (json['rate'] as num?)?.toDouble());

  final String name;
  final Money amount;
  final double? rate;
}

/// Buyer contact as typed (and later as confirmed by the server).
class BuyerInfo {
  const BuyerInfo({this.fullName = '', this.email = '', this.phone = ''});

  factory BuyerInfo.fromJson(Map<String, dynamic> json) =>
      BuyerInfo(fullName: json['full_name'] as String? ?? '', email: json['email'] as String? ?? '', phone: json['phone'] as String? ?? '');

  final String fullName;
  final String email;
  final String phone;

  Map<String, dynamic> toJson() => {'full_name': fullName.trim(), 'email': email.trim(), 'phone': phone.trim()};

  BuyerInfo copyWith({String? fullName, String? email, String? phone}) =>
      BuyerInfo(fullName: fullName ?? this.fullName, email: email ?? this.email, phone: phone ?? this.phone);
}

class AttendeeInfo {
  const AttendeeInfo({this.name = '', this.email = '', this.phone = '', this.gender = '', this.socialProfile = ''});

  factory AttendeeInfo.fromJson(Map<String, dynamic> json) => AttendeeInfo(
    name: json['name'] as String? ?? '',
    email: json['email'] as String? ?? '',
    phone: json['phone'] as String? ?? '',
    gender: json['gender'] as String? ?? '',
    socialProfile: json['social_profile'] as String? ?? '',
  );

  final String name;
  final String email;
  final String phone;
  final String gender;
  final String socialProfile;

  Map<String, dynamic> toJson() => {
    'name': name.trim(),
    'email': email.trim(),
    'phone': phone.trim(),
    'gender': gender,
    'social_profile': socialProfile.trim(),
  };

  AttendeeInfo copyWith({String? name, String? email, String? phone, String? gender, String? socialProfile}) => AttendeeInfo(
    name: name ?? this.name,
    email: email ?? this.email,
    phone: phone ?? this.phone,
    gender: gender ?? this.gender,
    socialProfile: socialProfile ?? this.socialProfile,
  );
}

/// `POST /checkout/buyer`: either ready (signed in) or an e-mail code is needed (guest).
class BuyerCheck {
  const BuyerCheck({required this.ready, this.challengeId, this.emailMasked, this.resendAfterSeconds = 30, this.buyer});

  factory BuyerCheck.fromJson(Map<String, dynamic> json) {
    final data = (json['data'] as Map).cast<String, dynamic>();
    return BuyerCheck(
      ready: data['status'] == 'ready',
      challengeId: data['challenge_id'] as String?,
      emailMasked: data['email_masked'] as String?,
      resendAfterSeconds: (data['resend_after'] as num?)?.toInt() ?? 30,
      buyer: data['buyer'] is Map ? BuyerInfo.fromJson((data['buyer'] as Map).cast()) : null,
    );
  }

  final bool ready;
  final String? challengeId;
  final String? emailMasked;
  final int resendAfterSeconds;
  final BuyerInfo? buyer;
}

class PaymentMethodOption {
  const PaymentMethodOption({required this.code, required this.name, this.description, this.isDefault = false});

  factory PaymentMethodOption.fromJson(Map<String, dynamic> json) => PaymentMethodOption(
    code: json['code'] as String,
    name: json['name'] as String? ?? '',
    description: json['description'] as String?,
    isDefault: json['is_default'] as bool? ?? false,
  );

  final String code;
  final String name;
  final String? description;
  final bool isDefault;
}

class PaymentMethods {
  const PaymentMethods({required this.requiresApproval, required this.methods, this.checkoutToken});

  factory PaymentMethods.fromJson(Map<String, dynamic> json) {
    final data = (json['data'] as Map).cast<String, dynamic>();
    return PaymentMethods(
      requiresApproval: data['requires_approval'] as bool? ?? false,
      methods: ((data['methods'] as List?) ?? const []).map((e) => PaymentMethodOption.fromJson((e as Map).cast())).toList(),
      checkoutToken: data['checkout_token'] as String?,
    );
  }

  final bool requiresApproval;
  final List<PaymentMethodOption> methods;
  final String? checkoutToken;
}

enum NextAction { pay, awaitApproval, none }

class PlacedOrder {
  const PlacedOrder({required this.orderNumber, required this.status, required this.nextAction, required this.total, required this.replayed});

  factory PlacedOrder.fromJson(Map<String, dynamic> json) {
    final data = (json['data'] as Map).cast<String, dynamic>();
    final order = (data['order'] as Map).cast<String, dynamic>();
    return PlacedOrder(
      orderNumber: order['order_number'] as String,
      status: order['status'] as String? ?? '',
      total: Money.fromJson(order['total']),
      replayed: data['replayed'] as bool? ?? false,
      nextAction: switch (data['next_action']) {
        'pay' => NextAction.pay,
        'await_approval' => NextAction.awaitApproval,
        _ => NextAction.none,
      },
    );
  }

  final String orderNumber;
  final String status;
  final NextAction nextAction;
  final Money? total;
  final bool replayed;
}

class PaymentSession {
  const PaymentSession({required this.url, required this.expiresAt});

  factory PaymentSession.fromJson(Map<String, dynamic> json) {
    final data = (json['data'] as Map).cast<String, dynamic>();
    return PaymentSession(url: Uri.parse(data['url'] as String), expiresAt: DateTime.tryParse('${data['expires_at']}'));
  }

  final Uri url;
  final DateTime? expiresAt;
}

/// Website confirmation states (CheckoutController::confirmationState), verified by the server with the gateway.
enum PaymentState { paid, review, closed, failed, unpaid, pending, other }

class PaymentStatus {
  const PaymentStatus({
    required this.orderNumber,
    required this.state,
    required this.orderStatus,
    required this.ticketsReady,
    required this.canPay,
    this.pollAfterSeconds,
    this.deadline,
  });

  factory PaymentStatus.fromJson(Map<String, dynamic> json) {
    final data = (json['data'] as Map).cast<String, dynamic>();
    return PaymentStatus(
      orderNumber: data['order_number'] as String,
      state: PaymentState.values.firstWhere((s) => s.name == data['state'], orElse: () => PaymentState.other),
      orderStatus: data['order_status'] as String? ?? '',
      ticketsReady: data['tickets_ready'] as bool? ?? false,
      canPay: data['can_pay'] as bool? ?? false,
      pollAfterSeconds: (data['poll_after_seconds'] as num?)?.toInt(),
      deadline: DateTime.tryParse('${data['payment_deadline_at']}'),
    );
  }

  final String orderNumber;
  final PaymentState state;
  final String orderStatus;
  final bool ticketsReady;
  final bool canPay;
  final int? pollAfterSeconds;
  final DateTime? deadline;
}
