<?php
// Canal de homologação do principal. Nenhum comando ou DSN é recebido do agente.
ini_set('display_errors', '0');
header('Content-Type: application/json');
header('Cache-Control: no-store');

function quitacaoResposta(int $codigo, array $dados = []): void
{
    http_response_code($codigo);
    echo json_encode($codigo === 200 ? $dados : ['erro' => 'Solicitação recusada']);
    exit;
}

if (getenv('SD_QUIT_AMBIENTE') !== 'homologacao') quitacaoResposta(404);
if (($_SERVER['HTTPS'] ?? '') !== 'on') quitacaoResposta(403);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') quitacaoResposta(405);
$chave = getenv('SD_QUIT_E1_PUBLIC');
if (!$chave || !function_exists('openssl_verify')) quitacaoResposta(503);
$raw = file_get_contents('php://input', false, null, 0, 1025);
$assinatura = base64_decode($_SERVER['HTTP_X_SD_QUITACAO'] ?? '', true);
if (!$assinatura || !$raw || strlen($raw)>1024 ||
    openssl_verify($raw, $assinatura, $chave, OPENSSL_ALGO_SHA256) !== 1) quitacaoResposta(403);
$r = json_decode($raw, true);
if (($r['canal'] ?? '') !== 'quitacao-srvarm-homologacao-v1' || ($r['empresa'] ?? null) !== 1
    || !is_int($r['ts'] ?? null) || abs(time()-$r['ts'])>90
    || !is_string($r['nonce'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D',$r['nonce'])
    || !in_array($r['acao'] ?? '', ['listar','retirar','conflito','gravado'], true)) quitacaoResposta(400);
if ($r['acao']==='gravado' && ($r['tipo'] ?? '')!=='estorno') quitacaoResposta(400);
if ($r['acao']==='conflito' && !in_array($r['motivo'] ?? '',['VALIDACAO_LJ','RESERVA_LJ','DUPLICIDADE_LJ'],true)) quitacaoResposta(400);
if ($r['acao']!=='listar' && (!is_int($r['id'] ?? null) || $r['id']<=0
    || !in_array($r['tipo'] ?? '', ['baixa','taxa','estorno'], true))) quitacaoResposta(400);

try {
    require __DIR__.'/../../config/conexao.php';
    if (!preg_match('/^teste_quitacao_[a-f0-9]{12}$/D', (string)$pdo_master->query('SELECT DATABASE()')->fetchColumn())) {
        quitacaoResposta(403);
    }
    require_once __DIR__.'/../../config/quitacao_agenda.php';
    if (!quitacaoAgendaInstalada($pdo_master) ||
        !moduloEmpresaPermitido($pdo_master,1,'financeiro_quitacao_automatica')) quitacaoResposta(403);
    $pdo_master->prepare('DELETE FROM armazem_quitacao_requisicoes WHERE expira < ? LIMIT 100')
        ->execute([time()]);
    $registrar = $pdo_master->prepare('INSERT IGNORE INTO armazem_quitacao_requisicoes (nonce,expira) VALUES (?,?)');
    $registrar->execute([$r['nonce'],$r['ts']+90]);
    if ($registrar->rowCount() !== 1) quitacaoResposta(409);

    $resp = ['nonce'=>$r['nonce'], 'canal'=>$r['canal']];
    if ($r['acao']==='listar') {
        $resp['pendentes'] = [];
        if ($pdo_master->query("SELECT 1 FROM armazem_quitacao_agenda WHERE empresa_id=1 AND ativa='S'")->fetchColumn()) {
            foreach (['estorno'=>'armazem_quitacao_recebimentos','baixa'=>'armazem_quitacao_recebimentos','taxa'=>'armazem_quitacao_taxas'] as $tipo=>$tabela) {
                $q = $pdo_master->prepare("SELECT id FROM $tabela WHERE empresa_id=1 AND CMCONTADOR=14
                    AND origem='CIELO_API_OUTROS' AND estado=? AND data_prevista<=?
                    ORDER BY data_prevista,id LIMIT 100");
                $q->execute([$tipo==='estorno'?'ESTORNO_PEDIDO':'PREPARADA',quitacaoHoje()]);
                foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
                    $resp['pendentes'][] = ['tipo'=>$tipo,'id'=>(int)$id];
                }
            }
        }
    } elseif ($r['tipo']==='estorno') {
        if ($r['acao']==='gravado' && !is_string($r['recibo'] ?? null)) quitacaoResposta(400);
        $item=quitacaoEstorno($pdo_master,$r['id'],$r['acao'],0,$r['acao']==='conflito'?$r['motivo']:'',
            $r['acao']==='gravado'?$r['recibo']:'');
        if ($r['acao']==='gravado') $resp['recibo']=$r['recibo'];
        if ($r['acao']==='retirar') $resp['item']=$item;
    } elseif ($r['acao']==='conflito') {
        quitacaoConflito($pdo_master,$r['tipo'],$r['id'],$r['motivo']);
    } else {
        // A transação existente revalida agenda e dados e reserva apenas este ID.
        $resp['item'] = quitacaoRetirar($pdo_master,$r['tipo'],$r['id']);
    }
    quitacaoResposta(200,$resp);
} catch (DomainException $e) {
    quitacaoResposta(409);
} catch (Throwable $e) {
    quitacaoResposta(503);
}
