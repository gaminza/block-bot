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

try {
    $ip = clientIp();
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    $allowed = false;
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
        && !preg_match('/Googlebot|AdsBot|facebookexternalhit|Bingbot/i', $ua)) {
        $info = lookupIp($ip);
        // Hosting inclui provedores de nuvem; origem desconhecida recebe a página padrão.
        $allowed = $info !== null
            && $info['hosting'] === false
            && $info['country'] === 'IN';
    }
    renderPage($allowed ? 'money_page.php' : 'safe_content.php');
} catch (Throwable $error) {
    // Não registrar mensagens que possam conter caminhos ou dados da requisição.
    error_log('Traffic router: internal failure');
    http_response_code(503);
    echo '<!doctype html><html lang="pt-BR"><meta charset="utf-8"><title>Indisponível</title><p>Serviço temporariamente indisponível.</p></html>';
}
