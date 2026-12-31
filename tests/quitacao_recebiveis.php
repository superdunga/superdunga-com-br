<?php
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../config/quitacao_agenda.php';
require __DIR__.'/../config/quitacao_painel.php';

function validarQuitacao($ok, $nome) {
    if (!$ok) throw new RuntimeException($nome);
    echo "OK: $nome\n";
}

$diaTeste = new DateTimeImmutable('2026-12-31 00:00:00',new DateTimeZone('America/Sao_Paulo'));
$janelas=[];
for ($m=0;$m<1440;$m++) {
    $janelas[]=quitacaoJanela($diaTeste->modify("+$m minutes"));
}
validarQuitacao(count(array_unique($janelas))===144 && array_unique(array_values(array_count_values($janelas)))===[10]
    && $janelas[1439]==='2026-12-31 23:50:00' && quitacaoJanela($diaTeste->modify('+1 day'))==='2027-01-01 00:00:00',
    '144 janelas diárias de 10 minutos inclusive virada do ano');
$p = new PDO('mysql:host=127.0.0.1;port=33791;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db = 'teste_quitacao_'.bin2hex(random_bytes(6));
$p->exec("CREATE DATABASE $db CHARACTER SET utf8mb4");
try {
    $p->exec("USE $db");
    $p->exec('CREATE TABLE empresas (id INT PRIMARY KEY)');
    garantirTabelasModulos($p);
    validarQuitacao(!quitacaoAgendaInstalada($p),'instalação pendente detectada');
    $sql = file_get_contents(__DIR__.'/../scripts/quitacao_recebiveis.sql');
    $p->exec($sql);
    $p->exec($sql);
    $p->exec("CREATE TABLE armazem_conciliacao_recebimentos (id INT PRIMARY KEY, empresa_id INT,
        origem VARCHAR(64),CMCONTADOR INT,CRCONTADOR INT,data_prevista DATE,data_recebimento DATE,
        status VARCHAR(30),valor_bruto DECIMAL(14,2),valor_desconto DECIMAL(14,2),valor_liquido DECIMAL(14,2),
        containterm INT,contabaixa INT)");
    $p->exec("CREATE TABLE armazem_cr001 (EMPRESA INT,CRCONTADOR INT,recebimento_id INT,CHAVEINTEGRACAO VARCHAR(30),
        CMCONTADOR INT,DTVENC DATETIME,enviado_firebird CHAR(1),REGSTAMP DATETIME(6),STATUS CHAR(2),
        DTPAGTO DATE,VLRPAGO DECIMAL(14,2),VLRRESTANTE DECIMAL(14,2),VLRPARCELA DECIMAL(14,2),excluido_firebird CHAR(1))");
    $p->exec("CREATE TABLE armazem_cr003 (EMPRESA INT, CRCONTADOR INT,QTCRCONTADOR INT,QTCRESTORNO INT,
        BAIXADOAPRAZO CHAR(1),DTREC DATE,VLRRECEBIDO DECIMAL(14,2),CONTACAIXA INT,OBSBAIXA VARCHAR(40),excluido_firebird CHAR(1))");
    $p->exec("CREATE TABLE armazem_bnc001 (EMPRESA INT,TIPODOCORIGEM VARCHAR(20),NUMDOCORIGEM VARCHAR(50),
        MOVCONTADOR INT,HISTMOV VARCHAR(40),TIPOES INT,TIPOMOV CHAR(1),CBCONTADOR INT,VALORMOV DECIMAL(14,2),
        CMCONTADOR INT,DTMOV DATE,deletado CHAR(1))");
    $p->exec("CREATE TABLE armazem_bnc002 (EMPRESA INT,CBCONTADOR INT,CONTABLOQUEADA CHAR(1),excluido_firebird CHAR(1))");
    $p->exec("CREATE TABLE conciliacao_recebimentos_desvinculos_firebird (empresa_id INT,crcontador INT,status VARCHAR(30))");
    $p->exec("INSERT INTO armazem_bnc002 VALUES (1,12,'N','N'),(1,29,'N','N'),(1,31,'S','N')");
    $p->exec("CREATE TABLE armazem_conciliacao_config_contas (empresa_id INT,origem VARCHAR(64)
        COLLATE utf8mb4_unicode_ci,CMCONTADOR INT,containterm INT,contabaixa INT,versao INT)");
    $p->exec("INSERT INTO armazem_conciliacao_config_contas VALUES (1,'CIELO_API_OUTROS',14,12,29,1),
        (4,'CIELO_API_OUTROS',14,NULL,55,1)");
    $hoje = quitacaoHoje();
    $amanha = (new DateTimeImmutable($hoje))->modify('+1 day')->format('Y-m-d');
    for ($i=1;$i<=20;$i++) {
        $dia = $i===5 ? $amanha : ($i===6 ? $hoje : '2020-01-05');
        $cr = $i+100;
        $p->exec("INSERT INTO armazem_conciliacao_recebimentos VALUES
            ($i,1,'CIELO_API_OUTROS',14,$cr,'$dia',NULL,'APROVADA',10.00,0.29,9.71,12,29)");
        $p->exec("INSERT INTO armazem_cr001 VALUES (1,$cr,$i,'$i',14,'$dia','S',NOW(6),'AB',NULL,0,10,10,'N')");
    }
    $r = 'armazem_conciliacao_recebimentos';
    $p->exec("UPDATE $r SET containterm=NULL WHERE id=4");
    $p->exec("UPDATE $r SET containterm=31 WHERE id=7");
    $p->exec("UPDATE $r SET origem='OUTRA' WHERE id=8");
    $p->exec("UPDATE $r SET CMCONTADOR=15 WHERE id=9");
    $p->exec("UPDATE $r SET empresa_id=4 WHERE id=10");
    $p->exec("UPDATE $r SET valor_desconto=0.30 WHERE id=11");
    $p->exec("UPDATE armazem_cr001 SET STATUS='QT' WHERE recebimento_id=12");
    $p->exec("UPDATE armazem_cr001 SET VLRPAGO=1 WHERE recebimento_id=13");
    $p->exec("UPDATE armazem_cr001 SET enviado_firebird='N' WHERE recebimento_id=14");
    $p->exec("UPDATE armazem_cr001 SET CHAVEINTEGRACAO='1' WHERE recebimento_id=15");
    $p->exec("INSERT INTO armazem_cr003 (EMPRESA,CRCONTADOR) VALUES (1,116)");
    $p->exec("INSERT INTO armazem_bnc001 (EMPRESA,TIPODOCORIGEM,NUMDOCORIGEM) VALUES (1,'RECEB','000117'),(4,'RECEB','101'),(1,'OUTRO','102')");
    $p->exec("INSERT INTO conciliacao_recebimentos_desvinculos_firebird VALUES (1,118,'PENDENTE')");
    $p->exec("UPDATE $r SET CRCONTADOR=119 WHERE id=20");
    validarQuitacao(array_map('intval',array_column(quitacaoCandidatos($p),'recebimento_id'))===[1,2,3,4,6],
        'piloto, domingo antigo e hoje; exclui futuro, duplicidade, baixa anterior, divergência e desvínculo');
    $individuais=[];
    foreach (range(1,20) as $n) if (quitacaoCandidatos($p,$n)) $individuais[]=$n;
    validarQuitacao($individuais===[1,2,3,4,6],'lista otimizada igual à conferência individual');
    validarQuitacao(quitacaoPrevia($p)===['elegiveis'=>5,'bruto'=>'50.00','taxas'=>'1.45','liquido'=>'48.55',
        'datas'=>2,'fila_instalada'=>true],'prévia de leitura com totais');
    foreach ([1,2,3,4,6] as $i) validarQuitacao(quitacaoPreparar($p,$i)>0,"reserva $i");
    validarQuitacao(quitacaoPreparar($p,1)===null && !quitacaoCandidatos($p),'idempotência');
    $dia = '2020-01-05';
    validarQuitacao(quitacaoPrepararTaxas($p,12,$dia,'CIELO_API_OUTROS',14)===null,'sem taxa antecipada');
    $q='armazem_quitacao_recebimentos';
    validarQuitacao((int)$p->query("SELECT COUNT(*) FROM $q WHERE conta_credito=IF(recebimento_id=4,29,12)")->fetchColumn()===5,
        'conta intermediária ou conta de baixa quando vazia');
    $p->exec("UPDATE $q SET estado='CONFIRMADA',qtcrcontador=id,movcontador=id WHERE recebimento_id<>3");
    $a=quitacaoPrepararTaxas($p,12,$dia,'CIELO_API_OUTROS',14);
    validarQuitacao($a && quitacaoPrepararTaxas($p,12,$dia,'CIELO_API_OUTROS',14)===null &&
        $p->query("SELECT valor FROM armazem_quitacao_taxas WHERE id=$a AND tipoes=147")->fetchColumn()==='0.58',
        'taxa exata por data e intermediária, sem repetir');
    $p->exec("UPDATE $q SET estado='CONFIRMADA',qtcrcontador=id,movcontador=id WHERE recebimento_id=3");
    validarQuitacao(quitacaoPrepararTaxas($p,12,$dia,'CIELO_API_OUTROS',14)>$a,'complemento tardio');
    $p->exec("UPDATE $q SET estado='ESTORNADA' WHERE recebimento_id=1");
    validarQuitacao(quitacaoPreparar($p,1)===null,'não requitar após estorno registrado');
    validarQuitacao(quitacaoAgendaInstalada($p) && quitacaoAgendaExecutar($p)==='Inativa','desligada por padrão');
    $_SESSION = ['empresa_id'=>1,'usuario_id'=>77,'nivel'=>'ADMIN'];
    $p->exec("INSERT INTO usuario_modulos (usuario_id,modulo_id) SELECT 77,id FROM sistema_modulos
        WHERE codigo='financeiro_quitacao_automatica'");
    validarQuitacao(!quitacaoAgendaMaster($p) && !moduloPermitido($p,1,'financeiro_quitacao_automatica'),
        'permissão individual não libera Admin');
    try {
        quitacaoAgendaAlterar($p,'ativar',0);
        throw new RuntimeException('Admin ativou');
    } catch (DomainException $e) {}
    $_SESSION['nivel']='MASTER';
    $_SESSION['empresa_id']=4;
    validarQuitacao(!quitacaoAgendaMaster($p) && quitacaoPainelMaster($p),'Master da empresa 4 apenas consulta');
    try {
        quitacaoAgendaAlterar($p,'ativar',0);
        throw new RuntimeException('Outra empresa ativou');
    } catch (DomainException $e) {}
    $p->exec("ALTER TABLE armazem_bnc002 ADD TITULAR VARCHAR(60), ADD DESCABREV VARCHAR(40)");
    $outra=quitacaoPainelDados($p,4,true,'','',[]);
    validarQuitacao(count($outra['pares'])===1 && (int)reset($outra['pares'])['contabaixa']===55 &&
        !$outra['agendaResumo'] && !$outra['ordens'] && !$outra['contas'],'contas e histórico isolados');
    $resumo=quitacaoPainelDados($p,1,true,'CIELO_API_OUTROS','14',
        ['de'=>'2020-01-05','ate'=>'2020-01-05','estado'=>'CONFIRMADA']);
    validarQuitacao(count($resumo['pares'])===1 && count($resumo['ordens'])===3 &&
        (float)$resumo['totais']['bruto']===30.0 && (float)$resumo['totais']['taxa']===0.87 &&
        (float)$resumo['totais']['liquido']===29.13 && (int)$resumo['ordens'][0]['conta_credito']===29,
        'filtros e totais das ordens confirmadas');
    $render = static function ($pdo_master,$empresaId,$painel) {
        $instalado=true;
        $h=static function ($v) {return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');};
        ob_start();
        require __DIR__.'/../modulos/financeiro/quitacao_resumo.php';
        return ob_get_clean();
    };
    $html=$render($p,4,$outra);
    validarQuitacao(strpos($html,'Direta')!==false && strpos($html,'Ver agenda')===false &&
        strpos($html,'Nenhuma ordem encontrada')!==false,'empresa 4 sem controles do piloto');
    $_SESSION['empresa_id']=1;
    $html=$render($p,1,$resumo);
    validarQuitacao(strpos($html,'Ver agenda')!==false && strpos($html,'R$ 29,13')!==false &&
        strpos($html,'R$ 0,87')!==false,'renderização do histórico e acesso à agenda');
    validarQuitacao(!quitacaoPainelDados($p,1,true,'OUTRA','14',[])['ordens'] &&
        quitacaoPainelDados($p,1,true,'','',['de'=>'2026-02-30'])['erroFiltro'],'origem sem ordens e data inválida');
    $_SESSION['empresa_id']=1;
    quitacaoAgendaAlterar($p,'ativar',0);
    $p->exec($sql);
    try {
        quitacaoAgendaAlterar($p,'pausar',0);
        throw new RuntimeException('Versão antiga aceita');
    } catch (DomainException $e) {}
    $outro = new PDO('mysql:host=127.0.0.1;port=33791;charset=utf8mb4','root','');
    $outro->query("SELECT GET_LOCK('sd_quitacao_e1_cm14',0)")->fetchColumn();
    validarQuitacao(quitacaoAgendaExecutar($p)==='Em andamento','sem sobreposição');
    $outro = null;
    $p->exec("UPDATE armazem_cr001 SET enviado_firebird='S' WHERE recebimento_id=14");
    putenv('SD_QUIT_AMBIENTE=previa');
    $contagens=function() use ($p) {
        return $p->query("SELECT (SELECT COUNT(*) FROM armazem_quitacao_recebimentos),
            (SELECT COUNT(*) FROM armazem_quitacao_taxas),(SELECT COUNT(*) FROM armazem_quitacao_eventos)")->fetch(PDO::FETCH_NUM);
    };
    $antes=$contagens();
    validarQuitacao(quitacaoAgendaExecutar($p)==='PRÉVIA: 1' && $antes===$contagens()
        && (int)$p->query("SELECT COUNT(*) FROM armazem_quitacao_historico WHERE evento='PRÉVIA' AND preparadas=0
            AND elegiveis=1 AND bruto=10 AND taxas=0.29 AND liquido=9.71")->fetchColumn()===1,
        'piloto registra somente a prévia, sem ordens, taxas ou eventos financeiros');
    validarQuitacao(quitacaoAgendaExecutar($p)==='Janela já processada','prévia única por janela');
    $p->exec("UPDATE armazem_quitacao_agenda SET ultimo_inicio=DATE_SUB(ultimo_inicio,INTERVAL 10 MINUTE)");
    putenv('SD_QUIT_AMBIENTE=homologacao');
    validarQuitacao(quitacaoAgendaExecutar($p)==='CONCLUÍDA: 1','prepara título liberado pela incremental');
    validarQuitacao(quitacaoAgendaExecutar($p)==='Janela já processada','mesma janela bloqueada');
    $p->exec("UPDATE armazem_quitacao_agenda SET ultimo_inicio=DATE_SUB(ultimo_inicio,INTERVAL 10 MINUTE)");
    validarQuitacao(quitacaoAgendaExecutar($p)==='CONCLUÍDA: 0','próxima janela sem duplicidade');
    quitacaoAgendaAlterar($p,'pausar',1);
    validarQuitacao(quitacaoAgendaExecutar($p)==='Inativa' &&
        (int)$p->query('SELECT COUNT(*) FROM armazem_quitacao_historico')->fetchColumn()===5,'pausa e auditoria');

    $pares=[
        ['ALELO_EDI_COMERCIAL',15,33,30], ['BB_PIX_COMERCIAL',12,33,30,'PAGO'],
        ['BB_PIX_OUTROS',7,12,29,'PAGO'], ['CIELO_API_COMERCIAL',2,33,30],
        ['CIELO_API_COMERCIAL',3,33,30], ['CIELO_API_COMERCIAL',12,33,30,'PAGO'],
        ['CIELO_API_OUTROS',6,12,29], ['CIELO_API_OUTROS',7,12,29,'PAGO'],
        ['CIELO_API_OUTROS',14,12,29], ['PAGSEGURO_PIX',7,null,15,'LIQUIDADA'],
        ['PLUXEE_COMERCIAL',15,33,30], ['SIPAG_PIX_COMERCIAL',12,null,22,'LIQUIDADA'],
        ['SIPAG_PIX_OUTROS',7,null,18,'LIQUIDADA'], ['SIPAG_POS_COMERCIAL',2,33,22,'Transação Processada'],
        ['SIPAG_POS_COMERCIAL',3,33,22,'Transação Processada'], ['SIPAG_POS_OUTROS',6,12,18,'Transação Processada'],
        ['SIPAG_POS_OUTROS',14,12,18,'Transação Processada'], ['TICKET_COMERCIAL',15,33,30], ['VR_COMERCIAL',15,33,30]
    ];
    $p->exec("INSERT INTO armazem_bnc002 (EMPRESA,CBCONTADOR) VALUES (1,15),(1,18),(1,22),(1,30),(1,33)");
    $p->exec("DELETE FROM armazem_conciliacao_config_contas WHERE empresa_id=1");
    foreach ($pares as $i=>$par) {
        list($origem,$cm,$inter,$baixa)=$par;
        $p->prepare('INSERT INTO armazem_conciliacao_config_contas VALUES (1,?,?,?,?,1)')
            ->execute([$origem,$cm,$inter,$baixa]);
        $bb=strpos($origem,'BB_PIX_')===0;
        $p->prepare("INSERT INTO $r VALUES (?,1,?,?,?,?,?,?,10,0.29,9.71,?,?)")
            ->execute([1000+$i,$origem,$cm,2000+$i,$dia,$bb?$dia:null,$par[4]??'APROVADA',
                $origem==='PLUXEE_COMERCIAL'?null:$inter,$origem==='PLUXEE_COMERCIAL'?null:$baixa]);
        $p->prepare("INSERT INTO armazem_cr001 VALUES (1,?,?,?,?,?,'S',NOW(6),'AB',NULL,0,10,10,'N')")
            ->execute([2000+$i,1000+$i,1000+$i,$cm,$dia]);
    }
    $p->exec("UPDATE $r SET status='PENDENTE' WHERE id=1000");
    validarQuitacao(!quitacaoCandidatos($p,1000),'pendência não autoriza quitação');
    $p->exec("UPDATE $r SET status='APROVADA' WHERE id=1000");
    $antes=$contagens();
    $candidatos=quitacaoCandidatos($p);
    validarQuitacao(count($candidatos)===19 && $antes===$contagens(),'19 configurações em prévia sem gravação');
    $agenda=['modo'=>'INDIVIDUAL','ativa'=>'S','versao'=>8,'usuario_lj'=>12,'cr_piloto'=>90114];
    foreach ($candidatos as $i=>$candidato) {
        list($origem,$cm,$inter,$baixa)=$pares[$i];
        validarQuitacao($candidato['origem']===$origem && (int)$candidato['CMCONTADOR']===$cm
            && (int)$candidato['conta_credito']===($inter??$baixa) && (int)$candidato['contabaixa']===$baixa,
            "$origem CM $cm: conta correta");
        try {
            quitacaoAutorizarEnvio($agenda,8,12,[$candidato]);
            throw new RuntimeException('Autorização individual ampliada');
        } catch (DomainException $e) {}
        $id=quitacaoPreparar($p,1000+$i);
        $p->exec("UPDATE $q SET estado='CONFIRMADA',movcontador=5000+id,qtcrcontador=6000+id WHERE id=$id");
    }
    foreach ($pares as $par) {
        list($origem,$cm,$inter,$baixa)=$par;
        $tid=quitacaoPrepararTaxas($p,$inter??$baixa,$dia,$origem,$cm);
        if (!$inter && $tid) throw new RuntimeException('Taxa indevida em conta direta');
        if ($inter && (!$tid || $p->query("SELECT valor FROM armazem_quitacao_taxas WHERE id=$tid")->fetchColumn()!='0.29'))
            throw new RuntimeException('Mistura de taxas');
    }
    validarQuitacao(!quitacaoCandidatos($p),'taxas separadas por origem e CM, sem duplicidade');
} finally {
    $p->exec("DROP DATABASE $db");
}
