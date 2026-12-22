<?php
function cccGruposEstorno(PDO $pdo, int $empresa, int $fatura): array
{
    // A tabela so e criada na primeira confirmacao, nunca durante a consulta.
    if (!$pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE()
        AND table_name='financeiro_cc_estornos_grupos'")->fetchColumn()) return [];
    $s = $pdo->prepare("SELECT id, credito_id, debitos, valor FROM financeiro_cc_estornos_grupos
        WHERE empresa_id=? AND fatura_id=? AND desfeito_em IS NULL ORDER BY id");
    $s->execute([$empresa, $fatura]);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

function cccValidarGrupo(array $itens, int $credito, array $debitos, bool $desfazer): int
{
    if (count($debitos)<2 || count(array_unique($debitos))!==count($debitos)
        || in_array($credito,$debitos,true) || count($itens)!==count($debitos)+1) {
        throw new RuntimeException('Selecione pelo menos dois débitos distintos da mesma fatura.');
    }
    $total = 0;
    foreach (array_merge([$credito],$debitos) as $id) {
        $item = $itens[$id] ?? null;
        $ehCredito = $id === $credito;
        $status = $desfazer ? 'ESTORNADO' : ($ehCredito ? 'INFORMATIVO' : 'PENDENTE');
        if (!$item || $item['natureza']!==($ehCredito?'C':'D') || $item['status']!==$status
            || $item['cpcontador']!==null || $item['valor']<=0) {
            throw new RuntimeException('Item indisponível para este estorno. Atualize a fatura.');
        }
        $centavos = (int)round($item['valor']*100);
        if ($ehCredito) $valor = $centavos;
        else $total += $centavos;
    }
    if ($total!==$valor) throw new RuntimeException('A soma dos débitos deve ser igual ao crédito.');
    return $valor;
}

function cccAlterarGrupoEstorno(PDO $pdo, int $empresa, int $fatura, int $usuario, array $post): void
{
    $desfazer = $post['acao']==='desfazer_grupo';
    if (!$desfazer) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS financeiro_cc_estornos_grupos (
            id INT AUTO_INCREMENT PRIMARY KEY, empresa_id INT NOT NULL, fatura_id INT NOT NULL,
            credito_id INT NOT NULL, debitos TEXT NOT NULL, valor DECIMAL(15,2) NOT NULL,
            usuario_id INT NOT NULL, criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            desfeito_por INT NULL, desfeito_em DATETIME NULL, INDEX (empresa_id,fatura_id,desfeito_em)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    $pdo->beginTransaction();
    $s = $pdo->prepare("SELECT status FROM financeiro_cc_faturas WHERE empresa_id=? AND id=? FOR UPDATE");
    $s->execute([$empresa,$fatura]);
    if ($s->fetchColumn()!=='IMPORTADA') throw new RuntimeException('A fatura não está aberta.');

    if ($desfazer) {
        $s = $pdo->prepare("SELECT * FROM financeiro_cc_estornos_grupos
            WHERE id=? AND empresa_id=? AND fatura_id=? AND desfeito_em IS NULL FOR UPDATE");
        $s->execute([(int)($post['grupo_id']??0),$empresa,$fatura]);
        $grupo = $s->fetch(PDO::FETCH_ASSOC);
        if (!$grupo) throw new RuntimeException('Estorno agrupado não encontrado ou já desfeito.');
        $credito = (int)$grupo['credito_id'];
        $debitos = json_decode($grupo['debitos'],true);
    } else {
        $credito = (int)($post['credito_id']??0);
        $debitos = array_values(array_map('intval',(array)($post['debitos']??[])));
    }
    $ids = array_merge([$credito],$debitos);
    $marks = implode(',',array_fill(0,count($ids),'?'));
    $scope = "empresa_id=? AND fatura_id=? AND id IN ($marks)";
    $params = array_merge([$empresa,$fatura],$ids);
    $s = $pdo->prepare("SELECT id,natureza,status,valor,cpcontador FROM financeiro_cc_itens
        WHERE $scope ORDER BY id FOR UPDATE");
    $s->execute($params);
    $itens = array_column($s->fetchAll(PDO::FETCH_ASSOC),null,'id');
    $valor = cccValidarGrupo($itens,$credito,$debitos,$desfazer);
    $s = $pdo->prepare("SELECT 1 FROM financeiro_cc_creditos_esperados WHERE debito_id IN ($marks)
        UNION ALL SELECT 1 FROM financeiro_cc_creditos_aplicados WHERE credito_id=?
        UNION ALL SELECT 1 FROM financeiro_cc_creditos_avulsos WHERE credito_id=?
        UNION ALL SELECT 1 FROM financeiro_cc_estornos WHERE credito_id=? OR debito_id IN ($marks)");
    $s->execute(array_merge($ids,[$credito,$credito,$credito],$ids));
    if ($s->fetchColumn()) throw new RuntimeException('Há itens com outra classificação ou vínculo.');

    if ($desfazer) {
        if ((int)round($grupo['valor']*100)!==$valor) throw new RuntimeException('Valor do grupo alterado.');
        $pdo->prepare("UPDATE financeiro_cc_estornos_grupos SET desfeito_por=?,desfeito_em=CURRENT_TIMESTAMP WHERE id=?")
            ->execute([$usuario,$grupo['id']]);
        $statusSql = "CASE WHEN natureza='C' THEN 'INFORMATIVO' ELSE 'PENDENTE' END";
    } else {
        $pdo->prepare("INSERT INTO financeiro_cc_estornos_grupos
            (empresa_id,fatura_id,credito_id,debitos,valor,usuario_id) VALUES (?,?,?,?,?,?)")
            ->execute([$empresa,$fatura,$credito,json_encode($debitos),$itens[$credito]['valor'],$usuario]);
        $statusSql = "'ESTORNADO'";
    }
    $s = $pdo->prepare("UPDATE financeiro_cc_itens SET status=$statusSql,usuario_id=? WHERE $scope");
    $s->execute(array_merge([$usuario],$params));
    if ($s->rowCount()!==count($ids)) throw new RuntimeException('Não foi possível atualizar o grupo completo.');
    $pdo->commit();
}
