<?php

use Firebase\JWT\JWT;

require_once __DIR__ . '/../vendor/autoload.php';

$baseUrl = rtrim(
    getenv('SARAJEVO2B_API_BASE_URL') ?: 'http://127.0.0.1:8000/api',
    '/'
);
$configPath = __DIR__ . '/../config/config.php';
$runtimeConfig = is_file($configPath)
    ? require $configPath
    : require __DIR__ . '/../config/config.example.php';
$logDirectory = (string) ($runtimeConfig['logging']['directory'] ?? (__DIR__ . '/../logs'));
$infoLogPath = rtrim($logDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'info.log';
$errorLogPath = rtrim($logDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'error.log';
$infoLogStart = is_file($infoLogPath) ? (int) filesize($infoLogPath) : 0;
$errorLogStart = is_file($errorLogPath) ? (int) filesize($errorLogPath) : 0;
$failures = 0;
$records = [
    'categories' => [],
    'places' => [],
    'events' => [],
    'reviews' => [],
    'users' => [],
];
$runId = bin2hex(random_bytes(5));

function apiRequest(
    string $baseUrl,
    string $method,
    string $path,
    ?string $body = null,
    ?string $token = null,
    ?string $contentType = 'application/json',
    ?string $origin = null,
    array $additionalHeaders = []
): array {
    $headers = ['Accept: application/json'];
    if ($token !== null && $token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    if ($contentType !== null) {
        $headers[] = 'Content-Type: ' . $contentType;
    }
    if ($origin !== null) {
        $headers[] = 'Origin: ' . $origin;
    }
    $headers = array_merge($headers, $additionalHeaders);

    $handle = curl_init($baseUrl . $path);
    $responseHeaders = [];
    curl_setopt_array($handle, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
            $separator = strpos($line, ':');
            if ($separator !== false) {
                $name = strtolower(trim(substr($line, 0, $separator)));
                $responseHeaders[$name][] = trim(substr($line, $separator + 1));
            }
            return strlen($line);
        },
    ]);
    if ($body !== null) {
        curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
    }
    $responseBody = curl_exec($handle);
    $error = $responseBody === false ? curl_error($handle) : '';
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);

    return [
        'status' => $status,
        'body' => $responseBody === false ? '' : $responseBody,
        'json' => $responseBody === false ? null : json_decode($responseBody, true),
        'error' => $error,
        'headers' => $responseHeaders,
    ];
}

function reportCase(
    string $name,
    array $response,
    int $expectedStatus,
    ?string $expectedMessage = null
): bool {
    global $failures;

    $expectedShape = $expectedStatus >= 400 ? 'error' : 'data';
    $passed = $response['status'] === $expectedStatus
        && is_array($response['json'])
        && array_key_exists($expectedShape, $response['json']);
    if ($expectedMessage !== null && $passed) {
        $passed = $expectedShape === 'error'
            ? ($response['json']['error'] ?? null) === $expectedMessage
            : ($response['json']['data']['message'] ?? null) === $expectedMessage;
    }

    if ($passed) {
        echo "[PASS] {$name}\n";
        return true;
    }

    ++$failures;
    $detail = $response['error'] !== ''
        ? $response['error']
        : 'HTTP ' . $response['status'] . ' response did not match the expected shape.';
    echo "[FAIL] {$name} (expected HTTP {$expectedStatus}; {$detail})\n";
    return false;
}

function reportCondition(string $name, bool $passed): void
{
    global $failures;

    if ($passed) {
        echo "[PASS] {$name}\n";
        return;
    }

    ++$failures;
    echo "[FAIL] {$name}\n";
}

function hasExpectedCorsHeaders(array $response, string $origin): bool
{
    $headers = $response['headers'] ?? [];
    return ($headers['access-control-allow-origin'][0] ?? null) === $origin
        && in_array('Origin', $headers['vary'] ?? [], true)
        && ($headers['access-control-allow-headers'][0] ?? null) === 'Content-Type, Authorization'
        && ($headers['access-control-allow-methods'][0] ?? null) === 'GET, POST, PUT, PATCH, DELETE, OPTIONS'
        && ($headers['access-control-max-age'][0] ?? null) === '600';
}

function callCase(
    string $baseUrl,
    string $name,
    string $method,
    string $path,
    int $expectedStatus,
    ?string $token = null,
    ?string $body = null,
    ?string $contentType = 'application/json',
    ?string $expectedMessage = null
): array {
    $response = apiRequest($baseUrl, $method, $path, $body, $token, $contentType);
    reportCase($name, $response, $expectedStatus, $expectedMessage);
    return $response;
}

function jsonBody(array $data): string
{
    return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function base64UrlEncode(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function reportUnauthorizedTokenCase(
    string $name,
    array $response,
    string $expectedError
): void {
    reportCase($name, $response, 401);
    reportCondition(
        $name . ' uses the standard JSON 401 body',
        $response['status'] === 401
            && ($response['json'] ?? null) === ['error' => $expectedError]
    );
}

function logContentsAfter(string $path, int $offset): string
{
    if (!is_file($path)) {
        return '';
    }

    $contents = file_get_contents($path);
    return is_string($contents) ? substr($contents, $offset) : '';
}

function trackRecord(array &$records, string $entity, array $response): ?int
{
    $id = $response['json']['data']['id'] ?? null;
    if (is_numeric($id) && (int) $id > 0) {
        $records[$entity][] = (int) $id;
        return (int) $id;
    }

    return null;
}

function removeTrackedRecord(array &$records, string $entity, int $id): void
{
    $records[$entity] = array_values(array_filter(
        $records[$entity],
        static function (int $trackedId) use ($id): bool {
            return $trackedId !== $id;
        }
    ));
}

function deleteTrackedRecord(
    string $baseUrl,
    array &$records,
    string $entity,
    int $id,
    string $message,
    string $token,
    string $caseName
): bool {
    $response = callCase(
        $baseUrl,
        $caseName,
        'DELETE',
        '/' . $entity . '/' . $id,
        200,
        $token,
        null,
        'application/json',
        $message
    );
    if ($response['status'] === 200) {
        removeTrackedRecord($records, $entity, $id);
        return true;
    }

    return false;
}

function testInvalidIds(
    string $baseUrl,
    string $entity,
    ?string $token = null
): void {
    foreach (['abc', '0'] as $invalidId) {
        callCase(
            $baseUrl,
            ucfirst($entity) . " invalid ID {$invalidId}",
            'GET',
            '/' . $entity . '/' . $invalidId,
            400,
            $token
        );
    }
}

function testMissingRecord(
    string $baseUrl,
    string $entity,
    ?string $token = null
): void {
    callCase(
        $baseUrl,
        ucfirst($entity) . ' nonexistent ID',
        'GET',
        '/' . $entity . '/2147483000',
        404,
        $token
    );
}

callCase($baseUrl, 'Health endpoint', 'GET', '/health', 200);
callCase($baseUrl, 'Weather requires both coordinates', 'GET', '/external/weather?lat=43.8563', 400);
callCase($baseUrl, 'Unknown endpoint returns JSON 404', 'GET', '/does-not-exist', 404);
callCase(
    $baseUrl,
    'Unsupported method returns JSON error',
    'DELETE',
    '/health',
    400
);

$allowedOrigin = 'http://localhost:5500';
$disallowedOrigin = 'https://not-allowed.example';
$allowedOriginNotFound = apiRequest(
    $baseUrl,
    'GET',
    '/does-not-exist',
    null,
    null,
    null,
    $allowedOrigin
);
reportCase('Allowed-origin 404 status', $allowedOriginNotFound, 404);
reportCondition(
    'Allowed origin receives CORS headers on 404',
    hasExpectedCorsHeaders($allowedOriginNotFound, $allowedOrigin)
);

$allowedOriginBadRequest = apiRequest(
    $baseUrl,
    'GET',
    '/external/weather?lat=43.8563',
    null,
    null,
    null,
    $allowedOrigin
);
reportCase('Allowed-origin validation status', $allowedOriginBadRequest, 400);
reportCondition(
    'Allowed origin receives CORS headers on 400',
    hasExpectedCorsHeaders($allowedOriginBadRequest, $allowedOrigin)
);

$allowedOriginUnauthorized = apiRequest(
    $baseUrl,
    'GET',
    '/me',
    null,
    null,
    null,
    $allowedOrigin
);
reportCase('Protected route without token returns 401', $allowedOriginUnauthorized, 401);
reportCondition(
    'Allowed origin receives CORS headers on 401',
    hasExpectedCorsHeaders($allowedOriginUnauthorized, $allowedOrigin)
);

$disallowedOriginResponse = apiRequest(
    $baseUrl,
    'GET',
    '/health',
    null,
    null,
    null,
    $disallowedOrigin
);
reportCase('Disallowed-origin request still works', $disallowedOriginResponse, 200);
$corsHeaders = [
    'access-control-allow-origin',
    'vary',
    'access-control-allow-headers',
    'access-control-allow-methods',
    'access-control-max-age',
];
reportCondition(
    'Disallowed origin receives no CORS headers',
    count(array_intersect($corsHeaders, array_keys($disallowedOriginResponse['headers'] ?? []))) === 0
);

$preflight = apiRequest(
    $baseUrl,
    'OPTIONS',
    '/external/weather',
    null,
    null,
    null,
    $allowedOrigin,
    [
        'Access-Control-Request-Method: GET',
        'Access-Control-Request-Headers: content-type,authorization',
    ]
);
reportCondition(
    'Weather preflight succeeds with CORS headers and empty body',
    $preflight['status'] >= 200
        && $preflight['status'] < 300
        && $preflight['body'] === ''
        && hasExpectedCorsHeaders($preflight, $allowedOrigin)
);

$adminLogin = callCase(
    $baseUrl,
    'Admin login',
    'POST',
    '/auth/login',
    200,
    null,
    jsonBody(['email' => 'admin@sarajevo2b.com', 'password' => 'Admin123!'])
);
$adminToken = is_array($adminLogin['json']['data'] ?? null)
    ? (string) ($adminLogin['json']['data']['token'] ?? '')
    : '';
$adminId = (int) ($adminLogin['json']['data']['user']['id'] ?? 0);

callCase(
    $baseUrl,
    'Seed regular-user login',
    'POST',
    '/auth/login',
    200,
    null,
    jsonBody(['email' => 'user@sarajevo2b.com', 'password' => 'User123!'])
);

$smokeEmail = 'smoke-' . $runId . '@example.test';
$roleRegistration = callCase(
    $baseUrl,
    'Registration rejects a supplied role',
    'POST',
    '/auth/register',
    400,
    null,
    jsonBody([
        'name' => 'Smoke Admin Attempt',
        'email' => 'role-' . $smokeEmail,
        'password' => 'SmokeUser123!',
        'role' => 'admin',
    ])
);
trackRecord($records, 'users', $roleRegistration);
$shortPasswordRegistration = callCase(
    $baseUrl,
    'Registration rejects passwords shorter than 8 characters',
    'POST',
    '/auth/register',
    400,
    null,
    jsonBody([
        'name' => 'Short Password',
        'email' => 'short-' . $smokeEmail,
        'password' => '1234567',
    ])
);
trackRecord($records, 'users', $shortPasswordRegistration);

$registeredUser = callCase(
    $baseUrl,
    'Register a regular user',
    'POST',
    '/auth/register',
    201,
    null,
    jsonBody(['name' => 'Smoke User', 'email' => strtoupper($smokeEmail), 'password' => 'SmokeUser123!'])
);
$registeredUserId = trackRecord($records, 'users', $registeredUser);
$registeredUserData = is_array($registeredUser['json']['data'] ?? null)
    ? $registeredUser['json']['data']
    : [];
reportCondition(
    'Registration returns a lowercase-email regular user without password_hash',
    ($registeredUserData['email'] ?? null) === $smokeEmail
        && ($registeredUserData['role'] ?? null) === 'user'
        && !array_key_exists('password_hash', $registeredUserData)
);
$userLogin = callCase(
    $baseUrl,
    'Login succeeds with case-normalized email',
    'POST',
    '/auth/login',
    200,
    null,
    jsonBody(['email' => strtoupper($smokeEmail), 'password' => 'SmokeUser123!'])
);
$userLoginData = is_array($userLogin['json']['data'] ?? null)
    ? $userLogin['json']['data']
    : [];
$publicUser = is_array($userLoginData['user'] ?? null) ? $userLoginData['user'] : [];
$userToken = (string) ($userLoginData['token'] ?? '');
callCase($baseUrl, 'Favorites list requires authentication', 'GET', '/me/favorites', 401);
$initialFavorites = callCase(
    $baseUrl,
    'Authenticated user can list favorites',
    'GET',
    '/me/favorites',
    200,
    $userToken
);
reportCondition(
    'New user favorites list is empty',
    ($initialFavorites['json']['data'] ?? null) === []
);
$tokenParts = explode('.', $userToken);
$tokenClaims = null;
if (count($tokenParts) === 3) {
    $payload = $tokenParts[1] . str_repeat('=', (4 - strlen($tokenParts[1]) % 4) % 4);
    $decodedPayload = base64_decode(strtr($payload, '-_', '+/'), true);
    $tokenClaims = $decodedPayload === false ? null : json_decode($decodedPayload, true);
}
reportCondition(
    'Login returns expiry and public user fields',
    $userToken !== ''
        && is_int($userLoginData['expires_in'] ?? null)
        && $userLoginData['expires_in'] > 0
        && (int) ($publicUser['id'] ?? 0) > 0
        && ($publicUser['name'] ?? null) === 'Smoke User'
        && ($publicUser['email'] ?? null) === $smokeEmail
        && ($publicUser['role'] ?? null) === 'user'
        && !array_key_exists('password_hash', $publicUser)
);
reportCondition(
    'JWT contains issuer, issued-at, expiry, and subject claims',
    is_array($tokenClaims)
        && ($tokenClaims['iss'] ?? null) === 'sarajevo2b'
        && is_int($tokenClaims['iat'] ?? null)
        && is_int($tokenClaims['exp'] ?? null)
        && (string) ($tokenClaims['sub'] ?? '') === (string) ($publicUser['id'] ?? '')
);
$allowedOriginForbidden = apiRequest(
    $baseUrl,
    'GET',
    '/users',
    null,
    $userToken,
    null,
    $allowedOrigin
);
reportCase('Allowed-origin forbidden status', $allowedOriginForbidden, 403);
reportCondition(
    'Allowed origin receives CORS headers on 403 from middleware',
    hasExpectedCorsHeaders($allowedOriginForbidden, $allowedOrigin)
);
$wrongPasswordLogin = callCase(
    $baseUrl,
    'Wrong password returns 401',
    'POST',
    '/auth/login',
    401,
    null,
    jsonBody(['email' => $smokeEmail, 'password' => 'WrongPassword123!'])
);
$wrongEmailLogin = callCase(
    $baseUrl,
    'Unknown email returns 401',
    'POST',
    '/auth/login',
    401,
    null,
    jsonBody(['email' => 'missing-' . $smokeEmail, 'password' => 'SmokeUser123!'])
);
reportCondition(
    'Wrong email and password share the same generic login error',
    ($wrongPasswordLogin['json']['error'] ?? null) === 'Email or password is incorrect.'
        && ($wrongEmailLogin['json']['error'] ?? null) === ($wrongPasswordLogin['json']['error'] ?? null)
);
callCase(
    $baseUrl,
    'Protected route rejects an invalid token with 401',
    'GET',
    '/me',
    401,
    'not-a-valid-token'
);
$invalidTokenResponse = apiRequest($baseUrl, 'GET', '/me', null, 'not-a-valid-token');
reportCondition(
    'Missing and invalid authentication use the same JSON error',
    ($allowedOriginUnauthorized['json']['error'] ?? null)
        === ($invalidTokenResponse['json']['error'] ?? null)
        && $invalidTokenResponse['status'] === 401
);
$standardUnauthorizedError = (string) ($invalidTokenResponse['json']['error'] ?? '');
$jwtInfoLogStart = is_file($infoLogPath) ? (int) filesize($infoLogPath) : 0;
$jwtTestTokens = [];
$validClaims = is_array($tokenClaims) ? $tokenClaims : [
    'iss' => 'sarajevo2b',
    'iat' => time(),
    'exp' => time() + 300,
    'sub' => (string) $registeredUserId,
];

if (count($tokenParts) === 3 && $userToken !== '') {
    $tamperedClaims = $validClaims;
    $tamperedClaims['sub'] = (string) ((int) ($validClaims['sub'] ?? 0) + 1);
    $tamperedToken = $tokenParts[0] . '.'
        . base64UrlEncode((string) json_encode($tamperedClaims, JSON_UNESCAPED_SLASHES))
        . '.' . $tokenParts[2];
    $jwtTestTokens[] = $tamperedToken;
    reportUnauthorizedTokenCase(
        'Modified JWT payload with original signature returns 401',
        apiRequest($baseUrl, 'GET', '/me', null, $tamperedToken),
        $standardUnauthorizedError
    );
}

$jwtSecret = getenv('SARAJEVO2B_JWT_SECRET');
$differentSecret = bin2hex(random_bytes(32));
while (is_string($jwtSecret) && $jwtSecret !== '' && hash_equals($jwtSecret, $differentSecret)) {
    $differentSecret = bin2hex(random_bytes(32));
}
$differentSecretToken = JWT::encode($validClaims, $differentSecret, 'HS256');
$jwtTestTokens[] = $differentSecretToken;
reportUnauthorizedTokenCase(
    'JWT signed with a different secret returns 401',
    apiRequest($baseUrl, 'GET', '/me', null, $differentSecretToken),
    $standardUnauthorizedError
);

$noneHeader = base64UrlEncode((string) json_encode(['typ' => 'JWT', 'alg' => 'none']));
$nonePayload = base64UrlEncode((string) json_encode($validClaims, JSON_UNESCAPED_SLASHES));
$noneToken = $noneHeader . '.' . $nonePayload . '.';
$jwtTestTokens[] = $noneToken;
reportUnauthorizedTokenCase(
    'JWT using alg none returns 401',
    apiRequest($baseUrl, 'GET', '/me', null, $noneToken),
    $standardUnauthorizedError
);

if (is_string($jwtSecret) && strlen($jwtSecret) >= 32) {
    $expiredClaims = [
        'iss' => 'sarajevo2b',
        'iat' => time() - 120,
        'exp' => time() - 60,
        'sub' => (string) $registeredUserId,
    ];
    $expiredToken = JWT::encode($expiredClaims, $jwtSecret, 'HS256');
    $jwtTestTokens[] = $expiredToken;
    reportUnauthorizedTokenCase(
        'Expired JWT returns 401',
        apiRequest($baseUrl, 'GET', '/me', null, $expiredToken),
        $standardUnauthorizedError
    );
} else {
    echo "[SKIP] Expired JWT test requires SARAJEVO2B_JWT_SECRET in the test process.\n";
}

$jwtInfoLog = logContentsAfter($infoLogPath, $jwtInfoLogStart);
preg_match_all(
    '/"method":"GET","path":"\/api\/me","status":401,"user":"guest"/',
    $jwtInfoLog,
    $jwtRejectionEntries
);
reportCondition(
    'JWT rejection requests appear as guest 401 entries in info.log',
    count($jwtRejectionEntries[0]) >= count($jwtTestTokens)
);
reportCondition(
    'JWT token strings do not appear in error.log',
    ($errorLogAfterJwtTests = logContentsAfter($errorLogPath, $errorLogStart)) === ''
        || !array_filter($jwtTestTokens, static function (string $token) use ($errorLogAfterJwtTests): bool {
            return strpos($errorLogAfterJwtTests, $token) !== false;
        })
);
callCase(
    $baseUrl,
    'Duplicate email returns 400',
    'POST',
    '/auth/register',
    400,
    null,
    jsonBody(['name' => 'Duplicate', 'email' => $smokeEmail, 'password' => 'SmokeUser123!']),
    'application/json',
    'Email is already registered.'
);
callCase($baseUrl, 'GET /me', 'GET', '/me', 200, $userToken);
callCase(
    $baseUrl,
    'PATCH /me',
    'PATCH',
    '/me',
    200,
    $userToken,
    jsonBody(['name' => 'Smoke User Updated'])
);
callCase(
    $baseUrl,
    'User cannot escalate role through PATCH /me',
    'PATCH',
    '/me',
    400,
    $userToken,
    jsonBody(['role' => 'admin'])
);
$afterRoleEscalation = apiRequest($baseUrl, 'GET', '/me', null, $userToken);
reportCondition(
    'Role escalation attempt leaves the user role unchanged',
    $afterRoleEscalation['status'] === 200
        && ($afterRoleEscalation['json']['data']['role'] ?? null) === 'user'
);

$categoryPayload = [
    'name' => 'Smoke Category ' . $runId,
    'description' => 'Temporary API smoke-test category',
];
$categoryCreate = callCase(
    $baseUrl,
    'Categories create returns 201',
    'POST',
    '/categories',
    201,
    $adminToken,
    jsonBody($categoryPayload)
);
$categoryId = trackRecord($records, 'categories', $categoryCreate);
$categoryUpdate = $categoryCreate;

callCase($baseUrl, 'Categories list returns 200', 'GET', '/categories', 200);
if ($categoryId !== null) {
    callCase($baseUrl, 'Categories get one returns 200', 'GET', '/categories/' . $categoryId, 200);
}
testInvalidIds($baseUrl, 'categories');
testMissingRecord($baseUrl, 'categories');
callCase(
    $baseUrl,
    'Categories missing token returns 401',
    'POST',
    '/categories',
    401,
    null,
    jsonBody($categoryPayload)
);
callCase(
    $baseUrl,
    'Categories regular user returns 403',
    'POST',
    '/categories',
    403,
    $userToken,
    jsonBody($categoryPayload)
);
callCase(
    $baseUrl,
    'Categories invalid JSON returns 400',
    'POST',
    '/categories',
    400,
    $adminToken,
    '{'
);
callCase(
    $baseUrl,
    'Categories missing required field returns 400',
    'POST',
    '/categories',
    400,
    $adminToken,
    '{}'
);
callCase(
    $baseUrl,
    'Categories invalid field value returns 400',
    'POST',
    '/categories',
    400,
    $adminToken,
    jsonBody(['name' => 12])
);
callCase(
    $baseUrl,
    'Invalid Content-Type returns 400',
    'POST',
    '/categories',
    400,
    $adminToken,
    '{}',
    'text/plain'
);
callCase(
    $baseUrl,
    'Empty POST body returns 400',
    'POST',
    '/categories',
    400,
    $adminToken,
    ''
);
if ($categoryId !== null) {
    callCase(
        $baseUrl,
        'Empty PUT body returns 400',
        'PUT',
        '/categories/' . $categoryId,
        400,
        $adminToken,
        ''
    );
    callCase(
        $baseUrl,
        'Categories missing PUT fields returns 400',
        'PUT',
        '/categories/' . $categoryId,
        400,
        $adminToken,
        '{}'
    );
    callCase(
        $baseUrl,
        'Categories regular user cannot PUT',
        'PUT',
        '/categories/' . $categoryId,
        403,
        $userToken,
        jsonBody([
            'name' => 'Unauthorized category edit',
            'description' => 'Unauthorized category edit attempt',
        ])
    );
    $categoryUpdate = callCase(
        $baseUrl,
        'Categories update returns 200',
        'PUT',
        '/categories/' . $categoryId,
        200,
        $adminToken,
        jsonBody([
            'name' => 'Smoke Category Updated ' . $runId,
            'description' => 'Updated temporary category',
        ])
    );
    callCase(
        $baseUrl,
        'Categories regular user cannot DELETE',
        'DELETE',
        '/categories/' . $categoryId,
        403,
        $userToken
    );
}

$placePayload = [
    'category_id' => $categoryId,
    'name' => 'Smoke% Place ' . $runId,
    'address' => 'Sarajevo',
    'description' => 'Temporary API smoke-test place',
    'latitude' => 43.8563,
    'longitude' => 18.4131,
];
$placeCreate = callCase(
    $baseUrl,
    'Places create returns 201',
    'POST',
    '/places',
    201,
    $adminToken,
    jsonBody($placePayload)
);
$placeId = trackRecord($records, 'places', $placeCreate);
$updatedPlaceName = 'Smoke Place Updated ' . $runId;
if ($placeId !== null) {
    callCase(
        $baseUrl,
        'Favorites add requires authentication',
        'POST',
        '/me/favorites',
        401,
        null,
        jsonBody(['place_id' => $placeId])
    );
    callCase(
        $baseUrl,
        'Adding a nonexistent favorite place returns 400',
        'POST',
        '/me/favorites',
        400,
        $userToken,
        jsonBody(['place_id' => 2147483000]),
        'application/json',
        'The place does not exist.'
    );
    callCase(
        $baseUrl,
        'Favorites reject a supplied user ID',
        'POST',
        '/me/favorites',
        400,
        $userToken,
        jsonBody(['place_id' => $placeId, 'user_id' => $registeredUserId])
    );
    $favoriteAdd = callCase(
        $baseUrl,
        'Favorite add returns 201',
        'POST',
        '/me/favorites',
        201,
        $userToken,
        jsonBody(['place_id' => $placeId])
    );
    $favoriteData = $favoriteAdd['json']['data'] ?? [];
    reportCondition(
        'Favorite response includes joined place data',
        (int) ($favoriteData['id'] ?? 0) === $placeId
            && (int) ($favoriteData['place_id'] ?? 0) === $placeId
            && ($favoriteData['name'] ?? null) === $placePayload['name']
            && ($favoriteData['address'] ?? null) === $placePayload['address']
            && ($favoriteData['category_name'] ?? null) === ($categoryUpdate['json']['data']['name'] ?? null)
            && array_key_exists('average_rating', $favoriteData)
            && ($favoriteData['average_rating'] ?? null) === null
            && ($favoriteData['review_count'] ?? null) === 0
    );
    $duplicateFavorite = callCase(
        $baseUrl,
        'Duplicate favorite add returns existing record with 200',
        'POST',
        '/me/favorites',
        200,
        $userToken,
        jsonBody(['place_id' => $placeId])
    );
    reportCondition(
        'Duplicate favorite returns the existing place',
        (int) ($duplicateFavorite['json']['data']['place_id'] ?? 0) === $placeId
    );
    $favoriteList = callCase($baseUrl, 'Favorites list returns 200', 'GET', '/me/favorites', 200, $userToken);
    reportCondition(
        'Favorites list contains the saved place once',
        count($favoriteList['json']['data'] ?? []) === 1
            && (int) ($favoriteList['json']['data'][0]['place_id'] ?? 0) === $placeId
    );
    callCase(
        $baseUrl,
        'Favorite removal requires authentication',
        'DELETE',
        '/me/favorites/' . $placeId,
        401
    );
    callCase(
        $baseUrl,
        'Favorite remove returns 200',
        'DELETE',
        '/me/favorites/' . $placeId,
        200,
        $userToken,
        null,
        'application/json',
        'Favorite deleted successfully.'
    );
    callCase(
        $baseUrl,
        'Removing a non-favorite returns 404',
        'DELETE',
        '/me/favorites/' . $placeId,
        404,
        $userToken,
        null,
        'application/json',
        'Favorite not found.'
    );
    callCase(
        $baseUrl,
        'Favorite re-add returns 201 for cascade check',
        'POST',
        '/me/favorites',
        201,
        $userToken,
        jsonBody(['place_id' => $placeId])
    );
}
$placesList = apiRequest($baseUrl, 'GET', '/places');
reportCase('Places list returns 200', $placesList, 200);
$createdPlaceSummary = null;
foreach (($placesList['json']['data'] ?? []) as $listedPlace) {
    if ((int) ($listedPlace['id'] ?? 0) === $placeId) {
        $createdPlaceSummary = $listedPlace;
        break;
    }
}
reportCondition(
    'Place list includes category and empty-review summary',
    is_array($createdPlaceSummary)
        && ($createdPlaceSummary['category_name'] ?? null) === ($categoryUpdate['json']['data']['name'] ?? null)
        && array_key_exists('average_rating', $createdPlaceSummary)
        && $createdPlaceSummary['average_rating'] === null
        && ($createdPlaceSummary['review_count'] ?? null) === 0
);
if ($placeId !== null && $categoryId !== null) {
    $placesByCategory = apiRequest($baseUrl, 'GET', '/places?category_id=' . $categoryId);
    reportCase('Places category filter returns 200', $placesByCategory, 200);
    $placeSearch = apiRequest($baseUrl, 'GET', '/places?search=%25');
    reportCase('Places escaped wildcard search returns 200', $placeSearch, 200);
    reportCondition(
        'Place filters select the matching record and escape LIKE wildcards',
        count($placesByCategory['json']['data'] ?? []) === 1
            && (int) ($placesByCategory['json']['data'][0]['id'] ?? 0) === $placeId
            && count($placeSearch['json']['data'] ?? []) === 1
            && (int) ($placeSearch['json']['data'][0]['id'] ?? 0) === $placeId
    );
}
if ($placeId !== null) {
    $placeDetails = callCase($baseUrl, 'Places get one returns 200', 'GET', '/places/' . $placeId, 200);
    reportCondition(
        'Place detail includes joined summary fields',
        ($placeDetails['json']['data']['category_name'] ?? null) === ($categoryUpdate['json']['data']['name'] ?? null)
            && array_key_exists('average_rating', $placeDetails['json']['data'] ?? [])
            && ($placeDetails['json']['data']['review_count'] ?? null) === 0
    );
    callCase(
        $baseUrl,
        'Places regular user cannot PUT',
        'PUT',
        '/places/' . $placeId,
        403,
        $userToken,
        jsonBody($placePayload)
    );
    callCase(
        $baseUrl,
        'Places regular user cannot DELETE',
        'DELETE',
        '/places/' . $placeId,
        403,
        $userToken
    );
}
testInvalidIds($baseUrl, 'places');
testMissingRecord($baseUrl, 'places');
callCase(
    $baseUrl,
    'Places missing token returns 401',
    'POST',
    '/places',
    401,
    null,
    jsonBody($placePayload)
);
callCase(
    $baseUrl,
    'Places regular user returns 403',
    'POST',
    '/places',
    403,
    $userToken,
    jsonBody($placePayload)
);
callCase(
    $baseUrl,
    'Places invalid JSON returns 400',
    'POST',
    '/places',
    400,
    $adminToken,
    '{'
);
callCase(
    $baseUrl,
    'Places missing required field returns 400',
    'POST',
    '/places',
    400,
    $adminToken,
    jsonBody(['name' => 'Missing place fields'])
);
callCase(
    $baseUrl,
    'Places invalid field value returns 400',
    'POST',
    '/places',
    400,
    $adminToken,
    jsonBody([
        'category_id' => 'invalid',
        'name' => 'Invalid place',
        'address' => 'Sarajevo',
    ])
);
if ($placeId !== null && $categoryId !== null) {
    callCase(
        $baseUrl,
        'Places update returns 200',
        'PUT',
        '/places/' . $placeId,
        200,
        $adminToken,
        jsonBody([
            'category_id' => $categoryId,
            'name' => $updatedPlaceName,
            'description' => 'Updated temporary place',
            'address' => 'Sarajevo',
            'latitude' => 43.8563,
            'longitude' => 18.4131,
            'phone' => null,
            'website' => null,
            'opening_hours' => null,
            'image_url' => null,
        ])
    );
}

$eventDate = date('Y-m-d', strtotime('+30 days'));
$eventPayload = [
    'place_id' => $placeId,
    'title' => 'Smoke Event ' . $runId,
    'description' => 'Temporary API smoke-test event',
    'event_date' => $eventDate,
    'start_time' => '18:00',
    'end_time' => '19:00',
];
$eventCreate = callCase(
    $baseUrl,
    'Events create returns 201',
    'POST',
    '/events',
    201,
    $adminToken,
    jsonBody($eventPayload)
);
$eventId = trackRecord($records, 'events', $eventCreate);
$eventsList = apiRequest($baseUrl, 'GET', '/events');
reportCase('Events list returns 200', $eventsList, 200);
$createdEventSummary = null;
foreach (($eventsList['json']['data'] ?? []) as $listedEvent) {
    if ((int) ($listedEvent['id'] ?? 0) === $eventId) {
        $createdEventSummary = $listedEvent;
        break;
    }
}
if ($eventId !== null) {
    $eventDetails = callCase($baseUrl, 'Events get one returns 200', 'GET', '/events/' . $eventId, 200);
    reportCondition(
        'Event list and detail include place name and address',
        is_array($createdEventSummary)
            && ($createdEventSummary['place_name'] ?? null) === $updatedPlaceName
            && ($createdEventSummary['place_address'] ?? null) === 'Sarajevo'
            && ($eventDetails['json']['data']['place_name'] ?? null) === $updatedPlaceName
            && ($eventDetails['json']['data']['place_address'] ?? null) === 'Sarajevo'
    );
    $filteredEvents = apiRequest(
        $baseUrl,
        'GET',
        '/events?date_from=' . rawurlencode($eventDate)
            . '&place_id=' . (int) $placeId
            . '&upcoming=1'
    );
    reportCase('Events date/place/upcoming filters return 200', $filteredEvents, 200);
    reportCondition(
        'Event filters return the matching future event',
        count($filteredEvents['json']['data'] ?? []) === 1
            && (int) ($filteredEvents['json']['data'][0]['id'] ?? 0) === $eventId
    );
    callCase(
        $baseUrl,
        'Events regular user cannot PUT',
        'PUT',
        '/events/' . $eventId,
        403,
        $userToken,
        jsonBody($eventPayload)
    );
    callCase(
        $baseUrl,
        'Events regular user cannot DELETE',
        'DELETE',
        '/events/' . $eventId,
        403,
        $userToken
    );
}
testInvalidIds($baseUrl, 'events');
testMissingRecord($baseUrl, 'events');
callCase(
    $baseUrl,
    'Events missing token returns 401',
    'POST',
    '/events',
    401,
    null,
    jsonBody($eventPayload)
);
callCase(
    $baseUrl,
    'Events regular user returns 403',
    'POST',
    '/events',
    403,
    $userToken,
    jsonBody($eventPayload)
);
callCase(
    $baseUrl,
    'Events invalid JSON returns 400',
    'POST',
    '/events',
    400,
    $adminToken,
    '{'
);
callCase(
    $baseUrl,
    'Events missing required field returns 400',
    'POST',
    '/events',
    400,
    $adminToken,
    jsonBody(['title' => 'Missing event date'])
);
callCase(
    $baseUrl,
    'Events invalid field value returns 400',
    'POST',
    '/events',
    400,
    $adminToken,
    jsonBody(['title' => 'Invalid event', 'event_date' => 'not-a-date'])
);
callCase(
    $baseUrl,
    'Event end before start returns 400',
    'POST',
    '/events',
    400,
    $adminToken,
    jsonBody([
        'title' => 'Invalid time range',
        'event_date' => '2027-05-15',
        'start_time' => '20:00',
        'end_time' => '19:00',
    ])
);
if ($eventId !== null) {
    callCase(
        $baseUrl,
        'Events update returns 200',
        'PUT',
        '/events/' . $eventId,
        200,
        $adminToken,
        jsonBody([
            'place_id' => $placeId,
            'title' => 'Smoke Event Updated ' . $runId,
            'description' => 'Updated temporary event',
            'event_date' => date('Y-m-d', strtotime('+31 days')),
            'start_time' => '18:00',
            'end_time' => '19:00',
            'image_url' => null,
        ])
    );
}

$secondUserEmail = 'smoke-owner-' . $runId . '@example.test';
$secondUser = callCase(
    $baseUrl,
    'Register a second review owner',
    'POST',
    '/auth/register',
    201,
    null,
    jsonBody([
        'name' => 'Smoke Second User',
        'email' => $secondUserEmail,
        'password' => 'SmokeUser123!',
    ])
);
trackRecord($records, 'users', $secondUser);
$secondUserLogin = callCase(
    $baseUrl,
    'Login second review owner',
    'POST',
    '/auth/login',
    200,
    null,
    jsonBody(['email' => $secondUserEmail, 'password' => 'SmokeUser123!'])
);
$secondUserToken = (string) ($secondUserLogin['json']['data']['token'] ?? '');

$reviewPayload = [
    'place_id' => $placeId,
    'rating' => 5,
    'comment' => 'Temporary API smoke-test review',
];
$reviewCreate = callCase(
    $baseUrl,
    'Reviews create returns 201',
    'POST',
    '/reviews',
    201,
    $userToken,
    jsonBody($reviewPayload)
);
$reviewId = trackRecord($records, 'reviews', $reviewCreate);
$reviewsList = apiRequest($baseUrl, 'GET', '/reviews');
reportCase('Reviews list returns 200', $reviewsList, 200);
$createdReviewSummary = null;
foreach (($reviewsList['json']['data'] ?? []) as $listedReview) {
    if ((int) ($listedReview['id'] ?? 0) === $reviewId) {
        $createdReviewSummary = $listedReview;
        break;
    }
}
reportCondition(
    'Review list includes reviewer and place names only',
    is_array($createdReviewSummary)
        && ($createdReviewSummary['user_name'] ?? null) === 'Smoke User Updated'
        && ($createdReviewSummary['place_name'] ?? null) === $updatedPlaceName
        && !array_key_exists('email', $createdReviewSummary)
        && !array_key_exists('password_hash', $createdReviewSummary)
);
if ($placeId !== null && $registeredUserId !== null) {
    $filteredReviews = apiRequest(
        $baseUrl,
        'GET',
        '/reviews?place_id=' . $placeId . '&user_id=' . $registeredUserId
    );
    reportCase('Reviews place/user filters return 200', $filteredReviews, 200);
    $ownReviews = callCase($baseUrl, 'GET /me/reviews', 'GET', '/me/reviews', 200, $userToken);
    $ownReviewsMissingToken = callCase($baseUrl, 'GET /me/reviews requires authentication', 'GET', '/me/reviews', 401);
    reportCondition(
        'Review filters and personal review route return only the user’s review',
        count($filteredReviews['json']['data'] ?? []) === 1
            && (int) ($filteredReviews['json']['data'][0]['id'] ?? 0) === $reviewId
            && count($ownReviews['json']['data'] ?? []) >= 1
            && in_array($reviewId, array_map(
                static function (array $review): int {
                    return (int) ($review['id'] ?? 0);
                },
                $ownReviews['json']['data'] ?? []
            ), true)
            && $ownReviewsMissingToken['status'] === 401
    );
}
if ($reviewId !== null) {
    $reviewDetails = callCase($baseUrl, 'Reviews get one returns 200', 'GET', '/reviews/' . $reviewId, 200);
    reportCondition(
        'Review detail includes reviewer and place names',
        ($reviewDetails['json']['data']['user_name'] ?? null) === 'Smoke User Updated'
            && ($reviewDetails['json']['data']['place_name'] ?? null) === $updatedPlaceName
    );
}
testInvalidIds($baseUrl, 'reviews');
testMissingRecord($baseUrl, 'reviews');
callCase(
    $baseUrl,
    'Reviews missing token returns 401',
    'POST',
    '/reviews',
    401,
    null,
    jsonBody($reviewPayload)
);
callCase(
    $baseUrl,
    'Reviews invalid JSON returns 400',
    'POST',
    '/reviews',
    400,
    $userToken,
    '{'
);
callCase(
    $baseUrl,
    'Reviews missing required field returns 400',
    'POST',
    '/reviews',
    400,
    $userToken,
    jsonBody(['place_id' => $placeId])
);
callCase(
    $baseUrl,
    'Reviews invalid field value returns 400',
    'POST',
    '/reviews',
    400,
    $userToken,
    jsonBody(['place_id' => $placeId, 'rating' => 6])
);
callCase(
    $baseUrl,
    'Duplicate review returns 400',
    'POST',
    '/reviews',
    400,
    $userToken,
    jsonBody($reviewPayload)
);
if ($reviewId !== null) {
    callCase(
        $baseUrl,
        'Review owner update returns 200',
        'PUT',
        '/reviews/' . $reviewId,
        200,
        $userToken,
        jsonBody(['rating' => 4, 'comment' => 'Updated by owner'])
    );
    $updatedPlaceSummary = apiRequest($baseUrl, 'GET', '/places/' . $placeId);
    reportCondition(
        'Place rating aggregate reflects new review',
        is_numeric($updatedPlaceSummary['json']['data']['average_rating'] ?? null)
            && (float) $updatedPlaceSummary['json']['data']['average_rating'] === 4.0
            && ($updatedPlaceSummary['json']['data']['review_count'] ?? null) === 1
    );
    $otherUserReviewEdit = callCase(
        $baseUrl,
        'Other user cannot edit review',
        'PATCH',
        '/reviews/' . $reviewId,
        403,
        $secondUserToken,
        jsonBody(['rating' => 3])
    );
    $otherUserMissingReviewEdit = callCase(
        $baseUrl,
        'Other user cannot distinguish a missing review',
        'PATCH',
        '/reviews/2147483000',
        403,
        $secondUserToken,
        jsonBody(['rating' => 3])
    );
    reportCondition(
        'Review ownership checks do not expose review existence',
        ($otherUserReviewEdit['json']['error'] ?? null)
            === ($otherUserMissingReviewEdit['json']['error'] ?? null)
    );
    callCase(
        $baseUrl,
        'Other user cannot delete review',
        'DELETE',
        '/reviews/' . $reviewId,
        403,
        $secondUserToken
    );
    callCase(
        $baseUrl,
        'Admin can moderate review',
        'PATCH',
        '/reviews/' . $reviewId,
        200,
        $adminToken,
        jsonBody(['rating' => 3])
    );
}

callCase($baseUrl, 'Admin stats requires authentication', 'GET', '/admin/stats', 401);
callCase($baseUrl, 'Regular user cannot access admin stats', 'GET', '/admin/stats', 403, $userToken);
$adminStatsResponse = callCase($baseUrl, 'Admin stats returns 200', 'GET', '/admin/stats', 200, $adminToken);
$adminStats = $adminStatsResponse['json']['data'] ?? [];
$statsCounts = $adminStats['counts'] ?? [];
$recentReviews = $adminStats['recent_reviews'] ?? [];
reportCondition(
    'Admin stats includes all entity counts and recent enriched reviews',
    is_array($statsCounts)
        && count(array_filter(
            ['users', 'places', 'categories', 'events', 'reviews'],
            static function (string $key) use ($statsCounts): bool {
                return isset($statsCounts[$key]) && is_int($statsCounts[$key]);
            }
        )) === 5
        && is_array($recentReviews)
        && count($recentReviews) <= 5
        && ($reviewId === null
            || (int) ($recentReviews[0]['id'] ?? 0) === $reviewId)
);

callCase($baseUrl, 'Users list returns 200', 'GET', '/users', 200, $adminToken);
callCase($baseUrl, 'Users missing token returns 401', 'GET', '/users', 401);
callCase($baseUrl, 'Users regular user returns 403', 'GET', '/users', 403, $userToken);
testInvalidIds($baseUrl, 'users', $adminToken);
testMissingRecord($baseUrl, 'users', $adminToken);
callCase(
    $baseUrl,
    'Users invalid JSON returns 400',
    'POST',
    '/users',
    400,
    $adminToken,
    '{'
);
callCase(
    $baseUrl,
    'Users missing required field returns 400',
    'POST',
    '/users',
    400,
    $adminToken,
    jsonBody(['name' => 'Missing user fields'])
);
callCase(
    $baseUrl,
    'Users invalid field value returns 400',
    'POST',
    '/users',
    400,
    $adminToken,
    jsonBody([
        'name' => 'Invalid user',
        'email' => 'not-an-email',
        'password' => 'SmokeUser123!',
        'role' => 'user',
    ])
);
$userCrudEmail = 'smoke-crud-' . $runId . '@example.test';
$userCrud = callCase(
    $baseUrl,
    'Users create returns 201',
    'POST',
    '/users',
    201,
    $adminToken,
    jsonBody([
        'name' => 'Smoke CRUD User',
        'email' => $userCrudEmail,
        'password' => 'SmokeUser123!',
        'role' => 'user',
    ])
);
$userCrudId = trackRecord($records, 'users', $userCrud);
if ($userCrudId !== null) {
    callCase($baseUrl, 'Users get one returns 200', 'GET', '/users/' . $userCrudId, 200, $adminToken);
    callCase(
        $baseUrl,
        'Users update returns 200',
        'PUT',
        '/users/' . $userCrudId,
        200,
        $adminToken,
        jsonBody([
            'name' => 'Smoke CRUD User Updated',
            'email' => $userCrudEmail,
            'role' => 'user',
        ])
    );
    deleteTrackedRecord(
        $baseUrl,
        $records,
        'users',
        $userCrudId,
        'User deleted successfully.',
        $adminToken,
        'Users delete returns 200'
    );
}

$adminBEmail = 'smoke-admin-b-' . $runId . '@example.test';
$adminB = callCase(
    $baseUrl,
    'Create temporary administrator B',
    'POST',
    '/users',
    201,
    $adminToken,
    jsonBody([
        'name' => 'Smoke Admin B',
        'email' => $adminBEmail,
        'password' => 'SmokeAdmin123!',
        'role' => 'admin',
    ])
);
$adminBId = trackRecord($records, 'users', $adminB);
$adminBToken = '';
if ($adminBId !== null) {
    $adminBLogin = callCase(
        $baseUrl,
        'Login temporary administrator B',
        'POST',
        '/auth/login',
        200,
        null,
        jsonBody(['email' => $adminBEmail, 'password' => 'SmokeAdmin123!'])
    );
    $adminBToken = (string) ($adminBLogin['json']['data']['token'] ?? '');
}
$adminCEmail = 'smoke-admin-c-' . $runId . '@example.test';
$adminC = callCase(
    $baseUrl,
    'Create temporary administrator C',
    'POST',
    '/users',
    201,
    $adminToken,
    jsonBody([
        'name' => 'Smoke Admin C',
        'email' => $adminCEmail,
        'password' => 'SmokeAdmin123!',
        'role' => 'admin',
    ])
);
$adminCId = trackRecord($records, 'users', $adminC);

if ($categoryId !== null && $placeId !== null) {
    callCase(
        $baseUrl,
        'Category in use cannot be deleted',
        'DELETE',
        '/categories/' . $categoryId,
        400,
        $adminToken
    );
}

if ($adminId > 0 && $adminBId !== null && $adminCId !== null && $adminBToken !== '') {
    $demoteSeedAdmin = callCase(
        $baseUrl,
        'Temporarily demote seed admin for last-admin test',
        'PUT',
        '/users/' . $adminId,
        200,
        $adminBToken,
        jsonBody([
            'name' => 'Admin',
            'email' => 'admin@sarajevo2b.com',
            'role' => 'user',
        ])
    );
    if ($demoteSeedAdmin['status'] === 200) {
        $deleteAdminC = deleteTrackedRecord(
            $baseUrl,
            $records,
            'users',
            $adminCId,
            'User deleted successfully.',
            $adminBToken,
            'Delete extra administrator for last-admin check'
        );
        if ($deleteAdminC) {
            callCase(
                $baseUrl,
                'Last administrator cannot be deleted',
                'DELETE',
                '/users/' . $adminBId,
                400,
                $adminBToken,
                null,
                'application/json',
                'The last administrator cannot be deleted.'
            );
        } else {
            reportCase(
                'Last administrator cannot be deleted',
                ['status' => 0, 'body' => '', 'json' => null, 'error' => 'Could not prepare last-admin test.'],
                400,
                'The last administrator cannot be deleted.'
            );
        }
        $restoreSeedAdmin = callCase(
            $baseUrl,
            'Restore seed administrator role',
            'PUT',
            '/users/' . $adminId,
            200,
            $adminBToken,
            jsonBody([
                'name' => 'Admin',
                'email' => 'admin@sarajevo2b.com',
                'role' => 'admin',
            ])
        );
        if ($restoreSeedAdmin['status'] === 200) {
            deleteTrackedRecord(
                $baseUrl,
                $records,
                'users',
                $adminBId,
                'User deleted successfully.',
                $adminBToken,
                'Remove temporary administrator B'
            );
        }
    }
} else {
    reportCase(
        'Last administrator cannot be deleted',
        ['status' => 0, 'body' => '', 'json' => null, 'error' => 'Could not create temporary administrators.'],
        400,
        'The last administrator cannot be deleted.'
    );
}

if ($reviewId !== null) {
    deleteTrackedRecord(
        $baseUrl,
        $records,
        'reviews',
        $reviewId,
        'Review deleted successfully.',
        $adminToken,
        'Reviews delete returns 200'
    );
}
foreach (array_reverse($records['events']) as $id) {
    deleteTrackedRecord(
        $baseUrl,
        $records,
        'events',
        $id,
        'Event deleted successfully.',
        $adminToken,
        'Clean up event ' . $id
    );
}
foreach (array_reverse($records['places']) as $id) {
    deleteTrackedRecord(
        $baseUrl,
        $records,
        'places',
        $id,
        'Place deleted successfully.',
        $adminToken,
        'Places delete returns 200'
    );
}
if ($placeId !== null) {
    $favoritesAfterPlaceDelete = callCase(
        $baseUrl,
        'Favorite is removed when its place is deleted',
        'GET',
        '/me/favorites',
        200,
        $userToken
    );
    reportCondition(
        'Deleting a place cascades its favorite row',
        count($favoritesAfterPlaceDelete['json']['data'] ?? []) === 0
    );
}
if ($registeredUserId !== null && deleteTrackedRecord(
    $baseUrl,
    $records,
    'users',
    $registeredUserId,
    'User deleted successfully.',
    $adminToken,
    'Delete registered user before token check'
)) {
    callCase(
        $baseUrl,
        'Token for deleted user returns 401',
        'GET',
        '/me',
        401,
        $userToken
    );
}
foreach (array_reverse($records['categories']) as $id) {
    deleteTrackedRecord(
        $baseUrl,
        $records,
        'categories',
        $id,
        'Category deleted successfully.',
        $adminToken,
        'Categories delete returns 200'
    );
}
foreach (array_reverse($records['users']) as $id) {
    deleteTrackedRecord(
        $baseUrl,
        $records,
        'users',
        $id,
        'User deleted successfully.',
        $adminToken,
        'Clean up user ' . $id
    );
}

$weatherApiKey = (string) ($runtimeConfig['external']['weather_api_key'] ?? '');
$weatherFailureResponse = null;
if ($weatherApiKey === '') {
    $weatherFailureResponse = callCase(
        $baseUrl,
        'Unconfigured weather service returns a logged HTTP 500',
        'GET',
        '/external/weather?lat=43.8563&lon=18.4131',
        500
    );
}

$logger = new \Sarajevo2B\Backend\Services\Logger($logDirectory);
$logger->error('Smoke test forced error', [
    'exception_class' => 'RuntimeException',
    'exception_message' => 'Forced logging smoke-test error.',
    'stack_trace' => 'Smoke test forced exception trace.',
    'password' => 'smoke-test-password',
    'token' => 'smoke-test-token',
    'api_key' => 'smoke-test-api-key',
]);
$infoLog = logContentsAfter($infoLogPath, $infoLogStart);
$errorLog = logContentsAfter($errorLogPath, $errorLogStart);
$tokensToCheck = array_filter([
    $userToken ?? '',
    $adminToken ?? '',
    $secondUserToken ?? '',
    $adminBToken ?? '',
    ...$jwtTestTokens,
]);
$secretsAbsent = strpos($infoLog . $errorLog, 'SmokeUser123!') === false
    && strpos($infoLog . $errorLog, 'WrongPassword123!') === false
    && strpos($infoLog . $errorLog, 'Admin123!') === false
    && strpos($infoLog . $errorLog, 'User123!') === false
    && strpos($infoLog . $errorLog, 'smoke-test-password') === false
    && strpos($infoLog . $errorLog, 'smoke-test-token') === false
    && strpos($infoLog . $errorLog, 'smoke-test-api-key') === false
    && ($weatherApiKey === '' || strpos($infoLog . $errorLog, $weatherApiKey) === false);
foreach ($tokensToCheck as $tokenToCheck) {
    if (strpos($infoLog . $errorLog, $tokenToCheck) !== false) {
        $secretsAbsent = false;
        break;
    }
}
reportCondition(
    'INFO log records request, failed login, and authorization denial',
    strpos($infoLog, '"path":"/api/auth/register","status":201') !== false
        && strpos($infoLog, 'Login successful') !== false
        && strpos($infoLog, 'Login failed') !== false
        && strpos($infoLog, 'Authorization denied') !== false
        && strpos(
            $infoLog,
            '"entity":"favorites","actor_user_id":' . $registeredUserId
                . ',"user_id":' . $registeredUserId . ',"place_id":' . $placeId
        ) !== false
        && strpos(
            $infoLog,
            '"method":"OPTIONS","path":"/api/external/weather","status":204,"user":"guest"'
        ) !== false
        && $registeredUserId !== null
        && strpos(
            $infoLog,
            '"path":"/api/users","status":403,"user":"' . $registeredUserId
                . '","user_id":' . $registeredUserId
        ) !== false
);
reportCondition(
    'ERROR log records a forced error and logs contain no credentials or tokens',
    strpos($errorLog, 'Smoke test forced error') !== false
        && strpos($errorLog, '"exception_class":"RuntimeException"') !== false
        && strpos($errorLog, '"stack_trace":"Smoke test forced exception trace."') !== false
        && ($weatherFailureResponse === null
            || ($weatherFailureResponse['status'] === 500
                && strpos($errorLog, 'API request failed') !== false
                && strpos($errorLog, '"stack_trace"') !== false))
        && $secretsAbsent
);

echo $failures === 0
    ? "Smoke test completed: all cases passed.\n"
    : "Smoke test completed: {$failures} case(s) failed.\n";
exit($failures === 0 ? 0 : 1);
