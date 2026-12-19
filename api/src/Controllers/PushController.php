<?php

declare(strict_types=1);

namespace Saveurs\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Saveurs\Support\Database;
use Saveurs\Support\JsonResponse;

final class PushController
{
    /** GET /push/vapid-key — clé publique nécessaire côté navigateur pour s'abonner. */
    public function vapidKey(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, ['publicKey' => $_ENV['VAPID_PUBLIC_KEY']]);
    }

    /** POST /push/subscribe — enregistre l'abonnement du navigateur pour le compte connecté. */
    public function subscribe(Request $request, Response $response): Response
    {
        $body = (array) $request->getParsedBody();
        $keys = $body['keys'] ?? [];

        if (empty($body['endpoint']) || empty($keys['p256dh']) || empty($keys['auth'])) {
            return JsonResponse::error($response, 422, "Abonnement push invalide");
        }

        // L-5 : la clé unique porte sur endpoint seul. On ne réassigne JAMAIS user_id sur conflit —
        // sinon un compte pouvait « voler » l'endpoint push d'un autre en le soumettant, détournant
        // ses notifications de commande. On ne met à jour les clés que si l'abonnement lui appartient.
        Database::connection()->prepare(
            'INSERT INTO push_subscriptions (user_id, endpoint, p256dh, auth) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                p256dh = IF(user_id = VALUES(user_id), VALUES(p256dh), p256dh),
                auth   = IF(user_id = VALUES(user_id), VALUES(auth), auth)'
        )->execute([
            $request->getAttribute('user_id'),
            $body['endpoint'],
            $keys['p256dh'],
            $keys['auth'],
        ]);

        return JsonResponse::ok($response, ['subscribed' => true], 201);
    }

    /** POST /push/unsubscribe */
    public function unsubscribe(Request $request, Response $response): Response
    {
        $body = (array) $request->getParsedBody();

        if (empty($body['endpoint'])) {
            return JsonResponse::error($response, 422, 'endpoint requis');
        }

        Database::connection()->prepare('DELETE FROM push_subscriptions WHERE endpoint = ? AND user_id = ?')
            ->execute([$body['endpoint'], $request->getAttribute('user_id')]);

        return JsonResponse::ok($response, ['unsubscribed' => true]);
    }

    /** POST /push/device — enregistre le token natif (FCM/APNs) de l'appareil connecté. */
    public function registerDevice(Request $request, Response $response): Response
    {
        $body = (array) $request->getParsedBody();
        $platform = $body['platform'] ?? '';
        $token = $body['token'] ?? '';

        if (!in_array($platform, ['android', 'ios'], true) || !is_string($token) || $token === '' || strlen($token) > 512) {
            return JsonResponse::error($response, 422, 'Token d’appareil invalide');
        }

        // Même garde que le Web Push : un token déjà rattaché à un autre compte
        // n'est jamais réassigné silencieusement par un tiers.
        Database::connection()->prepare(
            'INSERT INTO device_tokens (user_id, platform, token) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE
                platform = IF(user_id = VALUES(user_id), VALUES(platform), platform),
                updated_at = IF(user_id = VALUES(user_id), NOW(), updated_at)'
        )->execute([$request->getAttribute('user_id'), $platform, $token]);

        return JsonResponse::ok($response, ['registered' => true], 201);
    }

    /** POST /push/device/unregister — retire le token natif (déconnexion, refus de permission). */
    public function unregisterDevice(Request $request, Response $response): Response
    {
        $body = (array) $request->getParsedBody();
        if (empty($body['token']) || !is_string($body['token'])) {
            return JsonResponse::error($response, 422, 'token requis');
        }

        Database::connection()->prepare('DELETE FROM device_tokens WHERE token = ? AND user_id = ?')
            ->execute([$body['token'], $request->getAttribute('user_id')]);

        return JsonResponse::ok($response, ['unregistered' => true]);
    }
}
