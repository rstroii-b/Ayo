<?php

declare(strict_types=1);

namespace Saveurs\Services;

use Saveurs\Support\Database;
use Saveurs\Support\Log;

/**
 * Envoi push natif : FCM HTTP v1 (Android) et APNs (iOS).
 *
 * Dégradation propre : sans credentials en .env, chaque canal est simplement
 * inactif (aucune erreur, aucun envoi). Les credentials ne vivent que dans
 * le .env du serveur, jamais dans le repo :
 * - FCM : FCM_PROJECT_ID + FCM_SERVICE_ACCOUNT_JSON (chemin du JSON de compte
 *   de service Firebase, hors webroot) ;
 * - APNs : APNS_KEY_PATH (.p8 hors webroot), APNS_KEY_ID, APNS_TEAM_ID,
 *   APNS_BUNDLE_ID, APNS_ENV (sandbox|production).
 *
 * Les tokens rejetés par les fournisseurs (désinstallation, token expiré)
 * sont purgés de device_tokens pour ne pas être retentés indéfiniment.
 */
final class NativePushService
{
    private ?string $fcmAccessToken = null;
    private ?string $apnsJwt = null;
    private int $apnsJwtAt = 0;

    /** @param array{title:string, body:string, url?:string} $payload */
    public function sendToUser(int $userId, array $payload): void
    {
        $db = Database::connection();
        $stmt = $db->prepare('SELECT id, platform, token FROM device_tokens WHERE user_id = ?');
        $stmt->execute([$userId]);

        foreach ($stmt->fetchAll() as $row) {
            $delivered = $row['platform'] === 'android'
                ? $this->sendFcm((string) $row['token'], $payload)
                : $this->sendApns((string) $row['token'], $payload);

            if ($delivered === false) {
                $db->prepare('DELETE FROM device_tokens WHERE id = ?')->execute([$row['id']]);
            }
        }
    }

    /**
     * @return ?bool true = accepté, false = token invalide (à purger),
     *               null = canal non configuré ou erreur transitoire (on garde le token)
     */
    private function sendFcm(string $token, array $payload): ?bool
    {
        $projectId = $_ENV['FCM_PROJECT_ID'] ?? '';
        $credentialsPath = $_ENV['FCM_SERVICE_ACCOUNT_JSON'] ?? '';
        if ($projectId === '' || $credentialsPath === '' || !is_readable($credentialsPath)) {
            return null;
        }

        $accessToken = $this->fcmAccessToken($credentialsPath);
        if ($accessToken === null) {
            return null;
        }

        $message = [
            'message' => [
                'token' => $token,
                'notification' => ['title' => $payload['title'], 'body' => $payload['body']],
                'data' => ['url' => (string) ($payload['url'] ?? '/')],
                'android' => [
                    'priority' => 'HIGH',
                    'notification' => ['channel_id' => 'ayo_commandes'],
                ],
            ],
        ];

        [$status, $body] = $this->httpJson(
            "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send",
            $message,
            ['Authorization: Bearer ' . $accessToken]
        );

        if ($status === 200) {
            return true;
        }
        // UNREGISTERED / INVALID_ARGUMENT sur le token : appareil désinstallé ou token mort.
        if (str_contains($body, 'UNREGISTERED') || str_contains($body, 'INVALID_ARGUMENT')) {
            return false;
        }
        Log::app()->warning('push.fcm_failed', ['status' => $status]);

        return null;
    }

    /** Jeton OAuth2 du compte de service Firebase (JWT signé RS256, mis en cache par requête). */
    private function fcmAccessToken(string $credentialsPath): ?string
    {
        if ($this->fcmAccessToken !== null) {
            return $this->fcmAccessToken;
        }

        $credentials = json_decode((string) file_get_contents($credentialsPath), true);
        if (!is_array($credentials) || empty($credentials['client_email']) || empty($credentials['private_key'])) {
            Log::app()->error('push.fcm_credentials_invalid');

            return null;
        }

        $now = time();
        $jwt = $this->signJwt(
            ['alg' => 'RS256', 'typ' => 'JWT'],
            [
                'iss' => $credentials['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token',
                'iat' => $now,
                'exp' => $now + 3600,
            ],
            (string) $credentials['private_key'],
            OPENSSL_ALGO_SHA256
        );
        if ($jwt === null) {
            return null;
        }

        [$status, $body] = $this->httpForm('https://oauth2.googleapis.com/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]);
        $data = json_decode($body, true);
        if ($status !== 200 || empty($data['access_token'])) {
            Log::app()->error('push.fcm_auth_failed', ['status' => $status]);

            return null;
        }

        return $this->fcmAccessToken = (string) $data['access_token'];
    }

    /** @return ?bool même contrat que sendFcm() */
    private function sendApns(string $token, array $payload): ?bool
    {
        $keyPath = $_ENV['APNS_KEY_PATH'] ?? '';
        $keyId = $_ENV['APNS_KEY_ID'] ?? '';
        $teamId = $_ENV['APNS_TEAM_ID'] ?? '';
        $bundleId = $_ENV['APNS_BUNDLE_ID'] ?? 'com.jobivoire.ayo';
        if ($keyPath === '' || $keyId === '' || $teamId === '' || !is_readable($keyPath)) {
            return null;
        }

        $jwt = $this->apnsJwt($keyPath, $keyId, $teamId);
        if ($jwt === null) {
            return null;
        }

        $host = ($_ENV['APNS_ENV'] ?? 'sandbox') === 'production'
            ? 'https://api.push.apple.com'
            : 'https://api.sandbox.push.apple.com';

        [$status, $body] = $this->httpJson(
            "{$host}/3/device/{$token}",
            [
                'aps' => [
                    'alert' => ['title' => $payload['title'], 'body' => $payload['body']],
                    'sound' => 'default',
                ],
                'url' => (string) ($payload['url'] ?? '/'),
            ],
            [
                'Authorization: Bearer ' . $jwt,
                'apns-topic: ' . $bundleId,
                'apns-push-type: alert',
                'apns-priority: 10',
            ],
            http2: true
        );

        if ($status === 200) {
            return true;
        }
        if (str_contains($body, 'BadDeviceToken') || str_contains($body, 'Unregistered')) {
            return false;
        }
        Log::app()->warning('push.apns_failed', ['status' => $status]);

        return null;
    }

    /** JWT APNs ES256, régénéré au plus toutes les 50 minutes (limite Apple : 20 min – 1 h). */
    private function apnsJwt(string $keyPath, string $keyId, string $teamId): ?string
    {
        if ($this->apnsJwt !== null && time() - $this->apnsJwtAt < 3000) {
            return $this->apnsJwt;
        }

        $jwt = $this->signJwt(
            ['alg' => 'ES256', 'kid' => $keyId],
            ['iss' => $teamId, 'iat' => time()],
            (string) file_get_contents($keyPath),
            OPENSSL_ALGO_SHA256,
            ecdsa: true
        );
        if ($jwt === null) {
            Log::app()->error('push.apns_key_invalid');

            return null;
        }

        $this->apnsJwtAt = time();

        return $this->apnsJwt = $jwt;
    }

    private function signJwt(array $header, array $claims, string $privateKeyPem, int $algo, bool $ecdsa = false): ?string
    {
        $encode = static fn (array $data): string => rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');
        $signingInput = $encode($header) . '.' . $encode($claims);

        $key = openssl_pkey_get_private($privateKeyPem);
        if ($key === false || !openssl_sign($signingInput, $signature, $key, $algo)) {
            return null;
        }

        if ($ecdsa) {
            // openssl renvoie une signature DER ; JWS exige le format brut r||s (64 octets en P-256).
            $signature = $this->derToRawEcdsa($signature);
            if ($signature === null) {
                return null;
            }
        }

        return $signingInput . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }

    private function derToRawEcdsa(string $der): ?string
    {
        $offset = 0;
        if (ord($der[$offset++] ?? "\0") !== 0x30) {
            return null;
        }
        $offset++; // longueur de la séquence
        $parts = [];
        for ($i = 0; $i < 2; $i++) {
            if (ord($der[$offset++] ?? "\0") !== 0x02) {
                return null;
            }
            $length = ord($der[$offset++]);
            $value = ltrim(substr($der, $offset, $length), "\0");
            $offset += $length;
            $parts[] = str_pad($value, 32, "\0", STR_PAD_LEFT);
        }

        return implode('', $parts);
    }

    /** @return array{0:int,1:string} [statut HTTP, corps] */
    private function httpJson(string $url, array $payload, array $headers, bool $http2 = false): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => [...$headers, 'Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
        ]);
        if ($http2 && defined('CURL_HTTP_VERSION_2_0')) {
            curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_2_0);
        }

        return $this->execCurl($ch);
    }

    /** @return array{0:int,1:string} */
    private function httpForm(string $url, array $fields): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
        ]);

        return $this->execCurl($ch);
    }

    /** @return array{0:int,1:string} */
    private function execCurl(\CurlHandle $ch): array
    {
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return [$status, is_string($body) ? $body : ''];
    }
}
