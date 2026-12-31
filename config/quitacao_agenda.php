<?php
require_once __DIR__.'/modulos.php';
require_once __DIR__.'/quitacao_recebiveis.php';
require_once __DIR__.'/quitacao_confirmar.php';

function quitacaoAgendaAgora(): DateTimeImmutable
{
    // O PHP 7.2 do painel ainda aplica o antigo horário de verão de Brasília.
    return new DateTimeImmutable('now', new DateTimeZone('-03:00'));
}

function quitacaoAgendaInstalada(PDO $pdo): bool
{
    return (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
        AND table_name IN ('armazem_quitacao_agenda','armazem_quitacao_historico',
        'armazem_quitacao_recebimentos','armazem_quitacao_taxas','armazem_quitacao_eventos')")->fetchColumn()===5
        && (int)$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE()
            AND table_name='armazem_quitacao_historico' AND column_name IN ('elegiveis','bruto','taxas','liquido')")->fetchColumn()===4;
}

function quitacaoPainelMaster(PDO $pdo): bool
{
    $empresa = (int)($_SESSION['empresa_id'] ?? 0);
    return ($_SESSION['nivel'] ?? '')==='MASTER' && (int)($_SESSION['usuario_id'] ?? 0)>0
        && $empresa > 0 && moduloPermitido($pdo,$empresa,'financeiro_quitacao_automatica');
}

function quitacaoAgendaMaster(PDO $pdo): bool
{
    return (int)($_SESSION['empresa_id'] ?? 0)===1 && quitacaoPainelMaster($pdo);
}

function quitacaoAgenteDisponivel(PDO $pdo, int $lj): bool
{
    if ($lj<=0) return false;
    $q=$pdo->prepare("SELECT 1 FROM armazem_quitacao_agente WHERE empresa_id=1
        AND estado='PRONTO' AND versao='1.1.0' AND usuario_lj=? AND ultimo_contato BETWEEN ? AND ?");
    $agora=quitacaoAgendaAgora();
    $q->execute([$lj,$agora->modify('-15 minutes')->format('Y-m-d H:i:s'),$agora->format('Y-m-d H:i:s')]);
    return (bool)$q->fetchColumn();
}

function quitacaoModoAlterar(PDO $pdo, int $versao, string $modo, int $lj, int $cr): void
{
    if (!quitacaoAgendaMaster($pdo) || !in_array($modo,['INDIVIDUAL','REAL','PREVIA'],true))
        throw new DomainException('Modo não autorizado.');
    if ((int)$pdo->query("SELECT GET_LOCK('sd_quitacao_e1_cm14',0)")->fetchColumn()!==1)
        throw new DomainException('Ciclo em andamento. Aguarde o término ou pause a agenda.');
    try {
        $pdo->beginTransaction();
        $a=$pdo->query('SELECT * FROM armazem_quitacao_agenda WHERE empresa_id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
        if (!isset($a['modo']) || (int)$a['versao']!==$versao || $a['modo']===$modo)
            throw new DomainException('Atualize a página antes de alterar o modo.');
        if ($modo==='PREVIA') {
            $lj=(int)$a['usuario_lj'];
            $cr=(int)$a['cr_piloto'];
        } else {
            if ($a['ativa']!=='S' || !quitacaoAgenteDisponivel($pdo,$lj) || $cr<=0)
                throw new DomainException('Verifique a agenda, o agente, o usuário LJ e o CR.');
            if ($modo==='INDIVIDUAL') {
                $fila=$pdo->query("SELECT CRCONTADOR FROM armazem_quitacao_recebimentos WHERE empresa_id=1 LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
                $retomar=count($fila)===1 && (int)$fila[0]===$cr && (int)$a['cr_piloto']===$cr && (int)$a['usuario_lj']===$lj;
                if ($a['modo']!=='PREVIA' || ($fila && !$retomar))
                    throw new DomainException('Já existe uma operação. Confira a fila antes de prosseguir.');
                if (!$retomar && !in_array($cr,array_map('intval',array_column(quitacaoCandidatos($pdo),'CRCONTADOR')),true))
                    throw new DomainException('CR não elegível.');
            } else {
                $q=$pdo->prepare("SELECT 1 FROM armazem_quitacao_recebimentos q
                    LEFT JOIN armazem_quitacao_taxas t ON t.id=q.taxa_id
                    WHERE q.empresa_id=1 AND q.CMCONTADOR=14 AND q.origem='CIELO_API_OUTROS'
                    AND q.CRCONTADOR=? AND q.estado='CONFIRMADA' AND q.movcontador>0 AND q.qtcrcontador>0
                    AND (q.containterm IS NULL OR q.taxa=0 OR t.estado='CONFIRMADA')");
                $q->execute([$cr]);
                if ($cr!==(int)$a['cr_piloto'] || $lj!==(int)$a['usuario_lj'] || !$q->fetchColumn())
                    throw new DomainException('Aguarde a confirmação do primeiro CR e de sua taxa pela incremental.');
            }
        }
        $pdo->prepare('UPDATE armazem_quitacao_agenda SET modo=?,usuario_lj=?,cr_piloto=?,versao=versao+1 WHERE empresa_id=1')
            ->execute([$modo,$lj,$cr]);
        $pdo->prepare('INSERT INTO armazem_quitacao_historico (empresa_id,usuario_id,inicio,evento,usuario_lj,cr_piloto) VALUES (1,?,?,?,?,?)')
            ->execute([$_SESSION['usuario_id'],quitacaoAgendaAgora()->format('Y-m-d H:i:s'),'MODO '.$modo,$lj,$cr]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('sd_quitacao_e1_cm14')")->fetchColumn();
    }
}

function quitacaoAgendaAlterar(PDO $pdo, string $acao, int $versao): void
{
    if (!quitacaoAgendaMaster($pdo) || !in_array($acao,['ativar','pausar'],true)) {
        throw new DomainException('Ação não autorizada.');
    }
    $ativa = $acao==='ativar' ? 'S' : 'N';
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("UPDATE armazem_quitacao_agenda SET ativa=?,versao=versao+1
            WHERE empresa_id=1 AND versao=? AND ativa<>?");
        $stmt->execute([$ativa,$versao,$ativa]);
        if ($stmt->rowCount()!==1) throw new DomainException('Configuração alterada. Confira a situação atual.');
        $pdo->prepare("INSERT INTO armazem_quitacao_historico (empresa_id,usuario_id,inicio,evento)
            VALUES (1,?,?,?)")->execute([$_SESSION['usuario_id'],quitacaoAgendaAgora()->format('Y-m-d H:i:s'),
            $ativa==='S' ? 'ATIVADA' : 'PAUSADA']);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function quitacaoPrevia(PDO $pdo): array
{
    if ($pdo->inTransaction()) throw new LogicException('Prévia exige conexão livre.');
    $pdo->exec('SET TRANSACTION READ ONLY');
    $pdo->beginTransaction();
    try {
        $semFila=!(int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name='armazem_quitacao_recebimentos'")->fetchColumn();
        $linhas=quitacaoCandidatos($pdo,0,false,0,$semFila);
        $bruto=$taxas=$liquido=0;
        $datas=[];
        foreach ($linhas as $r) {
            $bruto+=(int)round($r['bruto']*100);
            $taxas+=(int)round($r['taxa']*100);
            $liquido+=(int)round($r['liquido']*100);
            $datas[$r['data_prevista']]=true;
        }
        if ($bruto-$taxas!==$liquido) throw new RuntimeException('Divergência na prévia.');
        return ['elegiveis'=>count($linhas),'bruto'=>number_format($bruto/100,2,'.',''),
            'taxas'=>number_format($taxas/100,2,'.',''),'liquido'=>number_format($liquido/100,2,'.',''),
            'datas'=>count($datas),'fila_instalada'=>!$semFila];
    } finally {
        $pdo->rollBack();
    }
}

function quitacaoJanela(DateTimeImmutable $agora): string
{
    return $agora->format('Y-m-d H:').substr($agora->format('i'),0,1).'0:00';
}

function quitacaoAgendaExecutar(PDO $pdo): string
{
    if (!moduloEmpresaPermitido($pdo,1,'financeiro_quitacao_automatica')) return 'Módulo indisponível';
    if ((int)$pdo->query("SELECT GET_LOCK('sd_quitacao_e1_cm14',0)")->fetchColumn()!==1) return 'Em andamento';
    $id = null;
    $total = 0;
    try {
        $pdo->beginTransaction();
        $agenda = $pdo->query("SELECT * FROM armazem_quitacao_agenda WHERE empresa_id=1 FOR UPDATE")->fetch(PDO::FETCH_ASSOC);
        if (!$agenda || $agenda['ativa']!=='S') {
            $pdo->rollBack();
            return 'Inativa';
        }
        $agora = quitacaoAgendaAgora();
        $inicio = $agora->format('Y-m-d H:i:s');
        $janela = quitacaoJanela($agora);
        if ($agenda['ultimo_inicio']!==null && $agenda['ultimo_inicio'] >= $janela) {
            $pdo->rollBack();
            return 'Janela já processada';
        }
        // O lock foi adquirido: uma execução anterior sem fim perdeu a conexão.
        $pdo->exec("UPDATE armazem_quitacao_historico SET evento='INTERROMPIDA'
            WHERE empresa_id=1 AND evento='EM EXECUÇÃO'");
        $pdo->prepare('UPDATE armazem_quitacao_agenda SET ultimo_inicio=? WHERE empresa_id=1')->execute([$inicio]);
        $pdo->prepare("INSERT INTO armazem_quitacao_historico (empresa_id,inicio,evento)
            VALUES (1,?,'EM EXECUÇÃO')")->execute([$inicio]);
        $id = (int)$pdo->lastInsertId();
        $pdo->commit();

        $lab=quitacaoLab($pdo);
        if (!$lab && !quitacaoModoFinanceiro($agenda)) {
            $p=quitacaoPrevia($pdo);
            $pdo->prepare("UPDATE armazem_quitacao_historico SET evento='PRÉVIA',fim=?,preparadas=0,
                elegiveis=?,bruto=?,taxas=?,liquido=? WHERE empresa_id=1 AND id=?")
                ->execute([quitacaoAgendaAgora()->format('Y-m-d H:i:s'),$p['elegiveis'],$p['bruto'],$p['taxas'],$p['liquido'],$id]);
            return 'PRÉVIA: '.$p['elegiveis'];
        }
        $estado = 'CONCLUÍDA';
        if (!$lab && !quitacaoAgenteDisponivel($pdo,(int)$agenda['usuario_lj']))
            throw new DomainException('Agente indisponível.');
        quitacaoConferirIncremental($pdo);
        $ativa = $pdo->prepare("SELECT 1 FROM armazem_quitacao_agenda WHERE empresa_id=1 AND ativa='S' AND versao=?");
        foreach (quitacaoCandidatos($pdo) as $r) {
            if (!$lab && $agenda['modo']==='INDIVIDUAL' && (int)$r['CRCONTADOR']!==(int)$agenda['cr_piloto']) continue;
            $ativa->execute([$agenda['versao']]);
            if (!$ativa->fetchColumn()) {
                $estado = 'INTERROMPIDA';
                break;
            }
            if (quitacaoPreparar($pdo,(int)$r['recebimento_id'],(int)$agenda['versao'])!==null) $total++;
        }
        $pdo->prepare('UPDATE armazem_quitacao_historico SET evento=?,fim=?,preparadas=? WHERE id=?')
            ->execute([$estado,quitacaoAgendaAgora()->format('Y-m-d H:i:s'),$total,$id]);
        return $estado.': '.$total;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($id) {
            $pdo->prepare("UPDATE armazem_quitacao_historico SET evento='FALHA',fim=?,preparadas=? WHERE id=?")
                ->execute([quitacaoAgendaAgora()->format('Y-m-d H:i:s'),$total,$id]);
        }
        throw $e;
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('sd_quitacao_e1_cm14')")->fetchColumn();
    }
}
