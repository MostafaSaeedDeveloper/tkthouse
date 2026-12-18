# DRAFT for legal review: privacy policy text covering the TKT House app

> Superseded by `docs/legal-drafts/01-privacy-policy-DRAFT.md` (full policy, website + app). Kept for history.

**Status: draft, not published, not legal advice.** The live page `/privacy-policy` (English only, "Last Updated: Jan 2026") describes the website. It does not mention the app, push notifications, Firebase, account deletion in the app or the deletion page. Both stores check that the privacy policy covers the app. Google Play also checks that it matches the Data safety form.

Every statement below is a **technical fact taken from the code in PR 176**. Items in `[brackets]` are business or legal decisions that this draft does **not** make. That includes the legal entity, the address, retention periods, the legal basis and the data-protection contact. Do not publish this text until a lawyer has approved it and the brackets are filled in.

---

## English

### Our mobile app

The TKT House app for Android and iPhone uses the same account and services as tkthouse.com. This policy applies to both.

**What the app collects and why**

| Data | When | Why |
|---|---|---|
| Name, e-mail address, phone number | When you create an account, sign in or book | Your account, your bookings, sending your tickets, support |
| Ticket holders' names, e-mail addresses, phone numbers, gender and social profile handle | When you book for other people | Issuing tickets and checks at the event entrance, as on the website |
| Your orders and tickets | When you book | Showing your tickets, invoices and order history |
| A notification token and an installation identifier from Firebase Cloud Messaging (Google), plus your app version and language | Only if you allow notifications | Sending booking and ticket notifications. You choose which ones under Notification settings. |

**What the app does not do**

- The app does not collect your location, contacts, photos or files.
- It does not contain advertising or analytics SDKs.
- It does not track you across other companies' apps or websites.
- Card details are typed on the payment provider's secure page. The app never receives them, and neither do our servers. This is the same as on the website.

**Security**

- The app talks to our servers only over encrypted connections (HTTPS).
- Your sign-in is stored in the phone's secure storage: Keychain on iPhone, encrypted storage on Android.
- Signing out removes it from the device.

**Deleting your account**

- **In the app:** Account → Profile → Delete account.
- **Without the app:** https://tkthouse.com/account/delete. You do not need to be signed in; we confirm with a code sent to your e-mail.

How a request is handled:

- We review every request.
- While the request is open, your account is read-only. You can still see your tickets and orders, but you cannot place new orders or change your details.
- When the request is completed, we remove or anonymise your personal details.
- We keep records of orders, payments, refunds and invoices without your contact details, for as long as `[the applicable tax and accounting law — period to be confirmed by counsel]` requires.

Deletion applies to our live systems. It does not change copies in backups, which `[are overwritten on our backup schedule — confirm actual schedule]`. It does not change the records payment providers keep under their own policies.

**Service providers for the app**

- Google Firebase Cloud Messaging, for notifications.
- Our payment providers `[Paymob, Fawaterak — confirm which are live]`, for payments made on their pages.

**Contact:** `[data-protection contact / support@tkthouse.com]`. **Data controller:** `[legal entity name and address]`.

---

## العربية

### تطبيقنا على الهاتف

يستخدم تطبيق TKT House على أندرويد وآيفون الحساب والخدمات نفسها التي يستخدمها موقع tkthouse.com، وتنطبق هذه السياسة على الاثنين.

**ما يجمعه التطبيق ولماذا**

| البيانات | متى | لماذا |
|---|---|---|
| الاسم والبريد الإلكتروني ورقم الهاتف | عند إنشاء حساب أو تسجيل الدخول أو الحجز | حسابك وحجوزاتك وإرسال تذاكرك والدعم |
| أسماء حاملي التذاكر وبريدهم الإلكتروني وأرقام هواتفهم والنوع وحساب التواصل الاجتماعي | عند الحجز لأشخاص آخرين | إصدار التذاكر والتحقق عند دخول الفعالية، كما على الموقع |
| طلباتك وتذاكرك | عند الحجز | عرض تذاكرك وفواتيرك وسجل طلباتك |
| رمز إشعارات ومعرّف تثبيت من Firebase Cloud Messaging (جوجل)، ورقم إصدار التطبيق ولغته | فقط إذا سمحت بالإشعارات | إرسال إشعارات الحجز والتذاكر، وتختار ما تريد منها من إعدادات الإشعارات |

**ما لا يفعله التطبيق**

- لا يجمع التطبيق موقعك أو جهات اتصالك أو صورك أو ملفاتك.
- لا يحتوي على أدوات إعلانات أو تحليلات.
- لا يتتبعك عبر تطبيقات أو مواقع شركات أخرى.
- تُكتب بيانات البطاقة في صفحة مزوّد الدفع الآمنة، ولا يستلمها التطبيق ولا خوادمنا أبدًا، تمامًا كما على الموقع.

**الأمان**

- يتصل التطبيق بخوادمنا عبر اتصالات مشفّرة (HTTPS) فقط.
- يُحفظ تسجيل دخولك في التخزين الآمن للهاتف: Keychain على آيفون، والتخزين المشفّر على أندرويد.
- يُحذف من الجهاز عند تسجيل الخروج.

**حذف حسابك**

- **من التطبيق:** الحساب ← الملف الشخصي ← حذف الحساب.
- **بدون التطبيق:** ‎https://tkthouse.com/account/delete‎ ولا تحتاج إلى تسجيل الدخول، إذ نؤكد الطلب برمز يُرسل إلى بريدك.

كيف نتعامل مع الطلب:

- نراجع كل طلب.
- يبقى حسابك للقراءة فقط طوال فترة الطلب المفتوح: يمكنك رؤية تذاكرك وطلباتك، لكن لا يمكنك إنشاء طلبات جديدة أو تعديل بياناتك.
- عند إتمام الطلب نزيل بياناتك الشخصية أو نجعلها مجهولة الهوية.
- نحتفظ بسجلات الطلبات والمدفوعات والمبالغ المستردة والفواتير دون بيانات التواصل، للمدة التي يفرضها `[قانون الضرائب والمحاسبة المعمول به — تحدد المدة بعد مراجعة قانونية]`.

ينطبق الحذف على أنظمتنا العاملة. ولا يغيّر النسخ الاحتياطية، التي `[يُكتب فوقها وفق جدول النسخ الاحتياطي لدينا — يُؤكد الجدول الفعلي]`، ولا السجلات التي يحتفظ بها مزودو الدفع وفق سياساتهم.

**مزودو الخدمة للتطبيق**

- Firebase Cloud Messaging من جوجل، للإشعارات.
- مزودو الدفع `[Paymob وFawaterak — يُؤكد المفعّل منهم]`، للمدفوعات التي تتم في صفحاتهم.

**التواصل:** `[جهة التواصل لحماية البيانات / support@tkthouse.com]`. **المتحكم في البيانات:** `[اسم الكيان القانوني وعنوانه]`.
