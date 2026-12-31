<?php
require '../../config/auth.php';
require '../../config/conexao.php';
require_once '../../config/quitacao_agenda.php';
require_once '../../config/quitacao_painel.php';
if (!quitacaoPainelMaster($pdo_master)) {
    renderizarAcessoNegadoModulo();
    exit;
}
$empresaId = (int)$_SESSION['empresa_id'];
$instalado = quitacaoAgendaInstalada($pdo_master);
$origemFiltro = is_string($_GET['origem'] ?? '') ? ($_GET['origem'] ?? '') : '';
$cmFiltro = is_string($_GET['cm'] ?? '') ? ($_GET['cm'] ?? '') : '';
$abrirAgenda = $empresaId===1 && $origemFiltro==='' && $cmFiltro==='' && quitacaoAgendaMaster($pdo_master);
$urlAgenda = 'quitacao_automatica.php?'.http_build_query(['origem'=>$origemFiltro,'cm'=>$cmFiltro]);
$token = hash_hmac('sha256', $empresaId.':'.$origemFiltro.':'.$cmFiltro,
    $_SESSION['quitacao_token'] ?? ($_SESSION['quitacao_token'] = bin2hex(random_bytes(32))));
$erro = null;
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!$abrirAgenda || !$instalado || !is_string($_POST['token'] ?? null) || !hash_equals($token,$_POST['token'])) {
        http_response_code(403);
        exit('Reabra a configuração.');
    }
    try {
        $versao = filter_var($_POST['versao'] ?? null,FILTER_VALIDATE_INT);
        if ($versao===false || !is_string($_POST['acao'] ?? null)) throw new DomainException('Solicitação inválida.');
        if ($_POST['acao']==='modo') {
            $modo=$_POST['modo'] ?? '';
            if (!is_string($modo) || ($modo!=='PREVIA' && ($_POST['confirmar'] ?? '')!=='S'))
                throw new DomainException('Confirme a autorização financeira.');
            quitacaoModoAlterar($pdo_master,$versao,$modo,
                (int)filter_var($_POST['lj'] ?? null,FILTER_VALIDATE_INT),
                (int)filter_var($_POST['cr'] ?? null,FILTER_VALIDATE_INT));
        } elseif ($_POST['acao']==='estornar') {
            if (!is_string($_POST['motivo'] ?? null) || ($_POST['confirmar'] ?? '')!=='S')
                throw new DomainException('Confirme o estorno individual.');
            quitacaoEstorno($pdo_master,$versao,'solicitar',(int)$_SESSION['usuario_id'],trim($_POST['motivo']),'',
                (int)filter_var($_POST['agenda'] ?? null,FILTER_VALIDATE_INT),
                (int)filter_var($_POST['lj'] ?? null,FILTER_VALIDATE_INT));
        } else {
            quitacaoAgendaAlterar($pdo_master,$_POST['acao'],$versao);
        }
        header('Location: '.$urlAgenda,true,303);
        exit;
    } catch (DomainException $e) {
        $erro = $e->getMessage();
    } catch (Throwable $e) {
        error_log('Agenda de recebíveis: '.$e->getCode());
        $erro = 'Não foi possível salvar. Confira o histórico.';
    }
}
$painel = quitacaoPainelDados($pdo_master,$empresaId,$instalado,$origemFiltro,$cmFiltro,$_GET);
$agenda = $instalado && $abrirAgenda ? $pdo_master->query('SELECT * FROM armazem_quitacao_agenda WHERE empresa_id=1')->fetch(PDO::FETCH_ASSOC) : null;
$ativa = ($agenda['ativa'] ?? '')==='S';
$lab = $agenda && quitacaoLab($pdo_master);
$agente = null;
if ($agenda && !$lab && $pdo_master->query("SELECT 1 FROM information_schema.tables
    WHERE table_schema=DATABASE() AND table_name='armazem_quitacao_agente'")->fetchColumn()) {
    $usuario=isset($agenda['modo'])?',usuario_lj':'';
    $agente=$pdo_master->query("SELECT ultimo_contato,versao,estado $usuario FROM armazem_quitacao_agente WHERE empresa_id=1")->fetch(PDO::FETCH_ASSOC);
}
$financeiro=$agenda && quitacaoModoFinanceiro($agenda);
$lj=(int)($agente['usuario_lj'] ?? 0);
$modo=$agenda['modo'] ?? 'PREVIA';
$restricaoCR = $modo==='INDIVIDUAL' ? 'q.CRCONTADOR='.(int)$agenda['cr_piloto'] : '1=1';
$confirmadas = ($lab || $financeiro) && $ativa ? $pdo_master->query("SELECT q.id,q.origem,q.CMCONTADOR,q.CRCONTADOR,q.data_prevista,q.conta_credito,q.bruto,
    IF(q.taxa_id IS NULL,0,q.taxa) AS despesa FROM armazem_quitacao_recebimentos q
    LEFT JOIN armazem_quitacao_taxas t ON t.id=q.taxa_id
    WHERE q.empresa_id=1 AND ($restricaoCR) AND q.estado='CONFIRMADA'
    AND (t.estado='CONFIRMADA' OR (q.taxa_id IS NULL AND (q.containterm IS NULL OR q.taxa=0)))
    ORDER BY q.data_prevista DESC,q.id DESC")->fetchAll(PDO::FETCH_ASSOC) : [];
$pendencias = $agenda ? quitacaoPendencias($pdo_master) : [];
$motivos = [
    'ESTORNO_DIVERGENTE'=>'Dados alterados antes do estorno',
    'ESTORNADA_SD'=>'Estorno confirmado pelo agente e pela incremental','POS_ESTORNO'=>'Título alterado após o estorno',
    'RESERVA_LJ'=>'Gravação concorrente no LJ','DUPLICIDADE_LJ'=>'Chave duplicada no LJ',
    'VALIDACAO_LJ'=>'Dados recusados pelo agente','ESTORNO_LJ'=>'Estorno identificado no LJ',
    'ESTORNO_PARCIAL'=>'Indício de estorno sem confirmação completa',
    'ALTERADA_ANTES_ENVIO'=>'Dados alterados antes do envio','COMPOSICAO'=>'Composição da taxa alterada',
    'VINCULO'=>'Vínculo alterado','RECEBIVEL'=>'Recebível alterado no SuperDunga',
    'CR001'=>'Título divergente','CR003'=>'Baixa divergente','BNC001'=>'Crédito divergente',
    'BNC001_TAXA'=>'Despesa de taxa divergente'
];
$historico = $agenda ? $pdo_master->query('SELECT * FROM armazem_quitacao_historico WHERE empresa_id=1 ORDER BY id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC) : [];
$h = static function ($v) { return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8'); };
$data = static function ($v) { return $v ? date('d/m/Y H:i:s',strtotime($v)) : 'Não registrada'; };
$atrasada = $ativa && $agenda['ultimo_inicio'] && $agenda['ultimo_inicio'] < quitacaoAgendaAgora()->modify('-15 minutes')->format('Y-m-d H:i:s');
require '../../layout/header.php';
?>
<div class="d-flex align-items-center justify-content-between gap-2 mb-3">
    <h1 class="h4 fw-bold mb-0">Quitação automática de recebíveis</h1>
    <a class="btn btn-outline-secondary btn-sm" href="contas_receber.php">Voltar</a>
</div>
<?php if ($erro): ?><div class="alert alert-danger" role="alert"><?= $h($erro) ?></div><?php endif; ?>
<?php require __DIR__.'/quitacao_resumo.php'; ?>
<?php if ($abrirAgenda): ?>
<?php if ($financeiro && !$lab): ?>
<div class="alert alert-warning">Baixas reais <?= $ativa?'autorizadas':'pausadas' ?> ·
<?= $modo==='INDIVIDUAL'?'Somente CR '.(int)$agenda['cr_piloto']:'Todos os títulos elegíveis' ?> · Usuário LJ <?= (int)$agenda['usuario_lj'] ?></div>
<?php else: ?>
<div class="alert alert-info"><?= $lab?'Homologação · Baixas e estornos na cópia do Firebird.':'Piloto em prévia · Sem geração de ordens ou baixas financeiras.' ?></div>
<?php endif; ?>
<?php if (!$agenda): ?>
<div class="alert alert-warning">Agendamento indisponível. Instalação pendente.</div>
<?php else: ?>
<section class="bg-white border rounded-2 p-3 mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <h2 class="h5 mb-1">Agenda da empresa · Todas as configurações</h2>
            <span class="text-muted">Empresa <?= $empresaId ?></span>
        </div>
        <form method="post" class="d-flex flex-wrap gap-3 align-items-center">
            <input type="hidden" name="token" value="<?= $h($token) ?>">
            <input type="hidden" name="versao" value="<?= (int)$agenda['versao'] ?>">
            <span class="badge text-bg-<?= $ativa?'success':'secondary' ?>"><?= $ativa?'Ativa':'Pausada' ?></span>
            <button type="submit" class="btn btn-<?= $ativa?'outline-danger':'primary' ?>" name="acao"
                value="<?= $ativa?'pausar':'ativar' ?>"><?= $ativa?'Pausar':'Ativar' ?> <?= $financeiro?'baixas reais':($lab?'preparação':'prévia') ?></button>
        </form>
    </div>
    <dl class="row g-2 border-top mt-3 pt-2 mb-0">
        <div class="col-md-4"><dt>Frequência</dt><dd>A cada 10 minutos · 24 horas por dia</dd></div>
        <div class="col-md-4"><dt>Data prevista até</dt><dd><?= quitacaoAgendaAgora()->format('d/m/Y') ?></dd></div>
        <div class="col-md-4"><dt>Último início (Brasília)</dt><dd><?= $data($agenda['ultimo_inicio']) ?></dd></div>
    </dl>
    <?php if (!$lab):
        $contato=$agente['ultimo_contato'] ?? null;
        $estado='Aguardando vínculo';
        if ($agente) $estado='Aguardando primeiro contato';
        if ($contato) {
            $estado=$agente['estado']==='PRONTO'?'Conectado':'Falha na conferência do Firebird';
            if ($contato < quitacaoAgendaAgora()->modify('-15 minutes')->format('Y-m-d H:i:s')) $estado='Contato atrasado';
        }
    ?>
    <div class="border-top pt-2 mt-2"><strong>Agente SRVARM:</strong> <?= $h($estado) ?>
        <?php if ($contato): ?> · v<?= $h($agente['versao']) ?> · Último contato (Brasília): <?= $data($contato) ?><?php endif; ?>
        · Usuário LJ: <?= $lj ?: 'não configurado' ?>
    </div>
    <?php if ($financeiro): ?>
    <form method="post" class="mt-3">
        <input type="hidden" name="token" value="<?= $h($token) ?>">
        <input type="hidden" name="versao" value="<?= (int)$agenda['versao'] ?>">
        <input type="hidden" name="modo" value="PREVIA">
        <button name="acao" value="modo" class="btn btn-outline-secondary">Voltar à prévia</button>
    </form>
    <?php endif; ?>
    <?php if (isset($agenda['modo']) && $ativa && $modo!=='REAL' && quitacaoAgenteDisponivel($pdo_master,$lj)): ?>
    <details class="mt-3"><summary>Autorização de baixas reais</summary>
        <?php foreach ($modo==='INDIVIDUAL' ? ['REAL'] : ['INDIVIDUAL','REAL'] as $destino):
            if ($destino==='REAL' && empty($agenda['cr_piloto'])) continue; ?>
        <form method="post" class="d-flex flex-wrap gap-3 align-items-center mt-3">
            <input type="hidden" name="token" value="<?= $h($token) ?>">
            <input type="hidden" name="versao" value="<?= (int)$agenda['versao'] ?>">
            <input type="hidden" name="lj" value="<?= $lj ?>">
            <input type="hidden" name="modo" value="<?= $destino ?>">
            <?php if ($destino==='INDIVIDUAL'): ?>
            <label>CRCONTADOR <input class="form-control" type="number" min="1" name="cr" required></label>
            <?php else: ?>
            <input type="hidden" name="cr" value="<?= (int)$agenda['cr_piloto'] ?>">
            <?php endif; ?>
            <label><input type="checkbox" name="confirmar" required value="S"> Autorizo baixas e taxas reais
                <?= $destino==='REAL'?'de todos os elegíveis de todas as origens e CMs configurados, inclusive antigos':'somente do CR informado' ?> no LJ</label>
            <button name="acao" value="modo" class="btn btn-danger"><?= $destino==='REAL'?'Liberar automação':'Autorizar um título' ?></button>
        </form>
        <?php endforeach; ?>
    </details>
    <?php endif; ?>
    <?php endif; ?>
    <?php if ($ativa && !$agenda['ultimo_inicio']): ?><div class="text-muted">Aguardando a primeira execução do agendador.</div><?php endif; ?>
    <?php if ($atrasada): ?><div class="text-danger">Nenhuma execução iniciada nos últimos 15 minutos.</div><?php endif; ?>
</section>
<?php if ($confirmadas): ?>
<details class="mb-4">
<summary>Baixas disponíveis para estorno (<?= count($confirmadas) ?>)</summary>
<div class="table-responsive"><table class="table align-middle bg-white">
<thead><tr><th>Origem / CM</th><th>CR</th><th>Data</th><th>Conta</th><th>Crédito</th><th>Taxa a retirar</th><th>Estorno individual</th></tr></thead>
<tbody>
<?php foreach ($confirmadas as $b): ?>
<tr><td><?= $h($b['origem']) ?> / <?= (int)$b['CMCONTADOR'] ?></td><td><?= (int)$b['CRCONTADOR'] ?></td><td><?= date('d/m/Y',strtotime($b['data_prevista'])) ?></td>
<td><?= (int)$b['conta_credito'] ?></td><td>R$ <?= number_format((float)$b['bruto'],2,',','.') ?></td>
<td>R$ <?= number_format((float)$b['despesa'],2,',','.') ?></td>
<td><form method="post" class="d-flex flex-wrap gap-2 align-items-center">
<input type="hidden" name="token" value="<?= $h($token) ?>">
<input type="hidden" name="versao" value="<?= (int)$b['id'] ?>">
<input type="hidden" name="agenda" value="<?= (int)$agenda['versao'] ?>">
<input type="hidden" name="lj" value="<?= (int)($agenda['usuario_lj'] ?? 0) ?>">
<input name="motivo" aria-label="Motivo do estorno" placeholder="Motivo do estorno" class="form-control form-control-sm w-auto" required maxlength="100">
<label><input type="checkbox" name="confirmar" value="S" required> Confirmo o CR <?= (int)$b['CRCONTADOR'] ?></label>
<button type="submit" class="btn btn-outline-danger btn-sm" name="acao" value="estornar">Solicitar estorno</button>
</form></td></tr>
<?php endforeach; ?>
</tbody></table></div></details>
<?php endif; ?>
<?php if ($pendencias): ?>
<h2 class="h5">Conferência de baixas e taxas (<?= count($pendencias) ?>)</h2>
<div class="table-responsive">
<table class="table table-hover align-middle bg-white">
<thead><tr><th>CR</th><th>Recebível</th><th>Bruto</th><th>Baixa</th><th>Taxa</th><th>Motivo</th></tr></thead>
<tbody>
<?php foreach ($pendencias as $p):
    $motivo=['ESTORNO_PEDIDO'=>'Pedido registrado','ESTORNO_ENVIANDO'=>'Aguardando agente','ESTORNO_RETORNO'=>'Aguardando incremental'][$p['estado']]
        ?? json_decode((string)$p['detalhe'],true)['motivo'] ?? '';
?>
<tr><td><?= (int)$p['CRCONTADOR'] ?></td><td><?= (int)$p['recebimento_id'] ?></td>
<td>R$ <?= number_format((float)$p['bruto'],2,',','.') ?></td><td><?= $h($p['estado']) ?></td>
<td><?= $p['taxa_id'] ? '#'.(int)$p['taxa_id'].' '.$h($p['taxa_estado']) : '-' ?></td>
<td><?= $h($motivos[$motivo] ?? ($motivo ?: 'Aguardando retorno da incremental')) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
<h2 class="h5">Últimos eventos da agenda</h2>
<div class="table-responsive">
<table class="table table-hover align-middle bg-white">
<thead><tr><th>Início (Brasília)</th><th>Evento</th><th>Responsável</th><th>Fim</th><th class="text-end">Preparadas</th><th class="text-end">Elegíveis</th>
<?php if (!$lab): ?><th class="text-end">Bruto</th><th class="text-end">Taxas</th><th class="text-end">Líquido</th><?php endif; ?></tr></thead>
<tbody>
<?php foreach ($historico as $linha): ?>
<tr><td><?= $data($linha['inicio']) ?></td><td><?= $h($linha['evento']) ?>
<?php if (!empty($linha['cr_piloto'])): ?> · CR <?= (int)$linha['cr_piloto'] ?> · LJ <?= (int)$linha['usuario_lj'] ?><?php endif; ?></td>
<td><?= $linha['usuario_id'] ? 'Master #'.(int)$linha['usuario_id'] : 'Agendador' ?></td>
<td><?= $linha['fim'] ? $data($linha['fim']) : '-' ?></td>
<td class="text-end"><?= $h($linha['preparadas'] ?? '-') ?></td><td class="text-end"><?= $h($linha['elegiveis'] ?? '-') ?></td>
<?php if (!$lab): foreach (['bruto','taxas','liquido'] as $campo): ?>
<td class="text-end text-nowrap"><?= isset($linha[$campo])?'R$ '.number_format((float)$linha[$campo],2,',','.'):'-' ?></td>
<?php endforeach; endif; ?></tr>
<?php endforeach; ?>
<?php if (!$historico): ?><tr><td colspan="<?= $lab?6:9 ?>" class="text-center text-muted py-4">Nenhum evento registrado.</td></tr><?php endif; ?>
</tbody></table></div>
<?php endif; ?>
<?php endif; ?>
<?php require '../../layout/footer.php'; ?>
