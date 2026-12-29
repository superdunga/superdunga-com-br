<?php
require_once __DIR__ . '/ivb_producao_canal.php';
require_once __DIR__ . '/ivb_vendas_mysql.php';

function ivbVendasAtivo(int $empresa): bool
{
    if (!in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true)
        || !ivbProducaoCanalHex(ivbProducaoHashVendas($empresa), 64)) {
        return false;
    }
    if ($empresa === 1) {
        $marcador = ivbProducaoCaminhoPrivadoVendas('ivb-vendas-e1/manual.habilitado');
        return $marcador !== false && is_file($marcador);
    }
    $dir = ivbProducaoPastaVendas($empresa);
    return $dir !== false && !is_link($dir . '/manual.habilitado') && is_file($dir . '/manual.habilitado');
}

function ivbVendasFila(callable $operacao, int $empresa): array
{
    if (!ivbEmpresaHabilitada($empresa)) { throw new RuntimeException('Empresa IVB desabilitada.'); }
    global $pdo_master;
    require_once __DIR__ . '/../../config/conexao.php';
    ivbVendaGarantirMigracao($pdo_master, $empresa);
    return ivbVendaEstadoMysql($pdo_master, $empresa, $operacao);
}

function ivbVendasDataValida($data, DateTimeZone $fuso): bool
{
    if (!is_string($data) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $data)) {
        return false;
    }
    $convertida = DateTimeImmutable::createFromFormat('!Y-m-d', $data, $fuso);
    return $convertida !== false && $convertida->format('Y-m-d') === $data;
}

function ivbVendasMinutoValido($data, DateTimeZone $fuso): bool
{
    if (!is_string($data) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}$/D', $data)) {
        return false;
    }
    $convertida = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $data, $fuso);
    return $convertida !== false && $convertida->format('Y-m-d\TH:i') === $data;
}

function ivbVendasMotivoPermiteSubstituto($motivo): bool
{
    return in_array($motivo, ['saldo_insuficiente', 'saldo_indisponivel', 'produto_ausente', 'unidade_incompativel',
        'substituto_ausente', 'ajuste_quantidade_invalido', 'ajuste_quantidade_indisponivel'], true);
}

function ivbVendasOpcoesRevisao(array $pendencias): Generator
{
    foreach ($pendencias as $pendencia) {
        yield $pendencia;
        foreach ($pendencia['outros_produtos'] ?? [] as $produto) {
            yield ['origem' => $pendencia['origem']] + $produto;
        }
    }
}

const IVB_PRIORIDADES_SUGESTAO = [
    'mesmo_grupo_ncm_faixa_preco' => '1ª · Mesmo grupo, NCM e faixa de preço',
    'mesmo_ncm_faixa_preco' => '2ª · Mesmo NCM e faixa de preço',
    'mesmo_ncm_com_saldo' => '3ª · Mesmo NCM, sem limite de grupo ou preço',
    'qualquer_grupo_com_saldo' => '4ª · Demais produtos com saldo',
];

function ivbVendasSugestoesNovas(array $resultado, array $trocas, string $cm = '', string $tipo = ''): array
{
    $origens = [];
    if ($cm !== '') {
        foreach ($resultado['previa_recebimentos'] ?? [] as $grupo) {
            if ((string)(int)$grupo['cm'] === $cm) {
                $origens[$grupo['origem']] = true;
            }
        }
    }
    $existentes = [];
    foreach ($trocas as $troca) {
        $existentes[$troca['origem']][$troca['produto']] = true;
    }
    $novas = [];
    foreach (ivbVendasOpcoesRevisao($resultado['pendencias'] ?? []) as $p) {
        $origem = $p['origem'] ?? null;
        $produto = $p['produto'] ?? null;
        $codigo = $p['sugestao']['codigo'] ?? null;
        if (!is_int($origem) || $origem < 1 || !is_string($produto) || !preg_match('/^[0-9]{6}$/D', $produto)
            || !is_string($codigo) || !preg_match('/^[0-9]{6}$/D', $codigo) || $codigo === $produto
            || !ivbVendasMotivoPermiteSubstituto($p['motivo'] ?? null) || isset($existentes[$origem][$produto])) {
            continue;
        }
        if ($cm !== '' && !isset($origens[$origem])) continue;
        if ($tipo !== '' && ($p['sugestao']['criterio'] ?? null) !== $tipo) continue;
        $novas[] = ['origem' => $origem, 'produto' => $produto, 'codigo' => $codigo];
        $existentes[$origem][$produto] = true;
    }
    return $novas;
}

function ivbVendasPedir(array &$estado, int $usuario, string $id, string $inicio, string $fim, array $config,
    array $revisao = [], string $modo = 'previa', $marcadas = [], $numero = null): array
{
    $fuso = new DateTimeZone('America/Sao_Paulo');
    $minimo = $config['DataInicialVendas'] ?? null;
    if ($numero !== null) {
        if ($modo !== 'previa' || $revisao || !is_string($numero)
            || !preg_match('/^[1-9][0-9]{0,9}$/D', $numero) || (int)$numero > 2147483647) {
            return [422, ['erro' => 'Informe um número de venda válido do principal.']];
        }
        $inicio = (string)$minimo . 'T00:00';
        $fim = (new DateTimeImmutable('today', $fuso))->format('Y-m-d') . 'T23:59';
        $config['VendaPrincipal'] = (int)$numero;
    }
    $porSelecao = ($revisao['aceitar_todas'] ?? null) === 'selecionadas';
    $aceitarTodas = $porSelecao || ($revisao['aceitar_todas'] ?? null) === '1';
    if ($usuario < 1 || !in_array($modo, ['previa', 'gravar'], true)
        || ($aceitarTodas && $modo !== 'previa')
        || !ivbProducaoCanalHex($id, 32) || !ivbVendasDataValida($minimo, $fuso)
        || ($config['IntegraAuto'] ?? '') !== 'N') {
        return [422, ['erro' => 'Pedido ou configuração de vendas inválido.']];
    }
    $comHorario = ivbVendasMinutoValido($inicio, $fuso) && ivbVendasMinutoValido($fim, $fuso);
    $inicioDia = substr($inicio, 0, 10);
    $fimDia = substr($fim, 0, 10);
    if ((!$comHorario && (!ivbVendasDataValida($inicio, $fuso) || !ivbVendasDataValida($fim, $fuso)))
        || $inicioDia < $minimo || $fim < $inicio || $fimDia > (new DateTimeImmutable('today', $fuso))->format('Y-m-d')) {
        return [422, ['erro' => 'Informe um intervalo válido, a partir da data inicial configurada e até hoje.']];
    }
    $config['DataInicialVendas'] = $inicioDia;
    if ($comHorario) {
        $config['HoraInicialVendas'] = substr($inicio, 11);
    }
    if (isset($estado['pedidos'][$id])) {
        return [409, ['erro' => 'Identificador já utilizado.']];
    }
    $ativo = $estado['ativo'] ?? null;
    $emConferencia = $ativo !== null && ($estado['pedidos'][$ativo]['situacao'] ?? '') === 'conferencia';
    if (($estado['ativo_previa'] ?? null) !== null || ($ativo !== null && ($modo === 'gravar' || !$emConferencia))
        || count(array_diff_key($estado['pedidos'] ?? [], $estado['historico_oculto'] ?? [])) >= 128) {
        return [409, ['erro' => 'Há um lote em andamento ou aguardando conferência.']];
    }
    $trocas = [];
    $ajuste = null;
    $revisaoSolicitada = null;
    $excluidas = [];
    $selecionadas = [];
    if ($revisao) {
        $anterior = end($estado['pedidos']);
        if (isset($anterior['config']['VendaPrincipal'])) {
            // Restore the server-side scope of the approved preview on every review or send.
            unset($config['HoraInicialVendas']);
            $config['VendaPrincipal'] = $anterior['config']['VendaPrincipal'];
            if ($comHorario) { $config['HoraInicialVendas'] = substr($inicio, 11); }
        }
        if (!$anterior || isset($estado['historico_oculto'][$anterior['id']]) || $anterior['operador'] !== $usuario || $anterior['situacao'] !== 'concluido'
            || $anterior['id'] !== ($revisao['lote'] ?? null) || $anterior['fim'] !== $fim
            || $anterior['config'] !== $config || ($anterior['modo'] ?? '') !== 'previa'
            || !isset($anterior['resultado']['previa_vendas'])) {
            return [422, ['erro' => 'A prévia mudou. Consulte as vendas novamente.']];
        }
        $trocas = $anterior['trocas'];
        $visiveis = array_flip(array_column($anterior['resultado']['previa_vendas'], 'origem'));
        $ids = array_intersect($anterior['excluidas'] ?? [], array_keys($visiveis));
        if (isset($revisao['excluidas'])) {
            $json = $revisao['excluidas'];
            $ids = is_string($json) ? json_decode($json) : null;
            if (!is_array($ids) || count($ids) > count($visiveis)) {
                return [422, ['erro' => 'Lista de exclusões inválida.']];
            }
        }
        foreach ($ids as $origem) {
            if (!is_int($origem) || !isset($visiveis[$origem])) {
                return [422, ['erro' => 'Venda fora da prévia.']];
            }
            $excluidas[$origem] = true;
        }
    }
    if ($modo === 'gravar') {
        if (!$revisao || !is_array($marcadas) || count($marcadas) < 1 || count($marcadas) > 100) {
            return [422, ['erro' => 'Selecione de 1 a 100 vendas aptas na prévia.']];
        }
        $aptas = array_column($anterior['resultado']['previa_vendas'], 'hash', 'origem');
        $vistas = [];
        foreach ($marcadas as $venda) {
            if (!is_string($venda) || !preg_match('/^[1-9][0-9]{0,9}$/D', $venda) || isset($vistas[$venda])
                || isset($excluidas[$venda]) || !ivbProducaoCanalHex($aptas[$venda] ?? null, 64)) {
                return [422, ['erro' => 'A seleção contém vendas fora da lista de aptas.']];
            }
            $vistas[$venda] = true;
            $selecionadas[] = ['origem' => (int)$venda, 'hash' => $aptas[$venda]];
        }
        $trocas = array_values(array_filter($trocas, static function ($troca) use ($vistas) {
            return isset($vistas[$troca['origem']]);
        }));
    } elseif ($aceitarTodas) {
        $cm = $revisao['cm_sugestoes'] ?? '';
        if (!is_string($cm)) return [422, ['erro' => 'CM inválido.']];
        $tipo = $revisao['tipo_sugestao'] ?? '';
        if (!is_string($tipo) || ($tipo !== '' && !isset(IVB_PRIORIDADES_SUGESTAO[$tipo]))) {
            return [422, ['erro' => 'Tipo de sugestão inválido.']];
        }
        $novas = ivbVendasSugestoesNovas($anterior['resultado'], $trocas, $cm, $tipo);
        $aceitas = null;
        if ($porSelecao) {
            $json = $revisao['vendas_sugestoes'] ?? null;
            $ids = is_string($json) ? json_decode($json) : null;
            $permitidas = array_flip(array_column($novas, 'origem'));
            if (!is_array($ids) || !$ids || count($ids) > count($permitidas)) {
                return [422, ['erro' => 'Selecione vendas com sugestões.']];
            }
            $aceitas = [];
            foreach ($ids as $origem) {
                if (!is_int($origem) || !isset($permitidas[$origem], $visiveis[$origem])
                    || isset($excluidas[$origem]) || isset($aceitas[$origem])) {
                    return [422, ['erro' => 'Seleção de sugestões inválida para esta prévia e CM.']];
                }
                $aceitas[$origem] = true;
            }
        }
        $novas = array_values(array_filter($novas, static function ($nova) use ($excluidas, $aceitas) {
            return !isset($excluidas[$nova['origem']]) && ($aceitas === null || isset($aceitas[$nova['origem']]));
        }));
        if (!$novas || count($trocas) + count($novas) > 100) {
            return [422, ['erro' => !$novas ? 'Não há novas sugestões nesta prévia.'
                : 'O limite é de 100 substituições por prévia. Consulte um intervalo menor.']];
        }
        $trocas = array_merge($trocas, $novas);
        $revisaoSolicitada = ['previa' => $anterior['id'], 'total_sugestoes' => count($novas)];
    } elseif ($revisao) {
        if (!is_string($revisao['substituto'] ?? null) || !preg_match('/^[0-9]{6}$/D', $revisao['substituto'])) {
            return [422, ['erro' => 'Código do substituto inválido.']];
        }
        $encontrou = false;
        foreach (ivbVendasOpcoesRevisao($anterior['resultado']['pendencias'] ?? []) as $p) {
            if (isset($excluidas[$p['origem']])) continue;
            if (is_int($p['origem'] ?? null) && (string)$p['origem'] === ($revisao['origem'] ?? null)
                && isset($p['produto']) && $p['produto'] !== $revisao['substituto']
                && (!isset($revisao['produto']) || $p['produto'] === $revisao['produto'])
                && ivbVendasMotivoPermiteSubstituto($p['motivo'] ?? null)) {
                $troca = ['origem' => $p['origem'], 'produto' => $p['produto'], 'codigo' => $revisao['substituto']];
                $quantidades = $revisao['quantidades_auxiliares'] ?? [];
                if (!is_array($quantidades) || count($quantidades) > 100) {
                    return [422, ['erro' => 'Quantidades do auxiliar inválidas.']];
                }
                $quantidades = array_filter($quantidades, static function ($q) { return $q !== ''; });
                if ($quantidades) {
                    $originais = array_column($p['itens_ajustaveis'] ?? [], 'quantidade', 'item');
                    if (array_diff_key($originais, $quantidades) || array_diff_key($quantidades, $originais)) {
                        return [422, ['erro' => 'O ajuste só aceita as quantidades dos itens fracionados indicados.']];
                    }
                    foreach ($quantidades as $q) {
                        if (!is_string($q) || !preg_match('/^[1-9][0-9]{0,8}$/D', $q)) {
                            return [422, ['erro' => 'Informe uma quantidade inteira positiva para cada item.']];
                        }
                    }
                    $troca['quantidades_auxiliares'] = $quantidades;
                    $ajuste = $troca + ['quantidades_originais' => $originais];
                }
                $trocas = array_values(array_filter($trocas, static function ($t) use ($troca) {
                    return $t['origem'] !== $troca['origem'] || $t['produto'] !== $troca['produto'];
                }));
                $trocas[] = $troca;
                $revisaoSolicitada = $troca + ['previa' => $anterior['id']];
                $encontrou = true;
                break;
            }
        }
        if (!$encontrou || count($trocas) > 100) { return [422, ['erro' => 'Venda não está pendente de produto ou limite de ajustes excedido.']]; }
    }
    $estado['pedidos'][$id] = ['id' => $id, 'operador' => $usuario, 'fim' => $fim,
        'config' => $config, 'trocas' => $trocas, 'modo' => $modo, 'selecionadas' => $selecionadas, 'situacao' => 'pendente'];
    if ($modo === 'gravar') {
        $estado['pedidos'][$id]['aptas_fora_do_envio'] = count(array_filter($aptas)) - count($selecionadas);
    }
    if ($ajuste !== null) { $estado['pedidos'][$id]['ajuste_solicitado'] = $ajuste; }
    if ($revisaoSolicitada !== null) { $estado['pedidos'][$id]['revisao_solicitada'] = $revisaoSolicitada; }
    if ($modo === 'previa' && $excluidas) { $estado['pedidos'][$id]['excluidas'] = array_keys($excluidas); }
    $estado['ativo'] = $ativo;
    $estado[$modo === 'previa' ? 'ativo_previa' : 'ativo'] = $id;
    return [202, ['id' => $id]];
}

function ivbVendasPreviaOperador(array $estado, int $usuario, $id): ?array
{
    return ivbVendasPedidoStatusOperador($estado, $usuario, $id, 'previa');
}

function ivbVendasPedidoStatusOperador(array $estado, int $usuario, $id, string $modo): ?array
{
    if (!ivbProducaoCanalHex($id, 32) || isset($estado['historico_oculto'][$id])) { return null; }
    $pedido = $estado['pedidos'][$id] ?? [];
    if (($pedido['operador'] ?? null) !== $usuario || ($pedido['modo'] ?? null) !== $modo) {
        return null;
    }
    return $pedido;
}

function ivbVendasPlanejamentoRetomavel(array $p, int $usuario, string $perfil): bool
{
    $r = $p['resultado'] ?? [];
    $rel = $r['relatorio'] ?? [];
    return strtoupper($perfil) === 'MASTER' && $usuario > 0 && ($p['operador'] ?? null) === $usuario
        && ($p['modo'] ?? null) === 'gravar' && ($p['situacao'] ?? null) === 'conferencia'
        && !isset($p['retomado_por']) && !isset($p['retomada_de'])
        && ($r['situacao'] ?? null) === 'conferencia' && ($r['integradas'] ?? null) === 0
        && ($r['pendencias'] ?? null) === [] && ($rel['etapa'] ?? null) === 'planejamento'
        && array_key_exists('aptas', $rel) && $rel['aptas'] === null
        && array_key_exists('vendas_confirmadas_auxiliar', $rel) && $rel['vendas_confirmadas_auxiliar'] === null
        && is_array($p['selecionadas'] ?? null) && count($p['selecionadas']) >= 1
        && count($p['selecionadas']) <= 100 && ($rel['selecionadas'] ?? null) === count($p['selecionadas'])
        && is_array($p['trocas'] ?? null) && ivbVendasRelatorioValido($r);
}

function ivbVendasRetomar(array &$estado, int $usuario, string $perfil, $original, string $novo, array $config): array
{
    $bloqueio = [409, ['erro' => 'Retomada indisponível: a fila ou a aprovação original mudou.']];
    if (!ivbProducaoCanalHex($original, 32) || !ivbProducaoCanalHex($novo, 32)
        || ($estado['ativo'] ?? null) !== $original || ($estado['ativo_previa'] ?? null) !== null
        || isset($estado['historico_oculto'][$original]) || isset($estado['pedidos'][$novo])
        || count(array_diff_key($estado['pedidos'] ?? [], $estado['historico_oculto'] ?? [])) >= 128) { return $bloqueio; }
    $copia = $estado;
    $p = array_pop($copia['pedidos']);
    $mesmo = is_array($p) && ivbVendasRetomavelRole($p, $usuario, $perfil);
    $reserva = is_array($p) && ivbVendasConferirReserva($p, $usuario, $perfil);
    if (!is_array($p) || ($p['id'] ?? null) !== $original || (!$mesmo && !$reserva && !ivbVendasPlanejamentoRetomavel($p, $usuario, $perfil))) {
        return $bloqueio;
    }
    foreach ($copia['pedidos'] as $anterior) {
        if (in_array($anterior['situacao'] ?? '', ['pendente', 'executando'], true)) { return $bloqueio; }
    }
    // Rebuild through the original approval checks; never remove the failed request from actual history.
    if ($reserva && isset($p['retomada_de'])) {
        $pai = array_pop($copia['pedidos']);
        if (!is_array($pai) || ($pai['id'] ?? null) !== $p['retomada_de']
            || ($pai['retomado_por'] ?? null) !== $original) { return $bloqueio; }
        foreach (['selecionadas', 'trocas', 'config', 'fim', 'operador', 'modo'] as $campo) {
            if ($pai[$campo] !== $p[$campo]) { return $bloqueio; }
        }
    }
    $previa = end($copia['pedidos']);
    if (!$previa || ($previa['modo'] ?? '') !== 'previa') { return $bloqueio; }
    $inicio = $p['config']['DataInicialVendas'] . (isset($p['config']['HoraInicialVendas']) ? 'T' . $p['config']['HoraInicialVendas'] : '');
    $copia['ativo'] = null;
    $res = ivbVendasPedir($copia, $usuario, $novo, $inicio, $p['fim'], $config, ['lote' => $previa['id']],
        'gravar', array_map('strval', array_column($p['selecionadas'], 'origem')));
    if ($res[0] !== 202) { return $bloqueio; }
    $n = $copia['pedidos'][$novo];
    foreach (['selecionadas', 'trocas', 'config', 'fim', 'operador', 'modo'] as $campo) {
        if ($n[$campo] !== $p[$campo]) { return $bloqueio; }
    }
    if ($mesmo) {
        $atual = &$estado['pedidos'][$original];
        $atual['resultado_anterior_role'] = $atual['resultado'];
        unset($atual['resultado'], $atual['hash_recibo']);
        $atual['situacao'] = 'pendente';
        $atual['reserva_de'] = $original;
        $atual['retomada_em_utc'] = gmdate('c');
        return [202, ['id' => $original]];
    }
    $estado['pedidos'][$original]['retomado_por'] = $novo;
    $estado['pedidos'][$novo] = $n + ['retomada_de' => $original, 'retomada_em_utc' => gmdate('c')];
    if ($reserva) { $estado['pedidos'][$novo]['reserva_de'] = $original; }
    $estado['ativo'] = $novo;
    return $res;
}

function ivbVendasCancelar(array &$e, $id, int $usuario, string $perfil): array
{
    $p = $e['pedidos'][$id] ?? [];
    if (strtoupper($perfil) !== 'MASTER' || $usuario <= 0) { return [403, ['erro'=>'Apenas Master pode cancelar.']]; }
    if (($e['ativo'] ?? null) !== $id || ($p['modo'] ?? '') !== 'gravar' || ($p['situacao'] ?? '') !== 'conferencia'
        || ($p['resultado']['integradas'] ?? null) !== 0 || !empty($p['resultado']['relatorio']['vendas_confirmadas_auxiliar'])) {
        return [409, ['erro'=>'Envio em andamento, confirmado ou fora de conferência.']];
    }
    $e['pedidos'][$id]['situacao'] = 'cancelamento solicitado';
    $e['pedidos'][$id]['cancelamento'] = ['operador'=>$usuario,'em'=>gmdate('c'),'token'=>bin2hex(random_bytes(16))];
    return [202, ['id'=>$id]];
}

function ivbVendasCancelarCanal(array &$e, array $cap): array
{
    $id = $e['ativo'] ?? null;
    $p = $e['pedidos'][$id] ?? [];
    $vazio = [200, ['pedido'=>null]];
    if (($p['situacao'] ?? '') !== 'cancelamento solicitado') { return $vazio; }
    $token = $p['cancelamento']['token'];
    if (isset($cap['cancel_ack'])) {
        if ($cap['cancel_ack'] !== $token) { return $vazio; }
        $ok = ($cap['ok'] ?? false) === true;
        $e['pedidos'][$id]['situacao'] = $ok ? 'encerrado sem envio' : 'conferencia';
        $e['pedidos'][$id]['cancelamento']['confirmado'] = $ok;
        $e['pedidos'][$id]['cancelamento']['resposta_em'] = gmdate('c');
        if ($ok) { $e['ativo'] = null; }
        return $vazio;
    }
    $ids = array_column($p['selecionadas'], 'origem');
    $permitidos = [$id];
    foreach ($e['pedidos'] as $anterior) {
        if (($anterior['modo'] ?? '') === 'gravar' && ($anterior['situacao'] ?? '') === 'encerrado sem envio'
            && $anterior['selecionadas'] === $p['selecionadas'] && $anterior['trocas'] === $p['trocas']) {
            $permitidos[] = $anterior['id'];
        }
    }
    return [200, ['pedido'=>null,'cancelar'=>['id'=>$id,'token'=>$token,'vendas'=>$ids,'permitidos'=>$permitidos]]];
}

function ivbVendasRevisaoOperador(array $estado, int $usuario, $id): ?array
{
    $pedido = ivbVendasPreviaOperador($estado, $usuario, $id);
    return isset($pedido['revisao_solicitada']) ? $pedido : null;
}

function ivbVendasEtapasPrevia(): array
{
    return [
        'recebida' => 'Pedido recebido pelo agente',
        'conexao_principal' => 'Conectando ao Firebird principal',
        'conexao_auxiliar' => 'Conectando ao Firebird auxiliar',
        'coleta' => 'Buscando vendas e recebimentos no principal',
        'estoque' => 'Conferindo produtos e estoque no auxiliar',
        'relatorio' => 'Montando o relatório da prévia',
    ];
}

function ivbVendasEstadoPrevia(array $pedido): array
{
    $situacao = $pedido['situacao'] ?? null;
    $ultima = ivbVendasEtapasPrevia()[$pedido['etapa_previa'] ?? ''] ?? null;
    return [
        'aguardando' => in_array($situacao, ['pendente', 'executando'], true),
        'etapa' => $situacao === 'pendente' ? 'Na fila, aguardando o agente' : $ultima,
        'selo' => ['pendente' => 'Na fila', 'executando' => 'Em execução'][$situacao] ?? null,
    ];
}

function ivbVendasRegistrarEtapa(array &$estado, array $aviso): array
{
    $id = $aviso['id'] ?? null;
    $etapa = $aviso['etapa'] ?? null;
    $ordem = array_keys(ivbVendasEtapasPrevia());
    $posicao = array_search($etapa, $ordem, true);
    if (count($aviso) !== 2 || !ivbProducaoCanalHex($id, 32) || $posicao === false || $posicao === 0) {
        return [422, ['erro' => 'Etapa de prévia inválida.']];
    }
    $pedido = $estado['pedidos'][$id] ?? [];
    if (($estado['ativo_previa'] ?? null) !== $id || ($pedido['modo'] ?? null) !== 'previa'
        || ($pedido['situacao'] ?? null) !== 'executando') {
        return [409, ['erro' => 'Prévia não está em execução.']];
    }
    $ultima = array_search($pedido['etapa_previa'] ?? 'recebida', $ordem, true);
    if ($ultima === false || $posicao > $ultima) {
        $estado['pedidos'][$id]['etapa_previa'] = $etapa;
    }
    return [200, ['ok' => true]];
}

function ivbVendasConferirReserva(array $p, int $usuario, string $perfil): bool
{
    $r = $p['resultado'] ?? [];
    $rel = $r['relatorio'] ?? [];
    $q = is_array($p['selecionadas'] ?? null) ? count($p['selecionadas']) : 0;
    // The receipt alone cannot prove absence of writes. Only the new agent may claim
    // this request, and only after checking its local BEGIN error, journal and both banks can it write.
    return strtoupper($perfil) === 'MASTER' && $usuario > 0 && ($p['operador'] ?? null) === $usuario
        && ($p['modo'] ?? null) === 'gravar' && ($p['situacao'] ?? null) === 'conferencia'
        && ($p['conflito_no_begin'] ?? false) === true && !isset($p['reserva_de'])
        && !isset($p['retomado_por']) && $q >= 1 && $q <= 100
        && ($r['situacao'] ?? null) === 'conferencia' && ($r['integradas'] ?? null) === 0
        && ($r['pendencias'] ?? null) === [] && ($rel['etapa'] ?? null) === 'gravacao_auxiliar'
        && ($rel['selecionadas'] ?? null) === $q && ($rel['aptas'] ?? null) === $q
        && array_key_exists('vendas_confirmadas_auxiliar', $rel) && $rel['vendas_confirmadas_auxiliar'] === null
        && is_array($p['trocas'] ?? null) && ivbVendasRelatorioValido($r);
}

function ivbVendasRetomavelRole(array $p, int $usuario, string $perfil): bool
{
    if (($p['role_antes_insert'] ?? false) !== true || isset($p['resultado_anterior_role'])) { return false; }
    $p['conflito_no_begin'] = true;
    return ivbVendasConferirReserva($p, $usuario, $perfil);
}

function ivbVendasRetirar(array &$estado, $confereReserva = false, $provaRole = null, $porNumero = false): array
{
    $id = $estado['ativo_previa'] ?? $estado['ativo'] ?? null;
    if ($id === null || ($estado['pedidos'][$id]['situacao'] ?? '') !== 'pendente'
        || !in_array($estado['pedidos'][$id]['modo'] ?? null, ['previa', 'gravar'], true)) {
        return [200, ['pedido' => null]];
    }
    $pedido = $estado['pedidos'][$id];
    if (isset($pedido['config']['VendaPrincipal']) && !$porNumero) { return [200, ['pedido' => null]]; }
    if (isset($pedido['resultado_anterior_role']) && $provaRole !== $id) { return [200, ['pedido' => null]]; }
    if (isset($pedido['reserva_de']) && $confereReserva !== true) { return [200, ['pedido' => null]]; }
    $estado['pedidos'][$id]['situacao'] = 'executando';
    if ($pedido['modo'] === 'previa') {
        $estado['pedidos'][$id]['etapa_previa'] = 'recebida';
    }
    return [200, ['pedido' => array_intersect_key($pedido, array_flip(['id', 'fim', 'config', 'trocas', 'modo', 'selecionadas', 'reserva_de']))]];
}

function ivbVendasRelatorioValido(array $resultado): bool
{
    if (!array_key_exists('relatorio', $resultado)) {
        return true; // Recibos de agentes anteriores.
    }
    $r = $resultado['relatorio'];
    if (!is_array($r) || array_diff_key($r, array_flip(['etapa', 'selecionadas', 'aptas',
            'vendas_confirmadas_auxiliar', 'grupos_recebimento', 'vendas_com_recebimento']))
        || !in_array($r['etapa'] ?? null, ['coleta', 'planejamento', 'preparacao_gravacao',
            'gravacao_auxiliar', 'marcacao_principal', 'concluido', 'somente_leitura'], true)) {
        return false;
    }
    foreach (['selecionadas', 'aptas', 'vendas_confirmadas_auxiliar'] as $campo) {
        if (!array_key_exists($campo, $r)) { return false; }
    }
    $selecionadas = $r['selecionadas'];
    $aptas = $r['aptas'];
    $confirmadas = $r['vendas_confirmadas_auxiliar'];
    if (array_key_exists('grupos_recebimento', $r) || array_key_exists('vendas_com_recebimento', $r)) {
        $grupos = $r['grupos_recebimento'] ?? null;
        $vendas = $r['vendas_com_recebimento'] ?? null;
        if (!is_int($grupos) || !is_int($vendas) || $vendas < 0 || $grupos < $vendas
            || (is_int($selecionadas) && $vendas < $selecionadas)) {
            return false;
        }
    }
    if (($selecionadas !== null && (!is_int($selecionadas) || $selecionadas < 0))
        || ($aptas !== null && (!is_int($aptas) || $aptas < 0 || $selecionadas === null
            || $aptas + count($resultado['pendencias']) !== $selecionadas))) {
        return false;
    }
    $etapaConfirmada = in_array($r['etapa'], ['marcacao_principal', 'concluido'], true);
    if ($r['etapa'] === 'somente_leitura') {
        return $resultado['situacao'] === 'concluido' && $resultado['integradas'] === 0 && $confirmadas === [];
    }
    if ($etapaConfirmada) {
        if (!is_array($confirmadas) || count($confirmadas) !== $aptas || count($confirmadas) > 100
            || array_values($confirmadas) !== $confirmadas) { return false; }
        foreach ($confirmadas as $venda) {
            if (!is_int($venda) || $venda < 1) { return false; }
        }
        if (count(array_unique($confirmadas)) !== count($confirmadas)) { return false; }
    } elseif ($confirmadas !== null) {
        return false;
    }
    return $resultado['situacao'] === 'concluido'
        ? $r['etapa'] === 'concluido' && $resultado['integradas'] === count($confirmadas)
        : $r['etapa'] !== 'concluido' && $resultado['integradas'] === 0;
}

function ivbVendasConcluir(array &$estado, array $recibo): array
{
    $id = $recibo['id'] ?? null;
    $resultado = $recibo['resultado'] ?? null;
    if (!ivbProducaoCanalHex($id, 32) || !is_array($resultado)
        || !in_array($resultado['situacao'] ?? '', ['concluido', 'conferencia'], true)
        || !is_int($resultado['integradas'] ?? null) || $resultado['integradas'] < 0 || $resultado['integradas'] > 100
        || !is_array($resultado['pendencias'] ?? null) || !ivbVendasRelatorioValido($resultado)) {
        return [422, ['erro' => 'Resultado inválido.']];
    }
    $pedido = $estado['pedidos'][$id] ?? [];
    if (isset($pedido['resultado_anterior_role']) && ($recibo['tentativa_role'] ?? null) !== 2) {
        return $pedido['resultado_anterior_role'] === $resultado ? [200, ['ok' => true]]
            : [409, ['erro' => 'Tentativa incorreta.']];
    }
    if (isset($pedido['resultado'])) {
        $igual = isset($pedido['hash_recibo']) ? hash_equals($pedido['hash_recibo'], hash('sha256', serialize($resultado)))
            : $pedido['resultado'] === $resultado;
        return $igual ? [200, ['ok' => true]] : [409, ['erro' => 'Recibo divergente.']];
    }
    $modo = $pedido['modo'] ?? null;
    $slot = $modo === 'previa' && ($estado['ativo_previa'] ?? null) === $id ? 'ativo_previa' : 'ativo';
    if (($estado[$slot] ?? null) !== $id || ($pedido['situacao'] ?? '') !== 'executando') {
        return [409, ['erro' => 'Pedido não retirado.']];
    }
    if ((isset($resultado['previa_vendas']) && ($modo !== 'previa' || !is_array($resultado['previa_vendas'])))
        || (isset($resultado['previa_recebimentos']) && ($modo !== 'previa' || !is_array($resultado['previa_recebimentos'])
            || count($resultado['previa_recebimentos']) !== ($resultado['relatorio']['grupos_recebimento'] ?? null)))
        || ($modo === 'previa' && ($resultado['integradas'] !== 0 || !empty($resultado['relatorio']['vendas_confirmadas_auxiliar'])))
        || (isset($resultado['revisar_previa']) && !in_array($resultado['revisar_previa'],
            ['intervalo_extenso', 'dados_alterados', 'consulta_falhou'], true))) {
        return [422, ['erro' => 'Recibo incompatível com a operação.']];
    }
    if (isset($resultado['previa_vendas'])) {
        foreach ($estado['pedidos'] as &$antigo) {
            if (isset($antigo['resultado']['previa_vendas'])) {
                $antigo['hash_recibo'] = hash('sha256', serialize($antigo['resultado']));
                unset($antigo['resultado']['previa_vendas'], $antigo['resultado']['previa_recebimentos'], $antigo['resultado']['pendencias']);
            }
        }
        unset($antigo);
    }
    $estado['pedidos'][$id]['resultado'] = $resultado;
    $estado['pedidos'][$id]['situacao'] = $resultado['situacao'];
    if ($resultado['situacao'] === 'concluido') {
        $estado[$slot] = null;
    }
    return [200, ['ok' => true]];
}
