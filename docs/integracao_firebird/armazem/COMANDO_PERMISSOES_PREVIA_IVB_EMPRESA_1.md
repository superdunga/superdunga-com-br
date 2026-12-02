# Aplicar somente leitura para a previa da empresa 1

Execute o mesmo bloco uma vez em cada servidor, escolhendo o lado indicado.
O ZIP `IVB-Permissoes-Previa-Cadastros-Empresa-1.zip` deve estar em Downloads
do respectivo servidor. O comando e para colar no PowerShell, nao e um
arquivo `.ps1` e nao muda a politica de execucao do Windows.

Antes de aplicar, confirme o perfil salvo e as permissoes herdadas conforme
o [roteiro](PERMISSOES_PREVIA_CADASTROS_IVB_EMPRESA_1.md). Troque as senhas
padrao das contas de leitura e escolha apenas as tabelas habilitadas.
Use a mesma lista nos dois servidores.

| Parametro habilitado | Tabelas |
| --- | --- |
| ImportProduto | EST002, EST003, EST017, EST004, EST021 |
| ImportTributacao | EST038 |
| ImportCFOP | EST018 |
| ImportClientes | CR002 |
| ImportFomaPagamento | REP003 |
| ImportCidade | REP004 |
| ImportFornecedor | CP003 |
| ImportVendedor | EST001 |
| ImportTPRecebimento | CR004 |
| ImportTPPagamento | CP002 |

```powershell
& {
    $ErrorActionPreference = 'Stop'
    $lado = (Read-Host 'Digite principal ou auxiliar').Trim().ToLowerInvariant()
    switch ($lado) {
        'principal' {
            if ($env:COMPUTERNAME -ine 'SRVARM') { throw 'Execute no SRVARM.' }
            $banco = 'C:\Adm_EmporioDunga\Data\ESTOQUE.FDB'
        }
        'auxiliar' {
            if ($env:COMPUTERNAME -ieq 'SRVARM') { throw 'Execute somente no auxiliar.' }
            $banco = 'C:\Administrativo\Data\ESTOQUE.FDB'
        }
        default { throw 'Lado invalido.' }
    }
    if (!(Test-Path -LiteralPath $banco -PathType Leaf)) { throw 'Banco esperado nao encontrado.' }

    $zip = Join-Path $env:USERPROFILE 'Downloads\IVB-Permissoes-Previa-Cadastros-Empresa-1.zip'
    $pasta = Join-Path $env:TEMP ('IVB-Permissoes-' + [guid]::NewGuid().ToString('N'))
    Expand-Archive -LiteralPath $zip -DestinationPath $pasta
    $arquivo = Join-Path $pasta "previa_ivb_cadastros_${lado}_empresa_1.sql"
    $sql = Get-Content -LiteralPath $arquivo -Raw
    $blocos = [regex]::new('(?ms)^CREATE VIEW SD_IVB_CAD_E1_(?<tabela>[A-Z0-9]+) AS\r?\n.*?^GRANT SELECT ON SD_IVB_CAD_E1_\k<tabela> TO ROLE [A-Z0-9_]+;\r?\n')
    $permitidas = @($blocos.Matches($sql) | ForEach-Object { $_.Groups['tabela'].Value })
    if ($permitidas.Count -ne 14) { throw 'Arquivo de permissoes invalido.' }
    $escolhidas = @((Read-Host 'Tabelas habilitadas, separadas por virgula').Split(',') |
        ForEach-Object { $_.Trim().ToUpperInvariant() } | Select-Object -Unique)
    if (!$escolhidas.Count -or @($escolhidas | Where-Object { $_ -notin $permitidas }).Count) {
        throw 'Lista vazia ou fora do escopo.'
    }
    $sql = $blocos.Replace($sql, [Text.RegularExpressions.MatchEvaluator]{
        param($bloco)
        if ($bloco.Groups['tabela'].Value -in $escolhidas) { return $bloco.Value }
        return ''
    })

    "Servidor: $env:COMPUTERNAME | Lado: $lado | Banco: $banco"
    "Tabelas aprovadas: $($escolhidas -join ', ')"
    if ((Read-Host 'Para aplicar apenas as permissoes acima, digite APLICAR') -cne 'APLICAR') {
        return
    }
    $isql = Get-ChildItem 'C:\Program Files\Firebird','C:\Program Files (x86)\Firebird' `
        -Filter isql.exe -File -Recurse -ErrorAction SilentlyContinue |
        Select-Object -First 1
    if (!$isql) { throw 'isql.exe nao encontrado.' }

    $anterior = $env:ISC_PASSWORD
    $senha = Read-Host 'Senha atual do SYSDBA deste servidor' -AsSecureString
    try {
        $env:ISC_PASSWORD = [pscredential]::new('SYSDBA', $senha).GetNetworkCredential().Password
        $sql | & $isql.FullName -bail -nodbtriggers -user SYSDBA "localhost/3050:$banco"
        if ($LASTEXITCODE -ne 0) { throw 'Aplicacao nao confirmada. Nao repita antes de conferir.' }
        "Permissoes de leitura aplicadas no $lado."
    } finally {
        $env:ISC_PASSWORD = $anterior
        $senha.Dispose()
    }
}
```

O comando cria apenas views e uma role de leitura para a conta existente.
Nao cria usuarios, nao altera senhas, nao ativa a previa e nao muda
dados da empresa, crons ou o IVB atual.
