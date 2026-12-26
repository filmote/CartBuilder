<?php
require_once 'AdminAuth.php';
require_admin();
// Recalculates Titles.Size. Usage: Cart_UpdateSizes.php?id=123 or Cart_UpdateSizes.php?id=All
// The calculation itself lives in Cart_SizeCommon.php (also used by CreateGame.php).

if (session_status() !== PHP_SESSION_ACTIVE) session_start();

require_once 'ReadCreds.php';
require_once 'Cart_SizeCommon.php';

$hostname     = '';
$username     = '';
$password     = '';
$databasename = '';

readCreds($hostname, $username, $password, $databasename);

if (!$connection_result = mysqli_connect($hostname, $username, $password)) {
  	die('Error Connecting to MySQL Database: ' . mysqli_connect_error());
}

if (!$db_result = mysqli_select_db($connection_result, $databasename)) {
  	die('Error Selecting the MySQL Database: ' . mysqli_error($connection_result));
}

$id = isset($_GET["id"]) ? $_GET["id"] : "All";
$results = cart_recalculate_sizes($connection_result, $id == "All" ? null : (int)$id);

?>
<html>
<?php
foreach ($results as $r) {
    if (isset($r['error'])) {
        echo htmlspecialchars($r['title'] . ": " . $r['error']) . "<br/>";
    } else {
        echo htmlspecialchars($r['title']) . " = " . $r['size'] . "<br/>";
    }
}
?>
</html>
