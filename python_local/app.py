import hashlib
import os
import secrets
import time
import uuid
from datetime import datetime, timedelta

from flask import Flask, flash, g, jsonify, make_response, redirect, render_template, request, session, url_for

from db import (
    BLOOD_GROUPS,
    DEMO_ACCOUNTS,
    get_conn,
    init_db_and_seed,
    print_demo_credentials,
    utc_today_str,
)
from logic import (
    accept_blood_request,
    admin_set_account_deleted,
    admin_verify_donor,
    cancel_blood_request,
    compatible_donor_groups,
    complete_blood_request,
    create_blood_request,
    decline_notification,
    donor_effective_state,
    expand_and_rematch_request,
    expire_stale_requests,
    login_user,
    register_user,
    release_acceptance,
    toggle_donor_availability,
)
from security import (
    SESSION_IDLE_SECONDS,
    can_submit_requests,
    get_client_ip,
    get_csrf_token,
    load_current_user,
    rate_limiter,
    require_auth,
    verify_csrf,
)


def create_app() -> Flask:
    app = Flask(__name__)
    app.secret_key = os.environ.get("APP_SECRET_KEY") or secrets.token_hex(32)
    app.config.update(
        SESSION_COOKIE_HTTPONLY=True,
        SESSION_COOKIE_SAMESITE="Lax",
        SESSION_COOKIE_SECURE=os.environ.get("COOKIE_SECURE", "0") == "1",
        PERMANENT_SESSION_LIFETIME=timedelta(seconds=SESSION_IDLE_SECONDS),
        RATELIMIT_LOGIN_MAX=int(os.environ.get("RATELIMIT_LOGIN_MAX", "10")),
        RATELIMIT_REGISTER_MAX=int(os.environ.get("RATELIMIT_REGISTER_MAX", "6")),
        RATELIMIT_WINDOW_SEC=int(os.environ.get("RATELIMIT_WINDOW_SEC", "300")),
    )

    init_db_and_seed()

    @app.before_request
    def before_request():
        g.db = get_conn()
        g.current_user = load_current_user(g.db)

    @app.after_request
    def apply_security_headers(response):
        response.headers.setdefault("X-Content-Type-Options", "nosniff")
        response.headers.setdefault("X-Frame-Options", "DENY")
        response.headers.setdefault("Referrer-Policy", "strict-origin-when-cross-origin")
        response.headers.setdefault("Permissions-Policy", "geolocation=(), microphone=(), camera=()")
        response.headers.setdefault(
            "Content-Security-Policy",
            "default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; "
            "script-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'",
        )
        return response

    @app.teardown_request
    def teardown_request(_exc):
        conn = getattr(g, "db", None)
        if conn is not None:
            conn.close()

    @app.context_processor
    def inject_globals():
        return {
            "current_user": getattr(g, "current_user", None),
            "csrf_token": get_csrf_token(),
            "blood_groups": BLOOD_GROUPS,
            "compatible_donor_groups": compatible_donor_groups,
            "donor_effective_state": donor_effective_state,
            "can_submit_requests": can_submit_requests,
            "badge_class": status_badge_class,
            "fmt_dt": format_dt,
        }

    @app.route("/")
    def index():
        expire_stale_requests(g.db)
        today = utc_today_str()
        verified_available = g.db.execute(
            """SELECT COUNT(*) FROM users u
               INNER JOIN donor_profiles dp ON dp.user_id = u.id
               WHERE u.deleted_at IS NULL AND u.account_status = 'active'
                 AND dp.verification_status = 'verified' AND dp.availability_status = 'available'
                 AND (dp.next_eligible_date IS NULL OR dp.next_eligible_date <= ?)""",
            (today,),
        ).fetchone()[0]
        open_requests = g.db.execute(
            "SELECT COUNT(*) FROM blood_requests WHERE status IN ('pending', 'notified')"
        ).fetchone()[0]
        accepted_active = g.db.execute(
            "SELECT COUNT(*) FROM blood_requests WHERE status = 'accepted'"
        ).fetchone()[0]
        completed_total = g.db.execute(
            "SELECT COUNT(*) FROM blood_requests WHERE status = 'completed'"
        ).fetchone()[0]

        group_rows = g.db.execute(
            """SELECT dp.blood_group, COUNT(*) AS ready_count
               FROM users u
               INNER JOIN donor_profiles dp ON dp.user_id = u.id
               WHERE u.deleted_at IS NULL AND u.account_status = 'active'
                 AND dp.verification_status = 'verified' AND dp.availability_status = 'available'
                 AND (dp.next_eligible_date IS NULL OR dp.next_eligible_date <= ?)
               GROUP BY dp.blood_group""",
            (today,),
        ).fetchall()
        group_counts = {bg: 0 for bg in BLOOD_GROUPS}
        for row in group_rows:
            group_counts[row["blood_group"]] = int(row["ready_count"])

        open_list = g.db.execute(
            """SELECT id, blood_group, units_needed, urgency, hospital_name, city, state, status, expires_at, created_at
               FROM blood_requests
               WHERE status IN ('pending', 'notified', 'accepted')
               ORDER BY CASE urgency WHEN 'critical' THEN 1 WHEN 'urgent' THEN 2 ELSE 3 END, created_at DESC
               LIMIT 8"""
        ).fetchall()

        return render_template(
            "index.html",
            stats={
                "verified_available": verified_available,
                "open_requests": open_requests,
                "accepted_active": accepted_active,
                "completed_total": completed_total,
            },
            group_counts=group_counts,
            open_requests=open_list,
        )

    @app.route("/login", methods=["GET", "POST"])
    def login():
        if g.current_user:
            return redirect(url_for("dashboard"))
        error = ""
        email_val = ""
        if request.method == "POST":
            verify_csrf()
            ip = get_client_ip()
            allowed, retry_after = rate_limiter.check_and_record(
                f"login:{ip}",
                app.config["RATELIMIT_LOGIN_MAX"],
                app.config["RATELIMIT_WINDOW_SEC"],
            )
            if not allowed:
                resp = make_response(
                    render_template(
                        "login.html",
                        error=f"Too many login attempts. Please retry in {retry_after} seconds.",
                        email_val=(request.form.get("email") or "").strip(),
                        demo_accounts=DEMO_ACCOUNTS,
                    ),
                    429,
                )
                resp.headers["Retry-After"] = str(retry_after)
                return resp

            email_val = (request.form.get("email") or "").strip()
            password = request.form.get("password") or ""
            res = login_user(g.db, email_val, password, client_ip=ip)
            if res["ok"]:
                session.clear()
                session.permanent = True
                session["user_id"] = int(res["user"]["id"])
                session["csrf_token"] = secrets.token_hex(32)
                session["last_seen_at"] = int(time.time())
                flash(f"Signed in as {res['user']['full_name']}.", "success")
                return redirect(url_for("dashboard"))
            error = res["error"]

        return render_template("login.html", error=error, email_val=email_val, demo_accounts=DEMO_ACCOUNTS)

    @app.route("/register", methods=["GET", "POST"])
    def register():
        if g.current_user:
            return redirect(url_for("dashboard"))
        req_role = (request.args.get("role") or "donor").strip()
        if req_role not in ("donor", "requester"):
            req_role = "donor"
        error = ""
        form = {
            "full_name": "",
            "email": "",
            "phone": "",
            "role": req_role,
            "blood_group": "O+",
            "city": "Pune",
            "state": "Maharashtra",
            "pincode": "",
        }
        if request.method == "POST":
            verify_csrf()
            ip = get_client_ip()
            allowed, retry_after = rate_limiter.check_and_record(
                f"register:{ip}",
                app.config["RATELIMIT_REGISTER_MAX"],
                app.config["RATELIMIT_WINDOW_SEC"],
            )
            if not allowed:
                resp = make_response(
                    render_template(
                        "register.html",
                        error=f"Too many registration attempts. Please retry in {retry_after} seconds.",
                        form=form,
                    ),
                    429,
                )
                resp.headers["Retry-After"] = str(retry_after)
                return resp

            for k in form:
                form[k] = (request.form.get(k) or form[k]).strip()
            res = register_user(g.db, request.form)
            if res["ok"]:
                session.clear()
                session.permanent = True
                session["user_id"] = int(res["user_id"])
                session["csrf_token"] = secrets.token_hex(32)
                session["last_seen_at"] = int(time.time())
                msg = (
                    "Account created! Your donor profile starts as unverified until an admin approves it."
                    if form["role"] == "donor"
                    else "Account created! You can now submit an urgent blood request."
                )
                flash(msg, "success")
                return redirect(url_for("dashboard"))
            error = res["error"]
        return render_template("register.html", error=error, form=form)

    @app.route("/logout", methods=["POST"])
    def logout():
        verify_csrf()
        session.clear()
        flash("You have been signed out.", "info")
        return redirect(url_for("login"))

    @app.route("/dashboard")
    @require_auth()
    def dashboard():
        expire_stale_requests(g.db)
        g.current_user_loaded = False
        user = load_current_user(g.db)
        if not user:
            return redirect(url_for("login"))

        sig = compute_state_signature(g.db)
        submitted_requests = []
        donor_notifications = []
        donor_donations = []
        admin_donors = []
        admin_requests = []
        admin_outbox = []
        admin_logs = []

        if can_submit_requests(user):
            submitted_requests = g.db.execute(
                """SELECT br.*,
                          d.full_name AS donor_name, d.phone AS donor_phone, d.email AS donor_email, dp.blood_group AS donor_blood_group,
                          (SELECT COUNT(*) FROM request_notifications rn WHERE rn.request_id = br.id) AS total_notified,
                          (SELECT COUNT(*) FROM request_notifications rn WHERE rn.request_id = br.id AND rn.status = 'pending') AS pending_responses,
                          (SELECT COUNT(*) FROM request_notifications rn WHERE rn.request_id = br.id AND rn.status = 'declined') AS declined_responses
                   FROM blood_requests br
                   LEFT JOIN users d ON d.id = br.accepted_donor_id
                   LEFT JOIN donor_profiles dp ON dp.user_id = d.id
                   WHERE br.requester_id = ?
                   ORDER BY br.created_at DESC""",
                (int(user["id"]),),
            ).fetchall()

        if user["role"] == "donor":
            donor_notifications = g.db.execute(
                """SELECT rn.id AS notif_id, rn.status AS notif_status, rn.notified_at, rn.responded_at,
                          br.*, u.full_name AS requester_name, u.phone AS requester_phone, u.email AS requester_email
                   FROM request_notifications rn
                   INNER JOIN blood_requests br ON br.id = rn.request_id
                   INNER JOIN users u ON u.id = br.requester_id
                   WHERE rn.donor_id = ?
                   ORDER BY CASE rn.status
                              WHEN 'accepted' THEN 1
                              WHEN 'pending' THEN 2
                              WHEN 'declined' THEN 3
                              WHEN 'superseded' THEN 4
                              ELSE 5
                            END, rn.notified_at DESC""",
                (int(user["id"]),),
            ).fetchall()
            donor_donations = g.db.execute(
                """SELECT d.*, br.patient_name, br.hospital_name, br.city
                   FROM donations d
                   INNER JOIN blood_requests br ON br.id = d.request_id
                   WHERE d.donor_id = ?
                   ORDER BY d.donated_at DESC""",
                (int(user["id"]),),
            ).fetchall()

        if user["role"] == "admin":
            admin_donors = g.db.execute(
                """SELECT u.id, u.full_name, u.email, u.phone, u.account_status, u.deleted_at,
                          dp.blood_group, dp.city, dp.state, dp.verification_status, dp.availability_status, dp.next_eligible_date
                   FROM users u
                   INNER JOIN donor_profiles dp ON dp.user_id = u.id
                   WHERE u.role = 'donor'
                   ORDER BY CASE dp.verification_status WHEN 'unverified' THEN 1 WHEN 'verified' THEN 2 ELSE 3 END, u.created_at DESC"""
            ).fetchall()
            admin_requests = g.db.execute(
                """SELECT br.*, req.full_name AS requester_name, don.full_name AS accepted_donor_name
                   FROM blood_requests br
                   INNER JOIN users req ON req.id = br.requester_id
                   LEFT JOIN users don ON don.id = br.accepted_donor_id
                   ORDER BY br.created_at DESC
                   LIMIT 30"""
            ).fetchall()
            admin_outbox = g.db.execute(
                """SELECT o.*, u.full_name AS recipient_name
                   FROM notification_outbox o
                   INNER JOIN users u ON u.id = o.recipient_user_id
                   ORDER BY o.id DESC
                   LIMIT 25"""
            ).fetchall()
            admin_logs = g.db.execute(
                """SELECT al.*, u.full_name AS actor_name
                   FROM audit_logs al
                   LEFT JOIN users u ON u.id = al.actor_id
                   ORDER BY al.id DESC
                   LIMIT 25"""
            ).fetchall()

        return render_template(
            "dashboard.html",
            user=user,
            state_signature=sig,
            submitted_requests=submitted_requests,
            donor_notifications=donor_notifications,
            donor_donations=donor_donations,
            admin_donors=admin_donors,
            admin_requests=admin_requests,
            admin_outbox=admin_outbox,
            admin_logs=admin_logs,
        )

    @app.route("/request/new", methods=["GET", "POST"])
    @require_auth(["requester", "donor"])
    def request_create():
        user = g.current_user
        if not can_submit_requests(user):
            flash("Verified donor status is required before a donor account can submit blood requests.", "warning")
            return redirect(url_for("dashboard"))

        error = ""
        form = {
            "patient_name": "",
            "blood_group": "A+",
            "units_needed": "1",
            "urgency": "urgent",
            "hospital_name": "",
            "city": user.get("city") or "Pune",
            "state": user.get("state") or "Maharashtra",
            "notes": "",
            "request_token": str(uuid.uuid4()),
        }
        if request.method == "POST":
            verify_csrf()
            for k in form:
                form[k] = (request.form.get(k) or form[k]).strip()
            res = create_blood_request(g.db, user, form)
            if res["ok"]:
                if res.get("duplicate"):
                    flash("Request was already submitted.", "info")
                elif res["matched"] > 0:
                    flash(f"Request submitted! Matched and notified {res['matched']} compatible verified donor(s).", "success")
                else:
                    flash(
                        f"Request saved as pending, but 0 eligible donors were found in {form['city']}. Try expanding search to state from your dashboard.",
                        "warning",
                    )
                return redirect(url_for("dashboard"))
            error = res["error"]

        return render_template("request_create.html", error=error, form=form)

    @app.route("/request/action", methods=["POST"])
    @require_auth(["requester", "donor", "admin"])
    def request_action():
        verify_csrf()
        user = g.current_user
        try:
            request_id = int(request.form.get("request_id") or 0)
        except ValueError:
            request_id = 0
        action = request.form.get("action") or ""
        reason = request.form.get("reason") or ""

        if request_id <= 0:
            flash("Invalid request ID.", "error")
            return redirect(url_for("dashboard"))

        if action == "complete":
            res = complete_blood_request(g.db, request_id, user)
            flash(
                f"Donation marked completed! Donor placed on 90-day cooldown until {res['cooldown_until']}."
                if res["ok"]
                else res["error"],
                "success" if res["ok"] else "error",
            )
        elif action == "cancel":
            res = cancel_blood_request(g.db, request_id, user, reason)
            flash("Request cancelled." if res["ok"] else res["error"], "success" if res["ok"] else "error")
        elif action == "release":
            res = release_acceptance(g.db, request_id, user, reason)
            flash("Match released and request re-opened for matching." if res["ok"] else res["error"], "success" if res["ok"] else "error")
        elif action == "expand_rematch":
            res = expand_and_rematch_request(g.db, request_id, user)
            if res["ok"]:
                if res["matched"] > 0:
                    flash(f"Expanded search and notified {res['matched']} additional donor(s).", "success")
                else:
                    flash("No additional eligible donors found right now.", "warning")
            else:
                flash(res["error"], "error")
        else:
            flash("Unsupported request action.", "error")
        return redirect(url_for("dashboard"))

    @app.route("/donor/action", methods=["POST"])
    @require_auth(["donor"])
    def donor_action():
        verify_csrf()
        user = g.current_user
        action = request.form.get("action") or ""
        try:
            request_id = int(request.form.get("request_id") or 0)
        except ValueError:
            request_id = 0

        if action == "toggle_availability":
            target = request.form.get("availability_status") or ""
            res = toggle_donor_availability(g.db, user, target)
            if res["ok"]:
                extra = f" Matched you to {res['matched_open_requests']} open request(s)!" if res["matched_open_requests"] > 0 else ""
                flash(f"Availability updated to {target}.{extra}", "success")
            else:
                flash(res["error"], "error")
        elif action == "accept":
            res = accept_blood_request(g.db, request_id, int(user["id"]))
            flash(
                "Request accepted! Requester contact details are now unlocked." if res["ok"] else res["error"],
                "success" if res["ok"] else "error",
            )
        elif action == "decline":
            res = decline_notification(g.db, request_id, int(user["id"]))
            flash("Notification declined." if res["ok"] else res["error"], "info" if res["ok"] else "error")
        elif action == "release":
            reason = request.form.get("reason") or "Donor unable to attend"
            res = release_acceptance(g.db, request_id, user, reason)
            flash("Acceptance released; request re-opened to other donors." if res["ok"] else res["error"], "info" if res["ok"] else "error")
        else:
            flash("Unsupported donor action.", "error")

        return redirect(url_for("dashboard"))

    @app.route("/admin/action", methods=["POST"])
    @require_auth(["admin"])
    def admin_action():
        verify_csrf()
        admin = g.current_user
        action = request.form.get("action") or ""

        if action == "verify_donor":
            donor_id = int(request.form.get("donor_id") or 0)
            decision = request.form.get("decision") or ""
            notes = request.form.get("notes") or ""
            res = admin_verify_donor(g.db, donor_id, int(admin["id"]), decision, notes)
            if res["ok"]:
                extra = f" Automatically matched to {res['matched_open_requests']} open request(s)." if res["matched_open_requests"] > 0 else ""
                flash(f"Donor marked {decision}.{extra}", "success")
            else:
                flash(res["error"], "error")
        elif action == "soft_delete":
            uid = int(request.form.get("user_id") or 0)
            res = admin_set_account_deleted(g.db, uid, int(admin["id"]), True)
            flash("User soft-deleted." if res["ok"] else res["error"], "info" if res["ok"] else "error")
        elif action == "restore_user":
            uid = int(request.form.get("user_id") or 0)
            res = admin_set_account_deleted(g.db, uid, int(admin["id"]), False)
            flash("User account restored." if res["ok"] else res["error"], "success" if res["ok"] else "error")
        else:
            flash("Unsupported admin action.", "error")

        return redirect(url_for("dashboard"))

    @app.route("/api/state")
    @require_auth(json_mode=True)
    def api_state():
        expire_stale_requests(g.db)
        user = g.current_user
        return jsonify({
            "user_id": int(user["id"]),
            "role": user["role"],
            "signature": compute_state_signature(g.db),
        })

    return app


def compute_state_signature(conn) -> str:
    row = conn.execute(
        """SELECT COALESCE(MAX(updated_at), '0') AS req_ts,
                  (SELECT COUNT(*) FROM request_notifications) AS notif_cnt,
                  (SELECT COALESCE(MAX(updated_at), '0') FROM donor_profiles) AS dp_ts,
                  (SELECT COUNT(*) FROM notification_outbox) AS outbox_cnt
           FROM blood_requests"""
    ).fetchone()
    raw = f"{row['req_ts']}|{row['notif_cnt']}|{row['dp_ts']}|{row['outbox_cnt']}"
    return hashlib.md5(raw.encode("utf-8")).hexdigest()


def status_badge_class(status: str) -> str:
    return {
        "available": "badge-success",
        "verified": "badge-success",
        "completed": "badge-success",
        "accepted": "badge-success",
        "sent_simulated": "badge-success",
        "notified": "badge-warning",
        "pending": "badge-warning",
        "urgent": "badge-warning",
        "critical": "badge-danger",
        "rejected": "badge-danger",
        "deleted": "badge-danger",
        "cancelled": "badge-danger",
        "expired": "badge-danger",
        "declined": "badge-danger",
    }.get(status, "badge-neutral")


def format_dt(dt_str: str) -> str:
    if not dt_str:
        return "—"
    try:
        dt = datetime.strptime(dt_str, "%Y-%m-%d %H:%M:%S")
        return dt.strftime("%b %d, %H:%M UTC")
    except Exception:
        return dt_str


def pick_available_port(preferred: int) -> int:
    import socket

    candidates = [preferred] + [p for p in (8080, 5000, 5050, 8888, 3000) if p != preferred]
    for port in candidates:
        try:
            with socket.create_server(("127.0.0.1", port)):
                return port
        except OSError:
            continue
    return preferred


if __name__ == "__main__":
    application = create_app()
    preferred_port = int(os.environ.get("PORT", "8080"))
    chosen_port = pick_available_port(preferred_port)
    if chosen_port != preferred_port:
        print(
            f"[Notice] Port {preferred_port} was blocked by Windows socket permissions; "
            f"serving on http://localhost:{chosen_port} instead.",
            flush=True,
        )
    print_demo_credentials(chosen_port)
    application.run(host="127.0.0.1", port=chosen_port, debug=False, threaded=True, load_dotenv=False)
