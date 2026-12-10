import 'package:flutter_test/flutter_test.dart';
import 'package:tkthouse_mobile/src/core/config/app_config.dart';
import 'package:tkthouse_mobile/src/core/router/app_router.dart';

void main() {
  group('deep links', () {
    String? target(String link) => deepLinkTarget(Uri.parse(link));

    test('website links map to in-app routes', () {
      expect(target('https://tkthouse.com/app/orders/TKT-1001'), '/account/orders/TKT-1001');
      expect(target('https://tkthouse.com/app/orders/TKT-1001/payment'), '/pay/TKT-1001');
      expect(target('https://tkthouse.com/app/tickets'), '/tickets');
      expect(target('https://tkthouse.com/app/tickets/abc-123'), '/tickets/abc-123');
      expect(target('/app/events/neon-garden'), '/events/neon-garden');
      // The custom scheme arrives as a path (tkthouse://open/app/orders/X → /app/orders/X).
      expect(target('/app/orders'), '/account/orders');
    });

    test('non-app paths are left to the normal routes', () {
      expect(target('/events/neon-garden'), isNull);
      expect(target('/'), isNull);
    });

    test('queries, fragments and odd segments never pass through', () {
      // A link can never start a payment: payment start is an in-app signal only.
      expect(target('https://tkthouse.com/app/orders/TKT-1/payment?start=1&token=secret'), '/pay/TKT-1');
      expect(target('/app/orders/TKT-1#token=x'), '/account/orders/TKT-1');
      expect(target('/app/orders/%2F%2Fevil.example'), '/');
      expect(target('/app/pay/abcdef'), '/');
      expect(target('/app/tickets/${'a' * 200}'), '/');
    });
  });

  group('build configuration', () {
    AppConfig cfg(AppEnvironment env, String api) => AppConfig(environment: env, apiBaseUrl: api, websiteUrl: '');

    test('staging with no URL refuses to start (the URL is never guessed)', () {
      expect(() => cfg(AppEnvironment.staging, '').validate(), throwsStateError);
    });

    test('phone builds never point at localhost or plain http', () {
      for (final api in ['https://localhost/api/v1', 'https://10.0.2.2/api/v1', 'https://127.0.0.1/api/v1', 'http://staging.example.com/api/v1', 'https://demo.invalid/api/v1']) {
        expect(() => cfg(AppEnvironment.staging, api).validate(), throwsStateError, reason: api);
        expect(() => cfg(AppEnvironment.production, api).validate(), throwsStateError, reason: api);
      }
      cfg(AppEnvironment.staging, 'https://staging.example.com/api/v1').validate();
    });

    test('a staging build never falls back to or points at the production site', () {
      for (final api in ['https://tkthouse.com/api/v1', 'https://www.tkthouse.com/api/v1', 'https://api.tkthouse.com/api/v1']) {
        expect(() => cfg(AppEnvironment.staging, api).validate(), throwsStateError, reason: api);
      }
      expect(
        () => AppConfig(environment: AppEnvironment.staging, apiBaseUrl: 'https://staging.example.com/api/v1', websiteUrl: 'https://tkthouse.com').validate(),
        throwsStateError,
      );
      cfg(AppEnvironment.staging, 'https://staging.tkthouse.com/api/v1').validate();
      cfg(AppEnvironment.production, 'https://tkthouse.com/api/v1').validate();
    });

    test('the offline demo cannot point at a real server', () {
      cfg(AppEnvironment.demo, 'https://demo.invalid/api/v1').validate();
      expect(() => cfg(AppEnvironment.demo, 'https://tkthouse.com/api/v1').validate(), throwsStateError);
    });
  });
}
