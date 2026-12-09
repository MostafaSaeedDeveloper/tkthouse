import 'package:material_ui/material_ui.dart';

/// The real TKT House wordmark (public/images/logo-light.png from the website), never redrawn.
/// Always scaled by height with its aspect ratio preserved.
class TktLogo extends StatelessWidget {
  const TktLogo({super.key, this.height = 28});

  final double height;

  @override
  Widget build(BuildContext context) => Semantics(
        label: 'TKT House',
        image: true,
        child: Image.asset('assets/images/logo.png', height: height, fit: BoxFit.contain, filterQuality: FilterQuality.medium),
      );
}
