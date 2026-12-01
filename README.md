# CanalEscuta

Aplicação PHP/PostgreSQL do Canal de Escuta e Acolhimento ESSERE.

## Executar localmente

```bash
docker compose up --build
```

Depois acesse `http://localhost:8080`. O banco fica disponível em `localhost:5432`.

## Painel administrativo

Acesse `http://localhost:8080/admin` com o usuário de demonstração:

- E-mail: `admin@essere.local`
- Senha: `admin123`

O painel inclui indicadores, filtros por empresa/status/prioridade/categoria/responsável, detalhes
do relato, mensagens públicas e notas internas, alteração de status/prioridade e atribuição de
responsável. O acesso à identificação exige justificativa e gera auditoria. As credenciais e chaves
de demonstração devem ser substituídas antes de qualquer implantação real.

Na aba **Empresas e QR Codes**, o super administrador pode cadastrar e editar empresas. Cada
cadastro copia o formulário ativo, gera um link no formato `/?id=...` e apresenta um QR Code.
O identificador é aleatório por padrão; pode ser substituído por um alias exclusivo de 8 a 64
caracteres (letras, números, hífen ou sublinhado). Configure `APP_URL` com o endereço público
correto antes de distribuir os links.

Esta versão é um protótipo funcional: MFA, gestão de usuários/formulários, laudos e
políticas completas de SLA/retenção ainda precisam ser implementados antes de produção.

## Ambiente sem Docker

Configure as variáveis em `.env`, instale a extensão `pdo_pgsql` e execute:

```bash
php -S 0.0.0.0:8080 -t public
```