<?php

namespace Sarajevo2B\Backend\Services;

use Closure;

final class ExternalApiService
{
    private array $config;
    private Closure $httpRequest;
    private Logger $logger;

    public function __construct(array $config, Logger $logger, ?callable $httpRequest = null)
    {
        $this->config = $config;
        $this->logger = $logger;
        $this->httpRequest = $httpRequest === null
            ? Closure::fromCallable([$this, 'performRequest'])
            : Closure::fromCallable($httpRequest);
    }

    public function getWeather(float $lat, float $lon): array
    {
        $apiKey = trim((string) ($this->config['weather_api_key'] ?? ''));
        if ($apiKey === '') {
            $this->logProviderFailure(null, 'missing_configuration');
            throw new ApiException('The weather service is not configured.', 500);
        }

        if (!is_finite($lat) || $lat < -90 || $lat > 90 || !is_finite($lon) || $lon < -180 || $lon > 180) {
            throw new ApiException('The coordinates are invalid.', 400);
        }

        $url = (string) ($this->config['weather_base_url'] ?? '');
        $url .= '?' . http_build_query([
            'lat' => $lat,
            'lon' => $lon,
            'units' => 'metric',
            'appid' => $apiKey,
        ]);
        try {
            $response = ($this->httpRequest)(
                $url,
                (int) ($this->config['connect_timeout'] ?? 3),
                (int) ($this->config['timeout'] ?? 8)
            );
        } catch (\Throwable $exception) {
            $this->logProviderFailure(0, 'transport_exception');
            throw new ApiException('The weather service could not be reached.', 504);
        }

        $status = (int) ($response['status'] ?? 0);
        if (!empty($response['error']) || $status === 0) {
            $this->logProviderFailure($status, 'transport_failure');
            throw new ApiException('The weather service could not be reached.', 504);
        }

        $body = (string) ($response['body'] ?? '');
        if ($status < 200 || $status >= 300) {
            $this->logProviderFailure($status, 'provider_http_error');
            throw new ApiException('The weather service returned an error.', 502);
        }

        $weather = json_decode($body, true);
        if (trim($body) === '' || json_last_error() !== JSON_ERROR_NONE || !is_array($weather)) {
            $this->logProviderFailure($status, 'invalid_json');
            throw new ApiException('The weather service returned an invalid response.', 502);
        }

        try {
            return $this->mapWeatherResponse($weather);
        } catch (ApiException $exception) {
            $this->logProviderFailure($status, 'invalid_payload');
            throw $exception;
        }
    }

    private function performRequest(string $url, int $connectTimeout, int $timeout): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return ['status' => 0, 'body' => '', 'error' => 'Unable to initialize cURL.'];
        }

        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_TIMEOUT => $timeout,
        ]);
        $body = curl_exec($handle);
        $error = $body === false ? curl_error($handle) : '';
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        return [
            'status' => $status,
            'body' => $body === false ? '' : $body,
            'error' => $error,
        ];
    }

    private function logProviderFailure(?int $status, string $failure): void
    {
        $this->logger->error('Weather provider request failed', [
            'provider' => 'OpenWeatherMap',
            'provider_status' => $status,
            'failure' => $failure,
        ]);
    }

    private function mapWeatherResponse(array $weather): array
    {
        $main = $weather['main'] ?? null;
        $condition = $weather['weather'][0] ?? null;
        $wind = $weather['wind'] ?? null;
        $location = $weather['name'] ?? null;

        if (
            !is_string($location) || trim($location) === ''
            || !is_array($main)
            || !is_numeric($main['temp'] ?? null) || !is_finite((float) $main['temp'])
            || !is_numeric($main['feels_like'] ?? null) || !is_finite((float) $main['feels_like'])
            || !is_numeric($main['humidity'] ?? null) || !is_finite((float) $main['humidity'])
            || !is_array($condition)
            || !is_string($condition['description'] ?? null) || trim($condition['description']) === ''
            || !is_string($condition['icon'] ?? null) || trim($condition['icon']) === ''
            || !is_array($wind)
            || !is_numeric($wind['speed'] ?? null) || !is_finite((float) $wind['speed'])
        ) {
            throw new ApiException('The weather service returned an invalid response.', 502);
        }

        return [
            'location' => trim($location),
            'temperature' => (float) $main['temp'],
            'feels_like' => (float) $main['feels_like'],
            'humidity' => (int) $main['humidity'],
            'description' => trim($condition['description']),
            'icon' => trim($condition['icon']),
            'wind_speed' => (float) $wind['speed'],
        ];
    }
}
