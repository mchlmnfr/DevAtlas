-- Application drafts only. No SQL Server data, identifiers, credentials or seed reports.
SET search_path TO toolkit, public;
BEGIN;
CREATE TABLE IF NOT EXISTS centraldb_drafts (
    draft_id bigserial PRIMARY KEY,
    owner_id integer NOT NULL REFERENCES users(user_id),
    version integer NOT NULL CHECK (version > 0),
    title text NOT NULL,
    document jsonb NOT NULL,
    document_hash varchar(64) NOT NULL,
    updated_by integer NOT NULL REFERENCES users(user_id),
    updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE IF NOT EXISTS centraldb_versions (
    draft_id bigint NOT NULL REFERENCES centraldb_drafts(draft_id),
    version integer NOT NULL,
    document jsonb NOT NULL,
    document_hash varchar(64) NOT NULL,
    saved_by integer NOT NULL REFERENCES users(user_id),
    saved_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY(draft_id,version)
);
CREATE TABLE IF NOT EXISTS centraldb_approvals (
    approval_id uuid PRIMARY KEY,
    draft_id bigint NOT NULL,
    draft_version integer NOT NULL,
    document_hash varchar(64) NOT NULL,
    synchronize boolean NOT NULL,
    tested_export_id uuid NOT NULL,
    target_server text NOT NULL,
    reason text NOT NULL CHECK(length(reason) BETWEEN 10 AND 1000),
    approved_by integer NOT NULL REFERENCES users(user_id),
    approved_at timestamptz NOT NULL DEFAULT now(),
    consumed_at timestamptz,
    FOREIGN KEY(draft_id,draft_version) REFERENCES centraldb_versions(draft_id,version)
);
CREATE TABLE IF NOT EXISTS centraldb_exports (
    export_id uuid PRIMARY KEY,
    draft_id bigint,
    draft_version integer,
    document_hash varchar(64) NOT NULL,
    mode varchar(10) NOT NULL CHECK(mode IN('rollback','commit','snapshot')),
    synchronize boolean NOT NULL DEFAULT false,
    approval_id uuid UNIQUE REFERENCES centraldb_approvals(approval_id),
    target_server text,
    sql_text text NOT NULL,
    sql_hash varchar(64) NOT NULL,
    created_by integer NOT NULL REFERENCES users(user_id),
    created_at timestamptz NOT NULL DEFAULT now(),
    status varchar(24) NOT NULL DEFAULT 'generated' CHECK(status IN('generated','test_passed','committed','failed','snapshot_imported')),
    FOREIGN KEY(draft_id,draft_version) REFERENCES centraldb_versions(draft_id,version),
    CHECK((mode='snapshot' AND draft_id IS NULL AND draft_version IS NULL) OR
          (mode<>'snapshot' AND draft_id IS NOT NULL AND draft_version IS NOT NULL)),
    CHECK((mode='commit') = (approval_id IS NOT NULL))
);
CREATE TABLE IF NOT EXISTS centraldb_imports (
    import_id bigserial PRIMARY KEY,
    export_id uuid NOT NULL UNIQUE REFERENCES centraldb_exports(export_id),
    content_hash varchar(64) NOT NULL,
    payload jsonb NOT NULL,
    imported_by integer NOT NULL REFERENCES users(user_id),
    imported_at timestamptz NOT NULL DEFAULT now()
);
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='centraldb_approvals'::regclass AND conname='fk_centraldb_approval_test') THEN
        ALTER TABLE centraldb_approvals ADD CONSTRAINT fk_centraldb_approval_test FOREIGN KEY(tested_export_id) REFERENCES centraldb_exports(export_id);
    END IF;
END $$;
CREATE INDEX IF NOT EXISTS ix_centraldb_exports_draft ON centraldb_exports(draft_id,draft_version,created_at);
INSERT INTO role_permissions(role_key,module,permission,is_allowed)
SELECT r.role_key,'centraldb',p.permission,r.role_key='admin'
FROM app_roles r CROSS JOIN (VALUES('view'),('create'),('edit'),('export'),('review')) p(permission)
ON CONFLICT(role_key,module,permission) DO NOTHING;
COMMIT;
