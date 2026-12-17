<?php
declare(strict_types=1);

/**
 * Server-side Google Ads conversion upload via the Data Manager API.
 *
 * Why Data Manager, not Google Ads API UploadClickConversions:
 * since 2026-06-15 Google bars new adopters from offline conversion
 * imports through the Google Ads API (CUSTOMER_NOT_ALLOWLISTED_FOR_THIS_FEATURE).
 * Data Manager API events:ingest is the supported route for new
 * integrations, and it can feed an existing WEBPAGE conversion action
 * as an additional (multi-source) data source, deduplicated against
 * the browser tag by transactionId. The form blocks therefore send
 * the same transaction id to gtag (transaction_id) and to the relay
 * (transaction_id), so tag + server never double-count one lead.
 *
 * Inert by design: no-op when private config is missing/incomplete or
 * when the submission carries no click id and no email. Never throws,
 * never blocks or fails the lead submission. Logs only HTTP status
 * and Google's requestId / error status, never click ids, emails,
 * tokens, or secrets.
 *
 * Private config (private/builtbylt.php, see private-config.example.php):
 *   'google_ads' => [
 *       'customer_id'          => '7730920409',
 *       'oauth_client_id'      => '...apps.googleusercontent.com',
 *       'oauth_client_secret'  => '...',
 *       'oauth_refresh_token'  => '...',
 *       'contact_action_id'    => '7949459241', // Contact Us - Appointments Page (Primary)
 *       'waitlist_action_id'   => '7949513012', // Platform Waitlist Signup (Secondary)
 *       'validate_only'        => false,        // true = dry-run validation
 *   ],
 *
 * OAuth scope needed on the refresh token:
 *   https://www.googleapis.com/auth/datamanager
 * (plus https://www.googleapis.com/auth/adwords if the same token is
 * ever used for Google Ads API reads). The Data Manager API must be
 * enabled in the Google Cloud project that owns the OAuth client.
 */

if (!function_exists('qm_ads_config')) {
    function qm_ads_config(): array
    {
        static $config = null;
        if ($config !== null) {
            return $config;
        }
        $config = [];
        // Same private-config location pattern as lib.php portal_config():
        // private/ sits above the docroot. api/ is one level below the
        // repo/docroot root, so dirname(__DIR__) is the docroot and its
        // parent holds private/. Also try docroot/private as a fallback
        // for layouts where the repo root is the domain root.
        $candidates = [
            dirname(__DIR__, 2) . '/private/builtbylt.php',
            dirname(__DIR__) . '/private/builtbylt.php',
        ];
        foreach ($candidates as $path) {
            if (is_file($path)) {
                $values = require $path;
                if (is_array($values) && isset($values['google_ads']) && is_array($values['google_ads'])) {
                    $config = $values['google_ads'];
                }
                break;
            }
        }
        return $config;
    }
}

if (!function_exists('qm_ads_click_ids')) {
    /**
     * Extract and strictly validate click ids from decoded form JSON.
     * Returns only well-formed ids; anything else is dropped silently.
     */
    function qm_ads_click_ids(array $data): array
    {
        $out = [];
        foreach (['gclid', 'gbraid', 'wbraid'] as $key) {
            $value = $data[$key] ?? null;
            if (!is_string($value)) {
                continue;
            }
            $value = trim($value);
            // Google click ids are URL-safe token strings. Cap length
            // generously (real ids are well under 512 chars) and reject
            // anything with whitespace or unexpected characters.
            if ($value !== '' && strlen($value) <= 512
                && preg_match('/^[A-Za-z0-9_\-\.]+$/', $value) === 1) {
                $out[$key] = $value;
            }
        }
        return $out;
    }
}

if (!function_exists('qm_ads_transaction_id')) {
    function qm_ads_transaction_id(array $data): string
    {
        $value = $data['transaction_id'] ?? null;
        if (is_string($value)) {
            $value = trim($value);
            if ($value !== '' && strlen($value) <= 128
                && preg_match('/^[A-Za-z0-9_\-\.]+$/', $value) === 1) {
                return $value;
            }
        }
        // Server-generated fallback keeps dedupe working for repeat
        // uploads of this same submission; it just cannot dedupe
        // against the browser tag (which had no matching id).
        try {
            return 'qm-' . bin2hex(random_bytes(16));
        } catch (Throwable $e) {
            return 'qm-' . md5(uniqid('', true));
        }
    }
}

if (!function_exists('qm_ads_access_token')) {
    function qm_ads_access_token(array $config): ?string
    {
        $ch = curl_init('https://oauth2.googleapis.com/token');
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_POSTFIELDS     => http_build_query([
                'client_id'     => (string)$config['oauth_client_id'],
                'client_secret' => (string)$config['oauth_client_secret'],
                'refresh_token' => (string)$config['oauth_refresh_token'],
                'grant_type'    => 'refresh_token',
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code !== 200 || !is_string($body)) {
            error_log('[qm-ads] token refresh failed http=' . $code);
            return null;
        }
        $decoded = json_decode($body, true);
        $token = is_array($decoded) ? ($decoded['access_token'] ?? null) : null;
        return is_string($token) && $token !== '' ? $token : null;
    }
}

if (!function_exists('qm_ads_upload_conversion')) {
    /**
     * Upload one conversion. $kind is 'contact' or 'waitlist'.
     * Fire-and-forget: returns void, swallows every failure.
     */
    function qm_ads_upload_conversion(string $kind, array $data, string $email = ''): void
    {
        try {
            $config = qm_ads_config();
            $actionKey = $kind === 'waitlist' ? 'waitlist_action_id' : 'contact_action_id';
            foreach (['customer_id', 'oauth_client_id', 'oauth_client_secret', 'oauth_refresh_token', $actionKey] as $required) {
                if (empty($config[$required]) || !is_string((string)$config[$required])) {
                    return; // inert until Leon fills private config
                }
            }

            $clickIds = qm_ads_click_ids($data);
            $email = strtolower(trim($email));
            if ($clickIds === [] && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return; // nothing to attribute
            }

            $event = [
                'eventTimestamp'  => gmdate('Y-m-d\TH:i:s\Z'),
                'transactionId'   => qm_ads_transaction_id($data),
                'eventSource'     => 'WEB',
                'conversionValue' => 1.0,
                'currency'        => 'CAD',
            ];
            if ($clickIds !== []) {
                $event['adIdentifiers'] = $clickIds;
            }
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                // Enhanced matching: SHA-256 hex of normalized email.
                $event['userData'] = [
                    'userIdentifiers' => [
                        ['emailAddress' => hash('sha256', $email)],
                    ],
                ];
            }

            $payload = [
                'destinations' => [[
                    'operatingAccount' => [
                        'accountType' => 'GOOGLE_ADS',
                        'accountId'   => preg_replace('/\D+/', '', (string)$config['customer_id']),
                    ],
                    'loginAccount' => [
                        'accountType' => 'GOOGLE_ADS',
                        'accountId'   => preg_replace('/\D+/', '', (string)$config['customer_id']),
                    ],
                    'productDestinationId' => (string)$config[$actionKey],
                ]],
                'encoding'     => 'HEX',
                'events'       => [$event],
                'validateOnly' => !empty($config['validate_only']),
            ];

            $token = qm_ads_access_token($config);
            if ($token === null) {
                return;
            }

            $ch = curl_init('https://datamanager.googleapis.com/v1/events:ingest');
            if ($ch === false) {
                return;
            }
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $token,
                ],
                CURLOPT_POSTFIELDS     => json_encode($payload),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 10,
            ]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($code >= 200 && $code < 300) {
                $decoded = is_string($body) ? json_decode($body, true) : null;
                $requestId = is_array($decoded) ? (string)($decoded['requestId'] ?? '') : '';
                error_log('[qm-ads] upload ok kind=' . $kind . ' http=' . $code
                    . ($requestId !== '' ? ' requestId=' . $requestId : ''));
            } else {
                $decoded = is_string($body) ? json_decode($body, true) : null;
                $status = '';
                if (is_array($decoded) && isset($decoded['error']['status'])) {
                    $status = (string)$decoded['error']['status'];
                }
                error_log('[qm-ads] upload failed kind=' . $kind . ' http=' . $code
                    . ($status !== '' ? ' status=' . $status : ''));
            }
        } catch (Throwable $e) {
            // Never let conversion upload affect the lead submission.
            error_log('[qm-ads] upload exception kind=' . $kind);
        }
    }
}
