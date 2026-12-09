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
  String get notificationsComingSoonTitle => 'Notifications are coming soon';

  @override
  String get notificationsComingSoonBody =>
      'You will see order and ticket updates here in a future version. No notifications have been sent from the app.';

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
}
