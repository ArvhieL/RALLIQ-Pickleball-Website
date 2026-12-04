<?php
session_start();

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'Player') {
    header("Location: ../login.php");
    exit();
}

require_once '../includes/db.php';

$user_id     = (int)$_SESSION['user_id'];
$active_page = 'play_history';
$today       = date("Y-m-d");
$now_time    = date("H:i:s");

// Handle self-service cancellation for upcoming Private Court Rentals
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['cancel_booking_id'])) {
    $cancel_id = (int)$_POST['cancel_booking_id'];

    if ($cancel_id > 0) {
        $sql_verify = "
            SELECT booking_id
            FROM dbo.bookings
            WHERE booking_id = ?
              AND user_id = ?
              AND booking_type = 'Private_Rental'
              AND status = 'Confirmed'
              AND (booking_date > ? OR (booking_date = ? AND start_time > ?))
        ";
        $stmt_verify = sqlsrv_query($conn, $sql_verify, [$cancel_id, $user_id, $today, $today, $now_time]);
        $can_cancel  = ($stmt_verify && sqlsrv_has_rows($stmt_verify));
        if ($stmt_verify) {
            sqlsrv_free_stmt($stmt_verify);
        }

        if ($can_cancel) {
            $sql_cancel = "
                UPDATE dbo.bookings
                SET status = 'Cancelled'
                WHERE booking_id = ?
                  AND user_id = ?
                  AND booking_type = 'Private_Rental'
                  AND status = 'Confirmed'
            ";
            $stmt_cancel = sqlsrv_query($conn, $sql_cancel, [$cancel_id, $user_id]);

            if ($stmt_cancel !== false) {
                sqlsrv_free_stmt($stmt_cancel);
                header("Location: play_history.php?status=cancelled");
                exit();
            }
        }
    }

    header("Location: play_history.php?error=cannot_cancel");
    exit();
}

// Fetch player profile details & avatar for navbar and receipt header
$display_avatar   = "default_avatar.png";
$player_full_name = trim((string)($_SESSION['first_name'] ?? 'Player'));
$player_email     = '';

$stmt_prof = sqlsrv_query($conn, "SELECT first_name, last_name, email, avatar_url FROM dbo.users WHERE user_id = ?", [$user_id]);
if ($stmt_prof && sqlsrv_has_rows($stmt_prof)) {
    $prof = sqlsrv_fetch_array($stmt_prof, SQLSRV_FETCH_ASSOC);
    $full = trim(($prof['first_name'] ?? '') . ' ' . ($prof['last_name'] ?? ''));
    if ($full !== '') {
        $player_full_name = $full;
    }
    $player_email = (string)($prof['email'] ?? '');
    if (!empty($prof['avatar_url'])) {
        $display_avatar = $prof['avatar_url'];
    }
}
if ($stmt_prof) {
    sqlsrv_free_stmt($stmt_prof);
}

// Fetch Open Play participant/guest names per booking_id for receipt breakdown
$roster_by_booking = [];
$sql_roster = "
    SELECT r.booking_id, r.guest_name, u.first_name, u.last_name
    FROM dbo.open_play_roster AS r
    INNER JOIN dbo.users AS u ON r.user_id = u.user_id
    WHERE r.user_id = ?
    ORDER BY r.roster_id ASC
";
$stmt_roster = sqlsrv_query($conn, $sql_roster, [$user_id]);
if ($stmt_roster) {
    while ($r_row = sqlsrv_fetch_array($stmt_roster, SQLSRV_FETCH_ASSOC)) {
        $b_id = (int)$r_row['booking_id'];
        if (!isset($roster_by_booking[$b_id])) {
            $roster_by_booking[$b_id] = [];
        }
        $guest = trim((string)($r_row['guest_name'] ?? ''));
        if ($guest !== '') {
            $roster_by_booking[$b_id][] = $guest . ' (Guest)';
        } else {
            $roster_by_booking[$b_id][] = trim(($r_row['first_name'] ?? '') . ' ' . ($r_row['last_name'] ?? '')) . ' (Primary)';
        }
    }
    sqlsrv_free_stmt($stmt_roster);
}

// Optional type filter (?type=Private_Rental or ?type=Open_Play)
$filter_type = trim($_GET['type'] ?? '');
if (!in_array($filter_type, ['Private_Rental', 'Open_Play'], true)) {
    $filter_type = '';
}

// Fetch all player bookings with court picture (LEFT JOIN open_plays so history survives if play_id becomes NULL)
$sql_history = "
    SELECT
        b.booking_id,
        b.court_id,
        b.play_id,
        b.booking_type,
        b.booking_date,
        b.start_time,
        b.end_time,
        b.total_amount,
        b.status,
        b.created_at,
        c.court_name,
        c.court_type,
        c.surface_type,
        (
            SELECT TOP 1 cp.picture_url
            FROM dbo.court_pictures AS cp
            WHERE cp.court_id = c.court_id
            ORDER BY cp.picture_id DESC
        ) AS court_picture,
        v.venue_name,
        v.address,
        v.city,
        o.title AS play_title,
        o.skill_level_req,
        o.fee AS play_fee,
        (
            SELECT COUNT(*)
            FROM dbo.open_play_roster AS r
            WHERE r.booking_id = b.booking_id
        ) AS roster_slots
    FROM dbo.bookings AS b
    INNER JOIN dbo.courts AS c ON b.court_id = c.court_id
    INNER JOIN dbo.venues AS v ON c.venue_id = v.venue_id
    LEFT JOIN dbo.open_plays AS o ON b.play_id = o.play_id
    WHERE b.user_id = ?
";
$params = [$user_id];

if ($filter_type !== '') {
    $sql_history .= " AND b.booking_type = ?";
    $params[] = $filter_type;
}

$sql_history .= " ORDER BY b.booking_date DESC, b.start_time DESC, b.booking_id DESC";

$stmt_history = sqlsrv_query($conn, $sql_history, $params);

$all_records       = [];
$upcoming_records  = [];
$completed_records = [];
$cancelled_records = [];
$total_spent       = 0.0;

if ($stmt_history) {
    while ($row = sqlsrv_fetch_array($stmt_history, SQLSRV_FETCH_ASSOC)) {
        $b_date_str = $row['booking_date']->format('Y-m-d');
        $end_str    = $row['end_time']->format('H:i:s');
        $is_past    = ($b_date_str < $today) || ($b_date_str === $today && $end_str <= $now_time);

        $b_id = (int)$row['booking_id'];
        $row['roster_names'] = $roster_by_booking[$b_id] ?? [];

        if ($row['status'] === 'Cancelled') {
            $row['bucket'] = 'cancelled';
            $cancelled_records[] = $row;
        } elseif ($is_past || $row['status'] === 'Completed') {
            $row['bucket'] = 'completed';
            $completed_records[] = $row;
            $total_spent += (float)$row['total_amount'];
        } else {
            $row['bucket'] = 'upcoming';
            $upcoming_records[] = $row;
            $total_spent += (float)$row['total_amount'];
        }

        $all_records[] = $row;
    }
    sqlsrv_free_stmt($stmt_history);
}

$flash_booking_msg = $_SESSION['booking_success'] ?? ($_SESSION['flash_success'] ?? '');
unset($_SESSION['booking_success'], $_SESSION['flash_success']);

function resolveCourtImage(?string $pictureUrl): string {
    $raw = trim((string)$pictureUrl);
    if ($raw === '') {
        return '../assets/default_court.png';
    }
    if (strpos($raw, '../') === 0) {
        return $raw;
    }
    if (strpos($raw, 'court_images/') === 0) {
        return '../' . $raw;
    }
    return '../court_images/' . $raw;
}

function renderHistoryCard(array $item, string $today, string $now_time, string $playerFullName, string $playerEmail): void {
    $booking_id   = (int)$item['booking_id'];
    $receipt_code = '#BK-' . str_pad((string)$booking_id, 5, '0', STR_PAD_LEFT);
    $is_open_play = ($item['booking_type'] === 'Open_Play');
    $bucket       = $item['bucket'];

    $date_label   = $item['booking_date']->format('D, M j, Y');
    $time_label   = $item['start_time']->format('g:i A') . ' - ' . $item['end_time']->format('g:i A');
    $booked_on    = $item['created_at'] ? $item['created_at']->format('M j, Y g:i A') : 'N/A';
    $amount_val   = (float)$item['total_amount'];
    $amount_label = $amount_val > 0 ? '&#8369;' . number_format($amount_val, 2) : 'Free';
    $amount_plain = $amount_val > 0 ? '₱' . number_format($amount_val, 2) : '₱0.00 (Free)';

    $start_ts       = $item['start_time']->getTimestamp();
    $end_ts         = $item['end_time']->getTimestamp();
    $diff_hrs       = max(0, round(($end_ts - $start_ts) / 3600, 2));
    $duration_label = ($diff_hrs == 1) ? '1 hr' : $diff_hrs . ' hrs';

    $b_date_str   = $item['booking_date']->format('Y-m-d');
    $start_str    = $item['start_time']->format('H:i:s');
    $has_started  = ($b_date_str < $today) || ($b_date_str === $today && $start_str <= $now_time);

    $court_img_src = resolveCourtImage($item['court_picture'] ?? null);
    $venue_address = trim(($item['address'] ?? '') . (!empty($item['city']) ? ', ' . $item['city'] : ''));

    if ($is_open_play) {
        $headline = !empty($item['play_title'])
            ? $item['play_title']
            : 'Open Play Session (Cancelled by Venue)';
        $slots = (int)$item['roster_slots'];
        $sub_meta = htmlspecialchars($item['court_name'] . ' (' . $item['court_type'] . ')');
        if ($slots > 0) {
            $sub_meta .= ' &bull; ' . $slots . ' Spot' . ($slots > 1 ? 's' : '');
        }
        $rate_summary = ($slots > 0 ? $slots . ' Spot' . ($slots > 1 ? 's' : '') : 'Open Play Entry')
            . (!empty($item['play_fee']) && (float)$item['play_fee'] > 0
                ? ' @ ₱' . number_format((float)$item['play_fee'], 2) . ' / player'
                : '');
    } else {
        $headline = $item['court_name'] . ' (' . $item['court_type'] . ')';
        $sub_meta = 'Private Full-Court Reservation' . (!empty($item['surface_type']) ? ' &bull; ' . htmlspecialchars($item['surface_type']) : '');
        $hourly_rate = ($diff_hrs > 0 && $amount_val > 0) ? ($amount_val / $diff_hrs) : (($item['court_type'] === 'Indoor') ? 500.00 : 350.00);
        $rate_summary = $duration_label . ' @ ₱' . number_format($hourly_rate, 2) . ' / hr';
    }

    $status_text = ($bucket === 'upcoming') ? 'Confirmed' : (($bucket === 'completed') ? 'Completed' : 'Cancelled');

    $receipt_payload = [
        'receipt_code'  => $receipt_code,
        'status'        => $status_text,
        'bucket'        => $bucket,
        'booking_type'  => $is_open_play ? 'Open Play Session' : 'Private Court Rental',
        'headline'      => $headline,
        'venue_name'    => $item['venue_name'],
        'venue_address' => $venue_address,
        'court_name'    => $item['court_name'],
        'court_type'    => $item['court_type'],
        'surface_type'  => $item['surface_type'] ?? '',
        'court_img'     => $court_img_src,
        'date_label'    => $date_label,
        'time_label'    => $time_label,
        'duration'      => $duration_label,
        'booked_on'     => $booked_on,
        'player_name'   => $playerFullName,
        'player_email'  => $playerEmail,
        'rate_summary'  => $rate_summary,
        'total_paid'    => $amount_plain,
        'roster_names'  => $item['roster_names'],
    ];
    ?>
    <div class="card card-custom p-3 p-md-4">
        <div class="row align-items-center gy-3">
            <!-- Court Picture + Booking Details -->
            <div class="col-12 col-lg-7">
                <div class="d-flex flex-column flex-sm-row align-items-sm-center gap-3">
                    <div class="flex-shrink-0">
                        <img src="<?php echo htmlspecialchars($court_img_src); ?>"
                             onerror="this.onerror=null;this.src='../assets/default_court.png';"
                             alt="<?php echo htmlspecialchars($item['court_name']); ?>"
                             class="history-court-thumb">
                    </div>

                    <div class="flex-grow-1 min-w-0">
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                            <span class="small fw-bold text-stone"><?php echo $receipt_code; ?></span>
                            <?php if ($is_open_play): ?>
                                <span class="badge rounded-pill px-3 py-1 fw-semibold" style="background-color: rgba(167, 184, 159, 0.35); color: var(--color-forest);">Open Play</span>
                            <?php else: ?>
                                <span class="badge rounded-pill px-3 py-1 fw-semibold" style="background-color: var(--color-forest); color: var(--color-lime);">Private Rental</span>
                            <?php endif; ?>

                            <?php if ($bucket === 'upcoming'): ?>
                                <span class="badge rounded-pill bg-success text-white px-3 py-1">Confirmed</span>
                            <?php elseif ($bucket === 'completed'): ?>
                                <span class="badge rounded-pill bg-secondary bg-opacity-10 text-dark border px-3 py-1">Completed</span>
                            <?php else: ?>
                                <span class="badge rounded-pill bg-danger bg-opacity-10 text-danger px-3 py-1">Cancelled</span>
                            <?php endif; ?>
                        </div>

                        <h2 class="h5 fw-bold mb-1"><?php echo htmlspecialchars($headline); ?></h2>
                        <p class="small fw-semibold mb-1" style="color: var(--color-forest);"><?php echo htmlspecialchars($date_label); ?> &bull; <?php echo htmlspecialchars($time_label); ?></p>
                        <p class="small fw-semibold mb-0">
                            <?php echo htmlspecialchars($item['venue_name']); ?><?php echo !empty($item['city']) ? ' &bull; ' . htmlspecialchars($item['city']) : ''; ?>
                        </p>
                        <p class="small text-stone mb-0"><?php echo $sub_meta; ?></p>
                        <?php if ($booked_on !== 'N/A'): ?>
                            <p class="small text-stone mt-1 mb-0" style="font-size: 0.78rem;">Booked on <?php echo htmlspecialchars($booked_on); ?></p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Amount + Actions (Including Receipt Overview Button) -->
            <div class="col-12 col-lg-5 d-flex flex-column align-items-lg-end justify-content-between gap-2">
                <div class="text-lg-end">
                    <span class="small text-stone d-block">Total Paid</span>
                    <span class="h5 fw-bold <?php echo $bucket === 'cancelled' ? 'text-decoration-line-through text-stone' : ''; ?> mb-0" style="<?php echo $bucket !== 'cancelled' ? 'color: var(--color-forest);' : ''; ?>">
                        <?php echo $amount_label; ?>
                    </span>
                </div>

                <div class="d-flex flex-wrap align-items-center justify-content-lg-end gap-2 mt-1">
                    <button type="button"
                            class="btn btn-sm rounded-pill px-3 py-2 fw-semibold d-inline-flex align-items-center justify-content-center gap-1 js-receipt-btn"
                            style="background-color: var(--color-cream); color: var(--color-forest); border: 1px solid rgba(11, 31, 23, 0.2);"
                            data-bs-toggle="modal"
                            data-bs-target="#receiptOverviewModal"
                            data-receipt="<?php echo htmlspecialchars(json_encode($receipt_payload), ENT_QUOTES, 'UTF-8'); ?>">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="currentColor" viewBox="0 0 16 16" aria-hidden="true">
                            <path d="M1.92.506a.5.5 0 0 1 .434.14L3 1.293l.646-.647a.5.5 0 0 1 .708 0L5 1.293l.646-.647a.5.5 0 0 1 .708 0L7 1.293l.646-.647a.5.5 0 0 1 .708 0L9 1.293l.646-.647a.5.5 0 0 1 .708 0l.646.647.646-.647a.5.5 0 0 1 .708 0l.646.647.646-.647a.5.5 0 0 1 .801.13l.5 1A.5.5 0 0 1 15 2v12a.5.5 0 0 1-.053.224l-.5 1a.5.5 0 0 1-.8.13L13 14.707l-.646.647a.5.5 0 0 1-.708 0L11 14.707l-.646.647a.5.5 0 0 1-.708 0L9 14.707l-.646.647a.5.5 0 0 1-.708 0L7 14.707l-.646.647a.5.5 0 0 1-.708 0L5 14.707l-.646.647a.5.5 0 0 1-.708 0L3 14.707l-.646.647a.5.5 0 0 1-.801-.13l-.5-1A.5.5 0 0 1 1 14V2a.5.5 0 0 1 .053-.224l.5-1a.5.5 0 0 1 .367-.27m.217 1.338L2 2.118v11.764l.137.274.51-.51a.5.5 0 0 1 .707 0l.646.647.646-.646a.5.5 0 0 1 .708 0l.646.646.646-.646a.5.5 0 0 1 .708 0l.646.646.646-.646a.5.5 0 0 1 .708 0l.646.646.646-.646a.5.5 0 0 1 .708 0l.646.646.646-.646a.5.5 0 0 1 .708 0l.509.509.137-.274V2.118l-.137-.274-.51.51a.5.5 0 0 1-.707 0L12 1.707l-.646.647a.5.5 0 0 1-.708 0L10 1.707l-.646.647a.5.5 0 0 1-.708 0L8 1.707l-.646.647a.5.5 0 0 1-.708 0L6 1.707l-.646.647a.5.5 0 0 1-.708 0L4 1.707l-.646.647a.5.5 0 0 1-.708 0z"/>
                            <path d="M3 4.5a.5.5 0 0 1 .5-.5h6a.5.5 0 1 1 0 1h-6a.5.5 0 0 1-.5-.5m0 2a.5.5 0 0 1 .5-.5h6a.5.5 0 1 1 0 1h-6a.5.5 0 0 1-.5-.5m0 2a.5.5 0 0 1 .5-.5h6a.5.5 0 1 1 0 1h-6a.5.5 0 0 1-.5-.5m0 2a.5.5 0 0 1 .5-.5h6a.5.5 0 0 1 0 1h-6a.5.5 0 0 1-.5-.5m8-6a.5.5 0 0 1 .5-.5h1a.5.5 0 0 1 0 1h-1a.5.5 0 0 1-.5-.5m0 2a.5.5 0 0 1 .5-.5h1a.5.5 0 0 1 0 1h-1a.5.5 0 0 1-.5-.5m0 2a.5.5 0 0 1 .5-.5h1a.5.5 0 0 1 0 1h-1a.5.5 0 0 1-.5-.5m0 2a.5.5 0 0 1 .5-.5h1a.5.5 0 0 1 0 1h-1a.5.5 0 0 1-.5-.5"/>
                        </svg>
                        Receipt Overview
                    </button>

                    <?php if ($bucket === 'upcoming' && !$is_open_play && !$has_started): ?>
                        <form action="play_history.php" method="POST" class="m-0" onsubmit="return confirm('Cancel your private court reservation <?php echo $receipt_code; ?> on <?php echo htmlspecialchars($date_label); ?>?');">
                            <input type="hidden" name="cancel_booking_id" value="<?php echo $booking_id; ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger rounded-pill px-3 py-2 fw-semibold d-inline-flex align-items-center justify-content-center">
                                Cancel Reservation
                            </button>
                        </form>
                    <?php elseif ($bucket === 'upcoming' && $is_open_play && !empty($item['play_id'])): ?>
                        <a href="open_play_details.php?play_id=<?php echo (int)$item['play_id']; ?>" class="btn btn-primary-custom btn-sm px-3 py-2 d-inline-flex align-items-center justify-content-center">
                            Manage / Leave Spot
                        </a>
                    <?php elseif (!$is_open_play): ?>
                        <a href="book_court.php?court_id=<?php echo (int)$item['court_id']; ?>" class="btn btn-sm rounded-pill px-3 py-2 fw-semibold d-inline-flex align-items-center justify-content-center" style="background-color: var(--color-white); color: var(--color-forest); border: 1px solid var(--color-stone);">
                            Book Court Again
                        </a>
                    <?php elseif (!empty($item['play_id'])): ?>
                        <a href="open_play_details.php?play_id=<?php echo (int)$item['play_id']; ?>" class="btn btn-sm rounded-pill px-3 py-2 fw-semibold d-inline-flex align-items-center justify-content-center" style="background-color: var(--color-white); color: var(--color-forest); border: 1px solid var(--color-stone);">
                            View Session
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Play History &amp; Receipts - RALLIQ</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="../ralliq-theme.css?v=4">
    <style>
        .history-court-thumb {
            width: 112px;
            height: 112px;
            border-radius: 14px;
            object-fit: cover;
            background-color: var(--color-sage);
            border: 1px solid rgba(11, 31, 23, 0.1);
        }
        @media (max-width: 575.98px) {
            .history-court-thumb {
                width: 100%;
                height: 165px;
            }
        }
        .receipt-divider {
            border: 0;
            border-top: 2px dashed rgba(11, 31, 23, 0.16);
            margin: 1rem 0;
        }
        .receipt-court-banner {
            width: 68px;
            height: 68px;
            border-radius: 12px;
            object-fit: cover;
            background-color: var(--color-sage);
            border: 1px solid rgba(11, 31, 23, 0.12);
        }
        @media print {
            body * {
                visibility: hidden;
            }
            #receiptOverviewModal,
            #receiptOverviewModal * {
                visibility: visible;
            }
            #receiptOverviewModal {
                position: absolute;
                left: 0;
                top: 0;
                width: 100%;
            }
            #receiptOverviewModal .modal-footer {
                display: none !important;
            }
        }
    </style>
</head>
<body>

    <?php require_once '../includes/player_nav.php'; ?>

    <header class="py-4 mb-4 bg-white border-bottom">
        <div class="container">
            <div class="row align-items-center gy-3">
                <div class="col-md-8">
                    <span class="badge rounded-pill px-3 py-1 mb-2 fw-semibold" style="background-color: var(--color-forest); color: var(--color-lime); font-size: 0.72rem; letter-spacing: 0.5px;">ACTIVITY &amp; RECEIPT LEDGER</span>
                    <h1 class="h3 fw-bold mb-1">Play History</h1>
                    <p class="small text-stone mb-0">
                        Track your court rentals, Open Play sign-ups, receipts, and cancellations.
                    </p>
                </div>
                <div class="col-md-4 d-flex flex-wrap align-items-center justify-content-md-end gap-2">
                    <a href="discover.php" class="btn btn-primary-custom btn-sm px-3 py-2 d-inline-flex align-items-center justify-content-center">
                        Book a Court
                    </a>
                    <a href="open_plays.php" class="btn btn-sm rounded-pill px-3 py-2 fw-semibold d-inline-flex align-items-center justify-content-center" style="background-color: var(--color-white); color: var(--color-forest); border: 1px solid var(--color-stone);">
                        Join Open Play
                    </a>
                </div>
            </div>
        </div>
    </header>

    <main class="container pb-5">

        <!-- Status & Flash Banners -->
        <?php if ((isset($_GET['status']) && ($_GET['status'] === 'booked' || $_GET['status'] === 'success')) || isset($_GET['booking']) || $flash_booking_msg !== ''): ?>
            <div class="alert alert-success rounded-4 border-0 shadow-sm mb-4" role="alert">
                <strong>Reservation Confirmed!</strong>
                <?php echo $flash_booking_msg !== '' ? htmlspecialchars($flash_booking_msg) : 'Your court booking has been added to your schedule and receipt ledger.'; ?>
            </div>
        <?php elseif (isset($_GET['status']) && $_GET['status'] === 'cancelled'): ?>
            <div class="alert alert-success rounded-4 border-0 shadow-sm mb-4" role="alert">
                Your private court reservation has been cancelled and the time slot has been released.
            </div>
        <?php elseif (isset($_GET['error']) && $_GET['error'] === 'cannot_cancel'): ?>
            <div class="alert alert-danger rounded-4 border-0 shadow-sm mb-4" role="alert">
                Unable to cancel that reservation. It may have already started or was previously cancelled.
            </div>
        <?php endif; ?>

        <!-- Summary KPI Strip -->
        <section class="row g-3 mb-4">
            <div class="col-6 col-md-3">
                <div class="card card-custom p-3">
                    <span class="small text-stone fw-semibold">Upcoming</span>
                    <span class="h4 fw-bold mb-0" style="color: var(--color-forest);"><?php echo count($upcoming_records); ?></span>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="card card-custom p-3">
                    <span class="small text-stone fw-semibold">Completed</span>
                    <span class="h4 fw-bold mb-0" style="color: var(--color-forest);"><?php echo count($completed_records); ?></span>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="card card-custom p-3">
                    <span class="small text-stone fw-semibold">Cancelled</span>
                    <span class="h4 fw-bold mb-0" style="color: var(--color-forest);"><?php echo count($cancelled_records); ?></span>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="card card-custom p-3">
                    <span class="small text-stone fw-semibold">Active Spend</span>
                    <span class="h4 fw-bold mb-0" style="color: var(--color-forest);">&#8369;<?php echo number_format($total_spent, 2); ?></span>
                </div>
            </div>
        </section>

        <!-- Navigation Tabs + Booking Type Filter -->
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
            <ul class="nav nav-pills ralliq-switcher gap-2" id="historyTabs" role="tablist">
                <li class="nav-item" role="presentation">
                    <button class="nav-link active" id="all-tab" data-bs-toggle="pill" data-bs-target="#all-pane" type="button" role="tab" aria-controls="all-pane" aria-selected="true">
                        All (<?php echo count($all_records); ?>)
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" id="upcoming-tab" data-bs-toggle="pill" data-bs-target="#upcoming-pane" type="button" role="tab" aria-controls="upcoming-pane" aria-selected="false">
                        Upcoming (<?php echo count($upcoming_records); ?>)
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" id="completed-tab" data-bs-toggle="pill" data-bs-target="#completed-pane" type="button" role="tab" aria-controls="completed-pane" aria-selected="false">
                        Completed (<?php echo count($completed_records); ?>)
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" id="cancelled-tab" data-bs-toggle="pill" data-bs-target="#cancelled-pane" type="button" role="tab" aria-controls="cancelled-pane" aria-selected="false">
                        Cancelled (<?php echo count($cancelled_records); ?>)
                    </button>
                </li>
            </ul>

            <form action="play_history.php" method="GET" class="d-flex align-items-center gap-2">
                <label for="typeFilter" class="small fw-semibold text-stone mb-0">Type:</label>
                <select id="typeFilter" name="type" class="form-select form-select-sm form-control-custom" onchange="this.form.submit()" style="min-width: 170px;">
                    <option value="" <?php echo $filter_type === '' ? 'selected' : ''; ?>>All Bookings</option>
                    <option value="Private_Rental" <?php echo $filter_type === 'Private_Rental' ? 'selected' : ''; ?>>Private Rentals Only</option>
                    <option value="Open_Play" <?php echo $filter_type === 'Open_Play' ? 'selected' : ''; ?>>Open Plays Only</option>
                </select>
            </form>
        </div>

        <!-- Tab Panes -->
        <div class="tab-content" id="historyTabsContent">

            <!-- TAB 1: All Activity -->
            <div class="tab-pane fade show active" id="all-pane" role="tabpanel" aria-labelledby="all-tab">
                <?php if (count($all_records) > 0): ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($all_records as $item): ?>
                            <?php renderHistoryCard($item, $today, $now_time, $player_full_name, $player_email); ?>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="card card-custom p-5 text-center">
                        <img src="../assets/Rental Calendar Icon.png" alt="No History" class="mx-auto mb-3" style="width: 72px; height: 72px; object-fit: contain;">
                        <h2 class="h5 fw-bold mb-1">No Bookings Yet</h2>
                        <p class="small text-stone mb-3">You haven't booked a private court or joined an Open Play session yet.</p>
                        <div class="d-flex flex-wrap align-items-center justify-content-center gap-2">
                            <a href="discover.php" class="btn btn-primary-custom btn-sm px-4 py-2 d-inline-flex align-items-center justify-content-center">
                                Discover Courts
                            </a>
                            <a href="open_plays.php" class="btn btn-sm rounded-pill px-4 py-2 fw-semibold d-inline-flex align-items-center justify-content-center" style="background-color: var(--color-white); color: var(--color-forest); border: 1px solid var(--color-stone);">
                                Browse Open Plays
                            </a>
                        </div>
                    </div>
                <?php endif; ?>
            </div>

            <!-- TAB 2: Upcoming -->
            <div class="tab-pane fade" id="upcoming-pane" role="tabpanel" aria-labelledby="upcoming-tab">
                <?php if (count($upcoming_records) > 0): ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($upcoming_records as $item): ?>
                            <?php renderHistoryCard($item, $today, $now_time, $player_full_name, $player_email); ?>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="card card-custom p-5 text-center">
                        <p class="small text-stone mb-0">No upcoming reservations or Open Play sessions scheduled.</p>
                    </div>
                <?php endif; ?>
            </div>

            <!-- TAB 3: Completed -->
            <div class="tab-pane fade" id="completed-pane" role="tabpanel" aria-labelledby="completed-tab">
                <?php if (count($completed_records) > 0): ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($completed_records as $item): ?>
                            <?php renderHistoryCard($item, $today, $now_time, $player_full_name, $player_email); ?>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="card card-custom p-5 text-center">
                        <p class="small text-stone mb-0">No completed sessions in your history yet.</p>
                    </div>
                <?php endif; ?>
            </div>

            <!-- TAB 4: Cancelled -->
            <div class="tab-pane fade" id="cancelled-pane" role="tabpanel" aria-labelledby="cancelled-tab">
                <?php if (count($cancelled_records) > 0): ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($cancelled_records as $item): ?>
                            <?php renderHistoryCard($item, $today, $now_time, $player_full_name, $player_email); ?>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="card card-custom p-5 text-center">
                        <p class="small text-stone mb-0">You have no cancelled bookings.</p>
                    </div>
                <?php endif; ?>
            </div>

        </div>
    </main>

    <!-- Receipt Overview Modal -->
    <div class="modal fade" id="receiptOverviewModal" tabindex="-1" aria-labelledby="receiptOverviewModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg" style="border-radius: 20px; overflow: hidden;">
                <div class="modal-header border-0 px-4 pt-4 pb-3" style="background-color: var(--color-forest); color: var(--color-white);">
                    <div>
                        <span class="small text-uppercase fw-semibold d-block" style="color: var(--color-lime); letter-spacing: 0.6px; font-size: 0.72rem;">RALLIQ Official Receipt</span>
                        <h2 class="h5 fw-bold mb-0 text-white" id="receiptOverviewModalLabel">Receipt Overview</h2>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <div class="modal-body p-4" style="background-color: var(--color-white);">
                    <!-- Top Reference & Status Strip -->
                    <div class="d-flex justify-content-between align-items-center p-3 rounded-4 mb-3" style="background-color: var(--color-cream);">
                        <div>
                            <span class="small text-stone d-block">Booking Reference</span>
                            <span class="fw-bold fs-6" style="color: var(--color-forest);" id="rcpCode">#BK-00000</span>
                        </div>
                        <div class="text-end">
                            <span class="small text-stone d-block mb-1">Status</span>
                            <span class="badge rounded-pill px-3 py-1" id="rcpStatusBadge">Confirmed</span>
                        </div>
                    </div>

                    <!-- Court Thumbnail + Venue Summary -->
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <img src="../assets/default_court.png"
                             onerror="this.onerror=null;this.src='../assets/default_court.png';"
                             alt="Court Preview"
                             id="rcpCourtImg"
                             class="receipt-court-banner flex-shrink-0">
                        <div class="min-w-0">
                            <span class="badge rounded-pill px-2 py-1 mb-1 fw-semibold" style="background-color: rgba(167, 184, 159, 0.35); color: var(--color-forest); font-size: 0.7rem;" id="rcpTypeBadge">Private Court Rental</span>
                            <h3 class="h6 fw-bold mb-0" id="rcpHeadline">Court Name</h3>
                            <p class="small fw-semibold mb-0" style="color: var(--color-forest);" id="rcpVenueName">Venue Name</p>
                            <p class="small text-stone mb-0" id="rcpVenueAddress">Address</p>
                        </div>
                    </div>

                    <hr class="receipt-divider">

                    <!-- Itemized Reservation Details -->
                    <div class="d-flex flex-column gap-2 small">
                        <div class="d-flex justify-content-between gap-2">
                            <span class="text-stone">Court &amp; Surface</span>
                            <span class="fw-semibold text-end" id="rcpCourtSpec">Court 1 &bull; Indoor</span>
                        </div>
                        <div class="d-flex justify-content-between gap-2">
                            <span class="text-stone">Scheduled Date</span>
                            <span class="fw-semibold text-end" id="rcpDate">Mon, Jan 1, 2026</span>
                        </div>
                        <div class="d-flex justify-content-between gap-2">
                            <span class="text-stone">Time Window</span>
                            <span class="fw-semibold text-end" id="rcpTime">8:00 AM - 10:00 AM (2 hrs)</span>
                        </div>
                        <div class="d-flex justify-content-between gap-2">
                            <span class="text-stone">Booked By</span>
                            <span class="fw-semibold text-end" id="rcpPlayer">Player Name</span>
                        </div>
                        <div class="d-flex justify-content-between gap-2">
                            <span class="text-stone">Transaction Date</span>
                            <span class="fw-semibold text-end" id="rcpBookedOn">Jan 1, 2026</span>
                        </div>
                    </div>

                    <!-- Open Play Participant / Guest List (Shown only for Open Play bookings with roster entries) -->
                    <div id="rcpRosterWrapper" class="mt-3 pt-3 border-top d-none">
                        <span class="small text-stone fw-semibold d-block mb-2">Registered Spots</span>
                        <ul class="list-unstyled mb-0 d-flex flex-column gap-1 small" id="rcpRosterList"></ul>
                    </div>

                    <hr class="receipt-divider">

                    <!-- Fee & Total Paid -->
                    <div class="d-flex justify-content-between small mb-2">
                        <span class="text-stone">Rate Breakdown</span>
                        <span class="fw-semibold" id="rcpRateSummary">2 hrs @ ₱500.00 / hr</span>
                    </div>
                    <div class="d-flex justify-content-between align-items-center p-3 rounded-4" style="background-color: var(--color-cream);">
                        <span class="fw-bold" style="color: var(--color-forest);">Total Amount Paid</span>
                        <span class="h5 fw-bold mb-0" style="color: var(--color-forest);" id="rcpTotalPaid">₱1,000.00</span>
                    </div>
                </div>

                <div class="modal-footer border-0 px-4 pb-4 pt-0 d-flex justify-content-between">
                    <button type="button" class="btn btn-sm rounded-pill px-3 py-2 fw-semibold" style="background-color: var(--color-cream); color: var(--color-forest); border: 1px solid rgba(11, 31, 23, 0.2);" onclick="window.print()">
                        Print Receipt
                    </button>
                    <button type="button" class="btn btn-primary-custom btn-sm px-4 py-2" data-bs-dismiss="modal">
                        Close
                    </button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const receiptModalEl = document.getElementById('receiptOverviewModal');
            if (!receiptModalEl) return;

            receiptModalEl.addEventListener('show.bs.modal', function (event) {
                const button = event.relatedTarget;
                if (!button) return;

                const rawJson = button.getAttribute('data-receipt');
                if (!rawJson) return;

                let data;
                try {
                    data = JSON.parse(rawJson);
                } catch (e) {
                    return;
                }

                document.getElementById('rcpCode').textContent        = data.receipt_code || '';
                document.getElementById('rcpTypeBadge').textContent   = data.booking_type || '';
                document.getElementById('rcpHeadline').textContent    = data.headline || '';
                document.getElementById('rcpVenueName').textContent   = data.venue_name || '';
                document.getElementById('rcpVenueAddress').textContent = data.venue_address || 'Address not specified';

                const courtImg = document.getElementById('rcpCourtImg');
                courtImg.src = data.court_img || '../assets/default_court.png';

                const courtParts = [data.court_name, data.court_type, data.surface_type].filter(Boolean);
                document.getElementById('rcpCourtSpec').textContent = courtParts.join(' • ');

                document.getElementById('rcpDate').textContent     = data.date_label || '';
                document.getElementById('rcpTime').textContent     = (data.time_label || '') + (data.duration ? ' (' + data.duration + ')' : '');
                document.getElementById('rcpPlayer').textContent   = data.player_email ? `${data.player_name} (${data.player_email})` : (data.player_name || '');
                document.getElementById('rcpBookedOn').textContent = data.booked_on || 'N/A';
                document.getElementById('rcpRateSummary').textContent = data.rate_summary || '';

                const totalEl = document.getElementById('rcpTotalPaid');
                totalEl.textContent = data.total_paid || '₱0.00';
                if (data.bucket === 'cancelled') {
                    totalEl.classList.add('text-decoration-line-through', 'text-stone');
                } else {
                    totalEl.classList.remove('text-decoration-line-through', 'text-stone');
                }

                const statusBadge = document.getElementById('rcpStatusBadge');
                statusBadge.textContent = data.status || 'Confirmed';
                statusBadge.className = 'badge rounded-pill px-3 py-1';
                if (data.bucket === 'upcoming') {
                    statusBadge.classList.add('bg-success', 'text-white');
                } else if (data.bucket === 'completed') {
                    statusBadge.classList.add('bg-secondary', 'bg-opacity-10', 'text-dark', 'border');
                } else {
                    statusBadge.classList.add('bg-danger', 'bg-opacity-10', 'text-danger');
                }

                const rosterWrapper = document.getElementById('rcpRosterWrapper');
                const rosterList    = document.getElementById('rcpRosterList');
                rosterList.innerHTML = '';

                if (Array.isArray(data.roster_names) && data.roster_names.length > 0) {
                    data.roster_names.forEach(function (entry) {
                        const li = document.createElement('li');
                        li.className = 'px-3 py-1 rounded-3';
                        li.style.backgroundColor = 'var(--color-cream)';
                        li.textContent = entry;
                        rosterList.appendChild(li);
                    });
                    rosterWrapper.classList.remove('d-none');
                } else {
                    rosterWrapper.classList.add('d-none');
                }
            });
        });
    </script>
</body>
</html>