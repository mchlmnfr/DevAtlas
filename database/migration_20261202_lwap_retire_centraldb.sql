-- Add the requested leave code without discarding custom leave types or historical records.
SET search_path TO toolkit, public;
BEGIN;
DO $$
DECLARE
    column_number smallint;
    code_type oid;
    code_width integer;
    rule record;
BEGIN
    SELECT attnum,atttypid,atttypmod INTO column_number,code_type,code_width
    FROM pg_attribute WHERE attrelid='daily_logs'::regclass AND attname='leave_type' AND NOT attisdropped;
    IF column_number IS NULL THEN RAISE EXCEPTION 'daily_logs.leave_type is missing'; END IF;
    IF code_type IN ('varchar'::regtype,'bpchar'::regtype) AND code_width>0 AND code_width-4<4 THEN
        ALTER TABLE daily_logs ALTER COLUMN leave_type TYPE varchar(4);
    ELSIF code_type NOT IN ('varchar'::regtype,'bpchar'::regtype,'text'::regtype) THEN
        RAISE EXCEPTION 'Unsupported leave_type storage type; review the installed schema';
    END IF;
    -- Only extend checks on the leave code itself. Preserve all cross-field period/hour rules.
    FOR rule IN SELECT conname,pg_get_expr(conbin,conrelid) expression,convalidated
                FROM pg_constraint WHERE conrelid='daily_logs'::regclass AND contype='c'
                AND conkey=ARRAY[column_number]::smallint[]
    LOOP
        IF position(quote_literal('LWAP') IN rule.expression)=0 THEN
            EXECUTE format('ALTER TABLE daily_logs DROP CONSTRAINT %I',rule.conname);
            EXECUTE format('ALTER TABLE daily_logs ADD CONSTRAINT %I CHECK ((%s) OR leave_type=%L) NOT VALID',rule.conname,rule.expression,'LWAP');
            IF rule.convalidated THEN EXECUTE format('ALTER TABLE daily_logs VALIDATE CONSTRAINT %I',rule.conname); END IF;
        END IF;
    END LOOP;
END $$;
-- Retire module grants only. Retain former module tables, evidence and audit history.
DELETE FROM role_permissions WHERE module='centraldb';
COMMIT;
