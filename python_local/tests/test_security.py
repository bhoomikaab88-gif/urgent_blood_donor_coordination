import time

from db import get_conn
from security import hash_password, verify_password
from tests.conftest import extract_csrf, login_as


def test_argon2_password_hashing_and_verification():
    hashed = hash_password("StrongPass@2026")
    assert hashed.startswith("$argon2")
    assert verify_password("StrongPass@2026", hashed) is True
    assert verify_password("WrongPass", hashed) is False


def test_security_headers_and_httponly_cookies(client):
    res = client.get("/")
    assert res.status_code == 200
    assert res.headers["X-Content-Type-Options"] == "nosniff"
    assert res.headers["X-Frame-Options"] == "DENY"
    assert "Content-Security-Policy" in res.headers
    assert "script-src 'self'" in res.headers["Content-Security-Policy"]

    cookies = "\n".join(res.headers.getlist("Set-Cookie"))
    assert "HttpOnly" in cookies
    assert "SameSite=Lax" in cookies


def test_csrf_rejected_on_all_mutating_routes(app_ctx):
    c = login_as(app_ctx.test_client(), "admin@bloodregistry.local")
    for route in ("/logout", "/request/action", "/admin/action"):
        r = c.post(route, data={"action": "anything"})
        assert r.status_code == 403, f"Expected 403 on {route}"


def test_login_rate_limiting_returns_429(app_ctx):
    app_ctx.config["RATELIMIT_LOGIN_MAX"] = 3
    c = app_ctx.test_client()
    r = c.get("/login")
    csrf = extract_csrf(r.get_data(as_text=True))

    for _ in range(3):
        resp = c.post("/login", data={"csrf_token": csrf, "email": "admin@bloodregistry.local", "password": "bad"})
        assert resp.status_code == 200

    blocked = c.post("/login", data={"csrf_token": csrf, "email": "admin@bloodregistry.local", "password": "bad"})
    assert blocked.status_code == 429
    assert "Retry-After" in blocked.headers


def test_register_rate_limiting_returns_429(app_ctx):
    app_ctx.config["RATELIMIT_REGISTER_MAX"] = 2
    c = app_ctx.test_client()
    r = c.get("/register")
    csrf = extract_csrf(r.get_data(as_text=True))

    for idx in range(2):
        resp = c.post("/register", data={
            "csrf_token": csrf,
            "role": "requester",
            "full_name": "Invalid",
            "email": "not-an-email",
            "phone": "123",
            "password": "short",
        })
        assert resp.status_code == 200

    blocked = c.post("/register", data={"csrf_token": csrf, "role": "requester", "full_name": "X"})
    assert blocked.status_code == 429


def test_session_idle_expiry_logs_user_out(app_ctx):
    c = login_as(app_ctx.test_client(), "requester@bloodregistry.local")
    with c.session_transaction() as sess:
        sess["last_seen_at"] = int(time.time()) - 4000  # well past 1800s idle timeout

    r = c.get("/dashboard")
    assert r.status_code == 302
    assert "/login" in r.location


def test_rbac_blocks_cross_role_access(app_ctx):
    c_req = login_as(app_ctx.test_client(), "requester@bloodregistry.local")
    csrf_req = extract_csrf(c_req.get("/dashboard").get_data(as_text=True))
    # Requester cannot hit admin or donor endpoints
    assert c_req.post("/admin/action", data={"csrf_token": csrf_req, "action": "verify_donor"}).status_code == 302
    assert c_req.post("/donor/action", data={"csrf_token": csrf_req, "action": "accept"}).status_code == 302

    # Unverified donor cannot submit requests
    c_unv = login_as(app_ctx.test_client(), "donor.new@bloodregistry.local")
    assert c_unv.get("/request/new").status_code == 302
