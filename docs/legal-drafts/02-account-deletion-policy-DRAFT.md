# DRAFT: Account Deletion Policy, for legal review

Status: **draft, not published.** It describes the system in `docs/mobile/14-account-deletion.md`. The web page https://tkthouse.com/account/delete is **not live** until the release in `docs/store-compliance/ACCOUNT_DELETION_RELEASE_PACKAGE.md` is deployed and verified.

---

## English

### How to request deletion

- **In the app:** Account → Profile → Delete account.
- **On the web, without the app or a password:** https://tkthouse.com/account/delete. Enter your account's e-mail address, then the 6-digit code we send to it, and confirm.

The code expires after 10 minutes and works once. It cannot be used to sign in.

### What happens next

1. We confirm by e-mail that we **received** your request. This does not mean the account has been deleted yet.
2. You are signed out on all devices, and app notifications stop.
3. While the request is open, your account is **read-only**. You can still see your tickets and orders, but you cannot place orders or change your details.
4. Our team reviews the request within `[N]` days.
   - If you hold tickets for an upcoming event, have an unpaid order or a refund in progress, we contact you first. We never delete tickets you still need for entry.
   - Some requests may be put on hold or declined for a documented reason: `[list approved reasons]`.
5. When the request is completed, we e-mail you. If you want to cancel the request before then, contact `[support e-mail]`.

### What is deleted and what is kept

| Deleted or anonymised | Kept (without your contact details) | Why it is kept |
|---|---|---|
| Name, e-mail, phone and password on your account | Order numbers, amounts, fees, dates, invoice numbers | `[tax/accounting obligation and period]` |
| Your buyer details on orders | Payment and refund records, gateway references | Reconciliation, refunds, disputes |
| Your details as a ticket holder | Ticket numbers and entry (scan) history, personal details redacted | Door and fraud records |
| App sign-ins and push notification tokens | A minimal record that your request was handled (masked e-mail and a one-way hash) | Proof of handling |

Other people's details on orders you placed for them are deleted only if they belong to you or if they ask us themselves.

Backups are overwritten on `[schedule]`. Payment providers keep their own records under their own policies.

---

## العربية

### كيف تطلب الحذف

- **من التطبيق:** الحساب ← الملف الشخصي ← حذف الحساب.
- **من الموقع دون التطبيق أو كلمة المرور:** ‎https://tkthouse.com/account/delete‎ ثم أدخل بريد حسابك، ثم الرمز المكوّن من 6 أرقام الذي نرسله إليه، وأكّد الطلب.

تنتهي صلاحية الرمز بعد 10 دقائق ويعمل مرة واحدة، ولا يمكن استخدامه لتسجيل الدخول.

### ماذا يحدث بعد ذلك

1. نؤكد لك بالبريد أننا **استلمنا** طلبك، وهذا لا يعني أن الحساب حُذف بعد.
2. يتم تسجيل خروجك من جميع الأجهزة وتتوقف إشعارات التطبيق.
3. طوال فترة الطلب يبقى حسابك **للقراءة فقط**: يمكنك رؤية تذاكرك وطلباتك، لكن لا يمكنك إنشاء طلبات أو تعديل بياناتك.
4. يراجع فريقنا الطلب خلال `[N]` يومًا.
   - إذا كانت لديك تذاكر لفعالية قادمة، أو طلب غير مدفوع، أو استرداد قيد التنفيذ، نتواصل معك أولًا، ولا نحذف تذاكر ما زلت تحتاجها للدخول.
   - قد يُعلّق بعض الطلبات أو يُرفض لسبب موثّق: `[الأسباب المعتمدة]`.
5. نرسل إليك بريدًا عند إتمام الطلب. ولإلغاء الطلب قبل ذلك تواصل مع `[بريد الدعم]`.

### ما يُحذف وما يُحتفظ به

| يُحذف أو يُجهّل | يُحتفظ به (دون بيانات تواصلك) | السبب |
|---|---|---|
| الاسم والبريد والهاتف وكلمة المرور في حسابك | أرقام الطلبات والمبالغ والرسوم والتواريخ وأرقام الفواتير | `[الالتزام الضريبي والمحاسبي ومدته]` |
| بياناتك كمشترٍ في الطلبات | سجلات الدفع والاسترداد ومراجع مزوّدي الدفع | المطابقة والاسترداد والنزاعات |
| بياناتك كحامل تذكرة | أرقام التذاكر وسجل الدخول (المسح) مع إخفاء البيانات الشخصية | سجلات الدخول ومكافحة الاحتيال |
| جلسات التطبيق ورموز الإشعارات | سجل مختصر بأن طلبك عولج (بريد مُقنّع وبصمة مُجزّأة) | إثبات المعالجة |

لا تُحذف بيانات الأشخاص الآخرين في الطلبات التي حجزتها لهم إلا إذا كانت بياناتك أنت، أو إذا طلبوا ذلك بأنفسهم.

يُكتب فوق النسخ الاحتياطية وفق `[الجدول]`، ويحتفظ مزودو الدفع بسجلاتهم وفق سياساتهم.
