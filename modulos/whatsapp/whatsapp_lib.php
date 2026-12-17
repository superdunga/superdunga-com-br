<?php

require_once __DIR__ . '/../tesouraria/estoque_minimo_lib.php';
require_once __DIR__ . '/../unimed/_lib.php';
require_once __DIR__ . '/../desconto_cheques/_lib.php';

function whatsappEnsureTables(PDO $pdo): void
{
    static $executado = false;
    if ($executado) {
        return;
    }
    $executado = true;
    garantirTabelasUnimed($pdo);

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS whatsapp_config (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            nome VARCHAR(100) NOT NULL DEFAULT 'Principal',
            provedor VARCHAR(20) NOT NULL DEFAULT 'WASCRIPT',
            token VARCHAR(255) NOT NULL DEFAULT '',
            api_base_url VARCHAR(255) NOT NULL DEFAULT 'https://api-whatsapp.wascript.com.br/api/enviar-texto',
            evolution_token VARCHAR(255) NOT NULL DEFAULT '',
            evolution_api_base_url VARCHAR(255) NOT NULL DEFAULT '',
            instancia VARCHAR(120) NULL,
            agendamento_token VARCHAR(64) NULL,
            ativo CHAR(1) NOT NULL DEFAULT 'S',
            atualizado_em DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS whatsapp_gerencial_config (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            nome VARCHAR(100) NOT NULL DEFAULT 'Gerencial',
            provedor VARCHAR(20) NOT NULL DEFAULT 'EVOLUTION',
            token VARCHAR(255) NOT NULL DEFAULT '',
            api_base_url VARCHAR(255) NOT NULL DEFAULT 'https://api-whatsapp.wascript.com.br/api/enviar-texto',
            evolution_token VARCHAR(255) NOT NULL DEFAULT '',
            evolution_api_base_url VARCHAR(255) NOT NULL DEFAULT '',
            instancia VARCHAR(120) NULL,
            agendamento_token VARCHAR(64) NULL,
            ativo CHAR(1) NOT NULL DEFAULT 'S',
            atualizado_em DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS whatsapp_destinatarios (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            nome VARCHAR(120) NOT NULL,
            tipo ENUM('PESSOA','GRUPO') NOT NULL DEFAULT 'PESSOA',
            numero VARCHAR(80) NOT NULL,
            ativo CHAR(1) NOT NULL DEFAULT 'S',
            criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            atualizado_em DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS whatsapp_mensagens (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            categoria VARCHAR(80) NOT NULL DEFAULT 'Geral',
            titulo VARCHAR(150) NOT NULL,
            descricao VARCHAR(255) NULL,
            conteudo TEXT NOT NULL,
            ativo CHAR(1) NOT NULL DEFAULT 'S',
            criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            atualizado_em DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS whatsapp_envios (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            rotina_id INT UNSIGNED NULL,
            mensagem_id INT UNSIGNED NULL,
            destinatario_id INT UNSIGNED NULL,
            destino_nome VARCHAR(120) NOT NULL,
            destino_numero VARCHAR(80) NOT NULL,
            mensagem TEXT NOT NULL,
            status ENUM('OK','ERRO') NOT NULL,
            resposta_api TEXT NULL,
            erro TEXT NULL,
            usuario_id INT NULL,
            enviado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_whatsapp_envios_enviado_em (enviado_em),
            INDEX idx_whatsapp_envios_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    whatsappEnsureColumn($pdo, 'whatsapp_envios', 'rotina_id', 'ALTER TABLE whatsapp_envios ADD rotina_id INT UNSIGNED NULL AFTER id');
    whatsappEnsureColumn($pdo, 'whatsapp_config', 'empresa_id', 'ALTER TABLE whatsapp_config ADD empresa_id INT NOT NULL DEFAULT 1 AFTER id');
    whatsappEnsureColumn($pdo, 'whatsapp_config', 'provedor', "ALTER TABLE whatsapp_config ADD provedor VARCHAR(20) NOT NULL DEFAULT 'WASCRIPT' AFTER nome");
    whatsappEnsureColumn($pdo, 'whatsapp_config', 'evolution_token', "ALTER TABLE whatsapp_config ADD evolution_token VARCHAR(255) NOT NULL DEFAULT '' AFTER api_base_url");
    whatsappEnsureColumn($pdo, 'whatsapp_config', 'evolution_api_base_url', "ALTER TABLE whatsapp_config ADD evolution_api_base_url VARCHAR(255) NOT NULL DEFAULT '' AFTER evolution_token");
    whatsappEnsureColumn($pdo, 'whatsapp_config', 'instancia', 'ALTER TABLE whatsapp_config ADD instancia VARCHAR(120) NULL AFTER api_base_url');
    whatsappEnsureColumn($pdo, 'whatsapp_config', 'agendamento_token', 'ALTER TABLE whatsapp_config ADD agendamento_token VARCHAR(64) NULL AFTER api_base_url');
    whatsappEnsureColumn($pdo, 'whatsapp_destinatarios', 'empresa_id', 'ALTER TABLE whatsapp_destinatarios ADD empresa_id INT NOT NULL DEFAULT 1 AFTER id');
    whatsappEnsureColumn($pdo, 'whatsapp_mensagens', 'empresa_id', 'ALTER TABLE whatsapp_mensagens ADD empresa_id INT NOT NULL DEFAULT 1 AFTER id');
    whatsappEnsureColumn($pdo, 'whatsapp_mensagens', 'categoria', "ALTER TABLE whatsapp_mensagens ADD categoria VARCHAR(80) NOT NULL DEFAULT 'Geral' AFTER id");
    whatsappEnsureColumn($pdo, 'whatsapp_mensagens', 'descricao', 'ALTER TABLE whatsapp_mensagens ADD descricao VARCHAR(255) NULL AFTER titulo');
    whatsappEnsureColumn($pdo, 'whatsapp_rotinas', 'empresa_id', 'ALTER TABLE whatsapp_rotinas ADD empresa_id INT NOT NULL DEFAULT 1 AFTER id');
    whatsappEnsureColumn($pdo, 'whatsapp_envios', 'empresa_id', 'ALTER TABLE whatsapp_envios ADD empresa_id INT NOT NULL DEFAULT 1 AFTER id');
    whatsappEnsureColumn($pdo, 'whatsapp_envios', 'mensagem_evolution_id', 'ALTER TABLE whatsapp_envios ADD mensagem_evolution_id VARCHAR(120) NULL AFTER resposta_api');
    whatsappEnsureColumn($pdo, 'whatsapp_envios', 'entrega_status', 'ALTER TABLE whatsapp_envios ADD entrega_status VARCHAR(24) NULL AFTER mensagem_evolution_id');
    whatsappEnsureColumn($pdo, 'whatsapp_envios', 'entrega_consultada_em', 'ALTER TABLE whatsapp_envios ADD entrega_consultada_em DATETIME NULL AFTER entrega_status');
    whatsappEnsureColumn($pdo, 'whatsapp_envios', 'entregue_em', 'ALTER TABLE whatsapp_envios ADD entregue_em DATETIME NULL AFTER entrega_consultada_em');
    whatsappEnsureColumn($pdo, 'whatsapp_gerencial_config', 'cron_ultimo_contato_em', 'ALTER TABLE whatsapp_gerencial_config ADD cron_ultimo_contato_em DATETIME NULL AFTER agendamento_token');
    whatsappEnsureColumn($pdo, 'whatsapp_gerencial_config', 'webhook_token', 'ALTER TABLE whatsapp_gerencial_config ADD webhook_token VARCHAR(64) NULL AFTER agendamento_token');
    whatsappEnsureColumn($pdo, 'whatsapp_gerencial_config', 'webhook_configurado_em', 'ALTER TABLE whatsapp_gerencial_config ADD webhook_configurado_em DATETIME NULL AFTER webhook_token');
    whatsappEnsureColumn($pdo, 'whatsapp_envios', 'agendamento_id', 'ALTER TABLE whatsapp_envios ADD agendamento_id INT UNSIGNED NULL AFTER rotina_id');
    whatsappEnsureColumn($pdo, 'whatsapp_envios', 'agendamento_previsto_em', 'ALTER TABLE whatsapp_envios ADD agendamento_previsto_em DATETIME NULL AFTER agendamento_id');
    whatsappEnsureColumn($pdo, 'whatsapp_rotinas', 'origem_mensagem', "ALTER TABLE whatsapp_rotinas ADD origem_mensagem ENUM('TEXTO','SISTEMA') NOT NULL DEFAULT 'TEXTO' AFTER mensagem_id");
    whatsappEnsureColumn($pdo, 'whatsapp_rotinas', 'gerador_sistema', 'ALTER TABLE whatsapp_rotinas ADD gerador_sistema VARCHAR(80) NULL AFTER origem_mensagem');
    whatsappEnsureColumn($pdo, 'whatsapp_rotinas', 'periodicidade', "ALTER TABLE whatsapp_rotinas ADD periodicidade ENUM('MANUAL','DIARIO','SEMANAL','MENSAL') NOT NULL DEFAULT 'MANUAL' AFTER evitar_duplicidade_diaria");
    whatsappEnsureColumn($pdo, 'whatsapp_rotinas', 'horario', 'ALTER TABLE whatsapp_rotinas ADD horario TIME NULL AFTER periodicidade');
    whatsappEnsureColumn($pdo, 'whatsapp_rotinas', 'dias_semana', 'ALTER TABLE whatsapp_rotinas ADD dias_semana VARCHAR(30) NULL AFTER horario');
    whatsappEnsureColumn($pdo, 'whatsapp_rotinas', 'dia_mes', 'ALTER TABLE whatsapp_rotinas ADD dia_mes TINYINT UNSIGNED NULL AFTER dias_semana');
    whatsappEnsureColumn($pdo, 'whatsapp_rotinas', 'proxima_execucao', 'ALTER TABLE whatsapp_rotinas ADD proxima_execucao DATETIME NULL AFTER dia_mes');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS whatsapp_rotinas (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            codigo VARCHAR(80) NOT NULL,
            nome VARCHAR(150) NOT NULL,
            descricao TEXT NULL,
            mensagem_id INT UNSIGNED NULL,
            origem_mensagem ENUM('TEXTO','SISTEMA') NOT NULL DEFAULT 'TEXTO',
            gerador_sistema VARCHAR(80) NULL,
            ativo CHAR(1) NOT NULL DEFAULT 'S',
            evitar_duplicidade_diaria CHAR(1) NOT NULL DEFAULT 'N',
            periodicidade ENUM('MANUAL','DIARIO','SEMANAL','MENSAL') NOT NULL DEFAULT 'MANUAL',
            horario TIME NULL,
            dias_semana VARCHAR(30) NULL,
            dia_mes TINYINT UNSIGNED NULL,
            proxima_execucao DATETIME NULL,
            ultima_execucao DATETIME NULL,
            criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            atualizado_em DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_whatsapp_rotinas_codigo (codigo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    whatsappEnsureCompanyIndexes($pdo);

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS whatsapp_rotina_destinatarios (
            rotina_id INT UNSIGNED NOT NULL,
            destinatario_id INT UNSIGNED NOT NULL,
            PRIMARY KEY (rotina_id, destinatario_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS whatsapp_rotina_agendamentos (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            rotina_id INT UNSIGNED NOT NULL,
            periodicidade ENUM('DIARIO','SEMANAL','MENSAL') NOT NULL DEFAULT 'DIARIO',
            horario TIME NOT NULL,
            dias_semana VARCHAR(30) NULL,
            dia_mes TINYINT UNSIGNED NULL,
            ativo CHAR(1) NOT NULL DEFAULT 'S',
            proxima_execucao DATETIME NULL,
            ultima_execucao DATETIME NULL,
            criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            atualizado_em DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_wra_proxima (ativo, proxima_execucao),
            INDEX idx_wra_rotina (rotina_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS whatsapp_agendamentos_ignorados (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            agendamento_id INT UNSIGNED NOT NULL,
            empresa_id INT NOT NULL,
            previsto_em DATETIME NOT NULL,
            motivo VARCHAR(120) NOT NULL,
            registrado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_whatsapp_agendamento_ignorado (agendamento_id, previsto_em)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS whatsapp_agendamento_execucoes (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            agendamento_id INT UNSIGNED NOT NULL,
            rotina_id INT UNSIGNED NOT NULL,
            empresa_id INT NOT NULL,
            previsto_em DATETIME NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'EXECUTANDO',
            tentativas TINYINT UNSIGNED NOT NULL DEFAULT 1,
            iniciado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            finalizado_em DATETIME NULL,
            detalhes TEXT NULL,
            UNIQUE KEY uq_whatsapp_agendamento_execucao (agendamento_id, previsto_em),
            INDEX idx_wae_status (status, iniciado_em),
            INDEX idx_wae_empresa (empresa_id, previsto_em)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS whatsapp_gerencial_webhook_eventos (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            instancia VARCHAR(120) NULL,
            evento VARCHAR(80) NULL,
            mensagem_id VARCHAR(120) NULL,
            status_recebido VARCHAR(40) NULL,
            envio_id BIGINT UNSIGNED NULL,
            resultado VARCHAR(40) NOT NULL,
            recebido_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_wgwe_mensagem (mensagem_id),
            INDEX idx_wgwe_recebido (recebido_em)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS whatsapp_cron_execucoes (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            processo VARCHAR(60) NOT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'EXECUTANDO',
            iniciado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            finalizado_em DATETIME NULL,
            duracao_ms INT UNSIGNED NULL,
            detalhes TEXT NULL,
            INDEX idx_whatsapp_cron_processo (processo, iniciado_em),
            INDEX idx_whatsapp_cron_status (status, iniciado_em)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS unimed_whatsapp_envios (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            empresa_id INT NOT NULL,
            fatura_id INT NOT NULL,
            responsavel_id INT NOT NULL,
            responsavel_nome VARCHAR(160) NOT NULL,
            telefone VARCHAR(30) NULL,
            valor_mensalidade DECIMAL(12,2) NOT NULL DEFAULT 0,
            valor_utilizacao DECIMAL(12,2) NOT NULL DEFAULT 0,
            valor_total DECIMAL(12,2) NOT NULL DEFAULT 0,
            status ENUM('PROCESSANDO','ENVIADO','ERRO','BLOQUEADO') NOT NULL,
            tentativas INT UNSIGNED NOT NULL DEFAULT 0,
            whatsapp_envio_id BIGINT UNSIGNED NULL,
            erro TEXT NULL,
            processando_em DATETIME NULL,
            enviado_em DATETIME NULL,
            criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            atualizado_em DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_unimed_whatsapp_envio (empresa_id, fatura_id, responsavel_id),
            INDEX idx_unimed_whatsapp_status (empresa_id, status),
            INDEX idx_unimed_whatsapp_fatura (fatura_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS financeiro_clientes_whatsapp (
            id INT AUTO_INCREMENT PRIMARY KEY,
            empresa_id INT NOT NULL,
            clicontador INT NOT NULL,
            ativo_whatsapp CHAR(1) NOT NULL DEFAULT 'N',
            observacao VARCHAR(255) NULL,
            usuario_id INT NULL,
            criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_fin_cli_whatsapp (empresa_id, clicontador),
            KEY idx_fin_cli_whatsapp_ativo (empresa_id, ativo_whatsapp)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $stmt = $pdo->query("SELECT COUNT(*) FROM whatsapp_config WHERE empresa_id = 1");
    if ((int)$stmt->fetchColumn() === 0) {
        $stmt = $pdo->prepare("
            INSERT INTO whatsapp_config (id, empresa_id, nome, token, api_base_url, ativo)
            VALUES (1, 1, 'Principal', '', 'https://api-whatsapp.wascript.com.br/api/enviar-texto', 'S')
        ");
        $stmt->execute();
    }

    $pdo->exec("
        INSERT IGNORE INTO whatsapp_gerencial_config
            (id, nome, provedor, token, api_base_url, evolution_token, evolution_api_base_url, instancia, agendamento_token, ativo)
        SELECT 1, 'WhatsApp Gerencial', provedor, token, api_base_url, evolution_token,
               evolution_api_base_url, instancia, agendamento_token, ativo
        FROM whatsapp_config
        ORDER BY (instancia = 'Armazem_do_Dunga') DESC, (empresa_id = 4) DESC, id
        LIMIT 1
    ");

    $stmt = $pdo->query("SELECT webhook_token FROM whatsapp_gerencial_config WHERE id = 1");
    if (trim((string)$stmt->fetchColumn()) === '') {
        $token = function_exists('random_bytes') ? bin2hex(random_bytes(24)) : md5(uniqid('', true));
        $pdo->prepare("UPDATE whatsapp_gerencial_config SET webhook_token = ? WHERE id = 1")->execute([$token]);
    }

    $stmt = $pdo->query("SELECT agendamento_token FROM whatsapp_config WHERE empresa_id = 1 LIMIT 1");
    if (trim((string)$stmt->fetchColumn()) === '') {
        $token = function_exists('random_bytes') ? bin2hex(random_bytes(24)) : md5(uniqid('', true));
        $stmt = $pdo->prepare("UPDATE whatsapp_config SET agendamento_token = ? WHERE empresa_id = 1");
        $stmt->execute([$token]);
    }

    $stmt = $pdo->query("SELECT COUNT(*) FROM whatsapp_destinatarios WHERE empresa_id = 1");
    if ((int)$stmt->fetchColumn() === 0) {
        $stmt = $pdo->prepare("
            INSERT INTO whatsapp_destinatarios (empresa_id, nome, tipo, numero, ativo)
            VALUES (1, 'Grupo Resumo Diario', 'GRUPO', ?, 'S')
        ");
        $stmt->execute(['120363161715233488']);
    }

    $stmt = $pdo->prepare("SELECT id FROM whatsapp_rotinas WHERE empresa_id = 1 AND codigo = 'resumo_diario'");
    $stmt->execute();
    $rotinaId = (int)$stmt->fetchColumn();

    if ($rotinaId <= 0) {
        $stmt = $pdo->prepare("
            INSERT INTO whatsapp_rotinas
                (empresa_id, codigo, nome, descricao, mensagem_id, origem_mensagem, gerador_sistema, ativo, evitar_duplicidade_diaria, periodicidade, horario, proxima_execucao)
            VALUES
                (1, 'resumo_diario', 'Resumo Diario', 'Resumo automatico com vendas, caixa sistema, tesouraria e diferenca.', NULL, 'SISTEMA', 'resumo_diario', 'S', 'S', 'DIARIO', '21:00:00', NULL)
        ");
        $stmt->execute();
        $rotinaId = (int)$pdo->lastInsertId();
        whatsappAtualizarProximaExecucao($pdo, $rotinaId);
    } else {
        $stmt = $pdo->prepare("
            UPDATE whatsapp_rotinas
            SET periodicidade = 'DIARIO',
                horario = COALESCE(horario, '21:00:00'),
                origem_mensagem = 'SISTEMA',
                gerador_sistema = 'resumo_diario',
                mensagem_id = NULL
            WHERE id = ?
              AND codigo = 'resumo_diario'
              AND empresa_id = 1
        ");
        $stmt->execute([$rotinaId]);
        whatsappAtualizarProximaExecucao($pdo, $rotinaId);
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM whatsapp_rotina_agendamentos WHERE rotina_id = ?");
    $stmt->execute([$rotinaId]);
    if ((int)$stmt->fetchColumn() === 0) {
        $stmt = $pdo->prepare("
            INSERT INTO whatsapp_rotina_agendamentos
                (rotina_id, periodicidade, horario, dias_semana, dia_mes, ativo, proxima_execucao)
            SELECT id, periodicidade, COALESCE(horario, '21:00:00'), dias_semana, dia_mes, 'S', NULL
            FROM whatsapp_rotinas
            WHERE id = ?
              AND periodicidade <> 'MANUAL'
        ");
        $stmt->execute([$rotinaId]);

        $stmt = $pdo->prepare("SELECT id FROM whatsapp_rotina_agendamentos WHERE rotina_id = ?");
        $stmt->execute([$rotinaId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $agendamentoId) {
            whatsappAtualizarProximaAgendamento($pdo, (int)$agendamentoId);
        }
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM whatsapp_rotina_destinatarios WHERE rotina_id = ?");
    $stmt->execute([$rotinaId]);
    if ((int)$stmt->fetchColumn() === 0) {
        $destinatarioId = (int)$pdo->query("SELECT id FROM whatsapp_destinatarios ORDER BY id LIMIT 1")->fetchColumn();
        if ($destinatarioId > 0) {
            $stmt = $pdo->prepare("INSERT IGNORE INTO whatsapp_rotina_destinatarios (rotina_id, destinatario_id) VALUES (?, ?)");
            $stmt->execute([$rotinaId, $destinatarioId]);
        }
    }

    $stmt = $pdo->prepare("SELECT id FROM whatsapp_rotinas WHERE empresa_id = 1 AND codigo = 'fechamento_compras_clientes_pdf'");
    $stmt->execute();
    $rotinaFechamentoId = (int)$stmt->fetchColumn();
    if ($rotinaFechamentoId <= 0) {
        $stmt = $pdo->prepare("
            INSERT INTO whatsapp_rotinas
                (empresa_id, codigo, nome, descricao, mensagem_id, origem_mensagem, gerador_sistema, ativo, evitar_duplicidade_diaria, periodicidade, horario, proxima_execucao)
            VALUES
                (1, 'fechamento_compras_clientes_pdf', 'Fechamento de compras dos clientes', 'Envia PDF individual com fechamento de compras para clientes marcados.', NULL, 'SISTEMA', 'fechamento_compras_clientes_pdf', 'S', 'S', 'MANUAL', '08:00:00', NULL)
        ");
        $stmt->execute();
    } else {
        $stmt = $pdo->prepare("
            UPDATE whatsapp_rotinas
            SET nome = 'Fechamento de compras dos clientes',
                origem_mensagem = 'SISTEMA',
                gerador_sistema = 'fechamento_compras_clientes_pdf',
                mensagem_id = NULL
            WHERE id = ?
              AND empresa_id = 1
        ");
        $stmt->execute([$rotinaFechamentoId]);
    }

    try {
        $empresaIds = $pdo->query("SELECT id FROM empresas ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        $stmt = $pdo->prepare("
            INSERT INTO whatsapp_rotinas
                (empresa_id, codigo, nome, descricao, mensagem_id, origem_mensagem, gerador_sistema, ativo, evitar_duplicidade_diaria, periodicidade, horario, proxima_execucao)
            VALUES
                (?, 'fechamento_compras_clientes_pdf', 'Fechamento de compras dos clientes', 'Envia PDF individual com fechamento de compras para clientes marcados.', NULL, 'SISTEMA', 'fechamento_compras_clientes_pdf', 'S', 'S', 'MANUAL', '08:00:00', NULL)
            ON DUPLICATE KEY UPDATE
                nome = VALUES(nome),
                descricao = VALUES(descricao),
                mensagem_id = NULL,
                origem_mensagem = 'SISTEMA',
                gerador_sistema = 'fechamento_compras_clientes_pdf'
        ");
        foreach ($empresaIds as $empresaRotinaId) {
            $stmt->execute([(int)$empresaRotinaId]);
        }
    } catch (Throwable $e) {
    }

    $pdo->exec("
        UPDATE whatsapp_rotinas
        SET ativo = 'N'
        WHERE gerador_sistema = 'fechamento_compras_clientes_pdf'
    ");

    try {
        $empresaIds = $pdo->query("SELECT id FROM empresas ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        $stmt = $pdo->prepare("
            INSERT INTO whatsapp_rotinas
                (empresa_id, codigo, nome, descricao, mensagem_id, origem_mensagem, gerador_sistema, ativo, evitar_duplicidade_diaria, periodicidade, horario, dias_semana, proxima_execucao)
            VALUES
                (?, 'reposicao_tesouraria', 'Reposicao da Tesouraria', 'Alerta gerencial quando cedulas ou moedas ficam abaixo do estoque minimo.', NULL, 'SISTEMA', 'reposicao_tesouraria', 'N', 'S', 'MANUAL', '08:00:00', '1,2,3,4,5', NULL)
            ON DUPLICATE KEY UPDATE
                nome = VALUES(nome),
                descricao = VALUES(descricao),
                mensagem_id = NULL,
                origem_mensagem = 'SISTEMA',
                gerador_sistema = 'reposicao_tesouraria',
                evitar_duplicidade_diaria = 'S'
        ");
        foreach ($empresaIds as $empresaRotinaId) {
            $stmt->execute([(int)$empresaRotinaId]);
        }
    } catch (Throwable $e) {
    }

    try {
        $empresaIdsTesouraria = $pdo->query("
            SELECT e.id
            FROM empresas e
            WHERE NOT EXISTS (
                SELECT 1
                FROM empresa_modulos em_config
                WHERE em_config.empresa_id = e.id
            )
               OR EXISTS (
                SELECT 1
                FROM empresa_modulos em
                INNER JOIN sistema_modulos sm ON sm.id = em.modulo_id
                WHERE em.empresa_id = e.id
                  AND em.ativo = 'S'
                  AND sm.ativo = 'S'
                  AND sm.grupo = 'Tesouraria'
            )
            ORDER BY e.id
        ")->fetchAll(PDO::FETCH_COLUMN);

        $stmt = $pdo->prepare("
            INSERT INTO whatsapp_rotinas
                (empresa_id, codigo, nome, descricao, mensagem_id, origem_mensagem, gerador_sistema, ativo, evitar_duplicidade_diaria, periodicidade, horario, dias_semana, proxima_execucao)
            VALUES
                (?, 'inventario_tesouraria', 'Inventario atual da Tesouraria', 'Envia o estoque atual de cedulas e moedas da tesouraria.', NULL, 'SISTEMA', 'inventario_tesouraria', 'N', 'S', 'MANUAL', '08:00:00', '1,2,3,4,5', NULL)
            ON DUPLICATE KEY UPDATE
                nome = VALUES(nome),
                descricao = VALUES(descricao),
                mensagem_id = NULL,
                origem_mensagem = 'SISTEMA',
                gerador_sistema = 'inventario_tesouraria',
                evitar_duplicidade_diaria = 'S'
        ");
        foreach ($empresaIdsTesouraria as $empresaRotinaId) {
            $stmt->execute([(int)$empresaRotinaId]);
        }
    } catch (Throwable $e) {
        // Instalacoes antigas podem ainda nao ter o controle de modulos criado.
    }

    $empresaIds = $pdo->query("SELECT id FROM empresas ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    $stmt = $pdo->prepare("
        INSERT IGNORE INTO whatsapp_rotinas
            (empresa_id, codigo, nome, descricao, mensagem_id, origem_mensagem, gerador_sistema, ativo, evitar_duplicidade_diaria, periodicidade)
        VALUES
            (?, 'alerta_cupons_fiscais', 'Alerta de cupons fiscais', 'Alerta quando os recebiveis do dia superam cupons e notas fiscais.', NULL, 'SISTEMA', 'alerta_cupons_fiscais', 'N', 'S', 'MANUAL')
    ");
    foreach ($empresaIds as $empresaRotinaId) {
        $stmt->execute([(int)$empresaRotinaId]);
    }

    $stmt = $pdo->prepare("
        INSERT INTO whatsapp_rotinas
            (empresa_id, codigo, nome, descricao, mensagem_id, origem_mensagem, gerador_sistema, ativo, evitar_duplicidade_diaria, periodicidade)
        VALUES
            (?, 'agenda_financeira', 'Agenda Financeira', 'Lista contas a receber e contas a pagar do dia, alem dos titulos vencidos.', NULL, 'SISTEMA', 'agenda_financeira', 'N', 'S', 'MANUAL')
        ON DUPLICATE KEY UPDATE
            nome = VALUES(nome),
            descricao = VALUES(descricao),
            mensagem_id = NULL,
            origem_mensagem = 'SISTEMA',
            gerador_sistema = 'agenda_financeira',
            evitar_duplicidade_diaria = 'S'
    ");
    foreach ($empresaIds as $empresaRotinaId) {
        $stmt->execute([(int)$empresaRotinaId]);
    }

    $stmt = $pdo->prepare("
        INSERT INTO whatsapp_rotinas
            (empresa_id, codigo, nome, descricao, mensagem_id, origem_mensagem, gerador_sistema, ativo, evitar_duplicidade_diaria, periodicidade)
        VALUES
            (?, 'analise_performance_pdf', 'Analise de Performance', 'Envia o PDF completo da tela de metas e desempenho de vendas.', NULL, 'SISTEMA', 'analise_performance_pdf', 'N', 'S', 'MANUAL')
        ON DUPLICATE KEY UPDATE
            nome = VALUES(nome),
            descricao = VALUES(descricao),
            mensagem_id = NULL,
            origem_mensagem = 'SISTEMA',
            gerador_sistema = 'analise_performance_pdf',
            evitar_duplicidade_diaria = 'S'
    ");
    foreach ($empresaIds as $empresaRotinaId) {
        $stmt->execute([(int)$empresaRotinaId]);
    }

    try {
        $empresaIdsUnimed = $pdo->query("
            SELECT DISTINCT em.empresa_id
            FROM empresa_modulos em
            INNER JOIN sistema_modulos sm ON sm.id = em.modulo_id
            WHERE em.ativo = 'S'
              AND sm.ativo = 'S'
              AND sm.codigo IN ('unimed', 'unimed_faturas')
            ORDER BY em.empresa_id
        ")->fetchAll(PDO::FETCH_COLUMN);

        $stmt = $pdo->prepare("
            INSERT INTO whatsapp_rotinas
                (empresa_id, codigo, nome, descricao, mensagem_id, origem_mensagem, gerador_sistema, ativo, evitar_duplicidade_diaria, periodicidade)
            VALUES
                (?, 'unimed_responsaveis_pdf', 'UNIMED - Envio aos responsaveis', 'Envia uma unica vez o PDF da competencia atual e os dados PIX ao responsavel pelo pagamento.', NULL, 'SISTEMA', 'unimed_responsaveis_pdf', 'N', 'S', 'MANUAL')
            ON DUPLICATE KEY UPDATE
                nome = VALUES(nome),
                descricao = VALUES(descricao),
                mensagem_id = NULL,
                origem_mensagem = 'SISTEMA',
                gerador_sistema = 'unimed_responsaveis_pdf',
                evitar_duplicidade_diaria = 'S'
        ");
        foreach ($empresaIdsUnimed as $empresaRotinaId) {
            $stmt->execute([(int)$empresaRotinaId]);
        }
    } catch (Throwable $e) {
        // Instalacoes antigas podem ainda nao ter o controle de modulos criado.
    }

    try {
        $pdo->exec("
            INSERT INTO whatsapp_rotinas
                (empresa_id, codigo, nome, descricao, mensagem_id, origem_mensagem, gerador_sistema, ativo, evitar_duplicidade_diaria, periodicidade)
            SELECT
                empresa_id,
                'caixa_dia_anterior',
                'Caixa do Dia Anterior',
                'Mostra a mesma apresentacao do caixa para o dia anterior ao envio.',
                NULL,
                'SISTEMA',
                'caixa_dia_anterior',
                ativo,
                evitar_duplicidade_diaria,
                'MANUAL'
            FROM whatsapp_rotinas
            WHERE codigo = 'apresentacao_caixa'
            ON DUPLICATE KEY UPDATE
                nome = VALUES(nome),
                descricao = VALUES(descricao),
                mensagem_id = NULL,
                origem_mensagem = 'SISTEMA',
                gerador_sistema = 'caixa_dia_anterior'
        ");

        $pdo->exec("
            INSERT IGNORE INTO whatsapp_rotina_destinatarios (rotina_id, destinatario_id)
            SELECT destino.id, rd.destinatario_id
            FROM whatsapp_rotinas origem
            INNER JOIN whatsapp_rotinas destino
                ON destino.empresa_id = origem.empresa_id
               AND destino.codigo = 'caixa_dia_anterior'
            INNER JOIN whatsapp_rotina_destinatarios rd ON rd.rotina_id = origem.id
            WHERE origem.codigo = 'apresentacao_caixa'
        ");
    } catch (Throwable $e) {
        // A rotina pode ser cadastrada manualmente em instalacoes sem os indices atuais.
    }

    try {
        whatsappInstalarPendenciasFechamento($pdo);
    } catch (Throwable $e) {
        error_log('WhatsApp Gerencial: falha ao configurar pendencias de fechamento: ' . $e->getCode());
    }
}

function whatsappInstalarPendenciasFechamento(PDO $pdo): void
{
    // Apenas a primeira instalacao define o grupo e o horario da empresa 1.
    if ($pdo->query("SELECT id FROM whatsapp_rotinas WHERE empresa_id=1 AND codigo='pendencias_fechamento_mensal'")->fetchColumn()) {
        return;
    }
    if ($pdo->inTransaction()) {
        return;
    }
    $pdo->beginTransaction();
    try {
        $pdo->exec("INSERT INTO whatsapp_rotinas
            (empresa_id,codigo,nome,descricao,origem_mensagem,gerador_sistema,ativo,evitar_duplicidade_diaria,periodicidade,horario,dias_semana)
            VALUES (1,'pendencias_fechamento_mensal','Pendências de fechamento mensal',
            'Saldos em aberto de compras anteriores ao mês atual, por compra mais antiga.',
            'SISTEMA','pendencias_fechamento_mensal','S','S','SEMANAL','07:45:00','1')");
        $rotina = (int)$pdo->lastInsertId();
        $grupo = (int)$pdo->query("SELECT id FROM whatsapp_destinatarios
            WHERE empresa_id=1 AND tipo='GRUPO' AND numero IN ('120363429917820026','120363429917820026@g.us')
            ORDER BY ativo='S' DESC,id LIMIT 1")->fetchColumn();
        if (!$grupo) {
            $pdo->exec("INSERT INTO whatsapp_destinatarios (empresa_id,nome,tipo,numero,ativo)
                VALUES (1,'CLIENTES - RECEBIMENTOS','GRUPO','120363429917820026','S')");
            $grupo = (int)$pdo->lastInsertId();
        }
        $pdo->prepare("INSERT INTO whatsapp_rotina_destinatarios (rotina_id,destinatario_id) VALUES (?,?)")
            ->execute([$rotina,$grupo]);
        $pdo->prepare("INSERT INTO whatsapp_rotina_agendamentos (rotina_id,periodicidade,horario,dias_semana,ativo)
            VALUES (?,'SEMANAL','07:45:00','1','S')")->execute([$rotina]);
        whatsappAtualizarProximaAgendamento($pdo, (int)$pdo->lastInsertId());
        whatsappAtualizarProximaExecucao($pdo, $rotina);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function whatsappEnsureColumn(PDO $pdo, string $table, string $column, string $alterSql): void
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
    ");
    $stmt->execute([$table, $column]);
    if ((int)$stmt->fetchColumn() === 0) {
        $pdo->exec($alterSql);
    }
}

function whatsappEnsureCompanyIndexes(PDO $pdo): void
{
    try {
        $pdo->exec("ALTER TABLE whatsapp_config ADD UNIQUE KEY uq_whatsapp_config_empresa (empresa_id)");
    } catch (Throwable $e) {
    }

    try {
        $pdo->exec("ALTER TABLE whatsapp_destinatarios ADD INDEX idx_whatsapp_dest_empresa (empresa_id, ativo)");
    } catch (Throwable $e) {
    }

    try {
        $pdo->exec("ALTER TABLE whatsapp_mensagens ADD INDEX idx_whatsapp_msg_empresa (empresa_id, ativo)");
    } catch (Throwable $e) {
    }

    try {
        $pdo->exec("ALTER TABLE whatsapp_envios ADD INDEX idx_whatsapp_envios_empresa (empresa_id, enviado_em)");
    } catch (Throwable $e) {
    }

    try {
        $pdo->exec("ALTER TABLE whatsapp_envios ADD INDEX idx_whatsapp_envios_entrega (entrega_status, entrega_consultada_em)");
    } catch (Throwable $e) {
    }

    try {
        $pdo->exec("ALTER TABLE whatsapp_envios ADD INDEX idx_whatsapp_envios_agendamento (agendamento_id, agendamento_previsto_em, destinatario_id)");
    } catch (Throwable $e) {
    }

    try {
        $pdo->exec("ALTER TABLE whatsapp_rotinas DROP INDEX uq_whatsapp_rotinas_codigo");
    } catch (Throwable $e) {
    }

    try {
        $pdo->exec("ALTER TABLE whatsapp_rotinas ADD UNIQUE KEY uq_whatsapp_rotinas_empresa_codigo (empresa_id, codigo)");
    } catch (Throwable $e) {
    }
}

function whatsappConfig(PDO $pdo, int $empresaId = 1): ?array
{
    $stmt = $pdo->query("SELECT * FROM whatsapp_gerencial_config WHERE id = 1 LIMIT 1");
    $config = $stmt->fetch(PDO::FETCH_ASSOC);
    return $config ?: null;
}

function whatsappGeradoresSistema(): array
{
    return [
        'resumo_diario' => [
            'nome' => 'Resumo diario do caixa',
            'descricao' => 'Calcula vendas, caixa sistema, tesouraria e diferenca do dia.',
            'arquivo' => 'modulos/whatsapp/whatsapp_lib.php',
            'funcao' => 'whatsappMensagemResumoDiario',
        ],
        'acompanhamento_vendas' => [
            'nome' => 'Acompanhamento das Vendas',
            'descricao' => 'Mostra venda do dia anterior, acumulado do mes atual e venda do mes anterior.',
            'arquivo' => 'modulos/whatsapp/whatsapp_lib.php',
            'funcao' => 'whatsappMensagemAcompanhamentoVendas',
        ],
        'conciliacao_tesouraria' => [
            'nome' => 'Conciliacao Tesouraria',
            'descricao' => 'Lista lancamentos de tesouraria e Firebird ainda nao conciliados.',
            'arquivo' => 'modulos/whatsapp/whatsapp_lib.php',
            'funcao' => 'whatsappMensagemConciliacaoTesouraria',
        ],
        'pendencias_fechamento_mensal' => [
            'nome' => 'Pendências de fechamento mensal',
            'descricao' => 'Clientes do fechamento mensal com compras em aberto até o mês anterior.',
            'arquivo' => 'modulos/whatsapp/whatsapp_lib.php',
            'funcao' => 'whatsappMensagemPendenciasFechamento',
        ],
        'clientes_vencidos' => [
            'nome' => 'Clientes vencidos',
            'descricao' => 'Lista clientes com valores vencidos por faixa de atraso.',
            'arquivo' => 'modulos/whatsapp/whatsapp_lib.php',
            'funcao' => 'whatsappMensagemClientesVencidos',
        ],
        'agenda_financeira' => [
            'nome' => 'Agenda Financeira',
            'descricao' => 'Lista contas a receber e contas a pagar do dia, alem dos titulos vencidos.',
            'arquivo' => 'modulos/whatsapp/whatsapp_lib.php',
            'funcao' => 'whatsappMensagemAgendaFinanceira',
        ],
        'fechamento_compras_clientes_pdf' => [
            'nome' => 'Fechamento de compras dos clientes',
            'descricao' => 'Envia um PDF individual para cada cliente marcado em Contas a Receber > Clientes.',
            'arquivo' => 'modulos/whatsapp/whatsapp_lib.php',
            'funcao' => 'whatsappMensagemFechamentoComprasClientesPreview',
        ],
        'unimed_responsaveis_pdf' => [
            'nome' => 'UNIMED - Envio aos responsaveis',
            'descricao' => 'Envia o PDF da competencia atual e os dados PIX quando os dois relatorios estiverem importados.',
            'arquivo' => 'modulos/whatsapp/whatsapp_lib.php',
            'funcao' => 'whatsappMensagemUnimedPreview',
        ],
        'analise_performance_pdf' => [
            'nome' => 'Analise de Performance',
            'descricao' => 'Gera e envia o PDF completo da analise de metas e desempenho de vendas.',
            'arquivo' => 'modulos/whatsapp/whatsapp_lib.php',
            'funcao' => 'whatsappMensagemAnalisePerformancePreview',
        ],
        'apresentacao_caixa' => [
            'nome' => 'Apresentacao do Caixa',
            'descricao' => 'Mostra a diferenca do dinheiro de todos os operadores do dia, das 07:00 ate 03:00.',
            'arquivo' => 'modulos/whatsapp/whatsapp_lib.php',
            'funcao' => 'whatsappMensagemApresentacaoCaixa',
        ],
        'caixa_dia_anterior' => [
            'nome' => 'Caixa do Dia Anterior',
            'descricao' => 'Mostra a mesma apresentacao do caixa para o dia anterior ao envio.',
            'arquivo' => 'modulos/whatsapp/whatsapp_lib.php',
            'funcao' => 'whatsappMensagemCaixaDiaAnterior',
        ],
        'conferencia_caixa_detalhada' => [
            'nome' => 'Conferencia detalhada do caixa',
            'descricao' => 'Mostra dinheiro informado, diferenca do dinheiro, recebiveis pendentes e diferenca final do caixa.',
            'arquivo' => 'modulos/whatsapp/whatsapp_lib.php',
            'funcao' => 'whatsappMensagemConferenciaCaixaDetalhada',
        ],
        'reposicao_tesouraria' => [
            'nome' => 'Reposicao da Tesouraria',
            'descricao' => 'Envia alerta somente quando cedulas ou moedas estiverem abaixo do estoque minimo da empresa.',
            'arquivo' => 'modulos/whatsapp/whatsapp_lib.php',
            'funcao' => 'whatsappMensagemReposicaoTesouraria',
        ],
        'inventario_tesouraria' => [
            'nome' => 'Inventario atual da Tesouraria',
            'descricao' => 'Mostra cedulas, moedas, totais e itens abaixo do estoque minimo da empresa.',
            'arquivo' => 'modulos/whatsapp/whatsapp_lib.php',
            'funcao' => 'whatsappMensagemInventarioTesouraria',
        ],
        'alerta_cupons_fiscais' => [
            'nome' => 'Alerta de cupons fiscais',
            'descricao' => 'Envia alerta quando os recebiveis do dia superam cupons e notas fiscais.',
            'arquivo' => 'modulos/whatsapp/whatsapp_lib.php',
            'funcao' => 'whatsappMensagemAlertaCuponsFiscais',
        ],
        'apresentacao_caixa_1' => [
            'nome' => 'Apresentacao do Caixa',
            'descricao' => 'Mostra a diferenca do dinheiro de todos os operadores do dia, das 07:00 ate 03:00.',
            'arquivo' => 'modulos/whatsapp/whatsapp_lib.php',
            'funcao' => 'whatsappMensagemApresentacaoCaixa',
        ],
    ];
}

function whatsappRotinaGerenciada(string $codigo): bool
{
    return in_array($codigo, [
        'resumo_diario',
        'agenda_financeira',
        'fechamento_compras_clientes_pdf',
        'unimed_responsaveis_pdf',
        'analise_performance_pdf',
        'reposicao_tesouraria',
        'inventario_tesouraria',
        'alerta_cupons_fiscais',
        'pendencias_fechamento_mensal',
    ], true);
}

function whatsappItensReposicaoTesouraria(PDO $pdo, int $empresaId): array
{
    $itens = [];
    foreach (listarEstoqueMinimo($pdo, $empresaId) as $item) {
        $atual = (int)$item['quantidade_atual'];
        $minimo = max(0, (int)$item['quantidade_minima']);
        $repor = max(0, $minimo - $atual);
        if ($minimo <= 0 || $repor <= 0) {
            continue;
        }

        $item['quantidade_atual'] = $atual;
        $item['quantidade_minima'] = $minimo;
        $item['quantidade_repor'] = $repor;
        $item['valor_reposicao'] = $repor * (float)$item['valor'];
        $itens[] = $item;
    }
    return $itens;
}

function whatsappMensagemReposicaoTesouraria(PDO $pdo, int $empresaId): string
{
    $itens = whatsappItensReposicaoTesouraria($pdo, $empresaId);
    $empresa = whatsappNomeEmpresa($pdo, $empresaId);
    if (empty($itens)) {
        return "*REPOSICAO DA TESOURARIA*\n\n"
            . "Empresa: {$empresa}\n"
            . "Verificacao: " . date('d/m/Y H:i') . "\n\n"
            . "Nenhuma cedula ou moeda esta abaixo do estoque minimo configurado.\n"
            . "Esta verificacao nao gera envio automatico.";
    }

    $grupos = ['CEDULA' => [], 'MOEDA' => []];
    $quantidadeTotal = 0;
    $valorTotal = 0.0;
    foreach ($itens as $item) {
        $tipo = strtoupper((string)$item['tipo']) === 'MOEDA' ? 'MOEDA' : 'CEDULA';
        $grupos[$tipo][] = $item;
        $quantidadeTotal += (int)$item['quantidade_repor'];
        $valorTotal += (float)$item['valor_reposicao'];
    }

    $mensagem = "*ALERTA GERENCIAL - REPOSICAO DA TESOURARIA*\n\n";
    $mensagem .= "Empresa: {$empresa}\n";
    $mensagem .= "Verificacao: " . date('d/m/Y H:i') . "\n\n";
    $mensagem .= "Foram identificadas denominacoes abaixo do estoque minimo:\n";

    foreach (['CEDULA' => 'CEDULAS', 'MOEDA' => 'MOEDAS'] as $tipo => $titulo) {
        if (empty($grupos[$tipo])) {
            continue;
        }
        $mensagem .= "\n*{$titulo}*\n";
        foreach ($grupos[$tipo] as $item) {
            $mensagem .= (string)$item['descricao'] . "\n";
            $mensagem .= "Atual: " . (int)$item['quantidade_atual']
                . " | Minimo: " . (int)$item['quantidade_minima']
                . " | Repor: " . (int)$item['quantidade_repor'] . "\n";
            $mensagem .= "Valor para reposicao: R$ "
                . number_format((float)$item['valor_reposicao'], 2, ',', '.') . "\n";
        }
    }

    $mensagem .= "\n*RESUMO*\n";
    $mensagem .= count($itens) . " denominacao(oes) abaixo do minimo\n";
    $mensagem .= $quantidadeTotal . " unidade(s) para reposicao\n";
    $mensagem .= "Valor estimado: R$ " . number_format($valorTotal, 2, ',', '.') . "\n\n";
    $mensagem .= "Favor providenciar a reposicao da tesouraria.";
    return $mensagem;
}

function whatsappInventarioTesouraria(PDO $pdo, int $empresaId): array
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM tesouraria_movimentacoes_detalhes d
        INNER JOIN tesouraria_movimentacoes m ON m.id = d.movimentacao_id
        WHERE m.empresa_id = ?
    ");
    $stmt->execute([$empresaId]);
    $disponivel = (int)$stmt->fetchColumn() > 0;

    $grupos = ['CEDULA' => [], 'MOEDA' => []];
    $alertas = [];
    $totais = ['CEDULA' => 0.0, 'MOEDA' => 0.0, 'GERAL' => 0.0];
    foreach (listarEstoqueMinimo($pdo, $empresaId) as $item) {
        $tipo = strtoupper((string)$item['tipo']) === 'MOEDA' ? 'MOEDA' : 'CEDULA';
        $atual = (int)$item['quantidade_atual'];
        $minimo = max(0, (int)$item['quantidade_minima']);
        $valorTotal = $atual * (float)$item['valor'];

        $item['quantidade_atual'] = $atual;
        $item['quantidade_minima'] = $minimo;
        $item['valor_total'] = $valorTotal;
        if ($atual !== 0) {
            $grupos[$tipo][] = $item;
        }

        $totais[$tipo] += $valorTotal;
        $totais['GERAL'] += $valorTotal;

        if ($minimo > 0 && $atual < $minimo) {
            $item['quantidade_repor'] = $minimo - $atual;
            $alertas[] = $item;
        }
    }

    return [
        'disponivel' => $disponivel,
        'grupos' => $grupos,
        'alertas' => $alertas,
        'totais' => $totais,
    ];
}

function whatsappMensagemInventarioTesouraria(PDO $pdo, int $empresaId): string
{
    $inventario = whatsappInventarioTesouraria($pdo, $empresaId);
    $empresa = whatsappNomeEmpresa($pdo, $empresaId);
    $mensagem = "*INVENTARIO ATUAL DA TESOURARIA*\n\n";
    $mensagem .= "Empresa: {$empresa}\n";
    $mensagem .= "Atualizado em: " . date('d/m/Y H:i') . "\n";

    if (!$inventario['disponivel']) {
        return $mensagem . "\nNao ha movimentacoes de estoque da tesouraria para esta empresa.\n"
            . "Esta verificacao nao gera envio.";
    }

    foreach (['CEDULA' => 'CEDULAS', 'MOEDA' => 'MOEDAS'] as $tipo => $titulo) {
        $mensagem .= "\n*{$titulo}*\n";
        if (empty($inventario['grupos'][$tipo])) {
            $mensagem .= "Nenhuma unidade em estoque.\n";
        } else {
            foreach ($inventario['grupos'][$tipo] as $item) {
                $mensagem .= (string)$item['descricao'] . ': '
                    . (int)$item['quantidade_atual'] . ' un. = R$ '
                    . number_format((float)$item['valor_total'], 2, ',', '.') . "\n";
            }
        }
        $mensagem .= 'Total em ' . strtolower($titulo) . ': R$ '
            . number_format((float)$inventario['totais'][$tipo], 2, ',', '.') . "\n";
    }

    $mensagem .= "\n*TOTAL GERAL: R$ "
        . number_format((float)$inventario['totais']['GERAL'], 2, ',', '.') . "*\n";
    $mensagem .= "\n*ESTOQUE MINIMO*\n";
    if (empty($inventario['alertas'])) {
        $mensagem .= "Todos os itens estao dentro do minimo configurado.";
    } else {
        foreach ($inventario['alertas'] as $item) {
            $mensagem .= '- ' . (string)$item['descricao']
                . ': atual ' . (int)$item['quantidade_atual']
                . ', minimo ' . (int)$item['quantidade_minima']
                . ', faltam ' . (int)$item['quantidade_repor'] . "\n";
        }
        $mensagem = rtrim($mensagem);
    }

    return $mensagem;
}

function whatsappTotaisCuponsFiscais(PDO $pdo, int $empresaId, string $inicio, string $fimInclusivo): array
{
    $fiscaisDisponiveis = false;
    foreach (['armazem_est007_auxiliar', 'armazem_est026_auxiliar'] as $tabela) {
        $stmt = $pdo->prepare("SELECT 1 FROM $tabela WHERE EMPRESA = ? LIMIT 1");
        $stmt->execute([$empresaId]);
        if ($stmt->fetchColumn()) {
            $fiscaisDisponiveis = true;
            break;
        }
    }
    if (!$fiscaisDisponiveis) {
        return ['disponivel' => false, 'cupons' => 0.0, 'notas' => 0.0, 'recebiveis' => 0.0];
    }

    $fim = (new DateTimeImmutable($fimInclusivo))->modify('+1 day')->format('Y-m-d');
    $consultas = [
        'cupons' => "SELECT SUM(COALESCE(TOTGERAL, 0)) FROM armazem_est007_auxiliar
                     WHERE EMPRESA = :empresa AND DTEMISSAO >= :inicio AND DTEMISSAO < :fim
                       AND excluido_firebird = 'N' AND COALESCE(CANCELADO, 'N') <> 'S'
                       AND DTCANCELADO IS NULL",
        'notas' => "SELECT SUM(COALESCE(TOTGERAL, 0)) FROM armazem_est026_auxiliar
                    WHERE EMPRESA = :empresa AND DTEMISSAO >= :inicio AND DTEMISSAO < :fim
                      AND excluido_firebird = 'N' AND DTCANCELADO IS NULL
                      AND DTHRCANCNFE IS NULL
                      AND (SITUACAONF IS NULL OR UPPER(TRIM(SITUACAONF)) NOT IN ('C', 'CANCELADA', 'CANCELADO'))",
        'recebiveis' => "SELECT SUM(COALESCE(valor_bruto, 0)) FROM armazem_conciliacao_recebimentos
                         WHERE empresa_id = :empresa AND data_venda >= :inicio AND data_venda < :fim
                           AND CMCONTADOR IN (1, 2, 3, 12)",
    ];
    $totais = ['disponivel' => true];
    foreach ($consultas as $tipo => $sql) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['empresa' => $empresaId, 'inicio' => $inicio, 'fim' => $fim]);
        $totais[$tipo] = (float)$stmt->fetchColumn();
    }
    return $totais;
}

function whatsappDiaCuponsFiscais(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
}

function whatsappDiferencaCuponsFiscaisCentavos(array $totais): int
{
    return (int)round(($totais['cupons'] + $totais['notas']) * 100)
        - (int)round($totais['recebiveis'] * 100);
}

function whatsappFormatarAlertaCuponsFiscais(array $totais, string $empresa, string $inicio, string $fim): string
{
    $vendas = (int)round(($totais['cupons'] + $totais['notas']) * 100);
    $recebiveis = (int)round($totais['recebiveis'] * 100);
    $diferenca = whatsappDiferencaCuponsFiscaisCentavos($totais);
    $moeda = static function (int $centavos): string {
        return ($centavos < 0 ? '-R$ ' : 'R$ ') . number_format(abs($centavos) / 100, 2, ',', '.');
    };

    $mensagem = "*ALERTA | CUPONS FISCAIS*\n";
    $mensagem .= 'Empresa: ' . $empresa . "\n";
    $mensagem .= 'Periodo: ' . date('d/m/Y', strtotime($inicio)) . ' a ' . date('d/m/Y', strtotime($fim)) . "\n\n";
    $mensagem .= 'Vendas em cupons e notas: ' . $moeda($vendas) . "\n";
    $mensagem .= 'Recebiveis: ' . $moeda($recebiveis) . "\n";
    $mensagem .= '*Diferenca: ' . $moeda($diferenca) . "*\n\n";
    $mensagem .= $diferenca < 0 ? '*PROVIDENCIAR REGULARIZACAO*' : 'Diferenca nao negativa. Nenhuma mensagem sera enviada.';
    return $mensagem;
}

function whatsappMensagemAlertaCuponsFiscais(PDO $pdo, int $empresaId): string
{
    $dia = whatsappDiaCuponsFiscais();
    $inicio = substr($dia, 0, 7) . '-01';
    $totais = whatsappTotaisCuponsFiscais($pdo, $empresaId, $inicio, $dia);
    if (!$totais['disponivel']) {
        return '*ALERTA | CUPONS FISCAIS*' . "\n\nDados fiscais auxiliares ainda nao sincronizados para esta empresa. Nenhuma mensagem sera enviada.";
    }
    return whatsappFormatarAlertaCuponsFiscais($totais, whatsappNomeEmpresa($pdo, $empresaId), $inicio, $dia);
}

function whatsappSend(PDO $pdo, array $config, array $destinatario, string $mensagem, ?int $mensagemId, ?int $usuarioId, ?int $rotinaId = null, ?int $agendamentoId = null, ?string $agendamentoPrevistoEm = null): array
{
    $token = trim($config['token'] ?? '');
    $apiBase = rtrim(trim($config['api_base_url'] ?? ''), '/');
    $provedor = strtoupper(trim($config['provedor'] ?? 'WASCRIPT'));
    $instancia = trim($config['instancia'] ?? '');
    if ($provedor === 'EVOLUTION') {
        $token = trim($config['evolution_token'] ?? '');
        $apiBase = rtrim(trim($config['evolution_api_base_url'] ?? ''), '/');
    }
    $numero = trim($destinatario['numero'] ?? '');
    $nome = trim($destinatario['nome'] ?? '');

    if ($token === '' || $apiBase === '') {
        return whatsappRegisterSend($pdo, $mensagemId, $destinatario, $mensagem, 'ERRO', null, 'Token ou URL da API nao configurado.', $usuarioId, $rotinaId, $agendamentoId, $agendamentoPrevistoEm);
    }

    if ($numero === '') {
        return whatsappRegisterSend($pdo, $mensagemId, $destinatario, $mensagem, 'ERRO', null, 'Numero do destinatario vazio.', $usuarioId, $rotinaId, $agendamentoId, $agendamentoPrevistoEm);
    }

    if ($provedor === 'EVOLUTION') {
        if ($instancia === '') {
            return whatsappRegisterSend($pdo, $mensagemId, $destinatario, $mensagem, 'ERRO', null, 'Instancia da Evolution API nao configurada.', $usuarioId, $rotinaId, $agendamentoId, $agendamentoPrevistoEm);
        }
        if (strtoupper(trim($destinatario['tipo'] ?? 'PESSOA')) === 'GRUPO') {
            $numero = preg_replace('/\D+/', '', preg_replace('/@g\.us$/i', '', $numero)) . '@g.us';
        }
        $url = $apiBase . '/message/sendText/' . rawurlencode($instancia);
        $payload = ['number' => $numero, 'text' => $mensagem];
        $headers = ['Content-Type: application/json', 'apikey: ' . $token];
    } else {
        $url = $apiBase . '/' . rawurlencode($token);
        $payload = ['phone' => $numero, 'message' => $mensagem];
        $headers = ['Content-Type: application/json'];
    }

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);

    $response = curl_exec($ch);
    $curlError = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false) {
        return whatsappRegisterSend($pdo, $mensagemId, $destinatario, $mensagem, 'ERRO', null, $curlError ?: 'Erro desconhecido no cURL.', $usuarioId, $rotinaId, $agendamentoId, $agendamentoPrevistoEm);
    }

    $decoded = json_decode($response, true);
    $apiSuccess = is_array($decoded) && array_key_exists('success', $decoded) ? (bool)$decoded['success'] : ($httpCode >= 200 && $httpCode < 300);
    $status = $apiSuccess ? 'OK' : 'ERRO';
    $erro = $apiSuccess ? null : ('HTTP ' . $httpCode . ' - ' . $response);

    return whatsappRegisterSend($pdo, $mensagemId, $destinatario, $mensagem, $status, $response, $erro, $usuarioId, $rotinaId, $agendamentoId, $agendamentoPrevistoEm);
}

function whatsappSendDocument(PDO $pdo, array $config, array $destinatario, string $mensagemRegistro, string $arquivoPdf, string $nomeArquivo, ?int $usuarioId, ?int $rotinaId = null, ?int $agendamentoId = null, ?string $agendamentoPrevistoEm = null): array
{
    $token = trim($config['token'] ?? '');
    $apiBase = rtrim(trim($config['api_base_url'] ?? ''), '/');
    $provedor = strtoupper(trim($config['provedor'] ?? 'WASCRIPT'));
    $instancia = trim($config['instancia'] ?? '');
    if ($provedor === 'EVOLUTION') {
        $token = trim($config['evolution_token'] ?? '');
        $apiBase = rtrim(trim($config['evolution_api_base_url'] ?? ''), '/');
    }
    $numero = trim($destinatario['numero'] ?? '');

    if ($token === '' || $apiBase === '') {
        return whatsappRegisterSend($pdo, null, $destinatario, $mensagemRegistro, 'ERRO', null, 'Token ou URL da API nao configurado.', $usuarioId, $rotinaId, $agendamentoId, $agendamentoPrevistoEm);
    }

    if ($numero === '') {
        return whatsappRegisterSend($pdo, null, $destinatario, $mensagemRegistro, 'ERRO', null, 'Numero do destinatario vazio.', $usuarioId, $rotinaId, $agendamentoId, $agendamentoPrevistoEm);
    }

    if (!is_file($arquivoPdf)) {
        return whatsappRegisterSend($pdo, null, $destinatario, $mensagemRegistro, 'ERRO', null, 'Arquivo PDF nao encontrado.', $usuarioId, $rotinaId, $agendamentoId, $agendamentoPrevistoEm);
    }

    $base64Puro = base64_encode((string)file_get_contents($arquivoPdf));
    $base64DataUrl = 'data:application/pdf;base64,' . $base64Puro;
    if ($provedor === 'EVOLUTION') {
        if ($instancia === '') {
            return whatsappRegisterSend($pdo, null, $destinatario, $mensagemRegistro, 'ERRO', null, 'Instancia da Evolution API nao configurada.', $usuarioId, $rotinaId, $agendamentoId, $agendamentoPrevistoEm);
        }
        if (strtoupper(trim($destinatario['tipo'] ?? 'PESSOA')) === 'GRUPO') {
            $numero = preg_replace('/\D+/', '', preg_replace('/@g\.us$/i', '', $numero)) . '@g.us';
        }
        $url = $apiBase . '/message/sendMedia/' . rawurlencode($instancia);
        $payload = [
            'number' => $numero,
            'mediatype' => 'document',
            'mimetype' => 'application/pdf',
            'caption' => $mensagemRegistro,
            'media' => $base64Puro,
            'fileName' => $nomeArquivo,
        ];
        $headers = ['Content-Type: application/json', 'apikey: ' . $token];
    } else {
        $apiDocumento = str_replace('/enviar-texto', '/enviar-documento', $apiBase);
        if ($apiDocumento === $apiBase && substr($apiDocumento, -4) !== '/api') {
            $apiDocumento = preg_replace('#/api/[^/]+$#', '/api/enviar-documento', $apiDocumento);
        }
        $url = rtrim($apiDocumento, '/') . '/' . rawurlencode($token);
        $payload = [
            'phone' => $numero,
            'base64' => $base64DataUrl,
            'name' => $nomeArquivo,
            'message' => $mensagemRegistro,
            'caption' => $mensagemRegistro,
        ];
        $headers = ['Content-Type: application/json'];
    }

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, 45);

    $response = curl_exec($ch);
    $curlError = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false) {
        return whatsappRegisterSend($pdo, null, $destinatario, $mensagemRegistro, 'ERRO', null, $curlError ?: 'Erro desconhecido no cURL.', $usuarioId, $rotinaId, $agendamentoId, $agendamentoPrevistoEm);
    }

    $decoded = json_decode($response, true);
    $apiSuccess = is_array($decoded) && array_key_exists('success', $decoded) ? (bool)$decoded['success'] : ($httpCode >= 200 && $httpCode < 300);
    $status = $apiSuccess ? 'OK' : 'ERRO';
    $erro = $apiSuccess ? null : ('HTTP ' . $httpCode . ' - ' . $response);

    return whatsappRegisterSend($pdo, null, $destinatario, $mensagemRegistro, $status, $response, $erro, $usuarioId, $rotinaId, $agendamentoId, $agendamentoPrevistoEm);
}

function whatsappRegisterSend(PDO $pdo, ?int $mensagemId, array $destinatario, string $mensagem, string $status, ?string $resposta, ?string $erro, ?int $usuarioId, ?int $rotinaId = null, ?int $agendamentoId = null, ?string $agendamentoPrevistoEm = null): array
{
    $empresaId = (int)($destinatario['empresa_id'] ?? 1);
    $dadosResposta = $resposta !== null ? json_decode($resposta, true) : null;
    $evolutionId = is_array($dadosResposta) ? (string)($dadosResposta['key']['id'] ?? '') : '';
    $entregaStatus = $status === 'OK' && $evolutionId !== '' ? 'PENDENTE' : null;
    $stmt = $pdo->prepare("
        INSERT INTO whatsapp_envios
            (empresa_id, rotina_id, agendamento_id, agendamento_previsto_em, mensagem_id, destinatario_id, destino_nome, destino_numero, mensagem, status, resposta_api, mensagem_evolution_id, entrega_status, erro, usuario_id)
        VALUES
            (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        $empresaId,
        $rotinaId,
        $agendamentoId,
        $agendamentoPrevistoEm,
        $mensagemId,
        $destinatario['id'] ?? null,
        $destinatario['nome'] ?? '',
        $destinatario['numero'] ?? '',
        $mensagem,
        $status,
        $resposta,
        $evolutionId !== '' ? $evolutionId : null,
        $entregaStatus,
        $erro,
        $usuarioId,
    ]);

    return [
        'status' => $status,
        'destino' => $destinatario['nome'] ?? '',
        'erro' => $erro,
        'envio_id' => (int)$pdo->lastInsertId(),
        'entrega_status' => $entregaStatus,
    ];
}

function whatsappRotinaPorCodigo(PDO $pdo, string $codigo): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM whatsapp_rotinas WHERE codigo = ? AND empresa_id = ?");
    $stmt->execute([$codigo, (int)($_SESSION['empresa_id'] ?? 1)]);
    $rotina = $stmt->fetch(PDO::FETCH_ASSOC);
    return $rotina ?: null;
}

function whatsappDestinatariosRotina(PDO $pdo, int $rotinaId): array
{
    $stmt = $pdo->prepare("
        SELECT d.*
        FROM whatsapp_rotina_destinatarios rd
        INNER JOIN whatsapp_destinatarios d ON d.id = rd.destinatario_id
        WHERE rd.rotina_id = ?
          AND d.empresa_id = (
              SELECT empresa_id FROM whatsapp_rotinas WHERE id = ?
          )
          AND d.ativo = 'S'
        ORDER BY d.tipo, d.nome
    ");
    $stmt->execute([$rotinaId, $rotinaId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function whatsappEnviarRotina(PDO $pdo, array $rotina, string $mensagem, ?int $mensagemId, ?int $usuarioId): array
{
    if (($rotina['gerador_sistema'] ?? '') === 'pendencias_fechamento_mensal' && trim($mensagem) === '') {
        return ['ok'=>0, 'falha'=>0, 'ignorado'=>1, 'motivo'=>'Sem pendências de fechamento mensal'];
    }
    $empresaId = (int)($rotina['empresa_id'] ?? 1);
    $config = whatsappConfig($pdo, $empresaId);
    if (!$config || $config['ativo'] !== 'S') {
        throw new Exception('Configuracao do WhatsApp inativa.');
    }

    if (($rotina['ativo'] ?? 'N') !== 'S') {
        throw new Exception('Rotina inativa.');
    }

    if (($rotina['origem_mensagem'] ?? 'TEXTO') === 'SISTEMA' && ($rotina['gerador_sistema'] ?? '') === 'alerta_cupons_fiscais') {
        $dia = whatsappDiaCuponsFiscais();
        $totais = whatsappTotaisCuponsFiscais($pdo, $empresaId, substr($dia, 0, 7) . '-01', $dia);
        if (!$totais['disponivel']) {
            return ['ok' => 0, 'falha' => 0, 'ignorado' => 1, 'motivo' => 'Dados fiscais auxiliares indisponiveis'];
        }
        if (whatsappDiferencaCuponsFiscaisCentavos($totais) >= 0) {
            return ['ok' => 0, 'falha' => 0, 'ignorado' => 1, 'motivo' => 'Diferenca de cupons fiscais nao negativa'];
        }
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM whatsapp_envios
            WHERE empresa_id = ? AND rotina_id = ? AND status = 'OK'
              AND enviado_em >= ? AND enviado_em < ?
        ");
        $dia = whatsappDiaCuponsFiscais();
        $stmt->execute([$empresaId, (int)$rotina['id'], $dia, (new DateTimeImmutable($dia))->modify('+1 day')->format('Y-m-d')]);
        if ((int)$stmt->fetchColumn() > 0) {
            return ['ok' => 0, 'falha' => 0, 'ignorado' => 1, 'motivo' => 'Alerta de cupons fiscais ja enviado hoje'];
        }
    }

    if (($rotina['origem_mensagem'] ?? 'TEXTO') === 'SISTEMA' && ($rotina['gerador_sistema'] ?? '') === 'reposicao_tesouraria') {
        if (empty(whatsappItensReposicaoTesouraria($pdo, $empresaId))) {
            return ['ok' => 0, 'falha' => 0, 'ignorado' => 1, 'motivo' => 'Estoque dentro dos limites configurados'];
        }

        if (($rotina['evitar_duplicidade_diaria'] ?? 'N') === 'S') {
            $stmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM whatsapp_envios
                WHERE empresa_id = ?
                  AND rotina_id = ?
                  AND status = 'OK'
                  AND enviado_em >= CURDATE()
                  AND enviado_em < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
            ");
            $stmt->execute([$empresaId, (int)$rotina['id']]);
            if ((int)$stmt->fetchColumn() > 0) {
                return ['ok' => 0, 'falha' => 0, 'ignorado' => 1, 'motivo' => 'Alerta de reposicao ja enviado hoje'];
            }
        }
    }

    if (($rotina['origem_mensagem'] ?? 'TEXTO') === 'SISTEMA' && ($rotina['gerador_sistema'] ?? '') === 'inventario_tesouraria') {
        $inventario = whatsappInventarioTesouraria($pdo, $empresaId);
        if (!$inventario['disponivel']) {
            return ['ok' => 0, 'falha' => 0, 'ignorado' => 1, 'motivo' => 'Sem dados de estoque da tesouraria'];
        }

        if (($rotina['evitar_duplicidade_diaria'] ?? 'N') === 'S') {
            $stmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM whatsapp_envios
                WHERE empresa_id = ?
                  AND rotina_id = ?
                  AND status = 'OK'
                  AND enviado_em >= CURDATE()
                  AND enviado_em < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
            ");
            $stmt->execute([$empresaId, (int)$rotina['id']]);
            if ((int)$stmt->fetchColumn() > 0) {
                return ['ok' => 0, 'falha' => 0, 'ignorado' => 1, 'motivo' => 'Inventario da tesouraria ja enviado hoje'];
            }
        }
    }

    if (($rotina['origem_mensagem'] ?? 'TEXTO') === 'SISTEMA' && ($rotina['gerador_sistema'] ?? '') === 'fechamento_compras_clientes_pdf') {
        $resultado = whatsappEnviarFechamentoComprasClientesPdf($pdo, $config, $rotina, $usuarioId);
        $stmt = $pdo->prepare("UPDATE whatsapp_rotinas SET ultima_execucao = NOW() WHERE id = ?");
        $stmt->execute([(int)$rotina['id']]);
        whatsappAtualizarProximaExecucao($pdo, (int)$rotina['id']);
        return $resultado;
    }

    if (($rotina['origem_mensagem'] ?? 'TEXTO') === 'SISTEMA' && ($rotina['gerador_sistema'] ?? '') === 'unimed_responsaveis_pdf') {
        $resultado = whatsappEnviarUnimedResponsaveisPdf($pdo, $config, $rotina, $usuarioId);
        $stmt = $pdo->prepare("UPDATE whatsapp_rotinas SET ultima_execucao = NOW() WHERE id = ?");
        $stmt->execute([(int)$rotina['id']]);
        whatsappAtualizarProximaExecucao($pdo, (int)$rotina['id']);
        return $resultado;
    }

    if (($rotina['origem_mensagem'] ?? 'TEXTO') === 'SISTEMA' && ($rotina['gerador_sistema'] ?? '') === 'analise_performance_pdf') {
        $resultado = whatsappEnviarAnalisePerformancePdf($pdo, $config, $rotina, $mensagem, $usuarioId);
        $stmt = $pdo->prepare("UPDATE whatsapp_rotinas SET ultima_execucao = NOW() WHERE id = ?");
        $stmt->execute([(int)$rotina['id']]);
        whatsappAtualizarProximaExecucao($pdo, (int)$rotina['id']);
        return $resultado;
    }

    $destinatarios = whatsappDestinatariosRotina($pdo, (int)$rotina['id']);
    if (empty($destinatarios)) {
        throw new Exception('Nenhum destinatario ativo vinculado a rotina.');
    }

    $ok = 0;
    $falha = 0;
    $pendente = 0;
    $agendamentoId = (int)($rotina['agendamento_id'] ?? 0);
    $previstoEm = trim((string)($rotina['agendamento_previsto_em'] ?? ''));
    $consultarTentativas = null;
    if ($agendamentoId > 0 && $previstoEm !== '') {
        $consultarTentativas = $pdo->prepare("
            SELECT id, status, entrega_status, enviado_em,
                   TIMESTAMPDIFF(SECOND, enviado_em, NOW()) AS idade_segundos
            FROM whatsapp_envios
            WHERE agendamento_id = ?
              AND agendamento_previsto_em = ?
              AND destinatario_id = ?
            ORDER BY id DESC
        ");
    }

    foreach ($destinatarios as $destinatario) {
        if ($consultarTentativas) {
            $consultarTentativas->execute([$agendamentoId, $previstoEm, (int)$destinatario['id']]);
            $tentativas = $consultarTentativas->fetchAll(PDO::FETCH_ASSOC);
            $ultima = $tentativas[0] ?? null;
            // Um HTTP de sucesso da Evolution significa que a mensagem foi aceita.
            // O ACK posterior nem sempre e emitido para grupos e serve apenas para auditoria.
            if ($ultima && ($ultima['status'] ?? '') === 'OK') {
                $ok++;
                continue;
            }
            if ($ultima && ($ultima['status'] ?? '') === 'ERRO' && (int)$ultima['idade_segundos'] < 240) {
                $pendente++;
                continue;
            }
            if (count($tentativas) >= 3) {
                $falha++;
                continue;
            }
        }

        $resultado = whatsappSend(
            $pdo,
            $config,
            $destinatario,
            $mensagem,
            $mensagemId,
            $usuarioId,
            (int)$rotina['id'],
            $agendamentoId > 0 ? $agendamentoId : null,
            $previstoEm !== '' ? $previstoEm : null
        );
        if ($resultado['status'] === 'OK') {
            $ok++;
        } else {
            $falha++;
        }
    }

    if ($falha === 0 && $pendente === 0) {
        $stmt = $pdo->prepare("UPDATE whatsapp_rotinas SET ultima_execucao = NOW() WHERE id = ?");
        $stmt->execute([(int)$rotina['id']]);
        whatsappAtualizarProximaExecucao($pdo, (int)$rotina['id']);
    }

    return ['ok' => $ok, 'falha' => $falha, 'pendente' => $pendente];
}

function whatsappCalcularProximaExecucao(array $rotina, ?DateTime $base = null): ?string
{
    $periodicidade = $rotina['periodicidade'] ?? 'MANUAL';
    if ($periodicidade === 'MANUAL') {
        return null;
    }

    $fuso = new DateTimeZone('America/Sao_Paulo');
    $base = $base ? clone $base : new DateTime('now', $fuso);
    $base->setTimezone($fuso);
    $horario = trim((string)($rotina['horario'] ?? ''));
    if ($horario === '') {
        $horario = '08:00:00';
    }

    $diasSemana = array_filter(array_map('intval', explode(',', (string)($rotina['dias_semana'] ?? ''))));
    if ($periodicidade === 'DIARIO' && !empty($diasSemana) && count(array_unique($diasSemana)) < 7) {
        $periodicidade = 'SEMANAL';
    }

    if ($periodicidade === 'DIARIO') {
        $proxima = new DateTime($base->format('Y-m-d') . ' ' . $horario, $fuso);
        if ($proxima <= $base) {
            $proxima->modify('+1 day');
        }
        return $proxima->format('Y-m-d H:i:s');
    }

    if ($periodicidade === 'SEMANAL') {
        $dias = $diasSemana;
        if (empty($dias)) {
            $dias = [(int)$base->format('N')];
        }

        for ($i = 0; $i <= 14; $i++) {
            $candidata = clone $base;
            if ($i > 0) {
                $candidata->modify('+' . $i . ' day');
            }

            if (in_array((int)$candidata->format('N'), $dias, true)) {
                $proxima = new DateTime($candidata->format('Y-m-d') . ' ' . $horario, $fuso);
                if ($proxima > $base) {
                    return $proxima->format('Y-m-d H:i:s');
                }
            }
        }
    }

    if ($periodicidade === 'MENSAL') {
        $diaMes = (int)($rotina['dia_mes'] ?? 1);
        $diaMes = max(1, min(31, $diaMes));

        for ($i = 0; $i <= 13; $i++) {
            $mes = clone $base;
            $mes->modify('first day of +' . $i . ' month');
            $ultimoDia = (int)$mes->format('t');
            $dia = min($diaMes, $ultimoDia);
            $proxima = new DateTime($mes->format('Y-m-') . str_pad((string)$dia, 2, '0', STR_PAD_LEFT) . ' ' . $horario, $fuso);
            if ($proxima > $base) {
                return $proxima->format('Y-m-d H:i:s');
            }
        }
    }

    return null;
}

function whatsappAtualizarProximaExecucao(PDO $pdo, int $rotinaId): void
{
    $stmt = $pdo->prepare("SELECT * FROM whatsapp_rotinas WHERE id = ?");
    $stmt->execute([$rotinaId]);
    $rotina = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$rotina) {
        return;
    }

    $proxima = whatsappCalcularProximaExecucao($rotina);
    $stmt = $pdo->prepare("UPDATE whatsapp_rotinas SET proxima_execucao = ? WHERE id = ?");
    $stmt->execute([$proxima, $rotinaId]);
}

function whatsappAtualizarProximaAgendamento(PDO $pdo, int $agendamentoId): void
{
    $stmt = $pdo->prepare("SELECT * FROM whatsapp_rotina_agendamentos WHERE id = ?");
    $stmt->execute([$agendamentoId]);
    $agendamento = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$agendamento) {
        return;
    }

    $proxima = (($agendamento['ativo'] ?? 'N') === 'S') ? whatsappCalcularProximaExecucao($agendamento) : null;
    $stmt = $pdo->prepare("UPDATE whatsapp_rotina_agendamentos SET proxima_execucao = ? WHERE id = ?");
    $stmt->execute([$proxima, $agendamentoId]);
}

function whatsappMensagemRotina(PDO $pdo, array $rotina): array
{
    $empresaId = (int)($rotina['empresa_id'] ?? 1);

    if (($rotina['origem_mensagem'] ?? 'TEXTO') === 'SISTEMA') {
        $gerador = $rotina['gerador_sistema'] ?? '';

        if ($gerador === 'resumo_diario') {
            return [whatsappMensagemResumoDiario($pdo, $empresaId), null];
        }

        if ($gerador === 'acompanhamento_vendas') {
            return [whatsappMensagemAcompanhamentoVendas($pdo, null, $empresaId), null];
        }

        if ($gerador === 'conciliacao_tesouraria') {
            return [whatsappMensagemConciliacaoTesouraria($pdo, $empresaId), null];
        }

        if ($gerador === 'pendencias_fechamento_mensal') {
            return [whatsappMensagemPendenciasFechamento($pdo, $empresaId), null];
        }

        if ($gerador === 'clientes_vencidos') {
            return [whatsappMensagemClientesVencidos($pdo, null, $empresaId), null];
        }

        if ($gerador === 'agenda_financeira') {
            return [whatsappMensagemAgendaFinanceira($pdo, null, $empresaId), null];
        }

        if ($gerador === 'fechamento_compras_clientes_pdf') {
            return [whatsappMensagemFechamentoComprasClientesPreview($pdo, null, $empresaId), null];
        }

        if ($gerador === 'unimed_responsaveis_pdf') {
            return [whatsappMensagemUnimedPreview($pdo, $empresaId), null];
        }

        if ($gerador === 'analise_performance_pdf') {
            return [whatsappMensagemAnalisePerformancePreview($pdo, $empresaId), null];
        }

        if ($gerador === 'apresentacao_caixa' || $gerador === 'apresentacao_caixa_1') {
            return [whatsappMensagemApresentacaoCaixa($pdo, null, $empresaId), null];
        }

        if ($gerador === 'caixa_dia_anterior') {
            return [whatsappMensagemCaixaDiaAnterior($pdo, null, $empresaId), null];
        }

        if ($gerador === 'conferencia_caixa_detalhada') {
            return [whatsappMensagemConferenciaCaixaDetalhada($pdo, null, $empresaId), null];
        }

        if ($gerador === 'reposicao_tesouraria') {
            return [whatsappMensagemReposicaoTesouraria($pdo, $empresaId), null];
        }

        if ($gerador === 'inventario_tesouraria') {
            return [whatsappMensagemInventarioTesouraria($pdo, $empresaId), null];
        }

        if ($gerador === 'alerta_cupons_fiscais') {
            return [whatsappMensagemAlertaCuponsFiscais($pdo, $empresaId), null];
        }

        throw new Exception('Gerador de mensagem do sistema nao encontrado.');
    }

    $mensagemId = (int)($rotina['mensagem_id'] ?? 0);
    if ($mensagemId <= 0) {
        throw new Exception('Esta rotina nao possui mensagem vinculada.');
    }

    $stmt = $pdo->prepare("SELECT * FROM whatsapp_mensagens WHERE id = ? AND empresa_id = ? AND ativo = 'S'");
    $stmt->execute([$mensagemId, $empresaId]);
    $mensagemRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$mensagemRow) {
        throw new Exception('Mensagem ativa da rotina nao encontrada.');
    }

    return [$mensagemRow['conteudo'], $mensagemId];
}

function whatsappExecutarAgendamentos(PDO $pdo): array
{
    $stmt = $pdo->query("
        SELECT
            a.id AS agendamento_id,
            a.proxima_execucao AS agendamento_previsto_em,
            r.*
        FROM whatsapp_rotina_agendamentos a
        INNER JOIN whatsapp_rotinas r ON r.id = a.rotina_id
        WHERE r.ativo = 'S'
          AND a.ativo = 'S'
          AND a.proxima_execucao IS NOT NULL
          AND a.proxima_execucao <= NOW()
        ORDER BY a.proxima_execucao ASC, a.id ASC
        LIMIT 10
    ");
    $rotinas = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Uma ocorrencia interrompida e retomada somente depois dos horarios novos.
    // Assim, mesmo que ela volte a exceder o limite do servidor, nao prende a fila atual.
    $stmtInterrompida = $pdo->query("
        SELECT
            a.id AS agendamento_id,
            e.previsto_em AS agendamento_previsto_em,
            r.*
        FROM whatsapp_agendamento_execucoes e
        INNER JOIN whatsapp_rotina_agendamentos a ON a.id = e.agendamento_id
        INNER JOIN whatsapp_rotinas r ON r.id = a.rotina_id
        WHERE e.status = 'ERRO'
          AND e.tentativas < 3
          AND e.detalhes = 'Execucao interrompida antes da finalizacao pelo servidor.'
          AND r.ativo = 'S'
          AND a.ativo = 'S'
        ORDER BY e.previsto_em ASC, e.id ASC
        LIMIT 1
    ");
    $interrompida = $stmtInterrompida->fetch(PDO::FETCH_ASSOC);
    if ($interrompida) {
        $rotinas[] = $interrompida;
    }

    $resultado = [];
    foreach ($rotinas as $rotina) {
        $agendamentoId = (int)$rotina['agendamento_id'];
        $previstoEm = (string)$rotina['agendamento_previsto_em'];
        if (whatsappAgendamentoAtrasado((string)$rotina['agendamento_previsto_em'])) {
            $pdo->prepare("INSERT IGNORE INTO whatsapp_agendamentos_ignorados (agendamento_id,empresa_id,previsto_em,motivo) VALUES (?,?,?,'Agendamento de dia anterior')")
                ->execute([$agendamentoId,(int)$rotina['empresa_id'],$previstoEm]);
            whatsappAtualizarProximaAgendamento($pdo, $agendamentoId);
            whatsappFinalizarExecucaoAgendamento($pdo, $agendamentoId, $previstoEm, 'IGNORADO', 'Agendamento de dia anterior');
            $resultado[] = ['rotina'=>$rotina['codigo'],'agendamento_id'=>$agendamentoId,'status'=>'IGNORADO_ATRASO'];
            continue;
        }

        $tentativa = whatsappRegistrarInicioAgendamento($pdo, $rotina);
        if ($tentativa > 3) {
            whatsappFinalizarExecucaoAgendamento(
                $pdo,
                $agendamentoId,
                $previstoEm,
                'ERRO',
                'Limite de 3 tentativas atingido. Agendamento avancado para proteger a fila.'
            );
            whatsappAtualizarProximaAgendamento($pdo, $agendamentoId);
            $resultado[] = [
                'rotina' => $rotina['codigo'],
                'agendamento_id' => $agendamentoId,
                'status' => 'ERRO_LIMITE_TENTATIVAS',
            ];
            continue;
        }

        // Avanca antes do trabalho pesado. Se o PHP for encerrado pelo servidor,
        // esta ocorrencia nao permanece bloqueando todos os horarios seguintes.
        whatsappAtualizarProximaAgendamento($pdo, $agendamentoId);

        try {
            list($mensagem, $mensagemId) = whatsappMensagemRotina($pdo, $rotina);
            $envio = whatsappEnviarRotina($pdo, $rotina, $mensagem, $mensagemId, null);
            if (!empty($envio['ignorado'])) {
                $motivo = substr((string)($envio['motivo'] ?? 'Execucao sem envio'), 0, 120);
                $pdo->prepare("INSERT IGNORE INTO whatsapp_agendamentos_ignorados (agendamento_id,empresa_id,previsto_em,motivo) VALUES (?,?,?,?)")
                    ->execute([$agendamentoId, (int)$rotina['empresa_id'], $previstoEm, $motivo]);
                $resultado[] = [
                    'rotina' => $rotina['codigo'],
                    'agendamento_id' => $agendamentoId,
                    'status' => 'IGNORADO',
                    'motivo' => $motivo,
                ];
                $pdo->prepare("UPDATE whatsapp_rotina_agendamentos SET ultima_execucao = NOW() WHERE id = ?")
                    ->execute([$agendamentoId]);
                whatsappFinalizarExecucaoAgendamento($pdo, $agendamentoId, $previstoEm, 'IGNORADO', $motivo);
                continue;
            }
            $falhou = (int)$envio['falha'] > 0 || (int)($envio['pendente'] ?? 0) > 0;
            $resultadoRotina = [
                'rotina' => $rotina['codigo'],
                'agendamento_id' => $agendamentoId,
                'status' => $envio['falha'] > 0
                    ? ($envio['ok'] > 0 ? 'PARCIAL' : 'ERRO')
                    : ((int)($envio['pendente'] ?? 0) > 0 ? 'PENDENTE' : 'OK'),
                'ok' => $envio['ok'],
                'falha' => $envio['falha'],
                'pendente' => (int)($envio['pendente'] ?? 0),
            ];
            $resultado[] = $resultadoRotina;
            if (!$falhou) {
                $stmt = $pdo->prepare("UPDATE whatsapp_rotina_agendamentos SET ultima_execucao = NOW() WHERE id = ?");
                $stmt->execute([$agendamentoId]);
                whatsappFinalizarExecucaoAgendamento($pdo, $agendamentoId, $previstoEm, 'OK', json_encode($resultadoRotina, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            } else {
                $detalhes = json_encode($resultadoRotina, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                whatsappFinalizarExecucaoAgendamento($pdo, $agendamentoId, $previstoEm, 'ERRO', $detalhes);
                if ($tentativa < 3) {
                    whatsappRestaurarAgendamentoParaTentativa($pdo, $agendamentoId, $previstoEm);
                }
            }
        } catch (Throwable $e) {
            whatsappFinalizarExecucaoAgendamento($pdo, $agendamentoId, $previstoEm, 'ERRO', $e->getMessage());
            if ($tentativa < 3) {
                whatsappRestaurarAgendamentoParaTentativa($pdo, $agendamentoId, $previstoEm);
            }
            $resultado[] = [
                'rotina' => $rotina['codigo'],
                'agendamento_id' => $agendamentoId,
                'status' => 'ERRO',
                'erro' => $e->getMessage(),
            ];
        }
    }

    return $resultado;
}

function whatsappRegistrarInicioAgendamento(PDO $pdo, array $rotina): int
{
    $stmt = $pdo->prepare("
        INSERT INTO whatsapp_agendamento_execucoes
            (agendamento_id, rotina_id, empresa_id, previsto_em, status, tentativas, iniciado_em, finalizado_em, detalhes)
        VALUES (?, ?, ?, ?, 'EXECUTANDO', 1, NOW(), NULL, NULL)
        ON DUPLICATE KEY UPDATE
            status = 'EXECUTANDO',
            tentativas = LEAST(tentativas + 1, 255),
            iniciado_em = NOW(),
            finalizado_em = NULL,
            detalhes = NULL
    ");
    $stmt->execute([
        (int)$rotina['agendamento_id'],
        (int)$rotina['id'],
        (int)$rotina['empresa_id'],
        (string)$rotina['agendamento_previsto_em'],
    ]);

    $consulta = $pdo->prepare("SELECT tentativas FROM whatsapp_agendamento_execucoes WHERE agendamento_id = ? AND previsto_em = ?");
    $consulta->execute([(int)$rotina['agendamento_id'], (string)$rotina['agendamento_previsto_em']]);
    return (int)$consulta->fetchColumn();
}

function whatsappFinalizarExecucaoAgendamento(PDO $pdo, int $agendamentoId, string $previstoEm, string $status, ?string $detalhes = null): void
{
    $stmt = $pdo->prepare("
        UPDATE whatsapp_agendamento_execucoes
        SET status = ?, finalizado_em = NOW(), detalhes = ?
        WHERE agendamento_id = ? AND previsto_em = ?
    ");
    $stmt->execute([$status, $detalhes, $agendamentoId, $previstoEm]);
}

function whatsappRestaurarAgendamentoParaTentativa(PDO $pdo, int $agendamentoId, string $previstoEm): void
{
    $stmt = $pdo->prepare("
        UPDATE whatsapp_rotina_agendamentos
        SET proxima_execucao = ?
        WHERE id = ? AND ativo = 'S'
    ");
    $stmt->execute([$previstoEm, $agendamentoId]);
}

function whatsappMarcarExecucoesAgendamentoInterrompidas(PDO $pdo, int $minutos = 10): int
{
    $minutos = max(1, min($minutos, 1440));
    $sql = "
        UPDATE whatsapp_agendamento_execucoes
        SET status = 'ERRO',
            finalizado_em = NOW(),
            detalhes = COALESCE(NULLIF(detalhes, ''), 'Execucao interrompida antes da finalizacao pelo servidor.')
        WHERE status = 'EXECUTANDO'
          AND iniciado_em < DATE_SUB(NOW(), INTERVAL {$minutos} MINUTE)
    ";
    return $pdo->exec($sql);
}

function whatsappAgendamentoAtrasado(string $previsto, ?DateTimeImmutable $agora = null): bool
{
    $agora = $agora ?: new DateTimeImmutable('now');
    $previstoEm = new DateTimeImmutable($previsto);
    return $previstoEm->format('Y-m-d') < $agora->format('Y-m-d');
}

function whatsappStatusEntregaEvolution(array $mensagem): ?string
{
    $atualizacoes = $mensagem['MessageUpdate'] ?? [];
    $ultimaAtualizacao = is_array($atualizacoes) && $atualizacoes ? end($atualizacoes) : [];
    $status = strtoupper((string)($ultimaAtualizacao['status'] ?? $mensagem['status'] ?? ''));
    if (in_array($status, ['DELIVERY_ACK','DELIVERED','READ','PLAYED','3','4','5'], true)) {
        return 'ENTREGUE';
    }
    if (in_array($status, ['ERROR','FAILED','0'], true)) {
        return 'FALHA';
    }
    return null;
}

function whatsappGerencialWebhookUrl(array $config): string
{
    return 'https://www.superdunga.com.br/modulos/whatsapp/webhook_evolution.php?token='
        . rawurlencode((string)($config['webhook_token'] ?? ''));
}

function whatsappGerencialConfigurarWebhook(array $config): array
{
    $url = rtrim((string)$config['evolution_api_base_url'], '/')
        . '/webhook/set/' . rawurlencode((string)$config['instancia']);
    $payload = [
        'webhook' => [
            'enabled' => true,
            'url' => whatsappGerencialWebhookUrl($config),
            'webhookByEvents' => false,
            'webhookBase64' => false,
            'events' => ['MESSAGES_UPDATE', 'SEND_MESSAGE_UPDATE'],
        ],
    ];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'apikey: ' . $config['evolution_token']],
        CURLOPT_TIMEOUT => 30,
    ]);
    $resposta = curl_exec($ch);
    $erroCurl = curl_error($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $ok = $resposta !== false && $http >= 200 && $http < 300;
    return [
        'ok' => $ok,
        'http' => $http,
        'resposta' => $resposta,
        'erro' => $ok ? null : ($resposta === false ? $erroCurl : 'HTTP ' . $http . ' - ' . $resposta),
    ];
}

function whatsappGerencialEventoMensagemId(array $dados, array $payload): string
{
    return trim((string)(
        $dados['key']['id']
        ?? $dados['update']['key']['id']
        ?? $dados['keyId']
        ?? $dados['update']['keyId']
        ?? $dados['message']['key']['id']
        ?? $dados['messageId']
        ?? $payload['messageId']
        ?? $dados['id']
        ?? ''
    ));
}

function whatsappGerencialProcessarWebhook(PDO $pdo, string $token, array $payload): array
{
    $stmt = $pdo->prepare("SELECT * FROM whatsapp_gerencial_config WHERE webhook_token = ? AND webhook_token <> '' LIMIT 1");
    $stmt->execute([$token]);
    $config = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$config) {
        throw new RuntimeException('Token de webhook invalido.');
    }

    $instanciaPayload = $payload['instance'] ?? null;
    $instancia = is_array($instanciaPayload)
        ? (string)($instanciaPayload['instanceName'] ?? $instanciaPayload['name'] ?? '')
        : (string)($instanciaPayload ?? $payload['instanceName'] ?? '');
    if ($instancia !== '' && $instancia !== (string)$config['instancia']) {
        throw new RuntimeException('Instancia do evento nao corresponde ao WhatsApp gerencial.');
    }

    $evento = strtoupper(str_replace(['.', '-'], '_', (string)($payload['event'] ?? '')));
    $dados = $payload['data'] ?? [];
    if (isset($dados[0]) && is_array($dados[0])) {
        $dados = $dados[0];
    }
    $mensagemId = whatsappGerencialEventoMensagemId($dados, $payload);
    $status = strtoupper((string)($dados['update']['status'] ?? $dados['status'] ?? $payload['status'] ?? ''));
    $statusNumerico = ['0'=>'ERROR','1'=>'PENDING','2'=>'SERVER_ACK','3'=>'DELIVERY_ACK','4'=>'READ','5'=>'PLAYED'];
    $status = $statusNumerico[$status] ?? $status;

    $envioId = null;
    $resultado = 'IGNORADO';
    if ($mensagemId !== '') {
        $stmt = $pdo->prepare("SELECT id FROM whatsapp_envios WHERE mensagem_evolution_id = ? ORDER BY id DESC LIMIT 1");
        $stmt->execute([$mensagemId]);
        $envioId = (int)$stmt->fetchColumn();
        if ($envioId > 0) {
            if (in_array($status, ['DELIVERY_ACK','DELIVERED','READ','PLAYED'], true)) {
                $pdo->prepare("UPDATE whatsapp_envios SET entrega_status='ENTREGUE', entregue_em=COALESCE(entregue_em,NOW()), entrega_consultada_em=NOW() WHERE id=?")
                    ->execute([$envioId]);
                $resultado = 'ENTREGUE';
            } elseif (in_array($status, ['ERROR','FAILED'], true)) {
                $pdo->prepare("UPDATE whatsapp_envios SET entrega_status='FALHA', entrega_consultada_em=NOW() WHERE id=?")
                    ->execute([$envioId]);
                $resultado = 'FALHA';
            } else {
                $resultado = 'SEM_ALTERACAO';
            }
        }
    }

    $stmt = $pdo->prepare("INSERT INTO whatsapp_gerencial_webhook_eventos (instancia,evento,mensagem_id,status_recebido,envio_id,resultado) VALUES (?,?,?,?,?,?)");
    $stmt->execute([$instancia ?: null, $evento ?: null, $mensagemId ?: null, $status ?: null, $envioId ?: null, $resultado]);
    return ['resultado'=>$resultado, 'envio_id'=>$envioId, 'mensagem_id'=>$mensagemId, 'status'=>$status];
}

function whatsappAtualizarConfirmacoesGerenciais(PDO $pdo): array
{
    $config = whatsappConfig($pdo);
    if (!$config || strtoupper((string)$config['provedor']) !== 'EVOLUTION') {
        return ['consultados'=>0,'entregues'=>0,'falhas'=>0];
    }
    $anteriores = $pdo->query("SELECT id,resposta_api FROM whatsapp_envios WHERE status='OK' AND entrega_status IS NULL AND resposta_api LIKE '{\"key\":%' AND enviado_em>=DATE_SUB(NOW(),INTERVAL 2 DAY) ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
    $prepararAnterior = $pdo->prepare("UPDATE whatsapp_envios SET mensagem_evolution_id=?,entrega_status='PENDENTE' WHERE id=? AND entrega_status IS NULL");
    foreach ($anteriores as $anterior) {
        $dados = json_decode($anterior['resposta_api'], true);
        $id = (string)($dados['key']['id'] ?? '');
        if ($id !== '') {
            $prepararAnterior->execute([$id,(int)$anterior['id']]);
        }
    }
    $pdo->exec("UPDATE whatsapp_envios SET entrega_status='SEM_CONFIRMACAO' WHERE entrega_status='PENDENTE' AND enviado_em<DATE_SUB(NOW(),INTERVAL 2 DAY)");
    $stmt = $pdo->query("SELECT id,mensagem_evolution_id FROM whatsapp_envios WHERE entrega_status='PENDENTE' ORDER BY entrega_consultada_em IS NULL DESC,entrega_consultada_em,id LIMIT 5");
    $resultado = ['consultados'=>0,'entregues'=>0,'falhas'=>0];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $envio) {
        $url = rtrim((string)$config['evolution_api_base_url'], '/') . '/chat/findMessages/' . rawurlencode((string)$config['instancia']);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['where'=>['key'=>['id'=>$envio['mensagem_evolution_id']]]]),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'apikey: ' . $config['evolution_token']],
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 6,
        ]);
        $resposta = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $pdo->prepare('UPDATE whatsapp_envios SET entrega_consultada_em=NOW() WHERE id=?')->execute([(int)$envio['id']]);
        $resultado['consultados']++;
        if ($resposta === false || $http < 200 || $http >= 300) {
            continue;
        }
        $dados = json_decode($resposta, true);
        foreach (($dados['messages']['records'] ?? []) as $mensagem) {
            if (($mensagem['key']['id'] ?? '') !== $envio['mensagem_evolution_id']) {
                continue;
            }
            $status = whatsappStatusEntregaEvolution($mensagem);
            if ($status === 'ENTREGUE') {
                $pdo->prepare("UPDATE whatsapp_envios SET entrega_status='ENTREGUE',entregue_em=NOW() WHERE id=? AND entrega_status='PENDENTE'")->execute([(int)$envio['id']]);
                $resultado['entregues']++;
            } elseif ($status === 'FALHA') {
                $pdo->prepare("UPDATE whatsapp_envios SET entrega_status='FALHA' WHERE id=? AND entrega_status='PENDENTE'")->execute([(int)$envio['id']]);
                $resultado['falhas']++;
            }
            break;
        }
    }
    return $resultado;
}

function whatsappFechamentoComprasPeriodo(?DateTime $base = null): array
{
    $base = $base ?: new DateTime('now');
    $inicio = (clone $base)->modify('first day of previous month')->setTime(0, 0, 0);
    $fim = (clone $base)->modify('last day of previous month')->setTime(23, 59, 59);

    return [
        'inicio' => $inicio,
        'fim' => $fim,
        'competencia' => $inicio->format('m/Y'),
    ];
}

function whatsappClientesFechamentoCompras(PDO $pdo, int $empresaId, DateTime $fim): array
{
    $stmt = $pdo->prepare("
        SELECT
            c.CLICONTADOR,
            COALESCE(NULLIF(cli.NOME, ''), NULLIF(cli.APELIDO, ''), CONCAT('Cliente ', c.CLICONTADOR)) AS nome_cliente,
            cli.CELULAR AS telefone_cliente,
            c.CRCONTADOR,
            c.NUMDOCORIGEM,
            DATE(COALESCE(v.DTVENDA, c.DTEMISSAO)) AS data_compra,
            COALESCE(NULLIF(c.VLRRESTANTE, 0), c.VLRPARCELA, 0) AS valor_compra
        FROM armazem_cr001 c
        INNER JOIN financeiro_clientes_whatsapp w
            ON w.empresa_id = c.EMPRESA
           AND w.clicontador = c.CLICONTADOR
           AND w.ativo_whatsapp = 'S'
        LEFT JOIN armazem_cr002 cli
            ON cli.EMPRESA = c.EMPRESA
           AND cli.CLICONTADOR = c.CLICONTADOR
        LEFT JOIN armazem_est007 v
            ON v.EMPRESA = c.EMPRESA
           AND v.VENDACONTADOR = c.NUMDOCORIGEM
        WHERE c.EMPRESA = ?
          AND c.CMCONTADOR = 9
          AND (c.STATUS IS NULL OR c.STATUS <> 'QT')
          AND COALESCE(c.excluido_firebird, 'N') <> 'S'
          AND DATE(COALESCE(v.DTVENDA, c.DTEMISSAO)) <= ?
        ORDER BY nome_cliente ASC, data_compra ASC, c.CRCONTADOR ASC
    ");
    $stmt->execute([$empresaId, $fim->format('Y-m-d')]);

    $clientes = [];
    while ($linha = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $clicontador = (int)$linha['CLICONTADOR'];
        if (!isset($clientes[$clicontador])) {
            $clientes[$clicontador] = [
                'clicontador' => $clicontador,
                'nome_cliente' => (string)$linha['nome_cliente'],
                'telefone_cliente' => whatsappNormalizarTelefoneBrasil((string)($linha['telefone_cliente'] ?? '')),
                'compras' => [],
                'total' => 0.0,
            ];
        }

        $valor = (float)$linha['valor_compra'];
        $clientes[$clicontador]['compras'][] = [
            'crcontador' => (int)$linha['CRCONTADOR'],
            'venda' => (string)($linha['NUMDOCORIGEM'] ?? ''),
            'data_compra' => (string)$linha['data_compra'],
            'valor' => $valor,
        ];
        $clientes[$clicontador]['total'] += $valor;
    }

    return array_values(array_filter($clientes, static function (array $cliente): bool {
        return $cliente['telefone_cliente'] !== '' && !empty($cliente['compras']) && (float)$cliente['total'] > 0;
    }));
}

function whatsappNormalizarTelefoneBrasil(string $telefone): string
{
    $digitos = preg_replace('/\D+/', '', $telefone);
    $digitos = ltrim($digitos, '0');
    $tamanho = strlen($digitos);

    if ($tamanho === 11) {
        $digitos = substr($digitos, 0, 2) . substr($digitos, 3);
        return '55' . $digitos;
    }

    if ($tamanho === 10) {
        return '55' . $digitos;
    }

    if ($tamanho === 13 && substr($digitos, 0, 2) === '55') {
        return substr($digitos, 0, 4) . substr($digitos, 5);
    }

    return $digitos;
}

function whatsappNomeEmpresa(PDO $pdo, int $empresaId): string
{
    $stmt = $pdo->prepare("SELECT COALESCE(NULLIF(nome_fantasia, ''), NULLIF(razao_social, ''), CONCAT('Empresa ', id)) FROM empresas WHERE id = ?");
    $stmt->execute([$empresaId]);
    $nome = trim((string)$stmt->fetchColumn());
    return $nome !== '' ? $nome : ('Empresa ' . $empresaId);
}

function whatsappPdfTexto(string $texto): string
{
    $texto = preg_replace('/\s+/', ' ', trim($texto));
    $convertido = iconv('UTF-8', 'ISO-8859-1//TRANSLIT', $texto);
    $texto = $convertido === false ? $texto : $convertido;
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $texto);
}

function whatsappPdfComandoTexto(float $x, float $y, int $tamanho, string $texto, bool $negrito = false): string
{
    $fonte = $negrito ? 'F2' : 'F1';
    return "BT /{$fonte} {$tamanho} Tf 1 0 0 1 " . number_format($x, 2, '.', '') . ' ' . number_format($y, 2, '.', '') . ' Tm (' . whatsappPdfTexto($texto) . ") Tj ET\n";
}

function whatsappPdfRetangulo(float $x, float $y, float $w, float $h, string $cor = '0.93 0.96 1.00'): string
{
    return $cor . " rg\n" . number_format($x, 2, '.', '') . ' ' . number_format($y, 2, '.', '') . ' ' . number_format($w, 2, '.', '') . ' ' . number_format($h, 2, '.', '') . " re f\n";
}

function whatsappGerarPdfFechamentoCliente(string $arquivo, string $empresa, array $cliente, DateTime $fim, string $competencia): void
{
    $largura = 595;
    $altura = 842;
    $margem = 36;
    $linhaAltura = 18;
    $paginas = [];
    $compras = $cliente['compras'];
    $porPaginaPrimeira = 29;
    $porPaginaDemais = 34;
    $indice = 0;
    $paginaNumero = 1;

    do {
        $limite = $paginaNumero === 1 ? $porPaginaPrimeira : $porPaginaDemais;
        $linhasPagina = array_slice($compras, $indice, $limite);
        $indice += count($linhasPagina);
        $conteudo = "";

        $conteudo .= whatsappPdfRetangulo(0, $altura - 86, $largura, 86, '0.07 0.23 0.48');
        $conteudo .= "1 1 1 rg\n";
        $conteudo .= whatsappPdfComandoTexto($margem, $altura - 35, 16, 'FECHAMENTO DE COMPRAS', true);
        $conteudo .= whatsappPdfComandoTexto($margem, $altura - 58, 10, $empresa);
        $conteudo .= whatsappPdfComandoTexto($margem, $altura - 74, 9, 'Competencia: ' . $competencia . ' | Compras ate: ' . $fim->format('d/m/Y'));

        $y = $altura - 122;
        $conteudo .= whatsappPdfRetangulo($margem, $y - 8, $largura - ($margem * 2), 54, '0.94 0.97 1.00');
        $conteudo .= "0 0 0 rg\n";
        $conteudo .= whatsappPdfComandoTexto($margem + 12, $y + 24, 11, 'Cliente: ' . $cliente['nome_cliente'], true);
        $conteudo .= whatsappPdfComandoTexto($margem + 12, $y + 6, 10, 'Telefone: ' . $cliente['telefone_cliente']);
        $conteudo .= whatsappPdfComandoTexto($margem + 330, $y + 6, 10, 'Codigo: ' . (int)$cliente['clicontador']);

        $y -= 50;
        $conteudo .= whatsappPdfRetangulo($margem, $y, $largura - ($margem * 2), 22, '0.86 0.91 0.98');
        $conteudo .= "0 0 0 rg\n";
        $conteudo .= whatsappPdfComandoTexto($margem + 10, $y + 7, 9, 'Data da compra', true);
        $conteudo .= whatsappPdfComandoTexto($margem + 150, $y + 7, 9, 'Venda/CR', true);
        $conteudo .= whatsappPdfComandoTexto($margem + 410, $y + 7, 9, 'Valor da compra', true);
        $y -= 20;

        foreach ($linhasPagina as $linha) {
            $conteudo .= whatsappPdfComandoTexto($margem + 10, $y + 5, 9, date('d/m/Y', strtotime($linha['data_compra'])));
            $doc = trim((string)$linha['venda']) !== '' ? ('Venda ' . $linha['venda']) : ('CR ' . $linha['crcontador']);
            $conteudo .= whatsappPdfComandoTexto($margem + 150, $y + 5, 9, $doc);
            $conteudo .= whatsappPdfComandoTexto($margem + 410, $y + 5, 9, 'R$ ' . number_format((float)$linha['valor'], 2, ',', '.'));
            $y -= $linhaAltura;
        }

        if ($indice >= count($compras)) {
            $y -= 14;
            $conteudo .= whatsappPdfRetangulo($margem, $y - 3, $largura - ($margem * 2), 30, '0.07 0.23 0.48');
            $conteudo .= "1 1 1 rg\n";
            $conteudo .= whatsappPdfComandoTexto($margem + 10, $y + 8, 11, 'Valor total do fechamento', true);
            $conteudo .= whatsappPdfComandoTexto($margem + 390, $y + 8, 11, 'R$ ' . number_format((float)$cliente['total'], 2, ',', '.'), true);
        }

        $conteudo .= "0.40 0.45 0.52 rg\n";
        $conteudo .= whatsappPdfComandoTexto($margem, 24, 8, 'Gerado pelo SuperDunga em ' . date('d/m/Y H:i') . ' - Pagina ' . $paginaNumero);
        $paginas[] = $conteudo;
        $paginaNumero++;
    } while ($indice < count($compras));

    $objetos = [
        1 => "<< /Type /Catalog /Pages 2 0 R >>",
    ];
    $kids = [];
    $fontRegularId = 3 + (count($paginas) * 2);
    $fontBoldId = $fontRegularId + 1;
    $objId = 3;
    foreach ($paginas as $idx => $conteudoPagina) {
        $paginaId = $objId++;
        $conteudoId = $objId++;
        $kids[] = $paginaId . ' 0 R';
        $objetos[$paginaId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$largura} {$altura}] /Resources << /Font << /F1 {$fontRegularId} 0 R /F2 {$fontBoldId} 0 R >> >> /Contents {$conteudoId} 0 R >>";
        $stream = $conteudoPagina;
        $objetos[$conteudoId] = "<< /Length " . strlen($stream) . " >>\nstream\n{$stream}endstream";
    }
    $objetos[2] = "<< /Type /Pages /Kids [" . implode(' ', $kids) . "] /Count " . count($paginas) . " >>";
    $objetos[$fontRegularId] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>";
    $objetos[$fontBoldId] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>";
    ksort($objetos);

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objetos as $id => $objeto) {
        $offsets[$id] = strlen($pdf);
        $pdf .= $id . " 0 obj\n" . $objeto . "\nendobj\n";
    }
    $xref = strlen($pdf);
    $maxObjetoId = max(array_keys($objetos));
    $pdf .= "xref\n0 " . ($maxObjetoId + 1) . "\n0000000000 65535 f \n";
    for ($i = 1; $i <= $maxObjetoId; $i++) {
        $pdf .= str_pad((string)($offsets[$i] ?? 0), 10, '0', STR_PAD_LEFT) . " 00000 n \n";
    }
    $pdf .= "trailer\n<< /Size " . ($maxObjetoId + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";

    $dir = dirname($arquivo);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    file_put_contents($arquivo, $pdf);
}

function whatsappArquivoNomeSeguro(string $texto): string
{
    $texto = iconv('UTF-8', 'ASCII//TRANSLIT', $texto) ?: $texto;
    $texto = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $texto));
    return trim($texto, '_') ?: 'cliente';
}

function whatsappEnviarFechamentoComprasClientesPdf(PDO $pdo, array $config, array $rotina, ?int $usuarioId): array
{
    $empresaId = (int)($rotina['empresa_id'] ?? 1);
    $periodo = whatsappFechamentoComprasPeriodo();
    $empresa = whatsappNomeEmpresa($pdo, $empresaId);
    $clientes = whatsappClientesFechamentoCompras($pdo, $empresaId, $periodo['fim']);

    $ok = 0;
    $falha = 0;
    $baseDir = dirname(__DIR__, 2) . '/storage/whatsapp_fechamentos/empresa_' . $empresaId . '/' . $periodo['fim']->format('Y_m');

    foreach ($clientes as $cliente) {
        $nomeSeguro = whatsappArquivoNomeSeguro($cliente['nome_cliente']);
        $nomeArquivo = 'fechamento_compras_' . $periodo['fim']->format('Ym') . '_' . $nomeSeguro . '.pdf';
        $arquivo = $baseDir . '/' . $nomeArquivo;
        whatsappGerarPdfFechamentoCliente($arquivo, $empresa, $cliente, $periodo['fim'], $periodo['competencia']);

        $destinatario = [
            'id' => null,
            'empresa_id' => $empresaId,
            'nome' => $cliente['nome_cliente'],
            'numero' => $cliente['telefone_cliente'],
        ];
        $texto = 'Ola ' . $cliente['nome_cliente'] . ', segue o fechamento das suas compras!';

        $textoResultado = whatsappSend($pdo, $config, $destinatario, $texto, null, $usuarioId, (int)$rotina['id']);
        $pdfResultado = whatsappSendDocument($pdo, $config, $destinatario, 'PDF fechamento compras: ' . $nomeArquivo, $arquivo, $nomeArquivo, $usuarioId, (int)$rotina['id']);

        if ($textoResultado['status'] === 'OK' && $pdfResultado['status'] === 'OK') {
            $ok++;
        } else {
            $falha++;
        }
    }

    return ['ok' => $ok, 'falha' => $falha];
}

function whatsappMensagemAnalisePerformancePreview(PDO $pdo, int $empresaId): string
{
    $inicio = date('Y-m-01');
    $fim = max($inicio, date('Y-m-d', strtotime('-1 day')));

    $msg = "*ANALISE DE PERFORMANCE*\n\n";
    $msg .= 'Empresa: ' . whatsappNomeEmpresa($pdo, $empresaId) . "\n";
    $msg .= 'Periodo: ' . date('d/m/Y', strtotime($inicio)) . ' a ' . date('d/m/Y', strtotime($fim)) . "\n\n";
    $msg .= 'Segue o relatorio completo de metas e desempenho de vendas.';
    return $msg;
}

function whatsappEnviarAnalisePerformancePdf(PDO $pdo, array $config, array $rotina, string $mensagem, ?int $usuarioId): array
{
    $empresaId = (int)($rotina['empresa_id'] ?? 1);
    $rotinaId = (int)$rotina['id'];

    if (($rotina['evitar_duplicidade_diaria'] ?? 'N') === 'S') {
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM whatsapp_envios
            WHERE empresa_id = ?
              AND rotina_id = ?
              AND status = 'OK'
              AND enviado_em >= CURDATE()
              AND enviado_em < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
        ");
        $stmt->execute([$empresaId, $rotinaId]);
        if ((int)$stmt->fetchColumn() > 0) {
            return ['ok' => 0, 'falha' => 0, 'ignorado' => 1, 'motivo' => 'Analise de Performance ja enviada hoje'];
        }
    }

    $destinatarios = whatsappDestinatariosRotina($pdo, $rotinaId);
    if (!$destinatarios) {
        throw new Exception('Nenhum destinatario ativo vinculado a rotina.');
    }

    require_once __DIR__ . '/../fechamentodecaixa/metas_vendas_pdf_lib.php';
    $nomeArquivo = 'Analise_Performance.pdf';
    $arquivo = dirname(__DIR__, 2) . '/storage/whatsapp_performance/empresa_' . $empresaId . '/' . $nomeArquivo;
    metasVendasGerarPdf($empresaId, [], $arquivo);

    $ok = 0;
    $falha = 0;
    foreach ($destinatarios as $destinatario) {
        $envio = whatsappSendDocument(
            $pdo,
            $config,
            $destinatario,
            $mensagem,
            $arquivo,
            $nomeArquivo,
            $usuarioId,
            $rotinaId
        );
        if ($envio['status'] === 'OK') {
            $ok++;
        } else {
            $falha++;
        }
    }

    return ['ok' => $ok, 'falha' => $falha];
}

function whatsappMensagemFechamentoComprasClientesPreview(PDO $pdo, ?DateTime $base = null, int $empresaId = 1): string
{
    $periodo = whatsappFechamentoComprasPeriodo($base);
    $clientes = whatsappClientesFechamentoCompras($pdo, $empresaId, $periodo['fim']);
    $total = 0.0;
    foreach ($clientes as $cliente) {
        $total += (float)$cliente['total'];
    }

    $msg = "*Fechamento de compras dos clientes*\n\n";
    $msg .= "Empresa: " . whatsappNomeEmpresa($pdo, $empresaId) . "\n";
    $msg .= "Competencia: " . $periodo['competencia'] . "\n";
    $msg .= "Compras ate: " . $periodo['fim']->format('d/m/Y') . "\n";
    $msg .= "Clientes marcados com telefone: " . count($clientes) . "\n";
    $msg .= "Valor total previsto: R$ " . number_format($total, 2, ',', '.') . "\n\n";
    $msg .= "No envio real, o sistema envia um PDF individual para cada cliente.\n";
    $msg .= "Texto enviado junto do PDF: Ola Nome do cliente, segue o fechamento das suas compras!";

    return $msg;
}

function whatsappResponsaveisUnimedFatura(PDO $pdo, int $empresaId, int $faturaId): array
{
    $responsaveis = [];
    $sqlBase = "
        FROM %s linha
        LEFT JOIN unimed_beneficiarios b
            ON b.id = linha.beneficiario_id
           AND b.empresa_id = ?
        LEFT JOIN unimed_beneficiarios resp
            ON resp.id = COALESCE(b.responsavel_pagamento_id, b.id)
           AND resp.empresa_id = ?
        WHERE linha.fatura_id = ?
          AND linha.empresa_id = ?
    ";

    $stmt = $pdo->prepare("
        SELECT linha.*, COALESCE(resp.id, b.id, linha.beneficiario_id, 0) AS responsavel_id,
               COALESCE(resp.nome, b.nome, 'Responsavel nao informado') AS responsavel_nome,
               COALESCE(resp.telefone_whatsapp, '') AS responsavel_telefone
        " . sprintf($sqlBase, 'unimed_fatura_itens') . "
        ORDER BY responsavel_nome, linha.familia, linha.dependente, linha.nome
    ");
    $stmt->execute([$empresaId, $empresaId, $faturaId, $empresaId]);
    $mensalidades = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("
        SELECT linha.*, COALESCE(resp.id, b.id, linha.beneficiario_id, 0) AS responsavel_id,
               COALESCE(resp.nome, b.nome, 'Responsavel nao informado') AS responsavel_nome,
               COALESCE(resp.telefone_whatsapp, '') AS responsavel_telefone
        " . sprintf($sqlBase, 'unimed_utilizacoes') . "
        ORDER BY responsavel_nome, linha.familia, linha.dependente, linha.nome, linha.data_atendimento, linha.id
    ");
    $stmt->execute([$empresaId, $empresaId, $faturaId, $empresaId]);
    $utilizacoes = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $inicializar = static function (array $linha) use (&$responsaveis): int {
        $id = (int)($linha['responsavel_id'] ?? 0);
        if (!isset($responsaveis[$id])) {
            $responsaveis[$id] = [
                'id' => $id,
                'nome' => (string)($linha['responsavel_nome'] ?? 'Responsavel nao informado'),
                'telefone' => (string)($linha['responsavel_telefone'] ?? ''),
                'mensalidade' => 0.0,
                'utilizacao' => 0.0,
                'mensalidades' => [],
                'utilizacoes' => [],
            ];
        }
        return $id;
    };

    foreach ($mensalidades as $linha) {
        $id = $inicializar($linha);
        $responsaveis[$id]['mensalidade'] += (float)$linha['valor_mensalidade'];
        $responsaveis[$id]['mensalidades'][] = $linha;
    }
    foreach ($utilizacoes as $linha) {
        $id = $inicializar($linha);
        $responsaveis[$id]['utilizacao'] += (float)$linha['valor_total'];
        $responsaveis[$id]['utilizacoes'][] = $linha;
    }

    uasort($responsaveis, static function (array $a, array $b): int {
        return strcasecmp($a['nome'], $b['nome']);
    });
    return $responsaveis;
}

function whatsappSalvarPdfPaginas(string $arquivo, array $paginas): void
{
    $objetos = [1 => "<< /Type /Catalog /Pages 2 0 R >>"];
    $kids = [];
    $fonteRegularId = 3 + (count($paginas) * 2);
    $fonteNegritoId = $fonteRegularId + 1;
    $objetoId = 3;
    foreach ($paginas as $conteudo) {
        $paginaId = $objetoId++;
        $conteudoId = $objetoId++;
        $kids[] = $paginaId . ' 0 R';
        $objetos[$paginaId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 {$fonteRegularId} 0 R /F2 {$fonteNegritoId} 0 R >> >> /Contents {$conteudoId} 0 R >>";
        $objetos[$conteudoId] = "<< /Length " . strlen($conteudo) . " >>\nstream\n{$conteudo}endstream";
    }
    $objetos[2] = "<< /Type /Pages /Kids [" . implode(' ', $kids) . "] /Count " . count($paginas) . " >>";
    $objetos[$fonteRegularId] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
    $objetos[$fonteNegritoId] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>";
    ksort($objetos);

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objetos as $id => $objeto) {
        $offsets[$id] = strlen($pdf);
        $pdf .= $id . " 0 obj\n" . $objeto . "\nendobj\n";
    }
    $xref = strlen($pdf);
    $maxId = max(array_keys($objetos));
    $pdf .= "xref\n0 " . ($maxId + 1) . "\n0000000000 65535 f \n";
    for ($i = 1; $i <= $maxId; $i++) {
        $pdf .= str_pad((string)($offsets[$i] ?? 0), 10, '0', STR_PAD_LEFT) . " 00000 n \n";
    }
    $pdf .= "trailer\n<< /Size " . ($maxId + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";

    $pasta = dirname($arquivo);
    if (!is_dir($pasta) && !mkdir($pasta, 0775, true) && !is_dir($pasta)) {
        throw new RuntimeException('Nao foi possivel criar a pasta dos demonstrativos UNIMED.');
    }
    if (file_put_contents($arquivo, $pdf) === false) {
        throw new RuntimeException('Nao foi possivel gerar o demonstrativo UNIMED.');
    }
}

function whatsappGerarPdfUnimedResponsavel(string $arquivo, string $empresa, array $fatura, array $responsavel): void
{
    $linhas = [];
    foreach ($responsavel['mensalidades'] as $linha) {
        $linhas[] = [
            'tipo' => 'Mensalidade',
            'nome' => (string)$linha['nome'],
            'detalhe' => (string)($linha['lancamento'] ?? ''),
            'valor' => (float)$linha['valor_mensalidade'],
        ];
    }
    foreach ($responsavel['utilizacoes'] as $linha) {
        $data = !empty($linha['data_atendimento']) ? date('d/m/Y', strtotime($linha['data_atendimento'])) : '';
        $linhas[] = [
            'tipo' => 'Utilizacao',
            'nome' => (string)$linha['nome'],
            'detalhe' => trim($data . ' ' . (string)($linha['prestador'] ?? '')),
            'valor' => (float)$linha['valor_total'],
        ];
    }

    $paginas = [];
    $partes = array_chunk($linhas, 25);
    if (empty($partes)) {
        $partes = [[]];
    }
    $total = (float)$responsavel['mensalidade'] + (float)$responsavel['utilizacao'];
    foreach ($partes as $indice => $parte) {
        $conteudo = whatsappPdfRetangulo(0, 756, 595, 86, '0.07 0.23 0.48');
        $conteudo .= "1 1 1 rg\n";
        $conteudo .= whatsappPdfComandoTexto(32, 812, 16, 'DEMONSTRATIVO UNIMED', true);
        $conteudo .= whatsappPdfComandoTexto(32, 791, 10, $empresa);
        $conteudo .= whatsappPdfComandoTexto(360, 791, 9, 'Competencia: ' . competenciaUnimed((string)$fatura['competencia']));
        $conteudo .= "0 0 0 rg\n";
        $conteudo .= whatsappPdfComandoTexto(32, 728, 11, 'Responsavel: ' . $responsavel['nome'], true);
        $conteudo .= whatsappPdfComandoTexto(32, 710, 9, 'Fatura: ' . ($fatura['numero_fatura'] ?? '-'));
        $conteudo .= whatsappPdfComandoTexto(360, 710, 9, 'Pagina ' . ($indice + 1) . '/' . count($partes));

        $conteudo .= whatsappPdfRetangulo(32, 650, 165, 42, '0.94 0.97 1.00');
        $conteudo .= whatsappPdfRetangulo(207, 650, 165, 42, '0.94 0.97 1.00');
        $conteudo .= whatsappPdfRetangulo(382, 650, 181, 42, '0.94 0.97 1.00');
        $conteudo .= "0 0 0 rg\n";
        $conteudo .= whatsappPdfComandoTexto(42, 675, 8, 'Mensalidades', true);
        $conteudo .= whatsappPdfComandoTexto(42, 658, 11, 'R$ ' . number_format((float)$responsavel['mensalidade'], 2, ',', '.'), true);
        $conteudo .= whatsappPdfComandoTexto(217, 675, 8, 'Utilizacoes', true);
        $conteudo .= whatsappPdfComandoTexto(217, 658, 11, 'R$ ' . number_format((float)$responsavel['utilizacao'], 2, ',', '.'), true);
        $conteudo .= whatsappPdfComandoTexto(392, 675, 8, 'Total a depositar', true);
        $conteudo .= whatsappPdfComandoTexto(392, 658, 11, 'R$ ' . number_format($total, 2, ',', '.'), true);

        $y = 620;
        $conteudo .= whatsappPdfRetangulo(32, $y, 531, 22, '0.86 0.91 0.98');
        $conteudo .= "0 0 0 rg\n";
        $conteudo .= whatsappPdfComandoTexto(38, $y + 7, 8, 'Tipo', true);
        $conteudo .= whatsappPdfComandoTexto(122, $y + 7, 8, 'Beneficiario', true);
        $conteudo .= whatsappPdfComandoTexto(300, $y + 7, 8, 'Detalhe', true);
        $conteudo .= whatsappPdfComandoTexto(500, $y + 7, 8, 'Valor', true);
        $y -= 20;
        foreach ($parte as $linha) {
            $nome = strlen($linha['nome']) > 28 ? substr($linha['nome'], 0, 25) . '...' : $linha['nome'];
            $detalhe = strlen($linha['detalhe']) > 32 ? substr($linha['detalhe'], 0, 29) . '...' : $linha['detalhe'];
            $conteudo .= whatsappPdfComandoTexto(38, $y + 5, 8, $linha['tipo']);
            $conteudo .= whatsappPdfComandoTexto(122, $y + 5, 8, $nome);
            $conteudo .= whatsappPdfComandoTexto(300, $y + 5, 8, $detalhe);
            $conteudo .= whatsappPdfComandoTexto(500, $y + 5, 8, 'R$ ' . number_format($linha['valor'], 2, ',', '.'));
            $conteudo .= "0.82 0.85 0.89 RG 0.35 w\n32 " . ($y - 2) . " 531 0 re S\n";
            $y -= 19;
        }
        $conteudo .= whatsappPdfComandoTexto(32, 24, 8, 'Gerado pelo SuperDunga em ' . date('d/m/Y H:i'));
        $paginas[] = $conteudo;
    }
    whatsappSalvarPdfPaginas($arquivo, $paginas);
}

function whatsappMensagemUnimed(array $responsavel, array $fatura): string
{
    $total = (float)$responsavel['mensalidade'] + (float)$responsavel['utilizacao'];
    $vencimento = $fatura['data_pagamento_unimed'] ?? null;
    $vencimentoTexto = $vencimento instanceof DateTimeInterface ? $vencimento->format('d/m/Y') : 'dia 11';
    return "Olá, " . $responsavel['nome'] . ".\n\n"
        . "Segue o demonstrativo da UNIMED referente à competência " . competenciaUnimed((string)$fatura['competencia']) . ".\n\n"
        . "Este documento reúne os valores dos beneficiários sob sua responsabilidade.\n\n"
        . "Mensalidades: R$ " . number_format((float)$responsavel['mensalidade'], 2, ',', '.') . "\n"
        . "Utilizações: R$ " . number_format((float)$responsavel['utilizacao'], 2, ',', '.') . "\n\n"
        . "*Valor total a ser depositado: R$ " . number_format($total, 2, ',', '.') . "*\n\n"
        . "*Pagamento via PIX*\n"
        . "Chave PIX (CNPJ): 26732639000155\n"
        . "Favorecido: Ethicos Servicos\n\n"
        . "*Pagar até " . $vencimentoTexto . ".*\n"
        . "Quando o dia 11 cair em final de semana ou feriado, o pagamento deve ser antecipado para o dia útil anterior.\n\n"
        . "Após o pagamento, favor enviar o comprovante.";
}

function whatsappAnteciparVencimentoUnimed(
    DateTimeImmutable $vencimento,
    array $feriadosRecorrentes = [],
    array $feriadosEspecificos = []
): DateTimeImmutable {
    while (!ehDiaUtilDC($vencimento, $feriadosRecorrentes, $feriadosEspecificos)) {
        $vencimento = $vencimento->modify('-1 day');
    }
    return $vencimento;
}

function whatsappDataPagamentoUnimed(
    PDO $pdo,
    int $empresaId,
    string $competencia,
    bool $garantirFeriados = true
): DateTimeImmutable
{
    if (!preg_match('/^(\d{4})(\d{2})$/', $competencia, $partes)) {
        throw new RuntimeException('Competencia UNIMED invalida para calcular o pagamento.');
    }

    $ano = (int)$partes[1];
    $mes = (int)$partes[2];
    if ($mes < 1 || $mes > 12) {
        throw new RuntimeException('Competencia UNIMED invalida para calcular o pagamento.');
    }

    if ($garantirFeriados) {
        garantirTabelasDescontoCheques($pdo);
        garantirFeriadosNacionaisFixosDC($pdo, $empresaId);
        garantirFeriadosVariaveisDC($pdo, $empresaId, $ano, 0);
    }

    return whatsappAnteciparVencimentoUnimed(
        new DateTimeImmutable(sprintf('%04d-%02d-11', $ano, $mes)),
        feriadosRecorrentesDC($pdo, $empresaId),
        feriadosEspecificosDC($pdo, $empresaId, $ano, $ano)
    );
}

function whatsappFaturasUnimedProntas(PDO $pdo, int $empresaId, ?string $competencia = null): array
{
    $whereCompetencia = $competencia !== null ? ' AND f.competencia = ?' : '';
    $stmt = $pdo->prepare("
        SELECT f.*
        FROM unimed_faturas f
        WHERE f.empresa_id = ?
          AND COALESCE(NULLIF(TRIM(f.arquivo_nome), ''), '') <> ''
          AND COALESCE(NULLIF(TRIM(f.arquivo_utilizacao_nome), ''), '') <> ''
          {$whereCompetencia}
        ORDER BY f.competencia, f.id
    ");
    $params = [$empresaId];
    if ($competencia !== null) {
        $params[] = $competencia;
    }
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function whatsappMensagemUnimedPreview(PDO $pdo, int $empresaId = 1, bool $garantirFeriados = true): string
{
    $competenciaAtual = date('Ym');
    $faturas = whatsappFaturasUnimedProntas($pdo, $empresaId, $competenciaAtual);
    if (!$faturas) {
        return "*UNIMED - ENVIO AOS RESPONSAVEIS*\n\n"
            . "Os dois relatorios da competencia " . competenciaUnimed($competenciaAtual) . " ainda nao estao disponiveis.";
    }

    $fatura = $faturas[0];
    $responsaveis = whatsappResponsaveisUnimedFatura($pdo, $empresaId, (int)$fatura['id']);
    if (!$responsaveis) {
        return "*UNIMED - ENVIO AOS RESPONSAVEIS*\n\n"
            . "Nenhum responsavel foi encontrado para a competencia " . competenciaUnimed($competenciaAtual) . ".";
    }

    $fatura['data_pagamento_unimed'] = whatsappDataPagamentoUnimed(
        $pdo,
        $empresaId,
        (string)$fatura['competencia'],
        $garantirFeriados
    );

    return whatsappMensagemUnimed(reset($responsaveis), $fatura);
}

function whatsappEnviarUnimedResponsaveisPdf(
    PDO $pdo,
    array $config,
    array $rotina,
    ?int $usuarioId,
    ?string $competencia = null
): array
{
    $empresaId = (int)($rotina['empresa_id'] ?? 1);
    $competencia = $competencia ?? date('Ym');
    $empresa = whatsappNomeEmpresa($pdo, $empresaId);
    $resultado = ['ok' => 0, 'falha' => 0, 'ignorado' => 0, 'bloqueado' => 0];

    foreach (whatsappFaturasUnimedProntas($pdo, $empresaId, $competencia) as $fatura) {
        $fatura['data_pagamento_unimed'] = whatsappDataPagamentoUnimed($pdo, $empresaId, (string)$fatura['competencia']);
        foreach (whatsappResponsaveisUnimedFatura($pdo, $empresaId, (int)$fatura['id']) as $responsavel) {
            $responsavelId = (int)$responsavel['id'];
            $total = (float)$responsavel['mensalidade'] + (float)$responsavel['utilizacao'];
            if ($responsavelId <= 0 || $total <= 0) {
                $resultado['ignorado']++;
                continue;
            }

            $telefone = normalizarCelularEvolutionUnimed((string)$responsavel['telefone']);
            $nomeLock = 'sd_unimed_' . $empresaId . '_' . (int)$fatura['id'] . '_' . $responsavelId;
            $stmtLock = $pdo->prepare("SELECT GET_LOCK(?, 5)");
            $stmtLock->execute([$nomeLock]);
            if ((int)$stmtLock->fetchColumn() !== 1) {
                $resultado['ignorado']++;
                continue;
            }
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare("SELECT * FROM unimed_whatsapp_envios WHERE empresa_id = ? AND fatura_id = ? AND responsavel_id = ? FOR UPDATE");
                $stmt->execute([$empresaId, (int)$fatura['id'], $responsavelId]);
                $controle = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($controle && $controle['status'] === 'ENVIADO') {
                    $pdo->commit();
                    $pdo->prepare("SELECT RELEASE_LOCK(?)")->execute([$nomeLock]);
                    $resultado['ignorado']++;
                    continue;
                }
                if ($controle && $controle['status'] === 'PROCESSANDO' && !empty($controle['processando_em'])
                    && strtotime($controle['processando_em']) >= strtotime('-1 hour')) {
                    $pdo->commit();
                    $pdo->prepare("SELECT RELEASE_LOCK(?)")->execute([$nomeLock]);
                    $resultado['ignorado']++;
                    continue;
                }

                $status = $telefone === '' ? 'BLOQUEADO' : 'PROCESSANDO';
                $erro = $telefone === '' ? 'Responsavel sem telefone WhatsApp.' : null;
                $stmt = $pdo->prepare("
                    INSERT INTO unimed_whatsapp_envios
                        (empresa_id, fatura_id, responsavel_id, responsavel_nome, telefone, valor_mensalidade, valor_utilizacao, valor_total, status, tentativas, erro, processando_em)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                        responsavel_nome = VALUES(responsavel_nome),
                        telefone = VALUES(telefone),
                        valor_mensalidade = VALUES(valor_mensalidade),
                        valor_utilizacao = VALUES(valor_utilizacao),
                        valor_total = VALUES(valor_total),
                        status = VALUES(status),
                        tentativas = tentativas + VALUES(tentativas),
                        erro = VALUES(erro),
                        processando_em = VALUES(processando_em)
                ");
                $stmt->execute([
                    $empresaId, (int)$fatura['id'], $responsavelId, $responsavel['nome'], $telefone,
                    (float)$responsavel['mensalidade'], (float)$responsavel['utilizacao'], $total,
                    $status, $telefone === '' ? 0 : 1, $erro, $telefone === '' ? null : date('Y-m-d H:i:s'),
                ]);
                $pdo->commit();
                $pdo->prepare("SELECT RELEASE_LOCK(?)")->execute([$nomeLock]);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $pdo->prepare("SELECT RELEASE_LOCK(?)")->execute([$nomeLock]);
                throw $e;
            }

            if ($telefone === '') {
                $resultado['bloqueado']++;
                continue;
            }

            $nomeSeguro = whatsappArquivoNomeSeguro((string)$responsavel['nome']);
            $nomeArquivo = 'unimed_' . preg_replace('/\D/', '', (string)$fatura['competencia']) . '_' . $nomeSeguro . '.pdf';
            $arquivo = dirname(__DIR__, 2) . '/storage/whatsapp_unimed/empresa_' . $empresaId . '/fatura_' . (int)$fatura['id'] . '/' . $nomeArquivo;
            try {
                whatsappGerarPdfUnimedResponsavel($arquivo, $empresa, $fatura, $responsavel);
                $destinatario = [
                    'id' => null,
                    'empresa_id' => $empresaId,
                    'nome' => $responsavel['nome'],
                    'numero' => $telefone,
                    'tipo' => 'PESSOA',
                ];
                $envio = whatsappSendDocument(
                    $pdo, $config, $destinatario, whatsappMensagemUnimed($responsavel, $fatura),
                    $arquivo, $nomeArquivo, $usuarioId, (int)$rotina['id']
                );
                $status = $envio['status'] === 'OK' ? 'ENVIADO' : 'ERRO';
                $stmt = $pdo->prepare("
                    UPDATE unimed_whatsapp_envios
                    SET status = ?, whatsapp_envio_id = ?, erro = ?, enviado_em = ?, processando_em = NULL
                    WHERE empresa_id = ? AND fatura_id = ? AND responsavel_id = ?
                ");
                $stmt->execute([
                    $status, (int)$envio['envio_id'], $envio['erro'] ?? null,
                    $status === 'ENVIADO' ? date('Y-m-d H:i:s') : null,
                    $empresaId, (int)$fatura['id'], $responsavelId,
                ]);
                if ($status === 'ENVIADO') {
                    $resultado['ok']++;
                } else {
                    $resultado['falha']++;
                }
            } catch (Throwable $e) {
                $stmt = $pdo->prepare("
                    UPDATE unimed_whatsapp_envios
                    SET status = 'ERRO', erro = ?, processando_em = NULL
                    WHERE empresa_id = ? AND fatura_id = ? AND responsavel_id = ?
                ");
                $stmt->execute([$e->getMessage(), $empresaId, (int)$fatura['id'], $responsavelId]);
                $resultado['falha']++;
            }
        }
    }

    if ($resultado['ok'] === 0 && $resultado['falha'] === 0 && $resultado['bloqueado'] === 0) {
        $resultado['motivo'] = 'Nenhum demonstrativo UNIMED pendente';
    }
    return $resultado;
}

function whatsappMensagemAgendaFinanceira(PDO $pdo, ?DateTime $base = null, int $empresaId = 1): string
{
    date_default_timezone_set('America/Sao_Paulo');

    $base = $base ?: new DateTime('now');
    $data = $base->format('Y-m-d');
    $empresa = whatsappNomeEmpresa($pdo, $empresaId);

    $stmt = $pdo->prepare("
        SELECT
            cr.CRCONTADOR,
            COALESCE(NULLIF(cli.APELIDO, ''), NULLIF(cli.NOME, ''), CONCAT('Cliente ', cr.CLICONTADOR)) AS cliente,
            COALESCE(
                NULLIF(cr.TITULO, ''),
                NULLIF(cr.NOTAFISCAL, ''),
                NULLIF(cr.NUMDOCORIGEM, ''),
                CONCAT('CR ', cr.CRCONTADOR)
            ) AS documento,
            cr.VLRRESTANTE AS valor
        FROM armazem_cr001 cr
        LEFT JOIN armazem_cr002 cli
          ON cli.EMPRESA = cr.EMPRESA
         AND cli.CLICONTADOR = cr.CLICONTADOR
        WHERE cr.EMPRESA = ?
          AND DATE(cr.DTVENC) = ?
          AND COALESCE(cr.VLRRESTANTE, 0) > 0
          AND COALESCE(cr.STATUS, '') <> 'QT'
          AND COALESCE(cr.excluido_firebird, 'N') <> 'S'
        ORDER BY cliente ASC, documento ASC, cr.CRCONTADOR ASC
    ");
    $stmt->execute([$empresaId, $data]);
    $contasReceber = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("
        SELECT
            cp.CPCONTADOR,
            COALESCE(NULLIF(f.APELIDO, ''), NULLIF(f.NOME, ''), CONCAT('Fornecedor ', cp.FCONTADOR)) AS fornecedor,
            cp.VLRRESTANTE AS valor
        FROM armazem_cp001 cp
        LEFT JOIN armazem_cp003 f
          ON f.EMPRESA = cp.EMPRESA
         AND f.FCONTADOR = cp.FCONTADOR
        WHERE cp.EMPRESA = ?
          AND DATE(cp.DTVENC) = ?
          AND COALESCE(cp.VLRRESTANTE, 0) > 0
          AND COALESCE(cp.STATUS, '') <> 'QT'
          AND COALESCE(cp.excluido_firebird, 'N') <> 'S'
        ORDER BY fornecedor ASC, cp.CPCONTADOR ASC
    ");
    $stmt->execute([$empresaId, $data]);
    $contasPagar = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("
        SELECT
            cr.CRCONTADOR,
            COALESCE(NULLIF(cli.APELIDO, ''), NULLIF(cli.NOME, ''), CONCAT('Cliente ', cr.CLICONTADOR)) AS cliente,
            COALESCE(
                NULLIF(cr.TITULO, ''),
                NULLIF(cr.NOTAFISCAL, ''),
                NULLIF(cr.NUMDOCORIGEM, ''),
                CONCAT('CR ', cr.CRCONTADOR)
            ) AS documento,
            cr.DTVENC,
            cr.VLRRESTANTE AS valor
        FROM armazem_cr001 cr
        LEFT JOIN armazem_cr002 cli
          ON cli.EMPRESA = cr.EMPRESA
         AND cli.CLICONTADOR = cr.CLICONTADOR
        WHERE cr.EMPRESA = ?
          AND DATE(cr.DTVENC) < ?
          AND COALESCE(cr.VLRRESTANTE, 0) > 0
          AND COALESCE(cr.STATUS, '') <> 'QT'
          AND COALESCE(cr.excluido_firebird, 'N') <> 'S'
        ORDER BY cr.DTVENC DESC, cliente ASC, documento ASC, cr.CRCONTADOR DESC
    ");
    $stmt->execute([$empresaId, $data]);
    $contasReceberVencidas = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("
        SELECT
            cp.CPCONTADOR,
            COALESCE(NULLIF(f.APELIDO, ''), NULLIF(f.NOME, ''), CONCAT('Fornecedor ', cp.FCONTADOR)) AS fornecedor,
            cp.DTVENC,
            cp.VLRRESTANTE AS valor
        FROM armazem_cp001 cp
        LEFT JOIN armazem_cp003 f
          ON f.EMPRESA = cp.EMPRESA
         AND f.FCONTADOR = cp.FCONTADOR
        WHERE cp.EMPRESA = ?
          AND DATE(cp.DTVENC) < ?
          AND COALESCE(cp.VLRRESTANTE, 0) > 0
          AND COALESCE(cp.STATUS, '') <> 'QT'
          AND COALESCE(cp.excluido_firebird, 'N') <> 'S'
        ORDER BY cp.DTVENC DESC, fornecedor ASC, cp.CPCONTADOR DESC
    ");
    $stmt->execute([$empresaId, $data]);
    $contasPagarVencidas = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $totalReceber = 0.0;
    $totalPagar = 0.0;
    $msg = "*Agenda Financeira*\n";
    $msg .= "Empresa: {$empresa}\n";
    $msg .= "Data: " . $base->format('d/m/Y') . "\n\n";
    $msg .= "*Contas a Receber*\n";

    if (empty($contasReceber)) {
        $msg .= "- Nenhuma conta a receber em aberto.\n";
    } else {
        foreach ($contasReceber as $contaReceber) {
            $valor = (float)$contaReceber['valor'];
            $totalReceber += $valor;
            $msg .= '- ' . trim((string)$contaReceber['cliente'])
                . ' - ' . trim((string)$contaReceber['documento'])
                . ' - R$ ' . number_format($valor, 2, ',', '.') . "\n";
        }
    }
    $msg .= "\n*Total: R$ " . number_format($totalReceber, 2, ',', '.') . "*\n\n";
    $msg .= "*Contas a Pagar*\n";

    if (empty($contasPagar)) {
        $msg .= "- Nenhuma conta a pagar em aberto.\n";
    } else {
        foreach ($contasPagar as $contaPagar) {
            $valor = (float)$contaPagar['valor'];
            $totalPagar += $valor;
            $msg .= '- ' . trim((string)$contaPagar['fornecedor'])
                . ' - R$ ' . number_format($valor, 2, ',', '.') . "\n";
        }
    }
    $msg .= "\n*Total: R$ " . number_format($totalPagar, 2, ',', '.') . "*\n\n";

    $totalReceberVencido = 0.0;
    foreach ($contasReceberVencidas as $contaReceberVencida) {
        $totalReceberVencido += (float)$contaReceberVencida['valor'];
    }
    $totalPagarVencido = 0.0;
    foreach ($contasPagarVencidas as $contaPagarVencida) {
        $totalPagarVencido += (float)$contaPagarVencida['valor'];
    }

    $limiteVencidos = 8;
    $msg .= "*Vencidas*\n\n";
    $msg .= "*Contas a receber*\n";
    if (empty($contasReceberVencidas)) {
        $msg .= "- Nenhuma conta a receber vencida.\n";
    } else {
        foreach (array_slice($contasReceberVencidas, 0, $limiteVencidos) as $contaReceberVencida) {
            $msg .= '- ' . trim((string)$contaReceberVencida['cliente'])
                . ' / ' . trim((string)$contaReceberVencida['documento'])
                . ' / R$ ' . number_format((float)$contaReceberVencida['valor'], 2, ',', '.') . "\n";
        }
        if (count($contasReceberVencidas) > $limiteVencidos) {
            $msg .= '- ... +' . (count($contasReceberVencidas) - $limiteVencidos) . " titulo(s) vencido(s) anterior(es)\n";
        }
    }
    $msg .= "\n*Total a receber: R$ " . number_format($totalReceberVencido, 2, ',', '.') . "*\n\n";
    $msg .= "*Contas a pagar*\n";
    if (empty($contasPagarVencidas)) {
        $msg .= "- Nenhuma conta a pagar vencida.\n";
    } else {
        foreach (array_slice($contasPagarVencidas, 0, $limiteVencidos) as $contaPagarVencida) {
            $msg .= '- ' . trim((string)$contaPagarVencida['fornecedor'])
                . ' / R$ ' . number_format((float)$contaPagarVencida['valor'], 2, ',', '.') . "\n";
        }
        if (count($contasPagarVencidas) > $limiteVencidos) {
            $msg .= '- ... +' . (count($contasPagarVencidas) - $limiteVencidos) . " titulo(s) vencido(s) anterior(es)\n";
        }
    }
    $msg .= "\n*Total a pagar: R$ " . number_format($totalPagarVencido, 2, ',', '.') . '*';

    return trim($msg);
}

function whatsappMensagemResumoDiario(PDO $pdo, int $empresaId = 1, ?DateTime $base = null): string
{
    date_default_timezone_set('America/Sao_Paulo');

    $base = $base ?: new DateTime('now');
    $dataBase = $base->format('Y-m-d');
    $inicio = $dataBase . ' 07:00:00';
    $fim = date('Y-m-d 03:00:00', strtotime($dataBase . ' +1 day'));

    $stmt = $pdo->prepare("
        SELECT
            COALESCE(SUM(TOTGERAL), 0) AS vendas,
            COALESCE(SUM(CASE WHEN CMCONTADOR = 1 THEN TOTGERAL ELSE 0 END), 0) AS vendas_dinheiro,
            COALESCE(SUM(CASE WHEN CMCONTADOR IN (7, 12) THEN TOTGERAL ELSE 0 END), 0) AS vendas_pix,
            COALESCE(SUM(CASE WHEN CMCONTADOR IN (3, 6) THEN TOTGERAL ELSE 0 END), 0) AS vendas_debito,
            COALESCE(SUM(CASE WHEN CMCONTADOR IN (2, 14) THEN TOTGERAL ELSE 0 END), 0) AS vendas_credito,
            COALESCE(SUM(CASE WHEN CMCONTADOR = 9 THEN TOTGERAL ELSE 0 END), 0) AS vendas_clientes
        FROM armazem_est007
        WHERE DTLANC BETWEEN ? AND ?
          AND EMPRESA = ?
          AND CANCELADO = 'N'
    ");
    $stmt->execute([$inicio, $fim, $empresaId]);
    $resumoVendas = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $vendas = (float)($resumoVendas['vendas'] ?? 0);

    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(
            CASE
                WHEN b.TIPOMOV = 'C' THEN b.VALORMOV
                WHEN b.TIPOMOV = 'D' THEN -b.VALORMOV
                ELSE 0
            END
        ), 0)
        FROM armazem_bnc001 b
        INNER JOIN (
            SELECT DISTINCT CODCX
            FROM armazem_zconfig005
            WHERE CODCX IS NOT NULL
              AND EMPRESA = ?
        ) z ON z.CODCX = b.CBCONTADOR
        LEFT JOIN armazem_est007 v
          ON v.EMPRESA = b.EMPRESA
         AND v.VENDACONTADOR = CAST(b.NUMDOCORIGEM AS UNSIGNED)
         AND UPPER(TRIM(COALESCE(b.TIPODOCORIGEM, ''))) = 'VENDA'
        WHERE b.EMPRESA = ?
          AND CASE
                WHEN UPPER(TRIM(COALESCE(b.TIPODOCORIGEM, ''))) = 'VENDA'
                     AND v.DTLANC IS NOT NULL
                    THEN DATE(DATE_SUB(v.DTLANC, INTERVAL 7 HOUR))
                WHEN DATE(b.DTMOV) <> DATE(b.DTLANC) THEN DATE(b.DTMOV)
                ELSE DATE(DATE_SUB(b.DTLANC, INTERVAL 7 HOUR))
              END = ?
          AND COALESCE(b.deletado, 'N') <> 'S'
    ");
    $stmt->execute([$empresaId, $empresaId, $dataBase]);
    $diferencaDinheiro = (float)($stmt->fetchColumn() ?: 0);
    if (abs($diferencaDinheiro) <= 0.01) {
        $diferencaDinheiro = 0.0;
    }

    $stmt = $pdo->prepare("
        SELECT
            v.CLIENTE,
            COALESCE(NULLIF(c.NOME, ''), CONCAT('Cliente ', v.CLIENTE)) AS nome_cliente,
            SUM(v.TOTGERAL) AS total
        FROM armazem_est007 v
        LEFT JOIN armazem_cr002 c
            ON c.CLICONTADOR = v.CLIENTE
           AND c.EMPRESA = v.EMPRESA
        WHERE v.DTLANC BETWEEN ? AND ?
          AND v.EMPRESA = ?
          AND v.CANCELADO = 'N'
          AND v.CMCONTADOR = 9
        GROUP BY v.CLIENTE, nome_cliente
        ORDER BY total DESC
    ");
    $stmt->execute([$inicio, $fim, $empresaId]);
    $maioresClientes = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("
        SELECT
            i.PRODUTO,
            COALESCE(NULLIF(p.DESCPRODUTO, ''), CONCAT('Produto ', i.PRODUTO)) AS descricao,
            SUM(i.QTDE) AS quantidade
        FROM armazem_est008 i
        INNER JOIN armazem_est007 v
            ON v.VENDACONTADOR = i.ITEMVENDACONTADOR
           AND v.EMPRESA = i.EMPRESA
        LEFT JOIN armazem_est004 p
            ON p.CONTAPRODUTO = i.PRODUTO
           AND p.EMPRESA = i.EMPRESA
        WHERE v.DTLANC BETWEEN ? AND ?
          AND v.EMPRESA = ?
          AND v.CANCELADO = 'N'
          AND COALESCE(i.CANCELADO, 'N') = 'N'
        GROUP BY i.PRODUTO, descricao
        ORDER BY quantidade DESC
        LIMIT 10
    ");
    $stmt->execute([$inicio, $fim, $empresaId]);
    $produtosQuantidade = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("
        SELECT
            i.PRODUTO,
            COALESCE(NULLIF(p.DESCPRODUTO, ''), CONCAT('Produto ', i.PRODUTO)) AS descricao,
            SUM(i.TOTPROD) AS total
        FROM armazem_est008 i
        INNER JOIN armazem_est007 v
            ON v.VENDACONTADOR = i.ITEMVENDACONTADOR
           AND v.EMPRESA = i.EMPRESA
        LEFT JOIN armazem_est004 p
            ON p.CONTAPRODUTO = i.PRODUTO
           AND p.EMPRESA = i.EMPRESA
        WHERE v.DTLANC BETWEEN ? AND ?
          AND v.EMPRESA = ?
          AND v.CANCELADO = 'N'
          AND COALESCE(i.CANCELADO, 'N') = 'N'
        GROUP BY i.PRODUTO, descricao
        ORDER BY total DESC
        LIMIT 10
    ");
    $stmt->execute([$inicio, $fim, $empresaId]);
    $produtosValor = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $percentual = static function (float $valor) use ($vendas): float {
        return abs($vendas) > 0.00001 ? ($valor / $vendas) * 100 : 0.0;
    };
    $linhaVenda = static function (string $titulo, float $valor) use ($percentual): string {
        return $titulo . ": R$ " . number_format($valor, 2, ',', '.')
            . " - " . number_format($percentual($valor), 2, ',', '.') . "%\n";
    };

    $msg = "*Resumo do Dia*\n\n";
    $msg .= $base->format('d/m/Y') . "\n\n";
    $msg .= "Vendas: R$ " . number_format($vendas, 2, ',', '.') . "\n";
    $msg .= "Diferenca do Caixa em Dinheiro: R$ " . number_format($diferencaDinheiro, 2, ',', '.') . "\n";
    if (abs($diferencaDinheiro) >= 0.01) {
        $msg .= "\nVerificar diferenca no dinheiro\n";
    }

    $msg .= "\n*Detalhamento do caixa*\n";
    $msg .= $linhaVenda("Vendas em Dinheiro", (float)($resumoVendas['vendas_dinheiro'] ?? 0));
    $msg .= $linhaVenda("Vendas PIX", (float)($resumoVendas['vendas_pix'] ?? 0));
    $msg .= $linhaVenda("Vendas no Debito", (float)($resumoVendas['vendas_debito'] ?? 0));
    $msg .= $linhaVenda("Vendas no Credito", (float)($resumoVendas['vendas_credito'] ?? 0));
    $msg .= $linhaVenda("Vendas em Notinhas", (float)($resumoVendas['vendas_clientes'] ?? 0));

    $msg .= "\n*Clientes do dia*\n";
    if (empty($maioresClientes)) {
        $msg .= "Sem vendas CM 9 no periodo\n";
    } else {
        foreach ($maioresClientes as $idx => $cliente) {
            $msg .= ($idx + 1) . ". " . $cliente['nome_cliente'] . " - R$ " . number_format((float)$cliente['total'], 2, ',', '.') . "\n";
        }
    }

    $msg .= "\n*10 Produtos mais vendidos (qtd)*\n";
    if (empty($produtosQuantidade)) {
        $msg .= "Sem itens vendidos no periodo\n";
    } else {
        foreach ($produtosQuantidade as $idx => $produto) {
            $msg .= ($idx + 1) . ". " . $produto['descricao'] . " - " . number_format((float)$produto['quantidade'], 2, ',', '.') . "\n";
        }
    }

    $msg .= "\n*10 Produtos mais vendidos (valor)*\n";
    if (empty($produtosValor)) {
        $msg .= "Sem itens vendidos no periodo\n";
    } else {
        foreach ($produtosValor as $idx => $produto) {
            $msg .= ($idx + 1) . ". " . $produto['descricao'] . " - R$ " . number_format((float)$produto['total'], 2, ',', '.') . "\n";
        }
    }

    return $msg;
}

function whatsappMensagemAcompanhamentoVendas(PDO $pdo, ?DateTime $base = null, int $empresaId = 1): string
{
    date_default_timezone_set('America/Sao_Paulo');

    $base = $base ?: new DateTime('now');

    $diaAnterior = clone $base;
    $diaAnterior->modify('-1 day');

    $inicioDiaAnterior = $diaAnterior->format('Y-m-d') . ' 07:00:00';
    $fimDiaAnterior = $base->format('Y-m-d') . ' 03:00:00';

    $inicioMesAtual = $base->format('Y-m-01') . ' 00:00:00';
    $fimHoje = $base->format('Y-m-d') . ' 23:59:59';

    $inicioMesAnterior = (clone $base)->modify('first day of previous month')->format('Y-m-d') . ' 00:00:00';
    $fimMesAnterior = (clone $base)->modify('last day of previous month')->format('Y-m-d') . ' 23:59:59';

    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(TOTGERAL), 0)
        FROM armazem_est007
        WHERE DTLANC BETWEEN ? AND ?
          AND EMPRESA = ?
          AND CANCELADO = 'N'
    ");

    $stmt->execute([$inicioDiaAnterior, $fimDiaAnterior, $empresaId]);
    $vendaDiaAnterior = (float)$stmt->fetchColumn();

    $stmt->execute([$inicioMesAtual, $fimHoje, $empresaId]);
    $vendaMesAtual = (float)$stmt->fetchColumn();

    $stmt->execute([$inicioMesAnterior, $fimMesAnterior, $empresaId]);
    $vendaMesAnterior = (float)$stmt->fetchColumn();

    $previsao = whatsappCalcularPrevisaoFechamentoVendas($pdo, $base, $empresaId);

    $msg = "*Acompanhamento das Vendas*\n\n";
    $msg .= "Data base: " . $base->format('d/m/Y') . "\n\n";
    $msg .= "Venda do dia anterior (" . $diaAnterior->format('d/m/Y') . " 07:00 ate " . $base->format('d/m/Y') . " 03:00):\n";
    $msg .= "R$ " . number_format($vendaDiaAnterior, 2, ',', '.') . "\n\n";
    $msg .= "Venda acumulada do mes atual (" . $base->format('01/m/Y') . " ate " . $base->format('d/m/Y') . "):\n";
    $msg .= "R$ " . number_format($vendaMesAtual, 2, ',', '.') . "\n\n";
    $msg .= "Previsao pelo desempenho do mes:\n";
    $msg .= "*R$ " . number_format($previsao['valor'], 2, ',', '.') . "*\n";
    $msg .= $previsao['percentual_meta'] !== null
        ? number_format($previsao['percentual_meta'], 1, ',', '.') . "% da meta mensal\n\n"
        : "Meta mensal nao informada\n\n";
    $msg .= "Venda do mes anterior (" . (clone $base)->modify('first day of previous month')->format('m/Y') . "):\n";
    $msg .= "R$ " . number_format($vendaMesAnterior, 2, ',', '.');

    return $msg;
}

function whatsappCalcularPrevisaoFechamentoVendas(PDO $pdo, DateTime $base, int $empresaId): array
{
    $inicioMes = (clone $base)->modify('first day of this month')->setTime(0, 0, 0);
    $fimMes = (clone $base)->modify('last day of this month')->setTime(23, 59, 59);
    $dataReferencia = (clone $base)->modify('-1 day')->setTime(0, 0, 0);
    if ($dataReferencia < $inicioMes) {
        $dataReferencia = clone $inicioMes;
    }

    $inicioConsulta = $inicioMes->format('Y-m-d') . ' 07:00:00';
    $fimConsulta = (clone $dataReferencia)->modify('+1 day')->format('Y-m-d') . ' 03:00:00';
    $stmtVendas = $pdo->prepare("
        SELECT data_caixa, SUM(valor) AS total
        FROM (
            SELECT
                DATE(CASE WHEN TIME(DTLANC) < '03:00:00' THEN DATE_SUB(DTLANC, INTERVAL 1 DAY) ELSE DTLANC END) AS data_caixa,
                NUMDOC,
                MAX(TOTGERAL) AS valor
            FROM armazem_est007
            WHERE DTLANC >= ?
              AND DTLANC <= ?
              AND EMPRESA = ?
              AND CANCELADO = 'N'
              AND COALESCE(excluido_firebird, 'N') <> 'S'
              AND COALESCE(CMCONTADOR, 0) <> 10
              AND (TIME(DTLANC) >= '07:00:00' OR TIME(DTLANC) < '03:00:00')
            GROUP BY data_caixa, NUMDOC
        ) vendas
        GROUP BY data_caixa
    ");
    $stmtVendas->execute([$inicioConsulta, $fimConsulta, $empresaId]);
    $vendasPorData = [];
    foreach ($stmtVendas->fetchAll(PDO::FETCH_ASSOC) as $venda) {
        $vendasPorData[(string)$venda['data_caixa']] = (float)$venda['total'];
    }

    $metaMensal = 0.0;
    $distribuicao = [];
    try {
        $stmtMeta = $pdo->prepare("SELECT valor_meta FROM fechamento_metas_vendas WHERE empresa_id = ? AND mes = ? LIMIT 1");
        $stmtMeta->execute([$empresaId, $base->format('Y-m')]);
        $metaMensal = (float)($stmtMeta->fetchColumn() ?: 0);

        $stmtDias = $pdo->prepare("
            SELECT dia_semana, trabalha, valor_meta_dia
            FROM fechamento_metas_vendas_dias
            WHERE empresa_id = ? AND mes = ?
        ");
        $stmtDias->execute([$empresaId, $base->format('Y-m')]);
        foreach ($stmtDias->fetchAll(PDO::FETCH_ASSOC) as $dia) {
            $distribuicao[(int)$dia['dia_semana']] = [
                'trabalha' => (string)$dia['trabalha'],
                'valor' => (float)$dia['valor_meta_dia'],
            ];
        }
    } catch (Throwable $e) {
        $metaMensal = 0.0;
    }

    $totaisPorDiaSemana = array_fill(0, 7, 0.0);
    $ocorrenciasComVenda = array_fill(0, 7, 0);
    $faturamentoReal = 0.0;
    foreach ($vendasPorData as $dataVenda => $totalVenda) {
        $faturamentoReal += $totalVenda;
        if ($totalVenda <= 0) {
            continue;
        }
        $diaSemana = (int)date('w', strtotime($dataVenda));
        $totaisPorDiaSemana[$diaSemana] += $totalVenda;
        $ocorrenciasComVenda[$diaSemana]++;
    }

    $previsaoRestante = 0.0;
    $cursor = (clone $dataReferencia)->modify('+1 day');
    while ($cursor <= $fimMes) {
        $diaSemana = (int)$cursor->format('w');
        $configDia = $distribuicao[$diaSemana] ?? [
            'trabalha' => in_array($diaSemana, [0, 6], true) ? 'N' : 'S',
            'valor' => 0.0,
        ];
        if ($configDia['trabalha'] === 'S') {
            $previsaoRestante += $ocorrenciasComVenda[$diaSemana] > 0
                ? $totaisPorDiaSemana[$diaSemana] / $ocorrenciasComVenda[$diaSemana]
                : $configDia['valor'];
        }
        $cursor->modify('+1 day');
    }

    $valorPrevisao = $faturamentoReal + $previsaoRestante;
    return [
        'valor' => $valorPrevisao,
        'percentual_meta' => $metaMensal > 0 ? ($valorPrevisao / $metaMensal) * 100 : null,
    ];
}

function whatsappMensagemApresentacaoCaixa(PDO $pdo, ?DateTimeInterface $base = null, int $empresaId = 1, string $titulo = 'Apresentacao do Caixa'): string
{
    date_default_timezone_set('America/Sao_Paulo');

    $base = $base
        ? new DateTime($base->format('Y-m-d H:i:s'), $base->getTimezone())
        : new DateTime('now');
    if ((int)$base->format('H') < 7) {
        $base = (clone $base)->modify('-1 day');
    }
    $data = $base->format('Y-m-d');
    $inicio = $data . ' 07:00:00';
    $fim = date('Y-m-d 03:00:00', strtotime($data . ' +1 day'));

    $stmt = $pdo->prepare("
        SELECT
            b.CBCONTADOR,
            COALESCE(NULLIF(z.NOMEUSER, ''), CONCAT('Caixa ', b.CBCONTADOR)) AS operador,
            MIN(b.DTLANC) AS primeiro_movimento,
            SUM(
                CASE
                    WHEN b.TIPOMOV = 'C' THEN b.VALORMOV
                    WHEN b.TIPOMOV = 'D' THEN -b.VALORMOV
                    ELSE 0
                END
            ) AS diferenca,
            (
                SELECT bf.VALORMOV
                FROM armazem_bnc001 bf
                WHERE bf.EMPRESA = b.EMPRESA
                  AND bf.CBCONTADOR = b.CBCONTADOR
                  AND bf.DTLANC BETWEEN ? AND ?
                  AND COALESCE(bf.deletado, 'N') <> 'S'
                  AND bf.HISTMOV LIKE 'FECHAMENTO%'
                ORDER BY bf.DTLANC DESC, bf.MOVCONTADOR DESC
                LIMIT 1
            ) AS valor_fechamento
        FROM armazem_bnc001 b
        INNER JOIN (
            SELECT CODCX, MIN(NULLIF(NOMEUSER, '')) AS NOMEUSER
            FROM armazem_zconfig005
            WHERE CODCX IS NOT NULL
              AND EMPRESA = ?
              AND COALESCE(DESATIVADO, 'N') <> 'S'
            GROUP BY CODCX
        ) z ON z.CODCX = b.CBCONTADOR
        WHERE b.EMPRESA = ?
          AND b.DTLANC BETWEEN ? AND ?
          AND COALESCE(b.deletado, 'N') <> 'S'
        GROUP BY b.CBCONTADOR, operador
        ORDER BY primeiro_movimento ASC, b.CBCONTADOR ASC
    ");
    $stmt->execute([$inicio, $fim, $empresaId, $empresaId, $inicio, $fim]);
    $caixas = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("
        SELECT
            COALESCE(SUM(CASE WHEN CMCONTADOR = 1 THEN TOTGERAL ELSE 0 END), 0) AS vendas_dinheiro,
            COALESCE(SUM(CASE WHEN CMCONTADOR NOT IN (1, 9) THEN TOTGERAL ELSE 0 END), 0) AS vendas_cartoes,
            COALESCE(SUM(CASE WHEN CMCONTADOR = 9 THEN TOTGERAL ELSE 0 END), 0) AS vendas_clientes
        FROM armazem_est007
        WHERE EMPRESA = ?
          AND DTLANC BETWEEN ? AND ?
          AND CANCELADO = 'N'
    ");
    $stmt->execute([$empresaId, $inicio, $fim]);
    $vendas = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $stmt = $pdo->prepare("
        SELECT
            COUNT(*) AS quantidade,
            COALESCE(SUM(valor_bruto), 0) AS valor_cartoes
        FROM armazem_conciliacao_recebimentos
        WHERE empresa_id = ?
          AND data_venda BETWEEN ? AND ?
          AND CMCONTADOR NOT IN (1, 9)
    ");
    $stmt->execute([$empresaId, $inicio, $fim]);
    $recebiveisCartoes = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $vendasCartoes = (float)($vendas['vendas_cartoes'] ?? 0);
    $valorCartoes = (float)($recebiveisCartoes['valor_cartoes'] ?? 0);
    $diferencaCartoes = $vendasCartoes - $valorCartoes;
    $temRecebiveisCartoes = (int)($recebiveisCartoes['quantidade'] ?? 0) > 0;

    $msg = '*' . $titulo . "*\n\n";
    $msg .= "Data: " . $base->format('d/m/Y') . "\n";

    if (empty($caixas)) {
        $msg .= "Nenhum caixa encontrado no periodo.";
        return $msg;
    }

    $diferencaDinheiroTotal = 0.0;
    foreach ($caixas as $caixa) {
        $diferenca = (float)$caixa['diferenca'];
        $diferencaDinheiroTotal += $diferenca;
        $msg .= "Operador: " . $caixa['operador'] . "\n";
        $msg .= "Valor da Diferenca no dinheiro: R$ " . number_format($diferenca, 2, ',', '.') . "\n";
        $msg .= "Valor da Sangria de Fechamento: R$ " . number_format((float)($caixa['valor_fechamento'] ?? 0), 2, ',', '.') . "\n\n";
    }

    $msg .= "Vendas em Dinheiro: R$ " . number_format((float)($vendas['vendas_dinheiro'] ?? 0), 2, ',', '.') . "\n";
    $msg .= "Vendas em Cartoes: R$ " . number_format($vendasCartoes, 2, ',', '.') . "\n";
    $msg .= "Vendas em Clientes: R$ " . number_format((float)($vendas['vendas_clientes'] ?? 0), 2, ',', '.') . "\n\n";
    $msg .= "Importacao dos Cartoes: " . ($temRecebiveisCartoes
        ? 'R$ ' . number_format($valorCartoes, 2, ',', '.')
        : '*ZERADO*') . "\n";
    if ($temRecebiveisCartoes) {
        $msg .= "Diferenca nos Cartoes: R$ " . number_format($diferencaCartoes, 2, ',', '.') . "\n\n";
        $msg .= "Diferenca no *DINHEIRO* do caixa: R$ " . number_format($diferencaDinheiroTotal + $diferencaCartoes, 2, ',', '.') . "\n";
    }

    return trim($msg);
}

function whatsappMensagemApresentacaoCaixa1(PDO $pdo, ?DateTimeInterface $base = null, int $empresaId = 1): string
{
    return whatsappMensagemApresentacaoCaixa($pdo, $base, $empresaId);
}

function whatsappMensagemCaixaDiaAnterior(PDO $pdo, ?DateTimeInterface $base = null, int $empresaId = 1): string
{
    $referencia = $base
        ? new DateTime($base->format('Y-m-d H:i:s'), $base->getTimezone())
        : new DateTime('now');
    $referencia->setTime(12, 0, 0)->modify('-1 day');

    return whatsappMensagemApresentacaoCaixa($pdo, $referencia, $empresaId, 'Conciliacao do Caixa');
}

function whatsappMensagemConferenciaCaixaDetalhada(PDO $pdo, ?DateTime $base = null, int $empresaId = 1): string
{
    date_default_timezone_set('America/Sao_Paulo');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS fechamento_caixas_finalizados (
            id INT AUTO_INCREMENT PRIMARY KEY,
            empresa_id INT NOT NULL,
            data_operacional DATE NOT NULL,
            cbcontador INT NOT NULL,
            usuario_id INT NULL,
            finalizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_caixa_finalizado (empresa_id, data_operacional, cbcontador),
            INDEX idx_caixa_finalizado_data (empresa_id, data_operacional)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $base = $base ?: new DateTime('now');
    if ((int)$base->format('H') < 7) {
        $base = (clone $base)->modify('-1 day');
    }

    $data = $base->format('Y-m-d');
    $inicio = $data . ' 07:00:00';
    $fim = date('Y-m-d 03:00:00', strtotime($data . ' +1 day'));

    $stmt = $pdo->prepare("
        SELECT
            b.CBCONTADOR,
            COALESCE(NULLIF(z.NOMEUSER, ''), CONCAT('Caixa ', b.CBCONTADOR)) AS operador,
            MIN(b.DTLANC) AS primeiro_movimento,
            SUM(
                CASE
                    WHEN b.TIPOMOV = 'C' THEN b.VALORMOV
                    WHEN b.TIPOMOV = 'D' THEN -b.VALORMOV
                    ELSE 0
                END
            ) AS diferenca_dinheiro,
            (
                SELECT bf.VALORMOV
                FROM armazem_bnc001 bf
                WHERE bf.EMPRESA = b.EMPRESA
                  AND bf.CBCONTADOR = b.CBCONTADOR
                  AND bf.DTLANC BETWEEN ? AND ?
                  AND COALESCE(bf.deletado, 'N') <> 'S'
                  AND bf.HISTMOV LIKE 'FECHAMENTO%'
                ORDER BY bf.DTLANC DESC, bf.MOVCONTADOR DESC
                LIMIT 1
            ) AS valor_fechamento
        FROM armazem_bnc001 b
        INNER JOIN (
            SELECT CODCX, MIN(NULLIF(NOMEUSER, '')) AS NOMEUSER
            FROM armazem_zconfig005
            WHERE CODCX IS NOT NULL
              AND EMPRESA = ?
              AND COALESCE(DESATIVADO, 'N') <> 'S'
            GROUP BY CODCX
        ) z ON z.CODCX = b.CBCONTADOR
        LEFT JOIN fechamento_caixas_finalizados f
            ON f.empresa_id = b.EMPRESA
           AND f.data_operacional = ?
           AND f.cbcontador = b.CBCONTADOR
        WHERE b.EMPRESA = ?
          AND b.DTLANC BETWEEN ? AND ?
          AND COALESCE(b.deletado, 'N') <> 'S'
          AND f.id IS NULL
        GROUP BY b.CBCONTADOR, operador
        ORDER BY primeiro_movimento ASC, b.CBCONTADOR ASC
    ");
    $stmt->execute([$inicio, $fim, $empresaId, $data, $empresaId, $inicio, $fim]);
    $caixas = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("
        SELECT
            r.id,
            r.data_venda,
            r.valor_bruto,
            r.CMCONTADOR,
            COALESCE(NULLIF(r.pagador, ''), r.origem, 'Recebivel') AS pagador
        FROM armazem_conciliacao_recebimentos r
        WHERE r.data_venda BETWEEN ? AND ?
          AND r.empresa_id = ?
          AND r.CRCONTADOR IS NULL
          AND NOT EXISTS (
              SELECT 1
              FROM armazem_cr001 c
              WHERE c.recebimento_id = r.id
                AND c.EMPRESA = ?
                AND COALESCE(c.STATUS, '') <> 'QT'
                AND COALESCE(c.excluido_firebird, 'N') = 'N'
          )
        ORDER BY r.data_venda ASC, r.id ASC
    ");
    $stmt->execute([$inicio, $fim, $empresaId, $empresaId]);
    $recebiveisPendentes = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("
        SELECT
            c.CRCONTADOR,
            c.NUMDOCORIGEM,
            c.DTLANC,
            c.VLRPARCELA,
            c.CMCONTADOR
        FROM armazem_cr001 c
        WHERE c.DTLANC BETWEEN ? AND ?
          AND c.EMPRESA = ?
          AND c.CMCONTADOR <> 9
          AND c.recebimento_id IS NULL
          AND COALESCE(c.STATUS, '') <> 'QT'
          AND COALESCE(c.excluido_firebird, 'N') = 'N'
        ORDER BY c.DTLANC ASC, c.CRCONTADOR ASC
    ");
    $stmt->execute([$inicio, $fim, $empresaId]);
    $crPendentes = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $totalDiferencaDinheiro = 0.0;
    $totalRecebiveisPendentes = 0.0;
    $totalCrPendentes = 0.0;

    foreach ($caixas as $caixa) {
        $diferencaCaixa = (float)($caixa['diferenca_dinheiro'] ?? 0);
        $totalDiferencaDinheiro += abs($diferencaCaixa) <= 0.01 ? 0.0 : $diferencaCaixa;
    }
    foreach ($recebiveisPendentes as $recebivel) {
        $totalRecebiveisPendentes += (float)($recebivel['valor_bruto'] ?? 0);
    }
    foreach ($crPendentes as $cr) {
        $totalCrPendentes += (float)($cr['VLRPARCELA'] ?? 0);
    }

    $diferencaRecebiveis = $totalRecebiveisPendentes - $totalCrPendentes;
    $diferencaFinal = $totalDiferencaDinheiro + $diferencaRecebiveis;

    $msg = "*Detalhamento da Conferencia caixa do dia " . $base->format('d/m/Y') . "*\n\n";
    $msg .= "Caixas pendentes de finalizacao\n\n";

    if (empty($caixas)) {
        $msg .= "Nenhum caixa pendente encontrado no periodo.\n\n";
    } else {
        foreach ($caixas as $caixa) {
            $diferencaCaixa = (float)($caixa['diferenca_dinheiro'] ?? 0);
            $diferencaMensagem = abs($diferencaCaixa) <= 0.01 ? 0.0 : $diferencaCaixa;
            $msg .= "Operador: " . $caixa['operador'] . "\n";
            $msg .= "Valor em dinheiro informado: R$ " . number_format((float)($caixa['valor_fechamento'] ?? 0), 2, ',', '.') . "\n";
            $msg .= "Valor da diferenca no dinheiro: R$ " . number_format($diferencaMensagem, 2, ',', '.') . "\n\n";
        }
    }

    $msg .= "*Diferencas nos recebiveis*\n";
    $msg .= "Recebiveis sem CR001: " . count($recebiveisPendentes) . " | R$ " . number_format($totalRecebiveisPendentes, 2, ',', '.') . "\n";
    if (empty($recebiveisPendentes)) {
        $msg .= "- Nenhum\n";
    } else {
        foreach (array_slice($recebiveisPendentes, 0, 12) as $recebivel) {
            $msg .= "- #" . (int)$recebivel['id'] . " | " . date('H:i', strtotime($recebivel['data_venda'])) . " | CM " . (int)$recebivel['CMCONTADOR'] . " | R$ " . number_format((float)$recebivel['valor_bruto'], 2, ',', '.') . " | " . trim((string)$recebivel['pagador']) . "\n";
        }
        if (count($recebiveisPendentes) > 12) {
            $msg .= "- ... +" . (count($recebiveisPendentes) - 12) . " registro(s)\n";
        }
    }

    $msg .= "\nCR001 sem recebivel: " . count($crPendentes) . " | R$ " . number_format($totalCrPendentes, 2, ',', '.') . "\n";
    if (empty($crPendentes)) {
        $msg .= "- Nenhum\n";
    } else {
        foreach (array_slice($crPendentes, 0, 12) as $cr) {
            $doc = !empty($cr['NUMDOCORIGEM']) ? " | Doc " . $cr['NUMDOCORIGEM'] : "";
            $msg .= "- #" . (int)$cr['CRCONTADOR'] . " | " . date('H:i', strtotime($cr['DTLANC'])) . " | CM " . (int)$cr['CMCONTADOR'] . " | R$ " . number_format((float)$cr['VLRPARCELA'], 2, ',', '.') . $doc . "\n";
        }
        if (count($crPendentes) > 12) {
            $msg .= "- ... +" . (count($crPendentes) - 12) . " registro(s)\n";
        }
    }

    $msg .= "\nDiferenca recebiveis: R$ " . number_format($diferencaRecebiveis, 2, ',', '.') . "\n";
    $msg .= "Diferenca final do caixa: R$ " . number_format($diferencaFinal, 2, ',', '.') . "\n\n";
    $msg .= empty($caixas) && abs($diferencaFinal) <= 0.01 && empty($recebiveisPendentes) && empty($crPendentes)
        ? "Todos os caixas do periodo estao finalizados"
        : "Caixa com pendencias para conferencia/finalizacao";

    return trim($msg);
}

function whatsappMensagemPendenciasFechamento(PDO $pdo, int $empresaId, ?DateTimeImmutable $base = null): string
{
    $fuso = new DateTimeZone('America/Sao_Paulo');
    $hoje = $base ? $base->setTimezone($fuso) : new DateTimeImmutable('now', $fuso);
    $fim = $hoje->modify('last day of previous month');
    $stmt = $pdo->prepare("
        SELECT c.CLICONTADOR, COALESCE(NULLIF(c.NOME,''),NULLIF(c.APELIDO,''),CONCAT('Cliente ',c.CLICONTADOR)) AS nome_cliente,
               MIN(DATE(COALESCE(v.DTVENDA,cr.DTEMISSAO))) AS primeira_compra,
               SUM(cr.VLRRESTANTE) AS saldo
        FROM armazem_cr002 c
        INNER JOIN financeiro_clientes_whatsapp w ON w.empresa_id=c.EMPRESA AND w.clicontador=c.CLICONTADOR AND w.ativo_whatsapp='S'
        INNER JOIN armazem_cr001 cr ON cr.EMPRESA=c.EMPRESA AND cr.CLICONTADOR=c.CLICONTADOR
        LEFT JOIN armazem_est007 v ON v.EMPRESA=cr.EMPRESA AND v.VENDACONTADOR=cr.NUMDOCORIGEM
        WHERE c.EMPRESA=? AND cr.CMCONTADOR=9
          AND DATE(COALESCE(v.DTVENDA,cr.DTEMISSAO))<=?
          AND (cr.STATUS IS NULL OR cr.STATUS<>'QT') AND cr.VLRRESTANTE>0
          AND COALESCE(cr.excluido_firebird,'N')<>'S'
        GROUP BY c.CLICONTADOR,nome_cliente
        ORDER BY primeira_compra,nome_cliente,c.CLICONTADOR
    ");
    $stmt->execute([$empresaId, $fim->format('Y-m-d')]);
    $clientes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$clientes) {
        return '';
    }
    $stmt = $pdo->prepare("SELECT COALESCE(NULLIF(nome_fantasia,''),razao_social) FROM empresas WHERE id=?");
    $stmt->execute([$empresaId]);
    $linhas = ['*Pendências de fechamento mensal*', $stmt->fetchColumn() ?: 'Empresa '.$empresaId,
        'Posição em '.$hoje->format('d/m/Y').' | Compras até '.$fim->format('d/m/Y'), '', 'Compra mais antiga | Cliente | Saldo'];
    $total = 0;
    foreach ($clientes as $cliente) {
        $centavos = (int)round((float)$cliente['saldo'] * 100);
        $total += $centavos;
        $data = (new DateTimeImmutable($cliente['primeira_compra']))->format('d/m/Y');
        $linhas[] = $data.' | '.$cliente['nome_cliente'].' | R$ '.number_format($centavos / 100, 2, ',', '.');
    }
    $linhas[] = '';
    $linhas[] = 'Clientes: '.count($clientes).' | *Total pendente: R$ '.number_format($total / 100, 2, ',', '.').'*';
    return implode("\n", $linhas);
}

function whatsappMensagemClientesVencidos(PDO $pdo, ?DateTime $base = null, int $empresaId = 1): string
{
    date_default_timezone_set('America/Sao_Paulo');

    $base = $base ?: new DateTime('now');
    $hoje = $base->format('Y-m-d');

    $stmt = $pdo->prepare("
        SELECT
            cr.CLICONTADOR,
            COALESCE(NULLIF(cli.NOME, ''), NULLIF(cli.APELIDO, ''), CONCAT('Cliente ', cr.CLICONTADOR)) AS nome_cliente,
            SUM(
                CASE
                    WHEN DATEDIFF(?, DATE(cr.DTVENC)) > 60 THEN cr.VLRRESTANTE
                    ELSE 0
                END
            ) AS acima_60,
            SUM(
                CASE
                    WHEN DATEDIFF(?, DATE(cr.DTVENC)) BETWEEN 31 AND 60 THEN cr.VLRRESTANTE
                    ELSE 0
                END
            ) AS entre_30_60,
            SUM(
                CASE
                    WHEN DATEDIFF(?, DATE(cr.DTVENC)) BETWEEN 1 AND 30 THEN cr.VLRRESTANTE
                    ELSE 0
                END
            ) AS abaixo_30,
            SUM(cr.VLRRESTANTE) AS total
        FROM armazem_cr001 cr
        LEFT JOIN armazem_cr002 cli
            ON cli.CLICONTADOR = cr.CLICONTADOR
           AND cli.EMPRESA = cr.EMPRESA
        WHERE DATE(cr.DTVENC) < ?
          AND cr.EMPRESA = ?
          AND cr.CMCONTADOR = 9
          AND COALESCE(cr.VLRRESTANTE, 0) > 0
          AND COALESCE(cr.excluido_firebird, 'N') = 'N'
          AND (cr.STATUS IS NULL OR cr.STATUS <> 'QT')
        GROUP BY cr.CLICONTADOR, nome_cliente
        HAVING total > 0
        ORDER BY acima_60 DESC, total DESC, nome_cliente ASC
    ");
    $stmt->execute([$hoje, $hoje, $hoje, $hoje, $empresaId]);
    $clientes = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("
        SELECT
            SUM(CASE WHEN DATEDIFF(?, DATE(DTVENC)) > 60 THEN VLRRESTANTE ELSE 0 END) AS acima_60,
            SUM(CASE WHEN DATEDIFF(?, DATE(DTVENC)) BETWEEN 31 AND 60 THEN VLRRESTANTE ELSE 0 END) AS entre_30_60,
            SUM(CASE WHEN DATEDIFF(?, DATE(DTVENC)) BETWEEN 1 AND 30 THEN VLRRESTANTE ELSE 0 END) AS abaixo_30,
            SUM(VLRRESTANTE) AS total
        FROM armazem_cr001
        WHERE DATE(DTVENC) < ?
          AND EMPRESA = ?
          AND CMCONTADOR = 9
          AND COALESCE(VLRRESTANTE, 0) > 0
          AND COALESCE(excluido_firebird, 'N') = 'N'
          AND (STATUS IS NULL OR STATUS <> 'QT')
    ");
    $stmt->execute([$hoje, $hoje, $hoje, $hoje, $empresaId]);
    $totais = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $arquivoUrl = null;
    $visualizacaoUrl = null;
    if (!empty($clientes)) {
        $pastaRelatorios = realpath(__DIR__ . '/../../uploads');
        if ($pastaRelatorios === false) {
            $pastaRelatorios = __DIR__ . '/../../uploads';
        }

        $pastaRelatorios .= '/relatorios/whatsapp';
        if (!is_dir($pastaRelatorios)) {
            mkdir($pastaRelatorios, 0755, true);
        }

        $baseArquivo = 'clientes_vencidos_' . $base->format('Ymd') . '_' . bin2hex(random_bytes(4));
        $nomeArquivo = $baseArquivo . '.xls';
        $nomeVisualizacao = $baseArquivo . '.html';
        $caminhoArquivo = $pastaRelatorios . '/' . $nomeArquivo;
        $caminhoVisualizacao = $pastaRelatorios . '/' . $nomeVisualizacao;

        $html = "<html><head><meta charset=\"UTF-8\"></head><body>";
        $html .= "<table border=\"1\">";
        $html .= "<thead><tr>";
        $html .= "<th>NOME DO CLIENTE</th>";
        $html .= "<th>Valores com mais de 60 dias de vencido</th>";
        $html .= "<th>Valores entre 30 e 60 dias de vencido</th>";
        $html .= "<th>Valores com menos de 30 dias de vencido</th>";
        $html .= "<th>Valor Total</th>";
        $html .= "</tr></thead><tbody>";

        foreach ($clientes as $cliente) {
            $html .= "<tr>";
            $html .= "<td>" . htmlspecialchars($cliente['nome_cliente'], ENT_QUOTES, 'UTF-8') . "</td>";
            $html .= "<td style=\"mso-number-format:'0,00';\">" . number_format((float)$cliente['acima_60'], 2, ',', '') . "</td>";
            $html .= "<td style=\"mso-number-format:'0,00';\">" . number_format((float)$cliente['entre_30_60'], 2, ',', '') . "</td>";
            $html .= "<td style=\"mso-number-format:'0,00';\">" . number_format((float)$cliente['abaixo_30'], 2, ',', '') . "</td>";
            $html .= "<td style=\"mso-number-format:'0,00';\">" . number_format((float)$cliente['total'], 2, ',', '') . "</td>";
            $html .= "</tr>";
        }

        $html .= "</tbody></table>";
        $html .= "</body></html>";

        if (
            file_put_contents($caminhoArquivo, $html) !== false
            && file_put_contents($caminhoVisualizacao, $html) !== false
        ) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'https';
            $host = $_SERVER['HTTP_HOST'] ?? 'www.superdunga.com.br';
            $arquivoUrl = $scheme . '://' . $host . '/uploads/relatorios/whatsapp/' . rawurlencode($nomeArquivo);
            $visualizacaoUrl = $scheme . '://' . $host . '/uploads/relatorios/whatsapp/' . rawurlencode($nomeVisualizacao);
        }
    }

    $msg = "*Clientes Vencidos*\n\n";
    $msg .= $base->format('d/m/Y') . "\n\n";
    $msg .= "Total >60 dias: R$ " . number_format((float)($totais['acima_60'] ?? 0), 2, ',', '.') . "\n";
    $msg .= "Total 30 a 60 dias: R$ " . number_format((float)($totais['entre_30_60'] ?? 0), 2, ',', '.') . "\n";
    $msg .= "Total <30 dias: R$ " . number_format((float)($totais['abaixo_30'] ?? 0), 2, ',', '.') . "\n";
    $msg .= "Valor Total: R$ " . number_format((float)($totais['total'] ?? 0), 2, ',', '.') . "\n\n";

    if (empty($clientes)) {
        return $msg . "Nenhum cliente com valor vencido.";
    }

    $msg .= "Relatorio completo cliente por cliente em arquivo Excel.\n";
    $msg .= "Clientes no arquivo: " . count($clientes) . "\n";
    $msg .= "Ordenado por maior valor acima de 60 dias.\n";

    if ($arquivoUrl) {
        $msg .= "\nVisualizar: " . $visualizacaoUrl;
        $msg .= "\nExcel: " . $arquivoUrl;
    } else {
        $msg .= "\nNao foi possivel gerar o arquivo do relatorio.";
    }

    return trim($msg);
}

function whatsappMensagemConciliacaoTesouraria(PDO $pdo, int $empresaId = 1): string
{
    date_default_timezone_set('America/Sao_Paulo');

    $limiteListagem = 50;
    $cbcontadorTesouraria = $empresaId === 4 ? 5 : 8;
    $filtroMovcontador = $empresaId === 4 ? 'AND f.MOVCONTADOR > 233704' : '';

    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS qtd, COALESCE(SUM(valor_operacao), 0) AS total
        FROM tesouraria_movimentacoes
        WHERE conciliado = 'N'
          AND empresa_id = ?
          AND tipo_operacao <> 'T'
    ");
    $stmt->execute([$empresaId]);
    $resumoTesouraria = $stmt->fetch(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("
        SELECT id, data_mov, valor_operacao, observacao
        FROM tesouraria_movimentacoes
        WHERE conciliado = 'N'
          AND empresa_id = ?
          AND tipo_operacao <> 'T'
        ORDER BY data_mov DESC, id DESC
        LIMIT ?
    ");
    $stmt->bindValue(1, $empresaId, PDO::PARAM_INT);
    $stmt->bindValue(2, $limiteListagem, PDO::PARAM_INT);
    $stmt->execute();
    $tesouraria = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS qtd, COALESCE(SUM(f.VALORMOV), 0) AS total
        FROM armazem_bnc001 f
        WHERE f.EMPRESA = ?
          AND f.CBCONTADOR = ?
          {$filtroMovcontador}
          AND f.DTMOV > '2026-04-15'
          AND (
              COALESCE(f.deletado, 'N') <> 'S'
              OR f.DTMOV >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
          )
          AND CAST(f.VALORMOV AS CHAR) REGEXP '^-?[0-9]+(\\\\.[0-9]+)?$'
          AND NOT EXISTS (
              SELECT 1
              FROM tesouraria_movimentacoes tx
              WHERE tx.firebird_id = f.MOVCONTADOR
                AND tx.empresa_id = ?
          )
          AND NOT EXISTS (
              SELECT 1
              FROM tesouraria_firebird_conferidos fc
              WHERE fc.movcontador = f.MOVCONTADOR
                AND fc.empresa_id = ?
          )
    ");
    $stmt->execute([$empresaId, $cbcontadorTesouraria, $empresaId, $empresaId]);
    $resumoFirebird = $stmt->fetch(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("
        SELECT f.MOVCONTADOR, f.DTMOV, f.VALORMOV, f.HISTMOV
        FROM armazem_bnc001 f
        WHERE f.EMPRESA = ?
          AND f.CBCONTADOR = ?
          {$filtroMovcontador}
          AND f.DTMOV > '2026-04-15'
          AND (
              COALESCE(f.deletado, 'N') <> 'S'
              OR f.DTMOV >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
          )
          AND CAST(f.VALORMOV AS CHAR) REGEXP '^-?[0-9]+(\\\\.[0-9]+)?$'
          AND NOT EXISTS (
              SELECT 1
              FROM tesouraria_movimentacoes tx
              WHERE tx.firebird_id = f.MOVCONTADOR
                AND tx.empresa_id = ?
          )
          AND NOT EXISTS (
              SELECT 1
              FROM tesouraria_firebird_conferidos fc
              WHERE fc.movcontador = f.MOVCONTADOR
                AND fc.empresa_id = ?
          )
        ORDER BY f.DTMOV DESC, f.MOVCONTADOR DESC
        LIMIT ?
    ");
    $stmt->bindValue(1, $empresaId, PDO::PARAM_INT);
    $stmt->bindValue(2, $cbcontadorTesouraria, PDO::PARAM_INT);
    $stmt->bindValue(3, $empresaId, PDO::PARAM_INT);
    $stmt->bindValue(4, $empresaId, PDO::PARAM_INT);
    $stmt->bindValue(5, $limiteListagem, PDO::PARAM_INT);
    $stmt->execute();
    $firebird = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $msg = "*Conciliacao Tesouraria*\n\n";
    $msg .= "Gerado em: " . date('d/m/Y H:i') . "\n\n";

    $msg .= "*Pendentes de Conciliacao*\n";
    $msg .= "Qtde: " . (int)($resumoTesouraria['qtd'] ?? 0) . " | Total: R$ " . number_format((float)($resumoTesouraria['total'] ?? 0), 2, ',', '.') . "\n";
    if (empty($tesouraria)) {
        $msg .= "Nenhum lancamento.\n";
    } else {
        foreach ($tesouraria as $t) {
            $obs = trim((string)($t['observacao'] ?? ''));
            $obs = $obs !== '' ? $obs : '-';
            $msg .= "#" . (int)$t['id'] . " | " . date('d/m/Y H:i', strtotime($t['data_mov'])) . " | R$ " . number_format((float)$t['valor_operacao'], 2, ',', '.') . " | " . $obs . "\n";
        }
        if ((int)($resumoTesouraria['qtd'] ?? 0) > $limiteListagem) {
            $msg .= "... exibindo os primeiros {$limiteListagem} lancamentos.\n";
        }
    }

    $msg .= "\n*Firebird BNC001 nao conciliados*\n";
    $msg .= "Qtde: " . (int)($resumoFirebird['qtd'] ?? 0) . " | Total: R$ " . number_format((float)($resumoFirebird['total'] ?? 0), 2, ',', '.') . "\n";
    if (empty($firebird)) {
        $msg .= "Nenhum lancamento.";
    } else {
        foreach ($firebird as $f) {
            $hist = trim((string)($f['HISTMOV'] ?? ''));
            $hist = $hist !== '' ? $hist : '-';
            $msg .= "#" . (int)$f['MOVCONTADOR'] . " | " . date('d/m/Y H:i', strtotime($f['DTMOV'])) . " | R$ " . number_format((float)$f['VALORMOV'], 2, ',', '.') . " | " . $hist . "\n";
        }
        if ((int)($resumoFirebird['qtd'] ?? 0) > $limiteListagem) {
            $msg .= "... exibindo os primeiros {$limiteListagem} lancamentos.";
        }
    }

    return $msg;
}
