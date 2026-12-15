# SuperDunga deployment

Before every publication, consult the project's saved deployment credentials through the configured publishing helper. Do not ask for them again when available, print them, or reuse them for application authentication.

## Define profile permissions before building a module

For every new SuperDunga module or access card, first define which profiles are eligible to view it and execute each action. Ask if eligibility is unspecified. Register it in the current catalog in `sistemaModulosPadrao()` in `config/modulos.php`, never in the frozen legacy list. It must appear in the profile and individual user permission screens, initially denied to every profile and user except Master, including profiles/users without saved settings. Eligibility is not a grant: even an eligible operator needs an explicit profile or individual grant. Do not grant access during installation or reset existing grants when adding an item.

Enforce the same rules on menu cards, direct page access, and server-side actions. Individual grants must not override a Master-only restriction or enable the module for a company where it is disabled.

## PHP runtime

The production domain `superdunga.com.br` uses cPanel handler `ea-php72` (PHP 7.2), as configured in `/superdunga.com.br/.htaccess`. There is no overriding `.htaccess` in `modulos/` or `modulos/desconto_cheques/`. Keep project PHP code compatible with PHP 7.2. In particular, do not use arrow functions (`fn`), typed properties, nullsafe operators, `match`, or PHP 8-only helpers such as `str_contains`. Local XAMPP uses PHP 8.2, so `php -l` locally is not sufficient to establish production compatibility. Check new syntax and functions against PHP 7.2 before FTP deployment.

For this local project, FTP connection settings already exist in `C:\Projetos\download_ftp.ps1`. Do not copy credentials into this repository, chat output, or a new configuration file.

After committing and pushing only the intended files, publish them with `scripts/publish-ftp.ps1 -Files @('relative/path.php')` from the repository root. The helper reads the existing local settings, uploads to `/superdunga.com.br`, and verifies each remote file against the local SHA-256 hash. Do not edit project files directly in cPanel.

## Repository and production parity

When the user says "commit push FTP" (including "FTPS" or "FPT"), update the entire SuperDunga project by default, not only the last feature. Review all staged, unstaged and untracked project source, reconcile any server-only changes, test, commit, push, publish all deployable changes and verify remote contents. Narrow the scope only if the user explicitly says "somente" or otherwise names a limit. Keep tests, documentation and installation tools versioned but outside the public web root. Never publish credentials, private operational configuration, customer data, generated files or backups. Deploying code is not authorization to run production jobs or change database records.

The deployable source in `origin/master` must always match the files published on the production site. Treat commit, push, FTP upload, and remote hash verification as one deployment operation; do not leave a production fix only on FTP or a deployable fix only in the local working tree. Server-side integration scripts that are installed manually must also be committed and pushed in the matching project path after validation.

Before reporting a deployment as complete, compare the intended files with `origin/master` and confirm the production copy. If any previously deployed or locally completed change is not represented in both places, tell the user immediately which files differ, where each version currently exists, and the exact commit, push, upload, or verification still required. Generated backups, uploads, caches, logs, temporary files, and local credential helpers are operational artifacts and are excluded from this parity rule.

## Firebird integration architecture

Never conflate the auxiliary servers with the main Armazem and Emporio servers.

- The Armazem auxiliary server and the Emporio auxiliary server run only the fiscal-document mirror in `docs/integracao_firebird/auxiliar`: `EST007` and `EST026`, in complete and incremental modes. They do not synchronize `CR001`, do not process general financial or stock tables, and do not send receipt reconciliations back to Firebird.
- The main Armazem server runs the general integration for SuperDunga company 1, including `enviar_dados.py` and the reverse reconciliation flow implemented by `enviar_conciliados.py`.
- The main Emporio server runs the general integration for the mappings Firebird 1 -> SuperDunga 4 and Firebird 6 -> SuperDunga 5, including `enviar_dados.py` and `enviar_conciliados.py`.
- A reconciliation created in SuperDunga is queued on the site and is applied to `CR001` by `enviar_conciliados.py` on the corresponding main server, never by an auxiliary fiscal server.

Before attributing an execution, update, log, scheduled task, or failure to a server, identify the exact script path and machine. Do not infer that an auxiliary server performed an operation merely because it belongs to the same store. Use `docs/integracao_firebird/README.md` as the architecture reference.

## Receipt import dates

When a receipt import file provides a valid expected payment date, that date is authoritative and must be stored in `data_prevista`. Rules that calculate `data_prevista` from `data_venda` and `CMCONTADOR` are fallbacks only for layouts that do not provide an expected date. Never replace a valid date supplied by an acquirer file with a generic D+1 or D+30 calculation.

## IVB Cadastros: validated production flow

On 2026-12-04 the operator confirmed that the manual Cadastros process worked for company 1 (Armazem). Preserve this behavior. Do not change its button, selection criteria, queue, agents, or Firebird write and confirmation rules without explicit authorization specific to Cadastros. Work on Vendas, installation previews, or restoration diagnostics does not authorize changes to this flow. Do not use an integral preview count as a count of pending updates.
