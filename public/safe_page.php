<?php
declare(strict_types=1);

// Único ponto público de entrada. Não confiar em X-Forwarded-For enviado pelo cliente.
ini_set('display_errors', '0');
header_remove('X-Powered-By');
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

require dirname(__DIR__) . '/src/router.php';
loadEnvFile(dirname(__DIR__) . '/.env');

try {
    $redirectEnabled = envFlag('REDIRECT_ENABLED', true);
    $filtersEnabled = envFlag('FILTERS_ENABLED', true);
    $allowed = false;

    if ($redirectEnabled) {
        if (!$filtersEnabled) {
            $allowed = true;
        } else {
            $ip = clientIp();
            $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
                && !preg_match('/Googlebot|AdsBot|facebookexternalhit|Bingbot/i', $ua)) {
                $info = lookupIp($ip);
                // Hosting inclui provedores de nuvem; origem desconhecida recebe a página padrão.
                $allowed = $info !== null && $info['hosting'] === false;
            }
        }
    }

    // Destino definido somente no servidor, nunca por parâmetro da requisição.
    $rawDestination = getenv('MONEY_PAGE_URL');
    $destination = is_string($rawDestination) ? trim($rawDestination) : '';
    if ($allowed && in_array($destination, ['https://binefex.com/', 'https://binefex.com'], true)) {
        header('Location: ' . $destination, true, 302);
        exit;
    }
    renderPage('safe_content.php');
} catch (Throwable $error) {
    // Não registrar mensagens que possam conter caminhos ou dados da requisição.
    error_log('Traffic router: internal failure');
    http_response_code(503);
    echo '<!doctype html><html lang="pt-BR"><meta charset="utf-8"><title>Indisponível</title><p>Serviço temporariamente indisponível.</p></html>';
}
