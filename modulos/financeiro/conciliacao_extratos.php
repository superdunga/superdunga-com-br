<?php
require '../../config/auth.php';
require '../../config/conexao.php';
require_once '../../config/inter_extrato.php';

$empresaId = (int)($_SESSION['empresa_id'] ?? 0);
$usuarioId = (int)($_SESSION['usuario_id'] ?? 0);
$usuarioMaster = strtoupper((string)($_SESSION['nivel'] ?? '')) === 'MASTER';
$mensagemOk = '';
$mensagemErro = '';

function garantirTabelasConciliacaoExtratos(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS financeiro_extratos_importacoes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            empresa_id INT NOT NULL,
            cbcontador INT NOT NULL,
            nome_arquivo VARCHAR(255) NOT NULL,
            arquivo_salvo VARCHAR(255) NULL,
            formato VARCHAR(20) NOT NULL,
            total_linhas INT NOT NULL DEFAULT 0,
            total_importado INT NOT NULL DEFAULT 0,
            total_duplicado INT NOT NULL DEFAULT 0,
            usuario_id INT NULL,
            criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_fin_ext_imp_empresa (empresa_id, cbcontador, criado_em)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS financeiro_extrato_bancario (
            id INT AUTO_INCREMENT PRIMARY KEY,
            empresa_id INT NOT NULL,
            cbcontador INT NOT NULL,
            importacao_id INT NULL,
            data_movimento DATETIME NOT NULL,
            historico VARCHAR(500) NULL,
            HIST1 VARCHAR(80) NULL,
            documento VARCHAR(120) NULL,
            tipo CHAR(1) NOT NULL,
            valor DECIMAL(15,4) NOT NULL,
            identificador_banco VARCHAR(190) NOT NULL,
            identificador_externo_hash CHAR(40) NULL,
            bnc001_empresa INT NULL,
            bnc001_movcontador INT NULL,
            recebimento_id INT NULL,
            conciliado CHAR(1) NOT NULL DEFAULT 'N',
            criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uk_fin_ext_identificador (empresa_id, cbcontador, identificador_banco),
            UNIQUE KEY uk_fin_ext_identificador_externo (empresa_id, cbcontador, identificador_externo_hash),
            INDEX idx_fin_ext_pendentes (empresa_id, cbcontador, conciliado, data_movimento),
            INDEX idx_fin_ext_match (empresa_id, cbcontador, tipo, valor, data_movimento),
            INDEX idx_fin_ext_movcontador (bnc001_movcontador),
            INDEX idx_fin_ext_recebimento (recebimento_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $stmtColunaRecebimento = $pdo->query("
        SELECT COUNT(*)
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'financeiro_extrato_bancario'
          AND column_name = 'recebimento_id'
    ");
    if ((int)$stmtColunaRecebimento->fetchColumn() === 0) {
        $pdo->exec("
            ALTER TABLE financeiro_extrato_bancario
            ADD COLUMN recebimento_id INT NULL AFTER bnc001_movcontador,
            ADD INDEX idx_fin_ext_recebimento (recebimento_id)
        ");
    }

    $stmtColunaHist1 = $pdo->query("
        SELECT COUNT(*)
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'financeiro_extrato_bancario'
          AND column_name = 'HIST1'
    ");
    if ((int)$stmtColunaHist1->fetchColumn() === 0) {
        $pdo->exec("
            ALTER TABLE financeiro_extrato_bancario
            ADD COLUMN HIST1 VARCHAR(80) NULL AFTER historico
        ");
    }

    $stmtColunaBncEmpresa = $pdo->query("
        SELECT COUNT(*)
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'financeiro_extrato_bancario'
          AND column_name = 'bnc001_empresa'
    ");
    if ((int)$stmtColunaBncEmpresa->fetchColumn() === 0) {
        $pdo->exec("
            ALTER TABLE financeiro_extrato_bancario
            ADD COLUMN bnc001_empresa INT NULL AFTER identificador_banco
        ");
    }

    $stmtColunaIdentificadorExterno = $pdo->query("
        SELECT COUNT(*)
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'financeiro_extrato_bancario'
          AND column_name = 'identificador_externo_hash'
    ");
    if ((int)$stmtColunaIdentificadorExterno->fetchColumn() === 0) {
        $pdo->exec("
            ALTER TABLE financeiro_extrato_bancario
            ADD COLUMN identificador_externo_hash CHAR(40) NULL AFTER identificador_banco
        ");
    }

    garantirIndiceExternoExtratoEscopado($pdo);

    $pdo->exec("
        UPDATE financeiro_extrato_bancario
        SET bnc001_empresa = empresa_id
        WHERE bnc001_movcontador IS NOT NULL
          AND bnc001_empresa IS NULL
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS financeiro_extrato_conciliacoes_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            empresa_id INT NOT NULL,
            cbcontador INT NOT NULL,
            extrato_id INT NOT NULL,
            movcontador INT NOT NULL,
            tipo_match VARCHAR(30) NOT NULL,
            usuario_id INT NULL,
            criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_fin_ext_log_empresa (empresa_id, cbcontador, criado_em),
            INDEX idx_fin_ext_log_extrato (extrato_id),
            INDEX idx_fin_ext_log_mov (movcontador)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS financeiro_contas_extrato_regras (
            id INT AUTO_INCREMENT PRIMARY KEY,
            empresa_id INT NOT NULL,
            cbcontador INT NOT NULL,
            empresa_dona_extrato INT NOT NULL,
            cbcontador_dona_extrato INT NOT NULL,
            permitir_importacao CHAR(1) NOT NULL DEFAULT 'N',
            observacao VARCHAR(255) NULL,
            usuario_id INT NULL,
            atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_fin_conta_ext_regra (empresa_id, cbcontador),
            INDEX idx_fin_conta_ext_dona (empresa_dona_extrato, cbcontador_dona_extrato)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $stmtColunaContaDona = $pdo->query("
        SELECT COUNT(*)
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'financeiro_contas_extrato_regras'
          AND column_name = 'cbcontador_dona_extrato'
    ");
    if ((int)$stmtColunaContaDona->fetchColumn() === 0) {
        $pdo->exec("
            ALTER TABLE financeiro_contas_extrato_regras
            ADD COLUMN cbcontador_dona_extrato INT NOT NULL DEFAULT 0 AFTER empresa_dona_extrato
        ");
    }

    $pdo->exec("
        UPDATE financeiro_contas_extrato_regras
        SET cbcontador_dona_extrato = cbcontador
        WHERE cbcontador_dona_extrato = 0
    ");

    garantirIndiceConciliacaoExtratos($pdo, 'financeiro_extrato_bancario', 'idx_fin_ext_mov_empresa_bnc', "
        CREATE INDEX idx_fin_ext_mov_empresa_bnc
        ON financeiro_extrato_bancario (empresa_id, cbcontador, bnc001_empresa, bnc001_movcontador, conciliado)
    ");

    garantirIndiceConciliacaoExtratos($pdo, 'armazem_bnc001', 'idx_bnc001_conta_data', "
        CREATE INDEX idx_bnc001_conta_data
        ON armazem_bnc001 (EMPRESA, CBCONTADOR, DTMOV, MOVCONTADOR)
    ");

    garantirIndiceConciliacaoExtratos($pdo, 'armazem_bnc001', 'idx_bnc001_match_extrato', "
        CREATE INDEX idx_bnc001_match_extrato
        ON armazem_bnc001 (EMPRESA, CBCONTADOR, TIPOMOV, VALORMOV, DTMOV, MOVCONTADOR)
    ");
}

function garantirIndiceConciliacaoExtratos(PDO $pdo, string $tabela, string $indice, string $sql): void
{
    static $cache = [];
    $chave = $tabela . '.' . $indice;
    if (isset($cache[$chave])) {
        return;
    }

    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.statistics
        WHERE table_schema = DATABASE()
          AND table_name = ?
          AND index_name = ?
    ");
    $stmt->execute([$tabela, $indice]);

    if ((int)$stmt->fetchColumn() === 0) {
        $pdo->exec($sql);
    }

    $cache[$chave] = true;
}

function garantirIndiceExternoExtratoEscopado(PDO $pdo): void
{
    $stmt = $pdo->prepare("
        SELECT non_unique,
               GROUP_CONCAT(column_name ORDER BY seq_in_index SEPARATOR ',') AS colunas
        FROM information_schema.statistics
        WHERE table_schema = DATABASE()
          AND table_name = 'financeiro_extrato_bancario'
          AND index_name = 'uk_fin_ext_identificador_externo'
        GROUP BY non_unique
        LIMIT 1
    ");
    $stmt->execute();
    $indice = $stmt->fetch(PDO::FETCH_ASSOC);
    $colunasEsperadas = 'empresa_id,cbcontador,identificador_externo_hash';

    if ($indice
        && (int)$indice['non_unique'] === 0
        && (string)$indice['colunas'] === $colunasEsperadas) {
        return;
    }

    if ($indice) {
        $pdo->exec('DROP INDEX uk_fin_ext_identificador_externo ON financeiro_extrato_bancario');
    }

    $pdo->exec("
        CREATE UNIQUE INDEX uk_fin_ext_identificador_externo
        ON financeiro_extrato_bancario (empresa_id, cbcontador, identificador_externo_hash)
    ");
}

garantirTabelasConciliacaoExtratos($pdo_master);
garantirTabelaInterExtrato($pdo_master);

function moedaExtratoBanco($valor): string
{
    return 'R$ ' . number_format((float)$valor, 2, ',', '.');
}

function pagadorRecebivelExtratoBanco(string $historico): string
{
    $pagador = trim($historico);
    $pagador = preg_replace('/^pix\s+recebido\s*[:\-]\s*/i', '', $pagador) ?? $pagador;
    $pagador = trim($pagador, " \t\n\r\0\x0B\"'");

    if ($pagador === '') {
        return 'CLIENTE BANCO';
    }

    return mb_substr($pagador, 0, 150);
}

function descricaoRecebivelExtratoBanco(int $extratoId, int $cbcontador, string $documento): string
{
    $descricao = 'PIX/BANCO - Extrato #' . $extratoId . ' - Conta ' . $cbcontador;
    if ($documento !== '') {
        $descricao .= ' - Doc ' . $documento;
    }

    return mb_substr($descricao, 0, 255);
}

function dataHoraExtratoBanco($valor): string
{
    return $valor ? date('d/m/Y H:i', strtotime($valor)) : '-';
}

function textoPdfConciliacaoExtratos($valor, int $limite = 0): string
{
    $texto = preg_replace('/\s+/', ' ', trim((string)$valor));
    if ($limite > 0) {
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($texto, 'UTF-8') > $limite) {
                $texto = mb_substr($texto, 0, max(0, $limite - 3), 'UTF-8') . '...';
            }
        } elseif (strlen($texto) > $limite) {
            $texto = substr($texto, 0, max(0, $limite - 3)) . '...';
        }
    }

    $convertido = iconv('UTF-8', 'ISO-8859-1//TRANSLIT', $texto);
    return $convertido === false ? $texto : $convertido;
}

function escaparPdfConciliacaoExtratos(string $texto): string
{
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $texto);
}

function comandoTextoPdfConciliacaoExtratos(float $x, float $y, int $tamanho, string $texto, bool $negrito = false): string
{
    $fonte = $negrito ? 'F2' : 'F1';
    return "BT /{$fonte} {$tamanho} Tf 1 0 0 1 " . number_format($x, 2, '.', '') . ' ' . number_format($y, 2, '.', '') . ' Tm (' . escaparPdfConciliacaoExtratos($texto) . ") Tj ET\n";
}

function gerarPdfConciliacaoExtratos(string $titulo, array $metadados, array $colunas, array $linhas, string $arquivo): void
{
    $largura = 842;
    $altura = 595;
    $margem = 26;
    $linhaAltura = 15;
    $topoTabela = $altura - 118;
    $rodapeY = 22;
    $linhasPorPagina = max(1, (int)floor(($topoTabela - 44) / $linhaAltura));
    $paginas = [];
    $totalPaginas = max(1, (int)ceil(count($linhas) / $linhasPorPagina));

    for ($pagina = 0; $pagina < $totalPaginas; $pagina++) {
        $conteudo = '';
        $y = $altura - 38;
        $conteudo .= comandoTextoPdfConciliacaoExtratos($margem, $y, 15, textoPdfConciliacaoExtratos($titulo, 90), true);
        $y -= 18;

        foreach ($metadados as $meta) {
            $conteudo .= comandoTextoPdfConciliacaoExtratos($margem, $y, 8, textoPdfConciliacaoExtratos($meta, 155));
            $y -= 11;
        }

        $conteudo .= "0.90 0.94 0.99 rg {$margem} " . ($topoTabela - 4) . ' ' . ($largura - ($margem * 2)) . " 18 re f\n0 g\n";
        $x = $margem + 3;
        foreach ($colunas as $coluna) {
            $conteudo .= comandoTextoPdfConciliacaoExtratos($x, $topoTabela + 2, 8, textoPdfConciliacaoExtratos($coluna['titulo'], $coluna['limite'] ?? 20), true);
            $x += $coluna['largura'];
        }

        $linhasPagina = array_slice($linhas, $pagina * $linhasPorPagina, $linhasPorPagina);
        $y = $topoTabela - 16;
        foreach ($linhasPagina as $linha) {
            $x = $margem + 3;
            foreach ($colunas as $indice => $coluna) {
                $conteudo .= comandoTextoPdfConciliacaoExtratos($x, $y, 8, textoPdfConciliacaoExtratos($linha[$indice] ?? '', $coluna['limite'] ?? 20));
                $x += $coluna['largura'];
            }
            $y -= $linhaAltura;
        }

        $conteudo .= comandoTextoPdfConciliacaoExtratos($margem, $rodapeY, 8, textoPdfConciliacaoExtratos('Gerado em ' . date('d/m/Y H:i') . ' - Pagina ' . ($pagina + 1) . ' de ' . $totalPaginas));
        $paginas[] = $conteudo;
    }

    $objetos = [
        1 => "<< /Type /Catalog /Pages 2 0 R >>",
        2 => '',
        3 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>",
        4 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>",
    ];
    $idsPaginas = [];
    $proximoId = 5;

    foreach ($paginas as $conteudo) {
        $conteudoId = $proximoId++;
        $paginaId = $proximoId++;
        $objetos[$conteudoId] = "<< /Length " . strlen($conteudo) . " >>\nstream\n{$conteudo}endstream";
        $objetos[$paginaId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$largura} {$altura}] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents {$conteudoId} 0 R >>";
        $idsPaginas[] = $paginaId;
    }

    $objetos[2] = "<< /Type /Pages /Kids [" . implode(' ', array_map(static function ($id) {
        return "{$id} 0 R";
    }, $idsPaginas)) . "] /Count " . count($idsPaginas) . " >>";
    ksort($objetos);

    $pdf = "%PDF-1.4\n";
    $offsets = [0 => 0];
    foreach ($objetos as $id => $objeto) {
        $offsets[$id] = strlen($pdf);
        $pdf .= "{$id} 0 obj\n{$objeto}\nendobj\n";
    }

    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objetos) + 1) . "\n0000000000 65535 f \n";
    for ($i = 1; $i <= count($objetos); $i++) {
        $pdf .= str_pad((string)$offsets[$i], 10, '0', STR_PAD_LEFT) . " 00000 n \n";
    }
    $pdf .= "trailer\n<< /Size " . (count($objetos) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $arquivo . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}

function queryConciliacaoExtratos(array $extra = []): string
{
    $params = $_GET;
    foreach ($extra as $chave => $valor) {
        if ($valor === null) {
            unset($params[$chave]);
        } else {
            $params[$chave] = $valor;
        }
    }

    return http_build_query($params);
}

function termosFiltroHistoricoExtrato(string $filtro): array
{
    $termos = preg_split('/\s*,\s*/u', trim($filtro));
    $termos = array_filter(array_map('trim', $termos), function ($termo) {
        return $termo !== '';
    });

    return array_values(array_unique($termos));
}

function condicaoFiltroHistoricoExtrato(array $campos, array $termos, array &$params): string
{
    $condicoes = [];
    foreach ($termos as $termo) {
        foreach ($campos as $campo) {
            $condicoes[] = $campo . ' LIKE ?';
            $params[] = '%' . $termo . '%';
        }
    }

    return $condicoes ? '(' . implode(' OR ', $condicoes) . ')' : '';
}

function empresasParaRegraExtrato(PDO $pdo): array
{
    return $pdo->query("
        SELECT id, COALESCE(NULLIF(nome_fantasia, ''), NULLIF(razao_social, ''), CONCAT('Empresa ', id)) AS nome
        FROM empresas
        ORDER BY nome
    ")->fetchAll(PDO::FETCH_ASSOC);
}

function contasParaRegraExtrato(PDO $pdo): array
{
    return $pdo->query("
        SELECT
            EMPRESA,
            CBCONTADOR,
            TRIM(COALESCE(NULLIF(TITULAR, ''), NULLIF(DESCABREV, ''), CONCAT('Conta ', CBCONTADOR))) AS nome_conta
        FROM armazem_bnc002
        WHERE COALESCE(excluido_firebird, 'N') <> 'S'
          AND COALESCE(CONTABLOQUEADA, 'N') <> 'S'
        ORDER BY EMPRESA, nome_conta, CBCONTADOR
    ")->fetchAll(PDO::FETCH_ASSOC);
}

function buscarRegraContaExtrato(PDO $pdo, int $empresaId, int $cbcontador): ?array
{
    if ($empresaId <= 0 || $cbcontador <= 0) {
        return null;
    }

    $stmt = $pdo->prepare("
        SELECT
            r.*,
            COALESCE(NULLIF(e.nome_fantasia, ''), NULLIF(e.razao_social, ''), CONCAT('Empresa ', e.id)) AS nome_empresa_dona,
            TRIM(COALESCE(NULLIF(c.TITULAR, ''), NULLIF(c.DESCABREV, ''), CONCAT('Conta ', r.cbcontador_dona_extrato))) AS nome_conta_dona
        FROM financeiro_contas_extrato_regras r
        LEFT JOIN empresas e ON e.id = r.empresa_dona_extrato
        LEFT JOIN armazem_bnc002 c ON c.EMPRESA = r.empresa_dona_extrato AND c.CBCONTADOR = r.cbcontador_dona_extrato
        WHERE r.empresa_id = ?
          AND r.cbcontador = ?
        LIMIT 1
    ");
    $stmt->execute([$empresaId, $cbcontador]);
    $regra = $stmt->fetch(PDO::FETCH_ASSOC);

    return $regra ?: null;
}

function listarRegrasContaExtrato(PDO $pdo, int $empresaDonaExtrato, int $cbcontadorDonaExtrato): array
{
    if ($empresaDonaExtrato <= 0 || $cbcontadorDonaExtrato <= 0) {
        return [];
    }

    $stmt = $pdo->prepare("
        SELECT
            r.*,
            COALESCE(NULLIF(e1.nome_fantasia, ''), NULLIF(e1.razao_social, ''), CONCAT('Empresa ', e1.id)) AS nome_empresa,
            COALESCE(NULLIF(e2.nome_fantasia, ''), NULLIF(e2.razao_social, ''), CONCAT('Empresa ', e2.id)) AS nome_empresa_dona,
            TRIM(COALESCE(NULLIF(c1.TITULAR, ''), NULLIF(c1.DESCABREV, ''), CONCAT('Conta ', r.cbcontador))) AS nome_conta,
            TRIM(COALESCE(NULLIF(c2.TITULAR, ''), NULLIF(c2.DESCABREV, ''), CONCAT('Conta ', r.cbcontador_dona_extrato))) AS nome_conta_dona
        FROM financeiro_contas_extrato_regras r
        LEFT JOIN empresas e1 ON e1.id = r.empresa_id
        LEFT JOIN empresas e2 ON e2.id = r.empresa_dona_extrato
        LEFT JOIN armazem_bnc002 c1 ON c1.EMPRESA = r.empresa_id AND c1.CBCONTADOR = r.cbcontador
        LEFT JOIN armazem_bnc002 c2 ON c2.EMPRESA = r.empresa_dona_extrato AND c2.CBCONTADOR = r.cbcontador_dona_extrato
        WHERE r.empresa_dona_extrato = ?
          AND r.cbcontador_dona_extrato = ?
        ORDER BY nome_empresa
    ");
    $stmt->execute([$empresaDonaExtrato, $cbcontadorDonaExtrato]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function conflitoDonoContaExtrato(PDO $pdo, int $empresaId, int $cbcontador): ?string
{
    if ($empresaId <= 0 || $cbcontador <= 0) {
        return null;
    }

    $regraUsuario = buscarRegraContaExtrato($pdo, $empresaId, $cbcontador);
    if ($regraUsuario
        && ((int)$regraUsuario['empresa_dona_extrato'] !== $empresaId || (int)$regraUsuario['cbcontador_dona_extrato'] !== $cbcontador)
    ) {
        return 'Esta conta ja esta configurada para usar o extrato da ' .
            (string)($regraUsuario['nome_empresa_dona'] ?? ('empresa ' . (int)$regraUsuario['empresa_dona_extrato'])) .
            ' / conta ' . (int)$regraUsuario['cbcontador_dona_extrato'] . '.';
    }

    $stmtExtratoProprio = $pdo->prepare("
        SELECT COUNT(*)
        FROM financeiro_extrato_bancario
        WHERE empresa_id = ?
          AND cbcontador = ?
    ");
    $stmtExtratoProprio->execute([$empresaId, $cbcontador]);
    if ((int)$stmtExtratoProprio->fetchColumn() > 0) {
        return null;
    }

    $stmtExtratoOutraEmpresa = $pdo->prepare("
        SELECT
            e.empresa_id,
            COUNT(*) AS qtd,
            COALESCE(NULLIF(emp.nome_fantasia, ''), NULLIF(emp.razao_social, ''), CONCAT('Empresa ', emp.id)) AS nome_empresa
        FROM financeiro_extrato_bancario e
        LEFT JOIN empresas emp ON emp.id = e.empresa_id
        WHERE e.cbcontador = ?
          AND e.empresa_id <> ?
        GROUP BY e.empresa_id, nome_empresa
        ORDER BY qtd DESC
        LIMIT 1
    ");
    $stmtExtratoOutraEmpresa->execute([$cbcontador, $empresaId]);
    $extratoOutraEmpresa = $stmtExtratoOutraEmpresa->fetch(PDO::FETCH_ASSOC);

    if ($extratoOutraEmpresa) {
        return 'Ja existem extratos importados desta conta na ' .
            (string)$extratoOutraEmpresa['nome_empresa'] .
            '. A regra deve ser administrada pela empresa dona do extrato.';
    }

    return null;
}

function validarImportacaoContaExtrato(PDO $pdo, int $empresaId, int $cbcontador): void
{
    $regra = buscarRegraContaExtrato($pdo, $empresaId, $cbcontador);
    if (!$regra) {
        $conflitoDono = conflitoDonoContaExtrato($pdo, $empresaId, $cbcontador);
        if ($conflitoDono !== null) {
            throw new RuntimeException($conflitoDono);
        }

        return;
    }

    if (($regra['permitir_importacao'] ?? 'N') === 'S') {
        return;
    }

    if ((int)$regra['empresa_dona_extrato'] === $empresaId && (int)$regra['cbcontador_dona_extrato'] === $cbcontador) {
        return;
    }

    $nomeDona = trim((string)($regra['nome_empresa_dona'] ?? ''));
    if ($nomeDona === '') {
        $nomeDona = 'empresa ' . (int)$regra['empresa_dona_extrato'];
    }

    throw new RuntimeException(
        'Esta conta esta configurada para usar o extrato da ' . $nomeDona .
        '. Importe por essa empresa para evitar duplicidade entre empresas.'
    );
}

function normalizarTextoExtrato($valor): string
{
    return trim((string)$valor);
}

function normalizarDecimalExtrato(string $valor): float
{
    $valor = trim($valor);
    $valor = preg_replace('/[^\d,\.\-]/', '', $valor);

    if ($valor === '' || $valor === '-' || $valor === null) {
        return 0.0;
    }

    $temVirgula = strpos($valor, ',') !== false;
    $temPonto = strpos($valor, '.') !== false;

    if ($temVirgula && $temPonto) {
        $valor = str_replace('.', '', $valor);
        $valor = str_replace(',', '.', $valor);
    } elseif ($temVirgula) {
        $valor = str_replace(',', '.', $valor);
    }

    return is_numeric($valor) ? (float)$valor : 0.0;
}

function normalizarDataExtrato(string $valor): ?string
{
    $valor = trim($valor);
    if ($valor === '') {
        return null;
    }

    $formatos = ['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d', 'd/m/Y H:i:s', 'd/m/Y H:i', 'd/m/Y', 'd-m-Y'];
    foreach ($formatos as $formato) {
        $dt = DateTime::createFromFormat('!' . $formato, $valor);
        if ($dt instanceof DateTime) {
            return $dt->format('Y-m-d H:i:s');
        }
    }

    $timestamp = strtotime($valor);
    return $timestamp ? date('Y-m-d H:i:s', $timestamp) : null;
}

function gerarIdentificadorExtrato(int $empresaId, int $cbcontador, string $data, float $valor, string $tipo, string $historico, string $documento, string $identificadorOriginal = ''): string
{
    $base = $identificadorOriginal !== ''
        ? $identificadorOriginal
        : implode('|', [$empresaId, $cbcontador, date('Y-m-d H:i:s', strtotime($data)), number_format($valor, 4, '.', ''), $tipo, mb_strtolower($historico), mb_strtolower($documento)]);

    return sha1($base);
}

function gerarIdentificadorLinhaExtrato(int $empresaId, int $cbcontador, string $data, float $valor, string $tipo, string $historico, string $documento, string $identificadorOriginal = ''): string
{
    if ($identificadorOriginal !== '') {
        return sha1(implode('|', [
            $identificadorOriginal,
            date('Y-m-d H:i:s', strtotime($data)),
            $tipo,
            number_format($valor, 4, '.', ''),
            mb_strtolower(trim($historico)),
            mb_strtolower(trim($documento)),
        ]));
    }

    return gerarIdentificadorExtrato($empresaId, $cbcontador, $data, $valor, $tipo, $historico, $documento);
}

function gerarChaveNaturalExtrato(string $data, float $valor, string $tipo, string $historico, string $documento): string
{
    return implode('|', [
        date('Y-m-d', strtotime($data)),
        $tipo,
        number_format($valor, 4, '.', ''),
        mb_strtolower(trim($historico)),
        mb_strtolower(trim($documento)),
    ]);
}

function gerarIdentificadorNaturalExtrato(string $chaveNatural, int $ocorrenciaNatural): string
{
    return sha1('natural|' . $chaveNatural . '|' . max(1, $ocorrenciaNatural));
}

function gerarHashIdentificadorExternoExtrato(string $identificador, string $escopo = ''): ?string
{
    $identificador = mb_strtolower(trim($identificador));
    if ($identificador === '') {
        return null;
    }

    $escopo = mb_strtolower(trim($escopo));
    return sha1($escopo !== '' ? $escopo . '|' . $identificador : $identificador);
}

function detectarDelimitadorCsv(string $linha): string
{
    $delimitadores = [';', ',', "\t"];
    $melhor = ';';
    $maior = 0;

    foreach ($delimitadores as $delimitador) {
        $qtd = substr_count($linha, $delimitador);
        if ($qtd > $maior) {
            $maior = $qtd;
            $melhor = $delimitador;
        }
    }

    return $melhor;
}

function normalizarCabecalhoExtrato(string $valor): string
{
    $valor = mb_strtolower(trim($valor));
    $valor = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $valor) ?: $valor;
    return preg_replace('/[^a-z0-9]+/', '_', $valor);
}

function historicoCompoeSaldoExtrato(string $historico): bool
{
    return !in_array(normalizarCabecalhoExtrato($historico), [
        'saldo_anterior',
        'saldo_do_dia',
    ], true);
}

function buscarCampoExtrato(array $linha, array $nomes): string
{
    foreach ($nomes as $nome) {
        if (array_key_exists($nome, $linha) && trim((string)$linha[$nome]) !== '') {
            return (string)$linha[$nome];
        }
    }

    return '';
}

function analisarCsvMercadoPago(string $arquivo): ?array
{
    $handle = fopen($arquivo, 'r');
    if (!$handle) {
        return null;
    }

    $primeiraLinha = fgets($handle);
    if ($primeiraLinha === false) {
        fclose($handle);
        return null;
    }

    $primeiraLinha = preg_replace('/^\xEF\xBB\xBF/', '', $primeiraLinha);
    $delimitador = detectarDelimitadorCsv($primeiraLinha);
    rewind($handle);
    $registros = [];
    while (($campos = fgetcsv($handle, 0, $delimitador)) !== false) {
        $registros[] = $campos;
    }
    fclose($handle);

    $cabecalhoLancamentos = [
        'release_date',
        'transaction_type',
        'reference_id',
        'transaction_net_amount',
        'partial_balance',
    ];
    $indiceCabecalho = null;
    foreach ($registros as $indice => $registro) {
        $normalizado = array_map(static function ($valor) {
            return normalizarCabecalhoExtrato((string)$valor);
        }, $registro);
        if (array_slice($normalizado, 0, count($cabecalhoLancamentos)) === $cabecalhoLancamentos) {
            $indiceCabecalho = $indice;
            break;
        }
    }

    if ($indiceCabecalho === null) {
        return null;
    }

    $resumo = null;
    if (isset($registros[0], $registros[1])) {
        $cabecalhoResumo = array_map(static function ($valor) {
            return normalizarCabecalhoExtrato((string)$valor);
        }, $registros[0]);
        if (array_slice($cabecalhoResumo, 0, 4) === ['initial_balance', 'credits', 'debits', 'final_balance']) {
            $resumo = [
                'inicial' => normalizarDecimalExtrato((string)($registros[1][0] ?? '')),
                'creditos' => normalizarDecimalExtrato((string)($registros[1][1] ?? '')),
                'debitos' => normalizarDecimalExtrato((string)($registros[1][2] ?? '')),
                'final' => normalizarDecimalExtrato((string)($registros[1][3] ?? '')),
            ];
        }
    }

    $linhas = [];
    $saldoCalculado = $resumo['inicial'] ?? null;
    $totalCreditos = 0.0;
    $totalDebitos = 0.0;
    foreach (array_slice($registros, $indiceCabecalho + 1) as $indice => $registro) {
        if (count(array_filter($registro, static function ($valor) {
            return trim((string)$valor) !== '';
        })) === 0) {
            continue;
        }

        $data = normalizarDataExtrato((string)($registro[0] ?? ''));
        $historico = normalizarTextoExtrato($registro[1] ?? '');
        $referencia = normalizarTextoExtrato($registro[2] ?? '');
        $valorAssinado = normalizarDecimalExtrato((string)($registro[3] ?? ''));
        $saldoInformado = normalizarDecimalExtrato((string)($registro[4] ?? ''));

        if ($data === null || $referencia === '' || abs($valorAssinado) < 0.005) {
            throw new RuntimeException('Linha ' . ($indiceCabecalho + $indice + 2) . ' invalida no extrato Mercado Pago.');
        }

        if ($valorAssinado > 0) {
            $totalCreditos += $valorAssinado;
        } else {
            $totalDebitos += $valorAssinado;
        }

        if ($saldoCalculado !== null) {
            $saldoCalculado = round($saldoCalculado + $valorAssinado, 2);
            if (abs($saldoCalculado - $saldoInformado) > 0.01) {
                throw new RuntimeException('Saldo progressivo divergente na transacao Mercado Pago ' . $referencia . '.');
            }
        }

        $linhas[] = [
            'data_movimento' => $data,
            'historico' => $historico,
            'documento' => $referencia,
            'valor' => $valorAssinado,
            'tipo' => $valorAssinado >= 0 ? 'C' : 'D',
            'identificador' => 'mercado_pago:' . $referencia . ($valorAssinado >= 0 ? ':c' : ':d'),
            'referencia_mp_legada' => 'mercado_pago:' . $referencia,
        ];
    }

    if (!$linhas) {
        throw new RuntimeException('O arquivo do Mercado Pago nao possui lancamentos para importar. Verifique o periodo selecionado no banco.');
    }

    if ($resumo !== null) {
        $saldoResumo = round($resumo['inicial'] + $resumo['creditos'] + $resumo['debitos'], 2);
        if (abs($saldoResumo - $resumo['final']) > 0.01
            || abs(round($totalCreditos, 2) - round($resumo['creditos'], 2)) > 0.01
            || abs(round($totalDebitos, 2) - round($resumo['debitos'], 2)) > 0.01
            || abs(round((float)$saldoCalculado, 2) - round($resumo['final'], 2)) > 0.01) {
            throw new RuntimeException('Os totais do extrato Mercado Pago nao conferem com o resumo do arquivo.');
        }
    }

    return ['linhas' => $linhas, 'resumo' => $resumo];
}

// O Pix e sua devolucao compartilham a referencia. O hash antigo so vale para o mesmo sentido.
function preservarIdentificadoresMercadoPago(PDO $pdo, int $empresa, int $conta, array $linhas): array
{
    $indices = [];
    foreach ($linhas as $i => $linha) {
        if (isset($linha['referencia_mp_legada'])) {
            $indices[sha1($linha['referencia_mp_legada'])][$linha['tipo']][] = $i;
        }
    }
    foreach (array_chunk(array_keys($indices), 500) as $hashes) {
        $marcas = implode(',', array_fill(0, count($hashes), '?'));
        $stmt = $pdo->prepare("SELECT identificador_banco, tipo FROM financeiro_extrato_bancario
            WHERE empresa_id = ? AND cbcontador = ? AND identificador_banco IN ($marcas)");
        $stmt->execute(array_merge([$empresa, $conta], $hashes));
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            foreach ($indices[$r['identificador_banco']][$r['tipo']] ?? [] as $i) {
                $linhas[$i]['identificador'] = $linhas[$i]['referencia_mp_legada'];
            }
        }
    }
    return $linhas;
}

function lerCsvExtrato(string $arquivo): array
{
    $mercadoPago = analisarCsvMercadoPago($arquivo);
    if ($mercadoPago !== null) {
        return $mercadoPago['linhas'];
    }

    $handle = fopen($arquivo, 'r');
    if (!$handle) {
        return [];
    }

    $primeiraLinha = fgets($handle);
    if ($primeiraLinha === false) {
        fclose($handle);
        return [];
    }

    $primeiraLinha = preg_replace('/^\xEF\xBB\xBF/', '', $primeiraLinha);
    $delimitador = detectarDelimitadorCsv($primeiraLinha);
    $cabecalhos = array_map('normalizarCabecalhoExtrato', str_getcsv($primeiraLinha, $delimitador));
    $linhas = [];

    while (($dados = fgetcsv($handle, 0, $delimitador)) !== false) {
        if (count(array_filter($dados, static function ($v) {
            return trim((string)$v) !== '';
        })) === 0) {
            continue;
        }

        $linha = [];
        foreach ($cabecalhos as $idx => $cabecalho) {
            $linha[$cabecalho] = $dados[$idx] ?? '';
        }

        $tipoTexto = normalizarTextoExtrato(buscarCampoExtrato($linha, ['tipo', 'd_c', 'dc', 'debito_credito', 'entrada_saida']));
        $descricaoTexto = normalizarTextoExtrato(buscarCampoExtrato($linha, ['historico', 'descricao', 'descricao_lancamento', 'memo', 'titulo']));
        $historicoTexto = $descricaoTexto;
        if ($tipoTexto !== '' && !in_array(strtoupper(substr($tipoTexto, 0, 1)), ['C', 'D'], true)) {
            $historicoTexto = trim($tipoTexto . ($descricaoTexto !== '' ? ' - ' . $descricaoTexto : ''));
        }

        $linhas[] = [
            'data_movimento' => normalizarDataExtrato(buscarCampoExtrato($linha, ['data', 'data_movimento', 'dtmov', 'lancamento', 'data_lancamento'])),
            'historico' => $historicoTexto,
            'documento' => normalizarTextoExtrato(buscarCampoExtrato($linha, ['documento', 'doc', 'numero_documento', 'numdoc', 'identificador'])),
            'valor' => normalizarDecimalExtrato(buscarCampoExtrato($linha, ['valor', 'valor_movimento', 'valormov', 'amount'])),
            'tipo' => strtoupper(substr($tipoTexto, 0, 1)),
            'identificador' => normalizarTextoExtrato(buscarCampoExtrato($linha, ['id', 'identificador', 'nsu', 'fitid', 'codigo_da_transacao', 'codigo_transacao', 'codigo'])),
        ];
    }

    fclose($handle);
    return $linhas;
}

function lerOfxExtrato(string $arquivo): array
{
    $conteudo = file_get_contents($arquivo);
    if ($conteudo === false) {
        return [];
    }
    $conteudoUtf8 = @mb_convert_encoding($conteudo, 'UTF-8', 'Windows-1252, ISO-8859-1, UTF-8');
    if (is_string($conteudoUtf8) && $conteudoUtf8 !== '') {
        $conteudo = $conteudoUtf8;
    }

    $instituicao = '';
    if (preg_match('/<ORG>([^<\r\n]+)/i', $conteudo, $instituicaoMatch)) {
        $instituicao = normalizarCabecalhoExtrato($instituicaoMatch[1]);
    }
    $bancoDoBrasil = $instituicao === 'banco_do_brasil';
    $codigoBanco = '';
    if (preg_match('/<BANKID>([^<\r\n]+)/i', $conteudo, $codigoBancoMatch)) {
        $codigoBanco = trim($codigoBancoMatch[1]);
    }
    $sicoob = $instituicao === 'banco_cooperativo_do_brasil' || $codigoBanco === '756';
    $contaOfx = '';
    if (preg_match('/<ACCTID>([^<\r\n]+)/i', $conteudo, $contaOfxMatch)) {
        $contaOfx = trim($contaOfxMatch[1]);
    }
    $escopoIdentificador = $sicoob ? implode('|', ['sicoob', $codigoBanco, $contaOfx]) : '';
    if ($codigoBanco === '077' && $contaOfx !== '') {
        $escopoIdentificador = implode('|', ['inter', $codigoBanco, $contaOfx]);
    }

    preg_match_all('/<STMTTRN>(.*?)<\/STMTTRN>/is', $conteudo, $matches);
    $linhas = [];

    foreach ($matches[1] as $bloco) {
        $capturar = static function (string $tag) use ($bloco): string {
            if (preg_match('/<' . preg_quote($tag, '/') . '>([^<\r\n]+)/i', $bloco, $m)) {
                return trim($m[1]);
            }
            return '';
        };

        $valor = normalizarDecimalExtrato($capturar('TRNAMT'));
        $tipoOfx = strtoupper($capturar('TRNTYPE'));
        if ($sicoob && $tipoOfx === 'OTHER') {
            continue;
        }
        $nome = $capturar('NAME');
        $memo = $capturar('MEMO');
        if ($bancoDoBrasil && in_array('saldo_anterior', [
            normalizarCabecalhoExtrato($nome),
            normalizarCabecalhoExtrato($memo),
        ], true)) {
            continue;
        }
        $dataRaw = $capturar('DTPOSTED');
        $data = null;
        if (preg_match('/^(\d{4})(\d{2})(\d{2})(?:(\d{2})(\d{2})(\d{2}))?/', $dataRaw, $dataPartes)) {
            $data = sprintf(
                '%s-%s-%s %s:%s:%s',
                $dataPartes[1],
                $dataPartes[2],
                $dataPartes[3],
                $dataPartes[4] ?? '00',
                $dataPartes[5] ?? '00',
                $dataPartes[6] ?? '00'
            );
        }

        $linhas[] = [
            'data_movimento' => $data,
            'historico' => normalizarTextoExtrato($memo ?: $nome),
            'documento' => normalizarTextoExtrato($capturar('CHECKNUM') ?: $capturar('REFNUM')),
            'valor' => $valor,
            'tipo' => in_array($tipoOfx, ['CREDIT', 'DEP', 'DIRECTDEP', 'INT', 'IN'], true) ? 'C' : 'D',
            // O Sicoob renumera o FITID quando novos lancamentos entram no mesmo dia/valor.
            // A chave natural com ocorrencia preserva os repetidos reais sem perder movimentos novos.
            'identificador' => $sicoob ? '' : normalizarTextoExtrato($capturar('FITID')),
            'identificador_escopo' => $escopoIdentificador,
        ];
    }

    return $linhas;
}

function validarContaOfxConhecida(string $arquivo, int $empresaId, int $cbcontador): void
{
    $conteudo = file_get_contents($arquivo);
    if ($conteudo === false) {
        throw new RuntimeException('Nao foi possivel ler o arquivo OFX.');
    }
    $codigoBanco = preg_match('/<BANKID>([^<\r\n]+)/i', $conteudo, $banco)
        ? trim($banco[1])
        : '';

    $contasBB = [29 => '1497456', 30 => '1497472'];
    $destinoBB = $empresaId === 1 && isset($contasBB[$cbcontador]);
    if ($destinoBB || preg_match('/<BANKID>\s*0*1\s*(?=<|$)/im', $conteudo)) {
        $blocos = [];
        preg_match_all('/<BANKACCTFROM\s*>(.*?)<\/BANKACCTFROM\s*>/is', $conteudo, $blocos);
        if (count($blocos[1]) !== 1 || substr_count(strtoupper($conteudo), '<BANKACCTFROM>') > 1) {
            throw new RuntimeException('OFX sem uma unica conta de origem identificavel.');
        }
        $identidade = [];
        foreach (['BANKID', 'BRANCHID', 'ACCTID'] as $tag) {
            preg_match_all('/<' . $tag . '>([^<\r\n]+)/i', $blocos[1][0], $valores);
            $valor = count($valores[1]) === 1 ? trim($valores[1][0]) : '';
            if (!preg_match('/^[0-9]+(?:-[0-9Xx])?$/D', $valor)) {
                throw new RuntimeException('Identificacao bancaria incompleta ou ambigua no OFX: ' . $tag);
            }
            $identidade[$tag] = strtoupper(str_replace('-', '', $valor));
        }
        $bancoBB = ltrim($identidade['BANKID'], '0') === '1';
        $agenciaBB = ltrim($identidade['BRANCHID'], '0') === '3727';
        $dona = array_search(ltrim($identidade['ACCTID'], '0'), $contasBB, true);
        if ($destinoBB && (!$bancoBB || !$agenciaBB || $dona !== $cbcontador)) {
            throw new RuntimeException('Banco, agencia ou numero da conta do OFX nao corresponde a conta selecionada.');
        }
        if (!$destinoBB && $bancoBB && $agenciaBB && $dona !== false) {
            throw new RuntimeException('O arquivo pertence a outra conta. Confira a empresa e a conta selecionadas.');
        }
    }

    if ($empresaId === 1 && $cbcontador === 15) {
        if ($codigoBanco !== '290') {
            throw new RuntimeException('A conta 15 aceita somente o extrato OFX do PagSeguro (banco 290).');
        }
        if (!preg_match('/<ACCTID>([^<\r\n]+)/i', $conteudo, $contaPagseguro)) {
            throw new RuntimeException('O arquivo PagSeguro nao informa o numero da conta.');
        }
        if (preg_replace('/\D/', '', $contaPagseguro[1]) !== '516790532') {
            throw new RuntimeException('O extrato PagSeguro pertence a conta ' . trim($contaPagseguro[1]) . ', diferente da conta 15.');
        }
        return;
    }

    if ($codigoBanco === '') {
        return;
    }

    if ($codigoBanco === '290'
        && preg_match('/<ACCTID>([^<\r\n]+)/i', $conteudo, $contaPagseguro)
        && preg_replace('/\D/', '', $contaPagseguro[1]) === '516790532') {
        throw new RuntimeException('Este extrato PagSeguro pertence a empresa 1, conta 15. Selecione essa conta para importar.');
    }

    if ($codigoBanco !== '756') {
        return;
    }
    if (!preg_match('/<ACCTID>([^<\r\n]+)/i', $conteudo, $conta)) {
        throw new RuntimeException('O arquivo Sicoob nao informa o numero da conta.');
    }

    $contasConhecidas = [1 => [18 => '36277-8', 22 => '10000157-2']];
    $contaArquivo = preg_replace('/\D/', '', $conta[1]);
    $contaEsperada = $contasConhecidas[$empresaId][$cbcontador] ?? null;
    if ($contaEsperada !== null && $contaArquivo !== preg_replace('/\D/', '', $contaEsperada)) {
        throw new RuntimeException('O extrato Sicoob pertence a conta ' . trim($conta[1]) . ', diferente da conta selecionada.');
    }
    if ($contaEsperada === null && isset($contasConhecidas[$empresaId])) {
        foreach ($contasConhecidas[$empresaId] as $outraConta => $numero) {
            if ($contaArquivo === preg_replace('/\D/', '', $numero)) {
                throw new RuntimeException('O extrato Sicoob pertence a conta ' . $outraConta . '. Selecione essa conta para importar.');
            }
        }
    }
}

function pastaInterExtratoEmpresa(int $empresaId): string
{
    $base = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'inter_extrato_config';
    $pasta = $base . DIRECTORY_SEPARATOR . 'empresa_' . $empresaId;

    if (!is_dir($base)) {
        mkdir($base, 0755, true);
    }

    $index = $base . DIRECTORY_SEPARATOR . 'index.php';
    if (!is_file($index)) {
        file_put_contents($index, "<?php\nhttp_response_code(403);\nexit;\n");
    }

    if (!is_dir($pasta)) {
        mkdir($pasta, 0755, true);
    }

    $indexEmpresa = $pasta . DIRECTORY_SEPARATOR . 'index.php';
    if (!is_file($indexEmpresa)) {
        file_put_contents($indexEmpresa, "<?php\nhttp_response_code(403);\nexit;\n");
    }

    return $pasta;
}

function nomeSeguroInterExtrato(string $nome): string
{
    $nome = preg_replace('/[^a-zA-Z0-9._-]+/', '_', basename($nome));
    return trim($nome, '._') ?: ('arquivo_' . date('YmdHis'));
}

function salvarUploadInterExtrato(array $arquivo, int $empresaId, string $prefixo): ?string
{
    if (($arquivo['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if (($arquivo['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Erro ao receber arquivo ' . $prefixo . '.');
    }

    $extensao = strtolower(pathinfo((string)$arquivo['name'], PATHINFO_EXTENSION));
    if (!in_array($extensao, ['crt', 'pem', 'cer', 'key', 'p12', 'pfx'], true)) {
        throw new RuntimeException('Arquivo ' . $prefixo . ' invalido. Use crt, pem, cer, key, p12 ou pfx.');
    }

    $destino = pastaInterExtratoEmpresa($empresaId) . DIRECTORY_SEPARATOR . $prefixo . '_' . date('YmdHis') . '_' . nomeSeguroInterExtrato((string)$arquivo['name']);
    if (!move_uploaded_file((string)$arquivo['tmp_name'], $destino)) {
        throw new RuntimeException('Nao foi possivel salvar arquivo ' . $prefixo . '.');
    }

    return $destino;
}

function salvarZipInterExtrato(array $arquivo, int $empresaId): array
{
    if (($arquivo['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [];
    }

    if (($arquivo['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Erro ao receber ZIP do Inter Extrato.');
    }

    if (strtolower(pathinfo((string)$arquivo['name'], PATHINFO_EXTENSION)) !== 'zip') {
        throw new RuntimeException('O pacote do Inter precisa ser um arquivo .zip.');
    }

    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Extensao ZipArchive nao esta habilitada no PHP. Envie certificado e chave separadamente.');
    }

    $resultado = [];
    $zip = new ZipArchive();
    if ($zip->open((string)$arquivo['tmp_name']) !== true) {
        throw new RuntimeException('Nao foi possivel abrir o ZIP do Inter Extrato.');
    }

    $pasta = pastaInterExtratoEmpresa($empresaId);
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $nome = $zip->getNameIndex($i);
        $ext = strtolower(pathinfo($nome, PATHINFO_EXTENSION));
        if (!in_array($ext, ['crt', 'pem', 'cer', 'key', 'p12', 'pfx'], true)) {
            continue;
        }

        $conteudo = $zip->getFromIndex($i);
        if ($conteudo === false || $conteudo === '') {
            continue;
        }

        $prefixo = $ext === 'key' ? 'key' : 'cert';
        $destino = $pasta . DIRECTORY_SEPARATOR . $prefixo . '_' . date('YmdHis') . '_' . nomeSeguroInterExtrato($nome);
        file_put_contents($destino, $conteudo);

        if ($prefixo === 'key') {
            $resultado['key_path'] = $destino;
        } else {
            $resultado['cert_path'] = $destino;
        }
    }

    $zip->close();

    if (empty($resultado['cert_path'])) {
        throw new RuntimeException('Nenhum certificado foi encontrado dentro do ZIP do Inter Extrato.');
    }

    return $resultado;
}

function importarLinhasExtratoBanco(PDO $pdo, int $empresaId, int $usuarioId, int $cbcontador, array $linhas, string $origem, ?string $arquivoSalvo = null): array
{
    if ($cbcontador <= 0) {
        throw new RuntimeException('Selecione a conta antes de importar o extrato.');
    }

    validarImportacaoContaExtrato($pdo, $empresaId, $cbcontador);

    $stmtImp = $pdo->prepare("
        INSERT INTO financeiro_extratos_importacoes
            (empresa_id, cbcontador, nome_arquivo, arquivo_salvo, formato, total_linhas, usuario_id)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    $stmtImp->execute([$empresaId, $cbcontador, $origem, $arquivoSalvo, $origem, count($linhas), $usuarioId]);
    $importacaoId = (int)$pdo->lastInsertId();

    $linhas = preservarIdentificadoresMercadoPago($pdo, $empresaId, $cbcontador, $linhas);
    $registrosImportacao = [];
    $identificadoresConsulta = [];
    $identificadoresExternosConsulta = [];
    $datasImportacao = [];
    $ocorrenciasNaturaisImportacao = [];
    foreach ($linhas as $linha) {
        if (empty($linha['data_movimento'])
            || (float)$linha['valor'] == 0.0
            || !historicoCompoeSaldoExtrato((string)($linha['historico'] ?? ''))) {
            continue;
        }

        $valor = abs((float)$linha['valor']);
        $tipo = in_array($linha['tipo'], ['C', 'D'], true)
            ? $linha['tipo']
            : (((float)$linha['valor'] >= 0) ? 'C' : 'D');
        $historicoLinha = (string)$linha['historico'];
        $documentoLinha = (string)$linha['documento'];
        $chaveNatural = gerarChaveNaturalExtrato((string)$linha['data_movimento'], $valor, $tipo, $historicoLinha, $documentoLinha);
        $ocorrenciasNaturaisImportacao[$chaveNatural] = ($ocorrenciasNaturaisImportacao[$chaveNatural] ?? 0) + 1;
        $ocorrenciaNatural = $ocorrenciasNaturaisImportacao[$chaveNatural];
        $datasImportacao[date('Y-m-d', strtotime((string)$linha['data_movimento']))] = true;
        $identificadorOriginal = (string)$linha['identificador'];
        $escopoIdentificador = (string)($linha['identificador_escopo'] ?? '');
        $identificadorEscopado = $identificadorOriginal !== '' && $escopoIdentificador !== ''
            ? $escopoIdentificador . '|' . $identificadorOriginal
            : $identificadorOriginal;
        $identificadorExternoHash = gerarHashIdentificadorExternoExtrato(
            $identificadorOriginal,
            $escopoIdentificador
        );
        $identificadorNatural = gerarIdentificadorNaturalExtrato($chaveNatural, $ocorrenciaNatural);
        $identificador = $identificadorOriginal !== ''
            ? gerarIdentificadorExtrato($empresaId, $cbcontador, (string)$linha['data_movimento'], $valor, $tipo, $historicoLinha, $documentoLinha, $identificadorEscopado)
            : $identificadorNatural;
        $identificadoresLinha = [$identificador, $identificadorNatural];
        if ($identificadorOriginal !== '') {
            if ($identificadorEscopado !== $identificadorOriginal) {
                $identificadoresLinha[] = gerarIdentificadorExtrato($empresaId, $cbcontador, (string)$linha['data_movimento'], $valor, $tipo, $historicoLinha, $documentoLinha, $identificadorOriginal);
            }
            $identificadoresLinha[] = gerarIdentificadorLinhaExtrato(
                $empresaId,
                $cbcontador,
                (string)$linha['data_movimento'],
                $valor,
                $tipo,
                $historicoLinha,
                $documentoLinha,
                $identificadorOriginal
            );
            $identificadoresLinha[] = gerarIdentificadorExtrato(
                $empresaId,
                $cbcontador,
                (string)$linha['data_movimento'],
                $valor,
                $tipo,
                $historicoLinha,
                $documentoLinha
            );
        }

        $registrosImportacao[$identificador] = [
            'dados' => [
                $empresaId,
                $cbcontador,
                $importacaoId,
                $linha['data_movimento'],
                mb_substr($historicoLinha, 0, 500),
                mb_substr($documentoLinha, 0, 120),
                $tipo,
                $valor,
                $identificador,
                $identificadorExternoHash,
            ],
            'identificadores' => $identificadoresLinha,
            'chave_natural' => $chaveNatural,
            'ocorrencia_natural' => $ocorrenciaNatural,
            'tem_identificador_externo' => $identificadorOriginal !== '',
            'identificador_externo_hash' => $identificadorExternoHash,
        ];
        if ($identificadorExternoHash !== null) {
            $identificadoresExternosConsulta[$identificadorExternoHash] = true;
        }
        foreach ($identificadoresLinha as $identificadorConsulta) {
            $identificadoresConsulta[$identificadorConsulta] = true;
        }
    }

    $identificadoresExternosExistentes = [];
    foreach (array_chunk(array_keys($identificadoresExternosConsulta), 500) as $loteHashes) {
        $placeholders = implode(',', array_fill(0, count($loteHashes), '?'));
        $stmtExternos = $pdo->prepare("
            SELECT identificador_externo_hash
            FROM financeiro_extrato_bancario
            WHERE empresa_id = ?
              AND cbcontador = ?
              AND identificador_externo_hash IN ({$placeholders})
        ");
        $stmtExternos->execute(array_merge([$empresaId, $cbcontador], $loteHashes));
        foreach ($stmtExternos->fetchAll(PDO::FETCH_COLUMN) as $hashExistente) {
            $identificadoresExternosExistentes[(string)$hashExistente] = true;
        }
    }

    $identificadoresExistentes = [];
    foreach (array_chunk(array_keys($identificadoresConsulta), 500) as $loteIdentificadores) {
        if (empty($loteIdentificadores)) {
            continue;
        }

        $placeholders = implode(',', array_fill(0, count($loteIdentificadores), '?'));
        $stmtExistentes = $pdo->prepare("
            SELECT identificador_banco
            FROM financeiro_extrato_bancario
            WHERE empresa_id = ?
              AND cbcontador = ?
              AND identificador_banco IN ({$placeholders})
        ");
        $stmtExistentes->execute(array_merge([$empresaId, $cbcontador], $loteIdentificadores));

        foreach ($stmtExistentes->fetchAll(PDO::FETCH_COLUMN) as $identificadorExistente) {
            $identificadoresExistentes[(string)$identificadorExistente] = true;
        }
    }

    $chavesNaturaisExistentes = [];
    if (!empty($datasImportacao)) {
        $datas = array_keys($datasImportacao);
        sort($datas);
        $dataInicial = $datas[0] . ' 00:00:00';
        $dataFinal = end($datas) . ' 23:59:59';
        $stmtNaturais = $pdo->prepare("
            SELECT data_movimento, tipo, valor, historico, documento, COUNT(*) AS qtd
            FROM financeiro_extrato_bancario
            WHERE empresa_id = ?
              AND cbcontador = ?
              AND data_movimento BETWEEN ? AND ?
            GROUP BY DATE(data_movimento), tipo, valor, LOWER(TRIM(historico)), LOWER(TRIM(documento))
        ");
        $stmtNaturais->execute([$empresaId, $cbcontador, $dataInicial, $dataFinal]);

        foreach ($stmtNaturais->fetchAll(PDO::FETCH_ASSOC) as $registroExistente) {
            $chavesNaturaisExistentes[gerarChaveNaturalExtrato(
                (string)$registroExistente['data_movimento'],
                (float)$registroExistente['valor'],
                (string)$registroExistente['tipo'],
                (string)$registroExistente['historico'],
                (string)$registroExistente['documento']
            )] = (int)$registroExistente['qtd'];
        }
    }

    $registrosNovos = [];
    foreach ($registrosImportacao as $identificador => $registroImportacao) {
        $existe = false;
        foreach ($registroImportacao['identificadores'] as $identificadorConsulta) {
            if (isset($identificadoresExistentes[$identificadorConsulta])) {
                $existe = true;
                break;
            }
        }

        $qtdNaturalExistente = (int)($chavesNaturaisExistentes[$registroImportacao['chave_natural']] ?? 0);
        $existePorChaveNatural = $qtdNaturalExistente >= (int)$registroImportacao['ocorrencia_natural'];
        $hashExterno = $registroImportacao['identificador_externo_hash'];
        $existeNaConta = $hashExterno !== null && isset($identificadoresExternosExistentes[$hashExterno]);

        if (!$existe && !$existePorChaveNatural && !$existeNaConta) {
            $registrosNovos[] = $registroImportacao['dados'];
            $chavesNaturaisExistentes[$registroImportacao['chave_natural']] = max($qtdNaturalExistente, (int)$registroImportacao['ocorrencia_natural']);
            if ($hashExterno !== null) {
                $identificadoresExternosExistentes[$hashExterno] = true;
            }
        }
    }

    $importados = 0;
    foreach (array_chunk($registrosNovos, 300) as $loteRegistros) {
        if (empty($loteRegistros)) {
            continue;
        }

        $placeholders = implode(',', array_fill(0, count($loteRegistros), '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'));
        $valoresInsert = [];
        foreach ($loteRegistros as $registroNovo) {
            array_push($valoresInsert, ...$registroNovo);
        }

        $stmtIns = $pdo->prepare("
            INSERT IGNORE INTO financeiro_extrato_bancario
                (empresa_id, cbcontador, importacao_id, data_movimento, historico, documento, tipo, valor, identificador_banco, identificador_externo_hash)
            VALUES {$placeholders}
        ");
        $stmtIns->execute($valoresInsert);
        $importados += $stmtIns->rowCount();
    }

    $duplicados = count($registrosImportacao) - $importados;
    $pdo->prepare("
        UPDATE financeiro_extratos_importacoes
        SET total_importado = ?, total_duplicado = ?
        WHERE id = ?
    ")->execute([$importados, $duplicados, $importacaoId]);

    return [
        'importados' => $importados,
        'duplicados' => $duplicados,
        'lidos' => count($registrosImportacao),
    ];
}

function conciliarExtratoComMovimento(PDO $pdo, int $empresaId, int $empresaExtratoId, int $cbcontadorSistema, int $usuarioId, int $extratoId, int $movcontador, string $tipoMatch = 'manual'): int
{
    if ($extratoId <= 0 || $movcontador <= 0) {
        throw new RuntimeException('Informe um match valido para conciliar.');
    }

    $stmtExtratoManual = $pdo->prepare("
        SELECT id, empresa_id, cbcontador, tipo, valor, conciliado, bnc001_movcontador
        FROM financeiro_extrato_bancario
        WHERE id = ?
          AND empresa_id = ?
        FOR UPDATE
    ");
    $stmtExtratoManual->execute([$extratoId, $empresaExtratoId]);
    $extratoManual = $stmtExtratoManual->fetch(PDO::FETCH_ASSOC);

    $stmtMovManual = $pdo->prepare("
        SELECT MOVCONTADOR, EMPRESA, CBCONTADOR, TIPOMOV, VALORMOV
        FROM armazem_bnc001
        WHERE MOVCONTADOR = ?
          AND EMPRESA = ?
          AND COALESCE(deletado, 'N') <> 'S'
        FOR UPDATE
    ");
    $stmtMovManual->execute([$movcontador, $empresaId]);
    $movManual = $stmtMovManual->fetch(PDO::FETCH_ASSOC);

    if (!$extratoManual || !$movManual) {
        throw new RuntimeException('Lancamento nao encontrado para esta empresa.');
    }

    if (($extratoManual['conciliado'] ?? 'N') === 'S' || !empty($extratoManual['bnc001_movcontador'])) {
        return 0;
    }

    if ($cbcontadorSistema > 0 && (int)$movManual['CBCONTADOR'] !== $cbcontadorSistema) {
        throw new RuntimeException('A conta bancaria do sistema nao confere com a conta selecionada.');
    }

    if ((string)$extratoManual['tipo'] !== (string)$movManual['TIPOMOV']) {
        throw new RuntimeException('O D/C do extrato e do sistema nao confere.');
    }

    if (abs(abs((float)$extratoManual['valor']) - abs((float)$movManual['VALORMOV'])) >= 0.01) {
        throw new RuntimeException('O valor do extrato e do sistema nao confere.');
    }

    $stmtMovJaConciliado = $pdo->prepare("
        SELECT COUNT(*)
        FROM financeiro_extrato_bancario
        WHERE bnc001_empresa = ?
          AND bnc001_movcontador = ?
          AND conciliado = 'S'
    ");
    $stmtMovJaConciliado->execute([$empresaId, $movcontador]);

    if ((int)$stmtMovJaConciliado->fetchColumn() > 0) {
        throw new RuntimeException('Este lancamento do sistema ja esta conciliado com outro extrato.');
    }

    $stmtUpdateManual = $pdo->prepare("
        UPDATE financeiro_extrato_bancario
        SET conciliado = 'S',
            bnc001_empresa = ?,
            bnc001_movcontador = ?
        WHERE id = ?
          AND empresa_id = ?
          AND conciliado = 'N'
          AND bnc001_movcontador IS NULL
    ");
    $stmtUpdateManual->execute([$empresaId, $movcontador, $extratoId, $empresaExtratoId]);

    if ($stmtUpdateManual->rowCount() <= 0) {
        return 0;
    }

    $stmtLogManual = $pdo->prepare("
        INSERT INTO financeiro_extrato_conciliacoes_log
            (empresa_id, cbcontador, extrato_id, movcontador, tipo_match, usuario_id)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $stmtLogManual->execute([$empresaId, (int)$movManual['CBCONTADOR'], $extratoId, $movcontador, $tipoMatch, $usuarioId]);

    return 1;
}

function proximoMovcontadorExtratoBanco(PDO $pdo): int
{
    $stmt = $pdo->query("SELECT COALESCE(MAX(MOVCONTADOR), 0) + 1 FROM armazem_bnc001");
    return (int)$stmt->fetchColumn();
}

function inverterTipomovExtratoBanco(string $tipomov): string
{
    return strtoupper($tipomov) === 'D' ? 'C' : 'D';
}

const LIMITE_COMPLEMENTO_HISTORICO_EXTRATO = 150;

function complementoHistoricoExtratoBanco($valor): string
{
    if (!is_string($valor) || !mb_check_encoding($valor, 'UTF-8')) {
        throw new RuntimeException('Complemento do historico invalido.');
    }
    $complemento = trim($valor);
    if (mb_strlen($complemento, 'UTF-8') > LIMITE_COMPLEMENTO_HISTORICO_EXTRATO) {
        throw new RuntimeException('O complemento do historico permite ate ' . LIMITE_COMPLEMENTO_HISTORICO_EXTRATO . ' caracteres.');
    }
    return $complemento === '' ? '' : ' - ' . $complemento;
}

function lancarExtratosSelecionadosNoBnc(PDO $pdo, int $empresaId, int $empresaExtratoId, int $usuarioId, array $extratoIds, int $cbcontador, int $tipoes, int $contrapCbcontadorInformado, string $complementoHistorico): int
{
    $extratoIds = array_values(array_unique(array_filter(array_map('intval', $extratoIds))));
    if (!$extratoIds) {
        throw new RuntimeException('Selecione ao menos um lancamento do extrato.');
    }
    if ($empresaId !== 2) {
        throw new RuntimeException('Lancamento rapido no BNC001 disponivel somente para a empresa 2.');
    }
    if ($cbcontador <= 0) {
        throw new RuntimeException('Informe a conta para lancar no BNC001.');
    }
    if ($tipoes <= 0) {
        throw new RuntimeException('Informe o TIPOES para lancar no BNC001.');
    }

    $stmtConta = $pdo->prepare("
        SELECT CBCONTADOR
        FROM armazem_bnc002
        WHERE EMPRESA = ?
          AND CBCONTADOR = ?
          AND COALESCE(excluido_firebird, 'N') <> 'S'
          AND COALESCE(CONTABLOQUEADA, 'N') <> 'S'
        LIMIT 1
    ");
    $stmtConta->execute([$empresaId, $cbcontador]);
    if (!$stmtConta->fetchColumn()) {
        throw new RuntimeException('Conta BNC002 invalida para a empresa 2.');
    }

    $stmtTipo = $pdo->prepare("
        SELECT ESCONTADOR, DESCES, TIPOMOV, CONTRAP_TIPOES, CONTRAP_TIPOMOV, CONTRAP_CBCONTADOR
        FROM armazem_bnc005
        WHERE EMPRESA = ?
          AND ESCONTADOR = ?
          AND COALESCE(REGDISAB, 'N') <> 'S'
        LIMIT 1
    ");
    $stmtTipo->execute([$empresaId, $tipoes]);
    $tipo = $stmtTipo->fetch(PDO::FETCH_ASSOC);
    if (!$tipo || !in_array(strtoupper((string)$tipo['TIPOMOV']), ['D', 'C'], true)) {
        throw new RuntimeException('TIPOES invalido ou sem D/C configurado.');
    }

    $tipomov = strtoupper((string)$tipo['TIPOMOV']);
    $contrapTipoes = !empty($tipo['CONTRAP_TIPOES']) ? (int)$tipo['CONTRAP_TIPOES'] : 0;
    $contrapCbcontador = $contrapTipoes > 0 ? (int)($tipo['CONTRAP_CBCONTADOR'] ?? 0) : 0;
    if ($contrapTipoes > 0 && $contrapCbcontador <= 0 && $contrapCbcontadorInformado > 0) {
        $contrapCbcontador = $contrapCbcontadorInformado;
    }
    $contrapTipomov = $contrapTipoes > 0 ? strtoupper((string)($tipo['CONTRAP_TIPOMOV'] ?: inverterTipomovExtratoBanco($tipomov))) : '';

    if ($contrapTipoes > 0) {
        if ($contrapCbcontador <= 0) {
            throw new RuntimeException('O TIPOES exige contrapartida. Informe a conta da contrapartida para lancar.');
        }
        $stmtConta->execute([$empresaId, $contrapCbcontador]);
        if (!$stmtConta->fetchColumn()) {
            throw new RuntimeException('Conta de contrapartida invalida para o TIPOES informado.');
        }
        $stmtTipo->execute([$empresaId, $contrapTipoes]);
        if (!$stmtTipo->fetch(PDO::FETCH_ASSOC)) {
            throw new RuntimeException('TIPOES de contrapartida nao encontrado.');
        }
    }

    $placeholders = implode(',', array_fill(0, count($extratoIds), '?'));
    $stmtExtratos = $pdo->prepare("
        SELECT id, empresa_id, cbcontador, data_movimento, historico, documento, tipo, valor, recebimento_id, conciliado, bnc001_movcontador
        FROM financeiro_extrato_bancario
        WHERE empresa_id = ?
          AND id IN ($placeholders)
        FOR UPDATE
    ");

    $pdo->beginTransaction();
    try {
        $stmtExtratos->execute(array_merge([$empresaExtratoId], $extratoIds));
        $extratos = $stmtExtratos->fetchAll(PDO::FETCH_ASSOC);
        if (count($extratos) !== count($extratoIds)) {
            throw new RuntimeException('Um ou mais lancamentos do extrato nao foram encontrados.');
        }

        $criados = 0;
        $stmtBnc = $pdo->prepare("
            INSERT INTO armazem_bnc001 (
                EMPRESA, MOVCONTADOR, DTMOV, NUMDOC, CBCONTADOR, TIPOES, TIPOMOV,
                HISTMOV, VALORMOV, TIPODOCORIGEM, NUMDOCORIGEM, CONTRAPARTIDA, ORIGEMCPART,
                USERBNCLANC, DTLANC, DTPROCESSADO, REGSTAMP, deletado
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?, ?, ?, 'EXTRATO_BANCARIO', ?, ?, ?, ?, NOW(), NOW(), NOW(), 'N'
            )
        ");
        $stmtVincular = $pdo->prepare("
            UPDATE financeiro_extrato_bancario
            SET conciliado = 'S',
                bnc001_empresa = ?,
                bnc001_movcontador = ?
            WHERE id = ?
              AND empresa_id = ?
              AND conciliado = 'N'
              AND bnc001_movcontador IS NULL
        ");
        $stmtLog = $pdo->prepare("
            INSERT INTO financeiro_extrato_conciliacoes_log
                (empresa_id, cbcontador, extrato_id, movcontador, tipo_match, usuario_id)
            VALUES (?, ?, ?, ?, ?, ?)
        ");

        foreach ($extratos as $extrato) {
            if (($extrato['conciliado'] ?? 'N') === 'S' || !empty($extrato['bnc001_movcontador'])) {
                throw new RuntimeException('Extrato #' . (int)$extrato['id'] . ' ja esta conciliado.');
            }
            if (!empty($extrato['recebimento_id'])) {
                throw new RuntimeException('Extrato #' . (int)$extrato['id'] . ' ja possui recebivel gerado.');
            }
            if ((int)$extrato['cbcontador'] !== $cbcontador) {
                throw new RuntimeException('Extrato #' . (int)$extrato['id'] . ' pertence a outra conta.');
            }
            if (!in_array((string)$extrato['tipo'], ['D', 'C'], true)) {
                throw new RuntimeException('Extrato #' . (int)$extrato['id'] . ' nao possui D/C valido.');
            }
            if ((string)$extrato['tipo'] !== $tipomov) {
                throw new RuntimeException('Extrato #' . (int)$extrato['id'] . ' e ' . (string)$extrato['tipo'] . ', mas o TIPOES informado e ' . $tipomov . '.');
            }

            $valor = abs((float)$extrato['valor']);
            if ($valor <= 0) {
                throw new RuntimeException('Extrato #' . (int)$extrato['id'] . ' possui valor invalido.');
            }

            $movcontador = proximoMovcontadorExtratoBanco($pdo);
            $documento = trim((string)($extrato['documento'] ?? ''));
            $historico = trim((string)($extrato['historico'] ?? ''));
            if ($historico === '') {
                $historico = 'LANCAMENTO GERADO PELO EXTRATO #' . (int)$extrato['id'];
            }
            $historico .= $complementoHistorico;

            $stmtBnc->execute([
                $empresaId,
                $movcontador,
                $extrato['data_movimento'],
                $documento !== '' ? mb_substr($documento, 0, 255) : (string)$extrato['id'],
                $cbcontador,
                $tipoes,
                $tipomov,
                $historico,
                $valor,
                (string)$extrato['id'],
                $contrapTipoes > 0 ? 'S' : 'N',
                0,
                $usuarioId ?: null,
            ]);

            if ($contrapTipoes > 0) {
                $movcontadorContrap = proximoMovcontadorExtratoBanco($pdo);
                $stmtBnc->execute([
                    $empresaId,
                    $movcontadorContrap,
                    $extrato['data_movimento'],
                    $documento !== '' ? mb_substr($documento, 0, 255) : (string)$extrato['id'],
                    $contrapCbcontador,
                    $contrapTipoes,
                    $contrapTipomov,
                    'CONTRAPARTIDA - ' . $historico,
                    $valor,
                    (string)$extrato['id'],
                    'N',
                    $movcontador,
                    $usuarioId ?: null,
                ]);
            }

            $stmtVincular->execute([$empresaId, $movcontador, (int)$extrato['id'], $empresaExtratoId]);
            if ($stmtVincular->rowCount() !== 1) {
                throw new RuntimeException('Nao foi possivel vincular o extrato #' . (int)$extrato['id'] . '.');
            }
            $stmtLog->execute([$empresaId, $cbcontador, (int)$extrato['id'], $movcontador, 'gerado_bnc001', $usuarioId]);
            $criados++;
        }

        $pdo->commit();
        return $criados;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

$stmtContas = $pdo_master->prepare("
    SELECT
        CBCONTADOR,
        TRIM(COALESCE(NULLIF(TITULAR, ''), NULLIF(DESCABREV, ''), CONCAT('Conta ', CBCONTADOR))) AS nome_conta
    FROM armazem_bnc002
    WHERE EMPRESA = ?
      AND COALESCE(excluido_firebird, 'N') <> 'S'
      AND COALESCE(CONTABLOQUEADA, 'N') <> 'S'
      AND TRIM(COALESCE(CONTACONTABIL, '')) = '01.01'
    ORDER BY nome_conta ASC, CBCONTADOR ASC
");
$stmtContas->execute([$empresaId]);
$contas = $stmtContas->fetchAll(PDO::FETCH_ASSOC);

if (empty($contas)) {
    $stmtContasFallback = $pdo_master->prepare("
        SELECT DISTINCT CBCONTADOR, CONCAT('Conta ', CBCONTADOR) AS nome_conta
        FROM armazem_bnc001
        WHERE EMPRESA = ?
          AND CBCONTADOR IN (
              SELECT CBCONTADOR
              FROM armazem_bnc002
              WHERE EMPRESA = ?
                AND COALESCE(excluido_firebird, 'N') <> 'S'
                AND COALESCE(CONTABLOQUEADA, 'N') <> 'S'
                AND TRIM(COALESCE(CONTACONTABIL, '')) = '01.01'
          )
        ORDER BY CBCONTADOR
    ");
    $stmtContasFallback->execute([$empresaId, $empresaId]);
    $contas = $stmtContasFallback->fetchAll(PDO::FETCH_ASSOC);
}

$cbcontador = (int)($_GET['cbcontador'] ?? ($_POST['cbcontador'] ?? 0));
if ($cbcontador <= 0 && !empty($contas)) {
    $cbcontador = (int)$contas[0]['CBCONTADOR'];
}
$dataIni = trim($_GET['data_ini'] ?? date('Y-01-01'));
$dataFim = trim($_GET['data_fim'] ?? date('Y-m-d'));
$dcFiltro = strtoupper(trim((string)($_GET['dc'] ?? '')));
$historicoFiltro = trim((string)($_GET['historico'] ?? ''));
$termosHistoricoFiltro = termosFiltroHistoricoExtrato($historicoFiltro);
$situacaoFiltro = trim((string)($_GET['situacao'] ?? 'pendentes'));
$valorDeFiltro = trim((string)($_GET['valor_de'] ?? ''));
$valorAteFiltro = trim((string)($_GET['valor_ate'] ?? ''));
$valorDe = $valorDeFiltro !== '' ? abs(normalizarDecimalExtrato($valorDeFiltro)) : null;
$valorAte = $valorAteFiltro !== '' ? abs(normalizarDecimalExtrato($valorAteFiltro)) : null;

if (!in_array($dcFiltro, ['D', 'C'], true)) {
    $dcFiltro = '';
}
if (!in_array($situacaoFiltro, ['pendentes', 'conciliados', 'todos'], true)) {
    $situacaoFiltro = 'pendentes';
}

$dataIniSql = $dataIni !== '' ? $dataIni . ' 00:00:00' : '';
$dataFimExclusivoSql = $dataFim !== '' ? date('Y-m-d 00:00:00', strtotime($dataFim . ' +1 day')) : '';
$diasJanelaMatchManual = 15;
$dataIniSugestaoSql = $dataIni !== '' ? date('Y-m-d 00:00:00', strtotime($dataIni . " -{$diasJanelaMatchManual} days")) : '';
$dataFimSugestaoSql = $dataFim !== '' ? date('Y-m-d 00:00:00', strtotime($dataFim . " +{$diasJanelaMatchManual} days")) : '';
$configInterExtrato = buscarConfigInterExtrato($pdo_master, $empresaId) ?: [];
$regraContaSelecionada = $cbcontador > 0 ? buscarRegraContaExtrato($pdo_master, $empresaId, $cbcontador) : null;
$empresaExtratoId = $cbcontador > 0 && $regraContaSelecionada ? (int)$regraContaSelecionada['empresa_dona_extrato'] : $empresaId;
$cbcontadorExtrato = $cbcontador > 0 && $regraContaSelecionada ? (int)$regraContaSelecionada['cbcontador_dona_extrato'] : $cbcontador;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'salvar_inter_extrato') {
    $certPath = trim((string)($_POST['cert_path'] ?? ($configInterExtrato['cert_path'] ?? '')));
    $keyPath = trim((string)($_POST['key_path'] ?? ($configInterExtrato['key_path'] ?? '')));

    $dadosConfig = [
        'ambiente' => in_array(($_POST['ambiente'] ?? ''), ['producao', 'sandbox'], true) ? $_POST['ambiente'] : 'producao',
        'client_id' => trim((string)($_POST['client_id'] ?? '')),
        'client_secret' => trim((string)($_POST['client_secret'] ?? '')),
        'conta_corrente' => trim((string)($_POST['conta_corrente'] ?? '')),
        'cert_path' => $certPath,
        'key_path' => $keyPath,
        'cert_password' => trim((string)($_POST['cert_password'] ?? '')),
        'ativo' => ($_POST['ativo'] ?? 'S') === 'S' ? 'S' : 'N',
    ];

    try {
        if (isset($_FILES['pacote_inter_extrato'])) {
            $dadosConfig = array_merge($dadosConfig, salvarZipInterExtrato($_FILES['pacote_inter_extrato'], $empresaId));
        }
        if (isset($_FILES['certificado_inter_extrato'])) {
            $novoCert = salvarUploadInterExtrato($_FILES['certificado_inter_extrato'], $empresaId, 'cert');
            if ($novoCert !== null) {
                $dadosConfig['cert_path'] = $novoCert;
            }
        }
        if (isset($_FILES['chave_inter_extrato'])) {
            $novaKey = salvarUploadInterExtrato($_FILES['chave_inter_extrato'], $empresaId, 'key');
            if ($novaKey !== null) {
                $dadosConfig['key_path'] = $novaKey;
            }
        }

        salvarConfigInterExtrato($pdo_master, $empresaId, $dadosConfig);
        $configInterExtrato = buscarConfigInterExtrato($pdo_master, $empresaId) ?: [];
        $mensagemOk = 'Configuracao da API Inter Extrato salva com sucesso.';
    } catch (Throwable $e) {
        $mensagemErro = 'Erro ao salvar configuracao Inter Extrato: ' . $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'salvar_regra_conta_extrato') {
    try {
        if (!$usuarioMaster) {
            throw new RuntimeException('Somente usuario MASTER pode alterar a regra de importacao da conta.');
        }

        $cbcontadorRegra = (int)($_POST['cbcontador_regra'] ?? 0);
        $empresaRegraExtrato = (int)($_POST['empresa_regra_extrato'] ?? $empresaId);
        $cbcontadorDonaExtrato = (int)($_POST['cbcontador_dona_extrato'] ?? 0);
        $empresaDonaExtrato = $empresaId;
        $permitirImportacao = ($_POST['permitir_importacao'] ?? 'N') === 'S' ? 'S' : 'N';
        $observacaoRegra = trim((string)($_POST['observacao_regra'] ?? ''));

        if ($cbcontadorRegra <= 0) {
            throw new RuntimeException('Selecione a conta para configurar a regra de importacao.');
        }
        if ($empresaRegraExtrato <= 0) {
            throw new RuntimeException('Selecione a empresa que vai conciliar esta conta.');
        }
        if ($cbcontadorDonaExtrato <= 0) {
            throw new RuntimeException('Selecione a conta dona do extrato.');
        }

        $conflitoDono = conflitoDonoContaExtrato($pdo_master, $empresaId, $cbcontadorDonaExtrato);
        if ($conflitoDono !== null) {
            throw new RuntimeException($conflitoDono);
        }

        $stmtContaDona = $pdo_master->prepare("
            SELECT COUNT(*)
            FROM armazem_bnc002
            WHERE EMPRESA = ?
              AND CBCONTADOR = ?
              AND COALESCE(excluido_firebird, 'N') <> 'S'
              AND COALESCE(CONTABLOQUEADA, 'N') <> 'S'
        ");
        $stmtContaDona->execute([$empresaId, $cbcontadorDonaExtrato]);
        if ((int)$stmtContaDona->fetchColumn() === 0) {
            throw new RuntimeException('A conta dona informada nao pertence a empresa logada.');
        }

        $stmtContaAutorizada = $pdo_master->prepare("
            SELECT COUNT(*)
            FROM armazem_bnc002
            WHERE EMPRESA = ?
              AND CBCONTADOR = ?
              AND COALESCE(excluido_firebird, 'N') <> 'S'
              AND COALESCE(CONTABLOQUEADA, 'N') <> 'S'
        ");
        $stmtContaAutorizada->execute([$empresaRegraExtrato, $cbcontadorRegra]);
        if ((int)$stmtContaAutorizada->fetchColumn() === 0) {
            throw new RuntimeException('A conta autorizada nao pertence a empresa selecionada.');
        }

        $stmtRegra = $pdo_master->prepare("
            INSERT INTO financeiro_contas_extrato_regras
                (empresa_id, cbcontador, empresa_dona_extrato, cbcontador_dona_extrato, permitir_importacao, observacao, usuario_id)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                empresa_dona_extrato = VALUES(empresa_dona_extrato),
                cbcontador_dona_extrato = VALUES(cbcontador_dona_extrato),
                permitir_importacao = VALUES(permitir_importacao),
                observacao = VALUES(observacao),
                usuario_id = VALUES(usuario_id),
                atualizado_em = CURRENT_TIMESTAMP
        ");
        $stmtRegra->execute([
            $empresaRegraExtrato,
            $cbcontadorRegra,
            $empresaDonaExtrato,
            $cbcontadorDonaExtrato,
            $permitirImportacao,
            $observacaoRegra !== '' ? mb_substr($observacaoRegra, 0, 255) : null,
            $usuarioId > 0 ? $usuarioId : null,
        ]);

        header('Location: conciliacao_extratos.php?' . http_build_query([
            'cbcontador' => $cbcontadorDonaExtrato,
            'data_ini' => $dataIni,
            'data_fim' => $dataFim,
            'dc' => $dcFiltro,
            'historico' => $historicoFiltro,
            'situacao' => $situacaoFiltro,
            'ok_regra' => '1',
        ]));
        exit;
    } catch (Throwable $e) {
        $mensagemErro = 'Erro ao salvar regra da conta: ' . $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'testar_inter_extrato') {
    try {
        $configTeste = buscarConfigInterExtrato($pdo_master, $empresaId);
        if (!$configTeste || ($configTeste['ativo'] ?? 'N') !== 'S') {
            throw new RuntimeException('Configuracao da API Inter Extrato nao cadastrada ou inativa.');
        }
        obterTokenInterExtrato($pdo_master, $empresaId, $configTeste);
        $mensagemOk = 'Conexao com a API Inter Extrato realizada com sucesso.';
    } catch (Throwable $e) {
        $mensagemErro = 'Erro no teste da API Inter Extrato: ' . $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'consultar_inter_extrato') {
    $cbcontadorPost = (int)($_POST['cbcontador'] ?? 0);
    $dataIniPost = trim((string)($_POST['data_ini'] ?? $dataIni));
    $dataFimPost = trim((string)($_POST['data_fim'] ?? $dataFim));

    try {
        if ($cbcontadorPost <= 0) {
            throw new RuntimeException('Selecione a conta antes de consultar a API Inter Extrato.');
        }
        if ($dataIniPost === '' || $dataFimPost === '') {
            throw new RuntimeException('Informe data inicial e final para consultar a API Inter Extrato.');
        }
        if ((strtotime($dataFimPost) - strtotime($dataIniPost)) > 90 * 86400) {
            throw new RuntimeException('A API de extrato do Inter permite no maximo 90 dias por consulta.');
        }

        validarImportacaoContaExtrato($pdo_master, $empresaId, $cbcontadorPost);

        $diagnosticoInterExtrato = [];
        $linhasInter = listarInterExtrato($pdo_master, $empresaId, $dataIniPost, $dataFimPost, $diagnosticoInterExtrato);
        $resultadoInter = importarLinhasExtratoBanco(
            $pdo_master,
            $empresaId,
            $usuarioId,
            $cbcontadorPost,
            $linhasInter,
            'API_INTER_EXTRATO',
            null
        );

        header('Location: conciliacao_extratos.php?' . http_build_query([
            'cbcontador' => $cbcontadorPost,
            'data_ini' => $dataIniPost,
            'data_fim' => $dataFimPost,
            'ok' => '1',
            'importados' => $resultadoInter['importados'],
            'duplicados' => $resultadoInter['duplicados'],
            'inter_lidos' => $resultadoInter['lidos'],
        ]));
        exit;
    } catch (Throwable $e) {
        $mensagemErro = 'Erro na consulta Inter Extrato: ' . $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'conciliar_manual') {
    $extratoId = (int)($_POST['extrato_id'] ?? 0);
    $movcontador = (int)($_POST['movcontador'] ?? 0);

    try {
        $pdo_master->beginTransaction();
        conciliarExtratoComMovimento($pdo_master, $empresaId, $empresaExtratoId, $cbcontador, $usuarioId, $extratoId, $movcontador, 'manual');
        $pdo_master->commit();

        header('Location: conciliacao_extratos.php?' . queryConciliacaoExtratos(['ok_match' => 'manual']));
        exit;
    } catch (Throwable $e) {
        if ($pdo_master->inTransaction()) {
            $pdo_master->rollBack();
        }
        $mensagemErro = $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'conciliar_manual_lote') {
    $matchesSelecionados = $_POST['matches'] ?? [];

    try {
        if (!is_array($matchesSelecionados) || empty($matchesSelecionados)) {
            throw new RuntimeException('Selecione ao menos um match manual para conciliar.');
        }

        $pdo_master->beginTransaction();
        $conciliadosLote = 0;

        foreach ($matchesSelecionados as $extratoIdLote => $movcontadorLote) {
            $extratoIdLote = (int)$extratoIdLote;
            $movcontadorLote = (int)$movcontadorLote;

            if ($extratoIdLote <= 0 || $movcontadorLote <= 0) {
                continue;
            }

            $conciliadosLote += conciliarExtratoComMovimento(
                $pdo_master,
                $empresaId,
                $empresaExtratoId,
                $cbcontador,
                $usuarioId,
                $extratoIdLote,
                $movcontadorLote,
                'manual_lote'
            );
        }

        $pdo_master->commit();

        header('Location: conciliacao_extratos.php?' . queryConciliacaoExtratos([
            'ok_match' => 'manual_lote',
            'qtd_manual' => $conciliadosLote,
        ]));
        exit;
    } catch (Throwable $e) {
        if ($pdo_master->inTransaction()) {
            $pdo_master->rollBack();
        }
        $mensagemErro = $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'desfazer_match_bnc001') {
    $extratoIdDesfazer = (int)($_POST['extrato_id'] ?? 0);

    try {
        if (!$usuarioMaster) {
            throw new RuntimeException('Somente usuario MASTER pode desfazer match bancario.');
        }
        if ($extratoIdDesfazer <= 0) {
            throw new RuntimeException('Informe um extrato valido para desfazer o match.');
        }

        $pdo_master->beginTransaction();

        $stmtExtratoDesfazer = $pdo_master->prepare("
            SELECT id, empresa_id, cbcontador, bnc001_empresa, bnc001_movcontador, conciliado
            FROM financeiro_extrato_bancario
            WHERE id = ?
              AND empresa_id = ?
            FOR UPDATE
        ");
        $stmtExtratoDesfazer->execute([$extratoIdDesfazer, $empresaExtratoId]);
        $extratoDesfazer = $stmtExtratoDesfazer->fetch(PDO::FETCH_ASSOC);

        if (!$extratoDesfazer || ($extratoDesfazer['conciliado'] ?? 'N') !== 'S' || empty($extratoDesfazer['bnc001_movcontador'])) {
            throw new RuntimeException('Este extrato nao possui match bancario com BNC001.');
        }
        if ((int)($extratoDesfazer['bnc001_empresa'] ?? 0) !== $empresaId) {
            throw new RuntimeException('Este match pertence a outra empresa do sistema.');
        }

        $movcontadorDesfeito = (int)$extratoDesfazer['bnc001_movcontador'];

        $stmtLimparMatch = $pdo_master->prepare("
            UPDATE financeiro_extrato_bancario
            SET conciliado = 'N',
                bnc001_empresa = NULL,
                bnc001_movcontador = NULL
            WHERE id = ?
              AND empresa_id = ?
              AND conciliado = 'S'
              AND bnc001_empresa = ?
              AND bnc001_movcontador = ?
        ");
        $stmtLimparMatch->execute([$extratoIdDesfazer, $empresaExtratoId, $empresaId, $movcontadorDesfeito]);

        if ($stmtLimparMatch->rowCount() <= 0) {
            throw new RuntimeException('Nao foi possivel desfazer o match bancario.');
        }

        $stmtLogDesfazer = $pdo_master->prepare("
            INSERT INTO financeiro_extrato_conciliacoes_log
                (empresa_id, cbcontador, extrato_id, movcontador, tipo_match, usuario_id)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmtLogDesfazer->execute([$empresaId, (int)$extratoDesfazer['cbcontador'], $extratoIdDesfazer, $movcontadorDesfeito, 'desfazer_bnc001', $usuarioId]);

        $pdo_master->commit();

        header('Location: conciliacao_extratos.php?' . queryConciliacaoExtratos([
            'ok_match_desfeito' => '1',
            'extrato_desfeito' => $extratoIdDesfazer,
            'mov_desfeito' => $movcontadorDesfeito,
        ]));
        exit;
    } catch (Throwable $e) {
        if ($pdo_master->inTransaction()) {
            $pdo_master->rollBack();
        }
        $mensagemErro = $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'lancar_extratos_bnc001') {
    $extratosSelecionadosBnc = $_POST['extratos_bnc001'] ?? [];
    $tipoesLancamentoBnc = (int)($_POST['tipoes_bnc001'] ?? 0);
    $contrapCbcontadorBnc = (int)($_POST['contrap_cbcontador_bnc001'] ?? 0);

    try {
        if (!is_array($extratosSelecionadosBnc)) {
            $extratosSelecionadosBnc = [];
        }

        $qtdBnc001 = lancarExtratosSelecionadosNoBnc(
            $pdo_master,
            $empresaId,
            $empresaExtratoId,
            $usuarioId,
            $extratosSelecionadosBnc,
            $cbcontador,
            $tipoesLancamentoBnc,
            $contrapCbcontadorBnc,
            complementoHistoricoExtratoBanco($_POST['complemento_historico'] ?? '')
        );

        header('Location: conciliacao_extratos.php?' . queryConciliacaoExtratos([
            'ok_lancar_bnc001' => '1',
            'qtd_bnc001' => $qtdBnc001,
        ]));
        exit;
    } catch (Throwable $e) {
        $mensagemErro = 'Erro ao lancar extrato no BNC001: ' . $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'gerar_recebiveis_banco') {
    $extratosSelecionados = $_POST['extratos_recebiveis'] ?? [];
    $cmRecebivel = (int)($_POST['cm_recebivel'] ?? 12);

    try {
        $complementoHistorico = complementoHistoricoExtratoBanco($_POST['complemento_historico'] ?? '');
        if (!is_array($extratosSelecionados) || empty($extratosSelecionados)) {
            throw new RuntimeException('Selecione ao menos um lancamento do extrato para virar recebivel.');
        }

        if ($cmRecebivel <= 0) {
            throw new RuntimeException('Informe um CMCONTADOR valido.');
        }

        $pdo_master->beginTransaction();

        $stmtExtratoRecebivel = $pdo_master->prepare("
            SELECT id, empresa_id, cbcontador, data_movimento, historico, documento, tipo, valor, identificador_banco, recebimento_id
            FROM financeiro_extrato_bancario
            WHERE id = ?
              AND empresa_id = ?
            FOR UPDATE
        ");
        $stmtInsertRecebivel = $pdo_master->prepare("
            INSERT INTO armazem_conciliacao_recebimentos (
                empresa_id, origem, data_venda, data_prevista, data_recebimento,
                valor_bruto, valor_desconto, valor_liquido, identificador, descricao,
                pagador, parcela, total_parcelas, status, arquivo_origem, CMCONTADOR,
                tipo_operacao, bandeira, nsu_transacao, autorizacao, numero_estabelecimento
            ) VALUES (?, 'EXTRATO_BANCARIO', ?, ?, ?, ?, 0, ?, ?, ?, ?, 1, 1, 'LIQUIDADA', 'financeiro_extrato_bancario', ?, ?, 'PIX/BANCO', ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                id = LAST_INSERT_ID(id),
                pagador = VALUES(pagador),
                descricao = VALUES(descricao),
                CMCONTADOR = VALUES(CMCONTADOR),
                tipo_operacao = VALUES(tipo_operacao),
                bandeira = VALUES(bandeira),
                nsu_transacao = VALUES(nsu_transacao),
                autorizacao = VALUES(autorizacao),
                numero_estabelecimento = VALUES(numero_estabelecimento),
                status = VALUES(status),
                data_prevista = VALUES(data_prevista),
                data_recebimento = VALUES(data_recebimento)
        ");
        $stmtUpdateExtratoRecebivel = $pdo_master->prepare("
            UPDATE financeiro_extrato_bancario
            SET recebimento_id = ?
            WHERE id = ?
              AND empresa_id = ?
        ");
        $stmtRecebivelExistente = $pdo_master->prepare("
            SELECT id
            FROM armazem_conciliacao_recebimentos
            WHERE empresa_id = ?
              AND origem <> 'EXTRATO_BANCARIO'
              AND DATE(data_venda) = ?
              AND ABS(valor_bruto - ?) < 0.005
              AND LOWER(TRIM(COALESCE(pagador, ''))) = LOWER(TRIM(?))
            ORDER BY id
            LIMIT 1
        ");

        $gerados = 0;
        $duplicadosIgnorados = 0;
        foreach ($extratosSelecionados as $extratoIdSelecionado) {
            $extratoIdSelecionado = (int)$extratoIdSelecionado;
            if ($extratoIdSelecionado <= 0) {
                continue;
            }

            $stmtExtratoRecebivel->execute([$extratoIdSelecionado, $empresaExtratoId]);
            $extratoRecebivel = $stmtExtratoRecebivel->fetch(PDO::FETCH_ASSOC);

            if (!$extratoRecebivel || !empty($extratoRecebivel['recebimento_id'])) {
                continue;
            }

            if (($extratoRecebivel['tipo'] ?? '') !== 'C') {
                continue;
            }

            $dataVenda = (string)$extratoRecebivel['data_movimento'];
            $dataRecebimento = date('Y-m-d', strtotime($dataVenda));
            $valor = abs((float)$extratoRecebivel['valor']);
            $historico = trim((string)($extratoRecebivel['historico'] ?? ''));
            $documento = trim((string)($extratoRecebivel['documento'] ?? ''));
            $descricao = descricaoRecebivelExtratoBanco($extratoIdSelecionado, (int)$extratoRecebivel['cbcontador'], $documento);
            $pagador = pagadorRecebivelExtratoBanco($historico);
            if ($pagador !== '') {
                $stmtRecebivelExistente->execute([$empresaId, $dataRecebimento, $valor, $pagador]);
                if ($stmtRecebivelExistente->fetchColumn()) {
                    $duplicadosIgnorados++;
                    continue;
                }
            }
            $identificador = 'EXTRATO_BANCO_' . $empresaId . '_' . $extratoIdSelecionado;
            $tipoOperacaoRecebivel = in_array((string)$extratoRecebivel['tipo'], ['C', 'D'], true) ? (string)$extratoRecebivel['tipo'] : 'C';
            $nsuTransacao = mb_substr((string)$extratoRecebivel['identificador_banco'], 0, 50);
            $autorizacao = mb_substr($documento, 0, 20);
            $numeroEstabelecimento = (string)$extratoRecebivel['cbcontador'];
            $descricao .= $complementoHistorico;
            if (mb_strlen($descricao, 'UTF-8') > 255) {
                throw new RuntimeException('Reduza o complemento do historico: a descricao do recebivel do extrato #' . $extratoIdSelecionado . ' excede 255 caracteres.');
            }

            $stmtInsertRecebivel->execute([
                $empresaId,
                $dataVenda,
                $dataRecebimento,
                $dataRecebimento,
                $valor,
                $valor,
                $identificador,
                $descricao,
                $pagador,
                $cmRecebivel,
                $tipoOperacaoRecebivel,
                $nsuTransacao,
                $autorizacao,
                $numeroEstabelecimento,
            ]);

            $recebimentoId = (int)$pdo_master->lastInsertId();
            if ($recebimentoId > 0) {
            $stmtUpdateExtratoRecebivel->execute([$recebimentoId, $extratoIdSelecionado, $empresaExtratoId]);
                $gerados++;
            }
        }

        $pdo_master->commit();

        header('Location: conciliacao_extratos.php?' . queryConciliacaoExtratos([
            'ok_recebiveis' => '1',
            'qtd_recebiveis' => $gerados,
            'duplicados_recebiveis' => $duplicadosIgnorados,
        ]));
        exit;
    } catch (Throwable $e) {
        if ($pdo_master->inTransaction()) {
            $pdo_master->rollBack();
        }
        $mensagemErro = $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'desfazer_recebivel_extrato') {
    $extratoIdDesfazer = (int)($_POST['extrato_id'] ?? 0);
    $recebimentoIdDesfazer = (int)($_POST['recebimento_id'] ?? 0);

    try {
        if (!$usuarioMaster) {
            throw new RuntimeException('Somente usuario MASTER pode desfazer recebiveis gerados pelo extrato.');
        }
        if ($extratoIdDesfazer <= 0 || $recebimentoIdDesfazer <= 0) {
            throw new RuntimeException('Informe um recebivel valido para desfazer.');
        }

        $pdo_master->beginTransaction();

        $stmtExtratoDesfazer = $pdo_master->prepare("
            SELECT id, empresa_id, cbcontador, bnc001_movcontador, recebimento_id, conciliado
            FROM financeiro_extrato_bancario
            WHERE id = ?
              AND empresa_id = ?
            FOR UPDATE
        ");
        $stmtExtratoDesfazer->execute([$extratoIdDesfazer, $empresaExtratoId]);
        $extratoDesfazer = $stmtExtratoDesfazer->fetch(PDO::FETCH_ASSOC);

        if (!$extratoDesfazer || (int)($extratoDesfazer['recebimento_id'] ?? 0) !== $recebimentoIdDesfazer) {
            throw new RuntimeException('Extrato e recebivel informados nao estao vinculados.');
        }
        if (($extratoDesfazer['conciliado'] ?? 'N') === 'S' || !empty($extratoDesfazer['bnc001_movcontador'])) {
            throw new RuntimeException('Este extrato esta conciliado com BNC001. Desfaca o match bancario antes de remover o recebivel.');
        }

        $stmtRecebivelDesfazer = $pdo_master->prepare("
            SELECT id, empresa_id, origem, CRCONTADOR
            FROM armazem_conciliacao_recebimentos
            WHERE id = ?
              AND empresa_id = ?
            FOR UPDATE
        ");
        $stmtRecebivelDesfazer->execute([$recebimentoIdDesfazer, $empresaId]);
        $recebivelDesfazer = $stmtRecebivelDesfazer->fetch(PDO::FETCH_ASSOC);

        if (!$recebivelDesfazer || ($recebivelDesfazer['origem'] ?? '') !== 'EXTRATO_BANCARIO') {
            throw new RuntimeException('O recebivel informado nao foi gerado pelo extrato bancario.');
        }
        if (!empty($recebivelDesfazer['CRCONTADOR'])) {
            throw new RuntimeException('Este recebivel ja possui CR001 vinculado. Desfaca o match de recebimentos antes.');
        }

        $stmtCrVinculado = $pdo_master->prepare("SELECT COUNT(*) FROM armazem_cr001 WHERE EMPRESA = ? AND recebimento_id = ?");
        $stmtCrVinculado->execute([$empresaId, $recebimentoIdDesfazer]);
        if ((int)$stmtCrVinculado->fetchColumn() > 0) {
            throw new RuntimeException('Existe CR001 vinculado ao recebivel. Desfaca o match de recebimentos antes.');
        }

        $stmtLimparExtrato = $pdo_master->prepare("
            UPDATE financeiro_extrato_bancario
            SET recebimento_id = NULL
            WHERE id = ?
              AND empresa_id = ?
              AND recebimento_id = ?
        ");
        $stmtLimparExtrato->execute([$extratoIdDesfazer, $empresaExtratoId, $recebimentoIdDesfazer]);

        $stmtExcluirRecebivel = $pdo_master->prepare("
            DELETE FROM armazem_conciliacao_recebimentos
            WHERE id = ?
              AND empresa_id = ?
              AND origem = 'EXTRATO_BANCARIO'
        ");
        $stmtExcluirRecebivel->execute([$recebimentoIdDesfazer, $empresaId]);

        $pdo_master->commit();

        header('Location: conciliacao_extratos.php?' . queryConciliacaoExtratos([
            'ok_recebivel_desfeito' => '1',
            'recebimento_desfeito' => $recebimentoIdDesfazer,
        ]));
        exit;
    } catch (Throwable $e) {
        if ($pdo_master->inTransaction()) {
            $pdo_master->rollBack();
        }
        $mensagemErro = $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'conciliar_auto_seguro') {
    try {
        if ($cbcontador <= 0 || $dataIniSql === '' || $dataFimExclusivoSql === '') {
            throw new RuntimeException('Selecione conta e periodo para executar a conciliacao automatica.');
        }

        $whereAutoExtratoFiltros = '';
        $paramsAutoExtratoFiltros = [];
        $whereAutoHistoricoFiltro = '';
        $paramsAutoHistoricoFiltro = [];

        if ($dcFiltro !== '') {
            $whereAutoExtratoFiltros .= ' AND e.tipo = ?';
            $paramsAutoExtratoFiltros[] = $dcFiltro;
        }
        if ($termosHistoricoFiltro) {
            $whereAutoHistoricoFiltro .= ' AND ' . condicaoFiltroHistoricoExtrato(
                ['e.historico_extrato', 'b.HISTMOV'],
                $termosHistoricoFiltro,
                $paramsAutoHistoricoFiltro
            );
        }

        $stmtAuto = $pdo_master->prepare("
            WITH extratos_base AS (
                SELECT
                    e.id AS extrato_id,
                    e.cbcontador,
                    DATE(e.data_movimento) AS data_match,
                    e.tipo,
                    e.valor,
                    e.historico AS historico_extrato,
                    ROW_NUMBER() OVER (PARTITION BY DATE(e.data_movimento), e.tipo, e.valor ORDER BY e.id) AS rn,
                    COUNT(*) OVER (PARTITION BY DATE(e.data_movimento), e.tipo, e.valor) AS qtd_extrato_grupo
                FROM financeiro_extrato_bancario e
                WHERE e.empresa_id = ?
                  AND e.cbcontador = ?
                  AND e.conciliado = 'N'
                  AND e.bnc001_movcontador IS NULL
                  AND e.data_movimento >= ?
                  AND e.data_movimento < ?
                  {$whereAutoExtratoFiltros}
            ),
            sistema_base AS (
                SELECT
                    b.MOVCONTADOR,
                    DATE(b.DTMOV) AS data_match,
                    b.TIPOMOV AS tipo,
                    b.VALORMOV AS valor,
                    b.HISTMOV,
                    ROW_NUMBER() OVER (PARTITION BY DATE(b.DTMOV), b.TIPOMOV, b.VALORMOV ORDER BY b.DTLANC, b.MOVCONTADOR) AS rn,
                    COUNT(*) OVER (PARTITION BY DATE(b.DTMOV), b.TIPOMOV, b.VALORMOV) AS qtd_sistema_grupo
                FROM armazem_bnc001 b FORCE INDEX (idx_bnc001_match_extrato)
                WHERE b.EMPRESA = ?
                  AND b.CBCONTADOR = ?
                  AND b.DTMOV >= ?
                  AND b.DTMOV < ?
                  AND (b.deletado IS NULL OR b.deletado <> 'S')
                  AND NOT EXISTS (
                      SELECT 1
                      FROM financeiro_extrato_bancario ex2
                      WHERE ex2.bnc001_empresa = b.EMPRESA
                        AND ex2.bnc001_movcontador = b.MOVCONTADOR
                        AND ex2.conciliado = 'S'
                  )
            )
            SELECT
                e.extrato_id,
                e.cbcontador,
                b.MOVCONTADOR
            FROM extratos_base e
            INNER JOIN sistema_base b
                ON b.data_match = e.data_match
               AND b.tipo = e.tipo
               AND b.valor = e.valor
               AND b.rn = e.rn
               AND b.qtd_sistema_grupo = e.qtd_extrato_grupo
            WHERE 1 = 1
              {$whereAutoHistoricoFiltro}
            LIMIT 500
        ");
        $stmtAuto->execute(array_merge(
            [$empresaExtratoId, $cbcontadorExtrato, $dataIniSql, $dataFimExclusivoSql],
            $paramsAutoExtratoFiltros,
            [$empresaId, $cbcontador, $dataIniSql, $dataFimExclusivoSql],
            $paramsAutoHistoricoFiltro
        ));
        $matchesAuto = $stmtAuto->fetchAll(PDO::FETCH_ASSOC);

        $pdo_master->beginTransaction();

        $stmtUpdateAuto = $pdo_master->prepare("
            UPDATE financeiro_extrato_bancario
            SET conciliado = 'S',
                bnc001_empresa = ?,
                bnc001_movcontador = ?
            WHERE id = ?
              AND empresa_id = ?
              AND cbcontador = ?
              AND conciliado = 'N'
              AND bnc001_movcontador IS NULL
        ");
        $stmtLogAuto = $pdo_master->prepare("
            INSERT INTO financeiro_extrato_conciliacoes_log
                (empresa_id, cbcontador, extrato_id, movcontador, tipo_match, usuario_id)
            VALUES (?, ?, ?, ?, 'auto_seguro', ?)
        ");

        $conciliadosAuto = 0;
        foreach ($matchesAuto as $matchAuto) {
            $movAuto = (int)$matchAuto['MOVCONTADOR'];
            $extratoAuto = (int)$matchAuto['extrato_id'];
            $contaAuto = (int)$matchAuto['cbcontador'];

            $stmtUpdateAuto->execute([$empresaId, $movAuto, $extratoAuto, $empresaExtratoId, $contaAuto]);
            if ($stmtUpdateAuto->rowCount() > 0) {
                $stmtLogAuto->execute([$empresaId, $contaAuto, $extratoAuto, $movAuto, $usuarioId]);
                $conciliadosAuto++;
            }
        }

        $pdo_master->commit();

        header('Location: conciliacao_extratos.php?' . queryConciliacaoExtratos(['ok_match' => 'auto', 'qtd_auto' => $conciliadosAuto]));
        exit;
    } catch (Throwable $e) {
        if ($pdo_master->inTransaction()) {
            $pdo_master->rollBack();
        }
        $mensagemErro = $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'conciliar_auto_prioritario') {
    try {
        if ($cbcontador <= 0 || $dataIniSql === '' || $dataFimExclusivoSql === '') {
            throw new RuntimeException('Selecione conta e periodo para executar a conciliacao prioritaria.');
        }

        $whereAutoExtratoFiltros = '';
        $paramsAutoExtratoFiltros = [];
        $whereAutoHistoricoFiltro = '';
        $paramsAutoHistoricoFiltro = [];

        if ($dcFiltro !== '') {
            $whereAutoExtratoFiltros .= ' AND e.tipo = ?';
            $paramsAutoExtratoFiltros[] = $dcFiltro;
        }
        if ($termosHistoricoFiltro) {
            $whereAutoHistoricoFiltro .= ' AND ' . condicaoFiltroHistoricoExtrato(
                ['e.historico_extrato', 'b.HISTMOV'],
                $termosHistoricoFiltro,
                $paramsAutoHistoricoFiltro
            );
        }

        $stmtAutoPrioritario = $pdo_master->prepare("
            WITH extratos_base AS (
                SELECT
                    e.id AS extrato_id,
                    e.cbcontador,
                    DATE(e.data_movimento) AS data_match,
                    e.tipo,
                    e.valor,
                    e.historico AS historico_extrato,
                    ROW_NUMBER() OVER (PARTITION BY DATE(e.data_movimento), e.tipo, e.valor ORDER BY e.id) AS rn,
                    COUNT(*) OVER (PARTITION BY DATE(e.data_movimento), e.tipo, e.valor) AS qtd_extrato_grupo
                FROM financeiro_extrato_bancario e
                WHERE e.empresa_id = ?
                  AND e.cbcontador = ?
                  AND e.conciliado = 'N'
                  AND e.bnc001_movcontador IS NULL
                  AND e.data_movimento >= ?
                  AND e.data_movimento < ?
                  {$whereAutoExtratoFiltros}
            ),
            sistema_base AS (
                SELECT
                    b.MOVCONTADOR,
                    DATE(b.DTMOV) AS data_match,
                    b.TIPOMOV AS tipo,
                    b.VALORMOV AS valor,
                    b.HISTMOV,
                    ROW_NUMBER() OVER (PARTITION BY DATE(b.DTMOV), b.TIPOMOV, b.VALORMOV ORDER BY b.DTLANC, b.MOVCONTADOR) AS rn,
                    COUNT(*) OVER (PARTITION BY DATE(b.DTMOV), b.TIPOMOV, b.VALORMOV) AS qtd_sistema_grupo
                FROM armazem_bnc001 b FORCE INDEX (idx_bnc001_match_extrato)
                WHERE b.EMPRESA = ?
                  AND b.CBCONTADOR = ?
                  AND b.DTMOV >= ?
                  AND b.DTMOV < ?
                  AND (b.deletado IS NULL OR b.deletado <> 'S')
                  AND NOT EXISTS (
                      SELECT 1
                      FROM financeiro_extrato_bancario ex2
                      WHERE ex2.bnc001_empresa = b.EMPRESA
                        AND ex2.bnc001_movcontador = b.MOVCONTADOR
                        AND ex2.conciliado = 'S'
                  )
            )
            SELECT
                e.extrato_id,
                e.cbcontador,
                b.MOVCONTADOR
            FROM extratos_base e
            INNER JOIN sistema_base b
                ON b.data_match = e.data_match
               AND b.tipo = e.tipo
               AND b.valor = e.valor
               AND b.rn = 1
            WHERE e.qtd_extrato_grupo = 1
              AND b.qtd_sistema_grupo > 1
              {$whereAutoHistoricoFiltro}
            LIMIT 500
        ");
        $stmtAutoPrioritario->execute(array_merge(
            [$empresaExtratoId, $cbcontadorExtrato, $dataIniSql, $dataFimExclusivoSql],
            $paramsAutoExtratoFiltros,
            [$empresaId, $cbcontador, $dataIniSql, $dataFimExclusivoSql],
            $paramsAutoHistoricoFiltro
        ));
        $matchesAutoPrioritario = $stmtAutoPrioritario->fetchAll(PDO::FETCH_ASSOC);

        $pdo_master->beginTransaction();

        $stmtUpdateAutoPrioritario = $pdo_master->prepare("
            UPDATE financeiro_extrato_bancario
            SET conciliado = 'S',
                bnc001_empresa = ?,
                bnc001_movcontador = ?
            WHERE id = ?
              AND empresa_id = ?
              AND cbcontador = ?
              AND conciliado = 'N'
              AND bnc001_movcontador IS NULL
        ");
        $stmtLogAutoPrioritario = $pdo_master->prepare("
            INSERT INTO financeiro_extrato_conciliacoes_log
                (empresa_id, cbcontador, extrato_id, movcontador, tipo_match, usuario_id)
            VALUES (?, ?, ?, ?, 'auto_prioritario', ?)
        ");

        $conciliadosAutoPrioritario = 0;
        foreach ($matchesAutoPrioritario as $matchAutoPrioritario) {
            $movAuto = (int)$matchAutoPrioritario['MOVCONTADOR'];
            $extratoAuto = (int)$matchAutoPrioritario['extrato_id'];
            $contaAuto = (int)$matchAutoPrioritario['cbcontador'];

            $stmtUpdateAutoPrioritario->execute([$empresaId, $movAuto, $extratoAuto, $empresaExtratoId, $contaAuto]);
            if ($stmtUpdateAutoPrioritario->rowCount() > 0) {
                $stmtLogAutoPrioritario->execute([$empresaId, $contaAuto, $extratoAuto, $movAuto, $usuarioId]);
                $conciliadosAutoPrioritario++;
            }
        }

        $pdo_master->commit();

        header('Location: conciliacao_extratos.php?' . queryConciliacaoExtratos(['ok_match' => 'prioritario', 'qtd_auto' => $conciliadosAutoPrioritario]));
        exit;
    } catch (Throwable $e) {
        if ($pdo_master->inTransaction()) {
            $pdo_master->rollBack();
        }
        $mensagemErro = $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'conciliar_auto_fila') {
    try {
        if ($cbcontador <= 0 || $dataIniSql === '' || $dataFimExclusivoSql === '') {
            throw new RuntimeException('Selecione conta e periodo para executar a conciliacao por fila.');
        }

        $whereAutoExtratoFiltros = '';
        $paramsAutoExtratoFiltros = [];
        $whereAutoHistoricoFiltro = '';
        $paramsAutoHistoricoFiltro = [];

        if ($dcFiltro !== '') {
            $whereAutoExtratoFiltros .= ' AND e.tipo = ?';
            $paramsAutoExtratoFiltros[] = $dcFiltro;
        }
        if ($termosHistoricoFiltro) {
            $whereAutoHistoricoFiltro .= ' AND ' . condicaoFiltroHistoricoExtrato(
                ['e.historico_extrato', 'b.HISTMOV'],
                $termosHistoricoFiltro,
                $paramsAutoHistoricoFiltro
            );
        }

        $stmtAutoFila = $pdo_master->prepare("
            WITH extratos_base AS (
                SELECT
                    e.id AS extrato_id,
                    e.cbcontador,
                    DATE(e.data_movimento) AS data_match,
                    e.tipo,
                    e.valor,
                    e.historico AS historico_extrato,
                    ROW_NUMBER() OVER (PARTITION BY DATE(e.data_movimento), e.tipo, e.valor ORDER BY e.id) AS rn,
                    COUNT(*) OVER (PARTITION BY DATE(e.data_movimento), e.tipo, e.valor) AS qtd_extrato_grupo
                FROM financeiro_extrato_bancario e
                WHERE e.empresa_id = ?
                  AND e.cbcontador = ?
                  AND e.conciliado = 'N'
                  AND e.bnc001_movcontador IS NULL
                  AND e.data_movimento >= ?
                  AND e.data_movimento < ?
                  {$whereAutoExtratoFiltros}
            ),
            sistema_base AS (
                SELECT
                    b.MOVCONTADOR,
                    DATE(b.DTMOV) AS data_match,
                    b.TIPOMOV AS tipo,
                    b.VALORMOV AS valor,
                    b.HISTMOV,
                    ROW_NUMBER() OVER (PARTITION BY DATE(b.DTMOV), b.TIPOMOV, b.VALORMOV ORDER BY b.DTLANC, b.MOVCONTADOR) AS rn,
                    COUNT(*) OVER (PARTITION BY DATE(b.DTMOV), b.TIPOMOV, b.VALORMOV) AS qtd_sistema_grupo
                FROM armazem_bnc001 b FORCE INDEX (idx_bnc001_match_extrato)
                WHERE b.EMPRESA = ?
                  AND b.CBCONTADOR = ?
                  AND b.DTMOV >= ?
                  AND b.DTMOV < ?
                  AND (b.deletado IS NULL OR b.deletado <> 'S')
                  AND NOT EXISTS (
                      SELECT 1
                      FROM financeiro_extrato_bancario ex2
                      WHERE ex2.bnc001_empresa = b.EMPRESA
                        AND ex2.bnc001_movcontador = b.MOVCONTADOR
                        AND ex2.conciliado = 'S'
                  )
            )
            SELECT
                e.extrato_id,
                e.cbcontador,
                b.MOVCONTADOR
            FROM extratos_base e
            INNER JOIN sistema_base b
                ON b.data_match = e.data_match
               AND b.tipo = e.tipo
               AND b.valor = e.valor
               AND b.rn = e.rn
            WHERE e.qtd_extrato_grupo > 1
              AND b.qtd_sistema_grupo > e.qtd_extrato_grupo
              AND e.rn <= e.qtd_extrato_grupo
              {$whereAutoHistoricoFiltro}
            LIMIT 500
        ");
        $stmtAutoFila->execute(array_merge(
            [$empresaExtratoId, $cbcontadorExtrato, $dataIniSql, $dataFimExclusivoSql],
            $paramsAutoExtratoFiltros,
            [$empresaId, $cbcontador, $dataIniSql, $dataFimExclusivoSql],
            $paramsAutoHistoricoFiltro
        ));
        $matchesAutoFila = $stmtAutoFila->fetchAll(PDO::FETCH_ASSOC);

        $pdo_master->beginTransaction();

        $stmtUpdateAutoFila = $pdo_master->prepare("
            UPDATE financeiro_extrato_bancario
            SET conciliado = 'S',
                bnc001_empresa = ?,
                bnc001_movcontador = ?
            WHERE id = ?
              AND empresa_id = ?
              AND cbcontador = ?
              AND conciliado = 'N'
              AND bnc001_movcontador IS NULL
        ");
        $stmtLogAutoFila = $pdo_master->prepare("
            INSERT INTO financeiro_extrato_conciliacoes_log
                (empresa_id, cbcontador, extrato_id, movcontador, tipo_match, usuario_id)
            VALUES (?, ?, ?, ?, 'auto_fila', ?)
        ");

        $conciliadosAutoFila = 0;
        foreach ($matchesAutoFila as $matchAutoFila) {
            $movAuto = (int)$matchAutoFila['MOVCONTADOR'];
            $extratoAuto = (int)$matchAutoFila['extrato_id'];
            $contaAuto = (int)$matchAutoFila['cbcontador'];

            $stmtUpdateAutoFila->execute([$empresaId, $movAuto, $extratoAuto, $empresaExtratoId, $contaAuto]);
            if ($stmtUpdateAutoFila->rowCount() > 0) {
                $stmtLogAutoFila->execute([$empresaId, $contaAuto, $extratoAuto, $movAuto, $usuarioId]);
                $conciliadosAutoFila++;
            }
        }

        $pdo_master->commit();

        header('Location: conciliacao_extratos.php?' . queryConciliacaoExtratos(['ok_match' => 'fila', 'qtd_auto' => $conciliadosAutoFila]));
        exit;
    } catch (Throwable $e) {
        if ($pdo_master->inTransaction()) {
            $pdo_master->rollBack();
        }
        $mensagemErro = $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'importar') {
    $cbcontadorPost = (int)($_POST['cbcontador'] ?? 0);

    if ($cbcontadorPost <= 0) {
        $mensagemErro = 'Selecione a conta antes de importar o extrato.';
    } elseif (empty($_FILES['arquivo_extrato']['tmp_name']) || !is_uploaded_file($_FILES['arquivo_extrato']['tmp_name'])) {
        $mensagemErro = 'Selecione um arquivo de extrato.';
    } else {
        try {
            validarImportacaoContaExtrato($pdo_master, $empresaId, $cbcontadorPost);
        } catch (Throwable $e) {
            $mensagemErro = $e->getMessage();
        }

        if ($mensagemErro === '') {
        $nomeOriginal = basename((string)$_FILES['arquivo_extrato']['name']);
        $extensao = strtolower(pathinfo($nomeOriginal, PATHINFO_EXTENSION));

        if (!in_array($extensao, ['csv', 'ofx'], true)) {
            $mensagemErro = 'Nesta primeira versao, envie arquivos CSV ou OFX. XLSX entra quando definirmos o layout do banco.';
        } else {
            $pastaUpload = __DIR__ . '/../../uploads/extratos_bancarios';
            if (!is_dir($pastaUpload)) {
                mkdir($pastaUpload, 0775, true);
            }

            $nomeSalvo = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '_' . preg_replace('/[^a-zA-Z0-9_.-]/', '_', $nomeOriginal);
            $destino = $pastaUpload . '/' . $nomeSalvo;

            if (!move_uploaded_file($_FILES['arquivo_extrato']['tmp_name'], $destino)) {
                $mensagemErro = 'Nao foi possivel salvar o arquivo enviado.';
            } else {
                try {
                    if ($extensao === 'ofx') {
                        validarContaOfxConhecida($destino, $empresaId, $cbcontadorPost);
                    }
                    $linhas = $extensao === 'ofx' ? lerOfxExtrato($destino) : lerCsvExtrato($destino);
                } catch (Throwable $e) {
                    @unlink($destino);
                    $mensagemErro = $e->getMessage();
                }

                if ($mensagemErro === '') {
                $stmtImp = $pdo_master->prepare("
                    INSERT INTO financeiro_extratos_importacoes
                        (empresa_id, cbcontador, nome_arquivo, arquivo_salvo, formato, total_linhas, usuario_id)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");
                $stmtImp->execute([$empresaId, $cbcontadorPost, $nomeOriginal, 'uploads/extratos_bancarios/' . $nomeSalvo, strtoupper($extensao), count($linhas), $usuarioId]);
                $importacaoId = (int)$pdo_master->lastInsertId();

                $linhas = preservarIdentificadoresMercadoPago($pdo_master, $empresaId, $cbcontadorPost, $linhas);
                $registrosImportacao = [];
                $identificadoresConsulta = [];
                $identificadoresExternosConsulta = [];
                $datasImportacao = [];
                $ocorrenciasNaturaisImportacao = [];
                foreach ($linhas as $linha) {
                    if (empty($linha['data_movimento'])
                        || (float)$linha['valor'] == 0.0
                        || !historicoCompoeSaldoExtrato((string)($linha['historico'] ?? ''))) {
                        continue;
                    }

                    $valor = abs((float)$linha['valor']);
                    $tipo = in_array($linha['tipo'], ['C', 'D'], true)
                        ? $linha['tipo']
                        : (((float)$linha['valor'] >= 0) ? 'C' : 'D');
                    $historicoLinha = (string)$linha['historico'];
                    $documentoLinha = (string)$linha['documento'];
                    $chaveNatural = gerarChaveNaturalExtrato((string)$linha['data_movimento'], $valor, $tipo, $historicoLinha, $documentoLinha);
                    $ocorrenciasNaturaisImportacao[$chaveNatural] = ($ocorrenciasNaturaisImportacao[$chaveNatural] ?? 0) + 1;
                    $ocorrenciaNatural = $ocorrenciasNaturaisImportacao[$chaveNatural];
                    $datasImportacao[date('Y-m-d', strtotime((string)$linha['data_movimento']))] = true;
                    $identificadorOriginal = (string)$linha['identificador'];
                    $escopoIdentificador = (string)($linha['identificador_escopo'] ?? '');
                    $identificadorEscopado = $identificadorOriginal !== '' && $escopoIdentificador !== ''
                        ? $escopoIdentificador . '|' . $identificadorOriginal
                        : $identificadorOriginal;
                    $identificadorExternoHash = gerarHashIdentificadorExternoExtrato(
                        $identificadorOriginal,
                        $escopoIdentificador
                    );
                    $identificadorNatural = gerarIdentificadorNaturalExtrato($chaveNatural, $ocorrenciaNatural);
                    $identificador = $identificadorOriginal !== ''
                        ? gerarIdentificadorExtrato($empresaId, $cbcontadorPost, (string)$linha['data_movimento'], $valor, $tipo, $historicoLinha, $documentoLinha, $identificadorEscopado)
                        : $identificadorNatural;
                    $identificadoresLinha = [$identificador, $identificadorNatural];
                    if ($identificadorOriginal !== '') {
                        if ($identificadorEscopado !== $identificadorOriginal) {
                            $identificadoresLinha[] = gerarIdentificadorExtrato($empresaId, $cbcontadorPost, (string)$linha['data_movimento'], $valor, $tipo, $historicoLinha, $documentoLinha, $identificadorOriginal);
                        }
                        $identificadoresLinha[] = gerarIdentificadorLinhaExtrato(
                            $empresaId,
                            $cbcontadorPost,
                            (string)$linha['data_movimento'],
                            $valor,
                            $tipo,
                            $historicoLinha,
                            $documentoLinha,
                            $identificadorOriginal
                        );
                        $identificadoresLinha[] = gerarIdentificadorExtrato(
                            $empresaId,
                            $cbcontadorPost,
                            (string)$linha['data_movimento'],
                            $valor,
                            $tipo,
                            $historicoLinha,
                            $documentoLinha
                        );
                    }

                    $registrosImportacao[$identificador] = [
                        'dados' => [
                            $empresaId,
                            $cbcontadorPost,
                            $importacaoId,
                            $linha['data_movimento'],
                            mb_substr($historicoLinha, 0, 500),
                            mb_substr($documentoLinha, 0, 120),
                            $tipo,
                            $valor,
                            $identificador,
                            $identificadorExternoHash,
                        ],
                        'identificadores' => $identificadoresLinha,
                        'chave_natural' => $chaveNatural,
                        'ocorrencia_natural' => $ocorrenciaNatural,
                        'tem_identificador_externo' => $identificadorOriginal !== '',
                        'identificador_externo_hash' => $identificadorExternoHash,
                    ];
                    if ($identificadorExternoHash !== null) {
                        $identificadoresExternosConsulta[$identificadorExternoHash] = true;
                    }
                    foreach ($identificadoresLinha as $identificadorConsulta) {
                        $identificadoresConsulta[$identificadorConsulta] = true;
                    }
                }

                $identificadoresExternosExistentes = [];
                foreach (array_chunk(array_keys($identificadoresExternosConsulta), 500) as $loteHashes) {
                    $placeholders = implode(',', array_fill(0, count($loteHashes), '?'));
                    $stmtExternos = $pdo_master->prepare("
                        SELECT identificador_externo_hash
                        FROM financeiro_extrato_bancario
                        WHERE empresa_id = ?
                          AND cbcontador = ?
                          AND identificador_externo_hash IN ({$placeholders})
                    ");
                    $stmtExternos->execute(array_merge([$empresaId, $cbcontadorPost], $loteHashes));
                    foreach ($stmtExternos->fetchAll(PDO::FETCH_COLUMN) as $hashExistente) {
                        $identificadoresExternosExistentes[(string)$hashExistente] = true;
                    }
                }

                $identificadoresExistentes = [];
                foreach (array_chunk(array_keys($identificadoresConsulta), 500) as $loteIdentificadores) {
                    if (empty($loteIdentificadores)) {
                        continue;
                    }

                    $placeholders = implode(',', array_fill(0, count($loteIdentificadores), '?'));
                    $stmtExistentes = $pdo_master->prepare("
                        SELECT identificador_banco
                        FROM financeiro_extrato_bancario
                        WHERE empresa_id = ?
                          AND cbcontador = ?
                          AND identificador_banco IN ({$placeholders})
                    ");
                    $stmtExistentes->execute(array_merge([$empresaId, $cbcontadorPost], $loteIdentificadores));

                    foreach ($stmtExistentes->fetchAll(PDO::FETCH_COLUMN) as $identificadorExistente) {
                        $identificadoresExistentes[(string)$identificadorExistente] = true;
                    }
                }

                $chavesNaturaisExistentes = [];
                if (!empty($datasImportacao)) {
                    $datas = array_keys($datasImportacao);
                    sort($datas);
                    $dataInicial = $datas[0] . ' 00:00:00';
                    $dataFinal = end($datas) . ' 23:59:59';
                    $stmtNaturais = $pdo_master->prepare("
                        SELECT data_movimento, tipo, valor, historico, documento, COUNT(*) AS qtd
                        FROM financeiro_extrato_bancario
                        WHERE empresa_id = ?
                          AND cbcontador = ?
                          AND data_movimento BETWEEN ? AND ?
                        GROUP BY DATE(data_movimento), tipo, valor, LOWER(TRIM(historico)), LOWER(TRIM(documento))
                    ");
                    $stmtNaturais->execute([$empresaId, $cbcontadorPost, $dataInicial, $dataFinal]);

                    foreach ($stmtNaturais->fetchAll(PDO::FETCH_ASSOC) as $registroExistente) {
                        $chavesNaturaisExistentes[gerarChaveNaturalExtrato(
                            (string)$registroExistente['data_movimento'],
                            (float)$registroExistente['valor'],
                            (string)$registroExistente['tipo'],
                            (string)$registroExistente['historico'],
                            (string)$registroExistente['documento']
                        )] = (int)$registroExistente['qtd'];
                    }
                }

                $registrosNovos = [];
                foreach ($registrosImportacao as $identificador => $registroImportacao) {
                    $existe = false;
                    foreach ($registroImportacao['identificadores'] as $identificadorConsulta) {
                        if (isset($identificadoresExistentes[$identificadorConsulta])) {
                            $existe = true;
                            break;
                        }
                    }

                    $qtdNaturalExistente = (int)($chavesNaturaisExistentes[$registroImportacao['chave_natural']] ?? 0);
                    $existePorChaveNatural = $qtdNaturalExistente >= (int)$registroImportacao['ocorrencia_natural'];
                    $hashExterno = $registroImportacao['identificador_externo_hash'];
                    $existeNaConta = $hashExterno !== null && isset($identificadoresExternosExistentes[$hashExterno]);

                    if (!$existe && !$existePorChaveNatural && !$existeNaConta) {
                        $registrosNovos[] = $registroImportacao['dados'];
                        $chavesNaturaisExistentes[$registroImportacao['chave_natural']] = max($qtdNaturalExistente, (int)$registroImportacao['ocorrencia_natural']);
                        if ($hashExterno !== null) {
                            $identificadoresExternosExistentes[$hashExterno] = true;
                        }
                    }
                }

                $importados = 0;
                foreach (array_chunk($registrosNovos, 300) as $loteRegistros) {
                    if (empty($loteRegistros)) {
                        continue;
                    }

                    $placeholders = implode(',', array_fill(0, count($loteRegistros), '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'));
                    $valoresInsert = [];
                    foreach ($loteRegistros as $registroNovo) {
                        array_push($valoresInsert, ...$registroNovo);
                    }

                    $stmtIns = $pdo_master->prepare("
                        INSERT IGNORE INTO financeiro_extrato_bancario
                            (empresa_id, cbcontador, importacao_id, data_movimento, historico, documento, tipo, valor, identificador_banco, identificador_externo_hash)
                        VALUES {$placeholders}
                    ");
                    $stmtIns->execute($valoresInsert);
                    $importados += $stmtIns->rowCount();
                }

                $duplicados = count($registrosImportacao) - $importados;

                $stmtUpd = $pdo_master->prepare("
                    UPDATE financeiro_extratos_importacoes
                    SET total_importado = ?, total_duplicado = ?
                    WHERE id = ?
                ");
                $stmtUpd->execute([$importados, $duplicados, $importacaoId]);

                $datasImportadas = array_keys($datasImportacao);
                sort($datasImportadas);
                $dataInicialImportada = $datasImportadas[0] ?? $dataIni;
                $dataFinalImportada = !empty($datasImportadas) ? end($datasImportadas) : $dataFim;

                header('Location: conciliacao_extratos.php?' . http_build_query([
                    'cbcontador' => $cbcontadorPost,
                    'data_ini' => $dataInicialImportada,
                    'data_fim' => $dataFinalImportada,
                    'dc' => $dcFiltro,
                    'historico' => $historicoFiltro,
                    'situacao' => $situacaoFiltro,
                    'valor_de' => $valorDeFiltro,
                    'valor_ate' => $valorAteFiltro,
                    'ok' => '1',
                    'importados' => $importados,
                    'duplicados' => $duplicados,
                ]));
                exit;
                }
            }
        }
        }
    }
}

if (($_GET['ok'] ?? '') === '1') {
    $mensagemOk = 'Extrato importado. Novos lancamentos: ' . (int)($_GET['importados'] ?? 0) . '. Duplicados ignorados: ' . (int)($_GET['duplicados'] ?? 0) . '.';
}

if (($_GET['ok_regra'] ?? '') === '1') {
    $mensagemOk = 'Regra de importacao da conta salva com sucesso.';
}

if (($_GET['ok_match'] ?? '') === 'manual') {
    $mensagemOk = 'Match conciliado manualmente.';
} elseif (($_GET['ok_match'] ?? '') === 'manual_lote') {
    $mensagemOk = 'Matches manuais conciliados: ' . (int)($_GET['qtd_manual'] ?? 0) . '.';
} elseif (($_GET['ok_match'] ?? '') === 'auto') {
    $mensagemOk = 'Conciliacao automatica segura concluida. Registros conciliados: ' . (int)($_GET['qtd_auto'] ?? 0) . '.';
} elseif (($_GET['ok_match'] ?? '') === 'prioritario') {
    $mensagemOk = 'Conciliacao prioritaria concluida. Registros conciliados: ' . (int)($_GET['qtd_auto'] ?? 0) . '.';
} elseif (($_GET['ok_match'] ?? '') === 'fila') {
    $mensagemOk = 'Conciliacao por fila concluida. Registros conciliados: ' . (int)($_GET['qtd_auto'] ?? 0) . '.';
}

if (($_GET['ok_match_desfeito'] ?? '') === '1') {
    $mensagemOk = 'Match bancario desfeito. Extrato #' . (int)($_GET['extrato_desfeito'] ?? 0) . ' / MOV ' . (int)($_GET['mov_desfeito'] ?? 0) . '.';
}

if (($_GET['ok_recebiveis'] ?? '') === '1') {
    $mensagemOk = 'Recebiveis gerados a partir do extrato bancario: ' . (int)($_GET['qtd_recebiveis'] ?? 0) . '.';
    $duplicadosRecebiveis = (int)($_GET['duplicados_recebiveis'] ?? 0);
    if ($duplicadosRecebiveis > 0) {
        $mensagemOk .= ' Ignorados por ja existirem nos recebiveis: ' . $duplicadosRecebiveis . '.';
    }
}

if (($_GET['ok_recebivel_desfeito'] ?? '') === '1') {
    $mensagemOk = 'Recebivel do extrato desfeito: #' . (int)($_GET['recebimento_desfeito'] ?? 0) . '.';
}

if (($_GET['ok_lancar_bnc001'] ?? '') === '1') {
    $mensagemOk = 'Lancamentos BNC001 criados e conciliados: ' . (int)($_GET['qtd_bnc001'] ?? 0) . '.';
}

$empresasExtrato = $usuarioMaster ? empresasParaRegraExtrato($pdo_master) : [];
$contasRegraExtrato = $usuarioMaster ? contasParaRegraExtrato($pdo_master) : [];
$regrasContaSelecionada = $usuarioMaster && $cbcontador > 0 ? listarRegrasContaExtrato($pdo_master, $empresaId, $cbcontador) : [];
$conflitoDonoContaSelecionada = $usuarioMaster && $cbcontador > 0 ? conflitoDonoContaExtrato($pdo_master, $empresaId, $cbcontador) : null;
$podeAdministrarRegraConta = $usuarioMaster && $cbcontador > 0 && $conflitoDonoContaSelecionada === null;
$bloqueioImportacaoConta = null;
if ($cbcontador > 0) {
    try {
        validarImportacaoContaExtrato($pdo_master, $empresaId, $cbcontador);
    } catch (Throwable $e) {
        $bloqueioImportacaoConta = $e->getMessage();
    }
}

$tiposBncRapido = [];
$contasContrapBncRapido = [];
if ($empresaId === 2) {
    $stmtTiposBncRapido = $pdo_master->prepare("
        SELECT ESCONTADOR, DESCES, TIPOMOV
        FROM armazem_bnc005
        WHERE EMPRESA = ?
          AND TIPOMOV IN ('D', 'C')
          AND COALESCE(REGDISAB, 'N') <> 'S'
        ORDER BY TIPOMOV, DESCES, ESCONTADOR
    ");
    $stmtTiposBncRapido->execute([$empresaId]);
    $tiposBncRapido = $stmtTiposBncRapido->fetchAll(PDO::FETCH_ASSOC);

    $stmtContasContrapBncRapido = $pdo_master->prepare("
        SELECT CBCONTADOR, TRIM(COALESCE(NULLIF(TITULAR, ''), NULLIF(DESCABREV, ''), CONCAT('Conta ', CBCONTADOR))) AS nome_conta
        FROM armazem_bnc002
        WHERE EMPRESA = ?
          AND COALESCE(excluido_firebird, 'N') <> 'S'
          AND COALESCE(CONTABLOQUEADA, 'N') <> 'S'
        ORDER BY nome_conta ASC, CBCONTADOR ASC
    ");
    $stmtContasContrapBncRapido->execute([$empresaId]);
    $contasContrapBncRapido = $stmtContasContrapBncRapido->fetchAll(PDO::FETCH_ASSOC);
}

$paramsExtrato = [$empresaExtratoId];
$whereExtrato = ['e.empresa_id = ?'];

if ($situacaoFiltro === 'pendentes') {
    $whereExtrato[] = "e.conciliado = 'N'";
} elseif ($situacaoFiltro === 'conciliados') {
    $whereExtrato[] = "e.conciliado = 'S'";
}

if ($cbcontador > 0) {
    $whereExtrato[] = 'e.cbcontador = ?';
    $paramsExtrato[] = $cbcontadorExtrato;
}
if ($dataIni !== '') {
    $whereExtrato[] = 'e.data_movimento >= ?';
    $paramsExtrato[] = $dataIniSql;
}
if ($dataFim !== '') {
    $whereExtrato[] = 'e.data_movimento < ?';
    $paramsExtrato[] = $dataFimExclusivoSql;
}
if ($dcFiltro !== '') {
    $whereExtrato[] = 'e.tipo = ?';
    $paramsExtrato[] = $dcFiltro;
}
if ($termosHistoricoFiltro) {
    $whereExtrato[] = condicaoFiltroHistoricoExtrato(['e.historico'], $termosHistoricoFiltro, $paramsExtrato);
}
if ($valorDe !== null) {
    $whereExtrato[] = 'ABS(e.valor) >= ?';
    $paramsExtrato[] = $valorDe;
}
if ($valorAte !== null) {
    $whereExtrato[] = 'ABS(e.valor) <= ?';
    $paramsExtrato[] = $valorAte;
}

$whereExtratoSql = implode(' AND ', $whereExtrato);

$stmtTotalExtrato = $pdo_master->prepare("
    SELECT
        COUNT(*) AS qtd,
        COALESCE(SUM(CASE WHEN e.tipo = 'D' THEN -ABS(e.valor) ELSE ABS(e.valor) END), 0) AS total,
        COALESCE(SUM(CASE WHEN e.tipo = 'C' THEN ABS(e.valor) ELSE 0 END), 0) AS total_credito,
        COALESCE(SUM(CASE WHEN e.tipo = 'D' THEN ABS(e.valor) ELSE 0 END), 0) AS total_debito
    FROM financeiro_extrato_bancario e
    WHERE {$whereExtratoSql}
");
$stmtTotalExtrato->execute($paramsExtrato);
$totalExtratoFiltrado = $stmtTotalExtrato->fetch(PDO::FETCH_ASSOC) ?: ['qtd' => 0, 'total' => 0, 'total_credito' => 0, 'total_debito' => 0];

$exportarExtrato = strtolower((string)($_GET['exportar'] ?? ''));
if (in_array($exportarExtrato, ['csv', 'pdf'], true)) {
    $stmtExportarExtrato = $pdo_master->prepare("
        SELECT
            e.id,
            e.empresa_id,
            e.cbcontador,
            e.data_movimento,
            e.historico,
            e.documento,
            e.tipo,
            e.valor,
            e.conciliado,
            e.bnc001_empresa,
            e.bnc001_movcontador,
            e.recebimento_id,
            c.nome_conta,
            b.DTMOV AS data_sistema,
            b.HISTMOV AS historico_sistema,
            b.TIPOMOV AS tipo_sistema,
            b.VALORMOV AS valor_sistema,
            COALESCE(NULLIF(emp_bnc.nome_fantasia, ''), NULLIF(emp_bnc.razao_social, ''), CONCAT('Empresa ', emp_bnc.id)) AS empresa_sistema_nome
        FROM financeiro_extrato_bancario e
        LEFT JOIN (
            SELECT CBCONTADOR, TRIM(COALESCE(NULLIF(TITULAR, ''), NULLIF(DESCABREV, ''), CONCAT('Conta ', CBCONTADOR))) AS nome_conta
            FROM armazem_bnc002
            WHERE EMPRESA = ?
              AND COALESCE(excluido_firebird, 'N') <> 'S'
              AND COALESCE(CONTABLOQUEADA, 'N') <> 'S'
              AND TRIM(COALESCE(CONTACONTABIL, '')) = '01.01'
        ) c ON c.CBCONTADOR = e.cbcontador
        LEFT JOIN armazem_bnc001 b
          ON b.EMPRESA = COALESCE(e.bnc001_empresa, e.empresa_id)
         AND b.MOVCONTADOR = e.bnc001_movcontador
        LEFT JOIN empresas emp_bnc
          ON emp_bnc.id = COALESCE(e.bnc001_empresa, e.empresa_id)
        WHERE {$whereExtratoSql}
        ORDER BY e.data_movimento DESC, e.id DESC
    ");
    $stmtExportarExtrato->execute(array_merge([$empresaId], $paramsExtrato));
    $linhasExportacao = $stmtExportarExtrato->fetchAll(PDO::FETCH_ASSOC);

    $nomeArquivo = 'extrato_filtrado_' . date('Ymd_His');
    if ($exportarExtrato === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $nomeArquivo . '.csv"');
        echo "\xEF\xBB\xBFsep=;\r\n";

        $saida = fopen('php://output', 'w');
        fputcsv($saida, [
            'ID',
            'Conta',
            'Data',
            'Historico',
            'Documento',
            'D/C',
            'Valor',
            'Situacao',
            'Empresa conciliacao',
            'MOV BNC001',
            'Data sistema',
            'Historico sistema',
            'Recebivel',
        ], ';');

        foreach ($linhasExportacao as $linhaExportacao) {
            $empresaConciliacao = '';
            if (!empty($linhaExportacao['bnc001_movcontador'])) {
                $empresaConciliacao = (string)($linhaExportacao['empresa_sistema_nome'] ?: ('Empresa ' . (int)($linhaExportacao['bnc001_empresa'] ?: $linhaExportacao['empresa_id'])));
            }

            fputcsv($saida, [
                (int)$linhaExportacao['id'],
                (int)$linhaExportacao['cbcontador'] . ' - ' . (string)($linhaExportacao['nome_conta'] ?? ''),
                dataHoraExtratoBanco($linhaExportacao['data_movimento'] ?? null),
                (string)($linhaExportacao['historico'] ?? ''),
                (string)($linhaExportacao['documento'] ?? ''),
                (string)($linhaExportacao['tipo'] ?? ''),
                number_format((float)$linhaExportacao['valor'], 2, ',', '.'),
                (($linhaExportacao['conciliado'] ?? 'N') === 'S') ? 'Conciliado' : 'Pendente',
                $empresaConciliacao,
                $linhaExportacao['bnc001_movcontador'] ? (int)$linhaExportacao['bnc001_movcontador'] : '',
                dataHoraExtratoBanco($linhaExportacao['data_sistema'] ?? null),
                (string)($linhaExportacao['historico_sistema'] ?? ''),
                $linhaExportacao['recebimento_id'] ? (int)$linhaExportacao['recebimento_id'] : '',
            ], ';');
        }
        fclose($saida);
        exit;
    }

    $linhasPdf = [];
    foreach ($linhasExportacao as $linhaExportacao) {
        $vinculo = 'Sem vinculo';
        if (!empty($linhaExportacao['bnc001_movcontador'])) {
            $empresaVinculo = (string)($linhaExportacao['empresa_sistema_nome'] ?: ('Empresa ' . (int)($linhaExportacao['bnc001_empresa'] ?: $linhaExportacao['empresa_id'])));
            $vinculo = $empresaVinculo . ' MOV ' . (int)$linhaExportacao['bnc001_movcontador'];
        } elseif (!empty($linhaExportacao['recebimento_id'])) {
            $vinculo = 'Recebivel #' . (int)$linhaExportacao['recebimento_id'];
        }

        $linhasPdf[] = [
            (string)(int)$linhaExportacao['id'],
            (int)$linhaExportacao['cbcontador'] . ' - ' . (string)($linhaExportacao['nome_conta'] ?? ''),
            dataHoraExtratoBanco($linhaExportacao['data_movimento'] ?? null),
            (string)($linhaExportacao['historico'] ?? ''),
            (string)($linhaExportacao['documento'] ?? ''),
            (string)($linhaExportacao['tipo'] ?? ''),
            moedaExtratoBanco((float)$linhaExportacao['valor']),
            (($linhaExportacao['conciliado'] ?? 'N') === 'S') ? 'Conciliado' : 'Pendente',
            $vinculo,
        ];
    }

    $metadadosPdf = [
        'Conta: ' . ($cbcontador > 0 ? ((string)$cbcontador) : 'Todas') .
            ' | Periodo: ' . ($dataIni !== '' ? date('d/m/Y', strtotime($dataIni)) : 'inicio') .
            ' ate ' . ($dataFim !== '' ? date('d/m/Y', strtotime($dataFim)) : 'fim'),
        'Filtro: D/C ' . ($dcFiltro !== '' ? $dcFiltro : 'Todos') .
            ' | Historico: ' . ($historicoFiltro !== '' ? $historicoFiltro : 'Todos') .
            ' | Situacao: ' . ucfirst($situacaoFiltro) .
            ' | Valor: ' . ($valorDe !== null ? moedaExtratoBanco($valorDe) : 'inicio') .
            ' ate ' . ($valorAte !== null ? moedaExtratoBanco($valorAte) : 'fim'),
        'Quantidade: ' . (int)$totalExtratoFiltrado['qtd'] .
            ' | Saldo C-D: ' . moedaExtratoBanco((float)$totalExtratoFiltrado['total']) .
            ' | Creditos: ' . moedaExtratoBanco((float)$totalExtratoFiltrado['total_credito']) .
            ' | Debitos: ' . moedaExtratoBanco((float)$totalExtratoFiltrado['total_debito']),
    ];

    gerarPdfConciliacaoExtratos(
        'Lancamentos do Extrato Filtrados',
        $metadadosPdf,
        [
            ['titulo' => 'ID', 'largura' => 30, 'limite' => 7],
            ['titulo' => 'Conta', 'largura' => 80, 'limite' => 16],
            ['titulo' => 'Data', 'largura' => 66, 'limite' => 14],
            ['titulo' => 'Historico', 'largura' => 220, 'limite' => 45],
            ['titulo' => 'Doc', 'largura' => 55, 'limite' => 11],
            ['titulo' => 'D/C', 'largura' => 25, 'limite' => 3],
            ['titulo' => 'Valor', 'largura' => 62, 'limite' => 12],
            ['titulo' => 'Situacao', 'largura' => 60, 'limite' => 12],
            ['titulo' => 'Vinculo', 'largura' => 190, 'limite' => 38],
        ],
        $linhasPdf,
        $nomeArquivo
    );
}

$stmtExtrato = $pdo_master->prepare("
    SELECT
        e.*,
        c.nome_conta,
        b.DTMOV AS data_sistema,
        b.HISTMOV AS historico_sistema,
        b.TIPOMOV AS tipo_sistema,
        b.VALORMOV AS valor_sistema,
        COALESCE(NULLIF(emp_bnc.nome_fantasia, ''), NULLIF(emp_bnc.razao_social, ''), CONCAT('Empresa ', emp_bnc.id)) AS empresa_sistema_nome
    FROM financeiro_extrato_bancario e
    LEFT JOIN (
        SELECT CBCONTADOR, TRIM(COALESCE(NULLIF(TITULAR, ''), NULLIF(DESCABREV, ''), CONCAT('Conta ', CBCONTADOR))) AS nome_conta
        FROM armazem_bnc002
        WHERE EMPRESA = ?
          AND COALESCE(excluido_firebird, 'N') <> 'S'
          AND COALESCE(CONTABLOQUEADA, 'N') <> 'S'
          AND TRIM(COALESCE(CONTACONTABIL, '')) = '01.01'
    ) c ON c.CBCONTADOR = e.cbcontador
    LEFT JOIN armazem_bnc001 b
      ON b.EMPRESA = COALESCE(e.bnc001_empresa, e.empresa_id)
     AND b.MOVCONTADOR = e.bnc001_movcontador
    LEFT JOIN empresas emp_bnc
      ON emp_bnc.id = COALESCE(e.bnc001_empresa, e.empresa_id)
    WHERE {$whereExtratoSql}
    ORDER BY e.data_movimento DESC, e.id DESC
    LIMIT 300
");
$stmtExtrato->execute(array_merge([$empresaId], $paramsExtrato));
$extratosPendentes = $stmtExtrato->fetchAll(PDO::FETCH_ASSOC);

$paramsBnc = [$empresaId];
$whereBnc = [
    'b.EMPRESA = ?',
    "(b.deletado IS NULL OR b.deletado <> 'S')",
];
if ($cbcontador > 0) {
    $whereBnc[] = 'b.CBCONTADOR = ?';
    $paramsBnc[] = $cbcontador;
}
if ($dataIni !== '') {
    $whereBnc[] = 'b.DTMOV >= ?';
    $paramsBnc[] = $dataIniSql;
}
if ($dataFim !== '') {
    $whereBnc[] = 'b.DTMOV < ?';
    $paramsBnc[] = $dataFimExclusivoSql;
}
if ($dcFiltro !== '') {
    $whereBnc[] = 'b.TIPOMOV = ?';
    $paramsBnc[] = $dcFiltro;
}
if ($termosHistoricoFiltro) {
    $whereBnc[] = condicaoFiltroHistoricoExtrato(['b.HISTMOV'], $termosHistoricoFiltro, $paramsBnc);
}
if ($valorDe !== null) {
    $whereBnc[] = 'ABS(b.VALORMOV) >= ?';
    $paramsBnc[] = $valorDe;
}
if ($valorAte !== null) {
    $whereBnc[] = 'ABS(b.VALORMOV) <= ?';
    $paramsBnc[] = $valorAte;
}
$whereBncSql = implode(' AND ', $whereBnc);

$stmtTotalBnc = $pdo_master->prepare("
    SELECT
        COUNT(*) AS qtd,
        COALESCE(SUM(CASE WHEN b.TIPOMOV = 'D' THEN -ABS(b.VALORMOV) ELSE ABS(b.VALORMOV) END), 0) AS total,
        COALESCE(SUM(CASE WHEN b.TIPOMOV = 'C' THEN ABS(b.VALORMOV) ELSE 0 END), 0) AS total_credito,
        COALESCE(SUM(CASE WHEN b.TIPOMOV = 'D' THEN ABS(b.VALORMOV) ELSE 0 END), 0) AS total_debito
    FROM armazem_bnc001 b
    WHERE {$whereBncSql}
      AND NOT EXISTS (
          SELECT 1
          FROM financeiro_extrato_bancario e
          WHERE e.bnc001_empresa = b.EMPRESA
            AND e.bnc001_movcontador = b.MOVCONTADOR
            AND e.conciliado = 'S'
      )
");
$stmtTotalBnc->execute($paramsBnc);
$totalBncFiltrado = $stmtTotalBnc->fetch(PDO::FETCH_ASSOC) ?: ['qtd' => 0, 'total' => 0, 'total_credito' => 0, 'total_debito' => 0];

$stmtBnc = $pdo_master->prepare("
    SELECT
        b.MOVCONTADOR,
        b.CBCONTADOR,
        b.DTMOV,
        b.TIPOMOV,
        b.VALORMOV,
        b.HISTMOV,
        b.NUMDOC,
        c.nome_conta
    FROM armazem_bnc001 b
    LEFT JOIN (
        SELECT CBCONTADOR, TRIM(COALESCE(NULLIF(TITULAR, ''), NULLIF(DESCABREV, ''), CONCAT('Conta ', CBCONTADOR))) AS nome_conta
        FROM armazem_bnc002
        WHERE EMPRESA = ?
          AND COALESCE(excluido_firebird, 'N') <> 'S'
          AND COALESCE(CONTABLOQUEADA, 'N') <> 'S'
          AND TRIM(COALESCE(CONTACONTABIL, '')) = '01.01'
    ) c ON c.CBCONTADOR = b.CBCONTADOR
    WHERE {$whereBncSql}
      AND NOT EXISTS (
          SELECT 1
          FROM financeiro_extrato_bancario e
          WHERE e.bnc001_empresa = b.EMPRESA
            AND e.bnc001_movcontador = b.MOVCONTADOR
            AND e.conciliado = 'S'
      )
    ORDER BY b.DTMOV DESC, b.MOVCONTADOR DESC
    LIMIT 300
");
$stmtBnc->execute(array_merge([$empresaId], $paramsBnc));
$sistemaPendentes = $stmtBnc->fetchAll(PDO::FETCH_ASSOC);

$sugestoes = [];
if ($situacaoFiltro !== 'conciliados' && $cbcontador > 0 && $dataIni !== '' && $dataFim !== '') {
    $whereSugestoesFiltros = '';
    $paramsSugestoesFiltros = [];
    $whereSugestoesExtratoFiltros = '';
    $paramsSugestoesExtratoFiltros = [];
    $whereSugestoesAutoFiltroHistorico = '';
    $paramsSugestoesAutoFiltroHistorico = [];

    if ($dcFiltro !== '') {
        $whereSugestoesFiltros .= ' AND e.tipo = ?';
        $paramsSugestoesFiltros[] = $dcFiltro;
        $whereSugestoesExtratoFiltros .= ' AND e.tipo = ?';
        $paramsSugestoesExtratoFiltros[] = $dcFiltro;
    }
    if ($termosHistoricoFiltro) {
        $whereSugestoesFiltros .= ' AND ' . condicaoFiltroHistoricoExtrato(
            ['e.historico', 'b.HISTMOV'],
            $termosHistoricoFiltro,
            $paramsSugestoesFiltros
        );
        $whereSugestoesAutoFiltroHistorico .= ' AND ' . condicaoFiltroHistoricoExtrato(
            ['e.historico_extrato', 'b.HISTMOV'],
            $termosHistoricoFiltro,
            $paramsSugestoesAutoFiltroHistorico
        );
    }

    $stmtSug = $pdo_master->prepare("
        WITH extratos_base AS (
            SELECT
                e.id AS extrato_id,
                e.data_movimento AS data_extrato,
                DATE(e.data_movimento) AS data_match,
                e.valor AS valor_extrato,
                e.tipo AS tipo_extrato,
                e.historico AS historico_extrato,
                ROW_NUMBER() OVER (PARTITION BY DATE(e.data_movimento), e.tipo, e.valor ORDER BY e.id) AS rn,
                COUNT(*) OVER (PARTITION BY DATE(e.data_movimento), e.tipo, e.valor) AS qtd_extrato_grupo
            FROM financeiro_extrato_bancario e
            WHERE e.empresa_id = ?
              AND e.cbcontador = ?
              AND e.conciliado = 'N'
              AND e.bnc001_movcontador IS NULL
              AND e.data_movimento >= ?
              AND e.data_movimento < ?
              {$whereSugestoesExtratoFiltros}
        ),
        sistema_base AS (
            SELECT
                b.MOVCONTADOR,
                DATE(b.DTMOV) AS data_match,
                b.DTMOV,
                b.VALORMOV,
                b.TIPOMOV,
                b.HISTMOV,
                ROW_NUMBER() OVER (PARTITION BY DATE(b.DTMOV), b.TIPOMOV, b.VALORMOV ORDER BY b.DTLANC, b.MOVCONTADOR) AS rn,
                COUNT(*) OVER (PARTITION BY DATE(b.DTMOV), b.TIPOMOV, b.VALORMOV) AS qtd_sistema_grupo
            FROM armazem_bnc001 b FORCE INDEX (idx_bnc001_match_extrato)
            WHERE b.EMPRESA = ?
              AND b.CBCONTADOR = ?
              AND b.DTMOV >= ?
              AND b.DTMOV < ?
              AND (b.deletado IS NULL OR b.deletado <> 'S')
              AND NOT EXISTS (
                  SELECT 1
                  FROM financeiro_extrato_bancario ex2
                  WHERE ex2.bnc001_empresa = b.EMPRESA
                    AND ex2.bnc001_movcontador = b.MOVCONTADOR
                    AND ex2.conciliado = 'S'
              )
        ),
        auto_pares AS (
            SELECT
                e.extrato_id,
                e.data_extrato,
                e.valor_extrato,
                e.tipo_extrato,
                e.historico_extrato,
                b.MOVCONTADOR,
                b.DTMOV,
                b.VALORMOV,
                b.TIPOMOV,
                b.HISTMOV,
                0 AS dias_diferenca,
                e.qtd_extrato_grupo AS qtd_por_extrato,
                b.qtd_sistema_grupo AS qtd_por_sistema,
                'auto' AS tipo_sugestao
            FROM extratos_base e
            INNER JOIN sistema_base b
                ON b.data_match = e.data_match
               AND b.TIPOMOV = e.tipo_extrato
               AND b.VALORMOV = e.valor_extrato
               AND b.rn = e.rn
               AND b.qtd_sistema_grupo = e.qtd_extrato_grupo
            WHERE 1 = 1
              {$whereSugestoesAutoFiltroHistorico}
        ),
        prioritarios AS (
            SELECT
                e.extrato_id,
                e.data_extrato,
                e.valor_extrato,
                e.tipo_extrato,
                e.historico_extrato,
                b.MOVCONTADOR,
                b.DTMOV,
                b.VALORMOV,
                b.TIPOMOV,
                b.HISTMOV,
                0 AS dias_diferenca,
                e.qtd_extrato_grupo AS qtd_por_extrato,
                b.qtd_sistema_grupo AS qtd_por_sistema,
                'prioritario' AS tipo_sugestao
            FROM extratos_base e
            INNER JOIN sistema_base b
                ON b.data_match = e.data_match
               AND b.TIPOMOV = e.tipo_extrato
               AND b.VALORMOV = e.valor_extrato
               AND b.rn = 1
            WHERE e.qtd_extrato_grupo = 1
              AND b.qtd_sistema_grupo > 1
              {$whereSugestoesAutoFiltroHistorico}
        ),
        fila AS (
            SELECT
                e.extrato_id,
                e.data_extrato,
                e.valor_extrato,
                e.tipo_extrato,
                e.historico_extrato,
                b.MOVCONTADOR,
                b.DTMOV,
                b.VALORMOV,
                b.TIPOMOV,
                b.HISTMOV,
                0 AS dias_diferenca,
                e.qtd_extrato_grupo AS qtd_por_extrato,
                b.qtd_sistema_grupo AS qtd_por_sistema,
                'fila' AS tipo_sugestao
            FROM extratos_base e
            INNER JOIN sistema_base b
                ON b.data_match = e.data_match
               AND b.TIPOMOV = e.tipo_extrato
               AND b.VALORMOV = e.valor_extrato
               AND b.rn = e.rn
            WHERE e.qtd_extrato_grupo > 1
              AND b.qtd_sistema_grupo > e.qtd_extrato_grupo
              AND e.rn <= e.qtd_extrato_grupo
              {$whereSugestoesAutoFiltroHistorico}
        ),
        candidatos AS (
            SELECT
                e.id AS extrato_id,
                e.data_movimento AS data_extrato,
                e.valor AS valor_extrato,
                e.tipo AS tipo_extrato,
                e.historico AS historico_extrato,
                b.MOVCONTADOR,
                b.DTMOV,
                b.VALORMOV,
                b.TIPOMOV,
                b.HISTMOV,
                ABS(TIMESTAMPDIFF(DAY, e.data_movimento, b.DTMOV)) AS dias_diferenca,
                COUNT(*) OVER (PARTITION BY e.id) AS qtd_por_extrato,
                COUNT(*) OVER (PARTITION BY b.MOVCONTADOR) AS qtd_por_sistema
            FROM financeiro_extrato_bancario e
            STRAIGHT_JOIN armazem_bnc001 b FORCE INDEX (idx_bnc001_match_extrato)
                ON b.EMPRESA = ?
               AND b.CBCONTADOR = ?
               AND b.VALORMOV = e.valor
               AND b.TIPOMOV = e.tipo
               AND b.DTMOV >= DATE_SUB(e.data_movimento, INTERVAL {$diasJanelaMatchManual} DAY)
               AND b.DTMOV < DATE_ADD(e.data_movimento, INTERVAL " . ($diasJanelaMatchManual + 1) . " DAY)
               AND b.DTMOV >= ?
               AND b.DTMOV < ?
               AND (b.deletado IS NULL OR b.deletado <> 'S')
            WHERE e.empresa_id = ?
              AND e.cbcontador = ?
              AND e.conciliado = 'N'
              AND e.bnc001_movcontador IS NULL
              AND e.data_movimento >= ?
              AND e.data_movimento < ?
              {$whereSugestoesFiltros}
              AND NOT EXISTS (
                  SELECT 1
                  FROM financeiro_extrato_bancario ex2
                  WHERE ex2.bnc001_empresa = b.EMPRESA
                    AND ex2.bnc001_movcontador = b.MOVCONTADOR
                    AND ex2.conciliado = 'S'
              )
              AND NOT EXISTS (
                  SELECT 1
                  FROM auto_pares ap
                  WHERE ap.extrato_id = e.id
                     OR ap.MOVCONTADOR = b.MOVCONTADOR
              )
              AND NOT EXISTS (
                  SELECT 1
                  FROM prioritarios pr
                  WHERE pr.extrato_id = e.id
                     OR pr.MOVCONTADOR = b.MOVCONTADOR
              )
              AND NOT EXISTS (
                  SELECT 1
                  FROM fila fl
                  WHERE fl.extrato_id = e.id
                     OR fl.MOVCONTADOR = b.MOVCONTADOR
              )
        )
        SELECT * FROM auto_pares
        UNION ALL
        SELECT * FROM prioritarios
        UNION ALL
        SELECT * FROM fila
        UNION ALL
        SELECT *,
            'manual' AS tipo_sugestao
        FROM candidatos
        ORDER BY
            CASE tipo_sugestao
                WHEN 'auto' THEN 1
                WHEN 'prioritario' THEN 2
                WHEN 'fila' THEN 3
                ELSE 4
            END,
            dias_diferenca ASC,
            data_extrato DESC
        LIMIT 100
    ");
    $stmtSug->execute(array_merge(
        [$empresaExtratoId, $cbcontadorExtrato, $dataIniSql, $dataFimExclusivoSql],
        $paramsSugestoesExtratoFiltros,
        [$empresaId, $cbcontador, $dataIniSql, $dataFimExclusivoSql],
        $paramsSugestoesAutoFiltroHistorico,
        $paramsSugestoesAutoFiltroHistorico,
        $paramsSugestoesAutoFiltroHistorico,
        [$empresaId, $cbcontador, $dataIniSugestaoSql, $dataFimSugestaoSql, $empresaExtratoId, $cbcontadorExtrato, $dataIniSql, $dataFimExclusivoSql],
        $paramsSugestoesFiltros
    ));
    $sugestoes = $stmtSug->fetchAll(PDO::FETCH_ASSOC);
}

$sugestoesAutomaticas = [];
$sugestoesPrioritarias = [];
$sugestoesFila = [];
$sugestoesManuais = [];
foreach ($sugestoes as $sugestaoContagem) {
    if (($sugestaoContagem['tipo_sugestao'] ?? '') === 'auto') {
        $sugestoesAutomaticas[] = $sugestaoContagem;
    } elseif (($sugestaoContagem['tipo_sugestao'] ?? '') === 'prioritario') {
        $sugestoesPrioritarias[] = $sugestaoContagem;
    } elseif (($sugestaoContagem['tipo_sugestao'] ?? '') === 'fila') {
        $sugestoesFila[] = $sugestaoContagem;
    } else {
        $sugestoesManuais[] = $sugestaoContagem;
    }
}

$qtdSugestoesAutomaticas = count($sugestoesAutomaticas);
$qtdSugestoesPrioritarias = count($sugestoesPrioritarias);
$qtdSugestoesFila = count($sugestoesFila);
$qtdSugestoesManuais = count($sugestoesManuais);

$sugestoesManuaisPorExtrato = [];
foreach ($sugestoesManuais as $sugestaoManual) {
    $extratoIdGrupo = (int)$sugestaoManual['extrato_id'];
    if (!isset($sugestoesManuaisPorExtrato[$extratoIdGrupo])) {
        $sugestoesManuaisPorExtrato[$extratoIdGrupo] = [
            'extrato_id' => $extratoIdGrupo,
            'data_extrato' => $sugestaoManual['data_extrato'],
            'historico_extrato' => $sugestaoManual['historico_extrato'],
            'valor_extrato' => $sugestaoManual['valor_extrato'],
            'tipo_extrato' => $sugestaoManual['tipo_extrato'],
            'opcoes' => [],
        ];
    }
    $sugestoesManuaisPorExtrato[$extratoIdGrupo]['opcoes'][] = $sugestaoManual;
}

require '../../layout/header.php';
?>

<style>
.extrato-bancario-quadro {
    overflow-x: visible;
}

.extrato-bancario-quadro table {
    table-layout: fixed;
    width: 100%;
    font-size: 12px;
}

.extrato-bancario-quadro th,
.extrato-bancario-quadro td {
    white-space: normal;
    overflow-wrap: break-word;
    word-break: normal;
    vertical-align: middle;
}

.extrato-bancario-quadro th:nth-child(1),
.extrato-bancario-quadro td:nth-child(1) {
    width: 38px;
    text-align: center;
}

.extrato-bancario-quadro th:nth-child(2),
.extrato-bancario-quadro td:nth-child(2) {
    width: 38px;
    text-align: center;
}

.extrato-bancario-quadro th:nth-child(3),
.extrato-bancario-quadro td:nth-child(3) {
    width: 56px;
}

.extrato-bancario-quadro th:nth-child(4),
.extrato-bancario-quadro td:nth-child(4) {
    width: 140px;
}

.extrato-bancario-quadro th:nth-child(6),
.extrato-bancario-quadro td:nth-child(6) {
    width: 42px;
    text-align: center;
}

.extrato-bancario-quadro th:nth-child(7),
.extrato-bancario-quadro td:nth-child(7) {
    width: 86px;
    white-space: nowrap;
    text-align: right;
}

.extrato-bancario-quadro th:nth-child(8),
.extrato-bancario-quadro td:nth-child(8) {
    width: 120px;
}

.historico-extrato {
    min-width: 0;
    overflow-wrap: break-word;
}

.extrato-bancario-quadro .badge {
    white-space: normal;
}

.sistema-bnc-quadro {
    overflow-x: visible;
}

.sistema-bnc-quadro table {
    table-layout: fixed;
    width: 100%;
    font-size: 12px;
}

.sistema-bnc-quadro th,
.sistema-bnc-quadro td {
    white-space: normal;
    overflow-wrap: break-word;
    word-break: normal;
    vertical-align: middle;
}

.sistema-bnc-quadro th:nth-child(1),
.sistema-bnc-quadro td:nth-child(1) {
    width: 58px;
}

.sistema-bnc-quadro th:nth-child(2),
.sistema-bnc-quadro td:nth-child(2) {
    width: 112px;
}

.sistema-bnc-quadro th:nth-child(3),
.sistema-bnc-quadro td:nth-child(3) {
    width: 78px;
}

.sistema-bnc-quadro th:nth-child(5),
.sistema-bnc-quadro td:nth-child(5) {
    width: 38px;
    text-align: center;
}

.sistema-bnc-quadro th:nth-child(6),
.sistema-bnc-quadro td:nth-child(6) {
    width: 82px;
    white-space: nowrap;
    text-align: right;
}

.conta-sistema-bnc,
.historico-sistema-bnc {
    min-width: 0;
    overflow-wrap: break-word;
}

.comparacao-extratos-layout {
    width: min(1320px, calc(100vw - 32px));
    max-width: none;
    margin-left: 50%;
    transform: translateX(-50%);
}

@media (max-width: 768px) {
    .extrato-bancario-quadro,
    .sistema-bnc-quadro {
        overflow-x: auto;
    }
}
</style>

<section class="mb-4">
    <div class="p-4 p-lg-5 bg-white border rounded-2 shadow-sm">
        <div class="row align-items-center g-3">
            <div class="col-lg-8">
                <span class="badge text-bg-warning mb-3">Financeiro</span>
                <h1 class="h3 fw-bold mb-2">Conciliacao de Extratos</h1>
                <p class="text-muted mb-0">Importe extratos bancarios e compare com os lancamentos do sistema antes de conciliar.</p>
            </div>
            <div class="col-lg-4 text-lg-end">
                <a href="menu_financeiro.php" class="btn btn-outline-secondary">Voltar</a>
            </div>
        </div>
    </div>
</section>

<?php if ($mensagemOk): ?>
    <div class="alert alert-success"><?= htmlspecialchars($mensagemOk) ?></div>
<?php endif; ?>
<?php if ($mensagemErro): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($mensagemErro) ?></div>
<?php endif; ?>
<?php if ($cbcontador > 0 && $empresaExtratoId !== $empresaId && $regraContaSelecionada): ?>
    <div class="alert alert-info">
        Esta conta esta compartilhada. A tela esta conciliando os lancamentos da empresa logada com o extrato importado pela
        <strong><?= htmlspecialchars((string)$regraContaSelecionada['nome_empresa_dona']) ?></strong>.
    </div>
<?php endif; ?>
<?php if ($bloqueioImportacaoConta !== null): ?>
    <div class="alert alert-warning">
        Importacao bloqueada para esta empresa/conta: <?= htmlspecialchars($bloqueioImportacaoConta) ?>
    </div>
<?php endif; ?>

<section class="mb-4">
    <div class="bg-white border rounded-2 shadow-sm p-3">
        <h2 class="h6 fw-bold mb-3">Importar extrato</h2>
        <form method="POST" enctype="multipart/form-data" class="row g-3 align-items-end">
            <input type="hidden" name="acao" value="importar">
            <div class="col-lg-4">
                <label class="form-label">Conta do extrato</label>
                <select name="cbcontador" class="form-select" required>
                    <option value="">Selecione</option>
                    <?php foreach ($contas as $conta): ?>
                        <option value="<?= (int)$conta['CBCONTADOR'] ?>" <?= $cbcontador === (int)$conta['CBCONTADOR'] ? 'selected' : '' ?>>
                            <?= (int)$conta['CBCONTADOR'] ?> - <?= htmlspecialchars($conta['nome_conta']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-lg-5">
                <label class="form-label">Arquivo CSV ou OFX</label>
                <input type="file" name="arquivo_extrato" class="form-control" accept=".csv,.ofx" required>
                <div class="form-text">CSV generico: colunas data, historico, documento, valor e tipo. OFX usa os campos padrao do extrato.</div>
            </div>
            <div class="col-lg-3">
                <button type="submit" class="btn btn-success w-100" <?= $bloqueioImportacaoConta !== null ? 'disabled' : '' ?>>Importar</button>
            </div>
        </form>
    </div>
</section>

<?php if ($usuarioMaster && $cbcontador > 0 && !$podeAdministrarRegraConta && $conflitoDonoContaSelecionada !== null): ?>
    <div class="alert alert-warning">
        Regra de conta compartilhada: <?= htmlspecialchars($conflitoDonoContaSelecionada) ?>
    </div>
<?php endif; ?>

<?php if ($podeAdministrarRegraConta): ?>
<section class="mb-4">
    <div class="bg-white border rounded-2 shadow-sm p-3">
        <div class="d-flex flex-column flex-lg-row justify-content-between gap-2 mb-3">
            <div>
                <h2 class="h6 fw-bold mb-1">Regra de conta compartilhada</h2>
                <div class="text-muted small">Configure, pela empresa dona, quais empresas e contas podem conciliar usando este extrato importado.</div>
            </div>
            <?php if ($regraContaSelecionada): ?>
                <span class="badge text-bg-info align-self-lg-start">
                    Usando extrato: <?= htmlspecialchars((string)$regraContaSelecionada['nome_empresa_dona']) ?> /
                    <?= (int)$regraContaSelecionada['cbcontador_dona_extrato'] ?> - <?= htmlspecialchars((string)$regraContaSelecionada['nome_conta_dona']) ?>
                </span>
            <?php endif; ?>
        </div>

        <form method="POST" class="row g-3 align-items-end">
            <input type="hidden" name="acao" value="salvar_regra_conta_extrato">
            <div class="col-lg-3">
                <label class="form-label">Conta dona do extrato</label>
                <select name="cbcontador_dona_extrato" class="form-select" required>
                    <option value="">Selecione</option>
                    <?php foreach ($contas as $conta): ?>
                        <?php $contaNumero = (int)$conta['CBCONTADOR']; ?>
                        <option value="<?= $contaNumero ?>" <?= $cbcontador === $contaNumero ? 'selected' : '' ?>>
                            <?= $contaNumero ?> - <?= htmlspecialchars($conta['nome_conta']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text">Somente a empresa logada cadastra as regras das contas dela.</div>
            </div>
            <div class="col-lg-3">
                <label class="form-label">Empresa autorizada</label>
                <select name="empresa_regra_extrato" class="form-select" required>
                    <?php foreach ($empresasExtrato as $empresaExtrato): ?>
                        <option value="<?= (int)$empresaExtrato['id'] ?>" <?= $empresaId === (int)$empresaExtrato['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars((string)$empresaExtrato['nome']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-lg-3">
                <label class="form-label">Conta da empresa autorizada</label>
                <select name="cbcontador_regra" class="form-select" required>
                    <option value="">Selecione</option>
                    <?php foreach ($contasRegraExtrato as $contaRegra): ?>
                        <option value="<?= (int)$contaRegra['CBCONTADOR'] ?>" data-empresa="<?= (int)$contaRegra['EMPRESA'] ?>" <?= ((int)$contaRegra['EMPRESA'] === $empresaId && $cbcontador === (int)$contaRegra['CBCONTADOR']) ? 'selected' : '' ?>>
                            Empresa <?= (int)$contaRegra['EMPRESA'] ?> - <?= (int)$contaRegra['CBCONTADOR'] ?> - <?= htmlspecialchars((string)$contaRegra['nome_conta']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4 col-lg-3">
                <label class="form-label">Empresa autorizada pode importar?</label>
                <select name="permitir_importacao" class="form-select">
                    <option value="N" <?= (($regraContaSelecionada['permitir_importacao'] ?? 'N') !== 'S') ? 'selected' : '' ?>>Nao</option>
                    <option value="S" <?= (($regraContaSelecionada['permitir_importacao'] ?? 'N') === 'S') ? 'selected' : '' ?>>Sim</option>
                </select>
            </div>
            <div class="col-lg-9">
                <label class="form-label">Observacao</label>
                <input type="text" name="observacao_regra" class="form-control" maxlength="255" value="<?= htmlspecialchars((string)($regraContaSelecionada['observacao'] ?? '')) ?>" placeholder="Opcional">
            </div>
            <div class="col-12">
                <button type="submit" class="btn btn-outline-primary">Salvar regra da conta</button>
            </div>
        </form>

        <?php if (!empty($regrasContaSelecionada)): ?>
            <div class="table-responsive mt-3">
                <table class="table table-sm align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Empresa autorizada</th>
                            <th>Conta autorizada</th>
                            <th>Conta dona do extrato</th>
                            <th>Pode importar</th>
                            <th>Observacao</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($regrasContaSelecionada as $regraConta): ?>
                            <tr>
                                <td><?= htmlspecialchars((string)$regraConta['nome_empresa']) ?></td>
                                <td><?= (int)$regraConta['cbcontador'] ?> - <?= htmlspecialchars((string)$regraConta['nome_conta']) ?></td>
                                <td><?= (int)$regraConta['cbcontador_dona_extrato'] ?> - <?= htmlspecialchars((string)$regraConta['nome_conta_dona']) ?></td>
                                <td><?= ($regraConta['permitir_importacao'] ?? 'N') === 'S' ? 'Sim' : 'Nao' ?></td>
                                <td><?= htmlspecialchars((string)($regraConta['observacao'] ?? '')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var empresaSelect = document.querySelector('select[name="empresa_regra_extrato"]');
    var contaSelect = document.querySelector('select[name="cbcontador_regra"]');
    if (!empresaSelect || !contaSelect) {
        return;
    }

    function filtrarContasAutorizadas() {
        var empresa = empresaSelect.value;
        var primeiraVisivel = '';
        Array.prototype.forEach.call(contaSelect.options, function (option) {
            if (!option.value) {
                option.hidden = false;
                return;
            }
            var visivel = option.getAttribute('data-empresa') === empresa;
            option.hidden = !visivel;
            if (visivel && primeiraVisivel === '') {
                primeiraVisivel = option.value;
            }
        });

        var selecionada = contaSelect.options[contaSelect.selectedIndex];
        if (selecionada && selecionada.hidden) {
            contaSelect.value = primeiraVisivel;
        }
    }

    empresaSelect.addEventListener('change', filtrarContasAutorizadas);
    filtrarContasAutorizadas();
});
</script>
<?php endif; ?>

<section class="mb-4">
    <div class="bg-white border rounded-2 shadow-sm p-3">
        <div class="d-flex flex-column flex-lg-row justify-content-between gap-2 mb-3">
            <div>
                <h2 class="h6 fw-bold mb-1">API Inter Extrato</h2>
                <div class="text-muted small">Consulta o extrato bancario do Inter e grava os lancamentos na mesma base usada pelo upload.</div>
            </div>
            <form method="POST" class="d-inline">
                <input type="hidden" name="acao" value="testar_inter_extrato">
                <button type="submit" class="btn btn-outline-primary btn-sm">Testar conexao</button>
            </form>
        </div>

        <form method="POST" enctype="multipart/form-data" class="row g-3 align-items-end mb-3">
            <input type="hidden" name="acao" value="salvar_inter_extrato">
            <input type="hidden" name="cert_path" value="<?= htmlspecialchars((string)($configInterExtrato['cert_path'] ?? '')) ?>">
            <input type="hidden" name="key_path" value="<?= htmlspecialchars((string)($configInterExtrato['key_path'] ?? '')) ?>">

            <div class="col-md-3 col-lg-2">
                <label class="form-label">Ambiente</label>
                <select name="ambiente" class="form-select">
                    <option value="producao" <?= (($configInterExtrato['ambiente'] ?? 'producao') === 'producao') ? 'selected' : '' ?>>Producao</option>
                    <option value="sandbox" <?= (($configInterExtrato['ambiente'] ?? '') === 'sandbox') ? 'selected' : '' ?>>Sandbox</option>
                </select>
            </div>
            <div class="col-md-5 col-lg-3">
                <label class="form-label">Client ID</label>
                <input type="text" name="client_id" class="form-control" value="<?= htmlspecialchars((string)($configInterExtrato['client_id'] ?? '')) ?>">
            </div>
            <div class="col-md-4 col-lg-3">
                <label class="form-label">Client Secret</label>
                <input type="password" name="client_secret" class="form-control" placeholder="<?= !empty($configInterExtrato['client_secret']) ? 'Preenchido - informe apenas para trocar' : '' ?>">
            </div>
            <div class="col-md-4 col-lg-2">
                <label class="form-label">Conta corrente</label>
                <input type="text" name="conta_corrente" class="form-control" value="<?= htmlspecialchars((string)($configInterExtrato['conta_corrente'] ?? '')) ?>">
            </div>
            <div class="col-md-4 col-lg-2">
                <label class="form-label">Ativo</label>
                <select name="ativo" class="form-select">
                    <option value="S" <?= (($configInterExtrato['ativo'] ?? 'S') === 'S') ? 'selected' : '' ?>>Sim</option>
                    <option value="N" <?= (($configInterExtrato['ativo'] ?? '') === 'N') ? 'selected' : '' ?>>Nao</option>
                </select>
            </div>

            <div class="col-md-4">
                <label class="form-label">ZIP chave/certificado</label>
                <input type="file" name="pacote_inter_extrato" class="form-control" accept=".zip">
            </div>
            <div class="col-md-4">
                <label class="form-label">Certificado separado</label>
                <input type="file" name="certificado_inter_extrato" class="form-control" accept=".crt,.pem,.cer,.p12,.pfx">
            </div>
            <div class="col-md-4">
                <label class="form-label">Chave separada</label>
                <input type="file" name="chave_inter_extrato" class="form-control" accept=".key,.pem">
            </div>
            <div class="col-md-4">
                <label class="form-label">Senha do certificado</label>
                <input type="password" name="cert_password" class="form-control" placeholder="<?= !empty($configInterExtrato['cert_password']) ? 'Preenchida - informe apenas para trocar' : '' ?>">
            </div>
            <div class="col-md-8">
                <div class="small text-muted">
                    Certificado: <?= !empty($configInterExtrato['cert_path']) ? 'configurado' : 'nao configurado' ?> |
                    Chave: <?= !empty($configInterExtrato['key_path']) ? 'configurada' : 'nao configurada' ?>
                </div>
            </div>
            <div class="col-12">
                <button type="submit" class="btn btn-secondary">Salvar configuracao Inter Extrato</button>
            </div>
        </form>

        <form method="POST" class="row g-3 align-items-end">
            <input type="hidden" name="acao" value="consultar_inter_extrato">
            <div class="col-lg-4">
                <label class="form-label">Conta do extrato</label>
                <select name="cbcontador" class="form-select" required>
                    <option value="">Selecione</option>
                    <?php foreach ($contas as $conta): ?>
                        <option value="<?= (int)$conta['CBCONTADOR'] ?>" <?= $cbcontador === (int)$conta['CBCONTADOR'] ? 'selected' : '' ?>>
                            <?= (int)$conta['CBCONTADOR'] ?> - <?= htmlspecialchars($conta['nome_conta']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3 col-lg-2">
                <label class="form-label">Data inicial</label>
                <input type="date" name="data_ini" class="form-control" value="<?= htmlspecialchars($dataIni) ?>" required>
            </div>
            <div class="col-md-3 col-lg-2">
                <label class="form-label">Data final</label>
                <input type="date" name="data_fim" class="form-control" value="<?= htmlspecialchars($dataFim) ?>" required>
            </div>
            <div class="col-md-6 col-lg-4">
                <button type="submit" class="btn btn-success w-100" <?= $bloqueioImportacaoConta !== null ? 'disabled' : '' ?> onclick="return confirm('Consultar o extrato no Inter e gravar novos lancamentos?')">
                    Consultar e importar pela API
                </button>
            </div>
        </form>
    </div>
</section>

<section class="mb-4">
    <div class="row g-3">
        <div class="col-md-4">
            <div class="bg-white border rounded-2 shadow-sm p-3 h-100">
                <div class="text-muted small">Extrato bancario filtrado</div>
                <div class="h4 mb-1"><?= moedaExtratoBanco($totalExtratoFiltrado['total'] ?? 0) ?></div>
                <div class="text-muted small">
                    Saldo C - D | <?= number_format((int)($totalExtratoFiltrado['qtd'] ?? 0), 0, ',', '.') ?> lancamento(s)
                </div>
                <div class="small text-muted mt-1">
                    C: <?= moedaExtratoBanco($totalExtratoFiltrado['total_credito'] ?? 0) ?>
                    | D: <?= moedaExtratoBanco($totalExtratoFiltrado['total_debito'] ?? 0) ?>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="bg-white border rounded-2 shadow-sm p-3 h-100">
                <div class="text-muted small">Sistema BNC001 filtrado</div>
                <div class="h4 mb-1"><?= moedaExtratoBanco($totalBncFiltrado['total'] ?? 0) ?></div>
                <div class="text-muted small">
                    Saldo C - D | <?= number_format((int)($totalBncFiltrado['qtd'] ?? 0), 0, ',', '.') ?> lancamento(s)
                </div>
                <div class="small text-muted mt-1">
                    C: <?= moedaExtratoBanco($totalBncFiltrado['total_credito'] ?? 0) ?>
                    | D: <?= moedaExtratoBanco($totalBncFiltrado['total_debito'] ?? 0) ?>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="bg-white border rounded-2 shadow-sm p-3 h-100">
                <div class="text-muted small">Sugestoes automaticas seguras</div>
                <div class="h4 mb-0"><?= $qtdSugestoesAutomaticas ?></div>
                <div class="text-muted small">
                    <?= $qtdSugestoesPrioritarias ?> prioritario(s) |
                    <?= $qtdSugestoesFila ?> por fila |
                    <?= $qtdSugestoesManuais ?> manual(is)
                </div>
            </div>
        </div>
    </div>
</section>

<?php if ($cbcontador > 0 && $situacaoFiltro !== 'conciliados'): ?>
    <section class="mb-4">
        <div class="bg-white border rounded-2 shadow-sm overflow-hidden">
            <div class="p-3 border-bottom bg-light">
                <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-2">
                    <div>
                        <h2 class="h6 fw-bold mb-1">Matches seguros automaticos</h2>
                        <div class="text-muted small">Concilia quando data, conta, valor, D/C e quantidade batem dos dois lados.</div>
                    </div>
                    <form method="POST" onsubmit="return confirm('Conciliar automaticamente apenas matches seguros deste filtro?');">
                        <input type="hidden" name="acao" value="conciliar_auto_seguro">
                        <input type="hidden" name="cbcontador" value="<?= (int)$cbcontador ?>">
                        <button type="submit" class="btn btn-success btn-sm" <?= empty($sugestoesAutomaticas) ? 'disabled' : '' ?>>
                            Conciliar <?= $qtdSugestoesAutomaticas ?> seguro(s)
                        </button>
                    </form>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-primary">
                        <tr>
                            <th>Extrato</th>
                            <th>Data banco</th>
                            <th>Historico banco</th>
                            <th>Sistema</th>
                            <th>Data sistema</th>
                            <th>Historico sistema</th>
                            <th>D/C</th>
                            <th class="text-end">Valor</th>
                            <th>Qtd grupo</th>
                            <th>Dias</th>
                            <th>Acao</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($sugestoesAutomaticas as $sugestao): ?>
                            <tr>
                                <td><?= (int)$sugestao['extrato_id'] ?></td>
                                <td><?= dataHoraExtratoBanco($sugestao['data_extrato']) ?></td>
                                <td><?= htmlspecialchars($sugestao['historico_extrato'] ?: '-') ?></td>
                                <td><?= (int)$sugestao['MOVCONTADOR'] ?></td>
                                <td><?= dataHoraExtratoBanco($sugestao['DTMOV']) ?></td>
                                <td><?= htmlspecialchars($sugestao['HISTMOV'] ?: '-') ?></td>
                                <td><?= htmlspecialchars($sugestao['tipo_extrato']) ?></td>
                                <td class="text-end"><?= moedaExtratoBanco($sugestao['valor_extrato']) ?></td>
                                <td><?= (int)$sugestao['qtd_por_extrato'] ?> x <?= (int)$sugestao['qtd_por_sistema'] ?></td>
                                <td><?= (int)$sugestao['dias_diferenca'] ?></td>
                                <td>
                                    <form method="POST" onsubmit="return confirm('Confirmar conciliacao deste match?');">
                                        <input type="hidden" name="acao" value="conciliar_manual">
                                        <input type="hidden" name="extrato_id" value="<?= (int)$sugestao['extrato_id'] ?>">
                                        <input type="hidden" name="movcontador" value="<?= (int)$sugestao['MOVCONTADOR'] ?>">
                                        <button type="submit" class="btn btn-sm btn-primary">Conciliar</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (empty($sugestoesAutomaticas)): ?>
                            <tr><td colspan="11" class="text-center text-muted py-3">Nenhum match seguro automatico para os filtros atuais.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <section class="mb-4">
        <div class="bg-white border rounded-2 shadow-sm overflow-hidden">
            <div class="p-3 border-bottom bg-light">
                <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-2">
                    <div>
                        <h2 class="h6 fw-bold mb-1">Matches por fila</h2>
                        <div class="text-muted small">Quando o extrato tem mais de um lancamento e o sistema tem mais lancamentos iguais, usa os primeiros BNC001 e deixa o excedente pendente.</div>
                    </div>
                    <form method="POST" onsubmit="return confirm('Conciliar por fila usando os primeiros lancamentos BNC001 e deixando o excedente pendente?');">
                        <input type="hidden" name="acao" value="conciliar_auto_fila">
                        <input type="hidden" name="cbcontador" value="<?= (int)$cbcontador ?>">
                        <button type="submit" class="btn btn-outline-warning btn-sm" <?= empty($sugestoesFila) ? 'disabled' : '' ?>>
                            Conciliar <?= $qtdSugestoesFila ?> por fila
                        </button>
                    </form>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-warning">
                        <tr>
                            <th>Extrato</th>
                            <th>Data banco</th>
                            <th>Historico banco</th>
                            <th>Sistema escolhido</th>
                            <th>Data sistema</th>
                            <th>Historico sistema</th>
                            <th>D/C</th>
                            <th class="text-end">Valor</th>
                            <th>Qtd grupo</th>
                            <th>Acao</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($sugestoesFila as $sugestao): ?>
                            <tr>
                                <td><?= (int)$sugestao['extrato_id'] ?></td>
                                <td><?= dataHoraExtratoBanco($sugestao['data_extrato']) ?></td>
                                <td><?= htmlspecialchars($sugestao['historico_extrato'] ?: '-') ?></td>
                                <td><?= (int)$sugestao['MOVCONTADOR'] ?></td>
                                <td><?= dataHoraExtratoBanco($sugestao['DTMOV']) ?></td>
                                <td><?= htmlspecialchars($sugestao['HISTMOV'] ?: '-') ?></td>
                                <td><?= htmlspecialchars($sugestao['tipo_extrato']) ?></td>
                                <td class="text-end"><?= moedaExtratoBanco($sugestao['valor_extrato']) ?></td>
                                <td><?= (int)$sugestao['qtd_por_extrato'] ?> x <?= (int)$sugestao['qtd_por_sistema'] ?></td>
                                <td>
                                    <form method="POST" onsubmit="return confirm('Confirmar conciliacao por fila deste match?');">
                                        <input type="hidden" name="acao" value="conciliar_manual">
                                        <input type="hidden" name="extrato_id" value="<?= (int)$sugestao['extrato_id'] ?>">
                                        <input type="hidden" name="movcontador" value="<?= (int)$sugestao['MOVCONTADOR'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-warning">Conciliar</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (empty($sugestoesFila)): ?>
                            <tr><td colspan="10" class="text-center text-muted py-3">Nenhum match por fila para os filtros atuais.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <section class="mb-4">
        <div class="bg-white border rounded-2 shadow-sm overflow-hidden">
            <div class="p-3 border-bottom bg-light">
                <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-2">
                    <div>
                        <h2 class="h6 fw-bold mb-1">Matches prioritarios</h2>
                        <div class="text-muted small">Quando existe 1 lancamento no extrato e varios iguais no sistema, concilia o primeiro por data e MOVCONTADOR.</div>
                    </div>
                    <form method="POST" onsubmit="return confirm('Conciliar prioritariamente o primeiro lancamento do sistema em cada grupo duplicado?');">
                        <input type="hidden" name="acao" value="conciliar_auto_prioritario">
                        <input type="hidden" name="cbcontador" value="<?= (int)$cbcontador ?>">
                        <button type="submit" class="btn btn-warning btn-sm" <?= empty($sugestoesPrioritarias) ? 'disabled' : '' ?>>
                            Conciliar <?= $qtdSugestoesPrioritarias ?> prioritario(s)
                        </button>
                    </form>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-warning">
                        <tr>
                            <th>Extrato</th>
                            <th>Data banco</th>
                            <th>Historico banco</th>
                            <th>Sistema escolhido</th>
                            <th>Data sistema</th>
                            <th>Historico sistema</th>
                            <th>D/C</th>
                            <th class="text-end">Valor</th>
                            <th>Qtd grupo</th>
                            <th>Acao</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($sugestoesPrioritarias as $sugestao): ?>
                            <tr>
                                <td><?= (int)$sugestao['extrato_id'] ?></td>
                                <td><?= dataHoraExtratoBanco($sugestao['data_extrato']) ?></td>
                                <td><?= htmlspecialchars($sugestao['historico_extrato'] ?: '-') ?></td>
                                <td><?= (int)$sugestao['MOVCONTADOR'] ?></td>
                                <td><?= dataHoraExtratoBanco($sugestao['DTMOV']) ?></td>
                                <td><?= htmlspecialchars($sugestao['HISTMOV'] ?: '-') ?></td>
                                <td><?= htmlspecialchars($sugestao['tipo_extrato']) ?></td>
                                <td class="text-end"><?= moedaExtratoBanco($sugestao['valor_extrato']) ?></td>
                                <td><?= (int)$sugestao['qtd_por_extrato'] ?> x <?= (int)$sugestao['qtd_por_sistema'] ?></td>
                                <td>
                                    <form method="POST" onsubmit="return confirm('Confirmar conciliacao prioritaria deste match?');">
                                        <input type="hidden" name="acao" value="conciliar_manual">
                                        <input type="hidden" name="extrato_id" value="<?= (int)$sugestao['extrato_id'] ?>">
                                        <input type="hidden" name="movcontador" value="<?= (int)$sugestao['MOVCONTADOR'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-warning">Conciliar</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (empty($sugestoesPrioritarias)): ?>
                            <tr><td colspan="10" class="text-center text-muted py-3">Nenhum match prioritario para os filtros atuais.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <section class="mb-4">
        <div class="bg-white border rounded-2 shadow-sm overflow-hidden">
            <div class="p-3 border-bottom bg-light">
                <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-2">
                    <div>
                        <h2 class="h6 fw-bold mb-1">Conferencia manual guiada</h2>
                        <div class="text-muted small">Cada linha e um lancamento do extrato. Escolha o movimento correto do sistema e concilie varios de uma vez.</div>
                    </div>
                    <button type="submit" form="form-manual-lote" class="btn btn-primary btn-sm" <?= empty($sugestoesManuaisPorExtrato) ? 'disabled' : '' ?>>
                        Conciliar selecionados
                    </button>
                </div>
            </div>
            <div class="table-responsive">
                <form method="POST" id="form-manual-lote" onsubmit="return confirm('Conciliar todos os matches selecionados?');">
                    <input type="hidden" name="acao" value="conciliar_manual_lote">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-primary">
                            <tr>
                                <th>Extrato</th>
                                <th>Data banco</th>
                                <th>Historico banco</th>
                                <th>D/C</th>
                                <th class="text-end">Valor</th>
                                <th style="min-width: 360px;">Escolher lancamento do sistema</th>
                                <th>Motivos</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sugestoesManuaisPorExtrato as $grupoManual): ?>
                                <tr>
                                    <td class="fw-semibold"><?= (int)$grupoManual['extrato_id'] ?></td>
                                    <td><?= dataHoraExtratoBanco($grupoManual['data_extrato']) ?></td>
                                    <td><?= htmlspecialchars($grupoManual['historico_extrato'] ?: '-') ?></td>
                                    <td><?= htmlspecialchars($grupoManual['tipo_extrato']) ?></td>
                                    <td class="text-end"><?= moedaExtratoBanco($grupoManual['valor_extrato']) ?></td>
                                    <td>
                                        <select name="matches[<?= (int)$grupoManual['extrato_id'] ?>]" class="form-select form-select-sm">
                                            <option value="">Nao conciliar agora</option>
                                            <?php foreach ($grupoManual['opcoes'] as $opcaoManual): ?>
                                                <option value="<?= (int)$opcaoManual['MOVCONTADOR'] ?>">
                                                    <?= (int)$opcaoManual['MOVCONTADOR'] ?>
                                                    | <?= dataHoraExtratoBanco($opcaoManual['DTMOV']) ?>
                                                    | <?= htmlspecialchars(mb_substr((string)$opcaoManual['HISTMOV'], 0, 80)) ?>
                                                    | dias <?= (int)$opcaoManual['dias_diferenca'] ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                    <td>
                                        <?php
                                            $temDataProxima = false;
                                            $temDuplicidade = false;
                                            foreach ($grupoManual['opcoes'] as $opcaoManual) {
                                                $temDataProxima = $temDataProxima || (int)($opcaoManual['dias_diferenca'] ?? 0) !== 0;
                                                $temDuplicidade = $temDuplicidade || (int)($opcaoManual['qtd_por_extrato'] ?? 0) > 1 || (int)($opcaoManual['qtd_por_sistema'] ?? 0) > 1;
                                            }
                                        ?>
                                        <?php if ($temDataProxima): ?>
                                            <span class="badge text-bg-secondary">Data proxima</span>
                                        <?php endif; ?>
                                        <?php if ($temDuplicidade): ?>
                                            <span class="badge text-bg-warning">Duplicidade</span>
                                        <?php endif; ?>
                                        <span class="badge text-bg-light border text-dark"><?= count($grupoManual['opcoes']) ?> opcao(oes)</span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (empty($sugestoesManuaisPorExtrato)): ?>
                                <tr><td colspan="7" class="text-center text-muted py-3">Nenhum match manual para os filtros atuais.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </form>
            </div>
            <?php if (!empty($sugestoesManuaisPorExtrato)): ?>
                <div class="p-3 border-top bg-light text-end">
                    <button type="submit" form="form-manual-lote" class="btn btn-primary">Conciliar selecionados</button>
                </div>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<script>
function validarLancamentoBnc001Extrato() {
    var form = document.getElementById('form-lancar-bnc001');
    if (!form) {
        return true;
    }

    var tipoes = form.querySelector('select[name="tipoes_bnc001"]');
    var tipoesSelecionado = tipoes && tipoes.options[tipoes.selectedIndex] ? tipoes.options[tipoes.selectedIndex] : null;
    var tipoMov = tipoesSelecionado ? (tipoesSelecionado.getAttribute('data-tipomov') || '').toUpperCase() : '';
    var selecionados = document.querySelectorAll('input[name="extratos_bnc001[]"][form="form-lancar-bnc001"]:checked');

    if (!tipoes || !tipoes.value) {
        alert('Selecione o TIPOES para lancar no BNC001.');
        return false;
    }
    if (!selecionados.length) {
        alert('Marque ao menos um lancamento na selecao BNC.');
        return false;
    }
    if (tipoMov !== 'D' && tipoMov !== 'C') {
        alert('O TIPOES selecionado nao possui D/C valido.');
        return false;
    }

    for (var i = 0; i < selecionados.length; i++) {
        var tipoExtrato = (selecionados[i].getAttribute('data-tipo') || '').toUpperCase();
        if (tipoExtrato !== tipoMov) {
            alert('Extrato ' + tipoExtrato + ' nao pode ser lancado com TIPOES ' + tipoMov + '. Selecione apenas extratos do mesmo D/C do TIPOES.');
            return false;
        }
    }

    return confirm('Lancar os extratos selecionados no BNC001 e conciliar automaticamente?');
}

function atualizarResumoRecSelecionados() {
    var resumo = document.getElementById('resumo-rec-selecionados');
    var quantidade = document.getElementById('resumo-rec-quantidade');
    var total = document.getElementById('resumo-rec-total');
    var selecionarTodos = document.getElementById('selecionar-todos-rec');
    if (!resumo || !quantidade || !total) {
        return;
    }

    var disponiveis = document.querySelectorAll('input[name="extratos_recebiveis[]"]');
    var selecionados = document.querySelectorAll('input[name="extratos_recebiveis[]"]:checked');
    var valorTotal = 0;
    Array.prototype.forEach.call(selecionados, function (checkbox) {
        valorTotal += Number(checkbox.getAttribute('data-valor') || 0);
    });

    resumo.classList.toggle('d-none', selecionados.length === 0);
    quantidade.textContent = selecionados.length === 1
        ? '1 lancamento'
        : selecionados.length.toLocaleString('pt-BR') + ' lancamentos';
    total.textContent = valorTotal.toLocaleString('pt-BR', {
        style: 'currency',
        currency: 'BRL'
    });

    if (selecionarTodos) {
        selecionarTodos.disabled = disponiveis.length === 0;
        selecionarTodos.textContent = disponiveis.length > 0 && selecionados.length === disponiveis.length
            ? 'Desmarcar todos'
            : 'Selecionar todos';
    }
}

function alternarTodosRec() {
    var disponiveis = document.querySelectorAll('input[name="extratos_recebiveis[]"]');
    var todosMarcados = disponiveis.length > 0 && Array.prototype.every.call(disponiveis, function (checkbox) {
        return checkbox.checked;
    });

    Array.prototype.forEach.call(disponiveis, function (checkbox) {
        checkbox.checked = !todosMarcados;
    });
    atualizarResumoRecSelecionados();
}

document.addEventListener('change', function (event) {
    if (event.target.matches('input[name="extratos_recebiveis[]"]')) {
        atualizarResumoRecSelecionados();
    }
});
document.addEventListener('DOMContentLoaded', atualizarResumoRecSelecionados);
window.addEventListener('pageshow', atualizarResumoRecSelecionados);
</script>

<section class="mb-4">
    <div class="bg-white border rounded-2 shadow-sm p-3">
        <form method="GET" class="row g-3 align-items-end">
            <div class="col-lg-3">
                <label class="form-label">Conta</label>
                <select name="cbcontador" class="form-select">
                    <option value="">Todas</option>
                    <?php foreach ($contas as $conta): ?>
                        <option value="<?= (int)$conta['CBCONTADOR'] ?>" <?= $cbcontador === (int)$conta['CBCONTADOR'] ? 'selected' : '' ?>>
                            <?= (int)$conta['CBCONTADOR'] ?> - <?= htmlspecialchars($conta['nome_conta']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3 col-lg-2">
                <label class="form-label">Data inicial</label>
                <input type="date" name="data_ini" class="form-control" value="<?= htmlspecialchars($dataIni) ?>">
            </div>
            <div class="col-md-3 col-lg-2">
                <label class="form-label">Data final</label>
                <input type="date" name="data_fim" class="form-control" value="<?= htmlspecialchars($dataFim) ?>">
            </div>
            <div class="col-md-3 col-lg-2">
                <label class="form-label">D/C</label>
                <select name="dc" class="form-select">
                    <option value="">Debito e credito</option>
                    <option value="D" <?= $dcFiltro === 'D' ? 'selected' : '' ?>>Debito</option>
                    <option value="C" <?= $dcFiltro === 'C' ? 'selected' : '' ?>>Credito</option>
                </select>
            </div>
            <div class="col-lg-3">
                <label class="form-label">Historico</label>
                <input type="text" name="historico" class="form-control" value="<?= htmlspecialchars($historicoFiltro) ?>" placeholder="Ex.: MAESTRO, ELECTRON, DEB OUTRAS BANDEIRAS">
                <div class="form-text">Separe alternativas por virgula.</div>
            </div>
            <div class="col-md-3 col-lg-2">
                <label class="form-label">Situacao</label>
                <select name="situacao" class="form-select">
                    <option value="pendentes" <?= $situacaoFiltro === 'pendentes' ? 'selected' : '' ?>>Nao conciliados</option>
                    <option value="conciliados" <?= $situacaoFiltro === 'conciliados' ? 'selected' : '' ?>>Conciliados</option>
                    <option value="todos" <?= $situacaoFiltro === 'todos' ? 'selected' : '' ?>>Todos</option>
                </select>
            </div>
            <div class="col-md-3 col-lg-2">
                <label class="form-label">Valor de</label>
                <input type="text" name="valor_de" class="form-control" inputmode="decimal" value="<?= htmlspecialchars($valorDeFiltro) ?>" placeholder="0,00">
            </div>
            <div class="col-md-3 col-lg-2">
                <label class="form-label">Valor ate</label>
                <input type="text" name="valor_ate" class="form-control" inputmode="decimal" value="<?= htmlspecialchars($valorAteFiltro) ?>" placeholder="0,00">
            </div>
            <div class="col-md-3 col-lg-1">
                <button type="submit" class="btn btn-primary w-100">Filtrar</button>
            </div>
            <div class="col-md-3 col-lg-2">
                <a class="btn btn-outline-secondary w-100" href="conciliacao_extratos.php">Limpar filtros</a>
            </div>
            <div class="col-md-3 col-lg-1">
                <a class="btn btn-outline-success w-100" href="conciliacao_extratos.php?<?= htmlspecialchars(queryConciliacaoExtratos(['exportar' => 'csv'])) ?>">CSV</a>
            </div>
            <div class="col-md-3 col-lg-1">
                <a class="btn btn-outline-danger w-100" href="conciliacao_extratos.php?<?= htmlspecialchars(queryConciliacaoExtratos(['exportar' => 'pdf'])) ?>">PDF</a>
            </div>
        </form>
    </div>
</section>

<section class="mb-4 comparacao-extratos-layout">
    <div class="row g-3">
        <div class="col-lg-7">
            <div id="resumo-rec-selecionados" class="d-none bg-white border rounded-2 shadow-sm p-3 mb-3" aria-live="polite">
                <div class="d-flex justify-content-between align-items-center gap-3">
                    <div>
                        <div class="small text-muted">REC selecionados</div>
                        <div id="resumo-rec-quantidade" class="fw-semibold">0 lancamentos</div>
                    </div>
                    <div class="text-end">
                        <div class="small text-muted">Total marcado</div>
                        <div id="resumo-rec-total" class="h5 fw-bold text-success mb-0">R$ 0,00</div>
                    </div>
                </div>
                <div class="mt-2">
                    <label for="complemento-historico-rec" class="form-label small fw-semibold mb-1">Complemento do historico (opcional)</label>
                    <input type="text" id="complemento-historico-rec" name="complemento_historico" form="form-gerar-recebiveis" class="form-control form-control-sm" maxlength="<?= LIMITE_COMPLEMENTO_HISTORICO_EXTRATO ?>">
                </div>
            </div>
            <div class="bg-white border rounded-2 shadow-sm overflow-hidden">
                <div class="p-3 border-bottom bg-light">
                    <form method="POST" id="form-gerar-recebiveis" class="d-none">
                        <input type="hidden" name="acao" value="gerar_recebiveis_banco">
                    </form>
                    <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-2">
                        <div>
                            <h2 class="h6 fw-bold mb-1">
                                Extrato bancario
                                <?php if ($situacaoFiltro === 'conciliados'): ?>
                                    conciliado
                                <?php elseif ($situacaoFiltro === 'todos'): ?>
                                    todos
                                <?php else: ?>
                                    nao conciliado
                                <?php endif; ?>
                            </h2>
                            <div class="text-muted small">Use o filtro de situacao para consultar pendentes, conciliados ou todos os lancamentos.</div>
                            <div class="mt-2 d-flex flex-wrap gap-2">
                                <span class="badge text-bg-light border">
                                    <?= number_format((int)($totalExtratoFiltrado['qtd'] ?? 0), 0, ',', '.') ?> lancamento(s)
                                </span>
                                <span class="badge text-bg-primary">
                                    Saldo C-D: <?= moedaExtratoBanco($totalExtratoFiltrado['total'] ?? 0) ?>
                                </span>
                                <span class="badge text-bg-success">
                                    C: <?= moedaExtratoBanco($totalExtratoFiltrado['total_credito'] ?? 0) ?>
                                </span>
                                <span class="badge text-bg-danger">
                                    D: <?= moedaExtratoBanco($totalExtratoFiltrado['total_debito'] ?? 0) ?>
                                </span>
                            </div>
                        </div>
                        <div class="d-flex gap-2 align-items-center">
                            <select name="cm_recebivel" form="form-gerar-recebiveis" class="form-select form-select-sm" style="width: 120px;">
                                <option value="12" selected>CM 12</option>
                                <option value="7">CM 7</option>
                                <option value="2">CM 2</option>
                                <option value="3">CM 3</option>
                                <option value="6">CM 6</option>
                                <option value="14">CM 14</option>
                            </select>
                            <button type="submit" form="form-gerar-recebiveis" class="btn btn-sm btn-success" onclick="return confirm('Gerar recebiveis para os creditos selecionados?');">
                                Gerar recebiveis
                            </button>
                        </div>
                    </div>
                    <?php if ($empresaId === 2): ?>
                        <form method="POST" id="form-lancar-bnc001" class="mt-3 border rounded-2 bg-white p-2" onsubmit="return validarLancamentoBnc001Extrato();">
                            <input type="hidden" name="acao" value="lancar_extratos_bnc001">
                            <input type="hidden" name="cbcontador" value="<?= (int)$cbcontador ?>">
                            <div class="row g-2 align-items-end">
                                <div class="col-md-5">
                                    <label class="form-label small fw-semibold mb-1">TIPOES para lancamento no BNC001</label>
                                    <select name="tipoes_bnc001" class="form-select form-select-sm" required>
                                        <option value="">Selecione...</option>
                                        <?php foreach ($tiposBncRapido as $tipoRapido): ?>
                                            <option value="<?= (int)$tipoRapido['ESCONTADOR'] ?>" data-tipomov="<?= htmlspecialchars((string)$tipoRapido['TIPOMOV']) ?>">
                                                <?= htmlspecialchars((string)$tipoRapido['TIPOMOV']) ?>
                                                -
                                                <?= (int)$tipoRapido['ESCONTADOR'] ?>
                                                -
                                                <?= htmlspecialchars((string)$tipoRapido['DESCES']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label small fw-semibold mb-1">Conta contrapartida</label>
                                    <select name="contrap_cbcontador_bnc001" class="form-select form-select-sm">
                                        <option value="">Somente se o TIPOES pedir</option>
                                        <?php foreach ($contasContrapBncRapido as $contaContrapRapida): ?>
                                            <option value="<?= (int)$contaContrapRapida['CBCONTADOR'] ?>">
                                                <?= (int)$contaContrapRapida['CBCONTADOR'] ?>
                                                -
                                                <?= htmlspecialchars((string)$contaContrapRapida['nome_conta']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-3 d-grid">
                                    <button type="submit" class="btn btn-sm btn-primary" <?= $cbcontador <= 0 || empty($tiposBncRapido) ? 'disabled' : '' ?>>
                                        Lancar selecionados no BNC001
                                    </button>
                                </div>
                                <div class="col-12">
                                    <label for="complemento-historico-bnc" class="form-label small fw-semibold mb-1">Complemento do historico (opcional)</label>
                                    <input type="text" id="complemento-historico-bnc" name="complemento_historico" class="form-control form-control-sm" maxlength="<?= LIMITE_COMPLEMENTO_HISTORICO_EXTRATO ?>">
                                </div>
                            </div>
                            <div class="small text-muted mt-1">
                                Use a selecao BNC na tabela. Extrato D exige TIPOES D; extrato C exige TIPOES C. Se o TIPOES tiver contrapartida sem conta fixa, informe a conta da contrapartida aqui.
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
                <div class="table-responsive extrato-bancario-quadro">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-primary">
                            <tr>
                                <th class="text-center" style="width: 120px;">
                                    <button type="button" id="selecionar-todos-rec" class="btn btn-outline-primary btn-sm text-nowrap mb-1" onclick="alternarTodosRec()">
                                        Selecionar todos
                                    </button>
                                    <div>REC</div>
                                </th>
                                <th class="text-center" style="width: 45px;">BNC</th>
                                <th>ID</th>
                                <th>Conta / Data</th>
                                <th>Historico</th>
                                <th>D/C</th>
                                <th class="text-end">Valor</th>
                                <th>Status / Vinculos</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($extratosPendentes as $item): ?>
                                <tr>
                                    <td class="text-center">
                                        <?php if (($item['conciliado'] ?? 'N') === 'N' && ($item['tipo'] ?? '') === 'C' && empty($item['recebimento_id'])): ?>
                                            <input type="checkbox" name="extratos_recebiveis[]" form="form-gerar-recebiveis" value="<?= (int)$item['id'] ?>" data-valor="<?= number_format((float)$item['valor'], 2, '.', '') ?>" title="Gerar recebivel">
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($empresaId === 2 && ($item['conciliado'] ?? 'N') === 'N' && empty($item['recebimento_id']) && empty($item['bnc001_movcontador'])): ?>
                                            <input type="checkbox" name="extratos_bnc001[]" form="form-lancar-bnc001" value="<?= (int)$item['id'] ?>" data-tipo="<?= htmlspecialchars((string)$item['tipo']) ?>" title="Lancar no BNC001">
                                        <?php endif; ?>
                                    </td>
                                    <td><?= (int)$item['id'] ?></td>
                                    <td>
                                        <div class="fw-semibold"><?= (int)$item['cbcontador'] ?> - <?= htmlspecialchars($item['nome_conta'] ?: 'Conta') ?></div>
                                        <div class="small text-muted"><?= dataHoraExtratoBanco($item['data_movimento']) ?></div>
                                    </td>
                                    <td class="historico-extrato">
                                        <div><?= htmlspecialchars($item['historico'] ?: '-') ?></div>
                                        <?php if (!empty($item['documento'])): ?>
                                            <div class="small text-muted">Doc: <?= htmlspecialchars($item['documento']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($item['tipo']) ?></td>
                                    <td class="text-end"><?= moedaExtratoBanco($item['valor']) ?></td>
                                    <td>
                                            <?php if (($item['conciliado'] ?? 'N') === 'S'): ?>
                                                <span class="badge text-bg-success">Conciliado</span>
                                                <?php if (!empty($item['bnc001_empresa'])): ?>
                                                    <div class="small fw-semibold text-success mt-1">
                                                        Empresa <?= (int)$item['bnc001_empresa'] ?>
                                                        <?php if (!empty($item['empresa_sistema_nome'])): ?>
                                                            - <?= htmlspecialchars($item['empresa_sistema_nome']) ?>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span class="badge text-bg-warning">Pendente</span>
                                            <?php endif; ?>

                                            <?php if (!empty($item['bnc001_movcontador'])): ?>
                                                <div class="small fw-semibold mt-1">
                                                    MOV <?= (int)$item['bnc001_movcontador'] ?>
                                                    <?php if (!empty($item['bnc001_empresa']) && (int)$item['bnc001_empresa'] !== $empresaId): ?>
                                                        <span class="badge text-bg-info ms-1">Outra empresa</span>
                                                    <?php endif; ?>
                                                </div>
                                                <div class="small text-muted"><?= dataHoraExtratoBanco($item['data_sistema'] ?? null) ?></div>
                                                <div class="small"><?= htmlspecialchars(mb_substr((string)($item['historico_sistema'] ?? ''), 0, 70) ?: '-') ?></div>
                                                <?php if ($usuarioMaster && ($item['conciliado'] ?? 'N') === 'S' && (int)($item['bnc001_empresa'] ?? 0) === $empresaId): ?>
                                                    <button
                                                        type="submit"
                                                        form="form-desfazer-match-bnc001-<?= (int)$item['id'] ?>"
                                                        class="btn btn-outline-danger btn-sm py-0 mt-1"
                                                        onclick="return confirm('Desfazer o match bancario do extrato #<?= (int)$item['id'] ?> com o MOV <?= (int)$item['bnc001_movcontador'] ?>?');"
                                                    >
                                                        Desfazer match
                                                    </button>
                                                <?php endif; ?>
                                            <?php endif; ?>

                                            <?php if (!empty($item['recebimento_id'])): ?>
                                                <div class="mt-1 d-flex flex-wrap gap-1 align-items-center">
                                                    <span class="badge text-bg-success">Recebivel #<?= (int)$item['recebimento_id'] ?></span>
                                                    <?php if ($usuarioMaster && ($item['conciliado'] ?? 'N') !== 'S' && empty($item['bnc001_movcontador'])): ?>
                                                        <button
                                                            type="submit"
                                                            form="form-desfazer-recebivel-extrato-<?= (int)$item['id'] ?>"
                                                            class="btn btn-outline-danger btn-sm py-0"
                                                            onclick="return confirm('Desfazer o recebivel #<?= (int)$item['recebimento_id'] ?> gerado por este extrato?');"
                                                        >
                                                            Desfazer
                                                        </button>
                                                    <?php endif; ?>
                                                </div>
                                            <?php elseif (($item['tipo'] ?? '') !== 'C'): ?>
                                                <div class="mt-1"><span class="badge text-bg-secondary">Recebivel nao aplicavel</span></div>
                                            <?php else: ?>
                                                <div class="mt-1"><span class="badge text-bg-light border text-dark">Recebivel pendente</span></div>
                                            <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (empty($extratosPendentes)): ?>
                                <tr><td colspan="8" class="text-center text-muted py-3">Nenhum extrato bancario encontrado para os filtros atuais.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                    <?php if ($usuarioMaster): ?>
                        <?php foreach ($extratosPendentes as $itemFormDesfazer): ?>
                            <?php if (!empty($itemFormDesfazer['recebimento_id']) && ($itemFormDesfazer['conciliado'] ?? 'N') !== 'S' && empty($itemFormDesfazer['bnc001_movcontador'])): ?>
                                <form method="POST" id="form-desfazer-recebivel-extrato-<?= (int)$itemFormDesfazer['id'] ?>" class="d-none">
                                    <input type="hidden" name="acao" value="desfazer_recebivel_extrato">
                                    <input type="hidden" name="extrato_id" value="<?= (int)$itemFormDesfazer['id'] ?>">
                                    <input type="hidden" name="recebimento_id" value="<?= (int)$itemFormDesfazer['recebimento_id'] ?>">
                                </form>
                            <?php endif; ?>
                            <?php if (!empty($itemFormDesfazer['bnc001_movcontador']) && ($itemFormDesfazer['conciliado'] ?? 'N') === 'S' && (int)($itemFormDesfazer['bnc001_empresa'] ?? 0) === $empresaId): ?>
                                <form method="POST" id="form-desfazer-match-bnc001-<?= (int)$itemFormDesfazer['id'] ?>" class="d-none">
                                    <input type="hidden" name="acao" value="desfazer_match_bnc001">
                                    <input type="hidden" name="extrato_id" value="<?= (int)$itemFormDesfazer['id'] ?>">
                                </form>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="bg-white border rounded-2 shadow-sm overflow-hidden">
                <div class="p-3 border-bottom bg-light">
                    <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-2">
                        <h2 class="h6 fw-bold mb-0">Sistema BNC001 nao conciliado</h2>
                        <div class="d-flex flex-wrap gap-2">
                            <span class="badge text-bg-light border">
                                <?= number_format((int)($totalBncFiltrado['qtd'] ?? 0), 0, ',', '.') ?> lancamento(s)
                            </span>
                            <span class="badge text-bg-primary">
                                Saldo C-D: <?= moedaExtratoBanco($totalBncFiltrado['total'] ?? 0) ?>
                            </span>
                            <span class="badge text-bg-success">
                                C: <?= moedaExtratoBanco($totalBncFiltrado['total_credito'] ?? 0) ?>
                            </span>
                            <span class="badge text-bg-danger">
                                D: <?= moedaExtratoBanco($totalBncFiltrado['total_debito'] ?? 0) ?>
                            </span>
                        </div>
                    </div>
                </div>
                <div class="table-responsive sistema-bnc-quadro">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-primary">
                            <tr>
                                <th>MOV</th>
                                <th>Conta</th>
                                <th>Data</th>
                                <th>Historico</th>
                                <th>D/C</th>
                                <th class="text-end">Valor</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sistemaPendentes as $item): ?>
                                <tr>
                                    <td><?= (int)$item['MOVCONTADOR'] ?></td>
                                    <td class="conta-sistema-bnc">
                                        <div class="fw-semibold"><?= (int)$item['CBCONTADOR'] ?></div>
                                        <div><?= htmlspecialchars($item['nome_conta'] ?: 'Conta') ?></div>
                                    </td>
                                    <td>
                                        <div><?= date('d/m/Y', strtotime((string)$item['DTMOV'])) ?></div>
                                        <div class="small text-muted"><?= date('H:i', strtotime((string)$item['DTMOV'])) ?></div>
                                    </td>
                                    <td class="historico-sistema-bnc"><?= htmlspecialchars($item['HISTMOV'] ?: '-') ?></td>
                                    <td><?= htmlspecialchars($item['TIPOMOV']) ?></td>
                                    <td class="text-end"><?= moedaExtratoBanco($item['VALORMOV']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (empty($sistemaPendentes)): ?>
                                <tr><td colspan="6" class="text-center text-muted py-3">Nenhum lancamento do sistema pendente.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require '../../layout/footer.php'; ?>
