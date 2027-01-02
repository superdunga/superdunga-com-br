<?php
// Apenas CLI em instancia de teste local. Banco descartavel com nome aleatorio.
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../config/contas_recebiveis.php';
require __DIR__.'/../config/regras_creditos_recebiveis.php';
require __DIR__.'/../config/modulos.php';

function conferirContas($ok, $nome) {
    if (!$ok) throw new RuntimeException($nome);
    echo "OK: $nome\n";
}
function rejeitarConta($pdo, $dados) {
    try {
        contasRecebiveisSalvar($pdo, 1, 77, $dados);
    } catch (DomainException $e) {
        echo 'Bloqueado: '.$e->getMessage()."\n";
        return;
    }
    throw new RuntimeException('Alteracao nao bloqueada');
}
conferirContas(!empty(sistemaModuloDefinicao('financeiro_config_recebiveis')['padrao_bloqueado']), 'negado por padrao');
$pdo = new PDO('mysql:host=127.0.0.1;port=33687;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db = 'teste_recebiveis_'.bin2hex(random_bytes(6));
$pdo->exec("CREATE DATABASE $db CHARACTER SET utf8mb4");
try {
    $pdo->exec("USE $db");
    $pdo->exec("CREATE TABLE empresas (id INT PRIMARY KEY)");
    garantirTabelasModulos($pdo);
    $mod = 'financeiro_config_recebiveis';
    $pdo->exec("INSERT INTO perfil_modulos (perfil,modulo_id)
        SELECT 'OPERADOR',id FROM sistema_modulos WHERE codigo IN ('financeiro','$mod')
        UNION ALL SELECT 'SEM_FIN',id FROM sistema_modulos WHERE codigo='$mod'
        UNION ALL SELECT 'SO_FIN',id FROM sistema_modulos WHERE codigo='financeiro'");
    $_SESSION = ['usuario_id'=>77];
    conferirContas(moduloPermitido($pdo,1,$mod,'MASTER') && moduloPermitido($pdo,1,$mod,'OPERADOR')
        && !moduloPermitido($pdo,1,$mod,'SEM_FIN') && !moduloPermitido($pdo,1,$mod,'SO_FIN')
        && !moduloPermitido($pdo,1,$mod,'SEM_CONFIG'), 'permissoes financeiras e concessao explicita');
    $pdo->exec("CREATE TABLE armazem_conciliacao_recebimentos (id INT AUTO_INCREMENT PRIMARY KEY,
        empresa_id INT, origem VARCHAR(30), CMCONTADOR INT, CRCONTADOR INT, data_recebimento DATE,
        status VARCHAR(50) DEFAULT 'APROVADA', containterm INT, contabaixa INT) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE armazem_bnc002 (EMPRESA INT,CBCONTADOR INT,TITULAR VARCHAR(30), DESCABREV VARCHAR(30),
        excluido_firebird CHAR(1), CONTABLOQUEADA CHAR(1))");
    $pdo->exec("INSERT INTO armazem_bnc002 (EMPRESA,CBCONTADOR,CONTABLOQUEADA) VALUES
        (1,12,'N'),(1,29,'N'),(1,30,'N'),(1,31,'S'),(4,32,'N')");
    $pdo->exec("CREATE TABLE armazem_cr001 (EMPRESA INT,CRCONTADOR INT,recebimento_id INT,STATUS CHAR(2),
        DTPAGTO DATE,VLRPAGO INT,VLRRESTANTE INT,VLRPARCELA INT,excluido_firebird CHAR(1))");
    $pdo->exec("CREATE TABLE armazem_cr003 (EMPRESA INT,CRCONTADOR INT,excluido_firebird CHAR(1))");
    $sql = file_get_contents(__DIR__.'/../scripts/config_recebiveis.sql');
    list($ddl,$trigger) = explode('DELIMITER //',$sql);
    $pdo->exec($ddl);
    $pdo->exec(explode('END//',$trigger)[0].'END');
    conferirContas(count(contasRecebiveisListar($pdo,1))===18 && !contasRecebiveisListar($pdo,4),'18 configuracoes apenas na empresa 1');
    $pdo->exec("INSERT INTO armazem_conciliacao_recebimentos (empresa_id,origem,CMCONTADOR)
        SELECT empresa_id,origem,CMCONTADOR FROM armazem_conciliacao_config_contas");
    $ler = static function ($sql) use ($pdo) {return (int)$pdo->query($sql)->fetchColumn();};
    $r = 'armazem_conciliacao_recebimentos';
    conferirContas($ler("SELECT COUNT(*) FROM $r WHERE contabaixa IS NOT NULL")===18 &&
        $ler("SELECT COUNT(*) FROM $r WHERE containterm IS NULL")===3,'preenchimento automatico e PIX direto');
    $pdo->exec("INSERT INTO $r (id,empresa_id,origem,CMCONTADOR,CRCONTADOR) VALUES
        (19,1,'CIELO_API_OUTROS',14,1),(20,1,'CIELO_API_OUTROS',14,2),(21,1,'CIELO_API_OUTROS',14,3),
        (22,1,'CIELO_API_OUTROS',14,4),(23,1,'CIELO_API_OUTROS',14,5),(24,4,'CIELO_API_OUTROS',14,1),
        (25,1,'OUTRA',14,NULL),(26,1,'CIELO_API_OUTROS',14,NULL)");
    $pdo->exec("INSERT INTO armazem_cr001 VALUES (1,1,19,'AB',NULL,0,10,10,'N'),(1,2,20,'QT',NULL,10,0,10,'N'),
        (1,3,21,'AB',NULL,2,8,10,'N'),(1,4,22,'AB',NULL,0,10,10,'N'),(1,6,26,'QT',NULL,10,0,10,'N')");
    $pdo->exec("INSERT INTO armazem_cr003 VALUES (1,4,'N')");
    $d = ['origem'=>'CIELO_API_OUTROS','cm'=>'14','versao'=>'1','escopo'=>'novos','containterm'=>'','contabaixa'=>'30'];
    foreach ([12,31,32] as $id) rejeitarConta($pdo,['containterm'=>12,'contabaixa'=>$id]+$d);
    contasRecebiveisSalvar($pdo,1,77,$d);
    rejeitarConta($pdo,$d);
    conferirContas($ler("SELECT contabaixa FROM $r WHERE id=19")===29,'somente novos');
    $pdo->exec("INSERT INTO $r (id,empresa_id,origem,CMCONTADOR) VALUES (27,1,'CIELO_API_OUTROS',14)");
    conferirContas($ler("SELECT COUNT(*) FROM $r WHERE id=27 AND contabaixa=30 AND containterm IS NULL")===1,'nova regra');
    $n = contasRecebiveisSalvar($pdo,1,77,['versao'=>2,'escopo'=>'abertos']+$d);
    conferirContas($n===2 && $ler("SELECT contabaixa FROM $r WHERE id=19")===30 &&
        $ler("SELECT COUNT(*) FROM $r WHERE id IN (20,21,22,23,26) AND contabaixa=29")===5,'protege quitados, parciais, CR003, ausentes e vinculos reversos');
    conferirContas($ler("SELECT COUNT(*) FROM $r WHERE id IN (24,25) AND contabaixa IS NULL")===2,'isolamento de empresa e origem');
    conferirContas($ler("SELECT COUNT(*) FROM armazem_conciliacao_config_historico WHERE usuario_id=77")===2,'historico');
    $pdo->exec("INSERT INTO $r (empresa_id,origem,CMCONTADOR,status) VALUES
        (1,'SIPAG_POS_OUTROS',14,'Transação Processada'),(1,'SIPAG_POS_OUTROS',14,'LIQUIDADA')");
    $n = contasRecebiveisSalvar($pdo,1,77,['origem'=>'SIPAG_POS_OUTROS','escopo'=>'abertos']+$d);
    conferirContas($n===2 && $ler("SELECT contabaixa FROM $r WHERE status='LIQUIDADA'")===18,
        'SIPAG processada em aberto e liquidada preservada');
    $pdo->exec("INSERT INTO armazem_conciliacao_config_contas VALUES (1,'PLUXEE_COMERCIAL',15,33,30,1)");
    $sql = file_get_contents(__DIR__.'/../scripts/config_recebiveis_regras.sql');
    $pdo->exec($sql);
    conferirContas(!isset(regrasCreditosListar($pdo,1)['SIPAG_POS_OUTROS'][14]),
        'não associa padrão inicial a outra conta de baixa');
    $pdo->exec("UPDATE armazem_conciliacao_config_contas
        SET contabaixa=IF(origem='SIPAG_POS_OUTROS',18,29),containterm=12
        WHERE empresa_id=1 AND origem IN ('SIPAG_POS_OUTROS','CIELO_API_OUTROS') AND CMCONTADOR=14");
    $pdo->exec($sql);
    $reg = regrasCreditosListar($pdo,1);
    conferirContas($ler("SELECT COUNT(*) FROM armazem_conciliacao_config_regras")===19
        && !regrasCreditosListar($pdo,4) && !$reg['PLUXEE_COMERCIAL'][15]['ativa']
        && $reg['CIELO_API_COMERCIAL'][3]['agrupamento']==='bandeira'
        && $reg['CIELO_API_OUTROS'][14]['agrupamento']==='data'
        && $reg['BB_PIX_OUTROS'][7]['criterio']==='documento', '19 regras da empresa 1');
    $dados = ['origem'=>'CIELO_API_OUTROS','cm'=>7,'versao'=>1,'revisao'=>1,'criterio'=>'pix_cnpj',
        'ativa'=>1,'minuto_min'=>5,'minuto_max'=>7,'padroes'=>'26.732.639/0001-55','agrupamento'=>'individual'];
    regrasCreditosSalvar($pdo,1,77,$dados);
    $pdo->exec($sql);
    $atual = regrasCreditosListar($pdo,1)['CIELO_API_OUTROS'][7];
    conferirContas($atual['padroes']==='26732639000155' && (int)$atual['revisao']===2
        && (int)$atual['usuario_id']===77,'histórico e reinstalação sem sobrescrever');
    foreach ([[1,[]],[4,[]],[1,['revisao'=>2,'minuto_max'=>4]],[1,['revisao'=>2,'padroes'=>'']],
        [1,['revisao'=>2,'agrupamento'=>'data']],[1,['revisao'=>2,'versao'=>9]]] as list($emp,$alt)) {
        try {
            regrasCreditosSalvar($pdo,$emp,77,$alt+$dados);
            throw new RuntimeException('Regra inválida aceita');
        } catch (DomainException $e) {}
    }
    conferirContas($ler("SELECT COUNT(*) FROM armazem_conciliacao_config_regras")===20,
        'bloqueia edição concorrente, conta desatualizada, empresa e parâmetros inválidos');
} finally {
    $pdo->exec("DROP DATABASE $db");
}
