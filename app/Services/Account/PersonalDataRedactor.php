<?php

namespace App\Services\Account;

/**
 * Removes known personal identifiers (a deleted customer's e-mails, phones and names) from free text and JSON kept
 * for financial or audit reasons (gateway payloads, refund notes, audit properties). Exact-value matching only: it
 * replaces what we KNOW belongs to the customer and leaves amounts, references and dates untouched.
 */
class PersonalDataRedactor
{
    public const MASK = '[deleted]';

    /** @var list<string> longest first, so "Mona Ali" is replaced before "Mona" */
    private array $needles;

    /** @param iterable<string|null> $identifiers */
    public function __construct(iterable $identifiers)
    {
        $set = [];
        foreach ($identifiers as $value) {
            foreach (self::variants((string) $value) as $v) {
                if (mb_strlen($v) >= 3) {
                    $set[mb_strtolower($v)] = $v;
                }
            }
        }
        $needles = array_values($set);
        usort($needles, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $this->needles = $needles;
    }

    public function isEmpty(): bool
    {
        return $this->needles === [];
    }

    public function text(?string $value): ?string
    {
        if ($value === null || $value === '' || $this->needles === []) {
            return $value;
        }
        foreach ($this->needles as $needle) {
            $value = preg_replace('/'.preg_quote($needle, '/').'/iu', self::MASK, $value) ?? $value;
        }

        return $value;
    }

    public function value(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[is_string($k) ? $this->text($k) : $k] = $this->value($v);
            }

            return $out;
        }

        return is_string($value) ? $this->text($value) : $value;
    }

    /** True when the value still contains any identifier (used by tests and the post-processing check). */
    public function contains(mixed $value): bool
    {
        $haystack = mb_strtolower(is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        foreach ($this->needles as $needle) {
            if (str_contains($haystack, mb_strtolower($needle))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the value itself plus the common ways a phone number is written. */
    private static function variants(string $value): array
    {
        $value = trim($value);
        if ($value === '') {
            return [];
        }
        $out = [$value];
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        if (strlen($digits) >= 8 && preg_match('/^[+\d\s().-]+$/', $value)) {
            $out[] = $digits;
            $out[] = '+'.$digits;
            if (str_starts_with($digits, '20')) {
                $out[] = '0'.substr($digits, 2);   // +20 1xx → 01xx (Egypt)
            }
        }

        return $out;
    }
}
