<?php
require_once __DIR__.'/contas_recebiveis.php';

function quitacaoPainelDados(PDO $pdo, int $empresa, bool $instalado, string $origem, string $cm, array $entrada): array
{
    $config = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema=DATABASE() AND table_name IN
        ('armazem_conciliacao_config_contas','armazem_bnc002','armazem_conciliacao_recebimentos')")->fetchColumn()===3;
    $pares = $config ? contasRecebiveisListar($pdo,$empresa) : [];
    $contas = $config ? contasRecebiveisDisponiveis($pdo,$empresa) : [];
    $estados = [];
    $agendaResumo = null;
    if ($instalado) {
        $stmt = $pdo->prepare('SELECT DISTINCT origem,CMCONTADOR,estado FROM armazem_quitacao_recebimentos WHERE empresa_id=?');
        $stmt->execute([$empresa]);
        $historicos = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $estados = array_unique(array_column($historicos,'estado'));
        sort($estados);
        // Manter acessíveis as ordens antigas mesmo se o par deixou de ser configurado.
        if ($empresa===1) {
            $stmt = $pdo->prepare('SELECT * FROM armazem_quitacao_agenda WHERE empresa_id=?');
            $stmt->execute([$empresa]);
            $agendaResumo = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!empty($agendaResumo['cr_piloto'])) {
                $stmt=$pdo->prepare('SELECT origem,CMCONTADOR FROM armazem_quitacao_recebimentos
                    WHERE empresa_id=1 AND CRCONTADOR=?');
                $stmt->execute([$agendaResumo['cr_piloto']]);
                $agendaResumo['individual']=$stmt->fetch(PDO::FETCH_ASSOC);
            }
        }
        $mapa = [];
        foreach (array_merge($historicos,$pares) as $par) {
            $mapa[$par['origem'].':'.$par['CMCONTADOR']] = $par;
        }
        $pares = array_values($mapa);
        array_multisort(array_column($pares,'origem'),SORT_ASC,array_column($pares,'CMCONTADOR'),SORT_NUMERIC,$pares);
    }
    $origens = array_unique(array_column($pares,'origem'));
    $cms = array_unique(array_column($pares,'CMCONTADOR'));
    sort($cms,SORT_NUMERIC);
    $pares = array_filter($pares,static function ($p) use ($origem,$cm) {
        return ($origem==='' || $origem===$p['origem']) && ($cm==='' || $cm===(string)$p['CMCONTADOR']);
    });
    $filtros = ['origem'=>$origem,'cm'=>$cm];
    $erroFiltro = null;
    $condicoes = ['q.empresa_id=?'];
    $params = [$empresa];
    foreach (['origem'=>'q.origem=', 'cm'=>'q.CMCONTADOR=', 'de'=>'q.data_prevista>=',
        'ate'=>'q.data_prevista<=', 'estado'=>'q.estado='] as $nome=>$sql) {
        $valor = $filtros[$nome] ?? $entrada[$nome] ?? '';
        if (!is_string($valor)) {
            $erroFiltro = 'Filtro inválido.';
            $valor = '';
        }
        $filtros[$nome] = $valor;
        if ($valor==='') continue;
        if ($nome==='de' || $nome==='ate') {
            $dia = preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$valor)
                ? DateTimeImmutable::createFromFormat('!Y-m-d',$valor) : false;
            if (!$dia || $dia->format('Y-m-d')!==$valor) $erroFiltro='Data inválida.';
        }
        if ($nome==='estado' && !in_array($valor,$estados,true)) $erroFiltro='Situação inválida.';
        $condicoes[] = $sql.'?';
        $params[] = $valor;
    }
    if ($filtros['de'] && $filtros['ate'] && $filtros['de']>$filtros['ate']) $erroFiltro='Período inválido.';
    $totais = $ordens = [];
    $pagina = max(1,(int)filter_var($entrada['pagina'] ?? 1,FILTER_VALIDATE_INT));
    $paginas = 1;
    if ($instalado && !$erroFiltro && $pares) {
        $where = implode(' AND ',$condicoes);
        $stmt = $pdo->prepare("SELECT COUNT(*) quantidade,SUM(q.bruto) bruto,SUM(q.taxa) taxa,
            SUM(q.liquido) liquido,SUM(q.estado IN ('REVISAO','CONFLITO') OR t.estado='REVISAO') revisao,
            SUM(q.estado IN ('PREPARADA','ENVIANDO')) pendentes
            FROM armazem_quitacao_recebimentos q LEFT JOIN armazem_quitacao_taxas t
            ON t.empresa_id=q.empresa_id AND t.id=q.taxa_id WHERE $where");
        $stmt->execute($params);
        $totais = $stmt->fetch(PDO::FETCH_ASSOC);
        $paginas = max(1,(int)ceil($totais['quantidade']/50));
        $pagina = min($paginas,$pagina);
        $stmt = $pdo->prepare("SELECT q.data_prevista,q.origem,q.CMCONTADOR,q.CRCONTADOR,q.conta_credito,
            q.bruto,q.taxa,q.liquido,q.estado,t.estado taxa_estado
            FROM armazem_quitacao_recebimentos q LEFT JOIN armazem_quitacao_taxas t
            ON t.empresa_id=q.empresa_id AND t.id=q.taxa_id WHERE $where
            ORDER BY q.data_prevista DESC,q.id DESC LIMIT 50 OFFSET ".(($pagina-1)*50));
        $stmt->execute($params);
        $ordens = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    return compact('config','contas','pares','origens','cms','estados','agendaResumo','filtros',
        'erroFiltro','totais','ordens','pagina','paginas');
}
