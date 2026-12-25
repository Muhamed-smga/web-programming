<?php

namespace Sarajevo2B\Backend\Services;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class Logger
{
    private string $directory;

    public function __construct(string $directory)
    {
        $this->directory = $directory;
    }

    public function setDirectory(string $directory): void
    {
        $this->directory = $directory;
    }

    public function info(string $message, array $context = []): void
    {
        $this->write('INFO', 'info.log', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', 'error.log', $message, $context);
    }

    private function write(string $level, string $fileName, string $message, array $context): void
    {
        try {
            if (!is_dir($this->directory)
                && !@mkdir($this->directory, 0775, true)
                && !is_dir($this->directory)) {
                throw new \RuntimeException('Log directory could not be created.');
            }

            $timestamp = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
                ->format('Y-m-d\TH:i:s.u\Z');
            $safeMessage = $this->sanitizeString($message);
            $safeContext = $this->sanitizeContext($context);
            $jsonContext = json_encode(
                $safeContext,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            );
            if (!is_string($jsonContext)) {
                $jsonContext = '{}';
            }

            $line = $timestamp . ' ' . $level . ' ' . $safeMessage . ' ' . $jsonContext . PHP_EOL;
            $path = rtrim($this->directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $fileName;
            $written = @file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
            if ($written !== strlen($line)) {
                throw new \RuntimeException('Log entry could not be written.');
            }
        } catch (Throwable $exception) {
            error_log('Unable to write an application log entry.');
        }
    }

    private function sanitizeContext(array $context, int $depth = 0): array
    {
        if ($depth > 4) {
            return ['truncated' => true];
        }

        $sanitized = [];
        foreach ($context as $key => $value) {
            $key = (string) $key;
            if (preg_match('/password|passwd|hash|jwt|token|authorization|api[_-]?key|appid|secret|credential/i', $key)) {
                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizeContext($value, $depth + 1);
            } elseif (is_string($value)) {
                $sanitized[$key] = $this->sanitizeString($value);
            } elseif (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $sanitized[$key] = $value;
            } else {
                $sanitized[$key] = '[unsupported value]';
            }
        }

        return $sanitized;
    }

    private function sanitizeString(string $value): string
    {
        $value = preg_replace('/Bearer\s+[A-Za-z0-9._~+\/-]+/i', 'Bearer [redacted]', $value) ?? $value;
        $value = preg_replace('/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\b/', '[redacted JWT]', $value) ?? $value;
        $value = preg_replace('/\$(?:2[aby]|argon2(?:i|id))\$[^\s,;]+/', '[redacted hash]', $value) ?? $value;
        $value = preg_replace(
            '/\b(password|passwd|secret|api[_-]?key|appid|token|authorization)\s*[:=]\s*[^\r\n,;&]+/i',
            '$1=[redacted]',
            $value
        ) ?? $value;
        $value = preg_replace('/[\r\n]+/', ' ', $value) ?? $value;

        if (strlen($value) > 2048) {
            $value = substr($value, 0, 2048) . '[truncated]';
        }

        return $value;
    }
}
