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

  @override
  String get stepTickets => 'التذاكر';

  @override
  String get stepDetails => 'بياناتك';

  @override
  String get stepHolders => 'أصحاب التذاكر';

  @override
  String get stepReview => 'المراجعة والدفع';

  @override
  String stepOf(int current, int total) {
    return 'الخطوة $current من $total';
  }

  @override
  String get checkoutSelectTickets => 'اختر تذاكرك';

  @override
  String get checkoutNoTicketsAvailable =>
      'لا توجد تذاكر متاحة لهذه الفعالية حالياً.';

  @override
  String checkoutPeople(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count تذكرة',
      few: '$count تذاكر',
      two: 'تذكرتان',
      one: 'تذكرة واحدة',
    );
    return '$_temp0';
  }

  @override
  String get checkoutContinue => 'متابعة';

  @override
  String get checkoutUpdatingPrice => 'جارٍ تحديث السعر…';

  @override
  String quantityIncrease(String name) {
    return 'أضف تذكرة $name';
  }

  @override
  String quantityDecrease(String name) {
    return 'احذف تذكرة $name';
  }

  @override
  String get quantityCoupleHint => 'تُحجز كزوج (تذكرتان)';

  @override
  String get buyerTitle => 'من يحجز؟';

  @override
  String get buyerGuestNote =>
      'لا تحتاج إلى حساب أو كلمة مرور. سنرسل رمزاً إلى بريدك الإلكتروني لتأكيده — ستجد تذاكرك في التطبيق وفي بريدك.';

  @override
  String get buyerHaveAccount => 'لديك حساب بالفعل؟';

  @override
  String buyerSignedInAs(String email) {
    return 'تحجز باسم $email';
  }

  @override
  String get fieldFullName => 'الاسم بالكامل';

  @override
  String get verifyCheckoutTitle => 'أكّد بريدك الإلكتروني';

  @override
  String verifyCheckoutBody(String email) {
    return 'أدخل الرمز المكوّن من 6 أرقام الذي أرسلناه إلى $email. تفاصيل حجزك محفوظة.';
  }

  @override
  String get changeEmail => 'تغيير البريد';

  @override
  String get holdersTitle => 'من سيحضر؟';

  @override
  String get holdersBody =>
      'تحمل كل تذكرة بيانات صاحبها. لا يمكن تغيير أصحاب التذاكر بعد إصدارها.';

  @override
  String holderTicket(int number, String name) {
    return 'تذكرة $number · $name';
  }

  @override
  String holderCouplePerson(int position) {
    return 'تذكرة زوجية · الشخص $position من 2';
  }

  @override
  String get holderSameAsBuyer => 'نفس بيانات المشتري';

  @override
  String get fieldGender => 'النوع';

  @override
  String get genderMale => 'ذكر';

  @override
  String get genderFemale => 'أنثى';

  @override
  String genderOnly(String gender) {
    return '$gender فقط';
  }

  @override
  String get fieldSocialProfile => 'حساب إنستجرام أو حساب تواصل';

  @override
  String get validationName => 'يُرجى إدخال اسم صحيح (حروف فقط).';

  @override
  String get validationGender => 'يُرجى اختيار النوع.';

  @override
  String get reviewTitle => 'راجع حجزك';

  @override
  String get reviewTickets => 'التذاكر';

  @override
  String get reviewBuyer => 'بيانات التواصل';

  @override
  String get reviewEdit => 'تعديل';

  @override
  String get promoTitle => 'كود الخصم';

  @override
  String get promoApply => 'تطبيق';

  @override
  String get promoRemove => 'إزالة';

  @override
  String promoApplied(String code) {
    return 'تم تطبيق $code';
  }

  @override
  String get paymentMethodTitle => 'طريقة الدفع';

  @override
  String get paymentMethodsEmpty =>
      'الدفع الإلكتروني غير متاح حالياً. حاول لاحقاً أو احجز من الموقع.';

  @override
  String get approvalReviewNote =>
      'تحتاج هذه الفعالية إلى موافقة المنظم. ستدفع فقط بعد قبول طلب الحجز.';

  @override
  String get termsNote => 'بالمتابعة فإنك توافق على الشروط وسياسة الخصوصية.';

  @override
  String get securePaymentNote =>
      'ستدفع عبر صفحة دفع آمنة. لا تطّلع TKT House على بيانات بطاقتك ولا تحفظها.';

  @override
  String payNow(String amount) {
    return 'ادفع $amount';
  }

  @override
  String get payNowShort => 'ادفع الآن';

  @override
  String get submitForApproval => 'إرسال طلب الحجز';

  @override
  String get noticeOrderAlreadyCreated =>
      'تم إرسال هذا الحجز بالفعل. راجع طلباتي قبل الحجز مرة أخرى.';

  @override
  String unpaidOrderBanner(String number) {
    return 'الطلب رقم $number في انتظار الدفع.';
  }

  @override
  String get continuePayment => 'متابعة الدفع';

  @override
  String get startOver => 'ابدأ حجزاً جديداً';

  @override
  String pendingPaymentHome(String number) {
    return 'أكمل دفع الطلب رقم $number';
  }

  @override
  String get orderCanPayNote => 'هذا الطلب في انتظار الدفع.';

  @override
  String get bookOnWebsite => 'احجز من الموقع';

  @override
  String get paymentTitle => 'الدفع';

  @override
  String get paymentOpening => 'جارٍ فتح صفحة الدفع الآمنة…';

  @override
  String get paymentInBrowser =>
      'أكمل الدفع في الصفحة الآمنة ثم عُد إلى هنا. سنتأكد منه مع مزوّد الدفع.';

  @override
  String get paymentReopen => 'افتح صفحة الدفع مرة أخرى';

  @override
  String get paymentCheckNow => 'تحقق من حالة الدفع';

  @override
  String get paymentChecking => 'جارٍ تأكيد الدفع…';

  @override
  String get paymentPendingTitle => 'جارٍ تأكيد الدفع';

  @override
  String get paymentPendingBody =>
      'لم يؤكد مزوّد الدفع العملية بعد. يستغرق ذلك عادةً لحظات — نحن نتحقق.';

  @override
  String get paymentPendingSlow =>
      'ما زلنا ننتظر التأكيد. يمكنك مغادرة هذه الشاشة — سيتم تحديث طلبك وتذاكرك في طلباتي فور التأكيد.';

  @override
  String get paymentFailedTitle => 'لم تتم عملية الدفع';

  @override
  String get paymentFailedBody =>
      'لم يتم تأكيد أي دفع في هذه المحاولة. يمكنك المحاولة مرة أخرى أو اختيار طريقة دفع أخرى.';

  @override
  String get paymentUnpaidTitle => 'لم يكتمل الدفع';

  @override
  String paymentUnpaidBody(String deadline) {
    return 'طلبك محفوظ. ادفع قبل $deadline للاحتفاظ به.';
  }

  @override
  String get paymentUnpaidBodyNoDeadline =>
      'طلبك محفوظ. أكمل الدفع للحصول على تذاكرك.';

  @override
  String get paymentClosedTitle => 'هذا الطلب مغلق';

  @override
  String get paymentClosedBody =>
      'تم إلغاؤه أو انتهت مهلة الدفع. يمكنك الحجز مرة أخرى.';

  @override
  String get paymentReviewTitle => 'تم إرسال طلب الحجز';

  @override
  String get paymentReviewBody =>
      'سيراجع المنظم طلبك. سنرسل لك بريداً إلكترونياً، ويمكنك الدفع من طلباتي بعد الموافقة.';

  @override
  String get paymentOtherBody => 'راجع طلباتي لمعرفة آخر حالة لهذا الطلب.';

  @override
  String get payWithAnotherMethod => 'استخدم طريقة دفع أخرى';

  @override
  String get bookAgain => 'احجز مرة أخرى';

  @override
  String get browserFailed => 'تعذّر فتح صفحة الدفع. حاول مرة أخرى.';

  @override
  String get confirmationTitle => 'حجزك مؤكد!';

  @override
  String get confirmationBody => 'تم تأكيد الدفع. تذاكرك جاهزة.';

  @override
  String get confirmationTicketsPending =>
      'تم تأكيد الدفع. يجري إصدار تذاكرك وستظهر في تذاكري قريباً.';

  @override
  String get viewMyTickets => 'عرض تذاكري';

  @override
  String get viewOrder => 'عرض الطلب';

  @override
  String get continueBooking => 'متابعة الحجز';

  @override
  String get eventEnded => 'انتهت الفعالية';

  @override
  String get eventEndedNote => 'انتهت هذه الفعالية. الحجز مغلق.';

  @override
  String get ticketsSubtotal => 'إجمالي التذاكر';

  @override
  String get subtotalHint => 'يتم تأكيد الرسوم والخصومات عند إتمام الحجز';

  @override
  String get selectTicketsToContinue => 'اختر التذاكر للمتابعة';

  @override
  String get limitedOffer => 'عرض لفترة محدودة';

  @override
  String offerEnds(String date) {
    return 'ينتهي العرض $date';
  }

  @override
  String soldOutTickets(int count) {
    return 'تذاكر نفدت ($count)';
  }

  @override
  String get readMore => 'اقرأ المزيد';

  @override
  String get showLess => 'عرض أقل';

  @override
  String get chooseTickets => 'اختر التذاكر';

  @override
  String get editProfile => 'تعديل الملف الشخصي';

  @override
  String get profileTitle => 'الملف الشخصي';

  @override
  String get save => 'حفظ';

  @override
  String get profileSaved => 'تم حفظ بياناتك.';

  @override
  String get emailSection => 'البريد الإلكتروني';

  @override
  String get changeEmailAction => 'تغيير البريد الإلكتروني';

  @override
  String get newEmail => 'البريد الإلكتروني الجديد';

  @override
  String get currentPassword => 'كلمة المرور الحالية';

  @override
  String get emailChangeCodeHint =>
      'سنرسل رمزًا من 6 أرقام إلى العنوان الجديد. لن يتغير بريدك إلا بعد إدخاله.';

  @override
  String get emailChanged => 'تم تحديث بريدك الإلكتروني.';

  @override
  String get confirmEmailChange => 'تأكيد البريد الجديد';

  @override
  String get reauthNeeded =>
      'لحمايتك، سجّل الخروج ثم سجّل الدخول برمز البريد الإلكتروني وحاول مرة أخرى.';

  @override
  String get passwordSection => 'كلمة المرور';

  @override
  String get setPasswordAction => 'تعيين كلمة مرور';

  @override
  String get setPasswordBody =>
      'أنت تسجّل الدخول برموز البريد الإلكتروني. أضف كلمة مرور لتسجيل الدخول بها أيضًا.';

  @override
  String get passwordSetDone => 'تم تعيين كلمة المرور.';

  @override
  String get changePasswordHint =>
      'لتغيير كلمة المرور، سجّل الخروج واستخدم \"نسيت كلمة المرور\".';

  @override
  String get deleteAccount => 'حذف الحساب';

  @override
  String get deleteAccountBody =>
      'سيُرسل هذا طلب حذف. لن يُحذف حسابك فورًا: يراجع فريقنا الطلب ويرسل إليك بريدًا عند حذف حسابك. إذا كانت لديك تذاكر لفعالية قادمة أو طلب غير مدفوع أو استرداد قيد التنفيذ، ننهيها أولًا حتى تظل تذاكرك صالحة. تُحفظ الطلبات والمدفوعات والفواتير بدون بياناتك الشخصية كما يفرض القانون. سيتم تسجيل خروجك من كل الأجهزة وتتوقف إشعارات التطبيق.';

  @override
  String get deleteReason => 'السبب (اختياري)';

  @override
  String get deleteAccountConfirm => 'طلب الحذف';

  @override
  String get deleteAccountUnderstand =>
      'أفهم أنه بعد حذف حسابي لن أتمكن من تسجيل الدخول أو رؤية طلباتي وتذاكري.';

  @override
  String deletionRequestedAgain(String reference) {
    return 'لديك طلب حذف مفتوح بالفعل ($reference). سنرسل إليك بريدًا عند حذف حسابك.';
  }

  @override
  String get deletionStatusTitle => 'تم طلب الحذف';

  @override
  String deletionStatusBody(String reference, String date) {
    return 'الطلب $reference، أُرسل في $date. يراجعه فريقنا الآن، وسنرسل إليك بريدًا عند حذف حسابك. حتى ذلك الحين يمكنك رؤية تذاكرك.';
  }

  @override
  String deletionStatusOnHold(String reference) {
    return 'الطلب $reference: لا يمكن حذف حسابك بعد (مثلًا بسبب تذاكر لفعالية قادمة). أرسلنا إليك السبب بالبريد وسنكمل الحذف بعد ذلك.';
  }

  @override
  String deletionRequested(String reference) {
    return 'تم استلام الطلب $reference. لم يُحذف حسابك بعد، وسنرسل إليك بريدًا عند حذفه.';
  }

  @override
  String get helpSupport => 'المساعدة والدعم';

  @override
  String get contactUs => 'تواصل معنا';

  @override
  String get privacyPolicy => 'سياسة الخصوصية';

  @override
  String get refundsCancellations => 'الاسترداد والإلغاء';

  @override
  String get termsConditions => 'الشروط والأحكام';

  @override
  String get notificationsTitle => 'الإشعارات';

  @override
  String get notifTransactional => 'الطلبات والتذاكر';

  @override
  String get notifTransactionalBody =>
      'تأكيد الدفع، جاهزية التذاكر، الاستردادات والتغييرات على فعالياتك.';

  @override
  String get notifReminders => 'تذكير بالفعاليات';

  @override
  String get notifRemindersBody => 'تذكير قبل يوم من فعالية لديك تذاكر لها.';

  @override
  String get notifMarketing => 'الأخبار والعروض';

  @override
  String get notifMarketingBody => 'فعاليات وعروض جديدة. متوقفة ما لم تفعّلها.';

  @override
  String get pushOffInSystem =>
      'الإشعارات متوقفة لتطبيق TKT House على هذا الجهاز.';

  @override
  String get enablePush => 'تفعيل الإشعارات';

  @override
  String get pushNotAvailable =>
      'الإشعارات الفورية غير متاحة في هذا الإصدار. سيتم حفظ اختياراتك لحين توفرها.';

  @override
  String get downloadTicketPdf => 'تنزيل التذكرة (PDF)';

  @override
  String get downloadInvoice => 'تنزيل الفاتورة (PDF)';

  @override
  String get preparingDocument => 'جارٍ تجهيز الملف…';

  @override
  String get open => 'فتح';

  @override
  String get staffEntry => 'فريق الفعاليات';

  @override
  String get staffEntrySubtitle =>
      'مسح التذاكر عند الدخول (لحسابات الفريق فقط)';

  @override
  String get staffSignInTitle => 'تسجيل دخول ماسح الفريق';

  @override
  String get staffSignInHint =>
      'استخدم حساب فريق TKT House. يمكن فقط للحسابات التي منحها المسؤول صلاحية المسح تسجيل الدخول.';

  @override
  String get staffLoginField => 'اسم المستخدم أو البريد الإلكتروني';

  @override
  String get staffPasswordField => 'كلمة المرور';

  @override
  String get staffNotPermitted =>
      'هذا الحساب لا يملك صلاحية المسح. تواصل مع المسؤول.';

  @override
  String get staffSignOut => 'تسجيل الخروج من الماسح';

  @override
  String get staffChooseEvent => 'اختر الفعالية';

  @override
  String get staffNoEvents =>
      'لا توجد فعاليات متاحة للمسح على حسابك. تواصل مع المسؤول.';

  @override
  String staffSignedInAs(String name) {
    return 'تم تسجيل الدخول باسم $name';
  }

  @override
  String get staffSessionExpired =>
      'انتهت جلسة الماسح. يرجى تسجيل الدخول مرة أخرى.';

  @override
  String get staffOfflineBanner =>
      'غير متصل — لا يوجد اتصال بـ TKT House. لا تسمح بدخول أي شخص حتى يعود الاتصال.';

  @override
  String get staffSwitchEvent => 'تغيير الفعالية';

  @override
  String get staffDashboard => 'ملخص الدخول';

  @override
  String get scanResultReady => 'تذكرة صالحة — لم يتم تسجيل دخولها بعد';

  @override
  String get scanCheckIn => 'تسجيل الدخول';

  @override
  String get scanNotNow => 'بدون تسجيل — مسح التذكرة التالية';

  @override
  String get scanResultAdmitted => 'صالحة — اسمح بالدخول';

  @override
  String get scanResultAlreadyCheckedIn => 'تم الدخول مسبقاً — لا تسمح بالدخول';

  @override
  String scanResultCheckedInAt(String time) {
    return 'تم الدخول في $time';
  }

  @override
  String get scanResultCanceled => 'ملغاة — لا تسمح بالدخول';

  @override
  String get scanResultRefunded => 'مستردة — لا تسمح بالدخول';

  @override
  String get scanResultWrongEvent => 'فعالية أخرى — لا تسمح بالدخول';

  @override
  String scanResultWrongEventDetail(String event) {
    return 'هذه التذكرة لفعالية: $event';
  }

  @override
  String get scanResultInvalid => 'رمز غير صالح — لم يتم العثور على تذكرة';

  @override
  String get scanResultOffline =>
      'غير متصل — لا يوجد رد من TKT House. لا تسمح بالدخول.';

  @override
  String get scanResultTimeout =>
      'لم يصل رد في الوقت المحدد — لا تسمح بالدخول بعد. امسح مرة أخرى: إذا ظهر “تم الدخول مسبقاً” قبل لحظات، فقد تم تسجيل المسح الأول.';

  @override
  String get scanResultSessionExpired =>
      'انتهت جلسة الماسح — سجّل الدخول مرة أخرى';

  @override
  String get scanResultEventNotPermitted => 'غير مسموح لك بالمسح لهذه الفعالية';

  @override
  String scanResultRateLimited(int seconds) {
    return 'عدد كبير من المحاولات — انتظر $seconds ثانية';
  }

  @override
  String get scanResultDisabled => 'ماسح التطبيق متوقف. استخدم ماسح الموقع.';

  @override
  String get scanResultError => 'حدث خطأ — لا تسمح بالدخول. امسح مرة أخرى.';

  @override
  String get scanHolder => 'صاحب التذكرة';

  @override
  String get scanTicketType => 'النوع';

  @override
  String get scanTicketNumber => 'التذكرة';

  @override
  String get scanContinue => 'متابعة المسح';

  @override
  String get scanManualEntry => 'إدخال رقم التذكرة';

  @override
  String get scanManualHint => 'رقم التذكرة أو الرمز';

  @override
  String get scanCheck => 'تحقق من التذكرة';

  @override
  String get scanTorch => 'الفلاش';

  @override
  String get scanSwitchCamera => 'تبديل الكاميرا';

  @override
  String get scanCameraDenied =>
      'الوصول إلى الكاميرا متوقف. اسمح لتطبيق TKT House باستخدام الكاميرا من إعدادات الهاتف، أو أدخل أرقام التذاكر يدوياً.';

  @override
  String get scanCameraUnavailable =>
      'تعذر تشغيل الكاميرا على هذا الجهاز. يمكنك إدخال أرقام التذاكر يدوياً.';

  @override
  String get scanAimHint => 'وجّه الكاميرا نحو رمز QR الخاص بالتذكرة';

  @override
  String get scanChecking => 'جارٍ التحقق مع TKT House…';

  @override
  String get dashCheckedIn => 'تم الدخول';

  @override
  String get dashRemaining => 'لم يدخل بعد';

  @override
  String get dashRejected => 'عمليات مسح مرفوضة';

  @override
  String get dashCanceled => 'ملغاة';

  @override
  String get dashRefunded => 'مستردة';

  @override
  String get dashRecent => 'آخر عمليات المسح';

  @override
  String get dashLoadMore => 'عرض المزيد';

  @override
  String dashUpdatedAt(String time) {
    return 'تم العد بواسطة الخادم في $time';
  }

  @override
  String get dashByMe => 'أنت';

  @override
  String get dashNoScans => 'لا توجد عمليات مسح بعد.';

  @override
  String get dashLastResult => 'آخر نتيجة على هذا الهاتف';

  @override
  String get dashOpenScanner => 'فتح الماسح';
}
