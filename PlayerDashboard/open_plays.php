<?php
session_start();

// Enforce Role-Based Access Control (RBAC)
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'Player') {
    header("Location: ../login.php");
    exit();
}

require_once '../includes/db.php';

$user_id     = (int)$_SESSION['user_id'];
$active_page = 'open_plays';
$today       = date('Y-m-d');
$now_time    = date('H:i:s');

// Fetch player avatar for navbar
$display_avatar = 'default_avatar.png';
$sql_user  = "SELECT avatar_url FROM dbo.users WHERE user_id = ?";
$stmt_user = sqlsrv_query($conn, $sql_user, [$user_id]);
if ($stmt_user && ($row_user = sqlsrv_fetch_array($stmt_user, SQLSRV_FETCH_ASSOC))) {
    if (!empty($row_user['avatar_url'])) {
        $display_avatar = $row_user['avatar_url'];
    }
}
if ($stmt_user) {
    sqlsrv_free_stmt($stmt_user);
}

// Read optional filter parameters
$keyword   = trim($_GET['keyword'] ?? '');
$city      = trim($_GET['city'] ?? '');
$skill     = trim($_GET['skill'] ?? '');
$play_date = trim($_GET['play_date'] ?? '');

// Fetch distinct cities for filter dropdown
$cities = [];
$sql_cities = "
    SELECT DISTINCT v.city
    FROM dbo.open_plays AS o
    INNER JOIN dbo.courts AS c ON o.court_id = c.court_id
    INNER JOIN dbo.venues AS v ON c.venue_id = v.venue_id
    WHERE c.is_active = 1
      AND v.city IS NOT NULL
      AND v.city <> ''
      AND (o.play_date > ? OR (o.play_date = ? AND o.start_time > ?))
    ORDER BY v.city ASC
";
$stmt_cities = sqlsrv_query($conn, $sql_cities, [$today, $today, $now_time]);
if ($stmt_cities) {
    while ($c_row = sqlsrv_fetch_array($stmt_cities, SQLSRV_FETCH_ASSOC)) {
        $cities[] = $c_row['city'];
    }
    sqlsrv_free_stmt($stmt_cities);
}

// Build dynamic Open Plays query with court & venue photos
$sql_plays = "
    SELECT
        o.play_id,
        o.title,
        o.skill_level_req,
        o.play_date,
        o.start_time,
        o.end_time,
        o.fee,
        o.max_slots,
        c.court_id,
        c.court_name,
        c.court_type,
        c.surface_type,
        v.venue_name,
        v.city,
        v.venue_photo,
        (
            SELECT TOP 1 cp.picture_url
            FROM dbo.court_pictures AS cp
            WHERE cp.court_id = c.court_id
            ORDER BY cp.picture_id DESC
        ) AS court_photo,
        (
            SELECT COUNT(r.roster_id)
            FROM dbo.open_play_roster AS r
            WHERE r.play_id = o.play_id
        ) AS booked_slots,
        (
            SELECT COUNT(r2.roster_id)
            FROM dbo.open_play_roster AS r2
            WHERE r2.play_id = o.play_id AND r2.user_id = ?
        ) AS user_joined_count
    FROM dbo.open_plays AS o
    INNER JOIN dbo.courts AS c ON o.court_id = c.court_id
    INNER JOIN dbo.venues AS v ON c.venue_id = v.venue_id
    WHERE c.is_active = 1
      AND (o.play_date > ? OR (o.play_date = ? AND o.start_time > ?))
";

$params = [$user_id, $today, $today, $now_time];

if ($keyword !== '') {
    $sql_plays .= " AND (o.title LIKE ? OR v.venue_name LIKE ? OR c.court_name LIKE ?)";
    $like = '%' . $keyword . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

if ($city !== '') {
    $sql_plays .= " AND v.city = ?";
    $params[] = $city;
}

if ($skill !== '') {
    $sql_plays .= " AND o.skill_level_req = ?";
    $params[] = $skill;
}

if ($play_date !== '') {
    $sql_plays .= " AND o.play_date = ?";
    $params[] = $play_date;
}

$sql_plays .= " ORDER BY o.play_date ASC, o.start_time ASC";

$open_plays = [];
$stmt_plays = sqlsrv_query($conn, $sql_plays, $params);
if ($stmt_plays) {
    while ($row = sqlsrv_fetch_array($stmt_plays, SQLSRV_FETCH_ASSOC)) {
        $open_plays[] = $row;
    }
    sqlsrv_free_stmt($stmt_plays);
}

$total_sessions = count($open_plays);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Open Plays — RALLIQ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../ralliq-theme.css?v=5">
    <style>
        .play-card-media {
            height: 185px;
            background-color: #1E242B;
            position: relative;
            overflow: hidden;
        }
        .play-card-media img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            transition: transform 0.35s ease;
        }
        .play-session-card:hover .play-card-media img {
            transform: scale(1.04);
        }
        .play-media-overlay {
            position: absolute;
            inset: 0;
            background: linear-gradient(
                180deg,
                rgba(30, 36, 43, 0.42) 0%,
                rgba(30, 36, 43, 0.05) 48%,
                rgba(30, 36, 43, 0.84) 100%
            );
        }
    </style>
</head>
<body>

    <?php require_once '../includes/player_nav.php'; ?>

    <main class="container py-4 py-lg-5">
        <!-- Clean Page Header (No Banner) -->
        <section class="card card-custom p-4 mb-4">
            <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
                <div class="d-flex align-items-center gap-3">
                    <div class="icon-badge-soft flex-shrink-0">
                        <img src="../assets/Open Play Session Icon.png" alt="Open Plays" width="28" height="28" style="object-fit: contain;">
                    </div>
                    <div>
                        <span class="badge rounded-pill badge-soft-orange px-3 py-1 mb-1">COMMUNITY DROP-IN SESSIONS</span>
                        <h1 class="h3 fw-bold mb-1">Open Play Directory</h1>
                        <p class="small text-stone mb-0">
                            Browse skill-matched sessions, check court details, and reserve spots for yourself and guests.
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2">
                    <span id="sessionCountBadge" class="badge rounded-pill badge-slate px-3 py-2">
                        <?php echo $total_sessions; ?> Upcoming <?php echo $total_sessions === 1 ? 'Session' : 'Sessions'; ?>
                    </span>
                </div>
            </div>
        </section>

        <!-- Search & Filter Bar -->
        <section class="card card-custom p-4 mb-4">
            <form method="GET" action="open_plays.php" class="row g-3 align-items-end">
                <div class="col-12 col-md-4 col-lg-3">
                    <label for="keyword" class="form-label small fw-semibold text-stone mb-1">Session or Venue</label>
                    <input type="text"
                           class="form-control"
                           id="keyword"
                           name="keyword"
                           value="<?php echo htmlspecialchars($keyword); ?>"
                           placeholder="e.g. Sunrise, Smash, Court 1">
                </div>

                <div class="col-6 col-md-4 col-lg-2">
                    <label for="city" class="form-label small fw-semibold text-stone mb-1">City</label>
                    <select class="form-select" id="city" name="city">
                        <option value="">All Cities</option>
                        <?php foreach ($cities as $c_item): ?>
                            <option value="<?php echo htmlspecialchars($c_item); ?>" <?php echo $city === $c_item ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($c_item); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-6 col-md-4 col-lg-2">
                    <label for="skill" class="form-label small fw-semibold text-stone mb-1">Skill Tier</label>
                    <select class="form-select" id="skill" name="skill">
                        <option value="">All Skill Tiers</option>
                        <?php
                        $skill_options = ['All Levels', 'Beginner', 'Intermediate', 'Advanced'];
                        foreach ($skill_options as $opt):
                        ?>
                            <option value="<?php echo $opt; ?>" <?php echo $skill === $opt ? 'selected' : ''; ?>>
                                <?php echo $opt; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-12 col-md-6 col-lg-2">
                    <label for="play_date" class="form-label small fw-semibold text-stone mb-1">Session Date</label>
                    <input type="date"
                           class="form-control"
                           id="play_date"
                           name="play_date"
                           min="<?php echo $today; ?>"
                           value="<?php echo htmlspecialchars($play_date); ?>">
                </div>

                <div class="col-12 col-md-6 col-lg-3 d-flex gap-2">
                    <button type="submit" class="btn btn-primary fw-semibold flex-grow-1">
                        Filter Sessions
                    </button>
                    <a href="open_plays.php" class="btn btn-outline-secondary fw-semibold d-inline-flex align-items-center justify-content-center px-3">
                        Reset
                    </a>
                </div>
            </form>
        </section>

        <!-- Open Play Cards Grid -->
        <?php if ($total_sessions > 0): ?>
            <section id="openPlaysGrid" class="row g-4">
                <?php foreach ($open_plays as $play): ?>
                    <?php
                    $pid          = (int)$play['play_id'];
                    $booked       = (int)$play['booked_slots'];
                    $max          = (int)$play['max_slots'];
                    $slots_left   = max(0, $max - $booked);
                    $is_full      = ($slots_left === 0);
                    $is_joined    = ((int)$play['user_joined_count'] > 0);
                    $fill_percent = $max > 0 ? min(100, round(($booked / $max) * 100)) : 0;

                    $formatted_date = $play['play_date']->format('M d, Y');
                    $formatted_time = $play['start_time']->format('g:i A') . ' – ' . $play['end_time']->format('g:i A');
                    $formatted_fee  = number_format((float)$play['fee'], 2);
                    $start_iso      = $play['play_date']->format('Y-m-d') . 'T' . $play['start_time']->format('H:i:s') . '+08:00';

                    // Resolve court image: Court Photo -> Venue Photo -> Default Court Photo
                    if (!empty($play['court_photo'])) {
                        $court_img_src = '../court_images/' . $play['court_photo'];
                    } elseif (!empty($play['venue_photo'])) {
                        $court_img_src = '../venue_images/' . $play['venue_photo'];
                    } else {
                        $court_img_src = '../assets/default_court.png';
                    }
                    ?>
                    <div class="col-12 col-md-6 col-lg-4 open-play-col" data-start-iso="<?php echo htmlspecialchars($start_iso); ?>">
                        <article class="card card-custom play-session-card h-100 overflow-hidden d-flex flex-column">
                            <!-- Court Picture Header -->
                            <div class="play-card-media">
                                <img src="<?php echo htmlspecialchars($court_img_src); ?>"
                                     onerror="this.onerror=null; this.src='../assets/default_court.png';"
                                     alt="<?php echo htmlspecialchars($play['court_name']); ?>">
                                <div class="play-media-overlay"></div>

                                <!-- Top Badges -->
                                <div class="position-absolute top-0 start-0 end-0 p-3 d-flex justify-content-between align-items-start gap-2">
                                    <div class="d-flex flex-wrap gap-1">
                                        <span class="badge rounded-pill px-2 py-1 fw-semibold" style="background-color: #1E242B; color: #FFFFFF; font-size: 0.72rem;">
                                            <?php echo htmlspecialchars($play['skill_level_req']); ?>
                                        </span>
                                        <span class="badge rounded-pill px-2 py-1 fw-semibold" style="background-color: rgba(255, 255, 255, 0.92); color: #1E242B; font-size: 0.72rem;">
                                            <?php echo htmlspecialchars($play['court_type']); ?>
                                        </span>
                                    </div>

                                    <?php if ($is_joined): ?>
                                        <span class="badge rounded-pill bg-success px-2 py-1 fw-semibold" style="font-size: 0.72rem;">
                                            Joined
                                        </span>
                                    <?php elseif ($is_full): ?>
                                        <span class="badge rounded-pill bg-danger px-2 py-1 fw-semibold" style="font-size: 0.72rem;">
                                            Full
                                        </span>
                                    <?php else: ?>
                                        <span class="badge rounded-pill px-2 py-1 fw-semibold" style="background-color: #FF6B2B; color: #FFFFFF; font-size: 0.72rem;">
                                            <?php echo $slots_left; ?> <?php echo $slots_left === 1 ? 'Slot' : 'Slots'; ?> Left
                                        </span>
                                    <?php endif; ?>
                                </div>

                                <!-- Venue & Court Caption over Photo -->
                                <div class="position-absolute bottom-0 start-0 end-0 px-3 pb-2 pt-3 text-white">
                                    <div class="fw-semibold small text-truncate">
                                        <?php echo htmlspecialchars($play['venue_name']); ?>
                                    </div>
                                    <div class="small text-white-50 text-truncate" style="font-size: 0.78rem;">
                                        <?php echo htmlspecialchars($play['court_name']); ?>
                                        <?php if (!empty($play['city'])): ?>
                                            &bull; <?php echo htmlspecialchars($play['city']); ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>

                            <!-- Card Body -->
                            <div class="p-4 d-flex flex-column flex-grow-1">
                                <h2 class="h5 fw-bold mb-2"><?php echo htmlspecialchars($play['title']); ?></h2>

                                <div class="small text-stone mb-1">
                                    <strong class="text-dark">Date:</strong> <?php echo htmlspecialchars($formatted_date); ?>
                                </div>
                                <div class="small text-stone mb-1">
                                    <strong class="text-dark">Time:</strong> <?php echo htmlspecialchars($formatted_time); ?>
                                </div>
                                <div class="small text-stone mb-3">
                                    <strong class="text-dark">Surface:</strong> <?php echo htmlspecialchars($play['surface_type']); ?>
                                </div>

                                <!-- Slot Capacity Bar -->
                                <div class="mt-auto">
                                    <div class="d-flex justify-content-between align-items-center small mb-1">
                                        <span class="text-stone fw-medium">Roster Capacity</span>
                                        <span class="fw-bold text-dark"><?php echo $booked; ?> / <?php echo $max; ?> Players</span>
                                    </div>
                                    <div class="progress mb-3" style="height: 7px; background-color: #FFE8DC;">
                                        <div class="progress-bar"
                                             role="progressbar"
                                             style="width: <?php echo $fill_percent; ?>%; background-color: <?php echo $is_full ? '#DC3545' : '#FF6B2B'; ?>;"
                                             aria-valuenow="<?php echo $booked; ?>"
                                             aria-valuemin="0"
                                             aria-valuemax="<?php echo $max; ?>">
                                        </div>
                                    </div>

                                    <div class="pt-3 border-top d-flex align-items-center justify-content-between gap-2">
                                        <div>
                                            <span class="small text-stone d-block" style="line-height: 1.1;">Entry Fee</span>
                                            <span class="h6 fw-bold text-orange mb-0">&#8369;<?php echo $formatted_fee; ?></span>
                                        </div>

                                        <a href="open_play_details.php?play_id=<?php echo $pid; ?>"
                                           class="btn <?php echo $is_joined ? 'btn-outline-dark' : 'btn-primary'; ?> btn-sm px-3 py-2 fw-semibold">
                                            <?php echo $is_joined ? 'View My Spot' : ($is_full ? 'View Roster' : 'View & Join'); ?>
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </article>
                    </div>
                <?php endforeach; ?>
            </section>
        <?php else: ?>
            <!-- Empty State -->
            <section class="card card-custom p-5 text-center">
                <img src="../assets/Open Play Session Icon.png"
                     alt="No Open Plays"
                     class="mx-auto mb-3"
                     style="width: 64px; height: 64px; object-fit: contain;">
                <h2 class="h5 fw-bold mb-1">No Open Play Sessions Found</h2>
                <p class="text-stone small mb-3">
                    No upcoming sessions match your current filters. Try clearing your filters or check back soon.
                </p>
                <div>
                    <a href="open_plays.php" class="btn btn-primary btn-sm px-4 fw-semibold">Show All Sessions</a>
                </div>
            </section>
        <?php endif; ?>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        (function () {
            function pruneStartedSessions() {
                const now = Date.now();
                const cards = document.querySelectorAll('.open-play-col[data-start-iso]');
                let removedAny = false;

                cards.forEach(function (card) {
                    const startMs = Date.parse(card.getAttribute('data-start-iso'));
                    if (!Number.isNaN(startMs) && now >= startMs) {
                        card.remove();
                        removedAny = true;
                    }
                });

                if (removedAny) {
                    const remaining = document.querySelectorAll('.open-play-col').length;
                    const badge = document.getElementById('sessionCountBadge');
                    if (badge) {
                        badge.textContent = remaining + ' Upcoming ' + (remaining === 1 ? 'Session' : 'Sessions');
                    }
                    if (remaining === 0) {
                        window.location.reload();
                    }
                }
            }

            pruneStartedSessions();
            setInterval(pruneStartedSessions, 10000);
        })();
    </script>
</body>
</html>