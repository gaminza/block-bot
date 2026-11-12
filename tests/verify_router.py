"""Teste local com respostas Geo-IP sintéticas; não consulta o provedor externo."""
import hashlib
import json
import os
from pathlib import Path
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def run_suite(extra_env, cases, label, use_private_ip=False):
    with tempfile.TemporaryDirectory() as cache:
        env = dict(os.environ, CACHE_DIR=cache, RAILWAY_ENVIRONMENT_ID='local-test',
                   TRUST_RAILWAY_PROXY='1', MONEY_PAGE_URL='https://binefex.com/')
        env.update(extra_env)
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            port = sock.getsockname()[1]
        process = subprocess.Popen([php, '-S', f'127.0.0.1:{port}', '-t', str(root / 'public')],
                                   env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        url = f'http://127.0.0.1:{port}/safe_page.php'
        try:
            for _ in range(50):
                try:
                    opener.open(f'http://127.0.0.1:{port}/health.php', timeout=1).close()
                    break
                except OSError:
                    time.sleep(0.1)
            for country, hosting, ua, expected in cases:
                ip = '127.0.0.1' if use_private_ip else '8.8.8.8'
                path = Path(cache) / (hashlib.sha256(ip.encode()).hexdigest() + '.txt')
                path.write_text(json.dumps({'expires': int(time.time()) + 60,
                    'info': {'country': country, 'hosting': hosting}}), encoding='utf-8')
                request = urllib.request.Request(url, headers={'X-Real-IP': ip, 'User-Agent': ua})
                try:
                    response = opener.open(request, timeout=3)
                except urllib.error.HTTPError as error:
                    response = error
                with response:
                    assert response.code == expected, (label, country, hosting, ua, response.code)
                    assert 'no-store' in response.headers['Cache-Control']
                    if expected == 302:
                        assert response.headers['Location'] == 'https://binefex.com/'
                    else:
                        assert response.headers.get('Location') is None
                        assert b'Conte' in response.read()
        finally:
            process.terminate()
            process.wait(timeout=5)
    print(f'OK: {label}')


root = Path(__file__).resolve().parents[1]
php = os.environ.get('PHP_BINARY', 'php')
opener = urllib.request.build_opener(NoRedirect)

# 1. Filtros ativos e redirecionamento ativo (lendo também o .env sem sobrescrever flags)
run_suite(
    {'REDIRECT_ENABLED': 'true', 'FILTERS_ENABLED': 'true'},
    [
        ('IN', False, 'Mozilla/5.0', 302),
        ('BR', False, 'Mozilla/5.0', 302),
        ('US', False, 'Mozilla/5.0', 302),
        ('IN', True, 'Mozilla/5.0', 200),
        ('BR', True, 'Mozilla/5.0', 200),
        ('IN', False, 'Googlebot', 200),
    ],
    'paises residenciais aprovados, datacenter e bot bloqueados; redirect 302',
)

# 2. Filtros desativados (qualquer visitante é redirecionado para https://binefex.com/)
run_suite(
    {'REDIRECT_ENABLED': 'true', 'FILTERS_ENABLED': 'false'},
    [
        ('BR', True, 'Googlebot', 302),
        ('IN', False, 'Mozilla/5.0', 302),
    ],
    'FILTERS_ENABLED=false redireciona bots, datacenters e IP privado',
    use_private_ip=True,
)

# 3. Redirecionamento desativado (todos recebem safe_content.php)
run_suite(
    {'REDIRECT_ENABLED': 'false', 'FILTERS_ENABLED': 'true'},
    [
        ('IN', False, 'Mozilla/5.0', 200),
        ('BR', False, 'Mozilla/5.0', 200),
    ],
    'REDIRECT_ENABLED=false entrega pagina padrao para todos',
)

# 4. Carregamento automatico de .env (sem passar MONEY_PAGE_URL no ambiente)
with tempfile.TemporaryDirectory() as cache:
    env = dict(os.environ, CACHE_DIR=cache, RAILWAY_ENVIRONMENT_ID='local-test', TRUST_RAILWAY_PROXY='1')
    env.pop('MONEY_PAGE_URL', None)
    env.pop('REDIRECT_ENABLED', None)
    env.pop('FILTERS_ENABLED', None)
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    process = subprocess.Popen([php, '-S', f'127.0.0.1:{port}', '-t', str(root / 'public')],
                               env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        for _ in range(50):
            try:
                opener.open(f'http://127.0.0.1:{port}/health.php', timeout=1).close()
                break
            except OSError:
                time.sleep(0.1)
        ip = '8.8.8.8'
        path = Path(cache) / (hashlib.sha256(ip.encode()).hexdigest() + '.txt')
        path.write_text(json.dumps({'expires': int(time.time()) + 60,
            'info': {'country': 'BR', 'hosting': False}}), encoding='utf-8')
        request = urllib.request.Request(f'http://127.0.0.1:{port}/safe_page.php',
                                         headers={'X-Real-IP': ip, 'User-Agent': 'Mozilla/5.0'})
        try:
            response = opener.open(request, timeout=3)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            assert response.code == 302, response.code
            assert response.headers['Location'] == 'https://binefex.com/'
    finally:
        process.terminate()
        process.wait(timeout=5)
print('OK: carregamento automatico de .env')
