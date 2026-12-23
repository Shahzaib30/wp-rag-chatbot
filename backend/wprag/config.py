from functools import lru_cache

from pydantic import Field
from pydantic_settings import BaseSettings, SettingsConfigDict


class Settings(BaseSettings):
    model_config = SettingsConfigDict(
        env_prefix="WPRAG_",
        # A validation error would otherwise print the keys it was given into the logs.
        hide_input_in_errors=True,
    )

    database_url: str
    owner_database_url: str | None = None  # for the migrations only
    master_key: str  # Fernet key
    operator_token: str = ""  # for the API only, which refuses to start without it
    deepseek_api_key: str = Field("", validation_alias="DEEPSEEK_API_KEY")
    llm_base_url: str = "https://api.deepseek.com"
    llm_model: str = "deepseek-flash"
    llm_extra_body: dict = {"thinking": {"type": "disabled"}}
    model_cache_dir: str = "/models"
    embedding_model: str = "Qwen/Qwen3-Embedding-0.6B-Q"
    rerank_model: str = "Xenova/ms-marco-MiniLM-L-6-v2"
    rerank_candidates: int = 20
    rerank_keep: int = 6
    rerank_threshold: float = 0.0
    max_message_chars: int = 1000
    max_ingest_bytes: int = 5_000_000


@lru_cache
def get_settings() -> Settings:
    return Settings()
