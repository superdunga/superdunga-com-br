<?php
if (!isset($secoesIvb['cadastros']) || $secaoIvb !== 'cadastros') { return; }
try {
    $historicoIvb = ivbHistoricoLer($empresaId);
} catch (Throwable $e) {
    error_log('IVB: resumo arquivado indisponivel.');
    $historicoIvb = null;
}
if (!$historicoIvb) { return; }
$novosIvb = $existentesIvb = $divergentesIvb = 0;
foreach ($historicoIvb['tabelas'] as $r) {
    $novosIvb += count($r['novos']);
    $existentesIvb += $r['existentes'];
    $divergentesIvb += count($r['diferentes']);
}
$dataHistoricoIvb = (new DateTimeImmutable('@' . $historicoIvb['data']))->setTimezone(new DateTimeZone('America/Sao_Paulo'));
?>
<details class="my-3">
    <summary>Ver histórico</summary>
    <h2 class="h5 mt-3" id="historico-cadastros-titulo">Comparação detalhada arquivada</h2>
    <p class="text-muted mb-1">Relatório de <?= $dataHistoricoIvb->format('d/m/Y H:i') ?> (Brasília) · Lote <code><?= $textoParametroIvb($historicoIvb['lote']) ?></code></p>
    <p class="mb-2"><strong><?= $novosIvb ?> a incluir</strong> · <?= $existentesIvb ?> já existentes no auxiliar<?php if ($historicoIvb['comparado']): ?>, sendo <?= $divergentesIvb ?> com diferenças e <?= $existentesIvb - $divergentesIvb ?> sem diferenças nos campos comparados<?php endif; ?>.</p>
    <div class="table-responsive"><table class="table table-sm align-middle">
        <thead><tr><th scope="col">Cadastro</th><th scope="col">A incluir</th><th scope="col">Existentes no auxiliar</th>
            <?php if ($historicoIvb['comparado']): ?><th scope="col">Com diferenças</th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($historicoIvb['tabelas'] as $t => $r):
            if (!$r['novos'] && !$r['existentes']) { continue; } ?>
            <tr><th scope="row"><?= $textoParametroIvb($t) ?></th>
                <td><?php if ($r['novos']): ?><details><summary><?= count($r['novos']) ?> · Ver códigos</summary>
                    <?= $textoParametroIvb(implode(', ', $r['novos'])) ?></details><?php else: ?>0<?php endif; ?></td>
                <td><?= (int)$r['existentes'] ?></td>
                <?php if ($historicoIvb['comparado']): ?><td><?php if ($r['diferentes']): ?>
                    <details><summary><?= count($r['diferentes']) ?> · Ver campos por código</summary>
                        <ul class="mb-0"><?php foreach ($r['diferentes'] as $item): ?>
                            <li><strong><?= $textoParametroIvb((string)$item['chave']) ?></strong>: <?= $textoParametroIvb(implode(', ', $item['campos'])) ?></li>
                        <?php endforeach; ?></ul>
                    </details><?php else: ?>0<?php endif; ?></td><?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</details>
