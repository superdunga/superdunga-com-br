<?php
$raiz = sys_get_temp_dir() . '/ivb-vendas-' . bin2hex(random_bytes(8));
$site = $raiz . '/public_html/superdunga';
$mod = $site . '/modulos/fechamentodecaixa';
$privado = $raiz . '/.superdunga/secrets';
$fila = $privado . '/ivb-vendas-e1';
$marcador = $fila . '/manual.habilitado';
$hash = $privado . '/ivb-vendas-e1.sha256';
$codigo = str_repeat('a', 32);
$fontes = ['ivb_acesso.php', 'ivb_producao_canal.php', 'ivb_vendas_fila.php', 'ivb_configuracao.php', 'ivb_parametros.php',
    'ivb_vendas_mysql.php', 'ivb_vendas_manual_painel.php', 'ivb_vendas_previa.js'];

function conferirVendasManual($esperado, $real): void
{
    if ($esperado !== $real) { throw new RuntimeException(var_export([$esperado, $real], true)); }
}

mkdir($mod, 0700, true);
mkdir($fila, 0700, true);
try {
    mkdir($site . '/config');
    // Isolated PDO fixture: SQLite serializes this single-process test without FOR UPDATE.
    file_put_contents($site . '/config/conexao.php', <<<'PHP'
<?php
$pdo_master = new class('sqlite::memory:') extends PDO {
    public function prepare($query, $options = []) {
        return parent::prepare(str_replace(' FOR UPDATE', '', $query), $options);
    }
};
$pdo_master->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo_master->exec('CREATE TABLE ivb_vendas_fila(empresa INTEGER PRIMARY KEY, estado TEXT)');
$pdo_master->exec('CREATE TABLE ivb_vendas_pedidos(ordem INTEGER PRIMARY KEY,empresa INTEGER,pedido TEXT,dados TEXT,UNIQUE(empresa,pedido))');
$pdo_master->prepare('INSERT INTO ivb_vendas_fila VALUES(?,?)')->execute([1, '{"ativo":null,"ativo_previa":null}']);
PHP
    );
    foreach ($fontes as $nome) { copy(__DIR__ . '/../modulos/fechamentodecaixa/' . $nome, $mod . '/' . $nome); }
    require $mod . '/ivb_vendas_fila.php';
    $_SERVER['DOCUMENT_ROOT'] = $site;
    $_SERVER['HTTPS'] = 'on';
    putenv('IVB_EMPRESAS_HABILITADAS=1,2');
    putenv('IVB_PRODUCAO_CANAL=N');
    putenv('IVB_E1_PRODUCAO_CANAL=N');
    putenv('IVB_VENDAS_TOKEN_SHA256');
    putenv('IVB_E1_VENDAS_TOKEN_SHA256');
    file_put_contents($hash, str_repeat('f', 64));
    conferirVendasManual(false, ivbVendasAtivo(1));
    touch($marcador);
    conferirVendasManual(false, ivbVendasAtivo(2));
    conferirVendasManual(true, ivbVendasAtivo(1));
    conferirVendasManual(null, ivbSecaoRequisitada(['cadastros' => 'Cadastros'], [], ['integrar_vendas_manual' => $codigo]));
    conferirVendasManual('vendas', ivbSecaoRequisitada(['vendas' => 'Vendas'], ['secao' => 'vendas'], ['integrar_vendas_manual' => $codigo]));
    $hoje = new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo'));
    $fim = $hoje->format('Y-m-d');
    $inicio = $hoje->modify('-1 day')->format('Y-m-d');
    $minimo = $hoje->modify('-2 days')->format('Y-m-d');
    $config = ['IntegraAuto' => 'N', 'DataInicialVendas' => $minimo];
    $estado = [];
    foreach ([[$fim, $inicio], ['2026-02-30', $fim], [$hoje->modify('-3 days')->format('Y-m-d'), $fim],
              [$inicio, $hoje->modify('+1 day')->format('Y-m-d')]] as [$i, $f]) {
        conferirVendasManual(422, ivbVendasPedir($estado, 7, $codigo, $i, $f, $config)[0]);
        conferirVendasManual([], $estado);
    }
    $diaUnico = [];
    conferirVendasManual(202, ivbVendasPedir($diaUnico, 7, $codigo, $fim, $fim, $config)[0]);
    $estadoPorMinuto = [];
    foreach ([[$fim . 'T10:31', $fim . 'T10:30'], [$fim, $fim . 'T10:30'], [$fim . 'T25:00', $fim . 'T10:30']] as [$i, $f]) {
        conferirVendasManual(422, ivbVendasPedir($estadoPorMinuto, 7, $codigo, $i, $f, $config)[0]);
    }
    conferirVendasManual([], $estadoPorMinuto);
    conferirVendasManual(202, ivbVendasPedir($estadoPorMinuto, 7, $codigo, $fim . 'T10:30', $fim . 'T10:30', $config)[0]);
    conferirVendasManual('pendente', ivbVendasPreviaOperador($estadoPorMinuto, 7, $codigo)['situacao']);
    conferirVendasManual(['aguardando' => true, 'etapa' => 'Na fila, aguardando o agente', 'selo' => 'Na fila'],
        ivbVendasEstadoPrevia(ivbVendasPreviaOperador($estadoPorMinuto, 7, $codigo)));
    conferirVendasManual(null, ivbVendasPreviaOperador($estadoPorMinuto, 8, $codigo));
    conferirVendasManual(null, ivbVendasPreviaOperador($estadoPorMinuto, 7, [$codigo]));
    conferirVendasManual(null, ivbVendasRevisaoOperador($estadoPorMinuto, 7, $codigo));
    $pedidoPorMinuto = ivbVendasRetirar($estadoPorMinuto)[1]['pedido'];
    conferirVendasManual(['aguardando' => true, 'etapa' => 'Pedido recebido pelo agente', 'selo' => 'Em execução'],
        ivbVendasEstadoPrevia($estadoPorMinuto['pedidos'][$codigo]));
    conferirVendasManual(200, ivbVendasRegistrarEtapa($estadoPorMinuto, ['id' => $codigo, 'etapa' => 'coleta'])[0]);
    conferirVendasManual(200, ivbVendasRegistrarEtapa($estadoPorMinuto, ['id' => $codigo, 'etapa' => 'estoque'])[0]);
    conferirVendasManual(200, ivbVendasRegistrarEtapa($estadoPorMinuto, ['id' => $codigo, 'etapa' => 'coleta'])[0]);
    conferirVendasManual('Conferindo produtos e estoque no auxiliar',
        ivbVendasEstadoPrevia($estadoPorMinuto['pedidos'][$codigo])['etapa']);
    conferirVendasManual(422, ivbVendasRegistrarEtapa($estadoPorMinuto, ['id' => $codigo, 'etapa' => 'gravar'])[0]);
    conferirVendasManual($fim, $pedidoPorMinuto['config']['DataInicialVendas']);
    conferirVendasManual('10:30', $pedidoPorMinuto['config']['HoraInicialVendas']);
    conferirVendasManual($fim . 'T10:30', $pedidoPorMinuto['fim']);
    $reciboPorMinuto = ['id' => $codigo, 'resultado' => ['situacao' => 'concluido', 'integradas' => 0, 'pendencias' => [],
        'relatorio' => ['etapa' => 'somente_leitura', 'selecionadas' => 1, 'aptas' => 1, 'vendas_confirmadas_auxiliar' => []],
        'previa_vendas' => [['origem' => 41, 'hash' => str_repeat('a', 64), 'itens' => [], 'data_venda' => $fim . 'T10:30']]]];
    $estadoComFalha = $estadoPorMinuto;
    $reciboComFalha = $reciboPorMinuto;
    unset($reciboComFalha['resultado']['previa_vendas'], $reciboComFalha['resultado']['relatorio']);
    $reciboComFalha['resultado']['revisar_previa'] = 'consulta_falhou';
    conferirVendasManual(200, ivbVendasConcluir($estadoComFalha, $reciboComFalha)[0]);
    conferirVendasManual(['aguardando' => false, 'etapa' => 'Conferindo produtos e estoque no auxiliar', 'selo' => null],
        ivbVendasEstadoPrevia($estadoComFalha['pedidos'][$codigo]));
    conferirVendasManual(200, ivbVendasConcluir($estadoPorMinuto, $reciboPorMinuto)[0]);
    conferirVendasManual('concluido', ivbVendasPreviaOperador($estadoPorMinuto, 7, $codigo)['situacao']);
    conferirVendasManual(409, ivbVendasRegistrarEtapa($estadoPorMinuto, ['id' => $codigo, 'etapa' => 'relatorio'])[0]);
    $envioPorMinuto = str_repeat('e', 32);
    conferirVendasManual(422, ivbVendasPedir($estadoPorMinuto, 7, $envioPorMinuto, $fim . 'T10:29', $fim . 'T10:30',
        $config, ['lote' => $codigo], 'gravar', ['41'])[0]);
    conferirVendasManual(202, ivbVendasPedir($estadoPorMinuto, 7, $envioPorMinuto, $fim . 'T10:30', $fim . 'T10:30',
        $config, ['lote' => $codigo], 'gravar', ['41'])[0]);
    conferirVendasManual(null, ivbVendasPreviaOperador($estadoPorMinuto, 7, $envioPorMinuto));
    $pedidoEnvioStatus = ivbVendasPedidoStatusOperador($estadoPorMinuto, 7, $envioPorMinuto, 'gravar');
    conferirVendasManual(true, ivbVendasEstadoPrevia($pedidoEnvioStatus)['aguardando']);
    conferirVendasManual(null, ivbVendasPedidoStatusOperador($estadoPorMinuto, 8, $envioPorMinuto, 'gravar'));
    $pedidoEnvioStatus['situacao'] = 'concluido';
    conferirVendasManual(false, ivbVendasEstadoPrevia($pedidoEnvioStatus)['aguardando']);
    conferirVendasManual('10:30', ivbVendasRetirar($estadoPorMinuto)[1]['pedido']['config']['HoraInicialVendas']);
    $falhaPlano = ['id' => $envioPorMinuto, 'resultado' => ['situacao' => 'conferencia', 'integradas' => 0,
        'pendencias' => [], 'relatorio' => ['etapa' => 'planejamento', 'selecionadas' => 1, 'aptas' => null,
            'vendas_confirmadas_auxiliar' => null]]];
    conferirVendasManual(200, ivbVendasConcluir($estadoPorMinuto, $falhaPlano)[0]);
    $reenvio = str_repeat('9', 32);
    $retomar = static function (&$e, $u, $perfil, $c) use ($envioPorMinuto, $reenvio) {
        return ivbVendasRetomar($e, $u, $perfil, $envioPorMinuto, $reenvio, $c)[0];
    };
    $e = $estadoPorMinuto;
    conferirVendasManual(409, $retomar($e, 7, 'OPERADOR', $config));
    conferirVendasManual(409, $retomar($e, 8, 'MASTER', $config));
    conferirVendasManual(409, $retomar($e, 7, 'MASTER', $config + ['TiposReceb' => '3']));
    conferirVendasManual($estadoPorMinuto, $e);
    foreach (['gravacao_auxiliar', 'marcacao_principal', 'coleta', 'preparacao_gravacao'] as $etapa) {
        $e = $estadoPorMinuto;
        $e['pedidos'][$envioPorMinuto]['resultado']['relatorio']['etapa'] = $etapa;
        $antes = $e;
        conferirVendasManual(409, $retomar($e, 7, 'MASTER', $config));
        conferirVendasManual($antes, $e);
    }
    foreach (['hash', 'trocas', 'ocupado', 'pendencia', 'depois', 'retentativa'] as $caso) {
        $e = $estadoPorMinuto;
        if ($caso === 'hash') { $e['pedidos'][$codigo]['resultado']['previa_vendas'][0]['hash'] = str_repeat('2',64); }
        if ($caso === 'trocas') { $e['pedidos'][$envioPorMinuto]['trocas'][] = ['origem'=>41, 'produto'=>'000001', 'codigo'=>'000002']; }
        if ($caso === 'ocupado') { $e['ativo_previa'] = $codigo; }
        if ($caso === 'pendencia') { $e['pedidos'][$envioPorMinuto]['resultado']['pendencias'] = [['origem'=>41]]; }
        if ($caso === 'depois') { $e['pedidos']['outro'] = ['id'=>'outro', 'situacao'=>'pendente']; }
        if ($caso === 'retentativa') { $e['pedidos'][$envioPorMinuto]['retomada_de'] = $codigo; }
        $antes = $e;
        conferirVendasManual(409, $retomar($e, 7, 'MASTER', $config));
        conferirVendasManual($antes, $e);
    }
    $e = $estadoPorMinuto;
    conferirVendasManual(202, $retomar($e, 7, 'MASTER', $config));
    conferirVendasManual($falhaPlano['resultado'], $e['pedidos'][$envioPorMinuto]['resultado']);
    conferirVendasManual($reenvio, $e['pedidos'][$envioPorMinuto]['retomado_por']);
    conferirVendasManual($envioPorMinuto, $e['pedidos'][$reenvio]['retomada_de']);
    conferirVendasManual(409, $retomar($e, 7, 'MASTER', $config));
    $retirado = ivbVendasRetirar($e)[1]['pedido'];
    foreach (['config','modo','trocas','selecionadas','fim'] as $k) {
        conferirVendasManual($e['pedidos'][$envioPorMinuto][$k], $retirado[$k]);
    }
    conferirVendasManual(null, ivbVendasRetirar($e)[1]['pedido']);
    $falhaReserva = $falhaPlano;
    $falhaReserva['id'] = $reenvio;
    $falhaReserva['resultado']['relatorio']['etapa'] = 'gravacao_auxiliar';
    $falhaReserva['resultado']['relatorio']['aptas'] = 1;
    conferirVendasManual(200, ivbVendasConcluir($e, $falhaReserva)[0]);
    $reserva = str_repeat('8', 32);
    conferirVendasManual(409, ivbVendasRetomar($e, 7, 'MASTER', $reenvio, $reserva, $config)[0]);
    $e['pedidos'][$reenvio]['conflito_no_begin'] = true;
    conferirVendasManual(409, ivbVendasRetomar($e, 7, 'OPERADOR', $reenvio, $reserva, $config)[0]);
    conferirVendasManual(202, ivbVendasRetomar($e, 7, 'MASTER', $reenvio, $reserva, $config)[0]);
    conferirVendasManual(null, ivbVendasRetirar($e)[1]['pedido']);
    $entregaReserva = ivbVendasRetirar($e, true)[1]['pedido'];
    conferirVendasManual($reenvio, $entregaReserva['reserva_de']);
    foreach (['config','modo','trocas','selecionadas','fim'] as $k) {
        conferirVendasManual($retirado[$k], $entregaReserva[$k]);
    }
    $pedir = static function (&$estado) use ($codigo, $inicio, $fim, $config) {
        return ivbVendasPedir($estado, 7, $codigo, $inicio, $fim, $config);
    };
    conferirVendasManual(202, ivbVendasFila($pedir, 1)[0]);
    $legado = ['ativo' => $codigo, 'pedidos' => [$codigo => ['situacao' => 'pendente']]];
    conferirVendasManual([200, ['pedido' => null]], ivbVendasRetirar($legado));
    conferirVendasManual(409, ivbVendasFila($pedir, 1)[0]);
    $pedido = ivbVendasFila('ivbVendasRetirar', 1)[1]['pedido'];
    conferirVendasManual($codigo, $pedido['id']);
    conferirVendasManual($inicio, $pedido['config']['DataInicialVendas']);
    conferirVendasManual($fim, $pedido['fim']);
    conferirVendasManual('previa', $pedido['modo']);
    conferirVendasManual([], $pedido['selecionadas']);
    conferirVendasManual(null, ivbVendasFila('ivbVendasRetirar', 1)[1]['pedido']);
    $recibo = ['id' => $codigo, 'resultado' => ['situacao' => 'concluido', 'integradas' => 0,
        'pendencias' => [['origem' => 42, 'produto' => '000001', 'motivo' => 'saldo_insuficiente',
            'itens_ajustaveis' => [['item' => 1, 'quantidade' => '0.5'], ['item' => 2, 'quantidade' => '0.25']]]]]];
    $conferencia = $recibo['resultado'];
    $conferencia['situacao'] = 'conferencia';
    $conferencia['relatorio'] = ['etapa' => 'marcacao_principal', 'selecionadas' => 2, 'aptas' => 1,
        'vendas_confirmadas_auxiliar' => [41]];
    conferirVendasManual(true, ivbVendasRelatorioValido($conferencia));
    $conferencia['relatorio']['etapa'] = 'gravacao_auxiliar';
    conferirVendasManual(false, ivbVendasRelatorioValido($conferencia));
    $conferencia['relatorio']['vendas_confirmadas_auxiliar'] = null;
    conferirVendasManual(true, ivbVendasRelatorioValido($conferencia));
    $recibo['resultado']['relatorio'] = ['etapa' => 'somente_leitura', 'selecionadas' => 3, 'aptas' => 2,
        'vendas_confirmadas_auxiliar' => []];
    conferirVendasManual(true, ivbVendasRelatorioValido($recibo['resultado']));
    $recibo['resultado']['relatorio']['grupos_recebimento'] = 4;
    $recibo['resultado']['relatorio']['vendas_com_recebimento'] = 4;
    $invalido = $recibo['resultado'];
    unset($invalido['relatorio']['vendas_com_recebimento']);
    conferirVendasManual(false, ivbVendasRelatorioValido($invalido));
    $recibo['resultado']['previa_vendas'] = [
        ['origem' => 41, 'hash' => str_repeat('a', 64), 'itens' => []],
        ['origem' => 42, 'hash' => null, 'itens' => []],
        ['origem' => 43, 'hash' => str_repeat('c', 64), 'itens' => []],
    ];
    $recibo['resultado']['pendencias'][0]['outros_produtos'] = [
        ['produto' => '000008', 'motivo' => 'saldo_insuficiente', 'sugestao' => ['codigo' => '000009']],
    ];
    // Recover the queued receipt created before the agent included the group details.
    $concluir = static function (&$estado) use ($recibo) { return ivbVendasConcluir($estado, $recibo); };
    conferirVendasManual(200, ivbVendasFila($concluir, 1)[0]);
    conferirVendasManual(200, ivbVendasFila($concluir, 1)[0]);
    $comGrupos = $recibo;
    $comGrupos['resultado']['previa_recebimentos'] = array_fill(0, 4, ['origem' => 41, 'cm' => 2]);
    $executando = ['ativo' => null, 'ativo_previa' => $codigo, 'pedidos' => [
        $codigo => ['modo' => 'previa', 'situacao' => 'executando'],
    ]];
    conferirVendasManual(200, ivbVendasConcluir($executando, $comGrupos)[0]);
    conferirVendasManual($comGrupos['resultado']['previa_recebimentos'],
        $executando['pedidos'][$codigo]['resultado']['previa_recebimentos']);
    $revisao = ['lote' => $codigo, 'origem' => '42', 'substituto' => '000002', 'quantidades_auxiliares' => [1 => '1', 2 => '2']];
    $novo = str_repeat('b', 32);
    $copiaEstado = ivbVendasFila(static function (&$estado) { return $estado; }, 1);
    $estadoAceite = $copiaEstado;
    $previaAceite =& $estadoAceite['pedidos'][$codigo];
    $trocaManual = ['origem' => 42, 'produto' => '000001', 'codigo' => '000002', 'quantidades_auxiliares' => [1 => '1']];
    $previaAceite['trocas'] = [$trocaManual];
    $previaAceite['resultado']['pendencias'][0]['sugestao'] = ['codigo' => '000003'];
    $previaAceite['resultado']['pendencias'][0]['outros_produtos'][] = ['produto' => '000006', 'motivo' => 'produto_ausente'];
    $previaAceite['resultado']['pendencias'][] = ['origem' => 44, 'produto' => '000008', 'motivo' => 'produto_ausente',
        'sugestao' => ['codigo' => '000010']];
    unset($previaAceite);
    $aceite = ['lote' => $codigo, 'aceitar_todas' => '1', 'substituto' => '999999'];
    $porCm = $estadoAceite;
    $comExclusao = $estadoAceite;
    $comExclusao['pedidos'][$codigo]['resultado']['previa_recebimentos'] = [
        ['origem' => 42, 'cm' => 2], ['origem' => 44, 'cm' => 2]
    ];
    $filtro = $aceite + ['cm_sugestoes' => '2'];
    $selecao = $comExclusao;
    $marcar = ['lote' => $codigo, 'aceitar_todas' => 'selecionadas', 'cm_sugestoes' => '2'];
    foreach (['[]', '[999]', '[42,42]'] as $ids) {
        conferirVendasManual(422, ivbVendasPedir($selecao, 7, $novo, $inicio, $fim, $config, $marcar + ['vendas_sugestoes' => $ids])[0]);
    }
    $marcar['vendas_sugestoes'] = '[42]';
    $mista = $selecao;
    $mista['pedidos'][$codigo]['trocas'] = [];
    $mista['pedidos'][$codigo]['resultado']['pendencias'][0]['sugestao']['criterio'] = 'mesmo_ncm_faixa_preco';
    $mista['pedidos'][$codigo]['resultado']['pendencias'][0]['outros_produtos'][0]['sugestao']['criterio'] = 'mesmo_ncm_com_saldo';
    foreach (['sem', 'invalido', 'qualquer_grupo_com_saldo'] as $tipoTeste) {
        conferirVendasManual(422, ivbVendasPedir($mista, 7, $novo, $inicio, $fim, $config, $marcar + ['tipo_sugestao' => $tipoTeste])[0]);
    }
    conferirVendasManual(202, ivbVendasPedir($mista, 7, $novo, $inicio, $fim, $config, $marcar + ['tipo_sugestao' => 'mesmo_ncm_com_saldo'])[0]);
    conferirVendasManual([['origem' => 42, 'produto' => '000008', 'codigo' => '000009']], $mista['pedidos'][$novo]['trocas']);
    conferirVendasManual(422, ivbVendasPedir($selecao, 7, $novo, $inicio, $fim, $config, $marcar + ['excluidas' => '[42]'])[0]);
    conferirVendasManual(202, ivbVendasPedir($selecao, 7, $novo, $inicio, $fim, $config, $marcar)[0]);
    conferirVendasManual([$trocaManual, ['origem' => 42, 'produto' => '000008', 'codigo' => '000009']], $selecao['pedidos'][$novo]['trocas']);
    conferirVendasManual(null, $selecao['ativo']);
    conferirVendasManual(422, ivbVendasPedir($comExclusao, 7, $novo, $inicio, $fim, $config, $filtro + ['excluidas' => '[99999]'])[0]);
    conferirVendasManual(202, ivbVendasPedir($comExclusao, 7, $novo, $inicio, $fim, $config, $filtro + ['excluidas' => '[42]'])[0]);
    conferirVendasManual([42], $comExclusao['pedidos'][$novo]['excluidas']);
    conferirVendasManual([$trocaManual, ['origem' => 44, 'produto' => '000008', 'codigo' => '000010']],
        $comExclusao['pedidos'][$novo]['trocas']);
    conferirVendasManual(null, $comExclusao['ativo']);
    $porCm['pedidos'][$codigo]['resultado']['previa_recebimentos'] = [
        ['origem' => 42, 'cm' => 1], ['origem' => 44, 'cm' => 2, 'cms_somados' => [1, 2]]
    ];
    conferirVendasManual(422, ivbVendasPedir($porCm, 7, $novo, $inicio, $fim, $config, $aceite + ['cm_sugestoes' => '99'])[0]);
    conferirVendasManual(202, ivbVendasPedir($porCm, 7, $novo, $inicio, $fim, $config, $aceite + ['cm_sugestoes' => '2'])[0]);
    conferirVendasManual([$trocaManual, ['origem' => 44, 'produto' => '000008', 'codigo' => '000010']],
        $porCm['pedidos'][$novo]['trocas']);
    conferirVendasManual(422, ivbVendasPedir($estadoAceite, 8, $novo, $inicio, $fim, $config, $aceite)[0]);
    conferirVendasManual(422, ivbVendasPedir($estadoAceite, 7, $novo, $inicio, $fim, $config, $aceite, 'gravar', ['41'])[0]);
    $estadoSemSugestao = $estadoAceite;
    $estadoSemSugestao['pedidos'][$codigo]['resultado']['pendencias'] = [];
    conferirVendasManual(422, ivbVendasPedir($estadoSemSugestao, 7, $novo, $inicio, $fim, $config, $aceite)[0]);
    conferirVendasManual(202, ivbVendasPedir($estadoAceite, 7, $novo, $inicio, $fim, $config, $aceite)[0]);
    conferirVendasManual(null, $estadoAceite['ativo']);
    conferirVendasManual(['previa' => $codigo, 'total_sugestoes' => 2],
        ivbVendasRevisaoOperador($estadoAceite, 7, $novo)['revisao_solicitada']);
    $pedidoAceite = ivbVendasRetirar($estadoAceite)[1]['pedido'];
    conferirVendasManual('previa', $pedidoAceite['modo']);
    conferirVendasManual([], $pedidoAceite['selecionadas']);
    conferirVendasManual([$trocaManual, ['origem' => 42, 'produto' => '000008', 'codigo' => '000009'],
        ['origem' => 44, 'produto' => '000008', 'codigo' => '000010']], $pedidoAceite['trocas']);
    $outroProduto = ['lote' => $codigo, 'origem' => '42', 'produto' => '000008', 'substituto' => '000009'];
    $estadoOutroProduto = $copiaEstado;
    conferirVendasManual(422, ivbVendasPedir($estadoOutroProduto, 7, $novo, $inicio, $fim, $config,
        array_replace($outroProduto, ['produto' => '000099']))[0]);
    conferirVendasManual(202, ivbVendasPedir($estadoOutroProduto, 7, $novo, $inicio, $fim, $config, $outroProduto)[0]);
    $revisaoVisivel = ivbVendasRevisaoOperador($estadoOutroProduto, 7, $novo);
    conferirVendasManual('pendente', $revisaoVisivel['situacao']);
    conferirVendasManual(['origem' => 42, 'produto' => '000008', 'codigo' => '000009', 'previa' => $codigo],
        $revisaoVisivel['revisao_solicitada']);
    conferirVendasManual(null, ivbVendasRevisaoOperador($estadoOutroProduto, 8, $novo));
    $pedidoRevisao = ivbVendasRetirar($estadoOutroProduto)[1]['pedido'];
    conferirVendasManual([['origem' => 42, 'produto' => '000008', 'codigo' => '000009']], $pedidoRevisao['trocas']);
    conferirVendasManual('previa', $pedidoRevisao['modo']);
    conferirVendasManual(false, isset($pedidoRevisao['revisao_solicitada']));
    $revisado = $recibo;
    $revisado['id'] = $novo;
    $revisado['resultado']['pendencias'] = [];
    $revisado['resultado']['relatorio']['aptas'] = 3;
    $revisado['resultado']['previa_vendas'][1]['hash'] = str_repeat('d', 64);
    conferirVendasManual(200, ivbVendasConcluir($estadoOutroProduto, $revisado)[0]);
    $revisaoConcluida = ivbVendasRevisaoOperador($estadoOutroProduto, 7, $novo);
    conferirVendasManual('concluido', $revisaoConcluida['situacao']);
    conferirVendasManual(0, $revisaoConcluida['resultado']['integradas']);
    foreach ([[], ['42'], ['41', '41'], ['999']] as $invalidas) {
        conferirVendasManual(422, ivbVendasPedir($copiaEstado, 7, $novo, $inicio, $fim, $config, ['lote' => $codigo], 'gravar', $invalidas)[0]);
    }
    conferirVendasManual(422, ivbVendasPedir($copiaEstado, 8, $novo, $inicio, $fim, $config, ['lote' => $codigo], 'gravar', ['41'])[0]);
    conferirVendasManual(202, ivbVendasPedir($copiaEstado, 7, $novo, $inicio, $fim, $config, ['lote' => $codigo], 'gravar', ['41'])[0]);
    conferirVendasManual([['origem' => 41, 'hash' => str_repeat('a', 64)]], ivbVendasRetirar($copiaEstado)[1]['pedido']['selecionadas']);
    conferirVendasManual(1, $copiaEstado['pedidos'][$novo]['aptas_fora_do_envio']);
    $travado = ['ativo' => $codigo, 'pedidos' => [$codigo => ['situacao' => 'conferencia']]];
    conferirVendasManual(202, ivbVendasPedir($travado, 7, $novo, $inicio, $fim, $config)[0]);
    conferirVendasManual($novo, ivbVendasRetirar($travado)[1]['pedido']['id']);
    $reciboPrevia = array_replace($recibo, ['id' => $novo]);
    conferirVendasManual(200, ivbVendasConcluir($travado, $reciboPrevia)[0]);
    conferirVendasManual($codigo, $travado['ativo']);
    conferirVendasManual('conferencia', $travado['pedidos'][$codigo]['situacao']);
    conferirVendasManual(409, ivbVendasPedir($travado, 7, str_repeat('c', 32), $inicio, $fim, $config,
        ['lote' => $novo], 'gravar', ['41'])[0]);
    conferirVendasManual(422, ivbVendasFila(static function (&$estado) use ($novo, $minimo, $fim, $config, $revisao) {
        return ivbVendasPedir($estado, 7, $novo, $minimo, $fim, $config, $revisao);
    }, 1)[0]);
    foreach ([[1 => '1'], [1 => '0.5', 2 => '2'], [1 => '1', 2 => '2', 3 => '3']] as $qtd) {
        conferirVendasManual(422, ivbVendasFila(static function (&$estado) use ($novo, $inicio, $fim, $config, $revisao, $qtd) {
            return ivbVendasPedir($estado, 7, $novo, $inicio, $fim, $config, array_replace($revisao, ['quantidades_auxiliares' => $qtd]));
        }, 1)[0]);
    }
    conferirVendasManual(202, ivbVendasFila(static function (&$estado) use ($novo, $inicio, $fim, $config, $revisao) {
        return ivbVendasPedir($estado, 7, $novo, $inicio, $fim, $config, $revisao);
    }, 1)[0]);
    conferirVendasManual([1 => '1', 2 => '2'], ivbVendasFila('ivbVendasRetirar', 1)[1]['pedido']['trocas'][0]['quantidades_auxiliares']);

    $estadoTela = $estadoOutroProduto;
    $estadoTela['pedidos'][$novo]['revisao_solicitada'] = ['previa' => $codigo, 'total_sugestoes' => 2];
    $estadoTela['pedidos'][$novo]['resultado']['previa_vendas'][0]['data_venda'] = $inicio . 'T10:30';
    ivbVendasFila(static function (&$estado) use ($estadoTela): array { $estado = $estadoTela; return []; }, 1);
    $pdo_master->exec('CREATE TABLE fechamento_ivb_config (empresa_id INT, parametros TEXT)');
    $pdo_master->prepare('INSERT INTO fechamento_ivb_config VALUES (1, ?)')->execute([json_encode($config)]);
    $empresaId = 1;
    $usuarioIvb = 7;
    $_SESSION = ['ivb_previa_csrf' => 'fixture'];
    $_GET['revisao_venda'] = $novo;
    ob_start();
    require $mod . '/ivb_vendas_manual_painel.php';
    $tela = ob_get_clean();
    conferirVendasManual(true, strpos($tela, 'Prévia atual') !== false);
    conferirVendasManual(true, strpos($tela, 'Histórico de consultas e envios') !== false);
    conferirVendasManual(true, strpos($tela, 'Aptas (3)') !== false);
    conferirVendasManual(true, strpos($tela, 'Pendentes (0)') !== false);
    conferirVendasManual(true, strpos($tela, 'Sugestões revisadas. Nenhuma venda enviada.') !== false);
    conferirVendasManual(1, substr_count($tela, 'name="modo_vendas" value="gravar"'));
    conferirVendasManual(true, strpos($tela, '<details class="border-top pt-3 mb-3" >') !== false);
    conferirVendasManual(0, substr_count($tela, 'data-ivb-selo-previa'));
    $estadoTela['pedidos'][$novo]['situacao'] = 'executando';
    $estadoTela['ativo_previa'] = $novo;
    unset($estadoTela['pedidos'][$novo]['resultado']);
    ivbVendasFila(static function (&$estado) use ($estadoTela): array { $estado = $estadoTela; return []; }, 1);
    foreach ([true, false] as $mostrarRevisao) {
        if (!$mostrarRevisao) { unset($_GET['revisao_venda']); }
        ob_start();
        require $mod . '/ivb_vendas_manual_painel.php';
        $tela = ob_get_clean();
        conferirVendasManual(1, substr_count($tela, 'data-ivb-selo-previa>Em execução</span>'));
        conferirVendasManual(1, preg_match('/<span role="status" aria-live="polite"[^>]*data-ivb-situacao="[^"]+" data-ivb-selo-previa>Em execução<\/span>/', $tela));
        conferirVendasManual(1, substr_count($tela, 'data-ivb-etapa-previa'));
    }
    $estadoSugestoes = ['ativo' => null, 'pedidos' => [$codigo => $copiaEstado['pedidos'][$codigo]]];
    $res =& $estadoSugestoes['pedidos'][$codigo]['resultado'];
    $res['previa_vendas'][1]['itens'] = [['produto' => '000001'], ['produto' => '000008']];
    $res['pendencias'][0]['sugestao'] = [
        'codigo' => '000002', 'descricao' => 'Principal', 'saldo' => '10', 'criterio' => 'mesmo_grupo_faixa_preco',
        'alternativas' => [
            ['codigo' => '000003', 'descricao' => 'Alternativa', 'saldo' => '8', 'criterio' => 'qualquer_grupo_faixa_preco'],
            ['codigo' => '000004', 'descricao' => 'Alternativa', 'saldo' => '5', 'criterio' => 'qualquer_grupo_com_saldo'],
        ],
    ];
    $res['pendencias'][0]['outros_produtos'][0]['sugestao']['saldo'] = '2';
    unset($res);
    $pdo_master->exec('DELETE FROM ivb_vendas_pedidos');
    ivbVendasFila(static function (&$estado) use ($estadoSugestoes): array { $estado = $estadoSugestoes; return []; }, 1);
    ob_start();
    require $mod . '/ivb_vendas_manual_painel.php';
    $tela = ob_get_clean();
    foreach (['data-ivb-tipo', 'data-por-tipo', 'data-tipos=', 'Critério: Mesmo grupo e faixa de preço</small>', 'saldo 8 · Critério: Faixa de preço, sem exigir o mesmo grupo',
              'saldo 5 · Critério: Saldo suficiente, sem restrição de grupo ou preço',
              'Critério: Não identificado nesta prévia</small>'] as $texto) {
        if (strpos($tela, $texto) === false) { throw new RuntimeException('Critério ausente na tela: ' . $texto); }
    }
    unset($_SERVER['HTTPS']);
    conferirVendasManual(false, ivbVendasAtivo(1));
} finally {
    unlink($site . '/config/conexao.php');
    rmdir($site . '/config');
    foreach (array_merge([$marcador, $hash, $fila . '/vendas-manuais.lock', $fila . '/vendas-manuais.json'],
                         array_map(static function ($nome) use ($mod) { return $mod . '/' . $nome; }, $fontes)) as $arquivo) {
        if (is_file($arquivo)) { unlink($arquivo); }
    }
    foreach ([$fila, $privado, $raiz . '/.superdunga', $mod, dirname($mod), $site, dirname($site), $raiz] as $pasta) { rmdir($pasta); }
}
echo "IVB Vendas: ativacao manual, acesso e recibo idempotente conferidos.\n";
