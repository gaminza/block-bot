# Roteamento PHP

## Destino atual

Visitantes aprovados agora recebem redirecionamento HTTP 302 para https://binefex.com/. Configure `MONEY_PAGE_URL=https://binefex.com/` no ambiente do servidor ou no arquivo `.env` na raiz do projeto (o `.env` é ignorado no Git e no deploy da Railway via `.gitignore`/`.railwayignore`, então na Railway configure também nas variáveis do serviço).

Variáveis de controle disponíveis (`.env` ou ambiente do servidor):
- `MONEY_PAGE_URL=https://binefex.com/`: destino permitido do redirecionamento 302. Se ausente ou inválido, entrega o conteúdo padrão.
- `REDIRECT_ENABLED=true`: ativa (`true`) ou desativa (`false`) o redirecionamento. Com `false`, todos os visitantes recebem o conteúdo padrão (`safe_content.php`).
- `FILTERS_ENABLED=true`: ativa (`true`) ou desativa (`false`) os filtros (IP público, bot User-Agent e datacenter). Com `false` (e `REDIRECT_ENABLED=true`), os filtros são ignorados e qualquer visitante é redirecionado para `https://binefex.com/`.

Este comportamento substitui a entrega interna descrita na implementação original abaixo. Os demais filtros e o cache permanecem ativos quando `FILTERS_ENABLED=true`. O endereço é configuração de servidor, mas fica visível ao navegador quando ocorre o redirecionamento.

## Railway

O projeto inclui composer.json para detecção PHP pelo Railpack, configuração Railway com healthcheck em /health.php e php.ini de produção. Na Railway, defina RAILPACK_PHP_ROOT_DIR=/app/public, TRUST_RAILWAY_PROXY=1 e CACHE_DIR=/app/var/cache. O modo TRUST_RAILWAY_PROXY só deve ser ativado quando o serviço recebe tráfego pelo ingresso HTTP da Railway, que fornece X-Real-IP; não exponha a mesma porta por ingresso TCP direto. Localmente os cabeçalhos de proxy são ignorados.

Para manter o cache entre deploys, monte um volume em /app/var/cache e garanta escrita pelo processo PHP. Sem volume, o cache funciona no disco temporário e será recriado após substituições do contêiner. Não é necessário usar o servidor PHP de desenvolvimento: Railpack configura FrankenPHP. IPAPI_IS_KEY é opcional e deve ser configurada como variável na Railway, nunca versionada. O domínio público deve apontar para a porta do servidor gerenciado pelo Railpack.

Requer PHP 8.1+ com cURL. Configure a raiz pública do servidor exclusivamente como `public/`. Dê ao usuário do PHP permissão de escrita em `var/cache/`. Templates e cache ficam fora da raiz pública. Opcionalmente configure `IPAPI_IS_KEY` no ambiente do processo PHP.

Acesse `/safe_page.php` ou `/`. O roteador mantém a URL da requisição e responde com o template selecionado. Os casos recusados recebem o conteúdo padrão diretamente, evitando ciclos de redirecionamento na própria safe_page.php. Edite os dois arquivos em `templates/` para colocar o conteúdo real.

Ordem (com `REDIRECT_ENABLED=true` e `FILTERS_ENABLED=true`): User-Agent conhecido ou IP não público → conteúdo padrão; classificação de datacenter ou falha na API → conteúdo padrão; demais → redirecionamento/money_page.php (sem restrição de país). A classificação remota de datacenter e país é obtida numa única consulta ao ipapi.is, serviço similar ao ipapi.co. O cache guarda apenas classificação e país, usando hash do IP no nome. TTL positivo: 24 horas; falhas: 60 segundos. Locks evitam consultas concorrentes; enquanto uma consulta está em andamento, outras requisições recebem conteúdo padrão.

O conteúdo PHP é executado com `require` dentro de `ob_start()`. `file_get_contents` de um PHP local retornaria seu código-fonte, e uma chamada HTTP ao próprio servidor adicionaria latência e risco de recursão. cURL é utilizado para a consulta externa. Não há JavaScript, meta refresh ou redirecionamento no cliente.

Em produção, configure `display_errors=Off` e `expose_php=Off` no PHP e desative páginas de erro detalhadas, listagem de diretórios e cabeçalhos de versão no servidor web. O script remove X-Powered-By, mas não controla cabeçalhos inseridos por proxies ou pelo servidor. Desative cache compartilhado/CDN para essas rotas; a resposta usa private/no-store. Atrás de proxy, configure no servidor a restauração de REMOTE_ADDR apenas para proxies explicitamente confiáveis. Nunca aceite X-Forwarded-For diretamente de qualquer cliente.

User-Agent é falsificável e Geo-IP/classificação de hospedagem podem errar; isto não é autenticação. O IP é transmitido ao provedor externo. Para limitar uso de disco, remova periodicamente arquivos de cache expirados com uma rotina administrativa; não remova locks enquanto houver requisições ativas. Aplique limites de requisições no servidor para controlar consultas de IPs inéditos.

Validação antes de publicar: execute `php -l` nos arquivos PHP. Confira User-Agents bloqueados, IP inválido, IP residencial de qualquer país, datacenter/hosting, API indisponível, cache repetido, `FILTERS_ENABLED=false` e `REDIRECT_ENABLED=false`. As páginas incluídas devem produzir somente HTML e não alterar cabeçalhos, redirecionar ou chamar exit.
