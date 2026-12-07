import asyncio
import json
from concurrent.futures import ThreadPoolExecutor
from threading import Event
from datetime import datetime, timedelta, timezone

import httpx
import pytest

from kra_etims import platform_sessions
from kra_etims.exceptions import (
    KRAAuthorizationError, KRAeTIMSAuthError, RateLimitError, TIaaSUnavailableError,
)
from kra_etims.platform_sessions import AsyncPlatformSessions, PlatformSessions


@pytest.fixture
def clock(monkeypatch):
    class Clock(datetime):
        current = datetime(2026, 10, 22, tzinfo=timezone.utc)

        @classmethod
        def now(cls, tz=None):
            return cls.current.astimezone(tz)

    monkeypatch.setattr(platform_sessions, "datetime", Clock)
    return Clock


def session_data(clock, **changes):
    return {
        "accessToken": "branch-token",
        "expiresAt": (clock.current + timedelta(seconds=600)).isoformat(),
        "capabilityId": 9,
        "grantId": 4,
        "environment": "SANDBOX",
        "scopes": ["sale:create"],
        **changes,
    }


@pytest.mark.parametrize("changes", [
    {"grantId": 5},
    {"environment": "PRODUCTION"},
    {"scopes": ["sale:read"]},
    {"expiresAt": "2026-10-22T00:00:00"},
    {"expiresAt": "2026-10-22T00:00:00Z"},
    {"expiresAt": "2026-10-22T00:00:30Z"},
])
def test_sync_rejects_unusable_exchange_without_caching(httpx_mock, clock, changes):
    httpx_mock.add_response(json=session_data(clock, **changes))
    httpx_mock.add_response(json=session_data(clock))
    with PlatformSessions("platform-secret", base_url="https://taxid.test") as sessions:
        with pytest.raises(ValueError):
            sessions.session(4, environment="SANDBOX", scopes={"sale:create"})
        assert not sessions._cache
        assert sessions.session(4, environment="SANDBOX", scopes={"sale:create"}).capabilityId == 9


@pytest.mark.parametrize("changes", [
    {"grantId": 5},
    {"environment": "PRODUCTION"},
    {"scopes": ["sale:read"]},
    {"expiresAt": "2026-10-22T00:00:00"},
    {"expiresAt": "2026-10-22T00:00:00Z"},
    {"expiresAt": "2026-10-22T00:00:30Z"},
])
async def test_async_rejects_unusable_exchange_without_caching(httpx_mock, clock, changes):
    httpx_mock.add_response(json=session_data(clock, **changes))
    httpx_mock.add_response(json=session_data(clock))
    async with AsyncPlatformSessions("platform-secret", base_url="https://taxid.test") as sessions:
        with pytest.raises(ValueError):
            await sessions.session(4, environment="SANDBOX", scopes={"sale:create"})
        assert not sessions._cache
        assert (await sessions.session(4, environment="SANDBOX", scopes={"sale:create"})).capabilityId == 9


def test_sync_refresh_denial_and_failed_revocation_recover(httpx_mock, clock):
    selection = dict(environment="SANDBOX", scopes={"sale:create"})
    httpx_mock.add_response(json=session_data(clock))
    with PlatformSessions("platform-secret", base_url="https://taxid.test") as sessions:
        first = sessions.session(4, **selection)
        first.environment = "PRODUCTION"
        assert sessions.session(4, **selection).environment == "SANDBOX"
        clock.current += timedelta(seconds=570)
        httpx_mock.add_response(status_code=403)
        with pytest.raises(KRAAuthorizationError):
            sessions.session(4, **selection)
        assert not sessions._cache
        httpx_mock.add_response(json=session_data(clock, capabilityId=10))
        refreshed = sessions.session(4, **selection)
        httpx_mock.add_response(json=session_data(clock, grantId=5, capabilityId=11))
        other = sessions.session(5, **selection)
        httpx_mock.add_response(status_code=503)
        with pytest.raises(TIaaSUnavailableError):
            sessions.revoke(refreshed.capabilityId)
        assert sessions.session(5, **selection) == other
        assert all(s.capabilityId != 10 for s in sessions._cache.values())
        httpx_mock.add_response(status_code=204)
        sessions.revoke(refreshed.capabilityId)
        httpx_mock.add_response(json=session_data(clock, capabilityId=12))
        assert sessions.session(4, **selection).capabilityId == 12
    requests = httpx_mock.get_requests()
    assert requests[0].url.path == "/v2/platform/branch-sessions"
    assert requests[0].headers["Authorization"] == "Bearer platform-secret"
    assert json.loads(requests[0].content) == {"grantId": 4, "scopes": ["sale:create"], "ttlSeconds": 900}
    assert requests[4].url.path == requests[5].url.path == "/v2/platform/branch-sessions/10/revoke"


async def test_async_refresh_denial_and_failed_revocation_recover(httpx_mock, clock):
    selection = dict(environment="SANDBOX", scopes={"sale:create"})
    httpx_mock.add_response(json=session_data(clock))
    async with AsyncPlatformSessions("platform-secret", base_url="https://taxid.test") as sessions:
        first = await sessions.session(4, **selection)
        first.environment = "PRODUCTION"
        assert (await sessions.session(4, **selection)).environment == "SANDBOX"
        clock.current += timedelta(seconds=570)
        httpx_mock.add_response(status_code=403)
        with pytest.raises(KRAAuthorizationError):
            await sessions.session(4, **selection)
        assert not sessions._cache
        httpx_mock.add_response(json=session_data(clock, capabilityId=10))
        refreshed = await sessions.session(4, **selection)
        httpx_mock.add_response(json=session_data(clock, grantId=5, capabilityId=11))
        other = await sessions.session(5, **selection)
        httpx_mock.add_response(status_code=503)
        with pytest.raises(TIaaSUnavailableError):
            await sessions.revoke(refreshed.capabilityId)
        assert await sessions.session(5, **selection) == other
        assert all(s.capabilityId != 10 for s in sessions._cache.values())
        httpx_mock.add_response(status_code=204)
        await sessions.revoke(refreshed.capabilityId)
        httpx_mock.add_response(json=session_data(clock, capabilityId=12))
        assert (await sessions.session(4, **selection)).capabilityId == 12
    requests = httpx_mock.get_requests()
    assert requests[0].url.path == "/v2/platform/branch-sessions"
    assert requests[0].headers["Authorization"] == "Bearer platform-secret"
    assert json.loads(requests[0].content) == {"grantId": 4, "scopes": ["sale:create"], "ttlSeconds": 900}
    assert requests[4].url.path == requests[5].url.path == "/v2/platform/branch-sessions/10/revoke"


READ = dict(environment="SANDBOX", scopes={"device:read"})
BASE_URL = "https://taxid.test"
MINT_URL = BASE_URL + "/v2/platform/branch-sessions"
STATUS_URL = BASE_URL + "/v2/etims/device"


def test_slow_grant_does_not_block_other_grants(httpx_mock, clock):
    entered = Event()
    release = Event()

    def mint(request):
        grant_id = json.loads(request.content)["grantId"]
        if grant_id == 4:
            entered.set()
            assert release.wait(5)
        return httpx.Response(200, json=session_data(
            clock, grantId=grant_id, capabilityId=grant_id, scopes=["device:read"],
        ))

    httpx_mock.add_callback(mint, url=MINT_URL, is_reusable=True)
    with PlatformSessions("platform-secret", base_url=BASE_URL) as sessions:
        with ThreadPoolExecutor(max_workers=2) as pool:
            first = pool.submit(sessions.branch_client, 4, **READ)
            try:
                assert entered.wait(5)
                pool.submit(sessions.branch_client, 5, **READ).result(timeout=5)
            finally:
                release.set()
            first.result(timeout=5)


async def test_async_slow_grant_does_not_block_other_grants(httpx_mock, clock):
    entered = asyncio.Event()
    release = asyncio.Event()

    async def mint(request):
        grant_id = json.loads(request.content)["grantId"]
        if grant_id == 4:
            entered.set()
            await asyncio.wait_for(release.wait(), 5)
        return httpx.Response(200, json=session_data(
            clock, grantId=grant_id, capabilityId=grant_id, scopes=["device:read"],
        ))

    httpx_mock.add_callback(mint, url=MINT_URL, is_reusable=True)
    async with AsyncPlatformSessions("platform-secret", base_url=BASE_URL) as sessions:
        first = asyncio.create_task(sessions.branch_client(4, **READ))
        try:
            await asyncio.wait_for(entered.wait(), 5)
            await asyncio.wait_for(sessions.branch_client(5, **READ), 5)
        finally:
            release.set()
            await first


def add_branch_requests(httpx_mock, clock):
    httpx_mock.add_response(
        url=MINT_URL, json=session_data(clock, scopes=["device:read"]),
        headers={"Set-Cookie": "session=unexpected; Path=/"},
        match_headers={"Authorization": "Bearer platform-secret"},
    )
    httpx_mock.add_response(url=STATUS_URL, json={"initialized": True},
                            match_headers={"Authorization": "Bearer branch-token"})


def add_refresh_requests(httpx_mock, clock):
    httpx_mock.add_response(url=MINT_URL, json=session_data(
        clock, accessToken="fresh-branch-token", capabilityId=10, scopes=["device:read"],
    ), match_headers={"Authorization": "Bearer platform-secret"})
    httpx_mock.add_response(url=STATUS_URL, json={"initialized": True},
                            match_headers={"Authorization": "Bearer fresh-branch-token"})


def test_handed_out_client_refreshes_and_stays_revoked_after_failed_revoke(httpx_mock, clock):
    add_branch_requests(httpx_mock, clock)
    with PlatformSessions("platform-secret", base_url=BASE_URL) as sessions:
        original = sessions.session(4, **READ)
        branch = sessions.branch_client(4, **READ)
        assert branch.device_status() == {"initialized": True}
        branch.close()
        clock.current += timedelta(seconds=600)
        add_refresh_requests(httpx_mock, clock)
        assert branch.device_status() == {"initialized": True}
        revoke_url = MINT_URL + f"/{original.capabilityId}/revoke"
        httpx_mock.add_response(url=revoke_url, status_code=503, headers={"Retry-After": "7"})
        with pytest.raises(TIaaSUnavailableError) as failure:
            sessions.revoke(original.capabilityId)
        assert failure.value.retry_after_seconds == 7
        with pytest.raises(KRAAuthorizationError, match="revoked"):
            branch.device_status()
        httpx_mock.add_response(url=revoke_url, status_code=204)
        sessions.revoke(original.capabilityId)
    assert all("Cookie" not in request.headers for request in httpx_mock.get_requests())
    with pytest.raises(KRAeTIMSAuthError, match="closed"):
        sessions.session(4, **READ)


async def test_async_handed_out_client_observes_grant_revocation(httpx_mock, clock):
    add_branch_requests(httpx_mock, clock)
    async with AsyncPlatformSessions("platform-secret", base_url=BASE_URL) as sessions:
        branch = await sessions.branch_client(4, **READ)
        assert await branch.device_status() == {"initialized": True}
        await branch.aclose()
        clock.current += timedelta(seconds=600)
        add_refresh_requests(httpx_mock, clock)
        assert await branch.device_status() == {"initialized": True}
        httpx_mock.add_response(url=STATUS_URL, status_code=401)
        before = len(httpx_mock.get_requests())
        with pytest.raises(KRAeTIMSAuthError):
            await branch.device_status()
        assert len(httpx_mock.get_requests()) == before + 1
        await sessions.invalidate_grant(4)
        with pytest.raises(KRAAuthorizationError, match="revoked"):
            await branch.device_status()
        with pytest.raises(KRAAuthorizationError, match="revoked"):
            await sessions.branch_client(4, **READ)


@pytest.mark.parametrize(("status", "error_type"), [
    (401, KRAeTIMSAuthError), (403, KRAAuthorizationError),
    (429, RateLimitError), (500, TIaaSUnavailableError), (504, TIaaSUnavailableError),
])
async def test_session_failures_keep_taxid_code_and_retry_after(httpx_mock, status, error_type):
    httpx_mock.add_response(url=MINT_URL, status_code=status, is_reusable=True,
                            headers={"Retry-After": "12"},
                            json={"status": "ERROR", "code": "SESSION_ERROR", "message": "Unable to mint"})
    with PlatformSessions("example", base_url=BASE_URL) as sync_sessions:
        with pytest.raises(error_type, match="Unable to mint") as sync_failure:
            sync_sessions.session(4, **READ)
    async with AsyncPlatformSessions("example", base_url=BASE_URL) as async_sessions:
        with pytest.raises(error_type, match="Unable to mint") as async_failure:
            await async_sessions.session(4, **READ)
    for failure in (sync_failure, async_failure):
        assert failure.value.code == "SESSION_ERROR"
        assert failure.value.retry_after_seconds == 12


async def test_platform_sale_requires_explicit_key(httpx_mock, clock, minimal_invoice):
    httpx_mock.add_response(url=MINT_URL, json=session_data(clock), is_reusable=True)
    sale_scope = dict(environment="SANDBOX", scopes={"sale:create"})
    with PlatformSessions("platform-secret", base_url=BASE_URL) as sessions:
        branch = sessions.branch_client(4, **sale_scope)
        with pytest.raises(ValueError, match="explicit idempotency_key"):
            branch.submit_sale(minimal_invoice)
        with pytest.raises(ValueError, match="original idempotency_key"):
            branch.flush_offline_queue([minimal_invoice])
        httpx_mock.add_response(url=BASE_URL + "/v2/etims/sale", status_code=429,
                                match_headers={"Idempotency-Key": "merchant-order-42"})
        with pytest.raises(RateLimitError):
            branch.submit_sale(minimal_invoice, idempotency_key="merchant-order-42")
    async with AsyncPlatformSessions("platform-secret", base_url=BASE_URL) as sessions:
        branch_async = await sessions.branch_client(4, **sale_scope)
        with pytest.raises(ValueError, match="explicit idempotency_key"):
            await branch_async.submit_sale_typed(minimal_invoice, idempotency_key=" ")
        with pytest.raises(ValueError, match="original idempotency_key"):
            await branch_async.flush_offline_queue([minimal_invoice])
