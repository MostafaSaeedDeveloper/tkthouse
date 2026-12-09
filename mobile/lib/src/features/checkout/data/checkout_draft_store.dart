import 'dart:convert';

import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import 'checkout_models.dart';

/// What the customer has entered so far, kept across app restarts so nothing is lost (and a pending order is never
/// created twice: the Idempotency-Key and the order number are part of the draft). It contains personal data (buyer and
/// ticket holders), so it lives in the platform keystore like the API token, expires after 24 hours and is deleted once
/// the order is paid or closed. It never contains payment data: card details are only ever typed on the gateway page.
class CheckoutDraft {
  const CheckoutDraft({
    required this.eventSlug,
    this.quantities = const {},
    this.promoCode,
    this.buyer = const BuyerInfo(),
    this.attendees = const [],
    this.paymentMethod,
    this.idempotencyKey,
    this.orderNumber,
    this.step = 0,
    this.savedAt,
  });

  factory CheckoutDraft.fromJson(Map<String, dynamic> json) => CheckoutDraft(
    eventSlug: json['event'] as String,
    quantities: ((json['quantities'] as Map?) ?? const {}).map((k, v) => MapEntry(int.parse('$k'), (v as num).toInt())),
    promoCode: json['promo'] as String?,
    buyer: BuyerInfo.fromJson(((json['buyer'] as Map?) ?? const {}).cast()),
    attendees: ((json['attendees'] as List?) ?? const []).map((e) => AttendeeInfo.fromJson((e as Map).cast())).toList(),
    paymentMethod: json['method'] as String?,
    idempotencyKey: json['key'] as String?,
    orderNumber: json['order'] as String?,
    step: (json['step'] as num?)?.toInt() ?? 0,
    savedAt: DateTime.tryParse('${json['saved_at']}'),
  );

  final String eventSlug;
  final Map<int, int> quantities;
  final String? promoCode;
  final BuyerInfo buyer;
  final List<AttendeeInfo> attendees;
  final String? paymentMethod;
  final String? idempotencyKey;
  final String? orderNumber;
  final int step;
  final DateTime? savedAt;

  Map<String, dynamic> toJson() => {
    'event': eventSlug,
    'quantities': quantities.map((k, v) => MapEntry('$k', v)),
    'promo': promoCode,
    'buyer': buyer.toJson(),
    'attendees': attendees.map((a) => a.toJson()).toList(),
    'method': paymentMethod,
    'key': idempotencyKey,
    'order': orderNumber,
    'step': step,
    'saved_at': (savedAt ?? DateTime.now()).toUtc().toIso8601String(),
  };

  bool get isStale => savedAt != null && DateTime.now().difference(savedAt!) > const Duration(hours: 24);
}

abstract class CheckoutDraftStore {
  Future<CheckoutDraft?> read();
  Future<void> write(CheckoutDraft draft);
  Future<void> clear();
}

class SecureCheckoutDraftStore implements CheckoutDraftStore {
  SecureCheckoutDraftStore([FlutterSecureStorage? storage])
    : _storage = storage ?? const FlutterSecureStorage(iOptions: IOSOptions(accessibility: KeychainAccessibility.first_unlock_this_device));

  static const _key = 'tkt.checkout_draft';
  final FlutterSecureStorage _storage;

  @override
  Future<CheckoutDraft?> read() async {
    try {
      final raw = await _storage.read(key: _key);
      if (raw == null) return null;
      final draft = CheckoutDraft.fromJson((jsonDecode(raw) as Map).cast());
      if (draft.isStale) {
        await clear();
        return null;
      }
      return draft;
    } catch (_) {
      await clear(); // unreadable / old format: start again rather than crash
      return null;
    }
  }

  @override
  Future<void> write(CheckoutDraft draft) => _storage.write(key: _key, value: jsonEncode(draft.toJson()));

  @override
  Future<void> clear() => _storage.delete(key: _key);
}

class MemoryCheckoutDraftStore implements CheckoutDraftStore {
  MemoryCheckoutDraftStore([this.draft]);

  CheckoutDraft? draft;

  @override
  Future<CheckoutDraft?> read() async => draft == null ? null : CheckoutDraft.fromJson(draft!.toJson());

  @override
  Future<void> write(CheckoutDraft value) async => draft = CheckoutDraft.fromJson(value.toJson());

  @override
  Future<void> clear() async => draft = null;
}
