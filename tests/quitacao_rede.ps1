param($Base,$Pin,$Hash,$Teste)
& {
    $ErrorActionPreference='Stop'
    if ($Teste) {
        if($Base -notlike 'https://127.0.0.1:*'){throw 'Endereco de teste invalido'}
        $rsa=[Security.Cryptography.RSA]::Create()
        $rsa.ImportFromPem([IO.File]::ReadAllText($Teste))
        $exe=$env:SD_PY
    } else {
        if ($env:COMPUTERNAME -ne 'SRVARM' -or !$sdQ){throw 'Use a janela com a chave no SRVARM'}
        $rsa=$sdQ
        $exe=(Get-Command python.exe).Source
    }
    $src=@'
import hashlib,ssl,http.client,json,time,secrets,sys,tempfile,zipfile,subprocess
from pathlib import Path
from urllib.parse import urlsplit
base,pin,sha=sys.argv[1:]
addr=urlsplit(base)
pem=ssl.get_server_certificate((addr.hostname,addr.port),timeout=12)
if hashlib.sha256(ssl.PEM_cert_to_DER_cert(pem)).hexdigest()!=pin:
    raise RuntimeError('Certificado divergente')
ctx=ssl.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
ctx.load_verify_locations(cadata=pem)
con=http.client.HTTPSConnection(addr.hostname,addr.port,context=ctx,timeout=90)
msg=json.dumps(dict(canal='quitacao-srvarm-homologacao-v1',empresa=1,acao='listar',
    fase='pacote',sha=hashlib.sha256(b'{}').hexdigest(),nonce=secrets.token_hex(16),
    ts=int(time.time())),separators=(',',':'))
import base64
print('ASSINAR '+base64.b64encode(msg.encode()).decode(),flush=True)
sig=input()
con.request('POST','/pacote',body=b'{}',headers={'X-Lab':msg,'X-SD-Quitacao':sig})
r=con.getresponse()
if r.status!=200: raise RuntimeError('HTTP '+str(r.status))
with tempfile.TemporaryDirectory(prefix='sdq-lab-') as d:
    raiz=Path(d)
    arq=raiz/'pacote.zip'
    h=hashlib.sha256()
    with arq.open('xb') as f:
        while bloco:=r.read(1048576):
            h.update(bloco)
            f.write(bloco)
            if f.tell()%33554432==0: print('MB',f.tell()//1048576,flush=True)
    con.close()
    if h.hexdigest()!=sha: raise RuntimeError('Pacote divergente')
    print('Pacote conferido',flush=True)
    with zipfile.ZipFile(arq) as z: z.extractall(raiz)
    (raiz/'lab.crt').write_text(pem)
    subprocess.run([sys.executable,'-I','-S','-B','-u','-c',
        'import sys,runpy;sys.path.insert(0,sys.argv.pop(1));runpy.run_path("cliente.py",run_name="__main__")',
        d,base],cwd=d,check=True)
print('Copia temporaria removida')
'@
    $b=[Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($src))
    $p=New-Object Diagnostics.Process
    $p.StartInfo.FileName=$exe
    $p.StartInfo.Arguments="-I -S -B -u -c `"exec(__import__('base64').b64decode('$b'))`" $Base $Pin $Hash"
    $p.StartInfo.UseShellExecute=$false
    $p.StartInfo.RedirectStandardInput=$true
    $p.StartInfo.RedirectStandardOutput=$true
    [void]$p.Start()
    try {
        while($null -ne ($line=$p.StandardOutput.ReadLine())){
            if($line.StartsWith('ASSINAR ')){
                $data=[Convert]::FromBase64String($line.Substring(8))
                $msg=[Text.Encoding]::UTF8.GetString($data)|ConvertFrom-Json
                if($msg.canal -ne 'quitacao-srvarm-homologacao-v1' -or $msg.empresa -ne 1 -or $msg.acao -notin 'listar','retirar','conflito','gravado'){throw 'Pedido inesperado'}
                $s=$rsa.SignData($data,[Security.Cryptography.HashAlgorithmName]::SHA256,[Security.Cryptography.RSASignaturePadding]::Pkcs1)
                $p.StandardInput.WriteLine([Convert]::ToBase64String($s))
                $p.StandardInput.Flush()
            } else {Write-Host $line}
        }
        $p.WaitForExit()
        if($p.ExitCode){throw 'Ensaio incompleto'}
    } finally {$p.StandardInput.Close();$p.Dispose()}
}
