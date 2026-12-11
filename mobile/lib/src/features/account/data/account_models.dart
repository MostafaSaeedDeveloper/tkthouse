import '../../../core/format/formatters.dart';

class EventRef {
  const EventRef({required this.slug, required this.name, required this.location, this.startsOn, this.startTime, this.coverImageUrl, this.status});

  static EventRef? fromJson(Object? json) {
    if (json is! Map) return null;
    return EventRef(
      slug: '${json['slug']}',
      name: '${json['name'] ?? ''}',
      location: '${json['location'] ?? ''}',
      startsOn: Dates.parseDate(json['starts_on']),
      startTime: json['start_time'] as String?,
      coverImageUrl: json['cover_image_url'] as String?,
      status: json['status'] as String?,
    );
  }

  final String slug;
  final String name;
  final String location;
  final DateTime? startsOn;
  final String? startTime;
  final String? coverImageUrl;
  final String? status;
}

enum TicketStatus { valid, used, canceled, refunded, eventEnded }

TicketStatus _ticketStatus(String? value) => switch (value) {
      'used' => TicketStatus.used,
      'canceled' => TicketStatus.canceled,
      'refunded' => TicketStatus.refunded,
      'event_ended' => TicketStatus.eventEnded,
      _ => TicketStatus.valid,
    };

/// QR visibility as decided by the server. The app only renders a QR when [state] is visible AND a payload was sent.
enum QrState { visible, unavailable, locked, scheduled }

class TicketQr {
  const TicketQr({required this.state, this.reason, this.payload, this.availableAt});

  factory TicketQr.fromJson(Map<String, dynamic> json) => TicketQr(
        state: switch (json['state']) {
          'visible' => QrState.visible,
          'locked' => QrState.locked,
          'scheduled' => QrState.scheduled,
          _ => QrState.unavailable,
        },
        reason: json['reason'] as String?,
        payload: json['payload'] as String?,
        availableAt: DateTime.tryParse('${json['available_at']}'),
      );

  final QrState state;
  final String? reason;
  final String? payload;
  final DateTime? availableAt;

  bool get canRender => state == QrState.visible && payload != null && payload!.isNotEmpty;
}

class CustomerTicket {
  const CustomerTicket({
    required this.id,
    required this.ticketType,
    required this.status,
    required this.qr,
    required this.relationship,
    this.holderName,
    this.orderNumber,
    this.event,
    this.price,
  });

  factory CustomerTicket.fromJson(Map<String, dynamic> json) => CustomerTicket(
        id: json['id'] as String,
        ticketType: json['ticket_type'] as String? ?? '',
        holderName: json['holder_name'] as String?,
        status: _ticketStatus(json['status'] as String?),
        qr: TicketQr.fromJson(((json['qr'] as Map?) ?? const {}).cast()),
        relationship: ((json['relationship'] as List?) ?? const []).map((e) => '$e').toList(),
        orderNumber: json['order_number'] as String?,
        event: EventRef.fromJson(json['event']),
        price: Money.fromJson(json['price']),
      );

  final String id;
  final String ticketType;
  final String? holderName;
  final TicketStatus status;
  final TicketQr qr;
  final List<String> relationship;
  final String? orderNumber;
  final EventRef? event;
  final Money? price;

  bool get isBuyer => relationship.contains('buyer');
  bool get isGiftedHolder => relationship.contains('holder') && !isBuyer;
}

class OrderLine {
  const OrderLine({required this.ticketType, required this.quantity, this.lineTotal, this.holderName});

  factory OrderLine.fromJson(Map<String, dynamic> json) => OrderLine(
        ticketType: json['ticket_type'] as String? ?? '',
        quantity: (json['quantity'] as num?)?.toInt() ?? 1,
        lineTotal: Money.fromJson(json['line_total']),
        holderName: (json['holder'] as Map?)?['name'] as String?,
      );

  final String ticketType;
  final int quantity;
  final Money? lineTotal;
  final String? holderName;
}

class CustomerOrder {
  const CustomerOrder({
    required this.orderNumber,
    required this.status,
    required this.statusLabel,
    required this.statusVariant,
    required this.paymentLabel,
    required this.paymentVariant,
    required this.paymentOverdue,
    this.canPay = false,
    this.placedAt,
    this.event,
    this.total,
    this.ticketsCount,
    this.subtotal,
    this.discount,
    this.promoCode,
    this.fees = const [],
    this.paymentMethod,
    this.lines = const [],
    this.tickets = const [],
  });

  factory CustomerOrder.fromJson(Map<String, dynamic> json) {
    final pricing = (json['pricing'] as Map?)?.cast<String, dynamic>();
    final payment = (json['payment_status'] as Map?) ?? const {};
    return CustomerOrder(
      orderNumber: json['order_number'] as String,
      status: json['status'] as String? ?? '',
      statusLabel: json['status_label'] as String? ?? '',
      statusVariant: json['status_variant'] as String? ?? 'default',
      paymentLabel: payment['label'] as String? ?? '',
      paymentVariant: payment['variant'] as String? ?? 'default',
      paymentOverdue: json['payment_overdue'] as bool? ?? false,
      canPay: json['can_pay'] as bool? ?? false,
      placedAt: DateTime.tryParse('${json['placed_at']}'),
      event: EventRef.fromJson(json['event']),
      total: Money.fromJson(json['total']),
      ticketsCount: (json['tickets_count'] as num?)?.toInt(),
      subtotal: Money.fromJson(pricing?['subtotal']),
      discount: Money.fromJson(pricing?['discount']),
      promoCode: pricing?['promo_code'] as String?,
      fees: ((pricing?['fees'] as List?) ?? const [])
          .map((f) => (name: '${(f as Map)['name']}', amount: Money.fromJson(f['amount'])))
          .toList(),
      paymentMethod: json['payment_method'] as String?,
      lines: ((json['items'] as List?) ?? const []).map((e) => OrderLine.fromJson((e as Map).cast())).toList(),
      tickets: ((json['tickets'] as List?) ?? const []).map((e) => CustomerTicket.fromJson((e as Map).cast())).toList(),
    );
  }

  final String orderNumber;
  final String status;
  final String statusLabel;
  final String statusVariant;
  final String paymentLabel;
  final String paymentVariant;
  final bool paymentOverdue;

  /// The hosted payment page can be (re)opened from the app (server decides: unpaid, before the deadline).
  final bool canPay;
  final DateTime? placedAt;
  final EventRef? event;
  final Money? total;
  final int? ticketsCount;
  final Money? subtotal;
  final Money? discount;
  final String? promoCode;
  final List<({String name, Money? amount})> fees;
  final String? paymentMethod;
  final List<OrderLine> lines;
  final List<CustomerTicket> tickets;

  bool get isAwaitingPayment => status == 'pending_payment';
}

/// Notification preferences (server-side). Marketing is opt-in consent; transactional covers order and ticket updates.
class NotificationPrefs {
  const NotificationPrefs({required this.transactional, required this.eventReminders, required this.marketing, required this.pushAvailable});

  factory NotificationPrefs.fromJson(Map<String, dynamic> json) => NotificationPrefs(
        transactional: json['transactional'] as bool? ?? true,
        eventReminders: json['event_reminders'] as bool? ?? true,
        marketing: json['marketing'] as bool? ?? false,
        pushAvailable: json['push_available'] as bool? ?? false,
      );

  final bool transactional;
  final bool eventReminders;
  final bool marketing;

  /// False while the server has push switched off (e.g. staging without Firebase credentials).
  final bool pushAvailable;
}
