class AppUser {
  const AppUser({
    required this.id,
    required this.name,
    required this.email,
    required this.emailVerified,
    required this.hasPassword,
    this.phone,
    this.avatarUrl,
    this.ordersCount,
    this.ticketsCount,
  });

  factory AppUser.fromJson(Map<String, dynamic> json) {
    final stats = (json['stats'] as Map?) ?? const {};
    return AppUser(
      id: (json['id'] as num).toInt(),
      name: json['name'] as String? ?? '',
      email: json['email'] as String? ?? '',
      phone: json['phone'] as String?,
      emailVerified: json['email_verified'] as bool? ?? false,
      hasPassword: json['has_password'] as bool? ?? true,
      avatarUrl: json['avatar_url'] as String?,
      ordersCount: (stats['orders'] as num?)?.toInt(),
      ticketsCount: (stats['tickets'] as num?)?.toInt(),
    );
  }

  final int id;
  final String name;
  final String email;
  final String? phone;
  final bool emailVerified;
  final bool hasPassword;
  final String? avatarUrl;
  final int? ordersCount;
  final int? ticketsCount;

  String get initials {
    final parts = name.trim().split(RegExp(r'\s+')).where((p) => p.isNotEmpty).toList();
    if (parts.isEmpty) return '?';
    return (parts.first[0] + (parts.length > 1 ? parts.last[0] : '')).toUpperCase();
  }
}

/// An e-mail code was requested; [challengeId] binds the code to this app instance.
class CodeChallenge {
  const CodeChallenge({required this.challengeId, required this.email, this.resendAfterSeconds = 30});

  final String challengeId;
  final String email;
  final int resendAfterSeconds;
}
