<?php
// Minimal gasrent API client (PHP 8.1+, ext-curl, ext-json).
declare(strict_types=1);

// Tiny .env loader: KEY=VALUE lines; real environment variables win.
(function (): void {
    $file = __DIR__ . '/.env';
    if (!is_readable($file)) {
        return;
    }
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = array_map('trim', explode('=', $line, 2));
        $v = trim($v, "\"'");
        if ($k !== '' && getenv($k) === false) {
            putenv("$k=$v");
        }
    }
})();

function env(string $name, ?string $default = null): ?string
{
    $v = getenv($name);
    return ($v === false || $v === '') ? $default : $v;
}

final class GasrentError extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $errorCode)
    {
        parent::__construct("$status $errorCode");
    }
}

function api(string $path, string $method = 'GET', ?array $body = null, bool $auth = true, int $timeout = 60): array
{
    $base = env('GASRENT_BASE', 'https://gasrent.click/api/v1');
    $headers = ['Accept: application/json'];
    if ($auth) {
        $key = env('GASRENT_KEY');
        if ($key === null) {
            fwrite(STDERR, "Set GASRENT_KEY\n");
            exit(1);
        }
        $headers[] = 'X-API-KEY: ' . $key;
    }
    $ch = curl_init($base . $path);
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
    ];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException("Request failed: $err");
    }
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $data = json_decode((string) $raw, true);
    if (!is_array($data)) {
        $data = [];
    }
    if ($status < 200 || $status >= 300 || isset($data['error_code'])) {
        throw new GasrentError($status, (string) ($data['error_code'] ?? 'error'));
    }
    return $data;
}

function uuid4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function show(string $label, array $data): void
{
    echo $label, ' ', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
}
