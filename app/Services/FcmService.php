<?php

namespace App\Services;

use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class FcmService
{
    const FCM_API_BASE = 'https://fcm.googleapis.com/v1/projects/';
    const OAUTH_TOKEN_URL = 'https://oauth2.googleapis.com/token';
    const OAUTH_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';
    const CACHE_KEY = 'fcm_access_token';
    const CACHE_TTL_SECONDS = 3300; // 55 minutes, under 1-hour token expiry
    const HTTP_TIMEOUT = 10; // seconds per request
    const TOTAL_DISPATCH_TIMEOUT_SECONDS = 15; // bounded total push dispatch time

    private ?Client $httpClient = null;

    private string $projectId = '';
    private ?string $privateKey = null;
    private ?string $clientEmail = null;
    private ?string $googleApplicationCredentials = null;

    public function __construct(
        ?string $projectId = null,
        ?string $privateKey = null,
        ?string $clientEmail = null,
        ?string $googleApplicationCredentials = null,
    ) {
        $config = config('services.fcm', []);
        $this->projectId = $projectId ?? $config['project_id'] ?? '';
        $this->privateKey = $privateKey ?? $config['private_key'] ?? null;
        $this->clientEmail = $clientEmail ?? $config['client_email'] ?? null;
        $this->googleApplicationCredentials = $googleApplicationCredentials ?? $config['google_application_credentials'] ?? null;
    }

    /**
     * Send a push notification to one or more FCM registration tokens.
     *
     * Never throws: push failures are logged and swallowed so a failed push
     * never causes the originating order / status change to fail.
     * Total dispatch time is bounded by TOTAL_DISPATCH_TIMEOUT_SECONDS.
     *
     * @param  string[]  $tokens  FCM registration tokens (deduplicated internally)
     * @param  array  $notification  ['title' => ..., 'body' => ...]
     * @param  array  $data  Custom payload data (order_id, type, etc.)
     * @return array  ['success' => int, 'failure' => int, 'invalid_tokens' => string[], 'errors' => string[]]
     */
    public function sendPush(array $tokens, array $notification, array $data = []): array
    {
        $tokens = array_unique(array_filter($tokens));

        if (empty($tokens)) {
            return ['success' => 0, 'failure' => 0, 'invalid_tokens' => [], 'errors' => []];
        }

        if (!$this->isConfigured()) {
            Log::warning('FCM not configured: skipping push notification.');
            return ['success' => 0, 'failure' => 0, 'invalid_tokens' => [], 'errors' => ['FCM not configured']];
        }

        $results = ['success' => 0, 'failure' => 0, 'invalid_tokens' => [], 'errors' => []];
        $startTime = time();

        foreach ($tokens as $token) {
            // Enforce bounded total dispatch time.
            if (time() - $startTime >= self::TOTAL_DISPATCH_TIMEOUT_SECONDS) {
                Log::warning('FCM total dispatch timeout reached; stopping remaining pushes.');
                break;
            }

            try {
                $result = $this->sendToToken($token, $notification, $data);
                if ($result === true) {
                    $results['success']++;
                } elseif ($result === 'invalid') {
                    // Permanently invalid / unregistered token: safe to remove.
                    $results['invalid_tokens'][] = $token;
                    $results['failure']++;
                } else {
                    // Temporary failure (network, 5xx, etc.): do not remove token.
                    $results['failure']++;
                }
            } catch (Exception $e) {
                Log::warning('FCM push failed for token: ' . $e->getMessage());
                $results['failure']++;
                $results['errors'][] = $e->getMessage();
            }
        }

        return $results;
    }

    /**
     * Send a push notification to all active device tokens of a user.
     * Returns invalid tokens so the caller can remove them.
     */
    public function sendToUser(object $user, array $notification, array $data = []): array
    {
        try {
            $tokens = \App\Models\DeviceToken::forUser($user->id)
                ->active()
                ->pluck('fcm_token')
                ->toArray();
        } catch (Exception $e) {
            // Table may not exist in test environments; treat as no tokens.
            Log::warning('FCM device token query failed: ' . $e->getMessage());
            return ['success' => 0, 'failure' => 0, 'invalid_tokens' => [], 'errors' => []];
        }

        return $this->sendPush($tokens, $notification, $data);
    }

    /**
     * Remove permanently invalid FCM tokens for a user.
     */
    public function removeInvalidTokens(object $user, array $invalidTokens): void
    {
        if (empty($invalidTokens)) {
            return;
        }
        try {
            \App\Models\DeviceToken::forUser($user->id)
                ->whereIn('fcm_token', $invalidTokens)
                ->delete();
        } catch (Exception $e) {
            Log::warning('FCM invalid token cleanup failed: ' . $e->getMessage());
        }
    }

    /**
     * Send to a single token.
     * Returns true on success, 'invalid' if the token is permanently invalid,
     * or false on temporary failure.
     * Throws GuzzleException on unexpected network/HTTP error so the caller can log it.
     */
    private function sendToToken(string $token, array $notification, array $data): bool|string
    {
        $accessToken = $this->getAccessToken();
        if (!$accessToken) {
            return false;
        }

        $payload = [
            'message' => [
                'token' => $token,
                'notification' => $notification,
                'data' => $data,
            ],
        ];

        try {
            $response = $this->getHttpClient()->post(
                self::FCM_API_BASE . $this->projectId . '/messages:send',
                [
                    'timeout' => self::HTTP_TIMEOUT,
                    'connect_timeout' => self::HTTP_TIMEOUT,
                    'headers' => [
                        'Authorization' => 'Bearer ' . $accessToken,
                        'Content-Type' => 'application/json',
                    ],
                    'json' => $payload,
                ]
            );

            return $response->getStatusCode() === 200;
        } catch (GuzzleException $e) {
            $response = $e->getResponse();
            if ($response) {
                $status = $response->getStatusCode();
                $body = $response->getBody()->getContents();
                $decoded = json_decode($body, true);

                // FCM HTTP v1 returns NOT_FOUND / INVALID_ARGUMENT for permanently
                // invalid or unregistered registration tokens.
                if ($status === 404 || $status === 400) {
                    $errorStatus = $decoded['error']['status'] ?? '';
                    $errorMessage = $decoded['error']['message'] ?? '';
                    if ($errorStatus === 'NOT_FOUND' ||
                        $errorStatus === 'INVALID_ARGUMENT' ||
                        str_contains($errorMessage, 'registration token is not a valid') ||
                        str_contains($errorMessage, 'Instance ID') ||
                        str_contains($errorMessage, 'not registered')) {
                        return 'invalid';
                    }
                }
            }

            throw $e;
        }
    }

    /**
     * Get a valid OAuth 2.0 access token, caching it until near expiry.
     * Never throws: returns null on failure.
     */
    private function getAccessToken(): ?string
    {
        $cached = Cache::get(self::CACHE_KEY);
        if ($cached && isset($cached['token'], $cached['expires_at']) && $cached['expires_at'] > time()) {
            return $cached['token'];
        }

        $token = $this->fetchAccessToken();
        if (!$token) {
            return null;
        }

        $expiresAt = time() + (int) ($token['expires_in'] ?? 3600) - 300; // 5-min safety margin
        Cache::put(self::CACHE_KEY, [
            'token' => $token['access_token'],
            'expires_at' => $expiresAt,
        ], self::CACHE_TTL_SECONDS);

        return $token['access_token'];
    }

    /**
     * Fetch a fresh OAuth access token from Google.
     * Supports GOOGLE_APPLICATION_CREDENTIALS (service account JSON file)
     * or explicit private_key + client_email.
     * Never throws: returns null on failure.
     */
    private function fetchAccessToken(): ?array
    {
        try {
            if ($this->googleApplicationCredentials && file_exists($this->googleApplicationCredentials)) {
                $serviceAccount = json_decode(file_get_contents($this->googleApplicationCredentials), true);
                if (!$serviceAccount) {
                    return null;
                }
                return $this->requestOAuthToken(
                    $serviceAccount['private_key'] ?? null,
                    $serviceAccount['client_email'] ?? null,
                );
            }

            if ($this->privateKey && $this->clientEmail) {
                return $this->requestOAuthToken($this->privateKey, $this->clientEmail);
            }

            Log::warning('FCM credentials not configured.');
            return null;
        } catch (Exception $e) {
            Log::warning('FCM credential load failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Request an OAuth access token using a JWT assertion (service account flow).
     */
    private function requestOAuthToken(?string $privateKey, ?string $clientEmail): ?array
    {
        if (!$privateKey || !$clientEmail) {
            return null;
        }

        $now = time();
        $payload = [
            'iss' => $clientEmail,
            'scope' => self::OAUTH_SCOPE,
            'aud' => self::OAUTH_TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 3600,
        ];

        $jwt = $this->encodeJwt($payload, $privateKey);
        if (!$jwt) {
            return null;
        }

        try {
            $response = $this->getHttpClient()->post(self::OAUTH_TOKEN_URL, [
                'timeout' => self::HTTP_TIMEOUT,
                'connect_timeout' => self::HTTP_TIMEOUT,
                'form_params' => [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $jwt,
                ],
            ]);

            $body = json_decode($response->getBody()->getContents(), true);
            return $body && isset($body['access_token']) ? $body : null;
        } catch (Exception $e) {
            Log::warning('FCM OAuth token request failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Encode a JWT using RS256. Never throws: returns null on failure.
     */
    private function encodeJwt(array $payload, string $privateKey): ?string
    {
        try {
            $header = base64url_encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $payload64 = base64url_encode(json_encode($payload));
            $signingInput = $header . '.' . $payload64;

            $privateKeyResource = openssl_pkey_get_private($privateKey);
            if (!$privateKeyResource) {
                return null;
            }

            $signature = '';
            $success = openssl_sign($signingInput, $signature, $privateKeyResource, OPENSSL_ALGO_SHA256);
            openssl_free_key($privateKeyResource);

            if (!$success) {
                return null;
            }

            return $signingInput . '.' . base64url_encode($signature);
        } catch (Exception $e) {
            Log::warning('FCM JWT encoding failed: ' . $e->getMessage());
            return null;
        }
    }

    private function getHttpClient(): Client
    {
        if (!$this->httpClient) {
            $this->httpClient = new Client(['verify' => true]);
        }
        return $this->httpClient;
    }

    private function isConfigured(): bool
    {
        return !empty($this->projectId) &&
            (($this->googleApplicationCredentials && file_exists($this->googleApplicationCredentials)) ||
                (!empty($this->privateKey) && !empty($this->clientEmail)));
    }
}

/**
 * Base64url encode without padding.
 */
if (!function_exists('base64url_encode')) {
    function base64url_encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
