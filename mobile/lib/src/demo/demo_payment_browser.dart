import 'package:material_ui/material_ui.dart';

import '../core/theme/tkt_tokens.dart';
import '../features/checkout/application/payment_browser.dart';
import 'demo_backend.dart';

/// OFFLINE DEMO ONLY. Stands in for the hosted payment page: a sheet that lets the tester choose what the simulated
/// gateway reports. The result is recorded in [DemoBackend] (the "server"); the app then learns it the normal way, by
/// asking payment-status. No card details are asked for and nothing is charged.
class DemoPaymentBrowser implements PaymentBrowser {
  DemoPaymentBrowser(this.backend, this.navigatorKey);

  final DemoBackend backend;
  final GlobalKey<NavigatorState> navigatorKey;

  @override
  bool get returnsWhenClosed => true;

  @override
  Future<bool> open(Uri url) async {
    final context = navigatorKey.currentContext;
    if (context == null || url.host != 'demo.invalid') return false;
    final number = url.pathSegments.isEmpty ? '' : url.pathSegments.last;
    final outcome = await showModalBottomSheet<String>(
      context: context,
      useSafeArea: true,
      showDragHandle: true,
      backgroundColor: TktColors.surface,
      builder: (context) => _DemoPaymentSheet(orderNumber: number),
    );
    backend.settle(number, outcome ?? 'closed');
    return true;
  }
}

class _DemoPaymentSheet extends StatelessWidget {
  const _DemoPaymentSheet({required this.orderNumber});

  final String orderNumber;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    return Padding(
      padding: const EdgeInsets.fromLTRB(20, 0, 20, 20),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Container(
            padding: const EdgeInsets.all(12),
            decoration: BoxDecoration(color: TktColors.primary.withValues(alpha: 0.12), borderRadius: BorderRadius.circular(12)),
            child: Text(
              'Demo payment page — no real money, no card details. In real builds this is the secure gateway page in your browser.',
              style: text.bodySmall?.copyWith(color: TktColors.primary),
            ),
          ),
          const SizedBox(height: 16),
          Text('Order #$orderNumber', style: text.titleMedium),
          const SizedBox(height: 16),
          FilledButton(onPressed: () => Navigator.pop(context, 'paid'), child: const Text('Simulate successful payment')),
          const SizedBox(height: 8),
          OutlinedButton(onPressed: () => Navigator.pop(context, 'failed'), child: const Text('Simulate failed payment')),
          TextButton(onPressed: () => Navigator.pop(context, 'pending'), child: const Text('Leave pending (close the page)')),
        ],
      ),
    );
  }
}
