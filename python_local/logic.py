import json
import uuid
from datetime import datetime, timedelta, timezone
from typing import Optional

from db import (
    BLOOD_GROUPS,
    COOLDOWN_DAYS,
    DB_WRITE_LOCK,
    MATCH_BATCH_SIZE,
    MAX_OPEN_REQUESTS_PER_USER,
    URGENCY_LEVELS,
    urgency_expiry_str,
    utc_now_str,
    utc_today_str,
)
from security import can_submit_requests, hash_password, needs_password_rehash, verify_password


def compatible_donor_groups(recipient_group: str) -> list[str]:
    matrix = {
        "O-": ["O-"],
        "O+": ["O+", "O-"],
        "A-": ["A-", "O-"],
        "A+": ["A+", "A-", "O+", "O-"],
        "B-": ["B-", "O-"],
        "B+": ["B+", "B-", "O+", "O-"],
        "AB-": ["AB-", "A-", "B-", "O-"],
        "AB+": ["AB+", "AB-", "A+", "A-", "B+", "B-", "O+", "O-"],
    }
    return matrix.get(recipient_group, [])


def donor_effective_state(user) -> str:
    data = dict(user)
    if data.get("deleted_at"):
        return "deleted"
    verification = data.get("verification_status") or "unverified"
    if verification == "unverified":
        return "unverified"
    if verification == "rejected":
        return "rejected"
    today = utc_today_str()
    next_eligible = data.get("next_eligible_date")
    if next_eligible and next_eligible > today:
        return "cooldown"
    return "available" if data.get("availability_status") == "available" else "unavailable"


def log_audit(conn, actor_id: Optional[int], entity_type: str, entity_id: int, action: str, details: Optional[dict] = None) -> None:
    conn.execute(
        "INSERT INTO audit_logs (actor_id, entity_type, entity_id, action, details, created_at) VALUES (?, ?, ?, ?, ?, ?)",
        (actor_id, entity_type, entity_id, action, json.dumps(details) if details else None, utc_now_str()),
    )


def queue_outbox(conn, request_id: Optional[int], user_id: int, email: Optional[str], phone: Optional[str], subject: str, body: str) -> None:
    now = utc_now_str()
    if email:
        conn.execute(
            """INSERT INTO notification_outbox
               (request_id, recipient_user_id, channel, recipient_address, subject, body, status, created_at)
               VALUES (?, ?, 'email', ?, ?, ?, 'sent_simulated', ?)""",
            (request_id, user_id, email, subject, body, now),
        )
    if phone:
        conn.execute(
            """INSERT INTO notification_outbox
               (request_id, recipient_user_id, channel, recipient_address, subject, body, status, created_at)
               VALUES (?, ?, 'sms', ?, ?, ?, 'sent_simulated', ?)""",
            (request_id, user_id, phone, "SMS Alert", body, now),
        )


def expire_stale_requests(conn) -> int:
    now = utc_now_str()
    stale = conn.execute(
        "SELECT id FROM blood_requests WHERE status IN ('pending', 'notified') AND expires_at <= ?",
        (now,),
    ).fetchall()
    if not stale:
        return 0

    ids = [int(r["id"]) for r in stale]
    placeholders = ",".join("?" for _ in ids)

    with DB_WRITE_LOCK:
        try:
            conn.execute("BEGIN IMMEDIATE")
            conn.execute(
                f"UPDATE blood_requests SET status = 'expired', updated_at = ? "
                f"WHERE id IN ({placeholders}) AND status IN ('pending', 'notified') AND expires_at <= ?",
                [now, *ids, now],
            )
            conn.execute(
                f"UPDATE request_notifications SET status = 'expired', responded_at = ? "
                f"WHERE request_id IN ({placeholders}) AND status = 'pending'",
                [now, *ids],
            )
            for rid in ids:
                log_audit(conn, None, "blood_request", rid, "expired_auto")
            conn.commit()
        except Exception:
            conn.rollback()
            return 0
    return len(ids)


def _match_and_notify_locked(conn, request_id: int, limit: int = MATCH_BATCH_SIZE) -> dict:
    req = conn.execute("SELECT * FROM blood_requests WHERE id = ? LIMIT 1", (request_id,)).fetchone()
    if not req or req["status"] not in ("pending", "notified"):
        return {"matched": 0, "status": req["status"] if req else "unknown"}

    groups = compatible_donor_groups(req["blood_group"])
    if not groups:
        return {"matched": 0, "status": req["status"]}

    today = utc_today_str()
    group_placeholders = ",".join("?" for _ in groups)
    loc_col = "dp.state" if req["search_scope"] == "state" else "dp.city"
    loc_val = req["state"] if req["search_scope"] == "state" else req["city"]
    safe_limit = max(1, min(100, int(limit)))

    sql = f"""
        SELECT u.id AS donor_id, u.email, u.phone, dp.blood_group, dp.city, dp.last_donation_date
        FROM users u
        INNER JOIN donor_profiles dp ON dp.user_id = u.id
        LEFT JOIN request_notifications rn
            ON rn.request_id = ? AND rn.donor_id = u.id
        WHERE u.deleted_at IS NULL
          AND u.account_status = 'active'
          AND u.role = 'donor'
          AND u.id != ?
          AND dp.verification_status = 'verified'
          AND dp.availability_status = 'available'
          AND (dp.next_eligible_date IS NULL OR dp.next_eligible_date <= ?)
          AND dp.blood_group IN ({group_placeholders})
          AND LOWER({loc_col}) = LOWER(?)
          AND rn.id IS NULL
        ORDER BY
          CASE WHEN dp.blood_group = ? THEN 0 ELSE 1 END ASC,
          CASE WHEN LOWER(dp.city) = LOWER(?) THEN 0 ELSE 1 END ASC,
          CASE WHEN dp.last_donation_date IS NULL THEN 0 ELSE 1 END ASC,
          dp.last_donation_date ASC,
          u.id ASC
        LIMIT {safe_limit}
    """

    params = [
        request_id,
        int(req["requester_id"]),
        today,
        *groups,
        loc_val,
        req["blood_group"],
        req["city"],
    ]
    matches = conn.execute(sql, params).fetchall()
    if not matches:
        return {"matched": 0, "status": req["status"]}

    now = utc_now_str()
    for idx, m in enumerate(matches, start=1):
        did = int(m["donor_id"])
        conn.execute(
            "INSERT INTO request_notifications (request_id, donor_id, match_rank, status, notified_at) VALUES (?, ?, ?, 'pending', ?)",
            (request_id, did, idx, now),
        )
        queue_outbox(
            conn,
            request_id,
            did,
            m["email"],
            m["phone"],
            f"[{req['urgency'].upper()}] Blood Request #{request_id} ({req['blood_group']})",
            f"Need {req['units_needed']} unit(s) of {req['blood_group']} at {req['hospital_name']}, {req['city']}. Open dashboard to respond.",
        )

    if req["status"] == "pending":
        conn.execute(
            "UPDATE blood_requests SET status = 'notified', updated_at = ? WHERE id = ? AND status = 'pending'",
            (now, request_id),
        )

    log_audit(conn, None, "blood_request", request_id, "matched_donors", {
        "newly_notified": len(matches),
        "scope": req["search_scope"],
    })
    return {"matched": len(matches), "status": "notified"}


def _match_open_requests_for_donor_locked(conn, donor_id: int) -> int:
    donor = conn.execute(
        """SELECT u.id, u.email, u.phone, u.account_status, u.deleted_at, dp.*
           FROM users u
           INNER JOIN donor_profiles dp ON dp.user_id = u.id
           WHERE u.id = ? LIMIT 1""",
        (donor_id,),
    ).fetchone()
    if (
        not donor
        or donor["deleted_at"] is not None
        or donor["account_status"] != "active"
        or donor["verification_status"] != "verified"
        or donor["availability_status"] != "available"
    ):
        return 0

    today = utc_today_str()
    if donor["next_eligible_date"] and donor["next_eligible_date"] > today:
        return 0

    now = utc_now_str()
    requests = conn.execute(
        """SELECT * FROM blood_requests
           WHERE status IN ('pending', 'notified')
             AND expires_at > ?
             AND requester_id != ?""",
        (now, donor_id),
    ).fetchall()

    notified_count = 0
    for req in requests:
        if donor["blood_group"] not in compatible_donor_groups(req["blood_group"]):
            continue
        city_match = donor["city"].strip().lower() == req["city"].strip().lower()
        state_match = donor["state"].strip().lower() == req["state"].strip().lower()
        if (req["search_scope"] == "city" and not city_match) or (req["search_scope"] == "state" and not state_match):
            continue

        exists = conn.execute(
            "SELECT id FROM request_notifications WHERE request_id = ? AND donor_id = ? LIMIT 1",
            (int(req["id"]), donor_id),
        ).fetchone()
        if exists:
            continue

        conn.execute(
            "INSERT INTO request_notifications (request_id, donor_id, match_rank, status, notified_at) VALUES (?, ?, 99, 'pending', ?)",
            (int(req["id"]), donor_id, now),
        )
        queue_outbox(
            conn,
            int(req["id"]),
            donor_id,
            donor["email"],
            donor["phone"],
            f"[{req['urgency'].upper()}] Blood Request #{req['id']} ({req['blood_group']})",
            f"Need {req['units_needed']} unit(s) of {req['blood_group']} at {req['hospital_name']}, {req['city']}. Open dashboard to respond.",
        )
        if req["status"] == "pending":
            conn.execute(
                "UPDATE blood_requests SET status = 'notified', updated_at = ? WHERE id = ? AND status = 'pending'",
                (now, int(req["id"])),
            )
        notified_count += 1

    return notified_count


def login_user(conn, email: str, password: str, client_ip: str = "127.0.0.1") -> dict:
    email_clean = email.strip().lower()
    if not email_clean or not password or len(email_clean) > 190 or len(password) > 128:
        return {"ok": False, "error": "Email and password are required."}

    user = conn.execute("SELECT * FROM users WHERE email = ? LIMIT 1", (email_clean,)).fetchone()
    if not user or not verify_password(password, user["password_hash"]):
        return {"ok": False, "error": "Invalid email or password."}
    if user["deleted_at"] is not None:
        return {"ok": False, "error": "This account has been deactivated. Contact an administrator."}
    if user["account_status"] != "active":
        return {"ok": False, "error": "This account is suspended. Contact an administrator."}

    with DB_WRITE_LOCK:
        conn.execute("BEGIN IMMEDIATE")
        if needs_password_rehash(user["password_hash"]):
            conn.execute(
                "UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?",
                (hash_password(password), utc_now_str(), int(user["id"])),
            )
        log_audit(conn, int(user["id"]), "user", int(user["id"]), "login", {"ip": client_ip})
        conn.commit()
    return {"ok": True, "user": dict(user)}


import re as _re


def register_user(conn, form: dict) -> dict:
    full_name = (form.get("full_name") or "").strip()
    email = (form.get("email") or "").strip().lower()
    phone = (form.get("phone") or "").strip()
    password = form.get("password") or ""
    role = (form.get("role") or "requester").strip()

    if role not in ("donor", "requester"):
        return {"ok": False, "error": "Invalid account role selected."}
    if not (2 <= len(full_name) <= 120):
        return {"ok": False, "error": "Full name must be between 2 and 120 characters."}
    if len(email) > 190 or not _re.fullmatch(r"[^@\s]+@[^@\s]+\.[^@\s]+", email):
        return {"ok": False, "error": "Please provide a valid email address."}
    if not _re.fullmatch(r"\+?[0-9\-\s()]{7,20}", phone):
        return {"ok": False, "error": "Please provide a valid phone number (7–20 digits/symbols)."}
    if not (8 <= len(password) <= 128):
        return {"ok": False, "error": "Password must be between 8 and 128 characters long."}

    blood_group = (form.get("blood_group") or "").strip()
    city = (form.get("city") or "").strip()
    state = (form.get("state") or "").strip()
    pincode = (form.get("pincode") or "").strip()

    if role == "donor":
        if blood_group not in BLOOD_GROUPS:
            return {"ok": False, "error": "Please select a valid blood group."}
        if not (2 <= len(city) <= 100) or not (2 <= len(state) <= 100):
            return {"ok": False, "error": "City and State (2–100 chars) are required for donor matching."}
        if pincode and not _re.fullmatch(r"[A-Za-z0-9\-\s]{3,20}", pincode):
            return {"ok": False, "error": "Pincode/ZIP format is invalid."}

    existing = conn.execute("SELECT id FROM users WHERE email = ? LIMIT 1", (email,)).fetchone()
    if existing:
        return {"ok": False, "error": "An account with this email already exists."}

    now = utc_now_str()
    pw_hash = hash_password(password)

    with DB_WRITE_LOCK:
        try:
            conn.execute("BEGIN IMMEDIATE")
            cur = conn.execute(
                """INSERT INTO users (full_name, email, phone, password_hash, role, account_status, created_at, updated_at)
                   VALUES (?, ?, ?, ?, ?, 'active', ?, ?)""",
                (full_name, email, phone, pw_hash, role, now, now),
            )
            uid = int(cur.lastrowid)

            if role == "donor":
                conn.execute(
                    """INSERT INTO donor_profiles
                       (user_id, blood_group, city, state, pincode, verification_status, availability_status, updated_at)
                       VALUES (?, ?, ?, ?, ?, 'unverified', 'available', ?)""",
                    (uid, blood_group, city, state, pincode or None, now),
                )

            log_audit(conn, uid, "user", uid, "registered", {"role": role})
            conn.commit()
            return {"ok": True, "user_id": uid}
        except Exception:
            conn.rollback()
            return {"ok": False, "error": "Registration failed. Please try again."}


def create_blood_request(conn, user: dict, form: dict) -> dict:
    if not can_submit_requests(user):
        return {"ok": False, "error": "Only requesters and verified donors can submit blood requests."}

    expire_stale_requests(conn)

    patient_name = (form.get("patient_name") or "").strip()
    blood_group = (form.get("blood_group") or "").strip()
    try:
        units = int(form.get("units_needed") or 1)
    except ValueError:
        units = 0
    urgency = (form.get("urgency") or "urgent").strip()
    hospital = (form.get("hospital_name") or "").strip()
    city = (form.get("city") or "").strip()
    state = (form.get("state") or "").strip()
    notes = (form.get("notes") or "").strip()
    token = (form.get("request_token") or "").strip() or str(uuid.uuid4())

    if not (2 <= len(patient_name) <= 120):
        return {"ok": False, "error": "Patient name must be between 2 and 120 characters."}
    if blood_group not in BLOOD_GROUPS:
        return {"ok": False, "error": "Select a valid blood group."}
    if units < 1 or units > 6:
        return {"ok": False, "error": "Units needed must be between 1 and 6."}
    if urgency not in URGENCY_LEVELS:
        return {"ok": False, "error": "Select a valid urgency level."}
    if not (2 <= len(hospital) <= 160) or not (2 <= len(city) <= 100) or not (2 <= len(state) <= 100):
        return {"ok": False, "error": "Hospital name, city, and state are required (2–160 chars)."}
    if len(notes) > 1000:
        return {"ok": False, "error": "Notes must be 1000 characters or fewer."}

    dup = conn.execute("SELECT id FROM blood_requests WHERE request_token = ? LIMIT 1", (token,)).fetchone()
    if dup:
        return {"ok": True, "request_id": int(dup["id"]), "matched": 0, "duplicate": True}

    requester_id = int(user["id"])
    open_cnt = conn.execute(
        "SELECT COUNT(*) FROM blood_requests WHERE requester_id = ? AND status IN ('pending', 'notified', 'accepted')",
        (requester_id,),
    ).fetchone()[0]
    if int(open_cnt) >= MAX_OPEN_REQUESTS_PER_USER:
        return {
            "ok": False,
            "error": f"You already have {MAX_OPEN_REQUESTS_PER_USER} open requests. Complete or cancel one first.",
        }

    now = utc_now_str()
    expires_at = urgency_expiry_str(urgency)

    with DB_WRITE_LOCK:
        try:
            conn.execute("BEGIN IMMEDIATE")
            cur = conn.execute(
                """INSERT INTO blood_requests
                   (request_token, requester_id, patient_name, blood_group, units_needed, urgency,
                    hospital_name, city, state, search_scope, notes, status, expires_at, created_at, updated_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'city', ?, 'pending', ?, ?, ?)""",
                (token, requester_id, patient_name, blood_group, units, urgency, hospital, city, state, notes or None, expires_at, now, now),
            )
            request_id = int(cur.lastrowid)
            log_audit(conn, requester_id, "blood_request", request_id, "created", {
                "blood_group": blood_group,
                "city": city,
                "urgency": urgency,
            })
            match_res = _match_and_notify_locked(conn, request_id)
            conn.commit()
            return {
                "ok": True,
                "request_id": request_id,
                "matched": match_res["matched"],
                "status": match_res["status"],
            }
        except Exception:
            conn.rollback()
            return {"ok": False, "error": "Could not save blood request."}


def accept_blood_request(conn, request_id: int, donor_id: int) -> dict:
    expire_stale_requests(conn)
    now = utc_now_str()
    today = utc_today_str()

    with DB_WRITE_LOCK:
        try:
            conn.execute("BEGIN IMMEDIATE")
            req = conn.execute("SELECT * FROM blood_requests WHERE id = ?", (request_id,)).fetchone()
            if not req:
                conn.rollback()
                return {"ok": False, "error": "Request not found."}
            if req["status"] == "accepted":
                conn.rollback()
                return {"ok": False, "error": "This request was already accepted by another donor."}
            if req["status"] != "notified":
                conn.rollback()
                return {"ok": False, "error": f"This request is no longer open (current state: {req['status']})."}
            if req["expires_at"] <= now:
                conn.rollback()
                return {"ok": False, "error": "This request has just expired."}

            donor = conn.execute(
                """SELECT u.full_name, u.account_status, u.deleted_at,
                          dp.verification_status, dp.availability_status, dp.next_eligible_date
                   FROM users u
                   INNER JOIN donor_profiles dp ON dp.user_id = u.id
                   WHERE u.id = ?""",
                (donor_id,),
            ).fetchone()
            if (
                not donor
                or donor["deleted_at"] is not None
                or donor["account_status"] != "active"
                or donor["verification_status"] != "verified"
            ):
                conn.rollback()
                return {"ok": False, "error": "Only active, verified donors can accept requests."}
            if donor["next_eligible_date"] and donor["next_eligible_date"] > today:
                conn.rollback()
                return {"ok": False, "error": f"You are in a post-donation cooldown until {donor['next_eligible_date']}."}

            notif = conn.execute(
                "SELECT id, status FROM request_notifications WHERE request_id = ? AND donor_id = ?",
                (request_id, donor_id),
            ).fetchone()
            if not notif or notif["status"] != "pending":
                conn.rollback()
                return {"ok": False, "error": "No active notification found for your account on this request."}

            conn.execute(
                "UPDATE blood_requests SET status = 'accepted', accepted_donor_id = ?, accepted_at = ?, updated_at = ? WHERE id = ?",
                (donor_id, now, now, request_id),
            )
            conn.execute(
                "UPDATE request_notifications SET status = 'accepted', responded_at = ? WHERE id = ?",
                (now, int(notif["id"])),
            )
            conn.execute(
                "UPDATE request_notifications SET status = 'superseded', responded_at = ? WHERE request_id = ? AND donor_id != ? AND status = 'pending'",
                (now, request_id, donor_id),
            )

            requester = conn.execute("SELECT id, email, phone FROM users WHERE id = ?", (int(req["requester_id"]),)).fetchone()
            if requester:
                queue_outbox(
                    conn,
                    request_id,
                    int(requester["id"]),
                    requester["email"],
                    requester["phone"],
                    f"Donor Accepted Request #{request_id}",
                    f"{donor['full_name']} accepted your {req['blood_group']} request for {req['patient_name']}. Contact unlocked on dashboard.",
                )

            log_audit(conn, donor_id, "blood_request", request_id, "accepted")
            conn.commit()
            return {"ok": True}
        except Exception:
            conn.rollback()
            return {"ok": False, "error": "Could not accept request due to a server error."}


def decline_notification(conn, request_id: int, donor_id: int) -> dict:
    now = utc_now_str()
    with DB_WRITE_LOCK:
        conn.execute("BEGIN IMMEDIATE")
        cur = conn.execute(
            "UPDATE request_notifications SET status = 'declined', responded_at = ? WHERE request_id = ? AND donor_id = ? AND status = 'pending'",
            (now, request_id, donor_id),
        )
        if cur.rowcount == 0:
            conn.rollback()
            return {"ok": False, "error": "Notification could not be declined (may already be closed)."}
        log_audit(conn, donor_id, "blood_request", request_id, "donor_declined")
        conn.commit()
        return {"ok": True}


def release_acceptance(conn, request_id: int, actor: dict, reason: str) -> dict:
    now = utc_now_str()
    today = utc_today_str()

    with DB_WRITE_LOCK:
        try:
            conn.execute("BEGIN IMMEDIATE")
            req = conn.execute("SELECT * FROM blood_requests WHERE id = ?", (request_id,)).fetchone()
            if not req or req["status"] != "accepted":
                conn.rollback()
                return {"ok": False, "error": "Only an accepted request can be released."}

            actor_id = int(actor["id"])
            if actor["role"] != "admin" and actor_id not in (int(req["requester_id"]), int(req["accepted_donor_id"])):
                conn.rollback()
                return {"ok": False, "error": "You are not authorized to release this match."}

            prev_donor_id = int(req["accepted_donor_id"])
            conn.execute(
                "UPDATE request_notifications SET status = 'declined', responded_at = ? WHERE request_id = ? AND donor_id = ?",
                (now, request_id, prev_donor_id),
            )

            conn.execute(
                """UPDATE request_notifications
                   SET status = 'pending', responded_at = NULL
                   WHERE request_id = ? AND status = 'superseded'
                     AND donor_id IN (
                         SELECT u.id FROM users u
                         INNER JOIN donor_profiles dp ON dp.user_id = u.id
                         WHERE u.deleted_at IS NULL AND u.account_status = 'active'
                           AND dp.verification_status = 'verified'
                           AND dp.availability_status = 'available'
                           AND (dp.next_eligible_date IS NULL OR dp.next_eligible_date <= ?)
                     )""",
                (request_id, today),
            )

            pending_cnt = conn.execute(
                "SELECT COUNT(*) FROM request_notifications WHERE request_id = ? AND status = 'pending'",
                (request_id,),
            ).fetchone()[0]
            new_status = "notified" if int(pending_cnt) > 0 else "pending"

            conn.execute(
                "UPDATE blood_requests SET status = ?, accepted_donor_id = NULL, accepted_at = NULL, updated_at = ? WHERE id = ?",
                (new_status, now, request_id),
            )
            log_audit(conn, actor_id, "blood_request", request_id, "acceptance_released", {
                "previous_donor_id": prev_donor_id,
                "reason": reason.strip(),
            })
            _match_and_notify_locked(conn, request_id)
            conn.commit()
            return {"ok": True}
        except Exception:
            conn.rollback()
            return {"ok": False, "error": "Failed to release acceptance."}


def complete_blood_request(conn, request_id: int, actor: dict) -> dict:
    now = utc_now_str()
    today = utc_today_str()
    next_eligible = (datetime.now(timezone.utc) + timedelta(days=COOLDOWN_DAYS)).strftime("%Y-%m-%d")

    with DB_WRITE_LOCK:
        try:
            conn.execute("BEGIN IMMEDIATE")
            req = conn.execute("SELECT * FROM blood_requests WHERE id = ?", (request_id,)).fetchone()
            if not req or req["status"] != "accepted" or not req["accepted_donor_id"]:
                conn.rollback()
                return {"ok": False, "error": "Only an accepted request can be marked completed."}

            actor_id = int(actor["id"])
            if actor["role"] != "admin" and actor_id != int(req["requester_id"]):
                conn.rollback()
                return {"ok": False, "error": "Only the requester or an admin can confirm completion."}

            donor_id = int(req["accepted_donor_id"])
            conn.execute(
                "UPDATE blood_requests SET status = 'completed', completed_at = ?, updated_at = ? WHERE id = ?",
                (now, now, request_id),
            )
            conn.execute(
                "INSERT INTO donations (request_id, donor_id, units_donated, donated_at, confirmed_by, created_at) VALUES (?, ?, ?, ?, ?, ?)",
                (request_id, donor_id, int(req["units_needed"]), today, actor_id, now),
            )
            conn.execute(
                "UPDATE donor_profiles SET last_donation_date = ?, next_eligible_date = ?, availability_status = 'unavailable', updated_at = ? WHERE user_id = ?",
                (today, next_eligible, now, donor_id),
            )
            log_audit(conn, actor_id, "blood_request", request_id, "completed", {
                "donor_id": donor_id,
                "cooldown_until": next_eligible,
            })
            conn.commit()
            return {"ok": True, "cooldown_until": next_eligible}
        except Exception:
            conn.rollback()
            return {"ok": False, "error": "Could not complete request."}


def cancel_blood_request(conn, request_id: int, actor: dict, reason: str) -> dict:
    now = utc_now_str()
    with DB_WRITE_LOCK:
        try:
            conn.execute("BEGIN IMMEDIATE")
            req = conn.execute("SELECT * FROM blood_requests WHERE id = ?", (request_id,)).fetchone()
            if not req or req["status"] not in ("pending", "notified", "accepted"):
                conn.rollback()
                return {"ok": False, "error": "Only active requests can be cancelled."}

            actor_id = int(actor["id"])
            if actor["role"] != "admin" and actor_id != int(req["requester_id"]):
                conn.rollback()
                return {"ok": False, "error": "You cannot cancel someone else's request."}

            clean_reason = reason.strip() or "Cancelled by user"
            conn.execute(
                "UPDATE blood_requests SET status = 'cancelled', cancelled_at = ?, cancel_reason = ?, updated_at = ? WHERE id = ?",
                (now, clean_reason, now, request_id),
            )
            conn.execute(
                "UPDATE request_notifications SET status = 'expired', responded_at = ? WHERE request_id = ? AND status = 'pending'",
                (now, request_id),
            )
            if req["accepted_donor_id"]:
                don = conn.execute("SELECT id, email, phone FROM users WHERE id = ?", (int(req["accepted_donor_id"]),)).fetchone()
                if don:
                    queue_outbox(
                        conn,
                        request_id,
                        int(don["id"]),
                        don["email"],
                        don["phone"],
                        f"Request #{request_id} Cancelled",
                        f"The {req['blood_group']} request for {req['patient_name']} was cancelled ({clean_reason}).",
                    )

            log_audit(conn, actor_id, "blood_request", request_id, "cancelled", {"reason": clean_reason})
            conn.commit()
            return {"ok": True}
        except Exception:
            conn.rollback()
            return {"ok": False, "error": "Failed to cancel request."}


def expand_and_rematch_request(conn, request_id: int, actor: dict) -> dict:
    expire_stale_requests(conn)
    now = utc_now_str()
    with DB_WRITE_LOCK:
        try:
            conn.execute("BEGIN IMMEDIATE")
            req = conn.execute("SELECT * FROM blood_requests WHERE id = ?", (request_id,)).fetchone()
            if not req or req["status"] not in ("pending", "notified"):
                conn.rollback()
                return {"ok": False, "error": "Only open pending or notified requests can be re-matched."}
            if actor["role"] != "admin" and int(actor["id"]) != int(req["requester_id"]):
                conn.rollback()
                return {"ok": False, "error": "Unauthorized action."}

            if req["search_scope"] != "state":
                conn.execute(
                    "UPDATE blood_requests SET search_scope = 'state', updated_at = ? WHERE id = ?",
                    (now, request_id),
                )
            res = _match_and_notify_locked(conn, request_id)
            conn.commit()
            return {"ok": True, "matched": res["matched"], "status": res["status"]}
        except Exception:
            conn.rollback()
            return {"ok": False, "error": "Failed to expand search."}


def toggle_donor_availability(conn, donor_user: dict, target: str) -> dict:
    if target not in ("available", "unavailable"):
        return {"ok": False, "error": "Invalid availability state."}
    if (donor_user.get("verification_status") or "unverified") != "verified":
        return {"ok": False, "error": "Your donor profile must be verified by an admin before going available."}

    today = utc_today_str()
    if target == "available" and donor_user.get("next_eligible_date") and donor_user["next_eligible_date"] > today:
        return {"ok": False, "error": f"You are in a 90-day post-donation cooldown until {donor_user['next_eligible_date']}."}

    now = utc_now_str()
    donor_id = int(donor_user["id"])
    with DB_WRITE_LOCK:
        conn.execute("BEGIN IMMEDIATE")
        conn.execute(
            "UPDATE donor_profiles SET availability_status = ?, updated_at = ? WHERE user_id = ?",
            (target, now, donor_id),
        )
        log_audit(conn, donor_id, "donor_profile", donor_id, "availability_changed", {"status": target})
        matched = _match_open_requests_for_donor_locked(conn, donor_id) if target == "available" else 0
        conn.commit()
        return {"ok": True, "matched_open_requests": matched}


def admin_verify_donor(conn, donor_id: int, admin_id: int, decision: str, notes: str) -> dict:
    if decision not in ("verified", "rejected", "unverified"):
        return {"ok": False, "error": "Invalid verification decision."}

    now = utc_now_str()
    with DB_WRITE_LOCK:
        conn.execute("BEGIN IMMEDIATE")
        dp = conn.execute("SELECT user_id FROM donor_profiles WHERE user_id = ?", (donor_id,)).fetchone()
        if not dp:
            conn.rollback()
            return {"ok": False, "error": "Donor profile not found."}

        conn.execute(
            """UPDATE donor_profiles
               SET verification_status = ?, verification_notes = ?, verified_by = ?, verified_at = ?, updated_at = ?
               WHERE user_id = ?""",
            (decision, notes.strip() or None, admin_id, now, now, donor_id),
        )
        log_audit(conn, admin_id, "donor_profile", donor_id, f"verification_{decision}", {"notes": notes.strip()})
        matched = _match_open_requests_for_donor_locked(conn, donor_id) if decision == "verified" else 0
        conn.commit()
        return {"ok": True, "matched_open_requests": matched}


def admin_set_account_deleted(conn, target_user_id: int, admin_id: int, delete: bool) -> dict:
    if target_user_id == admin_id:
        return {"ok": False, "error": "You cannot delete your own active admin session."}

    now = utc_now_str()
    with DB_WRITE_LOCK:
        conn.execute("BEGIN IMMEDIATE")
        if delete:
            conn.execute("UPDATE users SET deleted_at = ?, updated_at = ? WHERE id = ?", (now, now, target_user_id))
            conn.execute(
                "UPDATE request_notifications SET status = 'expired', responded_at = ? WHERE donor_id = ? AND status = 'pending'",
                (now, target_user_id),
            )
            log_audit(conn, admin_id, "user", target_user_id, "soft_deleted")
        else:
            conn.execute("UPDATE users SET deleted_at = NULL, updated_at = ? WHERE id = ?", (now, target_user_id))
            log_audit(conn, admin_id, "user", target_user_id, "restored")
        conn.commit()
        return {"ok": True}
