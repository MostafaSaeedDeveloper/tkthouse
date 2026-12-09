import 'package:intl/intl.dart';

/// Server-computed money: `{ "amount": "1500.00", "currency": "EGP" }`. The app never calculates prices.
class Money {
  const Money({required this.amount, required this.currency});

  static Money? fromJson(Object? json) {
    if (json is! Map) return null;
    final amount = double.tryParse('${json['amount']}');
    if (amount == null) return null;
    return Money(amount: amount, currency: '${json['currency'] ?? 'EGP'}');
  }

  final double amount;
  final String currency;

  bool get isFree => amount == 0;

  /// "EGP 1,500" / "1,500 ج.م" — Western digits in both languages, as on the website.
  String format(String languageCode) {
    final hasCents = amount != amount.roundToDouble();
    final number = NumberFormat.decimalPatternDigits(locale: 'en', decimalDigits: hasCents ? 2 : 0).format(amount);
    if (currency == 'EGP') {
      return languageCode == 'ar' ? '$number ج.م' : 'EGP $number';
    }
    return '$currency $number';
  }
}

class Dates {
  Dates._();

  /// "Sat, 12 Jul 2030" in the app language.
  static String day(DateTime date, String languageCode) => DateFormat.yMMMEd(languageCode).format(date);

  /// "12 JUL" style chip parts for event cards.
  static String monthShort(DateTime date, String languageCode) => DateFormat.MMM(languageCode).format(date).toUpperCase();

  static String dayNumber(DateTime date) => DateFormat('d', 'en').format(date);

  static String dateTime(DateTime date, String languageCode) => DateFormat.yMMMd(languageCode).add_jm().format(date.toLocal());

  static DateTime? parseDate(Object? value) => value is String && value.isNotEmpty ? DateTime.tryParse(value) : null;
}
