<?php
declare(strict_types=1);

/** Carrega variáveis de .env sem sobrescrever variáveis já definidas no ambiente. */
function loadEnvFile(string $path): void
{
    if (!is_file($path) || !is_readable($path)) {
        return;
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }
        if (str_starts_with($trimmed, 'export ')) {
            $trimmed = trim(substr($trimmed, 7));
        }
        $pos = strpos($trimmed, '=');
        if ($pos === false || $pos === 0) {
            continue;
        }
        $name = trim(substr($trimmed, 0, $pos));
        if (!preg_match('/^[A-Z0-9_]+$/i', $name)) {
            continue;
        }
        // Não sobrescrever variáveis já definidas pelo servidor ou pelos testes.
        if (getenv($name) !== false) {
            continue;
        }
        $value = trim(substr($trimmed, $pos + 1));
        if (strlen($value) >= 2 && (($value[0] === '"' && $value[-1] === '"') || ($value[0] === "'" && $value[-1] === "'"))) {
            $value = substr($value, 1, -1);
        } else {
            $commentPos = strpos($value, ' #');
            if ($commentPos !== false) {
                $value = rtrim(substr($value, 0, $commentPos));
            }
        }
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
    }
}

/** Lê uma flag booleana do ambiente com fallback padrão. */
function envFlag(string $name, bool $default): bool
{
    $raw = getenv($name);
    if ($raw === false) {
        return $default;
    }
    $normalized = strtolower(trim($raw));
    if ($normalized === '') {
        return $default;
    }
    if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
        return true;
    }
    if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
        return false;
    }
    return $default;
}

/** Railway injeta X-Real-IP em seu ingresso HTTP; localmente ignoramos cabeçalhos. */
function clientIp(): string
{
    if (getenv('RAILWAY_ENVIRONMENT_ID') && getenv('TRUST_RAILWAY_PROXY') === '1') {
        $ip = trim((string) ($_SERVER['HTTP_X_REAL_IP'] ?? ''));
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
}

/** Consulta única para classificação de hospedagem e país, com cache e lock por IP. */
function lookupIp(string $ip): ?array
{
    $directory = getenv('CACHE_DIR') ?: dirname(__DIR__) . '/var/cache';
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        return null;
    }
    $key = hash('sha256', $ip);
    $path = $directory . '/' . $key . '.txt';
    $lock = @fopen($directory . '/' . $key . '.lock', 'c');
    if ($lock === false) {
        return null;
    }
    // Não esperar indefinidamente por outra requisição: fallback conservador.
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return null;
    }
    try {
        $cached = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;
        if (is_array($cached) && ($cached['expires'] ?? 0) > time()) {
            return validInfo($cached['info'] ?? null);
        }
        $info = fetchInfo($ip);
        // Erros também são armazenados por pouco tempo para evitar consultas repetidas.
        $payload = json_encode(['expires' => time() + ($info === null ? 60 : 86400), 'info' => $info]);
        $temporary = tempnam($directory, 'cache-');
        if ($temporary !== false) {
            if (@file_put_contents($temporary, $payload, LOCK_EX) !== false) {
                @chmod($temporary, 0600);
                @rename($temporary, $path);
            }
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
        return $info;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function validInfo($value): ?array
{
    if (!is_array($value) || !is_bool($value['hosting'] ?? null)) {
        return null;
    }
    $country = $value['country'] ?? null;
    if ($country !== null && (!is_string($country) || !preg_match('/^[A-Z]{2}$/D', $country))) {
        $country = null;
    }
    return ['hosting' => $value['hosting'], 'country' => $country];
}

function fetchInfo(string $ip): ?array
{
    if (!extension_loaded('curl')) {
        return null;
    }
    // ipapi.is fornece is_datacenter e location.country_code na mesma resposta.
    $url = 'https://api.ipapi.is/?q=' . rawurlencode($ip);
    $key = getenv('IPAPI_IS_KEY');
    if (is_string($key) && $key !== '') {
        $url .= '&key=' . rawurlencode($key);
    }
    $handle = curl_init($url);
    if ($handle === false) {
        return null;
    }
    $body = '';
    curl_setopt_array($handle, [
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT_MS => 800,
        CURLOPT_TIMEOUT_MS => 2000,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
            if (strlen($body) + strlen($chunk) > 65536) {
                return 0;
            }
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    $success = curl_exec($handle);
    $status = curl_getinfo($handle, CURLINFO_HTTP_CODE);
    curl_close($handle);
    if ($success === false || $status !== 200) {
        return null;
    }
    $data = json_decode($body, true);
    if (!is_array($data) || isset($data['error'])) {
        return null;
    }
    return validInfo([
        'hosting' => $data['is_datacenter'] ?? null,
        'country' => $data['location']['country_code'] ?? null,
    ]);
}

/** Executa somente templates locais fixos, sem chamada HTTP ao próprio servidor. */
function renderPage(string $name): void
{
    if (!in_array($name, ['safe_content.php', 'money_page.php'], true)) {
        throw new RuntimeException('Invalid template');
    }
    $level = ob_get_level();
    ob_start();
    try {
        require dirname(__DIR__) . '/templates/' . $name;
        $html = ob_get_clean();
    } catch (Throwable $error) {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
        throw $error;
    }
    echo $html;
}
