import os
import re
import sys

import pytest

ROOT_DIR = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if ROOT_DIR not in sys.path:
    sys.path.insert(0, ROOT_DIR)

from app import create_app  # noqa: E402
from db import get_conn  # noqa: E402
from security import rate_limiter  # noqa: E402


@pytest.fixture()
def app_ctx(tmp_path, monkeypatch):
    rate_limiter.reset()
    db_file = str(tmp_path / "test_registry.db")
    monkeypatch.setenv("BLOOD_REGISTRY_DB", db_file)
    monkeypatch.setenv("APP_SECRET_KEY", "test-secret-key-for-pytest-only")
    app = create_app()
    app.config["TESTING"] = True
    return app


@pytest.fixture()
def client(app_ctx):
    return app_ctx.test_client()


def extract_csrf(html: str) -> str:
    m = re.search(r'name="csrf_token"\s+value="([^"]+)"', html)
    assert m, "Missing csrf_token input in HTML"
    return m.group(1)


def login_as(client, email: str, password: str = "Demo@1234"):
    r = client.get("/login")
    assert r.status_code == 200
    csrf = extract_csrf(r.get_data(as_text=True))
    res = client.post(
        "/login",
        data={"csrf_token": csrf, "email": email, "password": password},
        follow_redirects=True,
    )
    assert res.status_code == 200
    assert b"Dashboard" in res.data
    return client


def db_conn():
    return get_conn()
