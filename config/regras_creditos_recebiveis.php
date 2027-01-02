<?php

const RECEBIVEIS_CRITERIOS = [
    'exato'=>'Histórico exato', 'inicio'=>'Histórico começa com', 'contem'=>'Histórico contém',
    'documento'=>'Documento bancário = ID da transação', 'pix_cnpj'=>'PIX por CNPJ e horário da captura'
];
const RECEBIVEIS_GRUPOS = [
    'individual'=>'Individual', 'data'=>'Data prevista', 'bandeira'=>'Data prevista e bandeira'
];

function regrasCreditosListar(PDO $pdo, int $empresa): array
{
    $stmt = $pdo->prepare("SELECT r.* FROM armazem_conciliacao_config_regras r
        JOIN (SELECT empresa_id,origem,CMCONTADOR,MAX(revisao) revisao
            FROM armazem_conciliacao_config_regras WHERE empresa_id=?
            GROUP BY empresa_id,origem,CMCONTADOR) atual USING (empresa_id,origem,CMCONTADOR,revisao)");
    $stmt->execute([$empresa]);
    $regras = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $regras[$r['origem']][$r['CMCONTADOR']] = $r;
    }
    return $regras;
}

function regrasCreditosSalvar(PDO $pdo, int $empresa, int $usuario, array $dados): void
{
    $origem = $dados['origem'] ?? '';
    $cm = filter_var($dados['cm'] ?? '', FILTER_VALIDATE_INT);
    $rev = filter_var($dados['revisao'] ?? '', FILTER_VALIDATE_INT);
    $criterio = $dados['criterio'] ?? '';
    $grupo = $dados['agrupamento'] ?? '';
    $ativa = isset($dados['ativa']) ? 1 : 0;
    if ($empresa <= 0 || $usuario <= 0 || !is_string($origem) || $cm <= 0 || $rev === false || $rev < 0
        || !is_string($criterio) || !isset(RECEBIVEIS_CRITERIOS[$criterio])
        || !is_string($grupo) || !isset(RECEBIVEIS_GRUPOS[$grupo]) || !is_string($dados['padroes'] ?? '')) {
        throw new DomainException('Regra inválida.');
    }
    if (in_array($criterio, ['documento','pix_cnpj'], true) && $grupo !== 'individual') {
        throw new DomainException('A identificação por documento ou captura exige agrupamento individual.');
    }
    $min = $max = 0;
    if ($criterio === 'pix_cnpj') {
        $min = filter_var($dados['minuto_min'] ?? '', FILTER_VALIDATE_INT);
        $max = filter_var($dados['minuto_max'] ?? '', FILTER_VALIDATE_INT);
        if ($min === false || $max === false || $min < 0 || $min > $max || $max > 60) {
            throw new DomainException('Informe um intervalo de 0 a 60 minutos, em ordem crescente.');
        }
    }
    $linhas = [];
    if ($criterio !== 'documento') {
        foreach (preg_split('/\R/', $dados['padroes'] ?? '') as $linha) {
            $linha = trim($linha);
            if ($linha === '') continue;
            if ($criterio === 'pix_cnpj') {
                $linha = preg_replace('~[ ./-]~', '', $linha);
                if (!preg_match('/^[0-9]{14}$/D', $linha)) {
                    throw new DomainException('Informe um CNPJ de 14 dígitos por linha.');
                }
            }
            if (strlen($linha)>255 || count($linhas)>=30) {
                throw new DomainException('Use até 30 padrões de até 255 bytes cada.');
            }
            $linhas[mb_strtolower($linha, 'UTF-8')] = $linha;
        }
        if (!$linhas && $ativa) throw new DomainException('Informe ao menos um padrão antes de ativar.');
    }
    $pdo->beginTransaction();
    try {
        // Serializa revisões sem alterar a versão das contas usada pela quitação.
        $chave = [$empresa,$origem,$cm];
        $stmt = $pdo->prepare("SELECT contabaixa,versao FROM armazem_conciliacao_config_contas
            WHERE empresa_id=? AND origem=? AND CMCONTADOR=? FOR UPDATE");
        $stmt->execute($chave);
        $conta = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt = $pdo->prepare("SELECT revisao FROM armazem_conciliacao_config_regras
            WHERE empresa_id=? AND origem=? AND CMCONTADOR=? ORDER BY revisao DESC LIMIT 1 FOR UPDATE");
        $stmt->execute($chave);
        if (!$conta || (int)$conta['contabaixa']<=0 || (string)$conta['versao'] !== (string)($dados['versao'] ?? '')
            || (int)$stmt->fetchColumn() !== $rev) {
            throw new DomainException('Conta ou regra alterada. Atualize a página antes de editar.');
        }
        $stmt = $pdo->prepare("INSERT INTO armazem_conciliacao_config_regras
            (empresa_id,origem,CMCONTADOR,revisao,contabaixa,criterio,padroes,agrupamento,minuto_min,minuto_max,ativa,usuario_id)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
        $stmt->execute(array_merge($chave, [$rev+1,$conta['contabaixa'],$criterio,implode("\n",$linhas),$grupo,$min,$max,$ativa,$usuario]));
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
