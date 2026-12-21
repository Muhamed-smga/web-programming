<?php

use Sarajevo2B\Backend\Config\Database;
use Sarajevo2B\Backend\DAO\AdminStatsDAO;
use Sarajevo2B\Backend\DAO\CategoryDAO;
use Sarajevo2B\Backend\DAO\EventDAO;
use Sarajevo2B\Backend\DAO\FavoriteDAO;
use Sarajevo2B\Backend\DAO\PlaceDAO;
use Sarajevo2B\Backend\DAO\ReviewDAO;
use Sarajevo2B\Backend\DAO\UserDAO;
use Sarajevo2B\Backend\Middleware\AuthMiddleware;
use Sarajevo2B\Backend\Middleware\ErrorHandlerMiddleware;
use Sarajevo2B\Backend\Middleware\RequestLoggingMiddleware;
use Sarajevo2B\Backend\Middleware\RoleMiddleware;
use Sarajevo2B\Backend\Services\AdminStatsService;
use Sarajevo2B\Backend\Services\AccessControlService;
use Sarajevo2B\Backend\Services\ApiException;
use Sarajevo2B\Backend\Services\AuthService;
use Sarajevo2B\Backend\Services\CategoryService;
use Sarajevo2B\Backend\Services\EventService;
use Sarajevo2B\Backend\Services\FavoriteService;
use Sarajevo2B\Backend\Services\ExternalApiService;
use Sarajevo2B\Backend\Services\Logger;
use Sarajevo2B\Backend\Services\PlaceService;
use Sarajevo2B\Backend\Services\ReviewService;
use Sarajevo2B\Backend\Services\UserService;

require __DIR__ . '/vendor/autoload.php';

$logger = new Logger(__DIR__ . '/logs');
$requestLoggingMiddleware = new RequestLoggingMiddleware($logger);
$errorHandlerMiddleware = new ErrorHandlerMiddleware($logger, $requestLoggingMiddleware);
Flight::map('error', [$errorHandlerMiddleware, 'handle']);
Flight::map('notFound', [$errorHandlerMiddleware, 'notFound']);
Flight::map('methodNotFound', [$errorHandlerMiddleware, 'methodNotFound']);

try {
    $config = require __DIR__ . '/config/config.php';
    $logger->setDirectory((string) ($config['logging']['directory'] ?? (__DIR__ . '/logs')));
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allowedOrigins = $config['cors']['allowed_origins'] ?? [];
    if (is_string($origin) && is_array($allowedOrigins) && in_array($origin, $allowedOrigins, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin', false);
        header('Access-Control-Allow-Headers: Content-Type, Authorization');
        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
        header('Access-Control-Max-Age: 600');
    }

    $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS'
        && is_string($requestPath)
        && ($requestPath === '/api' || str_starts_with($requestPath, '/api/'))) {
        http_response_code(204);
        exit;
    }

    if (strlen($config['jwt']['secret']) < 32) {
        throw new RuntimeException('SARAJEVO2B_JWT_SECRET must contain at least 32 characters.');
    }
    $pdo = Database::connection($config);
} catch (Throwable $exception) {
    $errorHandlerMiddleware->handleInitializationFailure($exception);
}

$userDAO = new UserDAO($pdo);
$userService = new UserService($userDAO, $logger);
$authService = new AuthService($userDAO, $config['jwt']['secret'], (int) $config['jwt']['ttl'], $logger);
$authMiddleware = new AuthMiddleware($authService);
$adminMiddleware = new RoleMiddleware('admin');
$authenticatedRoleMiddleware = new RoleMiddleware(['admin', 'user']);
$accessControlService = new AccessControlService();
$categoryService = new CategoryService(new CategoryDAO($pdo), $logger);
$placeDAO = new PlaceDAO($pdo);
$placeService = new PlaceService($placeDAO, $logger);
$favoriteService = new FavoriteService(new FavoriteDAO($pdo), $logger);
$eventService = new EventService(new EventDAO($pdo), $placeDAO, $logger);
$reviewService = new ReviewService(new ReviewDAO($pdo), $placeDAO, $accessControlService, $logger);
$adminStatsService = new AdminStatsService(new AdminStatsDAO($pdo));
$externalApiService = new ExternalApiService($config['external'] ?? [], $logger);

$readBody = static function (): array {
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (!preg_match('/^\s*application\/json(?:\s*;|$)/i', $contentType)) {
        throw new ApiException('Content-Type must be application/json.', 400);
    }

    $body = file_get_contents('php://input');
    if ($body === '') {
        return [];
    }

    $decoded = json_decode($body);
    if (!is_object($decoded)) {
        throw new ApiException('The request body must be a JSON object.', 400);
    }

    return get_object_vars($decoded);
};

$route = static function (string $method, string $path, callable $handler, array $middleware = []) use (
    $errorHandlerMiddleware
): void {
    $registered = Flight::route($method . ' ' . $path, $handler);
    foreach ($middleware as $item) {
        $registered->addMiddleware($item);
    }
    $registered->addMiddleware($errorHandlerMiddleware);
};

$json = static function ($data, int $status = 200): void {
    Flight::json(['data' => $data], $status);
};

$id = static function (string $rawId): int {
    if (!ctype_digit($rawId) || (int) $rawId < 1) {
        throw new ApiException('The ID must be a positive integer.', 400);
    }
    return (int) $rawId;
};

$currentUser = static function (): array {
    $user = Flight::get('currentUser');
    if (!is_array($user)) {
        throw new ApiException('Authentication is required.', 401);
    }
    return $user;
};

$route('GET', '/api/health', static function () use ($json): void {
    $json(['status' => 'ok']);
});

$route('GET', '/api/external/weather', static function () use (
    $placeService,
    $externalApiService,
    $json
): void {
    $hasPlaceId = array_key_exists('place_id', $_GET);
    $hasLatitude = array_key_exists('lat', $_GET);
    $hasLongitude = array_key_exists('lon', $_GET);

    if ($hasPlaceId && ($hasLatitude || $hasLongitude)) {
        throw new ApiException('Use either place_id or lat and lon.', 400);
    }

    if ($hasPlaceId) {
        $placeId = $_GET['place_id'];
        if (!is_string($placeId) || !ctype_digit($placeId) || (int) $placeId < 1) {
            throw new ApiException('The place_id must be a positive integer.', 400);
        }
        $place = $placeService->getById((int) $placeId);
        if ($place['latitude'] === null || $place['longitude'] === null
            || !is_numeric($place['latitude']) || !is_numeric($place['longitude'])) {
            throw new ApiException('This place has no coordinates.', 400);
        }
        $coordinates = [(float) $place['latitude'], (float) $place['longitude']];
    } elseif ($hasLatitude || $hasLongitude) {
        if (!$hasLatitude || !$hasLongitude || !is_string($_GET['lat']) || !is_string($_GET['lon'])
            || !is_numeric($_GET['lat']) || !is_numeric($_GET['lon'])) {
            throw new ApiException('Both lat and lon must be valid numbers.', 400);
        }
        $coordinates = [(float) $_GET['lat'], (float) $_GET['lon']];
    } else {
        $coordinates = [43.8563, 18.4131];
    }

    $json($externalApiService->getWeather($coordinates[0], $coordinates[1]));
});

$route('POST', '/api/auth/register', static function () use ($readBody, $userService, $json): void {
    $json($userService->register($readBody()), 201);
});

$route('POST', '/api/auth/login', static function () use ($readBody, $authService, $json): void {
    $json($authService->login($readBody()));
});

$route('GET', '/api/me', static function () use ($currentUser, $json): void {
    $json($currentUser());
}, [$authMiddleware, $authenticatedRoleMiddleware]);

$route('PATCH', '/api/me', static function () use ($currentUser, $readBody, $userService, $json): void {
    $user = $currentUser();
    $json($userService->update((int) $user['id'], $readBody(), false, (int) $user['id']));
}, [$authMiddleware, $authenticatedRoleMiddleware]);
$route('GET', '/api/me/reviews', static function () use ($currentUser, $reviewService, $json): void {
    $user = $currentUser();
    $json($reviewService->getAll(['user_id' => (int) $user['id']]));
}, [$authMiddleware, $authenticatedRoleMiddleware]);
$route('GET', '/api/me/favorites', static function () use ($currentUser, $favoriteService, $json): void {
    $json($favoriteService->getForUser((int) $currentUser()['id']));
}, [$authMiddleware, $authenticatedRoleMiddleware]);
$route('POST', '/api/me/favorites', static function () use (
    $currentUser,
    $readBody,
    $favoriteService,
    $json
): void {
    $result = $favoriteService->add((int) $currentUser()['id'], $readBody());
    $json($result['favorite'], $result['created'] ? 201 : 200);
}, [$authMiddleware, $authenticatedRoleMiddleware]);
$route('DELETE', '/api/me/favorites/@placeId:[A-Za-z0-9._~-]+', static function (string $rawPlaceId) use (
    $id,
    $currentUser,
    $favoriteService,
    $json
): void {
    $favoriteService->remove((int) $currentUser()['id'], $id($rawPlaceId));
    $json(['message' => 'Favorite deleted successfully.']);
}, [$authMiddleware, $authenticatedRoleMiddleware]);

$route('GET', '/api/categories', static function () use ($categoryService, $json): void {
    $json($categoryService->getAll());
});
$route('GET', '/api/categories/@id:[A-Za-z0-9._~-]+', static function (string $rawId) use ($id, $categoryService, $json): void {
    $json($categoryService->getById($id($rawId)));
});
$route('POST', '/api/categories', static function () use ($currentUser, $readBody, $categoryService, $json): void {
    $json($categoryService->create($readBody(), (int) $currentUser()['id']), 201);
}, [$authMiddleware, $adminMiddleware]);
foreach (['PUT', 'PATCH'] as $method) {
    $route($method, '/api/categories/@id:[A-Za-z0-9._~-]+', static function (string $rawId) use (
        $id,
        $readBody,
        $currentUser,
        $categoryService,
        $json,
        $method
    ): void {
        $json($categoryService->update(
            $id($rawId),
            $readBody(),
            $method === 'PUT',
            (int) $currentUser()['id']
        ));
    }, [$authMiddleware, $adminMiddleware]);
}
$route('DELETE', '/api/categories/@id:[A-Za-z0-9._~-]+', static function (string $rawId) use ($id, $currentUser, $categoryService, $json): void {
    $categoryService->delete($id($rawId), (int) $currentUser()['id']);
    $json(['message' => 'Category deleted successfully.']);
}, [$authMiddleware, $adminMiddleware]);

$route('GET', '/api/places', static function () use ($placeService, $json): void {
    $json($placeService->getAll($_GET));
});
$route('GET', '/api/places/@id:[A-Za-z0-9._~-]+', static function (string $rawId) use ($id, $placeService, $json): void {
    $json($placeService->getById($id($rawId)));
});
$route('POST', '/api/places', static function () use ($currentUser, $readBody, $placeService, $json): void {
    $json($placeService->create($readBody(), (int) $currentUser()['id']), 201);
}, [$authMiddleware, $adminMiddleware]);
foreach (['PUT', 'PATCH'] as $method) {
    $route($method, '/api/places/@id:[A-Za-z0-9._~-]+', static function (string $rawId) use (
        $id,
        $readBody,
        $currentUser,
        $placeService,
        $json,
        $method
    ): void {
        $json($placeService->update(
            $id($rawId),
            $readBody(),
            $method === 'PUT',
            (int) $currentUser()['id']
        ));
    }, [$authMiddleware, $adminMiddleware]);
}
$route('DELETE', '/api/places/@id:[A-Za-z0-9._~-]+', static function (string $rawId) use ($id, $currentUser, $placeService, $json): void {
    $placeService->delete($id($rawId), (int) $currentUser()['id']);
    $json(['message' => 'Place deleted successfully.']);
}, [$authMiddleware, $adminMiddleware]);

$route('GET', '/api/events', static function () use ($eventService, $json): void {
    $json($eventService->getAll($_GET));
});
$route('GET', '/api/events/@id:[A-Za-z0-9._~-]+', static function (string $rawId) use ($id, $eventService, $json): void {
    $json($eventService->getById($id($rawId)));
});
$route('POST', '/api/events', static function () use ($currentUser, $readBody, $eventService, $json): void {
    $json($eventService->create($readBody(), (int) $currentUser()['id']), 201);
}, [$authMiddleware, $adminMiddleware]);
foreach (['PUT', 'PATCH'] as $method) {
    $route($method, '/api/events/@id:[A-Za-z0-9._~-]+', static function (string $rawId) use (
        $id,
        $readBody,
        $currentUser,
        $eventService,
        $json,
        $method
    ): void {
        $json($eventService->update(
            $id($rawId),
            $readBody(),
            $method === 'PUT',
            (int) $currentUser()['id']
        ));
    }, [$authMiddleware, $adminMiddleware]);
}
$route('DELETE', '/api/events/@id:[A-Za-z0-9._~-]+', static function (string $rawId) use ($id, $currentUser, $eventService, $json): void {
    $eventService->delete($id($rawId), (int) $currentUser()['id']);
    $json(['message' => 'Event deleted successfully.']);
}, [$authMiddleware, $adminMiddleware]);

$route('GET', '/api/reviews', static function () use ($reviewService, $json): void {
    $json($reviewService->getAll($_GET));
});
$route('GET', '/api/reviews/@id:[A-Za-z0-9._~-]+', static function (string $rawId) use ($id, $reviewService, $json): void {
    $json($reviewService->getById($id($rawId)));
});
$route('POST', '/api/reviews', static function () use ($currentUser, $readBody, $reviewService, $json): void {
    $user = $currentUser();
    $json($reviewService->create((int) $user['id'], $readBody()), 201);
}, [$authMiddleware, $authenticatedRoleMiddleware]);
$route('PUT', '/api/reviews/@id:[A-Za-z0-9._~-]+', static function (string $rawId) use (
    $id,
    $currentUser,
    $readBody,
    $reviewService,
    $json
): void {
    $reviewId = $id($rawId);
    $user = $currentUser();
    $reviewService->getByIdForModification($reviewId, $user);
    $data = $readBody();
    \Sarajevo2B\Backend\Services\Input::requireKeys($data, ['rating', 'comment']);
    $json($reviewService->update($reviewId, $data, (int) $user['id']));
}, [$authMiddleware, $authenticatedRoleMiddleware]);
$route('PATCH', '/api/reviews/@id:[A-Za-z0-9._~-]+', static function (string $rawId) use (
    $id,
    $currentUser,
    $readBody,
    $reviewService,
    $json
): void {
    $reviewId = $id($rawId);
    $user = $currentUser();
    $reviewService->getByIdForModification($reviewId, $user);
    $json($reviewService->update($reviewId, $readBody(), (int) $user['id']));
}, [$authMiddleware, $authenticatedRoleMiddleware]);
$route('DELETE', '/api/reviews/@id:[A-Za-z0-9._~-]+', static function (string $rawId) use (
    $id,
    $currentUser,
    $reviewService,
    $json
): void {
    $reviewId = $id($rawId);
    $user = $currentUser();
    $reviewService->getByIdForModification($reviewId, $user);
    $reviewService->delete($reviewId, (int) $user['id']);
    $json(['message' => 'Review deleted successfully.']);
}, [$authMiddleware, $authenticatedRoleMiddleware]);

$route('GET', '/api/users', static function () use ($userService, $json): void {
    $json($userService->getAll());
}, [$authMiddleware, $adminMiddleware]);
$route('GET', '/api/admin/stats', static function () use ($adminStatsService, $json): void {
    $json($adminStatsService->getStats());
}, [$authMiddleware, $adminMiddleware]);
$route('POST', '/api/users', static function () use ($currentUser, $readBody, $userService, $json): void {
    $json($userService->createByAdmin($readBody(), (int) $currentUser()['id']), 201);
}, [$authMiddleware, $adminMiddleware]);
$route('GET', '/api/users/@id:[A-Za-z0-9._~-]+', static function (string $rawId) use (
    $id,
    $currentUser,
    $userService,
    $json,
    $accessControlService
): void {
    $userId = $id($rawId);
    $accessControlService->assertOwnerOrAdmin($currentUser(), $userId);
    $json($userService->getById($userId));
}, [$authMiddleware, $authenticatedRoleMiddleware]);
foreach (['PUT', 'PATCH'] as $method) {
    $route($method, '/api/users/@id:[A-Za-z0-9._~-]+', static function (string $rawId) use (
        $id,
        $currentUser,
        $readBody,
        $userService,
        $json,
        $accessControlService,
        $method
    ): void {
        $userId = $id($rawId);
        $user = $currentUser();
        $accessControlService->assertOwnerOrAdmin($user, $userId);
        $json($userService->update(
            $userId,
            $readBody(),
            $user['role'] === 'admin',
            (int) $user['id'],
            $method === 'PUT'
        ));
    }, [$authMiddleware, $authenticatedRoleMiddleware]);
}
$route('DELETE', '/api/users/@id:[A-Za-z0-9._~-]+', static function (string $rawId) use ($id, $currentUser, $userService, $json): void {
    $userService->delete($id($rawId), (int) $currentUser()['id']);
    $json(['message' => 'User deleted successfully.']);
}, [$authMiddleware, $adminMiddleware]);

$openApiHandler = static function (): void {
    $specification = \OpenApi\Generator::scan([__DIR__ . '/openapi']);
    if ($specification === null) {
        throw new RuntimeException('The OpenAPI specification could not be generated.');
    }

    Flight::response()->header('Content-Type', 'application/json; charset=utf-8');
    Flight::response()->write($specification->toJson());
};
$route('GET', '/api/docs/openapi.json', $openApiHandler);
if (PHP_SAPI === 'cli-server') {
    $route('GET', '/openapi.json', $openApiHandler);
}

$route('GET', '/api/docs', static function (): void {
    $html = <<<'HTML'
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sarajevo2B API - Swagger UI</title>
    <link rel="stylesheet" href="https://unpkg.com/swagger-ui-dist@5.17.14/swagger-ui.css">
</head>
<body>
    <div id="swagger-ui"></div>
    <script src="https://unpkg.com/swagger-ui-dist@5.17.14/swagger-ui-bundle.js"></script>
    <script>
        window.onload = function () {
            window.ui = SwaggerUIBundle({
                url: '/api/docs/openapi.json',
                dom_id: '#swagger-ui',
                deepLinking: true,
                presets: [SwaggerUIBundle.presets.apis],
                layout: 'BaseLayout'
            });
        };
    </script>
</body>
</html>
HTML;

    Flight::response()->header('Content-Type', 'text/html; charset=utf-8');
    Flight::response()->write($html);
});

Flight::start();
