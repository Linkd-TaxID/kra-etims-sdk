"""Platform credentials mint scoped capabilities for branch clients."""
from __future__ import annotations

import asyncio
import threading
from _thread import LockType
from collections.abc import Callable
from dataclasses import dataclass
from datetime import datetime, timedelta, timezone
from http.cookiejar import CookieJar, DefaultCookiePolicy
from typing import Generic, Literal, TYPE_CHECKING, TypeVar

import httpx
from pydantic import BaseModel, ConfigDict, Field, SecretStr, field_validator

from ._base_client import _BaseKRAeTIMSClient
from .exceptions import (
    KRAAuthorizationError,
    KRAeTIMSAuthError,
    KRAeTIMSError,
    RateLimitError,
    TIaaSUnavailableError,
)

if TYPE_CHECKING:
    from .async_client import AsyncKRAeTIMSClient
    from .client import KRAeTIMSClient

Environment = Literal["SANDBOX", "PRODUCTION"]
Selection = tuple[int, Environment, frozenset[str]]
Lock = TypeVar("Lock")
_REFRESH_BUFFER = timedelta(seconds=30)
_SESSIONS_PATH = "/v2/platform/branch-sessions"


class BranchSession(BaseModel):
    model_config = ConfigDict(extra="forbid", hide_input_in_errors=True)
    accessToken: SecretStr
    expiresAt: datetime
    capabilityId: int = Field(gt=0)
    grantId: int = Field(gt=0)
    environment: Environment
    scopes: frozenset[str]

    @field_validator("expiresAt")
    @classmethod
    def timezone_required(cls, value: datetime) -> datetime:
        if value.tzinfo is None or value.utcoffset() is None:
            raise ValueError("Session expiry requires a time zone")
        return value


def _positive_id(value: int, kind: str) -> None:
    if isinstance(value, bool) or not isinstance(value, int) or value < 1:
        raise ValueError(f"Positive {kind} ID required")


def _selection(grant_id: int, environment: Environment, scopes: set[str]) -> Selection:
    _positive_id(grant_id, "operator-issued grant")
    if not isinstance(scopes, (set, frozenset)):
        raise ValueError("Scopes must be an explicit set")
    if environment not in {"SANDBOX", "PRODUCTION"} or not scopes or any(
        not isinstance(scope, str) or not scope.strip() for scope in scopes
    ):
        raise ValueError("Explicit environment and nonempty scopes required")
    return grant_id, environment, frozenset(scopes)


def _fresh(session: BranchSession) -> bool:
    return session.expiresAt > datetime.now(timezone.utc) + _REFRESH_BUFFER


def _check_response(response: httpx.Response) -> None:
    if response.is_success:
        return
    _, message, code = _BaseKRAeTIMSClient._error_fields(response)
    status = response.status_code
    error_type = {
        401: KRAeTIMSAuthError,
        403: KRAAuthorizationError,
        429: RateLimitError,
    }.get(status, TIaaSUnavailableError if status >= 500 else KRAeTIMSError)
    error = error_type(f"TaxID platform session request failed (HTTP {status}): {message}")
    error.code = code
    error.retry_after = response.headers.get("Retry-After")
    error.http_status = status
    raise error


@dataclass
class _Grant(Generic[Lock]):
    lock: Lock
    generation: int = 0
    disabled: bool = False


class _SessionState(Generic[Lock]):
    def __init__(self, platform_secret: str, base_url: str, lock_factory: Callable[[], Lock]):
        if not platform_secret.strip() or not base_url.strip():
            raise ValueError("Explicit platform credential and TaxID URL required")
        self._base_url = base_url.strip().rstrip("/")
        self._platform_headers = {"Authorization": f"Bearer {platform_secret}"}
        self._lock_factory = lock_factory
        self._closed = False
        self._state_lock = threading.Lock()
        self._grants: dict[int, _Grant[Lock]] = {}
        self._cache: dict[Selection, BranchSession] = {}
        # Retain IDs returned by session() so a caller can revoke one after refresh.
        self._issued: dict[int, int] = {}

    def _require_open(self) -> None:
        if self._closed:
            raise KRAeTIMSAuthError("Platform session manager is closed")

    def _grant(self, grant_id: int) -> _Grant[Lock]:
        with self._state_lock:
            self._require_open()
            if grant_id not in self._grants:
                self._grants[grant_id] = _Grant(self._lock_factory())
            return self._grants[grant_id]

    def _cached(
        self, selection: Selection, grant: _Grant[Lock], generation: int | None
    ) -> BranchSession | None:
        if grant.disabled or (generation is not None and generation != grant.generation):
            raise KRAAuthorizationError("This branch client has been revoked")
        with self._state_lock:
            self._require_open()
            cached = self._cache.get(selection)
            if cached is not None and not _fresh(cached):
                del self._cache[selection]
                return None
            return cached

    def _store(self, response: httpx.Response, selection: Selection) -> BranchSession:
        session = BranchSession.model_validate_json(response.content)
        if (session.grantId, session.environment, session.scopes) != selection:
            raise ValueError("Session does not match the requested grant, environment and scopes")
        if not session.accessToken.get_secret_value().strip() or not _fresh(session):
            raise ValueError("Session token is empty or expiry is too close")
        with self._state_lock:
            self._require_open()
            self._cache[selection] = session
        return session

    def _expose(self, session: BranchSession) -> BranchSession:
        with self._state_lock:
            self._require_open()
            self._issued[session.capabilityId] = session.grantId
        return session.model_copy(deep=True)

    def _owner(self, capability_id: int) -> int | None:
        _positive_id(capability_id, "capability")
        with self._state_lock:
            self._require_open()
            grant_id = self._issued.get(capability_id)
            if grant_id is None:
                grant_id = next(
                    (session.grantId for session in self._cache.values()
                     if session.capabilityId == capability_id),
                    None,
                )
            return grant_id

    def _invalidate(self, grant_id: int, grant: _Grant[Lock]) -> None:
        grant.generation += 1
        with self._state_lock:
            for selection in tuple(self._cache):
                if selection[0] == grant_id:
                    del self._cache[selection]

    def _forget(self, capability_id: int) -> None:
        with self._state_lock:
            self._issued.pop(capability_id, None)

    def _close_state(self) -> bool:
        with self._state_lock:
            if self._closed:
                return False
            self._closed = True
            self._cache.clear()
            self._issued.clear()
            self._grants.clear()
            return True

    @staticmethod
    def _session_request(selection: Selection) -> dict[str, int | list[str]]:
        return {"grantId": selection[0], "scopes": sorted(selection[2]), "ttlSeconds": 900}


class PlatformSessions(_SessionState[LockType]):
    """Own a connection pool and refresh scoped tokens for multiple grants."""

    def __init__(self, platform_secret: str, *, base_url: str):
        super().__init__(platform_secret, base_url, threading.Lock)
        self._http = httpx.Client(
            base_url=self._base_url, timeout=30,
            cookies=CookieJar(policy=DefaultCookiePolicy(allowed_domains=())),
        )

    def __enter__(self) -> PlatformSessions:
        return self

    def __exit__(self, *_: object) -> None:
        self.close()

    def close(self) -> None:
        if self._close_state():
            self._http.close()

    def _post(self, path: str, data: dict[str, int | list[str]] | None = None) -> httpx.Response:
        try:
            response = self._http.post(path, json=data, headers=self._platform_headers)
        except httpx.RequestError as exc:
            raise TIaaSUnavailableError("TaxID platform session endpoint unreachable") from exc
        _check_response(response)
        return response

    def _session(
        self, selection: Selection, grant: _Grant[LockType], generation: int | None = None
    ) -> BranchSession:
        cached = self._cached(selection, grant, generation)
        if cached is not None:
            return cached
        return self._store(self._post(_SESSIONS_PATH, self._session_request(selection)), selection)

    def session(self, grant_id: int, *, environment: Environment, scopes: set[str]) -> BranchSession:
        selection = _selection(grant_id, environment, scopes)
        grant = self._grant(grant_id)
        with grant.lock:
            return self._expose(self._session(selection, grant))

    def branch_client(
        self, grant_id: int, *, environment: Environment, scopes: set[str]
    ) -> KRAeTIMSClient:
        from .client import KRAeTIMSClient

        selection = _selection(grant_id, environment, scopes)
        grant = self._grant(grant_id)
        with grant.lock:
            self._session(selection, grant)
            generation = grant.generation

        def token() -> str:
            with grant.lock:
                return self._session(selection, grant, generation).accessToken.get_secret_value()

        return KRAeTIMSClient(base_url=self._base_url, http_client=self._http, _branch_token=token)

    def revoke(self, capability_id: int) -> None:
        """Revoke a capability and invalidate this manager's clients for its grant."""
        path = f"{_SESSIONS_PATH}/{capability_id}/revoke"
        grant_id = self._owner(capability_id)
        if grant_id is None:
            self._post(path)
            return
        grant = self._grant(grant_id)
        with grant.lock:
            self._invalidate(grant_id, grant)
            self._post(path)
            self._forget(capability_id)

    def invalidate_grant(self, grant_id: int) -> None:
        """Disable this manager's access to a grant after an operator revokes it."""
        _positive_id(grant_id, "operator-issued grant")
        grant = self._grant(grant_id)
        with grant.lock:
            grant.disabled = True
            self._invalidate(grant_id, grant)


class AsyncPlatformSessions(_SessionState[asyncio.Lock]):
    """Own a connection pool for branch clients sharing a single event loop."""

    def __init__(self, platform_secret: str, *, base_url: str):
        super().__init__(platform_secret, base_url, asyncio.Lock)
        self._http = httpx.AsyncClient(
            base_url=self._base_url, timeout=30,
            cookies=CookieJar(policy=DefaultCookiePolicy(allowed_domains=())),
        )

    async def __aenter__(self) -> AsyncPlatformSessions:
        return self

    async def __aexit__(self, *_: object) -> None:
        await self.close()

    async def close(self) -> None:
        if self._close_state():
            await self._http.aclose()

    async def _post(self, path: str, data: dict[str, int | list[str]] | None = None) -> httpx.Response:
        try:
            response = await self._http.post(path, json=data, headers=self._platform_headers)
        except httpx.RequestError as exc:
            raise TIaaSUnavailableError("TaxID platform session endpoint unreachable") from exc
        _check_response(response)
        return response

    async def _session(
        self, selection: Selection, grant: _Grant[asyncio.Lock], generation: int | None = None
    ) -> BranchSession:
        cached = self._cached(selection, grant, generation)
        if cached is not None:
            return cached
        response = await self._post(_SESSIONS_PATH, self._session_request(selection))
        return self._store(response, selection)

    async def session(
        self, grant_id: int, *, environment: Environment, scopes: set[str]
    ) -> BranchSession:
        selection = _selection(grant_id, environment, scopes)
        grant = self._grant(grant_id)
        async with grant.lock:
            return self._expose(await self._session(selection, grant))

    async def branch_client(
        self, grant_id: int, *, environment: Environment, scopes: set[str]
    ) -> AsyncKRAeTIMSClient:
        from .async_client import AsyncKRAeTIMSClient

        selection = _selection(grant_id, environment, scopes)
        grant = self._grant(grant_id)
        async with grant.lock:
            await self._session(selection, grant)
            generation = grant.generation

        async def token() -> str:
            async with grant.lock:
                session = await self._session(selection, grant, generation)
                return session.accessToken.get_secret_value()

        return AsyncKRAeTIMSClient(base_url=self._base_url, http_client=self._http, _branch_token=token)

    async def revoke(self, capability_id: int) -> None:
        """Revoke a capability and invalidate this manager's clients for its grant."""
        path = f"{_SESSIONS_PATH}/{capability_id}/revoke"
        grant_id = self._owner(capability_id)
        if grant_id is None:
            await self._post(path)
            return
        grant = self._grant(grant_id)
        async with grant.lock:
            self._invalidate(grant_id, grant)
            await self._post(path)
            self._forget(capability_id)

    async def invalidate_grant(self, grant_id: int) -> None:
        """Disable this manager's access to a grant after an operator revokes it."""
        _positive_id(grant_id, "operator-issued grant")
        grant = self._grant(grant_id)
        async with grant.lock:
            grant.disabled = True
            self._invalidate(grant_id, grant)
