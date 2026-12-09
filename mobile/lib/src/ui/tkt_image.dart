import 'package:cached_network_image/cached_network_image.dart';
import 'package:material_ui/material_ui.dart';

import '../core/theme/tkt_tokens.dart';

/// Image references of the offline demo's recorded data (see lib/src/demo).
const demoAssetPrefix = 'demo-asset:';

/// Event photography with a branded placeholder. Missing images never show a broken icon.
class TktImage extends StatelessWidget {
  const TktImage({super.key, required this.url, this.fit = BoxFit.cover, this.borderRadius});

  final String? url;
  final BoxFit fit;
  final BorderRadius? borderRadius;

  @override
  Widget build(BuildContext context) {
    final image = url == null || url!.isEmpty
        ? const _Placeholder()
        : url!.startsWith(demoAssetPrefix)
            // Offline demo build: posters ship inside the app.
            ? Image.asset('assets/demo/${url!.substring(demoAssetPrefix.length)}', fit: fit, errorBuilder: (_, _, _) => const _Placeholder())
            : CachedNetworkImage(
            imageUrl: url!,
            fit: fit,
            fadeInDuration: TktDurations.normal,
            placeholder: (_, _) => const _Placeholder(),
            errorWidget: (_, _, _) => const _Placeholder(),
          );
    return borderRadius == null ? image : ClipRRect(borderRadius: borderRadius!, child: image);
  }
}

class _Placeholder extends StatelessWidget {
  const _Placeholder();

  @override
  Widget build(BuildContext context) => Container(
        decoration: const BoxDecoration(
          gradient: LinearGradient(
            begin: Alignment.topLeft,
            end: Alignment.bottomRight,
            colors: [TktColors.surfaceHigh, TktColors.surface],
          ),
        ),
        alignment: Alignment.center,
        child: const Icon(Icons.local_activity_outlined, color: TktColors.lineStrong, size: 36),
      );
}
