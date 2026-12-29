<?php
$base = sys_get_temp_dir() . '/ivb-multi-' . bin2hex(random_bytes(8));
if (!mkdir($base, 0700)) { throw new RuntimeException('Falha ao isolar o teste.'); }
try {
    $site = $base . '/public_html/superdunga';
    $mod = $site . '/modulos/fechamentodecaixa';
    mkdir($mod, 0700, true);
    mkdir($site . '/config');
    // SQLite em processo unico: apenas a clausula de bloqueio MySQL nao se aplica.
    file_put_contents($site . '/config/conexao.php', <<<'PHP'
<?php
$pdo_master = new class('sqlite::memory:') extends PDO {
    #[\ReturnTypeWillChange]
    public function prepare($query, $options = []) {
        return parent::prepare(str_replace(' FOR UPDATE', '', $query), $options);
    }
};
$pdo_master->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo_master->exec('CREATE TABLE ivb_vendas_fila(empresa INTEGER PRIMARY KEY, estado TEXT)');
$pdo_master->exec('CREATE TABLE ivb_vendas_pedidos(ordem INTEGER PRIMARY KEY, empresa INTEGER, pedido TEXT, dados TEXT, UNIQUE(empresa,pedido))');
PHP
    );
    foreach (['acesso','parametros','configuracao','previa_fila','previa_compartilhada',
              'conector_prontidao','producao_canal','vendas_mysql','vendas_fila'] as $nome) {
        $arquivo = '/ivb_' . $nome . '.php';
        copy(__DIR__ . '/../modulos/fechamentodecaixa' . $arquivo, $mod . $arquivo);
    }
    foreach (['configuracao','previa_fila','conector_prontidao','vendas_fila'] as $nome) {
        require_once $mod . '/ivb_' . $nome . '.php';
    }

    function ivbConfere($esperado, $obtido): void
    {
        if ($esperado !== $obtido) {
            throw new RuntimeException(var_export([$esperado, $obtido], true));
        }
    }

    putenv('IVB_EMPRESAS_HABILITADAS');
    ivbConfere(false, ivbEmpresaHabilitada(5));
    putenv('IVB_EMPRESAS_HABILITADAS=1,5');
    ivbConfere(true, ivbEmpresaHabilitada(5));
    ivbConfere(true, ivbOperadoresHabilitados(1));
    putenv('IVB_E5_OPERADORES');
    ivbConfere(false, ivbOperadoresHabilitados(5));
    putenv('IVB_E5_OPERADORES=S');
    ivbConfere(true, ivbOperadoresHabilitados(5));
    ivbConfere(0, ivbEmpresaDoConector(['empresa' => ['1', '5']]));
    ivbConfere(0, ivbEmpresaDoConector(['empresa' => '../1']));
    ivbConfere(1, ivbEmpresaDoConector([]));
    ivbConfere(5, ivbEmpresaDoConector(['empresa' => '5']));
    ivbConfere('', ivbConfigPadroes(ivbConfigDefinicao(5)['ivb'])['BancoOrigem']);
    ivbConfere('', ivbConfigPadroes(ivbConfigDefinicao(5)['ivb'])['EmpDestino']);
    $padroes5 = ivbConfigPadroes(ivbConfigDefinicao(5)['ivb']);
    $config5 = array_replace($padroes5, ['BancoOrigem' => 'principal-local', 'BancoDestino' => 'auxiliar-local',
        'EmpOrigem' => '3', 'EmpDestino' => '4']);
    ivbConfere(false, ivbConfigConexoesConferem(5, $config5, $padroes5));
    foreach (['BancoOrigem', 'BancoDestino', 'EmpOrigem', 'EmpDestino'] as $parametro) {
        putenv('IVB_E5_' . strtoupper($parametro) . '=' . $config5[$parametro]);
    }
    ivbConfere(true, ivbConfigConexoesConferem(5, $config5, $padroes5));
    ivbConfere(false, ivbConfigConexoesConferem(5, array_replace($config5, ['EmpDestino' => '3']), $padroes5));

    $token1 = str_repeat('a', 64);
    $token5 = str_repeat('b', 64);
    $outro = str_repeat('c', 64);
    putenv('IVB_CONECTOR_PRINCIPAL_SHA256=' . hash('sha256', $token1));
    putenv('IVB_E5_CONECTOR_PRINCIPAL_SHA256=' . hash('sha256', $token5));
    ivbConfere(null, ivbConectorLado($token1, ivbEmpresaEnv(5, 'IVB_CONECTOR_PRINCIPAL_SHA256'), hash('sha256', $outro)));
    ivbConfere('principal', ivbConectorLado($token5, ivbEmpresaEnv(5, 'IVB_CONECTOR_PRINCIPAL_SHA256'), hash('sha256', $outro)));
    ivbConfere(false, ivbEmpresaEnv(5, 'IVB_PRODUCAO_AUXILIAR_SHA256'));

    $_SERVER['DOCUMENT_ROOT'] = $site;
    mkdir($base . '/legado');
    mkdir($base . '/ivb/empresa-5/previa', 0700, true);
    mkdir($base . '/ivb/empresa-5/producao');
    mkdir($base . '/ivb/empresa-5/vendas');
    putenv('IVB_EMPRESAS_DIR=' . $base . '/ivb');
    putenv('IVB_PREVIA_DIR=' . $base . '/legado');
    putenv('IVB_PRODUCAO_CANAL_DIR=' . $base . '/legado');
    $_SERVER['HTTPS'] = 'on';
    putenv('IVB_E5_VENDAS_TOKEN_SHA256=' . hash('sha256', $token5));
    ivbConfere(false, ivbVendasAtivo(5));
    touch($base . '/ivb/empresa-5/vendas/manual.habilitado');
    ivbConfere(true, ivbVendasAtivo(5));
    ivbConfere(false, ivbVendasAtivo(2));
    $pedido5 = str_repeat('a', 32);
    ivbVendasFila(static function (&$estado) use ($pedido5) {
        ivbConfere([], $estado['pedidos']);
        ivbConfere(null, $estado['ativo'] ?? null);
        ivbConfere(null, $estado['ativo_previa'] ?? null);
        $fuso = new DateTimeZone('America/Sao_Paulo');
        $hoje = (new DateTimeImmutable('today', $fuso))->format('Y-m-d');
        ivbConfere(202, ivbVendasPedir($estado, 9, $pedido5, $hoje, $hoje,
            ['DataInicialVendas' => $hoje, 'IntegraAuto' => 'N', 'EmpOrigem' => '3', 'EmpDestino' => '4'])[0]);
        return [];
    }, 5);
    ivbConfere(false, is_file($base . '/legado/vendas-manuais.json'));
    ivbConfere('sqlite', $pdo_master->getAttribute(PDO::ATTR_DRIVER_NAME));
    ivbVendaImportarEstado($pdo_master, 1, []);
    ivbVendasFila(static function (&$estado) {
        ivbConfere([], $estado['pedidos']);
        ivbConfere(null, ivbVendasRetirar($estado)[1]['pedido']);
        return [];
    }, 1);
    ivbVendasFila(static function (&$estado) use ($pedido5) {
        ivbConfere($pedido5, ivbVendasRetirar($estado)[1]['pedido']['id']);
        return [];
    }, 5);
    foreach ([1, 5] as $id) {
        $ids[$id] = ivbPreviaFila(static function (&$estado, $agora, &$alterar) use ($id) {
            return ivbPreviaPedir($estado, $agora, $alterar, 9, [], $id);
        }, $id)[1]['id'];
        ivbPreviaFila(static function (&$estado, $agora, &$alterar) {
            return ivbPreviaRetirar($estado, $alterar);
        }, $id);
    }
    ivbConfere(404, ivbPreviaFila(static function ($estado) use ($ids) {
        return ivbPreviaStatus($estado, 9, $ids[1]);
    }, 5)[0]);
    ivbConfere(422, ivbPreviaFila(static function (&$estado, $agora, &$alterar) use ($ids) {
        return ivbPreviaConcluir($estado, $agora, $alterar, ['id' => $ids[5],
            'previa' => ['empresa' => 1, 'formato' => 'superdunga-ivb-cadastros-v1']]);
    }, 5)[0]);
    foreach ([1, 5] as $id) {
        ivbProducaoCanalTransacao(static function (&$estado) use ($id) {
            $plano = ['empresa' => $id, 'automatico' => false, 'fase' => 'cadastros',
                'lote' => str_repeat('f', 32), 'tentativa' => str_repeat('d', 32), 'plano' => str_repeat('e', 64)];
            ivbConfere(201, ivbProducaoCanalAgendar($estado, $plano, $id)[0]);
            foreach (['auxiliar', 'principal'] as $lado) {
                $pedido = ivbProducaoCanalRetirar($estado, $lado)[1]['pedido'];
                ivbConfere($id, $pedido['empresa']);
                $recibo = array_intersect_key($pedido, array_flip(['lado', 'lote', 'tentativa', 'plano']))
                    + ['situacao' => 'confirmado', 'prova' => str_repeat('f', 64)];
                if ($id !== 1) {
                    ivbConfere(422, ivbProducaoCanalConfirmar($estado, $lado, $recibo)[0]);
                    $recibo['empresa'] = $id;
                }
                ivbConfere(200, ivbProducaoCanalConfirmar($estado, $lado, $recibo)[0]);
            }
            return [];
        }, $id);
        ivbProducaoCanalTransacao(static function ($estado) use ($id) {
            ivbConfere([$id], array_column($estado['historico'], 'empresa'));
            return [];
        }, $id);
    }
    putenv('IVB_PREVIA_DIR=' . $base . '/ivb/empresa-5/previa');
    try {
        ivbPreviaDiretorio(1);
        throw new LogicException('Fila legada aceitou outra empresa.');
    } catch (RuntimeException $e) {
        ivbConfere('Diretorio legado invade o espaco multiempresa.', $e->getMessage());
    }
} finally {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST) as $arquivo) {
        if ($arquivo->isDir()) {
            rmdir($arquivo->getPathname());
        } else {
            unlink($arquivo->getPathname());
        }
    }
    rmdir($base);
}
echo "IVB: isolamento multiempresa validado.\n";
