<?php
session_start();

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'Player') {
    header("Location: ../login.php");
    exit();
}

if ($_SERVER["REQUEST_METHOD"] !== "POST" || !isset($_POST['play_id'])) {
    header("Location: open_plays.php");
    exit();
}

require_once '../includes/db.php';

$user_id  = (int)$_SESSION['user_id'];
$play_id  = (int)$_POST['play_id'];
$today    = date("Y-m-d");
$now_time = date("H:i:s");

// Verify the session exists, has not started yet, and the player has slots reserved
$sql_check = "
    SELECT o.play_id
    FROM dbo.open_plays AS o
    INNER JOIN dbo.open_play_roster AS r ON o.play_id = r.play_id
    WHERE o.play_id = ?
      AND r.user_id = ?
      AND (o.play_date > ? OR (o.play_date = ? AND o.start_time > ?))
";
$stmt_check = sqlsrv_query($conn, $sql_check, [$play_id, $user_id, $today, $today, $now_time]);
$can_leave  = ($stmt_check !== false && sqlsrv_has_rows($stmt_check));

if ($stmt_check !== false) {
    sqlsrv_free_stmt($stmt_check);
}

if (!$can_leave) {
    header("Location: open_play_details.php?play_id=" . $play_id . "&error=cannot_leave");
    exit();
}

// Begin transaction with zero open cursors on $conn
if (sqlsrv_begin_transaction($conn) === false) {
    header("Location: open_play_details.php?play_id=" . $play_id . "&error=leave_failed");
    exit();
}

// Step A: Delete the player's primary and guest rows from open_play_roster
$stmt_delete = sqlsrv_query($conn, "DELETE FROM dbo.open_play_roster WHERE play_id = ? AND user_id = ?", [$play_id, $user_id]);

// Step B: Mark their confirmed Open_Play booking record(s) as Cancelled
$sql_cancel_booking = "
    UPDATE dbo.bookings
    SET status = 'Cancelled'
    WHERE play_id = ?
      AND user_id = ?
      AND booking_type = 'Open_Play'
      AND status = 'Confirmed'
";
$stmt_update = sqlsrv_query($conn, $sql_cancel_booking, [$play_id, $user_id]);

if ($stmt_delete !== false && $stmt_update !== false) {
    sqlsrv_free_stmt($stmt_delete);
    sqlsrv_free_stmt($stmt_update);
    sqlsrv_commit($conn);
    header("Location: open_play_details.php?play_id=" . $play_id . "&status=left_session");
    exit();
} else {
    if ($stmt_delete !== false) {
        sqlsrv_free_stmt($stmt_delete);
    }
    if ($stmt_update !== false) {
        sqlsrv_free_stmt($stmt_update);
    }
    sqlsrv_rollback($conn);
    header("Location: open_play_details.php?play_id=" . $play_id . "&error=leave_failed");
    exit();
}