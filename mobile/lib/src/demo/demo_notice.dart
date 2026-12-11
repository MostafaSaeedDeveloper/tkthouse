import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../core/providers.dart';
import '../core/theme/tkt_tokens.dart';

/// What a demo notice is about.
enum DemoNoticeKind { payment, ticket, booking, snapshot, scanner }

/// Shown only in the offline demo build (`APP_ENV=demo`): says plainly that what is on screen is simulated.
/// Renders nothing in every other build.
class DemoNotice extends ConsumerWidget {
  const DemoNotice(this.kind, {super.key});

  final DemoNoticeKind kind;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (!ref.watch(appConfigProvider).isDemo) return const SizedBox.shrink();
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    final text = switch (kind) {
      DemoNoticeKind.payment => ar
          ? 'دفع تجريبي (DEMO) — لم يتم خصم أي مبلغ ولم يتم الاتصال بأي بوابة دفع.'
          : 'DEMO payment — simulated. No money was charged and no payment gateway was contacted.',
      DemoNoticeKind.ticket => ar
          ? 'تذكرة تجريبية (DEMO) — غير صالحة للدخول.'
          : 'DEMO ticket — simulated, not valid for entry.',
      DemoNoticeKind.booking => ar
          ? 'حجز تجريبي (DEMO) — لا يتم إنشاء أي طلب حقيقي.'
          : 'DEMO booking — simulated. No real order is created.',
      DemoNoticeKind.scanner => ar
          ? 'ماسح تجريبي (DEMO) — بيانات وهمية. لا يتم تسجيل أي دخول حقيقي ولا يتصل بخادم TKT House.'
          : 'DEMO scanner — synthetic tickets. Not a real admission; it never contacts the TKT House server.',
      DemoNoticeKind.snapshot => ar
          ? 'بيانات تجريبية (DEMO) — خيارات التذاكر كما ظهرت على موقع TKT House في 10 ديسمبر 2026. الأسعار ثابتة والشراء محاكاة فقط.'
          : 'DEMO snapshot — ticket options as listed on the TKT House website on 10 Dec 2026. Prices are frozen and any purchase is simulated.',
    };
    return Semantics(
      container: true,
      label: text,
      excludeSemantics: true,
      child: Container(
        key: Key('demo-notice-${kind.name}'),
        width: double.infinity,
        margin: const EdgeInsets.symmetric(vertical: TktSpace.sm),
        padding: const EdgeInsets.symmetric(horizontal: TktSpace.md, vertical: TktSpace.sm),
        decoration: BoxDecoration(
          color: TktColors.primary.withValues(alpha: 0.12),
          borderRadius: BorderRadius.circular(TktRadius.md),
          border: Border.all(color: TktColors.primary.withValues(alpha: 0.6)),
        ),
        child: Row(children: [
          const Icon(Icons.science_outlined, color: TktColors.primary, size: 20),
          const SizedBox(width: TktSpace.sm),
          Expanded(child: Text(text, style: Theme.of(context).textTheme.bodySmall?.copyWith(color: TktColors.primary))),
        ]),
      ),
    );
  }
}
