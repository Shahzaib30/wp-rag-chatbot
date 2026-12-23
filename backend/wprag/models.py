"""ORM mappings. The schema itself is defined by the migrations."""

from datetime import date, datetime
from uuid import UUID

from pgvector.sqlalchemy import Vector
from sqlalchemy import (
    BigInteger,
    DateTime,
    FetchedValue,
    ForeignKey,
    Index,
    LargeBinary,
    Text,
    func,
)
from sqlalchemy.dialects.postgresql import ARRAY, JSONB, TSVECTOR
from sqlalchemy.orm import DeclarativeBase, Mapped, mapped_column

EMBEDDING_DIMENSIONS = 1024


def server_default(**kwargs):
    """A column the database fills in when the insert leaves it out."""
    return mapped_column(server_default=FetchedValue(), **kwargs)


class Base(DeclarativeBase):
    # Read server defaults back on insert; loading them lazily fails under asyncio.
    __mapper_args__ = {"eager_defaults": True}
    type_annotation_map = {
        str: Text,
        datetime: DateTime(timezone=True),
        bytes: LargeBinary,
        list[str]: ARRAY(Text),
        list: JSONB,
        dict: JSONB,
    }


class Site(Base):
    __tablename__ = "sites"

    id: Mapped[UUID] = server_default(primary_key=True)
    name: Mapped[str]
    allowed_origins: Mapped[list[str]] = server_default()
    language: Mapped[str] = server_default()
    dont_know_text: Mapped[str] = server_default()
    monthly_message_cap: Mapped[int] = server_default()
    max_concurrent_chats: Mapped[int] = server_default()
    retention_days: Mapped[int] = server_default()
    created_at: Mapped[datetime] = server_default()


class ApiKey(Base):
    __tablename__ = "api_keys"

    kid: Mapped[str] = mapped_column(primary_key=True)
    site_id: Mapped[UUID] = mapped_column(ForeignKey("sites.id"))
    secret_hash: Mapped[str]
    pass_key_encrypted: Mapped[bytes]
    created_at: Mapped[datetime] = server_default()
    revoked_at: Mapped[datetime | None]


class Document(Base):
    __tablename__ = "documents"

    id: Mapped[UUID] = server_default(primary_key=True)
    site_id: Mapped[UUID] = mapped_column(ForeignKey("sites.id"))
    external_id: Mapped[str]
    title: Mapped[str]
    url: Mapped[str]
    type: Mapped[str | None]
    language: Mapped[str | None]
    modified_at: Mapped[datetime | None]
    content_hash: Mapped[str | None]
    status: Mapped[str] = server_default()
    error: Mapped[str | None]
    indexed_at: Mapped[datetime | None]


class Chunk(Base):
    __tablename__ = "chunks"

    id: Mapped[UUID] = server_default(primary_key=True)
    site_id: Mapped[UUID] = mapped_column(ForeignKey("sites.id"))
    document_id: Mapped[UUID] = mapped_column(ForeignKey("documents.id"))
    ordinal: Mapped[int]
    heading_path: Mapped[str] = server_default()
    text: Mapped[str]
    tsv: Mapped[str | None] = mapped_column(TSVECTOR)
    embedding = mapped_column(Vector(EMBEDDING_DIMENSIONS), nullable=False)
    embedding_model: Mapped[str]


class IngestJob(Base):
    __tablename__ = "ingest_jobs"

    id: Mapped[int] = mapped_column(BigInteger, primary_key=True)
    site_id: Mapped[UUID] = mapped_column(ForeignKey("sites.id"))
    external_id: Mapped[str]
    action: Mapped[str]
    payload: Mapped[dict]
    status: Mapped[str] = server_default()
    attempts: Mapped[int] = server_default()
    error: Mapped[str | None]
    run_after: Mapped[datetime] = server_default()
    created_at: Mapped[datetime] = server_default()
    updated_at: Mapped[datetime] = server_default(onupdate=func.now())


class Conversation(Base):
    __tablename__ = "conversations"

    id: Mapped[UUID] = server_default(primary_key=True)
    site_id: Mapped[UUID] = mapped_column(ForeignKey("sites.id"))
    external_id: Mapped[UUID]
    visitor_id: Mapped[UUID]
    created_at: Mapped[datetime] = server_default()
    last_message_at: Mapped[datetime] = server_default()


class Message(Base):
    __tablename__ = "messages"
    __table_args__ = (
        Index("messages_conversation_idx", "site_id", "conversation_id", "created_at"),
    )

    id: Mapped[UUID] = server_default(primary_key=True)
    site_id: Mapped[UUID] = mapped_column(ForeignKey("sites.id"))
    conversation_id: Mapped[UUID] = mapped_column(ForeignKey("conversations.id"))
    role: Mapped[str]
    content: Mapped[str]
    sources: Mapped[list] = server_default()
    answered: Mapped[bool] = server_default()
    created_at: Mapped[datetime] = server_default()


class UsageDaily(Base):
    __tablename__ = "usage_daily"

    site_id: Mapped[UUID] = mapped_column(ForeignKey("sites.id"), primary_key=True)
    day: Mapped[date] = mapped_column(primary_key=True)
    messages: Mapped[int] = server_default()
    input_tokens: Mapped[int] = server_default()
    output_tokens: Mapped[int] = server_default()
    unanswered: Mapped[int] = server_default()


class UsedPass(Base):
    __tablename__ = "used_passes"

    site_id: Mapped[UUID] = mapped_column(ForeignKey("sites.id"), primary_key=True)
    jti: Mapped[UUID] = mapped_column(primary_key=True)
    expires_at: Mapped[datetime]
