<?php
// Called with the active lot locked, inside the same transaction as the final receipt.
function ivbCadReceberParte(PDO $db, int $empresa, string $id, array $req)
{
    $hash=$req['hash']??null; $bytes=$req['bytes']??null; $partes=$req['partes']??null;
    if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D',$hash) ||
        !is_int($bytes) || $bytes<1 || $bytes>6*1024*1024 ||
        !is_int($partes) || $partes<1 || $partes>128 || ($req['ok']??null)!==true ||
        array_key_exists('plano',$req)) { throw new InvalidArgumentException('Manifesto invalido.'); }
    $q=$db->prepare('SELECT assinatura,tamanho,partes FROM ivb_cadastros_partes WHERE empresa=? AND lote=? AND indice>=0 LIMIT 1');
    $q->execute([$empresa,$id]); $m=$q->fetch(PDO::FETCH_ASSOC);
    if ($m && ($m['assinatura']!==$hash || (int)$m['tamanho']!==$bytes || (int)$m['partes']!==$partes)) {
        throw new DomainException('Manifesto conflitante.');
    }
    if ($req['envio']==='parte_v1') {
        $i=$req['indice']??null; $s=$req['trecho']??null;
        if (!is_int($i) || $i<0 || $i>=$partes || !is_string($s) || $s==='' || strlen($s)>750*1024) {
            throw new InvalidArgumentException('Parte invalida.');
        }
        $q=$db->prepare('SELECT trecho FROM ivb_cadastros_partes WHERE empresa=? AND lote=? AND indice=?');
        $q->execute([$empresa,$id,$i]); $anterior=$q->fetchColumn();
        if ($anterior!==false) {
            if ($anterior!==$s) { throw new DomainException('Parte conflitante.'); }
        } else {
            $q=$db->prepare('SELECT SUM(LENGTH(trecho)) FROM ivb_cadastros_partes WHERE empresa=? AND lote=? AND indice>=0');
            $q->execute([$empresa,$id]);
            if ((int)$q->fetchColumn()+strlen($s)>$bytes) { throw new DomainException('Tamanho conflitante.'); }
            $db->prepare('INSERT INTO ivb_cadastros_partes (empresa,lote,indice,assinatura,tamanho,partes,trecho) VALUES(?,?,?,?,?,?,?)')
                ->execute([$empresa,$id,$i,$hash,$bytes,$partes,$s]);
        }
        return null;
    }
    if ($req['envio']!=='concluir_v1') { throw new InvalidArgumentException('Envio invalido.'); }
    $q=$db->prepare('SELECT indice,trecho FROM ivb_cadastros_partes WHERE empresa=? AND lote=? AND indice>=0 ORDER BY indice');
    $q->execute([$empresa,$id]); $plano=''; $i=0;
    while ($p=$q->fetch(PDO::FETCH_ASSOC)) {
        if ((int)$p['indice']!==$i++) { throw new DomainException('Plano incompleto.'); }
        $plano.=$p['trecho'];
    }
    if ($i!==$partes || strlen($plano)!==$bytes || !hash_equals($hash,hash('sha256',$plano))) {
        throw new DomainException('Plano incompleto ou divergente.');
    }
    return $plano;
}
