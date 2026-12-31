# Instalador de inventário (GLPI)

Plugin do GLPI 11/12 que entrega ao instalador do GLPI Agent o cliente OAuth de inventário do bloco certo, depois que um técnico autenticado aprova a máquina. Substitui o portal separado do projeto `instalador-inventario-glpi`.

Estado: **esqueleto**. O núcleo tem testes (`php tests/core.php`); controllers, templates e instalação ainda não foram executados em um GLPI.

## Fluxo

1. O instalador chama `POST /plugins/instaladorinventarioplugin/api/requests` com o nome e o UUID do computador e recebe um código curto e uma chave de dispositivo (guardada só em memória, no banco só o hash).
2. O técnico abre **Configurar > Instalador do inventário** (ou o atalho em outro menu disponível) e informa o código temporário. Também pode usar `/plugins/instaladorinventarioplugin/aprove?codigo=XXXXX-XXXXX`. Confere nome e IP do computador e escolhe área e bloco.
3. O instalador consulta `POST /plugins/instaladorinventarioplugin/api/claim` com a chave do dispositivo no JSON (`device`) ou no cabeçalho `Authorization: Bearer <chave>` até receber `200` com `server`, `tag`, `client_id` e `client_secret`.

## Segurança das rotas públicas

- Só existem duas rotas sem login; nenhuma entrega credencial sem aprovação prévia.
- A entrega exige a chave longa do dispositivo; o código curto só serve para o técnico conferir a máquina.
- Uso único: a entrega marca a solicitação em um `UPDATE` atômico; a segunda tentativa recebe `410`. A solicitação entregue fica guardada para mostrar na aba do computador quem aprovou.
- A autorização é reavaliada na entrega (perfil ou bloco revogado, técnico que aprovou desativado ou sem aquele perfil, cliente inativo ou sem o escopo exclusivo `inventory` nega o envio).
- A permissão vale por perfil, em qualquer entidade em que o usuário o tenha. Para separar equipes, use perfis distintos para cada uma.
- Só são elegíveis clientes OAuth ativos cujo único escopo é `inventory` (o cliente do SSO nunca é entregue).
- As credenciais são lidas do GLPI só no momento da entrega e não são gravadas pelo plugin.
- Fila com teto total e por origem, limite de frequência nas duas rotas (ver **Limites**) e limite de consultas de código por técnico.
- Interruptor "Aceitar solicitações" desligado por padrão. Log sem segredos (ver [Log](#log)).
- Recomendado: `allowed_ips` nos clientes OAuth, um cliente por bloco e as proteções de infraestrutura abaixo.

## Inventário sem aprovação

O id e o secret do cliente OAuth são os mesmos em todos os computadores do bloco e não mostram se a instalação foi aprovada. Por isso o plugin confere cada inventário que um agente envia:

- o computador que já está no GLPI continua entrando, tenha ou não uma aprovação registrada. O nome sozinho não basta: o agente, o UUID ou o número de série também precisa ser o mesmo;
- o computador novo precisa de uma aprovação do instalador com o mesmo nome e o mesmo UUID, dentro do **Prazo para o primeiro inventário** (7 dias por padrão, em [Limites](#limites)). Cada aprovação vale para um computador. Se a solicitação veio sem o UUID (instalador antigo ou computador que não o informa), vale só o nome;
- o computador na lixeira ou excluído conta como novo. Para ele voltar, rode o instalador de novo e aprove o novo código.

Quem decide se o computador é novo são as regras de importação do GLPI, e o plugin confere no momento em que o GLPI vai criá-lo. Nas regras padrão, ele é o mesmo se o UUID e o número de série forem iguais aos cadastrados; sem número de série, vale o nome. Trocar memória, disco, processador ou placa de rede não faz dele um computador novo. Trocar a placa-mãe faz, e trocar o nome de um computador sem número de série também.

O que acontece com o computador novo sem aprovação depende da opção **Recusar o inventário de computador novo sem aprovação**, em **Geral**:

- desmarcada (padrão): o inventário é aceito, e o log registra `SEM APROVAÇÃO ACEITO`;
- marcada: o GLPI recusa o inventário e não cria o computador, e o log registra `SEM APROVAÇÃO RECUSADO`. O agente ainda aparece na lista de agentes do GLPI, sem computador.

Antes de marcar, deixe a opção desmarcada por um tempo e procure `SEM APROVAÇÃO` no log: aparecem os computadores que seriam recusados, como os que recebem o agente por outro meio (GPO, Intune, imagem pronta). O computador aceito nesse período passa a estar no GLPI e continua entrando depois; se ele não deveria estar lá, exclua-o.

Limites desta conferência:

- não vale para impressoras, equipamentos de rede e outros itens que não são computador, nem para as máquinas virtuais que o GLPI cria a partir do hospedeiro, nem para a importação de arquivo pela tela do GLPI;
- é um complemento: continue protegendo o id e o secret e preencha os IPs permitidos do cliente OAuth;
- com o plugin desativado, ou se a conferência falhar por um erro, o inventário é aceito. O erro vai para o log de erros do GLPI.

## Limites

Ajustáveis em **Configurar > Plugins > Instalador de inventário**, seção **Limites**, por quem tem o direito de configuração do GLPI. A instalação grava os valores padrão, e a atualização mantém os valores já ajustados. **Restaurar padrão** grava de novo os valores padrão. Valores fora da faixa são recusados. Cada alteração é registrada no [log](#log) com data, usuário, valor anterior e valor novo. Uma *origem* é um endereço IPv4 ou uma rede IPv6 /64.

| Parâmetro | Padrão | Faixa |
|---|---|---|
| Limite de solicitações pendentes | 2000 | 10–20000 |
| Solicitações pendentes por origem | 2000 | 1–20000 (até o limite total) |
| Novas solicitações por origem no período | 20 | 1–5000 |
| Período das novas solicitações (min) | 10 | 1–60 |
| Consultas por origem a cada minuto | 120 | 20–10000 |
| Consultas de código por técnico a cada minuto | 30 | 5–600 |
| Validade da solicitação (min) | 10 | 5–60 |
| Prazo para o primeiro inventário (dias) | 7 | 1–90 |

**Dimensionamento com NAT ou instalação em massa:** para N computadores atrás de um mesmo endereço, use pendentes por origem ≥ N, novas solicitações ≥ 1,5 × N e consultas por minuto ≥ 12 × N, e o total acima da soma dos lotes simultâneos. A aprovação é individual: se não der para aprovar N dentro da validade, aumente a validade ou divida em lotes.

Respostas recusadas: `429` com `Retry-After` e `reason` (`rate_limit`, `origin_queue_full`, `queue_full` ou `busy`). O instalador espera e tenta de novo até três vezes. Solicitações expiradas não contam para os limites; são mantidas por 1 hora, só para informar o motivo ao técnico, e depois apagadas. A criação usa uma trava nomeada do MariaDB/MySQL (`GET_LOCK`), que vale para um servidor de banco; em cluster com várias escritas (Galera) o teto pode ser excedido por poucas unidades. Cada recusa é registrada no máximo uma vez a cada 10 minutos por origem e motivo.

### Proxy reverso e infraestrutura

O plugin usa o endereço que o GLPI informa para a requisição e não lê cabeçalhos enviados pelo cliente. Atrás de um proxy reverso, todos os computadores aparecem com o endereço do proxy e dividem os mesmos limites, a menos que o endereço real seja restaurado:

- GLPI 11: no servidor web, com [`mod_remoteip`](https://httpd.apache.org/docs/2.4/mod/mod_remoteip.html) (Apache) ou [`realip`](https://nginx.org/en/docs/http/ngx_http_realip_module.html) (Nginx), confiando somente no endereço do proxy.
- GLPI 12: também há `GLPI_TRUSTED_REVERSE_PROXIES` ([Symfony: proxies confiáveis](https://symfony.com/doc/current/deployment/proxies.html)).

Complementos recomendados, fora do plugin: [`limit_req`](https://nginx.org/en/docs/http/ngx_http_limit_req_module.html) ou equivalente em `/plugins/instaladorinventarioplugin/api/` (com rajada compatível com o maior lote), limite de conexões e monitoramento do log. Os limites do plugin complementam, e não substituem, os limites do proxy. A aprovação do técnico continua obrigatória.

## Log

O arquivo `files/_log/instaladorinventarioplugin.log` guarda o histórico das instalações e das mudanças na administração. Cada registro é uma frase, com o nome e, entre parênteses, o id:

```text
Solicitação 57 CRIADA pelo computador PC-EXEMPLO, IP 192.0.2.10. Aguarda aprovação até 29/12/2026 01:38:35.
Solicitação 57 APROVADA por Maria Silva (login maria.silva, id 10), perfil Técnico (id 15). Bloco: STI / Bloco BB (id 1). Computador: PC-EXEMPLO, IP 192.0.2.10.
Solicitação 57 ENTREGUE ao computador PC-EXEMPLO, IP 192.0.2.10, que recebeu a configuração do agente. Bloco: STI / Bloco BB (id 1). Aprovada por Maria Silva (login maria.silva, id 10), perfil Técnico (id 15).
Bloco STI / Bloco BB (id 1) ALTERADO por Maria Silva (login maria.silva, id 10): perfis liberados de "Técnico" para "Técnico, Supervisor".
```

- O computador novo sem aprovação é registrado no máximo uma vez a cada 10 minutos: `Inventário SEM APROVAÇÃO RECUSADO. O computador PC-EXEMPLO, IP 192.0.2.10, não está no GLPI e não foi aprovado pelo instalador.` O fim da frase diz o motivo: o nome nunca foi aprovado, o código passou do prazo ou já foi usado, o código é de outro computador com o mesmo nome (UUID diferente), o inventário veio sem UUID ou o computador está na lixeira (ver [Inventário sem aprovação](#inventário-sem-aprovação)).
- Também são registradas as solicitações recusadas (com o motivo), excluídas e expiradas, e as chamadas do instalador recusadas.
- O número da solicitação liga o pedido, a aprovação e a entrega. Para ver tudo de uma instalação, procure por `Solicitação 57 `.
- A solicitação expirada é registrada quando é apagada, 1 hora ou mais depois do prazo; a frase traz a data em que ela expirou.
- O instalador não informa quem está usando o computador: o log mostra o computador e o IP de quem pediu e o técnico que aprovou.
- O log nunca contém o secret, a chave do dispositivo nem o código de aprovação (o código já usado aparece só na aba do computador), mas contém nome e login de pessoas. O plugin não apaga registros antigos; a ação automática `circularlogs` do GLPI, desativada por padrão, arquiva e apaga todos os arquivos de log do GLPI.

## Atualização

Copie a nova versão sobre `plugins/instaladorinventarioplugin` e use **Atualizar** em Configurar > Plugins. A atualização acrescenta colunas às tabelas de solicitações e de blocos e preserva blocos, permissões e configuração. Desinstalar o plugin apaga as solicitações e as aprovações; as abas passam a mostrar "Sem aprovação registrada". Na 1.2.0 a etiqueta e a chave da área deixam de existir: cada bloco passa a ser identificado pelo id e fica só com a área e o bloco. A atualização:

- dá a cada área o nome que a tela de aprovação já mostrava;
- acrescenta a etiqueta antiga entre parênteses a um bloco cuja área e nome se repetem;
- guarda a etiqueta antiga, para que os computadores já instalados continuem casando com as regras e com a aba do computador;
- dá um id novo ao bloco cujo id seja igual à etiqueta antiga numérica de outro bloco, e faz os próximos ids começarem depois da maior etiqueta numérica, para que uma tag nunca aponte para dois blocos;
- remove as permissões e as solicitações aprovadas de blocos que não existem mais.

Atualize o plugin antes de distribuir instaladores novos; instaladores anteriores continuam funcionando, mas não repetem uma solicitação recusada, esperam no máximo 10 minutos e consultam cerca de 20 vezes por minuto (considere isso no limite de consultas).

## Configuração

O repositório se chama `instalador-inventario-plugin`, mas a pasta no GLPI deve ser `plugins/instaladorinventarioplugin`: a chave do plugin aceita apenas letras e números. Instale e ative o plugin pelo GLPI. A nova chave usa tabelas próprias; blocos, permissões e configuração de instalações anteriores não são migrados automaticamente.

Configurar > Plugins > Instalador de inventário (exige o direito de configuração do GLPI):

1. Cadastre cada bloco: a **Área** (por exemplo, `STI`), o **Bloco** (`Bloco BB`) e o cliente OAuth correspondente. O técnico escolhe a área e depois o bloco na tela de aprovação, no momento de instalar o agente. Não pode haver dois blocos com a mesma área e o mesmo nome. Para setores sem blocos, cadastre um bloco só na área; ele já vem escolhido na aprovação.
   - O instalador grava no agente, como etiqueta de inventário, o id do bloco. Por isso, renomear a área ou o bloco não exige reinstalar os computadores.
   - O **+** ao lado do cliente OAuth abre o formulário de cliente OAuth do GLPI num modal. Exige o direito de criar clientes OAuth. Para o cliente aparecer na lista, ele precisa estar ativo, com o grant "Client credentials" e só o escopo `inventory`.
   - **Entidade** e **Localização** são opcionais. Cada uma vira uma regra do GLPI com o critério "Etiqueta de inventário" igual ao id do bloco (ou à etiqueta antiga, em blocos criados antes da 1.2.0):
     - a entidade, em Regras para atribuir entidade;
     - a localização, em Regras de localização.

     As regras ficam no topo da lista. O plugin as recria ao salvar o bloco e as remove junto com ele, então alterações feitas direto nessas regras se perdem. Exige o direito de alterar essas regras.
   - **Perfis autorizados**: os perfis que podem aprovar instalações no bloco. Os perfis Super-Admin do GLPI (centrais que podem alterar perfis) aprovam em todos os blocos e não podem ser removidos.
2. Ative o interruptor.

O computador cujo agente envia a etiqueta de um bloco ganha a aba **Instalador do inventário**. Ela mostra a área, o bloco, o cliente OAuth, os IPs permitidos do cliente e a entidade e a localização das regras. Mostra também quem aprovou a instalação mais recente, quando, o número da solicitação (o mesmo do log) e o código usado. Esse código não serve para outra instalação. Computadores instalados antes desta versão mostram "Sem aprovação registrada".

O atalho de aprovação aparece na interface central quando o perfil ativo tem pelo menos um bloco ativo liberado. Não dá acesso à administração do plugin. Esses perfis também veem a lista de instalações pendentes e podem excluir solicitações. A lista mostra todas as pendentes, porque o bloco só é escolhido na aprovação; ao aprovar, o técnico só escolhe entre os blocos liberados para o perfil dele.

Se o IP do computador não estiver entre os IPs permitidos do cliente OAuth do bloco escolhido, a aprovação é recusada: o técnico vê o motivo, a solicitação é excluída e o instalador para. O GLPI recusaria o inventário desse computador de qualquer forma. O IP conferido é o da consulta mais recente do instalador, feita a cada poucos segundos: quem desligar a VPN com o código na tela não precisa gerar outro. Se o cliente OAuth do bloco estiver inexistente, inativo ou sem o grant "Client credentials", a aprovação também é recusada, mas a solicitação continua pendente para outro bloco ou para depois do ajuste.

## Empacotamento e releases

O `plugin.xml` contém os metadados do catálogo do GLPI, incluindo o ícone `logo.png` e as versões disponíveis.

As Actions do workflow são fixadas por SHA de commit, com a versão em comentário. Para atualizar uma delas, confira a release no repositório oficial, obtenha o SHA com `gh api repos/<dono>/<action>/commits/<tag> --jq .sha` e revise o diff entre as versões ([GitHub: uso seguro](https://docs.github.com/en/actions/reference/security/secure-use#using-third-party-actions)).

Para publicar uma release, envie a tag do commit revisado (por exemplo, `v1.0.0`). O GitHub Actions usa a tag para atualizar `setup.php` e `plugin.xml`, faz o commit `chore: auto-bump version to 1.0.0` na branch `chore/bump-v1.0.0`, move a tag para esse commit e abre um PR para a `main`; depois roda o lint e os testes e publica `glpi-instaladorinventarioplugin-v1.0.0.zip`. Não é preciso alterar a versão manualmente antes de criar a tag. Faça o merge do PR de versão depois da release. Tags com sufixo (por exemplo, `v1.0.0-hom`) geram pré-releases e também abrem o PR de versão. O repositório precisa permitir que o GitHub Actions crie pull requests (Settings > Actions > General).

Para instalar manualmente, baixe o ZIP da release, extraia a pasta `instaladorinventarioplugin` em `plugins/` e instale/ative pelo GLPI. A release no GitHub não cadastra o plugin automaticamente no catálogo do GLPI.

