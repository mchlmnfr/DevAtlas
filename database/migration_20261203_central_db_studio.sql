-- Central DB Studio V1: PostgreSQL-only offline state. No MSSQL operations.
SET search_path TO toolkit, public;
BEGIN;
CREATE TABLE IF NOT EXISTS cdbs_environments (
    environment_key varchar(40) PRIMARY KEY CHECK (environment_key ~ '^[a-z][a-z0-9_-]{0,39}$'),
    label varchar(80) NOT NULL CHECK (length(trim(label))>0),
    current_snapshot_id uuid,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE IF NOT EXISTS cdbs_snapshots (
    id uuid PRIMARY KEY,
    environment_key varchar(40) NOT NULL REFERENCES cdbs_environments(environment_key),
    snapshot_uuid uuid NOT NULL,
    captured_at timestamptz NOT NULL,
    imported_at timestamptz NOT NULL DEFAULT now(),
    imported_by integer REFERENCES users(user_id) ON DELETE SET NULL,
    wire_sha256 char(64) NOT NULL CHECK (wire_sha256 ~ '^[0-9a-f]{64}$'),
    -- Serialized JSON TEXT preserves escaped U+0000; do not cast the payload to JSONB.
    payload_text text NOT NULL,
    counts_json jsonb NOT NULL,
    UNIQUE(environment_key,snapshot_uuid), UNIQUE(environment_key,id)
);
DO $$ BEGIN
    IF NOT EXISTS(SELECT 1 FROM pg_constraint WHERE conrelid='cdbs_environments'::regclass AND conname='cdbs_current_snapshot_fk') THEN
        ALTER TABLE cdbs_environments ADD CONSTRAINT cdbs_current_snapshot_fk
        FOREIGN KEY(environment_key,current_snapshot_id) REFERENCES cdbs_snapshots(environment_key,id);
    END IF;
END $$;
CREATE TABLE IF NOT EXISTS cdbs_drafts (
    id uuid PRIMARY KEY,
    environment_key varchar(40) NOT NULL REFERENCES cdbs_environments(environment_key),
    report_code varchar(12) NOT NULL CHECK(report_code ~ '^RPT-[0-9]{4}-[0-9]{3}$'),
    current_version integer NOT NULL CHECK(current_version>0),
    created_by integer REFERENCES users(user_id) ON DELETE SET NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE IF NOT EXISTS cdbs_draft_versions (
    draft_id uuid NOT NULL REFERENCES cdbs_drafts(id),
    version integer NOT NULL CHECK(version>0),
    baseline_snapshot_id uuid NOT NULL REFERENCES cdbs_snapshots(id),
    payload_text text NOT NULL,
    payload_sha256 char(64) NOT NULL,
    created_by integer REFERENCES users(user_id) ON DELETE SET NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY(draft_id,version)
);
CREATE TABLE IF NOT EXISTS cdbs_approvals (
    id uuid PRIMARY KEY,
    draft_id uuid NOT NULL,
    version integer NOT NULL,
    snapshot_id uuid NOT NULL REFERENCES cdbs_snapshots(id),
    payload_sha256 char(64) NOT NULL,
    approved_by integer REFERENCES users(user_id) ON DELETE SET NULL,
    approved_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY(draft_id,version) REFERENCES cdbs_draft_versions(draft_id,version)
);
CREATE TABLE IF NOT EXISTS cdbs_exports (
    id uuid PRIMARY KEY,
    environment_key varchar(40) NOT NULL REFERENCES cdbs_environments(environment_key),
    snapshot_id uuid NOT NULL REFERENCES cdbs_snapshots(id),
    draft_id uuid NOT NULL,
    version integer NOT NULL,
    mode varchar(7) NOT NULL CHECK(mode IN ('preview','commit')),
    approval_id uuid REFERENCES cdbs_approvals(id),
    sql_text text NOT NULL,
    sql_sha256 char(64) NOT NULL,
    exported_by integer REFERENCES users(user_id) ON DELETE SET NULL,
    exported_at timestamptz NOT NULL DEFAULT now(),
    CHECK(mode='preview' OR approval_id IS NOT NULL),
    FOREIGN KEY(draft_id,version) REFERENCES cdbs_draft_versions(draft_id,version)
);
CREATE TABLE IF NOT EXISTS cdbs_receipts (
    id uuid PRIMARY KEY,
    export_id uuid NOT NULL REFERENCES cdbs_exports(id),
    reported_status varchar(9) NOT NULL CHECK(reported_status IN ('committed','failed')),
    execution_uuid uuid,
    recorded_by integer REFERENCES users(user_id) ON DELETE SET NULL,
    recorded_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE IF NOT EXISTS cdbs_reconciliations (
    id uuid PRIMARY KEY,
    export_id uuid NOT NULL REFERENCES cdbs_exports(id),
    snapshot_id uuid NOT NULL REFERENCES cdbs_snapshots(id),
    result_text text NOT NULL,
    recorded_by integer REFERENCES users(user_id) ON DELETE SET NULL,
    recorded_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE IF NOT EXISTS cdbs_events (
    id bigserial PRIMARY KEY,
    actor_id integer REFERENCES users(user_id) ON DELETE SET NULL,
    action varchar(40) NOT NULL,
    object_id uuid,
    details_json jsonb NOT NULL DEFAULT '{}',
    occurred_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS cdbs_snapshots_environment ON cdbs_snapshots(environment_key,captured_at DESC);
CREATE INDEX IF NOT EXISTS cdbs_drafts_environment ON cdbs_drafts(environment_key,updated_at DESC);
CREATE INDEX IF NOT EXISTS cdbs_exports_environment ON cdbs_exports(environment_key,exported_at DESC);
-- Evidence is append-only, except nullable account references after account deletion.
CREATE OR REPLACE FUNCTION cdbs_keep_evidence() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN
    IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Central DB Studio evidence is append-only'; END IF;
    IF (to_jsonb(NEW)-'imported_by'-'created_by'-'approved_by'-'exported_by'-'recorded_by'-'actor_id')
       IS DISTINCT FROM (to_jsonb(OLD)-'imported_by'-'created_by'-'approved_by'-'exported_by'-'recorded_by'-'actor_id') THEN
        RAISE EXCEPTION 'Central DB Studio evidence is immutable';
    END IF;
    RETURN NEW;
END $$;
DO $$ DECLARE t text; BEGIN
    FOREACH t IN ARRAY ARRAY['cdbs_snapshots','cdbs_draft_versions','cdbs_approvals','cdbs_exports','cdbs_receipts','cdbs_reconciliations','cdbs_events'] LOOP
        IF NOT EXISTS(SELECT 1 FROM pg_trigger WHERE tgrelid=to_regclass(t) AND tgname='cdbs_immutable') THEN
            EXECUTE format('CREATE TRIGGER cdbs_immutable BEFORE UPDATE OR DELETE ON %I FOR EACH ROW EXECUTE FUNCTION cdbs_keep_evidence()',t);
        END IF;
    END LOOP;
END $$;
INSERT INTO role_permissions(role_key,module,permission,is_allowed)
SELECT r.role_key,'centraldbstudio',p.permission,r.role_key='admin'
FROM app_roles r CROSS JOIN (VALUES('view'),('create'),('edit'),('export'),('review')) p(permission)
ON CONFLICT(role_key,module,permission) DO NOTHING;
COMMIT;
