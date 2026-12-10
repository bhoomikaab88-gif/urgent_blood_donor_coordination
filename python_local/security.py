import hashlib
import hmac
import os
import secrets
import threading
import time
from collections import defaultdict, deque
from functools import wraps
from typing import Callable, Iterable, Optional

from argon2 import PasswordHasher
from argon2.exceptions import InvalidHashError, VerifyMismatchError
from flask import abort, flash, g, jsonify, redirect, request, session, url_for

_ARGON2 = PasswordHasher(time_cost=2, memory_cost=65536, parallelism=2)
SESSION_IDLE_SECONDS = int(os.environ.get("SESSION_IDLE_SECONDS", "1800"))


class SlidingWindowRateLimiter:
    """Thread-safe in-memory sliding-window rate limiter keyed by bucket + IP."""

    def __init__(self) -> None:
        self._lock = threading.Lock()
        self._hits: dict[str, deque[float]] = defaultdict(deque)

    def check_and_record(self, key: str, max_requests: int, window_seconds: int) -> tuple[bool, int]:
        now = time.monotonic()
        cutoff = now - window_seconds
        with self._lock:
            q = self._hits[key]
            while q and q[0] <= cutoff:
                q.popleft()
            if len(q) >= max_requests:
                retry_after = max(1, int(window_seconds - (now - q[0])))
                return False, retry_after
            q.append(now)
            return True, 0

    def reset(self) -> None:
        with self._lock:
            self._hits.clear()


rate_limiter = SlidingWindowRateLimiter()


def get_client_ip() -> str:
    forwarded = request.headers.get("X-Forwarded-For", "").split(",")[0].strip()
    return forwarded or (request.remote_addr or "127.0.0.1")


def hash_password(password: str) -> str:
    return _ARGON2.hash(password)


def verify_password(password: str, stored_hash: str) -> bool:
    if stored_hash.startswith("$argon2"):
        try:
            return _ARGON2.verify(stored_hash, password)
        except (VerifyMismatchError, InvalidHashError):
            return False

    if stored_hash.startswith("scrypt$"):
        try:
            _, salt_hex, digest_hex = stored_hash.split("$", 2)
            salt = bytes.fromhex(salt_hex)
            expected = bytes.fromhex(digest_hex)
            actual = hashlib.scrypt(password.encode("utf-8"), salt=salt, n=16384, r=8, p=1, dklen=32)
            return hmac.compare_digest(actual, expected)
        except Exception:
            return False

    return False


def needs_password_rehash(stored_hash: str) -> bool:
    if not stored_hash.startswith("$argon2"):
        return True
    return _ARGON2.check_needs_rehash(stored_hash)


def get_csrf_token() -> str:
    token = session.get("csrf_token")
    if not token:
        token = secrets.token_hex(32)
        session["csrf_token"] = token
    return token


def verify_csrf() -> None:
    submitted = request.form.get("csrf_token") or request.headers.get("X-CSRF-Token") or ""
    expected = session.get("csrf_token") or ""
    if not submitted or not expected or not hmac.compare_digest(submitted, expected):
        abort(403, description="Invalid or missing CSRF token.")


def can_submit_requests(user: Optional[dict]) -> bool:
    if not user:
        return False
    data = dict(user)
    if data.get("role") == "requester":
        return True
    if data.get("role") == "donor" and data.get("verification_status") == "verified":
        return True
    return False


def load_current_user(conn) -> Optional[dict]:
    if hasattr(g, "current_user_loaded") and g.current_user_loaded:
        return g.current_user

    uid = session.get("user_id")
    if not uid:
        g.current_user = None
        g.current_user_loaded = True
        return None

    now_ts = int(time.time())
    last_seen = session.get("last_seen_at")
    if last_seen is not None and (now_ts - int(last_seen)) > SESSION_IDLE_SECONDS:
        session.clear()
        g.current_user = None
        g.current_user_loaded = True
        return None

    row = conn.execute(
        """SELECT u.*, dp.blood_group, dp.city, dp.state, dp.pincode,
                  dp.verification_status, dp.verification_notes, dp.verified_at,
                  dp.availability_status, dp.last_donation_date, dp.next_eligible_date
           FROM users u
           LEFT JOIN donor_profiles dp ON dp.user_id = u.id
           WHERE u.id = ?
           LIMIT 1""",
        (int(uid),),
    ).fetchone()

    if not row or row["deleted_at"] is not None or row["account_status"] != "active":
        session.clear()
        g.current_user = None
        g.current_user_loaded = True
        return None

    session["last_seen_at"] = now_ts
    user = dict(row)
    g.current_user = user
    g.current_user_loaded = True
    return user


def require_auth(roles: Optional[Iterable[str]] = None, json_mode: bool = False) -> Callable:
    allowed = set(roles) if roles is not None else None

    def decorator(fn: Callable) -> Callable:
        @wraps(fn)
        def wrapper(*args, **kwargs):
            user = getattr(g, "current_user", None)
            if not user:
                if json_mode:
                    return jsonify({"error": "Authentication required"}), 401
                flash("Please sign in to continue.", "warning")
                return redirect(url_for("login"))

            if allowed is not None and user["role"] not in allowed:
                if json_mode:
                    return jsonify({"error": "Forbidden for your role"}), 403
                flash("You do not have permission to access that action.", "error")
                return redirect(url_for("dashboard"))

            return fn(*args, **kwargs)

        return wrapper

    return decorator
