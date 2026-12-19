<?php

declare(strict_types=1);

use Saveurs\Controllers\AdminController;
use Saveurs\Controllers\AuthController;
use Saveurs\Controllers\ConnectController;
use Saveurs\Controllers\DriverController;
use Saveurs\Controllers\MenuController;
use Saveurs\Controllers\MonitoringController;
use Saveurs\Controllers\OrderController;
use Saveurs\Controllers\PaymentController;
use Saveurs\Controllers\PushController;
use Saveurs\Controllers\RealtimeController;
use Saveurs\Controllers\RestaurantController;
use Saveurs\Controllers\WebAuthnController;
use Saveurs\Middleware\AuthMiddleware;
use Saveurs\Support\Log;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;

require __DIR__ . '/../vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->load();

$app = AppFactory::create();
$app->addBodyParsingMiddleware();

// Les traces d'erreur (chemins serveur, requêtes SQL, structure interne) ne doivent jamais
// être renvoyées au client — seul un APP_DEBUG=true explicite (dev local) les affiche.
// Elles partent en revanche systématiquement dans api/storage/logs/app.log : sans logger
// explicite, Slim se rabattait sur error_log() et les traces se perdaient selon l'hébergeur.
$debug = ($_ENV['APP_DEBUG'] ?? 'false') === 'true';
$app->addErrorMiddleware($debug, true, true, Log::app());

// CORS en allowlist explicite : site web de production + origines de l'app native
// Capacitor (Android sert en https://localhost, iOS en capacitor://localhost).
// CORS_ORIGIN (historique, une origine) et CORS_ORIGINS (liste séparée par des virgules)
// ajoutent des origines, typiquement le front local en développement
// (http://localhost:5500 dans .env.example) — à ne pas mettre en production.
// Jamais de '*' : les requêtes portent un jeton Authorization.
$app->add(function ($request, $handler) {
    $response = $handler->handle($request);

    $allowedOrigins = [
        'https://ayo.jobivoire.com',
        'https://localhost',
        'capacitor://localhost',
    ];
    foreach (['CORS_ORIGIN', 'CORS_ORIGINS'] as $envKey) {
        foreach (explode(',', $_ENV[$envKey] ?? '') as $origin) {
            $origin = trim($origin);
            if ($origin !== '' && $origin !== '*') {
                $allowedOrigins[] = $origin;
            }
        }
    }

    $requestOrigin = $request->getHeaderLine('Origin');
    if ($requestOrigin !== '' && in_array($requestOrigin, $allowedOrigins, true)) {
        $response = $response->withHeader('Access-Control-Allow-Origin', $requestOrigin);
    }

    return $response
        ->withHeader('Vary', 'Origin')
        ->withHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization, Idempotency-Key')
        ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PATCH, PUT, DELETE, OPTIONS')
        ->withHeader('Access-Control-Max-Age', '86400')
        ->withHeader('X-Content-Type-Options', 'nosniff')
        ->withHeader('X-Frame-Options', 'DENY')
        ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
});
$app->options('/{routes:.+}', fn ($request, $response) => $response);

$responseFactory = new ResponseFactory();
$auth = fn (?string $role = null) => new AuthMiddleware($responseFactory, $role);

$app->group('/api/v1', function ($group) use ($auth) {
    // Auth — publique
    $group->post('/auth/register', [AuthController::class, 'register']);
    $group->post('/auth/login', [AuthController::class, 'login']);
    $group->post('/auth/refresh', [AuthController::class, 'refresh']);
    $group->get('/auth/me', [AuthController::class, 'me'])->add($auth());

    // Restaurants & menus — lecture publique, création par le restaurateur
    $group->post('/restaurants', [RestaurantController::class, 'create'])->add($auth('restaurant_owner'));
    $group->patch('/restaurants/{id}', [RestaurantController::class, 'update'])->add($auth('restaurant_owner'));
    $group->get('/restaurant/mine', [RestaurantController::class, 'mine'])->add($auth('restaurant_owner'));
    $group->get('/restaurant/mine/menu', [RestaurantController::class, 'mineMenu'])->add($auth('restaurant_owner'));
    $group->get('/restaurants', [RestaurantController::class, 'index']);
    $group->get('/restaurants/{id}', [RestaurantController::class, 'show']);
    $group->get('/restaurants/{id}/menu', [RestaurantController::class, 'menu']);

    // Gestion du menu — restaurateur uniquement
    $group->post('/restaurants/{id}/menu/categories', [MenuController::class, 'createCategory'])
        ->add($auth('restaurant_owner'));
    $group->post('/restaurants/{id}/menu/items', [MenuController::class, 'create'])
        ->add($auth('restaurant_owner'));
    $group->patch('/restaurants/{id}/menu/items/{itemId}', [MenuController::class, 'update'])
        ->add($auth('restaurant_owner'));
    $group->post('/restaurants/{id}/menu/items/{itemId}/options', [MenuController::class, 'createOption'])
        ->add($auth('restaurant_owner'));
    $group->patch('/restaurants/{id}/menu/items/{itemId}/options/{optionId}', [MenuController::class, 'updateOption'])
        ->add($auth('restaurant_owner'));
    $group->delete('/restaurants/{id}/menu/items/{itemId}/options/{optionId}', [MenuController::class, 'deleteOption'])
        ->add($auth('restaurant_owner'));

    // Commandes — authentifié, rôle vérifié dans le contrôleur selon la partie prenante
    $group->post('/orders/quote', [OrderController::class, 'quote'])->add($auth('client'));
    $group->post('/orders', [OrderController::class, 'create'])->add($auth('client'));
    $group->get('/orders/mine', [OrderController::class, 'mine'])->add($auth('client'));
    $group->get('/recommendations/mine', [OrderController::class, 'recommendationForClient'])->add($auth('client'));
    $group->get('/orders/{id}', [OrderController::class, 'show'])->add($auth());
    $group->patch('/orders/{id}/status', [OrderController::class, 'updateStatus'])->add($auth());
    $group->patch('/orders/{id}/claim', [OrderController::class, 'claim'])->add($auth('driver'));

    // Back-office restaurateur
    $group->get('/restaurant/orders/live', [OrderController::class, 'liveForRestaurant'])
        ->add($auth('restaurant_owner'));
    $group->get('/restaurant/orders/history', [OrderController::class, 'historyForRestaurant'])
        ->add($auth('restaurant_owner'));
    $group->get('/restaurant/stats', [OrderController::class, 'statsForRestaurant'])
        ->add($auth('restaurant_owner'));

    // App livreur
    $group->get('/driver/me', [DriverController::class, 'me'])->add($auth('driver'));
    $group->post('/driver/kyc-document', [DriverController::class, 'uploadKycDocument'])->add($auth('driver'));
    $group->get('/driver/orders/available', [OrderController::class, 'availableForDriver'])->add($auth('driver'));
    $group->get('/driver/orders/active', [OrderController::class, 'activeForDriver'])->add($auth('driver'));
    $group->patch('/driver/status', [DriverController::class, 'updateStatus'])->add($auth('driver'));
    $group->post('/driver/location', [DriverController::class, 'updateLocation'])->add($auth('driver'));

    // Admin — revue KYC des livreurs
    $group->get('/admin/drivers', [AdminController::class, 'listDriversForKyc'])->add($auth('admin'));
    $group->get('/admin/drivers/{id}/kyc-document', [AdminController::class, 'kycDocument'])->add($auth('admin'));
    $group->patch('/admin/drivers/{id}/kyc', [AdminController::class, 'decideKyc'])->add($auth('admin'));

    // Admin — supervision des transactions (paiements, virements, piste d'audit)
    $group->get('/admin/metrics', [MonitoringController::class, 'metrics'])->add($auth('admin'));
    $group->get('/admin/transactions', [MonitoringController::class, 'transactions'])->add($auth('admin'));
    $group->get('/admin/payouts', [MonitoringController::class, 'payouts'])->add($auth('admin'));
    $group->get('/admin/orders/{id}/events', [MonitoringController::class, 'orderEvents'])->add($auth('admin'));
    $group->get('/admin/fraud-alerts', [MonitoringController::class, 'fraudAlerts'])->add($auth('admin'));
    $group->patch('/admin/fraud-alerts/{id}', [MonitoringController::class, 'updateFraudAlert'])->add($auth('admin'));

    // Sonde publique pour les monitors externes — aucune donnée métier exposée.
    $group->get('/health', [MonitoringController::class, 'health']);

    // Paiement — CinetPay (mobile money, voir §5)
    $group->post('/payments/intent', [PaymentController::class, 'createIntent'])->add($auth('client'));
    $group->post('/webhooks/cinetpay', [PaymentController::class, 'cinetpayWebhook']);

    // Compte mobile money — restaurateur ou livreur
    $group->get('/connect/status', [ConnectController::class, 'status'])->add($auth());
    $group->patch('/connect/mobile-money', [ConnectController::class, 'updateMobileMoney'])->add($auth());

    // Notifications push
    $group->get('/push/vapid-key', [PushController::class, 'vapidKey']);
    $group->post('/push/subscribe', [PushController::class, 'subscribe'])->add($auth());
    $group->post('/push/unsubscribe', [PushController::class, 'unsubscribe'])->add($auth());
    $group->post('/push/device', [PushController::class, 'registerDevice'])->add($auth());
    $group->post('/push/device/unregister', [PushController::class, 'unregisterDevice'])->add($auth());

    // Temps réel — autorisation des canaux privés Pusher
    $group->post('/realtime/auth', [RealtimeController::class, 'auth'])->add($auth());

    // Connexion biométrique (WebAuthn / passkeys)
    $group->post('/webauthn/register/options', [WebAuthnController::class, 'registerOptions'])->add($auth());
    $group->post('/webauthn/register/verify', [WebAuthnController::class, 'registerVerify'])->add($auth());
    $group->get('/webauthn/credentials', [WebAuthnController::class, 'list'])->add($auth());
    $group->delete('/webauthn/credentials/{id}', [WebAuthnController::class, 'delete'])->add($auth());
    $group->post('/webauthn/login/options', [WebAuthnController::class, 'loginOptions']);
    $group->post('/webauthn/login/verify', [WebAuthnController::class, 'loginVerify']);
});

$app->run();
