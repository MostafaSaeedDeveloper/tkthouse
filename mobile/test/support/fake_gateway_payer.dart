import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// Completes a fake-gateway payment like a customer in the browser: follows the app's payment link through the
/// website hand-off (cookies kept), then submits the simulator form with [outcome].
Future<void> payInBrowser(Uri paymentUrl, String outcome) async {
  final client = HttpClient();
  final cookies = <String, String>{};
  String cookieHeader() => cookies.entries.map((e) => '${e.key}=${e.value}').join('; ');
  Future<HttpClientResponse> send(String method, Uri url, {String? form}) async {
    final req = await client.openUrl(method, url);
    req.followRedirects = false;
    if (cookies.isNotEmpty) req.headers.set(HttpHeaders.cookieHeader, cookieHeader());
    if (form != null) {
      req.headers.contentType = ContentType('application', 'x-www-form-urlencoded');
      req.write(form);
    }
    final res = await req.close();
    for (final c in res.cookies) {
      cookies[c.name] = c.value;
    }
    return res;
  }

  var url = paymentUrl;
  String? page;
  for (var hop = 0; hop < 8; hop++) {
    final res = await send('GET', url);
    // ignore: avoid_print
    print('fake-gateway hop $hop: GET ${url.path} → ${res.statusCode}');
    if (res.isRedirect || res.statusCode == 302 || res.statusCode == 303) {
      url = url.resolve(res.headers.value(HttpHeaders.locationHeader)!);
      await res.drain<void>();
      continue;
    }
    page = await res.transform(utf8.decoder).join();
    expect(res.statusCode, 200, reason: 'payment page at $url: ${page.length > 300 ? page.substring(0, 300) : page}');
    break;
  }
  expect(url.path, startsWith('/payments/fake/'), reason: 'the hand-off must land on the fake gateway, not a real one');
  final token = RegExp(r'name="_token"\s+value="([^"]+)"').firstMatch(page!)?.group(1);
  expect(token, isNotNull, reason: 'CSRF field on the fake gateway page at $url');
  final res = await send('POST', url, form: 'outcome=$outcome&_token=${Uri.encodeQueryComponent(token!)}');
  expect(res.statusCode, anyOf(302, 303), reason: 'simulator accepted the outcome (POST $url → ${res.statusCode})');
  await res.drain<void>();
  client.close();
}
