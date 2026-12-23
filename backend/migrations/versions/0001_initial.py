"""Initial schema with row-level tenant isolation.

Revision ID: 0001
Revises:
"""

import sqlalchemy as sa
from alembic import context, op

revision = "0001"
down_revision = None
branch_labels = None
depends_on = None

TENANT_TABLES = (
    "documents",
    "chunks",
    "ingest_jobs",
    "conversations",
    "messages",
    "usage_daily",
    "used_passes",
)
ALL_TABLES = ("sites", "api_keys", *TENANT_TABLES)

SITE_ID = "site_id uuid NOT NULL REFERENCES sites (id) ON DELETE CASCADE"
UUID_PK = "id uuid PRIMARY KEY DEFAULT gen_random_uuid()"
NOW = "timestamptz NOT NULL DEFAULT now()"

TABLES = (
    f"""
    CREATE TABLE sites (
        {UUID_PK},
        name text NOT NULL,
        allowed_origins text[] NOT NULL DEFAULT '{{}}',
        language text NOT NULL DEFAULT 'en',
        dont_know_text text NOT NULL DEFAULT 'Sorry, I could not find that on this site.',
        monthly_message_cap int NOT NULL DEFAULT 5000,
        max_concurrent_chats int NOT NULL DEFAULT 5,
        retention_days int NOT NULL DEFAULT 90,
        created_at {NOW}
    )
    """,
    f"""
    CREATE TABLE api_keys (
        kid text PRIMARY KEY,
        {SITE_ID},
        secret_hash text NOT NULL,
        pass_key_encrypted bytea NOT NULL,
        created_at {NOW},
        revoked_at timestamptz
    )
    """,
    # UNIQUE (site_id, id) on a parent lets the child's foreign key include site_id. Foreign key
    # checks bypass row-level security, so this is what stops a row pointing into another site.
    f"""
    CREATE TABLE documents (
        {UUID_PK},
        {SITE_ID},
        external_id text NOT NULL,
        title text NOT NULL,
        url text NOT NULL,
        type text,
        language text,
        modified_at timestamptz,
        content_hash text,
        status text NOT NULL DEFAULT 'indexed' CHECK (status IN ('indexed', 'failed')),
        error text,
        indexed_at timestamptz,
        UNIQUE (site_id, external_id),
        UNIQUE (site_id, id)
    )
    """,
    f"""
    CREATE TABLE chunks (
        {UUID_PK},
        {SITE_ID},
        document_id uuid NOT NULL,
        ordinal int NOT NULL,
        heading_path text NOT NULL DEFAULT '',
        text text NOT NULL,
        tsv tsvector,
        embedding vector(1024) NOT NULL,
        embedding_model text NOT NULL,
        FOREIGN KEY (site_id, document_id) REFERENCES documents (site_id, id) ON DELETE CASCADE
    )
    """,
    "CREATE INDEX chunks_tsv_idx ON chunks USING gin (tsv)",
    "CREATE INDEX chunks_site_document_idx ON chunks (site_id, document_id)",
    f"""
    CREATE TABLE ingest_jobs (
        id bigserial PRIMARY KEY,
        {SITE_ID},
        external_id text NOT NULL,
        action text NOT NULL,
        payload jsonb NOT NULL,
        status text NOT NULL DEFAULT 'queued'
            CHECK (status IN ('queued', 'running', 'done', 'failed')),
        attempts int NOT NULL DEFAULT 0,
        error text,
        run_after {NOW},
        created_at {NOW},
        updated_at {NOW}
    )
    """,
    # Only unfinished jobs are looked for, and the finished ones pile up.
    """
    CREATE INDEX ingest_jobs_open_idx ON ingest_jobs (site_id, external_id, id)
    WHERE status IN ('queued', 'running')
    """,
    f"""
    CREATE TABLE conversations (
        {UUID_PK},
        {SITE_ID},
        external_id uuid NOT NULL,
        visitor_id uuid NOT NULL,
        created_at {NOW},
        last_message_at {NOW},
        UNIQUE (site_id, external_id),
        UNIQUE (site_id, id)
    )
    """,
    f"""
    CREATE TABLE messages (
        {UUID_PK},
        {SITE_ID},
        conversation_id uuid NOT NULL,
        role text NOT NULL CHECK (role IN ('user', 'assistant')),
        content text NOT NULL,
        sources jsonb NOT NULL DEFAULT '[]',
        answered boolean NOT NULL DEFAULT true,
        created_at {NOW},
        FOREIGN KEY (site_id, conversation_id)
            REFERENCES conversations (site_id, id) ON DELETE CASCADE
    )
    """,
    """
    CREATE INDEX messages_conversation_idx ON messages (site_id, conversation_id, created_at)
    """,
    f"""
    CREATE TABLE usage_daily (
        {SITE_ID},
        day date NOT NULL,
        messages int NOT NULL DEFAULT 0,
        input_tokens int NOT NULL DEFAULT 0,
        output_tokens int NOT NULL DEFAULT 0,
        unanswered int NOT NULL DEFAULT 0,
        PRIMARY KEY (site_id, day)
    )
    """,
    f"""
    CREATE TABLE used_passes (
        jti uuid NOT NULL,
        {SITE_ID},
        expires_at timestamptz NOT NULL,
        PRIMARY KEY (site_id, jti)
    )
    """,
)

# SECURITY DEFINER runs it as the owner, so the worker can find a job before it knows the site.
# The owner must be a superuser or have BYPASSRLS, because row-level security is forced. Without
# either the queue would look empty for ever, so the function refuses instead.
# A job left running for 10 minutes is taken to be abandoned. A page's jobs run in id order:
# none is claimed while an older one is running or still to be retried. Apart from that, deletes go
# first: a removed page must not stay answerable because some site is indexing thousands of pages.
CLAIM_INGEST_JOB = """
CREATE FUNCTION claim_ingest_job() RETURNS TABLE (id bigint, site_id uuid)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp
AS $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_roles
        WHERE rolname = current_user AND (rolsuper OR rolbypassrls)
    ) THEN
        RAISE EXCEPTION 'claim_ingest_job() is owned by %, which is neither a superuser '
            'nor has BYPASSRLS, so it cannot see any job', current_user;
    END IF;

    RETURN QUERY
    UPDATE public.ingest_jobs AS job
    SET status = 'running', attempts = job.attempts + 1, updated_at = now()
    WHERE job.id = (
        SELECT due.id FROM public.ingest_jobs AS due
        WHERE (
            (due.status = 'queued' AND due.run_after <= now())
            OR (due.status = 'running' AND due.updated_at < now() - interval '10 minutes')
        )
        AND NOT EXISTS (
            SELECT 1 FROM public.ingest_jobs AS older
            WHERE older.site_id = due.site_id AND older.external_id = due.external_id
                AND older.id < due.id AND older.status IN ('queued', 'running')
        )
        ORDER BY (due.action <> 'delete'), due.id
        FOR UPDATE SKIP LOCKED
        LIMIT 1
    )
    RETURNING job.id, job.site_id;
END
$$
"""


def create_app_role() -> None:
    """Roles belong to the cluster, so it can exist already even when the database is new."""
    bind = op.get_bind()
    if bind.scalar(sa.text("SELECT 1 FROM pg_roles WHERE rolname = 'wprag_app'")):
        return
    password = context.config.attributes.get("app_db_password")
    if not password:
        raise RuntimeError("Set WPRAG_APP_DB_PASSWORD to create the wprag_app role")
    # CREATE ROLE takes no parameters, so let PostgreSQL do the quoting.
    statement = bind.scalar(
        sa.text("SELECT format('CREATE ROLE wprag_app LOGIN PASSWORD %L', CAST(:pw AS text))"),
        {"pw": password},
    )
    bind.exec_driver_sql(statement)


def upgrade() -> None:
    op.execute("CREATE EXTENSION IF NOT EXISTS vector")
    create_app_role()
    for statement in TABLES:
        op.execute(statement)

    # Named one by one, so the app gets no rights on alembic_version.
    op.execute("GRANT USAGE ON SCHEMA public TO wprag_app")
    op.execute(f"GRANT SELECT, INSERT, UPDATE, DELETE ON {', '.join(ALL_TABLES)} TO wprag_app")
    op.execute("GRANT USAGE ON ALL SEQUENCES IN SCHEMA public TO wprag_app")

    this_site = "site_id = nullif(current_setting('app.site_id', true), '')::uuid"
    for table in TENANT_TABLES:
        op.execute(f"ALTER TABLE {table} ENABLE ROW LEVEL SECURITY")
        op.execute(f"ALTER TABLE {table} FORCE ROW LEVEL SECURITY")
        op.execute(
            f"CREATE POLICY tenant_isolation ON {table}"
            f" USING ({this_site}) WITH CHECK ({this_site})"
        )

    op.execute(CLAIM_INGEST_JOB)
    op.execute("REVOKE ALL ON FUNCTION claim_ingest_job() FROM PUBLIC")
    op.execute("GRANT EXECUTE ON FUNCTION claim_ingest_job() TO wprag_app")


def downgrade() -> None:
    # The role and the extension stay: other databases may use them.
    op.execute("DROP FUNCTION claim_ingest_job()")
    for table in reversed(ALL_TABLES):
        op.execute(f"DROP TABLE {table}")
