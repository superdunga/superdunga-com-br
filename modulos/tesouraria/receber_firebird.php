<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

require '../../config/conexao.php';

header('Content-Type: application/json');

/* =========================
   PARÂMETRO TABELA
========================= */
if (defined('J7_TABELA')) {
    $_GET['tabela'] = J7_TABELA . (defined('J7_ESCOPO') ? '_ativos' : '');
    $_GET['confirmar_snapshot'] = '1';
    ini_set('display_errors', 0);
}
$tabela = $_GET['tabela'] ?? 'bnc001';

$tabelas_permitidas = [
    'bnc001',
    'bnc002',
    'bnc005',
    'cr001',
    'cr001_ativos',
    'cr003',
    'cr003_ativos',
    'cr002',
    'cp001',
    'cp003',
    'cp004',
    'est007',
    'est004',
    'est005',
    'est006',
    'est008',
    'rep001',
    'func001',
    'zconfig005',
    'bnc002_ativos',
    'bnc005_ativos',
    'cp001_ativos',
    'cp003_ativos',
    'cp004_ativos',
    'est004_ativos',
    'est005_ativos',
    'est006_ativos',
    'est008_ativos',
    'cr002_ativos',
    'zconfig005_ativos',
    'est007_ativos',
];

if (!in_array($tabela, $tabelas_permitidas)) {
    echo json_encode(["erro" => "Tabela inválida"]);
    exit;
}

/* =========================
   RECEBER JSON
========================= */
$input = file_get_contents("php://input");

if (!$input) {
    echo json_encode(["erro" => "Nenhum dado recebido"]);
    exit;
}

$dados = defined('J7_DADOS') ? J7_DADOS : json_decode($input, true);

if (!is_array($dados)) {
    echo json_encode(["erro" => "JSON invalido"]);
    exit;
}

if (count($dados) === 0 && substr($tabela, -7) !== '_ativos') {
    echo json_encode([
        "status" => "ok",
        "processados" => 0
    ]);
    exit;
}

$processados = 0;

if (in_array($tabela,['cr001','cr003','cr003_ativos','bnc001'],true)
    && ((int)($_GET['empresa'] ?? 0)===1 || (int)($dados[0]['EMPRESA'] ?? 0)===1)) {
    $baseQuitacao=$pdo_master->query('SELECT DATABASE()')->fetchColumn();
    if ((getenv('SD_QUIT_AMBIENTE')==='homologacao' && preg_match('/^teste_quitacao_[a-f0-9]{12}$/D',$baseQuitacao))
        || ($baseQuitacao==='etelema_superdunga' && $pdo_master->query("SELECT 1 FROM armazem_quitacao_recebimentos
            WHERE empresa_id=1 AND CMCONTADOR=14 AND origem='CIELO_API_OUTROS' LIMIT 1")->fetchColumn())) {
        require_once __DIR__.'/../../config/quitacao_espelho.php';
    }
}

if ($tabela === 'cr003' || $tabela === 'cr003_ativos') {
    $empresaCr = (int)($_GET['empresa'] ?? 0);
    $valido = in_array($empresaCr, [1, 4, 5], true);
    if ($tabela === 'cr003') {
        $inteiros = ['EMPRESA','QTCRCONTADOR','CRCONTADOR','CONTACAIXA','QTCRESTORNO',
            'NUMDOC','USERBAIXA','MANIFESTO','LANCEXTRA','TURNOCX','EMPDESTINO',
            'NUMAUTENTICACAO','LANCTOCXJUROS','LANCTOCXDESCONTO','LANCTOCREDUSADO'];
        $datas = ['DTREC','DTBAIXA','REGSTAMP'];
        $valores = ['VLRRECEBIDO','DESCONTO','JUROS','VLRCORRIGIDO','TAXACARTAO','JUROSCARTAO','VLRDEVOLUCOES','VLRCREDITO'];
        $valores = array_merge($valores, ['JUROCORRECAO','DESCCORRECAO','VLRCREDITOUSADO']);
        $textos = ['NUMCHEQUE'=>20, 'TIPODOC'=>5, 'NOMEBANCO'=>20, 'NUMCONTA'=>10,
            'OBSBAIXA'=>120, 'USOLIVRE'=>10, 'BAIXADOAPRAZO'=>1, 'CONFIRMADO'=>1,
            'COMISSAOPAGA'=>1, 'CARTAOANTECIPADO'=>1, 'REGEXPORT'=>1,
            'BAIXAAUTOMATICA'=>1, 'GEROUPONTUACAO'=>1];
        // Versoes anteriores do LJ ainda nao possuem esta coluna.
        $textos['BAIXADODEVCRED'] = 1;
        $camposCr = array_merge($inteiros, $datas, $valores, array_keys($textos));
        foreach ($dados as $linha) {
            if (is_array($linha)) $linha += ['BAIXADODEVCRED' => null];
            if (!is_array($linha) || count($linha) !== count($camposCr) ||
                array_diff($camposCr, array_keys($linha)) || ($linha['EMPRESA'] ?? null) !== $empresaCr ||
                !isset($linha['QTCRCONTADOR'])) {
                $valido = false;
                break;
            }
            foreach ($inteiros as $campo) {
                $v = $linha[$campo];
                if ($v !== null && (!is_int($v) || $v < -2147483648 || $v > 2147483647)) $valido = false;
            }
            foreach ($datas as $campo) {
                $v = $linha[$campo];
                if ($v === null) continue;
                $dt = is_string($v) && preg_match('/^[1-9]\d{3}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{6}$/D', $v)
                    ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $v, new DateTimeZone('UTC')) : false;
                if (!$dt || $dt->format('Y-m-d H:i:s.u') !== $v) $valido = false;
            }
            foreach ($valores as $campo) {
                $v = $linha[$campo];
                if ($v !== null && (!is_string($v) || !preg_match('/^-?\d{1,10}(?:\.\d{1,8})?$/D', $v))) $valido = false;
            }
            foreach ($textos as $campo => $limite) {
                $v = $linha[$campo];
                if ($v !== null && (!is_string($v) || !preg_match('/^.{0,' . $limite . '}$/suD', $v))) {
                    $valido = false;
                    break;
                }
            }
            if (!$valido) break;
        }
    } elseif (!defined('J7_ESCOPO')) {
        $valido = $valido && $dados && !isset($_GET['sync_id'])
            && array_values($dados) === $dados && count(array_filter($dados, 'is_int')) === count($dados);
    }
    if (!$valido) {
        http_response_code(422);
        echo json_encode(['erro'=>'Empresa ou chave CR003 invalida']);
        exit;
    }
}

function garantirControleExclusaoCR001(PDO $pdo): void
{
    $colunas = [
        'excluido_firebird' => "ALTER TABLE armazem_cr001 ADD excluido_firebird CHAR(1) NOT NULL DEFAULT 'N'",
        'data_exclusao_firebird' => "ALTER TABLE armazem_cr001 ADD data_exclusao_firebird DATETIME NULL",
        'motivo_sync' => "ALTER TABLE armazem_cr001 ADD motivo_sync VARCHAR(100) NULL",
        'ultima_presenca_firebird' => "ALTER TABLE armazem_cr001 ADD ultima_presenca_firebird DATETIME NULL",
    ];

    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'armazem_cr001'
          AND COLUMN_NAME = ?
    ");

    foreach ($colunas as $coluna => $sql) {
        $stmt->execute([$coluna]);
        if ((int)$stmt->fetchColumn() === 0) {
            $pdo->exec($sql);
        }
    }

    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'armazem_cr001'
          AND INDEX_NAME = 'idx_cr001_excluido_dtlanc'
    ");
    $stmt->execute();
    if ((int)$stmt->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE armazem_cr001 ADD INDEX idx_cr001_excluido_dtlanc (excluido_firebird, DTLANC)");
    }
}

function normalizarColunasChave($colunasChave): array
{
    return is_array($colunasChave) ? array_values($colunasChave) : [$colunasChave];
}

function normalizarValorChaveAtivo($valor): string
{
    if (is_int($valor)) {
        return (string)$valor;
    }

    if (is_float($valor) && floor($valor) == $valor) {
        return (string)(int)$valor;
    }

    $texto = trim((string)$valor);
    if (preg_match('/^-?\d+\.0+$/', $texto)) {
        return (string)(int)$texto;
    }

    return $texto;
}

function montarChaveAtivo($item, array $colunasChave): ?string
{
    if (!is_array($item) && count($colunasChave) === 1) {
        return ($item !== null && $item !== '') ? normalizarValorChaveAtivo($item) : null;
    }

    if (!is_array($item)) {
        return null;
    }

    $partes = [];
    foreach ($colunasChave as $coluna) {
        if (!array_key_exists($coluna, $item) || $item[$coluna] === null || $item[$coluna] === '') {
            return null;
        }
        $partes[] = normalizarValorChaveAtivo($item[$coluna]);
    }

    return implode("\x1F", $partes);
}

function montarExpressaoChaveSql(string $alias, array $colunasChave): string
{
    $partes = array_map(function ($coluna) use ($alias) {
        return "COALESCE(CAST($alias.`$coluna` AS CHAR), '')";
    }, $colunasChave);

    return count($partes) === 1 ? $partes[0] : 'CONCAT_WS(CHAR(31), ' . implode(', ', $partes) . ')';
}

function garantirControleExclusaoTabela(PDO $pdo, string $nomeTabela, $colunasChave): void
{
    $colunasChave = normalizarColunasChave($colunasChave);

    $colunas = [
        'excluido_firebird' => "ALTER TABLE `$nomeTabela` ADD excluido_firebird CHAR(1) NOT NULL DEFAULT 'N'",
        'data_exclusao_firebird' => "ALTER TABLE `$nomeTabela` ADD data_exclusao_firebird DATETIME NULL",
        'motivo_sync' => "ALTER TABLE `$nomeTabela` ADD motivo_sync VARCHAR(100) NULL",
        'ultima_presenca_firebird' => "ALTER TABLE `$nomeTabela` ADD ultima_presenca_firebird DATETIME NULL",
    ];

    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
    ");

    foreach ($colunas as $coluna => $sql) {
        $stmt->execute([$nomeTabela, $coluna]);
        if ((int)$stmt->fetchColumn() === 0) {
            $pdo->exec($sql);
        }
    }

    $nomeIndice = 'idx_' . preg_replace('/^armazem_/', '', $nomeTabela) . '_excluido_firebird';
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND INDEX_NAME = ?
    ");
    $stmt->execute([$nomeTabela, $nomeIndice]);
    if ((int)$stmt->fetchColumn() === 0) {
        $colunasIndice = array_map(function ($coluna) {
            return "`$coluna`";
        }, $colunasChave);
        $pdo->exec("ALTER TABLE `$nomeTabela` ADD INDEX `$nomeIndice` (excluido_firebird, " . implode(', ', $colunasIndice) . ")");
    }
}

function garantirTabelaSnapshotAtivos(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sync_firebird_ativos_temp (
            sync_id VARCHAR(64) NOT NULL,
            tabela VARCHAR(80) NOT NULL,
            chave_sync VARCHAR(255) NOT NULL,
            criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (sync_id, tabela, chave_sync),
            INDEX idx_sync_firebird_ativos_temp_tabela (tabela, criado_em)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

function limparSnapshotAtivos(PDO $pdo, string $syncId, string $tabela): void
{
    $stmt = $pdo->prepare("DELETE FROM sync_firebird_ativos_temp WHERE sync_id = ? AND tabela = ?");
    $stmt->execute([$syncId, $tabela]);
}

function inserirSnapshotAtivosEmLotes(PDO $pdo, string $syncId, string $tabela, array $ids): void
{
    foreach (array_chunk($ids, 500) as $lote) {
        $valores = [];
        $params = [];
        foreach ($lote as $id) {
            $valores[] = '(?, ?, ?)';
            $params[] = $syncId;
            $params[] = $tabela;
            $params[] = $id;
        }
        $stmt = $pdo->prepare(
            'INSERT IGNORE INTO sync_firebird_ativos_temp (sync_id, tabela, chave_sync) VALUES '
            . implode(', ', $valores)
        );
        $stmt->execute($params);
    }
}

function garantirTabelasSnapshotEst008(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sync_firebird_est008_temp (
            sync_id VARCHAR(64) NOT NULL,
            empresa INT NOT NULL,
            itemvendacontador INT NOT NULL,
            vendaconta INT NOT NULL,
            produto INT NOT NULL,
            criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (sync_id, empresa, itemvendacontador, vendaconta, produto),
            INDEX idx_sync_est008_criado (criado_em)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sync_firebird_est008_auditoria (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            sync_id VARCHAR(64) NOT NULL,
            empresa INT NOT NULL,
            esperado INT NOT NULL DEFAULT 0,
            recebido INT NOT NULL DEFAULT 0,
            correspondentes INT NOT NULL DEFAULT 0,
            ausentes_mysql INT NOT NULL DEFAULT 0,
            candidatos_exclusao INT NOT NULL DEFAULT 0,
            status VARCHAR(30) NOT NULL,
            mensagem VARCHAR(255) NULL,
            criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            INDEX idx_sync_est008_auditoria (sync_id, empresa)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $colunasControle = [
        'ausente_est008_desde' => "ALTER TABLE armazem_est008 ADD ausente_est008_desde DATETIME NULL",
        'ausente_est008_contagem' => "ALTER TABLE armazem_est008 ADD ausente_est008_contagem TINYINT UNSIGNED NOT NULL DEFAULT 0",
    ];
    $stmtColuna = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'armazem_est008'
          AND COLUMN_NAME = ?
    ");
    foreach ($colunasControle as $coluna => $sqlAlteracao) {
        $stmtColuna->execute([$coluna]);
        if ((int)$stmtColuna->fetchColumn() === 0) {
            $pdo->exec($sqlAlteracao);
        }
    }
}

function limparSnapshotEst008(PDO $pdo, string $syncId, int $empresa): void
{
    $stmt = $pdo->prepare("DELETE FROM sync_firebird_est008_temp WHERE sync_id = ? AND empresa = ?");
    $stmt->execute([$syncId, $empresa]);
}

function inserirSnapshotEst008EmLotes(PDO $pdo, string $syncId, array $chaves): void
{
    foreach (array_chunk($chaves, 250) as $lote) {
        $valores = [];
        $params = [];
        foreach ($lote as $chave) {
            $valores[] = '(?, ?, ?, ?, ?)';
            $params[] = $syncId;
            $params[] = $chave['EMPRESA'];
            $params[] = $chave['ITEMVENDACONTADOR'];
            $params[] = $chave['VENDACONTA'];
            $params[] = $chave['PRODUTO'];
        }
        $stmt = $pdo->prepare(
            'INSERT IGNORE INTO sync_firebird_est008_temp '
            . '(sync_id, empresa, itemvendacontador, vendaconta, produto) VALUES '
            . implode(', ', $valores)
        );
        $stmt->execute($params);
    }
}

function registrarAuditoriaSnapshotEst008(
    PDO $pdo,
    string $syncId,
    int $empresa,
    int $esperado,
    int $recebido,
    int $correspondentes,
    int $ausentesMysql,
    int $candidatosExclusao,
    string $status,
    string $mensagem
): void {
    $stmt = $pdo->prepare("
        INSERT INTO sync_firebird_est008_auditoria (
            sync_id, empresa, esperado, recebido, correspondentes,
            ausentes_mysql, candidatos_exclusao, status, mensagem
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        $syncId, $empresa, $esperado, $recebido, $correspondentes,
        $ausentesMysql, $candidatosExclusao, $status, $mensagem,
    ]);
}

function processarAtivosEst008(PDO $pdo, array $dados): void
{
    $syncId = trim((string)($_GET['sync_id'] ?? ''));
    $empresa = isset($_GET['empresa']) ? (int)$_GET['empresa'] : 0;
    $iniciar = ($_GET['iniciar'] ?? '') === '1';
    $finalizar = ($_GET['finalizar'] ?? '') === '1';
    $previsualizar = ($_GET['previsualizar'] ?? '') === '1';
    $aplicar = ($_GET['aplicar'] ?? '') === '1';
    $esperado = isset($_GET['total_esperado']) ? (int)$_GET['total_esperado'] : 0;

    if ($syncId === '' || strlen($syncId) > 64 || $empresa <= 0) {
        http_response_code(422);
        echo json_encode(['erro' => 'Informe sync_id valido e empresa para o snapshot EST008.']);
        exit;
    }

    garantirTabelasSnapshotEst008($pdo);
    $janela = defined('J7_ESCOPO') ? J7_ESCOPO : '';
    $ausencia = defined('J7_AUSENCIA') ? J7_AUSENCIA : '';
    if ($janela !== '') {
        inserirSnapshotEst008EmLotes($pdo, $syncId, $dados);
    }

    if (!$finalizar) {
        if ($iniciar) {
            limparSnapshotEst008($pdo, $syncId, $empresa);
            $pdo->exec("DELETE FROM sync_firebird_est008_temp WHERE criado_em < DATE_SUB(NOW(), INTERVAL 1 DAY) LIMIT 5000");
        }

        $registros = $dados['registros'] ?? $dados['ativos'] ?? $dados;
        if (!is_array($registros) || empty($registros)) {
            limparSnapshotEst008($pdo, $syncId, $empresa);
            http_response_code(422);
            echo json_encode(['erro' => 'Lote EST008 vazio ou invalido.', 'recebidos' => 0, 'aceitos' => 0]);
            exit;
        }

        $chaves = [];
        foreach ($registros as $indice => $item) {
            if (!is_array($item)) {
                limparSnapshotEst008($pdo, $syncId, $empresa);
                http_response_code(422);
                echo json_encode(['erro' => "Registro EST008 invalido no indice $indice.", 'recebidos' => count($registros), 'aceitos' => 0]);
                exit;
            }

            $valores = [];
            foreach (['EMPRESA', 'ITEMVENDACONTADOR', 'VENDACONTA', 'PRODUTO'] as $coluna) {
                $valor = $item[$coluna] ?? null;
                $valorNormalizado = trim((string)$valor);
                if ($valor === null || !preg_match('/^\d+$/', $valorNormalizado)) {
                    limparSnapshotEst008($pdo, $syncId, $empresa);
                    http_response_code(422);
                    echo json_encode(['erro' => "Chave $coluna invalida no indice $indice.", 'recebidos' => count($registros), 'aceitos' => 0]);
                    exit;
                }
                $valores[$coluna] = (int)$valorNormalizado;
            }

            if ($valores['EMPRESA'] !== $empresa || $valores['ITEMVENDACONTADOR'] <= 0 || $valores['VENDACONTA'] <= 0 || $valores['PRODUTO'] <= 0) {
                limparSnapshotEst008($pdo, $syncId, $empresa);
                http_response_code(422);
                echo json_encode(['erro' => "Chave EST008 fora do escopo no indice $indice.", 'recebidos' => count($registros), 'aceitos' => 0]);
                exit;
            }

            $chaves[] = $valores;
        }

        $pdo->beginTransaction();
        try {
            inserirSnapshotEst008EmLotes($pdo, $syncId, $chaves);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            try {
                limparSnapshotEst008($pdo, $syncId, $empresa);
            } catch (Throwable $cleanupError) {
                error_log('Falha ao limpar snapshot EST008: ' . $cleanupError->getMessage());
            }
            throw $e;
        }

        $stmtTotal = $pdo->prepare("SELECT COUNT(*) FROM sync_firebird_est008_temp WHERE sync_id = ? AND empresa = ?");
        $stmtTotal->execute([$syncId, $empresa]);

        echo json_encode([
            'status' => 'ok',
            'tabela' => 'armazem_est008',
            'sync_id' => $syncId,
            'recebidos' => count($registros),
            'aceitos' => count($chaves),
            'acumulados' => (int)$stmtTotal->fetchColumn(),
            'finalizado' => false,
        ]);
        exit;
    }

    $stmtTotal = $pdo->prepare("SELECT COUNT(*) FROM sync_firebird_est008_temp WHERE sync_id = ? AND empresa = ?");
    $stmtTotal->execute([$syncId, $empresa]);
    $recebido = (int)$stmtTotal->fetchColumn();

    if ($esperado <= 0 || $recebido <= 0 || $recebido !== $esperado) {
        $mensagem = "Contagem do snapshot divergente: esperado=$esperado recebido=$recebido.";
        registrarAuditoriaSnapshotEst008($pdo, $syncId, $empresa, $esperado, $recebido, 0, 0, 0, 'BLOQUEADO', $mensagem);
        limparSnapshotEst008($pdo, $syncId, $empresa);
        http_response_code(409);
        echo json_encode(['erro' => $mensagem, 'snapshot_bloqueado' => true]);
        exit;
    }

    $params = [$syncId, $empresa, $empresa];
    $join = "
        ON t.sync_id = ?
       AND t.empresa = ?
       AND t.empresa = m.EMPRESA
       AND t.itemvendacontador = m.ITEMVENDACONTADOR
       AND t.vendaconta = m.VENDACONTA
       AND t.produto = m.PRODUTO
    ";

    $stmtCorrespondentes = $pdo->prepare("SELECT COUNT(*) FROM armazem_est008 m INNER JOIN sync_firebird_est008_temp t $join WHERE m.EMPRESA = ?");
    $stmtCorrespondentes->execute($params);
    $correspondentes = (int)$stmtCorrespondentes->fetchColumn();
    $ausentesMysql = $recebido - $correspondentes;

    $stmtAtivos = $pdo->prepare("SELECT COUNT(*) FROM armazem_est008 m WHERE EMPRESA = ? AND COALESCE(excluido_firebird, 'N') <> 'S' $janela");
    $stmtAtivos->execute([$empresa]);
    $ativosMysql = (int)$stmtAtivos->fetchColumn();

    $stmtCandidatos = $pdo->prepare("
        SELECT COUNT(*)
        FROM armazem_est008 m
        LEFT JOIN sync_firebird_est008_temp t $join
        WHERE m.EMPRESA = ? $janela
          AND COALESCE(m.excluido_firebird, 'N') <> 'S'
          AND t.sync_id IS NULL
    ");
    $stmtCandidatos->execute($params);
    $candidatos = (int)$stmtCandidatos->fetchColumn();
    $limiteExclusao = max(500, (int)ceil($ativosMysql * 0.02));

    if ($ausentesMysql !== 0 || $candidatos > $limiteExclusao) {
        $mensagem = "Pre-validacao bloqueou o snapshot: ausentes_mysql=$ausentesMysql candidatos_exclusao=$candidatos limite=$limiteExclusao.";
        registrarAuditoriaSnapshotEst008($pdo, $syncId, $empresa, $esperado, $recebido, $correspondentes, $ausentesMysql, $candidatos, 'BLOQUEADO', $mensagem);
        limparSnapshotEst008($pdo, $syncId, $empresa);
        http_response_code(409);
        echo json_encode([
            'erro' => $mensagem,
            'snapshot_bloqueado' => true,
            'processados' => $recebido,
            'correspondentes' => $correspondentes,
            'ausentes_mysql' => $ausentesMysql,
            'candidatos_exclusao' => $candidatos,
            'limite_exclusao' => $limiteExclusao,
        ]);
        exit;
    }

    if ($previsualizar || !$aplicar) {
        $stmtAmostra = $pdo->prepare("
            SELECT
                m.EMPRESA,
                m.ITEMVENDACONTADOR,
                m.VENDACONTA,
                m.PRODUTO,
                m.REGSTAMP,
                m.motivo_sync
            FROM armazem_est008 m
            LEFT JOIN sync_firebird_est008_temp t $join
            WHERE m.EMPRESA = ? $janela
              AND COALESCE(m.excluido_firebird, 'N') <> 'S'
              AND t.sync_id IS NULL
            ORDER BY m.ITEMVENDACONTADOR, m.VENDACONTA, m.PRODUTO
            LIMIT 20
        ");
        $stmtAmostra->execute($params);
        $amostraCandidatos = $stmtAmostra->fetchAll(PDO::FETCH_ASSOC);

        registrarAuditoriaSnapshotEst008($pdo, $syncId, $empresa, $esperado, $recebido, $correspondentes, 0, $candidatos, 'PREVIA', 'Pre-validacao concluida sem alteracoes.');
        limparSnapshotEst008($pdo, $syncId, $empresa);
        echo json_encode([
            'status' => 'ok',
            'modo' => 'previsualizacao',
            'sync_id' => $syncId,
            'processados' => $recebido,
            'correspondentes' => $correspondentes,
            'candidatos_exclusao' => $candidatos,
            'amostra_candidatos' => $amostraCandidatos,
            'finalizado' => false,
        ]);
        exit;
    }

    $pdo->beginTransaction();
    try {
        $stmtReativar = $pdo->prepare("
            UPDATE armazem_est008 m
            INNER JOIN sync_firebird_est008_temp t $join
            SET m.excluido_firebird = 'N',
                m.data_exclusao_firebird = NULL,
                m.motivo_sync = NULL,
                m.ultima_presenca_firebird = NOW(),
                m.ausente_est008_desde = NULL,
                m.ausente_est008_contagem = 0
            WHERE m.EMPRESA = ? $janela
        ");
        $stmtReativar->execute($params);
        $reativados = $stmtReativar->rowCount();

        $stmtMarcarAusentes = $pdo->prepare("
            UPDATE armazem_est008 m
            LEFT JOIN sync_firebird_est008_temp t $join
            SET m.ausente_est008_desde = COALESCE(m.ausente_est008_desde, NOW()),
                m.ausente_est008_contagem = LEAST(m.ausente_est008_contagem + 1, 255)
            WHERE m.EMPRESA = ? $janela $ausencia
              AND COALESCE(m.excluido_firebird, 'N') <> 'S'
              AND t.sync_id IS NULL
        ");
        $stmtMarcarAusentes->execute($params);
        $pendentesConfirmacao = $stmtMarcarAusentes->rowCount();

        $stmtExcluir = $pdo->prepare("
            UPDATE armazem_est008 m
            SET excluido_firebird = 'S',
                data_exclusao_firebird = NOW(),
                motivo_sync = 'Ausente em duas fotos completas consecutivas do EST008'
            WHERE EMPRESA = ? $janela $ausencia
              AND COALESCE(excluido_firebird, 'N') <> 'S'
              AND ausente_est008_contagem >= 2
              AND ausente_est008_desde <= DATE_SUB(NOW(), INTERVAL 10 MINUTE)
        ");
        $stmtExcluir->execute([$empresa]);
        $marcadosExcluidos = $stmtExcluir->rowCount();

        registrarAuditoriaSnapshotEst008($pdo, $syncId, $empresa, $esperado, $recebido, $correspondentes, 0, $candidatos, 'FINALIZADO', "Snapshot EST008 finalizado: pendentes_confirmacao=$pendentesConfirmacao excluidos=$marcadosExcluidos.");
        limparSnapshotEst008($pdo, $syncId, $empresa);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        try {
            limparSnapshotEst008($pdo, $syncId, $empresa);
        } catch (Throwable $cleanupError) {
            error_log('Falha ao limpar snapshot EST008: ' . $cleanupError->getMessage());
        }
        throw $e;
    }

    echo json_encode([
        'status' => 'ok',
        'tabela' => 'armazem_est008',
        'sync_id' => $syncId,
        'processados' => $recebido,
        'correspondentes' => $correspondentes,
        'reativados' => $reativados,
        'pendentes_confirmacao' => $pendentesConfirmacao,
        'marcados_excluidos' => $marcadosExcluidos,
        'finalizado' => true,
    ]);
    exit;
}

function garantirChaveEst006(PDO $pdo): void
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'armazem_est006'
          AND INDEX_NAME = 'uniq_est006_compraconta'
    ");
    $stmt->execute();
    if ((int)$stmt->fetchColumn() > 0) {
        $pdo->exec("ALTER TABLE armazem_est006 DROP INDEX uniq_est006_compraconta");
    }

    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'armazem_est006'
          AND INDEX_NAME = 'uniq_est006_item_compra'
    ");
    $stmt->execute();
    if ((int)$stmt->fetchColumn() === 0) {
        $pdo->exec("
            ALTER TABLE armazem_est006
            ADD UNIQUE KEY uniq_est006_item_compra (EMPRESA, ITEMCOMPRACONTADOR, COMPRACONTA)
        ");
    }
}

function garantirIndiceUnicoPorEmpresa(PDO $pdo, string $nomeTabela, string $nomeIndiceAntigo, string $nomeIndiceNovo, array $colunasChave): void
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND INDEX_NAME = ?
          AND NON_UNIQUE = 0
    ");

    $stmt->execute([$nomeTabela, $nomeIndiceAntigo]);
    if ((int)$stmt->fetchColumn() > 0) {
        $pdo->exec("ALTER TABLE `$nomeTabela` DROP INDEX `$nomeIndiceAntigo`");
    }

    $stmt->execute([$nomeTabela, $nomeIndiceNovo]);
    if ((int)$stmt->fetchColumn() === 0) {
        $colunasIndice = array_map(function ($coluna) {
            return "`$coluna`";
        }, array_merge(['EMPRESA'], $colunasChave));

        $pdo->exec("ALTER TABLE `$nomeTabela` ADD UNIQUE KEY `$nomeIndiceNovo` (" . implode(', ', $colunasIndice) . ")");
    }
}

function removerIndiceSeExistir(PDO $pdo, string $nomeTabela, string $nomeIndice): void
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND INDEX_NAME = ?
    ");
    $stmt->execute([$nomeTabela, $nomeIndice]);

    if ((int)$stmt->fetchColumn() > 0) {
        $pdo->exec("ALTER TABLE `$nomeTabela` DROP INDEX `$nomeIndice`");
    }
}

function garantirChavesMultiEmpresaFirebird(PDO $pdo, ?string $tabela = null): void
{
    $configs = [
        'bnc005' => ['armazem_bnc005', 'uniq_bnc005_escontador', 'uniq_bnc005_empresa_escontador', ['ESCONTADOR']],
        'cp001' => ['armazem_cp001', 'uniq_cp001_cpcontador', 'uniq_cp001_empresa_cpcontador', ['CPCONTADOR']],
        'cp003' => ['armazem_cp003', 'uniq_cp003_fcontador', 'uniq_cp003_empresa_fcontador', ['FCONTADOR']],
        'cp004' => ['armazem_cp004', 'uniq_cp004_qtcpcontador', 'uniq_cp004_empresa_qtcpcontador', ['QTCPCONTADOR']],
        'est004' => ['armazem_est004', 'uniq_est004_codproduto', 'uniq_est004_empresa_codproduto', ['CODPRODUTO']],
        'est005' => ['armazem_est005', 'uniq_est005_compracontador', 'uniq_est005_empresa_compracontador', ['COMPRACONTADOR']],
        'est006' => ['armazem_est006', 'uniq_est006_item_compra', 'uniq_est006_empresa_item_compra', ['ITEMCOMPRACONTADOR', 'COMPRACONTA']],
        'est007' => ['armazem_est007', 'VENDACONTADOR', 'uniq_est007_empresa_vendacontador', ['VENDACONTADOR']],
        'rep001' => ['armazem_REP001', 'uniq_rep001_funccontador', 'uniq_rep001_empresa_funccontador', ['FUNCCONTADOR']],
        'func001' => ['armazem_FUNC001', 'uniq_func001_valecontador', 'uniq_func001_empresa_valecontador', ['VALECONTADOR']],
    ];

    if ($tabela !== null) {
        if (isset($configs[$tabela])) {
            garantirIndiceUnicoPorEmpresa($pdo, ...$configs[$tabela]);
            if ($tabela === 'func001') {
                removerIndiceSeExistir($pdo, 'armazem_FUNC001', 'uniq_func001_empresa_funccontador');
            }
        }
        return;
    }

    foreach ($configs as $tabelaConfig => $config) {
        garantirIndiceUnicoPorEmpresa($pdo, ...$config);
        if ($tabelaConfig === 'func001') {
            removerIndiceSeExistir($pdo, 'armazem_FUNC001', 'uniq_func001_empresa_funccontador');
        }
    }
}

function normalizarNomeColunaFirebird(string $coluna): string
{
    $coluna = strtoupper(trim($coluna));
    $coluna = preg_replace('/[^A-Z0-9_]/', '_', $coluna);
    return substr($coluna, 0, 64);
}

function inferirTipoColunaFirebird(string $coluna, array $valores): string
{
    $coluna = strtoupper($coluna);

    if ($coluna === 'EMPRESA') {
        return 'INT NULL';
    }

    if ($coluna === 'REGSTAMP' || preg_match('/^(DT|DATA)/', $coluna) || strpos($coluna, 'DATA') !== false) {
        return 'DATETIME NULL';
    }

    $temValor = false;
    $todosInteiros = true;
    $todosNumericos = true;
    $maiorTexto = 0;

    foreach ($valores as $valor) {
        if ($valor === null || $valor === '') {
            continue;
        }

        $temValor = true;
        $texto = trim((string)$valor);
        $maiorTexto = max($maiorTexto, strlen($texto));

        if (!preg_match('/^-?\d+$/', $texto)) {
            $todosInteiros = false;
        }

        if (!is_numeric($texto)) {
            $todosNumericos = false;
        }
    }

    if ($temValor && $todosInteiros) {
        return 'BIGINT NULL';
    }

    if ($temValor && $todosNumericos) {
        return 'DECIMAL(18,4) NULL';
    }

    return 'TEXT NULL';
}

function garantirTabelaFirebirdEspelho(PDO $pdo, string $nomeTabela, array $dados, array $chavesObrigatorias): void
{
    $colunasPayload = [];
    foreach ($dados as $registro) {
        if (!is_array($registro)) {
            continue;
        }

        foreach (array_keys($registro) as $coluna) {
            $colunaNormalizada = normalizarNomeColunaFirebird((string)$coluna);
            if ($colunaNormalizada !== '') {
                $colunasPayload[$colunaNormalizada] = true;
            }
        }
    }

    $colunasPayload['EMPRESA'] = true;
    $colunasPayload['REGSTAMP'] = true;
    foreach ($chavesObrigatorias as $chave) {
        $colunasPayload[normalizarNomeColunaFirebird($chave)] = true;
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `$nomeTabela` (
            EMPRESA INT NULL,
            REGSTAMP DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $stmtColunas = $pdo->prepare("
        SELECT COLUMN_NAME
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
    ");
    $stmtColunas->execute([$nomeTabela]);
    $existentes = array_fill_keys($stmtColunas->fetchAll(PDO::FETCH_COLUMN), true);

    $stmtTipos = $pdo->prepare("
        SELECT COLUMN_NAME, DATA_TYPE
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
    ");
    $stmtTipos->execute([$nomeTabela]);
    foreach ($stmtTipos->fetchAll(PDO::FETCH_ASSOC) as $colunaInfo) {
        $colunaAtual = $colunaInfo['COLUMN_NAME'];
        $tipoAtual = strtolower((string)$colunaInfo['DATA_TYPE']);

        if (
            $tipoAtual === 'varchar'
            && !in_array($colunaAtual, $chavesObrigatorias, true)
            && $colunaAtual !== 'EMPRESA'
            && $colunaAtual !== 'REGSTAMP'
        ) {
            $pdo->exec("ALTER TABLE `$nomeTabela` MODIFY `$colunaAtual` TEXT NULL");
        }
    }

    foreach (array_keys($colunasPayload) as $coluna) {
        if (isset($existentes[$coluna])) {
            continue;
        }

        $valores = [];
        foreach ($dados as $registro) {
            if (is_array($registro) && array_key_exists($coluna, $registro)) {
                $valores[] = $registro[$coluna];
            }
        }

        $tipo = in_array($coluna, $chavesObrigatorias, true) ? 'VARCHAR(100) NULL' : inferirTipoColunaFirebird($coluna, $valores);
        $pdo->exec("ALTER TABLE `$nomeTabela` ADD `$coluna` $tipo");
    }
}

function garantirTabelaBnc002(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS armazem_bnc002 (
            EMPRESA INT NOT NULL,
            CBCONTADOR INT NOT NULL,
            BCACONTADOR INT NULL,
            NUMERO VARCHAR(50) NULL,
            TITULAR VARCHAR(255) NULL,
            SALDO DECIMAL(15,4) NULL,
            DESCABREV VARCHAR(100) NULL,
            RELATORIO VARCHAR(10) NULL,
            CONTAREL INT NULL,
            SELECAO VARCHAR(10) NULL,
            MOSTRARESUMO VARCHAR(10) NULL,
            REGSTAMP DATETIME NULL,
            CONTABLOQUEADA VARCHAR(10) NULL,
            CLASSIFICACAO VARCHAR(50) NULL,
            NCONTA_INTERNO VARCHAR(100) NULL,
            SENHA_CONTA VARCHAR(255) NULL,
            REGIMPORT VARCHAR(10) NULL,
            REGDISAB VARCHAR(10) NULL,
            DTCAIXA DATETIME NULL,
            GRUPOBNC INT NULL,
            SUBGRUPOBNC INT NULL,
            INDICEBNC INT NULL,
            CONTACONTABIL VARCHAR(255) NULL,
            IGNORARBLOQUEIOAUTOM VARCHAR(10) NULL,
            BLOQLANCAMENTOS VARCHAR(10) NULL,
            TIPOMOV VARCHAR(10) NULL,
            NAOPARTCAMPCONCESS VARCHAR(10) NULL,
            IGNORARVERIFCAIXAZERADO VARCHAR(10) NULL,
            NAOBAIXARVIAARQBANCO VARCHAR(10) NULL,
            IGNORARNOFLUXOCAIXA VARCHAR(10) NULL,
            LIMITECREDITO DECIMAL(15,4) NULL,
            CONTACTBREDUZIDA VARCHAR(255) NULL,
            CONSIDERARSALDOINICIAL VARCHAR(10) NULL,
            CNPJ VARCHAR(30) NULL,
            USERALT INT NULL,
            USERLANC INT NULL,
            DTALT DATETIME NULL,
            DTLANC DATETIME NULL,
            excluido_firebird CHAR(1) NOT NULL DEFAULT 'N',
            data_exclusao_firebird DATETIME NULL,
            motivo_sync VARCHAR(100) NULL,
            ultima_presenca_firebird DATETIME NULL,
            PRIMARY KEY (EMPRESA, CBCONTADOR),
            INDEX idx_bnc002_titular (EMPRESA, TITULAR),
            INDEX idx_bnc002_excluido (excluido_firebird, CBCONTADOR)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

function processarAtivosFirebird(PDO $pdo, array $dados, array $config): void
{
    $nomeTabela = $config['tabela_mysql'];
    $protegerEstorno = $nomeTabela==='armazem_cr003' && function_exists('quitacaoIgnorarAnterior')
        ? " AND NOT (m.EMPRESA=1 AND EXISTS (SELECT 1 FROM armazem_quitacao_eventos e
              WHERE e.tipo='ESTORNO_RETORNO' AND m.OBSBAIXA=CONCAT('SDQ:',e.quitacao_id)))" : '';
    $colunasChave = normalizarColunasChave($config['colunas_chave'] ?? $config['coluna_chave']);
    $tabelaFirebird = $config['nome_firebird'];

    $registros = $dados['registros'] ?? $dados['ativos'] ?? $dados;
    $syncId = $_GET['sync_id'] ?? ($dados['sync_id'] ?? null);
    $iniciar = ($_GET['iniciar'] ?? '') === '1';
    $finalizar = ($_GET['finalizar'] ?? '') === '1';
    $filtroSql = defined('J7_ESCOPO') ? J7_ESCOPO : '';
    $filtroParams = [];
    $empresaSync = isset($_GET['empresa']) ? (int)$_GET['empresa'] : null;
    $filtroExclusaoSql = $config['filtro_exclusao_sql'] ?? '';
    if (defined('J7_AUSENCIA')) $filtroExclusaoSql .= J7_AUSENCIA;

    if (!empty($config['coluna_data'])) {
        $inicio = $_GET['inicio'] ?? ($dados['inicio'] ?? null);
        $fim = $_GET['fim'] ?? ($dados['fim'] ?? null);

        if (!$inicio || !$fim) {
            echo json_encode([
                "erro" => "Informe inicio e fim para verificar ativos de $tabelaFirebird."
            ]);
            exit;
        }

        $colunaData = $config['coluna_data'];
        $filtroSql = " AND m.`$colunaData` BETWEEN ? AND ?";
        $filtroParams = [$inicio, $fim];
    }

    if (!empty($config['exige_empresa']) && (!$empresaSync || $empresaSync <= 0)) {
        echo json_encode([
            "erro" => "Informe empresa para verificar ativos de $tabelaFirebird."
        ]);
        exit;
    }

    if ($empresaSync !== null && $empresaSync > 0) {
        $filtroSql .= " AND m.`EMPRESA` = ?";
        $filtroParams[] = $empresaSync;
    }

    if (!is_array($registros)) {
        if ($syncId) {
            garantirTabelaSnapshotAtivos($pdo);
            limparSnapshotAtivos($pdo, $syncId, $nomeTabela);
        }
        echo json_encode(["erro" => "Lista de ativos invalida."]);
        exit;
    }

    $ids = [];
    foreach ($registros as $item) {
        $id = montarChaveAtivo($item, $colunasChave);
        if ($id !== null) {
            $ids[$id] = true;
        }
    }

    if (!$syncId && ($_GET['confirmar_snapshot'] ?? '') !== '1') {
        echo json_encode([
            "erro" => "Envio de ativos exige sync_id e finalizacao. Para envio unico completo, informe confirmar_snapshot=1."
        ]);
        exit;
    }

    if (defined('J7_ESCOPO') && count($ids) !== count($registros)) {
        negarJanela7(422);
    }
    if (empty($ids) && !$finalizar && ($_GET['confirmar_vazio'] ?? '') !== '1') {
        if ($syncId) {
            garantirTabelaSnapshotAtivos($pdo);
            limparSnapshotAtivos($pdo, $syncId, $nomeTabela);
        }
        echo json_encode([
            "erro" => "Lista de ativos vazia. Para marcar todos como excluidos, envie confirmar_vazio=1."
        ]);
        exit;
    }

    garantirControleExclusaoTabela($pdo, $nomeTabela, $colunasChave);

    if ($syncId) {
        garantirTabelaSnapshotAtivos($pdo);

        if ($iniciar) {
            limparSnapshotAtivos($pdo, $syncId, $nomeTabela);
            $stmtLimparAntigos = $pdo->prepare("DELETE FROM sync_firebird_ativos_temp WHERE tabela = ? AND criado_em < DATE_SUB(NOW(), INTERVAL 1 DAY) LIMIT 5000");
            $stmtLimparAntigos->execute([$nomeTabela]);
        }

        if (!empty($ids)) {
            try {
                inserirSnapshotAtivosEmLotes($pdo, $syncId, $nomeTabela, array_keys($ids));
            } catch (Throwable $e) {
                try {
                    limparSnapshotAtivos($pdo, $syncId, $nomeTabela);
                } catch (Throwable $cleanupError) {
                    error_log('Falha ao limpar snapshot de ativos: ' . $cleanupError->getMessage());
                }
                throw $e;
            }
        }

        if (!$finalizar) {
            echo json_encode([
                "status" => "ok",
                "tabela" => $nomeTabela,
                "sync_id" => $syncId,
                "recebidos" => count($ids),
                "finalizado" => false
            ]);
            exit;
        }

        $exprChave = montarExpressaoChaveSql('m', $colunasChave);
        $stmtContar = $pdo->prepare("SELECT COUNT(*) FROM sync_firebird_ativos_temp WHERE sync_id = ? AND tabela = ?");
        $stmtContar->execute([$syncId, $nomeTabela]);
        $totalSnapshot = (int)$stmtContar->fetchColumn();

        $pdo->beginTransaction();
        try {
            $stmtReativar = $pdo->prepare("
                UPDATE `$nomeTabela` m
                INNER JOIN sync_firebird_ativos_temp t
                    ON t.sync_id = ?
                   AND t.tabela = ?
                   AND $exprChave = t.chave_sync
                SET m.excluido_firebird = 'N',
                    m.data_exclusao_firebird = NULL,
                    m.motivo_sync = NULL,
                    m.ultima_presenca_firebird = NOW()
                WHERE 1=1 $filtroSql $protegerEstorno
            ");
            $stmtReativar->execute(array_merge([$syncId, $nomeTabela], $filtroParams));
            $reativados = $stmtReativar->rowCount();

            $stmtExcluir = $pdo->prepare("
                UPDATE `$nomeTabela` m
                LEFT JOIN sync_firebird_ativos_temp t
                    ON t.sync_id = ?
                   AND t.tabela = ?
                   AND $exprChave = t.chave_sync
                SET m.excluido_firebird = 'S',
                    m.data_exclusao_firebird = NOW(),
                    m.motivo_sync = ?
                WHERE t.chave_sync IS NULL
                  AND COALESCE(m.excluido_firebird, 'N') <> 'S'
                  $filtroSql
                  $filtroExclusaoSql
            ");
            $stmtExcluir->execute(array_merge([$syncId, $nomeTabela, "Nao encontrado na foto $tabelaFirebird do Firebird"], $filtroParams));
            $marcadosExcluidos = $stmtExcluir->rowCount();

            limparSnapshotAtivos($pdo, $syncId, $nomeTabela);

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            try {
                limparSnapshotAtivos($pdo, $syncId, $nomeTabela);
            } catch (Throwable $cleanupError) {
                error_log('Falha ao limpar snapshot de ativos: ' . $cleanupError->getMessage());
            }
            throw $e;
        }

        echo json_encode([
            "status" => "ok",
            "tabela" => $nomeTabela,
            "chave" => $colunasChave,
            "sync_id" => $syncId,
            "processados" => $totalSnapshot,
            "reativados" => $reativados,
            "marcados_excluidos" => $marcadosExcluidos,
            "finalizado" => true
        ]);
        exit;
    }

    $joinAtivos = montarExpressaoChaveSql('m', $colunasChave) . ' = t.id';
    $tipoId = 'VARCHAR(100)';
    if ($nomeTabela === 'armazem_cr003') {
        $tipoId = 'INT';
        $joinAtivos = 'm.QTCRCONTADOR = t.id';
    }
    if (defined('J7_ESCOPO')) {
        // Preserva tipos, collation e zeros a esquerda, sem CAST nas chaves do espelho.
        $campos = implode(',', $colunasChave);
        $igualdades = [];
        foreach ($colunasChave as $campo) $igualdades[] = "m.$campo = t.$campo";
        $joinAtivos = implode(' AND ', $igualdades);
        $pdo->exec("CREATE TEMPORARY TABLE tmp_firebird_ativos_sync (PRIMARY KEY ($campos))
            ENGINE=InnoDB AS SELECT $campos, 1 AS id FROM `$nomeTabela` WHERE 1=0");
        $tupla = '(' . implode(',', array_fill(0, count($colunasChave) + 1, '?')) . ')';
        foreach (array_chunk($registros, 250) as $bloco) {
            $valores = [];
            foreach ($bloco as $linha) {
                foreach ($colunasChave as $campo) $valores[] = $linha[$campo];
                $valores[] = 1;
            }
            $sql = "INSERT INTO tmp_firebird_ativos_sync ($campos,id) VALUES " .
                implode(',', array_fill(0, count($bloco), $tupla));
            $pdo->prepare($sql)->execute($valores);
        }
        if ((int)$pdo->query("SELECT COUNT(*) FROM tmp_firebird_ativos_sync")->fetchColumn() !== count($ids)) {
            negarJanela7(409);
        }
    }
    $pdo->beginTransaction();

    try {
        if (!defined('J7_ESCOPO')) $pdo->exec("
            CREATE TEMPORARY TABLE tmp_firebird_ativos_sync (
                id $tipoId NOT NULL PRIMARY KEY
            ) ENGINE=InnoDB
        ");

        if (!defined('J7_ESCOPO') && !empty($ids)) {
            $stmtTmp = $pdo->prepare("INSERT IGNORE INTO tmp_firebird_ativos_sync (id) VALUES (?)");
            foreach (array_keys($ids) as $id) {
                $stmtTmp->execute([$id]);
            }
        }

        $stmtReativar = $pdo->prepare("
            UPDATE `$nomeTabela` m
            INNER JOIN tmp_firebird_ativos_sync t
                ON $joinAtivos
            SET m.excluido_firebird = 'N',
                m.data_exclusao_firebird = NULL,
                m.motivo_sync = NULL,
                m.ultima_presenca_firebird = NOW()
            WHERE 1=1 $filtroSql $protegerEstorno
        ");
        $stmtReativar->execute($filtroParams);
        $reativados = $stmtReativar->rowCount();

        $stmtExcluir = $pdo->prepare("
            UPDATE `$nomeTabela` m
            LEFT JOIN tmp_firebird_ativos_sync t
                ON $joinAtivos
            SET m.excluido_firebird = 'S',
                m.data_exclusao_firebird = NOW(),
                m.motivo_sync = ?
            WHERE t.id IS NULL
              AND COALESCE(m.excluido_firebird, 'N') <> 'S'
              $filtroSql
              $filtroExclusaoSql
        ");
        $stmtExcluir->execute(array_merge(["Nao encontrado na foto $tabelaFirebird do Firebird"], $filtroParams));
        $marcadosExcluidos = $stmtExcluir->rowCount();

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    echo json_encode([
        "status" => "ok",
        "tabela" => $nomeTabela,
        "chave" => $colunasChave,
        "processados" => count($ids),
        "reativados" => $reativados,
        "marcados_excluidos" => $marcadosExcluidos
    ]);
    exit;
}

function processarTabelaFirebirdGenerica(PDO $pdo, array $dados, string $nomeTabela, array $chavesObrigatorias, array $colunasIgnoradas = []): void
{
    $colunasIgnoradas = array_merge($colunasIgnoradas, [
        'excluido_firebird',
        'data_exclusao_firebird',
        'motivo_sync',
        'ultima_presenca_firebird',
        'financeiro_verificado',
        'financeiro_verificado_por',
        'financeiro_verificado_em',
    ]);

    $stmtColunas = $pdo->prepare("
        SELECT COLUMN_NAME, DATA_TYPE
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
        ORDER BY ORDINAL_POSITION
    ");
    $stmtColunas->execute([$nomeTabela]);

    $colunas = [];
    $tiposColunas = [];
    foreach ($stmtColunas->fetchAll(PDO::FETCH_ASSOC) as $colunaInfo) {
        $coluna = $colunaInfo['COLUMN_NAME'];
        if (in_array($coluna, $colunasIgnoradas, true)) {
            continue;
        }

        $colunas[] = $coluna;
        $tiposColunas[$coluna] = strtolower((string)$colunaInfo['DATA_TYPE']);
    }

    if (empty($colunas)) {
        echo json_encode(["erro" => "Tabela sem colunas mapeadas: $nomeTabela"]);
        exit;
    }

    $colunasSql = implode(', ', array_map(function ($coluna) {
        return "`$coluna`";
    }, $colunas));

    $valoresSql = implode(', ', array_map(function ($coluna) {
        return ":$coluna";
    }, $colunas));

    $atualizacoes = [];
    foreach ($colunas as $coluna) {
        if (in_array($coluna, $chavesObrigatorias, true)) {
            continue;
        }
        $atualizacoes[] = "`$coluna` = VALUES(`$coluna`)";
    }

    if ($nomeTabela === 'armazem_cr003') {
        $atualizacoes[] = "excluido_firebird='N', data_exclusao_firebird=NULL, motivo_sync=NULL, ultima_presenca_firebird=NOW()";
        $colunasSql .= ', ultima_presenca_firebird';
        $valoresSql .= ', NOW()';
    }

    $sql = "
        INSERT INTO `$nomeTabela` ($colunasSql)
        VALUES ($valoresSql)
        ON DUPLICATE KEY UPDATE
            " . implode(",\n            ", $atualizacoes) . "
    ";

    $stmt = $pdo->prepare($sql);
    $processadosLocal = 0;

    $pdo->beginTransaction();

    try {
        foreach ($dados as $d) {
            $temChaves = true;
            foreach ($chavesObrigatorias as $chave) {
                if (!isset($d[$chave]) || $d[$chave] === '') {
                    $temChaves = false;
                    break;
                }
            }

            if (!$temChaves) {
                continue;
            }
            if ($nomeTabela==='armazem_cr003' && function_exists('quitacaoIgnorarAnterior')
                && quitacaoIgnorarAnterior($pdo,'cr003',$d)) {
                $processadosLocal++;
                continue;
            }

            $params = [];
            foreach ($colunas as $coluna) {
                $valor = $d[$coluna] ?? null;

                if (in_array($tiposColunas[$coluna] ?? '', ['date', 'datetime', 'timestamp', 'time'], true)) {
                    $valorTexto = trim((string)$valor);
                    if ($valor === null || $valorTexto === '' || !preg_match('/^\d{4}-\d{2}-\d{2}/', $valorTexto)) {
                        $valor = null;
                    }
                }

                if (in_array($tiposColunas[$coluna] ?? '', ['decimal', 'double', 'float'], true)) {
                    $valorTexto = trim((string)$valor);
                    if ($valor === null || $valorTexto === '' || !is_numeric($valorTexto)) {
                        $valor = null;
                    }
                }

                if (in_array($tiposColunas[$coluna] ?? '', ['int', 'bigint', 'smallint', 'mediumint', 'tinyint'], true)) {
                    $valorTexto = trim((string)$valor);
                    if ($valor === null || $valorTexto === '' || !preg_match('/^-?\d+$/', $valorTexto)) {
                        $valor = null;
                    }
                }

                $params[":$coluna"] = $valor;
            }

            $stmt->execute($params);
            $processadosLocal++;
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    echo json_encode([
        "status" => "ok",
        "processados" => $processadosLocal
    ]);
    exit;
}

$configAtivosFirebird = [
    'cr003_ativos' => [
        'tabela_mysql'=>'armazem_cr003', 'coluna_chave'=>'QTCRCONTADOR',
        'nome_firebird'=>'CR003', 'exige_empresa'=>true, 'coluna_data'=>'DTREC',
    ],
    'bnc002_ativos' => [
        'tabela_mysql' => 'armazem_bnc002',
        'coluna_chave' => 'CBCONTADOR',
        'nome_firebird' => 'BNC002',
        'exige_empresa' => true,
    ],
    'bnc005_ativos' => [
        'tabela_mysql' => 'armazem_bnc005',
        'colunas_chave' => ['EMPRESA', 'ESCONTADOR'],
        'nome_firebird' => 'BNC005',
        'exige_empresa' => true,
    ],
    'cp001_ativos' => [
        'tabela_mysql' => 'armazem_cp001',
        'coluna_chave' => 'CPCONTADOR',
        'nome_firebird' => 'CP001',
        'exige_empresa' => true,
        'filtro_exclusao_sql' => " AND (m.`STATUS` IS NULL OR m.`STATUS` <> 'QT')",
    ],
    'cp003_ativos' => [
        'tabela_mysql' => 'armazem_cp003',
        'coluna_chave' => 'FCONTADOR',
        'nome_firebird' => 'CP003',
        'exige_empresa' => true,
    ],
    'cp004_ativos' => [
        'tabela_mysql' => 'armazem_cp004',
        'coluna_chave' => 'QTCPCONTADOR',
        'nome_firebird' => 'CP004',
        'exige_empresa' => true,
    ],
    'est004_ativos' => ['tabela_mysql' => 'armazem_est004', 'coluna_chave' => 'CODPRODUTO', 'nome_firebird' => 'EST004'],
    'est005_ativos' => ['tabela_mysql' => 'armazem_est005', 'coluna_chave' => 'COMPRACONTADOR', 'nome_firebird' => 'EST005'],
    'est006_ativos' => ['tabela_mysql' => 'armazem_est006', 'colunas_chave' => ['ITEMCOMPRACONTADOR', 'COMPRACONTA'], 'nome_firebird' => 'EST006'],
    'est008_ativos' => ['tabela_mysql' => 'armazem_est008', 'colunas_chave' => ['EMPRESA', 'ITEMVENDACONTADOR', 'VENDACONTA', 'PRODUTO'], 'nome_firebird' => 'EST008', 'exige_empresa' => true],
    'cr002_ativos' => ['tabela_mysql' => 'armazem_cr002', 'coluna_chave' => 'CLICONTADOR', 'nome_firebird' => 'CR002'],
    'zconfig005_ativos' => ['tabela_mysql' => 'armazem_zconfig005', 'coluna_chave' => 'CODUSER', 'nome_firebird' => 'ZCONFIG005'],
    'est007_ativos' => ['tabela_mysql' => 'armazem_est007', 'coluna_chave' => 'VENDACONTADOR', 'nome_firebird' => 'EST007', 'coluna_data' => 'DTEMISSAO'],
];

if (defined('J7_ESCOPO')) {
    unset($configAtivosFirebird['est007_ativos']['coluna_data']);
    unset($configAtivosFirebird['cr003_ativos']['coluna_data']);
    $configAtivosFirebird['cr001_ativos'] = ['tabela_mysql'=>'armazem_cr001', 'coluna_chave'=>'CRCONTADOR', 'nome_firebird'=>'CR001'];
    if (!isset($configAtivosFirebird[$tabela])) negarJanela7(422);
}
if (isset($configAtivosFirebird[$tabela])) {
    if ($tabela === 'bnc002_ativos') {
        garantirTabelaBnc002($pdo_master);
    }

    if ($tabela === 'est008_ativos') {
        processarAtivosEst008($pdo_master, $dados);
    }

    processarAtivosFirebird($pdo_master, $dados, $configAtivosFirebird[$tabela]);
}

$configTabelasGenericas = [
    'cr003' => ['tabela_mysql'=>'armazem_cr003', 'chaves'=>['EMPRESA','QTCRCONTADOR']],
    'bnc002' => ['tabela_mysql' => 'armazem_bnc002', 'chaves' => ['CBCONTADOR']],
    'bnc005' => ['tabela_mysql' => 'armazem_bnc005', 'chaves' => ['ESCONTADOR']],
    'cp001' => ['tabela_mysql' => 'armazem_cp001', 'chaves' => ['CPCONTADOR']],
    'cp003' => ['tabela_mysql' => 'armazem_cp003', 'chaves' => ['FCONTADOR']],
    'cp004' => ['tabela_mysql' => 'armazem_cp004', 'chaves' => ['QTCPCONTADOR']],
    'est005' => ['tabela_mysql' => 'armazem_est005', 'chaves' => ['COMPRACONTADOR']],
    'est006' => ['tabela_mysql' => 'armazem_est006', 'chaves' => ['ITEMCOMPRACONTADOR', 'COMPRACONTA']],
    'rep001' => ['tabela_mysql' => 'armazem_REP001', 'chaves' => ['FUNCCONTADOR'], 'espelho' => true],
    'func001' => ['tabela_mysql' => 'armazem_FUNC001', 'chaves' => ['VALECONTADOR'], 'espelho' => true],
];

if (isset($configTabelasGenericas[$tabela])) {
    if ($tabela === 'bnc002') {
        garantirTabelaBnc002($pdo_master);
    }

    if ($tabela === 'est006') {
        garantirChaveEst006($pdo_master);
    }

    if (!empty($configTabelasGenericas[$tabela]['espelho'])) {
        garantirTabelaFirebirdEspelho(
            $pdo_master,
            $configTabelasGenericas[$tabela]['tabela_mysql'],
            $dados,
            $configTabelasGenericas[$tabela]['chaves']
        );
    }

    garantirChavesMultiEmpresaFirebird($pdo_master, $tabela);

    processarTabelaFirebirdGenerica(
        $pdo_master,
        $dados,
        $configTabelasGenericas[$tabela]['tabela_mysql'],
        $configTabelasGenericas[$tabela]['chaves']
    );
}

/* =====================================================
   BNC001
===================================================== */
if ($tabela === 'bnc001') {

    $protegerBnc=false;
    if (function_exists('quitacaoIgnorarAnterior')) {
        $protegerBnc=getenv('SD_QUIT_AMBIENTE')==='homologacao';
        foreach ($dados as $movimento) {
            if (preg_match('/^SD[QT]:[1-9][0-9]*$/D',trim((string)($movimento['HISTMOV'] ?? '')))) {
                $protegerBnc=true;
                break;
            }
        }
    }
    if ($protegerBnc) $pdo_master->beginTransaction();

    $sql = "
        INSERT INTO armazem_bnc001 (
            EMPRESA, MOVCONTADOR, DTMOV, NUMDOC, TIPOMOV, PAGTOEM,
            CBCONTADOR, TIPOES, CLICONTADOR, FCONTADOR, HISTMOV,
            VALORMOV, TIPODOCORIGEM, NUMDOCORIGEM, CLASSIFICACAO,
            NUMCONTROLE, REGSTAMP, USERBNCLANC, NUMPARC,
            CONTRAPARTIDA, ORIGEMCPART, USERBNCALT,
            DTALT, DTLANC, DTPROCESSADO, CMCONTADOR, CNPJADM
        ) VALUES (
            :EMPRESA, :MOVCONTADOR, :DTMOV, :NUMDOC, :TIPOMOV, :PAGTOEM,
            :CBCONTADOR, :TIPOES, :CLICONTADOR, :FCONTADOR, :HISTMOV,
            :VALORMOV, :TIPODOCORIGEM, :NUMDOCORIGEM, :CLASSIFICACAO,
            :NUMCONTROLE, :REGSTAMP, :USERBNCLANC, :NUMPARC,
            :CONTRAPARTIDA, :ORIGEMCPART, :USERBNCALT,
            :DTALT, :DTLANC, :DTPROCESSADO, :CMCONTADOR, :CNPJADM
        )
        ON DUPLICATE KEY UPDATE
            DTMOV = VALUES(DTMOV),
            NUMDOC = VALUES(NUMDOC),
            TIPOMOV = VALUES(TIPOMOV),
            PAGTOEM = VALUES(PAGTOEM),
            CBCONTADOR = VALUES(CBCONTADOR),
            TIPOES = VALUES(TIPOES),
            CLICONTADOR = VALUES(CLICONTADOR),
            FCONTADOR = VALUES(FCONTADOR),
            HISTMOV = VALUES(HISTMOV),
            VALORMOV = VALUES(VALORMOV),
            TIPODOCORIGEM = VALUES(TIPODOCORIGEM),
            NUMDOCORIGEM = VALUES(NUMDOCORIGEM),
            CLASSIFICACAO = VALUES(CLASSIFICACAO),
            NUMCONTROLE = VALUES(NUMCONTROLE),
            REGSTAMP = VALUES(REGSTAMP),
            USERBNCLANC = VALUES(USERBNCLANC),
            NUMPARC = VALUES(NUMPARC),
            CONTRAPARTIDA = VALUES(CONTRAPARTIDA),
            ORIGEMCPART = VALUES(ORIGEMCPART),
            USERBNCALT = VALUES(USERBNCALT),
            DTALT = VALUES(DTALT),
            DTLANC = VALUES(DTLANC),
            DTPROCESSADO = VALUES(DTPROCESSADO),
            CMCONTADOR = VALUES(CMCONTADOR),
            CNPJADM = VALUES(CNPJADM)
    ";

    $stmt = $pdo_master->prepare($sql);

    foreach ($dados as $d) {

        if (empty($d['EMPRESA']) || empty($d['MOVCONTADOR'])) {
            continue;
        }
        if ($protegerBnc && quitacaoIgnorarAnterior($pdo_master,'bnc001',$d)) {
            $processados++;
            continue;
        }

        $stmt->execute([
            ':EMPRESA' => $d['EMPRESA'] ?? null,
            ':MOVCONTADOR' => $d['MOVCONTADOR'] ?? null,
            ':DTMOV' => $d['DTMOV'] ?? null,
            ':NUMDOC' => $d['NUMDOC'] ?? null,
            ':TIPOMOV' => $d['TIPOMOV'] ?? null,
            ':PAGTOEM' => $d['PAGTOEM'] ?? null,
            ':CBCONTADOR' => $d['CBCONTADOR'] ?? null,
            ':TIPOES' => $d['TIPOES'] ?? null,
            ':CLICONTADOR' => $d['CLICONTADOR'] ?? null,
            ':FCONTADOR' => $d['FCONTADOR'] ?? null,
            ':HISTMOV' => $d['HISTMOV'] ?? null,
            ':VALORMOV' => $d['VALORMOV'] ?? null,
            ':TIPODOCORIGEM' => $d['TIPODOCORIGEM'] ?? null,
            ':NUMDOCORIGEM' => $d['NUMDOCORIGEM'] ?? null,
            ':CLASSIFICACAO' => $d['CLASSIFICACAO'] ?? null,
            ':NUMCONTROLE' => $d['NUMCONTROLE'] ?? null,
            ':REGSTAMP' => $d['REGSTAMP'] ?? null,
            ':USERBNCLANC' => $d['USERBNCLANC'] ?? null,
            ':NUMPARC' => $d['NUMPARC'] ?? null,
            ':CONTRAPARTIDA' => $d['CONTRAPARTIDA'] ?? null,
            ':ORIGEMCPART' => $d['ORIGEMCPART'] ?? null,
            ':USERBNCALT' => $d['USERBNCALT'] ?? null,
            ':DTALT' => $d['DTALT'] ?? null,
            ':DTLANC' => $d['DTLANC'] ?? null,
            ':DTPROCESSADO' => $d['DTPROCESSADO'] ?? null,
            ':CMCONTADOR' => $d['CMCONTADOR'] ?? null,
            ':CNPJADM' => $d['CNPJADM'] ?? null
        ]);

        $processados++;
    }
    if ($protegerBnc) $pdo_master->commit();
}

/* =====================================================
   CR001
===================================================== */
elseif ($tabela === 'cr001') {

    garantirControleExclusaoCR001($pdo_master);

    // As tres cargas enviam SELECT *. Nunca usar nomes do JSON como SQL.
    $baseCr = [
        'EMPRESA', 'CRCONTADOR', 'DTVENDA', 'NUMPARCELA', 'NOTAFISCAL',
        'TITULO', 'VALORVENDA', 'CLICONTADOR', 'CMCONTADOR', 'OBSERVACAO',
        'NUMCH', 'DTEMISSAO', 'VLRPARCELA', 'PARCELA', 'DTVENC',
        'VLRRESTANTE', 'VLRPAGO', 'DTPAGTO', 'STATUS', 'TIPODOCORIGEM',
        'NUMDOCORIGEM', 'TIPOCR', 'REGSTAMP', 'USERLANC', 'TIPOES',
        'DTLANC', 'CHAVEINTEGRACAO',
    ];
    $adicionais = [
        'CONTROLE', 'DESCONTO', 'SELECAO', 'NUMCONTA', 'NOMEBANCO',
        'TURNOCX', 'OBSBAIXA', 'ROMANEIO', 'IMPRIMIRNF', 'BOLETOIMP',
        'CRCUSTODIADO', 'CRDESCONTADO', 'CRCARTORIO', 'CRPROTESTO', 'CRDEVOLVIDO',
        'CRSEMFUNDO', 'VLRCUSTODIA', 'DTCUSTODIA', 'PJUROSDESC', 'VJUROSDESC',
        'VALORDESC', 'DTDESCONTO', 'OBSCHEQUE', 'CLASSIFICACAO', 'NUMEROBANCO',
        'TEMPVALOR', 'GERACOMISSAO', 'CAIXAANTECIPADO', 'CHEQPROPRIO', 'DTBOLETOIMP',
        'MANIFESTO', 'TIPOFATORIGEM', 'NUMFATORIGEM', 'NUMFAT', 'NUMFATLIG',
        'TIPORECEBFAT', 'TIPORECEBLIG', 'REGIMPORT', 'REGDISAB', 'NUMPEDIDO',
        'CPFCHEQUE', 'BANCODESCONTO', 'OBSBANCO', 'CHEQENV', 'DATAENV',
        'TITULORECEBIVEL', 'USERALT', 'VENDEDOR', 'DIASDESCONTO', 'DTALT',
        'IDENTIFICACAO', 'CONTROLEAP', 'VALORAP', 'GERADOAP', 'USERDESCONTO',
        'AGENCIA', 'GERADOCHDV', 'NUMGERADOCHDV', 'VLRDESPCARTORIO', 'VLROUTRASDESP',
        'GRUPOCONTA', 'COTACONTA', 'REAJUSTAR', 'MARCACONTADOR', 'MODELOCONTADOR',
        'PARCAVULSA', 'MOTOAPREENDIDA', 'RETIRADODESCDUPLICATA', 'DTRETIRADODESCDUPLICATA', 'COTACONTA2',
        'OBSCARTACOBRANCA', 'CRREJEITADO', 'ARQUIVADOCONCESS', 'PONTOVENDACONCESS', 'TIPOCLIENTECONCESS',
        'NUMEROCARNE', 'CARNEIMP', 'DTCARNEIMP', 'VINCULADO', 'PREVISAO',
        'REGEXPORT', 'BANCOCUSTODIA', 'ENVIODEBITOAUT', 'COMISSAOCR', 'CRPROTESTAVEL',
        'CRREEMBOLSADO', 'AGENCIADEBITOAUT', 'CONTADEBITOAUT', 'BANCODEBITOAUT', 'IDENTIFICADORDEBITOAUT',
        'DTVENCAP', 'CHCANCELADO', 'CHREAPRESENTADO', 'NUMAUTORIZACAO', 'USERIMPBOLETO',
        'USERIMPCARNE', 'NUMDEPOSITO', 'RENEGOCIADA', 'CODIGOCEDENTE', 'NUMSEQREMESSA',
        'TIPOPARCELA', 'DIAPARCELAS', 'TIPOPARCELACONCESS', 'SPC', 'DTSPC',
        'SERASA', 'DTSERASA', 'CODMOVRETBOLBANCO', 'ENVIADOREMESSA', 'MOVCONTADOR',
        'NUMCEMIG', 'LINHADIGITAVEL', 'POSCONTADOR', 'DTREMESSA', 'USERREMESSA',
        'DTCHREAPRESENTADO', 'NSU', 'BANDEIRA', 'EMAILENVIADO', 'DTENVIOEMAIL',
        'USEREMAIL', 'OBRACONTADOR', 'MOTIVOCHDEV', 'CODIGOBARRAS', 'QRCODEEMV',
        'QRCODEURL', 'QRCODETXID', 'CODBANDEIRA', 'CNPJADM', 'PARCELACONTROLE',
    ];
    $novaVersao = [
        'IDENTIFICADORBOLETOBANCO', 'WHATSAPPENVIADO', 'BOLETOVERSAO', 'DTENVIOWHATSAPP', 'VALORBYTE',
    ];
    $primeira = reset($dados);
    $ampliada = is_array($primeira) && count(array_intersect_key($primeira, array_flip($adicionais))) > 0;
    $extras = $ampliada ? $adicionais : [];
    if (is_array($primeira) && array_intersect_key($primeira, array_flip($novaVersao))) {
        $extras = array_merge($adicionais, $novaVersao);
    }
    $esperados = array_flip(array_merge($baseCr, $extras));
    foreach ($dados as $linha) {
        if (!is_array($linha) || array_diff_key($esperados, $linha)
            || empty($linha['CRCONTADOR']) || !in_array($linha['EMPRESA'], [1,4,5], true)
            || $linha['EMPRESA'] !== (int)($_GET['empresa'] ?? 0)
            || array_diff_key($linha, $esperados)) {
            http_response_code(400);
            echo json_encode(['erro'=>'Layout ou empresa CR001 invalida']);
            exit;
        }
    }
    $colunasCr = $valoresCr = $atualizarCr = '';
    foreach ($extras as $campo) {
        $colunasCr .= ", `$campo`";
        $valoresCr .= ", :$campo";
        $atualizarCr .= ", `$campo` = VALUES(`$campo`)";
    }

    $sql = "
        INSERT INTO armazem_cr001 (
            EMPRESA, CRCONTADOR, DTVENDA, NUMPARCELA, NOTAFISCAL,
            TITULO, VALORVENDA, CLICONTADOR, CMCONTADOR,
            OBSERVACAO, NUMCH, DTEMISSAO, VLRPARCELA, PARCELA,
            DTVENC, VLRRESTANTE, VLRPAGO, DTPAGTO, STATUS,
            TIPODOCORIGEM, NUMDOCORIGEM, TIPOCR,
            REGSTAMP, USERLANC, TIPOES, DTLANC, CHAVEINTEGRACAO{$colunasCr},
            excluido_firebird, data_exclusao_firebird, motivo_sync, ultima_presenca_firebird
        ) VALUES (
            :EMPRESA, :CRCONTADOR, :DTVENDA, :NUMPARCELA, :NOTAFISCAL,
            :TITULO, :VALORVENDA, :CLICONTADOR, :CMCONTADOR,
            :OBSERVACAO, :NUMCH, :DTEMISSAO, :VLRPARCELA, :PARCELA,
            :DTVENC, :VLRRESTANTE, :VLRPAGO, :DTPAGTO, :STATUS,
            :TIPODOCORIGEM, :NUMDOCORIGEM, :TIPOCR,
            :REGSTAMP, :USERLANC, :TIPOES, :DTLANC, :CHAVEINTEGRACAO{$valoresCr},
            'N', NULL, NULL, NOW()
        )
        ON DUPLICATE KEY UPDATE
            enviado_firebird = CASE
                WHEN recebimento_id IS NOT NULL
                 AND (
                        NOT (CMCONTADOR <=> VALUES(CMCONTADOR))
                     OR NOT (DTVENC <=> VALUES(DTVENC))
                 )
                THEN 'N'
                ELSE enviado_firebird
            END,
            data_envio_firebird = CASE
                WHEN recebimento_id IS NOT NULL
                 AND (
                        NOT (CMCONTADOR <=> VALUES(CMCONTADOR))
                     OR NOT (DTVENC <=> VALUES(DTVENC))
                 )
                THEN NULL
                ELSE data_envio_firebird
            END,
            tentativa_envio = CASE
                WHEN recebimento_id IS NOT NULL
                 AND (
                        NOT (CMCONTADOR <=> VALUES(CMCONTADOR))
                     OR NOT (DTVENC <=> VALUES(DTVENC))
                 )
                THEN 0
                ELSE tentativa_envio
            END,
            erro_envio = CASE
                WHEN recebimento_id IS NOT NULL
                 AND (
                        NOT (CMCONTADOR <=> VALUES(CMCONTADOR))
                     OR NOT (DTVENC <=> VALUES(DTVENC))
                 )
                THEN NULL
                ELSE erro_envio
            END,
            DTVENDA = VALUES(DTVENDA),
            NUMPARCELA = VALUES(NUMPARCELA),
            NOTAFISCAL = VALUES(NOTAFISCAL),
            TITULO = VALUES(TITULO),
            VALORVENDA = VALUES(VALORVENDA),
            CLICONTADOR = VALUES(CLICONTADOR),
            CMCONTADOR = CASE
                WHEN recebimento_id IS NOT NULL THEN CMCONTADOR
                ELSE VALUES(CMCONTADOR)
            END,
            OBSERVACAO = VALUES(OBSERVACAO),
            NUMCH = VALUES(NUMCH),
            DTEMISSAO = VALUES(DTEMISSAO),
            VLRPARCELA = VALUES(VLRPARCELA),
            PARCELA = VALUES(PARCELA),
            DTVENC = CASE
                WHEN recebimento_id IS NOT NULL THEN DTVENC
                ELSE VALUES(DTVENC)
            END,
            VLRPAGO = VALUES(VLRPAGO),
            VLRRESTANTE = VALUES(VLRRESTANTE),
            DTPAGTO = VALUES(DTPAGTO),
            STATUS = VALUES(STATUS),
            TIPODOCORIGEM = VALUES(TIPODOCORIGEM),
            NUMDOCORIGEM = VALUES(NUMDOCORIGEM),
            TIPOCR = VALUES(TIPOCR),
            REGSTAMP = VALUES(REGSTAMP),
            USERLANC = VALUES(USERLANC),
            TIPOES = VALUES(TIPOES),
            DTLANC = VALUES(DTLANC),
            CHAVEINTEGRACAO = VALUES(CHAVEINTEGRACAO),
            excluido_firebird = 'N',
            data_exclusao_firebird = NULL,
            motivo_sync = NULL,
            ultima_presenca_firebird = NOW(){$atualizarCr}
    ";

    $pdo_master->beginTransaction();
    try {
        // CONTROLE no LJ e inteiro; identificadores textuais sao de Mov/Baixa.
        if ($extras) {
            $idsCr = array_column($dados, 'CRCONTADOR');
            $placeholders = implode(',', array_fill(0, count($idsCr), '?'));
            $localCr = $pdo_master->prepare("SELECT CRCONTADOR FROM armazem_cr001
                WHERE EMPRESA = ? AND CRCONTADOR IN ($placeholders)
                AND CONTROLE REGEXP '[A-Za-z_]' LIMIT 1 FOR UPDATE");
            $localCr->execute(array_merge([$primeira['EMPRESA']], $idsCr));
            if ($localCr->fetchColumn() !== false) {
                throw new RuntimeException('Conflito com titulo local');
            }
        }
        $stmt = $pdo_master->prepare($sql);
        $pilotoCr=[];
        if (function_exists('quitacaoIgnorarAnterior')) {
            foreach (array_chunk(array_column($dados,'CRCONTADOR'),1000) as $chaves) {
                $lista=implode(',',array_map('intval',$chaves));
                $pilotoCr+=array_flip($pdo_master->query("SELECT CRCONTADOR FROM armazem_quitacao_recebimentos
                    WHERE empresa_id=1 AND CMCONTADOR=14 AND origem='CIELO_API_OUTROS'
                    AND CRCONTADOR IN ($lista)")->fetchAll(PDO::FETCH_COLUMN));
            }
        }
        foreach ($dados as $d) {

            if (empty($d['CRCONTADOR'])) {
                continue;
            }

            if (isset($pilotoCr[(int)$d['CRCONTADOR']]) && quitacaoIgnorarAnterior($pdo_master,'cr001',$d)) {
                $processados++;
                continue;
            }
            $paramsCr = [
                ':EMPRESA' => $d['EMPRESA'] ?? null,
                ':CRCONTADOR' => $d['CRCONTADOR'] ?? null,
                ':DTVENDA' => $d['DTVENDA'] ?? null,
                ':NUMPARCELA' => $d['NUMPARCELA'] ?? null,
                ':NOTAFISCAL' => $d['NOTAFISCAL'] ?? null,
                ':TITULO' => $d['TITULO'] ?? null,
                ':VALORVENDA' => $d['VALORVENDA'] ?? null,
                ':CLICONTADOR' => $d['CLICONTADOR'] ?? null,
                ':CMCONTADOR' => $d['CMCONTADOR'] ?? null,
                ':OBSERVACAO' => $d['OBSERVACAO'] ?? null,
                ':NUMCH' => $d['NUMCH'] ?? null,
                ':DTEMISSAO' => $d['DTEMISSAO'] ?? null,
                ':VLRPARCELA' => $d['VLRPARCELA'] ?? null,
                ':PARCELA' => $d['PARCELA'] ?? null,
                ':DTVENC' => $d['DTVENC'] ?? null,
                ':VLRRESTANTE' => $d['VLRRESTANTE'] ?? null,
                ':VLRPAGO' => $d['VLRPAGO'] ?? null,
                ':DTPAGTO' => $d['DTPAGTO'] ?? null,
                ':STATUS' => $d['STATUS'] ?? null,
                ':TIPODOCORIGEM' => $d['TIPODOCORIGEM'] ?? null,
                ':NUMDOCORIGEM' => $d['NUMDOCORIGEM'] ?? null,
                ':TIPOCR' => $d['TIPOCR'] ?? null,
                ':REGSTAMP' => $d['REGSTAMP'] ?? null,
                ':USERLANC' => $d['USERLANC'] ?? null,
                ':TIPOES' => $d['TIPOES'] ?? null,
                ':DTLANC' => $d['DTLANC'] ?? null,
                ':CHAVEINTEGRACAO' => $d['CHAVEINTEGRACAO'] ?? null
            ];
            foreach ($extras as $campo) {
                $paramsCr[':' . $campo] = $d[$campo];
            }
            $stmt->execute($paramsCr);

            $processados++;
        }
        $pdo_master->commit();
    } catch (Throwable $e) {
        if ($pdo_master->inTransaction()) $pdo_master->rollBack();
        http_response_code(500);
        echo json_encode(['erro'=>'Falha ao gravar lote CR001', 'processados'=>0]);
        exit;
    }
}

/* =====================================================
   CR001 ATIVOS - FOTO PARA DETECTAR EXCLUSOES
===================================================== */
elseif ($tabela === 'cr001_ativos') {

    garantirControleExclusaoCR001($pdo_master);

    $inicio = $_GET['inicio'] ?? ($dados['inicio'] ?? null);
    $fim = $_GET['fim'] ?? ($dados['fim'] ?? null);
    $registros = $dados['registros'] ?? $dados['ativos'] ?? $dados;
    $empresaSync = isset($_GET['empresa']) ? (int)$_GET['empresa'] : null;

    if ($empresaSync === null || $empresaSync <= 0) {
        echo json_encode([
            "erro" => "Informe empresa para verificar CR001 ativos. A verificacao sem empresa foi bloqueada para evitar marcacao incorreta entre empresas."
        ]);
        exit;
    }

    if (!$inicio || !$fim || !is_array($registros)) {
        echo json_encode([
            "erro" => "Informe inicio, fim e a lista de CRCONTADOR ativos."
        ]);
        exit;
    }

    $ids = [];
    foreach ($registros as $item) {
        $crcontador = is_array($item) ? ($item['CRCONTADOR'] ?? null) : $item;
        if (!empty($crcontador)) {
            $ids[(int)$crcontador] = true;
        }
    }

    if (empty($ids) && ($_GET['confirmar_vazio'] ?? '') !== '1') {
        echo json_encode([
            "erro" => "Lista de CRCONTADOR ativos vazia. Para marcar todos do periodo como excluidos, envie confirmar_vazio=1."
        ]);
        exit;
    }

    $pdo_master->beginTransaction();

    $pdo_master->exec("
        CREATE TEMPORARY TABLE tmp_cr001_ativos_sync (
            CRCONTADOR INT NOT NULL PRIMARY KEY
        ) ENGINE=Memory
    ");

    if (!empty($ids)) {
        $stmtTmp = $pdo_master->prepare("INSERT IGNORE INTO tmp_cr001_ativos_sync (CRCONTADOR) VALUES (?)");
        foreach (array_keys($ids) as $crcontador) {
            $stmtTmp->execute([$crcontador]);
        }
    }

    $filtroEmpresa = " AND c.EMPRESA = ?";
    $paramsPeriodo = [$inicio, $fim];
    $paramsPeriodoEmpresa = array_merge($paramsPeriodo, [$empresaSync]);

    $stmtReativar = $pdo_master->prepare("
        UPDATE armazem_cr001 c
        INNER JOIN tmp_cr001_ativos_sync t
            ON t.CRCONTADOR = c.CRCONTADOR
        SET c.excluido_firebird = 'N',
            c.data_exclusao_firebird = NULL,
            c.motivo_sync = NULL,
            c.ultima_presenca_firebird = NOW()
        WHERE c.DTLANC BETWEEN ? AND ?
          $filtroEmpresa
    ");
    $stmtReativar->execute($paramsPeriodoEmpresa);
    $reativados = $stmtReativar->rowCount();

    $stmtExcluir = $pdo_master->prepare("
        UPDATE armazem_cr001 c
        LEFT JOIN tmp_cr001_ativos_sync t
            ON t.CRCONTADOR = c.CRCONTADOR
        SET c.excluido_firebird = 'S',
            c.data_exclusao_firebird = NOW(),
            c.motivo_sync = 'Nao encontrado na foto CR001 do Firebird'
        WHERE c.DTLANC BETWEEN ? AND ?
          AND t.CRCONTADOR IS NULL
          AND COALESCE(c.excluido_firebird, 'N') <> 'S'
          $filtroEmpresa
    ");
    $stmtExcluir->execute($paramsPeriodoEmpresa);
    $marcadosExcluidos = $stmtExcluir->rowCount();

    $pdo_master->commit();

    echo json_encode([
        "status" => "ok",
        "processados" => count($ids),
        "reativados" => $reativados,
        "marcados_excluidos" => $marcadosExcluidos,
        "inicio" => $inicio,
        "fim" => $fim
    ]);
    exit;
}

/* =====================================================
   CR002
===================================================== */
elseif ($tabela === 'cr002') {

    $sql = "
        INSERT INTO armazem_cr002 (
            EMPRESA, CLICONTADOR, NOME, APELIDO, TIPOCLIENTE,
            CGC, CPF, DTCADASTRO, CELULAR, BLOQUEADO,
            RAMOATIVIDADE, DTNASC, LIMITECREDITO, CONDPAGTO,
            SEXO, CODCLIFORN, REGSTAMP, INATIVO,
            REGIMPORT, DTALTERACAO, CONVENIO, USERALTERA
        ) VALUES (
            :EMPRESA, :CLICONTADOR, :NOME, :APELIDO, :TIPOCLIENTE,
            :CGC, :CPF, :DTCADASTRO, :CELULAR, :BLOQUEADO,
            :RAMOATIVIDADE, :DTNASC, :LIMITECREDITO, :CONDPAGTO,
            :SEXO, :CODCLIFORN, :REGSTAMP, :INATIVO,
            :REGIMPORT, :DTALTERACAO, :CONVENIO, :USERALTERA
        )
        ON DUPLICATE KEY UPDATE
            NOME = VALUES(NOME),
            APELIDO = VALUES(APELIDO),
            CELULAR = VALUES(CELULAR),
            REGSTAMP = VALUES(REGSTAMP)
    ";

    $stmt = $pdo_master->prepare($sql);

    foreach ($dados as $d) {

        if (empty($d['CLICONTADOR'])) {
            continue;
        }

        $stmt->execute([
            ':EMPRESA' => $d['EMPRESA'] ?? null,
            ':CLICONTADOR' => $d['CLICONTADOR'] ?? null,
            ':NOME' => $d['NOME'] ?? null,
            ':APELIDO' => $d['APELIDO'] ?? null,
            ':TIPOCLIENTE' => $d['TIPOCLIENTE'] ?? null,
            ':CGC' => $d['CGC'] ?? null,
            ':CPF' => $d['CPF'] ?? null,
            ':DTCADASTRO' => $d['DTCADASTRO'] ?? null,
            ':CELULAR' => $d['CELULAR'] ?? null,
            ':BLOQUEADO' => $d['BLOQUEADO'] ?? null,
            ':RAMOATIVIDADE' => $d['RAMOATIVIDADE'] ?? null,
            ':DTNASC' => $d['DTNASC'] ?? null,
            ':LIMITECREDITO' => $d['LIMITECREDITO'] ?? null,
            ':CONDPAGTO' => isset($d['CONDPAGTO']) && trim((string)$d['CONDPAGTO']) !== ''
                ? $d['CONDPAGTO']
                : null,
            ':SEXO' => $d['SEXO'] ?? null,
            ':CODCLIFORN' => $d['CODCLIFORN'] ?? null,
            ':REGSTAMP' => $d['REGSTAMP'] ?? null,
            ':INATIVO' => $d['INATIVO'] ?? null,
            ':REGIMPORT' => $d['REGIMPORT'] ?? null,
            ':DTALTERACAO' => $d['DTALTERACAO'] ?? null,
            ':CONVENIO' => $d['CONVENIO'] ?? null,
            ':USERALTERA' => $d['USERALTERA'] ?? null
        ]);

        $processados++;
    }
}

/* =====================================================
   ZCONFIG005
===================================================== */
elseif ($tabela === 'zconfig005') {

    $sql = "
        INSERT INTO armazem_zconfig005 (
            EMPRESA, CODUSER, NOMEUSER, DESATIVADO, CODCX, REGSTAMP
        ) VALUES (
            :EMPRESA, :CODUSER, :NOMEUSER, :DESATIVADO, :CODCX, :REGSTAMP
        )
        ON DUPLICATE KEY UPDATE
            NOMEUSER = VALUES(NOMEUSER),
            DESATIVADO = VALUES(DESATIVADO),
            CODCX = VALUES(CODCX),
            REGSTAMP = VALUES(REGSTAMP)
    ";

    $stmt = $pdo_master->prepare($sql);

    foreach ($dados as $d) {

        if (empty($d['CODUSER'])) {
            continue;
        }

        $stmt->execute([
            ':EMPRESA' => $d['EMPRESA'] ?? null,
            ':CODUSER' => $d['CODUSER'] ?? null,
            ':NOMEUSER' => $d['NOMEUSER'] ?? null,
            ':DESATIVADO' => $d['DESATIVADO'] ?? null,
            ':CODCX' => $d['CODCX'] ?? null,
            ':REGSTAMP' => $d['REGSTAMP'] ?? null
        ]);

        $processados++;
    }
}

/* =====================================================
   EST004 - PRODUTOS
===================================================== */
elseif ($tabela === 'est004') {
    garantirChavesMultiEmpresaFirebird($pdo_master, 'est004');


    $sql = "
        INSERT INTO armazem_est004 (
            EMPRESA, CODPRODUTO, CONTAPRODUTO, DESCPRODUTO,
            UNIDADE, REFERENCIA, ESPECIFICACAO, GRUPO, SUBGRUPO,
            PRECOCUSTO, CUSTOMEDIO, PRECOVENDA, PRECOPRAZO1,
            ESTINICIAL, ESTOQUE, ESTMINIMO, ESTMAXIMO,
            PRECOCOMPRA, MEDIACOMPRA, MEDIACUSTO, PRECOFINAL,
            MEDIAFINAL, MLUCRO1, PVENDA1, MLUCRO2, PVENDA2,
            DTULTCOMPRA, DOCCOMPRA, ULTFORNECEDOR, DTULTVENDA,
            DOCVENDA, ULTCLIENTE, MARCA, EMB_QTDE,
            ULTQTDECOMPRADA, INATIVO, NOMEREGISTRA, REFERENCIA2,
            REGSTAMP, CLASSIFICACAO, TIPOAPARELHO, VENDA_AVULSA,
            NOMEFISCAL, PRODUTOFINAL, DTPREVISTA, DTULTALTERACAO,
            REFERENCIA4, USERLANC, DTLANC, USERALT, DTALT,
            PVENDA1ANT, USERALTPRECO
        ) VALUES (
            :EMPRESA, :CODPRODUTO, :CONTAPRODUTO, :DESCPRODUTO,
            :UNIDADE, :REFERENCIA, :ESPECIFICACAO, :GRUPO, :SUBGRUPO,
            :PRECOCUSTO, :CUSTOMEDIO, :PRECOVENDA, :PRECOPRAZO1,
            :ESTINICIAL, :ESTOQUE, :ESTMINIMO, :ESTMAXIMO,
            :PRECOCOMPRA, :MEDIACOMPRA, :MEDIACUSTO, :PRECOFINAL,
            :MEDIAFINAL, :MLUCRO1, :PVENDA1, :MLUCRO2, :PVENDA2,
            :DTULTCOMPRA, :DOCCOMPRA, :ULTFORNECEDOR, :DTULTVENDA,
            :DOCVENDA, :ULTCLIENTE, :MARCA, :EMB_QTDE,
            :ULTQTDECOMPRADA, :INATIVO, :NOMEREGISTRA, :REFERENCIA2,
            :REGSTAMP, :CLASSIFICACAO, :TIPOAPARELHO, :VENDA_AVULSA,
            :NOMEFISCAL, :PRODUTOFINAL, :DTPREVISTA, :DTULTALTERACAO,
            :REFERENCIA4, :USERLANC, :DTLANC, :USERALT, :DTALT,
            :PVENDA1ANT, :USERALTPRECO
        )
        ON DUPLICATE KEY UPDATE
            CONTAPRODUTO = VALUES(CONTAPRODUTO),
            DESCPRODUTO = VALUES(DESCPRODUTO),
            UNIDADE = VALUES(UNIDADE),
            REFERENCIA = VALUES(REFERENCIA),
            GRUPO = VALUES(GRUPO),
            SUBGRUPO = VALUES(SUBGRUPO),
            PRECOCUSTO = VALUES(PRECOCUSTO),
            CUSTOMEDIO = VALUES(CUSTOMEDIO),
            PRECOVENDA = VALUES(PRECOVENDA),
            PRECOPRAZO1 = VALUES(PRECOPRAZO1),
            PRECOCOMPRA = VALUES(PRECOCOMPRA),
            MEDIACOMPRA = VALUES(MEDIACOMPRA),
            MEDIACUSTO = VALUES(MEDIACUSTO),
            PRECOFINAL = VALUES(PRECOFINAL),
            MEDIAFINAL = VALUES(MEDIAFINAL),
            MLUCRO1 = VALUES(MLUCRO1),
            PVENDA1 = VALUES(PVENDA1),
            MLUCRO2 = VALUES(MLUCRO2),
            PVENDA2 = VALUES(PVENDA2),
            ESTOQUE = VALUES(ESTOQUE),
            ESTINICIAL = VALUES(ESTINICIAL),
            ESTMINIMO = VALUES(ESTMINIMO),
            ESTMAXIMO = VALUES(ESTMAXIMO),
            DTULTCOMPRA = VALUES(DTULTCOMPRA),
            DOCCOMPRA = VALUES(DOCCOMPRA),
            ULTFORNECEDOR = VALUES(ULTFORNECEDOR),
            DTULTVENDA = VALUES(DTULTVENDA),
            DOCVENDA = VALUES(DOCVENDA),
            ULTCLIENTE = VALUES(ULTCLIENTE),
            ULTQTDECOMPRADA = VALUES(ULTQTDECOMPRADA),
            INATIVO = VALUES(INATIVO),
            NOMEFISCAL = VALUES(NOMEFISCAL),
            PVENDA1ANT = VALUES(PVENDA1ANT),
            USERALTPRECO = VALUES(USERALTPRECO),
            REGSTAMP = VALUES(REGSTAMP),
            USERALT = VALUES(USERALT),
            DTALT = VALUES(DTALT)
    ";

    $stmt = $pdo_master->prepare($sql);
    $pdo_master->beginTransaction();

    foreach ($dados as $d) {
        if (empty($d['CODPRODUTO'])) {
            continue;
        }

        $stmt->execute([
            ':EMPRESA' => $d['EMPRESA'] ?? null,
            ':CODPRODUTO' => $d['CODPRODUTO'] ?? null,
            ':CONTAPRODUTO' => $d['CONTAPRODUTO'] ?? null,
            ':DESCPRODUTO' => $d['DESCPRODUTO'] ?? null,
            ':UNIDADE' => $d['UNIDADE'] ?? null,
            ':REFERENCIA' => $d['REFERENCIA'] ?? null,
            ':ESPECIFICACAO' => $d['ESPECIFICACAO'] ?? null,
            ':GRUPO' => $d['GRUPO'] ?? null,
            ':SUBGRUPO' => $d['SUBGRUPO'] ?? null,
            ':PRECOCUSTO' => $d['PRECOCUSTO'] ?? null,
            ':CUSTOMEDIO' => $d['CUSTOMEDIO'] ?? null,
            ':PRECOVENDA' => $d['PRECOVENDA'] ?? null,
            ':PRECOPRAZO1' => $d['PRECOPRAZO1'] ?? null,
            ':ESTINICIAL' => $d['ESTINICIAL'] ?? null,
            ':ESTOQUE' => $d['ESTOQUE'] ?? null,
            ':ESTMINIMO' => $d['ESTMINIMO'] ?? null,
            ':ESTMAXIMO' => $d['ESTMAXIMO'] ?? null,
            ':PRECOCOMPRA' => $d['PRECOCOMPRA'] ?? null,
            ':MEDIACOMPRA' => $d['MEDIACOMPRA'] ?? null,
            ':MEDIACUSTO' => $d['MEDIACUSTO'] ?? null,
            ':PRECOFINAL' => $d['PRECOFINAL'] ?? null,
            ':MEDIAFINAL' => $d['MEDIAFINAL'] ?? null,
            ':MLUCRO1' => $d['MLUCRO1'] ?? null,
            ':PVENDA1' => $d['PVENDA1'] ?? null,
            ':MLUCRO2' => $d['MLUCRO2'] ?? null,
            ':PVENDA2' => $d['PVENDA2'] ?? null,
            ':DTULTCOMPRA' => $d['DTULTCOMPRA'] ?? null,
            ':DOCCOMPRA' => $d['DOCCOMPRA'] ?? null,
            ':ULTFORNECEDOR' => $d['ULTFORNECEDOR'] ?? null,
            ':DTULTVENDA' => $d['DTULTVENDA'] ?? null,
            ':DOCVENDA' => $d['DOCVENDA'] ?? null,
            ':ULTCLIENTE' => $d['ULTCLIENTE'] ?? null,
            ':MARCA' => $d['MARCA'] ?? null,
            ':EMB_QTDE' => $d['EMB_QTDE'] ?? null,
            ':ULTQTDECOMPRADA' => $d['ULTQTDECOMPRADA'] ?? null,
            ':INATIVO' => $d['INATIVO'] ?? null,
            ':NOMEREGISTRA' => $d['NOMEREGISTRA'] ?? null,
            ':REFERENCIA2' => $d['REFERENCIA2'] ?? null,
            ':REGSTAMP' => $d['REGSTAMP'] ?? null,
            ':CLASSIFICACAO' => $d['CLASSIFICACAO'] ?? null,
            ':TIPOAPARELHO' => $d['TIPOAPARELHO'] ?? null,
            ':VENDA_AVULSA' => $d['VENDA_AVULSA'] ?? null,
            ':NOMEFISCAL' => $d['NOMEFISCAL'] ?? null,
            ':PRODUTOFINAL' => $d['PRODUTOFINAL'] ?? null,
            ':DTPREVISTA' => $d['DTPREVISTA'] ?? null,
            ':DTULTALTERACAO' => $d['DTULTALTERACAO'] ?? null,
            ':REFERENCIA4' => $d['REFERENCIA4'] ?? null,
            ':USERLANC' => $d['USERLANC'] ?? null,
            ':DTLANC' => $d['DTLANC'] ?? null,
            ':USERALT' => $d['USERALT'] ?? null,
            ':DTALT' => $d['DTALT'] ?? null,
            ':PVENDA1ANT' => $d['PVENDA1ANT'] ?? null,
            ':USERALTPRECO' => $d['USERALTPRECO'] ?? null,
        ]);

        $processados++;
    }

    $pdo_master->commit();
}

/* =====================================================
   EST007
===================================================== */
elseif ($tabela === 'est007') {
    garantirChavesMultiEmpresaFirebird($pdo_master, 'est007');


    $sql = "
        INSERT INTO armazem_est007 (
            EMPRESA, VENDACONTADOR, DTEMISSAO, DTVENDA,
            NUMDOC, TIPOPAGTO, CLIENTE, VENDEDOR,
            OBSERVACAO, TOTVENDA, TOTACRESCIMO, TOTDESCONTO,
            TOTGERAL, TOTIPI, TOTCUSTO, QTDEVENDA,
            CONDPAGTO, TOTPRODVENDA, NUMPARCELAS,
            CMCONTADOR, QTDEVENDA2, TIPOVENDA,
            CANCELADO, DTCANCELADO, FINANCGERADO,
            NUMCUPOM, REGSTAMP, USERDIGITA,
            DTENTREGAPED, USERLANC, USERALTERA,
            DTLANC, DTALT, MOVIMENTAESTOQUE,
            DEVOLUCAO, TIPOES, HRVENDA
        ) VALUES (
            :EMPRESA, :VENDACONTADOR, :DTEMISSAO, :DTVENDA,
            :NUMDOC, :TIPOPAGTO, :CLIENTE, :VENDEDOR,
            :OBSERVACAO, :TOTVENDA, :TOTACRESCIMO, :TOTDESCONTO,
            :TOTGERAL, :TOTIPI, :TOTCUSTO, :QTDEVENDA,
            :CONDPAGTO, :TOTPRODVENDA, :NUMPARCELAS,
            :CMCONTADOR, :QTDEVENDA2, :TIPOVENDA,
            :CANCELADO, :DTCANCELADO, :FINANCGERADO,
            :NUMCUPOM, :REGSTAMP, :USERDIGITA,
            :DTENTREGAPED, :USERLANC, :USERALTERA,
            :DTLANC, :DTALT, :MOVIMENTAESTOQUE,
            :DEVOLUCAO, :TIPOES, :HRVENDA
        )
        ON DUPLICATE KEY UPDATE
            DTEMISSAO = VALUES(DTEMISSAO),
            DTVENDA = VALUES(DTVENDA),
            NUMDOC = VALUES(NUMDOC),
            TIPOPAGTO = VALUES(TIPOPAGTO),
            CLIENTE = VALUES(CLIENTE),
            VENDEDOR = VALUES(VENDEDOR),
            OBSERVACAO = VALUES(OBSERVACAO),
            TOTVENDA = VALUES(TOTVENDA),
            TOTACRESCIMO = VALUES(TOTACRESCIMO),
            TOTDESCONTO = VALUES(TOTDESCONTO),
            TOTGERAL = VALUES(TOTGERAL),
            TOTIPI = VALUES(TOTIPI),
            TOTCUSTO = VALUES(TOTCUSTO),
            QTDEVENDA = VALUES(QTDEVENDA),
            TOTPRODVENDA = VALUES(TOTPRODVENDA),
            NUMPARCELAS = VALUES(NUMPARCELAS),
            CMCONTADOR = VALUES(CMCONTADOR),
            QTDEVENDA2 = VALUES(QTDEVENDA2),
            TIPOVENDA = VALUES(TIPOVENDA),
            CANCELADO = VALUES(CANCELADO),
            DTCANCELADO = VALUES(DTCANCELADO),
            FINANCGERADO = VALUES(FINANCGERADO),
            NUMCUPOM = VALUES(NUMCUPOM),
            USERDIGITA = VALUES(USERDIGITA),
            DTENTREGAPED = VALUES(DTENTREGAPED),
            USERLANC = VALUES(USERLANC),
            USERALTERA = VALUES(USERALTERA),
            DTLANC = VALUES(DTLANC),
            DTALT = VALUES(DTALT),
            MOVIMENTAESTOQUE = VALUES(MOVIMENTAESTOQUE),
            DEVOLUCAO = VALUES(DEVOLUCAO),
            TIPOES = VALUES(TIPOES),
            HRVENDA = VALUES(HRVENDA),
            REGSTAMP = VALUES(REGSTAMP)
    ";

    $stmt = $pdo_master->prepare($sql);

    $pdo_master->beginTransaction();

    foreach ($dados as $d) {

        if (empty($d['VENDACONTADOR'])) {
            continue;
        }

        $stmt->execute([
            ':EMPRESA' => $d['EMPRESA'] ?? null,
            ':VENDACONTADOR' => $d['VENDACONTADOR'] ?? null,
            ':DTEMISSAO' => $d['DTEMISSAO'] ?? null,
            ':DTVENDA' => $d['DTVENDA'] ?? null,
            ':NUMDOC' => $d['NUMDOC'] ?? null,
            ':TIPOPAGTO' => $d['TIPOPAGTO'] ?? null,
            ':CLIENTE' => $d['CLIENTE'] ?? null,
            ':VENDEDOR' => $d['VENDEDOR'] ?? null,
            ':OBSERVACAO' => $d['OBSERVACAO'] ?? null,
            ':TOTVENDA' => $d['TOTVENDA'] ?? null,
            ':TOTACRESCIMO' => $d['TOTACRESCIMO'] ?? null,
            ':TOTDESCONTO' => $d['TOTDESCONTO'] ?? null,
            ':TOTGERAL' => $d['TOTGERAL'] ?? null,
            ':TOTIPI' => $d['TOTIPI'] ?? null,
            ':TOTCUSTO' => $d['TOTCUSTO'] ?? null,
            ':QTDEVENDA' => $d['QTDEVENDA'] ?? null,
            ':CONDPAGTO' => null,
            ':TOTPRODVENDA' => $d['TOTPRODVENDA'] ?? null,
            ':NUMPARCELAS' => $d['NUMPARCELAS'] ?? null,
            ':CMCONTADOR' => $d['CMCONTADOR'] ?? null,
            ':QTDEVENDA2' => $d['QTDEVENDA2'] ?? null,
            ':TIPOVENDA' => $d['TIPOVENDA'] ?? null,
            ':CANCELADO' => $d['CANCELADO'] ?? null,
            ':DTCANCELADO' => $d['DTCANCELADO'] ?? null,
            ':FINANCGERADO' => $d['FINANCEGERADO'] ?? null,
            ':NUMCUPOM' => $d['NUMCUPOM'] ?? null,
            ':REGSTAMP' => $d['REGSTAMP'] ?? null,
            ':USERDIGITA' => $d['USERDIGITA'] ?? null,
            ':DTENTREGAPED' => $d['DTENTREGAPED'] ?? null,
            ':USERLANC' => $d['USERLANC'] ?? null,
            ':USERALTERA' => $d['USERALTERA'] ?? null,
            ':DTLANC' => $d['DTLANC'] ?? null,
            ':DTALT' => $d['DTALT'] ?? null,
            ':MOVIMENTAESTOQUE' => $d['MOVIMENTAESTOQUE'] ?? null,
            ':DEVOLUCAO' => $d['DEVOLUCAO'] ?? null,
            ':TIPOES' => $d['TIPOES'] ?? null,
            ':HRVENDA' => $d['HRVENDA'] ?? null
        ]);

        $processados++;
    }

    $pdo_master->commit();
}

/* =====================================================
   EST008 - ITENS DA VENDA
===================================================== */
elseif ($tabela === 'est008') {

    $stmtIndice = $pdo_master->prepare("
        SELECT COUNT(*)
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'armazem_est008'
          AND INDEX_NAME = 'uniq_est008_item_venda'
    ");
    $stmtIndice->execute();
    if ((int)$stmtIndice->fetchColumn() === 0) {
        $pdo_master->exec("
            ALTER TABLE armazem_est008
            ADD UNIQUE KEY uniq_est008_item_venda
                (EMPRESA, ITEMVENDACONTADOR, VENDACONTA, PRODUTO)
        ");
    }

    $sql = "
        INSERT INTO armazem_est008 (
            EMPRESA, ITEMVENDACONTADOR, VENDACONTA, PRODUTO,
            QTDE, VALOR, TOTPROD, TIPOVENDA, PESOTROCA,
            PCUSTO, REL1, CFOPVENDA, TOTCUSTO, CANCELADO,
            CLASSIFICACAO, REGSTAMP, CODVENDITEM, PRODPROMO,
            USERLANC, USERALTERA, QTDECX, PESOCX, PRECODIA,
            SOMARTOTVENDA, MOVESTOQUE, TABELAPRECO,
            SITUACAOENTREGA, VLRRATEIODESCONTO
        ) VALUES (
            :EMPRESA, :ITEMVENDACONTADOR, :VENDACONTA, :PRODUTO,
            :QTDE, :VALOR, :TOTPROD, :TIPOVENDA, :PESOTROCA,
            :PCUSTO, :REL1, :CFOPVENDA, :TOTCUSTO, :CANCELADO,
            :CLASSIFICACAO, :REGSTAMP, :CODVENDITEM, :PRODPROMO,
            :USERLANC, :USERALTERA, :QTDECX, :PESOCX, :PRECODIA,
            :SOMARTOTVENDA, :MOVESTOQUE, :TABELAPRECO,
            :SITUACAOENTREGA, :VLRRATEIODESCONTO
        )
        ON DUPLICATE KEY UPDATE
            QTDE = VALUES(QTDE),
            VALOR = VALUES(VALOR),
            TOTPROD = VALUES(TOTPROD),
            CANCELADO = VALUES(CANCELADO),
            CLASSIFICACAO = VALUES(CLASSIFICACAO),
            REGSTAMP = VALUES(REGSTAMP),
            USERALTERA = VALUES(USERALTERA),
            QTDECX = VALUES(QTDECX),
            PESOCX = VALUES(PESOCX),
            PRECODIA = VALUES(PRECODIA),
            SOMARTOTVENDA = VALUES(SOMARTOTVENDA),
            MOVESTOQUE = VALUES(MOVESTOQUE),
            SITUACAOENTREGA = VALUES(SITUACAOENTREGA),
            VLRRATEIODESCONTO = VALUES(VLRRATEIODESCONTO),
            excluido_firebird = 'N',
            data_exclusao_firebird = NULL,
            motivo_sync = NULL,
            ultima_presenca_firebird = NOW()
    ";

    $stmt = $pdo_master->prepare($sql);
    $stmtInvalidarVersaoAnterior = $pdo_master->prepare("
        UPDATE armazem_est008
        SET excluido_firebird = 'S',
            data_exclusao_firebird = NOW(),
            motivo_sync = 'Item substituido na mesma linha da venda'
        WHERE EMPRESA = ?
          AND ITEMVENDACONTADOR = ?
          AND VENDACONTA = ?
          AND PRODUTO <> ?
          AND COALESCE(excluido_firebird, 'N') <> 'S'
    ");
    $pdo_master->beginTransaction();

    foreach ($dados as $d) {
        if (empty($d['ITEMVENDACONTADOR']) || empty($d['VENDACONTA']) || empty($d['PRODUTO'])) {
            continue;
        }

        $stmtInvalidarVersaoAnterior->execute([
            $d['EMPRESA'],
            $d['ITEMVENDACONTADOR'],
            $d['VENDACONTA'],
            $d['PRODUTO'],
        ]);

        $stmt->execute([
            ':EMPRESA' => $d['EMPRESA'] ?? null,
            ':ITEMVENDACONTADOR' => $d['ITEMVENDACONTADOR'] ?? null,
            ':VENDACONTA' => $d['VENDACONTA'] ?? null,
            ':PRODUTO' => $d['PRODUTO'] ?? null,
            ':QTDE' => $d['QTDE'] ?? null,
            ':VALOR' => $d['VALOR'] ?? null,
            ':TOTPROD' => $d['TOTPROD'] ?? null,
            ':TIPOVENDA' => $d['TIPOVENDA'] ?? null,
            ':PESOTROCA' => $d['PESOTROCA'] ?? null,
            ':PCUSTO' => $d['PCUSTO'] ?? null,
            ':REL1' => $d['REL1'] ?? null,
            ':CFOPVENDA' => $d['CFOPVENDA'] ?? null,
            ':TOTCUSTO' => $d['TOTCUSTO'] ?? null,
            ':CANCELADO' => $d['CANCELADO'] ?? null,
            ':CLASSIFICACAO' => $d['CLASSIFICACAO'] ?? null,
            ':REGSTAMP' => $d['REGSTAMP'] ?? null,
            ':CODVENDITEM' => $d['CODVENDITEM'] ?? null,
            ':PRODPROMO' => $d['PRODPROMO'] ?? null,
            ':USERLANC' => $d['USERLANC'] ?? null,
            ':USERALTERA' => $d['USERALTERA'] ?? null,
            ':QTDECX' => $d['QTDECX'] ?? null,
            ':PESOCX' => $d['PESOCX'] ?? null,
            ':PRECODIA' => $d['PRECODIA'] ?? null,
            ':SOMARTOTVENDA' => $d['SOMARTOTVENDA'] ?? null,
            ':MOVESTOQUE' => $d['MOVESTOQUE'] ?? null,
            ':TABELAPRECO' => $d['TABELAPRECO'] ?? null,
            ':SITUACAOENTREGA' => $d['SITUACAOENTREGA'] ?? null,
            ':VLRRATEIODESCONTO' => $d['VLRRATEIODESCONTO'] ?? null,
        ]);

        $processados++;
    }

    $pdo_master->commit();
}

echo json_encode([
    "status" => "ok",
    "processados" => $processados
]);
