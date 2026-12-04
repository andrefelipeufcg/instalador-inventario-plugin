# Instalador de inventário (GLPI)

Plugin do GLPI 11/12 que entrega ao instalador do GLPI Agent o cliente OAuth de inventário do bloco certo, depois que um técnico autenticado aprova a máquina. Substitui o portal separado do projeto `instalador-inventario-glpi`.

Estado: **esqueleto**. O núcleo tem testes (`php tests/core.php`); controllers, templates e instalação ainda não foram executados em um GLPI.

## Fluxo

1. O instalador chama `POST /plugins/instaladorinventarioplugin/api/requests` e recebe um código curto e uma chave de dispositivo (guardada só em memória, no banco só o hash).
2. O técnico abre **Configurar > Instalador do inventário** (ou o atalho em outro menu disponível) e informa o código temporário. Também pode usar `/plugins/instaladorinventarioplugin/aprove?codigo=XXXXX-XXXXX`. Confere nome e IP do computador e escolhe área e bloco.
3. O instalador consulta `POST /plugins/instaladorinventarioplugin/api/claim` com a chave do dispositivo no JSON (`device`) ou no cabeçalho `Authorization: Bearer <chave>` até receber `200` com `server`, `tag`, `client_id` e `client_secret`.

## Segurança das rotas públicas

- Só existem duas rotas sem login; nenhuma entrega credencial sem aprovação prévia.
- A entrega exige a chave longa do dispositivo; o código curto só serve para o técnico conferir a máquina.
- Uso único: ler e apagar a solicitação acontece em um `DELETE` atômico; a segunda tentativa recebe `410`.
- A autorização é reavaliada na entrega (perfil ou bloco revogado, cliente inativo ou sem o escopo exclusivo `inventory` nega o envio).
- Só são elegíveis clientes OAuth ativos cujo único escopo é `inventory` (o cliente do SSO nunca é entregue).
- O secret é decifrado com `GLPIKey` só no momento da entrega; nada é copiado nem registrado.
- Validade de 10 minutos, no máximo 2000 solicitações pendentes, limite por IP (20 criações/10 min, 120 consultas/min) e limite de consultas de código por técnico.
- Interruptor "Aceitar solicitações" desligado por padrão. Log em `files/_log/instaladorinventarioplugin.log` sem segredos.
- Recomendado: `allowed_ips` nos clientes OAuth, um cliente por bloco e `limit_req` no proxy para `/plugins/instaladorinventarioplugin/api/`.

## Configuração

O repositório se chama `instalador-inventario-plugin`, mas a pasta no GLPI deve ser `plugins/instaladorinventarioplugin`: a chave do plugin aceita apenas letras e números. Instale e ative o plugin pelo GLPI. A nova chave usa tabelas próprias; blocos, permissões e configuração de instalações anteriores não são migrados automaticamente.

Configurar > Plugins > Instalador de inventário (exige o direito de configuração do GLPI):

1. Cadastre cada bloco: etiqueta (`STI-AA`), área, rótulos e o cliente OAuth correspondente. Para setores sem blocos, use a mesma etiqueta e área (`CFP`).
2. Libere os perfis que podem autorizar cada bloco.
3. Ative o interruptor.

O atalho de aprovação aparece na interface central quando o perfil ativo tem pelo menos um bloco ativo liberado. Não dá acesso à administração do plugin. A fila global e a exclusão de solicitações continuam restritas a perfis que também podem atualizar a configuração do GLPI.

## Empacotamento e releases

O `plugin.xml` contém os metadados do catálogo do GLPI, incluindo o ícone `logo.png` e as versões disponíveis.

Para publicar uma release, envie a tag do commit revisado (por exemplo, `v1.0.0`). O GitHub Actions roda o lint e os testes, usa a tag para atualizar `setup.php` e `plugin.xml` na cópia empacotada e publica `glpi-instaladorinventarioplugin-v1.0.0.zip`. Não é preciso alterar a versão manualmente antes de criar a tag. Tags com sufixo geram pré-releases. O workflow não altera a branch, não cria commits e não move tags.

Para instalar manualmente, baixe o ZIP da release, extraia a pasta `instaladorinventarioplugin` em `plugins/` e instale/ative pelo GLPI. A release no GitHub não cadastra o plugin automaticamente no catálogo do GLPI.

## Pendências

- Instalar e testar em um GLPI (homologação): rotas, templates e proteção CSRF. As rotas `/api/` são registradas como sem estado (`SessionManager::registerPluginStatelessPath`), o que dispensa sessão e token CSRF no GLPI 11 e 12.
- Gerar o executável com `PROVISIONING_URL=https://host/plugins/instaladorinventarioplugin` e com suporte à rota `/aprove`. Executáveis já publicados com outro endereço não passam a usar o novo plugin automaticamente.
- Confirmar o redirecionamento de volta para `/aprove?codigo=...` depois do login (SSO Google).
- Traduções, LICENSE e testes de integração.
