import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/widgets.dart';
import 'package:material_ui/material_ui.dart' show GlobalMaterialLocalizations;
import 'package:intl/intl.dart' as intl;

import 'app_localizations_ar.dart';
import 'app_localizations_en.dart';

// ignore_for_file: type=lint

/// Callers can lookup localized strings with an instance of AppLocalizations
/// returned by `AppLocalizations.of(context)`.
///
/// Applications need to include `AppLocalizations.delegate()` in their app's
/// `localizationDelegates` list, and the locales they support in the app's
/// `supportedLocales` list. For example:
///
/// ```dart
/// import 'generated/app_localizations.dart';
///
/// return MaterialApp(
///   localizationsDelegates: AppLocalizations.localizationsDelegates,
///   supportedLocales: AppLocalizations.supportedLocales,
///   home: MyApplicationHome(),
/// );
/// ```
///
/// ## Update pubspec.yaml
///
/// Please make sure to update your pubspec.yaml to include the following
/// packages:
///
/// ```yaml
/// dependencies:
///   # Internationalization support.
///   flutter_localizations:
///     sdk: flutter
///   intl: any # Use the pinned version from flutter_localizations
///
///   # Rest of dependencies
/// ```
///
/// ## iOS Applications
///
/// iOS applications define key application metadata, including supported
/// locales, in an Info.plist file that is built into the application bundle.
/// To configure the locales supported by your app, you’ll need to edit this
/// file.
///
/// First, open your project’s ios/Runner.xcworkspace Xcode workspace file.
/// Then, in the Project Navigator, open the Info.plist file under the Runner
/// project’s Runner folder.
///
/// Next, select the Information Property List item, select Add Item from the
/// Editor menu, then select Localizations from the pop-up menu.
///
/// Select and expand the newly-created Localizations item then, for each
/// locale your application supports, add a new item and select the locale
/// you wish to add from the pop-up menu in the Value field. This list should
/// be consistent with the languages listed in the AppLocalizations.supportedLocales
/// property.
abstract class AppLocalizations {
  AppLocalizations(String locale)
    : localeName = intl.Intl.canonicalizedLocale(locale.toString());

  final String localeName;

  static AppLocalizations of(BuildContext context) {
    return Localizations.of<AppLocalizations>(context, AppLocalizations)!;
  }

  static const LocalizationsDelegate<AppLocalizations> delegate =
      _AppLocalizationsDelegate();

  /// A list of this localizations delegate along with the default localizations
  /// delegates.
  ///
  /// Returns a list of localizations delegates containing this delegate along with
  /// GlobalMaterialLocalizations.delegates.
  ///
  /// Additional delegates can be added by appending to this list in
  /// MaterialApp. This list does not have to be used at all if a custom list
  /// of delegates is preferred or required.
  static const List<LocalizationsDelegate<dynamic>> localizationsDelegates =
      <LocalizationsDelegate<dynamic>>[
        delegate,
        ...GlobalMaterialLocalizations.delegates,
      ];

  /// A list of this localizations delegate's supported locales.
  static const List<Locale> supportedLocales = <Locale>[
    Locale('ar'),
    Locale('en'),
  ];

  /// No description provided for @appTitle.
  ///
  /// In en, this message translates to:
  /// **'TKT House'**
  String get appTitle;

  /// No description provided for @navHome.
  ///
  /// In en, this message translates to:
  /// **'Home'**
  String get navHome;

  /// No description provided for @navEvents.
  ///
  /// In en, this message translates to:
  /// **'Events'**
  String get navEvents;

  /// No description provided for @navTickets.
  ///
  /// In en, this message translates to:
  /// **'Tickets'**
  String get navTickets;

  /// No description provided for @navAccount.
  ///
  /// In en, this message translates to:
  /// **'Account'**
  String get navAccount;

  /// No description provided for @homeGreeting.
  ///
  /// In en, this message translates to:
  /// **'Tonight starts here'**
  String get homeGreeting;

  /// No description provided for @homeFeatured.
  ///
  /// In en, this message translates to:
  /// **'Featured'**
  String get homeFeatured;

  /// No description provided for @homeUpcoming.
  ///
  /// In en, this message translates to:
  /// **'Upcoming events'**
  String get homeUpcoming;

  /// No description provided for @seeAll.
  ///
  /// In en, this message translates to:
  /// **'See all'**
  String get seeAll;

  /// No description provided for @eventsTitle.
  ///
  /// In en, this message translates to:
  /// **'Events'**
  String get eventsTitle;

  /// No description provided for @eventsUpcoming.
  ///
  /// In en, this message translates to:
  /// **'Upcoming'**
  String get eventsUpcoming;

  /// No description provided for @eventsPrevious.
  ///
  /// In en, this message translates to:
  /// **'Previous'**
  String get eventsPrevious;

  /// No description provided for @eventsSearchHint.
  ///
  /// In en, this message translates to:
  /// **'Search events or venues'**
  String get eventsSearchHint;

  /// No description provided for @eventsEmptyTitle.
  ///
  /// In en, this message translates to:
  /// **'No events found'**
  String get eventsEmptyTitle;

  /// No description provided for @eventsEmptyBody.
  ///
  /// In en, this message translates to:
  /// **'Check back soon for new events.'**
  String get eventsEmptyBody;

  /// No description provided for @eventsSearchEmptyBody.
  ///
  /// In en, this message translates to:
  /// **'Try a different search.'**
  String get eventsSearchEmptyBody;

  /// No description provided for @priceFrom.
  ///
  /// In en, this message translates to:
  /// **'From {price}'**
  String priceFrom(String price);

  /// No description provided for @free.
  ///
  /// In en, this message translates to:
  /// **'Free'**
  String get free;

  /// No description provided for @soldOut.
  ///
  /// In en, this message translates to:
  /// **'Sold out'**
  String get soldOut;

  /// No description provided for @ended.
  ///
  /// In en, this message translates to:
  /// **'Ended'**
  String get ended;

  /// No description provided for @onSale.
  ///
  /// In en, this message translates to:
  /// **'On sale'**
  String get onSale;

  /// No description provided for @eventAbout.
  ///
  /// In en, this message translates to:
  /// **'About'**
  String get eventAbout;

  /// No description provided for @eventLineup.
  ///
  /// In en, this message translates to:
  /// **'Lineup'**
  String get eventLineup;

  /// No description provided for @eventHouseRules.
  ///
  /// In en, this message translates to:
  /// **'House rules'**
  String get eventHouseRules;

  /// No description provided for @eventTickets.
  ///
  /// In en, this message translates to:
  /// **'Tickets'**
  String get eventTickets;

  /// No description provided for @eventFees.
  ///
  /// In en, this message translates to:
  /// **'Fees are added at checkout'**
  String get eventFees;

  /// No description provided for @eventLocation.
  ///
  /// In en, this message translates to:
  /// **'Location'**
  String get eventLocation;

  /// No description provided for @eventOpenMap.
  ///
  /// In en, this message translates to:
  /// **'Open in maps'**
  String get eventOpenMap;

  /// No description provided for @eventApprovalNote.
  ///
  /// In en, this message translates to:
  /// **'Bookings for this event are reviewed before payment.'**
  String get eventApprovalNote;

  /// No description provided for @ticketsAvailable.
  ///
  /// In en, this message translates to:
  /// **'Available'**
  String get ticketsAvailable;

  /// No description provided for @ticketCouple.
  ///
  /// In en, this message translates to:
  /// **'Couple · 2 people'**
  String get ticketCouple;

  /// No description provided for @ticketMaxPerOrder.
  ///
  /// In en, this message translates to:
  /// **'Up to {count} per order'**
  String ticketMaxPerOrder(int count);

  /// No description provided for @ticketOfferEnds.
  ///
  /// In en, this message translates to:
  /// **'Offer ends {date}'**
  String ticketOfferEnds(String date);

  /// No description provided for @bookTickets.
  ///
  /// In en, this message translates to:
  /// **'Book tickets'**
  String get bookTickets;

  /// No description provided for @bookingClosed.
  ///
  /// In en, this message translates to:
  /// **'Booking closed'**
  String get bookingClosed;

  /// No description provided for @checkoutComingSoonTitle.
  ///
  /// In en, this message translates to:
  /// **'Checkout is coming soon'**
  String get checkoutComingSoonTitle;

  /// No description provided for @checkoutComingSoonBody.
  ///
  /// In en, this message translates to:
  /// **'In-app booking and payment are not available yet. Nothing has been booked and you have not been charged. You can book this event on tkthouse.com.'**
  String get checkoutComingSoonBody;

  /// No description provided for @notYetAvailable.
  ///
  /// In en, this message translates to:
  /// **'Not yet available'**
  String get notYetAvailable;

  /// No description provided for @loginTitle.
  ///
  /// In en, this message translates to:
  /// **'Sign in'**
  String get loginTitle;

  /// No description provided for @loginSubtitle.
  ///
  /// In en, this message translates to:
  /// **'Access your orders and tickets.'**
  String get loginSubtitle;

  /// No description provided for @loginWithPassword.
  ///
  /// In en, this message translates to:
  /// **'Password'**
  String get loginWithPassword;

  /// No description provided for @loginWithCode.
  ///
  /// In en, this message translates to:
  /// **'Email code'**
  String get loginWithCode;

  /// No description provided for @fieldEmailOrUsername.
  ///
  /// In en, this message translates to:
  /// **'Email or username'**
  String get fieldEmailOrUsername;

  /// No description provided for @fieldEmail.
  ///
  /// In en, this message translates to:
  /// **'Email'**
  String get fieldEmail;

  /// No description provided for @fieldPassword.
  ///
  /// In en, this message translates to:
  /// **'Password'**
  String get fieldPassword;

  /// No description provided for @fieldConfirmPassword.
  ///
  /// In en, this message translates to:
  /// **'Confirm password'**
  String get fieldConfirmPassword;

  /// No description provided for @fieldName.
  ///
  /// In en, this message translates to:
  /// **'Full name'**
  String get fieldName;

  /// No description provided for @fieldPhone.
  ///
  /// In en, this message translates to:
  /// **'Phone number'**
  String get fieldPhone;

  /// No description provided for @fieldCode.
  ///
  /// In en, this message translates to:
  /// **'6-digit code'**
  String get fieldCode;

  /// No description provided for @signIn.
  ///
  /// In en, this message translates to:
  /// **'Sign in'**
  String get signIn;

  /// No description provided for @sendCode.
  ///
  /// In en, this message translates to:
  /// **'Send code'**
  String get sendCode;

  /// No description provided for @verify.
  ///
  /// In en, this message translates to:
  /// **'Verify'**
  String get verify;

  /// No description provided for @resendCode.
  ///
  /// In en, this message translates to:
  /// **'Resend code'**
  String get resendCode;

  /// No description provided for @resendIn.
  ///
  /// In en, this message translates to:
  /// **'Resend in {seconds}s'**
  String resendIn(int seconds);

  /// No description provided for @codeSentTo.
  ///
  /// In en, this message translates to:
  /// **'We sent a code to {email}'**
  String codeSentTo(String email);

  /// No description provided for @forgotPassword.
  ///
  /// In en, this message translates to:
  /// **'Forgot password?'**
  String get forgotPassword;

  /// No description provided for @forgotPasswordTitle.
  ///
  /// In en, this message translates to:
  /// **'Reset password'**
  String get forgotPasswordTitle;

  /// No description provided for @forgotPasswordBody.
  ///
  /// In en, this message translates to:
  /// **'Enter your email and we\'ll send you a link to reset your password on tkthouse.com.'**
  String get forgotPasswordBody;

  /// No description provided for @sendResetLink.
  ///
  /// In en, this message translates to:
  /// **'Send reset link'**
  String get sendResetLink;

  /// No description provided for @noAccount.
  ///
  /// In en, this message translates to:
  /// **'New to TKT House?'**
  String get noAccount;

  /// No description provided for @createAccount.
  ///
  /// In en, this message translates to:
  /// **'Create account'**
  String get createAccount;

  /// No description provided for @registerTitle.
  ///
  /// In en, this message translates to:
  /// **'Create your account'**
  String get registerTitle;

  /// No description provided for @registerSubtitle.
  ///
  /// In en, this message translates to:
  /// **'We\'ll email you a code to confirm your address.'**
  String get registerSubtitle;

  /// No description provided for @haveAccount.
  ///
  /// In en, this message translates to:
  /// **'Already have an account?'**
  String get haveAccount;

  /// No description provided for @verifyEmailTitle.
  ///
  /// In en, this message translates to:
  /// **'Check your email'**
  String get verifyEmailTitle;

  /// No description provided for @validationRequired.
  ///
  /// In en, this message translates to:
  /// **'This field is required.'**
  String get validationRequired;

  /// No description provided for @validationEmail.
  ///
  /// In en, this message translates to:
  /// **'Enter a valid email address.'**
  String get validationEmail;

  /// No description provided for @validationPasswordLength.
  ///
  /// In en, this message translates to:
  /// **'Use at least 8 characters.'**
  String get validationPasswordLength;

  /// No description provided for @validationPasswordMatch.
  ///
  /// In en, this message translates to:
  /// **'Passwords do not match.'**
  String get validationPasswordMatch;

  /// No description provided for @validationCode.
  ///
  /// In en, this message translates to:
  /// **'Enter the 6-digit code.'**
  String get validationCode;

  /// No description provided for @validationPhone.
  ///
  /// In en, this message translates to:
  /// **'Enter a valid phone number.'**
  String get validationPhone;

  /// No description provided for @selectCountry.
  ///
  /// In en, this message translates to:
  /// **'Select country'**
  String get selectCountry;

  /// No description provided for @accountTitle.
  ///
  /// In en, this message translates to:
  /// **'Account'**
  String get accountTitle;

  /// No description provided for @accountSignedOutTitle.
  ///
  /// In en, this message translates to:
  /// **'Your tickets, in your pocket'**
  String get accountSignedOutTitle;

  /// No description provided for @accountSignedOutBody.
  ///
  /// In en, this message translates to:
  /// **'Sign in to see your orders and digital tickets.'**
  String get accountSignedOutBody;

  /// No description provided for @myOrders.
  ///
  /// In en, this message translates to:
  /// **'My orders'**
  String get myOrders;

  /// No description provided for @myTickets.
  ///
  /// In en, this message translates to:
  /// **'My tickets'**
  String get myTickets;

  /// No description provided for @notifications.
  ///
  /// In en, this message translates to:
  /// **'Notifications'**
  String get notifications;

  /// No description provided for @language.
  ///
  /// In en, this message translates to:
  /// **'Language'**
  String get language;

  /// No description provided for @languageSystem.
  ///
  /// In en, this message translates to:
  /// **'System'**
  String get languageSystem;

  /// No description provided for @signOut.
  ///
  /// In en, this message translates to:
  /// **'Sign out'**
  String get signOut;

  /// No description provided for @signOutConfirm.
  ///
  /// In en, this message translates to:
  /// **'Sign out of TKT House on this device?'**
  String get signOutConfirm;

  /// No description provided for @cancel.
  ///
  /// In en, this message translates to:
  /// **'Cancel'**
  String get cancel;

  /// No description provided for @ordersCount.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =0{No orders} =1{1 order} other{{count} orders}}'**
  String ordersCount(int count);

  /// No description provided for @ticketsCount.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =0{No tickets} =1{1 ticket} other{{count} tickets}}'**
  String ticketsCount(int count);

  /// No description provided for @ordersFilterAll.
  ///
  /// In en, this message translates to:
  /// **'All'**
  String get ordersFilterAll;

  /// No description provided for @ordersFilterPaid.
  ///
  /// In en, this message translates to:
  /// **'Paid'**
  String get ordersFilterPaid;

  /// No description provided for @ordersFilterPending.
  ///
  /// In en, this message translates to:
  /// **'Pending'**
  String get ordersFilterPending;

  /// No description provided for @ordersFilterFailed.
  ///
  /// In en, this message translates to:
  /// **'Failed'**
  String get ordersFilterFailed;

  /// No description provided for @ordersFilterCanceled.
  ///
  /// In en, this message translates to:
  /// **'Canceled'**
  String get ordersFilterCanceled;

  /// No description provided for @ordersFilterRefunded.
  ///
  /// In en, this message translates to:
  /// **'Refunded'**
  String get ordersFilterRefunded;

  /// No description provided for @ordersEmptyTitle.
  ///
  /// In en, this message translates to:
  /// **'No orders yet'**
  String get ordersEmptyTitle;

  /// No description provided for @ordersEmptyBody.
  ///
  /// In en, this message translates to:
  /// **'Orders you place on TKT House appear here.'**
  String get ordersEmptyBody;

  /// No description provided for @orderNumber.
  ///
  /// In en, this message translates to:
  /// **'Order #{number}'**
  String orderNumber(String number);

  /// No description provided for @orderPlacedOn.
  ///
  /// In en, this message translates to:
  /// **'Placed {date}'**
  String orderPlacedOn(String date);

  /// No description provided for @orderSummary.
  ///
  /// In en, this message translates to:
  /// **'Summary'**
  String get orderSummary;

  /// No description provided for @orderSubtotal.
  ///
  /// In en, this message translates to:
  /// **'Subtotal'**
  String get orderSubtotal;

  /// No description provided for @orderDiscount.
  ///
  /// In en, this message translates to:
  /// **'Discount'**
  String get orderDiscount;

  /// No description provided for @orderTotal.
  ///
  /// In en, this message translates to:
  /// **'Total'**
  String get orderTotal;

  /// No description provided for @orderPaymentMethod.
  ///
  /// In en, this message translates to:
  /// **'Payment method'**
  String get orderPaymentMethod;

  /// No description provided for @orderPaymentStatus.
  ///
  /// In en, this message translates to:
  /// **'Payment'**
  String get orderPaymentStatus;

  /// No description provided for @orderAttendees.
  ///
  /// In en, this message translates to:
  /// **'Attendees'**
  String get orderAttendees;

  /// No description provided for @orderPaymentOverdue.
  ///
  /// In en, this message translates to:
  /// **'The payment window for this order has passed.'**
  String get orderPaymentOverdue;

  /// No description provided for @orderPayOnWebsite.
  ///
  /// In en, this message translates to:
  /// **'To pay for this order, use the payment link from your email.'**
  String get orderPayOnWebsite;

  /// No description provided for @ticketsUpcoming.
  ///
  /// In en, this message translates to:
  /// **'Upcoming'**
  String get ticketsUpcoming;

  /// No description provided for @ticketsPast.
  ///
  /// In en, this message translates to:
  /// **'Past'**
  String get ticketsPast;

  /// No description provided for @ticketsEmptyTitle.
  ///
  /// In en, this message translates to:
  /// **'No tickets here'**
  String get ticketsEmptyTitle;

  /// No description provided for @ticketsEmptyBody.
  ///
  /// In en, this message translates to:
  /// **'Tickets from your paid orders appear here.'**
  String get ticketsEmptyBody;

  /// No description provided for @ticketHolder.
  ///
  /// In en, this message translates to:
  /// **'Holder'**
  String get ticketHolder;

  /// No description provided for @ticketType.
  ///
  /// In en, this message translates to:
  /// **'Ticket'**
  String get ticketType;

  /// No description provided for @ticketShowAtEntrance.
  ///
  /// In en, this message translates to:
  /// **'Show this QR code at the entrance.'**
  String get ticketShowAtEntrance;

  /// No description provided for @ticketQrHiddenUsed.
  ///
  /// In en, this message translates to:
  /// **'This ticket has already been used.'**
  String get ticketQrHiddenUsed;

  /// No description provided for @ticketQrHiddenCanceled.
  ///
  /// In en, this message translates to:
  /// **'This ticket was canceled.'**
  String get ticketQrHiddenCanceled;

  /// No description provided for @ticketQrHiddenRefunded.
  ///
  /// In en, this message translates to:
  /// **'This ticket was refunded and can no longer be used.'**
  String get ticketQrHiddenRefunded;

  /// No description provided for @ticketQrLocked.
  ///
  /// In en, this message translates to:
  /// **'Your QR code will appear here closer to the event.'**
  String get ticketQrLocked;

  /// No description provided for @ticketGiftedToYou.
  ///
  /// In en, this message translates to:
  /// **'Assigned to you'**
  String get ticketGiftedToYou;

  /// No description provided for @ticketStatusValid.
  ///
  /// In en, this message translates to:
  /// **'Valid'**
  String get ticketStatusValid;

  /// No description provided for @ticketStatusUsed.
  ///
  /// In en, this message translates to:
  /// **'Used'**
  String get ticketStatusUsed;

  /// No description provided for @ticketStatusCanceled.
  ///
  /// In en, this message translates to:
  /// **'Canceled'**
  String get ticketStatusCanceled;

  /// No description provided for @ticketStatusRefunded.
  ///
  /// In en, this message translates to:
  /// **'Refunded'**
  String get ticketStatusRefunded;

  /// No description provided for @ticketStatusEventEnded.
  ///
  /// In en, this message translates to:
  /// **'Event ended'**
  String get ticketStatusEventEnded;

  /// No description provided for @ticketViewOrder.
  ///
  /// In en, this message translates to:
  /// **'View order'**
  String get ticketViewOrder;

  /// No description provided for @errorNetwork.
  ///
  /// In en, this message translates to:
  /// **'You\'re offline. Check your connection and try again.'**
  String get errorNetwork;

  /// No description provided for @errorTimeout.
  ///
  /// In en, this message translates to:
  /// **'The connection timed out. Please try again.'**
  String get errorTimeout;

  /// No description provided for @errorServer.
  ///
  /// In en, this message translates to:
  /// **'Something went wrong on our side. Please try again.'**
  String get errorServer;

  /// No description provided for @errorNotFound.
  ///
  /// In en, this message translates to:
  /// **'We couldn\'t find that.'**
  String get errorNotFound;

  /// No description provided for @errorRateLimited.
  ///
  /// In en, this message translates to:
  /// **'Too many attempts. Please wait a moment.'**
  String get errorRateLimited;

  /// No description provided for @errorGeneric.
  ///
  /// In en, this message translates to:
  /// **'Something went wrong. Please try again.'**
  String get errorGeneric;

  /// No description provided for @errorSessionExpired.
  ///
  /// In en, this message translates to:
  /// **'Your session has ended. Please sign in again.'**
  String get errorSessionExpired;

  /// No description provided for @retry.
  ///
  /// In en, this message translates to:
  /// **'Try again'**
  String get retry;

  /// No description provided for @loading.
  ///
  /// In en, this message translates to:
  /// **'Loading'**
  String get loading;

  /// No description provided for @stepTickets.
  ///
  /// In en, this message translates to:
  /// **'Tickets'**
  String get stepTickets;

  /// No description provided for @stepDetails.
  ///
  /// In en, this message translates to:
  /// **'Your details'**
  String get stepDetails;

  /// No description provided for @stepHolders.
  ///
  /// In en, this message translates to:
  /// **'Ticket holders'**
  String get stepHolders;

  /// No description provided for @stepReview.
  ///
  /// In en, this message translates to:
  /// **'Review & pay'**
  String get stepReview;

  /// No description provided for @stepOf.
  ///
  /// In en, this message translates to:
  /// **'Step {current} of {total}'**
  String stepOf(int current, int total);

  /// No description provided for @checkoutSelectTickets.
  ///
  /// In en, this message translates to:
  /// **'Choose your tickets'**
  String get checkoutSelectTickets;

  /// No description provided for @checkoutNoTicketsAvailable.
  ///
  /// In en, this message translates to:
  /// **'No tickets are available for this event right now.'**
  String get checkoutNoTicketsAvailable;

  /// No description provided for @checkoutPeople.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 ticket} other{{count} tickets}}'**
  String checkoutPeople(int count);

  /// No description provided for @checkoutContinue.
  ///
  /// In en, this message translates to:
  /// **'Continue'**
  String get checkoutContinue;

  /// No description provided for @checkoutUpdatingPrice.
  ///
  /// In en, this message translates to:
  /// **'Updating price…'**
  String get checkoutUpdatingPrice;

  /// No description provided for @quantityIncrease.
  ///
  /// In en, this message translates to:
  /// **'Add one {name} ticket'**
  String quantityIncrease(String name);

  /// No description provided for @quantityDecrease.
  ///
  /// In en, this message translates to:
  /// **'Remove one {name} ticket'**
  String quantityDecrease(String name);

  /// No description provided for @quantityCoupleHint.
  ///
  /// In en, this message translates to:
  /// **'Booked as a pair (2 tickets)'**
  String get quantityCoupleHint;

  /// No description provided for @buyerTitle.
  ///
  /// In en, this message translates to:
  /// **'Who\'s booking?'**
  String get buyerTitle;

  /// No description provided for @buyerGuestNote.
  ///
  /// In en, this message translates to:
  /// **'No account or password needed. We\'ll email you a code to confirm your email — your tickets will be in the app and in your inbox.'**
  String get buyerGuestNote;

  /// No description provided for @buyerHaveAccount.
  ///
  /// In en, this message translates to:
  /// **'Already have an account?'**
  String get buyerHaveAccount;

  /// No description provided for @buyerSignedInAs.
  ///
  /// In en, this message translates to:
  /// **'Booking as {email}'**
  String buyerSignedInAs(String email);

  /// No description provided for @fieldFullName.
  ///
  /// In en, this message translates to:
  /// **'Full name'**
  String get fieldFullName;

  /// No description provided for @verifyCheckoutTitle.
  ///
  /// In en, this message translates to:
  /// **'Confirm your email'**
  String get verifyCheckoutTitle;

  /// No description provided for @verifyCheckoutBody.
  ///
  /// In en, this message translates to:
  /// **'Enter the 6-digit code we sent to {email}. Your booking details are kept.'**
  String verifyCheckoutBody(String email);

  /// No description provided for @changeEmail.
  ///
  /// In en, this message translates to:
  /// **'Change email'**
  String get changeEmail;

  /// No description provided for @holdersTitle.
  ///
  /// In en, this message translates to:
  /// **'Who\'s going?'**
  String get holdersTitle;

  /// No description provided for @holdersBody.
  ///
  /// In en, this message translates to:
  /// **'Each ticket carries its holder\'s details. Holders can\'t be changed after the tickets are issued.'**
  String get holdersBody;

  /// No description provided for @holderTicket.
  ///
  /// In en, this message translates to:
  /// **'Ticket {number} · {name}'**
  String holderTicket(int number, String name);

  /// No description provided for @holderCouplePerson.
  ///
  /// In en, this message translates to:
  /// **'Couple ticket · person {position} of 2'**
  String holderCouplePerson(int position);

  /// No description provided for @holderSameAsBuyer.
  ///
  /// In en, this message translates to:
  /// **'Same as buyer'**
  String get holderSameAsBuyer;

  /// No description provided for @fieldGender.
  ///
  /// In en, this message translates to:
  /// **'Gender'**
  String get fieldGender;

  /// No description provided for @genderMale.
  ///
  /// In en, this message translates to:
  /// **'Male'**
  String get genderMale;

  /// No description provided for @genderFemale.
  ///
  /// In en, this message translates to:
  /// **'Female'**
  String get genderFemale;

  /// No description provided for @genderOnly.
  ///
  /// In en, this message translates to:
  /// **'{gender} only'**
  String genderOnly(String gender);

  /// No description provided for @fieldSocialProfile.
  ///
  /// In en, this message translates to:
  /// **'Instagram or social profile'**
  String get fieldSocialProfile;

  /// No description provided for @validationName.
  ///
  /// In en, this message translates to:
  /// **'Please enter a valid name (letters only).'**
  String get validationName;

  /// No description provided for @validationGender.
  ///
  /// In en, this message translates to:
  /// **'Please choose a gender.'**
  String get validationGender;

  /// No description provided for @reviewTitle.
  ///
  /// In en, this message translates to:
  /// **'Review your booking'**
  String get reviewTitle;

  /// No description provided for @reviewTickets.
  ///
  /// In en, this message translates to:
  /// **'Tickets'**
  String get reviewTickets;

  /// No description provided for @reviewBuyer.
  ///
  /// In en, this message translates to:
  /// **'Contact'**
  String get reviewBuyer;

  /// No description provided for @reviewEdit.
  ///
  /// In en, this message translates to:
  /// **'Edit'**
  String get reviewEdit;

  /// No description provided for @promoTitle.
  ///
  /// In en, this message translates to:
  /// **'Promo code'**
  String get promoTitle;

  /// No description provided for @promoApply.
  ///
  /// In en, this message translates to:
  /// **'Apply'**
  String get promoApply;

  /// No description provided for @promoRemove.
  ///
  /// In en, this message translates to:
  /// **'Remove'**
  String get promoRemove;

  /// No description provided for @promoApplied.
  ///
  /// In en, this message translates to:
  /// **'{code} applied'**
  String promoApplied(String code);

  /// No description provided for @paymentMethodTitle.
  ///
  /// In en, this message translates to:
  /// **'Payment method'**
  String get paymentMethodTitle;

  /// No description provided for @paymentMethodsEmpty.
  ///
  /// In en, this message translates to:
  /// **'Online payment isn\'t available right now. Please try again later or book on the website.'**
  String get paymentMethodsEmpty;

  /// No description provided for @approvalReviewNote.
  ///
  /// In en, this message translates to:
  /// **'This event needs the organiser\'s approval. You\'ll pay only after your booking request is approved.'**
  String get approvalReviewNote;

  /// No description provided for @termsNote.
  ///
  /// In en, this message translates to:
  /// **'By continuing you agree to our Terms and Privacy Policy.'**
  String get termsNote;

  /// No description provided for @securePaymentNote.
  ///
  /// In en, this message translates to:
  /// **'You\'ll pay on a secure payment page. TKT House never sees or stores your card details.'**
  String get securePaymentNote;

  /// No description provided for @payNow.
  ///
  /// In en, this message translates to:
  /// **'Pay {amount}'**
  String payNow(String amount);

  /// No description provided for @payNowShort.
  ///
  /// In en, this message translates to:
  /// **'Pay now'**
  String get payNowShort;

  /// No description provided for @submitForApproval.
  ///
  /// In en, this message translates to:
  /// **'Send booking request'**
  String get submitForApproval;

  /// No description provided for @noticeOrderAlreadyCreated.
  ///
  /// In en, this message translates to:
  /// **'This booking was already submitted. Check My Orders before booking again.'**
  String get noticeOrderAlreadyCreated;

  /// No description provided for @unpaidOrderBanner.
  ///
  /// In en, this message translates to:
  /// **'Order #{number} is waiting for payment.'**
  String unpaidOrderBanner(String number);

  /// No description provided for @continuePayment.
  ///
  /// In en, this message translates to:
  /// **'Continue payment'**
  String get continuePayment;

  /// No description provided for @startOver.
  ///
  /// In en, this message translates to:
  /// **'Start a new booking'**
  String get startOver;

  /// No description provided for @pendingPaymentHome.
  ///
  /// In en, this message translates to:
  /// **'Finish paying for order #{number}'**
  String pendingPaymentHome(String number);

  /// No description provided for @orderCanPayNote.
  ///
  /// In en, this message translates to:
  /// **'This order is waiting for payment.'**
  String get orderCanPayNote;

  /// No description provided for @bookOnWebsite.
  ///
  /// In en, this message translates to:
  /// **'Book on the website'**
  String get bookOnWebsite;

  /// No description provided for @paymentTitle.
  ///
  /// In en, this message translates to:
  /// **'Payment'**
  String get paymentTitle;

  /// No description provided for @paymentOpening.
  ///
  /// In en, this message translates to:
  /// **'Opening the secure payment page…'**
  String get paymentOpening;

  /// No description provided for @paymentInBrowser.
  ///
  /// In en, this message translates to:
  /// **'Complete the payment on the secure page, then come back here. We\'ll confirm it with the payment provider.'**
  String get paymentInBrowser;

  /// No description provided for @paymentReopen.
  ///
  /// In en, this message translates to:
  /// **'Open the payment page again'**
  String get paymentReopen;

  /// No description provided for @paymentCheckNow.
  ///
  /// In en, this message translates to:
  /// **'Check payment status'**
  String get paymentCheckNow;

  /// No description provided for @paymentChecking.
  ///
  /// In en, this message translates to:
  /// **'Confirming your payment…'**
  String get paymentChecking;

  /// No description provided for @paymentPendingTitle.
  ///
  /// In en, this message translates to:
  /// **'Your payment is being confirmed'**
  String get paymentPendingTitle;

  /// No description provided for @paymentPendingBody.
  ///
  /// In en, this message translates to:
  /// **'The payment provider hasn\'t confirmed it yet. This usually takes a moment — we\'re checking.'**
  String get paymentPendingBody;

  /// No description provided for @paymentPendingSlow.
  ///
  /// In en, this message translates to:
  /// **'Still waiting for confirmation. You can leave this screen — your order and tickets update in My Orders as soon as it\'s confirmed.'**
  String get paymentPendingSlow;

  /// No description provided for @paymentFailedTitle.
  ///
  /// In en, this message translates to:
  /// **'Payment didn\'t go through'**
  String get paymentFailedTitle;

  /// No description provided for @paymentFailedBody.
  ///
  /// In en, this message translates to:
  /// **'No payment was confirmed for this attempt. You can try again or choose another payment method.'**
  String get paymentFailedBody;

  /// No description provided for @paymentUnpaidTitle.
  ///
  /// In en, this message translates to:
  /// **'Payment not completed'**
  String get paymentUnpaidTitle;

  /// No description provided for @paymentUnpaidBody.
  ///
  /// In en, this message translates to:
  /// **'Your order is saved. Pay before {deadline} to keep it.'**
  String paymentUnpaidBody(String deadline);

  /// No description provided for @paymentUnpaidBodyNoDeadline.
  ///
  /// In en, this message translates to:
  /// **'Your order is saved. Complete the payment to get your tickets.'**
  String get paymentUnpaidBodyNoDeadline;

  /// No description provided for @paymentClosedTitle.
  ///
  /// In en, this message translates to:
  /// **'This order is closed'**
  String get paymentClosedTitle;

  /// No description provided for @paymentClosedBody.
  ///
  /// In en, this message translates to:
  /// **'It was cancelled or the time to pay ran out. You can book again.'**
  String get paymentClosedBody;

  /// No description provided for @paymentReviewTitle.
  ///
  /// In en, this message translates to:
  /// **'Booking request sent'**
  String get paymentReviewTitle;

  /// No description provided for @paymentReviewBody.
  ///
  /// In en, this message translates to:
  /// **'The organiser will review your request. We\'ll email you, and you can pay from My Orders once it\'s approved.'**
  String get paymentReviewBody;

  /// No description provided for @paymentOtherBody.
  ///
  /// In en, this message translates to:
  /// **'Check My Orders for the latest status of this order.'**
  String get paymentOtherBody;

  /// No description provided for @payWithAnotherMethod.
  ///
  /// In en, this message translates to:
  /// **'Use another payment method'**
  String get payWithAnotherMethod;

  /// No description provided for @bookAgain.
  ///
  /// In en, this message translates to:
  /// **'Book again'**
  String get bookAgain;

  /// No description provided for @browserFailed.
  ///
  /// In en, this message translates to:
  /// **'We couldn\'t open the payment page. Please try again.'**
  String get browserFailed;

  /// No description provided for @confirmationTitle.
  ///
  /// In en, this message translates to:
  /// **'You\'re going!'**
  String get confirmationTitle;

  /// No description provided for @confirmationBody.
  ///
  /// In en, this message translates to:
  /// **'Payment confirmed. Your tickets are ready.'**
  String get confirmationBody;

  /// No description provided for @confirmationTicketsPending.
  ///
  /// In en, this message translates to:
  /// **'Payment confirmed. Your tickets are being issued and will appear in My Tickets shortly.'**
  String get confirmationTicketsPending;

  /// No description provided for @viewMyTickets.
  ///
  /// In en, this message translates to:
  /// **'View my tickets'**
  String get viewMyTickets;

  /// No description provided for @viewOrder.
  ///
  /// In en, this message translates to:
  /// **'View order'**
  String get viewOrder;

  /// No description provided for @continueBooking.
  ///
  /// In en, this message translates to:
  /// **'Continue Booking'**
  String get continueBooking;

  /// No description provided for @eventEnded.
  ///
  /// In en, this message translates to:
  /// **'Event Ended'**
  String get eventEnded;

  /// No description provided for @eventEndedNote.
  ///
  /// In en, this message translates to:
  /// **'This event has ended. Booking is closed.'**
  String get eventEndedNote;

  /// No description provided for @ticketsSubtotal.
  ///
  /// In en, this message translates to:
  /// **'Tickets subtotal'**
  String get ticketsSubtotal;

  /// No description provided for @subtotalHint.
  ///
  /// In en, this message translates to:
  /// **'Fees and discounts are confirmed at checkout'**
  String get subtotalHint;

  /// No description provided for @selectTicketsToContinue.
  ///
  /// In en, this message translates to:
  /// **'Select tickets to continue'**
  String get selectTicketsToContinue;

  /// No description provided for @limitedOffer.
  ///
  /// In en, this message translates to:
  /// **'Limited offer'**
  String get limitedOffer;

  /// No description provided for @offerEnds.
  ///
  /// In en, this message translates to:
  /// **'Offer ends {date}'**
  String offerEnds(String date);

  /// No description provided for @soldOutTickets.
  ///
  /// In en, this message translates to:
  /// **'Sold-out tickets ({count})'**
  String soldOutTickets(int count);

  /// No description provided for @readMore.
  ///
  /// In en, this message translates to:
  /// **'Read more'**
  String get readMore;

  /// No description provided for @showLess.
  ///
  /// In en, this message translates to:
  /// **'Show less'**
  String get showLess;

  /// No description provided for @chooseTickets.
  ///
  /// In en, this message translates to:
  /// **'Choose tickets'**
  String get chooseTickets;

  /// No description provided for @editProfile.
  ///
  /// In en, this message translates to:
  /// **'Edit profile'**
  String get editProfile;

  /// No description provided for @profileTitle.
  ///
  /// In en, this message translates to:
  /// **'Profile'**
  String get profileTitle;

  /// No description provided for @save.
  ///
  /// In en, this message translates to:
  /// **'Save'**
  String get save;

  /// No description provided for @profileSaved.
  ///
  /// In en, this message translates to:
  /// **'Your details were saved.'**
  String get profileSaved;

  /// No description provided for @emailSection.
  ///
  /// In en, this message translates to:
  /// **'Email address'**
  String get emailSection;

  /// No description provided for @changeEmailAction.
  ///
  /// In en, this message translates to:
  /// **'Change email'**
  String get changeEmailAction;

  /// No description provided for @newEmail.
  ///
  /// In en, this message translates to:
  /// **'New email'**
  String get newEmail;

  /// No description provided for @currentPassword.
  ///
  /// In en, this message translates to:
  /// **'Current password'**
  String get currentPassword;

  /// No description provided for @emailChangeCodeHint.
  ///
  /// In en, this message translates to:
  /// **'We\'ll send a 6-digit code to the new address. Your email changes only after you enter it.'**
  String get emailChangeCodeHint;

  /// No description provided for @emailChanged.
  ///
  /// In en, this message translates to:
  /// **'Your email was updated.'**
  String get emailChanged;

  /// No description provided for @confirmEmailChange.
  ///
  /// In en, this message translates to:
  /// **'Confirm new email'**
  String get confirmEmailChange;

  /// No description provided for @reauthNeeded.
  ///
  /// In en, this message translates to:
  /// **'For your security, sign out and sign in again with an email code, then try again.'**
  String get reauthNeeded;

  /// No description provided for @passwordSection.
  ///
  /// In en, this message translates to:
  /// **'Password'**
  String get passwordSection;

  /// No description provided for @setPasswordAction.
  ///
  /// In en, this message translates to:
  /// **'Set a password'**
  String get setPasswordAction;

  /// No description provided for @setPasswordBody.
  ///
  /// In en, this message translates to:
  /// **'You sign in with email codes. Add a password to also sign in with it.'**
  String get setPasswordBody;

  /// No description provided for @passwordSetDone.
  ///
  /// In en, this message translates to:
  /// **'Your password is set.'**
  String get passwordSetDone;

  /// No description provided for @changePasswordHint.
  ///
  /// In en, this message translates to:
  /// **'To change your password, sign out and use \"Forgot password\".'**
  String get changePasswordHint;

  /// No description provided for @deleteAccount.
  ///
  /// In en, this message translates to:
  /// **'Delete account'**
  String get deleteAccount;

  /// No description provided for @deleteAccountBody.
  ///
  /// In en, this message translates to:
  /// **'This sends a deletion request. Your account is not deleted straight away: our team reviews it and emails you once your account has been deleted. If you have tickets for an upcoming event, an unpaid order or a refund in progress, we finish those first so your tickets keep working. Orders, payments and invoices are kept without your personal details, as the law requires. You will be signed out on every device and app notifications stop.'**
  String get deleteAccountBody;

  /// No description provided for @deleteReason.
  ///
  /// In en, this message translates to:
  /// **'Reason (optional)'**
  String get deleteReason;

  /// No description provided for @deleteAccountConfirm.
  ///
  /// In en, this message translates to:
  /// **'Request deletion'**
  String get deleteAccountConfirm;

  /// No description provided for @deleteAccountUnderstand.
  ///
  /// In en, this message translates to:
  /// **'I understand that once my account is deleted I can\'t sign in or see my orders and tickets.'**
  String get deleteAccountUnderstand;

  /// No description provided for @deletionRequestedAgain.
  ///
  /// In en, this message translates to:
  /// **'You already have an open deletion request ({reference}). We\'ll email you once your account has been deleted.'**
  String deletionRequestedAgain(String reference);

  /// No description provided for @deletionStatusTitle.
  ///
  /// In en, this message translates to:
  /// **'Deletion requested'**
  String get deletionStatusTitle;

  /// No description provided for @deletionStatusBody.
  ///
  /// In en, this message translates to:
  /// **'Request {reference}, sent {date}. Our team is reviewing it. We\'ll email you once your account has been deleted. Until then you can still see your tickets.'**
  String deletionStatusBody(String reference, String date);

  /// No description provided for @deletionStatusOnHold.
  ///
  /// In en, this message translates to:
  /// **'Request {reference}: your account can\'t be deleted yet (for example because of tickets for an upcoming event). We emailed you the reason and will complete it afterwards.'**
  String deletionStatusOnHold(String reference);

  /// No description provided for @deletionRequested.
  ///
  /// In en, this message translates to:
  /// **'Request {reference} received. Your account is not deleted yet. We\'ll email you once it is.'**
  String deletionRequested(String reference);

  /// No description provided for @helpSupport.
  ///
  /// In en, this message translates to:
  /// **'Help & support'**
  String get helpSupport;

  /// No description provided for @contactUs.
  ///
  /// In en, this message translates to:
  /// **'Contact us'**
  String get contactUs;

  /// No description provided for @privacyPolicy.
  ///
  /// In en, this message translates to:
  /// **'Privacy policy'**
  String get privacyPolicy;

  /// No description provided for @refundsCancellations.
  ///
  /// In en, this message translates to:
  /// **'Refunds & cancellations'**
  String get refundsCancellations;

  /// No description provided for @termsConditions.
  ///
  /// In en, this message translates to:
  /// **'Terms & conditions'**
  String get termsConditions;

  /// No description provided for @notificationsTitle.
  ///
  /// In en, this message translates to:
  /// **'Notifications'**
  String get notificationsTitle;

  /// No description provided for @notifTransactional.
  ///
  /// In en, this message translates to:
  /// **'Orders & tickets'**
  String get notifTransactional;

  /// No description provided for @notifTransactionalBody.
  ///
  /// In en, this message translates to:
  /// **'Payment confirmations, tickets ready, refunds and changes to your events.'**
  String get notifTransactionalBody;

  /// No description provided for @notifReminders.
  ///
  /// In en, this message translates to:
  /// **'Event reminders'**
  String get notifReminders;

  /// No description provided for @notifRemindersBody.
  ///
  /// In en, this message translates to:
  /// **'A reminder the day before an event you have tickets for.'**
  String get notifRemindersBody;

  /// No description provided for @notifMarketing.
  ///
  /// In en, this message translates to:
  /// **'News & offers'**
  String get notifMarketing;

  /// No description provided for @notifMarketingBody.
  ///
  /// In en, this message translates to:
  /// **'New events and offers. Off unless you turn it on.'**
  String get notifMarketingBody;

  /// No description provided for @pushOffInSystem.
  ///
  /// In en, this message translates to:
  /// **'Notifications are off for TKT House on this device.'**
  String get pushOffInSystem;

  /// No description provided for @enablePush.
  ///
  /// In en, this message translates to:
  /// **'Turn on notifications'**
  String get enablePush;

  /// No description provided for @pushNotAvailable.
  ///
  /// In en, this message translates to:
  /// **'Push notifications are not available in this version. Your choices are saved for when they are.'**
  String get pushNotAvailable;

  /// No description provided for @downloadTicketPdf.
  ///
  /// In en, this message translates to:
  /// **'Download ticket (PDF)'**
  String get downloadTicketPdf;

  /// No description provided for @downloadInvoice.
  ///
  /// In en, this message translates to:
  /// **'Download invoice (PDF)'**
  String get downloadInvoice;

  /// No description provided for @preparingDocument.
  ///
  /// In en, this message translates to:
  /// **'Preparing your file…'**
  String get preparingDocument;

  /// No description provided for @open.
  ///
  /// In en, this message translates to:
  /// **'Open'**
  String get open;

  /// No description provided for @staffEntry.
  ///
  /// In en, this message translates to:
  /// **'Event staff'**
  String get staffEntry;

  /// No description provided for @staffEntrySubtitle.
  ///
  /// In en, this message translates to:
  /// **'Scan tickets at the door (staff accounts only)'**
  String get staffEntrySubtitle;

  /// No description provided for @staffSignInTitle.
  ///
  /// In en, this message translates to:
  /// **'Staff scanner sign-in'**
  String get staffSignInTitle;

  /// No description provided for @staffSignInHint.
  ///
  /// In en, this message translates to:
  /// **'Use your TKT House staff account. Only accounts an administrator has given scanner access can sign in.'**
  String get staffSignInHint;

  /// No description provided for @staffLoginField.
  ///
  /// In en, this message translates to:
  /// **'Username or e-mail'**
  String get staffLoginField;

  /// No description provided for @staffPasswordField.
  ///
  /// In en, this message translates to:
  /// **'Password'**
  String get staffPasswordField;

  /// No description provided for @staffNotPermitted.
  ///
  /// In en, this message translates to:
  /// **'This account does not have scanner access. Ask an administrator.'**
  String get staffNotPermitted;

  /// No description provided for @staffSignOut.
  ///
  /// In en, this message translates to:
  /// **'Sign out of scanner'**
  String get staffSignOut;

  /// No description provided for @staffChooseEvent.
  ///
  /// In en, this message translates to:
  /// **'Choose an event'**
  String get staffChooseEvent;

  /// No description provided for @staffNoEvents.
  ///
  /// In en, this message translates to:
  /// **'No events are open for scanning on your account. Ask an administrator.'**
  String get staffNoEvents;

  /// No description provided for @staffSignedInAs.
  ///
  /// In en, this message translates to:
  /// **'Signed in as {name}'**
  String staffSignedInAs(String name);

  /// No description provided for @staffSessionExpired.
  ///
  /// In en, this message translates to:
  /// **'Your scanner session ended. Please sign in again.'**
  String get staffSessionExpired;

  /// No description provided for @staffOfflineBanner.
  ///
  /// In en, this message translates to:
  /// **'Offline — not connected to TKT House. Do not admit anyone until the scanner is back online.'**
  String get staffOfflineBanner;

  /// No description provided for @staffSwitchEvent.
  ///
  /// In en, this message translates to:
  /// **'Switch event'**
  String get staffSwitchEvent;

  /// No description provided for @staffDashboard.
  ///
  /// In en, this message translates to:
  /// **'Door summary'**
  String get staffDashboard;

  /// No description provided for @scanResultReady.
  ///
  /// In en, this message translates to:
  /// **'Valid ticket — not checked in yet'**
  String get scanResultReady;

  /// No description provided for @scanCheckIn.
  ///
  /// In en, this message translates to:
  /// **'Check in'**
  String get scanCheckIn;

  /// No description provided for @scanNotNow.
  ///
  /// In en, this message translates to:
  /// **'Don\'t check in — scan next'**
  String get scanNotNow;

  /// No description provided for @scanResultAdmitted.
  ///
  /// In en, this message translates to:
  /// **'Valid — admit'**
  String get scanResultAdmitted;

  /// No description provided for @scanResultAlreadyCheckedIn.
  ///
  /// In en, this message translates to:
  /// **'Already checked in — do not admit'**
  String get scanResultAlreadyCheckedIn;

  /// No description provided for @scanResultCheckedInAt.
  ///
  /// In en, this message translates to:
  /// **'Checked in at {time}'**
  String scanResultCheckedInAt(String time);

  /// No description provided for @scanResultCanceled.
  ///
  /// In en, this message translates to:
  /// **'Canceled — do not admit'**
  String get scanResultCanceled;

  /// No description provided for @scanResultRefunded.
  ///
  /// In en, this message translates to:
  /// **'Refunded — do not admit'**
  String get scanResultRefunded;

  /// No description provided for @scanResultWrongEvent.
  ///
  /// In en, this message translates to:
  /// **'Wrong event — do not admit'**
  String get scanResultWrongEvent;

  /// No description provided for @scanResultWrongEventDetail.
  ///
  /// In en, this message translates to:
  /// **'This ticket is for: {event}'**
  String scanResultWrongEventDetail(String event);

  /// No description provided for @scanResultInvalid.
  ///
  /// In en, this message translates to:
  /// **'Invalid QR — no ticket found'**
  String get scanResultInvalid;

  /// No description provided for @scanResultOffline.
  ///
  /// In en, this message translates to:
  /// **'Offline — no answer from TKT House. Do not admit.'**
  String get scanResultOffline;

  /// No description provided for @scanResultTimeout.
  ///
  /// In en, this message translates to:
  /// **'No answer in time — do not admit yet. Scan again: if it then says “Already checked in” a moment ago, the first scan went through.'**
  String get scanResultTimeout;

  /// No description provided for @scanResultSessionExpired.
  ///
  /// In en, this message translates to:
  /// **'Scanner session ended — sign in again'**
  String get scanResultSessionExpired;

  /// No description provided for @scanResultEventNotPermitted.
  ///
  /// In en, this message translates to:
  /// **'You may not scan for this event'**
  String get scanResultEventNotPermitted;

  /// No description provided for @scanResultRateLimited.
  ///
  /// In en, this message translates to:
  /// **'Too many lookups — wait {seconds} seconds'**
  String scanResultRateLimited(int seconds);

  /// No description provided for @scanResultDisabled.
  ///
  /// In en, this message translates to:
  /// **'The app scanner is switched off. Use the website scanner.'**
  String get scanResultDisabled;

  /// No description provided for @scanResultError.
  ///
  /// In en, this message translates to:
  /// **'Something went wrong — do not admit. Scan again.'**
  String get scanResultError;

  /// No description provided for @scanHolder.
  ///
  /// In en, this message translates to:
  /// **'Holder'**
  String get scanHolder;

  /// No description provided for @scanTicketType.
  ///
  /// In en, this message translates to:
  /// **'Type'**
  String get scanTicketType;

  /// No description provided for @scanTicketNumber.
  ///
  /// In en, this message translates to:
  /// **'Ticket'**
  String get scanTicketNumber;

  /// No description provided for @scanContinue.
  ///
  /// In en, this message translates to:
  /// **'Continue scanning'**
  String get scanContinue;

  /// No description provided for @scanManualEntry.
  ///
  /// In en, this message translates to:
  /// **'Enter ticket number'**
  String get scanManualEntry;

  /// No description provided for @scanManualHint.
  ///
  /// In en, this message translates to:
  /// **'Ticket number or code'**
  String get scanManualHint;

  /// No description provided for @scanCheck.
  ///
  /// In en, this message translates to:
  /// **'Check ticket'**
  String get scanCheck;

  /// No description provided for @scanTorch.
  ///
  /// In en, this message translates to:
  /// **'Flashlight'**
  String get scanTorch;

  /// No description provided for @scanSwitchCamera.
  ///
  /// In en, this message translates to:
  /// **'Switch camera'**
  String get scanSwitchCamera;

  /// No description provided for @scanCameraDenied.
  ///
  /// In en, this message translates to:
  /// **'Camera access is off. Allow camera access for TKT House in your phone\'s Settings, or enter ticket numbers by hand.'**
  String get scanCameraDenied;

  /// No description provided for @scanCameraUnavailable.
  ///
  /// In en, this message translates to:
  /// **'The camera could not start on this device. You can enter ticket numbers by hand.'**
  String get scanCameraUnavailable;

  /// No description provided for @scanAimHint.
  ///
  /// In en, this message translates to:
  /// **'Point the camera at the ticket QR code'**
  String get scanAimHint;

  /// No description provided for @scanChecking.
  ///
  /// In en, this message translates to:
  /// **'Checking with TKT House…'**
  String get scanChecking;

  /// No description provided for @dashCheckedIn.
  ///
  /// In en, this message translates to:
  /// **'Checked in'**
  String get dashCheckedIn;

  /// No description provided for @dashRemaining.
  ///
  /// In en, this message translates to:
  /// **'Not yet in'**
  String get dashRemaining;

  /// No description provided for @dashRejected.
  ///
  /// In en, this message translates to:
  /// **'Rejected scans'**
  String get dashRejected;

  /// No description provided for @dashCanceled.
  ///
  /// In en, this message translates to:
  /// **'Canceled'**
  String get dashCanceled;

  /// No description provided for @dashRefunded.
  ///
  /// In en, this message translates to:
  /// **'Refunded'**
  String get dashRefunded;

  /// No description provided for @dashRecent.
  ///
  /// In en, this message translates to:
  /// **'Recent scans'**
  String get dashRecent;

  /// No description provided for @dashLoadMore.
  ///
  /// In en, this message translates to:
  /// **'Load more'**
  String get dashLoadMore;

  /// No description provided for @dashUpdatedAt.
  ///
  /// In en, this message translates to:
  /// **'Counted by the server at {time}'**
  String dashUpdatedAt(String time);

  /// No description provided for @dashByMe.
  ///
  /// In en, this message translates to:
  /// **'you'**
  String get dashByMe;

  /// No description provided for @dashNoScans.
  ///
  /// In en, this message translates to:
  /// **'No scans yet.'**
  String get dashNoScans;

  /// No description provided for @dashLastResult.
  ///
  /// In en, this message translates to:
  /// **'Last result on this phone'**
  String get dashLastResult;

  /// No description provided for @dashOpenScanner.
  ///
  /// In en, this message translates to:
  /// **'Open scanner'**
  String get dashOpenScanner;
}

class _AppLocalizationsDelegate
    extends LocalizationsDelegate<AppLocalizations> {
  const _AppLocalizationsDelegate();

  @override
  Future<AppLocalizations> load(Locale locale) {
    return SynchronousFuture<AppLocalizations>(lookupAppLocalizations(locale));
  }

  @override
  bool isSupported(Locale locale) =>
      <String>['ar', 'en'].contains(locale.languageCode);

  @override
  bool shouldReload(_AppLocalizationsDelegate old) => false;
}

AppLocalizations lookupAppLocalizations(Locale locale) {
  // Lookup logic when only language code is specified.
  switch (locale.languageCode) {
    case 'ar':
      return AppLocalizationsAr();
    case 'en':
      return AppLocalizationsEn();
  }

  throw FlutterError(
    'AppLocalizations.delegate failed to load unsupported locale "$locale". This is likely '
    'an issue with the localizations generation tool. Please file an issue '
    'on GitHub with a reproducible sample app and the gen-l10n configuration '
    'that was used.',
  );
}
