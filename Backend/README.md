# Sarajevo2B PHP API

This PHP API uses FlightPHP, PDO, and MySQL. It is separate from the existing Node agent scaffold in `server.js`.

## Quick start (Windows/XAMPP, PowerShell)

1. In the XAMPP Control Panel, start **MySQL**. From `Backend/`, import the schema (this creates the local `sarajevo2b` database and its tables):

   ```powershell
   cmd.exe /c '"C:\xampp\mysql\bin\mysql.exe" -u root -p < "..\Database\db.sql"'
   ```

   Omit `-p` if the local MySQL `root` account has no password. Ensure `config/config.php` exists; in a fresh checkout, copy the ignored local config template:

   ```powershell
   Copy-Item config\config.example.php config\config.php
   ```

2. Set the required environment variables in the same PowerShell window that will run the server. Generate a local JWT secret of at least 32 characters; provide your own OpenWeatherMap key. Set the CORS origins to the exact frontend origin(s), including port when present:

   ```powershell
   $secretBytes = New-Object byte[] 32
   $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
   $rng.GetBytes($secretBytes)
   $env:SARAJEVO2B_JWT_SECRET = [Convert]::ToBase64String($secretBytes)
   $rng.Dispose()
   $env:SARAJEVO2B_WEATHER_API_KEY = "<OpenWeatherMap API key>"
   $env:SARAJEVO2B_CORS_ORIGINS = "http://localhost:5500"
   ```

   The frontend URL `http://localhost:5500/web-programming-main/Frontend` has the origin `http://localhost:5500`; do not include the path in the CORS value. For a different frontend URL, use only its exact scheme, hostname, and port. The local config defaults database host/port/name/user to the XAMPP values and reads `SARAJEVO2B_DB_PASSWORD` when set. Do not commit `config/config.php` or real secrets.

3. From `Backend/`, install dependencies and start the API:

   ```powershell
   composer install
   C:\xampp\php\php.exe -S 127.0.0.1:8000 -t . index.php
   ```

   The API is available at `http://127.0.0.1:8000/api`. For XAMPP Apache, enable `mod_rewrite` and configure the virtual host document root to `Backend/`; the included `.htaccess` forwards API paths to the FlightPHP front controller.

4. Open Swagger at `http://127.0.0.1:8000/api/docs`. Log in with either development account listed below. Swagger UI and its CSS/JavaScript load from unpkg.com, so `/api/docs` requires internet access.

5. In another PowerShell window opened in `Backend/`, run the suites:

   ```powershell
   C:\xampp\php\php.exe tests\dao_test.php
   C:\xampp\php\php.exe tests\external_api_service_test.php
   C:\xampp\php\php.exe tests\api_smoke_test.php
   C:\xampp\php\php.exe tests\openapi_test.php
   ```

   The smoke and OpenAPI tests require a running API server. Run the smoke test against a disposable database seeded from `Database/db.sql`, not a database containing real data. Its default API URL is `http://127.0.0.1:8000/api`; override it with `SARAJEVO2B_API_BASE_URL` when needed.

Composer must be installed, and PHP needs the `zip` extension or a system unzip/7-Zip tool to extract package archives. Login with `POST /api/auth/login`; send its JWT on protected routes using the standard Bearer authorization scheme. User roles are loaded from MySQL for each authenticated request. Public registration always creates a regular user.

Login returns `data.token`, `data.expires_in` (seconds), and `data.user` (`id`, `name`, `email`, and `role`). Registration accepts only `name`, `email`, and `password`; it lowercases email, hashes passwords, and does not return the password hash.

## Permission matrix

| Role | Users | Categories | Places | Events | Reviews | Favorites |
|---|---|---|---|---|---|
| Admin | Full CRUD; cannot change their own role | Full CRUD | Full CRUD | Full CRUD | Full CRUD and moderation | Manage only their own |
| User | Read/update only their own profile via `/api/me` or `/api/users/{id}`; cannot change their role | Read only | Read only | Read only | Read public reviews, create reviews, and update/delete only their own | Manage only their own |
| Guest | No user-record access; public registration only | Read only | Read only | Read only | Read public reviews only | No access |

Public read endpoints are `GET /api/places`, `/api/categories`, `/api/events`, and `/api/reviews`, including their `/{id}` forms. `GET /api/external/weather`, `GET /api/health`, and API documentation are also public. Protected routes run authentication first, then role authorization; record ownership is checked for user-profile and review mutations.

User-list/create routes and user deletion are admin-only. An authenticated user may read or update only their own `/api/users/{id}` profile; administrators may access other profiles. Review ownership failures return the same 403 response whether the requested review exists or not.

`GET /api/external/weather` returns current weather for a place (`?place_id=...`), coordinates (`?lat=...&lon=...`), or Sarajevo by default. Configure `SARAJEVO2B_WEATHER_API_KEY` to enable it. Provider non-2xx responses and invalid or empty provider data return HTTP 502; network failures and timeouts return 504. An unknown local `place_id` returns 404, and a missing API key returns 500. Provider details and the API key are not included in client error responses.

## Frontend data endpoints

`GET /api/places` and `/api/places/{id}` retain their existing fields and add `category_name`, nullable `average_rating` rounded to one decimal place, and `review_count`. The list accepts optional `category_id` and `search` filters; search matches place name/address and treats `%` and `_` as literal characters.

`GET /api/events` and `/api/events/{id}` add nullable `place_name` and `place_address`. The list accepts `date_from` (`YYYY-MM-DD`), `place_id`, and `upcoming=1` filters and orders events by date and start time ascending. There is no `event_type` field in the schema.

`GET /api/reviews` and `/api/reviews/{id}` add `user_name` and `place_name` without exposing reviewer email or password data. The list supports `place_id` and `user_id` filters and is ordered newest first. `GET /api/me/reviews` returns only the authenticated user’s reviews.

`GET /api/me/favorites` returns the authenticated user’s saved places, including place ID, name, address, image, category, average rating, and review count. `POST /api/me/favorites` accepts `{"place_id": n}` and returns 201 when saved; adding an existing favorite returns 200 with that record. `DELETE /api/me/favorites/{placeId}` removes only the authenticated user’s favorite and returns 404 when it was not saved. These endpoints accept any authenticated role and always derive the user ID from the token.

`GET /api/admin/stats` is administrator-only and returns `data.counts` for users, places, categories, events, and reviews, plus up to five newest enriched reviews in `data.recent_reviews`. All endpoints preserve the existing `data` response envelope. The weather endpoint remains public and accepts `place_id`; the configured CORS policy permits the `Authorization` header and handles preflight requests.

## Swagger UI

Start the API server as shown above, then open `http://127.0.0.1:8000/api/docs`. Swagger UI loads the generated OpenAPI document from `GET /api/docs/openapi.json` and requires internet access for its unpkg.com assets. To try protected operations, log in through the Swagger UI `POST /api/auth/login` operation, copy the returned token, select **Authorize**, enter the token (without the `Bearer ` prefix), and confirm. Swagger UI applies the bearer scheme to protected operations.

Validation failures and business-rule violations return HTTP 400. Event end times must be later than start times, and event/review place references must exist. A user cannot repeat a review, delete a category used by places, change their own role, demote the last administrator, or delete the last administrator. Administrator role changes and user deletion lock the administrator rows inside a transaction before checking and committing the mutation. MySQL uses `SELECT ... FOR UPDATE`; the SQLite DAO test omits that unsupported clause but exercises the same sequential service checks. Successful deletes return HTTP 200 with `{"data":{"message":"<Entity> deleted successfully."}}`.

To manually exercise concurrent last-administrator protection, use a disposable database with exactly two admins and obtain a valid token for each. In two PowerShell terminals, issue these requests at nearly the same time (substitute the actual IDs and tokens):

```powershell
curl.exe -i -X DELETE "http://127.0.0.1:8000/api/users/<admin-B-id>" -H "Authorization: Bearer <admin-A-token>"
curl.exe -i -X DELETE "http://127.0.0.1:8000/api/users/<admin-A-id>" -H "Authorization: Bearer <admin-B-token>"
```

Only one admin should be removed. The other request either receives the last-admin 400 response or, if its caller was deleted first, a 401. Confirm one admin remains in the disposable database. To exercise concurrent demotion instead, send reciprocal `PUT /api/users/{id}` requests with each admin's `name`, `email`, and `role: "user"` fields; at least one administrator must remain.

The SQL seed includes two **development-only** accounts: `admin@sarajevo2b.com` / `Admin123!` (admin) and `user@sarajevo2b.com` / `User123!` (regular user). Do not use these credentials outside local development.

Configure `SARAJEVO2B_CORS_ORIGINS` as a comma-separated list of exact frontend origins (scheme, hostname, and port when applicable). For the frontend at `http://localhost:5500/web-programming-main/Frontend`, set it to `http://localhost:5500`. CORS allows the `Authorization` header and answers API preflight requests with HTTP 204. Never use a wildcard origin with Authorization headers.

## Application logs

The API writes `info.log` and `error.log` under `Backend/logs/` by default. Set `SARAJEVO2B_LOG_DIR` to use another writable directory, or change the `logging.directory` value in your local `config/config.php` (the same setting is shown in `config/config.example.php`). The log directory is created automatically. The repository ignores `*.log` files and keeps the default directory with `.gitkeep`.

Each entry is one line containing a UTC ISO-8601 timestamp, log level, message, and JSON context. Appends use file locking. INFO includes request method/path/status/user/IP/duration (unauthenticated requests use `"user":"guest"`), including CORS preflight requests, login outcomes (email only), registrations, rejected tokens, authorization denials, and user/place/category/event/review/favorite mutations with actor, entity, and record IDs. ERROR includes unhandled API exceptions and initialization failures with stack traces, and weather-provider failures with the provider status. Passwords, password hashes, JWTs, Authorization headers, and API keys are excluded or sanitized; logging failures fall back to PHP's `error_log` without interrupting the API response.

Logs are appended indefinitely; configure host-level rotation or periodically archive and truncate the files to manage disk use. Do not edit files in `Backend/logs/` by hand.

FlightPHP 3 executes middleware `before()`, the route, and `after()` sequentially; its middleware hooks do not wrap the route in a catch block. Flight's global exception handler calls the mapped `error` handler for uncaught exceptions. `ErrorHandlerMiddleware` owns the error mapping and is delegated to by that Flight hook; its `before()` and `after()` methods also provide the normal route-middleware lifecycle for request logging. Not-found and method-not-found hooks delegate to the same class. Startup configuration/database failures are handled there as well and return only the generic initialization response.

## Test

Run the standalone DAO/service test suite (requires PHP with PDO SQLite enabled):

```powershell
C:\xampp\php\php.exe tests\dao_test.php
C:\xampp\php\php.exe tests\external_api_service_test.php
C:\xampp\php\php.exe tests\api_smoke_test.php
C:\xampp\php\php.exe tests\openapi_test.php
```

The DAO test uses an in-memory schema and exercises CRUD, partial updates, input/column validation, password hashing, SQL-parameter handling, foreign-key enforcement, and sequential last-administrator protections without modifying the project database. Start the API server first, then run the smoke test against a disposable seeded database. Its default base URL is `http://127.0.0.1:8000/api`; override it with `SARAJEVO2B_API_BASE_URL` when needed. The smoke test uses uniquely named records and deletes the records it creates. To run the expired-token test, set `SARAJEVO2B_JWT_SECRET` in the test shell to the same secret used by the server.
The OpenAPI test also requires the server to be running. It fetches the generated specification, validates OpenAPI 3.x and internal references, and checks documented operations against route registrations in `index.php`.
