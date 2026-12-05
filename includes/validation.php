<?php

declare(strict_types=1);

final class Validation
{
    public static function isNonEmptyString($value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    public static function mobileIndia($value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        $digits = preg_replace('/\D+/', '', $value) ?? '';

        return (bool) preg_match('/^[6-9]\d{9}$/', $digits);
    }

    public static function normalizeMobileIndia(string $value): ?string
    {
        $value = trim($value, " \t\r\n");
        // Only digits and common phone separators are tolerated; letters/symbols mean a malformed request.
        if (preg_match('/[^0-9\s+\-().]/', $value) || (strpos($value, '+') !== false && strpos($value, '+') !== 0)) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        if ($digits === '') {
            return null;
        }
        // Reject overflow before optional +91 handling — never truncate an 11+ digit local entry.
        if (strlen($digits) > 12) {
            return null;
        }
        if (strlen($digits) === 12) {
            if (substr($digits, 0, 2) !== '91') {
                return null;
            }
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11) {
            return null;
        }
        if (!preg_match('/^[6-9]\d{9}$/', $digits)) {
            return null;
        }

        return $digits;
    }

    /**
     * Customer-facing mask for a 10-digit Indian mobile: +91 88*** *5612 (5 + 5 grouping).
     */
    public static function maskMobileIndiaForDisplay(string $value): string
    {
        $digits = self::normalizeMobileIndia($value);
        if ($digits === null || strlen($digits) !== 10) {
            $fallback = preg_replace('/\D+/', '', $value) ?? '';
            if (strlen($fallback) === 10) {
                $digits = $fallback;
            } else {
                return '+91 ***** *****';
            }
        }

        return '+91 ' . substr($digits, 0, 2) . '*** *' . substr($digits, 6, 4);
    }

    public static function email($value): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

  /** Lowercase trim; null when empty or invalid. */
    public static function normalizeEmail(string $value): ?string
    {
        $email = strtolower(trim($value));
        if ($email === '' || strlen($email) > 191 || !self::email($email)) {
            return null;
        }

        return $email;
    }

    public static function positiveInt($value): bool
    {
        return is_numeric($value) && (int) $value > 0 && (string) (int) $value === (string) $value;
    }

    public static function slug($value): bool
    {
        return is_string($value) && (bool) preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $value);
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string> $requiredKeys
     * @return array<string, string> field => error message
     */
    public static function requiredFields(array $input, array $requiredKeys): array
    {
        $errors = [];
        foreach ($requiredKeys as $key) {
            if (!self::isNonEmptyString($input[$key] ?? null)) {
                $errors[$key] = 'This field is required.';
            }
        }

        return $errors;
    }

    /** @return string|null Error message when the password does not meet admin policy. */
    public static function adminPasswordPolicy(string $password): ?string
    {
        if (strlen($password) < 10) {
            return 'Password must be at least 10 characters.';
        }
        if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
            return 'Password must include at least one letter and one number.';
        }

        return null;
    }
}
