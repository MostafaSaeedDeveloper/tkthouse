// ignore: unused_import
import 'package:intl/intl.dart' as intl;

import 'app_localizations.dart';

// ignore_for_file: type=lint

/// The translations for English (`en`).
class AppLocalizationsEn extends AppLocalizations {
  AppLocalizationsEn([String locale = 'en']) : super(locale);

  @override
  String get appTitle => 'TKT House';

  @override
  String get navHome => 'Home';

  @override
  String get navEvents => 'Events';

  @override
  String get navTickets => 'Tickets';

  @override
  String get navAccount => 'Account';

  @override
  String get homeGreeting => 'Tonight starts here';

  @override
  String get homeFeatured => 'Featured';

  @override
  String get homeUpcoming => 'Upcoming events';

  @override
  String get seeAll => 'See all';

  @override
  String get eventsTitle => 'Events';

  @override
  String get eventsUpcoming => 'Upcoming';

  @override
  String get eventsPrevious => 'Previous';

  @override
  String get eventsSearchHint => 'Search events or venues';

  @override
  String get eventsEmptyTitle => 'No events found';

  @override
  String get eventsEmptyBody => 'Check back soon for new events.';

  @override
  String get eventsSearchEmptyBody => 'Try a different search.';

  @override
  String priceFrom(String price) {
    return 'From $price';
  }

  @override
  String get free => 'Free';

  @override
  String get soldOut => 'Sold out';

  @override
  String get ended => 'Ended';

  @override
  String get onSale => 'On sale';

  @override
  String get eventAbout => 'About';

  @override
  String get eventLineup => 'Lineup';

  @override
  String get eventHouseRules => 'House rules';

  @override
  String get eventTickets => 'Tickets';

  @override
  String get eventFees => 'Fees are added at checkout';

  @override
  String get eventLocation => 'Location';

  @override
  String get eventOpenMap => 'Open in maps';

  @override
  String get eventApprovalNote =>
      'Bookings for this event are reviewed before payment.';

  @override
  String get ticketsAvailable => 'Available';

  @override
  String get ticketCouple => 'Couple · 2 people';

  @override
  String ticketMaxPerOrder(int count) {
    return 'Up to $count per order';
  }

  @override
  String ticketOfferEnds(String date) {
    return 'Offer ends $date';
  }

  @override
  String get bookTickets => 'Book tickets';

  @override
  String get bookingClosed => 'Booking closed';

  @override
  String get checkoutComingSoonTitle => 'Checkout is coming soon';

  @override
  String get checkoutComingSoonBody =>
      'In-app booking and payment are not available yet. Nothing has been booked and you have not been charged. You can book this event on tkthouse.com.';

  @override
  String get notYetAvailable => 'Not yet available';

  @override
  String get loginTitle => 'Sign in';

  @override
  String get loginSubtitle => 'Access your orders and tickets.';

  @override
  String get loginWithPassword => 'Password';

  @override
  String get loginWithCode => 'Email code';

  @override
  String get fieldEmailOrUsername => 'Email or username';

  @override
  String get fieldEmail => 'Email';

  @override
  String get fieldPassword => 'Password';

  @override
  String get fieldConfirmPassword => 'Confirm password';

  @override
  String get fieldName => 'Full name';

  @override
  String get fieldPhone => 'Phone number';

  @override
  String get fieldCode => '6-digit code';

  @override
  String get signIn => 'Sign in';

  @override
  String get sendCode => 'Send code';

  @override
  String get verify => 'Verify';

  @override
  String get resendCode => 'Resend code';

  @override
  String resendIn(int seconds) {
    return 'Resend in ${seconds}s';
  }

  @override
  String codeSentTo(String email) {
    return 'We sent a code to $email';
  }

  @override
  String get forgotPassword => 'Forgot password?';

  @override
  String get forgotPasswordTitle => 'Reset password';

  @override
  String get forgotPasswordBody =>
      'Enter your email and we\'ll send you a link to reset your password on tkthouse.com.';

  @override
  String get sendResetLink => 'Send reset link';

  @override
  String get noAccount => 'New to TKT House?';

  @override
  String get createAccount => 'Create account';

  @override
  String get registerTitle => 'Create your account';

  @override
  String get registerSubtitle =>
      'We\'ll email you a code to confirm your address.';

  @override
  String get haveAccount => 'Already have an account?';

  @override
  String get verifyEmailTitle => 'Check your email';

  @override
  String get validationRequired => 'This field is required.';

  @override
  String get validationEmail => 'Enter a valid email address.';

  @override
  String get validationPasswordLength => 'Use at least 8 characters.';

  @override
  String get validationPasswordMatch => 'Passwords do not match.';

  @override
  String get validationCode => 'Enter the 6-digit code.';

  @override
  String get validationPhone => 'Enter a valid phone number.';

  @override
  String get selectCountry => 'Select country';

  @override
  String get accountTitle => 'Account';

  @override
  String get accountSignedOutTitle => 'Your tickets, in your pocket';

  @override
  String get accountSignedOutBody =>
      'Sign in to see your orders and digital tickets.';

  @override
  String get myOrders => 'My orders';

  @override
  String get myTickets => 'My tickets';

  @override
  String get notifications => 'Notifications';

  @override
  String get language => 'Language';

  @override
  String get languageSystem => 'System';

  @override
  String get signOut => 'Sign out';

  @override
  String get signOutConfirm => 'Sign out of TKT House on this device?';

  @override
  String get cancel => 'Cancel';

  @override
  String ordersCount(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count orders',
      one: '1 order',
      zero: 'No orders',
    );
    return '$_temp0';
  }

  @override
  String ticketsCount(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count tickets',
      one: '1 ticket',
      zero: 'No tickets',
    );
    return '$_temp0';
  }

  @override
  String get ordersFilterAll => 'All';

  @override
  String get ordersFilterPaid => 'Paid';

  @override
  String get ordersFilterPending => 'Pending';

  @override
  String get ordersFilterFailed => 'Failed';

  @override
  String get ordersFilterCanceled => 'Canceled';

  @override
  String get ordersFilterRefunded => 'Refunded';

  @override
  String get ordersEmptyTitle => 'No orders yet';

  @override
  String get ordersEmptyBody => 'Orders you place on TKT House appear here.';

  @override
  String orderNumber(String number) {
    return 'Order #$number';
  }

  @override
  String orderPlacedOn(String date) {
    return 'Placed $date';
  }

  @override
  String get orderSummary => 'Summary';

  @override
  String get orderSubtotal => 'Subtotal';

  @override
  String get orderDiscount => 'Discount';

  @override
  String get orderTotal => 'Total';

  @override
  String get orderPaymentMethod => 'Payment method';

  @override
  String get orderPaymentStatus => 'Payment';

  @override
  String get orderAttendees => 'Attendees';

  @override
  String get orderPaymentOverdue =>
      'The payment window for this order has passed.';

  @override
  String get orderPayOnWebsite =>
      'To pay for this order, use the payment link from your email.';

  @override
  String get ticketsUpcoming => 'Upcoming';

  @override
  String get ticketsPast => 'Past';

  @override
  String get ticketsEmptyTitle => 'No tickets here';

  @override
  String get ticketsEmptyBody => 'Tickets from your paid orders appear here.';

  @override
  String get ticketHolder => 'Holder';

  @override
  String get ticketType => 'Ticket';

  @override
  String get ticketShowAtEntrance => 'Show this QR code at the entrance.';

  @override
  String get ticketQrHiddenUsed => 'This ticket has already been used.';

  @override
  String get ticketQrHiddenCanceled => 'This ticket was canceled.';

  @override
  String get ticketQrHiddenRefunded =>
      'This ticket was refunded and can no longer be used.';

  @override
  String get ticketQrLocked =>
      'Your QR code will appear here closer to the event.';

  @override
  String get ticketGiftedToYou => 'Assigned to you';

  @override
  String get ticketStatusValid => 'Valid';

  @override
  String get ticketStatusUsed => 'Used';

  @override
  String get ticketStatusCanceled => 'Canceled';

  @override
  String get ticketStatusRefunded => 'Refunded';

  @override
  String get ticketStatusEventEnded => 'Event ended';

  @override
  String get ticketViewOrder => 'View order';

  @override
  String get errorNetwork =>
      'You\'re offline. Check your connection and try again.';

  @override
  String get errorTimeout => 'The connection timed out. Please try again.';

  @override
  String get errorServer =>
      'Something went wrong on our side. Please try again.';

  @override
  String get errorNotFound => 'We couldn\'t find that.';

  @override
  String get errorRateLimited => 'Too many attempts. Please wait a moment.';

  @override
  String get errorGeneric => 'Something went wrong. Please try again.';

  @override
  String get errorSessionExpired =>
      'Your session has ended. Please sign in again.';

  @override
  String get retry => 'Try again';

  @override
  String get loading => 'Loading';

  @override
  String get stepTickets => 'Tickets';

  @override
  String get stepDetails => 'Your details';

  @override
  String get stepHolders => 'Ticket holders';

  @override
  String get stepReview => 'Review & pay';

  @override
  String stepOf(int current, int total) {
    return 'Step $current of $total';
  }

  @override
  String get checkoutSelectTickets => 'Choose your tickets';

  @override
  String get checkoutNoTicketsAvailable =>
      'No tickets are available for this event right now.';

  @override
  String checkoutPeople(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count tickets',
      one: '1 ticket',
    );
    return '$_temp0';
  }

  @override
  String get checkoutContinue => 'Continue';

  @override
  String get checkoutUpdatingPrice => 'Updating price…';

  @override
  String quantityIncrease(String name) {
    return 'Add one $name ticket';
  }

  @override
  String quantityDecrease(String name) {
    return 'Remove one $name ticket';
  }

  @override
  String get quantityCoupleHint => 'Booked as a pair (2 tickets)';

  @override
  String get buyerTitle => 'Who\'s booking?';

  @override
  String get buyerGuestNote =>
      'No account or password needed. We\'ll email you a code to confirm your email — your tickets will be in the app and in your inbox.';

  @override
  String get buyerHaveAccount => 'Already have an account?';

  @override
  String buyerSignedInAs(String email) {
    return 'Booking as $email';
  }

  @override
  String get fieldFullName => 'Full name';

  @override
  String get verifyCheckoutTitle => 'Confirm your email';

  @override
  String verifyCheckoutBody(String email) {
    return 'Enter the 6-digit code we sent to $email. Your booking details are kept.';
  }

  @override
  String get changeEmail => 'Change email';

  @override
  String get holdersTitle => 'Who\'s going?';

  @override
  String get holdersBody =>
      'Each ticket carries its holder\'s details. Holders can\'t be changed after the tickets are issued.';

  @override
  String holderTicket(int number, String name) {
    return 'Ticket $number · $name';
  }

  @override
  String holderCouplePerson(int position) {
    return 'Couple ticket · person $position of 2';
  }

  @override
  String get holderSameAsBuyer => 'Same as buyer';

  @override
  String get fieldGender => 'Gender';

  @override
  String get genderMale => 'Male';

  @override
  String get genderFemale => 'Female';

  @override
  String genderOnly(String gender) {
    return '$gender only';
  }

  @override
  String get fieldSocialProfile => 'Instagram or social profile';

  @override
  String get validationName => 'Please enter a valid name (letters only).';

  @override
  String get validationGender => 'Please choose a gender.';

  @override
  String get reviewTitle => 'Review your booking';

  @override
  String get reviewTickets => 'Tickets';

  @override
  String get reviewBuyer => 'Contact';

  @override
  String get reviewEdit => 'Edit';

  @override
  String get promoTitle => 'Promo code';

  @override
  String get promoApply => 'Apply';

  @override
  String get promoRemove => 'Remove';

  @override
  String promoApplied(String code) {
    return '$code applied';
  }

  @override
  String get paymentMethodTitle => 'Payment method';

  @override
  String get paymentMethodsEmpty =>
      'Online payment isn\'t available right now. Please try again later or book on the website.';

  @override
  String get approvalReviewNote =>
      'This event needs the organiser\'s approval. You\'ll pay only after your booking request is approved.';

  @override
  String get termsNote =>
      'By continuing you agree to our Terms and Privacy Policy.';

  @override
  String get securePaymentNote =>
      'You\'ll pay on a secure payment page. TKT House never sees or stores your card details.';

  @override
  String payNow(String amount) {
    return 'Pay $amount';
  }

  @override
  String get payNowShort => 'Pay now';

  @override
  String get submitForApproval => 'Send booking request';

  @override
  String get noticeOrderAlreadyCreated =>
      'This booking was already submitted. Check My Orders before booking again.';

  @override
  String unpaidOrderBanner(String number) {
    return 'Order #$number is waiting for payment.';
  }

  @override
  String get continuePayment => 'Continue payment';

  @override
  String get startOver => 'Start a new booking';

  @override
  String pendingPaymentHome(String number) {
    return 'Finish paying for order #$number';
  }

  @override
  String get orderCanPayNote => 'This order is waiting for payment.';

  @override
  String get bookOnWebsite => 'Book on the website';

  @override
  String get paymentTitle => 'Payment';

  @override
  String get paymentOpening => 'Opening the secure payment page…';

  @override
  String get paymentInBrowser =>
      'Complete the payment on the secure page, then come back here. We\'ll confirm it with the payment provider.';

  @override
  String get paymentReopen => 'Open the payment page again';

  @override
  String get paymentCheckNow => 'Check payment status';

  @override
  String get paymentChecking => 'Confirming your payment…';

  @override
  String get paymentPendingTitle => 'Your payment is being confirmed';

  @override
  String get paymentPendingBody =>
      'The payment provider hasn\'t confirmed it yet. This usually takes a moment — we\'re checking.';

  @override
  String get paymentPendingSlow =>
      'Still waiting for confirmation. You can leave this screen — your order and tickets update in My Orders as soon as it\'s confirmed.';

  @override
  String get paymentFailedTitle => 'Payment didn\'t go through';

  @override
  String get paymentFailedBody =>
      'No payment was confirmed for this attempt. You can try again or choose another payment method.';

  @override
  String get paymentUnpaidTitle => 'Payment not completed';

  @override
  String paymentUnpaidBody(String deadline) {
    return 'Your order is saved. Pay before $deadline to keep it.';
  }

  @override
  String get paymentUnpaidBodyNoDeadline =>
      'Your order is saved. Complete the payment to get your tickets.';

  @override
  String get paymentClosedTitle => 'This order is closed';

  @override
  String get paymentClosedBody =>
      'It was cancelled or the time to pay ran out. You can book again.';

  @override
  String get paymentReviewTitle => 'Booking request sent';

  @override
  String get paymentReviewBody =>
      'The organiser will review your request. We\'ll email you, and you can pay from My Orders once it\'s approved.';

  @override
  String get paymentOtherBody =>
      'Check My Orders for the latest status of this order.';

  @override
  String get payWithAnotherMethod => 'Use another payment method';

  @override
  String get bookAgain => 'Book again';

  @override
  String get browserFailed =>
      'We couldn\'t open the payment page. Please try again.';

  @override
  String get confirmationTitle => 'You\'re going!';

  @override
  String get confirmationBody => 'Payment confirmed. Your tickets are ready.';

  @override
  String get confirmationTicketsPending =>
      'Payment confirmed. Your tickets are being issued and will appear in My Tickets shortly.';

  @override
  String get viewMyTickets => 'View my tickets';

  @override
  String get viewOrder => 'View order';

  @override
  String get continueBooking => 'Continue Booking';

  @override
  String get eventEnded => 'Event Ended';

  @override
  String get eventEndedNote => 'This event has ended. Booking is closed.';

  @override
  String get ticketsSubtotal => 'Tickets subtotal';

  @override
  String get subtotalHint => 'Fees and discounts are confirmed at checkout';

  @override
  String get selectTicketsToContinue => 'Select tickets to continue';

  @override
  String get limitedOffer => 'Limited offer';

  @override
  String offerEnds(String date) {
    return 'Offer ends $date';
  }

  @override
  String soldOutTickets(int count) {
    return 'Sold-out tickets ($count)';
  }

  @override
  String get readMore => 'Read more';

  @override
  String get showLess => 'Show less';

  @override
  String get chooseTickets => 'Choose tickets';

  @override
  String get editProfile => 'Edit profile';

  @override
  String get profileTitle => 'Profile';

  @override
  String get save => 'Save';

  @override
  String get profileSaved => 'Your details were saved.';

  @override
  String get emailSection => 'Email address';

  @override
  String get changeEmailAction => 'Change email';

  @override
  String get newEmail => 'New email';

  @override
  String get currentPassword => 'Current password';

  @override
  String get emailChangeCodeHint =>
      'We\'ll send a 6-digit code to the new address. Your email changes only after you enter it.';

  @override
  String get emailChanged => 'Your email was updated.';

  @override
  String get confirmEmailChange => 'Confirm new email';

  @override
  String get reauthNeeded =>
      'For your security, sign out and sign in again with an email code, then try again.';

  @override
  String get passwordSection => 'Password';

  @override
  String get setPasswordAction => 'Set a password';

  @override
  String get setPasswordBody =>
      'You sign in with email codes. Add a password to also sign in with it.';

  @override
  String get passwordSetDone => 'Your password is set.';

  @override
  String get changePasswordHint =>
      'To change your password, sign out and use \"Forgot password\".';

  @override
  String get deleteAccount => 'Delete account';

  @override
  String get deleteAccountBody =>
      'This sends a deletion request. Your account is not deleted straight away: our team reviews it and emails you once your account has been deleted. If you have tickets for an upcoming event, an unpaid order or a refund in progress, we finish those first so your tickets keep working. Orders, payments and invoices are kept without your personal details, as the law requires. You will be signed out on every device and app notifications stop.';

  @override
  String get deleteReason => 'Reason (optional)';

  @override
  String get deleteAccountConfirm => 'Request deletion';

  @override
  String get deleteAccountUnderstand =>
      'I understand that once my account is deleted I can\'t sign in or see my orders and tickets.';

  @override
  String deletionRequestedAgain(String reference) {
    return 'You already have an open deletion request ($reference). We\'ll email you once your account has been deleted.';
  }

  @override
  String get deletionStatusTitle => 'Deletion requested';

  @override
  String deletionStatusBody(String reference, String date) {
    return 'Request $reference, sent $date. Our team is reviewing it. We\'ll email you once your account has been deleted. Until then you can still see your tickets.';
  }

  @override
  String deletionStatusOnHold(String reference) {
    return 'Request $reference: your account can\'t be deleted yet (for example because of tickets for an upcoming event). We emailed you the reason and will complete it afterwards.';
  }

  @override
  String deletionRequested(String reference) {
    return 'Request $reference received. Your account is not deleted yet. We\'ll email you once it is.';
  }

  @override
  String get helpSupport => 'Help & support';

  @override
  String get contactUs => 'Contact us';

  @override
  String get privacyPolicy => 'Privacy policy';

  @override
  String get refundsCancellations => 'Refunds & cancellations';

  @override
  String get termsConditions => 'Terms & conditions';

  @override
  String get notificationsTitle => 'Notifications';

  @override
  String get notifTransactional => 'Orders & tickets';

  @override
  String get notifTransactionalBody =>
      'Payment confirmations, tickets ready, refunds and changes to your events.';

  @override
  String get notifReminders => 'Event reminders';

  @override
  String get notifRemindersBody =>
      'A reminder the day before an event you have tickets for.';

  @override
  String get notifMarketing => 'News & offers';

  @override
  String get notifMarketingBody =>
      'New events and offers. Off unless you turn it on.';

  @override
  String get pushOffInSystem =>
      'Notifications are off for TKT House on this device.';

  @override
  String get enablePush => 'Turn on notifications';

  @override
  String get pushNotAvailable =>
      'Push notifications are not available in this version. Your choices are saved for when they are.';

  @override
  String get downloadTicketPdf => 'Download ticket (PDF)';

  @override
  String get downloadInvoice => 'Download invoice (PDF)';

  @override
  String get preparingDocument => 'Preparing your file…';

  @override
  String get open => 'Open';

  @override
  String get staffEntry => 'Event staff';

  @override
  String get staffEntrySubtitle =>
      'Scan tickets at the door (staff accounts only)';

  @override
  String get staffSignInTitle => 'Staff scanner sign-in';

  @override
  String get staffSignInHint =>
      'Use your TKT House staff account. Only accounts an administrator has given scanner access can sign in.';

  @override
  String get staffLoginField => 'Username or e-mail';

  @override
  String get staffPasswordField => 'Password';

  @override
  String get staffNotPermitted =>
      'This account does not have scanner access. Ask an administrator.';

  @override
  String get staffSignOut => 'Sign out of scanner';

  @override
  String get staffChooseEvent => 'Choose an event';

  @override
  String get staffNoEvents =>
      'No events are open for scanning on your account. Ask an administrator.';

  @override
  String staffSignedInAs(String name) {
    return 'Signed in as $name';
  }

  @override
  String get staffSessionExpired =>
      'Your scanner session ended. Please sign in again.';

  @override
  String get staffOfflineBanner =>
      'Offline — not connected to TKT House. Do not admit anyone until the scanner is back online.';

  @override
  String get staffSwitchEvent => 'Switch event';

  @override
  String get staffDashboard => 'Door summary';

  @override
  String get scanResultReady => 'Valid ticket — not checked in yet';

  @override
  String get scanCheckIn => 'Check in';

  @override
  String get scanNotNow => 'Don\'t check in — scan next';

  @override
  String get scanResultAdmitted => 'Valid — admit';

  @override
  String get scanResultAlreadyCheckedIn => 'Already checked in — do not admit';

  @override
  String scanResultCheckedInAt(String time) {
    return 'Checked in at $time';
  }

  @override
  String get scanResultCanceled => 'Canceled — do not admit';

  @override
  String get scanResultRefunded => 'Refunded — do not admit';

  @override
  String get scanResultWrongEvent => 'Wrong event — do not admit';

  @override
  String scanResultWrongEventDetail(String event) {
    return 'This ticket is for: $event';
  }

  @override
  String get scanResultInvalid => 'Invalid QR — no ticket found';

  @override
  String get scanResultOffline =>
      'Offline — no answer from TKT House. Do not admit.';

  @override
  String get scanResultTimeout =>
      'No answer in time — do not admit yet. Scan again: if it then says “Already checked in” a moment ago, the first scan went through.';

  @override
  String get scanResultSessionExpired =>
      'Scanner session ended — sign in again';

  @override
  String get scanResultEventNotPermitted => 'You may not scan for this event';

  @override
  String scanResultRateLimited(int seconds) {
    return 'Too many lookups — wait $seconds seconds';
  }

  @override
  String get scanResultDisabled =>
      'The app scanner is switched off. Use the website scanner.';

  @override
  String get scanResultError =>
      'Something went wrong — do not admit. Scan again.';

  @override
  String get scanHolder => 'Holder';

  @override
  String get scanTicketType => 'Type';

  @override
  String get scanTicketNumber => 'Ticket';

  @override
  String get scanContinue => 'Continue scanning';

  @override
  String get scanManualEntry => 'Enter ticket number';

  @override
  String get scanManualHint => 'Ticket number or code';

  @override
  String get scanCheck => 'Check ticket';

  @override
  String get scanTorch => 'Flashlight';

  @override
  String get scanSwitchCamera => 'Switch camera';

  @override
  String get scanCameraDenied =>
      'Camera access is off. Allow camera access for TKT House in your phone\'s Settings, or enter ticket numbers by hand.';

  @override
  String get scanCameraUnavailable =>
      'The camera could not start on this device. You can enter ticket numbers by hand.';

  @override
  String get scanAimHint => 'Point the camera at the ticket QR code';

  @override
  String get scanChecking => 'Checking with TKT House…';

  @override
  String get dashCheckedIn => 'Checked in';

  @override
  String get dashRemaining => 'Not yet in';

  @override
  String get dashRejected => 'Rejected scans';

  @override
  String get dashCanceled => 'Canceled';

  @override
  String get dashRefunded => 'Refunded';

  @override
  String get dashRecent => 'Recent scans';

  @override
  String get dashLoadMore => 'Load more';

  @override
  String dashUpdatedAt(String time) {
    return 'Counted by the server at $time';
  }

  @override
  String get dashByMe => 'you';

  @override
  String get dashNoScans => 'No scans yet.';

  @override
  String get dashLastResult => 'Last result on this phone';

  @override
  String get dashOpenScanner => 'Open scanner';
}
