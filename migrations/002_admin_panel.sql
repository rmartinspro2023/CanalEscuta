CREATE TABLE IF NOT EXISTS atribuicoes (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    ocorrencia_id uuid NOT NULL REFERENCES ocorrencias(id) ON DELETE CASCADE,
    usuario_id uuid NOT NULL REFERENCES usuarios_internos(id),
    atribuida_por uuid NOT NULL REFERENCES usuarios_internos(id),
    motivo text,
    atribuida_em timestamptz NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS ix_atribuicoes_ocorrencia
    ON atribuicoes(ocorrencia_id, atribuida_em);
