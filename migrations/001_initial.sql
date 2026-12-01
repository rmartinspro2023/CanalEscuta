CREATE EXTENSION IF NOT EXISTS pgcrypto;
CREATE EXTENSION IF NOT EXISTS citext;

CREATE TYPE status_interno AS ENUM ('recebido','em_triagem','em_atendimento','aguardando_retorno','encaminhado','resolvido','arquivado');
CREATE TYPE status_publico AS ENUM ('recebido','em_analise','encaminhado','resposta_disponivel','encerrado');
CREATE TYPE tipo_mensagem AS ENUM ('publica','interna');
CREATE TYPE autor_mensagem AS ENUM ('colaborador','equipe');
CREATE TYPE perfil_interno AS ENUM ('super_admin','supervisor','analista','membro_comissao','auditor');

CREATE TABLE empresas (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    nome text NOT NULL,
    horario_triagem text NOT NULL DEFAULT 'Segunda a sexta, 9h às 18h',
    ativa boolean NOT NULL DEFAULT true
);

CREATE TABLE formularios (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    empresa_id uuid REFERENCES empresas(id),
    nome text NOT NULL,
    esquema jsonb NOT NULL DEFAULT '{"perguntas":[]}',
    ativa boolean NOT NULL DEFAULT true
);

CREATE TABLE qr_codes (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    empresa_id uuid NOT NULL REFERENCES empresas(id),
    formulario_id uuid NOT NULL REFERENCES formularios(id),
    token_hash bytea NOT NULL UNIQUE CHECK (octet_length(token_hash) = 32),
    ativo boolean NOT NULL DEFAULT true,
    criado_em timestamptz NOT NULL DEFAULT now()
);

CREATE UNIQUE INDEX uq_qr_ativo ON qr_codes(empresa_id) WHERE ativo;

CREATE TABLE usuarios_internos (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    email citext NOT NULL UNIQUE,
    nome text NOT NULL,
    senha_hash text NOT NULL,
    perfil perfil_interno NOT NULL,
    ativo boolean NOT NULL DEFAULT true
);

CREATE TABLE usuario_empresa (
    usuario_id uuid NOT NULL REFERENCES usuarios_internos(id) ON DELETE CASCADE,
    empresa_id uuid NOT NULL REFERENCES empresas(id) ON DELETE CASCADE,
    PRIMARY KEY(usuario_id, empresa_id)
);

CREATE TABLE ocorrencias (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    numero_ticket bigint GENERATED ALWAYS AS IDENTITY UNIQUE,
    empresa_id uuid NOT NULL REFERENCES empresas(id),
    categoria text NOT NULL,
    prioridade text NOT NULL DEFAULT 'media',
    risco_imediato boolean NOT NULL DEFAULT false,
    identificado boolean NOT NULL DEFAULT false,
    status_interno status_interno NOT NULL DEFAULT 'recebido',
    status_publico status_publico NOT NULL DEFAULT 'recebido',
    responsavel_id uuid REFERENCES usuarios_internos(id),
    criada_em timestamptz NOT NULL DEFAULT now(),
    atualizada_em timestamptz NOT NULL DEFAULT now(),
    expira_em timestamptz
);

CREATE TABLE respostas (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    ocorrencia_id uuid NOT NULL REFERENCES ocorrencias(id) ON DELETE CASCADE,
    pergunta_id text NOT NULL,
    valor jsonb NOT NULL
);

CREATE TABLE identificacoes (
    ocorrencia_id uuid PRIMARY KEY REFERENCES ocorrencias(id) ON DELETE CASCADE,
    nome_cifrado bytea,
    email_cifrado bytea,
    retorno_por_email boolean NOT NULL DEFAULT false,
    chave_id text NOT NULL
);

CREATE TABLE protocolos (
    ocorrencia_id uuid PRIMARY KEY REFERENCES ocorrencias(id) ON DELETE CASCADE,
    hmac bytea NOT NULL UNIQUE CHECK (octet_length(hmac) = 32),
    chave_hmac_id text NOT NULL,
    expira_em timestamptz NOT NULL
);

CREATE TABLE mensagens (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    ocorrencia_id uuid NOT NULL REFERENCES ocorrencias(id) ON DELETE CASCADE,
    autor_tipo autor_mensagem NOT NULL,
    usuario_id uuid REFERENCES usuarios_internos(id),
    tipo tipo_mensagem NOT NULL,
    conteudo text NOT NULL CHECK (char_length(conteudo) BETWEEN 1 AND 4000),
    criada_em timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE atribuicoes (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    ocorrencia_id uuid NOT NULL REFERENCES ocorrencias(id) ON DELETE CASCADE,
    usuario_id uuid NOT NULL REFERENCES usuarios_internos(id),
    atribuida_por uuid NOT NULL REFERENCES usuarios_internos(id),
    motivo text,
    atribuida_em timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE auditoria (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    usuario_id uuid REFERENCES usuarios_internos(id),
    acao text NOT NULL,
    entidade text NOT NULL,
    entidade_id uuid,
    justificativa text,
    detalhes jsonb,
    quando timestamptz NOT NULL DEFAULT now()
);

CREATE INDEX ix_ocorrencias_status ON ocorrencias(status_interno, criada_em);
CREATE INDEX ix_mensagens_ocorrencia ON mensagens(ocorrencia_id, criada_em);

INSERT INTO empresas (nome) VALUES ('Empresa Demonstracao');
INSERT INTO formularios (empresa_id, nome, esquema)
SELECT id, 'Formulário de escuta',
'{"perguntas":[
 {"id":"q01_motivo","titulo":"Qual é o principal motivo do seu contato?","tipo":"escolha_unica","obrigatoria":true,"opcoes":["Acolhimento","Risco psicossocial","Assédio ou violência","Discriminação ou conflito","Conduta inadequada","Sugestão"]},
 {"id":"q02_relato","titulo":"O que você gostaria de compartilhar?","tipo":"texto_longo","obrigatoria":true},
 {"id":"q05_risco_imediato","titulo":"Existe risco imediato para sua segurança ou de outra pessoa?","tipo":"escolha_unica","obrigatoria":true,"opcoes":["Sim","Não","Não sei"]}
]}'
FROM empresas WHERE nome = 'Empresa Demonstracao';
INSERT INTO qr_codes (empresa_id, formulario_id, token_hash)
SELECT e.id, f.id, digest('demo', 'sha256')
FROM empresas e JOIN formularios f ON f.empresa_id = e.id
WHERE e.nome = 'Empresa Demonstracao';

INSERT INTO usuarios_internos (email, nome, senha_hash, perfil)
VALUES ('admin@essere.local', 'Administrador ESSERE', '$2y$12$ou4X/D3j2d4ZdW/wnvkCiuRctCe8jYG.sHC8sPVueNMKkApQ9ntIm', 'super_admin');
