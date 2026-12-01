<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'CanalEscuta\\';
    if (!str_starts_with($class, $prefix)) return;
    $file = dirname(__DIR__) . '/src/' . substr(str_replace('\\', '/', $class), strlen($prefix)) . '.php';
    if (is_file($file)) require $file;
});

use CanalEscuta\Database;
use CanalEscuta\Http;
use CanalEscuta\Layout;
use CanalEscuta\Protocol;

session_start();
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

try {
    $db = Database::connection();
} catch (Throwable $e) {
    http_response_code(500);
    Layout::header('Erro');
    echo '<main><div class="card"><h1>Serviço temporariamente indisponível</h1><p>Não foi possível conectar ao banco de dados.</p></div></main>';
    Layout::footer();
    exit;
}

$adminUser = null;
if (!empty($_SESSION['admin_id'])) {
    $userQuery = $db->prepare('SELECT id,nome,email,perfil FROM usuarios_internos WHERE id=? AND ativo');
    $userQuery->execute([$_SESSION['admin_id']]);
    $adminUser = $userQuery->fetch() ?: null;
    if (!$adminUser) {
        session_destroy();
        session_start();
    }
}

$allowedStatuses = ['recebido','em_triagem','em_atendimento','aguardando_retorno','encaminhado','resolvido','arquivado'];
$allowedPriorities = ['baixa','media','alta','maxima'];
$statusLabels = [
    'recebido'=>'Recebido','em_triagem'=>'Em triagem','em_atendimento'=>'Em atendimento',
    'aguardando_retorno'=>'Aguardando retorno','encaminhado'=>'Encaminhado',
    'resolvido'=>'Resolvido','arquivado'=>'Arquivado',
];
$priorityLabels = ['baixa'=>'Baixa','media'=>'Média','alta'=>'Alta','maxima'=>'Máxima'];
$canManageTickets = static fn (?array $user): bool => $user !== null
    && in_array($user['perfil'], ['super_admin','supervisor','analista','membro_comissao'], true);
$canManageCompanies = static fn (?array $user): bool => $user !== null && $user['perfil'] === 'super_admin';
$renderAdminMenu = static function (array $user, string $currentPage) use ($canManageCompanies): void {
    echo '<nav class="admin-nav" aria-label="Menu administrativo"><a href="/admin"' . ($currentPage === 'tickets' ? ' aria-current="page"' : '') . '>Ocorrências</a>';
    if ($canManageCompanies($user)) {
        echo '<a href="/admin/empresas"' . ($currentPage === 'companies' ? ' aria-current="page"' : '') . '>Cadastro de empresas e QR Codes</a>';
    }
    echo '<a href="/admin/logout">Sair</a></nav>';
};

if ($path === '/admin/empresas' && !$canManageCompanies($adminUser)) {
    if (!$adminUser) Http::redirect('/admin');
    http_response_code(403);
    exit('Apenas o super administrador pode cadastrar empresas.');
}

if ($path === '/admin/empresas' && $method === 'POST') {
    Http::verifyCsrf();
    $action = (string) Http::post('action', 'create');
    if (!in_array($action, ['create','update'], true)) Http::redirect('/admin/empresas?erro=campos');
    $name = trim((string) Http::post('nome', ''));
    $hours = trim((string) Http::post('horario_triagem', ''));
    $publicId = strtolower(trim((string) Http::post('public_id', '')));
    $active = Http::post('ativa') === '1';

    if ($name === '' || mb_strlen($name) > 160 || $hours === '' || mb_strlen($hours) > 160) {
        Http::redirect('/admin/empresas?erro=campos');
    }
    if ($publicId === '') $publicId = bin2hex(random_bytes(16));
    if (!preg_match('/^[a-z0-9_-]{8,64}$/', $publicId)) {
        Http::redirect('/admin/empresas?erro=link');
    }

    $editingId = (string) Http::post('empresa_id', '');
    $exists = $action === 'update'
        ? $db->prepare('SELECT 1 FROM qr_codes WHERE public_id=? AND id <> COALESCE((SELECT id FROM qr_codes WHERE empresa_id=?::uuid AND ativo LIMIT 1),\'00000000-0000-0000-0000-000000000000\'::uuid)')
        : $db->prepare('SELECT 1 FROM qr_codes WHERE public_id=?');
    $exists->execute($action === 'update' ? [$publicId, $editingId ?: '00000000-0000-0000-0000-000000000000'] : [$publicId]);
    if ($exists->fetch()) Http::redirect('/admin/empresas?erro=duplicado');

    try {
        $db->beginTransaction();
        if ($action === 'update') {
            if (!preg_match('/^[0-9a-f-]{36}$/i', $editingId)) {
                $db->rollBack();
                Http::redirect('/admin/empresas?erro=campos');
            }
            $updateCompany = $db->prepare('UPDATE empresas SET nome=?,horario_triagem=?,ativa=? WHERE id=?::uuid');
            $updateCompany->execute([$name, $hours, $active ? 1 : 0, $editingId]);
            if ($updateCompany->rowCount() === 0) {
                $db->rollBack();
                Http::redirect('/admin/empresas?erro=nao_encontrada');
            }
            $updateLink = $db->prepare("UPDATE qr_codes SET public_id=?,token_hash=digest(?, 'sha256') WHERE empresa_id=?::uuid AND ativo");
            $updateLink->execute([$publicId, $publicId, $editingId]);
            if ($updateLink->rowCount() === 0) {
                $db->rollBack();
                Http::redirect('/admin/empresas?erro=sem_link');
            }
            $savedId = $editingId;
            $audit = $db->prepare("INSERT INTO auditoria (usuario_id,acao,entidade,entidade_id,detalhes) VALUES (?,'empresa.atualizar','empresa',?,?::jsonb)");
            $audit->execute([$adminUser['id'], $savedId, json_encode(['nome'=>$name,'ativa'=>$active,'public_id'=>$publicId])]);
        } else {
            $template = $db->query('SELECT esquema FROM formularios WHERE ativa ORDER BY empresa_id NULLS FIRST LIMIT 1')->fetchColumn();
            if ($template === false) {
                $db->rollBack();
                throw new RuntimeException('Não há formulário modelo ativo para copiar.');
            }
            $insertCompany = $db->prepare('INSERT INTO empresas (nome,horario_triagem,ativa) VALUES (?,?,?) RETURNING id');
            $insertCompany->execute([$name, $hours, $active ? 1 : 0]);
            $savedId = (string) $insertCompany->fetchColumn();
            $insertForm = $db->prepare('INSERT INTO formularios (empresa_id,nome,esquema) VALUES (?,\'Formulário de escuta\',?::jsonb) RETURNING id');
            $insertForm->execute([$savedId, $template]);
            $formId = (string) $insertForm->fetchColumn();
            $insertLink = $db->prepare("INSERT INTO qr_codes (empresa_id,formulario_id,token_hash,public_id) VALUES (?::uuid,?::uuid,digest(?, 'sha256'),?)");
            $insertLink->execute([$savedId, $formId, $publicId, $publicId]);
            $audit = $db->prepare("INSERT INTO auditoria (usuario_id,acao,entidade,entidade_id,detalhes) VALUES (?,'empresa.criar','empresa',?,?::jsonb)");
            $audit->execute([$adminUser['id'], $savedId, json_encode(['nome'=>$name,'public_id'=>$publicId])]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    Http::redirect('/admin/empresas?salva=' . urlencode($savedId));
}

if ($path === '/admin/empresas' && $method === 'GET') {
    $companiesQuery = $db->query(
        'SELECT e.id,e.nome,e.horario_triagem,e.ativa,q.public_id,q.ativo qr_ativo ' .
        'FROM empresas e LEFT JOIN LATERAL (SELECT public_id,ativo FROM qr_codes WHERE empresa_id=e.id ORDER BY criado_em DESC LIMIT 1) q ON true ' .
        'ORDER BY e.nome'
    );
    $companies = $companiesQuery->fetchAll();
    $editingCompany = null;
    if (!empty($_GET['editar']) && preg_match('/^[0-9a-f-]{36}$/i', (string) $_GET['editar'])) {
        $findCompany = $db->prepare('SELECT e.id,e.nome,e.horario_triagem,e.ativa,q.public_id FROM empresas e LEFT JOIN qr_codes q ON q.empresa_id=e.id AND q.ativo WHERE e.id=?::uuid');
        $findCompany->execute([$_GET['editar']]);
        $editingCompany = $findCompany->fetch() ?: null;
    }
    $selectedId = (string) ($_GET['salva'] ?? ($editingCompany['id'] ?? ''));
    $selected = null;
    $qrSvg = '';
    $publicUrl = '';
    if ($selectedId !== '' && preg_match('/^[0-9a-f-]{36}$/i', $selectedId)) {
        $findSelected = $db->prepare('SELECT e.id,e.nome,e.ativa,q.public_id,q.ativo qr_ativo FROM empresas e JOIN qr_codes q ON q.empresa_id=e.id WHERE e.id=?::uuid ORDER BY q.criado_em DESC LIMIT 1');
        $findSelected->execute([$selectedId]);
        $selected = $findSelected->fetch() ?: null;
        if ($selected && $selected['qr_ativo']) {
            $baseUrl = rtrim((string) (getenv('APP_URL') ?: 'http://localhost:8080'), '/');
            $publicUrl = $baseUrl . '/?id=' . rawurlencode($selected['public_id']);
            $qrOptions = new \chillerlan\QRCode\QROptions(['outputType' => \chillerlan\QRCode\QRCode::OUTPUT_MARKUP_SVG, 'scale' => 6]);
            $qrSvg = (new \chillerlan\QRCode\QRCode($qrOptions))->render($publicUrl);
        }
    }
    Layout::header('Empresas');
    echo '<main class="admin-shell"><section class="admin-top"><div><h1>Empresas e formulários</h1><p class="muted">Cadastre empresas, configure o link público e gere o QR Code.</p></div>';
    $renderAdminMenu($adminUser, 'companies');
    echo '</section>';
    if (isset($_GET['erro'])) {
        $errors = ['campos'=>'Confira o nome, o horário e os campos obrigatórios.','link'=>'O identificador do link deve ter de 8 a 64 caracteres: letras minúsculas, números, hífen ou sublinhado.','duplicado'=>'Esse identificador de link já está sendo usado.','nao_encontrada'=>'A empresa solicitada não foi encontrada.','sem_link'=>'Não foi encontrado link ativo para essa empresa.'];
        echo '<p class="danger">' . Http::escape($errors[$_GET['erro']] ?? 'Não foi possível salvar as alterações.') . '</p>';
    }
    if ($selected) {
        echo '<section class="card"><h2>Link do formulário — ' . Http::escape($selected['nome']) . '</h2>';
        if ($selected['ativa']) {
            echo '<p><label for="public-link">Link público</label><input id="public-link" readonly value="' . Http::escape($publicUrl) . '" onclick="this.select()"></p>';
            echo '<p class="small muted">O identificador é público e serve para localizar o formulário desta empresa; não é uma credencial para consultar ocorrências.</p>';
            echo '<div style="max-width:260px;background:white;padding:.75rem;border:1px solid #ddd"><img alt="QR Code do formulário de ' . Http::escape($selected['nome']) . '" style="display:block;width:100%;height:auto" src="' . Http::escape($qrSvg) . '"></div><p><button type="button" onclick="window.print()">Imprimir / salvar QR Code</button></p>';
        } else {
            echo '<p class="danger">Empresa suspensa. O link não aceita novos relatos.</p>';
        }
        echo '</section>';
    }
    $formCompany = $editingCompany;
    echo '<section class="card" style="margin-top:1rem"><h2>' . ($formCompany ? 'Editar empresa' : 'Cadastrar empresa') . '</h2>';
    echo '<form method="post" action="/admin/empresas"><input type="hidden" name="_csrf" value="' . Http::escape(Http::csrfToken()) . '"><input type="hidden" name="action" value="' . ($formCompany ? 'update' : 'create') . '">';
    if ($formCompany) echo '<input type="hidden" name="empresa_id" value="' . Http::escape($formCompany['id']) . '">';
    echo '<label>Nome da empresa</label><input name="nome" maxlength="160" required value="' . Http::escape($formCompany['nome'] ?? '') . '">';
    echo '<label>Horário de triagem</label><input name="horario_triagem" maxlength="160" required value="' . Http::escape($formCompany['horario_triagem'] ?? 'Segunda a sexta, 9h às 18h') . '">';
    echo '<label>Identificador do link (opcional)</label><input name="public_id" minlength="8" maxlength="64" pattern="[a-zA-Z0-9_-]{8,64}" value="' . Http::escape($formCompany['public_id'] ?? '') . '" placeholder="Vazio gera uma chave aleatória"><p class="small muted">Use de 8 a 64 letras, números, hífen ou sublinhado. O identificador diferencia o formulário, não deve conter dados pessoais.</p>';
    echo '<label><input type="checkbox" name="ativa" value="1" style="width:auto"' . (!isset($formCompany['ativa']) || $formCompany['ativa'] ? ' checked' : '') . '> Empresa ativa</label><p class="actions"><button type="submit">' . ($formCompany ? 'Salvar alterações' : 'Cadastrar e gerar link') . '</button>';
    if ($formCompany) echo '<a class="button secondary" href="/admin/empresas">Cancelar edição</a>';
    echo '</p></form></section>';
    echo '<section class="card" style="margin-top:1rem"><h2>Empresas cadastradas</h2><div class="table-wrap"><table><thead><tr><th>Empresa</th><th>Status</th><th>Identificador</th><th>Link e QR</th><th></th></tr></thead><tbody>';
    foreach ($companies as $company) {
        $companyUrl = $company['public_id'] ? rtrim((string) (getenv('APP_URL') ?: 'http://localhost:8080'), '/') . '/?id=' . rawurlencode($company['public_id']) : '';
        echo '<tr><td>' . Http::escape($company['nome']) . '<br><span class="small muted">' . Http::escape($company['horario_triagem']) . '</span></td><td>' . ($company['ativa'] ? 'Ativa' : 'Suspensa') . '</td>';
        echo '<td>' . Http::escape($company['public_id'] ?? '—') . '</td>';
        echo '<td>' . ($companyUrl && $company['ativa'] ? '<a href="' . Http::escape($companyUrl) . '" target="_blank" rel="noopener">Abrir formulário</a><br><a href="/admin/empresas?salva=' . Http::escape($company['id']) . '">Ver QR Code</a>' : 'Indisponível') . '</td>';
        echo '<td><a href="/admin/empresas?editar=' . Http::escape($company['id']) . '">Editar</a></td></tr>';
    }
    if (!$companies) echo '<tr><td colspan="5">Nenhuma empresa cadastrada.</td></tr>';
    echo '</tbody></table></div></section></main>';
    Layout::footer();
    exit;
}

if ($path === '/admin' && $method === 'GET') {
    if (!$adminUser) {
        Layout::header('Acesso administrativo');
        echo '<main><div class="card"><h1>Acesso administrativo</h1><p class="muted">Entre com suas credenciais ESSERE.</p><form method="post" action="/admin/login">';
        if (isset($_GET['erro']) && $_GET['erro']==='login') echo '<p class="danger">E-mail ou senha incorretos.</p>';
        echo '<input type="hidden" name="_csrf" value="' . Http::escape(Http::csrfToken()) . '">';
        echo '<label>E-mail</label><input type="email" name="email" required>';
        echo '<label>Senha</label><input type="password" name="senha" required>';
        echo '<p><button type="submit">Entrar</button></p></form></div></main>';
        Layout::footer();
        exit;
    }

    $companyId = trim((string) ($_GET['empresa'] ?? ''));
    $status = (string) ($_GET['status'] ?? '');
    $priority = (string) ($_GET['prioridade'] ?? '');
    $category = trim((string) ($_GET['categoria'] ?? ''));
    $assigned = (string) ($_GET['responsavel'] ?? '');
    $category = trim((string) ($_GET['categoria'] ?? ''));
    $search = trim((string) ($_GET['q'] ?? ''));
    $where = [];
    $params = [];
    if ($adminUser['perfil'] !== 'super_admin') {
        $where[] = 'EXISTS (SELECT 1 FROM usuario_empresa ue WHERE ue.empresa_id=o.empresa_id AND ue.usuario_id=?)';
        $params[] = $adminUser['id'];
    }
    if ($adminUser['perfil'] === 'analista') {
        $where[] = 'o.responsavel_id=?';
        $params[] = $adminUser['id'];
    }
    if ($companyId !== '') {
        $where[] = 'o.empresa_id=?::uuid';
        $params[] = $companyId;
    }
    if (in_array($status, $allowedStatuses, true)) {
        $where[] = 'o.status_interno=?::status_interno';
        $params[] = $status;
    }
    if (in_array($priority, $allowedPriorities, true)) {
        $where[] = 'o.prioridade=?';
        $params[] = $priority;
    }
    if ($category !== '') {
        $where[] = 'o.categoria=?';
        $params[] = $category;
    }
    if ($assigned === 'mine') {
        $where[] = 'o.responsavel_id=?';
        $params[] = $adminUser['id'];
    } elseif ($assigned === 'unassigned') {
        $where[] = 'o.responsavel_id IS NULL';
    }
    if ($search !== '' && ctype_digit($search)) {
        $where[] = 'o.numero_ticket=?';
        $params[] = (int) $search;
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $companiesQuery = $db->prepare(
        'SELECT id,nome FROM empresas e ' .
        ($adminUser['perfil'] === 'super_admin' ? '' : 'WHERE EXISTS (SELECT 1 FROM usuario_empresa ue WHERE ue.empresa_id=e.id AND ue.usuario_id=?) ') .
        'ORDER BY nome'
    );
    $companiesQuery->execute($adminUser['perfil'] === 'super_admin' ? [] : [$adminUser['id']]);
    $companies = $companiesQuery->fetchAll();

    $summaryQuery = $db->prepare(
        "SELECT count(*) total,
          count(*) FILTER (WHERE o.status_interno NOT IN ('resolvido','arquivado')) abertos,
          count(*) FILTER (WHERE o.prioridade='maxima' AND o.status_interno NOT IN ('resolvido','arquivado')) criticos,
          count(*) FILTER (WHERE o.responsavel_id IS NULL AND o.status_interno NOT IN ('resolvido','arquivado')) sem_responsavel
         FROM ocorrencias o $whereSql"
    );
    $summaryQuery->execute($params);
    $summary = $summaryQuery->fetch();

    $categoryQuery = $db->prepare("SELECT DISTINCT o.categoria FROM ocorrencias o $whereSql ORDER BY o.categoria");
    $categoryQuery->execute($params);
    $categories = $categoryQuery->fetchAll(PDO::FETCH_COLUMN);

    $listParams = $params;
    $listWhere = $where;
    if ($search !== '' && !ctype_digit($search)) {
        $listWhere[] = 'e.nome ILIKE ?';
        $listParams[] = '%' . $search . '%';
        $whereSql = 'WHERE ' . implode(' AND ', $listWhere);
    }
    $rowsQuery = $db->prepare(
        "SELECT o.numero_ticket,o.id,o.categoria,o.prioridade,o.status_interno,o.criada_em,o.atualizada_em,
                e.nome empresa,u.nome responsavel
         FROM ocorrencias o JOIN empresas e ON e.id=o.empresa_id
         LEFT JOIN usuarios_internos u ON u.id=o.responsavel_id
         $whereSql
         ORDER BY (o.prioridade='maxima') DESC,
                  (o.status_interno NOT IN ('resolvido','arquivado')) DESC,
                  o.atualizada_em DESC
         LIMIT 100"
    );
    $rowsQuery->execute($listParams);
    $rows = $rowsQuery->fetchAll();
    $usersQuery = $db->prepare(
        'SELECT id,nome FROM usuarios_internos WHERE ativo AND perfil IN (\'super_admin\',\'supervisor\',\'analista\',\'membro_comissao\') ' .
        ($adminUser['perfil'] === 'super_admin' ? '' : 'AND EXISTS (SELECT 1 FROM usuario_empresa ue WHERE ue.usuario_id=usuarios_internos.id AND ue.empresa_id IN (SELECT empresa_id FROM usuario_empresa WHERE usuario_id=?)) ') .
        'ORDER BY nome'
    );
    $usersQuery->execute($adminUser['perfil'] === 'super_admin' ? [] : [$adminUser['id']]);
    $team = $usersQuery->fetchAll();

    Layout::header('Painel ESSERE — Ocorrências');
    echo '<main class="admin-shell"><section class="admin-top"><div><h1>Painel de atendimento</h1><p class="muted">Olá, ' . Http::escape($adminUser['nome']) . ' · ' . Http::escape($adminUser['perfil']) . '</p></div>';
    $renderAdminMenu($adminUser, 'tickets');
    echo '</section>';
    if (isset($_GET['erro']) && $_GET['erro']==='login') echo '<p class="danger">E-mail ou senha incorretos.</p>';
    if (isset($_GET['salvo'])) echo '<p class="alert">Alterações salvas.</p>';
    if (!$canManageTickets($adminUser)) echo '<p class="alert">Seu perfil tem acesso somente de leitura.</p>';
    echo '<section class="stats"><div class="stat"><span>Total filtrado</span><strong>' . Http::escape($summary['total']) . '</strong></div>';
    echo '<div class="stat"><span>Em aberto</span><strong>' . Http::escape($summary['abertos']) . '</strong></div>';
    echo '<div class="stat"><span>Prioridade máxima</span><strong>' . Http::escape($summary['criticos']) . '</strong></div>';
    echo '<div class="stat"><span>Sem responsável</span><strong>' . Http::escape($summary['sem_responsavel']) . '</strong></div></section>';
    echo '<section class="card"><form class="filters" method="get" action="/admin">';
    echo '<div><label for="q">Ticket ou empresa</label><input id="q" name="q" value="' . Http::escape($search) . '" placeholder="Ex.: 123"></div>';
    echo '<div><label for="empresa">Empresa</label><select id="empresa" name="empresa"><option value="">Todas</option>';
    foreach ($companies as $company) echo '<option value="' . Http::escape($company['id']) . '"' . ($companyId === $company['id'] ? ' selected' : '') . '>' . Http::escape($company['nome']) . '</option>';
    echo '</select></div><div><label for="categoria">Categoria</label><select id="categoria" name="categoria"><option value="">Todas</option>';
    foreach ($categories as $categoryOption) echo '<option value="' . Http::escape($categoryOption) . '"' . ($category === $categoryOption ? ' selected' : '') . '>' . Http::escape(str_replace('_',' ',$categoryOption)) . '</option>';
    echo '</select></div><div><label for="status">Status</label><select id="status" name="status"><option value="">Todos</option>';
    foreach ($statusLabels as $key=>$label) echo '<option value="' . $key . '"' . ($status === $key ? ' selected' : '') . '>' . $label . '</option>';
    echo '</select></div><div><label for="prioridade">Prioridade</label><select id="prioridade" name="prioridade"><option value="">Todas</option>';
    foreach ($priorityLabels as $key=>$label) echo '<option value="' . $key . '"' . ($priority === $key ? ' selected' : '') . '>' . $label . '</option>';
    echo '</select></div><div><label for="responsavel">Responsável</label><select id="responsavel" name="responsavel"><option value="">Todos</option><option value="mine"' . ($assigned==='mine'?' selected':'') . '>Meus tickets</option><option value="unassigned"' . ($assigned==='unassigned'?' selected':'') . '>Sem responsável</option></select></div>';
    echo '<div class="actions"><button type="submit">Filtrar</button><a class="button secondary" href="/admin">Limpar</a></div></form></section>';
    echo '<section class="card" style="margin-top:1rem"><div class="admin-top"><h2>Ocorrências</h2><span class="muted small">Exibindo até 100 resultados</span></div><div class="table-wrap"><table><thead><tr><th>Ticket</th><th>Empresa</th><th>Categoria</th><th>Prioridade</th><th>Status</th><th>Responsável</th><th>Atualizado</th></tr></thead><tbody>';
    foreach ($rows as $row) {
        $priorityClass = $row['prioridade'] === 'maxima' ? 'maxima' : ($row['prioridade'] === 'alta' ? 'alta' : '');
        echo '<tr><td><a href="/admin/tickets/' . Http::escape($row['numero_ticket']) . '">#' . Http::escape($row['numero_ticket']) . '</a>' . ($row['prioridade']==='maxima' && !in_array($row['status_interno'], ['resolvido','arquivado'], true) ? '<br><span class="small" style="color:#a22">Atenção prioritária</span>' : '') . '</td>';
        echo '<td>' . Http::escape($row['empresa']) . '</td><td>' . Http::escape(str_replace('_',' ',$row['categoria'])) . '</td>';
        echo '<td><span class="badge ' . $priorityClass . '">' . Http::escape($priorityLabels[$row['prioridade']] ?? $row['prioridade']) . '</span></td>';
        echo '<td>' . Http::escape($statusLabels[$row['status_interno']] ?? $row['status_interno']) . '</td><td>' . Http::escape($row['responsavel'] ?? 'Não atribuído') . '</td><td>' . Http::escape($row['atualizada_em']) . '</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="7">Nenhuma ocorrência encontrada com esses filtros.</td></tr>';
    echo '</tbody></table></div></section></main>';
    Layout::footer();
    exit;
}

if ($path === '/admin/login' && $method === 'POST') {
    Http::verifyCsrf();
    $email = Http::post('email', '');
    $stmt = $db->prepare('SELECT id, senha_hash FROM usuarios_internos WHERE email = ? AND ativo');
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    if ($user && password_verify((string) Http::post('senha'), $user['senha_hash'])) {
        session_regenerate_id(true);
        $_SESSION['admin_id'] = $user['id'];
        Http::redirect('/admin');
    }
    Http::redirect('/admin?erro=login');
}

if ($path === '/admin/logout') {
    session_destroy();
    Http::redirect('/');
}

if (preg_match('#^/admin/tickets/([0-9]+)$#', $path, $matches) && !$adminUser) {
    Http::redirect('/admin');
}

if (preg_match('#^/admin/tickets/([0-9]+)$#', $path, $matches)) {
    $numero = (int) $matches[1];
    $scope = $adminUser['perfil'] === 'super_admin'
        ? ''
        : ' AND EXISTS (SELECT 1 FROM usuario_empresa ue WHERE ue.empresa_id=o.empresa_id AND ue.usuario_id=?)';
    if ($adminUser['perfil'] === 'analista') {
        $scope .= ' AND o.responsavel_id=?';
    }
    $stmt = $db->prepare('SELECT o.*,e.nome empresa,u.nome responsavel FROM ocorrencias o JOIN empresas e ON e.id=o.empresa_id LEFT JOIN usuarios_internos u ON u.id=o.responsavel_id WHERE o.numero_ticket=?' . $scope);
    $ticketParams = [$numero];
    if ($adminUser['perfil'] !== 'super_admin') $ticketParams[] = $adminUser['id'];
    if ($adminUser['perfil'] === 'analista') $ticketParams[] = $adminUser['id'];
    $stmt->execute($ticketParams);
    $ticket = $stmt->fetch();
    if (!$ticket) {
        http_response_code(404);
        Layout::header('Não encontrado');
        echo '<main><div class="card">Ticket não encontrado.</div></main>';
        Layout::footer();
        exit;
    }
    if ($method === 'GET') {
        $auditView = $db->prepare("INSERT INTO auditoria (usuario_id,acao,entidade,entidade_id) VALUES (?,'ocorrencia.visualizar','ocorrencia',?)");
        $auditView->execute([$adminUser['id'], $ticket['id']]);
    }
    if ($method === 'POST') {
        Http::verifyCsrf();
        if (!$canManageTickets($adminUser)) {
            http_response_code(403);
            exit('Seu perfil não pode alterar ocorrências.');
        }
        $action = (string) Http::post('action', 'save');
        if ($action === 'identify') {
            $reason = trim((string) Http::post('justificativa', ''));
            if ($reason === '') Http::redirect('/admin/tickets/' . $numero . '?erro=justificativa');
            $identityQuery = $db->prepare('SELECT nome_cifrado,email_cifrado FROM identificacoes WHERE ocorrencia_id=?');
            $identityQuery->execute([$ticket['id']]);
            $identity = $identityQuery->fetch();
            $audit = $db->prepare("INSERT INTO auditoria (usuario_id,acao,entidade,entidade_id,justificativa) VALUES (?,'identificacao.acessar','ocorrencia',?,?)");
            $audit->execute([$adminUser['id'], $ticket['id'], $reason]);
            $_SESSION['revealed_identity'] = [
                'ticket' => $ticket['id'],
                'nome' => $identity['nome_cifrado'] ? $identity['nome_cifrado'] : null,
                'email' => $identity['email_cifrado'] ? $identity['email_cifrado'] : null,
            ];
            Http::redirect('/admin/tickets/' . $numero);
        }

        $db->beginTransaction();
        $conteudo = trim((string) Http::post('conteudo', ''));
        $tipo = Http::post('tipo', 'publica') === 'interna' ? 'interna' : 'publica';
        if ($conteudo !== '') {
            $insert = $db->prepare('INSERT INTO mensagens (ocorrencia_id,autor_tipo,usuario_id,tipo,conteudo) VALUES (?,\'equipe\',?,?,?)');
            $insert->execute([$ticket['id'], $adminUser['id'], $tipo, mb_substr($conteudo, 0, 4000)]);
        }
        $status = (string) Http::post('status', $ticket['status_interno']);
        if (!in_array($status, $allowedStatuses, true)) $status = $ticket['status_interno'];
        $priority = (string) Http::post('prioridade', $ticket['prioridade']);
        if (!in_array($priority, $allowedPriorities, true)) $priority = $ticket['prioridade'];
        $assignedTo = trim((string) Http::post('responsavel_id', ''));
        $assignedTo = $assignedTo !== '' ? $assignedTo : null;
        if ($assignedTo !== null) {
            $assignmentScope = $adminUser['perfil'] === 'super_admin' ? '' : ' AND EXISTS (SELECT 1 FROM usuario_empresa ue WHERE ue.usuario_id=usuarios_internos.id AND ue.empresa_id=?)';
            $checkUser = $db->prepare("SELECT id FROM usuarios_internos WHERE id=?::uuid AND ativo AND perfil IN ('super_admin','supervisor','analista','membro_comissao')" . $assignmentScope);
            $checkUser->execute($adminUser['perfil'] === 'super_admin' ? [$assignedTo] : [$assignedTo, $ticket['empresa_id']]);
            if (!$checkUser->fetch()) $assignedTo = $ticket['responsavel_id'];
        }
        if ($adminUser['perfil'] === 'analista' && $assignedTo !== $adminUser['id']) {
            $assignedTo = $ticket['responsavel_id'];
        }
        $public = $tipo === 'publica' && $conteudo !== '' ? 'resposta_disponivel' : $ticket['status_publico'];
        if ($status === 'resolvido' || $status === 'arquivado') $public = 'encerrado';
        elseif ($status === 'encaminhado' && $public !== 'resposta_disponivel') $public = 'encaminhado';
        elseif (in_array($status, ['em_triagem','em_atendimento','aguardando_retorno'], true) && $public !== 'resposta_disponivel') $public = 'em_analise';
        $update = $db->prepare('UPDATE ocorrencias SET status_interno=?::status_interno,status_publico=?::status_publico,prioridade=?,responsavel_id=?::uuid,atualizada_em=now() WHERE id=?');
        $update->execute([$status, $public, $priority, $assignedTo, $ticket['id']]);
        if ($assignedTo !== $ticket['responsavel_id'] && $assignedTo !== null) {
            $assignment = $db->prepare('INSERT INTO atribuicoes (ocorrencia_id,usuario_id,atribuida_por,motivo) VALUES (?,?,?,?)');
            $assignment->execute([$ticket['id'], $assignedTo, $adminUser['id'], 'Atribuição pelo painel administrativo']);
        }
        $audit = $db->prepare("INSERT INTO auditoria (usuario_id,acao,entidade,entidade_id,detalhes) VALUES (?,'ocorrencia.atualizar','ocorrencia',?,?::jsonb)");
        $audit->execute([$adminUser['id'], $ticket['id'], json_encode(['status'=>$status,'prioridade'=>$priority,'responsavel_id'=>$assignedTo])]);
        $db->commit();
        Http::redirect('/admin/tickets/' . $numero);
    }
    $res = $db->prepare('SELECT pergunta_id,valor FROM respostas WHERE ocorrencia_id=?');
    $res->execute([$ticket['id']]);
    $answers = $res->fetchAll();
    $msg = $db->prepare('SELECT m.autor_tipo,m.tipo,m.conteudo,m.criada_em,u.nome autor FROM mensagens m LEFT JOIN usuarios_internos u ON u.id=m.usuario_id WHERE m.ocorrencia_id=? ORDER BY m.criada_em');
    $msg->execute([$ticket['id']]);
    $messages = $msg->fetchAll();
    $teamQuery = $db->prepare(
        "SELECT id,nome FROM usuarios_internos u WHERE ativo AND perfil IN ('super_admin','supervisor','analista','membro_comissao') " .
        ($adminUser['perfil'] === 'super_admin' ? '' : 'AND EXISTS (SELECT 1 FROM usuario_empresa ue WHERE ue.usuario_id=u.id AND ue.empresa_id=?) ') .
        'ORDER BY nome'
    );
    $teamQuery->execute($adminUser['perfil'] === 'super_admin' ? [] : [$ticket['empresa_id']]);
    $team = $teamQuery->fetchAll();
    $assignmentQuery = $db->prepare('SELECT a.atribuida_em,a.motivo,u.nome responsavel,p.nome atribuido_por FROM atribuicoes a JOIN usuarios_internos u ON u.id=a.usuario_id JOIN usuarios_internos p ON p.id=a.atribuida_por WHERE a.ocorrencia_id=? ORDER BY a.atribuida_em DESC');
    $assignmentQuery->execute([$ticket['id']]);
    $assignmentHistory = $assignmentQuery->fetchAll();
    $answerLabels = [
        'q01_motivo'=>'Principal motivo','q02_relato'=>'Relato','q05_risco_imediato'=>'Risco imediato',
    ];
    Layout::header('Ticket ' . $numero);
    echo '<main class="admin-shell"><section class="admin-top"><div><a href="/admin">← Voltar às ocorrências</a></div>';
    $renderAdminMenu($adminUser, 'tickets');
    echo '</section>';
    echo '<section class="admin-top"><div><h1>Ticket #' . $numero . '</h1><p class="muted">' . Http::escape($ticket['empresa']) . ' · recebido em ' . Http::escape($ticket['criada_em']) . '</p></div><div class="actions"><span class="badge">' . Http::escape($statusLabels[$ticket['status_interno']] ?? $ticket['status_interno']) . '</span><span class="badge ' . ($ticket['prioridade']==='maxima'?'maxima':'') . '">' . Http::escape($priorityLabels[$ticket['prioridade']] ?? $ticket['prioridade']) . '</span></div></section>';
    if (isset($_GET['erro']) && $_GET['erro']==='justificativa') echo '<p class="danger">Informe o motivo para acessar dados de identificação.</p>';
    echo '<div class="grid"><div class="stack"><section class="card"><h2>Relato</h2>';
    foreach ($answers as $answer) {
        $valor = json_decode((string) $answer['valor'], true);
        $displayValue = is_array($valor) ? implode(', ', $valor) : (string) $valor;
        echo '<p><strong>' . Http::escape($answerLabels[$answer['pergunta_id']] ?? $answer['pergunta_id']) . '</strong><br>' . nl2br(Http::escape($displayValue)) . '</p>';
    }
    echo '</section><section class="card"><h2>Linha do tempo</h2>';
    foreach ($messages as $message) {
        $label = $message['tipo'] === 'interna' ? 'Nota interna — não visível ao colaborador' : 'Mensagem pública';
        echo '<div class="message"><strong>' . Http::escape($label) . '</strong><div class="muted small">' . Http::escape($message['autor'] ?? 'Colaborador') . ' · ' . Http::escape($message['criada_em']) . '</div>' . nl2br(Http::escape($message['conteudo'])) . '</div>';
    }
    if (!$messages) echo '<p class="muted">Ainda não há mensagens.</p>';
    echo '</section></div><aside class="stack"><section class="card"><h2>Tratativa</h2><p><strong>Responsável:</strong> ' . Http::escape($ticket['responsavel'] ?? 'Não atribuído') . '</p><p><strong>Atualizado:</strong> ' . Http::escape($ticket['atualizada_em']) . '</p>';
    if ($assignmentHistory) {
        echo '<h3>Histórico de atribuição</h3>';
        foreach ($assignmentHistory as $assignment) echo '<p class="small">' . Http::escape($assignment['responsavel']) . ' · ' . Http::escape($assignment['atribuida_em']) . '<br><span class="muted">por ' . Http::escape($assignment['atribuido_por']) . '</span></p>';
    }
    if ($ticket['risco_imediato']) echo '<p class="danger"><strong>Risco imediato indicado no relato.</strong> Siga o procedimento de prioridade máxima.</p>';
    if ($ticket['identificado']) {
        echo '<h3>Identificação</h3>';
        $revealed = $_SESSION['revealed_identity'] ?? null;
        if ($revealed && $revealed['ticket'] === $ticket['id']) {
            $key = hash('sha256', (string) getenv('IDENTIFICATION_KEY'), true);
            foreach (['nome'=>'Nome','email'=>'E-mail'] as $field=>$label) {
                $raw = $revealed[$field];
                $plain = '';
                if (is_string($raw) && str_starts_with($raw, '\\x')) {
                    $bytes = hex2bin(substr($raw, 2));
                    if ($bytes !== false && strlen($bytes) >= 28) {
                        $plain = openssl_decrypt(substr($bytes, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($bytes, 0, 12), substr($bytes, 12, 16)) ?: '';
                    }
                }
                echo '<p><strong>' . $label . ':</strong> ' . Http::escape($plain ?: 'Não informado') . '</p>';
            }
            unset($_SESSION['revealed_identity']);
        } else {
            echo '<p class="muted">Os dados de contato são protegidos e o acesso será registrado.</p><form method="post"><input type="hidden" name="_csrf" value="' . Http::escape(Http::csrfToken()) . '"><input type="hidden" name="action" value="identify"><label>Justificativa de acesso</label><textarea name="justificativa" required></textarea><button type="submit">Acessar identificação</button></form>';
        }
    } else echo '<p>Relato anônimo</p>';
    echo '</section>';
    if ($canManageTickets($adminUser)) {
        echo '<section class="card"><h2>Atualizar ocorrência</h2><form method="post"><input type="hidden" name="_csrf" value="' . Http::escape(Http::csrfToken()) . '"><input type="hidden" name="action" value="save">';
        echo '<label>Mensagem para o colaborador ou nota interna</label><textarea name="conteudo" maxlength="4000" placeholder="Opcional, até 4.000 caracteres"></textarea>';
        echo '<label>Tipo de mensagem</label><select name="tipo"><option value="publica">Resposta pública</option><option value="interna">Nota interna</option></select>';
        echo '<label>Status interno</label><select name="status">';
        foreach ($statusLabels as $key=>$label) echo '<option value="' . $key . '"' . ($ticket['status_interno']===$key?' selected':'') . '>' . $label . '</option>';
        echo '</select><label>Prioridade</label><select name="prioridade">';
        foreach ($priorityLabels as $key=>$label) echo '<option value="' . $key . '"' . ($ticket['prioridade']===$key?' selected':'') . '>' . $label . '</option>';
        echo '</select><label>Responsável</label><select name="responsavel_id"><option value="">Não atribuído</option>';
        foreach ($team as $member) echo '<option value="' . Http::escape($member['id']) . '"' . ($ticket['responsavel_id']===$member['id']?' selected':'') . '>' . Http::escape($member['nome']) . '</option>';
        echo '</select><p><button type="submit">Salvar tratativa</button></p></form></section>';
    }
    echo '</aside></div></main>';
    Layout::footer();
    exit;
}

if ($path === '/protocolos/consultar' && $method === 'POST') {
    $protocol = Protocol::normalize((string) Http::post('protocolo', ''));
    if (!Protocol::valid($protocol)) {
        Http::redirect('/protocolos/consultar?erro=1');
    }
    $stmt = $db->prepare('SELECT o.id,o.status_publico,o.atualizada_em FROM protocolos p JOIN ocorrencias o ON o.id=p.ocorrencia_id WHERE p.hmac=? AND p.expira_em>now()');
    $stmt->execute(['\\x' . bin2hex(Protocol::hmac($protocol))]);
    $ticket = $stmt->fetch();
    if (!$ticket) {
        unset($_SESSION['protocol_ticket_id']);
        Http::redirect('/protocolos/consultar?erro=1');
    }
    $_SESSION['protocol_ticket_id'] = (string) $ticket['id'];
    Http::redirect('/protocolos/consultar');
}

if ($path === '/protocolos/consultar') {
    $id = $_SESSION['protocol_ticket_id'] ?? null;
    $ticket = null;
    $messages = [];
    if ($id) {
        $stmt = $db->prepare('SELECT id,status_publico,atualizada_em FROM ocorrencias WHERE id=?');
        $stmt->execute([$id]);
        $ticket = $stmt->fetch();
        if ($ticket) {
            $msg = $db->prepare("SELECT conteudo,criada_em FROM mensagens WHERE ocorrencia_id=? AND tipo='publica' ORDER BY criada_em");
            $msg->execute([$id]);
            $messages = $msg->fetchAll();
        }
    }
    Layout::header('Consultar protocolo');
    echo '<main><div class="card"><h1>Consultar meu protocolo</h1>';
    if (!$ticket) {
        if (isset($_GET['erro'])) echo '<p class="danger">Não encontramos um registro com este protocolo. Confira os caracteres e tente novamente.</p>';
        echo '<form method="post"><label>Protocolo de 16 caracteres</label><input name="protocolo" maxlength="16" autocomplete="off" required>';
        echo '<p><button type="submit">Consultar</button></p></form>';
    } else {
        echo '<p><strong>Status:</strong> ' . Http::escape(str_replace('_', ' ', $ticket['status_publico'])) . '</p>';
        echo '<p class="muted">Última atualização: ' . Http::escape($ticket['atualizada_em']) . '</p><h2>Mensagens</h2>';
        foreach ($messages as $message) echo '<div class="message">' . nl2br(Http::escape($message['conteudo'])) . '</div>';
        echo '<form method="post" action="/protocolos/mensagens"><input type="hidden" name="id" value="' . Http::escape($ticket['id']) . '">';
        echo '<label>Mensagem complementar</label><textarea name="conteudo" required></textarea><p><button type="submit">Enviar</button></p></form>';
    }
    echo '</div></main>';
    Layout::footer();
    exit;
}

if ($path === '/protocolos/mensagens' && $method === 'POST') {
    $id = (string) Http::post('id', '');
    $conteudo = trim((string) Http::post('conteudo', ''));
    if ($id && $conteudo) {
        $stmt = $db->prepare('INSERT INTO mensagens (ocorrencia_id,autor_tipo,tipo,conteudo) VALUES (? ,\'colaborador\',\'publica\',?)');
        $stmt->execute([$id, $conteudo]);
    }
    Http::redirect('/protocolos/consultar?id=' . urlencode($id));
}

if ($path === '/relato' && $method === 'POST') {
    $publicId = strtolower(trim((string) Http::post('id', '')));
    $stmt = $db->prepare("SELECT e.id empresa_id,f.esquema,e.nome FROM qr_codes q JOIN empresas e ON e.id=q.empresa_id JOIN formularios f ON f.id=q.formulario_id WHERE q.public_id=? AND q.token_hash=digest(?, 'sha256') AND q.ativo AND e.ativa AND f.ativa");
    $stmt->execute([$publicId, $publicId]);
    $company = $stmt->fetch();
    if (!$company) Http::redirect('/?erro=empresa');

    $motivo = trim((string) Http::post('q01_motivo', ''));
    $relato = trim((string) Http::post('q02_relato', ''));
    $risco = (string) Http::post('q05_risco_imediato', 'Não');
    if ($motivo === '' || $relato === '') Http::redirect('/?token=demo&erro=1');

    $categoria = 'outro';
    $map = ['Acolhimento'=>'acolhimento','Risco psicossocial'=>'risco_psicossocial','Assédio ou violência'=>'assedio_violencia','Discriminação ou conflito'=>'discriminacao_conflito','Conduta inadequada'=>'conduta_inadequada','Sugestão'=>'sugestao'];
    $categoria = $map[$motivo] ?? 'outro';
    $prioridade = $risco === 'Sim' ? 'maxima' : 'media';
    $identificado = Http::post('identificacao', 'anonimo') === 'identificado';

    $db->beginTransaction();
    $insert = $db->prepare("INSERT INTO ocorrencias (empresa_id,categoria,prioridade,risco_imediato,identificado,expira_em) VALUES (?::uuid,?,?::text,?,?,now()+interval '1825 days') RETURNING id");
    $insert->execute([
        $company['empresa_id'],
        $categoria,
        $prioridade,
        $risco === 'Sim' ? 1 : 0,
        $identificado ? 1 : 0,
    ]);
    $occurrenceId = $insert->fetchColumn();

    $answer = $db->prepare('INSERT INTO respostas (ocorrencia_id,pergunta_id,valor) VALUES (?,?,?::jsonb)');
    $answer->execute([$occurrenceId, 'q01_motivo', json_encode($motivo)]);
    $answer->execute([$occurrenceId, 'q02_relato', json_encode($relato)]);
    $answer->execute([$occurrenceId, 'q05_risco_imediato', json_encode($risco)]);

    $name = trim((string) Http::post('nome', ''));
    $email = trim((string) Http::post('email', ''));
    $retorno = Http::post('retorno_email') === '1';
    if ($identificado) {
        $key = hash('sha256', (string) getenv('IDENTIFICATION_KEY'), true);
        $cipherName = null;
        $cipherEmail = null;
        if ($name !== '') {
            $nonce = random_bytes(12);
            $cipherName = openssl_encrypt($name, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
            $cipherName = $nonce . $tag . $cipherName;
        }
        if ($email !== '') {
            $nonce = random_bytes(12);
            $cipherEmail = openssl_encrypt($email, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
            $cipherEmail = $nonce . $tag . $cipherEmail;
        }
        $ident = $db->prepare("INSERT INTO identificacoes (ocorrencia_id,nome_cifrado,email_cifrado,retorno_por_email,chave_id) VALUES (?,?,?,?, 'v1')");
        $ident->execute([$occurrenceId, $cipherName, $cipherEmail, $retorno]);
    }

    do {
        $protocol = Protocol::generate();
        $exists = $db->prepare('SELECT 1 FROM protocolos WHERE hmac=?');
        $exists->execute(['\\x' . bin2hex(Protocol::hmac($protocol))]);
    } while ($exists->fetch() !== false);

    $insertProtocol = $db->prepare("INSERT INTO protocolos (ocorrencia_id,hmac,chave_hmac_id,expira_em) VALUES (? ,?, 'v1', now()+interval '1825 days')");
    $insertProtocol->execute([$occurrenceId, '\\x' . bin2hex(Protocol::hmac($protocol))]);
    $db->commit();

    $_SESSION['last_protocol'] = $protocol;
    Http::redirect('/confirmacao');
}

if ($path === '/confirmacao') {
    $protocol = $_SESSION['last_protocol'] ?? null;
    unset($_SESSION['last_protocol']);
    Layout::header('Relato recebido');
    echo '<main><div class="card"><h1>Relato recebido</h1>';
    if ($protocol) {
        echo '<p>Guarde seu protocolo. Ele é a única forma de acompanhar o caso:</p>';
        echo '<p style="font-size:1.6rem;font-family:monospace"><strong>' . Http::escape($protocol) . '</strong></p>';
        echo '<p class="danger">O protocolo não pode ser recuperado se você for anônimo e perdê-lo.</p>';
    } else {
        echo '<p>Enviamos seu relato. Use o protocolo informado ao concluir o envio.</p>';
    }
    echo '<p><a class="button" href="/protocolos/consultar">Consultar meu protocolo</a></p></div></main>';
    Layout::footer();
    exit;
}

if ($path === '/' || $path === '/formulario') {
    $publicId = strtolower(trim((string) ($_GET['id'] ?? 'demo-company-2026')));
    $stmt = $db->prepare("SELECT e.nome,e.horario_triagem,f.esquema FROM qr_codes q JOIN empresas e ON e.id=q.empresa_id JOIN formularios f ON f.id=q.formulario_id WHERE q.public_id=? AND q.ativo AND e.ativa AND f.ativa AND q.token_hash=digest(?, 'sha256')");
    $stmt->execute([$publicId, $publicId]);
    $company = $stmt->fetch();
    if (!$company) {
        http_response_code(404);
        Layout::header('Link inválido');
        echo '<main><div class="card"><h1>Link inválido ou revogado</h1></div></main>';
        Layout::footer();
        exit;
    }
    Layout::header('Enviar relato');
    echo '<main><div class="card"><h1>' . Http::escape($company['nome']) . '</h1>';
    echo '<p>Horário de triagem: ' . Http::escape($company['horario_triagem']) . '</p>';
    if (isset($_GET['erro'])) echo '<p class="danger">Preencha os campos obrigatórios e tente novamente.</p>';
    echo '<form method="post" action="/relato"><input type="hidden" name="id" value="' . Http::escape($publicId) . '">';
    echo '<label>Como deseja enviar?</label><select name="identificacao"><option value="anonimo">Anônimo</option><option value="identificado">Identificado</option></select>';
    echo '<label>Nome (opcional)</label><input name="nome">';
    echo '<label>E-mail (opcional)</label><input type="email" name="email">';
    echo '<label><input type="checkbox" name="retorno_email" value="1" style="width:auto"> Quero retorno por e-mail</label>';
    echo '<label>Principal motivo</label><select name="q01_motivo" required><option value="">Selecione</option><option>Acolhimento</option><option>Risco psicossocial</option><option>Assédio ou violência</option><option>Discriminação ou conflito</option><option>Conduta inadequada</option><option>Sugestão</option></select>';
    echo '<label>O que você gostaria de compartilhar?</label><textarea name="q02_relato" required></textarea>';
    echo '<label>Existe risco imediato para sua segurança ou de outra pessoa?</label><select name="q05_risco_imediato" required><option>Não</option><option>Não sei</option><option>Sim</option></select>';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && Http::post('q05_risco_imediato') === 'Sim') {
        echo '<div class="danger"><strong>Se houver risco imediato:</strong> ligue para o SAMU 192 ou a emergência local. CVV 188 para apoio emocional.</div>';
    }
    echo '<p class="danger">Este canal não é emergencial. Detalhes do relato podem identificá-lo em equipes pequenas.</p>';
    echo '<label><input type="checkbox" required style="width:auto"> Li e compreendo estas informações</label>';
    echo '<p><button type="submit">Enviar relato</button></p></form>';
    echo '<p><a href="/protocolos/consultar">Consultar meu protocolo</a></p></div></main>';
    Layout::footer();
    exit;
}

http_response_code(404);
Layout::header('Página não encontrada');
echo '<main><div class="card"><h1>Página não encontrada</h1></div></main>';
Layout::footer();
