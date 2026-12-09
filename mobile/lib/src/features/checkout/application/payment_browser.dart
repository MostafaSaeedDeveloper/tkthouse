import 'package:url_launcher/url_launcher.dart';

/// Opens the hosted payment page. Production: Android Custom Tabs / iOS SFSafariViewController (in-app browser views
/// that keep the page in the system browser engine — the app can neither read nor inject into it). The app learns the
/// result only from the server (payment-status), never from the browser.
abstract class PaymentBrowser {
  Future<bool> open(Uri url);
}

class SystemPaymentBrowser implements PaymentBrowser {
  const SystemPaymentBrowser();

  @override
  Future<bool> open(Uri url) async {
    if (url.scheme != 'https' && url.scheme != 'http') return false;
    try {
      return await launchUrl(url, mode: LaunchMode.inAppBrowserView);
    } catch (_) {
      // No in-app browser available: fall back to the default browser.
      return launchUrl(url, mode: LaunchMode.externalApplication);
    }
  }
}
