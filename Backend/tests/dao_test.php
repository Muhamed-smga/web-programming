<?php

use Sarajevo2B\Backend\DAO\CategoryDAO;
use Sarajevo2B\Backend\DAO\AdminStatsDAO;
use Sarajevo2B\Backend\DAO\EventDAO;
use Sarajevo2B\Backend\DAO\FavoriteDAO;
use Sarajevo2B\Backend\DAO\PlaceDAO;
use Sarajevo2B\Backend\DAO\ReviewDAO;
use Sarajevo2B\Backend\DAO\UserDAO;
use Sarajevo2B\Backend\Middleware\RoleMiddleware;
use Sarajevo2B\Backend\Services\AccessControlService;
use Sarajevo2B\Backend\Services\AdminStatsService;
use Sarajevo2B\Backend\Services\AuthService;
use Sarajevo2B\Backend\Services\CategoryService;
use Sarajevo2B\Backend\Services\EventService;
use Sarajevo2B\Backend\Services\FavoriteService;
use Sarajevo2B\Backend\Services\Logger;
use Sarajevo2B\Backend\Services\PlaceService;
use Sarajevo2B\Backend\Services\ReviewService;
use Sarajevo2B\Backend\Services\UserService;

require __DIR__ . '/../vendor/autoload.php';

$logDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sarajevo2b-dao-' . bin2hex(random_bytes(6));
$logger = new Logger($logDirectory);

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec(
    'CREATE TABLE users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name VARCHAR(100) NOT NULL,
        email VARCHAR(150) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        role VARCHAR(10) NOT NULL DEFAULT "user" CHECK (role IN ("admin", "user")),
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )'
);
$pdo->exec(
    'CREATE TABLE categories (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name VARCHAR(100) NOT NULL UNIQUE,
        description TEXT,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )'
);
$pdo->exec(
    'CREATE TABLE places (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        category_id INTEGER NOT NULL REFERENCES categories(id) ON DELETE RESTRICT,
        name VARCHAR(150) NOT NULL,
        description TEXT,
        address VARCHAR(255) NOT NULL,
        latitude NUMERIC,
        longitude NUMERIC,
        phone VARCHAR(30),
        website VARCHAR(255),
        opening_hours TEXT,
        image_url VARCHAR(500),
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )'
);
$pdo->exec(
    'CREATE TABLE events (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        place_id INTEGER REFERENCES places(id) ON DELETE SET NULL,
        title VARCHAR(150) NOT NULL,
        description TEXT,
        event_date DATE NOT NULL,
        start_time TIME,
        end_time TIME,
        image_url VARCHAR(500),
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )'
);
$pdo->exec(
    'CREATE TABLE reviews (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        place_id INTEGER NOT NULL REFERENCES places(id) ON DELETE CASCADE,
        rating INTEGER NOT NULL CHECK (rating BETWEEN 1 AND 5),
        comment TEXT,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (user_id, place_id)
    )'
);
$pdo->exec(
    'CREATE TABLE favorites (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
        place_id INTEGER NOT NULL REFERENCES places(id) ON DELETE CASCADE ON UPDATE CASCADE,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (user_id, place_id)
    )'
);

$users = new UserDAO($pdo);
$categories = new CategoryDAO($pdo);
$places = new PlaceDAO($pdo);
$events = new EventDAO($pdo);
$favorites = new FavoriteDAO($pdo);
$reviews = new ReviewDAO($pdo);
$userService = new UserService($users, $logger);
$categoryService = new CategoryService($categories, $logger);
$placeService = new PlaceService($places, $logger);
$eventService = new EventService($events, $places, $logger);
$favoriteService = new FavoriteService($favorites, $logger);
$accessControlService = new AccessControlService();
$reviewService = new ReviewService($reviews, $places, $accessControlService, $logger);

$user = $userService->register([
    'name' => 'DAO Test User',
    'email' => 'dao-' . bin2hex(random_bytes(6)) . '@example.test',
    'password' => 'TestPassword123',
]);
$userId = (int) $user['id'];
assertTrue(!array_key_exists('password_hash', $user), 'User API data must not expose password_hash.');
$storedUser = $users->getByEmail($user['email']);
assertTrue($storedUser !== null && password_verify('TestPassword123', $storedUser['password_hash']), 'Passwords must be hashed.');
$duplicateEmailRejected = false;
try {
    $userService->register([
        'name' => 'Duplicate User',
        'email' => $user['email'],
        'password' => 'AnotherPassword123',
    ]);
} catch (\Sarajevo2B\Backend\Services\ApiException $exception) {
    $duplicateEmailRejected = $exception->getStatus() === 400
        && $exception->getMessage() === 'Email is already registered.';
}
assertTrue($duplicateEmailRejected, 'Duplicate email was accepted.');
$roleMassAssignmentRejected = false;
try {
    $userService->register([
        'name' => 'Injected Admin',
        'email' => 'injected-' . bin2hex(random_bytes(6)) . '@example.test',
        'password' => 'AnotherPassword123',
        'role' => 'admin',
    ]);
} catch (\Sarajevo2B\Backend\Services\ApiException $exception) {
    $roleMassAssignmentRejected = $exception->getStatus() === 400;
}
assertTrue($roleMassAssignmentRejected, 'Public registration accepted a role field.');
$user = $users->update($userId, ['name' => 'Updated Test User']);
assertTrue($user['name'] === 'Updated Test User', 'User update failed.');
assertTrue(count($users->getAll()) === 1 && $users->getById($userId) !== null, 'User retrieval failed.');
$updatedProfile = $userService->update($userId, ['password' => 'ChangedPassword123'], false, $userId);
$storedUser = $users->getByEmail($user['email']);
assertTrue(
    !array_key_exists('password_hash', $updatedProfile)
        && $storedUser !== null
        && password_verify('ChangedPassword123', $storedUser['password_hash']),
    'Password update must hash the password and omit the hash from API data.'
);
$authService = new AuthService($users, str_repeat('s', 32), 3600, $logger);
$login = $authService->login(['email' => $user['email'], 'password' => 'ChangedPassword123']);
assertTrue(!array_key_exists('password_hash', $login['user']), 'Login response exposed password_hash.');
assertTrue($authService->authenticate($login['token'])['role'] === 'user', 'JWT authentication failed.');
$allowedRolesMiddleware = new RoleMiddleware(['admin', 'user']);
$adminOnlyMiddleware = new RoleMiddleware('admin');
\Flight::set('currentUser', null);
$missingRoleUserRejected = false;
try {
    $adminOnlyMiddleware->before([]);
} catch (\Sarajevo2B\Backend\Services\ApiException $exception) {
    $missingRoleUserRejected = $exception->getStatus() === 401;
}
assertTrue($missingRoleUserRejected, 'Role middleware did not return 401 without an authenticated user.');
\Flight::set('currentUser', ['id' => $userId, 'role' => 'user']);
$allowedRolesMiddleware->before([]);
$adminRoleRejected = false;
try {
    $adminOnlyMiddleware->before([]);
} catch (\Sarajevo2B\Backend\Services\ApiException $exception) {
    $adminRoleRejected = $exception->getStatus() === 403;
}
assertTrue($adminRoleRejected, 'Role middleware did not return 403 for a disallowed role.');
\Flight::set('currentUser', null);
$invalidTokenRejected = false;
try {
    $authService->authenticate('invalid.jwt.token');
} catch (\Sarajevo2B\Backend\Services\ApiException $exception) {
    $invalidTokenRejected = $exception->getStatus() === 401;
}
assertTrue($invalidTokenRejected, 'Invalid JWT was accepted.');
$users->update($userId, ['role' => 'admin']);
assertTrue($authService->authenticate($login['token'])['role'] === 'admin', 'JWT authentication trusted a stale token role.');
$ownRoleChangeRejected = false;
try {
    $userService->update($userId, ['role' => 'user'], true, $userId);
} catch (\Sarajevo2B\Backend\Services\ApiException $exception) {
    $ownRoleChangeRejected = $exception->getStatus() === 400;
}
assertTrue($ownRoleChangeRejected, 'An administrator was allowed to change their own role.');
$lastAdminDeletionRejected = false;
try {
    $userService->delete($userId, $userId);
} catch (\Sarajevo2B\Backend\Services\ApiException $exception) {
    $lastAdminDeletionRejected = $exception->getStatus() === 400;
}
assertTrue($lastAdminDeletionRejected, 'The last administrator was allowed to be deleted.');
$adminTestActor = $userService->register([
    'name' => 'Admin Test Actor',
    'email' => 'admin-actor-' . bin2hex(random_bytes(6)) . '@example.test',
    'password' => 'ActorPassword123',
]);
$lastAdminDemotionRejected = false;
try {
    $userService->update((int) $userId, ['role' => 'user'], true, (int) $adminTestActor['id']);
} catch (\Sarajevo2B\Backend\Services\ApiException $exception) {
    $lastAdminDemotionRejected = $exception->getStatus() === 400
        && $exception->getMessage() === 'The last administrator cannot be demoted.';
}
assertTrue($lastAdminDemotionRejected, 'The last administrator was allowed to be demoted.');
$secondAdmin = $userService->createByAdmin([
    'name' => 'Second Test Admin',
    'email' => 'admin-second-' . bin2hex(random_bytes(6)) . '@example.test',
    'password' => 'SecondAdmin123!',
    'role' => 'admin',
], (int) $adminTestActor['id']);
$userService->delete((int) $secondAdmin['id'], (int) $adminTestActor['id']);
assertTrue($users->countAdmins() === 1, 'Deleting one of two administrators did not preserve the last administrator.');
$userService->delete((int) $adminTestActor['id'], $userId);
$users->update($userId, ['role' => 'user']);

$category = $categoryService->create(
    ['name' => "'; SELECT 1; --", 'description' => 'Prepared value'],
    $userId
);
$categoryId = (int) $category['id'];
assertTrue($categoryService->getById($categoryId)['name'] === "'; SELECT 1; --", 'Parameterized string value was not preserved.');
$category = $categoryService->update($categoryId, ['description' => 'Partial update'], false, $userId);
assertTrue($category['description'] === 'Partial update', 'Category partial update failed.');
assertTrue(count($categoryService->getAll()) === 1, 'Category retrieval failed.');

$place = $placeService->create([
    'category_id' => $categoryId,
    'name' => 'DAO 100% Place',
    'address' => 'Sarajevo',
    'latitude' => 43.8563,
    'longitude' => 18.4131,
], $userId);
$placeId = (int) $place['id'];
$placeSummary = $placeService->getById($placeId);
assertTrue(
    $placeSummary['category_name'] === $category['name']
        && $placeSummary['average_rating'] === null
        && $placeSummary['review_count'] === 0,
    'Place summary fields were not returned for a place without reviews.'
);
$plainPlace = $placeService->create([
    'category_id' => $categoryId,
    'name' => 'DAO Plain Place',
    'address' => 'Sarajevo',
], $userId);
$plainPlaceId = (int) $plainPlace['id'];
$favoriteService->add($userId, ['place_id' => $plainPlaceId]);
$literalWildcardResults = $placeService->getAll(['search' => '%']);
assertTrue(
    count($literalWildcardResults) === 1
        && (int) $literalWildcardResults[0]['id'] === $placeId,
    'Place search did not escape the SQL LIKE wildcard.'
);
assertTrue(
    count($placeService->getAll(['category_id' => (string) $categoryId])) === 2,
    'Place category filter failed.'
);
$placeService->delete($plainPlaceId, $userId);
assertTrue(
    !$favorites->existsForUserAndPlace($userId, $plainPlaceId),
    'Deleting a place did not cascade to its favorites.'
);
$categoryDeletionRejected = false;
try {
    $categoryService->delete($categoryId, $userId);
} catch (\Sarajevo2B\Backend\Services\ApiException $exception) {
    $categoryDeletionRejected = $exception->getStatus() === 400;
}
assertTrue($categoryDeletionRejected, 'A category used by a place was deleted.');
$place = $placeService->update($placeId, ['phone' => '+387000000'], false, $userId);
assertTrue($place['phone'] === '+387000000', 'Place partial update failed.');
assertTrue(count($placeService->getAll()) === 1 && $placeService->getById($placeId)['id'] == $placeId, 'Place retrieval failed.');

$futureEventDate = date('Y-m-d', strtotime('+30 days'));
$event = $eventService->create([
    'place_id' => $placeId,
    'title' => 'DAO Test Event',
    'event_date' => $futureEventDate,
    'start_time' => '18:00',
    'end_time' => '19:00',
], $userId);
$eventId = (int) $event['id'];
assertTrue(
    $event['place_name'] === $place['name']
        && $event['place_address'] === $place['address'],
    'Event place details were not returned.'
);
assertTrue(
    count($eventService->getAll([
        'date_from' => $futureEventDate,
        'place_id' => (string) $placeId,
        'upcoming' => '1',
    ])) === 1,
    'Event date, place, or upcoming filter failed.'
);
$eventTimeOrderRejected = false;
try {
    $eventService->update($eventId, ['start_time' => '20:00', 'end_time' => '19:00'], false, $userId);
} catch (\Sarajevo2B\Backend\Services\ApiException $exception) {
    $eventTimeOrderRejected = $exception->getStatus() === 400;
}
assertTrue($eventTimeOrderRejected, 'An event ending before it starts was accepted.');
$partialEventTimeOrderRejected = false;
try {
    $eventService->update($eventId, ['start_time' => '20:00'], false, $userId);
} catch (\Sarajevo2B\Backend\Services\ApiException $exception) {
    $partialEventTimeOrderRejected = $exception->getStatus() === 400;
}
assertTrue($partialEventTimeOrderRejected, 'A partial event update violated the existing end_time.');
$missingEventPlaceRejected = false;
try {
    $eventService->update($eventId, ['place_id' => 99999], false, $userId);
} catch (\Sarajevo2B\Backend\Services\ApiException $exception) {
    $missingEventPlaceRejected = $exception->getStatus() === 400;
}
assertTrue($missingEventPlaceRejected, 'An event accepted a missing place reference.');
$event = $eventService->update($eventId, ['title' => 'Updated Test Event'], false, $userId);
assertTrue($event['title'] === 'Updated Test Event', 'Event partial update failed.');
assertTrue(count($eventService->getAll()) === 1 && $eventService->getById($eventId) !== [], 'Event retrieval failed.');
$event = $eventService->update($eventId, ['place_id' => null], false, $userId);
assertTrue($event['place_id'] === null, 'Nullable event place reference was not accepted.');

$review = $reviewService->create($userId, ['place_id' => $placeId, 'rating' => 5, 'comment' => 'Good']);
$reviewId = (int) $review['id'];
assertTrue(
    $review['user_name'] === 'Updated Test User'
        && $review['place_name'] === $place['name'],
    'Review names were not returned.'
);
$duplicateReviewRejected = false;
try {
    $reviewService->create($userId, ['place_id' => $placeId, 'rating' => 3]);
} catch (\Sarajevo2B\Backend\Services\ApiException $exception) {
    $duplicateReviewRejected = $exception->getStatus() === 400;
}
assertTrue($duplicateReviewRejected, 'A user was allowed to review the same place twice.');
$missingReviewPlaceRejected = false;
try {
    $reviewService->create($userId, ['place_id' => 99999, 'rating' => 3]);
} catch (\Sarajevo2B\Backend\Services\ApiException $exception) {
    $missingReviewPlaceRejected = $exception->getStatus() === 400;
}
assertTrue($missingReviewPlaceRejected, 'A review accepted a missing place reference.');
$review = $reviewService->update($reviewId, ['rating' => 4], $userId);
assertTrue((int) $review['rating'] === 4, 'Review partial update failed.');
assertTrue(count($reviewService->getAll()) === 1 && $reviewService->getById($reviewId) !== [], 'Review retrieval failed.');
assertTrue(
    count($reviewService->getAll([
        'place_id' => (string) $placeId,
        'user_id' => (string) $userId,
    ])) === 1,
    'Review place/user filters failed.'
);
assertTrue(
    $placeService->getById($placeId)['average_rating'] === 4.0
        && $placeService->getById($placeId)['review_count'] === 1,
    'Place review aggregates were not updated.'
);

$favorite = $favoriteService->add($userId, ['place_id' => $placeId]);
assertTrue(
    $favorite['created']
        && (int) $favorite['favorite']['id'] === $placeId
        && (int) $favorite['favorite']['place_id'] === $placeId
        && $favorite['favorite']['name'] === $place['name']
        && $favorite['favorite']['category_name'] === $category['name']
        && $favorite['favorite']['average_rating'] === 4.0
        && $favorite['favorite']['review_count'] === 1,
    'Favorite creation did not return joined place data.'
);
$duplicateFavorite = $favoriteService->add($userId, ['place_id' => $placeId]);
assertTrue(
    !$duplicateFavorite['created']
        && count($favoriteService->getForUser($userId)) === 1,
    'Adding an existing favorite did not return the existing record.'
);
$missingFavoritePlaceRejected = false;
try {
    $favoriteService->add($userId, ['place_id' => 99999]);
} catch (\Sarajevo2B\Backend\Services\ApiException $exception) {
    $missingFavoritePlaceRejected = $exception->getStatus() === 400;
}
assertTrue($missingFavoritePlaceRejected, 'A favorite was allowed for a missing place.');
$favoriteService->remove($userId, $placeId);
$missingFavoriteRejected = false;
try {
    $favoriteService->remove($userId, $placeId);
} catch (\Sarajevo2B\Backend\Services\ApiException $exception) {
    $missingFavoriteRejected = $exception->getStatus() === 404;
}
assertTrue($missingFavoriteRejected, 'Removing a non-favorite did not return 404.');
$favoriteService->add($userId, ['place_id' => $placeId]);
$favoriteCascadeUser = $userService->register([
    'name' => 'Favorite Cascade User',
    'email' => 'favorite-cascade-' . bin2hex(random_bytes(6)) . '@example.test',
    'password' => 'CascadePassword123',
]);
$favoriteCascadeUserId = (int) $favoriteCascadeUser['id'];
$favoriteService->add($favoriteCascadeUserId, ['place_id' => $placeId]);
$userService->delete($favoriteCascadeUserId, $userId);
assertTrue(
    !$favorites->existsForUserAndPlace($favoriteCascadeUserId, $placeId),
    'Deleting a user did not cascade to their favorites.'
);

$invalidRatingRejected = false;
try {
    $reviewService->update($reviewId, ['rating' => 6], $userId);
} catch (\Sarajevo2B\Backend\Services\ApiException $exception) {
    $invalidRatingRejected = $exception->getStatus() === 400;
}
assertTrue($invalidRatingRejected, 'Out-of-range review rating was accepted.');

$adminStats = (new AdminStatsService(new AdminStatsDAO($pdo)))->getStats();
assertTrue(
    $adminStats['counts'] === [
        'users' => 1,
        'places' => 1,
        'categories' => 1,
        'events' => 1,
        'reviews' => 1,
    ]
        && count($adminStats['recent_reviews']) === 1
        && $adminStats['recent_reviews'][0]['user_name'] === 'Updated Test User',
    'Admin overview counts or recent reviews were incorrect.'
);

$foreignKeyRejected = false;
try {
    $placeService->create(
        ['category_id' => 99999, 'name' => 'Invalid FK', 'address' => 'Sarajevo'],
        $userId
    );
} catch (PDOException $exception) {
    $foreignKeyRejected = true;
}
assertTrue($foreignKeyRejected, 'Invalid category foreign key was accepted.');

$invalidColumnRejected = false;
try {
    $categories->create(['name' => 'Unexpected', 'created_at' => 'injected']);
} catch (InvalidArgumentException $exception) {
    $invalidColumnRejected = true;
}
assertTrue($invalidColumnRejected, 'A non-permitted DAO column was accepted.');

foreach ([
    [$reviews, $reviewId],
    [$events, $eventId],
    [$places, $placeId],
    [$categories, $categoryId],
    [$users, $userId],
] as [$dao, $recordId]) {
    assertTrue($dao->delete($recordId), 'DAO delete failed.');
    assertTrue($dao->getById($recordId) === null, 'Deleted record is still present.');
}

$exampleConfig = require __DIR__ . '/../config/config.example.php';
$localConfigPath = __DIR__ . '/../config/config.php';
$localConfig = is_file($localConfigPath)
    ? require $localConfigPath
    : $exampleConfig;
assertTrue(
    isset($exampleConfig['database']['name'], $exampleConfig['jwt']['secret'])
        && isset($localConfig['database']['name'], $localConfig['jwt']['secret'])
        && isset($exampleConfig['logging']['directory'], $localConfig['logging']['directory']),
    'Database configuration did not load expected values.'
);

@unlink($logDirectory . DIRECTORY_SEPARATOR . 'info.log');
@unlink($logDirectory . DIRECTORY_SEPARATOR . 'error.log');
@rmdir($logDirectory);

echo "DAO tests passed for users, categories, places, events, reviews, and favorites.\n";
