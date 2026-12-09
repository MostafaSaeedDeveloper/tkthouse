import 'package:flutter_test/flutter_test.dart';
import 'package:tkthouse_mobile/src/core/config/app_config.dart';
import 'package:tkthouse_mobile/src/core/format/formatters.dart';
import 'package:tkthouse_mobile/src/core/logging/app_logger.dart';
import 'package:tkthouse_mobile/src/features/account/data/account_models.dart';
import 'package:tkthouse_mobile/src/features/events/data/event_models.dart';

import '../support/fake_api.dart';

void main() {
  group('Money', () {
    test('parses server strings and formats like the website', () {
      final m = Money.fromJson({'amount': '1500.00', 'currency': 'EGP'})!;
      expect(m.format('en'), 'EGP 1,500');
      expect(m.format('ar'), '1,500 ج.م');
      expect(Money.fromJson({'amount': '99.50', 'currency': 'EGP'})!.format('en'), 'EGP 99.50');
      expect(Money.fromJson(null), isNull);
      expect(Money.fromJson({'amount': 'abc'}), isNull);
    });
  });

  group('AppConfig', () {
    test('requires HTTPS outside development', () {
      expect(() => const AppConfig(environment: AppEnvironment.production, apiBaseUrl: 'http://tkthouse.com/api/v1', websiteUrl: 'https://tkthouse.com').validate(), throwsStateError);
      expect(() => const AppConfig(environment: AppEnvironment.staging, apiBaseUrl: 'not a url', websiteUrl: '').validate(), throwsStateError);
      const AppConfig(environment: AppEnvironment.production, apiBaseUrl: 'https://tkthouse.com/api/v1', websiteUrl: 'https://tkthouse.com').validate();
      const AppConfig(environment: AppEnvironment.development, apiBaseUrl: 'http://10.0.2.2:8000/api/v1', websiteUrl: '').validate();
    });
  });

  group('AppLogger.redact', () {
    test('removes tokens, passwords, codes and QR payloads', () {
      final out = AppLogger.redact('{"token":"1|tkt_secret","password":"hunter22","code":"123456","payload":"000123001"} Bearer 1|tkt_secret');
      expect(out, isNot(contains('tkt_secret')));
      expect(out, isNot(contains('hunter22')));
      expect(out, isNot(contains('123456')));
      expect(out, isNot(contains('000123001')));
      expect(out, contains('Bearer [redacted]'));
    });
  });

  group('models', () {
    test('EventSummary parses the API shape', () {
      final e = EventSummary.fromJson(eventJson().cast());
      expect(e.slug, 'synthetic-night');
      expect(e.startsOn, DateTime(2027, 1, 15));
      expect(e.priceFrom!.amount, 750);
      expect(e.hasEnded, isFalse);
    });

    test('ticket QR renders only when visible with a payload', () {
      expect(CustomerTicket.fromJson(ticketJson().cast()).qr.canRender, isFalse);
      expect(CustomerTicket.fromJson(ticketJson(qr: {'state': 'visible'}).cast()).qr.canRender, isFalse);
      expect(CustomerTicket.fromJson(ticketJson(qr: {'state': 'locked', 'payload': 'x'}).cast()).qr.canRender, isFalse);
      expect(CustomerTicket.fromJson(ticketJson(qr: {'state': 'visible', 'payload': '000123001'}).cast()).qr.canRender, isTrue);
    });

    test('ticket status and relationship', () {
      final t = CustomerTicket.fromJson(ticketJson(status: 'refunded', relationship: ['holder']).cast());
      expect(t.status, TicketStatus.refunded);
      expect(t.isGiftedHolder, isTrue);
      expect(t.isBuyer, isFalse);
    });
  });
}
