import 'package:material_ui/material_ui.dart';

import '../../l10n/generated/app_localizations.dart';
import '../core/network/api_exception.dart';
import '../core/theme/tkt_tokens.dart';
import 'buttons.dart';

/// Localised message for any error thrown by the data layer.
String errorMessage(BuildContext context, Object error) {
  final l10n = AppLocalizations.of(context);
  if (error is! ApiException) return l10n.errorGeneric;
  return switch (error.kind) {
    ApiErrorKind.network => l10n.errorNetwork,
    ApiErrorKind.timeout => l10n.errorTimeout,
    ApiErrorKind.server => l10n.errorServer,
    ApiErrorKind.notFound => l10n.errorNotFound,
    ApiErrorKind.rateLimited => l10n.errorRateLimited,
    ApiErrorKind.unauthenticated => l10n.errorSessionExpired,
    // Validation / forbidden messages are written for customers by the server.
    ApiErrorKind.validation || ApiErrorKind.forbidden => error.message,
    ApiErrorKind.unknown => l10n.errorGeneric,
  };
}

/// Pulsing placeholder block for skeleton screens.
class SkeletonBox extends StatefulWidget {
  const SkeletonBox({super.key, this.width, this.height = 16, this.radius = TktRadius.sm});

  final double? width;
  final double height;
  final double radius;

  @override
  State<SkeletonBox> createState() => _SkeletonBoxState();
}

class _SkeletonBoxState extends State<SkeletonBox> with SingleTickerProviderStateMixin {
  late final AnimationController _c = AnimationController(vsync: this, duration: const Duration(milliseconds: 1100))..repeat(reverse: true);

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final reduceMotion = MediaQuery.maybeDisableAnimationsOf(context) ?? false;
    final box = Container(
      width: widget.width,
      height: widget.height,
      decoration: BoxDecoration(color: TktColors.surfaceHigh, borderRadius: BorderRadius.circular(widget.radius)),
    );
    if (reduceMotion) return box;
    return FadeTransition(opacity: Tween(begin: 0.45, end: 1.0).animate(_c), child: box);
  }
}

/// Skeleton for a list of event cards.
class EventListSkeleton extends StatelessWidget {
  const EventListSkeleton({super.key, this.count = 3});

  final int count;

  @override
  Widget build(BuildContext context) => Semantics(
        label: AppLocalizations.of(context).loading,
        child: Column(children: [
          for (var i = 0; i < count; i++)
            const Padding(
              padding: EdgeInsets.only(bottom: TktSpace.md),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                AspectRatio(aspectRatio: 16 / 10, child: SkeletonBox(radius: TktRadius.lg)),
                SizedBox(height: TktSpace.sm),
                SkeletonBox(width: 220, height: 18),
                SizedBox(height: TktSpace.xs),
                SkeletonBox(width: 140, height: 12),
              ]),
            ),
        ]),
      );
}

/// Skeleton for list rows (orders, tickets).
class RowListSkeleton extends StatelessWidget {
  const RowListSkeleton({super.key, this.count = 4});

  final int count;

  @override
  Widget build(BuildContext context) => Semantics(
        label: AppLocalizations.of(context).loading,
        child: SingleChildScrollView(
          physics: const NeverScrollableScrollPhysics(),
          padding: const EdgeInsets.all(TktSpace.page),
          child: Column(children: [
            for (var i = 0; i < count; i++)
              const Padding(
                padding: EdgeInsets.only(bottom: TktSpace.sm),
                child: SkeletonBox(height: 92, radius: TktRadius.lg),
              ),
          ]),
        ),
      );
}

class EmptyState extends StatelessWidget {
  const EmptyState({super.key, required this.icon, required this.title, required this.message, this.action});

  final IconData icon;
  final String title;
  final String message;
  final Widget? action;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(TktSpace.xl),
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          Container(
            width: 72,
            height: 72,
            decoration: BoxDecoration(color: TktColors.primary.withValues(alpha: 0.12), shape: BoxShape.circle),
            child: Icon(icon, color: TktColors.primary, size: 32),
          ),
          const SizedBox(height: TktSpace.md),
          Text(title, style: theme.textTheme.titleLarge, textAlign: TextAlign.center),
          const SizedBox(height: TktSpace.xs),
          Text(message, style: theme.textTheme.bodyMedium, textAlign: TextAlign.center),
          if (action != null) ...[const SizedBox(height: TktSpace.lg), action!],
        ]),
      ),
    );
  }
}

class ErrorState extends StatelessWidget {
  const ErrorState({super.key, required this.error, required this.onRetry});

  final Object error;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) {
    final offline = error is ApiException && (error as ApiException).kind == ApiErrorKind.network;
    return EmptyState(
      icon: offline ? Icons.wifi_off_rounded : Icons.error_outline_rounded,
      title: errorMessage(context, error),
      message: '',
      action: TktSecondaryButton(label: AppLocalizations.of(context).retry, icon: Icons.refresh_rounded, onPressed: onRetry, expand: false),
    );
  }
}
