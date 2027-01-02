<?php
// Produção e laboratório não compartilham chaves nem ações financeiras.
ini_set('display_errors', '0');
header('Content-Type: application/json');
header('Cache-Control: no-store');

function quitacaoResposta(int $codigo, array $dados = []): void
{
    http_response_code($codigo);
    echo json_encode($codigo === 200 ? $dados : ['erro' => 'Solicitação recusada']);
    exit;
}

$lab = getenv('SD_QUIT_AMBIENTE') === 'homologacao';
if (($_SERVER['HTTPS'] ?? '') !== 'on') quitacaoResposta(403);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') quitacaoResposta(405);
$raw = file_get_contents('php://input', false, null, 0, 1025);
$assinatura = base64_decode($_SERVER['HTTP_X_SD_QUITACAO'] ?? '', true);
if (!$assinatura || !$raw || strlen($raw)>1024) quitacaoResposta(403);
if ($lab) {
    $chave=getenv('SD_QUIT_E1_PUBLIC');
    if (!$chave || !function_exists('openssl_verify')) quitacaoResposta(503);
    if (openssl_verify($raw,$assinatura,$chave,OPENSSL_ALGO_SHA256)!==1) quitacaoResposta(403);
}
$r = json_decode($raw, true);
$canal = $lab ? 'quitacao-srvarm-homologacao-v1' : 'quitacao-srvarm-e1-v1';
if (($r['canal'] ?? '') !== $canal || ($r['empresa'] ?? null) !== 1
    || !is_int($r['ts'] ?? null) || abs(time()-$r['ts'])>90
    || !is_string($r['nonce'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D',$r['nonce'])
    || !in_array($r['acao'] ?? '', $lab ? ['listar','retirar','conflito','gravado'] : ['status','listar','retirar','conflito','gravado','transferencias'], true)) quitacaoResposta(400);
$status=$r['acao']==='status';
$legado=($r['versao'] ?? '')==='1.0.0';
$lj=$r['usuario_lj'] ?? 0;
$versao=$r['agenda'] ?? 0;
$generico=($r['versao'] ?? '')==='1.2.0' && ($r['escopo'] ?? '')==='CONFIGURADAS';
$anterior=$status && ($legado ? count($r)===9 : ($r['versao'] ?? '')==='1.1.0')
    && ($r['cm'] ?? null)===14 && ($r['origem'] ?? '')==='CIELO_API_OUTROS';
if (!$lab && ((!$generico && !$anterior)
    || !is_int($lj) || $lj<0 || $lj>2147483647 || !is_int($versao)
    || ($status ? !in_array($r['estado'] ?? '', ['PRONTO','FALHA_BANCO'], true)
                : ($lj===0 || $versao<=0)))) quitacaoResposta(400);
if ($r['acao']==='gravado' && ($r['tipo'] ?? '')!=='estorno') quitacaoResposta(400);
if ($r['acao']==='conflito' && !in_array($r['motivo'] ?? '',['VALIDACAO_LJ','RESERVA_LJ','DUPLICIDADE_LJ'],true)) quitacaoResposta(400);
if (!$status && !in_array($r['acao'],['listar','transferencias'],true) && (!is_int($r['id'] ?? null) || $r['id']<=0
    || !in_array($r['tipo'] ?? '', ['baixa','taxa','estorno'], true))) quitacaoResposta(400);

try {
    require __DIR__.'/../../config/conexao.php';
    $banco=(string)$pdo_master->query('SELECT DATABASE()')->fetchColumn();
    if ($lab ? !preg_match('/^teste_quitacao_[a-f0-9]{12}$/D',$banco) : $banco!=='etelema_superdunga') {
        quitacaoResposta(403);
    }
    if (!$lab) {
        $chave=$pdo_master->query('SELECT publica_pem FROM armazem_quitacao_agente WHERE empresa_id=1')->fetchColumn();
        if (!$chave || !function_exists('openssl_verify')) quitacaoResposta(503);
        if (openssl_verify($raw,$assinatura,$chave,OPENSSL_ALGO_SHA256)!==1) quitacaoResposta(403);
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
    if (!$lab) {
        $a=$pdo_master->query('SELECT * FROM armazem_quitacao_agenda WHERE empresa_id=1')->fetch(PDO::FETCH_ASSOC);
        if (!$a) quitacaoResposta(503);
        $liberado=$generico && $a['ativa']==='S' && quitacaoModoFinanceiro($a) && (int)$a['usuario_lj']===$lj;
        if ($status) {
            $campos=[quitacaoAgendaAgora()->format('Y-m-d H:i:s'),$r['versao'],$r['estado']];
            $extra='';
            if (isset($a['modo'])) {
                $extra=',usuario_lj=?';
                $campos[]=$legado ? null : $lj;
            }
            $pdo_master->prepare("UPDATE armazem_quitacao_agente SET ultimo_contato=?,versao=?,estado=? $extra WHERE empresa_id=1")
                ->execute($campos);
            $modo=$a['ativa']==='S'?'PREVIA':'PAUSADA';
            if ($liberado && $r['estado']==='PRONTO') $modo=$a['modo'];
            if ($modo==='REAL' && (int)getenv('SD_TRANSFERENCIAS_E1_OPERADOR')>0) $resp['transferencias']=true;
            quitacaoResposta(200,$resp+['modo'=>$modo,'agenda'=>(int)$a['versao'],'pendentes'=>[]]);
        }
        if (!$liberado || (int)$a['versao']!==$versao || !quitacaoAgenteDisponivel($pdo_master,$lj)) quitacaoResposta(409);
    }
    if ($r['acao']==='transferencias') {
        try {
            require_once __DIR__.'/../../config/transferencias_recebiveis.php';
            $resp['ordens']=trCiclo($pdo_master,$versao,$lj,(int)getenv('SD_TRANSFERENCIAS_E1_OPERADOR'));
            error_log('SDX E1 ordens='.count($resp['ordens']));
        } catch (Throwable $falha) {
            error_log(sprintf('SDX E1 falha=%s codigo=%s driver=%d arquivo=%s linha=%d',
                get_class($falha),$falha->getCode(),(int)($falha->errorInfo[1] ?? 0),
                basename($falha->getFile()),$falha->getLine()));
            throw $falha;
        }
    } elseif ($r['acao']==='listar') {
        $resp['pendentes'] = [];
        if ($pdo_master->query("SELECT 1 FROM armazem_quitacao_agenda WHERE empresa_id=1 AND ativa='S'")->fetchColumn()) {
            $filas=[];
            foreach (['estorno'=>'armazem_quitacao_recebimentos','baixa'=>'armazem_quitacao_recebimentos','taxa'=>'armazem_quitacao_taxas'] as $tipo=>$tabela) {
                $filtro='';
                $params=[$tipo==='estorno'?'ESTORNO_PEDIDO':'PREPARADA',quitacaoHoje()];
                if (!$lab && $a['modo']==='INDIVIDUAL') {
                    $filtro=$tipo==='taxa' ? 'AND EXISTS (SELECT 1 FROM armazem_quitacao_recebimentos p
                        WHERE p.empresa_id=1 AND p.taxa_id=q.id AND p.CRCONTADOR=?)' : 'AND q.CRCONTADOR=?';
                    $params[]=$a['cr_piloto'];
                }
                $q = $pdo_master->prepare("SELECT q.id FROM $tabela q WHERE q.empresa_id=1
                    AND q.estado=? AND q.data_prevista<=? $filtro ORDER BY q.data_prevista,q.id LIMIT 100");
                $q->execute($params);
                $filas[$tipo]=$q->fetchAll(PDO::FETCH_COLUMN);
            }
            foreach ($filas['estorno'] as $id) {
                $resp['pendentes'][]=['tipo'=>'estorno','id'=>(int)$id];
            }
            // O agente pode encerrar a rodada em 90 s. Alternar sem mudar a ordem dentro de cada fila.
            $total=max(count($filas['taxa']),count($filas['baixa']));
            for ($i=0; $i<$total; $i++) {
                foreach (['taxa','baixa'] as $tipo) {
                    if (isset($filas[$tipo][$i])) {
                        $resp['pendentes'][]=['tipo'=>$tipo,'id'=>(int)$filas[$tipo][$i]];
                    }
                }
            }
        }
    } elseif ($r['tipo']==='estorno') {
        if ($r['acao']==='gravado' && !is_string($r['recibo'] ?? null)) quitacaoResposta(400);
        $item=quitacaoEstorno($pdo_master,$r['id'],$r['acao'],0,$r['acao']==='conflito'?$r['motivo']:'',
            $r['acao']==='gravado'?$r['recibo']:'',$versao,$lj);
        if ($r['acao']==='gravado') $resp['recibo']=$r['recibo'];
        if ($r['acao']==='retirar') $resp['item']=$item;
    } elseif ($r['acao']==='conflito') {
        quitacaoConflito($pdo_master,$r['tipo'],$r['id'],$r['motivo']);
    } else {
        // A transação existente revalida agenda e dados e reserva apenas este ID.
        $resp['item'] = quitacaoRetirar($pdo_master,$r['tipo'],$r['id'],$versao,$lj);
    }
    quitacaoResposta(200,$resp);
} catch (DomainException $e) {
    quitacaoResposta(409);
} catch (Throwable $e) {
    quitacaoResposta(503);
}
