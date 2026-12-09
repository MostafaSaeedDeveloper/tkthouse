// ignore: unused_import
import 'package:intl/intl.dart' as intl;

import 'app_localizations.dart';

// ignore_for_file: type=lint

/// The translations for Arabic (`ar`).
class AppLocalizationsAr extends AppLocalizations {
  AppLocalizationsAr([String locale = 'ar']) : super(locale);

  @override
  String get appTitle => 'تكت هاوس';

  @override
  String get navHome => 'الرئيسية';

  @override
  String get navEvents => 'الفعاليات';

  @override
  String get navTickets => 'تذاكري';

  @override
  String get navAccount => 'حسابي';

  @override
  String get homeGreeting => 'سهرتك تبدأ من هنا';

  @override
  String get homeFeatured => 'مميزة';

  @override
  String get homeUpcoming => 'الفعاليات القادمة';

  @override
  String get seeAll => 'عرض الكل';

  @override
  String get eventsTitle => 'الفعاليات';

  @override
  String get eventsUpcoming => 'القادمة';

  @override
  String get eventsPrevious => 'السابقة';

  @override
  String get eventsSearchHint => 'ابحث عن فعالية أو مكان';

  @override
  String get eventsEmptyTitle => 'لا توجد فعاليات';

  @override
  String get eventsEmptyBody => 'تابعنا قريبًا لفعاليات جديدة.';

  @override
  String get eventsSearchEmptyBody => 'جرّب بحثًا مختلفًا.';

  @override
  String priceFrom(String price) {
    return 'يبدأ من $price';
  }

  @override
  String get free => 'مجاني';

  @override
  String get soldOut => 'نفدت التذاكر';

  @override
  String get ended => 'انتهت';

  @override
  String get onSale => 'متاحة';

  @override
  String get eventAbout => 'عن الفعالية';

  @override
  String get eventLineup => 'الفنانون';

  @override
  String get eventHouseRules => 'قواعد الدخول';

  @override
  String get eventTickets => 'التذاكر';

  @override
  String get eventFees => 'تُضاف الرسوم عند الدفع';

  @override
  String get eventLocation => 'الموقع';

  @override
  String get eventOpenMap => 'افتح الخريطة';

  @override
  String get eventApprovalNote =>
      'تتم مراجعة الحجوزات لهذه الفعالية قبل الدفع.';

  @override
  String get ticketsAvailable => 'متاحة';

  @override
  String get ticketCouple => 'زوجي · شخصان';

  @override
  String ticketMaxPerOrder(int count) {
    return 'حتى $count لكل طلب';
  }

  @override
  String ticketOfferEnds(String date) {
    return 'ينتهي العرض $date';
  }

  @override
  String get bookTickets => 'احجز التذاكر';

  @override
  String get bookingClosed => 'الحجز مغلق';

  @override
  String get checkoutComingSoonTitle => 'الدفع من التطبيق قريبًا';

  @override
  String get checkoutComingSoonBody =>
      'الحجز والدفع من التطبيق غير متاحين بعد. لم يتم حجز أي شيء ولم يتم خصم أي مبلغ. يمكنك حجز هذه الفعالية على tkthouse.com.';

  @override
  String get notificationsComingSoonTitle => 'الإشعارات قريبًا';

  @override
  String get notificationsComingSoonBody =>
      'ستظهر هنا تحديثات الطلبات والتذاكر في إصدار قادم. لم يتم إرسال أي إشعارات من التطبيق.';

  @override
  String get notYetAvailable => 'غير متاح بعد';

  @override
  String get loginTitle => 'تسجيل الدخول';

  @override
  String get loginSubtitle => 'اطّلع على طلباتك وتذاكرك.';

  @override
  String get loginWithPassword => 'كلمة المرور';

  @override
  String get loginWithCode => 'رمز بالبريد';

  @override
  String get fieldEmailOrUsername => 'البريد الإلكتروني أو اسم المستخدم';

  @override
  String get fieldEmail => 'البريد الإلكتروني';

  @override
  String get fieldPassword => 'كلمة المرور';

  @override
  String get fieldConfirmPassword => 'تأكيد كلمة المرور';

  @override
  String get fieldName => 'الاسم بالكامل';

  @override
  String get fieldPhone => 'رقم الهاتف';

  @override
  String get fieldCode => 'الرمز المكوّن من 6 أرقام';

  @override
  String get signIn => 'دخول';

  @override
  String get sendCode => 'أرسل الرمز';

  @override
  String get verify => 'تحقّق';

  @override
  String get resendCode => 'إعادة إرسال الرمز';

  @override
  String resendIn(int seconds) {
    return 'إعادة الإرسال خلال $seconds ث';
  }

  @override
  String codeSentTo(String email) {
    return 'أرسلنا رمزًا إلى $email';
  }

  @override
  String get forgotPassword => 'نسيت كلمة المرور؟';

  @override
  String get forgotPasswordTitle => 'إعادة تعيين كلمة المرور';

  @override
  String get forgotPasswordBody =>
      'أدخل بريدك وسنرسل لك رابطًا لإعادة تعيين كلمة المرور على tkthouse.com.';

  @override
  String get sendResetLink => 'أرسل الرابط';

  @override
  String get noAccount => 'جديد على تكت هاوس؟';

  @override
  String get createAccount => 'إنشاء حساب';

  @override
  String get registerTitle => 'أنشئ حسابك';

  @override
  String get registerSubtitle => 'سنرسل رمزًا إلى بريدك لتأكيده.';

  @override
  String get haveAccount => 'لديك حساب بالفعل؟';

  @override
  String get verifyEmailTitle => 'تحقّق من بريدك';

  @override
  String get validationRequired => 'هذا الحقل مطلوب.';

  @override
  String get validationEmail => 'أدخل بريدًا إلكترونيًا صحيحًا.';

  @override
  String get validationPasswordLength => 'استخدم 8 أحرف على الأقل.';

  @override
  String get validationPasswordMatch => 'كلمتا المرور غير متطابقتين.';

  @override
  String get validationCode => 'أدخل الرمز المكوّن من 6 أرقام.';

  @override
  String get validationPhone => 'أدخل رقم هاتف صحيحًا.';

  @override
  String get selectCountry => 'اختر الدولة';

  @override
  String get accountTitle => 'حسابي';

  @override
  String get accountSignedOutTitle => 'تذاكرك في جيبك';

  @override
  String get accountSignedOutBody => 'سجّل الدخول لعرض طلباتك وتذاكرك الرقمية.';

  @override
  String get myOrders => 'طلباتي';

  @override
  String get myTickets => 'تذاكري';

  @override
  String get notifications => 'الإشعارات';

  @override
  String get language => 'اللغة';

  @override
  String get languageSystem => 'لغة الجهاز';

  @override
  String get signOut => 'تسجيل الخروج';

  @override
  String get signOutConfirm => 'تسجيل الخروج من تكت هاوس على هذا الجهاز؟';

  @override
  String get cancel => 'إلغاء';

  @override
  String ordersCount(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count طلب',
      many: '$count طلبًا',
      few: '$count طلبات',
      two: 'طلبان',
      one: 'طلب واحد',
      zero: 'لا توجد طلبات',
    );
    return '$_temp0';
  }

  @override
  String ticketsCount(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count تذكرة',
      many: '$count تذكرة',
      few: '$count تذاكر',
      two: 'تذكرتان',
      one: 'تذكرة واحدة',
      zero: 'لا توجد تذاكر',
    );
    return '$_temp0';
  }

  @override
  String get ordersFilterAll => 'الكل';

  @override
  String get ordersFilterPaid => 'مدفوعة';

  @override
  String get ordersFilterPending => 'قيد الانتظار';

  @override
  String get ordersFilterFailed => 'فشلت';

  @override
  String get ordersFilterCanceled => 'ملغاة';

  @override
  String get ordersFilterRefunded => 'مستردة';

  @override
  String get ordersEmptyTitle => 'لا توجد طلبات بعد';

  @override
  String get ordersEmptyBody => 'تظهر هنا الطلبات التي تقوم بها على تكت هاوس.';

  @override
  String orderNumber(String number) {
    return 'طلب رقم $number';
  }

  @override
  String orderPlacedOn(String date) {
    return 'تم الطلب $date';
  }

  @override
  String get orderSummary => 'الملخص';

  @override
  String get orderSubtotal => 'المجموع الفرعي';

  @override
  String get orderDiscount => 'الخصم';

  @override
  String get orderTotal => 'الإجمالي';

  @override
  String get orderPaymentMethod => 'طريقة الدفع';

  @override
  String get orderPaymentStatus => 'الدفع';

  @override
  String get orderAttendees => 'الحضور';

  @override
  String get orderPaymentOverdue => 'انتهت مهلة الدفع لهذا الطلب.';

  @override
  String get orderPayOnWebsite =>
      'لدفع هذا الطلب، استخدم رابط الدفع المرسل إلى بريدك.';

  @override
  String get ticketsUpcoming => 'القادمة';

  @override
  String get ticketsPast => 'السابقة';

  @override
  String get ticketsEmptyTitle => 'لا توجد تذاكر هنا';

  @override
  String get ticketsEmptyBody => 'تظهر هنا تذاكر طلباتك المدفوعة.';

  @override
  String get ticketHolder => 'صاحب التذكرة';

  @override
  String get ticketType => 'التذكرة';

  @override
  String get ticketShowAtEntrance => 'اعرض رمز QR هذا عند الدخول.';

  @override
  String get ticketQrHiddenUsed => 'تم استخدام هذه التذكرة بالفعل.';

  @override
  String get ticketQrHiddenCanceled => 'تم إلغاء هذه التذكرة.';

  @override
  String get ticketQrHiddenRefunded => 'تم استرداد هذه التذكرة ولم تعد صالحة.';

  @override
  String get ticketQrLocked => 'سيظهر رمز QR هنا قرب موعد الفعالية.';

  @override
  String get ticketGiftedToYou => 'مخصّصة لك';

  @override
  String get ticketStatusValid => 'صالحة';

  @override
  String get ticketStatusUsed => 'مستخدمة';

  @override
  String get ticketStatusCanceled => 'ملغاة';

  @override
  String get ticketStatusRefunded => 'مستردة';

  @override
  String get ticketStatusEventEnded => 'انتهت الفعالية';

  @override
  String get ticketViewOrder => 'عرض الطلب';

  @override
  String get errorNetwork => 'لا يوجد اتصال. تحقّق من الإنترنت وحاول مرة أخرى.';

  @override
  String get errorTimeout => 'انتهت مهلة الاتصال. حاول مرة أخرى.';

  @override
  String get errorServer => 'حدث خطأ من جانبنا. حاول مرة أخرى.';

  @override
  String get errorNotFound => 'لم نتمكن من العثور على المطلوب.';

  @override
  String get errorRateLimited => 'محاولات كثيرة. انتظر قليلًا.';

  @override
  String get errorGeneric => 'حدث خطأ ما. حاول مرة أخرى.';

  @override
  String get errorSessionExpired => 'انتهت جلستك. سجّل الدخول مرة أخرى.';

  @override
  String get retry => 'حاول مرة أخرى';

  @override
  String get loading => 'جارٍ التحميل';
}
