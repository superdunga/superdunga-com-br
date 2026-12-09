<?php
ini_set('display_errors', '0');
require_once __DIR__ . '/ivb_producao_canal.php';

function ivbProducaoResponder(int $codigo, array $corpo): void
{
    http_response_code($codigo);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($corpo);
}

$empresa = ivbEmpresaDoConector($_GET);
$acao = $_GET['acao'] ?? '';
$vendas = in_array($acao, ['conferir_vendas', 'retirar_vendas', 'retirar_vendas_v2', 'etapa_previa_vendas', 'concluir_vendas'], true);
$https = in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true);
$hashVendas = $vendas ? ivbProducaoHashVendas($empresa) : false;
if (!$https || ($vendas ? !ivbProducaoCanalHex($hashVendas, 64)
    : ivbEmpresaEnv($empresa, 'IVB_PRODUCAO_CANAL') !== 'S')) {
    ivbProducaoResponder(404, ['erro' => 'Canal desabilitado.']);
    return;
}
$token = (string)($_SERVER['HTTP_X_IVB_PRODUCAO_TOKEN'] ?? '');
$lado = $vendas ? (ivbProducaoCanalHex($token, 64) && hash_equals($hashVendas, hash('sha256', $token)) ? 'vendas' : null)
    : ivbProducaoCanalLado($token, [
    'principal' => ivbEmpresaEnv($empresa, 'IVB_PRODUCAO_PRINCIPAL_SHA256'),
    'auxiliar' => ivbEmpresaEnv($empresa, 'IVB_PRODUCAO_AUXILIAR_SHA256'),
]);
if ($lado === null) {
    ivbProducaoResponder(403, ['erro' => 'Acesso negado.']);
    return;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    ivbProducaoResponder(405, ['erro' => 'Metodo nao permitido.']);
    return;
}
try {
    if ($acao === 'conferir_vendas') {
        ivbProducaoResponder(200, ['ok' => true, 'empresa' => $empresa, 'fila_consultada' => false]);
        return;
    }
    if ($vendas) {
        require_once __DIR__ . '/ivb_vendas_fila.php';
        if (!ivbVendasAtivo($empresa)) {
            ivbProducaoResponder(403, ['erro' => 'Canal de vendas indisponivel.']);
            return;
        }
        if ($acao === 'retirar_vendas') {
            // The former agent can still deliver an existing receipt, but cannot take new orders.
            $resposta = [200, ['pedido' => null]];
        } elseif ($acao === 'retirar_vendas_v2') {
            $cap = json_decode((string)file_get_contents('php://input', false, null, 0, 256), true);
            $resposta = ivbVendasFila(static function (&$estado) use ($cap): array {
                if (is_array($cap) && (isset($cap['cancel_ack']) ||
                    (($cap['cancelar'] ?? false) === true && ($estado['pedidos'][$estado['ativo'] ?? '']['situacao'] ?? '') === 'cancelamento solicitado'))) {
                    return ivbVendasCancelarCanal($estado, $cap);
                }
                $suporta = is_array($cap) && ($cap['retomar_reserva'] ?? false) === true;
                $id = $suporta ? ($cap['conflito_no_begin'] ?? null) : null;
                if (ivbProducaoCanalHex($id, 32) && ($estado['ativo'] ?? null) === $id
                    && ($estado['pedidos'][$id]['situacao'] ?? null) === 'conferencia') {
                    $estado['pedidos'][$id]['conflito_no_begin'] = true;
                }
                $role = $suporta ? ($cap['role_antes_insert'] ?? null) : null;
                if (ivbProducaoCanalHex($role, 32) && ($estado['ativo'] ?? null) === $role
                    && ($estado['pedidos'][$role]['situacao'] ?? null) === 'conferencia') {
                    $estado['pedidos'][$role]['role_antes_insert'] = true;
                }
                return ivbVendasRetirar($estado, $suporta, $role, ($cap['por_numero'] ?? false) === true);
            }, $empresa);
        } else {
            $raw = file_get_contents('php://input', false, null, 0, IVB_PRODUCAO_CANAL_LIMITE + 1);
            $recibo = is_string($raw) && strlen($raw) <= IVB_PRODUCAO_CANAL_LIMITE ? json_decode($raw, true) : null;
            $resposta = is_array($recibo) ? ivbVendasFila(static function (&$estado) use ($recibo, $acao): array {
                return $acao === 'etapa_previa_vendas' ? ivbVendasRegistrarEtapa($estado, $recibo)
                    : ivbVendasConcluir($estado, $recibo);
            }, $empresa) : [400, ['erro' => 'Comprovante invalido.']];
        }
    } elseif ($acao === 'retirar') {
        $resposta = ivbProducaoCanalTransacao(static function (&$estado) use ($lado) {
            return ivbProducaoCanalRetirar($estado, $lado);
        }, $empresa);
    } elseif ($acao === 'confirmar') {
        $raw = file_get_contents('php://input', false, null, 0, IVB_PRODUCAO_CANAL_LIMITE + 1);
        $recibo = is_string($raw) && strlen($raw) <= IVB_PRODUCAO_CANAL_LIMITE ? json_decode($raw, true) : null;
        $resposta = is_array($recibo) ? ivbProducaoCanalTransacao(static function (&$estado) use ($lado, $recibo) {
            return ivbProducaoCanalConfirmar($estado, $lado, $recibo);
        }, $empresa) : [400, ['erro' => 'Comprovante invalido.']];
    } else {
        $resposta = [400, ['erro' => 'Acao invalida.']];
    }
    ivbProducaoResponder(...$resposta);
} catch (Throwable $e) {
    error_log('IVB producao canal: ' . get_class($e));
    ivbProducaoResponder(503, ['erro' => 'Canal indisponivel.']);
}
