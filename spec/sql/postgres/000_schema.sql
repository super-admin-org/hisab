-- What 010_core.sql expects to exist: the schemas, the company function behind row-level security, the application
-- role and the company table.
--
-- hisab_app is the role an application should be a member of in production: it owns nothing and cannot bypass
-- row-level security. Creating it needs the CREATEROLE privilege, unless a database administrator made it before.

CREATE SCHEMA IF NOT EXISTS acc;
CREATE SCHEMA IF NOT EXISTS app;

-- With no company set this returns NULL, so every policy hides every row.
CREATE OR REPLACE FUNCTION app.current_company() RETURNS bigint
  LANGUAGE sql STABLE
  AS $$ SELECT NULLIF(current_setting('app.company_id', true), '')::bigint $$;

DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'hisab_app') THEN
    CREATE ROLE hisab_app NOLOGIN NOBYPASSRLS;
  END IF;
END
$$;

GRANT USAGE ON SCHEMA acc, app TO hisab_app;
GRANT EXECUTE ON FUNCTION app.current_company() TO hisab_app;

CREATE SEQUENCE acc.company_id_seq;

CREATE TABLE acc.company (
  id               BIGINT       PRIMARY KEY DEFAULT nextval('acc.company_id_seq'),
  code             VARCHAR(20)  NOT NULL UNIQUE,
  legal_name       VARCHAR(200) NOT NULL,
  entity_type      VARCHAR(20)  NOT NULL,
  country_code     CHAR(2)      NOT NULL,
  localization     VARCHAR(10)  NOT NULL,
  base_currency    CHAR(3)      NOT NULL,
  fy_start_month   SMALLINT     NOT NULL,
  time_zone        VARCHAR(40)  NOT NULL,
  tin              VARCHAR(20),
  bin              VARCHAR(20),
  registration_no  VARCHAR(40),
  share_face_value DECIMAL(19,4),
  fund_accounting  BOOLEAN      NOT NULL DEFAULT FALSE,
  go_live_date     DATE,
  created_at_utc   TIMESTAMP    NOT NULL DEFAULT (now() AT TIME ZONE 'utc')
);
ALTER SEQUENCE acc.company_id_seq OWNED BY acc.company.id;

ALTER TABLE acc.company ENABLE ROW LEVEL SECURITY;
CREATE POLICY company_isolation ON acc.company
  USING (id = app.current_company())
  WITH CHECK (id = app.current_company());
