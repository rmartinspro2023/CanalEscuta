ALTER TABLE qr_codes
    ADD COLUMN IF NOT EXISTS public_id text;

UPDATE qr_codes
SET public_id = 'demo-company-2026',
    token_hash = digest('demo-company-2026', 'sha256')
WHERE public_id IS NULL;

ALTER TABLE qr_codes
    ALTER COLUMN public_id SET NOT NULL;

CREATE UNIQUE INDEX IF NOT EXISTS uq_qr_public_id
    ON qr_codes(public_id);

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'ck_qr_public_id_format'
          AND conrelid = 'qr_codes'::regclass
    ) THEN
        ALTER TABLE qr_codes
            ADD CONSTRAINT ck_qr_public_id_format
            CHECK (public_id ~ '^[a-z0-9_-]{8,64}$');
    END IF;
END $$;
