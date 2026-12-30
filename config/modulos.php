<?php

if (defined('SISTEMA_MODULOS_CONFIG_CARREGADO')) {
    return;
}

define('SISTEMA_MODULOS_CONFIG_CARREGADO', true);

function sistemaModulosPadrao(): array
{
    $novos = [
        ['codigo' => 'fechamento_pluxee_comercial', 'grupo' => 'Fechamento', 'nome' => 'Recebimentos - Pluxee Comercial', 'url' => 'modulos/fechamentodecaixa/importar_pluxee_comercial.php', 'ordem' => 133],
        ['codigo' => 'financeiro_quitacao_automatica', 'grupo' => 'Financeiro', 'nome' => 'Quitação automática de recebíveis', 'url' => 'modulos/financeiro/quitacao_automatica.php', 'ordem' => 289, 'perfis' => ['MASTER']],
        ['codigo' => 'financeiro_config_recebiveis', 'grupo' => 'Financeiro', 'nome' => 'Configuração das contas dos recebíveis', 'url' => 'modulos/financeiro/config_recebiveis.php', 'ordem' => 288],
        ['codigo' => 'fechamento_vr_comercial', 'grupo' => 'Fechamento', 'nome' => 'Recebimentos - VR Comercial', 'url' => 'modulos/fechamentodecaixa/importar_vr_comercial.php', 'ordem' => 132],
        ['codigo' => 'fechamento_ticket_comercial', 'grupo' => 'Fechamento', 'nome' => 'Recebimentos - Ticket Comercial', 'url' => 'modulos/fechamentodecaixa/importar_ticket_comercial.php', 'ordem' => 131],
        ['codigo' => 'fechamento_ivb_configuracao', 'grupo' => 'Fechamento', 'nome' => 'IVB - Configuração', 'url' => 'modulos/fechamentodecaixa/integracao_vendas.php?secao=configuracao', 'ordem' => 161, 'perfis' => ['MASTER'], 'piloto_ivb' => true],
        ['codigo' => 'fechamento_ivb_cadastros', 'grupo' => 'Fechamento', 'nome' => 'IVB - Cadastros', 'url' => 'modulos/fechamentodecaixa/integracao_vendas.php?secao=cadastros', 'ordem' => 162, 'perfis' => ['MASTER', 'OPERADOR'], 'piloto_ivb' => true],
        ['codigo' => 'fechamento_ivb_vendas', 'grupo' => 'Fechamento', 'nome' => 'IVB - Vendas', 'url' => 'modulos/fechamentodecaixa/integracao_vendas.php?secao=vendas', 'ordem' => 163, 'perfis' => ['MASTER', 'OPERADOR'], 'piloto_ivb' => true],
    ];
    foreach ($novos as &$modulo) {
        $modulo['padrao_bloqueado'] = true;
    }
    return array_merge(sistemaModulosLegados(), $novos);
}

// Frozen catalog: preserve the defaults in effect before permissions became opt-in.
function sistemaModulosLegados(): array
{
    return [
        ['codigo' => 'tesouraria_movimentacao', 'grupo' => 'Tesouraria', 'nome' => 'Movimentacao', 'url' => 'modulos/tesouraria/menu_movimentacao.php', 'ordem' => 10],
        ['codigo' => 'tesouraria_movimentacao_abertura', 'grupo' => 'Tesouraria', 'nome' => 'Abertura de Caixa', 'url' => 'modulos/tesouraria/movimentar.php?fluxo=abertura', 'ordem' => 11],
        ['codigo' => 'tesouraria_movimentacao_fechamento', 'grupo' => 'Tesouraria', 'nome' => 'Fechamento de Caixa', 'url' => 'modulos/tesouraria/movimentar.php?fluxo=fechamento', 'ordem' => 12],
        ['codigo' => 'tesouraria_movimentacao_completa', 'grupo' => 'Tesouraria', 'nome' => 'Movimentacao Completa', 'url' => 'modulos/tesouraria/movimentar.php', 'ordem' => 13],
        ['codigo' => 'tesouraria_extrato', 'grupo' => 'Tesouraria', 'nome' => 'Extrato', 'url' => 'modulos/tesouraria/extrato.php', 'ordem' => 20],
        ['codigo' => 'tesouraria_inventario', 'grupo' => 'Tesouraria', 'nome' => 'Inventario Fisico', 'url' => 'modulos/tesouraria/inventario.php', 'ordem' => 30],
        ['codigo' => 'tesouraria_inventarios', 'grupo' => 'Tesouraria', 'nome' => 'Historico de Inventarios', 'url' => 'modulos/tesouraria/inventarios.php', 'ordem' => 40],
        ['codigo' => 'tesouraria_conciliar', 'grupo' => 'Tesouraria', 'nome' => 'Conciliar Tesouraria', 'url' => 'modulos/tesouraria/conciliar.php', 'ordem' => 50],
        ['codigo' => 'sincronizacao', 'grupo' => 'Tesouraria', 'nome' => 'Sincronizar Dados', 'url' => 'modulos/tesouraria/sincronizacao.php', 'ordem' => 60],

        ['codigo' => 'fechamento_caixa', 'grupo' => 'Fechamento', 'nome' => 'Fechamento de Caixa', 'url' => 'modulos/fechamentodecaixa/fechamento_caixa.php', 'ordem' => 110],
        ['codigo' => 'fechamento_dinheiro', 'grupo' => 'Fechamento', 'nome' => 'Conciliacao de Dinheiro', 'url' => 'modulos/fechamentodecaixa/conciliacao_dinheiro.php', 'ordem' => 120],
        ['codigo' => 'fechamento_importar_recebimentos', 'grupo' => 'Fechamento', 'nome' => 'Recebimentos', 'url' => 'modulos/fechamentodecaixa/menu_recebimentos.php', 'ordem' => 130],
        ['codigo' => 'fechamento_resumo_prazo', 'grupo' => 'Fechamento', 'nome' => 'Resumo Vendas a Prazo', 'url' => 'modulos/fechamentodecaixa/resumo_prazo.php', 'ordem' => 140],
        ['codigo' => 'fechamento_metas_vendas', 'grupo' => 'Fechamento', 'nome' => 'Metas de Vendas', 'url' => 'modulos/fechamentodecaixa/metas_vendas.php', 'ordem' => 150, 'padrao_bloqueado' => true],
        ['codigo' => 'fechamento_cupons_fiscais', 'grupo' => 'Fechamento', 'nome' => 'Cupons Fiscais', 'url' => 'modulos/fechamentodecaixa/cupons_fiscais.php', 'ordem' => 160],

        ['codigo' => 'auditoria_compras', 'grupo' => 'Auditoria', 'nome' => 'Compras', 'url' => 'modulos/auditoria/listar.php', 'ordem' => 210],
        ['codigo' => 'auditoria_itens_fora_padrao', 'grupo' => 'Auditoria', 'nome' => 'Itens fora do padrao', 'url' => 'modulos/auditoria/itens_fora_padrao.php', 'ordem' => 220],

        ['codigo' => 'financeiro', 'grupo' => 'Financeiro', 'nome' => 'Financeiro', 'url' => 'modulos/financeiro/menu_financeiro.php', 'ordem' => 260],
        ['codigo' => 'financeiro_contas_receber', 'grupo' => 'Financeiro', 'nome' => 'Contas a Receber - Clientes', 'url' => 'modulos/financeiro/contas_receber_clientes.php', 'ordem' => 270],
        ['codigo' => 'financeiro_clientes_fechamento_mensal', 'grupo' => 'Financeiro', 'nome' => 'Clientes com Fechamento Mensal', 'url' => 'modulos/financeiro/clientes_fechamento_mensal.php', 'ordem' => 271],
        ['codigo' => 'financeiro_clientes_cobranca_automatica', 'grupo' => 'Financeiro', 'nome' => 'Clientes com Cobranca Automatica', 'url' => 'modulos/financeiro/clientes_cobranca_automatica.php', 'ordem' => 272],
        ['codigo' => 'financeiro_conciliacao_extratos', 'grupo' => 'Financeiro', 'nome' => 'Conciliacao de Extratos', 'url' => 'modulos/financeiro/conciliacao_extratos.php', 'ordem' => 285],
        ['codigo' => 'financeiro_conciliacao_cartao', 'grupo' => 'Financeiro', 'nome' => 'Conciliacao de Cartao de Credito', 'url' => 'modulos/financeiro/conciliacao_cartao_credito.php', 'ordem' => 286, 'somente_master' => true],
        ['codigo' => 'financeiro_cartao_credito', 'grupo' => 'Financeiro', 'nome' => 'Cartao de Credito', 'url' => 'modulos/financeiro/cartao_credito.php', 'ordem' => 287, 'somente_master' => true],

        ['codigo' => 'estoque', 'grupo' => 'Estoque', 'nome' => 'Estoque', 'url' => 'modulos/estoque/menu_estoque.php', 'ordem' => 290],
        ['codigo' => 'estoque_posicao', 'grupo' => 'Estoque', 'nome' => 'Posicao de Estoque', 'url' => 'modulos/estoque/posicao_estoque.php', 'ordem' => 300],

        ['codigo' => 'gestao', 'grupo' => 'Gestao', 'nome' => 'Gestao', 'url' => 'modulos/gestao/menu_gestao.php', 'ordem' => 305],
        ['codigo' => 'gestao_dre', 'grupo' => 'Gestao', 'nome' => 'DRE', 'url' => 'modulos/gestao/dre.php', 'ordem' => 306],

        ['codigo' => 'rotinas_operacionais', 'grupo' => 'Rotinas Operacionais', 'nome' => 'Rotinas Operacionais', 'url' => 'modulos/rotinas_operacionais/menu_rotinas_operacionais.php', 'ordem' => 307],
        ['codigo' => 'recebimento_mercadorias', 'grupo' => 'Rotinas Operacionais', 'nome' => 'Recebimento de Mercadorias', 'url' => 'modulos/rotinas_operacionais/recebimento_mercadorias.php', 'ordem' => 308],

        ['codigo' => 'colaboradores', 'grupo' => 'Colaboradores', 'nome' => 'Colaboradores', 'url' => 'modulos/colaboradores/menu_colaboradores.php', 'ordem' => 311],
        ['codigo' => 'colaboradores_cadastro', 'grupo' => 'Colaboradores', 'nome' => 'Cadastro', 'url' => 'modulos/colaboradores/cadastro.php', 'ordem' => 312],
        ['codigo' => 'colaboradores_folha_pagamento', 'grupo' => 'Colaboradores', 'nome' => 'Folha de Pagamento', 'url' => 'modulos/colaboradores/folha_pagamento.php', 'ordem' => 313],
        ['codigo' => 'colaboradores_historico_folhas', 'grupo' => 'Colaboradores', 'nome' => 'Historico de Folhas', 'url' => 'modulos/colaboradores/historico_folhas.php', 'ordem' => 314],
        ['codigo' => 'colaboradores_vales_diarios', 'grupo' => 'Colaboradores', 'nome' => 'Vales Diarios', 'url' => 'modulos/colaboradores/vales_diarios.php', 'ordem' => 315],

        ['codigo' => 'unimed', 'grupo' => 'Unimed', 'nome' => 'Unimed', 'url' => 'modulos/unimed/menu_unimed.php', 'ordem' => 316, 'somente_master' => true],
        ['codigo' => 'unimed_cadastro', 'grupo' => 'Unimed', 'nome' => 'Cadastro de Usuarios', 'url' => 'modulos/unimed/cadastro.php', 'ordem' => 317, 'somente_master' => true],
        ['codigo' => 'unimed_faturas', 'grupo' => 'Unimed', 'nome' => 'Faturas Mensais', 'url' => 'modulos/unimed/faturas.php', 'ordem' => 318, 'somente_master' => true],

        ['codigo' => 'energia', 'grupo' => 'Energia', 'nome' => 'Energia', 'url' => 'modulos/energia/menu_energia.php', 'ordem' => 319, 'somente_master' => true],
        ['codigo' => 'energia_contas', 'grupo' => 'Energia', 'nome' => 'Contas de Energia', 'url' => 'modulos/energia/contas.php', 'ordem' => 320, 'somente_master' => true],
        ['codigo' => 'energia_operacoes', 'grupo' => 'Energia', 'nome' => 'Operacoes', 'url' => 'modulos/energia/operacoes.php', 'ordem' => 321, 'somente_master' => true],

        ['codigo' => 'desconto_cheques', 'grupo' => 'Desconto de Cheques', 'nome' => 'Desconto de Cheques', 'url' => 'modulos/desconto_cheques/menu_desconto_cheques.php', 'ordem' => 322, 'somente_master' => true],
        ['codigo' => 'desconto_cheques_clientes', 'grupo' => 'Desconto de Cheques', 'nome' => 'Clientes', 'url' => 'modulos/desconto_cheques/clientes.php', 'ordem' => 323, 'somente_master' => true],
        ['codigo' => 'desconto_cheques_operacoes', 'grupo' => 'Desconto de Cheques', 'nome' => 'Operacoes', 'url' => 'modulos/desconto_cheques/operacoes.php', 'ordem' => 324, 'somente_master' => true],
        ['codigo' => 'desconto_cheques_feriados', 'grupo' => 'Desconto de Cheques', 'nome' => 'Feriados', 'url' => 'modulos/desconto_cheques/feriados.php', 'ordem' => 325, 'somente_master' => true],
        ['codigo' => 'desconto_cheques_analise', 'grupo' => 'Desconto de Cheques', 'nome' => 'Analise de Cheques', 'url' => 'modulos/desconto_cheques/analise_cheques.php', 'ordem' => 325, 'somente_master' => true],
        ['codigo' => 'desconto_cheques_simulador', 'grupo' => 'Desconto de Cheques', 'nome' => 'Simulador', 'url' => 'modulos/desconto_cheques/simulador.php', 'ordem' => 325, 'somente_master' => true],

        ['codigo' => 'vale_compras', 'grupo' => 'Vale-Compras', 'nome' => 'Vale-Compras', 'url' => 'modulos/vale_compras/cadastro.php', 'ordem' => 326, 'somente_master' => true],
        ['codigo' => 'vale_compras_operacoes', 'grupo' => 'Vale-Compras', 'nome' => 'Operacoes', 'url' => 'modulos/vale_compras/cadastro.php', 'ordem' => 327, 'somente_master' => true],

        ['codigo' => 'movimentacao_baixa', 'grupo' => 'Movimentacao/Baixa', 'nome' => 'Movimentacao/Baixa', 'url' => 'modulos/movimentacao_baixa/menu_movimentacao_baixa.php', 'ordem' => 328, 'somente_master' => true],
        ['codigo' => 'movimentacao_baixa_caixa_banco', 'grupo' => 'Movimentacao/Baixa', 'nome' => 'Caixa/Banco', 'url' => 'modulos/movimentacao_baixa/caixa_banco.php', 'ordem' => 329, 'somente_master' => true],
        ['codigo' => 'movimentacao_baixa_contas_pagar', 'grupo' => 'Movimentacao/Baixa', 'nome' => 'Contas a Pagar', 'url' => 'modulos/movimentacao_baixa/contas_pagar.php', 'ordem' => 330, 'somente_master' => true],
        ['codigo' => 'movimentacao_baixa_contas_receber', 'grupo' => 'Movimentacao/Baixa', 'nome' => 'Contas a Receber', 'url' => 'modulos/movimentacao_baixa/contas_receber.php', 'ordem' => 331, 'somente_master' => true],
        ['codigo' => 'movimentacao_baixa_acertos', 'grupo' => 'Movimentacao/Baixa', 'nome' => 'Acertos', 'url' => 'modulos/movimentacao_baixa/acertos.php', 'ordem' => 332, 'somente_master' => true],
        ['codigo' => 'movimentacao_baixa_clientes', 'grupo' => 'Movimentacao/Baixa', 'nome' => 'Clientes', 'url' => 'modulos/movimentacao_baixa/clientes.php', 'ordem' => 332, 'somente_master' => true],
        ['codigo' => 'movimentacao_baixa_fornecedores', 'grupo' => 'Movimentacao/Baixa', 'nome' => 'Fornecedores', 'url' => 'modulos/movimentacao_baixa/fornecedores.php', 'ordem' => 333, 'somente_master' => true],
        ['codigo' => 'movimentacao_baixa_contas_bnc', 'grupo' => 'Movimentacao/Baixa', 'nome' => 'Contas BNC002', 'url' => 'modulos/movimentacao_baixa/contas_bnc.php', 'ordem' => 334, 'somente_master' => true],
        ['codigo' => 'movimentacao_baixa_tipoes', 'grupo' => 'Movimentacao/Baixa', 'nome' => 'TipoES', 'url' => 'modulos/movimentacao_baixa/tipoes.php', 'ordem' => 335, 'somente_master' => true],
        ['codigo' => 'movimentacao_baixa_recorrencias', 'grupo' => 'Movimentacao/Baixa', 'nome' => 'Recorrencias', 'url' => 'modulos/movimentacao_baixa/recorrencias.php', 'ordem' => 336, 'somente_master' => true],
        ['codigo' => 'movimentacao_baixa_investimentos', 'grupo' => 'Movimentacao/Baixa', 'nome' => 'Investimentos', 'url' => 'modulos/movimentacao_baixa/investimentos.php', 'ordem' => 337, 'somente_master' => true],
        ['codigo' => 'movimentacao_baixa_access_legado', 'grupo' => 'Movimentacao/Baixa', 'nome' => 'Analise Access', 'url' => 'modulos/movimentacao_baixa/access_legado.php', 'ordem' => 338, 'somente_master' => true],
        ['codigo' => 'movimentacao_baixa_access_tabela', 'grupo' => 'Movimentacao/Baixa', 'nome' => 'Tabela Access', 'url' => 'modulos/movimentacao_baixa/access_tabela.php', 'ordem' => 339, 'somente_master' => true],

        ['codigo' => 'whatsapp', 'grupo' => 'Administracao', 'nome' => 'WhatsApp Gerencial', 'url' => 'modulos/whatsapp/index.php', 'ordem' => 310],
        ['codigo' => 'whatsapp_operacional', 'grupo' => 'Administracao', 'nome' => 'WhatsApp Operacional', 'url' => 'modulos/whatsapp_operacional/index.php', 'ordem' => 311],
        ['codigo' => 'usuarios', 'grupo' => 'Administracao', 'nome' => 'Gerenciar Usuarios', 'url' => 'modulos/usuarios/listar.php', 'ordem' => 320],
        ['codigo' => 'usuarios_permissoes', 'grupo' => 'Administracao', 'nome' => 'Permissoes por Perfil', 'url' => 'modulos/usuarios/permissoes.php', 'ordem' => 325],
        ['codigo' => 'usuarios_permissoes_usuario', 'grupo' => 'Administracao', 'nome' => 'Permissoes por Usuario', 'url' => 'modulos/usuarios/permissoes_usuario.php', 'ordem' => 326],
        ['codigo' => 'empresas', 'grupo' => 'Administracao', 'nome' => 'Gerenciar Empresas', 'url' => 'modulos/empresas/listar.php', 'ordem' => 330],
        ['codigo' => 'empresas_modulos', 'grupo' => 'Administracao', 'nome' => 'Modulos da Empresa', 'url' => 'modulos/empresas/modulos.php', 'ordem' => 340],
    ];
}

function sistemaModuloDefinicao(string $codigo): array
{
    static $catalogo;
    if ($catalogo === null) {
        $catalogo = array_column(sistemaModulosPadrao(), null, 'codigo');
    }
    return $catalogo[$codigo] ?? [];
}

function moduloAceitaPerfil(string $codigo, string $perfil): bool
{
    $def = sistemaModuloDefinicao($codigo);
    if (!empty($def['somente_master'])) {
        return $perfil === 'MASTER';
    }
    return !isset($def['perfis']) || in_array($perfil, $def['perfis'], true);
}

function moduloDisponivelNaEmpresa(string $codigo, int $empresa): bool
{
    if ($codigo === 'financeiro_quitacao_automatica') return $empresa === 1;
    if (in_array($codigo, ['fechamento_ticket_comercial', 'fechamento_vr_comercial', 'fechamento_pluxee_comercial'], true)) return $empresa === 1;
    if (empty(sistemaModuloDefinicao($codigo)['piloto_ivb'])) {
        return true;
    }
    require_once __DIR__ . '/../modulos/fechamentodecaixa/ivb_acesso.php';
    return ivbEmpresaHabilitada($empresa);
}

function garantirTabelasModulos(PDO $pdo): void
{
    static $executado = false;
    if ($executado) {
        return;
    }
    $executado = true;

    $modulosPadrao = sistemaModulosPadrao();
    $codigosPadrao = array_column($modulosPadrao, 'codigo');
    $tabelas = ['sistema_modulos', 'empresa_modulos', 'perfil_modulos', 'usuario_modulos'];

    $placeholdersTabelas = implode(',', array_fill(0, count($tabelas), '?'));
    $stmtTabelas = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME IN ({$placeholdersTabelas})
    ");
    $stmtTabelas->execute($tabelas);

    if ((int)$stmtTabelas->fetchColumn() === count($tabelas)) {
        $placeholdersCodigos = implode(',', array_fill(0, count($codigosPadrao), '?'));
        $stmtModulos = $pdo->prepare("
            SELECT COUNT(*)
            FROM sistema_modulos
            WHERE codigo IN ({$placeholdersCodigos})
              AND ativo = 'S'
        ");
        $stmtModulos->execute($codigosPadrao);

        if ((int)$stmtModulos->fetchColumn() === count($codigosPadrao)) {
            $stmtEmpresasSemModulo = $pdo->query("
                SELECT COUNT(*)
                FROM empresas e
                CROSS JOIN sistema_modulos sm
                WHERE sm.ativo = 'S'
                  AND EXISTS (
                      SELECT 1
                      FROM empresa_modulos em_existente
                      WHERE em_existente.empresa_id = e.id
                  )
                  AND NOT EXISTS (
                      SELECT 1
                      FROM empresa_modulos em
                      WHERE em.empresa_id = e.id
                        AND em.modulo_id = sm.id
                  )
            ");

            if ((int)$stmtEmpresasSemModulo->fetchColumn() === 0) {
                return;
            }
        }
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sistema_modulos (
            id INT AUTO_INCREMENT PRIMARY KEY,
            codigo VARCHAR(80) NOT NULL UNIQUE,
            grupo VARCHAR(80) NOT NULL,
            nome VARCHAR(120) NOT NULL,
            url VARCHAR(255) NULL,
            ordem INT NOT NULL DEFAULT 0,
            ativo CHAR(1) NOT NULL DEFAULT 'S',
            criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            atualizado_em DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_sistema_modulos_grupo (grupo, ordem)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS empresa_modulos (
            id INT AUTO_INCREMENT PRIMARY KEY,
            empresa_id INT NOT NULL,
            modulo_id INT NOT NULL,
            ativo CHAR(1) NOT NULL DEFAULT 'S',
            atualizado_por INT NULL,
            atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_empresa_modulo (empresa_id, modulo_id),
            INDEX idx_empresa_modulos_empresa (empresa_id),
            CONSTRAINT fk_empresa_modulos_modulo
                FOREIGN KEY (modulo_id) REFERENCES sistema_modulos(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS perfil_modulos (
            id INT AUTO_INCREMENT PRIMARY KEY,
            perfil VARCHAR(30) NOT NULL,
            modulo_id INT NOT NULL,
            ativo CHAR(1) NOT NULL DEFAULT 'S',
            atualizado_por INT NULL,
            atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_perfil_modulo (perfil, modulo_id),
            INDEX idx_perfil_modulos_perfil (perfil),
            CONSTRAINT fk_perfil_modulos_modulo
                FOREIGN KEY (modulo_id) REFERENCES sistema_modulos(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS usuario_modulos (
            id INT AUTO_INCREMENT PRIMARY KEY,
            usuario_id INT NOT NULL,
            modulo_id INT NOT NULL,
            ativo CHAR(1) NOT NULL DEFAULT 'S',
            atualizado_por INT NULL,
            atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_usuario_modulo (usuario_id, modulo_id),
            INDEX idx_usuario_modulos_usuario (usuario_id),
            CONSTRAINT fk_usuario_modulos_modulo
                FOREIGN KEY (modulo_id) REFERENCES sistema_modulos(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $stmt = $pdo->prepare("
        INSERT INTO sistema_modulos (codigo, grupo, nome, url, ordem, ativo)
        VALUES (?, ?, ?, ?, ?, 'S')
        ON DUPLICATE KEY UPDATE
            grupo = VALUES(grupo),
            nome = VALUES(nome),
            url = VALUES(url),
            ordem = VALUES(ordem),
            ativo = 'S'
    ");

    foreach ($modulosPadrao as $modulo) {
        $stmt->execute([
            $modulo['codigo'],
            $modulo['grupo'],
            $modulo['nome'],
            $modulo['url'],
            $modulo['ordem'],
        ]);
    }

    $pdo->exec("
        UPDATE sistema_modulos
        SET ativo = 'N'
        WHERE codigo = 'lista_recebimentos_mercadorias'
    ");

    $pdo->exec("
        INSERT INTO empresa_modulos (empresa_id, modulo_id, ativo)
        SELECT e.id, sm.id, 'S'
        FROM empresas e
        CROSS JOIN sistema_modulos sm
        WHERE sm.ativo = 'S'
          AND EXISTS (
              SELECT 1
              FROM empresa_modulos em_existente
              WHERE em_existente.empresa_id = e.id
          )
          AND NOT EXISTS (
              SELECT 1
              FROM empresa_modulos em
              WHERE em.empresa_id = e.id
                AND em.modulo_id = sm.id
          )
    ");
}

function empresaTemConfiguracaoModulos(PDO $pdo, int $empresaId): bool
{
    garantirTabelasModulos($pdo);

    static $cache = [];
    if (array_key_exists($empresaId, $cache)) {
        return $cache[$empresaId];
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM empresa_modulos WHERE empresa_id = ?");
    $stmt->execute([$empresaId]);
    $cache[$empresaId] = (int)$stmt->fetchColumn() > 0;

    return $cache[$empresaId];
}

function moduloEmpresaPermitido(PDO $pdo, int $empresaId, string $codigo): bool
{
    if (!moduloDisponivelNaEmpresa($codigo, $empresaId)) {
        return false;
    }
    garantirTabelasModulos($pdo);

    if (($_SESSION['nivel'] ?? '') === 'MASTER' && in_array($codigo, ['usuarios', 'usuarios_permissoes', 'usuarios_permissoes_usuario', 'empresas', 'empresas_modulos'], true)) {
        return true;
    }

    if (!empresaTemConfiguracaoModulos($pdo, $empresaId)) {
        return true;
    }

    static $cachePermissoes = [];
    if (!isset($cachePermissoes[$empresaId])) {
        $stmtPermissoes = $pdo->prepare("
            SELECT sm.codigo, em.ativo
            FROM sistema_modulos sm
            INNER JOIN empresa_modulos em
                ON em.modulo_id = sm.id
            WHERE sm.ativo = 'S'
              AND em.empresa_id = ?
        ");
        $stmtPermissoes->execute([$empresaId]);
        $cachePermissoes[$empresaId] = $stmtPermissoes->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    return ($cachePermissoes[$empresaId][$codigo] ?? 'N') === 'S';
}

function perfisSistema(): array
{
    return ['MASTER', 'ADMIN', 'OPERADOR', 'CONFERENTE'];
}

function perfilTemConfiguracaoModulos(PDO $pdo, string $perfil): bool
{
    garantirTabelasModulos($pdo);

    $perfil = strtoupper(trim($perfil));
    if ($perfil === '' || $perfil === 'MASTER') {
        return true;
    }

    static $cache = [];
    if (array_key_exists($perfil, $cache)) {
        return $cache[$perfil];
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM perfil_modulos WHERE perfil = ?");
    $stmt->execute([$perfil]);
    $cache[$perfil] = (int)$stmt->fetchColumn() > 0;

    return $cache[$perfil];
}

function moduloPerfilPermitido(PDO $pdo, string $perfil, string $codigo): bool
{
    garantirTabelasModulos($pdo);

    $perfil = strtoupper(trim($perfil));

    if ($perfil === 'MASTER') {
        return true;
    }

    if ($perfil === '' || !moduloAceitaPerfil($codigo, $perfil)) {
        return false;
    }

    if (!perfilTemConfiguracaoModulos($pdo, $perfil)) {
        return empty(sistemaModuloDefinicao($codigo)['padrao_bloqueado']);
    }

    static $cachePermissoes = [];
    if (!isset($cachePermissoes[$perfil])) {
        $stmtPermissoes = $pdo->prepare("
            SELECT sm.codigo, pm.ativo
            FROM sistema_modulos sm
            INNER JOIN perfil_modulos pm
                ON pm.modulo_id = sm.id
            WHERE sm.ativo = 'S'
              AND pm.perfil = ?
        ");
        $stmtPermissoes->execute([$perfil]);
        $cachePermissoes[$perfil] = $stmtPermissoes->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    return ($cachePermissoes[$perfil][$codigo] ?? 'N') === 'S';
}

function usuarioTemConfiguracaoModulos(PDO $pdo, int $usuarioId): bool
{
    garantirTabelasModulos($pdo);

    if ($usuarioId <= 0) {
        return false;
    }

    static $cache = [];
    if (array_key_exists($usuarioId, $cache)) {
        return $cache[$usuarioId];
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM usuario_modulos WHERE usuario_id = ?");
    $stmt->execute([$usuarioId]);
    $cache[$usuarioId] = (int)$stmt->fetchColumn() > 0;

    return $cache[$usuarioId];
}

function moduloUsuarioPermitido(PDO $pdo, int $usuarioId, string $codigo): ?bool
{
    garantirTabelasModulos($pdo);

    if ($usuarioId <= 0 || !usuarioTemConfiguracaoModulos($pdo, $usuarioId)) {
        return null;
    }

    static $cachePermissoes = [];
    if (!isset($cachePermissoes[$usuarioId])) {
        $stmtPermissoes = $pdo->prepare("
            SELECT sm.codigo, um.ativo
            FROM sistema_modulos sm
            INNER JOIN usuario_modulos um
                ON um.modulo_id = sm.id
            WHERE sm.ativo = 'S'
              AND um.usuario_id = ?
        ");
        $stmtPermissoes->execute([$usuarioId]);
        $cachePermissoes[$usuarioId] = $stmtPermissoes->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    return ($cachePermissoes[$usuarioId][$codigo] ?? 'N') === 'S';
}

function moduloPermitido(PDO $pdo, int $empresaId, string $codigo, ?string $perfil = null): bool
{
    $perfil = $perfil ?? ($_SESSION['nivel'] ?? '');

    if ($codigo === 'financeiro_config_recebiveis'
        && (!moduloPerfilPermitido($pdo, $perfil, 'financeiro')
            || !moduloPermitido($pdo, $empresaId, 'financeiro', $perfil))) {
        return false;
    }

    if (!moduloEmpresaPermitido($pdo, $empresaId, $codigo)) {
        return false;
    }

    if ($perfil === 'MASTER') {
        return true;
    }

    if ($codigo === 'fechamento_pluxee_comercial' && !moduloPerfilPermitido($pdo, $perfil, 'fechamento_importar_recebimentos')) {
        return false;
    }
    if (in_array($codigo, ['fechamento_vr_comercial', 'fechamento_pluxee_comercial'], true) && !moduloPermitido($pdo, $empresaId, 'fechamento_importar_recebimentos', $perfil)) {
        return false;
    }

    if (!empty(sistemaModuloDefinicao($codigo)['piloto_ivb']) && !ivbOperadoresHabilitados($empresaId)) {
        return false;
    }

    if (!moduloAceitaPerfil($codigo, $perfil)) {
        return false;
    }

    if ($codigo === 'tesouraria_movimentacao') {
        foreach (['tesouraria_movimentacao_abertura', 'tesouraria_movimentacao_fechamento', 'tesouraria_movimentacao_completa'] as $codigoFilho) {
            if (moduloPermitido($pdo, $empresaId, $codigoFilho, $perfil)) {
                return true;
            }
        }
    }

    $permissaoUsuario = moduloUsuarioPermitido($pdo, (int)($_SESSION['usuario_id'] ?? 0), $codigo);
    if ($permissaoUsuario !== null) {
        return $permissaoUsuario;
    }

    return moduloPerfilPermitido($pdo, $perfil, $codigo);
}

function empresaTemModuloDoGrupo(PDO $pdo, int $empresaId, string $grupo): bool
{
    garantirTabelasModulos($pdo);

    if (!empresaTemConfiguracaoModulos($pdo, $empresaId)) {
        return true;
    }

    static $cacheGruposPorEmpresa = [];
    if (!isset($cacheGruposPorEmpresa[$empresaId])) {
        $stmt = $pdo->prepare("
            SELECT DISTINCT sm.grupo
            FROM sistema_modulos sm
            INNER JOIN empresa_modulos em
                ON em.modulo_id = sm.id
            WHERE sm.ativo = 'S'
              AND em.empresa_id = ?
              AND em.ativo = 'S'
        ");
        $stmt->execute([$empresaId]);
        $cacheGruposPorEmpresa[$empresaId] = array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
    }

    return isset($cacheGruposPorEmpresa[$empresaId][$grupo]);
}

function grupoPermitido(PDO $pdo, int $empresaId, string $grupo, ?string $perfil = null): bool
{
    garantirTabelasModulos($pdo);

    $perfil = $perfil ?? ($_SESSION['nivel'] ?? '');

    if ($perfil === 'MASTER' && $grupo !== 'Fechamento') {
        return empresaTemModuloDoGrupo($pdo, $empresaId, $grupo);
    }

    $modulosGrupo = array_filter(sistemaModulosPadrao(), function (array $modulo) use ($grupo): bool {
        return ($modulo['grupo'] ?? '') === $grupo;
    });

    foreach ($modulosGrupo as $modulo) {
        if (moduloPermitido($pdo, $empresaId, $modulo['codigo'], $perfil)) {
            return true;
        }
    }

    return false;
}

function filtrarOpcoesPorModulo(PDO $pdo, int $empresaId, array $opcoes): array
{
    return array_values(array_filter($opcoes, function (array $opcao) use ($pdo, $empresaId): bool {
        if (!empty($opcao['modulos']) && is_array($opcao['modulos'])) {
            foreach ($opcao['modulos'] as $codigoPossivel) {
                if (moduloPermitido($pdo, $empresaId, (string)$codigoPossivel)) {
                    return true;
                }
            }

            return false;
        }

        $codigo = $opcao['modulo'] ?? '';
        return $codigo === '' || moduloPermitido($pdo, $empresaId, $codigo);
    }));
}
