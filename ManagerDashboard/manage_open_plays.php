<?php
session_start();

// 1. Enforce Role-Based Access Control (RBAC) - Managers only
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'Manager') {
    header("Location: ../login.php");
    exit();
}

require_once '../includes/db.php';

$today           = date("Y-m-d");
$now_time        = date("H:i:s");
$now_datetime    = date("Y-m-d H:i:s");
$formatted_today = date("l, F j, Y");

$user_id    = (int)$_SESSION['user_id'];
$first_name = $_SESSION['first_name'] ?? 'Manager';

// 2. Fetch Manager Profile (Avatar & Facility City)
$display_avatar = "default_avatar.png";
$manager_city   = "Facility HQ";

$stmt_profile = sqlsrv_query($conn, "SELECT avatar_url, city FROM dbo.users WHERE user_id = ?", [$user_id]);
if ($stmt_profile !== false) {
    if ($profile_row = sqlsrv_fetch_array($stmt_profile, SQLSRV_FETCH_ASSOC)) {
        if (!empty($profile_row['avatar_url'])) {
            $display_avatar = $profile_row['avatar_url'];
        }
        if (!empty($profile_row['city'])) {
            $manager_city = $profile_row['city'];
        }
    }
    sqlsrv_free_stmt($stmt_profile);
}

// Flash & inline alert state
$success_msg = "";
$error_msg   = "";

if (isset($_GET['status'])) {
    if ($_GET['status'] === 'created') {
        $success_msg = "Open Play session published! Players can now view and join the roster.";
    } elseif ($_GET['status'] === 'cancelled') {
        $success_msg = "Open Play session cancelled and removed. Linked player bookings were updated to Cancelled.";
    }
}

$form_values = [
    'court_id'        => '',
    'title'           => '',
    'skill_level_req' => 'All Levels',
    'play_date'       => $today,
    'start_time'      => '08:00',
    'end_time'        => '10:00',
    'fee'             => '150.00',
    'max_slots'       => '8'
];

// 3. Handle POST Actions (Create or Cancel Open Play)
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['action'])) {

    // ACTION A: Publish New Open Play Session
    if ($_POST['action'] === 'create_open_play') {
        $court_id        = (int)($_POST['court_id'] ?? 0);
        $title           = trim($_POST['title'] ?? '');
        $skill_level_req = trim($_POST['skill_level_req'] ?? 'All Levels');
        $play_date       = trim($_POST['play_date'] ?? '');
        $start_time_raw  = trim($_POST['start_time'] ?? '');
        $end_time_raw    = trim($_POST['end_time'] ?? '');
        $fee             = isset($_POST['fee']) ? (float)$_POST['fee'] : -1;
        $max_slots       = (int)($_POST['max_slots'] ?? 0);

        $form_values = [
            'court_id'        => $court_id,
            'title'           => $title,
            'skill_level_req' => $skill_level_req,
            'play_date'       => $play_date,
            'start_time'      => $start_time_raw,
            'end_time'        => $end_time_raw,
            'fee'             => $_POST['fee'] ?? '150.00',
            'max_slots'       => $max_slots
        ];

        $allowed_skills = ['All Levels', 'Beginner', 'Intermediate', 'Advanced'];
        $start_time_sql = strlen($start_time_raw) === 5 ? $start_time_raw . ":00" : $start_time_raw;
        $end_time_sql   = strlen($end_time_raw) === 5 ? $end_time_raw . ":00" : $end_time_raw;

        if ($court_id <= 0 || $title === '' || $play_date === '' || $start_time_raw === '' || $end_time_raw === '') {
            $error_msg = "Please complete all required session fields.";
        } elseif (mb_strlen($title) > 50) {
            $error_msg = "Session title must be 50 characters or fewer.";
        } elseif (!in_array($skill_level_req, $allowed_skills, true)) {
            $error_msg = "Please select a valid skill level requirement.";
        } elseif ($play_date < $today) {
            $error_msg = "Open Play date cannot be in the past.";
        } elseif ($end_time_sql <= $start_time_sql) {
            $error_msg = "End time must be later than start time.";
        } elseif ($play_date === $today && $start_time_sql <= $now_time) {
            $error_msg = "For sessions scheduled today, start time must be later than the current time.";
        } elseif ($fee < 0) {
            $error_msg = "Entry fee cannot be negative.";
        } elseif ($max_slots < 2 || $max_slots > 50) {
            $error_msg = "Max player slots must be between 2 and 50.";
        } else {
            // Verify court ownership & active status
            $sql_verify = "
                SELECT c.court_id
                FROM dbo.courts AS c
                INNER JOIN dbo.venues AS v ON c.venue_id = v.venue_id
                WHERE c.court_id = ? AND v.manager_id = ? AND c.is_active = 1
            ";
            $stmt_verify = sqlsrv_query($conn, $sql_verify, [$court_id, $user_id]);
            $valid_court = ($stmt_verify !== false && sqlsrv_has_rows($stmt_verify));
            if ($stmt_verify !== false) {
                sqlsrv_free_stmt($stmt_verify);
            }

            if (!$valid_court) {
                $error_msg = "Selected court is invalid, inactive, or does not belong to your venues.";
            } else {
                // Check overlap against existing Open Plays
                $sql_conflict_op = "
                    SELECT TOP 1 title
                    FROM dbo.open_plays
                    WHERE court_id = ? AND play_date = ? AND start_time < ? AND end_time > ?
                ";
                $stmt_op = sqlsrv_query($conn, $sql_conflict_op, [$court_id, $play_date, $end_time_sql, $start_time_sql]);
                $op_conflict = ($stmt_op !== false) ? sqlsrv_fetch_array($stmt_op, SQLSRV_FETCH_ASSOC) : null;
                if ($stmt_op !== false) {
                    sqlsrv_free_stmt($stmt_op);
                }

                // Check overlap against Confirmed Private Rentals & Manager Time Blocks
                $sql_conflict_bk = "
                    SELECT TOP 1 status, total_amount
                    FROM dbo.bookings
                    WHERE court_id = ?
                      AND booking_date = ?
                      AND start_time < ?
                      AND end_time > ?
                      AND (
                          (booking_type = 'Private_Rental' AND status = 'Confirmed')
                          OR (status = 'Cancelled' AND total_amount = 0.00)
                      )
                ";
                $stmt_bk = sqlsrv_query($conn, $sql_conflict_bk, [$court_id, $play_date, $end_time_sql, $start_time_sql]);
                $bk_conflict = ($stmt_bk !== false) ? sqlsrv_fetch_array($stmt_bk, SQLSRV_FETCH_ASSOC) : null;
                if ($stmt_bk !== false) {
                    sqlsrv_free_stmt($stmt_bk);
                }

                if ($op_conflict) {
                    $error_msg = 'Schedule conflict: "' . $op_conflict['title'] . '" is already scheduled on this court during that window.';
                } elseif ($bk_conflict) {
                    $error_msg = ($bk_conflict['status'] === 'Cancelled' && (float)$bk_conflict['total_amount'] == 0.0)
                        ? "Schedule conflict: This court has blocked maintenance/unavailable hours during that window."
                        : "Schedule conflict: A confirmed private court rental already occupies that time slot.";
                } else {
                    $sql_insert = "
                        INSERT INTO dbo.open_plays (court_id, title, skill_level_req, play_date, start_time, end_time, fee, max_slots, created_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ";
                    $stmt_insert = sqlsrv_query($conn, $sql_insert, [
                        $court_id,
                        $title,
                        $skill_level_req,
                        $play_date,
                        $start_time_sql,
                        $end_time_sql,
                        $fee,
                        $max_slots,
                        $now_datetime
                    ]);

                    if ($stmt_insert !== false) {
                        sqlsrv_free_stmt($stmt_insert);
                        header("Location: manage_open_plays.php?status=created");
                        exit();
                    }
                    $error_msg = "Database error while creating the Open Play session. Please try again.";
                }
            }
        }
    }

    // ACTION B: Cancel & Remove an Upcoming Open Play Session
    if ($_POST['action'] === 'cancel_play' && isset($_POST['play_id'])) {
        $play_id = (int)$_POST['play_id'];

        $sql_owner = "
            SELECT o.play_id
            FROM dbo.open_plays AS o
            INNER JOIN dbo.courts AS c ON o.court_id = c.court_id
            INNER JOIN dbo.venues AS v ON c.venue_id = v.venue_id
            WHERE o.play_id = ?
              AND v.manager_id = ?
              AND (o.play_date > ? OR (o.play_date = ? AND o.end_time > ?))
        ";
        $stmt_owner = sqlsrv_query($conn, $sql_owner, [$play_id, $user_id, $today, $today, $now_time]);
        $owns_session = ($stmt_owner !== false && sqlsrv_has_rows($stmt_owner));

        // Free SELECT statement handle BEFORE starting transaction (prevents SQL Server Error 3988)
        if ($stmt_owner !== false) {
            sqlsrv_free_stmt($stmt_owner);
        }

        if (!$owns_session) {
            $error_msg = "Unable to cancel session. It may have already ended or does not belong to your facility.";
        } elseif (sqlsrv_begin_transaction($conn) === false) {
            die(print_r(sqlsrv_errors(), true));
        } else {
            $stmt_del_roster  = sqlsrv_query($conn, "DELETE FROM dbo.open_play_roster WHERE play_id = ?", [$play_id]);
            $stmt_upd_booking = sqlsrv_query($conn, "UPDATE dbo.bookings SET status = 'Cancelled', play_id = NULL WHERE play_id = ? AND booking_type = 'Open_Play'", [$play_id]);
            $stmt_del_play    = sqlsrv_query($conn, "DELETE FROM dbo.open_plays WHERE play_id = ?", [$play_id]);

            $ok = ($stmt_del_roster !== false && $stmt_upd_booking !== false && $stmt_del_play !== false);

            if ($stmt_del_roster !== false) sqlsrv_free_stmt($stmt_del_roster);
            if ($stmt_upd_booking !== false) sqlsrv_free_stmt($stmt_upd_booking);
            if ($stmt_del_play !== false) sqlsrv_free_stmt($stmt_del_play);

            if ($ok) {
                sqlsrv_commit($conn);
                header("Location: manage_open_plays.php?status=cancelled");
                exit();
            } else {
                sqlsrv_rollback($conn);
                $error_msg = "Failed to cancel the Open Play session due to a database error.";
            }
        }
    }
}

// 4. Fetch Manager's Active Courts for Dropdown
$manager_courts = [];
$sql_courts = "
    SELECT c.court_id, c.court_name, c.court_type, c.surface_type, v.venue_name
    FROM dbo.courts AS c
    INNER JOIN dbo.venues AS v ON c.venue_id = v.venue_id
    WHERE v.manager_id = ? AND c.is_active = 1
    ORDER BY v.venue_name ASC, c.court_name ASC
";
$stmt_courts = sqlsrv_query($conn, $sql_courts, [$user_id]);
if ($stmt_courts !== false) {
    while ($row = sqlsrv_fetch_array($stmt_courts, SQLSRV_FETCH_ASSOC)) {
        $manager_courts[] = $row;
    }
    sqlsrv_free_stmt($stmt_courts);
}

// 5. Fetch Upcoming & Live Open Play Sessions
$upcoming_plays = [];
$sql_upcoming = "
    SELECT o.play_id, o.title, o.skill_level_req, o.play_date, o.start_time, o.end_time, o.fee, o.max_slots,
           c.court_name, v.venue_name,
           (
               SELECT COUNT(*)
               FROM dbo.open_play_roster AS r
               INNER JOIN dbo.bookings AS rb ON r.booking_id = rb.booking_id
               WHERE r.play_id = o.play_id AND rb.status = 'Confirmed'
           ) AS booked_slots
    FROM dbo.open_plays AS o
    INNER JOIN dbo.courts AS c ON o.court_id = c.court_id
    INNER JOIN dbo.venues AS v ON c.venue_id = v.venue_id
    WHERE v.manager_id = ?
      AND (o.play_date > ? OR (o.play_date = ? AND o.end_time > ?))
    ORDER BY o.play_date ASC, o.start_time ASC
";
$stmt_upcoming = sqlsrv_query($conn, $sql_upcoming, [$user_id, $today, $today, $now_time]);
if ($stmt_upcoming !== false) {
    while ($row = sqlsrv_fetch_array($stmt_upcoming, SQLSRV_FETCH_ASSOC)) {
        $upcoming_plays[] = $row;
    }
    sqlsrv_free_stmt($stmt_upcoming);
}
$upcoming_count = count($upcoming_plays);

// 6. Fetch Confirmed Roster Participants (Primary Players + Guests)
$rosters_by_play = [];
$sql_rosters = "
    SELECT r.play_id, r.guest_name, r.registered_at,
           u.first_name, u.last_name, u.skill_level, u.avatar_url
    FROM dbo.open_play_roster AS r
    INNER JOIN dbo.bookings AS rb ON r.booking_id = rb.booking_id
    INNER JOIN dbo.users AS u ON r.user_id = u.user_id
    INNER JOIN dbo.open_plays AS o ON r.play_id = o.play_id
    INNER JOIN dbo.courts AS c ON o.court_id = c.court_id
    INNER JOIN dbo.venues AS v ON c.venue_id = v.venue_id
    WHERE v.manager_id = ?
      AND rb.status = 'Confirmed'
      AND (o.play_date > ? OR (o.play_date = ? AND o.end_time > ?))
    ORDER BY r.registered_at ASC
";
$stmt_rosters = sqlsrv_query($conn, $sql_rosters, [$user_id, $today, $today, $now_time]);
if ($stmt_rosters !== false) {
    while ($r_row = sqlsrv_fetch_array($stmt_rosters, SQLSRV_FETCH_ASSOC)) {
        $rosters_by_play[(int)$r_row['play_id']][] = $r_row;
    }
    sqlsrv_free_stmt($stmt_rosters);
}

// 7. Fetch Recent Past Open Play Sessions (Last 10)
$past_plays = [];
$sql_past = "
    SELECT TOP 10 o.play_id, o.title, o.skill_level_req, o.play_date, o.start_time, o.end_time, o.fee, o.max_slots,
           c.court_name, v.venue_name,
           (
               SELECT COUNT(*)
               FROM dbo.open_play_roster AS r
               INNER JOIN dbo.bookings AS rb ON r.booking_id = rb.booking_id
               WHERE r.play_id = o.play_id AND rb.status IN ('Confirmed', 'Completed')
           ) AS attended_slots
    FROM dbo.open_plays AS o
    INNER JOIN dbo.courts AS c ON o.court_id = c.court_id
    INNER JOIN dbo.venues AS v ON c.venue_id = v.venue_id
    WHERE v.manager_id = ?
      AND (o.play_date < ? OR (o.play_date = ? AND o.end_time <= ?))
    ORDER BY o.play_date DESC, o.start_time DESC
";
$stmt_past = sqlsrv_query($conn, $sql_past, [$user_id, $today, $today, $now_time]);
if ($stmt_past !== false) {
    while ($row = sqlsrv_fetch_array($stmt_past, SQLSRV_FETCH_ASSOC)) {
        $past_plays[] = $row;
    }
    sqlsrv_free_stmt($stmt_past);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Open Plays - RALLIQ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="../ralliq-theme.css?v=5">
</head>
<body>

    <!-- Top Navigation Bar -->
    <nav class="navbar navbar-expand-lg navbar-ralliq sticky-top py-3">
        <div class="container">
            <a class="navbar-brand d-flex align-items-center gap-2" href="manager_dashboard.php">
                <img src="../assets/RalliQ Main Logo.png" alt="RALLIQ Logo" height="30">
                <span class="badge rounded-pill badge-slate px-2 py-1" style="font-size: 0.7rem; letter-spacing: 0.5px;">ADMIN</span>
            </a>

            <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#managerNavbar" aria-controls="managerNavbar" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>

            <div class="collapse navbar-collapse" id="managerNavbar">
                <ul class="navbar-nav me-auto mb-2 mb-lg-0 ms-lg-4 gap-lg-2">
                    <li class="nav-item"><a class="nav-link" href="manager_dashboard.php">Dashboard</a></li>
                    <li class="nav-item"><a class="nav-link" href="manage_courts.php">Venue &amp; Courts</a></li>
                    <li class="nav-item"><a class="nav-link" href="facility_scheduling.php">Facility Scheduling</a></li>
                    <li class="nav-item"><a class="nav-link active" aria-current="page" href="manage_open_plays.php">Open Plays</a></li>
                    <li class="nav-item"><a class="nav-link" href="manage_rentals.php">Court Rentals</a></li>
                </ul>

                <div class="d-flex align-items-center gap-3">
                    <a href="edit_profile.php" class="d-flex align-items-center text-decoration-none gap-2">
                        <img src="../avatars/<?php echo htmlspecialchars($display_avatar); ?>" onerror="this.src='../avatars/default_avatar.png';" alt="Manager Avatar" class="nav-avatar">
                        <span class="fw-semibold small text-dark">My Profile</span>
                    </a>
                    <a href="../logout.php" class="btn btn-sm btn-outline-danger rounded-pill px-3 fw-semibold">Logout</a>
                </div>
            </div>
        </div>
    </nav>

    <!-- Main Container -->
    <main class="container py-4 py-md-5">

        <!-- Hero Header Banner -->
        <section class="dashboard-banner card-custom p-4 p-md-5 mb-4 position-relative overflow-hidden" style="background-image: url('../assets/Player Welcome Banner.png'); background-size: cover; background-position: center;">
            <div class="d-flex flex-column flex-md-row align-items-start align-items-md-center justify-content-between gap-3">
                <div class="d-flex align-items-center gap-3 gap-md-4">
                    <div class="rounded-4 bg-white d-flex align-items-center justify-content-center flex-shrink-0 shadow-sm" style="width: 68px; height: 68px;">
                        <img src="../assets/Open Play Session Icon.png" alt="Open Play Icon" style="width: 44px; height: 44px; object-fit: contain;">
                    </div>
                    <div>
                        <span class="badge rounded-pill badge-slate px-3 py-2 mb-2 fw-semibold" style="font-size: 0.75rem; letter-spacing: 0.4px;">
                            ADMIN &bull; OPEN PLAY OPERATIONS
                        </span>
                        <h1 class="h2 fw-bold mb-1">Manage Open Plays</h1>
                        <p class="mb-0 fw-medium text-muted">
                            <?php echo htmlspecialchars($formatted_today); ?> &bull; <?php echo htmlspecialchars($manager_city); ?>
                        </p>
                    </div>
                </div>

                <span class="badge rounded-pill bg-white text-dark border px-3 py-2 fw-semibold shadow-sm">
                    <?php echo $upcoming_count; ?> Active Session<?php echo $upcoming_count === 1 ? '' : 's'; ?>
                </span>
            </div>
        </section>

        <!-- Feedback Alerts -->
        <?php if ($success_msg !== ''): ?>
            <div class="alert alert-success border-0 rounded-4 shadow-sm d-flex align-items-center justify-content-between mb-4" role="alert">
                <span class="fw-medium"><?php echo htmlspecialchars($success_msg); ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <?php if ($error_msg !== ''): ?>
            <div class="alert alert-danger border-0 rounded-4 shadow-sm d-flex align-items-center justify-content-between mb-4" role="alert">
                <span class="fw-medium"><?php echo htmlspecialchars($error_msg); ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Two-Column Operations Grid -->
        <section class="row g-4">

            <!-- Left Column: Host New Open Play Form -->
            <div class="col-12 col-lg-5">
                <div class="card card-custom p-4">
                    <div class="d-flex align-items-center gap-3 pb-3 mb-4 border-bottom">
                        <img src="../assets/Open Play Session Icon.png" alt="Host Session" style="width: 40px; height: 40px; object-fit: contain;">
                        <div>
                            <h2 class="h5 fw-bold mb-0">Host New Open Play</h2>
                            <p class="small text-stone mb-0">Publish a public drop-in roster on an active court</p>
                        </div>
                    </div>

                    <?php if (count($manager_courts) > 0): ?>
                        <form method="POST" action="manage_open_plays.php">
                            <input type="hidden" name="action" value="create_open_play">

                            <div class="mb-3">
                                <label for="court_id" class="form-label fw-semibold small">Select Court <span class="text-danger">*</span></label>
                                <select id="court_id" name="court_id" class="form-select form-control-custom" required>
                                    <option value="">-- Choose an active court --</option>
                                    <?php foreach ($manager_courts as $court): ?>
                                        <option value="<?php echo (int)$court['court_id']; ?>" <?php echo ((int)$form_values['court_id'] === (int)$court['court_id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($court['venue_name'] . " — " . $court['court_name'] . " (" . $court['court_type'] . ")"); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="mb-3">
                                <label for="title" class="form-label fw-semibold small">Session Title <span class="text-danger">*</span></label>
                                <input type="text" id="title" name="title" maxlength="50" class="form-control form-control-custom" placeholder="e.g., Friday Night Social Dinks" value="<?php echo htmlspecialchars($form_values['title']); ?>" required>
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-12 col-sm-6">
                                    <label for="skill_level_req" class="form-label fw-semibold small">Skill Bracket</label>
                                    <select id="skill_level_req" name="skill_level_req" class="form-select form-control-custom">
                                        <?php foreach (['All Levels', 'Beginner', 'Intermediate', 'Advanced'] as $skill): ?>
                                            <option value="<?php echo $skill; ?>" <?php echo ($form_values['skill_level_req'] === $skill) ? 'selected' : ''; ?>>
                                                <?php echo $skill; ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-12 col-sm-6">
                                    <label for="play_date" class="form-label fw-semibold small">Session Date <span class="text-danger">*</span></label>
                                    <input type="date" id="play_date" name="play_date" min="<?php echo $today; ?>" class="form-control form-control-custom" value="<?php echo htmlspecialchars($form_values['play_date']); ?>" required>
                                </div>
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-6">
                                    <label for="start_time" class="form-label fw-semibold small">Start Time <span class="text-danger">*</span></label>
                                    <input type="time" id="start_time" name="start_time" class="form-control form-control-custom" value="<?php echo htmlspecialchars($form_values['start_time']); ?>" required>
                                </div>
                                <div class="col-6">
                                    <label for="end_time" class="form-label fw-semibold small">End Time <span class="text-danger">*</span></label>
                                    <input type="time" id="end_time" name="end_time" class="form-control form-control-custom" value="<?php echo htmlspecialchars($form_values['end_time']); ?>" required>
                                </div>
                            </div>

                            <div class="row g-3 mb-4">
                                <div class="col-6">
                                    <label for="fee" class="form-label fw-semibold small">Entry Fee (&#8369; / Player) <span class="text-danger">*</span></label>
                                    <input type="number" id="fee" name="fee" step="0.01" min="0" class="form-control form-control-custom" value="<?php echo htmlspecialchars($form_values['fee']); ?>" required>
                                </div>
                                <div class="col-6">
                                    <label for="max_slots" class="form-label fw-semibold small">Max Player Slots <span class="text-danger">*</span></label>
                                    <input type="number" id="max_slots" name="max_slots" min="2" max="50" class="form-control form-control-custom" value="<?php echo htmlspecialchars((string)$form_values['max_slots']); ?>" required>
                                </div>
                            </div>

                            <button type="submit" class="btn btn-primary w-100 py-2">
                                + Publish Open Play Session
                            </button>
                        </form>
                    <?php else: ?>
                        <div class="text-center py-4 px-3 rounded-4 bg-light">
                            <img src="../assets/Court Icon.png" alt="No Active Courts" class="mb-3" style="width: 52px; height: 52px; object-fit: contain;">
                            <h3 class="h6 fw-bold mb-1">No Active Courts Available</h3>
                            <p class="small text-stone mb-3">Register and activate at least one court before scheduling Open Play sessions.</p>
                            <a href="manage_courts.php" class="btn btn-primary btn-sm px-4">Go to Venue &amp; Courts</a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Right Column: Upcoming Rosters & Recent Past Sessions -->
            <div class="col-12 col-lg-7">

                <!-- Upcoming & Live Sessions Card -->
                <div class="card card-custom p-4 mb-4">
                    <div class="d-flex align-items-center justify-content-between pb-3 mb-4 border-bottom">
                        <div>
                            <h2 class="h5 fw-bold mb-0">Upcoming &amp; Live Sessions</h2>
                            <p class="small text-stone mb-0">Inspect player rosters or cancel scheduled drop-ins</p>
                        </div>
                        <span class="badge rounded-pill badge-soft-orange px-3 py-2 fw-semibold">
                            <?php echo $upcoming_count; ?> Scheduled
                        </span>
                    </div>

                    <?php if ($upcoming_count > 0): ?>
                        <div class="d-flex flex-column gap-3">
                            <?php foreach ($upcoming_plays as $play): ?>
                                <?php
                                $pid            = (int)$play['play_id'];
                                $booked         = (int)$play['booked_slots'];
                                $max            = (int)$play['max_slots'];
                                $is_full        = ($booked >= $max);
                                $play_date_str  = $play['play_date']->format('M d, Y');
                                $start_str      = $play['start_time']->format('g:i A');
                                $end_str        = $play['end_time']->format('g:i A');
                                $fee_str        = number_format((float)$play['fee'], 2);
                                $session_roster = $rosters_by_play[$pid] ?? [];
                                ?>
                                <div class="roster-item-card">
                                    <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
                                        <div class="d-flex align-items-start gap-3">
                                            <img src="../assets/Open Play Session Icon.png" alt="Open Play" class="open-play-icon flex-shrink-0 mt-1">
                                            <div>
                                                <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                                    <h3 class="h6 fw-bold mb-0"><?php echo htmlspecialchars($play['title']); ?></h3>
                                                    <span class="badge rounded-pill <?php echo $is_full ? 'bg-danger' : 'badge-soft-orange'; ?>">
                                                        <?php echo $booked . " / " . $max . ($is_full ? " (Full)" : " Slots"); ?>
                                                    </span>
                                                    <span class="badge rounded-pill bg-white text-dark border">
                                                        <?php echo htmlspecialchars($play['skill_level_req']); ?>
                                                    </span>
                                                </div>
                                                <p class="small text-muted mb-1">
                                                    <strong><?php echo htmlspecialchars($play['venue_name']); ?></strong> &bull; <?php echo htmlspecialchars($play['court_name']); ?>
                                                </p>
                                                <p class="small text-stone mb-0">
                                                    <?php echo htmlspecialchars($play_date_str); ?> &bull; <?php echo htmlspecialchars($start_str . " - " . $end_str); ?> &bull; &#8369;<?php echo $fee_str; ?> / player
                                                </p>
                                            </div>
                                        </div>

                                        <div class="d-flex align-items-center gap-2 flex-shrink-0">
                                            <button type="button" class="btn btn-sm rounded-pill px-3 fw-semibold bg-white border" data-bs-toggle="modal" data-bs-target="#rosterModal<?php echo $pid; ?>">
                                                Roster (<?php echo $booked; ?>)
                                            </button>

                                            <form method="POST" action="manage_open_plays.php" class="d-inline" onsubmit="return confirm('Cancel this Open Play session? Enrolled players will be removed from the roster and their bookings marked Cancelled.');">
                                                <input type="hidden" name="action" value="cancel_play">
                                                <input type="hidden" name="play_id" value="<?php echo $pid; ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger rounded-pill px-3 fw-semibold">
                                                    Cancel
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                </div>

                                <!-- Participant Roster Modal -->
                                <div class="modal fade" id="rosterModal<?php echo $pid; ?>" tabindex="-1" aria-labelledby="rosterModalLabel<?php echo $pid; ?>" aria-hidden="true">
                                    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                                        <div class="modal-content border-0 rounded-4 shadow">
                                            <div class="modal-header border-bottom px-4 py-3">
                                                <div>
                                                    <h5 class="modal-title fw-bold" id="rosterModalLabel<?php echo $pid; ?>">
                                                        <?php echo htmlspecialchars($play['title']); ?>
                                                    </h5>
                                                    <p class="small text-stone mb-0">
                                                        <?php echo htmlspecialchars($play['court_name'] . " • " . $play_date_str . " (" . $start_str . " - " . $end_str . ")"); ?>
                                                    </p>
                                                </div>
                                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                            </div>

                                            <div class="modal-body p-4">
                                                <?php if (count($session_roster) > 0): ?>
                                                    <div class="d-flex flex-column gap-2">
                                                        <?php foreach ($session_roster as $idx => $entry): ?>
                                                            <?php
                                                            $is_guest    = !empty($entry['guest_name']);
                                                            $player_name = trim($entry['first_name'] . ' ' . $entry['last_name']);
                                                            $entry_name  = $is_guest ? $entry['guest_name'] : $player_name;
                                                            $entry_av    = (!$is_guest && !empty($entry['avatar_url'])) ? $entry['avatar_url'] : 'default_avatar.png';
                                                            ?>
                                                            <div class="d-flex align-items-center justify-content-between p-2 px-3 rounded-3 bg-light">
                                                                <div class="d-flex align-items-center gap-3">
                                                                    <span class="small fw-bold text-stone">#<?php echo $idx + 1; ?></span>
                                                                    <img src="../avatars/<?php echo htmlspecialchars($entry_av); ?>" onerror="this.src='../avatars/default_avatar.png';" alt="Player" class="nav-avatar">
                                                                    <div>
                                                                        <div class="fw-semibold small"><?php echo htmlspecialchars($entry_name); ?></div>
                                                                        <div class="text-stone" style="font-size: 0.78rem;">
                                                                            <?php echo $is_guest
                                                                                ? 'Guest of ' . htmlspecialchars($player_name)
                                                                                : htmlspecialchars($entry['skill_level'] ?? 'Player'); ?>
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                                <span class="badge rounded-pill <?php echo $is_guest ? 'bg-secondary' : 'badge-soft-orange'; ?>">
                                                                    <?php echo $is_guest ? 'Guest' : 'Member'; ?>
                                                                </span>
                                                            </div>
                                                        <?php endforeach; ?>
                                                    </div>
                                                <?php else: ?>
                                                    <div class="text-center py-4">
                                                        <p class="text-stone mb-0">No players have joined this session yet.</p>
                                                    </div>
                                                <?php endif; ?>
                                            </div>

                                            <div class="modal-footer border-top px-4 py-3">
                                                <span class="small text-stone me-auto">Capacity: <?php echo $booked . " / " . $max; ?> slots filled</span>
                                                <button type="button" class="btn btn-sm btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Close</button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-5 px-3 rounded-4 bg-light">
                            <img src="../assets/Open Play Session Icon.png" alt="No Upcoming Sessions" class="mb-3" style="width: 54px; height: 54px; object-fit: contain; opacity: 0.85;">
                            <h3 class="h6 fw-bold mb-1">No Upcoming Open Play Sessions</h3>
                            <p class="small text-stone mb-0">Use the form on the left to publish a public drop-in session.</p>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Recent Past Sessions Card -->
                <div class="card card-custom p-4">
                    <div class="d-flex align-items-center justify-content-between pb-3 mb-3 border-bottom">
                        <div>
                            <h2 class="h5 fw-bold mb-0">Recent Past Sessions</h2>
                            <p class="small text-stone mb-0">Last 10 completed drop-in rosters</p>
                        </div>
                    </div>

                    <?php if (count($past_plays) > 0): ?>
                        <div class="d-flex flex-column gap-2">
                            <?php foreach ($past_plays as $past): ?>
                                <?php
                                $past_date = $past['play_date']->format('M d, Y');
                                $past_time = $past['start_time']->format('g:i A') . ' - ' . $past['end_time']->format('g:i A');
                                ?>
                                <div class="roster-item-card" style="opacity: 0.88;">
                                    <div class="d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-2">
                                        <div>
                                            <h3 class="h6 fw-bold mb-1"><?php echo htmlspecialchars($past['title']); ?></h3>
                                            <p class="small text-stone mb-0">
                                                <?php echo htmlspecialchars($past['venue_name'] . " • " . $past['court_name'] . " • " . $past_date . " (" . $past_time . ")"); ?>
                                            </p>
                                        </div>
                                        <span class="badge rounded-pill bg-white text-dark border align-self-start align-self-sm-center">
                                            <?php echo (int)$past['attended_slots'] . " / " . (int)$past['max_slots']; ?> Attended
                                        </span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="small text-stone text-center py-3 mb-0">No completed Open Play sessions yet.</p>
                    <?php endif; ?>
                </div>

            </div>
        </section>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
</body>
</html>