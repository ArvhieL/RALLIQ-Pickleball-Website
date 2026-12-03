<?php
session_start();

// 1. Enforce Role-Based Access Control (RBAC) - Restrict to Managers only
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'Manager') {
    header("Location: ../login.php");
    exit();
}

date_default_timezone_set('Asia/Manila');
$today = date("Y-m-d");
$now_time = date("H:i:s");
$now_datetime = date("Y-m-d H:i:s");

if (file_exists(__DIR__ . '/../includes/db.php')) {
    require_once __DIR__ . '/../includes/db.php';
} else {
    $serverName = "LAPTOP-QIJJ9RAT\\SQLEXPRESS";
    $connectionOptions = [
        "Database" => "FinalProject",
        "Uid" => "",
        "PWD" => ""
    ];
    $conn = sqlsrv_connect($serverName, $connectionOptions);
    if ($conn === false) {
        die(print_r(sqlsrv_errors(), true));
    }
}

$user_id = (int)$_SESSION['user_id'];

// 2. Fetch Manager Profile Details (Avatar & City)
$sql_profile = "SELECT avatar_url, city FROM users WHERE user_id = ?";
$stmt_profile = sqlsrv_query($conn, $sql_profile, [$user_id]);
$avatar = "";
$manager_city = "Facility HQ";

if ($stmt_profile && sqlsrv_has_rows($stmt_profile)) {
    $profile_row = sqlsrv_fetch_array($stmt_profile, SQLSRV_FETCH_ASSOC);
    $avatar = $profile_row['avatar_url'];
    if (!empty($profile_row['city'])) {
        $manager_city = $profile_row['city'];
    }
}
if ($stmt_profile) {
    sqlsrv_free_stmt($stmt_profile);
}
$display_avatar = !empty($avatar) ? $avatar : "default_avatar.png";

// Alert messaging (supports Post/Redirect/Get status flags and inline validation errors)
$success_msg = "";
$error_msg = "";

if (isset($_GET['status'])) {
    if ($_GET['status'] === 'created') {
        $success_msg = "Open Play session published! Players can now view and join the roster.";
    } elseif ($_GET['status'] === 'cancelled') {
        $success_msg = "Open Play session cancelled and removed. Any linked player bookings were updated to Cancelled.";
    }
}

// Preserve form inputs if validation fails
$form_values = [
    'court_id' => '',
    'title' => '',
    'skill_level_req' => 'All Levels',
    'play_date' => $today,
    'start_time' => '08:00',
    'end_time' => '10:00',
    'fee' => '150.00',
    'max_slots' => '8'
];

// 3. Handle POST Actions (Create Open Play / Cancel Open Play)
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['action'])) {

    // ACTION A: Create a New Open Play Session
    if ($_POST['action'] === 'create_open_play') {
        $court_id = isset($_POST['court_id']) ? (int)$_POST['court_id'] : 0;
        $title = trim($_POST['title'] ?? '');
        $skill_level_req = trim($_POST['skill_level_req'] ?? 'All Levels');
        $play_date = trim($_POST['play_date'] ?? '');
        $start_time_raw = trim($_POST['start_time'] ?? '');
        $end_time_raw = trim($_POST['end_time'] ?? '');
        $fee = isset($_POST['fee']) ? (float)$_POST['fee'] : -1;
        $max_slots = isset($_POST['max_slots']) ? (int)$_POST['max_slots'] : 0;

        $form_values = [
            'court_id' => $court_id,
            'title' => $title,
            'skill_level_req' => $skill_level_req,
            'play_date' => $play_date,
            'start_time' => $start_time_raw,
            'end_time' => $end_time_raw,
            'fee' => $_POST['fee'] ?? '150.00',
            'max_slots' => $max_slots
        ];

        $allowed_skills = ['All Levels', 'Beginner', 'Intermediate', 'Advanced'];
        $start_time_sql = strlen($start_time_raw) === 5 ? $start_time_raw . ":00" : $start_time_raw;
        $end_time_sql = strlen($end_time_raw) === 5 ? $end_time_raw . ":00" : $end_time_raw;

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
            $sql_verify_court = "
                SELECT c.court_id
                FROM courts AS c
                INNER JOIN venues AS v ON c.venue_id = v.venue_id
                WHERE c.court_id = ?
                  AND v.manager_id = ?
                  AND c.is_active = 1
            ";
            $stmt_verify = sqlsrv_query($conn, $sql_verify_court, [$court_id, $user_id]);
            $is_valid_court = ($stmt_verify && sqlsrv_has_rows($stmt_verify));
            if ($stmt_verify) {
                sqlsrv_free_stmt($stmt_verify);
            }

            if (!$is_valid_court) {
                $error_msg = "Selected court is invalid, inactive, or does not belong to your venues.";
            } else {
                // Check for overlapping Open Play sessions on the same court & date
                $sql_conflict_op = "
                    SELECT TOP 1 play_id, title
                    FROM open_plays
                    WHERE court_id = ?
                      AND play_date = ?
                      AND start_time < ?
                      AND end_time > ?
                ";
                $stmt_conflict_op = sqlsrv_query($conn, $sql_conflict_op, [$court_id, $play_date, $end_time_sql, $start_time_sql]);
                $conflict_op_row = null;
                if ($stmt_conflict_op && sqlsrv_has_rows($stmt_conflict_op)) {
                    $conflict_op_row = sqlsrv_fetch_array($stmt_conflict_op, SQLSRV_FETCH_ASSOC);
                }
                if ($stmt_conflict_op) {
                    sqlsrv_free_stmt($stmt_conflict_op);
                }

                // Check for overlapping Private Rentals or Manager-Blocked Maintenance Hours
                $sql_conflict_booking = "
                    SELECT TOP 1 booking_id, status, total_amount
                    FROM bookings
                    WHERE court_id = ?
                      AND booking_date = ?
                      AND start_time < ?
                      AND end_time > ?
                      AND (
                          (booking_type = 'Private_Rental' AND status = 'Confirmed')
                          OR (status = 'Cancelled' AND total_amount = 0.00)
                      )
                ";
                $stmt_conflict_bk = sqlsrv_query($conn, $sql_conflict_booking, [$court_id, $play_date, $end_time_sql, $start_time_sql]);
                $conflict_bk_row = null;
                if ($stmt_conflict_bk && sqlsrv_has_rows($stmt_conflict_bk)) {
                    $conflict_bk_row = sqlsrv_fetch_array($stmt_conflict_bk, SQLSRV_FETCH_ASSOC);
                }
                if ($stmt_conflict_bk) {
                    sqlsrv_free_stmt($stmt_conflict_bk);
                }

                if ($conflict_op_row !== null) {
                    $error_msg = "Schedule conflict: \"" . $conflict_op_row['title'] . "\" is already scheduled on this court during that time window.";
                } elseif ($conflict_bk_row !== null) {
                    if ($conflict_bk_row['status'] === 'Cancelled' && (float)$conflict_bk_row['total_amount'] == 0.0) {
                        $error_msg = "Schedule conflict: This court has blocked unavailable/maintenance hours during that time window.";
                    } else {
                        $error_msg = "Schedule conflict: A confirmed private court rental already occupies that time slot.";
                    }
                } else {
                    // Insert new Open Play session
                    $sql_insert_op = "
                        INSERT INTO open_plays (court_id, title, skill_level_req, play_date, start_time, end_time, fee, max_slots, created_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ";
                    $insert_params = [
                        $court_id,
                        $title,
                        $skill_level_req,
                        $play_date,
                        $start_time_sql,
                        $end_time_sql,
                        $fee,
                        $max_slots,
                        $now_datetime
                    ];
                    $stmt_insert = sqlsrv_query($conn, $sql_insert_op, $insert_params);

                    if ($stmt_insert !== false) {
                        sqlsrv_free_stmt($stmt_insert);
                        header("Location: manage_open_plays.php?status=created");
                        exit();
                    } else {
                        $error_msg = "Database error while creating the Open Play session. Please try again.";
                    }
                }
            }
        }
    }

    // ACTION B: Cancel & Remove an Upcoming Open Play Session
    if ($_POST['action'] === 'cancel_play' && isset($_POST['play_id'])) {
        $play_id = (int)$_POST['play_id'];

        // Verify ownership and ensure the session hasn't already ended
        $sql_check_owner = "
            SELECT o.play_id
            FROM open_plays AS o
            INNER JOIN courts AS c ON o.court_id = c.court_id
            INNER JOIN venues AS v ON c.venue_id = v.venue_id
            WHERE o.play_id = ?
              AND v.manager_id = ?
              AND (o.play_date > ? OR (o.play_date = ? AND o.end_time > ?))
        ";
        $stmt_owner = sqlsrv_query($conn, $sql_check_owner, [$play_id, $user_id, $today, $today, $now_time]);
        $owns_play = ($stmt_owner && sqlsrv_has_rows($stmt_owner));
        if ($stmt_owner) {
            sqlsrv_free_stmt($stmt_owner);
        }

        if (!$owns_play) {
            $error_msg = "Unable to cancel session. It may have already ended or does not belong to your facility.";
        } else {
            if (sqlsrv_begin_transaction($conn) === false) {
                die(print_r(sqlsrv_errors(), true));
            }

            // 1. Remove active roster slots
            $stmt_del_roster = sqlsrv_query($conn, "DELETE FROM open_play_roster WHERE play_id = ?", [$play_id]);

            // 2. Mark linked Open Play bookings as Cancelled and detach play_id FK so receipt history stays intact
            $sql_cancel_bookings = "
                UPDATE bookings
                SET status = 'Cancelled', play_id = NULL
                WHERE play_id = ?
                  AND booking_type = 'Open_Play'
            ";
            $stmt_upd_bookings = sqlsrv_query($conn, $sql_cancel_bookings, [$play_id]);

            // 3. Delete the Open Play session
            $stmt_del_play = sqlsrv_query($conn, "DELETE FROM open_plays WHERE play_id = ?", [$play_id]);

            if ($stmt_del_roster !== false && $stmt_upd_bookings !== false && $stmt_del_play !== false) {
                sqlsrv_free_stmt($stmt_del_roster);
                sqlsrv_free_stmt($stmt_upd_bookings);
                sqlsrv_free_stmt($stmt_del_play);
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

// 4. Fetch Active Courts Owned by the Logged-In Manager (for Create Session Dropdown)
$sql_courts = "
    SELECT c.court_id, c.court_name, c.court_type, c.surface_type, v.venue_name
    FROM courts AS c
    INNER JOIN venues AS v ON c.venue_id = v.venue_id
    WHERE v.manager_id = ?
      AND c.is_active = 1
    ORDER BY v.venue_name ASC, c.court_name ASC
";
$result_courts = sqlsrv_query($conn, $sql_courts, [$user_id]);
$manager_courts = [];
if ($result_courts && sqlsrv_has_rows($result_courts)) {
    while ($row = sqlsrv_fetch_array($result_courts, SQLSRV_FETCH_ASSOC)) {
        $manager_courts[] = $row;
    }
}
if ($result_courts) {
    sqlsrv_free_stmt($result_courts);
}
$active_courts_count = count($manager_courts);

// 5. Fetch Upcoming & Live Open Play Sessions with Confirmed Roster Counts
$sql_upcoming = "
    SELECT o.play_id, o.title, o.skill_level_req, o.play_date, o.start_time, o.end_time, o.fee, o.max_slots,
           c.court_name, v.venue_name,
           (
               SELECT COUNT(*)
               FROM open_play_roster AS r
               INNER JOIN bookings AS rb ON r.booking_id = rb.booking_id
               WHERE r.play_id = o.play_id
                 AND rb.status = 'Confirmed'
           ) AS booked_slots
    FROM open_plays AS o
    INNER JOIN courts AS c ON o.court_id = c.court_id
    INNER JOIN venues AS v ON c.venue_id = v.venue_id
    WHERE v.manager_id = ?
      AND (o.play_date > ? OR (o.play_date = ? AND o.end_time > ?))
    ORDER BY o.play_date ASC, o.start_time ASC
";
$result_upcoming = sqlsrv_query($conn, $sql_upcoming, [$user_id, $today, $today, $now_time]);
$upcoming_plays = [];
$total_booked_players = 0;
if ($result_upcoming && sqlsrv_has_rows($result_upcoming)) {
    while ($row = sqlsrv_fetch_array($result_upcoming, SQLSRV_FETCH_ASSOC)) {
        $upcoming_plays[] = $row;
        $total_booked_players += (int)$row['booked_slots'];
    }
}
if ($result_upcoming) {
    sqlsrv_free_stmt($result_upcoming);
}
$upcoming_count = count($upcoming_plays);

// 6. Fetch Enrolled Participants (Primary Players + Guests) for Upcoming Sessions
$sql_rosters = "
    SELECT r.play_id, r.roster_id, r.guest_name, r.registered_at,
           u.first_name, u.last_name, u.skill_level, u.avatar_url
    FROM open_play_roster AS r
    INNER JOIN bookings AS rb ON r.booking_id = rb.booking_id
    INNER JOIN users AS u ON r.user_id = u.user_id
    INNER JOIN open_plays AS o ON r.play_id = o.play_id
    INNER JOIN courts AS c ON o.court_id = c.court_id
    INNER JOIN venues AS v ON c.venue_id = v.venue_id
    WHERE v.manager_id = ?
      AND rb.status = 'Confirmed'
      AND (o.play_date > ? OR (o.play_date = ? AND o.end_time > ?))
    ORDER BY r.registered_at ASC
";
$result_rosters = sqlsrv_query($conn, $sql_rosters, [$user_id, $today, $today, $now_time]);
$rosters_by_play = [];
if ($result_rosters && sqlsrv_has_rows($result_rosters)) {
    while ($r_row = sqlsrv_fetch_array($result_rosters, SQLSRV_FETCH_ASSOC)) {
        $pid = (int)$r_row['play_id'];
        if (!isset($rosters_by_play[$pid])) {
            $rosters_by_play[$pid] = [];
        }
        $rosters_by_play[$pid][] = $r_row;
    }
}
if ($result_rosters) {
    sqlsrv_free_stmt($result_rosters);
}

// 7. Fetch Recent Past Open Play Sessions (Last 10)
$sql_past = "
    SELECT TOP 10 o.play_id, o.title, o.skill_level_req, o.play_date, o.start_time, o.end_time, o.fee, o.max_slots,
           c.court_name, v.venue_name,
           (
               SELECT COUNT(*)
               FROM open_play_roster AS r
               INNER JOIN bookings AS rb ON r.booking_id = rb.booking_id
               WHERE r.play_id = o.play_id
                 AND rb.status IN ('Confirmed', 'Completed')
           ) AS attended_slots
    FROM open_plays AS o
    INNER JOIN courts AS c ON o.court_id = c.court_id
    INNER JOIN venues AS v ON c.venue_id = v.venue_id
    WHERE v.manager_id = ?
      AND (o.play_date < ? OR (o.play_date = ? AND o.end_time <= ?))
    ORDER BY o.play_date DESC, o.start_time DESC
";
$result_past = sqlsrv_query($conn, $sql_past, [$user_id, $today, $today, $now_time]);
$past_plays = [];
if ($result_past && sqlsrv_has_rows($result_past)) {
    while ($row = sqlsrv_fetch_array($result_past, SQLSRV_FETCH_ASSOC)) {
        $past_plays[] = $row;
    }
}
if ($result_past) {
    sqlsrv_free_stmt($result_past);
}
$past_count = count($past_plays);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Open Plays - RALLIQ</title>
    <!-- Bootstrap 5.2.3 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <!-- RALLIQ Orange & Slate Theme -->
    <link rel="stylesheet" href="../ralliq-theme.css?v=4">
</head>
<body>

    <!-- Sticky Top Navigation Bar (Matched to manage_rentals.php) -->
    <nav class="navbar navbar-expand-lg navbar-ralliq bg-white border-bottom sticky-top py-3">
        <div class="container">
            <a class="navbar-brand d-flex align-items-center gap-2" href="manager_dashboard.php">
                <img src="../assets/RalliQ Main Logo.png" alt="RALLIQ Logo" height="30">
                <span class="badge rounded-pill badge-slate px-2 py-1" style="font-size: 0.7rem; letter-spacing: 0.5px;">ADMIN</span>
            </a>

            <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#managerNavbar" aria-controls="managerNavbar" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>

            <div class="collapse navbar-collapse" id="managerNavbar">
                <!-- Left-aligned Navigation Options -->
                <ul class="navbar-nav me-auto mb-2 mb-lg-0 ms-lg-4 gap-lg-2">
                    <li class="nav-item">
                        <a class="nav-link text-stone fw-medium" href="manager_dashboard.php">Dashboard</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link text-stone fw-medium" href="manage_courts.php">Court Management</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link text-stone fw-medium" href="facility_scheduling.php">Facility Scheduling</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link text-stone fw-medium" href="manage_rentals.php">Private Rentals</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link active fw-semibold" aria-current="page" href="manage_open_plays.php">Open Plays</a>
                    </li>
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

    <!-- Clean White Page Header Strip (Matched to manage_rentals.php) -->
    <header class="page-header-strip bg-white border-bottom py-4 mb-4">
        <div class="container">
            <div class="d-flex flex-column flex-md-row align-items-start align-items-md-center justify-content-between gap-3">
                <div>
                    <h1 class="h2 fw-bold mb-1">Open Play Operations</h1>
                    <p class="text-stone mb-0">
                        Publish public drop-in rosters, inspect enrolled players, and manage court sessions &bull; <?php echo htmlspecialchars($manager_city); ?>
                    </p>
                </div>

                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="badge rounded-pill badge-soft-orange px-3 py-2 fw-semibold">
                        <?php echo $upcoming_count; ?> Active Session<?php echo $upcoming_count === 1 ? '' : 's'; ?>
                    </span>
                    <span class="badge rounded-pill px-3 py-2 fw-semibold" style="background-color: #DCFCE7; color: #166534;">
                        <?php echo $total_booked_players; ?> Booked Player<?php echo $total_booked_players === 1 ? '' : 's'; ?>
                    </span>
                    <a href="facility_scheduling.php" class="btn btn-outline-primary rounded-pill px-3 fw-semibold">
                        Block Hours
                    </a>
                </div>
            </div>
        </div>
    </header>

    <!-- Main Container -->
    <main class="container pb-5">

        <!-- Feedback Alerts -->
        <?php if (!empty($success_msg)): ?>
            <div class="alert alert-success border-0 rounded-4 shadow-sm d-flex align-items-center justify-content-between mb-4" role="alert">
                <span class="fw-medium"><?php echo htmlspecialchars($success_msg); ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <?php if (!empty($error_msg)): ?>
            <div class="alert alert-danger border-0 rounded-4 shadow-sm d-flex align-items-center justify-content-between mb-4" role="alert">
                <span class="fw-medium"><?php echo htmlspecialchars($error_msg); ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Two-Column Operations Workspace -->
        <div class="row g-4 align-items-start">

            <!-- Left Column: Host New Open Play Form -->
            <div class="col-12 col-lg-5">
                <section class="card card-custom p-4">
                    <div class="d-flex align-items-center gap-3 pb-3 mb-3 border-bottom">
                        <div class="icon-badge-soft">
                            <img src="../assets/Open Play Session Icon.png" alt="Host Open Play" style="width: 28px; height: 28px; object-fit: contain;">
                        </div>
                        <div>
                            <h2 class="h5 fw-bold mb-0">Host New Open Play</h2>
                            <p class="small text-stone mb-0">Publish a public drop-in roster on an active court</p>
                        </div>
                    </div>

                    <?php if ($active_courts_count > 0): ?>
                        <form action="manage_open_plays.php" method="POST">
                            <input type="hidden" name="action" value="create_open_play">

                            <div class="mb-3">
                                <label for="court_id" class="form-label small fw-semibold">
                                    Select Court <span class="text-danger">*</span>
                                </label>
                                <select class="form-select form-control-custom" id="court_id" name="court_id" required>
                                    <option value="">-- Choose an active court --</option>
                                    <?php foreach ($manager_courts as $court): ?>
                                        <option value="<?php echo (int)$court['court_id']; ?>" <?php echo ((int)$form_values['court_id'] === (int)$court['court_id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($court['venue_name'] . " — " . $court['court_name'] . " (" . $court['court_type'] . ")"); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="mb-3">
                                <label for="title" class="form-label small fw-semibold">
                                    Session Title <span class="text-danger">*</span>
                                </label>
                                <input type="text" class="form-control form-control-custom" id="title" name="title" maxlength="50"
                                       placeholder="e.g., Friday Night Social Dinks"
                                       value="<?php echo htmlspecialchars($form_values['title']); ?>" required>
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-12 col-sm-6">
                                    <label for="skill_level_req" class="form-label small fw-semibold">Skill Bracket</label>
                                    <select class="form-select form-control-custom" id="skill_level_req" name="skill_level_req">
                                        <?php foreach (['All Levels', 'Beginner', 'Intermediate', 'Advanced'] as $skill): ?>
                                            <option value="<?php echo $skill; ?>" <?php echo ($form_values['skill_level_req'] === $skill) ? 'selected' : ''; ?>>
                                                <?php echo $skill; ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-12 col-sm-6">
                                    <label for="play_date" class="form-label small fw-semibold">
                                        Session Date <span class="text-danger">*</span>
                                    </label>
                                    <input type="date" class="form-control form-control-custom" id="play_date" name="play_date"
                                           min="<?php echo $today; ?>"
                                           value="<?php echo htmlspecialchars($form_values['play_date']); ?>" required>
                                </div>
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-6">
                                    <label for="start_time" class="form-label small fw-semibold">
                                        Start Time <span class="text-danger">*</span>
                                    </label>
                                    <input type="time" class="form-control form-control-custom" id="start_time" name="start_time"
                                           value="<?php echo htmlspecialchars($form_values['start_time']); ?>" required>
                                </div>
                                <div class="col-6">
                                    <label for="end_time" class="form-label small fw-semibold">
                                        End Time <span class="text-danger">*</span>
                                    </label>
                                    <input type="time" class="form-control form-control-custom" id="end_time" name="end_time"
                                           value="<?php echo htmlspecialchars($form_values['end_time']); ?>" required>
                                </div>
                            </div>

                            <div class="row g-3 mb-4">
                                <div class="col-6">
                                    <label for="fee" class="form-label small fw-semibold">
                                        Entry Fee (&#8369;) <span class="text-danger">*</span>
                                    </label>
                                    <input type="number" step="0.01" min="0" class="form-control form-control-custom" id="fee" name="fee"
                                           value="<?php echo htmlspecialchars((string)$form_values['fee']); ?>" required>
                                </div>
                                <div class="col-6">
                                    <label for="max_slots" class="form-label small fw-semibold">
                                        Max Slots <span class="text-danger">*</span>
                                    </label>
                                    <input type="number" min="2" max="50" class="form-control form-control-custom" id="max_slots" name="max_slots"
                                           value="<?php echo htmlspecialchars((string)$form_values['max_slots']); ?>" required>
                                </div>
                            </div>

                            <button type="submit" class="btn btn-primary w-100 py-2 rounded-pill fw-semibold">
                                Publish Open Play
                            </button>
                        </form>
                    <?php else: ?>
                        <div class="text-center py-4 px-3 rounded-4 bg-light">
                            <p class="small text-stone mb-3">You need at least one active court before hosting an Open Play session.</p>
                            <a href="manage_courts.php" class="btn btn-primary btn-sm rounded-pill px-4">Register a Court</a>
                        </div>
                    <?php endif; ?>
                </section>
            </div>

            <!-- Right Column: Upcoming & Past Open Play Sessions -->
            <div class="col-12 col-lg-7">

                <!-- Upcoming & Live Sessions Card -->
                <section class="card card-custom p-4 mb-4">
                    <div class="d-flex align-items-center justify-content-between gap-2 pb-3 mb-3 border-bottom">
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
                                    $pid = (int)$play['play_id'];
                                    $booked = (int)$play['booked_slots'];
                                    $max = (int)$play['max_slots'];
                                    $is_full = ($booked >= $max);
                                    $play_date_str = $play['play_date']->format('M d, Y');
                                    $start_str = $play['start_time']->format('g:i A');
                                    $end_str = $play['end_time']->format('g:i A');
                                    $fee_str = number_format((float)$play['fee'], 2);
                                ?>
                                <div class="roster-item-card d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
                                    <div class="d-flex align-items-center gap-3">
                                        <div class="icon-badge-soft flex-shrink-0">
                                            <img src="../assets/Open Play Session Icon.png" alt="Session Icon" style="width: 26px; height: 26px; object-fit: contain;">
                                        </div>
                                        <div>
                                            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                                <h3 class="h6 fw-bold mb-0"><?php echo htmlspecialchars($play['title']); ?></h3>
                                                <span class="badge rounded-pill <?php echo $is_full ? 'bg-danger text-white' : 'badge-soft-orange'; ?> px-2 py-1" style="font-size: 0.72rem;">
                                                    <?php echo $booked . " / " . $max; ?> Slots
                                                </span>
                                                <span class="badge rounded-pill bg-white text-dark border px-2 py-1" style="font-size: 0.72rem;">
                                                    <?php echo htmlspecialchars($play['skill_level_req']); ?>
                                                </span>
                                            </div>
                                            <p class="small mb-1">
                                                <strong><?php echo htmlspecialchars($play['venue_name']); ?></strong> &bull; <?php echo htmlspecialchars($play['court_name']); ?>
                                            </p>
                                            <p class="small text-stone mb-0">
                                                <?php echo htmlspecialchars($play_date_str); ?> &bull; <?php echo htmlspecialchars($start_str . " - " . $end_str); ?> &bull; &#8369;<?php echo $fee_str; ?> / player
                                            </p>
                                        </div>
                                    </div>

                                    <div class="d-flex align-items-center gap-2 flex-shrink-0">
                                        <button type="button"
                                                class="btn btn-sm btn-outline-dark rounded-pill px-3 fw-semibold"
                                                data-bs-toggle="modal"
                                                data-bs-target="#rosterModal<?php echo $pid; ?>">
                                            Roster (<?php echo $booked; ?>)
                                        </button>

                                        <form action="manage_open_plays.php" method="POST" class="m-0"
                                              onsubmit="return confirm('Cancel this Open Play session and mark linked player bookings as Cancelled?');">
                                            <input type="hidden" name="action" value="cancel_play">
                                            <input type="hidden" name="play_id" value="<?php echo $pid; ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger rounded-pill px-3 fw-semibold">
                                                Cancel
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-4 px-3 rounded-4 bg-light">
                            <img src="../assets/Open Play Session Icon.png" alt="No Upcoming Sessions" class="mb-2" style="width: 44px; height: 44px; object-fit: contain; opacity: 0.85;">
                            <h3 class="h6 fw-bold mb-1">No upcoming Open Play sessions</h3>
                            <p class="small text-stone mb-0">Use the form on the left to publish your next drop-in session.</p>
                        </div>
                    <?php endif; ?>
                </section>

                <!-- Recent Past Sessions Card -->
                <section class="card card-custom p-4">
                    <div class="pb-3 mb-3 border-bottom">
                        <h2 class="h5 fw-bold mb-0">Recent Past Sessions</h2>
                        <p class="small text-stone mb-0">Last 10 completed drop-in rosters</p>
                    </div>

                    <?php if ($past_count > 0): ?>
                        <div class="d-flex flex-column gap-2">
                            <?php foreach ($past_plays as $past): ?>
                                <?php
                                    $p_date = $past['play_date']->format('M d, Y');
                                    $p_start = $past['start_time']->format('g:i A');
                                    $p_end = $past['end_time']->format('g:i A');
                                    $attended = (int)$past['attended_slots'];
                                    $p_max = (int)$past['max_slots'];
                                ?>
                                <div class="p-3 rounded-4 border bg-white d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-2">
                                    <div>
                                        <h3 class="h6 fw-bold mb-1"><?php echo htmlspecialchars($past['title']); ?></h3>
                                        <p class="small text-stone mb-0">
                                            <?php echo htmlspecialchars($past['venue_name'] . " • " . $past['court_name']); ?> &bull; <?php echo htmlspecialchars($p_date . " (" . $p_start . " - " . $p_end . ")"); ?>
                                        </p>
                                    </div>
                                    <span class="badge rounded-pill bg-light text-dark border px-3 py-2 fw-semibold">
                                        <?php echo $attended . " / " . $p_max; ?> Attended
                                    </span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="small text-stone text-center py-3 mb-0">No completed Open Play sessions yet.</p>
                    <?php endif; ?>
                </section>
            </div>
        </div>

        <!-- Participant Roster Modals (Placed outside cards to avoid transform/overflow clipping) -->
        <?php foreach ($upcoming_plays as $play): ?>
            <?php
                $pid = (int)$play['play_id'];
                $roster_entries = $rosters_by_play[$pid] ?? [];
            ?>
            <div class="modal fade" id="rosterModal<?php echo $pid; ?>" tabindex="-1" aria-labelledby="rosterModalLabel<?php echo $pid; ?>" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                    <div class="modal-content border-0 rounded-4 shadow">
                        <div class="modal-header border-bottom px-4 py-3">
                            <div>
                                <h5 class="modal-title fw-bold mb-0" id="rosterModalLabel<?php echo $pid; ?>">
                                    <?php echo htmlspecialchars($play['title']); ?> — Roster
                                </h5>
                                <p class="small text-stone mb-0">
                                    <?php echo count($roster_entries) . " of " . (int)$play['max_slots']; ?> slots filled
                                </p>
                            </div>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body px-4 py-3">
                            <?php if (count($roster_entries) > 0): ?>
                                <div class="d-flex flex-column gap-2">
                                    <?php foreach ($roster_entries as $entry): ?>
                                        <?php
                                            $p_avatar = !empty($entry['avatar_url']) ? $entry['avatar_url'] : 'default_avatar.png';
                                            $is_guest = !empty($entry['guest_name']);
                                            $display_player = $is_guest
                                                ? $entry['guest_name'] . " (Guest of " . $entry['first_name'] . " " . $entry['last_name'] . ")"
                                                : $entry['first_name'] . " " . $entry['last_name'];
                                        ?>
                                        <div class="d-flex align-items-center justify-content-between p-2 rounded-3 bg-light">
                                            <div class="d-flex align-items-center gap-2">
                                                <img src="../avatars/<?php echo htmlspecialchars($p_avatar); ?>"
                                                     onerror="this.src='../avatars/default_avatar.png';"
                                                     alt="Player Avatar"
                                                     style="width: 36px; height: 36px; border-radius: 50%; object-fit: cover;">
                                                <div>
                                                    <div class="small fw-semibold"><?php echo htmlspecialchars($display_player); ?></div>
                                                    <div class="text-stone" style="font-size: 0.75rem;">
                                                        Skill: <?php echo htmlspecialchars($entry['skill_level'] ?? 'Unrated'); ?>
                                                    </div>
                                                </div>
                                            </div>
                                            <?php if ($is_guest): ?>
                                                <span class="badge rounded-pill badge-soft-orange">Guest</span>
                                            <?php else: ?>
                                                <span class="badge rounded-pill badge-slate">Player</span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <p class="small text-stone text-center py-4 mb-0">No players have joined this session yet.</p>
                            <?php endif; ?>
                        </div>
                        <div class="modal-footer border-top px-4 py-2">
                            <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3" data-bs-dismiss="modal">Close</button>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </main>

    <!-- Bootstrap 5.2.3 JS Bundle -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
</body>
</html>