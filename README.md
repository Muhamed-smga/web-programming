# web-programming
# Sarajevo2B

Sarajevo2B is a responsive single-page web application designed for locals and tourists to discover coffee shops, sweet shops, clubs, and events in Sarajevo. Users can explore places, view details, check upcoming events, leave reviews, and save their favorite locations. It uses HTML, CSS, JavaScript, jQuery, Bootstrap, a PHP REST API, and MySQL.

## Entities

The project is built around these entities:

- `users` - registered application users and their roles
- `places` - coffee shops, sweet shops, clubs, and other locations in Sarajevo
- `categories` - categories used to organize places by type
- `events` - upcoming concerts, parties, festivals, and other events
- `reviews` - user ratings and feedback for places
- `favorites` - places saved by users for quick access
- `place_images` - images associated with listed places

## Roles

- **Admin** - manages users, places, categories, events, reviews, images, and other administrative settings.
- **User** - browses places and events, searches and filters locations, views place details, writes reviews, and manages their own favorite places.
## Running the project locally (Windows/XAMPP)

Start MySQL in the XAMPP Control Panel and complete the database/configuration setup in [Backend/README.md](./Backend/README.md). Then run the API and frontend in separate PowerShell windows from the repository root.

**API window:**

```powershell
Set-Location .\Backend
if (-not (Test-Path .\config\config.php)) { Copy-Item .\config\config.example.php .\config\config.php }
composer install

# Set a local JWT secret and the exact frontend origin in this window.
$secretBytes = New-Object byte[] 32
$rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
$rng.GetBytes($secretBytes)
$env:SARAJEVO2B_JWT_SECRET = [Convert]::ToBase64String($secretBytes)
$rng.Dispose()
$env:SARAJEVO2B_CORS_ORIGINS = "http://127.0.0.1:5500"
$env:SARAJEVO2B_WEATHER_API_KEY = "<your OpenWeatherMap API key>"

C:\xampp\php\php.exe -S 127.0.0.1:8000 -t . index.php
```

**Frontend window:**

```powershell
Set-Location .\Frontend
py -m http.server 5500 --bind 127.0.0.1
```

Open the frontend at <http://127.0.0.1:5500/>. The API base URL is <http://127.0.0.1:8000/api>; check <http://127.0.0.1:8000/api/health> and open the API docs at <http://127.0.0.1:8000/api/docs>.

Set `SARAJEVO2B_CORS_ORIGINS` to exactly `http://127.0.0.1:5500` for these commands (scheme, host, and port only; no trailing slash or path). If you serve the frontend from a different origin, use that exact origin instead. The weather feature also requires a valid `SARAJEVO2B_WEATHER_API_KEY`. Keep the JWT secret, API key, and local `Backend\config\config.php` out of source control. The API startup command uses `Backend\index.php`; there is no project-root `server.php`.