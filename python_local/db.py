import os
import sqlite3
import threading
import uuid
from datetime import datetime, timedelta, timezone

from security import hash_password

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
DEFAULT_DB_PATH = os.path.join(BASE_DIR, "blood_registry.db")

BLOOD_GROUPS = ["O-", "O+", "A-", "A+", "B-", "B+", "AB-", "AB+"]
URGENCY_LEVELS = ["critical", "urgent", "normal"]
COOLDOWN_DAYS = 90
MATCH_BATCH_SIZE = 15
MAX_OPEN_REQUESTS_PER_USER = 5

DB_WRITE_LOCK = threading.Lock()


def utc_now_str() -> str:
    return datetime.now(timezone.utc).strftime("%Y-%m-%d %H:%M:%S")


def utc_today_str() -> str:
    return datetime.now(timezone.utc).strftime("%Y-%m-%d")


def urgency_expiry_str(urgency: str) -> str:
    hours = {"critical": 6, "normal": 72}.get(urgency, 24)
    return (datetime.now(timezone.utc) + timedelta(hours=hours)).strftime("%Y-%m-%d %H:%M:%S")


def get_db_path() -> str:
    return os.environ.get("BLOOD_REGISTRY_DB", DEFAULT_DB_PATH)


def get_conn() -> sqlite3.Connection:
    conn = sqlite3.connect(get_db_path(), timeout=15.0, check_same_thread=False)
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA foreign_keys = ON")
    conn.execute("PRAGMA journal_mode = WAL")
    return conn


SCHEMA_SQL = """
CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    full_name TEXT NOT NULL,
    email TEXT NOT NULL UNIQUE,
    phone TEXT NOT NULL,
    password_hash TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'requester' CHECK (role IN ('donor', 'requester', 'admin')),
    account_status TEXT NOT NULL DEFAULT 'active' CHECK (account_status IN ('active', 'suspended')),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    deleted_at TEXT NULL
);

CREATE INDEX IF NOT EXISTS idx_users_role_status ON users(role, account_status, deleted_at);

CREATE TABLE IF NOT EXISTS donor_profiles (
    user_id INTEGER PRIMARY KEY,
    blood_group TEXT NOT NULL CHECK (blood_group IN ('A+','A-','B+','B-','AB+','AB-','O+','O-')),
    city TEXT NOT NULL,
    state TEXT NOT NULL,
    pincode TEXT NULL,
    verification_status TEXT NOT NULL DEFAULT 'unverified' CHECK (verification_status IN ('unverified','verified','rejected')),
    verification_notes TEXT NULL,
    verified_by INTEGER NULL,
    verified_at TEXT NULL,
    availability_status TEXT NOT NULL DEFAULT 'available' CHECK (availability_status IN ('available','unavailable')),
    last_donation_date TEXT NULL,
    next_eligible_date TEXT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (verified_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS idx_donor_match
    ON donor_profiles(verification_status, availability_status, blood_group, city, next_eligible_date);

CREATE TABLE IF NOT EXISTS blood_requests (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    request_token TEXT NOT NULL UNIQUE,
    requester_id INTEGER NOT NULL,
    patient_name TEXT NOT NULL,
    blood_group TEXT NOT NULL CHECK (blood_group IN ('A+','A-','B+','B-','AB+','AB-','O+','O-')),
    units_needed INTEGER NOT NULL DEFAULT 1,
    urgency TEXT NOT NULL DEFAULT 'urgent' CHECK (urgency IN ('critical','urgent','normal')),
    hospital_name TEXT NOT NULL,
    city TEXT NOT NULL,
    state TEXT NOT NULL,
    search_scope TEXT NOT NULL DEFAULT 'city' CHECK (search_scope IN ('city','state')),
    notes TEXT NULL,
    status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','notified','accepted','completed','cancelled','expired')),
    accepted_donor_id INTEGER NULL,
    accepted_at TEXT NULL,
    completed_at TEXT NULL,
    cancelled_at TEXT NULL,
    cancel_reason TEXT NULL,
    expires_at TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (requester_id) REFERENCES users(id),
    FOREIGN KEY (accepted_donor_id) REFERENCES users(id)
);

CREATE INDEX IF NOT EXISTS idx_req_status_expires ON blood_requests(status, expires_at);
CREATE INDEX IF NOT EXISTS idx_req_requester ON blood_requests(requester_id, status);
CREATE INDEX IF NOT EXISTS idx_req_city_group ON blood_requests(city, blood_group, status);

CREATE TABLE IF NOT EXISTS request_notifications (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    request_id INTEGER NOT NULL,
    donor_id INTEGER NOT NULL,
    match_rank INTEGER NOT NULL DEFAULT 1,
    status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','accepted','declined','superseded','expired')),
    notified_at TEXT NOT NULL,
    responded_at TEXT NULL,
    UNIQUE (request_id, donor_id),
    FOREIGN KEY (request_id) REFERENCES blood_requests(id) ON DELETE CASCADE,
    FOREIGN KEY (donor_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_notif_donor_status ON request_notifications(donor_id, status, notified_at);

CREATE TABLE IF NOT EXISTS notification_outbox (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    request_id INTEGER NULL,
    recipient_user_id INTEGER NOT NULL,
    channel TEXT NOT NULL CHECK (channel IN ('email', 'sms')),
    recipient_address TEXT NOT NULL,
    subject TEXT NOT NULL,
    body TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'sent_simulated' CHECK (status IN ('queued', 'sent_simulated')),
    created_at TEXT NOT NULL,
    FOREIGN KEY (request_id) REFERENCES blood_requests(id) ON DELETE SET NULL,
    FOREIGN KEY (recipient_user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_outbox_created ON notification_outbox(created_at DESC);

CREATE TABLE IF NOT EXISTS donations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    request_id INTEGER NOT NULL UNIQUE,
    donor_id INTEGER NOT NULL,
    units_donated INTEGER NOT NULL DEFAULT 1,
    donated_at TEXT NOT NULL,
    confirmed_by INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (request_id) REFERENCES blood_requests(id),
    FOREIGN KEY (donor_id) REFERENCES users(id),
    FOREIGN KEY (confirmed_by) REFERENCES users(id)
);

CREATE INDEX IF NOT EXISTS idx_don_donor_date ON donations(donor_id, donated_at);

CREATE TABLE IF NOT EXISTS audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    actor_id INTEGER NULL,
    entity_type TEXT NOT NULL,
    entity_id INTEGER NOT NULL,
    action TEXT NOT NULL,
    details TEXT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS idx_audit_entity ON audit_logs(entity_type, entity_id, created_at);
"""


DEMO_ACCOUNTS = [
    ("Admin", "Dr. Meera Nair", "admin@bloodregistry.local", "Demo@1234", "admin", None),
    ("Requester", "Aarav Kulkarni", "requester@bloodregistry.local", "Demo@1234", "requester", None),
    ("Donor (O-, Pune, Verified/Available)", "Priya Deshmukh", "donor.one@bloodregistry.local", "Demo@1234", "donor", ("O-", "Pune", "Maharashtra", "411001", "verified", "available")),
    ("Donor (A+, Pune, Verified/Available)", "Rohan Sharma", "donor.two@bloodregistry.local", "Demo@1234", "donor", ("A+", "Pune", "Maharashtra", "411004", "verified", "available")),
    ("Donor (B+, Mumbai, Verified/Unavailable)", "Neha Joshi", "donor.three@bloodregistry.local", "Demo@1234", "donor", ("B+", "Mumbai", "Maharashtra", "400001", "verified", "unavailable")),
    ("Donor (AB+, Bengaluru, Verified/Available)", "Vikram Rao", "donor.four@bloodregistry.local", "Demo@1234", "donor", ("AB+", "Bengaluru", "Karnataka", "560001", "verified", "available")),
    ("Donor (O+, Pune, Unverified)", "Kabir Verma", "donor.new@bloodregistry.local", "Demo@1234", "donor", ("O+", "Pune", "Maharashtra", "411014", "unverified", "available")),
]


def init_db_and_seed() -> None:
    with DB_WRITE_LOCK:
        conn = get_conn()
        try:
            conn.executescript(SCHEMA_SQL)
            count = conn.execute("SELECT COUNT(*) FROM users").fetchone()[0]
            if count > 0:
                return

            now = utc_now_str()
            demo_hash = hash_password("Demo@1234")
            conn.execute("BEGIN IMMEDIATE")

            user_ids: dict[str, int] = {}
            phone_seq = 10001
            for _, full_name, email, _, role, donor_meta in DEMO_ACCOUNTS:
                cur = conn.execute(
                    """INSERT INTO users (full_name, email, phone, password_hash, role, account_status, created_at, updated_at)
                       VALUES (?, ?, ?, ?, ?, 'active', ?, ?)""",
                    (full_name, email, f"+91-98000-{phone_seq}", demo_hash, role, now, now),
                )
                phone_seq += 1
                uid = int(cur.lastrowid)
                user_ids[email] = uid

                if role == "donor" and donor_meta is not None:
                    bg, city, state, pin, ver_status, avail_status = donor_meta
                    admin_id = user_ids["admin@bloodregistry.local"] if ver_status == "verified" else None
                    ver_at = now if ver_status == "verified" else None
                    conn.execute(
                        """INSERT INTO donor_profiles
                           (user_id, blood_group, city, state, pincode, verification_status, verified_by, verified_at, availability_status, updated_at)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)""",
                        (uid, bg, city, state, pin, ver_status, admin_id, ver_at, avail_status, now),
                    )

            requester_id = user_ids["requester@bloodregistry.local"]
            donor_a_pos = user_ids["donor.two@bloodregistry.local"]
            donor_o_neg = user_ids["donor.one@bloodregistry.local"]
            admin_id = user_ids["admin@bloodregistry.local"]

            # Sample Request 1: Notified in Pune needing A+ (matches Rohan A+ rank 1, Priya O- rank 2)
            req1_cur = conn.execute(
                """INSERT INTO blood_requests
                   (request_token, requester_id, patient_name, blood_group, units_needed, urgency,
                    hospital_name, city, state, search_scope, notes, status, expires_at, created_at, updated_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'city', ?, 'notified', ?, ?, ?)""",
                (
                    str(uuid.uuid4()),
                    requester_id,
                    "Suresh Kulkarni",
                    "A+",
                    2,
                    "urgent",
                    "Ruby Hall Clinic",
                    "Pune",
                    "Maharashtra",
                    "Scheduled surgery tomorrow morning; cross-match desk open 24x7.",
                    urgency_expiry_str("urgent"),
                    now,
                    now,
                ),
            )
            req1_id = int(req1_cur.lastrowid)

            for rank, (did, d_email, d_phone) in enumerate(
                [
                    (donor_a_pos, "donor.two@bloodregistry.local", "+91-98000-10004"),
                    (donor_o_neg, "donor.one@bloodregistry.local", "+91-98000-10003"),
                ],
                start=1,
            ):
                conn.execute(
                    """INSERT INTO request_notifications (request_id, donor_id, match_rank, status, notified_at)
                       VALUES (?, ?, ?, 'pending', ?)""",
                    (req1_id, did, rank, now),
                )
                msg = "Urgent A+ request (2 unit(s)) at Ruby Hall Clinic, Pune. Open your dashboard to accept."
                conn.execute(
                    """INSERT INTO notification_outbox (request_id, recipient_user_id, channel, recipient_address, subject, body, status, created_at)
                       VALUES (?, ?, 'email', ?, ?, ?, 'sent_simulated', ?)""",
                    (req1_id, did, d_email, "[Urgent] Blood Request #1 (A+)", msg, now),
                )
                conn.execute(
                    """INSERT INTO notification_outbox (request_id, recipient_user_id, channel, recipient_address, subject, body, status, created_at)
                       VALUES (?, ?, 'sms', ?, ?, ?, 'sent_simulated', ?)""",
                    (req1_id, did, d_phone, "SMS Alert", msg, now),
                )

            # Sample Request 2: Pending in Bengaluru needing O- (0 local O- donors -> demonstrates 0-match pending state)
            conn.execute(
                """INSERT INTO blood_requests
                   (request_token, requester_id, patient_name, blood_group, units_needed, urgency,
                    hospital_name, city, state, search_scope, notes, status, expires_at, created_at, updated_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'city', ?, 'pending', ?, ?, ?)""",
                (
                    str(uuid.uuid4()),
                    requester_id,
                    "Ananya Iyer",
                    "O-",
                    1,
                    "critical",
                    "Manipal Hospital",
                    "Bengaluru",
                    "Karnataka",
                    "Emergency trauma desk; 0 local O- matches yet.",
                    urgency_expiry_str("critical"),
                    now,
                    now,
                ),
            )

            conn.execute(
                """INSERT INTO audit_logs (actor_id, entity_type, entity_id, action, details, created_at)
                   VALUES (?, 'system', 1, 'demo_seeded', '{"donors":5,"requests":2}', ?)""",
                (admin_id, now),
            )
            conn.commit()
        except Exception:
            conn.rollback()
            raise
        finally:
            conn.close()


def print_demo_credentials(port: int = 8080) -> None:
    print("\n=== Blood Donor Registry (Python + SQLite) Demo Accounts ===")
    print(f"URL: http://localhost:{port}")
    print("Password for all demo accounts: Demo@1234")
    for label, name, email, _, _, _ in DEMO_ACCOUNTS:
        print(f"  - {label:42s} | {email:32s} | {name}")
    print("============================================================\n", flush=True)
