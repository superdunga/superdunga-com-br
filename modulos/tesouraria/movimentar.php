<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

require '../../config/auth.php';
require '../../config/conexao.php';
require_once __DIR__ . '/fechamento_troco_lib.php';
require_once __DIR__ . '/comprovantes_lib.php';

garantirTabelasFechamentoTroco($pdo_master);

/* =========================
   MODO EDIÇÃO
========================= */
$id = $_GET['id'] ?? null;
$modoEdicao = !empty($id);
$fluxo = $_GET['fluxo'] ?? '';
$retorno = ($_GET['retorno'] ?? '') === 'conciliar' ? 'conciliar' : '';
$urlRetorno = $retorno === 'conciliar' ? 'conciliar.php' : 'menu_movimentacao.php';
$fluxosEspeciais = [
    'abertura' => [
        'titulo' => 'Abertura de Caixa',
        'tipo' => 'D',
        'historico' => 'Abertura de caixa ',
    ],
    'fechamento' => [
        'titulo' => 'Fechamento de Caixa',
        'tipo' => 'C',
        'historico' => 'Fechamento de caixa ',
    ],
];
$fluxoEspecial = (!$modoEdicao && isset($fluxosEspeciais[$fluxo])) ? $fluxosEspeciais[$fluxo] : null;
$dispensaComprovante = $fluxoEspecial !== null;

if ($modoEdicao && !in_array($_SESSION['nivel'] ?? '', ['MASTER', 'ADMIN'], true)) {
    die("Acesso negado: edição permitida apenas para MASTER ou ADMIN.");
}

/* =========================
   CARREGAR DADOS (EDIÇÃO)
========================= */
$mov = null;
$entradaEdicao = [];
$saidaEdicao = [];
$trocoCaixaEdicao = [];

if ($modoEdicao) {

    /* BUSCAR MOVIMENTAÇÃO */
    $stmt = $pdo_master->prepare("
        SELECT *
        FROM tesouraria_movimentacoes
        WHERE id = ? AND empresa_id = ?
    ");
    $stmt->execute([$id, (int)($_SESSION['empresa_id'] ?? 0)]);
    $mov = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$mov) {
        die("Movimentação não encontrada");
    }
    
    /* BLOQUEIO SE CONCILIADO */
if (!empty($mov['conciliado']) && $mov['conciliado'] == 'S') {
    die("Este lançamento já foi conciliado e não pode ser editado.");
}

    /* BUSCAR DETALHES */
    $stmt = $pdo_master->prepare("
        SELECT *
        FROM tesouraria_movimentacoes_detalhes
        WHERE movimentacao_id = ?
    ");
    $stmt->execute([$id]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $d) {
        if ($d['tipo'] === 'entrada') {
            $entradaEdicao[$d['tipo_dinheiro_id']] = $d['quantidade'];
        } else {
            $saidaEdicao[$d['tipo_dinheiro_id']] = $d['quantidade'];
        }
    }

    $trocoCaixaEdicao = carregarTrocoFechamento($pdo_master, (int)$id);
}

/* =========================
   CARREGAR TIPOS DE DINHEIRO
========================= */
$stmtTipos = $pdo_master->query("
    SELECT id, valor
    FROM tesouraria_tipos_dinheiro
    ORDER BY valor ASC
");
$tiposDinheiro = $stmtTipos->fetchAll(PDO::FETCH_ASSOC);

$tiposMap = [];
foreach ($tiposDinheiro as $t) {
    $tiposMap[(int)$t['id']] = (float)$t['valor'];
}

function saldosDinheiroTesouraria(PDO $pdo, int $empresaId, ?int $ignorarMovimentacaoId = null): array
{
    $whereIgnorar = '';
    $params = [$empresaId];

    if ($ignorarMovimentacaoId !== null) {
        $whereIgnorar = ' AND m.id <> ?';
        $params[] = $ignorarMovimentacaoId;
    }

    $stmt = $pdo->prepare("
        SELECT
            d.tipo_dinheiro_id,
            SUM(
                CASE
                    WHEN d.tipo = 'entrada' THEN d.quantidade
                    WHEN d.tipo = 'saida' THEN -d.quantidade
                    ELSE 0
                END
            ) AS saldo
        FROM tesouraria_movimentacoes_detalhes d
        INNER JOIN tesouraria_movimentacoes m
            ON m.id = d.movimentacao_id
        WHERE m.empresa_id = ?
          $whereIgnorar
        GROUP BY d.tipo_dinheiro_id
    ");
    $stmt->execute($params);

    $saldos = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $saldos[(int)$row['tipo_dinheiro_id']] = (int)$row['saldo'];
    }

    return $saldos;
}

function nomeArquivoSeguroTesouraria(string $nome): string
{
    $nome = basename(str_replace('\\', '/', $nome));
    $nome = trim($nome);

    if ($nome === '') {
        return 'comprovante';
    }

    if (function_exists('mb_check_encoding') && !mb_check_encoding($nome, 'UTF-8')) {
        $convertido = @mb_convert_encoding($nome, 'UTF-8', 'Windows-1252,ISO-8859-1,UTF-8');
        if (is_string($convertido) && $convertido !== '') {
            $nome = $convertido;
        }
    }

    $normalizado = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $nome);
    if (is_string($normalizado) && $normalizado !== '') {
        $nome = $normalizado;
    }

    $nome = preg_replace('/[^\w.\- ]+/', '_', $nome);
    $nome = preg_replace('/\s+/', ' ', (string)$nome);
    $nome = trim((string)$nome, " ._\t\n\r\0\x0B");

    if ($nome === '') {
        return 'comprovante';
    }

    if (function_exists('mb_substr')) {
        return mb_substr($nome, 0, 180, 'UTF-8');
    }

    return substr($nome, 0, 180);
}

/* =========================
   SEPARAR MOEDAS E CÉDULAS
========================= */
$moedas = [];
$cedulas = [];

foreach ($tiposDinheiro as $t) {
    $valor = (float)$t['valor'];

    if ($valor < 2) {
        $moedas[] = [
            'id'    => (int)$t['id'],
            'valor' => $valor
        ];
    } else {
        $cedulas[] = [
            'id'    => (int)$t['id'],
            'valor' => $valor
        ];
    }
}

$moedas = array_merge($moedas, $cedulas);
$cedulas = [];
$linhas = count($moedas);

/* =========================
   BACKEND COMPLETO
========================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    /* BLOQUEIO DE EDIÇÃO SE CONCILIADO */
if ($modoEdicao) {
    $stmtCheck = $pdo_master->prepare("
        SELECT conciliado 
        FROM tesouraria_movimentacoes
        WHERE id = ?
    ");
    $stmtCheck->execute([$id]);
    $conciliado = $stmtCheck->fetchColumn();

    if (!empty($conciliado) && $conciliado == 1) {
        die("Este lançamento já foi conciliado e não pode ser alterado.");
    }
}

    $empresa_id = (int)($_SESSION['empresa_id'] ?? 0);
    $usuario_id = (int)($_SESSION['usuario_id'] ?? 0);

    $tipo = $_POST['tipo_movimentacao'] ?? '';
    if ($fluxoEspecial) {
        $tipo = $fluxoEspecial['tipo'];
    }

    $observacao = trim($_POST['observacao'] ?? '');
    if ($tipo === 'T' && $observacao === '') {
        $observacao = 'Troca';
    }

    if (!empty($_POST['data_mov'])) {
        $data_mov = date('Y-m-d H:i:s', strtotime($_POST['data_mov']));
    } elseif (!$modoEdicao) {
        // A base de fusos do PHP 7.2 da hospedagem ainda aplica o horario de verao antigo.
        $data_mov = (new DateTimeImmutable('now', new DateTimeZone('-03:00')))->format('Y-m-d H:i:s');
    } else {
        $data_mov = date('Y-m-d H:i:s');
    }

    $entrada = $_POST['entrada'] ?? [];
    $saida   = $_POST['saida'] ?? [];
    $trocoCaixa = $fluxo === 'fechamento' ? ($_POST['troco_caixa'] ?? []) : [];

    $totalEntrada = 0.0;
    $totalSaida   = 0.0;

    foreach ($entrada as $tipo_dinheiro_id => $qtd) {
        $tipo_dinheiro_id = (int)$tipo_dinheiro_id;
        $qtd = (int)$qtd;

        if ($qtd > 0 && isset($tiposMap[$tipo_dinheiro_id])) {
            $totalEntrada += $tiposMap[$tipo_dinheiro_id] * $qtd;
        }
    }

    foreach ($saida as $tipo_dinheiro_id => $qtd) {
        $tipo_dinheiro_id = (int)$tipo_dinheiro_id;
        $qtd = (int)$qtd;

        if ($qtd > 0 && isset($tiposMap[$tipo_dinheiro_id])) {
            $totalSaida += $tiposMap[$tipo_dinheiro_id] * $qtd;
        }
    }

    $saldo = $totalEntrada - $totalSaida;

    /* =========================
       VALIDAÇÕES BACKEND
    ========================= */
    if (!in_array($tipo, ['C', 'D', 'T'], true)) {
        die('Tipo de movimentação inválido.');
    }

    if ($observacao === '') {
        die('Informe o histórico.');
    }

    try {
        $anexos = tesComprovantesRecebidos($_FILES['comprovante'] ?? null);
    } catch (InvalidArgumentException $e) {
        http_response_code(422);
        exit($e->getMessage());
    }
    $totalArquivos = count($anexos);

    $totalArquivosExistentes = 0;
    if ($modoEdicao) {
        $stmtExist = $pdo_master->prepare("
            SELECT COUNT(*) 
            FROM tesouraria_comprovantes
            WHERE movimentacao_id = ?
        ");
        $stmtExist->execute([$id]);
        $totalArquivosExistentes = (int)$stmtExist->fetchColumn();
    }

    $exigirComprovante = !$modoEdicao && !$dispensaComprovante && $tipo === 'D';
    if ($exigirComprovante && ($totalArquivos + $totalArquivosExistentes) === 0) {
        die('Anexe pelo menos um comprovante.');
    }

    if ($tipo === 'D' && $totalSaida <= $totalEntrada) {
        die('Débito inválido.');
    }

    if ($tipo === 'C' && $totalEntrada <= $totalSaida) {
        die('Crédito inválido.');
    }

    if ($tipo === 'T' && round($totalEntrada, 2) !== round($totalSaida, 2)) {
        die('Troca inválida.');
    }

    $saldosAtuais = saldosDinheiroTesouraria($pdo_master, $empresa_id, $modoEdicao ? (int)$id : null);
    $tiposMovimentados = array_unique(array_merge(array_keys($entrada), array_keys($saida)));

    foreach ($tiposMovimentados as $tipo_dinheiro_id) {
        $tipo_dinheiro_id = (int)$tipo_dinheiro_id;
        $qtdEntrada = max(0, (int)($entrada[$tipo_dinheiro_id] ?? 0));
        $qtdSaida = max(0, (int)($saida[$tipo_dinheiro_id] ?? 0));

        if ($qtdEntrada === 0 && $qtdSaida === 0) {
            continue;
        }

        $saldoAtualTipo = (int)($saldosAtuais[$tipo_dinheiro_id] ?? 0);
        $saldoDepois = $saldoAtualTipo + $qtdEntrada - $qtdSaida;

        if ($saldoDepois < 0) {
            $valorTipo = $tiposMap[$tipo_dinheiro_id] ?? 0;
            die(
                'Saldo insuficiente para R$ ' .
                number_format((float)$valorTipo, 2, ',', '.') .
                '. Saldo atual: ' . $saldoAtualTipo .
                ', saida informada: ' . $qtdSaida . '.'
            );
        }
    }

    $anexosGravados = [];
    try {
        $pdo_master->beginTransaction();

        if (!$modoEdicao) {
            /* =========================
               EVITAR DUPLICIDADE
            ========================= */
            $verifica = $pdo_master->prepare("
                SELECT id
                FROM tesouraria_movimentacoes
                WHERE empresa_id = ?
                  AND usuario_id = ?
                  AND tipo_operacao = ?
                  AND valor_operacao = ?
                  AND valor_entregue = ?
                  AND valor_troco = ?
                  AND observacao = ?
                  AND DATE(data_mov) = DATE(?)
                ORDER BY id DESC
                LIMIT 1
            ");

            $verifica->execute([
                $empresa_id,
                $usuario_id,
                $tipo,
                round($saldo, 2),
                round($totalSaida, 2),
                round($totalEntrada, 2),
                $observacao,
                $data_mov
            ]);

            $jaExiste = $verifica->fetch(PDO::FETCH_ASSOC);

            if ($jaExiste) {
                if ($fluxo === 'fechamento') {
                    salvarTrocoFechamento(
                        $pdo_master,
                        (int)$jaExiste['id'],
                        $empresa_id,
                        $usuario_id,
                        $trocoCaixa,
                        $tiposMap
                    );
                    $pdo_master->commit();
                } else {
                    $pdo_master->rollBack();
                }
                header("Location: movimentar.php?sucesso=1&mov_id=" . $jaExiste['id'] . ($fluxoEspecial ? "&fluxo=" . urlencode($fluxo) : ""));
                exit;
            }
        }

        if ($modoEdicao) {

            /* =========================
               REVERTER ESTOQUE ANTIGO
            ========================= */
            $stmtAntigos = $pdo_master->prepare("
                SELECT tipo, tipo_dinheiro_id, quantidade
                FROM tesouraria_movimentacoes_detalhes
                WHERE movimentacao_id = ?
            ");
            $stmtAntigos->execute([$id]);
            $detalhesAntigos = $stmtAntigos->fetchAll(PDO::FETCH_ASSOC);

            $stmtReverteEntrada = $pdo_master->prepare("
                UPDATE tesouraria_estoque
                SET quantidade = quantidade - ?
                WHERE tipo_dinheiro_id = ?
            ");

            $stmtReverteSaida = $pdo_master->prepare("
                INSERT INTO tesouraria_estoque (tipo_dinheiro_id, quantidade)
                VALUES (?, ?)
                ON DUPLICATE KEY UPDATE quantidade = quantidade + VALUES(quantidade)
            ");

            foreach ($detalhesAntigos as $det) {
                if ($det['tipo'] === 'entrada') {
                    $stmtReverteEntrada->execute([
                        (int)$det['quantidade'],
                        (int)$det['tipo_dinheiro_id']
                    ]);
                } else {
                    $stmtReverteSaida->execute([
                        (int)$det['tipo_dinheiro_id'],
                        (int)$det['quantidade']
                    ]);
                }
            }

            /* =========================
               APAGAR DETALHES ANTIGOS
            ========================= */
            $stmtDeleteDetalhes = $pdo_master->prepare("
                DELETE FROM tesouraria_movimentacoes_detalhes
                WHERE movimentacao_id = ?
            ");
            $stmtDeleteDetalhes->execute([$id]);

            /* =========================
               ATUALIZAR CABEÇALHO
            ========================= */
            $stmt = $pdo_master->prepare("
                UPDATE tesouraria_movimentacoes
                SET
                    tipo_operacao = ?,
                    valor_operacao = ?,
                    valor_entregue = ?,
                    valor_troco = ?,
                    observacao = ?,
                    data_mov = ?
                WHERE id = ?
            ");

            $stmt->execute([
                $tipo,
                round($saldo, 2),
                round($totalSaida, 2),
                round($totalEntrada, 2),
                $observacao,
                $data_mov,
                $id
            ]);

            $mov_id = $id;

        } else {

            /* =========================
               SALVAR CABEÇALHO
            ========================= */
            $stmt = $pdo_master->prepare("
                INSERT INTO tesouraria_movimentacoes
                (
                    empresa_id,
                    usuario_id,
                    tipo_operacao,
                    valor_operacao,
                    valor_entregue,
                    valor_troco,
                    observacao,
                    data_mov
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->execute([
                $empresa_id,
                $usuario_id,
                $tipo,
                round($saldo, 2),
                round($totalSaida, 2),
                round($totalEntrada, 2),
                $observacao,
                $data_mov
            ]);

            $mov_id = $pdo_master->lastInsertId();
        }

        /* =========================
           SALVAR COMPROVANTES
        ========================= */
        if ($anexos) {
            $pastaBase = tesComprovantePastaPrivada();
            if (!is_dir($pastaBase) && !@mkdir($pastaBase, 0700, true) && !is_dir($pastaBase)) {
                throw new RuntimeException('Nao foi possivel guardar os comprovantes.');
            }

            $stmtComp = $pdo_master->prepare("
                INSERT INTO tesouraria_comprovantes
                (movimentacao_id, caminho_arquivo, nome_original, usuario_id)
                VALUES (?, ?, ?, ?)
            ");

            foreach ($anexos as $anexo) {
                $novoNome = bin2hex(random_bytes(16)) . '.' . $anexo['ext'];
                $destino = $pastaBase . DIRECTORY_SEPARATOR . $novoNome;
                if (!@move_uploaded_file($anexo['tmp'], $destino)) {
                    throw new RuntimeException('Falha ao guardar o comprovante.');
                }
                $anexosGravados[] = $destino;
                $stmtComp->execute([$mov_id, 'privado/comprovantes/' . $novoNome,
                    nomeArquivoSeguroTesouraria($anexo['nome']), $usuario_id]);
            }
        }

        /* =========================
           SALVAR DETALHES - ENTRADA
        ========================= */
        $stmtDetalheEntrada = $pdo_master->prepare("
            INSERT INTO tesouraria_movimentacoes_detalhes
            (movimentacao_id, tipo, tipo_dinheiro_id, quantidade, valor_unitario)
            VALUES (?, 'entrada', ?, ?, ?)
        ");

        foreach ($entrada as $tipo_dinheiro_id => $qtd) {
            $tipo_dinheiro_id = (int)$tipo_dinheiro_id;
            $qtd = (int)$qtd;

            if ($qtd > 0 && isset($tiposMap[$tipo_dinheiro_id])) {
                $stmtDetalheEntrada->execute([
                    $mov_id,
                    $tipo_dinheiro_id,
                    $qtd,
                    $tiposMap[$tipo_dinheiro_id]
                ]);
            }
        }

        /* =========================
           SALVAR DETALHES - SAÍDA
        ========================= */
        $stmtDetalheSaida = $pdo_master->prepare("
            INSERT INTO tesouraria_movimentacoes_detalhes
            (movimentacao_id, tipo, tipo_dinheiro_id, quantidade, valor_unitario)
            VALUES (?, 'saida', ?, ?, ?)
        ");

        foreach ($saida as $tipo_dinheiro_id => $qtd) {
            $tipo_dinheiro_id = (int)$tipo_dinheiro_id;
            $qtd = (int)$qtd;

            if ($qtd > 0 && isset($tiposMap[$tipo_dinheiro_id])) {
                $stmtDetalheSaida->execute([
                    $mov_id,
                    $tipo_dinheiro_id,
                    $qtd,
                    $tiposMap[$tipo_dinheiro_id]
                ]);
            }
        }

        /* =========================
           ATUALIZAR ESTOQUE - ENTRADA
        ========================= */
        $stmtEstoqueEntrada = $pdo_master->prepare("
            INSERT INTO tesouraria_estoque (tipo_dinheiro_id, quantidade)
            VALUES (?, ?)
            ON DUPLICATE KEY UPDATE quantidade = quantidade + VALUES(quantidade)
        ");

        foreach ($entrada as $tipo_dinheiro_id => $qtd) {
            $tipo_dinheiro_id = (int)$tipo_dinheiro_id;
            $qtd = (int)$qtd;

            if ($qtd > 0 && isset($tiposMap[$tipo_dinheiro_id])) {
                $stmtEstoqueEntrada->execute([$tipo_dinheiro_id, $qtd]);
            }
        }

        /* =========================
           ATUALIZAR ESTOQUE - SAÍDA
        ========================= */
        $stmtEstoqueSaida = $pdo_master->prepare("
            UPDATE tesouraria_estoque
            SET quantidade = quantidade - ?
            WHERE tipo_dinheiro_id = ?
        ");

        foreach ($saida as $tipo_dinheiro_id => $qtd) {
            $tipo_dinheiro_id = (int)$tipo_dinheiro_id;
            $qtd = (int)$qtd;

            if ($qtd > 0 && isset($tiposMap[$tipo_dinheiro_id])) {
                $stmtEstoqueSaida->execute([$qtd, $tipo_dinheiro_id]);
            }
        }

        if ($fluxo === 'fechamento') {
            salvarTrocoFechamento(
                $pdo_master,
                (int)$mov_id,
                $empresa_id,
                $usuario_id,
                $trocoCaixa,
                $tiposMap
            );
        }

        $pdo_master->commit();

        header("Location: movimentar.php?sucesso=1&mov_id=" . $mov_id . ($modoEdicao ? "&id=" . $mov_id : "") . ($fluxoEspecial ? "&fluxo=" . urlencode($fluxo) : "") . ($retorno !== '' ? "&retorno=" . urlencode($retorno) : ""));
        exit;

    } catch (Throwable $e) {
        if ($pdo_master->inTransaction()) {
            $pdo_master->rollBack();
            foreach ($anexosGravados as $arquivo) { @unlink($arquivo); }
        }

        die("Erro ao salvar movimentação: " . $e->getMessage());
    }
}

require '../../layout/header.php';

if (isset($_GET['sucesso'])) {
    $movIdSucesso = (int)($_GET['mov_id'] ?? 0);
    $stmtDataSucesso = $pdo_master->prepare("SELECT DATE(data_mov) FROM tesouraria_movimentacoes WHERE id = ? AND empresa_id = ? LIMIT 1");
    $stmtDataSucesso->execute([$movIdSucesso, (int)($_SESSION['empresa_id'] ?? 0)]);
    $dataMovSucesso = (string)($stmtDataSucesso->fetchColumn() ?: date('Y-m-d'));
    $urlAposSucesso = $retorno === 'conciliar'
        ? 'conciliar.php'
        : 'extrato.php?data_ini=' . urlencode($dataMovSucesso)
            . '&data_fim=' . urlencode($dataMovSucesso)
            . '&mov_id=' . $movIdSucesso
            . '#movimento-' . $movIdSucesso;
    echo '<script>setTimeout(function(){ window.location.href=' . json_encode($urlAposSucesso) . '; }, 0);</script>';
    echo "<script>alert('Movimentação salva com sucesso');</script>";
}

$mov_id = $modoEdicao ? $id : ($_GET['mov_id'] ?? null);
$comprovantes = [];
$tipoFormulario = $mov['tipo_operacao'] ?? ($fluxoEspecial['tipo'] ?? '');
$historicoFormulario = $mov['observacao'] ?? ($fluxoEspecial['historico'] ?? '');
$urlVoltar = $urlRetorno;
$mostrarEntrada = !$fluxoEspecial || $fluxo === 'fechamento';
$mostrarSaida = !$fluxoEspecial || $fluxo === 'abertura';
$colunaDinheiro = ($mostrarEntrada && $mostrarSaida) || $fluxo === 'fechamento' ? 'col-12 col-lg-6' : 'col-12';

if ($mov_id) {
    $stmt = $pdo_master->prepare("
        SELECT c.*
        FROM tesouraria_comprovantes c
        INNER JOIN tesouraria_movimentacoes m ON m.id=c.movimentacao_id
        WHERE c.movimentacao_id = ? AND m.empresa_id = ?
    ");
    $stmt->execute([$mov_id, (int)($_SESSION['empresa_id'] ?? 0)]);
    $comprovantes = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
?>

<style>
body {
    font-size: 13px;
}

.card-body {
    padding: 10px;
}

h4 {
    font-size: 16px;
    margin-bottom: 6px;
}

h5 {
    font-size: 14px;
    margin-bottom: 6px;
}

label {
    font-size: 12px;
    margin-bottom: 2px;
    font-weight: 600;
}

hr.my-2 {
    margin-top: 8px !important;
    margin-bottom: 8px !important;
}

/* Tipo de movimentação */
.btn-tipo {
    width: 100%;
    font-size: 12px;
    padding: 6px 2px;
    background: #f1f1f1;
    color: #333;
    border: 1px solid #ccc;
    font-weight: 600;
}

.btn-tipo:hover {
    background: #e0e0e0;
}

.btn-tipo.ativo {
    background: #212529;
    color: #fff;
    border: 2px solid #000;
}

/* Blocos de dinheiro */
.titulo-secao {
    font-size: 14px;
    font-weight: 700;
    margin-bottom: 4px;
}

.subcabecalho {
    display: flex;
    gap: 8px;
    margin-bottom: 4px;
    font-size: 12px;
    font-weight: 700;
}

.subcabecalho .coluna {
    width: 50%;
}

.linha-dupla {
    display: flex;
    gap: 8px;
    margin-bottom: 4px;
}

.bloco-dinheiro {
    width: 50%;
    display: flex;
    align-items: center;
    gap: 4px;
    min-height: 32px;
}

.valor-label {
    width: 55px;
    min-width: 55px;
    font-size: 14px;
    font-weight: 600;
    text-align: right;
}

.qtd {
    width: 48px;
    min-width: 48px;
    height: 30px;
    text-align: center;
    background-color: #e9ecef;
    font-size: 15px;
    font-weight: 600;
    padding: 2px;
    cursor: default;
}

.btn-ajuste {
    padding: 2px 6px;
    font-size: 12px;
    line-height: 1.1;
}

.total-denominacao {
    min-width: 72px;
    font-size: 12px;
    font-weight: 700;
    text-align: right;
    color: #495057;
    background: #f8f9fa;
    border: 1px solid #dee2e6;
    border-radius: 6px;
    padding: 3px 6px;
    user-select: none;
}

.total-secao {
    font-size: 12px;
    font-weight: 700;
    margin-top: 4px;
}

/* Resultado */
#saldoFinal {
    font-size: 16px;
    margin: 2px 0;
    font-weight: 700;
}

#msgSaldo {
    font-size: 12px;
    font-weight: 700;
}

/* Histórico e anexos */
textarea {
    font-size: 12px;
    min-height: 58px;
}

input[type="file"] {
    font-size: 12px;
}

#listaArquivos {
    font-size: 12px;
    margin-top: 6px;
}

.arquivo-item {
    background: #f8f9fa;
    padding: 4px 6px;
    border-radius: 6px;
    margin-bottom: 4px;
    border: 1px solid #ddd;
    font-size: 11px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 6px;
}

.arquivo-item .nome-arquivo {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    flex: 1;
}

/* Mobile */
@media (max-width: 576px) {
    body {
        font-size: 12px;
    }

    .card-body {
        padding: 8px;
    }

    h4 {
        font-size: 15px;
    }

    h5 {
        font-size: 13px;
    }

    .btn-tipo {
        font-size: 11px;
        padding: 5px 2px;
    }

    .valor-label {
        width: 52px;
        min-width: 52px;
        font-size: 13px;
    }

    .qtd {
        width: 44px;
        min-width: 44px;
        height: 28px;
        font-size: 14px;
    }

    .btn-ajuste {
        padding: 2px 5px;
        font-size: 11px;
    }

    .total-denominacao {
        min-width: 62px;
        font-size: 11px;
        padding: 2px 4px;
    }

    #saldoFinal {
        font-size: 15px;
    }

    .subcabecalho {
        font-size: 11px;
    }
}

.contagem-card {
    height: 100%;
    padding: 14px;
    background: #fff;
    border: 1px solid #dfe6ef;
    border-radius: 8px;
}

.contagem-card-troco {
    border-top: 4px solid #f0ad4e;
}

.contagem-card-sangria {
    border-top: 4px solid #198754;
}

.resumo-fechamento {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
    margin-top: 10px;
}

.resumo-fechamento-item {
    padding: 9px 10px;
    background: #f8fafc;
    border: 1px solid #e3e9f0;
    border-radius: 8px;
}

.resumo-fechamento-item span {
    display: block;
    color: #5a6877;
    font-size: 12px;
    font-weight: 700;
}

.resumo-fechamento-item strong {
    display: block;
    margin-top: 2px;
    font-size: 17px;
    color: #17283b;
}

/* UX mobile-first para tesouraria */
.card.shadow-sm {
    max-width: 1180px;
    margin: 0 auto 88px;
    border: 0;
    border-radius: 8px;
    overflow: hidden;
}

.card.shadow-sm > .card-body {
    padding: 16px;
    background: #f4f7fb;
}

.card.shadow-sm h4.mb-1 {
    margin: -16px -16px 16px;
    padding: 16px 18px;
    background: #143b78;
    color: #fff;
    font-size: 20px;
    font-weight: 800;
}

.card.shadow-sm form > .mb-2:first-child,
.card.shadow-sm form > .row,
.card.shadow-sm form > .text-center,
.card.shadow-sm form > .mt-2 {
    background: #fff;
    border: 1px solid #dfe6ef;
    border-radius: 8px;
    padding: 14px;
    margin-bottom: 14px;
}

.card.shadow-sm label {
    font-size: 13px;
    margin-bottom: 5px;
    font-weight: 700;
    color: #263646;
}

.btn-tipo {
    font-size: 14px;
    padding: 11px 8px;
    background: #f8fafc;
    color: #263646;
    border: 1px solid #cfd8e3;
    border-radius: 8px;
    font-weight: 800;
}

.btn-tipo.ativo {
    background: #143b78;
    color: #fff;
    border-color: #143b78;
    box-shadow: 0 0 0 3px rgba(20, 59, 120, .12);
}

.titulo-secao {
    font-size: 16px;
    font-weight: 800;
    margin-bottom: 10px;
}

.subcabecalho {
    display: grid;
    grid-template-columns: 1fr;
    gap: 10px;
    margin-bottom: 6px;
    color: #5a6877;
    font-size: 12px;
    font-weight: 800;
    text-transform: uppercase;
}

.subcabecalho .coluna {
    width: auto;
}

.subcabecalho .coluna:nth-child(2) {
    display: none;
}

.linha-dupla {
    display: grid;
    grid-template-columns: 1fr;
    gap: 10px;
    margin-bottom: 8px;
}

.linha-dupla .bloco-dinheiro:nth-child(2) {
    display: none;
}

.bloco-dinheiro {
    width: auto;
    display: grid;
    grid-template-columns: 76px 34px 48px 34px 42px minmax(76px, 1fr);
    align-items: center;
    gap: 5px;
    min-height: 42px;
    padding: 6px;
    background: #f8fafc;
    border: 1px solid #e3e9f0;
    border-radius: 8px;
}

.valor-label {
    width: auto;
    min-width: 0;
    font-size: 14px;
    font-weight: 800;
    text-align: right;
    color: #1f2d3d;
    white-space: nowrap;
}

.qtd {
    width: 100%;
    min-width: 0;
    height: 34px;
    text-align: center;
    background-color: #fff;
    font-size: 16px;
    font-weight: 800;
    padding: 2px 4px;
    border: 1px solid #cfd8e3;
}

.btn-ajuste {
    width: 100%;
    height: 34px;
    padding: 0;
    font-size: 13px;
    line-height: 1;
    border-radius: 7px;
    font-weight: 800;
}

.total-denominacao {
    min-width: 0;
    font-size: 13px;
    font-weight: 800;
    text-align: right;
    color: #243447;
    background: #eef4fb;
    border: 0;
    border-radius: 7px;
    padding: 6px 7px;
    white-space: nowrap;
}

.total-secao {
    font-size: 15px;
    font-weight: 800;
    margin-top: 10px;
    padding: 10px 12px;
    background: #f8fafc;
    border-radius: 8px;
    text-align: right;
}

.card.shadow-sm form > .text-center {
    position: sticky;
    bottom: 10px;
    z-index: 5;
    border-left: 5px solid #143b78;
    box-shadow: 0 10px 24px rgba(17, 33, 54, .12);
}

.card.shadow-sm form > .text-center h5 {
    font-size: 13px;
    font-weight: 800;
    margin: 0;
    color: #5a6877;
    text-transform: uppercase;
}

#saldoFinal {
    font-size: 24px;
    margin: 2px 0 0;
    font-weight: 900;
}

#msgSaldo {
    font-size: 13px;
    font-weight: 800;
}

textarea {
    font-size: 14px;
    min-height: 86px;
}

#btnSalvar {
    min-height: 48px;
    font-size: 16px;
    font-weight: 800;
}

@media (max-width: 992px) {
    .card.shadow-sm form > .row > [class*="col-"] {
        flex: 0 0 100%;
        max-width: 100%;
    }

    .linha-dupla,
    .subcabecalho {
        grid-template-columns: 1fr;
    }

    .subcabecalho .coluna:nth-child(2) {
        display: none;
    }
}

@media (max-width: 576px) {
    .card.shadow-sm {
        margin-bottom: 96px;
    }

    .card.shadow-sm > .card-body {
        padding: 10px;
    }

    .card.shadow-sm h4.mb-1 {
        margin: -10px -10px 12px;
        padding: 14px;
        font-size: 18px;
    }

    .card.shadow-sm form > .mb-2:first-child,
    .card.shadow-sm form > .row,
    .card.shadow-sm form > .text-center,
    .card.shadow-sm form > .mt-2 {
        padding: 10px;
    }

    .bloco-dinheiro {
        grid-template-columns: 72px 34px 44px 34px 42px minmax(66px, 1fr);
        gap: 4px;
        padding: 5px;
    }

    .valor-label {
        font-size: 13px;
    }

    .total-denominacao {
        font-size: 12px;
        padding: 6px 5px;
    }

    #saldoFinal {
        font-size: 22px;
    }

    .resumo-fechamento {
        grid-template-columns: 1fr;
        gap: 7px;
    }
}
</style>

<div class="card shadow-sm">
    <div class="card-body">

        <h4 class="mb-1"><?= htmlspecialchars($fluxoEspecial['titulo'] ?? 'Tesouraria') ?></h4>

        <form method="POST" enctype="multipart/form-data" id="formMovimentacao">

            <div class="mb-2">
                <label>Tipo de Movimentação</label>

                <div class="row mt-1">
                    <div class="col-4">
                        <button type="button" class="btn btn-tipo" onclick="setTipo('C', this)" <?= $fluxoEspecial ? 'disabled' : '' ?>>
                            Crédito
                        </button>
                    </div>

                    <div class="col-4">
                        <button type="button" class="btn btn-tipo" onclick="setTipo('D', this)" <?= $fluxoEspecial ? 'disabled' : '' ?>>
                            Débito
                        </button>
                    </div>

                    <div class="col-4">
                        <button type="button" class="btn btn-tipo" onclick="setTipo('T', this)" <?= $fluxoEspecial ? 'disabled' : '' ?>>
                            Troca
                        </button>
                    </div>
                </div>

                <?php if ($fluxoEspecial): ?>
                    <div class="form-text">Tipo fixo para esta rotina.</div>
                <?php endif; ?>

                <input type="hidden" name="tipo_movimentacao" id="tipoMovimentacao" value="<?= htmlspecialchars($tipoFormulario) ?>">
            </div>

            <div class="row">
                <!-- Entrada -->
                <?php if ($mostrarEntrada): ?>
                <div class="<?= htmlspecialchars($colunaDinheiro) ?> mb-2">
                    <div class="contagem-card <?= $fluxo === 'fechamento' ? 'contagem-card-sangria' : '' ?>">
                    <div class="titulo-secao text-success"><?= $fluxo === 'fechamento' ? 'Sangria para Tesouraria' : 'Entrada de dinheiro' ?></div>

                    <div class="subcabecalho">
                        <div class="coluna">Valores</div>
                        <div class="coluna">Cédulas</div>
                    </div>

                    <?php for ($i = 0; $i < $linhas; $i++): ?>
                        <div class="linha-dupla">

                            <div class="bloco-dinheiro">
                                <?php if (isset($moedas[$i])): ?>
                                    <span class="valor-label">R$ <?= number_format($moedas[$i]['valor'], 2, ',', '.') ?></span>

                                    <button type="button" class="btn btn-outline-danger btn-ajuste btn-minus">-</button>

                                    <input
                                        type="text"
                                        readonly
                                        class="form-control qtd entrada"
                                        name="entrada[<?= $moedas[$i]['id'] ?>]"
                                        data-valor="<?= htmlspecialchars($moedas[$i]['valor']) ?>"
                                        value="<?= $entradaEdicao[$moedas[$i]['id']] ?? 0 ?>"
                                    >

                                    <button type="button" class="btn btn-outline-success btn-ajuste btn-plus">+</button>
                                    <button type="button" class="btn btn-outline-primary btn-ajuste btn-plus10">+10</button>
                                    <span class="total-denominacao">R$ 0,00</span>
                                <?php endif; ?>
                            </div>

                            <div class="bloco-dinheiro">
                                <?php if (isset($cedulas[$i])): ?>
                                    <span class="valor-label">R$ <?= number_format($cedulas[$i]['valor'], 2, ',', '.') ?></span>

                                    <button type="button" class="btn btn-outline-danger btn-ajuste btn-minus">-</button>

                                    <input
                                        type="text"
                                        readonly
                                        class="form-control qtd entrada"
                                        name="entrada[<?= $cedulas[$i]['id'] ?>]"
                                        data-valor="<?= htmlspecialchars($cedulas[$i]['valor']) ?>"
                                        value="<?= $entradaEdicao[$cedulas[$i]['id']] ?? 0 ?>"
                                    >

                                    <button type="button" class="btn btn-outline-success btn-ajuste btn-plus">+</button>
                                    <button type="button" class="btn btn-outline-primary btn-ajuste btn-plus10">+10</button>
                                    <span class="total-denominacao">R$ 0,00</span>
                                <?php endif; ?>
                            </div>

                        </div>
                    <?php endfor; ?>

                    <div class="total-secao">
                        <?= $fluxo === 'fechamento' ? 'Total da Sangria' : 'Total Entrada' ?>: R$ <span id="totalEntrada">0,00</span>
                    </div>
                    </div>
                </div>
                <?php else: ?>
                    <span id="totalEntrada" class="d-none">0,00</span>
                <?php endif; ?>

                <?php if ($fluxo === 'fechamento'): ?>
                <div class="<?= htmlspecialchars($colunaDinheiro) ?> mb-2">
                    <div class="contagem-card contagem-card-troco">
                    <div class="titulo-secao text-warning">Troco para Caixa Seguinte <small class="text-muted">(opcional)</small></div>

                    <div class="subcabecalho">
                        <div class="coluna">Valores</div>
                        <div class="coluna">Cédulas</div>
                    </div>

                    <?php for ($i = 0; $i < $linhas; $i++): ?>
                        <div class="linha-dupla">
                            <div class="bloco-dinheiro">
                                <?php if (isset($moedas[$i])): ?>
                                    <span class="valor-label">R$ <?= number_format($moedas[$i]['valor'], 2, ',', '.') ?></span>
                                    <button type="button" class="btn btn-outline-danger btn-ajuste btn-minus">-</button>
                                    <input
                                        type="text"
                                        readonly
                                        class="form-control qtd troco-caixa"
                                        name="troco_caixa[<?= $moedas[$i]['id'] ?>]"
                                        data-valor="<?= htmlspecialchars($moedas[$i]['valor']) ?>"
                                        value="<?= $trocoCaixaEdicao[$moedas[$i]['id']] ?? 0 ?>"
                                    >
                                    <button type="button" class="btn btn-outline-success btn-ajuste btn-plus">+</button>
                                    <button type="button" class="btn btn-outline-primary btn-ajuste btn-plus10">+10</button>
                                    <span class="total-denominacao">R$ 0,00</span>
                                <?php endif; ?>
                            </div>

                            <div class="bloco-dinheiro">
                                <?php if (isset($cedulas[$i])): ?>
                                    <span class="valor-label">R$ <?= number_format($cedulas[$i]['valor'], 2, ',', '.') ?></span>
                                    <button type="button" class="btn btn-outline-danger btn-ajuste btn-minus">-</button>
                                    <input
                                        type="text"
                                        readonly
                                        class="form-control qtd troco-caixa"
                                        name="troco_caixa[<?= $cedulas[$i]['id'] ?>]"
                                        data-valor="<?= htmlspecialchars($cedulas[$i]['valor']) ?>"
                                        value="<?= $trocoCaixaEdicao[$cedulas[$i]['id']] ?? 0 ?>"
                                    >
                                    <button type="button" class="btn btn-outline-success btn-ajuste btn-plus">+</button>
                                    <button type="button" class="btn btn-outline-primary btn-ajuste btn-plus10">+10</button>
                                    <span class="total-denominacao">R$ 0,00</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endfor; ?>

                    <div class="total-secao">
                        Total do Troco: R$ <span id="totalTrocoCaixa">0,00</span>
                    </div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Saída -->
                <?php if ($mostrarSaida): ?>
                <div class="<?= htmlspecialchars($colunaDinheiro) ?> mb-2">
                    <div class="titulo-secao text-danger">Saída de dinheiro</div>

                    <div class="subcabecalho">
                        <div class="coluna">Valores</div>
                        <div class="coluna">Cédulas</div>
                    </div>

                    <?php for ($i = 0; $i < $linhas; $i++): ?>
                        <div class="linha-dupla">

                            <div class="bloco-dinheiro">
                                <?php if (isset($moedas[$i])): ?>
                                    <span class="valor-label">R$ <?= number_format($moedas[$i]['valor'], 2, ',', '.') ?></span>

                                    <button type="button" class="btn btn-outline-danger btn-ajuste btn-minus">-</button>

                                    <input
                                        type="text"
                                        readonly
                                        class="form-control qtd saida"
                                        name="saida[<?= $moedas[$i]['id'] ?>]"
                                        data-valor="<?= htmlspecialchars($moedas[$i]['valor']) ?>"
                                        value="<?= $saidaEdicao[$moedas[$i]['id']] ?? 0 ?>"
                                    >

                                    <button type="button" class="btn btn-outline-success btn-ajuste btn-plus">+</button>
                                    <button type="button" class="btn btn-outline-primary btn-ajuste btn-plus10">+10</button>
                                    <span class="total-denominacao">R$ 0,00</span>
                                <?php endif; ?>
                            </div>

                            <div class="bloco-dinheiro">
                                <?php if (isset($cedulas[$i])): ?>
                                    <span class="valor-label">R$ <?= number_format($cedulas[$i]['valor'], 2, ',', '.') ?></span>

                                    <button type="button" class="btn btn-outline-danger btn-ajuste btn-minus">-</button>

                                    <input
                                        type="text"
                                        readonly
                                        class="form-control qtd saida"
                                        name="saida[<?= $cedulas[$i]['id'] ?>]"
                                        data-valor="<?= htmlspecialchars($cedulas[$i]['valor']) ?>"
                                        value="<?= $saidaEdicao[$cedulas[$i]['id']] ?? 0 ?>"
                                    >

                                    <button type="button" class="btn btn-outline-success btn-ajuste btn-plus">+</button>
                                    <button type="button" class="btn btn-outline-primary btn-ajuste btn-plus10">+10</button>
                                    <span class="total-denominacao">R$ 0,00</span>
                                <?php endif; ?>
                            </div>

                        </div>
                    <?php endfor; ?>

                    <div class="total-secao">
                        Total Saída: R$ <span id="totalSaida">0,00</span>
                    </div>
                </div>
                <?php else: ?>
                    <span id="totalSaida" class="d-none">0,00</span>
                <?php endif; ?>
            </div>

            <hr class="my-2">

            <div class="text-center">
                <?php if ($fluxo === 'fechamento'): ?>
                    <h5>Resumo do Fechamento</h5>
                    <div class="resumo-fechamento">
                        <div class="resumo-fechamento-item">
                            <span>Sangria para Tesouraria</span>
                            <strong id="saldoFinal">R$ 0,00</strong>
                        </div>
                        <div class="resumo-fechamento-item">
                            <span>Troco para Caixa Seguinte</span>
                            <strong id="resumoTrocoCaixa">R$ 0,00</strong>
                        </div>
                    </div>
                <?php else: ?>
                    <h5>Resultado da Movimentação</h5>
                    <h3 id="saldoFinal">R$ 0,00</h3>
                <?php endif; ?>
                <div id="msgSaldo"></div>
            </div>

            <hr class="my-2">

            <?php if ($modoEdicao): ?>
<div class="row mb-2">
    <div class="col-md-4">
        <label>Data do Lançamento</label>
        <input type="datetime-local" 
               name="data_mov" 
               class="form-control"
               value="<?= !empty($mov['data_mov']) ? date('Y-m-d\TH:i', strtotime($mov['data_mov'])) : '' ?>">
    </div>
</div>
<?php endif; ?>

            <div class="row">
                <div class="<?= $dispensaComprovante ? 'col-md-12' : 'col-md-6' ?> mb-2">
                    <label>Histórico *</label>
                    <textarea name="observacao" class="form-control"><?= htmlspecialchars($historicoFormulario) ?></textarea>
                </div>

                <?php if (!$dispensaComprovante): ?>
                <div class="col-md-6 mb-2">
                    <label for="comprovante">Comprovantes <span id="indicadorComprovante"><?= !$modoEdicao && $tipoFormulario === 'D' ? '*' : '(opcional)' ?></span></label>

                    <?php if (!empty($comprovantes)): ?>
                        <div style="margin-top:10px;">
                            <strong>Comprovantes salvos:</strong>

                            <?php foreach ($comprovantes as $c): ?>
                                <div>
                                    <a href="download.php?file=<?= rawurlencode($c['caminho_arquivo']) ?>" target="_blank" rel="noopener">
                                        📎 <?= htmlspecialchars($c['nome_original']) ?>
                                    </a>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <input type="file" id="comprovante" name="comprovante[]" multiple class="form-control" accept=".jpg,.jpeg,.png,.pdf,.csv,.docx">
                    <small class="text-muted">JPG, PNG, PDF, CSV ou DOCX. At&eacute; 10 MB por arquivo.</small>
                    <div id="listaArquivos"></div>
                </div>
                <?php endif; ?>
            </div>

            <div class="mt-2">
                <button type="submit" id="btnSalvar" class="btn btn-success w-100" <?= $modoEdicao ? '' : 'disabled' ?>>
                    Salvar Movimentação
                </button>
            </div>

        </form>

    </div>
</div>

<script>
function setTipo(tipo, btn) {
    const obs = document.querySelector('textarea[name="observacao"]');
    if (tipo === 'T' && !obs.value.trim()) {
        obs.value = 'Troca';
        obs.dataset.automatico = '1';
    } else if (tipo !== 'T' && obs.dataset.automatico) {
        obs.value = '';
        delete obs.dataset.automatico;
    }
    const indicador = document.getElementById('indicadorComprovante');
    if (indicador) indicador.textContent = tipo === 'D' && !<?= $modoEdicao ? 'true' : 'false' ?> ? '*' : '(opcional)';
    document.getElementById('tipoMovimentacao').value = tipo;

    document.querySelectorAll('.btn-tipo').forEach(function(botao) {
        botao.classList.remove('ativo');
    });

    btn.classList.add('ativo');
    calcular();
}

function formatar(v) {
    return v.toLocaleString('pt-BR', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    });
}

function atualizarTotalDenominacao(input) {
    const bloco = input.closest('.bloco-dinheiro');
    const totalLinha = bloco ? bloco.querySelector('.total-denominacao') : null;

    if (!totalLinha) {
        return;
    }

    const valor = parseFloat(input.dataset.valor || 0);
    const qtd = parseInt(input.value || 0, 10);
    const total = Math.round((valor * qtd) * 100) / 100;
    totalLinha.innerText = 'R$ ' + formatar(total);
}

function renderListaArquivos() {
    const lista = document.getElementById('listaArquivos');
    const input = document.getElementById('comprovante');

    if (!lista || !input) {
        return;
    }

    lista.innerHTML = '';

    if (input.files.length === 0) {
        return;
    }

    Array.from(input.files).forEach(function(arquivo) {
        const item = document.createElement('div');
        item.className = 'arquivo-item';
        const nome = document.createElement('span');
        nome.className = 'nome-arquivo';
        nome.textContent = arquivo.name;
        item.appendChild(nome);
        lista.appendChild(item);
    });
}

const inputComprovante = document.getElementById('comprovante');
if (inputComprovante) {
    inputComprovante.addEventListener('change', function() {
        renderListaArquivos();
        calcular();
    });
}

function calcular() {
    let totalEntrada = 0;
    let totalSaida = 0;
    let totalTrocoCaixa = 0;

    document.querySelectorAll('.entrada').forEach(function(input) {
        const valor = parseFloat(input.dataset.valor);
        const qtd = parseInt(input.value || 0, 10);
        totalEntrada += valor * qtd;
        atualizarTotalDenominacao(input);
    });

    document.querySelectorAll('.saida').forEach(function(input) {
        const valor = parseFloat(input.dataset.valor);
        const qtd = parseInt(input.value || 0, 10);
        totalSaida += valor * qtd;
        atualizarTotalDenominacao(input);
    });

    document.querySelectorAll('.troco-caixa').forEach(function(input) {
        const valor = parseFloat(input.dataset.valor);
        const qtd = parseInt(input.value || 0, 10);
        totalTrocoCaixa += valor * qtd;
        atualizarTotalDenominacao(input);
    });

    totalEntrada = Math.round(totalEntrada * 100) / 100;
    totalSaida = Math.round(totalSaida * 100) / 100;
    totalTrocoCaixa = Math.round(totalTrocoCaixa * 100) / 100;

    document.getElementById('totalEntrada').innerText = formatar(totalEntrada);
    document.getElementById('totalSaida').innerText = formatar(totalSaida);

    const totalTrocoCaixaElemento = document.getElementById('totalTrocoCaixa');
    const resumoTrocoCaixa = document.getElementById('resumoTrocoCaixa');
    if (totalTrocoCaixaElemento) {
        totalTrocoCaixaElemento.innerText = formatar(totalTrocoCaixa);
    }
    if (resumoTrocoCaixa) {
        resumoTrocoCaixa.innerText = 'R$ ' + formatar(totalTrocoCaixa);
    }

    const saldo = Math.round((totalEntrada - totalSaida) * 100) / 100;
    document.getElementById('saldoFinal').innerText = 'R$ ' + formatar(saldo);

    const tipo = document.getElementById('tipoMovimentacao').value;
    const historico = document.querySelector('textarea[name="observacao"]').value.trim();
    const inputArquivo = document.getElementById('comprovante');
    const totalArquivosNovos = inputArquivo ? inputArquivo.files.length : 0;
    const totalArquivosExistentes = <?= count($comprovantes) ?>;
    const totalArquivos = totalArquivosNovos + totalArquivosExistentes;
    const dispensaComprovante = <?= $dispensaComprovante ? 'true' : 'false' ?>;
    const modoEdicao = <?= $modoEdicao ? 'true' : 'false' ?>;

    let ok = true;
    let msg = '';

    if (!tipo) {
        ok = false;
        msg = 'Selecione o tipo de movimentação';
    } else if (!historico) {
        ok = false;
        msg = 'Informe o histórico';
    } else if (!modoEdicao && !dispensaComprovante && tipo === 'D' && totalArquivos === 0) {
        ok = false;
        msg = 'Anexe pelo menos um comprovante';
    } else if (tipo === 'D' && totalSaida <= totalEntrada) {
        ok = false;
        msg = 'Débito inválido';
    } else if (tipo === 'C' && totalEntrada <= totalSaida) {
        ok = false;
        msg = 'Crédito inválido';
    } else if (tipo === 'T' && saldo !== 0) {
        ok = false;
        msg = 'Troca inválida';
    }

    const btnSalvar = document.getElementById('btnSalvar');
    const saldoFinal = document.getElementById('saldoFinal');
    const msgSaldo = document.getElementById('msgSaldo');

    if (!ok) {
        btnSalvar.disabled = true;
        saldoFinal.style.color = 'red';
        msgSaldo.innerText = msg;
    } else {
        btnSalvar.disabled = false;
        saldoFinal.style.color = 'green';
        msgSaldo.innerText = '';
    }
}

document.querySelectorAll('.btn-plus').forEach(function(botao) {
    botao.onclick = function() {
        const input = botao.parentElement.querySelector('input');
        input.value = parseInt(input.value || 0, 10) + 1;
        calcular();
    };
});

document.querySelectorAll('.btn-minus').forEach(function(botao) {
    botao.onclick = function() {
        const input = botao.parentElement.querySelector('input');
        input.value = Math.max(0, parseInt(input.value || 0, 10) - 1);
        calcular();
    };
});

document.addEventListener('click', function(e) {
    if (e.target.classList.contains('btn-plus10')) {
        const bloco = e.target.closest('.bloco-dinheiro');
        const input = bloco.querySelector('input');
        input.value = parseInt(input.value || 0, 10) + 10;
        calcular();
    }
});

document.querySelectorAll('.qtd').forEach(function(input) {
    input.addEventListener('keydown', function(e) {
        e.preventDefault();
    });
});

document.querySelector('textarea[name="observacao"]').addEventListener('input', function() {
    delete this.dataset.automatico;
    calcular();
});

document.getElementById('formMovimentacao').addEventListener('submit', function(e) {
    const btnSalvar = document.getElementById('btnSalvar');

    if (btnSalvar.disabled) {
        e.preventDefault();
        return false;
    }

    const tipo = document.getElementById('tipoMovimentacao').value;
    const tipoTexto = {
        C: 'Crédito',
        D: 'Débito',
        T: 'Troca'
    }[tipo] || 'Movimentação';
    const valor = document.getElementById('saldoFinal').innerText;
    const trocoCaixa = document.getElementById('resumoTrocoCaixa');
    const detalheTroco = trocoCaixa ? '\nTroco para o caixa seguinte: ' + trocoCaixa.innerText : '';
    const rotuloValor = trocoCaixa ? 'Sangria para a Tesouraria: ' : 'Valor: ';
    const confirmado = confirm(
        'Confirma salvar esta movimentação?\n\n' +
        'Tipo: ' + tipoTexto + '\n' +
        rotuloValor + valor + detalheTroco
    );

    if (!confirmado) {
        e.preventDefault();
        return false;
    }

    btnSalvar.disabled = true;
    btnSalvar.innerText = 'Salvando...';
});

document.addEventListener('DOMContentLoaded', function() {
    const tipoInicial = document.getElementById('tipoMovimentacao').value;

    if (tipoInicial) {
        document.querySelectorAll('.btn-tipo').forEach(function(botao) {
            const onClick = botao.getAttribute('onclick') || '';
            if (onClick.indexOf("'" + tipoInicial + "'") !== -1) {
                botao.classList.add('ativo');
            }
        });
    }

    calcular();
});
</script>

<style>
.btn-voltar-fixo {
    position: fixed;
    bottom: 15px;
    left: 15px;
    z-index: 9999;
}

@media (max-width: 768px) {
    .btn-voltar-fixo {
        position: static;
        width: 100%;
        margin-top: 15px;
    }
}
</style>

<div class="btn-voltar-fixo">
    <button onclick="window.location.href='<?= htmlspecialchars($urlVoltar) ?>'" class="btn btn-secondary">
        ← Voltar
    </button>
</div>

<?php require '../../layout/footer.php'; ?>
