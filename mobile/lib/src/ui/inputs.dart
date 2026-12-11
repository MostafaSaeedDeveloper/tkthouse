import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import '../../l10n/generated/app_localizations.dart';
import '../core/theme/tkt_tokens.dart';
import 'sheets.dart';

/// Labeled text field with server-error support.
class TktTextField extends StatelessWidget {
  const TktTextField({
    super.key,
    required this.label,
    this.controller,
    this.validator,
    this.errorText,
    this.keyboardType,
    this.textInputAction,
    this.autofillHints,
    this.prefixIcon,
    this.onSubmitted,
    this.enabled = true,
    this.textDirection,
    this.inputFormatters,
    this.maxLength,
  });

  final String label;
  final TextEditingController? controller;
  final FormFieldValidator<String>? validator;
  final String? errorText;
  final TextInputType? keyboardType;
  final TextInputAction? textInputAction;
  final Iterable<String>? autofillHints;
  final IconData? prefixIcon;
  final ValueChanged<String>? onSubmitted;
  final bool enabled;
  final TextDirection? textDirection;
  final List<TextInputFormatter>? inputFormatters;
  final int? maxLength;

  @override
  Widget build(BuildContext context) => TextFormField(
        controller: controller,
        validator: validator,
        enabled: enabled,
        keyboardType: keyboardType,
        textInputAction: textInputAction,
        autofillHints: autofillHints,
        onFieldSubmitted: onSubmitted,
        textDirection: textDirection,
        inputFormatters: inputFormatters,
        maxLength: maxLength,
        style: Theme.of(context).textTheme.bodyLarge?.copyWith(color: TktColors.text),
        decoration: InputDecoration(
          labelText: label,
          errorText: errorText,
          counterText: '',
          prefixIcon: prefixIcon == null ? null : Icon(prefixIcon, color: TktColors.textMuted),
        ),
      );
}

/// Password field with a show/hide toggle.
class TktPasswordField extends StatefulWidget {
  const TktPasswordField({super.key, required this.label, this.controller, this.validator, this.errorText, this.textInputAction, this.onSubmitted, this.autofillHints});

  final String label;
  final TextEditingController? controller;
  final FormFieldValidator<String>? validator;
  final String? errorText;
  final TextInputAction? textInputAction;
  final ValueChanged<String>? onSubmitted;
  final Iterable<String>? autofillHints;

  @override
  State<TktPasswordField> createState() => _TktPasswordFieldState();
}

class _TktPasswordFieldState extends State<TktPasswordField> {
  bool _obscure = true;

  @override
  Widget build(BuildContext context) => TextFormField(
        controller: widget.controller,
        validator: widget.validator,
        obscureText: _obscure,
        enableSuggestions: false,
        autocorrect: false,
        textInputAction: widget.textInputAction,
        onFieldSubmitted: widget.onSubmitted,
        autofillHints: widget.autofillHints ?? const [AutofillHints.password],
        style: Theme.of(context).textTheme.bodyLarge?.copyWith(color: TktColors.text),
        decoration: InputDecoration(
          labelText: widget.label,
          errorText: widget.errorText,
          prefixIcon: const Icon(Icons.lock_outline, color: TktColors.textMuted),
          suffixIcon: IconButton(
            tooltip: _obscure ? 'Show' : 'Hide',
            icon: Icon(_obscure ? Icons.visibility_outlined : Icons.visibility_off_outlined, color: TktColors.textMuted),
            onPressed: () => setState(() => _obscure = !_obscure),
          ),
        ),
      );
}

class Country {
  const Country(this.iso, this.dialCode, this.nameEn, this.nameAr, this.flag);

  final String iso;
  final String dialCode;
  final String nameEn;
  final String nameAr;
  final String flag;

  String name(String lang) => lang == 'ar' ? nameAr : nameEn;
}

/// Countries offered by the phone field; Egypt first (default).
const kCountries = [
  Country('EG', '+20', 'Egypt', 'مصر', '🇪🇬'),
  Country('SA', '+966', 'Saudi Arabia', 'السعودية', '🇸🇦'),
  Country('AE', '+971', 'United Arab Emirates', 'الإمارات', '🇦🇪'),
  Country('KW', '+965', 'Kuwait', 'الكويت', '🇰🇼'),
  Country('QA', '+974', 'Qatar', 'قطر', '🇶🇦'),
  Country('BH', '+973', 'Bahrain', 'البحرين', '🇧🇭'),
  Country('OM', '+968', 'Oman', 'عُمان', '🇴🇲'),
  Country('JO', '+962', 'Jordan', 'الأردن', '🇯🇴'),
  Country('LB', '+961', 'Lebanon', 'لبنان', '🇱🇧'),
  Country('GB', '+44', 'United Kingdom', 'المملكة المتحدة', '🇬🇧'),
  Country('US', '+1', 'United States', 'الولايات المتحدة', '🇺🇸'),
  Country('DE', '+49', 'Germany', 'ألمانيا', '🇩🇪'),
  Country('FR', '+33', 'France', 'فرنسا', '🇫🇷'),
];

/// Phone number with a country selector. Numbers are always entered and shown left-to-right, also in Arabic.
/// [onChanged] receives the full international number, e.g. `+201001234567`.
class PhoneField extends StatefulWidget {
  const PhoneField({super.key, required this.label, required this.onChanged, this.errorText, this.validator, this.initialCountry = 'EG', this.initialValue});

  final String label;
  final ValueChanged<String> onChanged;
  final String? errorText;
  final FormFieldValidator<String>? validator;
  final String initialCountry;

  /// A previously entered international number (`+201001234567`): the country and national part are restored from it.
  final String? initialValue;

  @override
  State<PhoneField> createState() => _PhoneFieldState();
}

class _PhoneFieldState extends State<PhoneField> {
  late Country _country = kCountries.firstWhere((c) => c.iso == widget.initialCountry, orElse: () => kCountries.first);
  final _controller = TextEditingController();

  @override
  void initState() {
    super.initState();
    final initial = (widget.initialValue ?? '').replaceAll(RegExp(r'[^0-9+]'), '');
    if (initial.isEmpty) return;
    // Longest matching dial code wins (+1 vs +12…).
    final match = (kCountries.toList()..sort((a, b) => b.dialCode.length.compareTo(a.dialCode.length))).where((c) => initial.startsWith(c.dialCode)).firstOrNull;
    if (match != null) {
      _country = match;
      _controller.text = initial.substring(match.dialCode.length);
    } else {
      _controller.text = initial.replaceAll('+', '');
    }
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  void _emit() {
    final digits = _controller.text.replaceAll(RegExp(r'\D'), '');
    final national = digits.startsWith('0') ? digits.substring(1) : digits; // 010… → +2010…
    widget.onChanged(national.isEmpty ? '' : '${_country.dialCode}$national');
  }

  Future<void> _pickCountry() async {
    final lang = Localizations.localeOf(context).languageCode;
    final picked = await showTktSheet<Country>(
      context: context,
      title: AppLocalizations.of(context).selectCountry,
      child: Column(mainAxisSize: MainAxisSize.min, children: [
        for (final c in kCountries)
          ListTile(
            leading: Text(c.flag, style: const TextStyle(fontSize: 22)),
            title: Text(c.name(lang)),
            trailing: Text(c.dialCode, textDirection: TextDirection.ltr, style: Theme.of(context).textTheme.bodyMedium),
            selected: c.iso == _country.iso,
            selectedColor: TktColors.primary,
            onTap: () => Navigator.of(context).pop(c),
          ),
      ]),
    );
    if (picked != null) {
      setState(() => _country = picked);
      _emit();
    }
  }

  @override
  Widget build(BuildContext context) => TextFormField(
        controller: _controller,
        keyboardType: TextInputType.phone,
        textDirection: TextDirection.ltr,
        autofillHints: const [AutofillHints.telephoneNumberNational],
        inputFormatters: [FilteringTextInputFormatter.allow(RegExp(r'[0-9 ]')), LengthLimitingTextInputFormatter(16)],
        validator: widget.validator,
        onChanged: (_) => _emit(),
        style: Theme.of(context).textTheme.bodyLarge?.copyWith(color: TktColors.text),
        decoration: InputDecoration(
          labelText: widget.label,
          errorText: widget.errorText,
          prefixIcon: InkWell(
            borderRadius: BorderRadius.circular(TktRadius.md),
            onTap: _pickCountry,
            child: Padding(
              padding: const EdgeInsetsDirectional.only(start: TktSpace.sm, end: TktSpace.xs),
              child: Row(mainAxisSize: MainAxisSize.min, children: [
                Text(_country.flag, style: const TextStyle(fontSize: 20)),
                const SizedBox(width: 6),
                Text(_country.dialCode, textDirection: TextDirection.ltr, style: Theme.of(context).textTheme.bodyLarge?.copyWith(color: TktColors.text)),
                const Icon(Icons.arrow_drop_down, color: TktColors.textMuted),
              ]),
            ),
          ),
        ),
      );
}
