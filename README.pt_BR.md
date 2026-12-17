# Statusboard — Quadro de Avisos de Indisponibilidade e Manutenções para GLPI 12

Plugin desenvolvido especificamente para **GLPI 12** (PHP 8.3+, Symfony Controllers, Twig/Tabler) que adiciona um **Quadro de Avisos de Indisponibilidade e Manutenções Programadas** integrado em tempo real às **Categorias ITIL (`ITILCategory`)** na abertura de chamados e formulários nativos.

---

## 1. Visão Geral

Em incidentes massivos (queda de ERP, link de internet, e-mail, Windchill, etc.) ou janelas de manutenção programada, o Service Desk costuma receber dezenas de chamados duplicados. O **Statusboard** resolve esse problema oferecendo:

- **Transparência proativa** via Quadro de Avisos interno, card na página inicial (Central e Self-Service), banner global para incidentes críticos e Painel Público / Modo TV NOC;
- **Alerta contextual em pop-up centralizado** no exato momento em que o usuário seleciona uma categoria afetada (ou uma subcategoria filha dela) ao abrir um chamado ou preencher um formulário nativo do GLPI 12;
- **Deflexão inteligente de chamados**, permitindo configurar por aviso se o alerta será *informativo*, se *exigirá confirmação de ciência* ou se *bloqueará temporariamente* a abertura naquela categoria (com permissão de bypass para técnicos), além do botão **"Me avise quando normalizar"**.

---

## 2. Funcionalidades

### Gestão de Avisos
- **Tipos de aviso**: *Indisponibilidade*, *Degradação / Lentidão*, *Manutenção Programada* e *Informativo*.
- **Severidades**: *Baixa*, *Média*, *Alta* e *Crítica* (com cores, ícones e ordenação automática por prioridade).
- **Ciclo de vida**: *Rascunho*, *Agendado*, *Ativo*, *Resolvido / Normalizado* e *Cancelado*.
- **Janela de vigência**: data/hora de início, previsão de retorno (ETA), aviso prévio em minutos antes de manutenções agendadas e opção de **resolução automática ao atingir a data de término (via CronTask)**.
- **Multi-entidade e Localização**: respeita `entities_id`, `is_recursive` e filtro opcional por `Location`.

### Vínculo com Categorias ITIL e Pop-up na Abertura de Chamado
- **Seleção múltipla de categorias ITIL** diretamente no formulário principal do aviso (criação e edição), sincronizada com a aba **Categorias Afetadas** (e visível também em uma aba dentro da própria `ITILCategory`).
- **Propagação para subcategorias filhas**: vincular uma categoria pai (ex.: `Sistemas > ERP`) dispara o alerta automaticamente para todas as subcategorias filhas (`Sistemas > ERP > Financeiro`).
- **Pop-up modal centralizado (padrão visual GLPI 12 / Tabler Auror)** funcionando em:
  - Interface Padrão (`front/ticket.form.php`);
  - Interface Simplificada / Self-Service (`front/helpdesk.public.php`);
  - **Formulários nativos do GLPI 12** (`/Form/Render/{id}`) que possuem perguntas do tipo `QuestionTypeItemDropdown` apontando para `ITILCategory`.
- **Comportamento configurável individualmente por aviso** (validado no **frontend** e também no **backend** via `Hooks::PRE_ITEM_ADD`):
  - **Apenas informativo**: exibe o pop-up e permite continuar normalmente;
  - **Exigir confirmação**: exige marcar o checkbox de ciência no pop-up para liberar o envio do chamado;
  - **Bloquear abertura**: desabilita o envio na categoria afetada enquanto o aviso estiver ativo (usuários com direito de *Bypass* podem prosseguir normalmente).
- **Pílula discreta pós-fechamento**: após fechar o pop-up, permanece uma linha compacta abaixo do campo Categoria com botão **"Ver alerta"** para reabrir o modal a qualquer momento.

### Vínculo com Incidente / Problema / Mudança Pai (Opcional)
- Permite associar o aviso a um `Ticket`, `Problem` ou `Change` principal do GLPI.
- Com a opção **"Vincular automaticamente novos chamados ao Ticket pai"** marcada, qualquer chamado aberto na categoria afetada durante o incidente é vinculado automaticamente (`Ticket_Ticket`) ao chamado principal, facilitando o acompanhamento e o fechamento em massa.

### Timeline, Inscrições e Notificações
- **Timeline de Atualizações**: publicação cronológica de estágios (*Investigando*, *Causa Identificada*, *Em Monitoramento*, *Atualização*, *Resolvido / Normalizado*). Ao publicar uma atualização com status *Resolvido*, o aviso pai é encerrado automaticamente e os inscritos são notificados.
- **"Me avise quando normalizar"**: inscrição com 1 clique para usuários autenticados (no pop-up, na Home ou no Quadro de Avisos) ou por e-mail no Painel Público.
- **Notificações nativas do GLPI**: integração com `NotificationTargetNotice`, template padrão de e-mail e fila `QueuedNotification` sem duplicidade de envio (`notified_at`).

### Pontos de Visibilidade e Relatórios Gerenciais
- **Menu nativo no perfil Self-Service**: adiciona **Quadro de Avisos** diretamente na barra superior do `/Helpdesk` (ao lado de *FAQ*) via hook oficial `Hooks::REDEFINE_MENUS` (100% isolado no plugin, sem modificar o núcleo do GLPI), com badge vermelho automático quando houver avisos ativos.
- **Quadro de Avisos interno** (`/plugins/statusboard/board`): banner de saúde geral, contadores (Ativos / Programados / Resolvidos), filtros por texto/tipo/severidade, incidentes ativos com timeline e seções lado a lado de Manutenções Programadas e Histórico Recente.
- **Card na Página Inicial**:
  - Na Central técnica (`front/central.php`): largura adaptada à coluna de chamados (`col-xl-6`);
  - No Self-Service (`/Helpdesk`): largura alinhada aos 3 cards superiores (`col-12`).
- **Painel Público opcional** (`/plugins/statusboard/public/status`): desabilitado por padrão, ativável nas configurações com token opcional (`?token=...`).
- **Módulo de Relatórios (`/plugins/statusboard/reports`)** — exclusivo para `Super-Admin` e `Technician`:
  - Filtros por período (atalhos 7d, 30d, 90d, Este ano ou datas personalizadas), Categoria ITIL, Tipo e Status;
  - KPIs executivos: total de alertas, tempo total de indisponibilidade, **MTTR (tempo médio de resolução)**, **pessoas únicas que viram os alertas** (`glpi_plugin_statusboard_views`), total de exibições, **chamados abertos mesmo com alerta ativo**, **deflexão estimada (%)** e inscritos;
  - **Ranking de Indisponibilidade por Categoria ITIL** com horas indisponíveis, **disponibilidade estimada (% Uptime no período)**, MTTR e impacto por categoria;
  - Gráficos de distribuição por Tipo e Severidade;
  - **Exportação em CSV** (UTF-8 com BOM, compatível com Excel PT-BR — separado para *Avisos* e *Categorias*) e **Impressão / PDF** limpa.

### Métricas de Deflexão
- Contabiliza automaticamente **exibições do alerta na abertura** (`views_count`) vs. **chamados efetivamente abertos com o alerta ativo** (`tickets_opened_count`), exibindo a **taxa estimada de deflexão (%)** no formulário de edição do aviso.

---

## 3. Requisitos e Compatibilidade

| Componente | Requisito |
|---|---|
| **GLPI** | `12.0.0` até `12.9.99` |
| **PHP** | `>= 8.3` |
| **Banco de Dados** | MariaDB / MySQL (compatível com GLPI 12) |
| **Docker (testado)** | Imagem oficial `glpi/glpi:12.0.0` |

---

## 4. Instalação e Atualização

### 4.1 Instalação em Docker (`glpi/glpi:12.x`)

1. Extraia o `statusboard.zip` na pasta de plugins do host (ex.: `/opt/docker/<sua-instancia>/plugins/`), garantindo que o caminho final seja `plugins/statusboard/setup.php`:
   ```bash
   cd /opt/docker/<sua-instancia>/plugins
   unzip statusboard.zip
   rm statusboard.zip
   chown -R 33:33 statusboard
   ```
2. No `docker-compose.yml`, mapeie o volume do plugin para `/var/www/glpi/plugins/statusboard`:
   ```yaml
   services:
     glpi:
       volumes:
         - ./plugins/statusboard:/var/www/glpi/plugins/statusboard
   ```
3. Suba/aplique o container:
   ```bash
   docker compose up -d
   ```
4. Instale, ative e limpe o cache pelo CLI do GLPI:
   ```bash
   docker exec -it glpi bash -c "php /var/www/glpi/bin/console plugin:install statusboard && php /var/www/glpi/bin/console plugin:activate statusboard && php /var/www/glpi/bin/console cache:clear"
   ```
   *(Também é possível instalar e ativar pela interface web em **Configurar > Plug-ins**.)*

### 4.2 Atualização (sem perda de dados)

```bash
cd /opt/docker/<sua-instancia>/plugins && \
unzip -o statusboard.zip && rm statusboard.zip && \
chown -R 33:33 statusboard && \
docker exec -it glpi php /var/www/glpi/bin/console cache:clear
```

*(Caso queira reaplicar as permissões padrão nos perfis após uma atualização, rode também `php /var/www/glpi/bin/console plugin:install statusboard -f && php /var/www/glpi/bin/console plugin:activate statusboard`.)*

---

## 5. Permissões e Perfis

Gerenciável em **Administração > Perfis > [Perfil] > aba Quadro de Avisos**.

### Matriz Padrão Criada na Instalação

| Perfil | Visualizar Quadro e Alertas | Criar / Editar / Atualizar Avisos | Excluir / Purgar | Ignorar Bloqueio (Bypass) | Alterar Configurações Globais |
|---|:---:|:---:|:---:|:---:|:---:|
| **Super-Admin** | Sim | Sim | Sim | Sim | Sim |
| **Technician** | Sim | Sim | Lixeira | Sim | Não |
| **Observer** | Sim | Não | Não | Não | Não |
| **Self-Service** | Sim | Não | Não | Não | Não |
| **Outros perfis** (`Admin`, `Hotliner`, `Supervisor`, `Read-Only`, etc.) | Sim | Não | Não | Não | Não |

- O direito **Ignorar bloqueio de abertura de chamado** (`Profile::RIGHT_BYPASS_BLOCK = 128`) permite que técnicos e Super-Admins continuem abrindo chamados mesmo em categorias com aviso de bloqueio ativo (o pop-up informa claramente o *Modo Técnico (Bypass)*).
- Sessões já abertas no momento da instalação sincronizam automaticamente as permissões de leitura via `HookHandler::syncSessionRightIfMissing()`.

---

## 6. Guia Rápido de Operação

### Publicar um Novo Aviso
1. Acesse **Assistência > Quadro de Avisos** e clique em **+ Novo Aviso**.
2. Preencha **Nome** (título), **Tipo de aviso**, **Severidade**, **Status** (*Ativo* ou *Agendado*) e **Comportamento na abertura de chamado**.
3. Informe as datas (**Início** e **Previsão de retorno / ETA**). Se for uma manutenção futura, configure *Aviso prévio (minutos)* e opcionalmente *Resolver automaticamente (Cron)*.
4. Em **Categorias ITIL afetadas**, selecione uma ou mais categorias e marque **Propagar alerta para subcategorias filhas** se desejar cobrir toda a subárvore.
5. Escreva a orientação clara na **Descrição detalhada**, escolha onde o aviso aparecerá (Banner global, Home, Painel Público, Inscrições) e clique em **+ Adicionar**.

### Atualizar e Encerrar um Incidente
1. Abra o aviso e acesse a aba **Timeline de Atualizações**.
2. Publique o progresso (*Investigando* → *Causa Identificada* → *Em Monitoramento*).
3. Ao normalizar o serviço, publique uma atualização com estágio **Resolvido / Normalizado** (ou altere o status do aviso para *Resolvido*). O aviso sairá automaticamente da lista de ativos, moverá para o *Histórico Recente* e **enfileirará a notificação de normalização para todos os inscritos**.

### Configurar Automação (CronTask)
- Em **Configurar > Ações automáticas**, localize **Lifecycle** (`GlpiPlugin\Statusboard\Cron`), padrão a cada **5 minutos**.
- Ela ativa automaticamente avisos `Agendados` ao chegar na `date_start` e resolve automaticamente avisos `Ativos` marcados com *Resolver automaticamente* ao atingir `date_end`.

### Acessar Painel Público e Modo TV / NOC
- Habilite em **Configurar > Plug-ins > Quadro de Avisos (ícone de chave inglesa)**.
- Opcionalmente defina um **Token de acesso** para restringir as URLs públicas:
  - Painel Público: `/plugins/statusboard/public/status` (ou `?token=<seu_token>`)
  - Modo TV / NOC: `/plugins/statusboard/public/status?mode=tv` (ou `?mode=tv&token=<seu_token>`)

---

## 7. Arquitetura Técnica (GLPI 12)

### Fluxo Principal

```mermaid
flowchart LR
    U["Usuário (Ticket / Self-Service / Form Render)"] -->|Seleciona ITILCategory| JS["public/js/statusboard.js"]
    JS -->|GET /api/category-alerts/{id}| API["ApiController (STRATEGY_AUTHENTICATED)"]
    API -->|Resolve categoria + ancestrais| N["Notice::getActiveNoticesForCategory()"]
    N -->|Retorna avisos + comportamento| JS
    JS -->|Abre Modal Centralizado| U
    U -->|Me avise quando normalizar| SUB["POST /api/subscribe/{id}"]
    U -->|Submit do Chamado| HOOK["HookHandler::preItemAddTicket / itemAddTicket"]
    HOOK -->|Valida bloqueio / vincula Ticket pai| DB[(MySQL / MariaDB)]
```

### Rotas Symfony

| Rota | Controller | Estratégia Firewall | Descrição |
|---|---|---|---|
| `GET /plugins/statusboard/board` | `BoardController` | `STRATEGY_AUTHENTICATED` | Quadro de Avisos interno (Central e Self-Service) |
| `GET /plugins/statusboard/reports` | `ReportController` | `STRATEGY_AUTHENTICATED` | Relatórios gerenciais (Super-Admin e Technician) |
| `GET /plugins/statusboard/reports/export` | `ReportController` | `STRATEGY_AUTHENTICATED` | Exportação CSV (`scope=notices` ou `scope=categories`) |
| `GET /plugins/statusboard/api/category-alerts/{categoryId}` | `ApiController` | `STRATEGY_AUTHENTICATED` | Alertas ativos por categoria (com herança de subcategorias) |
| `GET /plugins/statusboard/api/central-widget` | `ApiController` | `STRATEGY_AUTHENTICATED` | Avisos ativos/próximos para o card da Home |
| `GET /plugins/statusboard/api/form-category-questions/{formId}` | `ApiController` | `STRATEGY_AUTHENTICATED` | Mapeia perguntas `ITILCategory` em Formulários nativos |
| `POST /plugins/statusboard/api/subscribe/{noticeId}` | `ApiController` | `STRATEGY_AUTHENTICATED` | Inscreve usuário logado para aviso de normalização |
| `POST /plugins/statusboard/api/unsubscribe/{noticeId}` | `ApiController` | `STRATEGY_AUTHENTICATED` | Remove inscrição do usuário logado |
| `GET /plugins/statusboard/public/status` | `PublicBoardController` | `STRATEGY_NO_CHECK` | Painel Público opcional |
| `GET /plugins/statusboard/public/status/data` | `PublicBoardController` | `STRATEGY_NO_CHECK` | Feed JSON para atualização do Painel Público |
| `POST /plugins/statusboard/public/subscribe` | `PublicBoardController` | `STRATEGY_NO_CHECK` | Inscrição por e-mail a partir do Painel Público |

### Tabelas Criadas no Banco de Dados

| Tabela | Finalidade |
|---|---|
| `glpi_plugin_statusboard_notices` | Cadastro principal de avisos, vigência, comportamento, visibilidade, vínculo pai e métricas |
| `glpi_plugin_statusboard_notices_itilcategories` | Relação N:N entre avisos e `ITILCategory` com flag `include_subcategories` |
| `glpi_plugin_statusboard_noticeupdates` | Timeline de atualizações cronológicas por aviso |
| `glpi_plugin_statusboard_subscribers` | Inscritos ("Me avise quando normalizar") com controle `notified_at` |
| `glpi_plugin_statusboard_views` | Registro de usuários únicos que visualizaram cada alerta na abertura de chamados/formulários |

Configurações globais são armazenadas na tabela nativa `glpi_configs` sob o contexto `plugin:statusboard`.

### Estrutura de Arquivos

```text
statusboard/
├── composer.json
├── README.md
├── setup.php                                  # Versão, requisitos GLPI 12 e registro de hooks
├── hook.php                                   # Install/uninstall, tabelas, CronTask e notificações
├── front/                                     # Entrypoints CRUD (sem includes.php legado)
│   ├── config.form.php
│   ├── notice.form.php
│   ├── notice.php
│   ├── notice_itilcategory.form.php
│   ├── noticesubscriber.form.php
│   └── noticeupdate.form.php
├── public/                                    # Assets servidos sob /plugins/statusboard/
│   ├── css/statusboard.css
│   └── js/statusboard.js
├── src/
│   ├── Config.php
│   ├── Cron.php
│   ├── FormHelper.php
│   ├── HookHandler.php
│   ├── Notice.php
│   ├── Notice_ITILCategory.php
│   ├── NoticeSubscriber.php
│   ├── NoticeUpdate.php
│   ├── NotificationTargetNotice.php
│   ├── Profile.php
│   └── Controller/
│       ├── ApiController.php
│       ├── BoardController.php
│       └── PublicBoardController.php
├── templates/                                 # Templates Twig (Tabler / GLPI 12)
│   ├── board.html.twig
│   ├── category_notices.html.twig
│   ├── central_widget.html.twig
│   ├── config.html.twig
│   ├── notice_categories.html.twig
│   ├── notice_form.html.twig
│   ├── notice_subscribers.html.twig
│   ├── notice_updates.html.twig
│   ├── profile.html.twig
│   └── public_board.html.twig
└── locales/
    ├── pt_BR.po
    └── en_US.po
```

---

## 8. Solução de Problemas (Troubleshooting)

- **Alterações visuais/JS não apareceram após atualização**: limpe o cache do GLPI (`php /var/www/glpi/bin/console cache:clear`) e faça hard refresh no navegador (`Ctrl + F5`).
- **Erro de permissão no container Docker**: garanta ownership `www-data` (UID `33:33`) no host: `chown -R 33:33 plugins/statusboard`.
- **Analisar erros em tempo real**: consulte os logs do GLPI dentro do container:
  ```bash
  docker exec -it glpi tail -n 50 /var/glpi/logs/php-errors.log
  ```
- **Painel Público retornando `403`**: verifique se a opção *"Habilitar Painel Público e Modo TV / NOC"* está ativada nas configurações do plugin e, caso haja token definido, passe `?token=<valor>` na URL.
- **Notificações de resolução não disparando**: confirme se as notificações por e-mail estão ativas em **Configurar > Notificações** e se a ação automática `queuednotification` do GLPI está executando normalmente.
