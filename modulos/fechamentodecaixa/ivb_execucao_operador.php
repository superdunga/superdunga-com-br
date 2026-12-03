<?php
require_once __DIR__ . '/ivb_previa_fila.php';
require_once __DIR__ . '/ivb_execucao_fila.php';
require_once __DIR__ . '/ivb_acesso.php';

function ivbExecucaoOperador(int $empresa, array $secoes, int $usuario, string $csrf): void
{
    if (!isset($secoes['vendas'])) {
        ivbPreviaResponder(403, ['erro' => 'Acesso negado.']);
        return;
    }
    if (!ivbExecucaoDisponivel($empresa)) {
        ivbPreviaResponder(404, ['erro' => 'Servico indisponivel.']);
        return;
    }
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            if ($csrf === '' || !hash_equals($csrf, (string)($_SERVER['HTTP_X_IVB_CSRF'] ?? ''))) {
                ivbPreviaResponder(403, ['erro' => 'Sessao invalida. Atualize a pagina.']);
                return;
            }
            $dados = ivbExecucaoLerCorpo();
            if (($dados['tipo'] ?? null) === 'integrar' && !ivbExecucaoIntegrarDisponivel($empresa)) {
                ivbPreviaResponder(409, ['erro' => 'Integracao direta indisponivel no agente de homologacao.']);
                return;
            }
            $r = $dados === null ? [400, ['erro' => 'Comando invalido.']]
                : ivbExecucaoFila(static function (&$estado) use ($usuario, $dados): array {
                    return ivbExecucaoPedir($estado, $usuario, $dados);
                }, $empresa);
        } elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
            && (!isset($_GET['id']) || ivbExecucaoId($_GET['id']))) {
            $r = ivbExecucaoFila(static function ($estado) use ($usuario): array {
                return ivbExecucaoStatus($estado, $usuario, $_GET['id'] ?? null);
            }, $empresa);
        } else {
            $r = [400, ['erro' => 'Requisicao invalida.']];
        }
        ivbPreviaResponder(...$r);
    } catch (Throwable $e) {
        error_log('IVB homologacao operador: ' . get_class($e));
        ivbPreviaResponder(503, ['erro' => 'Fila de homologacao indisponivel.']);
    }
}
