<?php

namespace App\Support;

/**
 * Response-only projection. Stored audit evidence is never rewritten here.
 */
final class AuditMetadata
{
    private const USER_FIELDS = ['name', 'email', 'role', 'hotel_id', 'phone_number', 'active'];

    private const CREDENTIAL_KEYS = [
        'password', 'passwordhash', 'hashedpassword', 'oldpassword', 'newpassword',
        'currentpassword', 'passwordconfirmation', 'remembertoken', 'resettoken',
        'passwordresettoken', 'accesstoken', 'refreshtoken', 'verificationtoken',
        'token', 'tokens', 'credentials', 'authorization', 'secret', 'secretkey',
        'apikey', 'clientsecret', 'privatekey', 'googlesubject',
    ];

    public static function forResponse(string $action, ?array $meta): ?array
    {
        if ($meta === null) {
            return null;
        }

        $normalized = strtolower(str_replace([' ', '_', '-'], '.', trim($action)));

        // Historical account-update records could contain the original request
        // or nested credential snapshots. Only known scalar fields are public.
        if ($normalized === 'user.updated') {
            $result = self::scalarFields($meta, ['user_id', 'user_name', 'user_email', 'user_role']);

            foreach (['changes', 'old_values', 'new_values'] as $field) {
                if (is_array($meta[$field] ?? null)) {
                    $result[$field] = self::scalarFields($meta[$field], self::USER_FIELDS);
                }
            }

            return $result;
        }

        // Known credential-related events have narrow, non-secret contracts.
        if (in_array($normalized, ['user.password.reset', 'user.created', 'password.reset'], true)) {
            return self::scalarFields($meta, ['user_id', 'user_name', 'user_email', 'user_role', 'role']);
        }

        // Preserve unrelated operational metadata while dropping recognized
        // credential fields, including those inside nested objects/arrays.
        // This is not a guarantee against secrets embedded in arbitrary text.
        return self::withoutCredentialKeys($meta);
    }

    private static function scalarFields(array $data, array $allowed): array
    {
        return array_filter(
            array_intersect_key($data, array_flip($allowed)),
            fn ($value) => $value === null || is_scalar($value),
        );
    }

    private static function withoutCredentialKeys(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            $normalized = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string) $key));

            if (in_array($normalized, self::CREDENTIAL_KEYS, true)) {
                continue;
            }

            $result[$key] = is_array($value) ? self::withoutCredentialKeys($value) : $value;
        }

        return $result;
    }
}
