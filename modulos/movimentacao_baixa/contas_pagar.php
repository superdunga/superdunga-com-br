<?php
require '../../config/auth.php';
require '../../config/conexao.php';
require_once '../../config/modulos.php';
require __DIR__ . '/_empresa2_guard.php';
require_once __DIR__ . '/_acertos_lib.php';
require_once __DIR__ . '/_cp_cr_vinculos.php';
require_once __DIR__ . '/_exportacao_filtros.php';

$pdo = $pdo_master;
$empresaId = (int)($_SESSION['empresa_id'] ?? 0);
$usuarioId = (int)($_SESSION['usuario_id'] ?? 0);
mbaGarantirEstrutura($pdo);
mbaGarantirVinculosCpCr($pdo);

function cpbH($valor)
{
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function cpbFloat($valor)
{
    if ($valor === null || $valor === '') {
        return 0.0;
    }
    $valor = trim((string)$valor);
    $valor = str_replace(['R$', ' '], '', $valor);
    if (strpos($valor, ',') !== false) {
        $valor = str_replace('.', '', $valor);
        $valor = str_replace(',', '.', $valor);
    }
    return (float)$valor;
}

function cpbMoeda($valor)
{
    return 'R$ ' . number_format((float)$valor, 2, ',', '.');
}

function cpbData($valor)
{
    return $valor ? date('d/m/Y', strtotime($valor)) : '';
}

function cpbProximoCpcontador(PDO $pdo, $empresaId)
{
    $stmt = $pdo->prepare("SELECT COALESCE(MAX(CPCONTADOR), 0) + 1 FROM armazem_cp001 WHERE EMPRESA = ?");
    $stmt->execute([$empresaId]);
    return (int)$stmt->fetchColumn();
}

function cpbProximoMovcontador(PDO $pdo)
{
    $stmt = $pdo->query("SELECT COALESCE(MAX(MOVCONTADOR), 0) + 1 FROM armazem_bnc001");
    return (int)$stmt->fetchColumn();
}

function cpbInvertirTipomov($tipomov)
{
    return strtoupper((string)$tipomov) === 'D' ? 'C' : 'D';
}

function cpbSomarMesComDia(DateTime $dataBase, $meses, $diaFixo)
{
    $ano = (int)$dataBase->format('Y');
    $mes = (int)$dataBase->format('m') + (int)$meses;

    while ($mes > 12) {
        $mes -= 12;
        $ano++;
    }

    $ultimoDia = cal_days_in_month(CAL_GREGORIAN, $mes, $ano);
    $dia = min(max(1, (int)$diaFixo), $ultimoDia);

    return new DateTime(sprintf('%04d-%02d-%02d', $ano, $mes, $dia));
}

function cpbVencimentoParcela($primeiroVencimento, $indice, $modo, $diaFixo)
{
    $data = new DateTime($primeiroVencimento);

    if ($indice <= 1) {
        return $data->format('Y-m-d');
    }

    if ($modo === 'fixo') {
        $dia = $diaFixo > 0 ? $diaFixo : (int)$data->format('d');
        return cpbSomarMesComDia($data, $indice - 1, $dia)->format('Y-m-d');
    }

    $intervalosDias = [
        '7dias' => 7,
        '10dias' => 10,
        '15dias' => 15,
        '30dias' => 30,
    ];
    $dias = $intervalosDias[$modo] ?? 30;
    $data->modify('+' . ($dias * ($indice - 1)) . ' days');
    return $data->format('Y-m-d');
}

function cpbConferirParcelas($linhas, $quantidade, $valor)
{
    if (!is_array($linhas) || count($linhas) !== $quantidade || $quantidade < 1 || $quantidade > 120) {
        throw new RuntimeException('Confira a quantidade de parcelas.');
    }
    $soma = 0;
    for ($i = 1; $i <= $quantidade; $i++) {
        $data = $linhas[$i]['data'] ?? '';
        $texto = $linhas[$i]['valor'] ?? '';
        if (!is_string($data) || !preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D', $data, $m)
            || !checkdate($m[2], $m[3], $m[1])) {
            throw new RuntimeException("Confira o vencimento da parcela $i.");
        }
        if (!is_string($texto) || !preg_match('/^[0-9]{1,12}([,.][0-9]{1,2})?$/D', $texto) || cpbFloat($texto) <= 0) {
            throw new RuntimeException("Confira o valor da parcela $i.");
        }
        $soma += (int)round(cpbFloat($texto) * 100);
    }
    if ($soma !== (int)round($valor * 100) || $valor != round($valor, 2)) {
        throw new RuntimeException('A soma das parcelas deve ser igual ao valor da compra.');
    }
}

function cpbBuscarFornecedor(PDO $pdo, $empresaId, $fcontador)
{
    $stmt = $pdo->prepare("
        SELECT *
        FROM armazem_cp003
        WHERE EMPRESA = ?
          AND FCONTADOR = ?
          AND COALESCE(excluido_firebird, 'N') <> 'S'
          AND COALESCE(INATIVO, 'N') <> 'S'
        LIMIT 1
    ");
    $stmt->execute([$empresaId, $fcontador]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function cpbBuscarTipoes(PDO $pdo, $empresaId, $tipoes)
{
    $stmt = $pdo->prepare("
        SELECT *
        FROM armazem_bnc005
        WHERE EMPRESA = ?
          AND ESCONTADOR = ?
          AND TIPOMOV = 'D'
          AND COALESCE(REGDISAB, 'N') <> 'S'
          AND COALESCE(excluido_firebird, 'N') <> 'S'
        LIMIT 1
    ");
    $stmt->execute([$empresaId, $tipoes]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function cpbValidar(PDO $pdo, $empresaId, array $dados, $permitirTipoesContrapartida = false)
{
    $erros = [];
    $qtdParcelas = max(1, (int)($dados['qtd_parcelas'] ?? 1));

    if (empty($dados['dtcompra'])) {
        $erros[] = 'Informe a data da compra.';
    }
    if (empty($dados['dtvenc'])) {
        $erros[] = 'Informe a data de vencimento.';
    }
    if (empty($dados['fcontador']) || !cpbBuscarFornecedor($pdo, $empresaId, (int)$dados['fcontador'])) {
        $erros[] = 'Informe um fornecedor valido.';
    }
    $tipoesCadastro = empty($dados['tipoes']) ? false : cpbBuscarTipoes($pdo, $empresaId, (int)$dados['tipoes']);
    if (!$tipoesCadastro) {
        $erros[] = 'Informe um TIPOES valido.';
    } elseif (!$permitirTipoesContrapartida && mbaTipoesExigeOrigemControlada($tipoesCadastro)) {
        $erros[] = mbaMensagemTipoesOrigemControlada();
    }
    if (cpbFloat($dados['valor']) <= 0) {
        $erros[] = 'Informe um valor maior que zero.';
    }
    if ($qtdParcelas > 120) {
        $erros[] = 'Numero de parcelas invalido.';
    }
    if ($qtdParcelas > 1 && !in_array(($dados['vencimento_modo'] ?? ''), ['fixo', '7dias', '10dias', '15dias', '30dias'], true)) {
        $erros[] = 'Informe como calcular o vencimento das proximas parcelas.';
    }
    if ($qtdParcelas > 1 && ($dados['vencimento_modo'] ?? '') === 'fixo') {
        $diaFixo = (int)($dados['dia_fixo'] ?? 0);
        if ($diaFixo < 1 || $diaFixo > 31) {
            $erros[] = 'Informe um dia fixo valido para o vencimento.';
        }
    }
    if (trim((string)($dados['titulo'] ?? '')) === '') {
        $erros[] = 'Informe o documento/titulo.';
    }

    return $erros;
}

function cpbSalvar(PDO $pdo, $empresaId, $usuarioId, array $dados, $cpcontadorEdicao = null, $permitirTipoesContrapartida = false)
{
    $erros = cpbValidar($pdo, $empresaId, $dados, $permitirTipoesContrapartida);
    if ($erros) {
        throw new RuntimeException(implode(' ', $erros));
    }

    $valor = cpbFloat($dados['valor']);
    $qtdParcelas = max(1, (int)($dados['qtd_parcelas'] ?? 1));
    $titulo = trim((string)$dados['titulo']);
    $observacao = trim((string)($dados['observacao'] ?? ''));
    $notaFiscal = trim((string)($dados['notafiscal'] ?? ''));
    $parcela = trim((string)($dados['parcela'] ?? '1/1'));
    $numParcela = (int)($dados['numparcela'] ?? 1);
    $numParcela = max(1, $numParcela);

    if ($cpcontadorEdicao) {
        if (mbaVinculoCpCr($pdo,(int)$empresaId,'CP',(int)$cpcontadorEdicao))throw new RuntimeException('CP vinculado a um CR nao pode ser editado isoladamente.');
        $stmt = $pdo->prepare("
            SELECT *
            FROM armazem_cp001
            WHERE EMPRESA = ?
              AND CPCONTADOR = ?
              AND TIPODOCORIGEM = 'SUPERDUNGA'
              AND CONTROLE = 'MOVIMENTACAO_BAIXA'
              AND COALESCE(excluido_firebird, 'N') <> 'S'
            LIMIT 1
        ");
        $stmt->execute([$empresaId, $cpcontadorEdicao]);
        $atual = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$atual) {
            throw new RuntimeException('Titulo nao encontrado para edicao.');
        }

        if (($atual['STATUS'] ?? '') === 'QT') {
            throw new RuntimeException('Titulo quitado nao pode ser editado nesta tela.');
        }

        $stmt = $pdo->prepare("
            UPDATE armazem_cp001
            SET DTCOMPRA = ?,
                DTEMISSAO = ?,
                DTVENC = ?,
                FCONTADOR = ?,
                TIPOES = ?,
                TITULO = ?,
                NOTAFISCAL = ?,
                OBSERVACAO = ?,
                NUMPARCELA = ?,
                PARCELA = ?,
                VALORCOMPRA = ?,
                VLRPARCELA = ?,
                VLRRESTANTE = ?,
                USERALT = ?,
                DTALT = NOW(),
                REGSTAMP = NOW()
            WHERE EMPRESA = ?
              AND CPCONTADOR = ?
        ");
        $stmt->execute([
            $dados['dtcompra'],
            $dados['dtcompra'],
            $dados['dtvenc'],
            (int)$dados['fcontador'],
            (int)$dados['tipoes'],
            $titulo,
            $notaFiscal !== '' ? $notaFiscal : null,
            $observacao !== '' ? $observacao : null,
            $numParcela,
            $parcela,
            $valor,
            $valor,
            $valor,
            $usuarioId ?: null,
            $empresaId,
            $cpcontadorEdicao,
        ]);

        return (int)$cpcontadorEdicao;
    }

    $valorParcela = round($valor / $qtdParcelas, 2);
    $totalParcelas = [];
    for ($i = 1; $i <= $qtdParcelas; $i++) {
        $totalParcelas[$i] = $valorParcela;
    }
    $diferenca = round($valor - array_sum($totalParcelas), 2);
    $totalParcelas[$qtdParcelas] = round($totalParcelas[$qtdParcelas] + $diferenca, 2);

    $previa = $dados['previa_cp'] ?? null;
    if ($previa !== null) {
        cpbConferirParcelas($previa, $qtdParcelas, $valor);
    }
    $cpcontadores = [];
    $modoVencimento = $dados['vencimento_modo'] ?? '30dias';
    $diaFixo = (int)($dados['dia_fixo'] ?? 0);

    $stmt = $pdo->prepare("
        INSERT INTO armazem_cp001 (
            EMPRESA, CPCONTADOR, DTCOMPRA, NUMPARCELA, TITULO, VALORCOMPRA,
            FCONTADOR, OBSERVACAO, DTEMISSAO, VLRPARCELA, PARCELA, DTVENC,
            VLRRESTANTE, VLRPAGO, STATUS, TIPODOCORIGEM, NUMDOCORIGEM, CONTROLE,
            TIPOCP, TIPOES, NOTAFISCAL, REGSTAMP, REGIMPORT, USERLANC, DTLANC,
            USERALT, DTALT, CHAVEINTEGRACAO, financeiro_verificado, excluido_firebird
        ) VALUES (
            ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 'AB', 'SUPERDUNGA', ?, 'MOVIMENTACAO_BAIXA',
            'CP', ?, ?, NOW(), 'S', ?, NOW(), ?, NOW(), ?, 'N', 'N'
        )
    ");

    for ($i = 1; $i <= $qtdParcelas; $i++) {
        $cpcontador = cpbProximoCpcontador($pdo, $empresaId);
        $cpcontadores[] = $cpcontador;
        $chave = 'MOVBAIXA-CP-' . $empresaId . '-' . $cpcontador;
        $parcelaAtual = $qtdParcelas === 1 ? '1/1' : $i . '/' . $qtdParcelas;
        $vencimentoParcela = cpbVencimentoParcela($dados['dtvenc'], $i, $modoVencimento, $diaFixo);
        $valorAtual = $totalParcelas[$i];
        if ($previa !== null) {
            $valorAtual = cpbFloat($previa[$i]['valor']);
            $vencimentoParcela = $previa[$i]['data'];
        }

        $stmt->execute([
            $empresaId,
            $cpcontador,
            $dados['dtcompra'],
            $i,
            $titulo,
            $valor,
            (int)$dados['fcontador'],
            $observacao !== '' ? $observacao : null,
            $dados['dtcompra'],
            $valorAtual,
            $parcelaAtual,
            $vencimentoParcela,
            $valorAtual,
            $cpcontador,
            (int)$dados['tipoes'],
            $notaFiscal !== '' ? $notaFiscal : null,
            $usuarioId ?: null,
            $usuarioId ?: null,
            $chave,
        ]);
    }

    return $cpcontadores;
}

function cpbCarregarTitulosParaBaixa(PDO $pdo, $empresaId, array $cpcontadores)
{
    $cpcontadores = array_values(array_unique(array_filter(array_map('intval', $cpcontadores))));
    if (!$cpcontadores) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($cpcontadores), '?'));
    $stmt = $pdo->prepare("
        SELECT cp.*,
               COALESCE(NULLIF(f.APELIDO, ''), f.NOME, CONCAT('Fornecedor ', cp.FCONTADOR)) AS fornecedor_nome
        FROM armazem_cp001 cp
        LEFT JOIN armazem_cp003 f
          ON f.EMPRESA = cp.EMPRESA
         AND f.FCONTADOR = cp.FCONTADOR
        WHERE cp.EMPRESA = ?
          AND cp.CPCONTADOR IN ($placeholders)
          AND COALESCE(cp.excluido_firebird, 'N') <> 'S'
          AND COALESCE(cp.STATUS, 'AB') <> 'QT'
        ORDER BY cp.DTVENC ASC, cp.CPCONTADOR ASC
    ");
    $stmt->execute(array_merge([$empresaId], $cpcontadores));
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function cpbBuscarContaBaixa(PDO $pdo, $empresaId, $cbcontador)
{
    $stmt = $pdo->prepare("
        SELECT *
        FROM armazem_bnc002
        WHERE EMPRESA = ?
          AND CBCONTADOR = ?
          AND COALESCE(CONTABLOQUEADA, 'N') <> 'S'
          AND COALESCE(excluido_firebird, 'N') <> 'S'
        LIMIT 1
    ");
    $stmt->execute([$empresaId, $cbcontador]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function cpbBaixarTitulos(PDO $pdo, $empresaId, $usuarioId, array $dados)
{
    $cpcontadores = array_values(array_unique(array_filter(array_map('intval', (array)($dados['cpcontadores'] ?? [])))));
    if (!$cpcontadores) {
        throw new RuntimeException('Selecione ao menos um titulo para baixar.');
    }

    $dataBaixa = $dados['data_baixa'] ?? '';
    if (!$dataBaixa) {
        throw new RuntimeException('Informe a data da baixa.');
    }

    $cbcontador = (int)($dados['cbcontador_baixa'] ?? 0);
    if (!$cbcontador || !cpbBuscarContaBaixa($pdo, $empresaId, $cbcontador)) {
        throw new RuntimeException('Informe uma conta valida para baixa.');
    }

    $tipoesBaixa = (int)($dados['tipoes_baixa'] ?? 0);
    $valoresBaixa = is_array($dados['valor_baixa'] ?? null) ? $dados['valor_baixa'] : [];
    $titulos = cpbCarregarTitulosParaBaixa($pdo, $empresaId, $cpcontadores);
    if (!$titulos) {
        throw new RuntimeException('Nenhum titulo aberto encontrado para baixa.');
    }

    $pdo->beginTransaction();

    try {
        $baixados = [];

        foreach ($titulos as $titulo) {
            $tipoesOriginal = (int)($titulo['TIPOES'] ?? 0);
            $tipoOriginal = $tipoesOriginal > 0 ? cpbBuscarTipoes($pdo, $empresaId, $tipoesOriginal) : false;
            $tipoes = mbaResolverTipoesBaixa($tipoOriginal,$tipoesOriginal,$tipoesBaixa,'CP',(int)$titulo['CPCONTADOR']);
            if ($tipoes <= 0) {
                throw new RuntimeException('O titulo CP #' . (int)$titulo['CPCONTADOR'] . ' nao possui TIPOES. Informe um TIPOES para a baixa.');
            }

            $tipo = cpbBuscarTipoes($pdo, $empresaId, $tipoes);
            if (!$tipo || empty($tipo['TIPOMOV'])) {
                throw new RuntimeException('O TIPOES ' . $tipoes . ' nao possui TIPOMOV configurado.');
            }

            $tipomovPrincipal = strtoupper((string)$tipo['TIPOMOV']);
            $contrapTipoes = !empty($tipo['CONTRAP_TIPOES']) ? (int)$tipo['CONTRAP_TIPOES'] : 0;
            $exigeContrap = $contrapTipoes > 0;
            if (mbaVinculoCpCrValidoNaBaixa($pdo,(int)$empresaId,'CP',(int)$titulo['CPCONTADOR'],$tipoes,$contrapTipoes)) {
                $exigeContrap = false;
            }
            if (($titulo['TIPODOCORIGEM'] ?? '') === 'SUPERDUNGA'
                && ($titulo['CONTROLE'] ?? '') === 'MOV_BAIXA_CONTRAPARTIDA') {
                if ($tipoes !== $tipoesOriginal || $tipomovPrincipal !== 'D' || $contrapTipoes <= 0) {
                    throw new RuntimeException('Mantenha o TIPOES original para baixar o CP de contrapartida #' . (int)$titulo['CPCONTADOR'] . '.');
                }
                $stmtOrigem = $pdo->prepare("
                    SELECT 1
                    FROM mov_baixa_contrapartidas v
                    INNER JOIN armazem_bnc001 b
                        ON b.EMPRESA = v.empresa_id AND b.MOVCONTADOR = v.movcontador
                    WHERE v.empresa_id = ?
                      AND v.tipo_contrapartida = 'CP'
                      AND v.contador_contrapartida = ?
                      AND ABS(v.valor - ?) < 0.01
                      AND b.TIPOMOV = 'C'
                      AND b.TIPOES = ?
                      AND COALESCE(b.deletado, 'N') <> 'S'
                    LIMIT 1
                ");
                $stmtOrigem->execute([$empresaId, (int)$titulo['CPCONTADOR'], (float)$titulo['VALORCOMPRA'], $contrapTipoes]);
                if (!$stmtOrigem->fetchColumn()) {
                    throw new RuntimeException('A contrapartida original do CP #' . (int)$titulo['CPCONTADOR'] . ' nao foi encontrada. Baixa nao realizada.');
                }
                $exigeContrap = false;
            }
            $contrapCbcontador = $exigeContrap ? (int)($tipo['CONTRAP_CBCONTADOR'] ?? 0) : 0;
            $contrapTipomov = null;

            if ($exigeContrap) {
                if ($contrapCbcontador <= 0 || !cpbBuscarContaBaixa($pdo, $empresaId, $contrapCbcontador)) {
                    throw new RuntimeException('O TIPOES ' . $tipoes . ' exige contrapartida, mas nao possui conta de investimento/contrapartida valida.');
                }
                $tipoContrap = mbaBuscarTipoes($pdo, $empresaId, $contrapTipoes);
                if (!$tipoContrap) {
                    throw new RuntimeException('O TIPOES de contrapartida ' . $contrapTipoes . ' nao foi encontrado.');
                }
                $contrapTipomov = strtoupper((string)($tipo['CONTRAP_TIPOMOV'] ?: cpbInvertirTipomov($tipomovPrincipal)));
                if (strtoupper((string)$tipoContrap['TIPOMOV']) !== $contrapTipomov) {
                    throw new RuntimeException('O TIPOES de contrapartida ' . $contrapTipoes . ' possui natureza incompativel.');
                }
            }

            $valor = (float)($titulo['VLRRESTANTE'] ?? 0);
            if ($valor <= 0) {
                $valor = (float)($titulo['VLRPARCELA'] ?? 0);
            }
            $valorInformado = $valoresBaixa[(int)$titulo['CPCONTADOR']] ?? null;
            if ($valorInformado !== null && trim((string)$valorInformado) !== '') {
                $valor = cpbFloat($valorInformado);
            }
            if ($valor <= 0) {
                throw new RuntimeException('Informe um valor valido para o CP #' . (int)$titulo['CPCONTADOR'] . '.');
            }

            $movcontador = cpbProximoMovcontador($pdo);
            $documento = $titulo['TITULO'] ?: ($titulo['NOTAFISCAL'] ?: $titulo['CPCONTADOR']);
            $historico = trim('BAIXA CP ' . (int)$titulo['CPCONTADOR'] . ' - ' . ($titulo['fornecedor_nome'] ?? '') . ' - ' . $documento);

            $stmtBnc = $pdo->prepare("
                INSERT INTO armazem_bnc001 (
                    EMPRESA, MOVCONTADOR, DTMOV, NUMDOC, TIPOMOV, CBCONTADOR, TIPOES,
                    FCONTADOR, HISTMOV, VALORMOV, TIPODOCORIGEM, NUMDOCORIGEM, REGSTAMP,
                    USERBNCLANC, CONTRAPARTIDA, ORIGEMCPART, DTLANC, DTPROCESSADO, deletado
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'CP001', ?, NOW(),
                    ?, ?, 0, NOW(), NOW(), 'N'
                )
            ");
            $stmtBnc->execute([
                $empresaId,
                $movcontador,
                $dataBaixa,
                $documento,
                $tipomovPrincipal,
                $cbcontador,
                $tipoes,
                (int)$titulo['FCONTADOR'],
                $historico,
                $valor,
                (int)$titulo['CPCONTADOR'],
                $usuarioId ?: null,
                $exigeContrap ? 'S' : 'N',
            ]);

            if ($exigeContrap) {
                $movcontadorContrap = cpbProximoMovcontador($pdo);
                $stmtBnc->execute([
                    $empresaId,
                    $movcontadorContrap,
                    $dataBaixa,
                    $documento,
                    $contrapTipomov,
                    $contrapCbcontador,
                    $contrapTipoes,
                    (int)$titulo['FCONTADOR'],
                    'CONTRAPARTIDA - ' . $historico,
                    $valor,
                    (int)$titulo['CPCONTADOR'],
                    $usuarioId ?: null,
                    'N',
                ]);

                $pdo->prepare("
                    UPDATE armazem_bnc001
                    SET ORIGEMCPART = ?
                    WHERE EMPRESA = ?
                      AND MOVCONTADOR = ?
                ")->execute([$movcontador, $empresaId, $movcontadorContrap]);
            }

            $stmtCp = $pdo->prepare("
                UPDATE armazem_cp001
                SET STATUS = 'QT',
                    DTPAGTO = ?,
                    VLRPAGO = ?,
                    VLRRESTANTE = 0,
                    CBCONTADOR = ?,
                    TIPOES = ?,
                    USERALT = ?,
                    DTALT = NOW(),
                    REGSTAMP = NOW()
                WHERE EMPRESA = ?
                  AND CPCONTADOR = ?
            ");
            $stmtCp->execute([
                $dataBaixa,
                $valor,
                $cbcontador,
                $tipoes,
                $usuarioId ?: null,
                $empresaId,
                (int)$titulo['CPCONTADOR'],
            ]);

            $baixados[] = (int)$titulo['CPCONTADOR'];
        }

        $pdo->commit();
        return $baixados;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function cpbAgruparTitulos(PDO $pdo, $empresaId, $usuarioId, array $dados)
{
    $cpcontadores = array_values(array_unique(array_filter(array_map('intval', (array)($dados['cpcontadores'] ?? [])))));
    if (count($cpcontadores) < 2) {
        throw new RuntimeException('Selecione ao menos dois titulos para agrupar.');
    }

    $novoVencimento = $dados['novo_vencimento'] ?? '';
    $novoTitulo = trim((string)($dados['novo_titulo'] ?? ''));
    $observacao = trim((string)($dados['observacao_agrupamento'] ?? ''));
    $tipoes = (int)($dados['tipoes_agrupamento'] ?? 0);

    if ($novoVencimento === '') {
        throw new RuntimeException('Informe o vencimento do novo titulo.');
    }
    if ($novoTitulo === '') {
        throw new RuntimeException('Informe o documento/titulo do agrupamento.');
    }
    $tipoesCadastro = $tipoes > 0 ? cpbBuscarTipoes($pdo, $empresaId, $tipoes) : false;
    if (!$tipoesCadastro) {
        throw new RuntimeException('Informe um TIPOES valido para o novo titulo.');
    }
    if (mbaTipoesExigeOrigemControlada($tipoesCadastro)) {
        throw new RuntimeException(mbaMensagemTipoesOrigemControlada());
    }

    $titulos = cpbCarregarTitulosParaBaixa($pdo, $empresaId, $cpcontadores);
    if (count($titulos) !== count($cpcontadores)) {
        throw new RuntimeException('Um ou mais titulos selecionados nao estao abertos para agrupamento.');
    }

    $fornecedores = array_values(array_unique(array_map(static function ($titulo) {
        return (int)($titulo['FCONTADOR'] ?? 0);
    }, $titulos)));
    if (count($fornecedores) !== 1 || (int)$fornecedores[0] <= 0) {
        throw new RuntimeException('Para agrupar, todos os titulos devem ser do mesmo fornecedor.');
    }

    $total = 0.0;
    $origens = [];
    foreach ($titulos as $titulo) {
        if (($titulo['CONTROLE'] ?? '') === 'AGRUPADO_MOV_BAIXA') {
            throw new RuntimeException('O CP #' . (int)$titulo['CPCONTADOR'] . ' ja esta agrupado.');
        }
        $valor = (float)($titulo['VLRRESTANTE'] ?? 0);
        if ($valor <= 0) {
            $valor = (float)($titulo['VLRPARCELA'] ?? 0);
        }
        if ($valor <= 0) {
            throw new RuntimeException('O CP #' . (int)$titulo['CPCONTADOR'] . ' nao possui valor para agrupamento.');
        }
        $total += $valor;
        $origens[] = (int)$titulo['CPCONTADOR'];
    }
    $total = round($total, 2);

    $pdo->beginTransaction();
    try {
        $novoCpcontador = cpbProximoCpcontador($pdo, $empresaId);
        $chave = 'MOVBAIXA-CP-AGRUP-' . $empresaId . '-' . $novoCpcontador;
        $obsNovo = trim(($observacao !== '' ? $observacao . ' | ' : '') . 'Agrupa CP ' . implode(', CP ', $origens));

        $stmtNovo = $pdo->prepare("
            INSERT INTO armazem_cp001 (
                EMPRESA, CPCONTADOR, DTCOMPRA, NUMPARCELA, TITULO, VALORCOMPRA,
                FCONTADOR, OBSERVACAO, DTEMISSAO, VLRPARCELA, PARCELA, DTVENC,
                VLRRESTANTE, VLRPAGO, STATUS, TIPODOCORIGEM, NUMDOCORIGEM, CONTROLE,
                TIPOCP, TIPOES, REGSTAMP, REGIMPORT, USERLANC, DTLANC, USERALT, DTALT,
                CHAVEINTEGRACAO, financeiro_verificado, excluido_firebird
            ) VALUES (
                ?, ?, CURDATE(), 1, ?, ?, ?, ?, CURDATE(), ?, '1/1', ?,
                ?, 0, 'AB', 'SUPERDUNGA', ?, 'AGRUPAMENTO_MOV_BAIXA',
                'CP', ?, NOW(), 'S', ?, NOW(), ?, NOW(), ?, 'N', 'N'
            )
        ");
        $stmtNovo->execute([
            $empresaId,
            $novoCpcontador,
            $novoTitulo,
            $total,
            (int)$fornecedores[0],
            $obsNovo,
            $total,
            $novoVencimento,
            $total,
            $novoCpcontador,
            $tipoes,
            $usuarioId ?: null,
            $usuarioId ?: null,
            $chave,
        ]);

        $stmtOrigem = $pdo->prepare("
            UPDATE armazem_cp001
            SET STATUS = 'QT',
                VLRPAGO = COALESCE(NULLIF(VLRRESTANTE, 0), VLRPARCELA, 0),
                VLRRESTANTE = 0,
                NUMDOCORIGEM = ?,
                CONTROLE = 'AGRUPADO_MOV_BAIXA',
                OBSERVACAO = TRIM(CONCAT(COALESCE(OBSERVACAO, ''), CASE WHEN COALESCE(OBSERVACAO, '') <> '' THEN ' | ' ELSE '' END, ?)),
                USERALT = ?,
                DTALT = NOW(),
                REGSTAMP = NOW()
            WHERE EMPRESA = ?
              AND CPCONTADOR = ?
        ");
        foreach ($titulos as $titulo) {
            $stmtOrigem->execute([
                $novoCpcontador,
                'Agrupado no CP #' . $novoCpcontador,
                $usuarioId ?: null,
                $empresaId,
                (int)$titulo['CPCONTADOR'],
            ]);
        }

        $pdo->commit();
        return $novoCpcontador;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function cpbTituloVinculadoAcerto(PDO $pdo, $empresaId, $cpcontador)
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM armazem_bnc001 b
        INNER JOIN financeiro_acertos_extrato_itens ai
            ON ai.empresa_id = b.EMPRESA
           AND ai.movcontador = b.MOVCONTADOR
        INNER JOIN financeiro_acertos_extrato a
            ON a.id = ai.acerto_id
           AND a.status = 'ATIVO'
        WHERE b.EMPRESA = ?
          AND b.TIPODOCORIGEM = 'CP001'
          AND b.NUMDOCORIGEM = ?
          AND COALESCE(b.deletado, 'N') <> 'S'
    ");
    $stmt->execute([$empresaId, (string)(int)$cpcontador]);
    return (int)$stmt->fetchColumn() > 0;
}

function cpbMovimentosBaixaPorTitulo(PDO $pdo, $empresaId, array $cpcontadores)
{
    $cpcontadores = array_values(array_unique(array_filter(array_map('intval', $cpcontadores))));
    if (!$cpcontadores) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($cpcontadores), '?'));
    $stmt = $pdo->prepare("
        SELECT
            b.NUMDOCORIGEM AS cpcontador,
            b.MOVCONTADOR,
            b.DTMOV,
            b.CBCONTADOR,
            COALESCE(c.DESCABREV, c.TITULAR, CONCAT('Conta ', b.CBCONTADOR)) AS conta_nome,
            b.TIPOES,
            t.DESCES AS tipoes_desc,
            b.TIPOMOV,
            b.ORIGEMCPART,
            b.HISTMOV,
            b.VALORMOV,
            a.id AS acerto_id
        FROM armazem_bnc001 b
        LEFT JOIN armazem_bnc002 c
          ON c.EMPRESA = b.EMPRESA
         AND c.CBCONTADOR = b.CBCONTADOR
        LEFT JOIN armazem_bnc005 t
          ON t.EMPRESA = b.EMPRESA
         AND t.ESCONTADOR = b.TIPOES
        LEFT JOIN financeiro_acertos_extrato_itens ai
          ON ai.empresa_id = b.EMPRESA
         AND ai.movcontador = b.MOVCONTADOR
        LEFT JOIN financeiro_acertos_extrato a
          ON a.id = ai.acerto_id
         AND a.status = 'ATIVO'
        WHERE b.EMPRESA = ?
          AND b.TIPODOCORIGEM = 'CP001'
          AND b.NUMDOCORIGEM IN ($placeholders)
          AND COALESCE(b.deletado, 'N') <> 'S'
        ORDER BY b.NUMDOCORIGEM, b.DTMOV, b.MOVCONTADOR
    ");
    $stmt->execute(array_merge([$empresaId], array_map('strval', $cpcontadores)));

    $porTitulo = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $movimento) {
        $porTitulo[(int)$movimento['cpcontador']][] = $movimento;
    }

    return $porTitulo;
}

function cpbMovimentoConciliadoExtrato(PDO $pdo, $empresaId, $movcontador)
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM financeiro_extrato_bancario
        WHERE bnc001_empresa = ?
          AND bnc001_movcontador = ?
          AND conciliado = 'S'
    ");
    $stmt->execute([$empresaId, $movcontador]);
    return (int)$stmt->fetchColumn() > 0;
}

function cpbExcluirTitulo(PDO $pdo, $empresaId, $usuarioId, $cpcontador)
{
    if (mbaVinculoCpCr($pdo,(int)$empresaId,'CP',(int)$cpcontador))return mbaExcluirParCpCr($pdo,(int)$empresaId,(int)$usuarioId,'CP',(int)$cpcontador);
    $stmt = $pdo->prepare("
        SELECT *
        FROM armazem_cp001
        WHERE EMPRESA = ?
          AND CPCONTADOR = ?
          AND COALESCE(excluido_firebird, 'N') <> 'S'
        LIMIT 1
    ");
    $stmt->execute([$empresaId, $cpcontador]);
    $titulo = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$titulo) {
        throw new RuntimeException('Titulo nao encontrado para exclusao.');
    }

    if (($titulo['STATUS'] ?? '') === 'QT') {
        throw new RuntimeException('Titulo quitado nao pode ser excluido.');
    }

    if (($titulo['TIPODOCORIGEM'] ?? '') !== 'SUPERDUNGA' || ($titulo['CONTROLE'] ?? '') !== 'MOVIMENTACAO_BAIXA') {
        throw new RuntimeException('Somente titulos criados pelo Mov/Baixa podem ser excluidos nesta tela.');
    }

    if (cpbTituloVinculadoAcerto($pdo, $empresaId, $cpcontador)) {
        throw new RuntimeException('Titulo vinculado a acerto ativo nao pode ser excluido.');
    }

    $acertoMovBaixa = mbaAcertoFechadoPorTitulo($pdo, $empresaId, 'CP', (int)$cpcontador);
    if ($acertoMovBaixa !== null) {
        throw new RuntimeException("Titulo vinculado ao acerto Cliente x Fornecedor #{$acertoMovBaixa} nao pode ser excluido.");
    }

    $stmt = $pdo->prepare("
        UPDATE armazem_cp001
        SET excluido_firebird = 'S',
            data_exclusao_firebird = NOW(),
            motivo_sync = 'EXCLUIDO_MOVIMENTACAO_BAIXA',
            USERALT = ?,
            DTALT = NOW(),
            REGSTAMP = NOW()
        WHERE EMPRESA = ?
          AND CPCONTADOR = ?
    ");
    $stmt->execute([$usuarioId ?: null, $empresaId, $cpcontador]);
}

function cpbExcluirBaixaTitulo(PDO $pdo, $empresaId, $usuarioId, $movcontador)
{
    $stmt = $pdo->prepare("
        SELECT b.*, cp.CPCONTADOR, cp.VLRPARCELA
        FROM armazem_bnc001 b
        INNER JOIN armazem_cp001 cp
            ON cp.EMPRESA = b.EMPRESA
           AND cp.CPCONTADOR = CAST(b.NUMDOCORIGEM AS UNSIGNED)
        WHERE b.EMPRESA = ?
          AND b.MOVCONTADOR = ?
          AND b.TIPODOCORIGEM = 'CP001'
          AND COALESCE(b.deletado, 'N') <> 'S'
        LIMIT 1
    ");
    $stmt->execute([$empresaId, $movcontador]);
    $baixa = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$baixa) {
        throw new RuntimeException('Baixa nao encontrada para exclusao.');
    }

    if ((int)($baixa['ORIGEMCPART'] ?? 0) > 0) {
        throw new RuntimeException('Exclua a baixa principal para desfazer tambem a contrapartida.');
    }

    $stmtAcerto = $pdo->prepare("
        SELECT COUNT(*)
        FROM financeiro_acertos_extrato_itens ai
        INNER JOIN financeiro_acertos_extrato a
            ON a.id = ai.acerto_id
           AND a.status = 'ATIVO'
        WHERE ai.empresa_id = ?
          AND ai.movcontador = ?
    ");
    $stmtAcerto->execute([$empresaId, $movcontador]);
    if ((int)$stmtAcerto->fetchColumn() > 0) {
        throw new RuntimeException('Baixa vinculada a acerto ativo nao pode ser excluida.');
    }

    $acertoMovBaixa = mbaAcertoFechadoPorMovimento($pdo, $empresaId, (int)$movcontador);
    if ($acertoMovBaixa !== null) {
        throw new RuntimeException("Baixa vinculada ao acerto Cliente x Fornecedor #{$acertoMovBaixa} nao pode ser excluida.");
    }

    $stmtContrapAcerto = $pdo->prepare("
        SELECT COUNT(*)
        FROM armazem_bnc001 b
        INNER JOIN financeiro_acertos_extrato_itens ai
            ON ai.empresa_id = b.EMPRESA
           AND ai.movcontador = b.MOVCONTADOR
        INNER JOIN financeiro_acertos_extrato a
            ON a.id = ai.acerto_id
           AND a.status = 'ATIVO'
        WHERE b.EMPRESA = ?
          AND b.ORIGEMCPART = ?
          AND COALESCE(b.deletado, 'N') <> 'S'
    ");
    $stmtContrapAcerto->execute([$empresaId, $movcontador]);
    if ((int)$stmtContrapAcerto->fetchColumn() > 0) {
        throw new RuntimeException('Contrapartida vinculada a acerto ativo nao pode ser excluida.');
    }

    if (cpbMovimentoConciliadoExtrato($pdo, $empresaId, $movcontador)) {
        throw new RuntimeException('Baixa conciliada com extrato bancario nao pode ser excluida. Desfaca a conciliacao bancaria antes de excluir.');
    }

    $stmtContrapConciliada = $pdo->prepare("
        SELECT b.MOVCONTADOR
        FROM armazem_bnc001 b
        INNER JOIN financeiro_extrato_bancario e
            ON e.bnc001_empresa = b.EMPRESA
           AND e.bnc001_movcontador = b.MOVCONTADOR
           AND e.conciliado = 'S'
        WHERE b.EMPRESA = ?
          AND b.ORIGEMCPART = ?
          AND COALESCE(b.deletado, 'N') <> 'S'
        LIMIT 1
    ");
    $stmtContrapConciliada->execute([$empresaId, $movcontador]);
    if ($stmtContrapConciliada->fetchColumn()) {
        throw new RuntimeException('Contrapartida conciliada com extrato bancario nao pode ser excluida. Desfaca a conciliacao bancaria antes de excluir.');
    }

    $cpcontador = (int)$baixa['CPCONTADOR'];
    $valorParcela = (float)($baixa['VLRPARCELA'] ?? 0);

    $pdo->beginTransaction();
    try {
        $stmtDelete = $pdo->prepare("
            UPDATE armazem_bnc001
            SET deletado = 'S',
                data_delecao_firebird = NOW(),
                motivo_sync = 'BAIXA_CP_EXCLUIDA_MOVIMENTACAO_BAIXA',
                USERBNCALT = ?,
                DTALT = NOW(),
                REGSTAMP = NOW()
            WHERE EMPRESA = ?
              AND MOVCONTADOR = ?
        ");
        $stmtDelete->execute([$usuarioId ?: null, $empresaId, $movcontador]);
        $pdo->prepare("
            UPDATE armazem_bnc001
            SET deletado = 'S',
                data_delecao_firebird = NOW(),
                motivo_sync = 'BAIXA_CP_CONTRAPARTIDA_EXCLUIDA_MOVIMENTACAO_BAIXA',
                USERBNCALT = ?,
                DTALT = NOW(),
                REGSTAMP = NOW()
            WHERE EMPRESA = ?
              AND ORIGEMCPART = ?
              AND COALESCE(deletado, 'N') <> 'S'
        ")->execute([$usuarioId ?: null, $empresaId, $movcontador]);

        $stmtCp = $pdo->prepare("
            UPDATE armazem_cp001
            SET STATUS = 'AB',
                DTPAGTO = NULL,
                VLRPAGO = 0,
                VLRRESTANTE = ?,
                CBCONTADOR = NULL,
                USERALT = ?,
                DTALT = NOW(),
                REGSTAMP = NOW()
            WHERE EMPRESA = ?
              AND CPCONTADOR = ?
        ");
        $stmtCp->execute([$valorParcela, $usuarioId ?: null, $empresaId, $cpcontador]);

        $pdo->commit();
        return [$cpcontador, $movcontador];
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

$mensagem = (string)($_SESSION['contas_pagar_flash'] ?? '');
unset($_SESSION['contas_pagar_flash']);
$erro = '';
$titulosBaixa = [];
$idsBaixaSelecionados = [];
$titulosAgrupamento = [];
$idsAgrupamentoSelecionados = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? 'salvar_titulo';

    if ($acao === 'preparar_baixa') {
        $idsBaixaSelecionados = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['cpcontadores'] ?? [])))));
        $titulosBaixa = cpbCarregarTitulosParaBaixa($pdo, $empresaId, $idsBaixaSelecionados);
        if (!$titulosBaixa) {
            $erro = 'Selecione ao menos um titulo aberto para baixa.';
        }
    } elseif ($acao === 'preparar_agrupamento') {
        $idsAgrupamentoSelecionados = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['cpcontadores'] ?? [])))));
        $titulosAgrupamento = cpbCarregarTitulosParaBaixa($pdo, $empresaId, $idsAgrupamentoSelecionados);
        if (count($titulosAgrupamento) < 2) {
            $erro = 'Selecione ao menos dois titulos abertos para agrupar.';
        }
    } elseif ($acao === 'confirmar_baixa') {
        try {
            $baixados = cpbBaixarTitulos($pdo, $empresaId, $usuarioId, $_POST);
            $mensagem = count($baixados) . ' titulo(s) baixado(s): #' . implode(', #', $baixados) . '.';
        } catch (Throwable $e) {
            $erro = $e->getMessage();
            $idsBaixaSelecionados = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['cpcontadores'] ?? [])))));
            $titulosBaixa = cpbCarregarTitulosParaBaixa($pdo, $empresaId, $idsBaixaSelecionados);
        }
    } elseif ($acao === 'confirmar_agrupamento') {
        try {
            $novoCp = cpbAgruparTitulos($pdo, $empresaId, $usuarioId, $_POST);
            $mensagem = 'Titulos agrupados no novo CP #' . (int)$novoCp . '.';
        } catch (Throwable $e) {
            $erro = $e->getMessage();
            $idsAgrupamentoSelecionados = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['cpcontadores'] ?? [])))));
            $titulosAgrupamento = cpbCarregarTitulosParaBaixa($pdo, $empresaId, $idsAgrupamentoSelecionados);
        }
    } elseif ($acao === 'excluir_titulo') {
        try {
            $cpcontadorExcluir = (int)($_POST['cpcontador'] ?? 0);
            $parExcluido=cpbExcluirTitulo($pdo, $empresaId, $usuarioId, $cpcontadorExcluir);
            $mensagem = $parExcluido ? 'Par CP #' . $parExcluido[0] . ' e CR #' . $parExcluido[1] . ' excluido com sucesso.' : 'Titulo CP #' . $cpcontadorExcluir . ' excluido com sucesso.';
        } catch (Throwable $e) {
            $erro = $e->getMessage();
        }
    } elseif ($acao === 'excluir_baixa') {
        try {
            $movcontadorExcluir = (int)($_POST['movcontador'] ?? 0);
            list($cpcontadorReaberto, $movcontadorExcluido) = cpbExcluirBaixaTitulo($pdo, $empresaId, $usuarioId, $movcontadorExcluir);
            $mensagem = 'Baixa MOV #' . $movcontadorExcluido . ' excluida e titulo CP #' . $cpcontadorReaberto . ' reaberto.';
        } catch (Throwable $e) {
            $erro = $e->getMessage();
        }
    } else {
        try {
            $cpcontadorEdicao = !empty($_POST['cpcontador_edicao']) ? (int)$_POST['cpcontador_edicao'] : null;
            $gerarCr=!$cpcontadorEdicao && ($_POST['gerar_cr']??'')==='S';
            if($gerarCr){
                $cliente=(int)($_POST['clicontador_cr']??0);
                $dadosPareados=$_POST;$dadosPareados['tipoes']=mbaTipoesParCpCr($pdo,$empresaId)['cp'];
                $pdo->beginTransaction();
                try{$resultado=cpbSalvar($pdo,$empresaId,$usuarioId,$dadosPareados,null,true);$crCriados=mbaCriarCrDosCp($pdo,$empresaId,$usuarioId,$resultado,$cliente);$pdo->commit();}
                catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
            }elseif ($cpcontadorEdicao) {
                $resultado=cpbSalvar($pdo, $empresaId, $usuarioId, $_POST, $cpcontadorEdicao);
            } else {
                $pdo->beginTransaction();
                try {
                    $resultado = cpbSalvar($pdo, $empresaId, $usuarioId, $_POST);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
            }
            $mensagem = $cpcontadorEdicao
                ? 'Titulo CP #' . (int)$resultado . ' atualizado com sucesso.'
                : count($resultado) . ' CP(s) gravado(s): #' . implode(', #', array_map('intval', $resultado)) . '.' . ($gerarCr?' CR(s) vinculados: #'.implode(', #',$crCriados).'.':'');
            $_SESSION['contas_pagar_flash'] = $mensagem;
            header('Location: contas_pagar.php');
            exit;
        } catch (Throwable $e) {
            $erro = $e->getMessage();
        }
    }
}

$stmtFornecedores = $pdo->prepare("
    SELECT FCONTADOR, COALESCE(NULLIF(APELIDO, ''), NOME, CONCAT('Fornecedor ', FCONTADOR)) AS nome
    FROM armazem_cp003
    WHERE EMPRESA = ?
      AND COALESCE(excluido_firebird, 'N') <> 'S'
      AND COALESCE(INATIVO, 'N') <> 'S'
    ORDER BY nome, FCONTADOR
");
$stmtFornecedores->execute([$empresaId]);
$fornecedores = $stmtFornecedores->fetchAll(PDO::FETCH_ASSOC);

$stmtTipoes = $pdo->prepare("
    SELECT ESCONTADOR, DESCES, TIPOMOV, CONTRAP_TIPOES, CONTRAP_CBCONTADOR
    FROM armazem_bnc005
    WHERE EMPRESA = ?
      AND TIPOMOV = 'D'
      AND COALESCE(REGDISAB, 'N') <> 'S'
      AND COALESCE(excluido_firebird, 'N') <> 'S'
    ORDER BY DESCES, ESCONTADOR
");
$stmtTipoes->execute([$empresaId]);
$tipos = $stmtTipoes->fetchAll(PDO::FETCH_ASSOC);
$tiposPorId = [];
foreach ($tipos as $tipo) {
    $tiposPorId[(int)$tipo['ESCONTADOR']] = $tipo;
}

$stmtClientesReembolso=$pdo->prepare("SELECT CLICONTADOR,COALESCE(NULLIF(APELIDO,''),NOME,CONCAT('Cliente ',CLICONTADOR)) nome FROM armazem_cr002 WHERE EMPRESA=? AND COALESCE(excluido_firebird,'N')<>'S' ORDER BY nome,CLICONTADOR");
$stmtClientesReembolso->execute([$empresaId]);$clientesReembolso=$stmtClientesReembolso->fetchAll(PDO::FETCH_ASSOC);
$tipoesPar=null;try{$tipoesPar=mbaTipoesParCpCr($pdo,$empresaId);}catch(RuntimeException $e){}

$stmtContas = $pdo->prepare("
    SELECT CBCONTADOR, NUMERO, DESCABREV, TITULAR
    FROM armazem_bnc002
    WHERE EMPRESA = ?
      AND COALESCE(CONTABLOQUEADA, 'N') <> 'S'
      AND COALESCE(excluido_firebird, 'N') <> 'S'
    ORDER BY DESCABREV, NUMERO, CBCONTADOR
");
$stmtContas->execute([$empresaId]);
$contasBaixa = $stmtContas->fetchAll(PDO::FETCH_ASSOC);

$editarCpcontador = isset($_GET['editar']) ? (int)$_GET['editar'] : 0;
$tituloEdicao = null;

if ($editarCpcontador > 0) {
    $stmt = $pdo->prepare("
        SELECT *
        FROM armazem_cp001
        WHERE EMPRESA = ?
          AND CPCONTADOR = ?
          AND TIPODOCORIGEM = 'SUPERDUNGA'
          AND CONTROLE = 'MOVIMENTACAO_BAIXA'
          AND COALESCE(excluido_firebird, 'N') <> 'S'
        LIMIT 1
    ");
    $stmt->execute([$empresaId, $editarCpcontador]);
    $tituloEdicao = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$tituloEdicao) {
        $erro = $erro ?: 'Titulo nao encontrado para edicao.';
    }
}

$form = [
    'cpcontador_edicao' => $tituloEdicao['CPCONTADOR'] ?? '',
    'dtcompra' => $tituloEdicao ? date('Y-m-d', strtotime($tituloEdicao['DTCOMPRA'])) : date('Y-m-d'),
    'dtvenc' => $tituloEdicao && !empty($tituloEdicao['DTVENC']) ? date('Y-m-d', strtotime($tituloEdicao['DTVENC'])) : date('Y-m-d'),
    'fcontador' => $tituloEdicao['FCONTADOR'] ?? '',
    'tipoes' => $tituloEdicao['TIPOES'] ?? '',
    'titulo' => $tituloEdicao['TITULO'] ?? '',
    'notafiscal' => $tituloEdicao['NOTAFISCAL'] ?? '',
    'numparcela' => $tituloEdicao['NUMPARCELA'] ?? 1,
    'parcela' => $tituloEdicao['PARCELA'] ?? '1/1',
    'valor' => $tituloEdicao ? number_format((float)$tituloEdicao['VLRPARCELA'], 2, ',', '.') : '',
    'observacao' => $tituloEdicao['OBSERVACAO'] ?? '',
    'qtd_parcelas' => 1,
    'vencimento_modo' => 'fixo',
    'dia_fixo' => $tituloEdicao && !empty($tituloEdicao['DTVENC']) ? date('d', strtotime($tituloEdicao['DTVENC'])) : date('d'),
];

$fFornecedor = trim((string)($_GET['fornecedor'] ?? ''));
$fDocumento = trim((string)($_GET['documento'] ?? ''));
$fTipoes = trim((string)($_GET['tipoes'] ?? ''));
$fValorMin = trim((string)($_GET['valor_min'] ?? ''));
$fValorMax = trim((string)($_GET['valor_max'] ?? ''));
$fUsarData = ($_GET['usar_data'] ?? '') === 'S';
$fCompraIni = $_GET['compra_ini'] ?? '';
$fCompraFim = $_GET['compra_fim'] ?? '';
$fVencIni = $_GET['venc_ini'] ?? '';
$fVencFim = $_GET['venc_fim'] ?? '';
$fStatus = $_GET['status'] ?? '';
$fOrigem = $_GET['origem'] ?? 'todos';

$where = [
    "cp.EMPRESA = ?",
    "COALESCE(cp.excluido_firebird, 'N') <> 'S'",
];
$params = [$empresaId];

if ($fOrigem === 'movimentacao_baixa') {
    $where[] = "cp.TIPODOCORIGEM = 'SUPERDUNGA'";
    $where[] = "cp.CONTROLE = 'MOVIMENTACAO_BAIXA'";
} elseif ($fOrigem === 'superdunga') {
    $where[] = "cp.TIPODOCORIGEM = 'SUPERDUNGA'";
} elseif ($fOrigem === 'cartao') {
    $where[] = "cp.TIPODOCORIGEM = 'CARTAO'";
} elseif ($fOrigem === 'firebird') {
    $where[] = "(cp.TIPODOCORIGEM IS NULL OR cp.TIPODOCORIGEM NOT IN ('SUPERDUNGA', 'CARTAO'))";
}

if ($fFornecedor !== '') {
    $where[] = "(f.NOME LIKE ? OR f.APELIDO LIKE ? OR cp.FCONTADOR LIKE ?)";
    $like = '%' . $fFornecedor . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}
if ($fDocumento !== '') {
    $where[] = "(cp.TITULO LIKE ? OR cp.NOTAFISCAL LIKE ? OR cp.NUMDOCORIGEM LIKE ?)";
    $like = '%' . $fDocumento . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}
if ($fTipoes !== '') {
    $where[] = "cp.TIPOES = ?";
    $params[] = (int)$fTipoes;
}
if ($fValorMin !== '') {
    $where[] = "cp.VLRPARCELA >= ?";
    $params[] = cpbFloat($fValorMin);
}
if ($fValorMax !== '') {
    $where[] = "cp.VLRPARCELA <= ?";
    $params[] = cpbFloat($fValorMax);
}
if ($fUsarData && $fCompraIni !== '') {
    $where[] = "DATE(cp.DTCOMPRA) >= ?";
    $params[] = $fCompraIni;
}
if ($fUsarData && $fCompraFim !== '') {
    $where[] = "DATE(cp.DTCOMPRA) <= ?";
    $params[] = $fCompraFim;
}
if ($fUsarData && $fVencIni !== '') {
    $where[] = "DATE(cp.DTVENC) >= ?";
    $params[] = $fVencIni;
}
if ($fUsarData && $fVencFim !== '') {
    $where[] = "DATE(cp.DTVENC) <= ?";
    $params[] = $fVencFim;
}
if ($fStatus !== '') {
    $where[] = "cp.STATUS = ?";
    $params[] = $fStatus;
}

$whereSql = implode(' AND ', $where);

$sqlListaBase = "
    SELECT cp.*,
           COALESCE(NULLIF(f.APELIDO, ''), f.NOME, CONCAT('Fornecedor ', cp.FCONTADOR)) AS fornecedor_nome,
           t.DESCES AS tipoes_desc,
           CASE
               WHEN cp.TIPODOCORIGEM = 'SUPERDUNGA' AND cp.CONTROLE = 'MOVIMENTACAO_BAIXA' THEN 'Mov/Baixa'
               WHEN cp.TIPODOCORIGEM = 'SUPERDUNGA' AND cp.CONTROLE = 'MOV_BAIXA_CONTRAPARTIDA' THEN 'Contrapartida Mov/Baixa'
               WHEN cp.TIPODOCORIGEM = 'SUPERDUNGA' THEN 'SuperDunga'
               WHEN cp.TIPODOCORIGEM = 'CARTAO' THEN 'Cartao'
               ELSE 'Firebird'
           END AS origem_titulo
    FROM armazem_cp001 cp
    LEFT JOIN armazem_cp003 f
      ON f.EMPRESA = cp.EMPRESA
     AND f.FCONTADOR = cp.FCONTADOR
    LEFT JOIN armazem_bnc005 t
      ON t.EMPRESA = cp.EMPRESA
     AND t.ESCONTADOR = cp.TIPOES
    WHERE {$whereSql}
    ORDER BY cp.DTVENC DESC, cp.CPCONTADOR DESC
";

if (in_array(($_GET['exportar'] ?? ''), ['csv', 'pdf'], true)) {
    $stmtExportar = $pdo->prepare($sqlListaBase);
    $stmtExportar->execute($params);
    $registrosExportar = $stmtExportar->fetchAll(PDO::FETCH_ASSOC);
    $linhasExportar = array_map(static function ($registro) {
        return [
            (string)$registro['CPCONTADOR'],
            !empty($registro['DTCOMPRA']) ? date('d/m/Y', strtotime($registro['DTCOMPRA'])) : '',
            !empty($registro['DTVENC']) ? date('d/m/Y', strtotime($registro['DTVENC'])) : '',
            (string)$registro['fornecedor_nome'], (string)$registro['tipoes_desc'],
            (string)($registro['TITULO'] ?: $registro['NOTAFISCAL'] ?: $registro['NUMDOCORIGEM']),
            number_format((float)$registro['VLRPARCELA'], 2, ',', '.'), number_format((float)$registro['VLRPAGO'], 2, ',', '.'),
            number_format((float)$registro['VLRRESTANTE'], 2, ',', '.'),
            (string)$registro['STATUS'], (string)$registro['origem_titulo'],
        ];
    }, $registrosExportar);
    $nomeExportacao = 'movbaixa_contas_pagar_empresa_' . $empresaId . '_' . date('Ymd_His');
    $cabecalhos = ['CP', 'Compra', 'Vencimento', 'Fornecedor', 'TIPOES', 'Documento', 'Valor original', 'Valor quitado', 'Restante', 'Status', 'Origem'];
    if ($_GET['exportar'] === 'csv') {
        mbxExportarCsv($nomeExportacao, $cabecalhos, $linhasExportar);
    }
    mbxExportarPdf($nomeExportacao, 'MovBaixa - Contas a Pagar', ['Empresa: ' . $empresaId, 'Registros filtrados: ' . count($linhasExportar)], [
        ['titulo'=>'CP','largura'=>42,'limite'=>8], ['titulo'=>'Compra','largura'=>58,'limite'=>10], ['titulo'=>'Venc.','largura'=>58,'limite'=>10],
        ['titulo'=>'Fornecedor','largura'=>125,'limite'=>23], ['titulo'=>'TIPOES','largura'=>95,'limite'=>17], ['titulo'=>'Documento','largura'=>90,'limite'=>16],
        ['titulo'=>'Original','largura'=>62,'limite'=>12], ['titulo'=>'Quitado','largura'=>62,'limite'=>12], ['titulo'=>'Restante','largura'=>62,'limite'=>12],
        ['titulo'=>'Status','largura'=>40,'limite'=>7], ['titulo'=>'Origem','largura'=>55,'limite'=>10],
    ], $linhasExportar);
}

$stmtLista = $pdo->prepare($sqlListaBase . ' LIMIT 200');
$stmtLista->execute($params);
$titulos = $stmtLista->fetchAll(PDO::FETCH_ASSOC);
$stmtVinculos=$pdo->prepare("SELECT cpcontador,crcontador FROM movimentacao_baixa_cp_cr_vinculos WHERE empresa_id=? AND status='ATIVO'");$stmtVinculos->execute([$empresaId]);$vinculosCp=[];foreach($stmtVinculos->fetchAll(PDO::FETCH_ASSOC) as $v){$vinculosCp[(int)$v['cpcontador']]=(int)$v['crcontador'];}

$totalValorLista = 0.0;
$totalQuitadoLista = 0.0;
$totalRestanteLista = 0.0;
foreach ($titulos as $tituloTotal) {
    $totalValorLista += (float)($tituloTotal['VLRPARCELA'] ?? 0);
    $totalQuitadoLista += (float)($tituloTotal['VLRPAGO'] ?? 0);
    $totalRestanteLista += (float)($tituloTotal['VLRRESTANTE'] ?? 0);
}

$idsTitulosLista = array_map(static function ($titulo) {
    return (int)$titulo['CPCONTADOR'];
}, $titulos);
$baixasPorTitulo = cpbMovimentosBaixaPorTitulo($pdo, $empresaId, $idsTitulosLista);
$agrupadosPorTitulo = [];
if ($idsTitulosLista) {
    $placeholdersAgrupados = implode(',', array_fill(0, count($idsTitulosLista), '?'));
    $stmtAgrupados = $pdo->prepare("
        SELECT *
        FROM armazem_cp001
        WHERE EMPRESA = ?
          AND CONTROLE = 'AGRUPADO_MOV_BAIXA'
          AND NUMDOCORIGEM IN ($placeholdersAgrupados)
        ORDER BY NUMDOCORIGEM, DTVENC, CPCONTADOR
    ");
    $stmtAgrupados->execute(array_merge([$empresaId], $idsTitulosLista));
    foreach ($stmtAgrupados as $agrupado) {
        $agrupadosPorTitulo[(int)$agrupado['NUMDOCORIGEM']][] = $agrupado;
    }
}

require '../../layout/header.php';
?>

<style>
    .cpb-wrap { max-width: 1540px; margin: 0 auto; padding: 18px; }
    .cpb-hero { background: #143b63; color: #fff; border-radius: 6px; padding: 22px; margin-bottom: 18px; display:flex; justify-content:space-between; gap:16px; align-items:center; }
    .cpb-hero h1 { margin:0 0 6px; font-size:1.55rem; }
    .cpb-card { background:#fff; border:1px solid #d8dee8; border-radius:6px; padding:16px; margin-bottom:16px; box-shadow:0 2px 10px rgba(15,23,42,.04); }
    .cpb-title { margin:0 0 14px; font-size:1.05rem; color:#1f2937; }
    .cpb-grid { display:grid; grid-template-columns:repeat(12,1fr); gap:12px; }
    .cpb-field { grid-column:span 3; min-width:0; }
    .cpb-field.w2 { grid-column:span 2; }
    .cpb-field.w4 { grid-column:span 4; }
    .cpb-field.w6 { grid-column:span 6; }
    .cpb-field.w12 { grid-column:span 12; }
    .cpb-field label { display:block; margin-bottom:5px; font-weight:600; color:#334155; font-size:.88rem; }
    .cpb-field input, .cpb-field select, .cpb-field textarea { width:100%; border:1px solid #cbd5e1; border-radius:5px; padding:8px 9px; font-size:.95rem; background:#fff; }
    .cpb-field textarea { min-height:76px; resize:vertical; }
    .cpb-actions { display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin-top:14px; }
    .cpb-btn { border:0; border-radius:5px; padding:9px 13px; background:#173b73; color:#fff; font-weight:700; text-decoration:none; display:inline-flex; align-items:center; justify-content:center; cursor:pointer; }
    .cpb-btn.secondary { background:#64748b; }
    .cpb-btn.light { background:#e2e8f0; color:#0f172a; }
    .cpb-alert { border-radius:5px; padding:11px 13px; margin-bottom:14px; }
    .cpb-alert.ok { background:#dcfce7; color:#166534; border:1px solid #86efac; }
    .cpb-alert.err { background:#fee2e2; color:#991b1b; border:1px solid #fecaca; }
    .cpb-summary { display:grid; grid-template-columns:repeat(3, minmax(0,1fr)); gap:10px; margin-bottom:12px; }
    .cpb-summary-item { border:1px solid #dbe3ef; background:#f8fafc; border-radius:6px; padding:10px 12px; }
    .cpb-summary-label { color:#64748b; font-size:.82rem; font-weight:700; text-transform:uppercase; }
    .cpb-summary-value { color:#0f172a; font-size:1.05rem; font-weight:800; margin-top:3px; }
    .cpb-table-wrap { overflow-x:auto; }
    .cpb-table { width:100%; border-collapse:collapse; min-width:1000px; }
    .cpb-table th, .cpb-table td { border-bottom:1px solid #e2e8f0; padding:9px 8px; text-align:left; vertical-align:top; font-size:.9rem; }
    .cpb-table th { background:#12336b; color:#fff; font-size:.82rem; text-transform:uppercase; }
    .cpb-lista-wrap { overflow-x:visible; }
    .cpb-lista { min-width:0; table-layout:fixed; }
    .cpb-lista th, .cpb-lista td { padding:10px 6px; overflow-wrap:anywhere; }
    .cpb-lista tbody tr:nth-child(4n+1) { background:#f8fafc; }
    .cpb-lista tbody tr:hover { background:#eef6ff; }
    .cpb-lista th:nth-child(1) { width:3%; }
    .cpb-lista th:nth-child(2) { width:6%; }
    .cpb-lista th:nth-child(3) { width:11%; }
    .cpb-lista th:nth-child(4) { width:16%; }
    .cpb-lista th:nth-child(5) { width:15%; }
    .cpb-lista th:nth-child(6) { width:13%; }
    .cpb-lista th:nth-child(7) { width:11%; }
    .cpb-lista th:nth-child(8) { width:16%; }
    .cpb-lista th:nth-child(9) { width:9%; }
    .cpb-lista td:nth-child(2), .cpb-lista td:nth-child(3) { white-space:nowrap; }
    .cpb-lista td:nth-child(7) { text-align:right; font-variant-numeric:tabular-nums; }
    .cpb-lista td:last-child .cpb-btn { display:block; width:100%; margin:0 0 5px; padding:6px 5px; }
    @media (max-width: 1100px) {
        .cpb-lista th, .cpb-lista td { font-size:.76rem; padding:8px 4px; }
        .cpb-lista th { font-size:.7rem; }
    }
    .cpb-badge { display:inline-block; border-radius:999px; padding:3px 8px; font-size:.78rem; font-weight:700; background:#e2e8f0; color:#0f172a; }
    .cpb-badge.open { background:#fff7ed; color:#9a3412; }
    .cpb-badge.paid { background:#dcfce7; color:#166534; }
    @media (max-width: 820px) {
        .cpb-wrap { padding:12px; }
        .cpb-hero { display:block; padding:18px; }
        .cpb-grid { grid-template-columns:1fr; }
        .cpb-summary { grid-template-columns:1fr; }
        .cpb-field, .cpb-field.w2, .cpb-field.w4, .cpb-field.w6, .cpb-field.w12 { grid-column:span 1; }
        .cpb-actions .cpb-btn { width:100%; }
    }
</style>

<div class="cpb-wrap">
    <div class="cpb-hero">
        <div>
            <h1>Contas a Pagar</h1>
            <div>Lancamento direto de titulos em CP001 para baixa posterior.</div>
        </div>
        <a class="cpb-btn light" href="menu_movimentacao_baixa.php">Voltar</a>
    </div>

    <?php if ($mensagem): ?>
        <div class="cpb-alert ok"><?= cpbH($mensagem) ?></div>
    <?php endif; ?>
    <?php if ($erro): ?>
        <div class="cpb-alert err"><?= cpbH($erro) ?></div>
    <?php endif; ?>

    <?php if ($titulosBaixa): ?>
        <?php
            $dataBaixaPadrao = $_POST['data_baixa'] ?? '';
            $baixaPossuiTipoesProtegido = false;
            foreach ($titulosBaixa as $tituloBaixa) {
                $tipoBaixaAtual = $tiposPorId[(int)($tituloBaixa['TIPOES'] ?? 0)] ?? null;
                if ($tipoBaixaAtual && mbaTipoesTemContrapartida($tipoBaixaAtual)) {
                    $baixaPossuiTipoesProtegido = true;
                    break;
                }
            }
            if ($dataBaixaPadrao === '') {
                $vencimentosBaixa = array_filter(array_map(static function ($titulo) {
                    return !empty($titulo['DTVENC']) ? date('Y-m-d', strtotime($titulo['DTVENC'])) : null;
                }, $titulosBaixa));
                sort($vencimentosBaixa);
                $dataBaixaPadrao = $vencimentosBaixa[0] ?? date('Y-m-d');
            }
        ?>
        <div class="cpb-card" id="baixa">
            <h2 class="cpb-title">Confirmar baixa dos titulos selecionados</h2>
            <form method="post" autocomplete="off" onsubmit="return confirm('Confirmar baixa dos titulos selecionados?');">
                <input type="hidden" name="acao" value="confirmar_baixa">
                <?php foreach ($titulosBaixa as $tituloBaixa): ?>
                    <input type="hidden" name="cpcontadores[]" value="<?= (int)$tituloBaixa['CPCONTADOR'] ?>">
                <?php endforeach; ?>

                <div class="cpb-grid">
                    <div class="cpb-field w3">
                        <label for="data_baixa">Data da baixa</label>
                        <input type="date" id="data_baixa" name="data_baixa" value="<?= cpbH($dataBaixaPadrao) ?>" required>
                    </div>
                    <div class="cpb-field w5">
                        <label for="cbcontador_baixa">Conta de baixa</label>
                        <select id="cbcontador_baixa" name="cbcontador_baixa" required>
                            <option value="">Selecione</option>
                            <?php foreach ($contasBaixa as $conta): ?>
                                <?php
                                    $descricaoConta = trim((string)($conta['DESCABREV'] ?: $conta['TITULAR'] ?: $conta['NUMERO']));
                                    $nomeConta = trim($descricaoConta . ' (' . ($conta['CBCONTADOR'] ?? '') . ($conta['NUMERO'] ? ' - ' . $conta['NUMERO'] : '') . ')');
                                    $selecionada = (string)($_POST['cbcontador_baixa'] ?? '') === (string)$conta['CBCONTADOR'];
                                ?>
                                <option value="<?= (int)$conta['CBCONTADOR'] ?>" <?= $selecionada ? 'selected' : '' ?>>
                                    <?= cpbH($nomeConta) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="cpb-field w4">
                        <label for="tipoes_baixa">TIPOES da baixa</label>
                        <select id="tipoes_baixa" name="tipoes_baixa" <?= $baixaPossuiTipoesProtegido ? 'disabled' : '' ?>>
                            <option value="">Manter TIPOES de cada titulo</option>
                            <?php foreach ($tipos as $tipo): ?>
                                <option value="<?= (int)$tipo['ESCONTADOR'] ?>" <?= (string)($_POST['tipoes_baixa'] ?? '') === (string)$tipo['ESCONTADOR'] ? 'selected' : '' ?>>
                                    <?= cpbH(($tipo['DESCES'] ?? '') . ' (' . $tipo['ESCONTADOR'] . ')') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="cpb-table-wrap" style="margin-top:14px;">
                    <table class="cpb-table">
                        <thead>
                            <tr>
                                <th>CP</th>
                                <th>Vencimento</th>
                                <th>Fornecedor</th>
                                <th>Documento</th>
                                <th>TIPOES atual</th>
                                <th>Valor da baixa</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $totalBaixa = 0; ?>
                            <?php foreach ($titulosBaixa as $tituloBaixa): ?>
                                <?php
                                    $valorBaixa = (float)($tituloBaixa['VLRRESTANTE'] ?? 0);
                                    if ($valorBaixa <= 0) {
                                        $valorBaixa = (float)($tituloBaixa['VLRPARCELA'] ?? 0);
                                    }
                                    $valorCampo = $_POST['valor_baixa'][$tituloBaixa['CPCONTADOR']] ?? number_format($valorBaixa, 2, ',', '.');
                                    $totalBaixa += $valorBaixa;
                                ?>
                                <tr>
                                    <td><?= (int)$tituloBaixa['CPCONTADOR'] ?></td>
                                    <td><?= cpbH(cpbData($tituloBaixa['DTVENC'])) ?></td>
                                    <td><?= cpbH(($tituloBaixa['FCONTADOR'] ?? '') . ' - ' . ($tituloBaixa['fornecedor_nome'] ?? '')) ?></td>
                                    <td><?= cpbH($tituloBaixa['TITULO'] ?? '') ?></td>
                                    <td>
                                        <?= cpbH($tituloBaixa['TIPOES'] ?? '') ?>
                                        <?php $tipoLinhaBaixa = $tiposPorId[(int)($tituloBaixa['TIPOES'] ?? 0)] ?? null; ?>
                                        <?php if ($tipoLinhaBaixa && mbaTipoesTemContrapartida($tipoLinhaBaixa)): ?><div class="text-muted small">Fixo pela contrapartida</div><?php endif; ?>
                                    </td>
                                    <td>
                                        <input type="text" name="valor_baixa[<?= (int)$tituloBaixa['CPCONTADOR'] ?>]" value="<?= cpbH($valorCampo) ?>" inputmode="decimal" style="width:120px;text-align:right;">
                                        <div class="text-muted small">Restante: <?= cpbH(cpbMoeda($valorBaixa)) ?></div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <tr>
                                <td colspan="5" style="text-align:right;font-weight:700;">Total</td>
                                <td style="font-weight:700;"><?= cpbH(cpbMoeda($totalBaixa)) ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="cpb-actions">
                    <button type="submit" class="cpb-btn">Confirmar baixa</button>
                    <a href="contas_pagar.php" class="cpb-btn light">Cancelar</a>
                </div>
            </form>
        </div>
    <?php endif; ?>

    <?php if ($titulosAgrupamento): ?>
        <?php
            $totalAgrupamento = 0.0;
            $fornecedoresAgrupamento = [];
            $vencimentosAgrupamento = [];
            foreach ($titulosAgrupamento as $tituloAgrupar) {
                $valorAgrupar = (float)($tituloAgrupar['VLRRESTANTE'] ?? 0);
                if ($valorAgrupar <= 0) {
                    $valorAgrupar = (float)($tituloAgrupar['VLRPARCELA'] ?? 0);
                }
                $totalAgrupamento += $valorAgrupar;
                $fornecedoresAgrupamento[(int)($tituloAgrupar['FCONTADOR'] ?? 0)] = true;
                if (!empty($tituloAgrupar['DTVENC'])) {
                    $vencimentosAgrupamento[] = date('Y-m-d', strtotime($tituloAgrupar['DTVENC']));
                }
            }
            sort($vencimentosAgrupamento);
            $novoVencimentoPadrao = $_POST['novo_vencimento'] ?? ($vencimentosAgrupamento[0] ?? date('Y-m-d'));
        ?>
        <div class="cpb-card" id="agrupamento">
            <h2 class="cpb-title">Agrupar titulos selecionados</h2>
            <?php if (count($fornecedoresAgrupamento) !== 1): ?>
                <div class="cpb-alert err">Para agrupar, todos os titulos devem ser do mesmo fornecedor.</div>
            <?php endif; ?>
            <form method="post" autocomplete="off" onsubmit="return confirm('Confirmar agrupamento dos titulos selecionados?');">
                <input type="hidden" name="acao" value="confirmar_agrupamento">
                <?php foreach ($titulosAgrupamento as $tituloAgrupar): ?>
                    <input type="hidden" name="cpcontadores[]" value="<?= (int)$tituloAgrupar['CPCONTADOR'] ?>">
                <?php endforeach; ?>

                <div class="cpb-grid">
                    <div class="cpb-field w3">
                        <label for="novo_vencimento">Vencimento do novo titulo</label>
                        <input type="date" id="novo_vencimento" name="novo_vencimento" value="<?= cpbH($novoVencimentoPadrao) ?>" required>
                    </div>
                    <div class="cpb-field w4">
                        <label for="novo_titulo">Documento/Titulo do agrupamento</label>
                        <input type="text" id="novo_titulo" name="novo_titulo" value="<?= cpbH($_POST['novo_titulo'] ?? ('AGRUPAMENTO ' . date('d/m/Y'))) ?>" required>
                    </div>
                    <div class="cpb-field w5">
                        <label for="tipoes_agrupamento">TIPOES do novo titulo</label>
                        <select id="tipoes_agrupamento" name="tipoes_agrupamento" required>
                            <option value="">Selecione</option>
                            <?php foreach ($tipos as $tipo): ?>
                                <option value="<?= (int)$tipo['ESCONTADOR'] ?>" <?= (string)($_POST['tipoes_agrupamento'] ?? ($titulosAgrupamento[0]['TIPOES'] ?? '')) === (string)$tipo['ESCONTADOR'] ? 'selected' : '' ?> <?= mbaTipoesExigeOrigemControlada($tipo) ? 'disabled' : '' ?>>
                                    <?= cpbH(($tipo['DESCES'] ?? '') . ' (' . $tipo['ESCONTADOR'] . ')') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="cpb-field w12">
                        <label for="observacao_agrupamento">Observacao</label>
                        <input type="text" id="observacao_agrupamento" name="observacao_agrupamento" value="<?= cpbH($_POST['observacao_agrupamento'] ?? '') ?>">
                    </div>
                </div>

                <div class="cpb-table-wrap" style="margin-top:14px;">
                    <table class="cpb-table">
                        <thead>
                            <tr>
                                <th>CP origem</th>
                                <th>Vencimento</th>
                                <th>Fornecedor</th>
                                <th>Documento</th>
                                <th>Valor</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($titulosAgrupamento as $tituloAgrupar): ?>
                                <?php
                                    $valorAgrupar = (float)($tituloAgrupar['VLRRESTANTE'] ?? 0);
                                    if ($valorAgrupar <= 0) {
                                        $valorAgrupar = (float)($tituloAgrupar['VLRPARCELA'] ?? 0);
                                    }
                                ?>
                                <tr>
                                    <td><?= (int)$tituloAgrupar['CPCONTADOR'] ?></td>
                                    <td><?= cpbH(cpbData($tituloAgrupar['DTVENC'])) ?></td>
                                    <td><?= cpbH(($tituloAgrupar['FCONTADOR'] ?? '') . ' - ' . ($tituloAgrupar['fornecedor_nome'] ?? '')) ?></td>
                                    <td><?= cpbH($tituloAgrupar['TITULO'] ?? '') ?></td>
                                    <td><?= cpbH(cpbMoeda($valorAgrupar)) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <tr>
                                <td colspan="4" style="text-align:right;font-weight:700;">Novo titulo</td>
                                <td style="font-weight:700;"><?= cpbH(cpbMoeda($totalAgrupamento)) ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="cpb-actions">
                    <button type="submit" class="cpb-btn" <?= count($fornecedoresAgrupamento) !== 1 ? 'disabled' : '' ?>>Confirmar agrupamento</button>
                    <a href="contas_pagar.php" class="cpb-btn light">Cancelar</a>
                </div>
            </form>
        </div>
    <?php endif; ?>

    <div class="cpb-card">
        <h2 class="cpb-title"><?= $tituloEdicao ? 'Editar titulo CP #' . (int)$tituloEdicao['CPCONTADOR'] : 'Novo titulo a pagar' ?></h2>
        <form method="post" autocomplete="off">
            <input type="hidden" name="acao" value="salvar_titulo">
            <input type="hidden" name="cpcontador_edicao" value="<?= cpbH($form['cpcontador_edicao']) ?>">

            <div class="cpb-grid">
                <div class="cpb-field w2">
                    <label for="dtcompra">Data compra</label>
                    <input type="date" id="dtcompra" name="dtcompra" value="<?= cpbH($form['dtcompra']) ?>" required>
                </div>
                <div class="cpb-field w2">
                    <label for="dtvenc">Vencimento</label>
                    <input type="date" id="dtvenc" name="dtvenc" value="<?= cpbH($form['dtvenc']) ?>" required>
                </div>
                <div class="cpb-field w4">
                    <label for="fcontador">
                        Fornecedor
                        <?php if ($empresaId === 2): ?>
                            <a href="fornecedores.php" class="cpb-btn light" style="padding:3px 8px;font-size:12px;margin-left:8px;">Cadastrar</a>
                        <?php endif; ?>
                    </label>
                    <select id="fcontador" name="fcontador" required>
                        <option value="">Selecione</option>
                        <?php foreach ($fornecedores as $fornecedor): ?>
                            <option value="<?= (int)$fornecedor['FCONTADOR'] ?>" <?= (string)$form['fcontador'] === (string)$fornecedor['FCONTADOR'] ? 'selected' : '' ?>>
                                <?= cpbH($fornecedor['nome'] . ' (' . $fornecedor['FCONTADOR'] . ')') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($empresaId === 2 && empty($fornecedores)): ?>
                        <small class="text-muted">Nenhum fornecedor cadastrado. Cadastre em Mov/Baixa &gt; Fornecedores.</small>
                    <?php endif; ?>
                </div>
                <div class="cpb-field w4">
                    <label for="tipoes">TIPOES</label>
                    <select id="tipoes" name="tipoes" required>
                        <option value="">Selecione</option>
                        <?php foreach ($tipos as $tipo): ?>
                            <option value="<?= (int)$tipo['ESCONTADOR'] ?>" <?= (string)$form['tipoes'] === (string)$tipo['ESCONTADOR'] ? 'selected' : '' ?> <?= mbaTipoesExigeOrigemControlada($tipo) ? 'disabled' : '' ?>>
                                <?= cpbH(($tipo['DESCES'] ?? '') . ' (' . $tipo['ESCONTADOR'] . ')') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="cpb-field w4">
                    <label for="titulo">Documento/Titulo</label>
                    <input type="text" id="titulo" name="titulo" value="<?= cpbH($form['titulo']) ?>" required>
                </div>
                <div class="cpb-field w3">
                    <label for="notafiscal">Nota fiscal</label>
                    <input type="text" id="notafiscal" name="notafiscal" value="<?= cpbH($form['notafiscal']) ?>">
                </div>
                <?php if ($tituloEdicao): ?>
                    <div class="cpb-field w2">
                        <label for="numparcela">N. parcela</label>
                        <input type="number" id="numparcela" name="numparcela" min="1" value="<?= cpbH($form['numparcela']) ?>" readonly>
                    </div>
                    <div class="cpb-field w2">
                        <label for="parcela">Parcela</label>
                        <input type="text" id="parcela" name="parcela" value="<?= cpbH($form['parcela']) ?>" readonly>
                    </div>
                    <input type="hidden" name="qtd_parcelas" value="1">
                    <input type="hidden" name="vencimento_modo" value="30dias">
                <?php else: ?>
                    <div class="cpb-field w2">
                        <label for="qtd_parcelas">N. parcelas</label>
                        <input type="number" id="qtd_parcelas" name="qtd_parcelas" min="1" max="120" value="<?= cpbH($form['qtd_parcelas']) ?>" required>
                    </div>
                    <div class="cpb-field w3" id="box_modo_vencimento">
                        <label for="vencimento_modo">Proximos vencimentos</label>
                        <select id="vencimento_modo" name="vencimento_modo">
                            <option value="fixo" <?= $form['vencimento_modo'] === 'fixo' ? 'selected' : '' ?>>Dia fixo de vencimento</option>
                            <option value="7dias" <?= $form['vencimento_modo'] === '7dias' ? 'selected' : '' ?>>Acrescentar 7 dias</option>
                            <option value="10dias" <?= $form['vencimento_modo'] === '10dias' ? 'selected' : '' ?>>Acrescentar 10 dias</option>
                            <option value="15dias" <?= $form['vencimento_modo'] === '15dias' ? 'selected' : '' ?>>Acrescentar 15 dias</option>
                            <option value="30dias" <?= $form['vencimento_modo'] === '30dias' ? 'selected' : '' ?>>Acrescentar 30 dias</option>
                        </select>
                    </div>
                    <div class="cpb-field w2" id="box_dia_fixo">
                        <label for="dia_fixo">Dia fixo</label>
                        <input type="number" id="dia_fixo" name="dia_fixo" min="1" max="31" value="<?= cpbH($form['dia_fixo']) ?>">
                    </div>
                <?php endif; ?>
                <div class="cpb-field w3">
                    <label for="valor"><?= $tituloEdicao ? 'Valor da parcela' : 'Valor da compra' ?></label>
                    <input type="text" id="valor" name="valor" inputmode="decimal" value="<?= cpbH($form['valor']) ?>" required>
                </div>
                <div class="cpb-field w12">
                    <label for="observacao">Observacao</label>
                    <textarea id="observacao" name="observacao"><?= cpbH($form['observacao']) ?></textarea>
                </div>
                <?php if(!$tituloEdicao): ?>
                    <div class="cpb-field w12"><label><input type="checkbox" id="gerar_cr" name="gerar_cr" value="S" style="width:auto" <?=($_POST['gerar_cr']??'')==='S'?'checked':''?> <?=$tipoesPar?'':'disabled'?>> Gerar contas a receber do cliente no mesmo valor e nas mesmas datas</label><?php if(!$tipoesPar):?><small>Configure os TIPOES de contrapartida do CP e CR antes de usar esta opcao.</small><?php endif;?></div>
                    <div class="cpb-field w4 cpb-reembolso"><label for="clicontador_cr">Cliente do reembolso</label><select id="clicontador_cr" name="clicontador_cr"><option value="">Selecione</option><?php foreach($clientesReembolso as $cliente):?><option value="<?=(int)$cliente['CLICONTADOR']?>" <?=(string)($_POST['clicontador_cr']??'')===(string)$cliente['CLICONTADOR']?'selected':''?>><?=cpbH($cliente['nome'].' ('.$cliente['CLICONTADOR'].')')?></option><?php endforeach;?></select></div>
                    <div class="cpb-field w4 cpb-reembolso"><label>TIPOES do CP / CR</label><div>D CONTRAPARTIDA PAGAR / C CONTRA PARTIDA RECEBER</div></div>
                <?php endif; ?>
            </div>

            <?php if (!$tituloEdicao): ?>
            <section id="previa-cp" hidden style="margin-top:16px;max-width:620px">
                <h3>Prévia das parcelas</h3>
                <div class="cpb-table-wrap" style="max-height:320px">
                    <table class="cpb-table" style="min-width:300px">
                        <thead><tr><th>Parcela</th><th>Vencimento</th><th>Valor (R$)</th></tr></thead>
                        <tbody></tbody>
                    </table>
                </div>
                <strong aria-live="polite"></strong>
            </section>
            <?php endif; ?>
            <div class="cpb-actions">
                <button type="submit" class="cpb-btn"><?= $tituloEdicao ? 'Salvar edicao' : 'Salvar titulo' ?></button>
                <?php if ($tituloEdicao): ?>
                    <a href="contas_pagar.php" class="cpb-btn secondary">Novo titulo</a>
                <?php endif; ?>
            </div>
        </form>
        <?php if(!$tituloEdicao):?><script>const reembolso=document.getElementById('gerar_cr');const tipoesCp=document.getElementById('tipoes');const tipoesOriginal=tipoesCp.value;function atualizarReembolso(){document.querySelectorAll('.cpb-reembolso').forEach(campo=>{campo.hidden=!reembolso.checked;const selecao=campo.querySelector('select');if(selecao)selecao.required=reembolso.checked;});tipoesCp.disabled=reembolso.checked;if(reembolso.checked)tipoesCp.value='<?=((int)($tipoesPar['cp']??0))?>';else tipoesCp.value=tipoesOriginal;}reembolso.addEventListener('change',atualizarReembolso);atualizarReembolso();</script><?php endif;?>
    </div>

    <div class="cpb-card">
        <h2 class="cpb-title">Filtros</h2>
        <form method="get" class="cpb-grid" autocomplete="off">
            <div class="cpb-field w3">
                <label for="fornecedor">Fornecedor</label>
                <input type="text" id="fornecedor" name="fornecedor" value="<?= cpbH($fFornecedor) ?>">
            </div>
            <div class="cpb-field w3">
                <label for="documento">Documento</label>
                <input type="text" id="documento" name="documento" value="<?= cpbH($fDocumento) ?>">
            </div>
            <div class="cpb-field w2">
                <label for="valor_min">Valor inicial</label>
                <input type="text" id="valor_min" name="valor_min" inputmode="decimal" value="<?= cpbH($fValorMin) ?>" placeholder="0,00">
            </div>
            <div class="cpb-field w2">
                <label for="valor_max">Valor final</label>
                <input type="text" id="valor_max" name="valor_max" inputmode="decimal" value="<?= cpbH($fValorMax) ?>" placeholder="0,00">
            </div>
            <div class="cpb-field w2">
                <label for="usar_data">Filtro de data</label>
                <select id="usar_data" name="usar_data">
                    <option value="" <?= !$fUsarData ? 'selected' : '' ?>>Nao usar datas</option>
                    <option value="S" <?= $fUsarData ? 'selected' : '' ?>>Usar datas</option>
                </select>
            </div>
            <div class="cpb-field w2">
                <label for="compra_ini">Compra inicial</label>
                <input type="date" id="compra_ini" name="compra_ini" value="<?= cpbH($fCompraIni) ?>">
            </div>
            <div class="cpb-field w2">
                <label for="compra_fim">Compra final</label>
                <input type="date" id="compra_fim" name="compra_fim" value="<?= cpbH($fCompraFim) ?>">
            </div>
            <div class="cpb-field w2">
                <label for="venc_ini">Venc. inicial</label>
                <input type="date" id="venc_ini" name="venc_ini" value="<?= cpbH($fVencIni) ?>">
            </div>
            <div class="cpb-field w2">
                <label for="venc_fim">Venc. final</label>
                <input type="date" id="venc_fim" name="venc_fim" value="<?= cpbH($fVencFim) ?>">
            </div>
            <div class="cpb-field w2">
                <label for="status">Status</label>
                <select id="status" name="status">
                    <option value="">Todos</option>
                    <option value="AB" <?= $fStatus === 'AB' ? 'selected' : '' ?>>Aberto</option>
                    <option value="QT" <?= $fStatus === 'QT' ? 'selected' : '' ?>>Quitado</option>
                </select>
            </div>
            <div class="cpb-field w3">
                <label for="origem">Origem</label>
                <select id="origem" name="origem">
                    <option value="todos" <?= $fOrigem === 'todos' ? 'selected' : '' ?>>Todos CP001</option>
                    <option value="movimentacao_baixa" <?= $fOrigem === 'movimentacao_baixa' ? 'selected' : '' ?>>Mov/Baixa</option>
                    <option value="superdunga" <?= $fOrigem === 'superdunga' ? 'selected' : '' ?>>SuperDunga</option>
                    <option value="cartao" <?= $fOrigem === 'cartao' ? 'selected' : '' ?>>Cartao</option>
                    <option value="firebird" <?= $fOrigem === 'firebird' ? 'selected' : '' ?>>Firebird</option>
                </select>
            </div>
            <div class="cpb-field w3">
                <label for="tipoes_filtro">TIPOES</label>
                <select id="tipoes_filtro" name="tipoes">
                    <option value="">Todos</option>
                    <?php foreach ($tipos as $tipo): ?>
                        <option value="<?= (int)$tipo['ESCONTADOR'] ?>" <?= (string)$fTipoes === (string)$tipo['ESCONTADOR'] ? 'selected' : '' ?>>
                            <?= cpbH(($tipo['DESCES'] ?? '') . ' (' . $tipo['ESCONTADOR'] . ')') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="cpb-field w12">
                <div class="cpb-actions">
                    <button class="cpb-btn" type="submit">Filtrar</button>
                    <a class="cpb-btn light" href="contas_pagar.php">Limpar</a>
                    <a class="cpb-btn secondary" href="contas_pagar.php?<?= cpbH(mbxUrlExportacao('csv')) ?>">Exportar CSV</a>
                    <a class="cpb-btn secondary" href="contas_pagar.php?<?= cpbH(mbxUrlExportacao('pdf')) ?>">Exportar PDF</a>
                </div>
            </div>
        </form>
    </div>

    <div class="cpb-card">
        <h2 class="cpb-title">Titulos lancados</h2>
        <form method="post" autocomplete="off" id="form-titulos-selecionados"></form>
        <div class="cpb-summary">
                <div class="cpb-summary-item">
                    <div class="cpb-summary-label">Total valor</div>
                    <div class="cpb-summary-value"><?= cpbH(cpbMoeda($totalValorLista)) ?></div>
                </div>
                <div class="cpb-summary-item">
                    <div class="cpb-summary-label">Total quitado</div>
                    <div class="cpb-summary-value"><?= cpbH(cpbMoeda($totalQuitadoLista)) ?></div>
                </div>
                <div class="cpb-summary-item">
                    <div class="cpb-summary-label">Total restante</div>
                    <div class="cpb-summary-value"><?= cpbH(cpbMoeda($totalRestanteLista)) ?></div>
                </div>
                <div class="cpb-summary-item">
                    <div class="cpb-summary-label">Total selecionado</div>
                    <div class="cpb-summary-value" id="totalSelecionado">R$ 0,00</div>
                </div>
            </div>
            <div class="cpb-actions" style="margin-top:0;margin-bottom:12px;">
                <button type="button" id="marcar-filtrados" class="cpb-btn light">Marcar filtrados</button>
                <button type="button" id="desmarcar-filtrados" class="cpb-btn light">Desmarcar</button>
                <button type="submit" name="acao" value="preparar_baixa" form="form-titulos-selecionados" class="cpb-btn">Baixar titulos selecionados</button>
                <button type="submit" name="acao" value="preparar_agrupamento" form="form-titulos-selecionados" class="cpb-btn secondary">Agrupar selecionados</button>
            </div>
            <div class="cpb-table-wrap cpb-lista-wrap">
                <table class="cpb-table cpb-lista">
                    <thead>
                        <tr>
                            <th></th>
                            <th>CP</th>
                            <th>Datas</th>
                            <th>Fornecedor</th>
                            <th>Documento</th>
                            <th>TIPOES</th>
                            <th>Valores</th>
                            <th>Status / Quitacao</th>
                            <th>Acoes</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$titulos): ?>
                            <tr>
                                <td colspan="9" style="text-align:center;color:#64748b;">Nenhum titulo encontrado.</td>
                            </tr>
                        <?php endif; ?>
                        <?php foreach ($titulos as $titulo): ?>
                            <?php $statusLinha = (string)($titulo['STATUS'] ?? ''); ?>
                            <?php
                                $cpIdLinha = (int)$titulo['CPCONTADOR'];
                                $baixasLinha = $baixasPorTitulo[$cpIdLinha] ?? [];
                                $agrupadosLinha = $agrupadosPorTitulo[$cpIdLinha] ?? [];
                                $acertosLinha = [];
                                foreach ($baixasLinha as $baixaLinha) {
                                    if (!empty($baixaLinha['acerto_id'])) {
                                        $acertosLinha[(int)$baixaLinha['acerto_id']] = true;
                                    }
                                }
                            ?>
                            <tr>
                                <td>
                                    <?php if ($statusLinha !== 'QT'): ?>
                                        <input
                                            type="checkbox"
                                            name="cpcontadores[]"
                                            value="<?= (int)$titulo['CPCONTADOR'] ?>"
                                            data-restante="<?= cpbH((float)($titulo['VLRRESTANTE'] ?? 0)) ?>"
                                            form="form-titulos-selecionados"
                                        >
                                    <?php endif; ?>
                                </td>
                                <td><?= (int)$titulo['CPCONTADOR'] ?></td>
                                <td>
                                    <div class="small text-muted">Compra</div><?= cpbH(cpbData($titulo['DTCOMPRA'])) ?>
                                    <div class="small text-muted mt-1">Vencimento</div><strong><?= cpbH(cpbData($titulo['DTVENC'])) ?></strong>
                                </td>
                                <td><?= cpbH(($titulo['FCONTADOR'] ?? '') . ' - ' . ($titulo['fornecedor_nome'] ?? '')) ?></td>
                                <td>
                                    <strong><?= cpbH($titulo['TITULO'] ?? '') ?></strong>
                                    <?php if (!empty($titulo['NOTAFISCAL'])): ?>
                                        <div class="text-muted small">NF <?= cpbH($titulo['NOTAFISCAL']) ?></div>
                                    <?php endif; ?>
                                    <div class="text-muted small mt-1"><?= cpbH($titulo['origem_titulo'] ?? '') ?></div>
                                </td>
                                <td><?= cpbH(($titulo['TIPOES'] ?? '') . ' - ' . ($titulo['tipoes_desc'] ?? '')) ?></td>
                                <td>
                                    <div class="small text-muted">Valor original</div><strong><?= cpbH(cpbMoeda($titulo['VLRPARCELA'])) ?></strong>
                                    <div class="small text-muted mt-1">Valor quitado</div><?= cpbH(cpbMoeda($titulo['VLRPAGO'])) ?>
                                    <div class="small text-muted mt-1">Restante</div><?= cpbH(cpbMoeda($titulo['VLRRESTANTE'])) ?>
                                </td>
                                <td>
                                    <span class="cpb-badge <?= $statusLinha === 'QT' ? 'paid' : 'open' ?>">
                                        <?= cpbH($statusLinha ?: 'SEM STATUS') ?>
                                    </span>
                                    <?php foreach (array_keys($acertosLinha) as $acertoIdLinha): ?>
                                        <div style="margin-top:4px;">
                                            <span class="cpb-badge paid">Acerto #<?= (int)$acertoIdLinha ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                    <?php if ($statusLinha === 'QT' && $baixasLinha): ?>
                                        <?php foreach ($baixasLinha as $baixaLinha): ?>
                                            <div class="small mt-2">
                                                <strong><?= cpbH(cpbData($baixaLinha['DTMOV'] ?? '')) ?></strong><br>
                                                <?= cpbH(($baixaLinha['CBCONTADOR'] ?? '') . ' - ' . ($baixaLinha['conta_nome'] ?? '')) ?>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php elseif ($statusLinha === 'QT'): ?>
                                        <div class="small">
                                            <strong><?= cpbH(cpbData($titulo['DTPAGTO'] ?? '')) ?></strong><br>
                                            <span class="text-muted">Conta nao localizada</span>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($statusLinha === 'QT'): ?>
                                        <button type="button" class="cpb-btn light cpb-toggle-baixa" data-target="detalhe-baixa-<?= $cpIdLinha ?>">
                                            Baixa
                                        </button>
                                    <?php endif; ?>
                                    <?php if ($agrupadosLinha): ?>
                                        <button type="button" class="cpb-btn light cpb-toggle-baixa" data-target="detalhe-agrupamento-<?= $cpIdLinha ?>">
                                            Desdobramento
                                        </button>
                                    <?php endif; ?>
                                    <?php if ($statusLinha !== 'QT' && ($titulo['TIPODOCORIGEM'] ?? '') === 'SUPERDUNGA' && ($titulo['CONTROLE'] ?? '') === 'MOVIMENTACAO_BAIXA'): ?>
                                        <?php if(!isset($vinculosCp[(int)$titulo['CPCONTADOR']])): ?><a class="cpb-btn light" href="contas_pagar.php?editar=<?= (int)$titulo['CPCONTADOR'] ?>">Editar</a><?php else: ?><span class="text-muted small">CR #<?=(int)$vinculosCp[(int)$titulo['CPCONTADOR']]?></span><?php endif; ?>
                                        <form method="post" style="display:inline;" onsubmit="return confirm('<?=isset($vinculosCp[(int)$titulo['CPCONTADOR']])?'Excluir o CP e o CR vinculados?':'Excluir este titulo aberto?'?>');">
                                            <input type="hidden" name="acao" value="excluir_titulo">
                                            <input type="hidden" name="cpcontador" value="<?= (int)$titulo['CPCONTADOR'] ?>">
                                            <button type="submit" class="cpb-btn secondary"><?=isset($vinculosCp[(int)$titulo['CPCONTADOR']])?'Excluir par':'Excluir'?></button>
                                        </form>
                                    <?php elseif ($statusLinha === 'QT'): ?>
                                        <span class="text-muted small">Quitado</span>
                                    <?php else: ?>
                                        <span class="text-muted small">Somente consulta</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php if ($agrupadosLinha): ?>
                                <tr id="detalhe-agrupamento-<?= $cpIdLinha ?>" class="cpb-detalhe-baixa" style="display:none;">
                                    <td colspan="9">
                                        <div class="cpb-table-wrap">
                                            <table class="cpb-table" style="min-width:760px;">
                                                <thead>
                                                    <tr>
                                                        <th>CP origem</th>
                                                        <th>Vencimento</th>
                                                        <th>Documento</th>
                                                        <th>Valor</th>
                                                        <th>Status</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php $totalAgrupadoLinha = 0.0; ?>
                                                    <?php foreach ($agrupadosLinha as $agrupado): ?>
                                                        <?php
                                                            $valorAgrupadoLinha = (float)($agrupado['VLRPAGO'] ?? 0);
                                                            if ($valorAgrupadoLinha <= 0) {
                                                                $valorAgrupadoLinha = (float)($agrupado['VLRPARCELA'] ?? 0);
                                                            }
                                                            $totalAgrupadoLinha += $valorAgrupadoLinha;
                                                        ?>
                                                        <tr>
                                                            <td><?= (int)$agrupado['CPCONTADOR'] ?></td>
                                                            <td><?= cpbH(cpbData($agrupado['DTVENC'])) ?></td>
                                                            <td><?= cpbH($agrupado['TITULO'] ?? '') ?></td>
                                                            <td><?= cpbH(cpbMoeda($valorAgrupadoLinha)) ?></td>
                                                            <td><?= cpbH($agrupado['STATUS'] ?? '') ?></td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                    <tr>
                                                        <td colspan="3" style="text-align:right;font-weight:700;">Total agrupado</td>
                                                        <td style="font-weight:700;"><?= cpbH(cpbMoeda($totalAgrupadoLinha)) ?></td>
                                                        <td></td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                        </div>
                                    </td>
                                </tr>
                            <?php endif; ?>
                            <tr id="detalhe-baixa-<?= $cpIdLinha ?>" class="cpb-detalhe-baixa" style="display:none;">
                                <td colspan="9">
                                    <?php if ($baixasLinha): ?>
                                        <div class="cpb-table-wrap">
                                            <table class="cpb-table" style="min-width:820px;">
                                                <thead>
                                                    <tr>
                                                        <th>Mov.</th>
                                                        <th>Data</th>
                                                        <th>Conta</th>
                                                        <th>TIPOES</th>
                                                        <th>D/C</th>
                                                        <th>Historico</th>
                                                        <th>Valor</th>
                                                        <th>Acerto</th>
                                                        <th>Acoes</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($baixasLinha as $baixa): ?>
                                                        <tr>
                                                            <td><?= (int)$baixa['MOVCONTADOR'] ?></td>
                                                            <td><?= cpbH(cpbData($baixa['DTMOV'])) ?></td>
                                                            <td><?= cpbH(($baixa['CBCONTADOR'] ?? '') . ' - ' . ($baixa['conta_nome'] ?? '')) ?></td>
                                                            <td><?= cpbH(($baixa['TIPOES'] ?? '') . ' - ' . ($baixa['tipoes_desc'] ?? '')) ?></td>
                                                            <td><?= cpbH($baixa['TIPOMOV'] ?? '') ?></td>
                                                            <td><?= cpbH($baixa['HISTMOV'] ?? '') ?></td>
                                                            <td><?= cpbH(cpbMoeda($baixa['VALORMOV'])) ?></td>
                                                            <td>
                                                                <?php if (!empty($baixa['acerto_id'])): ?>
                                                                    Acerto #<?= (int)$baixa['acerto_id'] ?>
                                                                <?php else: ?>
                                                                    -
                                                                <?php endif; ?>
                                                            </td>
                                                            <td>
                                                                <?php if (!empty($baixa['ORIGEMCPART'])): ?>
                                                                    <span class="text-muted small">Contrapartida</span>
                                                                <?php elseif (empty($baixa['acerto_id'])): ?>
                                                                    <form method="post" style="display:inline;" onsubmit="return confirm('Excluir esta baixa e reabrir o titulo?');">
                                                                        <input type="hidden" name="acao" value="excluir_baixa">
                                                                        <input type="hidden" name="movcontador" value="<?= (int)$baixa['MOVCONTADOR'] ?>">
                                                                        <button type="submit" class="cpb-btn secondary">Excluir baixa</button>
                                                                    </form>
                                                                <?php else: ?>
                                                                    <span class="text-muted small">Bloqueada</span>
                                                                <?php endif; ?>
                                                            </td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    <?php else: ?>
                                        <div class="text-muted small">Nenhuma baixa encontrada para este titulo.</div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
    </div>
</div>

<script>
(function () {
    const qtd = document.getElementById('qtd_parcelas');
    const modo = document.getElementById('vencimento_modo');
    const boxModo = document.getElementById('box_modo_vencimento');
    const boxDia = document.getElementById('box_dia_fixo');
    const dia = document.getElementById('dia_fixo');

    if (!qtd || !modo || !boxModo || !boxDia) {
        return;
    }

    function atualizarParcelas() {
        const parcelas = parseInt(qtd.value || '1', 10);
        const mostrarOpcoes = parcelas > 1;
        boxModo.style.display = mostrarOpcoes ? '' : 'none';
        boxDia.style.display = mostrarOpcoes && modo.value === 'fixo' ? '' : 'none';
        if (dia) {
            dia.required = mostrarOpcoes && modo.value === 'fixo';
        }
    }

    qtd.addEventListener('input', atualizarParcelas);
    modo.addEventListener('change', atualizarParcelas);
    atualizarParcelas();

    const painel = document.getElementById('previa-cp');
    const corpo = painel.querySelector('tbody');
    const resumo = painel.querySelector('strong');
    const compra = document.getElementById('valor');
    const inicio = document.getElementById('dtvenc');
    const salvar = compra.form.querySelector('button[type="submit"]');
    const moeda = new Intl.NumberFormat('pt-BR', {style:'currency', currency:'BRL'});
    const texto = n => (n / 100).toFixed(2).replace('.', ',');
    let linhas = [];
    let total = 0;

    function conferir() {
        const soma = linhas.reduce((s, l) => s + Math.round(Number(l.valor.value.replace(',', '.')) * 100), 0);
        const ok = soma === total && linhas.every(l => l.data.value && Number(l.valor.value.replace(',', '.')) > 0);
        salvar.disabled = !ok;
        resumo.style.color = ok ? '#12336b' : '#a12424';
        resumo.textContent = ok ? 'Total das parcelas: ' + moeda.format(soma / 100)
            : 'Confira os vencimentos e valores. Todas as parcelas devem ser positivas e somar ' + moeda.format(total / 100) + '.';
    }

    function distribuir(de) {
        const saldo = total - linhas.slice(0, de).reduce((s, l) => s + Math.round(Number(l.valor.value.replace(',', '.')) * 100), 0);
        const n = linhas.length - de;
        const base = Math.round(saldo / n);
        const resto = saldo - base * (n - 1);
        for (let i = de; i < linhas.length; i++) {
            const pos = i - de;
            // Evita parcela final zerada em compras de poucos centavos.
            const v = resto > 0 ? (pos === n - 1 ? resto : base)
                : Math.floor(saldo / n) + (pos >= n - saldo % n ? 1 : 0);
            linhas[i].valor.value = v > 0 ? texto(v) : '';
        }
        conferir();
    }

    function datas() {
        linhas.forEach((l, i) => {
            const d = new Date(inicio.value + 'T00:00:00Z');
            if (i && modo.value === 'fixo') {
                d.setUTCMonth(d.getUTCMonth() + i + 1, 0);
                d.setUTCDate(Math.min(Number(dia.value), d.getUTCDate()));
            } else if (i) {
                d.setUTCDate(d.getUTCDate() + i * parseInt(modo.value, 10));
            }
            l.data.value = isNaN(d.getTime()) || (i && modo.value === 'fixo' && (!dia.value || !dia.validity.valid))
                ? '' : d.toISOString().slice(0, 10);
        });
        conferir();
    }

    function montar() {
        let v = compra.value.replace(/R\$| /g, '');
        if (v.includes(',')) v = v.replace(/\./g, '').replace(',', '.');
        total = /^\d{1,12}(\.\d{1,2})?$/.test(v) ? Math.round(Number(v) * 100) : 0;
        const n = Number(qtd.value);
        painel.hidden = !total || !Number.isInteger(n) || n < 1 || n > 120;
        salvar.disabled = painel.hidden;
        if (painel.hidden) return;
        if (linhas.length !== n) {
            corpo.textContent = '';
            linhas = Array.from({length:n}, (_, i) => {
                const tr = corpo.insertRow();
                tr.insertCell().textContent = (i + 1) + '/' + n;
                function campo(nome, tipo, label) {
                    const td = tr.insertCell();
                    td.className = 'cpb-field';
                    const el = document.createElement('input');
                    el.type = tipo;
                    el.name = 'previa_cp[' + (i + 1) + '][' + nome + ']';
                    el.required = true;
                    el.setAttribute('aria-label', label + ' da parcela ' + (i + 1));
                    td.appendChild(el);
                    return el;
                }
                const data = campo('data', 'date', 'Vencimento');
                const valor = campo('valor', 'text', 'Valor');
                valor.inputMode = 'decimal';
                valor.pattern = '[0-9]{1,12}([,.][0-9]{1,2})?';
                valor.readOnly = i === n - 1;
                valor.style.textAlign = 'right';
                data.addEventListener('input', () => {
                    if (!i) inicio.value = data.value;
                    conferir();
                });
                valor.addEventListener('input', () => distribuir(i + 1));
                valor.addEventListener('blur', () => {
                    if (valor.validity.valid) valor.value = texto(Math.round(Number(valor.value.replace(',', '.')) * 100));
                });
                return {data, valor};
            });
            datas();
        }
        distribuir(0);
    }
    [inicio, dia, modo].forEach(el => el.addEventListener('input', datas));
    [compra, qtd].forEach(el => el.addEventListener('input', montar));
    montar();
})();

(function () {
    const totalSelecionado = document.getElementById('totalSelecionado');
    const checks = Array.from(document.querySelectorAll('input[type="checkbox"][name="cpcontadores[]"]'));

    function moeda(valor) {
        return valor.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
    }

    function atualizarTotalSelecionado() {
        if (!totalSelecionado) {
            return;
        }

        const total = checks.reduce((soma, check) => {
            if (!check.checked) {
                return soma;
            }
            return soma + parseFloat(check.getAttribute('data-restante') || '0');
        }, 0);

        totalSelecionado.textContent = moeda(total);
    }

    checks.forEach(check => check.addEventListener('change', atualizarTotalSelecionado));
    const marcarFiltrados = document.getElementById('marcar-filtrados');
    const desmarcarFiltrados = document.getElementById('desmarcar-filtrados');

    if (marcarFiltrados) {
        marcarFiltrados.addEventListener('click', function () {
            checks.forEach(check => {
                check.checked = true;
            });
            atualizarTotalSelecionado();
        });
    }

    if (desmarcarFiltrados) {
        desmarcarFiltrados.addEventListener('click', function () {
            checks.forEach(check => {
                check.checked = false;
            });
            atualizarTotalSelecionado();
        });
    }

    atualizarTotalSelecionado();
})();

(function () {
    const usarData = document.getElementById('usar_data');
    const camposData = ['compra_ini', 'compra_fim', 'venc_ini', 'venc_fim']
        .map(id => document.getElementById(id))
        .filter(Boolean);

    if (!usarData) {
        return;
    }

    function atualizarCamposData() {
        const ativo = usarData.value === 'S';
        camposData.forEach(campo => {
            campo.disabled = !ativo;
            campo.style.background = ativo ? '#fff' : '#f1f5f9';
        });
    }

    usarData.addEventListener('change', atualizarCamposData);
    atualizarCamposData();
})();

(function () {
    document.querySelectorAll('.cpb-toggle-baixa').forEach(function (botao) {
        botao.addEventListener('click', function () {
            const alvoId = botao.getAttribute('data-target');
            const alvo = document.getElementById(alvoId);
            if (!alvo) {
                return;
            }
            const aberto = alvo.style.display !== 'none';
            alvo.style.display = aberto ? 'none' : '';
            const labelFechado = alvoId.indexOf('agrupamento') !== -1 ? 'Desdobramento' : 'Baixa';
            botao.textContent = aberto ? labelFechado : 'Ocultar';
        });
    });
})();
</script>

<?php require __DIR__ . '/_select_busca.php'; ?>
<?php require '../../layout/footer.php'; ?>
