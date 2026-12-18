import 'package:cupertino_ui/cupertino_ui.dart' show GlobalCupertinoLocalizations;
import 'package:flutter_localizations/flutter_localizations.dart' show GlobalWidgetsLocalizations;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../l10n/generated/app_localizations.dart';
import 'core/locale/locale_controller.dart';
import 'core/providers.dart';
import 'core/router/app_router.dart';
import 'core/theme/tkt_theme.dart';
import 'core/theme/tkt_tokens.dart';
import 'features/notifications/push_listener.dart';

class TktApp extends ConsumerWidget {
  const TktApp({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final router = ref.watch(routerProvider);
    final selected = ref.watch(localeControllerProvider);
    final demo = ref.watch(appConfigProvider).isDemo;

    return MaterialApp.router(
      onGenerateTitle: (context) => AppLocalizations.of(context).appTitle,
      debugShowCheckedModeBanner: false,
      routerConfig: router,
      scaffoldMessengerKey: scaffoldMessengerKey,
      locale: selected,
      supportedLocales: supportedLocales,
      localizationsDelegates: const [
        AppLocalizations.delegate,
        GlobalMaterialLocalizations.delegate,
        GlobalWidgetsLocalizations.delegate,
        GlobalCupertinoLocalizations.delegate,
      ],
      localeResolutionCallback: (device, _) => resolveLocale(selected, device ?? const Locale('en')),
      builder: (context, child) {
        final arabic = Localizations.localeOf(context).languageCode == 'ar';
        final themed = PushListener(child: Theme(data: TktTheme.dark(arabic: arabic), child: child ?? const SizedBox.shrink()));
        if (!demo) return themed;
        // The offline demo is always marked, so a screenshot of it is never mistaken for the real service.
        return Banner(
          message: 'DEMO',
          location: BannerLocation.topEnd,
          color: TktColors.primary,
          textStyle: const TextStyle(color: Colors.black, fontSize: 11, fontWeight: FontWeight.w800, letterSpacing: 1),
          child: themed,
        );
      },
      theme: TktTheme.dark(arabic: false),
      themeMode: ThemeMode.dark,
    );
  }
}
