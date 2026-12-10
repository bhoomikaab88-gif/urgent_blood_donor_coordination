import threading
import uuid
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timedelta, timezone

import pytest

from db import BLOOD_GROUPS, get_conn, utc_now_str, utc_today_str
from logic import (
    accept_blood_request,
    admin_verify_donor,
    compatible_donor_groups,
    complete_blood_request,
    create_blood_request,
    expire_stale_requests,
    toggle_donor_availability,
)
from security import hash_password
from tests.conftest import extract_csrf, login_as

EXPECTED_COMPAT = {
    "O-": {"O-"},
    "O+": {"O+", "O-"},
    "A-": {"A-", "O-"},
    "A+": {"A+", "A-", "O+", "O-"},
    "B-": {"B-", "O-"},
    "B+": {"B+", "B-", "O+", "O-"},
    "AB-": {"AB-", "A-", "B-", "O-"},
    "AB+": {"AB+", "AB-", "A+", "A-", "B+", "B-", "O+", "O-"},
}


def _create_verified_donor(conn, idx: int, blood_group: str, city: str = "TestCity", state: str = "TestState") -> int:
    now = utc_now_str()
    cur = conn.execute(
        """INSERT INTO users (full_name, email, phone, password_hash, role, account_status, created_at, updated_at)
           VALUES (?, ?, ?, ?, 'donor', 'active', ?, ?)""",
        (f"Donor {blood_group} #{idx}", f"donor.{idx}.{blood_group.replace('+', 'p').replace('-', 'm')}@test.local",
         f"+91-70000-{10000 + idx}", hash_password("Demo@1234"), now, now),
    )
    uid = int(cur.lastrowid)
    conn.execute(
        """INSERT INTO donor_profiles
           (user_id, blood_group, city, state, verification_status, verified_at, availability_status, updated_at)
           VALUES (?, ?, ?, ?, 'verified', ?, 'available', ?)""",
        (uid, blood_group, city, state, now, now),
    )
    return uid


@pytest.mark.parametrize("recipient_bg", BLOOD_GROUPS)
def test_compatibility_matching_all_8_blood_groups(app_ctx, recipient_bg):
    conn = get_conn()
    try:
        # Create one verified available donor for each of the 8 blood groups in TestCity
        donor_by_bg = {}
        for i, bg in enumerate(BLOOD_GROUPS, start=1):
            donor_by_bg[bg] = _create_verified_donor(conn, i, bg, city="TestCity", state="TestState")

        # Create a requester in TestCity
        now = utc_now_str()
        req_cur = conn.execute(
            """INSERT INTO users (full_name, email, phone, password_hash, role, account_status, created_at, updated_at)
               VALUES ('Test Requester', 'req.compat@test.local', '+91-71111-11111', ?, 'requester', 'active', ?, ?)""",
            (hash_password("Demo@1234"), now, now),
        )
        req_uid = int(req_cur.lastrowid)
        conn.commit()

        requester = dict(conn.execute("SELECT * FROM users WHERE id = ?", (req_uid,)).fetchone())
        res = create_blood_request(
            conn,
            requester,
            {
                "patient_name": "Compat Patient",
                "blood_group": recipient_bg,
                "units_needed": "1",
                "urgency": "urgent",
                "hospital_name": "City General",
                "city": "TestCity",
                "state": "TestState",
                "request_token": str(uuid.uuid4()),
            },
        )
        assert res["ok"] is True
        notified_rows = conn.execute(
            """SELECT dp.blood_group, rn.match_rank
               FROM request_notifications rn
               INNER JOIN donor_profiles dp ON dp.user_id = rn.donor_id
               WHERE rn.request_id = ?
               ORDER BY rn.match_rank ASC""",
            (res["request_id"],),
        ).fetchall()

        notified_groups = {r["blood_group"] for r in notified_rows}
        assert notified_groups == EXPECTED_COMPAT[recipient_bg]
        assert set(compatible_donor_groups(recipient_bg)) == EXPECTED_COMPAT[recipient_bg]
        # Exact match must always be ranked #1
        assert notified_rows[0]["blood_group"] == recipient_bg
        assert notified_rows[0]["match_rank"] == 1
    finally:
        conn.close()


def test_90_day_cooldown_enforced_after_completion(app_ctx):
    conn = get_conn()
    try:
        requester = dict(conn.execute("SELECT * FROM users WHERE email = 'requester@bloodregistry.local'").fetchone())
        donor = dict(
            conn.execute(
                """SELECT u.*, dp.* FROM users u
                   INNER JOIN donor_profiles dp ON dp.user_id = u.id
                   WHERE u.email = 'donor.two@bloodregistry.local'"""
            ).fetchone()
        )
        req_id = conn.execute("SELECT id FROM blood_requests WHERE hospital_name = 'Ruby Hall Clinic'").fetchone()["id"]

        acc = accept_blood_request(conn, int(req_id), int(donor["id"]))
        assert acc["ok"] is True

        comp = complete_blood_request(conn, int(req_id), requester)
        assert comp["ok"] is True
        expected_date = (datetime.now(timezone.utc) + timedelta(days=90)).strftime("%Y-%m-%d")
        assert comp["cooldown_until"] == expected_date

        # Reload donor profile: unavailable and blocked from toggling available during cooldown
        updated_donor = dict(
            conn.execute(
                """SELECT u.*, dp.* FROM users u
                   INNER JOIN donor_profiles dp ON dp.user_id = u.id
                   WHERE u.id = ?""",
                (int(donor["id"]),),
            ).fetchone()
        )
        assert updated_donor["availability_status"] == "unavailable"
        assert updated_donor["next_eligible_date"] == expected_date

        toggle_res = toggle_donor_availability(conn, updated_donor, "available")
        assert toggle_res["ok"] is False
        assert "cooldown" in toggle_res["error"].lower()

        # New request in Pune should NOT match donor in cooldown
        new_req = create_blood_request(
            conn,
            requester,
            {
                "patient_name": "Post Donation Check",
                "blood_group": "A+",
                "units_needed": "1",
                "urgency": "urgent",
                "hospital_name": "Deenanath Hospital",
                "city": "Pune",
                "state": "Maharashtra",
                "request_token": str(uuid.uuid4()),
            },
        )
        assert new_req["ok"] is True
        matched_ids = {
            r["donor_id"]
            for r in conn.execute(
                "SELECT donor_id FROM request_notifications WHERE request_id = ?",
                (new_req["request_id"],),
            ).fetchall()
        }
        assert int(donor["id"]) not in matched_ids
    finally:
        conn.close()


def test_request_expiry_closes_request_and_notifications(app_ctx):
    conn = get_conn()
    try:
        req_row = conn.execute("SELECT id FROM blood_requests WHERE hospital_name = 'Ruby Hall Clinic'").fetchone()
        req_id = int(req_row["id"])

        # Backdate expires_at into the past
        conn.execute("UPDATE blood_requests SET expires_at = '2020-01-01 00:00:00' WHERE id = ?", (req_id,))
        conn.commit()

        expired_count = expire_stale_requests(conn)
        assert expired_count >= 1

        req_after = conn.execute("SELECT status FROM blood_requests WHERE id = ?", (req_id,)).fetchone()
        assert req_after["status"] == "expired"

        notif_statuses = {
            r["status"]
            for r in conn.execute(
                "SELECT status FROM request_notifications WHERE request_id = ?",
                (req_id,),
            ).fetchall()
        }
        assert notif_statuses == {"expired"}

        donor = conn.execute("SELECT id FROM users WHERE email = 'donor.two@bloodregistry.local'").fetchone()
        acc = accept_blood_request(conn, req_id, int(donor["id"]))
        assert acc["ok"] is False
    finally:
        conn.close()


def test_privacy_phone_hidden_until_accept(app_ctx):
    # Public overview must never contain user phone numbers
    c_anon = app_ctx.test_client()
    overview_html = c_anon.get("/").get_data(as_text=True)
    assert "+91-98000-" not in overview_html

    # Donor two (notified, not yet accepted) cannot see requester's phone before accepting
    c_donor2 = login_as(app_ctx.test_client(), "donor.two@bloodregistry.local")
    dash_before = c_donor2.get("/dashboard").get_data(as_text=True)
    assert "+91-98000-10002" not in dash_before  # requester phone hidden

    # Requester cannot see any donor's phone before acceptance
    c_req = login_as(app_ctx.test_client(), "requester@bloodregistry.local")
    req_dash_before = c_req.get("/dashboard").get_data(as_text=True)
    assert "+91-98000-10004" not in req_dash_before  # donor two phone hidden
    assert "+91-98000-10003" not in req_dash_before  # donor one phone hidden

    # Donor two accepts Request #1
    csrf_d2 = extract_csrf(dash_before)
    conn = get_conn()
    req_id = int(conn.execute("SELECT id FROM blood_requests WHERE hospital_name = 'Ruby Hall Clinic'").fetchone()["id"])
    conn.close()

    res = c_donor2.post(
        "/donor/action",
        data={"csrf_token": csrf_d2, "action": "accept", "request_id": str(req_id)},
        follow_redirects=True,
    )
    dash_after_d2 = res.get_data(as_text=True)
    assert "+91-98000-10002" in dash_after_d2  # requester phone revealed ONLY after accept

    # Requester now sees accepted donor two's phone, still NOT donor one's phone
    req_dash_after = c_req.get("/dashboard").get_data(as_text=True)
    assert "+91-98000-10004" in req_dash_after
    assert "+91-98000-10003" not in req_dash_after

    # Superseded donor one still CANNOT see requester's phone
    c_donor1 = login_as(app_ctx.test_client(), "donor.one@bloodregistry.local")
    dash_d1 = c_donor1.get("/dashboard").get_data(as_text=True)
    assert "+91-98000-10002" not in dash_d1


def test_concurrency_12_donors_simultaneous_accept_exactly_one_wins(app_ctx):
    conn = get_conn()
    try:
        donor_ids = [_create_verified_donor(conn, 100 + i, "O-", city="RaceCity", state="RaceState") for i in range(12)]
        now = utc_now_str()
        req_cur = conn.execute(
            """INSERT INTO users (full_name, email, phone, password_hash, role, account_status, created_at, updated_at)
               VALUES ('Race Requester', 'race.req@test.local', '+91-72222-22222', ?, 'requester', 'active', ?, ?)""",
            (hash_password("Demo@1234"), now, now),
        )
        req_uid = int(req_cur.lastrowid)
        conn.commit()

        requester = dict(conn.execute("SELECT * FROM users WHERE id = ?", (req_uid,)).fetchone())
        created = create_blood_request(
            conn,
            requester,
            {
                "patient_name": "Concurrency Patient",
                "blood_group": "O-",
                "units_needed": "1",
                "urgency": "critical",
                "hospital_name": "Metro Trauma Center",
                "city": "RaceCity",
                "state": "RaceState",
                "request_token": str(uuid.uuid4()),
            },
        )
        assert created["ok"] is True
        assert created["matched"] == 12
        req_id = int(created["request_id"])
    finally:
        conn.close()

    barrier = threading.Barrier(12)

    def attempt_accept(did: int):
        c = get_conn()
        try:
            barrier.wait(timeout=5)
            return accept_blood_request(c, req_id, did)
        finally:
            c.close()

    with ThreadPoolExecutor(max_workers=12) as pool:
        results = list(pool.map(attempt_accept, donor_ids))

    wins = [r for r in results if r["ok"] is True]
    losses = [r for r in results if r["ok"] is False]
    assert len(wins) == 1, f"Expected exactly 1 winner, got {len(wins)}: {results}"
    assert len(losses) == 11

    verify_conn = get_conn()
    try:
        req_row = verify_conn.execute("SELECT status, accepted_donor_id FROM blood_requests WHERE id = ?", (req_id,)).fetchone()
        assert req_row["status"] == "accepted"
        assert int(req_row["accepted_donor_id"]) in donor_ids

        notif_counts = verify_conn.execute(
            "SELECT status, COUNT(*) AS cnt FROM request_notifications WHERE request_id = ? GROUP BY status",
            (req_id,),
        ).fetchall()
        counts_map = {r["status"]: r["cnt"] for r in notif_counts}
        assert counts_map == {"accepted": 1, "superseded": 11}
    finally:
        verify_conn.close()
