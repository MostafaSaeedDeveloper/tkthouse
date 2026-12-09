<?php

namespace App\Services\Mobile\Checkout;

use App\Models\User;
use App\Services\Auth\EmailOtpService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Buyer and ticket-holder validation for the app — the SAME rules, patterns and messages as the website checkout
 * (CheckoutController::validateBuyer / validateAttendees / isBlockedEmailDomain), which are private to that controller.
 * They are mirrored here instead of refactoring the live controller; MobileCheckoutRulesParityTest compares both on the
 * same inputs (and the patterns byte for byte), so a drift fails the build. Sharing one implementation is a pending,
 * approval-gated refactor (docs/mobile/08-checkout-architecture.md).
 *
 * Deliberate difference: a signed-in website buyer may confirm a second contact e-mail with a code; the app (v1) always
 * uses the account e-mail and refuses any other one.
 */
class MobileCheckoutRules
{
    public const NAME_PATTERN = "/^[\\p{L}\\p{M}\\s.'’\\-]+$/u";

    public const PHONE_PATTERN = '/^[0-9+\\-()\\s]+$/';

    /**
     * @param array{full_name?: ?string, first_name?: ?string, last_name?: ?string, email?: ?string, phone?: ?string} $input
     * @return array{first_name: string, last_name: string, email: string, phone: ?string}
     * @throws ValidationException errors keyed buyer.* when $prefix is "buyer." (the order endpoint), plain keys otherwise
     */
    public function buyer(array $input, ?User $user, string $prefix = ''): array
    {
        if ($user) {
            $typed = EmailOtpService::normalize((string) ($input['email'] ?? ''));
            if ($typed !== '' && $typed !== EmailOtpService::normalize((string) $user->email)) {
                throw ValidationException::withMessages([$prefix.'email' => 'Please use your account email. To use another email, sign out and continue as a guest.']);
            }
            $input['email'] = $user->email;
        }

        if (trim((string) ($input['full_name'] ?? '')) !== '' && trim((string) ($input['first_name'] ?? '')) === '') {
            $parts = preg_split('/\s+/', trim((string) $input['full_name']), 2) ?: [];
            $input['first_name'] = $parts[0] ?? '';
            $input['last_name'] = $parts[1] ?? '-';
        }

        $data = [
            'first_name' => $input['first_name'] ?? null,
            'last_name' => $input['last_name'] ?? null,
            'email' => isset($input['email']) ? trim((string) $input['email']) : null,
            'phone' => isset($input['phone']) && trim((string) $input['phone']) !== '' ? $input['phone'] : null,
        ];

        $validator = Validator::make($data, [
            'first_name' => ['required', 'string', 'max:255', 'regex:'.self::NAME_PATTERN],
            'last_name' => ['required', 'string', 'max:255', 'regex:'.self::NAME_PATTERN],
            'email' => ['required', 'email', 'max:255', function (string $attribute, mixed $value, \Closure $fail) {
                if (self::isBlockedEmailDomain((string) $value)) {
                    $fail('Please use a real email address.');
                }
            }],
            'phone' => ['nullable', 'string', 'max:255', 'regex:'.self::PHONE_PATTERN],
        ], [
            'first_name.regex' => 'Please enter a valid name (letters only).',
            'last_name.regex' => 'Please enter a valid name (letters only).',
            'phone.regex' => 'Please enter a valid phone number.',
            'first_name.required' => 'Please enter your full name.',
            'last_name.required' => 'Please enter your full name.',
            'email.required' => 'Please enter your email address.',
        ]);

        if ($validator->fails()) {
            $errors = [];
            foreach ($validator->errors()->messages() as $field => $messages) {
                // The app sends one "full_name" field: name errors are reported on it.
                $key = in_array($field, ['first_name', 'last_name'], true) ? 'full_name' : $field;
                $errors[$prefix.$key] = array_values(array_unique(array_merge($errors[$prefix.$key] ?? [], $messages)));
            }
            throw ValidationException::withMessages($errors);
        }

        $valid = $validator->validated();

        return [
            'first_name' => trim($valid['first_name']),
            'last_name' => trim($valid['last_name']),
            'email' => trim($valid['email']),
            'phone' => isset($valid['phone']) ? trim($valid['phone']) : null,
        ];
    }

    /**
     * Same rule as CheckoutController::validateAttendees: one holder per ticket, every field required, a ticket with a
     * fixed gender decides the holder's gender.
     *
     * @param array<int, mixed> $attendees
     * @param array<int, ?string> $fixedGenders
     * @return array<int, array{name: string, phone: string, email: string, gender: string, social_profile: string}>
     */
    public function attendees(array $attendees, int $count, array $fixedGenders = []): array
    {
        $attendees = array_values($attendees);

        if (count($attendees) !== $count) {
            throw ValidationException::withMessages(['attendees' => 'Please fill attendee data for all selected tickets.']);
        }

        $errors = [];
        $clean = [];
        foreach ($attendees as $index => $attendee) {
            $attendee = (array) $attendee;
            $row = [
                'name' => trim((string) ($attendee['name'] ?? '')),
                'phone' => trim((string) ($attendee['phone'] ?? '')),
                'email' => trim((string) ($attendee['email'] ?? '')),
                'gender' => in_array($fixedGenders[$index] ?? null, ['male', 'female'], true) ? $fixedGenders[$index] : trim((string) ($attendee['gender'] ?? '')),
                'social_profile' => trim((string) ($attendee['social_profile'] ?? '')),
            ];

            if ($row['name'] === '') {
                $errors["attendees.$index.name"] = 'Name is required.';
            } elseif (! preg_match(self::NAME_PATTERN, $row['name'])) {
                $errors["attendees.$index.name"] = 'Please enter a valid name (letters only).';
            }
            if ($row['phone'] === '') {
                $errors["attendees.$index.phone"] = 'Phone is required.';
            } elseif (! preg_match(self::PHONE_PATTERN, $row['phone'])) {
                $errors["attendees.$index.phone"] = 'Please enter a valid phone number.';
            }
            if (! filter_var($row['email'], FILTER_VALIDATE_EMAIL) || self::isBlockedEmailDomain($row['email'])) {
                $errors["attendees.$index.email"] = 'Valid email is required.';
            }
            if (! in_array($row['gender'], ['male', 'female'], true)) {
                $errors["attendees.$index.gender"] = 'Gender is required.';
            }
            if ($row['social_profile'] === '') {
                $errors["attendees.$index.social_profile"] = 'Social profile is required.';
            }

            $clean[] = $row;
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $clean;
    }

    public static function isBlockedEmailDomain(string $email): bool
    {
        $domain = strtolower(substr(strrchr(trim($email), '@') ?: '', 1));

        foreach ((array) config('checkout.blocked_email_domains', []) as $blocked) {
            $blocked = strtolower($blocked);
            if ($domain === $blocked || str_ends_with($domain, '.'.$blocked)) {
                return true;
            }
        }

        return false;
    }
}
