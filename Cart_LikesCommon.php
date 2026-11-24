<?php
// Shared by Cart_IncLikes.php and Cart_DecLikes.php.

session_start();

require_once 'ReadCreds.php';

$hostname     = '';
$username     = '';
$password     = '';
$databasename = '';

readCreds($hostname, $username, $password, $databasename);

$conn = new mysqli($hostname, $username, $password, $databasename);
if ($conn->connect_error) {
    http_response_code(500);
    die('Error Connecting to MySQL Database: ' . $conn->connect_error);
}

$titleId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$session = session_id();

if ($titleId <= 0) {
    http_response_code(400);
    die('Missing or invalid title id');
}

// Runs a prepared statement and returns the number of rows it changed.
function likes_exec($conn, $sql, $types, ...$params) {
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $changed = $stmt->affected_rows;
    $stmt->close();
    return $changed;
}

// Prints "id;likes;likedByThisSession(0/1)" - the format Cart_Utils.js expects.
function likes_print_status($conn, $titleId, $session) {
    $stmt = $conn->prepare("SELECT ti.id, coalesce(ti.likes, 0), case when li.TitleID is null then 0 else 1 end FROM Titles ti left join Likes li on ti.id = li.TitleID and li.SessionID = ? where ti.id = ?");
    $stmt->bind_param("si", $session, $titleId);
    $stmt->execute();
    $stmt->bind_result($id, $likes, $found);
    $line = "";
    if ($stmt->fetch()) $line = $id . ";" . $likes . ";" . $found;
    $stmt->close();
    echo $line;
}
?>
